<?php
/**
 * Halaman FAQ Publik (Pusat Bantuan & Pertanyaan Umum)
 * Menyajikan tanya jawab interaktif, filter kategori, pencarian kilat,
 * serta integrasi langsung ke Live Chat Sentinel AI & formulir pengaduan.
 */
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';

$school_info = getSchoolSettings($pdo);
$school_name = $school_info['school_name'] ?? __t('common.school_service_center');

// Inisialisasi tabel jika belum ada
initFaqTables($pdo);

// Handle AJAX Request: Catat Feedback Voting (Helpful / Not Helpful)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'vote_faq') {
    header('Content-Type: application/json; charset=utf-8');
    if (!validateCsrfToken($_POST['csrf_token'] ?? '', false)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => __t('faq.invalid_token')]);
        exit;
    }
    if (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'faq_vote', 30, 60)) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => __t('faq.too_many_requests')]);
        exit;
    }
    $faqId = (int)($_POST['faq_id'] ?? 0);
    $vote  = (int)($_POST['vote'] ?? 0); // 1 = helpful, -1 = not helpful

    if ($faqId > 0 && ($vote === 1 || $vote === -1)) {
        $success = recordFaqVote($pdo, $faqId, $vote === 1);
        echo json_encode(['success' => $success]);
    } else {
        echo json_encode(['success' => false, 'message' => __t('faq.invalid_params')]);
    }
    exit;
}

// Handle AJAX Request: Catat Pembacaan (View Count)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'view_faq') {
    header('Content-Type: application/json; charset=utf-8');
    if (!validateCsrfToken($_POST['csrf_token'] ?? '', false)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => __t('faq.invalid_token')]);
        exit;
    }
    if (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'faq_view', 60, 60)) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => __t('faq.too_many_requests')]);
        exit;
    }
    $faqId = (int)($_POST['faq_id'] ?? 0);
    if ($faqId > 0) {
        incrementFaqView($pdo, $faqId);
    }
    echo json_encode(['success' => true]);
    exit;
}

$faq_csrf_token = generateCsrfToken(false);

// Parameter Filter & Pencarian
$selectedCategory = trim($_GET['category'] ?? '');
$searchQuery      = trim($_GET['q'] ?? '');

// Ambil Kategori & Data FAQ
$allCategories = getFaqCategories($pdo, true);
$faqs          = getAllFaqs($pdo, true, $selectedCategory !== '' ? $selectedCategory : null, $searchQuery !== '' ? $searchQuery : null);

// Hitung total FAQ aktif
$totalActiveFaqs = 0;
foreach ($allCategories as $c) {
    $totalActiveFaqs += (int)$c['total'];
}

