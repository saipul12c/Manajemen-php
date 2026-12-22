<?php
/**
 * Cetak Surat Keterangan Pindah Sekolah (Mutasi Siswa)
 * Standar Kedinasan Pendidikan Nasional - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('students.manage');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    die(__t('admin.student_mutation_print.invalid_id', 'ID Mutasi tidak valid.'));
}

$stmt = $pdo->prepare("
    SELECT m.*, c.name as class_name, c.grade_level,
           u.email, u.phone as student_phone, u.address as student_address,
           p.name as processor_name
    FROM student_mutations m
    LEFT JOIN classes c ON m.class_id = c.id
    LEFT JOIN users u ON m.student_id = u.id
    LEFT JOIN users p ON m.processed_by = p.id
    WHERE m.id = ?
");
$stmt->execute([$id]);
$mutation = $stmt->fetch();

if (!$mutation) {
    die(__t('admin.student_mutation_print.not_found', 'Data mutasi tidak ditemukan.'));
}

$school_info = getSchoolSettings($pdo);

$bulan_indo = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];
function formatTgl($str, $bulan_indo) {
    if (!$str) return '-';
    $t = strtotime($str);
    return date('j', $t) . ' ' . ($bulan_indo[(int)date('n', $t)] ?? '') . ' ' . date('Y', $t);
}

$is_keluar = ($mutation['mutation_type'] === 'keluar');
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('admin.student_mutation_print.title', 'Surat Keterangan Mutasi')) ?> - <?= htmlspecialchars($mutation['student_name']) ?></title>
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
        <a href="student_mutation.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('admin.student_mutation_print.back', 'Kembali ke Mutasi Siswa')) ?>
        </a>
        <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition inline-flex items-center gap-2 cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('admin.student_mutation_print.print', 'Cetak Dokumen Resmi')) ?>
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
                    <img src="<?= htmlspecialchars($clean_logo) ?>" alt="Logo" class="h-20 w-20 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-20 w-20 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0 shadow-sm">
                        <i class="fa-solid fa-graduation-cap text-3xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-sans">
                    <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.kop_government', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                    <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('admin.student_mutation_print.kop_education', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name'] ?? 'BINA BANGSA EDUCATION') ?>
                    </h1>
                    <p class="text-xs text-slate-600 mt-0.5">
                        <?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan No. 45') ?>
                    </p>
                    <p class="text-[11px] text-slate-500 font-mono mt-0.5">
                        NPSN: <?= htmlspecialchars($school_info['school_npsn'] ?? '20108392') ?> | <?= htmlspecialchars(__t('admin.student_mutation_print.phone', 'Telp:')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '021-12345678') ?> | Email: <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- JUDUL SURAT -->
        <div class="text-center my-4 font-sans">
            <h2 class="text-base sm:text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-950">
                <?= $is_keluar ? htmlspecialchars(__t('admin.student_mutation_print.heading_out', 'SURAT KETERANGAN PINDAH SEKOLAH')) : htmlspecialchars(__t('admin.student_mutation_print.heading_in', 'SURAT KETERANGAN DITERIMA MUTASI MASUK')) ?>
            </h2>
            <p class="text-xs font-mono text-slate-700 mt-1">
                <?= htmlspecialchars(__t('admin.student_mutation_print.number', 'NOMOR:')) ?> <?= htmlspecialchars($mutation['letter_number']) ?>
                <?php if (!empty($mutation['previous_letter_number']) || !empty($mutation['previous_letter_no'])): ?>
                    <span class="block text-[11px] text-amber-700 font-sans mt-0.5 font-medium">(<?= htmlspecialchars(__t('admin.student_mutation_print.updated_from', 'Pembaruan dari Reg. Awal:')) ?> <?= htmlspecialchars($mutation['previous_letter_number'] ?? $mutation['previous_letter_no']) ?>)</span>
                <?php endif; ?>
            </p>
        </div>

        <!-- ISI SURAT -->
        <div class="space-y-4 text-xs sm:text-sm text-slate-800 leading-relaxed font-sans">
            <p>
                <?= htmlspecialchars(__tf('admin.student_mutation_print.certify', ['school' => $school_info['school_name']], 'Yang bertanda tangan di bawah ini, Kepala :school, menerangkan bahwa:')) ?>
            </p>

            <div class="ml-4 space-y-1.5 border-l-2 border-slate-300 pl-4 py-1">
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.student_name', 'Nama Lengkap Siswa')) ?></span>
                    <span class="col-span-8 font-bold text-slate-900">: <?= strtoupper(htmlspecialchars($mutation['student_name'])) ?></span>
                </div>
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.nisn', 'Nomor Induk Siswa Nasional')) ?></span>
                    <span class="col-span-8 font-mono text-slate-900">: <?= htmlspecialchars($mutation['nisn'] ?: '-') ?></span>
                </div>
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.gender', 'Jenis Kelamin')) ?></span>
                    <span class="col-span-8 text-slate-900">: <?= $mutation['gender'] === 'L' ? htmlspecialchars(__t('admin.student_mutation_print.gender_male', 'Laki-Laki')) : htmlspecialchars(__t('admin.student_mutation_print.gender_female', 'Perempuan')) ?></span>
                </div>
                <div class="grid grid-cols-12">
                    <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.last_class', 'Tingkat / Kelas Terakhir')) ?></span>
                    <span class="col-span-8 text-slate-900">: <?= htmlspecialchars(__t('admin.student_mutation_print.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($mutation['class_name'] ?? __t('admin.student_mutation_print.general', 'Umum')) ?></span>
                </div>
            </div>

            <?php if ($is_keluar): ?>
                <p>
                    <?= htmlspecialchars(__t('admin.student_mutation_print.request_out', 'Telah mengajukan permohonan pindah sekolah dan resmi dilepaskan ke:')) ?>
                </p>
                <div class="ml-4 space-y-1.5 border-l-2 border-rose-300 pl-4 py-1 bg-rose-50/50">
                    <div class="grid grid-cols-12">
                        <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.target_school', 'Nama Sekolah Tujuan')) ?></span>
                        <span class="col-span-8 font-bold text-slate-900">: <?= strtoupper(htmlspecialchars($mutation['school_partner'])) ?></span>
                    </div>
                    <div class="grid grid-cols-12">
                        <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.reason', 'Alasan Kepindahan')) ?></span>
                        <span class="col-span-8 text-slate-800">: <?= htmlspecialchars($mutation['reason']) ?></span>
                    </div>
                    <div class="grid grid-cols-12">
                        <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.effective_date', 'Terhitung Mulai Tanggal')) ?></span>
                        <span class="col-span-8 font-mono text-slate-900">: <?= formatTgl($mutation['mutation_date'], $bulan_indo) ?></span>
                    </div>
                </div>

                <p class="text-justify text-xs">
                    <?= htmlspecialchars(__t('admin.student_mutation_print.out_note', 'Bersama surat ini disertakan lampiran Buku Rapor Hasil Belajar, Lembar Buku Induk Siswa, dan Surat Permohonan Orang Tua. Surat keterangan ini diterbitkan dengan ketentuan bahwa setelah diterima di sekolah tujuan, lembar konfirmasi penerimaan mutasi wajib dikirimkan kembali ke sekolah asal.')) ?>
                </p>
            <?php else: ?>
                <p>
                    <?= htmlspecialchars(__t('admin.student_mutation_print.request_in', 'Berdasarkan surat permohonan mutasi dan berkas administrasi dari sekolah asal:')) ?>
                </p>
                <div class="ml-4 space-y-1.5 border-l-2 border-emerald-300 pl-4 py-1 bg-emerald-50/50">
                    <div class="grid grid-cols-12">
                        <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.origin_school', 'Nama Sekolah Asal')) ?></span>
                        <span class="col-span-8 font-bold text-slate-900">: <?= strtoupper(htmlspecialchars($mutation['school_partner'])) ?></span>
                    </div>
                    <div class="grid grid-cols-12">
                        <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.accepted_class', 'Diterima pada Tingkat/Kelas')) ?></span>
                        <span class="col-span-8 font-bold text-emerald-900">: <?= htmlspecialchars(__t('admin.student_mutation_print.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($mutation['class_name'] ?? __t('admin.student_mutation_print.active', 'Aktif')) ?></span>
                    </div>
                    <div class="grid grid-cols-12">
                        <span class="col-span-4 text-slate-600"><?= htmlspecialchars(__t('admin.student_mutation_print.accepted_date', 'Tanggal Resmi Diterima')) ?></span>
                        <span class="col-span-8 font-mono text-slate-900">: <?= formatTgl($mutation['mutation_date'], $bulan_indo) ?></span>
                    </div>
                </div>

                <p class="text-justify text-xs">
                    <?= htmlspecialchars(__t('admin.student_mutation_print.in_note1', 'Peserta didik tersebut di atas dinyatakan')) ?> <strong><?= htmlspecialchars(__t('admin.student_mutation_print.officially_accepted', 'RESMI DITERIMA')) ?></strong> <?= htmlspecialchars(__tf('admin.student_mutation_print.in_note2', ['year' => $school_info['academic_year'] ?? '2026/2027'], 'sebagai siswa pindahan pada tahun ajaran :year dan telah didaftarkan dalam buku induk kesiswaan serta Data Pokok Pendidikan (Dapodik).')) ?>
                </p>
            <?php endif; ?>
        </div>

        <!-- TANDA TANGAN -->
        <div class="mt-8 pt-4 border-t border-slate-200 grid grid-cols-2 gap-8 text-xs font-sans text-center">
            <div>
                <p class="text-slate-500 mb-1"><?= htmlspecialchars(__t('admin.student_mutation_print.tu', 'Tata Usaha Kesiswaan,')) ?></p>
                <div class="h-20 flex items-center justify-center">
                    <span class="text-slate-300 italic text-[11px]"><?= htmlspecialchars(__t('admin.student_mutation_print.stamp', '[Stempel Tata Usaha]')) ?></span>
                </div>
                <p class="font-bold underline text-slate-900"><?= strtoupper(htmlspecialchars($mutation['processor_name'] ?? __t('admin.student_mutation_print.staff_fallback', 'Staf Tata Usaha'))) ?></p>
                <p class="text-slate-500 font-mono text-[11px]">NIP: TU-KESISWAAN-<?= date('Y') ?></p>
            </div>

            <div>
                <p class="text-slate-500 mb-1"><?= htmlspecialchars($school_info['doc_city'] ?? 'Jakarta') ?>, <?= formatTgl($mutation['mutation_date'], $bulan_indo) ?></p>
                <p class="text-slate-700 font-semibold"><?= htmlspecialchars(__t('admin.student_mutation_print.principal', 'Kepala Sekolah,')) ?></p>
                <div class="h-20 flex items-center justify-center">
                    <?php 
                        $ttd_raw = $school_info['headmaster_signature_image'] ?? ($school_info['headmaster_signature'] ?? '');
                        $ttd_path = !empty($ttd_raw) ? resolveAssetUrl($ttd_raw, '../../') : '';
                        $ttd_exists = !empty($ttd_path) && file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($ttd_raw));
                    ?>
                    <?php if ($ttd_exists): ?>
                        <img src="<?= htmlspecialchars($ttd_path) ?>" alt="TTD" class="h-16 object-contain">
                    <?php else: ?>
                        <div class="px-3 py-1 rounded border border-blue-500 bg-blue-50 text-blue-800 text-[10px] font-mono font-bold">
                            <?= htmlspecialchars(__t('admin.student_mutation_print.principal_auth', 'PENGESAHAN KEPSEK')) ?> #<?= $mutation['id'] ?>
                        </div>
                    <?php endif; ?>
                </div>
                <p class="font-bold underline text-slate-900"><?= strtoupper(htmlspecialchars($school_info['headmaster_name'] ?? __t('admin.student_mutation_print.principal_fallback', 'Kepala Sekolah'))) ?></p>
                <p class="text-slate-500 font-mono text-[11px]">NIP: <?= htmlspecialchars($school_info['headmaster_nip'] ?? '-') ?></p>
            </div>
        </div>

        <div class="mt-6 pt-3 border-t border-dashed border-slate-300 text-[10px] text-slate-400 font-sans flex items-center justify-between">
            <span><?= htmlspecialchars(__t('admin.student_mutation_print.cc', 'Tembusan: 1. Kepala Dinas Pendidikan Provinsi/Kabupaten; 2. Pengawas Pembina Sekolah; 3. Arsip TU')) ?></span>
            <span class="font-mono">ID: MUT-<?= str_pad($mutation['id'], 5, '0', STR_PAD_LEFT) ?></span>
        </div>
    </div>

</body>
</html>

