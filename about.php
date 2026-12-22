<?php
/**
 * Halaman Tentang Kami (About Us)
 * Profil Lembaga Sekolah, Visi & Misi, Ekosistem 5 Role, dan Keunggulan Manajemen-PHP
 */
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';

$school_info = getSchoolSettings($pdo);

// Statistik dinamis dari database (dengan cache snapshot publik)
$about_stats = withPublicCache('public_about_stats', function() use ($pdo) {
    return [
        'students' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'siswa'")->fetchColumn(),
        'teachers' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'guru'")->fetchColumn(),
        'books'    => (int)$pdo->query("SELECT COUNT(*) FROM library_books")->fetchColumn(),
        'ppdb'     => (int)$pdo->query("SELECT COUNT(*) FROM ppdb_registrations")->fetchColumn(),
    ];
}, ['students' => 0, 'teachers' => 0, 'books' => 0, 'ppdb' => 0]);

$total_students = (int)($about_stats['students'] ?? 0);
$total_teachers = (int)($about_stats['teachers'] ?? 0);
$total_books    = (int)($about_stats['books'] ?? 0);
$total_ppdb     = (int)($about_stats['ppdb'] ?? 0);

// Fallback display numbers if fresh DB install
$display_students = $total_students > 0 ? $total_students : 720;
$display_teachers = $total_teachers > 0 ? $total_teachers : 48;
$display_books    = $total_books > 0 ? $total_books : 1450;
$display_ppdb     = $total_ppdb > 0 ? $total_ppdb : 150;

