<?php
/**
 * Komponen Navigasi Utama Publik (Unified Navbar)
 * Ramping, Modern, Responsif (Desktop Pill & Mobile Drawer), Terorganisir, dan Bebas Sesak.
 */
declare(strict_types=1);

// Pastikan helper i18n tersedia meskipun halaman tidak memuat config/database.php.
if (!function_exists('__t')) {
    require_once __DIR__ . '/../config/i18n.php';
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Konfigurasi path dasar ('' untuk halaman di root, '../' untuk subfolder seperti ppdb/)
$base_path = $base_path ?? '';
$nav_active = $nav_active ?? '';

// Pastikan pengaturan sekolah tersedia
if (!isset($school_info) && isset($pdo)) {
    if (function_exists('getSchoolSettings')) {
        $school_info = getSchoolSettings($pdo);
    }
}
$school_name = $school_info['school_name'] ?? 'Manajemen-PHP';

$is_logged_in = isset($_SESSION['user_id']);
$user_role = $_SESSION['user_role'] ?? '';
$user_name = $_SESSION['user_name'] ?? '';
$is_db_online = !function_exists('isDbConnected') || isDbConnected();
$current_lang = function_exists('getCurrentLang') ? getCurrentLang() : 'id';

// Deteksi status aktif untuk dropdown
$is_service_active = in_array($nav_active, ['layanan', 'perpustakaan', 'ppdb', 'apps', 'verify', 'mitra_kantin', 'kantin'], true);
$is_help_active    = in_array($nav_active, ['bantuan', 'faq', 'kontak'], true);

// Logo sekolah
$clean_logo = !empty($school_info['school_logo']) 
    ? (function_exists('resolveAssetUrl') ? resolveAssetUrl($school_info['school_logo'], $base_path) : $base_path . ltrim($school_info['school_logo'], '/')) 
    : '';
$logo_exists = !empty($clean_logo) && (strpos($clean_logo, 'http') === 0 || strpos($clean_logo, 'data:') === 0 || file_exists(dirname(__DIR__) . '/' . ltrim(preg_replace('#^(\.\./|\./)+#', '', $school_info['school_logo'] ?? ''), '/')));
?>

<!-- Global Slim Modern Scrollbar Style -->
<style>
    * {
        scrollbar-width: thin;
        scrollbar-color: rgba(148, 163, 184, 0.35) transparent;
    }

    ::-webkit-scrollbar,
    *::-webkit-scrollbar {
        width: 6px;
        height: 6px;
    }

    ::-webkit-scrollbar-track,
    *::-webkit-scrollbar-track {
        background: transparent;
    }

    ::-webkit-scrollbar-thumb,
    *::-webkit-scrollbar-thumb {
        background: rgba(148, 163, 184, 0.3);
        border-radius: 9999px;
        transition: background-color 0.2s ease;
    }

    ::-webkit-scrollbar-thumb:hover,
    *::-webkit-scrollbar-thumb:hover {
        background: rgba(148, 163, 184, 0.6);
    }

    ::-webkit-scrollbar-corner,
    *::-webkit-scrollbar-corner {
        background: transparent;
    }
</style>

<!-- ================= GLOBAL NAVBAR ================= -->
<header class="sticky top-0 z-50 border-b border-white/[0.08] bg-slate-950/85 backdrop-blur-md transition-all">
    <div class="mx-auto flex max-w-7xl items-center justify-between px-4 sm:px-6 lg:px-8 py-2.5 sm:py-3">
        
        <!-- Brand Logo (Sleek & Space-Efficient) -->
        <a href="<?= $base_path ?>index.php" class="flex items-center gap-2.5 sm:gap-3 group shrink-0">
            <?php if ($logo_exists): ?>
                <img src="<?= htmlspecialchars($clean_logo) ?>" alt="Logo" class="h-9 w-9 sm:h-10 sm:w-10 object-contain shrink-0 rounded-xl bg-white/5 p-1 border border-white/10 group-hover:scale-105 transition duration-300">
            <?php else: ?>
                <span class="flex h-9 w-9 sm:h-10 sm:w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-tr from-blue-600 via-indigo-600 to-sky-500 text-white shadow-lg shadow-blue-500/20 group-hover:scale-105 group-hover:shadow-blue-500/35 transition duration-300">
                    <i class="fa-solid fa-graduation-cap text-sm sm:text-base"></i>
                </span>
            <?php endif; ?>
            <div class="flex flex-col min-w-0">
                <span class="text-xs sm:text-sm md:text-base font-bold tracking-tight text-white group-hover:text-blue-400 transition leading-tight truncate max-w-[140px] sm:max-w-[200px] lg:max-w-[180px] xl:max-w-[260px]">
                    <?= htmlspecialchars($school_name) ?>
                </span>
                <span class="text-[9px] sm:text-[10px] text-slate-400 font-medium tracking-wide"><?= htmlspecialchars(__t('pub.brand_tagline')) ?></span>
            </div>
        </a>

        <!-- Desktop Navigation Pill (Ramping, Ergonomis, Bebas Sesak) -->
        <nav class="hidden lg:flex items-center gap-1 bg-white/[0.04] border border-white/10 px-2 py-1 rounded-full backdrop-blur-md shadow-inner text-xs font-medium">
            <!-- 1. Beranda -->
            <a href="<?= $base_path ?>index.php" 
               class="px-3 py-1.5 rounded-full transition-all duration-200 <?= $nav_active === 'beranda' ? 'text-white bg-blue-600/30 border border-blue-500/40 shadow-sm font-semibold' : 'text-slate-300 hover:text-white hover:bg-white/10' ?>">
                <?= htmlspecialchars(__t('pub.home')) ?>
            </a>

            <!-- 2. Informasi -->
            <a href="<?= $base_path ?>informasi.php" 
               class="px-3 py-1.5 rounded-full transition-all duration-200 <?= $nav_active === 'informasi' ? 'text-white bg-sky-600/30 border border-sky-500/40 shadow-sm font-semibold' : 'text-slate-300 hover:text-white hover:bg-white/10' ?>">
                <?= htmlspecialchars(__t('pub.info')) ?>
            </a>

            <!-- 3. Berita -->
            <a href="<?= $base_path ?>berita.php" 
               class="px-3 py-1.5 rounded-full transition-all duration-200 <?= $nav_active === 'berita' ? 'text-white bg-blue-600/30 border border-blue-500/40 shadow-sm font-semibold' : 'text-slate-300 hover:text-white hover:bg-white/10' ?>">
                <?= htmlspecialchars(__t('pub.news')) ?>
            </a>

            <!-- 4. Dropdown Layanan Sekolah -->
            <div class="relative group" id="navServicesDropdown">
                <button type="button" 
                        class="px-3 py-1.5 rounded-full transition-all duration-200 flex items-center gap-1.5 cursor-pointer <?= $is_service_active ? 'text-white bg-cyan-600/30 border border-cyan-500/40 shadow-sm font-semibold' : 'text-slate-300 hover:text-white hover:bg-white/10' ?>"
                        aria-expanded="false">
                    <span><?= htmlspecialchars(__t('pub.services')) ?></span>
                    <i class="fa-solid fa-chevron-down text-[9px] text-slate-400 group-hover:rotate-180 transition-transform duration-200"></i>
                </button>

                <!-- Dropdown Menu Box -->
                <div class="absolute left-1/2 -translate-x-1/2 top-full pt-2 opacity-0 invisible translate-y-1.5 group-hover:opacity-100 group-hover:visible group-hover:translate-y-0 transition-all duration-200 z-50 pointer-events-none group-hover:pointer-events-auto">
                    <div class="w-72 rounded-2xl border border-white/10 bg-slate-900/95 p-2 shadow-2xl backdrop-blur-xl space-y-1">
                        
                        <!-- PPDB Online -->
                        <a href="<?= $base_path ?>ppdb/ppdb.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'ppdb' ? 'bg-emerald-500/15 border border-emerald-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/20 text-emerald-400">
                                <i class="fa-solid fa-user-plus text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between gap-1">
                                    <span class="text-xs font-bold text-white"><?= htmlspecialchars(__t('pub.ppdb')) ?></span>
                                    <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30"><?= htmlspecialchars(__t('pub.ppdb_open')) ?></span>
                                </div>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.ppdb_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Kantin Sekolah (Katalog Produk) -->
                        <a href="<?= $base_path ?>kantin.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'kantin' ? 'bg-emerald-500/15 border border-emerald-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/20 text-emerald-400">
                                <i class="fa-solid fa-utensils text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('pub.canteen_catalog')) ?></span>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.canteen_catalog_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Kemitraan Kantin -->
                        <a href="<?= $base_path ?>mitra_kantin.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'mitra_kantin' ? 'bg-amber-500/15 border border-amber-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-amber-500/20 text-amber-400">
                                <i class="fa-solid fa-store text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('pub.canteen_partner')) ?></span>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.canteen_partner_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Perpustakaan Digital -->
                        <a href="<?= $base_path ?>perpustakaan.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'perpustakaan' ? 'bg-cyan-500/15 border border-cyan-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-cyan-500/20 text-cyan-400">
                                <i class="fa-solid fa-book-bookmark text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('pub.library')) ?></span>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.library_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Verifikasi Dokumen & TTE (Terhubung Sistem) -->
                        <a href="<?= $base_path ?>verify_document.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'verify' ? 'bg-blue-500/15 border border-blue-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-blue-500/20 text-blue-400">
                                <i class="fa-solid fa-qrcode text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between gap-1">
                                    <span class="text-xs font-bold text-white"><?= htmlspecialchars(__t('pub.verify')) ?></span>
                                    <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded-full bg-blue-500/20 text-blue-300 border border-blue-500/30">TTE</span>
                                </div>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.verify_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Unduh Aplikasi Sekolah -->
                        <a href="<?= $base_path ?>apps.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'apps' ? 'bg-teal-500/15 border border-teal-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-teal-500/20 text-teal-400">
                                <i class="fa-solid fa-mobile-screen-button text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('pub.apps')) ?></span>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.apps_desc')) ?></p>
                            </div>
                        </a>

                    </div>
                </div>
            </div>

            <!-- 5. Tentang Kami -->
            <a href="<?= $base_path ?>about.php" 
               class="px-3 py-1.5 rounded-full transition-all duration-200 <?= $nav_active === 'about' ? 'text-white bg-indigo-600/30 border border-indigo-500/40 shadow-sm font-semibold' : 'text-slate-300 hover:text-white hover:bg-white/10' ?>">
                <?= htmlspecialchars(__t('pub.about')) ?>
            </a>

            <!-- 6. Dropdown Bantuan & Kontak (Ramping & Terpadu) -->
            <div class="relative group" id="navHelpDropdown">
                <button type="button" 
                        class="px-3 py-1.5 rounded-full transition-all duration-200 flex items-center gap-1.5 cursor-pointer <?= $is_help_active ? 'text-white bg-amber-600/30 border border-amber-500/40 shadow-sm font-semibold' : 'text-slate-300 hover:text-white hover:bg-white/10' ?>"
                        aria-expanded="false">
                    <span><?= htmlspecialchars(__t('pub.help')) ?></span>
                    <i class="fa-solid fa-chevron-down text-[9px] text-slate-400 group-hover:rotate-180 transition-transform duration-200"></i>
                </button>

                <!-- Dropdown Menu Box -->
                <div class="absolute right-0 sm:left-1/2 sm:-translate-x-1/2 top-full pt-2 opacity-0 invisible translate-y-1.5 group-hover:opacity-100 group-hover:visible group-hover:translate-y-0 transition-all duration-200 z-50 pointer-events-none group-hover:pointer-events-auto">
                    <div class="w-72 rounded-2xl border border-white/10 bg-slate-900/95 p-2 shadow-2xl backdrop-blur-xl space-y-1">
                        
                        <!-- Tanya Jawab (FAQ) -->
                        <a href="<?= $base_path ?>faq.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'faq' ? 'bg-teal-500/15 border border-teal-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-teal-500/20 text-teal-400">
                                <i class="fa-solid fa-circle-question text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('pub.faq')) ?></span>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.faq_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Kontak & PTSP -->
                        <a href="<?= $base_path ?>kontak.php" 
                           class="flex items-start gap-3 rounded-xl p-2.5 transition <?= $nav_active === 'kontak' ? 'bg-amber-500/15 border border-amber-500/30' : 'hover:bg-white/5' ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-amber-500/20 text-amber-400">
                                <i class="fa-solid fa-envelope text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('pub.contact')) ?></span>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.contact_desc')) ?></p>
                            </div>
                        </a>

                        <!-- Live Chat Layanan -->
                        <?php if ($is_db_online): ?>
                        <button type="button" 
                                onclick="if(window.openSchoolLiveChat) window.openSchoolLiveChat();" 
                                class="w-full text-left flex items-start gap-3 rounded-xl p-2.5 hover:bg-white/5 transition cursor-pointer">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/20 text-emerald-400">
                                <i class="fa-solid fa-headset text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between gap-1">
                                    <span class="text-xs font-bold text-white"><?= htmlspecialchars(__t('pub.livechat')) ?></span>
                                    <span class="text-[9px] font-bold text-emerald-400 flex items-center gap-1">
                                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-400 animate-pulse"></span> <?= htmlspecialchars(__t('pub.online')) ?>
                                    </span>
                                </div>
                                <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars(__t('pub.livechat_operator')) ?></p>
                            </div>
                        </button>
                        <?php else: ?>
                        <button type="button" disabled
                                class="w-full text-left flex items-start gap-3 rounded-xl p-2.5 opacity-50 cursor-not-allowed"
                                title="<?= htmlspecialchars(__t('pub.livechat_offline_title')) ?>">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-700/40 text-slate-400">
                                <i class="fa-solid fa-headset text-xs"></i>
                            </span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between gap-1">
                                    <span class="text-xs font-bold text-slate-300"><?= htmlspecialchars(__t('pub.livechat')) ?></span>
                                    <span class="text-[9px] font-bold text-amber-400 flex items-center gap-1">
                                        <span class="h-1.5 w-1.5 rounded-full bg-amber-400"></span> <?= htmlspecialchars(__t('pub.inactive')) ?>
                                    </span>
                                </div>
                                <p class="text-[11px] text-slate-500 truncate"><?= htmlspecialchars(__t('pub.livechat_waiting_db')) ?></p>
                            </div>
                        </button>
                        <?php endif; ?>

                    </div>
                </div>
            </div>
        </nav>

        <!-- User Auth Buttons, Live Chat & Mobile Toggle (Sisi Kanan Ramping) -->
        <div class="flex items-center gap-2 sm:gap-2.5">
            <!-- Compact Live Chat Quick Access (Desktop & Tablet) -->
            <?php if ($is_db_online): ?>
            <button type="button" 
                    onclick="if(window.openSchoolLiveChat) window.openSchoolLiveChat();" 
                    class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold rounded-xl text-teal-300 hover:text-white bg-teal-500/10 hover:bg-teal-500/20 border border-teal-500/25 transition duration-200 cursor-pointer shadow-sm"
                    title="<?= htmlspecialchars(__t('pub.livechat_open_title')) ?>">
                <span class="relative flex h-2 w-2">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                </span>
                <i class="fa-solid fa-headset text-xs"></i>
                <span class="hidden xl:inline"><?= htmlspecialchars(__t('pub.livechat')) ?></span>
            </button>
            <?php else: ?>
            <button type="button" disabled
                    class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold rounded-xl text-slate-400 bg-slate-800/60 border border-white/10 opacity-60 cursor-not-allowed"
                    title="<?= htmlspecialchars(__t('pub.livechat_disabled_title')) ?>">
                <span class="h-2 w-2 rounded-full bg-amber-400"></span>
                <i class="fa-solid fa-headset text-xs"></i>
                <span class="hidden xl:inline"><?= htmlspecialchars(__t('pub.offline')) ?></span>
            </button>
            <?php endif; ?>

            <?php if (!$is_db_online): ?>
                <span class="inline-flex items-center gap-2 rounded-xl bg-slate-800/80 border border-amber-500/30 px-3.5 sm:px-4 py-2 text-xs sm:text-sm font-semibold text-amber-300 opacity-75 cursor-not-allowed"
                      title="<?= htmlspecialchars(__t('pub.portal_login_disabled_title')) ?>">
                    <i class="fa-solid fa-database text-xs"></i>
                    <span><?= htmlspecialchars(__t('pub.portal_inactive')) ?></span>
                </span>
            <?php elseif ($is_logged_in): ?>
                <a href="<?= $base_path ?>dashboard/index.php" 
                   class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 px-3.5 sm:px-4 py-2 text-xs sm:text-sm font-semibold text-white shadow-lg shadow-blue-600/20 transition group">
                    <i class="fa-solid fa-gauge-high text-xs"></i>
                    <span><?= htmlspecialchars(__t('pub.dashboard')) ?></span>
                    <span class="hidden xl:inline-flex text-[9px] uppercase font-bold px-1.5 py-0.5 rounded-md bg-white/20 text-white leading-none">
                        <?= htmlspecialchars(__t('role.' . $user_role, ucfirst($user_role))) ?>
                    </span>
                </a>
            <?php else: ?>
                <a href="<?= $base_path ?>auth/login.php" 
                   class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-blue-600 via-indigo-600 to-blue-500 hover:from-blue-500 hover:to-indigo-500 px-4 sm:px-5 py-2 text-xs sm:text-sm font-bold text-white shadow-lg shadow-blue-600/25 transition duration-200 group">
                    <i class="fa-solid fa-right-to-bracket text-xs transition-transform group-hover:translate-x-0.5"></i>
                    <span><?= htmlspecialchars(__t('pub.login')) ?></span>
                </a>
            <?php endif; ?>

            <!-- Language Switcher (ID/EN) -->
            <div class="hidden sm:flex items-center rounded-xl border border-white/10 bg-white/5 p-0.5 text-[10px] font-bold" role="group" aria-label="<?= htmlspecialchars(__t('lang.switch')) ?>">
                <a href="<?= htmlspecialchars(langSwitchUrl('id')) ?>" hreflang="id" class="px-2 py-1 rounded-lg transition <?= $current_lang === 'id' ? 'bg-blue-600 text-white' : 'text-slate-400 hover:text-white' ?>" title="<?= htmlspecialchars(__t('lang.indonesian')) ?>">ID</a>
                <a href="<?= htmlspecialchars(langSwitchUrl('en')) ?>" hreflang="en" class="px-2 py-1 rounded-lg transition <?= $current_lang === 'en' ? 'bg-blue-600 text-white' : 'text-slate-400 hover:text-white' ?>" title="<?= htmlspecialchars(__t('lang.english')) ?>">EN</a>
            </div>

            <!-- Mobile Hamburger Toggle Button -->
            <button id="btnUnifiedMobileMenu" type="button" 
                    class="lg:hidden flex h-10 w-10 items-center justify-center rounded-xl border border-white/10 bg-white/5 text-slate-300 hover:text-white hover:bg-white/10 transition cursor-pointer" 
                    aria-label="<?= htmlspecialchars(__t('pub.mobile_menu_aria')) ?>"
                    aria-expanded="false">
                <i id="iconUnifiedMobileMenu" class="fa-solid fa-bars text-base"></i>
            </button>
        </div>
    </div>

    <!-- Mobile Navigation Drawer (Responsif, Rapi, Terstruktur) -->
    <div id="unifiedMobileMenu" class="hidden lg:hidden border-t border-white/10 bg-slate-950/95 px-4 sm:px-6 py-4 space-y-4 backdrop-blur-xl max-h-[85vh] overflow-y-auto">
        <!-- 1. Grup Navigasi Utama -->
        <div class="space-y-1">
            <p class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('pub.mobile_main_nav')) ?></p>
            <a href="<?= $base_path ?>index.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'beranda' ? 'text-blue-400 bg-blue-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-house w-4 text-center text-slate-400"></i> <?= htmlspecialchars(__t('pub.home')) ?>
            </a>
            <a href="<?= $base_path ?>informasi.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'informasi' ? 'text-sky-400 bg-sky-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-bullhorn w-4 text-center text-sky-400"></i> <?= htmlspecialchars(__t('pub.mobile_info_board')) ?>
            </a>
            <a href="<?= $base_path ?>berita.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'berita' ? 'text-blue-400 bg-blue-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-newspaper w-4 text-center text-blue-400"></i> <?= htmlspecialchars(__t('pub.mobile_news')) ?>
            </a>
            <a href="<?= $base_path ?>about.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'about' ? 'text-indigo-400 bg-indigo-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-circle-info w-4 text-center text-indigo-400"></i> <?= htmlspecialchars(__t('pub.mobile_about')) ?>
            </a>
        </div>

        <!-- 2. Grup Layanan & Fasilitas Sekolah -->
        <div class="space-y-1 pt-2 border-t border-white/5">
            <p class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('pub.mobile_services')) ?></p>
            <a href="<?= $base_path ?>ppdb/ppdb.php" 
               class="flex items-center justify-between px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'ppdb' ? 'text-emerald-400 bg-emerald-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <span class="flex items-center gap-3">
                    <i class="fa-solid fa-user-plus w-4 text-center text-emerald-400"></i> <?= htmlspecialchars(__t('pub.ppdb')) ?>
                </span>
                <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30"><?= htmlspecialchars(__t('pub.ppdb_open')) ?></span>
            </a>
            <a href="<?= $base_path ?>kantin.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'kantin' ? 'text-emerald-400 bg-emerald-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-utensils w-4 text-center text-emerald-400"></i> <?= htmlspecialchars(__t('pub.canteen_catalog')) ?>
            </a>
            <a href="<?= $base_path ?>mitra_kantin.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'mitra_kantin' ? 'text-amber-400 bg-amber-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-store w-4 text-center text-amber-400"></i> <?= htmlspecialchars(__t('pub.canteen_partner')) ?>
            </a>
            <a href="<?= $base_path ?>perpustakaan.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'perpustakaan' ? 'text-cyan-400 bg-cyan-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-book-bookmark w-4 text-center text-cyan-400"></i> <?= htmlspecialchars(__t('pub.library')) ?>
            </a>
            <a href="<?= $base_path ?>verify_document.php" 
               class="flex items-center justify-between px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'verify' ? 'text-blue-400 bg-blue-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <span class="flex items-center gap-3">
                    <i class="fa-solid fa-qrcode w-4 text-center text-blue-400"></i> <?= htmlspecialchars(__t('pub.mobile_verify')) ?>
                </span>
                <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded-full bg-blue-500/20 text-blue-300 border border-blue-500/30"><?= htmlspecialchars(__t('pub.mobile_verify_official')) ?></span>
            </a>
            <a href="<?= $base_path ?>apps.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'apps' ? 'text-teal-400 bg-teal-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-mobile-screen-button w-4 text-center text-teal-400"></i> <?= htmlspecialchars(__t('pub.mobile_apps')) ?>
            </a>
        </div>

        <!-- 3. Pusat Bantuan & Kontak -->
        <div class="space-y-1 pt-2 border-t border-white/5">
            <p class="px-3 text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('pub.mobile_help')) ?></p>
            <a href="<?= $base_path ?>faq.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'faq' ? 'text-teal-400 bg-teal-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-circle-question w-4 text-center text-teal-400"></i> <?= htmlspecialchars(__t('pub.mobile_faq')) ?>
            </a>
            <a href="<?= $base_path ?>kontak.php" 
               class="flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-xl transition <?= $nav_active === 'kontak' ? 'text-amber-400 bg-amber-600/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                <i class="fa-solid fa-envelope w-4 text-center text-amber-400"></i> <?= htmlspecialchars(__t('pub.mobile_contact')) ?>
            </a>
            <?php if ($is_db_online): ?>
            <button type="button" 
                    onclick="if(window.openSchoolLiveChat) { window.openSchoolLiveChat(); document.getElementById('unifiedMobileMenu').classList.add('hidden'); }" 
                    class="w-full flex items-center justify-between px-3 py-2 text-sm font-medium rounded-xl text-teal-300 hover:text-white bg-teal-500/10 hover:bg-teal-500/20 border border-teal-500/20 transition cursor-pointer">
                <span class="flex items-center gap-3">
                    <i class="fa-solid fa-headset w-4 text-center text-teal-400"></i> <?= htmlspecialchars(__t('pub.mobile_livechat')) ?>
                </span>
                <span class="text-[10px] font-bold text-emerald-400 flex items-center gap-1">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-400 animate-pulse"></span> <?= htmlspecialchars(__t('pub.online')) ?>
                </span>
            </button>
            <?php else: ?>
            <button type="button" disabled
                    class="w-full flex items-center justify-between px-3 py-2 text-sm font-medium rounded-xl text-slate-400 bg-slate-800/60 border border-white/10 opacity-60 cursor-not-allowed">
                <span class="flex items-center gap-3">
                    <i class="fa-solid fa-headset w-4 text-center text-slate-500"></i> <?= htmlspecialchars(__t('pub.mobile_livechat')) ?>
                </span>
                <span class="text-[10px] font-bold text-amber-400 flex items-center gap-1">
                    <span class="h-1.5 w-1.5 rounded-full bg-amber-400"></span> <?= htmlspecialchars(__t('pub.inactive')) ?>
                </span>
            </button>
            <?php endif; ?>
        </div>

        <!-- 4. Tombol Aksi Autentikasi -->
        <div class="pt-3 border-t border-white/10">
            <?php if (!$is_db_online): ?>
                <div class="flex items-center justify-center gap-2 rounded-xl bg-slate-800/80 border border-amber-500/30 py-3 text-sm font-bold text-amber-300 opacity-75 cursor-not-allowed">
                    <i class="fa-solid fa-database"></i> <?= htmlspecialchars(__t('pub.mobile_portal_disabled')) ?>
                </div>
            <?php elseif ($is_logged_in): ?>
                <a href="<?= $base_path ?>dashboard/index.php" 
                   class="flex items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 py-3 text-sm font-bold text-white shadow-lg shadow-blue-500/25">
                    <i class="fa-solid fa-gauge-high"></i> <?= htmlspecialchars(__t('pub.mobile_dashboard')) ?> (<?= htmlspecialchars(__t('role.' . $user_role, ucfirst($user_role))) ?>)
                </a>
            <?php else: ?>
                <a href="<?= $base_path ?>auth/login.php" 
                   class="flex items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 py-3 text-sm font-bold text-white shadow-lg shadow-blue-500/25">
                    <i class="fa-solid fa-right-to-bracket"></i> <?= htmlspecialchars(__t('pub.mobile_login')) ?>
                </a>
            <?php endif; ?>
        </div>

        <!-- 5. Pemilih Bahasa -->
        <div class="flex items-center justify-between pt-3 border-t border-white/10">
            <span class="flex items-center gap-2 text-xs font-medium text-slate-400">
                <i class="fa-solid fa-language text-blue-400"></i> <?= htmlspecialchars(__t('lang.switch')) ?>
            </span>
            <div class="flex items-center rounded-xl border border-white/10 bg-white/5 p-0.5 text-[10px] font-bold" role="group" aria-label="<?= htmlspecialchars(__t('lang.switch')) ?>">
                <a href="<?= htmlspecialchars(langSwitchUrl('id')) ?>" hreflang="id" class="px-3 py-1.5 rounded-lg transition <?= $current_lang === 'id' ? 'bg-blue-600 text-white' : 'text-slate-400 hover:text-white' ?>">ID · <?= htmlspecialchars(__t('lang.indonesian')) ?></a>
                <a href="<?= htmlspecialchars(langSwitchUrl('en')) ?>" hreflang="en" class="px-3 py-1.5 rounded-lg transition <?= $current_lang === 'en' ? 'bg-blue-600 text-white' : 'text-slate-400 hover:text-white' ?>">EN · <?= htmlspecialchars(__t('lang.english')) ?></a>
            </div>
        </div>
    </div>
