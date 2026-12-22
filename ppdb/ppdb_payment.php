<?php
/**
 * Pembayaran Online Biaya Pendaftaran PPDB (Midtrans Snap).
 *
 * Diakses pendaftar lewat tautan bertoken (?reg=PPDB-YYYY-NNNN&token=QR_TOKEN)
 * dari halaman sukses pendaftaran / bukti pendaftaran. Pelunasan dicatat oleh
 * webhook api/payment_webhook.php (order_id berprefix PPDB) yang menandai
 * registration_fee_paid = 1.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/payment_helper.php';

$school = getSchoolSettings($pdo);
$schoolName = $school['school_name'] ?? 'Sekolah';
$fee = (float)($school['ppdb_registration_fee'] ?? 0);

$regNo = trim((string)($_GET['reg'] ?? $_POST['reg'] ?? ''));
$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$message = '';
$messageType = 'info';
$registration = null;
$feePaid = false;

if ($regNo !== '' && $token !== '' && (function_exists('isDbConnected') ? isDbConnected() : true)) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM ppdb_registrations WHERE registration_no = ? AND qr_token = ? LIMIT 1");
        $stmt->execute([$regNo, $token]);
        $registration = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $registration = null;
    }
}
if ($registration) {
    $feePaid = (int)($registration['registration_fee_paid'] ?? 0) === 1;
} else {
    $message = __t('ppdb.payment.invalid_link', 'Tautan pembayaran tidak valid. Gunakan tautan dari bukti pendaftaran Anda.');
    $messageType = 'error';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pay_registration_fee') {
    if (!validateCsrfToken()) {
        $message = __t('ppdb.payment.invalid_csrf', 'Token keamanan tidak valid. Muat ulang halaman lalu coba kembali.');
        $messageType = 'error';
    } elseif (!$registration) {
        $message = __t('ppdb.payment.registration_not_found', 'Data pendaftaran tidak ditemukan.');
        $messageType = 'error';
    } elseif ($fee <= 0) {
        $message = __t('ppdb.payment.free', 'Biaya pendaftaran tidak dikenakan (gratis).');
        $messageType = 'info';
    } elseif ($feePaid) {
        $message = __t('ppdb.payment.paid', 'Biaya pendaftaran sudah lunas.');
        $messageType = 'success';
    } elseif (!isMidtransConfigured($pdo)) {
        $message = __t('ppdb.payment.online_off', 'Pembayaran online belum diaktifkan sekolah. Silakan bayar biaya pendaftaran di loket PPDB.');
        $messageType = 'error';
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = function_exists('getSafeHttpHost') ? getSafeHttpHost() : ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/ppdb/ppdb_payment.php')), '/');
        $finishUrl = $scheme . '://' . $host . $dir . '/ppdb_payment.php?reg=' . urlencode($regNo) . '&token=' . urlencode($token);
        $result = createMidtransTransaction(
            $pdo,
            ['id' => (int)$registration['id'], 'title' => __t('ppdb.payment.item_title', 'Biaya Pendaftaran PPDB') . ' ' . $regNo],
            ['name' => $registration['full_name'] ?? __t('ppdb.payment.applicant_fallback', 'Calon Siswa'), 'email' => $registration['email'] ?? '', 'phone' => $registration['phone'] ?? ''],
            (int)round($fee),
            $finishUrl,
            'PPDB'
        );
        if (!empty($result['success'])) {
            $redirectUrl = (string)($result['redirect_url'] ?? '');
            $redirectHost = strtolower((string)parse_url($redirectUrl, PHP_URL_HOST));
            if ($redirectUrl !== '' && str_ends_with($redirectHost, 'midtrans.com') && str_starts_with(strtolower($redirectUrl), 'https://')) {
                header('Location: ' . $redirectUrl);
                exit;
            }
        }
        $message = $result['message'] ?? __t('ppdb.payment.create_failed', 'Pembayaran online gagal dibuat. Silakan coba lagi atau bayar di loket.');
        $messageType = 'error';
    }
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('ppdb.payment.page_title', 'Pembayaran Pendaftaran PPDB')) ?> — <?= htmlspecialchars($schoolName) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="bg-slate-950 text-slate-200 min-h-screen">
<main class="mx-auto max-w-xl px-4 py-10">
    <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('ppdb.payment.heading', 'Pembayaran Biaya Pendaftaran PPDB')) ?></h1>
    <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars($schoolName) ?></p>

    <?php if ($message !== ''): ?>
        <div class="mt-5 rounded-xl border p-4 text-sm <?= $messageType === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-200' : ($messageType === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-200' : 'border-blue-500/30 bg-blue-500/10 text-blue-200') ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($registration): ?>
        <div class="mt-6 rounded-2xl border border-white/10 bg-slate-900/60 p-6 space-y-4">
            <div class="grid gap-2 text-sm">
                <div class="flex justify-between"><span class="text-slate-400"><?= htmlspecialchars(__t('ppdb.payment.reg_no', 'No. Registrasi')) ?></span><span class="font-mono font-bold text-white"><?= htmlspecialchars($regNo) ?></span></div>
                <div class="flex justify-between"><span class="text-slate-400"><?= htmlspecialchars(__t('ppdb.payment.applicant_name', 'Nama Pendaftar')) ?></span><span class="font-semibold text-white"><?= htmlspecialchars((string)($registration['full_name'] ?? '-')) ?></span></div>
                <div class="flex justify-between"><span class="text-slate-400"><?= htmlspecialchars(__t('ppdb.payment.fee', 'Biaya Pendaftaran')) ?></span><span class="font-bold text-amber-300"><?= $fee > 0 ? htmlspecialchars(formatRupiah($fee)) : __t('ppdb.payment.free_label', 'Gratis') ?></span></div>
                <div class="flex justify-between"><span class="text-slate-400"><?= htmlspecialchars(__t('ppdb.payment.status', 'Status Pembayaran')) ?></span>
                    <span class="font-bold <?= $feePaid ? 'text-emerald-300' : 'text-rose-300' ?>"><?= $feePaid ? __t('ppdb.payment.paid_label', 'LUNAS') : __t('ppdb.payment.unpaid_label', 'BELUM DIBAYAR') ?></span>
                </div>
            </div>

            <?php if ($fee > 0 && !$feePaid): ?>
                <?php if (isMidtransConfigured($pdo)): ?>
                    <form method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="pay_registration_fee">
                        <input type="hidden" name="reg" value="<?= htmlspecialchars($regNo) ?>">
                        <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                        <button type="submit" class="w-full rounded-xl bg-amber-600 px-5 py-3 text-sm font-bold text-white hover:bg-amber-500"><?= htmlspecialchars(__t('ppdb.payment.pay_now', 'Bayar Online Sekarang (Midtrans)')) ?></button>
                    </form>
                    <p class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('ppdb.payment.pay_hint', 'Anda akan diarahkan ke halaman pembayaran aman Midtrans (QRIS / Virtual Account / e-wallet). Status lunas tercatat otomatis setelah pembayaran terverifikasi.')) ?></p>
                <?php else: ?>
                    <div class="rounded-xl border border-dashed border-amber-500/40 bg-amber-500/10 p-4 text-xs text-amber-200">
                        <?= htmlspecialchars(__t('ppdb.payment.counter_hint', 'Pembayaran online belum diaktifkan sekolah. Silakan bayar biaya pendaftaran langsung di loket PPDB/Tata Usaha.')) ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($feePaid): ?>
                <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs text-emerald-200">
                    <?= htmlspecialchars(__t('ppdb.payment.paid_hint', 'Biaya pendaftaran sudah lunas. Simpan kuitansi dari sekolah sebagai bukti.')) ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <p class="mt-6 text-center text-xs text-slate-500"><a href="ppdb.php" class="underline"><?= htmlspecialchars(__t('ppdb.payment.back_portal', 'Kembali ke Portal PPDB')) ?></a></p>
</main>
</body>
</html>
