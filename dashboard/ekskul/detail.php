<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/upload_helper.php";

requireLogin();

initEkskulTables($pdo);

$user_id   = (int)$_SESSION['user_id'];
$user_name = $_SESSION['user_name'] ?? 'Pengguna';
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_admin_or_staff = in_array($user_role, ['administrator', 'staf'], true);

$ekskul_id = (int)($_GET['id'] ?? 0);
if ($ekskul_id <= 0) {
    header("Location: index.php?error=invalid_id");
    exit;
}

$ekskul = getExtracurricularById($pdo, $ekskul_id);
if (!$ekskul) {
    header("Location: index.php?error=not_found");
    exit;
}

// Cek apakah user adalah pembina ekskul ini
$is_this_leader = ($user_role === 'guru' && (int)$ekskul['leader_instructor_id'] === $user_id);
$can_manage     = ($is_admin_or_staff || $is_this_leader);

$message = "";
$message_type = "";
$active_tab = $_GET['tab'] ?? 'anggota';

if (!empty($_GET['error'])) {
    $detail_error_map = [
        'unauthorized' => __t('ekskul.detail.err.unauthorized', 'Anda tidak memiliki hak akses untuk tindakan tersebut.'),
        'not_found'    => __t('ekskul.detail.err.not_found', 'Data ekstrakurikuler tidak ditemukan.'),
    ];
    if (isset($detail_error_map[$_GET['error']])) {
        $message = $detail_error_map[$_GET['error']];
        $message_type = 'error';
    }
}

