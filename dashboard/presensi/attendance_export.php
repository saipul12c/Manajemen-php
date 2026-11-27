<?php
/**
 * Export Rekapitulasi Presensi Siswa & GTK ke Format Excel / CSV
 * Manajemen-PHP
 */
session_start();
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator', 'guru']);

$school_info = getSchoolSettings($pdo);

$selected_month = $_GET['month'] ?? date('m');
$selected_year  = $_GET['year'] ?? date('Y');
$selected_class = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$selected_type  = ($_GET['type'] ?? 'siswa') === 'gtk' ? 'gtk' : 'siswa';

$months = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];
$month_name = $months[$selected_month] ?? $selected_month;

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
            COUNT(ta.id) as total_records
        FROM users u
        LEFT JOIN teacher_attendance ta ON u.id = ta.teacher_id 
            AND MONTH(ta.date) = ? AND YEAR(ta.date) = ?
        WHERE u.role IN ('guru', 'staf')
        GROUP BY u.id, u.name, u.email, u.role
        ORDER BY u.role DESC, u.name ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$selected_month, $selected_year]);
    $rows = $stmt->fetchAll();

    $filename = "Rekap_Presensi_GTK_Pegawai_{$month_name}_{$selected_year}_" . date('Ymd_His') . ".csv";
} else {
    $sql = "
        SELECT 
            u.id as student_id,
            u.name as student_name,
            u.nisn,
            u.gender,
            c.name as class_name,
            COUNT(CASE WHEN sa.status = 'hadir' THEN 1 END) as total_hadir,
            COUNT(CASE WHEN sa.status = 'sakit' THEN 1 END) as total_sakit,
            COUNT(CASE WHEN sa.status = 'izin' THEN 1 END) as total_izin,
            COUNT(CASE WHEN sa.status = 'alpa' THEN 1 END) as total_alpa,
            COUNT(sa.id) as total_records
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
    $rows = $stmt->fetchAll();

    $class_label = $selected_class > 0 ? "Kelas_" . $selected_class : "Semua_Kelas";
    $filename = "Rekap_Presensi_Siswa_{$month_name}_{$selected_year}_{$class_label}_" . date('Ymd_His') . ".csv";
}

// Header download CSV
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// UTF-8 BOM untuk kompatibilitas penuh Microsoft Excel
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Metadata Laporan
if ($selected_type === 'gtk') {
    fputcsv($output, ['LAPORAN REKAPITULASI PRESENSI GURU & TENAGA KEPENDIDIKAN (GTK)']);
    fputcsv($output, ['Nama Lembaga', $school_info['school_name'] ?? 'Sekolah Menengah Terpadu']);
    fputcsv($output, ['Alamat', $school_info['school_address'] ?? '-']);
    fputcsv($output, ['Periode', "Bulan {$month_name} {$selected_year}"]);
    fputcsv($output, ['Kategori', 'Pendidik & Karyawan TU / Staff']);
    fputcsv($output, ['Tanggal Unduh', date('d/m/Y H:i:s') . ' WIB']);
    fputcsv($output, ['Petugas TU', $_SESSION['user_name'] ?? 'Staf']);
    fputcsv($output, []); // Baris kosong

    fputcsv($output, [
        'No',
        'Nama Guru / Pegawai',
        'Email',
        'Jabatan / Role',
        'Total Hadir Tepat (H)',
        'Total Terlambat (T)',
        'Total Izin (I)',
        'Total Sakit (S)',
        'Total Cuti (C)',
        'Total Catatan Hari',
        'Persentase Kehadiran (%)',
        'Status Kedisiplinan'
    ]);

    $no = 1;
    $sum_hadir = 0; $sum_terlambat = 0; $sum_izin = 0; $sum_sakit = 0; $sum_cuti = 0;

    foreach ($rows as $r) {
        $hadir = (int)$r['total_hadir'];
        $terlambat = (int)$r['total_terlambat'];
        $izin  = (int)$r['total_izin'];
        $sakit = (int)$r['total_sakit'];
        $cuti  = (int)$r['total_cuti'];
        $tot   = (int)$r['total_records'];

        $sum_hadir += $hadir;
        $sum_terlambat += $terlambat;
        $sum_izin  += $izin;
        $sum_sakit += $sakit;
        $sum_cuti  += $cuti;

        $eff = $hadir + $terlambat;
        $pct = $tot > 0 ? round(($eff / $tot) * 100, 1) : 100.0;
        $status_ket = ($pct >= 90) ? 'Sangat Baik' : (($pct >= 80) ? 'Baik' : 'Perlu Evaluasi');

        fputcsv($output, array_map('sanitizeCsvCell', [
            $no++,
            $r['teacher_name'],
            $r['email'],
            ucfirst($r['role']),
            $hadir,
            $terlambat,
            $izin,
            $sakit,
            $cuti,
            $tot,
            $pct . '%',
            $status_ket
        ]));
    }
} else {
    fputcsv($output, ['LAPORAN REKAPITULASI PRESENSI SISWA']);
    fputcsv($output, ['Nama Lembaga', $school_info['school_name'] ?? 'Sekolah Menengah Terpadu']);
    fputcsv($output, ['Alamat', $school_info['school_address'] ?? '-']);
    fputcsv($output, ['Periode', "Bulan {$month_name} {$selected_year}"]);
    fputcsv($output, ['Filter Rombel', $selected_class > 0 ? "ID Kelas {$selected_class}" : "Semua Kelas"]);
    fputcsv($output, ['Tanggal Unduh', date('d/m/Y H:i:s') . ' WIB']);
    fputcsv($output, ['Petugas Ekspor', $_SESSION['user_name'] ?? 'Staf']);
    fputcsv($output, []); // Baris kosong

    fputcsv($output, [
        'No',
        'Nama Lengkap Siswa',
        'NISN',
        'L/P',
        'Kelas / Rombel',
        'Total Hadir (H)',
        'Total Sakit (S)',
        'Total Izin (I)',
        'Total Alpa (A)',
        'Total Catatan Hari',
        'Persentase Kehadiran (%)',
        'Status Keterangan'
    ]);

    $no = 1;
    $sum_hadir = 0; $sum_sakit = 0; $sum_izin = 0; $sum_alpa = 0;

    foreach ($rows as $r) {
        $hadir = (int)$r['total_hadir'];
        $sakit = (int)$r['total_sakit'];
        $izin  = (int)$r['total_izin'];
        $alpa  = (int)$r['total_alpa'];
        $tot   = (int)$r['total_records'];

        $sum_hadir += $hadir;
        $sum_sakit += $sakit;
        $sum_izin  += $izin;
        $sum_alpa  += $alpa;

        $pct = $tot > 0 ? round(($hadir / $tot) * 100, 1) : 100.0;
        $status_ket = ($pct >= 85) ? 'Sangat Tertib' : (($pct >= 75) ? 'Cukup Tertib' : 'Perlu Pembinaan');

        fputcsv($output, array_map('sanitizeCsvCell', [
            $no++,
            $r['student_name'],
            $r['nisn'] ?: '-',
            $r['gender'] ?: '-',
            $r['class_name'] ?? 'Reguler',
            $hadir,
            $sakit,
            $izin,
            $alpa,
            $tot,
            $pct . '%',
            $status_ket
        ]));
    }
}

fclose($output);
exit;
