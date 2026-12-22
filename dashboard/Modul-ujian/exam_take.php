<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && (!isDbConnected() || $pdo instanceof OfflinePDO)
) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="' . getCurrentLang() . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . __t('exam.take.db_tidak_tersedia', 'Database tidak tersedia') . '</title><body style="font-family:system-ui,sans-serif;max-width:38rem;margin:10vh auto;padding:1.5rem;color:#172033">'
        . '<h1>' . __t('exam.take.db_sekolah_tidak_tersedia', 'Database sekolah tidak tersedia') . '</h1><p>' . __t('exam.take.pengumpulan_dinonaktifkan', 'Pengumpulan ujian dinonaktifkan sementara. Draf tetap tersimpan di browser ini. ')
        . __t('exam.take.jangan_hapus_data_browser', 'Jangan hapus data browser; setelah database pulih, kembali ke ujian dan muat ulang halaman.') . '</p>'
        . '<button type="button" onclick="history.back()">' . __t('exam.take.kembali_ke_ujian', 'Kembali ke ujian') . '</button></body></html>';
    exit;
}

$exam_id = (int) ($_GET['id'] ?? 0);
if ($exam_id <= 0) {
    header("Location: exams.php");
    exit;
}

// Ambil info ujian
$stmt_e = $pdo->prepare("
    SELECT e.*, u.name as teacher_name 
    FROM exams e 
    JOIN users u ON e.teacher_id = u.id 
    WHERE e.id = ?
");
$stmt_e->execute([$exam_id]);
$exam = $stmt_e->fetch();

if (!$exam) {
    header("Location: exams.php?error=notfound");
    exit;
}

// -------------------------------------------------------------
// CEK PEMBATASAN TARGET KELAS (ROMBEL) UNTUK SISWA
// -------------------------------------------------------------
if ($user_role === 'siswa') {
    $stmt_u = $pdo->prepare("SELECT class_id FROM users WHERE id = ?");
    $stmt_u->execute([$user_id]);
    $stu_class = (int)$stmt_u->fetchColumn();

    if (!empty($exam['class_id']) && (int)$exam['class_id'] > 0 && $stu_class !== (int)$exam['class_id']) {
        $page_title = __t('exam.take.akses_ujian_ditolak_pembatasan_kelas', 'Akses Ujian Ditolak - Pembatasan Kelas');
        require_once __DIR__ . "/../includes/header.php";
        ?>
        <div class="max-w-xl mx-auto my-12 rounded-3xl border border-amber-500/40 bg-slate-900/95 p-8 text-center shadow-2xl space-y-4">
            <div class="inline-flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-500/10 border border-amber-500/30 text-2xl text-amber-400">
                <i class="fa-solid fa-lock"></i>
            </div>
            <h2 class="text-xl font-bold text-white"><?= htmlspecialchars(__t('exam.take.ujian_ini_dikhususkan_untuk_rombel_kelas', 'Ujian Ini Dikhususkan Untuk Rombel/Kelas Tertentu')) ?></h2>
            <p class="text-xs text-slate-400">
                <?= htmlspecialchars(__t('exam.take.paket_ujian_ini_ditugaskan_oleh_guru', 'Paket ujian ini ditugaskan oleh guru untuk target kelas tertentu. Akun Anda tidak terdaftar pada kelas ini.')) ?>
            </p>
            <div class="pt-2">
                <a href="exams.php" class="inline-flex items-center gap-2 rounded-xl bg-slate-800 hover:bg-slate-700 px-5 py-2 text-xs font-bold text-white transition">
                    <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.kembali_ke_daftar_ujian', 'Kembali ke Daftar Ujian')) ?>
                </a>
            </div>
        </div>
        <?php
        require_once __DIR__ . "/../includes/footer.php";
        exit;
    }
}

// -------------------------------------------------------------
// CEK PEMBATASAN JARINGAN IP / SUBNET LAB KOMPUTER SEKOLAH
// -------------------------------------------------------------
$client_ip = getClientIp();
$allowed_ip_range = trim($exam['allowed_ip_range'] ?? '');
if (!empty($allowed_ip_range) && !isIpInSubnet($client_ip, $allowed_ip_range)) {
    $page_title = __t('exam.take.akses_ujian_ditolak_jaringan_lab_komputer', 'Akses Ujian Ditolak - Jaringan Lab Komputer');
    require_once __DIR__ . "/../includes/header.php";
    ?>
    <div class="max-w-xl mx-auto my-12 rounded-3xl border border-rose-500/40 bg-slate-900/95 p-8 text-center shadow-2xl space-y-6">
        <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-rose-500/10 border border-rose-500/30 text-3xl shadow-inner text-rose-400">
            <i class="fa-solid fa-network-wired"></i>
        </div>
        <div class="space-y-3">
            <span class="inline-flex items-center gap-1.5 rounded-full border border-rose-500/30 bg-rose-500/10 px-3.5 py-1 text-xs font-bold text-rose-300">
                <i class="fa-solid fa-ban"></i> <?= htmlspecialchars(__t('exam.take.akses_dibatasi_jaringan_lab_komputer', 'Akses Dibatasi: Jaringan Lab Komputer')) ?>
            </span>
            <h1 class="text-2xl font-black text-white"><?= htmlspecialchars($exam['title']) ?></h1>
            <p class="text-xs text-slate-300 leading-relaxed max-w-md mx-auto">
                <?= htmlspecialchars(__t('exam.take.ujian_cbt_ini_dikonfigurasi_dalam', 'Ujian CBT ini dikonfigurasi dalam')) ?> <strong><?= htmlspecialchars(__t('exam.take.mode_ketat_lab', 'Mode Ketat Lab')) ?></strong> <?= htmlspecialchars(__t('exam.take.dan_hanya_dapat_dikerjakan_melalui', 'dan hanya dapat dikerjakan melalui koneksi jaringan lokal laboratorium komputer sekolah.')) ?>
            </p>
            <div class="rounded-2xl border border-white/10 bg-slate-950 p-4 text-xs font-mono text-left space-y-2">
                <div class="flex justify-between border-b border-white/5 pb-1.5">
                    <span class="text-slate-400"><?= htmlspecialchars(__t('exam.take.ip_perangkat_anda', 'IP Perangkat Anda:')) ?></span>
                    <strong class="text-rose-400 font-bold"><?= htmlspecialchars($client_ip) ?></strong>
                </div>
                <div class="flex justify-between">
                    <span class="text-slate-400"><?= htmlspecialchars(__t('exam.take.subnet_jaringan_lab_resmi', 'Subnet Jaringan Lab Resmi:')) ?></span>
                    <strong class="text-emerald-400 font-bold"><?= htmlspecialchars($allowed_ip_range) ?></strong>
                </div>
            </div>
            <p class="text-[11px] text-slate-400">
                <?= htmlspecialchars(__t('exam.take.silakan_hubungi_guru_pengawas_atau', 'Silakan hubungi Guru Pengawas atau teknisi laboratorium komputer sekolah jika Anda sudah berada di lab namun mengalami kendala ini.')) ?>
            </p>
        </div>
        <div class="pt-2">
            <a href="exams.php" class="inline-flex items-center gap-2 rounded-xl bg-slate-800 hover:bg-slate-700 px-6 py-2.5 text-xs font-bold text-white transition">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.kembali_ke_daftar_ujian', 'Kembali ke Daftar Ujian')) ?>
            </a>
        </div>
    </div>
    <?php
    require_once __DIR__ . "/../includes/footer.php";
    exit;
}

$now_ts = time();
$start_ts = !empty($exam['start_time']) ? strtotime($exam['start_time']) : null;
$due_ts = !empty($exam['due_date']) ? strtotime($exam['due_date']) : null;

// Cek Jadwal Mulai Ujian
if ($start_ts !== null && $now_ts < $start_ts) {
    $page_title = __t('exam.take.ujian_belum_dimulai', 'Ujian Belum Dimulai - ') . $exam['title'];
    require_once __DIR__ . "/../includes/header.php";
    ?>
    <div class="max-w-xl mx-auto my-12 rounded-3xl border border-amber-500/30 bg-slate-900/90 p-8 text-center shadow-2xl space-y-5">
        <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-amber-500/10 border border-amber-500/20 text-3xl shadow-inner text-amber-400">
            <i class="fa-regular fa-clock"></i>
        </div>
        <div class="space-y-2">
            <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/10 px-3 py-1 text-xs font-bold text-amber-300">
                <?= htmlspecialchars(__t('exam.take.jadwal_ujian_belum_dimulai', 'Jadwal Ujian Belum Dimulai')) ?>
            </span>
            <h1 class="text-2xl font-black text-white"><?= htmlspecialchars($exam['title']) ?></h1>
            <p class="text-sm text-slate-400">
                <?= htmlspecialchars(__t('exam.take.ujian_ini_baru_dapat_diakses_pada_jadwal', 'Ujian ini baru dapat diakses pada jadwal yang telah ditetapkan oleh Guru Pengawas:')) ?>
            </p>
            <div class="rounded-2xl border border-white/10 bg-white/5 p-4 text-sm font-semibold text-amber-300 inline-block">
                <i class="fa-regular fa-calendar mr-1.5"></i><?= date('d M Y, H:i', $start_ts) ?> <?= htmlspecialchars(__t('exam.common.wib', 'WIB')) ?>
            </div>
        </div>
        <div class="pt-4">
            <a href="exams.php" class="inline-flex items-center gap-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 px-6 py-2.5 text-xs font-bold text-white transition">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.kembali_ke_daftar_ujian', 'Kembali ke Daftar Ujian')) ?>
            </a>
        </div>
    </div>
    <?php
    require_once __DIR__ . "/../includes/footer.php";
    exit;
}

// Cek Batas Akhir Ujian (Due Date)
if ($due_ts !== null && $now_ts > $due_ts) {
    $page_title = __t('exam.take.waktu_ujian_berakhir', 'Waktu Ujian Berakhir - ') . $exam['title'];
    require_once __DIR__ . "/../includes/header.php";
    ?>
    <div class="max-w-xl mx-auto my-12 rounded-3xl border border-rose-500/30 bg-slate-900/90 p-8 text-center shadow-2xl space-y-5">
        <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-rose-500/10 border border-rose-500/20 text-3xl shadow-inner text-rose-400">
            <i class="fa-solid fa-ban"></i>
        </div>
        <div class="space-y-2">
            <span class="inline-flex items-center gap-1.5 rounded-full border border-rose-500/30 bg-rose-500/10 px-3 py-1 text-xs font-bold text-rose-300">
                <?= htmlspecialchars(__t('exam.take.waktu_pelaksanaan_telah_ditutup', 'Waktu Pelaksanaan Telah Ditutup')) ?>
            </span>
            <h1 class="text-2xl font-black text-white"><?= htmlspecialchars($exam['title']) ?></h1>
            <p class="text-sm text-slate-400">
                <?= htmlspecialchars(__t('exam.take.batas_akhir_pengumpulan_untuk_modul_ini', 'Batas akhir pengumpulan untuk modul ini telah lewat pada:')) ?>
            </p>
            <div class="rounded-2xl border border-white/10 bg-white/5 p-4 text-sm font-semibold text-rose-300 inline-block">
                <i class="fa-regular fa-calendar mr-1.5"></i><?= date('d M Y, H:i', $due_ts) ?> <?= htmlspecialchars(__t('exam.common.wib', 'WIB')) ?>
            </div>
        </div>
        <div class="pt-4">
            <a href="exams.php" class="inline-flex items-center gap-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 px-6 py-2.5 text-xs font-bold text-white transition">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.kembali_ke_daftar_ujian', 'Kembali ke Daftar Ujian')) ?>
            </a>
        </div>
    </div>
    <?php
    require_once __DIR__ . "/../includes/footer.php";
    exit;
}

// Cek apakah siswa sudah pernah mengerjakan & cek izin remedial
$stmt_sub = $pdo->prepare("SELECT * FROM exam_submissions WHERE exam_id = ? AND student_id = ?");
$stmt_sub->execute([$exam_id, $user_id]);
$existing_submission = $stmt_sub->fetch();

$is_kiosk = !empty($_SESSION['cbt_kiosk_mode']) || isset($_GET['kiosk']);
if ($is_kiosk) {
    $_SESSION['cbt_kiosk_mode'] = true;
}

$is_remedial_attempt = false;
if ($existing_submission) {
    if (!empty($existing_submission['remedial_granted']) && (int)$existing_submission['remedial_granted'] === 1) {
        $is_remedial_attempt = true;
    } else {
        if (!empty($_SESSION['cbt_kiosk_mode'])) {
            session_destroy();
            header("Location: ../../cbt.php?already_taken=1");
            exit;
        }
        header("Location: exam_results.php?id=$exam_id&already_taken=1");
        exit;
    }
}

// Ambil butir soal
$stmt_q = $pdo->prepare("SELECT * FROM exam_questions WHERE exam_id = ? ORDER BY id ASC");
$stmt_q->execute([$exam_id]);
$questions = $stmt_q->fetchAll();

if (empty($questions)) {
    header("Location: exams.php?error=no_questions");
    exit;
}

// -------------------------------------------------------------
// PENGACAKAN SOAL (SHUFFLE) JIKA DIAKTIFKAN GURU
// -------------------------------------------------------------
if (!empty($exam['randomize_questions'])) {
    // Seed deterministik per siswa & ujian agar urutan tidak berubah saat siswa me-refresh halaman
    mt_srand($exam_id * 10007 + $user_id);
    for ($i = count($questions) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        $tmp = $questions[$i];
        $questions[$i] = $questions[$j];
        $questions[$j] = $tmp;
    }
    mt_srand();
}

$total_q = count($questions);

// -------------------------------------------------------------
// VERIFIKASI SISTEM TOKEN UJIAN (JIKA DIHARUSKAN)
// -------------------------------------------------------------
$exam_token = trim($exam['token'] ?? '');
$is_token_required = !empty($exam_token);
$is_unlocked = false;

if ($is_token_required) {
    if (isset($_SESSION['exam_unlocked'][$exam_id]) && $_SESSION['exam_unlocked'][$exam_id] === true) {
        $is_unlocked = true;
    }
} else {
    $is_unlocked = true;
}

$token_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'verify_token') {
    if (!validateCsrfToken()) {
        $token_error = __t('exam.take.sesi_keamanan_kedaluwarsa', 'Sesi keamanan telah kedaluwarsa. Silakan muat ulang halaman.');
    } else {
        $input_token = strtoupper(trim($_POST['token'] ?? ''));
        if ($input_token === strtoupper($exam_token)) {
            if (!isset($_SESSION['exam_unlocked'])) {
                $_SESSION['exam_unlocked'] = [];
            }
            $_SESSION['exam_unlocked'][$exam_id] = true;
            header("Location: exam_take.php?id=$exam_id" . ($is_remedial_attempt ? '&remedial=1' : ''));
            exit;
        } else {
            $token_error = __t('exam.take.token_ujian_salah', 'Token ujian salah atau tidak sesuai. Silakan hubungi Guru Pengawas untuk mendapatkan token yang benar.');
        }
    }
}

