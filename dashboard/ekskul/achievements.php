<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/upload_helper.php";

requireLogin();

initEkskulTables($pdo);

$user_id   = (int)$_SESSION['user_id'];
$user_name = $_SESSION['user_name'] ?? 'Pengguna';
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_admin_or_staff = in_array($user_role, ['administrator', 'staf'], true);
$is_teacher        = ($user_role === 'guru');
$can_manage        = ($is_admin_or_staff || $is_teacher);

$message = "";
$message_type = "";

$error_map = [
    'unauthorized' => __t('ekskul.achievements.err.unauthorized', 'Anda tidak memiliki hak akses untuk tindakan tersebut.'),
    'not_found'    => __t('ekskul.achievements.err.not_found', 'Data prestasi tidak ditemukan.'),
];
if (!empty($_GET['error']) && isset($error_map[$_GET['error']])) {
    $message = $error_map[$_GET['error']];
    $message_type = 'error';
}

$allowed_levels = ['sekolah', 'kecamatan', 'kabupaten', 'provinsi', 'nasional', 'internasional'];

// -------------------------------------------------------------
// POST HANDLERS: TAMBAH, EDIT, REVIEW, HAPUS PRESTASI
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('ekskul.achievements.msg.csrf_invalid', 'Token CSRF tidak valid. Silakan coba kembali.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // 1. TAMBAH PRESTASI (GURU/ADMIN/STAF ATAU PENGAJUAN MANDIRI SISWA)
        if ($action === 'create_achievement') {
            if (!$can_manage && $user_role !== 'siswa') {
                $message = __t('ekskul.achievements.msg.access_denied', 'Akses ditolak. Peran Anda tidak diizinkan menambahkan catatan prestasi.');
                $message_type = "error";
            } else {
                $student_id = ($user_role === 'siswa') ? $user_id : (int)($_POST['student_id'] ?? 0);
                $ekskul_id  = !empty($_POST['extracurricular_id']) ? (int)$_POST['extracurricular_id'] : null;
                $comp_name  = trim($_POST['competition_name'] ?? '');
                $level      = in_array($_POST['level'] ?? '', $allowed_levels, true) ? $_POST['level'] : 'kabupaten';
                $rank       = trim($_POST['rank_achieved'] ?? '');
                $ach_date   = trim($_POST['achievement_date'] ?? date('Y-m-d'));
                $desc       = trim($_POST['description'] ?? '');
                $verifier   = $can_manage ? $user_id : null;
                $v_status   = $can_manage ? 'terverifikasi' : 'menunggu';
                $cert_path  = null;
                $upload_error = '';

                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ach_date)) {
                    $ach_date = date('Y-m-d');
                }
                $stmt_student = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'siswa'");
                $stmt_student->execute([$student_id]);
                $is_valid_student = (bool)$stmt_student->fetchColumn();

                if ($ekskul_id !== null) {
                    $stmt_eks = $pdo->prepare("SELECT id FROM extracurriculars WHERE id = ?");
                    $stmt_eks->execute([$ekskul_id]);
                    if (!$stmt_eks->fetchColumn()) {
                        $ekskul_id = null;
                    }
                }

                if (!empty($_FILES['certificate_doc']['name'])) {
                    $up_cert = saveSecureUpload($_FILES['certificate_doc'], 'ekskul/certificates', ['pdf', 'jpg', 'jpeg', 'png'], [], 5 * 1024 * 1024, 'ekskul_cert');
                    if (!$up_cert['success']) {
                        $upload_error = $up_cert['error'];
                    } else {
                        $cert_path = $up_cert['path'];
                    }
                }

                if (!$is_valid_student || empty($comp_name) || empty($rank)) {
                    $message = __t('ekskul.achievements.msg.required_fields', 'Nama siswa, nama kompetisi, dan peringkat juara wajib diisi dengan benar.');
                    $message_type = "error";
                } elseif ($upload_error !== '') {
                    $message = __t('ekskul.achievements.msg.upload_failed', 'Dokumen piagam gagal diunggah: ') . $upload_error;
                    $message_type = "error";
                } else {
                    $stmt_in = $pdo->prepare("
                        INSERT INTO extracurricular_achievements 
                        (extracurricular_id, student_id, competition_name, level, rank_achieved, achievement_date, certificate_doc, description, verified_by, verification_status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt_in->execute([$ekskul_id, $student_id, $comp_name, $level, $rank, $ach_date, $cert_path, $desc, $verifier, $v_status]);
                    logActivity($pdo, 'ADD_ACHIEVEMENT', "Menambahkan prestasi: '$comp_name' ($rank) untuk siswa ID #$student_id");
                    $message = $can_manage
                        ? __t('ekskul.achievements.msg.created', 'Catatan prestasi dan piagam penghargaan berhasil didokumentasikan!')
                        : __t('ekskul.achievements.msg.submitted', 'Pengajuan prestasi berhasil dikirim dan menunggu verifikasi pembina.');
                    $message_type = "success";
                }
            }
        }

        // 2. EDIT PRESTASI (VERIFIKATOR / PEMBINA)
        elseif ($action === 'edit_achievement' && $can_manage) {
            $ach_id    = (int)($_POST['achievement_id'] ?? 0);
            $student_id = (int)($_POST['student_id'] ?? 0);
            $ekskul_id = !empty($_POST['extracurricular_id']) ? (int)$_POST['extracurricular_id'] : null;
            $comp_name = trim($_POST['competition_name'] ?? '');
            $level     = in_array($_POST['level'] ?? '', $allowed_levels, true) ? $_POST['level'] : 'kabupaten';
            $rank      = trim($_POST['rank_achieved'] ?? '');
            $ach_date  = trim($_POST['achievement_date'] ?? date('Y-m-d'));
            $desc      = trim($_POST['description'] ?? '');
            $upload_error = '';

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ach_date)) {
                $ach_date = date('Y-m-d');
            }

            $stmt_ach_old = $pdo->prepare("SELECT * FROM extracurricular_achievements WHERE id = ?");
            $stmt_ach_old->execute([$ach_id]);
            $old_ach = $stmt_ach_old->fetch();

            $stmt_student = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'siswa'");
            $stmt_student->execute([$student_id]);
            $is_valid_student = (bool)$stmt_student->fetchColumn();

            if (!$old_ach) {
                $message = __t('ekskul.achievements.err.not_found', 'Data prestasi tidak ditemukan.');
                $message_type = "error";
            } elseif (!$is_valid_student || empty($comp_name) || empty($rank)) {
                $message = __t('ekskul.achievements.msg.required_fields', 'Nama siswa, nama kompetisi, dan peringkat juara wajib diisi dengan benar.');
                $message_type = "error";
            } else {
                $cert_path = $old_ach['certificate_doc'];
                $old_cert_to_delete = null;
                if (!empty($_FILES['certificate_doc']['name'])) {
                    $up_cert = saveSecureUpload($_FILES['certificate_doc'], 'ekskul/certificates', ['pdf', 'jpg', 'jpeg', 'png'], [], 5 * 1024 * 1024, 'ekskul_cert');
                    if (!$up_cert['success']) {
                        $upload_error = $up_cert['error'];
                    } else {
                        $cert_path = $up_cert['path'];
                        $old_cert_to_delete = $old_ach['certificate_doc'];
                    }
                }

                if ($upload_error !== '') {
                    $message = __t('ekskul.achievements.msg.upload_failed', 'Dokumen piagam gagal diunggah: ') . $upload_error;
                    $message_type = "error";
                } else {
                    if ($ekskul_id !== null) {
                        $stmt_eks = $pdo->prepare("SELECT id FROM extracurriculars WHERE id = ?");
                        $stmt_eks->execute([$ekskul_id]);
                        if (!$stmt_eks->fetchColumn()) {
                            $ekskul_id = null;
                        }
                    }
                    try {
                        $stmt_up_ach = $pdo->prepare("
                            UPDATE extracurricular_achievements
                            SET extracurricular_id = ?, student_id = ?, competition_name = ?, level = ?,
                                rank_achieved = ?, achievement_date = ?, certificate_doc = ?, description = ?
                            WHERE id = ?
                        ");
                        $stmt_up_ach->execute([$ekskul_id, $student_id, $comp_name, $level, $rank, $ach_date, $cert_path, $desc, $ach_id]);
                        if (!empty($old_cert_to_delete)) {
                            @unlink(dirname(__DIR__, 2) . '/' . ltrim($old_cert_to_delete, '/'));
                        }
                        logActivity($pdo, 'UPDATE_ACHIEVEMENT', "Memperbarui prestasi ID #$ach_id: '$comp_name'");
                        $message = __t('ekskul.achievements.msg.updated', 'Data prestasi berhasil diperbarui.');
                        $message_type = "success";
                    } catch (Exception $e_up_ach) {
                        $message = __t('ekskul.achievements.msg.update_failed', 'Gagal memperbarui prestasi: ') . $e_up_ach->getMessage();
                        $message_type = "error";
                    }
                }
            }
        }

        // 3. VERIFIKASI / TOLAK PRESTASI SISWA
        elseif ($action === 'review_achievement' && $can_manage) {
            $ach_id = (int)($_POST['achievement_id'] ?? 0);
            $decision = ($_POST['decision'] ?? '') === 'terverifikasi' ? 'terverifikasi' : 'ditolak';
            $notes = trim($_POST['verification_notes'] ?? '');

            $stmt_ach_rev = $pdo->prepare("SELECT * FROM extracurricular_achievements WHERE id = ?");
            $stmt_ach_rev->execute([$ach_id]);
            $review_ach = $stmt_ach_rev->fetch();

            if (!$review_ach) {
                $message = __t('ekskul.achievements.err.not_found', 'Data prestasi tidak ditemukan.');
                $message_type = "error";
            } else {
                $verifier = ($decision === 'terverifikasi') ? $user_id : null;
                $stmt_rev = $pdo->prepare("UPDATE extracurricular_achievements SET verification_status = ?, verification_notes = ?, verified_by = ? WHERE id = ?");
                $stmt_rev->execute([$decision, $notes, $verifier, $ach_id]);
                logActivity($pdo, 'REVIEW_ACHIEVEMENT', "Prestasi ID #$ach_id diputuskan: $decision");
                $message = ($decision === 'terverifikasi')
                    ? __t('ekskul.achievements.msg.verified', 'Prestasi berhasil diverifikasi dan piagam siap dicetak.')
                    : __t('ekskul.achievements.msg.rejected', 'Prestasi ditolak. Siswa dapat memperbaiki data lalu mengajukan ulang.');
                $message_type = "success";
            }
        }

        // 4. HAPUS PRESTASI
        elseif ($action === 'delete_achievement' && $can_manage) {
            $ach_id = (int)($_POST['achievement_id'] ?? 0);

            $stmt_ach_del = $pdo->prepare("SELECT * FROM extracurricular_achievements WHERE id = ?");
            $stmt_ach_del->execute([$ach_id]);
            $del_ach = $stmt_ach_del->fetch();

            if (!$del_ach) {
                $message = __t('ekskul.achievements.err.not_found', 'Data prestasi tidak ditemukan.');
                $message_type = "error";
            } else {
                $stmt_del_ach = $pdo->prepare("DELETE FROM extracurricular_achievements WHERE id = ?");
                $stmt_del_ach->execute([$ach_id]);
                if (!empty($del_ach['certificate_doc'])) {
                    @unlink(dirname(__DIR__, 2) . '/' . ltrim($del_ach['certificate_doc'], '/'));
                }
                logActivity($pdo, 'DELETE_ACHIEVEMENT', "Menghapus prestasi ID #$ach_id");
                $message = __t('ekskul.achievements.msg.deleted', 'Catatan prestasi berhasil dihapus.');
                $message_type = "success";
            }
        }
    }
}

