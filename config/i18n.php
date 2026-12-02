<?php
/**
 * Multi-Language (i18n) Helper - Indonesia (id) & English (en)
 * Manajemen-PHP
 */

if (!function_exists('getCurrentLang')) {
    function getCurrentLang(): string {
        if (isset($_GET['lang']) && in_array($_GET['lang'], ['id', 'en'], true)) {
            $lang = $_GET['lang'];
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['app_lang'] = $lang;
            }
            @setcookie('app_lang', $lang, [
                'expires' => time() + (86400 * 30),
                'path' => '/',
                'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            return $lang;
        }
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['app_lang']) && in_array($_SESSION['app_lang'], ['id', 'en'], true)) {
            return $_SESSION['app_lang'];
        }
        if (!empty($_COOKIE['app_lang']) && in_array($_COOKIE['app_lang'], ['id', 'en'], true)) {
            return $_COOKIE['app_lang'];
        }
        return 'id';
    }
}

if (!function_exists('getTranslations')) {
    function getTranslations(): array {
        return [
            'id' => [
                'portal_name' => 'Portal Sekolah Terpadu',
                'menu_main' => 'Menu Utama',
                'menu_kbm' => 'Pembelajaran & KBM',
                'menu_exam' => 'Ujian & Asesmen',
                'menu_services' => 'Layanan Sekolah',
                'menu_admin' => 'Administrasi & Sistem',
                'menu_account' => 'Akun Saya',
                'dashboard_home' => 'Beranda Dashboard',
                'calendar' => 'Kalender Akademik',
                'announcements' => 'Pengumuman Sekolah',
                'messages' => 'Pesan & Obrolan',
                'timetable' => 'Jadwal Pelajaran',
                'attendance' => 'Presensi Kehadiran',
                'live_classes' => 'Kelas Live / Video',
                'pkl' => 'PKL / Prakerin SMK',
                'dapodik_sync' => 'Sinkron Dapodik & E-Rapor',
                'savings' => 'Tabungan & Cashless',
                'scholarships' => 'Beasiswa & Cicilan',
                'uks' => 'UKS & Kesehatan',
                'evoting' => 'E-Voting Sekolah',
                'api_docs' => 'REST API & Swagger',
                'logout' => 'Keluar',
                'save' => 'Simpan',
                'cancel' => 'Batal',
                'delete' => 'Hapus',
                'edit' => 'Ubah',
                'search' => 'Cari',
                'status' => 'Status',
                'actions' => 'Aksi',
                'notifications' => 'Pemberitahuan Sistem',
                'login_google' => 'Masuk dengan Google (SSO)',
                'enable_push' => 'Aktifkan Notifikasi Push',
                'push_enabled' => 'Notifikasi Push Aktif',
            ],
            'en' => [
                'portal_name' => 'Integrated School Portal',
                'menu_main' => 'Main Menu',
                'menu_kbm' => 'Learning & Academics',
                'menu_exam' => 'Exams & Assessment',
                'menu_services' => 'School Services',
                'menu_admin' => 'Administration & System',
                'menu_account' => 'My Account',
                'dashboard_home' => 'Dashboard Home',
                'calendar' => 'Academic Calendar',
                'announcements' => 'Announcements',
                'messages' => 'Messages & Chat',
                'timetable' => 'Class Timetable',
                'attendance' => 'Attendance',
                'live_classes' => 'Live Classes / Video',
                'pkl' => 'Internship (PKL)',
                'dapodik_sync' => 'Dapodik & E-Rapor Sync',
                'savings' => 'Savings & Cashless',
                'scholarships' => 'Scholarships & Installments',
                'uks' => 'School Health (UKS)',
                'evoting' => 'School E-Voting',
                'api_docs' => 'REST API & Swagger',
                'logout' => 'Sign Out',
                'save' => 'Save',
                'cancel' => 'Cancel',
                'delete' => 'Delete',
                'edit' => 'Edit',
                'search' => 'Search',
                'status' => 'Status',
                'actions' => 'Actions',
                'notifications' => 'System Notifications',
                'login_google' => 'Sign in with Google (SSO)',
                'enable_push' => 'Enable Push Notifications',
                'push_enabled' => 'Push Notifications Active',
            ],
        ];
    }
}

if (!function_exists('__t')) {
    function __t(string $key, ?string $default = null): string {
        static $dict = null;
        if ($dict === null) {
            $dict = getTranslations();
        }
        $lang = getCurrentLang();
        if (isset($dict[$lang][$key])) {
            return $dict[$lang][$key];
        }
        if (isset($dict['id'][$key])) {
            return $dict['id'][$key];
        }
        return $default ?? $key;
    }
}