// Tampilkan Gate Masuk Token jika belum unlocked
if ($is_token_required && !$is_unlocked) {
    $page_title = __t('exam.take.verifikasi_token', 'Verifikasi Token - ') . $exam['title'];
    require_once __DIR__ . "/../includes/header.php";
    $cat_info = EXAM_CATEGORIES[$exam['category']] ?? ['label' => $exam['category'], 'badge' => 'border-slate-500 bg-slate-500/10 text-slate-300', 'icon' => '<i class="fa-solid fa-file-pen"></i>'];
    ?>
    <div class="max-w-lg mx-auto my-10 space-y-6">
        <div class="rounded-3xl border border-white/15 bg-slate-900/90 p-8 shadow-2xl text-center space-y-6">
            <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-blue-600/10 border border-blue-500/20 text-3xl shadow-inner text-blue-400">
                <i class="fa-solid fa-key"></i>
            </div>

            <div>
                <span class="inline-flex items-center gap-1 rounded-md border px-2.5 py-0.5 text-xs font-bold <?= $cat_info['badge'] ?> mb-2">
                    <span><?= $cat_info['icon'] ?></span>
                    <span><?= htmlspecialchars($cat_info['label']) ?></span>
                </span>
                <h1 class="text-xl sm:text-2xl font-black text-white"><?= htmlspecialchars($exam['title']) ?></h1>
                <p class="text-xs text-slate-400 mt-1">
                    <?= htmlspecialchars(__t('exam.common.mapel', 'Mapel:')) ?> <strong class="text-white"><?= htmlspecialchars($exam['subject']) ?></strong> <?= htmlspecialchars(__t('exam.take.guru', '| Guru:')) ?> <strong class="text-white"><?= htmlspecialchars($exam['teacher_name']) ?></strong>
                </p>
                <?php if ($is_remedial_attempt): ?>
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-500/30 bg-amber-500/10 px-3 py-1 text-[11px] font-extrabold text-amber-300 mt-2">
                        <i class="fa-solid fa-rotate"></i> <?= htmlspecialchars(__t('exam.take.sesi_remedial_diizinkan', 'Sesi Remedial Diizinkan')) ?>
                    </span>
                <?php endif; ?>
            </div>

            <?php if (!empty($token_error)): ?>
                <div class="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-xs text-rose-300 text-left flex items-start gap-2.5">
                    <i class="fa-solid fa-triangle-exclamation text-rose-400 mt-0.5"></i>
                    <span><?= htmlspecialchars($token_error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="exam_take.php?id=<?= $exam_id ?>" class="space-y-4 text-left">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="verify_token">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-2">
                        <?= htmlspecialchars(__t('exam.take.masukkan_token_masuk_ujian', 'Masukkan Token Masuk Ujian')) ?> <span class="text-rose-400">*</span>
                    </label>
                    <input type="text" 
                           name="token" 
                           required 
                           maxlength="20"
                           autofocus
                           autocomplete="off"
                           placeholder="<?= htmlspecialchars(__t('exam.take.contoh_uts89a', 'CONTOH: UTS89A'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full text-center tracking-widest text-xl font-mono font-black uppercase rounded-2xl border border-white/20 bg-slate-950 px-4 py-3.5 text-white focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500/20">
                    <span class="block text-[11px] text-slate-400 mt-1.5 text-center">
                        <?= htmlspecialchars(__t('exam.take.dapatkan_token_resmi_dari_pengawas_ujian', 'Dapatkan token resmi dari pengawas ujian di ruangan kelas Anda.')) ?>
                    </span>
                </div>

                <div class="pt-2 flex flex-col gap-2.5">
                    <button type="submit" 
                            class="w-full inline-flex items-center justify-center gap-2 rounded-2xl bg-blue-600 hover:bg-blue-500 py-3.5 text-sm font-extrabold text-white shadow-lg shadow-blue-500/25 transition cursor-pointer">
                        <span><?= htmlspecialchars(__t('exam.take.buka_mulai_ujian', 'Buka & Mulai Ujian')) ?></span> <i class="fa-solid fa-arrow-right text-xs"></i>
                    </button>
                    <a href="exams.php" class="w-full inline-flex items-center justify-center gap-1.5 text-center py-2.5 text-xs font-semibold text-slate-400 hover:text-white transition">
                        <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.kembali_ke_daftar_ujian', 'Kembali ke Daftar Ujian')) ?>
                    </a>
                </div>
            </form>
        </div>
    </div>
    <?php
    require_once __DIR__ . "/../includes/footer.php";
    exit;
}

// -------------------------------------------------------------
// VERIFIKASI & INISIALISASI SESI PENGERJAAN SERVER (CBT SESSION)
// Mencegah pemalsuan waktu di browser & melacak status proctoring secara real-time
// -------------------------------------------------------------
$stmt_chk_sess = $pdo->prepare("SELECT * FROM exam_student_sessions WHERE exam_id = ? AND student_id = ?");
$stmt_chk_sess->execute([$exam_id, $user_id]);
$current_session = $stmt_chk_sess->fetch();

$duration_minutes = (int) $exam['duration_minutes'];
$is_timed = ($duration_minutes > 0);
$now_dt = date('Y-m-d H:i:s');

if (!$current_session) {
    $sess_token = bin2hex(random_bytes(16));
    $calc_end = $is_timed ? date('Y-m-d H:i:s', strtotime("+{$duration_minutes} minutes")) : date('Y-m-d 23:59:59', strtotime('+7 days'));

    $stmt_new_sess = $pdo->prepare("
        INSERT INTO exam_student_sessions (exam_id, student_id, session_token, start_time, end_time, status, ip_address, user_agent)
        VALUES (?, ?, ?, ?, ?, 'ongoing', ?, ?)
    ");
    $stmt_new_sess->execute([$exam_id, $user_id, $sess_token, $now_dt, $calc_end, getClientIp(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250)]);

    $stmt_chk_sess->execute([$exam_id, $user_id]);
    $current_session = $stmt_chk_sess->fetch();
} else {
    if ($is_remedial_attempt && in_array($current_session['status'], ['submitted', 'force_submitted'], true)) {
        $calc_end = $is_timed ? date('Y-m-d H:i:s', strtotime("+{$duration_minutes} minutes")) : date('Y-m-d 23:59:59', strtotime('+7 days'));
        $pdo->prepare("UPDATE exam_student_sessions SET status = 'ongoing', start_time = ?, end_time = ?, violation_count = 0 WHERE id = ?")
            ->execute([$now_dt, $calc_end, $current_session['id']]);
        $current_session['status'] = 'ongoing';
        $current_session['end_time'] = $calc_end;
        $current_session['violation_count'] = 0;
    }
}

// Cek apakah status sesi terkunci oleh sistem karena batas pelanggaran tab terlampaui
if ($current_session['status'] === 'locked') {
    $page_title = __t('exam.take.ujian_terkunci', 'Ujian Terkunci - ') . $exam['title'];
    require_once __DIR__ . "/../includes/header.php";
    ?>
    <div class="max-w-lg mx-auto my-12 rounded-3xl border border-rose-500/50 bg-slate-900/95 p-8 text-center shadow-2xl space-y-5">
        <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-rose-500/10 border border-rose-500/30 text-3xl text-rose-400">
            <i class="fa-solid fa-lock"></i>
        </div>
        <div class="space-y-2">
            <span class="inline-flex items-center gap-1.5 rounded-full border border-rose-500/30 bg-rose-500/10 px-3.5 py-1 text-xs font-bold text-rose-300">
                <?= htmlspecialchars(__t('exam.take.ujian_terkunci_oleh_pengawas', 'Ujian Terkunci oleh Pengawas')) ?>
            </span>
            <h1 class="text-2xl font-black text-white"><?= htmlspecialchars($exam['title']) ?></h1>
            <p class="text-xs text-slate-300 leading-relaxed">
                <?= htmlspecialchars(__t('exam.take.lembar_ujian_anda_telah_terkunci_karena', 'Lembar ujian Anda telah terkunci karena sistem mendeteksi perpindahan tab atau pelanggaran jendela melebihi batas toleransi (3 kali).')) ?>
            </p>
            <p class="text-[11px] text-amber-300 bg-amber-500/10 border border-amber-500/20 rounded-xl p-3">
                <?= htmlspecialchars(__t('exam.take.silakan_hubungi_guru_pengawas_di_ruangan', 'Silakan hubungi Guru Pengawas di ruangan lab komputer Anda. Pengawas dapat membuka kunci (Unlock) ujian Anda secara langsung dari Dasbor Monitoring Pengawas.')) ?>
            </p>
        </div>
        <div class="pt-2 flex justify-center gap-3">
            <a href="exam_take.php?id=<?= $exam_id ?>" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2.5 text-xs font-bold text-white transition">
                <i class="fa-solid fa-rotate-right"></i> <?= htmlspecialchars(__t('exam.take.cek_muat_ulang', 'Cek & Muat Ulang')) ?>
            </a>
            <a href="exams.php" class="inline-flex items-center gap-2 rounded-xl bg-slate-800 hover:bg-slate-700 px-5 py-2.5 text-xs font-bold text-white transition">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.kembali_ke_daftar_ujian', 'Kembali ke Daftar Ujian')) ?>
            </a>
        </div>
    </div>
    <?php
    require_once __DIR__ . "/../includes/footer.php";
    exit;
}

// Cek apakah sesi sudah disubmit sebelumnya (dan bukan remedial)
$is_submitting_answers = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_answers');
if (!$is_remedial_attempt && ($current_session['status'] === 'submitted' || ($current_session['status'] === 'force_submitted' && (!$is_submitting_answers || $existing_submission)))) {
    header("Location: exam_results.php?id=$exam_id&already_taken=1");
    exit;
}

// Hitung sisa waktu server presisi
$server_now_ts = time();
$server_end_ts = strtotime($current_session['end_time']);
$server_remaining_seconds = $is_timed ? max(0, $server_end_ts - $server_now_ts) : 999999;

// -------------------------------------------------------------
// PROSES PENGUMPULAN JAWABAN (SUBMIT EXAM & REMEDIAL)
// Standar Tipe Soal: PG Tunggal (A-E), PG Kompleks (AKM), Menjodohkan, Benar/Salah, Isian Singkat, & Esai
// -------------------------------------------------------------
if ($is_submitting_answers) {
    if (!validateCsrfToken()) {
        header("Location: exam_take.php?id=$exam_id&error=csrf_invalid");
        exit;
    }
    if ($is_token_required && !$is_unlocked) {
        header("Location: exam_take.php?id=$exam_id&error=token_required");
        exit;
    }
    if ($is_timed && $current_session['status'] !== 'force_submitted' && (time() > ($server_end_ts + 120))) {
        header("Location: exam_take.php?id=$exam_id&error=time_expired");
        exit;
    }
    $submitted_answers = $_POST['answers'] ?? [];
    $total_correct = 0;
    $answer_records = [];

    $total_possible_score = 0;
    $earned_score = 0;
    $has_essay = false;

    foreach ($questions as $q) {
        $qid = (int) $q['id'];
        $q_type = $q['question_type'] ?? 'multiple_choice';
        $max_pts = !empty($q['max_score']) ? (float)$q['max_score'] : 10;
        $total_possible_score += $max_pts;

        if ($q_type === 'essay') {
            $has_essay = true;
            $user_ans = isset($submitted_answers[$qid]) ? trim((string)$submitted_answers[$qid]) : '';
            $answer_records[$qid] = $user_ans;
        } elseif ($q_type === 'multiple_choice_complex') {
            // Pilihan Ganda Kompleks (AKM - Multi-select)
            $raw_user = $submitted_answers[$qid] ?? [];
            if (is_array($raw_user)) {
                $user_parts = array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), $raw_user));
            } else {
                $user_parts = array_filter(array_map('trim', explode(',', strtoupper((string)$raw_user))));
            }
            sort($user_parts);
            $user_ans = implode(',', $user_parts);
            $answer_records[$qid] = $user_ans;

            $correct_parts = array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), explode(',', (string)$q['correct_answer'])));
            sort($correct_parts);
            $correct_ans = implode(',', $correct_parts);

            $scoring_type = $exam['scoring_type'] ?? 'partial_credit';
            if ($scoring_type === 'partial_credit') {
                $total_correct_keys = count($correct_parts);
                if ($total_correct_keys > 0) {
                    $matched = count(array_intersect($user_parts, $correct_parts));
                    $wrong = count(array_diff($user_parts, $correct_parts));
                    $fraction = max(0, ($matched - $wrong) / $total_correct_keys);
                    $awarded = round($fraction * $max_pts, 2);
                    $earned_score += $awarded;
                    if ($fraction >= 1.0) {
                        $total_correct++;
                    }
                }
            } else {
                if ($user_ans !== '' && $user_ans === $correct_ans) {
                    $total_correct++;
                    $earned_score += $max_pts;
                }
            }
        } elseif ($q_type === 'matching') {
            // Menjodohkan (Matching AKM)
            $raw_user = $submitted_answers[$qid] ?? [];
            if (is_array($raw_user)) {
                $user_pairs = [];
                foreach ($raw_user as $pk => $pv) {
                    if ($pv !== '') $user_pairs[] = strtoupper(trim($pk)) . ':' . trim($pv);
                }
                sort($user_pairs);
                $user_ans = implode(',', $user_pairs);
            } else {
                $user_ans = trim((string)$raw_user);
            }
            $answer_records[$qid] = $user_ans;

            $correct_pairs = array_filter(array_map('trim', explode(',', (string)$q['correct_answer'])));
            $total_pairs = count($correct_pairs);
            if ($total_pairs > 0) {
                $user_pair_arr = array_filter(array_map('trim', explode(',', $user_ans)));
                $matches = count(array_intersect($user_pair_arr, $correct_pairs));
                $fraction = $matches / $total_pairs;
                $awarded = round($fraction * $max_pts, 2);
                $earned_score += $awarded;
                if ($fraction >= 1.0) {
                    $total_correct++;
                }
            }
        } elseif ($q_type === 'true_false') {
            // Benar (B) / Salah (S)
            $user_ans = strtoupper(trim((string)($submitted_answers[$qid] ?? '')));
            if ($user_ans === 'BENAR') $user_ans = 'B';
            if ($user_ans === 'SALAH') $user_ans = 'S';
            $answer_records[$qid] = $user_ans;

            $correct_ans = strtoupper(trim((string)$q['correct_answer']));
            if ($correct_ans === 'BENAR') $correct_ans = 'B';
            if ($correct_ans === 'SALAH') $correct_ans = 'S';

            if ($user_ans !== '' && $user_ans === $correct_ans) {
                $total_correct++;
                $earned_score += $max_pts;
            }
        } elseif ($q_type === 'short_answer') {
            // Isian Singkat (Auto-scoring variasi jawaban dipisah tanda pipa |)
            $user_ans = trim((string)($submitted_answers[$qid] ?? ''));
            $answer_records[$qid] = $user_ans;

            $valid_options = array_map(fn($v) => strtolower(trim((string)$v)), explode('|', (string)$q['correct_answer']));
            if ($user_ans !== '' && in_array(strtolower($user_ans), $valid_options, true)) {
                $total_correct++;
                $earned_score += $max_pts;
            }
        } else {
            // Pilihan Ganda Tunggal (Opsi A - E)
            $user_ans = strtoupper(trim((string)($submitted_answers[$qid] ?? '')));
            $answer_records[$qid] = $user_ans;

            if ($user_ans !== '' && $user_ans === strtoupper(trim((string)$q['correct_answer']))) {
                $total_correct++;
                $earned_score += $max_pts;
            }
        }
    }

    if ($total_possible_score > 0) {
        $score = round(($earned_score / $total_possible_score) * 100, 2);
    } else {
        $score = 0;
    }

    $essay_graded = $has_essay ? 0 : 1;
    $essay_scores_json = json_encode(new stdClass());
    $answers_json = json_encode($answer_records, JSON_UNESCAPED_UNICODE);

    $violation_count = max((int)($current_session['violation_count'] ?? 0), (int)($_POST['violation_count'] ?? 0));
    $is_locked = (int)($_POST['is_locked'] ?? 0);
    if ($violation_count >= 3) {
        $is_locked = 1;
    }

    // Tandai sesi di exam_student_sessions sebagai submitted
    $pdo->prepare("UPDATE exam_student_sessions SET status = 'submitted', last_heartbeat = NOW() WHERE exam_id = ? AND student_id = ?")
        ->execute([$exam_id, $user_id]);

    if ($is_remedial_attempt && $existing_submission) {
        // Mode Remedial: Simpan nilai lama ke previous_score, update nilai baru, reset remedial_granted
        $orig_score = ($existing_submission['previous_score'] !== null) ? $existing_submission['previous_score'] : $existing_submission['score'];
        
        $stmt_upd = $pdo->prepare("
            UPDATE exam_submissions 
            SET score = ?, 
                total_correct = ?, 
                total_questions = ?, 
                answers = ?, 
                essay_scores = ?,
                essay_graded = ?,
                previous_score = ?, 
                is_remedial = 1, 
                remedial_granted = 0, 
                violation_count = ?,
                is_locked = ?,
                submitted_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        $stmt_upd->execute([$score, $total_correct, $total_q, $answers_json, $essay_scores_json, $essay_graded, $orig_score, $violation_count, $is_locked, $existing_submission['id']]);

        if (!empty($_SESSION['cbt_kiosk_mode'])) {
            session_destroy();
            header("Location: ../../cbt.php?completed=1&type=student");
            exit;
        }

        header("Location: exam_results.php?id=$exam_id&remedial_submitted=1" . ($is_locked ? '&locked=1' : ''));
        exit;
    } else {
        // Mode Ujian Standar
        $stmt_ins = $pdo->prepare("
            INSERT INTO exam_submissions (exam_id, student_id, score, total_correct, total_questions, answers, essay_scores, essay_graded, status, violation_count, is_locked)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'selesai', ?, ?)
            ON DUPLICATE KEY UPDATE 
                score = VALUES(score),
                total_correct = VALUES(total_correct),
                total_questions = VALUES(total_questions),
                answers = VALUES(answers),
                essay_scores = VALUES(essay_scores),
                essay_graded = VALUES(essay_graded),
                violation_count = VALUES(violation_count),
                is_locked = VALUES(is_locked),
                submitted_at = CURRENT_TIMESTAMP
        ");
        $stmt_ins->execute([$exam_id, $user_id, $score, $total_correct, $total_q, $answers_json, $essay_scores_json, $essay_graded, $violation_count, $is_locked]);

        if (!empty($_SESSION['cbt_kiosk_mode'])) {
            session_destroy();
            header("Location: ../../cbt.php?completed=1&type=student");
            exit;
        }

        header("Location: exam_results.php?id=$exam_id&submitted=1" . ($is_locked ? '&locked=1' : ''));
        exit;
    }
}