</header>

<?php if (!$is_db_online): ?>
<div class="border-b border-amber-500/30 bg-amber-500/10 backdrop-blur-md">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs text-amber-200">
        <div class="flex items-center gap-2.5">
            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-amber-500/20 text-amber-300">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </span>
            <span>
                <strong class="font-bold text-amber-300"><?= htmlspecialchars(__t('pub.offline_title')) ?></strong>
                <?= htmlspecialchars(__t('pub.offline_desc')) ?>
            </span>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
// Toggle Mobile Drawer & Ubah Ikon Hamburger/Close
document.addEventListener('DOMContentLoaded', function() {
    const btnToggle = document.getElementById('btnUnifiedMobileMenu');
    const drawer = document.getElementById('unifiedMobileMenu');
    const iconToggle = document.getElementById('iconUnifiedMobileMenu');

    if (btnToggle && drawer) {
        btnToggle.addEventListener('click', function(e) {
            e.stopPropagation();
            const isHidden = drawer.classList.toggle('hidden');
            btnToggle.setAttribute('aria-expanded', !isHidden);
            
            if (iconToggle) {
                if (isHidden) {
                    iconToggle.classList.remove('fa-xmark');
                    iconToggle.classList.add('fa-bars');
                } else {
                    iconToggle.classList.remove('fa-bars');
                    iconToggle.classList.add('fa-xmark');
                }
            }
        });

        // Tutup drawer jika mengklik di luar area navbar
        document.addEventListener('click', function(e) {
            if (!drawer.classList.contains('hidden') && !drawer.contains(e.target) && !btnToggle.contains(e.target)) {
                drawer.classList.add('hidden');
                btnToggle.setAttribute('aria-expanded', 'false');
                if (iconToggle) {
                    iconToggle.classList.remove('fa-xmark');
                    iconToggle.classList.add('fa-bars');
                }
            }
        });

        // Tutup drawer jika tombol ESC ditekan
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && !drawer.classList.contains('hidden')) {
                drawer.classList.add('hidden');
                btnToggle.setAttribute('aria-expanded', 'false');
                if (iconToggle) {
                    iconToggle.classList.remove('fa-xmark');
                    iconToggle.classList.add('fa-bars');
                }
            }
        });
    }
});
</script>
