<?php
/**
 * Helpdesk & Tiket Pelaporan Kerusakan Sarpras Sekolah
 * Standar Tata Usaha & Urusan Sarana Prasarana - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';

$is_staff = in_array($user_role, ['administrator', 'staf'], true);
$school_info = getSchoolSettings($pdo);
$page_title  = __t('sarpras.maintenance_tickets.title', 'Tiket & Pelaporan Kerusakan Fasilitas');

// 1. Auto-create tabel facility_maintenance_tickets
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `facility_maintenance_tickets` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ticket_code` VARCHAR(50) NOT NULL UNIQUE,
        `reporter_id` INT NOT NULL,
        `location` VARCHAR(150) NOT NULL,
        `facility_name` VARCHAR(150) NOT NULL,
        `urgency` ENUM('rendah', 'sedang', 'tinggi', 'darurat') NOT NULL DEFAULT 'sedang',
        `damage_description` TEXT NOT NULL,
        `photo_url` VARCHAR(255) DEFAULT NULL,
        `status` ENUM('menunggu', 'diverifikasi', 'dalam_pengerjaan', 'selesai', 'ditolak') NOT NULL DEFAULT 'menunggu',
        `technician_name` VARCHAR(100) DEFAULT NULL,
        `action_taken` TEXT DEFAULT NULL,
        `repair_cost` DECIMAL(12,2) NOT NULL DEFAULT 0,
        `completed_at` DATETIME DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`status`),
        INDEX (`urgency`),
        INDEX (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";

// 2. POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('sarpras.maintenance_tickets.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // A. Laporkan Kerusakan Baru
        if ($action === 'submit_ticket') {
            $location    = trim($_POST['location'] ?? '');
            $facility    = trim($_POST['facility_name'] ?? '');
            $urgency     = $_POST['urgency'] ?? 'sedang';
            $description = trim($_POST['damage_description'] ?? '');

            if (empty($location) || empty($facility) || empty($description)) {
                $message = __t('sarpras.maintenance_tickets.err_required', 'Lokasi, nama fasilitas, dan rincian kerusakan wajib diisi.');
                $message_type = "error";
            } else {
                // Upload Foto Kerusakan jika ada
                $photo_url = null;
                if (isset($_FILES['photo_file']) && $_FILES['photo_file']['error'] === UPLOAD_ERR_OK) {
                    $up = saveSecureUpload($_FILES['photo_file'], 'maintenance', ['jpg', 'jpeg', 'png'], [], 3145728, 'tck_' . time());
                    if ($up['success']) $photo_url = $up['path'];
                }

                $ticket_code = "TCK-" . date('Ymd') . "-" . rand(100, 999);

                $stmt_ins = $pdo->prepare("
                    INSERT INTO facility_maintenance_tickets 
                    (ticket_code, reporter_id, location, facility_name, urgency, damage_description, photo_url, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'menunggu')
                ");
                $stmt_ins->execute([$ticket_code, $user_id, $location, $facility, $urgency, $description, $photo_url]);

                logActivity($pdo, 'CREATE_MAINTENANCE_TICKET', "Membuat tiket kerusakan $ticket_code di $location");
                $message = __tf('sarpras.maintenance_tickets.msg_submitted', ['code' => $ticket_code], 'Laporan kerusakan berhasil dikirim dengan kode #:code dan akan segera ditindaklanjuti tim Sarpras TU!');
                $message_type = "success";
            }
        }

        // B. Tindak Lanjut / Update Status Tiket (Khusus Staf & Admin)
        elseif ($action === 'update_ticket' && $is_staff) {
            $ticket_id   = (int)($_POST['ticket_id'] ?? 0);
            $new_status  = $_POST['status'] ?? 'dalam_pengerjaan';
            $technician  = trim($_POST['technician_name'] ?? '');
            $action_desc = trim($_POST['action_taken'] ?? '');
            $cost        = (float)($_POST['repair_cost'] ?? 0);
            $record_bku  = isset($_POST['record_to_bku']) && $_POST['record_to_bku'] === '1';

            $completed_at = ($new_status === 'selesai') ? date('Y-m-d H:i:s') : null;

            $stmt_up = $pdo->prepare("
                UPDATE facility_maintenance_tickets 
                SET status = ?, technician_name = ?, action_taken = ?, repair_cost = ?, completed_at = COALESCE(?, completed_at)
                WHERE id = ?
            ");
            $stmt_up->execute([$new_status, $technician, $action_desc, $cost, $completed_at, $ticket_id]);

            // Catat otomatis ke BKU jika ada biaya dan dicentang
            if ($record_bku && $cost > 0) {
                $chk_tck = $pdo->prepare("SELECT ticket_code, facility_name FROM facility_maintenance_tickets WHERE id = ?");
                $chk_tck->execute([$ticket_id]);
                $t_data = $chk_tck->fetch();

                $bku_code = "BKU-SAR-" . date('Ymd') . "-" . rand(10, 99);
                $bku_desc = __t('sarpras.maintenance_tickets.bku_desc_prefix', 'Biaya Servis / Pemeliharaan ') . ($t_data['facility_name'] ?? __t('sarpras.maintenance_tickets.facility_default', 'Sarana')) . " (" . ($t_data['ticket_code'] ?? '') . ")";
                
                $pdo->prepare("
                    INSERT INTO financial_expenses (expense_no, category, title, expense_date, amount, recipient, notes, recorded_by)
                    VALUES (?, 'Pemeliharaan Gedung & Sarpras', ?, CURDATE(), ?, ?, ?, ?)
                ")->execute([$bku_code, $bku_desc, $cost, $technician ?: __t('sarpras.maintenance_tickets.technician_default', 'Teknisi'), __t('sarpras.maintenance_tickets.bku_note', 'Otomatis dari tiket sarpras'), $user_id]);
            }

            logActivity($pdo, 'UPDATE_TICKET_STATUS', "Memperbarui tiket #$ticket_id menjadi $new_status");
            $message = __t('sarpras.maintenance_tickets.msg_updated', 'Status tiket penanganan fasilitas berhasil diperbarui!');
            $message_type = "success";
        }
    }
}

// Filter Data
$filter_status  = $_GET['status'] ?? '';
$filter_urgency = $_GET['urgency'] ?? '';
$search         = trim($_GET['search'] ?? '');

$where = [];
$params = [];

if (!$is_staff) {
    $where[] = "t.reporter_id = ?";
    $params[] = $user_id;
}

if ($filter_status !== '') {
    $where[] = "t.status = ?";
    $params[] = $filter_status;
}

if ($filter_urgency !== '') {
    $where[] = "t.urgency = ?";
    $params[] = $filter_urgency;
}

if ($search !== '') {
    $where[] = "(t.ticket_code LIKE ? OR t.facility_name LIKE ? OR t.location LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$where_sql = $where ? "WHERE " . implode(" AND ", $where) : "";

$stmt_tickets = $pdo->prepare("
    SELECT t.*, u.name as reporter_name, u.role as reporter_role, u.phone as reporter_phone
    FROM facility_maintenance_tickets t
    JOIN users u ON t.reporter_id = u.id
    {$where_sql}
    ORDER BY (t.status = 'menunggu') DESC, (t.urgency = 'darurat') DESC, t.id DESC
");
$stmt_tickets->execute($params);
$tickets = $stmt_tickets->fetchAll();

// KPI Stats
$stat_open_cnt     = (int)$pdo->query("SELECT COUNT(*) FROM facility_maintenance_tickets WHERE status = 'menunggu'")->fetchColumn();
$stat_progress_cnt = (int)$pdo->query("SELECT COUNT(*) FROM facility_maintenance_tickets WHERE status IN ('diverifikasi', 'dalam_pengerjaan')")->fetchColumn();
$stat_done_cnt     = (int)$pdo->query("SELECT COUNT(*) FROM facility_maintenance_tickets WHERE status = 'selesai'")->fetchColumn();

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
            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-rose-400 mb-1">
                <span><?= htmlspecialchars(__t('sarpras.maintenance_tickets.breadcrumb_unit', 'Sarana Prasarana & Tata Usaha')) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars(__t('sarpras.maintenance_tickets.breadcrumb_helpdesk', 'Helpdesk Pemeliharaan Fasilitas')) ?></span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-400 border border-rose-500/30">
                    <i class="fa-solid fa-screwdriver-wrench text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('sarpras.maintenance_tickets.heading', 'Tiket Kerusakan Fasilitas Sekolah')) ?>
            </h1>
            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('sarpras.maintenance_tickets.subtitle', 'Laporan kerusakan sarana (AC, proyektor, kelistrikan, sanitasi), penugasan teknisi, estimasi biaya, dan riwayat perbaikan.')) ?>
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <button onclick="document.getElementById('modalSubmitTicket').classList.remove('hidden')" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-rose-500/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-bullhorn"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.report', 'Laporkan Kerusakan')) ?>
            </button>
            <a href="inventory.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
                <i class="fa-solid fa-boxes-stacked text-amber-400"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.inventory', 'Inventaris Sarpras')) ?>
            </a>
        </div>
    </div>

    <!-- KPI Summary Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-amber-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__t('sarpras.maintenance_tickets.kpi_new', 'Laporan Baru (Menunggu)')) ?></span>
                <i class="fa-solid fa-hourglass-half text-amber-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= $stat_open_cnt ?> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.unit_tickets', 'Tiket')) ?></div>
            <div class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.kpi_new_hint', 'Perlu dicek oleh tim sarpras')) ?></div>
        </div>

        <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-blue-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__t('sarpras.maintenance_tickets.kpi_progress', 'Sedang Dikerjakan')) ?></span>
                <i class="fa-solid fa-screwdriver-wrench text-blue-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= $stat_progress_cnt ?> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.unit_facilities', 'Fasilitas')) ?></div>
            <div class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.kpi_progress_hint', 'Dalam proses perbaikan teknisi')) ?></div>
        </div>

        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-emerald-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__t('sarpras.maintenance_tickets.kpi_done', 'Fasilitas Selesai Diperbaiki')) ?></span>
                <i class="fa-solid fa-check-double text-emerald-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= $stat_done_cnt ?> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.unit_done', 'Selesai')) ?></div>
            <div class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.kpi_done_hint', 'Kondisi kembali normal')) ?></div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.filter_status', 'Status Tiket')) ?></label>
                    <select name="status" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-rose-500">
                        <option value=""><?= htmlspecialchars(__t('sarpras.maintenance_tickets.filter_status_all', 'Semua Status')) ?></option>
                        <option value="menunggu" <?= $filter_status === 'menunggu' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_waiting_verify', 'Menunggu Verifikasi')) ?></option>
                        <option value="dalam_pengerjaan" <?= $filter_status === 'dalam_pengerjaan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_in_progress', 'Dalam Pengerjaan')) ?></option>
                        <option value="selesai" <?= $filter_status === 'selesai' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_done', 'Selesai Diperbaiki')) ?></option>
                        <option value="ditolak" <?= $filter_status === 'ditolak' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_rejected', 'Ditolak')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_label', 'Tingkat Urgensi')) ?></label>
                    <select name="urgency" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-rose-500">
                        <option value=""><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_all', 'Semua Urgensi')) ?></option>
                        <option value="darurat" <?= $filter_urgency === 'darurat' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_emergency_filter', 'Darurat (Segera)')) ?></option>
                        <option value="tinggi" <?= $filter_urgency === 'tinggi' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_high', 'Tinggi')) ?></option>
                        <option value="sedang" <?= $filter_urgency === 'sedang' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_medium', 'Sedang')) ?></option>
                        <option value="rendah" <?= $filter_urgency === 'rendah' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_low', 'Rendah')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.search_label', 'Cari Kode / Lokasi')) ?></label>
                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('sarpras.maintenance_tickets.search_placeholder', 'Kode atau nama ruang...'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-rose-500 w-52">
                </div>

                <div class="self-end">
                    <?php if ($filter_status !== '' || $filter_urgency !== '' || $search !== ''): ?>
                        <a href="maintenance_tickets.php" class="rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs text-slate-400 hover:text-white"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.reset', 'Reset')) ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-xs text-slate-400 self-end">
                <?= htmlspecialchars(__t('sarpras.maintenance_tickets.showing', 'Menampilkan')) ?> <strong class="text-white"><?= count($tickets) ?></strong> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.ticket_records', 'tiket laporan')) ?>
            </div>
        </form>
    </div>

    <!-- Table Tiket Kerusakan -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_code_date', 'Kode & Tanggal')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_facility', 'Fasilitas & Lokasi')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_reporter', 'Pelapor')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_urgency', 'Urgensi')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_damage', 'Rincian Kerusakan')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_status', 'Status')) ?></th>
                        <?php if ($is_staff): ?><th class="py-3 px-4 text-right"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.th_action', 'Tindak Lanjut TU')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($tickets)): ?>
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-clipboard-check text-3xl mb-2 block"></i>
                                <?= htmlspecialchars(__t('sarpras.maintenance_tickets.empty', 'Tidak ada tiket laporan kerusakan yang aktif.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tickets as $t): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3.5 px-4 font-mono">
                                    <div class="font-bold text-white"><?= htmlspecialchars($t['ticket_code']) ?></div>
                                    <div class="text-[10px] text-slate-400"><?= date('d/m/Y H:i', strtotime($t['created_at'])) ?></div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($t['facility_name']) ?></div>
                                    <div class="text-[11px] text-slate-400 flex items-center gap-1 mt-0.5">
                                        <i class="fa-solid fa-location-dot text-rose-400 text-[10px]"></i>
                                        <?= htmlspecialchars($t['location']) ?>
                                    </div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="font-semibold text-slate-200"><?= htmlspecialchars($t['reporter_name']) ?></div>
                                    <div class="text-[10px] text-slate-400 capitalize"><?= htmlspecialchars($t['reporter_role']) ?></div>
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    <?php if ($t['urgency'] === 'darurat'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/20 text-rose-300 border border-rose-500/30 px-2 py-0.5 text-[10px] font-bold animate-pulse">
                                            <i class="fa-solid fa-fire text-[9px]"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.badge_emergency', 'Darurat')) ?>
                                        </span>
                                    <?php elseif ($t['urgency'] === 'tinggi'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 px-2 py-0.5 text-[10px] font-bold">
                                            <?= htmlspecialchars(__t('sarpras.maintenance_tickets.badge_high', 'Tinggi')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-slate-800 text-slate-400 px-2 py-0.5 text-[10px] font-medium">
                                            <?= ucfirst($t['urgency']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 max-w-xs">
                                    <div class="truncate text-slate-300" title="<?= htmlspecialchars($t['damage_description']) ?>">
                                        <?= htmlspecialchars($t['damage_description']) ?>
                                    </div>
                                    <?php if ($t['photo_url']): ?>
                                        <a href="../../<?= htmlspecialchars($t['photo_url']) ?>" target="_blank" class="inline-flex items-center gap-1 text-[10px] text-rose-400 hover:underline mt-0.5">
                                            <i class="fa-solid fa-image"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.photo_evidence', 'Foto Bukti')) ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($t['technician_name']): ?>
                                        <div class="text-[10px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.technician', 'Teknisi')) ?>: <strong class="text-slate-300"><?= htmlspecialchars($t['technician_name']) ?></strong></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    <?php if ($t['status'] === 'selesai'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 px-2.5 py-0.5 text-[10px] font-bold text-emerald-300">
                                            <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.badge_done', 'Selesai')) ?>
                                        </span>
                                    <?php elseif ($t['status'] === 'dalam_pengerjaan'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-blue-500/15 border border-blue-500/30 px-2.5 py-0.5 text-[10px] font-bold text-blue-300">
                                            <i class="fa-solid fa-wrench"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.badge_working', 'Dikerjakan')) ?>
                                        </span>
                                    <?php elseif ($t['status'] === 'ditolak'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/15 border border-rose-500/30 px-2.5 py-0.5 text-[10px] font-bold text-rose-300">
                                            <?= htmlspecialchars(__t('sarpras.maintenance_tickets.badge_rejected', 'Ditolak')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/15 border border-amber-500/30 px-2.5 py-0.5 text-[10px] font-bold text-amber-300 animate-pulse">
                                            <i class="fa-solid fa-hourglass"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.badge_waiting', 'Menunggu')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($is_staff): ?>
                                    <td class="py-3.5 px-4 text-right">
                                        <button onclick='openActionModal(<?= htmlspecialchars(json_encode($t), ENT_QUOTES, "UTF-8") ?>)' class="rounded-lg bg-rose-500/10 hover:bg-rose-500/20 border border-rose-500/30 px-2.5 py-1 text-[11px] font-bold text-rose-300 transition cursor-pointer">
                                            <i class="fa-solid fa-sliders"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.follow_up', 'Tindak Lanjut')) ?>
                                        </button>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Laporkan Kerusakan -->
<div id="modalSubmitTicket" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-white/10">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-bullhorn text-rose-400"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.modal_report_title', 'Formulir Pelaporan Kerusakan Fasilitas')) ?>
            </h3>
            <button onclick="document.getElementById('modalSubmitTicket').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_ticket">

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_location', 'Lokasi Ruangan / Fasilitas *')) ?></label>
                    <input type="text" name="location" required placeholder="<?= htmlspecialchars(__t('sarpras.maintenance_tickets.ph_location', 'Contoh: Lab Komputer 1 / Ruang 10'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_facility', 'Nama Fasilitas / Alat *')) ?></label>
                    <input type="text" name="facility_name" required placeholder="<?= htmlspecialchars(__t('sarpras.maintenance_tickets.ph_facility', 'Contoh: AC Split 2 PK / Lampu Ruang'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_label', 'Tingkat Urgensi')) ?></label>
                    <select name="urgency" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                        <option value="sedang"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_medium_option', 'Sedang (Kendala wajar)')) ?></option>
                        <option value="rendah"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_low_option', 'Rendah (Dapat ditunda)')) ?></option>
                        <option value="tinggi"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_high_option', 'Tinggi (Mengganggu KBM)')) ?></option>
                        <option value="darurat"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.urgency_emergency_option', 'Darurat (Konsleting / Kebocoran Air)')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_photo', 'Foto Bukti Kerusakan (Opsional)')) ?></label>
                    <input type="file" name="photo_file" accept=".jpg,.jpeg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-2 file:py-0.5 file:px-2 file:rounded file:border-0 file:bg-slate-800 file:text-xs">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_description', 'Rincian Gejala Kerusakan *')) ?></label>
                <textarea name="damage_description" rows="3" required placeholder="<?= htmlspecialchars(__t('sarpras.maintenance_tickets.ph_description', 'Jelaskan kondisi kerusakan secara detail...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500"></textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalSubmitTicket').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.maintenance_tickets.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-rose-500/20 hover:bg-rose-500 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.maintenance_tickets.submit_report', 'Kirim Laporan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Tindak Lanjut TU -->
<div id="modalActionTicket" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <h3 class="text-base font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-sliders text-rose-400"></i> <?= htmlspecialchars(__t('sarpras.maintenance_tickets.modal_action_title', 'Tindak Lanjut Pemeliharaan Sarana')) ?>
        </h3>
        <p class="text-xs text-slate-300">
            <?= htmlspecialchars(__t('sarpras.maintenance_tickets.ticket_label', 'Tiket')) ?>: <strong id="act_ticket_code" class="text-white"></strong> • <span id="act_facility"></span>
        </p>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_ticket">
            <input type="hidden" name="ticket_id" id="act_ticket_id">

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_status', 'Status Penanganan')) ?></label>
                    <select name="status" id="act_status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                        <option value="menunggu"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_waiting', 'Menunggu')) ?></option>
                        <option value="diverifikasi"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_verified', 'Diverifikasi Tim Sarpras')) ?></option>
                        <option value="dalam_pengerjaan"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_working', 'Dalam Pengerjaan / Servis')) ?></option>
                        <option value="selesai"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_done', 'Selesai Diperbaiki')) ?></option>
                        <option value="ditolak"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.status_rejected', 'Ditolak')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_technician', 'Nama Teknisi / Vendor')) ?></label>
                    <input type="text" name="technician_name" id="act_technician" placeholder="<?= htmlspecialchars(__t('sarpras.maintenance_tickets.ph_technician', 'Nama teknisi / staf'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_action_taken', 'Tindakan Perbaikan yang Dilakukan')) ?></label>
                <textarea name="action_taken" id="act_action_taken" rows="2" placeholder="<?= htmlspecialchars(__t('sarpras.maintenance_tickets.ph_action_taken', 'Contoh: Penggantian kapasitor fan AC dan penambahan freon R32...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500"></textarea>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_cost', 'Biaya Perbaikan (Rp)')) ?></label>
                    <input type="number" name="repair_cost" id="act_cost" value="0" step="5000" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500 font-mono">
                </div>
                <div class="flex items-center pt-5">
                    <label class="flex items-center gap-2 cursor-pointer text-xs text-slate-300">
                        <input type="checkbox" name="record_to_bku" value="1" class="rounded border-white/10 bg-slate-950 text-rose-600 focus:ring-0">
                        <span><?= htmlspecialchars(__t('sarpras.maintenance_tickets.form_record_bku', 'Catat Otomatis ke Kas Umum (BKU)')) ?></span>
                    </label>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalActionTicket').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.maintenance_tickets.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-rose-500/20 hover:bg-rose-500 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.maintenance_tickets.save_changes', 'Simpan Perubahan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openActionModal(data) {
    document.getElementById('act_ticket_id').value = data.id;
    document.getElementById('act_ticket_code').innerText = data.ticket_code;
    document.getElementById('act_facility').innerText = data.facility_name + ' (' + data.location + ')';
    document.getElementById('act_status').value = data.status;
    document.getElementById('act_technician').value = data.technician_name || '';
    document.getElementById('act_action_taken').value = data.action_taken || '';
    document.getElementById('act_cost').value = data.repair_cost || 0;

    document.getElementById('modalActionTicket').classList.remove('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

