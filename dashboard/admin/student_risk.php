<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/local_ai_helper.php';
requireRole(['administrator', 'staf', 'guru']);

$userId = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$errors = [];
$message = $_SESSION['student_risk_flash'] ?? '';
unset($_SESSION['student_risk_flash']);
$defaultSettings = ['unexcused_absences' => 3, 'minimum_assessments' => 3, 'low_score_threshold' => 60];
$settings = getSchoolFeatureSetting($pdo, 'student_risk_thresholds', $defaultSettings) + $defaultSettings;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $errors[] = __t('admin.student_risk.csrf_invalid', 'Token keamanan tidak valid. Muat ulang halaman lalu coba kembali.');
    } elseif (($_POST['action'] ?? '') === 'save_settings') {
        if ($role !== 'administrator') {
            http_response_code(403);
            $errors[] = __t('admin.student_risk.only_admin', 'Hanya administrator yang dapat mengubah ambang indikator.');
        } else {
            $settings = [
                'unexcused_absences' => filter_var($_POST['unexcused_absences'] ?? null, FILTER_VALIDATE_INT),
                'minimum_assessments' => filter_var($_POST['minimum_assessments'] ?? null, FILTER_VALIDATE_INT),
                'low_score_threshold' => filter_var($_POST['low_score_threshold'] ?? null, FILTER_VALIDATE_INT),
            ];
            if ($settings['unexcused_absences'] === false || $settings['unexcused_absences'] < 1 || $settings['unexcused_absences'] > 30
                || $settings['minimum_assessments'] === false || $settings['minimum_assessments'] < 1 || $settings['minimum_assessments'] > 50
                || $settings['low_score_threshold'] === false || $settings['low_score_threshold'] < 0 || $settings['low_score_threshold'] > 100) {
                $errors[] = __t('admin.student_risk.invalid_thresholds', 'Ambang harus berupa angka dalam rentang yang diizinkan.');
            } else {
                saveSchoolFeatureSetting($pdo, 'student_risk_thresholds', $settings, $userId);
                $message = __t('admin.student_risk.settings_saved', 'Ambang indikator risiko tersimpan.');
            }
        }
    } elseif (($_POST['action'] ?? '') === 'review') {
        $reviewId = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT);
        $nextStatus = $_POST['status'] ?? '';
        $notes = trim((string)($_POST['review_notes'] ?? ''));
        if (!$reviewId || !in_array($nextStatus, ['in_review', 'resolved', 'dismissed'], true) || mb_strlen($notes) > 4000) {
            $errors[] = __t('admin.student_risk.invalid_review', 'Data tinjauan tidak valid.');
        } else {
            try {
                $pdo->beginTransaction();
                $scopeSql = $role === 'guru'
                    ? " AND EXISTS (SELECT 1 FROM users su JOIN classes c ON c.id = su.class_id WHERE su.id = rr.student_id AND c.homeroom_teacher_id = ?)"
                    : '';
                $scopeParams = [$reviewId];
                if ($role === 'guru') {
                    $scopeParams[] = $userId;
                }
                $stmt = $pdo->prepare("SELECT rr.id, rr.status FROM student_risk_reviews rr WHERE rr.id = ?{$scopeSql} FOR UPDATE");
                $stmt->execute($scopeParams);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$existing || !in_array($existing['status'], ['open', 'in_review'], true)) {
                    throw new RuntimeException(__t('admin.student_risk.review_not_found', 'Tinjauan tidak ditemukan atau sudah ditutup.'));
                }
                $stmt = $pdo->prepare("
                    UPDATE student_risk_reviews
                    SET status = ?, review_notes = ?, reviewed_by = ?, reviewed_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$nextStatus, $notes !== '' ? $notes : null, $userId, $reviewId]);
                $pdo->commit();
                logActivity($pdo, 'student_risk_review', "review_id={$reviewId}; status={$nextStatus}");
                $message = __t('admin.student_risk.review_saved', 'Hasil tinjauan manusia tersimpan.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Student risk review update failed: ' . $e->getMessage());
                $errors[] = __t('admin.student_risk.review_save_failed', 'Tinjauan tidak dapat disimpan. Periksa kembali status atau coba lagi.');
            }
        }
    } else {
        $errors[] = __t('admin.student_risk.unknown_action', 'Aksi tidak dikenal.');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $message !== '' && !$errors) {
    $_SESSION['student_risk_flash'] = $message;
    header('Location: student_risk.php');
    exit;
}

