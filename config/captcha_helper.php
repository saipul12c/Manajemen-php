<?php
/**
 * Helper Captcha Cloudflare Turnstile untuk form publik.
 *
 * Konfigurasi (Pengaturan Sekolah): captcha_site_key, captcha_secret_key.
 * Bila secret kosong, captcha dinonaktifkan dan verifikasi selalu lolos
 * (form tetap dilindungi CSRF + honeypot) sehingga halaman tidak rusak
 * sebelum administrator mengisi kunci dari dashboard Cloudflare Turnstile.
 */

if (!function_exists('isCaptchaConfigured')) {
    function isCaptchaConfigured(PDO $pdo): bool {
        try {
            $secret = trim(getSetting($pdo, 'captcha_secret_key', ''));
            $siteKey = trim(getSetting($pdo, 'captcha_site_key', ''));
            return $secret !== '' && $siteKey !== '';
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('captchaWidgetHtml')) {
    function captchaWidgetHtml(PDO $pdo): string {
        if (!isCaptchaConfigured($pdo)) {
            return '';
        }
        $siteKey = trim(getSetting($pdo, 'captcha_site_key', ''));
        return '<div class="cf-turnstile" data-sitekey="' . htmlspecialchars($siteKey) . '" data-theme="dark"></div>'
            . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
    }
}

if (!function_exists('verifyCaptchaToken')) {
    /**
     * @return bool true bila captcha nonaktif atau token valid.
     */
    function verifyCaptchaToken(PDO $pdo, ?string $token, ?string $remoteIp = null): bool {
        if (!isCaptchaConfigured($pdo)) {
            return true;
        }
        $token = trim((string)$token);
        if ($token === '') {
            return false;
        }
        $secret = trim(getSetting($pdo, 'captcha_secret_key', ''));
        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => http_build_query(array_filter([
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $remoteIp ?: null,
            ])),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $error !== '') {
            error_log('Captcha verify failed: ' . $error);
            return false;
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) && !empty($decoded['success']);
    }
}
