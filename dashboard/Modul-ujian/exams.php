<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_teacher = in_array($user_role, ['guru', 'administrator', 'staf'], true);
$can_manage = in_array($user_role, ['guru', 'administrator', 'staf'], true);

$message = "";
$message_type = "";

// -------------------------------------------------------------
// 1. TAMBAH PAKET UJIAN / LATIHAN (Guru & Administrator)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_exam') {
    if (!$can_manage) {
        header("Location: exams.php?error=unauthorized");
        exit;
    }
    if (!validateCsrfToken()) {
        $message = "Token keamanan tidak valid.";
        $message_type = "error";
    } else {

    $title = trim($_POST['title'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $category = trim($_POST['category'] ?? 'sts');
    $education_level = in_array($_POST['education_level'] ?? '', ['semua', 'sd', 'smp', 'sma', 'smk']) ? $_POST['education_level'] : 'semua';
    $class_id = !empty($_POST['class_id']) ? (int)$_POST['class_id'] : null;
    $description = trim($_POST['description'] ?? '');
    $duration_minutes = (int) ($_POST['duration_minutes'] ?? 0);
    $passing_grade = (int) ($_POST['passing_grade'] ?? 75);
    $token = !empty($_POST['token']) ? strtoupper(trim($_POST['token'])) : null;
    $randomize_questions = isset($_POST['randomize_questions']) ? 1 : 0;
    $shuffle_options = isset($_POST['shuffle_options']) ? 1 : 0;
    $scoring_type = in_array($_POST['scoring_type'] ?? '', ['partial_credit', 'standard'], true) ? $_POST['scoring_type'] : 'partial_credit';
    $hide_answers_until_due = isset($_POST['hide_answers_until_due']) ? 1 : 0;
    $lockdown_enabled = isset($_POST['lockdown_enabled']) ? 1 : 0;
    $allowed_ip_range = !empty($_POST['allowed_ip_range']) ? trim($_POST['allowed_ip_range']) : null;
    $start_time = !empty($_POST['start_time']) ? trim($_POST['start_time']) : date('Y-m-d H:i:s');
    $due_date = trim($_POST['due_date'] ?? '');

    // Validasi kategori
    if (!array_key_exists($category, EXAM_CATEGORIES)) {
        $category = 'sts';
    }

    $type = EXAM_CATEGORIES[$category]['type'];

    if ($title === '' || $subject === '' || $due_date === '') {
        $message = "Judul, mata pelajaran, dan batas waktu wajib diisi.";
        $message_type = "error";
    } else {
        $is_ppdb = isset($_POST['is_ppdb']) ? 1 : 0;
        $stmt_in = $pdo->prepare("
            INSERT INTO exams (title, subject, class_id, education_level, category, type, description, duration_minutes, passing_grade, scoring_type, token, randomize_questions, shuffle_options, hide_answers_until_due, lockdown_enabled, allowed_ip_range, start_time, due_date, teacher_id, status, is_ppdb)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'aktif', ?)
        ");
        $stmt_in->execute([
            $title, $subject, $class_id, $education_level, $category, $type, $description, 
            $duration_minutes, $passing_grade, $scoring_type, $token, $randomize_questions, $shuffle_options, $hide_answers_until_due, $lockdown_enabled, $allowed_ip_range, $start_time, $due_date, $user_id, $is_ppdb
        ]);
        $new_exam_id = $pdo->lastInsertId();

        header("Location: exam_questions.php?id=" . $new_exam_id . "&created=1");
        exit;
    }
    } // end CSRF check
}

// -------------------------------------------------------------
// 2. HAPUS UJIAN / LATIHAN (Guru Pembuat / Administrator)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_exam' && $can_manage) {
    if (validateCsrfToken()) {
        $del_id = (int) ($_POST['delete_id'] ?? 0);
        $sql_del = "DELETE FROM exams WHERE id = ?";
        $params_del = [$del_id];
        if ($user_role === 'guru') {
            $sql_del .= " AND teacher_id = ?";
            $params_del[] = $user_id;
        }
        $stmt_del = $pdo->prepare($sql_del);
        $stmt_del->execute($params_del);

        $message = "Paket ujian/latihan berhasil dihapus.";
        $message_type = "success";
    }
}