$is_logged_in = isset($_SESSION['user_id']);
$user_name = $_SESSION['user_name'] ?? '';
$user_role = $_SESSION['user_role'] ?? '';
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars(__t('about.meta_title')) ?> - <?= htmlspecialchars($school_info['school_name'] ?? 'Manajemen-PHP') ?></title>
    <meta name="description" content="<?= htmlspecialchars(__tf('about.meta_desc', ['school' => $school_info['school_name'] ?? 'Manajemen-PHP'])) ?>">

    <!-- Tailwind CSS v4 Browser CDN -->
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    
    <!-- Font Awesome 6 Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">

    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .glow-radial-blue {
            background: radial-gradient(circle at 50% 0%, rgba(37, 99, 235, 0.18) 0%, rgba(15, 23, 42, 0) 70%);
        }
        .glow-radial-emerald {
            background: radial-gradient(circle at 50% 100%, rgba(16, 185, 129, 0.12) 0%, rgba(15, 23, 42, 0) 70%);
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased selection:bg-blue-600 selection:text-white flex flex-col justify-between">

    <?php
    $nav_active = 'about';
    require_once __DIR__ . '/includes/navbar.php';
    ?>

    <main class="relative z-10 flex-grow">

        <!-- ================= HERO SECTION ================= -->
        <section class="relative overflow-hidden pt-12 pb-20 md:pt-16 md:pb-28 glow-radial-blue">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                
                <div class="text-center max-w-3xl mx-auto space-y-5">
                    
                    <div class="inline-flex items-center gap-2 rounded-full border border-blue-500/30 bg-blue-500/10 px-4 py-1.5 text-xs sm:text-sm font-semibold text-blue-300 backdrop-blur-sm">
                        <span class="flex h-2 w-2 rounded-full bg-blue-500 animate-pulse"></span>
                        <?= htmlspecialchars(__t('about.hero_badge')) ?>
                    </div>

                    <h1 class="text-3xl sm:text-5xl lg:text-6xl font-extrabold tracking-tight text-white leading-tight">
                        <?= htmlspecialchars(__t('about.hero_title_before')) ?> <span class="bg-gradient-to-r from-blue-400 via-indigo-400 to-teal-400 bg-clip-text text-transparent"><?= htmlspecialchars(__t('about.hero_title_highlight')) ?></span>
                    </h1>

                    <p class="text-base sm:text-lg text-slate-300 leading-relaxed max-w-2xl mx-auto">
                        <strong class="text-white"><?= htmlspecialchars($school_info['school_name'] ?? 'SMA Bina Bangsa Nusantara') ?></strong> <?= htmlspecialchars(__t('about.hero_desc')) ?>
                    </p>

                    <div class="flex flex-wrap items-center justify-center gap-3 pt-4">
                        <a href="#profil-sekolah" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-6 py-3 text-sm font-bold text-white shadow-xl shadow-blue-600/30 hover:bg-blue-500 transition duration-300">
                            <i class="fa-solid fa-landmark"></i>
                            <span><?= htmlspecialchars(__t('about.cta_profile')) ?></span>
                        </a>
                        <a href="ppdb/ppdb.php" class="inline-flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-6 py-3 text-sm font-bold text-emerald-300 hover:bg-emerald-500/20 transition duration-300">
                            <i class="fa-solid fa-graduation-cap"></i>
                            <span><?= htmlspecialchars(__t('about.cta_ppdb_hero')) ?></span>
                        </a>
                    </div>

                </div>

                <!-- STATS COUNTER BAR -->
                <div class="mt-14 sm:mt-18 grid grid-cols-2 md:grid-cols-4 gap-4 sm:gap-6">
                    
                    <div class="group relative rounded-2xl border border-white/10 bg-slate-900/60 p-5 sm:p-6 backdrop-blur transition hover:border-blue-500/40 hover:bg-slate-900/90">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('about.stats_students')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-blue-500/10 text-blue-400 text-sm group-hover:scale-110 transition">
                                <i class="fa-solid fa-user-graduate"></i>
                            </span>
                        </div>
                        <div class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight"><?= number_format($display_students) ?>+</div>
                        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('about.stats_students_sub')) ?></p>
                    </div>

                    <div class="group relative rounded-2xl border border-white/10 bg-slate-900/60 p-5 sm:p-6 backdrop-blur transition hover:border-indigo-500/40 hover:bg-slate-900/90">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('about.stats_teachers')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-500/10 text-indigo-400 text-sm group-hover:scale-110 transition">
                                <i class="fa-solid fa-chalkboard-user"></i>
                            </span>
                        </div>
                        <div class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight"><?= number_format($display_teachers) ?></div>
                        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('about.stats_teachers_sub')) ?></p>
                    </div>

                    <div class="group relative rounded-2xl border border-white/10 bg-slate-900/60 p-5 sm:p-6 backdrop-blur transition hover:border-emerald-500/40 hover:bg-slate-900/90">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('about.stats_books')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-500/10 text-emerald-400 text-sm group-hover:scale-110 transition">
                                <i class="fa-solid fa-book-bookmark"></i>
                            </span>
                        </div>
                        <div class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight"><?= number_format($display_books) ?>+</div>
                        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('about.stats_books_sub')) ?></p>
                    </div>

                    <div class="group relative rounded-2xl border border-white/10 bg-slate-900/60 p-5 sm:p-6 backdrop-blur transition hover:border-amber-500/40 hover:bg-slate-900/90">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('about.stats_ppdb')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-amber-500/10 text-amber-400 text-sm group-hover:scale-110 transition">
                                <i class="fa-solid fa-award"></i>
                            </span>
                        </div>
                        <div class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight"><?= number_format($display_ppdb) ?></div>
                        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__tf('about.stats_ppdb_sub', ['year' => $school_info['academic_year'] ?? '2026/2027 Ganjil'])) ?></p>
                    </div>

                </div>

            </div>
        </section>

        <!-- ================= PROFIL SEKOLAH SECTION ================= -->
        <section id="profil-sekolah" class="py-16 md:py-24 border-t border-white/5 bg-slate-900/40">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-10 items-center">
                    
                    <!-- Left: Card Identitas Resmi Sekolah -->
                    <div class="lg:col-span-5 relative">
                        <div class="absolute -inset-1 rounded-3xl bg-gradient-to-r from-blue-600 to-indigo-600 opacity-20 blur-xl"></div>
                        
                        <div class="relative rounded-3xl border border-white/10 bg-slate-950 p-6 sm:p-8 shadow-2xl backdrop-blur">
                            
                            <div class="flex items-center gap-4 pb-6 border-b border-white/10">
                                <div class="flex h-16 w-16 items-center justify-center rounded-2xl bg-gradient-to-br from-blue-600 to-indigo-700 text-white text-3xl shadow-lg shadow-blue-500/30">
                                    <i class="fa-solid fa-school"></i>
                                </div>
                                <div>
                                    <span class="inline-block rounded-full bg-emerald-500/20 px-2.5 py-0.5 text-[11px] font-bold text-emerald-400">
                                        <?= htmlspecialchars($school_info['school_accreditation'] ?? 'Akreditasi A (Unggul)') ?>
                                    </span>
                                    <h3 class="text-lg sm:text-xl font-bold text-white mt-1">
                                        <?= htmlspecialchars($school_info['school_name'] ?? 'SMA Bina Bangsa Nusantara') ?>
                                    </h3>
                                    <p class="text-xs text-slate-400 font-mono">
                                        NPSN: <?= htmlspecialchars($school_info['school_npsn'] ?? '20108921') ?> | <?= htmlspecialchars($school_info['school_curriculum'] ?? 'Kurikulum Merdeka') ?>
                                    </p>
                                </div>
                            </div>

                            <div class="py-6 space-y-4 text-xs sm:text-sm">
                                <div class="flex items-start gap-3">
                                    <div class="h-7 w-7 rounded-lg bg-blue-500/10 text-blue-400 flex items-center justify-center shrink-0">
                                        <i class="fa-solid fa-location-dot"></i>
                                    </div>
                                    <div>
                                        <span class="text-slate-400 block text-xs"><?= htmlspecialchars(__t('about.address_label')) ?></span>
                                        <span class="font-medium text-slate-200"><?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan Nasional No. 45, Kebayoran Baru, Jakarta') ?></span>
                                    </div>
                                </div>

                                <div class="flex items-start gap-3">
                                    <div class="h-7 w-7 rounded-lg bg-indigo-500/10 text-indigo-400 flex items-center justify-center shrink-0">
                                        <i class="fa-solid fa-envelope"></i>
                                    </div>
                                    <div>
                                        <span class="text-slate-400 block text-xs"><?= htmlspecialchars(__t('about.email_label')) ?></span>
                                        <span class="font-medium text-slate-200"><?= htmlspecialchars($school_info['school_email'] ?? 'info@binabangsa.sch.id') ?></span>
                                    </div>
                                </div>

                                <div class="flex items-start gap-3">
                                    <div class="h-7 w-7 rounded-lg bg-emerald-500/10 text-emerald-400 flex items-center justify-center shrink-0">
                                        <i class="fa-solid fa-phone"></i>
                                    </div>
                                    <div>
                                        <span class="text-slate-400 block text-xs"><?= htmlspecialchars(__t('about.phone_label')) ?></span>
                                        <span class="font-medium text-slate-200"><?= htmlspecialchars($school_info['school_phone'] ?? '(021) 789-0123') ?></span>
                                    </div>
                                </div>

                                <div class="flex items-start gap-3">
                                    <div class="h-7 w-7 rounded-lg bg-purple-500/10 text-purple-400 flex items-center justify-center shrink-0">
                                        <i class="fa-solid fa-globe"></i>
                                    </div>
                                    <div>
                                        <span class="text-slate-400 block text-xs"><?= htmlspecialchars(__t('about.website_label')) ?></span>
                                        <a href="<?= htmlspecialchars($school_info['school_website'] ?? '#') ?>" target="_blank" class="font-medium text-blue-400 hover:underline">
                                            <?= htmlspecialchars($school_info['school_website'] ?? 'https://binabangsa.sch.id') ?>
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <div class="pt-5 border-t border-white/10 flex items-center gap-3">
                                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-900 border border-white/10 text-blue-400">
                                    <i class="fa-solid fa-user-tie"></i>
                                </div>
                                <div>
                                    <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('about.headmaster')) ?></p>
                                    <p class="text-sm font-bold text-white"><?= htmlspecialchars($school_info['headmaster_name'] ?? 'Dr. H. Bambang Sudirman, M.Pd') ?></p>
                                    <p class="text-[11px] text-slate-400 font-mono">NIP: <?= htmlspecialchars($school_info['headmaster_nip'] ?? '19750812 199903 1 002') ?></p>
                                </div>
                            </div>

                        </div>
                    </div>

                    <!-- Right: Narasi & Visi Misi -->
                    <div class="lg:col-span-7 space-y-6">
                        
                        <div>
                            <span class="text-xs font-bold uppercase tracking-wider text-blue-400"><?= htmlspecialchars(__t('about.about_badge')) ?></span>
                            <h2 class="text-2xl sm:text-4xl font-extrabold text-white mt-1 tracking-tight">
                                <?= htmlspecialchars(__t('about.about_title')) ?>
                            </h2>
                            <p class="mt-4 text-sm sm:text-base text-slate-300 leading-relaxed">
                                <?= nl2br(htmlspecialchars($school_info['school_history'] ?? __t('about.history_fallback'))) ?>
                            </p>
                        </div>

                        <!-- Visi & Misi Tab / Cards -->
                        <div class="space-y-4">
                            
                            <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-5 backdrop-blur">
                                <div class="flex items-center gap-3 mb-2">
                                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-blue-500/20 text-blue-400 font-bold text-xs">
                                        <i class="fa-solid fa-eye"></i>
                                    </span>
                                    <h4 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.vision_title')) ?></h4>
                                </div>
                                <p class="text-sm text-slate-300 italic pl-11">
                                    &ldquo;<?= htmlspecialchars($school_info['school_vision'] ?? __t('about.vision_fallback')) ?>&rdquo;
                                </p>
                            </div>

                            <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-5 backdrop-blur">
                                <div class="flex items-center gap-3 mb-3">
                                    <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-500/20 text-emerald-400 font-bold text-xs">
                                        <i class="fa-solid fa-bullseye"></i>
                                    </span>
                                    <h4 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.mission_title')) ?></h4>
                                </div>
                                <?php
                                $missions = function_exists('getSchoolMissions') ? getSchoolMissions($pdo) : [];
                                if (empty($missions)) {
                                    $missions = [
                                        __t('about.mission_fallback_1'),
                                        __t('about.mission_fallback_2'),
                                        __t('about.mission_fallback_3'),
                                        __t('about.mission_fallback_4'),
                                    ];
                                }
                                ?>
                                <ul class="grid grid-cols-1 sm:grid-cols-2 gap-3 pl-1 text-xs sm:text-sm text-slate-300">
                                    <?php foreach ($missions as $m_item): ?>
                                    <li class="flex items-start gap-2">
                                        <i class="fa-solid fa-check-circle text-emerald-400 mt-1 shrink-0"></i>
                                        <span><?= htmlspecialchars($m_item) ?></span>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>

                        </div>

                    </div>

                </div>

            </div>
        </section>

        <!-- ================= 5 ROLE SISTEM SECTION ================= -->
        <section class="py-16 md:py-24 border-t border-white/5 relative">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                
                <div class="text-center max-w-2xl mx-auto mb-14 space-y-3">
                    <span class="text-xs font-bold uppercase tracking-wider text-blue-400"><?= htmlspecialchars(__t('about.roles_badge')) ?></span>
                    <h2 class="text-2xl sm:text-4xl font-extrabold text-white tracking-tight">
                        <?= htmlspecialchars(__t('about.roles_title')) ?>
                    </h2>
                    <p class="text-sm text-slate-400">
                        <?= htmlspecialchars(__t('about.roles_desc')) ?>
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-5 gap-4">
                    
                    <!-- 1. Administrator -->
                    <div class="rounded-2xl border border-red-500/20 bg-slate-900/60 p-5 backdrop-blur transition hover:border-red-500/50 hover:bg-slate-900 group">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-red-500/10 text-red-400 text-xl mb-4 group-hover:scale-110 transition">
                            <i class="fa-solid fa-shield-halved"></i>
                        </div>
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-red-500/20 text-red-300"><?= htmlspecialchars(__t('about.role.admin_level')) ?></span>
                        <h3 class="text-base font-bold text-white mt-2"><?= htmlspecialchars(__t('about.role.admin_title')) ?></h3>
                        <p class="text-xs text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.role.admin_desc')) ?>
                        </p>
                    </div>

                    <!-- 2. Staf TU -->
                    <div class="rounded-2xl border border-blue-500/20 bg-slate-900/60 p-5 backdrop-blur transition hover:border-blue-500/50 hover:bg-slate-900 group">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-blue-500/10 text-blue-400 text-xl mb-4 group-hover:scale-110 transition">
                            <i class="fa-solid fa-id-card-clip"></i>
                        </div>
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-blue-500/20 text-blue-300"><?= htmlspecialchars(__t('about.role.staff_level')) ?></span>
                        <h3 class="text-base font-bold text-white mt-2"><?= htmlspecialchars(__t('about.role.staff_title')) ?></h3>
                        <p class="text-xs text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.role.staff_desc')) ?>
                        </p>
                    </div>

                    <!-- 3. Guru -->
                    <div class="rounded-2xl border border-emerald-500/20 bg-slate-900/60 p-5 backdrop-blur transition hover:border-emerald-500/50 hover:bg-slate-900 group">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400 text-xl mb-4 group-hover:scale-110 transition">
                            <i class="fa-solid fa-chalkboard-user"></i>
                        </div>
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300"><?= htmlspecialchars(__t('about.role.teacher_level')) ?></span>
                        <h3 class="text-base font-bold text-white mt-2"><?= htmlspecialchars(__t('about.role.teacher_title')) ?></h3>
                        <p class="text-xs text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.role.teacher_desc')) ?>
                        </p>
                    </div>

                    <!-- 4. Siswa -->
                    <div class="rounded-2xl border border-purple-500/20 bg-slate-900/60 p-5 backdrop-blur transition hover:border-purple-500/50 hover:bg-slate-900 group">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-purple-500/10 text-purple-400 text-xl mb-4 group-hover:scale-110 transition">
                            <i class="fa-solid fa-user-graduate"></i>
                        </div>
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-purple-500/20 text-purple-300"><?= htmlspecialchars(__t('about.role.student_level')) ?></span>
                        <h3 class="text-base font-bold text-white mt-2"><?= htmlspecialchars(__t('about.role.student_title')) ?></h3>
                        <p class="text-xs text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.role.student_desc')) ?>
                        </p>
                    </div>

                    <!-- 5. Orang Tua -->
                    <div class="rounded-2xl border border-amber-500/20 bg-slate-900/60 p-5 backdrop-blur transition hover:border-amber-500/50 hover:bg-slate-900 group">
                        <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-amber-500/10 text-amber-400 text-xl mb-4 group-hover:scale-110 transition">
                            <i class="fa-solid fa-person-breastfeeding"></i>
                        </div>
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-amber-500/20 text-amber-300"><?= htmlspecialchars(__t('about.role.parent_level')) ?></span>
                        <h3 class="text-base font-bold text-white mt-2"><?= htmlspecialchars(__t('about.role.parent_title')) ?></h3>
                        <p class="text-xs text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.role.parent_desc')) ?>
                        </p>
                    </div>

                </div>

            </div>
        </section>

        <!-- ================= FITUR UNGGULAN APLIKASI ================= -->
        <section class="py-16 md:py-24 border-t border-white/5 bg-slate-900/30">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                
                <div class="text-center max-w-2xl mx-auto mb-14 space-y-3">
                    <span class="text-xs font-bold uppercase tracking-wider text-emerald-400"><?= htmlspecialchars(__t('about.features_badge')) ?></span>
                    <h2 class="text-2xl sm:text-4xl font-extrabold text-white tracking-tight">
                        <?= htmlspecialchars(__t('about.features_title')) ?>
                    </h2>
                    <p class="text-sm text-slate-400">
                        <?= htmlspecialchars(__t('about.features_desc')) ?>
                    </p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                    
                    <div class="rounded-2xl border border-white/10 bg-slate-950 p-6 shadow-md transition hover:-translate-y-1 hover:border-emerald-500/40">
                        <div class="h-10 w-10 rounded-xl bg-emerald-500/10 text-emerald-400 flex items-center justify-center text-lg mb-4">
                            <i class="fa-solid fa-laptop-file"></i>
                        </div>
                        <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.feature.ppdb_title')) ?></h3>
                        <p class="text-xs sm:text-sm text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.feature.ppdb_desc')) ?>
                        </p>
                    </div>

                    <div class="rounded-2xl border border-white/10 bg-slate-950 p-6 shadow-md transition hover:-translate-y-1 hover:border-blue-500/40">
                        <div class="h-10 w-10 rounded-xl bg-blue-500/10 text-blue-400 flex items-center justify-center text-lg mb-4">
                            <i class="fa-solid fa-qrcode"></i>
                        </div>
                        <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.feature.qr_title')) ?></h3>
                        <p class="text-xs sm:text-sm text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.feature.qr_desc')) ?>
                        </p>
                    </div>

                    <div class="rounded-2xl border border-white/10 bg-slate-950 p-6 shadow-md transition hover:-translate-y-1 hover:border-indigo-500/40">
                        <div class="h-10 w-10 rounded-xl bg-indigo-500/10 text-indigo-400 flex items-center justify-center text-lg mb-4">
                            <i class="fa-solid fa-book-open-reader"></i>
                        </div>
                        <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.feature.library_title')) ?></h3>
                        <p class="text-xs sm:text-sm text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.feature.library_desc')) ?>
                        </p>
                    </div>

                    <div class="rounded-2xl border border-white/10 bg-slate-950 p-6 shadow-md transition hover:-translate-y-1 hover:border-amber-500/40">
                        <div class="h-10 w-10 rounded-xl bg-amber-500/10 text-amber-400 flex items-center justify-center text-lg mb-4">
                            <i class="fa-solid fa-file-invoice-dollar"></i>
                        </div>
                        <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.feature.finance_title')) ?></h3>
                        <p class="text-xs sm:text-sm text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.feature.finance_desc')) ?>
                        </p>
                    </div>

                    <div class="rounded-2xl border border-white/10 bg-slate-950 p-6 shadow-md transition hover:-translate-y-1 hover:border-purple-500/40">
                        <div class="h-10 w-10 rounded-xl bg-purple-500/10 text-purple-400 flex items-center justify-center text-lg mb-4">
                            <i class="fa-solid fa-envelope-open-text"></i>
                        </div>
                        <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.feature.letter_title')) ?></h3>
                        <p class="text-xs sm:text-sm text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.feature.letter_desc')) ?>
                        </p>
                    </div>

                    <div class="rounded-2xl border border-white/10 bg-slate-950 p-6 shadow-md transition hover:-translate-y-1 hover:border-rose-500/40">
                        <div class="h-10 w-10 rounded-xl bg-rose-500/10 text-rose-400 flex items-center justify-center text-lg mb-4">
                            <i class="fa-solid fa-lock"></i>
                        </div>
                        <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('about.feature.security_title')) ?></h3>
                        <p class="text-xs sm:text-sm text-slate-400 mt-2 leading-relaxed">
                            <?= htmlspecialchars(__t('about.feature.security_desc')) ?>
                        </p>
                    </div>

                </div>

            </div>
        </section>

        <!-- ================= FAQ SECTION ================= -->
        <section class="py-16 md:py-24 border-t border-white/5">
            <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
                
                <div class="text-center mb-12 space-y-2">
                    <span class="text-xs font-bold uppercase tracking-wider text-blue-400"><?= htmlspecialchars(__t('about.faq_badge')) ?></span>
                    <h2 class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight">
                        <?= htmlspecialchars(__t('about.faq_title')) ?>
                    </h2>
                </div>

                <div class="space-y-3" id="faqAccordion">
                    
                    <!-- FAQ 1 -->
                    <div class="rounded-2xl border border-white/10 bg-slate-900/70 overflow-hidden">
                        <button type="button" class="faq-toggle w-full flex items-center justify-between p-5 text-left text-sm sm:text-base font-bold text-white hover:text-blue-400 transition" onclick="toggleFaq(this)">
                            <span><?= htmlspecialchars(__t('about.faq.q1')) ?></span>
                            <i class="fa-solid fa-chevron-down text-xs text-slate-400 transition-transform duration-300"></i>
                        </button>
                        <div class="faq-content hidden px-5 pb-5 text-xs sm:text-sm text-slate-300 leading-relaxed border-t border-white/5 pt-3">
                            <?= str_replace(
                                htmlspecialchars(__t('pub.ppdb')),
                                '<a href="ppdb/ppdb.php" class="text-emerald-400 underline font-semibold">' . htmlspecialchars(__t('pub.ppdb')) . '</a>',
                                htmlspecialchars(__t('about.faq.a1'))
                            ) ?>
                        </div>
                    </div>

                    <!-- FAQ 2 -->
                    <div class="rounded-2xl border border-white/10 bg-slate-900/70 overflow-hidden">
                        <button type="button" class="faq-toggle w-full flex items-center justify-between p-5 text-left text-sm sm:text-base font-bold text-white hover:text-blue-400 transition" onclick="toggleFaq(this)">
                            <span><?= htmlspecialchars(__t('about.faq.q2')) ?></span>
                            <i class="fa-solid fa-chevron-down text-xs text-slate-400 transition-transform duration-300"></i>
                        </button>
                        <div class="faq-content hidden px-5 pb-5 text-xs sm:text-sm text-slate-300 leading-relaxed border-t border-white/5 pt-3">
                            <?= htmlspecialchars(__t('about.faq.a2')) ?>
                        </div>
                    </div>

                    <!-- FAQ 3 -->
                    <div class="rounded-2xl border border-white/10 bg-slate-900/70 overflow-hidden">
                        <button type="button" class="faq-toggle w-full flex items-center justify-between p-5 text-left text-sm sm:text-base font-bold text-white hover:text-blue-400 transition" onclick="toggleFaq(this)">
                            <span><?= htmlspecialchars(__t('about.faq.q3')) ?></span>
                            <i class="fa-solid fa-chevron-down text-xs text-slate-400 transition-transform duration-300"></i>
                        </button>
                        <div class="faq-content hidden px-5 pb-5 text-xs sm:text-sm text-slate-300 leading-relaxed border-t border-white/5 pt-3">
                            <?= htmlspecialchars(__t('about.faq.a3')) ?>
                        </div>
                    </div>

                    <!-- FAQ 4 -->
                    <div class="rounded-2xl border border-white/10 bg-slate-900/70 overflow-hidden">
                        <button type="button" class="faq-toggle w-full flex items-center justify-between p-5 text-left text-sm sm:text-base font-bold text-white hover:text-blue-400 transition" onclick="toggleFaq(this)">
                            <span><?= htmlspecialchars(__t('about.faq.q4')) ?></span>
                            <i class="fa-solid fa-chevron-down text-xs text-slate-400 transition-transform duration-300"></i>
                        </button>
                        <div class="faq-content hidden px-5 pb-5 text-xs sm:text-sm text-slate-300 leading-relaxed border-t border-white/5 pt-3">
                            <?= __tf('about.faq.a4', [
                                'phone' => '<strong class="text-white">' . htmlspecialchars($school_info['school_phone'] ?? '(021) 789-0123') . '</strong>',
                                'email' => '<strong class="text-white">' . htmlspecialchars($school_info['school_email'] ?? 'info@binabangsa.sch.id') . '</strong>',
                            ]) ?>
                        </div>
                    </div>

                </div>

            </div>
        </section>

        <!-- ================= CTA BANNER ================= -->
        <section class="py-16 border-t border-white/5 glow-radial-emerald">
            <div class="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                <div class="rounded-3xl border border-emerald-500/30 bg-gradient-to-r from-emerald-950/60 via-slate-900 to-slate-900 p-8 sm:p-12 text-center backdrop-blur shadow-2xl relative overflow-hidden">
                    <div class="relative z-10 max-w-2xl mx-auto space-y-4">
                        <span class="inline-block rounded-full bg-emerald-500/20 px-3.5 py-1 text-xs font-bold text-emerald-300">
                            <?= htmlspecialchars(__tf('about.cta_badge', ['year' => $school_info['academic_year'] ?? '2026/2027 Ganjil'])) ?>
                        </span>
                        <h2 class="text-2xl sm:text-4xl font-extrabold text-white tracking-tight">
                            <?= htmlspecialchars(__tf('about.cta_title', ['school' => $school_info['school_name'] ?? __t('home.school_fallback')])) ?>
                        </h2>
                        <p class="text-sm sm:text-base text-slate-300 leading-relaxed">
                            <?= htmlspecialchars(__t('about.cta_desc')) ?>
                        </p>
                        <div class="flex flex-wrap items-center justify-center gap-3 pt-3">
                            <a href="ppdb/ppdb.php" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-6 py-3 text-sm font-bold text-white shadow-lg shadow-emerald-600/30 transition">
                                <i class="fa-solid fa-graduation-cap"></i>
                                <span><?= htmlspecialchars(__t('about.cta_ppdb')) ?></span>
                            </a>
                            <a href="auth/login.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-6 py-3 text-sm font-semibold text-slate-200 transition">
                                <i class="fa-solid fa-arrow-right-to-bracket"></i>
                                <span><?= htmlspecialchars(__t('about.cta_login')) ?></span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main>

    <?php
    require_once __DIR__ . '/includes/footer.php';
    ?>

    <!-- Vanilla JS Interactivity -->
    <script>
        // Toggle Mobile Menu
        const btnMobileMenu = document.getElementById('btnMobileMenu');
        const mobileMenu = document.getElementById('mobileMenu');
        if (btnMobileMenu && mobileMenu) {
            btnMobileMenu.addEventListener('click', () => {
                mobileMenu.classList.toggle('hidden');
            });
        }

        // Toggle FAQ Accordion
        function toggleFaq(btn) {
            const content = btn.nextElementSibling;
            const icon = btn.querySelector('.fa-chevron-down');
            const isHidden = content.classList.contains('hidden');

            // Tutup semua yang lain
            document.querySelectorAll('.faq-content').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.faq-toggle i').forEach(el => el.classList.remove('rotate-180'));

            if (isHidden) {
                content.classList.remove('hidden');
                icon.classList.add('rotate-180');
            }
        }
    </script>
</body>
</html>
