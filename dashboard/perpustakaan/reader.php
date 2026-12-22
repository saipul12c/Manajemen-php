<?php
/**
 * In-Browser E-Book & Document Reader Perpustakaan Digital
 * Pembaca buku elektronik, modul pembelajaran, dan dokumen PDF bebas distraksi dengan kontrol zoom dan mode baca.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

$is_logged_in = isset($_SESSION['user_id']);
$user_id   = $is_logged_in ? (int)$_SESSION['user_id'] : 0;
$user_role = $_SESSION['user_role'] ?? 'tamu';
$page_title = __t('perpus.reader.page_title', 'Pembaca E-Book Digital');

$book_id = isset($_GET['book_id']) ? (int)$_GET['book_id'] : 0;

$back_url = $is_logged_in ? 'books.php' : '../../perpustakaan.php';

if ($book_id <= 0) {
    header("Location: " . $back_url);
    exit;
}

// Ambil data buku
$stmt = $pdo->prepare("SELECT * FROM library_books WHERE id = ?");
$stmt->execute([$book_id]);
$book = $stmt->fetch();

if (!$book) {
    header("Location: " . $back_url);
    exit;
}

// Log aktivitas baca digital (dengan rate limit untuk mencegah log flooding oleh tamu)
if ($is_logged_in) {
    logActivity($pdo, 'READ_EBOOK', "Membuka pembaca e-book untuk: {$book['title']} (ID #$book_id)");
} elseif (!function_exists('checkApiRateLimit') || checkApiRateLimit($pdo, 'reader_public_log', 20, 60)) {
    logActivity($pdo, 'READ_EBOOK_PUBLIC', "Pengunjung umum membaca e-book online: {$book['title']} (ID #$book_id)");
}

$raw_ebook_url = trim((string)($book['ebook_file'] ?? ''));
// Validasi skema URL e-book untuk mencegah javascript: atau data: XSS
if ($raw_ebook_url !== '' && preg_match('/^[a-z][a-z0-9+.-]*:/i', $raw_ebook_url) && !preg_match('/^https?:\/\//i', $raw_ebook_url)) {
    $ebook_url = '';
} else {
    $ebook_url = $raw_ebook_url;
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($book['title']) ?> - <?= htmlspecialchars(__t('perpus.reader.title_suffix', 'Pembaca E-Book')) ?></title>
    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        slate: { 950: '#020617' }
                    }
                }
            }
        }
    </script>
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Smooth transition for reader backgrounds */
        .reader-dark { background-color: #090d16; color: #e2e8f0; }
        .reader-sepia { background-color: #fbf0d9; color: #433422; }
        .reader-light { background-color: #ffffff; color: #0f172a; }
    </style>
</head>
<body id="readerBody" class="reader-dark flex flex-col h-screen overflow-hidden font-sans transition-colors duration-300">

    <!-- Top Navigation Toolbar -->
    <header class="flex items-center justify-between px-4 py-2.5 border-b border-white/10 bg-slate-900/90 backdrop-blur z-20 flex-shrink-0">
        <div class="flex items-center gap-3 min-w-0">
            <a href="<?= $back_url ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5" title="<?= htmlspecialchars(__t('perpus.reader.back_catalog_title', 'Kembali ke Katalog'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-left"></i> <span class="hidden sm:inline"><?= htmlspecialchars(__t('perpus.reader.catalog', 'Katalog')) ?></span>
            </a>
            <div class="min-w-0">
                <h1 class="text-xs sm:text-sm font-bold text-white truncate max-w-xs sm:max-w-md lg:max-w-xl">
                    <?= htmlspecialchars($book['title']) ?>
                </h1>
                <p class="text-[11px] text-slate-400 truncate">
                    <?= htmlspecialchars($book['author']) ?> <?= $book['publisher'] ? '• ' . htmlspecialchars($book['publisher']) : '' ?>
                </p>
            </div>
        </div>

        <!-- Reader Controls -->
        <div class="flex items-center gap-2 flex-shrink-0">
            <!-- Theme Mode Switcher -->
            <div class="hidden sm:flex items-center rounded-xl bg-slate-950 border border-white/10 p-0.5 text-xs">
                <button onclick="setTheme('dark')" class="px-2.5 py-1 rounded-lg text-slate-300 hover:text-white transition font-medium text-[11px]" title="<?= htmlspecialchars(__t('perpus.reader.theme_dark', 'Mode Gelap'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-moon"></i>
                </button>
                <button onclick="setTheme('sepia')" class="px-2.5 py-1 rounded-lg text-amber-500 hover:text-amber-400 transition font-medium text-[11px]" title="<?= htmlspecialchars(__t('perpus.reader.theme_sepia', 'Mode Sepia'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-sun"></i>
                </button>
                <button onclick="setTheme('light')" class="px-2.5 py-1 rounded-lg text-slate-400 hover:text-slate-200 transition font-medium text-[11px]" title="<?= htmlspecialchars(__t('perpus.reader.theme_light', 'Mode Terang'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-lightbulb"></i>
                </button>
            </div>

            <!-- External Link -->
            <?php if (!empty($ebook_url)): ?>
                <a href="<?= htmlspecialchars($ebook_url) ?>" target="_blank" 
                   class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5" title="<?= htmlspecialchars(__t('perpus.reader.open_new_tab_title', 'Buka File di Tab Baru'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-up-right-from-square"></i> <span class="hidden md:inline"><?= htmlspecialchars(__t('perpus.reader.new_tab', 'Tab Baru')) ?></span>
                </a>
            <?php endif; ?>

            <!-- Fullscreen Toggle -->
            <button onclick="toggleFullscreen()" 
                    class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5 cursor-pointer" title="<?= htmlspecialchars(__t('perpus.reader.fullscreen', 'Layar Penuh'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-expand"></i>
            </button>
        </div>
    </header>

    <!-- Main Reader Workspace -->
    <main class="flex-1 relative overflow-hidden flex items-center justify-center">
        <?php if (empty($ebook_url)): ?>
            <!-- Fallback jika file e-book belum diunggah -->
            <div class="max-w-md p-8 text-center rounded-3xl border border-white/10 bg-slate-900/60 backdrop-blur shadow-2xl space-y-4 m-4">
                <i class="fa-solid fa-file-pdf text-5xl text-rose-400 block mb-2"></i>
                <h2 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('perpus.reader.unavailable', 'File E-Book Belum Tersedia')) ?></h2>
                <p class="text-xs text-slate-400 leading-relaxed">
                    <?= htmlspecialchars(__t('perpus.reader.unavailable_pre', 'Dokumen digital untuk buku')) ?> <strong><?= htmlspecialchars($book['title']) ?></strong> <?= htmlspecialchars(__t('perpus.reader.unavailable_mid', 'belum ditautkan oleh petugas perpustakaan. Anda tetap dapat meminjam eksemplar fisik di rak:')) ?> <strong class="text-teal-300"><?= htmlspecialchars($book['shelf_location'] ?: __t('perpus.reader.default_shelf', 'Rak A-1')) ?></strong>.
                </p>
                <div class="pt-2 flex justify-center gap-3">
                    <a href="books.php" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2 text-xs font-bold text-white transition">
                        <?= htmlspecialchars(__t('perpus.reader.back_catalog', 'Kembali ke Katalog')) ?>
                    </a>
                    <a href="loans.php?book_id=<?= $book['id'] ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-200 transition">
                        <?= htmlspecialchars(__t('perpus.reader.borrow_physical', 'Pinjam Buku Fisik')) ?>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <!-- Embedded Responsive Reader Container -->
            <div class="w-full h-full p-2 sm:p-4">
                <div class="w-full h-full rounded-2xl overflow-hidden border border-white/10 bg-slate-950 shadow-2xl relative">
                    <iframe id="readerIframe" src="<?= htmlspecialchars($ebook_url) ?>" class="w-full h-full border-none" allow="fullscreen"></iframe>
                </div>
            </div>
        <?php endif; ?>
    </main>

    <script>
        function setTheme(theme) {
            const body = document.getElementById('readerBody');
            body.classList.remove('reader-dark', 'reader-sepia', 'reader-light');
            if (theme === 'sepia') {
                body.classList.add('reader-sepia');
            } else if (theme === 'light') {
                body.classList.add('reader-light');
            } else {
                body.classList.add('reader-dark');
            }
        }

        function toggleFullscreen() {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen().catch(err => console.error(err));
            } else {
                document.exitFullscreen().catch(err => console.error(err));
            }
        }
    </script>
</body>
</html>

