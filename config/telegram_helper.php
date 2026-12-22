<?php
/**
 * Helper notifikasi Telegram untuk alert admin/IT (backup gagal, pembayaran masuk).
 *
 * Konfigurasi dibaca dari env TELEGRAM_BOT_TOKEN & TELEGRAM_CHAT_ID (dapat dipakai
 * saat database tidak tersedia), atau dari tabel external_apis dengan
 * api_code = 'telegram_gateway' (api_key = bot token, api_secret = chat id).
 * Bila belum dikonfigurasi, fungsi mengembalikan disabled tanpa error.
 */

if (!function_exists('sendTelegramMessage')) {
    function sendTelegramMessage(?PDO $pdo, string $text): array {
        $token = trim((string)($_ENV['TELEGRAM_BOT_TOKEN'] ?? getenv('TELEGRAM_BOT_TOKEN') ?: ''));
        $chatId = trim((string)($_ENV['TELEGRAM_CHAT_ID'] ?? getenv('TELEGRAM_CHAT_ID') ?: ''));
        $endpoint = 'https://api.telegram.org';

        if (($token === '' || $chatId === '') && $pdo !== null) {
            try {
                $stmt = $pdo->prepare("SELECT endpoint_url, api_key, api_secret, is_active FROM external_apis WHERE api_code = 'telegram_gateway' LIMIT 1");
                $stmt->execute();
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && (int)($row['is_active'] ?? 0) === 1) {
                    if ($token === '') {
                        $token = trim((string)($row['api_key'] ?? ''));
                    }
                    if ($chatId === '') {
                        $chatId = trim((string)($row['api_secret'] ?? ''));
                    }
                    if (trim((string)($row['endpoint_url'] ?? '')) !== '') {
                        $endpoint = rtrim(trim((string)$row['endpoint_url']), '/');
                    }
                }
            } catch (Throwable $e) {
                // Pakai nilai env saja.
            }
        }

        if ($token === '' || $chatId === '' || stripos($token, 'demo') !== false || stripos($token, 'example') !== false) {
            return ['success' => false, 'disabled' => true, 'message' => 'Telegram belum dikonfigurasi.'];
        }
        if (!str_starts_with(strtolower($endpoint), 'https://')) {
            return ['success' => false, 'disabled' => true, 'message' => 'Endpoint Telegram harus HTTPS.'];
        }

        $ch = curl_init($endpoint . '/bot' . $token . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'chat_id' => $chatId,
                'text' => mb_substr($text, 0, 4000),
                'disable_web_page_preview' => 'true',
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
            error_log('Telegram send failed: ' . $error);
            return ['success' => false, 'disabled' => false, 'message' => 'Gagal menghubungi Telegram: ' . $error];
        }
        $decoded = json_decode((string)$raw, true);
        $ok = $httpCode >= 200 && $httpCode < 300 && is_array($decoded) && !empty($decoded['ok']);
        if (!$ok) {
            error_log('Telegram rejected message (HTTP ' . $httpCode . '): ' . (string)$raw);
        }
        return ['success' => $ok, 'disabled' => false, 'message' => $ok ? 'Terkirim.' : 'Telegram menolak pesan (HTTP ' . $httpCode . ').'];
    }
}
