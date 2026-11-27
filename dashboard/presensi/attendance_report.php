<?php
session_start();
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator', 'guru']);

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';

$school_info = getSchoolSettings($pdo);

$selected_month = $_GET['month'] ?? date('m');
$selected_year  = $_GET['year'] ?? date('Y');
$selected_type  = ($_GET['type'] ?? 'siswa') === 'gtk' ? 'gtk' : 'siswa';

$months = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

if ($selected_type === 'gtk') {
    // Rekapitulasi Presensi Guru & Tenaga Kependidikan (GTK / Pegawai)
    $stmt = $pdo->prepare("
        SELECT 
            u.id as teacher_id,
            u.name as teacher_name,
            u.role,
            u.email,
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
        GROUP BY u.id, u.name, u.role, u.email
        ORDER BY u.role DESC, u.name ASC
    ");
    $stmt->execute([$selected_month, $selected_year]);
    $report_rows = $stmt->fetchAll();

    // Total statistik GTK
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
    $page_title = "Rekapitulasi Presensi Guru & Pegawai (GTK)";
} else {
    // Rekapitulasi Presensi Siswa
    $stmt = $pdo->prepare("
        SELECT 
            u.id as student_id,
            u.name as student_name,
            u.nisn,
            c.name as class_name,
            COUNT(CASE WHEN sa.status = 'hadir' THEN 1 END) as total_hadir,
            COUNT(CASE WHEN sa.status = 'sakit' THEN 1 END) as total_sakit,
            COUNT(CASE WHEN sa.status = 'izin' THEN 1 END) as total_izin,
            COUNT(CASE WHEN sa.status = 'alpa' THEN 1 END) as total_alpa,
            COUNT(sa.id) as total_days
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        LEFT JOIN student_attendance sa ON u.id = sa.student_id 
            AND MONTH(sa.date) = ? AND YEAR(sa.date) = ?
        WHERE u.role = 'siswa'
        GROUP BY u.id, u.name, u.nisn, c.name
        ORDER BY c.name ASC, u.name ASC
    ");
    $stmt->execute([$selected_month, $selected_year]);
    $report_rows = $stmt->fetchAll();

    // Total statistik siswa
    $tot_hadir = 0; $tot_sakit = 0; $tot_izin = 0; $tot_alpa = 0; $tot_records = 0;
    foreach ($report_rows as $r) {
        $tot_hadir += (int)$r['total_hadir'];
        $tot_sakit += (int)$r['total_sakit'];
        $tot_izin  += (int)$r['total_izin'];
        $tot_alpa  += (int)$r['total_alpa'];
        $tot_records += (int)$r['total_days'];
    }
    $school_att_rate = $tot_records > 0 ? round(($tot_hadir / $tot_records) * 100, 1) : 100.0;
    $page_title = "Laporan Rekapitulasi Presensi Siswa";
}

require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <div class="flex items-center gap-3">
            <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-400 text-lg border border-amber-500/30 shadow-lg shadow-amber-500/10">
                <i class="fa-solid fa-file-invoice"></i>
            </span>
            <div>
                <h1 class="text-2xl font-bold text-white tracking-tight">
                    Laporan Rekapitulasi Presensi <?= $selected_type === 'gtk' ? 'Guru & Pegawai (GTK)' : 'Siswa' ?>
                </h1>
                <p class="text-sm text-slate-400">
                    Arsip presensi resmi untuk verifikasi Tata Usaha, Kepala Sekolah, dan Laporan Dinas Pendidikan
                </p>
            </div>
        </div>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <a href="attendance_export.php?month=<?= urlencode($selected_month) ?>&year=<?= urlencode($selected_year) ?>&type=<?= urlencode($selected_type) ?>" 
           class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-4 py-2 text-xs font-semibold text-emerald-300 transition flex items-center gap-1.5 shadow-sm">
            <i class="fa-solid fa-file-excel"></i> Export Excel (.csv)
        </a>
        <a href="attendance_print.php?month=<?= urlencode($selected_month) ?>&year=<?= urlencode($selected_year) ?>&type=<?= urlencode($selected_type) ?>" 
           target="_blank"
           class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
            <i class="fa-solid fa-print"></i> Cetak PDF Laporan
        </a>
        <a href="../surat/requests.php" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-semibold text-white transition flex items-center gap-1.5">
            <i class="fa-solid fa-envelope-open-text"></i> Layanan Surat
        </a>
    </div>
</div>

<!-- Tab Pemilih: Presensi Siswa vs Presensi GTK (Guru & Staf) -->
<div class="flex items-center gap-2 mb-6 p-1.5 rounded-2xl bg-slate-900/80 border border-white/10 w-fit">
    <a href="attendance_report.php?type=siswa&month=<?= urlencode($selected_month) ?>&year=<?= urlencode($selected_year) ?>" 
       class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 <?= $selected_type === 'siswa' ? 'bg-blue-600 text-white shadow-lg shadow-blue-500/25' : 'text-slate-400 hover:text-white hover:bg-white/5' ?>">
        <i class="fa-solid fa-user-graduate"></i>
        <span>Presensi Siswa</span>
    </a>
    <a href="attendance_report.php?type=gtk&month=<?= urlencode($selected_month) ?>&year=<?= urlencode($selected_year) ?>" 
       class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 <?= $selected_type === 'gtk' ? 'bg-amber-600 text-white shadow-lg shadow-amber-500/25' : 'text-slate-400 hover:text-white hover:bg-white/5' ?>">
        <i class="fa-solid fa-chalkboard-user"></i>
        <span>Presensi Guru & Pegawai (GTK)</span>
        <span class="px-1.5 py-0.2 rounded-full text-[9px] font-black <?= $selected_type === 'gtk' ? 'bg-white/20 text-white' : 'bg-amber-500/20 text-amber-300' ?>">TU</span>
    </a>
</div>

<!-- Filter Bulan & Tahun -->
<div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur shadow-xl mb-6">
    <form method="GET" action="attendance_report.php" class="flex flex-wrap items-center justify-between gap-4">
        <input type="hidden" name="type" value="<?= htmlspecialchars($selected_type) ?>">
        <div class="flex items-center gap-3">
            <label class="text-xs font-semibold uppercase text-slate-400">Pilih Periode:</label>
            <select name="month" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-blue-500 focus:outline-none">
                <?php foreach ($months as $k => $v): ?>
                    <option value="<?= $k ?>" <?= $selected_month === $k ? 'selected' : '' ?>><?= $v ?></option>
                <?php endforeach; ?>
            </select>
            <select name="year" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-blue-500 focus:outline-none">
                <?php for ($y = date('Y') - 1; $y <= date('Y') + 1; $y++): ?>
                    <option value="<?= $y ?>" <?= (int)$selected_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="text-xs text-slate-400">
            Kategori: <strong class="text-white"><?= $selected_type === 'gtk' ? 'Pendidik & Tenaga Kependidikan' : 'Peserta Didik' ?></strong> • 
            Lembaga: <strong class="text-white"><?= htmlspecialchars($school_info['school_name']) ?></strong>
        </div>
    </form>
</div>

<!-- KPI Cards -->
<?php if ($selected_type === 'gtk'): ?>
    <div class="grid grid-cols-2 lg:grid-cols-6 gap-4 mb-6">
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Kehadiran GTK</span>
            <p class="text-2xl font-black text-emerald-400 mt-1"><?= $school_att_rate ?>%</p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Total Hadir Tepat</span>
            <p class="text-2xl font-bold text-white mt-1"><?= $tot_hadir ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-amber-400">Terlambat</span>
            <p class="text-2xl font-bold text-amber-300 mt-1"><?= $tot_terlambat ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-blue-400">Izin Dinas / Pribadi</span>
            <p class="text-2xl font-bold text-blue-300 mt-1"><?= $tot_izin ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-rose-400">Sakit</span>
            <p class="text-2xl font-bold text-rose-300 mt-1"><?= $tot_sakit ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-purple-400">Cuti Resmi</span>
            <p class="text-2xl font-bold text-purple-300 mt-1"><?= $tot_cuti ?></p>
        </div>
    </div>
<?php else: ?>
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-6">
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Kehadiran Rata-rata</span>
            <p class="text-2xl font-black text-emerald-400 mt-1"><?= $school_att_rate ?>%</p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Total Hadir</span>
            <p class="text-2xl font-bold text-white mt-1"><?= $tot_hadir ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Total Sakit</span>
            <p class="text-2xl font-bold text-amber-300 mt-1"><?= $tot_sakit ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Total Izin</span>
            <p class="text-2xl font-bold text-blue-300 mt-1"><?= $tot_izin ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400">Total Alpa</span>
            <p class="text-2xl font-bold text-rose-400 mt-1"><?= $tot_alpa ?></p>
        </div>
    </div>
<?php endif; ?>

<!-- Tabel Laporan -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-xl backdrop-blur">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs text-slate-300">
            <thead class="border-b border-white/10 bg-white/5 text-[10px] uppercase font-bold tracking-wider text-slate-400">
                <?php if ($selected_type === 'gtk'): ?>
                    <tr>
                        <th class="px-6 py-3.5">No</th>
                        <th class="px-6 py-3.5">Nama Guru / Pegawai</th>
                        <th class="px-4 py-3.5">Jabatan / Role</th>
                        <th class="px-4 py-3.5 text-center">Hadir (H)</th>
                        <th class="px-4 py-3.5 text-center">Terlambat (T)</th>
                        <th class="px-4 py-3.5 text-center">Izin (I)</th>
                        <th class="px-4 py-3.5 text-center">Sakit (S)</th>
                        <th class="px-4 py-3.5 text-center">Cuti (C)</th>
                        <th class="px-6 py-3.5 text-center font-bold text-white">% Kehadiran</th>
                    </tr>
                <?php else: ?>
                    <tr>
                        <th class="px-6 py-3.5">No</th>
                        <th class="px-6 py-3.5">Nama Siswa</th>
                        <th class="px-4 py-3.5">NISN</th>
                        <th class="px-4 py-3.5">Kelas</th>
                        <th class="px-4 py-3.5 text-center">Hadir (H)</th>
                        <th class="px-4 py-3.5 text-center">Sakit (S)</th>
                        <th class="px-4 py-3.5 text-center">Izin (I)</th>
                        <th class="px-4 py-3.5 text-center">Alpa (A)</th>
                        <th class="px-6 py-3.5 text-center font-bold text-white">% Kehadiran</th>
                    </tr>
                <?php endif; ?>
            </thead>
            <tbody class="divide-y divide-white/5">
                <?php if (empty($report_rows)): ?>
                    <tr>
                        <td colspan="9" class="px-6 py-12 text-center text-slate-400">
                            Tidak ada data presensi pada periode ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($report_rows as $idx => $r): 
                        if ($selected_type === 'gtk') {
                            $td = (int)$r['total_days'];
                            $th = (int)$r['total_hadir'] + (int)$r['total_terlambat'];
                            $pct = $td > 0 ? round(($th / $td) * 100, 1) : 100.0;
                    ?>
                        <tr class="hover:bg-white/[0.02] transition">
                            <td class="px-6 py-3.5 font-mono text-slate-500"><?= $idx + 1 ?></td>
                            <td class="px-6 py-3.5 font-bold text-white">
                                <?= htmlspecialchars($r['teacher_name']) ?>
                                <span class="block text-[10px] text-slate-500 font-normal"><?= htmlspecialchars($r['email']) ?></span>
                            </td>
                            <td class="px-4 py-3.5">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider <?= $r['role'] === 'guru' ? 'bg-blue-500/20 text-blue-300 border border-blue-500/30' : 'bg-amber-500/20 text-amber-300 border border-amber-500/30' ?>">
                                    <?= htmlspecialchars(getRoleLabel($r['role'])) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3.5 text-center font-bold text-emerald-400"><?= $r['total_hadir'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-amber-300"><?= $r['total_terlambat'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-blue-300"><?= $r['total_izin'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-rose-300"><?= $r['total_sakit'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-purple-300"><?= $r['total_cuti'] ?></td>
                            <td class="px-6 py-3.5 text-center font-mono font-bold <?= $pct >= 85 ? 'text-emerald-400' : 'text-amber-400' ?>">
                                <?= $pct ?>%
                            </td>
                        </tr>
                    <?php 
                        } else {
                            $td = (int)$r['total_days'];
                            $th = (int)$r['total_hadir'];
                            $pct = $td > 0 ? round(($th / $td) * 100, 1) : 100.0;
                    ?>
                        <tr class="hover:bg-white/[0.02] transition">
                            <td class="px-6 py-3.5 font-mono text-slate-500"><?= $idx + 1 ?></td>
                            <td class="px-6 py-3.5 font-bold text-white"><?= htmlspecialchars($r['student_name']) ?></td>
                            <td class="px-4 py-3.5 font-mono text-slate-400"><?= htmlspecialchars($r['nisn'] ?: '-') ?></td>
                            <td class="px-4 py-3.5 text-slate-300"><?= htmlspecialchars($r['class_name'] ?? 'Reguler') ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-emerald-400"><?= $r['total_hadir'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-amber-300"><?= $r['total_sakit'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-blue-300"><?= $r['total_izin'] ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-rose-400"><?= $r['total_alpa'] ?></td>
                            <td class="px-6 py-3.5 text-center font-mono font-bold <?= $pct >= 85 ? 'text-emerald-400' : 'text-amber-400' ?>">
                                <?= $pct ?>%
                            </td>
                        </tr>
                    <?php 
                        }
                    endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