// -------------------------------------------------------------
// POST HANDLERS (STATUS ANGGOTA, NILAI RAPOR, BUAT SESI LATIHAN, PRESTASI)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('ekskul.detail.msg.csrf_invalid', 'Token keamanan CSRF tidak valid. Silakan muat ulang.');
        $message_type = "error";
    } elseif (!$can_manage) {
        $message = __t('ekskul.detail.msg.no_permission', 'Anda tidak memiliki hak wewenang untuk mengubah data ekstrakurikuler ini.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // 1. UPDATE STATUS / PERAN / NILAI RAPOR ANGGOTA
        if ($action === 'update_member') {
            $member_id  = (int)($_POST['member_id'] ?? 0);
            $allowed_roles       = ['anggota', 'ketua', 'wakil_ketua', 'sekretaris', 'bendahara'];
            $allowed_statuses    = ['menunggu', 'aktif', 'nonaktif', 'ditolak'];
            $allowed_predicates  = ['A', 'B', 'C', 'D'];
            $role       = in_array($_POST['role'] ?? '', $allowed_roles, true) ? $_POST['role'] : 'anggota';
            $status     = in_array($_POST['status'] ?? '', $allowed_statuses, true) ? $_POST['status'] : 'aktif';
            $predicate  = in_array(strtoupper($_POST['grade_predicate'] ?? ''), $allowed_predicates, true) ? strtoupper($_POST['grade_predicate']) : 'A';
            $notes      = trim($_POST['grade_notes'] ?? '');

            $stmt_up = $pdo->prepare("
                UPDATE extracurricular_members 
                SET role = ?, status = ?, grade_predicate = ?, grade_notes = ?, updated_at = NOW()
                WHERE id = ? AND extracurricular_id = ?
            ");
            $stmt_up->execute([$role, $status, $predicate, $notes, $member_id, $ekskul_id]);
            logActivity($pdo, 'UPDATE_EKSKUL_MEMBER', "Mengubah data anggota ID #$member_id di ekskul ID #$ekskul_id");
            $message = __t('ekskul.detail.msg.member_saved', 'Data keanggotaan dan predikat nilai rapor berhasil disimpan.');
            $message_type = "success";
            $active_tab = 'anggota';
        }

        // 2. VERIFIKASI CEPAT PENDAFTARAN ANGGOTA (TERIMA / TOLAK)
        elseif ($action === 'verify_application') {
            $member_id = (int)($_POST['member_id'] ?? 0);
            $decision  = in_array($_POST['decision'] ?? '', ['aktif', 'ditolak'], true) ? $_POST['decision'] : ''; // 'aktif' or 'ditolak'

            $stmt_mv = $pdo->prepare("SELECT * FROM extracurricular_members WHERE id = ? AND extracurricular_id = ?");
            $stmt_mv->execute([$member_id, $ekskul_id]);
            $member_to_verify = $stmt_mv->fetch();

            if (!$member_to_verify || $member_to_verify['status'] !== 'menunggu') {
                $message = __t('ekskul.detail.msg.applicant_not_found', 'Pendaftar tidak ditemukan atau sudah pernah diverifikasi.');
                $message_type = "error";
            } elseif ($decision === '') {
                $message = __t('ekskul.detail.msg.invalid_decision', 'Keputusan verifikasi tidak valid.');
                $message_type = "error";
            } elseif ($decision === 'aktif') {
                try {
                    $pdo->beginTransaction();
                    // Kunci baris ekskul agar dua approval bersamaan tidak melewati kuota.
                    $pdo->prepare("SELECT id FROM extracurriculars WHERE id = ? FOR UPDATE")->execute([$ekskul_id]);

                    if (!hasEkskulQuota($pdo, $ekskul_id, (int)$ekskul['max_members'])) {
                        $pdo->rollBack();
                        $message = __t('ekskul.detail.msg.quota_full', 'Kuota anggota sudah penuh. Tolak pendaftar atau naikkan kapasitas terlebih dahulu.');
                        $message_type = "error";
                    } else {
                        $stmt_v = $pdo->prepare("UPDATE extracurricular_members SET status = 'aktif', updated_at = NOW() WHERE id = ? AND extracurricular_id = ?");
                        $stmt_v->execute([$member_id, $ekskul_id]);
                        $pdo->commit();
                        logActivity($pdo, 'VERIFY_EKSKUL_APPLICANT', "Verifikasi anggota ID #$member_id menjadi: aktif");
                        $message = __t('ekskul.detail.msg.applicant_accepted', 'Pendaftaran siswa berhasil diterima sebagai anggota aktif.');
                        $message_type = "success";
                    }
                } catch (Exception $e_verify) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = __t('ekskul.detail.msg.verify_failed', 'Gagal memverifikasi pendaftar: ') . $e_verify->getMessage();
                    $message_type = "error";
                }
            } else {
                $stmt_v = $pdo->prepare("UPDATE extracurricular_members SET status = 'ditolak', updated_at = NOW() WHERE id = ? AND extracurricular_id = ?");
                $stmt_v->execute([$member_id, $ekskul_id]);
                logActivity($pdo, 'VERIFY_EKSKUL_APPLICANT', "Verifikasi anggota ID #$member_id menjadi: ditolak");
                $message = __t('ekskul.detail.msg.applicant_rejected', 'Pendaftaran siswa telah ditolak.');
                $message_type = "success";
            }
            $active_tab = 'anggota';
        }

        // 3. KELUARKAN ANGGOTA (nonaktifkan agar riwayat rapor tidak hilang)
        elseif ($action === 'delete_member') {
            $member_id = (int)($_POST['member_id'] ?? 0);

            $stmt_md = $pdo->prepare("SELECT * FROM extracurricular_members WHERE id = ? AND extracurricular_id = ?");
            $stmt_md->execute([$member_id, $ekskul_id]);
            $member_to_remove = $stmt_md->fetch();

            if (!$member_to_remove) {
                $message = __t('ekskul.detail.msg.member_not_found', 'Anggota tidak ditemukan.');
                $message_type = "error";
            } elseif (in_array($member_to_remove['status'], ['aktif', 'nonaktif'], true)) {
                $stmt_deact = $pdo->prepare("UPDATE extracurricular_members SET status = 'nonaktif', updated_at = NOW() WHERE id = ?");
                $stmt_deact->execute([$member_id]);
                logActivity($pdo, 'DEACTIVATE_EKSKUL_MEMBER', "Menonaktifkan anggota ID #$member_id dari ekskul ID #$ekskul_id");
                $message = __t('ekskul.detail.msg.member_deactivated', 'Anggota dinonaktifkan. Riwayat predikat dan catatan rapor tetap tersimpan.');
                $message_type = "success";
            } else {
                // Pendaftar yang ditolak/menunggu boleh dihapus permanen.
                $stmt_del = $pdo->prepare("DELETE FROM extracurricular_members WHERE id = ? AND extracurricular_id = ?");
                $stmt_del->execute([$member_id, $ekskul_id]);
                logActivity($pdo, 'REMOVE_EKSKUL_MEMBER', "Menghapus pendaftar ID #$member_id dari ekskul ID #$ekskul_id");
                $message = __t('ekskul.detail.msg.applicant_deleted', 'Data pendaftar berhasil dihapus.');
                $message_type = "success";
            }
            $active_tab = 'anggota';
        }

        // 4. BUAT SESI LATIHAN / KEGIATAN BARU
        elseif ($action === 'create_activity') {
            $act_date  = trim($_POST['activity_date'] ?? date('Y-m-d'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $act_date)) {
                $act_date = date('Y-m-d');
            }
            $title     = trim($_POST['activity_title'] ?? '');
            $desc      = trim($_POST['description'] ?? '');
            $photo_path = null;
            $upload_error = '';

            if (!empty($_FILES['documentation_photo']['name'])) {
                $up_photo = saveSecureUpload($_FILES['documentation_photo'], 'ekskul/activities', ['jpg', 'jpeg', 'png', 'webp'], [], 3 * 1024 * 1024, 'ekskul_act');
                if (!$up_photo['success']) {
                    $upload_error = $up_photo['error'];
                } else {
                    $photo_path = $up_photo['path'];
                }
            }

            if (empty($title)) {
                $message = __t('ekskul.detail.msg.title_required', 'Judul agenda sesi latihan wajib diisi.');
                $message_type = "error";
            } elseif ($upload_error !== '') {
                $message = __t('ekskul.detail.msg.photo_upload_failed', 'Foto dokumentasi gagal diunggah: ') . $upload_error;
                $message_type = "error";
            } else {
                $stmt_act = $pdo->prepare("
                    INSERT INTO extracurricular_activities 
                    (extracurricular_id, activity_date, activity_title, description, documentation_photo, instructor_id)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt_act->execute([$ekskul_id, $act_date, $title, $desc, $photo_path, $user_id]);

                logActivity($pdo, 'CREATE_EKSKUL_ACTIVITY', "Membuat sesi latihan baru: '$title' di ekskul: " . $ekskul['name']);
                $message = __t('ekskul.detail.msg.activity_created', 'Sesi latihan baru berhasil dibuat. Isi presensi melalui tombol Input Presensi pada sesi tersebut.');
                $message_type = "success";
                $active_tab = 'kegiatan';
            }
        }

        // 4b. EDIT SESI LATIHAN
        elseif ($action === 'edit_activity') {
            $act_id    = (int)($_POST['activity_id'] ?? 0);
            $act_date  = trim($_POST['activity_date'] ?? date('Y-m-d'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $act_date)) {
                $act_date = date('Y-m-d');
            }
            $title     = trim($_POST['activity_title'] ?? '');
            $desc      = trim($_POST['description'] ?? '');
            $upload_error = '';

            $stmt_own_act = $pdo->prepare("SELECT * FROM extracurricular_activities WHERE id = ? AND extracurricular_id = ?");
            $stmt_own_act->execute([$act_id, $ekskul_id]);
            $target_activity = $stmt_own_act->fetch();

            if (!$target_activity) {
                $message = __t('ekskul.detail.msg.activity_not_found', 'Sesi latihan tidak ditemukan pada ekstrakurikuler ini.');
                $message_type = "error";
            } elseif (empty($title)) {
                $message = __t('ekskul.detail.msg.title_required', 'Judul agenda sesi latihan wajib diisi.');
                $message_type = "error";
            } else {
                $new_photo = $target_activity['documentation_photo'];
                $old_photo_to_delete = null;
                if (!empty($_FILES['documentation_photo']['name'])) {
                    $up_photo = saveSecureUpload($_FILES['documentation_photo'], 'ekskul/activities', ['jpg', 'jpeg', 'png', 'webp'], [], 3 * 1024 * 1024, 'ekskul_act');
                    if (!$up_photo['success']) {
                        $upload_error = $up_photo['error'];
                    } else {
                        $new_photo = $up_photo['path'];
                        $old_photo_to_delete = $target_activity['documentation_photo'];
                    }
                }

                if ($upload_error !== '') {
                    $message = __t('ekskul.detail.msg.photo_upload_failed', 'Foto dokumentasi gagal diunggah: ') . $upload_error;
                    $message_type = "error";
                } else {
                    try {
                        $stmt_up_act = $pdo->prepare("UPDATE extracurricular_activities SET activity_date = ?, activity_title = ?, description = ?, documentation_photo = ? WHERE id = ? AND extracurricular_id = ?");
                        $stmt_up_act->execute([$act_date, $title, $desc, $new_photo, $act_id, $ekskul_id]);
                        if (!empty($old_photo_to_delete)) {
                            @unlink(dirname(__DIR__, 2) . '/' . ltrim($old_photo_to_delete, '/'));
                        }
                        logActivity($pdo, 'UPDATE_EKSKUL_ACTIVITY', "Memperbarui sesi latihan ID #$act_id: '$title'");
                        $message = __t('ekskul.detail.msg.activity_updated', 'Sesi latihan berhasil diperbarui.');
                        $message_type = "success";
                    } catch (Exception $e_up_act) {
                        $message = __t('ekskul.detail.msg.activity_update_failed', 'Gagal memperbarui sesi latihan: ') . $e_up_act->getMessage();
                        $message_type = "error";
                    }
                }
            }
            $active_tab = 'kegiatan';
        }

        // 4c. HAPUS SESI LATIHAN BESERTA PRESENSINYA
        elseif ($action === 'delete_activity') {
            $act_id = (int)($_POST['activity_id'] ?? 0);

            $stmt_own_act = $pdo->prepare("SELECT * FROM extracurricular_activities WHERE id = ? AND extracurricular_id = ?");
            $stmt_own_act->execute([$act_id, $ekskul_id]);
            $target_activity = $stmt_own_act->fetch();

            if (!$target_activity) {
                $message = __t('ekskul.detail.msg.activity_not_found', 'Sesi latihan tidak ditemukan pada ekstrakurikuler ini.');
                $message_type = "error";
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmt_del_att = $pdo->prepare("DELETE FROM extracurricular_attendance WHERE activity_id = ?");
                    $stmt_del_att->execute([$act_id]);
                    $stmt_del_act = $pdo->prepare("DELETE FROM extracurricular_activities WHERE id = ? AND extracurricular_id = ?");
                    $stmt_del_act->execute([$act_id, $ekskul_id]);
                    $pdo->commit();

                    if (!empty($target_activity['documentation_photo'])) {
                        @unlink(dirname(__DIR__, 2) . '/' . ltrim($target_activity['documentation_photo'], '/'));
                    }
                    logActivity($pdo, 'DELETE_EKSKUL_ACTIVITY', "Menghapus sesi latihan ID #$act_id: " . $target_activity['activity_title']);
                    $message = __t('ekskul.detail.msg.activity_deleted', 'Sesi latihan dan seluruh data presensinya berhasil dihapus.');
                    $message_type = "success";
                } catch (Exception $e_del_act) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = __t('ekskul.detail.msg.activity_delete_failed', 'Gagal menghapus sesi latihan: ') . $e_del_act->getMessage();
                    $message_type = "error";
                }
            }
            $active_tab = 'kegiatan';
        }

        // 5. CATAT PRESTASI BARU
        elseif ($action === 'add_achievement') {
            $student_id = (int)($_POST['student_id'] ?? 0);
            $comp_name  = trim($_POST['competition_name'] ?? '');
            $allowed_levels = ['sekolah', 'kecamatan', 'kabupaten', 'provinsi', 'nasional', 'internasional'];
            $level      = in_array($_POST['level'] ?? '', $allowed_levels, true) ? $_POST['level'] : 'kabupaten';
            $rank       = trim($_POST['rank_achieved'] ?? 'Juara 1');
            $ach_date   = trim($_POST['achievement_date'] ?? date('Y-m-d'));
            $desc       = trim($_POST['description'] ?? '');
            $cert_path  = null;
            $upload_error = '';

            // Siswa peraih prestasi harus benar-benar anggota ekstrakurikuler ini.
            $stmt_is_member = $pdo->prepare("SELECT 1 FROM extracurricular_members WHERE extracurricular_id = ? AND student_id = ? AND status IN ('aktif', 'nonaktif') LIMIT 1");
            $stmt_is_member->execute([$ekskul_id, $student_id]);
            $is_member = (bool)$stmt_is_member->fetchColumn();

            if (!empty($_FILES['certificate_doc']['name'])) {
                $up_cert = saveSecureUpload($_FILES['certificate_doc'], 'ekskul/certificates', ['pdf', 'jpg', 'jpeg', 'png'], [], 5 * 1024 * 1024, 'ekskul_cert');
                if (!$up_cert['success']) {
                    $upload_error = $up_cert['error'];
                } else {
                    $cert_path = $up_cert['path'];
                }
            }

            if ($student_id <= 0 || !$is_member || empty($comp_name) || empty($rank)) {
                $message = __t('ekskul.detail.msg.achievement_required', 'Nama kompetisi, peringkat, dan siswa anggota ekstrakurikuler wajib dipilih.');
                $message_type = "error";
            } elseif ($upload_error !== '') {
                $message = __t('ekskul.detail.msg.cert_upload_failed', 'Dokumen piagam gagal diunggah: ') . $upload_error;
                $message_type = "error";
            } else {
                $stmt_ach = $pdo->prepare("
                    INSERT INTO extracurricular_achievements 
                    (extracurricular_id, student_id, competition_name, level, rank_achieved, achievement_date, certificate_doc, description, verified_by, verification_status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'terverifikasi')
                ");
                $stmt_ach->execute([$ekskul_id, $student_id, $comp_name, $level, $rank, $ach_date, $cert_path, $desc, $user_id]);
                logActivity($pdo, 'ADD_EKSKUL_ACHIEVEMENT', "Mencatat prestasi '$comp_name' ($rank) untuk siswa ID #$student_id");
                $message = __t('ekskul.detail.msg.achievement_added', 'Catatan prestasi kejuaraan berhasil didokumentasikan ke sistem!');
                $message_type = "success";
                $active_tab = 'prestasi';
            }
        }
    }
}

