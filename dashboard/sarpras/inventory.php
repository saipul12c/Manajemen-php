<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

// Hak akses: Staf TU, Administrator, dan Guru
$is_staff = in_array($user_role, ['staf', 'administrator'], true);
if (!in_array($user_role, ['staf', 'administrator', 'guru'], true)) {
    header("Location: ../index.php?error=unauthorized");
    exit;
}

$message = "";
$message_type = "";

// -------------------------------------------------------------
// 1. TAMBAH BARANG INVENTARIS BARU
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_item') {
    if (!$is_staff) {
        $message = __t('sarpras.inventory.err_add_forbidden', 'Akses ditolak. Hanya Staf/Administrator yang dapat menambah inventaris.');
        $message_type = "error";
    } elseif (!validateCsrfToken()) {
        $message = __t('sarpras.inventory.err_csrf_retry', 'Token keamanan tidak valid. Silakan coba lagi.');
        $message_type = "error";
    } else {
        $item_name       = trim($_POST['item_name'] ?? '');
        $category        = trim($_POST['category'] ?? 'Elektronik');
        $room_location   = trim($_POST['room_location'] ?? 'Ruang Tata Usaha');
        $condition_status= $_POST['condition_status'] ?? 'baik';
        $quantity        = max(1, (int)($_POST['quantity'] ?? 1));
        $unit            = trim($_POST['unit'] ?? 'Unit');
        $funding_source  = trim($_POST['funding_source'] ?? 'BOS');
        $purchase_year   = (int)($_POST['purchase_year'] ?? date('Y'));
        $purchase_cost   = (float)str_replace(['.', ','], ['', '.'], $_POST['purchase_cost'] ?? 0);
        $notes           = trim($_POST['notes'] ?? '');

        // Generate Item Code unik jika tidak diisi
        $custom_code = trim($_POST['item_code'] ?? '');
        if ($custom_code === '') {
            $prefix_map = [
                'Elektronik' => 'ELK',
                'Mebel & Perabot' => 'MEB',
                'Alat Peraga & Media' => 'APM',
                'Perlengkapan Kantor' => 'ATK',
                'Kendaraan & Mesin' => 'KND'
            ];
            $pfx = $prefix_map[$category] ?? 'INV';
            $next_id = (int)$pdo->query("SELECT MAX(id) FROM inventory_items")->fetchColumn() + 1;
            $item_code = "INV-" . $pfx . "-" . date('Y') . "-" . sprintf('%04d', $next_id);
        } else {
            $item_code = $custom_code;
        }

        if ($item_name === '') {
            $message = __t('sarpras.inventory.err_name_required', 'Nama barang inventaris wajib diisi.');
            $message_type = "error";
        } else {
            // Cek duplikasi kode
            $chk = $pdo->prepare("SELECT id FROM inventory_items WHERE item_code = ?");
            $chk->execute([$item_code]);
            if ($chk->fetch()) {
                $message = __tf('sarpras.inventory.err_duplicate_code', ['code' => $item_code], "Kode barang ':code' sudah terdaftar dalam sistem inventaris.");
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO inventory_items 
                    (item_code, item_name, category, room_location, condition_status, quantity, unit, funding_source, purchase_year, purchase_cost, notes, recorded_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$item_code, $item_name, $category, $room_location, $condition_status, $quantity, $unit, $funding_source, $purchase_year, $purchase_cost, $notes, $user_id]);
                
                logActivity($pdo, 'ADD_INVENTORY', "Menambahkan aset baru: $item_name ($item_code) di $room_location");
                $message = __tf('sarpras.inventory.msg_added', ['code' => $item_code], 'Barang inventaris baru (:code) berhasil ditambahkan ke buku aset sekolah.');
                $message_type = "success";
            }
        }
    }
}

