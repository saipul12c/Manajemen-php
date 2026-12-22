<?php
require_once __DIR__ . '/../../config/database.php';
requireRole(['administrator', 'staf', 'guru']);

$userId = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$errors = [];
$message = $_SESSION['competency_analytics_flash'] ?? '';
unset($_SESSION['competency_analytics_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!validateCsrfToken()) {
        $errors[] = __t('admin.competency_analytics.csrf_invalid', 'Token keamanan tidak valid. Muat ulang halaman lalu coba kembali.');
    } elseif ($action === 'create_competency') {
        $subject = trim((string)($_POST['subject_name'] ?? ''));
        $code = trim((string)($_POST['competency_code'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $grade = trim((string)($_POST['grade_level'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        if ($subject === '' || $code === '' || $title === '' || mb_strlen($subject) > 120 || mb_strlen($code) > 40 || mb_strlen($title) > 200 || mb_strlen($grade) > 30) {
            $errors[] = __t('admin.competency_analytics.required_fields', 'Mata pelajaran, kode, dan judul kompetensi wajib diisi dengan panjang yang valid.');
        } else {
            try {
                $stmt = $pdo->prepare("
                    SELECT id FROM learning_competencies
                    WHERE subject_name = ? AND competency_code = ? AND COALESCE(grade_level, '') = ?
                    LIMIT 1
                ");
                $stmt->execute([$subject, $code, $grade]);
                if ($stmt->fetchColumn()) {
                    throw new RuntimeException(__t('admin.competency_analytics.code_used', 'Kode kompetensi sudah digunakan untuk mata pelajaran dan tingkat tersebut.'));
                }
                $stmt = $pdo->prepare("
                    INSERT INTO learning_competencies (subject_name, competency_code, title, grade_level, description, created_by)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$subject, $code, $title, $grade, $description !== '' ? $description : null, $userId]);
                $message = __t('admin.competency_analytics.created', 'Kompetensi berhasil ditambahkan.');
            } catch (Throwable $e) {
                error_log('Create learning competency failed: ' . $e->getMessage());
                $errors[] = __t('admin.competency_analytics.create_failed', 'Kompetensi gagal ditambahkan; pastikan kode belum digunakan untuk mata pelajaran/tingkat tersebut.');
            }
        }
    } elseif ($action === 'map_assessment') {
        $competencyId = filter_var($_POST['competency_id'] ?? null, FILTER_VALIDATE_INT);
        $assessmentType = $_POST['assessment_type'] ?? '';
        $assessmentId = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);
        $weight = filter_var($_POST['weight'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!$competencyId || !$assessmentId || !in_array($assessmentType, ['assignment', 'exam'], true)
            || $weight === false || $weight <= 0 || $weight > 100) {
            $errors[] = __t('admin.competency_analytics.mapping_invalid', 'Pemetaan asesmen tidak valid.');
        } else {
            try {
                $stmt = $pdo->prepare('SELECT subject_name FROM learning_competencies WHERE id = ? AND is_active = 1');
                $stmt->execute([$competencyId]);
                $competencySubject = $stmt->fetchColumn();
                $sourceTable = $assessmentType === 'assignment' ? 'assignments' : 'exams';
                $stmt = $pdo->prepare("SELECT subject, teacher_id FROM {$sourceTable} WHERE id = ?");
                $stmt->execute([$assessmentId]);
                $assessment = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$competencySubject || !$assessment || strcasecmp(trim((string)$competencySubject), trim((string)$assessment['subject'])) !== 0) {
                    throw new RuntimeException(__t('admin.competency_analytics.mapping_subject_mismatch', 'Kompetensi dan asesmen harus ada serta berasal dari mata pelajaran yang sama.'));
                }
                if ($role === 'guru' && (int)$assessment['teacher_id'] !== $userId) {
                    throw new RuntimeException(__t('admin.competency_analytics.mapping_teacher_only', 'Guru hanya dapat memetakan asesmen yang dibuat sendiri.'));
                }
                $stmt = $pdo->prepare("
                    INSERT INTO learning_competency_assessments (competency_id, assessment_type, assessment_id, weight, created_by)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([$competencyId, $assessmentType, $assessmentId, $weight, $userId]);
                $message = __t('admin.competency_analytics.mapping_saved', 'Pemetaan kompetensi ke asesmen berhasil disimpan.');
            } catch (Throwable $e) {
                error_log('Map competency assessment failed: ' . $e->getMessage());
                $errors[] = __t('admin.competency_analytics.mapping_failed', 'Pemetaan gagal. Pastikan asesmen tersedia, mata pelajaran cocok, dan pemetaan belum dibuat.');
            }
        }
    } elseif ($action === 'auto_map_assessments') {
        $competencyId = filter_var($_POST['competency_id'] ?? null, FILTER_VALIDATE_INT);
        $weight = filter_var($_POST['weight'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!$competencyId || $weight === false || $weight <= 0 || $weight > 100) {
            $errors[] = __t('admin.competency_analytics.auto_map_invalid', 'Pemetaan otomatis tidak valid: pilih kompetensi dan isi bobot antara 0,001 dan 100.');
        } else {
            try {
                $stmt = $pdo->prepare('SELECT subject_name FROM learning_competencies WHERE id = ? AND is_active = 1');
                $stmt->execute([$competencyId]);
                $competencySubject = $stmt->fetchColumn();
                if (!$competencySubject) {
                    throw new RuntimeException(__t('admin.competency_analytics.competency_not_found', 'Kompetensi tidak ditemukan atau sudah tidak aktif.'));
                }
                $insert = $pdo->prepare("
                    INSERT IGNORE INTO learning_competency_assessments (competency_id, assessment_type, assessment_id, weight, created_by)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $autoMapped = 0;
                $pdo->beginTransaction();
                foreach (['assignment' => 'assignments', 'exam' => 'exams'] as $assessmentType => $sourceTable) {
                    $sql = "SELECT id FROM {$sourceTable} WHERE LOWER(TRIM(subject)) = LOWER(TRIM(?))";
                    if ($assessmentType === 'exam') {
                        $sql .= ' AND is_ppdb = 0';
                    }
                    $params = [trim((string)$competencySubject)];
                    if ($role === 'guru') {
                        $sql .= ' AND teacher_id = ?';
                        $params[] = $userId;
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $assessmentId) {
                        $insert->execute([$competencyId, $assessmentType, (int)$assessmentId, $weight, $userId]);
                        $autoMapped += $insert->rowCount();
                    }
                }
                $pdo->commit();
                $message = $autoMapped > 0
                    ? __tf('admin.competency_analytics.auto_map_done', ['count' => $autoMapped], 'Pemetaan otomatis selesai: :count asesmen baru dihubungkan ke kompetensi.')
                    : __t('admin.competency_analytics.auto_map_none', 'Tidak ada asesmen baru; semua tugas/ujian dengan mata pelajaran yang sama sudah terhubung.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Auto map competency assessments failed: ' . $e->getMessage());
                $errors[] = __t('admin.competency_analytics.auto_map_failed', 'Pemetaan otomatis gagal. Pastikan kompetensi aktif lalu coba kembali.');
            }
        }
    } else {
        $errors[] = __t('admin.competency_analytics.unknown_action', 'Aksi tidak dikenal.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $message !== '' && !$errors) {
    $_SESSION['competency_analytics_flash'] = $message;
    header('Location: competency_analytics.php');
    exit;
}

$stmt = $pdo->query("
    SELECT lc.id, lc.subject_name, lc.competency_code, lc.title, lc.grade_level,
           COUNT(lca.id) AS mapped_assessments
    FROM learning_competencies lc
    LEFT JOIN learning_competency_assessments lca ON lca.competency_id = lc.id
    WHERE lc.is_active = 1
    GROUP BY lc.id, lc.subject_name, lc.competency_code, lc.title, lc.grade_level
    ORDER BY lc.subject_name, lc.competency_code
");
$competencies = $stmt->fetchAll(PDO::FETCH_ASSOC);

$assessmentOwnerFilter = $role === 'guru' ? ' AND teacher_id = ?' : '';
$stmt = $pdo->prepare("SELECT id, subject, title FROM assignments WHERE 1=1{$assessmentOwnerFilter} ORDER BY created_at DESC LIMIT 200");
$stmt->execute($role === 'guru' ? [$userId] : []);
$availableAssignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = $pdo->prepare("SELECT id, subject, title FROM exams WHERE is_ppdb = 0{$assessmentOwnerFilter} ORDER BY created_at DESC LIMIT 200");
$stmt->execute($role === 'guru' ? [$userId] : []);
$availableExams = $stmt->fetchAll(PDO::FETCH_ASSOC);

$mappingScope = $role === 'guru'
    ? "WHERE (lca.assessment_type = 'assignment' AND a.teacher_id = ?) OR (lca.assessment_type = 'exam' AND e.teacher_id = ?)"
    : '';
$mappingParams = $role === 'guru' ? [$userId, $userId] : [];
$stmt = $pdo->prepare("
    SELECT lc.id AS competency_id, lc.subject_name, lc.competency_code, lc.title, lc.grade_level,
           lca.assessment_type, lca.assessment_id, lca.weight,
           CASE WHEN lca.assessment_type = 'assignment' THEN a.title ELSE e.title END AS assessment_title,
           CASE WHEN lca.assessment_type = 'assignment' THEN
                (SELECT AVG(s.score) FROM assignment_submissions s WHERE s.assignment_id = lca.assessment_id AND s.score IS NOT NULL)
                ELSE (SELECT AVG(es.score) FROM exam_submissions es WHERE es.exam_id = lca.assessment_id)
           END AS average_score,
           CASE WHEN lca.assessment_type = 'assignment' THEN
                (SELECT COUNT(s.id) FROM assignment_submissions s WHERE s.assignment_id = lca.assessment_id AND s.score IS NOT NULL)
                ELSE (SELECT COUNT(es.id) FROM exam_submissions es WHERE es.exam_id = lca.assessment_id)
           END AS graded_count
    FROM learning_competency_assessments lca
    JOIN learning_competencies lc ON lc.id = lca.competency_id
    LEFT JOIN assignments a ON lca.assessment_type = 'assignment' AND a.id = lca.assessment_id
    LEFT JOIN exams e ON lca.assessment_type = 'exam' AND e.id = lca.assessment_id
    {$mappingScope}
    ORDER BY lc.subject_name, lc.competency_code, assessment_title
");
$stmt->execute($mappingParams);
$mappings = $stmt->fetchAll(PDO::FETCH_ASSOC);
$competencyScores = [];
foreach ($mappings as $mapping) {
    $competencyId = (int)$mapping['competency_id'];
    if (!isset($competencyScores[$competencyId])) {
        $competencyScores[$competencyId] = [
            'subject_name' => $mapping['subject_name'],
            'competency_code' => $mapping['competency_code'],
            'title' => $mapping['title'],
            'grade_level' => $mapping['grade_level'],
            'weighted_total' => 0.0,
            'included_weight' => 0.0,
            'assessments' => 0,
        ];
    }
    if ($mapping['average_score'] !== null) {
        $weight = (float)$mapping['weight'];
        $competencyScores[$competencyId]['weighted_total'] += (float)$mapping['average_score'] * $weight;
        $competencyScores[$competencyId]['included_weight'] += $weight;
        $competencyScores[$competencyId]['assessments']++;
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('admin.competency_analytics.title', 'Analitik Kompetensi')) ?></h1>
        <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.subtitle', 'Hubungkan kompetensi dengan tugas/ujian yang sudah ada, lalu tinjau hasil aktual asesmen.')) ?></p>
    </header>
    <?php foreach ($errors as $error): ?><div class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
    <?php if ($message !== ''): ?><div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-200"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <div class="grid gap-5 xl:grid-cols-2">
        <form method="post" class="space-y-3 rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <?= csrfField() ?><input type="hidden" name="action" value="create_competency">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('admin.competency_analytics.add_competency', 'Tambah kompetensi')) ?></h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.subject', 'Mata pelajaran')) ?><input name="subject_name" maxlength="120" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.code', 'Kode')) ?><input name="competency_code" maxlength="40" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400 sm:col-span-2"><?= htmlspecialchars(__t('admin.competency_analytics.competency_title', 'Judul')) ?><input name="title" maxlength="200" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.grade_level', 'Tingkat/kelas')) ?><input name="grade_level" maxlength="30" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.description', 'Deskripsi')) ?><input name="description" maxlength="1000" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('admin.competency_analytics.add_button', 'Tambah kompetensi')) ?></button>
        </form>

        <form method="post" class="space-y-3 rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <?= csrfField() ?>
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('admin.competency_analytics.map_assessment', 'Petakan asesmen')) ?></h2>
            <label class="block text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.competency', 'Kompetensi')) ?>
                <select name="competency_id" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                    <?php foreach ($competencies as $competency): ?>
                        <option value="<?= (int)$competency['id'] ?>"><?= htmlspecialchars($competency['subject_name'] . ' · ' . $competency['competency_code'] . ' — ' . $competency['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.type', 'Tipe')) ?>
                    <select name="assessment_type" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"><option value="assignment"><?= htmlspecialchars(__t('admin.competency_analytics.assignment', 'Tugas')) ?></option><option value="exam"><?= htmlspecialchars(__t('admin.competency_analytics.exam', 'Ujian')) ?></option></select>
                </label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.assessment_id', 'ID asesmen')) ?><input type="number" min="1" name="assessment_id" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.weight', 'Bobot')) ?><input type="number" min="0.001" max="100" step="0.001" name="weight" value="1" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <details class="rounded-lg border border-white/10 p-3 text-xs text-slate-300">
                <summary class="cursor-pointer font-semibold"><?= htmlspecialchars(__t('admin.competency_analytics.available_assessments', 'Daftar asesmen yang dapat dipetakan')) ?></summary>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div><p class="mb-1 font-semibold text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.assignments_list', 'Tugas (ID · mata pelajaran)')) ?></p>
                        <?php foreach ($availableAssignments as $item): ?><p><?= (int)$item['id'] ?> · <?= htmlspecialchars($item['subject'] . ' — ' . $item['title']) ?></p><?php endforeach; ?>
                    </div>
                    <div><p class="mb-1 font-semibold text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.exams_list', 'Ujian (ID · mata pelajaran)')) ?></p>
                        <?php foreach ($availableExams as $item): ?><p><?= (int)$item['id'] ?> · <?= htmlspecialchars($item['subject'] . ' — ' . $item['title']) ?></p><?php endforeach; ?>
                    </div>
                </div>
            </details>
            <div class="flex flex-wrap gap-2">
                <button name="action" value="map_assessment" <?= !$competencies ? 'disabled' : '' ?> class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40"><?= htmlspecialchars(__t('admin.competency_analytics.save_manual', 'Simpan pemetaan manual')) ?></button>
                <button name="action" value="auto_map_assessments" <?= !$competencies ? 'disabled' : '' ?> class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40"><?= htmlspecialchars(__t('admin.competency_analytics.auto_map', 'Petakan otomatis')) ?></button>
            </div>
            <p class="text-xs text-slate-500"><?= htmlspecialchars(__t('admin.competency_analytics.mapping_help', 'Pemetaan manual memakai tipe dan ID asesmen di atas. Pemetaan otomatis menghubungkan semua tugas/ujian dengan mata pelajaran yang sama ke kompetensi terpilih; asesmen yang sudah terhubung dilewati.')) ?></p>
        </form>
    </div>

    <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <h2 class="p-4 font-semibold text-white"><?= htmlspecialchars(__t('admin.competency_analytics.summary', 'Ringkasan capaian berbobot')) ?></h2>
        <table class="w-full min-w-[600px] text-left text-sm">
            <thead class="bg-white/5 text-xs uppercase text-slate-400"><tr><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.competency', 'Kompetensi')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.weighted_score', 'Nilai berbobot')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.graded_assessments', 'Asesmen bernilai')) ?></th></tr></thead>
            <tbody class="divide-y divide-white/5">
                <?php foreach ($competencyScores as $summary): ?>
                    <tr><td class="p-3 text-white"><?= htmlspecialchars($summary['subject_name'] . ' · ' . $summary['competency_code'] . ' — ' . $summary['title']) ?></td>
                        <td class="p-3 font-semibold text-white"><?= $summary['included_weight'] > 0 ? number_format($summary['weighted_total'] / $summary['included_weight'], 1) . '/100' : htmlspecialchars(__t('admin.competency_analytics.no_score', 'Belum ada nilai')) ?></td>
                        <td class="p-3 text-slate-400"><?= (int)$summary['assessments'] ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$competencyScores): ?><tr><td colspan="3" class="p-5 text-center text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.no_competencies', 'Belum ada kompetensi dengan pemetaan.')) ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>

    <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <table class="w-full min-w-[700px] text-left text-sm">
            <thead class="bg-white/5 text-xs uppercase text-slate-400"><tr><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.competency', 'Kompetensi')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.assessment', 'Asesmen')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.weight', 'Bobot')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.average', 'Rata-rata')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.competency_analytics.graded', 'Dinilai')) ?></th></tr></thead>
            <tbody class="divide-y divide-white/5">
                <?php foreach ($mappings as $mapping): ?>
                    <tr>
                        <td class="p-3"><span class="font-semibold text-white"><?= htmlspecialchars($mapping['competency_code']) ?></span><span class="block text-xs text-slate-400"><?= htmlspecialchars($mapping['subject_name'] . ' · ' . $mapping['title']) ?></span></td>
                        <td class="p-3 text-slate-300"><?= htmlspecialchars(($mapping['assessment_type'] === 'assignment' ? __t('admin.competency_analytics.assignment', 'Tugas') : __t('admin.competency_analytics.exam', 'Ujian')) . ' · ' . ($mapping['assessment_title'] ?? __t('admin.competency_analytics.assessment_unavailable', 'asesmen tidak tersedia'))) ?></td>
                        <td class="p-3 text-slate-300"><?= htmlspecialchars((string)$mapping['weight']) ?></td>
                        <td class="p-3 font-semibold text-white"><?= $mapping['average_score'] !== null ? number_format((float)$mapping['average_score'], 1) : htmlspecialchars(__t('admin.competency_analytics.not_graded', 'Belum dinilai')) ?></td>
                        <td class="p-3 text-slate-400"><?= (int)$mapping['graded_count'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$mappings): ?><tr><td colspan="5" class="p-6 text-center text-slate-400"><?= htmlspecialchars(__t('admin.competency_analytics.no_mappings', 'Belum ada pemetaan asesmen.')) ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
