<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/local_ai_helper.php";
require_once __DIR__ . "/../../config/report_card_helper.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$can_print = in_array($user_role, ['guru', 'staf', 'administrator'], true);

if (!$can_print) {
    header("Location: ../index.php?error=unauthorized");
    exit;
}

$school_info = getSchoolSettings($pdo);
$report_weights = reportWeightsFromSettings($school_info);
$period = reportPeriod(
    $_GET['academic_year'] ?? ($school_info['academic_year'] ?? null),
    $_GET['semester'] ?? ($school_info['academic_semester'] ?? null),
    $school_info['academic_year'] ?? null
);
$academic_year = $period['year'];
$current_semester = $period['semester'];
$is_genap = $period['semester'] === 'Genap';

$all_classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();

$class_id = 0;
if (isset($_GET['class_id']) && is_numeric($_GET['class_id'])) {
    $class_id = (int) $_GET['class_id'];
}

// Guru hanya boleh mencetak rapor kelas binaannya sebagai wali kelas.
$class_scope_error = '';
if ($user_role === 'guru') {
    $stmt_my = $pdo->prepare("SELECT id FROM classes WHERE homeroom_teacher_id = ? ORDER BY name ASC");
    $stmt_my->execute([$user_id]);
    $my_class_ids = array_map('intval', $stmt_my->fetchAll(PDO::FETCH_COLUMN));
    if (empty($my_class_ids)) {
        $class_scope_error = __t('akademik.report_card_bulk.bukan_wali_kelas', 'Anda bukan wali kelas dari rombel mana pun, sehingga tidak dapat mencetak rapor massal.');
    } else {
        $all_classes = array_values(array_filter($all_classes, fn($c) => in_array((int) $c['id'], $my_class_ids, true)));
        if ($class_id <= 0 || !in_array($class_id, $my_class_ids, true)) {
            $class_id = $my_class_ids[0];
        }
    }
} elseif ($class_id <= 0 && !empty($all_classes)) {
    $class_id = (int) $all_classes[0]['id'];
}

if ($class_scope_error !== '') {
    ?>
    <!DOCTYPE html>
    <html lang="<?= getCurrentLang() ?>">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= htmlspecialchars(__t('akademik.common.akses_ditolak', 'Akses Ditolak')) ?></title>
        <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    </head>
    <body class="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-4">
        <div class="max-w-md w-full rounded-3xl border border-rose-500/30 bg-slate-900 p-8 text-center">
            <h1 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('akademik.common.akses_ditolak', 'Akses Ditolak')) ?></h1>
            <p class="mt-2 text-xs text-slate-400"><?= htmlspecialchars($class_scope_error) ?></p>
            <a href="../index.php" class="mt-4 inline-flex items-center gap-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 px-6 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('akademik.common.kembali_ke_dashboard', 'Kembali ke Dashboard')) ?></a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// Ambil data kelas
