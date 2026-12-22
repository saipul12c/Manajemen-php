<?php
/**
 * Sub-Navigasi Terpadu Modul Perpustakaan Digital
 * Komponen tab navigasi seragam untuk seluruh fitur perpustakaan sekolah.
 */
declare(strict_types=1);

// Pastikan helper i18n tersedia meskipun komponen ini dipakai tanpa config/database.php.
if (!function_exists('__t')) {
    require_once __DIR__ . '/../../config/i18n.php';
}

$cur_file = basename($_SERVER['PHP_SELF']);
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_staff  = in_array($user_role, ['administrator', 'staf'], true);

$nav_items = [
    [
        'file' => 'books.php',
        'label' => __t('perpus.nav.books', 'Katalog & E-Book'),
        'icon'  => 'fa-solid fa-book-open-reader',
        'desc'  => __t('perpus.nav.books_desc', 'Daftar koleksi & modul'),
        'roles' => ['all'],
    ],
    [
        'file' => 'loans.php',
        'label' => __t('perpus.nav.loans', 'Sirkulasi Pinjaman'),
        'icon'  => 'fa-solid fa-arrows-rotate',
        'desc'  => __t('perpus.nav.loans_desc', 'Peminjaman & denda'),
        'roles' => ['all'],
    ],
    [
        'file' => 'reservations.php',
        'label' => __t('perpus.nav.reservations', 'Booking & Reservasi'),
        'icon'  => 'fa-solid fa-bookmark',
        'desc'  => __t('perpus.nav.reservations_desc', 'Antrean & pemesanan'),
        'roles' => ['all'],
    ],
    [
        'file' => 'scan.php',
        'label' => __t('perpus.nav.scan', 'Scan Cepat'),
        'icon'  => 'fa-solid fa-barcode',
        'desc'  => __t('perpus.nav.scan_desc', 'Kasir sirkulasi QR'),
        'roles' => ['staf', 'administrator'],
    ],
    [
        'file' => 'stock_opname.php',
        'label' => __t('perpus.nav.stock', 'Stock Opname'),
        'icon'  => 'fa-solid fa-boxes-stacked',
        'desc'  => __t('perpus.nav.stock_desc', 'Inventarisasi fisik'),
        'roles' => ['staf', 'administrator'],
    ],
    [
        'file' => 'member_card.php',
        'label' => __t('perpus.nav.member_card', 'Kartu Anggota'),
        'icon'  => 'fa-solid fa-id-card',
        'desc'  => __t('perpus.nav.member_card_desc', 'Kartu digital & QR'),
        'roles' => ['all'],
    ],
    [
        'file' => 'visitors.php',
        'label' => __t('perpus.nav.visitors', 'Buku Tamu'),
        'icon'  => 'fa-solid fa-clipboard-user',
        'desc'  => __t('perpus.nav.visitors_desc', 'Presensi pengunjung'),
        'roles' => ['all'],
    ],
    [
        'file' => 'print_labels.php',
        'label' => __t('perpus.nav.print_labels', 'Cetak Label'),
        'icon'  => 'fa-solid fa-tags',
        'desc'  => __t('perpus.nav.print_labels_desc', 'Barcode & nomor panggil'),
        'roles' => ['staf', 'administrator'],
    ],
    [
        'file' => 'clearance.php',
        'label' => __t('perpus.nav.clearance', 'Bebas Pustaka'),
        'icon'  => 'fa-solid fa-file-circle-check',
        'desc'  => __t('perpus.nav.clearance_desc', 'Surat bebas tanggungan'),
        'roles' => ['all'],
    ],
];
?>

<div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-2 backdrop-blur-xl shadow-xl">
    <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar scroll-smooth py-0.5 px-0.5">
        <?php foreach ($nav_items as $item): ?>
            <?php 
                $can_view = in_array('all', $item['roles'], true) || in_array($user_role, $item['roles'], true);
                if (!$can_view) continue;
                $is_active = ($cur_file === $item['file']);
            ?>
            <a href="<?= $item['file'] ?>" 
               class="group relative flex items-center gap-2.5 rounded-xl px-3.5 py-2 text-xs sm:text-sm font-semibold transition-all duration-200 whitespace-nowrap cursor-pointer <?= $is_active 
                    ? 'bg-gradient-to-r from-teal-500/20 to-blue-500/20 text-white border border-teal-500/40 shadow-md shadow-teal-500/10' 
                    : 'text-slate-400 hover:text-slate-200 hover:bg-white/5 border border-transparent' ?>">
                <div class="flex h-7 w-7 items-center justify-center rounded-lg <?= $is_active ? 'bg-teal-500 text-white shadow-sm shadow-teal-500/30' : 'bg-slate-800 text-slate-400 group-hover:text-teal-400 group-hover:bg-slate-800/80' ?> transition">
                    <i class="<?= $item['icon'] ?> text-xs"></i>
                </div>
                <div>
                    <div class="leading-tight"><?= $item['label'] ?></div>
                    <div class="text-[10px] font-normal <?= $is_active ? 'text-teal-300/80' : 'text-slate-500' ?> hidden sm:block"><?= $item['desc'] ?></div>
                </div>
                <?php if ($is_active): ?>
                    <span class="absolute -bottom-1 left-1/2 -translate-x-1/2 h-1 w-6 rounded-full bg-teal-400 sm:hidden"></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>

        <!-- Link Cepat ke Katalog Publik Terbuka (OPAC) -->
        <a href="../../perpustakaan.php" target="_blank" 
           class="ml-auto rounded-xl border border-teal-500/30 bg-teal-500/10 hover:bg-teal-500/20 px-3 py-1.5 text-xs font-semibold text-teal-300 transition flex items-center gap-1.5 whitespace-nowrap shadow-sm"
           title="<?= htmlspecialchars(__t('perpus.nav.opac_title', 'Buka Katalog Terbuka Online (Tanpa Login)'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fa-solid fa-globe text-teal-400"></i>
            <span><?= htmlspecialchars(__t('perpus.nav.opac', 'Katalog Publik (OPAC)')) ?></span>
            <i class="fa-solid fa-arrow-up-right-from-square text-[9px] text-teal-400/70"></i>
        </a>
    </div>
</div>