$page_title = __t('exam.take.pengerjaan_cbt', 'Pengerjaan CBT - ') . $exam['title'];
require_once __DIR__ . "/../includes/header.php";
?>

<!-- KaTeX Library untuk Rumus Matematika & Sains (Auto-rendered) -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css">
<script defer src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
<script defer src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/contrib/auto-render.min.js" onload="renderMathInElement(document.body, {delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}]});"></script>


<?php
$cat_info = EXAM_CATEGORIES[$exam['category']] ?? ['label' => $exam['category'], 'badge' => 'border-slate-500 bg-slate-500/10 text-slate-300', 'icon' => '<i class="fa-solid fa-file-pen"></i>'];
$duration_minutes = (int) $exam['duration_minutes'];
$is_timed = ($duration_minutes > 0);
?>

<style>
    .font-size-sm .font-size-target { font-size: 0.875rem !important; line-height: 1.5rem !important; }
    .font-size-base .font-size-target { font-size: 1rem !important; line-height: 1.75rem !important; }
    .font-size-lg .font-size-target { font-size: 1.15rem !important; line-height: 2rem !important; }
</style>

<!-- MODAL PERINGATAN KECURANGAN (ANTI-CHEAT DETEKTOR TAB SWITCH) -->
<div id="cheatWarningModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-md p-4 animate-in fade-in duration-200">
    <div class="max-w-md w-full rounded-3xl border border-rose-500/50 bg-slate-900 p-6 sm:p-7 shadow-2xl text-center space-y-4">
        <div class="inline-flex h-16 w-16 items-center justify-center rounded-2xl bg-rose-500/20 border border-rose-500/40 text-2xl text-rose-400 animate-bounce">
            <i class="fa-solid fa-triangle-exclamation"></i>
        </div>
        <div class="space-y-1.5">
            <span class="inline-flex items-center gap-1 rounded-full border border-rose-500/40 bg-rose-500/20 px-3 py-0.5 text-xs font-extrabold text-rose-300 uppercase tracking-wider">
                <?= htmlspecialchars(__t('exam.take.peringatan_integritas_cbt', 'Peringatan Integritas CBT')) ?>
            </span>
            <h3 class="text-xl font-black text-white"><?= htmlspecialchars(__t('exam.take.terdeteksi_berpindah_tab_jendela', 'Terdeteksi Berpindah Tab / Jendela!')) ?></h3>
            <p class="text-xs text-slate-300 leading-relaxed pt-1">
                <?= htmlspecialchars(__t('exam.take.sistem_mendeteksi_anda_meninggalkan', 'Sistem mendeteksi Anda meninggalkan jendela ujian ini. Seluruh perpindahan tab terekam oleh sistem pengawasan pengawas.')) ?>
            </p>
        </div>
        <div class="rounded-2xl border border-rose-500/30 bg-rose-950/40 p-3.5 text-xs text-rose-200 font-medium">
            <?= htmlspecialchars(__t('exam.take.jumlah_pelanggaran', 'Jumlah Pelanggaran:')) ?> <strong id="violationCountText" class="text-base text-rose-400 font-extrabold font-mono">1</strong> <?= htmlspecialchars(__t('exam.take.kali', 'Kali')) ?>
            <span class="block text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('exam.take.maksimal_toleransi_3_kali_sebelum_ujian', 'Maksimal toleransi: 3 kali sebelum ujian berisiko dievaluasi pengawas.')) ?></span>
        </div>
        <button type="button" onclick="dismissCheatWarning()" 
                class="w-full rounded-xl bg-rose-600 hover:bg-rose-500 py-3 text-xs font-extrabold text-white shadow-lg shadow-rose-500/30 transition cursor-pointer">
            <?= htmlspecialchars(__t('exam.take.saya_mengerti_kembali_ke_lembar_ujian', 'Saya Mengerti & Kembali ke Lembar Ujian')) ?>
        </button>
    </div>
</div>

<!-- MODAL LOCKDOWN MAKSIMAL PELANGGARAN -->
<div id="lockedModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/90 backdrop-blur-lg p-4 animate-in fade-in duration-300">
    <div class="max-w-md w-full rounded-3xl border border-rose-500 bg-slate-900 p-7 shadow-2xl text-center space-y-5">
        <div class="inline-flex h-20 w-20 items-center justify-center rounded-3xl bg-rose-500/20 border border-rose-500/40 text-3xl text-rose-400 animate-pulse">
            <i class="fa-solid fa-lock"></i>
        </div>
        <div class="space-y-2">
            <span class="inline-flex items-center gap-1.5 rounded-full border border-rose-500 bg-rose-500/20 px-3.5 py-1 text-xs font-black text-rose-300 uppercase tracking-widest">
                <?= htmlspecialchars(__t('exam.take.ujian_dikunci_pengawas', 'UJIAN DIKUNCI PENGAWAS')) ?>
            </span>
            <h3 class="text-xl font-black text-white"><?= htmlspecialchars(__t('exam.take.batas_pelanggaran_terlampaui', 'Batas Pelanggaran Terlampaui!')) ?></h3>
            <p class="text-xs text-slate-300 leading-relaxed">
                <?= htmlspecialchars(__t('exam.take.anda_terdeteksi_melakukan_tindakan', 'Anda terdeteksi melakukan tindakan kecurangan/berpindah tab sebanyak')) ?> <strong class="text-rose-400"><?= htmlspecialchars(__t('exam.take.3_kali', '3 kali')) ?></strong><?= htmlspecialchars(__t('exam.take.seluruh_lembar_jawaban_anda_otomatis', '. Seluruh lembar jawaban Anda otomatis disimpan dan dikumpulkan ke Guru Pengawas dengan status')) ?> <em><?= htmlspecialchars(__t('exam.common.terkunci', 'Terkunci')) ?></em>.
            </p>
        </div>
        <div class="p-3 rounded-2xl bg-rose-950/40 border border-rose-500/30 text-xs text-rose-300 font-mono">
            <?= htmlspecialchars(__t('exam.take.mengumpulkan_jawaban_otomatis_dalam', 'Mengumpulkan jawaban otomatis dalam')) ?> <span id="lockCountdown" class="font-bold text-white text-sm">3</span> <?= htmlspecialchars(__t('exam.take.detik', 'detik...')) ?>
        </div>
    </div>
</div>