$studentSql = "
    SELECT u.id, u.name, u.class_id, c.name AS class_name
    FROM users u
    LEFT JOIN classes c ON c.id = u.class_id
    WHERE u.role = 'siswa'
";
$studentParams = [];
if ($role === 'guru') {
    $studentSql .= ' AND c.homeroom_teacher_id = ?';
    $studentParams[] = $userId;
}
$studentSql .= ' ORDER BY u.name';
$stmt = $pdo->prepare($studentSql);
$stmt->execute($studentParams);
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);
$period = date('Y-m');

$attendanceByStudent = [];
$stmt = $pdo->query("
    SELECT student_id, COUNT(*) AS records,
           SUM(CASE WHEN status = 'alpa' THEN 1 ELSE 0 END) AS absences
    FROM student_attendance
    WHERE `date` >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    GROUP BY student_id
");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $attendanceByStudent[(int)$row['student_id']] = $row;
}

$academicsByStudent = [];
$stmt = $pdo->query("
    SELECT student_id, AVG(score) AS average_score, COUNT(score) AS assessment_count
    FROM (
        SELECT s.student_id, s.score
        FROM assignment_submissions s
        WHERE s.score IS NOT NULL AND s.updated_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
        UNION ALL
        SELECT es.student_id, es.score
        FROM exam_submissions es
        WHERE es.submitted_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
    ) score_rows
    GROUP BY student_id
");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $academicsByStudent[(int)$row['student_id']] = $row;
}

$counselingByStudent = [];
$stmt = $pdo->query("
    SELECT student_id, COALESCE(SUM(points), 0) AS points, COUNT(*) AS incidents
    FROM counseling_records
    WHERE type = 'pelanggaran'
    GROUP BY student_id
");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $counselingByStudent[(int)$row['student_id']] = $row;
}

$financeByStudent = [];
$stmt = $pdo->query("
    SELECT student_id, COUNT(*) AS unpaid_count, COALESCE(SUM(amount), 0) AS unpaid_amount
    FROM student_bills
    WHERE status != 'lunas'
    GROUP BY student_id
");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $financeByStudent[(int)$row['student_id']] = $row;
}

