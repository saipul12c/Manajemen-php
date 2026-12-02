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
    jsonOut(200, ['status' => 'ok', 'api' => 'Manajemen-PHP REST API v1', 'timestamp' => date('c')]);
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
    $stmt = $pdo->prepare("SELECT date, status, notes FROM student_attendance WHERE student_id = ? ORDER BY date DESC LIMIT 30");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'bills') {
    $stmt = $pdo->prepare("SELECT id, title, amount, due_date, status FROM student_bills WHERE student_id = ? ORDER BY due_date DESC LIMIT 20");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($route === 'grades') {
    $stmt = $pdo->prepare("SELECT e.subject, e.title, es.score, es.submitted_at FROM exam_submissions es JOIN exams e ON es.exam_id = e.id WHERE es.student_id = ? ORDER BY es.submitted_at DESC LIMIT 20");
    $stmt->execute([$uid]);
    jsonOut(200, ['status' => 'ok', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

jsonOut(404, ['status' => 'error', 'message' => 'Endpoint not found']);
