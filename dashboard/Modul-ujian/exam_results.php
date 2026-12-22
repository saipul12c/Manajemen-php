<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

$exam_id = (int) ($_GET['id'] ?? 0);
if ($exam_id <= 0) {
    header("Location: exams.php");
    exit;
}

// Ambil data ujian
$stmt_e = $pdo->prepare("
    SELECT e.*, u.name as teacher_name 
    FROM exams e 
    JOIN users u ON e.teacher_id = u.id 
    WHERE e.id = ?
");
$stmt_e->execute([$exam_id]);
$exam = $stmt_e->fetch();

if (!$exam) {
    header("Location: exams.php?error=notfound");
    exit;
}

$is_ppdb_exam = !empty($exam['is_ppdb']);

$cat_info = EXAM_CATEGORIES[$exam['category']] ?? ['label' => $exam['category'], 'badge' => 'border-slate-500 bg-slate-500/10 text-slate-300', 'icon' => '<i class="fa-solid fa-pen-to-square"></i>'];

// Tentukan apakah user melihat sebagai pengajar/admin atau sebagai siswa/orang tua
$can_view_all = in_array($user_role, ['guru', 'administrator', 'staf'], true);

// Ambil butir soal untuk review pembahasan & perhitungan
$stmt_q = $pdo->prepare("SELECT * FROM exam_questions WHERE exam_id = ? ORDER BY id ASC");
$stmt_q->execute([$exam_id]);
$questions = $stmt_q->fetchAll();

$essay_questions_list = array_values(array_filter($questions, fn($q) => ($q['question_type'] ?? 'multiple_choice') === 'essay'));
$has_essay_questions = count($essay_questions_list) > 0;

// Flag apakah kunci jawaban harus dirahasiakan dari siswa
$hide_answers = !empty($exam['hide_answers_until_due']) && !empty($exam['due_date']) && (time() < strtotime($exam['due_date'])) && !$can_view_all;

// -------------------------------------------------------------
// AKSI GURU / ADMIN: SIMPAN NILAI KOREKSI ESAI
// -------------------------------------------------------------
if ($can_view_all && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_essay_grades') {
    // -04 fix: Validasi CSRF Token untuk penilaian esai
    if (!validateCsrfToken()) {
        header("Location: exam_results.php?id=$exam_id&error=invalid_csrf");
        exit;
    }
    $target_sub_id = (int) ($_POST['submission_id'] ?? 0);
    $submitted_essay_scores = $_POST['essay_scores'] ?? []; // [qid => score]

    $stmt_tgt = $pdo->prepare("SELECT * FROM exam_submissions WHERE id = ? AND exam_id = ?");
    $stmt_tgt->execute([$target_sub_id, $exam_id]);
    $sub_to_grade = $stmt_tgt->fetch();

    if ($sub_to_grade) {
        $sub_answers = json_decode($sub_to_grade['answers'] ?? '{}', true);

        $total_possible = 0;
        $earned_pg = 0;
        $earned_essay = 0;
        $clean_essay_scores = [];

        foreach ($questions as $q) {
            $qid = (int) $q['id'];
            $q_type = $q['question_type'] ?? 'multiple_choice';
            $max_pts = !empty($q['max_score']) ? (float)$q['max_score'] : 10;
            $total_possible += $max_pts;

            if ($q_type === 'essay') {
                $awarded = isset($submitted_essay_scores[$qid]) ? max(0, min($max_pts, (float)$submitted_essay_scores[$qid])) : 0;
                $clean_essay_scores[$qid] = $awarded;
                $earned_essay += $awarded;
            } elseif ($q_type === 'multiple_choice_complex') {
                $raw_user = $sub_answers[$qid] ?? '';
                if (is_array($raw_user)) {
                    $user_parts = array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), $raw_user));
                } else {
                    $user_parts = array_filter(array_map('trim', explode(',', strtoupper((string)$raw_user))));
                }
                sort($user_parts);
                $user_ans = implode(',', $user_parts);

                $correct_parts = array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), explode(',', (string)$q['correct_answer'])));
                sort($correct_parts);
                $correct_ans = implode(',', $correct_parts);

                $scoring_type = $exam['scoring_type'] ?? 'partial_credit';
                if ($scoring_type === 'partial_credit') {
                    $total_correct_keys = count($correct_parts);
                    if ($total_correct_keys > 0) {
                        $matched = count(array_intersect($user_parts, $correct_parts));
                        $wrong = count(array_diff($user_parts, $correct_parts));
                        $fraction = max(0, ($matched - $wrong) / $total_correct_keys);
                        $earned_pg += round($fraction * $max_pts, 2);
                    }
                } else {
                    if ($user_ans !== '' && $user_ans === $correct_ans) {
                        $earned_pg += $max_pts;
                    }
                }
            } elseif ($q_type === 'matching') {
                $raw_user = $sub_answers[$qid] ?? [];
                if (is_array($raw_user)) {
                    $user_pairs = [];
                    foreach ($raw_user as $pk => $pv) {
                        if ($pv !== '') $user_pairs[] = strtoupper(trim($pk)) . ':' . trim($pv);
                    }
                    sort($user_pairs);
                    $user_ans = implode(',', $user_pairs);
                } else {
                    $user_ans = trim((string)$raw_user);
                }
                $correct_pairs = array_filter(array_map('trim', explode(',', (string)$q['correct_answer'])));
                $total_pairs = count($correct_pairs);
                if ($total_pairs > 0) {
                    $user_pair_arr = array_filter(array_map('trim', explode(',', $user_ans)));
                    $matches = count(array_intersect($user_pair_arr, $correct_pairs));
                    $fraction = $matches / $total_pairs;
                    $earned_pg += round($fraction * $max_pts, 2);
                }
            } elseif ($q_type === 'true_false') {
                $user_ans = strtoupper(trim((string)($sub_answers[$qid] ?? '')));
                if ($user_ans === 'BENAR') $user_ans = 'B';
                if ($user_ans === 'SALAH') $user_ans = 'S';

                $correct_ans = strtoupper(trim((string)$q['correct_answer']));
                if ($correct_ans === 'BENAR') $correct_ans = 'B';
                if ($correct_ans === 'SALAH') $correct_ans = 'S';

                if ($user_ans !== '' && $user_ans === $correct_ans) {
                    $earned_pg += $max_pts;
                }
            } elseif ($q_type === 'short_answer') {
                $user_ans = trim((string)($sub_answers[$qid] ?? ''));
                $valid_options = array_map(fn($v) => strtolower(trim((string)$v)), explode('|', (string)$q['correct_answer']));
                if ($user_ans !== '' && in_array(strtolower($user_ans), $valid_options, true)) {
                    $earned_pg += $max_pts;
                }
            } else {
                $s_ans = strtoupper(trim((string)($sub_answers[$qid] ?? '')));
                if ($s_ans !== '' && $s_ans === strtoupper(trim((string)$q['correct_answer']))) {
                    $earned_pg += $max_pts;
                }
            }
        }

        $new_score = ($total_possible > 0) ? round((($earned_pg + $earned_essay) / $total_possible) * 100, 2) : 0;
        $essay_scores_json = json_encode($clean_essay_scores);

        $stmt_save = $pdo->prepare("
            UPDATE exam_submissions 
            SET score = ?, 
                essay_scores = ?, 
                essay_graded = 1 
            WHERE id = ?
        ");
        $stmt_save->execute([$new_score, $essay_scores_json, $target_sub_id]);

        header("Location: exam_results.php?id=$exam_id&msg=essay_graded");
        exit;
    }
}

// -------------------------------------------------------------
// AKSI GURU / ADMIN: BERI ATAU BATALKAN IZIN REMEDIAL (-03 fix: POST + CSRF)
// -------------------------------------------------------------
if ($can_view_all && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['grant_remedial', 'revoke_remedial'], true)) {
    if (!validateCsrfToken()) {
        header("Location: exam_results.php?id=$exam_id&error=invalid_csrf");
        exit;
    }
    $action = $_POST['action'];
    $sub_id = (int) ($_POST['sub_id'] ?? 0);

    if ($sub_id > 0) {
        if ($action === 'grant_remedial') {
            $stmt_grant = $pdo->prepare("UPDATE exam_submissions SET remedial_granted = 1 WHERE id = ? AND exam_id = ?");
            $stmt_grant->execute([$sub_id, $exam_id]);
            header("Location: exam_results.php?id=$exam_id&msg=remedial_granted");
            exit;
        } elseif ($action === 'revoke_remedial') {
            $stmt_rev = $pdo->prepare("UPDATE exam_submissions SET remedial_granted = 0 WHERE id = ? AND exam_id = ?");
            $stmt_rev->execute([$sub_id, $exam_id]);
            header("Location: exam_results.php?id=$exam_id&msg=remedial_revoked");
            exit;
        }
    }
}

// -------------------------------------------------------------
// AKSI GURU / ADMIN: TERBITKAN TUGAS REMEDIAL OTOMATIS (CBT -> E-LEARNING)
// -------------------------------------------------------------
if ($can_view_all && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_remedial_task') {
    if (!validateCsrfToken()) {
        header("Location: exam_results.php?id=$exam_id&error=invalid_csrf");
        exit;
    }

    $remedial_title = trim($_POST['remedial_title'] ?? ('Tugas Remedial: ' . $exam['title']));
    $due_date = $_POST['due_date'] ?? date('Y-m-d', strtotime('+3 days'));
    $instructions = trim($_POST['remedial_instructions'] ?? '');

    // Cari seluruh siswa yang nilainya di bawah KKM
    $stmt_fail = $pdo->prepare("
        SELECT es.id as submission_id, es.student_id, es.score, u.name as student_name, u.phone as student_phone 
        FROM exam_submissions es 
        JOIN users u ON es.student_id = u.id 
        WHERE es.exam_id = ? AND es.score < ?
    ");
    $stmt_fail->execute([$exam_id, (float)$exam['passing_grade']]);
    $fail_students = $stmt_fail->fetchAll();

    if (empty($fail_students)) {
        header("Location: exam_results.php?id=$exam_id&error=no_remedial_students");
        exit;
    }

    $student_names_list = implode(', ', array_map(fn($s) => $s['student_name'], $fail_students));
    $full_desc = ($instructions ? $instructions . "\n\n" : "") 
        . "[Tugas Perbaikan Nilai (Remedial)] untuk Modul Ujian: " . $exam['title'] . " (Standar KKM: " . $exam['passing_grade'] . ")\n"
        . "Dikhususkan untuk peserta didik: " . $student_names_list;

    // 1. Simpan tugas ke tabel assignments
    $stmt_asgn = $pdo->prepare("
        INSERT INTO assignments (subject, title, description, due_date, teacher_id) 
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt_asgn->execute([$exam['subject'], $remedial_title, $full_desc, $due_date, $user_id]);

    // 2. Berikan izin remedial di submission ujian
    $stmt_up_sub = $pdo->prepare("UPDATE exam_submissions SET remedial_granted = 1 WHERE exam_id = ? AND score < ?");
    $stmt_up_sub->execute([$exam_id, (float)$exam['passing_grade']]);

    // 3. Notifikasi WhatsApp Otomatis ke Siswa & Orang Tua
    foreach ($fail_students as $fs) {
        $stmt_p = $pdo->prepare("
            SELECT u.phone as parent_phone, u.name as parent_name 
            FROM parent_students ps 
            JOIN users u ON ps.parent_id = u.id 
            WHERE ps.student_id = ? LIMIT 1
        ");
        $stmt_p->execute([$fs['student_id']]);
        $parent = $stmt_p->fetch();

        $wa_msg = "*PEMBERITAHUAN TUGAS REMEDIAL KBM*\n\n"
            . "Yth. *" . $fs['student_name'] . "* " . ($parent ? "dan Bapak/Ibu (" . $parent['parent_name'] . ")" : "") . ",\n"
            . "Diberitahukan bahwa perolehan nilai evaluasi mata pelajaran *" . $exam['subject'] . "* (" . $exam['title'] . ") belum memenuhi KKM (Skor: " . number_format($fs['score'], 0) . " / Standar KKM: " . $exam['passing_grade'] . ").\n\n"
            . "Guru pengampu telah menerbitkan tugas perbaikan: *" . $remedial_title . "*.\n"
            . "Batas Waktu: *" . date('d M Y', strtotime($due_date)) . "*\n\n"
            . "Silakan akses portal E-Learning dan menu Tugas untuk mempelajari materi perbaikan. Tetap semangat!";

        if (!empty($fs['student_phone']) && $fs['student_phone'] !== '-') {
            sendWhatsAppNotification($pdo, $fs['student_phone'], $fs['student_name'], $wa_msg, 'akademik');
        }
        if ($parent && !empty($parent['parent_phone']) && $parent['parent_phone'] !== '-') {
            sendWhatsAppNotification($pdo, $parent['parent_phone'], $parent['parent_name'], $wa_msg, 'akademik');
        }
    }

    logActivity($pdo, 'CREATE_REMEDIAL_TASK', "Menerbitkan tugas remedial untuk ujian {$exam['title']} (" . count($fail_students) . " siswa)");

    header("Location: exam_results.php?id=$exam_id&msg=remedial_task_created&cnt=" . count($fail_students));
    exit;
}

// -------------------------------------------------------------
// AKSI GURU / ADMIN: KONTROL PENGAWAS (BUKA KUNCI / RESET / PAKSA SUBMIT / RILIS TOKEN)
// -------------------------------------------------------------
$is_authorized_proctor = isExamProctor($pdo, $exam_id, $user_id);

if ($can_view_all && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['proctor_unlock', 'proctor_reset', 'proctor_force_submit', 'release_token'], true)) {
    if (!$is_authorized_proctor) {
        header("Location: exam_results.php?id=$exam_id&tab=proctor&error=unauthorized_proctor");
        exit;
    }
    if (!validateCsrfToken()) {
        header("Location: exam_results.php?id=$exam_id&tab=proctor&error=invalid_csrf");
        exit;
    }

    if ($_POST['action'] === 'release_token') {
        $new_tok = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6));
        $pdo->prepare("UPDATE exams SET token = ? WHERE id = ?")->execute([$new_tok, $exam_id]);
        $pdo->prepare("UPDATE exam_proctors SET proctor_token = ?, token_released_at = NOW() WHERE exam_id = ? AND teacher_id = ?")
            ->execute([$new_tok, $exam_id, $user_id]);
        header("Location: exam_results.php?id=$exam_id&tab=proctor&msg=token_released&token=" . urlencode($new_tok));
        exit;
    }

    $target_stu_id = (int)($_POST['student_id'] ?? 0);
    if ($target_stu_id > 0) {
        if ($is_ppdb_exam) {
            // Aksi Khusus Seleksi Calon Siswa Baru (PPDB)
            if ($_POST['action'] === 'proctor_reset') {
                $pdo->prepare("UPDATE ppdb_registrations SET cbt_status = 'belum', cbt_answers = NULL, cbt_doubt_answers = NULL, cbt_start_time = NULL, cbt_score = NULL WHERE id = ?")
                    ->execute([$target_stu_id]);
                header("Location: exam_results.php?id=$exam_id&tab=proctor&msg=proctor_reset");
                exit;
            } elseif ($_POST['action'] === 'proctor_force_submit') {
                $pdo->prepare("UPDATE ppdb_registrations SET cbt_status = 'selesai' WHERE id = ?")
                    ->execute([$target_stu_id]);
                header("Location: exam_results.php?id=$exam_id&tab=proctor&msg=proctor_force_submitted");
                exit;
            }
        } else {
            // Aksi Ujian Siswa Sekolah Reguler
            if ($_POST['action'] === 'proctor_unlock') {
                $pdo->prepare("UPDATE exam_student_sessions SET status = 'ongoing', violation_count = 0, last_heartbeat = NOW() WHERE exam_id = ? AND student_id = ?")
                    ->execute([$exam_id, $target_stu_id]);
                $pdo->prepare("UPDATE exam_submissions SET is_locked = 0, violation_count = 0 WHERE exam_id = ? AND student_id = ?")
                    ->execute([$exam_id, $target_stu_id]);
                header("Location: exam_results.php?id=$exam_id&tab=proctor&msg=proctor_unlocked");
                exit;
            } elseif ($_POST['action'] === 'proctor_reset') {
                $dur = (int)$exam['duration_minutes'];
                $new_start = date('Y-m-d H:i:s');
                $new_end = ($dur > 0) ? date('Y-m-d H:i:s', strtotime("+{$dur} minutes")) : date('Y-m-d 23:59:59');
                $pdo->prepare("UPDATE exam_student_sessions SET status = 'ongoing', violation_count = 0, start_time = ?, end_time = ?, last_heartbeat = NOW() WHERE exam_id = ? AND student_id = ?")
                    ->execute([$new_start, $new_end, $exam_id, $target_stu_id]);
                $pdo->prepare("DELETE FROM exam_submissions WHERE exam_id = ? AND student_id = ?")
                    ->execute([$exam_id, $target_stu_id]);
                header("Location: exam_results.php?id=$exam_id&tab=proctor&msg=proctor_reset");
                exit;
            } elseif ($_POST['action'] === 'proctor_force_submit') {
                $pdo->prepare("UPDATE exam_student_sessions SET status = 'force_submitted', last_heartbeat = NOW() WHERE exam_id = ? AND student_id = ?")
                    ->execute([$exam_id, $target_stu_id]);
                header("Location: exam_results.php?id=$exam_id&tab=proctor&msg=proctor_force_submitted");
                exit;
            }
        }
    }
}

// Jika Guru/Admin: Ambil seluruh submission siswa/pendaftar & data sesi langsung pengawas
$all_submissions = [];
$live_sessions = [];
$avg_score = 0;
$highest_score = 0;
$lowest_score = 100;
$pass_count = 0;