$stmt_class = $pdo->prepare("
    SELECT c.*, u.name as teacher_name, u.nip as teacher_nip, u.title_degree as teacher_degree, u.signature_image as teacher_signature_image
    FROM classes c
    LEFT JOIN users u ON c.homeroom_teacher_id = u.id
    WHERE c.id = ?
");
$stmt_class->execute([$class_id]);
$class = $stmt_class->fetch();

if (!$class) {
    die(__t('akademik.report_card_bulk.kelas_tidak_ditemukan', 'Kelas tidak ditemukan.'));
}

// Semua siswa aktif di kelas ini.
$stmt_students = $pdo->prepare("
    SELECT id, name, nisn, gender, email
    FROM users
    WHERE class_id = ? AND role = 'siswa' AND status IN ('aktif', 'skorsing')
    ORDER BY name ASC
");
$stmt_students->execute([$class_id]);
$students = $stmt_students->fetchAll();

$dynamic_subjects = reportSubjectList($pdo);
if (empty($dynamic_subjects)) {
    $dynamic_subjects = ['Matematika', 'Bahasa Indonesia', 'Bahasa Inggris'];
}

// -------------------------------------------------------------
// Data batch untuk seluruh siswa (hindari N+1 query).
// -------------------------------------------------------------
$student_ids = array_map('intval', array_column($students, 'id'));
$att_map = [];
$notes_map = [];
$finalization_map = [];
$grade_map = [];
$p5_map = [];

if (!empty($student_ids)) {
    $in_clause = implode(',', $student_ids);

    // Presensi pada periode terpilih.
    $stmt = $pdo->prepare("
        SELECT student_id,
               COUNT(CASE WHEN status = 'hadir' THEN 1 END) AS hadir,
               COUNT(CASE WHEN status = 'terlambat' THEN 1 END) AS terlambat,
               COUNT(CASE WHEN status = 'sakit' THEN 1 END) AS sakit,
               COUNT(CASE WHEN status = 'izin' THEN 1 END) AS izin,
               COUNT(CASE WHEN status = 'alpa' THEN 1 END) AS alpa,
               COUNT(*) AS total
        FROM student_attendance
        WHERE student_id IN ($in_clause) AND `date` BETWEEN ? AND ?
        GROUP BY student_id
    ");
    $stmt->execute([$period['start'], $period['end']]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $present = (int) $row['hadir'] + (int) $row['terlambat'];
        $total = (int) $row['total'];
        $att_map[(int) $row['student_id']] = [
            'hadir' => (int) $row['hadir'],
            'terlambat' => (int) $row['terlambat'],
            'sakit' => (int) $row['sakit'],
            'izin' => (int) $row['izin'],
            'alpa' => (int) $row['alpa'],
            'total' => $total,
            'present' => $present,
            'pct' => $total > 0 ? round($present / $total * 100, 1) : null,
        ];
    }

    // Catatan rapor periode ini.
    $stmt = $pdo->prepare("SELECT * FROM student_report_notes WHERE student_id IN ($in_clause) AND academic_year = ? AND semester = ?");
    $stmt->execute([$academic_year, $current_semester]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $notes_map[(int) $row['student_id']] = $row;
    }

    // Finalisasi rapor periode ini.
    try {
        $stmt = $pdo->prepare("SELECT * FROM student_report_finalizations WHERE student_id IN ($in_clause) AND academic_year = ? AND semester = ?");
        $stmt->execute([$academic_year, $current_semester]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['snapshot'] = json_decode((string) ($row['snapshot_json'] ?? ''), true) ?: [];
            $finalization_map[(int) $row['student_id']] = $row;
        }
    } catch (Throwable $e) {
        $finalization_map = [];
    }

    // Komponen nilai tugas.
    $grade_raw = [];
    $stmt = $pdo->prepare("
        SELECT s.student_id, a.subject, s.score
        FROM assignment_submissions s
        JOIN assignments a ON a.id = s.assignment_id
        WHERE s.student_id IN ($in_clause)
          AND s.status = 'selesai'
          AND s.score IS NOT NULL
          AND DATE(COALESCE(a.due_date, a.created_at)) BETWEEN ? AND ?
    ");
    $stmt->execute([$period['start'], $period['end']]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $subject = reportCanonicalSubject((string) $row['subject'], $dynamic_subjects);
        $sid = (int) $row['student_id'];
        $grade_raw[$sid][$subject]['tugas'][] = (float) $row['score'];
    }

    // Komponen nilai ujian.
    $stmt = $pdo->prepare("
        SELECT es.student_id, e.subject, e.category, es.score
        FROM exam_submissions es
        JOIN exams e ON e.id = es.exam_id
        WHERE es.student_id IN ($in_clause)
          AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
          AND DATE(COALESCE(e.start_time, e.due_date, e.created_at)) BETWEEN ? AND ?
        ORDER BY COALESCE(e.start_time, e.due_date, e.created_at) ASC, e.id ASC
    ");
    $stmt->execute([$period['start'], $period['end']]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $component = reportExamComponent((string) ($row['category'] ?? ''));
        if ($component === null) {
            continue;
        }
        $subject = reportCanonicalSubject((string) $row['subject'], $dynamic_subjects);
        $sid = (int) $row['student_id'];
        $grade_raw[$sid][$subject][$component][] = (float) $row['score'];
    }

    foreach ($grade_raw as $sid => $subjects) {
        foreach ($subjects as $subject => $components) {
            $grade_map[$sid][$subject] = [
                'tugas' => reportAverage($components['tugas'] ?? []),
                'uh' => reportAverage($components['uh'] ?? []),
                'sts' => reportAverage($components['sts'] ?? []),
                'sas' => reportAverage($components['sas'] ?? []),
            ];
        }
    }

    // Ringkasan P5 per siswa (satu query untuk seluruh kelas).
    try {
        $stmt = $pdo->prepare("
            SELECT a.student_id, p.id AS project_id, p.title, p.theme, p.phase, p.academic_year,
                   d.dimension, d.sub_element, a.predicate, n.facilitator_notes
            FROM p5_student_assessments a
            JOIN p5_projects p ON p.id = a.project_id
            JOIN p5_project_dimensions d ON d.id = a.dimension_id
            LEFT JOIN p5_student_notes n ON n.project_id = p.id AND n.student_id = a.student_id
            WHERE a.student_id IN ($in_clause)
              AND SUBSTRING_INDEX(TRIM(p.academic_year), ' ', 1) = ?
              AND (p.semester = ? OR (p.semester IS NULL AND p.created_at BETWEEN ? AND ?))
            ORDER BY a.student_id ASC, p.id ASC, d.id ASC
        ");
        $stmt->execute([$academic_year, $current_semester, $period['start_datetime'], $period['end_datetime']]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $sid = (int) $row['student_id'];
            $pid = (int) $row['project_id'];
            if (!isset($p5_map[$sid][$pid])) {
                $p5_map[$sid][$pid] = [
                    'id' => $pid,
                    'title' => (string) $row['title'],
                    'theme' => (string) $row['theme'],
                    'phase' => (string) $row['phase'],
                    'academic_year' => (string) $row['academic_year'],
                    'note' => (string) ($row['facilitator_notes'] ?? ''),
                    'dimensions' => [],
                ];
            }
            $p5_map[$sid][$pid]['dimensions'][] = [
                'dimension' => (string) $row['dimension'],
                'element' => '',
                'sub_element' => (string) $row['sub_element'],
                'predicate' => $row['predicate'] !== null ? (string) $row['predicate'] : null,
            ];
        }
    } catch (Throwable $e) {
        $p5_map = [];
    }
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('akademik.common.cetak_rapor_massal_kelas', 'Cetak Rapor Massal - Kelas')) ?> <?= htmlspecialchars($class['name']) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            background-color: #0f172a;
            color: #1e293b;
        }
        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body {
                background: white !important;
                color: black !important;
                font-size: 10.5pt !important;
            }
            .no-print {
                display: none !important;
            }
            .report-card-sheet {
                page-break-after: always;
                break-after: page;
                margin: 0 !important;
                padding: 15mm 15mm !important;
                border: none !important;
                box-shadow: none !important;
                background: white !important;
                color: black !important;
            }
            .report-card-sheet:last-child {
                page-break-after: avoid;
                break-after: avoid;
            }
            table th, table td {
                border-color: #cbd5e1 !important;
                color: black !important;
            }
        }
    </style>
</head>
<body class="p-4 sm:p-8">

    <!-- Top floating print action bar (hidden on print) -->
    <div class="max-w-4xl mx-auto mb-6 p-4 rounded-2xl bg-slate-900 border border-white/10 text-white flex flex-wrap items-center justify-between gap-4 shadow-2xl no-print">
        <div>
            <h1 class="text-sm font-bold flex items-center gap-2">
                <i class="fa-solid fa-print text-blue-400"></i>
                <?= htmlspecialchars(__t('akademik.common.cetak_rapor_massal_kelas', 'Cetak Rapor Massal - Kelas')) ?> <?= htmlspecialchars($class['name']) ?>
            </h1>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('akademik.common.total', 'Total')) ?> <?= count($students) ?> <?= htmlspecialchars(__t('akademik.report_card_bulk.siswa_o_standar_kurikulum_merdeka_e_rapor', 'siswa • Standar Kurikulum Merdeka e-Rapor A4')) ?></p>
        </div>
        
        <form method="GET" class="flex flex-wrap items-center gap-2">
            <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none">
                <?php foreach ($all_classes as $cl): ?>
                    <option value="<?= $cl['id'] ?>" <?= ($class_id == $cl['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars(__t('akademik.common.kelas', 'Kelas')) ?> <?= htmlspecialchars($cl['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <select name="semester" onchange="this.form.submit()" class="rounded-xl border border-purple-500/30 bg-purple-500/10 px-3 py-1.5 text-xs font-semibold text-purple-300 focus:outline-none">
                <option value="Ganjil" <?= ($current_semester === 'Ganjil') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.common.sem_ganjil', 'Sem. Ganjil')) ?></option>
                <option value="Genap" <?= ($current_semester === 'Genap') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.common.sem_genap', 'Sem. Genap')) ?></option>
            </select>
            <input type="text" name="academic_year" value="<?= htmlspecialchars($academic_year) ?>" title="<?= htmlspecialchars(__t('akademik.report_card_bulk.tekan_enter_untuk_menerapkan', 'Tekan Enter untuk menerapkan'), ENT_QUOTES, 'UTF-8') ?>"
                   class="w-24 bg-slate-950 border border-white/10 rounded-xl px-2 py-1.5 text-xs text-white text-center font-mono">
            <button type="submit" class="px-2.5 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs text-slate-300" title="<?= htmlspecialchars(__t('akademik.report_card_bulk.terapkan_filter', 'Terapkan Filter'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-check"></i>
            </button>
            <button type="button" onclick="window.history.back()" class="px-3.5 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-xs text-slate-300">
                <i class="fa-solid fa-arrow-left mr-1"></i> <?= htmlspecialchars(__t('common.back', 'Kembali')) ?>
            </button>
            <button type="button" onclick="window.print()" class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white font-bold text-xs flex items-center gap-1.5 shadow-lg shadow-blue-500/30 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('akademik.report_card_bulk.cetak_semua', 'Cetak Semua (')) ?><?= count($students) ?> <?= htmlspecialchars(__t('akademik.report_card_bulk.rapor', 'Rapor)')) ?>
            </button>
        </form>
    </div>

    <?php if (empty($students)): ?>
        <div class="max-w-md mx-auto my-12 p-8 text-center bg-slate-900 rounded-3xl border border-white/10 text-slate-300">
            <p class="text-sm"><?= htmlspecialchars(__t('akademik.report_card_bulk.tidak_ada_siswa_yang_terdaftar_di_kelas', 'Tidak ada siswa yang terdaftar di kelas')) ?> <?= htmlspecialchars($class['name']) ?>.</p>
        </div>
    <?php else: ?>
        <div class="max-w-4xl mx-auto space-y-8">
            <?php foreach ($students as $stu):
                $s_id = (int)$stu['id'];

                $att = $att_map[$s_id] ?? ['hadir' => 0, 'terlambat' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0, 'total' => 0, 'present' => 0, 'pct' => null];
                $rn = $notes_map[$s_id] ?? [
                    'homeroom_notes' => '',
                    'extracurricular' => '',
                    'decision_status' => 'belum_ditetapkan',
                    'target_next_class' => '',
                    'subject_descriptions' => null,
                    'pkl_internship' => null,
                    'ukk_vocational' => null,
                ];
                $fin = $finalization_map[$s_id] ?? null;
                $report_status = (string)($fin['status'] ?? 'draft');
                $is_finalized = in_array($report_status, ['final', 'locked'], true);
                $snapshot = ($is_finalized && !empty($fin['snapshot'])) ? $fin['snapshot'] : null;
                $p5_projects = array_values($p5_map[$s_id] ?? []);

                if ($snapshot && isset($snapshot['notes']) && is_array($snapshot['notes'])) {
                    $rn = array_merge($rn, $snapshot['notes']);
                }

                $custom_subj_descs = [];
                if (!empty($rn['subject_descriptions'])) {
                    $decoded_sd = json_decode((string)$rn['subject_descriptions'], true);
                    if (is_array($decoded_sd)) {
                        $custom_subj_descs = $decoded_sd;
                    }
                }

                $pkl_entries = [];
                if (!empty($rn['pkl_internship'])) {
                    $decoded_pkl = json_decode((string)$rn['pkl_internship'], true);
                    if (is_array($decoded_pkl)) {
                        $pkl_entries = $decoded_pkl;
                    }
                }

                $academic_records = [];
                $avg_total = null;

                if ($snapshot && isset($snapshot['grades']) && is_array($snapshot['grades'])) {
                    // Rapor final: pakai snapshot yang sudah disahkan.
                    $academic_records = $snapshot['grades'];
                    if (isset($snapshot['attendance']) && is_array($snapshot['attendance'])) {
                        $att = array_merge($att, $snapshot['attendance']);
                    }
                    $avg_total = $snapshot['average'] ?? null;
                    if (isset($snapshot['p5']) && is_array($snapshot['p5'])) {
                        $p5_projects = $snapshot['p5'];
                    }
                } else {
                    $total_score_sum = 0.0;
                    $scored_count = 0;
                    foreach ($dynamic_subjects as $sub) {
                        $comp = $grade_map[$s_id][$sub] ?? ['tugas' => null, 'uh' => null, 'sts' => null, 'sas' => null];
                        $final_val = reportWeightedScore($comp, null, $report_weights);
                        $has_custom = isset($custom_subj_descs[$sub]) && trim((string)$custom_subj_descs[$sub]) !== '';

                        if ($has_custom) {
                            $desc = trim((string)$custom_subj_descs[$sub]);
                        } elseif ($final_val === null) {
                            $desc = __t('akademik.report_card_bulk.belum_ada_penilaian_sumatif', 'Belum ada penilaian sumatif pada periode ini.');
                        } else {
                            $narrative = localAiReportNarrative([
                                'subject' => $sub,
                                'score' => $final_val,
                                'predicate' => '',
                                'show_predicate' => false,
                                'show_threshold' => false,
                                'components' => array_filter([
                                    'Tugas' => $comp['tugas'],
                                    'Sumatif Lingkup Materi' => $comp['uh'],
                                    'STS' => $comp['sts'],
                                    'SAS/US' => $comp['sas'],
                                ], fn($v) => $v !== null),
                                'attendance' => (float)($att['pct'] ?? 100),
                            ]);
                            $desc = "Capaian Tertinggi: {$narrative['strength']} Perlu Peningkatan: {$narrative['growth']}";
                        }

                        if ($final_val !== null) {
                            $total_score_sum += $final_val;
                            $scored_count++;
                        }

                        $academic_records[] = [
                            'subject' => $sub,
                            'na' => $final_val,
                            'deskripsi' => $desc,
                        ];
                    }
                    $avg_total = $scored_count > 0 ? round($total_score_sum / $scored_count, 1) : null;
                }

                $decision_status = $rn['decision_status'] ?? 'belum_ditetapkan';
                $target_next_class = $rn['target_next_class'] ?? '';
            ?>
                <!-- LEMBAR RAPOR PER SISWA -->
                <div class="report-card-sheet bg-white p-8 sm:p-10 rounded-2xl shadow-xl text-slate-800 border border-slate-200">
                    
                    <!-- KOP RAPOR -->
                    <div class="flex items-center gap-4 border-b-2 border-slate-800 pb-4 mb-5">
                        <?php 
                            $clean_bulk_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                            $bulk_logo_exists = !empty($clean_bulk_logo) && (strpos($clean_bulk_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
                        ?>
                        <?php if ($bulk_logo_exists): ?>
                            <img src="<?= htmlspecialchars($clean_bulk_logo) ?>" alt="<?= htmlspecialchars(__t('akademik.common.logo', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 object-contain shrink-0">
                        <?php else: ?>
                            <div class="h-16 w-16 rounded-2xl bg-blue-700 text-white flex items-center justify-center text-2xl font-black shrink-0">
                                <i class="fa-solid fa-graduation-cap"></i>
                            </div>
                        <?php endif; ?>
                        <div class="flex-1 text-center pr-6">
                            <h2 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-900">
                                <?= htmlspecialchars($school_info['school_name'] ?? 'SMA Bina Bangsa Nusantara') ?>
                            </h2>
                            <p class="text-xs text-slate-600 mt-0.5"><?= htmlspecialchars($school_info['school_address'] ?? 'Jakarta') ?></p>
                            <p class="text-[11px] text-slate-500 font-mono"><?= htmlspecialchars(__t('akademik.common.telepon', 'Telepon:')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '-') ?> <?= htmlspecialchars(__t('akademik.common.o_email', '• Email:')) ?> <?= htmlspecialchars($school_info['school_email'] ?? '-') ?></p>
                            <div class="inline-block mt-2 px-3 py-0.5 border border-slate-700 font-bold uppercase tracking-wider text-xs">
                                <?= htmlspecialchars(__t('akademik.common.laporan_hasil_belajar_peserta_didik_e', 'Laporan Hasil Belajar Peserta Didik (E-Rapor)')) ?>
                            </div>
                        </div>
                    </div>

                    <!-- IDENTITAS SISWA -->
                    <div class="grid grid-cols-2 gap-3 text-xs mb-5 bg-slate-50 p-3.5 rounded-lg border border-slate-200">
                        <div class="space-y-1">
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('akademik.common.nama_siswa', 'Nama Siswa')) ?></span><span class="font-bold text-slate-900">: <?= htmlspecialchars($stu['name']) ?></span></div>
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('tracer.nisn', 'NISN')) ?></span><span class="font-mono text-slate-800">: <?= htmlspecialchars($stu['nisn'] ?: '-') ?></span></div>
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('akademik.common.kelas_rombel', 'Kelas / Rombel')) ?></span><span class="font-bold text-slate-800">: <?= htmlspecialchars($class['name']) ?></span></div>
                        </div>
                        <div class="space-y-1">
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('akademik.common.semester', 'Semester')) ?></span><span class="font-semibold text-slate-900">: <?= htmlspecialchars($current_semester) ?></span></div>
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('akademik.common.tahun_ajaran', 'Tahun Ajaran')) ?></span><span class="text-slate-800">: <?= htmlspecialchars($academic_year) ?></span></div>
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('akademik.common.fase', 'Fase')) ?></span><span class="font-semibold text-slate-800">: <?= htmlspecialchars(reportFaseFromGradeLevel($class['grade_level'] ?? '')) ?></span></div>
                            <div class="flex"><span class="w-32 text-slate-500"><?= htmlspecialchars(__t('akademik.common.status_rapor', 'Status Rapor')) ?></span><span class="font-bold <?= $report_status === 'locked' ? 'text-emerald-700' : ($report_status === 'final' ? 'text-blue-700' : 'text-amber-700') ?>">: <?= $report_status === 'locked' ? 'Disahkan (terkunci)' : ($report_status === 'final' ? 'Final' : 'Draf') ?></span></div>
                        </div>
                    </div>

                    <!-- TABEL NILAI AKADEMIK -->
                    <div class="mb-5">
                        <h3 class="text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5"><?= htmlspecialchars(__t('akademik.report_card_bulk.a_capaian_kompetensi_akademik', 'A. Capaian Kompetensi Akademik')) ?></h3>
                        <table class="w-full text-left text-xs border-collapse border border-slate-300">
                            <thead class="bg-slate-100 font-bold text-slate-700 text-[11px]">
                                <tr>
                                    <th class="border border-slate-300 p-2 text-center w-8"><?= htmlspecialchars(__t('akademik.common.no', 'No')) ?></th>
                                    <th class="border border-slate-300 p-2"><?= htmlspecialchars(__t('akademik.common.mata_pelajaran', 'Mata Pelajaran')) ?></th>
                                    <th class="border border-slate-300 p-2 text-center w-16"><?= htmlspecialchars(__t('akademik.common.nilai_sumatif', 'Nilai Sumatif')) ?></th>
                                    <th class="border border-slate-300 p-2"><?= htmlspecialchars(__t('akademik.report_card_bulk.deskripsi_capaian_pembelajaran', 'Deskripsi Capaian Pembelajaran')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $no = 1; foreach ($academic_records as $rec): ?>
                                    <tr>
                                        <td class="border border-slate-300 p-2 text-center"><?= $no++ ?></td>
                                        <td class="border border-slate-300 p-2 font-semibold text-slate-900"><?= htmlspecialchars($rec['subject']) ?></td>
                                        <td class="border border-slate-300 p-2 text-center font-bold text-slate-900"><?= ($rec['na'] ?? null) !== null ? number_format((float)$rec['na'], 1) : '-' ?></td>
                                        <td class="border border-slate-300 p-2 text-[11px] text-slate-700 leading-snug"><?= nl2br(htmlspecialchars((string)($rec['deskripsi'] ?? ''), ENT_QUOTES, 'UTF-8')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- EKSTRAKURIKULER & KETIDAKHADIRAN -->
                    <div class="grid grid-cols-2 gap-4 mb-5 text-xs">
                        <div class="border border-slate-300 p-3 rounded-lg">
                            <h4 class="font-bold text-slate-800 uppercase text-[11px] mb-1"><?= htmlspecialchars(__t('akademik.report_card_bulk.b_ekstrakurikuler', 'B. Ekstrakurikuler')) ?></h4>
                            <p class="text-slate-600 whitespace-pre-line"><?= htmlspecialchars(($rn['extracurricular'] ?? '') ?: __t('akademik.report_card_bulk.belum_ada_data_ekstrakurikuler', 'Belum ada data ekstrakurikuler.')) ?></p>
                        </div>
                        <div class="border border-slate-300 p-3 rounded-lg">
                            <h4 class="font-bold text-slate-800 uppercase text-[11px] mb-1"><?= htmlspecialchars(__t('akademik.report_card_bulk.c_ketidakhadiran', 'C. Ketidakhadiran')) ?></h4>
                            <div class="space-y-0.5 text-slate-600">
                                <div class="flex justify-between"><span><?= htmlspecialchars(__t('akademik.report_card_bulk.sakit', 'Sakit:')) ?></span> <span class="font-bold"><?= (int)$att['sakit'] ?> <?= htmlspecialchars(__t('akademik.common.hari', 'hari')) ?></span></div>
                                <div class="flex justify-between"><span><?= htmlspecialchars(__t('akademik.report_card_bulk.izin', 'Izin:')) ?></span> <span class="font-bold"><?= (int)$att['izin'] ?> <?= htmlspecialchars(__t('akademik.common.hari', 'hari')) ?></span></div>
                                <div class="flex justify-between"><span><?= htmlspecialchars(__t('akademik.report_card_bulk.tanpa_keterangan', 'Tanpa Keterangan:')) ?></span> <span class="font-bold"><?= (int)$att['alpa'] ?> <?= htmlspecialchars(__t('akademik.common.hari', 'hari')) ?></span></div>
                                <div class="flex justify-between border-t border-slate-200 pt-0.5 mt-0.5"><span><?= htmlspecialchars(__t('akademik.report_card_bulk.hadir', 'Hadir:')) ?></span> <span class="font-bold"><?= (int)($att['present'] ?? 0) ?> <?= htmlspecialchars(__t('akademik.common.hari_2', 'hari (')) ?><?= ($att['pct'] ?? null) !== null ? $att['pct'] . '%' : '-' ?>)</span></div>
                            </div>
                        </div>
                    </div>

                    <!-- CATATAN WALI KELAS -->
                    <div class="border border-slate-300 p-3.5 rounded-lg mb-5 text-xs">
                        <h4 class="font-bold text-slate-800 uppercase text-[11px] mb-1"><?= htmlspecialchars(__t('akademik.report_card_bulk.d_catatan_wali_kelas', 'D. Catatan Wali Kelas')) ?></h4>
                        <?php if (trim((string)($rn['homeroom_notes'] ?? '')) !== ''): ?>
                            <p class="text-slate-700 italic">"<?= nl2br(htmlspecialchars($rn['homeroom_notes'])) ?>"</p>
                        <?php else: ?>
                            <p class="text-slate-400 italic"><?= htmlspecialchars(__t('akademik.common.belum_diisi_oleh_wali_kelas', 'Belum diisi oleh wali kelas.')) ?></p>
                        <?php endif; ?>
                    </div>

                    <!-- PKL / MAGANG (Opsional SMK) -->
                    <?php if (!empty($pkl_entries)): ?>
                        <div class="border border-slate-300 p-3 rounded-lg mb-5 text-xs">
                            <h4 class="font-bold text-slate-800 uppercase text-[11px] mb-1.5"><?= htmlspecialchars(__t('akademik.report_card_bulk.e_praktik_kerja_lapangan_pkl', 'E. Praktik Kerja Lapangan (PKL)')) ?></h4>
                            <table class="w-full text-left border-collapse border border-slate-200 text-[11px]">
                                <thead class="bg-slate-50 font-bold">
                                    <tr>
                                        <th class="border border-slate-200 p-1.5"><?= htmlspecialchars(__t('akademik.common.mitra_dudi', 'Mitra DUDI')) ?></th>
                                        <th class="border border-slate-200 p-1.5"><?= htmlspecialchars(__t('akademik.common.lokasi', 'Lokasi')) ?></th>
                                        <th class="border border-slate-200 p-1.5 text-center"><?= htmlspecialchars(__t('akademik.common.durasi', 'Durasi')) ?></th>
                                        <th class="border border-slate-200 p-1.5 text-center"><?= htmlspecialchars(__t('akademik.common.nilai', 'Nilai')) ?></th>
                                        <th class="border border-slate-200 p-1.5"><?= htmlspecialchars(__t('akademik.report_card_bulk.keterangan', 'Keterangan')) ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($pkl_entries as $pke): ?>
                                        <tr>
                                            <td class="border border-slate-200 p-1.5 font-semibold"><?= htmlspecialchars($pke['mitra'] ?? '-') ?></td>
                                            <td class="border border-slate-200 p-1.5"><?= htmlspecialchars($pke['lokasi'] ?? '-') ?></td>
                                            <td class="border border-slate-200 p-1.5 text-center"><?= htmlspecialchars($pke['durasi'] ?? '-') ?></td>
                                            <td class="border border-slate-200 p-1.5 text-center font-bold text-blue-700"><?= htmlspecialchars($pke['nilai'] ?? '-') ?></td>
                                            <td class="border border-slate-200 p-1.5"><?= htmlspecialchars($pke['keterangan'] ?? '-') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <?php if (trim((string)($rn['ukk_vocational'] ?? '')) !== ''): ?>
                        <div class="border border-slate-300 p-3 rounded-lg mb-5 text-xs">
                            <h4 class="font-bold text-slate-800 uppercase text-[11px] mb-1"><?= htmlspecialchars(__t('akademik.report_card_bulk.e_uji_kompetensi_keahlian_ukk', 'E. Uji Kompetensi Keahlian (UKK)')) ?></h4>
                            <p class="text-slate-700 whitespace-pre-line"><?= nl2br(htmlspecialchars($rn['ukk_vocational'])) ?></p>
                        </div>
                    <?php endif; ?>

                    <!-- RAPOR P5 -->
                    <div class="border border-slate-300 p-3 rounded-lg mb-5 text-xs">
                        <h4 class="font-bold text-slate-800 uppercase text-[11px] mb-1.5"><?= htmlspecialchars(__t('akademik.report_card_bulk.f_projek_penguatan_profil_pelajar', 'F. Projek Penguatan Profil Pelajar Pancasila (P5)')) ?></h4>
                        <?php if (!empty($p5_projects)): ?>
                            <div class="space-y-2">
                                <?php foreach ($p5_projects as $prj): ?>
                                    <div>
                                        <p class="font-semibold text-slate-800"><?= htmlspecialchars($prj['title'] ?? '-') ?></p>
                                        <p class="text-[10px] text-slate-500"><?= htmlspecialchars($prj['theme'] ?? '') ?></p>
                                        <div class="mt-1 space-y-0.5">
                                            <?php foreach (($prj['dimensions'] ?? []) as $dim): ?>
                                                <div class="flex justify-between gap-2 text-[11px] text-slate-600">
                                                    <span><?= htmlspecialchars($dim['dimension'] ?? '-') ?> <span class="text-slate-400">(<?= htmlspecialchars($dim['sub_element'] ?? '-') ?>)</span></span>
                                                    <span class="font-mono font-bold text-slate-800"><?= htmlspecialchars(reportP5PredicateLabel($dim['predicate'] ?? null)) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if (!empty($prj['note'])): ?><p class="mt-1 italic text-[10px] text-slate-500">"<?= htmlspecialchars($prj['note']) ?>"</p><?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-slate-400 italic"><?= htmlspecialchars(__t('akademik.report_card_bulk.belum_ada_asesmen_p5_pada_tahun_ajaran_ini', 'Belum ada asesmen P5 pada tahun ajaran ini.')) ?></p>
                        <?php endif; ?>
                    </div>

                    <!-- KOTAK KEPUTUSAN KENAIKAN KELAS / KELULUSAN -->
                    <div class="border-2 <?= $decision_status === 'tinggal_kelas' || $decision_status === 'tidak_lulus' ? 'border-rose-400 bg-rose-50/50' : 'border-slate-800 bg-slate-50' ?> p-3.5 rounded-lg mb-6 text-xs">
                        <div class="font-bold uppercase tracking-wider text-slate-900 mb-1 flex items-center justify-between">
                            <span><?= htmlspecialchars(__t('akademik.common.keputusan_hasil_akhir_pembelajaran', 'Keputusan Hasil Akhir Pembelajaran')) ?></span>
                            <span class="font-mono text-[10px] text-slate-600"><?= htmlspecialchars(__t('akademik.report_card_bulk.sem', 'Sem.')) ?> <?= htmlspecialchars($current_semester) ?> <?= htmlspecialchars(__t('akademik.common.t_a_2', '- T.A')) ?> <?= htmlspecialchars($academic_year) ?></span>
                        </div>
                        <?php if ($is_genap || in_array($decision_status, ['naik_kelas', 'tinggal_kelas', 'lulus', 'tidak_lulus'])): ?>
                            <p class="text-slate-700 mb-1.5"><?= htmlspecialchars(__t('akademik.report_card_bulk.berdasarkan_hasil_pencapaian_kompetensi', 'Berdasarkan hasil pencapaian kompetensi seluruh mata pelajaran, peserta didik ditetapkan:')) ?></p>
                            <div class="p-2 border border-slate-300 rounded bg-white font-bold text-xs flex items-center gap-2">
                                <?php if ($decision_status === 'naik_kelas'): ?>
                                    <span class="text-emerald-700"><?= htmlspecialchars(__t('akademik.report_card_bulk.naik_ke_kelas', '✓ NAIK KE KELAS:')) ?></span>
                                    <span class="bg-emerald-100 text-emerald-800 px-2 py-0.5 rounded border border-emerald-300"><?= htmlspecialchars(!empty($target_next_class) ? $target_next_class : 'Tingkat Selanjutnya') ?></span>
                                <?php elseif ($decision_status === 'tinggal_kelas'): ?>
                                    <span class="text-rose-700"><?= htmlspecialchars(__t('akademik.report_card_bulk.tinggal_di_kelas', '✗ TINGGAL DI KELAS:')) ?></span>
                                    <span class="bg-rose-100 text-rose-800 px-2 py-0.5 rounded border border-rose-300"><?= htmlspecialchars(!empty($target_next_class) ? $target_next_class : $class['name']) ?></span>
                                <?php elseif ($decision_status === 'lulus'): ?>
                                    <span class="text-emerald-700"><?= htmlspecialchars(__t('akademik.report_card_bulk.lulus', '✓ LULUS')) ?></span>
                                    <span class="text-slate-600 font-normal text-[11px]"><?= htmlspecialchars(__t('akademik.report_card_bulk.telah_menyelesaikan_seluruh_program', '(Telah menyelesaikan seluruh program pembelajaran)')) ?></span>
                                <?php elseif ($decision_status === 'tidak_lulus'): ?>
                                    <span class="text-rose-700"><?= htmlspecialchars(__t('akademik.report_card_bulk.tidak_lulus', '✗ TIDAK LULUS')) ?></span>
                                <?php else: ?>
                                    <span class="text-amber-700 italic font-normal"><?= htmlspecialchars(__t('akademik.report_card_bulk.status_kenaikan_kelas_belum_ditetapkan', 'Status kenaikan kelas belum ditetapkan wali kelas.')) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-slate-700"><strong><?= htmlspecialchars(__t('akademik.common.semester_ganjil_2', 'Semester Ganjil:')) ?></strong> <?= htmlspecialchars(__t('akademik.common.peserta_didik_melanjutkan_kegiatan', 'Peserta didik melanjutkan kegiatan pembelajaran ke Semester Genap.')) ?></p>
                        <?php endif; ?>
                    </div>

                    <!-- TANDA TANGAN -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs text-center pt-2 items-end">
                        <div>
                            <p class="text-slate-600"><?= htmlspecialchars(__t('akademik.common.mengetahui', 'Mengetahui,')) ?><br><?= htmlspecialchars(__t('akademik.common.orang_tua_wali_murid', 'Orang Tua / Wali Murid')) ?></p>
                            <div class="h-16"></div>
                            <p class="border-t border-slate-400 font-bold text-slate-800 mx-4 pt-1">( .................................... )</p>
                        </div>
                        <div>
                            <?= renderOfficialSignatureHtml($pdo, 'wali_kelas', [
                                'teacher_id' => $class['homeroom_teacher_id'] ?? 0,
                                'custom_name' => !empty($class['teacher_name']) ? ($class['teacher_name'] . (!empty($class['teacher_degree']) ? ', ' . $class['teacher_degree'] : '')) : null,
                                'custom_nip' => $class['teacher_nip'] ?? null,
                                'custom_signature_image' => $class['teacher_signature_image'] ?? null,
                                'custom_title' => __t('akademik.report_card.wali_kelas', 'Wali Kelas') . ($class['name'] ?? ''),
                                'doc_type' => 'RAPOR',
                                'doc_num' => 'RAPOR-' . $stu['id'] . '-' . ($stu['nisn'] ?: '2026'),
                                'student_name' => $stu['name'],
                                'show_city_date' => true,
                                'align' => 'center'
                            ]) ?>
                        </div>
                        <div>
                            <p class="text-slate-600"><?= htmlspecialchars(__t('akademik.common.mengetahui', 'Mengetahui,')) ?></p>
                            <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                                'doc_type' => 'RAPOR',
                                'doc_num' => 'RAPOR-' . $stu['id'] . '-' . ($stu['nisn'] ?: '2026'),
                                'student_name' => $stu['name'],
                                'show_city_date' => false,
                                'align' => 'center'
                            ]) ?>
                        </div>
                    </div>

                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</body>
</html>
