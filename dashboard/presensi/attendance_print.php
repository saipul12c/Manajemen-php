<?php
/**
 * Cetak Laporan Resmi Rekapitulasi Presensi Siswa (PDF / Print View)
 * Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator', 'guru']);

$school_info = getSchoolSettings($pdo);

$selected_month = $_GET['month'] ?? date('m');
$selected_year  = $_GET['year'] ?? date('Y');
$selected_class = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$selected_type  = ($_GET['type'] ?? 'siswa') === 'gtk' ? 'gtk' : 'siswa';

$months = [
    '01' => __t('date.month.january', 'Januari'), '02' => __t('date.month.february', 'Februari'), '03' => __t('date.month.march', 'Maret'), '04' => __t('date.month.april', 'April'),
    '05' => __t('date.month.may', 'Mei'), '06' => __t('date.month.june', 'Juni'), '07' => __t('date.month.july', 'Juli'), '08' => __t('date.month.august', 'Agustus'),
    '09' => __t('date.month.september', 'September'), '10' => __t('date.month.october', 'Oktober'), '11' => __t('date.month.november', 'November'), '12' => __t('date.month.december', 'Desember')
];
$month_name = $months[$selected_month] ?? $selected_month;

// Ambil info nama kelas jika dipilih
$class_name_filter = __t('presensi.print.all_classes', 'Seluruh Kelas');
if ($selected_class > 0) {
    $stmt_c = $pdo->prepare("SELECT name FROM classes WHERE id = ?");
    $stmt_c->execute([$selected_class]);
    $c_row = $stmt_c->fetch();
    if ($c_row) {
        $class_name_filter = __t('presensi.print.class_prefix', 'Kelas') . " " . $c_row['name'];
    }
}

if ($selected_type === 'gtk') {
    $sql = "
        SELECT 
            u.id as teacher_id,
            u.name as teacher_name,
            u.email,
            u.role,
            COUNT(CASE WHEN ta.status = 'hadir' THEN 1 END) as total_hadir,
            COUNT(CASE WHEN ta.status = 'terlambat' THEN 1 END) as total_terlambat,
            COUNT(CASE WHEN ta.status = 'izin' THEN 1 END) as total_izin,
            COUNT(CASE WHEN ta.status = 'sakit' THEN 1 END) as total_sakit,
            COUNT(CASE WHEN ta.status = 'cuti' THEN 1 END) as total_cuti,
            COUNT(ta.id) as total_days
        FROM users u
        LEFT JOIN teacher_attendance ta ON u.id = ta.teacher_id 
            AND MONTH(ta.date) = ? AND YEAR(ta.date) = ?
        WHERE u.role IN ('guru', 'staf')
        GROUP BY u.id, u.name, u.email, u.role
        ORDER BY u.role DESC, u.name ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$selected_month, $selected_year]);
    $report_rows = $stmt->fetchAll();

    $tot_hadir = 0; $tot_terlambat = 0; $tot_izin = 0; $tot_sakit = 0; $tot_cuti = 0; $tot_records = 0;
    foreach ($report_rows as $r) {
        $tot_hadir += (int)$r['total_hadir'];
        $tot_terlambat += (int)$r['total_terlambat'];
        $tot_izin  += (int)$r['total_izin'];
        $tot_sakit += (int)$r['total_sakit'];
        $tot_cuti  += (int)$r['total_cuti'];
        $tot_records += (int)$r['total_days'];
    }
    $effective_present = $tot_hadir + $tot_terlambat;
    $school_att_rate = $tot_records > 0 ? round(($effective_present / $tot_records) * 100, 1) : 100.0;
} else {
    // Query data rekap presensi per siswa
    $sql = "
        SELECT 
            u.id as student_id,
            u.name as student_name,
            u.nisn,
            u.gender,
            c.name as class_name,
            COUNT(CASE WHEN sa.status IN ('hadir', 'terlambat') THEN 1 END) as total_hadir,
            COUNT(CASE WHEN sa.status = 'sakit' THEN 1 END) as total_sakit,
            COUNT(CASE WHEN sa.status = 'izin' THEN 1 END) as total_izin,
            COUNT(CASE WHEN sa.status = 'alpa' THEN 1 END) as total_alpa,
            COUNT(sa.id) as total_days
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        LEFT JOIN student_attendance sa ON u.id = sa.student_id 
            AND MONTH(sa.date) = ? AND YEAR(sa.date) = ?
        WHERE u.role = 'siswa'
    ";
    $params = [$selected_month, $selected_year];

    if ($selected_class > 0) {
        $sql .= " AND u.class_id = ?";
        $params[] = $selected_class;
    }

    $sql .= " GROUP BY u.id, u.name, u.nisn, u.gender, c.name ORDER BY c.name ASC, u.name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $report_rows = $stmt->fetchAll();

    // Total statistik
    $tot_hadir = 0; $tot_sakit = 0; $tot_izin = 0; $tot_alpa = 0; $tot_records = 0;
    foreach ($report_rows as $r) {
        $tot_hadir += (int)$r['total_hadir'];
        $tot_sakit += (int)$r['total_sakit'];
        $tot_izin  += (int)$r['total_izin'];
        $tot_alpa  += (int)$r['total_alpa'];
        $tot_records += (int)$r['total_days'];
    }
    $school_att_rate = $tot_records > 0 ? round(($tot_hadir / $tot_records) * 100, 1) : 100.0;
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('presensi.print.title', 'Laporan Presensi')) ?> <?= htmlspecialchars($month_name . ' ' . $selected_year) ?> - <?= htmlspecialchars($school_info['school_name']) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <style>
        @page {
            size: A4 portrait;
            margin: 15mm 20mm;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        body {
            font-family: 'Times New Roman', Times, serif;
            color: #111827;
            background-color: #f3f4f6;
            line-height: 1.4;
            font-size: 11pt;
            padding: 20px;
        }
        .page-container {
            max-width: 820px;
            margin: 0 auto;
            background: #ffffff;
            padding: 40px 45px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
            border-radius: 8px;
        }
        .toolbar {
            max-width: 820px;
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
        .btn-back {
            background: rgba(255, 255, 255, 0.1);
            color: #e2e8f0;
        }
        .btn-back:hover {
            background: rgba(255, 255, 255, 0.2);
            color: #ffffff;
        }
        .btn-print {
            background: #2563eb;
            color: #ffffff;
        }
        .btn-print:hover {
            background: #1d4ed8;
        }
        .btn-excel {
            background: #059669;
            color: #ffffff;
        }
        .btn-excel:hover {
            background: #047857;
        }
        
        /* Kop Surat Resmi */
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
        .kop-text {
            flex-grow: 1;
        }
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
            letter-spacing: 0.5px;
        }
        .kop-text p {
            font-size: 9pt;
            color: #333;
            margin-top: 1px;
        }

        .doc-title {
            text-align: center;
            margin-bottom: 20px;
        }
        .doc-title h3 {
            font-size: 13pt;
            font-weight: bold;
            text-decoration: underline;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .doc-title p {
            font-size: 10pt;
            margin-top: 4px;
            font-style: italic;
        }

        .meta-table {
            width: 100%;
            margin-bottom: 18px;
            font-size: 10pt;
        }
        .meta-table td {
            padding: 3px 0;
            vertical-align: top;
        }

        .rekap-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5pt;
            margin-bottom: 20px;
        }
        .rekap-table th, .rekap-table td {
            border: 1px solid #000;
            padding: 6px 8px;
        }
        .rekap-table th {
            background-color: #f1f5f9;
            font-weight: bold;
            text-align: center;
            text-transform: uppercase;
            font-size: 8.5pt;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .font-bold { font-weight: bold; }

        /* Kotak Rekapitulasi */
        .summary-box {
            border: 1px dashed #000;
            padding: 10px 15px;
            margin-bottom: 25px;
            font-size: 9.5pt;
            background: #fafafa;
        }

        /* Tanda Tangan */
        .signature-section {
            display: flex;
            justify-content: space-between;
            margin-top: 30px;
            page-break-inside: avoid;
        }
        .sig-block {
            width: 250px;
            text-align: center;
            font-size: 10pt;
        }
        .sig-space {
            height: 70px;
        }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body {
                background: #ffffff;
                padding: 0;
            }
            .page-container {
                box-shadow: none;
                padding: 0;
                max-width: 100%;
            }
            .toolbar {
                display: none !important;
            }
            .rekap-table th {
                background-color: #f1f5f9 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>

    <!-- Floating Action Bar (Hanya tampil di layar) -->
    <div class="toolbar">
        <div style="display: flex; align-items: center; gap: 8px;">
            <a href="attendance_report.php?month=<?= urlencode($selected_month) ?>&year=<?= urlencode($selected_year) ?>" class="btn-back">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('presensi.print.back', 'Kembali ke Laporan')) ?>
            </a>
            <span style="opacity: 0.6;">|</span>
            <span><?= htmlspecialchars(__t('presensi.print.toolbar_title', 'Laporan Rekapitulasi Presensi')) ?></span>
        </div>
        <div style="display: flex; align-items: center; gap: 10px;">
            <a href="attendance_export.php?month=<?= urlencode($selected_month) ?>&year=<?= urlencode($selected_year) ?>&class_id=<?= $selected_class ?>" class="btn-excel">
                <i class="fa-solid fa-file-excel"></i> <?= htmlspecialchars(__t('presensi.print.download_excel', 'Unduh Excel (.csv)')) ?>
            </a>
            <button onclick="window.print()" class="btn-print">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('presensi.print.print_pdf', 'Cetak / Simpan PDF')) ?>
            </button>
        </div>
    </div>

    <div class="page-container">
        <!-- Kop Surat Lembaga -->
        <div class="kop-surat">
            <?php 
                $clean_att_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                $att_logo_exists = !empty($clean_att_logo) && (strpos($clean_att_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
            ?>
            <div class="kop-logo">
                <?php if ($att_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_att_logo) ?>" alt="<?= htmlspecialchars(__t('presensi.print.logo_alt', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" style="max-height: 70px; max-width: 70px; object-fit: contain;">
                <?php else: ?>
                    <i class="fa-solid fa-graduation-cap"></i>
                <?php endif; ?>
            </div>
            <div class="kop-text">
                <h2><?= htmlspecialchars(__t('presensi.print.header_gov', 'PEMERINTAH DAERAH PROVINSI / DINAS PENDIDIKAN')) ?></h2>
                <h1><?= htmlspecialchars($school_info['school_name'] ?? 'SMA BINA BANGSA NUSANTARA') ?></h1>
                <p><?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan Nasional No. 45') ?> | <?= htmlspecialchars(__t('presensi.print.phone', 'Telp:')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '-') ?></p>
                <p><?= htmlspecialchars(__t('presensi.print.website', 'Website:')) ?> <?= htmlspecialchars($school_info['school_website'] ?? 'https://sekolah.sch.id') ?> | <?= htmlspecialchars(__t('presensi.print.email', 'Email:')) ?> <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?></p>
            </div>
        </div>

        <!-- Judul Dokumen -->
        <div class="doc-title">
            <h3><?= htmlspecialchars(__t('presensi.print.doc_heading', 'LAPORAN REKAPITULASI PRESENSI')) ?> <?= htmlspecialchars($selected_type === 'gtk' ? __t('presensi.print.doc_heading_gtk', 'GURU & TENAGA KEPENDIDIKAN (GTK)') : __t('presensi.print.doc_heading_student', 'SISWA')) ?></h3>
            <p><?= htmlspecialchars(__t('presensi.print.period', 'Periode Bulan:')) ?> <?= htmlspecialchars($month_name . ' ' . $selected_year) ?></p>
        </div>

        <!-- Metadata -->
        <table class="meta-table">
            <tr>
                <td style="width: 15%;"><?= htmlspecialchars(__t('presensi.print.academic_year', 'Tahun Ajaran')) ?></td>
                <td style="width: 35%;">: <strong><?= htmlspecialchars($school_info['academic_year'] ?? '2026/2027 Ganjil') ?></strong></td>
                <td style="width: 15%;"><?= htmlspecialchars($selected_type === 'gtk' ? __t('presensi.print.category', 'Kategori') : __t('presensi.print.class_group', 'Rombel / Kelas')) ?></td>
                <td style="width: 35%;">: <strong><?= $selected_type === 'gtk' ? htmlspecialchars(__t('presensi.print.category_gtk', 'Pendidik & Tenaga Kependidikan')) : htmlspecialchars($class_name_filter) ?></strong></td>
            </tr>
            <tr>
                <td><?= htmlspecialchars(__t('presensi.print.download_date', 'Tanggal Unduh')) ?></td>
                <td>: <?= date('d F Y') ?></td>
                <td><?= htmlspecialchars($selected_type === 'gtk' ? __t('presensi.print.total_employees', 'Total Pegawai') : __t('presensi.print.total_students', 'Total Siswa')) ?></td>
                <td>: <strong><?= count($report_rows) ?> <?= htmlspecialchars($selected_type === 'gtk' ? __t('presensi.print.people_unit', 'Orang') : __t('presensi.print.students_unit', 'Siswa')) ?></strong></td>
            </tr>
        </table>

        <!-- Tabel Rekapitulasi -->
        <table class="rekap-table">
            <thead>
                <?php if ($selected_type === 'gtk'): ?>
                    <tr>
                        <th style="width: 5%;"><?= htmlspecialchars(__t('presensi.print.th_no', 'No')) ?></th>
                        <th style="width: 30%;"><?= htmlspecialchars(__t('presensi.print.th_teacher_name', 'Nama Guru / Pegawai')) ?></th>
                        <th style="width: 18%;"><?= htmlspecialchars(__t('presensi.print.th_role', 'Role / Jabatan')) ?></th>
                        <th style="width: 8%;"><?= htmlspecialchars(__t('presensi.print.th_present', 'Hadir')) ?></th>
                        <th style="width: 8%;"><?= htmlspecialchars(__t('presensi.print.th_late', 'Terlambat')) ?></th>
                        <th style="width: 8%;"><?= htmlspecialchars(__t('presensi.print.th_permission', 'Izin')) ?></th>
                        <th style="width: 8%;"><?= htmlspecialchars(__t('presensi.print.th_sick', 'Sakit')) ?></th>
                        <th style="width: 7%;"><?= htmlspecialchars(__t('presensi.print.th_leave', 'Cuti')) ?></th>
                        <th style="width: 8%;"><?= htmlspecialchars(__t('presensi.print.th_percentage', '% Hadir')) ?></th>
                    </tr>
                <?php else: ?>
                    <tr>
                        <th style="width: 5%;"><?= htmlspecialchars(__t('presensi.print.th_no', 'No')) ?></th>
                        <th style="width: 32%;"><?= htmlspecialchars(__t('presensi.print.th_student_name', 'Nama Siswa')) ?></th>
                        <th style="width: 15%;"><?= htmlspecialchars(__t('presensi.print.th_nisn', 'NISN')) ?></th>
                        <th style="width: 12%;"><?= htmlspecialchars(__t('presensi.print.th_class', 'Kelas')) ?></th>
                        <th style="width: 7%;"><?= htmlspecialchars(__t('presensi.print.th_present', 'Hadir')) ?></th>
                        <th style="width: 7%;"><?= htmlspecialchars(__t('presensi.print.th_sick', 'Sakit')) ?></th>
                        <th style="width: 7%;"><?= htmlspecialchars(__t('presensi.print.th_permission', 'Izin')) ?></th>
                        <th style="width: 7%;"><?= htmlspecialchars(__t('presensi.print.th_absent', 'Alpa')) ?></th>
                        <th style="width: 8%;"><?= htmlspecialchars(__t('presensi.print.th_percentage', '% Hadir')) ?></th>
                    </tr>
                <?php endif; ?>
            </thead>
            <tbody>
                <?php if (empty($report_rows)): ?>
                    <tr>
                        <td colspan="<?= $selected_type === 'gtk' ? '9' : '9' ?>" class="text-center" style="padding: 20px;">
                            <?= htmlspecialchars(__tf('presensi.print.empty', ['period' => $month_name . ' ' . $selected_year], 'Tidak ada data presensi pada periode bulan :period.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php 
                    $no = 1;
                    foreach ($report_rows as $row): 
                        if ($selected_type === 'gtk') {
                            $hadir = (int)$row['total_hadir'];
                            $terlambat = (int)$row['total_terlambat'];
                            $izin  = (int)$row['total_izin'];
                            $sakit = (int)$row['total_sakit'];
                            $cuti  = (int)$row['total_cuti'];
                            $tot   = (int)$row['total_days'];
                            $pct   = $tot > 0 ? round((($hadir + $terlambat) / $tot) * 100, 1) : 100.0;
                    ?>
                        <tr>
                            <td class="text-center"><?= $no++ ?></td>
                            <td><strong><?= htmlspecialchars($row['teacher_name']) ?></strong></td>
                            <td class="text-center"><?= ucfirst(htmlspecialchars($row['role'])) ?></td>
                            <td class="text-center"><?= $hadir ?></td>
                            <td class="text-center"><?= $terlambat ?></td>
                            <td class="text-center"><?= $izin ?></td>
                            <td class="text-center"><?= $sakit ?></td>
                            <td class="text-center"><?= $cuti ?></td>
                            <td class="text-center font-bold"><?= number_format($pct, 1) ?>%</td>
                        </tr>
                    <?php 
                        } else {
                            $hadir = (int)$row['total_hadir'];
                            $sakit = (int)$row['total_sakit'];
                            $izin  = (int)$row['total_izin'];
                            $alpa  = (int)$row['total_alpa'];
                            $tot   = (int)$row['total_days'];
                            $pct   = $tot > 0 ? round(($hadir / $tot) * 100, 1) : 100.0;
                    ?>
                        <tr>
                            <td class="text-center"><?= $no++ ?></td>
                            <td><strong><?= htmlspecialchars($row['student_name']) ?></strong></td>
                            <td class="text-center" style="font-family: monospace; font-size: 8.5pt;"><?= htmlspecialchars($row['nisn'] ?: '-') ?></td>
                            <td class="text-center"><?= htmlspecialchars($row['class_name'] ?? __t('presensi.export.class_regular', 'Reguler')) ?></td>
                            <td class="text-center"><?= $hadir ?></td>
                            <td class="text-center"><?= $sakit ?></td>
                            <td class="text-center"><?= $izin ?></td>
                            <td class="text-center" style="<?= $alpa > 0 ? 'font-weight:bold; color:#b91c1c;' : '' ?>"><?= $alpa ?></td>
                            <td class="text-center font-bold"><?= number_format($pct, 1) ?>%</td>
                        </tr>
                    <?php 
                        }
                    endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <?php if ($selected_type === 'gtk'): ?>
                    <tr style="background: #f8fafc; font-weight: bold;">
                        <td colspan="3" class="text-center"><?= htmlspecialchars(__t('presensi.print.total', 'TOTAL KESELURUHAN')) ?></td>
                        <td class="text-center"><?= $tot_hadir ?></td>
                        <td class="text-center"><?= $tot_terlambat ?></td>
                        <td class="text-center"><?= $tot_izin ?></td>
                        <td class="text-center"><?= $tot_sakit ?></td>
                        <td class="text-center"><?= $tot_cuti ?></td>
                        <td class="text-center"><?= number_format($school_att_rate, 1) ?>%</td>
                    </tr>
                <?php else: ?>
                    <tr style="background: #f8fafc; font-weight: bold;">
                        <td colspan="4" class="text-center"><?= htmlspecialchars(__t('presensi.print.total', 'TOTAL KESELURUHAN')) ?></td>
                        <td class="text-center"><?= $tot_hadir ?></td>
                        <td class="text-center"><?= $tot_sakit ?></td>
                        <td class="text-center"><?= $tot_izin ?></td>
                        <td class="text-center"><?= $tot_alpa ?></td>
                        <td class="text-center"><?= number_format($school_att_rate, 1) ?>%</td>
                    </tr>
                <?php endif; ?>
            </tfoot>
        </table>

        <!-- Ringkasan Statistik -->
        <div class="summary-box">
            <strong><?= htmlspecialchars(__t('presensi.print.summary_title', 'Catatan Ringkasan Kehadiran')) ?> <?= htmlspecialchars($selected_type === 'gtk' ? __t('presensi.print.summary_gtk', 'Pendidik & Tenaga Kependidikan') : __t('presensi.print.summary_student', 'Siswa')) ?>:</strong>
            <ul style="margin-left: 18px; margin-top: 4px;">
                <li><?= htmlspecialchars(__t('presensi.print.avg_rate', 'Rata-rata Tingkat Kehadiran:')) ?> <strong><?= number_format($school_att_rate, 1) ?>%</strong></li>
                <?php if ($selected_type === 'gtk'): ?>
                    <li><?= htmlspecialchars(__t('presensi.print.acc_present', 'Akumulasi Hadir Tepat:')) ?> <strong><?= $tot_hadir ?></strong> <?= htmlspecialchars(__t('presensi.print.times', 'kali')) ?> | <?= htmlspecialchars(__t('presensi.print.acc_late', 'Terlambat:')) ?> <strong><?= $tot_terlambat ?></strong> <?= htmlspecialchars(__t('presensi.print.times', 'kali')) ?> | <?= htmlspecialchars(__t('presensi.print.acc_permission_leave', 'Izin/Cuti:')) ?> <strong><?= $tot_izin + $tot_cuti ?></strong> <?= htmlspecialchars(__t('presensi.print.times', 'kali')) ?></li>
                    <li><?= htmlspecialchars(__t('presensi.print.valid_gtk', 'Laporan ini sah digunakan sebagai arsip evaluasi kinerja pegawai oleh Kepala Sekolah dan Yayasan / Dinas Pendidikan.')) ?></li>
                <?php else: ?>
                    <li><?= htmlspecialchars(__t('presensi.print.acc_sick', 'Akumulasi Hari Sakit:')) ?> <strong><?= $tot_sakit ?></strong> <?= htmlspecialchars(__t('presensi.print.times', 'kali')) ?> | <?= htmlspecialchars(__t('presensi.print.acc_permission', 'Izin:')) ?> <strong><?= $tot_izin ?></strong> <?= htmlspecialchars(__t('presensi.print.times', 'kali')) ?> | <?= htmlspecialchars(__t('presensi.print.acc_absent', 'Alpa:')) ?> <strong><?= $tot_alpa ?></strong> <?= htmlspecialchars(__t('presensi.print.times', 'kali')) ?></li>
                    <li><?= htmlspecialchars(__t('presensi.print.valid_student', 'Laporan ini sah digunakan sebagai arsip evaluasi ketertiban siswa oleh Bagian Bimbingan Konseling dan Dinas Pendidikan.')) ?></li>
                <?php endif; ?>
            </ul>
            </ul>
        </div>

        <!-- Tanda Tangan Resmi & TTE -->
        <div style="display: flex; justify-content: space-between; align-items: flex-end; margin-top: 30px; page-break-inside: avoid;">
            <div>
                <p style="font-size: 9.5pt; color: #475569; margin-bottom: 4px; text-align: center;"><?= htmlspecialchars(__t('presensi.print.signature_note', 'Mengetahui / Memeriksa,')) ?></p>
                <?= renderOfficialSignatureHtml($pdo, 'tu_head', [
                    'doc_type' => 'REKAP_PRESENSI',
                    'doc_num' => "LAP-ABS/{$filter_year}" . ($filter_month ? "/{$filter_month}" : ""),
                    'doc_title' => __t('presensi.print.doc_title', 'Laporan Rekapitulasi Presensi Kehadiran Siswa'),
                    'show_city_date' => false,
                    'align' => 'center'
                ]) ?>
            </div>

            <div>
                <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                    'doc_type' => 'REKAP_PRESENSI',
                    'doc_num' => "LAP-ABS/{$filter_year}" . ($filter_month ? "/{$filter_month}" : ""),
                    'doc_title' => __t('presensi.print.doc_title', 'Laporan Rekapitulasi Presensi Kehadiran Siswa'),
                    'show_city_date' => true,
                    'align' => 'center'
                ]) ?>
            </div>
        </div>
    </div>

</body>
</html>
