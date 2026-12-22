<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id   = (int)$_SESSION['user_id'];
$user_name = $_SESSION['user_name'] ?? 'Pengguna';
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_admin_or_staff = in_array($user_role, ['administrator', 'staf'], true);
$is_teacher = ($user_role === 'guru');

$message = "";
$message_type = "";

$error_map = [
    'invalid_id'         => __t('ekskul.index.err.invalid_id', 'Data ekstrakurikuler tidak ditemukan atau ID tidak valid.'),
    'not_found'          => __t('ekskul.index.err.not_found', 'Ekstrakurikuler tidak ditemukan.'),
    'invalid_activity'   => __t('ekskul.index.err.activity_not_found', 'Sesi latihan tidak ditemukan.'),
    'activity_not_found' => __t('ekskul.index.err.activity_not_found', 'Sesi latihan tidak ditemukan.'),
    'unauthorized'       => __t('ekskul.index.err.unauthorized', 'Anda tidak memiliki hak akses untuk tindakan tersebut.'),
];
if (!empty($_GET['error']) && isset($error_map[$_GET['error']])) {
    $message = $error_map[$_GET['error']];
    $message_type = 'error';
}

// -------------------------------------------------------------
// POST HANDLERS (DAFTAR EKSKUL, BUAT EKSKUL, EDIT EKSKUL)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('ekskul.index.msg.csrf_invalid', 'Token keamanan CSRF tidak valid. Silakan muat ulang halaman.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // 1. SISWA MENDAFTAR EKSKUL MANDIRI (transaksi + kunci baris untuk cegah race kuota)
        if ($action === 'join_ekskul' && $user_role === 'siswa') {
            $ekskul_id = (int)($_POST['ekskul_id'] ?? 0);

            try {
                $pdo->beginTransaction();
                $stmt_chk = $pdo->prepare("SELECT * FROM extracurriculars WHERE id = ? AND is_active = 1 FOR UPDATE");
                $stmt_chk->execute([$ekskul_id]);
                $ekskul = $stmt_chk->fetch();

                if (!$ekskul) {
                    $pdo->rollBack();
                    $message = __t('ekskul.index.msg.not_found_inactive', 'Ekstrakurikuler tidak ditemukan atau sedang dinonaktifkan.');
                    $message_type = "error";
                } elseif (!hasEkskulQuota($pdo, $ekskul_id, (int)$ekskul['max_members'])) {
                    $pdo->rollBack();
                    $message = __tf('ekskul.index.msg.quota_full', ['name' => $ekskul['name']], 'Kuota anggota untuk ekstrakurikuler :name sudah penuh.');
                    $message_type = "error";
                } else {
                    $stmt_mem = $pdo->prepare("SELECT id, status FROM extracurricular_members WHERE extracurricular_id = ? AND student_id = ?");
                    $stmt_mem->execute([$ekskul_id, $user_id]);
                    $existing = $stmt_mem->fetch();
                    $is_mandatory = isEkskulMandatory($ekskul['category']);

                    if ($existing && $existing['status'] === 'aktif') {
                        $pdo->rollBack();
                        $message = __t('ekskul.index.msg.already_active', 'Anda sudah terdaftar aktif sebagai anggota ekstrakurikuler ini.');
                        $message_type = "error";
                    } elseif ($existing && $existing['status'] === 'menunggu') {
                        $pdo->rollBack();
                        $message = __t('ekskul.index.msg.awaiting_verification', 'Pendaftaran Anda masih menunggu verifikasi dari pembina.');
                        $message_type = "error";
                    } else {
                        $status_init = $is_mandatory ? 'aktif' : 'menunggu';

                        if ($existing) {
                            // Daftar ulang: pertahankan riwayat predikat & catatan pembina.
                            $up_st = $pdo->prepare("UPDATE extracurricular_members SET status = ?, joined_at = CURRENT_DATE(), updated_at = NOW() WHERE id = ?");
                            $up_st->execute([$status_init, $existing['id']]);
                        } else {
                            $stmt_ins = $pdo->prepare("
                                INSERT INTO extracurricular_members
                                (extracurricular_id, student_id, role, status, grade_predicate, joined_at)
                                VALUES (?, ?, 'anggota', ?, 'A', CURRENT_DATE())
                            ");
                            $stmt_ins->execute([$ekskul_id, $user_id, $status_init]);
                        }
                        $pdo->commit();
                        logActivity($pdo, 'JOIN_EKSKUL', "Siswa bergabung ke ekskul: " . $ekskul['name']);

                        if ($status_init === 'aktif') {
                            $message = __tf('ekskul.index.msg.joined_active', ['name' => $ekskul['name']], 'Selamat! Anda resmi terdaftar sebagai anggota :name.');
                        } else {
                            $message = __tf('ekskul.index.msg.joined_pending', ['name' => $ekskul['name']], 'Pendaftaran ke :name berhasil dikirim! Menunggu konfirmasi pembina.');
                        }
                        $message_type = "success";
                    }
                }
            } catch (PDOException $e_join) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = ((string)$e_join->getCode() === '23000')
                    ? __t('ekskul.index.msg.already_registered', 'Anda sudah terdaftar pada ekstrakurikuler ini.')
                    : __t('ekskul.index.msg.join_failed', 'Pendaftaran gagal diproses: ') . $e_join->getMessage();
                $message_type = "error";
            }
        }

        // 2. SISWA KELUAR / BATALKAN PENDAFTARAN EKSKUL PILIHAN
        elseif ($action === 'leave_ekskul' && $user_role === 'siswa') {
            $ekskul_id = (int)($_POST['ekskul_id'] ?? 0);

            $stmt_cat = $pdo->prepare("SELECT name, category FROM extracurriculars WHERE id = ?");
            $stmt_cat->execute([$ekskul_id]);
            $ek_info = $stmt_cat->fetch();

            if ($ek_info && isEkskulMandatory($ek_info['category'])) {
                $message = __t('ekskul.index.msg.mandatory_cannot_leave', 'Ekstrakurikuler Wajib tidak dapat ditinggalkan.');
                $message_type = "error";
            } else {
                // Nonaktifkan, bukan hapus, agar predikat & catatan rapor tetap tersimpan.
                $stmt_leave = $pdo->prepare("UPDATE extracurricular_members SET status = 'nonaktif', updated_at = NOW() WHERE extracurricular_id = ? AND student_id = ?");
                $stmt_leave->execute([$ekskul_id, $user_id]);
                logActivity($pdo, 'LEAVE_EKSKUL', "Siswa keluar dari ekskul ID #$ekskul_id (riwayat tetap tersimpan)");
                $message = __t('ekskul.index.msg.left', 'Anda telah keluar dari ekstrakurikuler tersebut. Riwayat nilai dan catatan pembina tetap tersimpan.');
                $message_type = "success";
            }
        }

        // 3. ADMIN / STAF / GURU MEMBUAT EKSKUL BARU
        elseif ($action === 'create_ekskul' && ($is_admin_or_staff || $is_teacher)) {
            $name        = trim($_POST['name'] ?? '');
            $code        = strtoupper(trim($_POST['code'] ?? ''));
            $category    = normalizeEkskulCategory($_POST['category'] ?? null);
            $instructor  = !empty($_POST['leader_instructor_id']) ? (int)$_POST['leader_instructor_id'] : null;
            $day         = trim($_POST['schedule_day'] ?? 'Jumat');
            $time        = trim($_POST['schedule_time'] ?? '15:30 - 17:00');
            $location    = trim($_POST['location'] ?? 'Lapangan Utama');
            $max_members = (int)($_POST['max_members'] ?? 40);
            $icon        = trim($_POST['logo_icon'] ?? 'fa-trophy');
            $desc        = trim($_POST['description'] ?? '');

            if (empty($name) || empty($code)) {
                $message = __t('ekskul.index.msg.name_code_required', 'Nama ekstrakurikuler dan kode unik wajib diisi.');
                $message_type = "error";
            } else {
                try {
                    $stmt_in = $pdo->prepare("
                        INSERT INTO extracurriculars 
                        (name, code, category, description, leader_instructor_id, schedule_day, schedule_time, location, max_members, logo_icon, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                    ");
                    $stmt_in->execute([$name, $code, $category, $desc, $instructor, $day, $time, $location, $max_members, $icon]);
                    logActivity($pdo, 'CREATE_EKSKUL', "Membuat ekstrakurikuler baru: $name ($code)");
                    $message = __tf('ekskul.index.msg.created', ['name' => $name], "Ekstrakurikuler ':name' berhasil ditambahkan ke sistem!");
                    $message_type = "success";
                } catch (PDOException $e_in) {
                    if (str_contains($e_in->getMessage(), 'Duplicate entry') || $e_in->getCode() == 23000) {
                        $message = __tf('ekskul.index.msg.code_used_hint', ['code' => $code], "Kode ekstrakurikuler ':code' sudah digunakan. Silakan gunakan kode lain.");
                    } else {
                        $message = __t('ekskul.index.msg.create_failed', 'Gagal menyimpan ekstrakurikuler: ') . $e_in->getMessage();
                    }
                    $message_type = "error";
                }
            }
        }

        // 4. TOGGLE STATUS AKTIF / NONAKTIF EKSKUL
        elseif ($action === 'toggle_active' && $is_admin_or_staff) {
            $ekskul_id = (int)($_POST['ekskul_id'] ?? 0);
            $current_st = (int)($_POST['current_status'] ?? 1);
            $new_st = ($current_st === 1) ? 0 : 1;

            $stmt_tog = $pdo->prepare("UPDATE extracurriculars SET is_active = ? WHERE id = ?");
            $stmt_tog->execute([$new_st, $ekskul_id]);
            logActivity($pdo, 'TOGGLE_EKSKUL', "Mengubah status aktif ekskul ID #$ekskul_id menjadi: $new_st");
            $message = __t('ekskul.index.msg.status_updated', 'Status aktif ekstrakurikuler berhasil diperbarui.');
            $message_type = "success";
        }

        // 5. EDIT DATA MASTER EKSKUL (ADMIN/STAF ATAU GURU PEMBINA)
        elseif ($action === 'edit_ekskul') {
            $ekskul_id   = (int)($_POST['ekskul_id'] ?? 0);
            $name        = trim($_POST['name'] ?? '');
            $code        = strtoupper(trim($_POST['code'] ?? ''));
            $category    = normalizeEkskulCategory($_POST['category'] ?? null);
            $instructor  = !empty($_POST['leader_instructor_id']) ? (int)$_POST['leader_instructor_id'] : null;
            $day         = trim($_POST['schedule_day'] ?? 'Jumat');
            $time        = trim($_POST['schedule_time'] ?? '15:30 - 17:00');
            $location    = trim($_POST['location'] ?? 'Lapangan Utama');
            $max_members = (int)($_POST['max_members'] ?? 40);
            $icon        = trim($_POST['logo_icon'] ?? 'fa-trophy');
            $desc        = trim($_POST['description'] ?? '');

            $stmt_perm = $pdo->prepare("SELECT * FROM extracurriculars WHERE id = ?");
            $stmt_perm->execute([$ekskul_id]);
            $target_ekskul = $stmt_perm->fetch();
            $can_edit = $target_ekskul && ($is_admin_or_staff || ($is_teacher && (int)$target_ekskul['leader_instructor_id'] === $user_id));

            $stmt_active_cnt = $pdo->prepare("SELECT COUNT(*) FROM extracurricular_members WHERE extracurricular_id = ? AND status = 'aktif'");
            $stmt_active_cnt->execute([$ekskul_id]);
            $active_count = (int)$stmt_active_cnt->fetchColumn();

            if (!$can_edit) {
                $message = __t('ekskul.index.msg.no_permission', 'Anda tidak berwenang mengubah data ekstrakurikuler ini.');
                $message_type = "error";
            } elseif (empty($name) || empty($code)) {
                $message = __t('ekskul.index.msg.name_code_required', 'Nama ekstrakurikuler dan kode unik wajib diisi.');
                $message_type = "error";
            } elseif ($max_members > 0 && $max_members < $active_count) {
                $message = __tf('ekskul.index.msg.capacity_too_small', ['count' => $active_count], 'Kapasitas maksimal tidak boleh lebih kecil dari jumlah anggota aktif saat ini (:count siswa).');
                $message_type = "error";
            } else {
                try {
                    $stmt_up_eks = $pdo->prepare("
                        UPDATE extracurriculars
                        SET name = ?, code = ?, category = ?, description = ?, leader_instructor_id = ?,
                            schedule_day = ?, schedule_time = ?, location = ?, max_members = ?, logo_icon = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt_up_eks->execute([$name, $code, $category, $desc, $instructor, $day, $time, $location, $max_members, $icon, $ekskul_id]);
                    logActivity($pdo, 'UPDATE_EKSKUL', "Memperbarui data ekstrakurikuler: $name ($code)");
                    $message = __tf('ekskul.index.msg.updated', ['name' => $name], "Data ekstrakurikuler ':name' berhasil diperbarui.");
                    $message_type = "success";
                } catch (PDOException $e_up) {
                    $message = ($e_up->getCode() == 23000)
                        ? __tf('ekskul.index.msg.code_used', ['code' => $code], "Kode ekstrakurikuler ':code' sudah digunakan.")
                        : __t('ekskul.index.msg.update_failed', 'Gagal memperbarui ekstrakurikuler: ') . $e_up->getMessage();
                    $message_type = "error";
                }
            }
        }

        // 6. HAPUS EKSKUL KOSONG (ADMIN/STAF SAJA)
        elseif ($action === 'delete_ekskul' && $is_admin_or_staff) {
            $ekskul_id = (int)($_POST['ekskul_id'] ?? 0);

            $stmt_c_mem = $pdo->prepare("SELECT COUNT(*) FROM extracurricular_members WHERE extracurricular_id = ?");
            $stmt_c_mem->execute([$ekskul_id]);
            $has_members = (int)$stmt_c_mem->fetchColumn();

            $stmt_c_act = $pdo->prepare("SELECT COUNT(*) FROM extracurricular_activities WHERE extracurricular_id = ?");
            $stmt_c_act->execute([$ekskul_id]);
            $has_activities = (int)$stmt_c_act->fetchColumn();

            $stmt_c_ach = $pdo->prepare("SELECT COUNT(*) FROM extracurricular_achievements WHERE extracurricular_id = ?");
            $stmt_c_ach->execute([$ekskul_id]);
            $has_achievements = (int)$stmt_c_ach->fetchColumn();

            if ($has_members + $has_activities + $has_achievements > 0) {
                $message = __t('ekskul.index.msg.cannot_delete', 'Ekstrakurikuler tidak dapat dihapus karena masih memiliki anggota, sesi latihan, atau prestasi. Nonaktifkan saja melalui tombol status.');
                $message_type = "error";
            } else {
                $stmt_del_eks = $pdo->prepare("DELETE FROM extracurriculars WHERE id = ?");
                $stmt_del_eks->execute([$ekskul_id]);
                logActivity($pdo, 'DELETE_EKSKUL', "Menghapus ekstrakurikuler kosong ID #$ekskul_id");
                $message = __t('ekskul.index.msg.deleted', 'Ekstrakurikuler kosong berhasil dihapus permanen.');
                $message_type = "success";
            }
        }
    }
}

// -------------------------------------------------------------
// AMBIL DATA & STATISTIK EKSTRAKURIKULER
// -------------------------------------------------------------
$filter_cat = $_GET['category'] ?? '';
$search_q   = trim($_GET['q'] ?? '');

$only_active = !$is_admin_or_staff; // Admin & Staf bisa lihat yang dinonaktifkan
$ekskul_list = getExtracurriculars($pdo, (!empty($filter_cat) ? $filter_cat : null), $only_active);

// Filter search di PHP jika ada
if (!empty($search_q)) {
    $ekskul_list = array_filter($ekskul_list, function($e) use ($search_q) {
        return stripos($e['name'], $search_q) !== false ||
               stripos($e['code'], $search_q) !== false ||
               stripos($e['location'], $search_q) !== false ||
               stripos($e['leader_name'] ?? '', $search_q) !== false;
    });
}

// Statistik Keseluruhan
$total_ekskul_cnt = (int)$pdo->query("SELECT COUNT(*) FROM extracurriculars WHERE is_active = 1")->fetchColumn();
$total_wajib_cnt  = (int)$pdo->query("SELECT COUNT(*) FROM extracurriculars WHERE is_active = 1 AND LOWER(category) = 'wajib'")->fetchColumn();
$total_pilihan_cnt= (int)$pdo->query("SELECT COUNT(*) FROM extracurriculars WHERE is_active = 1 AND LOWER(category) = 'pilihan'")->fetchColumn();
$total_members_cnt= (int)$pdo->query("SELECT COUNT(DISTINCT student_id) FROM extracurricular_members WHERE status = 'aktif'")->fetchColumn();
$total_achieve_cnt= (int)$pdo->query("SELECT COUNT(*) FROM extracurricular_achievements")->fetchColumn();

// Jika Siswa, ambil ekskul yang diikuti
$my_ekskul = [];
if ($user_role === 'siswa') {
    $my_ekskul = getStudentExtracurriculars($pdo, $user_id);
} elseif ($user_role === 'orang_tua') {
    // Ambil data ekskul anak-anak yang terhubung
    $stmt_child = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ?");
    $stmt_child->execute([$user_id]);
    $children_ids = $stmt_child->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($children_ids)) {
        $in_q = implode(',', array_map('intval', $children_ids));
        $my_ekskul = $pdo->query("
            SELECT em.*, e.name as ekskul_name, e.code as ekskul_code, e.category as ekskul_category,
                   e.schedule_day, e.schedule_time, e.location, e.logo_icon,
                   u_st.name as student_name, u_st.nisn, c.name as class_name,
                   u_lead.name as leader_name
            FROM extracurricular_members em
            JOIN extracurriculars e ON em.extracurricular_id = e.id
            JOIN users u_st ON em.student_id = u_st.id
            LEFT JOIN classes c ON u_st.class_id = c.id
            LEFT JOIN users u_lead ON e.leader_instructor_id = u_lead.id
            WHERE em.student_id IN ($in_q)
            ORDER BY u_st.name ASC, e.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Ambil daftar guru untuk dropdown pembina di form
$teachers = [];
if ($is_admin_or_staff || $is_teacher) {
    $teachers = $pdo->query("SELECT id, name, nip FROM users WHERE role IN ('guru', 'administrator', 'staf') ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
}

$page_title = __t('ekskul.index.page_title', 'Ekstrakurikuler & Prestasi Siswa');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Top Header Banner & Actions -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs text-slate-400 mb-1">
                <a href="../index.php" class="hover:text-blue-400 transition">Dashboard</a>
                <span><i class="fa-solid fa-chevron-right text-[10px]"></i></span>
                <span class="text-amber-400 font-medium"><?= htmlspecialchars(__t('ekskul.index.breadcrumb', 'Ekstrakurikuler & Prestasi')) ?></span>
            </div>
            <h1 class="text-2xl font-bold tracking-tight text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-gradient-to-tr from-amber-500 via-orange-500 to-yellow-400 text-white shadow-lg shadow-amber-500/25">
                    <i class="fa-solid fa-trophy text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('ekskul.index.title', 'Ekstrakurikuler & Pengembangan Bakat')) ?>
            </h1>
            <p class="text-xs text-slate-400 mt-1">
                <?= htmlspecialchars(__t('ekskul.index.subtitle', 'Wadah pembinaan minat, bakat, kepemimpinan karakter, dan portofolio prestasi kompetisi civitas sekolah.')) ?>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <!-- Link ke Galeri Prestasi -->
            <a href="achievements.php" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 border border-white/10 text-xs font-semibold text-amber-300 hover:text-white transition shadow-sm">
                <i class="fa-solid fa-medal text-amber-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.index.gallery_link', 'Galeri Prestasi & Juara')) ?></span>
            </a>

            <!-- Tombol Buat Ekskul Baru (Admin, Staf, Guru) -->
            <?php if ($is_admin_or_staff || $is_teacher): ?>
                <button type="button" onclick="openModal('createEkskulModal')"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
                    <i class="fa-solid fa-plus"></i>
                    <span><?= htmlspecialchars(__t('ekskul.index.add_new', 'Tambah Ekskul Baru')) ?></span>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Alert Notifikasi -->
    <?php if (!empty($message)): ?>
        <div class="p-4 rounded-2xl border text-xs font-medium flex items-center justify-between gap-3 <?= $message_type === 'success' ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-300' : 'bg-rose-500/10 border-rose-500/30 text-rose-300' ?>">
            <div class="flex items-center gap-2.5">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-base"></i>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <button type="button" onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>
    <?php endif; ?>

    <!-- 4 Metrik Statistik Utama -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="p-4 rounded-2xl bg-slate-900/80 border border-white/10 shadow-sm relative overflow-hidden group">
            <div class="absolute -right-4 -bottom-4 w-16 h-16 rounded-full bg-blue-500/5 group-hover:scale-125 transition-transform"></div>
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('ekskul.index.metric.total', 'Total Ekskul')) ?></p>
                    <p class="text-2xl font-extrabold text-white mt-1"><?= $total_ekskul_cnt ?></p>
                    <p class="text-[10px] text-blue-400 font-medium mt-0.5"><?= $total_wajib_cnt ?> <?= htmlspecialchars(__t('ekskul.index.category.wajib', 'Wajib')) ?> • <?= $total_pilihan_cnt ?> <?= htmlspecialchars(__t('ekskul.index.category.pilihan', 'Pilihan')) ?></p>
                </div>
                <div class="h-10 w-10 rounded-xl bg-blue-500/10 border border-blue-500/20 flex items-center justify-center text-blue-400 text-lg">
                    <i class="fa-solid fa-shapes"></i>
                </div>
            </div>
        </div>

        <div class="p-4 rounded-2xl bg-slate-900/80 border border-white/10 shadow-sm relative overflow-hidden group">
            <div class="absolute -right-4 -bottom-4 w-16 h-16 rounded-full bg-emerald-500/5 group-hover:scale-125 transition-transform"></div>
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('ekskul.index.metric.active_students', 'Siswa Aktif')) ?></p>
                    <p class="text-2xl font-extrabold text-white mt-1"><?= $total_members_cnt ?></p>
                    <p class="text-[10px] text-emerald-400 font-medium mt-0.5"><?= htmlspecialchars(__t('ekskul.index.metric.active_students_desc', 'Partisipan terdaftar')) ?></p>
                </div>
                <div class="h-10 w-10 rounded-xl bg-emerald-500/10 border border-emerald-500/20 flex items-center justify-center text-emerald-400 text-lg">
                    <i class="fa-solid fa-users"></i>
                </div>
            </div>
        </div>

        <div class="p-4 rounded-2xl bg-slate-900/80 border border-white/10 shadow-sm relative overflow-hidden group">
            <div class="absolute -right-4 -bottom-4 w-16 h-16 rounded-full bg-amber-500/5 group-hover:scale-125 transition-transform"></div>
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('ekskul.index.metric.achievements', 'Prestasi Terdata')) ?></p>
                    <p class="text-2xl font-extrabold text-white mt-1"><?= $total_achieve_cnt ?></p>
                    <p class="text-[10px] text-amber-400 font-medium mt-0.5"><?= htmlspecialchars(__t('ekskul.index.metric.achievements_desc', 'Kejuaraan resmi')) ?></p>
                </div>
                <div class="h-10 w-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400 text-lg">
                    <i class="fa-solid fa-award"></i>
                </div>
            </div>
        </div>

        <div class="p-4 rounded-2xl bg-slate-900/80 border border-white/10 shadow-sm relative overflow-hidden group">
            <div class="absolute -right-4 -bottom-4 w-16 h-16 rounded-full bg-purple-500/5 group-hover:scale-125 transition-transform"></div>
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('ekskul.index.metric.grades', 'Nilai Rapor')) ?></p>
                    <p class="text-2xl font-extrabold text-white mt-1"><?= htmlspecialchars(__t('ekskul.index.metric.automatic', 'Otomatis')) ?></p>
                    <p class="text-[10px] text-purple-400 font-medium mt-0.5"><?= htmlspecialchars(__t('ekskul.index.metric.grades_desc', 'Sinkron E-Rapor')) ?></p>
                </div>
                <div class="h-10 w-10 rounded-xl bg-purple-500/10 border border-purple-500/20 flex items-center justify-center text-purple-400 text-lg">
                    <i class="fa-solid fa-file-invoice"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- KHUSUS SISWA & ORANG TUA: DAFTAR EKSKUL YANG DIIKUTI SAYA / ANAK -->
    <?php if ($user_role === 'siswa' || $user_role === 'orang_tua'): ?>
        <div class="rounded-3xl border border-amber-500/20 bg-gradient-to-b from-amber-500/5 via-slate-900/90 to-slate-900/90 p-5 shadow-xl">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                <div class="flex items-center gap-3">
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400 border border-amber-500/30">
                        <i class="fa-solid fa-id-badge text-sm"></i>
                    </span>
                    <div>
                        <h2 class="text-sm font-bold text-white">
                            <?= $user_role === 'siswa' ? __t('ekskul.index.my.title_student', 'Ekstrakurikuler yang Saya Ikuti') : __t('ekskul.index.my.title_parent', 'Kegiatan Ekstrakurikuler Siswa (Anak)') ?>
                        </h2>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('ekskul.index.my.subtitle', 'Pantau jadwal latihan rutin, persentase kehadiran, dan predikat nilai perkembangan.')) ?></p>
                    </div>
                </div>
                <a href="achievements.php" class="text-xs font-semibold text-amber-400 hover:text-amber-300 flex items-center gap-1.5 self-start sm:self-auto">
                    <span><?= htmlspecialchars(__t('ekskul.index.my.portfolio_link', 'Lihat Portofolio Piagam')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[10px]"></i>
                </a>
            </div>

            <?php if (empty($my_ekskul)): ?>
                <div class="rounded-2xl border border-white/5 bg-slate-950/40 p-6 text-center">
                    <i class="fa-solid fa-circle-info text-2xl text-slate-500 mb-2"></i>
                    <p class="text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('ekskul.index.my.empty_title', 'Belum ada ekstrakurikuler yang diikuti.')) ?></p>
                    <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('ekskul.index.my.empty_hint', 'Silakan pilih ekstrakurikuler di bawah ini dan klik tombol "Daftar Ekskul".')) ?></p>
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3.5">
                    <?php foreach ($my_ekskul as $me): 
                        $status_badge = match($me['status']) {
                            'aktif'   => 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
                            'menunggu'=> 'bg-amber-500/15 text-amber-300 border-amber-500/30',
                            'ditolak' => 'bg-rose-500/15 text-rose-300 border-rose-500/30',
                            default   => 'bg-slate-800 text-slate-400 border-slate-700'
                        };
                    ?>
                        <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-4 flex flex-col justify-between hover:border-amber-500/40 transition group">
                            <div>
                                <div class="flex items-start justify-between gap-2">
                                    <div class="flex items-center gap-2.5">
                                        <div class="h-9 w-9 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400 text-sm">
                                            <i class="fa-solid <?= htmlspecialchars($me['logo_icon'] ?: 'fa-trophy') ?>"></i>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-xs font-bold text-white truncate"><?= htmlspecialchars($me['ekskul_name']) ?></p>
                                            <span class="text-[10px] text-slate-400"><?= htmlspecialchars($me['ekskul_code']) ?> • <?= ucfirst(normalizeEkskulCategory($me['ekskul_category'])) ?></span>
                                        </div>
                                    </div>
                                    <span class="text-[9px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-full border <?= $status_badge ?>">
                                        <?= ucfirst($me['status']) ?>
                                    </span>
                                </div>

                                <?php if ($user_role === 'orang_tua' && !empty($me['student_name'])): ?>
                                    <div class="mt-2.5 px-2.5 py-1.5 rounded-xl bg-white/5 border border-white/5 text-[11px] flex items-center justify-between">
                                        <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.index.my.child', 'Anak:')) ?></span>
                                        <span class="font-semibold text-slate-200"><?= htmlspecialchars($me['student_name']) ?> (<?= htmlspecialchars($me['class_name'] ?? __t('ekskul.index.student_fallback', 'Siswa')) ?>)</span>
                                    </div>
                                <?php endif; ?>

                                <div class="mt-3 space-y-1.5 text-[11px]">
                                    <div class="flex items-center gap-2 text-slate-300">
                                        <i class="fa-regular fa-clock text-amber-400 w-3.5 text-center"></i>
                                        <span><?= htmlspecialchars($me['schedule_day']) ?>, <?= htmlspecialchars($me['schedule_time']) ?></span>
                                    </div>
                                    <div class="flex items-center gap-2 text-slate-300">
                                        <i class="fa-solid fa-location-dot text-amber-400 w-3.5 text-center"></i>
                                        <span class="truncate"><?= htmlspecialchars($me['location']) ?></span>
                                    </div>
                                    <div class="flex items-center gap-2 text-slate-400">
                                        <i class="fa-solid fa-user-tie text-slate-500 w-3.5 text-center"></i>
                                        <span class="truncate"><?= htmlspecialchars(__tf('ekskul.index.supervisor', ['name' => $me['leader_name'] ?? __t('ekskul.index.teacher_fallback', 'Guru Pembina')], 'Pembina: :name')) ?></span>
                                    </div>
                                    <?php if (isset($me['total_activities'])): 
                                        $att_pct = ((int)$me['total_activities'] > 0) ? round(((int)$me['total_attended'] / (int)$me['total_activities']) * 100) : 0;
                                    ?>
                                        <div class="flex items-center gap-2 text-slate-400">
                                            <i class="fa-solid fa-calendar-check text-slate-500 w-3.5 text-center"></i>
                                            <span><?= htmlspecialchars(__tf('ekskul.index.attendance_summary', ['percent' => $att_pct, 'attended' => (int)$me['total_attended'], 'total' => (int)$me['total_activities']], 'Kehadiran: :percent% (:attended/:total sesi)')) ?></span>
                                        </div>
                                        <div class="flex items-center gap-2 text-slate-400">
                                            <i class="fa-solid fa-star text-slate-500 w-3.5 text-center"></i>
                                            <span><?= htmlspecialchars(__t('ekskul.index.predicate', 'Predikat:')) ?> <strong class="text-blue-300"><?= htmlspecialchars($me['grade_predicate'] ?: 'A') ?></strong> (<?= htmlspecialchars(getEkskulPredicateLabel($me['grade_predicate'])) ?>)</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="mt-4 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                                <div class="text-[11px]">
                                    <span class="text-slate-400">Peran:</span>
                                    <span class="font-bold text-amber-300 uppercase ml-1"><?= htmlspecialchars($me['role']) ?></span>
                                </div>
                                <div class="flex items-center gap-2">
                                    <a href="detail.php?id=<?= $me['extracurricular_id'] ?>" 
                                       class="px-3 py-1.5 rounded-xl bg-white/10 hover:bg-white/20 text-[11px] font-semibold text-white transition">
                                        <?= htmlspecialchars(__t('ekskul.index.my.detail_session', 'Detail Sesi')) ?>
                                    </a>
                                    <?php if ($user_role === 'siswa' && $me['status'] === 'aktif'): ?>
                                        <a href="print_certificate.php?member_id=<?= $me['id'] ?>" target="_blank"
                                           class="p-1.5 rounded-xl text-amber-400 hover:text-amber-300 hover:bg-amber-500/10 transition" title="<?= htmlspecialchars(__t('ekskul.index.title.print_member_cert', 'Cetak Sertifikat Keaktifan'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-certificate text-xs"></i>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($user_role === 'siswa' && !isEkskulMandatory($me['ekskul_category'])): ?>
                                        <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('ekskul.index.confirm.leave', 'Apakah Anda yakin ingin membatalkan/keluar dari ekstrakurikuler ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="leave_ekskul">
                                            <input type="hidden" name="ekskul_id" value="<?= $me['extracurricular_id'] ?>">
                                            <button type="submit" class="p-1.5 rounded-xl text-slate-400 hover:text-rose-400 hover:bg-rose-500/10 transition" title="<?= htmlspecialchars(__t('ekskul.index.title.leave', 'Batal / Keluar'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-arrow-right-from-bracket text-xs"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- DAFTAR KATALOG SELURUH EKSTRAKURIKULER -->
    <div class="space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-white flex items-center gap-2">
                    <i class="fa-solid fa-shapes text-blue-400"></i>
                    <span><?= htmlspecialchars(__t('ekskul.index.catalog.title', 'Katalog Ekstrakurikuler Sekolah')) ?></span>
                </h2>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('ekskul.index.catalog.subtitle', 'Daftar cabang kegiatan dan organisasi ekstrakurikuler resmi satuan pendidikan.')) ?></p>
            </div>

            <!-- Filter Kategori & Search Bar -->
            <div class="flex flex-wrap items-center gap-2">
                <form method="GET" class="flex items-center gap-2">
                    <?php if (!empty($filter_cat)): ?>
                        <input type="hidden" name="category" value="<?= htmlspecialchars($filter_cat) ?>">
                    <?php endif; ?>
                    <div class="relative">
                        <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="<?= htmlspecialchars(__t('ekskul.index.catalog.search_placeholder', 'Cari ekskul / pembina...'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-48 bg-slate-950 border border-white/10 rounded-xl pl-8 pr-3 py-1.5 text-xs text-slate-200 placeholder:text-slate-500 focus:outline-none focus:border-blue-500">
                        <i class="fa-solid fa-magnifying-glass absolute left-3 top-2.5 text-[11px] text-slate-500"></i>
                    </div>
                    <button type="submit" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-slate-300 transition"><?= htmlspecialchars(__t('ekskul.index.catalog.search_btn', 'Cari')) ?></button>
                </form>
                <a href="index.php" class="px-3 py-1.5 rounded-xl text-xs font-semibold transition <?= empty($filter_cat) ? 'bg-blue-600 text-white shadow-sm' : 'bg-slate-800 text-slate-300 hover:bg-slate-700' ?>">
                    <?= htmlspecialchars(__t('ekskul.index.catalog.filter_all', 'Semua')) ?>
                </a>
                <a href="index.php?category=wajib" class="px-3 py-1.5 rounded-xl text-xs font-semibold transition <?= strtolower($filter_cat) === 'wajib' ? 'bg-indigo-600 text-white shadow-sm' : 'bg-slate-800 text-slate-300 hover:bg-slate-700' ?>">
                    <?= htmlspecialchars(__t('ekskul.index.category.wajib', 'Wajib')) ?>
                </a>
                <a href="index.php?category=pilihan" class="px-3 py-1.5 rounded-xl text-xs font-semibold transition <?= strtolower($filter_cat) === 'pilihan' ? 'bg-emerald-600 text-white shadow-sm' : 'bg-slate-800 text-slate-300 hover:bg-slate-700' ?>">
                    <?= htmlspecialchars(__t('ekskul.index.category.pilihan', 'Pilihan')) ?>
                </a>
            </div>
        </div>

        <?php if (empty($ekskul_list)): ?>
            <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-12 text-center">
                <i class="fa-solid fa-folder-open text-4xl text-slate-500 mb-3"></i>
                <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('ekskul.index.catalog.empty_title', 'Tidak Ada Data Ekstrakurikuler')) ?></h3>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('ekskul.index.catalog.empty_hint', 'Belum ada ekstrakurikuler yang sesuai dengan filter atau kata kunci pencarian Anda.')) ?></p>
            </div>
        <?php else: ?>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                <?php foreach ($ekskul_list as $ek): 
                    $curr_members = (int)$ek['active_members_count'];
                    $max_cap      = (int)$ek['max_members'];
                    $pct_filled   = ($max_cap > 0) ? min(100, round(($curr_members / $max_cap) * 100)) : 0;
                    $is_full      = ($max_cap > 0 && $curr_members >= $max_cap);

                    // Cek apakah siswa yang sedang login sudah terdaftar
                    $already_joined = false;
                    $join_status = '';
                    if ($user_role === 'siswa') {
                        foreach ($my_ekskul as $mk) {
                            if ((int)$mk['extracurricular_id'] === (int)$ek['id']) {
                                $join_status = $mk['status'];
                                $already_joined = in_array($mk['status'], ['aktif', 'menunggu'], true);
                                break;
                            }
                        }
                    }
                ?>
                    <div class="rounded-3xl border border-white/10 bg-slate-900/90 p-5 flex flex-col justify-between hover:border-blue-500/40 transition-all duration-200 shadow-lg relative group">
                        
                        <!-- Top Card Header -->
                        <div>
                            <div class="flex items-start justify-between gap-3">
                                <div class="h-12 w-12 rounded-2xl bg-gradient-to-tr from-slate-800 to-slate-700 border border-white/10 flex items-center justify-center text-amber-400 text-xl shadow-md group-hover:scale-105 transition-transform">
                                    <i class="fa-solid <?= htmlspecialchars($ek['logo_icon'] ?: 'fa-trophy') ?>"></i>
                                </div>
                                <div class="flex flex-col items-end gap-1">
                                    <span class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full border <?= isEkskulMandatory($ek['category']) ? 'bg-indigo-500/15 text-indigo-300 border-indigo-500/30' : 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' ?>">
                                        <?= strtoupper(normalizeEkskulCategory($ek['category'])) ?>
                                    </span>
                                    <?php if ($is_admin_or_staff && (int)$ek['is_active'] === 0): ?>
                                        <span class="text-[8px] font-bold uppercase tracking-wider px-1.5 py-0.5 rounded bg-rose-500/20 text-rose-300 border border-rose-500/30">
                                            <?= htmlspecialchars(__t('ekskul.index.badge.inactive', 'Nonaktif')) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="mt-3.5">
                                <h3 class="text-sm font-bold text-white group-hover:text-blue-400 transition truncate" title="<?= htmlspecialchars($ek['name']) ?>">
                                    <?= htmlspecialchars($ek['name']) ?>
                                </h3>
                                <p class="text-[10px] text-slate-400 font-mono mt-0.5"><?= htmlspecialchars($ek['code']) ?></p>
                            </div>

                            <p class="text-[11px] text-slate-300 mt-2 line-clamp-2 leading-relaxed" title="<?= htmlspecialchars($ek['description'] ?? '') ?>">
                                <?= htmlspecialchars($ek['description'] ?: __t('ekskul.index.card.desc_fallback', 'Kegiatan ekstrakurikuler pembinaan bakat dan minat siswa.')) ?>
                            </p>

                            <!-- Jadwal & Lokasi -->
                            <div class="mt-3.5 space-y-1.5 text-[11px] bg-slate-950/50 p-2.5 rounded-xl border border-white/5">
                                <div class="flex items-center gap-2 text-slate-300">
                                    <i class="fa-regular fa-calendar-check text-blue-400 w-3 text-center"></i>
                                    <span><?= htmlspecialchars($ek['schedule_day']) ?>, <?= htmlspecialchars($ek['schedule_time']) ?></span>
                                </div>
                                <div class="flex items-center gap-2 text-slate-300">
                                    <i class="fa-solid fa-location-dot text-rose-400 w-3 text-center"></i>
                                    <span class="truncate"><?= htmlspecialchars($ek['location']) ?></span>
                                </div>
                                <div class="flex items-center gap-2 text-slate-400">
                                    <i class="fa-solid fa-chalkboard-user text-amber-400 w-3 text-center"></i>
                                    <span class="truncate"><?= htmlspecialchars($ek['leader_name'] ?? __t('ekskul.index.card.supervisor_fallback', 'Belum Ditentukan')) ?></span>
                                </div>
                            </div>

                            <!-- Kuota Kapasitas -->
                            <div class="mt-3">
                                <div class="flex items-center justify-between text-[10px] text-slate-400 mb-1">
                                    <span><?= htmlspecialchars(__t('ekskul.index.card.capacity', 'Kapasitas Anggota')) ?></span>
                                    <span class="font-bold <?= $is_full ? 'text-rose-400' : 'text-slate-300' ?>">
                                        <?= $curr_members ?> / <?= $max_cap ?> <?= htmlspecialchars(__t('ekskul.index.card.students_unit', 'Siswa')) ?>
                                    </span>
                                </div>
                                <div class="h-1.5 w-full bg-slate-800 rounded-full overflow-hidden">
                                    <div class="h-full <?= $is_full ? 'bg-rose-500' : 'bg-gradient-to-r from-blue-500 to-emerald-500' ?>" style="width: <?= $pct_filled ?>%"></div>
                                </div>
                            </div>
                        </div>

                        <!-- Card Footer Action Buttons -->
                        <div class="mt-5 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                            <a href="detail.php?id=<?= $ek['id'] ?>" class="flex-1 text-center py-2 px-3 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-white transition">
                                <i class="fa-solid fa-eye text-slate-400 mr-1"></i> Detail
                            </a>

                            <?php if ($user_role === 'siswa'): ?>
                                <?php if ($already_joined): ?>
                                    <span class="px-3 py-2 rounded-xl text-[11px] font-bold <?= $join_status === 'menunggu' ? 'bg-amber-500/10 text-amber-400 border border-amber-500/20' : 'bg-emerald-500/10 text-emerald-400 border border-emerald-500/20' ?>">
                                        <i class="fa-solid <?= $join_status === 'menunggu' ? 'fa-hourglass-half' : 'fa-check' ?> mr-1"></i> <?= $join_status === 'menunggu' ? htmlspecialchars(__t('ekskul.index.card.join_pending', 'Menunggu')) : htmlspecialchars(__t('ekskul.index.card.join_registered', 'Terdaftar')) ?>
                                    </span>
                                <?php elseif ($is_full): ?>
                                    <span class="px-3 py-2 rounded-xl text-[11px] font-bold bg-rose-500/10 text-rose-400 border border-rose-500/20">
                                        <?= htmlspecialchars(__t('ekskul.index.card.full', 'Penuh')) ?>
                                    </span>
                                <?php else: ?>
                                    <form method="POST">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="join_ekskul">
                                        <input type="hidden" name="ekskul_id" value="<?= $ek['id'] ?>">
                                        <button type="submit" class="py-2 px-3 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white transition shadow-sm cursor-pointer">
                                            <?= htmlspecialchars(__t('ekskul.index.card.join', 'Daftar')) ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($is_admin_or_staff || ($is_teacher && (int)($ek['leader_instructor_id'] ?? 0) === $user_id)): ?>
                                <button type="button" onclick="editEkskul(<?= htmlspecialchars(json_encode($ek), ENT_QUOTES, 'UTF-8') ?>)"
                                        class="p-2 rounded-xl text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer" title="<?= htmlspecialchars(__t('ekskul.index.title.edit', 'Edit Data Ekskul'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen-to-square text-sm"></i>
                                </button>
                            <?php endif; ?>

                            <?php if ($is_admin_or_staff): ?>
                                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('ekskul.index.confirm.toggle', 'Ubah status keaktifan ekstrakurikuler ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="ekskul_id" value="<?= $ek['id'] ?>">
                                    <input type="hidden" name="current_status" value="<?= (int)$ek['is_active'] ?>">
                                    <button type="submit" class="p-2 rounded-xl text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer" title="<?= (int)$ek['is_active'] === 1 ? htmlspecialchars(__t('ekskul.index.btn.deactivate', 'Nonaktifkan'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(__t('ekskul.index.btn.activate', 'Aktifkan'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid <?= (int)$ek['is_active'] === 1 ? 'fa-toggle-on text-emerald-400' : 'fa-toggle-off text-slate-500' ?> text-base"></i>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

</div>

<!-- ============================================================== -->
<!-- MODAL: TAMBAH EKSTRAKURIKULER BARU (ADMIN / STAF / GURU) -->
<!-- ============================================================== -->
<?php if ($is_admin_or_staff || $is_teacher): ?>
<div id="createEkskulModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-lg w-full p-6 shadow-2xl space-y-4 max-h-[90vh] overflow-y-auto custom-scrollbar">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/20 text-blue-400">
                    <i class="fa-solid fa-shapes text-sm"></i>
                </span>
                <?= htmlspecialchars(__t('ekskul.index.modal.create_title', 'Tambah Ekstrakurikuler Baru')) ?>
            </h3>
            <button type="button" onclick="closeModal('createEkskulModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark text-lg"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_ekskul">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.name', 'Nama Ekstrakurikuler')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('ekskul.index.placeholder.name', 'Contoh: Robotik & Coding Club'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.code', 'Kode Unik')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="code" required placeholder="<?= htmlspecialchars(__t('ekskul.index.placeholder.code', 'Contoh: EKS-ROB'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 uppercase focus:outline-none focus:border-blue-500">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.category', 'Kategori Sifat')) ?></label>
                    <select name="category" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                        <option value="pilihan"><?= htmlspecialchars(__t('ekskul.index.category.pilihan_full', 'Pilihan (Minat & Bakat)')) ?></option>
                        <option value="wajib"><?= htmlspecialchars(__t('ekskul.index.category.wajib_full', 'Wajib (Kepanduan/Pramuka)')) ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.supervisor', 'Guru Pembina / Pelatih')) ?></label>
                <select name="leader_instructor_id" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                    <option value="">-- <?= htmlspecialchars(__t('ekskul.index.option.select_supervisor', 'Pilih Guru Pembina')) ?> --</option>
                    <?php foreach ($teachers as $t): ?>
                        <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['name']) ?> <?= !empty($t['nip']) ? '('.htmlspecialchars($t['nip']).')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.schedule_day', 'Hari Latihan')) ?></label>
                    <select name="schedule_day" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                        <option value="Senin">Senin</option>
                        <option value="Selasa">Selasa</option>
                        <option value="Rabu">Rabu</option>
                        <option value="Kamis">Kamis</option>
                        <option value="Jumat" selected>Jumat</option>
                        <option value="Sabtu">Sabtu</option>
                        <option value="Minggu">Minggu</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.schedule_time', 'Jam Pelaksanaan')) ?></label>
                    <input type="text" name="schedule_time" value="15:30 - 17:00" placeholder="15:30 - 17:00"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.location', 'Lokasi Latihan / Ruangan')) ?></label>
                    <input type="text" name="location" value="Lapangan Utama" placeholder="Contoh: Lab Komputer 1"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.max_members', 'Kapasitas Maksimal (Kuota)')) ?></label>
                    <input type="number" name="max_members" value="40" min="5" max="200"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1">Font Awesome Icon (Class)</label>
                <input type="text" name="logo_icon" value="fa-trophy" placeholder="Contoh: fa-futbol, fa-flag, fa-laptop-code"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.description', 'Deskripsi Singkat & Visi Kegiatan')) ?></label>
                <textarea name="description" rows="3" placeholder="<?= htmlspecialchars(__t('ekskul.index.placeholder.description', 'Jelaskan fokus kegiatan dan kompetensi yang dilatih...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200 focus:outline-none focus:border-blue-500"></textarea>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('createEkskulModal')"
                        class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-white transition">
                    <?= htmlspecialchars(__t('ekskul.index.btn.cancel', 'Batal')) ?>
                </button>
                <button type="submit"
                        class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition">
                    <?= htmlspecialchars(__t('ekskul.index.btn.save_create', 'Simpan Ekstrakurikuler')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($is_admin_or_staff || $is_teacher): ?>
<!-- MODAL: EDIT / HAPUS EKSTRAKURIKULER -->
<div id="editEkskulModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-lg w-full p-6 shadow-2xl space-y-4 max-h-[90vh] overflow-y-auto custom-scrollbar">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400">
                    <i class="fa-solid fa-pen-to-square text-sm"></i>
                </span>
                <?= htmlspecialchars(__t('ekskul.index.modal.edit_title', 'Edit Data Ekstrakurikuler')) ?>
            </h3>
            <button type="button" onclick="closeModal('editEkskulModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark text-lg"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="edit_ekskul">
            <input type="hidden" name="ekskul_id" id="edit_ekskul_id">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.name', 'Nama Ekstrakurikuler')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="name" id="edit_name" required
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.code', 'Kode Unik')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="code" id="edit_code" required
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 uppercase focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.category', 'Kategori Sifat')) ?></label>
                    <select name="category" id="edit_category" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                        <option value="pilihan"><?= htmlspecialchars(__t('ekskul.index.category.pilihan_full', 'Pilihan (Minat & Bakat)')) ?></option>
                        <option value="wajib"><?= htmlspecialchars(__t('ekskul.index.category.wajib_full', 'Wajib (Kepanduan/Pramuka)')) ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.supervisor', 'Guru Pembina / Pelatih')) ?></label>
                <select name="leader_instructor_id" id="edit_leader" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                    <option value="">-- <?= htmlspecialchars(__t('ekskul.index.option.select_supervisor', 'Pilih Guru Pembina')) ?> --</option>
                    <?php foreach ($teachers as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['name']) ?> <?= !empty($t['nip']) ? '(' . htmlspecialchars($t['nip']) . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.schedule_day', 'Hari Latihan')) ?></label>
                    <select name="schedule_day" id="edit_day" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                        <?php foreach (['Senin','Selasa','Rabu','Kamis','Jumat','Sabtu','Minggu'] as $d): ?>
                            <option value="<?= $d ?>"><?= $d ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.schedule_time', 'Jam Pelaksanaan')) ?></label>
                    <input type="text" name="schedule_time" id="edit_time"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.location', 'Lokasi Latihan / Ruangan')) ?></label>
                    <input type="text" name="location" id="edit_location"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.max_members', 'Kapasitas Maksimal (Kuota)')) ?></label>
                    <input type="number" name="max_members" id="edit_max" min="0" max="500"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1">Font Awesome Icon (Class)</label>
                <input type="text" name="logo_icon" id="edit_icon"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.index.field.description', 'Deskripsi Singkat & Visi Kegiatan')) ?></label>
                <textarea name="description" id="edit_desc" rows="3"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200 focus:outline-none focus:border-amber-500"></textarea>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-between gap-2">
                <?php if ($is_admin_or_staff): ?>
                    <button type="button" onclick="deleteEkskul()"
                            class="px-3 py-2 rounded-xl bg-rose-500/10 hover:bg-rose-500/20 border border-rose-500/30 text-xs font-semibold text-rose-300 transition">
                        <i class="fa-solid fa-trash-can mr-1"></i> <?= htmlspecialchars(__t('ekskul.index.btn.delete', 'Hapus')) ?>
                    </button>
                <?php else: ?>
                    <span></span>
                <?php endif; ?>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="closeModal('editEkskulModal')"
                            class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-white transition">
                        <?= htmlspecialchars(__t('ekskul.index.btn.cancel', 'Batal')) ?>
                    </button>
                    <button type="submit"
                            class="px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white shadow-lg shadow-amber-500/25 transition">
                        <?= htmlspecialchars(__t('ekskul.index.btn.save_changes', 'Simpan Perubahan')) ?>
                    </button>
                </div>
            </div>
        </form>

        <?php if ($is_admin_or_staff): ?>
            <form method="POST" id="deleteEkskulForm" class="hidden" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('ekskul.index.confirm.delete', 'Hapus permanen ekstrakurikuler ini? Tindakan ini hanya diizinkan jika belum ada anggota, sesi, atau prestasi.')), ENT_QUOTES, 'UTF-8') ?>);">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_ekskul">
                <input type="hidden" name="ekskul_id" id="delete_ekskul_id">
            </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<script>
function openModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.remove('hidden');
    }
}
function closeModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.add('hidden');
    }
}
function editEkskul(data) {
    document.getElementById('edit_ekskul_id').value = data.id;
    document.getElementById('edit_name').value = data.name || '';
    document.getElementById('edit_code').value = data.code || '';
    document.getElementById('edit_category').value = String(data.category || 'pilihan').toLowerCase();
    document.getElementById('edit_leader').value = data.leader_instructor_id || '';
    document.getElementById('edit_day').value = data.schedule_day || 'Jumat';
    document.getElementById('edit_time').value = data.schedule_time || '';
    document.getElementById('edit_location').value = data.location || '';
    document.getElementById('edit_max').value = data.max_members || 0;
    document.getElementById('edit_icon').value = data.logo_icon || 'fa-trophy';
    document.getElementById('edit_desc').value = data.description || '';
    const delId = document.getElementById('delete_ekskul_id');
    if (delId) delId.value = data.id;
    openModal('editEkskulModal');
}
function deleteEkskul() {
    const form = document.getElementById('deleteEkskulForm');
    if (form) form.requestSubmit();
}
</script>

<?php
require_once __DIR__ . "/../includes/footer.php";
?>
