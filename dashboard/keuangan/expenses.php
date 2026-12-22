<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/local_ai_helper.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

// Hak akses: hanya Staf TU dan Administrator
if (!in_array($user_role, ['staf', 'administrator'], true)) {
    header("Location: ../index.php?error=unauthorized");
    exit;
}
requireStaffCapability('finance.bookkeeping');

$message = "";
$message_type = "";

// Buat direktori upload nota pengeluaran jika belum ada
$upload_expense_dir = __DIR__ . "/../../uploads/expenses";
if (!is_dir($upload_expense_dir)) {
    mkdir($upload_expense_dir, 0755, true);
}

// -------------------------------------------------------------
// 1. TAMBAH CATATAN PENGELUARAN KAS OPERASIONAL
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_expense') {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.expenses.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $category     = trim($_POST['category'] ?? 'ATK & Operasional Kantor');
        $title        = trim($_POST['title'] ?? '');
        $expense_date = !empty($_POST['expense_date']) ? $_POST['expense_date'] : date('Y-m-d');
        $rawAmount    = trim((string)($_POST['amount'] ?? '0'));
        if (strpos($rawAmount, ',') !== false && strpos($rawAmount, '.') !== false) {
            $rawAmount = str_replace('.', '', $rawAmount);
            $rawAmount = str_replace(',', '.', $rawAmount);
        } elseif (strpos($rawAmount, ',') !== false) {
            $rawAmount = str_replace(',', '.', $rawAmount);
        }
        $amount       = (float)$rawAmount;
        $recipient    = trim($_POST['recipient'] ?? '');
        $notes        = trim($_POST['notes'] ?? '');
        $receipt_doc  = null;

        // Generate No Bukti Pengeluaran
        $custom_no = trim($_POST['expense_no'] ?? '');
        if ($custom_no === '') {
            $next_id = (int)$pdo->query("SELECT MAX(id) FROM financial_expenses")->fetchColumn() + 1;
            $expense_no = "BKK-" . date('Y/m', strtotime($expense_date)) . "/" . sprintf('%04d', $next_id);
        } else {
            $expense_no = $custom_no;
        }

        // Upload Berkas / Nota Kwitansi dengan validasi keamanan terpusat
        if (isset($_FILES['receipt_file']) && $_FILES['receipt_file']['error'] === UPLOAD_ERR_OK) {
            $allowed = ['jpg', 'jpeg', 'png', 'pdf'];
            $uploadRes = saveSecureUpload($_FILES['receipt_file'], 'expenses', $allowed, [], 8 * 1024 * 1024, 'nota');
            if ($uploadRes['success']) {
                $receipt_doc = $uploadRes['path'];
            } else {
                $message = $uploadRes['error'];
                $message_type = 'error';
            }
        }

        if ($message_type === 'error') {
            // Biarkan pesan error upload tampil tanpa melanjutkan insert
        } elseif ($title === '' || $amount <= 0 || $recipient === '') {
            $message = __t('keuangan.expenses.required_fields', 'Uraian pengeluaran, nominal biaya, dan nama penerima/toko wajib diisi.');
            $message_type = "error";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO financial_expenses 
                (expense_no, category, title, expense_date, amount, recipient, receipt_doc, notes, recorded_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$expense_no, $category, $title, $expense_date, $amount, $recipient, $receipt_doc, $notes, $user_id]);

            logActivity($pdo, 'ADD_EXPENSE', "Mencatat pengeluaran kas $expense_no: $title (Rp $amount)");
            $message = __tf('keuangan.expenses.added', ['no' => $expense_no], 'Pengeluaran kas operasional (:no) berhasil dicatat ke dalam Buku Kas Umum!');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 2. HAPUS PENGELUARAN KAS
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_expense') {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.expenses.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $del_id = (int)($_POST['delete_id'] ?? 0);
        if ($del_id > 0) {
            $stmt = $pdo->prepare("DELETE FROM financial_expenses WHERE id = ?");
            $stmt->execute([$del_id]);

            logActivity($pdo, 'DELETE_EXPENSE', "Menghapus pengeluaran kas #$del_id");
            $message = __t('keuangan.expenses.deleted', 'Catatan pengeluaran kas berhasil dihapus.');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// FILTER & QUERY PENGELUARAN
// -------------------------------------------------------------
$search     = trim($_GET['search'] ?? '');
$filter_cat = trim($_GET['category'] ?? '');
$filter_m   = trim($_GET['month'] ?? date('m'));
$filter_y   = trim($_GET['year'] ?? date('Y'));

$categories = [
    'ATK & Operasional Kantor',
    'Listrik & Internet',
    'Konsumsi & Rapat',
    'Pemeliharaan & Kebersihan',
    'Kegiatan Kesiswaan & Lomba',
    'Gaji & Honor Guru / Pegawai',
    'Honor & Transport Tugas',
    'Pengadaan Buku & Bahan Ajar',
    'Lainnya'
];

// Label tampilan kategori (nilai asli tetap dipakai untuk data & filter).
$category_labels = [
    'ATK & Operasional Kantor' => __t('keuangan.expenses.cat_atk', 'ATK & Operasional Kantor'),
    'Listrik & Internet' => __t('keuangan.expenses.cat_utilities', 'Listrik & Internet'),
    'Konsumsi & Rapat' => __t('keuangan.expenses.cat_consumption', 'Konsumsi & Rapat'),
    'Pemeliharaan & Kebersihan' => __t('keuangan.expenses.cat_maintenance', 'Pemeliharaan & Kebersihan'),
    'Kegiatan Kesiswaan & Lomba' => __t('keuangan.expenses.cat_student_events', 'Kegiatan Kesiswaan & Lomba'),
    'Gaji & Honor Guru / Pegawai' => __t('keuangan.expenses.cat_salaries', 'Gaji & Honor Guru / Pegawai'),
    'Honor & Transport Tugas' => __t('keuangan.expenses.cat_honor_transport', 'Honor & Transport Tugas'),
    'Pengadaan Buku & Bahan Ajar' => __t('keuangan.expenses.cat_books', 'Pengadaan Buku & Bahan Ajar'),
    'Lainnya' => __t('keuangan.expenses.cat_other', 'Lainnya'),
];

$sql = "
    SELECT e.*, u.name as staff_name 
    FROM financial_expenses e
    LEFT JOIN users u ON e.recorded_by = u.id
    WHERE 1=1
";
$params = [];

if ($filter_m !== '') {
    $sql .= " AND MONTH(e.expense_date) = ?";
    $params[] = $filter_m;
}
if ($filter_y !== '') {
    $sql .= " AND YEAR(e.expense_date) = ?";
    $params[] = $filter_y;
}
if ($filter_cat !== '') {
    $sql .= " AND e.category = ?";
    $params[] = $filter_cat;
}
if ($search !== '') {
    $sql .= " AND (e.expense_no LIKE ? OR e.title LIKE ? OR e.recipient LIKE ? OR e.notes LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
$sql .= " ORDER BY e.expense_date DESC, e.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$expenses_list = $stmt->fetchAll();

// Deteksi anomali nominal pengeluaran (z-score lokal) pada periode yang tampil.
$expense_anomalies = [];
if (count($expenses_list) >= 5) {
    $anomalyResult = localAiAnomalyScores(array_map(function ($row) {
        return (float)$row['amount'];
    }, $expenses_list));
    foreach ($anomalyResult['items'] as $item) {
        if (!empty($item['is_anomaly'])) {
            $expense_anomalies[(int)$expenses_list[$item['index']]['id']] = $item;
        }
    }
}

// -------------------------------------------------------------
// KALKULASI ARUS KAS UMUM (PENERIMAAN VS PENGELUARAN)
// -------------------------------------------------------------
// 1. Total Pemasukan SPP / Tagihan Terverifikasi
$total_income_all = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid), 0) FROM bill_payments WHERE status = 'diterima'")->fetchColumn();
// 2. Total Pengeluaran Kas
$total_expense_all = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM financial_expenses")->fetchColumn();
// 3. Saldo Kas Riil
$balance_cash_all = $total_income_all - $total_expense_all;