// -------------------------------------------------------------
// FILTER, EKSPOR CSV, & DATA TAMPILAN
// -------------------------------------------------------------
$filter_level  = trim($_GET['level'] ?? '');
$filter_ekskul = (int)($_GET['ekskul_id'] ?? 0);
$filter_status = trim($_GET['status'] ?? '');
$search_q      = trim($_GET['q'] ?? '');

$sql = "
    SELECT ach.*, u.name as student_name, u.nisn, u.gender, c.name as class_name,
           e.name as ekskul_name, e.code as ekskul_code, e.logo_icon,
           uv.name as verifier_name
    FROM extracurricular_achievements ach
    JOIN users u ON ach.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN extracurriculars e ON ach.extracurricular_id = e.id
    LEFT JOIN users uv ON ach.verified_by = uv.id
    WHERE 1=1
";
$params = [];

if (!empty($filter_level) && in_array($filter_level, $allowed_levels, true)) {
    $sql .= " AND ach.level = ?";
    $params[] = $filter_level;
}
if ($filter_ekskul > 0) {
    $sql .= " AND ach.extracurricular_id = ?";
    $params[] = $filter_ekskul;
}
if (in_array($filter_status, ['menunggu', 'terverifikasi', 'ditolak'], true)) {
    $sql .= " AND ach.verification_status = ?";
    $params[] = $filter_status;
}
if (!empty($search_q)) {
    $sql .= " AND (u.name LIKE ? OR ach.competition_name LIKE ? OR ach.rank_achieved LIKE ?)";
    $params[] = "%$search_q%";
    $params[] = "%$search_q%";
    $params[] = "%$search_q%";
}