// -------------------------------------------------------------
// 2b. PENUGASAN PENGAWAS RUANG UJIAN (PROCTOR ASSIGNMENT)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $can_manage) {
    if (validateCsrfToken()) {
        if ($_POST['action'] === 'assign_proctor') {
            $exam_id = (int)($_POST['exam_id'] ?? 0);
            $teacher_id = (int)($_POST['teacher_id'] ?? 0);
            $room_name = trim($_POST['room_name'] ?? 'Lab Komputer 1');
            $session_number = (int)($_POST['session_number'] ?? 1);
            $notes = trim($_POST['notes'] ?? '');

            $can_assign = true;
            if ($user_role === 'guru' && $exam_id > 0) {
                $stmtOwn = $pdo->prepare("SELECT id FROM exams WHERE id = ? AND teacher_id = ?");
                $stmtOwn->execute([$exam_id, $user_id]);
                $can_assign = (bool)$stmtOwn->fetchColumn();
            }

            if ($exam_id > 0 && $teacher_id > 0 && $can_assign) {
                // Generate token default untuk ruang jika belum ada
                $auto_token = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6));
                $stmt_ap = $pdo->prepare("
                    INSERT INTO exam_proctors (exam_id, teacher_id, room_name, session_number, proctor_token, token_released_at, notes)
                    VALUES (?, ?, ?, ?, ?, NOW(), ?)
                ");
                $stmt_ap->execute([$exam_id, $teacher_id, $room_name, $session_number, $auto_token, $notes]);

                // Sinkronisasi token ke ujian jika ujian belum punya token
                $pdo->prepare("UPDATE exams SET token = ? WHERE id = ? AND (token IS NULL OR token = '')")->execute([$auto_token, $exam_id]);

                $message = "Pengawas ruang berhasil ditugaskan!";
                $message_type = "success";
            } elseif (!$can_assign) {
                $message = "Anda tidak memiliki izin menugaskan pengawas untuk ujian ini.";
                $message_type = "error";
            }
        } elseif ($_POST['action'] === 'remove_proctor') {
            $proctor_id = (int)($_POST['proctor_id'] ?? 0);
            if ($proctor_id > 0) {
                if ($user_role === 'guru') {
                    $stmtDelP = $pdo->prepare("DELETE ep FROM exam_proctors ep JOIN exams e ON ep.exam_id = e.id WHERE ep.id = ? AND e.teacher_id = ?");
                    $stmtDelP->execute([$proctor_id, $user_id]);
                } else {
                    $pdo->prepare("DELETE FROM exam_proctors WHERE id = ?")->execute([$proctor_id]);
                }
                $message = "Penugasan pengawas berhasil dihapus.";
                $message_type = "success";
            }
        } elseif ($_POST['action'] === 'release_token') {
            $exam_id = (int)($_POST['exam_id'] ?? 0);
            $proctor_id = (int)($_POST['proctor_id'] ?? 0);
            $can_release = ($user_role !== 'guru') || ($exam_id > 0 && isExamProctor($pdo, $exam_id, $user_id));

            if ($can_release) {
                $new_token = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6));

                if ($proctor_id > 0) {
                    if ($user_role === 'guru') {
                        $pdo->prepare("UPDATE exam_proctors ep JOIN exams e ON ep.exam_id = e.id SET ep.proctor_token = ?, ep.token_released_at = NOW() WHERE ep.id = ? AND (e.teacher_id = ? OR ep.teacher_id = ?)")->execute([$new_token, $proctor_id, $user_id, $user_id]);
                    } else {
                        $pdo->prepare("UPDATE exam_proctors SET proctor_token = ?, token_released_at = NOW() WHERE id = ?")->execute([$new_token, $proctor_id]);
                    }
                }
                if ($exam_id > 0) {
                    $pdo->prepare("UPDATE exams SET token = ? WHERE id = ?")->execute([$new_token, $exam_id]);
                }
                $message = "Token baru berhasil dirilis: $new_token";
                $message_type = "success";
            } else {
                $message = "Anda tidak memiliki izin merilis token ujian ini.";
                $message_type = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 3. DAFTAR KELAS & INFO SISWA (TARGET KELAS)
// -------------------------------------------------------------
$classes_list = [];
$teachers_list = [];
try {
    $stmt_cls = $pdo->query("SELECT id, name, grade_level FROM classes ORDER BY grade_level ASC, name ASC");
    $classes_list = $stmt_cls->fetchAll();
    if ($can_manage) {
        $teachers_list = $pdo->query("SELECT id, name, email, role FROM users WHERE role IN ('guru', 'administrator', 'staf') ORDER BY role ASC, name ASC")->fetchAll();
    }
} catch (Exception $e_c) {}

$student_class_id = null;
if ($user_role === 'siswa') {
    $stmt_u = $pdo->prepare("SELECT class_id FROM users WHERE id = ?");
    $stmt_u->execute([$user_id]);
    $student_class_id = $stmt_u->fetchColumn();
}

// -------------------------------------------------------------
// 4. FILTER & PENCARIAN
// -------------------------------------------------------------
$tab = $_GET['tab'] ?? 'all'; // all, ujian, latihan, proctoring
$filter_cat = $_GET['category'] ?? '';
$filter_level = $_GET['level'] ?? '';
$filter_class = !empty($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$search = trim($_GET['search'] ?? '');

$sql_exams = "
    SELECT e.*, u.name as teacher_name, c.name as target_class_name,
           (SELECT COUNT(*) FROM exam_questions WHERE exam_id = e.id) as question_count,
           (SELECT COUNT(*) FROM exam_submissions WHERE exam_id = e.id) as submission_count,
           (SELECT GROUP_CONCAT(CONCAT(ep.id, ':', u_p.name, ':', ep.room_name, ':', ep.session_number, ':', COALESCE(ep.proctor_token, '')) SEPARATOR '||') 
            FROM exam_proctors ep 
            JOIN users u_p ON ep.teacher_id = u_p.id 
            WHERE ep.exam_id = e.id) as proctors_info,
           EXISTS(SELECT 1 FROM exam_proctors WHERE exam_id = e.id AND teacher_id = " . (int)$user_id . ") as is_my_proctoring
";

if ($user_role === 'siswa') {
    $sql_exams .= ", es.score as student_score, es.total_correct as student_correct, es.total_questions as student_total_q, es.submitted_at as student_submitted_at, es.remedial_granted, es.is_remedial, es.previous_score";
}

$sql_exams .= " FROM exams e 
                JOIN users u ON e.teacher_id = u.id
                LEFT JOIN classes c ON e.class_id = c.id";

if ($user_role === 'siswa') {
    $sql_exams .= " LEFT JOIN exam_submissions es ON es.exam_id = e.id AND es.student_id = " . (int)$user_id;
}

$sql_exams .= " WHERE 1=1";
$params_query = [];

// Pembatasan Akses Siswa: Siswa hanya dapat melihat ujian kelasnya atau ujian global sekolah
if ($user_role === 'siswa') {
    if (!empty($student_class_id)) {
        $sql_exams .= " AND (e.class_id IS NULL OR e.class_id = 0 OR e.class_id = ?)";
        $params_query[] = (int)$student_class_id;
    } else {
        $sql_exams .= " AND (e.class_id IS NULL OR e.class_id = 0)";
    }
    // Ujian seleksi PPDB tidak ditampilkan di daftar ujian harian siswa
    $sql_exams .= " AND (e.is_ppdb = 0 OR e.is_ppdb IS NULL)";
}

if ($tab === 'ujian') {
    $sql_exams .= " AND e.type = 'ujian' AND (e.is_ppdb = 0 OR e.is_ppdb IS NULL)";
} elseif ($tab === 'latihan') {
    $sql_exams .= " AND e.type = 'latihan' AND (e.is_ppdb = 0 OR e.is_ppdb IS NULL)";
} elseif ($tab === 'ppdb') {
    $sql_exams .= " AND e.is_ppdb = 1";
} elseif ($tab === 'proctoring' && $can_manage) {
    $sql_exams .= " AND (EXISTS(SELECT 1 FROM exam_proctors WHERE exam_id = e.id AND teacher_id = ?) OR e.teacher_id = ?)";
    $params_query[] = $user_id;
    $params_query[] = $user_id;
}

if ($filter_cat !== '' && array_key_exists($filter_cat, EXAM_CATEGORIES)) {
    $sql_exams .= " AND e.category = ?";
    $params_query[] = $filter_cat;
}

if ($filter_level !== '' && array_key_exists($filter_level, EXAM_EDUCATION_LEVELS)) {
    $sql_exams .= " AND (e.education_level = ? OR e.education_level = 'semua')";
    $params_query[] = $filter_level;
}

if ($filter_class > 0) {
    $sql_exams .= " AND e.class_id = ?";
    $params_query[] = $filter_class;
}

if ($search !== '') {
    $sql_exams .= " AND (e.title LIKE ? OR e.subject LIKE ? OR u.name LIKE ?)";
    $params_query[] = "%$search%";
    $params_query[] = "%$search%";
    $params_query[] = "%$search%";
}

$sql_exams .= " ORDER BY e.id DESC";

$stmt = $pdo->prepare($sql_exams);
$stmt->execute($params_query);
$exams_list = $stmt->fetchAll();

$page_title = "Ujian & Latihan";
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Header & Action Button -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
                <i class="fa-solid fa-file-pen text-blue-400"></i> Modul Ujian & Latihan
            </h1>
            <p class="mt-1 text-sm text-slate-400">
                Sistem terintegrasi untuk Penilaian UTS, UKK, Ujian Harian Fleksibel, dan Latihan Belajar.
            </p>
        </div>

        <?php if ($can_manage): ?>
            <button onclick="document.getElementById('createExamModal').classList.remove('hidden')" 
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 hover:bg-blue-500 transition cursor-pointer">
                <i class="fa-solid fa-plus"></i> Buat Ujian / Latihan
            </button>
        <?php endif; ?>
    </div>

    <!-- Alert Message -->
    <?php if ($message !== ''): ?>
        <div class="rounded-2xl border p-4 text-sm <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- PANDUAN & PETUNJUK PENGGUNAAN BERDASARKAN ROLE -->
    <div class="rounded-3xl border border-white/10 bg-gradient-to-r from-blue-950/40 via-slate-900 to-slate-900/90 p-5 sm:p-6 shadow-xl">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-white/10 pb-4 mb-4">
            <div class="flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-blue-600/20 border border-blue-500/30 text-lg text-blue-400 shrink-0">
                    <i class="fa-solid fa-lightbulb text-amber-400"></i>
                </span>
                <div>
                    <h3 class="text-sm sm:text-base font-bold text-white flex items-center gap-2">
                        Petunjuk & Panduan Sistem Asesmen
                        <span class="rounded-lg px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider <?= getRoleBadge($user_role) ?>">
                            Role Anda: <?= htmlspecialchars(getRoleLabel($user_role)) ?>
                        </span>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5">
                        Instruksi praktis untuk memaksimalkan fitur ujian, latihan, dan evaluasi hasil belajar.
                    </p>
                </div>
            </div>

            <button type="button" onclick="document.getElementById('allRolesGuideModal').classList.remove('hidden')" 
                    class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5 shrink-0 cursor-pointer">
                <i class="fa-solid fa-book-open"></i> Baca Panduan Semua Role
            </button>
        </div>

        <!-- Konten Panduan Disesuaikan Khusus Role Saat Ini -->
        <?php if ($user_role === 'siswa'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-key text-amber-400"></i> 1. Masuk & Token Ujian
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Jika ujian bertoken, tanyakan kode resmi kepada guru pengawas Anda di kelas untuk membuka soal.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-floppy-disk text-emerald-400"></i> 2. Autosave & Navigasi
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Jawaban tersimpan otomatis. Gunakan tombol kuning <strong>Ragu-Ragu</strong> dan palet nomor di sebelah kanan.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-ban text-rose-400"></i> 3. Jangan Pindah Tab
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Sistem mendeteksi perpindahan tab browser atau aplikasi lain sebagai pelanggaran integritas ujian.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-rotate text-blue-400"></i> 4. Sesi Remedial
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Jika nilai di bawah KKM dan guru memberi izin, Anda dapat menekan tombol <strong>Kerjakan Remedial</strong>.
                    </p>
                </div>
            </div>

        <?php elseif ($user_role === 'guru'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-plus text-blue-400"></i> 1. Pembuatan Paket
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Pilih 1 dari 6 kategori asesmen, atur token CBT, jadwal jam mulai, dan centang opsi acak soal (shuffle).
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-file-arrow-up text-blue-400"></i> 2. Impor Soal Massal
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Unduh format template CSV di menu Kelola Soal untuk mengunggah puluhan butir soal sekaligus.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-rotate text-indigo-400"></i> 3. Izin Remedial Siswa
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Pada tabel Rekap Nilai, klik <strong>Izinkan Remedial</strong> untuk siswa yang belum tuntas mencapai KKM.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-file-excel text-emerald-400"></i> 4. Ekspor Nilai ke Excel
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Gunakan tombol <strong>Unduh CSV / Excel</strong> untuk mengunduh rekapitulasi nilai rapor kelas.
                    </p>
                </div>
            </div>

        <?php elseif ($user_role === 'orang_tua'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-chart-column text-emerald-400"></i> 1. Pantau Nilai Transparan
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Lihat perolehan skor nilai dan status kelulusan KKM putra/putri Anda pada setiap paket ujian & latihan.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-magnifying-glass text-blue-400"></i> 2. Evaluasi Pembahasan
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Buka rincian soal untuk melihat jawaban anak dan pembahasan kunci jawaban yang benar dari guru.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-chart-line text-purple-400"></i> 3. Kemajuan Remedial
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Pantau perbandingan nilai awal dan nilai baru setelah anak Anda menyelesaikan sesi remedial.
                    </p>
                </div>
            </div>

        <?php else: ?>
            <!-- Administrator & Staf -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-shield-halved text-rose-400"></i> 1. Pengawasan Asesmen
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Supervisi seluruh pelaksanaan UTS, UKK, Ujian Harian, dan Latihan siswa di semua dewan guru.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-clipboard-list text-blue-400"></i> 2. Rekapitulasi Sekolah
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Pantau tingkat kelulusan KKM dan ekspor rekap nilai semua mata pelajaran ke format spreadsheet Excel.
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-gear text-amber-400"></i> 3. Manajemen Paket & Soal
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        Bantu guru dalam pengelolaan bank soal, pengaturan jadwal ujian, dan pengelolaan token akses.
                    </p>
                </div>
            </div>
        <?php endif; ?>

    </div>

    <!-- Smart Clearance & Kartu Ujian Banner (Integrasi Multi-Modul) -->
    <?php 
    $exam_card_url = "exam_card.php";
    if ($user_role === 'siswa'): 
        $stu_clearance = getStudentClearanceStatus($pdo, (int)$user_id);
    ?>
        <div class="rounded-3xl border <?= $stu_clearance['is_cleared'] ? 'border-emerald-500/30 bg-emerald-500/10' : 'border-amber-500/30 bg-amber-500/10' ?> p-4 sm:p-5 backdrop-blur-xl flex flex-col md:flex-row md:items-center justify-between gap-4 shadow-xl">
            <div class="flex items-start sm:items-center gap-3.5">
                <div class="h-12 w-12 rounded-2xl flex items-center justify-center shrink-0 text-xl <?= $stu_clearance['is_cleared'] ? 'bg-emerald-500/20 text-emerald-400' : 'bg-amber-500/20 text-amber-400' ?>">
                    <i class="fa-solid <?= $stu_clearance['is_cleared'] ? 'fa-id-card-clip' : 'fa-lock' ?>"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h4 class="text-sm font-bold text-white">Status Kartu Peserta Ujian & Clearance Administrasi</h4>
                        <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-bold <?= $stu_clearance['is_cleared'] ? 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30' : 'bg-amber-500/20 text-amber-300 border border-amber-500/30' ?>">
                            <i class="fa-solid <?= $stu_clearance['is_cleared'] ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                            <?= $stu_clearance['is_cleared'] ? 'Tervalidasi (Clearance Lolos)' : 'Terdapat Tanggungan Administrasi' ?>
                        </span>
                    </div>
                    <p class="text-xs text-slate-300 mt-1">
                        <?php if ($stu_clearance['is_cleared']): ?>
                            Administrasi Keuangan, Perpustakaan, dan Disiplin BK terpenuhi. Kartu peserta ujian resmi siap dicetak.
                        <?php else: ?>
                            Periksa tanggungan: 
                            <strong class="<?= $stu_clearance['finance']['status'] ? 'text-emerald-400' : 'text-rose-400' ?>">SPP (<?= $stu_clearance['finance']['status'] ? 'Lunas' : $stu_clearance['finance']['unpaid_bills'] . ' Tagihan' ?>)</strong> &bull;
                            <strong class="<?= $stu_clearance['library']['status'] ? 'text-emerald-400' : 'text-rose-400' ?>">Perpustakaan (<?= $stu_clearance['library']['status'] ? 'Bebas' : $stu_clearance['library']['active_loans'] . ' Buku' ?>)</strong> &bull;
                            <strong class="<?= $stu_clearance['counseling']['status'] ? 'text-emerald-400' : 'text-amber-400' ?>">BK (<?= $stu_clearance['counseling']['points'] ?> Poin)</strong>.
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <a href="<?= $exam_card_url ?>" class="inline-flex items-center gap-2 rounded-2xl px-4 py-2.5 text-xs font-bold transition shadow-lg <?= $stu_clearance['is_cleared'] ? 'bg-emerald-600 hover:bg-emerald-500 text-white shadow-emerald-600/25' : 'bg-amber-600 hover:bg-amber-500 text-white shadow-amber-600/25' ?>">
                    <i class="fa-solid fa-print"></i> Cetak Kartu Peserta Ujian
                </a>
            </div>
        </div>
    <?php elseif (in_array($user_role, ['guru', 'staf', 'administrator'], true)): ?>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
            <div class="flex items-center gap-2 text-slate-300">
                <i class="fa-solid fa-circle-info text-blue-400 text-sm"></i>
                <span>Fitur <strong>Kartu Peserta Ujian</strong> terintegrasi otomatis dengan sistem <em>Smart Clearance</em> (SPP Keuangan, Sirkulasi Buku Perpustakaan, dan Disiplin BK).</span>
            </div>
            <a href="exam_card.php" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 font-bold text-slate-200 transition shrink-0">
                <i class="fa-solid fa-address-card text-blue-400"></i> Cetak Kartu Siswa &rarr;
            </a>
        </div>
    <?php endif; ?>

    <!-- Category Summary Cards (Kurikulum Merdeka & K13 Terkini) -->
    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2.5">
        <?php 
        $primary_cats = ['sts', 'sas', 'sat', 'slm', 'us', 'tryout', 'kuis'];
        foreach ($primary_cats as $k): 
            if (!isset(EXAM_CATEGORIES[$k])) continue;
            $info = EXAM_CATEGORIES[$k];
            $active_cat = ($filter_cat === $k);
        ?>
            <a href="exams.php?category=<?= urlencode($k) ?><?= !empty($filter_level) ? '&level=' . urlencode($filter_level) : '' ?><?= $filter_class > 0 ? '&class_id=' . $filter_class : '' ?>" 
               class="rounded-2xl border p-3 transition flex flex-col items-center text-center justify-between <?= $active_cat ? 'border-blue-500 bg-blue-500/20 text-white ring-2 ring-blue-500/50' : 'border-white/10 bg-slate-900/40 text-slate-300 hover:border-white/20 hover:bg-white/5' ?>">
                <span class="text-xl mb-1"><?= $info['icon'] ?></span>
                <span class="text-[11px] font-bold leading-tight"><?= htmlspecialchars($info['label']) ?></span>
                <span class="mt-2 text-[9px] uppercase font-semibold px-2 py-0.5 rounded-md <?= $info['badge'] ?>">
                    <?= strtoupper($info['type']) ?>
                </span>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- Filter Tab, Jenjang, Target Kelas, & Search Bar -->
    <div class="flex flex-col gap-3 border-b border-white/10 pb-4">
        <!-- Tab Tipe Asesmen & Jenjang Pills -->
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-1.5 overflow-x-auto">
                <a href="exams.php" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= ($tab === 'all' && $filter_cat === '' && $filter_level === '') ? 'bg-white/15 text-white' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    Semua Asesmen
                </a>
                <a href="exams.php?tab=ujian" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'ujian' ? 'bg-purple-600/30 text-purple-300 border border-purple-500/30' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    <i class="fa-solid fa-file-lines mr-1"></i>Ujian Sumatif (STS, SAS, SAT, SLM)
                </a>
                <a href="exams.php?tab=latihan" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'latihan' ? 'bg-emerald-600/30 text-emerald-300 border border-emerald-500/30' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    <i class="fa-solid fa-bullseye mr-1"></i>Formatif & Try Out
                </a>
                <a href="exams.php?tab=ppdb" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'ppdb' ? 'bg-amber-500/20 text-amber-300 border border-amber-500/40' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    <i class="fa-solid fa-graduation-cap mr-1 text-amber-400"></i>CBT Seleksi PPDB
                </a>
                <?php if ($can_manage): ?>
                    <a href="exams.php?tab=proctoring" 
                       class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'proctoring' ? 'bg-emerald-600/30 text-emerald-300 border border-emerald-500/30' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                        <i class="fa-solid fa-desktop mr-1 text-emerald-400"></i>Jadwal Mengawas Saya
                    </a>
                <?php endif; ?>
            </div>

            <!-- Jenjang Filter Pills -->
            <div class="flex items-center gap-1 overflow-x-auto">
                <span class="text-[11px] text-slate-400 font-semibold mr-1 hidden sm:inline">Jenjang:</span>
                <?php foreach (EXAM_EDUCATION_LEVELS as $lvl_k => $lvl_v): ?>
                    <a href="exams.php?level=<?= urlencode($lvl_k) ?><?= !empty($tab) && $tab !== 'all' ? '&tab=' . urlencode($tab) : '' ?><?= !empty($filter_cat) ? '&category=' . urlencode($filter_cat) : '' ?>" 
                       class="rounded-lg px-2.5 py-1 text-[11px] font-bold transition <?= ($filter_level === $lvl_k || ($filter_level === '' && $lvl_k === 'semua')) ? 'bg-blue-600 text-white shadow-sm' : 'bg-white/5 text-slate-400 hover:text-white' ?>">
                        <?= strtoupper($lvl_k) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Filter Kelas & Search Input -->
        <form method="GET" class="flex flex-col sm:flex-row items-center gap-2 w-full">
            <?php if ($tab !== 'all'): ?><input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>"><?php endif; ?>
            <?php if ($filter_cat !== ''): ?><input type="hidden" name="category" value="<?= htmlspecialchars($filter_cat) ?>"><?php endif; ?>
            <?php if ($filter_level !== ''): ?><input type="hidden" name="level" value="<?= htmlspecialchars($filter_level) ?>"><?php endif; ?>

            <?php if ($can_manage && !empty($classes_list)): ?>
                <div class="w-full sm:w-56">
                    <select name="class_id" onchange="this.form.submit()" 
                            class="w-full rounded-xl border border-white/10 bg-slate-900/80 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                        <option value="">Semua Target Kelas</option>
                        <?php foreach ($classes_list as $cls): ?>
                            <option value="<?= $cls['id'] ?>" <?= $filter_class == $cls['id'] ? 'selected' : '' ?>>
                                Kelas <?= htmlspecialchars($cls['name']) ?> (Tingkat <?= htmlspecialchars($cls['grade_level']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="relative flex-1 w-full">
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Cari judul ujian atau mata pelajaran..." 
                       class="w-full rounded-xl border border-white/10 bg-slate-900/60 px-3.5 py-2 text-xs sm:text-sm text-white placeholder-slate-500 focus:border-blue-500 focus:outline-none">
            </div>
            <button type="submit" class="w-full sm:w-auto rounded-xl bg-white/10 hover:bg-white/15 px-4 py-2 text-xs sm:text-sm font-semibold text-white transition">
                <i class="fa-solid fa-magnifying-glass mr-1"></i> Cari
            </button>
            <?php if ($search !== '' || $filter_cat !== '' || $tab !== 'all' || $filter_level !== '' || $filter_class > 0): ?>
                <a href="exams.php" class="w-full sm:w-auto text-center rounded-xl border border-white/10 px-3.5 py-2 text-xs font-semibold text-slate-400 hover:bg-white/5 transition">
                    Reset Filter
                </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Exam Cards List -->
    <?php if (empty($exams_list)): ?>
        <div class="rounded-3xl border border-white/10 bg-slate-900/40 p-12 text-center">
            <span class="text-4xl block mb-3 text-slate-600"><i class="fa-solid fa-inbox"></i></span>
            <h3 class="text-lg font-bold text-white">Belum Ada Ujian / Latihan</h3>
            <p class="text-sm text-slate-400 mt-1 max-w-md mx-auto">
                Tidak ada data asesmen yang sesuai dengan filter saat ini.
                <?php if ($can_manage): ?>
                    Silakan buat paket ujian atau latihan baru dengan tombol di atas.
                <?php endif; ?>
            </p>
        </div>
    <?php else: ?>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
            <?php foreach ($exams_list as $e): ?>
                <?php 
                    $cat_info = [
                        'label' => getExamCategoryLabel($e['category']),
                        'badge' => getExamCategoryBadge($e['category']),
                        'icon'  => getExamCategoryIcon($e['category']),
                    ];
                    $is_submitted = ($user_role === 'siswa' && isset($e['student_submitted_at']) && $e['student_submitted_at'] !== null);
                    $has_passed = ($is_submitted && $e['student_score'] >= $e['passing_grade']);
                    $is_flexible = ($e['duration_minutes'] == 0);

                    // Validasi Waktu Jadwal
                    $now = time();
                    $start_ts = !empty($e['start_time']) ? strtotime($e['start_time']) : null;
                    $due_ts = strtotime($e['due_date']);
                    $is_upcoming = ($start_ts !== null && $now < $start_ts);
                    $is_expired = ($now > $due_ts);

                    // Status Remedial
                    $has_remedial_permission = ($user_role === 'siswa' && !empty($e['remedial_granted']) && $e['remedial_granted'] == 1);
                ?>
                <div class="flex flex-col justify-between rounded-3xl border border-white/10 bg-gradient-to-b from-slate-900/80 to-slate-950 p-5 shadow-xl hover:border-white/20 transition group">
                    <div>
                        <!-- Badges Row -->
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                            <span class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-bold <?= $cat_info['badge'] ?>">
                                <span><?= $cat_info['icon'] ?></span>
                                <span><?= htmlspecialchars($cat_info['label']) ?></span>
                            </span>

                            <div class="flex items-center gap-1.5 flex-wrap">
                                <?php if (!empty($e['is_my_proctoring'])): ?>
                                    <span class="rounded-lg border border-emerald-500/40 bg-emerald-500/20 px-2 py-0.5 text-[11px] font-bold text-emerald-300" title="Anda ditugaskan sebagai Pengawas Ruang">
                                        <i class="fa-solid fa-desktop mr-1 text-emerald-400"></i>Anda Pengawas
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($e['is_ppdb'])): ?>
                                    <span class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[11px] font-bold text-amber-300" title="Digunakan untuk Ujian Seleksi PPDB">
                                        <i class="fa-solid fa-graduation-cap mr-1 text-amber-400"></i>CBT PPDB
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($e['token'])): ?>
                                    <?php if ($can_manage): ?>
                                        <span class="rounded-lg border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-bold text-purple-300" title="Token Akses Siswa">
                                            <i class="fa-solid fa-key mr-1"></i>Token: <?= htmlspecialchars($e['token']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="rounded-lg border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-semibold text-purple-300">
                                            <i class="fa-solid fa-lock mr-1"></i>Wajib Token
                                        </span>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php if ($is_flexible): ?>
                                    <span class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 px-2 py-0.5 text-[11px] font-semibold text-emerald-300">
                                        <i class="fa-solid fa-bolt mr-1"></i>Fleksibel
                                    </span>
                                <?php else: ?>
                                    <span class="rounded-lg border border-amber-500/20 bg-amber-500/10 px-2 py-0.5 text-[11px] font-semibold text-amber-300">
                                        <i class="fa-regular fa-clock mr-1"></i><?= $e['duration_minutes'] ?> Mnt
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['randomize_questions'])): ?>
                                    <span class="rounded-lg border border-cyan-500/30 bg-cyan-500/10 px-2 py-0.5 text-[11px] font-semibold text-cyan-300" title="Soal Diacak Otomatis">
                                        <i class="fa-solid fa-shuffle mr-1"></i>Acak
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['hide_answers_until_due'])): ?>
                                    <span class="rounded-lg border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-semibold text-purple-300" title="Kunci Dirahasiakan Hingga Due Date">
                                        <i class="fa-solid fa-lock mr-1"></i>Kunci Dirahasiakan
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['lockdown_enabled'])): ?>
                                    <span class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 text-[11px] font-semibold text-rose-300" title="Exam Lockdown Browser: Toleransi 3x Pindah Tab">
                                        <i class="fa-solid fa-shield-halved mr-1"></i>Lockdown 3x
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['allowed_ip_range'])): ?>
                                    <span class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[11px] font-semibold text-amber-300" title="Dibatasi hanya untuk Jaringan Lab Komputer: <?= htmlspecialchars($e['allowed_ip_range']) ?>">
                                        <i class="fa-solid fa-network-wired mr-1"></i>Lab Restricted
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Schedule Status Badge -->
                        <div class="mb-2">
                            <?php if ($is_upcoming): ?>
                                <span class="inline-flex items-center gap-1 rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300">
                                    <i class="fa-regular fa-clock mr-1"></i>Dibuka: <?= date('d M Y, H:i', $start_ts) ?> WIB
                                </span>
                            <?php elseif ($is_expired): ?>
                                <span class="inline-flex items-center gap-1 rounded-md border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 text-[10px] font-bold text-rose-300">
                                    <i class="fa-solid fa-circle-xmark mr-1"></i>Batas Waktu Berakhir
                                </span>
                            <?php else: ?>
                                <span class="inline-flex items-center gap-1 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300">
                                    <i class="fa-solid fa-circle text-emerald-400 text-[8px] mr-1"></i>Sedang Berlangsung
                                </span>
                            <?php endif; ?>
                        </div>

                        <!-- Title & Subject -->
                        <div class="flex items-center gap-1.5 flex-wrap mb-1.5">
                            <span class="inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[10px] font-bold <?= getExamLevelBadge($e['education_level'] ?? 'semua') ?>">
                                <span><i class="fa-solid fa-graduation-cap"></i></span>
                                <span><?= htmlspecialchars(getExamLevelLabel($e['education_level'] ?? 'semua')) ?></span>
                            </span>
                            <span class="inline-flex items-center gap-1 rounded-md border border-blue-500/30 bg-blue-500/10 px-2 py-0.5 text-[10px] font-bold text-blue-300">
                                <i class="fa-solid fa-users-rectangle"></i>
                                <span><?= !empty($e['target_class_name']) ? 'Kelas ' . htmlspecialchars($e['target_class_name']) : 'Semua Kelas' ?></span>
                            </span>
                        </div>

                        <span class="text-xs font-semibold uppercase tracking-wider text-blue-400">
                            <?= htmlspecialchars($e['subject']) ?>
                        </span>
                        <h2 class="text-lg font-bold text-white mt-1 group-hover:text-blue-300 transition line-clamp-2">
                            <?= htmlspecialchars($e['title']) ?>
                        </h2>

                        <?php if (!empty($e['description'])): ?>
                            <p class="mt-2 text-xs text-slate-400 line-clamp-2 leading-relaxed">
                                <?= htmlspecialchars($e['description']) ?>
                            </p>
                        <?php endif; ?>

                        <!-- Metadata Grid -->
                        <div class="mt-4 grid grid-cols-2 gap-2 border-t border-white/5 pt-3 text-xs text-slate-400">
                            <div>
                                <span class="block text-[10px] text-slate-500">Guru Pembuat:</span>
                                <span class="font-medium text-slate-300"><?= htmlspecialchars($e['teacher_name']) ?></span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-slate-500">KKM Kelulusan:</span>
                                <span class="font-semibold text-white"><?= $e['passing_grade'] ?> / 100</span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-slate-500">Batas Waktu:</span>
                                <span class="font-medium text-slate-300"><?= date('d M Y, H:i', strtotime($e['due_date'])) ?></span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-slate-500">Jumlah Soal:</span>
                                <span class="font-semibold text-blue-400"><?= $e['question_count'] ?> Butir</span>
                            </div>
                        </div>

                        <!-- Status Siswa (Khusus Siswa) -->
                        <?php if ($user_role === 'siswa'): ?>
                            <?php if ($has_remedial_permission): ?>
                                <div class="mt-4 rounded-2xl border border-amber-500/40 bg-amber-500/15 p-3 text-xs text-amber-200">
                                    <div class="flex items-center gap-2">
                                        <span class="text-base text-amber-400"><i class="fa-solid fa-rotate"></i></span>
                                        <div>
                                            <p class="font-bold text-white">Izin Remedial Diberikan Guru!</p>
                                            <p class="text-[10px] text-amber-300/90">
                                                Nilai sebelumnya: <strong><?= number_format($e['student_score'], 0) ?></strong>. Anda dapat mengerjakan ulang untuk perbaikan nilai.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="mt-4 rounded-2xl border p-3 text-xs flex items-center justify-between <?= $is_submitted ? ($has_passed ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300') : 'border-blue-500/30 bg-blue-500/10 text-blue-300' ?>">
                                    <div class="flex items-center gap-2">
                                        <span class="text-base"><?= $is_submitted ? ($has_passed ? '<i class="fa-solid fa-circle-check text-emerald-400"></i>' : '<i class="fa-solid fa-triangle-exclamation text-rose-400"></i>') : '<i class="fa-solid fa-thumbtack text-slate-400"></i>' ?></span>
                                        <div>
                                            <p class="font-bold">
                                                <?= $is_submitted ? 'Sudah Dikerjakan' : 'Belum Dikerjakan' ?>
                                            </p>
                                            <p class="text-[10px] opacity-80">
                                                <?= $is_submitted ? ($has_passed ? 'Memenuhi KKM' : 'Perlu Remedial') : 'Silakan kerjakan saat jadwal dibuka' ?>
                                            </p>
                                        </div>
                                    </div>
                                    <?php if ($is_submitted): ?>
                                        <div class="text-right">
                                            <span class="text-xs font-semibold block text-slate-400">Nilai</span>
                                            <span class="text-base font-extrabold text-white"><?= number_format($e['student_score'], 0) ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <!-- Action Buttons Footer -->
                    <div class="mt-5 border-t border-white/5 pt-4 flex flex-wrap items-center justify-between gap-2">
                        <?php if ($can_manage): ?>
                            <!-- Guru / Admin Actions -->
                            <div class="flex items-center gap-1.5 flex-wrap w-full sm:w-auto">
                                <a href="exam_questions.php?id=<?= $e['id'] ?>" 
                                   class="inline-flex items-center justify-center gap-1 text-center rounded-xl bg-white/10 hover:bg-white/20 px-2.5 py-1.5 text-xs font-semibold text-white transition" title="Kelola Butir Soal">
                                    <i class="fa-solid fa-list-ol"></i> Soal (<?= $e['question_count'] ?>)
                                </a>
                                <a href="exam_results.php?id=<?= $e['id'] ?>&tab=scores" 
                                   class="inline-flex items-center justify-center gap-1 text-center rounded-xl bg-blue-600/20 hover:bg-blue-600/30 border border-blue-500/30 px-2.5 py-1.5 text-xs font-semibold text-blue-300 transition" title="Rekap Nilai Siswa">
                                    <i class="fa-solid fa-chart-column"></i> Nilai (<?= $e['submission_count'] ?>)
                                </a>
                                <a href="exam_results.php?id=<?= $e['id'] ?>&tab=proctor" 
                                   class="inline-flex items-center justify-center gap-1 text-center rounded-xl bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/30 px-2.5 py-1.5 text-xs font-semibold text-emerald-300 transition" title="Konsol Pengawas Ruang">
                                    <i class="fa-solid fa-desktop"></i> Pengawas
                                </a>
                                <button type="button" 
                                        onclick="openProctorModal(<?= $e['id'] ?>, '<?= addslashes(htmlspecialchars($e['title'])) ?>', '<?= htmlspecialchars($e['proctors_info'] ?? '') ?>')"
                                        class="rounded-xl border border-purple-500/30 bg-purple-500/10 hover:bg-purple-500/20 px-2.5 py-1.5 text-xs font-semibold text-purple-300 transition cursor-pointer" title="Kelola Penugasan Pengawas Ruang">
                                    <i class="fa-solid fa-user-shield"></i>
                                </button>
                            </div>
                            <form method="POST" class="inline" onsubmit="return confirm('Apakah Anda yakin ingin menghapus paket ujian/latihan ini beserta semua soalnya?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_exam">
                                <input type="hidden" name="delete_id" value="<?= $e['id'] ?>">
                                <button type="submit" class="rounded-xl border border-red-500/20 bg-red-500/10 hover:bg-red-500/20 p-2 text-xs font-semibold text-red-400 transition cursor-pointer" title="Hapus">
                                    <i class="fa-solid fa-trash"></i>
                                </button>
                            </form>
                        <?php elseif ($user_role === 'siswa'): ?>
                            <!-- Siswa Actions -->
                            <?php if ($has_remedial_permission): ?>
                                <a href="exam_take.php?id=<?= $e['id'] ?>&remedial=1" 
                                   class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-amber-600 hover:bg-amber-500 shadow-lg shadow-amber-500/25 px-4 py-2 text-xs font-extrabold text-white transition cursor-pointer">
                                    <i class="fa-solid fa-rotate"></i> Kerjakan Remedial Sekarang
                                </a>
                            <?php elseif ($is_submitted): ?>
                                <a href="exam_results.php?id=<?= $e['id'] ?>" 
                                   class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/30 px-4 py-2 text-xs font-bold text-emerald-300 transition">
                                    <i class="fa-solid fa-magnifying-glass"></i> Lihat Nilai & Pembahasan Soal
                                </a>
                            <?php elseif ($is_upcoming): ?>
                                <button disabled class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-slate-800 text-slate-500 px-4 py-2 text-xs font-semibold cursor-not-allowed">
                                    <i class="fa-regular fa-clock"></i> Belum Dimulai (<?= date('H:i', $start_ts) ?> WIB)
                                </button>
                            <?php elseif ($is_expired): ?>
                                <button disabled class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-slate-800 text-slate-500 px-4 py-2 text-xs font-semibold cursor-not-allowed">
                                    <i class="fa-solid fa-circle-xmark"></i> Waktu Ujian Berakhir
                                </button>
                            <?php else: ?>
                                <?php if ($e['question_count'] > 0): ?>
                                    <a href="exam_take.php?id=<?= $e['id'] ?>" 
                                       class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-blue-600 hover:bg-blue-500 shadow-lg shadow-blue-500/25 px-4 py-2 text-xs font-bold text-white transition cursor-pointer">
                                        <i class="fa-solid fa-pen"></i> Mulai Kerjakan <?= !empty($e['token']) ? '<i class="fa-solid fa-lock ml-1 text-xs"></i>' : '' ?>
                                    </a>
                                <?php else: ?>
                                    <button disabled class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-slate-800 text-slate-500 px-4 py-2 text-xs font-semibold cursor-not-allowed">
                                        <i class="fa-solid fa-hourglass-start"></i> Soal Belum Tersedia
                                    </button>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php else: ?>
                            <!-- Orang Tua / Staf Actions -->
                            <a href="exam_results.php?id=<?= $e['id'] ?>" 
                               class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-white/10 hover:bg-white/20 px-4 py-2 text-xs font-semibold text-slate-200 transition">
                                <i class="fa-solid fa-chart-column"></i> Lihat Rekap Nilai Siswa
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