foreach ($students as $student) {
    $studentId = (int)$student['id'];
    $attendance = $attendanceByStudent[$studentId] ?? ['records' => 0, 'absences' => 0];
    if ((int)$attendance['absences'] >= (int)$settings['unexcused_absences']) {
        $evidence = [
            'indicator_label' => 'Alpa berulang',
            'window_days' => 30,
            'unexcused_absences' => (int)$attendance['absences'],
            'attendance_records' => (int)$attendance['records'],
            'threshold' => (int)$settings['unexcused_absences'],
        ];
        $stmt = $pdo->prepare("
            INSERT INTO student_risk_reviews (student_id, indicator, period_key, severity, evidence_json)
            VALUES (?, 'attendance', ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                severity = IF(status IN ('open', 'in_review'), VALUES(severity), severity),
                evidence_json = IF(status IN ('open', 'in_review'), VALUES(evidence_json), evidence_json)
        ");
        $stmt->execute([$studentId, $period, (int)$attendance['absences'] >= (int)$settings['unexcused_absences'] * 2 ? 'high' : 'medium', json_encode($evidence, JSON_UNESCAPED_UNICODE)]);
    }

    $academic = $academicsByStudent[$studentId] ?? ['average_score' => null, 'assessment_count' => 0];
    if ((int)$academic['assessment_count'] >= (int)$settings['minimum_assessments']
        && (float)$academic['average_score'] < (int)$settings['low_score_threshold']) {
        $evidence = [
            'indicator_label' => 'Rata-rata asesmen rendah',
            'window_days' => 90,
            'average_score' => round((float)$academic['average_score'], 2),
            'assessment_count' => (int)$academic['assessment_count'],
            'threshold' => (int)$settings['low_score_threshold'],
        ];
        $stmt = $pdo->prepare("
            INSERT INTO student_risk_reviews (student_id, indicator, period_key, severity, evidence_json)
            VALUES (?, 'academic', ?, 'medium', ?)
            ON DUPLICATE KEY UPDATE
                severity = IF(status IN ('open', 'in_review'), VALUES(severity), severity),
                evidence_json = IF(status IN ('open', 'in_review'), VALUES(evidence_json), evidence_json)
        ");
        $stmt->execute([$studentId, $period, json_encode($evidence, JSON_UNESCAPED_UNICODE)]);
    }

    // Skor risiko gabungan multi-sinyal (explainable; tetap ditinjau manusia).
    $counseling = $counselingByStudent[$studentId] ?? ['points' => 0, 'incidents' => 0];
    $finance = $financeByStudent[$studentId] ?? ['unpaid_count' => 0, 'unpaid_amount' => 0];
    $riskSignals = [];
    if ((int)$attendance['records'] > 0) {
        $riskSignals['attendance'] = [
            'label' => 'Alpa berulang',
            'value' => (int)$attendance['absences'],
            'threshold' => (int)$settings['unexcused_absences'],
            'weight' => 1.5,
            'unit' => ' hari',
        ];
    }
    if ((int)$academic['assessment_count'] >= (int)$settings['minimum_assessments'] && $academic['average_score'] !== null) {
        $riskSignals['academic'] = [
            'label' => 'Rata-rata asesmen rendah',
            'value' => round((float)$academic['average_score'], 1),
            'threshold' => (int)$settings['low_score_threshold'],
            'direction' => 'below',
            'weight' => 2.0,
            'unit' => ' poin',
        ];
    }
    if ((int)$counseling['points'] > 0) {
        $riskSignals['counseling'] = [
            'label' => 'Poin pelanggaran BK',
            'value' => (int)$counseling['points'],
            'threshold' => 50,
            'weight' => 1.5,
            'unit' => ' poin',
        ];
    }
    if ((int)$finance['unpaid_count'] > 0) {
        $riskSignals['finance'] = [
            'label' => 'Tagihan belum lunas (koordinasi wali)',
            'value' => (int)$finance['unpaid_count'],
            'threshold' => 1,
            'weight' => 0.6,
            'unit' => ' tagihan',
        ];
    }
    $risk = localAiRiskScore($riskSignals);
    if ($risk['score'] >= 35) {
        $evidence = [
            'indicator_label' => 'Skor risiko gabungan (' . $risk['score'] . '/100)',
            'score' => $risk['score'],
            'summary' => $risk['summary'],
            'factors' => $risk['factors'],
            'period' => $period,
        ];
        $stmt = $pdo->prepare("
            INSERT INTO student_risk_reviews (student_id, indicator, period_key, severity, evidence_json)
            VALUES (?, 'composite', ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                severity = IF(status IN ('open', 'in_review'), VALUES(severity), severity),
                evidence_json = IF(status IN ('open', 'in_review'), VALUES(evidence_json), evidence_json)
        ");
        $stmt->execute([$studentId, $period, $risk['severity'], json_encode($evidence, JSON_UNESCAPED_UNICODE)]);
    }
}

$reviewSql = "
    SELECT rr.*, u.name AS student_name, c.name AS class_name
    FROM student_risk_reviews rr
    JOIN users u ON u.id = rr.student_id
    LEFT JOIN classes c ON c.id = u.class_id
    WHERE rr.status IN ('open', 'in_review')
";
$reviewParams = [];
if ($role === 'guru') {
    $reviewSql .= ' AND c.homeroom_teacher_id = ?';
    $reviewParams[] = $userId;
}
$reviewSql .= " ORDER BY FIELD(rr.severity, 'high', 'medium', 'low'), rr.updated_at DESC LIMIT 200";
$stmt = $pdo->prepare($reviewSql);
$stmt->execute($reviewParams);
$reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($reviews as $review) {
    recordSensitiveDataAccess($pdo, (int)$review['student_id'], 'student_risk_signal', 'view', 'Human review queue');
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('admin.student_risk.title', 'Tinjauan Sinyal Risiko Siswa')) ?></h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-400"><?= htmlspecialchars(__t('admin.student_risk.subtitle', 'Sinyal berbasis data untuk membantu percakapan pendampingan. Sistem tidak memberi label permanen dan tidak mengambil tindakan otomatis; setiap sinyal memerlukan peninjauan manusia.')) ?></p>
    </header>
    <?php foreach ($errors as $error): ?><div class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
    <?php if ($message !== ''): ?><div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-200"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <?php if ($role === 'administrator'): ?>
        <form method="post" class="grid gap-3 rounded-2xl border border-white/10 bg-slate-900/60 p-4 sm:grid-cols-4 sm:items-end">
            <?= csrfField() ?><input type="hidden" name="action" value="save_settings">
            <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.student_risk.absences_30d', 'Alpa dalam 30 hari')) ?> <input type="number" min="1" max="30" name="unexcused_absences" value="<?= (int)$settings['unexcused_absences'] ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-white"></label>
            <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.student_risk.min_assessments', 'Minimal asesmen')) ?> <input type="number" min="1" max="50" name="minimum_assessments" value="<?= (int)$settings['minimum_assessments'] ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-white"></label>
            <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.student_risk.low_score_threshold', 'Ambang nilai rendah')) ?> <input type="number" min="0" max="100" name="low_score_threshold" value="<?= (int)$settings['low_score_threshold'] ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-white"></label>
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('admin.student_risk.save_thresholds', 'Simpan ambang')) ?></button>
        </form>
    <?php endif; ?>

    <section class="overflow-hidden rounded-2xl border border-white/10 bg-slate-900/60">
        <?php if (!$reviews): ?>
            <p class="p-6 text-sm text-slate-400"><?= htmlspecialchars(__t('admin.student_risk.no_signals', 'Tidak ada sinyal terbuka berdasarkan ambang saat ini.')) ?></p>
        <?php else: ?>
            <div class="divide-y divide-white/5">
                <?php foreach ($reviews as $review): $evidence = json_decode($review['evidence_json'], true) ?: []; ?>
                    <article class="p-5">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="font-semibold text-white"><?= htmlspecialchars($review['student_name']) ?></h2>
                                    <span class="text-xs text-slate-500"><?= htmlspecialchars($review['class_name'] ?? __t('admin.student_risk.class_unset', 'Kelas belum ditentukan')) ?></span>
                                    <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold <?= $review['severity'] === 'high' ? 'bg-rose-500/15 text-rose-300' : 'bg-amber-500/15 text-amber-300' ?>"><?= htmlspecialchars(strtoupper($review['severity'])) ?></span>
                                </div>
                                <p class="mt-1 text-sm text-slate-300"><?= htmlspecialchars($evidence['indicator_label'] ?? $review['indicator']) ?></p>
                                <?php if (!empty($evidence['factors']) && is_array($evidence['factors'])): ?>
                                    <ul class="mt-1 space-y-0.5 text-xs text-slate-400">
                                        <?php foreach ($evidence['factors'] as $factor): ?>
                                            <li>
                                                <i class="fa-solid fa-circle-dot text-[6px] text-cyan-400 mr-1"></i>
                                                <?= htmlspecialchars((string)($factor['explanation'] ?? '')) ?>
                                                <span class="text-slate-500">(<?= htmlspecialchars(__t('admin.student_risk.contribution', 'kontribusi')) ?> <?= htmlspecialchars((string)($factor['contribution'] ?? '')) ?>)</span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <p class="mt-1 text-[11px] text-slate-500"><?= htmlspecialchars(__t('admin.student_risk.period', 'Periode')) ?> <?= htmlspecialchars($review['period_key']) ?> · <?= htmlspecialchars(__t('admin.student_risk.score_note', 'Skor dapat berubah setelah data baru masuk')) ?></p>
                                <?php else: ?>
                                    <p class="mt-1 text-xs text-slate-500"><?= htmlspecialchars(json_encode($evidence, JSON_UNESCAPED_UNICODE)) ?> · <?= htmlspecialchars(__t('admin.student_risk.period', 'Periode')) ?> <?= htmlspecialchars($review['period_key']) ?></p>
                                <?php endif; ?>
                            </div>
                            <form method="post" class="flex flex-wrap items-center gap-2">
                                <?= csrfField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="review_id" value="<?= (int)$review['id'] ?>">
                                <input name="review_notes" maxlength="4000" placeholder="<?= htmlspecialchars(__t('admin.student_risk.review_notes_placeholder', 'Catatan tindak lanjut manusia'), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($review['review_notes'] ?? '') ?>" class="min-w-48 rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                                <button name="status" value="in_review" class="rounded-lg border border-blue-400/20 px-3 py-2 text-xs text-blue-200"><?= htmlspecialchars(__t('admin.student_risk.review', 'Tinjau')) ?></button>
                                <button name="status" value="resolved" class="rounded-lg border border-emerald-400/20 px-3 py-2 text-xs text-emerald-200"><?= htmlspecialchars(__t('admin.student_risk.resolved', 'Selesai')) ?></button>
                                <button name="status" value="dismissed" class="rounded-lg border border-slate-400/20 px-3 py-2 text-xs text-slate-300"><?= htmlspecialchars(__t('admin.student_risk.dismiss', 'Abaikan')) ?></button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
