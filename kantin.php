<?php
/**
 * Katalog Kantin Sekolah (Publik)
 * Menampilkan seluruh produk yang dijual di kantin & koperasi sekolah:
 * foto, kategori, harga, dan ketersediaan stok. Dapat dicari dan difilter
 * per kategori tanpa perlu login. Transaksi pembelian tetap dilakukan
 * langsung di kantin (tunai atau dompet digital siswa).
 * Manajemen-PHP
 */
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/kantin_helper.php';

initKantinTables($pdo);

$school = getSchoolSettings($pdo);
$categories = kantinProductCategories();

$categoryLabels = [
    'makanan' => __t('kantin.common.category_makanan', 'Makanan'),
    'minuman' => __t('kantin.common.category_minuman', 'Minuman'),
    'atk' => __t('kantin.common.category_atk', 'ATK / Alat Tulis'),
    'seragam' => __t('kantin.common.category_seragam', 'Seragam'),
    'lainnya' => __t('kantin.common.category_lainnya', 'Lainnya'),
];
$categoryIcons = [
    'makanan' => 'fa-burger',
    'minuman' => 'fa-mug-hot',
    'atk' => 'fa-pen-ruler',
    'seragam' => 'fa-shirt',
    'lainnya' => 'fa-box-open',
];
$categoryLabel = static function (string $cat) use ($categoryLabels): string {
    return $categoryLabels[$cat] ?? ucfirst($cat);
};
$categoryIcon = static function (string $cat) use ($categoryIcons): string {
    return $categoryIcons[$cat] ?? 'fa-tag';
};

// -------------------------------------------------------------
// FILTER & PENCARIAN
// -------------------------------------------------------------
$search = trim((string)($_GET['q'] ?? ''));
$category = strtolower(trim((string)($_GET['category'] ?? '')));
if (!in_array($category, $categories, true)) {
    $category = '';
}

$where = ['is_active = 1'];
$params = [];
$searchableColumns = ['name'];
try {
    // Kolom SKU/supplier berasal dari upgrade skema; pastikan tersedia dulu.
    $pdo->query('SELECT sku, supplier FROM kantin_products LIMIT 1');
    $searchableColumns = ['name', 'sku', 'supplier'];
} catch (Throwable $e) {
    // Mode demo/instalasi lama: cukup cari berdasarkan nama.
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $searchParts = [];
    foreach ($searchableColumns as $column) {
        $searchParts[] = $column . ' LIKE ?';
        $params[] = $like;
    }
    $where[] = '(' . implode(' OR ', $searchParts) . ')';
}
if ($category !== '') {
    $where[] = 'category = ?';
    $params[] = $category;
}

$products = [];
try {
    $stmt = $pdo->prepare('SELECT * FROM kantin_products WHERE ' . implode(' AND ', $where) . ' ORDER BY name ASC');
    $stmt->execute($params);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Kantin catalog query failed: ' . $e->getMessage());
}

