<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['staf', 'administrator', 'guru']);
requireStaffCapability('letters');

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';
$school_settings = getSchoolSettings($pdo);

// Auto-create tabel official_travel_orders jika belum ada
$pdo->exec("
    CREATE TABLE IF NOT EXISTS official_travel_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sppd_number VARCHAR(100) NOT NULL UNIQUE,
        st_number VARCHAR(100) NULL,
        employee_id INT NOT NULL,
        assigned_by_name VARCHAR(150) NULL,
        assigned_by_nip VARCHAR(50) NULL,
        purpose TEXT NOT NULL,
        transport_type VARCHAR(100) DEFAULT 'Kendaraan Umum / Dinas',
        origin VARCHAR(100) DEFAULT 'Sekolah',
        destination VARCHAR(255) NOT NULL,
        departure_date DATE NOT NULL,
        return_date DATE NOT NULL,
        duration_days INT DEFAULT 1,
        budget_source VARCHAR(150) DEFAULT 'BOS Reguler',
        daily_allowance DECIMAL(12,2) DEFAULT 0.00,
        transport_cost DECIMAL(12,2) DEFAULT 0.00,
        lodging_cost DECIMAL(12,2) DEFAULT 0.00,
        other_cost DECIMAL(12,2) DEFAULT 0.00,
        total_cost DECIMAL(12,2) DEFAULT 0.00,
        notes TEXT NULL,
        status ENUM('draft', 'disetujui', 'selesai', 'dibatalkan') DEFAULT 'disetujui',
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_emp (employee_id),
        INDEX idx_dates (departure_date, return_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

$message = "";
$message_type = "";

// -------------------------------------------------------------
// ACTION: TAMBAH SPPD
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_sppd') {
    if (!validateCsrfToken()) {
        $message = __t('surat.sppd.msg.invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } elseif (!in_array($user_role, ['staf', 'administrator'])) {
        $message = __t('surat.sppd.msg.no_permission_create', 'Anda tidak memiliki hak akses membuat SPPD.');
        $message_type = "error";
    } else {
        $employee_id = (int)($_POST['employee_id'] ?? 0);
        $sppd_number = trim($_POST['sppd_number'] ?? '');
        $st_number = trim($_POST['st_number'] ?? '');
        $purpose = trim($_POST['purpose'] ?? '');
        $transport_type = trim($_POST['transport_type'] ?? 'Kendaraan Umum / Dinas');
        $origin = trim($_POST['origin'] ?? 'Sekolah');
        $destination = trim($_POST['destination'] ?? '');
        $departure_date = $_POST['departure_date'] ?? date('Y-m-d');
        $return_date = $_POST['return_date'] ?? date('Y-m-d');
        $budget_source = trim($_POST['budget_source'] ?? 'BOS Reguler');
        $assigned_by_name = trim($_POST['assigned_by_name'] ?? ($school_settings['headmaster_name'] ?? 'Kepala Sekolah'));
        $assigned_by_nip = trim($_POST['assigned_by_nip'] ?? ($school_settings['headmaster_nip'] ?? '-'));
        $notes = trim($_POST['notes'] ?? '');

        $daily_allowance = (float)($_POST['daily_allowance'] ?? 0);
        $transport_cost = (float)($_POST['transport_cost'] ?? 0);
        $lodging_cost = (float)($_POST['lodging_cost'] ?? 0);
        $other_cost = (float)($_POST['other_cost'] ?? 0);

        // Validasi & hitung durasi hari
        $d1 = DateTime::createFromFormat('Y-m-d', $departure_date);
        $d2 = DateTime::createFromFormat('Y-m-d', $return_date);
        $date_ok = $d1 && $d2
            && $d1->format('Y-m-d') === $departure_date
            && $d2->format('Y-m-d') === $return_date
            && $d2 >= $d1;
        if (!$date_ok) {
            $message = __t('surat.sppd.msg.invalid_dates', 'Tanggal berangkat/kembali tidak valid atau tanggal kembali lebih awal dari tanggal berangkat.');
            $message_type = "error";
        }
        $duration_days = $date_ok ? max(1, $d1->diff($d2)->days + 1) : 1;

        $total_cost = ($daily_allowance * $duration_days) + $transport_cost + $lodging_cost + $other_cost;

        // Auto-generate nomor SPPD jika kosong (cari nomor bebas, bukan sekadar COUNT+1)
        if ($sppd_number === '') {
            $year = date('Y');
            $stmt_cnt = $pdo->prepare("SELECT COUNT(*) FROM official_travel_orders WHERE YEAR(created_at) = ?");
            $stmt_cnt->execute([$year]);
            $next_seq = (int)$stmt_cnt->fetchColumn() + 1;
            do {
                $candidate_number = sprintf("094/%03d/SPPD/421.3/%s", $next_seq, $year);
                $stmt_chk_no = $pdo->prepare("SELECT 1 FROM official_travel_orders WHERE sppd_number = ? LIMIT 1");
                $stmt_chk_no->execute([$candidate_number]);
                $number_exists = (bool)$stmt_chk_no->fetchColumn();
                if ($number_exists) {
                    $next_seq++;
                }
            } while ($number_exists);
            $sppd_number = $candidate_number;
        }

        if ($employee_id <= 0 || empty($purpose) || empty($destination)) {
            $message = __t('surat.sppd.msg.required_fields', 'Pegawai yang ditugaskan, maksud perjalanan dinas, dan tujuan wajib diisi.');
            $message_type = "error";
        } elseif (!$date_ok) {
            // Pesan validasi tanggal sudah diset di atas.
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO official_travel_orders 
                    (sppd_number, st_number, employee_id, assigned_by_name, assigned_by_nip, purpose, 
                     transport_type, origin, destination, departure_date, return_date, duration_days, 
                     budget_source, daily_allowance, transport_cost, lodging_cost, other_cost, total_cost, notes, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'disetujui', ?)
                ");
                $stmt->execute([
                    $sppd_number, $st_number, $employee_id, $assigned_by_name, $assigned_by_nip, $purpose,
                    $transport_type, $origin, $destination, $departure_date, $return_date, $duration_days,
                    $budget_source, $daily_allowance, $transport_cost, $lodging_cost, $other_cost, $total_cost, $notes, $user_id
                ]);

                logActivity($pdo, 'CREATE_SPPD', "Membuat SPPD No: $sppd_number untuk pegawai ID #$employee_id");
                $message = __t('surat.sppd.msg.created', 'SPPD dan Surat Tugas berhasil diterbitkan!');
                $message_type = "success";
            } catch (PDOException $e) {
                error_log('Create SPPD failed: ' . $e->getMessage());
                $message = __t('surat.sppd.msg.create_failed', 'Gagal menerbitkan SPPD. Pastikan nomor SPPD belum dipakai dan data tanggal benar.');
                $message_type = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// ACTION: UPDATE STATUS SPPD
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
    if (!validateCsrfToken()) {
        $message = __t('surat.sppd.msg.invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } elseif (!in_array($user_role, ['staf', 'administrator'])) {
        $message = __t('surat.sppd.msg.access_denied', 'Akses ditolak.');
        $message_type = "error";
    } else {
        $sppd_id = (int)($_POST['sppd_id'] ?? 0);
        $new_status = $_POST['status'] ?? 'selesai';
        if (in_array($new_status, ['disetujui', 'selesai', 'dibatalkan'])) {
            $stmt = $pdo->prepare("UPDATE official_travel_orders SET status = ? WHERE id = ?");
            $stmt->execute([$new_status, $sppd_id]);
            logActivity($pdo, 'UPDATE_SPPD_STATUS', "Mengubah status SPPD #$sppd_id menjadi $new_status");
            $message = __t('surat.sppd.msg.status_updated', 'Status SPPD berhasil diperbarui.');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// FILTER & QUERY
// -------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$filter_status = trim($_GET['status'] ?? '');
$filter_year = trim($_GET['year'] ?? date('Y'));

$where_clauses = ["1=1"];
$params = [];

if ($user_role === 'guru') {
    $where_clauses[] = "o.employee_id = ?";
    $params[] = $user_id;
}

if ($search !== '') {
    $where_clauses[] = "(o.sppd_number LIKE ? OR o.destination LIKE ? OR u.name LIKE ? OR o.purpose LIKE ?)";
    $term = "%$search%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

if ($filter_status !== '') {
    $where_clauses[] = "o.status = ?";
    $params[] = $filter_status;
}

if ($filter_year !== '') {
    $where_clauses[] = "YEAR(o.departure_date) = ?";
    $params[] = $filter_year;
}

$where_sql = implode(" AND ", $where_clauses);

$stmt_orders = $pdo->prepare("
    SELECT o.*, u.name as employee_name, COALESCE(g.nip, u.nisn, '-') as employee_nip, u.role as employee_role,
           COALESCE(g.rank_group, 'Penata Muda / III.a') as employee_pangkat,
           COALESCE(g.position, u.role) as employee_jabatan
    FROM official_travel_orders o
    JOIN users u ON o.employee_id = u.id
    LEFT JOIN gtk_profiles g ON u.id = g.user_id
    WHERE $where_sql
    ORDER BY o.departure_date DESC, o.id DESC
");
$stmt_orders->execute($params);
$orders = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);

// Statistik
$stats = [
    'total' => 0,
    'total_budget' => 0,
    'selesai' => 0,
    'aktif' => 0
];
foreach ($orders as $ord) {
    $stats['total']++;
    $stats['total_budget'] += (float)$ord['total_cost'];
    if ($ord['status'] === 'selesai') $stats['selesai']++;
    if ($ord['status'] === 'disetujui') $stats['aktif']++;
}

// Ambil daftar Pegawai untuk Form Create
$stmt_staff = $pdo->query("
    SELECT u.id, u.name as nama_lengkap, COALESCE(g.nip, u.nisn, '-') as nip, u.role, COALESCE(g.rank_group, '-') as pangkat, COALESCE(g.position, u.role) as jabatan
    FROM users u
    LEFT JOIN gtk_profiles g ON u.id = g.user_id
    WHERE u.role IN ('guru', 'staf', 'administrator') AND u.status = 'aktif'
    ORDER BY u.name ASC
");
$staff_list = $stmt_staff->fetchAll(PDO::FETCH_ASSOC);

$page_title = __t('surat.sppd.page_title', 'Surat Perintah Perjalanan Dinas (SPPD)');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="p-6 space-y-6">
    <!-- Breadcrumb & Header -->
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-sm text-gray-500 mb-1">
                <a href="../index.php" class="hover:text-blue-600"><?= htmlspecialchars(__t('surat.sppd.breadcrumb.dashboard', 'Dashboard')) ?></a>
                <span>/</span>
                <span class="text-gray-700 font-medium"><?= htmlspecialchars(__t('surat.sppd.breadcrumb.service', 'Layanan Administrasi')) ?></span>
                <span>/</span>
                <span class="text-gray-900 font-semibold"><?= htmlspecialchars(__t('surat.sppd.breadcrumb.sppd', 'SPPD & Biaya Perjalanan Dinas')) ?></span>
            </div>
            <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                <i class="fas fa-briefcase text-blue-600"></i> <?= htmlspecialchars(__t('surat.sppd.page_title', 'Surat Perintah Perjalanan Dinas (SPPD)')) ?>
            </h1>
            <p class="text-sm text-gray-500 mt-1"><?= htmlspecialchars(__t('surat.sppd.subtitle', 'Penerbitan Surat Tugas, Formulir Visum SPPD, dan Perhitungan Rincian Biaya Dinas Pegawai')) ?></p>
        </div>

        <?php if (in_array($user_role, ['staf', 'administrator'])): ?>
        <div class="flex gap-2">
            <button onclick="openModal('modalCreateSppd')" class="px-4 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold flex items-center gap-2 shadow-sm transition">
                <i class="fas fa-plus"></i> <?= htmlspecialchars(__t('surat.sppd.btn.create', 'Terbitkan SPPD Baru')) ?>
            </button>
        </div>
        <?php endif; ?>
    </div>

    <!-- Alert Messages -->
    <?php if (!empty($message)): ?>
        <div class="p-4 rounded-lg <?= $message_type === 'success' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-rose-50 text-rose-800 border border-rose-200' ?> flex items-center gap-3">
            <i class="fas <?= $message_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-triangle' ?> text-lg"></i>
            <span class="text-sm font-medium"><?= htmlspecialchars($message) ?></span>
        </div>
    <?php endif; ?>

    <!-- KPI Summary Cards -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
        <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-gray-400"><?= htmlspecialchars(__t('surat.sppd.kpi.total', 'Total SPPD Terbit')) ?></p>
                    <h3 class="text-2xl font-bold text-gray-800 mt-1"><?= number_format($stats['total']) ?></h3>
                </div>
                <div class="w-12 h-12 bg-blue-50 text-blue-600 rounded-xl flex items-center justify-center text-xl">
                    <i class="fas fa-file-invoice"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-amber-500"><?= htmlspecialchars(__t('surat.sppd.kpi.active', 'Sedang Berjalan')) ?></p>
                    <h3 class="text-2xl font-bold text-amber-600 mt-1"><?= number_format($stats['aktif']) ?></h3>
                </div>
                <div class="w-12 h-12 bg-amber-50 text-amber-600 rounded-xl flex items-center justify-center text-xl">
                    <i class="fas fa-plane-departure"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-emerald-600"><?= htmlspecialchars(__t('surat.sppd.kpi.completed', 'Selesai / Terlaksana')) ?></p>
                    <h3 class="text-2xl font-bold text-emerald-600 mt-1"><?= number_format($stats['selesai']) ?></h3>
                </div>
                <div class="w-12 h-12 bg-emerald-50 text-emerald-600 rounded-xl flex items-center justify-center text-xl">
                    <i class="fas fa-check-double"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-5 rounded-xl border border-gray-200 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-purple-600"><?= htmlspecialchars(__t('surat.sppd.kpi.budget', 'Total Anggaran SPPD')) ?></p>
                    <h3 class="text-2xl font-bold text-purple-700 mt-1">Rp <?= number_format($stats['total_budget'], 0, ',', '.') ?></h3>
                </div>
                <div class="w-12 h-12 bg-purple-50 text-purple-600 rounded-xl flex items-center justify-center text-xl">
                    <i class="fas fa-coins"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter & Search Toolbar -->
    <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm">
        <form method="GET" class="flex flex-col md:flex-row gap-3">
            <div class="flex-1 relative">
                <i class="fas fa-search absolute left-3 top-3.5 text-gray-400 text-sm"></i>
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('surat.sppd.search.placeholder', 'Cari nomor SPPD, nama pegawai, tujuan dinas...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-9 pr-4 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
            </div>
            <div class="w-full md:w-48">
                <select name="status" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                    <option value=""><?= htmlspecialchars(__t('surat.sppd.filter.all_status', '-- Semua Status --')) ?></option>
                    <option value="disetujui" <?= $filter_status === 'disetujui' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.sppd.filter.status_approved', 'Disetujui / Aktif')) ?></option>
                    <option value="selesai" <?= $filter_status === 'selesai' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.sppd.filter.status_done', 'Selesai')) ?></option>
                    <option value="dibatalkan" <?= $filter_status === 'dibatalkan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.sppd.filter.status_cancelled', 'Dibatalkan')) ?></option>
                </select>
            </div>
            <div class="w-full md:w-36">
                <select name="year" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                    <?php for ($y = date('Y') + 1; $y >= 2022; $y--): ?>
                        <option value="<?= $y ?>" <?= (string)$filter_year === (string)$y ? 'selected' : '' ?>><?= htmlspecialchars(__tf('surat.sppd.filter.year', ['year' => $y], 'Tahun :year')) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <button type="submit" class="px-4 py-2 bg-gray-800 hover:bg-gray-900 text-white rounded-lg text-sm font-semibold transition">
                <i class="fas fa-filter mr-1"></i> <?= htmlspecialchars(__t('surat.sppd.btn.filter', 'Filter')) ?>
            </button>
            <?php if ($search || $filter_status || $filter_year !== date('Y')): ?>
                <a href="sppd.php" class="px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-semibold flex items-center justify-center transition">
                    <i class="fas fa-times"></i>
                </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Data Table -->
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-gray-600">
                <thead class="bg-gray-50 border-b border-gray-200 text-gray-700 font-semibold text-xs uppercase tracking-wider">
                    <tr>
                        <th class="px-4 py-3.5"><?= htmlspecialchars(__t('surat.sppd.table.number', 'Nomor SPPD & Tugas')) ?></th>
                        <th class="px-4 py-3.5"><?= htmlspecialchars(__t('surat.sppd.table.employee', 'Pegawai Penerima Tugas')) ?></th>
                        <th class="px-4 py-3.5"><?= htmlspecialchars(__t('surat.sppd.table.purpose', 'Maksud & Tempat Tujuan')) ?></th>
                        <th class="px-4 py-3.5"><?= htmlspecialchars(__t('surat.sppd.table.schedule', 'Jadwal & Durasi')) ?></th>
                        <th class="px-4 py-3.5"><?= htmlspecialchars(__t('surat.sppd.table.budget', 'Rincian Anggaran')) ?></th>
                        <th class="px-4 py-3.5 text-center"><?= htmlspecialchars(__t('surat.sppd.table.status', 'Status')) ?></th>
                        <th class="px-4 py-3.5 text-right"><?= htmlspecialchars(__t('surat.sppd.table.actions', 'Aksi & Dokumen')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php if (empty($orders)): ?>
                        <tr>
                            <td colspan="7" class="px-4 py-12 text-center text-gray-400">
                                <i class="fas fa-folder-open text-4xl mb-2 text-gray-300"></i>
                                <p><?= htmlspecialchars(__t('surat.sppd.empty', 'Belum ada data Surat Perintah Perjalanan Dinas (SPPD) tercatat.')) ?></p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $ord): ?>
                            <tr class="hover:bg-gray-50/80 transition">
                                <td class="px-4 py-3.5">
                                    <span class="font-bold text-blue-700 font-mono text-xs"><?= htmlspecialchars($ord['sppd_number']) ?></span>
                                    <?php if (!empty($ord['st_number'])): ?>
                                        <div class="text-[11px] text-gray-500 mt-0.5">
                                            <i class="fas fa-file-signature text-gray-400 mr-1"></i>ST: <?= htmlspecialchars($ord['st_number']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="text-[11px] text-gray-400 mt-0.5">
                                        <?= htmlspecialchars(__t('surat.sppd.label.source', 'Sumber')) ?>: <?= htmlspecialchars($ord['budget_source']) ?>
                                    </div>
                                </td>
                                <td class="px-4 py-3.5">
                                    <div class="font-semibold text-gray-900"><?= htmlspecialchars($ord['employee_name']) ?></div>
                                    <div class="text-xs text-gray-500">NIP: <?= htmlspecialchars($ord['employee_nip'] ?: '-') ?></div>
                                    <div class="text-[11px] text-blue-600 mt-0.5"><?= htmlspecialchars($ord['employee_jabatan']) ?> (<?= htmlspecialchars($ord['employee_pangkat']) ?>)</div>
                                </td>
                                <td class="px-4 py-3.5 max-w-xs">
                                    <div class="font-medium text-gray-800 line-clamp-2"><?= htmlspecialchars($ord['purpose']) ?></div>
                                    <div class="text-xs text-emerald-700 font-semibold flex items-center gap-1 mt-1">
                                        <i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($ord['destination']) ?>
                                    </div>
                                    <div class="text-[11px] text-gray-400 mt-0.5">
                                        <?= htmlspecialchars(__t('surat.sppd.label.transport', 'Angkutan')) ?>: <?= htmlspecialchars($ord['transport_type']) ?>
                                    </div>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <div class="font-medium text-gray-800">
                                        <?= date('d M Y', strtotime($ord['departure_date'])) ?> s/d <?= date('d M Y', strtotime($ord['return_date'])) ?>
                                    </div>
                                    <div class="text-xs text-gray-500 mt-0.5">
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-gray-100 text-gray-700">
                                            <i class="far fa-clock mr-1"></i> <?= htmlspecialchars(__tf('surat.sppd.label.work_days', ['days' => $ord['duration_days']], ':days Hari Kerja')) ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <div class="font-bold text-gray-900 text-sm">
                                        Rp <?= number_format($ord['total_cost'], 0, ',', '.') ?>
                                    </div>
                                    <div class="text-[11px] text-gray-500 mt-0.5">
                                        <?= htmlspecialchars(__t('surat.sppd.label.allowance', 'Uang Saku')) ?>: Rp <?= number_format($ord['daily_allowance'] * $ord['duration_days'], 0, ',', '.') ?>
                                    </div>
                                    <?php if ($ord['transport_cost'] > 0 || $ord['lodging_cost'] > 0): ?>
                                        <div class="text-[10px] text-gray-400">
                                            Trp: <?= number_format($ord['transport_cost'], 0, ',', '.') ?> | Htl: <?= number_format($ord['lodging_cost'], 0, ',', '.') ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3.5 text-center">
                                    <?php
                                    $status_classes = [
                                        'draft' => 'bg-gray-100 text-gray-700 border-gray-300',
                                        'disetujui' => 'bg-amber-50 text-amber-700 border-amber-200',
                                        'selesai' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                        'dibatalkan' => 'bg-rose-50 text-rose-700 border-rose-200'
                                    ];
                                    $st = $ord['status'];
                                    ?>
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold border <?= $status_classes[$st] ?? 'bg-gray-50 text-gray-600' ?>">
                                        <?= ucfirst($st) ?>
                                    </span>
                                </td>
                                <td class="px-4 py-3.5 text-right whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <a href="sppd_print.php?id=<?= $ord['id'] ?>" target="_blank" class="px-2.5 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded-lg text-xs font-semibold flex items-center gap-1 transition" title="<?= htmlspecialchars(__t('surat.sppd.title.print', 'Cetak Format Lembar SPPD & Visum Lengkap'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fas fa-print"></i> SPPD
                                        </a>

                                        <?php if (in_array($user_role, ['staf', 'administrator'])): ?>
                                            <?php if ($ord['status'] === 'disetujui'): ?>
                                                <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('surat.sppd.confirm.finish', 'Tandai perjalanan dinas ini telah selesai?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="update_status">
                                                    <input type="hidden" name="sppd_id" value="<?= $ord['id'] ?>">
                                                    <input type="hidden" name="status" value="selesai">
                                                    <button type="submit" class="px-2 py-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 rounded-lg text-xs font-semibold transition" title="<?= htmlspecialchars(__t('surat.sppd.title.finish', 'Selesaikan SPPD'), ENT_QUOTES, 'UTF-8') ?>">
                                                        <i class="fas fa-check"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL TERBITKAN SPPD BARU -->
<?php if (in_array($user_role, ['staf', 'administrator'])): ?>
<div id="modalCreateSppd" class="fixed inset-0 z-50 hidden bg-black/50 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl max-w-3xl w-full p-6 shadow-2xl max-h-[90vh] overflow-y-auto my-8">
        <div class="flex items-center justify-between pb-4 border-b border-gray-100 mb-5">
            <div>
                <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
                    <i class="fas fa-file-invoice text-blue-600"></i> <?= htmlspecialchars(__t('surat.sppd.modal.title', 'Penerbitan Surat Perintah Perjalanan Dinas (SPPD)')) ?>
                </h3>
                <p class="text-xs text-gray-500 mt-0.5"><?= htmlspecialchars(__t('surat.sppd.modal.subtitle', 'Sesuai Format Juknis Pengelolaan Keuangan & Standar Dinas Pendidikan')) ?></p>
            </div>
            <button onclick="closeModal('modalCreateSppd')" class="text-gray-400 hover:text-gray-600 text-xl font-bold">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_sppd">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.employee', 'Pegawai Ditugaskan *')) ?></label>
                    <select name="employee_id" required class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                        <option value=""><?= htmlspecialchars(__t('surat.sppd.form.employee_select', '-- Pilih Pegawai / Guru / Staf --')) ?></option>
                        <?php foreach ($staff_list as $stf): ?>
                            <option value="<?= $stf['id'] ?>">
                                <?= htmlspecialchars($stf['nama_lengkap']) ?> (<?= ucfirst($stf['role']) ?> - NIP: <?= htmlspecialchars($stf['nip'] ?: '-') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.number', 'Nomor SPPD (Kosongkan untuk Otomatis)')) ?></label>
                    <input type="text" name="sppd_number" placeholder="<?= htmlspecialchars(__tf('surat.sppd.form.number_placeholder', ['year' => date('Y')], 'Contoh: 094/012/SPPD/421.3/:year'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg font-mono">
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.st_number', 'Nomor Surat Tugas (ST)')) ?></label>
                    <input type="text" name="st_number" placeholder="<?= htmlspecialchars(__tf('surat.sppd.form.st_placeholder', ['year' => date('Y')], 'Contoh: 090/045/ST/421.3/:year'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.budget_source', 'Sumber Pembebanan Anggaran')) ?></label>
                    <input type="text" name="budget_source" value="BOS Reguler TA <?= date('Y') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.purpose', 'Maksud / Keperluan Perjalanan Dinas *')) ?></label>
                <textarea name="purpose" rows="2" required placeholder="<?= htmlspecialchars(__t('surat.sppd.form.purpose_placeholder', 'Contoh: Menghadiri Rapat Koordinasi Penyusunan RKAS Tingkat Cabang Dinas Pendidikan...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"></textarea>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.origin', 'Tempat Berangkat')) ?></label>
                    <input type="text" name="origin" value="<?= htmlspecialchars($school_settings['school_name'] ?? 'Sekolah') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.destination', 'Tempat Tujuan *')) ?></label>
                    <input type="text" name="destination" required placeholder="<?= htmlspecialchars(__t('surat.sppd.form.destination_placeholder', 'Contoh: Gedung Guru / Hotel Savoy Homann Bandung'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.transport', 'Alat Angkutan Transport')) ?></label>
                    <input type="text" name="transport_type" value="Kendaraan Dinas / Umum" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.departure', 'Tanggal Berangkat *')) ?></label>
                    <input type="date" name="departure_date" required value="<?= date('Y-m-d') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.return', 'Tanggal Kembali *')) ?></label>
                    <input type="date" name="return_date" required value="<?= date('Y-m-d') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
            </div>

            <!-- Rincian Biaya -->
            <div class="bg-gray-50 p-4 rounded-xl border border-gray-200">
                <h4 class="text-xs font-bold text-gray-700 uppercase tracking-wider mb-3 flex items-center gap-1.5">
                    <i class="fas fa-coins text-amber-500"></i> <?= htmlspecialchars(__t('surat.sppd.form.cost_heading', 'Rincian Standar Biaya Masukan (SBM) Perjalanan Dinas')) ?>
                </h4>
                <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                    <div>
                        <label class="block text-[11px] font-semibold text-gray-600 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.daily', 'Uang Harian / Hari (Rp)')) ?></label>
                        <input type="number" name="daily_allowance" value="150000" min="0" step="1000" class="w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-gray-600 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.transport_cost', 'Biaya Transportasi (Rp)')) ?></label>
                        <input type="number" name="transport_cost" value="100000" min="0" step="1000" class="w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-gray-600 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.lodging', 'Penginapan/Hotel (Rp)')) ?></label>
                        <input type="number" name="lodging_cost" value="0" min="0" step="1000" class="w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-gray-600 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.other', 'Lain-lain / Riil (Rp)')) ?></label>
                        <input type="number" name="other_cost" value="0" min="0" step="1000" class="w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg">
                    </div>
                </div>
                <p class="text-[11px] text-gray-500 mt-2 italic"><?= htmlspecialchars(__t('surat.sppd.form.cost_note', '* Total biaya akan otomatis dihitung berdasarkan perkalian Uang Harian x Durasi Hari + Komponen Biaya lainnya.')) ?></p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.official', 'Pejabat Yang Memberi Perintah')) ?></label>
                    <input type="text" name="assigned_by_name" value="<?= htmlspecialchars($school_settings['headmaster_name'] ?? 'Kepala Sekolah') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.official_nip', 'NIP Pejabat Penandatangan')) ?></label>
                    <input type="text" name="assigned_by_nip" value="<?= htmlspecialchars($school_settings['headmaster_nip'] ?? '-') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1"><?= htmlspecialchars(__t('surat.sppd.form.notes', 'Catatan Tambahan / Keterangan Khusus')) ?></label>
                <input type="text" name="notes" placeholder="<?= htmlspecialchars(__t('surat.sppd.form.notes_placeholder', 'Contoh: Menggunakan kendaraan dinas inventaris roda empat'), ENT_QUOTES, 'UTF-8') ?>" class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg">
            </div>

            <div class="flex justify-end gap-3 pt-3 border-t border-gray-100">
                <button type="button" onclick="closeModal('modalCreateSppd')" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-semibold transition">
                    <?= htmlspecialchars(__t('surat.sppd.btn.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold flex items-center gap-2 shadow-sm transition">
                    <i class="fas fa-check"></i> <?= htmlspecialchars(__t('surat.sppd.btn.save', 'Terbitkan & Simpan SPPD')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function openModal(id) {
    document.getElementById(id).classList.remove('hidden');
}
function closeModal(id) {
    document.getElementById(id).classList.add('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
