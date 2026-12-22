<?php
/**
 * Helper integrasi TTE tersertifikasi (BSrE) & e-Meterai (PERURI).
 *
 * TTE lokal berbasis QR Code tetap menjadi mekanisme aktif di sistem ini.
 * Helper ini menyiapkan jalur integrasi resmi: bila sekolah memiliki kontrak
 * dan kredensial BSrE/PERURI, administrator mengisi baris external_apis
 * (api_code 'bsre_esign' / 'emeterai_peruri') lalu fungsi ini dapat memanggil
 * endpoint resmi. Kontrak payload mengikuti dokumen teknis penyedia; nilai di
 * bawah adalah bentuk umum (JSON base64 dokumen + metadata) yang dapat
 * disesuaikan melalui payload_template.
 *
 * Tanpa kredensial valid, fungsi mengembalikan disabled dan alur cetak tetap
 * memakai TTE QR lokal.
 */

if (!function_exists('getEsignConfig')) {
    function getEsignConfig(PDO $pdo, string $apiCode): array {
        $allowed = ['bsre_esign', 'emeterai_peruri'];
        if (!in_array($apiCode, $allowed, true)) {
            return ['enabled' => false];
        }
        $config = ['enabled' => false, 'endpoint' => '', 'api_key' => '', 'api_secret' => '', 'auth_type' => 'bearer', 'auth_header' => 'Authorization', 'payload_template' => ''];
        try {
            $stmt = $pdo->prepare("SELECT * FROM external_apis WHERE api_code = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$apiCode]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $row = false;
        }
        if (!$row) {
            return $config;
        }
        $config['endpoint'] = trim((string)($row['endpoint_url'] ?? ''));
        $config['api_key'] = trim((string)($row['api_key'] ?? ''));
        $config['api_secret'] = trim((string)($row['api_secret'] ?? ''));
        $config['auth_type'] = (string)($row['auth_type'] ?? 'bearer');
        $config['auth_header'] = trim((string)($row['auth_header_name'] ?? 'Authorization')) ?: 'Authorization';
        $config['payload_template'] = (string)($row['payload_template'] ?? '');
        $isPlaceholder = static function (string $v): bool {
            return $v === '' || stripos($v, 'demo') !== false || stripos($v, 'example') !== false || stripos($v, 'xxxx') !== false;
        };
        $config['enabled'] = str_starts_with(strtolower($config['endpoint']), 'https://') && !$isPlaceholder($config['api_key']);
        return $config;
    }
}

if (!function_exists('requestDocumentEsign')) {
    /**
     * Kirim dokumen ke layanan TTE/e-meterai resmi.
     *
     * @param string $apiCode        'bsre_esign' atau 'emeterai_peruri'
     * @param string $documentBase64 Isi dokumen (PDF) dalam base64
     * @param array  $metadata       Mis. ['nik' => ..., 'passphrase' => ..., 'doc_type' => ...]
     * @return array{success:bool, disabled:bool, message:string, response?:mixed}
     */
    function requestDocumentEsign(PDO $pdo, string $apiCode, string $documentBase64, array $metadata = []): array {
        $config = getEsignConfig($pdo, $apiCode);
        if (!$config['enabled']) {
            return ['success' => false, 'disabled' => true, 'message' => 'Layanan TTE/e-meterai resmi belum dikonfigurasi (kontrak & kredensial BSrE/PERURI diperlukan).'];
        }
        if ($documentBase64 === '') {
            return ['success' => false, 'disabled' => false, 'message' => 'Dokumen kosong.'];
        }
        if (function_exists('validateExternalUrlAntiSsrf')) {
            $ssrf = validateExternalUrlAntiSsrf($config['endpoint'], false);
            if (!($ssrf['valid'] ?? false)) {
                return ['success' => false, 'disabled' => false, 'message' => 'Endpoint TTE tidak valid: ' . ($ssrf['message'] ?? 'ditolak')];
            }
        }

        $payload = ['document' => $documentBase64, 'metadata' => $metadata];
        $template = trim($config['payload_template']);
        if ($template !== '' && str_contains($template, '{document}')) {
            $rendered = str_replace(
                ['{document}', '{metadata_json}'],
                [$documentBase64, json_encode($metadata, JSON_UNESCAPED_UNICODE)],
                $template
            );
            $decoded = json_decode($rendered, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($config['auth_type'] === 'basic') {
            $headers[] = $config['auth_header'] . ': Basic ' . base64_encode($config['api_key'] . ':' . $config['api_secret']);
        } elseif ($config['auth_type'] === 'header') {
            $headers[] = $config['auth_header'] . ': ' . $config['api_key'];
        } else {
            $headers[] = $config['auth_header'] . ': Bearer ' . $config['api_key'];
        }

        $ch = curl_init($config['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $error !== '') {
            error_log('Esign request failed: ' . $error);
            return ['success' => false, 'disabled' => false, 'message' => 'Gagal menghubungi layanan TTE: ' . $error];
        }
        $decoded = json_decode((string)$raw, true);
        $ok = $httpCode >= 200 && $httpCode < 300;
        if (!$ok) {
            error_log('Esign rejected (HTTP ' . $httpCode . '): ' . (string)$raw);
        }
        return ['success' => $ok, 'disabled' => false, 'message' => $ok ? 'Dokumen berhasil diproses layanan TTE.' : 'Layanan TTE menolak permintaan (HTTP ' . $httpCode . ').', 'response' => $decoded ?? $raw];
    }
}
