<?php
/**
 * REST API Gerbang RFID Perpustakaan.
 *
 * Perangkat RFID (ESP32/Arduino) mengirim UID kartu; server mengidentifikasi
 * anggota berdasarkan users.rfid_uid (atau NISN/ID sebagai cadangan), lalu
 * mencatat kunjungan ke buku tamu perpustakaan.
 *
 * Autentikasi: header X-API-KEY atau Authorization: Bearer <kunci>
 * (school_settings.api_gateway_key atau external_apis.api_code = 'rfid_gateway').
 *
 * Body JSON: {"uid": "CARD-UID", "action": "identify|visit", "purpose": "Membaca"}
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-KEY');

require_once __DIR__ . '/../config/database.php';

$school_settings = getSchoolSettings($pdo);
$valid_api_key = trim((string)($school_settings['api_gateway_key'] ?? ''));
if ($valid_api_key === '') {
    try {
        $stmt_rfid = $pdo->prepare("SELECT api_key FROM external_apis WHERE api_code = 'rfid_gateway' AND is_active = 1 LIMIT 1");
        $stmt_rfid->execute();
        $valid_api_key = trim((string)$stmt_rfid->fetchColumn());
    } catch (Exception $e) {
    }
}
if ($valid_api_key === '') {
    http_response_code(503);
    echo json_encode(['status' => 'error', 'code' => 'GATEWAY_UNCONFIGURED', 'message' => 'API key gerbang RFID perpustakaan belum dikonfigurasi administrator.']);
    exit;
}

$received_key = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
if ($received_key === '' && !empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/Bearer\s+(.*)$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $m)) {
    $received_key = trim($m[1]);
}
if ($received_key === '' || !hash_equals($valid_api_key, $received_key)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'UNAUTHORIZED', 'message' => 'API key gerbang tidak valid.']);
    exit;
}

$json = json_decode((string)file_get_contents('php://input'), true) ?: [];
$uid = trim((string)($json['uid'] ?? $json['rfid_uid'] ?? $json['card_uid'] ?? $_POST['uid'] ?? $_GET['uid'] ?? ''));
$action = trim((string)($json['action'] ?? $_POST['action'] ?? 'visit'));
$purpose = trim((string)($json['purpose'] ?? $_POST['purpose'] ?? 'Membaca / Belajar'));

if ($uid === '' || strlen($uid) > 60) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => 'UID kartu wajib dikirim (maksimal 60 karakter).']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT u.id, u.name, u.role, u.nisn, u.gender, u.status, c.name AS class_name
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE u.rfid_uid = ? OR u.nisn = ? OR u.id = ?
        LIMIT 1
    ");
    $stmt->execute([$uid, $uid, is_numeric($uid) ? (int)$uid : 0]);
    $member = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $member = false;
}

if (!$member || ($member['status'] ?? 'aktif') !== 'aktif') {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'Kartu tidak dikenali atau anggota tidak aktif. Daftarkan UID kartu di halaman Buku Tamu Perpustakaan.']);
    exit;
}

$memberRole = in_array($member['role'], ['siswa', 'guru', 'staf'], true) ? $member['role'] : 'umum';
$memberPayload = [
    'id' => (int)$member['id'],
    'name' => $member['name'],
    'role' => $memberRole,
    'nisn' => $member['nisn'],
    'class_name' => $member['class_name'],
    'gender' => $member['gender'],
];

if ($action === 'identify') {
    $activeLoans = 0;
    $unpaidFines = 0;
    try {
        $stmtLoan = $pdo->prepare("SELECT COUNT(*) AS active_loans, COALESCE(SUM(CASE WHEN fine_amount > 0 AND (fine_status = 'belum_dibayar' OR fine_status IS NULL) THEN fine_amount ELSE 0 END), 0) AS unpaid_fines FROM library_loans WHERE user_id = ? AND (status = 'dipinjam' OR fine_amount > 0)");
        $stmtLoan->execute([(int)$member['id']]);
        $loanRow = $stmtLoan->fetch(PDO::FETCH_ASSOC) ?: [];
        $activeLoans = (int)($loanRow['active_loans'] ?? 0);
        $unpaidFines = (float)($loanRow['unpaid_fines'] ?? 0);
    } catch (Throwable $e) {
    }
    echo json_encode([
        'status' => 'ok',
        'data' => array_merge($memberPayload, [
            'active_loans' => $activeLoans,
            'unpaid_fines' => $unpaidFines,
        ]),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// action = visit: catat kunjungan (dedupe satu kunjungan per anggota per hari).
$today = date('Y-m-d');
$already = false;
try {
    $stmtChk = $pdo->prepare("SELECT id FROM library_visitors WHERE user_id = ? AND visit_date = ? LIMIT 1");
    $stmtChk->execute([(int)$member['id'], $today]);
    $already = (bool)$stmtChk->fetchColumn();
    if (!$already) {
        $pdo->prepare("
            INSERT INTO library_visitors (user_id, name, role, identifier, class_name, gender, purpose, visit_date, visit_time, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Presensi RFID perpustakaan')
        ")->execute([
            (int)$member['id'], $member['name'], $memberRole, $member['nisn'], $member['class_name'],
            $member['gender'], mb_substr($purpose, 0, 150), $today, date('H:i:s'),
        ]);
        logActivity($pdo, 'RFID_LIBRARY_VISIT', "Kunjungan perpustakaan via RFID: {$member['name']}");
    }
} catch (Throwable $e) {
    error_log('RFID library visit failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Gagal mencatat kunjungan perpustakaan.']);
    exit;
}

echo json_encode([
    'status' => 'ok',
    'message' => $already ? 'Kunjungan hari ini sudah tercatat sebelumnya.' : 'Selamat datang di perpustakaan!',
    'data' => array_merge($memberPayload, ['already_visited_today' => $already]),
], JSON_UNESCAPED_UNICODE);
