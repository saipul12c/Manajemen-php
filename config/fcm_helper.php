<?php
/**
 * Helper Firebase Cloud Messaging (HTTP v1) untuk push aplikasi mobile.
 *
 * Konfigurasi:
 *  - env FCM_SERVICE_ACCOUNT_JSON: isi JSON service account Firebase, atau path berkasnya.
 *  - atau baris external_apis api_code = 'fcm_gateway' dengan api_key = JSON service account.
 *
 * Token perangkat didaftarkan aplikasi mobile lewat REST API v1 (route device_token)
 * ke tabel device_tokens. Bila kredensial belum ada, semua fungsi nonaktif dan
 * Web Push browser tetap berjalan seperti biasa.
 */

if (!function_exists('fcmBase64Url')) {
    function fcmBase64Url(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

if (!function_exists('getFcmServiceAccount')) {
    function getFcmServiceAccount(PDO $pdo): ?array {
        $raw = trim((string)($_ENV['FCM_SERVICE_ACCOUNT_JSON'] ?? getenv('FCM_SERVICE_ACCOUNT_JSON') ?: ''));
        if ($raw === '') {
            try {
                $stmt = $pdo->prepare("SELECT api_key FROM external_apis WHERE api_code = 'fcm_gateway' AND is_active = 1 LIMIT 1");
                $stmt->execute();
                $raw = trim((string)$stmt->fetchColumn());
            } catch (Throwable $e) {
                $raw = '';
            }
        }
        if ($raw === '') {
            return null;
        }
        if (!str_starts_with(ltrim($raw), '{') && is_file($raw)) {
            $raw = (string)@file_get_contents($raw);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        foreach (['project_id', 'client_email', 'private_key'] as $key) {
            if (empty($decoded[$key])) {
                return null;
            }
        }
        return $decoded;
    }
}

if (!function_exists('ensureDeviceTokensTable')) {
    function ensureDeviceTokensTable(PDO $pdo): void {
        static $done = false;
        if ($done) {
            return;
        }
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `device_tokens` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `user_id` INT NOT NULL,
                    `token` VARCHAR(255) NOT NULL,
                    `platform` VARCHAR(30) NOT NULL DEFAULT 'android',
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY `uk_device_token` (`token`),
                    KEY `idx_device_user` (`user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Throwable $e) {
            error_log('ensureDeviceTokensTable failed: ' . $e->getMessage());
        }
        $done = true;
    }
}

if (!function_exists('getFcmAccessToken')) {
    function getFcmAccessToken(PDO $pdo, array $serviceAccount): ?string {
        $cached = $_SESSION['fcm_access_token'] ?? null;
        if (is_array($cached) && ($cached['expires'] ?? 0) > time() + 60 && !empty($cached['token'])) {
            return (string)$cached['token'];
        }
        $now = time();
        $header = fcmBase64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = fcmBase64Url(json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $signature = '';
        if (!openssl_sign($header . '.' . $claims, $signature, (string)$serviceAccount['private_key'], OPENSSL_ALGO_SHA256)) {
            error_log('FCM JWT signing failed.');
            return null;
        }
        $assertion = $header . '.' . $claims . '.' . fcmBase64Url($signature);

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $error !== '' || $httpCode !== 200) {
            error_log('FCM token exchange failed (HTTP ' . $httpCode . '): ' . ($error !== '' ? $error : (string)$raw));
            return null;
        }
        $decoded = json_decode((string)$raw, true);
        $token = trim((string)($decoded['access_token'] ?? ''));
        if ($token === '') {
            return null;
        }
        $_SESSION['fcm_access_token'] = ['token' => $token, 'expires' => time() + max(60, (int)($decoded['expires_in'] ?? 3600))];
        return $token;
    }
}

if (!function_exists('sendFcmToUsers')) {
    /**
     * Kirim push FCM ke semua token terdaftar milik pengguna. Best-effort.
     * @return array{sent:int, failed:int, disabled:bool}
     */
    function sendFcmToUsers(PDO $pdo, array $userIds, string $title, string $body, string $url = ''): array {
        $result = ['sent' => 0, 'failed' => 0, 'disabled' => false];
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($id) => $id > 0)));
        if (!$userIds) {
            return $result;
        }
        $serviceAccount = getFcmServiceAccount($pdo);
        if ($serviceAccount === null) {
            $result['disabled'] = true;
            return $result;
        }
        ensureDeviceTokensTable($pdo);
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        try {
            $stmt = $pdo->prepare("SELECT token FROM device_tokens WHERE user_id IN ($placeholders)");
            $stmt->execute($userIds);
            $tokens = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $tokens = [];
        }
        if (!$tokens) {
            return $result;
        }
        $accessToken = getFcmAccessToken($pdo, $serviceAccount);
        if ($accessToken === null) {
            $result['disabled'] = true;
            return $result;
        }

        $endpoint = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode((string)$serviceAccount['project_id']) . '/messages:send';
        foreach ($tokens as $deviceToken) {
            $payload = json_encode([
                'message' => [
                    'token' => (string)$deviceToken,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => ['url' => $url],
                    'android' => ['priority' => 'high', 'notification' => ['click_action' => 'FLUTTER_NOTIFICATION_CLICK']],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $raw = curl_exec($ch);
            $error = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($raw !== false && $error === '' && $httpCode >= 200 && $httpCode < 300) {
                $result['sent']++;
            } else {
                $result['failed']++;
                if ($httpCode === 404 || $httpCode === 400) {
                    // Token tidak valid lagi: bersihkan agar tidak dicoba terus.
                    try {
                        $pdo->prepare("DELETE FROM device_tokens WHERE token = ?")->execute([(string)$deviceToken]);
                    } catch (Throwable $e) {
                    }
                }
                error_log('FCM send failed (HTTP ' . $httpCode . '): ' . ($error !== '' ? $error : (string)$raw));
            }
        }
        return $result;
    }
}
