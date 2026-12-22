<?php
/**
 * Dokumentasi Interaktif REST API v1 (OpenAPI 3.0 Spec)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';

if (isset($_GET['spec'])) {
    header('Content-Type: application/json; charset=utf-8');
    $spec = [
        'openapi' => '3.0.3',
        'info' => [
            'title' => 'Manajemen-PHP REST API v1',
            'version' => '1.4.0',
            'description' => 'REST API terstandarisasi berbasis JWT HS256 untuk integrasi aplikasi mobile Android/iOS & pihak ketiga.',
        ],
        'components' => [
            'securitySchemes' => [
                'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT']
            ]
        ],
        'paths' => [
            '/api/v1/index.php?route=health' => ['get' => ['summary' => 'Health Check', 'responses' => ['200' => ['description' => 'API Online']]]],
            '/api/v1/index.php?route=login' => ['post' => ['summary' => 'Login & Generate JWT Token', 'responses' => ['200' => ['description' => 'JWT Token returned']]]],
            '/api/v1/index.php?route=me' => ['get' => ['summary' => 'Profil Pengguna Aktif', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'User Profile']]]],
            '/api/v1/index.php?route=announcements' => ['get' => ['summary' => 'Daftar Pengumuman', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Announcements list']]]],
            '/api/v1/index.php?route=attendance' => ['get' => ['summary' => 'Riwayat Presensi Siswa', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Attendance records']]]],
            '/api/v1/index.php?route=bills' => ['get' => ['summary' => 'Daftar Tagihan SPP', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Student bills']]]],
            '/api/v1/index.php?route=grades' => ['get' => ['summary' => 'Nilai Ujian CBT', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Exam grades']]]],
            '/api/v1/index.php?route=savings_balance' => ['get' => ['summary' => 'Saldo Tabungan & Limit Harian', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Savings balance']]]],
            '/api/v1/index.php?route=kantin_orders' => ['get' => ['summary' => 'Riwayat Transaksi Kantin Cashless', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Kantin orders']]]],
            '/api/v1/index.php?route=kantin_products' => ['get' => ['summary' => 'Katalog Produk Kantin', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Kantin products']]]],
            '/api/v1/index.php?route=savings_limit' => ['post' => ['summary' => 'Atur Limit Belanja Anak (Orang Tua/Staf)', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Limits updated'], '400' => ['description' => 'Invalid limit']]]],
            '/api/v1/index.php?route=asrama_permissions' => ['get' => ['summary' => 'Riwayat Perizinan Asrama', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Asrama permissions']]]],
            '/api/v1/index.php?route=extracurriculars' => ['get' => ['summary' => 'Katalog Ekstrakurikuler', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Extracurricular catalog']]]],
            '/api/v1/index.php?route=my_extracurriculars' => ['get' => ['summary' => 'Keanggotaan Ekstrakurikuler Saya / Anak', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'My extracurricular memberships']]]],
            '/api/v1/index.php?route=extracurricular_achievements' => ['get' => ['summary' => 'Prestasi Ekstrakurikuler Terverifikasi', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Verified extracurricular achievements']]]],
            '/api/v1/index.php?route=live_classes' => ['get' => ['summary' => 'Daftar Kelas Live Sesuai Peran', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Live classes list']]]],
            '/api/v1/index.php?route=live_class_detail' => ['get' => ['summary' => 'Detail Sesi Kelas Live', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Live class detail']]]],
            '/api/v1/index.php?route=live_class_join' => ['post' => ['summary' => 'Tandai Hadir Kelas Live', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Attendance recorded']]]],
            '/api/v1/index.php?route=live_class_leave' => ['post' => ['summary' => 'Simpan Durasi Keluar Kelas Live', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Attendance duration saved']]]],
            '/api/v1/index.php?route=live_class_feedback' => ['post' => ['summary' => 'Kirim Umpan Balik Kelas Live', 'security' => [['bearerAuth' => []]], 'responses' => ['200' => ['description' => 'Feedback saved']]]],
        ]
    ];
    echo json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('api_docs.meta.title', 'REST API v1 & OpenAPI Docs')) ?> — Manajemen-PHP</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen p-6">
    <div class="max-w-5xl mx-auto space-y-6">
        <div class="rounded-3xl border border-white/10 bg-slate-900 p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <span class="px-2.5 py-1 rounded-full bg-cyan-500/20 text-cyan-300 text-xs font-bold border border-cyan-500/30">OpenAPI 3.0 • JWT HS256</span>
                <h1 class="text-2xl font-extrabold text-white mt-2">Manajemen-PHP REST API v1</h1>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('api_docs.subtitle', 'Dokumentasi endpoint & uji coba token untuk integrasi aplikasi mobile native.')) ?></p>
            </div>
            <div class="flex gap-2">
                <a href="?spec=1" target="_blank" class="rounded-xl bg-cyan-600 hover:bg-cyan-500 px-4 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('api_docs.btn.spec', 'JSON OpenAPI Spec')) ?></a>
                <a href="../../dashboard/index.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-200"><?= htmlspecialchars(__t('api_docs.btn.dashboard', 'Kembali ke Dashboard')) ?></a>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300 font-mono font-bold">POST</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=login</code>
                <p class="text-slate-400"><?= str_replace('%%TOKEN%%', '<code class="text-cyan-300">access_token</code>', htmlspecialchars(__tf('api_docs.card.login.desc', ['token' => '%%TOKEN%%'], 'Autentikasi email & password untuk mendapatkan :token JWT (masa berlaku 24 jam).'))) ?></p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 font-mono font-bold">GET</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=me</code>
                <p class="text-slate-400"><?= str_replace('%%HEADER%%', '<code class="text-cyan-300">Authorization: Bearer &lt;token&gt;</code>', htmlspecialchars(__tf('api_docs.card.me.desc', ['header' => '%%HEADER%%'], 'Mengambil profil pengguna aktif berdasarkan header :header.'))) ?></p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 font-mono font-bold">GET</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=announcements</code>
                <p class="text-slate-400"><?= htmlspecialchars(__t('api_docs.card.announcements.desc', 'Mengambil daftar pengumuman sekolah terbaru sesuai role pengguna.')) ?></p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 font-mono font-bold">GET</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=attendance|bills|grades</code>
                <p class="text-slate-400"><?= htmlspecialchars(__t('api_docs.card.attendance.desc', 'Mengambil riwayat presensi, tagihan SPP, dan nilai ujian CBT siswa (mendukung akun siswa & orang tua).')) ?></p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 font-mono font-bold">GET</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=savings_balance|kantin_orders|kantin_products|asrama_permissions</code>
                <p class="text-slate-400"><?= htmlspecialchars(__t('api_docs.card.savings.desc', 'Mengambil saldo tabungan cashless, riwayat belanja kantin, katalog produk kantin, dan perizinan asrama siswa/anak.')) ?></p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-amber-500/20 text-amber-300 font-mono font-bold">POST</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=savings_limit</code>
                <p class="text-slate-400"><?= htmlspecialchars(__t('api_docs.card.savings_limit.desc', 'Mengatur limit belanja harian/mingguan/bulanan dan kategori yang diblokir untuk anak (orang tua) atau siswa (staf).')) ?> Body: <code class="font-mono">student_id, daily_spend_limit, weekly_spend_limit, monthly_spend_limit, blocked_categories[]</code>.</p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 font-mono font-bold">GET</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=extracurriculars|my_extracurriculars|extracurricular_achievements</code>
                <p class="text-slate-400"><?= htmlspecialchars(__t('api_docs.card.extracurriculars.desc', 'Mengambil katalog ekstrakurikuler, keanggotaan siswa/anak, dan portofolio prestasi terverifikasi.')) ?></p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900 p-5 space-y-2">
                <span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 font-mono font-bold">GET / POST</span>
                <code class="text-white font-mono ml-2">/api/v1/index.php?route=live_classes|live_class_detail|live_class_join|live_class_leave|live_class_feedback</code>
                <p class="text-slate-400"><?= htmlspecialchars(__t('api_docs.card.live_classes.desc', 'Daftar & detail kelas live, pencatatan kehadiran, durasi keluar, dan umpan balik siswa.')) ?></p>
            </div>
        </div>
    </div>
</body>
</html>