// -------------------------------------------------------------
// AMBIL DATA DETAIL TAB
// -------------------------------------------------------------
// 1. Daftar Anggota (dibatasi sesuai hak lihat: siswa = dirinya, orang tua = anaknya)
$stmt_members = $pdo->prepare("
    SELECT em.*, u.name as student_name, u.nisn, u.gender, c.name as class_name
    FROM extracurricular_members em
    JOIN users u ON em.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE em.extracurricular_id = ?
    ORDER BY FIELD(em.status, 'menunggu', 'aktif', 'nonaktif', 'ditolak'), 
             FIELD(em.role, 'ketua', 'wakil_ketua', 'sekretaris', 'bendahara', 'anggota'),
             u.name ASC
");
$stmt_members->execute([$ekskul_id]);
$all_members = $stmt_members->fetchAll(PDO::FETCH_ASSOC);

$members = $all_members;
if (!$can_manage && $user_role !== 'guru') {
    $viewer_student_ids = [];
    if ($user_role === 'siswa') {
        $viewer_student_ids = [$user_id];
    } elseif ($user_role === 'orang_tua') {
        $stmt_child_view = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ?");
        $stmt_child_view->execute([$user_id]);
        $viewer_student_ids = array_map('intval', $stmt_child_view->fetchAll(PDO::FETCH_COLUMN));
    }
    $members = array_values(array_filter($all_members, function ($m) use ($viewer_student_ids) {
        return in_array((int)$m['student_id'], $viewer_student_ids, true);
    }));
}
$active_members_count = count(array_filter($all_members, fn($m) => $m['status'] === 'aktif'));

// 2. Daftar Sesi Kegiatan & Presensi
$stmt_activities = $pdo->prepare("
    SELECT ea.*, u.name as instructor_name,
           (SELECT COUNT(*) FROM extracurricular_attendance WHERE activity_id = ea.id AND status = 'hadir') as count_hadir,
           (SELECT COUNT(*) FROM extracurricular_attendance WHERE activity_id = ea.id AND status = 'izin') as count_izin,
           (SELECT COUNT(*) FROM extracurricular_attendance WHERE activity_id = ea.id AND status = 'sakit') as count_sakit,
           (SELECT COUNT(*) FROM extracurricular_attendance WHERE activity_id = ea.id AND status = 'alpa') as count_alpa,
           (SELECT COUNT(*) FROM extracurricular_attendance WHERE activity_id = ea.id) as total_attendance
    FROM extracurricular_activities ea
    LEFT JOIN users u ON ea.instructor_id = u.id
    WHERE ea.extracurricular_id = ?
    ORDER BY ea.activity_date DESC, ea.id DESC
");
$stmt_activities->execute([$ekskul_id]);
$activities = $stmt_activities->fetchAll(PDO::FETCH_ASSOC);

// 3. Daftar Prestasi & Kejuaraan
$stmt_achievements = $pdo->prepare("
    SELECT ach.*, u.name as student_name, u.nisn, c.name as class_name, uv.name as verifier_name
    FROM extracurricular_achievements ach
    JOIN users u ON ach.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN users uv ON ach.verified_by = uv.id
    WHERE ach.extracurricular_id = ?
    ORDER BY ach.achievement_date DESC
");
$stmt_achievements->execute([$ekskul_id]);
$achievements = $stmt_achievements->fetchAll(PDO::FETCH_ASSOC);

$page_title = __t('ekskul.detail.page_title_prefix', 'Detail ') . htmlspecialchars($ekskul['name']);
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Top Breadcrumb & Header Info -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs text-slate-400 mb-1">
                <a href="../index.php" class="hover:text-blue-400 transition">Dashboard</a>
                <span><i class="fa-solid fa-chevron-right text-[10px]"></i></span>
                <a href="index.php" class="hover:text-blue-400 transition"><?= htmlspecialchars(__t('ekskul.detail.breadcrumb.ekskul', 'Ekstrakurikuler')) ?></a>
                <span><i class="fa-solid fa-chevron-right text-[10px]"></i></span>
                <span class="text-amber-400 font-medium"><?= htmlspecialchars($ekskul['code']) ?></span>
            </div>
            <h1 class="text-2xl font-bold tracking-tight text-white flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-tr from-amber-500 to-orange-500 text-white shadow-lg shadow-amber-500/25">
                    <i class="fa-solid <?= htmlspecialchars($ekskul['logo_icon'] ?: 'fa-trophy') ?> text-xl"></i>
                </span>
                <span><?= htmlspecialchars($ekskul['name']) ?></span>
            </h1>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a href="index.php" class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-slate-300 transition">
                <i class="fa-solid fa-arrow-left mr-1.5"></i> <?= htmlspecialchars(__t('ekskul.detail.btn.back', 'Kembali')) ?>
            </a>

            <?php if ($can_manage): ?>
                <button type="button" onclick="openModal('createActivityModal')"
                        class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
                    <i class="fa-solid fa-plus mr-1"></i> <?= htmlspecialchars(__t('ekskul.detail.btn.create_session', 'Buat Sesi Latihan')) ?>
                </button>
                <button type="button" onclick="openModal('addAchievementModal')"
                        class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white shadow-lg shadow-amber-500/20 transition cursor-pointer">
                    <i class="fa-solid fa-medal mr-1"></i> <?= htmlspecialchars(__t('ekskul.detail.btn.record_achievement', 'Catat Prestasi')) ?>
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

    <!-- Banner Profil Ekstrakurikuler -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/90 p-6 shadow-xl relative overflow-hidden">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6">
            <div class="md:col-span-3 space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-[10px] font-extrabold uppercase px-2.5 py-0.5 rounded-full border <?= isEkskulMandatory($ekskul['category']) ? 'bg-indigo-500/20 text-indigo-300 border-indigo-500/30' : 'bg-emerald-500/20 text-emerald-300 border-emerald-500/30' ?>">
                        <?= htmlspecialchars(__t('ekskul.detail.badge.category_prefix', 'Ekstrakurikuler')) ?> <?= ucfirst(normalizeEkskulCategory($ekskul['category'])) ?>
                    </span>
                    <span class="text-[10px] font-mono font-bold text-slate-400 bg-white/5 px-2 py-0.5 rounded border border-white/5">
                        <?= htmlspecialchars(__t('ekskul.detail.code_prefix', 'Kode:')) ?> <?= htmlspecialchars($ekskul['code']) ?>
                    </span>
                    <span class="text-[10px] font-semibold text-slate-300 bg-white/5 px-2 py-0.5 rounded border border-white/5">
                        <i class="fa-solid fa-location-dot text-rose-400 mr-1"></i><?= htmlspecialchars($ekskul['location']) ?>
                    </span>
                </div>

                <p class="text-xs text-slate-300 leading-relaxed max-w-3xl">
                    <?= nl2br(htmlspecialchars($ekskul['description'] ?: __t('ekskul.detail.desc_fallback', 'Organisasi ekstrakurikuler resmi di lingkungan sekolah.'))) ?>
                </p>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 text-xs">
                    <div class="p-3 rounded-2xl bg-slate-950/60 border border-white/5">
                        <span class="text-[10px] text-slate-400 block mb-0.5"><?= htmlspecialchars(__t('ekskul.detail.leader_label', 'Guru Pembina / Pelatih')) ?></span>
                        <span class="font-bold text-white truncate block"><?= htmlspecialchars($ekskul['leader_name'] ?? __t('ekskul.detail.leader_unassigned', 'Belum Ditugaskan')) ?></span>
                    </div>
                    <div class="p-3 rounded-2xl bg-slate-950/60 border border-white/5">
                        <span class="text-[10px] text-slate-400 block mb-0.5"><?= htmlspecialchars(__t('ekskul.detail.schedule_label', 'Jadwal Pertemuan Rutin')) ?></span>
                        <span class="font-bold text-amber-300 block"><?= htmlspecialchars($ekskul['schedule_day']) ?>, <?= htmlspecialchars($ekskul['schedule_time']) ?></span>
                    </div>
                    <div class="p-3 rounded-2xl bg-slate-950/60 border border-white/5">
                        <span class="text-[10px] text-slate-400 block mb-0.5"><?= htmlspecialchars(__t('ekskul.detail.capacity_label', 'Kapasitas Anggota')) ?></span>
                        <span class="font-bold text-emerald-300 block"><?= $active_members_count ?> / <?= (int)$ekskul['max_members'] ?> <?= htmlspecialchars(__t('ekskul.detail.students_unit', 'Siswa')) ?></span>
                    </div>
                </div>
            </div>

            <!-- Quick Metrics Box -->
            <div class="flex flex-col justify-center gap-2.5 p-4 rounded-2xl bg-slate-950/80 border border-white/5">
                <div class="text-center pb-2 border-b border-white/5">
                    <span class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block"><?= htmlspecialchars(__t('ekskul.detail.metric.active_members', 'Anggota Aktif')) ?></span>
                    <span class="text-3xl font-extrabold text-white mt-1 block"><?= $active_members_count ?></span>
                </div>
                <div class="grid grid-cols-2 gap-2 text-center text-xs pt-1">
                    <div>
                        <span class="text-[10px] text-slate-400 block"><?= htmlspecialchars(__t('ekskul.detail.metric.total_sessions', 'Total Sesi')) ?></span>
                        <span class="font-bold text-blue-400 text-sm"><?= count($activities) ?></span>
                    </div>
                    <div>
                        <span class="text-[10px] text-slate-400 block"><?= htmlspecialchars(__t('ekskul.detail.metric.achievements', 'Prestasi')) ?></span>
                        <span class="font-bold text-amber-400 text-sm"><?= count($achievements) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="flex border-b border-white/10 gap-2">
        <a href="detail.php?id=<?= $ekskul_id ?>&tab=anggota"
           class="px-5 py-3 text-xs font-bold transition border-b-2 flex items-center gap-2 <?= $active_tab === 'anggota' ? 'border-amber-500 text-amber-400' : 'border-transparent text-slate-400 hover:text-slate-200' ?>">
            <i class="fa-solid fa-users"></i>
            <span><?= htmlspecialchars(__t('ekskul.detail.tab.members', 'Anggota & Nilai Rapor')) ?> (<?= count($members) ?>)</span>
        </a>
        <a href="detail.php?id=<?= $ekskul_id ?>&tab=kegiatan"
           class="px-5 py-3 text-xs font-bold transition border-b-2 flex items-center gap-2 <?= $active_tab === 'kegiatan' ? 'border-amber-500 text-amber-400' : 'border-transparent text-slate-400 hover:text-slate-200' ?>">
            <i class="fa-solid fa-calendar-days"></i>
            <span><?= htmlspecialchars(__t('ekskul.detail.tab.sessions', 'Sesi Latihan & Presensi')) ?> (<?= count($activities) ?>)</span>
        </a>
        <a href="detail.php?id=<?= $ekskul_id ?>&tab=prestasi"
           class="px-5 py-3 text-xs font-bold transition border-b-2 flex items-center gap-2 <?= $active_tab === 'prestasi' ? 'border-amber-500 text-amber-400' : 'border-transparent text-slate-400 hover:text-slate-200' ?>">
            <i class="fa-solid fa-trophy"></i>
            <span><?= htmlspecialchars(__t('ekskul.detail.tab.achievements', 'Prestasi & Juara')) ?> (<?= count($achievements) ?>)</span>
        </a>
    </div>

    <!-- ============================================================== -->
    <!-- TAB 1: MANAJEMEN ANGGOTA & NILAI RAPOR -->
    <!-- ============================================================== -->
    <?php if ($active_tab === 'anggota'): ?>
        <div class="rounded-3xl border border-white/10 bg-slate-900/90 shadow-xl overflow-hidden">
            <div class="p-4 border-b border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-slate-950/40">
                <div>
                    <h2 class="text-sm font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-address-book text-amber-400"></i>
                        <span><?= htmlspecialchars(__t('ekskul.detail.members.title', 'Daftar Peserta Didik & Integrasi Penilaian Rapor')) ?></span>
                    </h2>
                    <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('ekskul.detail.members.subtitle', 'Predikat nilai dan catatan pembina akan otomatis ditarik ke dalam lembar e-rapor siswa.')) ?></p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-xs text-slate-400">Total: <strong class="text-white"><?= count($members) ?></strong> <?= htmlspecialchars(__t('ekskul.detail.students_unit', 'Siswa')) ?></span>
                </div>
            </div>

            <?php if (empty($members)): ?>
                <div class="p-12 text-center">
                    <i class="fa-solid fa-user-slash text-3xl text-slate-500 mb-2"></i>
                    <p class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('ekskul.detail.members.empty_title', 'Belum ada siswa yang bergabung.')) ?></p>
                    <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('ekskul.detail.members.empty_hint', 'Siswa dapat mendaftar mandiri melalui halaman katalog ekstrakurikuler.')) ?></p>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-950/60 text-slate-400 border-b border-white/10 uppercase text-[10px] tracking-wider">
                            <tr>
                                <th class="py-3 px-4">No</th>
                                <th class="py-3 px-4"><?= htmlspecialchars(__t('ekskul.detail.th.student', 'Nama Siswa & NISN')) ?></th>
                                <th class="py-3 px-4"><?= htmlspecialchars(__t('ekskul.detail.th.class', 'Kelas')) ?></th>
                                <th class="py-3 px-4"><?= htmlspecialchars(__t('ekskul.detail.th.role', 'Jabatan')) ?></th>
                                <th class="py-3 px-4"><?= htmlspecialchars(__t('status')) ?></th>
                                <th class="py-3 px-4"><?= htmlspecialchars(__t('ekskul.detail.th.grade', 'Nilai Rapor')) ?></th>
                                <th class="py-3 px-4"><?= htmlspecialchars(__t('ekskul.detail.th.notes', 'Catatan Pembina')) ?></th>
                                <?php if ($can_manage): ?>
                                    <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('ekskul.detail.th.actions', 'Aksi')) ?></th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            <?php 
                            $no = 1;
                            foreach ($members as $m): 
                                $badge_status = match($m['status']) {
                                    'aktif'   => 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
                                    'menunggu'=> 'bg-amber-500/15 text-amber-300 border-amber-500/30',
                                    'ditolak' => 'bg-rose-500/15 text-rose-300 border-rose-500/30',
                                    default   => 'bg-slate-800 text-slate-400 border-slate-700'
                                };
                            ?>
                                <tr class="hover:bg-white/[0.02] transition">
                                    <td class="py-3 px-4 text-slate-400 font-mono"><?= $no++ ?></td>
                                    <td class="py-3 px-4">
                                        <div class="font-bold text-white"><?= htmlspecialchars($m['student_name']) ?></div>
                                        <div class="text-[10px] text-slate-400 font-mono">NISN: <?= htmlspecialchars($m['nisn'] ?: '-') ?></div>
                                    </td>
                                    <td class="py-3 px-4 text-slate-300">
                                        <?= htmlspecialchars($m['class_name'] ?? __t('ekskul.detail.student_fallback', 'Siswa')) ?>
                                    </td>
                                    <td class="py-3 px-4">
                                        <span class="font-bold uppercase tracking-wider text-[10px] px-2 py-0.5 rounded border <?= $m['role'] === 'ketua' ? 'bg-amber-500/15 text-amber-300 border-amber-500/30' : 'bg-slate-800 text-slate-300 border-slate-700' ?>">
                                            <?= htmlspecialchars($m['role']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-4">
                                        <span class="text-[9px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-full border <?= $badge_status ?>">
                                            <?= ucfirst($m['status']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-4">
                                        <span class="inline-flex items-center justify-center w-6 h-6 rounded-lg font-bold text-xs bg-blue-500/20 text-blue-300 border border-blue-500/30">
                                            <?= htmlspecialchars($m['grade_predicate'] ?: 'A') ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-4 text-slate-300 max-w-xs truncate" title="<?= htmlspecialchars($m['grade_notes'] ?? '') ?>">
                                        <?= htmlspecialchars($m['grade_notes'] ?: __t('ekskul.detail.notes_empty', 'Belum ada catatan pembina.')) ?>
                                    </td>
                                    
                                    <?php if ($can_manage): ?>
                                        <td class="py-3 px-4 text-center">
                                            <div class="flex items-center justify-center gap-1.5">
                                                <!-- Jika masih menunggu pendaftaran, tombol Terima / Tolak -->
                                                <?php if ($m['status'] === 'menunggu'): ?>
                                                    <form method="POST" class="inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="verify_application">
                                                        <input type="hidden" name="member_id" value="<?= $m['id'] ?>">
                                                        <input type="hidden" name="decision" value="aktif">
                                                        <button type="submit" class="p-1.5 rounded-lg bg-emerald-500/20 hover:bg-emerald-500 text-emerald-300 hover:text-white transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.accept_member', 'Terima Siswa'), ENT_QUOTES, 'UTF-8') ?>">
                                                            <i class="fa-solid fa-check text-xs"></i>
                                                        </button>
                                                    </form>
                                                    <form method="POST" class="inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="verify_application">
                                                        <input type="hidden" name="member_id" value="<?= $m['id'] ?>">
                                                        <input type="hidden" name="decision" value="ditolak">
                                                        <button type="submit" class="p-1.5 rounded-lg bg-rose-500/20 hover:bg-rose-500 text-rose-300 hover:text-white transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.reject', 'Tolak'), ENT_QUOTES, 'UTF-8') ?>">
                                                            <i class="fa-solid fa-xmark text-xs"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                                <!-- Tombol Edit Nilai & Jabatan -->
                                                <button type="button" 
                                                        onclick="editMember(<?= htmlspecialchars(json_encode($m)) ?>)"
                                                        class="p-1.5 rounded-lg bg-blue-500/10 hover:bg-blue-500/20 text-blue-400 transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.edit_member', 'Edit Nilai Rapor & Jabatan'), ENT_QUOTES, 'UTF-8') ?>">
                                                    <i class="fa-solid fa-pen-to-square text-xs"></i>
                                                </button>

                                                <!-- Tombol Cetak Sertifikat Keaktifan (hanya anggota aktif) -->
                                                <?php if ($m['status'] === 'aktif'): ?>
                                                    <a href="print_certificate.php?member_id=<?= $m['id'] ?>" target="_blank"
                                                       class="p-1.5 rounded-lg bg-amber-500/10 hover:bg-amber-500/20 text-amber-400 transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.print_member_cert', 'Cetak Sertifikat Keaktifan'), ENT_QUOTES, 'UTF-8') ?>">
                                                        <i class="fa-solid fa-certificate text-xs"></i>
                                                    </a>
                                                <?php endif; ?>

                                                <!-- Nonaktifkan anggota / hapus pendaftar -->
                                                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('ekskul.detail.confirm.deactivate_member', 'Nonaktifkan siswa ini dari ekstrakurikuler? Riwayat rapor tetap tersimpan.')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_member">
                                                    <input type="hidden" name="member_id" value="<?= $m['id'] ?>">
                                                    <button type="submit" class="p-1.5 rounded-lg text-slate-500 hover:text-rose-400 hover:bg-rose-500/10 transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.deactivate_member', 'Nonaktifkan Anggota'), ENT_QUOTES, 'UTF-8') ?>">
                                                        <i class="fa-solid fa-user-minus text-xs"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- ============================================================== -->
    <!-- TAB 2: SESI LATIHAN & PRESENSI -->
    <!-- ============================================================== -->
    <?php if ($active_tab === 'kegiatan'): ?>
        <div class="space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-clipboard-check text-blue-400"></i>
                        <span><?= htmlspecialchars(__t('ekskul.detail.activities.title', 'Agenda Pertemuan Latihan & Kehadiran Anggota')) ?></span>
                    </h2>
                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('ekskul.detail.activities.subtitle', 'Catatan jadwal pertemuan tatap muka latihan dan rekap kehadiran.')) ?></p>
                </div>

                <?php if ($can_manage): ?>
                    <button type="button" onclick="openModal('createActivityModal')"
                            class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white transition self-start sm:self-auto cursor-pointer">
                        <i class="fa-solid fa-plus mr-1"></i> <?= htmlspecialchars(__t('ekskul.detail.activities.add', 'Tambah Pertemuan Baru')) ?>
                    </button>
                <?php endif; ?>
            </div>

            <?php if (empty($activities)): ?>
                <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-12 text-center">
                    <i class="fa-solid fa-calendar-xmark text-3xl text-slate-500 mb-2"></i>
                    <p class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('ekskul.detail.activities.empty_title', 'Belum ada agenda pertemuan latihan yang tercatat.')) ?></p>
                    <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('ekskul.detail.activities.empty_hint', 'Klik tombol "Tambah Pertemuan Baru" untuk mencatat topik latihan perdana.')) ?></p>
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <?php foreach ($activities as $act): 
                        $total_att = (int)$act['total_attendance'];
                        $hadir     = (int)$act['count_hadir'];
                        $pct_att   = ($total_att > 0) ? round(($hadir / $total_att) * 100) : 0;
                    ?>
                        <div class="rounded-3xl border border-white/10 bg-slate-900/90 p-5 flex flex-col justify-between hover:border-blue-500/40 transition shadow-lg">
                            <div>
                                <div class="flex items-start justify-between gap-2">
                                    <div class="flex items-center gap-2.5">
                                        <div class="h-10 w-10 rounded-2xl bg-blue-500/10 border border-blue-500/20 flex items-center justify-center text-blue-400 text-sm">
                                            <i class="fa-solid fa-calendar-day"></i>
                                        </div>
                                        <div>
                                            <h3 class="text-xs font-bold text-white"><?= htmlspecialchars($act['activity_title']) ?></h3>
                                            <p class="text-[10px] text-slate-400">
                                                <i class="fa-regular fa-clock mr-1"></i><?= date('d M Y', strtotime($act['activity_date'])) ?>
                                            </p>
                                        </div>
                                    </div>
                                    <span class="text-[10px] font-bold text-emerald-400 bg-emerald-500/10 border border-emerald-500/20 px-2 py-0.5 rounded-full">
                                        <?= $pct_att ?>% <?= htmlspecialchars(__t('ekskul.detail.status.hadir', 'Hadir')) ?>
                                    </span>
                                </div>

                                <p class="text-[11px] text-slate-300 mt-3 line-clamp-2">
                                    <?= nl2br(htmlspecialchars($act['description'] ?: __t('ekskul.detail.activities.no_notes', 'Tidak ada catatan materi khusus.'))) ?>
                                </p>

                                <?php if (!empty($act['documentation_photo'])): ?>
                                    <a href="<?= htmlspecialchars(resolveAssetUrl($act['documentation_photo'], '../../')) ?>" target="_blank" class="block mt-3 rounded-2xl overflow-hidden border border-white/10 hover:border-blue-500/40 transition">
                                        <img src="<?= htmlspecialchars(resolveAssetUrl($act['documentation_photo'], '../../')) ?>" alt="<?= htmlspecialchars(__t('ekskul.detail.documentation_alt_prefix', 'Dokumentasi'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($act['activity_title']) ?>" class="w-full h-28 object-cover">
                                    </a>
                                <?php endif; ?>

                                <!-- Statistik Hadir / Izin / Sakit / Alpa -->
                                <div class="mt-4 grid grid-cols-4 gap-2 text-center text-[10px]">
                                    <div class="p-2 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-300 font-bold">
                                        <span><?= htmlspecialchars(__t('ekskul.detail.status.hadir', 'Hadir')) ?>: <?= $hadir ?></span>
                                    </div>
                                    <div class="p-2 rounded-xl bg-blue-500/10 border border-blue-500/20 text-blue-300 font-bold">
                                        <span><?= htmlspecialchars(__t('ekskul.detail.status.izin', 'Izin')) ?>: <?= (int)$act['count_izin'] ?></span>
                                    </div>
                                    <div class="p-2 rounded-xl bg-amber-500/10 border border-amber-500/20 text-amber-300 font-bold">
                                        <span><?= htmlspecialchars(__t('ekskul.detail.status.sakit', 'Sakit')) ?>: <?= (int)$act['count_sakit'] ?></span>
                                    </div>
                                    <div class="p-2 rounded-xl bg-rose-500/10 border border-rose-500/20 text-rose-300 font-bold">
                                        <span><?= htmlspecialchars(__t('ekskul.detail.status.alpa', 'Alpa')) ?>: <?= (int)$act['count_alpa'] ?></span>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-5 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                                <span class="text-[10px] text-slate-400">
                                    <?= htmlspecialchars(__tf('ekskul.detail.instructor', ['name' => $act['instructor_name'] ?? __t('ekskul.detail.teacher_fallback', 'Guru Pembina')], 'Pelatih: :name')) ?>
                                </span>
                                <?php if ($can_manage): ?>
                                    <div class="flex items-center gap-1.5">
                                        <button type="button" onclick="editActivity(<?= htmlspecialchars(json_encode($act), ENT_QUOTES, 'UTF-8') ?>)"
                                                class="p-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-300 transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.edit_activity', 'Edit Sesi'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-pen-to-square text-[11px]"></i>
                                        </button>
                                        <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('ekskul.detail.confirm.delete_activity', 'Hapus sesi latihan ini beserta seluruh presensinya?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_activity">
                                            <input type="hidden" name="activity_id" value="<?= $act['id'] ?>">
                                            <button type="submit" class="p-1.5 rounded-xl text-slate-500 hover:text-rose-400 hover:bg-rose-500/10 transition" title="<?= htmlspecialchars(__t('ekskul.detail.title.delete_activity', 'Hapus Sesi'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-trash-can text-[11px]"></i>
                                            </button>
                                        </form>
                                        <a href="attendance.php?activity_id=<?= $act['id'] ?>" 
                                           class="px-3 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-[11px] font-bold text-white transition flex items-center gap-1.5 shadow-sm">
                                            <i class="fa-solid fa-list-check"></i>
                                            <span><?= htmlspecialchars(__t('ekskul.detail.attendance_input', 'Input Presensi')) ?></span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- ============================================================== -->
    <!-- TAB 3: PRESTASI & SERTIFIKAT JUARA -->
    <!-- ============================================================== -->
    <?php if ($active_tab === 'prestasi'): ?>
        <div class="space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-award text-amber-400"></i>
                        <span><?= htmlspecialchars(__t('ekskul.detail.achievements.title', 'Portofolio Prestasi & Rekam Jejak Kejuaraan')) ?></span>
                    </h2>
                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('ekskul.detail.achievements.subtitle', 'Pencapaian piala, medali, dan piagam penghargaan yang diraih perwakilan ekstrakurikuler.')) ?></p>
                </div>

                <?php if ($can_manage): ?>
                    <button type="button" onclick="openModal('addAchievementModal')"
                            class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white transition self-start sm:self-auto cursor-pointer">
                        <i class="fa-solid fa-plus mr-1"></i> <?= htmlspecialchars(__t('ekskul.detail.achievements.add', 'Catat Prestasi Baru')) ?>
                    </button>
                <?php endif; ?>
            </div>

            <?php if (empty($achievements)): ?>
                <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-12 text-center">
                    <i class="fa-solid fa-trophy text-3xl text-slate-500 mb-2"></i>
                    <p class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('ekskul.detail.achievements.empty_title', 'Belum ada catatan kejuaraan yang didaftarkan.')) ?></p>
                    <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('ekskul.detail.achievements.empty_hint', 'Dokumentasikan seluruh pencapaian lomba siswa di sini.')) ?></p>
                </div>
            <?php else: ?>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    <?php foreach ($achievements as $ach): 
                        $level_badge = match($ach['level']) {
                            'internasional' => 'bg-purple-500/20 text-purple-300 border-purple-500/30',
                            'nasional'      => 'bg-rose-500/20 text-rose-300 border-rose-500/30',
                            'provinsi'      => 'bg-amber-500/20 text-amber-300 border-amber-500/30',
                            'kabupaten'     => 'bg-blue-500/20 text-blue-300 border-blue-500/30',
                            default         => 'bg-slate-800 text-slate-400 border-slate-700'
                        };
                    ?>
                        <div class="rounded-3xl border border-amber-500/20 bg-slate-900/90 p-5 flex flex-col justify-between hover:border-amber-500/50 transition shadow-lg relative group">
                            <div>
                                <div class="flex items-start justify-between gap-2">
                                    <div class="h-10 w-10 rounded-2xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400 text-lg">
                                        <i class="fa-solid fa-medal"></i>
                                    </div>
                                    <span class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full border <?= $level_badge ?>">
                                        <?= htmlspecialchars(__t('ekskul.detail.level_prefix', 'Tingkat')) ?> <?= ucfirst($ach['level']) ?>
                                    </span>
                                </div>

                                <div class="mt-3">
                                    <span class="text-xs font-extrabold text-amber-300 block"><?= htmlspecialchars($ach['rank_achieved']) ?></span>
                                    <h3 class="text-sm font-bold text-white mt-0.5 leading-snug"><?= htmlspecialchars($ach['competition_name']) ?></h3>
                                    <p class="text-[10px] text-slate-400 mt-1">
                                        <i class="fa-regular fa-calendar mr-1"></i><?= date('d M Y', strtotime($ach['achievement_date'])) ?>
                                    </p>
                                </div>

                                <div class="mt-3.5 p-3 rounded-2xl bg-slate-950/60 border border-white/5 space-y-1 text-[11px]">
                                    <div class="flex items-center justify-between">
                                        <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.detail.card.winner', 'Pemenang:')) ?></span>
                                        <span class="font-bold text-white"><?= htmlspecialchars($ach['student_name']) ?></span>
                                    </div>
                                    <div class="flex items-center justify-between text-[10px]">
                                        <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.detail.card.class_nisn', 'Kelas / NISN:')) ?></span>
                                        <span class="text-slate-300 font-mono"><?= htmlspecialchars($ach['class_name'] ?? __t('ekskul.detail.student_fallback', 'Siswa')) ?> (<?= htmlspecialchars($ach['nisn'] ?: '-') ?>)</span>
                                    </div>
                                </div>

                                <?php if (!empty($ach['description'])): ?>
                                    <p class="text-[11px] text-slate-300 mt-2.5 italic">
                                        "<?= htmlspecialchars($ach['description']) ?>"
                                    </p>
                                <?php endif; ?>
                            </div>

                            <?php $ach_vstatus = $ach['verification_status'] ?? (!empty($ach['verified_by']) ? 'terverifikasi' : 'menunggu'); ?>
                            <div class="mt-4 pt-3 border-t border-white/5 flex items-center justify-between gap-2 text-[10px] text-slate-400">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="px-2 py-0.5 rounded-full border font-bold uppercase tracking-wider <?= getEkskulVerificationBadge($ach_vstatus) ?>">
                                        <?= htmlspecialchars(getEkskulVerificationLabel($ach_vstatus)) ?>
                                    </span>
                                    <?php if (!empty($ach['certificate_doc'])): ?>
                                        <a href="<?= htmlspecialchars(resolveAssetUrl($ach['certificate_doc'], '../../')) ?>" target="_blank" class="text-blue-400 hover:text-blue-300" title="<?= htmlspecialchars(__t('ekskul.detail.title.cert_file', 'Berkas piagam'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-paperclip"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <?php if ($ach_vstatus === 'terverifikasi'): ?>
                                        <a href="print_certificate.php?achievement_id=<?= $ach['id'] ?>" target="_blank" class="text-amber-400 hover:text-amber-300 font-semibold">
                                            <i class="fa-solid fa-certificate mr-1"></i> <?= htmlspecialchars(__t('ekskul.detail.btn.certificate', 'Piagam')) ?>
                                        </a>
                                    <?php endif; ?>
                                    <a href="achievements.php" class="text-slate-300 hover:text-white font-semibold">
                                        <?= htmlspecialchars(__t('ekskul.detail.btn.manage', 'Kelola')) ?> <i class="fa-solid fa-arrow-right ml-1"></i>
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

