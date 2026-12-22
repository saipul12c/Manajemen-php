<?php
/**
 * Endpoint Asinkron Autosave, Heartbeat & Sinkronisasi Sesi Ujian (CBT Server-Sync)
 * Mencegah manipulasi timer di sisi klien & memastikan jawaban tersimpan ke database server secara real-time.
 */
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . "/../../config/database.php";

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.sesi_login_telah_kedaluwarsa', 'Sesi login telah kedaluwarsa.')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.metode_http_tidak_diizinkan', 'Metode HTTP tidak diizinkan.')]);
    exit;
}

if (!isDbConnected() || $pdo instanceof OfflinePDO) {
    http_response_code(503);
    echo json_encode([
        'status' => 'db_offline',
        'db_offline' => true,
        'message' => __t('exam.autosave.database_sekolah_tidak_tersedia_fitur', 'Database sekolah tidak tersedia. Fitur ujian dinonaktifkan sementara.')
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$can_manage = in_array($user_role, ['guru', 'administrator', 'staf'], true);

$raw_input = file_get_contents('php://input');
$data = json_decode($raw_input, true) ?: $_POST;

$csrf_token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($data['csrf_token'] ?? '');
if (!validateCsrfToken($csrf_token, false)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.token_keamanan_csrf_tidak_valid', 'Token keamanan CSRF tidak valid.')]);
    exit;
}

$action = $data['action'] ?? '';
$exam_id = (int) ($data['exam_id'] ?? 0);

if ($exam_id <= 0) {
    echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.parameter_id_ujian_tidak_valid', 'Parameter ID ujian tidak valid.')]);
    exit;
}

// Ambil info ujian
$stmt_e = $pdo->prepare("SELECT * FROM exams WHERE id = ?");
$stmt_e->execute([$exam_id]);
$exam = $stmt_e->fetch();

if (!$exam) {
    echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.paket_ujian_tidak_ditemukan', 'Paket ujian tidak ditemukan.')]);
    exit;
}

// -------------------------------------------------------------
// 1. AKSI SISWA: SINKRONISASI JAWABAN (AUTOSAVE) & HEARTBEAT
// -------------------------------------------------------------
if ($action === 'save_progress' || $action === 'heartbeat') {
    // Ambil data sesi aktif siswa
    $stmt_sess = $pdo->prepare("SELECT * FROM exam_student_sessions WHERE exam_id = ? AND student_id = ?");
    $stmt_sess->execute([$exam_id, $user_id]);
    $sess = $stmt_sess->fetch();

    if (!$sess) {
        echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.sesi_pengerjaan_belum_dimulai_secara_resmi', 'Sesi pengerjaan belum dimulai secara resmi.')]);
        exit;
    }

    $now_ts = time();
    $end_ts = strtotime($sess['end_time']);
    $duration_minutes = (int) $exam['duration_minutes'];
    $is_timed = ($duration_minutes > 0);

    // Hitung sisa waktu server secara presisi
    $remaining_seconds = $is_timed ? max(0, $end_ts - $now_ts) : 999999;

    // Jika waktu server telah habis dan status masih ongoing
    if ($is_timed && $remaining_seconds <= 0 && $sess['status'] === 'ongoing') {
        $stmt_close = $pdo->prepare("UPDATE exam_student_sessions SET status = 'force_submitted', last_heartbeat = NOW() WHERE id = ?");
        $stmt_close->execute([$sess['id']]);

        echo json_encode([
            'status' => 'time_expired',
            'session_status' => 'force_submitted',
            'remaining_seconds' => 0,
            'message' => __t('exam.autosave.waktu_pengerjaan_ujian_telah_berakhir_di', 'Waktu pengerjaan ujian telah berakhir di server.')
        ]);
        exit;
    }

    // Jika sesi sudah berstatus submitted / locked / force_submitted oleh pengawas
    if (in_array($sess['status'], ['submitted', 'locked', 'force_submitted'], true)) {
        echo json_encode([
            'status' => 'session_terminated',
            'session_status' => $sess['status'],
            'remaining_seconds' => $remaining_seconds,
            'message' => __t('exam.autosave.sesi_ujian_anda_telah_berstatus', 'Sesi ujian Anda telah berstatus') . $sess['status']
        ]);
        exit;
    }

    // Update data jawaban dan status pengerjaan jika action save_progress
    if ($action === 'save_progress') {
        $answers_payload = $data['answers'] ?? null;
        $doubts_payload = $data['doubts'] ?? null;
        $current_q_index = (int) ($data['current_question_index'] ?? 1);
        // Anti-manipulasi: violation_count hanya boleh bertambah, tidak boleh di-reset oleh klien
        $current_vc = (int) ($sess['violation_count'] ?? 0);
        $client_vc  = (int) ($data['violation_count'] ?? $current_vc);
        $violation_count = (!empty($data['increment_violation']) || $client_vc > $current_vc)
            ? ($current_vc + 1)
            : $current_vc;

        $answers_json = is_array($answers_payload) ? json_encode($answers_payload, JSON_UNESCAPED_UNICODE) : (string)$answers_payload;
        $doubts_json  = is_array($doubts_payload)  ? json_encode($doubts_payload, JSON_UNESCAPED_UNICODE)  : (string)$doubts_payload;

        $new_status = 'ongoing';
        if ($violation_count >= 3 && (!isset($exam['lockdown_enabled']) || (int)$exam['lockdown_enabled'] === 1)) {
            $new_status = 'locked';
        }

        $stmt_upd = $pdo->prepare("
            UPDATE exam_student_sessions 
            SET current_answers = ?,
                current_doubts = ?,
                current_question_index = ?,
                violation_count = ?,
                status = ?,
                last_heartbeat = NOW(),
                ip_address = ?,
                user_agent = ?
            WHERE id = ?
        ");
        $stmt_upd->execute([
            $answers_json,
            $doubts_json,
            $current_q_index,
            $violation_count,
            $new_status,
            getClientIp(),
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250),
            $sess['id']
        ]);

        echo json_encode([
            'status' => 'success',
            'session_status' => $new_status,
            'remaining_seconds' => $remaining_seconds,
            'server_time' => date('H:i:s'),
            'saved_at' => date('Y-m-d H:i:s')
        ]);
        exit;
    }

    // Heartbeat saja
    $stmt_hb = $pdo->prepare("UPDATE exam_student_sessions SET last_heartbeat = NOW() WHERE id = ?");
    $stmt_hb->execute([$sess['id']]);

    echo json_encode([
        'status' => 'success',
        'session_status' => $sess['status'],
        'remaining_seconds' => $remaining_seconds,
        'server_time' => date('H:i:s')
    ]);
    exit;
}

// -------------------------------------------------------------
// 2. AKSI PENGAWAS / GURU (PROCTOR LIVE CONTROLS)
// -------------------------------------------------------------
if ($can_manage && $action === 'proctor_control') {
    if (function_exists('isExamProctor') && !isExamProctor($pdo, $exam_id, $user_id)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.anda_tidak_memiliki_otoritas_pengawas', 'Anda tidak memiliki otoritas pengawas untuk ujian ini.')]);
        exit;
    }
    $target_student_id = (int) ($data['student_id'] ?? 0);
    $subaction = $data['subaction'] ?? '';

    if ($target_student_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.target_siswa_tidak_valid', 'Target siswa tidak valid.')]);
        exit;
    }

    $stmt_sess = $pdo->prepare("SELECT * FROM exam_student_sessions WHERE exam_id = ? AND student_id = ?");
    $stmt_sess->execute([$exam_id, $target_student_id]);
    $sess = $stmt_sess->fetch();

    if (!$sess) {
        echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.sesi_siswa_ini_belum_tercatat', 'Sesi siswa ini belum tercatat.')]);
        exit;
    }

    if ($subaction === 'unlock_session') {
        // Buka kunci ujian siswa yang terkena lock tab switch
        $stmt_unl = $pdo->prepare("UPDATE exam_student_sessions SET status = 'ongoing', violation_count = 0, last_heartbeat = NOW() WHERE id = ?");
        $stmt_unl->execute([$sess['id']]);

        // Juga perbarui record submission jika sudah sempat ter-insert locked
        $pdo->prepare("UPDATE exam_submissions SET is_locked = 0, violation_count = 0 WHERE exam_id = ? AND student_id = ?")
            ->execute([$exam_id, $target_student_id]);

        echo json_encode(['status' => 'success', 'message' => __t('exam.autosave.sesi_ujian_siswa_berhasil_dibuka_kuncinya', 'Sesi ujian siswa berhasil dibuka kuncinya (Unlocked).')]);
        exit;
    } elseif ($subaction === 'reset_session') {
        // Reset waktu sesi / izinkan login ulang jika PC siswa mati/hang
        $duration = (int)$exam['duration_minutes'];
        $new_start = date('Y-m-d H:i:s');
        $new_end = ($duration > 0) ? date('Y-m-d H:i:s', strtotime("+{$duration} minutes")) : date('Y-m-d 23:59:59');

        $stmt_rst = $pdo->prepare("
            UPDATE exam_student_sessions 
            SET status = 'ongoing', 
                violation_count = 0,
                start_time = ?,
                end_time = ?,
                last_heartbeat = NOW() 
            WHERE id = ?
        ");
        $stmt_rst->execute([$new_start, $new_end, $sess['id']]);

        // Hapus submission jika sebelumnya terkumpul
        $pdo->prepare("DELETE FROM exam_submissions WHERE exam_id = ? AND student_id = ?")
            ->execute([$exam_id, $target_student_id]);

        echo json_encode(['status' => 'success', 'message' => __t('exam.autosave.sesi_pengerjaan_siswa_berhasil_direset', 'Sesi pengerjaan siswa berhasil direset. Siswa dapat melanjutkan pengerjaan.')]);
        exit;
    } elseif ($subaction === 'force_submit') {
        // Pengawas memaksa pengumpulan jawaban siswa saat ini
        $stmt_f = $pdo->prepare("UPDATE exam_student_sessions SET status = 'force_submitted', last_heartbeat = NOW() WHERE id = ?");
        $stmt_f->execute([$sess['id']]);

        echo json_encode(['status' => 'success', 'message' => __t('exam.autosave.ujian_siswa_berhasil_dipaksa_kumpulkan', 'Ujian siswa berhasil dipaksa kumpulkan oleh Pengawas.')]);
        exit;
    }
}

echo json_encode(['status' => 'error', 'message' => __t('exam.autosave.aksi_tidak_dikenali', 'Aksi tidak dikenali.')]);
exit;

