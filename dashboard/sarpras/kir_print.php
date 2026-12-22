<?php
/**
 * Cetak Kartu Inventaris Ruangan (KIR / DIR) Resmi
 * Standar Pengelolaan Sarana dan Prasarana Sekolah - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
if (!in_array($_SESSION['user_role'] ?? 'siswa', ['staf', 'administrator', 'guru'], true)) {
    header("Location: ../index.php?error=unauthorized");
    exit;
}

$school_info = getSchoolSettings($pdo);

// Nama bulan Indonesia
$bulan_indo = i18nMonthNames();

function formatTglIndo(?string $date_str, array $bulan_indo): string {
    if (!$date_str || $date_str === '0000-00-00') return '-';
    $t = strtotime($date_str);
    if (!$t) return '-';
    return date('j', $t) . ' ' . ($bulan_indo[(int)date('n', $t)] ?? '') . ' ' . date('Y', $t);
}

$selected_room = trim($_GET['room'] ?? '');
if ($selected_room === '') {
    // Ambil ruangan pertama dari database jika kosong
    $stmt_r = $pdo->query("SELECT DISTINCT room_location FROM inventory_items WHERE room_location IS NOT NULL AND room_location != '' ORDER BY room_location ASC LIMIT 1");
    $selected_room = $stmt_r->fetchColumn() ?: 'Ruang Tata Usaha';
}

// Ambil seluruh barang di ruangan ini
$stmt_items = $pdo->prepare("
    SELECT * FROM inventory_items 
    WHERE room_location = ? 
    ORDER BY category ASC, item_name ASC
");
$stmt_items->execute([$selected_room]);
$items = $stmt_items->fetchAll();

// Hitung statistik ruangan
$total_qty = 0;
$good_qty = 0;
$damaged_lt_qty = 0;
$damaged_hv_qty = 0;
$total_value = 0;

foreach ($items as $it) {
    $q = (int)$it['quantity'];
    $total_qty += $q;
    if ($it['condition_status'] === 'baik') $good_qty += $q;
    elseif ($it['condition_status'] === 'rusak_ringan') $damaged_lt_qty += $q;
    elseif ($it['condition_status'] === 'rusak_berat') $damaged_hv_qty += $q;
    $total_value += ($q * (float)$it['purchase_cost']);
}

$page_title = "KIR - " . htmlspecialchars($selected_room) . " - " . htmlspecialchars($school_info['school_name']);
$today_formatted = formatTglIndo(date('Y-m-d'), $bulan_indo);
$room_code = "KIR/" . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $selected_room), 0, 6)) . "/" . date('Y');
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
        @media print {
            body { background: white !important; color: black !important; padding: 0 !important; margin: 0 !important; font-size: 10pt; }
            .no-print { display: none !important; }
            .print-paper { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: 100% !important; margin: 0 !important; }
            @page { size: A4 landscape; margin: 10mm 12mm 10mm 12mm; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col items-center p-4 sm:p-8 font-sans antialiased">

    <!-- Action Bar (No Print) -->
    <div class="no-print w-full max-w-5xl mb-6 flex items-center justify-between">
        <a href="inventory.php?room=<?= urlencode($selected_room) ?>" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('sarpras.kir_print.back', 'Kembali ke Inventaris')) ?>
        </a>
        <div class="flex items-center gap-2">
            <button onclick="window.print()" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-teal-500/25 transition inline-flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('sarpras.kir_print.print', 'Cetak Kartu Inventaris Ruangan (KIR)')) ?>
            </button>
        </div>
    </div>

    <!-- LEMBAR CETAK KARTU INVENTARIS RUANGAN (A4 LANDSCAPE) -->
    <div class="print-paper w-full max-w-5xl rounded-3xl border border-white/15 bg-white text-slate-900 p-8 sm:p-10 shadow-2xl">
        
        <!-- KOP SURAT DINAS RESMI -->
        <div class="relative pb-3 mb-4 border-b-4 border-slate-900" style="border-bottom-style: double;">
            <div class="flex items-center justify-center gap-5">
                <?php if (!empty($school_info['school_logo']) && (strpos($school_info['school_logo'], 'uploads/') !== false || strpos($school_info['school_logo'], 'http') !== false || file_exists(__DIR__ . '/../../' . $school_info['school_logo']))): ?>
                    <img src="<?= htmlspecialchars(resolveAssetUrl($school_info['school_logo'], '../../')) ?>" alt="<?= htmlspecialchars(__t('sarpras.kir_print.school_logo', 'Logo Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-16 w-16 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0">
                        <i class="fa-solid fa-graduation-cap text-2xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-sans">
                    <h3 class="text-[11px] font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('sarpras.kir_print.gov_header', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                    <h4 class="text-[11px] font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('sarpras.kir_print.edu_office', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name']) ?>
                    </h1>
                    <p class="text-[11px] text-slate-600">
                        <?= htmlspecialchars($school_info['school_address']) ?> | Telp: <?= htmlspecialchars($school_info['school_phone']) ?> | Email: <?= htmlspecialchars($school_info['school_email']) ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- JUDUL DOKUMEN KIR -->
        <div class="text-center my-3">
            <h2 class="text-base font-black uppercase tracking-wider text-slate-900 underline decoration-2">
                <?= htmlspecialchars(__t('sarpras.kir_print.doc_title', 'KARTU INVENTARIS RUANGAN (KIR) / DAFTAR INVENTARIS RUANG (DIR)')) ?>
            </h2>
            <p class="text-xs text-slate-600 font-mono mt-0.5">
                <?= htmlspecialchars(__t('sarpras.kir_print.register_no', 'Nomor Register')) ?>: <?= $room_code ?> | <?= htmlspecialchars(__t('sarpras.kir_print.academic_year', 'Tahun Ajaran')) ?>: <?= htmlspecialchars($school_info['academic_year']) ?>
            </p>
        </div>

        <!-- IDENTITAS RUANGAN & STATISTIK ASET -->
        <div class="grid grid-cols-2 gap-4 my-3 text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
            <div class="space-y-1">
                <div class="grid grid-cols-3">
                    <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('sarpras.kir_print.edu_unit', 'Satuan Pendidikan')) ?></span>
                    <span class="col-span-2 font-bold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                </div>
                <div class="grid grid-cols-3">
                    <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('sarpras.kir_print.room_name', 'Nama Ruangan')) ?></span>
                    <span class="col-span-2 font-bold text-slate-900">: <?= htmlspecialchars($selected_room) ?></span>
                </div>
                <div class="grid grid-cols-3">
                    <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('sarpras.kir_print.person_in_charge', 'Penanggung Jawab')) ?></span>
                    <span class="col-span-2 font-semibold text-slate-900">: <?= htmlspecialchars(__t('sarpras.kir_print.room_coordinator', 'Wali Kelas / Koordinator Ruangan')) ?></span>
                </div>
            </div>
            <div class="space-y-1">
                <div class="grid grid-cols-3">
                    <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('sarpras.kir_print.total_items', 'Total Item Barang')) ?></span>
                    <span class="col-span-2 font-mono font-bold text-slate-900">: <?= count($items) ?> <?= htmlspecialchars(__t('sarpras.kir_print.kinds', 'Jenis')) ?> (<?= number_format($total_qty) ?> <?= htmlspecialchars(__t('sarpras.kir_print.physical_units', 'Unit Fisik')) ?>)</span>
                </div>
                <div class="grid grid-cols-3">
                    <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('sarpras.kir_print.condition_detail', 'Rincian Kondisi')) ?></span>
                    <span class="col-span-2 text-slate-800 font-mono">
                        : <?= htmlspecialchars(__t('sarpras.kir_print.good', 'Baik')) ?>: <strong><?= $good_qty ?></strong> | <?= htmlspecialchars(__t('sarpras.kir_print.light_damage', 'Rusak Ringan')) ?>: <strong><?= $damaged_lt_qty ?></strong> | <?= htmlspecialchars(__t('sarpras.kir_print.heavy_damage', 'Rusak Berat')) ?>: <strong><?= $damaged_hv_qty ?></strong>
                    </span>
                </div>
                <div class="grid grid-cols-3">
                    <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('sarpras.kir_print.asset_value', 'Estimasi Nilai Aset')) ?></span>
                    <span class="col-span-2 font-mono font-bold text-emerald-800">: Rp <?= number_format($total_value, 0, ',', '.') ?></span>
                </div>
            </div>
        </div>

        <!-- TABEL INVENTARIS BARANG DALAM RUANGAN -->
        <div class="border border-slate-900 rounded-xl overflow-hidden my-4 text-[10.5px]">
            <table class="w-full border-collapse">
                <thead>
                    <tr class="bg-slate-100 text-slate-900 border-b border-slate-900 text-center font-bold">
                        <th class="p-2 border-r border-slate-900 w-10"><?= htmlspecialchars(__t('sarpras.kir_print.th_no', 'No')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-28"><?= htmlspecialchars(__t('sarpras.kir_print.th_code', 'Kode Barang')) ?></th>
                        <th class="p-2 border-r border-slate-900"><?= htmlspecialchars(__t('sarpras.kir_print.th_name', 'Nama / Jenis Barang')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-36"><?= htmlspecialchars(__t('sarpras.kir_print.th_category', 'Kategori / Merk / Tipe')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-20"><?= htmlspecialchars(__t('sarpras.kir_print.th_year', 'Tahun Beli')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-16"><?= htmlspecialchars(__t('sarpras.kir_print.th_qty', 'Jumlah')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-24"><?= htmlspecialchars(__t('sarpras.kir_print.th_condition', 'Kondisi Fisik')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-28"><?= htmlspecialchars(__t('sarpras.kir_print.th_price', 'Harga Satuan')) ?></th>
                        <th class="p-2 w-32"><?= htmlspecialchars(__t('sarpras.kir_print.th_notes', 'Keterangan')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-300">
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="9" class="p-6 text-center text-slate-500 italic">
                                <?= htmlspecialchars(__t('sarpras.kir_print.empty', 'Belum ada data aset barang yang tercatat pada ruangan ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $no = 1; foreach ($items as $it): ?>
                            <tr class="align-top">
                                <td class="p-2 text-center border-r border-slate-300 font-mono font-semibold"><?= $no++ ?></td>
                                <td class="p-2 border-r border-slate-300 font-mono font-bold text-slate-900"><?= htmlspecialchars($it['item_code']) ?></td>
                                <td class="p-2 border-r border-slate-300 font-semibold text-slate-900">
                                    <?= htmlspecialchars($it['item_name']) ?>
                                </td>
                                <td class="p-2 border-r border-slate-300 text-slate-700">
                                    <span class="font-medium"><?= htmlspecialchars($it['category']) ?></span>
                                    <?php if (!empty($it['brand_model'])): ?>
                                        <span class="text-[9.5px] text-slate-500 block"><?= htmlspecialchars($it['brand_model']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-2 text-center border-r border-slate-300 font-mono"><?= htmlspecialchars($it['purchase_year'] ?: date('Y', strtotime($it['purchase_date'] ?: $it['created_at']))) ?></td>
                                <td class="p-2 text-center border-r border-slate-300 font-mono font-bold text-slate-900"><?= number_format($it['quantity']) ?> <?= htmlspecialchars($it['unit'] ?: 'Unit') ?></td>
                                <td class="p-2 text-center border-r border-slate-300">
                                    <?php if ($it['condition_status'] === 'baik'): ?>
                                        <span class="font-bold text-emerald-800"><?= htmlspecialchars(__t('sarpras.kir_print.badge_good', 'BAIK (B)')) ?></span>
                                    <?php elseif ($it['condition_status'] === 'rusak_ringan'): ?>
                                        <span class="font-bold text-amber-800"><?= htmlspecialchars(__t('sarpras.kir_print.badge_light', 'RUSAK RINGAN')) ?></span>
                                    <?php else: ?>
                                        <span class="font-bold text-rose-800"><?= htmlspecialchars(__t('sarpras.kir_print.badge_heavy', 'RUSAK BERAT')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-2 text-right border-r border-slate-300 font-mono">
                                    Rp <?= number_format($it['purchase_cost'], 0, ',', '.') ?>
                                </td>
                                <td class="p-2 text-slate-600 text-[10px] leading-snug">
                                    <?= htmlspecialchars($it['notes'] ?: __t('sarpras.kir_print.default_notes', 'Aset Operasional Sekolah')) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- PENGESAHAN DOKUMEN KIR -->
        <div class="grid grid-cols-3 gap-6 pt-4 mt-6 border-t border-slate-300 text-xs text-center">
            <div class="space-y-1">
                <p class="text-slate-600"><?= htmlspecialchars(__t('sarpras.kir_print.sign_pic', 'Penanggung Jawab Ruangan,')) ?></p>
                <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('sarpras.kir_print.sign_pic_role', 'Wali Kelas / Kepala Laboratorium')) ?></p>
                <div class="h-16 flex items-center justify-center">
                    <span class="text-[10px] font-mono text-slate-400 border border-dashed border-slate-300 px-3 py-1 rounded">
                        <?= htmlspecialchars(__t('sarpras.kir_print.sign_pic_placeholder', 'Tanda Tangan Pengampu')) ?>
                    </span>
                </div>
                <p class="font-bold text-slate-900 underline">( .................................................... )</p>
                <p class="text-[10px] text-slate-500 font-mono">NIP / NUPTK: .......................................</p>
            </div>

            <div class="space-y-1">
                <p class="text-slate-600">Jakarta, <?= $today_formatted ?></p>
                <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('sarpras.kir_print.sign_headmaster', 'Mengetahui, Kepala Sekolah')) ?></p>
                <div class="h-16 flex justify-center items-center">
                    <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                        'doc_type' => 'KIR_RUANGAN',
                        'doc_num' => $room_code,
                        'student_name' => $selected_room,
                        'date' => $today_formatted
                    ]) ?>
                </div>
            </div>

            <div class="space-y-1">
                <p class="text-slate-600"><?= htmlspecialchars(__t('sarpras.kir_print.sign_manager', 'Pengelola Inventaris & Sarpras,')) ?></p>
                <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('sarpras.kir_print.sign_manager_role', 'Staf Tata Usaha Urusan Sarpras')) ?></p>
                <div class="h-16 flex items-center justify-center">
                    <span class="text-[10px] font-mono text-slate-400 border border-dashed border-slate-300 px-3 py-1 rounded">
                        <?= htmlspecialchars(__t('sarpras.kir_print.sign_manager_placeholder', 'Tanda Tangan Staf Sarpras')) ?>
                    </span>
                </div>
                <p class="font-bold text-slate-900 underline"><?= htmlspecialchars($_SESSION['user_name'] ?? __t('sarpras.kir_print.staff_fallback', 'Staf Tata Usaha')) ?></p>
                <p class="text-[10px] text-slate-500 font-mono">NIP / ID: <?= htmlspecialchars($_SESSION['user_nisn'] ?? 'SARPRAS-TU') ?></p>
            </div>
        </div>

    </div>

</body>
</html>

