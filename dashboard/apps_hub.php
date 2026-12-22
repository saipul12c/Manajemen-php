<?php
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../config/apps_helper.php";
if (function_exists('initSecureSession')) {
    initSecureSession();
} else {
    session_start();
}

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('dash.apps.page_title', 'Pusat Instalasi Aplikasi (PWA & APK)');

// Paket APK yang benar-benar tersedia di uploads/apps/
$apk_packages = [];
foreach (schoolAppPackages() as $package) {
    $status = checkApkStatus($package['file'], '../');
    if ($status['available']) {
        $apk_packages[] = array_merge($package, $status);
    }
}
$has_apk_package = !empty($apk_packages);

// Deteksi base protocol & domain saat ini untuk QR Code mobile
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
$host_server = getSafeHttpHost();
$base_app_url = $protocol . $host_server . dirname($_SERVER['PHP_SELF']);

require_once __DIR__ . "/includes/header.php";
?>

<div class="space-y-8 max-w-7xl mx-auto pb-12">

    <!-- Hero Banner Header -->
    <div class="relative overflow-hidden rounded-3xl border border-white/10 bg-gradient-to-br from-slate-900 via-blue-950/40 to-slate-900 p-6 sm:p-10 shadow-2xl">
        <div class="absolute -right-16 -top-16 h-64 w-64 rounded-full bg-blue-600/10 blur-3xl pointer-events-none"></div>
        <div class="absolute -left-16 -bottom-16 h-64 w-64 rounded-full bg-emerald-600/10 blur-3xl pointer-events-none"></div>
        
        <div class="relative z-10 max-w-3xl space-y-4">
            <div class="inline-flex items-center gap-2 rounded-full border border-blue-500/30 bg-blue-500/10 px-3.5 py-1 text-xs font-bold text-blue-400">
                <i class="fa-solid fa-layer-group"></i> <?= htmlspecialchars(__t('dash.apps.hero_badge', '1 Database Terpadu • Multi-Aplikasi Mandiri')) ?>
            </div>
            <h1 class="text-2xl sm:text-4xl font-extrabold tracking-tight text-white leading-tight">
                <?= htmlspecialchars(__t('dash.apps.hero_title_a', 'Pusat Pemasangan & Unduh')) ?> <span class="bg-gradient-to-r from-blue-400 via-teal-300 to-emerald-400 bg-clip-text text-transparent"><?= htmlspecialchars(__t('dash.apps.hero_title_b', '3 Aplikasi Sistem')) ?></span>
            </h1>
            <p class="text-sm sm:text-base text-slate-300 leading-relaxed">
                <?= htmlspecialchars(__t('dash.apps.hero_desc_a', 'Kini website sekolah dapat diinstal menjadi')) ?> <strong><?= htmlspecialchars(__t('dash.apps.hero_desc_b', '3 aplikasi terpisah')) ?></strong> <?= htmlspecialchars(__t('dash.apps.hero_desc_c', 'di HP (Android/iOS) dan Laptop/PC Anda. Setiap aplikasi berjalan secara mandiri dengan ikon dan tampilan khusus, namun seluruh data tetap terhubung ke satu sistem yang sama secara real-time.')) ?>
            </p>
        </div>
    </div>

    <!-- 3 Core Applications Cards Grid -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

        <!-- KARTU 1: CBT UJIAN SEKOLAH -->
        <div class="group relative flex flex-col justify-between rounded-3xl border border-blue-500/30 bg-slate-900/90 p-6 shadow-xl hover:border-blue-500/60 hover:shadow-2xl hover:shadow-blue-500/10 transition-all duration-300">
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <div class="h-16 w-16 rounded-2xl bg-gradient-to-br from-blue-700 to-cyan-600 p-1 shadow-lg shadow-blue-600/30 group-hover:scale-105 transition-transform duration-200">
                        <img src="./Modul-ujian/icons/icon.svg" alt="<?= htmlspecialchars(__t('dash.apps.icon_cbt_alt', 'Ikon CBT'), ENT_QUOTES, 'UTF-8') ?>" class="h-full w-full object-contain">
                    </div>
                    <span class="rounded-full border border-blue-500/30 bg-blue-500/15 px-3 py-1 text-[11px] font-bold text-blue-300 uppercase tracking-wider">
                        <?= htmlspecialchars(__t('dash.apps.app_1', 'Aplikasi 1')) ?>
                    </span>
                </div>

                <div>
                    <h3 class="text-xl font-bold text-white flex items-center gap-2">
                        <?= htmlspecialchars(__t('dash.apps.cbt_title', 'CBT Ujian Sekolah')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-1 line-clamp-2">
                        <?= htmlspecialchars(__t('dash.apps.cbt_desc', 'Modul Ujian & Latihan Soal berbasis komputer dengan mode layar penuh, anti-curang, dan pengacakan soal.')) ?>
                    </p>
                </div>

                <div class="space-y-2 rounded-2xl bg-slate-950/60 border border-white/5 p-3.5 text-xs">
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.display_mode', 'Mode Tampilan:')) ?></span>
                        <span class="text-blue-300 font-semibold"><?= htmlspecialchars(__t('dash.apps.fullscreen_kiosk', 'Fullscreen (Kiosk)')) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.target', 'Target:')) ?></span>
                        <span class="text-slate-200"><?= htmlspecialchars(__t('dash.apps.cbt_target', 'Siswa & Guru Pengawas')) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.system', 'Sistem:')) ?></span>
                        <span class="text-emerald-400 font-semibold"><?= htmlspecialchars(__t('dash.apps.connected_realtime', '● Terkoneksi Real-time')) ?></span>
                    </div>
                </div>
            </div>

            <div class="pt-6 space-y-2">
                <a href="./Modul-ujian/exams.php" class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-blue-600/20 transition cursor-pointer">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i> <?= htmlspecialchars(__t('dash.apps.open_cbt', 'Buka & Pasang CBT')) ?>
                </a>
                <button type="button" onclick="showQrModal('<?= htmlspecialchars(__t('dash.apps.cbt_title', 'CBT Ujian Sekolah'), ENT_QUOTES, 'UTF-8') ?>', '<?= $base_app_url ?>/Modul-ujian/exams.php', '#2563eb')" class="w-full inline-flex items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('dash.apps.scan_qr_install', 'Scan QR Pasang di HP')) ?>
                </button>
            </div>
        </div>

        <!-- KARTU 2: PRESENSI MANDIRI & QR -->
        <div class="group relative flex flex-col justify-between rounded-3xl border border-emerald-500/30 bg-slate-900/90 p-6 shadow-xl hover:border-emerald-500/60 hover:shadow-2xl hover:shadow-emerald-500/10 transition-all duration-300">
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <div class="h-16 w-16 rounded-2xl bg-gradient-to-br from-emerald-700 to-teal-600 p-1 shadow-lg shadow-emerald-600/30 group-hover:scale-105 transition-transform duration-200">
                        <img src="./presensi/icons/icon.svg" alt="<?= htmlspecialchars(__t('dash.apps.icon_presensi_alt', 'Ikon Presensi'), ENT_QUOTES, 'UTF-8') ?>" class="h-full w-full object-contain">
                    </div>
                    <span class="rounded-full border border-emerald-500/30 bg-emerald-500/15 px-3 py-1 text-[11px] font-bold text-emerald-300 uppercase tracking-wider">
                        <?= htmlspecialchars(__t('dash.apps.app_2', 'Aplikasi 2')) ?>
                    </span>
                </div>

                <div>
                    <h3 class="text-xl font-bold text-white flex items-center gap-2">
                        <?= htmlspecialchars(__t('dash.apps.presensi_title', 'Presensi Siswa & Guru')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-1 line-clamp-2">
                        <?= htmlspecialchars(__t('dash.apps.presensi_desc', 'Pencatatan kehadiran harian instan berbasis scan kartu pelajar (QR Code) & kartu RFID otomatis.')) ?>
                    </p>
                </div>

                <div class="space-y-2 rounded-2xl bg-slate-950/60 border border-white/5 p-3.5 text-xs">
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.display_mode', 'Mode Tampilan:')) ?></span>
                        <span class="text-emerald-300 font-semibold"><?= htmlspecialchars(__t('dash.apps.standalone_app', 'Standalone (App)')) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.camera_feature', 'Fitur Kamera:')) ?></span>
                        <span class="text-slate-200"><?= htmlspecialchars(__t('dash.apps.fast_qr_scanner', 'Pemindai QR Cepat')) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.system', 'Sistem:')) ?></span>
                        <span class="text-emerald-400 font-semibold"><?= htmlspecialchars(__t('dash.apps.connected_realtime', '● Terkoneksi Real-time')) ?></span>
                    </div>
                </div>
            </div>

            <div class="pt-6 space-y-2">
                <a href="./presensi/attendance.php" class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-emerald-600/20 transition cursor-pointer">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i> <?= htmlspecialchars(__t('dash.apps.open_presensi', 'Buka & Pasang Presensi')) ?>
                </a>
                <button type="button" onclick="showQrModal('<?= htmlspecialchars(__t('dash.apps.presensi_title', 'Presensi Siswa & Guru'), ENT_QUOTES, 'UTF-8') ?>', '<?= $base_app_url ?>/presensi/attendance.php', '#059669')" class="w-full inline-flex items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('dash.apps.scan_qr_install', 'Scan QR Pasang di HP')) ?>
                </button>
            </div>
        </div>

        <!-- KARTU 3: E-PERPUSTAKAAN DIGITAL -->
        <div class="group relative flex flex-col justify-between rounded-3xl border border-amber-500/30 bg-slate-900/90 p-6 shadow-xl hover:border-amber-500/60 hover:shadow-2xl hover:shadow-amber-500/10 transition-all duration-300">
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <div class="h-16 w-16 rounded-2xl bg-gradient-to-br from-amber-700 to-yellow-600 p-1 shadow-lg shadow-amber-600/30 group-hover:scale-105 transition-transform duration-200">
                        <img src="./perpustakaan/icons/icon.svg" alt="<?= htmlspecialchars(__t('dash.apps.icon_perpus_alt', 'Ikon Perpustakaan'), ENT_QUOTES, 'UTF-8') ?>" class="h-full w-full object-contain">
                    </div>
                    <span class="rounded-full border border-amber-500/30 bg-amber-500/15 px-3 py-1 text-[11px] font-bold text-amber-300 uppercase tracking-wider">
                        <?= htmlspecialchars(__t('dash.apps.app_3', 'Aplikasi 3')) ?>
                    </span>
                </div>

                <div>
                    <h3 class="text-xl font-bold text-white flex items-center gap-2">
                        <?= htmlspecialchars(__t('dash.apps.perpus_title', 'E-Perpustakaan Digital')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-1 line-clamp-2">
                        <?= htmlspecialchars(__t('dash.apps.perpus_desc', 'Pencarian katalog koleksi buku digital, peminjaman kilat via barcode, dan buku tamu perpustakaan.')) ?>
                    </p>
                </div>

                <div class="space-y-2 rounded-2xl bg-slate-950/60 border border-white/5 p-3.5 text-xs">
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.display_mode', 'Mode Tampilan:')) ?></span>
                        <span class="text-amber-300 font-semibold"><?= htmlspecialchars(__t('dash.apps.standalone_app', 'Standalone (App)')) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.scanner_feature', 'Fitur Scanner:')) ?></span>
                        <span class="text-slate-200"><?= htmlspecialchars(__t('dash.apps.book_guest_barcode', 'Barcode Buku & Tamu')) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-slate-400">
                        <span><?= htmlspecialchars(__t('dash.apps.system', 'Sistem:')) ?></span>
                        <span class="text-emerald-400 font-semibold"><?= htmlspecialchars(__t('dash.apps.connected_realtime', '● Terkoneksi Real-time')) ?></span>
                    </div>
                </div>
            </div>

            <div class="pt-6 space-y-2">
                <a href="./perpustakaan/books.php" class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-amber-600/20 transition cursor-pointer">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i> <?= htmlspecialchars(__t('dash.apps.open_perpus', 'Buka & Pasang Perpus')) ?>
                </a>
                <button type="button" onclick="showQrModal('<?= htmlspecialchars(__t('dash.apps.perpus_title', 'E-Perpustakaan Digital'), ENT_QUOTES, 'UTF-8') ?>', '<?= $base_app_url ?>/perpustakaan/books.php', '#d97706')" class="w-full inline-flex items-center justify-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('dash.apps.scan_qr_install', 'Scan QR Pasang di HP')) ?>
                </button>
            </div>
        </div>

    </div>

    <!-- PANDUAN CARA INSTALASI PWA (DI SEMUA PERANGKAT) -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/80 p-6 sm:p-8 space-y-6">
        <div class="flex items-center gap-3 border-b border-white/10 pb-4">
            <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-blue-500/20 text-blue-400 text-lg">
                <i class="fa-solid fa-circle-question"></i>
            </span>
            <div>
                <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('dash.apps.install_guide_title', 'Cara Memasang (Instal) Aplikasi ke Layar Utama')) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.apps.install_guide_desc', 'Tidak perlu download file berukuran besar. Aplikasi dipasang langsung dari browser Anda.')) ?></p>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 text-xs text-slate-300">
            <!-- Android -->
            <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-5 space-y-3">
                <div class="flex items-center gap-2 text-emerald-400 font-bold text-sm">
                    <i class="fa-brands fa-android text-base"></i> <?= htmlspecialchars(__t('dash.apps.android_chrome', 'Android (Google Chrome)')) ?>
                </div>
                <ol class="list-decimal list-inside space-y-2 leading-relaxed">
                    <li><?= htmlspecialchars(__t('dash.apps.android_step_1', 'Buka salah satu modul di atas (CBT, Presensi, atau Perpus).')) ?></li>
                    <li><?= __t('dash.apps.android_step_2', 'Muncul banner <strong>"Install Aplikasi"</strong> di bagian bawah, atau klik ikon titik tiga (⋮) di kanan atas browser.') ?></li>
                    <li><?= __t('dash.apps.android_step_3', 'Pilih menu <strong>"Instal aplikasi"</strong> atau <strong>"Tambahkan ke Layar Utama"</strong>.') ?></li>
                    <li><?= htmlspecialchars(__t('dash.apps.android_step_4', 'Ikon aplikasi resmi akan terpasang di menu HP Anda!')) ?></li>
                </ol>
            </div>

            <!-- iOS / iPhone -->
            <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-5 space-y-3">
                <div class="flex items-center gap-2 text-blue-400 font-bold text-sm">
                    <i class="fa-brands fa-apple text-base"></i> <?= htmlspecialchars(__t('dash.apps.ios_safari', 'iPhone / iPad (Safari)')) ?>
                </div>
                <ol class="list-decimal list-inside space-y-2 leading-relaxed">
                    <li><?= __t('dash.apps.ios_step_1', 'Buka halaman modul aplikasi menggunakan browser <strong>Safari</strong>.') ?></li>
                    <li><?= __t('dash.apps.ios_step_2', 'Ketuk ikon <strong>Bagikan / Share</strong> (kotak dengan panah ke atas) di bagian bawah layar.') ?></li>
                    <li><?= __t('dash.apps.ios_step_3', 'Gulir ke bawah dan pilih <strong>"Tambahkan ke Layar Utama" (Add to Home Screen)</strong>.') ?></li>
                    <li><?= __t('dash.apps.ios_step_4', 'Ketuk <strong>Tambah (Add)</strong> di pojok kanan atas.') ?></li>
                </ol>
            </div>

            <!-- PC / Laptop -->
            <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-5 space-y-3">
                <div class="flex items-center gap-2 text-cyan-400 font-bold text-sm">
                    <i class="fa-brands fa-windows text-base"></i> <?= htmlspecialchars(__t('dash.apps.pc_chrome_edge', 'Komputer / Laptop (Chrome / Edge)')) ?>
                </div>
                <ol class="list-decimal list-inside space-y-2 leading-relaxed">
                    <li><?= htmlspecialchars(__t('dash.apps.pc_step_1', 'Buka halaman aplikasi melalui Google Chrome atau Microsoft Edge.')) ?></li>
                    <li><?= __t('dash.apps.pc_step_2', 'Perhatikan kolom alamat URL di bagian atas, klik ikon <strong>Komputer / Install (⊕)</strong>.') ?></li>
                    <li><?= __t('dash.apps.pc_step_3', 'Klik tombol <strong>"Instal"</strong> pada jendela konfirmasi.') ?></li>
                    <li><?= htmlspecialchars(__t('dash.apps.pc_step_4', 'Aplikasi akan langsung terbuka di jendela mandiri tanpa tab browser!')) ?></li>
                </ol>
            </div>
        </div>
    </div>

    <!-- JALUR B: PAKET INSTALLER ANDROID (APK WRAPPER) -->
    <div class="rounded-3xl border border-purple-500/30 bg-gradient-to-r from-purple-950/40 via-slate-900 to-slate-900 p-6 sm:p-8 shadow-xl space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-white/10 pb-4">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-purple-500/20 border border-purple-500/40 text-purple-400 text-xl">
                    <i class="fa-brands fa-android"></i>
                </span>
                <div>
                    <h3 class="text-lg font-bold text-white flex items-center gap-2">
                        <?= htmlspecialchars(__t('dash.apps.apk_title', 'Jalur B: Paket Installer Android (.APK)')) ?>
                        <span class="rounded-lg bg-purple-500/20 text-purple-300 border border-purple-500/30 px-2 py-0.5 text-[10px] font-extrabold uppercase"><?= $has_apk_package ? htmlspecialchars(__t('dash.apps.available_badge', 'Tersedia')) : htmlspecialchars(__t('dash.apps.guide_badge', 'Panduan')) ?></span>
                    </h3>
                    <p class="text-xs text-slate-400"><?= __t('dash.apps.apk_desc', 'Proyek Gradle Android lengkap tersedia di folder <code>apps/android/</code> (3 aplikasi + library <code>common/</code>). Alamat server dan fitur tiap aplikasi dibaca dari <code>app_config.json</code>.') ?></p>
                </div>
            </div>
        </div>

        <?php if ($has_apk_package): ?>
        <div class="flex flex-wrap gap-2.5">
            <?php foreach ($apk_packages as $package): ?>
                <a href="<?= htmlspecialchars($package['url']) ?>" download="<?= htmlspecialchars($package['download_name']) ?>"
                   class="inline-flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3.5 py-2 text-xs font-semibold text-emerald-300 transition">
                    <i class="fa-brands fa-android text-sm"></i>
                    <span><?= htmlspecialchars(__t($package['title_key'], $package['title_fallback'])) ?></span>
                    <span class="text-[10px] text-emerald-400/80"><?= htmlspecialchars($package['size']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 text-xs text-slate-300">
            <div class="space-y-3">
                <h4 class="font-bold text-white text-sm flex items-center gap-2">
                    <i class="fa-solid fa-wand-magic-sparkles text-amber-400"></i> <?= htmlspecialchars(__t('dash.apps.apk_way1_title', 'Cara 1: Generate APK Instan via PWABuilder (1 Menit)')) ?>
                </h4>
                <p class="leading-relaxed text-slate-400">
                    <?= __t('dash.apps.apk_way1_desc', 'Anda juga dapat membuat APK via <strong>PWABuilder.com</strong> dari manifest PWA yang sudah tersedia (server sekolah harus dapat diakses publik):') ?>
                </p>
                <ol class="list-decimal list-inside space-y-1.5 text-slate-300">
                    <li><?= __t('dash.apps.apk_way1_step1', 'Buka situs resmi <strong>PWABuilder.com</strong> di browser.') ?></li>
                    <li><?= htmlspecialchars(__t('dash.apps.apk_way1_step2', 'Masukkan link URL modul (misal: link CBT Anda).')) ?></li>
                    <li><?= __t('dash.apps.apk_way1_step3', 'Klik <strong>Package for Android</strong> dan klik <strong>Download APK</strong>.') ?></li>
                    <li><?= htmlspecialchars(__t('dash.apps.apk_way1_step4', 'Selesai! File APK resmi siap dibagikan ke siswa/guru.')) ?></li>
                </ol>
            </div>

            <div class="space-y-3">
                <h4 class="font-bold text-white text-sm flex items-center gap-2">
                    <i class="fa-solid fa-code text-cyan-400"></i> <?= htmlspecialchars(__t('dash.apps.apk_way2_title', 'Cara 2: Build Native (Android Studio / Gradle)')) ?>
                </h4>
                <p class="leading-relaxed text-slate-400">
                    <?= htmlspecialchars(__t('dash.apps.apk_way2_desc', 'Source code native WebView lengkap untuk 3 aplikasi (satu proyek Gradle) ada di direktori:')) ?>
                </p>
                <div class="rounded-xl bg-slate-950 p-3 font-mono text-[11px] text-purple-300 border border-white/5 space-y-1">
                    <div>📁 <strong>apps/android/cbt-app/</strong> <?= htmlspecialchars(__t('dash.apps.apk_template_cbt', '(Kiosk, Anti-Screenshot & Fullscreen)')) ?></div>
                    <div>📁 <strong>apps/android/presensi-app/</strong> <?= htmlspecialchars(__t('dash.apps.apk_template_presensi', '(Kamera QR & GPS Geofencing)')) ?></div>
                    <div>📁 <strong>apps/android/perpustakaan-app/</strong> <?= htmlspecialchars(__t('dash.apps.apk_template_perpus', '(Barcode Scanner & Upload Berkas)')) ?></div>
                </div>
                <p class="text-slate-400 text-[11px]">
                    <?= __t('dash.apps.apk_way2_footer', 'Buka folder <strong>apps/android</strong> di <strong>Android Studio</strong>, sesuaikan <code>app_config.json</code>, lalu klik <em>Build &gt; Build APK</em> (atau jalankan <code>gradlew.bat assembleDebug</code>).') ?>
                </p>
            </div>
        </div>
    </div>

</div>

<!-- MODAL POPUP QR CODE UNTUK HP -->
<div id="qrModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-md p-4 animate-in fade-in duration-200">
    <div class="max-w-sm w-full rounded-3xl border border-white/20 bg-slate-900 p-6 sm:p-7 shadow-2xl text-center space-y-5">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 id="qrModalTitle" class="text-base font-bold text-white truncate"><?= htmlspecialchars(__t('dash.apps.qr_modal_title', 'Scan QR Pasang Aplikasi')) ?></h3>
            <button type="button" onclick="closeQrModal()" class="text-slate-400 hover:text-white transition">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <p class="text-xs text-slate-300 leading-relaxed">
            <?= htmlspecialchars(__t('dash.apps.qr_modal_desc', 'Arahkan kamera smartphone Anda ke kode QR di bawah untuk membuka dan memasang aplikasi ini:')) ?>
        </p>

        <!-- QR Canvas Container -->
        <div class="flex justify-center p-4 rounded-2xl bg-white shadow-inner">
            <div id="qrCanvas"></div>
        </div>

        <div class="rounded-xl bg-slate-950/80 p-3 text-[11px] text-slate-400 break-all font-mono">
            <span id="qrUrlDisplay"></span>
        </div>

        <button type="button" onclick="closeQrModal()" class="w-full rounded-xl bg-slate-800 hover:bg-slate-700 py-2.5 text-xs font-bold text-white transition">
            <?= htmlspecialchars(__t('dash.apps.close', 'Tutup')) ?>
        </button>
    </div>
</div>

<script>
let qrCodeInstance = null;

function showQrModal(appName, targetUrl, color) {
    document.getElementById('qrModalTitle').innerText = <?= json_encode(__t('dash.apps.js_install_prefix', 'Pasang:')) ?> + ' ' + appName;
    document.getElementById('qrUrlDisplay').innerText = targetUrl;

    const qrContainer = document.getElementById('qrCanvas');
    qrContainer.innerHTML = '';

    qrCodeInstance = new QRCode(qrContainer, {
        text: targetUrl,
        width: 180,
        height: 180,
        colorDark: '#0f172a',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M
    });

    document.getElementById('qrModal').classList.remove('hidden');
}

function closeQrModal() {
    document.getElementById('qrModal').classList.add('hidden');
}
</script>

<?php
require_once __DIR__ . "/includes/footer.php";
?>
