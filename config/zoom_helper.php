<?php
/**
 * Helper Zoom Meeting API (Server-to-Server OAuth).
 *
 * Konfigurasi: env ZOOM_CLIENT_ID / ZOOM_CLIENT_SECRET / ZOOM_ACCOUNT_ID, atau
 * baris external_apis api_code = 'zoom_gateway' dengan api_key = Client ID,
 * api_secret = Client Secret, dan Account ID di custom_headers berupa JSON
 * {"account_id":"..."} (atau env ZOOM_ACCOUNT_ID).
 * Bila belum dikonfigurasi, pemanggil meminta guru menempel tautan manual.
 */

if (!function_exists('getZoomConfig')) {
    function getZoomConfig(PDO $pdo): array {
        $config = [
            'enabled' => false,
            'client_id' => trim((string)($_ENV['ZOOM_CLIENT_ID'] ?? getenv('ZOOM_CLIENT_ID') ?: '')),
            'client_secret' => trim((string)($_ENV['ZOOM_CLIENT_SECRET'] ?? getenv('ZOOM_CLIENT_SECRET') ?: '')),
            'account_id' => trim((string)($_ENV['ZOOM_ACCOUNT_ID'] ?? getenv('ZOOM_ACCOUNT_ID') ?: '')),
        ];
        try {
            $stmt = $pdo->prepare("SELECT api_key, api_secret, custom_headers, is_active FROM external_apis WHERE api_code = 'zoom_gateway' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && (int)($row['is_active'] ?? 0) === 1) {
                if (trim((string)($row['api_key'] ?? '')) !== '') {
                    $config['client_id'] = trim((string)$row['api_key']);
                }
                if (trim((string)($row['api_secret'] ?? '')) !== '') {
                    $config['client_secret'] = trim((string)$row['api_secret']);
                }
                $headers = json_decode((string)($row['custom_headers'] ?? ''), true);
                if (is_array($headers) && trim((string)($headers['account_id'] ?? '')) !== '') {
                    $config['account_id'] = trim((string)$headers['account_id']);
                }
            }
        } catch (Throwable $e) {
        }
        $isPlaceholder = static function (string $value): bool {
            return $value === '' || stripos($value, 'demo') !== false || stripos($value, 'example') !== false || stripos($value, 'xxxx') !== false;
        };
        $config['enabled'] = !$isPlaceholder($config['client_id'])
            && !$isPlaceholder($config['client_secret'])
            && !$isPlaceholder($config['account_id']);
        return $config;
    }
}

if (!function_exists('getZoomAccessToken')) {
    function getZoomAccessToken(PDO $pdo): ?string {
        $cached = $_SESSION['zoom_access_token'] ?? null;
        if (is_array($cached) && ($cached['expires'] ?? 0) > time() + 60 && !empty($cached['token'])) {
            return (string)$cached['token'];
        }
        $config = getZoomConfig($pdo);
        if (!$config['enabled']) {
            return null;
        }
        $ch = curl_init('https://zoom.us/oauth/token?' . http_build_query([
            'grant_type' => 'account_credentials',
            'account_id' => $config['account_id'],
        ]));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $config['client_id'] . ':' . $config['client_secret'],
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
            error_log('Zoom token request failed (HTTP ' . $httpCode . '): ' . ($error !== '' ? $error : (string)$raw));
            return null;
        }
        $decoded = json_decode((string)$raw, true);
        $token = trim((string)($decoded['access_token'] ?? ''));
        if ($token === '') {
            return null;
        }
        $_SESSION['zoom_access_token'] = [
            'token' => $token,
            'expires' => time() + max(60, (int)($decoded['expires_in'] ?? 3600)),
        ];
        return $token;
    }
}