$nav_active = 'faq';
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('faq.meta_title')) ?> - <?= htmlspecialchars($school_name) ?></title>
    <meta name="description" content="<?= htmlspecialchars(__tf('faq.meta_desc', ['school' => $school_name])) ?>">

    <!-- Tailwind CSS v4 Browser CDN -->
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    
    <!-- Font Awesome 6 Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">

    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Schema.org FAQPage JSON-LD for Search Engine Rich Snippets -->
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@type": "FAQPage",
      "mainEntity": [
        <?php 
        $jsonEntities = [];
        foreach (array_slice($faqs, 0, 15) as $f) {
            $jsonEntities[] = json_encode([
                "@type" => "Question",
                "name" => $f['question'],
                "acceptedAnswer" => [
                    "@type" => "Answer",
                    "text" => strip_tags(str_replace("\n", " ", $f['answer']))
                ]
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        echo implode(",\n        ", $jsonEntities);
        ?>
      ]
    }
    </script>

    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .glow-radial-teal {
            background: radial-gradient(circle at 50% 0%, rgba(20, 184, 166, 0.15) 0%, rgba(15, 23, 42, 0) 70%);
        }
        .glow-radial-blue {
            background: radial-gradient(circle at 50% 100%, rgba(59, 130, 246, 0.12) 0%, rgba(15, 23, 42, 0) 70%);
        }
        .faq-accordion-content {
            transition: max-height 0.3s cubic-bezier(0.4, 0, 0.2, 1), opacity 0.25s ease;
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased selection:bg-teal-600 selection:text-white flex flex-col justify-between">

    <!-- Global Navbar -->
    <?php require_once __DIR__ . '/includes/navbar.php'; ?>

    <main class="relative z-10 flex-grow">

        <!-- ================= HERO SECTION & LIVE SEARCH ================= -->
        <section class="relative overflow-hidden pt-16 pb-12 sm:pt-20 sm:pb-16 glow-radial-teal border-b border-white/[0.08]">
            <div class="pointer-events-none absolute -top-24 left-1/2 -translate-x-1/2 w-96 h-96 bg-teal-500/10 rounded-full blur-3xl"></div>
            
            <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8 text-center relative z-10">
                <!-- Pill Badge -->
                <div class="inline-flex items-center gap-2 rounded-full border border-teal-500/30 bg-teal-500/10 px-4 py-1.5 text-xs font-semibold text-teal-300 shadow-sm backdrop-blur-md mb-6">
                    <span class="flex h-2 w-2 rounded-full bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.8)]"></span>
                    <span><?= htmlspecialchars(__t('faq.hero_badge')) ?></span>
                </div>

                <h1 class="text-3xl sm:text-4xl md:text-5xl font-extrabold tracking-tight text-white leading-tight">
                    <?= htmlspecialchars(__t('faq.hero_title_before')) ?> <span class="bg-gradient-to-r from-teal-400 via-cyan-300 to-blue-400 bg-clip-text text-transparent"><?= htmlspecialchars(__t('faq.hero_title_highlight')) ?></span>
                </h1>
                <p class="mt-4 text-sm sm:text-base text-slate-400 max-w-2xl mx-auto leading-relaxed">
                    <?= htmlspecialchars(__tf('faq.hero_desc', ['school' => $school_name])) ?>
                </p>

                <!-- Search Input Bar -->
                <div class="mt-8 max-w-2xl mx-auto">
                    <div class="relative group">
                        <div class="absolute -inset-1 rounded-2xl bg-gradient-to-r from-teal-500/30 via-cyan-500/30 to-blue-500/30 blur-lg opacity-40 group-focus-within:opacity-80 transition duration-300"></div>
                        <div class="relative flex items-center rounded-2xl border border-white/15 bg-slate-900/90 shadow-2xl backdrop-blur-xl px-4 py-2">
                            <i class="fa-solid fa-magnifying-glass text-slate-400 text-base mr-3 group-focus-within:text-teal-400 transition-colors"></i>
                            <input type="text" 
                                   id="faqSearchInput" 
                                   value="<?= htmlspecialchars($searchQuery) ?>"
                                   placeholder="<?= htmlspecialchars(__t('faq.search_placeholder')) ?>" 
                                   autocomplete="off"
                                   class="w-full bg-transparent py-2.5 text-sm text-white placeholder-slate-500 focus:outline-none">
                            <button type="button" 
                                    id="btnClearFaqSearch" 
                                    onclick="clearFaqSearch()"
                                    class="<?= $searchQuery !== '' ? '' : 'hidden' ?> text-slate-500 hover:text-slate-300 p-1.5 transition">
                                <i class="fa-solid fa-xmark text-sm"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Quick Tags -->
                <div class="mt-4 flex flex-wrap items-center justify-center gap-2 text-xs text-slate-400">
                    <span class="text-slate-500"><?= htmlspecialchars(__t('faq.popular')) ?></span>
                    <button type="button" onclick="setQuickSearch('PPDB')" class="hover:text-teal-300 text-slate-300 bg-white/5 border border-white/10 px-2.5 py-0.5 rounded-lg transition cursor-pointer"><?= htmlspecialchars(__t('faq.tag_ppdb')) ?></button>
                    <button type="button" onclick="setQuickSearch('SPP')" class="hover:text-teal-300 text-slate-300 bg-white/5 border border-white/10 px-2.5 py-0.5 rounded-lg transition cursor-pointer"><?= htmlspecialchars(__t('faq.tag_spp')) ?></button>
                    <button type="button" onclick="setQuickSearch('Rapor')" class="hover:text-teal-300 text-slate-300 bg-white/5 border border-white/10 px-2.5 py-0.5 rounded-lg transition cursor-pointer"><?= htmlspecialchars(__t('faq.tag_report')) ?></button>
                    <button type="button" onclick="setQuickSearch('Password')" class="hover:text-teal-300 text-slate-300 bg-white/5 border border-white/10 px-2.5 py-0.5 rounded-lg transition cursor-pointer"><?= htmlspecialchars(__t('faq.tag_password')) ?></button>
                </div>
            </div>
        </section>

        <!-- ================= STATISTIK SINGKAT & KATEGORI ================= -->
        <section class="py-8 bg-slate-900/40 border-b border-white/[0.06]">
            <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                
                <!-- Category Filter Pills -->
                <div class="flex items-center gap-2 overflow-x-auto no-scrollbar pb-2 pt-1 justify-start sm:justify-center">
                    <!-- Semua Kategori -->
                    <button type="button" 
                            onclick="filterCategory('')" 
                            class="faq-cat-btn shrink-0 px-4 py-2 rounded-xl text-xs font-bold transition-all duration-200 cursor-pointer <?= $selectedCategory === '' ? 'bg-gradient-to-r from-teal-600 to-cyan-600 text-white shadow-lg shadow-teal-600/30 border border-teal-400/30' : 'bg-white/5 hover:bg-white/10 text-slate-300 border border-white/10' ?>"
                            data-cat="">
                        <i class="fa-solid fa-layer-group mr-1.5 text-xs"></i>
                        <span><?= htmlspecialchars(__t('faq.all_categories')) ?></span>
                        <span class="ml-1.5 px-1.5 py-0.5 rounded-full text-[10px] bg-white/15"><?= $totalActiveFaqs ?></span>
                    </button>

                    <?php foreach ($allCategories as $cat): ?>
                        <?php 
                        $catName = $cat['category'];
                        $isActive = ($selectedCategory === $catName);
                        $icon = 'fa-tag';
                        if (stripos($catName, 'PPDB') !== false) $icon = 'fa-graduation-cap';
                        elseif (stripos($catName, 'Keuangan') !== false || stripos($catName, 'SPP') !== false) $icon = 'fa-credit-card';
                        elseif (stripos($catName, 'Akademik') !== false || stripos($catName, 'Nilai') !== false) $icon = 'fa-book-open';
                        elseif (stripos($catName, 'Umum') !== false || stripos($catName, 'TU') !== false) $icon = 'fa-building-columns';
                        elseif (stripos($catName, 'Teknis') !== false || stripos($catName, 'Akun') !== false) $icon = 'fa-screwdriver-wrench';
                        ?>
                        <button type="button" 
                                onclick="filterCategory(<?= htmlspecialchars(json_encode($catName)) ?>)" 
                                class="faq-cat-btn shrink-0 px-4 py-2 rounded-xl text-xs font-bold transition-all duration-200 cursor-pointer <?= $isActive ? 'bg-gradient-to-r from-teal-600 to-cyan-600 text-white shadow-lg shadow-teal-600/30 border border-teal-400/30' : 'bg-white/5 hover:bg-white/10 text-slate-300 border border-white/10' ?>"
                                data-cat="<?= htmlspecialchars($catName) ?>">
                            <i class="fa-solid <?= $icon ?> mr-1.5 text-xs"></i>
                            <span><?= htmlspecialchars($catName) ?></span>
                            <span class="ml-1.5 px-1.5 py-0.5 rounded-full text-[10px] bg-white/15"><?= (int)$cat['total'] ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>

            </div>
        </section>

        <!-- ================= ACCORDION PERTANYAAN (LIST) ================= -->
        <section class="py-12 sm:py-16">
            <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
                
                <div class="flex items-center justify-between mb-6">
                    <div>
                        <h2 class="text-xl font-bold text-white flex items-center gap-2">
                            <span><?= htmlspecialchars(__t('faq.list_title')) ?></span>
                            <span id="faqResultCountBadge" class="text-xs font-semibold px-2 py-0.5 rounded-full bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                <?= htmlspecialchars(__tf('faq.list_count', ['count' => count($faqs)])) ?>
                            </span>
                        </h2>
                        <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('faq.list_hint')) ?></p>
                    </div>

                    <!-- Expand / Collapse All -->
                    <div class="flex items-center gap-2 text-xs">
                        <button type="button" onclick="toggleAllFaqs(true)" class="text-slate-400 hover:text-teal-300 transition cursor-pointer">
                            <i class="fa-solid fa-angles-down mr-1 text-[10px]"></i> <?= htmlspecialchars(__t('faq.expand_all')) ?>
                        </button>
                        <span class="text-slate-600">•</span>
                        <button type="button" onclick="toggleAllFaqs(false)" class="text-slate-400 hover:text-teal-300 transition cursor-pointer">
                            <i class="fa-solid fa-angles-up mr-1 text-[10px]"></i> <?= htmlspecialchars(__t('faq.collapse_all')) ?>
                        </button>
                    </div>
                </div>

                <!-- Container Accordion Item -->
                <div id="faqAccordionList" class="space-y-3.5">
                    <?php if (empty($faqs)): ?>
                        <div id="faqNoResults" class="rounded-2xl border border-white/10 bg-slate-900/60 p-12 text-center">
                            <div class="inline-flex h-14 w-14 items-center justify-center rounded-2xl bg-teal-500/10 text-teal-400 border border-teal-500/20 mb-3">
                                <i class="fa-solid fa-magnifying-glass text-2xl"></i>
                            </div>
                            <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('faq.empty_title')) ?></h3>
                            <p class="text-xs text-slate-400 mt-1 max-w-md mx-auto">
                                <?= htmlspecialchars(__t('faq.empty_desc')) ?>
                            </p>
                            <div class="mt-5 flex items-center justify-center gap-3">
                                <button type="button" onclick="clearFaqSearch()" class="px-4 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-xs font-semibold text-white transition cursor-pointer">
                                    <?= htmlspecialchars(__t('faq.reset_search')) ?>
                                </button>
                                <button type="button" onclick="if(window.openSchoolLiveChat) window.openSchoolLiveChat();" class="px-4 py-2 rounded-xl bg-teal-600 hover:bg-teal-500 text-xs font-bold text-white transition cursor-pointer shadow-lg shadow-teal-600/30">
                                    <i class="fa-solid fa-comments mr-1.5"></i> <?= htmlspecialchars(__t('faq.ask_ai')) ?>
                                </button>
                            </div>
                        </div>
                    <?php else: ?>
                        <?php foreach ($faqs as $index => $item): ?>
                            <?php
                            $itemId = (int)$item['id'];
                            $qText  = htmlspecialchars($item['question']);
                            $cat    = htmlspecialchars($item['category']);
                            $views  = (int)($item['views_count'] ?? 0);
                            $yes    = (int)($item['helpful_yes'] ?? 0);

                            // Format teks jawaban (mendukung bold **, list -, dan baris baru)
                            $rawAnswer = htmlspecialchars($item['answer']);
                            $formattedAnswer = preg_replace('/\*\*(.*?)\*\*/', '<strong class="text-white font-semibold">$1</strong>', $rawAnswer);
                            $formattedAnswer = nl2br($formattedAnswer);
                            ?>
                            <div class="faq-item rounded-2xl border border-white/10 bg-slate-900/70 shadow-md backdrop-blur-md transition-all duration-300 hover:border-teal-500/40 overflow-hidden" 
                                 id="faq_card_<?= $itemId ?>"
                                 data-id="<?= $itemId ?>"
                                 data-category="<?= strtolower($cat) ?>"
                                 data-search="<?= strtolower($qText . ' ' . strip_tags($rawAnswer) . ' ' . $cat) ?>">
                                
                                <!-- Header Button -->
                                <button type="button" 
                                        onclick="toggleFaqAccordion(<?= $itemId ?>)" 
                                        class="w-full flex items-center justify-between p-4 sm:p-5 text-left cursor-pointer transition select-none group"
                                        aria-expanded="false" 
                                        aria-controls="faq_body_<?= $itemId ?>">
                                    <div class="flex items-start gap-3 min-w-0 pr-2">
                                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-xl bg-teal-500/10 text-teal-400 border border-teal-500/20 text-xs group-hover:bg-teal-500/20 group-hover:border-teal-400/40 transition">
                                            <i class="fa-solid fa-question text-[11px]"></i>
                                        </span>
                                        <div>
                                            <span class="inline-block text-[10px] font-bold uppercase tracking-wider text-teal-400 mb-1">
                                                <?= $cat ?>
                                            </span>
                                            <h3 class="text-sm sm:text-base font-semibold text-white group-hover:text-teal-200 transition">
                                                <?= $qText ?>
                                            </h3>
                                        </div>
                                    </div>
                                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-white/5 text-slate-400 group-hover:text-white group-hover:bg-white/10 transition">
                                        <i class="faq-chevron-icon fa-solid fa-chevron-down text-xs transition-transform duration-300" id="faq_icon_<?= $itemId ?>"></i>
                                    </span>
                                </button>

                                <!-- Body Expandable -->
                                <div id="faq_body_<?= $itemId ?>" 
                                     class="faq-body hidden border-t border-white/[0.06] bg-slate-950/40 px-4 py-4 sm:px-6 sm:py-5 text-xs sm:text-sm text-slate-300 leading-relaxed">
                                    <div class="prose-slate max-w-none space-y-2">
                                        <?= $formattedAnswer ?>
                                    </div>

                                    <!-- Footer Interaktif: Apakah Membantu? -->
                                    <div class="mt-4 pt-3.5 border-t border-white/5 flex flex-wrap items-center justify-between gap-3 text-[11px] text-slate-400">
                                        <div class="flex items-center gap-2">
                                            <span><?= htmlspecialchars(__t('faq.helpful')) ?></span>
                                            <div id="vote_box_<?= $itemId ?>" class="inline-flex items-center gap-1">
                                                <button type="button" 
                                                        onclick="submitFaqVote(<?= $itemId ?>, 1)" 
                                                        class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-emerald-500/20 text-slate-300 hover:text-emerald-300 border border-white/10 hover:border-emerald-500/30 transition cursor-pointer flex items-center gap-1.5" 
                                                        title="<?= htmlspecialchars(__t('faq.helpful_yes_title')) ?>">
                                                    <i class="fa-regular fa-thumbs-up text-xs"></i>
                                                    <span><?= htmlspecialchars(__t('faq.yes')) ?></span>
                                                </button>
                                                <button type="button" 
                                                        onclick="submitFaqVote(<?= $itemId ?>, -1)" 
                                                        class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-rose-500/20 text-slate-300 hover:text-rose-300 border border-white/10 hover:border-rose-500/30 transition cursor-pointer flex items-center gap-1.5" 
                                                        title="<?= htmlspecialchars(__t('faq.not_helpful_title')) ?>">
                                                    <i class="fa-regular fa-thumbs-down text-xs"></i>
                                                    <span><?= htmlspecialchars(__t('faq.no')) ?></span>
                                                </button>
                                            </div>
                                        </div>

                                        <div class="flex items-center gap-3 text-[11px] text-slate-500">
                                            <span><i class="fa-solid fa-eye text-[10px] mr-1"></i> <span id="view_count_<?= $itemId ?>"><?= $views ?></span> <?= htmlspecialchars(__tf('faq.views', ['count' => ''])) ?></span>
                                            <button type="button" onclick="askQuestionInChat(<?= htmlspecialchars(json_encode($item['question'])) ?>)" class="text-teal-400 hover:underline flex items-center gap-1 cursor-pointer">
                                                <i class="fa-solid fa-headset text-[10px]"></i> <?= htmlspecialchars(__t('faq.ask_more')) ?>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Fallback Container if Client-Side Search Yields No Match -->
                <div id="faqClientNoResults" class="hidden rounded-2xl border border-white/10 bg-slate-900/60 p-12 text-center mt-4">
                    <div class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-500/10 text-amber-400 border border-amber-500/20 mb-3">
                        <i class="fa-solid fa-circle-question text-xl"></i>
                    </div>
                    <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('faq.client_no_match_title')) ?></h3>
                    <p class="text-xs text-slate-400 mt-1 max-w-md mx-auto">
                        <?= htmlspecialchars(__t('faq.client_no_match_desc')) ?>
                    </p>
                    <div class="mt-4">
                        <button type="button" onclick="clearFaqSearch()" class="px-4 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-xs font-semibold text-white transition cursor-pointer">
                            <?= htmlspecialchars(__t('faq.clear_filter')) ?>
                        </button>
                    </div>
                </div>

            </div>
        </section>

        <!-- ================= STILL HAVE QUESTIONS? CTA ================= -->
        <section class="py-12 sm:py-16 border-t border-white/[0.08] glow-radial-blue bg-slate-900/40">
            <div class="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                <div class="rounded-3xl border border-white/10 bg-gradient-to-br from-slate-900/90 via-slate-900/80 to-teal-950/40 p-8 sm:p-12 shadow-2xl backdrop-blur-xl relative overflow-hidden">
                    <div class="pointer-events-none absolute -bottom-16 -right-16 w-64 h-64 bg-teal-500/15 rounded-full blur-3xl"></div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-8 items-center relative z-10">
                        <div class="md:col-span-2 space-y-3">
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-bold bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                <i class="fa-solid fa-headset text-xs"></i> <?= htmlspecialchars(__t('faq.cta_badge')) ?>
                            </span>
                            <h2 class="text-2xl sm:text-3xl font-extrabold text-white">
                                <?= htmlspecialchars(__t('faq.cta_title')) ?>
                            </h2>
                            <p class="text-xs sm:text-sm text-slate-300 leading-relaxed max-w-xl">
                                <?= __tf('faq.cta_desc', ['ai' => '<strong>Sentinel AI</strong>']) ?>
                            </p>
                            <div class="pt-2 flex flex-wrap items-center gap-4 text-xs text-slate-400">
                                <span class="flex items-center gap-1.5"><i class="fa-solid fa-clock text-teal-400"></i> <?= htmlspecialchars(__t('faq.cta_fast')) ?></span>
                                <span class="flex items-center gap-1.5"><i class="fa-solid fa-shield-check text-emerald-400"></i> <?= htmlspecialchars(__t('faq.cta_accurate')) ?></span>
                                <span class="flex items-center gap-1.5"><i class="fa-solid fa-robot text-cyan-400"></i> <?= htmlspecialchars(__t('faq.cta_ai')) ?></span>
                            </div>
                        </div>

                        <div class="flex flex-col gap-3">
                            <button type="button" 
                                    onclick="if(window.openSchoolLiveChat) window.openSchoolLiveChat();"
                                    class="w-full flex items-center justify-center gap-2.5 rounded-xl bg-gradient-to-r from-teal-500 via-emerald-500 to-teal-600 hover:from-teal-400 hover:to-emerald-400 py-3.5 px-5 text-xs sm:text-sm font-bold text-white shadow-lg shadow-teal-500/30 transition-all duration-300 hover:scale-102 cursor-pointer">
                                <i class="fa-solid fa-comments text-base"></i>
                                <span><?= htmlspecialchars(__t('faq.cta_chat')) ?></span>
                            </button>

                            <a href="kontak.php" 
                               class="w-full flex items-center justify-center gap-2 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 hover:border-white/20 py-3 px-5 text-xs font-semibold text-slate-200 transition cursor-pointer">
                                <i class="fa-solid fa-envelope text-xs"></i>
                                <span><?= htmlspecialchars(__t('faq.cta_ticket')) ?></span>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main>

    <!-- Global Footer -->
    <?php require_once __DIR__ . '/includes/footer.php'; ?>

    <!-- ================= JAVASCRIPT LOGIKA FAQ ================= -->
    <script>
    // Label i18n untuk teks yang dibentuk lewat JavaScript
    const i18nFaq = <?= i18nJs([
        'count' => 'faq.list_count',
        'already_voted' => 'faq.js.already_voted',
        'thanks_yes' => 'faq.js.thanks_yes',
        'thanks_no' => 'faq.js.thanks_no',
        'chat_prefill' => 'faq.js.chat_prefill',
    ]) ?>;
    let activeCategory = <?= json_encode($selectedCategory) ?>;

    // 1. Toggle Accordion Single
    function toggleFaqAccordion(id) {
        const body = document.getElementById('faq_body_' + id);
        const icon = document.getElementById('faq_icon_' + id);
        if (!body) return;

        const isClosed = body.classList.contains('hidden');
        if (isClosed) {
            body.classList.remove('hidden');
            if (icon) icon.classList.add('rotate-180');
            
            // Catat view count ke server jika belum pernah dibuka di sesi ini
            const viewedKey = 'faq_viewed_' + id;
            if (!sessionStorage.getItem(viewedKey)) {
                sessionStorage.setItem(viewedKey, '1');
                fetch('faq.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'action=view_faq&faq_id=' + encodeURIComponent(id) + '&csrf_token=' + encodeURIComponent(<?= json_encode($faq_csrf_token) ?>)
                }).then(() => {
                    const cntSpan = document.getElementById('view_count_' + id);
                    if (cntSpan) cntSpan.textContent = parseInt(cntSpan.textContent || '0') + 1;
                }).catch(() => {});
            }
        } else {
            body.classList.add('hidden');
            if (icon) icon.classList.remove('rotate-180');
        }
    }

    // 2. Toggle All
    function toggleAllFaqs(expand) {
        const bodies = document.querySelectorAll('.faq-body');
        const icons = document.querySelectorAll('.faq-chevron-icon');
        bodies.forEach(b => {
            if (expand) b.classList.remove('hidden');
            else b.classList.add('hidden');
        });
        icons.forEach(ic => {
            if (expand) ic.classList.add('rotate-180');
            else ic.classList.remove('rotate-180');
        });
    }

    // 3. Filter Category
    function filterCategory(cat) {
        activeCategory = cat;
        // Update URL query tanpa refresh total
        const url = new URL(window.location.href);
        if (cat) url.searchParams.set('category', cat);
        else url.searchParams.delete('category');
        window.history.replaceState({}, '', url);

        // Update Button Active State
        document.querySelectorAll('.faq-cat-btn').forEach(btn => {
            const btnCat = btn.getAttribute('data-cat');
            if ((!cat && !btnCat) || (cat && btnCat === cat)) {
                btn.className = 'faq-cat-btn shrink-0 px-4 py-2 rounded-xl text-xs font-bold transition-all duration-200 cursor-pointer bg-gradient-to-r from-teal-600 to-cyan-600 text-white shadow-lg shadow-teal-600/30 border border-teal-400/30';
            } else {
                btn.className = 'faq-cat-btn shrink-0 px-4 py-2 rounded-xl text-xs font-bold transition-all duration-200 cursor-pointer bg-white/5 hover:bg-white/10 text-slate-300 border border-white/10';
            }
        });

        applyClientFilter();
    }

    // 4. Live Search Input
    const searchInput = document.getElementById('faqSearchInput');
    const clearBtn = document.getElementById('btnClearFaqSearch');

    if (searchInput) {
        searchInput.addEventListener('input', function() {
            if (clearBtn) {
                if (this.value.trim() !== '') clearBtn.classList.remove('hidden');
                else clearBtn.classList.add('hidden');
            }
            applyClientFilter();
        });
    }

    function clearFaqSearch() {
        if (searchInput) {
            searchInput.value = '';
            if (clearBtn) clearBtn.classList.add('hidden');
            applyClientFilter();
            searchInput.focus();
        }
    }

    function setQuickSearch(text) {
        if (searchInput) {
            searchInput.value = text;
            if (clearBtn) clearBtn.classList.remove('hidden');
            applyClientFilter();
            document.getElementById('faqAccordionList')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    // 5. Client Filter Engine (Kilat tanpa refresh)
    function applyClientFilter() {
        const query = (searchInput?.value || '').toLowerCase().trim();
        const items = document.querySelectorAll('.faq-item');
        let visibleCount = 0;

        items.forEach(card => {
            const itemCat = (card.getAttribute('data-category') || '').toLowerCase();
            const itemSearch = (card.getAttribute('data-search') || '').toLowerCase();

            const matchCat = (!activeCategory || itemCat === activeCategory.toLowerCase());
            const matchSearch = (!query || itemSearch.includes(query));

            if (matchCat && matchSearch) {
                card.classList.remove('hidden');
                visibleCount++;
            } else {
                card.classList.add('hidden');
            }
        });

        // Update badge
        const badge = document.getElementById('faqResultCountBadge');
        if (badge) badge.textContent = i18nFaq.count.replace(':count', visibleCount);

        // Tampilkan placeholder jika 0 match
        const noResBox = document.getElementById('faqClientNoResults');
        if (noResBox) {
            if (visibleCount === 0 && items.length > 0) noResBox.classList.remove('hidden');
            else noResBox.classList.add('hidden');
        }
    }

    // 6. Submit Helpful Vote (AJAX)
    async function submitFaqVote(id, vote) {
        const storageKey = 'faq_voted_' + id;
        if (localStorage.getItem(storageKey)) {
            alert(i18nFaq.already_voted);
            return;
        }

        const box = document.getElementById('vote_box_' + id);
        if (box) {
            box.innerHTML = (vote === 1) 
                ? '<span class="text-emerald-400 font-semibold text-xs"><i class="fa-solid fa-circle-check mr-1"></i> ' + i18nFaq.thanks_yes + '</span>'
                : '<span class="text-slate-400 font-semibold text-xs"><i class="fa-solid fa-comment-dots mr-1"></i> ' + i18nFaq.thanks_no + '</span>';
        }

        try {
            localStorage.setItem(storageKey, vote.toString());
            const formData = new FormData();
            formData.append('action', 'vote_faq');
            formData.append('faq_id', id);
            formData.append('vote', vote);
            formData.append('csrf_token', <?= json_encode($faq_csrf_token) ?>);

            await fetch('faq.php', {
                method: 'POST',
                body: formData
            });
        } catch (e) {}
    }

    // 7. Buka Obrolan Live Chat Langsung dengan Prefill Pertanyaan
    function askQuestionInChat(questionText) {
        if (window.openSchoolLiveChat) {
            window.openSchoolLiveChat();
            setTimeout(() => {
                const input = document.getElementById('liveChatInputMessage');
                if (input) {
                    input.value = i18nFaq.chat_prefill.replace(':question', questionText);
                    input.focus();
                }
            }, 300);
        }
    }
    </script>
</body>
</html>

