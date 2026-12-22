<?php
/**
 * Buku Tamu Kedinasan & Front Office / PTSP
 * Fasilitas Meja Resepsionis & Tata Usaha Sekolah
 * Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator']);

$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';
$school_info = getSchoolSettings($pdo);

// Auto-create tabel school_visitors jika belum ada
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `school_visitors` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `guest_name` VARCHAR(150) NOT NULL,
        `institution` VARCHAR(200) NOT NULL,
        `phone` VARCHAR(30) DEFAULT NULL,
        `email` VARCHAR(100) DEFAULT NULL,
        `purpose` TEXT NOT NULL,
        `meet_with` VARCHAR(150) NOT NULL,
        `guest_type` ENUM('kedinasan', 'orang_tua', 'umum', 'kurir_vendor') NOT NULL DEFAULT 'kedinasan',
        `id_card_number` VARCHAR(50) DEFAULT NULL,
        `vehicle_number` VARCHAR(30) DEFAULT NULL,
        `notes` TEXT DEFAULT NULL,
        `visit_date` DATE NOT NULL,
        `visit_time` TIME NOT NULL,
        `checkout_time` TIME DEFAULT NULL,
        `status` ENUM('aktif', 'selesai') NOT NULL DEFAULT 'aktif',
        `recorded_by` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`visit_date`),
        INDEX (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";
$today = date('Y-m-d');
$now_time = date('H:i:s');

// -------------------------------------------------------------
// 1. TAMBAH CATATAN TAMU BARU (CHECK-IN)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'checkin_guest') {
    if (!validateCsrfToken()) {
        $message = __t('admin.guest.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $guest_name     = trim($_POST['guest_name'] ?? '');
        $institution    = trim($_POST['institution'] ?? '');
        $guest_type     = $_POST['guest_type'] ?? 'kedinasan';
        $phone          = trim($_POST['phone'] ?? '');
        $purpose        = trim($_POST['purpose'] ?? '');
        $meet_with      = trim($_POST['meet_with'] ?? 'Kepala Sekolah');
        $vehicle_number = trim($_POST['vehicle_number'] ?? '');
        $id_card_number = trim($_POST['id_card_number'] ?? '');
        $notes          = trim($_POST['notes'] ?? '');

        if (empty($guest_name) || empty($institution) || empty($purpose)) {
            $message = __t('admin.guest.msg_required', 'Nama tamu, asal instansi, dan tujuan kunjungan wajib diisi.');
            $message_type = "error";
        } else {
            try {
                $stmt_in = $pdo->prepare("
                    INSERT INTO school_visitors 
                    (guest_name, institution, guest_type, phone, purpose, meet_with, vehicle_number, id_card_number, notes, visit_date, visit_time, status, recorded_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'aktif', ?)
                ");
                $stmt_in->execute([
                    $guest_name, $institution, $guest_type, $phone ?: null, $purpose,
                    $meet_with, $vehicle_number ?: null, $id_card_number ?: null, $notes ?: null,
                    $today, $now_time, $user_id
                ]);

                logActivity($pdo, 'CHECKIN_GUEST', "Mencatat kunjungan tamu: $guest_name ($institution)");
                $message = __tf('admin.guest.msg_checked_in', ['name' => htmlspecialchars($guest_name)], "Tamu '" . htmlspecialchars($guest_name) . "' berhasil dicatat dan sedang berada di lingkungan sekolah.");
                $message_type = "success";
            } catch (PDOException $e) {
                $message = __tf('admin.guest.msg_checkin_failed', ['error' => $e->getMessage()], "Gagal mencatat tamu: " . $e->getMessage());
                $message_type = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 2. CHECK-OUT TAMU (SELESAI KUNJUNGAN)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'checkout_guest') {
    if (!validateCsrfToken()) {
        $message = __t('admin.guest.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $guest_id = (int)($_POST['guest_id'] ?? 0);
        try {
            $stmt_out = $pdo->prepare("
                UPDATE school_visitors 
                SET checkout_time = ?, status = 'selesai' 
                WHERE id = ? AND status = 'aktif'
            ");
            $stmt_out->execute([$now_time, $guest_id]);
            logActivity($pdo, 'CHECKOUT_GUEST', "Checkout tamu ID: $guest_id jam $now_time");
            $message = __tf('admin.guest.msg_checked_out', ['time' => $now_time], "Kunjungan tamu telah diselesaikan (Checkout: $now_time). Terima kasih.");
            $message_type = "success";
        } catch (PDOException $e) {
            $message = __tf('admin.guest.msg_checkout_failed', ['error' => $e->getMessage()], "Gagal checkout tamu: " . $e->getMessage());
            $message_type = "error";
        }
    }
}

// -------------------------------------------------------------
// 3. EKSPOR CSV BUKU TAMU
// -------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $export_date = $_GET['date'] ?? $today;
    $stmt_exp = $pdo->prepare("
        SELECT sv.*, u.name as officer_name 
        FROM school_visitors sv
        LEFT JOIN users u ON sv.recorded_by = u.id
        WHERE sv.visit_date = ?
        ORDER BY sv.visit_time ASC
    ");
    $stmt_exp->execute([$export_date]);
    $exp_rows = $stmt_exp->fetchAll();

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Buku_Tamu_Sekolah_' . $export_date . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

    fputcsv($out, [__t('admin.guest.csv_title', 'BUKU TAMU & REKAP KUNJUNGAN KEDINASAN')]);
    fputcsv($out, [__t('admin.guest.csv_school', 'Sekolah'), $school_info['school_name']]);
    fputcsv($out, [__t('admin.guest.csv_visit_date', 'Tanggal Kunjungan'), $export_date]);
    fputcsv($out, []);

    fputcsv($out, [
        __t('admin.guest.csv_no', 'No'), __t('admin.guest.csv_guest_name', 'Nama Tamu'), __t('admin.guest.csv_institution', 'Instansi / Lembaga'), __t('admin.guest.csv_category', 'Kategori'),
        __t('admin.guest.csv_phone', 'No Telepon'), __t('admin.guest.csv_purpose', 'Tujuan Kunjungan'), __t('admin.guest.csv_meet_with', 'Menemui'), __t('admin.guest.csv_vehicle', 'No Kendaraan'),
        __t('admin.guest.csv_time_in', 'Jam Masuk'), __t('admin.guest.csv_time_out', 'Jam Pulang'), __t('admin.guest.csv_status', 'Status'), __t('admin.guest.csv_officer', 'Petugas TU')
    ]);
    $no = 1;
    foreach ($exp_rows as $row) {
        fputcsv($out, [
            $no++,
            sanitizeCsvCell($row['guest_name']),
            sanitizeCsvCell($row['institution']),
            sanitizeCsvCell(ucfirst($row['guest_type'])),
            sanitizeCsvCell($row['phone'] ?: '-'),
            sanitizeCsvCell($row['purpose']),
            sanitizeCsvCell($row['meet_with']),
            sanitizeCsvCell($row['vehicle_number'] ?: '-'),
            sanitizeCsvCell(substr($row['visit_time'], 0, 5) . ' WIB'),
            sanitizeCsvCell($row['checkout_time'] ? substr($row['checkout_time'], 0, 5) . ' WIB' : __t('admin.guest.still_here', 'Masih di Tempat')),
            sanitizeCsvCell(ucfirst($row['status'])),
            sanitizeCsvCell($row['officer_name'] ?: __t('admin.guest.staff_fallback', 'Staf TU'))
        ]);
    }
    fclose($out);
    exit;
}

// -------------------------------------------------------------
// 4. DATA FILTER & STATISTIK
// -------------------------------------------------------------
$filter_date   = trim((string)($_GET['date'] ?? $today));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter_date) || !strtotime($filter_date)) {
    $filter_date = $today;
}
$filter_type   = trim($_GET['type'] ?? '');
$filter_status = trim($_GET['status'] ?? '');
$search_q      = trim($_GET['q'] ?? '');

$sql_where = ["sv.visit_date = ?"];
$params = [$filter_date];

if (!empty($filter_type)) {
    $sql_where[] = "sv.guest_type = ?";
    $params[] = $filter_type;
}
if (!empty($filter_status)) {
    $sql_where[] = "sv.status = ?";
    $params[] = $filter_status;
}
if (!empty($search_q)) {
    $sql_where[] = "(sv.guest_name LIKE ? OR sv.institution LIKE ? OR sv.purpose LIKE ? OR sv.meet_with LIKE ?)";
    $q_like = "%$search_q%";
    $params = array_merge($params, [$q_like, $q_like, $q_like, $q_like]);
}

$where_clause = "WHERE " . implode(" AND ", $sql_where);

$stmt_list = $pdo->prepare("
    SELECT sv.*, u.name as officer_name 
    FROM school_visitors sv
    LEFT JOIN users u ON sv.recorded_by = u.id
    $where_clause
    ORDER BY sv.status ASC, sv.visit_time DESC
");
$stmt_list->execute($params);
$visitors = $stmt_list->fetchAll();

// Hitung Statistik Hari Terpilih (Prepared Statements)
$stmt_stat_total = $pdo->prepare("SELECT COUNT(*) FROM school_visitors WHERE visit_date = ?");
$stmt_stat_total->execute([$filter_date]);
$stat_total_today = (int)$stmt_stat_total->fetchColumn();

$stmt_stat_dinas = $pdo->prepare("SELECT COUNT(*) FROM school_visitors WHERE visit_date = ? AND guest_type = 'kedinasan'");
$stmt_stat_dinas->execute([$filter_date]);
$stat_dinas_today = (int)$stmt_stat_dinas->fetchColumn();

$stmt_stat_ortu = $pdo->prepare("SELECT COUNT(*) FROM school_visitors WHERE visit_date = ? AND guest_type = 'orang_tua'");
$stmt_stat_ortu->execute([$filter_date]);
$stat_ortu_today = (int)$stmt_stat_ortu->fetchColumn();

$stmt_stat_active = $pdo->prepare("SELECT COUNT(*) FROM school_visitors WHERE visit_date = ? AND status = 'aktif'");
$stmt_stat_active->execute([$filter_date]);
$stat_active_today = (int)$stmt_stat_active->fetchColumn();

$page_title = __t('admin.guest.page_title', 'Buku Tamu Kedinasan PTSP');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Header Page -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 bg-slate-900/60 p-6 rounded-3xl border border-white/10 backdrop-blur-xl relative overflow-hidden">
        <div class="absolute -right-10 -bottom-10 w-48 h-48 bg-gradient-to-br from-amber-600/20 to-orange-600/20 rounded-full blur-2xl pointer-events-none"></div>
        <div class="relative z-10">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-amber-500/10 border border-amber-500/20 text-amber-400 text-xs font-semibold uppercase tracking-wider mb-2">
                <i class="fa-solid fa-address-book"></i> <?= htmlspecialchars(__t('admin.guest.badge_ptsp', 'Pelayanan Terpadu Satu Pintu (PTSP)')) ?>
            </div>
            <h1 class="text-2xl sm:text-3xl font-black text-white tracking-tight"><?= htmlspecialchars(__t('admin.guest.title', 'Buku Tamu Kedinasan & Resepsionis')) ?></h1>
            <p class="text-slate-400 text-sm mt-1"><?= htmlspecialchars(__t('admin.guest.subtitle', 'Pencatatan tamu kedinasan pengawas dinas, wali murid, kunjungan umum, dan penertiban tamu sekolah.')) ?></p>
        </div>

        <div class="flex items-center gap-2.5 relative z-10 flex-wrap">
            <button onclick="document.getElementById('modalCheckin').classList.remove('hidden')" 
                    class="rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-amber-500/25 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-user-plus"></i> <?= htmlspecialchars(__t('admin.guest.checkin_button', 'Catat Tamu Masuk')) ?>
            </button>
            <a href="guest_book.php?export=csv&date=<?= urlencode($filter_date) ?>" 
               class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3.5 py-2.5 text-xs font-semibold text-emerald-300 transition flex items-center gap-1.5 shadow-sm">
                <i class="fa-solid fa-file-excel"></i> <?= htmlspecialchars(__t('admin.guest.download_csv', 'Unduh CSV')) ?>
            </a>
            <button onclick="window.print()" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('admin.guest.print_summary', 'Cetak Rekap')) ?>
            </button>
        </div>
    </div>

    <!-- Alert Notifikasi -->
    <?php if (!empty($message)): ?>
        <div class="p-4 rounded-2xl flex items-center gap-3 border <?= $message_type === 'success' ? 'bg-emerald-950/40 border-emerald-500/40 text-emerald-300' : 'bg-rose-950/40 border-rose-500/40 text-rose-300' ?>">
            <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-lg shrink-0"></i>
            <span class="text-sm font-medium"><?= htmlspecialchars($message) ?></span>
        </div>
    <?php endif; ?>

    <!-- KPI Statistik Buku Tamu -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('admin.guest.stat_total', 'Total Tamu Hari Ini')) ?></span>
                <span class="h-8 w-8 rounded-xl bg-blue-500/20 text-blue-400 flex items-center justify-center text-sm"><i class="fa-solid fa-users"></i></span>
            </div>
            <p class="text-2xl font-black text-white mt-2"><?= $stat_total_today ?> <span class="text-xs text-slate-400 font-normal"><?= htmlspecialchars(__t('admin.guest.visits_suffix', 'Kunjungan')) ?></span></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.guest.date_label', 'Tgl')) ?>: <?= date('d M Y', strtotime($filter_date)) ?></p>
        </div>

        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold uppercase tracking-wider text-amber-400"><?= htmlspecialchars(__t('admin.guest.stat_official', 'Tamu Kedinasan / Dinas')) ?></span>
                <span class="h-8 w-8 rounded-xl bg-amber-500/20 text-amber-400 flex items-center justify-center text-sm"><i class="fa-solid fa-building-columns"></i></span>
            </div>
            <p class="text-2xl font-black text-amber-300 mt-2"><?= $stat_dinas_today ?> <span class="text-xs text-slate-400 font-normal"><?= htmlspecialchars(__t('admin.guest.visits_suffix', 'Kunjungan')) ?></span></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.guest.stat_official_hint', 'Pengawas, Instansi, Pemda')) ?></p>
        </div>

        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold uppercase tracking-wider text-purple-400"><?= htmlspecialchars(__t('admin.guest.stat_parents', 'Wali Murid / Ortu')) ?></span>
                <span class="h-8 w-8 rounded-xl bg-purple-500/20 text-purple-400 flex items-center justify-center text-sm"><i class="fa-solid fa-user-group"></i></span>
            </div>
            <p class="text-2xl font-black text-purple-300 mt-2"><?= $stat_ortu_today ?> <span class="text-xs text-slate-400 font-normal"><?= htmlspecialchars(__t('admin.guest.visits_suffix', 'Kunjungan')) ?></span></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.guest.stat_parents_hint', 'Konsultasi / Surat / TU')) ?></p>
        </div>

        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold uppercase tracking-wider text-emerald-400"><?= htmlspecialchars(__t('admin.guest.stat_active', 'Masih di Lingkungan')) ?></span>
                <span class="h-8 w-8 rounded-xl bg-emerald-500/20 text-emerald-400 flex items-center justify-center text-sm"><i class="fa-solid fa-door-open"></i></span>
            </div>
            <p class="text-2xl font-black text-emerald-400 mt-2"><?= $stat_active_today ?> <span class="text-xs text-slate-400 font-normal"><?= htmlspecialchars(__t('admin.guest.stat_active_hint', 'Belum Checkout')) ?></span></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.guest.stat_active_desc', 'Tamu sedang berlangsung')) ?></p>
        </div>
    </div>

    <!-- Filter & Toolbar -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-xl">
        <form method="GET" action="guest_book.php" class="flex flex-wrap items-center gap-3">
            <div>
                <input type="date" name="date" value="<?= htmlspecialchars($filter_date) ?>" onchange="this.form.submit()" 
                       class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
            </div>

            <div class="flex-1 min-w-[180px]">
                <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" 
                       placeholder="<?= htmlspecialchars(__t('admin.guest.search_placeholder', 'Cari nama tamu, instansi, tujuan...'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-amber-500 focus:outline-none">
            </div>

            <div>
                <select name="type" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('admin.guest.filter_all_categories', 'Semua Kategori')) ?></option>
                    <option value="kedinasan" <?= $filter_type === 'kedinasan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.guest.filter_official', 'Kedinasan / Instansi')) ?></option>
                    <option value="orang_tua" <?= $filter_type === 'orang_tua' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.guest.filter_parents', 'Wali Murid')) ?></option>
                    <option value="umum" <?= $filter_type === 'umum' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.guest.filter_general', 'Umum / Tamu Lain')) ?></option>
                    <option value="kurir_vendor" <?= $filter_type === 'kurir_vendor' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.guest.filter_courier', 'Kurir / Rekanan')) ?></option>
                </select>
            </div>

            <div>
                <select name="status" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('admin.guest.filter_all_status', 'Semua Status')) ?></option>
                    <option value="aktif" <?= $filter_status === 'aktif' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.guest.filter_active', 'Masih di Tempat (Aktif)')) ?></option>
                    <option value="selesai" <?= $filter_status === 'selesai' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.guest.filter_done', 'Sudah Pulang (Selesai)')) ?></option>
                </select>
            </div>

            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 border border-white/10 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-filter"></i> <?= htmlspecialchars(__t('admin.guest.filter_button', 'Saring')) ?>
            </button>

            <?php if (!empty($search_q) || !empty($filter_type) || !empty($filter_status) || $filter_date !== $today): ?>
                <a href="guest_book.php" class="rounded-xl border border-rose-500/30 bg-rose-500/10 hover:bg-rose-500/20 px-3 py-2 text-xs font-semibold text-rose-300 transition">
                    <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.guest.today', 'Hari Ini')) ?>
                </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Tabel Daftar Tamu -->
    <div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-xl backdrop-blur">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs text-slate-300">
                <thead class="border-b border-white/10 bg-white/5 text-[10px] uppercase font-bold tracking-wider text-slate-400">
                    <tr>
                        <th class="px-6 py-4"><?= htmlspecialchars(__t('admin.guest.col_no', 'No')) ?></th>
                        <th class="px-6 py-4"><?= htmlspecialchars(__t('admin.guest.col_guest', 'Nama Tamu & Instansi')) ?></th>
                        <th class="px-4 py-4"><?= htmlspecialchars(__t('admin.guest.col_category', 'Kategori')) ?></th>
                        <th class="px-4 py-4"><?= htmlspecialchars(__t('admin.guest.col_purpose', 'Tujuan / Menemui')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('admin.guest.col_time_in', 'Waktu Masuk')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('admin.guest.col_checkout', 'Waktu Checkout')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('admin.guest.col_status', 'Status')) ?></th>
                        <th class="px-6 py-4 text-right"><?= htmlspecialchars(__t('admin.guest.col_actions', 'Aksi')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($visitors)): ?>
                        <tr>
                            <td colspan="8" class="px-6 py-12 text-center text-slate-400">
                                <i class="fa-solid fa-address-book text-3xl mb-2 text-slate-600 block"></i>
                                <?= htmlspecialchars(__tf('admin.guest.empty', ['date' => date('d M Y', strtotime($filter_date))], 'Belum ada catatan kunjungan tamu pada tanggal ' . date('d M Y', strtotime($filter_date)) . '.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($visitors as $idx => $v): ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="px-6 py-4 font-mono text-slate-500"><?= $idx + 1 ?></td>
                                <td class="px-6 py-4">
                                    <div class="font-bold text-white text-sm"><?= htmlspecialchars($v['guest_name']) ?></div>
                                    <div class="text-[11px] text-amber-400 flex items-center gap-1.5 mt-0.5">
                                        <i class="fa-solid fa-building text-[10px]"></i>
                                        <span><?= htmlspecialchars($v['institution']) ?></span>
                                    </div>
                                    <?php if (!empty($v['phone'])): ?>
                                        <div class="text-[10px] text-slate-500 font-mono mt-0.5">
                                            <i class="fa-solid fa-phone text-[9px]"></i> <?= htmlspecialchars($v['phone']) ?>
                                            <?php if (!empty($v['vehicle_number'])): ?>
                                                • <?= htmlspecialchars(__t('admin.guest.plate', 'Plat')) ?>: <?= htmlspecialchars($v['vehicle_number']) ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-4">
                                    <?php
                                    $type_badges = [
                                        'kedinasan'    => 'bg-amber-500/20 text-amber-300 border-amber-500/30',
                                        'orang_tua'    => 'bg-purple-500/20 text-purple-300 border-purple-500/30',
                                        'umum'         => 'bg-blue-500/20 text-blue-300 border-blue-500/30',
                                        'kurir_vendor' => 'bg-teal-500/20 text-teal-300 border-teal-500/30'
                                    ];
                                    $type_labels = [
                                        'kedinasan'    => __t('admin.guest.type_official', 'Kedinasan'),
                                        'orang_tua'    => __t('admin.guest.type_parent', 'Wali Murid'),
                                        'umum'         => __t('admin.guest.type_general', 'Tamu Umum'),
                                        'kurir_vendor' => __t('admin.guest.type_courier', 'Kurir / Vendor')
                                    ];
                                    ?>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold border <?= $type_badges[$v['guest_type']] ?? 'bg-slate-800 text-slate-300' ?>">
                                        <?= $type_labels[$v['guest_type']] ?? ucfirst($v['guest_type']) ?>
                                    </span>
                                </td>
                                <td class="px-4 py-4">
                                    <div class="font-semibold text-slate-200"><?= htmlspecialchars($v['purpose']) ?></div>
                                    <div class="text-[11px] text-slate-400 mt-0.5">
                                        <?= htmlspecialchars(__t('admin.guest.meet_with', 'Menemui')) ?>: <strong class="text-slate-300"><?= htmlspecialchars($v['meet_with']) ?></strong>
                                    </div>
                                    <?php if (!empty($v['notes'])): ?>
                                        <p class="text-[10px] text-slate-500 italic mt-0.5">"<?= htmlspecialchars($v['notes']) ?>"</p>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-4 text-center font-mono font-semibold text-white">
                                    <?= substr($v['visit_time'], 0, 5) ?> <span class="text-[9px] text-slate-500">WIB</span>
                                </td>
                                <td class="px-4 py-4 text-center font-mono">
                                    <?php if ($v['checkout_time']): ?>
                                        <span class="text-slate-300 font-semibold"><?= substr($v['checkout_time'], 0, 5) ?></span>
                                        <span class="text-[9px] text-slate-500">WIB</span>
                                    <?php else: ?>
                                        <span class="text-amber-400 text-[11px] italic font-sans flex items-center justify-center gap-1">
                                            <span class="h-1.5 w-1.5 rounded-full bg-amber-400 animate-pulse"></span> <?= htmlspecialchars(__t('admin.guest.in_school', 'Di Sekolah')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <?php if ($v['status'] === 'aktif'): ?>
                                        <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                                            <?= htmlspecialchars(__t('admin.guest.status_active', 'Aktif Kunjungan')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-slate-800 text-slate-400 border border-white/10">
                                            <?= htmlspecialchars(__t('admin.guest.status_done', 'Selesai')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-6 py-4 text-right">
                                    <?php if ($v['status'] === 'aktif'): ?>
                                        <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('admin.guest.confirm_checkout', ['name' => $v['guest_name']], 'Selesaikan kunjungan untuk ' . $v['guest_name'] . ' (Check-out)?')), ENT_QUOTES, 'UTF-8') ?>);">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="checkout_guest">
                                            <input type="hidden" name="guest_id" value="<?= $v['id'] ?>">
                                            <button type="submit" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-xs font-bold text-white transition shadow-sm cursor-pointer inline-flex items-center gap-1">
                                                <i class="fa-solid fa-right-from-bracket"></i> <?= htmlspecialchars(__t('admin.guest.checkout', 'Checkout')) ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-[11px] text-slate-500 italic"><?= htmlspecialchars(__t('admin.guest.recorded_by', 'Dicatat')) ?>: <?= htmlspecialchars($v['officer_name'] ?: 'TU') ?></span>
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

<!-- Modal Input Tamu Masuk (Check-in) -->
<div id="modalCheckin" class="hidden fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl relative">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-5">
            <div>
                <h3 class="text-base font-bold text-white flex items-center gap-2">
                    <i class="fa-solid fa-address-book text-amber-400"></i> <?= htmlspecialchars(__t('admin.guest.modal_title', 'Catat Kunjungan Tamu Baru')) ?>
                </h3>
                <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('admin.guest.modal_subtitle', 'Registrasi meja resepsionis / Front Desk PTSP sekolah')) ?></p>
            </div>
            <button onclick="document.getElementById('modalCheckin').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <form method="POST" action="guest_book.php" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="checkin_guest">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_name', 'Nama Lengkap Tamu')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="guest_name" required placeholder="<?= htmlspecialchars(__t('admin.guest.form_name_placeholder', 'Contoh: Drs. Suwardi, M.Pd'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_institution', 'Instansi / Asal')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="institution" required placeholder="<?= htmlspecialchars(__t('admin.guest.form_institution_placeholder', 'Dinas Pendidikan / Puskesmas'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_category', 'Kategori Tamu')) ?></label>
                    <select name="guest_type" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                        <option value="kedinasan"><?= htmlspecialchars(__t('admin.guest.form_type_official', 'Tamu Kedinasan / Pengawas')) ?></option>
                        <option value="orang_tua"><?= htmlspecialchars(__t('admin.guest.form_type_parent', 'Wali Murid / Orang Tua')) ?></option>
                        <option value="umum"><?= htmlspecialchars(__t('admin.guest.form_type_general', 'Umum / Komite / Yayasan')) ?></option>
                        <option value="kurir_vendor"><?= htmlspecialchars(__t('admin.guest.form_type_courier', 'Kurir / Rekanan / Vendor')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_phone', 'No. WhatsApp / HP')) ?></label>
                    <input type="text" name="phone" placeholder="081234567890" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_meet_with', 'Menemui Siapa?')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="meet_with" required placeholder="<?= htmlspecialchars(__t('admin.guest.form_meet_with_placeholder', 'Kepala Sekolah / Wakasek / Staf TU'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_vehicle', 'No. Polisi Kendaraan')) ?></label>
                    <input type="text" name="vehicle_number" placeholder="B 1234 ABC" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_purpose', 'Tujuan Kunjungan')) ?> <span class="text-rose-400">*</span></label>
                <textarea name="purpose" rows="2" required placeholder="<?= htmlspecialchars(__t('admin.guest.form_purpose_placeholder', 'Jelaskan maksud dan keperluan kedatangan secara ringkas...'), ENT_QUOTES, 'UTF-8') ?>" 
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none"></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.guest.form_notes', 'Catatan Tambahan / No. Identitas KTP')) ?></label>
                <input type="text" name="notes" placeholder="<?= htmlspecialchars(__t('admin.guest.form_notes_placeholder', 'Nomor KTP / catatan barang bawaan (opsional)'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalCheckin').classList.add('hidden')" 
                        class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-400 hover:text-white transition">
                    <?= htmlspecialchars(__t('admin.guest.cancel', 'Batal')) ?>
                </button>
                <button type="submit" 
                        class="px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-xs font-bold text-white shadow-lg shadow-amber-500/25 transition flex items-center gap-2 cursor-pointer">
                    <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('admin.guest.save_checkin', 'Simpan & Check-in Tamu')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

