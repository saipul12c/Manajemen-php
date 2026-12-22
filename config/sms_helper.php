<?php
/**
 * Helper SMS Gateway (Twilio-compatible REST).
 *
 * Konfigurasi: env TWILIO_SID / TWILIO_TOKEN / TWILIO_FROM, atau baris
 * external_apis api_code = 'sms_gateway' (endpoint_url, api_key = Account SID,
 * api_secret = Auth Token), dengan nomor pengirim dari env TWILIO_FROM atau
 * setting sekolah sms_sender_number. Bila belum dikonfigurasi, fungsi
 * mengembalikan disabled tanpa error.
 */

if (!function_exists('normalizePhoneE164')) {
    function normalizePhoneE164(string $phone): string {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            return '+62' . substr($digits, 1);
        }
        if (str_starts_with($digits, '62')) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '8')) {
            return '+62' . $digits;
        }
        return '+' . $digits;
    }
}

if (!function_exists('sendSmsNotification')) {
    function sendSmsNotification(PDO $pdo, string $phone, string $message): array {
        $sid = trim((string)($_ENV['TWILIO_SID'] ?? getenv('TWILIO_SID') ?: ''));
        $token = trim((string)($_ENV['TWILIO_TOKEN'] ?? getenv('TWILIO_TOKEN') ?: ''));
        $from = trim((string)($_ENV['TWILIO_FROM'] ?? getenv('TWILIO_FROM') ?: ''));
        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/{sid}/Messages.json';

        try {
            $stmt = $pdo->prepare("SELECT endpoint_url, api_key, api_secret, is_active FROM external_apis WHERE api_code = 'sms_gateway' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && (int)($row['is_active'] ?? 0) === 1) {
                if ($sid === '') {
                    $sid = trim((string)($row['api_key'] ?? ''));
                }
                if ($token === '') {
                    $token = trim((string)($row['api_secret'] ?? ''));
                }
                if (trim((string)($row['endpoint_url'] ?? '')) !== '') {
                    $endpoint = trim((string)$row['endpoint_url']);
                }
            }
        } catch (Throwable $e) {
        }
        if ($from === '') {
            try {
                $from = trim(getSetting($pdo, 'sms_sender_number', ''));
            } catch (Throwable $e) {
            }
        }

        if ($sid === '' || $token === '' || $from === '' || stripos($sid, 'demo') !== false || stripos($token, 'demo') !== false) {
            return ['success' => false, 'disabled' => true, 'message' => 'SMS Gateway belum dikonfigurasi.'];
        }

        $to = normalizePhoneE164($phone);
        if ($to === '') {
            return ['success' => false, 'disabled' => false, 'message' => 'Nomor telepon tidak valid.'];
        }

        $url = str_replace('{sid}', rawurlencode($sid), $endpoint);
        if (!str_starts_with(strtolower($url), 'https://')) {
            return ['success' => false, 'disabled' => true, 'message' => 'Endpoint SMS harus HTTPS.'];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $sid . ':' . $token,
            CURLOPT_POSTFIELDS => http_build_query([
                'To' => $to,
                'From' => $from,
                'Body' => mb_substr($message, 0, 1000),
            ]),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $error !== '') {
            error_log('SMS send failed: ' . $error);
            return ['success' => false, 'disabled' => false, 'message' => 'Gagal menghubungi SMS gateway.'];
        }
        $ok = $httpCode >= 200 && $httpCode < 300;
        if (!$ok) {
            error_log('SMS gateway rejected (HTTP ' . $httpCode . '): ' . (string)$raw);
        }
        return ['success' => $ok, 'disabled' => false, 'message' => $ok ? 'SMS terkirim.' : 'SMS gateway menolak pesan (HTTP ' . $httpCode . ').'];
    }
}