// Filtered Period Stats
$period_expense = array_sum(array_column($expenses_list, 'amount'));

$school_info = getSchoolSettings($pdo);
$page_title = __t('keuangan.expenses.page_title', 'Buku Kas Umum & Pengeluaran Operasional');
require_once __DIR__ . "/../includes/header.php";
?>

<!-- Header Halaman -->
<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
            <span class="text-rose-400"><i class="fa-solid fa-receipt"></i></span> <?= htmlspecialchars(__t('keuangan.expenses.heading', 'Buku Kas Umum (BKU)')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= htmlspecialchars(__t('keuangan.expenses.subtitle', 'Pencatatan pengeluaran kas operasional, belanja ATK/sarana, dan monitoring saldo kas sekolah terintegrasi.')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <button onclick="document.getElementById('modalAddExpense').classList.remove('hidden')" 
                class="inline-flex items-center gap-2 rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-rose-500/20 transition cursor-pointer">
            <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('keuangan.expenses.btn_add', 'Catat Pengeluaran Baru')) ?>
        </button>
        <button onclick="window.print()" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-sm font-semibold text-slate-300 transition cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('keuangan.expenses.btn_print', 'Cetak BKU')) ?>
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

<!-- Kartu Ringkasan Saldo Buku Kas Umum (BKU) -->
<div class="mb-8 grid grid-cols-1 md:grid-cols-4 gap-4">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wider text-emerald-400"><?= htmlspecialchars(__t('keuangan.expenses.total_income', 'Total Kas Masuk (SPP)')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400"><i class="fa-solid fa-arrow-down-left text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2">Rp <?= number_format($total_income_all, 0, ',', '.') ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('keuangan.expenses.total_income_sub', 'Iuran siswa terverifikasi sah')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wider text-rose-400"><?= htmlspecialchars(__t('keuangan.expenses.total_expense', 'Total Pengeluaran Kas')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-rose-500/20 text-rose-400"><i class="fa-solid fa-arrow-up-right text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2">Rp <?= number_format($total_expense_all, 0, ',', '.') ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('keuangan.expenses.total_expense_sub', 'Akumulasi biaya operasional')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wider text-blue-400"><?= htmlspecialchars(__t('keuangan.expenses.balance', 'Sisa Saldo Kas Riil')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/20 text-blue-400"><i class="fa-solid fa-wallet text-xs"></i></span>
        </div>
        <p class="text-2xl font-black <?= $balance_cash_all >= 0 ? 'text-emerald-400' : 'text-rose-400' ?> mt-2">
            Rp <?= number_format($balance_cash_all, 0, ',', '.') ?>
        </p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('keuangan.expenses.balance_sub', 'Saldo kas siap digunakan')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wider text-amber-400"><?= htmlspecialchars(__t('keuangan.expenses.period_expense', 'Beban Periode Terpilih')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400"><i class="fa-solid fa-calendar-check text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2">Rp <?= number_format($period_expense, 0, ',', '.') ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__tf('keuangan.expenses.period_expense_sub', ['count' => count($expenses_list)], ':count bukti kas keluar')) ?></span>
    </div>
