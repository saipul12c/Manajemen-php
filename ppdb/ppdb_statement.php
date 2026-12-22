<?php
/**
 * DOKUMEN CETAK RESMI: SURAT PERNYATAAN & PAKTA INTEGRITAS PESERTA DIDIK BARU
 * Standar Kementerian Pendidikan, Kebudayaan, Riset, dan Teknologi
 * Diperlukan untuk berkas fisik daftar ulang bermaterai Rp 10.000.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';

$school_info = getSchoolSettings($pdo);
$reg_no = strtoupper(trim($_GET['reg'] ?? ''));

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

// Cek Hak Akses
$token = trim($_GET['token'] ?? '');
$is_admin_or_staff = isset($_SESSION['user_role']) && in_array($_SESSION['user_role'], ['administrator', 'staf', 'guru'], true);
$is_session_verified = isset($_SESSION['ppdb_verified_reg']) && $_SESSION['ppdb_verified_reg'] === $student['registration_no'];
$is_token_valid = !empty($token) && !empty($student['qr_token']) && hash_equals($student['qr_token'], $token);

if (!$is_admin_or_staff && !$is_session_verified && !$is_token_valid) {
    header("Location: ppdb.php?tab=cek&search=" . urlencode($student['registration_no']));
    exit;
}

$clean_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../') : '';
$logo_exists = !empty($clean_logo) && (strpos($clean_logo, 'http') === 0 || file_exists(dirname(__DIR__) . '/' . resolveAssetUrl($school_info['school_logo'])));

$academic_year = !empty($school_info['academic_year']) ? $school_info['academic_year'] : (date('Y') . '/' . (date('Y') + 1));

// URL verifikasi resmi & QR Code
$host = getSafeHttpHost();
$proto = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
$dir_path = dirname($_SERVER['PHP_SELF'] ?? '/');
$verify_url = "{$proto}://{$host}" . rtrim($dir_path, '/\\') . "/ppdb_verify.php?token=" . urlencode($student['qr_token'] ?? '');
$qr_image_url = "https://api.qrserver.com/v1/create-qr-code/?size=110x110&margin=3&data=" . urlencode($verify_url);

$stamp_img = !empty($school_info['school_stamp_image']) ? resolveAssetUrl($school_info['school_stamp_image'], '../') : '../uploads/signatures/default_stamp.svg';
$ks_ttd_img = !empty($school_info['headmaster_signature_image']) ? resolveAssetUrl($school_info['headmaster_signature_image'], '../') : '../uploads/signatures/default_headmaster_ttd.svg';
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('ppdb.statement.title_prefix', 'Pakta Integritas')) ?> - <?= htmlspecialchars($student['full_name']) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        body {
            font-family: 'Times New Roman', Times, serif;
            color: #111827;
            background-color: #f3f4f6;
            line-height: 1.45;
            font-size: 11pt;
            padding: 20px;
        }
        .page-container {
            max-width: 800px;
            margin: 0 auto;
            background: #ffffff;
            padding: 35px 45px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
            border-radius: 8px;
        }
        .toolbar {
            max-width: 800px;
            margin: 0 auto 16px auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #1e293b;
            padding: 12px 20px;
            border-radius: 12px;
            color: #ffffff;
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 13px;
        }
        .toolbar a, .toolbar button {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 13px;
            cursor: pointer;
            text-decoration: none;
            border: none;
            transition: all 0.15s ease;
        }
        .btn-back { background: rgba(255, 255, 255, 0.1); color: #e2e8f0; }
        .btn-back:hover { background: rgba(255, 255, 255, 0.2); color: #ffffff; }
        .btn-print { background: #059669; color: #ffffff; }
        .btn-print:hover { background: #047857; }

        .kop-surat {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 18px;
            padding-bottom: 12px;
            border-bottom: 3px double #000000;
            margin-bottom: 18px;
            text-align: center;
        }
        .kop-logo {
            width: 70px;
            height: 70px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 2px solid #0f172a;
            border-radius: 12px;
            font-size: 28px;
            font-weight: bold;
            color: #047857;
            background: #f8fafc;
        }
        .kop-header h4 {
            font-size: 10.5pt;
            font-weight: bold;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }
        .kop-header h2 {
            font-size: 14pt;
            font-weight: 900;
            letter-spacing: 1px;
            text-transform: uppercase;
            margin: 2px 0;
            color: #0f172a;
        }
        .kop-header p {
            font-size: 8.5pt;
            color: #374151;
        }

        .doc-title {
            text-align: center;
            margin-bottom: 16px;
        }
        .doc-title h3 {
            font-size: 12.5pt;
            font-weight: bold;
            text-transform: uppercase;
            text-decoration: underline;
            letter-spacing: 0.5px;
        }
        .doc-title .doc-num {
            font-size: 9.5pt;
            margin-top: 2px;
            font-weight: bold;
            color: #334155;
        }

        .data-table {
            width: 100%;
            margin-bottom: 10px;
            border-collapse: collapse;
            font-size: 10pt;
        }
        .data-table td {
            padding: 2.5px 0;
            vertical-align: top;
        }
        .data-table td.label { width: 32%; color: #1f2937; }
        .data-table td.colon { width: 3%; text-align: center; }
        .data-table td.value { width: 65%; font-weight: bold; color: #000000; }

        .rules-list {
            margin: 12px 0 16px 20px;
            font-size: 10pt;
            line-height: 1.5;
            text-align: justify;
        }
        .rules-list li {
            margin-bottom: 6px;
            padding-left: 4px;
        }

        .materai-box {
            width: 80px;
            height: 48px;
            border: 1px dashed #64748b;
            margin: 6px auto;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 7.5pt;
            font-family: ui-sans-serif, system-ui;
            color: #64748b;
            background: #fafafa;
        }

        .signatures {
            margin-top: 20px;
            display: flex;
            justify-content: space-between;
            page-break-inside: avoid;
            font-size: 10pt;
            text-align: center;
        }
        .sign-col { width: 44%; }
        .sign-name { font-weight: bold; text-decoration: underline; }

        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            body { background: #ffffff; padding: 0; }
            .page-container { box-shadow: none; padding: 0; max-width: 100%; border-radius: 0; }
            .toolbar { display: none !important; }
            @page { size: A4 portrait; margin: 15mm 15mm 15mm 15mm; }
        }
    </style>
</head>
<body>

    <!-- Toolbar Layar (Screen only) -->
    <div class="toolbar">
        <div style="display: flex; align-items: center; gap: 8px;">
            <i class="fa-solid fa-file-contract text-emerald-400"></i>
            <strong><?= htmlspecialchars(__t('ppdb.statement.toolbar_title', 'Format Dokumen: Pakta Integritas Calon Siswa Baru')) ?></strong>
        </div>
        <div style="display: flex; align-items: center; gap: 12px;">
            <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; color: #cbd5e1; user-select: none; font-size: 12px;">
                <input type="checkbox" id="toggleDigitalSig" checked onchange="toggleDigitalSignature(this)" style="cursor: pointer;">
                <span><?= htmlspecialchars(__t('ppdb.statement.digital_sign', 'Stempel & TTD Digital')) ?></span>
            </label>
            <a href="ppdb_card.php?reg=<?= urlencode($student['registration_no']) ?><?= !empty($student['qr_token']) ? '&token='.urlencode($student['qr_token']) : '' ?>" class="btn-back">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('ppdb.statement.back_card', 'Kembali ke Kartu')) ?>
            </a>
            <button onclick="window.print()" class="btn-print">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('ppdb.statement.print', 'Cetak Dokumen / Simpan PDF')) ?>
            </button>
        </div>
    </div>

    <div class="page-container">

        <!-- KOP SURAT RESMI -->
        <div class="kop-surat">
            <div class="kop-logo">
                <?php if ($logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_logo) ?>" alt="Logo" style="max-height: 65px; max-width: 65px; object-fit: contain;">
                <?php else: ?>
                    <i class="fa-solid fa-graduation-cap"></i>
                <?php endif; ?>
            </div>
            <div class="kop-header">
                <h4><?= htmlspecialchars(__t('ppdb.statement.kop_line', 'PEMERINTAH DAERAH PROVINSI PENDIDIKAN & KEBUDAYAAN')) ?></h4>
                <h2><?= htmlspecialchars($school_info['school_name'] ?? 'SISTEM MANAJEMEN AKADEMIK & PPDB') ?></h2>
                <p><?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan Raya No. 45') ?> | <?= htmlspecialchars(__t('ppdb.card.phone_label', 'Telp: ')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '-') ?></p>
                <p><?= htmlspecialchars(__t('ppdb.common.website_label', 'Website:')) ?> <?= htmlspecialchars($school_info['school_website'] ?? 'https://sekolah.sch.id') ?> | <?= htmlspecialchars(__t('ppdb.card.email_label', 'Email: ')) ?> <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?></p>
            </div>
        </div>

        <!-- JUDUL DOKUMEN -->
        <div class="doc-title">
            <h3><?= htmlspecialchars(__t('ppdb.statement.doc_title', 'SURAT PERNYATAAN & PAKTA INTEGRITAS PESERTA DIDIK BARU')) ?></h3>
            <div class="doc-num"><?= htmlspecialchars(__t('ppdb.statement.academic_year', 'TAHUN AJARAN')) ?> <?= htmlspecialchars($academic_year) ?></div>
        </div>

        <p style="font-size: 10pt; margin-bottom: 8px;"><?= htmlspecialchars(__t('ppdb.statement.intro', 'Yang bertanda tangan di bawah ini:')) ?></p>

        <!-- IDENTITAS PESERTA DIDIK -->
        <table class="data-table">
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_name', '1. Nama Lengkap Siswa')) ?></td>
                <td class="colon">:</td>
                <td class="value"><?= htmlspecialchars($student['full_name']) ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_nisn', '2. Nomor Induk Siswa Nasional (NISN)')) ?></td>
                <td class="colon">:</td>
                <td class="value font-mono"><?= htmlspecialchars($student['nisn']) ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_nik', '3. Nomor Induk Kependudukan (NIK)')) ?></td>
                <td class="colon">:</td>
                <td class="value font-mono"><?= htmlspecialchars($student['nik'] ?: '-') ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_birth', '4. Tempat, Tanggal Lahir')) ?></td>
                <td class="colon">:</td>
                <td class="value"><?= htmlspecialchars($student['birth_place']) ?>, <?= date('d F Y', strtotime($student['birth_date'])) ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_gender_religion', '5. Jenis Kelamin / Agama')) ?></td>
                <td class="colon">:</td>
                <td class="value"><?= $student['gender'] === 'L' ? __t('ppdb.common.male_plain', 'Laki-Laki') : __t('ppdb.common.female_plain', 'Perempuan') ?> / <?= htmlspecialchars($student['religion'] ?: __t('ppdb.religion.islam', 'Islam')) ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_prev_school', '6. Asal Sekolah')) ?></td>
                <td class="colon">:</td>
                <td class="value"><?= htmlspecialchars($student['previous_school']) ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_class', '7. Rombel / Kelas yang Diterima')) ?></td>
                <td class="colon">:</td>
                <td class="value" style="color: #047857;"><?= htmlspecialchars($student['class_name'] ?? __t('ppdb.statement.class_default', 'Kelas X (Fase E)')) ?><?= !empty($student['homeroom_teacher_name']) ? __t('ppdb.statement.homeroom_prefix', ' (Wali: ') . htmlspecialchars($student['homeroom_teacher_name']) . ')' : '' ?></td>
            </tr>
            <tr>
                <td class="label"><?= htmlspecialchars(__t('ppdb.statement.field_address', '8. Alamat Tempat Tinggal')) ?></td>
                <td class="colon">:</td>
                <td class="value" style="font-weight: normal;"><?= htmlspecialchars($student['address']) ?></td>
            </tr>
        </table>

        <p style="font-size: 10pt; margin-top: 8px; margin-bottom: 6px;"><?= htmlspecialchars(__t('ppdb.statement.declaration_1', 'Bersama ini menyatakan dengan sesungguhnya di hadapan Orang Tua/Wali dan Pihak Sekolah bahwa selama menjadi peserta didik di')) ?> <strong><?= htmlspecialchars($school_info['school_name'] ?? __t('ppdb.common.school', 'Sekolah')) ?></strong><?= htmlspecialchars(__t('ppdb.statement.declaration_2', ', saya berjanji:')) ?></p>

        <!-- BUTIR-BUTIR PAKTA INTEGRITAS RESMI -->
        <ol class="rules-list">
            <li><strong><?= htmlspecialchars(__t('ppdb.statement.rule_1_strong', 'Mentaati dan mematuhi seluruh peraturan, tata tertib, dan tata krama')) ?></strong> <?= htmlspecialchars(__t('ppdb.statement.rule_1_rest', 'yang berlaku di sekolah dengan penuh rasa tanggung jawab dan disiplin tinggi.')) ?></li>
            <li><strong><?= htmlspecialchars(__t('ppdb.statement.rule_2_strong', 'Menghormati dan menjunjung tinggi norma kesopanan')) ?></strong> <?= htmlspecialchars(__t('ppdb.statement.rule_2_rest', 'terhadap Kepala Sekolah, Bapak/Ibu Guru, Karyawan, serta sesama peserta didik di dalam maupun di luar lingkungan sekolah.')) ?></li>
            <li><strong><?= htmlspecialchars(__t('ppdb.statement.rule_3_strong', 'Bebas dari dan tidak akan pernah mengonsumsi, menyimpan, atau mengedarkan Narkotika, Psikotropika, Zat Adiktif (Narkoba), Minuman Keras')) ?></strong><?= htmlspecialchars(__t('ppdb.statement.rule_3_rest', ', serta tidak akan merokok di lingkungan sekolah maupun di luar sekolah saat mengenakan seragam sekolah.')) ?></li>
            <li><strong><?= htmlspecialchars(__t('ppdb.statement.rule_4_strong', 'Tidak akan terlibat dalam perkelahian pelajar (tawuran), tindak perundungan (*bullying / cyberbullying*), pemalakan')) ?></strong><?= htmlspecialchars(__t('ppdb.statement.rule_4_rest', ', membawa senjata tajam/senjata api, pornografi, vandalisme, maupun keanggotaan kelompok/geng terlarang.')) ?></li>
            <li><strong><?= htmlspecialchars(__t('ppdb.statement.rule_5_strong_1', 'Sanggup menerima sanksi tegas bertingkat')) ?></strong> <?= htmlspecialchars(__t('ppdb.statement.rule_5_rest_1', 'mulai dari teguran lisan, peringatan tertulis, skorsing, hingga')) ?> <strong><?= htmlspecialchars(__t('ppdb.statement.rule_5_strong_2', 'dikembalikan kepada Orang Tua/Wali (dikeluarkan dari sekolah)')) ?></strong> <?= htmlspecialchars(__t('ppdb.statement.rule_5_rest_2', 'apabila saya melanggar ketentuan dan butir pakta integritas di atas.')) ?></li>
        </ol>

        <p style="font-size: 10pt; line-height: 1.4; margin-bottom: 12px; text-indent: 20px;">
            <?= htmlspecialchars(__t('ppdb.statement.closing', 'Demikian Surat Pernyataan dan Pakta Integritas ini saya buat dengan sadar, sungguh-sungguh, dan tanpa adanya paksaan dari pihak mana pun untuk digunakan sebagai kelengkapan berkas fisik penerimaan peserta didik baru.')) ?>
        </p>

        <!-- LEMBAR TANDA TANGAN -->
        <div class="signatures">
            <div class="sign-col">
                <p><?= htmlspecialchars(__t('ppdb.statement.parent_approve', 'Mengetahui / Menyetujui,')) ?><br><?= htmlspecialchars(__t('ppdb.statement.parent_sign', 'Orang Tua / Wali Murid,')) ?></p>
                <div style="height: 65px;"></div>
                <p class="sign-name"><?= htmlspecialchars($student['parent_name']) ?></p>
                <p style="font-size: 9pt; color: #475569;"><?= htmlspecialchars(__t('ppdb.statement.contact_no', 'No. Kontak:')) ?> <?= htmlspecialchars($student['parent_phone']) ?></p>
            </div>

            <div class="sign-col">
                <p><?= htmlspecialchars($school_info['school_city'] ?? __t('ppdb.statement.city_default', 'Kota')) ?>, <?= htmlspecialchars(formatI18nDate(date('Y-m-d'))) ?><br><?= htmlspecialchars(__t('ppdb.statement.makes_statement', 'Yang Membuat Pernyataan,')) ?></p>
                <div class="materai-box"><?= htmlspecialchars(__t('ppdb.statement.stamp', 'Materai')) ?><br>Rp 10.000</div>
                <p class="sign-name"><?= htmlspecialchars($student['full_name']) ?></p>
                <p style="font-size: 9pt; color: #475569;">NISN. <?= htmlspecialchars($student['nisn']) ?></p>
            </div>
        </div>

        <div style="margin-top: 20px; text-align: center; font-size: 10pt; page-break-inside: avoid; position: relative;">
            <p><?= htmlspecialchars(__t('ppdb.statement.headmaster_knows', 'Mengetahui,')) ?><br><?= htmlspecialchars(__t('ppdb.statement.headmaster_prefix', 'Kepala')) ?> <?= htmlspecialchars($school_info['school_name'] ?? __t('ppdb.common.school', 'Sekolah')) ?></p>
            <div style="height: 65px; position: relative; display: flex; align-items: center; justify-content: center; margin: 4px 0;" class="digital-sig-container">
                <!-- <?= htmlspecialchars(__t('ppdb.card.stamp_alt', 'Stempel Sekolah'), ENT_QUOTES, 'UTF-8') ?> -->
                <img src="<?= htmlspecialchars($stamp_img) ?>" alt="<?= htmlspecialchars(__t('ppdb.card.stamp_alt', 'Stempel Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="digital-stamp" style="height: 65px; width: 65px; object-fit: contain; position: absolute; left: calc(50% - 55px); top: -2px; z-index: 1; opacity: 0.88;">
                <!-- Tanda Tangan <?= htmlspecialchars(__t('ppdb.statement.headmaster_prefix', 'Kepala')) ?> Sekolah -->
                <img src="<?= htmlspecialchars($ks_ttd_img) ?>" alt="<?= htmlspecialchars(__t('ppdb.card.signature_alt', 'TTD Kepala Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="digital-signature" style="height: 58px; max-width: 140px; object-fit: contain; position: relative; z-index: 2;">
            </div>
            <p class="sign-name"><?= htmlspecialchars($school_info['principal_name'] ?? __t('ppdb.statement.headmaster_default', 'Kepala Sekolah')) ?></p>
            <p style="font-size: 9pt; color: #475569;">NIP. <?= htmlspecialchars($school_info['principal_nip'] ?? '-') ?></p>
        </div>

        <!-- FOOTER VALIDASI QR CODE RESMI -->
        <div style="display: flex; align-items: center; justify-content: space-between; border-top: 1px solid #e2e8f0; padding-top: 12px; margin-top: 24px; font-size: 8pt; color: #64748b; page-break-inside: avoid;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <img src="<?= $qr_image_url ?>" alt="<?= htmlspecialchars(__t('ppdb.statement.qr_alt', 'QR Validasi'), ENT_QUOTES, 'UTF-8') ?>" style="width: 50px; height: 50px; border: 1px solid #cbd5e1; border-radius: 4px; padding: 2px; background: #fff;">
                <div>
                    <strong style="color: #0f172a; font-size: 8.5pt;"><?= htmlspecialchars(__t('ppdb.statement.qr_validation', 'Validasi Dokumen Digital PPDB Online')) ?></strong><br>
                    <?= htmlspecialchars(__t('ppdb.statement.qr_desc', 'Dokumen ini sah dan terverifikasi secara elektronik oleh Panitia PPDB.')) ?><br>
                    <?= htmlspecialchars(__t('ppdb.statement.token', 'Token:')) ?> <span style="font-family: monospace; font-weight: bold; color: #047857;"><?= htmlspecialchars(substr($student['qr_token'] ?? $student['registration_no'], 0, 20)) ?>...</span>
                </div>
            </div>
            <div style="text-align: right; font-size: 7.5pt;">
                <span><?= htmlspecialchars(__t('ppdb.statement.printed_at', 'Dicetak pada:')) ?> <strong><?= date('d/m/Y H:i:s') ?> WIB</strong></span><br>
                <span><?= htmlspecialchars(__t('ppdb.statement.registration_id', 'ID Registrasi:')) ?> <?= htmlspecialchars($student['registration_no']) ?></span>
            </div>
        </div>

    </div>

    <script>
    function toggleDigitalSignature(cb) {
        const stamp = document.querySelector('.digital-stamp');
        const sig = document.querySelector('.digital-signature');
        if (stamp) stamp.style.display = cb.checked ? 'block' : 'none';
        if (sig) sig.style.display = cb.checked ? 'block' : 'none';
    }
    </script>
</body>
</html>

