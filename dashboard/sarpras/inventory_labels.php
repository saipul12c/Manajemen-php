<?php
/**
 * Cetak Label QR Code & Barcode Stiker Inventaris Sarpras
 * Fasilitas Tata Usaha & Bagian Sarana Prasarana Sekolah
 * Manajemen-PHP
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator']);

$page_title = __t('sarpras.inventory_labels.title', 'Cetak Label QR Code Aset Sarpras');
$school_info = getSchoolSettings($pdo);

// Filter & Pencarian
$category_filter = trim($_GET['category'] ?? '');
$room_filter     = trim($_GET['room'] ?? '');
$search_q        = trim($_GET['q'] ?? '');
$preselected_id  = isset($_GET['item_id']) ? (int)$_GET['item_id'] : 0;

$sql_where = [];
$sql_params = [];

if ($preselected_id > 0) {
    $sql_where[] = "id = ?";
    $sql_params[] = $preselected_id;
} else {
    if (!empty($category_filter)) {
        $sql_where[] = "category = ?";
        $sql_params[] = $category_filter;
    }
    if (!empty($room_filter)) {
        $sql_where[] = "room_location = ?";
        $sql_params[] = $room_filter;
    }
    if (!empty($search_q)) {
        $sql_where[] = "(item_name LIKE ? OR item_code LIKE ? OR notes LIKE ?)";
        $q_like = "%$search_q%";
        $sql_params = array_merge($sql_params, [$q_like, $q_like, $q_like]);
    }
}

$where_clause = !empty($sql_where) ? "WHERE " . implode(" AND ", $sql_where) : "";

$stmt = $pdo->prepare("SELECT * FROM inventory_items $where_clause ORDER BY room_location ASC, item_code ASC");
$stmt->execute($sql_params);
$items = $stmt->fetchAll();

// Ambil daftar filter unik
$categories = $pdo->query("SELECT DISTINCT category FROM inventory_items WHERE category IS NOT NULL AND category != '' ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);
$rooms = $pdo->query("SELECT DISTINCT room_location FROM inventory_items WHERE room_location IS NOT NULL AND room_location != '' ORDER BY room_location ASC")->fetchAll(PDO::FETCH_COLUMN);

include __DIR__ . "/../includes/header.php";
?>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>

<style>
@media print {
    body * {
        visibility: hidden;
    }
    #printArea, #printArea * {
        visibility: visible;
    }
    #printArea {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
        margin: 0;
        padding: 5mm;
        background: white !important;
        color: black !important;
    }
    .no-print {
        display: none !important;
    }
    .page-break {
        page-break-after: always;
    }
}

/* Stiker Label Frame */
.asset-label {
    border: 1.5px solid #0f172a;
    border-radius: 8px;
    background: #ffffff;
    color: #0f172a;
    page-break-inside: avoid;
    box-shadow: 0 1px 3px rgba(0,0,0,0.1);
}
</style>