</div>

<!-- Modal Tambah Ujian / Latihan (Guru & Admin) -->
<?php if ($can_manage): ?>
<div id="createExamModal" class="hidden fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm overflow-y-auto">
    <div class="relative w-full max-w-xl rounded-3xl border border-white/15 bg-slate-900 p-6 sm:p-8 shadow-2xl">
        <div class="flex items-center justify-between mb-5 border-b border-white/10 pb-4">
            <h2 class="text-xl font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-plus text-blue-400"></i> Buat Paket Ujian / Latihan
            </h2>
            <button onclick="document.getElementById('createExamModal').classList.add('hidden')" 
                    class="rounded-lg p-1.5 text-slate-400 hover:text-white hover:bg-white/10 transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="exams.php" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_exam">

            <!-- Jenjang Pendidikan & Target Kelas -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Jenjang Sekolah <span class="text-red-400">*</span>
                    </label>
                    <select name="education_level" required 
                            class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                        <option value="semua">Semua Jenjang (Lintas Tingkat)</option>
                        <option value="sd">SD (Sekolah Dasar)</option>
                        <option value="smp">SMP (Sekolah Menengah Pertama)</option>
                        <option value="sma">SMA (Sekolah Menengah Atas)</option>
                        <option value="smk">SMK (Sekolah Menengah Kejuruan)</option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Target Kelas (Rombel)
                    </label>
                    <select name="class_id" 
                            class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                        <option value="">Semua Kelas (Terbuka Bebas)</option>
                        <?php foreach ($classes_list as $cls): ?>
                            <option value="<?= $cls['id'] ?>">Kelas <?= htmlspecialchars($cls['name']) ?> (Tingkat <?= htmlspecialchars($cls['grade_level']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Kategori Asesmen (Kurikulum Merdeka & K13 Terpadu) -->
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                    Kategori Asesmen <span class="text-red-400">*</span>
                </label>
                <select name="category" required 
                        class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <optgroup label="ASESMEN SUMATIF (KURIKULUM MERDEKA & K13)">
                        <option value="sts" selected>Sumatif Tengah Semester (STS / UTS)</option>
                        <option value="sas">Sumatif Akhir Semester (SAS / PAS)</option>
                        <option value="sat">Sumatif Akhir Tahun (SAT / PAT / UKK)</option>
                        <option value="slm">Sumatif Lingkup Materi / Ulangan Harian (SLM / UH)</option>
                        <option value="us">Asesmen Sekolah / Ujian Sekolah (Kelulusan)</option>
                    </optgroup>
                    <optgroup label="ASESMEN FORMATIF & SIMULASI">
                        <option value="tryout">Try Out / Simulasi Ujian (SNBT / ANBK)</option>
                        <option value="kuis">Latihan Mandiri & Kuis Formatif</option>
                    </optgroup>
                    <optgroup label="KATEGORI KONVENSIONAL (K13)">
                        <option value="uts">Ujian Tengah Semester (UTS Kuno)</option>
                        <option value="ukk">Ujian Kenaikan Kelas (UKK Kuno)</option>
                        <option value="ujian_harian">Ujian Harian Fleksibel</option>
                        <option value="latihan_harian">Latihan Harian</option>
                        <option value="latihan_mingguan">Latihan Mingguan</option>
                        <option value="latihan_bulanan">Latihan Bulanan</option>
                    </optgroup>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <!-- Mata Pelajaran -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Mata Pelajaran <span class="text-red-400">*</span>
                    </label>
                    <input type="text" name="subject" required placeholder="Contoh: Matematika" 
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>

                <!-- KKM (Passing Grade) -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        KKM Kelulusan (0-100)
                    </label>
                    <input type="number" name="passing_grade" min="0" max="100" value="75" required
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
            </div>

            <!-- Judul Ujian -->
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                    Judul Ujian / Latihan <span class="text-red-400">*</span>
                </label>
                <input type="text" name="title" required placeholder="Contoh: UTS Semester Ganjil TA 2026/2027" 
                       class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
            </div>

            <!-- Token Ujian & Durasi -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <!-- Token Ujian -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Token Ujian (Opsional)
                    </label>
                    <div class="flex items-center gap-1.5">
                        <input type="text" id="tokenInput" name="token" placeholder="Misal: UTS8A" maxlength="15"
                               class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-sm text-white font-mono uppercase focus:border-blue-500 focus:outline-none">
                        <button type="button" onclick="generateRandomToken()" 
                                class="shrink-0 rounded-xl bg-white/10 hover:bg-white/20 px-3 py-2 text-xs font-bold text-slate-200 transition cursor-pointer" 
                                title="Generate Token Otomatis">
                            <i class="fa-solid fa-dice mr-1"></i>Acak
                        </button>
                    </div>
                    <span class="text-[10px] text-slate-400 mt-1 block">Kosongkan jika ujian bebas token.</span>
                </div>

                <!-- Durasi Pengerjaan -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Durasi Menit (0 = Fleksibel)
                    </label>
                    <input type="number" name="duration_minutes" min="0" max="360" value="60" required
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <span class="text-[10px] text-slate-400 mt-1 block">Isi 0 untuk latihan santai tanpa timer.</span>
                </div>
            </div>

            <!-- Jadwal Waktu: Jam Mulai & Batas Waktu -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Waktu Mulai Ujian (Start Time)
                    </label>
                    <input type="datetime-local" name="start_time" 
                           value="<?= date('Y-m-d\TH:i') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                    <span class="text-[10px] text-slate-400 mt-1 block">Siswa belum bisa masuk sebelum jam ini.</span>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        Batas Waktu Selesai (Due Date) <span class="text-red-400">*</span>
                    </label>
                    <input type="datetime-local" name="due_date" required 
                           value="<?= date('Y-m-d\TH:i', strtotime('+5 days')) ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                    <span class="text-[10px] text-slate-400 mt-1 block">Ujian ditutup setelah tanggal ini.</span>
                </div>
            </div>

            <!-- Deskripsi / Petunjuk -->
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                    Petunjuk Pengerjaan & Cakupan Materi
                </label>
                <textarea name="description" rows="2" placeholder="Tuliskan petunjuk pengerjaan atau bab yang diujikan..." 
                          class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2 text-xs text-white focus:border-blue-500 focus:outline-none"></textarea>
            </div>

            <!-- Acak Soal Checkbox -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="rounded-2xl border border-white/10 bg-slate-800/60 p-3.5 flex items-start gap-3">
                    <input type="checkbox" name="randomize_questions" id="randomize_questions" value="1" checked
                           class="h-4 w-4 mt-0.5 rounded border-white/20 bg-slate-900 text-blue-600 focus:ring-blue-500">
                    <label for="randomize_questions" class="text-xs text-slate-300 cursor-pointer">
                        <strong class="text-white block"><i class="fa-solid fa-shuffle mr-1 text-blue-400"></i>Acak Urutan Soal</strong>
                        Urutan nomor soal akan diacak per siswa.
                    </label>
                </div>
                <div class="rounded-2xl border border-white/10 bg-slate-800/60 p-3.5 flex items-start gap-3">
                    <input type="checkbox" name="shuffle_options" id="shuffle_options" value="1" checked
                           class="h-4 w-4 mt-0.5 rounded border-white/20 bg-slate-900 text-indigo-600 focus:ring-indigo-500">
                    <label for="shuffle_options" class="text-xs text-slate-300 cursor-pointer">
                        <strong class="text-white block"><i class="fa-solid fa-shuffle mr-1 text-indigo-400"></i>Acak Opsi Jawaban (A-E)</strong>
                        Urutan pilihan jawaban (A, B, C, D, E) diacak otomatis per siswa.
                    </label>
                </div>
            </div>

            <!-- Model Penskoran (Standar Kurikulum Merdeka & AKM) -->
            <div class="rounded-2xl border border-indigo-500/30 bg-indigo-500/5 p-3.5 space-y-1.5">
                <label class="block text-xs font-bold uppercase tracking-wider text-indigo-300">
                    <i class="fa-solid fa-scale-balanced mr-1 text-indigo-400"></i>Model Penskoran PG Kompleks (AKM)
                </label>
                <select name="scoring_type" class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs text-white focus:border-indigo-500 focus:outline-none">
                    <option value="partial_credit" selected>Penskoran Proporsional / Parsial (Standar Resmi AKM Kemendikbud - Jawaban benar sebagian tetap dapat poin proporsional)</option>
                    <option value="standard">Penskoran Konvensional / All-or-Nothing (Hanya dapat nilai jika memilih seluruh kunci benar persis)</option>
                </select>
            </div>

            <!-- Exam Browser Lockdown Mode Checkbox -->
            <div class="rounded-2xl border border-rose-500/30 bg-rose-500/5 p-3.5 flex items-start gap-3">
                <input type="checkbox" name="lockdown_enabled" id="lockdown_enabled" value="1" checked
                       class="h-4 w-4 mt-0.5 rounded border-rose-400/40 bg-slate-900 text-rose-500 focus:ring-rose-500">
                <label for="lockdown_enabled" class="text-xs text-slate-300 cursor-pointer">
                    <strong class="text-rose-300 block"><i class="fa-solid fa-shield-halved mr-1 text-rose-400"></i>Exam Browser / Lockdown Mode (Toleransi 3x Pindah Tab)</strong>
                    Mendeteksi saat siswa berpindah tab, membuka jendela lain, keluar fullscreen, atau mencoba membuka inspect element. Toleransi maksimal 3 kali sebelum ujian otomatis terkunci & di-submit ke server.
                </label>
            </div>

            <!-- Pembatasan Jaringan IP Lab Komputer -->
            <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-3.5 space-y-2">
                <div class="flex items-center gap-2 text-xs font-bold text-blue-300">
                    <i class="fa-solid fa-network-wired text-sm"></i>
                    <span>Pembatasan IP / Subnet Lab Komputer Sekolah (Opsional)</span>
                </div>
                <input type="text" name="allowed_ip_range" placeholder="Contoh: 192.168.1.0/24, 10.0.0.0/8, 127.0.0.1" 
                       class="w-full rounded-xl border border-white/10 bg-slate-900 px-3.5 py-2 text-xs text-white font-mono placeholder:text-slate-500 focus:border-blue-500 focus:outline-none">
                <p class="text-[11px] text-slate-400 leading-relaxed">
                    Ujian hanya dapat diakses melalui jaringan lokal Lab Komputer sekolah yang sesuai daftar IP/CIDR di atas. <strong>Kosongkan jika ujian boleh diakses fleksibel dari mana saja (rumah/laptop pribadi).</strong>
                </p>
            </div>

            <!-- Sembunyikan Kunci Checkbox -->
            <div class="rounded-2xl border border-white/10 bg-slate-800/60 p-3.5 flex items-start gap-3">
                <input type="checkbox" name="hide_answers_until_due" id="hide_answers_until_due" value="1" checked 
                       class="h-4 w-4 mt-0.5 rounded border-white/20 bg-slate-900 text-purple-600 focus:ring-purple-500">
                <label for="hide_answers_until_due" class="text-xs text-slate-300 cursor-pointer">
                    <strong class="text-white block"><i class="fa-solid fa-lock mr-1 text-purple-400"></i>Rahasiakan Kunci Jawaban Hingga Batas Ujian Berakhir</strong>
                    Siswa tidak dapat melihat kunci jawaban dan pembahasan sebelum batas waktu ujian (<em class="text-amber-300">due date</em>) resmi ditutup untuk mencegah kebocoran ke siswa lain.
                </label>
            </div>

            <!-- PPDB Entrance Test Checkbox -->
            <div class="rounded-2xl border border-amber-500/20 bg-amber-500/5 p-3.5 flex items-start gap-3">
                <input type="checkbox" name="is_ppdb" id="is_ppdb" value="1" 
                       class="h-4 w-4 mt-0.5 rounded border-amber-400/40 bg-slate-900 text-amber-500 focus:ring-amber-500">
                <label for="is_ppdb" class="text-xs text-slate-300 cursor-pointer">
                    <strong class="text-amber-300 block"><i class="fa-solid fa-graduation-cap mr-1 text-amber-400"></i>Gunakan sebagai Ujian CBT Seleksi PPDB</strong>
                    Paket asesmen ini dapat dikerjakan secara mandiri oleh calon peserta didik baru (PPDB) melalui Portal PPDB Online dengan nomor pendaftaran mereka.
                </label>
            </div>

            <!-- Submit Button -->
            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('createExamModal').classList.add('hidden')" 
                        class="rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-400 hover:bg-white/5 transition">
                    Batal
                </button>
                <button type="submit" 
                        class="rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-blue-500 shadow-lg shadow-blue-500/30 transition inline-flex items-center gap-2">
                    Lanjut Isi Butir Soal <i class="fa-solid fa-arrow-right"></i>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function generateRandomToken() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    let token = '';
    for (let i = 0; i < 5; i++) {
        token += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    document.getElementById('tokenInput').value = token;
}
</script>
<!-- Modal Panduan Lengkap Semua Role -->
<div id="allRolesGuideModal" class="hidden fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-md overflow-y-auto">
    <div class="relative w-full max-w-3xl rounded-3xl border border-white/15 bg-slate-900 p-6 sm:p-8 shadow-2xl space-y-6">
        <div class="flex items-center justify-between border-b border-white/10 pb-4">
            <div class="flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-blue-600/20 border border-blue-500/30 text-lg text-blue-400">
                    <i class="fa-solid fa-book-open"></i>
                </span>
                <div>
                    <h2 class="text-lg sm:text-xl font-bold text-white">Panduan Lengkap Modul Ujian & Latihan</h2>
                    <p class="text-xs text-slate-400">Petunjuk praktis hak akses dan alur kerja untuk setiap peran di sekolah.</p>
                </div>
            </div>
            <button type="button" onclick="document.getElementById('allRolesGuideModal').classList.add('hidden')" 
                    class="rounded-xl bg-white/5 hover:bg-white/10 p-2 text-slate-400 hover:text-white transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Role Tabs in Modal -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 border-b border-white/10 pb-3">
            <button type="button" onclick="switchModalGuideTab('siswa')" id="btnGuideSiswa" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition bg-blue-600 text-white shadow-sm cursor-pointer">
                <i class="fa-solid fa-user-graduate"></i> Siswa
            </button>
            <button type="button" onclick="switchModalGuideTab('guru')" id="btnGuideGuru" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-chalkboard-user"></i> Guru
            </button>
            <button type="button" onclick="switchModalGuideTab('ortu')" id="btnGuideOrtu" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-users"></i> Orang Tua
            </button>
            <button type="button" onclick="switchModalGuideTab('admin')" id="btnGuideAdmin" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-shield-halved"></i> Admin & Staf
            </button>
        </div>

        <!-- Content Siswa -->
        <div id="guideContentSiswa" class="space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-bullseye text-blue-400"></i> Langkah Pengerjaan Siswa
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white">Jadwal Ujian:</strong> Pastikan Anda masuk pada saat jam mulai ujian telah dibuka. Jika belum tiba, layar akan menampilkan countdown waktu pelaksanaan.</li>
                <li><strong class="text-white">Token Akses:</strong> Untuk ujian resmi (UTS/UKK/UH), masukkan token yang dibagikan oleh guru pengawas Anda.</li>
                <li><strong class="text-white">Autosave Real-Time:</strong> Setiap nomor yang Anda pilih otomatis tersimpan di memori browser. Jika perangkat mati atau koneksi putus, jawaban Anda aman dan tidak hilang.</li>
                <li><strong class="text-white">Palet Nomor & Ragu-Ragu:</strong> Gunakan tombol kuning <em class="text-amber-300">Ragu-Ragu</em> jika belum yakin, dan klik kotak nomor di sebelah kanan untuk berpindah soal secara instan.</li>
                <li><strong class="text-white">Aturan Anti-Curang:</strong> Jangan membuka tab lain atau berganti aplikasi saat ujian berlangsung untuk menghindari peringatan kecurangan dan diskualifikasi.</li>
                <li><strong class="text-white">Remedial:</strong> Jika nilai Anda di bawah KKM dan guru memberikan izin perbaikan, tombol <em class="text-amber-300">Kerjakan Remedial</em> akan muncul di akun Anda.</li>
            </ul>
        </div>

        <!-- Content Guru -->
        <div id="guideContentGuru" class="hidden space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-book-open text-purple-400"></i> Langkah Pengelolaan Guru
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white">Membuat Paket Baru:</strong> Klik <em>+ Buat Ujian / Latihan</em>, pilih 1 dari 6 kategori asesmen, tentukan standar KKM, durasi menit (atau 0 untuk latihan santai), dan centang opsi acak soal (shuffle).</li>
                <li><strong class="text-white">Membuat Soal:</strong> Anda dapat menginput manual butir soal dengan gambar (file upload / link URL), kunci jawaban, serta teks penjelasan materi.</li>
                <li><strong class="text-white">Impor Massal CSV:</strong> Gunakan tombol <em>Unduh Template CSV</em> di halaman Kelola Soal untuk menyiapkan puluhan soal di Excel dan mengunggahnya sekali jalan.</li>
                <li><strong class="text-white">Memberikan Izin Remedial:</strong> Buka halaman Rekap Nilai, klik tombol <em>Izinkan Remedial</em> pada baris siswa yang belum tuntas mencapai KKM.</li>
                <li><strong class="text-white">Ekspor Nilai Kelas:</strong> Klik tombol <em>Unduh CSV / Excel</em> untuk mengunduh rekapitulasi nilai rapor yang siap dicetak atau diolah di Excel.</li>
            </ul>
        </div>

        <!-- Content Ortu -->
        <div id="guideContentOrtu" class="hidden space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-users text-emerald-400"></i> Pendampingan Belajar Wali Murid
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white">Transparansi Skor:</strong> Wali murid dapat langsung memantau perolehan nilai putra/putrinya segera setelah ujian diselesaikan.</li>
                <li><strong class="text-white">Status Kelulusan KKM:</strong> Sistem memberikan label hijau <em>Memenuhi KKM</em> atau merah <em>Perlu Remedial</em> secara objektif.</li>
                <li><strong class="text-white">Evaluasi Pembahasan:</strong> Klik <em>Lihat Rekap Nilai</em> untuk membaca butir soal yang dijawab salah oleh anak serta mempelajari pembahasan yang disediakan guru.</li>
                <li><strong class="text-white">Riwayat Nilai Remedial:</strong> Anda dapat melihat perkembangan peningkatan nilai anak dari nilai awal sebelum remedial hingga nilai akhir yang dicapai.</li>
            </ul>
        </div>

        <!-- Content Admin -->
        <div id="guideContentAdmin" class="hidden space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-shield-halved text-rose-400"></i> Supervisi Asesmen Sekolah
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white">Monitoring Menyeluruh:</strong> Memantau seluruh paket ujian UTS, UKK, dan latihan harian dari seluruh dewan guru.</li>
                <li><strong class="text-white">Audit Nilai & Kepatuhan:</strong> Memeriksa tingkat kelulusan KKM sekolah dan mengekspor rekapitulasi nilai ke format CSV/Excel.</li>
                <li><strong class="text-white">Dukungan Teknis:</strong> Membantu guru dalam pengaturan token, jadwal pelaksanaan, dan pemeliharaan butir soal.</li>
            </ul>
        </div>

        <div class="flex justify-end pt-2 border-t border-white/10">
            <button type="button" onclick="document.getElementById('allRolesGuideModal').classList.add('hidden')" 
                    class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white transition">
                Tutup Panduan
            </button>
        </div>
    </div>
</div>

<script>
function switchModalGuideTab(role) {
    const roles = ['siswa', 'guru', 'ortu', 'admin'];
    roles.forEach(r => {
        const content = document.getElementById('guideContent' + r.charAt(0).toUpperCase() + r.slice(1));
        const btn = document.getElementById('btnGuide' + r.charAt(0).toUpperCase() + r.slice(1));
        if (content && btn) {
            if (r === role) {
                content.classList.remove('hidden');
                btn.className = "rounded-xl py-2 px-3 text-xs font-bold transition bg-blue-600 text-white shadow-sm";
            } else {
                content.classList.add('hidden');
                btn.className = "rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white";
            }
        }
    });
}
</script>

<!-- MODAL KELOLA PENUGASAN PENGAWAS RUANG UJIAN -->
<div id="proctorModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 overflow-y-auto">
    <div class="max-w-xl w-full rounded-3xl border border-purple-500/30 bg-slate-900 p-6 shadow-2xl space-y-5 my-8">
        <div class="flex items-start justify-between gap-4 border-b border-white/10 pb-4">
            <div>
                <span class="inline-flex items-center gap-1.5 rounded-md border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-bold text-purple-300">
                    <i class="fa-solid fa-user-shield"></i> SK Pengawas Ruang CBT
                </span>
                <h3 class="text-base font-black text-white mt-1" id="proctorModalExamTitle">Penugasan Pengawas Ruang</h3>
                <p class="text-xs text-slate-400">Pilih guru yang bertugas mengawasi ruang lab & rilis token ujian.</p>
            </div>
            <button type="button" onclick="closeProctorModal()" class="rounded-xl bg-white/5 hover:bg-white/10 p-2 text-slate-400 hover:text-white transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Daftar Pengawas Terdaftar -->
        <div class="space-y-2">
            <label class="block text-xs font-bold text-slate-300">Daftar Pengawas yang Ditugaskan:</label>
            <div id="proctorListContainer" class="space-y-2 max-h-48 overflow-y-auto pr-1">
                <!-- Diisi via JavaScript -->
            </div>
        </div>

        <!-- Form Tambah Pengawas Baru -->
        <form method="POST" action="exams.php" class="space-y-3 pt-3 border-t border-white/10">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="assign_proctor">
            <input type="hidden" name="exam_id" id="proctorModalExamId" value="">

            <div class="space-y-1">
                <label class="block text-xs font-bold text-slate-300">Pilih Staf / Guru / Admin Pengawas:</label>
                <select name="teacher_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-400">
                    <option value="">-- Pilih Pengawas (Guru / Staf / Admin) --</option>
                    <?php foreach ($teachers_list as $t): ?>
                        <option value="<?= $t['id'] ?>">[<?= strtoupper($t['role'] ?? 'guru') ?>] <?= htmlspecialchars($t['name']) ?> (<?= htmlspecialchars($t['email']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1">
                    <label class="block text-xs font-bold text-slate-300">Ruangan / Lab:</label>
                    <input type="text" name="room_name" value="Lab Komputer 1" required placeholder="Contoh: Lab Komputer 1" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-400">
                </div>
                <div class="space-y-1">
                    <label class="block text-xs font-bold text-slate-300">Sesi Ujian:</label>
                    <select name="session_number" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-400">
                        <option value="1">Sesi 1 (Pagi)</option>
                        <option value="2">Sesi 2 (Siang)</option>
                        <option value="3">Sesi 3 (Sore)</option>
                    </select>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-2">
                <button type="button" onclick="closeProctorModal()" class="rounded-xl px-4 py-2 text-xs text-slate-400 hover:bg-white/5 transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="rounded-xl bg-purple-600 hover:bg-purple-500 px-4 py-2 text-xs font-bold text-white transition shadow-sm cursor-pointer inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-plus"></i> Tugaskan Pengawas
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openProctorModal(examId, examTitle, proctorsInfo) {
    document.getElementById('proctorModalExamId').value = examId;
    document.getElementById('proctorModalExamTitle').innerText = 'Pengawas: ' + examTitle;

    const container = document.getElementById('proctorListContainer');
    container.innerHTML = '';

    if (!proctorsInfo || proctorsInfo.trim() === '') {
        container.innerHTML = '<div class="text-xs text-slate-500 italic p-3 bg-white/5 rounded-xl text-center">Belum ada pengawas khusus yang ditugaskan untuk ujian ini.</div>';
    } else {
        const items = proctorsInfo.split('||');
        items.forEach(item => {
            const parts = item.split(':');
            const pId = parts[0];
            const pName = parts[1];
            const pRoom = parts[2];
            const pSess = parts[3];
            const pToken = parts[4] || '-';

            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
            const pIdSafe = esc(pId);
            const pNameSafe = esc(pName);
            const pRoomSafe = esc(pRoom);
            const pSessSafe = esc(pSess);
            const pTokenSafe = esc(pToken);
            const examIdSafe = esc(examId);

            const card = document.createElement('div');
            card.className = "flex items-center justify-between p-2.5 rounded-xl border border-white/10 bg-slate-950/60 text-xs";
            card.innerHTML = `
                <div>
                    <strong class="text-white block font-bold">${pNameSafe}</strong>
                    <span class="text-[11px] text-purple-300 font-mono">${pRoomSafe} &bull; Sesi ${pSessSafe}</span>
                    <span class="text-[11px] text-emerald-400 font-mono ml-2 font-bold">[Token: ${pTokenSafe}]</span>
                </div>
                <div class="flex items-center gap-1.5">
                    <form method="POST" action="exams.php" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="release_token">
                        <input type="hidden" name="exam_id" value="${examIdSafe}">
                        <input type="hidden" name="proctor_id" value="${pIdSafe}">
                        <button type="submit" class="p-1.5 rounded-lg text-emerald-400 hover:bg-emerald-500/20 transition cursor-pointer" title="Rilis Token Baru">
                            <i class="fa-solid fa-arrows-rotate"></i>
                        </button>
                    </form>
                    <form method="POST" action="exams.php" onsubmit="return confirm('Hapus penugasan pengawas?');" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="remove_proctor">
                        <input type="hidden" name="proctor_id" value="${pIdSafe}">
                        <button type="submit" class="p-1.5 rounded-lg text-slate-400 hover:text-rose-400 hover:bg-rose-500/10 transition cursor-pointer" title="Hapus Pengawas">
                            <i class="fa-solid fa-trash-can"></i>
                        </button>
                    </form>
                </div>
            `;
            container.appendChild(card);
        });
    }

    document.getElementById('proctorModal').classList.remove('hidden');
}

function closeProctorModal() {
    document.getElementById('proctorModal').classList.add('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
