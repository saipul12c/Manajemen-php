<?php
/**
 * Laporan Realisasi Dana BOS.
 *
 * Fitur:
 *  - Pagu BOS per tahun anggaran (setting bos_pagu_tahun_<tahun>) diinput staf.
 *  - Rekapitulasi realisasi Buku Kas Umum (financial_expenses): total, per kategori,
 *    dan per bulan, lengkap dengan persentase penyerapan serta sisa pagu.
 *  - Rincian transaksi dengan filter kategori/pencarian, pagination, dan ekspor CSV.
 *  - Tampilan cetak (kop laporan + tanda tangan) untuk arsip fisik / simpan PDF.
 *
 * Realisasi memakai seluruh pengeluaran BKU pada tahun terpilih karena
 * financial_expenses belum memisahkan sumber dana; pagu tahunan tetap dibandingkan
 * dengan total realisasi sehingga penyerapan dapat dipantau.
 */
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator', 'staf']);
requireStaffCapability('finance.bookkeeping');

$user_name = (string)($_SESSION['user_name'] ?? __t('keuangan.bos_report.default_officer', 'Petugas Keuangan'));
$page_title = __t('keuangan.bos_report.page_title', 'Laporan Realisasi BOS');
$message = '';
$message_type = '';

// -------------------------------------------------------------
// 1. TAHUN ANGGARAN & PAGU BOS
// -------------------------------------------------------------
// Tahun dibaca dari POST lebih dulu agar pagu tersimpan pada tahun yang dipilih
// meskipun form dikirim tanpa query string ?year=.
$year = (int)($_POST['year'] ?? $_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) {
    $year = (int)date('Y');
}
$paguKey = 'bos_pagu_tahun_' . $year;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_pagu') {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.bos_report.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $rawPagu = trim((string)($_POST['pagu'] ?? ''));
        // Menerima format "250000000", "250.000.000", maupun "250000000,50".
        $paguInput = filter_var(str_replace(['.', ','], ['', '.'], $rawPagu), FILTER_VALIDATE_FLOAT);
        if ($rawPagu === '' || $paguInput === false || $paguInput < 0) {
            $message = __t('keuangan.bos_report.pagu_invalid', 'Pagu BOS tidak valid. Masukkan angka, contoh: 250000000 atau 250.000.000.');
            $message_type = 'error';
        } else {
            updateSchoolSetting($pdo, $paguKey, (string)$paguInput);
            getSchoolSettings($pdo, true); // segarkan cache setting pada request yang sama
            logActivity($pdo, 'SAVE_BOS_PAGU', "Pagu BOS tahun {$year} disimpan: Rp " . number_format((float)$paguInput, 0, ',', '.'));
            $message = __tf('keuangan.bos_report.pagu_saved', ['year' => $year], 'Pagu BOS tahun :year berhasil disimpan.');
            $message_type = 'success';
        }
    }
}

$pagu = (float)getSetting($pdo, $paguKey, '0');

// -------------------------------------------------------------
// 2. AGREGASI REALISASI TAHUN TERPILIH
// -------------------------------------------------------------
$yearStart = sprintf('%04d-01-01', $year);
$yearEnd   = sprintf('%04d-01-01', $year + 1); // batas eksklusif, aman untuk kolom DATE

$monthNames = i18nMonthNames();

$categoryRows = [];
$monthRows = array_fill(1, 12, ['tx_count' => 0, 'total_amount' => 0.0]);
$totalRealization = 0.0;
$totalTransactions = 0;
$dataError = false;

