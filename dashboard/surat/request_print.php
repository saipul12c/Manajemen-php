<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$req_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($req_id <= 0) {
    header("Location: requests.php?error=invalid_id");
    exit;
}

$school_info = getSchoolSettings($pdo);

// Ambil data permohonan surat
$stmt = $pdo->prepare("
    SELECT r.*, u.name as applicant_name, u.role as applicant_role, u.nisn, u.address as applicant_address,
           u.gender, u.phone as applicant_phone, u.email as applicant_email,
           c.name as class_name, p.name as processor_name
    FROM service_requests r
    JOIN users u ON r.user_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN users p ON r.processed_by = p.id
    WHERE r.id = ?
");
$stmt->execute([$req_id]);
$req = $stmt->fetch();

if (!$req) {
    header("Location: requests.php?error=not_found");
    exit;
}
$document_data = json_decode((string)($req['document_data_json'] ?? ''), true);
if (!is_array($document_data)) {
    $document_data = [];
}
$is_external_recipient = !empty($req['recipient_name']) || !empty($req['recipient_organization']);
$external_recipient_label = trim((string)($req['recipient_name'] ?? ''));
if (!empty($req['recipient_organization'])) {
    $external_recipient_label = trim($external_recipient_label . ' · ' . $req['recipient_organization']);
}

// Cek hak akses: staf/admin, pemilik surat, atau orang tua dari siswa yang bersangkutan
$is_owner = ($req['user_id'] == $user_id);
$is_parent_of_student = false;
if ($user_role === 'orang_tua') {
    $chk_ps = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?");
    $chk_ps->execute([$user_id, $req['user_id']]);
    $is_parent_of_student = (bool) $chk_ps->fetch();
}

if (!in_array($user_role, ['staf', 'administrator'], true) && !$is_owner && !$is_parent_of_student) {
    header("Location: requests.php?error=unauthorized");
    exit;
}

// Surat resmi hanya dapat dicetak apabila telah disetujui dan berstatus 'selesai'
if ($req['status'] !== 'selesai' && !in_array($user_role, ['staf', 'administrator'], true)) {
    header("Location: requests.php?error=not_approved");
    exit;
}

$letter_number = getServiceRequestLetterNumber($pdo, $req);
$created_time = strtotime($req['created_at']);

$page_title = __t('surat.request_print.page_title_prefix', 'Surat Resmi') . ' - ' . htmlspecialchars($req['request_type']);

// Nama hari dalam Bahasa Indonesia
$hari_indo = [
    'Sunday' => __t('surat.request_print.date.sunday', 'Minggu'), 'Monday' => __t('surat.request_print.date.monday', 'Senin'), 'Tuesday' => __t('surat.request_print.date.tuesday', 'Selasa'),
    'Wednesday' => __t('surat.request_print.date.wednesday', 'Rabu'), 'Thursday' => __t('surat.request_print.date.thursday', 'Kamis'), 'Friday' => __t('surat.request_print.date.friday', 'Jumat'), 'Saturday' => __t('surat.request_print.date.saturday', 'Sabtu')
];
$target_time = !empty($req['target_date']) ? strtotime($req['target_date']) : time();
$nama_hari = $hari_indo[date('l', $target_time)] ?? date('l', $target_time);

// Nama bulan dalam Bahasa Indonesia
$bulan_indo = [
    1 => __t('surat.request_print.date.january', 'Januari'), 2 => __t('surat.request_print.date.february', 'Februari'), 3 => __t('surat.request_print.date.march', 'Maret'), 4 => __t('surat.request_print.date.april', 'April'), 5 => __t('surat.request_print.date.may', 'Mei'), 6 => __t('surat.request_print.date.june', 'Juni'),
    7 => __t('surat.request_print.date.july', 'Juli'), 8 => __t('surat.request_print.date.august', 'Agustus'), 9 => __t('surat.request_print.date.september', 'September'), 10 => __t('surat.request_print.date.october', 'Oktober'), 11 => __t('surat.request_print.date.november', 'November'), 12 => __t('surat.request_print.date.december', 'Desember')
];
function tglIndo($date_str, $bulan_indo) {
    if (!$date_str) return '-';
    $t = strtotime($date_str);
    $d = date('j', $t);
    $m = $bulan_indo[(int)date('n', $t)] ?? date('F', $t);
    $y = date('Y', $t);
    return "$d $m $y";
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
        @media print {
            body { background: white !important; color: black !important; padding: 0 !important; }
            .no-print { display: none !important; }
            .print-paper { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: 100% !important; margin: 0 !important; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col items-center p-4 sm:p-8 font-serif antialiased">

    <!-- Action Bar -->
    <div class="no-print w-full max-w-3xl mb-6 flex items-center justify-between font-sans">
        <a href="requests.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('surat.request_print.action.back', 'Kembali ke Layanan Surat')) ?>
        </a>
        <div class="flex items-center gap-2">
            <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition inline-flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('surat.request_print.action.print', 'Cetak / Simpan PDF')) ?>
            </button>
        </div>
    </div>

    <!-- LEMBAR SURAT RESMI DINAS SEKOLAH -->
    <div class="print-paper w-full max-w-3xl rounded-3xl border border-white/15 bg-white text-slate-900 p-8 sm:p-14 shadow-2xl">
        
        <!-- KOP SURAT DINAS PEMERINTAH / LEMBAGA PENDIDIKAN -->
        <div class="relative pb-4 mb-6 border-b-4 border-slate-900" style="border-bottom-style: double;">
            <div class="flex items-center justify-center gap-5">
                <?php if (!empty($school_info['school_logo']) && (strpos($school_info['school_logo'], 'uploads/') !== false || strpos($school_info['school_logo'], 'http') !== false || file_exists(__DIR__ . '/../../' . $school_info['school_logo']))): ?>
                    <img src="<?= htmlspecialchars(resolveAssetUrl($school_info['school_logo'], '../../')) ?>" alt="<?= htmlspecialchars(__t('surat.request_print.letterhead.logo_alt', 'Logo Sekolah')) ?>" class="h-20 w-20 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-20 w-20 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0 shadow-sm">
                        <i class="fa-solid fa-graduation-cap text-3xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-sans">
                    <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('surat.request_print.letterhead.government', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                    <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('surat.request_print.letterhead.education_office', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name']) ?>
                    </h1>
                    <p class="text-xs text-slate-600 mt-0.5">
                        <?= htmlspecialchars($school_info['school_address']) ?>
                    </p>
                    <p class="text-[11px] text-slate-500 font-mono mt-0.5">
                        <?= htmlspecialchars(__t('surat.request_print.letterhead.phone', 'Telp')) ?>: <?= htmlspecialchars($school_info['school_phone']) ?> | <?= htmlspecialchars(__t('surat.request_print.letterhead.email', 'Email')) ?>: <?= htmlspecialchars($school_info['school_email']) ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- ========================================================= -->
        <!-- FORMAT 1: SURAT UNDANGAN / PANGGILAN ORANG TUA / WALI -->
        <!-- ========================================================= -->
        <?php if (stripos($req['request_type'], 'Undangan') !== false || stripos($req['request_type'], 'Panggilan') !== false): ?>

            <div class="font-sans text-xs space-y-1 mb-6 text-slate-800">
                <div class="flex justify-between">
                    <div class="space-y-1">
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?></span>
                            <span class="col-span-2 font-mono font-bold">: <?= htmlspecialchars($letter_number) ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.attachment', 'Lampiran')) ?></span>
                            <span class="col-span-2">: - (<?= htmlspecialchars(__t('surat.request_print.common.nil', 'Nihil')) ?>)</span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.subject', 'Perihal')) ?></span>
                            <span class="col-span-2 font-semibold text-slate-900">: <u><?= htmlspecialchars(__t('surat.request_print.invitation.subject', 'Undangan Pertemuan Orang Tua/Wali')) ?></u></span>
                        </div>
                    </div>
                    <div class="text-right">
                        <p>Jakarta, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                    </div>
                </div>

                <div class="pt-4">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.to', 'Kepada Yth.')) ?></p>
                    <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.invitation.parent_from', 'Bapak / Ibu Orang Tua / Wali Murid dari:')) ?></p>
                    <p class="font-semibold text-slate-900 pl-4"><?= htmlspecialchars($req['applicant_name']) ?> (<?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student', 'Siswa')) ?>)</p>
                    <p class="text-slate-600 pl-4"><?= htmlspecialchars($req['applicant_address'] ?: __t('surat.request_print.common.at_place', 'Di Tempat')) ?></p>
                </div>
            </div>

            <div class="space-y-3.5 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= htmlspecialchars(__t('surat.request_print.common.respectfully', 'Dengan hormat,')) ?>
                </p>
                <p>
                    <?= __tf('surat.request_print.invitation.intro', ['school' => htmlspecialchars($school_info['school_name'])], 'Sehubungan dengan program pembinaan peserta didik serta koordinasi perkembangan akademik dan tata tertib di <strong>:school</strong>, bersama ini kami mengharapkan kehadiran Bapak/Ibu Orang Tua/Wali Murid pada:') ?>
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('surat.request_print.common.day_date', 'Hari / Tanggal')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'], $bulan_indo) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('surat.request_print.invitation.time', 'Waktu')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.invitation.time_value', '09.00 WIB s.d Selesai')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('surat.request_print.invitation.place', 'Tempat')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.invitation.place_value', 'Ruang Bimbingan Konseling (BK) / Tata Usaha')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium"><?= htmlspecialchars(__t('surat.request_print.invitation.agenda', 'Agenda Pertemuan')) ?></span>
                        <span class="col-span-3 text-slate-900 font-semibold">: <?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.invitation.default_agenda', 'Koordinasi Perkembangan Belajar dan Pembinaan Siswa')) ?></span>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.invitation.closing', 'Mengingat pentingnya agenda tersebut demi kemajuan pendidikan putra/putri Bapak/Ibu, kami sangat mengharapkan kehadiran Bapak/Ibu tepat pada waktu yang telah ditentukan. Atas perhatian dan kerja sama yang baik, kami ucapkan terima kasih.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN AKTIF SISWA -->
        <?php elseif ($req['request_type'] === 'Surat Keterangan Aktif Siswa'): ?>
            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase underline decoration-2"><?= htmlspecialchars(__t('surat.request_print.active.title', 'Surat Keterangan Aktif Siswa')) ?></h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>
            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p><?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?>, <?= htmlspecialchars(__t('surat.request_print.common.certifies_that', 'menerangkan bahwa')) ?>:</p>
                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.name', 'Nama')) ?>: <strong><?= htmlspecialchars($req['applicant_name']) ?></strong></p>
                    <p>NISN: <?= htmlspecialchars($req['nisn'] ?: __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                </div>
                <p><?= __tf('surat.request_print.active.body', ['year' => htmlspecialchars($school_info['academic_year']), 'purpose' => htmlspecialchars($req['notes'] ?: 'administrasi pendidikan')], 'Nama tersebut tercatat sebagai peserta didik aktif pada data sekolah untuk tahun ajaran <strong>:year</strong>. Surat ini diterbitkan untuk keperluan: <em>:purpose</em>.') ?></p>
                <p><?= htmlspecialchars(__t('surat.request_print.active.note', 'Surat ini menerangkan status yang tercatat pada sekolah dan tidak menggantikan dokumen resmi lain yang diterbitkan instansi berwenang.')) ?></p>
            </div>

        <!-- FORMAT: KETERANGAN DOMISILI BERDASARKAN DATA SEKOLAH -->
        <?php elseif ($req['request_type'] === 'Surat Keterangan Domisili Siswa (Data Sekolah)'): ?>
            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase underline decoration-2"><?= htmlspecialchars(__t('surat.request_print.domicile.title', 'Surat Keterangan Alamat Siswa')) ?></h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>
            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p><?= htmlspecialchars(__t('surat.request_print.domicile.intro', 'Yang bertanda tangan di bawah ini menerangkan berdasarkan data yang tersimpan dan telah ditinjau pada administrasi sekolah bahwa:')) ?></p>
                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.name', 'Nama')) ?>: <strong><?= htmlspecialchars($req['applicant_name']) ?></strong></p>
                    <p>NISN: <?= htmlspecialchars($req['nisn'] ?: __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.domicile.address_confirmed', 'Alamat yang dicatat/dikonfirmasi')) ?>: <strong><?= nl2br(htmlspecialchars($document_data['domicile_address'] ?? $req['applicant_address'] ?? '')) ?></strong></p>
                </div>
                <p><?= htmlspecialchars(__t('surat.request_print.domicile.note', 'Keterangan ini hanya menjelaskan alamat yang dicatat/dikonfirmasi dalam administrasi sekolah. Dokumen ini bukan surat keterangan domisili yang diterbitkan pemerintah daerah.')) ?></p>
                <p><?= htmlspecialchars(__t('surat.request_print.common.purpose', 'Keperluan')) ?>: <em><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.common.administration_purpose', 'administrasi pendidikan')) ?></em>.</p>
            </div>

        <!-- FORMAT: PERNYATAAN PENGHASILAN ORANG TUA/WALI -->
        <?php elseif ($req['request_type'] === 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)'): ?>
            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase underline decoration-2"><?= htmlspecialchars(__t('surat.request_print.income.title', 'Pernyataan Penghasilan Orang Tua / Wali')) ?></h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>
            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p><?= htmlspecialchars(__t('surat.request_print.income.intro', 'Saya yang bertanda tangan di bawah ini, orang tua/wali dari:')) ?></p>
                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.student_name', 'Nama siswa')) ?>: <strong><?= htmlspecialchars($req['applicant_name']) ?></strong></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.income.guardian_name', 'Nama orang tua/wali')) ?>: <strong><?= htmlspecialchars($document_data['guardian_name'] ?? '') ?></strong></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.income.declared_income', 'Penghasilan per bulan yang saya nyatakan')) ?>: <strong><?= htmlspecialchars(formatRupiah((float)($document_data['monthly_income'] ?? 0))) ?></strong></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.income.income_source', 'Sumber penghasilan')) ?>: <?= htmlspecialchars($document_data['income_source'] ?? '') ?></p>
                </div>
                <p><?= htmlspecialchars(__t('surat.request_print.income.note', 'Data penghasilan di atas merupakan pernyataan pihak orang tua/wali dan bukan hasil penetapan atau verifikasi penghasilan oleh sekolah. Pihak sekolah hanya mencatat dokumen permohonan ini; pemohon bertanggung jawab atas kebenaran pernyataannya.')) ?></p>
                <p><?= htmlspecialchars(__t('surat.request_print.common.purpose', 'Keperluan')) ?>: <em><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.common.administration_purpose', 'administrasi pendidikan')) ?></em>.</p>

                <div class="mt-8 flex justify-end font-sans text-xs">
                    <div class="text-center">
                        <p><?= htmlspecialchars($school_info['doc_city'] ?? 'Jakarta') ?>, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                        <p class="mt-1"><?= htmlspecialchars(__t('surat.request_print.income.declares', 'Yang menyatakan,')) ?></p>
                        <div class="h-16"></div>
                        <p class="font-bold underline"><?= htmlspecialchars($document_data['guardian_name'] ?? '') ?></p>
                        <p class="text-[11px] text-slate-600"><?= htmlspecialchars(__t('surat.request_print.income.parent_guardian', 'Orang Tua / Wali')) ?></p>
                    </div>
                </div>
                <p class="text-[11px] font-sans text-slate-500 italic"><?= htmlspecialchars(__t('surat.request_print.income.verification_note', 'Pengesahan Kepala Sekolah tercantum pada blok tanda tangan di bawah.')) ?></p>
            </div>

        <!-- FORMAT: SURAT KETERANGAN TIDAK MAMPU BERDASARKAN DATA SEKOLAH -->
        <?php elseif (stripos($req['request_type'], 'SKTM') !== false): ?>
            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase underline decoration-2"><?= htmlspecialchars(__t('surat.request_print.sktm.title', 'Keterangan / Rekomendasi Administrasi Sosial Siswa')) ?></h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>
            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p><?= htmlspecialchars(__t('surat.request_print.sktm.intro', 'Berdasarkan data peserta didik yang tercatat dan dokumen pendukung yang diajukan serta ditinjau oleh petugas sekolah, diterangkan bahwa:')) ?></p>
                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.name', 'Nama')) ?>: <strong><?= htmlspecialchars($req['applicant_name']) ?></strong></p>
                    <p>NISN: <?= htmlspecialchars($req['nisn'] ?: __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                </div>
                <p><?= __tf('surat.request_print.sktm.body', ['purpose' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.sktm.default_purpose', 'pengajuan bantuan pendidikan'))], 'Surat ini merupakan keterangan/rekomendasi administrasi sekolah untuk keperluan <em>:purpose</em>. Surat ini tidak menetapkan status sosial-ekonomi dan keputusan bantuan tetap menjadi kewenangan instansi penyelenggara.') ?></p>
                <?php if (!empty($req['attachment_url'])): ?><p class="font-sans text-xs text-slate-600"><?= htmlspecialchars(__t('surat.request_print.sktm.attachment_note', 'Bukti pendukung telah dilampirkan dalam berkas permohonan.')) ?></p><?php endif; ?>
            </div>

        <!-- FORMAT: DISPENSASI KEGIATAN -->
        <?php elseif (stripos($req['request_type'], 'Dispensasi') !== false): ?>
            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase underline decoration-2"><?= htmlspecialchars(__t('surat.request_print.dispensation.title', 'Surat Izin Dispensasi Kegiatan')) ?></h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>
            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p><?= htmlspecialchars(__t('surat.request_print.dispensation.intro', 'Kepada Yth. Bapak/Ibu Guru, diberikan dispensasi kepada peserta didik berikut:')) ?></p>
                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.name', 'Nama')) ?>: <strong><?= htmlspecialchars($req['applicant_name']) ?></strong></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.dispensation.activity_date', 'Tanggal kegiatan')) ?>: <strong><?= htmlspecialchars(tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo)) ?></strong></p>
                </div>
                <p><?= __tf('surat.request_print.dispensation.body', ['purpose' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.dispensation.default_purpose', 'kegiatan yang telah disetujui sekolah'))], 'Dispensasi diberikan untuk keperluan kegiatan berikut: <em>:purpose</em>. Kehadiran dan tugas belajar selama kegiatan tetap dikoordinasikan dengan guru mata pelajaran.') ?></p>
            </div>

        <!-- FORMAT: SURAT IZIN SAKIT -->
        <?php elseif (stripos($req['request_type'], 'Sakit') !== false): ?>
            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase underline decoration-2"><?= htmlspecialchars(__t('surat.request_print.sick.title', 'Surat Keterangan Izin Sakit Siswa')) ?></h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>
            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p><?= htmlspecialchars(__t('surat.request_print.sick.intro', 'Permohonan izin sakit peserta didik berikut telah diterima dan dicatat oleh sekolah:')) ?></p>
                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.name', 'Nama')) ?>: <strong><?= htmlspecialchars($req['applicant_name']) ?></strong></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.common.class', 'Kelas')) ?>: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></p>
                    <p><?= htmlspecialchars(__t('surat.request_print.sick.permit_date', 'Tanggal izin')) ?>: <strong><?= htmlspecialchars(tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo)) ?></strong></p>
                </div>
                <p><?= htmlspecialchars(__t('surat.request_print.sick.applicant_note', 'Catatan pemohon')) ?>: <em><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.sick.default_reason', 'Izin sakit')) ?></em>.</p>
                <p><?= htmlspecialchars(__t('surat.request_print.sick.disclaimer', 'Dokumen ini mencatat izin yang disampaikan pemohon dan bukan diagnosis atau surat keterangan medis dari tenaga kesehatan.')) ?></p>
            </div>

        <!-- FORMAT 2: SURAT KETERANGAN KELULUSAN (SKL) SEMENTARA -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Lulus') !== false || stripos($req['request_type'], 'SKL') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.skl.title', 'SURAT KETERANGAN LULUS SEMENTARA')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?><?= __tf('surat.request_print.skl.intro', ['year' => htmlspecialchars($school_info['academic_year'])], ', berdasarkan kriteria kelulusan peserta didik dan hasil Rapat Pleno Dewan Guru tentang Kelulusan Tahun Ajaran <strong>:year</strong>, dengan ini menerangkan bahwa:') ?>
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.last_rombel', 'Kelas / Rombel Terakhir')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.grade_twelve', 'Kelas XII')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.address', 'Alamat Tempat Tinggal')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <div class="my-6 py-4 px-6 text-center border-2 border-slate-900 bg-slate-50 rounded-2xl shadow-sm">
                    <span class="text-xs uppercase font-sans font-bold tracking-widest text-slate-600 block"><?= htmlspecialchars(__t('surat.request_print.skl.declared', 'Dinyatakan:')) ?></span>
                    <span class="text-3xl font-black font-sans tracking-widest text-emerald-700 uppercase mt-1 block"><?= htmlspecialchars(__t('surat.request_print.skl.passed', 'L U L U S')) ?></span>
                    <span class="text-[11px] font-sans text-slate-500 mt-1 block"><?= htmlspecialchars(__t('surat.request_print.skl.from_school', 'Dari Satuan Pendidikan')) ?> <?= htmlspecialchars($school_info['school_name']) ?></span>
                </div>

                <p>
                    <?= __tf('surat.request_print.skl.body', ['purpose' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.skl.default_purpose', 'Melanjutkan Pendidikan ke Perguruan Tinggi / Melamar Pekerjaan'))], 'Surat Keterangan Lulus (SKL) ini bersifat <strong>sementara</strong> dan berlaku sah sampai dengan diterbitkannya Ijazah asli fisik, serta dapat dipergunakan untuk keperluan: <em>":purpose"</em>.') ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.common.closing_interested', 'Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya bagi pihak-pihak yang berkepentingan.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 3: SURAT KETERANGAN BERKELAKUAN BAIK (SKBB) -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Berkelakuan Baik') !== false || stripos($req['request_type'], 'SKBB') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.skbb.title', 'SURAT KETERANGAN BERKELAKUAN BAIK')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.common.certifies_that', 'menerangkan bahwa')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.rombel', 'Kelas / Rombel')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student_participant', 'Peserta Didik')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.address', 'Alamat Tempat Tinggal')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    <?= __tf('surat.request_print.skbb.body', ['school' => htmlspecialchars($school_info['school_name'])], 'Berdasarkan buku catatan kedisiplinan sekolah dan data unit Bimbingan Konseling (BK), peserta didik tersebut di atas selama mengikuti proses pendidikan di <strong>:school</strong> memiliki dedikasi, integritas, dan budi pekerti yang <strong>BAIK</strong>, serta:') ?>
                </p>

                <ol class="list-decimal ml-8 space-y-1 font-sans text-xs text-slate-700">
                    <li><?= htmlspecialchars(__t('surat.request_print.skbb.item1', 'Tidak pernah terlibat dalam tindak pidana, kriminalitas, perkelahian, ataupun tawuran antarpelajar.')) ?></li>
                    <li><?= htmlspecialchars(__t('surat.request_print.skbb.item2', 'Bebas dan tidak pernah terlibat dalam penyalahgunaan Narkotika, Psikotropika, dan Zat Adiktif (NAPZA).')) ?></li>
                    <li><?= htmlspecialchars(__t('surat.request_print.skbb.item3', 'Tidak sedang menjalani pembinaan disiplin atau sanksi pelanggaran tata tertib sekolah tingkat berat.')) ?></li>
                </ol>

                <p>
                    <?= __tf('surat.request_print.skbb.purpose', ['purpose' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.skbb.default_purpose', 'Melanjutkan Pendidikan ke Jenjang Berikutnya / Keperluan Kedinasan'))], 'Surat keterangan ini diterbitkan secara sah dan objektif untuk memenuhi kelengkapan persyaratan: <em>":purpose"</em>.') ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.skbb.closing', 'Demikian surat keterangan ini dibuat dengan sebenarnya agar dapat dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 4: SURAT KETERANGAN PINDAH / MUTASI SISWA -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Pindah') !== false || stripos($req['request_type'], 'Mutasi') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.pindah.title', 'SURAT KETERANGAN PINDAH SEKOLAH (MUTASI SISWA)')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?>, <?= htmlspecialchars(__t('surat.request_print.pindah.intro', 'atas dasar permohonan tertulis dari Orang Tua / Wali Murid, dengan ini menerangkan bahwa')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.pindah.last_class', 'Kelas Terakhir')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student', 'Siswa')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.pindah.parent_address', 'Alamat Orang Tua/Wali')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    <?= __tf('surat.request_print.pindah.body', ['date' => tglIndo($req['target_date'], $bulan_indo), 'school' => htmlspecialchars($school_info['school_name'])], 'Terhitung mulai tanggal <strong>:date</strong>, telah resmi disetujui pindah/mutasi keluar dari <strong>:school</strong> ke sekolah tujuan:') ?>
                </p>

                <div class="my-3 p-4 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-500 font-medium"><?= htmlspecialchars(__t('surat.request_print.pindah.destination_label', 'Sekolah Tujuan Mutasi:')) ?></span>
                    <p class="text-sm font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.pindah.default_destination', 'Sesuai permohonan kepindahan orang tua/wali murid')) ?></p>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.pindah.note', 'Surat ini diterbitkan berdasarkan data administrasi sekolah pada saat pemrosesan. Status tanggungan perpustakaan dan keuangan dapat diperiksa melalui modul Bebas Tanggungan sebelum dokumen ini digunakan.')) ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.pindah.closing', 'Demikian surat keterangan pindah sekolah ini diberikan untuk dapat dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN PERINGKAT PARALEL & PRESTASI    -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Ranking') !== false || stripos($req['request_type'], 'Peringkat') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.ranking.title', 'SURAT KETERANGAN PERINGKAT PARALEL & PRESTASI SISWA')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.common.certifies_student', 'menerangkan bahwa peserta didik')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.rombel', 'Kelas / Rombel')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student_participant', 'Peserta Didik')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.academic_year', 'Tahun Ajaran')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['academic_year']) ?></span>
                    </div>
                </div>

                <p>
                    <?= __tf('surat.request_print.ranking.body', ['school' => htmlspecialchars($school_info['school_name'])], 'Berdasarkan hasil pengolahan data Kumpulan Nilai Siswa (Leger Nilai) dan Rapat Dewan Pendidik, yang bersangkutan selama menempuh pembelajaran di <strong>:school</strong> telah menunjukkan dedikasi belajar serta prestasi akademik yang unggul, dengan rincian capaian:') ?>
                </p>

                <?php
                $rank_value = trim((string)($document_data['ranking_position'] ?? ''));
                $avg_value = trim((string)($document_data['ranking_average'] ?? ''));
                $predicate_value = trim((string)($document_data['ranking_predicate'] ?? ''));
                $fill_value = '……………………';
                ?>
                <div class="my-4 grid grid-cols-3 gap-3 font-sans text-center">
                    <div class="p-3.5 bg-blue-50/70 border border-blue-200 rounded-2xl">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-blue-700 block"><?= htmlspecialchars(__t('surat.request_print.ranking.rank_label', 'Peringkat (Ranking)')) ?></span>
                        <span class="text-2xl font-black text-blue-900 mt-0.5 block"><?= htmlspecialchars($rank_value !== '' ? $rank_value : $fill_value) ?></span>
                        <span class="text-[10px] text-blue-600 mt-0.5 block"><?= htmlspecialchars(__t('surat.request_print.ranking.rank_category', 'Kategori Paralel Angkatan')) ?></span>
                    </div>
                    <div class="p-3.5 bg-emerald-50/70 border border-emerald-200 rounded-2xl">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-700 block"><?= htmlspecialchars(__t('surat.request_print.ranking.average_label', 'Rata-Rata Nilai')) ?></span>
                        <span class="text-2xl font-black text-emerald-900 mt-0.5 block"><?= htmlspecialchars($avg_value !== '' ? $avg_value : $fill_value) ?></span>
                        <span class="text-[10px] text-emerald-600 mt-0.5 block"><?= htmlspecialchars(__t('surat.request_print.ranking.average_scale', 'Skala Kumulatif 100')) ?></span>
                    </div>
                    <div class="p-3.5 bg-amber-50/70 border border-amber-200 rounded-2xl">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-amber-700 block"><?= htmlspecialchars(__t('surat.request_print.ranking.predicate_label', 'Predikat Prestasi')) ?></span>
                        <span class="text-2xl font-black text-amber-900 mt-0.5 block"><?= htmlspecialchars($predicate_value !== '' ? $predicate_value : $fill_value) ?></span>
                        <span class="text-[10px] text-amber-600 mt-0.5 block"><?= htmlspecialchars(__t('surat.request_print.ranking.eligible_status', 'Status Siswa Eligible')) ?></span>
                    </div>
                </div>
                <p class="text-[11px] text-slate-500 font-sans italic"><?= htmlspecialchars(__t('surat.request_print.ranking.note', 'Angka capaian diisi dan diverifikasi oleh petugas Tata Usaha berdasarkan leger nilai resmi.')) ?></p>

                <div class="my-3 p-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-500 font-semibold"><?= htmlspecialchars(__t('surat.request_print.ranking.purpose_label', 'Tujuan / Keperluan Penerbitan:')) ?></span>
                    <p class="text-sm font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.ranking.default_purpose', 'Persyaratan Pendaftaran Seleksi Nasional Berdasarkan Prestasi (SNBP) PTN / Pengajuan Beasiswa Unggulan')) ?></p>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.ranking.closing', 'Demikian surat keterangan prestasi ini diterbitkan dengan sebenar-benarnya untuk dapat dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT REKOMENDASI USULAN BANTUAN PIP / KIP        -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'PIP') !== false || stripos($req['request_type'], 'KIP') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.pip.title', 'SURAT REKOMENDASI USULAN PROGRAM INDONESIA PINTAR (PIP)')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.common.certifies_that', 'menerangkan bahwa')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.student_name_title', 'Nama Siswa')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.rombel', 'Kelas / Rombel')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student_participant', 'Peserta Didik')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.address', 'Alamat Tempat Tinggal')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    <?= __t('surat.request_print.pip.body', 'Berdasarkan verifikasi faktual Data Pokok Pendidikan (Dapodik) dan pertimbangan kondisi sosial ekonomi orang tua/wali murid, nama peserta didik tersebut di atas dengan ini <strong>DIUSULKAN / DIREKOMENDASIKAN</strong> sebagai penerima bantuan personal pembiayaan pendidikan:') ?>
                </p>

                <div class="my-4 p-4 text-center border-2 border-slate-900 bg-slate-50 rounded-2xl shadow-sm">
                    <span class="text-xs uppercase font-sans font-bold tracking-widest text-slate-600 block"><?= htmlspecialchars(__t('surat.request_print.pip.category_label', 'Kategori Rekomendasi:')) ?></span>
                    <span class="text-2xl font-black font-sans tracking-wide text-blue-900 uppercase mt-0.5 block">PROGRAM INDONESIA PINTAR (PIP / KIP)</span>
                    <span class="text-[11px] font-sans text-slate-500 mt-1 block"><?= htmlspecialchars(__t('surat.request_print.pip.year_label', 'Tahun Anggaran')) ?> <?= htmlspecialchars($school_info['academic_year']) ?></span>
                </div>

                <div class="font-sans text-xs space-y-1 text-slate-700 bg-slate-50 p-3.5 rounded-xl border border-slate-200">
                    <span class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.pip.consideration_label', 'Pertimbangan Kelayakan Sekolah:')) ?></span>
                    <ol class="list-decimal pl-5 space-y-0.5 mt-1">
                        <li><?= htmlspecialchars(__t('surat.request_print.pip.item1', 'Peserta didik terdaftar aktif dan berdisiplin tinggi dalam mengikuti seluruh proses pembelajaran.')) ?></li>
                        <li><?= htmlspecialchars(__t('surat.request_print.pip.item2', 'Keluarga peserta didik terkategori rentan miskin/kurang mampu dan layak mendapatkan intervensi bantuan sosial pendidikan.')) ?></li>
                        <li><?= htmlspecialchars(__t('surat.request_print.pip.item3', 'Bantuan dibutuhkan guna menunjang kebutuhan operasional studi, seragam, dan perlengkapan sekolah.')) ?></li>
                    </ol>
                </div>

                <div class="my-3 p-3 bg-blue-50 border border-blue-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-600 font-semibold"><?= htmlspecialchars(__t('surat.request_print.pip.purpose_label', 'Tujuan Surat:')) ?></span>
                    <p class="text-xs font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.pip.default_purpose', 'Aktivasi Rekening Simpanan Pelajar (SimPel) di Bank Penyalur (BRI/BNI) / Usulan Kuota Bantuan PIP Kemendikbudristek')) ?></p>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.pip.closing', 'Demikian surat rekomendasi ini diterbitkan untuk dipergunakan sebagai kelengkapan administrasi aktivasi dan penyaluran bantuan Program Indonesia Pintar.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN PEMBETULAN DOKUMEN / RALAT (SKPI)-->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Pembetulan') !== false || stripos($req['request_type'], 'Ralat') !== false || stripos($req['request_type'], 'SKPI') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.skpi.title', 'SURAT KETERANGAN PEMBETULAN DATA DOKUMEN PENDIDIKAN')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?>, <?= htmlspecialchars(__t('surat.request_print.skpi.intro', 'berdasarkan Peraturan Menteri Pendidikan, Kebudayaan, Riset, dan Teknologi tentang Tata Kelola Blanko Ijazah dan Pembetulan Kesalahan Tulis Dokumen Pendidikan, menerangkan bahwa')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.student_name_title', 'Nama Siswa')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.skpi.graduate_class', 'Kelas / Lulusan')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.alumni_student', 'Alumni / Peserta Didik')) ?></span>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.skpi.reason', 'Terdapat kekeliruan administratif / kesalahan penulisan (saltik) pada dokumen resmi sekolah (Ijazah / Buku Rapor / Surat Tanda Tamat Belajar), sehingga perlu diadakan perbaikan ralat dengan rincian:')) ?>
                </p>

                <!-- Tabel Ralat Dokumen -->
                <div class="my-4 border border-slate-300 rounded-xl overflow-hidden font-sans text-xs">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                                <th class="p-2.5 font-bold w-12 text-center"><?= htmlspecialchars(__t('surat.request_print.common.no', 'No')) ?></th>
                                <th class="p-2.5 font-bold w-40"><?= htmlspecialchars(__t('surat.request_print.skpi.table_description', 'Uraian / Komponen Data')) ?></th>
                                <th class="p-2.5 font-bold text-rose-700"><?= htmlspecialchars(__t('surat.request_print.skpi.table_old', 'Data Semula Tertulis (Keliru)')) ?></th>
                                <th class="p-2.5 font-bold text-emerald-700"><?= htmlspecialchars(__t('surat.request_print.skpi.table_new', 'Data Seharusnya (Perbaikan Benar)')) ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <?php
                            $skpi_fill = '………………………………';
                            $skpi_old_name = trim((string)($document_data['skpi_old_name'] ?? ''));
                            $skpi_new_name = trim((string)($document_data['skpi_new_name'] ?? ''));
                            $skpi_old_nisn = trim((string)($document_data['skpi_old_nisn'] ?? ''));
                            $skpi_new_nisn = trim((string)($document_data['skpi_new_nisn'] ?? ''));
                            ?>
                            <tr>
                                <td class="p-2.5 text-center font-bold">1</td>
                                <td class="p-2.5 font-semibold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.skpi.student_name', 'Nama Lengkap Siswa')) ?></td>
                                <td class="p-2.5 font-mono text-rose-800 line-through"><?= htmlspecialchars($skpi_old_name !== '' ? $skpi_old_name : $skpi_fill) ?></td>
                                <td class="p-2.5 font-mono font-bold text-emerald-800"><?= htmlspecialchars($skpi_new_name !== '' ? $skpi_new_name : $skpi_fill) ?></td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">2</td>
                                <td class="p-2.5 font-semibold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.skpi.identity', 'NISN / Identitas Induk')) ?></td>
                                <td class="p-2.5 font-mono text-rose-800 line-through"><?= htmlspecialchars($skpi_old_nisn !== '' ? $skpi_old_nisn : $skpi_fill) ?></td>
                                <td class="p-2.5 font-mono font-bold text-emerald-800"><?= htmlspecialchars($skpi_new_nisn !== '' ? $skpi_new_nisn : $skpi_fill) ?></td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">3</td>
                                <td class="p-2.5 font-semibold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.skpi.reference_note', 'Catatan Dokumen Rujukan')) ?></td>
                                <td colspan="2" class="p-2.5 text-slate-700 italic">
                                    <?= htmlspecialchars(__t('surat.request_print.skpi.reference_note_body', 'Diselaraskan secara resmi dengan Akta Kelahiran dan Kartu Keluarga (KK) yang sah.')) ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="my-3 p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-600 font-semibold"><?= htmlspecialchars(__t('surat.request_print.skpi.correction_details', 'Rincian / Keterangan Pembetulan:')) ?></span>
                    <p class="text-xs font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.skpi.default_note', 'Pembetulan ejaan huruf nama dan validasi keabsahan data kesiswaan sesuai dokumen kependudukan resmi.')) ?></p>
                </div>

                <p>
                    <?= __t('surat.request_print.skpi.legal_note', 'Surat Keterangan Pembetulan ini merupakan <strong>satu kesatuan yang sah dan tidak terpisahkan</strong> dari fisik dokumen ijazah/rapor asli serta mempunyai kekuatan hukum yang sama.') ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.skpi.closing', 'Demikian surat keterangan ralat ini diterbitkan untuk dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 5: SURAT REKOMENDASI BEASISWA / PRESTASI -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Rekomendasi') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.recommendation.title', 'SURAT REKOMENDASI SEKOLAH')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.recommendation.intro', 'dengan ini memberikan rekomendasi penuh kepada peserta didik')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.rombel', 'Kelas / Rombel')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student_participant', 'Peserta Didik')) ?></span>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.recommendation.body', 'Berdasarkan evaluasi capaian akademik, kedisiplinan, serta potensi pengembangan bakat dan minat yang bersangkutan selama belajar di sekolah kami, pihak sekolah memberikan rekomendasi untuk mengikuti / menerima:')) ?>
                </p>

                <div class="my-3 p-4 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-500 font-medium"><?= htmlspecialchars(__t('surat.request_print.recommendation.program_label', 'Tujuan / Program Rekomendasi:')) ?></span>
                    <p class="text-sm font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.recommendation.default_program', 'Program Beasiswa Pendidikan / Partisipasi Kompetisi & Perlombaan')) ?></p>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.recommendation.support', 'Pihak sekolah senantiasa mendukung sepenuhnya keikutsertaan siswa tersebut demi tercapainya prestasi yang optimal dan pengembangan diri berkelanjutan.')) ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.recommendation.closing', 'Demikian surat rekomendasi ini dibuat dengan penuh tanggung jawab untuk dapat dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT KHUSUS: SURAT PERINTAH TUGAS (SPT) GURU / PEGAWAI  -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'SPT') !== false || stripos($req['request_type'], 'Tugas') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.spt.title', 'SURAT PERINTAH TUGAS (SPT)')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <div class="font-sans text-xs space-y-1 mb-2">
                    <p class="font-bold text-slate-700 uppercase"><?= htmlspecialchars(__t('surat.request_print.spt.basis_heading', 'DASAR PENUGASAN:')) ?></p>
                    <ol class="list-decimal pl-5 space-y-0.5 text-slate-600">
                        <li><?= htmlspecialchars(__t('surat.request_print.spt.basis1', 'Undang-Undang Republik Indonesia Nomor 14 Tahun 2005 tentang Guru dan Dosen.')) ?></li>
                        <li><?= htmlspecialchars(__t('surat.request_print.spt.basis2', 'Peraturan Pemerintah Nomor 19 Tahun 2017 tentang Perubahan atas PP No. 74 Tahun 2008 tentang Guru.')) ?></li>
                        <li><?= __tf('surat.request_print.spt.basis3', ['school' => htmlspecialchars($school_info['school_name']), 'year' => htmlspecialchars($school_info['academic_year'])], 'Program Kerja dan Rencana Kegiatan Anggaran Sekolah (RKAS) :school Tahun Ajaran :year.') ?></li>
                    </ol>
                </div>

                <div class="text-center font-bold text-slate-900 py-1 font-sans tracking-wider border-y border-dashed border-slate-300">
                    <?= htmlspecialchars(__t('surat.request_print.spt.order_heading', 'MEMERINTAHKAN:')) ?>
                </div>

                <div class="space-y-2">
                    <p class="font-sans text-xs font-bold text-slate-700"><?= htmlspecialchars(__t('surat.request_print.spt.to_staff', 'Kepada Pegawai / Pendidik:')) ?></p>
                    <div class="my-2 ml-4 space-y-1.5 font-sans text-xs bg-slate-50 p-3.5 rounded-xl border border-slate-200">
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                            <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nip', 'NIP / NUPTK / ID')) ?></span>
                            <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'GTK-'.sprintf('%04d', $req['user_id'])) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.position', 'Jabatan / Peran')) ?></span>
                            <span class="col-span-3 text-slate-900">: <?= $req['applicant_role'] === 'guru' ? htmlspecialchars(__t('surat.request_print.common.role_teacher', 'Guru / Tenaga Pendidik')) : ($req['applicant_role'] === 'staf' ? htmlspecialchars(__t('surat.request_print.common.role_staff', 'Tenaga Kependidikan / Tata Usaha')) : htmlspecialchars(__t('surat.request_print.common.role_student', 'Peserta Didik Terpilih'))) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.work_unit', 'Unit Kerja')) ?></span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                        </div>
                    </div>
                </div>

                <div class="space-y-2">
                    <p class="font-sans text-xs font-bold text-slate-700"><?= htmlspecialchars(__t('surat.request_print.spt.task_heading', 'Untuk Melaksanakan Tugas:')) ?></p>
                    <div class="my-2 ml-4 space-y-2 font-sans text-xs">
                        <div class="p-3 bg-blue-50/60 rounded-xl border border-blue-200/80">
                            <span class="text-slate-500 font-semibold"><?= htmlspecialchars(__t('surat.request_print.spt.task_detail', 'Rincian / Uraian Tugas:')) ?></span>
                            <p class="text-sm font-bold text-slate-900 mt-1"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.spt.default_task', 'Melaksanakan tugas kedinasan / pembinaan kompetensi / koordinasi kurikulum / kepengawasan kegiatan sekolah.')) ?></p>
                        </div>
                        <div class="grid grid-cols-4 pt-1">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.day_date', 'Hari / Tanggal')) ?></span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.spt.time', 'Waktu / Jadwal')) ?></span>
                            <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.spt.time_value', '08.00 WIB s/d Selesai')) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.spt.place', 'Tempat Pelaksanaan')) ?></span>
                            <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.spt.place_value', 'Lokasi / Lembaga Penyelenggara Terkait')) ?></span>
                        </div>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.spt.closing', 'Demikian Surat Perintah Tugas ini diterbitkan untuk dilaksanakan dengan sebaik-baiknya dan penuh rasa tanggung jawab. Setelah melaksanakan tugas, yang bersangkutan diwajibkan menyerahkan laporan hasil pelaksanaan tugas tertulis kepada Kepala Sekolah.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT KHUSUS: SURAT KETERANGAN BEBAS TANGGUNGAN SEKOLAH (3-IN-1 CLEARANCE) -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Bebas Tanggungan') !== false || stripos($req['request_type'], 'Clearance') !== false): 
            $clearance_check = getStudentClearanceStatus($pdo, (int)$req['user_id']);
        ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.clearance.title', 'SURAT KETERANGAN BEBAS TANGGUNGAN SEKOLAH')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.common.certifies_student', 'menerangkan bahwa peserta didik')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: __t('surat.request_print.common.not_recorded', 'Belum tercatat')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.last_rombel', 'Kelas / Rombel Terakhir')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.grade_twelve', 'Kelas XII')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.address', 'Alamat Tempat Tinggal')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.clearance.intro', 'Telah menyelesaikan seluruh kewajiban administrasi, akademik, dan tata tertib sekolah dengan verifikasi data lintas divisi sebagai berikut:')) ?>
                </p>

                <!-- Tabel Verifikasi 3-in-1 Clearance -->
                <div class="my-4 border border-slate-300 rounded-xl overflow-hidden font-sans text-xs">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                                <th class="p-2.5 font-bold w-12 text-center"><?= htmlspecialchars(__t('surat.request_print.common.no', 'No')) ?></th>
                                <th class="p-2.5 font-bold"><?= htmlspecialchars(__t('surat.request_print.clearance.division', 'Divisi / Aspek Pemeriksaan')) ?></th>
                                <th class="p-2.5 font-bold"><?= htmlspecialchars(__t('surat.request_print.clearance.status_detail', 'Rincian Status')) ?></th>
                                <th class="p-2.5 font-bold text-center w-28"><?= htmlspecialchars(__t('surat.request_print.clearance.verification_status', 'Status Verifikasi')) ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <tr>
                                <td class="p-2.5 text-center font-bold">1</td>
                                <td class="p-2.5 font-semibold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.clearance.library_label', 'Perpustakaan & Pustaka Digital')) ?></td>
                                <td class="p-2.5 text-slate-600"><?= htmlspecialchars(__t('surat.request_print.clearance.library_detail', 'Telah mengembalikan seluruh buku pinjaman dan tidak memiliki denda keterlambatan buku fisik maupun digital.')) ?></td>
                                <td class="p-2.5 text-center">
                                    <span class="inline-block px-2 py-0.5 rounded font-bold text-[11px] <?= $clearance_check['library']['status'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-rose-100 text-rose-800 border border-rose-300' ?>">
                                        <?= $clearance_check['library']['status'] ? htmlspecialchars(__t('surat.request_print.clearance.library_clear', 'BEBAS PUSTAKA')) : htmlspecialchars(__t('surat.request_print.clearance.not_cleared', 'TERTUNGGAK')) ?>
                                    </span>
                                </td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">2</td>
                                <td class="p-2.5 font-semibold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.clearance.finance_label', 'Administrasi Keuangan & SPP')) ?></td>
                                <td class="p-2.5 text-slate-600"><?= htmlspecialchars(__t('surat.request_print.clearance.finance_detail', 'Telah menyelesaikan pembayaran SPP bulanan, uang kegiatan, dan sumbangan fasilitas sekolah.')) ?></td>
                                <td class="p-2.5 text-center">
                                    <span class="inline-block px-2 py-0.5 rounded font-bold text-[11px] <?= $clearance_check['finance']['status'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-rose-100 text-rose-800 border border-rose-300' ?>">
                                        <?= $clearance_check['finance']['status'] ? htmlspecialchars(__t('surat.request_print.clearance.finance_paid', 'LUNAS (NIHIL)')) : htmlspecialchars(__t('surat.request_print.clearance.not_cleared', 'TERTUNGGAK')) ?>
                                    </span>
                                </td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">3</td>
                                <td class="p-2.5 font-semibold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.clearance.counseling_label', 'Bimbingan Konseling & Tata Tertib')) ?></td>
                                <td class="p-2.5 text-slate-600"><?= htmlspecialchars(__t('surat.request_print.clearance.counseling_detail', 'Bebas dari sanksi pelanggaran tata tertib dan memiliki rekam jejak perilaku disiplin baik.')) ?></td>
                                <td class="p-2.5 text-center">
                                    <span class="inline-block px-2 py-0.5 rounded font-bold text-[11px] <?= $clearance_check['counseling']['status'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-amber-100 text-amber-800 border border-amber-300' ?>">
                                        <?= $clearance_check['counseling']['status'] ? htmlspecialchars(__t('surat.request_print.clearance.counseling_ok', 'MEMENUHI SYARAT')) : htmlspecialchars(__t('surat.request_print.clearance.counseling_followup', 'PERLU TINDAK LANJUT')) ?>
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <?php if ($clearance_check['is_cleared']): ?>
                    <div class="my-4 py-3 px-4 text-center border-2 border-slate-900 bg-slate-50 rounded-xl">
                        <span class="text-xs uppercase font-sans font-bold tracking-wider text-slate-700 block"><?= htmlspecialchars(__t('surat.request_print.clearance.decides', 'Menetapkan Bahwa Siswa:')) ?></span>
                        <span class="text-xl font-black font-sans tracking-wide text-slate-950 uppercase mt-0.5 block"><?= htmlspecialchars(__t('surat.request_print.clearance.released', 'DIBEBASKAN DARI SEGALA TANGGUNGAN SEKOLAH')) ?></span>
                    </div>
                <?php else: ?>
                    <div class="my-4 py-3 px-4 text-center border-2 border-rose-700 bg-rose-50 rounded-xl">
                        <span class="text-xs uppercase font-sans font-bold tracking-wider text-rose-700 block"><?= htmlspecialchars(__t('surat.request_print.clearance.verification_label', 'Status Verifikasi:')) ?></span>
                        <span class="text-lg font-black font-sans tracking-wide text-rose-800 uppercase mt-0.5 block"><?= htmlspecialchars(__t('surat.request_print.clearance.not_released', 'BELUM BEBAS TANGGUNGAN')) ?></span>
                        <span class="text-[11px] font-sans text-rose-700 block mt-1"><?= htmlspecialchars(__t('surat.request_print.clearance.finish_obligations', 'Selesaikan tanggungan yang tercatat di atas sebelum surat ini dinyatakan berlaku.')) ?></span>
                    </div>
                <?php endif; ?>

                <p>
                    <?= $clearance_check['is_cleared']
                        ? __t('surat.request_print.clearance.valid_note', 'Surat keterangan ini diterbitkan secara sah untuk dipergunakan sebagai kelengkapan pengambilan Ijazah, Surat Keterangan Lulus (SKL), atau persyaratan administrasi mutasi pindah sekolah.')
                        : __t('surat.request_print.clearance.pending_note', 'Lembar ini hanya merekap status tanggungan siswa dan belum dapat dipergunakan sebagai surat bebas tanggungan sampai seluruh tanggungan diselesaikan.') ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.clearance.closing', 'Demikian surat keterangan ini dibuat dengan sebenarnya untuk dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN AKTIF MENGAJAR (BEBAN KERJA GURU)-->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Mengajar') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.mengajar.title', 'SURAT KETERANGAN AKTIF MENGAJAR')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.common.certifies_that', 'menerangkan bahwa')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.mengajar.educator_name', 'Nama Pendidik')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nip', 'NIP / NUPTK / ID')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'GTK-'.sprintf('%04d', $req['user_id'])) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.mengajar.teacher_position', 'Jabatan Guru')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.mengajar.teacher_role_value', 'Guru Mata Pelajaran / Tenaga Pendidik')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.education_unit', 'Satuan Pendidikan')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                    </div>
                </div>

                <p>
                    <?= __tf('surat.request_print.mengajar.body', ['school' => htmlspecialchars($school_info['school_name']), 'year' => htmlspecialchars($school_info['academic_year'])], 'Adalah benar yang bersangkutan tercatat aktif melaksanakan kegiatan pembelajaran tatap muka di <strong>:school</strong> pada Tahun Ajaran <strong>:year</strong> dengan rincian beban tugas sebagai berikut:') ?>
                </p>

                <?php
                // Hitung beban mengajar nyata dari jadwal (1 JTM = 45 menit) dan tugas tambahan dari ekskul yang dipimpin.
                $jtm_hours = 0.0;
                $jtm_slots = 0;
                try {
                    $stmt_jtm = $pdo->prepare("SELECT COUNT(*) as slots, COALESCE(SUM(TIME_TO_SEC(TIMEDIFF(end_time, start_time))), 0) as seconds FROM timetables WHERE teacher_id = ?");
                    $stmt_jtm->execute([(int)$req['user_id']]);
                    $jtm_row = $stmt_jtm->fetch();
                    $jtm_slots = (int)($jtm_row['slots'] ?? 0);
                    $jtm_hours = $jtm_slots > 0 ? round(((int)($jtm_row['seconds'] ?? 0)) / 2700, 1) : 0.0;
                } catch (Throwable $e_jtm) {}
                $tugas_tambahan = 0;
                try {
                    $stmt_tt = $pdo->prepare("SELECT COUNT(*) FROM extracurriculars WHERE leader_instructor_id = ?");
                    $stmt_tt->execute([(int)$req['user_id']]);
                    $tugas_tambahan = (int)$stmt_tt->fetchColumn();
                } catch (Throwable $e_tt) {}
                $jtm_display = $jtm_slots > 0 ? rtrim(rtrim(number_format($jtm_hours, 1, ',', '.'), '0'), ',') . ' JTM' : '…………';
                $jtm_standard = $jtm_slots > 0 ? ($jtm_hours >= 24 ? __t('surat.request_print.mengajar.meets', 'MEMENUHI') : __t('surat.request_print.mengajar.not_meets', 'BELUM MEMENUHI')) : '…………';
                ?>
                <div class="my-4 grid grid-cols-3 gap-3 font-sans text-center text-xs">
                    <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl">
                        <span class="text-slate-600 font-semibold block"><?= htmlspecialchars(__t('surat.request_print.mengajar.face_to_face', 'Beban Mengajar Tatap Muka')) ?></span>
                        <span class="text-xl font-black text-blue-900 mt-1 block"><?= htmlspecialchars($jtm_display) ?></span>
                        <span class="text-[10px] text-blue-600 block"><?= __tf('surat.request_print.mengajar.hours_per_week', ['count' => $jtm_slots], 'Jam Pelajaran / Minggu (:count slot jadwal)') ?></span>
                    </div>
                    <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-xl">
                        <span class="text-slate-600 font-semibold block"><?= htmlspecialchars(__t('surat.request_print.mengajar.workload_standard', 'Standar Beban Kerja')) ?></span>
                        <span class="text-xl font-black text-emerald-900 mt-1 block"><?= htmlspecialchars($jtm_standard) ?></span>
                        <span class="text-[10px] text-emerald-600 block"><?= htmlspecialchars(__t('surat.request_print.mengajar.minimum_hours', 'Minimal 24 JTM / Minggu')) ?></span>
                    </div>
                    <div class="p-3 bg-indigo-50 border border-indigo-200 rounded-xl">
                        <span class="text-slate-600 font-semibold block"><?= htmlspecialchars(__t('surat.request_print.mengajar.additional_tasks', 'Tugas Tambahan')) ?></span>
                        <span class="text-xl font-black text-indigo-900 mt-1 block"><?= $tugas_tambahan > 0 ? htmlspecialchars(__tf('surat.request_print.mengajar.activity_count', ['count' => $tugas_tambahan], ':count Kegiatan')) : htmlspecialchars(__t('surat.request_print.mengajar.none', 'Tidak Ada')) ?></span>
                        <span class="text-[10px] text-indigo-600 block"><?= htmlspecialchars(__t('surat.request_print.mengajar.extracurricular_mentor', 'Pembina Ekstrakurikuler')) ?></span>
                    </div>
                </div>

                <div class="my-3 p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-600 font-semibold"><?= htmlspecialchars(__t('surat.request_print.mengajar.purpose_label', 'Tujuan Surat / Keterangan Penugasan:')) ?></span>
                    <p class="text-xs font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.mengajar.default_purpose', 'Pemberkasan Tunjangan Profesi Guru (TPG) / Sertifikasi Pendidik / Validasi Info GTK Kemendikbudristek')) ?></p>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.mengajar.integrity', 'Yang bersangkutan senantiasa menunjukkan integritas, profesionalisme, serta dedikasi yang tinggi dalam menjalankan amanah pendidikan.')) ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.mengajar.closing', 'Demikian surat keterangan aktif mengajar ini dibuat untuk dipergunakan sebagaimana mestinya.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN IZIN / CUTI PEGAWAI (GTK)        -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Cuti') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.cuti.title', 'SURAT IZIN CUTI PEGAWAI / PENDIDIK')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.cuti.intro', ['school' => htmlspecialchars($school_info['school_name'])], 'Berdasarkan surat permohonan cuti tertanggal yang diajukan oleh pegawai bersangkutan dan pertimbangan kelancaran kegiatan operasional sekolah, Kepala Sekolah <strong>:school</strong> dengan ini memberikan izin cuti kepada:') ?>
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.cuti.employee_id', 'NIP / ID Pegawai')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'PEG-'.sprintf('%04d', $req['user_id'])) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.position', 'Jabatan / Peran')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= $req['applicant_role'] === 'guru' ? htmlspecialchars(__t('surat.request_print.common.role_teacher', 'Guru / Tenaga Pendidik')) : htmlspecialchars(__t('surat.request_print.common.role_staff', 'Tenaga Kependidikan / Tata Usaha')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.work_unit', 'Unit Kerja')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                    </div>
                </div>

                <div class="my-4 space-y-2 font-sans text-xs">
                    <p class="font-bold text-slate-900 uppercase tracking-wide"><?= htmlspecialchars(__t('surat.request_print.cuti.rules_heading', 'Ketentuan Pelaksanaan Cuti:')) ?></p>
                    <div class="p-3.5 bg-amber-50/70 border border-amber-200 rounded-xl space-y-1 text-slate-800">
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.cuti.start_date', 'Mulai Tanggal')) ?></span>
                            <span class="col-span-3 font-bold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.cuti.reason', 'Alasan Cuti')) ?></span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.cuti.default_reason', 'Cuti Resmi Kedinasan (Cuti Tahunan / Bersalin / Keperluan Keluarga / Sakit)')) ?></span>
                        </div>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.cuti.delegation', 'Selama menjalankan masa cuti, tugas kedinasan dan pembelajaran tatap muka didelegasikan kepada guru piket / rekan sejawat yang ditunjuk. Setelah masa cuti selesai, yang bersangkutan wajib kembali aktif bertugas sebagaimana mestinya.')) ?>
                </p>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.cuti.closing', 'Demikian surat izin cuti ini diterbitkan untuk dipergunakan dengan penuh tanggung jawab.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KEPUTUSAN (SK) KEPALA SEKOLAH               -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Keputusan') !== false || stripos($req['request_type'], 'SK Kepala') !== false || stripos($req['request_type'], 'SK-KS') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-sm font-bold uppercase tracking-widest text-slate-700 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.sk.headmaster_decision', 'KEPUTUSAN KEPALA')) ?> <?= strtoupper(htmlspecialchars($school_info['school_name'])) ?>
                </h2>
                <p class="text-xs font-mono text-slate-700 mt-0.5"><?= htmlspecialchars(__t('surat.request_print.sk.number_label', 'NOMOR')) ?>: <?= htmlspecialchars($letter_number) ?></p>
                <div class="mt-3 pt-2 border-t border-slate-300">
                    <span class="text-[11px] font-sans font-bold uppercase tracking-wider text-slate-600 block"><?= htmlspecialchars(__t('surat.request_print.sk.about', 'TENTANG:')) ?></span>
                    <h3 class="text-sm font-black uppercase text-slate-950 font-sans mt-0.5">
                        <?= htmlspecialchars($req['notes'] ?: __tf('surat.request_print.sk.default_title', ['year' => $school_info['academic_year']], 'PENETAPAN PENUGASAN DAN PEMBAGIAN BEBAN TUGAS PEGAWAI / PANITIA KEGIATAN SEKOLAH TAHUN AJARAN :year')) ?>
                    </h3>
                </div>
            </div>

            <div class="space-y-3.5 text-xs font-sans leading-relaxed text-slate-800 text-justify">
                <div class="grid grid-cols-6 gap-2">
                    <span class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.sk.considering', 'Menimbang')) ?></span>
                    <div class="col-span-5 space-y-1">
                        <p><?= __tf('surat.request_print.sk.considering_a', ['school' => htmlspecialchars($school_info['school_name'])], 'a. bahwa demi kelancaran kegiatan operasional, peningkatan mutu pendidikan, dan tertib administrasi di :school;') ?></p>
                        <p><?= htmlspecialchars(__t('surat.request_print.sk.considering_b', 'b. bahwa nama pendidik/pegawai yang tercantum dalam keputusan ini dipandang cakap, berdedikasi, dan memenuhi syarat untuk melaksanakan tugas yang diamanahkan;')) ?></p>
                    </div>
                </div>

                <div class="grid grid-cols-6 gap-2">
                    <span class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.sk.remembering', 'Mengingat')) ?></span>
                    <div class="col-span-5 space-y-0.5">
                        <p><?= htmlspecialchars(__t('surat.request_print.sk.legal1', '1. Undang-Undang RI Nomor 20 Tahun 2003 tentang Sistem Pendidikan Nasional.')) ?></p>
                        <p><?= htmlspecialchars(__t('surat.request_print.sk.legal2', '2. Undang-Undang RI Nomor 14 Tahun 2005 tentang Guru dan Dosen.')) ?></p>
                        <p><?= __tf('surat.request_print.sk.legal3', ['school' => htmlspecialchars($school_info['school_name']), 'year' => htmlspecialchars($school_info['academic_year'])], '3. Rencana Kerja dan Anggaran Sekolah (RKAS) :school Tahun Ajaran :year.') ?></p>
                    </div>
                </div>

                <div class="text-center font-bold text-slate-900 py-1 tracking-widest border-y border-slate-300">
                    <?= htmlspecialchars(__t('surat.request_print.sk.decides', 'MEMUTUSKAN:')) ?>
                </div>

                <div class="space-y-1.5">
                    <div class="grid grid-cols-6 gap-2">
                        <span class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.sk.determines', 'MENETAPKAN')) ?></span>
                        <div class="col-span-5">
                            <?= __tf('surat.request_print.sk.first', ['name' => htmlspecialchars($req['applicant_name']), 'nip' => htmlspecialchars($req['nisn'] ?: 'GTK-'.sprintf('%04d', $req['user_id']))], '<strong>KESATU:</strong> Mengangkat dan menugaskan Saudara/i <strong>:name</strong> (NIP/ID: :nip) untuk melaksanakan tugas kedinasan sebagaimana tercantum dalam amanah keputusan ini.') ?>
                        </div>
                    </div>
                    <div class="grid grid-cols-6 gap-2">
                        <span class="font-bold text-slate-900"></span>
                        <div class="col-span-5">
                            <?= __t('surat.request_print.sk.second', '<strong>KEDUA:</strong> Masing-masing yang bersangkutan bertanggung jawab secara teknis dan administratif kepada Kepala Sekolah atas pelaksanaan amanah penugasan.') ?>
                        </div>
                    </div>
                    <div class="grid grid-cols-6 gap-2">
                        <span class="font-bold text-slate-900"></span>
                        <div class="col-span-5">
                            <?= __t('surat.request_print.sk.third', '<strong>KETIGA:</strong> Segala biaya yang timbul akibat pelaksanaan keputusan ini dibebankan pada anggaran operasional sekolah yang sah. Keputusan ini mulai berlaku sejak tanggal ditetapkan.') ?>
                        </div>
                    </div>
                </div>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT EDARAN RESMI SEKOLAH                        -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Edaran') !== false): ?>

            <div class="font-sans text-xs space-y-1 mb-6 text-slate-800">
                <div class="flex justify-between">
                    <div class="space-y-1">
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?></span>
                            <span class="col-span-2 font-mono font-bold">: <?= htmlspecialchars($letter_number) ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.attachment', 'Lampiran')) ?></span>
                            <span class="col-span-2">: -</span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.subject', 'Perihal')) ?></span>
                            <span class="col-span-2 font-semibold text-slate-900">: <u><?= htmlspecialchars(__t('surat.request_print.edaran.subject', 'SURAT EDARAN RESMI SEKOLAH')) ?></u></span>
                        </div>
                    </div>
                    <div class="text-right">
                        <p>Jakarta, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                    </div>
                </div>

                <div class="pt-4">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.to', 'Kepada Yth.')) ?></p>
                    <?php if ($is_external_recipient): ?>
                        <p class="font-bold text-slate-900"><?= htmlspecialchars($external_recipient_label) ?></p>
                        <?php if (!empty($req['recipient_address'])): ?><p class="text-slate-600 pl-4"><?= nl2br(htmlspecialchars($req['recipient_address'])) ?></p><?php endif; ?>
                    <?php else: ?>
                        <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.edaran.recipient', 'Bapak / Ibu Orang Tua / Wali Murid & Seluruh Warga Satuan Pendidikan')) ?></p>
                        <p class="font-semibold text-slate-700 pl-4"><?= htmlspecialchars($school_info['school_name']) ?></p>
                        <p class="text-slate-600 pl-4"><?= htmlspecialchars(__t('surat.request_print.common.at_place', 'Di Tempat')) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="space-y-3.5 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= htmlspecialchars(__t('surat.request_print.common.respectfully', 'Dengan hormat,')) ?>
                </p>
                <p>
                    <?= __tf('surat.request_print.edaran.intro', ['school' => htmlspecialchars($school_info['school_name'])], 'Dalam rangka optimalisasi penyelenggaraan kegiatan belajar mengajar serta agenda kalender pendidikan di <strong>:school</strong>, bersama ini pihak sekolah menyampaikan edaran resmi:') ?>
                </p>

                <div class="my-4 p-4 font-sans text-xs bg-slate-50 border border-slate-200 rounded-xl leading-relaxed text-slate-800">
                    <span class="font-bold text-slate-900 block mb-1.5 uppercase tracking-wide"><?= htmlspecialchars(__t('surat.request_print.edaran.notice_heading', 'Pemberitahuan & Ketetapan:')) ?></span>
                    <?= nl2br(htmlspecialchars($req['notes'] ?: __t('surat.request_print.edaran.default_notice', "1. Kegiatan Belajar Mengajar (KBM) dan presensi kehadiran dilaksanakan secara penuh sesuai jadwal resmi sekolah.\n2. Seluruh peserta didik wajib mematuhi ketentuan tata tertib dan berpakaian seragam lengkap.\n3. Informasi lebih lanjut dan layanan administrasi terpadu dapat diakses melalui portal resmi sekolah."))) ?>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.edaran.closing', 'Demikian surat edaran ini disampaikan. Atas perhatian, dukungan, dan kerja sama yang baik dari Bapak/Ibu sekalian, kami haturkan terima kasih.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT PERMOHONAN KERJASAMA / KUNJUNGAN LUAR       -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Permohonan') !== false || stripos($req['request_type'], 'Kerjasama') !== false || stripos($req['request_type'], 'Kunjungan') !== false): ?>

            <div class="font-sans text-xs space-y-1 mb-6 text-slate-800">
                <div class="flex justify-between">
                    <div class="space-y-1">
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?></span>
                            <span class="col-span-2 font-mono font-bold">: <?= htmlspecialchars($letter_number) ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.attachment', 'Lampiran')) ?></span>
                            <span class="col-span-2">: <?= __tf('surat.request_print.kerjasama.lampiran_value', ['count' => 1], ':count (Satu) Berkas Proposal') ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.subject', 'Perihal')) ?></span>
                            <span class="col-span-2 font-semibold text-slate-900">: <u><?= htmlspecialchars(__t('surat.request_print.kerjasama.subject', 'Permohonan Kunjungan / Kerjasama')) ?></u></span>
                        </div>
                    </div>
                    <div class="text-right">
                        <p>Jakarta, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                    </div>
                </div>

                <div class="pt-4">
                    <p><?= htmlspecialchars(__t('surat.request_print.common.to', 'Kepada Yth.')) ?></p>
                    <?php if ($is_external_recipient): ?>
                        <p class="font-bold text-slate-900 pl-4"><?= htmlspecialchars($external_recipient_label) ?></p>
                        <?php if (!empty($req['recipient_address'])): ?><p class="text-slate-600 pl-4"><?= nl2br(htmlspecialchars($req['recipient_address'])) ?></p><?php else: ?><p class="text-slate-600 pl-4"><?= htmlspecialchars(__t('surat.request_print.common.at_place', 'Di Tempat')) ?></p><?php endif; ?>
                    <?php else: ?>
                        <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.request_print.kerjasama.recipient', 'Pimpinan Instansi / Lembaga Mitra / Dunia Industri:')) ?></p>
                        <p class="font-semibold text-slate-900 pl-4"><?= htmlspecialchars($req['applicant_name']) ?></p>
                        <p class="text-slate-600 pl-4"><?= htmlspecialchars(__t('surat.request_print.common.at_place', 'Di Tempat')) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="space-y-3.5 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= htmlspecialchars(__t('surat.request_print.common.respectfully', 'Dengan hormat,')) ?>
                </p>
                <p>
                    <?= htmlspecialchars(__t('surat.request_print.kerjasama.intro', 'Dalam rangka perluasan wawasan vokasi, kompetensi praktis peserta didik, serta penguatan sinergi kemitraan antara satuan pendidikan dengan dunia industri dan instansi terkait, kami bermaksud mengajukan permohonan kunjungan observasi / kemitraan kedinasan pada:')) ?>
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.day_date', 'Hari / Tanggal')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.kerjasama.agenda_label', 'Agenda / Tujuan')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.kerjasama.default_agenda', 'Kunjungan Observasi Edukatif / Kemitraan Program Kerja Lapangan (PKL)')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.kerjasama.participants_label', 'Peserta Rombongan')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.kerjasama.participants_value', 'Peserta Didik Terpilih & Guru Pendamping')) ?> <?= htmlspecialchars($school_info['school_name']) ?></span>
                    </div>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.kerjasama.closing', 'Besar harapan kami Bapak/Ibu pimpinan berkenan memberikan izin, arahan, dan kesempatan kepada peserta didik kami untuk melaksanakan kegiatan tersebut. Atas perhatian dan kesediaan kerjasama yang baik, kami ucapkan terima kasih.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: BERITA ACARA SERAH TERIMA (BAST) IJAZAH / DOKUMEN -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'BAST') !== false || stripos($req['request_type'], 'Serah Terima') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.bast.title', 'BERITA ACARA SERAH TERIMA (BAST) IJAZAH & DOKUMEN ASLI')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.bast.intro', ['day' => $nama_hari, 'date' => tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo), 'school' => htmlspecialchars($school_info['school_name'])], 'Pada hari ini, <strong>:day</strong> tanggal <strong>:date</strong>, bertempat di Ruang Layanan Tata Usaha <strong>:school</strong>, kami yang bertanda tangan di bawah ini:') ?>
                </p>

                <div class="my-3 space-y-2 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="space-y-1">
                        <span class="font-bold text-slate-900 block"><?= htmlspecialchars(__t('surat.request_print.bast.first_party', 'I. PIHAK PERTAMA (Yang Menyerahkan):')) ?></span>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bast.name_officer', 'Nama / Petugas')) ?></span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.bast.officer_value', 'Petugas Layanan Tata Usaha')) ?> <?= htmlspecialchars($school_info['school_name']) ?></span>
                        </div>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bast.position', 'Jabatan')) ?></span>
                            <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.bast.position_value', 'Pengelola Arsip dan Layanan Dokumen Kesiswaan')) ?></span>
                        </div>
                    </div>

                    <div class="space-y-1 pt-2 border-t border-slate-200">
                        <span class="font-bold text-slate-900 block"><?= htmlspecialchars(__t('surat.request_print.bast.second_party', 'II. PIHAK KEDUA (Yang Menerima):')) ?></span>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                            <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                        </div>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bast.identity', 'NISN / Identitas')) ?></span>
                            <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                        </div>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bast.recipient_status', 'Status Penerima')) ?></span>
                            <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.bast.recipient_status_value', 'Peserta Didik / Orang Tua / Wali Murid Yang Sah')) ?></span>
                        </div>
                    </div>
                </div>

                <div class="font-sans text-xs space-y-1.5 text-slate-700 bg-blue-50/60 p-3.5 rounded-xl border border-blue-200">
                    <span class="font-bold text-slate-900 block"><?= htmlspecialchars(__t('surat.request_print.bast.clause_heading', 'Klausul Serah Terima Dokumen:')) ?></span>
                    <ol class="list-decimal pl-5 space-y-1 text-slate-800">
                        <li><?= __tf('surat.request_print.bast.item1', ['docs' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.bast.default_docs', 'Ijazah Asli, Transkrip Nilai / Rapor Hasil Belajar, dan Surat Keterangan Lulus (SKL)'))], 'PIHAK PERTAMA telah menyerahkan secara fisik dan langsung kepada PIHAK KEDUA berupa: <strong>:docs</strong>.') ?></li>
                        <li><?= htmlspecialchars(__t('surat.request_print.bast.item2', 'PIHAK KEDUA telah memeriksa kelengkapan fisik, foto, sidik tiga jari, dan ejaan identitas, serta menyatakan menerima dokumen dalam keadaan baik, lengkap, dan sah.')) ?></li>
                        <li><?= __t('surat.request_print.bast.item3', 'Penyerahan dokumen ini dilakukan secara resmi dan <strong>bebas dari segala bentuk pungutan biaya apapun</strong>.') ?></li>
                    </ol>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.bast.closing', 'Demikian Berita Acara Serah Terima (BAST) ini dibuat dalam rangkap yang memiliki kekuatan pembuktian yang sama bagi kedua belah pihak.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: BERITA ACARA PELAKSANAAN ASESMEN / UJIAN (BAP)    -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'BAP') !== false || stripos($req['request_type'], 'Pelaksanaan') !== false || stripos($req['request_type'], 'Asesmen') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars(__t('surat.request_print.bap.title', 'BERITA ACARA PELAKSANAAN ASESMEN / UJIAN RESMI')) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.bap.intro', ['day' => $nama_hari, 'date' => tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo), 'school' => htmlspecialchars($school_info['school_name'])], 'Pada hari ini, <strong>:day</strong> tanggal <strong>:date</strong>, telah diselenggarakan Asesmen Resmi di <strong>:school</strong> dengan rincian teknis sebagai berikut:') ?>
                </p>

                <div class="my-3 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bap.exam_name', 'Nama Asesmen / Mata Uji')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['notes'] ?: __t('surat.request_print.bap.default_exam', 'Asesmen Sumatif / Ujian Sekolah Berstandar Komputer (CBT)')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bap.supervisor', 'Pengawas / Penanggung Jawab')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bap.room', 'Ruang / Laboratorium')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.bap.room_value', 'Laboratorium CBT / Ruang Ujian Utama')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bap.time', 'Waktu Pelaksanaan')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars(__t('surat.request_print.spt.time_value', '08.00 WIB s/d Selesai')) ?></span>
                    </div>
                </div>

                <!-- Rekapitulasi Kehadiran Peserta -->
                <div class="my-4 border border-slate-300 rounded-xl overflow-hidden font-sans text-xs">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                                <th class="p-2.5 font-bold"><?= htmlspecialchars(__t('surat.request_print.bap.attendance_detail', 'Rincian Kehadiran Peserta')) ?></th>
                                <th class="p-2.5 font-bold text-center w-24"><?= htmlspecialchars(__t('surat.request_print.bap.total', 'Jumlah')) ?></th>
                                <th class="p-2.5 font-bold text-center w-36"><?= htmlspecialchars(__t('surat.request_print.bap.completeness_status', 'Status Kelengkapan')) ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <?php
                            $bap_registered = trim((string)($document_data['bap_registered'] ?? ''));
                            $bap_present = trim((string)($document_data['bap_present'] ?? ''));
                            $bap_absent = trim((string)($document_data['bap_absent'] ?? ''));
                            $bap_fill = '…………';
                            $bap_complete = ($bap_registered !== '' && $bap_present !== '' && (int)$bap_registered > 0)
                                ? round(((int)$bap_present / (int)$bap_registered) * 100) . '%'
                                : '…………';
                            ?>
                            <tr>
                                <td class="p-2.5 text-slate-900"><?= htmlspecialchars(__t('surat.request_print.bap.registered', 'Jumlah Peserta Terdaftar Dalam DNT')) ?></td>
                                <td class="p-2.5 font-mono font-bold text-center"><?= htmlspecialchars($bap_registered !== '' ? $bap_registered : $bap_fill) ?></td>
                                <td class="p-2.5 text-center text-slate-600"><?= htmlspecialchars(__t('surat.request_print.bap.nomination', 'Sesuai Nominasi')) ?></td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-slate-900"><?= htmlspecialchars(__t('surat.request_print.bap.present', 'Jumlah Peserta Hadir Mengikuti Ujian')) ?></td>
                                <td class="p-2.5 font-mono font-bold text-center text-emerald-700"><?= htmlspecialchars($bap_present !== '' ? $bap_present : $bap_fill) ?></td>
                                <td class="p-2.5 text-center text-emerald-700 font-semibold"><?= htmlspecialchars(__t('surat.request_print.bap.completeness', 'Kelengkapan')) ?>: <?= htmlspecialchars($bap_complete) ?></td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-slate-900"><?= htmlspecialchars(__t('surat.request_print.bap.absent', 'Jumlah Peserta Tidak Hadir (Absen)')) ?></td>
                                <td class="p-2.5 font-mono font-bold text-center text-slate-500"><?= htmlspecialchars($bap_absent !== '' ? $bap_absent : $bap_fill) ?></td>
                                <td class="p-2.5 text-center text-slate-500"><?= ($bap_absent !== '' && (int)$bap_absent === 0) ? htmlspecialchars(__t('surat.request_print.common.nil', 'Nihil')) : htmlspecialchars(__t('surat.request_print.bap.needs_explanation', 'Perlu Keterangan')) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="font-sans text-xs bg-slate-50 p-3 rounded-xl border border-slate-200 text-slate-700">
                    <span class="font-bold text-slate-900 block mb-0.5"><?= htmlspecialchars(__t('surat.request_print.bap.special_notes', 'Catatan Khusus Jalannya Ujian:')) ?></span>
                    <?= htmlspecialchars(__t('surat.request_print.bap.notes_body', 'Kegiatan asesmen terlaksana secara tertib, kondusif, dan lancar sesuai dengan Prosedur Operasional Standar (POS). Segel naskah dan token digital dalam keadaan utuh tanpa indikasi kecurangan.')) ?>
                </div>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.bap.closing', 'Demikian Berita Acara Pelaksanaan Asesmen ini dibuat dengan sebenar-benarnya untuk dipergunakan sebagai laporan resmi pertanggungjawaban panitia ujian.')) ?>
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT STANDAR: KETERANGAN AKTIF SISWA & DISPENSASI/LAINNYA -->
        <!-- ========================================================= -->
        <?php else: ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    <?= htmlspecialchars($req['request_type']) ?>
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.request_print.common.number', 'Nomor')) ?>: <?= htmlspecialchars($letter_number) ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    <?= __tf('surat.request_print.common.undersigned', ['school' => htmlspecialchars($school_info['school_name'])], 'Yang bertanda tangan di bawah ini, Kepala Sekolah <strong>:school</strong>') ?> <?= htmlspecialchars(__t('surat.request_print.common.certifies_that', 'menerangkan bahwa')) ?>:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.full_name', 'Nama Lengkap')) ?></span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.nisn_registry', 'NISN / Nomor Induk')) ?></span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: __t('surat.request_print.default.not_filled', 'Belum diisi')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.rombel', 'Kelas / Rombel')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? __t('surat.request_print.common.student_participant', 'Peserta Didik')) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.address', 'Alamat Tempat Tinggal')) ?></span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                    <?php if (!empty($req['target_date'])): ?>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600"><?= htmlspecialchars(__t('surat.request_print.common.date_needed', 'Tanggal Keperluan')) ?></span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= tglIndo($req['target_date'], $bulan_indo) ?></span>
                    </div>
                    <?php endif; ?>
                </div>

                <p>
                    <?php if (stripos($req['request_type'], 'Aktif') !== false): ?>
                        <?= __tf('surat.request_print.default.body_active', ['school' => htmlspecialchars($school_info['school_name']), 'year' => htmlspecialchars($school_info['academic_year'])], 'Adalah benar peserta didik yang bersangkutan tercatat aktif mengikuti kegiatan pembelajaran di <strong>:school</strong> pada Tahun Ajaran <strong>:year</strong> dan berkelakuan baik dalam mematuhi seluruh peraturan tata tertib sekolah.') ?>
                    <?php elseif (stripos($req['request_type'], 'Sakit') !== false || stripos($req['request_type'], 'Dispensasi') !== false): ?>
                        <?= __tf('surat.request_print.default.body_leave', ['date' => tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo), 'purpose' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.default.leave_reason', 'Izin / Sakit'))], 'Diberikan izin / dispensasi tidak mengikuti kegiatan pembelajaran pada tanggal <strong>:date</strong> sehubungan dengan keperluan: <em>":purpose"</em>.') ?>
                    <?php else: ?>
                        <?= __tf('surat.request_print.default.body_general', ['purpose' => htmlspecialchars($req['notes'] ?: __t('surat.request_print.default.admin_purpose', 'Administrasi Pendidikan'))], 'Surat keterangan ini diterbitkan secara sah sesuai data pokok kesiswaan sekolah untuk keperluan: <em>":purpose"</em>.') ?>
                    <?php endif; ?>
                </p>

                <?php if (stripos($req['request_type'], 'Aktif') !== false && !empty($req['notes'])): ?>
                    <p class="font-sans text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
                        <span class="text-slate-500 font-semibold"><?= htmlspecialchars(__t('surat.request_print.default.issuance_purpose', 'Tujuan Penerbitan:')) ?></span> <?= htmlspecialchars($req['notes']) ?>
                    </p>
                <?php endif; ?>

                <p>
                    <?= htmlspecialchars(__t('surat.request_print.common.closing_interested', 'Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya bagi pihak-pihak yang berkepentingan.')) ?>
                </p>
            </div>

        <?php endif; ?>

        <!-- ========================================================= -->
        <!-- TANDA TANGAN KEPALA SEKOLAH, STEMPEL & QR VALIDASI RESMI -->
        <!-- ========================================================= -->
        <div class="grid grid-cols-2 gap-8 pt-8 mt-8 border-t border-slate-300 font-sans text-xs">
            <div class="flex flex-col items-center justify-center p-3 rounded-2xl border border-dashed border-slate-300 bg-slate-50 text-center">
                <?php
                $base_dir = rtrim(dirname($_SERVER['PHP_SELF'] ?? ''), '/\\');
                $root_path = preg_replace('/\/dashboard.*$/', '', $base_dir);
                $applicant_name = $req['applicant_name'] ?? '';
                $doc_type_code = $req['request_type'] ?? 'SURAT_KETERANGAN';
                $headmaster_nip = $school_info['headmaster_nip'] ?? '';
                $letter_hash = generateDocumentHmac($letter_number . '|' . $headmaster_nip, 16);
                $base_verify_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . getSafeHttpHost() . $root_path . '/verify_document.php?doc_type=' . urlencode($doc_type_code) . '&doc_num=' . urlencode($letter_number) . '&student_name=' . urlencode($applicant_name) . '&hash=' . $letter_hash;
                ?>
                <a href="<?= htmlspecialchars($base_verify_url) ?>" target="_blank" title="<?= htmlspecialchars(__t('surat.request_print.signature.verify_title_attr', 'Scan / Klik untuk Verifikasi Resmi')) ?>">
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=95x95&margin=0&data=<?= urlencode($base_verify_url) ?>" 
                         alt="<?= htmlspecialchars(__t('surat.request_print.signature.qr_alt', 'QR Verifikasi')) ?>" class="w-20 h-20 border border-slate-300 p-0.5 rounded shadow-sm mb-1.5 bg-white">
                </a>
                <span class="font-mono text-[9px] text-blue-800 font-bold uppercase tracking-wider"><?= htmlspecialchars(__t('surat.request_print.signature.verified_document', 'VERIFIED-ELECTRONIC-DOCUMENT')) ?></span>
                <span class="text-[8px] text-slate-500 font-mono"><?= htmlspecialchars(__t('surat.request_print.signature.official_document', 'DOKUMEN RESMI TATA USAHA')) ?></span>
                <span class="text-[7.5px] text-slate-400 font-mono">HASH: <?= $letter_hash ?></span>
                <?php if (!empty($req['previous_letter_number'])): ?>
                <span class="text-[7.5px] text-amber-700 font-mono font-medium"><?= htmlspecialchars(__t('surat.request_print.signature.ex_reg', 'Eks Reg')) ?>: <?= htmlspecialchars($req['previous_letter_number']) ?></span>
                <?php endif; ?>
            </div>

            <div class="text-right">
                <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                    'doc_type' => $doc_type_code,
                    'doc_num' => $letter_number,
                    'student_name' => $applicant_name,
                    'date' => tglIndo($req['updated_at'] ?: $req['created_at'], $bulan_indo)
                ]) ?>
            </div>
        </div>

    </div>

</body>
</html>