$sql .= " ORDER BY ach.achievement_date DESC, ach.id DESC";

$filter_qs = (!empty($filter_level) ? '&level=' . urlencode($filter_level) : '')
    . ($filter_ekskul > 0 ? '&ekskul_id=' . $filter_ekskul : '')
    . (in_array($filter_status, ['menunggu', 'terverifikasi', 'ditolak'], true) ? '&status=' . urlencode($filter_status) : '');

// Ekspor CSV jika diminta
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!$can_manage) {
        header("Location: achievements.php?error=unauthorized");
        exit;
    }
    $stmt_csv = $pdo->prepare($sql);
    $stmt_csv->execute($params);
    $data_csv = $stmt_csv->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rekap_prestasi_sekolah_' . date('Ymd_His') . '.csv"');
    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    fputcsv($output, [__t('ekskul.achievements.csv.title', 'REKAPITULASI PRESTASI & PENGHARGAAN SISWA (STANDAR AKREDITASI BAN-SM)')]);
    fputcsv($output, [__t('ekskul.achievements.csv.download_date', 'Tanggal Unduh'), date('d/m/Y H:i:s') . ' WIB']);
    fputcsv($output, [__t('ekskul.achievements.csv.total', 'Total Prestasi Terdata'), count($data_csv)]);
    fputcsv($output, []);
    fputcsv($output, [__t('ekskul.achievements.csv.no', 'No'), __t('ekskul.achievements.csv.student', 'Nama Siswa'), 'NISN', __t('ekskul.achievements.csv.class', 'Kelas'), __t('ekskul.achievements.csv.competition', 'Nama Kompetisi / Turnamen'), __t('ekskul.achievements.csv.rank', 'Peringkat / Juara'), __t('ekskul.achievements.csv.level', 'Tingkat'), __t('ekskul.achievements.csv.date', 'Tanggal'), __t('ekskul.achievements.csv.ekskul', 'Organisasi / Ekskul'), __t('ekskul.achievements.csv.status', 'Status Verifikasi'), __t('ekskul.achievements.csv.verifier', 'Verifikator'), __t('ekskul.achievements.csv.verification_notes', 'Catatan Verifikasi')]);

    $no = 1;
    foreach ($data_csv as $r) {
        $v_status = $r['verification_status'] ?? (!empty($r['verified_by']) ? 'terverifikasi' : 'menunggu');
        fputcsv($output, array_map('sanitizeCsvCell', [
            $no++,
            $r['student_name'],
            $r['nisn'] ?: '-',
            $r['class_name'] ?: '-',
            $r['competition_name'],
            $r['rank_achieved'],
            strtoupper($r['level']),
            date('d/m/Y', strtotime($r['achievement_date'])),
            $r['ekskul_name'] ?: __t('ekskul.achievements.csv.general', 'Umum / Akademik'),
            getEkskulVerificationLabel($v_status),
            $r['verifier_name'] ?: '-',
            $r['verification_notes'] ?? ''
        ]));
    }
    fclose($output);
    exit;
}

$stmt_ach = $pdo->prepare($sql);
$stmt_ach->execute($params);
$achievements = $stmt_ach->fetchAll(PDO::FETCH_ASSOC);

