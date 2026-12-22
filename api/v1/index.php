<?php
/**
 * REST API v1 (JWT Authenticated)
 * Endpoints:
 *   POST /api/v1/index.php?route=login
 *   GET  /api/v1/index.php?route=me
 *   GET  /api/v1/index.php?route=announcements
 *   GET  /api/v1/index.php?route=attendance
 *   GET  /api/v1/index.php?route=bills
 *   GET  /api/v1/index.php?route=grades
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/live_class_helper.php';

$rawRoute = $_GET['route'] ?? 'health';
$route = is_string($rawRoute) ? trim($rawRoute, '/') : 'health';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$secret = getJwtSecretKey($pdo);

function jsonOut(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function requireJwtAuth(string $secret): array {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/Bearer\s+(.+)/i', $authHeader, $m)) {
        jsonOut(401, ['status' => 'error', 'message' => 'Missing or invalid Authorization Bearer token']);
    }
    $payload = jwtDecode($m[1], $secret);
    if (!$payload || empty($payload['sub'])) {
        jsonOut(401, ['status' => 'error', 'message' => 'Invalid or expired JWT token']);
    }
    return $payload;
}

if ($route === 'health') {
    $dbOk = false;
    if (function_exists('isDbConnected') && isDbConnected() && !($pdo instanceof OfflinePDO)) {
        try {
            $dbOk = (bool)$pdo->query('SELECT 1');
        } catch (Throwable $e) {
            $dbOk = false;
        }
    }
    if (!$dbOk) {
        jsonOut(503, ['status' => 'error', 'api' => 'Manajemen-PHP REST API v1', 'database' => 'unavailable', 'timestamp' => date('c')]);
    }
    jsonOut(200, ['status' => 'ok', 'api' => 'Manajemen-PHP REST API v1', 'database' => 'connected', 'timestamp' => date('c')]);
}

if ($route === 'login' && $method === 'POST') {
    if (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'api_v1_login', 20, 60)) {
        jsonOut(429, ['status' => 'error', 'message' => 'Terlalu banyak percobaan login. Silakan coba lagi nanti.']);
    }
    $rawInput = json_decode(file_get_contents('php://input'), true);
    $input = is_array($rawInput) ? $rawInput : $_POST;
    if (!is_array($input) || !is_string($input['email'] ?? null) || !is_string($input['password'] ?? null)) {
        jsonOut(400, ['status' => 'error', 'message' => 'Email dan kata sandi wajib dikirimkan sebagai string']);
    }
    $email = trim($input['email']);
    $password = $input['password'];

    $stmt = $pdo->prepare("SELECT id, name, email, password, role, class_id, nisn, status FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user['password'])) {
        jsonOut(401, ['status' => 'error', 'message' => 'Email atau kata sandi salah']);
    }
    if ($user['status'] !== 'aktif') {
        jsonOut(403, ['status' => 'error', 'message' => 'Akun tidak aktif']);
    }

    $token = jwtEncode([
        'sub' => (int)$user['id'],
        'email' => $user['email'],
        'role' => $user['role'],
        'name' => $user['name'],
    ], $secret, 86400);

    jsonOut(200, [
        'status' => 'ok',
        'token_type' => 'Bearer',
        'expires_in' => 86400,
        'access_token' => $token,
        'user' => [
            'id' => (int)$user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
        ],
    ]);
}

$auth = requireJwtAuth($secret);
$uid = (int)$auth['sub'];
$role = (string)$auth['role'];

initEkskulTables($pdo);
initLiveClassTables($pdo);

if ($route === 'me') {
    $stmt = $pdo->prepare("SELECT id, name, email, role, nisn, nip, class_id, phone, status FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetch(PDO::FETCH_ASSOC)]);
}

if ($route === 'announcements') {
    $stmt = $pdo->prepare("SELECT id, title, content, category, target_role, created_at FROM announcements WHERE status = 'published' AND (target_role = 'semua' OR target_role = ?) ORDER BY is_pinned DESC, created_at DESC LIMIT 20");
    $stmt->execute([$role]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'attendance') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT u.name AS student_name, sa.date, sa.status, sa.notes FROM student_attendance sa JOIN users u ON sa.student_id = u.id JOIN parent_students ps ON sa.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY sa.date DESC LIMIT 30");
    } else {
        $stmt = $pdo->prepare("SELECT date, status, notes FROM student_attendance WHERE student_id = ? ORDER BY date DESC LIMIT 30");
    }
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'bills') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT sb.id, u.name AS student_name, sb.title, sb.amount, sb.due_date, sb.status FROM student_bills sb JOIN users u ON sb.student_id = u.id JOIN parent_students ps ON sb.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY sb.due_date DESC LIMIT 20");
    } else {
        $stmt = $pdo->prepare("SELECT id, title, amount, due_date, status FROM student_bills WHERE student_id = ? ORDER BY due_date DESC LIMIT 20");
    }
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'grades') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT u.name AS student_name, e.subject, e.title, es.score, es.submitted_at FROM exam_submissions es JOIN exams e ON es.exam_id = e.id JOIN users u ON es.student_id = u.id JOIN parent_students ps ON es.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY es.submitted_at DESC LIMIT 20");
    } else {
        $stmt = $pdo->prepare("SELECT e.subject, e.title, es.score, es.submitted_at FROM exam_submissions es JOIN exams e ON es.exam_id = e.id WHERE es.student_id = ? ORDER BY es.submitted_at DESC LIMIT 20");
    }
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'savings_balance') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT u.id AS student_id, u.name, COALESCE(s.balance, 0) AS balance, s.daily_spend_limit FROM users u JOIN parent_students ps ON u.id = ps.student_id LEFT JOIN student_savings_accounts s ON u.id = s.student_id WHERE ps.parent_id = ?");
        $stmt->execute([$uid]);
        jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }
    $stmt = $pdo->prepare("SELECT student_id, balance, daily_spend_limit FROM student_savings_accounts WHERE student_id = ? LIMIT 1");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetch(PDO::FETCH_ASSOC) ?: ['student_id' => $uid, 'balance' => 0, 'daily_spend_limit' => null]]);
}

if ($route === 'kantin_products' && $method === 'GET') {
    $stmt = $pdo->query("SELECT id, name, category, price, stock, sku FROM kantin_products WHERE is_active = 1 ORDER BY category ASC, name ASC");
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'savings_limit' && $method === 'POST') {
    if (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'api_v1_savings_limit', 30, 60)) {
        jsonOut(429, ['status' => 'error', 'message' => 'Terlalu banyak permintaan. Silakan coba lagi nanti.']);
    }
    require_once __DIR__ . '/../../config/kantin_helper.php';
    initKantinTables($pdo);

    $rawLimitInput = json_decode((string)file_get_contents('php://input'), true);
    $limitInput = is_array($rawLimitInput) ? $rawLimitInput : $_POST;
    $limitValue = static function ($value): string {
        return is_scalar($value) ? (string)$value : '';
    };
    $limitPayload = [
        'limit_student_id' => (int)($limitInput['student_id'] ?? 0),
        'daily_spend_limit' => $limitValue($limitInput['daily_spend_limit'] ?? ''),
        'weekly_spend_limit' => $limitValue($limitInput['weekly_spend_limit'] ?? ''),
        'monthly_spend_limit' => $limitValue($limitInput['monthly_spend_limit'] ?? ''),
    ];
    if (array_key_exists('blocked_categories', $limitInput)) {
        $limitPayload['blocked_categories_present'] = 1;
        $limitPayload['blocked_categories'] = $limitInput['blocked_categories'];
    }
    $limitResult = kantinSaveLimitsFromRequest($pdo, $uid, $role, $limitPayload);
    if (!$limitResult['ok']) {
        jsonOut(400, ['status' => 'error', 'message' => $limitResult['message']]);
    }
    jsonOut(200, ['status' => 'ok', 'message' => $limitResult['message']]);
}

if ($route === 'kantin_orders') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT o.order_code, u.name AS student_name, o.total_amount, o.payment_method, o.created_at FROM kantin_orders o JOIN users u ON o.student_id = u.id JOIN parent_students ps ON o.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY o.created_at DESC LIMIT 20");
        $stmt->execute([$uid]);
    } else {
        $stmt = $pdo->prepare("SELECT order_code, total_amount, payment_method, items_json, created_at FROM kantin_orders WHERE student_id = ? ORDER BY created_at DESC LIMIT 20");
        $stmt->execute([$uid]);
    }
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'asrama_permissions') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT ap.id, u.name AS student_name, ap.type, ap.reason, ap.departure_at, ap.expected_return_at, ap.status FROM asrama_permissions ap JOIN users u ON ap.student_id = u.id JOIN parent_students ps ON ap.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY ap.created_at DESC LIMIT 20");
        $stmt->execute([$uid]);
    } else {
        $stmt = $pdo->prepare("SELECT id, type, reason, departure_at, expected_return_at, actual_return_at, status FROM asrama_permissions WHERE student_id = ? ORDER BY created_at DESC LIMIT 20");
        $stmt->execute([$uid]);
    }
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Pendaftaran token push perangkat mobile (FCM) untuk aplikasi Android.
if ($route === 'device_token' && $method === 'POST') {
    require_once __DIR__ . '/../../config/fcm_helper.php';
    $rawInput = json_decode((string)file_get_contents('php://input'), true);
    $input = is_array($rawInput) ? $rawInput : $_POST;
    $deviceToken = trim((string)($input['token'] ?? ''));
    $platform = in_array($input['platform'] ?? 'android', ['android', 'ios', 'web'], true) ? $input['platform'] : 'android';
    if ($deviceToken === '' || strlen($deviceToken) > 255) {
        jsonOut(422, ['status' => 'error', 'message' => 'Token perangkat tidak valid']);
    }
    ensureDeviceTokensTable($pdo);
    try {
        $stmt = $pdo->prepare("
            INSERT INTO device_tokens (user_id, token, platform) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), platform = VALUES(platform)
        ");
        $stmt->execute([$uid, $deviceToken, $platform]);
    } catch (Throwable $e) {
        jsonOut(500, ['status' => 'error', 'message' => 'Token perangkat gagal disimpan']);
    }
    jsonOut(200, ['status' => 'ok', 'message' => 'Token perangkat terdaftar untuk notifikasi push']);
}

// Jadwal pelajaran: siswa (kelasnya), orang tua (kelas anak-anaknya), guru (jadwal mengajar).
if ($route === 'schedule') {
    $baseSql = "SELECT t.day, t.start_time, t.end_time, t.subject_name, t.room, c.name AS class_name, gu.name AS teacher_name
                FROM timetables t
                JOIN classes c ON t.class_id = c.id
                LEFT JOIN users gu ON t.teacher_id = gu.id";
    if ($role === 'guru') {
        $stmt = $pdo->prepare($baseSql . " WHERE t.teacher_id = ? ORDER BY FIELD(t.day, 'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'), t.start_time");
        $stmt->execute([$uid]);
    } elseif ($role === 'orang_tua') {
        $stmt = $pdo->prepare($baseSql . " JOIN users s ON s.class_id = t.class_id JOIN parent_students ps ON ps.student_id = s.id WHERE ps.parent_id = ? ORDER BY s.name, FIELD(t.day, 'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'), t.start_time");
        $stmt->execute([$uid]);
    } else {
        $stmt = $pdo->prepare($baseSql . " JOIN users s ON s.class_id = t.class_id WHERE s.id = ? ORDER BY FIELD(t.day, 'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'), t.start_time");
        $stmt->execute([$uid]);
    }
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Peminjaman perpustakaan milik pengguna / anak-anaknya.
if ($route === 'library_loans') {
    $sql = "SELECT lb.title, ll.borrow_date, ll.due_date, ll.return_date, ll.fine_amount, ll.status";
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare($sql . ", u.name AS student_name FROM library_loans ll JOIN library_books lb ON ll.book_id = lb.id JOIN users u ON ll.user_id = u.id JOIN parent_students ps ON ll.user_id = ps.student_id WHERE ps.parent_id = ? ORDER BY ll.borrow_date DESC LIMIT 30");
    } else {
        $stmt = $pdo->prepare($sql . " FROM library_loans ll JOIN library_books lb ON ll.book_id = lb.id WHERE ll.user_id = ? ORDER BY ll.borrow_date DESC LIMIT 30");
    }
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Mutasi tabungan siswa.
if ($route === 'savings_transactions') {
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare("SELECT u.name AS student_name, st.tx_type, st.amount, st.balance_after, st.description, st.created_at FROM student_savings_transactions st JOIN users u ON st.student_id = u.id JOIN parent_students ps ON st.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY st.created_at DESC LIMIT 30");
    } else {
        $stmt = $pdo->prepare("SELECT tx_type, amount, balance_after, description, created_at FROM student_savings_transactions WHERE student_id = ? ORDER BY created_at DESC LIMIT 30");
    }
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Daftar tugas dengan status pengumpulan siswa.
if ($route === 'assignments') {
    $stmt = $pdo->prepare("
        SELECT a.id, a.subject, a.title, a.due_date, sub.score, sub.submitted_at
        FROM assignments a
        LEFT JOIN assignment_submissions sub ON sub.assignment_id = a.id AND sub.student_id = ?
        ORDER BY a.due_date DESC LIMIT 30
    ");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Riwayat notifikasi dalam aplikasi.
if ($route === 'notifications') {
    $stmt = $pdo->prepare("SELECT id, category, title, body, target_url, read_at, created_at FROM user_notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 30");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Katalog ekstrakurikuler aktif beserta kapasitas dan pembina.
if ($route === 'extracurriculars') {
    $stmt = $pdo->query("
        SELECT e.id, e.name, e.code, LOWER(e.category) AS category, e.description,
               e.schedule_day, e.schedule_time, e.location, e.max_members,
               u.name AS leader_name,
               (SELECT COUNT(*) FROM extracurricular_members em WHERE em.extracurricular_id = e.id AND em.status = 'aktif') AS active_members
        FROM extracurriculars e
        LEFT JOIN users u ON e.leader_instructor_id = u.id
        WHERE e.is_active = 1
        ORDER BY LOWER(e.category) DESC, e.name ASC
    ");
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Keanggotaan ekstrakurikuler pengguna / anak-anaknya.
if ($route === 'my_extracurriculars') {
    $base = "SELECT em.id, em.status, em.role, em.grade_predicate, em.grade_notes, em.joined_at,
                    e.id AS ekskul_id, e.name AS ekskul_name, e.code AS ekskul_code,
                    LOWER(e.category) AS ekskul_category, e.schedule_day, e.schedule_time, e.location,
                    u.name AS student_name, lead.name AS leader_name
             FROM extracurricular_members em
             JOIN extracurriculars e ON em.extracurricular_id = e.id
             JOIN users u ON em.student_id = u.id
             LEFT JOIN users lead ON e.leader_instructor_id = lead.id";
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare($base . " JOIN parent_students ps ON em.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY u.name ASC, e.name ASC");
        $stmt->execute([$uid]);
    } elseif ($role === 'siswa') {
        $stmt = $pdo->prepare($base . " WHERE em.student_id = ? ORDER BY e.name ASC");
        $stmt->execute([$uid]);
    } else {
        $stmt = $pdo->prepare($base . " ORDER BY u.name ASC, e.name ASC LIMIT 200");
        $stmt->execute();
    }
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Portofolio prestasi ekstrakurikuler yang sudah terverifikasi.
if ($route === 'extracurricular_achievements') {
    $base = "SELECT ach.id, ach.competition_name, ach.level, ach.rank_achieved, ach.achievement_date,
                    ach.description, ach.verification_status, e.name AS ekskul_name, u.name AS student_name
             FROM extracurricular_achievements ach
             JOIN users u ON ach.student_id = u.id
             LEFT JOIN extracurriculars e ON ach.extracurricular_id = e.id
             WHERE ach.verification_status = 'terverifikasi'";
    if ($role === 'orang_tua') {
        $stmt = $pdo->prepare($base . " AND ach.student_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?) ORDER BY ach.achievement_date DESC LIMIT 50");
        $stmt->execute([$uid]);
    } elseif ($role === 'siswa') {
        $stmt = $pdo->prepare($base . " AND ach.student_id = ? ORDER BY ach.achievement_date DESC LIMIT 50");
        $stmt->execute([$uid]);
    } else {
        $stmt = $pdo->prepare($base . " ORDER BY ach.achievement_date DESC LIMIT 100");
        $stmt->execute();
    }
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Daftar Kelas Live sesuai peran (siswa/orang tua dibatasi kelasnya).
if ($route === 'live_classes') {
    $ctx = getLiveClassViewerContext($pdo, $role, $uid);
    [$scopeSql, $scopeParams] = getLiveClassScopeSql($ctx, 'lc');
    $stmt = $pdo->prepare("
        SELECT lc.id, lc.title, lc.subject, lc.platform, lc.scheduled_at, lc.duration_minutes, lc.status,
               c.name AS class_name, u.name AS teacher_name,
               (SELECT COUNT(*) FROM live_class_attendance lca WHERE lca.live_class_id = lc.id) AS attendee_count
        FROM live_classes lc
        LEFT JOIN classes c ON lc.class_id = c.id
        LEFT JOIN users u ON lc.teacher_id = u.id
        WHERE 1=1 $scopeSql
        ORDER BY FIELD(lc.status, 'live', 'scheduled', 'ended'), lc.scheduled_at DESC
        LIMIT 30
    ");
    $stmt->execute($scopeParams);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

// Detail sesi + lampiran + ringkasan presensi.
if ($route === 'live_class_detail') {
    $lcId = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT lc.*, c.name AS class_name, u.name AS teacher_name FROM live_classes lc LEFT JOIN classes c ON lc.class_id = c.id LEFT JOIN users u ON lc.teacher_id = u.id WHERE lc.id = ? LIMIT 1");
    $stmt->execute([$lcId]);
    $lc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$lc) {
        jsonOut(404, ['status' => 'error', 'message' => 'Sesi tidak ditemukan']);
    }
    if (!canAccessLiveClass($pdo, $lc, $role, $uid)) {
        jsonOut(403, ['status' => 'error', 'message' => 'Tidak berhak mengakses sesi ini']);
    }
    if (!canJoinLiveClass($pdo, $lc, $role, $uid)) {
        unset($lc['meeting_url'], $lc['host_url'], $lc['meeting_password']);
    }
    $stmtRes = $pdo->prepare("SELECT resource_type, title, url FROM live_class_resources WHERE live_class_id = ? ORDER BY id ASC");
    $stmtRes->execute([$lcId]);
    $lc['resources'] = $stmtRes->fetchAll(PDO::FETCH_ASSOC);

    $stmtAtt = $pdo->prepare("SELECT status, COUNT(*) AS total FROM live_class_attendance WHERE live_class_id = ? GROUP BY status");
    $stmtAtt->execute([$lcId]);
    $lc['attendance_summary'] = $stmtAtt->fetchAll(PDO::FETCH_ASSOC);
    jsonOut(200, ['status' => 'ok', 'data' => $lc]);
}

// Tandai hadir (POST id).
if ($route === 'live_class_join' && $method === 'POST') {
    $rawInput = json_decode((string)file_get_contents('php://input'), true);
    $input = is_array($rawInput) ? $rawInput : $_POST;
    $lcId = (int)($input['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
    $stmt->execute([$lcId]);
    $lc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$lc) {
        jsonOut(404, ['status' => 'error', 'message' => 'Sesi tidak ditemukan']);
    }
    if (!canJoinLiveClass($pdo, $lc, $role, $uid)) {
        jsonOut(403, ['status' => 'error', 'message' => 'Tidak dapat bergabung: kelas tidak sesuai atau sesi telah berakhir']);
    }
    if (empty($lc['allow_self_attendance']) && !canManageLiveClass($lc, $role, $uid)) {
        jsonOut(403, ['status' => 'error', 'message' => 'Presensi sesi ini ditandai oleh guru']);
    }
    $device = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Mobile API'), 0, 250);
    $stmtJoin = $pdo->prepare("
        INSERT INTO live_class_attendance (live_class_id, user_id, status, joined_at, ip_address, device)
        VALUES (?, ?, 'hadir', NOW(), ?, ?)
        ON DUPLICATE KEY UPDATE
            joined_at = IF(left_at IS NULL AND status = 'hadir', joined_at, NOW()),
            left_at = NULL,
            status = 'hadir',
            ip_address = VALUES(ip_address),
            device = VALUES(device)
    ");
    $stmtJoin->execute([$lcId, $uid, getClientIp(), $device]);
    jsonOut(200, ['status' => 'ok', 'meeting_url' => $lc['meeting_url'], 'message' => 'Kehadiran tercatat']);
}

// Simpan durasi keluar (POST id).
if ($route === 'live_class_leave' && $method === 'POST') {
    $rawInput = json_decode((string)file_get_contents('php://input'), true);
    $input = is_array($rawInput) ? $rawInput : $_POST;
    $lcId = (int)($input['id'] ?? 0);
    $pdo->prepare("
        UPDATE live_class_attendance
        SET left_at = NOW(), minutes_attended = minutes_attended + GREATEST(0, TIMESTAMPDIFF(MINUTE, joined_at, NOW()))
        WHERE live_class_id = ? AND user_id = ? AND left_at IS NULL AND joined_at IS NOT NULL
    ")->execute([$lcId, $uid]);
    jsonOut(200, ['status' => 'ok', 'message' => 'Durasi kehadiran disimpan']);
}

// Umpan balik siswa (POST id, rating, feedback).
if ($route === 'live_class_feedback' && $method === 'POST') {
    $rawInput = json_decode((string)file_get_contents('php://input'), true);
    $input = is_array($rawInput) ? $rawInput : $_POST;
    $lcId = (int)($input['id'] ?? 0);
    $rating = max(1, min(5, (int)($input['rating'] ?? 5)));
    $feedback = mb_substr(trim((string)($input['feedback'] ?? '')), 0, 2000);

    $stmt = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
    $stmt->execute([$lcId]);
    $lc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$lc || $role !== 'siswa' || !canAccessLiveClass($pdo, $lc, $role, $uid)) {
        jsonOut(403, ['status' => 'error', 'message' => 'Hanya siswa peserta sesi yang dapat mengirim umpan balik']);
    }
    $stmtFb = $pdo->prepare("
        INSERT INTO live_class_feedback (live_class_id, student_id, rating, feedback)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE rating = VALUES(rating), feedback = VALUES(feedback)
    ");
    $stmtFb->execute([$lcId, $uid, $rating, $feedback ?: null]);
    jsonOut(200, ['status' => 'ok', 'message' => 'Umpan balik tersimpan']);
}

jsonOut(404, ['status' => 'error', 'message' => 'Endpoint not found']);
