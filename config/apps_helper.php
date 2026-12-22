<?php
/**
 * Helper paket aplikasi sekolah (APK Android).
 *
 * APK disimpan di uploads/apps/ dengan nama file yang sudah ditentukan.
 * Tombol unduh di apps.php dan dashboard/apps_hub.php aktif otomatis
 * begitu file APK tersedia di folder tersebut.
 */
declare(strict_types=1);

if (!function_exists('schoolAppPackages')) {
    /**
     * Katalog paket APK yang dikenali aplikasi.
     *
     * @return array<string, array{file: string, download_name: string, title_key: string, title_fallback: string}>
     */
    function schoolAppPackages(): array {
        return [
            'cbt' => [
                'file' => 'cbt-app.apk',
                'download_name' => 'CBT-Sekolah.apk',
                'title_key' => 'apps.cbt_title',
                'title_fallback' => 'CBT Ujian Sekolah',
            ],
            'presensi' => [
                'file' => 'presensi-app.apk',
                'download_name' => 'Presensi-Sekolah.apk',
                'title_key' => 'apps.presensi_title',
                'title_fallback' => 'Presensi Siswa & Guru',
            ],
            'perpustakaan' => [
                'file' => 'perpustakaan-app.apk',
                'download_name' => 'Perpustakaan-Sekolah.apk',
                'title_key' => 'apps.perpus_title',
                'title_fallback' => 'E-Perpustakaan Digital',
            ],
        ];
    }
}

if (!function_exists('checkApkStatus')) {
    /**
     * Cek apakah file APK tersedia di uploads/apps/.
     *
     * @param string $filename  Nama file di uploads/apps/.
     * @param string $urlPrefix Prefix URL relatif terhadap halaman pemanggil,
     *                          misal '../' saat dipanggil dari dashboard/.
     * @return array{available: bool, url: string, size: string, updated_at: string}
     */
    function checkApkStatus(string $filename, string $urlPrefix = ''): array {
        $filePath = dirname(__DIR__) . '/uploads/apps/' . basename($filename);
        if (is_file($filePath) && filesize($filePath) > 0) {
            $bytes = (int) filesize($filePath);
            $sizeStr = ($bytes >= 1048576)
                ? round($bytes / 1048576, 1) . ' MB'
                : round($bytes / 1024, 0) . ' KB';
            return [
                'available' => true,
                'url' => $urlPrefix . 'uploads/apps/' . rawurlencode(basename($filename)),
                'size' => $sizeStr,
                'updated_at' => date('d M Y', (int) filemtime($filePath)),
            ];
        }
        return [
            'available' => false,
            'url' => '#',
            'size' => '',
            'updated_at' => '',
        ];
    }
}