// Statistik katalog (seluruh produk aktif, bukan hanya hasil filter).
$stats = ['products' => 0, 'categories' => 0, 'ready' => 0];
try {
    $statRow = $pdo->query("SELECT COUNT(*) AS total,
            COUNT(DISTINCT category) AS cats,
            SUM(CASE WHEN stock > 0 THEN 1 ELSE 0 END) AS ready
        FROM kantin_products WHERE is_active = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    $stats = [
        'products' => (int)($statRow['total'] ?? 0),
        'categories' => (int)($statRow['cats'] ?? 0),
        'ready' => (int)($statRow['ready'] ?? 0),
    ];
} catch (Throwable $e) {
    error_log('Kantin catalog stats failed: ' . $e->getMessage());
}

// Kelompokkan produk per kategori sesuai urutan kategori resmi.
$grouped = [];
foreach ($products as $product) {
    $cat = in_array((string)$product['category'], $categories, true) ? (string)$product['category'] : 'lainnya';
    $grouped[$cat][] = $product;
}
$orderedGroups = [];
foreach ($categories as $cat) {
    if (!empty($grouped[$cat])) {
        $orderedGroups[$cat] = $grouped[$cat];
    }
}

$isLoggedIn = isset($_SESSION['user_id']);
$ctaHref = $isLoggedIn ? 'dashboard/kantin/index.php' : 'auth/login.php';
$ctaLabel = $isLoggedIn
    ? __t('kantin.public.dashboard_cta', 'Buka Dompet Kantin')
    : __t('kantin.public.login_cta', 'Masuk untuk cek saldo dompet');

$searchQuery = $search !== '' ? 'q=' . urlencode($search) : '';
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('kantin.public.title', 'Kantin Sekolah')) ?> - <?= htmlspecialchars($school['school_name'] ?? 'Sekolah') ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', sans-serif; }</style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased selection:bg-emerald-500 selection:text-white">
    <?php
    $base_path = '';
    $nav_active = 'kantin';
    require_once __DIR__ . '/includes/navbar.php';
    ?>

    <main class="mx-auto max-w-6xl space-y-6 px-4 py-8 sm:px-6 sm:py-12">
        <!-- ============================ HERO ============================ -->
        <div class="rounded-3xl border border-emerald-500/20 bg-gradient-to-br from-emerald-950/60 via-slate-900 to-slate-950 p-6 sm:p-8">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex items-center gap-3">
                    <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-500/20 text-emerald-300"><i class="fa-solid fa-utensils text-lg"></i></span>
                    <div>
                        <h1 class="text-xl font-extrabold text-white sm:text-2xl"><?= htmlspecialchars(__t('kantin.public.heading', 'Kantin & Koperasi Sekolah')) ?></h1>
                        <p class="text-xs text-slate-400"><?= htmlspecialchars(__tf('kantin.public.subtitle', ['school' => $school['school_name'] ?? 'sekolah'], 'Daftar produk yang dijual di kantin :school.')) ?></p>
                    </div>
                </div>
                <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-[10px] font-bold text-emerald-300">
                    <i class="fa-solid fa-lock-open text-[10px]"></i> <?= htmlspecialchars(__t('kantin.public.open_access', 'Terbuka untuk umum tanpa login')) ?>
                </span>
            </div>
            <p class="mt-4 max-w-3xl text-sm leading-relaxed text-slate-300">
                <?= htmlspecialchars(__t('kantin.public.intro', 'Lihat seluruh produk yang tersedia sebelum berbelanja. Pembelian dilakukan langsung di kantin; siswa dapat membayar tunai atau memakai saldo dompet digital.')) ?>
            </p>
            <div class="mt-5 grid gap-2 sm:grid-cols-3">
                <div class="rounded-2xl border border-white/10 bg-white/5 p-3 text-center">
                    <div class="text-xl font-black text-white"><?= $stats['products'] ?></div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('kantin.public.stat_products', 'Produk dijual')) ?></div>
                </div>
                <div class="rounded-2xl border border-white/10 bg-white/5 p-3 text-center">
                    <div class="text-xl font-black text-white"><?= $stats['categories'] ?></div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('kantin.public.stat_categories', 'Kategori')) ?></div>
                </div>
                <div class="rounded-2xl border border-white/10 bg-white/5 p-3 text-center">
                    <div class="text-xl font-black text-emerald-300"><?= $stats['ready'] ?></div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('kantin.public.stat_ready', 'Siap dibeli')) ?></div>
                </div>
            </div>
        </div>

        <!-- ============================ FILTER ============================ -->
        <section class="rounded-2xl border border-white/10 bg-slate-900/70 p-4 sm:p-5">
            <form method="GET" action="kantin.php" class="flex flex-col gap-2 sm:flex-row">
                <?php if ($category !== ''): ?>
                    <input type="hidden" name="category" value="<?= htmlspecialchars($category) ?>">
                <?php endif; ?>
                <div class="relative flex-1">
                    <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-xs text-slate-500"></i>
                    <input type="search" name="q" value="<?= htmlspecialchars($search) ?>"
                           placeholder="<?= htmlspecialchars(__t('kantin.public.search_placeholder', 'Cari nama produk atau SKU...')) ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 py-2.5 pl-9 pr-3 text-sm text-slate-100 placeholder-slate-500 focus:border-emerald-500 focus:outline-none">
                </div>
                <button type="submit" class="rounded-xl bg-emerald-600 px-5 py-2.5 text-sm font-bold text-white transition hover:bg-emerald-500">
                    <i class="fa-solid fa-magnifying-glass mr-1"></i> <?= htmlspecialchars(__t('kantin.public.search', 'Cari')) ?>
                </button>
            </form>

            <div class="mt-3 flex flex-wrap gap-2">
                <a href="kantin.php<?= $searchQuery !== '' ? '?' . $searchQuery : '' ?>"
                   class="rounded-full border px-3 py-1.5 text-xs font-semibold transition <?= $category === '' ? 'border-emerald-500/40 bg-emerald-500/20 text-emerald-200' : 'border-white/10 bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white' ?>">
                    <?= htmlspecialchars(__t('kantin.public.filter_all', 'Semua Kategori')) ?>
                </a>
                <?php foreach ($categories as $cat): ?>
                    <a href="kantin.php?category=<?= urlencode($cat) ?><?= $searchQuery !== '' ? '&' . $searchQuery : '' ?>"
                       class="rounded-full border px-3 py-1.5 text-xs font-semibold transition <?= $category === $cat ? 'border-emerald-500/40 bg-emerald-500/20 text-emerald-200' : 'border-white/10 bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white' ?>">
                        <i class="fa-solid <?= $categoryIcon($cat) ?> mr-1 text-[10px]"></i> <?= htmlspecialchars($categoryLabel($cat)) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- ============================ KATALOG ============================ -->
        <?php if (!$orderedGroups): ?>
            <div class="rounded-2xl border border-dashed border-white/15 bg-slate-900/40 p-10 text-center">
                <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-800 text-slate-400"><i class="fa-solid fa-basket-shopping text-lg"></i></span>
                <h2 class="mt-3 text-sm font-bold text-white"><?= htmlspecialchars(__t('kantin.public.empty_title', 'Belum ada produk yang cocok')) ?></h2>
                <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars(__t('kantin.public.empty_desc', 'Coba kata kunci lain atau pilih kategori yang berbeda.')) ?></p>
                <a href="kantin.php" class="mt-3 inline-block rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white transition hover:bg-emerald-500">
                    <?= htmlspecialchars(__t('kantin.public.reset_filter', 'Reset filter')) ?>
                </a>
            </div>
        <?php else: ?>
            <?php foreach ($orderedGroups as $cat => $items): ?>
                <section class="space-y-3">
                    <div class="flex items-center gap-2">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-300"><i class="fa-solid <?= $categoryIcon($cat) ?> text-xs"></i></span>
                        <h2 class="text-sm font-bold text-white"><?= htmlspecialchars($categoryLabel($cat)) ?></h2>
                        <span class="rounded-full bg-white/5 px-2 py-0.5 text-[10px] font-bold text-slate-400"><?= count($items) ?></span>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        <?php foreach ($items as $product): ?>
                            <?php
                            $stock = (int)($product['stock'] ?? 0);
                            $minStock = (int)($product['min_stock'] ?? 5);
                            $photo = !empty($product['photo_url']) ? resolveAssetUrl((string)$product['photo_url'], '') : '';
                            if ($stock <= 0) {
                                $stockLabel = __t('kantin.public.out_of_stock', 'Stok habis');
                                $stockClass = 'border-rose-500/30 bg-rose-500/15 text-rose-300';
                            } elseif ($stock <= $minStock) {
                                $stockLabel = __tf('kantin.public.low_stock_left', ['count' => $stock], 'Stok terbatas');
                                $stockClass = 'border-amber-500/30 bg-amber-500/15 text-amber-300';
                            } else {
                                $stockLabel = __t('kantin.public.available', 'Tersedia');
                                $stockClass = 'border-emerald-500/30 bg-emerald-500/15 text-emerald-300';
                            }
                            ?>
                            <article class="group overflow-hidden rounded-2xl border border-white/10 bg-slate-900/70 transition hover:border-emerald-500/40 hover:bg-slate-900">
                                <div class="relative h-36 overflow-hidden bg-gradient-to-br from-slate-800 via-slate-900 to-slate-950">
                                    <?php if ($photo !== ''): ?>
                                        <img src="<?= htmlspecialchars($photo) ?>" alt="<?= htmlspecialchars((string)$product['name']) ?>" loading="lazy"
                                             class="h-full w-full object-cover transition duration-300 group-hover:scale-105">
                                    <?php else: ?>
                                        <div class="flex h-full items-center justify-center">
                                            <i class="fa-solid <?= $categoryIcon($cat) ?> text-4xl text-white/15"></i>
                                        </div>
                                    <?php endif; ?>
                                    <span class="absolute left-3 top-3 rounded-full border border-white/10 bg-slate-950/80 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-slate-200 backdrop-blur">
                                        <?= htmlspecialchars($categoryLabel($cat)) ?>
                                    </span>
                                    <span class="absolute right-3 top-3 rounded-full border px-2.5 py-1 text-[10px] font-bold backdrop-blur <?= $stockClass ?>">
                                        <?= htmlspecialchars($stockLabel) ?>
                                    </span>
                                </div>
                                <div class="p-4">
                                    <h3 class="truncate text-sm font-bold text-white" title="<?= htmlspecialchars((string)$product['name']) ?>"><?= htmlspecialchars((string)$product['name']) ?></h3>
                                    <div class="mt-1 flex items-center justify-between gap-2">
                                        <span class="text-base font-extrabold text-emerald-400"><?= formatRupiah((float)$product['price']) ?></span>
                                        <?php if ($stock > $minStock): ?>
                                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('kantin.common.stock', 'Stok')) ?>: <?= $stock ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>

        <!-- ============================ CATATAN BELANJA ============================ -->
        <section class="grid gap-4 rounded-2xl border border-white/10 bg-slate-900/70 p-5 sm:grid-cols-[1fr_auto] sm:items-center sm:p-6">
            <div>
                <h2 class="text-sm font-bold text-white"><i class="fa-solid fa-circle-info mr-2 text-sky-400"></i><?= htmlspecialchars(__t('kantin.public.how_title', 'Cara berbelanja')) ?></h2>
                <p class="mt-1 max-w-2xl text-xs leading-relaxed text-slate-400">
                    <?= htmlspecialchars(__t('kantin.public.how_desc', 'Datang langsung ke kantin sekolah, pilih produk, lalu bayar di kasir dengan uang tunai atau saldo dompet digital siswa. Halaman ini hanya menampilkan katalog; transaksi dilakukan di kantin.')) ?>
                </p>
                <a href="mitra_kantin.php" class="mt-2 inline-block text-xs font-semibold text-amber-300 underline-offset-2 hover:underline">
                    <i class="fa-solid fa-store mr-1"></i> <?= htmlspecialchars(__t('kantin.public.partner_cta', 'Ingin menjadi mitra kantin?')) ?>
                </a>
            </div>
            <a href="<?= htmlspecialchars($ctaHref) ?>" class="inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 py-3 text-sm font-bold text-white transition hover:bg-emerald-500">
                <i class="fa-solid fa-wallet"></i> <?= htmlspecialchars($ctaLabel) ?>
            </a>
        </section>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
