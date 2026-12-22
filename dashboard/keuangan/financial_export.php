<?php
/**
 * Export Laporan Keuangan Sekolah ke Format Excel / CSV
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

$month_name_str = !empty($filter_month) ? ($months[$filter_month] ?? $filter_month) : "Semua_Bulan";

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

$filename = "Laporan_Keuangan_{$month_name_str}_{$filter_year}_" . date('Ymd_His') . ".csv";

// Header download CSV
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// UTF-8 BOM untuk kompatibilitas penuh Microsoft Excel
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Metadata Dokumen
fputcsv($output, [__t('keuangan.export.report_title', 'LAPORAN KEUANGAN & REKAPITULASI TAGIHAN SPP SISWA')]);
fputcsv($output, [__t('keuangan.export.institution_name', 'Nama Lembaga'), $school_info['school_name'] ?? 'SMA Bina Bangsa Nusantara']);
fputcsv($output, [__t('keuangan.export.period_filter', 'Periode Filter'), ($month_labels[(int)$filter_month] ?? __t('keuangan.export.all_months', 'Semua Bulan')) . ' ' . $filter_year]);
fputcsv($output, [__t('keuangan.export.status_filter', 'Filter Status'), !empty($filter_status) ? ucfirst(str_replace('_', ' ', $filter_status)) : __t('keuangan.export.all_status', 'Semua Status')]);
fputcsv($output, [__t('keuangan.export.class_filter', 'Filter Kelas'), $filter_class > 0 ? __tf('keuangan.export.class_id', ['id' => $filter_class], 'ID Kelas :id') : __t('keuangan.export.all_classes', 'Semua Kelas')]);
fputcsv($output, [__t('keuangan.export.download_date', 'Tanggal Unduh'), date('d/m/Y H:i:s') . ' WIB']);
fputcsv($output, [__t('keuangan.export.officer', 'Petugas / Bendahara'), $_SESSION['user_name'] ?? __t('keuangan.export.default_staff', 'Staf')]);
fputcsv($output, []); // Baris Kosong

// Baris Judul Kolom
fputcsv($output, [
    __t('keuangan.export.col_no', 'No'),
    __t('keuangan.export.col_student', 'Nama Lengkap Siswa'),
    'NISN',
    __t('keuangan.export.col_class', 'Kelas / Rombel'),
    __t('keuangan.export.col_bill_title', 'Judul Tagihan'),
    __t('keuangan.export.col_period', 'Periode Tagihan'),
    __t('keuangan.export.col_bill_amount', 'Nominal Tagihan (Rp)'),
    __t('keuangan.export.col_due_date', 'Jatuh Tempo'),
    __t('keuangan.export.col_status', 'Status Pembayaran'),
    __t('keuangan.export.col_method', 'Metode Pembayaran'),
    __t('keuangan.export.col_paid_date', 'Tanggal Bayar'),
    __t('keuangan.export.col_verifier', 'Petugas Verifikasi')
]);

$no = 1;
$tot_billed = 0;
$tot_collected = 0;
$tot_pending = 0;

foreach ($bills as $b) {
    $amt = (float)$b['amount'];
    $tot_billed += $amt;

    if ($b['status'] === 'lunas') {
        $tot_collected += $amt;
        $status_label = __t('keuangan.export.status_paid', 'Lunas');
    } elseif ($b['status'] === 'menunggu_verifikasi') {
        $tot_pending += $amt;
        $status_label = __t('keuangan.export.status_pending', 'Menunggu Verifikasi');
    } else {
        $tot_pending += $amt;
        $status_label = __t('keuangan.export.status_unpaid', 'Belum Lunas');
    }

    fputcsv($output, array_map('sanitizeCsvCell', [
        $no++,
        $b['student_name'],
        "'" . ($b['nisn'] ?: '-'),
        $b['class_name'] ?? __t('keuangan.export.class_regular', 'Reguler'),
        $b['title'],
        $b['month_period'] ?: '-',
        $amt,
        date('d/m/Y', strtotime($b['due_date'])),
        $status_label,
        !empty($b['payment_method']) ? strtoupper(str_replace('_', ' ', $b['payment_method'])) : '-',
        !empty($b['payment_date']) ? date('d/m/Y', strtotime($b['payment_date'])) : '-',
        $b['verifier_name'] ?? '-'
    ]));
}

// Baris Ringkasan Akumulasi
fputcsv($output, []);
$rate = $tot_billed > 0 ? round(($tot_collected / $tot_billed) * 100, 1) : 0.0;

fputcsv($output, [__t('keuangan.export.summary_title', 'RINGKASAN REKAPITULASI KEUANGAN')]);
fputcsv($output, [__t('keuangan.export.summary_billed', 'Total Tagihan Diterbitkan'), 'Rp ' . number_format($tot_billed, 0, ',', '.')]);
fputcsv($output, [__t('keuangan.export.summary_collected', 'Total Kas Masuk Terverifikasi'), 'Rp ' . number_format($tot_collected, 0, ',', '.')]);
fputcsv($output, [__t('keuangan.export.summary_pending', 'Total Piutang / Belum Lunas'), 'Rp ' . number_format($tot_pending, 0, ',', '.')]);
fputcsv($output, [__t('keuangan.export.summary_rate', 'Rasio Kolektibilitas Kas'), number_format($rate, 1) . '%']);

fclose($output);
exit;
