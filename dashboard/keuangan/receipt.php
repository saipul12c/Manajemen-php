<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/mail_helper.php";

requireLogin();

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

$bill_id = isset($_GET['bill_id']) ? (int)$_GET['bill_id'] : 0;
if ($bill_id <= 0) {
    die(__t('keuangan.receipt.err_invalid_bill', 'ID Tagihan tidak valid.'));
}

// Ambil data tagihan & pembayaran
$stmt = $pdo->prepare("
    SELECT b.*, p.amount_paid, p.payment_method, p.payment_date, p.verified_at,
           u.name as student_name, u.nisn, u.gender, u.phone as student_phone, u.email as student_email, c.name as class_name,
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

if (!$bill || $bill['status'] !== 'lunas') {
    die(__t('keuangan.receipt.err_not_found', 'Bukti kuitansi tidak ditemukan atau tagihan belum dinyatakan lunas.'));
}

// Cek hak akses jika bukan admin/staf
if (!in_array($user_role, ['administrator', 'staf'], true)) {
    if ($user_role === 'siswa' && $bill['student_id'] != $user_id) {
        die(__t('keuangan.receipt.err_access_denied', 'Akses ditolak.'));
    } elseif ($user_role === 'orang_tua') {
        $stmt_check = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?");
        $stmt_check->execute([$user_id, $bill['student_id']]);
        if (!$stmt_check->fetch()) {
            die(__t('keuangan.receipt.err_access_denied', 'Akses ditolak.'));
        }
    } elseif ($user_role !== 'siswa') {
        die(__t('keuangan.receipt.err_access_denied', 'Akses ditolak.'));
    }
}

$school = getSchoolSettings($pdo);

// Token digital HMAC-SHA256 anti-pemalsuan untuk validasi publik QR Code
$receipt_token = generateDocumentHmac("RECEIPT|{$bill['id']}|{$bill['student_id']}|{$bill['amount']}", 32);
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
$proto = $is_https ? "https" : "http";
$host = getSafeHttpHost();
$current_dir = dirname($_SERVER['PHP_SELF'] ?? '/dashboard/keuangan');
$verify_url = "{$proto}://{$host}{$current_dir}/receipt_verify.php?bill_id={$bill['id']}&token={$receipt_token}";

// Fitur Kirim WhatsApp Slip Kuitansi ke Wali Siswa (Staf & Admin only)
$wa_message = "";
$wa_status = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_wa_receipt') {
    if (in_array($user_role, ['administrator', 'staf'], true) && validateCsrfToken()) {
        // Ambil kontak orang tua
        $stmt_p = $pdo->prepare("
            SELECT u_p.name, u_p.phone, u_p.email AS parent_email
            FROM parent_students ps
            JOIN users u_p ON ps.parent_id = u_p.id
            WHERE ps.student_id = ?
            LIMIT 1
        ");
        $stmt_p->execute([$bill['student_id']]);
        $parent = $stmt_p->fetch();

        $dest_phone = $parent['phone'] ?? $bill['student_phone'] ?? '';
        $dest_name  = $parent['name'] ?? __tf('keuangan.receipt.parent_fallback', ['name' => $bill['student_name']], 'Wali Murid :name');

        if (empty($dest_phone)) {
            $wa_message = __t('keuangan.receipt.wa_no_phone', 'Nomor WhatsApp wali murid maupun siswa belum terdaftar di sistem profil.');
            $wa_status = "error";
        } else {
            $receipt_no = "KWT/" . date('Y/m', strtotime($bill['payment_date'] ?? 'now')) . "/" . str_pad((string)$bill['id'], 5, '0', STR_PAD_LEFT);
            $msg_body = __tf('keuangan.receipt.wa_body', [
                'school' => $school['school_name'],
                'name' => $dest_name,
                'receipt_no' => $receipt_no,
                'student' => $bill['student_name'],
                'nisn' => $bill['nisn'],
                'title' => $bill['title'],
                'period' => $bill['month_period'] ?: __t('keuangan.receipt.current_year', 'Tahun Berjalan'),
                'amount' => formatRupiah($bill['amount']),
                'method' => strtoupper(str_replace('_', ' ', $bill['payment_method'] ?? __t('keuangan.receipt.cash', 'Tunai'))),
                'date' => date('d F Y', strtotime($bill['payment_date'] ?? 'now')),
                'verify_url' => $verify_url,
            ], "🧾 *BUKTI PEMBAYARAN PENDIDIKAN RESMI*\n"
                      . "*:school*\n\n"
                      . "Yth. Bpk/Ibu *:name*,\n"
                      . "Pembayaran tagihan pendidikan telah terverifikasi sah dengan rincian sbb:\n\n"
                      . "• *No. Kuitansi*: :receipt_no\n"
                      . "• *Nama Siswa*: :student (NISN: :nisn)\n"
                      . "• *Keperluan*: :title\n"
                      . "• *Periode*: :period\n"
                      . "• *Nominal Lunas*: :amount\n"
                      . "• *Metode*: :method\n"
                      . "• *Tanggal*: :date\n\n"
                      . "🔗 *Verifikasi Keaslian Kuitansi Digital*:\n"
                      . ":verify_url\n\n"
                      . "Simpan pesan ini sebagai bukti pembayaran yang sah. Terima kasih atas kerja samanya.\n\n"
                      . "- *Bendahara Sekolah*");

            $res_wa = sendWhatsAppNotification($pdo, $dest_phone, $dest_name, $msg_body, 'keuangan');
            logActivity($pdo, 'SEND_WA_RECEIPT', "Kirim kuitansi #{$bill['id']} ke $dest_phone ($dest_name)");

            // Saluran email pelengkap dengan isi kuitansi yang sama.
            $emailSent = 0;
            $emailDisabled = false;
            $receiptEmails = array_filter([
                $parent['parent_email'] ?? null,
                $bill['student_email'] ?? null,
            ]);
            foreach (array_unique($receiptEmails) as $receiptEmail) {
                $mailRes = sendTransactionalEmail($pdo, (string)$receiptEmail, __tf('keuangan.receipt.email_subject', ['title' => $bill['title']], 'Kuitansi Pembayaran - :title'), $msg_body, 'keuangan');
                if (!empty($mailRes['disabled'])) {
                    $emailDisabled = true;
                }
                if (!empty($mailRes['success'])) {
                    $emailSent++;
                }
            }

            if (!empty($res_wa['success'])) {
                $wa_message = __tf('keuangan.receipt.wa_sent', ['name' => $dest_name, 'phone' => $dest_phone], 'Kuitansi digital berhasil dikirim ke WhatsApp :name (:phone)!');
                if ($emailSent > 0) {
                    $wa_message .= ' ' . __tf('keuangan.receipt.wa_email_sent', ['count' => $emailSent], 'Email kuitansi juga terkirim ke :count alamat.');
                } elseif ($emailDisabled) {
                    $wa_message .= ' ' . __t('keuangan.receipt.wa_email_disabled', 'Email belum dikonfigurasi sekolah sehingga kuitansi hanya terkirim via WhatsApp.');
                }
                $wa_status = "success";
            } elseif (!empty($res_wa['disabled'])) {
                $wa_message = __t('keuangan.receipt.wa_disabled', 'WhatsApp belum dikonfigurasi sekolah sehingga kuitansi tidak terkirim via WhatsApp.')
                    . ($emailSent > 0 ? ' ' . __tf('keuangan.receipt.wa_email_fallback', ['count' => $emailSent], 'Kuitansi terkirim via email ke :count alamat.') : "");
                $wa_status = "error";
            } else {
                $wa_message = __t('keuangan.receipt.wa_failed', 'Pengiriman WhatsApp gagal. Periksa Panel Log WA untuk detailnya.');
                $wa_status = "error";
            }
        }
    }
}

// Helper fungsi terbilang sederhana
function terbilang($angka) {
    $angka = abs((int)$angka);
    $baca = ["", "Satu", "Dua", "Tiga", "Empat", "Lima", "Enam", "Tujuh", "Delapan", "Sembilan", "Sepuluh", "Sebelas"];
    $terbilang = "";
    if ($angka < 12) {
        $terbilang = " " . $baca[$angka];
    } else if ($angka < 20) {
        $terbilang = terbilang($angka - 10) . " Belas";
    } else if ($angka < 100) {
        $terbilang = terbilang(intval($angka / 10)) . " Puluh" . terbilang($angka % 10);
    } else if ($angka < 200) {
        $terbilang = " Seratus" . terbilang($angka - 100);
    } else if ($angka < 1000) {
        $terbilang = terbilang(intval($angka / 100)) . " Ratus" . terbilang($angka % 100);
    } else if ($angka < 2000) {
        $terbilang = " Seribu" . terbilang($angka - 1000);
    } else if ($angka < 1000000) {
        $terbilang = terbilang(intval($angka / 1000)) . " Ribu" . terbilang($angka % 1000);
    } else if ($angka < 1000000000) {
        $terbilang = terbilang(intval($angka / 1000000)) . " Juta" . terbilang($angka % 1000000);
    }
    return trim($terbilang);
}

$receipt_no = "KWT/" . date('Y/m', strtotime($bill['payment_date'] ?? 'now')) . "/" . str_pad((string)$bill['id'], 5, '0', STR_PAD_LEFT);
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__tf('keuangan.receipt.page_title', ['no' => $receipt_no], 'Kuitansi Pembayaran #:no')) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <style>
        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .no-print { display: none !important; }
            body { background: white !important; color: black !important; padding: 0 !important; }
            .receipt-box { border: 2px solid #000 !important; box-shadow: none !important; }
        }
    </style>
