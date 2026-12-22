<?php
/**
 * Manajemen Pengajuan & Kuota Cuti Pegawai (Cuti GTK - Guru & Tenaga Kependidikan)
 * Standar Urusan Kepegawaian & Tata Usaha Sekolah - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';

if (!in_array($user_role, ['administrator', 'staf', 'guru'], true)) {
    header("Location: ../index.php");
    exit;
}

$is_staff_or_admin = in_array($user_role, ['administrator', 'staf'], true);
$school_info = getSchoolSettings($pdo);
$page_title  = __t('presensi.leave.page_title', 'Manajemen Cuti & Izin Pegawai (GTK)');

// 1. Auto-create tabel staff_leaves jika belum ada
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `staff_leaves` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `leave_type` ENUM('tahunan', 'sakit', 'melahirkan', 'alasan_penting', 'besar', 'studi') NOT NULL DEFAULT 'tahunan',
        `start_date` DATE NOT NULL,
        `end_date` DATE NOT NULL,
        `total_days` INT NOT NULL DEFAULT 1,
        `reason` TEXT NOT NULL,
        `emergency_contact` VARCHAR(100) DEFAULT NULL,
        `attachment_url` VARCHAR(255) DEFAULT NULL,
        `status` ENUM('menunggu', 'disetujui', 'ditolak') NOT NULL DEFAULT 'menunggu',
        `approved_by` INT DEFAULT NULL,
        `approved_at` DATETIME DEFAULT NULL,
        `rejection_notes` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`user_id`),
        INDEX (`status`),
        INDEX (`start_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";
$current_year = date('Y');

// Handler POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('presensi.leave.err_csrf', 'Token keamanan tidak valid atau sesi telah kedaluwarsa.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // A. Pengajuan Cuti Baru (Guru / Staf)
        if ($action === 'submit_leave') {
            $target_user_id = $is_staff_or_admin && !empty($_POST['applicant_id']) ? (int)$_POST['applicant_id'] : $user_id;
            $leave_type     = $_POST['leave_type'] ?? 'tahunan';
            $start_date     = $_POST['start_date'] ?? '';
            $end_date       = $_POST['end_date'] ?? '';
            $reason         = trim($_POST['reason'] ?? '');
            $emergency      = trim($_POST['emergency_contact'] ?? '');

            if (!$start_date || !$end_date || empty($reason)) {
                $message = __t('presensi.leave.err_required', 'Tanggal mulai, tanggal selesai, dan alasan cuti wajib diisi.');
                $message_type = "error";
            } elseif ($start_date > $end_date) {
                $message = __t('presensi.leave.err_date_order', 'Tanggal mulai tidak boleh lebih besar dari tanggal selesai.');
                $message_type = "error";
            } else {
                // Hitung total hari kerja (Senin - Sabtu, exclude Minggu)
                $d_start = new DateTime($start_date);
                $d_end   = new DateTime($end_date);
                $d_end->modify('+1 day'); // Inclusive
                $period  = new DatePeriod($d_start, new DateInterval('P1D'), $d_end);

                $total_days = 0;
                foreach ($period as $dt) {
                    if ($dt->format('N') != 7) { // 7 = Minggu
                        $total_days++;
                    }
                }
                $total_days = max(1, $total_days);

                // Cek kuota cuti tahunan jika jenisnya cuti tahunan
                $max_quota = 12;
                if ($leave_type === 'tahunan') {
                    $stmt_used = $pdo->prepare("
                        SELECT COALESCE(SUM(total_days), 0) FROM staff_leaves 
                        WHERE user_id = ? AND leave_type = 'tahunan' AND status = 'disetujui' AND YEAR(start_date) = ?
                    ");
                    $stmt_used->execute([$target_user_id, date('Y', strtotime($start_date))]);
                    $used_quota = (int)$stmt_used->fetchColumn();

                    if (($used_quota + $total_days) > $max_quota) {
                        $sisa = max(0, $max_quota - $used_quota);
                        $message = __tf('presensi.leave.quota_exceeded', ['remaining' => $sisa, 'days' => $total_days], 'Sisa kuota cuti tahunan Anda tahun ini hanya :remaining hari. Pengajuan :days hari melebihi batas.');
                        $message_type = "error";
                    }
                }

                if ($message_type !== 'error') {
                    // Upload Lampiran Surat Dokter / Bukti jika ada
                    $attachment_url = null;
                    if (isset($_FILES['attachment_file']) && $_FILES['attachment_file']['error'] === UPLOAD_ERR_OK) {
                        $upRes = saveSecureUpload(
                            $_FILES['attachment_file'],
                            'leaves',
                            ['jpg', 'jpeg', 'png', 'pdf'],
                            [],
                            2097152,
                            'cuti_' . $target_user_id
                        );
                        if ($upRes['success']) {
                            $attachment_url = $upRes['path'];
                        } else {
                            $message = $upRes['error'];
                            $message_type = 'error';
                        }
                    }

                    $stmt_ins = $pdo->prepare("
                        INSERT INTO staff_leaves 
                        (user_id, leave_type, start_date, end_date, total_days, reason, emergency_contact, attachment_url, status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'menunggu')
                    ");
                    $stmt_ins->execute([$target_user_id, $leave_type, $start_date, $end_date, $total_days, $reason, $emergency, $attachment_url]);
                    $leave_id = $pdo->lastInsertId();

                    logActivity($pdo, 'SUBMIT_LEAVE', "Mengajukan cuti #$leave_id ($leave_type, $total_days hari) untuk user #$target_user_id");
                    $message = __t('presensi.leave.msg_submitted', 'Permohonan cuti berhasil diajukan dan sedang menunggu verifikasi Bagian Tata Usaha.');
                    $message_type = "success";
                }
            }
        }

        // B. Verifikasi / Persetujuan Cuti (Khusus TU & Admin)
        elseif ($action === 'approve_leave' && $is_staff_or_admin) {
            $leave_id = (int)($_POST['leave_id'] ?? 0);
            $stmt_chk = $pdo->prepare("SELECT l.*, u.name, u.phone FROM staff_leaves l JOIN users u ON l.user_id = u.id WHERE l.id = ?");
            $stmt_chk->execute([$leave_id]);
            $lv = $stmt_chk->fetch();

            if ($lv) {
                $stmt_app = $pdo->prepare("UPDATE staff_leaves SET status = 'disetujui', approved_by = ?, approved_at = NOW() WHERE id = ?");
                $stmt_app->execute([$user_id, $leave_id]);

                // Sinkronisasi otomatis ke log teacher_attendance
                $d_start = new DateTime($lv['start_date']);
                $d_end   = new DateTime($lv['end_date']);
                $d_end->modify('+1 day');
                $period  = new DatePeriod($d_start, new DateInterval('P1D'), $d_end);

                $att_status = ($lv['leave_type'] === 'sakit') ? 'sakit' : 'cuti';
                $att_notes  = "Cuti resmi disetujui TU #" . $leave_id . " (" . ucfirst($lv['leave_type']) . ")";

                $stmt_sync_att = $pdo->prepare("
                    INSERT INTO teacher_attendance (teacher_id, date, status, notes)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE status = VALUES(status), notes = VALUES(notes)
                ");

                foreach ($period as $dt) {
                    if ($dt->format('N') != 7) { // Bukan Minggu
                        $stmt_sync_att->execute([$lv['user_id'], $dt->format('Y-m-d'), $att_status, $att_notes]);
                    }
                }

                // Kirim notifikasi WA jika ada no HP
                if (!empty($lv['phone'])) {
                    $wa_text = __tf('presensi.leave.wa_approved', [
                        'name' => $lv['name'],
                        'type' => ucfirst($lv['leave_type']),
                        'start' => date('d/m/Y', strtotime($lv['start_date'])),
                        'end' => date('d/m/Y', strtotime($lv['end_date'])),
                        'days' => $lv['total_days']
                    ], "Halo Bpk/Ibu *:name*,\n\nPermohonan cuti Anda (:type) tanggal *:start* s.d. *:end* (:days hari kerja) telah *DISETUJUI* oleh Tata Usaha.\n\nSurat izin cuti resmi dapat dicetak melalui dashboard kepegawaian.");
                    sendWhatsAppNotification($pdo, $lv['phone'], $lv['name'], $wa_text, 'presensi');
                }

                logActivity($pdo, 'APPROVE_LEAVE', "Menyetujui cuti #$leave_id untuk {$lv['name']}");
                $message = __tf('presensi.leave.msg_approved', ['name' => $lv['name']], 'Permohonan cuti Bpk/Ibu :name berhasil disetujui dan otomatis disinkronkan ke rekap presensi!');
                $message_type = "success";
            }
        }

        // C. Tolak Cuti
        elseif ($action === 'reject_leave' && $is_staff_or_admin) {
            $leave_id = (int)($_POST['leave_id'] ?? 0);
            $rej_notes = trim($_POST['rejection_notes'] ?? __t('presensi.leave.default_rejection_note', 'Tidak memenuhi syarat operasional'));

            $stmt_rej = $pdo->prepare("UPDATE staff_leaves SET status = 'ditolak', approved_by = ?, approved_at = NOW(), rejection_notes = ? WHERE id = ?");
            $stmt_rej->execute([$user_id, $rej_notes, $leave_id]);

            logActivity($pdo, 'REJECT_LEAVE', "Menolak cuti #$leave_id: $rej_notes");
            $message = __t('presensi.leave.msg_rejected', 'Permohonan cuti telah ditolak.');
            $message_type = "success";
        }
    }
}

// Filter Data Cuti
$filter_status = trim($_GET['status'] ?? '');
$filter_year   = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
$filter_user   = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

$where = [];
$params = [];

if (!$is_staff_or_admin) {
    $where[] = "l.user_id = ?";
    $params[] = $user_id;
} else {
    if ($filter_user > 0) {
        $where[] = "l.user_id = ?";
        $params[] = $filter_user;
    }
}

if ($filter_year > 0) {
    $where[] = "YEAR(l.start_date) = ?";
    $params[] = $filter_year;
}

if ($filter_status !== '' && in_array($filter_status, ['menunggu', 'disetujui', 'ditolak'], true)) {
    $where[] = "l.status = ?";
    $params[] = $filter_status;
}

$where_sql = $where ? "WHERE " . implode(" AND ", $where) : "";

$stmt_leaves = $pdo->prepare("
    SELECT l.*, u.name as employee_name, u.role as employee_role, u.phone as employee_phone,
           ap.name as approver_name
    FROM staff_leaves l
    JOIN users u ON l.user_id = u.id
    LEFT JOIN users ap ON l.approved_by = ap.id
    {$where_sql}
    ORDER BY l.id DESC
");
$stmt_leaves->execute($params);
$leaves = $stmt_leaves->fetchAll();

// Hitung Kuota Cuti Tahunan User Saat Ini
$stmt_my_used = $pdo->prepare("
    SELECT COALESCE(SUM(total_days), 0) FROM staff_leaves 
    WHERE user_id = ? AND leave_type = 'tahunan' AND status = 'disetujui' AND YEAR(start_date) = ?
");
$stmt_my_used->execute([$user_id, $filter_year]);
$my_used_days = (int)$stmt_my_used->fetchColumn();
$my_quota_total = 12;
$my_quota_remaining = max(0, $my_quota_total - $my_used_days);

// Dropdown Karyawan untuk TU
$employees_list = [];
if ($is_staff_or_admin) {
    $employees_list = $pdo->query("SELECT id, name, role FROM users WHERE role IN ('guru', 'staf') ORDER BY role DESC, name ASC")->fetchAll();
}

// Statistik Keseluruhan untuk TU
$stat_pending = (int)$pdo->query("SELECT COUNT(*) FROM staff_leaves WHERE status = 'menunggu'")->fetchColumn();
$stat_approved = (int)$pdo->query("SELECT COUNT(*) FROM staff_leaves WHERE status = 'disetujui' AND YEAR(start_date) = YEAR(CURDATE())")->fetchColumn();

require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Flash Messages -->
    <?php if ($message): ?>
        <div class="rounded-2xl border p-4 flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/20 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/20 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-rose-400' ?> text-lg"></i>
                <span class="text-xs sm:text-sm font-semibold"><?= htmlspecialchars($message) ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
    <?php endif; ?>

    <!-- Header Section -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-teal-400 mb-1">
                <span><?= htmlspecialchars(__t('presensi.leave.badge', 'Kepegawaian & Tata Usaha')) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars(__t('presensi.leave.badge_standard', 'Standar BKN & Kemendikbud')) ?></span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-teal-500/20 text-teal-400 border border-teal-500/30">
                    <i class="fa-solid fa-calendar-check text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('presensi.leave.heading', 'Manajemen Cuti & Izin Pegawai')) ?>
            </h1>
            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('presensi.leave.subtitle', 'Pencatatan hak kuota cuti tahunan, pengajuan cuti berjenjang, verifikasi TU, dan penerbitan Surat Izin Cuti Resmi.')) ?>
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <button onclick="document.getElementById('modalSubmitLeave').classList.remove('hidden')" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-teal-500/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('presensi.leave.submit_button', 'Ajukan Cuti Pegawai')) ?>
            </button>
            <a href="teacher_attendance.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
                <i class="fa-solid fa-user-clock text-slate-400"></i> <?= htmlspecialchars(__t('presensi.leave.daily_attendance', 'Presensi Harian')) ?>
            </a>
        </div>
    </div>

    <!-- Info Cards Grid -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- Kartu Kendali Cuti Saya -->
        <div class="rounded-2xl border border-teal-500/30 bg-teal-500/5 p-4 relative overflow-hidden">
            <div class="flex items-center justify-between text-xs text-teal-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__tf('presensi.leave.quota_title', ['year' => $filter_year], 'Kuota Cuti Anda (:year)')) ?></span>
                <i class="fa-solid fa-clock-rotate-left text-teal-400"></i>
            </div>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-black text-white"><?= $my_quota_remaining ?></span>
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__tf('presensi.leave.days_remaining', ['total' => $my_quota_total], 'hari tersisa (dari :total hari)')) ?></span>
            </div>
            <div class="mt-3 w-full bg-slate-800 rounded-full h-1.5 overflow-hidden">
                <div class="bg-teal-500 h-1.5 rounded-full" style="width: <?= min(100, round(($my_used_days / $my_quota_total) * 100)) ?>%"></div>
            </div>
            <div class="mt-1 text-[10px] text-slate-400 text-right"><?= htmlspecialchars(__tf('presensi.leave.days_used', ['used' => $my_used_days], ':used hari telah digunakan')) ?></div>
        </div>

        <!-- Pending Approval TU -->
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-amber-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__t('presensi.leave.pending_title', 'Menunggu Verifikasi TU')) ?></span>
                <i class="fa-solid fa-hourglass-half text-amber-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= $stat_pending ?></div>
            <div class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('presensi.leave.pending_desc', 'Perlu ditindaklanjuti staf kepegawaian')) ?></div>
        </div>

        <!-- Cuti Disetujui Tahun Ini -->
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-emerald-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__tf('presensi.leave.approved_title', ['year' => date('Y')], 'Cuti Disetujui (:year)')) ?></span>
                <i class="fa-solid fa-check-double text-emerald-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= $stat_approved ?></div>
            <div class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('presensi.leave.approved_desc', 'Permohonan terverifikasi resmi')) ?></div>
        </div>

        <!-- Sinkronisasi Presensi -->
        <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-blue-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__t('presensi.leave.integration_title', 'Integrasi Presensi')) ?></span>
                <i class="fa-solid fa-arrows-rotate text-blue-400"></i>
            </div>
            <div class="text-sm font-bold text-white mt-1"><?= htmlspecialchars(__t('presensi.leave.integration_value', 'Sinkron Otomatis')) ?></div>
            <div class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('presensi.leave.integration_desc', 'Cuti disetujui langsung tercatat di BAP presensi')) ?></div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('presensi.leave.filter_status', 'Status Cuti')) ?></label>
                    <select name="status" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-teal-500">
                        <option value=""><?= htmlspecialchars(__t('presensi.leave.all_statuses', 'Semua Status')) ?></option>
                        <option value="menunggu" <?= $filter_status === 'menunggu' ? 'selected' : '' ?>><?= htmlspecialchars(__t('presensi.leave.status_pending', 'Menunggu Verifikasi')) ?></option>
                        <option value="disetujui" <?= $filter_status === 'disetujui' ? 'selected' : '' ?>><?= htmlspecialchars(__t('presensi.leave.status_approved', 'Disetujui Resmi')) ?></option>
                        <option value="ditolak" <?= $filter_status === 'ditolak' ? 'selected' : '' ?>><?= htmlspecialchars(__t('presensi.leave.status_rejected', 'Ditolak')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('presensi.leave.filter_year', 'Tahun Pengajuan')) ?></label>
                    <select name="year" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-teal-500">
                        <?php for ($y = date('Y') - 1; $y <= date('Y') + 1; $y++): ?>
                            <option value="<?= $y ?>" <?= $filter_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                </div>

                <?php if ($is_staff_or_admin): ?>
                    <div>
                        <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('presensi.leave.filter_employee', 'Pegawai GTK')) ?></label>
                        <select name="user_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-teal-500 max-w-[200px]">
                            <option value="0"><?= htmlspecialchars(__t('presensi.leave.all_employees', 'Semua Pegawai')) ?></option>
                            <?php foreach ($employees_list as $emp): ?>
                                <option value="<?= $emp['id'] ?>" <?= $filter_user === (int)$emp['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($emp['name']) ?> (<?= ucfirst($emp['role']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="text-xs text-slate-400 self-end">
                <?= htmlspecialchars(__t('presensi.leave.showing_history', 'Menampilkan')) ?> <strong class="text-white"><?= count($leaves) ?></strong> <?= htmlspecialchars(__t('presensi.leave.showing_history_suffix', 'riwayat cuti')) ?>
            </div>
        </form>
    </div>

    <!-- Table List Cuti -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('presensi.leave.th_employee', 'Pegawai Pemohon')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('presensi.leave.th_type', 'Jenis Cuti')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('presensi.leave.th_date_range', 'Rentang Tanggal')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('presensi.leave.th_duration', 'Durasi')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('presensi.leave.th_reason', 'Alasan & Dokumen')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('presensi.leave.th_status', 'Status')) ?></th>
                        <th class="py-3 px-4 text-right"><?= htmlspecialchars(__t('presensi.leave.th_action', 'Aksi')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($leaves)): ?>
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-calendar-xmark text-3xl mb-2 block"></i>
                                <?= htmlspecialchars(__t('presensi.leave.empty', 'Belum ada riwayat permohonan cuti pada filter terpilih.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($leaves as $lv): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($lv['employee_name']) ?></div>
                                    <div class="text-[11px] text-slate-400 capitalize"><?= htmlspecialchars($lv['employee_role']) ?> <?= !empty($lv['employee_phone']) ? '• ' . htmlspecialchars($lv['employee_phone']) : '' ?></div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-bold uppercase bg-teal-500/10 text-teal-300 border border-teal-500/20">
                                        <?= htmlspecialchars(__t('presensi.leave.prefix', 'Cuti')) ?> <?= ucfirst(str_replace('_', ' ', $lv['leave_type'])) ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-4 font-mono text-[11px]">
                                    <?= date('d/m/Y', strtotime($lv['start_date'])) ?> <?= htmlspecialchars(__t('presensi.leave.until', 's.d.')) ?> <?= date('d/m/Y', strtotime($lv['end_date'])) ?>
                                </td>
                                <td class="py-3.5 px-4 text-center font-bold text-white">
                                    <?= htmlspecialchars(__tf('presensi.leave.days_count', ['count' => $lv['total_days']], ':count Hari')) ?>
                                </td>
                                <td class="py-3.5 px-4 max-w-xs">
                                    <div class="truncate text-slate-300" title="<?= htmlspecialchars($lv['reason']) ?>">
                                        <?= htmlspecialchars($lv['reason']) ?>
                                    </div>
                                    <?php if ($lv['attachment_url']): ?>
                                        <a href="../../<?= htmlspecialchars($lv['attachment_url']) ?>" target="_blank" class="inline-flex items-center gap-1 text-[10px] text-teal-400 hover:underline mt-0.5">
                                            <i class="fa-solid fa-paperclip"></i> <?= htmlspecialchars(__t('presensi.leave.view_attachment', 'Lihat Dokumen Pendukung')) ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    <?php if ($lv['status'] === 'disetujui'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 px-2.5 py-0.5 text-[10px] font-bold text-emerald-300">
                                            <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('presensi.leave.badge_approved', 'Disetujui')) ?>
                                        </span>
                                    <?php elseif ($lv['status'] === 'ditolak'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/15 border border-rose-500/30 px-2.5 py-0.5 text-[10px] font-bold text-rose-300" title="<?= htmlspecialchars($lv['rejection_notes'] ?? '') ?>">
                                            <i class="fa-solid fa-xmark"></i> <?= htmlspecialchars(__t('presensi.leave.badge_rejected', 'Ditolak')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/15 border border-amber-500/30 px-2.5 py-0.5 text-[10px] font-bold text-amber-300 animate-pulse">
                                            <i class="fa-solid fa-hourglass-half"></i> <?= htmlspecialchars(__t('presensi.leave.badge_pending', 'Menunggu TU')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-right space-x-1.5 whitespace-nowrap">
                                    <?php if ($lv['status'] === 'disetujui'): ?>
                                        <a href="staff_leave_print.php?id=<?= $lv['id'] ?>" target="_blank" class="rounded-lg bg-teal-500/10 hover:bg-teal-500/20 border border-teal-500/30 px-2.5 py-1 text-[11px] font-semibold text-teal-300 transition inline-flex items-center gap-1">
                                            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('presensi.leave.print_letter', 'Cetak Surat Izin')) ?>
                                        </a>
                                    <?php endif; ?>

                                    <?php if ($is_staff_or_admin && $lv['status'] === 'menunggu'): ?>
                                        <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('presensi.leave.confirm_approve', 'Setujui permohonan cuti resmi ini? Kehadiran akan otomatis tercatat di rekap presensi.')), ENT_QUOTES, 'UTF-8') ?>);">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="approve_leave">
                                            <input type="hidden" name="leave_id" value="<?= $lv['id'] ?>">
                                            <button type="submit" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-2.5 py-1 text-[11px] font-bold text-white transition cursor-pointer">
                                                <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('presensi.leave.btn_approve', 'Setujui')) ?>
                                            </button>
                                        </form>

                                        <button onclick="openRejectModal(<?= $lv['id'] ?>, '<?= htmlspecialchars(addslashes($lv['employee_name'])) ?>')" class="rounded-lg bg-rose-600/80 hover:bg-rose-500 px-2 py-1 text-[11px] font-bold text-white transition cursor-pointer">
                                            <i class="fa-solid fa-xmark"></i> <?= htmlspecialchars(__t('presensi.leave.btn_reject', 'Tolak')) ?>
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Ajukan Cuti Pegawai -->
<div id="modalSubmitLeave" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm hidden">
    <div class="w-full max-w-lg rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-calendar-plus text-teal-400"></i> <?= htmlspecialchars(__t('presensi.leave.modal_title', 'Formulir Pengajuan Cuti Pegawai')) ?>
            </h3>
            <button onclick="document.getElementById('modalSubmitLeave').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_leave">

            <?php if ($is_staff_or_admin): ?>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_employee', 'Pilih Pegawai Pemohon')) ?></label>
                    <select name="applicant_id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-teal-500">
                        <option value="<?= $user_id ?>"><?= htmlspecialchars(__tf('presensi.leave.form_self', ['name' => $_SESSION['user_name'] ?? __t('presensi.leave.form_self_name', 'Saya')], '-- Diri Sendiri (:name) --')) ?></option>
                        <?php foreach ($employees_list as $emp): ?>
                            <option value="<?= $emp['id'] ?>"><?= htmlspecialchars($emp['name']) ?> (<?= ucfirst($emp['role']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_type', 'Jenis Cuti')) ?></label>
                <select name="leave_type" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-teal-500">
                    <option value="tahunan"><?= htmlspecialchars(__t('presensi.leave.type_annual', 'Cuti Tahunan (Hak 12 Hari Kerja / Tahun)')) ?></option>
                    <option value="sakit"><?= htmlspecialchars(__t('presensi.leave.type_sick', 'Cuti Sakit (Lampirkan Surat Keterangan Dokter)')) ?></option>
                    <option value="melahirkan"><?= htmlspecialchars(__t('presensi.leave.type_maternity', 'Cuti Melahirkan / Persalinan')) ?></option>
                    <option value="alasan_penting"><?= htmlspecialchars(__t('presensi.leave.type_important', 'Cuti Alasan Penting (Keluarga Sakit Keras/Menikah)')) ?></option>
                    <option value="besar"><?= htmlspecialchars(__t('presensi.leave.type_major', 'Cuti Besar / Ibadah Keagamaan (Haji/Umroh)')) ?></option>
                    <option value="studi"><?= htmlspecialchars(__t('presensi.leave.type_study', 'Cuti Studi / Tugas Belajar')) ?></option>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_start', 'Tanggal Mulai Cuti *')) ?></label>
                    <input type="date" name="start_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-teal-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_end', 'Tanggal Selesai Cuti *')) ?></label>
                    <input type="date" name="end_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-teal-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_reason', 'Alasan Pengajuan Cuti *')) ?></label>
                <textarea name="reason" rows="2" required placeholder="<?= htmlspecialchars(__t('presensi.leave.form_reason_placeholder', 'Jelaskan keperluan atau alasan cuti...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-teal-500"></textarea>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_emergency', 'No. Kontak Darurat')) ?></label>
                    <input type="text" name="emergency_contact" placeholder="08xxxxxxxx" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-teal-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.form_attachment', 'Surat Dokter / Dokumen (Opsional)')) ?></label>
                    <input type="file" name="attachment_file" accept=".jpg,.jpeg,.png,.pdf" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-2 file:py-1 file:px-2 file:rounded-lg file:border-0 file:bg-slate-800 file:text-slate-300 file:text-xs">
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalSubmitLeave').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('presensi.leave.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-teal-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-teal-500/20 hover:bg-teal-500 cursor-pointer">
                    <?= htmlspecialchars(__t('presensi.leave.send', 'Kirim Permohonan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Tolak Cuti -->
<div id="modalRejectLeave" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm hidden">
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <h3 class="text-base font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-triangle-exclamation text-rose-400"></i> <?= htmlspecialchars(__t('presensi.leave.reject_title', 'Tolak Permohonan Cuti')) ?>
        </h3>
        <p class="text-xs text-slate-300">
            <?= htmlspecialchars(__t('presensi.leave.reject_for', 'Penolakan cuti untuk:')) ?> <strong id="reject_emp_name" class="text-white"></strong>
        </p>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reject_leave">
            <input type="hidden" name="leave_id" id="reject_leave_id" value="">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('presensi.leave.reject_reason', 'Alasan Penolakan')) ?></label>
                <textarea name="rejection_notes" rows="3" required placeholder="<?= htmlspecialchars(__t('presensi.leave.reject_placeholder', 'Contoh: Jadwal asesmen semester berlangsung / kuota piket tidak mencukupi...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500"></textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalRejectLeave').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('presensi.leave.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-rose-500/20 hover:bg-rose-500 cursor-pointer">
                    <?= htmlspecialchars(__t('presensi.leave.reject_submit', 'Tolak Cuti')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openRejectModal(id, name) {
    document.getElementById('reject_leave_id').value = id;
    document.getElementById('reject_emp_name').innerText = name;
    document.getElementById('modalRejectLeave').classList.remove('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