<div class="max-w-7xl mx-auto space-y-6">

    <!-- Sticky Exam Information & Timer Bar -->
    <div class="sticky top-20 z-30 rounded-3xl border border-white/15 bg-slate-900/95 backdrop-blur p-4 sm:p-5 shadow-2xl">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <div class="flex flex-wrap items-center gap-2 mb-1">
                    <span class="inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-bold <?= $cat_info['badge'] ?>">
                        <span><?= $cat_info['icon'] ?></span>
                        <span><?= htmlspecialchars($cat_info['label']) ?></span>
                    </span>
                    <span class="text-xs text-slate-400 font-semibold"><?= htmlspecialchars($exam['subject']) ?></span>
                    <?php if (!empty($exam['education_level'])): ?>
                        <span class="text-[10px] text-emerald-300 font-bold bg-emerald-500/10 border border-emerald-500/30 px-2 py-0.5 rounded-full">
                            <?= htmlspecialchars(getExamLevelLabel($exam['education_level'])) ?>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($exam['randomize_questions'])): ?>
                        <span class="text-[10px] text-cyan-300 font-bold bg-cyan-500/10 border border-cyan-500/30 px-1.5 py-0.5 rounded">
                            <i class="fa-solid fa-shuffle mr-1"></i><?= htmlspecialchars(__t('exam.common.acak', 'Acak')) ?>
                        </span>
                    <?php endif; ?>
                    <!-- Autosave Status Badge -->
                    <span id="autosaveBadge" class="text-[10px] text-emerald-400 font-semibold bg-emerald-500/10 border border-emerald-500/30 px-2 py-0.5 rounded-full flex items-center gap-1 transition-opacity duration-300">
                        <i class="fa-solid fa-floppy-disk mr-1"></i><span><?= htmlspecialchars(__t('exam.take.autosave_aktif', 'Autosave Aktif')) ?></span>
                    </span>
                    <!-- Fullscreen Lock Toggle -->
                    <button type="button" onclick="toggleFullScreen()" id="fsBtn" class="text-[10px] text-purple-300 font-bold bg-purple-500/10 border border-purple-500/30 px-2 py-0.5 rounded-full flex items-center gap-1 hover:bg-purple-500/20 transition cursor-pointer">
                        <i class="fa-solid fa-expand"></i><span id="fsText"><?= htmlspecialchars(__t('exam.take.layar_penuh', 'Layar Penuh')) ?></span>
                    </button>
                    <!-- Proctoring Anti-Cheat HUD Badge -->
                    <span id="proctorBadge" class="text-[10px] text-emerald-400 font-bold bg-emerald-500/10 border border-emerald-500/30 px-2 py-0.5 rounded-full flex items-center gap-1">
                        <i class="fa-solid fa-shield-halved"></i><span id="proctorText"><?= htmlspecialchars(__t('exam.take.anti_cheat_0_3', 'Anti-Cheat: 0 / 3')) ?></span>
                    </span>
                </div>
                <div class="flex items-center gap-3">
                    <h1 class="text-base sm:text-lg font-bold text-white line-clamp-1">
                        <?= htmlspecialchars($exam['title']) ?>
                    </h1>
                    <!-- Ukuran Teks (Font Size Scaler untuk SD s/d SMA) -->
                    <div class="hidden sm:inline-flex items-center gap-1 bg-white/5 border border-white/10 rounded-xl p-0.5 text-xs">
                        <span class="text-[10px] text-slate-400 font-semibold px-1.5"><i class="fa-solid fa-font mr-1"></i><?= htmlspecialchars(__t('exam.take.teks', 'Teks:')) ?></span>
                        <button type="button" onclick="setFontSize('sm')" id="fontBtnSm" class="px-2 py-0.5 rounded-lg text-slate-400 hover:text-white hover:bg-white/10 font-bold transition text-xs"><?= htmlspecialchars(__t('exam.take.a', 'A-')) ?></button>
                        <button type="button" onclick="setFontSize('base')" id="fontBtnBase" class="px-2 py-0.5 rounded-lg bg-blue-600 text-white font-bold transition text-xs"><?= htmlspecialchars(__t('exam.common.a', 'A')) ?></button>
                        <button type="button" onclick="setFontSize('lg')" id="fontBtnLg" class="px-2 py-0.5 rounded-lg text-slate-400 hover:text-white hover:bg-white/10 font-bold transition text-xs"><?= htmlspecialchars(__t('exam.take.a_2', 'A+')) ?></button>
                    </div>
                </div>
            </div>

            <!-- Timer / Flexible Mode Badge -->
            <div class="flex items-center gap-3">
                <?php if ($is_timed): ?>
                    <div class="flex items-center gap-2 rounded-2xl border border-amber-500/40 bg-amber-500/10 px-4 py-2 text-amber-300 shadow-inner">
                        <span class="text-base text-amber-400 animate-pulse"><i class="fa-regular fa-clock"></i></span>
                        <div>
                            <span class="block text-[10px] uppercase tracking-wider text-amber-400/80 font-bold"><?= htmlspecialchars(__t('exam.take.sisa_waktu', 'Sisa Waktu:')) ?></span>
                            <span id="countdownDisplay" class="text-lg font-extrabold tracking-wider font-mono">
                                --:--
                            </span>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="flex items-center gap-2 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-3.5 py-2 text-emerald-300">
                        <span class="text-base text-emerald-400"><i class="fa-solid fa-bolt"></i></span>
                        <div>
                            <span class="block text-[10px] uppercase tracking-wider font-bold"><?= htmlspecialchars(__t('exam.take.mode_fleksibel', 'Mode Fleksibel')) ?></span>
                            <span class="text-xs font-semibold text-emerald-200"><?= htmlspecialchars(__t('exam.take.tanpa_batas_waktu', 'Tanpa Batas Waktu')) ?></span>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Tombol Pintas Selesai -->
                <button type="button" onclick="triggerSubmit()" 
                        class="inline-flex items-center gap-1.5 rounded-2xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2.5 text-xs font-extrabold text-white shadow-lg shadow-emerald-500/25 transition cursor-pointer shrink-0">
                    <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('exam.common.kumpulkan', 'Kumpulkan')) ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Alert Sesi Remedial (Jika Sedang Remedial) -->
    <?php if ($is_remedial_attempt): ?>
        <div class="rounded-3xl border border-amber-500/40 bg-gradient-to-r from-amber-950/50 to-slate-900 p-5 text-amber-200 shadow-xl flex items-start gap-3.5">
            <span class="text-xl text-amber-400 mt-0.5"><i class="fa-solid fa-rotate"></i></span>
            <div class="text-xs sm:text-sm">
                <strong class="text-white block font-bold text-sm"><?= htmlspecialchars(__t('exam.take.anda_sedang_mengerjakan_sesi_remedial', 'Anda Sedang Mengerjakan Sesi Remedial')) ?></strong>
                <span><?= htmlspecialchars(__t('exam.take.nilai_ujian_sebelumnya', 'Nilai ujian sebelumnya:')) ?> <strong class="text-rose-400"><?= number_format($existing_submission['score'], 0) ?></strong><?= htmlspecialchars(__t('exam.take.target_standar_kkm', '. Target standar KKM:')) ?> <strong class="text-emerald-400"><?= $exam['passing_grade'] ?></strong><?= htmlspecialchars(__t('exam.take.nilai_baru_hasil_remedial_akan', '. Nilai baru hasil remedial akan memperbarui rekap nilai Anda.')) ?></span>
            </div>
        </div>
    <?php endif; ?>

    <!-- GRID 2 KOLOM: LEMBAR SOAL 1-PER-LAYAR (KIRI) & PALET NOMOR CBT (KANAN) -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">

        <!-- KOLOM KIRI: LEMBAR SOAL 1-PER-LAYAR (8 Kolom) -->
        <div class="lg:col-span-8 space-y-5" id="examQuestionContainer">

            <!-- Bar Ringkas Status Soal Saat Ini -->
            <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-3.5 text-xs text-slate-300 flex items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <span class="flex h-6 w-6 items-center justify-center rounded-lg bg-blue-600/30 text-blue-400 font-mono font-bold text-xs">
                        <i class="fa-solid fa-clipboard-question"></i>
                    </span>
                    <span><?= htmlspecialchars(__t('exam.take.menampilkan_soal_no', 'Menampilkan Soal No.')) ?> <strong id="currentQuestionNumDisplay" class="text-white font-mono text-sm">1</strong> <?= htmlspecialchars(__t('exam.common.dari', 'dari')) ?> <strong class="text-white font-mono"><?= $total_q ?></strong></span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('exam.common.kkm', 'KKM:')) ?> <strong class="text-white"><?= $exam['passing_grade'] ?></strong></span>
                </div>
            </div>

            <div id="examConnectivityNotice" class="hidden rounded-xl border border-amber-500/40 bg-amber-950/40 px-4 py-3 text-xs leading-relaxed text-amber-100" role="alert" aria-live="assertive">
                <?= htmlspecialchars(__t('exam.take.koneksi_ke_server_terputus_jawaban', 'Koneksi ke server terputus. Jawaban terakhir tersimpan di perangkat, tetapi pengerjaan dan pengumpulan dijeda sampai koneksi pulih. Waktu ujian tetap mengikuti server.')) ?>
            </div>

            <!-- Formulir Pengerjaan Soal (1 Soal per Layar Slide CBT) -->
            <form id="examForm" method="POST" action="exam_take.php?id=<?= $exam['id'] ?>" class="space-y-5 select-none">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="submit_answers">
                <input type="hidden" name="violation_count" id="violationCountInput" value="0">
                <input type="hidden" name="is_locked" id="isLockedInput" value="0">

                <?php foreach ($questions as $idx => $q): 
                    $qid = (int) $q['id'];
                    $q_type = $q['question_type'] ?? 'multiple_choice';
                    $max_pts = !empty($q['max_score']) ? (float)$q['max_score'] : 10;
                ?>
                    <div id="soal-<?= $idx + 1 ?>" class="question-slide <?= $idx === 0 ? '' : 'hidden' ?> rounded-3xl border border-white/10 bg-slate-900/90 p-6 sm:p-8 shadow-2xl space-y-6 transition-all" data-index="<?= $idx + 1 ?>" data-qid="<?= $qid ?>">
                        
                        <!-- Header Nomor & Tombol Ragu-Ragu -->
                        <div class="flex items-center justify-between gap-4 border-b border-white/5 pb-4">
                            <div class="flex flex-wrap items-center gap-2 sm:gap-3">
                                <span class="flex h-9 w-9 items-center justify-center rounded-2xl bg-blue-600 text-white text-sm font-black shrink-0 shadow-lg shadow-blue-500/30 font-mono">
                                    <?= $idx + 1 ?>
                                </span>
                                <div>
                                    <span class="text-xs text-slate-400 font-semibold block"><?= htmlspecialchars(__t('exam.take.soal_no', 'Soal No.')) ?> <?= $idx + 1 ?> <?= htmlspecialchars(__t('exam.common.dari', 'dari')) ?> <?= $total_q ?></span>
                                    <span class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-extrabold <?= getExamQuestionTypeBadge($q_type) ?>">
                                        <?= htmlspecialchars(getExamQuestionTypeLabel($q_type)) ?> <?= htmlspecialchars(__t('exam.take.maks', '(Maks.')) ?> <?= (int)$max_pts ?> <?= htmlspecialchars(__t('exam.common.poin_3', 'Poin)')) ?>
                                    </span>
                                </div>
                            </div>

                            <!-- Checkbox / Tombol Ragu-Ragu -->
                            <label class="inline-flex items-center gap-2 text-xs font-bold cursor-pointer rounded-xl border border-amber-500/30 bg-amber-500/10 px-3.5 py-2 text-amber-300 hover:bg-amber-500/20 transition shrink-0">
                                <input type="checkbox" 
                                       id="doubt-<?= $idx + 1 ?>" 
                                       onchange="toggleDoubt(<?= $idx + 1 ?>, <?= $qid ?>)" 
                                       class="h-4 w-4 rounded border-white/20 bg-slate-950 text-amber-500 focus:ring-amber-400 cursor-pointer">
                                <span><i class="fa-regular fa-flag mr-1"></i><?= htmlspecialchars(__t('exam.common.ragu_ragu', 'Ragu-Ragu')) ?></span>
                            </label>
                        </div>

                        <!-- Audio Listening Player (Jika Ada Audio) -->
                        <?php if (!empty($q['audio_url'])): ?>
                            <div class="rounded-2xl border border-sky-500/30 bg-sky-950/30 p-3.5 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 shadow-inner">
                                <div class="flex items-center gap-2.5">
                                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-sky-500/20 text-sky-300 text-lg border border-sky-500/30">
                                        <i class="fa-solid fa-headphones"></i>
                                    </span>
                                    <div>
                                        <span class="text-xs font-bold text-white block"><?= htmlspecialchars(__t('exam.take.audio_listening_pemahaman_menyimak', 'Audio Listening / Pemahaman Menyimak')) ?></span>
                                        <span class="text-[11px] text-sky-300/80"><?= htmlspecialchars(__t('exam.take.dengarkan_audio_dengan_saksama_untuk', 'Dengarkan audio dengan saksama untuk menjawab pertanyaan berikut.')) ?></span>
                                    </div>
                                </div>
                                <audio controls controlsList="nodownload" class="w-full sm:w-72 h-10 rounded-xl bg-slate-900 shadow">
                                    <source src="<?= htmlspecialchars(resolveAssetUrl($q['audio_url'], '../../')) ?>" type="audio/mpeg">
                                    <?= htmlspecialchars(__t('exam.take.browser_anda_tidak_mendukung_pemutar_audio', 'Browser Anda tidak mendukung pemutar audio.')) ?>
                                </audio>
                            </div>
                        <?php endif; ?>

                        <!-- Teks Soal (KaTeX Auto-rendered) -->
                        <div class="font-size-target font-medium text-white leading-relaxed tracking-wide">
                            <?= nl2br(htmlspecialchars($q['question_text'])) ?>
                        </div>

                        <!-- Gambar Pendukung Soal (Jika Ada) -->
                        <?php if (!empty($q['image_url'])): ?>
                            <div class="pt-1">
                                <div class="inline-block rounded-2xl overflow-hidden border border-white/15 bg-black/40 p-2 shadow-lg max-w-full">
                                    <img src="<?= htmlspecialchars(resolveAssetUrl($q['image_url'], '../../')) ?>" 
                                         alt="Gambar Pendukung Soal <?= $idx + 1 ?>" 
                                         class="max-h-72 w-auto rounded-xl object-contain hover:scale-[1.02] transition-transform duration-300">
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- AREA INPUT JAWABAN BERDASARKAN TIPE SOAL -->
                        <?php if ($q_type === 'essay'): ?>
                            <!-- Kolom Jawaban Esai / Uraian Siswa -->
                            <div class="space-y-2 pt-1">
                                <div class="flex items-center justify-between text-xs text-slate-400 font-semibold">
                                    <label for="essay-<?= $qid ?>" class="flex items-center gap-1.5 text-purple-400 font-bold">
                                        <i class="fa-solid fa-pen-fancy"></i> <?= htmlspecialchars(__t('exam.take.tulis_jawaban_uraian_lengkap_anda', 'Tulis Jawaban / Uraian Lengkap Anda:')) ?>
                                    </label>
                                    <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('exam.take.tersimpan_otomatis_saat_anda_mengetik', 'Tersimpan otomatis saat Anda mengetik')) ?></span>
                                </div>
                                <textarea name="answers[<?= $qid ?>]" 
                                          id="essay-<?= $qid ?>" 
                                          rows="6" 
                                          placeholder="<?= htmlspecialchars(__t('exam.take.ketik_uraian_jawaban_secara_jelas_dan', 'Ketik uraian jawaban secara jelas dan terstruktur di sini...'), ENT_QUOTES, 'UTF-8') ?>" 
                                          oninput="onTextInput(<?= $idx + 1 ?>, <?= $qid ?>, this.value)"
                                          class="w-full rounded-2xl border border-white/10 bg-slate-950 p-4 text-sm text-white placeholder-slate-500 focus:border-purple-500 focus:outline-none focus:ring-2 focus:ring-purple-500/20 leading-relaxed font-sans"></textarea>
                            </div>

                        <?php elseif ($q_type === 'short_answer'): ?>
                            <!-- Kolom Jawaban Isian Singkat -->
                            <div class="space-y-2 pt-1">
                                <div class="flex items-center justify-between text-xs text-slate-400 font-semibold">
                                    <label for="short-<?= $qid ?>" class="flex items-center gap-1.5 text-cyan-400 font-bold">
                                        <i class="fa-solid fa-i-cursor"></i> <?= htmlspecialchars(__t('exam.take.tulis_jawaban_singkat', 'Tulis Jawaban Singkat:')) ?>
                                    </label>
                                    <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('exam.take.ketik_kata_istilah_angka_yang_tepat', 'Ketik kata/istilah/angka yang tepat')) ?></span>
                                </div>
                                <input type="text" 
                                       name="answers[<?= $qid ?>]" 
                                       id="short-<?= $qid ?>" 
                                       placeholder="<?= htmlspecialchars(__t('exam.take.ketik_jawaban_singkat_di_sini', 'Ketik jawaban singkat di sini...'), ENT_QUOTES, 'UTF-8') ?>" 
                                       autocomplete="off"
                                       oninput="onTextInput(<?= $idx + 1 ?>, <?= $qid ?>, this.value)"
                                       class="w-full rounded-2xl border border-white/10 bg-slate-950 px-4 py-3.5 text-sm text-white placeholder-slate-500 focus:border-cyan-500 focus:outline-none focus:ring-2 focus:ring-cyan-500/20 font-sans">
                            </div>

                        <?php elseif ($q_type === 'true_false'): ?>
                            <!-- Opsi Benar / Salah (True / False) -->
                            <div class="space-y-3 pt-1">
                                <div class="text-xs text-slate-400 font-semibold">
                                    <?= htmlspecialchars(__t('exam.take.tentukan_pernyataan_di_atas_apakah', 'Tentukan pernyataan di atas apakah bernilai Benar atau Salah:')) ?>
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <!-- Pilihan Benar -->
                                    <label class="flex items-center gap-3.5 rounded-2xl border border-white/10 bg-white/5 p-4 hover:border-emerald-500 hover:bg-emerald-500/10 transition cursor-pointer group">
                                        <input type="radio" 
                                               name="answers[<?= $qid ?>]" 
                                               id="opt-<?= $qid ?>-B"
                                               value="B" 
                                               class="h-5 w-5 text-emerald-600 bg-slate-800 border-white/20 focus:ring-emerald-500 cursor-pointer"
                                               onchange="onAnswerSelected(<?= $idx + 1 ?>, <?= $qid ?>, 'B')">
                                        <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-300 font-black text-sm group-hover:bg-emerald-600 group-hover:text-white transition">
                                            <i class="fa-solid fa-check"></i>
                                        </span>
                                        <span class="text-sm font-bold text-white">
                                            <?= htmlspecialchars(__t('exam.take.benar', 'BENAR')) ?>
                                        </span>
                                    </label>

                                    <!-- Pilihan Salah -->
                                    <label class="flex items-center gap-3.5 rounded-2xl border border-white/10 bg-white/5 p-4 hover:border-rose-500 hover:bg-rose-500/10 transition cursor-pointer group">
                                        <input type="radio" 
                                               name="answers[<?= $qid ?>]" 
                                               id="opt-<?= $qid ?>-S"
                                               value="S" 
                                               class="h-5 w-5 text-rose-600 bg-slate-800 border-white/20 focus:ring-rose-500 cursor-pointer"
                                               onchange="onAnswerSelected(<?= $idx + 1 ?>, <?= $qid ?>, 'S')">
                                        <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-rose-500/20 text-rose-300 font-black text-sm group-hover:bg-rose-600 group-hover:text-white transition">
                                            <i class="fa-solid fa-xmark"></i>
                                        </span>
                                        <span class="text-sm font-bold text-white">
                                            <?= htmlspecialchars(__t('exam.take.salah', 'SALAH')) ?>
                                        </span>
                                    </label>
                                </div>
                            </div>

                        <?php elseif ($q_type === 'matching'): ?>
                            <!-- Soal Menjodohkan (Matching Pasangan Respon AKM) -->
                            <div class="space-y-3 pt-1">
                                <div class="rounded-xl border border-teal-500/30 bg-teal-500/10 p-2.5 text-xs text-teal-300 flex items-center gap-2">
                                    <i class="fa-solid fa-link text-teal-400"></i>
                                    <span><strong><?= htmlspecialchars(__t('exam.take.model_asesmen_menjodohkan_akm', 'Model Asesmen Menjodohkan (AKM):')) ?></strong> <?= htmlspecialchars(__t('exam.take.pasangkan_setiap_premis_di_kolom_kiri', 'Pasangkan setiap premis di kolom kiri dengan respon pilihan yang tepat di kolom kanan.')) ?></span>
                                </div>
                                <?php
                                $raw_pairs = [];
                                foreach (['A', 'B', 'C', 'D', 'E'] as $m_let) {
                                    $f_val = trim((string)($q['option_' . strtolower($m_let)] ?? ''));
                                    if ($f_val !== '') {
                                        $raw_pairs[$m_let] = $f_val;
                                    }
                                }
                                $premises = [];
                                $responses_pool = [];
                                foreach ($raw_pairs as $m_let => $pair_text) {
                                    if (strpos($pair_text, '=') !== false) {
                                        list($prem, $resp) = explode('=', $pair_text, 2);
                                    } elseif (strpos($pair_text, ':') !== false) {
                                        list($prem, $resp) = explode(':', $pair_text, 2);
                                    } else {
                                        $prem = $pair_text;
                                        $resp = 'Respon ' . $m_let;
                                    }
                                    $premises[$m_let] = trim($prem);
                                    $responses_pool[$m_let] = trim($resp);
                                }
                                $shuffled_resp_keys = array_keys($responses_pool);
                                if (!empty($exam['shuffle_options'])) {
                                    mt_srand($exam_id * 7771 + $user_id * 13 + $qid);
                                    for ($ri = count($shuffled_resp_keys) - 1; $ri > 0; $ri--) {
                                        $rj = mt_rand(0, $ri);
                                        $rtmp = $shuffled_resp_keys[$ri];
                                        $shuffled_resp_keys[$ri] = $shuffled_resp_keys[$rj];
                                        $shuffled_resp_keys[$rj] = $rtmp;
                                    }
                                    mt_srand();
                                }
                                ?>
                                <div class="space-y-3">
                                    <?php foreach ($premises as $p_key => $p_text): ?>
                                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 p-3.5 rounded-2xl border border-white/10 bg-slate-950">
                                            <div class="flex items-center gap-3">
                                                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-teal-500/20 text-xs font-black text-teal-300 font-mono">
                                                    <?= $p_key ?>
                                                </span>
                                                <span class="font-size-target text-sm font-medium text-white">
                                                    <?= htmlspecialchars($p_text) ?>
                                                </span>
                                            </div>
                                            <div class="sm:w-72">
                                                <select name="answers[<?= $qid ?>][<?= $p_key ?>]" 
                                                        id="matching-<?= $qid ?>-<?= $p_key ?>"
                                                        onchange="onMatchingChange(<?= $idx + 1 ?>, <?= $qid ?>)"
                                                        class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none">
                                                    <option value=""><?= htmlspecialchars(__t('exam.take.pilih_pasangan', '-- Pilih Pasangan --')) ?></option>
                                                    <?php foreach ($shuffled_resp_keys as $r_idx => $r_key): ?>
                                                        <option value="<?= $r_key ?>">
                                                            <?= ($r_idx + 1) ?>. <?= htmlspecialchars($responses_pool[$r_key]) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                        <?php elseif ($q_type === 'multiple_choice_complex'): ?>
                            <!-- Pilihan Ganda Kompleks (AKM Multi-select Checkbox) -->
                            <div class="space-y-3 pt-1">
                                <div class="rounded-xl border border-indigo-500/30 bg-indigo-500/10 p-2.5 text-xs text-indigo-300 flex items-center gap-2">
                                    <i class="fa-solid fa-circle-check"></i>
                                    <span><strong><?= htmlspecialchars(__t('exam.take.model_asesmen_nasional_akm', 'Model Asesmen Nasional (AKM):')) ?></strong> <?= htmlspecialchars(__t('exam.take.anda_dapat_mencentang_satu_atau_lebih', 'Anda dapat mencentang satu atau lebih dari satu pilihan jawaban yang benar.')) ?></span>
                                </div>
                                <div class="space-y-2.5">
                                    <?php 
                                    $raw_options = [
                                        'A' => $q['option_a'],
                                        'B' => $q['option_b'],
                                        'C' => $q['option_c'],
                                        'D' => $q['option_d'],
                                    ];
                                    if (!empty($q['option_e'])) {
                                        $raw_options['E'] = $q['option_e'];
                                    }
                                    $display_options = [];
                                    if (!empty($exam['shuffle_options'])) {
                                        mt_srand($exam_id * 31337 + $user_id * 17 + $qid);
                                        $keys = array_keys($raw_options);
                                        for ($si = count($keys) - 1; $si > 0; $si--) {
                                            $sj = mt_rand(0, $si);
                                            $stmp = $keys[$si]; $keys[$si] = $keys[$sj]; $keys[$sj] = $stmp;
                                        }
                                        mt_srand();
                                        $disp_letters = ['A', 'B', 'C', 'D', 'E'];
                                        foreach ($keys as $ki => $orig_k) {
                                            $display_options[$disp_letters[$ki]] = [
                                                'orig_key' => $orig_k,
                                                'text'     => $raw_options[$orig_k]
                                            ];
                                        }
                                    } else {
                                        foreach ($raw_options as $orig_k => $opt_text) {
                                            $display_options[$orig_k] = [
                                                'orig_key' => $orig_k,
                                                'text'     => $opt_text
                                            ];
                                        }
                                    }
                                    ?>
                                    <?php foreach ($display_options as $disp_key => $opt_data): 
                                        $orig_key = $opt_data['orig_key'];
                                        $opt_text = $opt_data['text'];
                                    ?>
                                        <label class="flex items-center gap-3.5 rounded-2xl border border-white/5 bg-white/5 p-3.5 sm:p-4 hover:border-indigo-500/50 hover:bg-indigo-500/5 transition cursor-pointer group">
                                            <input type="checkbox" 
                                                   name="answers[<?= $qid ?>][]" 
                                                   id="opt-complex-<?= $qid ?>-<?= $orig_key ?>"
                                                   value="<?= $orig_key ?>" 
                                                   class="h-4 w-4 text-indigo-600 bg-slate-800 border-white/20 rounded focus:ring-indigo-500 cursor-pointer"
                                                   onchange="onComplexAnswerChange(<?= $idx + 1 ?>, <?= $qid ?>)">
                                            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-white/10 text-xs font-black text-slate-300 group-hover:bg-indigo-600 group-hover:text-white transition font-mono">
                                                <?= $disp_key ?>
                                            </span>
                                            <span class="font-size-target text-slate-200 group-hover:text-white transition">
                                                <?= htmlspecialchars($opt_text) ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                        <?php else: ?>
                            <!-- Pilihan Ganda Tunggal (Opsi A - E) -->
                            <div class="space-y-2.5 pt-1">
                                <?php 
                                $raw_options = [
                                    'A' => $q['option_a'],
                                    'B' => $q['option_b'],
                                    'C' => $q['option_c'],
                                    'D' => $q['option_d'],
                                ];
                                if (!empty($q['option_e'])) {
                                    $raw_options['E'] = $q['option_e'];
                                }
                                $display_options = [];
                                if (!empty($exam['shuffle_options'])) {
                                    mt_srand($exam_id * 31337 + $user_id * 17 + $qid);
                                    $keys = array_keys($raw_options);
                                    for ($si = count($keys) - 1; $si > 0; $si--) {
                                        $sj = mt_rand(0, $si);
                                        $stmp = $keys[$si]; $keys[$si] = $keys[$sj]; $keys[$sj] = $stmp;
                                    }
                                    mt_srand();
                                    $disp_letters = ['A', 'B', 'C', 'D', 'E'];
                                    foreach ($keys as $ki => $orig_k) {
                                        $display_options[$disp_letters[$ki]] = [
                                            'orig_key' => $orig_k,
                                            'text'     => $raw_options[$orig_k]
                                        ];
                                    }
                                } else {
                                    foreach ($raw_options as $orig_k => $opt_text) {
                                        $display_options[$orig_k] = [
                                            'orig_key' => $orig_k,
                                            'text'     => $opt_text
                                        ];
                                    }
                                }
                                ?>
                                <?php foreach ($display_options as $disp_key => $opt_data): 
                                    $orig_key = $opt_data['orig_key'];
                                    $opt_text = $opt_data['text'];
                                ?>
                                    <label class="flex items-center gap-3.5 rounded-2xl border border-white/5 bg-white/5 p-3.5 sm:p-4 hover:border-blue-500/50 hover:bg-blue-500/5 transition cursor-pointer group">
                                        <input type="radio" 
                                               name="answers[<?= $qid ?>]" 
                                               id="opt-<?= $qid ?>-<?= $orig_key ?>"
                                               value="<?= $orig_key ?>" 
                                               class="h-4 w-4 text-blue-600 bg-slate-800 border-white/20 focus:ring-blue-500 cursor-pointer"
                                               onchange="onAnswerSelected(<?= $idx + 1 ?>, <?= $qid ?>, '<?= $orig_key ?>')">
                                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-white/10 text-xs font-black text-slate-300 group-hover:bg-blue-600 group-hover:text-white transition font-mono">
                                            <?= $disp_key ?>
                                        </span>
                                        <span class="font-size-target text-slate-200 group-hover:text-white transition">
                                            <?= htmlspecialchars($opt_text) ?>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Navigasi Bawah Antar Soal (Prev / Ragu / Next) -->
                        <div class="flex items-center justify-between border-t border-white/5 pt-5 text-xs font-semibold">
                            <?php if ($idx > 0): ?>
                                <button type="button" onclick="navigateQuestion(-1)" 
                                        class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-slate-300 hover:text-white transition cursor-pointer inline-flex items-center gap-1.5">
                                    <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.soal_sebelumnya', 'Soal Sebelumnya')) ?>
                                </button>
                            <?php else: ?>
                                <button type="button" disabled 
                                        class="rounded-xl border border-white/5 bg-white/5 px-4 py-2.5 text-slate-600 cursor-not-allowed inline-flex items-center gap-1.5 opacity-50">
                                    <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('exam.common.soal_sebelumnya', 'Soal Sebelumnya')) ?>
                                </button>
                            <?php endif; ?>

                            <!-- Tombol Toggle Ragu-Ragu di Footer -->
                            <button type="button" onclick="toggleDoubtCurrent()" 
                                    class="rounded-xl border border-amber-500/40 bg-amber-500/10 hover:bg-amber-500/20 text-amber-300 px-4 py-2.5 transition cursor-pointer inline-flex items-center gap-1.5">
                                <i class="fa-regular fa-flag"></i> <span class="doubtBtnText"><?= htmlspecialchars(__t('exam.take.tandai_ragu_ragu', 'Tandai Ragu-Ragu')) ?></span>
                            </button>

                            <?php if ($idx < $total_q - 1): ?>
                                <button type="button" onclick="navigateQuestion(1)" 
                                        class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-white font-bold transition cursor-pointer inline-flex items-center gap-1.5 shadow-md shadow-blue-500/20">
                                    <?= htmlspecialchars(__t('exam.take.soal_berikutnya', 'Soal Berikutnya')) ?> <i class="fa-solid fa-arrow-right"></i>
                                </button>
                            <?php else: ?>
                                <button type="button" onclick="triggerSubmit()" 
                                        class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2.5 text-white font-extrabold transition cursor-pointer inline-flex items-center gap-1.5 shadow-lg shadow-emerald-500/25">
                                    <?= htmlspecialchars(__t('exam.take.periksa_kumpulkan', 'Periksa & Kumpulkan')) ?> <i class="fa-solid fa-check"></i>
                                </button>
                            <?php endif; ?>
                        </div>

                    </div>
                <?php endforeach; ?>

                <!-- Bottom Actions Bar Ringkasan -->
                <div class="rounded-3xl border border-white/10 bg-slate-900/90 p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shadow-2xl">
                    <div>
                        <span class="text-xs text-slate-400 block"><?= htmlspecialchars(__t('exam.take.selesai_menjawab_semua_butir_soal', 'Selesai menjawab semua butir soal?')) ?></span>
                        <span class="text-xs font-bold text-white"><?= htmlspecialchars(__t('exam.take.pastikan_semua_nomor_telah_dijawab_dan', 'Pastikan semua nomor telah dijawab dan tidak ada yang ragu-ragu.')) ?></span>
                    </div>

                    <div class="flex items-center gap-3">
                        <a href="exams.php" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('exam.take.apakah_anda_yakin_ingin_keluar_pastikan', 'Apakah Anda yakin ingin keluar? Pastikan lembar ujian telah dikumpulkan.')), ENT_QUOTES, 'UTF-8') ?>);" 
                           class="rounded-xl px-4 py-2 text-xs font-semibold text-slate-400 hover:bg-white/5 transition">
                            <?= htmlspecialchars(__t('logout', 'Keluar')) ?>
                        </a>
                        <button type="submit" onclick="return confirmSubmit();" 
                                class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2.5 text-xs font-extrabold text-white shadow-lg shadow-emerald-500/25 transition cursor-pointer inline-flex items-center gap-2">
                            <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('exam.take.kumpulkan_jawaban_ujian', 'Kumpulkan Jawaban Ujian')) ?>
                        </button>
                    </div>
                </div>

            </form>

        </div>

        <!-- KOLOM KANAN: PALET NOMOR CBT INTERAKTIF (4 Kolom) -->
        <div class="lg:col-span-4 sticky top-44 space-y-4">

            <div class="rounded-3xl border border-white/10 bg-slate-900/90 p-5 space-y-4 shadow-2xl backdrop-blur-xl">
                <!-- Palette Header & Ringkasan -->
                <div class="flex items-center justify-between border-b border-white/10 pb-3">
                    <h3 class="text-sm font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-table-cells text-blue-400"></i> <?= htmlspecialchars(__t('exam.take.palet_nomor_soal', 'Palet Nomor Soal')) ?>
                    </h3>
                    <span class="text-xs font-bold text-blue-400 font-mono"><?= htmlspecialchars(__t('exam.common.total', 'Total')) ?> <?= $total_q ?></span>
                </div>

                <!-- Status Counters -->
                <div class="grid grid-cols-3 gap-2 text-center text-xs">
                    <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-2.5">
                        <span class="block text-[10px] uppercase tracking-wider text-emerald-400 font-bold"><?= htmlspecialchars(__t('exam.take.terjawab', 'Terjawab')) ?></span>
                        <span id="countAnswered" class="text-lg font-black text-white font-mono">0</span>
                    </div>
                    <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-2.5">
                        <span class="block text-[10px] uppercase tracking-wider text-amber-400 font-bold"><?= htmlspecialchars(__t('exam.common.ragu', 'Ragu')) ?></span>
                        <span id="countDoubt" class="text-lg font-black text-white font-mono">0</span>
                    </div>
                    <div class="rounded-2xl border border-white/5 bg-white/5 p-2.5">
                        <span class="block text-[10px] uppercase tracking-wider text-slate-400 font-bold"><?= htmlspecialchars(__t('exam.common.belum', 'Belum')) ?></span>
                        <span id="countUnanswered" class="text-lg font-black text-white font-mono"><?= $total_q ?></span>
                    </div>
                </div>

                <!-- Petunjuk Warna Palet -->
                <div class="flex items-center justify-center gap-3 text-[10px] text-slate-400 pt-1">
                    <span class="flex items-center gap-1">
                        <span class="h-2.5 w-2.5 rounded-full bg-slate-700 inline-block"></span> <?= htmlspecialchars(__t('exam.common.belum', 'Belum')) ?>
                    </span>
                    <span class="flex items-center gap-1">
                        <span class="h-2.5 w-2.5 rounded-full bg-emerald-600 inline-block"></span> <?= htmlspecialchars(__t('exam.take.dijawab', 'Dijawab')) ?>
                    </span>
                    <span class="flex items-center gap-1">
                        <span class="h-2.5 w-2.5 rounded-full bg-amber-500 inline-block"></span> <?= htmlspecialchars(__t('exam.common.ragu', 'Ragu')) ?>
                    </span>
                </div>

                <!-- Grid Kotak Nomor Soal 1 s.d N -->
                <div class="grid grid-cols-5 gap-2 max-h-[50vh] overflow-y-auto pr-1">
                    <?php for ($n = 1; $n <= $total_q; $n++): ?>
                        <button type="button" 
                                id="palette-btn-<?= $n ?>" 
                                onclick="jumpToQuestion(<?= $n ?>)" 
                                class="h-10 rounded-xl border border-white/10 bg-slate-800 text-xs font-bold text-slate-300 hover:border-blue-500 transition shadow-sm cursor-pointer font-mono <?= $n === 1 ? 'ring-2 ring-blue-400' : '' ?>">
                            <?= $n ?>
                        </button>
                    <?php endfor; ?>
                </div>

                <!-- Tombol Submit di Palette -->
                <div class="pt-2 border-t border-white/10">
                    <button type="button" onclick="triggerSubmit()" 
                            class="w-full inline-flex items-center justify-center gap-2 rounded-2xl bg-emerald-600 hover:bg-emerald-500 py-3 text-xs font-extrabold text-white shadow-lg shadow-emerald-500/20 transition cursor-pointer">
                        <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('exam.take.kumpulkan_ujian', 'Kumpulkan Ujian')) ?>
                    </button>
                </div>

            </div>

        </div>

    </div>

