<?php
/**
 * Dashboard Mitra Kantin: surat izin, profil usaha, dan manajemen produk.
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
require_once __DIR__ . '/../../config/kantin_partner_helper.php';
requireLogin();
requireRole(['mitra_kantin']);
initKantinTables($pdo);
initKantinPartnerTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$page_title = __t('kantin.partner.title', 'Kantin Mitra');
$message = '';
$message_type = 'success';
$csrf = csrfField();

$stmtPartner = $pdo->prepare("SELECT * FROM kantin_partners WHERE user_id = ? AND status = 'approved' LIMIT 1");
$stmtPartner->execute([$user_id]);
$partner = $stmtPartner->fetch(PDO::FETCH_ASSOC) ?: null;
$partnerId = $partner ? (int)$partner['id'] : 0;

// =========================================================================
// KELOLA PRODUK (hanya milik mitra ini)
// =========================================================================
if ($partner && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('kantin.partner.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        if (isset($_POST['save_partner_product'])) {
            $pid = (int)($_POST['product_id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $category = in_array($_POST['category'] ?? '', kantinProductCategories(), true) ? $_POST['category'] : 'makanan';
            $sku = trim((string)($_POST['sku'] ?? ''));
            $price = kantinRoundMoney(max(0, (float)($_POST['price'] ?? 0)));
            $cost = kantinRoundMoney(max(0, (float)($_POST['cost_price'] ?? 0)));
            $stock = max(0, (int)($_POST['stock'] ?? 0));
            $minStock = max(0, (int)($_POST['min_stock'] ?? 5));
            $supplier = trim((string)($_POST['supplier'] ?? ''));
            $removePhoto = isset($_POST['remove_photo']);

            // Foto produk: berkas aman di uploads/, path di DB (terlihat di phpMyAdmin).
            $newPhoto = null;
            $uploadError = '';
            if (!empty($_FILES['photo']['name']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $uploadRes = saveSecureUpload(
                    $_FILES['photo'],
                    'kantin',
                    ['jpg', 'jpeg', 'png', 'webp'],
                    ['image/jpeg', 'image/png', 'image/webp'],
                    2 * 1024 * 1024,
                    'mitra'
                );
                if ($uploadRes['success']) {
                    $newPhoto = (string)$uploadRes['path'];
                } else {
                    $uploadError = (string)($uploadRes['error'] ?? __t('kantin.partner.upload_failed', 'Foto produk gagal diunggah.'));
                }
            }

            if ($name === '' || $price <= 0) {
                $message = __t('kantin.partner.name_price_required', 'Nama produk dan harga jual wajib diisi.');
                $message_type = 'error';
            } elseif ($uploadError !== '') {
                $message = $uploadError;
                $message_type = 'error';
            } else {
                try {
                    if ($pid > 0) {
                        $stmtOwn = $pdo->prepare("SELECT id, stock, photo_url FROM kantin_products WHERE id = ? AND partner_id = ? LIMIT 1");
                        $stmtOwn->execute([$pid, $partnerId]);
                        $oldProduct = $stmtOwn->fetch(PDO::FETCH_ASSOC);
                        if (!$oldProduct) {
                            if ($newPhoto !== null) {
                                deleteStoredUpload($newPhoto);
                            }
                            $message = __t('kantin.partner.product_not_found', 'Produk tidak ditemukan atau bukan milik Anda.');
                            $message_type = 'error';
                        } else {
                            $oldPhoto = (string)($oldProduct['photo_url'] ?? '');
                            $finalPhoto = $newPhoto !== null ? $newPhoto : ($removePhoto ? null : $oldPhoto);
                            $pdo->prepare("UPDATE kantin_products SET name = ?, category = ?, sku = ?, price = ?, cost_price = ?, stock = ?, min_stock = ?, supplier = ?, photo_url = ? WHERE id = ? AND partner_id = ?")
                                ->execute([$name, $category, $sku !== '' ? $sku : null, $price, $cost, $stock, $minStock, $supplier !== '' ? $supplier : null, $finalPhoto, $pid, $partnerId]);
                            if (($newPhoto !== null || $removePhoto) && $oldPhoto !== '') {
                                deleteStoredUpload($oldPhoto);
                            }
                            if ((int)$oldProduct['stock'] !== $stock) {
                                $diff = $stock - (int)$oldProduct['stock'];
                                kantinRecordStockMovement($pdo, $pid, $diff, $diff > 0 ? 'restock' : 'adjustment', 'Mitra edit produk', $user_id);
                            }
                            logActivity($pdo, 'KANTIN_PARTNER_PRODUCT_EDIT', "Mitra ID $partnerId memperbarui produk ID $pid");
                            $message = __t('kantin.partner.product_updated', 'Produk berhasil diperbarui.');
                        }
                    } else {
                        $pdo->prepare("INSERT INTO kantin_products (name, category, sku, price, cost_price, stock, min_stock, supplier, photo_url, partner_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                            ->execute([$name, $category, $sku !== '' ? $sku : null, $price, $cost, $stock, $minStock, $supplier !== '' ? $supplier : null, $newPhoto, $partnerId]);
                        $newId = (int)$pdo->lastInsertId();
                        if ($stock > 0) {
                            kantinRecordStockMovement($pdo, $newId, $stock, 'initial', 'Mitra stok awal', $user_id);
                        }
                        logActivity($pdo, 'KANTIN_PARTNER_PRODUCT_ADD', "Mitra ID $partnerId menambah produk: $name");
                        $message = __t('kantin.partner.product_added', 'Produk berhasil ditambahkan dan langsung tampil di katalog kantin.');
                    }
                } catch (PDOException $e_prod) {
                    if ($newPhoto !== null) {
                        deleteStoredUpload($newPhoto);
                    }
                    $message = (string)$e_prod->getCode() === '23000' ? __t('kantin.partner.sku_used', 'SKU/barcode sudah digunakan produk lain.') : __t('kantin.partner.save_failed', 'Gagal menyimpan produk.');
                    $message_type = 'error';
                }
            }
        } elseif (isset($_POST['deactivate_partner_product'])) {
            $pid = (int)($_POST['product_id'] ?? 0);
            if ($pid > 0) {
                $pdo->prepare("UPDATE kantin_products SET is_active = 0 WHERE id = ? AND partner_id = ?")->execute([$pid, $partnerId]);
                logActivity($pdo, 'KANTIN_PARTNER_PRODUCT_OFF', "Mitra ID $partnerId menonaktifkan produk ID $pid");
                $message = __t('kantin.partner.product_deactivated', 'Produk dinonaktifkan dari katalog.');
            }
        }
    }
}

// =========================================================================
// DATA
// =========================================================================
$partnerProducts = [];
$partnerStats = ['products' => 0, 'active' => 0, 'stock' => 0, 'sales_today' => 0.0, 'sales_month' => 0.0, 'tx_month' => 0];
if ($partner) {
    $stmtProducts = $pdo->prepare("SELECT * FROM kantin_products WHERE partner_id = ? ORDER BY is_active DESC, name ASC");
    $stmtProducts->execute([$partnerId]);
    $partnerProducts = $stmtProducts->fetchAll(PDO::FETCH_ASSOC);
    foreach ($partnerProducts as $productRow) {
        $partnerStats['products']++;
        $partnerStats['stock'] += (int)$productRow['stock'];
        if ((int)$productRow['is_active'] === 1) {
            $partnerStats['active']++;
        }
    }

    // Penjualan mitra dari isi keranjang (items_json menyimpan partner_id).
    $monthStart = date('Y-m-01 00:00:00');
    $dayStart = date('Y-m-d 00:00:00');
    $stmtSales = $pdo->prepare("SELECT created_at, items_json FROM kantin_orders WHERE status = 'paid' AND created_at >= ?");
    $stmtSales->execute([$monthStart]);
    foreach ($stmtSales->fetchAll(PDO::FETCH_ASSOC) as $orderRow) {
        $items = json_decode((string)$orderRow['items_json'], true) ?: [];
        $partnerTotal = 0.0;
        foreach ($items as $item) {
            if ((int)($item['partner_id'] ?? 0) === $partnerId) {
                $partnerTotal += (float)($item['subtotal'] ?? 0);
            }
        }
        if ($partnerTotal > 0) {
            $partnerStats['sales_month'] += $partnerTotal;
            $partnerStats['tx_month']++;
            if ((string)$orderRow['created_at'] >= $dayStart) {
                $partnerStats['sales_today'] += $partnerTotal;
            }
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-store text-emerald-400"></i> <?= htmlspecialchars(__t('kantin.partner.title', 'Kantin Mitra')) ?>
        </h1>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('kantin.partner.subtitle', 'Kelola produk jualan Anda, pantau penjualan, dan unduh surat izin kemitraan.')) ?></p>
    </div>

    <?php if ($message !== ''): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if (!$partner): ?>
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-5 text-sm text-amber-200">
            <?= htmlspecialchars(__t('kantin.partner.not_linked', 'Akun Anda belum tertaut ke kemitraan kantin yang disetujui. Hubungi administrator sekolah.')) ?>
        </div>
    <?php else: ?>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            <div class="lg:col-span-2 rounded-2xl border border-white/10 bg-slate-900/60 p-5">
                <h2 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('kantin.partner.permit_heading', 'Surat Izin Kemitraan')) ?></h2>
                <div class="grid gap-2 text-xs sm:grid-cols-2">
                    <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.permit_number', 'Nomor izin:')) ?></span> <span class="font-mono text-slate-100"><?= htmlspecialchars((string)$partner['permit_number']) ?></span></div>
                    <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.permit_issued', 'Diterbitkan:')) ?></span> <?= htmlspecialchars((string)$partner['permit_issued_at']) ?></div>
                    <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.permit_valid', 'Berlaku sampai:')) ?></span> <?= htmlspecialchars((string)$partner['permit_valid_until']) ?></div>
                    <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.business_name', 'Nama usaha:')) ?></span> <?= htmlspecialchars((string)$partner['business_name']) ?></div>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    <a href="permit_print.php?id=<?= $partnerId ?>" target="_blank" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-white"><i class="fa-solid fa-print mr-1"></i><?= htmlspecialchars(__t('kantin.partner.print_permit', 'Cetak Surat Izin')) ?></a>
                    <a href="../../verify_mitra_kantin.php?code=<?= urlencode((string)$partner['permit_code']) ?>" target="_blank" class="rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-[11px] font-semibold text-slate-200"><i class="fa-solid fa-shield-halved mr-1"></i><?= htmlspecialchars(__t('kantin.partner.verify_page', 'Halaman Verifikasi')) ?></a>
                </div>
            </div>
            <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
                <h2 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('kantin.partner.summary', 'Ringkasan')) ?></h2>
                <dl class="space-y-1.5 text-xs">
                    <div class="flex justify-between"><dt class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.active_products', 'Produk aktif')) ?></dt><dd class="font-bold text-white"><?= (int)$partnerStats['active'] ?>/<?= (int)$partnerStats['products'] ?></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.total_stock', 'Total stok')) ?></dt><dd class="font-bold text-white"><?= (int)$partnerStats['stock'] ?></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.sales_today', 'Penjualan hari ini')) ?></dt><dd class="font-bold text-emerald-300"><?= formatRupiah($partnerStats['sales_today']) ?></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.sales_month', 'Penjualan bulan ini')) ?></dt><dd class="font-bold text-emerald-300"><?= formatRupiah($partnerStats['sales_month']) ?></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-400"><?= htmlspecialchars(__t('kantin.partner.tx_month', 'Transaksi bulan ini')) ?></dt><dd class="font-bold text-white"><?= (int)$partnerStats['tx_month'] ?></dd></div>
                </dl>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="lg:col-span-2 rounded-2xl border border-white/10 bg-slate-900/60 p-5">
                <h2 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('kantin.partner.my_products', 'Produk Saya')) ?></h2>
                <?php if (!$partnerProducts): ?>
                    <p class="text-xs text-slate-400 italic"><?= htmlspecialchars(__t('kantin.partner.no_products', 'Belum ada produk. Tambahkan produk pertama Anda.')) ?></p>
                <?php else: ?>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <?php foreach ($partnerProducts as $productRow): ?>
                            <div class="rounded-xl border border-white/10 bg-slate-950/60 p-3 <?= (int)$productRow['is_active'] === 1 ? '' : 'opacity-60' ?>">
                                <?php if (!empty($productRow['photo_url'])): ?>
                                    <img src="<?= htmlspecialchars(resolveAssetUrl($productRow['photo_url'], '../../')) ?>" alt="<?= htmlspecialchars($productRow['name']) ?>" class="mb-2 h-24 w-full rounded-lg border border-white/10 object-cover">
                                <?php endif; ?>
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <div class="text-sm font-bold text-white"><?= htmlspecialchars($productRow['name']) ?></div>
                                        <div class="text-[10px] uppercase font-bold text-slate-500"><?= htmlspecialchars($productRow['category']) ?><?= !empty($productRow['sku']) ? ' &middot; ' . htmlspecialchars($productRow['sku']) : '' ?></div>
                                        <div class="text-xs font-bold text-indigo-300 mt-1"><?= formatRupiah((float)$productRow['price']) ?></div>
                                        <div class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('kantin.common.stock', 'Stok')) ?>: <?= (int)$productRow['stock'] ?><?= (int)$productRow['stock'] <= (int)$productRow['min_stock'] ? htmlspecialchars(__t('kantin.partner.stock_low', ' (menipis)')) : '' ?></div>
                                    </div>
                                    <span class="rounded-full px-2 py-0.5 text-[10px] font-bold <?= (int)$productRow['is_active'] === 1 ? 'bg-emerald-500/15 text-emerald-300' : 'bg-slate-500/15 text-slate-300' ?>"><?= (int)$productRow['is_active'] === 1 ? htmlspecialchars(__t('kantin.common.active', 'Aktif')) : htmlspecialchars(__t('kantin.common.inactive', 'Nonaktif')) ?></span>
                                </div>
                                <details class="mt-2">
                                    <summary class="cursor-pointer text-[11px] font-semibold text-amber-300"><i class="fa-solid fa-pen-to-square mr-1"></i><?= htmlspecialchars(__t('kantin.partner.edit_deactivate', 'Edit / nonaktifkan')) ?></summary>
                                    <form method="POST" enctype="multipart/form-data" class="mt-2 space-y-2">
                                        <?= $csrf ?>
                                        <input type="hidden" name="product_id" value="<?= (int)$productRow['id'] ?>">
                                        <div class="grid grid-cols-3 gap-2">
                                            <input type="text" name="name" required value="<?= htmlspecialchars($productRow['name']) ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_name', 'Nama'), ENT_QUOTES, 'UTF-8') ?>">
                                            <select name="category" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white">
                                                <?php foreach (kantinProductCategories() as $cat): ?>
                                                    <option value="<?= $cat ?>" <?= $productRow['category'] === $cat ? 'selected' : '' ?>><?= ucfirst($cat) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <input type="text" name="sku" value="<?= htmlspecialchars($productRow['sku'] ?? '') ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="SKU">
                                        </div>
                                        <div class="grid grid-cols-2 gap-2">
                                            <input type="number" name="price" required min="100" step="100" value="<?= (float)$productRow['price'] ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_price', 'Harga'), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="number" name="cost_price" min="0" step="100" value="<?= (float)$productRow['cost_price'] ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_cost', 'Modal'), ENT_QUOTES, 'UTF-8') ?>">
                                        </div>
                                        <div class="grid grid-cols-2 gap-2">
                                            <input type="number" name="stock" min="0" value="<?= (int)$productRow['stock'] ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('kantin.common.stock', 'Stok'), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="number" name="min_stock" min="0" value="<?= (int)$productRow['min_stock'] ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_min_stock', 'Min stok'), ENT_QUOTES, 'UTF-8') ?>">
                                        </div>
                                        <input type="text" name="supplier" value="<?= htmlspecialchars($productRow['supplier'] ?? '') ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_supplier', 'Supplier'), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-slate-300">
                                        <label class="inline-flex items-center gap-1.5 text-[11px] text-rose-300"><input type="checkbox" name="remove_photo" value="1" class="rounded border-white/20 bg-slate-950"> <?= htmlspecialchars(__t('kantin.partner.remove_photo', 'Hapus foto saat ini')) ?></label>
                                        <div class="flex gap-2">
                                            <button type="submit" name="save_partner_product" value="1" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-white"><?= htmlspecialchars(__t('kantin.common.save', 'Simpan')) ?></button>
                                            <?php if ((int)$productRow['is_active'] === 1): ?>
                                            <button type="submit" name="deactivate_partner_product" value="1" formnovalidate onclick="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.partner.confirm_deactivate', 'Nonaktifkan produk ini?')), ENT_QUOTES, 'UTF-8') ?>);" class="rounded-lg bg-rose-600 hover:bg-rose-500 px-3 py-1.5 text-[11px] font-bold text-white"><?= htmlspecialchars(__t('kantin.partner.deactivate', 'Nonaktifkan')) ?></button>
                                            <?php endif; ?>
                                        </div>
                                    </form>
                                </details>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
                <h2 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('kantin.partner.add_product_heading', 'Tambah Produk Baru')) ?></h2>
                <form method="POST" enctype="multipart/form-data" class="space-y-2">
                    <?= $csrf ?>
                    <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_product_name', 'Nama produk'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    <div class="grid grid-cols-2 gap-2">
                        <select name="category" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                            <?php foreach (kantinProductCategories() as $cat): ?>
                                <option value="<?= $cat ?>"><?= ucfirst($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="sku" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_sku_barcode', 'SKU / barcode'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <input type="number" name="price" required min="100" step="100" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_sell_price', 'Harga jual'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                        <input type="number" name="cost_price" min="0" step="100" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_cost_price', 'Harga modal'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <input type="number" name="stock" min="0" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_initial_stock', 'Stok awal'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                        <input type="number" name="min_stock" min="0" value="5" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_min_stock_full', 'Stok minimum'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    </div>
                    <input type="text" name="supplier" placeholder="<?= htmlspecialchars(__t('kantin.partner.ph_supplier_optional', 'Supplier (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-300">
                    <button type="submit" name="save_partner_product" value="1" class="w-full rounded-xl bg-indigo-600 hover:bg-indigo-500 px-4 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('kantin.partner.add_product', 'Tambah Produk')) ?></button>
                </form>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
