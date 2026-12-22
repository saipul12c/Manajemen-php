<?php
/**
 * Bukti Cetak Kartu Pendaftaran PPDB 2026/2027
 * Kartu resmi tanda bukti pendaftaran calon peserta didik baru dilengkapi barcode & QR Code validasi digital.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/database.php';

$reg_no = trim($_GET['reg'] ?? '');
if (empty($reg_no)) {
    die(__t('ppdb.card.reg_missing', 'Nomor registrasi pendaftaran tidak disertakan.'));
}

$stmt = $pdo->prepare("
    SELECT r.*, u.id as user_account_id, c.name as class_name,
           w.name as homeroom_teacher_name, w.nip as homeroom_teacher_nip, w.title_degree as homeroom_teacher_degree
    FROM ppdb_registrations r
    LEFT JOIN users u ON r.user_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN users w ON c.homeroom_teacher_id = w.id
    WHERE r.registration_no = ? 
    LIMIT 1
");
$stmt->execute([$reg_no]);
$student = $stmt->fetch();

if (!$student) {
    die(__tf('ppdb.card.not_found', ['reg' => htmlspecialchars($reg_no, ENT_QUOTES, 'UTF-8')], 'Data pendaftaran dengan nomor :reg tidak ditemukan.'));
}

// Generate QR token jika belum ada
if (empty($student['qr_token'])) {
    $student['qr_token'] = generatePpdbQrToken($student['registration_no']);
    $stmt_up = $pdo->prepare("UPDATE ppdb_registrations SET qr_token = ? WHERE id = ?");
    $stmt_up->execute([$student['qr_token'], $student['id']]);
}

// Cek Hak Akses demi Perlindungan Data Pribadi (UU PDP)
$token = trim($_GET['token'] ?? '');
$is_admin_or_staff = isset($_SESSION['user_role']) && in_array($_SESSION['user_role'], ['administrator', 'staf', 'guru'], true);
$is_session_verified = isset($_SESSION['ppdb_verified_reg']) && $_SESSION['ppdb_verified_reg'] === $student['registration_no'];
$is_token_valid = !empty($token) && !empty($student['qr_token']) && hash_equals($student['qr_token'], $token);

if (!$is_admin_or_staff && !$is_session_verified && !$is_token_valid) {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="<?= getCurrentLang() ?>">
    <head>
        <meta charset="UTF-8">
        <title><?= htmlspecialchars(__t('ppdb.card.access_title', 'Akses Dibatasi - PPDB Online')) ?></title>
        <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    </head>
    <body class="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-4">
        <div class="max-w-md w-full bg-slate-900 border border-amber-500/30 rounded-3xl p-6 sm:p-8 text-center shadow-2xl">
            <div class="h-14 w-14 rounded-2xl bg-amber-500/10 text-amber-400 flex items-center justify-center text-2xl mx-auto mb-4">
                <i class="fa-solid fa-user-shield"></i>
            </div>
            <h1 class="text-xl font-bold text-white mb-2"><?= htmlspecialchars(__t('ppdb.card.verify_title', 'Verifikasi Identitas Diperlukan')) ?></h1>
            <p class="text-xs text-slate-400 mb-6 leading-relaxed">
                <?= htmlspecialchars(__t('ppdb.card.verify_desc_1', 'Demi melindungi kerahasiaan data pribadi calon siswa (NIK, NISN, Alamat & Kontak Wali), kartu pendaftaran fisik hanya dapat diakses melalui portal')) ?> <strong><?= htmlspecialchars(__t('ppdb.card.verify_portal', 'Cek Status Pendaftaran')) ?></strong> <?= htmlspecialchars(__t('ppdb.card.verify_desc_2', 'dengan mengonfirmasi tanggal lahir yang valid atau melalui tautan dengan token keamanan resmi.')) ?>
            </p>
            <a href="ppdb.php?tab=cek&search=<?= urlencode($student['registration_no']) ?>" class="inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2.5 text-xs font-bold text-white transition">
                <?= htmlspecialchars(__t('ppdb.card.enter_portal', 'Masuk via Cek Status PPDB')) ?>
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

$school_info = getSchoolSettings($pdo);

// URL verifikasi resmi
$host = getSafeHttpHost();
$proto = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
$dir_path = dirname($_SERVER['PHP_SELF'] ?? '/');
$verify_url = "{$proto}://{$host}" . rtrim($dir_path, '/\\') . "/ppdb_verify.php?token=" . urlencode($student['qr_token']);
$qr_image_url = "https://api.qrserver.com/v1/create-qr-code/?size=130x130&margin=6&data=" . urlencode($verify_url);
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('ppdb.card.title_prefix', 'Kartu PPDB')) ?> - <?= htmlspecialchars($student['registration_no']) ?> - <?= htmlspecialchars($student['full_name']) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=Libre+Barcode+39&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .barcode { font-family: 'Libre Barcode 39', cursive; font-size: 40px; letter-spacing: 2px; }
        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .no-print { display: none !important; }
            body { background: white !important; color: black !important; padding: 0 !important; }
            .print-card { box-shadow: none !important; border: 1px solid #333 !important; border-radius: 0 !important; width: 100% !important; max-width: 100% !important; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-900 py-8 px-4 text-slate-800 antialiased flex flex-col items-center">

    <!-- Action Toolbar (Hidden during print) -->
    <div class="no-print mb-6 flex flex-wrap items-center justify-between gap-4 w-full max-w-3xl">
        <a href="ppdb.php?tab=cek&search=<?= urlencode($student['registration_no']) ?>&birth_date=<?= urlencode($student['birth_date']) ?>" 
           class="inline-flex items-center gap-2 rounded-xl border border-white/20 bg-white/10 px-4 py-2 text-sm font-semibold text-white hover:bg-white/20 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('ppdb.card.back_portal', 'Kembali ke Portal PPDB')) ?>
        </a>

        <div class="flex items-center gap-3">
            <?php if ($student['status'] === 'diterima'): ?>
                <a href="ppdb_statement.php?reg=<?= urlencode($student['registration_no']) ?><?= !empty($student['qr_token']) ? '&token='.urlencode($student['qr_token']) : '' ?>" target="_blank"
                   class="inline-flex items-center gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 hover:bg-amber-500/20 px-4 py-2 text-sm font-semibold text-amber-300 transition">
                    <i class="fa-solid fa-file-contract text-amber-400"></i> <?= htmlspecialchars(__t('ppdb.card.print_pact', 'Cetak Pakta Integritas')) ?>
                </a>
            <?php endif; ?>
            <a href="<?= htmlspecialchars($verify_url) ?>" target="_blank"
               class="inline-flex items-center gap-2 rounded-xl border border-white/20 bg-white/10 px-4 py-2 text-sm font-semibold text-white hover:bg-white/20 transition">
                <i class="fa-solid fa-shield-halved text-emerald-400"></i> <?= htmlspecialchars(__t('ppdb.card.check_verify', 'Cek Verifikasi Digital')) ?>
            </a>
            <button onclick="window.print()" 
                    class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2 text-sm font-bold text-white shadow-lg shadow-emerald-600/30 transition cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('ppdb.card.print', 'Cetak Kartu (Print)')) ?>
            </button>
        </div>
    </div>

    <!-- Official Printable Card -->
    <div class="print-card w-full max-w-3xl rounded-3xl bg-white p-8 sm:p-10 shadow-2xl border border-slate-200">

        <!-- KOP Surat Resmi -->
        <div class="flex items-center justify-between border-b-2 border-slate-900 pb-5 mb-6">
            <div class="flex items-center gap-4">
                <?php 
                    $clean_ppdb_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../') : '';
                    $ppdb_logo_exists = !empty($clean_ppdb_logo) && (strpos($clean_ppdb_logo, 'http') === 0 || file_exists(dirname(__DIR__) . '/' . resolveAssetUrl($school_info['school_logo'])));
                ?>
                <?php if ($ppdb_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_ppdb_logo) ?>" alt="Logo" class="h-16 w-16 object-contain shrink-0">
                <?php else: ?>
                    <div class="flex h-16 w-16 items-center justify-center rounded-2xl bg-emerald-700 text-white font-black text-2xl shadow-md">
                        <i class="fa-solid fa-graduation-cap"></i>
                    </div>
                <?php endif; ?>
                <div>
                    <h2 class="text-xl font-black text-slate-900 uppercase tracking-tight"><?= htmlspecialchars(__t('ppdb.card.committee_header', 'PANITIA PENERIMAAN PESERTA DIDIK BARU (PPDB)')) ?></h2>
                    <h3 class="text-base font-bold text-emerald-700 uppercase"><?= htmlspecialchars($school_info['school_name'] ?? 'SMA / SMK TERPADU INDONESIA') ?></h3>
                    <p class="text-xs text-slate-500 mt-0.5">
                        <?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan No. 45') ?> | 
                        <?= htmlspecialchars(__t('ppdb.card.phone_label', 'Telp: ')) ?><?= htmlspecialchars($school_info['school_phone'] ?? '(021) 7890-1234') ?> | 
                        <?= htmlspecialchars(__t('ppdb.card.email_label', 'Email: ')) ?><?= htmlspecialchars($school_info['school_email'] ?? 'ppdb@sekolah.sch.id') ?>
                    </p>
                </div>
            </div>
            <div class="text-right hidden sm:block">
                <span class="inline-block rounded-lg bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800">
                    <?= htmlspecialchars(__t('ppdb.card.year_label', 'TAHUN 2026/2027')) ?>
                </span>
            </div>
        </div>

        <!-- Judul Dokumen -->
        <div class="text-center mb-6">
            <?php if (($student['status'] ?? '') === 'diterima'): ?>
                <div class="mb-2">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-300 px-3.5 py-1 text-xs font-black uppercase tracking-wider shadow-sm">
                        <i class="fa-solid fa-circle-check text-emerald-600"></i> <?= htmlspecialchars(__t('ppdb.card.passed_badge', 'SURAT KETERANGAN RESMI: LULUS SELEKSI PPDB')) ?>
                    </span>
                </div>
                <h1 class="text-lg sm:text-xl font-black text-slate-900 uppercase tracking-wider underline"><?= htmlspecialchars(__t('ppdb.card.accepted_letter_title', 'SURAT TANDA DITERIMA & KARTU SISWA BARU')) ?></h1>
                <p class="text-xs text-slate-600 mt-1"><?= htmlspecialchars(__t('ppdb.card.accepted_letter_desc', 'Dokumen resmi bukti kelulusan seleksi dan penerimaan peserta didik baru tahun pelajaran 2026/2027.')) ?></p>
            <?php else: ?>
                <h1 class="text-lg font-black text-slate-900 uppercase tracking-wider underline"><?= htmlspecialchars(__t('ppdb.card.registration_card_title', 'KARTU TANDA BUKTI PENDAFTARAN')) ?></h1>
                <p class="text-xs text-slate-600 mt-1"><?= htmlspecialchars(__t('ppdb.card.registration_card_desc', 'Harap kartu ini dicetak dan dibawa saat verifikasi berkas fisik serta tes wawancara.')) ?></p>
            <?php endif; ?>
        </div>

        <!-- Header No Registrasi & QR Code Digital -->
        <div class="flex flex-col sm:flex-row items-center justify-between gap-4 rounded-2xl bg-slate-50 p-5 border border-slate-200 mb-6">
            <div>
                <span class="text-xs font-bold text-slate-500 uppercase tracking-wider block"><?= htmlspecialchars(__t('ppdb.card.reg_label', 'Nomor Pendaftaran Resmi:')) ?></span>
                <span class="text-2xl font-black text-slate-900 font-mono"><?= htmlspecialchars($student['registration_no']) ?></span>
                <div class="flex flex-wrap items-center gap-2 mt-1.5">
                    <span class="inline-block rounded bg-emerald-100 text-emerald-800 font-bold px-2 py-0.5 text-[11px]">
                        <?= htmlspecialchars(__t('ppdb.common.track', 'Jalur')) ?> <?= htmlspecialchars(getPpdbTrackLabel($student['track_type'] ?? 'reguler')) ?>
                    </span>
                    <?php if (($student['status'] ?? '') === 'diterima'): ?>
                        <span class="inline-flex items-center gap-1 rounded bg-emerald-700 text-white font-extrabold px-2.5 py-0.5 text-[11px] shadow-sm">
                            <i class="fa-solid fa-check-double"></i> <?= htmlspecialchars(__t('ppdb.card.accepted_badge', 'DITERIMA RESMI')) ?>
                        </span>
                    <?php endif; ?>
                    <span class="text-xs text-slate-500"><?= htmlspecialchars(__t('ppdb.card.date', 'Tanggal')) ?>: <?= htmlspecialchars(formatI18nDate($student['created_at'])) ?></span>
                </div>
            </div>

            <!-- QR Code Validasi Digital -->
            <div class="flex items-center gap-3">
                <div class="text-right hidden sm:block text-[11px] text-slate-500">
                    <span class="font-bold text-slate-700 block"><?= htmlspecialchars(__t('ppdb.card.scan_validation', 'Scan Validasi:')) ?></span>
                    <span><?= htmlspecialchars(__t('ppdb.card.scan_line1', 'Pindai untuk cek')) ?></span>
                    <span class="block"><?= htmlspecialchars(__t('ppdb.card.scan_line2', 'keaslian berkas')) ?></span>
                </div>
                <div class="p-1.5 rounded-xl border border-slate-300 bg-white shadow-sm flex flex-col items-center">
                    <img src="<?= htmlspecialchars($qr_image_url) ?>" alt="<?= htmlspecialchars(__t('ppdb.card.qr_alt', 'QR Code Verifikasi'), ENT_QUOTES, 'UTF-8') ?>" class="w-24 h-24 object-contain">
                    <span class="text-[9px] font-mono text-slate-400 mt-0.5">VALIDATED</span>
                </div>
            </div>
        </div>

        <!-- Body Biodata & Foto -->
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-6">
            <!-- Foto 3x4 Calon Siswa -->
            <div class="md:col-span-1 flex flex-col items-center">
                <div class="w-32 h-44 rounded-xl border-2 border-dashed border-slate-300 bg-slate-100 flex flex-col items-center justify-center p-1.5 overflow-hidden shadow-inner">
                    <?php if (!empty($student['photo_doc']) && file_exists(dirname(__DIR__) . '/' . $student['photo_doc'])): ?>
                        <img src="../<?= htmlspecialchars($student['photo_doc']) ?>" alt="<?= htmlspecialchars(__t('ppdb.card.photo_alt', 'Pas Foto'), ENT_QUOTES, 'UTF-8') ?>" class="w-full h-full object-cover rounded-lg">
                    <?php else: ?>
                        <span class="text-3xl text-slate-400"><i class="fa-solid fa-user"></i></span>
                        <span class="text-[10px] text-slate-400 font-medium text-center mt-2 leading-tight"><?= htmlspecialchars(__t('ppdb.card.photo_placeholder', 'Pas Foto 3x4 Calon Siswa')) ?></span>
                    <?php endif; ?>
                </div>
                <span class="text-[11px] font-bold text-slate-600 mt-2">
                    <?= $student['gender'] === 'L' ? __t('ppdb.common.male', 'Laki-Laki (L)') : __t('ppdb.common.female', 'Perempuan (P)') ?>
                </span>
            </div>

            <!-- Tabel Data Calon Siswa -->
            <div class="md:col-span-3">
                <table class="w-full text-xs text-slate-700">
                    <tbody class="divide-y divide-slate-100">
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500 w-36"><?= htmlspecialchars(__t('ppdb.card.name', 'Nama Lengkap')) ?></td>
                            <td class="py-1.5 font-bold text-slate-900">: <?= htmlspecialchars($student['full_name']) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.nisn_nik', 'NISN / NIK')) ?></td>
                            <td class="py-1.5 font-mono font-bold text-slate-900">: <?= htmlspecialchars($student['nisn']) ?> / <?= htmlspecialchars($student['nik'] ?: '-') ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.birth', 'Tempat, Tgl Lahir')) ?></td>
                            <td class="py-1.5 text-slate-800">: <?= htmlspecialchars($student['birth_place']) ?>, <?= date('d-m-Y', strtotime($student['birth_date'])) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.religion', 'Agama')) ?></td>
                            <td class="py-1.5 text-slate-800">: <?= htmlspecialchars($student['religion']) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.prev_school', 'Asal Sekolah')) ?></td>
                            <td class="py-1.5 font-bold text-slate-800">: <?= htmlspecialchars($student['previous_school']) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.major', 'Pilihan Peminatan')) ?></td>
                            <td class="py-1.5 font-bold text-emerald-700">: <?= htmlspecialchars($student['chosen_major']) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.track', 'Jalur Penerimaan')) ?></td>
                            <td class="py-1.5 font-bold text-slate-800">
                                : <?= htmlspecialchars(getPpdbTrackLabel($student['track_type'] ?? 'reguler')) ?>
                                <?php if (($student['track_type'] ?? '') === 'zonasi' && $student['distance_km']): ?>
                                    <?= htmlspecialchars(__tf('ppdb.card.radius', ['km' => (string)$student['distance_km']], '(Radius: :km KM)')) ?>
                                <?php elseif (($student['track_type'] ?? '') === 'prestasi'): ?>
                                    <?php 
                                    $cardAchievements = !empty($student['achievements_json']) ? json_decode($student['achievements_json'], true) : [];
                                    if (!empty($cardAchievements) && is_array($cardAchievements)):
                                    ?>
                                        <div class="mt-1 text-xs text-slate-700 font-normal">
                                            <span class="font-bold text-amber-700"><i class="fa-solid fa-trophy mr-1 text-amber-500"></i> <?= htmlspecialchars(__tf('ppdb.card.achievements', ['count' => count($cardAchievements)], 'Daftar Sertifikat Prestasi Terlampir (:count):')) ?></span>
                                            <ol class="list-decimal list-inside mt-0.5 space-y-0.5 text-[11px] text-slate-600">
                                                <?php foreach ($cardAchievements as $cIdx => $cItem): ?>
                                                    <li><?= htmlspecialchars($cItem['title'] ?? '') ?> <span class="text-slate-500 font-semibold">[<?= htmlspecialchars(__tf('ppdb.card.level', ['level' => ucfirst($cItem['level'] ?? 'sekolah')], 'Tingkat :level')) ?>]</span></li>
                                                <?php endforeach; ?>
                                            </ol>
                                        </div>
                                    <?php elseif (!empty($student['achievement_desc'])): ?>
                                        (<?= htmlspecialchars($student['achievement_desc']) ?><?= !empty($student['achievement_cert_doc']) ? __t('ppdb.card.cert_attached', ' • Sertifikat Terlampir') : '' ?>)
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.parent_name', 'Nama Orang Tua/Wali')) ?></td>
                            <td class="py-1.5 text-slate-800">: <?= htmlspecialchars($student['parent_name']) ?> (<?= htmlspecialchars($student['parent_job'] ?: '-') ?>)</td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.contact', 'No. Kontak / WhatsApp')) ?></td>
                            <td class="py-1.5 font-mono text-slate-800">: <?= htmlspecialchars($student['phone']) ?> / <?= htmlspecialchars($student['parent_phone']) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 font-semibold text-slate-500"><?= htmlspecialchars(__t('ppdb.card.address', 'Alamat Tinggal')) ?></td>
                            <td class="py-1.5 text-slate-800">: <?= htmlspecialchars($student['address']) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if ($student['status'] === 'diterima'): ?>
            <!-- SURAT KETERANGAN RESMI PENETAPAN KELAS & KELULUSAN SELEKSI -->
            <div class="rounded-2xl border-2 border-emerald-600 bg-emerald-50/90 p-5 mb-6 text-xs text-slate-800 shadow-sm">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-emerald-300 pb-2.5 mb-3">
                    <span class="font-extrabold text-emerald-950 uppercase tracking-wider text-xs flex items-center gap-2">
                        <i class="fa-solid fa-certificate text-emerald-700 text-sm"></i>
                        <span><?= htmlspecialchars(__t('ppdb.card.class_letter_title', 'Surat Penetapan Penerimaan & Alokasi Kelas Siswa Baru')) ?></span>
                    </span>
                    <span class="px-2.5 py-0.5 rounded bg-emerald-700 text-white font-black text-[11px] uppercase tracking-wide self-start sm:self-auto shadow-sm">
                        <?= htmlspecialchars(__t('ppdb.card.officially_accepted', 'Resmi Diterima')) ?>
                    </span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div class="p-3 rounded-xl bg-white border border-emerald-200">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.class_received', 'Rombel / Kelas Diterima')) ?></span>
                        <strong class="text-emerald-900 text-sm mt-0.5 block font-black">
                            <?= htmlspecialchars($student['class_name'] ?? __t('ppdb.card.class_pending', 'Kelas X (Menunggu Pembagian)')) ?>
                        </strong>
                    </div>
                    <div class="p-3 rounded-xl bg-white border border-emerald-200">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.homeroom', 'Wali Kelas')) ?></span>
                        <strong class="text-indigo-950 text-sm mt-0.5 block font-bold truncate">
                            <?= !empty($student['homeroom_teacher_name']) ? htmlspecialchars($student['homeroom_teacher_name'] . (!empty($student['homeroom_teacher_degree']) ? ', ' . $student['homeroom_teacher_degree'] : '')) : __t('ppdb.check.homeroom_pending', 'Dalam Proses Penetapan') ?>
                        </strong>
                        <?php if (!empty($student['homeroom_teacher_nip'])): ?>
                            <span class="text-[10px] text-slate-500 block font-mono">NIP: <?= htmlspecialchars($student['homeroom_teacher_nip']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="p-3 rounded-xl bg-white border border-emerald-200">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.re_registration', 'Jadwal Daftar Ulang')) ?></span>
                        <strong class="text-slate-900 text-xs mt-0.5 block font-bold">
                            <?= htmlspecialchars($school_info['ppdb_re_registration_date'] ?? '20 - 25 Juli 2026') ?>
                        </strong>
                    </div>
                </div>

                <div class="mt-3 pt-2.5 border-t border-emerald-200 text-[11px] text-slate-700 flex flex-col sm:flex-row sm:items-center justify-between gap-1.5">
                    <span><strong><?= htmlspecialchars(__t('ppdb.card.elearning_account', 'Akun Login E-Learning:')) ?></strong> <span class="font-mono text-emerald-800 font-bold"><?= htmlspecialchars($student['email']) ?></span> (<?= htmlspecialchars(__t('ppdb.card.password_label', 'Sandi')) ?>: <code>password</code>)</span>
                    <span class="text-emerald-700 font-bold"><i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('ppdb.card.registered_ledger', 'Terdaftar Resmi di Buku Induk')) ?></span>
                </div>
            </div>
        <?php else: ?>
            <!-- JADWAL & LOKASI PELAKSANAAN UJIAN SELEKSI MASUK / OFFLINE -->
            <div class="rounded-2xl border-2 border-emerald-600/30 bg-emerald-50/60 p-5 mb-6 text-xs text-slate-800 shadow-sm">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-emerald-200 pb-2.5 mb-3">
                    <span class="font-extrabold text-emerald-950 uppercase tracking-wider text-xs flex items-center gap-2">
                        <i class="fa-solid fa-calendar-check text-emerald-700 text-sm"></i>
                        <span><?= htmlspecialchars(__t('ppdb.card.exam_schedule_title', 'Jadwal & Ruang Pelaksanaan Ujian Seleksi Masuk (Offline / Mandiri)')) ?></span>
                    </span>
                    <span class="px-2.5 py-0.5 rounded bg-emerald-700 text-white font-bold text-[10px] uppercase tracking-wide self-start sm:self-auto">
                        <?= htmlspecialchars($student['exam_session'] ?: __t('ppdb.check.session_default', 'Sesi 1 (Reguler)')) ?>
                    </span>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center sm:text-left">
                    <div class="p-2.5 rounded-xl bg-white border border-emerald-200 shadow-2xs">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.exam_date', 'Tanggal Ujian')) ?></span>
                        <strong class="text-slate-900 text-xs mt-0.5 block font-bold">
                            <?= !empty($student['exam_date']) ? htmlspecialchars(formatI18nDate($student['exam_date'])) : htmlspecialchars(__t('ppdb.card.exam_date_follow_wave', 'Sesuai Jadwal Gelombang')) ?>
                        </strong>
                    </div>
                    <div class="p-2.5 rounded-xl bg-white border border-emerald-200 shadow-2xs">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.exam_time', 'Waktu / Jam Ujian')) ?></span>
                        <strong class="text-slate-900 text-xs mt-0.5 block font-bold">
                            <?= htmlspecialchars($student['exam_time'] ?: '08.00 - 10.00 WIB') ?>
                        </strong>
                    </div>
                    <div class="p-2.5 rounded-xl bg-white border border-emerald-200 shadow-2xs">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.exam_room', 'Ruangan / Lab Ujian')) ?></span>
                        <strong class="text-emerald-800 text-xs mt-0.5 block font-black">
                            <?= htmlspecialchars($student['exam_room'] ?: __t('ppdb.check.room_default', 'Lab Komputer / Ruang Seleksi')) ?>
                        </strong>
                    </div>
                    <div class="p-2.5 rounded-xl bg-white border border-emerald-200 shadow-2xs">
                        <span class="text-[10px] font-bold text-slate-500 uppercase block"><?= htmlspecialchars(__t('ppdb.card.exam_location', 'Tempat / Lokasi')) ?></span>
                        <strong class="text-slate-900 text-xs mt-0.5 block font-bold truncate" title="<?= htmlspecialchars($school_info['school_name'] ?? __t('ppdb.card.main_building', 'Gedung Utama Sekolah')) ?>">
                            <?= htmlspecialchars($school_info['school_name'] ?? __t('ppdb.common.school_building', 'Gedung Sekolah')) ?>
                        </strong>
                    </div>
                </div>

                <?php if (!empty($student['notes'])): ?>
                    <div class="mt-3 pt-2.5 border-t border-emerald-200/80 text-[11px] text-slate-700 flex items-start gap-1.5">
                        <i class="fa-solid fa-circle-info text-emerald-600 mt-0.5 shrink-0"></i>
                        <span><strong><?= htmlspecialchars(__t('ppdb.card.special_notes', 'Catatan Khusus Panitia:')) ?></strong> <?= htmlspecialchars($student['notes']) ?></span>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Ketentuan Jadwal Seleksi -->
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-700 mb-6">
            <h4 class="font-bold text-slate-900 mb-1.5 flex items-center gap-2"><i class="fa-solid fa-thumbtack text-amber-500"></i> <?= htmlspecialchars(__t('ppdb.card.info_title', 'Informasi Penting Jadwal & Syarat Pelaksanaan Seleksi:')) ?></h4>
            <ul class="list-disc list-inside space-y-1 text-slate-600">
                <li><?= htmlspecialchars(__t('ppdb.card.rule_1', 'Verifikasi berkas fisik dan wawancara dilaksanakan pada hari kerja pukul 08.00 - 14.00 WIB.')) ?></li>
                <li><?= htmlspecialchars(__t('ppdb.card.rule_2_prefix', 'Wajib membawa: ')) ?><strong><?= htmlspecialchars(__t('ppdb.card.rule_2_card', 'Kartu Pendaftaran ini')) ?></strong><?= htmlspecialchars(__t('ppdb.card.rule_2_suffix', ', fotokopi Akta Kelahiran, fotokopi KK, dan Surat Keterangan Lulus / Rapor Asli.')) ?></li>
                <li><?= htmlspecialchars(__t('ppdb.card.rule_3_prefix', 'Ujian Seleksi CBT di Lab Komputer: Peserta cukup memasukkan ')) ?><strong><?= htmlspecialchars(__t('ppdb.card.rule_3_reg', 'Nomor Registrasi')) ?></strong> & <strong><?= htmlspecialchars(__t('ppdb.card.rule_3_birth', 'Tanggal Lahir')) ?></strong> <?= htmlspecialchars(__t('ppdb.card.rule_3_screen', 'di layar stasiun ujian (')) ?><strong>cbt.php</strong><?= htmlspecialchars(__t('ppdb.card.rule_3_and', ') serta memasukkan ')) ?><strong><?= htmlspecialchars(__t('ppdb.card.rule_3_token', 'Token Ujian')) ?></strong><?= htmlspecialchars(__t('ppdb.card.rule_3_suffix', ' yang diberikan oleh Pengawas Ruang.')) ?></li>
                <li><?= htmlspecialchars(__t('ppdb.card.rule_4', 'Pakaian saat ujian & wawancara: Seragam sekolah asal atau kemeja rapi bersepatu.')) ?></li>
                <li><?= htmlspecialchars(__t('ppdb.card.rule_5', 'Pantau kelulusan seleksi secara berkala melalui laman PPDB Online dengan Nomor Registrasi Anda.')) ?></li>
            </ul>
        </div>

        <!-- Tanda Tangan Validasi -->
        <div class="grid grid-cols-2 gap-8 text-center text-xs pt-4 items-end">
            <div>
                <p class="text-slate-500 mb-16"><?= htmlspecialchars(__t('ppdb.card.student_sign', 'Calon Peserta Didik Baru,')) ?></p>
                <p class="font-bold text-slate-900 underline"><?= htmlspecialchars($student['full_name']) ?></p>
                <p class="text-[10px] text-slate-400">NISN. <?= htmlspecialchars($student['nisn']) ?></p>
            </div>
            <div>
                <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                    'custom_title' => __t('ppdb.card.committee', 'Panitia PPDB 2026/2027'),
                    'doc_type' => 'KARTU_PPDB',
                    'doc_num' => $student['registration_no'],
                    'student_name' => $student['full_name'],
                    'show_city_date' => true,
                    'align' => 'center'
                ]) ?>
            </div>
        </div>

    </div>

</body>
</html>