if ($can_view_all) {
    if ($is_ppdb_exam) {
        // Ambil data nilai calon siswa baru dari tabel ppdb_registrations
        $stmt_all = $pdo->prepare("
            SELECT pr.id, pr.full_name as student_name, pr.email as student_email, pr.registration_no,
                   pr.chosen_major, pr.track_type, pr.exam_room, pr.exam_session,
                   pr.cbt_score as score, pr.selection_score, pr.cbt_answers as answers,
                   pr.cbt_status, pr.status as ppdb_status, pr.updated_at as submitted_at,
                   0 as violation_count, 0 as is_locked, 0 as is_remedial, 0 as remedial_granted,
                   (SELECT COUNT(*) FROM exam_questions WHERE exam_id = ?) as total_questions,
                   pr.id as student_id
            FROM ppdb_registrations pr
            WHERE (pr.cbt_exam_id = ? OR (pr.cbt_score IS NOT NULL AND pr.cbt_status = 'selesai'))
            ORDER BY pr.cbt_score DESC, pr.updated_at ASC
        ");
        $stmt_all->execute([$exam_id, $exam_id]);
        $raw_subs = $stmt_all->fetchAll();

        $all_submissions = [];
        foreach ($raw_subs as $rs) {
            $ans_map = json_decode($rs['answers'] ?? '{}', true) ?: [];
            $corr_cnt = 0;
            foreach ($questions as $q_item) {
                $qid = (int)$q_item['id'];
                $s_ans = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                $c_key = strtoupper(trim((string)($q_item['correct_answer'] ?? '')));
                if ($s_ans !== '' && $s_ans === $c_key) {
                    $corr_cnt++;
                }
            }
            $rs['total_correct'] = $corr_cnt;
            $all_submissions[] = $rs;
        }

        // Ambil pemantauan sesi PPDB langsung
        $stmt_sess = $pdo->prepare("
            SELECT pr.id as student_id, pr.full_name as student_name, pr.email as student_email,
                   CONCAT(pr.registration_no, ' • ', pr.chosen_major) as class_name,
                   pr.cbt_answers as current_answers, pr.cbt_doubt_answers as current_doubts,
                   CASE 
                       WHEN pr.cbt_status = 'selesai' THEN 'submitted'
                       WHEN pr.cbt_status = 'sedang_mengerjakan' THEN 'ongoing'
                       ELSE 'pending'
                   END as status,
                   0 as violation_count,
                   pr.cbt_start_time as start_time,
                   DATE_ADD(pr.cbt_start_time, INTERVAL ? MINUTE) as end_time,
                   pr.updated_at as last_heartbeat,
                   '127.0.0.1' as ip_address
            FROM ppdb_registrations pr
            WHERE (pr.cbt_exam_id = ? OR pr.cbt_status IN ('sedang_mengerjakan', 'selesai'))
            ORDER BY pr.updated_at DESC
        ");
        $dur_mins = (int)($exam['duration_minutes'] ?: 45);
        $stmt_sess->execute([$dur_mins, $exam_id]);
        $live_sessions = $stmt_sess->fetchAll();
    } else {
        // Query Ujian Siswa Sekolah Reguler
        $stmt_all = $pdo->prepare("
            SELECT es.*, u.name as student_name, u.email as student_email 
            FROM exam_submissions es 
            JOIN users u ON es.student_id = u.id 
            WHERE es.exam_id = ? 
            ORDER BY es.score DESC, es.submitted_at ASC
        ");
        $stmt_all->execute([$exam_id]);
        $all_submissions = $stmt_all->fetchAll();

        // Ambil data pemantauan sesi siswa secara real-time dari tabel exam_student_sessions
        try {
            $stmt_sess = $pdo->prepare("
                SELECT ess.*, u.name as student_name, u.email as student_email, c.name as class_name 
                FROM exam_student_sessions ess 
                JOIN users u ON ess.student_id = u.id 
                LEFT JOIN classes c ON u.class_id = c.id 
                WHERE ess.exam_id = ? 
                ORDER BY ess.last_heartbeat DESC
            ");
            $stmt_sess->execute([$exam_id]);
            $live_sessions = $stmt_sess->fetchAll();
        } catch (Exception $e_ls) {
            $live_sessions = [];
        }
    }

    if (!empty($all_submissions)) {
        $total_score_sum = 0;
        foreach ($all_submissions as $s) {
            $total_score_sum += (float) $s['score'];
            if ($s['score'] > $highest_score) $highest_score = (float) $s['score'];
            if ($s['score'] < $lowest_score) $lowest_score = (float) $s['score'];
            if ($s['score'] >= $exam['passing_grade']) $pass_count++;
        }
        $avg_score = $total_score_sum / count($all_submissions);
    } else {
        $lowest_score = 0;
    }
}

// Untuk Siswa atau Orang Tua: Ambil hasil submission milik siswa
$my_submission = null;
$target_student_id = $user_id;
$parent_children = [];

if ($user_role === 'siswa') {
    $stmt_my = $pdo->prepare("SELECT * FROM exam_submissions WHERE exam_id = ? AND student_id = ?");
    $stmt_my->execute([$exam_id, $target_student_id]);
    $my_submission = $stmt_my->fetch();
} elseif ($user_role === 'orang_tua') {
    // Ambil daftar anak kandung yang terhubung ke akun orang tua
    $stmt_kids = $pdo->prepare("
        SELECT u.id, u.name, u.nisn 
        FROM parent_students ps 
        JOIN users u ON ps.student_id = u.id 
        WHERE ps.parent_id = ?
        ORDER BY u.name ASC
    ");
    $stmt_kids->execute([$user_id]);
    $parent_children = $stmt_kids->fetchAll();
    $parent_children_ids = array_map('intval', array_column($parent_children, 'id'));

    $req_child = isset($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['child_id']) ? (int)$_GET['child_id'] : 0);
    if ($req_child > 0 && in_array($req_child, $parent_children_ids, true)) {
        $target_student_id = $req_child;
    } else {
        $target_student_id = !empty($parent_children_ids) ? (int)$parent_children_ids[0] : 0;
    }

    if ($target_student_id > 0) {
        $stmt_p = $pdo->prepare("
            SELECT es.*, u.name as student_name 
            FROM exam_submissions es 
            JOIN users u ON es.student_id = u.id 
            WHERE es.exam_id = ? AND es.student_id = ?
            ORDER BY es.id DESC LIMIT 1
        ");
        $stmt_p->execute([$exam_id, $target_student_id]);
        $my_submission = $stmt_p->fetch();
    }
}

$page_title = __t('exam.results.rekap_nilai', 'Rekap Nilai - ') . $exam['title'];
require_once __DIR__ . "/../includes/header.php";
?>

<?php if (!$can_view_all && (isset($_GET['submitted']) || isset($_GET['remedial_submitted']) || isset($_GET['already_taken']))): ?>
<script>
    try {
        localStorage.removeItem(<?= json_encode("exam_draft_{$exam_id}_{$user_id}") ?>);
        sessionStorage.removeItem(<?= json_encode("exam_violations_{$exam_id}_{$user_id}") ?>);
    } catch (error) {
        console.error('Sisa draf ujian lokal tidak dapat dibersihkan:', error);
    }
</script>
<?php endif; ?>

<!-- KaTeX Library untuk Rumus Matematika & Sains (Auto-rendered) -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css">
<script defer src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
<script defer src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/contrib/auto-render.min.js" onload="renderMathInElement(document.body, {delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}]});"></script>

<div class="space-y-8">

    <!-- Header & Back Button -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-white/10 pb-6">
        <div>
            <div class="flex items-center gap-2 mb-2">
                <a href="exams.php" class="text-xs font-semibold text-blue-400 hover:underline">
                    <?= htmlspecialchars(__t('exam.results.kembali_ke_modul_ujian_latihan', '← Kembali ke Modul Ujian & Latihan')) ?>
                </a>
            </div>
            <div class="flex flex-wrap items-center gap-2 sm:gap-3">
                <span class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-bold <?= $cat_info['badge'] ?>">
                    <span><?= $cat_info['icon'] ?></span>
                    <span><?= htmlspecialchars($cat_info['label']) ?></span>
                </span>
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.common.mapel', 'Mapel:')) ?> <strong class="text-white"><?= htmlspecialchars($exam['subject']) ?></strong></span>
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.common.kkm', 'KKM:')) ?> <strong class="text-white"><?= $exam['passing_grade'] ?></strong></span>
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.common.guru', 'Guru:')) ?> <strong class="text-white"><?= htmlspecialchars($exam['teacher_name']) ?></strong></span>
                <?php if (!empty($exam['token'])): ?>
                    <span class="inline-flex items-center gap-1.5 rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[11px] font-mono font-bold text-amber-300">
                        <i class="fa-solid fa-key"></i> <?= htmlspecialchars(__t('exam.common.token', 'Token:')) ?> <?= htmlspecialchars($exam['token']) ?>
                    </span>
                <?php endif; ?>
                <?php if (!empty($exam['hide_answers_until_due'])): ?>
                    <span class="inline-flex items-center gap-1.5 rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[11px] font-bold text-amber-300" title="<?= htmlspecialchars(__t('exam.results.kunci_jawaban_dirahasiakan_hingga_batas', 'Kunci jawaban dirahasiakan hingga batas akhir ujian'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-lock"></i> <?= htmlspecialchars(__t('exam.common.kunci_dirahasiakan', 'Kunci Dirahasiakan')) ?>
                    </span>
                <?php endif; ?>
            </div>
            <h1 class="text-2xl font-extrabold text-white mt-2">
                <?= htmlspecialchars($exam['title']) ?>
            </h1>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <?php if (in_array($user_role, ['guru', 'administrator', 'staf'], true)): ?>
                <div class="inline-flex rounded-xl border border-blue-500/30 bg-blue-500/10 p-0.5 shadow-sm">
                    <a href="exam_print.php?id=<?= $exam['id'] ?>&mode=bap" target="_blank"
                       class="rounded-lg px-2.5 py-1.5 text-xs font-bold text-blue-300 hover:bg-blue-500/20 transition flex items-center gap-1.5" title="<?= htmlspecialchars(__t('exam.results.cetak_berita_acara_ruangan_standar_dinas', 'Cetak Berita Acara Ruangan (Standar Dinas)'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-file-signature"></i> <?= htmlspecialchars(__t('exam.results.bap_ruangan', 'BAP Ruangan')) ?>
                    </a>
                    <a href="exam_print.php?id=<?= $exam['id'] ?>&mode=presensi" target="_blank"
                       class="rounded-lg px-2.5 py-1.5 text-xs font-bold text-blue-300 hover:bg-blue-500/20 transition flex items-center gap-1.5 border-l border-blue-500/20" title="<?= htmlspecialchars(__t('exam.results.cetak_daftar_hadir_fisik_presensi_zig_zag', 'Cetak Daftar Hadir Fisik (Presensi Zig-zag)'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-users-viewfinder"></i> <?= htmlspecialchars(__t('exam.results.daftar_hadir', 'Daftar Hadir')) ?>
                    </a>
                    <a href="exam_print.php?id=<?= $exam['id'] ?>&mode=rekap" target="_blank"
                       class="rounded-lg px-2.5 py-1.5 text-xs font-bold text-blue-300 hover:bg-blue-500/20 transition flex items-center gap-1.5 border-l border-blue-500/20" title="<?= htmlspecialchars(__t('exam.results.cetak_rekap_nilai_analisis', 'Cetak Rekap Nilai & Analisis'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-chart-simple"></i> <?= htmlspecialchars(__t('exam.common.nilai', 'Nilai')) ?>
                    </a>
                </div>
                <a href="exam_export.php?id=<?= $exam['id'] ?>" 
                   class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3 py-2 text-xs font-bold text-emerald-300 transition flex items-center gap-1.5 shadow-sm">
                    <i class="fa-solid fa-file-arrow-down"></i> <?= htmlspecialchars(__t('exam.results.unduh_excel', 'Unduh Excel')) ?>
                </a>
                <a href="exam_questions.php?id=<?= $exam['id'] ?>" 
                   class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-white transition flex items-center gap-1.5">
                    <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('exam.results.kelola_soal', 'Kelola Soal (')) ?><?= count($questions) ?>)
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Alert Terkunci Otomatis (Exam Lockdown) -->
    <?php if (isset($_GET['locked']) || (!empty($my_submission['is_locked']) && (int)$my_submission['is_locked'] === 1)): ?>
        <div class="rounded-3xl border border-rose-500/50 bg-rose-950/40 p-6 text-rose-200 shadow-xl flex items-start gap-4">
            <div class="h-12 w-12 rounded-2xl bg-rose-500/20 border border-rose-500/30 flex items-center justify-center text-rose-400 text-xl shrink-0">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
            <div>
                <div class="flex items-center gap-2">
                    <h3 class="text-base sm:text-lg font-bold text-white"><?= htmlspecialchars(__t('exam.results.ujian_terkunci_otomatis_anti_cheat', 'Ujian Terkunci Otomatis (Anti-Cheat Lockdown)')) ?></h3>
                    <span class="rounded-full bg-rose-500/20 border border-rose-500/40 px-2.5 py-0.5 text-[10px] font-extrabold text-rose-300 uppercase">
                        <?= htmlspecialchars(__t('exam.results.auto_submitted', 'Auto-Submitted')) ?>
                    </span>
                </div>
                <p class="text-xs text-rose-200 mt-1 leading-relaxed">
                    <?= htmlspecialchars(__t('exam.results.sistem_mendeteksi_aktivitas_perpindahan', 'Sistem mendeteksi aktivitas perpindahan tab, membuka jendela aplikasi lain, atau keluar dari layar penuh melebihi batas toleransi maksimal 3 kali. Lembar jawaban telah dikunci dan dikumpulkan secara otomatis demi integritas asesmen.')) ?>
                </p>
            </div>
        </div>
    <?php endif; ?>

    <!-- Alert Sukses Submit Ujian Standar -->
    <?php if (isset($_GET['submitted']) && !isset($_GET['locked'])): ?>
        <div class="rounded-3xl border border-emerald-500/30 bg-emerald-500/10 p-6 text-emerald-200 shadow-xl flex items-center gap-4">
            <i class="fa-solid fa-circle-check text-emerald-400 text-3xl"></i>
            <div>
                <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('exam.results.ujian_berhasil_dikumpulkan', 'Ujian Berhasil Dikumpulkan!')) ?></h3>
                <p class="text-xs sm:text-sm text-emerald-300/90 mt-0.5">
                    <?= htmlspecialchars(__t('exam.results.jawaban_anda_telah_tersimpan_ke_sistem', 'Jawaban Anda telah tersimpan ke sistem.')) ?>
                    <?php if ($has_essay_questions): ?>
                        <?= htmlspecialchars(__t('exam.results.ujian_ini_memiliki_soal_esai_yang_akan', 'Ujian ini memiliki soal esai yang akan diperiksa oleh guru sebelum skor akhir difinalisasi.')) ?>
                    <?php else: ?>
                        <?= htmlspecialchars(__t('exam.results.berikut_adalah_rekapitulasi_skor_dan', 'Berikut adalah rekapitulasi skor dan pembahasan butir soal.')) ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
    <?php endif; ?>

    <!-- Alert Sukses Submit Remedial -->
    <?php if (isset($_GET['remedial_submitted'])): ?>
        <div class="rounded-3xl border border-purple-500/30 bg-purple-500/10 p-6 text-purple-200 shadow-xl flex items-center gap-4">
            <i class="fa-solid fa-wand-magic-sparkles text-purple-400 text-3xl"></i>
            <div>
                <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('exam.results.sesi_remedial_berhasil_dikumpulkan', 'Sesi Remedial Berhasil Dikumpulkan!')) ?></h3>
                <p class="text-xs sm:text-sm text-purple-300/90 mt-0.5">
                    <?= htmlspecialchars(__t('exam.results.nilai_baru_hasil_pengerjaan_remedial_anda', 'Nilai baru hasil pengerjaan remedial Anda telah diperbarui ke sistem rekapitulasi.')) ?>
                </p>
            </div>
        </div>
    <?php endif; ?>

    <!-- Alert Feedback Guru (Beri Remedial / Koreksi Esai) -->
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'essay_graded'): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs font-semibold text-emerald-300 flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('exam.results.penilaian_soal_esai_berhasil_disimpan', 'Penilaian soal esai berhasil disimpan! Skor akhir siswa telah diperbarui secara otomatis.')) ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'remedial_granted'): ?>
        <div class="rounded-2xl border border-blue-500/30 bg-blue-500/10 p-4 text-xs font-semibold text-blue-300 flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('exam.results.izin_remedial_berhasil_diberikan_kepada', 'Izin remedial berhasil diberikan kepada siswa terpilih. Siswa kini dapat mengerjakan ulang modul ujian ini.')) ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'remedial_revoked'): ?>
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs font-semibold text-amber-300 flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('exam.results.izin_remedial_berhasil_dibatalkan', 'Izin remedial berhasil dibatalkan.')) ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'remedial_task_created'): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs font-semibold text-emerald-300 flex items-center gap-2">
            <i class="fa-solid fa-circle-check text-emerald-400 text-base"></i> 
            <span><?= htmlspecialchars(__t('exam.results.sukses_tugas_remedial_e_learning_berhasil', 'Sukses! Tugas Remedial E-Learning berhasil diterbitkan untuk')) ?> <?= (int)($_GET['cnt'] ?? 0) ?> <?= htmlspecialchars(__t('exam.results.peserta_didik_di_bawah_kkm_izin_remedial', 'peserta didik di bawah KKM. Izin remedial ujian telah diaktifkan dan notifikasi WhatsApp otomatis dikirimkan.')) ?></span>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'proctor_unlocked'): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs font-semibold text-emerald-300 flex items-center gap-2">
            <i class="fa-solid fa-lock-open text-emerald-400 text-base"></i> <?= htmlspecialchars(__t('exam.results.kunci_sesi_ujian_siswa_berhasil_dibuka', 'Kunci sesi ujian siswa berhasil dibuka. Siswa dapat melanjutkan pengerjaan.')) ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'proctor_reset'): ?>
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs font-semibold text-amber-300 flex items-center gap-2">
            <i class="fa-solid fa-arrows-rotate text-amber-400 text-base"></i> <?= htmlspecialchars(__t('exam.results.sesi_ujian_siswa_berhasil_direset_siswa', 'Sesi ujian siswa berhasil direset. Siswa dapat memulai kembali ujian dari awal.')) ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'proctor_force_submitted'): ?>
        <div class="rounded-2xl border border-purple-500/30 bg-purple-500/10 p-4 text-xs font-semibold text-purple-300 flex items-center gap-2">
            <i class="fa-solid fa-inbox text-purple-400 text-base"></i> <?= htmlspecialchars(__t('exam.results.status_pengerjaan_siswa_berhasil_diubah', 'Status pengerjaan siswa berhasil diubah menjadi paksa kumpul (force submit).')) ?>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'token_released'): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs font-semibold text-emerald-300 flex items-center gap-2">
            <i class="fa-solid fa-key text-emerald-400 text-base"></i> <?= htmlspecialchars(__t('exam.results.token_ujian_ruangan_berhasil_dirilis', 'Token ujian ruangan berhasil dirilis:')) ?> <strong class="font-mono text-sm text-white bg-black/40 px-2 py-0.5 rounded border border-emerald-400"><?= htmlspecialchars($_GET['token'] ?? '') ?></strong><?= htmlspecialchars(__t('exam.results.bagikan_kode_ini_kepada_peserta_di_dalam', '. Bagikan kode ini kepada peserta di dalam ruangan ujian.')) ?>
        </div>
    <?php elseif (isset($_GET['error']) && $_GET['error'] === 'unauthorized_proctor'): ?>
        <div class="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-xs font-semibold text-rose-300 flex items-center gap-2">
            <i class="fa-solid fa-shield-xmark text-rose-400 text-base"></i> <?= htmlspecialchars(__t('exam.results.akses_ditolak_anda_tidak_terdaftar_dalam', 'Akses Ditolak: Anda tidak terdaftar dalam SK penugasan pengawas untuk ujian ini. Tindakan kontrol pengawas hanya dapat dilakukan oleh Pengawas Ruang resmi atau Administrator.')) ?>
        </div>
    <?php elseif (isset($_GET['error']) && $_GET['error'] === 'no_remedial_students'): ?>
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs font-semibold text-amber-300 flex items-center gap-2">
            <i class="fa-solid fa-info-circle text-amber-400 text-base"></i> 
            <span><?= htmlspecialchars(__t('exam.results.semua_peserta_didik_telah_mencapai_nilai', 'Semua peserta didik telah mencapai nilai standar KKM! Tidak ada siswa yang memerlukan remedial.')) ?></span>
        </div>
    <?php elseif (isset($_GET['error']) && $_GET['error'] === 'invalid_csrf'): ?>
        <div class="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-xs font-semibold text-rose-300 flex items-center gap-2">
            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__t('exam.results.token_keamanan_tidak_valid_atau_telah', 'Token keamanan tidak valid atau telah kadaluarsa. Silakan ulangi aksi Anda.')) ?>
        </div>
    <?php endif; ?>

    <!-- TAMPILAN SISWA & ORANG TUA: KARTU SKOR & PEMBAHASAN -->
    <?php if (in_array($user_role, ['siswa', 'orang_tua'], true)): ?>
        <?php if ($user_role === 'orang_tua' && count($parent_children) > 1): ?>
            <div class="rounded-2xl border border-blue-500/30 bg-blue-950/40 p-4 backdrop-blur flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-bold text-blue-300"><i class="fa-solid fa-children mr-1"></i> <?= htmlspecialchars(__t('exam.common.pilih_data_anak', 'Pilih Data Anak:')) ?></span>
                    <form method="GET" class="inline-flex items-center gap-2">
                        <input type="hidden" name="id" value="<?= $exam_id ?>">
                        <select name="student_id" onchange="this.form.submit()" class="rounded-xl border border-blue-500/40 bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white focus:outline-none">
                            <?php foreach ($parent_children as $pk): ?>
                                <option value="<?= $pk['id'] ?>" <?= ($target_student_id == $pk['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($pk['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.results.menampilkan_rekap_nilai_ujian_untuk_anak', 'Menampilkan rekap nilai ujian untuk anak terpilih')) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($my_submission): ?>
            <?php 
                $my_score = (float) $my_submission['score'];
                $is_passed = ($my_score >= $exam['passing_grade']);
                $answers_data = json_decode($my_submission['answers'] ?? '{}', true);
                $is_remedial_sub = !empty($my_submission['is_remedial']) && (int)$my_submission['is_remedial'] === 1;
                $remedial_ready = !empty($my_submission['remedial_granted']) && (int)$my_submission['remedial_granted'] === 1;
            ?>

            <!-- Banner Undangan Remedial Aktif (Jika Guru Mengizinkan) -->
            <?php if ($remedial_ready && $user_role === 'siswa'): ?>
                <div class="rounded-3xl border border-amber-500/50 bg-gradient-to-r from-amber-950/70 via-slate-900 to-slate-900 p-6 shadow-2xl flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start gap-3.5">
                        <i class="fa-solid fa-bullhorn text-amber-400 text-2xl mt-1"></i>
                        <div>
                            <span class="inline-flex items-center gap-1 rounded-md border border-amber-500/40 bg-amber-500/20 px-2 py-0.5 text-[11px] font-black text-amber-300 uppercase tracking-wider mb-1">
                                <?= htmlspecialchars(__t('exam.results.kesempatan_remedial_dibuka', 'Kesempatan Remedial Dibuka')) ?>
                            </span>
                            <h3 class="text-base sm:text-lg font-bold text-white"><?= htmlspecialchars(__t('exam.results.guru_pengawas_telah_memberikan_izin', 'Guru Pengawas telah memberikan izin perbaikan nilai!')) ?></h3>
                            <p class="text-xs text-amber-200/80 mt-0.5">
                                <?= htmlspecialchars(__t('exam.results.manfaatkan_kesempatan_ini_untuk', 'Manfaatkan kesempatan ini untuk memperbaiki skor di bawah standar KKM (')) ?><?= $exam['passing_grade'] ?>).
                            </p>
                        </div>
                    </div>
                    <a href="exam_take.php?id=<?= $exam['id'] ?>&remedial=1" 
                       class="rounded-xl bg-amber-500 hover:bg-amber-400 px-5 py-3 text-xs font-black text-slate-950 shadow-lg shadow-amber-500/20 transition shrink-0 text-center inline-flex items-center gap-1.5">
                        <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('exam.common.kerjakan_remedial_sekarang', 'Kerjakan Remedial Sekarang')) ?>
                    </a>
                </div>
            <?php endif; ?>

            <!-- Score Banner -->
            <div class="rounded-3xl border border-white/10 bg-gradient-to-r <?= $is_passed ? 'from-emerald-950/60 via-slate-900 to-slate-900' : 'from-rose-950/60 via-slate-900 to-slate-900' ?> p-6 sm:p-8 shadow-2xl">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-6">
                    <div>
                        <div class="flex flex-wrap items-center gap-2 mb-2">
                            <span class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-extrabold uppercase tracking-wider <?= $is_passed ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
                                <?= $is_passed ? '<i class="fa-solid fa-circle-check"></i> MEMENUHI KKM KELULUSAN' : '<i class="fa-solid fa-triangle-exclamation"></i> PERLU REMEDIAL / EVALUASI' ?>
                            </span>
                            <?php if ($is_remedial_sub): ?>
                                <span class="inline-flex items-center gap-1 rounded-full border border-purple-500/30 bg-purple-500/20 px-2.5 py-1 text-xs font-bold text-purple-300">
                                    <i class="fa-solid fa-wand-magic-sparkles mr-1"></i> <?= htmlspecialchars(__t('exam.results.hasil_remedial', 'Hasil Remedial')) ?>
                                </span>
                            <?php endif; ?>
                            <?php 
                                $my_v_cnt = (int)($my_submission['violation_count'] ?? 0);
                                $my_locked = !empty($my_submission['is_locked']) && (int)$my_submission['is_locked'] === 1;
                            ?>
                            <?php if ($my_locked || $my_v_cnt >= 3): ?>
                                <span class="inline-flex items-center gap-1 rounded-full border border-rose-500/30 bg-rose-500/20 px-2.5 py-1 text-xs font-bold text-rose-300">
                                    <i class="fa-solid fa-lock mr-1"></i> <?= htmlspecialchars(__t('exam.results.terkunci_otomatis', 'Terkunci Otomatis (')) ?><?= $my_v_cnt ?><?= htmlspecialchars(__t('exam.results.x_pelanggaran_tab', 'x Pelanggaran Tab)')) ?>
                                </span>
                            <?php elseif ($my_v_cnt > 0): ?>
                                <span class="inline-flex items-center gap-1 rounded-full border border-amber-500/30 bg-amber-500/20 px-2.5 py-1 text-xs font-bold text-amber-300">
                                    <i class="fa-solid fa-triangle-exclamation mr-1"></i> <?= htmlspecialchars(__t('exam.common.tercatat', 'Tercatat')) ?> <?= $my_v_cnt ?><?= htmlspecialchars(__t('exam.results.x_peringatan_tab', 'x Peringatan Tab')) ?>
                                </span>
                            <?php else: ?>
                                <span class="inline-flex items-center gap-1 rounded-full border border-emerald-500/30 bg-emerald-500/20 px-2.5 py-1 text-xs font-bold text-emerald-300">
                                    <i class="fa-solid fa-shield-check mr-1"></i> <?= htmlspecialchars(__t('exam.results.integritas_bersih_0_pelanggaran', 'Integritas Bersih (0 Pelanggaran)')) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <h2 class="text-xl sm:text-2xl font-bold text-white">
                            <?= ($user_role === 'orang_tua') ? __t('exam.results.hasil_belajar_putra_putri_anda', 'Hasil Belajar Putra/Putri Anda') : __t('exam.results.hasil_pengerjaan_anda', 'Hasil Pengerjaan Anda') ?>
                        </h2>
                        <p class="text-xs sm:text-sm text-slate-400 mt-1">
                            <?= htmlspecialchars(__t('exam.results.diserahkan_pada', 'Diserahkan pada')) ?> <?= date('d M Y, H:i', strtotime($my_submission['submitted_at'])) ?> <?= htmlspecialchars(__t('exam.common.wib', 'WIB')) ?>
                        </p>
                    </div>

                    <div class="flex items-center gap-6 border-t sm:border-t-0 sm:border-l border-white/10 pt-4 sm:pt-0 sm:pl-8">
                        <div class="text-center">
                            <span class="block text-xs uppercase tracking-wider text-slate-400 font-bold"><?= htmlspecialchars(__t('exam.results.skor_akhir', 'Skor Akhir')) ?></span>
                            <span class="text-4xl sm:text-5xl font-black text-white">
                                <?= number_format($my_score, 0) ?>
                            </span>
                            <span class="block text-xs text-slate-400"><?= htmlspecialchars(__t('exam.results.dari_100', 'dari 100')) ?></span>
                        </div>

                        <div class="text-xs space-y-1.5 border-l border-white/10 pl-6 text-slate-300">
                            <div><?= htmlspecialchars(__t('exam.results.benar', 'Benar:')) ?> <strong class="text-emerald-400"><?= $my_submission['total_correct'] ?></strong> / <?= $my_submission['total_questions'] ?> <?= htmlspecialchars(__t('exam.common.soal', 'Soal')) ?></div>
                            <div><?= htmlspecialchars(__t('exam.results.salah', 'Salah:')) ?> <strong class="text-rose-400"><?= $my_submission['total_questions'] - $my_submission['total_correct'] ?></strong> <?= htmlspecialchars(__t('exam.common.soal', 'Soal')) ?></div>
                            <div><?= htmlspecialchars(__t('exam.results.standar_kkm', 'Standar KKM:')) ?> <strong class="text-white"><?= $exam['passing_grade'] ?></strong></div>
                            <?php if ($is_remedial_sub && $my_submission['previous_score'] !== null): ?>
                                <div class="pt-1 border-t border-white/10 text-purple-300">
                                    <?= htmlspecialchars(__t('exam.results.nilai_awal', 'Nilai Awal:')) ?> <strong class="line-through text-slate-400"><?= number_format($my_submission['previous_score'], 0) ?></strong> <?= htmlspecialchars(__t('exam.results.remedial', '→ Remedial:')) ?> <strong class="text-white"><?= number_format($my_score, 0) ?></strong>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Review Butir Soal & Kunci Jawaban -->
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-magnifying-glass text-blue-400"></i> <?= htmlspecialchars(__t('exam.results.evaluasi_pembahasan_soal', 'Evaluasi & Pembahasan Soal')) ?>
                    </h3>
                    <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.common.total', 'Total')) ?> <?= count($questions) ?> <?= htmlspecialchars(__t('exam.results.butir_soal', 'Butir Soal')) ?></span>
                </div>

                <?php if ($hide_answers): ?>
                    <!-- Kunci Jawaban & Pembahasan Dirahasiakan Sementara -->
                    <div class="rounded-3xl border border-amber-500/30 bg-slate-900/90 p-8 sm:p-10 text-center space-y-4 shadow-2xl">
                        <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-amber-500/10 border border-amber-500/20 text-3xl text-amber-400 shadow-inner">
                            <i class="fa-solid fa-lock"></i>
                        </div>
                        <div class="space-y-2 max-w-lg mx-auto">
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/10 px-3 py-1 text-xs font-bold text-amber-300">
                                <?= htmlspecialchars(__t('exam.results.perlindungan_keamanan_integritas_cbt', 'Perlindungan Keamanan Integritas CBT')) ?>
                            </span>
                            <h3 class="text-xl font-black text-white"><?= htmlspecialchars(__t('exam.results.kunci_jawaban_pembahasan_dirahasiakan', 'Kunci Jawaban & Pembahasan Dirahasiakan Sementara')) ?></h3>
                            <p class="text-xs sm:text-sm text-slate-400 leading-relaxed">
                                <?= htmlspecialchars(__t('exam.results.untuk_menjaga_kejujuran_pelaksanaan', 'Untuk menjaga kejujuran pelaksanaan evaluasi (UTS / UKK / Ujian Resmi), kunci jawaban dan pembahasan butir soal baru akan dibuka secara otomatis kepada seluruh peserta setelah batas waktu ujian resmi berakhir:')) ?>
                            </p>
                            <div class="pt-2">
                                <span class="inline-flex items-center gap-2 rounded-2xl border border-amber-500/40 bg-amber-500/10 px-5 py-2.5 text-xs sm:text-sm font-mono font-black text-amber-300 shadow-md">
                                    <i class="fa-regular fa-calendar-days"></i> <?= htmlspecialchars(__t('exam.results.dibuka_otomatis', 'Dibuka Otomatis:')) ?> <?= date('d M Y, H:i', strtotime($exam['due_date'])) ?> <?= htmlspecialchars(__t('exam.common.wib', 'WIB')) ?>
                                </span>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <!-- Pembahasan Lengkap Terbuka -->
                    <?php 
                    $my_essay_scores = json_decode($my_submission['essay_scores'] ?? '{}', true);
                    $is_essay_graded = !empty($my_submission['essay_graded']) && (int)$my_submission['essay_graded'] === 1;
                    ?>
                    <div class="space-y-4">
                        <?php foreach ($questions as $idx => $q): ?>
                            <?php 
                                $q_type = $q['question_type'] ?? 'multiple_choice';
                                $student_choice = $answers_data[$q['id']] ?? '';
                                $is_essay = ($q_type === 'essay');
                                
                                if ($is_essay) {
                                    $is_correct = null;
                                } elseif ($q_type === 'multiple_choice_complex') {
                                    $raw_u = is_array($student_choice) ? $student_choice : explode(',', (string)$student_choice);
                                    $u_parts = array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), $raw_u));
                                    sort($u_parts);
                                    $c_parts = array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), explode(',', (string)$q['correct_answer'])));
                                    sort($c_parts);
                                    $is_correct = (!empty($u_parts) && implode(',', $u_parts) === implode(',', $c_parts));
                                } elseif ($q_type === 'true_false') {
                                    $u_tf = strtoupper(trim((string)$student_choice));
                                    if ($u_tf === 'BENAR') $u_tf = 'B';
                                    if ($u_tf === 'SALAH') $u_tf = 'S';
                                    $c_tf = strtoupper(trim((string)$q['correct_answer']));
                                    if ($c_tf === 'BENAR') $c_tf = 'B';
                                    if ($c_tf === 'SALAH') $c_tf = 'S';
                                    $is_correct = (!empty($u_tf) && $u_tf === $c_tf);
                                } elseif ($q_type === 'short_answer') {
                                    $u_sa = strtolower(trim((string)$student_choice));
                                    $c_sa_list = array_map(fn($v) => strtolower(trim((string)$v)), explode('|', (string)$q['correct_answer']));
                                    $is_correct = (!empty($u_sa) && in_array($u_sa, $c_sa_list, true));
                                } else {
                                    $is_correct = (strtoupper(trim((string)$student_choice)) === strtoupper(trim((string)$q['correct_answer'])));
                                }
                                
                                $card_border = $is_essay ? 'border-purple-500/30' : ($is_correct ? 'border-emerald-500/30' : 'border-rose-500/30');
                            ?>
                            <div class="rounded-3xl border <?= $card_border ?> bg-slate-900/70 p-6 shadow-xl space-y-4">
                                
                                <!-- Header Soal & Status Jawaban -->
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-white/5 pb-3">
                                    <div class="flex items-center gap-3">
                                        <span class="flex h-7 w-7 items-center justify-center rounded-xl bg-white/10 text-white font-extrabold text-xs font-mono">
                                            <?= $idx + 1 ?>
                                        </span>
                                        <span class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-0.5 text-xs font-bold <?= getExamQuestionTypeBadge($q_type) ?>">
                                            <?= htmlspecialchars(getExamQuestionTypeLabel($q_type)) ?>
                                        </span>
                                        <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.results.bobot_maks', 'Bobot Maks:')) ?> <?= (int)$q['max_score'] ?> <?= htmlspecialchars(__t('exam.common.poin', 'Poin')) ?></span>
                                    </div>

                                    <div>
                                        <?php if ($is_essay): ?>
                                            <?php if ($is_essay_graded): ?>
                                                <span class="rounded-xl border border-emerald-500/40 bg-emerald-500/10 px-3 py-1 text-xs font-bold text-emerald-300 inline-flex items-center gap-1">
                                                    <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('exam.results.nilai_guru', 'Nilai Guru:')) ?> <strong><?= (float)($my_essay_scores[$q['id']] ?? 0) ?></strong> / <?= (int)$q['max_score'] ?> <?= htmlspecialchars(__t('exam.common.poin', 'Poin')) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="rounded-xl border border-amber-500/40 bg-amber-500/10 px-3 py-1 text-xs font-bold text-amber-300 inline-flex items-center gap-1">
                                                    <i class="fa-regular fa-clock"></i> <?= htmlspecialchars(__t('exam.results.menunggu_penilaian_guru', 'Menunggu Penilaian Guru')) ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-bold <?= $is_correct ? 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30' : 'bg-rose-500/20 text-rose-300 border border-rose-500/30' ?>">
                                                <?= $is_correct ? '<i class="fa-solid fa-check"></i> ' . htmlspecialchars(__t('exam.results.jawaban_benar', 'Jawaban Benar')) : '<i class="fa-solid fa-xmark"></i> ' . htmlspecialchars(__t('exam.results.jawaban_kurang_tepat', 'Jawaban Kurang Tepat')) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Audio Listening Player (Jika Ada) -->
                                <?php if (!empty($q['audio_url'])): ?>
                                    <div class="rounded-2xl border border-sky-500/30 bg-sky-950/30 p-3 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 text-xs">
                                        <div class="flex items-center gap-2 text-sky-300 font-semibold">
                                            <i class="fa-solid fa-headphones text-sm"></i>
                                            <span><?= htmlspecialchars(__t('exam.results.audio_listening_soal_no', 'Audio Listening Soal No.')) ?> <?= $idx + 1 ?></span>
                                        </div>
                                        <audio controls controlsList="nodownload" class="w-full sm:w-64 h-8 rounded-lg bg-slate-900">
                                            <source src="<?= htmlspecialchars($q['audio_url']) ?>" type="audio/mpeg">
                                        </audio>
                                    </div>
                                <?php endif; ?>

                                <!-- Pertanyaan (KaTeX Auto-rendered) -->
                                <div class="text-sm font-medium text-white leading-relaxed">
                                    <?= nl2br(htmlspecialchars($q['question_text'])) ?>
                                </div>

                                <!-- Gambar Pendukung Soal (Jika Ada) -->
                                <?php if (!empty($q['image_url'])): ?>
                                    <div class="pt-1">
                                        <div class="inline-block rounded-2xl overflow-hidden border border-white/15 bg-black/40 p-2 shadow-lg max-w-full">
                                            <img src="<?= htmlspecialchars($q['image_url']) ?>" 
                                                 alt="Gambar Pendukung Soal <?= $idx + 1 ?>" 
                                                 class="max-h-64 w-auto rounded-xl object-contain">
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($is_essay): ?>
                                    <!-- Review Jawaban Esai Siswa -->
                                    <div class="space-y-2">
                                        <span class="block text-xs font-bold text-purple-300 flex items-center gap-1.5"><i class="fa-solid fa-pen-fancy"></i> <?= htmlspecialchars(__t('exam.results.lembar_jawaban_uraian_anda', 'Lembar Jawaban Uraian Anda:')) ?></span>
                                        <div class="rounded-2xl border border-purple-500/20 bg-purple-950/20 p-4 text-xs sm:text-sm text-slate-100 whitespace-pre-wrap font-sans leading-relaxed">
                                            <?= !empty($student_choice) ? htmlspecialchars($student_choice) : '<em class="text-slate-500">' . htmlspecialchars(__t('exam.results.tidak_ada_jawaban', 'Tidak ada jawaban yang diisi.')) . '</em>' ?>
                                        </div>
                                    </div>

                                    <!-- Rubrik Pedoman Penilaian (Jika Ada) -->
                                    <?php if (!empty($q['explanation'])): ?>
                                        <div class="rounded-2xl border border-blue-500/20 bg-blue-500/10 p-3 text-xs text-blue-300">
                                            <strong class="font-bold text-white flex items-center gap-1.5 mb-0.5"><i class="fa-solid fa-clipboard-list text-blue-400"></i> <?= htmlspecialchars(__t('exam.results.rubrik_pedoman_penilaian_soal', 'Rubrik / Pedoman Penilaian Soal:')) ?></strong>
                                            <?= nl2br(htmlspecialchars($q['explanation'])) ?>
                                        </div>
                                    <?php endif; ?>

                                <?php elseif ($q_type === 'short_answer'): ?>
                                    <!-- Review Isian Singkat -->
                                    <div class="space-y-2.5 text-xs">
                                        <div class="p-3 rounded-2xl border border-white/10 bg-slate-950/60 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                            <div>
                                                <span class="text-slate-400 block mb-0.5"><?= htmlspecialchars(__t('exam.results.jawaban_anda', 'Jawaban Anda:')) ?></span>
                                                <strong class="<?= $is_correct ? 'text-emerald-400' : 'text-rose-400' ?> font-mono text-sm">
                                                    <?= !empty($student_choice) ? htmlspecialchars($student_choice) : '<em class="text-slate-500">' . htmlspecialchars(__t('exam.results.kosong_tidak_diisi', 'Kosong (Tidak diisi)')) . '</em>' ?>
                                                </strong>
                                            </div>
                                            <div class="sm:text-right">
                                                <span class="text-slate-400 block mb-0.5"><?= htmlspecialchars(__t('exam.results.kunci_jawaban_yang_diterima', 'Kunci Jawaban yang Diterima:')) ?></span>
                                                <strong class="text-emerald-400 font-mono text-xs">
                                                    <?= htmlspecialchars(str_replace('|', ' ' . __t('exam.results.atau', 'ATAU') . ' ', $q['correct_answer'])) ?>
                                                </strong>
                                            </div>
                                        </div>
                                    </div>

                                <?php elseif ($q_type === 'true_false'): ?>
                                    <!-- Review Benar / Salah -->
                                    <div class="grid grid-cols-2 gap-3 text-xs">
                                        <?php 
                                        $norm_student = strtoupper(trim((string)$student_choice));
                                        if ($norm_student === 'BENAR') $norm_student = 'B';
                                        if ($norm_student === 'SALAH') $norm_student = 'S';

                                        $norm_correct = strtoupper(trim((string)$q['correct_answer']));
                                        if ($norm_correct === 'BENAR') $norm_correct = 'B';
                                        if ($norm_correct === 'SALAH') $norm_correct = 'S';
                                        ?>
                                        <?php foreach (['B' => 'BENAR', 'S' => 'SALAH'] as $tf_key => $tf_label): ?>
                                            <?php 
                                                $is_this_key = ($tf_key === $norm_correct);
                                                $is_this_chosen = ($tf_key === $norm_student);
                                                $tf_style = 'border-white/5 bg-white/5 text-slate-400';
                                                if ($is_this_key) {
                                                    $tf_style = 'border-emerald-500/50 bg-emerald-500/15 text-emerald-200 font-bold';
                                                } elseif ($is_this_chosen && !$is_this_key) {
                                                    $tf_style = 'border-rose-500/50 bg-rose-500/15 text-rose-300 font-bold line-through';
                                                }
                                            ?>
                                            <div class="rounded-xl border p-3 flex items-center justify-between gap-2 <?= $tf_style ?>">
                                                <span class="flex items-center gap-2">
                                                    <i class="fa-solid <?= $tf_key === 'B' ? 'fa-check text-emerald-400' : 'fa-xmark text-rose-400' ?>"></i>
                                                    <span><?= $tf_label ?></span>
                                                </span>
                                                <?php if ($is_this_key): ?>
                                                    <span class="text-emerald-400 font-bold flex items-center gap-1 text-[11px]"><i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('exam.common.kunci', 'Kunci')) ?></span>
                                                <?php elseif ($is_this_chosen): ?>
                                                    <span class="text-rose-400 font-bold text-[11px]"><?= htmlspecialchars(__t('exam.common.pilihan_anda', 'Pilihan Anda')) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                <?php else: ?>
                                    <!-- Pilihan Jawaban PG & PG Kompleks (A - E) -->
                                    <?php 
                                    $options = [
                                        'A' => $q['option_a'],
                                        'B' => $q['option_b'],
                                        'C' => $q['option_c'],
                                        'D' => $q['option_d'],
                                    ];
                                    if (!empty($q['option_e'])) {
                                        $options['E'] = $q['option_e'];
                                    }

                                    $correct_keys = array_filter(array_map('trim', explode(',', strtoupper((string)$q['correct_answer']))));
                                    $student_keys = is_array($student_choice) ? $student_choice : array_filter(array_map('trim', explode(',', strtoupper((string)$student_choice))));
                                    ?>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                                        <?php foreach ($options as $opt_key => $opt_val): ?>
                                            <?php 
                                                $is_this_correct = in_array($opt_key, $correct_keys, true);
                                                $is_this_student = in_array($opt_key, $student_keys, true);

                                                $opt_style = 'border-white/5 bg-white/5 text-slate-400';
                                                if ($is_this_correct) {
                                                    $opt_style = 'border-emerald-500/50 bg-emerald-500/15 text-emerald-200 font-semibold';
                                                } elseif ($is_this_student && !$is_this_correct) {
                                                    $opt_style = 'border-rose-500/50 bg-rose-500/15 text-rose-300 line-through';
                                                }
                                            ?>
                                            <div class="rounded-xl border p-2.5 flex items-center gap-2 <?= $opt_style ?>">
                                                <span class="font-bold font-mono"><?= $opt_key ?>.</span>
                                                <span><?= htmlspecialchars($opt_val) ?></span>
                                                <?php if ($is_this_correct): ?>
                                                    <span class="ml-auto text-emerald-400 font-bold flex items-center gap-1"><i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('exam.common.kunci', 'Kunci')) ?></span>
                                                <?php elseif ($is_this_student): ?>
                                                    <span class="ml-auto text-rose-400 font-bold"><?= htmlspecialchars(__t('exam.common.pilihan_anda', 'Pilihan Anda')) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                    <!-- Pembahasan PG / Penjelasan -->
                                    <?php if (!empty($q['explanation'])): ?>
                                        <div class="rounded-2xl border border-blue-500/20 bg-blue-500/10 p-3 text-xs text-blue-300">
                                            <strong class="font-bold text-white flex items-center gap-1.5 mb-0.5"><i class="fa-solid fa-lightbulb text-amber-400"></i> <?= htmlspecialchars(__t('exam.results.pembahasan_penjelasan', 'Pembahasan / Penjelasan:')) ?></strong>
                                            <?= nl2br(htmlspecialchars($q['explanation'])) ?>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <div class="rounded-3xl border border-white/10 bg-slate-900/40 p-12 text-center">
                <i class="fa-regular fa-file-lines text-slate-500 text-4xl block mb-3"></i>
                <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('exam.results.belum_ada_riwayat_pengerjaan', 'Belum Ada Riwayat Pengerjaan')) ?></h3>
                <p class="text-sm text-slate-400 mt-1 max-w-md mx-auto">
                    <?= ($user_role === 'orang_tua') ? __t('exam.results.putra_putri_anda_belum_mengerjakan_modul', 'Putra/putri Anda belum mengerjakan modul ujian ini.') : __t('exam.results.ujian_atau_latihan_ini_belum_anda_kerjakan', 'Ujian atau latihan ini belum Anda kerjakan.') ?>
                </p>
                <?php if ($user_role === 'siswa'): ?>
                    <div class="mt-4">
                        <a href="exam_take.php?id=<?= $exam['id'] ?>" class="rounded-xl bg-blue-600 px-5 py-2.5 text-xs font-bold text-white hover:bg-blue-500 transition inline-flex items-center gap-1.5">
                            <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('exam.results.kerjakan_sekarang', 'Kerjakan Sekarang')) ?>
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- TAMPILAN GURU / ADMIN / STAF: TABS KONSOL & ANALISIS -->
    <?php if ($can_view_all): ?>
        <?php
            $active_tab = in_array($_GET['tab'] ?? '', ['scores', 'proctor', 'analysis'], true) ? $_GET['tab'] : 'scores';
            $fail_count = count($all_submissions) - $pass_count;
            
            // Hitung sesi pengawas
            $ongoing_sessions_cnt = 0;
            $locked_sessions_cnt = 0;
            $submitted_sessions_cnt = 0;
            $offline_sessions_cnt = 0;
            foreach ($live_sessions as $ls) {
                if ($ls['status'] === 'locked') $locked_sessions_cnt++;
                elseif (in_array($ls['status'], ['submitted', 'force_submitted'], true)) $submitted_sessions_cnt++;
                else {
                    $ongoing_sessions_cnt++;
                    $hb_diff = !empty($ls['last_heartbeat']) ? (time() - strtotime($ls['last_heartbeat'])) : 999;
                    if ($hb_diff > 45) $offline_sessions_cnt++;
                }
            }
        ?>

        <!-- NAVIGASI TAB MENU GURU & PENGAWAS -->
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 pb-4">
            <div class="flex items-center gap-2 overflow-x-auto">
                <button type="button" onclick="switchTeacherTab('scores')" id="tab-btn-scores"
                        class="teacher-tab-btn rounded-2xl px-4 py-2.5 text-xs font-bold transition inline-flex items-center gap-2 cursor-pointer <?= $active_tab === 'scores' ? 'bg-blue-600 text-white shadow-lg shadow-blue-500/25' : 'bg-white/5 text-slate-400 hover:bg-white/10 hover:text-white' ?>">
                    <i class="fa-solid fa-list-check"></i>
                    <span><?= htmlspecialchars(__t('exam.common.rekap_nilai_siswa', 'Rekap Nilai Siswa')) ?></span>
                    <span class="rounded-full bg-black/30 px-2 py-0.5 text-[10px] font-mono"><?= count($all_submissions) ?></span>
                </button>

                <button type="button" onclick="switchTeacherTab('proctor')" id="tab-btn-proctor"
                        class="teacher-tab-btn rounded-2xl px-4 py-2.5 text-xs font-bold transition inline-flex items-center gap-2 cursor-pointer <?= $active_tab === 'proctor' ? 'bg-blue-600 text-white shadow-lg shadow-blue-500/25' : 'bg-white/5 text-slate-400 hover:bg-white/10 hover:text-white' ?>">
                    <i class="fa-solid fa-desktop"></i>
                    <span><?= htmlspecialchars(__t('exam.results.konsol_pengawas_langsung', 'Konsol Pengawas Langsung')) ?></span>
                    <?php if ($locked_sessions_cnt > 0): ?>
                        <span class="rounded-full bg-rose-500 text-white px-2 py-0.5 text-[10px] font-black animate-pulse">
                            <?= $locked_sessions_cnt ?> <?= htmlspecialchars(__t('exam.common.terkunci', 'Terkunci')) ?>
                        </span>
                    <?php else: ?>
                        <span class="rounded-full bg-black/30 px-2 py-0.5 text-[10px] font-mono"><?= count($live_sessions) ?></span>
                    <?php endif; ?>
                </button>

                <button type="button" onclick="switchTeacherTab('analysis')" id="tab-btn-analysis"
                        class="teacher-tab-btn rounded-2xl px-4 py-2.5 text-xs font-bold transition inline-flex items-center gap-2 cursor-pointer <?= $active_tab === 'analysis' ? 'bg-blue-600 text-white shadow-lg shadow-blue-500/25' : 'bg-white/5 text-slate-400 hover:bg-white/10 hover:text-white' ?>">
                    <i class="fa-solid fa-chart-pie"></i>
                    <span><?= htmlspecialchars(__t('exam.results.analisis_butir_soal_psikometri', 'Analisis Butir Soal & Psikometri')) ?></span>
                    <span class="rounded-full bg-indigo-500/30 text-indigo-300 px-2 py-0.5 text-[10px] font-mono"><?= count($questions) ?> <?= htmlspecialchars(__t('exam.common.soal', 'Soal')) ?></span>
                </button>
            </div>

            <div class="text-xs text-slate-400 flex items-center gap-2">
                <span class="flex h-2 w-2 rounded-full bg-emerald-400 animate-ping"></span>
                <span><?= htmlspecialchars(__t('exam.results.standar_cbt_terpadu', 'Standar CBT Terpadu')) ?></span>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- TAB 1: REKAPITULASI NILAI SISWA -->
        <!-- ============================================================== -->
        <div id="tab-content-scores" class="teacher-tab-content space-y-6 <?= $active_tab === 'scores' ? '' : 'hidden' ?>">
            <!-- Summary Stats Grid -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold"><?= htmlspecialchars(__t('exam.results.total_peserta', 'Total Peserta')) ?></span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-white block mt-1">
                        <?= count($all_submissions) ?> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?>
                    </span>
                </div>

                <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold"><?= htmlspecialchars(__t('exam.results.rata_rata_nilai', 'Rata-Rata Nilai')) ?></span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-blue-400 block mt-1">
                        <?= number_format($avg_score, 1) ?>
                    </span>
                </div>

                <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold"><?= htmlspecialchars(__t('exam.common.nilai_tertinggi', 'Nilai Tertinggi')) ?></span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-emerald-400 block mt-1">
                        <?= number_format($highest_score, 0) ?>
                    </span>
                </div>

                <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold"><?= htmlspecialchars(__t('exam.results.tingkat_kelulusan', 'Tingkat Kelulusan')) ?></span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-purple-400 block mt-1">
                        <?= count($all_submissions) > 0 ? number_format(($pass_count / count($all_submissions)) * 100, 0) : 0 ?>%
                    </span>
                    <span class="text-[11px] text-slate-400 block mt-0.5"><?= $pass_count ?> <?= htmlspecialchars(__t('exam.results.siswa_lulus_kkm', 'Siswa Lulus KKM (')) ?><?= $exam['passing_grade'] ?>)</span>
                </div>
            </div>

            <?php if ($fail_count > 0 && !$is_ppdb_exam): ?>
                <!-- Smart Action Card: Terbitkan Tugas Remedial E-Learning Otomatis (Hanya Ujian Siswa Reguler) -->
                <div class="rounded-3xl border border-amber-500/30 bg-gradient-to-r from-amber-950/40 via-slate-900 to-slate-900 p-5 sm:p-6 shadow-xl flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                    <div class="flex items-start gap-3.5">
                        <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-400 text-xl border border-amber-500/30">
                            <i class="fa-solid fa-bolt-lightning"></i>
                        </span>
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/20 px-2.5 py-0.5 text-[10px] font-bold text-amber-300 border border-amber-500/30 uppercase tracking-wider">
                                    <i class="fa-solid fa-link"></i> <?= htmlspecialchars(__t('exam.results.smart_bridge_cbt_e_learning', 'Smart Bridge CBT → E-Learning')) ?>
                                </span>
                                <span class="text-xs text-rose-300 font-bold"><?= $fail_count ?> <?= htmlspecialchars(__t('exam.results.peserta_didik_di_bawah_kkm', 'Peserta Didik di Bawah KKM (')) ?><?= $exam['passing_grade'] ?>)</span>
                            </div>
                            <h4 class="text-base font-bold text-white mt-1"><?= htmlspecialchars(__t('exam.results.terbitkan_tugas_pengayaan_remedial', 'Terbitkan Tugas Pengayaan / Remedial Otomatis')) ?></h4>
                            <p class="text-xs text-slate-300 mt-0.5 max-w-2xl leading-relaxed">
                                <?= htmlspecialchars(__t('exam.results.hubungkan_hasil_evaluasi_ini_dengan_modul', 'Hubungkan hasil evaluasi ini dengan modul E-Learning secara instan. Sistem akan membuat entri tugas terstruktur, mengizinkan pengerjaan ulang, serta mengirimkan notifikasi WhatsApp kepada siswa dan orang tua.')) ?>
                            </p>
                        </div>
                    </div>
                    <button type="button" onclick="document.getElementById('remedialModal').classList.remove('hidden')" 
                            class="shrink-0 inline-flex items-center gap-2 rounded-2xl bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-400 hover:to-amber-500 text-slate-950 px-5 py-2.5 text-xs font-black shadow-lg shadow-amber-500/25 transition cursor-pointer">
                        <i class="fa-solid fa-wand-magic-sparkles"></i>
                        <span><?= htmlspecialchars(__t('exam.results.terbitkan_remedial', '⚡ Terbitkan Remedial (')) ?><?= $fail_count ?> <?= htmlspecialchars(__t('exam.results.siswa', 'Siswa)')) ?></span>
                    </button>
                </div>
            <?php endif; ?>

            <!-- Tabel Rekapitulasi Nilai Siswa / Calon Siswa PPDB -->
            <div class="rounded-3xl border border-white/10 bg-slate-900/80 overflow-hidden shadow-xl">
                <div class="p-5 border-b border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <?= $is_ppdb_exam ? '<i class="fa-solid fa-graduation-cap text-amber-400"></i> ' . htmlspecialchars(__t('exam.results.rekap_ppdb', 'Rekap Nilai Seleksi Calon Siswa Baru (PPDB Online)')) : '<i class="fa-solid fa-chart-simple text-blue-400"></i> ' . htmlspecialchars(__t('exam.results.daftar_nilai_peserta', 'Daftar Nilai Peserta Didik')) ?> (<?= count($all_submissions) ?>)
                    </h3>
                    <?php if (!empty($all_submissions)): ?>
                        <a href="exam_export.php?id=<?= $exam['id'] ?>" 
                           class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-3.5 py-1.5 text-xs font-bold text-white shadow-md shadow-emerald-500/20 transition">
                            <i class="fa-solid fa-file-arrow-down"></i> <?= htmlspecialchars(__t('exam.results.unduh_rekap_nilai_csv', 'Unduh Rekap Nilai (.CSV)')) ?>
                        </a>
                    <?php endif; ?>
                </div>

                <?php if (empty($all_submissions)): ?>
                    <div class="p-12 text-center text-sm text-slate-400">
                        <?= $is_ppdb_exam ? __t('exam.results.belum_ada_pendaftar_ppdb_yang', 'Belum ada pendaftar PPDB yang menyelesaikan ujian CBT seleksi ini.') : __t('exam.results.belum_ada_siswa_yang_menyelesaikan_modul', 'Belum ada siswa yang menyelesaikan modul ujian/latihan ini.') ?>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-300">
                            <?php if ($is_ppdb_exam): ?>
                                <!-- HEADER & BARIS KHUSUS UJIAN PPDB (TERISOLASI) -->
                                <thead class="bg-amber-500/10 text-xs uppercase tracking-wider text-amber-300 border-b border-amber-500/20">
                                    <tr>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.common.no', 'No')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.results.calon_siswa_baru', 'Calon Siswa Baru')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.results.peminatan_jalur', 'Peminatan / Jalur')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.common.jawaban_benar', 'Jawaban Benar')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.skor_cbt_ppdb', 'Skor CBT PPDB')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.skor_seleksi_gabungan', 'Skor Seleksi Gabungan')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.status_ppdb', 'Status PPDB')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.results.waktu_selesai', 'Waktu Selesai')) ?></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-white/5">
                                    <?php foreach ($all_submissions as $idx => $sub): ?>
                                        <tr class="hover:bg-white/5 transition">
                                            <td class="py-3.5 px-4 font-bold text-slate-400"><?= $idx + 1 ?></td>
                                            <td class="py-3.5 px-4 font-bold text-white">
                                                <?= htmlspecialchars($sub['student_name']) ?>
                                                <div class="text-[11px] font-mono text-emerald-400 font-normal">
                                                    <?= htmlspecialchars($sub['registration_no'] ?? '-') ?>
                                                </div>
                                            </td>
                                            <td class="py-3.5 px-4 text-xs text-slate-300">
                                                <span class="block font-semibold"><?= htmlspecialchars($sub['chosen_major'] ?? 'Umum') ?></span>
                                                <span class="text-[10px] text-amber-300 uppercase tracking-wider"><?= htmlspecialchars($sub['track_type'] ?? 'Reguler') ?></span>
                                            </td>
                                            <td class="py-3.5 px-4 text-center font-medium"><?= $sub['total_correct'] ?> / <?= $sub['total_questions'] ?></td>
                                            <td class="py-3.5 px-4 text-center font-mono font-black text-emerald-400 text-base">
                                                <?= number_format((float)$sub['score'], 1) ?>
                                            </td>
                                            <td class="py-3.5 px-4 text-center font-mono font-bold text-purple-300 text-sm">
                                                <?= !empty($sub['selection_score']) ? number_format((float)$sub['selection_score'], 1) : '-' ?>
                                            </td>
                                            <td class="py-3.5 px-4 text-center">
                                                <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-bold border border-emerald-500/30 bg-emerald-500/10 text-emerald-300">
                                                    <i class="fa-solid fa-circle-check text-emerald-400 text-xs"></i> <?= htmlspecialchars(__t('exam.results.diverifikasi', 'Diverifikasi')) ?>
                                                </span>
                                            </td>
                                            <td class="py-3.5 px-4 text-xs text-slate-400">
                                                <?= !empty($sub['submitted_at']) ? date('d M Y, H:i', strtotime($sub['submitted_at'])) : '-' ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            <?php else: ?>
                                <!-- HEADER & BARIS UJIAN SISWA SEKOLAH REGULER -->
                                <thead class="bg-white/5 text-xs uppercase tracking-wider text-slate-400 border-b border-white/10">
                                    <tr>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.common.no', 'No')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.common.nama_siswa', 'Nama Siswa')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.results.email', 'Email')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.common.jawaban_benar', 'Jawaban Benar')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.skor_nilai', 'Skor Nilai')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.common.status_kkm', 'Status KKM')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.integritas_proctoring', 'Integritas Proctoring')) ?></th>
                                        <?php if ($has_essay_questions): ?>
                                            <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.koreksi_esai', 'Koreksi Esai')) ?></th>
                                        <?php endif; ?>
                                        <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.aksi_remedial', 'Aksi Remedial')) ?></th>
                                        <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.results.waktu_pengumpulan', 'Waktu Pengumpulan')) ?></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-white/5">
                                    <?php foreach ($all_submissions as $idx => $sub): ?>
                                        <?php 
                                            $score_num = (float) $sub['score'];
                                            $pass = ($score_num >= $exam['passing_grade']);
                                            $is_remed = !empty($sub['is_remedial']) && (int)$sub['is_remedial'] === 1;
                                            $granted = !empty($sub['remedial_granted']) && (int)$sub['remedial_granted'] === 1;
                                            $essay_done = !empty($sub['essay_graded']) && (int)$sub['essay_graded'] === 1;
                                            $v_cnt = (int)($sub['violation_count'] ?? 0);
                                            $is_lock = !empty($sub['is_locked']) && (int)$sub['is_locked'] === 1;
                                        ?>
                                        <tr class="hover:bg-white/5 transition">
                                            <td class="py-3.5 px-4 font-bold text-slate-400"><?= $idx + 1 ?></td>
                                            <td class="py-3.5 px-4 font-bold text-white">
                                                <?= htmlspecialchars($sub['student_name']) ?>
                                                <?php if ($is_remed): ?>
                                                    <span class="inline-flex items-center rounded-md bg-purple-500/20 text-purple-300 border border-purple-500/30 px-1.5 py-0.2 text-[10px] font-bold ml-1">
                                                        <?= htmlspecialchars(__t('exam.results.remedial_2', 'Remedial')) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="py-3.5 px-4 text-xs text-slate-400"><?= htmlspecialchars($sub['student_email']) ?></td>
                                            <td class="py-3.5 px-4 text-center font-medium"><?= $sub['total_correct'] ?> / <?= $sub['total_questions'] ?></td>
                                            <td class="py-3.5 px-4 text-center">
                                                <div class="flex flex-col items-center">
                                                    <span class="text-base font-black <?= $pass ? 'text-emerald-400' : 'text-rose-400' ?>">
                                                        <?= number_format($score_num, 0) ?>
                                                    </span>
                                                    <?php if ($is_remed && $sub['previous_score'] !== null): ?>
                                                        <span class="text-[10px] text-slate-500 line-through">
                                                            <?= htmlspecialchars(__t('exam.results.semula', 'Semula:')) ?> <?= number_format($sub['previous_score'], 0) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="py-3.5 px-4 text-center">
                                                <span class="inline-flex items-center gap-1 rounded-lg px-2.5 py-1 text-xs font-bold border <?= $pass ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
                                                    <?= $pass ? '<i class="fa-solid fa-circle-check text-emerald-400"></i> Lulus' : '<i class="fa-solid fa-triangle-exclamation text-rose-400"></i> Remedial' ?>
                                                </span>
                                            </td>
                                            <td class="py-3.5 px-4 text-center whitespace-nowrap">
                                                <?php if ($is_lock || $v_cnt >= 3): ?>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/20 text-rose-300 border border-rose-500/30 px-2 py-0.5 text-[11px] font-bold">
                                                        <i class="fa-solid fa-lock text-rose-400"></i> <?= htmlspecialchars(__t('exam.results.terkunci', 'Terkunci (')) ?><?= $v_cnt ?><?= htmlspecialchars(__t('exam.results.x', 'x)')) ?>
                                                    </span>
                                                <?php elseif ($v_cnt > 0): ?>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 px-2 py-0.5 text-[11px] font-bold">
                                                        <i class="fa-solid fa-triangle-exclamation text-amber-400"></i> <?= $v_cnt ?><?= htmlspecialchars(__t('exam.results.x_warning', 'x Warning')) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 px-2 py-0.5 text-[11px] font-bold">
                                                        <i class="fa-solid fa-shield-check text-emerald-400"></i> <?= htmlspecialchars(__t('exam.results.bersih', 'Bersih')) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <?php if ($has_essay_questions): ?>
                                                <td class="py-3.5 px-4 text-center">
                                                    <button type="button" 
                                                            onclick="openEssayGradingModal(<?= htmlspecialchars(json_encode([
                                                                'id' => (int)$sub['id'],
                                                                'student_name' => $sub['student_name'],
                                                                'answers' => json_decode($sub['answers'] ?? '{}', true),
                                                                'essay_scores' => json_decode($sub['essay_scores'] ?? '{}', true),
                                                                'score' => (float)$sub['score']
                                                            ])) ?>)"
                                                            class="inline-flex items-center gap-1.5 rounded-xl <?= $essay_done ? 'border border-purple-500/30 bg-purple-500/10 text-purple-300 hover:bg-purple-500/20' : 'bg-purple-600 hover:bg-purple-500 text-white shadow-md shadow-purple-500/20 font-bold' ?> px-3 py-1.5 text-xs transition cursor-pointer">
                                                        <i class="fa-solid <?= $essay_done ? 'fa-check' : 'fa-pen-to-square' ?>"></i>
                                                        <span><?= $essay_done ? __t('exam.results.edit_nilai', 'Edit Nilai') : 'Koreksi Esai' ?></span>
                                                    </button>
                                                </td>
                                            <?php endif; ?>
                                            <td class="py-3.5 px-4 text-center">
                                                <?php if ($granted): ?>
                                                    <div class="flex items-center justify-center gap-1.5">
                                                        <span class="inline-flex items-center gap-1 rounded-lg border border-amber-500/40 bg-amber-500/20 px-2 py-1 text-[11px] font-bold text-amber-300">
                                                            <i class="fa-solid fa-arrows-rotate fa-spin mr-1"></i> <?= htmlspecialchars(__t('exam.results.menunggu_ujian', 'Menunggu Ujian')) ?>
                                                        </span>
                                                        <form method="POST" action="exam_results.php?id=<?= $exam_id ?>" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('exam.results.batalkan_izin_remedial_untuk_siswa_ini', 'Batalkan izin remedial untuk siswa ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="revoke_remedial">
                                                            <input type="hidden" name="sub_id" value="<?= $sub['id'] ?>">
                                                            <button type="submit" 
                                                                title="<?= htmlspecialchars(__t('exam.results.batalkan_izin', 'Batalkan Izin'), ENT_QUOTES, 'UTF-8') ?>" 
                                                                class="rounded-lg bg-white/5 hover:bg-rose-500/20 hover:text-rose-300 px-2 py-1 text-xs text-slate-400 transition cursor-pointer">
                                                                <i class="fa-solid fa-xmark"></i>
                                                            </button>
                                                        </form>
                                                    </div>
                                                <?php else: ?>
                                                    <?php if (!$pass): ?>
                                                        <form method="POST" action="exam_results.php?id=<?= $exam_id ?>" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('exam.results.konfirmasi_izin_remedial', ['name' => $sub['student_name']], 'Berikan izin remedial untuk siswa :name?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="grant_remedial">
                                                            <input type="hidden" name="sub_id" value="<?= $sub['id'] ?>">
                                                            <button type="submit" 
                                                                class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600/80 hover:bg-blue-600 px-3 py-1.5 text-xs font-bold text-white transition shadow-sm cursor-pointer">
                                                                <i class="fa-solid fa-arrows-rotate"></i> <?= htmlspecialchars(__t('exam.common.izinkan_remedial', 'Izinkan Remedial')) ?>
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="text-xs text-slate-500 font-medium">-</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="py-3.5 px-4 text-xs text-slate-400">
                                                <?= date('d M Y, H:i', strtotime($sub['submitted_at'])) ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            <?php endif; ?>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- TAB 2: KONSOL PENGAWAS LANGSUNG (LIVE PROCTORING CONSOLE) -->
        <!-- ============================================================== -->
        <div id="tab-content-proctor" class="teacher-tab-content space-y-6 <?= $active_tab === 'proctor' ? '' : 'hidden' ?>">
            <!-- Proctor Overview Cards -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                <div class="rounded-3xl border border-emerald-500/20 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-emerald-400 font-semibold flex items-center gap-1.5">
                        <span class="flex h-2 w-2 rounded-full bg-emerald-400 animate-pulse"></span> <?= htmlspecialchars(__t('exam.results.sesi_sedang_berjalan', 'Sesi Sedang Berjalan')) ?>
                    </span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-white block mt-1">
                        <?= $ongoing_sessions_cnt ?> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?>
                    </span>
                    <span class="text-[11px] text-slate-400 block mt-0.5"><?= htmlspecialchars(__t('exam.results.aktif_mengerjakan_soal_di_layar', 'Aktif mengerjakan soal di layar')) ?></span>
                </div>

                <div class="rounded-3xl border border-rose-500/20 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-rose-400 font-semibold flex items-center gap-1.5">
                        <i class="fa-solid fa-lock text-xs"></i> <?= htmlspecialchars(__t('exam.results.terkunci_lockdown', 'Terkunci (Lockdown)')) ?>
                    </span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-rose-300 block mt-1">
                        <?= $locked_sessions_cnt ?> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?>
                    </span>
                    <span class="text-[11px] text-slate-400 block mt-0.5"><?= htmlspecialchars(__t('exam.results.perlu_intervensi_buka_kunci_guru', 'Perlu intervensi buka kunci guru')) ?></span>
                </div>

                <div class="rounded-3xl border border-blue-500/20 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-blue-400 font-semibold flex items-center gap-1.5">
                        <i class="fa-solid fa-circle-check text-xs"></i> <?= htmlspecialchars(__t('exam.results.selesai_terkirim', 'Selesai / Terkirim')) ?>
                    </span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-blue-300 block mt-1">
                        <?= $submitted_sessions_cnt ?> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?>
                    </span>
                    <span class="text-[11px] text-slate-400 block mt-0.5"><?= htmlspecialchars(__t('exam.results.lembar_jawaban_masuk_database', 'Lembar jawaban masuk database')) ?></span>
                </div>

                <div class="rounded-3xl border border-amber-500/20 bg-slate-900/60 p-5 shadow-lg">
                    <span class="text-xs uppercase tracking-wider text-amber-400 font-semibold flex items-center gap-1.5">
                        <i class="fa-solid fa-wifi text-xs"></i> <?= htmlspecialchars(__t('exam.results.gangguan_offline', 'Gangguan / Offline')) ?>
                    </span>
                    <span class="text-2xl sm:text-3xl font-extrabold text-amber-300 block mt-1">
                        <?= $offline_sessions_cnt ?> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?>
                    </span>
                    <span class="text-[11px] text-slate-400 block mt-0.5"><?= htmlspecialchars(__t('exam.results.detak_45_dtk_tanpa_koneksi', 'Detak > 45 dtk tanpa koneksi')) ?></span>
                </div>
            </div>

            <?php if (!$is_authorized_proctor): ?>
                <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-3.5 text-xs text-amber-300 flex items-center gap-2.5 shadow-md">
                    <i class="fa-solid fa-eye text-amber-400 text-base shrink-0"></i>
                    <div>
                        <strong class="font-bold text-white block"><?= htmlspecialchars(__t('exam.results.mode_pratinjau_pengawas_read_only', 'Mode Pratinjau Pengawas (Read-Only)')) ?></strong>
                        <span><?= htmlspecialchars(__t('exam.results.anda_melihat_konsol_ini_sebagai_dewan', 'Anda melihat konsol ini sebagai dewan guru/staf umum. Tindakan kontrol pengawas (Buka Kunci, Reset Sesi, Rilis Token, Paksa Selesai) hanya dapat dilakukan oleh Pengawas Ruang resmi yang terdaftar dalam SK Penugasan atau Administrator.')) ?></span>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Token Rilis Ujian Ruangan -->
            <?php $curr_token = !empty($exam['token']) ? $exam['token'] : '-'; ?>
            <div class="rounded-3xl border border-purple-500/30 bg-gradient-to-r from-purple-950/40 via-slate-900 to-slate-900 p-5 shadow-xl flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                <div class="flex items-start sm:items-center gap-3.5">
                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-purple-500/20 text-purple-400 text-xl border border-purple-500/30">
                        <i class="fa-solid fa-key"></i>
                    </div>
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="rounded-full bg-purple-500/20 px-2.5 py-0.5 text-[10px] font-bold text-purple-300 border border-purple-500/30 uppercase tracking-wider">
                                <?= htmlspecialchars(__t('exam.results.token_ruang_cbt_aktif', 'Token Ruang CBT Aktif')) ?>
                            </span>
                            <?php if (!empty($exam['is_ppdb'])): ?>
                                <span class="rounded-full bg-amber-500/20 px-2.5 py-0.5 text-[10px] font-bold text-amber-300 border border-amber-500/30 uppercase tracking-wider">
                                    <i class="fa-solid fa-graduation-cap mr-1"></i> <?= htmlspecialchars(__t('exam.results.terhubung_seleksi_ppdb_online', 'Terhubung Seleksi PPDB Online')) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <h4 class="text-base font-bold text-white mt-1"><?= htmlspecialchars(__t('exam.results.kode_akses_peserta_ruangan', 'Kode Akses Peserta Ruangan')) ?></h4>
                        <p class="text-xs text-slate-400 mt-0.5">
                            <?= htmlspecialchars(__t('exam.results.tuliskan_kode_ini_di_papan_tulis_kelas', 'Tuliskan kode ini di papan tulis kelas untuk peserta yang masuk melalui portal stasiun')) ?> <strong class="text-blue-400"><?= htmlspecialchars(__t('exam.results.cbt_php', 'cbt.php')) ?></strong>.
                        </p>
                    </div>
                </div>
                <div class="flex items-center gap-3 w-full sm:w-auto justify-between sm:justify-end">
                    <div class="flex items-center gap-2 bg-slate-950/90 border border-purple-500/40 rounded-2xl px-4 py-2 shadow-inner">
                        <span class="text-xs text-slate-400 font-bold uppercase tracking-wider"><?= htmlspecialchars(__t('exam.results.token', 'TOKEN:')) ?></span>
                        <span class="text-2xl font-black font-mono tracking-widest text-emerald-400"><?= htmlspecialchars($curr_token) ?></span>
                    </div>
                    <?php if ($is_authorized_proctor): ?>
                        <form method="POST" action="exam_results.php?id=<?= $exam_id ?>&tab=proctor">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="release_token">
                            <button type="submit" class="rounded-2xl bg-purple-600 hover:bg-purple-500 text-white font-bold px-3.5 py-2.5 text-xs shadow-lg shadow-purple-500/20 transition cursor-pointer inline-flex items-center gap-1.5" title="<?= htmlspecialchars(__t('exam.results.generate_rilis_token_baru', 'Generate & Rilis Token Baru'), ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid fa-arrows-rotate"></i>
                                <span><?= htmlspecialchars(__t('exam.results.rilis_baru', 'Rilis Baru')) ?></span>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Header Kontrol Pengawas & Auto Refresh -->
            <div class="rounded-3xl border border-white/10 bg-slate-900/80 p-5 shadow-xl flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-shield-halved text-emerald-400"></i> <?= htmlspecialchars(__t('exam.results.pemantauan_real_time_ruang_ujian', 'Pemantauan Real-Time Ruang Ujian')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5">
                        <?= htmlspecialchars(__t('exam.results.pantau_aktivitas_siswa_progress_jawaban', 'Pantau aktivitas siswa, progress jawaban tersimpan, sisa waktu, detak heartbeat, dan lakukan tindakan pemulihan jika terjadi gangguan perangkat.')) ?>
                    </p>
                </div>
                <div class="flex items-center gap-2.5 shrink-0">
                    <button type="button" onclick="location.reload()" 
                            class="inline-flex items-center gap-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 px-3.5 py-2 text-xs font-bold text-white transition cursor-pointer">
                        <i class="fa-solid fa-arrows-rotate"></i> <?= htmlspecialchars(__t('exam.results.refresh_manual', 'Refresh Manual')) ?>
                    </button>
                    <button type="button" id="autoRefreshBtn" onclick="toggleAutoRefresh()" 
                            class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600/30 hover:bg-blue-600/50 border border-blue-500/30 px-3.5 py-2 text-xs font-bold text-blue-300 transition cursor-pointer">
                        <span class="flex h-2 w-2 rounded-full bg-blue-400 animate-pulse"></span>
                        <span id="autoRefreshText"><?= htmlspecialchars(__t('exam.results.auto_refresh_15s', 'Auto-Refresh (15s)')) ?></span>
                    </button>
                </div>
            </div>

            <!-- Tabel Pemantauan Sesi Siswa Langsung -->
            <div class="rounded-3xl border border-white/10 bg-slate-900/80 overflow-hidden shadow-xl">
                <?php if (empty($live_sessions)): ?>
                    <div class="p-12 text-center text-sm text-slate-400">
                        <i class="fa-solid fa-users-slash text-3xl text-slate-600 block mb-2"></i>
                        <?= htmlspecialchars(__t('exam.results.belum_ada_sesi_siswa_yang_memulai', 'Belum ada sesi siswa yang memulai pengerjaan modul ujian ini.')) ?>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm text-slate-300">
                            <thead class="bg-white/5 text-xs uppercase tracking-wider text-slate-400 border-b border-white/10">
                                <tr>
                                    <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.common.no', 'No')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold"><?= htmlspecialchars(__t('exam.results.peserta_didik', 'Peserta Didik')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.status_sesi', 'Status Sesi')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.progres_terjawab', 'Progres Terjawab')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.sisa_waktu', 'Sisa Waktu')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.integritas_pelanggaran', 'Integritas / Pelanggaran')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.detak_jantung_heartbeat', 'Detak Jantung (Heartbeat)')) ?></th>
                                    <th class="py-3.5 px-4 font-semibold text-center"><?= htmlspecialchars(__t('exam.results.aksi_pengawas', 'Aksi Pengawas')) ?></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-white/5">
                                <?php foreach ($live_sessions as $s_idx => $sess): ?>
                                    <?php
                                        $s_status = $sess['status'];
                                        $ans_arr = json_decode($sess['current_answers'] ?? '{}', true) ?: [];
                                        $dbt_arr = json_decode($sess['current_doubts'] ?? '[]', true) ?: [];
                                        $answered_cnt = count($ans_arr);
                                        $doubt_cnt = count($dbt_arr);
                                        $total_q_cnt = count($questions);
                                        $v_count = (int)($sess['violation_count'] ?? 0);

                                        // Hitung sisa waktu server
                                        $end_ts = !empty($sess['end_time']) ? strtotime($sess['end_time']) : 0;
                                        $now_ts = time();
                                        $rem_sec = max(0, $end_ts - $now_ts);
                                        $rem_min = floor($rem_sec / 60);
                                        $rem_sec_sub = $rem_sec % 60;

                                        // Status heartbeat
                                        $last_hb_ts = !empty($sess['last_heartbeat']) ? strtotime($sess['last_heartbeat']) : 0;
                                        $hb_diff = $last_hb_ts > 0 ? ($now_ts - $last_hb_ts) : 999;
                                        $is_online = ($hb_diff <= 45 && in_array($s_status, ['ongoing', 'locked'], true));
                                    ?>
                                    <tr class="hover:bg-white/5 transition">
                                        <td class="py-3.5 px-4 font-bold text-slate-400"><?= $s_idx + 1 ?></td>
                                        <td class="py-3.5 px-4">
                                            <div class="font-bold text-white"><?= htmlspecialchars($sess['student_name']) ?></div>
                                            <div class="text-[11px] text-slate-400 flex items-center gap-2 mt-0.5">
                                                <span><?= htmlspecialchars($sess['class_name'] ?? __t('exam.results.kelas', 'Kelas -')) ?></span>
                                                <span>&bull;</span>
                                                <span class="font-mono text-slate-500"><?= htmlspecialchars($sess['student_email']) ?></span>
                                            </div>
                                        </td>
                                        <td class="py-3.5 px-4 text-center">
                                            <?php if ($s_status === 'locked'): ?>
                                                <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-500/20 text-rose-300 border border-rose-500/30 px-3 py-1 text-xs font-bold animate-pulse">
                                                    <i class="fa-solid fa-lock"></i> <?= htmlspecialchars(__t('exam.common.terkunci', 'Terkunci')) ?>
                                                </span>
                                            <?php elseif ($s_status === 'submitted'): ?>
                                                <span class="inline-flex items-center gap-1.5 rounded-full bg-blue-500/20 text-blue-300 border border-blue-500/30 px-3 py-1 text-xs font-bold">
                                                    <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('exam.common.selesai', 'Selesai')) ?>
                                                </span>
                                            <?php elseif ($s_status === 'force_submitted'): ?>
                                                <span class="inline-flex items-center gap-1.5 rounded-full bg-purple-500/20 text-purple-300 border border-purple-500/30 px-3 py-1 text-xs font-bold">
                                                    <i class="fa-solid fa-inbox"></i> <?= htmlspecialchars(__t('exam.results.paksa_selesai', 'Paksa Selesai')) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 px-3 py-1 text-xs font-bold">
                                                    <span class="flex h-1.5 w-1.5 rounded-full bg-emerald-400 animate-ping"></span> <?= htmlspecialchars(__t('exam.results.mengerjakan', 'Mengerjakan')) ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="py-3.5 px-4 text-center">
                                            <div class="flex flex-col items-center">
                                                <span class="font-mono font-bold text-white text-xs">
                                                    <?= $answered_cnt ?> / <?= $total_q_cnt ?>
                                                </span>
                                                <div class="w-20 bg-slate-800 h-1.5 rounded-full mt-1 overflow-hidden">
                                                    <div class="h-full bg-blue-500" style="width: <?= $total_q_cnt > 0 ? round(($answered_cnt / $total_q_cnt) * 100) : 0 ?>%"></div>
                                                </div>
                                                <?php if ($doubt_cnt > 0): ?>
                                                    <span class="text-[10px] text-amber-400 mt-0.5"><i class="fa-regular fa-flag"></i> <?= $doubt_cnt ?> <?= htmlspecialchars(__t('exam.common.ragu', 'Ragu')) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="py-3.5 px-4 text-center font-mono text-xs">
                                            <?php if (in_array($s_status, ['submitted', 'force_submitted'], true)): ?>
                                                <span class="text-slate-500">-</span>
                                            <?php elseif ($rem_sec <= 0): ?>
                                                <span class="text-rose-400 font-bold"><?= htmlspecialchars(__t('exam.results.waktu_habis', 'Waktu Habis')) ?></span>
                                            <?php else: ?>
                                                <span class="text-emerald-400 font-bold"><?= sprintf('%02d:%02d', $rem_min, $rem_sec_sub) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="py-3.5 px-4 text-center">
                                            <div class="flex flex-col items-center">
                                                <?php if ($v_count > 0): ?>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/20 text-rose-300 border border-rose-500/30 px-2 py-0.5 text-[10px] font-bold">
                                                        <i class="fa-solid fa-triangle-exclamation"></i> <?= $v_count ?><?= htmlspecialchars(__t('exam.results.x_pindah_tab', 'x Pindah Tab')) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 px-2 py-0.5 text-[10px] font-bold">
                                                        <i class="fa-solid fa-shield-check"></i> <?= htmlspecialchars(__t('exam.results.patuh_0x', 'Patuh (0x)')) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <span class="text-[10px] text-slate-500 font-mono mt-0.5"><?= htmlspecialchars(__t('exam.results.ip', 'IP:')) ?> <?= htmlspecialchars($sess['ip_address'] ?? '127.0.0.1') ?></span>
                                            </div>
                                        </td>
                                        <td class="py-3.5 px-4 text-center">
                                            <?php if ($is_online): ?>
                                                <span class="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-400">
                                                    <span class="flex h-2 w-2 rounded-full bg-emerald-400"></span> <?= $hb_diff ?><?= htmlspecialchars(__t('exam.results.s_lalu', 's lalu')) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="inline-flex items-center gap-1 text-[11px] font-bold text-slate-500">
                                                    <i class="fa-solid fa-circle text-[8px] text-slate-600"></i> <?= $last_hb_ts > 0 ? round($hb_diff) . 's lalu' : 'Offline' ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="py-3.5 px-4 text-center whitespace-nowrap">
                                            <?php if ($is_authorized_proctor): ?>
                                                <div class="flex items-center justify-center gap-1.5">
                                                    <?php if ($s_status === 'locked'): ?>
                                                        <!-- Buka Kunci Siswa -->
                                                        <form method="POST" action="exam_results.php?id=<?= $exam_id ?>&tab=proctor" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('exam.results.konfirmasi_buka_kunci', ['name' => $sess['student_name']], 'Buka kunci ujian untuk siswa :name?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="proctor_unlock">
                                                            <input type="hidden" name="student_id" value="<?= $sess['student_id'] ?>">
                                                            <button type="submit" 
                                                                    class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-2.5 py-1.5 text-xs font-bold text-white transition shadow-sm cursor-pointer inline-flex items-center gap-1">
                                                                <i class="fa-solid fa-lock-open"></i> <?= htmlspecialchars(__t('exam.results.buka_kunci', 'Buka Kunci')) ?>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <?php if ($s_status === 'ongoing'): ?>
                                                        <!-- Paksa Kumpulkan -->
                                                        <form method="POST" action="exam_results.php?id=<?= $exam_id ?>&tab=proctor" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('exam.results.konfirmasi_paksa_kumpul', ['name' => $sess['student_name']], 'Paksa pengumpulan lembar ujian untuk siswa :name sekarang?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="proctor_force_submit">
                                                            <input type="hidden" name="student_id" value="<?= $sess['student_id'] ?>">
                                                            <button type="submit" 
                                                                    title="<?= htmlspecialchars(__t('exam.results.paksa_kumpulkan_lembar_jawaban', 'Paksa Kumpulkan Lembar Jawaban'), ENT_QUOTES, 'UTF-8') ?>"
                                                                    class="rounded-xl bg-amber-600/80 hover:bg-amber-600 px-2.5 py-1.5 text-xs font-bold text-white transition shadow-sm cursor-pointer inline-flex items-center gap-1">
                                                                <i class="fa-solid fa-inbox"></i> <?= htmlspecialchars(__t('exam.common.kumpulkan', 'Kumpulkan')) ?>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <!-- Reset Sesi Ujian (Crash PC / Error) -->
                                                    <form method="POST" action="exam_results.php?id=<?= $exam_id ?>&tab=proctor" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('exam.results.konfirmasi_reset_sesi', ['name' => $sess['student_name']], 'PERINGATAN: Reset sesi akan menghapus riwayat jawaban dan memberikan waktu ujian baru dari awal untuk siswa :name. Lanjutkan?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="proctor_reset">
                                                        <input type="hidden" name="student_id" value="<?= $sess['student_id'] ?>">
                                                        <button type="submit" 
                                                                title="<?= htmlspecialchars(__t('exam.results.reset_sesi_pc_crash_ganti_komputer', 'Reset Sesi (PC Crash / Ganti Komputer)'), ENT_QUOTES, 'UTF-8') ?>"
                                                                class="rounded-xl bg-white/5 hover:bg-rose-500/20 hover:text-rose-300 border border-white/5 px-2.5 py-1.5 text-xs font-bold text-slate-400 transition cursor-pointer inline-flex items-center gap-1">
                                                            <i class="fa-solid fa-arrows-rotate"></i> <?= htmlspecialchars(__t('exam.results.reset_sesi', 'Reset Sesi')) ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-xs text-slate-500 italic"><i class="fa-solid fa-lock text-[10px] mr-1"></i><?= htmlspecialchars(__t('exam.results.hanya_pengawas_sk', 'Hanya Pengawas SK')) ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- TAB 3: ANALISIS BUTIR SOAL & PSIKOMETRI STANDAR KEMENDIKBUD -->
        <!-- ============================================================== -->
        <div id="tab-content-analysis" class="teacher-tab-content space-y-6 <?= $active_tab === 'analysis' ? '' : 'hidden' ?>">
            <div class="rounded-3xl border border-white/10 bg-slate-900/80 p-5 shadow-xl flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-square-poll-vertical text-indigo-400"></i> <?= htmlspecialchars(__t('exam.results.psikometri_analisis_butir_soal_klasik', 'Psikometri & Analisis Butir Soal (Klasik / Kelompok 27%)')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5">
                        <?= htmlspecialchars(__t('exam.results.menghitung_indeks_kesukaran_p_daya', 'Menghitung Indeks Kesukaran (\\(P\\)), Daya Pembeda (\\(D\\)) perbandingan Kelompok Atas vs Kelompok Bawah (27%), efektivitas pengecoh (distraktor), dan rekomendasi tindak lanjut pedagogis.')) ?>
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-xs px-3 py-1.5 rounded-xl bg-indigo-500/10 border border-indigo-500/30 text-indigo-300 font-bold">
                        <i class="fa-solid fa-database mr-1"></i> <?= htmlspecialchars(__t('exam.results.data', 'Data:')) ?> <?= count($all_submissions) ?> <?= htmlspecialchars(__t('exam.results.lembar_jawaban', 'Lembar Jawaban')) ?>
                    </span>
                </div>
            </div>

            <?php if (empty($all_submissions)): ?>
                <div class="rounded-3xl border border-white/10 bg-slate-900/40 p-12 text-center text-slate-400 text-sm">
                    <i class="fa-solid fa-chart-line text-slate-600 text-3xl block mb-2"></i>
                    <?= htmlspecialchars(__t('exam.results.belum_ada_siswa_yang_menyelesaikan_ujian', 'Belum ada siswa yang menyelesaikan ujian ini. Analisis psikometri butir soal akan dikalkulasi otomatis begitu siswa mulai mengumpulkan lembar jawaban.')) ?>
                </div>
            <?php else: ?>
                <?php
                    // Pengelompokan Kelompok Atas (Upper 27%) dan Kelompok Bawah (Lower 27%)
                    $total_sub_count = count($all_submissions);
                    $n_27 = max(1, (int)round($total_sub_count * 0.27));

                    $sorted_subs = $all_submissions;
                    usort($sorted_subs, fn($a, $b) => (float)$b['score'] <=> (float)$a['score']);

                    $upper_cohort = array_slice($sorted_subs, 0, $n_27);
                    $lower_cohort = array_slice($sorted_subs, -$n_27);
                ?>

                <div class="space-y-4">
                    <?php 
                    foreach ($questions as $q_idx => $q): 
                        $qid = (int)$q['id'];
                        $qtype = $q['question_type'] ?? 'multiple_choice';
                        $correct_key = strtoupper(trim((string)($q['correct_answer'] ?? '')));
                        $max_pts = !empty($q['max_score']) ? (float)$q['max_score'] : 10;
                        
                        $count_opts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'E' => 0];
                        $count_upper_opts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'E' => 0];
                        $count_lower_opts = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'E' => 0];
                        $correct_count = 0;
                        $upper_correct = 0;
                        $lower_correct = 0;
                        $essay_total_points = 0;
                        $essay_graded_count = 0;

                        // Perhitungan populasi total
                        foreach ($all_submissions as $sub_item) {
                            $ans_map = json_decode($sub_item['answers'] ?? '{}', true);
                            $essay_map = json_decode($sub_item['essay_scores'] ?? '{}', true);

                            if ($qtype === 'multiple_choice') {
                                $ch = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                                if (isset($count_opts[$ch])) $count_opts[$ch]++;
                                if ($ch === $correct_key) $correct_count++;
                            } elseif ($qtype === 'true_false') {
                                $u_ans = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                                if ($u_ans === 'BENAR') $u_ans = 'B';
                                if ($u_ans === 'SALAH') $u_ans = 'S';
                                $c_key = ($correct_key === 'BENAR' || $correct_key === 'B') ? 'B' : 'S';
                                if ($u_ans === $c_key) $correct_count++;
                            } elseif ($qtype === 'multiple_choice_complex') {
                                $user_parts = is_array($ans_map[$qid] ?? '') ? $ans_map[$qid] : explode(',', (string)($ans_map[$qid] ?? ''));
                                $user_parts = array_filter(array_map('trim', array_map('strtoupper', $user_parts)));
                                sort($user_parts);
                                $c_parts = array_filter(array_map('trim', array_map('strtoupper', explode(',', $correct_key))));
                                sort($c_parts);
                                if (implode(',', $user_parts) === implode(',', $c_parts) && !empty($user_parts)) {
                                    $correct_count++;
                                }
                            } elseif ($qtype === 'matching') {
                                $s_pairs = is_array($ans_map[$qid] ?? null) ? $ans_map[$qid] : json_decode($ans_map[$qid] ?? '[]', true);
                                $k_pairs = json_decode($q['correct_answer'] ?? '[]', true);
                                if (!empty($s_pairs) && json_encode($s_pairs) === json_encode($k_pairs)) {
                                    $correct_count++;
                                }
                            } elseif ($qtype === 'short_answer') {
                                $u_ans = trim((string)($ans_map[$qid] ?? ''));
                                $valid_options = array_map(fn($v) => strtolower(trim((string)$v)), explode('|', (string)$q['correct_answer']));
                                if ($u_ans !== '' && in_array(strtolower($u_ans), $valid_options, true)) {
                                    $correct_count++;
                                }
                            } else {
                                if (isset($essay_map[$qid])) {
                                    $essay_total_points += (float)$essay_map[$qid];
                                    $essay_graded_count++;
                                }
                            }
                        }

                        // Perhitungan Kelompok Atas (Upper 27%)
                        foreach ($upper_cohort as $u_sub) {
                            $ans_map = json_decode($u_sub['answers'] ?? '{}', true);
                            if ($qtype === 'multiple_choice') {
                                $ch = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                                if (isset($count_upper_opts[$ch])) $count_upper_opts[$ch]++;
                                if ($ch === $correct_key) $upper_correct++;
                            } elseif ($qtype === 'true_false') {
                                $u_ans = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                                if ($u_ans === 'BENAR') $u_ans = 'B';
                                if ($u_ans === 'SALAH') $u_ans = 'S';
                                $c_key = ($correct_key === 'BENAR' || $correct_key === 'B') ? 'B' : 'S';
                                if ($u_ans === $c_key) $upper_correct++;
                            } else {
                                $sc = (float)($u_sub['score'] ?? 0);
                                if ($sc >= $exam['passing_grade']) $upper_correct++;
                            }
                        }

                        // Perhitungan Kelompok Bawah (Lower 27%)
                        foreach ($lower_cohort as $l_sub) {
                            $ans_map = json_decode($l_sub['answers'] ?? '{}', true);
                            if ($qtype === 'multiple_choice') {
                                $ch = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                                if (isset($count_lower_opts[$ch])) $count_lower_opts[$ch]++;
                                if ($ch === $correct_key) $lower_correct++;
                            } elseif ($qtype === 'true_false') {
                                $u_ans = strtoupper(trim((string)($ans_map[$qid] ?? '')));
                                if ($u_ans === 'BENAR') $u_ans = 'B';
                                if ($u_ans === 'SALAH') $u_ans = 'S';
                                $c_key = ($correct_key === 'BENAR' || $correct_key === 'B') ? 'B' : 'S';
                                if ($u_ans === $c_key) $lower_correct++;
                            } else {
                                $sc = (float)($l_sub['score'] ?? 0);
                                if ($sc >= $exam['passing_grade']) $lower_correct++;
                            }
                        }

                        // Indeks Tingkat Kesukaran (P)
                        if ($qtype === 'essay') {
                            $avg_pts = $essay_graded_count > 0 ? ($essay_total_points / $essay_graded_count) : 0;
                            $p_index = $max_pts > 0 ? ($avg_pts / $max_pts) : 0;
                        } else {
                            $p_index = $total_sub_count > 0 ? ($correct_count / $total_sub_count) : 0;
                        }

                        // Indeks Daya Pembeda (D)
                        if ($total_sub_count >= 4 && $n_27 > 0) {
                            $d_index = ($upper_correct - $lower_correct) / $n_27;
                        } else {
                            $d_index = null;
                        }

                        // Klasifikasi Tingkat Kesukaran (P)
                        if ($p_index >= 0.70) {
                            $diff_label = __t('exam.results.mudah', 'Mudah');
                            $diff_badge = "bg-emerald-500/10 text-emerald-400 border-emerald-500/30";
                        } elseif ($p_index >= 0.30) {
                            $diff_label = __t('exam.results.sedang_ideal', 'Sedang (Ideal)');
                            $diff_badge = "bg-blue-500/10 text-blue-400 border-blue-500/30";
                        } else {
                            $diff_label = __t('exam.results.sukar', 'Sukar');
                            $diff_badge = "bg-rose-500/10 text-rose-400 border-rose-500/30";
                        }

                        // Klasifikasi Daya Pembeda (D)
                        if ($d_index === null) {
                            $disc_label = __t('exam.results.data_terbatas_4_siswa', 'Data Terbatas (<4 Siswa)');
                            $disc_badge = "bg-slate-500/10 text-slate-400 border-slate-500/30";
                            $rekomendasi = __t('exam.results.perlu_data_pengerjaan_minimal_4_siswa', 'Perlu data pengerjaan minimal 4 siswa untuk menghitung daya pembeda valid.');
                            $rekom_style = "border-slate-500/20 bg-slate-500/5 text-slate-300";
                        } elseif ($d_index >= 0.40) {
                            $disc_label = __t('exam.results.sangat_baik_d_0_40', 'Sangat Baik (D >= 0.40)');
                            $disc_badge = "bg-emerald-500/10 text-emerald-300 border-emerald-500/30";
                            $rekomendasi = __t('exam.results.kualitas_soal_sangat_baik_mampu', 'Kualitas soal sangat baik & mampu membedakan siswa kelompok atas vs bawah. Sangat layak disimpan ke Bank Soal.');
                            $rekom_style = "border-emerald-500/30 bg-emerald-500/10 text-emerald-200";
                        } elseif ($d_index >= 0.30) {
                            $disc_label = __t('exam.results.baik_0_30_0_39', 'Baik (0.30 - 0.39)');
                            $disc_badge = "bg-blue-500/10 text-blue-300 border-blue-500/30";
                            $rekomendasi = __t('exam.results.daya_pembeda_baik_butir_soal_dapat', 'Daya pembeda baik. Butir soal dapat digunakan kembali tanpa revisi signifikan.');
                            $rekom_style = "border-blue-500/30 bg-blue-500/10 text-blue-200";
                        } elseif ($d_index >= 0.20) {
                            $disc_label = __t('exam.results.cukup_0_20_0_29', 'Cukup (0.20 - 0.29)');
                            $disc_badge = "bg-amber-500/10 text-amber-300 border-amber-500/30";
                            $rekomendasi = __t('exam.results.perlu_revisi_minor_pada_opsi_pilihan', 'Perlu revisi minor pada opsi pilihan pengecoh (distraktor) agar lebih efektif membedakan siswa.');
                            $rekom_style = "border-amber-500/30 bg-amber-500/10 text-amber-200";
                        } else {
                            $disc_label = __t('exam.results.jelek_negatif_d_0_20', 'Jelek / Negatif (D < 0.20)');
                            $disc_badge = "bg-rose-500/10 text-rose-300 border-rose-500/30";
                            if ($d_index < 0) {
                                $rekomendasi = __t('exam.results.peringatan_daya_pembeda_negatif_kelompok', 'PERINGATAN: Daya pembeda negatif! Kelompok bawah menjawab benar lebih banyak daripada kelompok atas. Periksa potensi kunci jawaban tertukar atau pertanyaan bias.');
                            } else {
                                $rekomendasi = __t('exam.results.daya_pembeda_sangat_rendah_butir_soal', 'Daya pembeda sangat rendah. Butir soal disarankan direvisi total atau dikeluarkan dari instrumen evaluasi.');
                            }
                            $rekom_style = "border-rose-500/30 bg-rose-500/10 text-rose-200";
                        }
                    ?>
                        <div class="rounded-3xl border border-white/5 bg-slate-900/60 p-5 space-y-4 shadow-lg">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/5 pb-3">
                                <div class="flex items-center gap-2.5">
                                    <span class="flex h-7 w-7 items-center justify-center rounded-xl bg-white/10 text-white font-mono font-bold text-xs">
                                        <?= $q_idx + 1 ?>
                                    </span>
                                    <div>
                                        <span class="text-xs font-bold text-white block">
                                            <?= htmlspecialchars(__t('exam.results.butir_soal_no', 'Butir Soal No.')) ?> <?= $q_idx + 1 ?>
                                        </span>
                                        <span class="text-[10px] text-slate-400 capitalize">
                                            <?= str_replace('_', ' ', $qtype) ?> <?= htmlspecialchars(__t('exam.results.o_bobot', '• Bobot:')) ?> <?= $max_pts ?> <?= htmlspecialchars(__t('exam.common.poin', 'Poin')) ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-[11px] font-bold px-3 py-1 rounded-full border <?= $diff_badge ?>">
                                        Kesukaran \(P\): <?= $diff_label ?> (<?= number_format($p_index, 2) ?>)
                                    </span>
                                    <span class="text-[11px] font-bold px-3 py-1 rounded-full border <?= $disc_badge ?>">
                                        Daya Pembeda \(D\): <?= $d_index !== null ? number_format($d_index, 2) : '-' ?> (<?= $disc_label ?>)
                                    </span>
                                </div>
                            </div>

                            <p class="text-xs text-slate-200 leading-relaxed font-medium">
                                <?= htmlspecialchars($q['question_text']) ?>
                            </p>

                            <?php if ($qtype === 'multiple_choice'): ?>
                                <!-- Visual Bar & Evaluasi Distraktor Pilihan A-E -->
                                <?php
                                    $raw_options = [
                                        'A' => $q['option_a'],
                                        'B' => $q['option_b'],
                                        'C' => $q['option_c'],
                                        'D' => $q['option_d']
                                    ];
                                    if (!empty($q['option_e'])) {
                                        $raw_options['E'] = $q['option_e'];
                                    }
                                ?>
                                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 pt-1 text-xs">
                                    <?php foreach ($raw_options as $opt_k => $opt_val): ?>
                                        <?php
                                            $is_key = ($opt_k === $correct_key);
                                            $total_pick = $count_opts[$opt_k];
                                            $pct = $total_sub_count > 0 ? round(($total_pick / $total_sub_count) * 100) : 0;
                                            
                                            $u_pick = $count_upper_opts[$opt_k];
                                            $l_pick = $count_lower_opts[$opt_k];

                                            $card_bg = $is_key ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-300' : 'border-white/5 bg-slate-950/60 text-slate-300';
                                            
                                            // Evaluasi Distraktor
                                            $distractor_warning = '';
                                            if (!$is_key) {
                                                if ($total_pick === 0 && $total_sub_count >= 5) {
                                                    $distractor_warning = 'Tidak berfungsi (0% pemilih)';
                                                } elseif ($u_pick > $l_pick && $total_sub_count >= 4) {
                                                    $distractor_warning = 'Menyesatkan kelompok atas';
                                                }
                                            }
                                        ?>
                                        <div class="p-3 rounded-2xl border <?= $card_bg ?> space-y-1.5 relative">
                                            <div class="flex items-center justify-between font-bold text-xs">
                                                <span class="flex items-center gap-1">
                                                    <?= $opt_k ?>. <?= $is_key ? '<span class="text-[10px] bg-emerald-500/30 text-emerald-200 px-1.5 py-0.2 rounded font-black">KUNCI</span>' : '' ?>
                                                </span>
                                                <span class="font-mono text-[11px]"><?= $total_pick ?> (<?= $pct ?>%)</span>
                                            </div>
                                            <p class="truncate text-[11px] text-slate-400 font-normal"><?= htmlspecialchars($opt_val) ?></p>
                                            
                                            <div class="w-full bg-black/40 h-1.5 rounded-full overflow-hidden">
                                                <div class="h-full <?= $is_key ? 'bg-emerald-400' : 'bg-slate-500' ?>" style="width: <?= $pct ?>%"></div>
                                            </div>

                                            <div class="flex items-center justify-between text-[10px] text-slate-400 pt-1 border-t border-white/5 font-mono">
                                                <span><?= htmlspecialchars(__t('exam.results.atas', 'Atas:')) ?> <?= $u_pick ?></span>
                                                <span><?= htmlspecialchars(__t('exam.results.bawah', 'Bawah:')) ?> <?= $l_pick ?></span>
                                            </div>

                                            <?php if ($distractor_warning): ?>
                                                <div class="rounded-md bg-rose-500/20 text-rose-300 text-[10px] px-1.5 py-0.5 font-bold mt-1 text-center border border-rose-500/30">
                                                    <i class="fa-solid fa-triangle-exclamation"></i> <?= $distractor_warning ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php elseif ($qtype === 'essay'): ?>
                                <div class="p-3.5 rounded-2xl bg-purple-500/10 border border-purple-500/20 text-xs text-purple-300 flex items-center justify-between">
                                    <span><?= htmlspecialchars(__t('exam.results.rata_rata_skor_esai_diperoleh_siswa', 'Rata-rata Skor Esai Diperoleh Siswa:')) ?></span>
                                    <strong class="text-white font-mono text-sm"><?= number_format($avg_pts ?? 0, 1) ?> / <?= $max_pts ?> <?= htmlspecialchars(__t('exam.common.poin_2', 'Poin (')) ?><?= number_format($p_index * 100, 0) ?>%)</strong>
                                </div>
                            <?php else: ?>
                                <div class="p-3 rounded-2xl bg-white/5 border border-white/5 text-xs text-slate-300 flex items-center justify-between">
                                    <span><?= htmlspecialchars(__t('exam.results.tingkat_ketepatan_jawaban_benar_siswa', 'Tingkat Ketepatan Jawaban Benar Siswa:')) ?></span>
                                    <strong class="text-white font-mono text-sm"><?= $correct_count ?> / <?= $total_sub_count ?> <?= htmlspecialchars(__t('exam.common.siswa', 'Siswa (')) ?><?= number_format($p_index * 100, 0) ?>%)</strong>
                                </div>
                            <?php endif; ?>

                            <!-- Kotak Rekomendasi Pedagogis Guru -->
                            <div class="rounded-2xl border p-3 text-xs flex items-start gap-2.5 <?= $rekom_style ?>">
                                <i class="fa-solid fa-lightbulb text-sm mt-0.5 shrink-0"></i>
                                <div>
                                    <strong class="block font-bold"><?= htmlspecialchars(__t('exam.results.rekomendasi_tindak_lanjut_guru', 'Rekomendasi Tindak Lanjut Guru:')) ?></strong>
                                    <span class="leading-relaxed"><?= $rekomendasi ?></span>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- JAVASCRIPT KONSOL GURU & PENGAWAS -->
        <script>
            function switchTeacherTab(tabName) {
                document.querySelectorAll('.teacher-tab-content').forEach(el => el.classList.add('hidden'));
                document.querySelectorAll('.teacher-tab-btn').forEach(btn => {
                    btn.classList.remove('bg-blue-600', 'text-white', 'shadow-lg', 'shadow-blue-500/25');
                    btn.classList.add('bg-white/5', 'text-slate-400', 'hover:bg-white/10', 'hover:text-white');
                });
                
                const targetContent = document.getElementById('tab-content-' + tabName);
                const targetBtn = document.getElementById('tab-btn-' + tabName);
                if (targetContent) targetContent.classList.remove('hidden');
                if (targetBtn) {
                    targetBtn.classList.add('bg-blue-600', 'text-white', 'shadow-lg', 'shadow-blue-500/25');
                    targetBtn.classList.remove('bg-white/5', 'text-slate-400', 'hover:bg-white/10', 'hover:text-white');
                }

                // Update URL parameter tanpa reload halaman
                const url = new URL(window.location);
                url.searchParams.set('tab', tabName);
                window.history.replaceState({}, '', url);
            }

            // Auto refresh handler untuk Live Proctoring
            let proctorAutoRefresh = null;
            let autoRefreshSeconds = 15;

            function toggleAutoRefresh() {
                const btn = document.getElementById('autoRefreshBtn');
                const text = document.getElementById('autoRefreshText');
                if (proctorAutoRefresh) {
                    clearInterval(proctorAutoRefresh);
                    proctorAutoRefresh = null;
                    if (btn) btn.className = "inline-flex items-center gap-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 px-3.5 py-2 text-xs font-bold text-slate-400 transition cursor-pointer";
                    if (text) text.innerText = "Auto-Refresh (Mati)";
                } else {
                    autoRefreshSeconds = 15;
                    proctorAutoRefresh = setInterval(() => {
                        autoRefreshSeconds--;
                        if (autoRefreshSeconds <= 0) {
                            location.reload();
                        } else if (text) {
                            text.innerText = `Auto-Refresh (${autoRefreshSeconds}s)`;
                        }
                    }, 1000);
                    if (btn) btn.className = "inline-flex items-center gap-1.5 rounded-xl bg-blue-600/30 hover:bg-blue-600/50 border border-blue-500/30 px-3.5 py-2 text-xs font-bold text-blue-300 transition cursor-pointer";
                }
            }

            // Jalankan auto refresh otomatis hanya saat membuka tab pengawas
            document.addEventListener('DOMContentLoaded', () => {
                const urlParams = new URLSearchParams(window.location.search);
                const tab = urlParams.get('tab');
                if (tab === 'proctor') {
                    toggleAutoRefresh();
                }
            });
        </script>

        <?php if ($has_essay_questions): ?>
            <?php 
            $essay_questions_json = json_encode(array_map(function($q) {
                return [
                    'id' => (int)$q['id'],
                    'question_text' => $q['question_text'],
                    'max_score' => (float)($q['max_score'] ?: 10),
                    'explanation' => $q['explanation'] ?? '',
                    'image_url' => $q['image_url'] ?? '',
                ];
            }, $essay_questions_list));
            ?>

            <!-- MODAL KOREKSI MANUAL ESAI SISWA -->
            <div id="essayGradingModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 overflow-y-auto animate-in fade-in duration-150">
                <div class="max-w-2xl w-full rounded-3xl border border-purple-500/30 bg-slate-900 p-6 sm:p-7 shadow-2xl space-y-5 my-8">
                    <div class="flex items-start justify-between gap-4 border-b border-white/10 pb-4">
                        <div>
                            <span class="inline-flex items-center gap-1.5 rounded-md border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-bold text-purple-300">
                                <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('exam.results.form_koreksi_manual_guru', 'Form Koreksi Manual Guru')) ?>
                            </span>
                            <h3 class="text-lg font-black text-white mt-1" id="modalStudentName"><?= htmlspecialchars(__t('exam.results.koreksi_jawaban_siswa', 'Koreksi Jawaban Siswa')) ?></h3>
                            <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.results.masukkan_perolehan_poin_esai_sesuai', 'Masukkan perolehan poin esai sesuai rubrik penilaian. Skor akhir akan otomatis dikalkulasi.')) ?></p>
                        </div>
                        <button type="button" onclick="closeEssayGradingModal()" class="rounded-xl bg-white/5 hover:bg-white/10 p-2 text-slate-400 hover:text-white transition cursor-pointer">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>

                    <form method="POST" action="exam_results.php?id=<?= $exam_id ?>" class="space-y-5">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="save_essay_grades">
                        <input type="hidden" name="submission_id" id="modalSubmissionId" value="">

                        <div id="modalEssayQuestionsContainer" class="space-y-4 max-h-[60vh] overflow-y-auto pr-1">
                            <!-- Diisi secara dinamis oleh JavaScript -->
                        </div>

                        <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                            <button type="button" onclick="closeEssayGradingModal()" class="rounded-xl px-4 py-2.5 text-xs font-semibold text-slate-400 hover:bg-white/5 transition cursor-pointer">
                                <?= htmlspecialchars(__t('cancel', 'Batal')) ?>
                            </button>
                            <button type="submit" class="rounded-xl bg-purple-600 hover:bg-purple-500 px-5 py-2.5 text-xs font-extrabold text-white shadow-lg shadow-purple-500/25 transition cursor-pointer inline-flex items-center gap-2">
                                <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('exam.results.simpan_nilai_perbarui_skor_akhir', 'Simpan Nilai & Perbarui Skor Akhir')) ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <script>
                const ESSAY_QUESTIONS = <?= $essay_questions_json ?>;

                function openEssayGradingModal(sub) {
                    document.getElementById('modalSubmissionId').value = sub.id;
                    document.getElementById('modalStudentName').innerText = 'Koreksi Lembar Esai: ' + sub.student_name;
                    
                    const container = document.getElementById('modalEssayQuestionsContainer');
                    container.innerHTML = '';

                    const answers = sub.answers || {};
                    const scores = sub.essay_scores || {};

                    ESSAY_QUESTIONS.forEach((q, idx) => {
                        const studentAns = answers[q.id] || '';
                        const currScore = (scores[q.id] !== undefined && scores[q.id] !== null) ? scores[q.id] : '';

                        const card = document.createElement('div');
                        card.className = "rounded-2xl border border-white/10 bg-slate-950/60 p-4 space-y-3";
                        
                        let rubrikHtml = '';
                        if (q.explanation) {
                            rubrikHtml = `<div class="rounded-xl border border-blue-500/20 bg-blue-500/10 p-2.5 text-[11px] text-blue-300"><strong class="text-white block mb-0.5"><?= htmlspecialchars(__t('exam.results.pedoman_rubrik_guru', 'Pedoman Rubrik Guru:')) ?></strong>${escapeHtml(q.explanation).replace(/\n/g, '<br>')}</div>`;
                        }

                        let studentAnsHtml = studentAns ? escapeHtml(studentAns).replace(/\n/g, '<br>') : '<em class="text-slate-500"><?= htmlspecialchars(__t('exam.results.siswa_tidak_mengisi_jawaban_esai_ini', 'Siswa tidak mengisi jawaban esai ini.')) ?></em>';

                        card.innerHTML = `
                            <div class="flex items-center justify-between gap-2 border-b border-white/5 pb-2">
                                <span class="text-xs font-bold text-white flex items-center gap-1.5">
                                    <span class="flex h-5 w-5 items-center justify-center rounded-md bg-purple-600/30 text-purple-300 font-mono text-[11px]">${idx + 1}</span>
                                    ${<?= json_encode(htmlspecialchars(__t('exam.results.soal_esai_no', 'Soal Esai No.'), ENT_QUOTES, 'UTF-8')) ?>} ${idx + 1}
                                </span>
                                <span class="text-[11px] font-bold text-purple-300">Bobot Maks: ${q.max_score} Poin</span>
                            </div>
                            <div class="text-xs text-slate-200 leading-relaxed font-medium">${escapeHtml(q.question_text).replace(/\n/g, '<br>')}</div>
                            ${rubrikHtml}
                            <div class="space-y-1">
                                <label class="block text-[11px] font-bold text-purple-300"><?= htmlspecialchars(__t('exam.results.lembar_jawaban_siswa', 'Lembar Jawaban Siswa:')) ?></label>
                                <div class="rounded-xl border border-purple-500/20 bg-purple-950/30 p-3 text-xs text-white whitespace-pre-wrap font-sans leading-relaxed">
                                    ${studentAnsHtml}
                                </div>
                            </div>
                            <div class="pt-2 border-t border-white/5 flex items-center justify-between gap-4">
                                <label class="text-xs font-bold text-slate-300">${<?= json_encode(htmlspecialchars(__t('exam.results.beri_nilai_perolehan_0_s_d', 'Beri Nilai Perolehan (0 s/d'), ENT_QUOTES, 'UTF-8')) ?>} ${q.max_score}):</label>
                                <div class="flex items-center gap-2">
                                    <input type="number" 
                                           step="0.5" 
                                           min="0" 
                                           max="${q.max_score}" 
                                           name="essay_scores[${q.id}]" 
                                           value="${currScore}" 
                                           required 
                                           placeholder="0"
                                           class="w-24 rounded-xl border border-purple-500/40 bg-slate-900 px-3 py-2 text-center text-xs font-bold text-white focus:border-purple-400 focus:outline-none focus:ring-1 focus:ring-purple-400 font-mono">
                                    <span class="text-xs text-slate-400 font-semibold">/ ${q.max_score} Poin</span>
                                </div>
                            </div>
                        `;
                        container.appendChild(card);
                    });

                    document.getElementById('essayGradingModal').classList.remove('hidden');
                }

                function closeEssayGradingModal() {
                    document.getElementById('essayGradingModal').classList.add('hidden');
                }

                function escapeHtml(str) {
                    if (!str) return '';
                    const div = document.createElement('div');
                    div.innerText = str;
                    return div.innerHTML;
                }
            </script>
        <?php endif; ?>

        <!-- Modal Terbitkan Tugas Remedial Otomatis -->
        <div id="remedialModal" class="fixed inset-0 z-50 hidden bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4">
            <div class="w-full max-w-lg rounded-3xl border border-amber-500/40 bg-slate-900 p-6 shadow-2xl space-y-5">
                <div class="flex items-center justify-between border-b border-white/10 pb-4">
                    <div class="flex items-center gap-2.5">
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400">
                            <i class="fa-solid fa-bolt-lightning text-sm"></i>
                        </span>
                        <div>
                            <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('exam.results.terbitkan_tugas_remedial_e_learning', 'Terbitkan Tugas Remedial E-Learning')) ?></h3>
                            <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('exam.results.otomatisasi_perbaikan_nilai_untuk_peserta', 'Otomatisasi perbaikan nilai untuk peserta didik di bawah KKM')) ?></p>
                        </div>
                    </div>
                    <button type="button" onclick="document.getElementById('remedialModal').classList.add('hidden')" class="text-slate-400 hover:text-white transition">
                        <i class="fa-solid fa-xmark text-lg"></i>
                    </button>
                </div>

                <form method="POST" action="exam_results.php?id=<?= $exam_id ?>" class="space-y-4">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="create_remedial_task">

                    <div>
                        <label class="block text-xs font-bold text-slate-300 mb-1"><?= htmlspecialchars(__t('exam.results.judul_tugas_pembelajaran_remedial', 'Judul Tugas Pembelajaran / Remedial')) ?></label>
                        <input type="text" name="remedial_title" required
                               value="Remedial Mandiri: <?= htmlspecialchars($exam['title']) ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-amber-400 focus:outline-none">
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-slate-300 mb-1"><?= htmlspecialchars(__t('exam.common.mata_pelajaran', 'Mata Pelajaran')) ?></label>
                            <input type="text" value="<?= htmlspecialchars($exam['subject']) ?>" readonly
                                   class="w-full rounded-xl border border-white/5 bg-slate-950/60 px-3.5 py-2.5 text-xs text-slate-400 cursor-not-allowed">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-300 mb-1"><?= htmlspecialchars(__t('exam.results.batas_waktu_due_date', 'Batas Waktu (Due Date)')) ?></label>
                            <input type="date" name="due_date" required min="<?= date('Y-m-d') ?>"
                                   value="<?= date('Y-m-d', strtotime('+3 days')) ?>"
                                   class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-amber-400 focus:outline-none">
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-300 mb-1"><?= htmlspecialchars(__t('exam.results.instruksi_catatan_pengayaan_opsional', 'Instruksi / Catatan Pengayaan (Opsional)')) ?></label>
                        <textarea name="remedial_instructions" rows="3"
                                  placeholder="<?= htmlspecialchars(__t('exam.results.contoh_silakan_pelajari_kembali_bab_3_dan', 'Contoh: Silakan pelajari kembali Bab 3 dan kerjakan ringkasan evaluasi sesuai petunjuk pada materi ajar...'), ENT_QUOTES, 'UTF-8') ?>"
                                  class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-amber-400 focus:outline-none placeholder-slate-500"></textarea>
                    </div>

                    <div class="rounded-xl border border-amber-500/20 bg-amber-500/10 p-3 text-[11px] text-amber-200/90 space-y-1">
                        <div class="font-bold flex items-center gap-1.5 text-amber-300">
                            <i class="fa-solid fa-circle-info"></i> <?= htmlspecialchars(__t('exam.results.otomatisasi_yang_akan_dijalankan', 'Otomatisasi yang akan dijalankan:')) ?>
                        </div>
                        <ul class="list-disc list-inside space-y-0.5 text-slate-300 pl-1">
                            <li><?= htmlspecialchars(__t('exam.results.membuat_entri_tugas_baru_di_modul', 'Membuat entri tugas baru di modul')) ?> <strong class="text-white"><?= htmlspecialchars(__t('exam.results.e_learning_tugas', 'E-Learning & Tugas')) ?></strong>.</li>
                            <li><?= htmlspecialchars(__t('exam.results.mengaktifkan_izin_pengerjaan_ulang_pada', 'Mengaktifkan izin pengerjaan ulang pada lembar ujian siswa terkait.')) ?></li>
                            <li><?= htmlspecialchars(__t('exam.results.mengirim_notifikasi', 'Mengirim notifikasi')) ?> <strong class="text-white"><?= htmlspecialchars(__t('exam.results.whatsapp_otomatis', 'WhatsApp Otomatis')) ?></strong> <?= htmlspecialchars(__t('exam.results.ke_siswa_orang_tua', 'ke siswa & orang tua.')) ?></li>
                        </ul>
                    </div>

                    <div class="flex items-center justify-end gap-2.5 pt-2 border-t border-white/10">
                        <button type="button" onclick="document.getElementById('remedialModal').classList.add('hidden')"
                                class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                            <?= htmlspecialchars(__t('cancel', 'Batal')) ?>
                        </button>
                        <button type="submit"
                                class="rounded-xl bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-400 hover:to-amber-500 text-slate-950 px-5 py-2 text-xs font-black shadow-lg shadow-amber-500/20 transition cursor-pointer">
                            <i class="fa-solid fa-paper-plane mr-1.5"></i> <?= htmlspecialchars(__t('exam.results.terbitkan_sekarang', 'Terbitkan Sekarang')) ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

    <?php endif; ?>

</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
