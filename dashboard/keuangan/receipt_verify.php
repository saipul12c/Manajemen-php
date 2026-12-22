<?php
/**
 * Halaman Verifikasi Keaslian Kuitansi Pembayaran Digital
 * Memvalidasi token digital QR Code yang tertera pada Kuitansi Resmi Sekolah.
 */
declare(strict_types=1);

require_once __DIR__ . "/../../config/database.php";

$bill_id = isset($_GET['bill_id']) ? (int)$_GET['bill_id'] : 0;
$token   = trim($_GET['token'] ?? '');

$bill = null;
$is_verified = false;
$error_reason = "";

if ($bill_id > 0) {
    $stmt = $pdo->prepare("
        SELECT b.*, p.amount_paid, p.payment_method, p.payment_date, p.verified_at,
               u.name as student_name, u.nisn, u.gender, c.name as class_name,
               vf.name as verifier_name
        FROM student_bills b
        JOIN users u ON b.student_id = u.id
        LEFT JOIN classes c ON u.class_id = c.id
        LEFT JOIN (
            SELECT bill_id,
                   SUM(amount_paid) AS amount_paid,
                   GROUP_CONCAT(DISTINCT REPLACE(payment_method, '_', ' ') ORDER BY REPLACE(payment_method, '_', ' ') SEPARATOR ', ') AS payment_method,
                   MAX(payment_date) AS payment_date,
                   MAX(verified_at) AS verified_at,
                   CAST(SUBSTRING_INDEX(GROUP_CONCAT(verified_by ORDER BY id DESC SEPARATOR ','), ',', 1) AS UNSIGNED) AS verified_by
            FROM bill_payments
            WHERE status = 'diterima'
            GROUP BY bill_id
        ) p ON p.bill_id = b.id
        LEFT JOIN users vf ON p.verified_by = vf.id
        WHERE b.id = ?
    ");
    $stmt->execute([$bill_id]);
    $bill = $stmt->fetch();

    if (!$bill) {
        $error_reason = __t('keuangan.receipt_verify.err_not_registered', 'Nomor tagihan/kuitansi tidak terdaftar dalam pangkalan data resmi sekolah.');
    } elseif ($bill['status'] !== 'lunas') {
        $error_reason = __t('keuangan.receipt_verify.err_not_paid', 'Tagihan terkait belum dinyatakan LUNAS atau masih dalam proses verifikasi loket/gateway.');
    } else {
        $expected_token = generateDocumentHmac("RECEIPT|{$bill['id']}|{$bill['student_id']}|{$bill['amount']}", 32);
        if (empty($token) || !hash_equals($expected_token, strtoupper($token))) {
            $error_reason = __t('keuangan.receipt_verify.err_token', 'Token tanda tangan digital kuitansi tidak valid atau tidak disertakan. Dokumen berpotensi telah dimodifikasi.');
        } else {
            $is_verified = true;
        }
    }
} else {
    $error_reason = __t('keuangan.receipt_verify.err_params', 'Parameter verifikasi kuitansi tidak lengkap atau tidak valid.');
}

$school = getSchoolSettings($pdo);
$receipt_no = $bill ? ("KWT/" . date('Y/m', strtotime($bill['payment_date'] ?? 'now')) . "/" . str_pad((string)$bill['id'], 5, '0', STR_PAD_LEFT)) : '-';
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('keuangan.receipt_verify.page_title', 'Verifikasi Keaslian Kuitansi')) ?> - <?= htmlspecialchars($receipt_no) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased flex flex-col justify-between p-4 sm:p-8">

    <div class="max-w-xl mx-auto w-full my-auto">
        <!-- Logo Header -->
        <div class="text-center mb-6">
            <a href="../../index.php" class="inline-flex items-center gap-3 group">
                <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-gradient-to-tr from-blue-600 to-indigo-500 text-white font-bold text-xl shadow-lg shadow-blue-500/20 group-hover:scale-105 transition">
                    <i class="fa-solid fa-graduation-cap"></i>
                </div>
                <div class="text-left">
                    <span class="text-lg font-black tracking-tight text-white block"><?= htmlspecialchars(__t('keuangan.receipt_verify.portal_title', 'Portal Verifikasi Dokumen')) ?></span>
                    <span class="text-xs text-blue-400 font-semibold"><?= htmlspecialchars($school['school_name'] ?? __t('keuangan.receipt_verify.school_fallback', 'Sistem Manajemen Sekolah')) ?></span>
                </div>
            </a>
        </div>

        <?php if ($is_verified && $bill): ?>
            <!-- Card Valid -->
            <div class="rounded-3xl border border-emerald-500/40 bg-gradient-to-b from-slate-900 via-slate-900 to-emerald-950/30 p-6 sm:p-8 shadow-2xl backdrop-blur relative overflow-hidden">
                <div class="absolute -right-12 -top-12 h-40 w-40 rounded-full bg-emerald-500/10 blur-2xl"></div>

                <div class="text-center pb-6 border-b border-white/10">
                    <div class="inline-flex h-16 w-16 items-center justify-center rounded-2xl bg-emerald-500/20 text-emerald-400 text-3xl mb-3 shadow-inner">
                        <i class="fa-solid fa-circle-check"></i>
                    </div>
                    <span class="inline-block rounded-full bg-emerald-500/20 border border-emerald-500/30 px-3 py-1 text-xs font-bold text-emerald-300 uppercase tracking-widest mb-2">
                        <?= htmlspecialchars(__t('keuangan.receipt_verify.verified_badge', 'Dokumen Sah & Terverifikasi')) ?>
                    </span>
                    <h1 class="text-2xl font-black text-white"><?= htmlspecialchars(__t('keuangan.receipt_verify.valid_title', 'Kuitansi Pembayaran Asli')) ?></h1>
                    <p class="text-xs text-slate-400 mt-1">
                        <?= htmlspecialchars(__t('keuangan.receipt_verify.proof_no', 'Nomor Bukti:')) ?> <span class="font-mono text-emerald-400 font-bold"><?= htmlspecialchars($receipt_no) ?></span>
                    </p>
                </div>

                <div class="mt-6 space-y-4 text-xs sm:text-sm">
                    <div class="grid grid-cols-3 gap-2 py-2 border-b border-white/5">
                        <span class="text-slate-400"><?= htmlspecialchars(__t('keuangan.receipt_verify.student_name', 'Nama Siswa')) ?></span>
                        <span class="col-span-2 font-bold text-white"><?= htmlspecialchars($bill['student_name']) ?></span>
                    </div>

                    <div class="grid grid-cols-3 gap-2 py-2 border-b border-white/5">
                        <span class="text-slate-400"><?= htmlspecialchars(__t('keuangan.receipt_verify.nisn_class', 'NISN / Kelas')) ?></span>
                        <span class="col-span-2 font-mono text-slate-200"><?= htmlspecialchars($bill['nisn'] ?: '-') ?> (<?= htmlspecialchars(__t('keuangan.receipt_verify.class_label', 'Kelas')) ?> <?= htmlspecialchars($bill['class_name'] ?: __t('keuangan.receipt_verify.general', 'Umum')) ?>)</span>
                    </div>

                    <div class="grid grid-cols-3 gap-2 py-2 border-b border-white/5">
                        <span class="text-slate-400"><?= htmlspecialchars(__t('keuangan.receipt_verify.for_payment', 'Untuk Pembayaran')) ?></span>
                        <span class="col-span-2 font-semibold text-slate-200"><?= htmlspecialchars($bill['title']) ?> (<?= htmlspecialchars($bill['month_period'] ?: '-') ?>)</span>
                    </div>

                    <div class="grid grid-cols-3 gap-2 py-2 border-b border-white/5">
                        <span class="text-slate-400"><?= htmlspecialchars(__t('keuangan.receipt_verify.amount_paid', 'Nominal Lunas')) ?></span>
                        <span class="col-span-2 font-black text-emerald-400 text-base">
                            <?= formatRupiah($bill['amount']) ?>
                        </span>
                    </div>

                    <div class="grid grid-cols-3 gap-2 py-2 border-b border-white/5">
                        <span class="text-slate-400"><?= htmlspecialchars(__t('keuangan.receipt_verify.method_date', 'Metode & Tanggal')) ?></span>
                        <span class="col-span-2 text-slate-300 capitalize">
                            <?= str_replace('_', ' ', $bill['payment_method'] ?? __t('keuangan.receipt_verify.cash', 'Tunai')) ?> &bull; <?= date('d F Y', strtotime($bill['payment_date'] ?? $bill['paid_at'] ?? 'now')) ?>
                        </span>
                    </div>

                    <div class="grid grid-cols-3 gap-2 py-2">
                        <span class="text-slate-400"><?= htmlspecialchars(__t('keuangan.receipt_verify.officer', 'Petugas / Verifikator')) ?></span>
                        <span class="col-span-2 text-slate-300">
                            <?= htmlspecialchars($bill['verifier_name'] ?: __t('keuangan.receipt_verify.auto_system', 'Sistem Loket Otomatis TU')) ?>
                        </span>
                    </div>
                </div>

                <div class="mt-6 pt-4 border-t border-white/10 text-center">
                    <p class="text-[11px] text-slate-400 flex items-center justify-center gap-1.5">
                        <i class="fa-solid fa-shield-halved text-emerald-400"></i>
                        <?= htmlspecialchars(__t('keuangan.receipt_verify.crypto_note', 'Data ini tercatat secara kriptografis dalam Sistem Basis Data Resmi Sekolah.')) ?>
                    </p>
                </div>
            </div>

        <?php else: ?>
            <!-- Card Invalid -->
            <div class="rounded-3xl border border-rose-500/40 bg-gradient-to-b from-slate-900 via-slate-900 to-rose-950/30 p-6 sm:p-8 shadow-2xl backdrop-blur text-center">
                <div class="inline-flex h-16 w-16 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-400 text-3xl mb-3 shadow-inner">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <span class="inline-block rounded-full bg-rose-500/20 border border-rose-500/30 px-3 py-1 text-xs font-bold text-rose-300 uppercase tracking-widest mb-2">
                    <?= htmlspecialchars(__t('keuangan.receipt_verify.failed_badge', 'Verifikasi Gagal')) ?>
                </span>
                <h1 class="text-2xl font-black text-white"><?= htmlspecialchars(__t('keuangan.receipt_verify.invalid_title', 'Kuitansi Tidak Sah')) ?></h1>
                <p class="text-xs text-rose-300/80 mt-2 max-w-md mx-auto leading-relaxed">
                    <?= htmlspecialchars($error_reason) ?>
                </p>
                <div class="mt-6 pt-4 border-t border-white/10 text-[11px] text-slate-500">
                    <?= htmlspecialchars(__t('keuangan.receipt_verify.contact_note', 'Jika Anda merasa ini adalah kesalahan, harap hubungi Bendahara Tata Usaha sekolah dengan membawa bukti transfer fisik.')) ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Footer -->
        <div class="mt-8 text-center text-xs text-slate-400 flex flex-col sm:flex-row items-center justify-center gap-3">
            <a href="../../index.php" class="hover:text-white transition inline-flex items-center gap-1">
                <i class="fa-solid fa-house"></i> <?= htmlspecialchars(__t('keuangan.receipt_verify.home', 'Halaman Utama')) ?>
            </a>
            <span class="hidden sm:inline">&bull;</span>
            <a href="../keuangan/payments.php" class="hover:text-white transition inline-flex items-center gap-1">
                <i class="fa-solid fa-wallet"></i> <?= htmlspecialchars(__t('keuangan.receipt_verify.payment_portal', 'Portal Pembayaran')) ?>
            </a>
        </div>
    </div>

</body>
</html>
