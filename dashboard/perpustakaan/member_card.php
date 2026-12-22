<?php
/**
 * Kartu Anggota Perpustakaan Digital (Digital Library Card)
 * Fasilitas kartu identitas anggota perpustakaan dengan QR Code & Barcode terintegrasi.
 * Menjamin setiap siswa yang terdaftar resmi di sekolah otomatis memiliki kartu perpustakaan aktif.
 * Mendukung verifikasi publik saat QR code dipindai oleh kamera smartphone tanpa perlu login.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

$verify_param = trim($_GET['verify'] ?? $_GET['code'] ?? '');
$is_public_verify = !empty($verify_param);
$is_logged_in = isset($_SESSION['user_id']);

if (!$is_public_verify && !$is_logged_in) {
    requireLogin();
}

$user_id   = $is_logged_in ? (int) $_SESSION['user_id'] : 0;
$user_role = $is_logged_in ? $_SESSION['user_role'] : 'tamu';
$page_title = __t('perpus.card.page_title', 'Kartu Anggota Perpustakaan Digital');

$is_librarian = in_array($user_role, ['administrator', 'staf'], true);

// Ambil data identitas sekolah dari pengaturan
$school_name = getSetting($pdo, 'school_name', 'SMA Bina Bangsa Mandiri');
$school_phone = getSetting($pdo, 'school_phone', '(021) 7890-1234');
$school_address = getSetting($pdo, 'school_address', 'Jl. Pendidikan No. 45, Jakarta Selatan');

// Tentukan ID anggota yang akan ditampilkan
$target_user_id = $user_id;

if ($is_public_verify) {
    // Mode verifikasi publik melalui scan QR / kode anggota
    if (preg_match('/LIB-[A-Z]+-(\d+)/i', $verify_param, $m)) {
        $target_user_id = (int)$m[1];
    } elseif (is_numeric($verify_param)) {
        $target_user_id = (int)$verify_param;
    } else {
        $stmt_find = $pdo->prepare("SELECT id FROM users WHERE nisn = ? OR username = ? LIMIT 1");
        $stmt_find->execute([$verify_param, $verify_param]);
        $target_user_id = (int)($stmt_find->fetchColumn() ?: 0);
    }
} elseif ($user_role === 'orang_tua') {
    // Jika orang tua, ambil kartu anaknya
    $stmt_c = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? LIMIT 1");
    $stmt_c->execute([$user_id]);
    $child_id = $stmt_c->fetchColumn();
    if ($child_id) {
        $target_user_id = (int)$child_id;
    }
} elseif ($is_librarian && isset($_GET['user_id']) && (int)$_GET['user_id'] > 0) {
    // Petugas/Admin dapat memilih kartu siswa/guru siapapun
    $target_user_id = (int)$_GET['user_id'];
}

// Ambil data user anggota
$stmt_member = $pdo->prepare("
    SELECT u.*, c.name as class_name,
           (SELECT COUNT(*) FROM library_loans WHERE user_id = u.id AND status = 'dipinjam') as active_loans_count,
           (SELECT COUNT(*) FROM library_loans WHERE user_id = u.id AND status = 'kembali') as total_returned_count
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE u.id = ?
");
$stmt_member->execute([$target_user_id]);
$member = $stmt_member->fetch();

if (!$member && $user_id > 0) {
    // Fallback jika tidak ditemukan dan user login
    $stmt_member->execute([$user_id]);
    $member = $stmt_member->fetch();
}

// Daftar user untuk dropdown petugas
$member_options = [];
if ($is_librarian) {
    $member_options = $pdo->query("
        SELECT u.id, u.name, u.role, u.nisn, c.name as class_name 
        FROM users u 
        LEFT JOIN classes c ON u.class_id = c.id 
        WHERE u.role IN ('siswa', 'guru', 'staf')
        ORDER BY u.role ASC, u.name ASC 
        LIMIT 200
    ")->fetchAll();
}

// Format kode kartu anggota: LIB-[ROLE]-[ID 5 DIGIT]
$member_code = $member ? sprintf("LIB-%s-%05d", strtoupper(substr($member['role'] ?? 'MBR', 0, 3)), (int)$member['id']) : 'LIB-SIS-00000';

// JIKA MODE VERIFIKASI PUBLIK DAN BELUM LOGIN, TAMPILKAN STANDALONE VERIFICATION LAYOUT
if ($is_public_verify && !$is_logged_in):
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('perpus.card.verify_title', 'Verifikasi Kartu Anggota Perpustakaan')) ?> - <?= htmlspecialchars($school_name) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .font-mono { font-family: 'JetBrains Mono', monospace; }
        .id-card-aspect { width: 100%; max-width: 440px; min-height: 275px; }
        @media print {
            body * { visibility: hidden; }
            #printableCardArea, #printableCardArea * { visibility: visible; }
            #printableCardArea { position: absolute; left: 0; top: 0; width: 100%; margin: 0; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col justify-between p-4 sm:p-6">
    <div class="max-w-4xl mx-auto w-full space-y-6">
        
        <!-- Header Navigasi Publik -->
        <div class="flex items-center justify-between border-b border-white/10 pb-4 no-print">
            <a href="../../perpustakaan.php" class="flex items-center gap-2.5 text-white hover:text-teal-400 transition">
                <i class="fa-solid fa-arrow-left"></i>
                <span class="text-xs sm:text-sm font-bold"><?= htmlspecialchars(__t('perpus.card.open_catalog', 'Katalog Perpustakaan Terbuka')) ?></span>
            </a>
            <a href="../../auth/login.php" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-3.5 py-1.5 text-xs font-bold text-white transition">
                <i class="fa-solid fa-arrow-right-to-bracket mr-1"></i> <?= htmlspecialchars(__t('perpus.card.member_login', 'Login Anggota')) ?>
            </a>
        </div>

        <?php if (!$member): ?>
            <!-- Jika tidak ditemukan -->
            <div class="rounded-3xl border border-rose-500/30 bg-rose-500/10 p-8 text-center space-y-4">
                <div class="h-16 w-16 mx-auto rounded-2xl bg-rose-500/20 text-rose-400 flex items-center justify-center text-3xl">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <h2 class="text-xl font-bold text-white"><?= htmlspecialchars(__t('perpus.card.not_found', 'Kartu Anggota Tidak Ditemukan')) ?></h2>
                <p class="text-xs sm:text-sm text-slate-400 max-w-md mx-auto">
                    <?= htmlspecialchars(__t('perpus.card.not_found_pre', 'Kode verifikasi')) ?> <strong><?= htmlspecialchars($verify_param) ?></strong> <?= htmlspecialchars(__t('perpus.card.not_found_post', 'tidak terdaftar dalam basis data resmi sekolah atau telah dinonaktifkan.')) ?>
                </p>
                <div class="pt-2">
                    <a href="../../perpustakaan.php" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-5 py-2.5 text-xs font-bold text-white transition">
                        <?= htmlspecialchars(__t('perpus.card.back_catalog', 'Kembali ke Katalog')) ?>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <!-- Status Banner Verifikasi Sah -->
            <div class="rounded-3xl border border-emerald-500/40 bg-gradient-to-r from-emerald-950/50 via-slate-900 to-slate-900 p-5 shadow-2xl flex flex-col sm:flex-row items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="h-12 w-12 rounded-2xl bg-emerald-500/20 text-emerald-400 flex items-center justify-center text-2xl border border-emerald-500/30 shrink-0">
                        <i class="fa-solid fa-shield-check"></i>
                    </div>
                    <div>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 uppercase tracking-wider mb-1">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                            <?= htmlspecialchars(__t('perpus.card.verified_badge', 'Terverifikasi Resmi')) ?>
                        </span>
                        <h2 class="text-base sm:text-lg font-black text-white"><?= htmlspecialchars(__t('perpus.card.verified_heading', 'Kartu Anggota Perpustakaan Asli & Aktif')) ?></h2>
                        <p class="text-xs text-slate-400 mt-0.5">
                            <?= htmlspecialchars(__t('perpus.card.registered_at', 'Anggota terdaftar resmi di')) ?> <strong><?= htmlspecialchars($school_name) ?></strong>.
                        </p>
                    </div>
                </div>
                <button onclick="window.print()" class="rounded-xl bg-white/10 hover:bg-white/20 border border-white/10 px-4 py-2 text-xs font-bold text-white transition flex items-center gap-1.5 shrink-0 no-print cursor-pointer">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('perpus.card.print_doc', 'Cetak Dokumen')) ?>
                </button>
            </div>

            <!-- Card Front & Back Render -->
            <div id="printableCardArea" class="flex flex-col lg:flex-row items-center justify-center gap-8 py-4">
                <!-- SISI DEPAN -->
                <div class="id-card-aspect relative overflow-hidden rounded-3xl border border-teal-500/30 bg-gradient-to-br from-slate-900 via-slate-950 to-teal-950 p-6 text-white shadow-2xl shadow-teal-950/50">
                    <div class="absolute -right-8 -top-8 h-40 w-40 rounded-full bg-teal-500/10 blur-2xl pointer-events-none"></div>
                    <div class="absolute -left-8 -bottom-8 h-40 w-40 rounded-full bg-blue-500/10 blur-2xl pointer-events-none"></div>
                    <i class="fa-solid fa-book-open-reader absolute right-3 bottom-3 text-7xl text-white/[0.03] pointer-events-none"></i>

                    <div class="flex items-center justify-between border-b border-white/10 pb-3 mb-4">
                        <div class="flex items-center gap-3">
                            <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-tr from-teal-500 to-emerald-400 text-slate-950 font-black shadow-md shadow-teal-500/20">
                                <i class="fa-solid fa-school text-lg"></i>
                            </div>
                            <div>
                                <div class="text-[10px] font-bold uppercase tracking-wider text-teal-400"><?= htmlspecialchars(__t('perpus.card.digital_library', 'PERPUSTAKAAN DIGITAL')) ?></div>
                                <div class="text-xs sm:text-sm font-black text-white leading-tight"><?= htmlspecialchars($school_name) ?></div>
                            </div>
                        </div>
                        <div class="text-right">
                            <span class="inline-flex items-center gap-1 rounded-full border border-teal-400/30 bg-teal-400/10 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-widest text-teal-300">
                                <i class="fa-solid fa-circle text-[6px] text-teal-400 animate-pulse"></i> <?= htmlspecialchars(__t('perpus.card.active', 'AKTIF')) ?>
                            </span>
                        </div>
                    </div>

                    <div class="flex items-start gap-4">
                        <div class="relative flex-shrink-0">
                            <div class="h-20 w-20 rounded-2xl border-2 border-teal-400/40 bg-slate-800 p-0.5 shadow-lg overflow-hidden flex items-center justify-center">
                                <?php if (!empty($member['avatar']) && file_exists(__DIR__ . '/../../' . $member['avatar'])): ?>
                                    <img src="../../<?= htmlspecialchars($member['avatar']) ?>" alt="<?= htmlspecialchars(__t('perpus.card.photo_alt', 'Foto'), ENT_QUOTES, 'UTF-8') ?>" class="h-full w-full object-cover rounded-xl">
                                <?php else: ?>
                                    <div class="h-full w-full rounded-xl bg-gradient-to-br from-teal-600/40 to-blue-600/40 flex items-center justify-center text-teal-200 text-2xl font-bold">
                                        <?= strtoupper(mb_substr($member['name'] ?? 'M', 0, 1)) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="mt-1 text-center">
                                <span class="inline-block rounded px-1.5 py-0.5 text-[9px] font-black uppercase tracking-wider bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                    <?= htmlspecialchars(strtoupper($member['role'] ?? 'SISWA')) ?>
                                </span>
                            </div>
                        </div>

                        <div class="flex-1 min-w-0 space-y-1">
                            <div class="text-base font-extrabold text-white truncate" title="<?= htmlspecialchars($member['name']) ?>">
                                <?= htmlspecialchars($member['name']) ?>
                            </div>
                            <div class="text-xs text-slate-300 flex items-center gap-2">
                                <span class="font-mono text-[11px] text-teal-300 font-bold"><?= htmlspecialchars($member_code) ?></span>
                            </div>
                            <?php if (!empty($member['nisn'])): ?>
                                <div class="text-[11px] text-slate-400">
                                    <?= htmlspecialchars(__t('perpus.card.nisn', 'NISN:')) ?> <span class="font-mono text-slate-200"><?= htmlspecialchars($member['nisn']) ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($member['class_name'])): ?>
                                <div class="text-[11px] text-slate-400">
                                    <?= htmlspecialchars(__t('perpus.card.class', 'Kelas:')) ?> <span class="text-slate-200 font-semibold"><?= htmlspecialchars($member['class_name']) ?></span>
                                </div>
                            <?php endif; ?>
                            <div class="text-[10px] text-slate-400 pt-0.5">
                                <?= htmlspecialchars(__t('perpus.card.status', 'Status:')) ?> <strong class="text-emerald-400"><?= htmlspecialchars(__t('perpus.card.registered', 'Terdaftar Resmi')) ?></strong>
                            </div>
                        </div>

                        <div class="flex flex-col items-center flex-shrink-0">
                            <div id="memberQrCode" class="bg-white p-1 rounded-xl shadow-md"></div>
                            <span class="text-[8px] font-mono text-slate-400 mt-1 uppercase"><?= htmlspecialchars(__t('perpus.card.scan_staff', 'Scan Petugas')) ?></span>
                        </div>
                    </div>

                    <div class="mt-4 pt-2 border-t border-white/10 flex flex-col items-center justify-center bg-white/5 rounded-xl px-2 py-1">
                        <svg id="memberBarcode" class="max-w-full h-9"></svg>
                    </div>
                </div>

                <!-- SISI BELAKANG -->
                <div class="id-card-aspect relative overflow-hidden rounded-3xl border border-white/10 bg-slate-900/90 p-6 text-slate-300 shadow-2xl flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between border-b border-white/10 pb-2 mb-3">
                            <span class="text-xs font-bold text-white uppercase tracking-wider flex items-center gap-1.5">
                                <i class="fa-solid fa-scale-balanced text-teal-400"></i> <?= htmlspecialchars(__t('perpus.card.rules_title', 'KETENTUAN ANGGOTA PERPUSTAKAAN')) ?>
                            </span>
                            <span class="text-[10px] text-slate-400 font-mono"><?= htmlspecialchars($member_code) ?></span>
                        </div>

                        <ol class="text-[10px] space-y-1.5 text-slate-300 leading-relaxed list-decimal list-inside">
                            <li><?= htmlspecialchars(__t('perpus.card.rule1_pre', 'Kartu ini adalah identitas resmi anggota Perpustakaan')) ?> <strong><?= htmlspecialchars($school_name) ?></strong>.</li>
                            <li><?= htmlspecialchars(__t('perpus.card.rule2_public', 'Setiap siswa yang terdaftar resmi otomatis berhak meminjam koleksi buku.')) ?></li>
                            <li><?= htmlspecialchars(__t('perpus.card.rule3', 'Wajib dibawa saat berkunjung, meminjam, atau mengembalikan koleksi buku.')) ?></li>
                            <li><?= htmlspecialchars(__t('perpus.card.rule4', 'Maksimal peminjaman mandiri 2-3 buku dengan durasi pinjam 7 hari kalender.')) ?></li>
                            <li><?= htmlspecialchars(__t('perpus.card.rule5_pre', 'Denda keterlambatan berlaku')) ?> <strong>Rp 1.000 / <?= htmlspecialchars(__t('perpus.card.per_day', 'hari keterlambatan')) ?></strong> <?= htmlspecialchars(__t('perpus.card.rule5_post', 'per buku.')) ?></li>
                            <li><?= htmlspecialchars(__t('perpus.card.rule6', 'Dilarang memindahtangankan kartu anggota ini kepada orang lain.')) ?></li>
                        </ol>
                    </div>

                    <div class="pt-3 border-t border-white/10 flex items-end justify-between text-[9px] text-slate-400">
                        <div>
                            <div><?= htmlspecialchars($school_address) ?></div>
                            <div><?= htmlspecialchars(__t('perpus.card.phone', 'Telp:')) ?> <?= htmlspecialchars($school_phone) ?></div>
                        </div>
                        <div class="text-right">
                            <div class="italic text-[8px] text-slate-500"><?= htmlspecialchars(__t('perpus.card.digital_sign', 'Ttd / Stempel Digital')) ?></div>
                            <div class="font-bold text-white mt-1"><?= htmlspecialchars(__t('perpus.card.head_librarian', 'Kepala Perpustakaan')) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Detail Verifikasi Keanggotaan -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 no-print">
                <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
                    <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.card.active_loans', 'Pinjaman Aktif')) ?></span>
                    <p class="text-2xl font-black text-white mt-1"><?= htmlspecialchars(__tf('perpus.card.book_count', ['count' => (int)($member['active_loans_count'] ?? 0)], ':count Buku')) ?></p>
                    <span class="text-[11px] text-teal-400"><?= htmlspecialchars(__t('perpus.card.within_loan', 'Dalam masa pinjam')) ?></span>
                </div>
                <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
                    <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.card.return_history', 'Riwayat Pengembalian')) ?></span>
                    <p class="text-2xl font-black text-emerald-400 mt-1"><?= htmlspecialchars(__tf('perpus.card.book_count', ['count' => (int)($member['total_returned_count'] ?? 0)], ':count Buku')) ?></p>
                    <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('perpus.card.returned_on_time', 'Telah dikembalikan tepat waktu')) ?></span>
                </div>
                <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
                    <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.card.access_rights', 'Hak Akses Sirkulasi')) ?></span>
                    <p class="text-lg font-bold text-teal-300 mt-1"><?= htmlspecialchars(__t('perpus.card.access_valid', 'Aktif & Sah')) ?></p>
                    <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('perpus.card.access_desc', 'Peminjaman, Booking & E-Book')) ?></span>
                </div>
            </div>
        <?php endif; ?>

    </div>

    <script>
    document.addEventListener("DOMContentLoaded", function() {
        const memberCode = <?= json_encode($member_code) ?>;
        
        try {
            JsBarcode("#memberBarcode", memberCode, {
                format: "CODE128",
                lineColor: "#ffffff",
                width: 1.5,
                height: 32,
                displayValue: true,
                fontSize: 10,
                textMargin: 2,
                background: "transparent"
            });
        } catch (e) {}

        try {
            const qrContainer = document.getElementById("memberQrCode");
            if (qrContainer) {
                qrContainer.innerHTML = "";
                const curUrl = new URL(window.location.href);
                curUrl.search = '?verify=' + encodeURIComponent(memberCode);
                new QRCode(qrContainer, {
                    text: curUrl.toString(),
                    width: 64,
                    height: 64,
                    colorDark : "#0f172a",
                    colorLight : "#ffffff",
                    correctLevel : QRCode.CorrectLevel.M
                });
            }
        } catch (e) {}
    });
    </script>
</body>
</html>
<?php
exit;
endif;

// =========================================================
// JIKA LOGIN NORMAL (DASHBOARD INTERNAL)
// =========================================================
include __DIR__ . "/../includes/header.php";
?>

<!-- Library Barcode & QR CDN -->
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>

<style>
@media print {
    body * {
        visibility: hidden;
    }
    #printableCardArea, #printableCardArea * {
        visibility: visible;
    }
    #printableCardArea {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
        margin: 0;
        padding: 5mm;
        background: transparent !important;
    }
    .no-print {
        display: none !important;
    }
    .print-card-wrapper {
        box-shadow: none !important;
        border: 1px solid #cbd5e1 !important;
        page-break-inside: avoid;
    }
}

/* Card Styling Dimensions CR80 (Credit Card Size 85.6mm x 53.98mm ratio approx 1.586) */
.id-card-aspect {
    width: 100%;
    max-width: 440px;
    min-height: 275px;
}
</style>

