<?php
/**
 * Laporan Keadaan Siswa Bulanan (Formulir 1 Kesiswaan Kedinasan)
 * Standar Pelaporan Administrasi Tata Usaha ke Dinas Pendidikan - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('academic.mass');

$school_info = getSchoolSettings($pdo);
$page_title  = __t('admin.student_monthly_report.page_title', 'Laporan Keadaan Siswa Bulanan (Form 1)');

// Nama bulan Indonesia
$bulan_indo = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

$selected_month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
$selected_year  = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
if ($selected_month < 1 || $selected_month > 12) $selected_month = (int)date('n');
if ($selected_year < 2000 || $selected_year > 2099) $selected_year = (int)date('Y');

$nama_bulan_ini = $bulan_indo[$selected_month] ?? date('F');
$start_month_date = sprintf('%04d-%02d-01', $selected_year, $selected_month);
$end_month_date   = date('Y-m-t', strtotime($start_month_date));

// Ambil seluruh kelas beserta wali kelas
$stmt_cls = $pdo->query("
    SELECT c.*, u.name as homeroom_name 
    FROM classes c 
    LEFT JOIN users u ON c.homeroom_teacher_id = u.id 
    ORDER BY c.grade_level ASC, c.name ASC
");
$classes = $stmt_cls->fetchAll();

// Hitung data kesiswaan per rombel
$report_data = [];
$total_awal_l = 0; $total_awal_p = 0; $total_awal_jml = 0;
$total_masuk_l = 0; $total_masuk_p = 0; $total_masuk_jml = 0;
$total_keluar_l = 0; $total_keluar_p = 0; $total_keluar_jml = 0;
$total_akhir_l = 0; $total_akhir_p = 0; $total_akhir_jml = 0;

foreach ($classes as $c) {
    $cid = (int)$c['id'];

    // 1. Siswa saat ini (Akhir Bulan)
    $stmt_st = $pdo->prepare("
        SELECT 
            COUNT(*) as jml_total,
            SUM(CASE WHEN gender = 'L' OR gender IS NULL THEN 1 ELSE 0 END) as jml_l,
            SUM(CASE WHEN gender = 'P' THEN 1 ELSE 0 END) as jml_p
        FROM users 
        WHERE role = 'siswa' AND class_id = ?
    ");
    $stmt_st->execute([$cid]);
    $curr = $stmt_st->fetch();
    $akhir_l = (int)($curr['jml_l'] ?? 0);
    $akhir_p = (int)($curr['jml_p'] ?? 0);
    $akhir_jml = (int)($curr['jml_total'] ?? 0);

    // 2. Siswa Mutasi Masuk pada bulan ini
    $stmt_in = $pdo->prepare("
        SELECT 
            COUNT(*) as jml_total,
            SUM(CASE WHEN gender = 'L' OR gender IS NULL THEN 1 ELSE 0 END) as jml_l,
            SUM(CASE WHEN gender = 'P' THEN 1 ELSE 0 END) as jml_p
        FROM (
            SELECT gender, created_at FROM users 
            WHERE role = 'siswa' AND class_id = ? 
              AND DATE(created_at) >= ? AND DATE(created_at) <= ?
              AND id NOT IN (SELECT student_id FROM student_mutations WHERE mutation_type = 'masuk' AND student_id IS NOT NULL)
            UNION ALL
            SELECT gender, mutation_date as created_at FROM student_mutations
            WHERE mutation_type = 'masuk' AND class_id = ?
              AND DATE(mutation_date) >= ? AND DATE(mutation_date) <= ?
        ) combined_in
    ");
    $stmt_in->execute([$cid, $start_month_date, $end_month_date, $cid, $start_month_date, $end_month_date]);
    $in_data = $stmt_in->fetch();
    $masuk_l = (int)($in_data['jml_l'] ?? 0);
    $masuk_p = (int)($in_data['jml_p'] ?? 0);
    $masuk_jml = (int)($in_data['jml_total'] ?? 0);

    // 3. Siswa Mutasi Keluar pada bulan ini (dari student_mutations & service_requests)
    $stmt_out = $pdo->prepare("
        SELECT 
            COUNT(*) as jml_total,
            SUM(CASE WHEN gender = 'L' OR gender IS NULL THEN 1 ELSE 0 END) as jml_l,
            SUM(CASE WHEN gender = 'P' THEN 1 ELSE 0 END) as jml_p
        FROM (
            SELECT u.gender, r.updated_at as out_date
            FROM service_requests r
            JOIN users u ON r.user_id = u.id
            WHERE u.class_id = ? AND r.status = 'selesai'
              AND (r.request_type LIKE '%Mutasi%' OR r.request_type LIKE '%Pindah%')
              AND DATE(r.updated_at) >= ? AND DATE(r.updated_at) <= ?
            UNION ALL
            SELECT gender, mutation_date as out_date
            FROM student_mutations
            WHERE mutation_type = 'keluar' AND class_id = ?
              AND DATE(mutation_date) >= ? AND DATE(mutation_date) <= ?
        ) combined_out
    ");
    $stmt_out->execute([$cid, $start_month_date, $end_month_date, $cid, $start_month_date, $end_month_date]);
    $out_data = $stmt_out->fetch();
    $keluar_l = (int)($out_data['jml_l'] ?? 0);
    $keluar_p = (int)($out_data['jml_p'] ?? 0);
    $keluar_jml = (int)($out_data['jml_total'] ?? 0);

    // 4. Siswa Awal Bulan = Akhir - Masuk + Keluar
    $awal_l = max(0, $akhir_l - $masuk_l + $keluar_l);
    $awal_p = max(0, $akhir_p - $masuk_p + $keluar_p);
    $awal_jml = $awal_l + $awal_p;

    $report_data[] = [
        'class_id'       => $cid,
        'class_name'     => $c['name'],
        'grade_level'    => $c['grade_level'],
        'homeroom_name'  => $c['homeroom_name'] ?: __t('admin.student_monthly_report.homeroom_unset', 'Belum ditentukan'),
        'capacity'       => 36,
        'awal_l'         => $awal_l,
        'awal_p'         => $awal_p,
        'awal_jml'       => $awal_jml,
        'masuk_l'        => $masuk_l,
        'masuk_p'        => $masuk_p,
        'masuk_jml'      => $masuk_jml,
        'keluar_l'       => $keluar_l,
        'keluar_p'       => $keluar_p,
        'keluar_jml'     => $keluar_jml,
        'akhir_l'        => $akhir_l,
        'akhir_p'        => $akhir_p,
        'akhir_jml'      => $akhir_jml
    ];

    $total_awal_l += $awal_l; $total_awal_p += $awal_p; $total_awal_jml += $awal_jml;
    $total_masuk_l += $masuk_l; $total_masuk_p += $masuk_p; $total_masuk_jml += $masuk_jml;
    $total_keluar_l += $keluar_l; $total_keluar_p += $keluar_p; $total_keluar_jml += $keluar_jml;
    $total_akhir_l += $akhir_l; $total_akhir_p += $akhir_p; $total_akhir_jml += $akhir_jml;
}

// Handler Ekspor CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Laporan_Keadaan_Siswa_' . $nama_bulan_ini . '_' . $selected_year . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    fputcsv($out, [__t('admin.student_monthly_report.csv_title', 'LAPORAN KEADAAN SISWA BULANAN (FORM 1 KESISWAAN)')]);
    fputcsv($out, [$school_info['school_name']]);
    fputcsv($out, [__t('admin.student_monthly_report.csv_month_year', 'Bulan / Tahun'), "$nama_bulan_ini $selected_year"]);
    fputcsv($out, []);
    fputcsv($out, [
        'No', __t('admin.student_monthly_report.csv_class', 'Kelas / Rombel'), __t('admin.student_monthly_report.csv_homeroom', 'Wali Kelas'), __t('admin.student_monthly_report.csv_capacity', 'Daya Tampung'),
        __t('admin.student_monthly_report.csv_initial_m', 'Awal (L)'), __t('admin.student_monthly_report.csv_initial_f', 'Awal (P)'), __t('admin.student_monthly_report.csv_initial_total', 'Awal (Total)'),
        __t('admin.student_monthly_report.csv_in_m', 'Masuk (L)'), __t('admin.student_monthly_report.csv_in_f', 'Masuk (P)'), __t('admin.student_monthly_report.csv_in_total', 'Masuk (Total)'),
        __t('admin.student_monthly_report.csv_out_m', 'Keluar (L)'), __t('admin.student_monthly_report.csv_out_f', 'Keluar (P)'), __t('admin.student_monthly_report.csv_out_total', 'Keluar (Total)'),
        __t('admin.student_monthly_report.csv_final_m', 'Akhir (L)'), __t('admin.student_monthly_report.csv_final_f', 'Akhir (P)'), __t('admin.student_monthly_report.csv_final_total', 'Akhir (Total)')
    ]);

    $no = 1;
    foreach ($report_data as $rd) {
        fputcsv($out, [
            $no++, sanitizeCsvCell($rd['class_name']), sanitizeCsvCell($rd['homeroom_name']), $rd['capacity'],
            $rd['awal_l'], $rd['awal_p'], $rd['awal_jml'],
            $rd['masuk_l'], $rd['masuk_p'], $rd['masuk_jml'],
            $rd['keluar_l'], $rd['keluar_p'], $rd['keluar_jml'],
            $rd['akhir_l'], $rd['akhir_p'], $rd['akhir_jml']
        ]);
    }
    fputcsv($out, [
        __t('admin.student_monthly_report.csv_total', 'JUMLAH TOTAL'), '', '', '',
        $total_awal_l, $total_awal_p, $total_awal_jml,
        $total_masuk_l, $total_masuk_p, $total_masuk_jml,
        $total_keluar_l, $total_keluar_p, $total_keluar_jml,
        $total_akhir_l, $total_akhir_p, $total_akhir_jml
    ]);
    fclose($out);
    exit;
}

require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2.5">
            <span class="text-indigo-400"><i class="fa-solid fa-chart-pie"></i></span> <?= htmlspecialchars(__t('admin.student_monthly_report.title', 'Laporan Keadaan Siswa Bulanan (Form 1)')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= htmlspecialchars(__t('admin.student_monthly_report.subtitle', 'Format resmi laporan kesiswaan bulanan ke Dinas Pendidikan: rekapitulasi siswa awal, mutasi masuk, mutasi keluar, dan keadaan akhir bulan.')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <a href="student_monthly_report.php?export=csv&month=<?= $selected_month ?>&year=<?= $selected_year ?>" 
           class="rounded-xl border border-indigo-500/30 bg-indigo-500/10 hover:bg-indigo-500/20 px-3.5 py-2.5 text-xs font-semibold text-indigo-300 transition flex items-center gap-2">
            <i class="fa-solid fa-file-excel"></i> <?= htmlspecialchars(__t('admin.student_monthly_report.download_csv', 'Unduh CSV Form 1')) ?>
        </a>
        <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2 cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('admin.student_monthly_report.print_document', 'Cetak Dokumen Dinas')) ?>
        </button>
        <a href="classes.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-2">
            <i class="fa-solid fa-chalkboard-user"></i> <?= htmlspecialchars(__t('admin.student_monthly_report.class_data', 'Data Rombel')) ?>
        </a>
    </div>
</div>

<!-- PILIHAN PERIODE BULAN & TAHUN (NO PRINT) -->
<div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur no-print">
    <form method="GET" class="flex flex-col sm:flex-row items-center justify-between gap-3">
        <div class="flex items-center gap-3 w-full sm:w-auto">
            <span class="text-xs font-semibold uppercase text-slate-300 shrink-0"><?= htmlspecialchars(__t('admin.student_monthly_report.report_period', 'Periode Pelaporan:')) ?></span>
            <select name="month" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-indigo-500">
                <?php foreach ($bulan_indo as $num => $nama_b): ?>
                    <option value="<?= $num ?>" <?= $selected_month === $num ? 'selected' : '' ?>><?= $nama_b ?></option>
                <?php endforeach; ?>
            </select>
            <select name="year" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-indigo-500">
                <?php for ($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                    <option value="<?= $y ?>" <?= $selected_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-1.5 cursor-pointer">
                <i class="fa-solid fa-rotate-right text-xs"></i> <?= htmlspecialchars(__t('admin.student_monthly_report.show', 'Tampilkan')) ?>
            </button>
        </div>

        <div class="text-xs text-slate-400 font-mono">
            <?= htmlspecialchars(__t('admin.student_monthly_report.period', 'Periode:')) ?> <?= $nama_bulan_ini ?> <?= $selected_year ?> | <?= htmlspecialchars(__t('admin.student_monthly_report.total_active', 'Total Siswa Aktif:')) ?> <strong class="text-emerald-400"><?= number_format($total_akhir_jml) ?></strong>
        </div>
    </form>
</div>

<!-- KARTU RINGKASAN REKAPITULASI KESISWAAN -->
<div class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-6 no-print">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
        <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.student_monthly_report.initial_state', 'Keadaan Awal Bulan')) ?></span>
        <p class="text-2xl font-black text-white mt-1"><?= number_format($total_awal_jml) ?></p>
        <span class="text-[11px] text-slate-500 font-mono">L: <?= $total_awal_l ?> | P: <?= $total_awal_p ?></span>
    </div>
    <div class="rounded-2xl border border-emerald-500/20 bg-emerald-950/20 p-4 backdrop-blur shadow-lg">
        <span class="text-xs font-medium text-emerald-400"><?= htmlspecialchars(__t('admin.student_monthly_report.mutation_in', 'Mutasi Masuk')) ?></span>
        <p class="text-2xl font-black text-emerald-300 mt-1">+<?= number_format($total_masuk_jml) ?></p>
        <span class="text-[11px] text-emerald-500/80 font-mono">L: <?= $total_masuk_l ?> | P: <?= $total_masuk_p ?></span>
    </div>
    <div class="rounded-2xl border border-rose-500/20 bg-rose-950/20 p-4 backdrop-blur shadow-lg">
        <span class="text-xs font-medium text-rose-400"><?= htmlspecialchars(__t('admin.student_monthly_report.mutation_out', 'Mutasi Keluar')) ?></span>
        <p class="text-2xl font-black text-rose-300 mt-1">-<?= number_format($total_keluar_jml) ?></p>
        <span class="text-[11px] text-rose-500/80 font-mono">L: <?= $total_keluar_l ?> | P: <?= $total_keluar_p ?></span>
    </div>
    <div class="rounded-2xl border border-blue-500/20 bg-blue-950/20 p-4 backdrop-blur shadow-lg">
        <span class="text-xs font-medium text-blue-400"><?= htmlspecialchars(__t('admin.student_monthly_report.final_state', 'Keadaan Akhir Bulan')) ?></span>
        <p class="text-2xl font-black text-blue-300 mt-1"><?= number_format($total_akhir_jml) ?></p>
        <span class="text-[11px] text-blue-500/80 font-mono">L: <?= $total_akhir_l ?> | P: <?= $total_akhir_p ?></span>
    </div>
</div>

<!-- KOP CETAK LAPORAN RESMI (PRINT ONLY) -->
<div class="hidden print:block pb-3 mb-4 border-b-4 border-slate-900 font-serif" style="border-bottom-style: double;">
    <div class="text-center font-sans">
        <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('admin.student_monthly_report.kop_government', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
        <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('admin.student_monthly_report.kop_education', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
        <h1 class="text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
            <?= htmlspecialchars($school_info['school_name']) ?>
        </h1>
        <p class="text-xs text-slate-600">
            <?= htmlspecialchars($school_info['school_address']) ?> | <?= htmlspecialchars(__t('admin.student_monthly_report.phone', 'Telp:')) ?> <?= htmlspecialchars($school_info['school_phone']) ?> | Email: <?= htmlspecialchars($school_info['school_email']) ?>
        </p>
        <div class="mt-2 pt-1 border-t border-slate-300">
            <h2 class="text-sm font-black uppercase text-slate-900"><?= htmlspecialchars(__t('admin.student_monthly_report.print_title', 'LAPORAN KEADAAN SISWA BULANAN (FORMULIR 1 KESISWAAN)')) ?></h2>
            <p class="text-xs text-slate-600 font-mono"><?= htmlspecialchars(__t('admin.student_monthly_report.month', 'Bulan:')) ?> <?= $nama_bulan_ini ?> <?= $selected_year ?> | <?= htmlspecialchars(__t('admin.student_monthly_report.academic_year', 'Tahun Ajaran:')) ?> <?= htmlspecialchars($school_info['academic_year']) ?></p>
        </div>
    </div>
</div>

<!-- TABEL MATRIKS FORMULIR 1 KESISWAAN -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur print:border-none print:shadow-none print:bg-white print:text-black">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs text-slate-300 print:text-slate-900 print:text-[10px] border-collapse">
            <thead class="border-b border-white/10 bg-white/5 uppercase tracking-wider text-slate-400 print:bg-slate-100 print:text-slate-900 print:border-slate-800">
                <tr>
                    <th rowspan="2" class="p-2.5 text-center border-r border-white/10 print:border-slate-400 w-10">No</th>
                    <th rowspan="2" class="p-2.5 border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.student_monthly_report.th_class', 'Rombel / Kelas')) ?></th>
                    <th rowspan="2" class="p-2.5 border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.student_monthly_report.th_homeroom', 'Wali Kelas')) ?></th>
                    <th colspan="3" class="p-2 text-center border-r border-white/10 print:border-slate-400 bg-white/5 print:bg-slate-200"><?= htmlspecialchars(__t('admin.student_monthly_report.initial_state', 'Keadaan Awal Bulan')) ?></th>
                    <th colspan="3" class="p-2 text-center border-r border-white/10 print:border-slate-400 bg-emerald-500/10 print:bg-emerald-50"><?= htmlspecialchars(__t('admin.student_monthly_report.mutation_in', 'Mutasi Masuk')) ?></th>
                    <th colspan="3" class="p-2 text-center border-r border-white/10 print:border-slate-400 bg-rose-500/10 print:bg-rose-50"><?= htmlspecialchars(__t('admin.student_monthly_report.mutation_out', 'Mutasi Keluar')) ?></th>
                    <th colspan="3" class="p-2 text-center border-r border-white/10 print:border-slate-400 bg-blue-500/10 print:bg-blue-50"><?= htmlspecialchars(__t('admin.student_monthly_report.final_state', 'Keadaan Akhir Bulan')) ?></th>
                    <th rowspan="2" class="p-2.5 text-center w-16"><?= htmlspecialchars(__t('admin.student_monthly_report.th_capacity', 'Daya Tampung')) ?></th>
                </tr>
                <tr class="text-[10px] text-center border-t border-white/10 print:border-slate-400">
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8">L</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8">P</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-10 font-bold"><?= htmlspecialchars(__t('admin.student_monthly_report.th_total_short', 'Jml')) ?></th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8">L</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8">P</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-10 font-bold"><?= htmlspecialchars(__t('admin.student_monthly_report.th_total_short', 'Jml')) ?></th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8">L</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8">P</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-10 font-bold"><?= htmlspecialchars(__t('admin.student_monthly_report.th_total_short', 'Jml')) ?></th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8 font-bold">L</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-8 font-bold">P</th>
                    <th class="p-1.5 border-r border-white/10 print:border-slate-400 w-12 font-bold text-blue-400 print:text-blue-900">Total</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 print:divide-slate-300 font-mono">
                <?php if (empty($report_data)): ?>
                    <tr>
                        <td colspan="16" class="p-8 text-center text-slate-400 italic font-sans">
                            <?= htmlspecialchars(__t('admin.student_monthly_report.empty', 'Belum ada data rombel kelas terdaftar pada tahun ajaran aktif.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php $no = 1; foreach ($report_data as $rd): ?>
                        <tr class="hover:bg-white/5 transition print:hover:bg-transparent">
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 text-slate-400 print:text-slate-700"><?= $no++ ?></td>
                            <td class="p-2 border-r border-white/5 print:border-slate-300 font-bold font-sans text-white print:text-slate-900"><?= htmlspecialchars($rd['class_name']) ?></td>
                            <td class="p-2 border-r border-white/5 print:border-slate-300 font-sans text-slate-400 print:text-slate-700 truncate max-w-xs"><?= htmlspecialchars($rd['homeroom_name']) ?></td>
                            
                            <!-- Awal -->
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300"><?= $rd['awal_l'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300"><?= $rd['awal_p'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 font-bold"><?= $rd['awal_jml'] ?></td>

                            <!-- Masuk -->
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 text-emerald-400 print:text-emerald-800"><?= $rd['masuk_l'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 text-emerald-400 print:text-emerald-800"><?= $rd['masuk_p'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 font-bold text-emerald-400 print:text-emerald-800"><?= $rd['masuk_jml'] ?></td>

                            <!-- Keluar -->
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 text-rose-400 print:text-rose-800"><?= $rd['keluar_l'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 text-rose-400 print:text-rose-800"><?= $rd['keluar_p'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 font-bold text-rose-400 print:text-rose-800"><?= $rd['keluar_jml'] ?></td>

                            <!-- Akhir -->
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 font-bold"><?= $rd['akhir_l'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 font-bold"><?= $rd['akhir_p'] ?></td>
                            <td class="p-2 text-center border-r border-white/5 print:border-slate-300 font-black text-blue-400 print:text-blue-900"><?= $rd['akhir_jml'] ?></td>

                            <td class="p-2 text-center font-sans text-slate-400 print:text-slate-700"><?= $rd['capacity'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot class="bg-white/10 print:bg-slate-200 border-t-2 border-white/20 print:border-slate-800 font-mono font-bold text-white print:text-slate-900">
                <tr>
                    <td colspan="3" class="p-2.5 text-center font-sans uppercase tracking-wider"><?= htmlspecialchars(__t('admin.student_monthly_report.grand_total', 'TOTAL KESELURUHAN SEKOLAH')) ?></td>
                    <td class="p-2.5 text-center"><?= $total_awal_l ?></td>
                    <td class="p-2.5 text-center"><?= $total_awal_p ?></td>
                    <td class="p-2.5 text-center text-amber-400 print:text-slate-900"><?= $total_awal_jml ?></td>
                    
                    <td class="p-2.5 text-center text-emerald-400 print:text-emerald-800"><?= $total_masuk_l ?></td>
                    <td class="p-2.5 text-center text-emerald-400 print:text-emerald-800"><?= $total_masuk_p ?></td>
                    <td class="p-2.5 text-center text-emerald-400 print:text-emerald-800"><?= $total_masuk_jml ?></td>

                    <td class="p-2.5 text-center text-rose-400 print:text-rose-800"><?= $total_keluar_l ?></td>
                    <td class="p-2.5 text-center text-rose-400 print:text-rose-800"><?= $total_keluar_p ?></td>
                    <td class="p-2.5 text-center text-rose-400 print:text-rose-800"><?= $total_keluar_jml ?></td>

                    <td class="p-2.5 text-center"><?= $total_akhir_l ?></td>
                    <td class="p-2.5 text-center"><?= $total_akhir_p ?></td>
                    <td class="p-2.5 text-center text-blue-400 print:text-blue-900 text-sm"><?= $total_akhir_jml ?></td>

                    <td class="p-2.5 text-center"><?= count($report_data) * 36 ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- PENGESAHAN DOKUMEN FORMULIR 1 KESISWAAN (PRINT ONLY) -->
<div class="hidden print:grid grid-cols-2 gap-8 pt-6 mt-8 border-t border-slate-400 text-xs text-slate-900">
    <div>
        <p><?= htmlspecialchars(__t('admin.student_monthly_report.sign_admin', 'Pengelola Administrasi Kesiswaan,')) ?></p>
        <p class="font-bold mt-1"><?= htmlspecialchars(__t('admin.student_monthly_report.sign_admin_role', 'Staf Tata Usaha Urusan Kesiswaan')) ?></p>
        <div class="h-16"></div>
        <p class="font-bold underline"><?= htmlspecialchars($_SESSION['user_name'] ?? __t('admin.student_monthly_report.staff_fallback', 'Staf Tata Usaha')) ?></p>
        <p class="text-[10px] font-mono"><?= htmlspecialchars(__t('admin.student_monthly_report.nip_id', 'NIP / ID:')) ?> <?= htmlspecialchars($_SESSION['user_nisn'] ?? 'TU-KESISWAAN') ?></p>
    </div>
    <div class="text-right">
        <p>Jakarta, <?= date('t', strtotime($start_month_date)) ?> <?= $nama_bulan_ini ?> <?= $selected_year ?></p>
        <p class="font-bold mt-1"><?= htmlspecialchars(__t('admin.student_monthly_report.sign_principal', 'Mengetahui, Kepala Sekolah')) ?></p>
        <div class="h-16"></div>
        <p class="font-bold underline"><?= htmlspecialchars($school_info['headmaster_name'] ?? __t('admin.student_monthly_report.principal_fallback', 'Kepala Sekolah')) ?></p>
        <p class="text-[10px] font-mono">NIP: <?= htmlspecialchars($school_info['headmaster_nip'] ?? '-') ?></p>
    </div>
</div>

<style>
@media print {
    body { background: white !important; color: black !important; padding: 0 !important; margin: 0 !important; }
    .no-print { display: none !important; }
    @page { size: A4 landscape; margin: 10mm 12mm 10mm 12mm; }
}
</style>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

