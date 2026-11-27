<?php
session_start();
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

// Format Penomoran Surat Resmi Berdasarkan Kode Klasifikasi Arsip (20 Format Standar)
$type_codes = [
    // 1. Administrasi Kesiswaan & Akademik
    'Surat Keterangan Aktif Siswa'               => '421.3/KET-AKTIF',
    'Surat Keterangan Berkelakuan Baik (SKBB)'   => '421.3/SKBB',
    'Surat Keterangan Lulus (SKL) Sementara'     => '421.3/SKL',
    'Surat Keterangan Ranking Paralel & Prestasi Siswa' => '421.3/KET-RANKING',
    'Surat Keterangan Bebas Tanggungan Sekolah' => '421.3/BEBAS-SEKOLAH',
    'Surat Keterangan Pindah / Mutasi Siswa'     => '422.1/MUTASI',
    'Surat Rekomendasi Usulan Bantuan PIP / KIP' => '421.4/REK-PIP',
    'Surat Rekomendasi Beasiswa / Prestasi'      => '421.4/REK',
    'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)' => '421.3/SKPI',

    // 2. Presensi & Kedisiplinan Siswa
    'Surat Izin Dispensasi Acara / Kegiatan'     => '421.3/DISP',
    'Surat Izin Sakit Siswa'                     => '421.3/IZIN-SAKIT',
    'Surat Undangan / Panggilan Orang Tua Murid' => '005/UND-ORTU',

    // 3. Kepegawaian GTK (Guru & Tenaga Kependidikan)
    'Surat Keterangan Aktif Mengajar Guru'       => '800/KET-MENGAJAR',
    'Surat Keterangan Izin / Cuti Pegawai'       => '800/CUTI-GTK',
    'Surat Perintah Tugas (SPT) Guru / Pegawai' => '800/SPT-GTK',
    'Surat Keputusan (SK) Kepala Sekolah'       => '800/SK-KS',

    // 4. Hubungan Masyarakat & Kedinasan Luar
    'Surat Edaran Resmi Sekolah'                 => '005/EDARAN',
    'Surat Permohonan Kerjasama / Kunjungan Luar' => '005/PERMOHONAN',

    // 5. Berita Acara & Legalitas (BAST & BAP)
    'Berita Acara Serah Terima (BAST) Ijazah / Dokumen' => '421.3/BAST-IJAZAH',
    'Berita Acara Pelaksanaan Asesmen / Ujian (BAP)' => '421.3/BAP-UJIAN',
];
$prefix = $type_codes[$req['request_type']] ?? '421.3/SRT';

$romans = [1=>'I', 2=>'II', 3=>'III', 4=>'IV', 5=>'V', 6=>'VI', 7=>'VII', 8=>'VIII', 9=>'IX', 10=>'X', 11=>'XI', 12=>'XII'];
$created_time = strtotime($req['created_at']);
$month_num = (int) date('n', $created_time);
$roman_month = $romans[$month_num] ?? date('m', $created_time);
$year = date('Y', $created_time);
$default_letter_number = $prefix . "/" . sprintf('%03d', $req['id']) . "/SMA-BBN/" . $roman_month . "/" . $year;
$letter_number = !empty($req['letter_number']) ? $req['letter_number'] : $default_letter_number;

$page_title = "Surat Resmi - " . htmlspecialchars($req['request_type']);

// Nama hari dalam Bahasa Indonesia
$hari_indo = [
    'Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
    'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'
];
$target_time = !empty($req['target_date']) ? strtotime($req['target_date']) : time();
$nama_hari = $hari_indo[date('l', $target_time)] ?? date('l', $target_time);

