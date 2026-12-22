<?php
/**
 * Helper cuaca sekolah dari Open-Meteo (API publik, tanpa API key).
 *
 * Koordinat diambil dari Pengaturan Sekolah (school_latitude/longitude).
 * Hasil di-cache di session selama 30 menit agar dashboard tidak memanggil
 * API pada setiap halaman. Kegagalan jaringan mengembalikan null dan widget
 * disembunyikan (tidak mengganggu halaman).
 */

if (!function_exists('getWmoWeatherInfo')) {
    function getWmoWeatherInfo(int $code): array {
        return match (true) {
            $code === 0 => ['label' => 'Cerah', 'icon' => 'fa-sun'],
            in_array($code, [1, 2], true) => ['label' => 'Cerah Berawan', 'icon' => 'fa-cloud-sun'],
            $code === 3 => ['label' => 'Berawan', 'icon' => 'fa-cloud'],
            in_array($code, [45, 48], true) => ['label' => 'Kabut', 'icon' => 'fa-smog'],
            in_array($code, [51, 53, 55, 56, 57], true) => ['label' => 'Gerimis', 'icon' => 'fa-cloud-rain'],
            in_array($code, [61, 63, 65, 66, 67, 80, 81, 82], true) => ['label' => 'Hujan', 'icon' => 'fa-cloud-showers-heavy'],
            in_array($code, [71, 73, 75, 77, 85, 86], true) => ['label' => 'Salju', 'icon' => 'fa-snowflake'],
            in_array($code, [95, 96, 99], true) => ['label' => 'Badai Petir', 'icon' => 'fa-cloud-bolt'],
            default => ['label' => 'Cuaca Lokal', 'icon' => 'fa-cloud'],
        };
    }
}

if (!function_exists('getSchoolWeather')) {
    function getSchoolWeather(float $lat, float $lon): ?array {
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            return null;
        }
        $cacheKey = 'school_weather_' . round($lat, 3) . '_' . round($lon, 3);
        $cached = $_SESSION[$cacheKey] ?? null;
        if (is_array($cached) && ($cached['ts'] ?? 0) > time() - 1800) {
            return $cached['data'];
        }

        $url = 'https://api.open-meteo.com/v1/forecast?latitude=' . rawurlencode((string)$lat)
            . '&longitude=' . rawurlencode((string)$lon)
            . '&current=temperature_2m,weather_code&timezone=auto';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $error !== '' || $httpCode !== 200) {
            return null;
        }
        $decoded = json_decode((string)$raw, true);
        $current = $decoded['current'] ?? null;
        if (!is_array($current) || !isset($current['temperature_2m'])) {
            return null;
        }
        $info = getWmoWeatherInfo((int)($current['weather_code'] ?? -1));
        $data = [
            'temperature' => round((float)$current['temperature_2m']),
            'label' => $info['label'],
            'icon' => $info['icon'],
        ];
        $_SESSION[$cacheKey] = ['ts' => time(), 'data' => $data];
        return $data;
    }
}