</div>

<?php if ($can_manage): ?>
<!-- ============================================================== -->
<!-- MODAL: EDIT ANGGOTA & NILAI RAPOR (PEMBINA / ADMIN) -->
<!-- ============================================================== -->
<div id="editMemberModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-user-pen text-amber-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.detail.modal.edit_member_title', 'Edit Keanggotaan & Predikat Rapor')) ?></span>
            </h3>
            <button type="button" onclick="closeModal('editMemberModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_member">
            <input type="hidden" name="member_id" id="modal_member_id">

            <div>
                <label class="block text-xs font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.student_name', 'Nama Siswa')) ?></label>
                <input type="text" id="modal_student_name" readonly
                       class="w-full bg-slate-950/60 border border-white/5 rounded-xl px-3 py-2 text-xs text-slate-300 font-bold">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.role', 'Jabatan di Ekskul')) ?></label>
                    <select name="role" id="modal_role" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
                        <option value="anggota"><?= htmlspecialchars(__t('ekskul.detail.role.anggota', 'Anggota')) ?></option>
                        <option value="ketua"><?= htmlspecialchars(__t('ekskul.detail.role.ketua', 'Ketua')) ?></option>
                        <option value="wakil_ketua"><?= htmlspecialchars(__t('ekskul.detail.role.wakil_ketua', 'Wakil Ketua')) ?></option>
                        <option value="sekretaris"><?= htmlspecialchars(__t('ekskul.detail.role.sekretaris', 'Sekretaris')) ?></option>
                        <option value="bendahara"><?= htmlspecialchars(__t('ekskul.detail.role.bendahara', 'Bendahara')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.member_status', 'Status Keaktifan')) ?></label>
                    <select name="status" id="modal_status" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
                        <option value="aktif"><?= htmlspecialchars(__t('ekskul.detail.status.active', 'Aktif')) ?></option>
                        <option value="menunggu"><?= htmlspecialchars(__t('ekskul.detail.status.pending', 'Menunggu')) ?></option>
                        <option value="nonaktif"><?= htmlspecialchars(__t('ekskul.detail.status.inactive', 'Nonaktif')) ?></option>
                        <option value="ditolak"><?= htmlspecialchars(__t('ekskul.detail.status.rejected', 'Ditolak')) ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.grade_predicate', 'Predikat Nilai Rapor')) ?></label>
                <select name="grade_predicate" id="modal_grade_predicate" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
                    <option value="A"><?= htmlspecialchars(__t('ekskul.detail.predicate.a', 'A - Sangat Baik (Aktif & Berprestasi)')) ?></option>
                    <option value="B"><?= htmlspecialchars(__t('ekskul.detail.predicate.b', 'B - Baik (Konsisten & Bertanggung Jawab)')) ?></option>
                    <option value="C"><?= htmlspecialchars(__t('ekskul.detail.predicate.c', 'C - Cukup (Perlu Ditingkatkan Keaktifannya)')) ?></option>
                    <option value="D"><?= htmlspecialchars(__t('ekskul.detail.predicate.d', 'D - Kurang')) ?></option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.grade_notes', 'Catatan Pembina untuk Rapor')) ?></label>
                <textarea name="grade_notes" id="modal_grade_notes" rows="3" placeholder="<?= htmlspecialchars(__t('ekskul.detail.placeholder.grade_notes', 'Tuliskan catatan perkembangan karakter, kedisiplinan, dan capaian siswa...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200 focus:outline-none focus:border-amber-500"></textarea>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('editMemberModal')" class="px-4 py-2 rounded-xl bg-slate-800 text-xs font-semibold text-white"><?= htmlspecialchars(__t('ekskul.detail.btn.cancel', 'Batal')) ?></button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white shadow-lg shadow-amber-500/20"><?= htmlspecialchars(__t('ekskul.detail.btn.save_changes', 'Simpan Perubahan')) ?></button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL: BUAT SESI LATIHAN BARU -->
<!-- ============================================================== -->
<div id="createActivityModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-calendar-plus text-blue-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.detail.modal.create_activity_title', 'Buat Agenda Sesi Latihan Baru')) ?></span>
            </h3>
            <button type="button" onclick="closeModal('createActivityModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_activity">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.activity_date', 'Tanggal Sesi Latihan')) ?></label>
                <input type="date" name="activity_date" value="<?= date('Y-m-d') ?>" required
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.activity_title', 'Judul / Topik Agenda')) ?></label>
                <input type="text" name="activity_title" required placeholder="<?= htmlspecialchars(__t('ekskul.detail.placeholder.activity_title', 'Contoh: Latihan Formasi & Ketahanan Fisik'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.activity_desc', 'Deskripsi / Materi Latihan')) ?></label>
                <textarea name="description" rows="3" placeholder="<?= htmlspecialchars(__t('ekskul.detail.placeholder.activity_desc', 'Uraikan rangkaian kegiatan tatap muka...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200"></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.photo_optional', 'Foto Dokumentasi (opsional)')) ?></label>
                <input type="file" name="documentation_photo" accept=".jpg,.jpeg,.png,.webp"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-300 file:mr-3 file:px-3 file:py-1 file:rounded-lg file:border-0 file:bg-blue-600 file:text-white file:text-[11px] file:font-bold">
                <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('ekskul.detail.photo_hint', 'JPG/PNG/WEBP, maksimal 3MB.')) ?></p>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('createActivityModal')" class="px-4 py-2 rounded-xl bg-slate-800 text-xs font-semibold text-white"><?= htmlspecialchars(__t('ekskul.detail.btn.cancel', 'Batal')) ?></button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white shadow-lg shadow-blue-500/20"><?= htmlspecialchars(__t('ekskul.detail.btn.create_session', 'Buat Sesi Latihan')) ?></button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL: EDIT SESI LATIHAN -->