</div>

<!-- SCRIPT AUTOSAVE, NAVIGASI 1 SOAL PER LAYAR CBT & ANTI-CHEAT ENGINE -->
<script>
    const EXAM_ID = <?= $exam_id ?>;
    const USER_ID = <?= $user_id ?>;
    const TOTAL_QUESTIONS = <?= $total_q ?>;
    const DRAFT_KEY = `exam_draft_${EXAM_ID}_${USER_ID}`;
    const SUBMIT_PENDING_KEY = `exam_submit_pending_${EXAM_ID}_${USER_ID}`;
    const VIOLATION_KEY = `exam_violations_${EXAM_ID}_${USER_ID}`;
    const SERVER_SAVED_ANSWERS = <?= json_encode(json_decode($current_session['current_answers'] ?? '{}', true) ?: new stdClass()) ?>;
    const SERVER_SAVED_DOUBTS = <?= json_encode(json_decode($current_session['current_doubts'] ?? '{}', true) ?: new stdClass()) ?>;
    const SERVER_REMAINING_SECONDS = <?= (int)$server_remaining_seconds ?>;
    const SESSION_STATUS = <?= json_encode($current_session['status']) ?>;
    const SERVER_DB_AVAILABLE = <?= isDbConnected() && !($pdo instanceof OfflinePDO) ? 'true' : 'false' ?>;

    const examForm = document.getElementById('examForm');
    const cheatModal = document.getElementById('cheatWarningModal');
    const violationText = document.getElementById('violationCountText');
    const autosaveBadge = document.getElementById('autosaveBadge');

    let currentSlideIndex = 0; // 0-based index
    let answersState = {}; // { qid: 'A' or ['A', 'C'] or 'text' or {A: '1', B: '2'} }
    let doubtsState = {};   // { index1Based: true }
    let lastViolationTime = 0;
    let serverSyncTimeout = null;
    let localDraftAvailable = true;
    let examServerReachable = navigator.onLine;
    let examDbAvailable = SERVER_DB_AVAILABLE;

    function isExamServerAvailable() {
        return navigator.onLine && examServerReachable && examDbAvailable;
    }

    function setExamConnectionState() {
        const offline = !isExamServerAvailable();
        const notice = document.getElementById('examConnectivityNotice');
        notice.classList.toggle('hidden', !offline);
        if (!examDbAvailable) {
            notice.innerText = <?= json_encode(__t('exam.take.database_sekolah_tidak_tersedia_interaksi', 'Database sekolah tidak tersedia. Interaksi ujian dinonaktifkan sementara; draf lokal tetap dipertahankan. Coba lagi setelah layanan pulih.')) ?>;
        } else if (offline) {
            notice.innerText = localDraftAvailable
                ? <?= json_encode(__t('exam.take.koneksi_ke_server_terputus_jawaban_2', 'Koneksi ke server terputus. Jawaban terakhir tersimpan di perangkat, tetapi pengerjaan dan pengumpulan dijeda sampai koneksi pulih. Waktu ujian tetap mengikuti server.')) ?>
                : <?= json_encode(__t('exam.take.koneksi_terputus_dan_penyimpanan_draf', 'Koneksi terputus dan penyimpanan draf lokal gagal. Jangan lanjutkan; hubungi pengawas dan pulihkan koneksi. Waktu ujian tetap mengikuti server.')) ?>;
        }
        examForm.querySelectorAll('input, textarea, select, button').forEach((control) => {
            if (offline) {
                if (!control.hasAttribute('data-offline-disabled')) {
                    control.dataset.offlineWasDisabled = control.disabled ? 'true' : 'false';
                    control.dataset.offlineDisabled = 'true';
                }
                control.disabled = true;
            } else if (control.dataset.offlineDisabled === 'true') {
                control.disabled = control.dataset.offlineWasDisabled === 'true';
                delete control.dataset.offlineWasDisabled;
                delete control.dataset.offlineDisabled;
            }
        });

        if (offline && autosaveBadge) {
            autosaveBadge.innerHTML = localDraftAvailable
                ? (examDbAvailable
                    ? '<i class="fa-solid fa-floppy-disk mr-1"></i><span><?= htmlspecialchars(__t('exam.take.draf_lokal_menunggu_koneksi', 'Draf lokal; menunggu koneksi')) ?></span>'
                    : '<i class="fa-solid fa-triangle-exclamation mr-1"></i><span><?= htmlspecialchars(__t('exam.take.database_tidak_tersedia', 'Database tidak tersedia')) ?></span>')
                : '<i class="fa-solid fa-triangle-exclamation mr-1"></i><span><?= htmlspecialchars(__t('exam.common.draf_lokal_gagal_disimpan', 'Draf lokal gagal disimpan')) ?></span>';
            autosaveBadge.className = localDraftAvailable
                ? 'text-[10px] text-amber-300 font-semibold bg-amber-500/10 border border-amber-500/30 px-2 py-0.5 rounded-full flex items-center gap-1'
                : 'text-[10px] text-rose-300 font-semibold bg-rose-500/10 border border-rose-500/30 px-2 py-0.5 rounded-full flex items-center gap-1';
        }
    }

    window.addEventListener('offline', () => {
        examServerReachable = false;
        setExamConnectionState();
    });
    window.addEventListener('online', () => {
        examServerReachable = false;
        setExamConnectionState();
        syncToServerDebounced();
    });

    function fetchExamServer(url, options) {
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 8000);
        return fetch(url, Object.assign({}, options, { signal: controller.signal }))
            .then(async (response) => {
                let data;
                try {
                    data = await response.json();
                } catch (error) {
                    if (response.status >= 500) {
                        throw new Error(`${<?= json_encode(__t('exam.take.server_gagal_merespons', 'Server gagal merespons (')) ?>}${response.status}).`);
                    }
                    // Respons HTML (mis. redirect ke halaman login karena sesi berakhir)
                    // bukan kegagalan jaringan/DB: alihkan ke login, jangan tampilkan offline.
                    const contentType = response.headers.get('content-type') || '';
                    const landedOnLogin = /login/i.test(response.url || '');
                    if (response.status === 401 || response.status === 403 || (landedOnLogin && contentType.includes('text/html'))) {
                        window.location.href = landedOnLogin ? response.url : '../../auth/login.php';
                        throw new Error(<?= json_encode(__t('exam.take.sesi_berakhir_mengalihkan_ke_halaman_login', 'Sesi berakhir. Mengalihkan ke halaman login...')) ?>);
                    }
                    throw error;
                }
                if (data.db_offline === true || data.status === 'db_offline') return data;
                if (response.status >= 500) throw new Error(`${<?= json_encode(__t('exam.take.server_gagal_merespons', 'Server gagal merespons (')) ?>}${response.status}).`);
                return data;
            })
            .finally(() => clearTimeout(timeoutId));
    }

    // 0. Ukuran Font Switcher (SD s/d SMA)
    function setFontSize(size) {
        const container = document.getElementById('examQuestionContainer');
        if (!container) return;
        container.classList.remove('font-size-sm', 'font-size-base', 'font-size-lg');
        container.classList.add(`font-size-${size}`);

        ['sm', 'base', 'lg'].forEach(s => {
            const btn = document.getElementById(`fontBtn${s.charAt(0).toUpperCase() + s.slice(1)}`);
            if (btn) {
                if (s === size) {
                    btn.className = "px-2 py-0.5 rounded-lg bg-blue-600 text-white font-bold transition text-xs";
                } else {
                    btn.className = "px-2 py-0.5 rounded-lg text-slate-400 hover:text-white hover:bg-white/10 font-bold transition text-xs";
                }
            }
        });
    }

    // 1. Tampilkan Slide Soal Tertentu (1 Soal per Layar)
    function showQuestionSlide(idx0) {
        if (idx0 < 0 || idx0 >= TOTAL_QUESTIONS) return;
        currentSlideIndex = idx0;

        const slides = document.querySelectorAll('.question-slide');
        slides.forEach((sl, i) => {
            if (i === idx0) {
                sl.classList.remove('hidden');
            } else {
                sl.classList.add('hidden');
            }
        });

        // Update display nomor aktif
        const curDisplay = document.getElementById('currentQuestionNumDisplay');
        if (curDisplay) curDisplay.innerText = (idx0 + 1);

        // Update status tombol ragu di slide aktif
        const isDoubt = Boolean(doubtsState[idx0 + 1]);
        const curSlide = document.getElementById(`soal-${idx0 + 1}`);
        if (curSlide) {
            const doubtLabels = curSlide.querySelectorAll('.doubtBtnText');
            doubtLabels.forEach(el => {
                el.innerText = isDoubt ? <?= json_encode(__t('exam.take.hilangkan_tanda_ragu', 'Hilangkan Tanda Ragu')) ?> : <?= json_encode(__t('exam.take.tandai_ragu_ragu_2', 'Tandai Ragu-Ragu')) ?>;
            });
        }

        // Highlight palet aktif
        for (let n = 1; n <= TOTAL_QUESTIONS; n++) {
            const pBtn = document.getElementById(`palette-btn-${n}`);
            if (pBtn) {
                if (n === (idx0 + 1)) {
                    pBtn.classList.add('ring-2', 'ring-blue-400', 'ring-offset-2', 'ring-offset-slate-900');
                } else {
                    pBtn.classList.remove('ring-2', 'ring-blue-400', 'ring-offset-2', 'ring-offset-slate-900');
                }
            }
        }

        // Trigger KaTeX render jika ada rumus baru di slide aktif
        if (typeof renderMathInElement === 'function') {
            const activeCard = document.getElementById(`soal-${idx0 + 1}`);
            if (activeCard) {
                renderMathInElement(activeCard, {
                    delimiters: [
                        {left: '$$', right: '$$', display: true},
                        {left: '$', right: '$', display: false}
                    ]
                });
            }
        }
    }

    function navigateQuestion(step) {
        showQuestionSlide(currentSlideIndex + step);
    }

    function jumpToQuestion(questionIndex1Based) {
        showQuestionSlide(questionIndex1Based - 1);
    }

    function toggleDoubtCurrent() {
        const idx = currentSlideIndex + 1;
        const doubtBox = document.getElementById(`doubt-${idx}`);
        if (doubtBox) {
            doubtBox.checked = !doubtBox.checked;
            doubtsState[idx] = doubtBox.checked;
        } else {
            doubtsState[idx] = !doubtsState[idx];
        }
        saveDraft();
        updatePaletteAndCounters();
        showQuestionSlide(currentSlideIndex);
    }

    // 2. Inisialisasi & Pulihkan Autosave (Hybrid LocalStorage & Database Cloud Sync)
    function initAutosave() {
        let saved = null;
        try {
            saved = localStorage.getItem(DRAFT_KEY);
        } catch (error) {
            localDraftAvailable = false;
            console.error('Draf ujian lokal tidak dapat dibaca:', error);
        }
        let parsed = null;

        if (saved) {
            try {
                parsed = JSON.parse(saved);
            } catch (e) {
                parsed = null;
            }
        }

        // Jika localStorage kosong, ambil cadangan dari server database sesi siswa
        if (!parsed || !parsed.answers || Object.keys(parsed.answers).length === 0) {
            if (SERVER_SAVED_ANSWERS && Object.keys(SERVER_SAVED_ANSWERS).length > 0) {
                parsed = {
                    answers: SERVER_SAVED_ANSWERS,
                    doubts: SERVER_SAVED_DOUBTS || {}
                };
            }
        }

        if (parsed) {
            answersState = parsed.answers || {};
            doubtsState = parsed.doubts || {};

            // Restore jawaban ke elemen form (radio, checkbox, text, select matching)
            for (const [qid, val] of Object.entries(answersState)) {
                if (Array.isArray(val)) {
                    // Complex multiple choice
                    val.forEach(k => {
                        const chk = document.getElementById(`opt-complex-${qid}-${k}`);
                        if (chk) chk.checked = true;
                    });
                } else if (typeof val === 'object' && val !== null) {
                    // Matching (Menjodohkan)
                    for (const [pKey, rKey] of Object.entries(val)) {
                        const sel = document.getElementById(`matching-${qid}-${pKey}`);
                        if (sel) sel.value = rKey;
                    }
                } else {
                    // Radio
                    const radio = document.getElementById(`opt-${qid}-${val}`);
                    if (radio) radio.checked = true;

                    // Short answer
                    const shortBox = document.getElementById(`short-${qid}`);
                    if (shortBox) shortBox.value = val;

                    // Essay
                    const essayBox = document.getElementById(`essay-${qid}`);
                    if (essayBox) essayBox.value = val;
                }
            }

            // Restore status ragu-ragu
            for (const [idx, isDoubt] of Object.entries(doubtsState)) {
                const doubtBox = document.getElementById(`doubt-${idx}`);
                if (doubtBox) {
                    doubtBox.checked = isDoubt;
                }
            }

            // Flash badge pulih
            if (autosaveBadge) {
                autosaveBadge.classList.remove('text-emerald-400');
                autosaveBadge.classList.add('text-blue-400');
                autosaveBadge.innerHTML = '<i class="fa-solid fa-cloud-arrow-down mr-1"></i><span><?= htmlspecialchars(__t('exam.take.jawaban_dipulihkan', 'Jawaban Dipulihkan')) ?></span>';
                setTimeout(() => {
                    if (!isExamServerAvailable()) return;
                    autosaveBadge.innerHTML = '<i class="fa-solid fa-cloud-arrow-up mr-1 text-emerald-400"></i><span><?= htmlspecialchars(__t('exam.take.cloud_sync_aktif', 'Cloud Sync Aktif')) ?></span>';
                    autosaveBadge.classList.remove('text-blue-400');
                    autosaveBadge.classList.add('text-emerald-400');
                }, 3000);
            }
        }
        updatePaletteAndCounters();
        showQuestionSlide(0);
    }

    // 3. Simpan ke LocalStorage & Sinkronisasi Cloud Server Asinkron
    function saveDraft() {
        const payload = {
            answers: answersState,
            doubts: doubtsState,
            savedAt: new Date().toISOString()
        };
        try {
            localStorage.setItem(DRAFT_KEY, JSON.stringify(payload));
            localDraftAvailable = true;
        } catch (error) {
            localDraftAvailable = false;
            console.error('Draf ujian gagal disimpan di perangkat:', error);
            if (autosaveBadge) {
                autosaveBadge.innerHTML = '<i class="fa-solid fa-triangle-exclamation mr-1"></i><span><?= htmlspecialchars(__t('exam.common.draf_lokal_gagal_disimpan', 'Draf lokal gagal disimpan')) ?></span>';
                autosaveBadge.className = 'text-[10px] text-rose-300 font-semibold bg-rose-500/10 border border-rose-500/30 px-2 py-0.5 rounded-full flex items-center gap-1';
            }
        }

        if (autosaveBadge) {
            autosaveBadge.classList.add('opacity-40');
            setTimeout(() => autosaveBadge.classList.remove('opacity-40'), 250);
        }

        // Kirim sinkronisasi ke server (Debounced 500ms)
        syncToServerDebounced();
    }

    function syncToServerDebounced() {
        clearTimeout(serverSyncTimeout);
        if (!navigator.onLine) {
            setExamConnectionState();
            return;
        }
        serverSyncTimeout = setTimeout(() => {
            if (autosaveBadge) {
                autosaveBadge.innerHTML = '<i class="fa-solid fa-cloud-arrow-up mr-1"></i><span><?= htmlspecialchars(__t('exam.take.menyinkronkan', 'Menyinkronkan...')) ?></span>';
            }
            fetchExamServer('exam_autosave.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': <?= json_encode(generateCsrfToken()) ?>
                },
                body: JSON.stringify({
                    action: 'save_progress',
                    exam_id: EXAM_ID,
                    answers: answersState,
                    doubts: doubtsState,
                    current_question_index: currentSlideIndex + 1,
                    violation_count: parseInt(sessionStorage.getItem(VIOLATION_KEY) || "0")
                })
            })
            .then(data => {
                examServerReachable = true;
                if (data.db_offline === true || data.status === 'db_offline') {
                    examDbAvailable = false;
                    setExamConnectionState();
                    return;
                }
                if (!SERVER_DB_AVAILABLE && !examDbAvailable) {
                    examDbAvailable = true;
                    window.location.reload();
                    return;
                }
                examDbAvailable = true;
                setExamConnectionState();
                if (data.status === 'time_expired') {
                    if (!isExamServerAvailable()) {
                        setExamConnectionState();
                        return;
                    }
                    alert(<?= json_encode(__t('exam.take.waktu_pengerjaan_ujian_telah_berakhir_di', 'Waktu pengerjaan ujian telah berakhir di server. Seluruh lembar jawaban Anda otomatis dikumpulkan.')) ?>);
                    sessionStorage.removeItem(VIOLATION_KEY);
                    examForm.submit();
                } else if (data.status === 'session_terminated') {
                    if (!isExamServerAvailable()) {
                        setExamConnectionState();
                        return;
                    }
                    alert(<?= json_encode(__t('exam.take.sesi_ujian_anda_telah_ditutup_atau_diubah', 'Sesi ujian Anda telah ditutup atau diubah oleh Pengawas.')) ?>);
                    window.location.href = `exam_results.php?id=${EXAM_ID}`;
                } else if (data.status === 'success') {
                    if (data.remaining_seconds !== undefined && typeof timeRemaining !== 'undefined') {
                        timeRemaining = Math.min(timeRemaining, data.remaining_seconds);
                    }
                    if (autosaveBadge) {
                        autosaveBadge.innerHTML = '<i class="fa-solid fa-cloud-arrow-up mr-1 text-emerald-400"></i><span><?= htmlspecialchars(__t('exam.take.tersimpan_di_cloud', 'Tersimpan di Cloud')) ?></span>';
                    }
                }
            })
            .catch(err => {
                console.warn("Autosave offline fallback:", err);
                examServerReachable = false;
                setExamConnectionState();
            });
        }, 500);
    }

    // 4. Handler Jawaban Radio (Pilihan Ganda & Benar/Salah)
    function onAnswerSelected(questionIndex, questionId, choice) {
        answersState[questionId] = choice;
        saveDraft();
        updatePaletteAndCounters();
    }

    // 4b. Handler Pilihan Ganda Kompleks (AKM Checkbox Multi-select)
    function onComplexAnswerChange(questionIndex, questionId) {
        const checkedList = [];
        const checkboxes = document.querySelectorAll(`input[name="answers[${questionId}][]"]:checked`);
        checkboxes.forEach(c => checkedList.push(c.value));
        
        if (checkedList.length > 0) {
            checkedList.sort();
            answersState[questionId] = checkedList;
        } else {
            delete answersState[questionId];
        }
        saveDraft();
        updatePaletteAndCounters();
    }

    // 4c. Handler Menjodohkan (Matching AKM)
    function onMatchingChange(questionIndex, questionId) {
        const selects = document.querySelectorAll(`select[name^="answers[${questionId}]"]`);
        const pairs = {};
        selects.forEach(sel => {
            const match = sel.name.match(/answers\[\d+\]\[([^\]]+)\]/);
            if (match && sel.value) {
                pairs[match[1]] = sel.value;
            }
        });
        if (Object.keys(pairs).length > 0) {
            answersState[questionId] = pairs;
        } else {
            delete answersState[questionId];
        }
        saveDraft();
        updatePaletteAndCounters();
    }

    // 4d. Handler Jawaban Isian Singkat & Esai
    function onTextInput(questionIndex, questionId, text) {
        if (text && text.trim() !== '') {
            answersState[questionId] = text;
        } else {
            delete answersState[questionId];
        }
        saveDraft();
        updatePaletteAndCounters();
    }

    // 5. Handler saat tombol ragu-ragu di-toggle via checkbox
    function toggleDoubt(questionIndex, questionId) {
        const doubtBox = document.getElementById(`doubt-${questionIndex}`);
        doubtsState[questionIndex] = doubtBox ? doubtBox.checked : false;
        saveDraft();
        updatePaletteAndCounters();
        showQuestionSlide(currentSlideIndex);
    }

    // 6. Update Status Palet Nomor & Counter Ringkasan
    function updatePaletteAndCounters() {
        let answeredCount = 0;
        let doubtCount = 0;

        <?php foreach ($questions as $idx => $q): ?>
            (function() {
                const idx = <?= $idx + 1 ?>;
                const qid = <?= $q['id'] ?>;
                const btn = document.getElementById(`palette-btn-${idx}`);
                if (!btn) return;

                const ansVal = answersState[qid];
                let hasAnswer = false;
                if (Array.isArray(ansVal)) {
                    hasAnswer = ansVal.length > 0;
                } else if (ansVal !== undefined && ansVal !== null && ansVal.toString().trim() !== '') {
                    hasAnswer = true;
                }
                const isDoubt = Boolean(doubtsState[idx]);

                if (hasAnswer) answeredCount++;
                if (isDoubt) doubtCount++;

                // Reset kelas warna
                let baseClasses = "h-10 rounded-xl text-xs font-bold transition shadow-sm cursor-pointer font-mono ";
                if (idx === (currentSlideIndex + 1)) {
                    baseClasses += "ring-2 ring-blue-400 ring-offset-2 ring-offset-slate-900 ";
                }

                if (isDoubt) {
                    btn.className = baseClasses + "bg-amber-500 text-slate-950 font-black border-2 border-amber-300 shadow-amber-500/20";
                } else if (hasAnswer) {
                    btn.className = baseClasses + "bg-emerald-600 text-white font-black border border-emerald-400 shadow-emerald-500/20";
                } else {
                    btn.className = baseClasses + "bg-slate-800 text-slate-300 border border-white/10 hover:border-blue-500";
                }
            })();
        <?php endforeach; ?>

        const unansweredCount = TOTAL_QUESTIONS - answeredCount;

        document.getElementById('countAnswered').innerText = answeredCount;
        document.getElementById('countDoubt').innerText = doubtCount;
        document.getElementById('countUnanswered').innerText = unansweredCount;
    }

    // 7. Konfirmasi & Kumpulkan Ujian
    function confirmSubmit() {
        if (!isExamServerAvailable()) {
            setExamConnectionState();
            alert(examDbAvailable
                ? <?= json_encode(__t('exam.take.ujian_tidak_dapat_dikumpulkan_saat_server', 'Ujian tidak dapat dikumpulkan saat server tidak terjangkau. Jawaban lokal tetap menunggu koneksi.')) ?>
                : <?= json_encode(__t('exam.take.ujian_tidak_dapat_dikumpulkan_karena', 'Ujian tidak dapat dikumpulkan karena database sekolah tidak tersedia. Draf lokal tetap dipertahankan.')) ?>);
            return false;
        }
        let doubtNum = document.getElementById('countDoubt').innerText;
        let unansNum = document.getElementById('countUnanswered').innerText;

        let warning = <?= json_encode(__t('exam.take.apakah_anda_yakin_ingin_menyelesaikan_dan', 'Apakah Anda yakin ingin menyelesaikan dan mengumpulkan ujian ini sekarang?')) ?>;
        if (parseInt(unansNum) > 0 || parseInt(doubtNum) > 0) {
            warning = `${<?= json_encode(__t('exam.take.perhatian_o_masih_ada', 'Perhatian:
• Masih ada')) ?>} ${unansNum} ${<?= json_encode(__t('exam.take.soal_belum_dijawab_o_masih_ada', 'soal belum dijawab.
• Masih ada')) ?>} ${doubtNum} ${<?= json_encode(__t('exam.take.soal_ditandai_ragu_ragu_apakah_anda_yakin', 'soal ditandai ragu-ragu.

Apakah Anda yakin tetap ingin mengumpulkan jawaban?')) ?>}`;
        }

        if (confirm(warning)) {
            sessionStorage.removeItem(VIOLATION_KEY);
            return true;
        }
        return false;
    }

    function triggerSubmit() {
        if (confirmSubmit()) {
            examForm.submit();
        }
    }

    // 8. ADVANCED ANTI-CHEAT & PROCTORING (EXAM BROWSER LOCKDOWN)
    const MAX_VIOLATIONS = 3;
    const IS_LOCKDOWN = <?= (!isset($exam['lockdown_enabled']) || (int)$exam['lockdown_enabled'] === 1) ? 'true' : 'false' ?>;

    function updateProctorBadge(violations) {
        const pBadge = document.getElementById('proctorBadge');
        const pText = document.getElementById('proctorText');
        const countInput = document.getElementById('violationCountInput');
        if (countInput) countInput.value = violations;

        if (pBadge && pText) {
            pText.innerText = `Anti-Cheat: ${violations} / ${MAX_VIOLATIONS}`;
            if (violations === 0) {
                pBadge.className = 'text-[10px] text-emerald-400 font-bold bg-emerald-500/10 border border-emerald-500/30 px-2 py-0.5 rounded-full flex items-center gap-1';
            } else if (violations < MAX_VIOLATIONS) {
                pBadge.className = 'text-[10px] text-amber-400 font-bold bg-amber-500/10 border border-amber-500/30 px-2 py-0.5 rounded-full flex items-center gap-1 animate-pulse';
            } else {
                pBadge.className = 'text-[10px] text-rose-400 font-bold bg-rose-500/20 border border-rose-500/40 px-2 py-0.5 rounded-full flex items-center gap-1 animate-pulse';
            }
        }
    }

    function triggerLockdown() {
        const isLockedInput = document.getElementById('isLockedInput');
        if (isLockedInput) isLockedInput.value = "1";

        const lockedModal = document.getElementById('lockedModal');
        if (lockedModal) lockedModal.classList.remove('hidden');
        dismissCheatWarning();

        // Blokir interaksi form tanpa menonaktifkan input agar data tetap terkirim saat submit()
        examForm.style.pointerEvents = 'none';
        examForm.style.opacity = '0.6';

        let countdown = 3;
        const lockTimer = setInterval(() => {
            countdown--;
            const cdEl = document.getElementById('lockCountdown');
            if (cdEl) cdEl.innerText = countdown;
            if (countdown <= 0) {
                if (!isExamServerAvailable()) {
                    // Server belum tersedia: jangan batalkan pengumpulan, coba lagi setelah jeda.
                    setExamConnectionState();
                    countdown = 3;
                    return;
                }
                clearInterval(lockTimer);
                setExamConnectionState();
                sessionStorage.removeItem(VIOLATION_KEY);
                examForm.style.pointerEvents = '';
                examForm.style.opacity = '';
                examForm.submit();
            }
        }, 1000);
    }

    function recordViolation(reason = "Berpindah Tab / Jendela") {
        if (!IS_LOCKDOWN) return;
        const now = Date.now();
        // Debounce agar tidak double-trigger dalam rentang 1.5 detik
        if (now - lastViolationTime < 1500) return;
        lastViolationTime = now;

        let violations = parseInt(sessionStorage.getItem(VIOLATION_KEY) || "0") + 1;
        sessionStorage.setItem(VIOLATION_KEY, violations);

        updateProctorBadge(violations);
        violationText.innerText = violations;

        if (violations >= MAX_VIOLATIONS) {
            triggerLockdown();
        } else {
            cheatModal.classList.remove('hidden');
        }
    }

    function dismissCheatWarning() {
        cheatModal.classList.add('hidden');
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            recordViolation(<?= json_encode(__t('exam.take.meninggalkan_tab_ujian', 'Meninggalkan Tab Ujian')) ?>);
        }
    });

    window.addEventListener('blur', () => {
        recordViolation("Membuka Jendela / Aplikasi Lain");
    });

    // Kontrol Layar Penuh (Fullscreen Enforcement)
    function toggleFullScreen() {
        if (!document.fullscreenElement) {
            document.documentElement.requestFullscreen().catch(err => {
                alert(<?= json_encode(__t('exam.take.mode_layar_penuh_memerlukan_izin_browser', 'Mode layar penuh memerlukan izin browser Anda.')) ?>);
            });
        } else {
            if (document.exitFullscreen) {
                document.exitFullscreen();
            }
        }
    }

    document.addEventListener('fullscreenchange', () => {
        const fsText = document.getElementById('fsText');
        if (document.fullscreenElement) {
            if (fsText) fsText.innerText = <?= json_encode(__t('exam.take.keluar_penuh', 'Keluar Penuh')) ?>;
        } else {
            if (fsText) fsText.innerText = <?= json_encode(__t('exam.take.layar_penuh_2', 'Layar Penuh')) ?>;
            recordViolation(<?= json_encode(__t('exam.take.keluar_dari_mode_layar_penuh', 'Keluar dari Mode Layar Penuh')) ?>);
        }
    });

    // 9. BLOKIR INSPECT ELEMENT & SHORTCUT TERLARANG
    window.addEventListener('keydown', (e) => {
        if (
            e.key === 'F12' || 
            (e.ctrlKey && e.shiftKey && (e.key === 'I' || e.key === 'i' || e.key === 'J' || e.key === 'j' || e.key === 'C' || e.key === 'c')) ||
            (e.ctrlKey && (e.key === 'u' || e.key === 'U' || e.key === 's' || e.key === 'S'))
        ) {
            e.preventDefault();
            recordViolation("Akses Shortcut Terlarang (" + e.key + ")");
            return false;
        }
    });

    examForm.addEventListener('contextmenu', (e) => e.preventDefault());
    examForm.addEventListener('copy', (e) => e.preventDefault());
    examForm.addEventListener('cut', (e) => e.preventDefault());
    examForm.addEventListener('paste', (e) => e.preventDefault());
    examForm.addEventListener('submit', (event) => {
        if (!isExamServerAvailable()) {
            event.preventDefault();
            saveDraft();
            // Antrekan pengumpulan: heartbeat berikutnya setelah koneksi pulih
            // akan mengirim formulir ini secara otomatis (maks. ±15 detik).
            sessionStorage.setItem(SUBMIT_PENDING_KEY, '1');
            setExamConnectionState();
            alert(examDbAvailable
                ? <?= json_encode(__t('exam.take.koneksi_terputus_pengumpulan_diantrekan', 'Koneksi terputus. Pengumpulan DIANTREKAN dan akan dikirim otomatis begitu koneksi pulih (maksimal ±15 detik setelah tersambung kembali). Jawaban lokal tetap tersimpan.')) ?>
                : <?= json_encode(__t('exam.take.database_sekolah_tidak_tersedia', 'Database sekolah tidak tersedia. Pengumpulan DIANTREKAN dan akan dikirim otomatis begitu layanan pulih. Draf lokal tetap tersimpan.')) ?>);
        }
    });

    // Jalankan inisialisasi awal
    initAutosave();
    setExamConnectionState();
    const initViolations = parseInt(sessionStorage.getItem(VIOLATION_KEY) || "0");
    updateProctorBadge(initViolations);

    // Heartbeat Interval (15 detik): Sinkronisasi Jam Server & Pantauan Pengawas
    setInterval(() => {
        fetchExamServer('exam_autosave.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': <?= json_encode(generateCsrfToken()) ?>
            },
            body: JSON.stringify({
                action: 'heartbeat',
                exam_id: EXAM_ID
            })
        })
        .then(data => {
            examServerReachable = true;
            if (data.db_offline === true || data.status === 'db_offline') {
                examDbAvailable = false;
                setExamConnectionState();
                return;
            }
            if (!SERVER_DB_AVAILABLE && !examDbAvailable) {
                examDbAvailable = true;
                window.location.reload();
                return;
            }
            examDbAvailable = true;
            setExamConnectionState();
            if (data.session_status === 'force_submitted' || data.status === 'time_expired') {
                alert(<?= json_encode(__t('exam.take.waktu_ujian_telah_berakhir_atau_dipaksa', 'Waktu ujian telah berakhir atau dipaksa kumpulkan oleh Guru Pengawas.')) ?>);
                sessionStorage.removeItem(VIOLATION_KEY);
                examForm.submit();
            } else if (data.session_status === 'locked') {
                triggerLockdown();
            } else if (sessionStorage.getItem(SUBMIT_PENDING_KEY) === '1') {
                // Antrean pengumpulan offline: koneksi pulih, kirim formulir sekarang.
                sessionStorage.removeItem(SUBMIT_PENDING_KEY);
                syncToServerDebounced();
                examForm.submit();
            } else if (data.remaining_seconds !== undefined && typeof timeRemaining !== 'undefined') {
                timeRemaining = Math.min(timeRemaining, data.remaining_seconds);
            }
        })
        .catch(() => {
            examServerReachable = false;
            setExamConnectionState();
        });
    }, 15000);
