<?php
/**
 * Cetak Lembar Disposisi Surat Masuk Resmi Kedinasan
 * Tata Usaha Sekolah - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator']);
requireStaffCapability('letters.registry');

$mail_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($mail_id <= 0) {
    header("Location: archives.php?error=invalid_id");
    exit;
}

$school_info = getSchoolSettings($pdo);

// Ambil arsip surat masuk
$stmt = $pdo->prepare("
    SELECT m.*, u.name as recorder_name 
    FROM mail_archives m
    LEFT JOIN users u ON m.recorded_by = u.id
    WHERE m.id = ?
");
$stmt->execute([$mail_id]);
$mail = $stmt->fetch();

if (!$mail) {
    header("Location: archives.php?error=not_found");
    exit;
}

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

$today_formatted = formatTglIndo(date('Y-m-d'), $bulan_indo);
$mail_date_formatted = formatTglIndo($mail['mail_date'], $bulan_indo);
$received_date_formatted = formatTglIndo($mail['received_or_sent_date'], $bulan_indo);

$page_title = __t('surat.disposition_print.page_title', 'Lembar Disposisi') . ' - ' . htmlspecialchars($mail['agenda_no'] ?: $mail['reference_no']);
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
            body { background: white !important; color: black !important; padding: 0 !important; margin: 0 !important; }
            .no-print { display: none !important; }
            .print-paper { border: none !important; box-shadow: none !important; padding: 0 !important; max-width: 100% !important; margin: 0 !important; }
            @page { size: A4 portrait; margin: 12mm 15mm 12mm 15mm; }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col items-center p-4 sm:p-8 font-sans antialiased">

    <!-- Action Bar (No Print) -->
    <div class="no-print w-full max-w-3xl mb-6 flex items-center justify-between">
        <a href="archives.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
            <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('surat.disposition_print.btn.back', 'Kembali ke Buku Agenda')) ?>
        </a>
        <div class="flex items-center gap-2">
            <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition inline-flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('surat.disposition_print.btn.print', 'Cetak Lembar Disposisi')) ?>
            </button>
        </div>
    </div>

    <!-- LEMBAR DISPOSISI PRINT VIEW -->
    <div class="print-paper w-full max-w-3xl rounded-2xl border border-white/15 bg-white text-slate-900 p-8 sm:p-10 shadow-2xl">
        
        <!-- KOP SURAT RESMI SEKOLAH -->
        <div class="relative pb-3 mb-4 border-b-4 border-slate-900" style="border-bottom-style: double;">
            <div class="flex items-center justify-center gap-5">
                <?php if (!empty($school_info['school_logo']) && (strpos($school_info['school_logo'], 'uploads/') !== false || strpos($school_info['school_logo'], 'http') !== false || file_exists(__DIR__ . '/../../' . $school_info['school_logo']))): ?>
                    <img src="<?= htmlspecialchars(resolveAssetUrl($school_info['school_logo'], '../../')) ?>" alt="<?= htmlspecialchars(__t('surat.disposition_print.alt.school_logo', 'Logo Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-16 w-16 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0 shadow-sm">
                        <i class="fa-solid fa-graduation-cap text-2xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-serif">
                    <h3 class="text-[11px] font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.header.regional_government', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
                    <h4 class="text-[11px] font-bold uppercase tracking-widest text-slate-800"><?= htmlspecialchars(__t('surat.disposition_print.header.education_office', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name']) ?>
                    </h1>
                    <p class="text-[10px] text-slate-600 mt-0.5 font-sans">
                        <?= htmlspecialchars($school_info['school_address'] ?: __t('surat.disposition_print.fallback.school_address', 'Alamat Instansi Sekolah')) ?> 
                        <?php if (!empty($school_info['school_phone'])): ?> | <?= htmlspecialchars(__t('surat.disposition_print.label.phone', 'Telp')) ?>: <?= htmlspecialchars($school_info['school_phone']) ?><?php endif; ?>
                        <?php if (!empty($school_info['school_email'])): ?> | Email: <?= htmlspecialchars($school_info['school_email']) ?><?php endif; ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- JUDUL DOKUMEN -->
        <div class="text-center my-3">
            <h2 class="text-base sm:text-lg font-black uppercase tracking-wider text-slate-950 underline underline-offset-4">
                <?= htmlspecialchars(__t('surat.disposition_print.doc_title', 'LEMBAR DISPOSISI KEPALA SEKOLAH')) ?>
            </h2>
            <p class="text-[11px] text-slate-600 mt-0.5"><?= htmlspecialchars(__t('surat.disposition_print.doc_subtitle', 'Bagian Administrasi & Tata Usaha Sekolah')) ?></p>
        </div>

        <!-- TABEL DATA SURAT MASUK -->
        <div class="border-2 border-slate-900 rounded-lg overflow-hidden text-xs my-4">
            <table class="w-full border-collapse">
                <tbody>
                    <tr class="border-b border-slate-900">
                        <td class="w-1/4 p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.table.agenda_no', 'Nomor Agenda')) ?></td>
                        <td class="w-1/4 p-2.5 font-bold font-mono text-slate-900 border-r border-slate-900">
                            <?= htmlspecialchars($mail['agenda_no'] ?: '-') ?>
                        </td>
                        <td class="w-1/4 p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.table.security_level', 'Tingkat Keamanan')) ?></td>
                        <td class="w-1/4 p-2.5 text-slate-900">
                            <span class="inline-flex items-center gap-1.5 font-medium">
                                <span class="border border-slate-900 px-1 py-0.2 text-[10px] font-bold">✓</span> <?= htmlspecialchars(__t('surat.disposition_print.security.normal', 'Biasa')) ?>
                                <span class="border border-slate-400 px-1 py-0.2 text-[10px] text-slate-400 ml-1"> </span> <?= htmlspecialchars(__t('surat.disposition_print.security.important', 'Penting')) ?>
                                <span class="border border-slate-400 px-1 py-0.2 text-[10px] text-slate-400 ml-1"> </span> <?= htmlspecialchars(__t('surat.disposition_print.security.confidential', 'Rahasia')) ?>
                            </span>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-900">
                        <td class="p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.table.received_date', 'Tanggal Penerimaan')) ?></td>
                        <td class="p-2.5 font-medium text-slate-900 border-r border-slate-900">
                            <?= $received_date_formatted ?>
                        </td>
                        <td class="p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.table.letter_date', 'Tanggal Surat')) ?></td>
                        <td class="p-2.5 font-medium text-slate-900">
                            <?= $mail_date_formatted ?>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-900">
                        <td class="p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.table.incoming_number', 'Nomor Surat Masuk')) ?></td>
                        <td colspan="3" class="p-2.5 font-bold font-mono text-slate-950">
                            <?= htmlspecialchars($mail['reference_no']) ?>
                        </td>
                    </tr>
                    <tr class="border-b border-slate-900">
                        <td class="p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700"><?= htmlspecialchars(__t('surat.disposition_print.table.sender', 'Asal Instansi / Pengirim')) ?></td>
                        <td colspan="3" class="p-2.5 font-semibold text-slate-900">
                            <?= htmlspecialchars($mail['sender_or_recipient']) ?>
                        </td>
                    </tr>
                    <tr>
                        <td class="p-2.5 font-semibold bg-slate-100 border-r border-slate-900 text-slate-700 align-top"><?= htmlspecialchars(__t('surat.disposition_print.table.subject', 'Perihal / Ringkasan Isi')) ?></td>
                        <td colspan="3" class="p-2.5 text-slate-900 leading-relaxed">
                            <strong class="text-slate-950"><?= htmlspecialchars($mail['subject']) ?></strong>
                            <?php if (!empty($mail['description'])): ?>
                                <p class="mt-1 text-slate-600 text-[11px] italic"><?= nl2br(htmlspecialchars($mail['description'])) ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- INSTRUKSI DISPOSISI & TUJUAN -->
        <div class="grid grid-cols-2 gap-4 text-xs my-4 border-2 border-slate-900 rounded-lg overflow-hidden">
            <!-- Kolom Kiri: Diteruskan Kepada -->
            <div class="p-3 border-r border-slate-900">
                <div class="font-bold text-[11px] uppercase tracking-wider text-slate-800 border-b border-slate-300 pb-1.5 mb-2.5 flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('surat.disposition_print.section.forward_to', '1. Diteruskan Kepada:')) ?></span>
                    <span class="text-[9px] text-slate-500 font-normal"><?= htmlspecialchars(__t('surat.disposition_print.hint.check_target', '(Centang yang dituju)')) ?></span>
                </div>
                <?php
                $targets = [
                    __t('surat.disposition_print.target.curriculum', 'Wakasek Kurikulum / Akademik'),
                    __t('surat.disposition_print.target.student_affairs', 'Wakasek Kesiswaan & Tatib'),
                    __t('surat.disposition_print.target.facilities', 'Wakasek Sarana & Prasarana'),
                    __t('surat.disposition_print.target.public_relations', 'Wakasek Humas & Hubin'),
                    __t('surat.disposition_print.target.counseling', 'Koordinator Bimbingan Konseling (BK)'),
                    __t('surat.disposition_print.target.admin_head', 'Kepala Tata Usaha (Ka. TU)'),
                    __t('surat.disposition_print.target.treasurer', 'Bendahara Sekolah / Keuangan'),
                    __t('surat.disposition_print.target.student_council', 'Pembina OSIS / Ekstrakurikuler'),
                    __t('surat.disposition_print.target.homeroom', 'Wali Kelas / Dewan Guru Terkait')
                ];
                $active_target = $mail['disposition_target'] ?? '';
                ?>
                <div class="space-y-1.5">
                    <?php foreach ($targets as $t): 
                        $is_checked = (!empty($active_target) && stripos($active_target, explode(' ', $t)[1] ?? $t) !== false);
                    ?>
                        <label class="flex items-center gap-2 cursor-pointer text-[11px] text-slate-800">
                            <span class="h-3.5 w-3.5 rounded border border-slate-900 flex items-center justify-center text-[9px] font-bold <?= $is_checked ? 'bg-slate-900 text-white' : 'bg-white' ?>">
                                <?= $is_checked ? '✓' : '' ?>
                            </span>
                            <span><?= htmlspecialchars($t) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php if (!empty($active_target)): ?>
                    <p class="text-[10px] text-slate-600 mt-2 italic"><?= htmlspecialchars(__t('surat.disposition_print.label.recorded_in_system', 'Tercatat pada sistem')) ?>: <?= htmlspecialchars($active_target) ?></p>
                <?php endif; ?>
            </div>

            <!-- Kolom Kanan: Instruksi / Petunjuk Pimpinan -->
            <div class="p-3">
                <div class="font-bold text-[11px] uppercase tracking-wider text-slate-800 border-b border-slate-300 pb-1.5 mb-2.5 flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('surat.disposition_print.section.instructions', '2. Instruksi / Tindak Lanjut:')) ?></span>
                    <span class="text-[9px] text-slate-500 font-normal"><?= htmlspecialchars(__t('surat.disposition_print.hint.headmaster_instructions', '(Petunjuk Kepala Sekolah)')) ?></span>
                </div>
                <?php
                $instructions = [
                    __t('surat.disposition_print.instruction.follow_up', 'Tindak lanjuti & selesaikan segera'),
                    __t('surat.disposition_print.instruction.attend', 'Hadiri / Wakili & laporkan hasilnya'),
                    __t('surat.disposition_print.instruction.study', 'Pelajari & siapkan bahan pertimbangan'),
                    __t('surat.disposition_print.instruction.coordinate', 'Koordinasikan dengan pihak terkait'),
                    __t('surat.disposition_print.instruction.schedule', 'Jadwalkan / Agendakan kegiatan'),
                    __t('surat.disposition_print.instruction.reply', 'Balas / Buatkan konsep surat jawaban'),
                    __t('surat.disposition_print.instruction.archive', 'Untuk diketahui / Simpan arsip')
                ];
                $active_ins = $mail['disposition_instruction'] ?? '';
                ?>
                <div class="space-y-1.5">
                    <?php foreach ($instructions as $ins): 
                        $is_checked_ins = (!empty($active_ins) && stripos($active_ins, explode(' ', $ins)[0]) !== false);
                    ?>
                        <label class="flex items-center gap-2 cursor-pointer text-[11px] text-slate-800">
                            <span class="h-3.5 w-3.5 rounded border border-slate-900 flex items-center justify-center text-[9px] font-bold <?= $is_checked_ins ? 'bg-slate-900 text-white' : 'bg-white' ?>">
                                <?= $is_checked_ins ? '✓' : '' ?>
                            </span>
                            <span><?= htmlspecialchars($ins) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- CATATAN KHUSUS DISPOSISI -->
        <div class="border-2 border-slate-900 rounded-lg p-3 text-xs my-4">
            <span class="font-bold text-[11px] uppercase tracking-wider text-slate-800 block mb-1">
                <?= htmlspecialchars(__t('surat.disposition_print.label.additional_notes', 'Catatan / Petunjuk Tambahan Kepala Sekolah:')) ?>
            </span>
            <div class="min-h-[50px] p-2 rounded bg-slate-50 border border-slate-200 text-slate-900 text-xs leading-relaxed italic">
                <?= !empty($mail['disposition_instruction']) ? nl2br(htmlspecialchars($mail['disposition_instruction'])) : __t('surat.disposition_print.fallback.no_notes', '(Belum ada catatan tertulis khusus)') ?>
            </div>
            <?php if (!empty($mail['disposition_due_date'])): ?>
                <p class="mt-2 text-[11px] font-semibold text-slate-800">
                    <?= htmlspecialchars(__t('surat.disposition_print.label.due_date', 'Batas waktu tindak lanjut')) ?>: <?= htmlspecialchars(formatTglIndo($mail['disposition_due_date'], $bulan_indo)) ?>
                </p>
            <?php endif; ?>
        </div>

        <!-- TANDA TANGAN KEPALA SEKOLAH & TATA USAHA -->
        <div class="grid grid-cols-2 gap-8 text-xs pt-4 mt-6">
            <div class="text-left font-sans">
                <p class="text-slate-600"><?= htmlspecialchars(__t('surat.disposition_print.label.recorded_by', 'Dicatat oleh Staf Tata Usaha:')) ?></p>
                <p class="font-bold text-slate-800 mt-0.5"><?= htmlspecialchars($mail['recorder_name'] ?: __t('surat.disposition_print.fallback.staff', 'Staf TU Sekolah')) ?></p>
                <div class="h-16 flex items-end">
                    <span class="text-[10px] text-slate-400 italic"><?= htmlspecialchars(__t('surat.disposition_print.label.officer_initial', 'Paraf Petugas TU:')) ?> ____________</span>
                </div>
            </div>
            <div class="text-right font-sans">
                <p class="text-slate-700 font-medium"><?= htmlspecialchars(__t('surat.disposition_print.label.established_at', 'Ditetapkan di:')) ?> <?= htmlspecialchars($school_info['doc_city'] ?? __t('surat.disposition_print.fallback.city', 'Kota Sekolah')) ?></p>
                <p class="text-slate-700 font-medium"><?= htmlspecialchars(__t('surat.disposition_print.label.on_date', 'Pada tanggal:')) ?> <?= $today_formatted ?></p>
                <p class="font-bold text-slate-950 mt-1 uppercase"><?= htmlspecialchars(__t('surat.disposition_print.label.headmaster', 'Kepala Sekolah,')) ?></p>
                
                <!-- Ruang Tanda Tangan & Stempel -->
                <div class="h-16 flex items-center justify-end">
                    <?php if (!empty($school_info['headmaster_signature_image']) && file_exists(__DIR__ . '/../../' . $school_info['headmaster_signature_image'])): ?>
                        <img src="<?= htmlspecialchars(resolveAssetUrl($school_info['headmaster_signature_image'], '../../')) ?>" alt="<?= htmlspecialchars(__t('surat.disposition_print.alt.headmaster_signature', 'Tanda Tangan Kepala Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="h-14 object-contain">
                    <?php else: ?>
                        <div class="h-14 w-28 border border-dashed border-slate-300 rounded flex items-center justify-center text-[10px] text-slate-400">
                            <?= htmlspecialchars(__t('surat.disposition_print.label.signature_stamp', '( Tanda Tangan & Cap )')) ?>
                        </div>
                    <?php endif; ?>
                </div>

                <p class="font-black text-slate-950 underline underline-offset-2">
                    <?= htmlspecialchars($school_info['headmaster_name'] ?: 'Drs. H. Ahmad Dahlan, M.Pd') ?>
                </p>
                <p class="text-[11px] text-slate-600">
                    NIP. <?= htmlspecialchars($school_info['headmaster_nip'] ?: '19750815 199903 1 002') ?>
                </p>
            </div>
        </div>

        <!-- FOOTER LEMBAR DISPOSISI -->
        <div class="mt-8 pt-3 border-t border-slate-300 flex items-center justify-between text-[10px] text-slate-500 font-sans">
            <span><?= htmlspecialchars(__t('surat.disposition_print.footer.system', 'Sistem Informasi Tata Usaha & Kearsipan Sekolah - Dokumen Resmi')) ?></span>
            <span><?= htmlspecialchars(__t('surat.disposition_print.label.printed', 'Dicetak')) ?>: <?= date('d/m/Y H:i') ?> WIB</span>
        </div>

    </div>

</body>
</html>