<div class="space-y-6">

    <!-- Sub Navigasi Modul Perpustakaan -->
    <div class="no-print">
        <?php include __DIR__ . "/_nav.php"; ?>
    </div>

    <!-- Jaminan Otomatisasi Kartu Siswa -->
    <div class="rounded-2xl border border-teal-500/30 bg-gradient-to-r from-teal-950/40 via-slate-900 to-slate-900 p-4 no-print flex flex-col sm:flex-row items-center justify-between gap-4">
        <div class="flex items-center gap-3.5">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-500/20 text-teal-400 text-lg border border-teal-500/30">
                <i class="fa-solid fa-id-card-clip"></i>
            </span>
            <div>
                <div class="flex items-center gap-2">
                    <span class="text-xs font-bold text-teal-300"><?= htmlspecialchars(__t('perpus.card.auto_access', 'Hak Akses Anggota Otomatis')) ?></span>
                    <span class="rounded px-1.5 py-0.2 text-[9px] font-bold bg-teal-500/20 text-teal-300 border border-teal-500/30 uppercase"><?= htmlspecialchars(__t('perpus.card.registered_student', 'Siswa Terdaftar')) ?></span>
                </div>
                <p class="text-xs text-slate-300 mt-0.5">
                    <?= htmlspecialchars(__t('perpus.card.auto_access_pre', 'Setiap siswa yang terdaftar resmi di sekolah')) ?> <strong><?= htmlspecialchars(__t('perpus.card.auto_access_mid', 'otomatis memiliki kartu perpustakaan aktif')) ?></strong> <?= htmlspecialchars(__t('perpus.card.auto_access_post', 'ini tanpa perlu mendaftar ulang.')) ?>
                </p>
            </div>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <a href="../../perpustakaan.php" target="_blank" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 text-xs font-semibold text-slate-200 transition flex items-center gap-1.5">
                <i class="fa-solid fa-globe text-teal-400"></i> <?= htmlspecialchars(__t('perpus.card.public_catalog', 'Katalog Publik')) ?>
            </a>
        </div>
    </div>

    <!-- Header Section -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 no-print">
        <div>
            <div class="inline-flex items-center gap-2 rounded-full border border-teal-500/20 bg-teal-500/10 px-3 py-1 text-xs font-semibold text-teal-400 mb-2">
                <i class="fa-solid fa-id-card"></i> <?= htmlspecialchars(__t('perpus.card.digital_identity', 'Identitas Digital Perpustakaan')) ?>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white"><?= htmlspecialchars(__t('perpus.card.heading', 'Kartu Anggota Perpustakaan')) ?></h1>
            <p class="text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('perpus.card.subtitle', 'Kartu identitas resmi peminjaman buku perpustakaan lengkap dengan Barcode & QR Code verifikasi kilat.')) ?>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <button onclick="window.print()" 
                    class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2 text-xs sm:text-sm font-bold text-white shadow-lg shadow-teal-600/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('perpus.card.print_physical', 'Cetak Kartu Fisik')) ?>
            </button>
            <a href="books.php" 
               class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs sm:text-sm font-semibold text-slate-200 transition flex items-center gap-1.5">
                <i class="fa-solid fa-book-bookmark"></i> <?= htmlspecialchars(__t('perpus.card.explore_books', 'Jelajah Buku')) ?>
            </a>
        </div>
    </div>

    <!-- Selector Anggota untuk Pustakawan / Administrator -->
    <?php if ($is_librarian): ?>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur no-print">
            <form method="GET" action="member_card.php" class="flex flex-col sm:flex-row items-center gap-3">
                <div class="w-full sm:w-auto text-xs font-semibold text-slate-300 whitespace-nowrap flex items-center gap-2">
                    <i class="fa-solid fa-user-gear text-teal-400"></i> <?= htmlspecialchars(__t('perpus.card.select_member', 'Pilih Anggota:')) ?>
                </div>
                <div class="flex-1 w-full">
                    <select name="user_id" onchange="this.form.submit()"
                            class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                        <?php foreach ($member_options as $mo): ?>
                            <option value="<?= $mo['id'] ?>" <?= ($member && (int)$mo['id'] === (int)$member['id']) ? 'selected' : '' ?>>
                                [<?= strtoupper($mo['role']) ?>] <?= htmlspecialchars($mo['name']) ?> 
                                <?= $mo['class_name'] ? "({$mo['class_name']})" : ($mo['nisn'] ? "(NISN: {$mo['nisn']})" : '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="w-full sm:w-auto rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-xs font-semibold text-slate-200 transition">
                    <?= htmlspecialchars(__t('perpus.card.show_card', 'Tampilkan Kartu')) ?>
                </button>
            </form>
        </div>
    <?php endif; ?>

    <!-- Area Kartu Anggota (Cetak & Display) -->
    <div id="printableCardArea" class="flex flex-col lg:flex-row items-center justify-center gap-8 py-4">

        <!-- KARTU SISI DEPAN (FRONT) -->
        <div class="id-card-aspect relative overflow-hidden rounded-3xl border border-teal-500/30 bg-gradient-to-br from-slate-900 via-slate-950 to-teal-950 p-6 text-white shadow-2xl shadow-teal-950/50 print-card-wrapper">
            <!-- Background Watermark / Hologram Pattern -->
            <div class="absolute -right-8 -top-8 h-40 w-40 rounded-full bg-teal-500/10 blur-2xl pointer-events-none"></div>
            <div class="absolute -left-8 -bottom-8 h-40 w-40 rounded-full bg-blue-500/10 blur-2xl pointer-events-none"></div>
            <i class="fa-solid fa-book-open-reader absolute right-3 bottom-3 text-7xl text-white/[0.03] pointer-events-none"></i>

            <!-- Header Kartu -->
            <div class="flex items-center justify-between border-b border-white/10 pb-3 mb-4">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-tr from-teal-500 to-emerald-400 text-slate-950 font-black shadow-md shadow-teal-500/20">
                        <i class="fa-solid fa-school text-lg"></i>
                    </div>
                    <div>
                        <div class="text-[10px] font-bold uppercase tracking-wider text-teal-400"><?= htmlspecialchars(__t('perpus.card.digital_library', 'PERPUSTAKAAN DIGITAL')) ?></div>
                        <div class="text-xs sm:text-sm font-black text-white leading-tight"><?= htmlspecialchars($school_name) ?></div>
                    </div>
                </div>
                <div class="text-right">
                    <span class="inline-flex items-center gap-1 rounded-full border border-teal-400/30 bg-teal-400/10 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-widest text-teal-300">
                        <i class="fa-solid fa-circle text-[6px] text-teal-400 animate-pulse"></i> <?= htmlspecialchars(__t('perpus.card.active', 'AKTIF')) ?>
                    </span>
                </div>
            </div>

            <!-- Konten Utama Kartu -->
            <div class="flex items-start gap-4">
                <!-- Foto / Avatar Anggota -->
                <div class="relative flex-shrink-0">
                    <div class="h-20 w-20 rounded-2xl border-2 border-teal-400/40 bg-slate-800 p-0.5 shadow-lg overflow-hidden flex items-center justify-center">
                        <?php if (!empty($member['avatar']) && file_exists(__DIR__ . '/../../' . $member['avatar'])): ?>
                            <img src="../../<?= htmlspecialchars($member['avatar']) ?>" alt="<?= htmlspecialchars(__t('perpus.card.photo_alt', 'Foto'), ENT_QUOTES, 'UTF-8') ?>" class="h-full w-full object-cover rounded-xl">
                        <?php else: ?>
                            <div class="h-full w-full rounded-xl bg-gradient-to-br from-teal-600/40 to-blue-600/40 flex items-center justify-center text-teal-200 text-2xl font-bold">
                                <?= strtoupper(mb_substr($member['name'] ?? 'M', 0, 1)) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="mt-1 text-center">
                        <span class="inline-block rounded px-1.5 py-0.5 text-[9px] font-black uppercase tracking-wider <?= getRoleBadge($member['role'] ?? 'siswa') ?>">
                            <?= htmlspecialchars(getRoleLabel($member['role'] ?? 'siswa')) ?>
                        </span>
                    </div>
                </div>

                <!-- Informasi Biodata Anggota -->
                <div class="flex-1 min-w-0 space-y-1">
                    <div class="text-base font-extrabold text-white truncate" title="<?= htmlspecialchars($member['name']) ?>">
                        <?= htmlspecialchars($member['name']) ?>
                    </div>
                    <div class="text-xs text-slate-300 flex items-center gap-2">
                        <span class="font-mono text-[11px] text-teal-300 font-bold"><?= htmlspecialchars($member_code) ?></span>
                    </div>
                    <?php if (!empty($member['nisn'])): ?>
                        <div class="text-[11px] text-slate-400">
                            <?= htmlspecialchars(__t('perpus.card.nisn', 'NISN:')) ?> <span class="font-mono text-slate-200"><?= htmlspecialchars($member['nisn']) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($member['class_name'])): ?>
                        <div class="text-[11px] text-slate-400">
                            <?= htmlspecialchars(__t('perpus.card.class', 'Kelas:')) ?> <span class="text-slate-200 font-semibold"><?= htmlspecialchars($member['class_name']) ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="text-[10px] text-slate-400 pt-0.5">
                        <?= htmlspecialchars(__t('perpus.card.validity', 'Masa Berlaku:')) ?> <strong class="text-emerald-400">T.A. 2026/2027</strong>
                    </div>
                </div>

                <!-- QR Code Validasi Cepat -->
                <div class="flex flex-col items-center flex-shrink-0">
                    <div id="memberQrCode" class="bg-white p-1 rounded-xl shadow-md"></div>
                    <span class="text-[8px] font-mono text-slate-400 mt-1 uppercase"><?= htmlspecialchars(__t('perpus.card.scan_staff', 'Scan Petugas')) ?></span>
                </div>
            </div>

            <!-- Bagian Bawah: Barcode 1D (Code128) -->
            <div class="mt-4 pt-2 border-t border-white/10 flex flex-col items-center justify-center bg-white/5 rounded-xl px-2 py-1">
                <svg id="memberBarcode" class="max-w-full h-9"></svg>
            </div>
        </div>

        <!-- KARTU SISI BELAKANG (BACK) -->
        <div class="id-card-aspect relative overflow-hidden rounded-3xl border border-white/10 bg-slate-900/90 p-6 text-slate-300 shadow-2xl print-card-wrapper flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between border-b border-white/10 pb-2 mb-3">
                    <span class="text-xs font-bold text-white uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fa-solid fa-scale-balanced text-teal-400"></i> <?= htmlspecialchars(__t('perpus.card.rules_title', 'KETENTUAN ANGGOTA PERPUSTAKAAN')) ?>
                    </span>
                    <span class="text-[10px] text-slate-400 font-mono"><?= htmlspecialchars($member_code) ?></span>
                </div>

                <ol class="text-[10px] space-y-1.5 text-slate-300 leading-relaxed list-decimal list-inside">
                    <li><?= htmlspecialchars(__t('perpus.card.rule1_pre', 'Kartu ini adalah identitas resmi anggota Perpustakaan')) ?> <strong><?= htmlspecialchars($school_name) ?></strong>.</li>
                    <li><?= htmlspecialchars(__t('perpus.card.rule2_internal', 'Setiap siswa yang terdaftar resmi di sekolah otomatis memiliki status keanggotaan aktif.')) ?></li>
                    <li><?= htmlspecialchars(__t('perpus.card.rule3', 'Wajib dibawa saat berkunjung, meminjam, atau mengembalikan koleksi buku.')) ?></li>
                    <li><?= htmlspecialchars(__t('perpus.card.rule4', 'Maksimal peminjaman mandiri 2-3 buku dengan durasi pinjam 7 hari kalender.')) ?></li>
                    <li><?= htmlspecialchars(__t('perpus.card.rule5_pre', 'Denda keterlambatan berlaku')) ?> <strong>Rp 1.000 / <?= htmlspecialchars(__t('perpus.card.per_day', 'hari keterlambatan')) ?></strong> <?= htmlspecialchars(__t('perpus.card.rule5_post', 'per buku.')) ?></li>
                    <li><?= htmlspecialchars(__t('perpus.card.rule6', 'Dilarang memindahtangankan kartu anggota ini kepada orang lain.')) ?></li>
                </ol>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-end justify-between text-[9px] text-slate-400">
                <div>
                    <div><?= htmlspecialchars($school_address) ?></div>
                    <div><?= htmlspecialchars(__t('perpus.card.phone', 'Telp:')) ?> <?= htmlspecialchars($school_phone) ?></div>
                </div>
                <div class="text-right">
                    <div class="italic text-[8px] text-slate-500"><?= htmlspecialchars(__t('perpus.card.digital_sign', 'Ttd / Stempel Digital')) ?></div>
                    <div class="font-bold text-white mt-1"><?= htmlspecialchars(__t('perpus.card.head_librarian', 'Kepala Perpustakaan')) ?></div>
                </div>
            </div>
        </div>

    </div>

    <!-- Ringkasan Statistik Anggota -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 no-print">
        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 flex items-center justify-between">
            <div>
                <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars(__t('perpus.card.active_loans_stat', 'Pinjaman Sedang Aktif')) ?></span>
                <p class="text-2xl font-black text-white mt-1"><?= (int)($member['active_loans_count'] ?? 0) ?></p>
                <span class="text-[11px] text-teal-400"><?= htmlspecialchars(__t('perpus.card.books_in_hand', 'Buku di tangan')) ?></span>
            </div>
            <i class="fa-solid fa-book-open text-teal-400 text-3xl"></i>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 flex items-center justify-between">
            <div>
                <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars(__t('perpus.card.total_history', 'Total Riwayat Selesai')) ?></span>
                <p class="text-2xl font-black text-emerald-400 mt-1"><?= (int)($member['total_returned_count'] ?? 0) ?></p>
                <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('perpus.card.books_returned', 'Buku telah dikembalikan')) ?></span>
            </div>
            <i class="fa-solid fa-circle-check text-emerald-400 text-3xl"></i>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 flex items-center justify-between">
            <div>
                <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars(__t('perpus.card.membership_status', 'Status Keanggotaan')) ?></span>
                <p class="text-lg font-bold text-teal-300 mt-1"><?= htmlspecialchars(__t('perpus.card.membership_registered', 'Anggota Resmi Terdaftar')) ?></p>
                <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('perpus.card.membership_access', 'Akses Pustaka Lengkap 100%')) ?></span>
            </div>
            <i class="fa-solid fa-shield-check text-blue-400 text-3xl"></i>
        </div>
    </div>

