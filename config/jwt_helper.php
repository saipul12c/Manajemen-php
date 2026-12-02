<?php
/**
 * Pure PHP HS256 JWT Helper for REST API v1
 * Manajemen-PHP
 */

if (!function_exists('base64UrlEncode')) {
    function base64UrlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

if (!function_exists('base64UrlDecode')) {
    function base64UrlDecode(string $data): string {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }
}

if (!function_exists('getJwtSecretKey')) {
    function getJwtSecretKey(?PDO $pdo = null): string {
        $envSecret = $_ENV['JWT_SECRET'] ?? getenv('JWT_SECRET') ?: '';
        if ($envSecret !== '') {
            return $envSecret;
        }
        if ($pdo !== null && function_exists('getSetting')) {
            $dbSecret = getSetting($pdo, 'jwt_secret_key', '');
            if ($dbSecret !== '') {
                return $dbSecret;
            }
            try {
                $generated = bin2hex(random_bytes(32));
                $stmt = $pdo->prepare("INSERT INTO school_settings (setting_key, setting_value) VALUES ('jwt_secret_key', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                $stmt->execute([$generated]);
                return $generated;
            } catch (Throwable $e) {}
        }
        $secretFile = __DIR__ . '/.jwt_secret';
        if (is_file($secretFile) && is_readable($secretFile)) {
            $fileSecret = trim((string)@file_get_contents($secretFile));
            if ($fileSecret !== '') {
                return $fileSecret;
            }
        }
        $ephemeral = bin2hex(random_bytes(32));
        @file_put_contents($secretFile, $ephemeral);
        return $ephemeral;
    }
}

if (!function_exists('jwtEncode')) {
    function jwtEncode(array $payload, string $secret, int $ttlSeconds = 86400): string {
        $header = ['typ' => 'JWT', 'alg' => 'HS256'];
        $now = time();
        $payload['iat'] = $payload['iat'] ?? $now;
        $payload['exp'] = $payload['exp'] ?? ($now + $ttlSeconds);

        $segments = [
            base64UrlEncode(json_encode($header, JSON_UNESCAPED_UNICODE)),
            base64UrlEncode(json_encode($payload, JSON_UNESCAPED_UNICODE)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = base64UrlEncode($signature);

        return implode('.', $segments);
    }
}

if (!function_exists('jwtDecode')) {
    function jwtDecode(string $token, string $secret): ?array {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }
        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode(base64UrlDecode($headerB64), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            return null;
        }
        $signingInput = $headerB64 . '.' . $payloadB64;
        $expectedSig = base64UrlEncode(hash_hmac('sha256', $signingInput, $secret, true));
        if (!hash_equals($expectedSig, $sigB64)) {
            return null;
        }
        $payload = json_decode(base64UrlDecode($payloadB64), true);
        if (!is_array($payload)) {
            return null;
        }
        if (!isset($payload['exp']) || !is_numeric($payload['exp']) || (int)$payload['exp'] < time()) {
            return null;
        }
        return $payload;
    }
}
