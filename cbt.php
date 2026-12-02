<?php
/**
 * PORTAL STASIUN UJIAN CBT TERPADU (KIOSK CLIENT)
 * Standar Nasional ANBK Kemendikbudristek & CBT PPDB Sekolah Resmi
 * Antarmuka terisolasi bebas distraksi untuk Lab Komputer & Gawai Siswa.
 */
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';

$school_info = getSchoolSettings($pdo);
$error_msg = null;
$success_msg = null;
$active_tab = $_GET['tab'] ?? 'ppdb'; // 'ppdb' atau 'siswa'

if (function_exists('isDbConnected') && !isDbConnected()) {
    $error_msg = "Layanan Ujian CBT dinonaktifkan sementara karena koneksi database terputus.";
}

// -------------------------------------------------------------
// 1. PROSES LOGIN KLIEN CBT
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (function_exists('isDbConnected') && !isDbConnected()) {
        $error_msg = "Layanan Ujian CBT dinonaktifkan sementara karena koneksi database terputus.";
    } elseif (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $error_msg = "Sesi formulir keamanan telah berakhir. Silakan ulangi pengisian.";
    } elseif (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'cbt_login', 10, 900)) {
        $error_msg = "Terlalu banyak percobaan masuk CBT. Demi keamanan, silakan tunggu 15 menit sebelum mencoba kembali.";
    } else {
        $action = $_POST['action'];

        // =========================================================
        // A. LOGIN CALON SISWA BARU (PPDB)
        // =========================================================
        if ($action === 'login_ppdb') {
            $active_tab = 'ppdb';
            $reg_no = strtoupper(trim($_POST['registration_no'] ?? ''));
            $birth_date = trim($_POST['birth_date'] ?? '');
            $token_input = strtoupper(trim($_POST['token'] ?? ''));

            if (empty($reg_no) || empty($birth_date)) {
                $error_msg = "Nomor Registrasi PPDB dan Tanggal Lahir wajib diisi.";
            } else {
                // 1. Cari data pendaftar di ppdb_registrations
                $stmt_p = $pdo->prepare("SELECT * FROM ppdb_registrations WHERE registration_no = ? LIMIT 1");
                $stmt_p->execute([$reg_no]);
                $applicant = $stmt_p->fetch();

                if (!$applicant) {
                    $error_msg = "Nomor Registrasi '$reg_no' tidak terdaftar pada berkas PPDB sekolah.";
                } elseif ($applicant['birth_date'] !== $birth_date) {
                    $error_msg = "Tanggal lahir tidak cocok dengan data pendaftaran yang tertera di Kartu Peserta.";
                } elseif (!empty($applicant['cbt_score']) || ($applicant['cbt_status'] ?? '') === 'selesai') {
                    $error_msg = "Anda telah menyelesaikan sesi ujian seleksi PPDB (Skor: {$applicant['cbt_score']}). Lembar ujian tidak dapat diulang.";
                } else {
                    // 2. Ambil paket ujian CBT PPDB aktif
                    $stmt_ex = $pdo->prepare("SELECT * FROM exams WHERE is_ppdb = 1 AND status = 'aktif' ORDER BY id DESC LIMIT 1");
                    $stmt_ex->execute();
                    $ppdb_exam = $stmt_ex->fetch();

                    if (!$ppdb_exam) {
                        $error_msg = "Saat ini belum ada paket Ujian Seleksi PPDB yang sedang diaktifkan oleh Panitia.";
                    } else {
                        // 3. Verifikasi Token Ujian dari Pengawas Ruang (jika ujian mewajibkan token)
                        $token_valid = true;
                        if (!empty($ppdb_exam['token'])) {
                            // Cek token di exams atau exam_proctors
                            $stmt_tok = $pdo->prepare("
                                SELECT 1 FROM exams WHERE id = ? AND token = ?
                                UNION
                                SELECT 1 FROM exam_proctors WHERE exam_id = ? AND proctor_token = ?
                            ");
                            $stmt_tok->execute([$ppdb_exam['id'], $token_input, $ppdb_exam['id'], $token_input]);
                            if (!$stmt_tok->fetchColumn()) {
                                $token_valid = false;
                            }
                        }

                        if (!$token_valid) {
                            $error_msg = "Token ujian ruangan tidak valid atau belum dirilis oleh Pengawas. Silakan minta token aktif kepada pengawas lab.";
                        } else {
                            // Otentikasi Berhasil! Regenerasi ID sesi & mulai ujian
                            session_regenerate_id(true);
                            $_SESSION['ppdb_verified_reg'] = $applicant['registration_no'];
                            $_SESSION['cbt_kiosk_mode'] = true;
                            header("Location: ppdb/ppdb_cbt.php?reg=" . urlencode($applicant['registration_no']) . (!empty($applicant['qr_token']) ? "&token=" . urlencode($applicant['qr_token']) : ""));
                            exit;
                        }
                    }
                }
            }
        }

        // =========================================================
        // B. LOGIN SISWA SEKOLAH REGULER (PTS, PAS, STS, SAS)
        // =========================================================
        elseif ($action === 'login_student') {
            $active_tab = 'siswa';
            $identity = trim($_POST['identity'] ?? '');
            $password = trim($_POST['password'] ?? '');
            $token_input = strtoupper(trim($_POST['token'] ?? ''));

            if (empty($identity) || empty($password)) {
                $error_msg = "NISN / Akun Siswa dan Kata Sandi wajib diisi.";
            } else {
                // 1. Cari data siswa
                $stmt_u = $pdo->prepare("SELECT * FROM users WHERE (nisn = ? OR email = ? OR name = ?) AND role = 'siswa' LIMIT 1");
                $stmt_u->execute([$identity, $identity, $identity]);
                $student = $stmt_u->fetch();

                if (!$student || !password_verify($password, $student['password'])) {
                    $error_msg = "Identitas siswa atau kata sandi tidak cocok. Silakan periksa kembali Kartu Ujian Anda.";
                } elseif (in_array($student['status'] ?? 'aktif', ['dikeluarkan', 'skorsing', 'mutasi'], true)) {
                    $error_msg = "Akses Ditolak: Status akun siswa saat ini sedang dinonaktifkan (" . strtoupper((string)$student['status']) . ").";
                } else {
                    // 2. Cari Ujian Aktif berdasarkan Token Pengawas Ruang
                    if (empty($token_input)) {
                        $error_msg = "Token Ujian Ruangan wajib dimasukkan. Minta token rilis terkini kepada Pengawas Lab.";
                    } else {
                        $stmt_ex = $pdo->prepare("
                            SELECT e.*, ep.room_name 
                            FROM exams e
                            LEFT JOIN exam_proctors ep ON ep.exam_id = e.id
                            WHERE (e.token = ? OR ep.proctor_token = ?)
                              AND e.status = 'aktif'
                              AND (e.is_ppdb = 0 OR e.is_ppdb IS NULL)
                            ORDER BY e.id DESC
                            LIMIT 1
                        ");
                        $stmt_ex->execute([$token_input, $token_input]);
                        $exam = $stmt_ex->fetch();

                        if (!$exam) {
                            $error_msg = "Token '$token_input' tidak ditemukan atau ujian terkait belum diaktifkan oleh pengawas.";
                        } else {
                            // Cek batasan kelas (jika ujian dikhususkan untuk kelas tertentu)
                            $target_cls = (int)($exam['class_id'] ?? 0);
                            $student_cls = (int)($student['class_id'] ?? 0);

                            if ($target_cls > 0 && $student_cls !== $target_cls) {
                                $error_msg = "Ujian ini tidak dialokasikan untuk kelas Anda.";
                            } else {
                                // Login Sesi Kiosk CBT Siswa
                                session_regenerate_id(true);
                                $_SESSION['user_id'] = (int)$student['id'];
                                $_SESSION['user_role'] = 'siswa';
                                $_SESSION['user_name'] = $student['name'];
                                $_SESSION['cbt_kiosk_mode'] = true;

                                header("Location: dashboard/Modul-ujian/exam_take.php?id=" . $exam['id'] . "&kiosk=1");
                                exit;
                            }
                        }
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stasiun Ujian CBT Terpadu - <?= htmlspecialchars($school_info['school_name'] ?? 'Sekolah') ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&family=JetBrains+Mono:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .font-mono { font-family: 'JetBrains Mono', monospace; }
        /* Kiosk lock: Disable text selection and drag */
        * { -webkit-user-select: none; user-select: none; }
        input { -webkit-user-select: auto; user-select: auto; }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col justify-between selection:bg-indigo-600 selection:text-white antialiased">

    <!-- TOP HEADER: KIOSK STATION BRANDING & REALTIME STATUS -->
    <header class="border-b border-white/10 bg-slate-900/90 backdrop-blur-xl px-4 sm:px-8 py-3.5 flex items-center justify-between shadow-xl">
        <div class="flex items-center gap-3.5">
            <div class="flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-tr from-blue-600 to-indigo-600 text-white shadow-lg shadow-blue-500/25">
                <i class="fa-solid fa-desktop text-lg"></i>
            </div>
            <div>
                <div class="flex items-center gap-2">
                    <h1 class="text-sm sm:text-base font-black tracking-tight text-white uppercase">
                        <?= htmlspecialchars($school_info['school_name'] ?? 'SMK / SMA BINA BANGSA') ?>
                    </h1>
                    <span class="rounded-full bg-emerald-500/20 text-emerald-400 border border-emerald-500/30 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider hidden sm:inline-flex items-center gap-1">
                        <span class="flex h-1.5 w-1.5 rounded-full bg-emerald-400 animate-pulse"></span> CBT Kiosk Client
                    </span>
                </div>
                <p class="text-[11px] text-slate-400 font-mono">
                    Stasiun Pengerjaan Ujian Standar Nasional & Seleksi Masuk
                </p>
            </div>
        </div>

        <div class="flex items-center gap-3">
            <!-- Real-time Digital Clock -->
            <div class="rounded-2xl border border-white/10 bg-slate-950/60 px-3.5 py-1.5 font-mono text-xs text-slate-300 hidden sm:flex items-center gap-2 shadow-inner">
                <i class="fa-regular fa-clock text-blue-400"></i>
                <span id="liveClock" class="font-bold text-white tracking-wider">--:--:-- WIB</span>
            </div>

            <!-- Jaringan Status -->
            <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 text-xs font-bold text-emerald-300 flex items-center gap-1.5">
                <span class="flex h-2 w-2 rounded-full bg-emerald-400 animate-ping"></span>
                <span class="hidden md:inline">Terhubung Server</span>
            </div>
        </div>
    </header>

    <!-- MAIN LOGIN CONTAINER -->
    <main class="flex-1 flex items-center justify-center p-4 sm:p-6 lg:p-8">
        <div class="w-full max-w-xl space-y-6 my-auto">

            <!-- Banner Notifikasi Selesai / Status -->
            <?php if (isset($_GET['completed'])): ?>
                <div class="rounded-3xl border border-emerald-500/30 bg-gradient-to-r from-emerald-950/60 via-slate-900 to-slate-900 p-6 shadow-2xl space-y-2 text-center animate-in fade-in duration-200">
                    <div class="flex h-14 w-14 rounded-2xl bg-emerald-500/20 text-emerald-400 text-2xl mx-auto items-center justify-center border border-emerald-500/30">
                        <i class="fa-solid fa-circle-check"></i>
                    </div>
                    <h3 class="text-lg font-black text-white">Lembar Ujian Berhasil Dikumpulkan!</h3>
                    <p class="text-xs text-emerald-300/90 max-w-md mx-auto leading-relaxed">
                        Terima kasih atas kedisiplinan dan integritas Anda. Seluruh berkas jawaban telah aman tersimpan ke basis data sekolah.
                    </p>
                    <div class="pt-2">
                        <span class="inline-flex items-center gap-1.5 text-[11px] font-mono text-slate-400 bg-white/5 border border-white/10 px-3 py-1 rounded-xl">
                            <i class="fa-solid fa-arrows-rotate fa-spin text-blue-400"></i> Stasiun siap untuk peserta sesi berikutnya (<span id="resetTimer">10</span>s)
                        </span>
                    </div>
                </div>
                <script>
                    // Auto-wipe browser storage immediately for kiosk security on shared PC
                    try {
                        localStorage.clear();
                        sessionStorage.clear();
                    } catch (e) {
                        console.error('Storage clear err:', e);
                    }

                    let s = 10;
                    const itv = setInterval(() => {
                        s--;
                        const el = document.getElementById('resetTimer');
                        if (el) el.innerText = s;
                        if (s <= 0) {
                            clearInterval(itv);
                            window.location.href = 'cbt.php';
                        }
                    }, 1000);
                </script>
            <?php endif; ?>

            <?php if (isset($_GET['already_taken'])): ?>
                <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-200 flex items-center gap-3">
                    <i class="fa-solid fa-triangle-exclamation text-amber-400 text-xl shrink-0"></i>
                    <div>
                        <strong class="text-white block font-bold">Sesi Ujian Telah Ditutup</strong>
                        <span>Anda telah menyelesaikan pengerjaan untuk modul ini atau sesi Anda telah diarsipkan oleh pengawas ruang.</span>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($error_msg): ?>
                <div class="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-xs text-rose-300 flex items-center gap-3">
                    <i class="fa-solid fa-circle-exclamation text-rose-400 text-xl shrink-0"></i>
                    <span><?= htmlspecialchars($error_msg) ?></span>
                </div>
            <?php endif; ?>

            <!-- KIOSK LOGIN CARD -->
            <div class="rounded-3xl border border-white/10 bg-slate-900/90 backdrop-blur-2xl p-6 sm:p-8 shadow-2xl space-y-6">
                
                <!-- Tab Pilihan: PPDB vs Siswa Reguler -->
                <div class="grid grid-cols-2 gap-2 bg-slate-950/70 p-1.5 rounded-2xl border border-white/10">
                    <button type="button" onclick="switchCbtTab('ppdb')" id="tabBtnPpdb" 
                            class="rounded-xl py-2.5 px-3 text-xs font-black transition cursor-pointer flex items-center justify-center gap-2 <?= $active_tab === 'ppdb' ? 'bg-gradient-to-r from-amber-500 to-amber-600 text-slate-950 shadow-md shadow-amber-500/20' : 'text-slate-400 hover:text-white' ?>">
                        <i class="fa-solid fa-graduation-cap"></i>
                        <span>Peserta PPDB Baru</span>
                    </button>
                    <button type="button" onclick="switchCbtTab('siswa')" id="tabBtnSiswa" 
                            class="rounded-xl py-2.5 px-3 text-xs font-black transition cursor-pointer flex items-center justify-center gap-2 <?= $active_tab === 'siswa' ? 'bg-gradient-to-r from-blue-600 to-indigo-600 text-white shadow-md shadow-blue-500/20' : 'text-slate-400 hover:text-white' ?>">
                        <i class="fa-solid fa-user-graduate"></i>
                        <span>Siswa Sekolah Reguler</span>
                    </button>
                </div>

                <!-- ========================================================= -->
                <!-- FORM 1: PESERTA PPDB BARU -->
                <!-- ========================================================= -->
                <div id="cbtFormPpdb" class="<?= $active_tab === 'ppdb' ? '' : 'hidden' ?> space-y-5">
                    <div class="border-b border-white/10 pb-3">
                        <span class="inline-flex items-center gap-1 rounded-md bg-amber-500/10 text-amber-300 border border-amber-500/30 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider">
                            Jalur Ujian Seleksi PPDB Online
                        </span>
                        <h2 class="text-base font-bold text-white mt-1">Masuk dengan Kartu Tanda Peserta PPDB</h2>
                        <p class="text-xs text-slate-400 mt-0.5">
                            Data nomor registrasi dan tanggal lahir tercantum pada lembar bukti pendaftaran fisik.
                        </p>
                    </div>

                    <form method="POST" action="cbt.php?tab=ppdb" class="space-y-4">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="login_ppdb">

                        <div class="space-y-1">
                            <label class="block text-xs font-bold text-slate-300">Nomor Registrasi PPDB</label>
                            <div class="relative">
                                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-500">
                                    <i class="fa-solid fa-id-badge"></i>
                                </span>
                                <input type="text" name="registration_no" required placeholder="Contoh: PPDB-2026-0001"
                                       class="w-full rounded-2xl border border-white/10 bg-slate-950 pl-10 pr-4 py-3 text-sm text-white font-mono font-bold focus:border-amber-400 focus:outline-none uppercase">
                            </div>
                        </div>

                        <div class="space-y-1">
                            <label class="block text-xs font-bold text-slate-300">Tanggal Lahir Calon Siswa</label>
                            <div class="relative">
                                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-500">
                                    <i class="fa-solid fa-calendar-day"></i>
                                </span>
                                <input type="date" name="birth_date" required
                                       class="w-full rounded-2xl border border-white/10 bg-slate-950 pl-10 pr-4 py-3 text-sm text-white font-mono focus:border-amber-400 focus:outline-none">
                            </div>
                        </div>

                        <div class="space-y-1">
                            <div class="flex items-center justify-between">
                                <label class="block text-xs font-bold text-slate-300">Token Ujian Ruangan</label>
                                <span class="text-[10px] text-amber-300 font-medium">Dirilis oleh Pengawas Lab</span>
                            </div>
                            <div class="relative">
                                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-500">
                                    <i class="fa-solid fa-key"></i>
                                </span>
                                <input type="text" name="token" maxlength="10" placeholder="6 Karakter Token (Contoh: WXYZ24)"
                                       class="w-full rounded-2xl border border-amber-500/40 bg-slate-950 pl-10 pr-4 py-3 text-sm text-amber-300 font-mono font-black tracking-widest uppercase focus:border-amber-400 focus:outline-none">
                            </div>
                        </div>

                        <button type="submit" 
                                class="w-full rounded-2xl bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-400 hover:to-amber-500 text-slate-950 py-3.5 px-5 font-black text-xs uppercase tracking-wider shadow-lg shadow-amber-500/25 transition cursor-pointer inline-flex items-center justify-center gap-2">
                            <span>Mulai Ujian Seleksi PPDB</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                    </form>
                </div>

                <!-- ========================================================= -->
                <!-- FORM 2: SISWA SEKOLAH REGULER -->
                <!-- ========================================================= -->
                <div id="cbtFormSiswa" class="<?= $active_tab === 'siswa' ? '' : 'hidden' ?> space-y-5">
                    <div class="border-b border-white/10 pb-3">
                        <span class="inline-flex items-center gap-1 rounded-md bg-blue-500/10 text-blue-300 border border-blue-500/30 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider">
                            Asesmen Sumatif & Ujian Harian
                        </span>
                        <h2 class="text-base font-bold text-white mt-1">Masuk dengan Akun Siswa & Token Ruang</h2>
                        <p class="text-xs text-slate-400 mt-0.5">
                            Gunakan NISN atau username akun Anda dan masukkan token yang tertulis di papan tulis.
                        </p>
                    </div>

                    <form method="POST" action="cbt.php?tab=siswa" class="space-y-4">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="login_student">

                        <div class="space-y-1">
                            <label class="block text-xs font-bold text-slate-300">NISN / Username Siswa</label>
                            <div class="relative">
                                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-500">
                                    <i class="fa-solid fa-user"></i>
                                </span>
                                <input type="text" name="identity" required placeholder="Masukkan NISN atau Email Siswa"
                                       class="w-full rounded-2xl border border-white/10 bg-slate-950 pl-10 pr-4 py-3 text-sm text-white font-mono focus:border-blue-400 focus:outline-none">
                            </div>
                        </div>

                        <div class="space-y-1">
                            <label class="block text-xs font-bold text-slate-300">Kata Sandi Akun</label>
                            <div class="relative">
                                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-500">
                                    <i class="fa-solid fa-lock"></i>
                                </span>
                                <input type="password" name="password" required placeholder="Kata Sandi Ujian Anda"
                                       class="w-full rounded-2xl border border-white/10 bg-slate-950 pl-10 pr-4 py-3 text-sm text-white focus:border-blue-400 focus:outline-none">
                            </div>
                        </div>

                        <div class="space-y-1">
                            <div class="flex items-center justify-between">
                                <label class="block text-xs font-bold text-slate-300">Token Ujian Ruangan</label>
                                <span class="text-[10px] text-blue-300 font-medium">Wajib dari Pengawas Lab</span>
                            </div>
                            <div class="relative">
                                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-500">
                                    <i class="fa-solid fa-key"></i>
                                </span>
                                <input type="text" name="token" required maxlength="10" placeholder="6 Karakter Token (Contoh: WXYZ24)"
                                       class="w-full rounded-2xl border border-blue-500/40 bg-slate-950 pl-10 pr-4 py-3 text-sm text-blue-300 font-mono font-black tracking-widest uppercase focus:border-blue-400 focus:outline-none">
                            </div>
                        </div>

                        <button type="submit" 
                                class="w-full rounded-2xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-white py-3.5 px-5 font-black text-xs uppercase tracking-wider shadow-lg shadow-blue-500/25 transition cursor-pointer inline-flex items-center justify-center gap-2">
                            <span>Buka Lembar Ujian</span>
                            <i class="fa-solid fa-arrow-right"></i>
                        </button>
                    </form>
                </div>

            </div>

            <!-- Petunjuk Singkat Pengawas & Panitia -->
            <div class="rounded-2xl border border-white/5 bg-slate-900/40 p-4 text-xs text-slate-400 flex items-center justify-between">
                <span class="flex items-center gap-2">
                    <i class="fa-solid fa-circle-info text-blue-400"></i>
                    <span>Pengawas ruang belum membagikan token? Tunggu aba-aba resmi di dalam kelas.</span>
                </span>
                <a href="auth/login.php" class="text-slate-500 hover:text-slate-300 transition text-[11px] font-mono shrink-0 ml-2" title="Portal Login Staf / Guru Pengawas">
                    <i class="fa-solid fa-user-lock"></i> Portal Guru
                </a>
            </div>

        </div>
    </main>

    <!-- FOOTER KIOSK -->
    <footer class="border-t border-white/10 bg-slate-900/60 px-4 py-3 text-center text-xs text-slate-500">
        <div class="max-w-7xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-2">
            <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($school_info['school_name'] ?? 'Sekolah') ?>. CBT Station System.</span>
            <div class="flex items-center gap-3 text-[11px]">
                <a href="ppdb/ppdb.php?tab=cek" class="hover:text-slate-300 transition">Cek Status PPDB</a>
                <span>&bull;</span>
                <span class="font-mono text-slate-400">Kiosk v2.6.4</span>
            </div>
        </div>
    </footer>

    <!-- REALTIME CLOCK JS -->
    <script>
        function updateClock() {
            const now = new Date();
            const h = String(now.getHours()).padStart(2, '0');
            const m = String(now.getMinutes()).padStart(2, '0');
            const s = String(now.getSeconds()).padStart(2, '0');
            const el = document.getElementById('liveClock');
            if (el) el.innerText = `${h}:${m}:${s} WIB`;
        }
        setInterval(updateClock, 1000);
        updateClock();

        function switchCbtTab(tab) {
            const formPpdb = document.getElementById('cbtFormPpdb');
            const formSiswa = document.getElementById('cbtFormSiswa');
            const btnPpdb = document.getElementById('tabBtnPpdb');
            const btnSiswa = document.getElementById('tabBtnSiswa');

            if (tab === 'ppdb') {
                formPpdb.classList.remove('hidden');
                formSiswa.classList.add('hidden');
                btnPpdb.className = "rounded-xl py-2.5 px-3 text-xs font-black transition cursor-pointer flex items-center justify-center gap-2 bg-gradient-to-r from-amber-500 to-amber-600 text-slate-950 shadow-md shadow-amber-500/20";
                btnSiswa.className = "rounded-xl py-2.5 px-3 text-xs font-black transition cursor-pointer flex items-center justify-center gap-2 text-slate-400 hover:text-white";
            } else {
                formPpdb.classList.add('hidden');
                formSiswa.classList.remove('hidden');
                btnPpdb.className = "rounded-xl py-2.5 px-3 text-xs font-black transition cursor-pointer flex items-center justify-center gap-2 text-slate-400 hover:text-white";
                btnSiswa.className = "rounded-xl py-2.5 px-3 text-xs font-black transition cursor-pointer flex items-center justify-center gap-2 bg-gradient-to-r from-blue-600 to-indigo-600 text-white shadow-md shadow-blue-500/20";
            }

            const url = new URL(window.location);
            url.searchParams.set('tab', tab);
            window.history.replaceState({}, '', url);
        }
    </script>
<?php if (function_exists('renderDbOfflineScript')) { renderDbOfflineScript(); } ?>
</body>
</html>

