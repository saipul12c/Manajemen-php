<?php
/**
 * Struk Transaksi Kantin & Koperasi Cashless
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
requireLogin();
requireRole(['administrator', 'staf', 'siswa', 'orang_tua']);
initKantinTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$code = trim($_GET['code'] ?? '');

if ($code === '') {
    die(__t('kantin.receipt.invalid_code', 'Kode transaksi tidak valid.'));
}

$stmt = $pdo->prepare("SELECT o.*, u.name AS student_name, u.nisn, off.name AS officer_name
    FROM kantin_orders o
    JOIN users u ON o.student_id = u.id
    LEFT JOIN users off ON o.officer_id = off.id
    WHERE o.order_code = ? LIMIT 1");
$stmt->execute([$code]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    die(__t('kantin.receipt.not_found', 'Struk transaksi tidak ditemukan.'));
}

// IDOR protection
if ($user_role === 'siswa' && (int)$order['student_id'] !== $user_id) {
    die(__t('kantin.receipt.access_denied', 'Akses ditolak.'));
}
if ($user_role === 'orang_tua') {
    $chk = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?");
    $chk->execute([$user_id, (int)$order['student_id']]);
    if (!$chk->fetchColumn()) {
        die(__t('kantin.receipt.access_denied', 'Akses ditolak.'));
    }
}

$items = json_decode($order['items_json'] ?? '[]', true) ?: [];
$schoolName = function_exists('getSetting') ? getSetting($pdo, 'school_name', __t('common.school_brand')) : __t('common.school_brand');
$isVoid = ($order['status'] ?? 'paid') === 'void';

// Unduhan payload ESC/POS untuk printer thermal (dikirim via aplikasi jembatan cetak).
if (($_GET['format'] ?? '') === 'escpos') {
    require_once __DIR__ . '/../../config/thermal_helper.php';
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="struk-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$order['order_code']) . '.escpos"');
    echo buildKantinReceiptEscpos($order, $items, $schoolName, $isVoid);
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('kantin.receipt.page_title', 'Struk')) ?> <?= htmlspecialchars($order['order_code']) ?></title>
    <style>
        body { font-family: 'Courier New', monospace; background: #f8fafc; margin: 0; padding: 20px; color: #0f172a; }
        .receipt { max-width: 340px; margin: 0 auto; background: #fff; padding: 18px; border: 1px dashed #cbd5e1; }
        .center { text-align: center; }
        .line { border-top: 1px dashed #94a3b8; margin: 10px 0; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        td { padding: 3px 0; vertical-align: top; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .actions { text-align: center; margin-top: 16px; }
        .btn { padding: 8px 16px; background: #4f46e5; color: #fff; border: none; border-radius: 6px; cursor: pointer; font-family: sans-serif; font-size: 13px; text-decoration: none; }
        @media print { .actions { display: none; } body { background: #fff; padding: 0; } .receipt { border: none; } }
    </style>
</head>
<body>
    <div class="receipt">
        <div class="center">
            <div class="bold" style="font-size:14px;"><?= htmlspecialchars($schoolName) ?></div>
            <div style="font-size:11px;"><?= htmlspecialchars(__t('kantin.receipt.header', 'KANTIN & KOPERASI CASHLESS')) ?></div>
            <div style="font-size:11px; margin-top:4px;"><?= htmlspecialchars($order['order_code']) ?></div>
            <div style="font-size:11px;"><?= htmlspecialchars($order['created_at']) ?></div>
            <?php if ($isVoid): ?>
            <div style="font-size:13px; font-weight:bold; color:#be123c; margin-top:6px; border:1px solid #be123c; padding:2px;"><?= htmlspecialchars(__t('kantin.receipt.voided', '*** DIBATALKAN ***')) ?></div>
            <?php endif; ?>
        </div>
        <div class="line"></div>
        <table style="font-size:11px;">
            <tr><td><?= htmlspecialchars(__t('kantin.common.student', 'Siswa')) ?></td><td class="right bold"><?= htmlspecialchars($order['student_name']) ?></td></tr>
            <tr><td>NISN</td><td class="right"><?= htmlspecialchars($order['nisn'] ?: '-') ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.common.cashier', 'Kasir')) ?></td><td class="right"><?= htmlspecialchars($order['officer_name'] ?: '-') ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.receipt.payment', 'Bayar')) ?></td><td class="right"><?= $order['payment_method'] === 'cashless_savings' ? htmlspecialchars(__t('kantin.common.cashless_savings', 'Cashless Tabungan')) : htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?></td></tr>
            <?php if ($isVoid): ?>
            <tr><td><?= htmlspecialchars(__t('kantin.receipt.void_reason', 'Alasan Void')) ?></td><td class="right"><?= htmlspecialchars($order['void_reason'] ?? '-') ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.receipt.void_time', 'Waktu Void')) ?></td><td class="right"><?= htmlspecialchars($order['voided_at'] ?? '-') ?></td></tr>
            <?php endif; ?>
        </table>
        <div class="line"></div>
        <table>
            <?php foreach ($items as $it): ?>
            <tr>
                <td>
                    <?= htmlspecialchars($it['name'] ?? '') ?><br>
                    <span style="color:#64748b;"><?= (int)($it['qty'] ?? 1) ?> x <?= formatRupiah((float)($it['price'] ?? 0)) ?></span>
                </td>
                <td class="right bold"><?= formatRupiah((float)($it['subtotal'] ?? 0)) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <div class="line"></div>
        <table>
            <tr class="bold" style="font-size:14px;">
                <td><?= htmlspecialchars(__t('kantin.receipt.total', 'TOTAL')) ?></td>
                <td class="right"><?= formatRupiah((float)$order['total_amount']) ?></td>
            </tr>
        </table>
        <?php if (!empty($order['notes'])): ?>
            <div style="font-size:11px; margin-top:8px;"><?= htmlspecialchars(__t('kantin.common.note', 'Catatan')) ?>: <?= htmlspecialchars($order['notes']) ?></div>
        <?php endif; ?>
        <div class="line"></div>
        <div class="center" style="font-size:11px; color:#64748b;"><?= htmlspecialchars(__t('kantin.receipt.thanks', 'Terima kasih telah bertransaksi!')) ?></div>
    </div>
    <div class="actions">
        <button class="btn" onclick="window.print()"><?= htmlspecialchars(__t('kantin.receipt.print', 'Cetak Struk')) ?></button>
        <a class="btn" style="background:#0f766e;" href="receipt.php?code=<?= urlencode((string)$order['order_code']) ?>&format=escpos"><?= htmlspecialchars(__t('kantin.receipt.download_escpos', 'Unduh Struk Thermal (ESC/POS)')) ?></a>
        <a class="btn" style="background:#64748b;" href="index.php"><?= htmlspecialchars(__t('kantin.common.back', 'Kembali')) ?></a>
    </div>
</body>
</html>