// Metrik Tingkatan Prestasi
$stat_intl  = (int)$pdo->query("SELECT COUNT(*) FROM extracurricular_achievements WHERE level = 'internasional'")->fetchColumn();
$stat_nas   = (int)$pdo->query("SELECT COUNT(*) FROM extracurricular_achievements WHERE level = 'nasional'")->fetchColumn();
$stat_prov  = (int)$pdo->query("SELECT COUNT(*) FROM extracurricular_achievements WHERE level = 'provinsi'")->fetchColumn();
$stat_kab   = (int)$pdo->query("SELECT COUNT(*) FROM extracurricular_achievements WHERE level = 'kabupaten'")->fetchColumn();
$stat_pending = (int)$pdo->query("SELECT COUNT(*) FROM extracurricular_achievements WHERE verification_status = 'menunggu'")->fetchColumn();

// Dropdown data untuk form
$all_ekskul   = $pdo->query("SELECT id, name, code FROM extracurriculars WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$all_students = [];
if ($can_manage) {
    $all_students = $pdo->query("SELECT u.id, u.name, u.nisn, c.name as class_name FROM users u LEFT JOIN classes c ON u.class_id = c.id WHERE u.role = 'siswa' ORDER BY u.name ASC")->fetchAll(PDO::FETCH_ASSOC);
}

// Daftar anak untuk orang tua (menentukan tombol cetak piagam)
$viewer_child_ids = [];
if ($user_role === 'orang_tua') {
    $stmt_child_ids = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ?");
    $stmt_child_ids->execute([$user_id]);
    $viewer_child_ids = array_map('intval', $stmt_child_ids->fetchAll(PDO::FETCH_COLUMN));
}

$page_title = __t('ekskul.achievements.page_title', 'Hall of Fame - Galeri Prestasi Siswa');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Header Title & Action Buttons -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs text-slate-400 mb-1">
                <a href="../index.php" class="hover:text-blue-400 transition">Dashboard</a>
                <span><i class="fa-solid fa-chevron-right text-[10px]"></i></span>
                <a href="index.php" class="hover:text-blue-400 transition"><?= htmlspecialchars(__t('ekskul.achievements.breadcrumb.ekskul', 'Ekstrakurikuler')) ?></a>
                <span><i class="fa-solid fa-chevron-right text-[10px]"></i></span>
                <span class="text-amber-400 font-medium"><?= htmlspecialchars(__t('ekskul.achievements.breadcrumb.gallery', 'Galeri Prestasi')) ?></span>
            </div>
            <h1 class="text-2xl font-bold tracking-tight text-white flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-tr from-amber-500 via-orange-500 to-yellow-400 text-white shadow-lg shadow-amber-500/30 text-xl">
                    <i class="fa-solid fa-award"></i>
                </span>
                <span><?= htmlspecialchars(__t('ekskul.achievements.title', 'Hall of Fame & Galeri Prestasi Siswa')) ?></span>
            </h1>
            <p class="text-xs text-slate-400 mt-1">
                <?= htmlspecialchars(__t('ekskul.achievements.subtitle', 'Dokumentasi piagam penghargaan, piala kejuaraan lomba akademik dan non-akademik civitas sekolah.')) ?>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <?php if ($can_manage): ?>
                <a href="achievements.php?export=csv<?= $filter_qs ?>" 
                   class="px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 border border-white/10 text-xs font-semibold text-emerald-300 transition flex items-center gap-1.5">
                    <i class="fa-solid fa-file-csv text-emerald-400"></i>
                    <span><?= htmlspecialchars(__t('ekskul.achievements.export_csv', 'Unduh CSV Akreditasi')) ?></span>
                </a>
            <?php endif; ?>

            <?php if ($can_manage || $user_role === 'siswa'): ?>
                <button type="button" onclick="openAchievementModal('create')"
                        class="px-4 py-2 rounded-xl bg-gradient-to-r from-amber-600 to-orange-600 hover:from-amber-500 hover:to-orange-500 text-xs font-bold text-white shadow-lg shadow-amber-500/20 transition cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-plus"></i>
                    <span><?= htmlspecialchars(__t('ekskul.achievements.add_new', 'Catat Prestasi Baru')) ?></span>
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

    <!-- 4 Metrik Prestasi Berjenjang -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="p-4 rounded-2xl bg-slate-900/80 border border-purple-500/20 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[10px] font-bold text-purple-400 uppercase tracking-wider block"><?= htmlspecialchars(__t('ekskul.achievements.level.internasional', 'Internasional')) ?></span>
                    <span class="text-2xl font-black text-white mt-1 block"><?= $stat_intl ?></span>
                    <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.metric.intl_desc', 'Kejuaraan dunia')) ?></span>
                </div>
                <div class="h-10 w-10 rounded-xl bg-purple-500/10 border border-purple-500/20 flex items-center justify-center text-purple-400 text-lg">
                    <i class="fa-solid fa-earth-americas"></i>
                </div>
            </div>
        </div>

        <div class="p-4 rounded-2xl bg-slate-900/80 border border-rose-500/20 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[10px] font-bold text-rose-400 uppercase tracking-wider block"><?= htmlspecialchars(__t('ekskul.achievements.metric.national', 'Tingkat Nasional')) ?></span>
                    <span class="text-2xl font-black text-white mt-1 block"><?= $stat_nas ?></span>
                    <span class="text-[10px] text-slate-400">OSN, O2SN, FLS2N</span>
                </div>
                <div class="h-10 w-10 rounded-xl bg-rose-500/10 border border-rose-500/20 flex items-center justify-center text-rose-400 text-lg">
                    <i class="fa-solid fa-flag"></i>
                </div>
            </div>
        </div>

        <div class="p-4 rounded-2xl bg-slate-900/80 border border-amber-500/20 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[10px] font-bold text-amber-400 uppercase tracking-wider block"><?= htmlspecialchars(__t('ekskul.achievements.metric.province', 'Tingkat Provinsi')) ?></span>
                    <span class="text-2xl font-black text-white mt-1 block"><?= $stat_prov ?></span>
                    <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.metric.province_desc', 'Kejurda & Jambore')) ?></span>
                </div>
                <div class="h-10 w-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400 text-lg">
                    <i class="fa-solid fa-medal"></i>
                </div>
            </div>
        </div>

        <div class="p-4 rounded-2xl bg-slate-900/80 border border-blue-500/20 shadow-sm relative overflow-hidden group">
            <div class="flex items-center justify-between">
                <div>
                    <span class="text-[10px] font-bold text-blue-400 uppercase tracking-wider block"><?= htmlspecialchars(__t('ekskul.achievements.level.kabupaten', 'Kabupaten / Kota')) ?></span>
                    <span class="text-2xl font-black text-white mt-1 block"><?= $stat_kab ?></span>
                    <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.metric.kabupaten_desc', 'Porda & Antar-Pelajar')) ?></span>
                </div>
                <div class="h-10 w-10 rounded-xl bg-blue-500/10 border border-blue-500/20 flex items-center justify-center text-blue-400 text-lg">
                    <i class="fa-solid fa-trophy"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter & Search Controls -->
    <div class="p-4 rounded-2xl bg-slate-900/90 border border-white/10 flex flex-col md:flex-row md:items-center justify-between gap-3 shadow-md">
        <form method="GET" class="flex flex-wrap items-center gap-2.5 w-full md:w-auto">
            <select name="level" onchange="this.form.submit()" class="bg-slate-950 border border-white/10 rounded-xl px-3 py-1.5 text-xs text-slate-200">
                <option value=""><?= htmlspecialchars(__t('ekskul.achievements.filter.all_levels', '-- Semua Tingkat --')) ?></option>
                <option value="internasional" <?= $filter_level === 'internasional' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.level.internasional', 'Internasional')) ?></option>
                <option value="nasional" <?= $filter_level === 'nasional' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.level.nasional', 'Nasional')) ?></option>
                <option value="provinsi" <?= $filter_level === 'provinsi' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.level.provinsi', 'Provinsi')) ?></option>
                <option value="kabupaten" <?= $filter_level === 'kabupaten' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.level.kabupaten', 'Kabupaten / Kota')) ?></option>
                <option value="kecamatan" <?= $filter_level === 'kecamatan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.level.kecamatan', 'Kecamatan')) ?></option>
                <option value="sekolah" <?= $filter_level === 'sekolah' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.level.sekolah', 'Sekolah')) ?></option>
            </select>

            <select name="ekskul_id" onchange="this.form.submit()" class="bg-slate-950 border border-white/10 rounded-xl px-3 py-1.5 text-xs text-slate-200">
                <option value=""><?= htmlspecialchars(__t('ekskul.achievements.filter.all_clubs', '-- Semua Cabang Ekskul --')) ?></option>
                <?php foreach ($all_ekskul as $ae): ?>
                    <option value="<?= $ae['id'] ?>" <?= $filter_ekskul === (int)$ae['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ae['name']) ?></option>
                <?php endforeach; ?>
            </select>

            <select name="status" onchange="this.form.submit()" class="bg-slate-950 border border-white/10 rounded-xl px-3 py-1.5 text-xs text-slate-200">
                <option value=""><?= htmlspecialchars(__t('ekskul.achievements.filter.all_status', '-- Semua Status --')) ?></option>
                <option value="terverifikasi" <?= $filter_status === 'terverifikasi' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.status.verified', 'Terverifikasi')) ?></option>
                <option value="menunggu" <?= $filter_status === 'menunggu' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.status.pending', 'Menunggu Verifikasi')) ?></option>
                <option value="ditolak" <?= $filter_status === 'ditolak' ? 'selected' : '' ?>><?= htmlspecialchars(__t('ekskul.achievements.status.rejected', 'Ditolak')) ?></option>
            </select>

            <div class="relative flex-1 sm:w-64">
                <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="<?= htmlspecialchars(__t('ekskul.achievements.search_placeholder', 'Cari nama siswa / kejuaraan...'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl pl-8 pr-3 py-1.5 text-xs text-slate-200 placeholder:text-slate-500">
                <i class="fa-solid fa-magnifying-glass absolute left-3 top-2.5 text-xs text-slate-500"></i>
            </div>

            <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white transition">
                Filter
            </button>
            <?php if (!empty($filter_level) || $filter_ekskul > 0 || !empty($filter_status) || !empty($search_q)): ?>
                <a href="achievements.php" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-slate-400 transition">
                    Reset
                </a>
            <?php endif; ?>
        </form>

        <div class="flex items-center gap-3 text-xs text-slate-400 shrink-0">
            <?php if ($stat_pending > 0): ?>
                <span class="px-2.5 py-1 rounded-full bg-amber-500/10 border border-amber-500/30 text-amber-300 font-semibold">
                    <i class="fa-solid fa-hourglass-half mr-1"></i><?= $stat_pending ?> <?= htmlspecialchars(__t('ekskul.achievements.pending_badge', 'menunggu verifikasi')) ?>
                </span>
            <?php endif; ?>
            <span><?= htmlspecialchars(__t('ekskul.achievements.found', 'Ditemukan:')) ?> <strong class="text-white"><?= count($achievements) ?></strong> <?= htmlspecialchars(__t('ekskul.achievements.found_unit', 'Prestasi')) ?></span>
        </div>
    </div>

    <!-- Grid Kartu Prestasi Visual -->
    <?php if (empty($achievements)): ?>
        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-12 text-center">
            <i class="fa-solid fa-award text-4xl text-slate-500 mb-2"></i>
            <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('ekskul.achievements.empty.title', 'Tidak Ada Data Prestasi Ditemukan')) ?></h3>
            <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('ekskul.achievements.empty.hint', 'Belum ada catatan kejuaraan yang sesuai dengan filter atau kata kunci Anda.')) ?></p>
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
                $ach_vstatus = $ach['verification_status'] ?? (!empty($ach['verified_by']) ? 'terverifikasi' : 'menunggu');
                $is_own_or_child = ((int)$ach['student_id'] === $user_id) || in_array((int)$ach['student_id'], $viewer_child_ids, true);
                $can_print_cert = $can_manage || ($user_role === 'siswa' && (int)$ach['student_id'] === $user_id) || ($user_role === 'orang_tua' && $is_own_or_child);
            ?>
                <div class="rounded-3xl border border-amber-500/20 bg-slate-900/90 p-5 flex flex-col justify-between hover:border-amber-500/50 transition-all duration-200 shadow-xl relative group">
                    <div>
                        <div class="flex items-start justify-between gap-2">
                            <div class="h-11 w-11 rounded-2xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-amber-400 text-xl shadow group-hover:scale-105 transition-transform">
                                <i class="fa-solid <?= htmlspecialchars($ach['logo_icon'] ?: 'fa-medal') ?>"></i>
                            </div>
                            <div class="flex flex-col items-end gap-1">
                                <span class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full border <?= $level_badge ?>">
                                    <?= htmlspecialchars(__t('ekskul.achievements.card.level_prefix', 'Tingkat')) ?> <?= ucfirst($ach['level']) ?>
                                </span>
                                <span class="text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-full border <?= getEkskulVerificationBadge($ach_vstatus) ?>">
                                    <?= htmlspecialchars(getEkskulVerificationLabel($ach_vstatus)) ?>
                                </span>
                            </div>
                        </div>

                        <div class="mt-3.5">
                            <span class="text-xs font-extrabold text-amber-300 flex items-center gap-1.5">
                                <i class="fa-solid fa-trophy text-[11px]"></i>
                                <?= htmlspecialchars($ach['rank_achieved']) ?>
                            </span>
                            <h3 class="text-sm font-bold text-white mt-1 leading-snug">
                                <?= htmlspecialchars($ach['competition_name']) ?>
                            </h3>
                            <p class="text-[10px] text-slate-400 mt-1">
                                <i class="fa-regular fa-calendar mr-1"></i><?= date('d F Y', strtotime($ach['achievement_date'])) ?>
                            </p>
                        </div>

                        <!-- Info Siswa & Ekskul -->
                        <div class="mt-3.5 p-3 rounded-2xl bg-slate-950/60 border border-white/5 space-y-1.5 text-[11px]">
                            <div class="flex items-center justify-between">
                                <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.card.winner', 'Pemenang:')) ?></span>
                                <span class="font-bold text-white"><?= htmlspecialchars($ach['student_name']) ?></span>
                            </div>
                            <div class="flex items-center justify-between text-[10px]">
                                <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.card.class', 'Kelas')) ?><?= $can_manage ? ' / NISN' : '' ?>:</span>
                                <span class="text-slate-300 font-mono"><?= htmlspecialchars($ach['class_name'] ?? __t('ekskul.achievements.student_fallback', 'Siswa')) ?><?= $can_manage ? ' (' . htmlspecialchars($ach['nisn'] ?: '-') . ')' : '' ?></span>
                            </div>
                            <div class="flex items-center justify-between text-[10px]">
                                <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.card.ekskul', 'Cabang Ekskul:')) ?></span>
                                <span class="text-amber-400 font-medium"><?= htmlspecialchars($ach['ekskul_name'] ?? __t('ekskul.achievements.general_ekskul', 'Umum / Mandiri')) ?></span>
                            </div>
                        </div>

                        <?php if (!empty($ach['description'])): ?>
                            <p class="text-[11px] text-slate-300 mt-2.5 italic leading-relaxed">
                                "<?= htmlspecialchars($ach['description']) ?>"
                            </p>
                        <?php endif; ?>

                        <?php if ($ach_vstatus === 'ditolak' && !empty($ach['verification_notes'])): ?>
                            <p class="text-[10px] text-rose-300 mt-2">
                                <i class="fa-solid fa-circle-exclamation mr-1"></i><?= htmlspecialchars(__t('ekskul.achievements.card.review_notes', 'Catatan review:')) ?> <?= htmlspecialchars($ach['verification_notes']) ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <!-- Footer Action -->
                    <div class="mt-5 pt-3 border-t border-white/5 flex items-center justify-between gap-2 text-[11px]">
                        <div class="flex items-center gap-2 min-w-0">
                            <?php if (!empty($ach['certificate_doc'])): ?>
                                <a href="<?= htmlspecialchars(resolveAssetUrl($ach['certificate_doc'], '../../')) ?>" target="_blank"
                                   class="text-blue-400 hover:text-blue-300" title="<?= htmlspecialchars(__t('ekskul.achievements.cert_file', 'Berkas piagam'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-paperclip"></i>
                                </a>
                            <?php endif; ?>
                            <span class="text-[10px] text-slate-400 truncate">
                                <?= !empty($ach['verifier_name']) ? __t('ekskul.achievements.reviewer_prefix', 'Reviewer: ') . htmlspecialchars($ach['verifier_name']) : __t('ekskul.achievements.not_reviewed', 'Belum direview') ?>
                            </span>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            <?php if ($can_manage && $ach_vstatus === 'menunggu'): ?>
                                <button type="button" onclick="openReviewModal(<?= $ach['id'] ?>, <?= htmlspecialchars(json_encode($ach['competition_name']), ENT_QUOTES, 'UTF-8') ?>)"
                                        class="px-2.5 py-1 rounded-lg bg-emerald-500/15 hover:bg-emerald-500/25 border border-emerald-500/30 text-emerald-300 font-bold transition" title="<?= htmlspecialchars(__t('ekskul.achievements.title.review', 'Review Prestasi'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-check-double"></i>
                                </button>
                            <?php endif; ?>

                            <?php if ($can_manage): ?>
                                <button type="button" onclick="openAchievementModal('edit', <?= htmlspecialchars(json_encode($ach), ENT_QUOTES, 'UTF-8') ?>)"
                                        class="px-2.5 py-1 rounded-lg bg-blue-500/10 hover:bg-blue-500/20 border border-blue-500/30 text-blue-300 font-bold transition" title="<?= htmlspecialchars(__t('ekskul.achievements.title.edit', 'Edit Prestasi'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </button>
                                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('ekskul.achievements.confirm_delete', 'Hapus catatan prestasi ini beserta berkas piagamnya?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_achievement">
                                    <input type="hidden" name="achievement_id" value="<?= $ach['id'] ?>">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg text-slate-500 hover:text-rose-400 hover:bg-rose-500/10 transition" title="<?= htmlspecialchars(__t('ekskul.achievements.title.delete', 'Hapus Prestasi'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-trash-can"></i>
                                    </button>
                                </form>
                            <?php endif; ?>

                            <?php if ($ach_vstatus === 'terverifikasi' && $can_print_cert): ?>
                                <a href="print_certificate.php?achievement_id=<?= $ach['id'] ?>" target="_blank"
                                   class="px-3 py-1.5 rounded-xl bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 font-bold transition flex items-center gap-1.5">
                                    <i class="fa-solid fa-certificate text-xs"></i>
                                    <span><?= htmlspecialchars(__t('ekskul.achievements.print_certificate', 'Cetak Piagam')) ?></span>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</div>

<!-- ============================================================== -->
<!-- MODAL: TAMBAH / EDIT PRESTASI -->
<!-- ============================================================== -->
<div id="achievementModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-lg w-full p-6 shadow-2xl space-y-4 max-h-[90vh] overflow-y-auto custom-scrollbar">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 id="achievementModalTitle" class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-trophy text-amber-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.achievements.modal.create_title', 'Catat Prestasi Kejuaraan Siswa')) ?></span>
            </h3>
            <button type="button" onclick="closeModal('achievementModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" id="ach_action" value="create_achievement">
            <input type="hidden" name="achievement_id" id="ach_id">

            <?php if ($can_manage): ?>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.student_label', 'Peserta Didik Peraih Prestasi')) ?> <span class="text-rose-400">*</span></label>
                    <select name="student_id" id="ach_student" required class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                        <option value=""><?= htmlspecialchars(__t('ekskul.achievements.modal.select_student', '-- Pilih Siswa --')) ?></option>
                        <?php foreach ($all_students as $st): ?>
                            <option value="<?= $st['id'] ?>"><?= htmlspecialchars($st['name']) ?> (<?= htmlspecialchars($st['class_name'] ?? __t('ekskul.achievements.student_fallback', 'Siswa')) ?> - NISN: <?= htmlspecialchars($st['nisn'] ?: '-') ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php else: ?>
                <input type="hidden" name="student_id" value="<?= $user_id ?>">
                <div class="p-3 rounded-xl bg-slate-950/60 border border-white/5 text-xs">
                    <span class="text-slate-400"><?= htmlspecialchars(__t('ekskul.achievements.modal.submitter', 'Pengaju:')) ?></span>
                    <strong class="text-white ml-1"><?= htmlspecialchars($user_name) ?> (<?= htmlspecialchars(__t('ekskul.achievements.role_student', 'Siswa')) ?>)</strong>
                    <span class="block text-[10px] text-amber-400 mt-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.pending_hint', 'Prestasi akan berstatus menunggu verifikasi pembina.')) ?></span>
                </div>
            <?php endif; ?>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.ekskul_label', 'Cabang Ekstrakurikuler / Bidang')) ?></label>
                <select name="extracurricular_id" id="ach_ekskul" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                    <option value=""><?= htmlspecialchars(__t('ekskul.achievements.modal.general_option', '-- Umum / Mandiri --')) ?></option>
                    <?php foreach ($all_ekskul as $ae): ?>
                        <option value="<?= $ae['id'] ?>"><?= htmlspecialchars($ae['name']) ?> (<?= htmlspecialchars($ae['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.competition_label', 'Nama Kompetisi / Perlombaan')) ?> <span class="text-rose-400">*</span></label>
                <input type="text" name="competition_name" id="ach_comp" required placeholder="<?= htmlspecialchars(__t('ekskul.achievements.modal.competition_placeholder', 'Contoh: Lomba Debat Bahasa Inggris Tingkat Nasional 2026'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.rank_label', 'Peringkat / Juara')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="rank_achieved" id="ach_rank" required placeholder="<?= htmlspecialchars(__t('ekskul.achievements.modal.rank_placeholder', 'Contoh: Juara 1 / Medali Emas'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.level_label', 'Tingkat Penyelenggaraan')) ?></label>
                    <select name="level" id="ach_level" class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
                        <option value="sekolah"><?= htmlspecialchars(__t('ekskul.achievements.level.sekolah', 'Sekolah')) ?></option>
                        <option value="kecamatan"><?= htmlspecialchars(__t('ekskul.achievements.level.kecamatan', 'Kecamatan')) ?></option>
                        <option value="kabupaten"><?= htmlspecialchars(__t('ekskul.achievements.level.kabupaten', 'Kabupaten / Kota')) ?></option>
                        <option value="provinsi"><?= htmlspecialchars(__t('ekskul.achievements.level.provinsi', 'Provinsi')) ?></option>
                        <option value="nasional"><?= htmlspecialchars(__t('ekskul.achievements.level.nasional', 'Nasional')) ?></option>
                        <option value="internasional"><?= htmlspecialchars(__t('ekskul.achievements.level.internasional', 'Internasional')) ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.date_label', 'Tanggal Kejuaraan')) ?></label>
                <input type="date" name="achievement_date" id="ach_date" value="<?= date('Y-m-d') ?>" required
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-200 focus:outline-none focus:border-amber-500">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.desc_label', 'Deskripsi Tambahan / Penyelenggara')) ?></label>
                <textarea name="description" id="ach_desc" rows="2" placeholder="<?= htmlspecialchars(__t('ekskul.achievements.modal.desc_placeholder', 'Nama instansi penyelenggara atau nomor sertifikat...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200 focus:outline-none focus:border-amber-500"></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.cert_label', 'Berkas Piagam / Sertifikat (opsional)')) ?></label>
                <input type="file" name="certificate_doc" accept=".pdf,.jpg,.jpeg,.png"
                       class="w-full bg-slate-950 border border-white/10 rounded-xl px-3 py-2 text-xs text-slate-300 file:mr-3 file:px-3 file:py-1 file:rounded-lg file:border-0 file:bg-amber-600 file:text-white file:text-[11px] file:font-bold">
                <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('ekskul.achievements.modal.cert_hint', 'PDF/JPG/PNG, maksimal 5MB. Saat edit, unggah berkas baru untuk mengganti dokumen lama.')) ?></p>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('achievementModal')" class="px-4 py-2 rounded-xl bg-slate-800 text-xs font-semibold text-white"><?= htmlspecialchars(__t('ekskul.achievements.btn.cancel', 'Batal')) ?></button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white shadow-lg shadow-amber-500/20"><?= htmlspecialchars(__t('ekskul.achievements.btn.save', 'Simpan Prestasi')) ?></button>
            </div>
        </form>
    </div>
</div>

<?php if ($can_manage): ?>
<!-- ============================================================== -->
<!-- MODAL: REVIEW PRESTASI (VERIFIKASI / TOLAK) -->
<!-- ============================================================== -->
<div id="reviewAchievementModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-check-double text-emerald-400"></i>
                <span><?= htmlspecialchars(__t('ekskul.achievements.review.title', 'Review Prestasi Siswa')) ?></span>
            </h3>
            <button type="button" onclick="closeModal('reviewAchievementModal')" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <p class="text-xs text-slate-300"><?= htmlspecialchars(__t('ekskul.achievements.review.competition', 'Kompetisi:')) ?> <strong id="review_ach_name" class="text-white"></strong></p>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="review_achievement">
            <input type="hidden" name="achievement_id" id="review_ach_id">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('ekskul.achievements.review.notes_label', 'Catatan Verifikasi (opsional)')) ?></label>
                <textarea name="verification_notes" rows="3" placeholder="<?= htmlspecialchars(__t('ekskul.achievements.review.notes_placeholder', 'Contoh: sertifikat sesuai, juara sah tingkat kabupaten...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full bg-slate-950 border border-white/10 rounded-xl p-3 text-xs text-slate-200 focus:outline-none focus:border-emerald-500"></textarea>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeModal('reviewAchievementModal')" class="px-4 py-2 rounded-xl bg-slate-800 text-xs font-semibold text-white"><?= htmlspecialchars(__t('ekskul.achievements.btn.cancel', 'Batal')) ?></button>
                <button type="submit" name="decision" value="ditolak" class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-xs font-bold text-white"><?= htmlspecialchars(__t('ekskul.achievements.review.reject', 'Tolak')) ?></button>
                <button type="submit" name="decision" value="terverifikasi" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-xs font-bold text-white"><?= htmlspecialchars(__t('ekskul.achievements.review.verify', 'Verifikasi')) ?></button>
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
function openAchievementModal(mode, data) {
    data = data || {};
    const isEdit = mode === 'edit';
    document.getElementById('achievementModalTitle').innerHTML = isEdit
        ? '<i class="fa-solid fa-pen-to-square text-amber-400"></i><span>' + <?= json_encode(__t('ekskul.achievements.modal.edit_title', 'Edit Prestasi')) ?> + '</span>'
        : '<i class="fa-solid fa-trophy text-amber-400"></i><span>' + <?= json_encode(__t('ekskul.achievements.modal.create_title', 'Catat Prestasi Kejuaraan Siswa')) ?> + '</span>';
    document.getElementById('ach_action').value = isEdit ? 'edit_achievement' : 'create_achievement';
    document.getElementById('ach_id').value = data.id || '';

    const st = document.getElementById('ach_student');
    if (st) st.value = data.student_id || '';
    document.getElementById('ach_ekskul').value = data.extracurricular_id || '';
    document.getElementById('ach_comp').value = data.competition_name || '';
    document.getElementById('ach_rank').value = data.rank_achieved || '';
    document.getElementById('ach_level').value = data.level || 'kabupaten';
    document.getElementById('ach_date').value = data.achievement_date || '<?= date('Y-m-d') ?>';
    document.getElementById('ach_desc').value = data.description || '';

    openModal('achievementModal');
}
function openReviewModal(id, competitionName) {
    document.getElementById('review_ach_id').value = id;
    document.getElementById('review_ach_name').textContent = competitionName || '-';
    openModal('reviewAchievementModal');
}
</script>

<?php
require_once __DIR__ . "/../includes/footer.php";
?>
