<?php
/**
 * Single Sign-On (SSO) Google OAuth2 Callback (belajar.id / Gmail)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../config/database.php';

if (function_exists('isDbConnected') && !isDbConnected()) {
    header('Location: login.php?error=' . urlencode('Login SSO Google dinonaktifkan sementara karena koneksi database terputus.'));
    exit;
}

$clientId = trim(getSetting($pdo, 'google_sso_client_id', $_ENV['GOOGLE_CLIENT_ID'] ?? ''));
$clientSecret = trim(getSetting($pdo, 'google_sso_client_secret', $_ENV['GOOGLE_CLIENT_SECRET'] ?? ''));
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$safeHost = getSafeHttpHost();
$redirectUri = $scheme . '://' . $safeHost . dirname($_SERVER['SCRIPT_NAME']) . '/google_callback.php';

if ($clientId === '' || $clientSecret === '') {
    header('Location: login.php?error=' . urlencode('SSO Google belum dikonfigurasi oleh Administrator di Pengaturan Sekolah.'));
    exit;
}

if (!isset($_GET['code'])) {
    $state = bin2hex(random_bytes(16));
    $_SESSION['google_oauth_state'] = $state;
    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'prompt' => 'select_account',
    ]);
    header('Location: ' . $authUrl);
    exit;
}

if (!isset($_GET['state']) || !hash_equals($_SESSION['google_oauth_state'] ?? '', $_GET['state'])) {
    header('Location: login.php?error=' . urlencode('Validasi state SSO Google gagal.'));
    exit;
}
unset($_SESSION['google_oauth_state']);

$ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'code' => $_GET['code'],
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
    ]),
]);
$tokenResp = json_decode((string)curl_exec($ch), true);

if (empty($tokenResp['access_token'])) {
    header('Location: login.php?error=' . urlencode('Gagal menukar kode otorisasi Google.'));
    exit;
}

$chUser = curl_init('https://www.googleapis.com/oauth2/v3/userinfo');
curl_setopt_array($chUser, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tokenResp['access_token']],
]);
$gUser = json_decode((string)curl_exec($chUser), true);

$email = trim($gUser['email'] ?? '');
$emailVerified = !empty($gUser['email_verified']) && ($gUser['email_verified'] === true || $gUser['email_verified'] === 'true' || $gUser['email_verified'] === 1 || $gUser['email_verified'] === '1');
if ($email === '' || !$emailVerified) {
    header('Location: login.php?error=' . urlencode('Email Google tidak ditemukan atau belum terverifikasi.'));
    exit;
}

$stmt = $pdo->prepare("SELECT id, name, email, role, status, two_factor_secret, two_factor_enabled FROM users WHERE email = ? LIMIT 1");
$stmt->execute([$email]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user || $user['status'] !== 'aktif') {
    header('Location: login.php?error=' . urlencode('Akun Google (' . $email . ') belum terdaftar atau tidak aktif di portal sekolah.'));
    exit;
}

$user_status = $user['status'] ?? 'aktif';
$has_2fa = (!empty($user['two_factor_enabled']) && (int)$user['two_factor_enabled'] === 1 && !empty($user['two_factor_secret']));

if ($has_2fa) {
    $_SESSION['2fa_pending'] = true;
    $_SESSION['2fa_user'] = [
        'id'     => $user['id'],
        'name'   => $user['name'],
        'email'  => $user['email'],
        'role'   => $user['role'] ?? 'siswa',
        'status' => $user_status
    ];
    header('Location: login.php?step=2fa');
    exit;
}

session_regenerate_id(true);
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$_SESSION['user_id'] = (int)$user['id'];
$_SESSION['user_name'] = $user['name'];
$_SESSION['user_email'] = $user['email'];
$_SESSION['user_role'] = $user['role'];
$_SESSION['user_status'] = $user_status;
logActivity($pdo, 'SSO_GOOGLE_LOGIN', "Login SSO Google berhasil untuk {$user['email']}");
header('Location: ../dashboard/index.php');
exit;