</script>

<?php if ($is_timed): ?>
<script>
    // Live Countdown Timer disinkronkan presisi dengan Server Deadline
    let timeRemaining = SERVER_REMAINING_SECONDS; // seconds from server session
    const countdownEl = document.getElementById('countdownDisplay');
    let deadlineNoticeShown = false;

    function updateTimer() {
        if (timeRemaining <= 0) {
            countdownEl.innerText = isExamServerAvailable() ? <?= json_encode(__t('exam.take.00_00_waktu_habis', '00:00 (WAKTU HABIS)')) ?> : <?= json_encode(__t('exam.take.00_00_menunggu_koneksi', '00:00 (MENUNGGU KONEKSI)')) ?>;
            if (!isExamServerAvailable()) {
                setExamConnectionState();
                return;
            }
            if (!deadlineNoticeShown) {
                alert(<?= json_encode(__t('exam.take.waktu_ujian_telah_habis_seluruh_jawaban', 'Waktu ujian telah habis! Seluruh jawaban Anda otomatis dikumpulkan sekarang.')) ?>);
                deadlineNoticeShown = true;
            }
            setExamConnectionState();
            sessionStorage.removeItem(VIOLATION_KEY);
            examForm.submit();
            return;
        }

        const hours = Math.floor(timeRemaining / 3600);
        const minutes = Math.floor((timeRemaining % 3600) / 60);
        const seconds = timeRemaining % 60;

        let formatted = "";
        if (hours > 0) {
            formatted += String(hours).padStart(2, '0') + ":";
        }
        formatted += String(minutes).padStart(2, '0') + ":" + String(seconds).padStart(2, '0');

        countdownEl.innerText = formatted;

        // Warn when less than 5 minutes
        if (timeRemaining <= 300) {
            countdownEl.parentElement.parentElement.classList.add('animate-pulse', 'border-rose-500', 'text-rose-400');
        }

        timeRemaining--;
    }

    updateTimer();
    const timerInterval = setInterval(updateTimer, 1000);
</script>
<?php endif; ?>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