<div class="space-y-6">

    <!-- Header Section (Disembunyikan saat cetak) -->
    <div class="no-print flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-slate-900/60 p-6 rounded-3xl border border-white/10 backdrop-blur-xl">
        <div>
            <div class="inline-flex items-center gap-2 rounded-full border border-purple-500/20 bg-purple-500/10 px-3 py-1 text-xs font-semibold text-purple-400 mb-2">
                <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('sarpras.inventory_labels.badge', 'Manajemen Aset Fisik')) ?>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white"><?= htmlspecialchars(__t('sarpras.inventory_labels.heading', 'Cetak Label QR Code Stiker Aset')) ?></h1>
            <p class="text-sm text-slate-400 mt-1"><?= htmlspecialchars(__t('sarpras.inventory_labels.subtitle', 'Cetak stiker identifikasi barang inventaris sekolah dengan QR Code untuk ditempel di fisik barang.')) ?></p>
        </div>

        <div class="flex items-center gap-3">
            <a href="inventory.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-2">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('sarpras.inventory_labels.back', 'Kembali ke Inventaris')) ?>
            </a>
            <button type="button" onclick="window.print()" 
                    class="rounded-xl bg-purple-600 hover:bg-purple-500 px-5 py-2.5 text-xs sm:text-sm font-bold text-white shadow-lg shadow-purple-600/25 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('sarpras.inventory_labels.print', 'Cetak Label (Print)')) ?>
            </button>
        </div>
    </div>

    <!-- Filter & Toolbar (No Print) -->
    <div class="no-print rounded-3xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur shadow-xl">
        <form method="GET" action="inventory_labels.php" class="flex flex-wrap items-center gap-3">
            <div class="flex-1 min-w-[200px]">
                <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" 
                       placeholder="<?= htmlspecialchars(__t('sarpras.inventory_labels.search_placeholder', 'Cari kode inventaris, nama barang...'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-purple-500 focus:outline-none">
            </div>

            <div class="w-full sm:w-auto">
                <select name="category" onchange="this.form.submit()" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-purple-500 focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('sarpras.inventory_labels.all_categories', 'Semua Kategori')) ?></option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat) ?>" <?= $category_filter === $cat ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="w-full sm:w-auto">
                <select name="room" onchange="this.form.submit()" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-purple-500 focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('sarpras.inventory_labels.all_rooms', 'Semua Ruangan')) ?></option>
                    <?php foreach ($rooms as $rm): ?>
                        <option value="<?= htmlspecialchars($rm) ?>" <?= $room_filter === $rm ? 'selected' : '' ?>>
                            <?= htmlspecialchars($rm) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 border border-white/10 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-filter"></i> <?= htmlspecialchars(__t('sarpras.inventory_labels.filter', 'Saring')) ?>
            </button>

            <?php if (!empty($search_q) || !empty($category_filter) || !empty($room_filter) || $preselected_id > 0): ?>
                <a href="inventory_labels.php" class="rounded-xl border border-rose-500/30 bg-rose-500/10 hover:bg-rose-500/20 px-3 py-2 text-xs font-semibold text-rose-300 transition">
                    <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('sarpras.inventory_labels.reset', 'Reset')) ?>
                </a>
            <?php endif; ?>

            <div class="ml-auto text-xs text-slate-400">
                <?= htmlspecialchars(__t('sarpras.inventory_labels.total_ready', 'Total Siap Cetak')) ?>: <strong class="text-white"><?= count($items) ?></strong> <?= htmlspecialchars(__t('sarpras.inventory_labels.label_unit', 'label')) ?>
            </div>
        </form>
    </div>

    <!-- AREA CETAK LABEL STIKER (Print Area) -->
    <div id="printArea">
        <?php if (empty($items)): ?>
            <div class="p-12 text-center text-slate-400 bg-slate-900/40 rounded-3xl border border-white/5">
                <i class="fa-solid fa-boxes-stacked text-3xl mb-3 text-slate-600"></i>
                <p class="text-sm font-semibold text-white"><?= htmlspecialchars(__t('sarpras.inventory_labels.empty_title', 'Tidak ada barang inventaris yang sesuai dengan filter.')) ?></p>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('sarpras.inventory_labels.empty_hint', 'Silakan sesuaikan kriteria pencarian atau ruangan.')) ?></p>
            </div>
        <?php else: ?>
            <!-- Grid Stiker Label: 3 Kolom di Layar Lebar & Kertas A4 -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5 print:grid-cols-3 print:gap-3">
                <?php foreach ($items as $item): 
                    $qr_payload = json_encode([
                        'code'  => $item['item_code'],
                        'name'  => $item['item_name'],
                        'room'  => $item['room_location'],
                        'fund'  => $item['funding_source'] ?? 'BOS'
                    ], JSON_UNESCAPED_SLASHES);
                ?>
                    <div class="asset-label p-3 flex flex-col justify-between relative overflow-hidden bg-white text-slate-900">
                        <!-- Header Label -->
                        <div class="flex items-center gap-2 border-b border-slate-900 pb-1.5 mb-2">
                            <div class="h-6 w-6 rounded bg-slate-900 text-white flex items-center justify-center text-[10px] shrink-0 font-bold">
                                <i class="fa-solid fa-school"></i>
                            </div>
                            <div class="truncate flex-1">
                                <h4 class="text-[9px] font-black uppercase tracking-wider text-slate-900 truncate">
                                    <?= htmlspecialchars($school_info['school_name']) ?>
                                </h4>
                                <p class="text-[8px] text-slate-600 uppercase font-semibold"><?= htmlspecialchars(__t('sarpras.inventory_labels.unit_label', 'TATA USAHA & SARPRAS')) ?></p>
                            </div>
                        </div>

                        <!-- Konten Utama: Data Barang & QR Code -->
                        <div class="flex items-center gap-2.5">
                            <!-- Container QR Code -->
                            <div class="shrink-0 flex flex-col items-center">
                                <div id="qr_<?= $item['id'] ?>" class="h-16 w-16 p-1 border border-slate-300 rounded bg-white flex items-center justify-center"></div>
                                <span class="text-[7px] text-slate-500 font-mono tracking-tighter mt-0.5"><?= htmlspecialchars(__t('sarpras.inventory_labels.scan_verify', 'SCAN VERIFIKASI')) ?></span>
                            </div>

                            <!-- Detail Aset -->
                            <div class="flex-1 min-w-0 font-sans">
                                <div class="font-mono text-[11px] font-black text-slate-950 tracking-tight bg-slate-100 px-1.5 py-0.5 rounded border border-slate-300 inline-block mb-1">
                                    <?= htmlspecialchars($item['item_code']) ?>
                                </div>
                                <h3 class="text-xs font-bold text-slate-900 truncate" title="<?= htmlspecialchars($item['item_name']) ?>">
                                    <?= htmlspecialchars($item['item_name']) ?>
                                </h3>
                                <p class="text-[9px] text-slate-700 truncate mt-0.5">
                                    <i class="fa-solid fa-door-open text-[8px] text-slate-500"></i> <?= htmlspecialchars($item['room_location']) ?>
                                </p>
                                <div class="flex items-center gap-1.5 mt-1 text-[8px] text-slate-600 font-medium">
                                    <span class="px-1 py-0.2 rounded bg-slate-200"><?= htmlspecialchars($item['category']) ?></span>
                                    <span>&bull;</span>
                                    <span><?= htmlspecialchars($item['funding_source'] ?: 'BOS') ?> <?= $item['purchase_year'] ? '('.$item['purchase_year'].')' : '' ?></span>
                                </div>
                            </div>
                        </div>

                        <!-- Footer Label -->
                        <div class="mt-2 pt-1 border-t border-dashed border-slate-300 flex items-center justify-between text-[7px] text-slate-500">
                            <span><?= htmlspecialchars(__t('sarpras.inventory_labels.condition', 'Kondisi')) ?>: <strong class="uppercase text-slate-800"><?= htmlspecialchars($item['condition_status']) ?></strong></span>
                            <span class="italic font-serif"><?= htmlspecialchars(__t('sarpras.inventory_labels.official_asset', 'Aset Resmi Sekolah')) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

</div>

<!-- Inisialisasi QR Code secara Otomatis -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    <?php foreach ($items as $item): 
        $qr_val = $item['item_code'];
    ?>
        try {
            new QRCode(document.getElementById("qr_<?= $item['id'] ?>"), {
                text: "<?= addslashes($qr_val) ?>",
                width: 58,
                height: 58,
                colorDark: "#000000",
                colorLight: "#ffffff",
                correctLevel: QRCode.CorrectLevel.M
            });
        } catch (e) {
            console.error("Gagal generate QR untuk ID <?= $item['id'] ?>:", e);
        }
    <?php endforeach; ?>
});
</script>

<?php include __DIR__ . "/../includes/footer.php"; ?>

