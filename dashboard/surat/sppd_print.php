<?php
/**
 * Cetak Format Resmi Surat Perintah Perjalanan Dinas (SPPD) & Lembar Visum
 * Standar Permendikbudristek & Peraturan Menteri Keuangan (SBM)
 * Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';
$sppd_id   = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($sppd_id <= 0) {
    die(__t('surat.sppd_print.err.invalid_id', 'ID SPPD tidak valid.'));
}

$stmt = $pdo->prepare("
    SELECT o.*, u.name as employee_name, COALESCE(g.nip, u.nisn, '-') as employee_nip, u.role as employee_role,
           COALESCE(g.rank_group, 'Penata Muda / III.a') as employee_pangkat,
           COALESCE(g.position, u.role) as employee_jabatan
    FROM official_travel_orders o
    JOIN users u ON o.employee_id = u.id
    LEFT JOIN gtk_profiles g ON u.id = g.user_id
    WHERE o.id = ?
");
$stmt->execute([$sppd_id]);
$sppd = $stmt->fetch();

if (!$sppd) {
    die(__t('surat.sppd_print.err.not_found', 'Data SPPD tidak ditemukan.'));
}

// Cek hak akses: hanya admin, staf, atau pegawai yang bersangkutan
if (!in_array($user_role, ['administrator', 'staf'], true) && $sppd['employee_id'] != $user_id) {
    die(__t('surat.sppd_print.err.access_denied', 'Akses ditolak: Anda hanya dapat mencetak SPPD milik sendiri.'));
}

$school_info = getSchoolSettings($pdo);

// Nama bulan Indonesia
$bulan_indo = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];
function formatTglIndo($str, $bulan_indo) {
    if (!$str) return '-';
    $t = strtotime($str);
    return date('j', $t) . ' ' . ($bulan_indo[(int)date('n', $t)] ?? '') . ' ' . date('Y', $t);
}

// Terbilang Rupiah Helper
function terbilang($nilai) {
    $nilai = abs($nilai);
    $huruf = ["", "satu", "dua", "tiga", "empat", "lima", "enam", "tujuh", "delapan", "sembilan", "sepuluh", "sebelas"];
    $temp = "";
    if ($nilai < 12) {
        $temp = " ". $huruf[$nilai];
    } else if ($nilai < 20) {
        $temp = terbilang($nilai - 10). " belas";
    } else if ($nilai < 100) {
        $temp = terbilang($nilai / 10)." puluh". terbilang($nilai % 10);
    } else if ($nilai < 200) {
        $temp = " seratus" . terbilang($nilai - 100);
    } else if ($nilai < 1000) {
        $temp = terbilang($nilai / 100) . " ratus" . terbilang($nilai % 100);
    } else if ($nilai < 2000) {
        $temp = " seribu" . terbilang($nilai - 1000);
    } else if ($nilai < 1000000) {
        $temp = terbilang($nilai / 1000) . " ribu" . terbilang($nilai % 1000);
    } else if ($nilai < 1000000000) {
        $temp = terbilang($nilai / 1000000) . " juta" . terbilang($nilai % 1000000);
    } else if ($nilai < 1000000000000) {
        $temp = terbilang($nilai / 1000000000) . " milyar" . terbilang(fmod($nilai,1000000000));
    }
    return $temp;
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SPPD - <?= htmlspecialchars($sppd['sppd_number']) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
        @media print {
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            body { background: white !important; color: black !important; padding: 0 !important; }
            .no-print { display: none !important; }
            .print-paper { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: 100% !important; margin: 0 !important; }
            .page-break { page-break-before: always; }
            @page { margin: 1.5cm 1.5cm 1.5cm 1.5cm; size: A4 portrait; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-900 text-slate-100 flex flex-col items-center p-4 sm:p-8 font-serif antialiased">

    <!-- Action Bar -->
    <div class="no-print w-full max-w-4xl mb-6 flex items-center justify-between font-sans">
        <a href="sppd.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('surat.sppd_print.btn.back', 'Kembali ke Data SPPD')) ?>
        </a>
        <div class="flex items-center gap-2">
            <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition inline-flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('surat.sppd_print.btn.print', 'Cetak SPPD & Visum Lengkap')) ?>
            </button>
        </div>
    </div>

    <!-- Container Cetak Kertas A4 -->
    <div class="print-paper w-full max-w-4xl bg-white text-slate-900 p-8 sm:p-12 shadow-2xl rounded-sm">
        
        <!-- ================= PAGE 1: LEMBAR UTAMA SPPD ================= -->
        <!-- Kop Surat -->
        <div class="flex items-center gap-5 border-b-[3px] border-slate-900 pb-4 mb-1">
            <div class="w-20 h-20 flex-shrink-0 flex items-center justify-center">
                <?php
                    $sppd_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                ?>
                <?php if (!empty($sppd_logo)): ?>
                    <img src="<?= htmlspecialchars($sppd_logo) ?>" alt="<?= htmlspecialchars(__t('surat.sppd_print.alt.school_logo', 'Logo Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-20 max-w-full object-contain">
                <?php else: ?>
                    <i class="fa-solid fa-graduation-cap text-5xl text-slate-800"></i>
                <?php endif; ?>
            </div>
            <div class="text-center flex-grow">
                <h3 class="text-xs font-semibold tracking-wider uppercase text-slate-600"><?= htmlspecialchars($school_info['yayasan'] ?? __t('surat.sppd_print.header.regional_government', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                <h2 class="text-sm font-semibold tracking-wider uppercase text-slate-700"><?= htmlspecialchars($school_info['dinas'] ?? __t('surat.sppd_print.header.education_office', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h2>
                <h1 class="text-lg font-bold uppercase tracking-tight text-slate-900"><?= htmlspecialchars($school_info['school_name'] ?? 'SEKOLAH MENENGAH ATAS') ?></h1>
                <p class="text-[11px] text-slate-600 font-sans mt-0.5">
                    <?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan No. 1') ?> | <?= htmlspecialchars(__t('surat.sppd_print.label.phone', 'Telp')) ?>: <?= htmlspecialchars($school_info['school_phone'] ?? '-') ?>
                </p>
                <p class="text-[10px] text-slate-500 font-sans">
                    Email: <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?> | Website: <?= htmlspecialchars($school_info['school_website'] ?? 'www.sekolah.sch.id') ?>
                </p>
            </div>
        </div>
        <div class="border-b border-slate-900 mb-6"></div>

        <!-- Judul SPPD -->
        <div class="text-center mb-6">
            <h2 class="text-base font-bold uppercase tracking-wide underline underline-offset-4"><?= htmlspecialchars(__t('surat.sppd_print.doc_title', 'SURAT PERINTAH PERJALANAN DINAS (SPPD)')) ?></h2>
            <p class="text-xs font-sans font-medium text-slate-700 mt-1"><?= htmlspecialchars(__t('surat.sppd_print.label.number', 'Nomor')) ?>: <?= htmlspecialchars($sppd['sppd_number']) ?></p>
        </div>

        <!-- Tabel 9 Butir Standar SPPD -->
        <table class="w-full text-xs font-sans border-collapse border border-slate-900 mb-6">
            <tbody>
                <tr class="border-b border-slate-900">
                    <td class="w-8 p-2 border-r border-slate-900 text-center font-bold">1.</td>
                    <td class="w-64 p-2 border-r border-slate-900 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.table.ppk', 'Pejabat Pembuat Komitmen / Yang Memberi Perintah')) ?></td>
                    <td class="p-2 font-medium">
                        <?= htmlspecialchars($sppd['assigned_by_name'] ?? __t('surat.sppd_print.fallback.headmaster', 'Kepala Sekolah')) ?>
                        <div class="text-[11px] text-slate-600">NIP: <?= htmlspecialchars($sppd['assigned_by_nip'] ?? '-') ?></div>
                    </td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">2.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.table.employee', 'Nama Pegawai yang diperintahkan')) ?></td>
                    <td class="p-2 font-bold text-slate-900">
                        <?= htmlspecialchars($sppd['employee_name']) ?>
                    </td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">3.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold">
                        <?= htmlspecialchars(__t('surat.sppd_print.table.rank', 'a. Pangkat dan Golongan Ruang')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.position', 'b. Jabatan / Instansi')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.cost_level', 'c. Tingkat Biaya Perjalanan Dinas')) ?>
                    </td>
                    <td class="p-2">
                        a. <?= htmlspecialchars($sppd['employee_pangkat']) ?><br>
                        b. <?= htmlspecialchars($sppd['employee_jabatan']) ?> / <?= htmlspecialchars($school_info['school_name'] ?? 'Sekolah') ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.cost_level_value', 'c. Tingkat C / Standar SBM Sekolah')) ?>
                    </td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">4.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.table.purpose', 'Maksud Perjalanan Dinas')) ?></td>
                    <td class="p-2 font-medium">
                        <?= nl2br(htmlspecialchars($sppd['purpose'])) ?>
                        <?php if (!empty($sppd['st_number'])): ?>
                            <div class="text-[11px] text-slate-600 italic mt-1"><?= htmlspecialchars(__t('surat.sppd_print.table.based_on', 'Berdasarkan Surat Tugas No:')) ?> <?= htmlspecialchars($sppd['st_number']) ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">5.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.table.transport', 'Alat Angkutan yang dipergunakan')) ?></td>
                    <td class="p-2"><?= htmlspecialchars($sppd['transport_type']) ?></td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">6.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold">
                        <?= htmlspecialchars(__t('surat.sppd_print.table.origin', 'a. Tempat Berangkat')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.destination', 'b. Tempat Tujuan')) ?>
                    </td>
                    <td class="p-2">
                        a. <?= htmlspecialchars($sppd['origin']) ?><br>
                        b. <?= htmlspecialchars($sppd['destination']) ?>
                    </td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">7.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold">
                        <?= htmlspecialchars(__t('surat.sppd_print.table.duration', 'a. Lamanya Perjalanan Dinas')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.departure', 'b. Tanggal Berangkat')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.must_return', 'c. Tanggal Harus Kembali')) ?>
                    </td>
                    <td class="p-2">
                        a. <?= $sppd['duration_days'] ?> (<?= terbilang($sppd['duration_days']) ?>) <?= htmlspecialchars(__t('surat.sppd_print.label.days', 'hari')) ?><br>
                        b. <?= formatTglIndo($sppd['departure_date'], $bulan_indo) ?><br>
                        c. <?= formatTglIndo($sppd['return_date'], $bulan_indo) ?>
                    </td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center font-bold">8.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold">
                        <?= htmlspecialchars(__t('surat.sppd_print.table.budget_charge', 'Pembebanan Anggaran')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.funding_source', 'a. Instansi / Sumber Dana')) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.budget_line', 'b. Mata Anggaran')) ?>
                    </td>
                    <td class="p-2">
                        a. <?= htmlspecialchars($sppd['budget_source']) ?><br>
                        <?= htmlspecialchars(__t('surat.sppd_print.table.budget_item', 'b. Belanja Perjalanan Dinas Dalam Daerah')) ?>
                    </td>
                </tr>
                <tr>
                    <td class="p-2 border-r border-slate-900 text-center font-bold">9.</td>
                    <td class="p-2 border-r border-slate-900 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.table.notes', 'Keterangan Lain-lain')) ?></td>
                    <td class="p-2"><?= htmlspecialchars($sppd['notes'] ?: '-') ?></td>
                </tr>
            </tbody>
        </table>

        <!-- Tanda Tangan Lembar I (TTE QR lokal, dapat diverifikasi di verify_document.php) -->
        <div class="flex justify-end items-start text-xs font-sans mt-8">
            <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                'doc_type' => 'SPPD',
                'doc_num' => $sppd['sppd_number'],
                'student_name' => $sppd['employee_name'],
                'custom_name' => $sppd['assigned_by_name'] ?: null,
                'custom_nip' => $sppd['assigned_by_nip'] ?: null,
                'date' => formatTglIndo($sppd['departure_date'], $bulan_indo),
                'show_stamp' => true,
            ]) ?>
        </div>

        <!-- ================= PAGE 2: LEMBAR VISUM & CATATAN PERJALANAN ================= -->
        <div class="page-break pt-8"></div>

        <div class="text-right text-[10px] font-sans text-slate-500 mb-2">
            <?= htmlspecialchars(__t('surat.sppd_print.visum.page_title', 'Halaman 2: Lembar Visum & Catatan Pengesahan Perjalanan Dinas')) ?>
        </div>

        <table class="w-full text-xs font-sans border-collapse border border-slate-900 mb-6">
            <tbody>
                <!-- Butir I -->
                <tr class="border-b border-slate-900">
                    <td class="w-1/2 p-3 border-r border-slate-900"></td>
                    <td class="w-1/2 p-3">
                        <p><?= htmlspecialchars(__t('surat.sppd_print.visum.depart_from', 'I. Berangkat dari :')) ?> <?= htmlspecialchars($sppd['origin']) ?></p>
                        <p class="ml-3"><?= htmlspecialchars(__t('surat.sppd_print.visum.place', '(Tempat Kedudukan)')) ?></p>
                        <p class="ml-3"><?= htmlspecialchars(__t('surat.sppd_print.visum.to', 'Ke :')) ?> <?= htmlspecialchars($sppd['destination']) ?></p>
                        <p class="ml-3"><?= htmlspecialchars(__t('surat.sppd_print.visum.on_date', 'Pada tanggal :')) ?> <?= formatTglIndo($sppd['departure_date'], $bulan_indo) ?></p>
                        <div class="mt-2 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.visum.headmaster_authorized', 'Kepala Sekolah / Pejabat Berwenang,')) ?></div>
                        <div class="h-12"></div>
                        <p class="font-bold underline"><?= htmlspecialchars($sppd['assigned_by_name']) ?></p>
                        <p class="text-[10px]">NIP. <?= htmlspecialchars($sppd['assigned_by_nip']) ?></p>
                    </td>
                </tr>
                <!-- Butir II -->
                <tr class="border-b border-slate-900">
                    <td class="p-3 border-r border-slate-900">
                        <p><?= htmlspecialchars(__t('surat.sppd_print.visum.arrived_at', 'II. Tiba di :')) ?> <?= htmlspecialchars($sppd['destination']) ?></p>
                        <p class="ml-4"><?= htmlspecialchars(__t('surat.sppd_print.visum.on_date', 'Pada tanggal :')) ?> <?= formatTglIndo($sppd['departure_date'], $bulan_indo) ?></p>
                        <div class="mt-2 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.visum.destination_official', 'Kepala / Pejabat Tempat Tujuan,')) ?></div>
                        <div class="h-14"></div>
                        <p class="font-bold underline">(..........................................................)</p>
                        <p class="text-[10px]">NIP. .....................................................</p>
                    </td>
                    <td class="p-3">
                        <p><?= htmlspecialchars(__t('surat.sppd_print.visum.departing_from', 'Berangkat dari :')) ?> <?= htmlspecialchars($sppd['destination']) ?></p>
                        <p class="ml-3"><?= htmlspecialchars(__t('surat.sppd_print.visum.to', 'Ke :')) ?> <?= htmlspecialchars($sppd['origin']) ?></p>
                        <p class="ml-3"><?= htmlspecialchars(__t('surat.sppd_print.visum.on_date', 'Pada tanggal :')) ?> <?= formatTglIndo($sppd['return_date'], $bulan_indo) ?></p>
                        <div class="mt-2 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.visum.destination_official', 'Kepala / Pejabat Tempat Tujuan,')) ?></div>
                        <div class="h-14"></div>
                        <p class="font-bold underline">(..........................................................)</p>
                        <p class="text-[10px]">NIP. .....................................................</p>
                    </td>
                </tr>
                <!-- Butir III -->
                <tr class="border-b border-slate-900">
                    <td class="p-3 border-r border-slate-900">
                        <p><?= htmlspecialchars(__t('surat.sppd_print.visum.arrived_back', 'III. Tiba di :')) ?> <?= htmlspecialchars($sppd['origin']) ?></p>
                        <p class="ml-4"><?= htmlspecialchars(__t('surat.sppd_print.visum.place', '(Tempat Kedudukan)')) ?></p>
                        <p class="ml-4"><?= htmlspecialchars(__t('surat.sppd_print.visum.on_date', 'Pada tanggal :')) ?> <?= formatTglIndo($sppd['return_date'], $bulan_indo) ?></p>
                        <div class="mt-2 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.visum.commitment_official', 'Pejabat Pembuat Komitmen,')) ?></div>
                        <div class="h-14"></div>
                        <p class="font-bold underline"><?= htmlspecialchars($sppd['assigned_by_name']) ?></p>
                        <p class="text-[10px]">NIP. <?= htmlspecialchars($sppd['assigned_by_nip']) ?></p>
                    </td>
                    <td class="p-3 align-top">
                        <p><?= htmlspecialchars(__t('surat.sppd_print.visum.examined_note', 'Telah diperiksa dengan keterangan bahwa perjalanan tersebut di atas benar-benar dilakukan atas perintahnya dan semata-mata untuk kepentingan jabatan dalam waktu yang sesingkat-singkatnya.')) ?></p>
                        <div class="mt-2 font-semibold"><?= htmlspecialchars(__t('surat.sppd_print.visum.commitment_official', 'Pejabat Pembuat Komitmen,')) ?></div>
                        <div class="h-10"></div>
                        <p class="font-bold underline"><?= htmlspecialchars($sppd['assigned_by_name']) ?></p>
                        <p class="text-[10px]">NIP. <?= htmlspecialchars($sppd['assigned_by_nip']) ?></p>
                    </td>
                </tr>
                <!-- Butir IV & V -->
                <tr>
                    <td colspan="2" class="p-3">
                        <p class="font-bold"><?= htmlspecialchars(__t('surat.sppd_print.visum.other_notes', 'IV. CATATAN LAIN-LAIN:')) ?></p>
                        <p class="text-[11px] text-slate-600 mt-1"><?= htmlspecialchars(__tf('surat.sppd_print.visum.funding_note', ['source' => $sppd['budget_source']], 'Perjalanan dinas ini dibiayai menggunakan anggaran :source sesuai ketentuan Standar Biaya Masukan (SBM) yang berlaku.')) ?></p>
                        <p class="font-bold mt-2"><?= htmlspecialchars(__t('surat.sppd_print.visum.attention', 'V. PERHATIAN:')) ?></p>
                        <p class="text-[10px] text-slate-600 italic"><?= htmlspecialchars(__t('surat.sppd_print.visum.responsibility_note', 'PPK yang menerbitkan SPPD, pegawai yang melakukan perjalanan dinas, para pejabat yang mengesahkan tanggal berangkat/tiba, serta bendahara pengeluaran bertanggung jawab berdasarkan peraturan-peraturan keuangan negara apabila negara menderita rugi akibat kesalahan, kelalaian, dan kealpaannya.')) ?></p>
                    </td>
                </tr>
            </tbody>
        </table>

        <!-- ================= PAGE 3: RINCIAN BIAYA & KWITANSI PENERIMAAN ================= -->
        <div class="page-break pt-6"></div>

        <div class="text-center mb-5">
            <h2 class="text-sm font-bold uppercase tracking-wide underline underline-offset-4"><?= htmlspecialchars(__t('surat.sppd_print.costs.title', 'RINCIAN BIAYA PERJALANAN DINAS & KWITANSI PENERIMAAN')) ?></h2>
            <p class="text-xs font-sans text-slate-600 mt-1"><?= htmlspecialchars(__t('surat.sppd_print.costs.attachment', 'Lampiran SPPD')) ?> <?= htmlspecialchars(__t('surat.sppd_print.label.number', 'Nomor')) ?>: <?= htmlspecialchars($sppd['sppd_number']) ?></p>
        </div>

        <table class="w-full text-xs font-sans border-collapse border border-slate-900 mb-6">
            <thead class="bg-slate-100 font-bold border-b border-slate-900 text-center">
                <tr>
                    <th class="w-10 p-2 border-r border-slate-900">No</th>
                    <th class="p-2 border-r border-slate-900 text-left"><?= htmlspecialchars(__t('surat.sppd_print.costs.breakdown', 'Perincian Biaya')) ?></th>
                    <th class="w-36 p-2 border-r border-slate-900 text-right"><?= htmlspecialchars(__t('surat.sppd_print.costs.amount', 'Jumlah (Rp)')) ?></th>
                    <th class="w-48 p-2 text-left"><?= htmlspecialchars(__t('surat.sppd_print.costs.remark', 'Keterangan')) ?></th>
                </tr>
            </thead>
            <tbody>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center">1</td>
                    <td class="p-2 border-r border-slate-900">
                        <?= htmlspecialchars(__t('surat.sppd_print.costs.daily', 'Uang Harian / Uang Saku')) ?><br>
                        <span class="text-slate-600"><?= $sppd['duration_days'] ?> <?= htmlspecialchars(__t('surat.sppd_print.label.days', 'hari')) ?> x Rp <?= number_format($sppd['daily_allowance'], 0, ',', '.') ?></span>
                    </td>
                    <td class="p-2 border-r border-slate-900 text-right font-medium">
                        Rp <?= number_format($sppd['daily_allowance'] * $sppd['duration_days'], 0, ',', '.') ?>
                    </td>
                    <td class="p-2 text-slate-600"><?= htmlspecialchars(__t('surat.sppd_print.costs.daily_standard', 'Sesuai Standar SBM Uang Harian')) ?></td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center">2</td>
                    <td class="p-2 border-r border-slate-900"><?= htmlspecialchars(__t('surat.sppd_print.costs.transport', 'Biaya Transportasi PP')) ?></td>
                    <td class="p-2 border-r border-slate-900 text-right font-medium">
                        Rp <?= number_format($sppd['transport_cost'], 0, ',', '.') ?>
                    </td>
                    <td class="p-2 text-slate-600"><?= htmlspecialchars($sppd['transport_type']) ?></td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center">3</td>
                    <td class="p-2 border-r border-slate-900"><?= htmlspecialchars(__t('surat.sppd_print.costs.lodging', 'Biaya Penginapan / Hotel')) ?></td>
                    <td class="p-2 border-r border-slate-900 text-right font-medium">
                        Rp <?= number_format($sppd['lodging_cost'], 0, ',', '.') ?>
                    </td>
                    <td class="p-2 text-slate-600"><?= htmlspecialchars(__t('surat.sppd_print.costs.lodging_actual', 'At Cost / Riil Penginapan')) ?></td>
                </tr>
                <tr class="border-b border-slate-900">
                    <td class="p-2 border-r border-slate-900 text-center">4</td>
                    <td class="p-2 border-r border-slate-900"><?= htmlspecialchars(__t('surat.sppd_print.costs.other', 'Biaya Lain-lain / Representasi')) ?></td>
                    <td class="p-2 border-r border-slate-900 text-right font-medium">
                        Rp <?= number_format($sppd['other_cost'], 0, ',', '.') ?>
                    </td>
                    <td class="p-2 text-slate-600"><?= htmlspecialchars(__t('surat.sppd_print.costs.other_actual', 'Biaya Riil Penunjang Tugas')) ?></td>
                </tr>
                <tr class="bg-slate-50 font-bold border-b border-slate-900">
                    <td colspan="2" class="p-2 border-r border-slate-900 text-right uppercase"><?= htmlspecialchars(__t('surat.sppd_print.costs.total', 'Total Jumlah Biaya')) ?></td>
                    <td class="p-2 border-r border-slate-900 text-right text-sm">
                        Rp <?= number_format($sppd['total_cost'], 0, ',', '.') ?>
                    </td>
                    <td class="p-2"></td>
                </tr>
                <tr>
                    <td colspan="4" class="p-2.5 italic bg-white text-slate-800">
                        <?= htmlspecialchars(__t('surat.sppd_print.costs.in_words', 'Terbilang')) ?>: <strong><?= ucwords(trim(terbilang($sppd['total_cost']))) ?> Rupiah</strong>
                    </td>
                </tr>
            </tbody>
        </table>

        <!-- Tanda Tangan Kwitansi Rincian Biaya -->
        <div class="grid grid-cols-3 gap-4 text-xs font-sans text-center mt-6">
            <div>
                <p><?= htmlspecialchars(__t('surat.sppd_print.sign.approve', 'Mengetahui / Menyetujui,')) ?></p>
                <p class="font-bold"><?= htmlspecialchars(__t('surat.sppd_print.sign.headmaster', 'Kepala Sekolah')) ?></p>
                <div class="h-16"></div>
                <p class="font-bold underline"><?= htmlspecialchars($sppd['assigned_by_name']) ?></p>
                <p class="text-[10px]">NIP. <?= htmlspecialchars($sppd['assigned_by_nip']) ?></p>
            </div>
            <div>
                <p><?= htmlspecialchars(__t('surat.sppd_print.sign.paid', 'Lunas Dibayar Tanggal')) ?> <?= formatTglIndo($sppd['departure_date'], $bulan_indo) ?></p>
                <p class="font-bold"><?= htmlspecialchars(__t('surat.sppd_print.sign.treasurer', 'Bendahara Pengeluaran / BOS')) ?></p>
                <div class="h-16"></div>
                <p class="font-bold underline">(..........................................................)</p>
                <p class="text-[10px]">NIP. .....................................................</p>
            </div>
            <div>
                <p><?= htmlspecialchars($school_info['doc_city'] ?? __t('surat.sppd_print.fallback.place', 'Di Tempat')) ?>, <?= formatTglIndo($sppd['departure_date'], $bulan_indo) ?></p>
                <p class="font-bold"><?= htmlspecialchars(__t('surat.sppd_print.sign.recipient', 'Pegawai Yang Menerima,')) ?></p>
                <div class="h-16"></div>
                <p class="font-bold underline"><?= htmlspecialchars($sppd['employee_name']) ?></p>
                <p class="text-[10px]">NIP. <?= htmlspecialchars($sppd['employee_nip']) ?></p>
            </div>
        </div>

    </div>
</body>
</html>