</div>

<!-- Filter dan Pencarian -->
<div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-4">
    <form method="GET" class="flex flex-col md:flex-row gap-3">
        <div class="flex-1">
            <input 
                type="text" 
                name="search" 
                value="<?= htmlspecialchars($search) ?>" 
                placeholder="<?= htmlspecialchars(__t('keuangan.expenses.search_placeholder', 'Cari nomor bukti BKK, uraian keperluan, atau penerima/toko...'), ENT_QUOTES, 'UTF-8') ?>" 
                class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white placeholder-slate-500 outline-none focus:border-rose-500"
            >
        </div>

        <div class="md:w-36">
            <select name="month" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-rose-500">
                <option value=""><?= htmlspecialchars(__t('keuangan.expenses.all_months', 'Semua Bulan')) ?></option>
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= sprintf('%02d', $m) ?>" <?= $filter_m === sprintf('%02d', $m) ? 'selected' : '' ?>>
                        <?= htmlspecialchars(i18nMonthNames()[$m]) ?>
                    </option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="md:w-28">
            <select name="year" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-rose-500">
                <?php for ($y = date('Y'); $y >= date('Y') - 3; $y--): ?>
                    <option value="<?= $y ?>" <?= $filter_y == $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="md:w-56">
            <select name="category" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-rose-500 truncate">
                <option value=""><?= htmlspecialchars(__t('keuangan.expenses.all_categories', 'Semua Kategori Biaya')) ?></option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= $cat ?>" <?= $filter_cat === $cat ? 'selected' : '' ?>><?= htmlspecialchars($category_labels[$cat] ?? $cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="flex gap-2">
            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-magnifying-glass text-xs"></i> <?= htmlspecialchars(__t('keuangan.expenses.filter', 'Filter')) ?>
            </button>
            <?php if ($search !== '' || $filter_cat !== '' || $filter_m !== date('m') || $filter_y !== date('Y')): ?>
                <a href="expenses.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-sm font-semibold text-slate-400 transition">
                    <?= htmlspecialchars(__t('keuangan.expenses.reset', 'Reset')) ?>
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Tabel Buku Kas Pengeluaran -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm text-slate-300">
            <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                <tr>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('keuangan.expenses.th_receipt_date', 'No. Bukti & Tanggal')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('keuangan.expenses.th_description', 'Uraian / Keperluan')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('keuangan.expenses.th_category', 'Kategori Belanja')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('keuangan.expenses.th_recipient', 'Penerima / Vendor')) ?></th>
                    <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('keuangan.expenses.th_amount', 'Jumlah Keluar')) ?></th>
                    <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('keuangan.expenses.th_doc_action', 'Dokumen / Aksi')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                <?php if (empty($expenses_list)): ?>
                    <tr>
                        <td colspan="6" class="py-12 text-center text-slate-400 text-sm">
                            <?= htmlspecialchars(__t('keuangan.expenses.empty', 'Belum ada catatan pengeluaran kas pada periode yang dipilih.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($expenses_list as $exp): ?>
                        <tr class="hover:bg-white/5 transition">
                            <td class="px-6 py-4">
                                <span class="font-mono text-xs font-bold text-rose-400 block"><?= htmlspecialchars($exp['expense_no']) ?></span>
                                <span class="text-xs text-slate-400 mt-0.5 block"><?= htmlspecialchars(formatI18nDate($exp['expense_date'], 'medium')) ?></span>
                                <?php if (str_starts_with($exp['expense_no'], 'BKK-INV-') || stripos($exp['notes'] ?? '', 'Pengajuan Sarpras') !== false): ?>
                                    <span class="inline-flex items-center gap-1 rounded-md border border-cyan-500/30 bg-cyan-500/10 px-1.5 py-0.5 text-[10px] font-bold text-cyan-300 mt-1">
                                        <i class="fa-solid fa-boxes-stacked"></i> <?= htmlspecialchars(__t('keuangan.expenses.asset_badge', 'Aset Sarpras')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="px-6 py-4">
                                <p class="font-bold text-white"><?= htmlspecialchars($exp['title']) ?></p>
                                <?php if (!empty($exp['notes'])): ?>
                                    <p class="text-xs text-slate-400 mt-0.5 italic"><?= htmlspecialchars($exp['notes']) ?></p>
                                <?php endif; ?>
                                <span class="text-[11px] text-slate-500 block mt-1"><?= htmlspecialchars(__tf('keuangan.expenses.recorded_by', ['name' => $exp['staff_name'] ?? __t('keuangan.expenses.default_staff', 'Staf TU')], 'Dicatat oleh: :name')) ?></span>
                            </td>

                            <td class="px-6 py-4">
                                <span class="inline-block px-2.5 py-1 rounded-lg bg-slate-800 text-slate-300 text-xs font-semibold">
                                    <?= htmlspecialchars($exp['category']) ?>
                                </span>
                            </td>

                            <td class="px-6 py-4 text-slate-200 font-medium">
                                <i class="fa-solid fa-store text-slate-500 text-xs mr-1"></i><?= htmlspecialchars($exp['recipient']) ?>
                            </td>

                            <td class="px-6 py-4 text-right font-mono font-bold text-rose-400 text-base">
                                - Rp <?= number_format($exp['amount'], 0, ',', '.') ?>
                                <?php if (isset($expense_anomalies[(int)$exp['id']])): ?>
                                    <span class="mt-1 flex items-center justify-end gap-1 text-[10px] font-sans font-bold text-amber-300" title="<?= htmlspecialchars(__tf('keuangan.expenses.anomaly_title', ['z' => (string)$expense_anomalies[(int)$exp['id']]['z']], 'Nominal menyimpang dari rata-rata periode (z-score :z)'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__t('keuangan.expenses.anomaly_badge', 'Perlu ditinjau')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="px-6 py-4 text-right">
                                <div class="flex items-center justify-end gap-2">
                                    <?php if (!empty($exp['receipt_doc'])): ?>
                                        <a href="<?= htmlspecialchars(resolveAssetUrl($exp['receipt_doc'], '../../')) ?>" target="_blank" 
                                           class="rounded-xl border border-blue-500/30 bg-blue-500/10 hover:bg-blue-500/20 px-3 py-1.5 text-xs font-semibold text-blue-400 transition" title="<?= htmlspecialchars(__t('keuangan.expenses.receipt_title', 'Lihat Kwitansi / Nota'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-file-invoice"></i> <?= htmlspecialchars(__t('keuangan.expenses.receipt', 'Nota')) ?>
                                        </a>
                                    <?php endif; ?>

                                    <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('keuangan.expenses.confirm_delete', ['no' => $exp['expense_no']], 'Apakah Anda yakin ingin membatalkan & menghapus transaksi kas :no?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_expense">
                                        <input type="hidden" name="delete_id" value="<?= $exp['id'] ?>">
                                        <button type="submit" class="rounded-xl border border-rose-500/20 bg-rose-500/10 hover:bg-rose-500/20 px-3 py-1.5 text-xs font-semibold text-rose-400 transition cursor-pointer" title="<?= htmlspecialchars(__t('keuangan.expenses.delete_title', 'Hapus Bukti Kas'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: CATAT PENGELUARAN KAS OPERASIONAL BARU -->
<!-- ========================================================= -->
<div id="modalAddExpense" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-rose-400"><i class="fa-solid fa-receipt"></i></span> <?= htmlspecialchars(__t('keuangan.expenses.modal_title', 'Catat Bukti Kas Keluar (BKK)')) ?>
            </h3>
            <button onclick="document.getElementById('modalAddExpense').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_expense">

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_description', 'Uraian / Keperluan Pengeluaran *')) ?></label>
                <input type="text" name="title" required placeholder="<?= htmlspecialchars(__t('keuangan.expenses.form_description_ph', 'Contoh: Belanja Kertas HVS F4/A4, Tinta Printer & Map Arsip TU'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-rose-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_category', 'Kategori Belanja *')) ?></label>
                    <select name="category" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-rose-500">
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= $cat ?>"><?= htmlspecialchars($category_labels[$cat] ?? $cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_amount', 'Nominal Biaya (Rp) *')) ?></label>
                    <input type="number" name="amount" required min="1000" step="500" placeholder="<?= htmlspecialchars(__t('keuangan.expenses.form_amount_ph', 'Contoh: 450000'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white font-mono outline-none focus:border-rose-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_date', 'Tanggal Pengeluaran *')) ?></label>
                    <input type="date" name="expense_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-rose-500">
                </div>

                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_recipient', 'Penerima Uang / Toko / Vendor *')) ?></label>
                    <input type="text" name="recipient" required placeholder="<?= htmlspecialchars(__t('keuangan.expenses.form_recipient_ph', 'Contoh: Toko Buku Grama Mandiri / PT PLN'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-rose-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_upload', 'Unggah Nota / Kwitansi / Bukti Fisik')) ?></label>
                <input type="file" name="receipt_file" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-rose-600 file:text-white hover:file:bg-rose-500">
                <p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('keuangan.expenses.form_upload_hint', 'Format: JPG, PNG, atau PDF. Maksimal 8 MB.')) ?></p>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('keuangan.expenses.form_notes', 'Catatan Tambahan (Opsional)')) ?></label>
                <textarea name="notes" rows="2" placeholder="<?= htmlspecialchars(__t('keuangan.expenses.form_notes_ph', 'Keterangan alokasi anggaran atau rincian item barang...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-rose-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalAddExpense').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.expenses.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-rose-500/25 cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.expenses.save', 'Simpan Kas Keluar')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
