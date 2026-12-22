<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['guru', 'administrator']);

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';

$school_info = getSchoolSettings($pdo);

// Ambil daftar kelas untuk filter
$classes = $pdo->query("SELECT * FROM classes ORDER BY grade_level ASC, name ASC")->fetchAll();
$selected_class_id = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;

// Ambil daftar mata pelajaran terdaftar
$subjects_list = $pdo->query("SELECT DISTINCT name FROM subjects ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
if (empty($subjects_list)) {
    $subjects_list = ['Matematika', 'Bahasa Indonesia', 'Bahasa Inggris', 'Fisika', 'Biologi', 'Kimia', 'Sejarah Indonesia', 'PJOK / Penjas', 'Pendidikan Agama Islam', 'Seni Budaya'];
}
$selected_subject = trim($_GET['subject'] ?? '');

// Query siswa
$sql_students = "SELECT u.id, u.name, u.email, u.nisn, u.gender, c.name as class_name 
                 FROM users u 
                 LEFT JOIN classes c ON u.class_id = c.id
                 WHERE u.role = 'siswa'";
$params_students = [];
if ($selected_class_id > 0) {
    $sql_students .= " AND u.class_id = ?";
    $params_students[] = $selected_class_id;
}
$sql_students .= " ORDER BY u.name ASC";
$stmt_students = $pdo->prepare($sql_students);
$stmt_students->execute($params_students);
$students = $stmt_students->fetchAll();

// Ambil data ujian online CBT yang terkait untuk referensi guru
$cbt_query = "SELECT e.*, COUNT(s.id) as total_takers, AVG(s.score) as avg_cbt_score 
              FROM exams e 
              LEFT JOIN exam_submissions s ON s.exam_id = e.id 
              WHERE 1=1";
$cbt_params = [];
if (!empty($selected_subject)) {
    $cbt_query .= " AND e.subject = ?";
    $cbt_params[] = $selected_subject;
}
$cbt_query .= " GROUP BY e.id ORDER BY e.id DESC LIMIT 5";
$stmt_cbt = $pdo->prepare($cbt_query);
$stmt_cbt->execute($cbt_params);
$cbt_exams = $stmt_cbt->fetchAll();

// -------------------------------------------------------------
// 3. KALKULASI NILAI PER SISWA (High-Performance Batch Queries O(1))
// -------------------------------------------------------------
$gradebook_data = [];

if (!empty($students)) {
    $student_ids = array_map('intval', array_column($students, 'id'));
    $in_clause = implode(',', $student_ids);

    // 1. Batch Presensi Seluruh Siswa Terpilih (1 Query)
    $att_scores = [];
    $stmt_all_att = $pdo->query("
        SELECT 
            student_id,
            COUNT(CASE WHEN status = 'hadir' THEN 1 END) as hadir,
            COUNT(*) as total
        FROM student_attendance
        WHERE student_id IN ($in_clause)
        GROUP BY student_id
    ");
    while ($row = $stmt_all_att->fetch()) {
        $tot = (int)$row['total'];
        $hdr = (int)$row['hadir'];
        $att_scores[$row['student_id']] = ($tot > 0) ? round(($hdr / $tot) * 100, 1) : 100.0;
    }

    // 2. Batch Rata-rata Tugas (1 Query)
    $as_scores = [];
    if (!empty($selected_subject)) {
        $stmt_all_as = $pdo->prepare("
            SELECT sub.student_id, AVG(sub.score) as avg_score
            FROM assignment_submissions sub
            JOIN assignments a ON sub.assignment_id = a.id
            WHERE sub.student_id IN ($in_clause) AND sub.status = 'selesai' AND sub.score IS NOT NULL AND a.subject = ?
            GROUP BY sub.student_id
        ");
        $stmt_all_as->execute([$selected_subject]);
    } else {
        $stmt_all_as = $pdo->query("
            SELECT student_id, AVG(score) as avg_score
            FROM assignment_submissions
            WHERE student_id IN ($in_clause) AND status = 'selesai' AND score IS NOT NULL
            GROUP BY student_id
        ");
    }
    while ($row = $stmt_all_as->fetch()) {
        $as_scores[$row['student_id']] = round((float)$row['avg_score'], 1);
    }

    // 3. Batch Rata-rata Ulangan Harian / Kuis CBT (1 Query)
    $uh_scores = [];
    if (!empty($selected_subject)) {
        $stmt_all_uh = $pdo->prepare("
            SELECT s.student_id, AVG(s.score) as avg_score
            FROM exam_submissions s
            JOIN exams e ON s.exam_id = e.id
            WHERE s.student_id IN ($in_clause)
              AND e.category IN ('slm', 'ujian_harian', 'harian', 'kuis')
              AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
              AND e.subject = ?
            GROUP BY s.student_id
        ");
        $stmt_all_uh->execute([$selected_subject]);
    } else {
        $stmt_all_uh = $pdo->query("
            SELECT s.student_id, AVG(s.score) as avg_score
            FROM exam_submissions s
            JOIN exams e ON s.exam_id = e.id
            WHERE s.student_id IN ($in_clause)
              AND e.category IN ('slm', 'ujian_harian', 'harian', 'kuis')
              AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
            GROUP BY s.student_id
        ");
    }
    while ($row = $stmt_all_uh->fetch()) {
        $uh_scores[$row['student_id']] = round((float)$row['avg_score'], 1);
    }

    // 4. Batch UTS & UKK (1 Query untuk Semua Siswa, Diambil Skor Terbaru)
    $uts_scores = [];
    $ukk_scores = [];

    $exam_sub_sql = "
        SELECT s.student_id, e.category, s.score, s.id
        FROM exam_submissions s
        JOIN exams e ON s.exam_id = e.id
        WHERE s.student_id IN ($in_clause)
          AND e.category IN ('sts', 'uts', 'sas', 'sat', 'ukk', 'uas')
          AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
    ";
    $exam_sub_params = [];
    if (!empty($selected_subject)) {
        $exam_sub_sql .= " AND e.subject = ?";
        $exam_sub_params[] = $selected_subject;
    }
    $exam_sub_sql .= " ORDER BY s.id ASC";

    $stmt_all_exam_subs = $pdo->prepare($exam_sub_sql);
    $stmt_all_exam_subs->execute($exam_sub_params);
    while ($row = $stmt_all_exam_subs->fetch()) {
        $cat = strtolower($row['category']);
        $st_id = (int)$row['student_id'];
        $sc = round((float)$row['score'], 1);
        if (in_array($cat, ['sts', 'uts'], true)) {
            $uts_scores[$st_id] = $sc;
        } elseif (in_array($cat, ['sas', 'sat', 'ukk', 'uas'], true)) {
            $ukk_scores[$st_id] = $sc;
        }
    }

    // 5. Pemetaan Skor ke Array Gradebook secara O(1)
    foreach ($students as $stu) {
        $s_id = (int)$stu['id'];

        $att_score = $att_scores[$s_id] ?? 100.0;
        $as_score  = $as_scores[$s_id] ?? 0.0;
        $uh_score  = $uh_scores[$s_id] ?? 0.0;
        $uts_score = $uts_scores[$s_id] ?? 0.0;
        $ukk_score = $ukk_scores[$s_id] ?? 0.0;

        // Bobot: Presensi 10%, Tugas 20%, UH 20%, UTS 25%, UKK 25%
        $final_grade = ($att_score * 0.10) + ($as_score * 0.20) + ($uh_score * 0.20) + ($uts_score * 0.25) + ($ukk_score * 0.25);
        $final_grade = round($final_grade, 1);

        // Predikat
        if ($final_grade >= 85) {
            $predikat = 'A';
            $status_pass = __t('akademik.gradebook.sangat_baik', 'Sangat Baik');
        } elseif ($final_grade >= 75) {
            $predikat = 'B';
            $status_pass = __t('akademik.gradebook.baik_tuntas', 'Baik / Tuntas');
        } elseif ($final_grade >= 65) {
            $predikat = 'C';
            $status_pass = __t('akademik.gradebook.cukup_remedial', 'Cukup / Remedial');
        } else {
            $predikat = 'D';
            $status_pass = __t('akademik.gradebook.perlu_pendampingan', 'Perlu Pendampingan');
        }

        $gradebook_data[] = [
            'student'      => $stu,
            'attendance'   => $att_score,
            'assignments'  => $as_score,
            'daily_exams'  => $uh_score,
            'uts'          => $uts_score,
            'ukk'          => $ukk_score,
            'final_grade'  => $final_grade,
            'predikat'     => $predikat,
            'status_pass'  => $status_pass
        ];
    }
}

$page_title = __t('akademik.gradebook.buku_rekap_nilai_akademik_terpadu', 'Buku Rekap Nilai Akademik Terpadu');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <div class="flex items-center gap-3">
            <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-purple-500/20 text-purple-400 text-lg border border-purple-500/30 shadow-lg shadow-purple-500/10">
                <i class="fa-solid fa-chart-column"></i>
            </span>
            <div>
                <h1 class="text-2xl font-bold text-white tracking-tight"><?= htmlspecialchars(__t('akademik.gradebook.buku_rekap_nilai_gabungan', 'Buku Rekap Nilai Gabungan')) ?></h1>
                <p class="text-sm text-slate-400">
                    <?= htmlspecialchars(__t('akademik.gradebook.akumulasi_nilai_presensi_10_tugas_20_uh', 'Akumulasi Nilai: Presensi (10%) + Tugas (20%) + UH/SLM CBT (20%) + UTS/STS CBT (25%) + UKK/SAS/SAT CBT (25%)')) ?>
                </p>
            </div>
        </div>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <button onclick="document.getElementById('modalCbtSync').classList.remove('hidden')" 
                class="rounded-xl border border-cyan-500/30 bg-cyan-500/10 hover:bg-cyan-500/20 px-3.5 py-2 text-xs font-semibold text-cyan-300 transition flex items-center gap-1.5 shadow-sm cursor-pointer">
            <i class="fa-solid fa-laptop-code text-cyan-400"></i> <?= htmlspecialchars(__t('akademik.gradebook.status_ujian_online_cbt', 'Status Ujian Online (CBT)')) ?>
        </button>

        <a href="gradebook_export.php?class_id=<?= $selected_class_id ?>&subject=<?= urlencode($selected_subject) ?>" 
           class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3.5 py-2 text-xs font-semibold text-emerald-300 transition flex items-center gap-1.5 shadow-sm">
            <i class="fa-solid fa-file-excel text-emerald-400"></i> <?= htmlspecialchars(__t('akademik.gradebook.export_excel', 'Export Excel')) ?>
        </a>
        <a href="gradebook_print.php?class_id=<?= $selected_class_id ?>&subject=<?= urlencode($selected_subject) ?>" 
           target="_blank"
           class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('akademik.gradebook.cetak_leger', 'Cetak Leger')) ?>
        </a>
        <?php
        $can_print_class_report = false;
        if ($selected_class_id > 0) {
            if (in_array($user_role, ['administrator', 'staf'], true)) {
                $can_print_class_report = true;
            } else {
                foreach ($classes as $cl_row) {
                    if ((int)$cl_row['id'] === (int)$selected_class_id && (int)($cl_row['homeroom_teacher_id'] ?? 0) === $user_id) {
                        $can_print_class_report = true;
                        break;
                    }
                }
            }
        }
        ?>
        <?php if ($can_print_class_report): ?>
            <a href="report_card_bulk.php?class_id=<?= $selected_class_id ?>" 
               target="_blank"
               class="rounded-xl border border-purple-500/30 bg-purple-500/10 hover:bg-purple-500/20 px-3.5 py-2 text-xs font-semibold text-purple-300 transition flex items-center gap-1.5 shadow-sm">
                <i class="fa-solid fa-graduation-cap text-purple-400"></i> <?= htmlspecialchars(__t('akademik.gradebook.cetak_e_rapor_kelas', 'Cetak E-Rapor Kelas')) ?>
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Filter Kelas & Mata Pelajaran -->
<div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur shadow-xl mb-6">
    <form method="GET" action="gradebook.php" class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 flex-wrap">
        <div class="flex flex-wrap items-center gap-3">
            <div>
                <label class="block text-[11px] font-semibold uppercase text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.gradebook.rombel_kelas', 'Rombel / Kelas:')) ?></label>
                <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-blue-500 focus:outline-none">
                    <option value="0"><?= htmlspecialchars(__t('akademik.common.semua_rombel', '-- Semua Rombel --')) ?></option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $selected_class_id === (int)$c['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars(__t('akademik.common.kelas', 'Kelas')) ?> <?= htmlspecialchars($c['name']) ?> <?= htmlspecialchars(__t('akademik.common.tingkat', '(Tingkat')) ?> <?= $c['grade_level'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="block text-[11px] font-semibold uppercase text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.gradebook.mata_pelajaran', 'Mata Pelajaran:')) ?></label>
                <select name="subject" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-purple-500 focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('akademik.gradebook.semua_mata_pelajaran_rata_rata_umum', '-- Semua Mata Pelajaran (Rata-Rata Umum) --')) ?></option>
                    <?php foreach ($subjects_list as $sbj): ?>
                        <option value="<?= htmlspecialchars($sbj) ?>" <?= $selected_subject === $sbj ? 'selected' : '' ?>>
                            <?= htmlspecialchars($sbj) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="text-xs text-slate-400 text-left sm:text-right">
            <div><?= htmlspecialchars(__t('akademik.common.tahun_ajaran_2', 'Tahun Ajaran:')) ?> <strong class="text-white"><?= htmlspecialchars($school_info['academic_year']) ?></strong></div>
            <div class="text-[11px] text-purple-400 font-mono mt-0.5">
                <?= htmlspecialchars(__t('akademik.gradebook.mode', 'Mode:')) ?> <?= !empty($selected_subject) ? __t('akademik.gradebook.spesifik_mapel', 'Spesifik Mapel') . htmlspecialchars($selected_subject) : __t('akademik.gradebook.akumulasi_rerata_seluruh_mapel', 'Akumulasi Rerata Seluruh Mapel') ?>
            </div>
        </div>
    </form>
</div>

<!-- Tabel Master Gradebook -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-xl backdrop-blur">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm text-slate-300">
            <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                <tr>
                    <th class="px-6 py-4"><?= htmlspecialchars(__t('akademik.common.no', 'No')) ?></th>
                    <th class="px-6 py-4"><?= htmlspecialchars(__t('akademik.common.nama_siswa', 'Nama Siswa')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.common.kelas', 'Kelas')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.gradebook.presensi_10', 'Presensi (10%)')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.gradebook.tugas_20', 'Tugas (20%)')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.gradebook.uh_slm_20', 'UH / SLM (20%)')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.gradebook.uts_sts_25', 'UTS / STS (25%)')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.gradebook.ukk_sas_25', 'UKK / SAS (25%)')) ?></th>
                    <th class="px-6 py-4 text-center font-bold text-white"><?= htmlspecialchars(__t('akademik.common.nilai_akhir', 'Nilai Akhir')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('akademik.common.predikat', 'Predikat')) ?></th>
                    <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('actions', 'Aksi')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                <?php if (empty($gradebook_data)): ?>
                    <tr>
                        <td colspan="11" class="px-6 py-12 text-center text-slate-400">
                            <?= htmlspecialchars(__t('akademik.gradebook.tidak_ada_data_siswa_pada_filter_ini', 'Tidak ada data siswa pada filter ini.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($gradebook_data as $idx => $row): 
                        $stu = $row['student'];
                        $final = $row['final_grade'];
                    ?>
                        <tr class="hover:bg-white/[0.02] transition">
                            <td class="px-6 py-4 text-xs font-mono text-slate-500"><?= $idx + 1 ?></td>
                            <td class="px-6 py-4">
                                <div class="font-semibold text-white"><?= htmlspecialchars($stu['name']) ?></div>
                                <div class="text-[11px] font-mono text-slate-400"><?= htmlspecialchars(__t('akademik.common.nisn', 'NISN:')) ?> <?= htmlspecialchars($stu['nisn'] ?: '-') ?></div>
                            </td>
                            <td class="px-4 py-4 text-center text-xs font-medium text-slate-300">
                                <?= htmlspecialchars($stu['class_name'] ?: 'Umum') ?>
                            </td>
                            <td class="px-4 py-4 text-center text-xs font-mono">
                                <span class="<?= $row['attendance'] >= 75 ? 'text-emerald-400' : 'text-rose-400 font-bold' ?>">
                                    <?= $row['attendance'] ?>%
                                </span>
                            </td>
                            <td class="px-4 py-4 text-center text-xs font-mono"><?= $row['assignments'] ?></td>
                            <td class="px-4 py-4 text-center text-xs font-mono text-cyan-300"><?= $row['daily_exams'] ?></td>
                            <td class="px-4 py-4 text-center text-xs font-mono text-purple-300"><?= $row['uts'] ?></td>
                            <td class="px-4 py-4 text-center text-xs font-mono text-indigo-300"><?= $row['ukk'] ?></td>
                            <td class="px-6 py-4 text-center font-bold font-mono text-base <?= $final >= 75 ? 'text-emerald-400' : 'text-rose-400' ?>">
                                <?= $final ?>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span class="inline-flex items-center justify-center rounded-lg border px-2.5 py-0.5 text-xs font-bold 
                                    <?= $row['predikat'] === 'A' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-400' : 
                                       ($row['predikat'] === 'B' ? 'border-blue-500/30 bg-blue-500/10 text-blue-400' : 
                                       ($row['predikat'] === 'C' ? 'border-amber-500/30 bg-amber-500/10 text-amber-400' : 
                                       'border-rose-500/30 bg-rose-500/10 text-rose-400')) ?>">
                                    <?= $row['predikat'] ?>
                                </span>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <a href="report_card.php?student_id=<?= $stu['id'] ?>" class="inline-flex items-center gap-1 rounded-lg border border-purple-500/30 bg-purple-500/10 px-2.5 py-1 text-xs font-semibold text-purple-300 hover:bg-purple-500/20 transition">
                                    <i class="fa-solid fa-file-invoice"></i> <?= htmlspecialchars(__t('akademik.gradebook.e_rapor', 'E-Rapor')) ?>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal Informasi Sinkronisasi CBT Online -->
<div id="modalCbtSync" class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-4 backdrop-blur-sm hidden">
    <div class="w-full max-w-2xl rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl">
        <div class="flex items-center justify-between pb-4 border-b border-white/10">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-laptop-code text-cyan-400"></i> <?= htmlspecialchars(__t('akademik.gradebook.sinkronisasi_hasil_ujian_cbt_ke_buku_nilai', 'Sinkronisasi Hasil Ujian CBT ke Buku Nilai')) ?>
            </h3>
            <button onclick="document.getElementById('modalCbtSync').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <div class="mt-4 space-y-3">
            <p class="text-xs text-slate-300 leading-relaxed">
                <?= htmlspecialchars(__t('akademik.gradebook.seluruh_pengerjaan_siswa_pada', 'Seluruh pengerjaan siswa pada')) ?> <strong><?= htmlspecialchars(__t('akademik.gradebook.modul_ujian_online_cbt', 'Modul Ujian Online (CBT)')) ?></strong> <?= htmlspecialchars(__t('akademik.gradebook.otomatis_terhubung_langsung_ke_kolom', 'otomatis terhubung langsung ke kolom')) ?> <em><?= htmlspecialchars(__t('akademik.gradebook.uh_cbt', 'UH CBT')) ?></em>, <em><?= htmlspecialchars(__t('akademik.gradebook.uts_cbt', 'UTS CBT')) ?></em><?= htmlspecialchars(__t('akademik.gradebook.dan', ', dan')) ?> <em><?= htmlspecialchars(__t('akademik.gradebook.ukk_cbt', 'UKK CBT')) ?></em> <?= htmlspecialchars(__t('akademik.gradebook.tanpa_perlu_input_nilai_manual_ganda', 'tanpa perlu input nilai manual ganda.')) ?>
            </p>

            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400 pt-2"><?= htmlspecialchars(__t('akademik.gradebook.daftar_paket_ujian_terhubung', 'Daftar Paket Ujian Terhubung:')) ?></h4>
            <div class="space-y-2">
                <?php if (empty($cbt_exams)): ?>
                    <p class="text-xs text-slate-500 italic py-2"><?= htmlspecialchars(__t('akademik.gradebook.belum_ada_paket_ujian_online_yang_dibuat', 'Belum ada paket ujian online yang dibuat pada mata pelajaran ini.')) ?></p>
                <?php else: ?>
                    <?php foreach ($cbt_exams as $ce): ?>
                        <div class="p-3 rounded-xl border border-white/5 bg-slate-950 flex items-center justify-between text-xs">
                            <div>
                                <span class="font-bold text-white block"><?= htmlspecialchars($ce['title']) ?> (<?= htmlspecialchars($ce['subject']) ?>)</span>
                                <span class="text-[11px] text-slate-400 uppercase"><?= htmlspecialchars(__t('berita.event_category', 'Kategori:')) ?> <?= htmlspecialchars($ce['category']) ?> <?= htmlspecialchars(__t('akademik.gradebook.o_durasi', '• Durasi:')) ?> <?= $ce['duration_minutes'] ?> <?= htmlspecialchars(__t('akademik.common.mnt', 'mnt')) ?></span>
                            </div>
                            <div class="text-right">
                                <span class="text-emerald-400 font-bold block"><?= $ce['total_takers'] ?> <?= htmlspecialchars(__t('akademik.gradebook.siswa_submit', 'Siswa Submit')) ?></span>
                                <span class="text-[11px] text-slate-500 font-mono"><?= htmlspecialchars(__t('akademik.gradebook.rerata', 'Rerata:')) ?> <?= round((float)$ce['avg_cbt_score'], 1) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="mt-6 pt-4 border-t border-white/10 flex items-center justify-between">
            <a href="../Modul-ujian/exams.php" class="text-xs font-bold text-cyan-400 hover:text-cyan-300">
                <?= htmlspecialchars(__t('akademik.gradebook.buka_manajemen_ujian_online_cbt', 'Buka Manajemen Ujian Online (CBT) →')) ?>
            </a>
            <button onclick="document.getElementById('modalCbtSync').classList.add('hidden')" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-xs font-bold text-white transition cursor-pointer">
                <?= htmlspecialchars(__t('common.close', 'Tutup')) ?>
            </button>
        </div>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
