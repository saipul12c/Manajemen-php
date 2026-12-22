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
        $message = __t('faq.invalid_token', 'Token keamanan tidak valid.');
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
        $message = __t('exam.exams.judul_mata_pelajaran_dan_batas_waktu', 'Judul, mata pelajaran, dan batas waktu wajib diisi.');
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

        $message = __t('exam.exams.paket_ujian_latihan_berhasil_dihapus', 'Paket ujian/latihan berhasil dihapus.');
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

                $message = __t('exam.exams.pengawas_ruang_berhasil_ditugaskan', 'Pengawas ruang berhasil ditugaskan!');
                $message_type = "success";
            } elseif (!$can_assign) {
                $message = __t('exam.exams.anda_tidak_memiliki_izin_menugaskan', 'Anda tidak memiliki izin menugaskan pengawas untuk ujian ini.');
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
                $message = __t('exam.exams.penugasan_pengawas_berhasil_dihapus', 'Penugasan pengawas berhasil dihapus.');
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
                $message = __tf('exam.exams.token_baru_dirilis', ['token' => $new_token], 'Token baru berhasil dirilis: :token');
                $message_type = "success";
            } else {
                $message = __t('exam.exams.anda_tidak_memiliki_izin_merilis_token', 'Anda tidak memiliki izin merilis token ujian ini.');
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

$page_title = __t('exam.exams.ujian_latihan', 'Ujian & Latihan');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Header & Action Button -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
                <i class="fa-solid fa-file-pen text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.modul_ujian_latihan', 'Modul Ujian & Latihan')) ?>
            </h1>
            <p class="mt-1 text-sm text-slate-400">
                <?= htmlspecialchars(__t('exam.exams.sistem_terintegrasi_untuk_penilaian_uts', 'Sistem terintegrasi untuk Penilaian UTS, UKK, Ujian Harian Fleksibel, dan Latihan Belajar.')) ?>
            </p>
        </div>

        <?php if ($can_manage): ?>
            <button onclick="document.getElementById('createExamModal').classList.remove('hidden')" 
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 hover:bg-blue-500 transition cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('exam.exams.buat_ujian_latihan', 'Buat Ujian / Latihan')) ?>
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
                        <?= htmlspecialchars(__t('exam.exams.petunjuk_panduan', 'Petunjuk & Panduan Sistem Asesmen')) ?>
                        <span class="rounded-lg px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider <?= getRoleBadge($user_role) ?>">
                            <?= htmlspecialchars(__t('exam.exams.role_anda', 'Role Anda:')) ?> <?= htmlspecialchars(getRoleLabel($user_role)) ?>
                        </span>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5">
                        <?= htmlspecialchars(__t('exam.exams.instruksi_praktis_untuk_memaksimalkan', 'Instruksi praktis untuk memaksimalkan fitur ujian, latihan, dan evaluasi hasil belajar.')) ?>
                    </p>
                </div>
            </div>

            <button type="button" onclick="document.getElementById('allRolesGuideModal').classList.remove('hidden')" 
                    class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5 shrink-0 cursor-pointer">
                <i class="fa-solid fa-book-open"></i> <?= htmlspecialchars(__t('exam.exams.baca_panduan_semua_role', 'Baca Panduan Semua Role')) ?>
            </button>
        </div>

        <!-- Konten Panduan Disesuaikan Khusus Role Saat Ini -->
        <?php if ($user_role === 'siswa'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-key text-amber-400"></i> <?= htmlspecialchars(__t('exam.exams.1_masuk_token_ujian', '1. Masuk & Token Ujian')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.jika_ujian_bertoken_tanyakan_kode_resmi', 'Jika ujian bertoken, tanyakan kode resmi kepada guru pengawas Anda di kelas untuk membuka soal.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-floppy-disk text-emerald-400"></i> <?= htmlspecialchars(__t('exam.exams.2_autosave_navigasi', '2. Autosave & Navigasi')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.jawaban_tersimpan_otomatis_gunakan_tombol', 'Jawaban tersimpan otomatis. Gunakan tombol kuning')) ?> <strong><?= htmlspecialchars(__t('exam.common.ragu_ragu', 'Ragu-Ragu')) ?></strong> <?= htmlspecialchars(__t('exam.exams.dan_palet_nomor_di_sebelah_kanan', 'dan palet nomor di sebelah kanan.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-ban text-rose-400"></i> <?= htmlspecialchars(__t('exam.exams.3_jangan_pindah_tab', '3. Jangan Pindah Tab')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.sistem_mendeteksi_perpindahan_tab_browser', 'Sistem mendeteksi perpindahan tab browser atau aplikasi lain sebagai pelanggaran integritas ujian.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-rotate text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.4_sesi_remedial', '4. Sesi Remedial')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.jika_nilai_di_bawah_kkm_dan_guru_memberi', 'Jika nilai di bawah KKM dan guru memberi izin, Anda dapat menekan tombol')) ?> <strong><?= htmlspecialchars(__t('exam.exams.kerjakan_remedial', 'Kerjakan Remedial')) ?></strong>.
                    </p>
                </div>
            </div>

        <?php elseif ($user_role === 'guru'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-plus text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.1_pembuatan_paket', '1. Pembuatan Paket')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.pilih_1_dari_6_kategori_asesmen_atur', 'Pilih 1 dari 6 kategori asesmen, atur token CBT, jadwal jam mulai, dan centang opsi acak soal (shuffle).')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-file-arrow-up text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.2_impor_soal_massal', '2. Impor Soal Massal')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.unduh_format_template_csv_di_menu_kelola', 'Unduh format template CSV di menu Kelola Soal untuk mengunggah puluhan butir soal sekaligus.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-rotate text-indigo-400"></i> <?= htmlspecialchars(__t('exam.exams.3_izin_remedial_siswa', '3. Izin Remedial Siswa')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.pada_tabel_rekap_nilai_klik', 'Pada tabel Rekap Nilai, klik')) ?> <strong><?= htmlspecialchars(__t('exam.common.izinkan_remedial', 'Izinkan Remedial')) ?></strong> <?= htmlspecialchars(__t('exam.exams.untuk_siswa_yang_belum_tuntas_mencapai_kkm', 'untuk siswa yang belum tuntas mencapai KKM.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-file-excel text-emerald-400"></i> <?= htmlspecialchars(__t('exam.exams.4_ekspor_nilai_ke_excel', '4. Ekspor Nilai ke Excel')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.gunakan_tombol', 'Gunakan tombol')) ?> <strong><?= htmlspecialchars(__t('exam.exams.unduh_csv_excel', 'Unduh CSV / Excel')) ?></strong> <?= htmlspecialchars(__t('exam.exams.untuk_mengunduh_rekapitulasi_nilai_rapor', 'untuk mengunduh rekapitulasi nilai rapor kelas.')) ?>
                    </p>
                </div>
            </div>

        <?php elseif ($user_role === 'orang_tua'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-chart-column text-emerald-400"></i> <?= htmlspecialchars(__t('exam.exams.1_pantau_nilai_transparan', '1. Pantau Nilai Transparan')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.lihat_perolehan_skor_nilai_dan_status', 'Lihat perolehan skor nilai dan status kelulusan KKM putra/putri Anda pada setiap paket ujian & latihan.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-magnifying-glass text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.2_evaluasi_pembahasan', '2. Evaluasi Pembahasan')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.buka_rincian_soal_untuk_melihat_jawaban', 'Buka rincian soal untuk melihat jawaban anak dan pembahasan kunci jawaban yang benar dari guru.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-chart-line text-purple-400"></i> <?= htmlspecialchars(__t('exam.exams.3_kemajuan_remedial', '3. Kemajuan Remedial')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.pantau_perbandingan_nilai_awal_dan_nilai', 'Pantau perbandingan nilai awal dan nilai baru setelah anak Anda menyelesaikan sesi remedial.')) ?>
                    </p>
                </div>
            </div>

        <?php else: ?>
            <!-- Administrator & Staf -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-shield-halved text-rose-400"></i> <?= htmlspecialchars(__t('exam.exams.1_pengawasan_asesmen', '1. Pengawasan Asesmen')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.supervisi_seluruh_pelaksanaan_uts_ukk', 'Supervisi seluruh pelaksanaan UTS, UKK, Ujian Harian, dan Latihan siswa di semua dewan guru.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-clipboard-list text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.2_rekapitulasi_sekolah', '2. Rekapitulasi Sekolah')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.pantau_tingkat_kelulusan_kkm_dan_ekspor', 'Pantau tingkat kelulusan KKM dan ekspor rekap nilai semua mata pelajaran ke format spreadsheet Excel.')) ?>
                    </p>
                </div>
                <div class="rounded-2xl border border-white/5 bg-white/5 p-3.5 space-y-1.5">
                    <strong class="text-white flex items-center gap-1.5 font-bold">
                        <i class="fa-solid fa-gear text-amber-400"></i> <?= htmlspecialchars(__t('exam.exams.3_manajemen_paket_soal', '3. Manajemen Paket & Soal')) ?>
                    </strong>
                    <p class="text-slate-300 text-[11px] leading-relaxed">
                        <?= htmlspecialchars(__t('exam.exams.bantu_guru_dalam_pengelolaan_bank_soal', 'Bantu guru dalam pengelolaan bank soal, pengaturan jadwal ujian, dan pengelolaan token akses.')) ?>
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
                        <h4 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('exam.exams.status_kartu_peserta_ujian_clearance', 'Status Kartu Peserta Ujian & Clearance Administrasi')) ?></h4>
                        <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-bold <?= $stu_clearance['is_cleared'] ? 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30' : 'bg-amber-500/20 text-amber-300 border border-amber-500/30' ?>">
                            <i class="fa-solid <?= $stu_clearance['is_cleared'] ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                            <?= $stu_clearance['is_cleared'] ? 'Tervalidasi (Clearance Lolos)' : 'Terdapat Tanggungan Administrasi' ?>
                        </span>
                    </div>
                    <p class="text-xs text-slate-300 mt-1">
                        <?php if ($stu_clearance['is_cleared']): ?>
                            <?= htmlspecialchars(__t('exam.exams.administrasi_keuangan_perpustakaan_dan', 'Administrasi Keuangan, Perpustakaan, dan Disiplin BK terpenuhi. Kartu peserta ujian resmi siap dicetak.')) ?>
                        <?php else: ?>
                            Periksa tanggungan: 
                            <strong class="<?= $stu_clearance['finance']['status'] ? 'text-emerald-400' : 'text-rose-400' ?>">SPP (<?= $stu_clearance['finance']['status'] ? 'Lunas' : $stu_clearance['finance']['unpaid_bills'] . ' Tagihan' ?>)</strong> &bull;
                            <strong class="<?= $stu_clearance['library']['status'] ? 'text-emerald-400' : 'text-rose-400' ?>">Perpustakaan (<?= $stu_clearance['library']['status'] ? 'Bebas' : $stu_clearance['library']['active_loans'] . ' Buku' ?>)</strong> &bull;
                            <strong class="<?= $stu_clearance['counseling']['status'] ? 'text-emerald-400' : 'text-amber-400' ?>">BK (<?= $stu_clearance['counseling']['points'] ?> <?= htmlspecialchars(__t('exam.common.poin_3', 'Poin)')) ?></strong>.
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <a href="<?= $exam_card_url ?>" class="inline-flex items-center gap-2 rounded-2xl px-4 py-2.5 text-xs font-bold transition shadow-lg <?= $stu_clearance['is_cleared'] ? 'bg-emerald-600 hover:bg-emerald-500 text-white shadow-emerald-600/25' : 'bg-amber-600 hover:bg-amber-500 text-white shadow-amber-600/25' ?>">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('exam.exams.cetak_kartu_peserta_ujian', 'Cetak Kartu Peserta Ujian')) ?>
                </a>
            </div>
        </div>
    <?php elseif (in_array($user_role, ['guru', 'staf', 'administrator'], true)): ?>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
            <div class="flex items-center gap-2 text-slate-300">
                <i class="fa-solid fa-circle-info text-blue-400 text-sm"></i>
                <span><?= htmlspecialchars(__t('exam.exams.fitur', 'Fitur')) ?> <strong><?= htmlspecialchars(__t('page.exam_card', 'Kartu Peserta Ujian')) ?></strong> <?= htmlspecialchars(__t('exam.exams.terintegrasi_otomatis_dengan_sistem', 'terintegrasi otomatis dengan sistem')) ?> <em><?= htmlspecialchars(__t('exam.exams.smart_clearance', 'Smart Clearance')) ?></em> <?= htmlspecialchars(__t('exam.exams.spp_keuangan_sirkulasi_buku_perpustakaan', '(SPP Keuangan, Sirkulasi Buku Perpustakaan, dan Disiplin BK).')) ?></span>
            </div>
            <a href="exam_card.php" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 font-bold text-slate-200 transition shrink-0">
                <i class="fa-solid fa-address-card text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.cetak_kartu_siswa', 'Cetak Kartu Siswa →')) ?>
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
                    <?= htmlspecialchars(__t('exam.exams.semua_asesmen', 'Semua Asesmen')) ?>
                </a>
                <a href="exams.php?tab=ujian" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'ujian' ? 'bg-purple-600/30 text-purple-300 border border-purple-500/30' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    <i class="fa-solid fa-file-lines mr-1"></i><?= htmlspecialchars(__t('exam.exams.ujian_sumatif_sts_sas_sat_slm', 'Ujian Sumatif (STS, SAS, SAT, SLM)')) ?>
                </a>
                <a href="exams.php?tab=latihan" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'latihan' ? 'bg-emerald-600/30 text-emerald-300 border border-emerald-500/30' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    <i class="fa-solid fa-bullseye mr-1"></i><?= htmlspecialchars(__t('exam.exams.formatif_try_out', 'Formatif & Try Out')) ?>
                </a>
                <a href="exams.php?tab=ppdb" 
                   class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'ppdb' ? 'bg-amber-500/20 text-amber-300 border border-amber-500/40' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                    <i class="fa-solid fa-graduation-cap mr-1 text-amber-400"></i><?= htmlspecialchars(__t('exam.exams.cbt_seleksi_ppdb', 'CBT Seleksi PPDB')) ?>
                </a>
                <?php if ($can_manage): ?>
                    <a href="exams.php?tab=proctoring" 
                       class="rounded-xl px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition <?= $tab === 'proctoring' ? 'bg-emerald-600/30 text-emerald-300 border border-emerald-500/30' : 'text-slate-400 hover:bg-white/5 hover:text-slate-200' ?>">
                        <i class="fa-solid fa-desktop mr-1 text-emerald-400"></i><?= htmlspecialchars(__t('exam.exams.jadwal_mengawas_saya', 'Jadwal Mengawas Saya')) ?>
                    </a>
                <?php endif; ?>
            </div>

            <!-- Jenjang Filter Pills -->
            <div class="flex items-center gap-1 overflow-x-auto">
                <span class="text-[11px] text-slate-400 font-semibold mr-1 hidden sm:inline"><?= htmlspecialchars(__t('exam.exams.jenjang', 'Jenjang:')) ?></span>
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
                        <option value=""><?= htmlspecialchars(__t('exam.exams.semua_target_kelas', 'Semua Target Kelas')) ?></option>
                        <?php foreach ($classes_list as $cls): ?>
                            <option value="<?= $cls['id'] ?>" <?= $filter_class == $cls['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars(__t('exam.common.kelas', 'Kelas')) ?> <?= htmlspecialchars($cls['name']) ?> <?= htmlspecialchars(__t('exam.common.tingkat', '(Tingkat')) ?> <?= htmlspecialchars($cls['grade_level']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="relative flex-1 w-full">
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('exam.exams.cari_judul_ujian_atau_mata_pelajaran', 'Cari judul ujian atau mata pelajaran...'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-900/60 px-3.5 py-2 text-xs sm:text-sm text-white placeholder-slate-500 focus:border-blue-500 focus:outline-none">
            </div>
            <button type="submit" class="w-full sm:w-auto rounded-xl bg-white/10 hover:bg-white/15 px-4 py-2 text-xs sm:text-sm font-semibold text-white transition">
                <i class="fa-solid fa-magnifying-glass mr-1"></i> <?= htmlspecialchars(__t('search', 'Cari')) ?>
            </button>
            <?php if ($search !== '' || $filter_cat !== '' || $tab !== 'all' || $filter_level !== '' || $filter_class > 0): ?>
                <a href="exams.php" class="w-full sm:w-auto text-center rounded-xl border border-white/10 px-3.5 py-2 text-xs font-semibold text-slate-400 hover:bg-white/5 transition">
                    <?= htmlspecialchars(__t('info.reset_filter', 'Reset Filter')) ?>
                </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Exam Cards List -->
    <?php if (empty($exams_list)): ?>
        <div class="rounded-3xl border border-white/10 bg-slate-900/40 p-12 text-center">
            <span class="text-4xl block mb-3 text-slate-600"><i class="fa-solid fa-inbox"></i></span>
            <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('exam.exams.belum_ada_ujian_latihan', 'Belum Ada Ujian / Latihan')) ?></h3>
            <p class="text-sm text-slate-400 mt-1 max-w-md mx-auto">
                <?= htmlspecialchars(__t('exam.exams.tidak_ada_data_asesmen_yang_sesuai_dengan', 'Tidak ada data asesmen yang sesuai dengan filter saat ini.')) ?>
                <?php if ($can_manage): ?>
                    <?= htmlspecialchars(__t('exam.exams.silakan_buat_paket_ujian_atau_latihan', 'Silakan buat paket ujian atau latihan baru dengan tombol di atas.')) ?>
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
                                    <span class="rounded-lg border border-emerald-500/40 bg-emerald-500/20 px-2 py-0.5 text-[11px] font-bold text-emerald-300" title="<?= htmlspecialchars(__t('exam.exams.anda_ditugaskan_sebagai_pengawas_ruang', 'Anda ditugaskan sebagai Pengawas Ruang'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-desktop mr-1 text-emerald-400"></i><?= htmlspecialchars(__t('exam.exams.anda_pengawas', 'Anda Pengawas')) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($e['is_ppdb'])): ?>
                                    <span class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[11px] font-bold text-amber-300" title="<?= htmlspecialchars(__t('exam.exams.digunakan_untuk_ujian_seleksi_ppdb', 'Digunakan untuk Ujian Seleksi PPDB'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-graduation-cap mr-1 text-amber-400"></i><?= htmlspecialchars(__t('exam.exams.cbt_ppdb', 'CBT PPDB')) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($e['token'])): ?>
                                    <?php if ($can_manage): ?>
                                        <span class="rounded-lg border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-bold text-purple-300" title="<?= htmlspecialchars(__t('exam.exams.token_akses_siswa', 'Token Akses Siswa'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-key mr-1"></i><?= htmlspecialchars(__t('exam.common.token', 'Token:')) ?> <?= htmlspecialchars($e['token']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="rounded-lg border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-semibold text-purple-300">
                                            <i class="fa-solid fa-lock mr-1"></i><?= htmlspecialchars(__t('exam.exams.wajib_token', 'Wajib Token')) ?>
                                        </span>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php if ($is_flexible): ?>
                                    <span class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 px-2 py-0.5 text-[11px] font-semibold text-emerald-300">
                                        <i class="fa-solid fa-bolt mr-1"></i><?= htmlspecialchars(__t('exam.exams.fleksibel', 'Fleksibel')) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="rounded-lg border border-amber-500/20 bg-amber-500/10 px-2 py-0.5 text-[11px] font-semibold text-amber-300">
                                        <i class="fa-regular fa-clock mr-1"></i><?= $e['duration_minutes'] ?> <?= htmlspecialchars(__t('exam.exams.mnt', 'Mnt')) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['randomize_questions'])): ?>
                                    <span class="rounded-lg border border-cyan-500/30 bg-cyan-500/10 px-2 py-0.5 text-[11px] font-semibold text-cyan-300" title="<?= htmlspecialchars(__t('exam.exams.soal_diacak_otomatis', 'Soal Diacak Otomatis'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-shuffle mr-1"></i><?= htmlspecialchars(__t('exam.common.acak', 'Acak')) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['hide_answers_until_due'])): ?>
                                    <span class="rounded-lg border border-purple-500/30 bg-purple-500/10 px-2 py-0.5 text-[11px] font-semibold text-purple-300" title="<?= htmlspecialchars(__t('exam.exams.kunci_dirahasiakan_hingga_due_date', 'Kunci Dirahasiakan Hingga Due Date'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-lock mr-1"></i><?= htmlspecialchars(__t('exam.common.kunci_dirahasiakan', 'Kunci Dirahasiakan')) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['lockdown_enabled'])): ?>
                                    <span class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 text-[11px] font-semibold text-rose-300" title="<?= htmlspecialchars(__t('exam.exams.exam_lockdown_browser_toleransi_3x_pindah', 'Exam Lockdown Browser: Toleransi 3x Pindah Tab'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-shield-halved mr-1"></i><?= htmlspecialchars(__t('exam.exams.lockdown_3x', 'Lockdown 3x')) ?>
                                    </span>
                                <?php endif; ?>

                                <?php if (!empty($e['allowed_ip_range'])): ?>
                                    <span class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[11px] font-semibold text-amber-300" title="<?= htmlspecialchars(__t('exam.exams.dibatasi_jaringan_lab', 'Dibatasi hanya untuk Jaringan Lab Komputer: '), ENT_QUOTES, 'UTF-8') ?><?= htmlspecialchars($e['allowed_ip_range']) ?>">
                                        <i class="fa-solid fa-network-wired mr-1"></i><?= htmlspecialchars(__t('exam.exams.lab_restricted', 'Lab Restricted')) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Schedule Status Badge -->
                        <div class="mb-2">
                            <?php if ($is_upcoming): ?>
                                <span class="inline-flex items-center gap-1 rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300">
                                    <i class="fa-regular fa-clock mr-1"></i><?= htmlspecialchars(__t('exam.exams.dibuka', 'Dibuka:')) ?> <?= date('d M Y, H:i', $start_ts) ?> <?= htmlspecialchars(__t('exam.common.wib', 'WIB')) ?>
                                </span>
                            <?php elseif ($is_expired): ?>
                                <span class="inline-flex items-center gap-1 rounded-md border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 text-[10px] font-bold text-rose-300">
                                    <i class="fa-solid fa-circle-xmark mr-1"></i><?= htmlspecialchars(__t('exam.exams.batas_waktu_berakhir', 'Batas Waktu Berakhir')) ?>
                                </span>
                            <?php else: ?>
                                <span class="inline-flex items-center gap-1 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300">
                                    <i class="fa-solid fa-circle text-emerald-400 text-[8px] mr-1"></i><?= htmlspecialchars(__t('exam.exams.sedang_berlangsung', 'Sedang Berlangsung')) ?>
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
                                <span><?= !empty($e['target_class_name']) ? __t('exam.print.kelas', 'Kelas') . htmlspecialchars($e['target_class_name']) : __t('exam.exams.semua_kelas', 'Semua Kelas') ?></span>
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
                                <span class="block text-[10px] text-slate-500"><?= htmlspecialchars(__t('exam.exams.guru_pembuat', 'Guru Pembuat:')) ?></span>
                                <span class="font-medium text-slate-300"><?= htmlspecialchars($e['teacher_name']) ?></span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-slate-500"><?= htmlspecialchars(__t('exam.exams.kkm_kelulusan', 'KKM Kelulusan:')) ?></span>
                                <span class="font-semibold text-white"><?= $e['passing_grade'] ?> / 100</span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-slate-500"><?= htmlspecialchars(__t('exam.exams.batas_waktu', 'Batas Waktu:')) ?></span>
                                <span class="font-medium text-slate-300"><?= date('d M Y, H:i', strtotime($e['due_date'])) ?></span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-slate-500"><?= htmlspecialchars(__t('exam.exams.jumlah_soal', 'Jumlah Soal:')) ?></span>
                                <span class="font-semibold text-blue-400"><?= $e['question_count'] ?> <?= htmlspecialchars(__t('exam.common.butir', 'Butir')) ?></span>
                            </div>
                        </div>

                        <!-- Status Siswa (Khusus Siswa) -->
                        <?php if ($user_role === 'siswa'): ?>
                            <?php if ($has_remedial_permission): ?>
                                <div class="mt-4 rounded-2xl border border-amber-500/40 bg-amber-500/15 p-3 text-xs text-amber-200">
                                    <div class="flex items-center gap-2">
                                        <span class="text-base text-amber-400"><i class="fa-solid fa-rotate"></i></span>
                                        <div>
                                            <p class="font-bold text-white"><?= htmlspecialchars(__t('exam.exams.izin_remedial_diberikan_guru', 'Izin Remedial Diberikan Guru!')) ?></p>
                                            <p class="text-[10px] text-amber-300/90">
                                                <?= htmlspecialchars(__t('exam.exams.nilai_sebelumnya', 'Nilai sebelumnya:')) ?> <strong><?= number_format($e['student_score'], 0) ?></strong><?= htmlspecialchars(__t('exam.exams.anda_dapat_mengerjakan_ulang_untuk', '. Anda dapat mengerjakan ulang untuk perbaikan nilai.')) ?>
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
                                                <?= $is_submitted ? __t('exam.exams.sudah_dikerjakan', 'Sudah Dikerjakan') : __t('exam.exams.belum_dikerjakan', 'Belum Dikerjakan') ?>
                                            </p>
                                            <p class="text-[10px] opacity-80">
                                                <?= $is_submitted ? ($has_passed ? 'Memenuhi KKM' : 'Perlu Remedial') : __t('exam.exams.silakan_kerjakan_saat_jadwal_dibuka', 'Silakan kerjakan saat jadwal dibuka') ?>
                                            </p>
                                        </div>
                                    </div>
                                    <?php if ($is_submitted): ?>
                                        <div class="text-right">
                                            <span class="text-xs font-semibold block text-slate-400"><?= htmlspecialchars(__t('exam.common.nilai', 'Nilai')) ?></span>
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
                                   class="inline-flex items-center justify-center gap-1 text-center rounded-xl bg-white/10 hover:bg-white/20 px-2.5 py-1.5 text-xs font-semibold text-white transition" title="<?= htmlspecialchars(__t('exam.exams.kelola_butir_soal', 'Kelola Butir Soal'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-list-ol"></i> <?= htmlspecialchars(__t('exam.exams.soal', 'Soal (')) ?><?= $e['question_count'] ?>)
                                </a>
                                <a href="exam_results.php?id=<?= $e['id'] ?>&tab=scores" 
                                   class="inline-flex items-center justify-center gap-1 text-center rounded-xl bg-blue-600/20 hover:bg-blue-600/30 border border-blue-500/30 px-2.5 py-1.5 text-xs font-semibold text-blue-300 transition" title="<?= htmlspecialchars(__t('exam.common.rekap_nilai_siswa', 'Rekap Nilai Siswa'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-chart-column"></i> <?= htmlspecialchars(__t('exam.exams.nilai', 'Nilai (')) ?><?= $e['submission_count'] ?>)
                                </a>
                                <a href="exam_results.php?id=<?= $e['id'] ?>&tab=proctor" 
                                   class="inline-flex items-center justify-center gap-1 text-center rounded-xl bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/30 px-2.5 py-1.5 text-xs font-semibold text-emerald-300 transition" title="<?= htmlspecialchars(__t('exam.exams.konsol_pengawas_ruang', 'Konsol Pengawas Ruang'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-desktop"></i> <?= htmlspecialchars(__t('exam.exams.pengawas', 'Pengawas')) ?>
                                </a>
                                <button type="button" 
                                        onclick="openProctorModal(<?= $e['id'] ?>, '<?= addslashes(htmlspecialchars($e['title'])) ?>', '<?= htmlspecialchars($e['proctors_info'] ?? '') ?>')"
                                        class="rounded-xl border border-purple-500/30 bg-purple-500/10 hover:bg-purple-500/20 px-2.5 py-1.5 text-xs font-semibold text-purple-300 transition cursor-pointer" title="<?= htmlspecialchars(__t('exam.exams.kelola_penugasan_pengawas_ruang', 'Kelola Penugasan Pengawas Ruang'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-user-shield"></i>
                                </button>
                            </div>
                            <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('exam.exams.apakah_anda_yakin_ingin_menghapus_paket', 'Apakah Anda yakin ingin menghapus paket ujian/latihan ini beserta semua soalnya?')), ENT_QUOTES, 'UTF-8') ?>);">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_exam">
                                <input type="hidden" name="delete_id" value="<?= $e['id'] ?>">
                                <button type="submit" class="rounded-xl border border-red-500/20 bg-red-500/10 hover:bg-red-500/20 p-2 text-xs font-semibold text-red-400 transition cursor-pointer" title="<?= htmlspecialchars(__t('delete', 'Hapus'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-trash"></i>
                                </button>
                            </form>
                        <?php elseif ($user_role === 'siswa'): ?>
                            <!-- Siswa Actions -->
                            <?php if ($has_remedial_permission): ?>
                                <a href="exam_take.php?id=<?= $e['id'] ?>&remedial=1" 
                                   class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-amber-600 hover:bg-amber-500 shadow-lg shadow-amber-500/25 px-4 py-2 text-xs font-extrabold text-white transition cursor-pointer">
                                    <i class="fa-solid fa-rotate"></i> <?= htmlspecialchars(__t('exam.common.kerjakan_remedial_sekarang', 'Kerjakan Remedial Sekarang')) ?>
                                </a>
                            <?php elseif ($is_submitted): ?>
                                <a href="exam_results.php?id=<?= $e['id'] ?>" 
                                   class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/30 px-4 py-2 text-xs font-bold text-emerald-300 transition">
                                    <i class="fa-solid fa-magnifying-glass"></i> <?= htmlspecialchars(__t('exam.exams.lihat_nilai_pembahasan_soal', 'Lihat Nilai & Pembahasan Soal')) ?>
                                </a>
                            <?php elseif ($is_upcoming): ?>
                                <button disabled class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-slate-800 text-slate-500 px-4 py-2 text-xs font-semibold cursor-not-allowed">
                                    <i class="fa-regular fa-clock"></i> <?= htmlspecialchars(__t('exam.exams.belum_dimulai', 'Belum Dimulai (')) ?><?= date('H:i', $start_ts) ?> <?= htmlspecialchars(__t('exam.exams.wib', 'WIB)')) ?>
                                </button>
                            <?php elseif ($is_expired): ?>
                                <button disabled class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-slate-800 text-slate-500 px-4 py-2 text-xs font-semibold cursor-not-allowed">
                                    <i class="fa-solid fa-circle-xmark"></i> <?= htmlspecialchars(__t('exam.exams.waktu_ujian_berakhir', 'Waktu Ujian Berakhir')) ?>
                                </button>
                            <?php else: ?>
                                <?php if ($e['question_count'] > 0): ?>
                                    <a href="exam_take.php?id=<?= $e['id'] ?>" 
                                       class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-blue-600 hover:bg-blue-500 shadow-lg shadow-blue-500/25 px-4 py-2 text-xs font-bold text-white transition cursor-pointer">
                                        <i class="fa-solid fa-pen"></i> <?= htmlspecialchars(__t('exam.exams.mulai_kerjakan', 'Mulai Kerjakan')) ?> <?= !empty($e['token']) ? '<i class="fa-solid fa-lock ml-1 text-xs"></i>' : '' ?>
                                    </a>
                                <?php else: ?>
                                    <button disabled class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-slate-800 text-slate-500 px-4 py-2 text-xs font-semibold cursor-not-allowed">
                                        <i class="fa-solid fa-hourglass-start"></i> <?= htmlspecialchars(__t('exam.exams.soal_belum_tersedia', 'Soal Belum Tersedia')) ?>
                                    </button>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php else: ?>
                            <!-- Orang Tua / Staf Actions -->
                            <a href="exam_results.php?id=<?= $e['id'] ?>" 
                               class="w-full inline-flex items-center justify-center gap-1.5 text-center rounded-xl bg-white/10 hover:bg-white/20 px-4 py-2 text-xs font-semibold text-slate-200 transition">
                                <i class="fa-solid fa-chart-column"></i> <?= htmlspecialchars(__t('exam.exams.lihat_rekap_nilai_siswa', 'Lihat Rekap Nilai Siswa')) ?>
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
                <i class="fa-solid fa-plus text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.buat_paket_ujian_latihan', 'Buat Paket Ujian / Latihan')) ?>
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
                        <?= htmlspecialchars(__t('exam.exams.jenjang_sekolah', 'Jenjang Sekolah')) ?> <span class="text-red-400">*</span>
                    </label>
                    <select name="education_level" required 
                            class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                        <option value="semua"><?= htmlspecialchars(__t('exam.exams.semua_jenjang_lintas_tingkat', 'Semua Jenjang (Lintas Tingkat)')) ?></option>
                        <option value="sd"><?= htmlspecialchars(__t('exam.exams.sd_sekolah_dasar', 'SD (Sekolah Dasar)')) ?></option>
                        <option value="smp"><?= htmlspecialchars(__t('exam.exams.smp_sekolah_menengah_pertama', 'SMP (Sekolah Menengah Pertama)')) ?></option>
                        <option value="sma"><?= htmlspecialchars(__t('exam.exams.sma_sekolah_menengah_atas', 'SMA (Sekolah Menengah Atas)')) ?></option>
                        <option value="smk"><?= htmlspecialchars(__t('exam.exams.smk_sekolah_menengah_kejuruan', 'SMK (Sekolah Menengah Kejuruan)')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.exams.target_kelas_rombel', 'Target Kelas (Rombel)')) ?>
                    </label>
                    <select name="class_id" 
                            class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                        <option value=""><?= htmlspecialchars(__t('exam.exams.semua_kelas_terbuka_bebas', 'Semua Kelas (Terbuka Bebas)')) ?></option>
                        <?php foreach ($classes_list as $cls): ?>
                            <option value="<?= $cls['id'] ?>"><?= htmlspecialchars(__t('exam.exams.kelas', 'Kelas')) ?> <?= htmlspecialchars($cls['name']) ?> <?= htmlspecialchars(__t('exam.common.tingkat', '(Tingkat')) ?> <?= htmlspecialchars($cls['grade_level']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Kategori Asesmen (Kurikulum Merdeka & K13 Terpadu) -->
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                    <?= htmlspecialchars(__t('exam.exams.kategori_asesmen', 'Kategori Asesmen')) ?> <span class="text-red-400">*</span>
                </label>
                <select name="category" required 
                        class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <optgroup label="ASESMEN SUMATIF (KURIKULUM MERDEKA & K13)">
                        <option value="sts" selected><?= htmlspecialchars(__t('exam.exams.sumatif_tengah_semester_sts_uts', 'Sumatif Tengah Semester (STS / UTS)')) ?></option>
                        <option value="sas"><?= htmlspecialchars(__t('exam.exams.sumatif_akhir_semester_sas_pas', 'Sumatif Akhir Semester (SAS / PAS)')) ?></option>
                        <option value="sat"><?= htmlspecialchars(__t('exam.exams.sumatif_akhir_tahun_sat_pat_ukk', 'Sumatif Akhir Tahun (SAT / PAT / UKK)')) ?></option>
                        <option value="slm"><?= htmlspecialchars(__t('exam.exams.sumatif_lingkup_materi_ulangan_harian_slm', 'Sumatif Lingkup Materi / Ulangan Harian (SLM / UH)')) ?></option>
                        <option value="us"><?= htmlspecialchars(__t('exam.exams.asesmen_sekolah_ujian_sekolah_kelulusan', 'Asesmen Sekolah / Ujian Sekolah (Kelulusan)')) ?></option>
                    </optgroup>
                    <optgroup label="ASESMEN FORMATIF & SIMULASI">
                        <option value="tryout"><?= htmlspecialchars(__t('exam.exams.try_out_simulasi_ujian_snbt_anbk', 'Try Out / Simulasi Ujian (SNBT / ANBK)')) ?></option>
                        <option value="kuis"><?= htmlspecialchars(__t('exam.exams.latihan_mandiri_kuis_formatif', 'Latihan Mandiri & Kuis Formatif')) ?></option>
                    </optgroup>
                    <optgroup label="KATEGORI KONVENSIONAL (K13)">
                        <option value="uts"><?= htmlspecialchars(__t('exam.exams.ujian_tengah_semester_uts_kuno', 'Ujian Tengah Semester (UTS Kuno)')) ?></option>
                        <option value="ukk"><?= htmlspecialchars(__t('exam.exams.ujian_kenaikan_kelas_ukk_kuno', 'Ujian Kenaikan Kelas (UKK Kuno)')) ?></option>
                        <option value="ujian_harian"><?= htmlspecialchars(__t('exam.exams.ujian_harian_fleksibel', 'Ujian Harian Fleksibel')) ?></option>
                        <option value="latihan_harian"><?= htmlspecialchars(__t('exam.exams.latihan_harian', 'Latihan Harian')) ?></option>
                        <option value="latihan_mingguan"><?= htmlspecialchars(__t('exam.exams.latihan_mingguan', 'Latihan Mingguan')) ?></option>
                        <option value="latihan_bulanan"><?= htmlspecialchars(__t('exam.exams.latihan_bulanan', 'Latihan Bulanan')) ?></option>
                    </optgroup>
                </select>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <!-- Mata Pelajaran -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.common.mata_pelajaran', 'Mata Pelajaran')) ?> <span class="text-red-400">*</span>
                    </label>
                    <input type="text" name="subject" required placeholder="<?= htmlspecialchars(__t('exam.common.contoh_matematika', 'Contoh: Matematika'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>

                <!-- KKM (Passing Grade) -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.exams.kkm_kelulusan_0_100', 'KKM Kelulusan (0-100)')) ?>
                    </label>
                    <input type="number" name="passing_grade" min="0" max="100" value="75" required
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
            </div>

            <!-- Judul Ujian -->
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                    <?= htmlspecialchars(__t('exam.exams.judul_ujian_latihan', 'Judul Ujian / Latihan')) ?> <span class="text-red-400">*</span>
                </label>
                <input type="text" name="title" required placeholder="<?= htmlspecialchars(__t('exam.exams.contoh_uts_semester_ganjil_ta_2026_2027', 'Contoh: UTS Semester Ganjil TA 2026/2027'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
            </div>

            <!-- Token Ujian & Durasi -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <!-- Token Ujian -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.exams.token_ujian_opsional', 'Token Ujian (Opsional)')) ?>
                    </label>
                    <div class="flex items-center gap-1.5">
                        <input type="text" id="tokenInput" name="token" placeholder="<?= htmlspecialchars(__t('exam.exams.misal_uts8a', 'Misal: UTS8A'), ENT_QUOTES, 'UTF-8') ?>" maxlength="15"
                               class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-sm text-white font-mono uppercase focus:border-blue-500 focus:outline-none">
                        <button type="button" onclick="generateRandomToken()" 
                                class="shrink-0 rounded-xl bg-white/10 hover:bg-white/20 px-3 py-2 text-xs font-bold text-slate-200 transition cursor-pointer" 
                                title="<?= htmlspecialchars(__t('exam.exams.generate_token_otomatis', 'Generate Token Otomatis'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-dice mr-1"></i><?= htmlspecialchars(__t('exam.common.acak', 'Acak')) ?>
                        </button>
                    </div>
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('exam.exams.kosongkan_jika_ujian_bebas_token', 'Kosongkan jika ujian bebas token.')) ?></span>
                </div>

                <!-- Durasi Pengerjaan -->
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.exams.durasi_menit_fleksibel', 'Durasi Menit (0 = Fleksibel)')) ?>
                    </label>
                    <input type="number" name="duration_minutes" min="0" max="360" value="60" required
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('exam.exams.isi_0_untuk_latihan_santai_tanpa_timer', 'Isi 0 untuk latihan santai tanpa timer.')) ?></span>
                </div>
            </div>

            <!-- Jadwal Waktu: Jam Mulai & Batas Waktu -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.exams.waktu_mulai_ujian_start_time', 'Waktu Mulai Ujian (Start Time)')) ?>
                    </label>
                    <input type="datetime-local" name="start_time" 
                           value="<?= date('Y-m-d\TH:i') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('exam.exams.siswa_belum_bisa_masuk_sebelum_jam_ini', 'Siswa belum bisa masuk sebelum jam ini.')) ?></span>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                        <?= htmlspecialchars(__t('exam.exams.batas_waktu_selesai_due_date', 'Batas Waktu Selesai (Due Date)')) ?> <span class="text-red-400">*</span>
                    </label>
                    <input type="datetime-local" name="due_date" required 
                           value="<?= date('Y-m-d\TH:i', strtotime('+5 days')) ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('exam.exams.ujian_ditutup_setelah_tanggal_ini', 'Ujian ditutup setelah tanggal ini.')) ?></span>
                </div>
            </div>

            <!-- Deskripsi / Petunjuk -->
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-300 mb-1.5">
                    <?= htmlspecialchars(__t('exam.exams.petunjuk_pengerjaan_cakupan_materi', 'Petunjuk Pengerjaan & Cakupan Materi')) ?>
                </label>
                <textarea name="description" rows="2" placeholder="<?= htmlspecialchars(__t('exam.exams.tuliskan_petunjuk_pengerjaan_atau_bab', 'Tuliskan petunjuk pengerjaan atau bab yang diujikan...'), ENT_QUOTES, 'UTF-8') ?>" 
                          class="w-full rounded-xl border border-white/10 bg-slate-800 px-4 py-2 text-xs text-white focus:border-blue-500 focus:outline-none"></textarea>
            </div>

            <!-- Acak Soal Checkbox -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="rounded-2xl border border-white/10 bg-slate-800/60 p-3.5 flex items-start gap-3">
                    <input type="checkbox" name="randomize_questions" id="randomize_questions" value="1" checked
                           class="h-4 w-4 mt-0.5 rounded border-white/20 bg-slate-900 text-blue-600 focus:ring-blue-500">
                    <label for="randomize_questions" class="text-xs text-slate-300 cursor-pointer">
                        <strong class="text-white block"><i class="fa-solid fa-shuffle mr-1 text-blue-400"></i><?= htmlspecialchars(__t('exam.exams.acak_urutan_soal', 'Acak Urutan Soal')) ?></strong>
                        <?= htmlspecialchars(__t('exam.exams.urutan_nomor_soal_akan_diacak_per_siswa', 'Urutan nomor soal akan diacak per siswa.')) ?>
                    </label>
                </div>
                <div class="rounded-2xl border border-white/10 bg-slate-800/60 p-3.5 flex items-start gap-3">
                    <input type="checkbox" name="shuffle_options" id="shuffle_options" value="1" checked
                           class="h-4 w-4 mt-0.5 rounded border-white/20 bg-slate-900 text-indigo-600 focus:ring-indigo-500">
                    <label for="shuffle_options" class="text-xs text-slate-300 cursor-pointer">
                        <strong class="text-white block"><i class="fa-solid fa-shuffle mr-1 text-indigo-400"></i><?= htmlspecialchars(__t('exam.exams.acak_opsi_jawaban_a_e', 'Acak Opsi Jawaban (A-E)')) ?></strong>
                        <?= htmlspecialchars(__t('exam.exams.urutan_pilihan_jawaban_a_b_c_d_e_diacak', 'Urutan pilihan jawaban (A, B, C, D, E) diacak otomatis per siswa.')) ?>
                    </label>
                </div>
            </div>

            <!-- Model Penskoran (Standar Kurikulum Merdeka & AKM) -->
            <div class="rounded-2xl border border-indigo-500/30 bg-indigo-500/5 p-3.5 space-y-1.5">
                <label class="block text-xs font-bold uppercase tracking-wider text-indigo-300">
                    <i class="fa-solid fa-scale-balanced mr-1 text-indigo-400"></i><?= htmlspecialchars(__t('exam.exams.model_penskoran_pg_kompleks_akm', 'Model Penskoran PG Kompleks (AKM)')) ?>
                </label>
                <select name="scoring_type" class="w-full rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs text-white focus:border-indigo-500 focus:outline-none">
                    <option value="partial_credit" selected><?= htmlspecialchars(__t('exam.exams.penskoran_proporsional_parsial_standar', 'Penskoran Proporsional / Parsial (Standar Resmi AKM Kemendikbud - Jawaban benar sebagian tetap dapat poin proporsional)')) ?></option>
                    <option value="standard"><?= htmlspecialchars(__t('exam.exams.penskoran_konvensional_all_or_nothing', 'Penskoran Konvensional / All-or-Nothing (Hanya dapat nilai jika memilih seluruh kunci benar persis)')) ?></option>
                </select>
            </div>

            <!-- Exam Browser Lockdown Mode Checkbox -->
            <div class="rounded-2xl border border-rose-500/30 bg-rose-500/5 p-3.5 flex items-start gap-3">
                <input type="checkbox" name="lockdown_enabled" id="lockdown_enabled" value="1" checked
                       class="h-4 w-4 mt-0.5 rounded border-rose-400/40 bg-slate-900 text-rose-500 focus:ring-rose-500">
                <label for="lockdown_enabled" class="text-xs text-slate-300 cursor-pointer">
                    <strong class="text-rose-300 block"><i class="fa-solid fa-shield-halved mr-1 text-rose-400"></i><?= htmlspecialchars(__t('exam.exams.exam_browser_lockdown_mode_toleransi_3x', 'Exam Browser / Lockdown Mode (Toleransi 3x Pindah Tab)')) ?></strong>
                    <?= htmlspecialchars(__t('exam.exams.mendeteksi_saat_siswa_berpindah_tab', 'Mendeteksi saat siswa berpindah tab, membuka jendela lain, keluar fullscreen, atau mencoba membuka inspect element. Toleransi maksimal 3 kali sebelum ujian otomatis terkunci & di-submit ke server.')) ?>
                </label>
            </div>

            <!-- Pembatasan Jaringan IP Lab Komputer -->
            <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-3.5 space-y-2">
                <div class="flex items-center gap-2 text-xs font-bold text-blue-300">
                    <i class="fa-solid fa-network-wired text-sm"></i>
                    <span><?= htmlspecialchars(__t('exam.exams.pembatasan_ip_subnet_lab_komputer_sekolah', 'Pembatasan IP / Subnet Lab Komputer Sekolah (Opsional)')) ?></span>
                </div>
                <input type="text" name="allowed_ip_range" placeholder="<?= htmlspecialchars(__t('exam.exams.contoh_192_168_1_0_24_10_0_0_0_8_127_0_0_1', 'Contoh: 192.168.1.0/24, 10.0.0.0/8, 127.0.0.1'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-900 px-3.5 py-2 text-xs text-white font-mono placeholder:text-slate-500 focus:border-blue-500 focus:outline-none">
                <p class="text-[11px] text-slate-400 leading-relaxed">
                    <?= htmlspecialchars(__t('exam.exams.ujian_hanya_dapat_diakses_melalui', 'Ujian hanya dapat diakses melalui jaringan lokal Lab Komputer sekolah yang sesuai daftar IP/CIDR di atas.')) ?> <strong><?= htmlspecialchars(__t('exam.exams.kosongkan_jika_ujian_boleh_diakses', 'Kosongkan jika ujian boleh diakses fleksibel dari mana saja (rumah/laptop pribadi).')) ?></strong>
                </p>
            </div>

            <!-- Sembunyikan Kunci Checkbox -->
            <div class="rounded-2xl border border-white/10 bg-slate-800/60 p-3.5 flex items-start gap-3">
                <input type="checkbox" name="hide_answers_until_due" id="hide_answers_until_due" value="1" checked 
                       class="h-4 w-4 mt-0.5 rounded border-white/20 bg-slate-900 text-purple-600 focus:ring-purple-500">
                <label for="hide_answers_until_due" class="text-xs text-slate-300 cursor-pointer">
                    <strong class="text-white block"><i class="fa-solid fa-lock mr-1 text-purple-400"></i><?= htmlspecialchars(__t('exam.exams.rahasiakan_kunci_jawaban_hingga_batas', 'Rahasiakan Kunci Jawaban Hingga Batas Ujian Berakhir')) ?></strong>
                    <?= htmlspecialchars(__t('exam.exams.siswa_tidak_dapat_melihat_kunci_jawaban', 'Siswa tidak dapat melihat kunci jawaban dan pembahasan sebelum batas waktu ujian (')) ?><em class="text-amber-300"><?= htmlspecialchars(__t('exam.exams.due_date', 'due date')) ?></em><?= htmlspecialchars(__t('exam.exams.resmi_ditutup_untuk_mencegah_kebocoran_ke', ') resmi ditutup untuk mencegah kebocoran ke siswa lain.')) ?>
                </label>
            </div>

            <!-- PPDB Entrance Test Checkbox -->
            <div class="rounded-2xl border border-amber-500/20 bg-amber-500/5 p-3.5 flex items-start gap-3">
                <input type="checkbox" name="is_ppdb" id="is_ppdb" value="1" 
                       class="h-4 w-4 mt-0.5 rounded border-amber-400/40 bg-slate-900 text-amber-500 focus:ring-amber-500">
                <label for="is_ppdb" class="text-xs text-slate-300 cursor-pointer">
                    <strong class="text-amber-300 block"><i class="fa-solid fa-graduation-cap mr-1 text-amber-400"></i><?= htmlspecialchars(__t('exam.exams.gunakan_sebagai_ujian_cbt_seleksi_ppdb', 'Gunakan sebagai Ujian CBT Seleksi PPDB')) ?></strong>
                    <?= htmlspecialchars(__t('exam.exams.paket_asesmen_ini_dapat_dikerjakan_secara', 'Paket asesmen ini dapat dikerjakan secara mandiri oleh calon peserta didik baru (PPDB) melalui Portal PPDB Online dengan nomor pendaftaran mereka.')) ?>
                </label>
            </div>

            <!-- Submit Button -->
            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('createExamModal').classList.add('hidden')" 
                        class="rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-400 hover:bg-white/5 transition">
                    <?= htmlspecialchars(__t('cancel', 'Batal')) ?>
                </button>
                <button type="submit" 
                        class="rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-blue-500 shadow-lg shadow-blue-500/30 transition inline-flex items-center gap-2">
                    <?= htmlspecialchars(__t('exam.exams.lanjut_isi_butir_soal', 'Lanjut Isi Butir Soal')) ?> <i class="fa-solid fa-arrow-right"></i>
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
                    <h2 class="text-lg sm:text-xl font-bold text-white"><?= htmlspecialchars(__t('exam.exams.panduan_lengkap_modul_ujian_latihan', 'Panduan Lengkap Modul Ujian & Latihan')) ?></h2>
                    <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.exams.petunjuk_praktis_hak_akses_dan_alur_kerja', 'Petunjuk praktis hak akses dan alur kerja untuk setiap peran di sekolah.')) ?></p>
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
                <i class="fa-solid fa-user-graduate"></i> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?>
            </button>
            <button type="button" onclick="switchModalGuideTab('guru')" id="btnGuideGuru" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-chalkboard-user"></i> <?= htmlspecialchars(__t('role.guru', 'Guru')) ?>
            </button>
            <button type="button" onclick="switchModalGuideTab('ortu')" id="btnGuideOrtu" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-users"></i> <?= htmlspecialchars(__t('role.orang_tua', 'Orang Tua')) ?>
            </button>
            <button type="button" onclick="switchModalGuideTab('admin')" id="btnGuideAdmin" 
                    class="inline-flex items-center justify-center gap-1.5 rounded-xl py-2 px-3 text-xs font-bold transition text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-shield-halved"></i> <?= htmlspecialchars(__t('exam.exams.admin_staf', 'Admin & Staf')) ?>
            </button>
        </div>

        <!-- Content Siswa -->
        <div id="guideContentSiswa" class="space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-bullseye text-blue-400"></i> <?= htmlspecialchars(__t('exam.exams.langkah_pengerjaan_siswa', 'Langkah Pengerjaan Siswa')) ?>
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.jadwal_ujian', 'Jadwal Ujian:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.pastikan_anda_masuk_pada_saat_jam_mulai', 'Pastikan Anda masuk pada saat jam mulai ujian telah dibuka. Jika belum tiba, layar akan menampilkan countdown waktu pelaksanaan.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.token_akses', 'Token Akses:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.untuk_ujian_resmi_uts_ukk_uh_masukkan', 'Untuk ujian resmi (UTS/UKK/UH), masukkan token yang dibagikan oleh guru pengawas Anda.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.autosave_real_time', 'Autosave Real-Time:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.setiap_nomor_yang_anda_pilih_otomatis', 'Setiap nomor yang Anda pilih otomatis tersimpan di memori browser. Jika perangkat mati atau koneksi putus, jawaban Anda aman dan tidak hilang.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.palet_nomor_ragu_ragu', 'Palet Nomor & Ragu-Ragu:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.gunakan_tombol_kuning', 'Gunakan tombol kuning')) ?> <em class="text-amber-300"><?= htmlspecialchars(__t('exam.common.ragu_ragu', 'Ragu-Ragu')) ?></em> <?= htmlspecialchars(__t('exam.exams.jika_belum_yakin_dan_klik_kotak_nomor_di', 'jika belum yakin, dan klik kotak nomor di sebelah kanan untuk berpindah soal secara instan.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.aturan_anti_curang', 'Aturan Anti-Curang:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.jangan_membuka_tab_lain_atau_berganti', 'Jangan membuka tab lain atau berganti aplikasi saat ujian berlangsung untuk menghindari peringatan kecurangan dan diskualifikasi.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.remedial', 'Remedial:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.jika_nilai_anda_di_bawah_kkm_dan_guru', 'Jika nilai Anda di bawah KKM dan guru memberikan izin perbaikan, tombol')) ?> <em class="text-amber-300"><?= htmlspecialchars(__t('exam.exams.kerjakan_remedial', 'Kerjakan Remedial')) ?></em> <?= htmlspecialchars(__t('exam.exams.akan_muncul_di_akun_anda', 'akan muncul di akun Anda.')) ?></li>
            </ul>
        </div>

        <!-- Content Guru -->
        <div id="guideContentGuru" class="hidden space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-book-open text-purple-400"></i> <?= htmlspecialchars(__t('exam.exams.langkah_pengelolaan_guru', 'Langkah Pengelolaan Guru')) ?>
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.membuat_paket_baru', 'Membuat Paket Baru:')) ?></strong> <?= htmlspecialchars(__t('exam.common.klik', 'Klik')) ?> <em><?= htmlspecialchars(__t('exam.exams.buat_ujian_latihan_2', '+ Buat Ujian / Latihan')) ?></em><?= htmlspecialchars(__t('exam.exams.pilih_1_dari_6_kategori_asesmen_tentukan', ', pilih 1 dari 6 kategori asesmen, tentukan standar KKM, durasi menit (atau 0 untuk latihan santai), dan centang opsi acak soal (shuffle).')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.membuat_soal', 'Membuat Soal:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.anda_dapat_menginput_manual_butir_soal', 'Anda dapat menginput manual butir soal dengan gambar (file upload / link URL), kunci jawaban, serta teks penjelasan materi.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.impor_massal_csv', 'Impor Massal CSV:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.gunakan_tombol', 'Gunakan tombol')) ?> <em><?= htmlspecialchars(__t('exam.exams.unduh_template_csv', 'Unduh Template CSV')) ?></em> <?= htmlspecialchars(__t('exam.exams.di_halaman_kelola_soal_untuk_menyiapkan', 'di halaman Kelola Soal untuk menyiapkan puluhan soal di Excel dan mengunggahnya sekali jalan.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.memberikan_izin_remedial', 'Memberikan Izin Remedial:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.buka_halaman_rekap_nilai_klik_tombol', 'Buka halaman Rekap Nilai, klik tombol')) ?> <em><?= htmlspecialchars(__t('exam.common.izinkan_remedial', 'Izinkan Remedial')) ?></em> <?= htmlspecialchars(__t('exam.exams.pada_baris_siswa_yang_belum_tuntas', 'pada baris siswa yang belum tuntas mencapai KKM.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.ekspor_nilai_kelas', 'Ekspor Nilai Kelas:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.klik_tombol', 'Klik tombol')) ?> <em><?= htmlspecialchars(__t('exam.exams.unduh_csv_excel', 'Unduh CSV / Excel')) ?></em> <?= htmlspecialchars(__t('exam.exams.untuk_mengunduh_rekapitulasi_nilai_rapor_2', 'untuk mengunduh rekapitulasi nilai rapor yang siap dicetak atau diolah di Excel.')) ?></li>
            </ul>
        </div>

        <!-- Content Ortu -->
        <div id="guideContentOrtu" class="hidden space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-users text-emerald-400"></i> <?= htmlspecialchars(__t('exam.exams.pendampingan_belajar_wali_murid', 'Pendampingan Belajar Wali Murid')) ?>
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.transparansi_skor', 'Transparansi Skor:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.wali_murid_dapat_langsung_memantau', 'Wali murid dapat langsung memantau perolehan nilai putra/putrinya segera setelah ujian diselesaikan.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.status_kelulusan_kkm', 'Status Kelulusan KKM:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.sistem_memberikan_label_hijau', 'Sistem memberikan label hijau')) ?> <em><?= htmlspecialchars(__t('exam.exams.memenuhi_kkm', 'Memenuhi KKM')) ?></em> <?= htmlspecialchars(__t('exam.exams.atau_merah', 'atau merah')) ?> <em><?= htmlspecialchars(__t('exam.exams.perlu_remedial', 'Perlu Remedial')) ?></em> <?= htmlspecialchars(__t('exam.exams.secara_objektif', 'secara objektif.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.evaluasi_pembahasan', 'Evaluasi Pembahasan:')) ?></strong> <?= htmlspecialchars(__t('exam.common.klik', 'Klik')) ?> <em><?= htmlspecialchars(__t('exam.exams.lihat_rekap_nilai', 'Lihat Rekap Nilai')) ?></em> <?= htmlspecialchars(__t('exam.exams.untuk_membaca_butir_soal_yang_dijawab', 'untuk membaca butir soal yang dijawab salah oleh anak serta mempelajari pembahasan yang disediakan guru.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.riwayat_nilai_remedial', 'Riwayat Nilai Remedial:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.anda_dapat_melihat_perkembangan', 'Anda dapat melihat perkembangan peningkatan nilai anak dari nilai awal sebelum remedial hingga nilai akhir yang dicapai.')) ?></li>
            </ul>
        </div>

        <!-- Content Admin -->
        <div id="guideContentAdmin" class="hidden space-y-3 text-xs text-slate-300">
            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-shield-halved text-rose-400"></i> <?= htmlspecialchars(__t('exam.exams.supervisi_asesmen_sekolah', 'Supervisi Asesmen Sekolah')) ?>
            </h4>
            <ul class="space-y-2.5 list-disc list-inside bg-white/5 p-4 rounded-2xl border border-white/5">
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.monitoring_menyeluruh', 'Monitoring Menyeluruh:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.memantau_seluruh_paket_ujian_uts_ukk_dan', 'Memantau seluruh paket ujian UTS, UKK, dan latihan harian dari seluruh dewan guru.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.audit_nilai_kepatuhan', 'Audit Nilai & Kepatuhan:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.memeriksa_tingkat_kelulusan_kkm_sekolah', 'Memeriksa tingkat kelulusan KKM sekolah dan mengekspor rekapitulasi nilai ke format CSV/Excel.')) ?></li>
                <li><strong class="text-white"><?= htmlspecialchars(__t('exam.exams.dukungan_teknis', 'Dukungan Teknis:')) ?></strong> <?= htmlspecialchars(__t('exam.exams.membantu_guru_dalam_pengaturan_token', 'Membantu guru dalam pengaturan token, jadwal pelaksanaan, dan pemeliharaan butir soal.')) ?></li>
            </ul>
        </div>

        <div class="flex justify-end pt-2 border-t border-white/10">
            <button type="button" onclick="document.getElementById('allRolesGuideModal').classList.add('hidden')" 
                    class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-xs font-bold text-white transition">
                <?= htmlspecialchars(__t('exam.exams.tutup_panduan', 'Tutup Panduan')) ?>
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
                    <i class="fa-solid fa-user-shield"></i> <?= htmlspecialchars(__t('exam.exams.sk_pengawas_ruang_cbt', 'SK Pengawas Ruang CBT')) ?>
                </span>
                <h3 class="text-base font-black text-white mt-1" id="proctorModalExamTitle"><?= htmlspecialchars(__t('exam.exams.penugasan_pengawas_ruang', 'Penugasan Pengawas Ruang')) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('exam.exams.pilih_guru_yang_bertugas_mengawasi_ruang', 'Pilih guru yang bertugas mengawasi ruang lab & rilis token ujian.')) ?></p>
            </div>
            <button type="button" onclick="closeProctorModal()" class="rounded-xl bg-white/5 hover:bg-white/10 p-2 text-slate-400 hover:text-white transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Daftar Pengawas Terdaftar -->
        <div class="space-y-2">
            <label class="block text-xs font-bold text-slate-300"><?= htmlspecialchars(__t('exam.exams.daftar_pengawas_yang_ditugaskan', 'Daftar Pengawas yang Ditugaskan:')) ?></label>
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
                <label class="block text-xs font-bold text-slate-300"><?= htmlspecialchars(__t('exam.exams.pilih_staf_guru_admin_pengawas', 'Pilih Staf / Guru / Admin Pengawas:')) ?></label>
                <select name="teacher_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-400">
                    <option value=""><?= htmlspecialchars(__t('exam.exams.pilih_pengawas_guru_staf_admin', '-- Pilih Pengawas (Guru / Staf / Admin) --')) ?></option>
                    <?php foreach ($teachers_list as $t): ?>
                        <option value="<?= $t['id'] ?>">[<?= strtoupper($t['role'] ?? __t('exam.exams.guru', 'guru')) ?>] <?= htmlspecialchars($t['name']) ?> (<?= htmlspecialchars($t['email']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1">
                    <label class="block text-xs font-bold text-slate-300"><?= htmlspecialchars(__t('exam.exams.ruangan_lab', 'Ruangan / Lab:')) ?></label>
                    <input type="text" name="room_name" value="Lab Komputer 1" required placeholder="<?= htmlspecialchars(__t('exam.exams.contoh_lab_komputer_1', 'Contoh: Lab Komputer 1'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-400">
                </div>
                <div class="space-y-1">
                    <label class="block text-xs font-bold text-slate-300"><?= htmlspecialchars(__t('exam.exams.sesi_ujian', 'Sesi Ujian:')) ?></label>
                    <select name="session_number" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-400">
                        <option value="1"><?= htmlspecialchars(__t('exam.exams.sesi_1_pagi', 'Sesi 1 (Pagi)')) ?></option>
                        <option value="2"><?= htmlspecialchars(__t('exam.exams.sesi_2_siang', 'Sesi 2 (Siang)')) ?></option>
                        <option value="3"><?= htmlspecialchars(__t('exam.exams.sesi_3_sore', 'Sesi 3 (Sore)')) ?></option>
                    </select>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-2">
                <button type="button" onclick="closeProctorModal()" class="rounded-xl px-4 py-2 text-xs text-slate-400 hover:bg-white/5 transition cursor-pointer">
                    <?= htmlspecialchars(__t('cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-purple-600 hover:bg-purple-500 px-4 py-2 text-xs font-bold text-white transition shadow-sm cursor-pointer inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('exam.exams.tugaskan_pengawas', 'Tugaskan Pengawas')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openProctorModal(examId, examTitle, proctorsInfo) {
    document.getElementById('proctorModalExamId').value = examId;
    document.getElementById('proctorModalExamTitle').innerText = <?= json_encode(__t('exam.exams.pengawas', 'Pengawas: ')) ?> + examTitle;

    const container = document.getElementById('proctorListContainer');
    container.innerHTML = '';

    if (!proctorsInfo || proctorsInfo.trim() === '') {
        container.innerHTML = '<div class="text-xs text-slate-500 italic p-3 bg-white/5 rounded-xl text-center">' + <?= json_encode(__t('exam.exams.belum_ada_pengawas_khusus', 'Belum ada pengawas khusus yang ditugaskan untuk ujian ini.')) ?> + '</div>';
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
                    <span class="text-[11px] text-purple-300 font-mono">${pRoomSafe} ${<?= json_encode(__t('exam.exams.o_sesi', '• Sesi')) ?>} ${pSessSafe}</span>
                    <span class="text-[11px] text-emerald-400 font-mono ml-2 font-bold">[Token: ${pTokenSafe}]</span>
                </div>
                <div class="flex items-center gap-1.5">
                    <form method="POST" action="exams.php" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="release_token">
                        <input type="hidden" name="exam_id" value="${examIdSafe}">
                        <input type="hidden" name="proctor_id" value="${pIdSafe}">
                        <button type="submit" class="p-1.5 rounded-lg text-emerald-400 hover:bg-emerald-500/20 transition cursor-pointer" title="<?= htmlspecialchars(__t('exam.exams.rilis_token_baru', 'Rilis Token Baru'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-arrows-rotate"></i>
                        </button>
                    </form>
                    <form method="POST" action="exams.php" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('exam.exams.hapus_penugasan_pengawas', 'Hapus penugasan pengawas?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="remove_proctor">
                        <input type="hidden" name="proctor_id" value="${pIdSafe}">
                        <button type="submit" class="p-1.5 rounded-lg text-slate-400 hover:text-rose-400 hover:bg-rose-500/10 transition cursor-pointer" title="<?= htmlspecialchars(__t('exam.exams.hapus_pengawas', 'Hapus Pengawas'), ENT_QUOTES, 'UTF-8') ?>">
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