if (!function_exists('createZoomMeeting')) {
    /**
     * @return array{success:bool, join_url?:string, message?:string}
     */
    function createZoomMeeting(PDO $pdo, string $topic, int $durationMinutes, string $startTime): array {
        if (!getZoomConfig($pdo)['enabled']) {
            return ['success' => false, 'message' => 'Zoom API belum dikonfigurasi.'];
        }
        $token = getZoomAccessToken($pdo);
        if ($token === null) {
            return ['success' => false, 'message' => 'Gagal mendapatkan token Zoom. Periksa Client ID/Secret/Account ID.'];
        }
        $start = date('Y-m-d\TH:i:s', strtotime($startTime) ?: time());
        $payload = [
            'topic' => mb_substr($topic, 0, 200),
            'type' => 2,
            'start_time' => $start,
            'duration' => max(15, min(600, $durationMinutes)),
            'timezone' => 'Asia/Jakarta',
            'settings' => [
                'join_before_host' => true,
                'waiting_room' => false,
                'mute_upon_entry' => true,
                'auto_recording' => 'none',
            ],
        ];
        $ch = curl_init('https://api.zoom.us/v2/users/me/meetings');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $error !== '') {
            error_log('Zoom create meeting failed: ' . $error);
            return ['success' => false, 'message' => 'Gagal menghubungi Zoom.'];
        }
        $decoded = json_decode((string)$raw, true);
        $joinUrl = trim((string)($decoded['join_url'] ?? ''));
        if ($httpCode < 200 || $httpCode >= 300 || $joinUrl === '') {
            error_log('Zoom rejected meeting creation (HTTP ' . $httpCode . '): ' . (string)$raw);
            return ['success' => false, 'message' => 'Zoom menolak pembuatan meeting (HTTP ' . $httpCode . '). Isi tautan manual bila perlu.'];
        }
        return [
            'success'    => true,
            'join_url'   => $joinUrl,
            'meeting_id' => (string)($decoded['id'] ?? ''),
            'start_url'  => trim((string)($decoded['start_url'] ?? '')),
        ];
    }
}

if (!function_exists('updateZoomMeeting')) {
    /**
     * Perbarui meeting Zoom (judul, jadwal, durasi).
     * @return array{success:bool,message?:string}
     */
    function updateZoomMeeting(PDO $pdo, string $meetingId, array $data): array {
        if ($meetingId === '' || !getZoomConfig($pdo)['enabled']) {
            return ['success' => false, 'message' => 'Zoom API belum dikonfigurasi.'];
        }
        $token = getZoomAccessToken($pdo);
        if ($token === null) {
            return ['success' => false, 'message' => 'Gagal mendapatkan token Zoom.'];
        }
        $payload = [];
        if (isset($data['topic'])) {
            $payload['topic'] = mb_substr((string)$data['topic'], 0, 200);
        }
        if (isset($data['start_time'])) {
            $payload['start_time'] = date('Y-m-d\TH:i:s', strtotime((string)$data['start_time']) ?: time());
            $payload['timezone'] = 'Asia/Jakarta';
        }
        if (isset($data['duration'])) {
            $payload['duration'] = max(15, min(600, (int)$data['duration']));
        }
        if (empty($payload)) {
            return ['success' => false, 'message' => 'Tidak ada data meeting yang diperbarui.'];
        }

        $ch = curl_init('https://api.zoom.us/v2/meetings/' . rawurlencode($meetingId));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PATCH',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $error !== '') {
            return ['success' => false, 'message' => 'Gagal menghubungi Zoom.'];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            error_log('Zoom update meeting rejected (HTTP ' . $httpCode . '): ' . (string)$raw);
            return ['success' => false, 'message' => 'Zoom menolak pembaruan meeting (HTTP ' . $httpCode . ').'];
        }
        return ['success' => true];
    }
}

if (!function_exists('deleteZoomMeeting')) {
    /**
     * Hapus meeting Zoom.
     * @return array{success:bool,message?:string}
     */
    function deleteZoomMeeting(PDO $pdo, string $meetingId): array {
        if ($meetingId === '' || !getZoomConfig($pdo)['enabled']) {
            return ['success' => false, 'message' => 'Zoom API belum dikonfigurasi.'];
        }
        $token = getZoomAccessToken($pdo);
        if ($token === null) {
            return ['success' => false, 'message' => 'Gagal mendapatkan token Zoom.'];
        }
        $ch = curl_init('https://api.zoom.us/v2/meetings/' . rawurlencode($meetingId));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $error !== '') {
            return ['success' => false, 'message' => 'Gagal menghubungi Zoom.'];
        }
        if (!in_array($httpCode, [200, 204], true)) {
            error_log('Zoom delete meeting rejected (HTTP ' . $httpCode . '): ' . (string)$raw);
            return ['success' => false, 'message' => 'Zoom menolak penghapusan meeting (HTTP ' . $httpCode . ').'];
        }
        return ['success' => true];
    }
}
