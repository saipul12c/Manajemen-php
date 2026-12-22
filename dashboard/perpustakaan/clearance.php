<?php
/**
 * Verifikasi & Surat Keterangan Bebas Perpustakaan (Library Clearance)
 * Memverifikasi tanggungan koleksi buku dan denda siswa serta menerbitkan surat bebas pustaka resmi.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id   = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'];
$page_title = __t('perpus.clearance.page_title', 'Surat Bebas Perpustakaan');
$is_librarian = in_array($user_role, ['administrator', 'staf'], true);

// Identifikasi Target Siswa
$target_student_id = null;

if ($user_role === 'siswa') {
    $target_student_id = $user_id;
} elseif ($user_role === 'orang_tua') {
    $req_child = isset($_GET['student_id']) && is_numeric($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
    if ($req_child > 0) {
        $stmt_verify = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? AND student_id = ? LIMIT 1");
        $stmt_verify->execute([$user_id, $req_child]);
        if ($stmt_verify->fetchColumn()) {
            $target_student_id = $req_child;
        }
    }
    if (!$target_student_id) {
        $stmt_child = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? LIMIT 1");
        $stmt_child->execute([$user_id]);
        $target_student_id = (int) $stmt_child->fetchColumn();
    }
} else {
    // Staf & Admin bisa memilih siswa dari query string atau form pencarian
    if (isset($_GET['student_id']) && is_numeric($_GET['student_id'])) {
        $target_student_id = (int) $_GET['student_id'];
    }
}

// Ambil info siswa
$student_info = null;
if ($target_student_id > 0) {
    $stmt_s = $pdo->prepare("
        SELECT u.id, u.name, u.nisn, u.gender, c.name as class_name, c.grade_level
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE u.id = ? AND u.role = 'siswa'
        LIMIT 1
    ");
    $stmt_s->execute([$target_student_id]);
    $student_info = $stmt_s->fetch();
}

// Cek Tanggungan Sirkulasi & Denda
$active_loans = [];
$total_fines  = 0.00;
$is_cleared   = false;

if ($student_info) {
    // 1. Buku yang masih berstatus 'dipinjam'
    $stmt_al = $pdo->prepare("
        SELECT l.id, l.borrow_date, l.due_date, b.code as book_code, b.title as book_title, b.shelf_location,
               DATEDIFF(CURRENT_DATE(), l.due_date) as days_overdue,
               CASE WHEN CURRENT_DATE() > l.due_date THEN DATEDIFF(CURRENT_DATE(), l.due_date) * 1000 ELSE 0 END as calculated_fine
        FROM library_loans l
        JOIN library_books b ON l.book_id = b.id
        WHERE l.user_id = ? AND l.status = 'dipinjam'
        ORDER BY l.due_date ASC
    ");
    $stmt_al->execute([$student_info['id']]);
    $active_loans = $stmt_al->fetchAll();

    // 2. Denda yang belum terselesaikan
    foreach ($active_loans as $al) {
        $total_fines += (float) $al['calculated_fine'];
    }

    $is_cleared = (count($active_loans) === 0 && $total_fines <= 0);
}

// Ambil data sekolah untuk Kop Surat
$school_info    = getSchoolSettings($pdo);
$school_name    = $school_info['school_name'] ?? 'SMA Bina Bangsa Nusantara';
$school_address = $school_info['school_address'] ?? 'Jl. Pendidikan Nasional No. 45, Jakarta';
$school_phone   = $school_info['school_phone'] ?? '(021) 789-0123';
$school_email   = $school_info['school_email'] ?? 'info@binabangsa.sch.id';
$academic_year  = $school_info['academic_year'] ?? '2026/2027 Ganjil';

// Nomor surat unik
$letter_no = "421.3 / " . ($student_info ? str_pad((string)$student_info['id'], 3, '0', STR_PAD_LEFT) : '001') . " / PERPUS / " . date('Y');

// Daftar siswa untuk pencarian staf
$students_dropdown = [];
if ($is_librarian) {
    $students_dropdown = $pdo->query("
        SELECT u.id, u.name, u.nisn, c.name as class_name
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE u.role = 'siswa'
        ORDER BY c.name ASC, u.name ASC
    ")->fetchAll();
}

include __DIR__ . "/../includes/header.php";
?>

<style>
@media print {
    * {
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    body * {
        visibility: hidden;
    }
    #certificateSheet, #certificateSheet * {
        visibility: visible;
    }
    #certificateSheet {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
        margin: 0;
        padding: 15mm 20mm;
        background: white !important;
        color: black !important;
        box-shadow: none !important;
        border: none !important;
    }
    .no-print {
        display: none !important;
    }
}
</style>

<div class="space-y-6">

    <!-- Sub Navigasi Modul Perpustakaan -->
    <div class="no-print">
        <?php include __DIR__ . "/_nav.php"; ?>

        <!-- Header Section -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <div class="inline-flex items-center gap-2 rounded-full border border-teal-500/20 bg-teal-500/10 px-3 py-1 text-xs font-semibold text-teal-400 mb-2">
                    <i class="fa-solid fa-file-circle-check"></i> <?= htmlspecialchars(__t('perpus.clearance.badge', 'Surat Keterangan Administrasi')) ?>
                </div>
                <h1 class="text-2xl sm:text-3xl font-extrabold text-white"><?= htmlspecialchars(__t('perpus.clearance.heading', 'Surat Bebas Perpustakaan')) ?></h1>
                <p class="text-sm text-slate-400 mt-1"><?= htmlspecialchars(__t('perpus.clearance.subtitle', 'Validasi status pengembalian seluruh koleksi buku dan bebas denda untuk syarat kelulusan / mutasi.')) ?></p>
            </div>

            <?php if ($student_info && $is_cleared): ?>
                <div class="flex items-center gap-3">
                    <button type="button" onclick="window.print()" 
                            class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2.5 text-xs sm:text-sm font-bold text-white shadow-lg shadow-blue-600/25 transition flex items-center gap-2 cursor-pointer">
                        <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('perpus.clearance.print', 'Cetak Surat Resmi (Print / PDF)')) ?>
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <!-- Pemilih Siswa untuk Admin & Staf -->
        <?php if ($is_librarian): ?>
            <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur-xl shadow-xl">
                <form method="GET" action="clearance.php" class="flex flex-col sm:flex-row items-center gap-3">
                    <div class="w-full sm:flex-1">
                        <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.clearance.select_student', 'Pilih Siswa yang Diverifikasi:')) ?></label>
                        <select name="student_id" required onchange="this.form.submit()"
                                class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none">
                            <option value=""><?= htmlspecialchars(__t('perpus.clearance.select_placeholder', '-- Pilih Nama Siswa / NISN --')) ?></option>
                            <?php foreach ($students_dropdown as $st): ?>
                                <option value="<?= $st['id'] ?>" <?= ($target_student_id === (int)$st['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($st['name']) ?> (<?= htmlspecialchars($st['class_name'] ?: __t('perpus.clearance.no_class', 'Tanpa Kelas')) ?> - NISN: <?= htmlspecialchars($st['nisn'] ?: '-') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sm:pt-5 w-full sm:w-auto">
                        <button type="submit" class="w-full sm:w-auto rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2.5 text-xs font-bold text-white transition">
                            <?= htmlspecialchars(__t('perpus.clearance.check', 'Cek Tanggungan')) ?>
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- KARTU STATUS VALIDASI -->
        <?php if ($student_info): ?>
            <div class="rounded-3xl border p-6 backdrop-blur-xl shadow-xl <?= $is_cleared ? 'border-emerald-500/40 bg-emerald-950/20' : 'border-rose-500/40 bg-rose-950/20' ?>">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-center gap-4">
                        <div class="flex h-14 w-14 items-center justify-center rounded-2xl <?= $is_cleared ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' : 'bg-rose-500/20 text-rose-400 border border-rose-500/30' ?> text-2xl font-black">
                            <i class="fa-solid <?= $is_cleared ? 'fa-shield-halved' : 'fa-circle-exclamation' ?>"></i>
                        </div>
                        <div>
                            <span class="rounded-md px-2.5 py-0.5 text-[10px] font-bold uppercase border <?= $is_cleared ? 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' : 'bg-rose-500/10 text-rose-300 border-rose-500/30' ?>">
                                <?= htmlspecialchars($is_cleared ? __t('perpus.clearance.status_cleared', 'BEBAS PERPUSTAKAAN') : __t('perpus.clearance.status_pending', 'MASIH MEMILIKI TANGGUNGAN')) ?>
                            </span>
                            <h3 class="text-xl font-bold text-white mt-1"><?= htmlspecialchars($student_info['name']) ?></h3>
                            <p class="text-xs text-slate-300 mt-0.5">
                                <?= htmlspecialchars($student_info['class_name'] ?: __t('perpus.clearance.student', 'Siswa')) ?> • NISN: <strong class="font-mono text-white"><?= htmlspecialchars($student_info['nisn'] ?: '-') ?></strong>
                            </p>
                        </div>
                    </div>

                    <div class="text-left sm:text-right">
                        <span class="text-xs text-slate-400 block"><?= htmlspecialchars(__t('perpus.clearance.loan_status', 'Status Buku Pinjaman')) ?></span>
                        <span class="text-base font-bold <?= count($active_loans) === 0 ? 'text-emerald-400' : 'text-rose-400' ?>">
                            <?= htmlspecialchars(__tf('perpus.clearance.books_not_returned', ['count' => count($active_loans)], ':count Buku Belum Kembali')) ?>
                        </span>
                        <div class="text-xs <?= $total_fines <= 0 ? 'text-emerald-400' : 'text-rose-400 font-bold' ?> mt-0.5">
                            <?= htmlspecialchars(__t('perpus.clearance.fine', 'Denda:')) ?> <?= formatRupiah($total_fines) ?>
                        </div>
                    </div>
                </div>

                <!-- DAFTAR BUKU TANGGUNGAN JIKA BELUM BEBAS -->
                <?php if (!$is_cleared): ?>
                    <div class="mt-5 pt-4 border-t border-rose-500/20 space-y-3">
                        <h4 class="text-xs font-bold text-rose-300 uppercase tracking-wider">
                            <?= htmlspecialchars(__t('perpus.clearance.detail_heading', 'Rincian Buku yang Wajib Dikembalikan ke Perpustakaan:')) ?>
                        </h4>
                        <div class="space-y-2">
                            <?php foreach ($active_loans as $al): ?>
                                <div class="rounded-2xl border border-white/10 bg-slate-950/80 p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                                    <div>
                                        <span class="font-mono text-[10px] text-teal-400">[<?= htmlspecialchars($al['book_code']) ?>]</span>
                                        <h5 class="font-bold text-white"><?= htmlspecialchars($al['book_title']) ?></h5>
                                        <span class="text-slate-400 text-[11px]"><?= htmlspecialchars(__t('perpus.clearance.shelf_location', 'Lokasi Rak:')) ?> <?= htmlspecialchars($al['shelf_location']) ?></span>
                                    </div>
                                    <div class="text-right">
                                        <div class="text-slate-400 text-[11px]"><?= htmlspecialchars(__t('perpus.clearance.due_date', 'Jatuh Tempo:')) ?> <span class="font-mono text-white"><?= date('d/m/Y', strtotime($al['due_date'])) ?></span></div>
                                        <?php if ($al['days_overdue'] > 0): ?>
                                            <span class="text-rose-400 font-bold"><?= htmlspecialchars(__tf('perpus.clearance.overdue', ['days' => $al['days_overdue'], 'fine' => formatRupiah((float)$al['calculated_fine'])], 'Terlambat :days hari (Denda: :fine)')) ?></span>
                                        <?php else: ?>
                                            <span class="text-emerald-400"><?= htmlspecialchars(__t('perpus.clearance.within_loan', 'Dalam masa pinjam')) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="text-xs text-rose-300/80 italic mt-2">
                            <?= htmlspecialchars(__t('perpus.clearance.return_note', '* Harap kembalikan buku fisik di atas ke meja petugas perpustakaan untuk mendapatkan Surat Bebas Perpustakaan resmi.')) ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>

    <!-- ======================================================== -->
    <!-- LEMBAR RESMI SURAT BEBAS PERPUSTAKAAN (READY FOR PRINT)   -->
    <!-- ======================================================== -->
    <?php if ($student_info && $is_cleared): ?>
        <div id="certificateSheet" class="rounded-3xl border border-white/10 bg-white p-8 sm:p-12 text-slate-900 shadow-2xl max-w-4xl mx-auto font-serif">
            
            <!-- KOP SURAT SEKOLAH -->
            <div class="flex items-center gap-4 border-b-4 border-double border-slate-900 pb-4 mb-6">
                <?php 
                    $clean_clr_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                    $clr_logo_exists = !empty($clean_clr_logo) && (strpos($clean_clr_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
                ?>
                <?php if ($clr_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_clr_logo) ?>" alt="<?= htmlspecialchars(__t('perpus.clearance.logo_alt', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-16 w-16 rounded-2xl bg-teal-700 text-white flex items-center justify-center text-2xl font-black shrink-0">
                        <i class="fa-solid fa-book-bookmark"></i>
                    </div>
                <?php endif; ?>
                <div class="flex-1 text-center pr-6">
                    <h2 class="text-xl sm:text-2xl font-bold uppercase tracking-wider text-slate-900"><?= htmlspecialchars($school_name) ?></h2>
                    <h3 class="text-sm font-semibold uppercase tracking-widest text-slate-700 mt-0.5"><?= htmlspecialchars(__t('perpus.clearance.unit', 'Unit Pelaksana Teknis (UPT) Perpustakaan Sekolah')) ?></h3>
                    <p class="text-xs text-slate-600 mt-1.5 font-sans leading-relaxed">
                        <?= htmlspecialchars($school_address) ?> • <?= htmlspecialchars(__t('perpus.clearance.phone', 'Telp:')) ?> <?= htmlspecialchars($school_phone) ?> • <?= htmlspecialchars(__t('perpus.clearance.email', 'Email:')) ?> <?= htmlspecialchars($school_email) ?>
                    </p>
                </div>
            </div>

            <!-- JUDUL SURAT -->
            <div class="text-center my-6">
                <h3 class="text-base sm:text-lg font-bold uppercase tracking-wider underline text-slate-900">
                    <?= htmlspecialchars(__t('perpus.clearance.letter_title', 'SURAT KETERANGAN BEBAS PERPUSTAKAAN')) ?>
                </h3>
                <p class="text-xs text-slate-600 font-sans mt-1"><?= htmlspecialchars(__t('perpus.clearance.letter_no', 'Nomor:')) ?> <?= $letter_no ?></p>
            </div>

            <!-- ISI PERNYATAAN -->
            <div class="space-y-4 text-xs sm:text-sm leading-relaxed text-slate-800 font-sans">
                <p>
                    <?= htmlspecialchars(__t('perpus.clearance.statement_pre', 'Yang bertanda tangan di bawah ini, Kepala Unit Perpustakaan')) ?> <strong><?= htmlspecialchars($school_name) ?></strong><?= htmlspecialchars(__t('perpus.clearance.statement_post', ', menerangkan dengan sesungguhnya bahwa peserta didik:')) ?>
                </p>

                <!-- TABEL DATA SISWA -->
                <div class="my-4 px-6 py-3 bg-slate-50 border border-slate-200 rounded-xl">
                    <table class="w-full text-xs sm:text-sm">
                        <tr>
                            <td class="py-1.5 w-40 text-slate-600 font-semibold"><?= htmlspecialchars(__t('perpus.clearance.full_name', 'Nama Lengkap')) ?></td>
                            <td class="py-1.5 w-4">:</td>
                            <td class="py-1.5 font-bold text-slate-900 uppercase"><?= htmlspecialchars($student_info['name']) ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 text-slate-600 font-semibold"><?= htmlspecialchars(__t('perpus.clearance.nisn_label', 'Nomor Induk Siswa Nasional (NISN)')) ?></td>
                            <td class="py-1.5">:</td>
                            <td class="py-1.5 font-mono font-bold text-slate-900"><?= htmlspecialchars($student_info['nisn'] ?: '-') ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 text-slate-600 font-semibold"><?= htmlspecialchars(__t('perpus.clearance.class_label', 'Kelas / Rombel')) ?></td>
                            <td class="py-1.5">:</td>
                            <td class="py-1.5 font-semibold text-slate-900"><?= htmlspecialchars($student_info['class_name'] ?: '-') ?></td>
                        </tr>
                        <tr>
                            <td class="py-1.5 text-slate-600 font-semibold"><?= htmlspecialchars(__t('perpus.clearance.academic_year', 'Tahun Pelajaran')) ?></td>
                            <td class="py-1.5">:</td>
                            <td class="py-1.5 text-slate-900"><?= htmlspecialchars($academic_year) ?></td>
                        </tr>
                    </table>
                </div>

                <p>
                    <?= htmlspecialchars(__t('perpus.clearance.verified', 'Telah diverifikasi secara elektronik melalui Sistem Informasi Perpustakaan Sekolah dan dinyatakan:')) ?>
                </p>

                <div class="p-4 my-3 text-center border-2 border-emerald-600 bg-emerald-50 rounded-2xl">
                    <span class="text-sm sm:text-base font-black tracking-wide text-emerald-800 uppercase">
                        ✓ <?= htmlspecialchars(__t('perpus.clearance.no_dues', 'TIDAK MEMILIKI TANGGUNGAN PINJAMAN BUKU MAUPUN DENDA')) ?>
                    </span>
                    <p class="text-[11px] text-emerald-700 mt-0.5"><?= htmlspecialchars(__t('perpus.clearance.no_dues_desc', 'Seluruh kewajiban literasi dan koleksi fisik perpustakaan telah diselesaikan dengan baik.')) ?></p>
                </div>

                <p>
                    <?= htmlspecialchars(__t('perpus.clearance.purpose', 'Surat keterangan ini diberikan sebagai syarat administratif kelulusan, pengambilan ijazah, atau mutasi sekolah.')) ?>
                </p>
            </div>

            <!-- TANDA TANGAN RESMI & TTE VERIFIKASI -->
            <div class="mt-8 pt-4 flex flex-col sm:flex-row justify-between items-end gap-6 font-sans text-xs">
                <div class="max-w-xs text-[11px] text-slate-500 border-l-2 border-teal-500 pl-3">
                    <p class="font-semibold text-slate-700"><?= htmlspecialchars(__t('perpus.clearance.validity_note_title', 'Catatan Keabsahan:')) ?></p>
                    <p><?= htmlspecialchars(__t('perpus.clearance.validity_note', 'Dokumen ini diterbitkan secara otomatis oleh Sistem Informasi Perpustakaan dan diakui sah oleh manajemen sekolah sebagai bukti pemenuhan bebas pinjaman.')) ?></p>
                </div>

                <div>
                    <?= renderOfficialSignatureHtml($pdo, 'library_head', [
                        'doc_type' => 'BEBAS_PUSTAKA',
                        'doc_num' => $letter_no,
                        'doc_title' => __t('perpus.clearance.letter_title', 'SURAT KETERANGAN BEBAS PERPUSTAKAAN'),
                        'student_name' => $student_info['name'] ?? ''
                    ]) ?>
                </div>
            </div>

        </div>
    <?php endif; ?>

</div>

<?php include __DIR__ . "/../includes/footer.php"; ?>
