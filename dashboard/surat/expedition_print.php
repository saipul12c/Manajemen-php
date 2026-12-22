<?php
/**
 * Cetak Lembar Buku Ekspedisi Surat Keluar Resmi Kedinasan
 * Standar Tata Usaha & Kearsipan Sekolah - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator']);
requireStaffCapability('letters.registry');

$school_info = getSchoolSettings($pdo);

// Nama bulan Indonesia
$bulan_indo = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

function formatTglIndo(?string $date_str, array $bulan_indo): string {
    if (!$date_str || $date_str === '0000-00-00') return '-';
    $t = strtotime($date_str);
    if (!$t) return '-';
    return date('j', $t) . ' ' . ($bulan_indo[(int)date('n', $t)] ?? '') . ' ' . date('Y', $t);
}

// Filter Parameter
$single_id   = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$start_date  = trim($_GET['start_date'] ?? '');
$end_date    = trim($_GET['end_date'] ?? '');

$sql = "
    SELECT m.*, u.name as recorder_name 
    FROM mail_archives m
    LEFT JOIN users u ON m.recorded_by = u.id
    WHERE m.mail_type = 'keluar'
";
$params = [];

if ($single_id > 0) {
    $sql .= " AND m.id = ?";
    $params[] = $single_id;
} else {
    if ($start_date !== '') {
        $sql .= " AND m.received_or_sent_date >= ?";
        $params[] = $start_date;
    }
    if ($end_date !== '') {
        $sql .= " AND m.received_or_sent_date <= ?";
        $params[] = $end_date;
    }
    $sql .= " ORDER BY m.received_or_sent_date DESC, m.id DESC LIMIT 50";
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$letters = $stmt->fetchAll();

$page_title = __t('surat.expedition_print.page_title', 'Buku Ekspedisi Surat Keluar') . ' - ' . htmlspecialchars($school_info['school_name']);
$today_formatted = formatTglIndo(date('Y-m-d'), $bulan_indo);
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
            body { background: white !important; color: black !important; padding: 0 !important; margin: 0 !important; font-size: 10.5pt; }
            .no-print { display: none !important; }
            .print-paper { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: 100% !important; margin: 0 !important; }
            @page { size: A4 landscape; margin: 10mm 12mm 10mm 12mm; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col items-center p-4 sm:p-8 font-sans antialiased">

    <!-- Action Bar (No Print) -->
    <div class="no-print w-full max-w-5xl mb-6 flex items-center justify-between">
        <a href="archives.php?tab=keluar" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('surat.expedition_print.btn.back', 'Kembali ke Buku Agenda')) ?>
        </a>
        <div class="flex items-center gap-2">
            <button onclick="window.print()" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-amber-500/25 transition inline-flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('surat.expedition_print.btn.print', 'Cetak Lembar Ekspedisi')) ?>
            </button>
        </div>
    </div>

    <!-- LEMBAR CETAK BUKU EKSPEDISI RESMI (A4 LANDSCAPE) -->
    <div class="print-paper w-full max-w-5xl rounded-3xl border border-white/15 bg-white text-slate-900 p-8 sm:p-10 shadow-2xl">
        
        <!-- KOP SURAT DINAS RESMI -->
        <div class="relative pb-3 mb-4 border-b-4 border-slate-900" style="border-bottom-style: double;">
            <div class="flex items-center justify-center gap-5">
                <?php if (!empty($school_info['school_logo']) && (strpos($school_info['school_logo'], 'uploads/') !== false || strpos($school_info['school_logo'], 'http') !== false || file_exists(__DIR__ . '/../../' . $school_info['school_logo']))): ?>
                    <img src="<?= htmlspecialchars(resolveAssetUrl($school_info['school_logo'], '../../')) ?>" alt="<?= htmlspecialchars(__t('surat.expedition_print.alt.school_logo', 'Logo Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-16 w-16 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0">
                        <i class="fa-solid fa-graduation-cap text-2xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-sans">
                    <h3 class="text-[11px] font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('surat.expedition_print.header.regional_government', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                    <h4 class="text-[11px] font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('surat.expedition_print.header.education_office', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name']) ?>
                    </h1>
                    <p class="text-[11px] text-slate-600">
                        <?= htmlspecialchars($school_info['school_address']) ?> | <?= htmlspecialchars(__t('surat.expedition_print.label.phone', 'Telp')) ?>: <?= htmlspecialchars($school_info['school_phone']) ?> | Email: <?= htmlspecialchars($school_info['school_email']) ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- JUDUL BUKU EKSPEDISI -->
        <div class="text-center my-4">
            <h2 class="text-base font-black uppercase tracking-wider text-slate-900 underline decoration-2">
                <?= htmlspecialchars(__t('surat.expedition_print.doc_title', 'BUKU EKSPEDISI SURAT KELUAR DINAS')) ?>
            </h2>
            <p class="text-xs text-slate-600 font-mono mt-0.5">
                <?= htmlspecialchars(__t('surat.expedition_print.doc_subtitle', 'Tanda Terima Fisik Pengiriman Dokumen Resmi Tata Usaha & Kearsipan')) ?>
            </p>
        </div>

        <!-- TABEL FORMULIR EKSPEDISI RESMI -->
        <div class="border border-slate-900 rounded-xl overflow-hidden my-4 text-[11px]">
            <table class="w-full border-collapse">
                <thead>
                    <tr class="bg-slate-100 text-slate-900 border-b border-slate-900 text-center font-bold">
                        <th class="p-2 border-r border-slate-900 w-10">No</th>
                        <th class="p-2 border-r border-slate-900 w-24"><?= htmlspecialchars(__t('surat.expedition_print.table.sent_date', 'Tgl Kirim')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-36"><?= htmlspecialchars(__t('surat.expedition_print.table.letter_number', 'Nomor Surat')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-24"><?= htmlspecialchars(__t('surat.expedition_print.table.letter_date', 'Tgl Surat')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-44"><?= htmlspecialchars(__t('surat.expedition_print.table.destination', 'Tujuan / Kepada Yth.')) ?></th>
                        <th class="p-2 border-r border-slate-900"><?= htmlspecialchars(__t('surat.expedition_print.table.subject', 'Perihal / Isi Ringkas Surat')) ?></th>
                        <th class="p-2 border-r border-slate-900 w-32"><?= htmlspecialchars(__t('surat.expedition_print.table.recipient_name', 'Nama Terang Penerima')) ?></th>
                        <th class="p-2 w-36"><?= htmlspecialchars(__t('surat.expedition_print.table.signature_stamp', 'Tanda Tangan & Cap Stempel')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-300">
                    <?php if (empty($letters)): ?>
                        <tr>
                            <td colspan="8" class="p-6 text-center text-slate-500 italic">
                                <?= htmlspecialchars(__t('surat.expedition_print.empty', 'Belum ada arsip surat keluar yang tercatat untuk lembar ekspedisi ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $no = 1; foreach ($letters as $l): ?>
                            <tr class="align-top">
                                <td class="p-2 text-center border-r border-slate-300 font-mono font-semibold"><?= $no++ ?></td>
                                <td class="p-2 text-center border-r border-slate-300 font-mono"><?= formatTglIndo($l['received_or_sent_date'], $bulan_indo) ?></td>
                                <td class="p-2 border-r border-slate-300 font-mono font-bold text-slate-900 break-words"><?= htmlspecialchars($l['reference_no']) ?></td>
                                <td class="p-2 text-center border-r border-slate-300 font-mono"><?= formatTglIndo($l['mail_date'], $bulan_indo) ?></td>
                                <td class="p-2 border-r border-slate-300 font-semibold text-slate-900"><?= htmlspecialchars($l['sender_or_recipient'] ?: __t('surat.expedition_print.fallback.agency', 'Instansi / Pihak Terkait')) ?></td>
                                <td class="p-2 border-r border-slate-300 text-slate-800 leading-snug">
                                    <span class="font-bold block"><?= htmlspecialchars($l['subject']) ?></span>
                                    <?php if (!empty($l['description'])): ?>
                                        <span class="text-[10px] text-slate-500 mt-0.5 block leading-normal"><?= htmlspecialchars($l['description']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-2 border-r border-slate-300">
                                    <div class="h-14 flex items-end">
                                        <div class="w-full border-b border-dotted border-slate-400 pb-0.5 text-center text-[10px] text-slate-400">
                                            ( .................................. )
                                        </div>
                                    </div>
                                </td>
                                <td class="p-2 text-center">
                                    <div class="h-14 flex flex-col justify-between items-center">
                                        <span class="text-[9px] text-slate-400"><?= htmlspecialchars(__t('surat.expedition_print.label.initial_stamp', 'Paraf & Stempel:')) ?></span>
                                        <div class="w-full h-8 border border-dashed border-slate-300 rounded bg-slate-50/50"></div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php 
                        // Tambahkan baris kosong jika surat sedikit agar lembar ekspedisi siap pakai kurir
                        $empty_rows_needed = max(0, 5 - count($letters));
                        for ($er = 0; $er < $empty_rows_needed; $er++): 
                        ?>
                            <tr class="align-top h-14">
                                <td class="p-2 text-center border-r border-slate-300 font-mono text-slate-400"><?= $no++ ?></td>
                                <td class="p-2 border-r border-slate-300"></td>
                                <td class="p-2 border-r border-slate-300"></td>
                                <td class="p-2 border-r border-slate-300"></td>
                                <td class="p-2 border-r border-slate-300"></td>
                                <td class="p-2 border-r border-slate-300"></td>
                                <td class="p-2 border-r border-slate-300 flex items-end h-14"><div class="w-full border-b border-dotted border-slate-400 pb-0.5 text-center text-[9px] text-slate-300">(....................)</div></td>
                                <td class="p-2"></td>
                            </tr>
                        <?php endfor; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- TANDA TANGAN PETUGAS EKSPEDISI & PENGESAHAN KEPALA SEKOLAH -->
        <div class="grid grid-cols-2 gap-8 pt-4 mt-6 border-t border-slate-300 text-xs">
            <div class="text-left space-y-1">
                <p class="text-slate-600"><?= htmlspecialchars(__t('surat.expedition_print.label.recorded_by', 'Dicatat dan Dikirimkan Oleh:')) ?></p>
                <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.expedition_print.label.officer', 'Petugas Ekspedisi / Staf Tata Usaha')) ?></p>
                <div class="h-16 flex items-center">
                    <span class="text-[10px] font-mono text-slate-400 border border-dashed border-slate-300 px-3 py-1 rounded">
                        <?= htmlspecialchars(__t('surat.expedition_print.label.officer_signature', 'Tanda Tangan Petugas')) ?>
                    </span>
                </div>
                <p class="font-bold text-slate-900 underline">
                    <?= htmlspecialchars($_SESSION['user_name'] ?? __t('surat.expedition_print.fallback.staff', 'Staf Tata Usaha')) ?>
                </p>
                <p class="text-[10px] text-slate-500 font-mono">NIP / ID: <?= htmlspecialchars($_SESSION['user_nisn'] ?? 'TU-'.sprintf('%04d', $_SESSION['user_id'])) ?></p>
            </div>

            <div class="text-right space-y-1">
                <p class="text-slate-600">Jakarta, <?= $today_formatted ?></p>
                <p class="font-bold text-slate-900"><?= htmlspecialchars(__t('surat.expedition_print.label.acknowledged', 'Mengetahui, Kepala Sekolah')) ?></p>
                <div class="h-16 flex justify-end items-center">
                    <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                        'doc_type' => 'BUKU_EKSPEDISI',
                        'doc_num' => 'EKSP/' . date('Y/m/d'),
                        'student_name' => 'Kearsipan Ekspedisi',
                        'date' => $today_formatted
                    ]) ?>
                </div>
            </div>
        </div>

    </div>

</body>
</html>

