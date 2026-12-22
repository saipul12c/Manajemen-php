<?php
/**
 * Rekap Tutup Kasir Kantin & Koperasi (harian, dapat dicetak)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
require_once __DIR__ . '/../../config/kantin_partner_helper.php';
requireLogin();
requireRole(['administrator', 'staf']);
initKantinTables($pdo);
initKantinPartnerTables($pdo);

$date = trim((string)($_GET['date'] ?? ''));
if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = date('Y-m-d');
}
$dayStart = $date . ' 00:00:00';
$dayEnd = date('Y-m-d H:i:s', strtotime($date . ' +1 day'));

$schoolName = function_exists('getSetting') ? getSetting($pdo, 'school_name', __t('common.school_brand')) : __t('common.school_brand');

// Ringkasan omzet
$stmtSummary = $pdo->prepare("SELECT
        SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) AS paid_count,
        COALESCE(SUM(CASE WHEN status = 'paid' THEN total_amount ELSE 0 END), 0) AS paid_total,
        COALESCE(SUM(CASE WHEN status = 'paid' AND payment_method = 'cashless_savings' THEN total_amount ELSE 0 END), 0) AS cashless_total,
        COALESCE(SUM(CASE WHEN status = 'paid' AND payment_method = 'tunai' THEN total_amount ELSE 0 END), 0) AS cash_total,
        SUM(CASE WHEN status = 'void' THEN 1 ELSE 0 END) AS void_count,
        COALESCE(SUM(CASE WHEN status = 'void' THEN total_amount ELSE 0 END), 0) AS void_total
    FROM kantin_orders WHERE created_at >= ? AND created_at < ?");
$stmtSummary->execute([$dayStart, $dayEnd]);
$summary = $stmtSummary->fetch(PDO::FETCH_ASSOC) ?: [];

// Per kasir/petugas
$stmtOfficer = $pdo->prepare("SELECT o.officer_id, u.name AS officer_name,
        COUNT(*) AS tx_count,
        COALESCE(SUM(CASE WHEN o.payment_method = 'cashless_savings' THEN o.total_amount ELSE 0 END), 0) AS cashless_total,
        COALESCE(SUM(CASE WHEN o.payment_method = 'tunai' THEN o.total_amount ELSE 0 END), 0) AS cash_total,
        COALESCE(SUM(o.total_amount), 0) AS grand_total
    FROM kantin_orders o LEFT JOIN users u ON u.id = o.officer_id
    WHERE o.created_at >= ? AND o.created_at < ? AND o.status = 'paid'
    GROUP BY o.officer_id, u.name ORDER BY grand_total DESC");
$stmtOfficer->execute([$dayStart, $dayEnd]);
$officerRows = $stmtOfficer->fetchAll(PDO::FETCH_ASSOC);

// Shift kasir yang dibuka pada tanggal ini
$stmtShifts = $pdo->prepare("SELECT s.*, u.name AS officer_name FROM kantin_shifts s LEFT JOIN users u ON u.id = s.officer_id WHERE s.opened_at >= ? AND s.opened_at < ? ORDER BY s.opened_at ASC");
$stmtShifts->execute([$dayStart, $dayEnd]);
$shiftRows = $stmtShifts->fetchAll(PDO::FETCH_ASSOC);
foreach ($shiftRows as &$shiftRow) {
    $shiftRow['totals'] = kantinShiftTotals($pdo, (int)$shiftRow['id']);
}
unset($shiftRow);

// Transaksi yang tidak tertaut shift (mis. shift belum dibuka)
$stmtNoShift = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS total FROM kantin_orders WHERE created_at >= ? AND created_at < ? AND shift_id IS NULL AND status = 'paid'");
$stmtNoShift->execute([$dayStart, $dayEnd]);
$noShift = $stmtNoShift->fetch(PDO::FETCH_ASSOC) ?: ['cnt' => 0, 'total' => 0];

// Per kategori & produk dari items_json
$stmtItems = $pdo->prepare("SELECT items_json FROM kantin_orders WHERE created_at >= ? AND created_at < ? AND status = 'paid'");
$stmtItems->execute([$dayStart, $dayEnd]);
$byCategory = [];
$byProduct = [];
$byPartner = [];
foreach ($stmtItems->fetchAll(PDO::FETCH_COLUMN) as $itemsJson) {
    $items = json_decode((string)$itemsJson, true) ?: [];
    foreach ($items as $item) {
        $category = (string)($item['category'] ?? 'lainnya');
        $name = (string)($item['name'] ?? 'Item');
        $subtotal = (float)($item['subtotal'] ?? 0);
        $qty = max(1, (int)($item['qty'] ?? 1));
        $partnerId = (int)($item['partner_id'] ?? 0);
        $byCategory[$category] = ($byCategory[$category] ?? 0) + $subtotal;
        $byPartner[$partnerId] = ($byPartner[$partnerId] ?? 0) + $subtotal;
        if (!isset($byProduct[$name])) {
            $byProduct[$name] = ['qty' => 0, 'total' => 0.0];
        }
        $byProduct[$name]['qty'] += $qty;
        $byProduct[$name]['total'] += $subtotal;
    }
}
arsort($byCategory);
arsort($byPartner);
$partnerNames = [];
try {
    $partnerNames = array_column($pdo->query("SELECT id, business_name FROM kantin_partners")->fetchAll(PDO::FETCH_ASSOC), 'business_name', 'id');
} catch (Throwable $e_partner) {
    $partnerNames = [];
}
uasort($byProduct, static fn(array $a, array $b): int => $b['qty'] <=> $a['qty']);
$byProduct = array_slice($byProduct, 0, 10, true);

// Daftar transaksi dibatalkan
$stmtVoid = $pdo->prepare("SELECT o.order_code, o.total_amount, o.void_reason, o.voided_at, u.name AS student_name, off.name AS voided_by_name
    FROM kantin_orders o
    JOIN users u ON u.id = o.student_id
    LEFT JOIN users off ON off.id = o.voided_by
    WHERE o.created_at >= ? AND o.created_at < ? AND o.status = 'void'
    ORDER BY o.voided_at ASC");
$stmtVoid->execute([$dayStart, $dayEnd]);
$voidRows = $stmtVoid->fetchAll(PDO::FETCH_ASSOC);

$cashierName = (string)($_SESSION['user_name'] ?? $_SESSION['name'] ?? __t('kantin.closing.officer_fallback', 'Petugas'));
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('kantin.closing.page_title', 'Rekap Tutup Kasir Kantin')) ?> - <?= htmlspecialchars($date) ?></title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; }
        .sheet { max-width: 860px; margin: 0 auto; background: #fff; padding: 28px; border: 1px solid #e2e8f0; border-radius: 12px; }
        h1 { font-size: 18px; margin: 0; }
        h2 { font-size: 13px; margin: 22px 0 8px; text-transform: uppercase; letter-spacing: .04em; color: #475569; }
        .muted { color: #64748b; font-size: 12px; }
        .grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-top: 14px; }
        .stat { border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px; }
        .stat .label { font-size: 10px; text-transform: uppercase; letter-spacing: .05em; color: #64748b; font-weight: 700; }
        .stat .value { font-size: 16px; font-weight: 800; margin-top: 4px; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 7px 6px; text-align: left; }
        th { background: #f8fafc; font-size: 10px; text-transform: uppercase; color: #475569; }
        .right { text-align: right; }
        .actions { max-width: 860px; margin: 0 auto 14px; display: flex; gap: 8px; justify-content: flex-end; align-items: center; flex-wrap: wrap; }
        .btn { padding: 8px 14px; border-radius: 8px; border: none; cursor: pointer; font-size: 12px; font-weight: 700; text-decoration: none; }
        .btn-primary { background: #4f46e5; color: #fff; }
        .btn-light { background: #e2e8f0; color: #0f172a; }
        .sign { margin-top: 34px; display: flex; justify-content: space-between; font-size: 12px; }
        .sign div { width: 220px; text-align: center; }
        .sign .space { height: 56px; }
        @media print { body { background: #fff; padding: 0; } .actions { display: none; } .sheet { border: none; } }
    </style>
</head>
<body>
    <div class="actions">
        <form method="GET" style="display:flex; gap:6px; align-items:center;">
            <input type="date" name="date" value="<?= htmlspecialchars($date) ?>" style="padding:7px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:12px;">
            <button type="submit" class="btn btn-light"><?= htmlspecialchars(__t('kantin.closing.show', 'Tampilkan')) ?></button>
        </form>
        <button type="button" class="btn btn-primary" onclick="window.print()"><?= htmlspecialchars(__t('kantin.closing.print', 'Cetak')) ?></button>
        <a href="index.php" class="btn btn-light"><?= htmlspecialchars(__t('kantin.closing.back', 'Kembali ke Kantin')) ?></a>
    </div>

    <div class="sheet">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2px solid #0f172a; padding-bottom:12px;">
            <div>
                <h1><?= htmlspecialchars($schoolName) ?></h1>
                <div class="muted"><?= htmlspecialchars(__t('kantin.closing.heading', 'Rekap Tutup Kasir Kantin & Koperasi')) ?></div>
            </div>
            <div class="right muted">
                <div><strong><?= htmlspecialchars(date('d/m/Y', strtotime($date))) ?></strong></div>
                <div><?= htmlspecialchars(__t('kantin.closing.printed', 'Dicetak:')) ?> <?= htmlspecialchars(date('d/m/Y H:i')) ?></div>
            </div>
        </div>

        <div class="grid">
            <div class="stat"><div class="label"><?= htmlspecialchars(__t('kantin.closing.paid_tx', 'Transaksi Lunas')) ?></div><div class="value"><?= (int)($summary['paid_count'] ?? 0) ?></div></div>
            <div class="stat"><div class="label"><?= htmlspecialchars(__t('kantin.closing.revenue', 'Omzet')) ?></div><div class="value"><?= formatRupiah((float)($summary['paid_total'] ?? 0)) ?></div></div>
            <div class="stat"><div class="label"><?= htmlspecialchars(__t('kantin.common.cashless', 'Cashless')) ?></div><div class="value"><?= formatRupiah((float)($summary['cashless_total'] ?? 0)) ?></div></div>
            <div class="stat"><div class="label"><?= htmlspecialchars(__t('kantin.closing.cash_physical', 'Tunai (kas fisik)')) ?></div><div class="value"><?= formatRupiah((float)($summary['cash_total'] ?? 0)) ?></div></div>
        </div>
        <div class="muted" style="margin-top:8px;">
            <?= htmlspecialchars(__t('kantin.closing.voided', 'Dibatalkan:')) ?> <strong><?= (int)($summary['void_count'] ?? 0) ?></strong> <?= htmlspecialchars(__t('kantin.closing.tx_lower', 'transaksi')) ?>
            (<?= formatRupiah((float)($summary['void_total'] ?? 0)) ?>) &mdash; <?= htmlspecialchars(__t('kantin.closing.not_counted', 'tidak dihitung dalam omzet.')) ?>
        </div>

        <h2><?= htmlspecialchars(__t('kantin.closing.per_cashier', 'Rekap per Kasir')) ?></h2>
        <table>
            <thead><tr><th><?= htmlspecialchars(__t('kantin.closing.cashier_officer', 'Kasir / Petugas')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.closing.tx', 'Transaksi')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.cashless', 'Cashless')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></th></tr></thead>
            <tbody>
                <?php if (!$officerRows): ?>
                    <tr><td colspan="5" class="muted"><?= htmlspecialchars(__t('kantin.closing.no_paid_tx', 'Belum ada transaksi lunas pada tanggal ini.')) ?></td></tr>
                <?php else: foreach ($officerRows as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars($row['officer_name'] ?? ('#' . (int)$row['officer_id'])) ?></td>
                        <td class="right"><?= (int)$row['tx_count'] ?></td>
                        <td class="right"><?= formatRupiah((float)$row['cashless_total']) ?></td>
                        <td class="right"><?= formatRupiah((float)$row['cash_total']) ?></td>
                        <td class="right"><strong><?= formatRupiah((float)$row['grand_total']) ?></strong></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <h2><?= htmlspecialchars(__t('kantin.closing.per_shift', 'Rekap per Shift')) ?></h2>
        <table>
            <thead><tr><th><?= htmlspecialchars(__t('kantin.closing.shift', 'Shift')) ?></th><th><?= htmlspecialchars(__t('kantin.common.cashier', 'Kasir')) ?></th><th><?= htmlspecialchars(__t('kantin.common.status', 'Status')) ?></th><th><?= htmlspecialchars(__t('kantin.closing.open', 'Buka')) ?></th><th><?= htmlspecialchars(__t('kantin.closing.close', 'Tutup')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.cashless', 'Cashless')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.void', 'Void')) ?></th></tr></thead>
            <tbody>
                <?php if (!$shiftRows): ?>
                    <tr><td colspan="8" class="muted"><?= htmlspecialchars(__t('kantin.closing.no_shift', 'Tidak ada shift kasir pada tanggal ini.')) ?></td></tr>
                <?php else: foreach ($shiftRows as $shiftRow): ?>
                    <tr>
                        <td style="font-family:monospace;"><?= htmlspecialchars($shiftRow['shift_code']) ?></td>
                        <td><?= htmlspecialchars($shiftRow['officer_name'] ?? '-') ?></td>
                        <td><?= $shiftRow['status'] === 'open' ? htmlspecialchars(__t('kantin.closing.still_open', 'Masih buka')) : htmlspecialchars(__t('kantin.closing.closed', 'Tutup')) ?></td>
                        <td><?= htmlspecialchars((string)$shiftRow['opened_at']) ?></td>
                        <td><?= htmlspecialchars((string)($shiftRow['closed_at'] ?? '-')) ?></td>
                        <td class="right"><?= formatRupiah($shiftRow['totals']['cashless']) ?></td>
                        <td class="right"><?= formatRupiah($shiftRow['totals']['cash']) ?></td>
                        <td class="right"><?= formatRupiah($shiftRow['totals']['void']) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php if ((int)$noShift['cnt'] > 0): ?>
            <div class="muted" style="margin-top:6px;"><?= htmlspecialchars(__t('kantin.closing.no_shift_tx', 'Transaksi tanpa shift:')) ?> <strong><?= (int)$noShift['cnt'] ?></strong> (<?= formatRupiah((float)$noShift['total']) ?>).</div>
        <?php endif; ?>

        <h2><?= htmlspecialchars(__t('kantin.closing.per_category', 'Rekap per Kategori')) ?></h2>
        <table>
            <thead><tr><th><?= htmlspecialchars(__t('kantin.closing.category', 'Kategori')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></th></tr></thead>
            <tbody>
                <?php if (!$byCategory): ?>
                    <tr><td colspan="2" class="muted"><?= htmlspecialchars(__t('kantin.closing.no_sales', 'Tidak ada penjualan.')) ?></td></tr>
                <?php else: foreach ($byCategory as $category => $categoryTotal): ?>
                    <tr><td><?= htmlspecialchars(ucfirst((string)$category)) ?></td><td class="right"><?= formatRupiah((float)$categoryTotal) ?></td></tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <h2><?= htmlspecialchars(__t('kantin.closing.per_partner', 'Rekap per Mitra')) ?></h2>
        <table>
            <thead><tr><th><?= htmlspecialchars(__t('kantin.closing.partner', 'Mitra')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></th></tr></thead>
            <tbody>
                <?php if (!$byPartner): ?>
                    <tr><td colspan="2" class="muted"><?= htmlspecialchars(__t('kantin.closing.no_sales', 'Tidak ada penjualan.')) ?></td></tr>
                <?php else: foreach ($byPartner as $partnerKey => $partnerTotal): ?>
                    <tr>
                        <td><?= htmlspecialchars($partnerKey > 0 ? (string)($partnerNames[$partnerKey] ?? __tf('kantin.closing.partner_number', ['id' => $partnerKey], 'Mitra #:id')) : __t('kantin.closing.school_canteen', 'Kantin Sekolah')) ?></td>
                        <td class="right"><?= formatRupiah((float)$partnerTotal) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <h2><?= htmlspecialchars(__t('kantin.closing.top_products', '10 Produk Terlaris')) ?></h2>
        <table>
            <thead><tr><th><?= htmlspecialchars(__t('kantin.common.product', 'Produk')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.closing.sold', 'Terjual')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></th></tr></thead>
            <tbody>
                <?php if (!$byProduct): ?>
                    <tr><td colspan="3" class="muted"><?= htmlspecialchars(__t('kantin.closing.no_sales', 'Tidak ada penjualan.')) ?></td></tr>
                <?php else: foreach ($byProduct as $productName => $productRow): ?>
                    <tr><td><?= htmlspecialchars((string)$productName) ?></td><td class="right"><?= (int)$productRow['qty'] ?></td><td class="right"><?= formatRupiah((float)$productRow['total']) ?></td></tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <?php if ($voidRows): ?>
        <h2><?= htmlspecialchars(__t('kantin.closing.voided_tx', 'Transaksi Dibatalkan')) ?></h2>
        <table>
            <thead><tr><th><?= htmlspecialchars(__t('kantin.common.code', 'Kode')) ?></th><th><?= htmlspecialchars(__t('kantin.common.student', 'Siswa')) ?></th><th class="right"><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></th><th><?= htmlspecialchars(__t('kantin.closing.reason', 'Alasan')) ?></th><th><?= htmlspecialchars(__t('kantin.closing.by', 'Oleh')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($voidRows as $voidRow): ?>
                    <tr>
                        <td style="font-family:monospace;"><?= htmlspecialchars($voidRow['order_code']) ?></td>
                        <td><?= htmlspecialchars($voidRow['student_name']) ?></td>
                        <td class="right"><?= formatRupiah((float)$voidRow['total_amount']) ?></td>
                        <td><?= htmlspecialchars($voidRow['void_reason'] ?? '-') ?></td>
                        <td><?= htmlspecialchars(($voidRow['voided_by_name'] ?? '-') . ($voidRow['voided_at'] ? ' (' . $voidRow['voided_at'] . ')' : '')) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <div class="sign">
            <div>
                <?= htmlspecialchars(__t('kantin.common.cashier', 'Kasir')) ?>
                <div class="space"></div>
                <strong><?= htmlspecialchars($cashierName) ?></strong>
            </div>
            <div>
                <?= htmlspecialchars(__t('kantin.closing.verification', 'Verifikasi / Kepala Sekolah')) ?>
                <div class="space"></div>
                <strong>(............................................)</strong>
            </div>
        </div>
    </div>
</body>
</html>
