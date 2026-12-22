<?php
/**
 * Analisis Butir Soal CBT (Tingkat Kesukaran P & Daya Beda D)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/local_ai_helper.php';
requireLogin();
requireRole(['administrator', 'guru']);

$page_title = __t('exam.item_analysis.analisis_butir_soal_cbt', 'Analisis Butir Soal CBT');
$user_id = (int)($_SESSION['user_id'] ?? 0);
$user_role = $_SESSION['user_role'] ?? '';
if ($user_role === 'guru') {
    $stmtEx = $pdo->prepare("SELECT id, title, subject FROM exams WHERE teacher_id = ? ORDER BY id DESC");
    $stmtEx->execute([$user_id]);
    $exams = $stmtEx->fetchAll(PDO::FETCH_ASSOC);
} else {
    $exams = $pdo->query("SELECT id, title, subject FROM exams ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
$selected_exam_id = (int)($_GET['exam_id'] ?? ($exams[0]['id'] ?? 0));
$allowed_exam_ids = array_map('intval', array_column($exams, 'id'));
if ($selected_exam_id > 0 && !in_array($selected_exam_id, $allowed_exam_ids, true)) {
    $selected_exam_id = 0;
}

$analysis_rows = [];
if ($selected_exam_id > 0) {
    $questions = $pdo->prepare("SELECT id, question_text, correct_answer FROM exam_questions WHERE exam_id = ? AND question_type = 'multiple_choice' ORDER BY id ASC");
    $questions->execute([$selected_exam_id]);
    $qList = $questions->fetchAll(PDO::FETCH_ASSOC);

    $subs = $pdo->prepare("SELECT student_id, score, answers FROM exam_submissions WHERE exam_id = ? ORDER BY score DESC");
    $subs->execute([$selected_exam_id]);
    $subList = $subs->fetchAll(PDO::FETCH_ASSOC);

    $totalN = count($subList);
    $groupSize = max(1, (int)round($totalN * 0.27));
    $upperGroup = array_slice($subList, 0, $groupSize);
    $lowerGroup = $totalN > 1 ? array_slice($subList, -$groupSize) : [];

    foreach ($qList as $idx => $q) {
        $qid = (string)$q['id'];
        $correct = strtoupper(trim((string)$q['correct_answer']));
        $correctTotal = 0;
        $upperCorrect = 0;
        $lowerCorrect = 0;
        $dist = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'E' => 0];

        foreach ($subList as $s) {
            $ansMap = json_decode($s['answers'] ?? '{}', true) ?: [];
            $ans = strtoupper(trim((string)($ansMap[$qid] ?? '')));
            if (isset($dist[$ans])) $dist[$ans]++;
            if ($ans === $correct && $correct !== '') $correctTotal++;
        }
        foreach ($upperGroup as $s) {
            $ansMap = json_decode($s['answers'] ?? '{}', true) ?: [];
            if (strtoupper(trim((string)($ansMap[$qid] ?? ''))) === $correct) $upperCorrect++;
        }
        foreach ($lowerGroup as $s) {
            $ansMap = json_decode($s['answers'] ?? '{}', true) ?: [];
            if (strtoupper(trim((string)($ansMap[$qid] ?? ''))) === $correct) $lowerCorrect++;
        }

        $p = $totalN > 0 ? round($correctTotal / $totalN, 2) : 0;
        $d = ($totalN > 1 && $groupSize > 0) ? round(($upperCorrect - $lowerCorrect) / $groupSize, 2) : 0;
        $pLabel = $p > 0.70 ? __t('exam.item_analysis.mudah', 'Mudah') : ($p >= 0.30 ? __t('exam.item_analysis.sedang', 'Sedang') : __t('exam.item_analysis.sukar', 'Sukar'));
        $dLabel = $d >= 0.40 ? __t('exam.item_analysis.sangat_baik', 'Sangat Baik') : ($d >= 0.20 ? __t('exam.item_analysis.cukup_revisi', 'Cukup (Revisi Ringan)') : __t('exam.item_analysis.jelek', 'Jelek (Ganti/Buang)'));

        $analysis_rows[] = [
            'no' => $idx + 1,
            'text' => mb_strimwidth(strip_tags($q['question_text']), 0, 90, '...'),
            'correct' => $correct,
            'p' => $p,
            'p_label' => $pLabel,
            'd' => $d,
            'd_label' => $dLabel,
            'dist' => $dist,
            'advice' => localAiItemAdvice($p, $d, $dist, $correct, $totalN),
        ];
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-magnifying-glass-chart text-cyan-400"></i>
                <?= htmlspecialchars(__t('exam.item_analysis.analisis_butir_soal_cbt_indeks_p_daya', 'Analisis Butir Soal CBT (Indeks P & Daya Beda D)')) ?>
            </h1>
            <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('exam.item_analysis.evaluasi_kualitas_soal_pilihan_ganda', 'Evaluasi kualitas soal pilihan ganda berdasarkan Tingkat Kesukaran (P), Daya Pembeda (D), dan sebaran pengecoh (distractor).')) ?></p>
        </div>
        <form method="GET" class="flex items-center gap-2">
            <select name="exam_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <?php foreach ($exams as $ex): ?>
                    <option value="<?= (int)$ex['id'] ?>" <?= $selected_exam_id === (int)$ex['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($ex['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.common.no', 'No')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.item_analysis.cuplikan_soal', 'Cuplikan Soal')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.common.kunci', 'Kunci')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.item_analysis.kesukaran_p', 'Kesukaran (P)')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.item_analysis.daya_beda_d', 'Daya Beda (D)')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.item_analysis.sebaran_jawaban_a_b_c_d_e', 'Sebaran Jawaban (A/B/C/D/E)')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('exam.common.saran_lokal', 'Saran Lokal')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php foreach ($analysis_rows as $r): ?>
                    <tr>
                        <td class="px-4 py-3 font-mono"><?= $r['no'] ?></td>
                        <td class="px-4 py-3"><?= htmlspecialchars($r['text']) ?></td>
                        <td class="px-4 py-3 font-bold text-emerald-400"><?= htmlspecialchars($r['correct']) ?></td>
                        <td class="px-4 py-3"><span class="font-mono font-bold"><?= $r['p'] ?></span> <span class="text-[10px] text-slate-400">(<?= $r['p_label'] ?>)</span></td>
                        <td class="px-4 py-3"><span class="font-mono font-bold"><?= $r['d'] ?></span> <span class="text-[10px] text-amber-300">(<?= $r['d_label'] ?>)</span></td>
                        <td class="px-4 py-3 font-mono text-[11px] text-slate-400"><?= implode(' / ', $r['dist']) ?></td>
                        <?php
                            $adviceLevel = $r['advice']['level'] ?? 'info';
                            $adviceBadge = match ($adviceLevel) {
                                'ok'       => 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300',
                                'warning'  => 'border-amber-500/30 bg-amber-500/10 text-amber-300',
                                'critical' => 'border-rose-500/30 bg-rose-500/10 text-rose-300',
                                default    => 'border-slate-500/30 bg-slate-500/10 text-slate-300',
                            };
                        ?>
                        <td class="px-4 py-3 max-w-xs">
                            <span class="inline-block rounded-md border px-1.5 py-0.5 text-[9px] font-bold <?= $adviceBadge ?>"><?= htmlspecialchars($r['advice']['label'] ?? '-') ?></span>
                            <p class="mt-1 text-[10px] leading-relaxed text-slate-400"><?= htmlspecialchars($r['advice']['advice'] ?? '') ?></p>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($analysis_rows)): ?>
                    <tr><td colspan="7" class="px-4 py-8 text-center text-slate-400"><?= htmlspecialchars(__t('exam.item_analysis.belum_ada_soal_pilihan_ganda_atau_peserta', 'Belum ada soal pilihan ganda atau peserta ujian untuk dianalisis.')) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
