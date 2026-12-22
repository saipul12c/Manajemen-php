<?php
/**
 * Endpoint Langganan Web Push Notification (PWA / Browser)
 * Manajemen-PHP
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed']);
    exit;
}

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$raw = json_decode(file_get_contents('php://input'), true);
if (!is_array($raw)) {
    $raw = [];
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($raw['csrf_token'] ?? ($_POST['csrf_token'] ?? null));
if (!is_string($csrfToken) || !validateCsrfToken($csrfToken, false)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
    exit;
}

if (!isWebPushConfigured($pdo)) {
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'Web Push is not configured']);
    exit;
}

$endpoint = trim((string)($raw['endpoint'] ?? ''));
$p256dh = trim((string)($raw['keys']['p256dh'] ?? ''));
$auth = trim((string)($raw['keys']['auth'] ?? ''));

if (
    !isAllowedWebPushEndpoint($endpoint)
    || $p256dh === ''
    || $auth === ''
) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid push subscription payload']);
    exit;
}

$ok = savePushSubscription($pdo, (int)$_SESSION['user_id'], $endpoint, $p256dh, $auth, $_SERVER['HTTP_USER_AGENT'] ?? '');
if (!$ok) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to save push subscription']);
    exit;
}

$testPushSent = queueUserPushNotification(
    $pdo,
    (int)$_SESSION['user_id'],
    'Notifikasi Push Aktif',
    'Perangkat ini berhasil berlangganan notifikasi sekolah.',
    './index.php'
);
echo json_encode([
    'status' => 'ok',
    'test_notification_sent' => $testPushSent > 0,
]);