// Nama bulan dalam Bahasa Indonesia
$bulan_indo = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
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
<html lang="id">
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
            <i class="fa-solid fa-arrow-left"></i> Kembali ke Layanan Surat
        </a>
        <div class="flex items-center gap-2">
            <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition inline-flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-print"></i> Cetak / Simpan PDF
            </button>
        </div>
    </div>

    <!-- LEMBAR SURAT RESMI DINAS SEKOLAH -->
    <div class="print-paper w-full max-w-3xl rounded-3xl border border-white/15 bg-white text-slate-900 p-8 sm:p-14 shadow-2xl">
        
        <!-- KOP SURAT DINAS PEMERINTAH / LEMBAGA PENDIDIKAN -->
        <div class="relative pb-4 mb-6 border-b-4 border-slate-900" style="border-bottom-style: double;">
            <div class="flex items-center justify-center gap-5">
                <?php if (!empty($school_info['school_logo']) && (strpos($school_info['school_logo'], 'uploads/') !== false || strpos($school_info['school_logo'], 'http') !== false || file_exists(__DIR__ . '/../../' . $school_info['school_logo']))): ?>
                    <img src="<?= htmlspecialchars(resolveAssetUrl($school_info['school_logo'], '../../')) ?>" alt="Logo Sekolah" class="h-20 w-20 object-contain shrink-0">
                <?php else: ?>
                    <div class="h-20 w-20 flex items-center justify-center rounded-2xl border-2 border-slate-800 bg-slate-50 text-slate-800 shrink-0 shadow-sm">
                        <i class="fa-solid fa-graduation-cap text-3xl"></i>
                    </div>
                <?php endif; ?>
                <div class="text-center font-sans">
                    <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600">PEMERINTAH DAERAH PROVINSI / KABUPATEN</h3>
                    <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700">DINAS PENDIDIKAN DAN KEBUDAYAAN</h4>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
                        <?= htmlspecialchars($school_info['school_name']) ?>
                    </h1>
                    <p class="text-xs text-slate-600 mt-0.5">
                        <?= htmlspecialchars($school_info['school_address']) ?>
                    </p>
                    <p class="text-[11px] text-slate-500 font-mono mt-0.5">
                        Telp: <?= htmlspecialchars($school_info['school_phone']) ?> | Email: <?= htmlspecialchars($school_info['school_email']) ?>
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
                            <span class="text-slate-600">Nomor</span>
                            <span class="col-span-2 font-mono font-bold">: <?= $letter_number ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600">Lampiran</span>
                            <span class="col-span-2">: - (Nihil)</span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600">Perihal</span>
                            <span class="col-span-2 font-semibold text-slate-900">: <u>Undangan Pertemuan Orang Tua/Wali</u></span>
                        </div>
                    </div>
                    <div class="text-right">
                        <p>Jakarta, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                    </div>
                </div>

                <div class="pt-4">
                    <p>Kepada Yth.</p>
                    <p class="font-bold text-slate-900">Bapak / Ibu Orang Tua / Wali Murid dari:</p>
                    <p class="font-semibold text-slate-900 pl-4"><?= htmlspecialchars($req['applicant_name']) ?> (Kelas: <?= htmlspecialchars($req['class_name'] ?? 'Siswa') ?>)</p>
                    <p class="text-slate-600 pl-4"><?= htmlspecialchars($req['applicant_address'] ?: 'Di Tempat') ?></p>
                </div>
            </div>

            <div class="space-y-3.5 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Dengan hormat,
                </p>
                <p>
                    Sehubungan dengan program pembinaan peserta didik serta koordinasi perkembangan akademik dan tata tertib di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong>, bersama ini kami mengharapkan kehadiran Bapak/Ibu Orang Tua/Wali Murid pada:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium">Hari / Tanggal</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'], $bulan_indo) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium">Waktu</span>
                        <span class="col-span-3 font-semibold text-slate-900">: 09.00 WIB s.d Selesai</span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium">Tempat</span>
                        <span class="col-span-3 text-slate-900">: Ruang Bimbingan Konseling (BK) / Tata Usaha</span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600 font-medium">Agenda Pertemuan</span>
                        <span class="col-span-3 text-slate-900 font-semibold">: <?= htmlspecialchars($req['notes'] ?: 'Koordinasi Perkembangan Belajar dan Pembinaan Siswa') ?></span>
                    </div>
                </div>

                <p>
                    Mengingat pentingnya agenda tersebut demi kemajuan pendidikan putra/putri Bapak/Ibu, kami sangat mengharapkan kehadiran Bapak/Ibu tepat pada waktu yang telah ditentukan. Atas perhatian dan kerja sama yang baik, kami ucapkan terima kasih.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 2: SURAT KETERANGAN KELULUSAN (SKL) SEMENTARA -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Lulus') !== false || stripos($req['request_type'], 'SKL') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT KETERANGAN LULUS SEMENTARA
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong>, berdasarkan kriteria kelulusan peserta didik dan hasil Rapat Pleno Dewan Guru tentang Kelulusan Tahun Ajaran <strong><?= htmlspecialchars($school_info['academic_year']) ?></strong>, dengan ini menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '3171092837') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel Terakhir</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Kelas XII') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Alamat Tempat Tinggal</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <div class="my-6 py-4 px-6 text-center border-2 border-slate-900 bg-slate-50 rounded-2xl shadow-sm">
                    <span class="text-xs uppercase font-sans font-bold tracking-widest text-slate-600 block">Dinyatakan:</span>
                    <span class="text-3xl font-black font-sans tracking-widest text-emerald-700 uppercase mt-1 block">L U L U S</span>
                    <span class="text-[11px] font-sans text-slate-500 mt-1 block">Dari Satuan Pendidikan <?= htmlspecialchars($school_info['school_name']) ?></span>
                </div>

                <p>
                    Surat Keterangan Lulus (SKL) ini bersifat <strong>sementara</strong> dan berlaku sah sampai dengan diterbitkannya Ijazah asli fisik, serta dapat dipergunakan untuk keperluan: <em>"<?= htmlspecialchars($req['notes'] ?: 'Melanjutkan Pendidikan ke Perguruan Tinggi / Melamar Pekerjaan') ?>"</em>.
                </p>

                <p>
                    Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya bagi pihak-pihak yang berkepentingan.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 3: SURAT KETERANGAN BERKELAKUAN BAIK (SKBB) -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Berkelakuan Baik') !== false || stripos($req['request_type'], 'SKBB') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT KETERANGAN BERKELAKUAN BAIK
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Peserta Didik') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Alamat Tempat Tinggal</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    Berdasarkan buku catatan kedisiplinan sekolah dan data unit Bimbingan Konseling (BK), peserta didik tersebut di atas selama mengikuti proses pendidikan di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> memiliki dedikasi, integritas, dan budi pekerti yang <strong>BAIK</strong>, serta:
                </p>

                <ol class="list-decimal ml-8 space-y-1 font-sans text-xs text-slate-700">
                    <li>Tidak pernah terlibat dalam tindak pidana, kriminalitas, perkelahian, ataupun tawuran antarpelajar.</li>
                    <li>Bebas dan tidak pernah terlibat dalam penyalahgunaan Narkotika, Psikotropika, dan Zat Adiktif (NAPZA).</li>
                    <li>Tidak sedang menjalani pembinaan disiplin atau sanksi pelanggaran tata tertib sekolah tingkat berat.</li>
                </ol>

                <p>
                    Surat keterangan ini diterbitkan secara sah dan objektif untuk memenuhi kelengkapan persyaratan: <em>"<?= htmlspecialchars($req['notes'] ?: 'Melanjutkan Pendidikan ke Jenjang Berikutnya / Keperluan Kedinasan') ?>"</em>.
                </p>

                <p>
                    Demikian surat keterangan ini dibuat dengan sebenarnya agar dapat dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 4: SURAT KETERANGAN PINDAH / MUTASI SISWA -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Pindah') !== false || stripos($req['request_type'], 'Mutasi') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT KETERANGAN PINDAH SEKOLAH (MUTASI SISWA)
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong>, atas dasar permohonan tertulis dari Orang Tua / Wali Murid, dengan ini menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas Terakhir</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Siswa') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Alamat Orang Tua/Wali</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    Terhitung mulai tanggal <strong><?= tglIndo($req['target_date'], $bulan_indo) ?></strong>, telah resmi disetujui pindah/mutasi keluar dari <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> ke sekolah tujuan:
                </p>

                <div class="my-3 p-4 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-500 font-medium">Sekolah Tujuan Mutasi:</span>
                    <p class="text-sm font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: 'Sesuai permohonan kepindahan orang tua/wali murid') ?></p>
                </div>

                <p>
                    Siswa yang bersangkutan dinyatakan telah menyelesaikan seluruh kewajiban administrasi, tidak memiliki tanggungan peminjaman buku perpustakaan, dan telah melunasi kewajiban iuran/SPP sekolah.
                </p>

                <p>
                    Demikian surat keterangan pindah sekolah ini diberikan untuk dapat dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN PERINGKAT PARALEL & PRESTASI    -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Ranking') !== false || stripos($req['request_type'], 'Peringkat') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT KETERANGAN PERINGKAT PARALEL & PRESTASI SISWA
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> menerangkan bahwa peserta didik:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Peserta Didik') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Tahun Ajaran</span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['academic_year']) ?></span>
                    </div>
                </div>

                <p>
                    Berdasarkan hasil pengolahan data Kumpulan Nilai Siswa (Leger Nilai) dan Rapat Dewan Pendidik, yang bersangkutan selama menempuh pembelajaran di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> telah menunjukkan dedikasi belajar serta prestasi akademik yang unggul, dengan rincian capaian:
                </p>

                <div class="my-4 grid grid-cols-3 gap-3 font-sans text-center">
                    <div class="p-3.5 bg-blue-50/70 border border-blue-200 rounded-2xl">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-blue-700 block">Peringkat (Ranking)</span>
                        <span class="text-2xl font-black text-blue-900 mt-0.5 block">TERBAIK (1)</span>
                        <span class="text-[10px] text-blue-600 mt-0.5 block">Kategori Paralel Angkatan</span>
                    </div>
                    <div class="p-3.5 bg-emerald-50/70 border border-emerald-200 rounded-2xl">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-700 block">Rata-Rata Nilai</span>
                        <span class="text-2xl font-black text-emerald-900 mt-0.5 block">89.75</span>
                        <span class="text-[10px] text-emerald-600 mt-0.5 block">Skala Kumulatif 100</span>
                    </div>
                    <div class="p-3.5 bg-amber-50/70 border border-amber-200 rounded-2xl">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-amber-700 block">Predikat Prestasi</span>
                        <span class="text-2xl font-black text-amber-900 mt-0.5 block">SANGAT BAIK (A)</span>
                        <span class="text-[10px] text-amber-600 mt-0.5 block">Status Siswa Eligible</span>
                    </div>
                </div>

                <div class="my-3 p-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-500 font-semibold">Tujuan / Keperluan Penerbitan:</span>
                    <p class="text-sm font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: 'Persyaratan Pendaftaran Seleksi Nasional Berdasarkan Prestasi (SNBP) PTN / Pengajuan Beasiswa Unggulan') ?></p>
                </div>

                <p>
                    Demikian surat keterangan prestasi ini diterbitkan dengan sebenar-benarnya untuk dapat dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT REKOMENDASI USULAN BANTUAN PIP / KIP        -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'PIP') !== false || stripos($req['request_type'], 'KIP') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT REKOMENDASI USULAN PROGRAM INDONESIA PINTAR (PIP)
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Siswa</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Peserta Didik') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Alamat Tempat Tinggal</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    Berdasarkan verifikasi faktual Data Pokok Pendidikan (Dapodik) dan pertimbangan kondisi sosial ekonomi orang tua/wali murid, nama peserta didik tersebut di atas dengan ini <strong>DIUSULKAN / DIREKOMENDASIKAN</strong> sebagai penerima bantuan personal pembiayaan pendidikan:
                </p>

                <div class="my-4 p-4 text-center border-2 border-slate-900 bg-slate-50 rounded-2xl shadow-sm">
                    <span class="text-xs uppercase font-sans font-bold tracking-widest text-slate-600 block">Kategori Rekomendasi:</span>
                    <span class="text-2xl font-black font-sans tracking-wide text-blue-900 uppercase mt-0.5 block">PROGRAM INDONESIA PINTAR (PIP / KIP)</span>
                    <span class="text-[11px] font-sans text-slate-500 mt-1 block">Tahun Anggaran <?= htmlspecialchars($school_info['academic_year']) ?></span>
                </div>

                <div class="font-sans text-xs space-y-1 text-slate-700 bg-slate-50 p-3.5 rounded-xl border border-slate-200">
                    <span class="font-bold text-slate-900">Pertimbangan Kelayakan Sekolah:</span>
                    <ol class="list-decimal pl-5 space-y-0.5 mt-1">
                        <li>Peserta didik terdaftar aktif dan berdisiplin tinggi dalam mengikuti seluruh proses pembelajaran.</li>
                        <li>Keluarga peserta didik terkategori rentan miskin/kurang mampu dan layak mendapatkan intervensi bantuan sosial pendidikan.</li>
                        <li>Bantuan dibutuhkan guna menunjang kebutuhan operasional studi, seragam, dan perlengkapan sekolah.</li>
                    </ol>
                </div>

                <div class="my-3 p-3 bg-blue-50 border border-blue-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-600 font-semibold">Tujuan Surat:</span>
                    <p class="text-xs font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: 'Aktivasi Rekening Simpanan Pelajar (SimPel) di Bank Penyalur (BRI/BNI) / Usulan Kuota Bantuan PIP Kemendikbudristek') ?></p>
                </div>

                <p>
                    Demikian surat rekomendasi ini diterbitkan untuk dipergunakan sebagai kelengkapan administrasi aktivasi dan penyaluran bantuan Program Indonesia Pintar.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN PEMBETULAN DOKUMEN / RALAT (SKPI)-->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Pembetulan') !== false || stripos($req['request_type'], 'Ralat') !== false || stripos($req['request_type'], 'SKPI') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT KETERANGAN PEMBETULAN DATA DOKUMEN PENDIDIKAN
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong>, berdasarkan Peraturan Menteri Pendidikan, Kebudayaan, Riset, dan Teknologi tentang Tata Kelola Blanko Ijazah dan Pembetulan Kesalahan Tulis Dokumen Pendidikan, menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Siswa</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Lulusan</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Alumni / Peserta Didik') ?></span>
                    </div>
                </div>

                <p>
                    Terdapat kekeliruan administratif / kesalahan penulisan (saltik) pada dokumen resmi sekolah (Ijazah / Buku Rapor / Surat Tanda Tamat Belajar), sehingga perlu diadakan perbaikan ralat dengan rincian:
                </p>

                <!-- Tabel Ralat Dokumen -->
                <div class="my-4 border border-slate-300 rounded-xl overflow-hidden font-sans text-xs">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                                <th class="p-2.5 font-bold w-12 text-center">No</th>
                                <th class="p-2.5 font-bold w-40">Uraian / Komponen Data</th>
                                <th class="p-2.5 font-bold text-rose-700">Data Semula Tertulis (Keliru)</th>
                                <th class="p-2.5 font-bold text-emerald-700">Data Seharusnya (Perbaikan Benar)</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <tr>
                                <td class="p-2.5 text-center font-bold">1</td>
                                <td class="p-2.5 font-semibold text-slate-900">Nama Lengkap Siswa</td>
                                <td class="p-2.5 font-mono text-rose-800 line-through"><?= htmlspecialchars($req['applicant_name']) ?></td>
                                <td class="p-2.5 font-mono font-bold text-emerald-800"><?= htmlspecialchars($req['applicant_name']) ?></td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">2</td>
                                <td class="p-2.5 font-semibold text-slate-900">NISN / Identitas Induk</td>
                                <td class="p-2.5 font-mono text-rose-800 line-through"><?= htmlspecialchars($req['nisn'] ?: '0000000000') ?></td>
                                <td class="p-2.5 font-mono font-bold text-emerald-800"><?= htmlspecialchars($req['nisn'] ?: '3171092837') ?></td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">3</td>
                                <td class="p-2.5 font-semibold text-slate-900">Catatan Dokumen Rujukan</td>
                                <td colspan="2" class="p-2.5 text-slate-700 italic">
                                    Diselaraskan secara resmi dengan Akta Kelahiran dan Kartu Keluarga (KK) yang sah.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="my-3 p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-600 font-semibold">Rincian / Keterangan Pembetulan:</span>
                    <p class="text-xs font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: 'Pembetulan ejaan huruf nama dan validasi keabsahan data kesiswaan sesuai dokumen kependudukan resmi.') ?></p>
                </div>

                <p>
                    Surat Keterangan Pembetulan ini merupakan <strong>satu kesatuan yang sah dan tidak terpisahkan</strong> dari fisik dokumen ijazah/rapor asli serta mempunyai kekuatan hukum yang sama.
                </p>

                <p>
                    Demikian surat keterangan ralat ini diterbitkan untuk dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT 5: SURAT REKOMENDASI BEASISWA / PRESTASI -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Rekomendasi') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT REKOMENDASI SEKOLAH
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> dengan ini memberikan rekomendasi penuh kepada peserta didik:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Peserta Didik') ?></span>
                    </div>
                </div>

                <p>
                    Berdasarkan evaluasi capaian akademik, kedisiplinan, serta potensi pengembangan bakat dan minat yang bersangkutan selama belajar di sekolah kami, pihak sekolah memberikan rekomendasi untuk mengikuti / menerima:
                </p>

                <div class="my-3 p-4 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-500 font-medium">Tujuan / Program Rekomendasi:</span>
                    <p class="text-sm font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: 'Program Beasiswa Pendidikan / Partisipasi Kompetisi & Perlombaan') ?></p>
                </div>

                <p>
                    Pihak sekolah senantiasa mendukung sepenuhnya keikutsertaan siswa tersebut demi tercapainya prestasi yang optimal dan pengembangan diri berkelanjutan.
                </p>

                <p>
                    Demikian surat rekomendasi ini dibuat dengan penuh tanggung jawab untuk dapat dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT KHUSUS: SURAT PERINTAH TUGAS (SPT) GURU / PEGAWAI  -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'SPT') !== false || stripos($req['request_type'], 'Tugas') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT PERINTAH TUGAS (SPT)
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <div class="font-sans text-xs space-y-1 mb-2">
                    <p class="font-bold text-slate-700 uppercase">DASAR PENUGASAN:</p>
                    <ol class="list-decimal pl-5 space-y-0.5 text-slate-600">
                        <li>Undang-Undang Republik Indonesia Nomor 14 Tahun 2005 tentang Guru dan Dosen.</li>
                        <li>Peraturan Pemerintah Nomor 19 Tahun 2017 tentang Perubahan atas PP No. 74 Tahun 2008 tentang Guru.</li>
                        <li>Program Kerja dan Rencana Kegiatan Anggaran Sekolah (RKAS) <?= htmlspecialchars($school_info['school_name']) ?> Tahun Ajaran <?= htmlspecialchars($school_info['academic_year']) ?>.</li>
                    </ol>
                </div>

                <div class="text-center font-bold text-slate-900 py-1 font-sans tracking-wider border-y border-dashed border-slate-300">
                    MEMERINTAHKAN:
                </div>

                <div class="space-y-2">
                    <p class="font-sans text-xs font-bold text-slate-700">Kepada Pegawai / Pendidik:</p>
                    <div class="my-2 ml-4 space-y-1.5 font-sans text-xs bg-slate-50 p-3.5 rounded-xl border border-slate-200">
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Nama Lengkap</span>
                            <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">NIP / NUPTK / ID</span>
                            <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'GTK-'.sprintf('%04d', $req['user_id'])) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Jabatan / Peran</span>
                            <span class="col-span-3 text-slate-900">: <?= $req['applicant_role'] === 'guru' ? 'Guru / Tenaga Pendidik' : ($req['applicant_role'] === 'staf' ? 'Tenaga Kependidikan / Tata Usaha' : 'Peserta Didik Terpilih') ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Unit Kerja</span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                        </div>
                    </div>
                </div>

                <div class="space-y-2">
                    <p class="font-sans text-xs font-bold text-slate-700">Untuk Melaksanakan Tugas:</p>
                    <div class="my-2 ml-4 space-y-2 font-sans text-xs">
                        <div class="p-3 bg-blue-50/60 rounded-xl border border-blue-200/80">
                            <span class="text-slate-500 font-semibold">Rincian / Uraian Tugas:</span>
                            <p class="text-sm font-bold text-slate-900 mt-1"><?= htmlspecialchars($req['notes'] ?: 'Melaksanakan tugas kedinasan / pembinaan kompetensi / koordinasi kurikulum / kepengawasan kegiatan sekolah.') ?></p>
                        </div>
                        <div class="grid grid-cols-4 pt-1">
                            <span class="text-slate-600">Hari / Tanggal</span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Waktu / Jadwal</span>
                            <span class="col-span-3 text-slate-900">: 08.00 WIB s/d Selesai</span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Tempat Pelaksanaan</span>
                            <span class="col-span-3 text-slate-900">: Lokasi / Lembaga Penyelenggara Terkait</span>
                        </div>
                    </div>
                </div>

                <p>
                    Demikian Surat Perintah Tugas ini diterbitkan untuk dilaksanakan dengan sebaik-baiknya dan penuh rasa tanggung jawab. Setelah melaksanakan tugas, yang bersangkutan diwajibkan menyerahkan laporan hasil pelaksanaan tugas tertulis kepada Kepala Sekolah.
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
                    SURAT KETERANGAN BEBAS TANGGUNGAN SEKOLAH
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> menerangkan bahwa peserta didik:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '3171092837') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel Terakhir</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Kelas XII') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Alamat Tempat Tinggal</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                </div>

                <p>
                    Telah menyelesaikan seluruh kewajiban administrasi, akademik, dan tata tertib sekolah dengan verifikasi data lintas divisi sebagai berikut:
                </p>

                <!-- Tabel Verifikasi 3-in-1 Clearance -->
                <div class="my-4 border border-slate-300 rounded-xl overflow-hidden font-sans text-xs">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                                <th class="p-2.5 font-bold w-12 text-center">No</th>
                                <th class="p-2.5 font-bold">Divisi / Aspek Pemeriksaan</th>
                                <th class="p-2.5 font-bold">Rincian Status</th>
                                <th class="p-2.5 font-bold text-center w-28">Status Verifikasi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <tr>
                                <td class="p-2.5 text-center font-bold">1</td>
                                <td class="p-2.5 font-semibold text-slate-900">Perpustakaan & Pustaka Digital</td>
                                <td class="p-2.5 text-slate-600">Telah mengembalikan seluruh buku pinjaman dan tidak memiliki denda keterlambatan buku fisik maupun digital.</td>
                                <td class="p-2.5 text-center">
                                    <span class="inline-block px-2 py-0.5 rounded font-bold text-[11px] <?= $clearance_check['library']['status'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-rose-100 text-rose-800 border border-rose-300' ?>">
                                        <?= $clearance_check['library']['status'] ? 'BEBAS PUSTAKA' : 'TERTUNGGAK' ?>
                                    </span>
                                </td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">2</td>
                                <td class="p-2.5 font-semibold text-slate-900">Administrasi Keuangan & SPP</td>
                                <td class="p-2.5 text-slate-600">Telah menyelesaikan pembayaran SPP bulanan, uang kegiatan, dan sumbangan fasilitas sekolah.</td>
                                <td class="p-2.5 text-center">
                                    <span class="inline-block px-2 py-0.5 rounded font-bold text-[11px] <?= $clearance_check['finance']['status'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-rose-100 text-rose-800 border border-rose-300' ?>">
                                        <?= $clearance_check['finance']['status'] ? 'LUNAS (NIHIL)' : 'TERTUNGGAK' ?>
                                    </span>
                                </td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-center font-bold">3</td>
                                <td class="p-2.5 font-semibold text-slate-900">Bimbingan Konseling & Tata Tertib</td>
                                <td class="p-2.5 text-slate-600">Bebas dari sanksi pelanggaran tata tertib dan memiliki rekam jejak perilaku disiplin baik.</td>
                                <td class="p-2.5 text-center">
                                    <span class="inline-block px-2 py-0.5 rounded font-bold text-[11px] <?= $clearance_check['counseling']['status'] ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-amber-100 text-amber-800 border border-amber-300' ?>">
                                        <?= $clearance_check['counseling']['status'] ? 'MEMENUHI SYARAT' : 'PERLU TINDAK LANJUT' ?>
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="my-4 py-3 px-4 text-center border-2 border-slate-900 bg-slate-50 rounded-xl">
                    <span class="text-xs uppercase font-sans font-bold tracking-wider text-slate-700 block">Menetapkan Bahwa Siswa:</span>
                    <span class="text-xl font-black font-sans tracking-wide text-slate-950 uppercase mt-0.5 block">DIBEBASKAN DARI SEGALA TANGGUNGAN SEKOLAH</span>
                </div>

                <p>
                    Surat keterangan ini diterbitkan secara sah untuk dipergunakan sebagai kelengkapan pengambilan Ijazah, Surat Keterangan Lulus (SKL), atau persyaratan administrasi mutasi pindah sekolah.
                </p>

                <p>
                    Demikian surat keterangan ini dibuat dengan sebenarnya untuk dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN AKTIF MENGAJAR (BEBAN KERJA GURU)-->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Mengajar') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT KETERANGAN AKTIF MENGAJAR
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Pendidik</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NIP / NUPTK / ID</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'GTK-'.sprintf('%04d', $req['user_id'])) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Jabatan Guru</span>
                        <span class="col-span-3 text-slate-900">: Guru Mata Pelajaran / Tenaga Pendidik</span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Satuan Pendidikan</span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                    </div>
                </div>

                <p>
                    Adalah benar yang bersangkutan tercatat aktif melaksanakan kegiatan pembelajaran tatap muka di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> pada Tahun Ajaran <strong><?= htmlspecialchars($school_info['academic_year']) ?></strong> dengan rincian beban tugas sebagai berikut:
                </p>

                <div class="my-4 grid grid-cols-3 gap-3 font-sans text-center text-xs">
                    <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl">
                        <span class="text-slate-600 font-semibold block">Beban Mengajar Tatap Muka</span>
                        <span class="text-xl font-black text-blue-900 mt-1 block">24 s.d. 30 JTM</span>
                        <span class="text-[10px] text-blue-600 block">Jam Pelajaran / Minggu</span>
                    </div>
                    <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-xl">
                        <span class="text-slate-600 font-semibold block">Standar Beban Kerja</span>
                        <span class="text-xl font-black text-emerald-900 mt-1 block">MEMENUHI</span>
                        <span class="text-[10px] text-emerald-600 block">Sesuai Permendikbud</span>
                    </div>
                    <div class="p-3 bg-indigo-50 border border-indigo-200 rounded-xl">
                        <span class="text-slate-600 font-semibold block">Tugas Tambahan</span>
                        <span class="text-xl font-black text-indigo-900 mt-1 block">AKTIF</span>
                        <span class="text-[10px] text-indigo-600 block">Wali Kelas / Ekstrakurikuler</span>
                    </div>
                </div>

                <div class="my-3 p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-sans">
                    <span class="text-slate-600 font-semibold">Tujuan Surat / Keterangan Penugasan:</span>
                    <p class="text-xs font-bold text-slate-900 mt-0.5"><?= htmlspecialchars($req['notes'] ?: 'Pemberkasan Tunjangan Profesi Guru (TPG) / Sertifikasi Pendidik / Validasi Info GTK Kemendikbudristek') ?></p>
                </div>

                <p>
                    Yang bersangkutan senantiasa menunjukkan integritas, profesionalisme, serta dedikasi yang tinggi dalam menjalankan amanah pendidikan.
                </p>

                <p>
                    Demikian surat keterangan aktif mengajar ini dibuat untuk dipergunakan sebagaimana mestinya.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KETERANGAN IZIN / CUTI PEGAWAI (GTK)        -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Cuti') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    SURAT IZIN CUTI PEGAWAI / PENDIDIK
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Berdasarkan surat permohonan cuti tertanggal yang diajukan oleh pegawai bersangkutan dan pertimbangan kelancaran kegiatan operasional sekolah, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> dengan ini memberikan izin cuti kepada:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NIP / ID Pegawai</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'PEG-'.sprintf('%04d', $req['user_id'])) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Jabatan / Peran</span>
                        <span class="col-span-3 text-slate-900">: <?= $req['applicant_role'] === 'guru' ? 'Guru / Tenaga Pendidik' : 'Tenaga Kependidikan / Tata Usaha' ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Unit Kerja</span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($school_info['school_name']) ?></span>
                    </div>
                </div>

                <div class="my-4 space-y-2 font-sans text-xs">
                    <p class="font-bold text-slate-900 uppercase tracking-wide">Ketentuan Pelaksanaan Cuti:</p>
                    <div class="p-3.5 bg-amber-50/70 border border-amber-200 rounded-xl space-y-1 text-slate-800">
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Mulai Tanggal</span>
                            <span class="col-span-3 font-bold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></span>
                        </div>
                        <div class="grid grid-cols-4">
                            <span class="text-slate-600">Alasan Cuti</span>
                            <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($req['notes'] ?: 'Cuti Resmi Kedinasan (Cuti Tahunan / Bersalin / Keperluan Keluarga / Sakit)') ?></span>
                        </div>
                    </div>
                </div>

                <p>
                    Selama menjalankan masa cuti, tugas kedinasan dan pembelajaran tatap muka didelegasikan kepada guru piket / rekan sejawat yang ditunjuk. Setelah masa cuti selesai, yang bersangkutan wajib kembali aktif bertugas sebagaimana mestinya.
                </p>

                <p>
                    Demikian surat izin cuti ini diterbitkan untuk dipergunakan dengan penuh tanggung jawab.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: SURAT KEPUTUSAN (SK) KEPALA SEKOLAH               -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'Keputusan') !== false || stripos($req['request_type'], 'SK Kepala') !== false || stripos($req['request_type'], 'SK-KS') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-sm font-bold uppercase tracking-widest text-slate-700 font-sans">
                    KEPUTUSAN KEPALA <?= strtoupper(htmlspecialchars($school_info['school_name'])) ?>
                </h2>
                <p class="text-xs font-mono text-slate-700 mt-0.5">NOMOR: <?= $letter_number ?></p>
                <div class="mt-3 pt-2 border-t border-slate-300">
                    <span class="text-[11px] font-sans font-bold uppercase tracking-wider text-slate-600 block">TENTANG:</span>
                    <h3 class="text-sm font-black uppercase text-slate-950 font-sans mt-0.5">
                        <?= htmlspecialchars($req['notes'] ?: 'PENETAPAN PENUGASAN DAN PEMBAGIAN BEBAN TUGAS PEGAWAI / PANITIA KEGIATAN SEKOLAH TAHUN AJARAN ' . $school_info['academic_year']) ?>
                    </h3>
                </div>
            </div>

            <div class="space-y-3.5 text-xs font-sans leading-relaxed text-slate-800 text-justify">
                <div class="grid grid-cols-6 gap-2">
                    <span class="font-bold text-slate-900">Menimbang</span>
                    <div class="col-span-5 space-y-1">
                        <p>a. bahwa demi kelancaran kegiatan operasional, peningkatan mutu pendidikan, dan tertib administrasi di <?= htmlspecialchars($school_info['school_name']) ?>;</p>
                        <p>b. bahwa nama pendidik/pegawai yang tercantum dalam keputusan ini dipandang cakap, berdedikasi, dan memenuhi syarat untuk melaksanakan tugas yang diamanahkan;</p>
                    </div>
                </div>

                <div class="grid grid-cols-6 gap-2">
                    <span class="font-bold text-slate-900">Mengingat</span>
                    <div class="col-span-5 space-y-0.5">
                        <p>1. Undang-Undang RI Nomor 20 Tahun 2003 tentang Sistem Pendidikan Nasional.</p>
                        <p>2. Undang-Undang RI Nomor 14 Tahun 2005 tentang Guru dan Dosen.</p>
                        <p>3. Rencana Kerja dan Anggaran Sekolah (RKAS) <?= htmlspecialchars($school_info['school_name']) ?> Tahun Ajaran <?= htmlspecialchars($school_info['academic_year']) ?>.</p>
                    </div>
                </div>

                <div class="text-center font-bold text-slate-900 py-1 tracking-widest border-y border-slate-300">
                    MEMUTUSKAN:
                </div>

                <div class="space-y-1.5">
                    <div class="grid grid-cols-6 gap-2">
                        <span class="font-bold text-slate-900">MENETAPKAN</span>
                        <div class="col-span-5">
                            <strong>KESATU:</strong> Mengangkat dan menugaskan Saudara/i <strong><?= htmlspecialchars($req['applicant_name']) ?></strong> (NIP/ID: <?= htmlspecialchars($req['nisn'] ?: 'GTK-'.sprintf('%04d', $req['user_id'])) ?>) untuk melaksanakan tugas kedinasan sebagaimana tercantum dalam amanah keputusan ini.
                        </div>
                    </div>
                    <div class="grid grid-cols-6 gap-2">
                        <span class="font-bold text-slate-900"></span>
                        <div class="col-span-5">
                            <strong>KEDUA:</strong> Masing-masing yang bersangkutan bertanggung jawab secara teknis dan administratif kepada Kepala Sekolah atas pelaksanaan amanah penugasan.
                        </div>
                    </div>
                    <div class="grid grid-cols-6 gap-2">
                        <span class="font-bold text-slate-900"></span>
                        <div class="col-span-5">
                            <strong>KETIGA:</strong> Segala biaya yang timbul akibat pelaksanaan keputusan ini dibebankan pada anggaran operasional sekolah yang sah. Keputusan ini mulai berlaku sejak tanggal ditetapkan.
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
                            <span class="text-slate-600">Nomor</span>
                            <span class="col-span-2 font-mono font-bold">: <?= $letter_number ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600">Lampiran</span>
                            <span class="col-span-2">: -</span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600">Perihal</span>
                            <span class="col-span-2 font-semibold text-slate-900">: <u>SURAT EDARAN RESMI SEKOLAH</u></span>
                        </div>
                    </div>
                    <div class="text-right">
                        <p>Jakarta, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                    </div>
                </div>

                <div class="pt-4">
                    <p>Kepada Yth.</p>
                    <p class="font-bold text-slate-900">Bapak / Ibu Orang Tua / Wali Murid & Seluruh Warga Satuan Pendidikan</p>
                    <p class="font-semibold text-slate-700 pl-4"><?= htmlspecialchars($school_info['school_name']) ?></p>
                    <p class="text-slate-600 pl-4">Di Tempat</p>
                </div>
            </div>

            <div class="space-y-3.5 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Dengan hormat,
                </p>
                <p>
                    Dalam rangka optimalisasi penyelenggaraan kegiatan belajar mengajar serta agenda kalender pendidikan di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong>, bersama ini pihak sekolah menyampaikan edaran resmi:
                </p>

                <div class="my-4 p-4 font-sans text-xs bg-slate-50 border border-slate-200 rounded-xl leading-relaxed text-slate-800">
                    <span class="font-bold text-slate-900 block mb-1.5 uppercase tracking-wide">Pemberitahuan & Ketetapan:</span>
                    <?= nl2br(htmlspecialchars($req['notes'] ?: "1. Kegiatan Belajar Mengajar (KBM) dan presensi kehadiran dilaksanakan secara penuh sesuai jadwal resmi sekolah.\n2. Seluruh peserta didik wajib mematuhi ketentuan tata tertib dan berpakaian seragam lengkap.\n3. Informasi lebih lanjut dan layanan administrasi terpadu dapat diakses melalui portal resmi sekolah.")) ?>
                </div>

                <p>
                    Demikian surat edaran ini disampaikan. Atas perhatian, dukungan, dan kerja sama yang baik dari Bapak/Ibu sekalian, kami haturkan terima kasih.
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
                            <span class="text-slate-600">Nomor</span>
                            <span class="col-span-2 font-mono font-bold">: <?= $letter_number ?></span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600">Lampiran</span>
                            <span class="col-span-2">: 1 (Satu) Berkas Proposal</span>
                        </div>
                        <div class="grid grid-cols-3 w-72">
                            <span class="text-slate-600">Perihal</span>
                            <span class="col-span-2 font-semibold text-slate-900">: <u>Permohonan Kunjungan / Kerjasama</u></span>
                        </div>
                    </div>
                    <div class="text-right">
                        <p>Jakarta, <?= tglIndo($req['created_at'], $bulan_indo) ?></p>
                    </div>
                </div>

                <div class="pt-4">
                    <p>Kepada Yth.</p>
                    <p class="font-bold text-slate-900">Pimpinan Instansi / Lembaga Mitra / Dunia Industri:</p>
                    <p class="font-semibold text-slate-900 pl-4"><?= htmlspecialchars($req['applicant_name']) ?></p>
                    <p class="text-slate-600 pl-4">Di Tempat</p>
                </div>
            </div>

            <div class="space-y-3.5 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Dengan hormat,
                </p>
                <p>
                    Dalam rangka perluasan wawasan vokasi, kompetensi praktis peserta didik, serta penguatan sinergi kemitraan antara satuan pendidikan dengan dunia industri dan instansi terkait, kami bermaksud mengajukan permohonan kunjungan observasi / kemitraan kedinasan pada:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Hari / Tanggal</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= $nama_hari ?>, <?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Agenda / Tujuan</span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($req['notes'] ?: 'Kunjungan Observasi Edukatif / Kemitraan Program Kerja Lapangan (PKL)') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Peserta Rombongan</span>
                        <span class="col-span-3 text-slate-900">: Peserta Didik Terpilih & Guru Pendamping <?= htmlspecialchars($school_info['school_name']) ?></span>
                    </div>
                </div>

                <p>
                    Besar harapan kami Bapak/Ibu pimpinan berkenan memberikan izin, arahan, dan kesempatan kepada peserta didik kami untuk melaksanakan kegiatan tersebut. Atas perhatian dan kesediaan kerjasama yang baik, kami ucapkan terima kasih.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: BERITA ACARA SERAH TERIMA (BAST) IJAZAH / DOKUMEN -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'BAST') !== false || stripos($req['request_type'], 'Serah Terima') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    BERITA ACARA SERAH TERIMA (BAST) IJAZAH & DOKUMEN ASLI
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Pada hari ini, <strong><?= $nama_hari ?></strong> tanggal <strong><?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></strong>, bertempat di Ruang Layanan Tata Usaha <strong><?= htmlspecialchars($school_info['school_name']) ?></strong>, kami yang bertanda tangan di bawah ini:
                </p>

                <div class="my-3 space-y-2 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="space-y-1">
                        <span class="font-bold text-slate-900 block">I. PIHAK PERTAMA (Yang Menyerahkan):</span>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600">Nama / Petugas</span>
                            <span class="col-span-3 font-semibold text-slate-900">: Petugas Layanan Tata Usaha <?= htmlspecialchars($school_info['school_name']) ?></span>
                        </div>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600">Jabatan</span>
                            <span class="col-span-3 text-slate-900">: Pengelola Arsip dan Layanan Dokumen Kesiswaan</span>
                        </div>
                    </div>

                    <div class="space-y-1 pt-2 border-t border-slate-200">
                        <span class="font-bold text-slate-900 block">II. PIHAK KEDUA (Yang Menerima):</span>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600">Nama Lengkap</span>
                            <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                        </div>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600">NISN / Identitas</span>
                            <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: '-') ?></span>
                        </div>
                        <div class="grid grid-cols-4 pl-4">
                            <span class="text-slate-600">Status Penerima</span>
                            <span class="col-span-3 text-slate-900">: Peserta Didik / Orang Tua / Wali Murid Yang Sah</span>
                        </div>
                    </div>
                </div>

                <div class="font-sans text-xs space-y-1.5 text-slate-700 bg-blue-50/60 p-3.5 rounded-xl border border-blue-200">
                    <span class="font-bold text-slate-900 block">Klausul Serah Terima Dokumen:</span>
                    <ol class="list-decimal pl-5 space-y-1 text-slate-800">
                        <li>PIHAK PERTAMA telah menyerahkan secara fisik dan langsung kepada PIHAK KEDUA berupa: <strong><?= htmlspecialchars($req['notes'] ?: 'Ijazah Asli, Transkrip Nilai / Rapor Hasil Belajar, dan Surat Keterangan Lulus (SKL)') ?></strong>.</li>
                        <li>PIHAK KEDUA telah memeriksa kelengkapan fisik, foto, sidik tiga jari, dan ejaan identitas, serta menyatakan menerima dokumen dalam keadaan baik, lengkap, dan sah.</li>
                        <li>Penyerahan dokumen ini dilakukan secara resmi dan <strong>bebas dari segala bentuk pungutan biaya apapun</strong>.</li>
                    </ol>
                </div>

                <p>
                    Demikian Berita Acara Serah Terima (BAST) ini dibuat dalam rangkap yang memiliki kekuatan pembuktian yang sama bagi kedua belah pihak.
                </p>
            </div>

        <!-- ========================================================= -->
        <!-- FORMAT: BERITA ACARA PELAKSANAAN ASESMEN / UJIAN (BAP)    -->
        <!-- ========================================================= -->
        <?php elseif (stripos($req['request_type'], 'BAP') !== false || stripos($req['request_type'], 'Pelaksanaan') !== false || stripos($req['request_type'], 'Asesmen') !== false): ?>

            <div class="text-center my-6">
                <h2 class="text-lg font-bold uppercase tracking-wider underline decoration-2 text-slate-900 font-sans">
                    BERITA ACARA PELAKSANAAN ASESMEN / UJIAN RESMI
                </h2>
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Pada hari ini, <strong><?= $nama_hari ?></strong> tanggal <strong><?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></strong>, telah diselenggarakan Asesmen Resmi di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> dengan rincian teknis sebagai berikut:
                </p>

                <div class="my-3 space-y-1.5 font-sans text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Asesmen / Mata Uji</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['notes'] ?: 'Asesmen Sumatif / Ujian Sekolah Berstandar Komputer (CBT)') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Pengawas / Penanggung Jawab</span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Ruang / Laboratorium</span>
                        <span class="col-span-3 text-slate-900">: Laboratorium CBT / Ruang Ujian Utama</span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Waktu Pelaksanaan</span>
                        <span class="col-span-3 font-mono text-slate-900">: 08.00 WIB s/d Selesai</span>
                    </div>
                </div>

                <!-- Rekapitulasi Kehadiran Peserta -->
                <div class="my-4 border border-slate-300 rounded-xl overflow-hidden font-sans text-xs">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-100 text-slate-700 border-b border-slate-300">
                                <th class="p-2.5 font-bold">Rincian Kehadiran Peserta</th>
                                <th class="p-2.5 font-bold text-center w-24">Jumlah</th>
                                <th class="p-2.5 font-bold text-center w-36">Status Kelengkapan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <tr>
                                <td class="p-2.5 text-slate-900">Jumlah Peserta Terdaftar Dalam DNT</td>
                                <td class="p-2.5 font-mono font-bold text-center">36</td>
                                <td class="p-2.5 text-center text-slate-600">Sesuai Nominasi</td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-slate-900">Jumlah Peserta Hadir Mengikuti Ujian</td>
                                <td class="p-2.5 font-mono font-bold text-center text-emerald-700">36</td>
                                <td class="p-2.5 text-center text-emerald-700 font-semibold">Lengkap (100%)</td>
                            </tr>
                            <tr>
                                <td class="p-2.5 text-slate-900">Jumlah Peserta Tidak Hadir (Absen)</td>
                                <td class="p-2.5 font-mono font-bold text-center text-slate-500">0</td>
                                <td class="p-2.5 text-center text-slate-500">Nihil</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="font-sans text-xs bg-slate-50 p-3 rounded-xl border border-slate-200 text-slate-700">
                    <span class="font-bold text-slate-900 block mb-0.5">Catatan Khusus Jalannya Ujian:</span>
                    Kegiatan asesmen terlaksana secara tertib, kondusif, dan lancar sesuai dengan Prosedur Operasional Standar (POS). Segel naskah dan token digital dalam keadaan utuh tanpa indikasi kecurangan.
                </div>

                <p>
                    Demikian Berita Acara Pelaksanaan Asesmen ini dibuat dengan sebenar-benarnya untuk dipergunakan sebagai laporan resmi pertanggungjawaban panitia ujian.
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
                <p class="text-xs font-mono text-slate-600 mt-1">Nomor: <?= $letter_number ?></p>
            </div>

            <div class="space-y-4 text-sm leading-relaxed text-slate-800 text-justify">
                <p>
                    Yang bertanda tangan di bawah ini, Kepala Sekolah <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> menerangkan bahwa:
                </p>

                <div class="my-4 ml-6 space-y-1.5 font-sans text-xs">
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Nama Lengkap</span>
                        <span class="col-span-3 font-bold text-slate-900">: <?= htmlspecialchars($req['applicant_name']) ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">NISN / Nomor Induk</span>
                        <span class="col-span-3 font-mono text-slate-900">: <?= htmlspecialchars($req['nisn'] ?: 'Belum diisi') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Kelas / Rombel</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['class_name'] ?? 'Peserta Didik') ?></span>
                    </div>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Alamat Tempat Tinggal</span>
                        <span class="col-span-3 text-slate-900">: <?= htmlspecialchars($req['applicant_address'] ?: 'Jakarta, Indonesia') ?></span>
                    </div>
                    <?php if (!empty($req['target_date'])): ?>
                    <div class="grid grid-cols-4">
                        <span class="text-slate-600">Tanggal Keperluan</span>
                        <span class="col-span-3 font-semibold text-slate-900">: <?= tglIndo($req['target_date'], $bulan_indo) ?></span>
                    </div>
                    <?php endif; ?>
                </div>

                <p>
                    <?php if (stripos($req['request_type'], 'Aktif') !== false): ?>
                        Adalah benar peserta didik yang bersangkutan tercatat aktif mengikuti kegiatan pembelajaran di <strong><?= htmlspecialchars($school_info['school_name']) ?></strong> pada Tahun Ajaran <strong><?= htmlspecialchars($school_info['academic_year']) ?></strong> dan berkelakuan baik dalam mematuhi seluruh peraturan tata tertib sekolah.
                    <?php elseif (stripos($req['request_type'], 'Sakit') !== false || stripos($req['request_type'], 'Dispensasi') !== false): ?>
                        Diberikan izin / dispensasi tidak mengikuti kegiatan pembelajaran pada tanggal <strong><?= tglIndo($req['target_date'] ?: $req['created_at'], $bulan_indo) ?></strong> sehubungan dengan keperluan: <em>"<?= htmlspecialchars($req['notes'] ?: 'Izin / Sakit') ?>"</em>.
                    <?php else: ?>
                        Surat keterangan ini diterbitkan secara sah sesuai data pokok kesiswaan sekolah untuk keperluan: <em>"<?= htmlspecialchars($req['notes'] ?: 'Administrasi Pendidikan') ?>"</em>.
                    <?php endif; ?>
                </p>

                <?php if (stripos($req['request_type'], 'Aktif') !== false && !empty($req['notes'])): ?>
                    <p class="font-sans text-xs bg-slate-50 p-3 rounded-xl border border-slate-200">
                        <span class="text-slate-500 font-semibold">Tujuan Penerbitan:</span> <?= htmlspecialchars($req['notes']) ?>
                    </p>
                <?php endif; ?>

                <p>
                    Demikian surat keterangan ini dibuat dengan sebenarnya untuk dapat dipergunakan sebagaimana mestinya bagi pihak-pihak yang berkepentingan.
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
                $letter_hash = strtoupper(substr(md5($letter_number . $headmaster_nip . 'SEKOLAH_AUTH_TTE'), 0, 16));
                $base_verify_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $root_path . '/verify_document.php?doc_type=' . urlencode($doc_type_code) . '&doc_num=' . urlencode($letter_number) . '&student_name=' . urlencode($applicant_name) . '&hash=' . $letter_hash;
                ?>
                <a href="<?= htmlspecialchars($base_verify_url) ?>" target="_blank" title="Scan / Klik untuk Verifikasi Resmi">
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=95x95&margin=0&data=<?= urlencode($base_verify_url) ?>" 
                         alt="QR Verifikasi" class="w-20 h-20 border border-slate-300 p-0.5 rounded shadow-sm mb-1.5 bg-white">
                </a>
                <span class="font-mono text-[9px] text-blue-800 font-bold uppercase tracking-wider">VERIFIED-ELECTRONIC-DOCUMENT</span>
                <span class="text-[8px] text-slate-500 font-mono">DOKUMEN RESMI TATA USAHA</span>
                <span class="text-[7.5px] text-slate-400 font-mono">HASH: <?= $letter_hash ?></span>
                <?php if (!empty($req['previous_letter_number'])): ?>
                <span class="text-[7.5px] text-amber-700 font-mono font-medium">Eks Reg: <?= htmlspecialchars($req['previous_letter_number']) ?></span>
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