</div>

<!-- Inisialisasi Script Barcode & QR Code -->
<script>
document.addEventListener("DOMContentLoaded", function() {
    const memberCode = <?= json_encode($member_code) ?>;
    
    // 1. Generate Barcode 1D (Code128)
    try {
        JsBarcode("#memberBarcode", memberCode, {
            format: "CODE128",
            lineColor: "#ffffff",
            width: 1.5,
            height: 32,
            displayValue: true,
            fontSize: 10,
            textMargin: 2,
            background: "transparent"
        });
    } catch (e) {
        console.warn("JsBarcode render error:", e);
    }

    // 2. Generate QR Code (2D) dengan URL Verifikasi Resmi
    try {
        const qrContainer = document.getElementById("memberQrCode");
        qrContainer.innerHTML = "";
        
        // Membentuk URL verifikasi yang dapat dibuka langsung dari kamera HP
        const curUrl = new URL(window.location.href);
        curUrl.search = '?verify=' + encodeURIComponent(memberCode);
        
        new QRCode(qrContainer, {
            text: curUrl.toString(),
            width: 64,
            height: 64,
            colorDark : "#0f172a",
            colorLight : "#ffffff",
            correctLevel : QRCode.CorrectLevel.M
        });
    } catch (e) {
        console.warn("QRCode render error:", e);
    }
});
</script>

<?php include __DIR__ . "/../includes/footer.php"; ?>