// -------------------------------------------------------------
// 2. PERBARUI / EDIT BARANG INVENTARIS
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_item') {
    if (!$is_staff) {
        $message = __t('sarpras.inventory.err_edit_forbidden', 'Akses ditolak. Hanya Staf/Administrator yang dapat mengubah inventaris.');
        $message_type = "error";
    } elseif (!validateCsrfToken()) {
        $message = __t('sarpras.inventory.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $edit_id         = (int)($_POST['edit_id'] ?? 0);
        $item_name       = trim($_POST['item_name'] ?? '');
        $category        = trim($_POST['category'] ?? 'Elektronik');
        $room_location   = trim($_POST['room_location'] ?? 'Ruang Tata Usaha');
        $condition_status= $_POST['condition_status'] ?? 'baik';
        $quantity        = max(1, (int)($_POST['quantity'] ?? 1));
        $unit            = trim($_POST['unit'] ?? 'Unit');
        $funding_source  = trim($_POST['funding_source'] ?? 'BOS');
        $purchase_year   = (int)($_POST['purchase_year'] ?? date('Y'));
        $purchase_cost   = (float)str_replace(['.', ','], ['', '.'], $_POST['purchase_cost'] ?? 0);
        $notes           = trim($_POST['notes'] ?? '');

        if ($edit_id > 0 && $item_name !== '') {
            $stmt = $pdo->prepare("
                UPDATE inventory_items 
                SET item_name = ?, category = ?, room_location = ?, condition_status = ?, quantity = ?, unit = ?, 
                    funding_source = ?, purchase_year = ?, purchase_cost = ?, notes = ?
                WHERE id = ?
            ");
            $stmt->execute([$item_name, $category, $room_location, $condition_status, $quantity, $unit, $funding_source, $purchase_year, $purchase_cost, $notes, $edit_id]);
            
            logActivity($pdo, 'UPDATE_INVENTORY', "Memperbarui data aset #$edit_id ($item_name)");
            $message = __t('sarpras.inventory.msg_updated', 'Data inventaris barang berhasil diperbarui.');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 3. CATAT PEMINJAMAN SARANA & PRASARANA
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'loan_item') {
    if (!validateCsrfToken()) {
        $message = __t('sarpras.inventory.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $item_id              = (int)($_POST['item_id'] ?? 0);
        $borrower_name        = trim($_POST['borrower_name'] ?? '');
        $borrower_role        = trim($_POST['borrower_role'] ?? 'guru');
        $borrower_phone       = trim($_POST['borrower_phone'] ?? '');
        $borrow_date          = !empty($_POST['borrow_date']) ? $_POST['borrow_date'] : date('Y-m-d');
        $expected_return_date = !empty($_POST['expected_return_date']) ? $_POST['expected_return_date'] : date('Y-m-d', strtotime('+3 days'));
        $purpose              = trim($_POST['purpose'] ?? '');

        if ($item_id <= 0 || $borrower_name === '' || $purpose === '') {
            $message = __t('sarpras.inventory.err_loan_required', 'Lengkapi barang, nama peminjam, dan tujuan peminjaman sarana.');
            $message_type = "error";
        } else {
            // Deteksi Bentrok Jadwal Peminjaman (Conflict Detector)
            $stmt_clash = $pdo->prepare("
                SELECT id, borrower_name, borrow_date, expected_return_date 
                FROM inventory_loans 
                WHERE item_id = ? AND status = 'dipinjam' 
                  AND NOT (expected_return_date < ? OR borrow_date > ?)
                LIMIT 1
            ");
            $stmt_clash->execute([$item_id, $borrow_date, $expected_return_date]);
            $clash = $stmt_clash->fetch();

            if ($clash) {
                $clash_start = date('d/m/Y', strtotime($clash['borrow_date']));
                $clash_end = date('d/m/Y', strtotime($clash['expected_return_date']));
                $message = __tf('sarpras.inventory.err_loan_clash', ['borrower' => $clash['borrower_name'], 'start' => $clash_start, 'end' => $clash_end], 'Jadwal Bentrok! Fasilitas/alat ini sudah dipinjam oleh :borrower pada periode :start s/d :end. Silakan pilih tanggal lain.');
                $message_type = "error";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO inventory_loans 
                    (item_id, borrower_name, borrower_role, borrower_phone, borrow_date, expected_return_date, status, purpose, recorded_by)
                    VALUES (?, ?, ?, ?, ?, ?, 'dipinjam', ?, ?)
                ");
                $stmt->execute([$item_id, $borrower_name, $borrower_role, $borrower_phone, $borrow_date, $expected_return_date, $purpose, $user_id]);
                $loan_id = (int)$pdo->lastInsertId();

                // Integrasi Otomatis ke Kalender Akademik & Agenda Kegiatan Sekolah
                try {
                    $stmt_it = $pdo->prepare("SELECT item_name, room_location FROM inventory_items WHERE id = ?");
                    $stmt_it->execute([$item_id]);
                    $it_info = $stmt_it->fetch();
                    $it_name = $it_info['item_name'] ?? 'Sarana Sekolah';
                    $it_loc  = $it_info['room_location'] ?? 'Lingkungan Sekolah';

                    $cal_title = "[Sarpras] " . $it_name . " (" . $borrower_name . ")";
                    $cal_desc  = "Peminjaman fasilitas/alat oleh {$borrower_name} ({$borrower_role}). Tujuan: {$purpose}. Kontak: " . ($borrower_phone ?: '-');
                    
                    $stmt_cal = $pdo->prepare("
                        INSERT INTO calendar_events (title, description, event_date, end_date, category, color, facility_location, created_by)
                        VALUES (?, ?, ?, ?, 'kegiatan', '#8b5cf6', ?, ?)
                    ");
                    $stmt_cal->execute([$cal_title, $cal_desc, $borrow_date, $expected_return_date, $it_loc, $user_id]);
                } catch (Exception $e_cal) {
                    // Fallback jika terjadi kendala pada insert kalender
                }

                logActivity($pdo, 'LOAN_INVENTORY', "Mencatat peminjaman aset item #$item_id ($it_name) oleh $borrower_name - terintegrasi ke Kalender");
                $message = __t('sarpras.inventory.msg_loan_created', 'Peminjaman sarana berhasil dicatat dan otomatis terjadwal di Kalender Sekolah!');
                $message_type = "success";
            }
        }
    }
}

// -------------------------------------------------------------
// 4. KEMBALIKAN BARANG PINJAMAN
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'return_loan') {
    if (!$is_staff) {
        $message = __t('sarpras.inventory.err_return_forbidden', 'Akses ditolak. Hanya Staf/Administrator yang dapat mengonfirmasi pengembalian inventaris.');
        $message_type = "error";
    } elseif (!validateCsrfToken()) {
        $message = __t('sarpras.inventory.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $loan_id      = (int)($_POST['loan_id'] ?? 0);
        $return_notes = trim($_POST['return_notes'] ?? 'Dikembalikan dalam kondisi baik dan lengkap.');

        if ($loan_id > 0) {
            $stmt = $pdo->prepare("
                UPDATE inventory_loans 
                SET status = 'kembali', actual_return_date = CURRENT_DATE(), notes = ? 
                WHERE id = ?
            ");
            $stmt->execute([$return_notes, $loan_id]);

            logActivity($pdo, 'RETURN_INVENTORY', "Pengembalian peminjaman aset loan #$loan_id");
            $message = __t('sarpras.inventory.msg_returned', 'Pengembalian sarana/alat berhasil dikonfirmasi.');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 5. HAPUS BARANG DARI BUKU INVENTARIS
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_item') {
    if (!$is_staff) {
        $message = __t('sarpras.inventory.err_delete_forbidden', 'Akses ditolak. Hanya Staf/Administrator yang dapat menghapus inventaris.');
        $message_type = "error";
    } elseif (!validateCsrfToken()) {
        $message = __t('sarpras.inventory.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $delete_id = (int)($_POST['delete_id'] ?? 0);
        if ($delete_id > 0) {
            $stmt = $pdo->prepare("DELETE FROM inventory_items WHERE id = ?");
            $stmt->execute([$delete_id]);
            logActivity($pdo, 'DELETE_INVENTORY', "Menghapus aset inventaris #$delete_id");
            $message = __t('sarpras.inventory.msg_deleted', 'Barang telah dihapus dari buku inventaris.');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 6. AJUKAN ANGGARAN PEMELIHARAAN / PENGADAAN KE BKU KEUANGAN
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'propose_maintenance_expense' && $is_staff) {
    if (!validateCsrfToken()) {
        $message = __t('sarpras.inventory.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $item_id   = (int)($_POST['item_id'] ?? 0);
        $amount    = (float)str_replace(['.', ','], ['', '.'], $_POST['amount'] ?? 0);
        $title     = trim($_POST['title'] ?? '');
        $category  = trim($_POST['category'] ?? 'Pemeliharaan & Kebersihan');
        $recipient = trim($_POST['recipient'] ?? 'Rekanan Servis / Vendor');
        $notes     = trim($_POST['notes'] ?? '');

        $stmt_item = $pdo->prepare("SELECT * FROM inventory_items WHERE id = ?");
        $stmt_item->execute([$item_id]);
        $item = $stmt_item->fetch();

        if (!$item || $amount <= 0 || empty($title)) {
            $message = __t('sarpras.inventory.err_propose_required', 'Lengkapi data pengajuan anggaran (judul dan estimasi biaya harus valid).');
            $message_type = "error";
        } else {
            try {
                $bkk_no = recordExpenseFromSarprasRepair($pdo, $item_id, $amount, $notes, $user_id, $title, $category, $recipient);

                // Catat riwayat pengajuan pada notes aset sarpras
                $up_notes = ($item['notes'] ? $item['notes'] . " | " : "") . "[Diajukan ke BKU: $bkk_no sebesar Rp " . number_format($amount, 0, ',', '.') . "]";
                $stmt_up_item = $pdo->prepare("UPDATE inventory_items SET notes = ? WHERE id = ?");
                $stmt_up_item->execute([$up_notes, $item_id]);

                $message = __tf('sarpras.inventory.msg_proposed', ['code' => $bkk_no], 'Pengajuan anggaran pemeliharaan sarpras (:code) berhasil dikirimkan ke Buku Kas Umum (BKU)!');
                $message_type = "success";
            } catch (Exception $e_sar) {
                $message = __t('sarpras.inventory.err_propose_failed', 'Gagal mengajukan anggaran: ') . $e_sar->getMessage();
                $message_type = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// FILTER & QUERY KATALOG INVENTARIS
// -------------------------------------------------------------
$search     = trim($_GET['search'] ?? '');
$filter_room= trim($_GET['room'] ?? '');
$filter_cond= trim($_GET['condition'] ?? '');
$filter_cat = trim($_GET['cat'] ?? '');
$active_tab = trim($_GET['tab'] ?? 'inventory'); // 'inventory' or 'loans'

// Master Ruangan Sekolah
$rooms_list = [
    'Ruang Tata Usaha',
    'Ruang Kepala Sekolah',
    'Ruang Dewan Guru',
    'Ruang Bimbingan Konseling (BK)',
    'Ruang Lab Komputer 1',
    'Ruang Lab Komputer 2',
    'Ruang Lab IPA / Biologi',
    'Ruang Lab Kimia & Fisika',
    'Perpustakaan Utama',
    'Ruang UKS',
    'Aula Graha Utama',
    'Ruang OSIS & Ekstrakurikuler',
    'Ruang Kelas X-A',
    'Ruang Kelas X-B',
    'Ruang Kelas XI-IPA',
    'Ruang Kelas XI-IPS',
    'Ruang Kelas XII-IPA',
    'Gudang Sarpras & Olahraga'
];

$categories_list = [
    'Elektronik',
    'Mebel & Perabot',
    'Alat Peraga & Media',
    'Perlengkapan Kantor',
    'Kendaraan & Mesin',
    'Peralatan Olahraga',
    'Buku & Referensi'
];

// Query Barang
$sql_inv = "SELECT i.*, u.name as recorder_name FROM inventory_items i LEFT JOIN users u ON i.recorded_by = u.id WHERE 1=1";
$params_inv = [];

if ($search !== '') {
    $sql_inv .= " AND (i.item_code LIKE ? OR i.item_name LIKE ? OR i.room_location LIKE ? OR i.notes LIKE ?)";
    $params_inv[] = "%$search%";
    $params_inv[] = "%$search%";
    $params_inv[] = "%$search%";
    $params_inv[] = "%$search%";
}
if ($filter_room !== '') {
    $sql_inv .= " AND i.room_location = ?";
    $params_inv[] = $filter_room;
}
if ($filter_cond !== '') {
    $sql_inv .= " AND i.condition_status = ?";
    $params_inv[] = $filter_cond;
}
if ($filter_cat !== '') {
    $sql_inv .= " AND i.category = ?";
    $params_inv[] = $filter_cat;
}
$sql_inv .= " ORDER BY i.id DESC";

$stmt_inv = $pdo->prepare($sql_inv);
$stmt_inv->execute($params_inv);
$inventory_items = $stmt_inv->fetchAll();

// Query Riwayat Peminjaman
$sql_loans = "
    SELECT l.*, i.item_code, i.item_name, i.room_location, u.name as staff_name
    FROM inventory_loans l
    JOIN inventory_items i ON l.item_id = i.id
    LEFT JOIN users u ON l.recorded_by = u.id
    ORDER BY l.id DESC
";
$loans_list = $pdo->query($sql_loans)->fetchAll();

// Ringkasan Statistik Aset
$stat_total_items = (int)$pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM inventory_items")->fetchColumn();
$stat_good_items  = (int)$pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM inventory_items WHERE condition_status = 'baik'")->fetchColumn();
$stat_damaged_lt  = (int)$pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM inventory_items WHERE condition_status = 'rusak_ringan'")->fetchColumn();
$stat_damaged_hv  = (int)$pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM inventory_items WHERE condition_status = 'rusak_berat'")->fetchColumn();
$stat_total_asset = (float)$pdo->query("SELECT COALESCE(SUM(purchase_cost * quantity), 0) FROM inventory_items")->fetchColumn();
$stat_active_loans= (int)$pdo->query("SELECT COUNT(*) FROM inventory_loans WHERE status = 'dipinjam'")->fetchColumn();

$school_info = getSchoolSettings($pdo);
$page_title = __t('sarpras.inventory.title', 'Inventaris Sarana & Prasarana (Sarpras)');
require_once __DIR__ . "/../includes/header.php";
?>

<!-- Header Halaman -->
<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
            <span class="text-amber-400"><i class="fa-solid fa-boxes-stacked"></i></span> <?= htmlspecialchars(__t('sarpras.inventory.heading', 'Inventaris Sarana & Prasarana')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= htmlspecialchars(__t('sarpras.inventory.subtitle', 'Pencatatan aset sekolah, pemetaan per ruangan, monitoring kondisi barang, dan sirkulasi peminjaman alat penunjang KBM.')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <?php if ($is_staff): ?>
            <a href="inventory_labels.php" 
               class="inline-flex items-center gap-2 rounded-xl bg-purple-600 hover:bg-purple-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-purple-500/20 transition">
                <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('sarpras.inventory.print_qr', 'Cetak Label QR Aset')) ?>
            </a>
            <button onclick="document.getElementById('modalSelectKIR').classList.remove('hidden')" 
               class="inline-flex items-center gap-2 rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-teal-500/20 transition cursor-pointer" title="<?= htmlspecialchars(__t('sarpras.inventory.print_kir_title_attr', 'Cetak Kartu Inventaris Ruangan (KIR) resmi'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-clipboard-list"></i> <?= htmlspecialchars(__t('sarpras.inventory.print_kir', 'Cetak KIR Ruangan')) ?>
            </button>
            <button onclick="document.getElementById('modalAddItem').classList.remove('hidden')" 
                    class="inline-flex items-center gap-2 rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-amber-500/20 transition cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('sarpras.inventory.add_asset', 'Tambah Aset Barang')) ?>
            </button>
        <?php endif; ?>
        <button onclick="document.getElementById('modalLoanItem').classList.remove('hidden')" 
                class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
            <i class="fa-solid fa-hand-holding-hand"></i> <?= $is_staff ? htmlspecialchars(__t('sarpras.inventory.record_loan', 'Catat Peminjaman')) : htmlspecialchars(__t('sarpras.inventory.request_loan', 'Ajukan Peminjaman Sarpras')) ?>
        </button>
        <button onclick="window.print()" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-sm font-semibold text-slate-300 transition cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('sarpras.inventory.print_report', 'Cetak Laporan')) ?>
        </button>
    </div>
</div>

<!-- Alert Notifikasi -->
<?php if ($message !== ''): ?>
    <div class="mb-6 flex items-center gap-3 rounded-2xl border p-4 <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
        <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-lg"></i>
        <div class="flex-1 text-sm font-medium"><?= htmlspecialchars($message) ?></div>
        <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<!-- Kartu Metrik Ringkasan Aset -->
<div class="mb-8 grid grid-cols-2 lg:grid-cols-5 gap-4">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('sarpras.inventory.kpi_total', 'Total Unit Aset')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400"><i class="fa-solid fa-cubes text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stat_total_items) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('sarpras.inventory.kpi_total_hint', 'Unit terdata resmi')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-emerald-400"><?= htmlspecialchars(__t('sarpras.inventory.kpi_good', 'Kondisi Baik')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400"><i class="fa-solid fa-circle-check text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stat_good_items) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('sarpras.inventory.kpi_good_hint', 'Siap & layak guna')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-amber-400"><?= htmlspecialchars(__t('sarpras.inventory.kpi_light_damage', 'Rusak Ringan')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400"><i class="fa-solid fa-wrench text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stat_damaged_lt) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('sarpras.inventory.kpi_light_hint', 'Perlu perbaikan/servis')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-rose-400"><?= htmlspecialchars(__t('sarpras.inventory.kpi_heavy_damage', 'Rusak Berat')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-rose-500/20 text-rose-400"><i class="fa-solid fa-ban text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stat_damaged_hv) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('sarpras.inventory.kpi_heavy_hint', 'Usulan penghapusan')) ?></span>
    </div>

    <div class="col-span-2 lg:col-span-1 rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-cyan-400"><?= htmlspecialchars(__t('sarpras.inventory.kpi_value', 'Estimasi Nilai Aset')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-cyan-500/20 text-cyan-400"><i class="fa-solid fa-coins text-xs"></i></span>
        </div>
        <p class="text-xl font-black text-white mt-2">Rp <?= number_format($stat_total_asset, 0, ',', '.') ?></p>
        <span class="text-[11px] text-slate-500"><?= $stat_active_loans ?> <?= htmlspecialchars(__t('sarpras.inventory.kpi_on_loan', 'unit sedang dipinjam')) ?></span>
    </div>
</div>

<!-- Tab Navigasi -->
<div class="mb-6 flex border-b border-white/10">
    <a href="?tab=inventory" class="px-6 py-3 text-sm font-semibold border-b-2 transition flex items-center gap-2 <?= $active_tab !== 'loans' ? 'border-amber-500 text-amber-400' : 'border-transparent text-slate-400 hover:text-white' ?>">
        <i class="fa-solid fa-table-list"></i> <?= htmlspecialchars(__t('sarpras.inventory.tab_inventory', 'Buku Inventaris Barang')) ?> (<?= count($inventory_items) ?>)
    </a>
    <a href="?tab=loans" class="px-6 py-3 text-sm font-semibold border-b-2 transition flex items-center gap-2 <?= $active_tab === 'loans' ? 'border-blue-500 text-blue-400' : 'border-transparent text-slate-400 hover:text-white' ?>">
        <i class="fa-solid fa-hand-holding-hand"></i> <?= htmlspecialchars(__t('sarpras.inventory.tab_loans', 'Sirkulasi Peminjaman Sarpras')) ?> (<?= count($loans_list) ?>)
        <?php if ($stat_active_loans > 0): ?>
            <span class="px-2 py-0.5 rounded-full bg-blue-500/20 text-blue-400 text-xs font-bold"><?= $stat_active_loans ?></span>
        <?php endif; ?>
    </a>
</div>

<?php if ($active_tab !== 'loans'): ?>

    <!-- Filter & Pencarian Inventaris -->
    <div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-col md:flex-row gap-3">
            <input type="hidden" name="tab" value="inventory">
            
            <div class="flex-1">
                <input 
                    type="text" 
                    name="search" 
                    value="<?= htmlspecialchars($search) ?>" 
                    placeholder="<?= htmlspecialchars(__t('sarpras.inventory.search_placeholder', 'Cari kode inventaris, nama barang, merk, atau ruangan...'), ENT_QUOTES, 'UTF-8') ?>" 
                    class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white placeholder-slate-500 outline-none focus:border-amber-500"
                >
            </div>

            <div class="md:w-52">
                <select name="room" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                    <option value=""><?= htmlspecialchars(__t('sarpras.inventory.all_rooms', 'Semua Lokasi Ruangan')) ?></option>
                    <?php foreach ($rooms_list as $rm): ?>
                        <option value="<?= $rm ?>" <?= $filter_room === $rm ? 'selected' : '' ?>><?= $rm ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="md:w-44">
                <select name="condition" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                    <option value=""><?= htmlspecialchars(__t('sarpras.inventory.all_conditions', 'Semua Kondisi')) ?></option>
                    <option value="baik" <?= $filter_cond === 'baik' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.inventory.condition_good_filter', 'Baik (Layak)')) ?></option>
                    <option value="rusak_ringan" <?= $filter_cond === 'rusak_ringan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.inventory.condition_light_filter', 'Rusak Ringan')) ?></option>
                    <option value="rusak_berat" <?= $filter_cond === 'rusak_berat' ? 'selected' : '' ?>><?= htmlspecialchars(__t('sarpras.inventory.condition_heavy_filter', 'Rusak Berat')) ?></option>
                </select>
            </div>

            <div class="flex gap-2">
                <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer">
                    <i class="fa-solid fa-magnifying-glass text-xs"></i> <?= htmlspecialchars(__t('sarpras.inventory.filter', 'Filter')) ?>
                </button>
                <?php if ($search !== '' || $filter_room !== '' || $filter_cond !== '' || $filter_cat !== ''): ?>
                    <a href="inventory.php?tab=inventory" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-sm font-semibold text-slate-400 transition">
                        <?= htmlspecialchars(__t('sarpras.inventory.reset', 'Reset')) ?>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Tabel Daftar Barang Inventaris -->
    <div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_code_name', 'Kode & Nama Barang')) ?></th>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_category_source', 'Kategori & Sumber')) ?></th>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_room', 'Ruangan Penempatan')) ?></th>
                        <th class="px-4 py-4 font-semibold text-center"><?= htmlspecialchars(__t('sarpras.inventory.th_qty', 'Jumlah')) ?></th>
                        <th class="px-4 py-4 font-semibold text-center"><?= htmlspecialchars(__t('sarpras.inventory.th_condition', 'Kondisi')) ?></th>
                        <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('sarpras.inventory.th_value', 'Nilai / Biaya')) ?></th>
                        <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('sarpras.inventory.th_action', 'Aksi')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($inventory_items)): ?>
                        <tr>
                            <td colspan="7" class="py-12 text-center text-slate-400 text-sm">
                                <?= htmlspecialchars(__t('sarpras.inventory.empty', 'Belum ada aset barang yang sesuai dengan filter atau pencarian Anda.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($inventory_items as $item): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-3">
                                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-500/10 text-amber-400 border border-amber-500/20 shrink-0 font-bold">
                                            <i class="fa-solid fa-box text-sm"></i>
                                        </div>
                                        <div>
                                            <p class="font-bold text-white"><?= htmlspecialchars($item['item_name']) ?></p>
                                            <span class="font-mono text-xs text-amber-400/90 font-semibold"><?= htmlspecialchars($item['item_code']) ?></span>
                                            <?php if (!empty($item['notes'])): ?>
                                                <p class="text-[11px] text-slate-400 mt-0.5 line-clamp-1 italic"><?= htmlspecialchars($item['notes']) ?></p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>

                                <td class="px-6 py-4">
                                    <span class="inline-block px-2.5 py-0.5 rounded-lg bg-slate-800 text-slate-300 text-xs font-semibold mb-1">
                                        <?= htmlspecialchars($item['category']) ?>
                                    </span>
                                    <div class="text-[11px] text-slate-400">
                                        <?= htmlspecialchars(__t('sarpras.inventory.source', 'Sumber')) ?>: <span class="text-slate-200"><?= htmlspecialchars($item['funding_source'] ?: 'BOS') ?></span> (<?= $item['purchase_year'] ?: '-' ?>)
                                    </div>
                                </td>

                                <td class="px-6 py-4">
                                    <div class="flex items-center gap-1.5 text-slate-200 font-medium">
                                        <i class="fa-solid fa-location-dot text-slate-400 text-xs"></i>
                                        <span><?= htmlspecialchars($item['room_location']) ?></span>
                                    </div>
                                </td>

                                <td class="px-4 py-4 text-center font-bold text-white">
                                    <?= number_format($item['quantity']) ?> <span class="text-xs text-slate-400 font-normal"><?= htmlspecialchars($item['unit']) ?></span>
                                </td>

                                <td class="px-4 py-4 text-center">
                                    <?php if ($item['condition_status'] === 'baik'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-xs font-semibold text-emerald-400">
                                            <i class="fa-solid fa-circle-check text-[10px]"></i> <?= htmlspecialchars(__t('sarpras.inventory.badge_good', 'Baik')) ?>
                                        </span>
                                    <?php elseif ($item['condition_status'] === 'rusak_ringan'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border border-amber-500/30 bg-amber-500/10 px-3 py-1 text-xs font-semibold text-amber-400">
                                            <i class="fa-solid fa-triangle-exclamation text-[10px]"></i> <?= htmlspecialchars(__t('sarpras.inventory.badge_light', 'Rusak Ringan')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border border-rose-500/30 bg-rose-500/10 px-3 py-1 text-xs font-semibold text-rose-400">
                                            <i class="fa-solid fa-circle-xmark text-[10px]"></i> <?= htmlspecialchars(__t('sarpras.inventory.badge_heavy', 'Rusak Berat')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td class="px-6 py-4 text-right font-mono text-slate-200 font-semibold">
                                    Rp <?= number_format($item['purchase_cost'], 0, ',', '.') ?>
                                </td>

                                <td class="px-6 py-4 text-right">
                                    <div class="flex items-center justify-end gap-2">
                                        <?php if ($is_staff): ?>
                                            <a href="inventory_labels.php?item_id=<?= $item['id'] ?>" 
                                               class="rounded-xl border border-purple-500/25 bg-purple-500/10 hover:bg-purple-500/25 px-2.5 py-1.5 text-xs font-semibold text-purple-300 transition flex items-center gap-1"
                                               title="<?= htmlspecialchars(__t('sarpras.inventory.label_btn_title', 'Cetak Stiker Label QR Aset Ini'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-qrcode"></i> <span class="hidden xl:inline"><?= htmlspecialchars(__t('sarpras.inventory.label_btn', 'Label')) ?></span>
                                            </a>
                                            <button 
                                                type="button"
                                                onclick='openProposeModal(<?= htmlspecialchars(json_encode($item), ENT_QUOTES) ?>)'
                                                class="rounded-xl border border-blue-500/25 bg-blue-500/10 hover:bg-blue-500/25 px-2.5 py-1.5 text-xs font-semibold text-blue-400 transition cursor-pointer flex items-center gap-1"
                                                title="<?= htmlspecialchars(__t('sarpras.inventory.budget_btn_title', 'Ajukan Anggaran Pemeliharaan / Pengadaan ke Buku Kas Umum (BKU)'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-file-invoice-dollar"></i> <span class="hidden xl:inline"><?= htmlspecialchars(__t('sarpras.inventory.budget_btn', 'Anggaran BKU')) ?></span>
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($is_staff): ?>
                                        <button 
                                            onclick='openEditItemModal(<?= htmlspecialchars(json_encode($item), ENT_QUOTES, "UTF-8") ?>)'
                                            class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-amber-400 transition cursor-pointer"
                                            title="<?= htmlspecialchars(__t('sarpras.inventory.edit_btn_title', 'Edit Aset'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-pen-to-square"></i>
                                        </button>

                                        <form method="POST" onsubmit="return confirm('<?= htmlspecialchars(__tf('sarpras.inventory.confirm_delete', ['name' => $item['item_name']], 'Apakah Anda yakin ingin menghapus barang aset :name dari buku inventaris?'), ENT_QUOTES) ?>');" class="inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_item">
                                            <input type="hidden" name="delete_id" value="<?= $item['id'] ?>">
                                            <button type="submit" class="rounded-xl border border-rose-500/20 bg-rose-500/10 hover:bg-rose-500/20 px-3 py-1.5 text-xs font-semibold text-rose-400 transition cursor-pointer" title="<?= htmlspecialchars(__t('sarpras.inventory.delete_btn_title', 'Hapus Aset'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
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

<?php else: ?>

    <!-- Sirkulasi Peminjaman Sarpras -->
    <div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur">
        <div class="p-6 border-b border-white/10 flex items-center justify-between">
            <h3 class="font-bold text-white text-lg flex items-center gap-2">
                <i class="fa-solid fa-hand-holding-hand text-blue-400"></i> <?= htmlspecialchars(__t('sarpras.inventory.loans_history_title', 'Riwayat Sirkulasi Peminjaman Peralatan / Fasilitas')) ?>
            </h3>
            <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('sarpras.inventory.total', 'Total')) ?> <?= count($loans_list) ?> <?= htmlspecialchars(__t('sarpras.inventory.transaction_records', 'catatan transaksi')) ?></span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_loaned_item', 'Barang yang Dipinjam')) ?></th>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_borrower', 'Peminjam & Kontak')) ?></th>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_loan_dates', 'Tgl Pinjam / Batas')) ?></th>
                        <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.th_purpose', 'Keperluan & Kegiatan')) ?></th>
                        <th class="px-4 py-4 font-semibold text-center"><?= htmlspecialchars(__t('sarpras.inventory.th_status', 'Status')) ?></th>
                        <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('sarpras.inventory.th_action', 'Aksi')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($loans_list)): ?>
                        <tr>
                            <td colspan="6" class="py-12 text-center text-slate-400 text-sm">
                                <?= htmlspecialchars(__t('sarpras.inventory.loans_empty', 'Belum ada transaksi peminjaman sarana dan fasilitas.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($loans_list as $ln): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="px-6 py-4">
                                    <p class="font-bold text-white"><?= htmlspecialchars($ln['item_name']) ?></p>
                                    <span class="font-mono text-xs text-amber-400"><?= htmlspecialchars($ln['item_code']) ?></span>
                                    <p class="text-[11px] text-slate-400 mt-0.5"><i class="fa-solid fa-location-dot text-slate-500 mr-1"></i><?= htmlspecialchars($ln['room_location']) ?></p>
                                </td>

                                <td class="px-6 py-4">
                                    <p class="font-semibold text-white"><?= htmlspecialchars($ln['borrower_name']) ?></p>
                                    <span class="inline-block px-2 py-0.5 rounded text-[11px] font-semibold bg-blue-500/10 text-blue-400 uppercase">
                                        <?= htmlspecialchars($ln['borrower_role']) ?>
                                    </span>
                                    <?php if (!empty($ln['borrower_phone'])): ?>
                                        <span class="text-xs text-slate-400 block mt-0.5"><i class="fa-brands fa-whatsapp text-emerald-400 mr-1"></i><?= htmlspecialchars($ln['borrower_phone']) ?></span>
                                    <?php endif; ?>
                                </td>

                                <td class="px-6 py-4">
                                    <div class="text-xs">
                                        <p class="text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.borrow_date', 'Pinjam')) ?>: <span class="font-semibold text-white"><?= date('d/m/Y', strtotime($ln['borrow_date'])) ?></span></p>
                                        <p class="text-slate-400"><?= htmlspecialchars(__t('sarpras.inventory.due_date', 'Batas')) ?>: <span class="font-semibold <?= (strtotime($ln['expected_return_date']) < time() && $ln['status'] === 'dipinjam') ? 'text-rose-400' : 'text-slate-300' ?>"><?= date('d/m/Y', strtotime($ln['expected_return_date'])) ?></span></p>
                                        <?php if ($ln['actual_return_date']): ?>
                                            <p class="text-emerald-400 text-[11px] mt-0.5 font-semibold"><?= htmlspecialchars(__t('sarpras.inventory.return_date', 'Kembali')) ?>: <?= date('d/m/Y', strtotime($ln['actual_return_date'])) ?></p>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <td class="px-6 py-4">
                                    <p class="text-xs text-slate-200"><?= htmlspecialchars($ln['purpose']) ?></p>
                                    <?php if (!empty($ln['notes'])): ?>
                                        <p class="text-[11px] text-slate-400 italic mt-1"><?= htmlspecialchars(__t('sarpras.inventory.notes_label', 'Catatan')) ?>: <?= htmlspecialchars($ln['notes']) ?></p>
                                    <?php endif; ?>
                                </td>

                                <td class="px-4 py-4 text-center">
                                    <?php if ($ln['status'] === 'dipinjam'): ?>
                                        <?php $is_overdue = (strtotime($ln['expected_return_date']) < strtotime(date('Y-m-d'))); ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border <?= $is_overdue ? 'border-rose-500/30 bg-rose-500/10 text-rose-400' : 'border-blue-500/30 bg-blue-500/10 text-blue-400' ?> px-3 py-1 text-xs font-semibold">
                                            <i class="fa-solid <?= $is_overdue ? 'fa-clock text-rose-400' : 'fa-hourglass-half' ?> text-[10px]"></i>
                                            <?= $is_overdue ? htmlspecialchars(__t('sarpras.inventory.overdue', 'Jatuh Tempo')) : htmlspecialchars(__t('sarpras.inventory.borrowed', 'Dipinjam')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-xs font-semibold text-emerald-400">
                                            <i class="fa-solid fa-circle-check text-[10px]"></i> <?= htmlspecialchars(__t('sarpras.inventory.returned', 'Dikembalikan')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td class="px-6 py-4 text-right">
                                    <?php if ($ln['status'] === 'dipinjam'): ?>
                                        <form method="POST" onsubmit="return confirm('<?= htmlspecialchars(__tf('sarpras.inventory.confirm_return', ['item' => $ln['item_name'], 'borrower' => $ln['borrower_name']], 'Konfirmasi pengembalian barang :item oleh :borrower?'), ENT_QUOTES) ?>');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="return_loan">
                                            <input type="hidden" name="loan_id" value="<?= $ln['id'] ?>">
                                            <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-xs font-semibold text-white transition shadow-sm cursor-pointer inline-flex items-center gap-1">
                                                <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('sarpras.inventory.return_btn', 'Kembalikan')) ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-xs text-slate-500 font-semibold"><i class="fa-solid fa-lock text-slate-600 mr-1"></i><?= htmlspecialchars(__t('sarpras.inventory.finished', 'Selesai')) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

<!-- ========================================================= -->
<!-- MODAL: TAMBAH BARANG INVENTARIS BARU -->
<!-- ========================================================= -->
<div id="modalAddItem" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-amber-400"><i class="fa-solid fa-boxes-stacked"></i></span> <?= htmlspecialchars(__t('sarpras.inventory.modal_add_title', 'Tambah Aset Inventaris Baru')) ?>
            </h3>
            <button onclick="document.getElementById('modalAddItem').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_item">

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="sm:col-span-2">
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_name_brand', 'Nama Barang & Merk *')) ?></label>
                    <input type="text" name="item_name" required placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_name', 'Contoh: Laptop Asus ExpertBook Core i5'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_code_optional', 'Kode Aset (Opsional)')) ?></label>
                    <input type="text" name="item_code" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_code', 'Otomatis'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white font-mono outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_category', 'Kategori Barang *')) ?></label>
                    <select name="category" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <?php foreach ($categories_list as $cat): ?>
                            <option value="<?= $cat ?>"><?= $cat ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_room', 'Penempatan Ruangan *')) ?></label>
                    <select name="room_location" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <?php foreach ($rooms_list as $rm): ?>
                            <option value="<?= $rm ?>"><?= $rm ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_qty', 'Jumlah Unit *')) ?></label>
                    <input type="number" name="quantity" min="1" value="1" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_unit', 'Satuan')) ?></label>
                    <input type="text" name="unit" value="Unit" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_unit', 'Unit, Buah, Set, Paket'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_condition', 'Kondisi Aset *')) ?></label>
                    <select name="condition_status" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value="baik"><?= htmlspecialchars(__t('sarpras.inventory.condition_good', 'Baik (Layak Pakai)')) ?></option>
                        <option value="rusak_ringan"><?= htmlspecialchars(__t('sarpras.inventory.condition_light', 'Rusak Ringan (Perlu Servis)')) ?></option>
                        <option value="rusak_berat"><?= htmlspecialchars(__t('sarpras.inventory.condition_heavy', 'Rusak Berat (Tidak Layak)')) ?></option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_funding', 'Sumber Dana')) ?></label>
                    <input type="text" name="funding_source" value="BOS Reguler" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_year', 'Tahun Perolehan')) ?></label>
                    <input type="number" name="purchase_year" value="<?= date('Y') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_price', 'Harga Beli / Unit (Rp)')) ?></label>
                    <input type="number" name="purchase_cost" value="0" step="1000" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white font-mono outline-none focus:border-amber-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_notes_serial', 'Catatan / Spesifikasi / Nomor Seri')) ?></label>
                <textarea name="notes" rows="2" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_notes_serial', 'Nomor seri pabrikan, spesifikasi teknis, atau keterangan hibah...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalAddItem').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-amber-500/25 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.save_asset', 'Simpan Barang Inventaris')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: EDIT BARANG INVENTARIS -->
<!-- ========================================================= -->
<div id="modalEditItem" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-amber-400"><i class="fa-solid fa-pen-to-square"></i></span> <?= htmlspecialchars(__t('sarpras.inventory.modal_edit_title', 'Perbarui Data Barang Inventaris')) ?>
            </h3>
            <button onclick="document.getElementById('modalEditItem').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="edit_item">
            <input type="hidden" name="edit_id" id="edit_id">

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_name_brand', 'Nama Barang & Merk *')) ?></label>
                <input type="text" name="item_name" id="edit_item_name" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_category', 'Kategori Barang *')) ?></label>
                    <select name="category" id="edit_category" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <?php foreach ($categories_list as $cat): ?>
                            <option value="<?= $cat ?>"><?= $cat ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_room', 'Penempatan Ruangan *')) ?></label>
                    <select name="room_location" id="edit_room_location" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <?php foreach ($rooms_list as $rm): ?>
                            <option value="<?= $rm ?>"><?= $rm ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_qty', 'Jumlah Unit *')) ?></label>
                    <input type="number" name="quantity" id="edit_quantity" min="1" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_unit', 'Satuan')) ?></label>
                    <input type="text" name="unit" id="edit_unit" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_condition', 'Kondisi Aset *')) ?></label>
                    <select name="condition_status" id="edit_condition_status" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value="baik"><?= htmlspecialchars(__t('sarpras.inventory.condition_good', 'Baik (Layak Pakai)')) ?></option>
                        <option value="rusak_ringan"><?= htmlspecialchars(__t('sarpras.inventory.condition_light', 'Rusak Ringan (Perlu Servis)')) ?></option>
                        <option value="rusak_berat"><?= htmlspecialchars(__t('sarpras.inventory.condition_heavy', 'Rusak Berat (Tidak Layak)')) ?></option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_funding', 'Sumber Dana')) ?></label>
                    <input type="text" name="funding_source" id="edit_funding_source" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_year', 'Tahun Perolehan')) ?></label>
                    <input type="number" name="purchase_year" id="edit_purchase_year" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_price', 'Harga Beli / Unit (Rp)')) ?></label>
                    <input type="number" name="purchase_cost" id="edit_purchase_cost" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white font-mono outline-none focus:border-amber-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_notes_extra', 'Catatan / Spesifikasi Tambahan')) ?></label>
                <textarea name="notes" id="edit_notes" rows="2" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalEditItem').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-amber-500/25 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.update_data', 'Perbarui Data')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: CATAT PEMINJAMAN SARANA & PRASARANA -->
<!-- ========================================================= -->
<div id="modalLoanItem" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-blue-400"><i class="fa-solid fa-hand-holding-hand"></i></span> <?= htmlspecialchars(__t('sarpras.inventory.modal_loan_title', 'Formulir Peminjaman Fasilitas / Alat KBM')) ?>
            </h3>
            <button onclick="document.getElementById('modalLoanItem').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="loan_item">

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_select_loan_item', 'Pilih Sarana / Barang yang Dipinjam *')) ?></label>
                <select name="item_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                    <option value=""><?= htmlspecialchars(__t('sarpras.inventory.ph_select_item', '-- Pilih Barang dari Gudang/Ruangan --')) ?></option>
                    <?php foreach ($inventory_items as $it): ?>
                        <option value="<?= $it['id'] ?>">
                            <?= htmlspecialchars($it['item_name']) ?> (<?= htmlspecialchars($it['item_code']) ?>) | <?= htmlspecialchars(__t('sarpras.inventory.location_label', 'Lokasi')) ?>: <?= htmlspecialchars($it['room_location']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_borrower', 'Nama Peminjam *')) ?></label>
                    <input type="text" name="borrower_name" required placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_borrower', 'Nama guru, pembina, atau siswa'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_role', 'Peran Peminjam *')) ?></label>
                    <select name="borrower_role" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-blue-500">
                        <option value="guru"><?= htmlspecialchars(__t('sarpras.inventory.role_teacher', 'Guru / Pendidik')) ?></option>
                        <option value="staf"><?= htmlspecialchars(__t('sarpras.inventory.role_staff', 'Staf Tata Usaha')) ?></option>
                        <option value="siswa"><?= htmlspecialchars(__t('sarpras.inventory.role_student', 'Siswa / Pengurus OSIS')) ?></option>
                        <option value="ekstrakurikuler"><?= htmlspecialchars(__t('sarpras.inventory.role_extracurricular', 'Pembina Ekstrakurikuler')) ?></option>
                        <option value="tamu"><?= htmlspecialchars(__t('sarpras.inventory.role_guest', 'Pihak Luar / Tamu')) ?></option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_phone', 'No. WhatsApp / HP')) ?></label>
                    <input type="text" name="borrower_phone" placeholder="08xxxxxxxxxx" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white font-mono outline-none focus:border-blue-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_borrow_date', 'Tanggal Pinjam *')) ?></label>
                    <input type="date" name="borrow_date" value="<?= date('Y-m-d') ?>" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_due_date', 'Batas Pengembalian *')) ?></label>
                    <input type="date" name="expected_return_date" value="<?= date('Y-m-d', strtotime('+3 days')) ?>" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_loan_purpose', 'Keperluan & Kegiatan Penggunaan *')) ?></label>
                <textarea name="purpose" required rows="2" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_loan_purpose', 'Contoh: Digunakan untuk presentasi Asesmen Nasional di Aula / KBM Praktik Fisika...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalLoanItem').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-blue-500/25 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.save_loan', 'Simpan Catatan Peminjaman')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: AJUKAN ANGGARAN PEMELIHARAAN KE BKU KEUANGAN -->
<!-- ========================================================= -->
<div id="modalProposeExpense" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-blue-500/30 bg-slate-900 p-6 sm:p-8 shadow-2xl relative">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-file-invoice-dollar text-blue-400"></i> <?= htmlspecialchars(__t('sarpras.inventory.modal_propose_title', 'Ajukan Anggaran Pemeliharaan ke BKU')) ?>
            </h3>
            <button onclick="document.getElementById('modalProposeExpense').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" class="space-y-4 text-xs">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="propose_maintenance_expense">
            <input type="hidden" name="item_id" id="propose_item_id" value="">

            <!-- Info Preview Barang -->
            <div class="p-3.5 rounded-2xl bg-white/5 border border-white/10 flex items-center gap-3">
                <div class="h-10 w-10 rounded-xl bg-blue-500/20 text-blue-400 flex items-center justify-center text-lg shrink-0">
                    <i class="fa-solid fa-boxes-stacked"></i>
                </div>
                <div>
                    <h4 class="font-bold text-white text-sm" id="propose_item_name">-</h4>
                    <p class="text-[11px] text-slate-400">
                        <?= htmlspecialchars(__t('sarpras.inventory.code_label', 'Kode')) ?>: <span class="font-mono text-cyan-300 font-semibold" id="propose_item_code">-</span> &bull; 
                        <?= htmlspecialchars(__t('sarpras.inventory.location_label', 'Lokasi')) ?>: <span class="text-slate-300" id="propose_item_room">-</span>
                    </p>
                </div>
            </div>

            <div>
                <label class="mb-1 block font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_expense_title', 'Uraian / Judul Pengeluaran *')) ?></label>
                <input type="text" name="title" id="propose_title" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white outline-none focus:border-blue-500" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_expense_title', 'Contoh: Perbaikan modul power supply & servis lampu proyektor'), ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="mb-1 block font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_bku_category', 'Kategori Belanja BKU')) ?></label>
                    <select name="category" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500">
                        <option value="Pemeliharaan & Kebersihan">Pemeliharaan & Kebersihan</option>
                        <option value="ATK & Operasional Kantor">ATK & Operasional Kantor</option>
                        <option value="Perlengkapan Sekolah & Sarpras">Perlengkapan Sekolah & Sarpras</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_estimated_cost', 'Estimasi Biaya (Rp) *')) ?></label>
                    <input type="number" name="amount" id="propose_amount" required min="1000" step="500" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white font-mono outline-none focus:border-blue-500" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_cost', 'Contoh: 350000'), ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>

            <div>
                <label class="mb-1 block font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_vendor', 'Rekomendasi Rekanan / Teknisi / Toko')) ?></label>
                <input type="text" name="recipient" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white outline-none focus:border-blue-500" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_vendor', 'Contoh: CV Prima Servis Mandiri / Teknisi Komputer'), ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div>
                <label class="mb-1 block font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_damage_notes', 'Catatan Kerusakan / Rincian Kebutuhan')) ?></label>
                <textarea name="notes" rows="2" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white outline-none focus:border-blue-500" placeholder="<?= htmlspecialchars(__t('sarpras.inventory.ph_damage_notes', 'Jelaskan kondisi kerusakan fisik atau spesifikasi suku cadang yang dibutuhkan...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-2.5 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalProposeExpense').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 font-bold text-white transition shadow-lg shadow-blue-500/25 cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-paper-plane"></i> <?= htmlspecialchars(__t('sarpras.inventory.send_to_bku', 'Kirim ke BKU')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: PILIH RUANGAN UNTUK CETAK KARTU INVENTARIS RUANGAN (KIR) -->
<!-- ========================================================= -->
<div id="modalSelectKIR" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-md rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-teal-400"><i class="fa-solid fa-clipboard-list"></i></span> <?= htmlspecialchars(__t('sarpras.inventory.modal_kir_title', 'Cetak Kartu Inventaris Ruangan (KIR)')) ?>
            </h3>
            <button onclick="document.getElementById('modalSelectKIR').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="kir_print.php" method="GET" target="_blank" class="space-y-4">
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('sarpras.inventory.form_select_room', 'Pilih Ruangan Sekolah *')) ?></label>
                <select name="room" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-teal-500">
                    <option value=""><?= htmlspecialchars(__t('sarpras.inventory.ph_select_room', '-- Pilih Lokasi Ruang --')) ?></option>
                    <?php foreach ($rooms_list as $rm): ?>
                        <option value="<?= htmlspecialchars($rm) ?>" <?= $filter_room === $rm ? 'selected' : '' ?>><?= htmlspecialchars($rm) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('sarpras.inventory.kir_note', 'Dokumen cetak resmi A4 Landscape sesuai standar akreditasi dan Permendikbud Sarpras.')) ?></p>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalSelectKIR').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('sarpras.inventory.cancel', 'Batal')) ?>
                </button>
                <button type="submit" onclick="document.getElementById('modalSelectKIR').classList.add('hidden')" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-teal-500/25 cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('sarpras.inventory.open_kir', 'Buka Lembar Cetak KIR')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditItemModal(data) {
    document.getElementById('edit_id').value = data.id;
    document.getElementById('edit_item_name').value = data.item_name;
    document.getElementById('edit_category').value = data.category;
    document.getElementById('edit_room_location').value = data.room_location;
    document.getElementById('edit_quantity').value = data.quantity;
    document.getElementById('edit_unit').value = data.unit;
    document.getElementById('edit_condition_status').value = data.condition_status;
    document.getElementById('edit_funding_source').value = data.funding_source || '';
    document.getElementById('edit_purchase_year').value = data.purchase_year || '';
    document.getElementById('edit_purchase_cost').value = data.purchase_cost || 0;
    document.getElementById('edit_notes').value = data.notes || '';
    document.getElementById('modalEditItem').classList.remove('hidden');
}

function openProposeModal(data) {
    document.getElementById('propose_item_id').value = data.id;
    document.getElementById('propose_item_name').innerText = data.item_name;
    document.getElementById('propose_item_code').innerText = data.item_code;
    document.getElementById('propose_item_room').innerText = data.room_location;
    document.getElementById('propose_title').value = <?= json_encode(__t('sarpras.inventory.maintenance_prefix', 'Pemeliharaan/Servis: ')) ?> + data.item_name + ' (' + data.room_location + ')';
    document.getElementById('modalProposeExpense').classList.remove('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
