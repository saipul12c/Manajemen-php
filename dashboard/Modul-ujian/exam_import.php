<?php
/**
 * Impor Bank Soal Massal (Format CSV & Aiken)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'guru']);

$page_title = __t('exam.import.impor_bank_soal_massal', 'Impor Bank Soal Massal');
$message = '';
$message_type = 'success';

if (!function_exists('parseAikenQuestions')) {
    function parseAikenQuestions(string $rawText): array {
        $lines = preg_split('/\r\n|\r|\n/', trim($rawText));
        $questions = [];
        $current = null;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                if ($current && !empty($current['question_text']) && !empty($current['correct_answer'])) {
                    $questions[] = $current;
                }
                $current = null;
                continue;
            }
            if (preg_match('/^([A-E])[\.\)]\s+(.+)$/', $line, $m)) {
                if ($current) {
                    $key = 'option_' . strtolower($m[1]);
                    $current[$key] = trim($m[2]);
                }
            } elseif (preg_match('/^ANSWER:\s*([A-E])/i', $line, $m)) {
                if ($current) {
                    $current['correct_answer'] = strtoupper($m[1]);
                }
            } else {
                if ($current === null) {
                    $current = [
                        'question_text' => $line,
                        'option_a' => '', 'option_b' => '', 'option_c' => '', 'option_d' => '', 'option_e' => '',
                        'correct_answer' => ''
                    ];
                } else {
                    $current['question_text'] .= "\n" . $line;
                }
            }
        }
        if ($current && !empty($current['question_text']) && !empty($current['correct_answer'])) {
            $questions[] = $current;
        }
        return $questions;
    }
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$user_role = $_SESSION['user_role'] ?? '';
if ($user_role === 'guru') {
    $stmtEx = $pdo->prepare("SELECT id, title, subject FROM exams WHERE teacher_id = ? ORDER BY id DESC");
    $stmtEx->execute([$user_id]);
    $exams = $stmtEx->fetchAll(PDO::FETCH_ASSOC);
} else {
    $exams = $pdo->query("SELECT id, title, subject FROM exams ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_questions'])) {
    if (!validateCsrfToken()) {
        $message = __t('exam.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
    $exam_id = (int)($_POST['exam_id'] ?? 0);
    $format = $_POST['format'] ?? 'aiken';

    $has_access = true;
    if ($exam_id > 0 && $user_role === 'guru') {
        $stmtOwn = $pdo->prepare("SELECT id FROM exams WHERE id = ? AND teacher_id = ?");
        $stmtOwn->execute([$exam_id, $user_id]);
        $has_access = (bool)$stmtOwn->fetchColumn();
    }

    if ($exam_id <= 0) {
        $message = __t('exam.import.silakan_pilih_ujian_tujuan', 'Silakan pilih ujian tujuan.');
        $message_type = 'error';
    } elseif (!$has_access) {
        $message = __t('exam.import.anda_tidak_memiliki_akses_ke_ujian', 'Anda tidak memiliki akses ke ujian tersebut.');
        $message_type = 'error';
    } else {
        $imported = 0;
        $stmt = $pdo->prepare("INSERT INTO exam_questions (exam_id, question_type, max_score, question_text, option_a, option_b, option_c, option_d, option_e, correct_answer) VALUES (?, 'multiple_choice', 10.00, ?, ?, ?, ?, ?, ?, ?)");

        if ($format === 'aiken' && !empty($_POST['aiken_text'])) {
            $parsed = parseAikenQuestions($_POST['aiken_text']);
            foreach ($parsed as $q) {
                $stmt->execute([$exam_id, $q['question_text'], $q['option_a'], $q['option_b'], $q['option_c'], $q['option_d'], $q['option_e'], $q['correct_answer']]);
                $imported++;
            }
        } elseif ($format === 'csv' && isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK && !empty($_FILES['csv_file']['tmp_name'])) {
            $h = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if ($h !== false) {
                fgetcsv($h); // skip header
                while (($row = fgetcsv($h)) !== false) {
                    $qText = trim($row[0] ?? '');
                    $ans = strtoupper(trim($row[6] ?? ''));
                    if ($qText !== '' && in_array($ans, ['A', 'B', 'C', 'D', 'E'], true)) {
                        $stmt->execute([$exam_id, $qText, $row[1] ?? '', $row[2] ?? '', $row[3] ?? '', $row[4] ?? '', $row[5] ?? '', $ans]);
                        $imported++;
                    }
                }
                fclose($h);
            }
        }

        if ($imported > 0) {
            logActivity($pdo, 'EXAM_IMPORT', "Impor $imported soal ($format) ke exam_id=$exam_id.");
            $message = __tf('exam.import.soal_diimpor', ['count' => $imported], ':count soal pilihan ganda berhasil diimpor ke bank soal ujian.');
        } else {
            $message = __t('exam.import.tidak_ada_soal_valid_yang_ditemukan', 'Tidak ada soal valid yang ditemukan. Periksa format input Anda.');
            $message_type = 'error';
        }
    }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 flex items-center justify-between">
        <div>
            <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-file-import text-rose-400"></i>
                <?= htmlspecialchars(__t('exam.import.impor_bank_soal_massal_aiken_csv', 'Impor Bank Soal Massal (Aiken & CSV)')) ?>
            </h1>
            <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('exam.import.masukkan_puluhan_soal_pilihan_ganda', 'Masukkan puluhan soal pilihan ganda sekaligus menggunakan format teks Aiken atau unggahan CSV.')) ?></p>
        </div>
        <a href="exams.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-200"><?= htmlspecialchars(__t('exam.import.kembali_ke_ujian', 'Kembali ke Ujian')) ?></a>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('exam.import.pilih_ujian_tujuan', 'Pilih Ujian Tujuan')) ?></label>
                    <select name="exam_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                        <option value=""><?= htmlspecialchars(__t('exam.import.pilih_ujian', '-- Pilih Ujian --')) ?></option>
                        <?php foreach ($exams as $ex): ?>
                            <option value="<?= (int)$ex['id'] ?>"><?= htmlspecialchars($ex['title'] . ' (' . $ex['subject'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('exam.import.format_impor', 'Format Impor')) ?></label>
                    <select name="format" id="importFormat" onchange="toggleImportFormat()" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                        <option value="aiken"><?= htmlspecialchars(__t('exam.import.format_teks_aiken_copy_paste', 'Format Teks Aiken (Copy-Paste)')) ?></option>
                        <option value="csv"><?= htmlspecialchars(__t('exam.import.file_csv_soal_a_b_c_d_e_kunci', 'File CSV (Soal, A, B, C, D, E, Kunci)')) ?></option>
                    </select>
                </div>
            </div>

            <div id="aikenBox">
                <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('exam.import.teks_soal_format_aiken', 'Teks Soal Format Aiken')) ?></label>
                <textarea name="aiken_text" rows="10" placeholder="<?= htmlspecialchars(__t('exam.import.ibu_kota_negara_indonesia_adalah_a', 'Ibu kota negara Indonesia adalah?
A. Bandung
B. Jakarta
C. Surabaya
D. Medan
ANSWER: B'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 p-3.5 text-xs font-mono text-white"></textarea>
            </div>

            <div id="csvBox" class="hidden">
                <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('exam.import.unggah_berkas_csv', 'Unggah Berkas CSV')) ?></label>
                <input type="file" name="csv_file" accept=".csv" class="text-xs text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:bg-slate-800 file:text-white">
            </div>

            <button type="submit" name="import_questions" value="1" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-upload mr-1.5"></i> <?= htmlspecialchars(__t('exam.import.impor_soal_sekarang', 'Impor Soal Sekarang')) ?>
            </button>
        </form>
    </div>
</div>
<script>
function toggleImportFormat() {
    const f = document.getElementById('importFormat').value;
    document.getElementById('aikenBox').classList.toggle('hidden', f !== 'aiken');
    document.getElementById('csvBox').classList.toggle('hidden', f !== 'csv');
}
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