try {
    $stmt = $pdo->prepare("
        SELECT category, COUNT(*) AS tx_count, COALESCE(SUM(amount), 0) AS total_amount
        FROM financial_expenses
        WHERE expense_date >= ? AND expense_date < ?
        GROUP BY category
        ORDER BY total_amount DESC
    ");
    $stmt->execute([$yearStart, $yearEnd]);
    $categoryRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($categoryRows as $row) {
        $totalRealization += (float)$row['total_amount'];
        $totalTransactions += (int)$row['tx_count'];
    }

    $stmtM = $pdo->prepare("
        SELECT MONTH(expense_date) AS month_no, COUNT(*) AS tx_count, COALESCE(SUM(amount), 0) AS total_amount
        FROM financial_expenses
        WHERE expense_date >= ? AND expense_date < ?
        GROUP BY MONTH(expense_date)
    ");
    $stmtM->execute([$yearStart, $yearEnd]);
    foreach ($stmtM->fetchAll(PDO::FETCH_ASSOC) as $rowM) {
        $monthRows[(int)$rowM['month_no']] = [
            'tx_count' => (int)$rowM['tx_count'],
            'total_amount' => (float)$rowM['total_amount'],
        ];
    }
} catch (Throwable $e) {
    $dataError = true;
    error_log('BOS report aggregation failed: ' . $e->getMessage());
}

$realizationPct = $pagu > 0 ? round(($totalRealization / $pagu) * 100, 1) : null;
$remainingPagu = $pagu > 0 ? $pagu - $totalRealization : null;
$isOverBudget = $pagu > 0 && $totalRealization > $pagu;
$maxMonthAmount = (float)max(array_column($monthRows, 'total_amount'));
$barBase = $pagu > 0 ? $pagu : ($maxMonthAmount > 0 ? $maxMonthAmount : 1);

// -------------------------------------------------------------
// 3. RINCIAN TRANSAKSI: FILTER, PAGINATION, EKSPOR CSV
// -------------------------------------------------------------
$filter_category = trim((string)($_GET['category'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));
$limit = (int)($_GET['limit'] ?? 25);
if (!in_array($limit, [25, 50, 100, 200], true)) {
    $limit = 25;
}
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

$detailWhere = ['expense_date >= ?', 'expense_date < ?'];
$detailParams = [$yearStart, $yearEnd];
if ($filter_category !== '') {
    $detailWhere[] = 'category = ?';
    $detailParams[] = $filter_category;
}
if ($search !== '') {
    $detailWhere[] = '(title LIKE ? OR expense_no LIKE ? OR recipient LIKE ? OR notes LIKE ?)';
    $like = '%' . $search . '%';
    array_push($detailParams, $like, $like, $like, $like);
}
$detailWhereSql = implode(' AND ', $detailWhere);

$exportParams = ['year' => $year, 'export' => 'csv'];
if ($filter_category !== '') {
    $exportParams['category'] = $filter_category;
}
if ($search !== '') {
    $exportParams['q'] = $search;
}
$exportUrl = 'bos_report.php?' . http_build_query($exportParams);

// Ekspor CSV memakai filter yang sama dengan tabel rincian (tanpa batas baris).
if (($_GET['export'] ?? '') === 'csv') {
    try {
        $stmtAll = $pdo->prepare("
            SELECT expense_no, category, title, expense_date, amount, recipient
            FROM financial_expenses
            WHERE {$detailWhereSql}
            ORDER BY expense_date ASC, id ASC
        ");
        $stmtAll->execute($detailParams);
        $allRows = $stmtAll->fetchAll(PDO::FETCH_ASSOC);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="realisasi-bos-' . $year . '.csv"');
        header('Pragma: no-cache');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8 dengan benar
        fputcsv($out, [
            __t('keuangan.bos_report.th_date', 'Tanggal'),
            __t('keuangan.bos_report.th_receipt_no', 'No. Bukti'),
            __t('keuangan.bos_report.th_category', 'Kategori'),
            __t('keuangan.bos_report.th_description', 'Uraian'),
            __t('keuangan.bos_report.th_recipient', 'Penerima'),
            __t('keuangan.bos_report.csv_amount', 'Nominal (Rp)'),
        ], ',', '"', '');
        $csvTotal = 0.0;
        foreach ($allRows as $rowCsv) {
            $csvTotal += (float)$rowCsv['amount'];
            fputcsv($out, [
                $rowCsv['expense_date'],
                $rowCsv['expense_no'],
                $rowCsv['category'],
                $rowCsv['title'],
                (string)($rowCsv['recipient'] ?? ''),
                number_format((float)$rowCsv['amount'], 2, '.', ''),
            ], ',', '"', '');
        }
        fputcsv($out, ['', '', '', __t('keuangan.bos_report.csv_total', 'TOTAL'), '', number_format($csvTotal, 2, '.', '')], ',', '"', '');
        fclose($out);
    } catch (Throwable $e) {
        error_log('BOS report CSV export failed: ' . $e->getMessage());
    }
    exit;
}

$detailTotal = 0;
$detailTotalAmount = 0.0;
$detailPages = 1;
$detailRows = [];
$detailError = false;

try {
    $stmtCount = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM financial_expenses WHERE {$detailWhereSql}");
    $stmtCount->execute($detailParams);
    $countRow = $stmtCount->fetch(PDO::FETCH_NUM);
    $detailTotal = (int)($countRow[0] ?? 0);
    $detailTotalAmount = (float)($countRow[1] ?? 0);

    $detailPages = max(1, (int)ceil($detailTotal / max(1, $limit)));
    if ($page > $detailPages) {
        $page = $detailPages;
        $offset = ($page - 1) * $limit;
    }

    $stmtD = $pdo->prepare("
        SELECT expense_no, category, title, expense_date, amount, recipient, receipt_doc
        FROM financial_expenses
        WHERE {$detailWhereSql}
        ORDER BY expense_date DESC, id DESC
        LIMIT " . (int)$limit . " OFFSET " . (int)$offset
    );
    $stmtD->execute($detailParams);
    $detailRows = $stmtD->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $detailError = true;
    error_log('BOS report detail query failed: ' . $e->getMessage());
}

// Daftar kategori untuk dropdown filter (khusus tahun terpilih).
$categoryOptions = [];
try {
    $stmtCat = $pdo->prepare("SELECT DISTINCT category FROM financial_expenses WHERE expense_date >= ? AND expense_date < ? ORDER BY category ASC");
    $stmtCat->execute([$yearStart, $yearEnd]);
    $categoryOptions = $stmtCat->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    error_log('BOS report category list failed: ' . $e->getMessage());
}

/**
 * URL halaman rincian sambil mempertahankan filter aktif.
 */
function bosDetailUrl(int $pageNo, int $year, string $category, string $search, int $limit): string {
    $params = ['year' => $year, 'page' => $pageNo, 'limit' => $limit];
    if ($category !== '') {
        $params['category'] = $category;
    }
    if ($search !== '') {
        $params['q'] = $search;
    }
    return 'bos_report.php?' . http_build_query($params);
}

// Identitas sekolah untuk kop cetak & tanda tangan.
$schoolName    = getSetting($pdo, 'school_name', 'Sekolah');
$schoolAddress = getSetting($pdo, 'school_address', '');
$headmasterName = getSetting($pdo, 'headmaster_name', '');
$headmasterNip  = getSetting($pdo, 'headmaster_nip', '');
$treasurerName  = getSetting($pdo, 'treasurer_name', $user_name);
$treasurerNip   = getSetting($pdo, 'treasurer_nip', '');
$treasurerTitle = getSetting($pdo, 'treasurer_title', __t('keuangan.bos_report.default_treasurer_title', 'Bendahara Sekolah'));
$printedDate = date('j') . ' ' . $monthNames[(int)date('n')] . ' ' . date('Y');

require_once __DIR__ . '/../includes/header.php';
?>
<style>
    @media print {
        .bos-print-area, .bos-print-area * { color: #000 !important; }
        .bos-print-area .bos-card { border: 1px solid #94a3b8 !important; background: #fff !important; }
        .bos-print-area .bos-table th,
        .bos-print-area .bos-table td { border-bottom: 1px solid #cbd5e1; }
        .bos-print-area .bos-bar-track { background: #e2e8f0 !important; }
        .bos-print-area .bos-bar { background: #475569 !important; }
        .bos-print-area a { text-decoration: none; }
    }
</style>
<div class="bos-print-area space-y-6 print:space-y-3">
    <!-- Kop laporan: hanya tampil saat dicetak -->
    <div class="hidden print:block text-center border-b-2 border-slate-700 pb-3">
        <h1 class="text-lg font-bold uppercase"><?= htmlspecialchars($schoolName) ?></h1>
        <?php if ($schoolAddress !== ''): ?>
            <p class="text-xs"><?= htmlspecialchars($schoolAddress) ?></p>
        <?php endif; ?>
        <h2 class="mt-3 text-base font-bold uppercase"><?= htmlspecialchars(__t('keuangan.bos_report.print_title', 'Laporan Realisasi Dana Bantuan Operasional Sekolah (BOS)')) ?></h2>
        <p class="text-xs"><?= htmlspecialchars(__t('keuangan.bos_report.fiscal_year', 'Tahun Anggaran')) ?> <?= $year ?> &middot; <?= htmlspecialchars(__t('keuangan.bos_report.printed', 'Dicetak')) ?> <?= htmlspecialchars($printedDate) ?></p>
    </div>

    <header class="flex flex-wrap items-end justify-between gap-3 print:hidden">
        <div>
            <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('keuangan.bos_report.page_title', 'Laporan Realisasi BOS')) ?> &mdash; <?= $year ?></h1>
            <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('keuangan.bos_report.subtitle', 'Realisasi dari Buku Kas Umum per kategori dan per bulan. Pagu diinput manual sesuai penetapan dinas.')) ?></p>
        </div>
        <form method="GET" class="flex flex-wrap items-center gap-2">
            <input type="number" name="year" value="<?= $year ?>" min="2000" max="2100" class="w-28 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white" aria-label="<?= htmlspecialchars(__t('keuangan.bos_report.year_aria', 'Tahun anggaran'), ENT_QUOTES, 'UTF-8') ?>">
            <button class="rounded-xl bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('keuangan.bos_report.show', 'Tampilkan')) ?></button>
            <button type="button" onclick="window.print()" class="rounded-xl bg-white/5 border border-white/10 px-4 py-2 text-xs font-bold text-slate-200">
                <i class="fa-solid fa-print mr-1"></i> <?= htmlspecialchars(__t('keuangan.bos_report.print_pdf', 'Cetak / PDF')) ?>
            </button>
        </form>
    </header>

    <?php if ($message !== ''): ?>
        <div class="p-4 rounded-xl border text-sm <?= $message_type === 'error' ? 'bg-rose-500/10 border-rose-500/30 text-rose-200' : 'bg-emerald-500/10 border-emerald-500/30 text-emerald-200' ?> print:hidden">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($dataError): ?>
        <div class="p-4 rounded-xl border border-amber-500/30 bg-amber-500/10 text-sm text-amber-200">
            <?= htmlspecialchars(__t('keuangan.bos_report.data_error_pre', 'Data realisasi dari Buku Kas Umum tidak dapat dibaca. Periksa koneksi database atau struktur tabel')) ?> <code>financial_expenses</code>.
        </div>
    <?php endif; ?>

    <?php if ($isOverBudget): ?>
        <div class="p-4 rounded-xl border border-rose-500/30 bg-rose-500/10 text-sm text-rose-200">
            <i class="fa-solid fa-triangle-exclamation mr-1"></i>
            <?= htmlspecialchars(__tf('keuangan.bos_report.over_budget', ['year' => $year], 'Realisasi tahun :year melebihi pagu sebesar')) ?> <strong><?= htmlspecialchars(formatRupiah($totalRealization - $pagu)) ?></strong>.
            <?= htmlspecialchars(__t('keuangan.bos_report.over_budget_hint', 'Periksa kembali pencatatan BKU atau ajukan revisi pagu ke dinas.')) ?>
        </div>
    <?php endif; ?>

    <!-- Ringkasan -->
    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="bos-card rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between">
                <div class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__tf('keuangan.bos_report.pagu_title', ['year' => $year], 'Pagu BOS :year')) ?></div>
                <i class="fa-solid fa-wallet text-blue-400"></i>
            </div>
            <div class="mt-2 text-xl font-bold text-white"><?= $pagu > 0 ? htmlspecialchars(formatRupiah($pagu)) : htmlspecialchars(__t('keuangan.bos_report.not_input', 'Belum diinput')) ?></div>
            <div class="mt-1 text-xs <?= $pagu > 0 ? 'text-slate-500' : 'text-amber-400' ?>">
                <?= $pagu > 0 ? htmlspecialchars(__t('keuangan.bos_report.pagu_source', 'Penetapan dinas / pagu tahunan')) : htmlspecialchars(__t('keuangan.bos_report.pagu_fill_hint', 'Isi pagu pada form di bawah')) ?>
            </div>
        </div>

        <div class="bos-card rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between">
                <div class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('keuangan.bos_report.total_realization_bku', 'Total Realisasi (BKU)')) ?></div>
                <i class="fa-solid fa-money-bill-trend-up text-emerald-400"></i>
            </div>
            <div class="mt-2 text-xl font-bold text-white"><?= htmlspecialchars(formatRupiah($totalRealization)) ?></div>
            <div class="mt-1 text-xs text-slate-500"><?= htmlspecialchars(__tf('keuangan.bos_report.transactions_this_year', ['count' => number_format($totalTransactions)], ':count transaksi pada tahun ini')) ?></div>
        </div>

        <div class="bos-card rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between">
                <div class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('keuangan.bos_report.remaining_pagu', 'Sisa Pagu')) ?></div>
                <i class="fa-solid fa-scale-balanced <?= ($remainingPagu !== null && $remainingPagu < 0) ? 'text-rose-400' : 'text-cyan-400' ?>"></i>
            </div>
            <div class="mt-2 text-xl font-bold <?= $remainingPagu === null ? 'text-white' : ($remainingPagu < 0 ? 'text-rose-400' : 'text-emerald-300') ?>">
                <?php if ($remainingPagu === null): ?>
                    &minus;
                <?php elseif ($remainingPagu < 0): ?>
                    <?= htmlspecialchars(__tf('keuangan.bos_report.deficit_amount', ['amount' => formatRupiah(abs($remainingPagu))], 'Defisit :amount')) ?>
                <?php else: ?>
                    <?= htmlspecialchars(formatRupiah($remainingPagu)) ?>
                <?php endif; ?>
            </div>
            <div class="mt-1 text-xs text-slate-500"><?= $pagu > 0 ? htmlspecialchars(__t('keuangan.bos_report.pagu_minus_realization', 'Pagu dikurangi realisasi')) : htmlspecialchars(__t('keuangan.bos_report.waiting_pagu', 'Menunggu pagu diinput')) ?></div>
        </div>

        <div class="bos-card rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between">
                <div class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('keuangan.bos_report.absorption', 'Penyerapan')) ?></div>
                <i class="fa-solid fa-chart-pie text-purple-400"></i>
            </div>
            <div class="mt-2 text-xl font-bold <?= $isOverBudget ? 'text-rose-400' : 'text-white' ?>">
                <?= $realizationPct !== null ? $realizationPct . '%' : '&minus;' ?>
                <?php if ($isOverBudget): ?><span class="text-xs font-semibold"><?= htmlspecialchars(__t('keuangan.bos_report.exceeds_pagu', '(melebihi pagu)')) ?></span><?php endif; ?>
            </div>
            <?php if ($realizationPct !== null): ?>
                <div class="bos-bar-track mt-2 h-2 rounded-full bg-slate-800 overflow-hidden">
                    <div class="bos-bar h-full <?= $isOverBudget ? 'bg-rose-500' : 'bg-blue-500' ?>" style="width: <?= min(100, $realizationPct) ?>%"></div>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Input pagu -->
    <section class="bos-card rounded-2xl border border-white/10 bg-slate-900/60 p-5 print:hidden">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__tf('keuangan.bos_report.pagu_form_title', ['year' => $year], 'Input / Perbarui Pagu Tahun :year')) ?></h2>
            <div class="flex items-center gap-2 text-xs">
                <a href="expenses.php" class="rounded-lg border border-white/10 bg-white/5 px-3 py-1.5 font-semibold text-slate-300 hover:bg-white/10">
                    <i class="fa-solid fa-receipt mr-1"></i> <?= htmlspecialchars(__t('keuangan.bos_report.record_expense', 'Catat Pengeluaran (BKU)')) ?>
                </a>
                <a href="financial_report.php" class="rounded-lg border border-white/10 bg-white/5 px-3 py-1.5 font-semibold text-slate-300 hover:bg-white/10">
                    <i class="fa-solid fa-file-invoice-dollar mr-1"></i> <?= htmlspecialchars(__t('keuangan.bos_report.financial_report', 'Laporan Keuangan')) ?>
                </a>
            </div>
        </div>
        <form method="POST" class="flex flex-wrap items-end gap-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_pagu">
            <input type="hidden" name="year" value="<?= $year ?>">
            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.bos_report.pagu_amount_label', 'Nominal pagu (Rp)')) ?></label>
                <input type="text" name="pagu" value="<?= $pagu > 0 ? htmlspecialchars((string)(int)$pagu) : '' ?>" placeholder="<?= htmlspecialchars(__t('keuangan.bos_report.pagu_placeholder', 'cth. 250.000.000'), ENT_QUOTES, 'UTF-8') ?>" class="w-56 rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-sm text-white">
                <p class="mt-1 text-[11px] text-slate-500"><?= htmlspecialchars(__t('keuangan.bos_report.pagu_format_hint', 'Format bebas: 250000000 atau 250.000.000. Isi 0 untuk mengosongkan.')) ?></p>
            </div>
            <button class="rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('keuangan.bos_report.save_pagu', 'Simpan Pagu')) ?></button>
        </form>
    </section>

    <!-- Realisasi per bulan -->
    <section class="bos-card overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <div class="flex flex-wrap items-center justify-between gap-2 px-5 pt-4">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('keuangan.bos_report.monthly_realization', 'Realisasi per Bulan')) ?></h2>
            <span class="text-xs text-slate-500"><?= htmlspecialchars(__tf('keuangan.bos_report.total_amount', ['amount' => formatRupiah($totalRealization)], 'Total :amount')) ?></span>
        </div>
        <table class="bos-table w-full min-w-[620px] text-left text-sm">
            <thead class="text-slate-400 uppercase text-[10px]">
                <tr>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_month', 'Bulan')) ?></th>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_transactions', 'Transaksi')) ?></th>
                    <th class="px-5 py-3 text-right"><?= htmlspecialchars(__t('keuangan.bos_report.th_realization', 'Realisasi')) ?></th>
                    <th class="px-5 py-3 text-right"><?= htmlspecialchars(__t('keuangan.bos_report.th_pagu_pct', '% Pagu')) ?></th>
                    <th class="px-5 py-3 w-44"><?= htmlspecialchars(__t('keuangan.bos_report.th_chart', 'Grafik')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 text-slate-200">
            <?php foreach ($monthRows as $mNo => $mRow): ?>
                <?php
                    $mPct = $pagu > 0 ? round(($mRow['total_amount'] / $pagu) * 100, 1) : null;
                    $mWidth = min(100, ($mRow['total_amount'] / $barBase) * 100);
                ?>
                <tr class="<?= $mRow['tx_count'] === 0 ? 'text-slate-500' : '' ?>">
                    <td class="px-5 py-2.5 font-medium"><?= $monthNames[$mNo] ?></td>
                    <td class="px-5 py-2.5 text-xs"><?= (int)$mRow['tx_count'] ?></td>
                    <td class="px-5 py-2.5 text-right font-mono text-xs"><?= htmlspecialchars(formatRupiah($mRow['total_amount'])) ?></td>
                    <td class="px-5 py-2.5 text-right text-xs"><?= $mPct !== null ? $mPct . '%' : '&minus;' ?></td>
                    <td class="px-5 py-2.5">
                        <div class="bos-bar-track h-1.5 w-full rounded-full bg-slate-800 overflow-hidden">
                            <div class="bos-bar h-full rounded-full <?= $mRow['total_amount'] > 0 ? 'bg-blue-500' : 'bg-transparent' ?>" style="width: <?= round($mWidth, 1) ?>%"></div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- Realisasi per kategori -->
    <section class="bos-card overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <div class="flex flex-wrap items-center justify-between gap-2 px-5 pt-4">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('keuangan.bos_report.category_realization', 'Realisasi per Kategori Pengeluaran')) ?></h2>
            <span class="text-xs text-slate-500"><?= htmlspecialchars(__tf('keuangan.bos_report.category_count', ['count' => count($categoryRows)], ':count kategori')) ?></span>
        </div>
        <table class="bos-table w-full min-w-[560px] text-left text-sm">
            <thead class="text-slate-400 uppercase text-[10px]">
                <tr>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_category', 'Kategori')) ?></th>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_tx_count', 'Jumlah Transaksi')) ?></th>
                    <th class="px-5 py-3 text-right"><?= htmlspecialchars(__t('keuangan.bos_report.th_total', 'Total')) ?></th>
                    <th class="px-5 py-3 text-right"><?= htmlspecialchars(__t('keuangan.bos_report.th_pct_of_pagu', '% dari Pagu')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 text-slate-200">
            <?php if (!$categoryRows): ?>
                <tr><td colspan="4" class="px-5 py-6 text-center text-slate-500"><?= htmlspecialchars(__tf('keuangan.bos_report.empty_year', ['year' => $year], 'Belum ada pengeluaran BKU pada tahun :year.')) ?></td></tr>
            <?php else: foreach ($categoryRows as $row): ?>
                <tr>
                    <td class="px-5 py-3 font-semibold"><?= htmlspecialchars((string)$row['category']) ?></td>
                    <td class="px-5 py-3 text-xs"><?= (int)$row['tx_count'] ?></td>
                    <td class="px-5 py-3 text-right font-semibold"><?= htmlspecialchars(formatRupiah((float)$row['total_amount'])) ?></td>
                    <td class="px-5 py-3 text-right text-xs"><?= $pagu > 0 ? round(((float)$row['total_amount'] / $pagu) * 100, 1) . '%' : '&minus;' ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
            <?php if ($categoryRows): ?>
            <tfoot>
                <tr class="border-t border-white/10 text-xs">
                    <td class="px-5 py-3 font-semibold text-slate-400"><?= htmlspecialchars(__t('keuangan.bos_report.total_realization', 'Total Realisasi')) ?></td>
                    <td class="px-5 py-3 text-slate-400"><?= number_format($totalTransactions) ?></td>
                    <td class="px-5 py-3 text-right font-bold text-white"><?= htmlspecialchars(formatRupiah($totalRealization)) ?></td>
                    <td class="px-5 py-3 text-right text-slate-400"><?= $realizationPct !== null ? $realizationPct . '%' : '&minus;' ?></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </section>

    <!-- Rincian transaksi -->
    <section class="bos-card rounded-2xl border border-white/10 bg-slate-900/60">
        <div class="flex flex-wrap items-center justify-between gap-2 px-5 pt-4">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('keuangan.bos_report.detail_title', 'Rincian Transaksi')) ?></h2>
            <a href="<?= htmlspecialchars($exportUrl) ?>" class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 text-xs font-semibold text-emerald-300 hover:bg-emerald-500/20 print:hidden">
                <i class="fa-solid fa-file-csv mr-1"></i> <?= htmlspecialchars(__t('keuangan.bos_report.export_csv', 'Export CSV')) ?>
            </a>
        </div>

        <form method="GET" class="flex flex-wrap items-end gap-3 px-5 pt-3 print:hidden">
            <input type="hidden" name="year" value="<?= $year ?>">
            <div>
                <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.bos_report.th_category', 'Kategori')) ?></label>
                <select name="category" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('keuangan.bos_report.all_categories', 'Semua Kategori')) ?></option>
                    <?php foreach ($categoryOptions as $catOpt): ?>
                        <option value="<?= htmlspecialchars((string)$catOpt) ?>" <?= $filter_category === $catOpt ? 'selected' : '' ?>><?= htmlspecialchars((string)$catOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.bos_report.search', 'Pencarian')) ?></label>
                <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('keuangan.bos_report.search_placeholder', 'No. bukti / uraian / penerima'), ENT_QUOTES, 'UTF-8') ?>" class="w-56 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
            </div>
            <div>
                <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.bos_report.rows', 'Baris')) ?></label>
                <select name="limit" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    <?php foreach ([25, 50, 100, 200] as $limOpt): ?>
                        <option value="<?= $limOpt ?>" <?= $limit === $limOpt ? 'selected' : '' ?>><?= htmlspecialchars(__tf('keuangan.bos_report.per_page', ['limit' => $limOpt], ':limit / hal')) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="rounded-xl bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('keuangan.bos_report.apply', 'Terapkan')) ?></button>
            <?php if ($filter_category !== '' || $search !== '' || $limit !== 25): ?>
                <a href="bos_report.php?year=<?= $year ?>" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10"><?= htmlspecialchars(__t('keuangan.bos_report.reset', 'Reset')) ?></a>
            <?php endif; ?>
        </form>

        <table class="bos-table mt-3 w-full min-w-[860px] text-left text-sm">
            <thead class="text-slate-400 uppercase text-[10px]">
                <tr>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_date', 'Tanggal')) ?></th>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_receipt_no', 'No. Bukti')) ?></th>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_description', 'Uraian')) ?></th>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_recipient', 'Penerima')) ?></th>
                    <th class="px-5 py-3"><?= htmlspecialchars(__t('keuangan.bos_report.th_evidence', 'Bukti')) ?></th>
                    <th class="px-5 py-3 text-right"><?= htmlspecialchars(__t('keuangan.bos_report.th_amount', 'Nominal')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 text-slate-200">
            <?php if ($detailError): ?>
                <tr><td colspan="6" class="px-5 py-6 text-center text-rose-300"><?= htmlspecialchars(__t('keuangan.bos_report.detail_error', 'Gagal memuat rincian transaksi. Coba muat ulang halaman.')) ?></td></tr>
            <?php elseif (!$detailRows): ?>
                <tr><td colspan="6" class="px-5 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('keuangan.bos_report.detail_empty', 'Tidak ada transaksi yang sesuai filter.')) ?></td></tr>
            <?php else: foreach ($detailRows as $row): ?>
                <tr>
                    <td class="px-5 py-3 text-xs whitespace-nowrap"><?= htmlspecialchars((string)$row['expense_date']) ?></td>
                    <td class="px-5 py-3 text-xs font-mono"><?= htmlspecialchars((string)$row['expense_no']) ?></td>
                    <td class="px-5 py-3">
                        <div class="font-semibold text-xs"><?= htmlspecialchars((string)$row['title']) ?></div>
                        <div class="text-[11px] text-slate-500"><?= htmlspecialchars((string)$row['category']) ?></div>
                    </td>
                    <td class="px-5 py-3 text-xs"><?= htmlspecialchars((string)($row['recipient'] ?? '-')) ?></td>
                    <td class="px-5 py-3 text-xs">
                        <?php if (!empty($row['receipt_doc'])): ?>
                            <a href="<?= htmlspecialchars(resolveAssetUrl((string)$row['receipt_doc'], '../../')) ?>" target="_blank" rel="noopener" class="text-blue-400 underline hover:text-blue-300">
                                <i class="fa-regular fa-file-lines mr-1"></i><?= htmlspecialchars(__t('keuangan.bos_report.view', 'Lihat')) ?>
                            </a>
                        <?php else: ?>
                            <span class="text-slate-500">&minus;</span>
                        <?php endif; ?>
                    </td>
                    <td class="px-5 py-3 text-right text-xs font-semibold whitespace-nowrap"><?= htmlspecialchars(formatRupiah((float)$row['amount'])) ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
            <?php if ($detailRows): ?>
            <tfoot>
                <tr class="border-t border-white/10 text-xs">
                    <td colspan="5" class="px-5 py-3 text-right font-semibold text-slate-400"><?= htmlspecialchars(__t('keuangan.bos_report.total_filtered', 'Total (filter aktif)')) ?></td>
                    <td class="px-5 py-3 text-right font-bold text-white"><?= htmlspecialchars(formatRupiah($detailTotalAmount)) ?></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>

        <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 print:hidden">
            <div class="text-xs text-slate-500">
                <?= htmlspecialchars(__tf('keuangan.bos_report.showing', ['first' => $detailTotal > 0 ? ($offset + 1) : 0, 'last' => min($detailTotal, $offset + $limit), 'total' => number_format($detailTotal)], 'Menampilkan :first–:last dari :total transaksi')) ?>
            </div>
            <?php if ($detailPages > 1): ?>
                <?php
                    $pageStart = max(1, $page - 2);
                    $pageEnd = min($detailPages, $pageStart + 4);
                    $pageStart = max(1, $pageEnd - 4);
                    $navActive = 'rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white';
                    $navIdle = 'rounded-lg border border-white/10 bg-white/5 px-3 py-1.5 text-xs font-semibold text-slate-300 hover:bg-white/10';
                    $navDisabled = 'rounded-lg border border-white/5 bg-white/5 px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed';
                ?>
                <div class="flex items-center gap-1.5">
                    <a href="<?= htmlspecialchars(bosDetailUrl($page - 1, $year, $filter_category, $search, $limit)) ?>" class="<?= $page > 1 ? $navIdle : $navDisabled ?>" <?= $page > 1 ? '' : 'aria-disabled="true" tabindex="-1"' ?>><?= htmlspecialchars(__t('keuangan.bos_report.previous', 'Sebelumnya')) ?></a>
                    <?php for ($p = $pageStart; $p <= $pageEnd; $p++): ?>
                        <a href="<?= htmlspecialchars(bosDetailUrl($p, $year, $filter_category, $search, $limit)) ?>" class="<?= $p === $page ? $navActive : $navIdle ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <a href="<?= htmlspecialchars(bosDetailUrl($page + 1, $year, $filter_category, $search, $limit)) ?>" class="<?= $page < $detailPages ? $navIdle : $navDisabled ?>" <?= $page < $detailPages ? '' : 'aria-disabled="true" tabindex="-1"' ?>><?= htmlspecialchars(__t('keuangan.bos_report.next', 'Berikutnya')) ?></a>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Tanda tangan: hanya saat dicetak -->
    <div class="hidden print:block mt-8 text-sm" style="page-break-inside: avoid;">
        <div class="mb-6 text-right"><?= htmlspecialchars(__tf('keuangan.bos_report.printed_date', ['date' => $printedDate], 'Dicetak: :date')) ?></div>
        <div class="flex justify-between gap-10">
            <div class="text-center">
                <div><?= htmlspecialchars(__t('keuangan.bos_report.acknowledged_by', 'Mengetahui,')) ?></div>
                <div><?= htmlspecialchars(__t('keuangan.bos_report.headmaster', 'Kepala Sekolah')) ?></div>
                <div class="h-20"></div>
                <div class="font-semibold underline"><?= htmlspecialchars($headmasterName !== '' ? $headmasterName : '................................') ?></div>
                <div class="text-xs">NIP. <?= htmlspecialchars($headmasterNip !== '' ? $headmasterNip : '................................') ?></div>
            </div>
            <div class="text-center">
                <div><?= htmlspecialchars(__t('keuangan.bos_report.prepared_by', 'Disusun oleh,')) ?></div>
                <div><?= htmlspecialchars($treasurerTitle) ?></div>
                <div class="h-20"></div>
                <div class="font-semibold underline"><?= htmlspecialchars($treasurerName) ?></div>
                <div class="text-xs"><?= $treasurerNip !== '' ? 'NIP. ' . htmlspecialchars($treasurerNip) : '&nbsp;' ?></div>
            </div>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
