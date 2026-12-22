<?php
/**
 * Cetak Laporan Resmi Keuangan & Rekap Kas SPP (PDF / Print View)
 * Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator']);
requireStaffCapability('finance.bookkeeping');

$school_info = getSchoolSettings($pdo);

$filter_month = trim($_GET['month'] ?? '');
$filter_year  = trim($_GET['year'] ?? date('Y'));
$filter_class = (int)($_GET['class_id'] ?? 0);
$filter_status = trim($_GET['status'] ?? '');

$months = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

// Nama bulan untuk tampilan; $months di atas tetap dipakai untuk pencocokan data.
$month_labels = i18nMonthNames();

$month_name_str = !empty($filter_month) ? ($month_labels[(int)$filter_month] ?? $filter_month) : __t('keuangan.print.all_months', 'Seluruh Bulan');

$class_name_filter = __t('keuangan.print.all_classes', 'Seluruh Kelas');
if ($filter_class > 0) {
    $stmt_c = $pdo->prepare("SELECT name FROM classes WHERE id = ?");
    $stmt_c->execute([$filter_class]);
    $c_row = $stmt_c->fetch();
    if ($c_row) {
        $class_name_filter = __t('keuangan.print.class_prefix', 'Kelas') . ' ' . $c_row['name'];
    }
}

$sql = "
    SELECT b.*, 
           u.name as student_name, u.nisn, u.gender, c.name as class_name,
           p.amount_paid, p.payment_method, p.payment_date, p.verified_at,
           vf.name as verifier_name
    FROM student_bills b
    JOIN users u ON b.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN (
        SELECT bp.bill_id,
               SUM(bp.amount_paid) AS amount_paid,
               SUBSTRING_INDEX(GROUP_CONCAT(bp.payment_method ORDER BY bp.id DESC SEPARATOR ','), ',', 1) AS payment_method,
               MAX(bp.payment_date) AS payment_date,
               MAX(bp.verified_at) AS verified_at,
               CAST(SUBSTRING_INDEX(GROUP_CONCAT(bp.verified_by ORDER BY bp.id DESC SEPARATOR ','), ',', 1) AS UNSIGNED) AS verified_by
        FROM bill_payments bp
        WHERE bp.status = 'diterima'
        GROUP BY bp.bill_id
    ) p ON p.bill_id = b.id
    LEFT JOIN users vf ON p.verified_by = vf.id
    WHERE 1=1
";
$params = [];

if ($filter_class > 0) {
    $sql .= " AND u.class_id = ?";
    $params[] = $filter_class;
}

if (!empty($filter_status)) {
    $sql .= " AND b.status = ?";
    $params[] = $filter_status;
}

if (!empty($filter_month)) {
    $sql .= " AND (b.month_period LIKE ? OR MONTH(b.due_date) = ?)";
    $month_str = "%" . ($months[$filter_month] ?? '') . "%";
    $params[] = $month_str;
    $params[] = (int)$filter_month;
}

if (!empty($filter_year)) {
    $sql .= " AND YEAR(b.due_date) = ?";
    $params[] = (int)$filter_year;
}

$sql .= " ORDER BY b.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bills = $stmt->fetchAll();

$tot_billed = 0;
$tot_collected = 0;
$tot_pending = 0;

foreach ($bills as $b) {
    $amt = (float)$b['amount'];
    $tot_billed += $amt;
    if ($b['status'] === 'lunas') {
        $tot_collected += $amt;
    } else {
        $tot_pending += $amt;
    }
}
$rate = $tot_billed > 0 ? round(($tot_collected / $tot_billed) * 100, 1) : 0.0;
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('keuangan.print.page_title', 'Laporan Keuangan')) ?> <?= htmlspecialchars($month_name_str . ' ' . $filter_year) ?> - <?= htmlspecialchars($school_info['school_name']) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <style>
        @page {
            size: A4 portrait;
            margin: 15mm 20mm;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Times New Roman', Times, serif;
            color: #111827;
            background-color: #f3f4f6;
            line-height: 1.4;
            font-size: 10.5pt;
            padding: 20px;
        }
        .page-container {
            max-width: 840px;
            margin: 0 auto;
            background: #ffffff;
            padding: 40px 45px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
            border-radius: 8px;
        }
        .toolbar {
            max-width: 840px;
            margin: 0 auto 16px auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #0f172a;
            padding: 12px 20px;
            border-radius: 12px;
            color: #ffffff;
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 13px;
        }
        .toolbar a, .toolbar button {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 13px;
            cursor: pointer;
            text-decoration: none;
            border: none;
            transition: all 0.15s ease;
        }
        .btn-back { background: rgba(255, 255, 255, 0.1); color: #e2e8f0; }
        .btn-back:hover { background: rgba(255, 255, 255, 0.2); color: #ffffff; }
        .btn-print { background: #2563eb; color: #ffffff; }
        .btn-print:hover { background: #1d4ed8; }
        .btn-excel { background: #059669; color: #ffffff; }
        .btn-excel:hover { background: #047857; }

        /* Kop Surat */
        .kop-surat {
            display: flex;
            align-items: center;
            border-bottom: 3px double #000;
            padding-bottom: 12px;
            margin-bottom: 20px;
            text-align: center;
        }
        .kop-logo {
            width: 70px;
            height: 70px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 38px;
            border-radius: 12px;
            background: #f1f5f9;
            margin-right: 15px;
            flex-shrink: 0;
        }
        .kop-text { flex-grow: 1; }
        .kop-text h2 {
            font-size: 11pt;
            font-weight: normal;
            letter-spacing: 1px;
            text-transform: uppercase;
        }
        .kop-text h1 {
            font-size: 16pt;
            font-weight: bold;
            text-transform: uppercase;
            margin: 2px 0;
        }
        .kop-text p { font-size: 9pt; color: #333; }

        .doc-title { text-align: center; margin-bottom: 20px; }
        .doc-title h3 {
            font-size: 13pt;
            font-weight: bold;
            text-decoration: underline;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .doc-title p { font-size: 10pt; margin-top: 4px; font-style: italic; }

        .meta-table { width: 100%; margin-bottom: 16px; font-size: 9.5pt; }
        .meta-table td { padding: 3px 0; vertical-align: top; }

        .finance-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9pt;
            margin-bottom: 20px;
        }
        .finance-table th, .finance-table td {
            border: 1px solid #000;
            padding: 6px 8px;
        }
        .finance-table th {
            background-color: #f1f5f9;
            font-weight: bold;
            text-align: center;
            text-transform: uppercase;
            font-size: 8.5pt;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .font-bold { font-weight: bold; }

        .summary-box {
            border: 1px dashed #000;
            padding: 12px 15px;
            margin-bottom: 25px;
            font-size: 9.5pt;
            background: #fafafa;
        }

        .signature-section {
            display: flex;
            justify-content: space-between;
            margin-top: 30px;
            page-break-inside: avoid;
        }
        .sig-block { width: 250px; text-align: center; font-size: 10pt; }
        .sig-space { height: 70px; }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body { background: #ffffff; padding: 0; }
            .page-container { box-shadow: none; padding: 0; max-width: 100%; }
            .toolbar { display: none !important; }
            .finance-table th {
                background-color: #f1f5f9 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>

    <!-- Floating Action Bar -->
    <div class="toolbar">
        <div style="display: flex; align-items: center; gap: 8px;">
            <a href="financial_report.php" class="btn-back">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('keuangan.print.back', 'Kembali ke Laporan')) ?>
            </a>
            <span style="opacity: 0.6;">|</span>
            <span><?= htmlspecialchars(__t('keuangan.print.toolbar_sub', 'Dokumen Rekapitulasi Keuangan Kas Sekolah')) ?></span>
        </div>
        <div style="display: flex; align-items: center; gap: 10px;">
            <a href="financial_export.php?month=<?= urlencode($filter_month) ?>&year=<?= urlencode($filter_year) ?>&class_id=<?= $filter_class ?>&status=<?= urlencode($filter_status) ?>" class="btn-excel">
                <i class="fa-solid fa-file-arrow-down"></i> <?= htmlspecialchars(__t('keuangan.print.download_excel', 'Unduh Excel (.csv)')) ?>
            </a>
            <button onclick="window.print()" class="btn-print">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('keuangan.print.print_pdf', 'Cetak / Simpan PDF')) ?>
            </button>
        </div>
    </div>

    <div class="page-container">
        <!-- Kop Surat -->
        <div class="kop-surat">
            <?php 
                $clean_fin_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                $fin_logo_exists = !empty($clean_fin_logo) && (strpos($clean_fin_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
            ?>
            <div class="kop-logo">
                <?php if ($fin_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_fin_logo) ?>" alt="Logo" style="max-height: 70px; max-width: 70px; object-fit: contain;">
                <?php else: ?>
                    <i class="fa-solid fa-graduation-cap"></i>
                <?php endif; ?>
            </div>
            <div class="kop-text">
                <h2><?= htmlspecialchars(__t('keuangan.print.gov_header', 'PEMERINTAH DAERAH PROVINSI / DINAS PENDIDIKAN')) ?></h2>
                <h1><?= htmlspecialchars($school_info['school_name'] ?? 'SMA BINA BANGSA NUSANTARA') ?></h1>
                <p><?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan Nasional No. 45') ?> | <?= htmlspecialchars(__t('keuangan.print.phone', 'Telp:')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '-') ?></p>
                <p><?= htmlspecialchars(__t('keuangan.print.website', 'Website:')) ?> <?= htmlspecialchars($school_info['school_website'] ?? 'https://sekolah.sch.id') ?> | <?= htmlspecialchars(__t('keuangan.print.email', 'Email:')) ?> <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?></p>
            </div>
        </div>

        <!-- Judul -->
        <div class="doc-title">
            <h3><?= htmlspecialchars(__t('keuangan.print.doc_title', 'LAPORAN REKAPITULASI PENERIMAAN KAS & TAGIHAN SISWA')) ?></h3>
            <p><?= htmlspecialchars(__tf('keuangan.print.period', ['period' => $month_name_str . ' ' . $filter_year], 'Periode: :period')) ?></p>
        </div>

        <!-- Metadata -->
        <table class="meta-table">
            <tr>
                <td style="width: 15%;"><?= htmlspecialchars(__t('keuangan.print.academic_year', 'Tahun Ajaran')) ?></td>
                <td style="width: 35%;">: <strong><?= htmlspecialchars($school_info['academic_year'] ?? '2026/2027 Ganjil') ?></strong></td>
                <td style="width: 15%;"><?= htmlspecialchars(__t('keuangan.print.class_group', 'Rombel / Kelas')) ?></td>
                <td style="width: 35%;">: <strong><?= htmlspecialchars($class_name_filter) ?></strong></td>
            </tr>
            <tr>
                <td><?= htmlspecialchars(__t('keuangan.print.print_date', 'Tanggal Cetak')) ?></td>
                <td>: <?= date('j') . ' ' . htmlspecialchars($month_labels[(int)date('n')]) . ' ' . date('Y') ?></td>
                <td><?= htmlspecialchars(__t('keuangan.print.status_filter', 'Filter Status')) ?></td>
                <td>: <strong><?= !empty($filter_status) ? ucfirst(str_replace('_', ' ', $filter_status)) : htmlspecialchars(__t('keuangan.print.all_transactions', 'Semua Transaksi')) ?></strong></td>
            </tr>
        </table>

        <!-- Tabel Transaksi -->
        <table class="finance-table">
            <thead>
                <tr>
                    <th style="width: 5%;"><?= htmlspecialchars(__t('keuangan.print.th_no', 'No')) ?></th>
                    <th style="width: 25%;"><?= htmlspecialchars(__t('keuangan.print.th_student', 'Nama Siswa')) ?></th>
                    <th style="width: 12%;"><?= htmlspecialchars(__t('keuangan.print.th_class', 'Kelas')) ?></th>
                    <th style="width: 26%;"><?= htmlspecialchars(__t('keuangan.print.th_bill_desc', 'Uraian Tagihan')) ?></th>
                    <th style="width: 16%;"><?= htmlspecialchars(__t('keuangan.print.th_amount', 'Nominal (Rp)')) ?></th>
                    <th style="width: 16%;"><?= htmlspecialchars(__t('keuangan.print.th_status', 'Status')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($bills)): ?>
                    <tr>
                        <td colspan="6" class="text-center" style="padding: 20px;">
                            <?= htmlspecialchars(__t('keuangan.print.empty', 'Tidak ada data transaksi keuangan pada periode ini.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($bills as $idx => $b): ?>
                        <tr>
                            <td class="text-center"><?= $idx + 1 ?></td>
                            <td>
                                <strong><?= htmlspecialchars($b['student_name']) ?></strong>
                                <span style="font-size: 8pt; color: #555; display: block; font-family: monospace;">NISN: <?= htmlspecialchars($b['nisn'] ?: '-') ?></span>
                            </td>
                            <td class="text-center"><?= htmlspecialchars($b['class_name'] ?? __t('keuangan.print.class_regular', 'Reguler')) ?></td>
                            <td>
                                <?= htmlspecialchars($b['title']) ?>
                                <?php if (!empty($b['payment_date'])): ?>
                                    <span style="font-size: 7.5pt; color: #444; display: block;"><?= htmlspecialchars(__t('keuangan.print.paid', 'Bayar:')) ?> <?= date('d/m/Y', strtotime($b['payment_date'])) ?> (<?= strtoupper(str_replace('_', ' ', $b['payment_method'])) ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right font-bold" style="font-family: monospace;">
                                <?= number_format((float)$b['amount'], 0, ',', '.') ?>
                            </td>
                            <td class="text-center">
                                <?php if ($b['status'] === 'lunas'): ?>
                                    <strong style="color: #15803d;"><?= htmlspecialchars(__t('keuangan.print.status_paid', 'LUNAS')) ?></strong>
                                <?php elseif ($b['status'] === 'menunggu_verifikasi'): ?>
                                    <strong style="color: #b45309;"><?= htmlspecialchars(__t('keuangan.print.status_verified', 'VERIFIKASI')) ?></strong>
                                <?php else: ?>
                                    <strong style="color: #b91c1c;"><?= htmlspecialchars(__t('keuangan.print.status_overdue', 'TERTUNGGAK')) ?></strong>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <tr style="background: #f8fafc; font-weight: bold;">
                    <td colspan="4" class="text-center"><?= htmlspecialchars(__t('keuangan.print.total_all_bills', 'TOTAL KESELURUHAN TAGIHAN')) ?></td>
                    <td class="text-right" style="font-family: monospace;">Rp <?= number_format($tot_billed, 0, ',', '.') ?></td>
                    <td class="text-center"><?= htmlspecialchars(__tf('keuangan.print.data_count', ['count' => count($bills)], ':count Data')) ?></td>
                </tr>
            </tfoot>
        </table>

        <!-- Ringkasan Keuangan Box -->
        <div class="summary-box">
            <strong><?= htmlspecialchars(__t('keuangan.print.summary_title', 'Rekapitulasi Arus Kas Penerimaan:')) ?></strong>
            <table style="width: 100%; margin-top: 6px; font-size: 9.5pt;">
                <tr>
                    <td style="width: 33%;">1. <?= htmlspecialchars(__t('keuangan.print.sum_collected', 'Total Kas Masuk (Lunas):')) ?></td>
                    <td style="width: 67%;"><strong>Rp <?= number_format($tot_collected, 0, ',', '.') ?></strong></td>
                </tr>
                <tr>
                    <td>2. <?= htmlspecialchars(__t('keuangan.print.sum_receivable', 'Total Piutang (Tertunggak):')) ?></td>
                    <td><strong style="color: #b91c1c;">Rp <?= number_format($tot_pending, 0, ',', '.') ?></strong></td>
                </tr>
                <tr>
                    <td>3. <?= htmlspecialchars(__t('keuangan.print.sum_rate', 'Tingkat Kolektibilitas Kas:')) ?></td>
                    <td><strong><?= number_format($rate, 1) ?>%</strong></td>
                </tr>
            </table>
        </div>

        <!-- Tanda Tangan Resmi & TTE -->
        <div style="display: flex; justify-content: space-between; align-items: flex-end; margin-top: 30px; page-break-inside: avoid;">
            <div>
                <p style="font-size: 9.5pt; color: #475569; margin-bottom: 4px; text-align: center;"><?= htmlspecialchars(__t('keuangan.print.checking', 'Mengetahui / Memeriksa,')) ?></p>
                <?= renderOfficialSignatureHtml($pdo, 'treasurer', [
                    'doc_type' => 'LAPORAN_KEUANGAN',
                    'doc_num' => "LAP-KEU/{$filter_year}" . ($filter_month ? "/{$filter_month}" : ""),
                    'doc_title' => __t('keuangan.print.signature_doc_title', 'Laporan Rekapitulasi Keuangan Sekolah'),
                    'show_city_date' => false,
                    'align' => 'center'
                ]) ?>
            </div>

            <div>
                <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                    'doc_type' => 'LAPORAN_KEUANGAN',
                    'doc_num' => "LAP-KEU/{$filter_year}" . ($filter_month ? "/{$filter_month}" : ""),
                    'doc_title' => __t('keuangan.print.signature_doc_title', 'Laporan Rekapitulasi Keuangan Sekolah'),
                    'show_city_date' => true,
                    'align' => 'center'
                ]) ?>
            </div>
        </div>
    </div>

</body>
</html>
