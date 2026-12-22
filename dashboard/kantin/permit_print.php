<?php
/**
 * Surat Izin Mitra Kantin (cetak)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
require_once __DIR__ . '/../../config/kantin_partner_helper.php';
requireLogin();
initKantinPartnerTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$partnerId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM kantin_partners WHERE id = ? AND status = 'approved' LIMIT 1");
$stmt->execute([$partnerId]);
$partner = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$partner) {
    http_response_code(404);
    exit(__t('kantin.permit.not_found', 'Surat izin tidak ditemukan.'));
}
if (!in_array($user_role, ['administrator', 'staf'], true) && !($user_role === 'mitra_kantin' && (int)$partner['user_id'] === $user_id)) {
    http_response_code(403);
    exit(__t('kantin.permit.access_denied', 'Akses ditolak.'));
}

$school = getSchoolSettings($pdo);
$schoolName = $school['school_name'] ?? __t('common.school_brand');
$headmasterName = $school['headmaster_name'] ?? __t('common.headmaster');
$headmasterNip = $school['headmaster_nip'] ?? '-';
$schoolAddress = $school['school_address'] ?? '';
$schoolPhone = $school['school_phone'] ?? '';

$baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . (function_exists('getSafeHttpHost') ? getSafeHttpHost() : ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$rootPath = preg_replace('/\/dashboard.*$/', '', rtrim(dirname($_SERVER['PHP_SELF'] ?? ''), '/\\'));
$verifyUrl = rtrim($baseUrl, '/') . $rootPath . '/verify_mitra_kantin.php?code=' . urlencode((string)$partner['permit_code']);
$qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=110x110&margin=0&data=' . urlencode($verifyUrl);

?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('kantin.permit.page_title', 'Surat Izin Mitra Kantin')) ?> - <?= htmlspecialchars((string)$partner['permit_number']) ?></title>
    <style>
        body { font-family: 'Times New Roman', Times, serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; }
        .sheet { max-width: 820px; margin: 0 auto; background: #fff; padding: 36px 42px; border: 1px solid #e2e8f0; }
        .kop { border-bottom: 3px double #0f172a; padding-bottom: 10px; text-align: center; }
        .kop h1 { margin: 0; font-size: 20px; letter-spacing: .02em; }
        .kop p { margin: 2px 0; font-size: 12px; }
        h2 { text-align: center; font-size: 16px; text-decoration: underline; margin: 22px 0 4px; letter-spacing: .04em; }
        .nomor { text-align: center; font-size: 12px; margin-bottom: 18px; }
        p, li { font-size: 13px; line-height: 1.65; text-align: justify; }
        table.data { width: 100%; font-size: 13px; margin: 10px 0; border-collapse: collapse; }
        table.data td { padding: 3px 4px; vertical-align: top; }
        table.data td:first-child { width: 190px; }
        ol.ketentuan { padding-left: 20px; }
        .footer { display: flex; justify-content: space-between; align-items: flex-start; margin-top: 26px; gap: 20px; }
        .sign { text-align: center; font-size: 13px; min-width: 280px; }
        .sign .space { height: 64px; }
        .sign .name { font-weight: bold; text-decoration: underline; }
        .qr { text-align: center; font-size: 10px; color: #475569; }
        .qr img { display: block; margin: 0 auto 4px; }
        .actions { max-width: 820px; margin: 0 auto 14px; display: flex; justify-content: flex-end; gap: 8px; }
        .btn { padding: 8px 16px; border-radius: 8px; border: none; cursor: pointer; font-size: 12px; font-weight: bold; text-decoration: none; }
        .btn-primary { background: #4f46e5; color: #fff; }
        .btn-light { background: #e2e8f0; color: #0f172a; }
        @media print { body { background: #fff; padding: 0; } .sheet { border: none; } .actions { display: none; } }
    </style>
</head>
<body>
    <div class="actions">
        <button type="button" class="btn btn-primary" onclick="window.print()"><?= htmlspecialchars(__t('kantin.permit.print', 'Cetak')) ?></button>
        <a href="partners.php?id=<?= (int)$partner['id'] ?>" class="btn btn-light"><?= htmlspecialchars(__t('kantin.common.back', 'Kembali')) ?></a>
    </div>

    <div class="sheet">
        <div class="kop">
            <h1><?= htmlspecialchars($schoolName) ?></h1>
            <p><?= htmlspecialchars($schoolAddress) ?></p>
            <p><?= $schoolPhone !== '' ? htmlspecialchars(__t('kantin.permit.phone_label', 'Telp.')) . ' ' . htmlspecialchars($schoolPhone) : '' ?></p>
        </div>

        <h2><?= htmlspecialchars(__t('kantin.permit.heading', 'SURAT IZIN USAHA KANTIN / KOPERASI SEKOLAH')) ?></h2>
        <div class="nomor"><?= htmlspecialchars(__t('kantin.permit.number', 'Nomor')) ?>: <strong><?= htmlspecialchars((string)$partner['permit_number']) ?></strong></div>

        <p><?= htmlspecialchars(__t('kantin.permit.intro_prefix', 'Yang bertanda tangan di bawah ini, Kepala')) ?> <?= htmlspecialchars($schoolName) ?><?= htmlspecialchars(__t('kantin.permit.intro_suffix', ', berdasarkan Undang-Undang Dasar Negara Republik Indonesia Tahun 1945, peraturan pemerintah yang berlaku di bidang pendidikan, kesehatan, perlindungan konsumen, dan perizinan usaha, serta ketentuan internal sekolah, dengan ini memberikan izin kepada:')) ?></p>

        <table class="data">
            <tr><td><?= htmlspecialchars(__t('kantin.permit.business_name', 'Nama Usaha')) ?></td><td>: <strong><?= htmlspecialchars((string)$partner['business_name']) ?></strong></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.owner', 'Pemilik / Penanggung Jawab')) ?></td><td>: <?= htmlspecialchars((string)$partner['applicant_name']) ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.business_type', 'Jenis Usaha')) ?></td><td>: <?= htmlspecialchars((string)($partner['business_type'] ?: __t('kantin.common.kantin_coop', 'Kantin / Koperasi'))) ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.unit_address', 'Alamat Unit')) ?></td><td>: <?= nl2br(htmlspecialchars((string)$partner['business_address'])) ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.contact', 'Kontak')) ?></td><td>: <?= htmlspecialchars((string)$partner['applicant_phone']) ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.permit_number', 'Nomor Izin')) ?></td><td>: <?= htmlspecialchars((string)$partner['permit_number']) ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.issued_at', 'Tanggal Terbit')) ?></td><td>: <?= htmlspecialchars(date('d F Y', strtotime((string)$partner['permit_issued_at']))) ?></td></tr>
            <tr><td><?= htmlspecialchars(__t('kantin.permit.valid_until', 'Berlaku Sampai')) ?></td><td>: <?= htmlspecialchars(date('d F Y', strtotime((string)$partner['permit_valid_until']))) ?></td></tr>
        </table>

        <p><?= htmlspecialchars(__t('kantin.permit.purpose', 'untuk menyelenggarakan usaha kantin/koperasi di lingkungan sekolah dengan ketentuan sebagai berikut:')) ?></p>
        <ol class="ketentuan">
            <li><?= htmlspecialchars(__t('kantin.permit.term_1', 'Menjual makanan dan minuman yang bersih, sehat, aman, dan dengan harga yang wajar.')) ?></li>
            <li><?= htmlspecialchars(__t('kantin.permit.term_2', 'Tidak menjual rokok, minuman keras, obat terlarang, atau produk yang dilarang peraturan perundang-undangan.')) ?></li>
            <li><?= htmlspecialchars(__t('kantin.permit.term_3', 'Menjaga kebersihan lingkungan dan mematuhi protokol kesehatan serta jam operasional yang ditetapkan sekolah.')) ?></li>
            <li><?= htmlspecialchars(__t('kantin.permit.term_4', 'Mengikuti ketentuan harga, laporan penjualan, dan bersedia diaudit oleh pihak sekolah.')) ?></li>
            <li><?= htmlspecialchars(__t('kantin.permit.term_5', 'Izin ini berlaku satu tahun dan dapat ditinjau atau dicabut apabila mitra melanggar ketentuan pemerintah, sekolah, atau hukum yang berlaku.')) ?></li>
        </ol>

        <p><?= htmlspecialchars(__t('kantin.permit.closing', 'Demikian surat izin ini dibuat untuk dipergunakan sebagaimana mestinya.')) ?></p>

        <div class="footer">
            <div class="qr">
                <img src="<?= htmlspecialchars($qrUrl) ?>" alt="<?= htmlspecialchars(__t('kantin.permit.qr_alt', 'QR Verifikasi'), ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars(__t('kantin.permit.qr_scan', 'Pindai untuk memverifikasi')) ?><br><?= htmlspecialchars(__t('kantin.permit.qr_authenticity', 'keaslian surat izin ini.')) ?>
            </div>
            <div class="sign">
                <?= htmlspecialchars(date('d F Y', strtotime((string)$partner['permit_issued_at']))) ?><br>
                <?= htmlspecialchars(__t('kantin.permit.headmaster', 'Kepala')) ?> <?= htmlspecialchars($schoolName) ?>
                <div class="space"></div>
                <div class="name"><?= htmlspecialchars($headmasterName) ?></div>
                <div>NIP. <?= htmlspecialchars($headmasterNip) ?></div>
            </div>
        </div>
    </div>
</body>
</html>