</head>
<body class="bg-slate-100 min-h-screen p-4 sm:p-8 flex flex-col items-center font-sans antialiased text-slate-800">

    <!-- Notifikasi Alert WhatsApp -->
    <?php if ($wa_message !== ''): ?>
        <div class="w-full max-w-3xl mb-4 no-print flex items-center gap-3 rounded-2xl p-4 border <?= $wa_status === 'success' ? 'bg-emerald-50 border-emerald-300 text-emerald-800' : 'bg-rose-50 border-rose-300 text-rose-800' ?>">
            <i class="fa-solid <?= $wa_status === 'success' ? 'fa-circle-check text-emerald-600' : 'fa-circle-exclamation text-rose-600' ?> text-lg"></i>
            <div class="flex-1 text-sm font-semibold"><?= htmlspecialchars($wa_message) ?></div>
            <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-slate-700 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
    <?php endif; ?>

    <!-- Action Bar -->
    <div class="w-full max-w-3xl mb-4 flex items-center justify-between no-print gap-2 flex-wrap">
        <a href="payments.php" class="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 shadow-sm transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('keuangan.receipt.back', 'Kembali ke Keuangan')) ?>
        </a>

        <div class="flex items-center gap-2">
            <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('keuangan.receipt.confirm_send_wa', 'Kirimkan salinan kuitansi digital ini langsung ke WhatsApp nomor wali murid?')), ENT_QUOTES, 'UTF-8') ?>);">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send_wa_receipt">
                    <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-sm font-bold text-white shadow-md transition cursor-pointer">
                        <i class="fa-brands fa-whatsapp text-base"></i> <?= htmlspecialchars(__t('keuangan.receipt.btn_send_wa', 'Kirim ke WA Wali')) ?>
                    </button>
                </form>
            <?php endif; ?>

            <button onclick="window.print()" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2 text-sm font-bold text-white shadow-md hover:bg-blue-700 transition cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('keuangan.receipt.btn_print', 'Cetak Kuitansi')) ?>
            </button>
        </div>
    </div>

    <!-- Official Receipt Sheet -->
    <div class="receipt-box w-full max-w-3xl rounded-2xl border-2 border-slate-300 bg-white p-6 sm:p-10 shadow-xl space-y-6">
        
        <!-- Header Kop Sekolah -->
        <div class="flex items-center gap-4 border-b-2 border-slate-800 pb-4">
            <?php 
                $clean_rcp_logo = !empty($school['school_logo']) ? resolveAssetUrl($school['school_logo'], '../../') : '';
                $rcp_logo_exists = !empty($clean_rcp_logo) && (strpos($clean_rcp_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school['school_logo'])));
            ?>
            <?php if ($rcp_logo_exists): ?>
                <img src="<?= htmlspecialchars($clean_rcp_logo) ?>" alt="<?= htmlspecialchars(__t('keuangan.receipt.logo_alt', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 object-contain shrink-0">
            <?php else: ?>
                <div class="flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-600 text-white text-2xl font-extrabold shadow-md shrink-0">
                    <i class="fa-solid fa-graduation-cap"></i>
                </div>
            <?php endif; ?>
            <div class="flex-1">
                <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-900 leading-tight">
                    <?= htmlspecialchars($school['school_name']) ?>
                </h1>
                <p class="text-xs text-slate-600 mt-0.5">
                    <?= htmlspecialchars($school['school_address']) ?>
                </p>
                <p class="text-xs text-slate-500">
                    <?= htmlspecialchars(__tf('keuangan.receipt.contact_line', ['phone' => $school['school_phone'], 'email' => $school['school_email']], 'Telepon: :phone | Email: :email')) ?>
                </p>
            </div>
            <div class="text-right shrink-0">
                <span class="inline-block rounded-lg border-2 border-emerald-600 px-3 py-1 text-xs font-black uppercase tracking-widest text-emerald-700">
                    <?= htmlspecialchars(__t('keuangan.receipt.status_paid', 'LUNAS')) ?>
                </span>
            </div>
        </div>

        <!-- Receipt Title & Number -->
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 border-b border-slate-200 pb-3">
            <div>
                <h2 class="text-lg font-bold text-slate-900 uppercase tracking-wide">
                    <?= htmlspecialchars(__t('keuangan.receipt.doc_title', 'BUKTI PEMBAYARAN PENDIDIKAN (KUITANSI)')) ?>
                </h2>
                <p class="text-xs text-slate-500"><?= htmlspecialchars(__t('keuangan.receipt.no_proof', 'No. Bukti:')) ?> <strong class="text-slate-800 font-mono"><?= $receipt_no ?></strong></p>
            </div>
            <div class="text-xs text-slate-600 sm:text-right">
                <div><?= htmlspecialchars(__t('keuangan.receipt.payment_date', 'Tanggal Pembayaran:')) ?> <strong><?= date('d F Y', strtotime($bill['payment_date'] ?? 'now')) ?></strong></div>
                <div><?= htmlspecialchars(__t('keuangan.receipt.method', 'Metode:')) ?> <strong class="capitalize"><?= str_replace('_', ' ', $bill['payment_method'] ?? __t('keuangan.receipt.cash', 'Tunai')) ?></strong></div>
            </div>
        </div>

        <!-- Details Grid -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm bg-slate-50 rounded-xl p-4 border border-slate-200">
            <div class="space-y-1.5">
                <div class="text-xs text-slate-500 uppercase tracking-wider font-semibold"><?= htmlspecialchars(__t('keuangan.receipt.received_from', 'Telah Diterima Dari:')) ?></div>
                <div class="text-base font-bold text-slate-900"><?= htmlspecialchars($bill['student_name']) ?></div>
                <div class="text-xs text-slate-600"><?= htmlspecialchars(__t('keuangan.receipt.nisn', 'Nomor Induk Siswa (NISN):')) ?> <strong><?= htmlspecialchars($bill['nisn'] ?: '-') ?></strong></div>
                <div class="text-xs text-slate-600"><?= htmlspecialchars(__t('keuangan.receipt.class', 'Rombongan Belajar:')) ?> <strong><?= htmlspecialchars(__t('keuangan.receipt.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($bill['class_name'] ?: __t('keuangan.receipt.general', 'Umum')) ?></strong></div>
            </div>

            <div class="space-y-1.5 sm:text-right">
                <div class="text-xs text-slate-500 uppercase tracking-wider font-semibold"><?= htmlspecialchars(__t('keuangan.receipt.for_purpose', 'Untuk Keperluan:')) ?></div>
                <div class="text-base font-bold text-slate-900"><?= htmlspecialchars($bill['title']) ?></div>
                <div class="text-xs text-slate-600"><?= htmlspecialchars(__t('keuangan.receipt.period', 'Periode:')) ?> <strong><?= htmlspecialchars($bill['month_period'] ?: __t('keuangan.receipt.default_period', 'Tahun Ajaran 2026/2027')) ?></strong></div>
                <div class="text-xs text-slate-600"><?= htmlspecialchars(__t('keuangan.receipt.tx_status', 'Status Transaksi:')) ?> <strong class="text-emerald-700"><?= htmlspecialchars(__t('keuangan.receipt.verified_valid', 'Terverifikasi Sah')) ?></strong></div>
            </div>
        </div>

        <!-- Total Box -->
        <div class="rounded-xl border-2 border-slate-900 bg-slate-900 text-white p-4 flex flex-col sm:flex-row items-center justify-between gap-3">
            <div>
                <span class="text-xs uppercase tracking-wider text-slate-400 font-semibold"><?= htmlspecialchars(__t('keuangan.receipt.amount_paid', 'Jumlah Pembayaran:')) ?></span>
                <div class="text-2xl sm:text-3xl font-black text-emerald-400">
                    <?= formatRupiah($bill['amount']) ?>
                </div>
            </div>
            <div class="text-xs sm:text-right text-slate-300 italic">
                <?= htmlspecialchars(__t('keuangan.receipt.in_words', 'Terbilang:')) ?> <strong>"<?= terbilang($bill['amount']) ?> Rupiah"</strong>
            </div>
        </div>

        <!-- Signatures & Verification -->
        <div class="flex flex-col sm:flex-row justify-between items-end gap-6 pt-4">
            <!-- Penyetor -->
            <div class="text-center sm:text-left">
                <p class="text-xs text-slate-500 mb-1"><?= htmlspecialchars(__t('keuangan.receipt.depositor_sign', 'Tanda Tangan Penyetor / Wali:')) ?></p>
                <div class="h-16 flex items-end">
                    <p class="text-xs font-bold text-slate-900 underline">( <?= htmlspecialchars($bill['student_name']) ?> )</p>
                </div>
                <p class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__tf('keuangan.receipt.student_meta', ['nisn' => $bill['nisn'] ?? '-', 'class' => $bill['class_name'] ?? '-'], 'NISN: :nisn • Kelas: :class')) ?></p>
            </div>

            <!-- Bendahara Sekolah Resmi -->
            <div>
                <?= renderOfficialSignatureHtml($pdo, 'treasurer', [
                    'doc_type' => 'KUITANSI_SPP',
                    'doc_num' => $receipt_no,
                    'doc_title' => __t('keuangan.receipt.signature_doc_title', 'Kuitansi Pembayaran Tagihan Sekolah'),
                    'student_name' => $bill['student_name']
                ]) ?>
            </div>
        </div>

        <!-- Receipt Footer Note -->
        <div class="border-t border-slate-200 pt-3 flex items-center justify-between gap-4 text-[10px] text-slate-400">
            <div class="text-left">
                <?= htmlspecialchars(__t('keuangan.receipt.footer_note', '* Kuitansi ini dicetak secara sah melalui Sistem Manajemen-PHP Sekolah dan merupakan bukti pembayaran resmi yang tidak dapat disanggah. Token Verifikasi:')) ?> <span class="font-mono text-slate-600"><?= htmlspecialchars($receipt_token) ?></span>
            </div>
            <div id="receiptQrCode" class="shrink-0"></div>
        </div>

    </div>

    <!-- Script Generate QR Code -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            new QRCode(document.getElementById("receiptQrCode"), {
                text: "<?= addslashes($verify_url) ?>",
                width: 90,
                height: 90,
                colorDark : "#0f172a",
                colorLight : "#ffffff",
                correctLevel : QRCode.CorrectLevel.M
            });
        });
    </script>

</body>
</html>
