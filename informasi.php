<?php
/**
 * Halaman Publik Papan Informasi & Mading Digital Sekolah
 * Halaman terpisah mandiri sebelum login (Public Open Access)
 * Terhubung langsung ke modul `announcements` dan `calendar_events`.
 */
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';

$school_info  = getSchoolSettings($pdo);
$is_logged_in = isset($_SESSION['user_id']);
$user_id      = $is_logged_in ? (int)$_SESSION['user_id'] : 0;
$user_role    = $_SESSION['user_role'] ?? '';
$user_name    = $_SESSION['user_name'] ?? '';

// -------------------------------------------------------------
// 1. STATISTIK SISTEM INFORMASI (dengan cache snapshot publik)
// -------------------------------------------------------------
$info_stats = withPublicCache('public_info_stats', function() use ($pdo) {
    return [
        'total' => (int)$pdo->query("
            SELECT COUNT(*) FROM announcements 
            WHERE status = 'published' AND (expires_at IS NULL OR expires_at > NOW())
        ")->fetchColumn(),
        'urgent' => (int)$pdo->query("
            SELECT COUNT(*) FROM announcements 
            WHERE status = 'published' AND (expires_at IS NULL OR expires_at > NOW())
              AND (category IN ('darurat', 'penting') OR is_pinned = 1)
        ")->fetchColumn(),
        'events' => (int)$pdo->query("
            SELECT COUNT(*) FROM calendar_events 
            WHERE event_date >= CURRENT_DATE()
        ")->fetchColumn(),
        'attachment' => (int)$pdo->query("
            SELECT COUNT(*) FROM announcements 
            WHERE status = 'published' AND attachment_url IS NOT NULL AND attachment_url != ''
        ")->fetchColumn(),
    ];
}, ['total' => 0, 'urgent' => 0, 'events' => 0, 'attachment' => 0]);

$stat_total_announcements = (int)($info_stats['total'] ?? 0);
$stat_urgent_count        = (int)($info_stats['urgent'] ?? 0);
$stat_events_count        = (int)($info_stats['events'] ?? 0);
$stat_attachment_count    = (int)($info_stats['attachment'] ?? 0);

// -------------------------------------------------------------
// 2. QUERY DAFTAR PENGUMUMAN PUBLIK AKTIF
// -------------------------------------------------------------
$announcements = withPublicCache('public_info_announcements', function() use ($pdo) {
    $stmt_ann = $pdo->prepare("
        SELECT a.*, u.name as author_name, u.role as author_role
        FROM announcements a
        LEFT JOIN users u ON a.author_id = u.id
        WHERE a.status = 'published'
          AND (a.expires_at IS NULL OR a.expires_at > NOW())
        ORDER BY a.is_pinned DESC, a.created_at DESC
    ");
    $stmt_ann->execute();
    return $stmt_ann->fetchAll(PDO::FETCH_ASSOC);
}, []);

$urgent_announcements = [];
foreach ($announcements as $a) {
    if (!empty($a['is_pinned']) || in_array($a['category'] ?? '', ['darurat', 'penting'], true)) {
        $urgent_announcements[] = $a;
    }
}

// -------------------------------------------------------------
// 3. QUERY AGENDA KEGIATAN MENDATANG
// -------------------------------------------------------------
$upcoming_events = withPublicCache('public_info_events', function() use ($pdo) {
    $stmt_ev = $pdo->prepare("
        SELECT * FROM calendar_events 
        WHERE event_date >= CURRENT_DATE() 
        ORDER BY event_date ASC 
        LIMIT 6
    ");
    $stmt_ev->execute();
    return $stmt_ev->fetchAll(PDO::FETCH_ASSOC);
}, []);

// -------------------------------------------------------------
// 4. QUERY BERITA & LIPUTAN SEKOLAH TERKINI (Terintegrasi)
// -------------------------------------------------------------
$stat_total_news = 0;
$public_news_list = [];
try {
    $stat_total_news = (int)$pdo->query("SELECT COUNT(*) FROM news WHERE status = 'published'")->fetchColumn();
    $stmt_news_pub = $pdo->prepare("
        SELECT n.*, u.name as author_name, u.role as author_role
        FROM news n
        JOIN users u ON n.author_id = u.id
        WHERE n.status = 'published'
        ORDER BY n.is_featured DESC, n.published_at DESC
        LIMIT 4
    ");
    $stmt_news_pub->execute();
    $public_news_list = $stmt_news_pub->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars(__t('info.meta_title')) ?> - <?= htmlspecialchars($school_info['school_name'] ?? 'Manajemen-PHP') ?></title>
    <meta name="description" content="<?= htmlspecialchars(__tf('info.meta_desc', ['school' => $school_info['school_name'] ?? __t('home.school_fallback')])) ?>">

    <!-- Tailwind CSS v4 Browser CDN -->
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .font-mono { font-family: 'JetBrains Mono', monospace; }
        .glass-card {
            background: rgba(15, 23, 42, 0.75);
            backdrop-filter: blur(16px);
            border: 1px solid rgba(255, 255, 255, 0.08);
        }
        .announcement-body img {
            max-width: 100%;
            height: auto;
            border-radius: 0.75rem;
            margin: 0.5rem 0;
        }
    </style>
</head>

<body class="min-h-screen bg-slate-950 text-slate-100 antialiased selection:bg-sky-500 selection:text-white flex flex-col justify-between">

    <?php
    $nav_active = 'informasi';
    require_once __DIR__ . '/includes/navbar.php';
    ?>

    <!-- ================= MAIN CONTENT ================= -->
    <main class="flex-1">

        <!-- HERO HEADER WITH STATS -->
        <section class="relative overflow-hidden border-b border-white/10 bg-gradient-to-b from-sky-950/30 via-slate-950 to-slate-950 py-12 md:py-16">
            <!-- Background Glows -->
            <div class="absolute -top-32 -left-32 h-96 w-96 rounded-full bg-sky-600/15 blur-3xl pointer-events-none"></div>
            <div class="absolute top-1/2 -right-32 h-96 w-96 rounded-full bg-indigo-600/15 blur-3xl pointer-events-none"></div>

            <div class="mx-auto max-w-7xl px-4 sm:px-6 relative z-10">
                <div class="flex flex-col md:flex-row md:items-end justify-between gap-6">
                    <div>
                        <div class="inline-flex items-center gap-2 rounded-full border border-sky-400/30 bg-sky-400/10 px-3.5 py-1 text-xs text-sky-300 font-semibold mb-3">
                            <i class="fa-solid fa-newspaper text-sky-400"></i>
                            <span><?= htmlspecialchars(__t('info.hero_badge')) ?></span>
                        </div>
                        <h1 class="text-3xl sm:text-5xl font-extrabold text-white tracking-tight leading-tight">
                            <?= htmlspecialchars(__t('info.hero_title')) ?>
                        </h1>
                        <p class="mt-3 text-sm sm:text-base text-slate-400 max-w-2xl">
                            <?= htmlspecialchars(__tf('info.hero_desc', ['school' => $school_info['school_name'] ?? __t('home.school_fallback')])) ?>
                        </p>

                        <!-- Tombol Buka Mode TV Digital Signage -->
                        <div class="mt-4 flex flex-wrap items-center gap-3">
                            <a href="pengumuman.php" target="_blank"
                               class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-sky-600 to-indigo-600 hover:from-sky-500 hover:to-indigo-500 px-4 py-2 text-xs font-bold text-white shadow-lg shadow-sky-500/25 transition">
                                <i class="fa-solid fa-tv"></i>
                                <span><?= htmlspecialchars(__t('info.tv_mode')) ?></span>
                            </a>
                        </div>
                    </div>

                    <!-- Ringkasan Statistik -->
                    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 shrink-0">
                        <div class="glass-card rounded-2xl p-3.5 text-center min-w-[90px]">
                            <p class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('info.stat_announcements')) ?></p>
                            <p class="text-xl font-extrabold text-sky-400 mt-0.5"><?= $stat_total_announcements ?></p>
                        </div>
                        <div class="glass-card rounded-2xl p-3.5 text-center min-w-[90px]">
                            <p class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('info.stat_news')) ?></p>
                            <p class="text-xl font-extrabold text-blue-400 mt-0.5"><?= $stat_total_news ?></p>
                        </div>
                        <div class="glass-card rounded-2xl p-3.5 text-center min-w-[90px]">
                            <p class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('info.stat_urgent')) ?></p>
                            <p class="text-xl font-extrabold text-amber-400 mt-0.5"><?= $stat_urgent_count ?></p>
                        </div>
                        <div class="glass-card rounded-2xl p-3.5 text-center min-w-[90px]">
                            <p class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('info.stat_events')) ?></p>
                            <p class="text-xl font-extrabold text-emerald-400 mt-0.5"><?= $stat_events_count ?></p>
                        </div>
                        <div class="glass-card rounded-2xl p-3.5 text-center min-w-[90px]">
                            <p class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('info.stat_attachments')) ?></p>
                            <p class="text-xl font-extrabold text-indigo-400 mt-0.5"><?= $stat_attachment_count ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- CONTAINER KONTEN UTAMA -->
        <div class="mx-auto max-w-7xl px-4 sm:px-6 py-10">

            <!-- BANNER HIGHLIGHT PENGUMUMAN PENTING / DARURAT JIKA ADA -->
            <?php if (!empty($urgent_announcements)): ?>
                <?php $top_urgent = $urgent_announcements[0]; ?>
                <div class="mb-10 rounded-3xl border border-rose-500/40 bg-gradient-to-r from-rose-950/60 via-slate-900/90 to-amber-950/40 p-5 sm:p-6 shadow-2xl relative overflow-hidden">
                    <div class="absolute -right-12 -top-12 h-40 w-40 rounded-full bg-rose-500/10 blur-2xl pointer-events-none"></div>

                    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 relative z-10">
                        <div class="flex items-start gap-3.5">
                            <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-400 border border-rose-500/30 text-xl">
                                <i class="fa-solid fa-triangle-exclamation animate-bounce"></i>
                            </span>
                            <div>
                                <div class="flex flex-wrap items-center gap-2 mb-1">
                                    <span class="rounded-full bg-rose-500 px-2.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-white">
                                        <?= htmlspecialchars(__t('info.urgent_badge')) ?>
                                    </span>
                                    <span class="text-[11px] text-slate-400">
                                        <i class="fa-regular fa-clock mr-1"></i><?= htmlspecialchars(formatI18nDate($top_urgent['created_at'], 'medium')) ?>, <?= date('H:i', strtotime($top_urgent['created_at'])) ?> WIB
                                    </span>
                                </div>
                                <h2 class="text-base sm:text-lg font-bold text-white hover:text-rose-200 transition cursor-pointer" onclick="openAnnouncementModal(<?= htmlspecialchars(json_encode($top_urgent)) ?>)">
                                    <?= htmlspecialchars($top_urgent['title']) ?>
                                </h2>
                                <p class="text-xs sm:text-sm text-slate-300 mt-1 line-clamp-2">
                                    <?= htmlspecialchars(mb_strimwidth(strip_tags($top_urgent['content']), 0, 180, '...')) ?>
                                </p>
                            </div>
                        </div>

                        <button type="button" onclick="openAnnouncementModal(<?= htmlspecialchars(json_encode($top_urgent)) ?>)"
                                class="shrink-0 rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-rose-600/30 transition flex items-center gap-1.5 cursor-pointer">
                            <span><?= htmlspecialchars(__t('home.read_full')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </button>
                    </div>
                </div>
            <?php endif; ?>

            <!-- TOOLBAR FILTER & PENCARIAN -->
            <div class="glass-card rounded-2xl p-4 sm:p-5 mb-8">
                <div class="flex flex-col lg:flex-row gap-4 items-center justify-between">
                    
                    <!-- Search Input -->
                    <div class="relative w-full lg:w-96">
                        <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-500 text-xs"></i>
                        <input type="text" id="annSearchInput" onkeyup="filterAnnouncements()" placeholder="<?= htmlspecialchars(__t('info.search_placeholder')) ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-900/90 pl-9 pr-3.5 py-2.5 text-xs sm:text-sm text-white placeholder:text-slate-500 focus:border-sky-500 focus:outline-none transition">
                    </div>

                    <!-- Category Pills -->
                    <div class="flex items-center gap-1.5 overflow-x-auto w-full lg:w-auto pb-1 lg:pb-0 scrollbar-none" id="catFilterButtons">
                        <button type="button" onclick="setCategoryFilter('all', this)"
                                class="cat-pill active-cat px-3 py-1.5 rounded-xl text-xs font-bold transition whitespace-nowrap bg-sky-600 text-white shadow-md shadow-sky-600/20 cursor-pointer">
                            <?= htmlspecialchars(__t('info.all_categories')) ?>
                        </button>
                        <button type="button" onclick="setCategoryFilter('darurat', this)"
                                class="cat-pill px-3 py-1.5 rounded-xl text-xs font-semibold transition whitespace-nowrap bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white cursor-pointer">
                            <i class="fa-solid fa-triangle-exclamation text-rose-400 mr-1"></i> <?= htmlspecialchars(__t('announcement.category.darurat')) ?>
                        </button>
                        <button type="button" onclick="setCategoryFilter('penting', this)"
                                class="cat-pill px-3 py-1.5 rounded-xl text-xs font-semibold transition whitespace-nowrap bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white cursor-pointer">
                            <i class="fa-solid fa-circle-exclamation text-amber-400 mr-1"></i> <?= htmlspecialchars(__t('announcement.category.penting')) ?>
                        </button>
                        <button type="button" onclick="setCategoryFilter('akademik', this)"
                                class="cat-pill px-3 py-1.5 rounded-xl text-xs font-semibold transition whitespace-nowrap bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white cursor-pointer">
                            <i class="fa-solid fa-book-open text-sky-400 mr-1"></i> <?= htmlspecialchars(__t('announcement.category.akademik')) ?>
                        </button>
                        <button type="button" onclick="setCategoryFilter('kegiatan', this)"
                                class="cat-pill px-3 py-1.5 rounded-xl text-xs font-semibold transition whitespace-nowrap bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white cursor-pointer">
                            <i class="fa-solid fa-calendar-day text-emerald-400 mr-1"></i> <?= htmlspecialchars(__t('announcement.category.kegiatan')) ?>
                        </button>
                        <button type="button" onclick="setCategoryFilter('umum', this)"
                                class="cat-pill px-3 py-1.5 rounded-xl text-xs font-semibold transition whitespace-nowrap bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white cursor-pointer">
                            <i class="fa-solid fa-info-circle text-purple-400 mr-1"></i> <?= htmlspecialchars(__t('announcement.category.umum')) ?>
                        </button>
                    </div>

                    <!-- Target Audiens Filter Dropdown -->
                    <div class="w-full lg:w-48 shrink-0">
                        <select id="targetFilterSelect" onchange="filterAnnouncements()"
                                class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs font-medium text-slate-200 focus:border-sky-500 focus:outline-none transition">
                            <option value="all"><?= htmlspecialchars(__t('info.target_all')) ?></option>
                            <?php foreach (['semua', 'siswa', 'orang_tua', 'guru', 'staf'] as $tgt_option): ?>
                                <option value="<?= $tgt_option ?>"><?= htmlspecialchars(__t('announcement.target.' . $tgt_option)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                </div>
            </div>

            <!-- GRID UTAMA: LIST PENGUMUMAN & SIDEBAR AGENDA -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">

                <!-- LIST KARTU PENGUMUMAN (8 Kolom) -->
                <div class="lg:col-span-8">

                    <?php if (empty($announcements)): ?>
                        <div class="glass-card rounded-3xl p-16 text-center">
                            <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-white/5 text-slate-400 text-3xl mb-4">
                                <i class="fa-solid fa-inbox"></i>
                            </div>
                            <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('info.empty_title')) ?></h3>
                            <p class="text-xs text-slate-400 mt-1 max-w-sm mx-auto">
                                <?= htmlspecialchars(__t('info.empty_desc')) ?>
                            </p>
                        </div>
                    <?php else: ?>

                        <div id="announcementsList" class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            <?php foreach ($announcements as $ann): 
                                $cat = $ann['category'] ?? 'umum';
                                $target = $ann['target_role'] ?? 'semua';
                                
                                $cat_colors = [
                                    'darurat'  => 'bg-rose-500/15 text-rose-300 border-rose-500/30',
                                    'penting'  => 'bg-amber-500/15 text-amber-300 border-amber-500/30',
                                    'akademik' => 'bg-sky-500/15 text-sky-300 border-sky-500/30',
                                    'kegiatan' => 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
                                    'umum'     => 'bg-purple-500/15 text-purple-300 border-purple-500/30',
                                ];
                                $cat_badge_color = $cat_colors[$cat] ?? $cat_colors['umum'];

                                $target_label = __t('announcement.target.' . $target, __t('announcement.category.umum'));
                            ?>
                                <article class="announcement-item glass-card rounded-3xl p-6 hover:border-sky-500/40 hover:bg-slate-900/95 transition duration-300 flex flex-col justify-between group relative"
                                         data-category="<?= htmlspecialchars($cat) ?>"
                                         data-target="<?= htmlspecialchars($target) ?>"
                                         data-title="<?= htmlspecialchars(strtolower($ann['title'])) ?>"
                                         data-content="<?= htmlspecialchars(strtolower(strip_tags($ann['content']))) ?>">

                                    <div>
                                        <!-- Header Badges -->
                                        <div class="flex items-center justify-between gap-2 mb-3.5">
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span class="rounded-lg border px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider <?= $cat_badge_color ?>">
                                                    <?= htmlspecialchars(__t('announcement.category.' . $cat, ucfirst($cat))) ?>
                                                </span>
                                                <span class="rounded-lg bg-white/5 border border-white/10 px-2 py-0.5 text-[10px] text-slate-300">
                                                    <?= htmlspecialchars($target_label) ?>
                                                </span>
                                            </div>

                                            <?php if (!empty($ann['is_pinned'])): ?>
                                                <span class="inline-flex items-center gap-1 text-[11px] font-bold text-amber-400 bg-amber-500/10 px-2 py-0.5 rounded-lg border border-amber-500/20" title="<?= htmlspecialchars(__t('home.pinned_title')) ?>">
                                                    <i class="fa-solid fa-thumbtack text-amber-400 text-xs"></i>
                                                    <span>Pin</span>
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Title -->
                                        <h3 class="text-base font-bold text-white group-hover:text-sky-300 transition line-clamp-2 leading-snug cursor-pointer"
                                            onclick="openAnnouncementModal(<?= htmlspecialchars(json_encode($ann)) ?>)">
                                            <?= htmlspecialchars($ann['title']) ?>
                                        </h3>

                                        <!-- Body Snippet -->
                                        <p class="mt-2.5 text-xs text-slate-400 line-clamp-3 leading-relaxed">
                                            <?= htmlspecialchars(mb_strimwidth(strip_tags($ann['content']), 0, 160, '...')) ?>
                                        </p>
                                    </div>

                                    <!-- Footer Meta & Read Action -->
                                    <div class="mt-5 pt-3.5 border-t border-white/5 flex items-center justify-between gap-2">
                                        <div class="text-[11px] text-slate-400 flex items-center gap-2.5">
                                            <span><i class="fa-regular fa-calendar mr-1"></i><?= htmlspecialchars(formatI18nDate($ann['created_at'], 'medium')) ?></span>
                                            <?php if (!empty($ann['attachment_url'])): ?>
                                                <span class="text-sky-400 font-semibold inline-flex items-center gap-1 text-[11px]" title="<?= htmlspecialchars(__t('info.attachment_title')) ?>">
                                                    <i class="fa-solid fa-paperclip"></i> <?= htmlspecialchars(__t('info.attachment')) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                        <button type="button" onclick="openAnnouncementModal(<?= htmlspecialchars(json_encode($ann)) ?>)"
                                                class="rounded-xl bg-white/5 group-hover:bg-sky-600/20 border border-white/10 group-hover:border-sky-500/30 px-3 py-1.5 text-xs font-bold text-sky-400 transition inline-flex items-center gap-1 cursor-pointer">
                                            <span><?= htmlspecialchars(__t('common.read')) ?></span>
                                            <i class="fa-solid fa-arrow-right text-[10px] group-hover:translate-x-0.5 transition"></i>
                                        </button>
                                    </div>

                                </article>
                            <?php endforeach; ?>
                        </div>

                        <!-- State Jika Filter Tidak Menemukan Hasil -->
                        <div id="noAnnouncementsMatch" class="hidden glass-card rounded-3xl p-12 text-center">
                            <i class="fa-solid fa-magnifying-glass text-3xl text-slate-500 mb-3"></i>
                            <h4 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('home.no_match_title')) ?></h4>
                            <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('info.no_match_desc')) ?></p>
                            <button type="button" onclick="resetFilters()" class="mt-4 rounded-xl bg-sky-600 hover:bg-sky-500 px-4 py-2 text-xs font-semibold text-white transition">
                                <?= htmlspecialchars(__t('info.reset_filter')) ?>
                            </button>
                        </div>

                    <?php endif; ?>

                </div>

                <!-- SIDEBAR AGENDA & PUSAT INFORMASI (4 Kolom) -->
                <div class="lg:col-span-4 space-y-6">

                    <!-- WIDGET AGENDA MENDATANG (KALENDER AKADEMIK) -->
                    <div class="glass-card rounded-3xl p-6 shadow-xl border border-white/10">
                        <div class="flex items-center justify-between border-b border-white/10 pb-3.5 mb-4">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400 text-sm">
                                    <i class="fa-solid fa-calendar-days"></i>
                                </span>
                                <div>
                                    <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('home.agenda_title')) ?></h3>
                                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('info.agenda_sub')) ?></p>
                                </div>
                            </div>
                            <span class="rounded-full bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-400">
                                <?= htmlspecialchars(__t('info.realtime')) ?>
                            </span>
                        </div>

                        <?php if (empty($upcoming_events)): ?>
                            <p class="text-xs text-slate-400 italic text-center py-4"><?= htmlspecialchars(__t('info.agenda_empty')) ?></p>
                        <?php else: ?>
                            <div class="space-y-3">
                                <?php foreach ($upcoming_events as $ev): ?>
                                    <div class="flex items-start gap-3 rounded-2xl bg-slate-900/60 border border-white/5 p-3.5 hover:border-emerald-500/30 transition">
                                        <div class="flex flex-col items-center justify-center rounded-xl bg-emerald-600/15 border border-emerald-500/30 px-3 py-1.5 text-center shrink-0">
                                            <span class="text-[10px] font-bold uppercase text-emerald-400"><?= htmlspecialchars(mb_substr(i18nMonthNames()[(int) date('n', strtotime($ev['event_date']))], 0, 3)) ?></span>
                                            <span class="text-base font-extrabold text-white leading-none"><?= date('d', strtotime($ev['event_date'])) ?></span>
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <h4 class="text-xs font-bold text-slate-100 truncate"><?= htmlspecialchars($ev['title']) ?></h4>
                                            <?php if (!empty($ev['description'])): ?>
                                                <p class="text-[11px] text-slate-400 line-clamp-1 mt-0.5"><?= htmlspecialchars($ev['description']) ?></p>
                                            <?php endif; ?>
                                            <span class="inline-block mt-1 text-[10px] text-emerald-400 font-semibold">
                                                <i class="fa-regular fa-clock mr-1 text-[9px]"></i><?= htmlspecialchars(formatI18nDate($ev['event_date'], 'medium')) ?>
                                            </span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- WIDGET LAYANAN TATA USAHA & HOTLINE -->
                    <div class="glass-card rounded-3xl p-6 shadow-xl border border-white/10">
                        <div class="flex items-center gap-2.5 border-b border-white/10 pb-3.5 mb-4">
                            <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-sky-500/20 text-sky-400 text-sm">
                                <i class="fa-solid fa-headset"></i>
                            </span>
                            <div>
                                <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('info.hotline_title')) ?></h3>
                                <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('info.hotline_sub')) ?></p>
                            </div>
                        </div>

                        <div class="space-y-3.5 text-xs text-slate-300">
                            <div class="flex items-start gap-2.5">
                                <i class="fa-regular fa-clock text-slate-500 mt-0.5"></i>
                                <div>
                                    <p class="font-semibold text-white"><?= htmlspecialchars(__t('info.service_hours')) ?></p>
                                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('info.service_hours_value')) ?></p>
                                </div>
                            </div>

                            <?php if (!empty($school_info['school_phone'])): ?>
                            <div class="flex items-start gap-2.5">
                                <i class="fa-solid fa-phone text-slate-500 mt-0.5"></i>
                                <div>
                                    <p class="font-semibold text-white"><?= htmlspecialchars(__t('home.service_phone')) ?></p>
                                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars($school_info['school_phone']) ?></p>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if (!empty($school_info['school_email'])): ?>
                            <div class="flex items-start gap-2.5">
                                <i class="fa-solid fa-envelope text-slate-500 mt-0.5"></i>
                                <div>
                                    <p class="font-semibold text-white"><?= htmlspecialchars(__t('info.email_entity')) ?></p>
                                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars($school_info['school_email']) ?></p>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Tombol Masuk Portal -->
                        <div class="mt-5 pt-4 border-t border-white/10">
                            <p class="text-[11px] text-slate-400 mb-3"><?= htmlspecialchars(__t('info.portal_prompt')) ?></p>
                            <a href="auth/login.php" class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-sky-600 hover:bg-sky-500 py-2.5 text-xs font-bold text-white shadow-lg shadow-sky-600/20 transition">
                                <i class="fa-solid fa-right-to-bracket text-xs"></i>
                                <span><?= htmlspecialchars(__t('info.portal_login')) ?></span>
                            </a>
                        </div>
                    </div>

                    <!-- WIDGET SHORTCUT PERPUSTAKAAN & PPDB -->
                    <div class="glass-card rounded-3xl p-6 shadow-xl border border-white/10 space-y-3">
                        <a href="perpustakaan.php" class="block rounded-2xl bg-slate-900/80 border border-indigo-500/20 p-3.5 hover:border-indigo-500/40 hover:bg-slate-900 transition group">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-600/20 text-indigo-400 group-hover:scale-105 transition">
                                        <i class="fa-solid fa-book-open-reader"></i>
                                    </div>
                                    <div>
                                        <p class="text-xs font-semibold text-white group-hover:text-indigo-300 transition"><?= htmlspecialchars(__t('pub.library')) ?></p>
                                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('info.shortcut_library_sub')) ?></p>
                                    </div>
                                </div>
                                <span class="text-xs text-indigo-400 font-bold group-hover:translate-x-1 transition"><?= htmlspecialchars(__t('common.open')) ?> →</span>
                            </div>
                        </a>

                        <a href="ppdb/ppdb.php" class="block rounded-2xl bg-slate-900/80 border border-emerald-500/20 p-3.5 hover:border-emerald-500/40 hover:bg-slate-900 transition group">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-600/20 text-emerald-400 group-hover:scale-105 transition">
                                        <i class="fa-solid fa-graduation-cap"></i>
                                    </div>
                                    <div>
                                        <p class="text-xs font-semibold text-white group-hover:text-emerald-300 transition"><?= htmlspecialchars(__t('pub.ppdb')) ?></p>
                                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('info.shortcut_ppdb_sub')) ?></p>
                                    </div>
                                </div>
                                <span class="text-xs text-emerald-400 font-bold group-hover:translate-x-1 transition"><?= htmlspecialchars(__t('common.register')) ?> →</span>
                            </div>
                        </a>

                        <a href="berita.php" class="block rounded-2xl bg-slate-900/80 border border-sky-500/20 p-3.5 hover:border-sky-500/40 hover:bg-slate-900 transition group">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-sky-600/20 text-sky-400 group-hover:scale-105 transition">
                                        <i class="fa-solid fa-newspaper"></i>
                                    </div>
                                    <div>
                                        <p class="text-xs font-semibold text-white group-hover:text-sky-300 transition"><?= htmlspecialchars(__t('info.shortcut_news')) ?></p>
                                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('info.shortcut_news_sub')) ?></p>
                                    </div>
                                </div>
                                <span class="text-xs text-sky-400 font-bold group-hover:translate-x-1 transition"><?= htmlspecialchars(__t('common.open')) ?> →</span>
                            </div>
                        </a>
                    </div>

                </div>

            </div>

            <!-- SEKSI TERINTEGRASI: BERITA & LIPUTAN SEKOLAH TERKINI -->
            <?php if (!empty($public_news_list)): ?>
                <div class="mt-14 pt-10 border-t border-white/10 space-y-6">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold uppercase bg-blue-500/10 text-blue-400 border border-blue-500/20 mb-2">
                                <i class="fa-solid fa-newspaper text-xs"></i> <?= htmlspecialchars(__t('info.news_badge')) ?>
                            </span>
                            <h2 class="text-2xl font-extrabold text-white"><?= htmlspecialchars(__t('info.news_title')) ?></h2>
                            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                                <?= htmlspecialchars(__t('info.news_desc')) ?>
                            </p>
                        </div>
                        <a href="berita.php" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-semibold text-white shadow-md shadow-blue-600/20 transition self-start sm:self-auto">
                            <span><?= htmlspecialchars(__t('info.news_open')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
                        <?php foreach ($public_news_list as $n): ?>
                            <?php 
                                $n_cat = NEWS_CATEGORIES[$n['category']] ?? ['label' => ucfirst($n['category']), 'badge' => 'border-slate-500/30 bg-slate-500/10 text-slate-300'];
                                $n_thumb = !empty($n['thumbnail']) ? htmlspecialchars(resolveAssetUrl($n['thumbnail']), ENT_QUOTES, 'UTF-8') : null;
                            ?>
                            <a href="berita.php?id=<?= $n['id'] ?>" class="glass-card rounded-2xl overflow-hidden hover:border-sky-500/40 hover:bg-slate-900/95 transition duration-300 flex flex-col justify-between group shadow-lg">
                                <div>
                                    <div class="h-32 w-full bg-slate-950 relative overflow-hidden">
                                        <?php if ($n_thumb): ?>
                                            <img src="<?= $n_thumb ?>" alt="<?= htmlspecialchars($n['title']) ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                                        <?php else: ?>
                                            <div class="w-full h-full bg-slate-900 flex items-center justify-center text-slate-700">
                                                <i class="fa-solid fa-newspaper text-3xl"></i>
                                            </div>
                                        <?php endif; ?>
                                        <div class="absolute top-2 left-2">
                                            <span class="px-2 py-0.5 rounded-full text-[9px] font-bold uppercase backdrop-blur-md border <?= $n_cat['badge'] ?>">
                                                <?= htmlspecialchars(__t('news.category.' . $n['category'], $n_cat['label'])) ?>
                                            </span>
                                        </div>
                                    </div>
                                    <div class="p-4 space-y-1.5">
                                        <h3 class="text-xs sm:text-sm font-bold text-white line-clamp-2 group-hover:text-sky-400 transition leading-snug">
                                            <?= htmlspecialchars($n['title']) ?>
                                        </h3>
                                        <p class="text-[11px] text-slate-400 line-clamp-2 leading-relaxed">
                                            <?= htmlspecialchars($n['excerpt'] ?: strip_tags($n['content'])) ?>
                                        </p>
                                    </div>
                                </div>
                                <div class="p-4 pt-0 border-t border-white/5 flex items-center justify-between text-[10px] text-slate-400 mt-2">
                                    <span><?= htmlspecialchars(formatI18nDate($n['published_at'] ?? $n['created_at'], 'medium')) ?></span>
                                    <span class="text-sky-400 font-bold group-hover:underline"><?= htmlspecialchars(__t('common.read_more')) ?> →</span>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

        </div>

    </main>

    <!-- ================= MODAL DETAIL PENGUMUMAN ================= -->
    <div id="announcementModal" class="fixed inset-0 z-50 hidden bg-black/85 backdrop-blur-md flex items-center justify-center p-4 overflow-y-auto">
        <div class="relative w-full max-w-2xl rounded-3xl border border-white/15 bg-slate-900 p-6 sm:p-8 shadow-2xl text-slate-100 my-8">
            
            <!-- Modal Header -->
            <div class="flex items-start justify-between gap-4 border-b border-white/10 pb-4 mb-5">
                <div>
                    <div class="flex items-center gap-2 flex-wrap mb-2">
                        <span id="modalCategoryBadge" class="rounded-lg border px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider">
                            <?= htmlspecialchars(__t('home.modal_category')) ?>
                        </span>
                        <span id="modalTargetBadge" class="rounded-lg bg-white/5 border border-white/10 px-2.5 py-0.5 text-[10px] text-slate-300">
                            <?= htmlspecialchars(__t('common.all')) ?>
                        </span>
                        <span id="modalPinnedBadge" class="hidden rounded-lg bg-amber-500/15 border border-amber-500/30 px-2 py-0.5 text-[10px] font-bold text-amber-300">
                            <i class="fa-solid fa-thumbtack mr-1"></i> <?= htmlspecialchars(__t('home.pinned')) ?>
                        </span>
                    </div>
                    <h3 id="modalTitle" class="text-lg sm:text-xl font-extrabold text-white leading-snug">
                        <?= htmlspecialchars(__t('home.modal_title_placeholder')) ?>
                    </h3>
                </div>

                <button type="button" onclick="closeAnnouncementModal()" class="rounded-xl p-1.5 text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>

            <!-- Meta Author & Date -->
            <div class="flex items-center gap-4 text-xs text-slate-400 mb-5 pb-3 border-b border-white/5">
                <div class="flex items-center gap-1.5">
                    <i class="fa-regular fa-calendar text-slate-500"></i>
                    <span id="modalDate"><?= htmlspecialchars(__t('home.modal_date')) ?></span>
                </div>
                <div class="flex items-center gap-1.5">
                    <i class="fa-regular fa-user text-slate-500"></i>
                    <span id="modalAuthor"><?= htmlspecialchars(__t('home.modal_author')) ?></span>
                </div>
            </div>

            <!-- Content Body -->
            <div id="modalContent" class="announcement-body text-xs sm:text-sm text-slate-200 leading-relaxed whitespace-pre-line space-y-3 max-h-[50vh] overflow-y-auto pr-2 scrollbar-thin">
                <?= htmlspecialchars(__t('home.modal_content')) ?>
            </div>

            <!-- Lampiran File (Jika Ada) -->
            <div id="modalAttachmentSection" class="hidden mt-6 pt-4 border-t border-white/10">
                <p class="text-xs font-semibold text-slate-300 mb-2 flex items-center gap-1.5">
                    <i class="fa-solid fa-paperclip text-sky-400"></i>
                    <span><?= htmlspecialchars(__t('home.modal_attachment')) ?></span>
                </p>
                <a id="modalAttachmentLink" href="#" target="_blank" download
                   class="inline-flex items-center gap-2 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 px-4 py-2 text-xs font-semibold text-sky-300 transition">
                    <i class="fa-solid fa-file-arrow-down"></i>
                    <span id="modalAttachmentName"><?= htmlspecialchars(__t('home.modal_download')) ?></span>
                </a>
            </div>

            <!-- Modal Footer -->
            <div class="mt-6 pt-4 border-t border-white/10 flex items-center justify-between gap-3">
                <button type="button" onclick="window.print()" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('info.modal_print')) ?>
                </button>
                <button type="button" onclick="closeAnnouncementModal()" class="rounded-xl bg-sky-600 hover:bg-sky-500 px-5 py-2 text-xs font-bold text-white transition cursor-pointer">
                    <?= htmlspecialchars(__t('common.close')) ?>
                </button>
            </div>

        </div>
    </div>

    <?php
    require_once __DIR__ . '/includes/footer.php';
    ?>

    <!-- JAVASCRIPT FILTER & MODAL -->
    <script>
        // Label i18n untuk teks yang dibentuk lewat JavaScript
        const i18nInfo = <?= i18nJs([
            'announcement' => 'home.modal_title_placeholder',
            'admin' => 'home.modal_author',
            'download' => 'common.download',
        ]) ?>;
        const i18nCategories = <?= json_encode(array_combine(
            ['darurat', 'penting', 'akademik', 'kegiatan', 'umum'],
            array_map(fn ($c) => __t('announcement.category.' . $c), ['darurat', 'penting', 'akademik', 'kegiatan', 'umum'])
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const i18nTargets = <?= json_encode(array_combine(
            ['semua', 'siswa', 'orang_tua', 'guru', 'staf'],
            array_map(fn ($r) => __t('announcement.target.' . $r), ['semua', 'siswa', 'orang_tua', 'guru', 'staf'])
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const i18nLocale = <?= json_encode(getCurrentLang() === 'en' ? 'en-US' : 'id-ID') ?>;

        let currentCategory = 'all';

        function setCategoryFilter(category, button) {
            currentCategory = category;

            const pills = document.querySelectorAll('.cat-pill');
            pills.forEach(p => {
                p.classList.remove('bg-sky-600', 'text-white', 'shadow-md', 'shadow-sky-600/20');
                p.classList.add('bg-white/5', 'text-slate-300');
            });

            button.classList.remove('bg-white/5', 'text-slate-300');
            button.classList.add('bg-sky-600', 'text-white', 'shadow-md', 'shadow-sky-600/20');

            filterAnnouncements();
        }

        function filterAnnouncements() {
            const query = (document.getElementById('annSearchInput')?.value || '').toLowerCase().trim();
            const targetFilter = document.getElementById('targetFilterSelect')?.value || 'all';
            const items = document.querySelectorAll('.announcement-item');
            let visibleCount = 0;

            items.forEach(item => {
                const itemCat = item.getAttribute('data-category') || 'umum';
                const itemTarget = item.getAttribute('data-target') || 'semua';
                const itemTitle = item.getAttribute('data-title') || '';
                const itemContent = item.getAttribute('data-content') || '';

                const matchesCat = (currentCategory === 'all') || (itemCat === currentCategory);
                const matchesTarget = (targetFilter === 'all') || (itemTarget === targetFilter);
                const matchesSearch = !query || itemTitle.includes(query) || itemContent.includes(query);

                if (matchesCat && matchesTarget && matchesSearch) {
                    item.style.display = 'flex';
                    visibleCount++;
                } else {
                    item.style.display = 'none';
                }
            });

            const noMatchElem = document.getElementById('noAnnouncementsMatch');
            if (noMatchElem) {
                noMatchElem.style.display = (visibleCount === 0) ? 'block' : 'none';
            }
        }

        function resetFilters() {
            const searchInput = document.getElementById('annSearchInput');
            if (searchInput) searchInput.value = '';

            const targetSelect = document.getElementById('targetFilterSelect');
            if (targetSelect) targetSelect.value = 'all';

            const firstPill = document.querySelector('.cat-pill');
            if (firstPill) setCategoryFilter('all', firstPill);
        }

        function openAnnouncementModal(data) {
            if (!data) return;

            document.getElementById('modalTitle').textContent = data.title || i18nInfo.announcement;

            const cat = data.category || 'umum';
            const catBadge = document.getElementById('modalCategoryBadge');
            catBadge.textContent = (i18nCategories[cat] || cat).toUpperCase();
            
            catBadge.className = 'rounded-lg border px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ';
            if (cat === 'darurat') catBadge.className += 'bg-rose-500/20 text-rose-300 border-rose-500/40';
            else if (cat === 'penting') catBadge.className += 'bg-amber-500/20 text-amber-300 border-amber-500/40';
            else if (cat === 'akademik') catBadge.className += 'bg-sky-500/20 text-sky-300 border-sky-500/40';
            else if (cat === 'kegiatan') catBadge.className += 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40';
            else catBadge.className += 'bg-purple-500/20 text-purple-300 border-purple-500/40';

            document.getElementById('modalTargetBadge').textContent = i18nTargets[data.target_role] || i18nCategories.umum;

            const pinnedBadge = document.getElementById('modalPinnedBadge');
            if (data.is_pinned && data.is_pinned != '0') {
                pinnedBadge.classList.remove('hidden');
            } else {
                pinnedBadge.classList.add('hidden');
            }

            if (data.created_at) {
                const d = new Date(data.created_at);
                document.getElementById('modalDate').textContent = d.toLocaleDateString(i18nLocale, {
                    day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit'
                }) + ' WIB';
            } else {
                document.getElementById('modalDate').textContent = '-';
            }
            document.getElementById('modalAuthor').textContent = data.author_name || i18nInfo.admin;

            const escapeModalHtml = (str) => String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
            document.getElementById('modalContent').innerHTML = escapeModalHtml(data.content || '').replace(/\n/g, '<br>');

            const attSection = document.getElementById('modalAttachmentSection');
            const attLink = document.getElementById('modalAttachmentLink');
            const attName = document.getElementById('modalAttachmentName');

            if (data.attachment_url) {
                attSection.classList.remove('hidden');
                const rawAtt = String(data.attachment_url).trim();
                const normalizedAtt = rawAtt.replace(/^(\.\.\/|\.\/)+/, '');
                attLink.href = /^(https?:\/\/|\/|uploads\/)/i.test(normalizedAtt)
                    ? normalizedAtt
                    : ('uploads/announcements/' + normalizedAtt);
                attName.textContent = i18nInfo.download + ' ' + data.attachment_url;
            } else {
                attSection.classList.add('hidden');
            }

            document.getElementById('announcementModal').classList.remove('hidden');
            document.body.style.overflow = 'hidden';
        }

        function closeAnnouncementModal() {
            document.getElementById('announcementModal').classList.add('hidden');
            document.body.style.overflow = 'auto';
        }

        document.getElementById('announcementModal')?.addEventListener('click', function(e) {
            if (e.target === this) {
                closeAnnouncementModal();
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeAnnouncementModal();
            }
        });
    </script>

</body>
</html>
