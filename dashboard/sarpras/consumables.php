<?php
/**
 * Manajemen Barang Habis Pakai / ATK (Alat Tulis Kantor & Sarana Sekolah)
 * Standar Tata Usaha & Urusan Sarana Prasarana - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';

if (!in_array($user_role, ['administrator', 'staf', 'guru'], true)) {
    header("Location: ../index.php");
    exit;
}

$is_staff = in_array($user_role, ['administrator', 'staf'], true);
$school_info = getSchoolSettings($pdo);
$page_title  = __t('sarpras.consumables.title', 'Barang Habis Pakai & ATK Sarpras');

// 1. Auto-create tabel inventory_consumables & logs
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `inventory_consumables` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `item_code` VARCHAR(50) NOT NULL UNIQUE,
        `item_name` VARCHAR(150) NOT NULL,
        `category` ENUM('Kertas & Map', 'Tinta & Toner', 'Alat Tulis', 'Bahan Praktik & Lab', 'Alat Kebersihan', 'Lainnya') NOT NULL DEFAULT 'Alat Tulis',
        `unit` VARCHAR(30) NOT NULL DEFAULT 'Pcs',
        `current_stock` INT NOT NULL DEFAULT 0,
        `min_stock` INT NOT NULL DEFAULT 5,
        `storage_location` VARCHAR(100) NOT NULL DEFAULT 'Gudang TU',
        `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE IF NOT EXISTS `inventory_consumable_logs` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `consumable_id` INT NOT NULL,
        `type` ENUM('masuk', 'keluar') NOT NULL,
        `quantity` INT NOT NULL,
        `recipient_name` VARCHAR(150) DEFAULT NULL,
        `recipient_unit` VARCHAR(100) DEFAULT NULL,
        `purpose` TEXT DEFAULT NULL,
        `log_date` DATE NOT NULL,
        `recorded_by` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`consumable_id`),
        INDEX (`type`),
        INDEX (`log_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";

// 2. POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $is_staff) {
    if (!validateCsrfToken()) {
        $message = __t('sarpras.consumables.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // A. Tambah Master Barang ATK Baru
        if ($action === 'add_consumable') {
            $item_code   = trim($_POST['item_code'] ?? '');
            $item_name   = trim($_POST['item_name'] ?? '');
            $category    = $_POST['category'] ?? 'Alat Tulis';
            $unit        = trim($_POST['unit'] ?? 'Pcs');
            $stock       = max(0, (int)($_POST['initial_stock'] ?? 0));
            $min_stock   = max(1, (int)($_POST['min_stock'] ?? 5));
            $storage     = trim($_POST['storage_location'] ?? 'Gudang TU');
            $price       = (float)($_POST['unit_price'] ?? 0);

            if (empty($item_name)) {
                $message = __t('sarpras.consumables.err_name_required', 'Nama barang ATK wajib diisi.');
                $message_type = "error";
            } else {
                if (empty($item_code)) {
                    $seq = (int)$pdo->query("SELECT COUNT(*) FROM inventory_consumables")->fetchColumn() + 1;
                    $item_code = sprintf("ATK-%03d", $seq);
                }

                try {
                    $stmt_in = $pdo->prepare("
                        INSERT INTO inventory_consumables 
                        (item_code, item_name, category, unit, current_stock, min_stock, storage_location, unit_price)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt_in->execute([$item_code, $item_name, $category, $unit, $stock, $min_stock, $storage, $price]);
                    $new_id = $pdo->lastInsertId();

                    if ($stock > 0) {
                        $pdo->prepare("
                            INSERT INTO inventory_consumable_logs 
                            (consumable_id, type, quantity, recipient_name, recipient_unit, purpose, log_date, recorded_by)
                            VALUES (?, 'masuk', ?, 'Stok Awal Sistem', 'Gudang TU', 'Inisialisasi Stok Master Barang', CURDATE(), ?)
                        ")->execute([$new_id, $stock, $user_id]);
                    }

                    logActivity($pdo, 'ADD_CONSUMABLE', "Menambahkan master ATK $item_name ($item_code)");
                    $message = __tf('sarpras.consumables.msg_added', ['name' => $item_name], 'Barang habis pakai (:name) berhasil ditambahkan!');
                    $message_type = "success";
                } catch (PDOException $e) {
                    $message = __t('sarpras.consumables.err_duplicate_code', 'Kode barang sudah pernah digunakan, gunakan kode lain.');
                    $message_type = "error";
                }
            }
        }

        // B. Catat Barang Masuk (Restock / Belanja)
        elseif ($action === 'stock_in') {
            $item_id  = (int)($_POST['item_id'] ?? 0);
            $quantity = max(1, (int)($_POST['quantity'] ?? 1));
            $source   = trim($_POST['source'] ?? 'Belanja Rutin BOS / Yayasan');
            $log_date = $_POST['log_date'] ?? date('Y-m-d');

            $stmt_chk = $pdo->prepare("SELECT item_name FROM inventory_consumables WHERE id = ?");
            $stmt_chk->execute([$item_id]);
            $it = $stmt_chk->fetch();

            if ($it) {
                $pdo->prepare("UPDATE inventory_consumables SET current_stock = current_stock + ? WHERE id = ?")->execute([$quantity, $item_id]);
                $pdo->prepare("
                    INSERT INTO inventory_consumable_logs 
                    (consumable_id, type, quantity, recipient_name, recipient_unit, purpose, log_date, recorded_by)
                    VALUES (?, 'masuk', ?, ?, 'Gudang Sekolah', 'Restock Barang Masuk', ?, ?)
                ")->execute([$item_id, $quantity, $source, $log_date, $user_id]);

                logActivity($pdo, 'STOCK_IN_CONSUMABLE', "Restock {$quantity} {$it['item_name']}");
                $message = __tf('sarpras.consumables.msg_stock_in', ['qty' => $quantity], 'Stok masuk berhasil dicatat (+:qty unit)!');
                $message_type = "success";
            }
        }

        // C. Pengeluaran Barang / Permintaan ATK
        elseif ($action === 'stock_out') {
            $item_id   = (int)($_POST['item_id'] ?? 0);
            $quantity  = max(1, (int)($_POST['quantity'] ?? 1));
            $recipient = trim($_POST['recipient_name'] ?? '');
            $unit_dest = trim($_POST['recipient_unit'] ?? 'Ruang Guru');
            $purpose   = trim($_POST['purpose'] ?? 'Keperluan KBM / Operasional');
            $log_date  = $_POST['log_date'] ?? date('Y-m-d');

            $stmt_chk = $pdo->prepare("SELECT item_name, current_stock FROM inventory_consumables WHERE id = ?");
            $stmt_chk->execute([$item_id]);
            $it = $stmt_chk->fetch();

            if (!$it) {
                $message = __t('sarpras.consumables.err_item_not_found', 'Barang tidak ditemukan.');
                $message_type = "error";
            } elseif ($quantity > $it['current_stock']) {
                $message = __tf('sarpras.consumables.err_insufficient', ['stock' => $it['current_stock']], 'Stok tidak mencukupi! Sisa stok fisik hanya :stock.');
                $message_type = "error";
            } else {
                $pdo->prepare("UPDATE inventory_consumables SET current_stock = current_stock - ? WHERE id = ?")->execute([$quantity, $item_id]);
                $pdo->prepare("
                    INSERT INTO inventory_consumable_logs 
                    (consumable_id, type, quantity, recipient_name, recipient_unit, purpose, log_date, recorded_by)
                    VALUES (?, 'keluar', ?, ?, ?, ?, ?, ?)
                ")->execute([$item_id, $quantity, $recipient, $unit_dest, $purpose, $log_date, $user_id]);

                logActivity($pdo, 'STOCK_OUT_CONSUMABLE', "Pengeluaran {$quantity} {$it['item_name']} untuk $recipient ($unit_dest)");
                $message = __tf('sarpras.consumables.msg_stock_out', ['name' => $it['item_name'], 'qty' => $quantity], 'Pengeluaran ATK (:name) sebanyak :qty unit berhasil dicatat!');
                $message_type = "success";
            }
        }
    }
}

// Filter Data
$filter_cat  = $_GET['category'] ?? '';
$filter_low  = isset($_GET['low_stock']) && $_GET['low_stock'] === '1';
$search      = trim($_GET['search'] ?? '');

$where = [];
$params = [];

if ($filter_cat !== '') {
    $where[] = "category = ?";
    $params[] = $filter_cat;
}

if ($filter_low) {
    $where[] = "current_stock <= min_stock";
}

if ($search !== '') {
    $where[] = "(item_name LIKE ? OR item_code LIKE ? OR storage_location LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$where_sql = $where ? "WHERE " . implode(" AND ", $where) : "";

$items = $pdo->prepare("SELECT * FROM inventory_consumables {$where_sql} ORDER BY (current_stock <= min_stock) DESC, item_name ASC");
$items->execute($params);
$consumables = $items->fetchAll();

// Log Transaksi Terakhir
$recent_logs = $pdo->query("
    SELECT l.*, c.item_name, c.item_code, c.unit, u.name as recorder_name
    FROM inventory_consumable_logs l
    JOIN inventory_consumables c ON l.consumable_id = c.id
    LEFT JOIN users u ON l.recorded_by = u.id
    ORDER BY l.id DESC LIMIT 15
")->fetchAll();

// KPI Stats
$stat_total_items = (int)$pdo->query("SELECT COUNT(*) FROM inventory_consumables")->fetchColumn();
$stat_low_stock   = (int)$pdo->query("SELECT COUNT(*) FROM inventory_consumables WHERE current_stock <= min_stock")->fetchColumn();
$stat_out_month   = (int)$pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM inventory_consumable_logs WHERE type = 'keluar' AND MONTH(log_date) = MONTH(CURDATE()) AND YEAR(log_date) = YEAR(CURDATE())")->fetchColumn();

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
            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-amber-400 mb-1">
                <span><?= htmlspecialchars(__t('sarpras.consumables.breadcrumb_unit', 'Sarana Prasarana & Tata Usaha')) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars(__t('sarpras.consumables.breadcrumb', 'Barang Habis Pakai')) ?></span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-400 border border-amber-500/30">
                    <i class="fa-solid fa-stapler text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('sarpras.consumables.heading', 'Barang Habis Pakai & ATK')) ?>
            </h1>
            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('sarpras.consumables.subtitle', 'Inventarisasi alat tulis kantor, kertas, tinta printer, bahan laboratorium, dan kartu stok distribusi unit kerja.')) ?>
            </p>
        </div>

        <?php if ($is_staff): ?>
            <div class="flex items-center gap-2 flex-wrap">
                <button onclick="document.getElementById('modalAddConsumable').classList.remove('hidden')" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2.5 text-xs font-bold text-slate-950 shadow-lg shadow-amber-500/20 transition flex items-center gap-2 cursor-pointer">
                    <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('sarpras.consumables.add_master', 'Tambah Master ATK')) ?>
                </button>
                <button onclick="document.getElementById('modalStockOut').classList.remove('hidden')" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2 cursor-pointer">
                    <i class="fa-solid fa-dolly"></i> <?= htmlspecialchars(__t('sarpras.consumables.issue_atk', 'Keluarkan ATK')) ?>
                </button>
                <a href="inventory.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
                    <i class="fa-solid fa-boxes-stacked text-amber-400"></i> <?= htmlspecialchars(__t('sarpras.consumables.fixed_assets', 'Aset Tetap Sarpras')) ?>
                </a>
            </div>
        <?php endif; ?>
    </div>

    <!-- KPI Stats Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400"><?= htmlspecialchars(__t('sarpras.consumables.kpi_total', 'Total Jenis Barang ATK')) ?></span>
            <div class="text-2xl font-black text-white mt-1"><?= $stat_total_items ?> <?= htmlspecialchars(__t('sarpras.consumables.unit_items', 'Item')) ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('sarpras.consumables.kpi_total_hint', 'Tersedia dalam katalog master')) ?></span>
        </div>

        <a href="consumables.php?low_stock=1" class="rounded-2xl border <?= $stat_low_stock > 0 ? 'border-rose-500/40 bg-rose-500/10 hover:bg-rose-500/15' : 'border-white/10 bg-slate-900/60' ?> p-4 transition group">
            <div class="flex items-center justify-between">
                <span class="text-[10px] uppercase font-bold text-rose-400"><?= htmlspecialchars(__t('sarpras.consumables.kpi_low', 'Peringatan Stok Menipis')) ?></span>
                <i class="fa-solid fa-triangle-exclamation text-rose-400 <?= $stat_low_stock > 0 ? 'animate-bounce' : '' ?>"></i>
            </div>
            <div class="text-2xl font-black text-rose-300 mt-1"><?= $stat_low_stock ?> <?= htmlspecialchars(__t('sarpras.consumables.unit_goods', 'Barang')) ?></div>
            <span class="text-[10px] text-slate-400 group-hover:text-rose-300"><?= htmlspecialchars(__t('sarpras.consumables.kpi_low_hint', 'Stok berada di bawah batas minimum')) ?></span>
        </a>

        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-4">
            <span class="text-[10px] uppercase font-bold text-emerald-300"><?= htmlspecialchars(__t('sarpras.consumables.kpi_out', 'Pengeluaran Bulan Ini')) ?></span>
            <div class="text-2xl font-black text-white mt-1"><?= number_format($stat_out_month) ?> <?= htmlspecialchars(__t('sarpras.consumables.unit_items', 'Item')) ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('sarpras.consumables.kpi_out_hint', 'Didistribusikan ke unit kerja')) ?></span>
        </div>
    </div>

    <!-- Filter & Search Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.category_label', 'Kategori Barang')) ?></label>
                    <select name="category" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-amber-500">
                        <option value=""><?= htmlspecialchars(__t('sarpras.consumables.all_categories', 'Semua Kategori')) ?></option>
                        <option value="Kertas & Map" <?= $filter_cat === 'Kertas & Map' ? 'selected' : '' ?>>Kertas & Map</option>
                        <option value="Tinta & Toner" <?= $filter_cat === 'Tinta & Toner' ? 'selected' : '' ?>>Tinta & Toner</option>
                        <option value="Alat Tulis" <?= $filter_cat === 'Alat Tulis' ? 'selected' : '' ?>>Alat Tulis (Pen, Spidol, dll)</option>
                        <option value="Bahan Praktik & Lab" <?= $filter_cat === 'Bahan Praktik & Lab' ? 'selected' : '' ?>>Bahan Praktik & Lab</option>
                        <option value="Alat Kebersihan" <?= $filter_cat === 'Alat Kebersihan' ? 'selected' : '' ?>>Alat Kebersihan</option>
                        <option value="Lainnya" <?= $filter_cat === 'Lainnya' ? 'selected' : '' ?>>Lainnya</option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.search_label', 'Cari Nama / Kode')) ?></label>
                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('sarpras.consumables.search_placeholder', 'Nama barang atau kode...'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-amber-500 w-52">
                </div>

                <div class="self-end">
                    <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-1.5 text-xs font-bold text-white transition"><?= htmlspecialchars(__t('sarpras.consumables.filter', 'Filter')) ?></button>
                    <?php if ($filter_cat !== '' || $filter_low || $search !== ''): ?>
                        <a href="consumables.php" class="rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs text-slate-400 hover:text-white"><?= htmlspecialchars(__t('sarpras.consumables.reset', 'Reset')) ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-xs text-slate-400 self-end">
                <?= htmlspecialchars(__t('sarpras.consumables.showing', 'Menampilkan')) ?> <strong class="text-white"><?= count($consumables) ?></strong> <?= htmlspecialchars(__t('sarpras.consumables.master_records', 'master barang habis pakai')) ?>
            </div>
        </form>
    </div>

    <!-- Table Master Barang ATK -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.consumables.th_code_name', 'Kode & Nama Barang')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.consumables.th_category', 'Kategori')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('sarpras.consumables.th_stock', 'Stok Fisik')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('sarpras.consumables.th_min_stock', 'Min. Stok')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('sarpras.consumables.th_location', 'Lokasi Simpan')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('sarpras.consumables.th_status', 'Status')) ?></th>
                        <?php if ($is_staff): ?><th class="py-3 px-4 text-right"><?= htmlspecialchars(__t('sarpras.consumables.th_action', 'Aksi Cepat')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($consumables)): ?>
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-box-open text-3xl mb-2 block"></i>
                                <?= htmlspecialchars(__t('sarpras.consumables.empty', 'Belum ada barang ATK yang sesuai kriteria pencarian.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($consumables as $c): 
                            $is_low = $c['current_stock'] <= $c['min_stock'];
                        ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3 px-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($c['item_name']) ?></div>
                                    <div class="text-[11px] text-slate-400 font-mono"><?= htmlspecialchars($c['item_code']) ?></div>
                                </td>
                                <td class="py-3 px-4">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold bg-slate-800 text-slate-300">
                                        <?= htmlspecialchars($c['category']) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-4 text-center font-mono font-bold text-base <?= $is_low ? 'text-rose-400' : 'text-emerald-400' ?>">
                                    <?= number_format($c['current_stock']) ?> <span class="text-xs font-normal text-slate-400"><?= htmlspecialchars($c['unit']) ?></span>
                                </td>
                                <td class="py-3 px-4 text-center font-mono text-slate-400">
                                    <?= $c['min_stock'] ?> <?= htmlspecialchars($c['unit']) ?>
                                </td>
                                <td class="py-3 px-4 text-slate-300">
                                    <i class="fa-solid fa-location-dot text-[10px] text-slate-500 mr-1"></i>
                                    <?= htmlspecialchars($c['storage_location']) ?>
                                </td>
                                <td class="py-3 px-4 text-center">
                                    <?php if ($is_low): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/15 border border-rose-500/30 px-2 py-0.5 text-[10px] font-bold text-rose-300 animate-pulse">
                                            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__t('sarpras.consumables.badge_low', 'Menipis')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 px-2 py-0.5 text-[10px] font-bold text-emerald-300">
                                            <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('sarpras.consumables.badge_safe', 'Aman')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($is_staff): ?>
                                    <td class="py-3 px-4 text-right space-x-1 whitespace-nowrap">
                                        <button onclick="openStockInModal(<?= $c['id'] ?>, '<?= htmlspecialchars(addslashes($c['item_name'])) ?>', '<?= htmlspecialchars($c['unit']) ?>')" class="rounded-lg bg-emerald-500/10 hover:bg-emerald-500/20 border border-emerald-500/30 px-2 py-1 text-[11px] font-bold text-emerald-300 transition cursor-pointer" title="<?= htmlspecialchars(__t('sarpras.consumables.restock_title', 'Catat Restock / Barang Masuk'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-arrow-down"></i> <?= htmlspecialchars(__t('sarpras.consumables.restock', 'Restock')) ?>
                                        </button>
                                        <button onclick="openStockOutModal(<?= $c['id'] ?>, '<?= htmlspecialchars(addslashes($c['item_name'])) ?>', <?= $c['current_stock'] ?>, '<?= htmlspecialchars($c['unit']) ?>')" class="rounded-lg bg-blue-500/10 hover:bg-blue-500/20 border border-blue-500/30 px-2 py-1 text-[11px] font-bold text-blue-300 transition cursor-pointer" title="<?= htmlspecialchars(__t('sarpras.consumables.issue_title', 'Keluarkan Barang'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-arrow-up"></i> <?= htmlspecialchars(__t('sarpras.consumables.distribution', 'Distribusi')) ?>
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

    <!-- Riwayat Transaksi ATK Terakhir -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-4">
        <h3 class="text-sm font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-clock-rotate-left text-amber-400"></i> <?= htmlspecialchars(__t('sarpras.consumables.history_title', 'Riwayat Sirkulasi Barang Habis Pakai Terbaru')) ?>
        </h3>
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-2.5 px-3"><?= htmlspecialchars(__t('sarpras.consumables.th_date', 'Tanggal')) ?></th>
                        <th class="py-2.5 px-3"><?= htmlspecialchars(__t('sarpras.consumables.th_type', 'Jenis')) ?></th>
                        <th class="py-2.5 px-3"><?= htmlspecialchars(__t('sarpras.consumables.th_item_name', 'Nama Barang')) ?></th>
                        <th class="py-2.5 px-3 text-center"><?= htmlspecialchars(__t('sarpras.consumables.th_qty', 'Jumlah')) ?></th>
                        <th class="py-2.5 px-3"><?= htmlspecialchars(__t('sarpras.consumables.th_recipient', 'Penerima / Sumber')) ?></th>
                        <th class="py-2.5 px-3"><?= htmlspecialchars(__t('sarpras.consumables.th_unit_purpose', 'Unit Kerja / Keperluan')) ?></th>
                        <th class="py-2.5 px-3"><?= htmlspecialchars(__t('sarpras.consumables.th_officer', 'Petugas TU')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($recent_logs)): ?>
                        <tr><td colspan="7" class="py-4 text-center text-slate-500"><?= htmlspecialchars(__t('sarpras.consumables.history_empty', 'Belum ada riwayat transaksi barang.')) ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($recent_logs as $lg): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-2 px-3 font-mono text-[11px]"><?= date('d/m/Y', strtotime($lg['log_date'])) ?></td>
                                <td class="py-2 px-3">
                                    <?php if ($lg['type'] === 'masuk'): ?>
                                        <span class="inline-flex items-center gap-1 text-emerald-400 font-bold"><i class="fa-solid fa-circle-arrow-down text-[10px]"></i> <?= htmlspecialchars(__t('sarpras.consumables.log_in', 'Masuk')) ?></span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 text-blue-400 font-bold"><i class="fa-solid fa-circle-arrow-up text-[10px]"></i> <?= htmlspecialchars(__t('sarpras.consumables.log_out', 'Keluar')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-2 px-3 font-semibold text-white"><?= htmlspecialchars($lg['item_name']) ?></td>
                                <td class="py-2 px-3 text-center font-mono font-bold <?= $lg['type'] === 'masuk' ? 'text-emerald-400' : 'text-blue-400' ?>">
                                    <?= $lg['type'] === 'masuk' ? '+' : '-' ?><?= $lg['quantity'] ?> <?= htmlspecialchars($lg['unit']) ?>
                                </td>
                                <td class="py-2 px-3"><?= htmlspecialchars($lg['recipient_name'] ?: '-') ?></td>
                                <td class="py-2 px-3 text-slate-400"><?= htmlspecialchars($lg['recipient_unit'] ?: '-') ?> (<?= htmlspecialchars($lg['purpose'] ?: '-') ?>)</td>
                                <td class="py-2 px-3 font-mono text-[11px] text-slate-400"><?= htmlspecialchars($lg['recorder_name'] ?? 'TU') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Tambah Master ATK -->
<div id="modalAddConsumable" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-white/10">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-plus text-amber-400"></i> <?= htmlspecialchars(__t('sarpras.consumables.modal_add_title', 'Tambah Master Barang Habis Pakai / ATK')) ?>
            </h3>
            <button onclick="document.getElementById('modalAddConsumable').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_consumable">

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_code', 'Kode Barang')) ?></label>
                    <input type="text" name="item_code" placeholder="<?= htmlspecialchars(__t('sarpras.consumables.ph_code', 'Auto-generate jika kosong'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.category_label', 'Kategori Barang')) ?></label>
                    <select name="category" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                        <option value="Kertas & Map">Kertas & Map</option>
                        <option value="Tinta & Toner">Tinta & Toner</option>
                        <option value="Alat Tulis">Alat Tulis (Pen/Spidol)</option>
                        <option value="Bahan Praktik & Lab">Bahan Praktik & Lab</option>
                        <option value="Alat Kebersihan">Alat Kebersihan</option>
                        <option value="Lainnya">Lainnya</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_name', 'Nama Barang *')) ?></label>
                <input type="text" name="item_name" required placeholder="<?= htmlspecialchars(__t('sarpras.consumables.ph_name', 'Contoh: Kertas HVS A4 80gr Sinar Dunia / Spidol Snowman Boardmarker'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
            </div>

            <div class="grid grid-cols-3 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_unit', 'Satuan')) ?></label>
                    <input type="text" name="unit" value="Rim" placeholder="<?= htmlspecialchars(__t('sarpras.consumables.ph_unit', 'Rim, Box, Pcs, Botol'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_initial_stock', 'Stok Awal')) ?></label>
                    <input type="number" name="initial_stock" value="10" min="0" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_min_stock', 'Min. Stok Alert')) ?></label>
                    <input type="number" name="min_stock" value="3" min="1" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500 font-mono">
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_storage', 'Lokasi Penyimpanan')) ?></label>
                    <input type="text" name="storage_location" value="Lemari ATK Ruang TU" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_price', 'Estimasi Harga Satuan (Rp)')) ?></label>
                    <input type="number" name="unit_price" value="55000" step="1000" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500 font-mono">
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalAddConsumable').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.consumables.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-amber-600 px-5 py-2 text-xs font-bold text-slate-950 shadow-lg shadow-amber-500/20 hover:bg-amber-500 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.consumables.save_master', 'Simpan Master ATK')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Restock / Barang Masuk -->
<div id="modalStockIn" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <h3 class="text-base font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-arrow-down text-emerald-400"></i> <?= htmlspecialchars(__t('sarpras.consumables.restock_title', 'Catat Restock / Barang Masuk')) ?>
        </h3>
        <p class="text-xs text-slate-300">
            <?= htmlspecialchars(__t('sarpras.consumables.item_label', 'Barang')) ?>: <strong id="in_item_name" class="text-white"></strong>
        </p>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="stock_in">
            <input type="hidden" name="item_id" id="in_item_id">

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_qty_in', 'Jumlah Masuk *')) ?></label>
                    <input type="number" name="quantity" required min="1" value="5" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_date_in', 'Tanggal Masuk')) ?></label>
                    <input type="date" name="log_date" value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_source', 'Sumber Pengadaan / Toko')) ?></label>
                <input type="text" name="source" value="Belanja Operasional BOS" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalStockIn').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.consumables.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-emerald-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-emerald-500/20 hover:bg-emerald-500 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.consumables.save_stock_in', 'Simpan Stok Masuk')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Pengeluaran / Distribusi ATK -->
<div id="modalStockOut" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <h3 class="text-base font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-arrow-up text-blue-400"></i> <?= htmlspecialchars(__t('sarpras.consumables.modal_out_title', 'Formulir Pengeluaran / Distribusi ATK')) ?>
        </h3>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="stock_out">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_select_item', 'Pilih Barang yang Dikeluarkan *')) ?></label>
                <select name="item_id" id="out_item_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-blue-500">
                    <?php foreach ($consumables as $cs): ?>
                        <option value="<?= $cs['id'] ?>">
                            <?= htmlspecialchars($cs['item_name']) ?> (<?= htmlspecialchars(__t('sarpras.consumables.remaining', 'Sisa')) ?>: <?= $cs['current_stock'] ?> <?= htmlspecialchars($cs['unit']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_qty_out', 'Jumlah Diambil *')) ?></label>
                    <input type="number" name="quantity" required min="1" value="1" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-blue-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_date_out', 'Tanggal Keluar')) ?></label>
                    <input type="date" name="log_date" value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-blue-500">
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_recipient', 'Nama Pengambil *')) ?></label>
                    <input type="text" name="recipient_name" required placeholder="<?= htmlspecialchars(__t('sarpras.consumables.ph_recipient', 'Nama guru / staf'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-blue-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_unit_room', 'Unit Kerja / Ruangan')) ?></label>
                    <select name="recipient_unit" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-blue-500">
                        <option value="Ruang Guru">Ruang Guru</option>
                        <option value="Ruang Tata Usaha">Ruang Tata Usaha</option>
                        <option value="Laboratorium Komputer">Laboratorium Komputer</option>
                        <option value="Laboratorium IPA">Laboratorium IPA</option>
                        <option value="Perpustakaan">Perpustakaan</option>
                        <option value="Ruang Kelas / KBM">Ruang Kelas / KBM</option>
                        <option value="UKS / BK">UKS / BK</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('sarpras.consumables.form_purpose', 'Keperluan / Catatan')) ?></label>
                <input type="text" name="purpose" placeholder="<?= htmlspecialchars(__t('sarpras.consumables.ph_purpose', 'Contoh: Penggandaan soal asesmen / administrasi raport'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-blue-500">
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalStockOut').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.consumables.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/20 hover:bg-blue-500 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.consumables.save_stock_out', 'Catat Pengeluaran')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openStockInModal(id, name, unit) {
    document.getElementById('in_item_id').value = id;
    document.getElementById('in_item_name').innerText = name + ' (' + unit + ')';
    document.getElementById('modalStockIn').classList.remove('hidden');
}

function openStockOutModal(id, name, stock, unit) {
    document.getElementById('out_item_id').value = id;
    document.getElementById('modalStockOut').classList.remove('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