<!-- ============================================================== -->
<div id="editActivityModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-pen-to-square text-blue-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.detail.modal.edit_activity_title', 'Edit Sesi Latihan')) ?></span>
            </h3>
            <button type="button" onclick="closeModal('editActivityModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="edit_activity">
            <input type="hidden" name="activity_id" id="edit_act_id">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.activity_date', 'Tanggal Sesi Latihan')) ?></label>
                <input type="date" name="activity_date" id="edit_act_date" required
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.activity_title', 'Judul / Topik Agenda')) ?></label>
                <input type="text" name="activity_title" id="edit_act_title" required
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.activity_desc', 'Deskripsi / Materi Latihan')) ?></label>
                <textarea name="description" id="edit_act_desc" rows="3"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200"></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.replace_photo', 'Ganti Foto Dokumentasi (opsional)')) ?></label>
                <input type="file" name="documentation_photo" accept=".jpg,.jpeg,.png,.webp"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-300 file:mr-3 file:px-3 file:py-1 file:rounded-lg file:border-0 file:bg-blue-600 file:text-white file:text-[11px] file:font-bold">
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('editActivityModal')" class="px-4 py-2 rounded-xl bg-slate-800 text-xs font-semibold text-white"><?= htmlspecialchars(__t('ekskul.detail.btn.cancel', 'Batal')) ?></button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white shadow-lg shadow-blue-500/20"><?= htmlspecialchars(__t('ekskul.detail.btn.save_changes', 'Simpan Perubahan')) ?></button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL: CATAT PRESTASI BARU -->
<!-- ============================================================== -->
<div id="addAchievementModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-trophy text-amber-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.detail.modal.add_achievement_title', 'Catat Prestasi Kejuaraan Siswa')) ?></span>
            </h3>
            <button type="button" onclick="closeModal('addAchievementModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_achievement">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.student_achiever', 'Siswa Peraih Prestasi')) ?> <span class="text-rose-400">*</span></label>
                <select name="student_id" required class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
                    <option value=""><?= htmlspecialchars(__t('ekskul.detail.option.select_student_member', '-- Pilih Siswa Anggota --')) ?></option>
                    <?php foreach ($members as $mem): ?>
                        <?php if ($mem['status'] === 'ditolak') continue; ?>
                        <option value="<?= $mem['student_id'] ?>"><?= htmlspecialchars($mem['student_name']) ?> (<?= htmlspecialchars($mem['class_name'] ?? __t('ekskul.detail.student_fallback', 'Siswa')) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.competition', 'Nama Kompetisi / Turnamen')) ?> <span class="text-rose-400">*</span></label>
                <input type="text" name="competition_name" required placeholder="<?= htmlspecialchars(__t('ekskul.detail.placeholder.competition', 'Contoh: Turnamen Futsal Piala Walikota 2026'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.rank', 'Peringkat / Juara')) ?></label>
                    <input type="text" name="rank_achieved" required placeholder="<?= htmlspecialchars(__t('ekskul.detail.placeholder.rank', 'Contoh: Juara 1 / Medali Emas'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.level', 'Tingkat Penyelenggaraan')) ?></label>
                    <select name="level" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
                        <option value="sekolah"><?= htmlspecialchars(__t('ekskul.detail.level.sekolah', 'Sekolah')) ?></option>
                        <option value="kecamatan"><?= htmlspecialchars(__t('ekskul.detail.level.kecamatan', 'Kecamatan')) ?></option>
                        <option value="kabupaten" selected><?= htmlspecialchars(__t('ekskul.detail.level.kabupaten', 'Kabupaten / Kota')) ?></option>
                        <option value="provinsi"><?= htmlspecialchars(__t('ekskul.detail.level.provinsi', 'Provinsi')) ?></option>
                        <option value="nasional"><?= htmlspecialchars(__t('ekskul.detail.level.nasional', 'Nasional')) ?></option>
                        <option value="internasional"><?= htmlspecialchars(__t('ekskul.detail.level.internasional', 'Internasional')) ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.achievement_date', 'Tanggal Kejuaraan')) ?></label>
                <input type="date" name="achievement_date" value="<?= date('Y-m-d') ?>" required
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.achievement_desc', 'Deskripsi Tambahan / Catatan Dewan Juri')) ?></label>
                <textarea name="description" rows="2" placeholder="<?= htmlspecialchars(__t('ekskul.detail.placeholder.achievement_desc', 'Keterangan kategori lomba atau penghargaan khusus...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200"></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.detail.field.certificate', 'Berkas Piagam / Sertifikat (opsional)')) ?></label>
                <input type="file" name="certificate_doc" accept=".pdf,.jpg,.jpeg,.png"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-300 file:mr-3 file:px-3 file:py-1 file:rounded-lg file:border-0 file:bg-amber-600 file:text-white file:text-[11px] file:font-bold">
                <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('ekskul.detail.cert_hint', 'PDF/JPG/PNG, maksimal 5MB.')) ?></p>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('addAchievementModal')" class="px-4 py-2 rounded-xl bg-slate-800 text-xs font-semibold text-white"><?= htmlspecialchars(__t('ekskul.detail.btn.cancel', 'Batal')) ?></button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white shadow-lg shadow-amber-500/20"><?= htmlspecialchars(__t('ekskul.detail.btn.save_achievement', 'Simpan Prestasi')) ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('hidden');
}
function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add('hidden');
}
function editMember(data) {
    document.getElementById('modal_member_id').value = data.id;
    document.getElementById('modal_student_name').value = data.student_name + ' (' + (data.nisn || '-') + ')';
    document.getElementById('modal_role').value = data.role;
    document.getElementById('modal_status').value = data.status;
    document.getElementById('modal_grade_predicate').value = data.grade_predicate || 'A';
    document.getElementById('modal_grade_notes').value = data.grade_notes || '';
    openModal('editMemberModal');
}
function editActivity(data) {
    document.getElementById('edit_act_id').value = data.id;
    document.getElementById('edit_act_date').value = data.activity_date || '';
    document.getElementById('edit_act_title').value = data.activity_title || '';
    document.getElementById('edit_act_desc').value = data.description || '';
    openModal('editActivityModal');
}
</script>

<?php
require_once __DIR__ . "/../includes/footer.php";
?>
