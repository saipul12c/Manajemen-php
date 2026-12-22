<?php
/**
 * Cetak Surat Izin Cuti Resmi Pegawai (GTK)
 * Standar Badan Kepegawaian Negara (BKN) & Kementerian Pendidikan
 * Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';
$leave_id  = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($leave_id <= 0) {
    die(__t('presensi.leave_print.err_invalid_id', 'ID Cuti tidak valid.'));
}

$stmt = $pdo->prepare("
    SELECT l.*, u.name as employee_name, u.role as employee_role, u.phone as employee_phone, u.nisn as nip, u.address as employee_address,
           ap.name as approver_name
    FROM staff_leaves l
    JOIN users u ON l.user_id = u.id
    LEFT JOIN users ap ON l.approved_by = ap.id
    WHERE l.id = ?
");
$stmt->execute([$leave_id]);
$leave = $stmt->fetch();

if (!$leave) {
    die(__t('presensi.leave_print.err_not_found', 'Data cuti tidak ditemukan.'));
}

// Cek hak akses
if (!in_array($user_role, ['administrator', 'staf'], true) && $leave['user_id'] != $user_id) {
    die(__t('presensi.leave_print.err_access', 'Akses ditolak: Anda hanya dapat mencetak surat cuti milik sendiri.'));
}

$school_info = getSchoolSettings($pdo);

// Nama bulan Indonesia
$bulan_indo = [
    1 => __t('date.month.january', 'Januari'), 2 => __t('date.month.february', 'Februari'), 3 => __t('date.month.march', 'Maret'), 4 => __t('date.month.april', 'April'), 5 => __t('date.month.may', 'Mei'), 6 => __t('date.month.june', 'Juni'),
    7 => __t('date.month.july', 'Juli'), 8 => __t('date.month.august', 'Agustus'), 9 => __t('date.month.september', 'September'), 10 => __t('date.month.october', 'Oktober'), 11 => __t('date.month.november', 'November'), 12 => __t('date.month.december', 'Desember')
];
function formatTgl($str, $bulan_indo) {
    if (!$str) return '-';
    $t = strtotime($str);
    return date('j', $t) . ' ' . ($bulan_indo[(int)date('n', $t)] ?? '') . ' ' . date('Y', $t);
}

// Generate nomor surat cuti resmi (Prioritaskan nomor yang tercatat di Buku Register / Database)
$default_letter_number = sprintf("800/%03d/CUTI/%s/%s", $leave['id'], date('m', strtotime($leave['start_date'])), date('Y', strtotime($leave['start_date'])));
$nomor_surat = !empty($leave['letter_number']) ? $leave['letter_number'] : $default_letter_number;
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('presensi.leave_print.title', 'Surat Izin Cuti')) ?> - <?= htmlspecialchars($leave['employee_name']) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            body { background: white !important; color: black !important; padding: 0 !important; }
            .no-print { display: none !important; }
            .print-paper { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: 100% !important; margin: 0 !important; }
            @page { margin: 1.5cm; size: A4 portrait; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-900 text-slate-100 flex flex-col items-center p-4 sm:p-8 font-serif antialiased">

    <!-- Action Bar -->
    <div class="no-print w-full max-w-3xl mb-6 flex items-center justify-between font-sans">
        <a href="staff_leave.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('presensi.leave_print.back', 'Kembali ke Manajemen Cuti')) ?>
        </a>
        <button onclick="window.print()" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-teal-500/25 transition inline-flex items-center gap-2 cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('presensi.leave_print.print', 'Cetak Dokumen Cuti Resmi')) ?>
        </button>
    </div>

    <!-- Printable Paper -->
    <div class="print-paper w-full max-w-3xl bg-white text-slate-900 rounded-3xl p-8 sm:p-12 shadow-2xl border border-slate-200">
        
        <!-- KOP SURAT RESMI -->
        <div class="border-b-4 border-double border-slate-900 pb-4 mb-6">
            <div class="flex items-center justify-center gap-6">
                <?php 
                    $clean_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                    $logo_exists = !empty($clean_logo) && (strpos($clean_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
                ?>
                <?php if ($logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_logo) ?>" alt="<?= htmlspecialchars(__t('presensi.leave_print.logo_alt', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" class="h-20 w-20 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-20 w-20 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0 shadow-sm">
                        <i class="fa-solid fa-graduation-cap text-3xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-sans">
                    <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('presensi.leave_print.header_gov', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                    <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('presensi.leave_print.header_dept', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name'] ?? 'BINA BANGSA EDUCATION') ?>
                    </h1>
                    <p class="text-xs text-slate-600 mt-0.5">
                        <?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan No. 45') ?>
                    </p>
                    <p class="text-[11px] text-slate-500 font-mono mt-0.5">
                        <?= htmlspecialchars(__t('presensi.leave_print.npsn', 'NPSN:')) ?> <?= htmlspecialchars($school_info['school_npsn'] ?? '20108392') ?> | <?= htmlspecialchars(__t('presensi.leave_print.phone', 'Telp:')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '021-12345678') ?> | <?= htmlspecialchars(__t('presensi.leave_print.email', 'Email:')) ?> <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- JUDUL SURAT -->
        <div class="text-center my-4 font-sans">
            <h2 class="text-base sm:text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-950">
                <?= htmlspecialchars(__t('presensi.leave_print.heading', 'SURAT IZIN CUTI PEGAWAI')) ?>
            </h2>
            <p class="text-xs font-mono text-slate-700 mt-1">
                <?= htmlspecialchars(__t('presensi.leave_print.letter_number', 'NOMOR:')) ?> <?= htmlspecialchars($nomor_surat) ?>
                <?php if (!empty($leave['previous_letter_number'])): ?>
                    <span class="block text-[11px] text-amber-700 font-sans mt-0.5 font-medium">(<?= htmlspecialchars(__t('presensi.leave_print.updated_from', 'Pembaruan dari Reg. Awal:')) ?> <?= htmlspecialchars($leave['previous_letter_number']) ?>)</span>
                <?php endif; ?>
            </p>
        </div>

        <!-- ISI SURAT -->
        <div class="space-y-4 text-xs sm:text-sm text-slate-800 leading-relaxed font-sans">
            <p>
                <?= htmlspecialchars(__t('presensi.leave_print.granted_to', 'Diberikan Izin Cuti Resmi kepada Pendidik / Tenaga Kependidikan:')) ?>
            </p>

            <div class="ml-4 space-y-1.5 border-l-2 border-slate-300 pl-4 py-1">
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('presensi.leave_print.full_name', 'Nama Lengkap')) ?></span>
                    <span class="col-span-8 font-bold text-slate-900">: <?= strtoupper(htmlspecialchars($leave['employee_name'])) ?></span>
                </div>
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('presensi.leave_print.nip_label', 'NIP / NUPTK / ID')) ?></span>
                    <span class="col-span-8 font-mono text-slate-900">: <?= htmlspecialchars($leave['nip'] ?: 'PTK-' . str_pad($leave['user_id'], 4, '0', STR_PAD_LEFT)) ?></span>
                </div>
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('presensi.leave_print.position', 'Jabatan / Tugas')) ?></span>
                    <span class="col-span-8 text-slate-900">: <?= ($leave['employee_role'] === 'staf') ? htmlspecialchars(__t('presensi.leave_print.role_staff', 'Tenaga Kependidikan / Staf Tata Usaha')) : htmlspecialchars(__t('presensi.leave_print.role_teacher', 'Guru Pendidik Mata Pelajaran')) ?></span>
                </div>
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('presensi.leave_print.work_unit', 'Unit Kerja')) ?></span>
                    <span class="col-span-8 text-slate-900">: <?= htmlspecialchars($school_info['school_name'] ?? __t('presensi.leave_print.school_fallback', 'Sekolah')) ?></span>
                </div>
            </div>

            <p>
                <?= htmlspecialchars(__t('presensi.leave_print.details_intro', 'Dengan rincian permohonan hak cuti yang disetujui sebagai berikut:')) ?>
            </p>

            <table class="w-full border border-slate-300 text-xs">
                <tr class="bg-slate-50 border-b border-slate-300">
                    <td class="p-2.5 font-bold w-1/3"><?= htmlspecialchars(__t('presensi.leave_print.item_type', '1. Jenis Cuti')) ?></td>
                    <td class="p-2.5 font-semibold text-slate-900 uppercase"><?= htmlspecialchars(__t('presensi.leave_print.leave_prefix', 'Cuti')) ?> <?= ucfirst(str_replace('_', ' ', $leave['leave_type'])) ?></td>
                </tr>
                <tr class="border-b border-slate-300">
                    <td class="p-2.5 font-bold"><?= htmlspecialchars(__t('presensi.leave_print.item_duration', '2. Lamanya Cuti')) ?></td>
                    <td class="p-2.5 font-bold text-slate-900"><?= $leave['total_days'] ?> (<?= terbilangRupiah($leave['total_days']) ?>) <?= htmlspecialchars(__t('presensi.leave_print.working_days', 'Hari Kerja')) ?></td>
                </tr>
                <tr class="border-b border-slate-300">
                    <td class="p-2.5 font-bold"><?= htmlspecialchars(__t('presensi.leave_print.item_start', '3. Terhitung Mulai Tanggal')) ?></td>
                    <td class="p-2.5 font-mono text-slate-900"><?= formatTgl($leave['start_date'], $bulan_indo) ?> <?= htmlspecialchars(__t('presensi.leave_print.until', 's.d.')) ?> <?= formatTgl($leave['end_date'], $bulan_indo) ?></td>
                </tr>
                <tr class="border-b border-slate-300">
                    <td class="p-2.5 font-bold"><?= htmlspecialchars(__t('presensi.leave_print.item_reason', '4. Alasan / Keperluan Cuti')) ?></td>
                    <td class="p-2.5 text-slate-800"><?= htmlspecialchars($leave['reason']) ?></td>
                </tr>
                <tr>
                    <td class="p-2.5 font-bold"><?= htmlspecialchars(__t('presensi.leave_print.item_contact', '5. Kontak / Alamat Selama Cuti')) ?></td>
                    <td class="p-2.5 text-slate-800"><?= htmlspecialchars($leave['emergency_contact'] ?: ($leave['employee_address'] ?: '-')) ?></td>
                </tr>
            </table>

            <p class="text-justify text-xs">
                <?= htmlspecialchars(__t('presensi.leave_print.closing', 'Demikian Surat Izin Cuti ini diterbitkan untuk dipergunakan sebagaimana mestinya. Selama menjalankan cuti, yang bersangkutan wajib mendelegasikan tugas-tugas kedinasan yang mendesak kepada rekan kerja serumpun dan wajib kembali bertugas tepat pada waktu yang telah ditetapkan.')) ?>
            </p>
        </div>

        <!-- TANDA TANGAN -->
        <div class="mt-8 pt-4 border-t border-slate-200 grid grid-cols-2 gap-8 text-xs font-sans text-center">
            <div>
                <p class="text-slate-500 mb-1"><?= htmlspecialchars(__t('presensi.leave_print.sign_employee', 'Pegawai Pemohon,')) ?></p>
                <div class="h-20 flex items-center justify-center">
                    <span class="text-slate-300 italic text-[11px]"><?= htmlspecialchars(__t('presensi.leave_print.sign_digital', '[Tanda Tangan Digital]')) ?></span>
                </div>
                <p class="font-bold underline text-slate-900"><?= strtoupper(htmlspecialchars($leave['employee_name'])) ?></p>
                <p class="text-slate-500 font-mono text-[11px]"><?= htmlspecialchars(__t('presensi.leave_print.nip', 'NIP:')) ?> <?= htmlspecialchars($leave['nip'] ?: '-') ?></p>
            </div>

            <div>
                <p class="text-slate-500 mb-1"><?= htmlspecialchars($school_info['school_city'] ?? 'Jakarta') ?>, <?= formatTgl(date('Y-m-d'), $bulan_indo) ?></p>
                <p class="text-slate-700 font-semibold"><?= htmlspecialchars(__t('presensi.leave_print.sign_headmaster', 'Kepala Sekolah / Kuasa Pengesahan,')) ?></p>
                <div class="h-20 flex items-center justify-center">
                    <?php 
                        $ttd_path = !empty($school_info['headmaster_signature']) ? resolveAssetUrl($school_info['headmaster_signature'], '../../') : '';
                        $ttd_exists = !empty($ttd_path) && file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['headmaster_signature']));
                    ?>
                    <?php if ($ttd_exists): ?>
                        <img src="<?= htmlspecialchars($ttd_path) ?>" alt="<?= htmlspecialchars(__t('presensi.leave_print.ttd_alt', 'TTD'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 object-contain">
                    <?php else: ?>
                        <div class="px-3 py-1 rounded border border-teal-500 bg-teal-50 text-teal-800 text-[10px] font-mono font-bold">
                            <?= htmlspecialchars(__tf('presensi.leave_print.verified_stamp', ['id' => $leave['id']], 'TERVERIFIKASI TATA USAHA #:id')) ?>
                        </div>
                    <?php endif; ?>
                </div>
                <p class="font-bold underline text-slate-900"><?= strtoupper(htmlspecialchars($school_info['headmaster_name'] ?? 'Dr. H. Ahmad Dahlan, M.Pd')) ?></p>
                <p class="text-slate-500 font-mono text-[11px]"><?= htmlspecialchars(__t('presensi.leave_print.nip', 'NIP:')) ?> <?= htmlspecialchars($school_info['headmaster_nip'] ?? '19750812 200003 1 004') ?></p>
            </div>
        </div>

        <div class="mt-6 pt-3 border-t border-dashed border-slate-300 text-[10px] text-slate-400 font-sans flex items-center justify-between">
            <span><?= htmlspecialchars(__t('presensi.leave_print.validation_note', 'Validasi Sistem: Dokumen resmi diterbitkan dari Portal Administrasi Terpadu Manajemen-PHP')) ?></span>
            <span class="font-mono"><?= htmlspecialchars(__t('presensi.leave_print.id_label', 'ID:')) ?> CUTI-<?= str_pad($leave['id'], 5, '0', STR_PAD_LEFT) ?> / <?= date('d-m-Y H:i') ?></span>
        </div>
    </div>

</body>
</html>

