<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/local_ai_helper.php";
require_once __DIR__ . "/../../config/report_card_helper.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_staff_or_teacher = in_array($user_role, ['guru', 'staf', 'administrator'], true);
$is_administrator = $user_role === 'administrator';
$can_administer_students = in_array($user_role, ['administrator', 'staf'], true);

$school_info = getSchoolSettings($pdo);
$report_weights = reportWeightsFromSettings($school_info);
$period = reportPeriod(
    $_GET['academic_year'] ?? ($school_info['academic_year'] ?? null),
    $_GET['semester'] ?? ($school_info['academic_semester'] ?? null),
    $school_info['academic_year'] ?? null
);
$academic_year = $period['year'];
$current_semester = $period['semester'];
$is_genap = $period['semester'] === 'Genap';

$feedback_msg = "";
$feedback_type = "";
if (!empty($_SESSION['report_card_flash'])) {
    $feedback_msg = (string) ($_SESSION['report_card_flash']['msg'] ?? '');
    $feedback_type = (string) ($_SESSION['report_card_flash']['type'] ?? 'success');
    unset($_SESSION['report_card_flash']);
}

// -------------------------------------------------------------
// 1. RESOLUSI SISWA TARGET & PROTEKSI RBAC (ANTI-IDOR)
// -------------------------------------------------------------
$target_student_id = 0;
$parent_children = [];

if ($user_role === 'siswa') {
    // Siswa hanya boleh melihat rapor miliknya sendiri.
    $target_student_id = $user_id;
} elseif ($user_role === 'orang_tua') {
    // Ambil daftar anak yang terhubung ke akun orang tua.
    $stmt_p_kids = $pdo->prepare("
        SELECT u.id, u.name, u.nisn, c.name as class_name
        FROM parent_students ps
        JOIN users u ON ps.student_id = u.id
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE ps.parent_id = ?
        ORDER BY u.name ASC
    ");
    $stmt_p_kids->execute([$user_id]);
    $parent_children = $stmt_p_kids->fetchAll();
    $parent_children_ids = array_map('intval', array_column($parent_children, 'id'));

    $req_child = isset($_GET['student_id']) && is_numeric($_GET['student_id']) ? (int) $_GET['student_id'] : 0;
    if ($req_child > 0 && in_array($req_child, $parent_children_ids, true)) {
        $target_student_id = $req_child;
    } else {
        $target_student_id = !empty($parent_children_ids) ? (int) $parent_children_ids[0] : 0;
    }
} elseif ($is_staff_or_teacher) {
    $requested_student = isset($_GET['student_id']) && is_numeric($_GET['student_id']) ? (int) $_GET['student_id'] : 0;
    if ($requested_student > 0) {
        $target_student_id = $requested_student;
    } else {
        // Untuk guru, prioritaskan siswa binaan wali kelas.
        if ($user_role === 'guru') {
            $stmt_hr_first = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN classes c ON u.class_id = c.id
                WHERE c.homeroom_teacher_id = ? AND u.role = 'siswa' AND u.status IN ('aktif', 'skorsing')
                ORDER BY u.name ASC LIMIT 1
            ");
            $stmt_hr_first->execute([$user_id]);
            $target_student_id = (int) ($stmt_hr_first->fetchColumn() ?: 0);

            // Bila bukan wali kelas, pilih siswa dari rombel yang diajar.
            if ($target_student_id <= 0) {
                $stmt_taught = $pdo->prepare("
                    SELECT u.id FROM users u
                    WHERE u.role = 'siswa' AND u.status IN ('aktif', 'skorsing')
                      AND u.class_id IN (
                          SELECT class_id FROM timetables WHERE teacher_id = ?
                          UNION
                          SELECT class_id FROM exams WHERE teacher_id = ? AND class_id IS NOT NULL
                      )
                    ORDER BY u.class_id ASC, u.name ASC LIMIT 1
                ");
                $stmt_taught->execute([$user_id, $user_id]);
                $target_student_id = (int) ($stmt_taught->fetchColumn() ?: 0);
            }
        }
        if ($target_student_id <= 0) {
            $stmt_first = $pdo->query("SELECT id FROM users WHERE role = 'siswa' AND status IN ('aktif', 'skorsing') ORDER BY class_id ASC, name ASC LIMIT 1");
            $target_student_id = (int) ($stmt_first->fetchColumn() ?: 0);
        }
    }
} else {
    $target_student_id = $user_id;
}

// -------------------------------------------------------------
// 2. AMBIL DATA SISWA LENGKAP (DAPODIK, BUKU INDUK, WALI KELAS)
// -------------------------------------------------------------
$student = null;
try {
    // Profil buku induk (student_master_profiles) dibuat oleh student_master_book.php,
    // sehingga join-nya harus punya fallback bila tabel/kolom belum tersedia.
    $stmt_stu = $pdo->prepare("
        SELECT u.*, c.name as class_name, c.grade_level, c.homeroom_teacher_id,
               hr.name as homeroom_teacher_name, hr.email as homeroom_teacher_email, hr.nip as homeroom_teacher_nip,
               hr.title_degree as homeroom_teacher_degree, hr.signature_image as homeroom_teacher_sig,
               smp.registration_no, smp.birth_place, smp.birth_date, smp.religion, smp.previous_school,
               smp.accepted_date, smp.father_name, smp.mother_name, smp.child_order, smp.num_siblings,
               smp.special_needs
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        LEFT JOIN users hr ON c.homeroom_teacher_id = hr.id
        LEFT JOIN student_master_profiles smp ON smp.student_id = u.id
        WHERE u.id = ? AND u.role = 'siswa'
        LIMIT 1
    ");
    $stmt_stu->execute([$target_student_id]);
    $student = $stmt_stu->fetch();
} catch (Throwable $e_stu_full) {
    try {
        $stmt_stu = $pdo->prepare("
            SELECT u.*, c.name as class_name, c.grade_level, c.homeroom_teacher_id,
                   hr.name as homeroom_teacher_name, hr.email as homeroom_teacher_email, hr.nip as homeroom_teacher_nip,
                   hr.title_degree as homeroom_teacher_degree, hr.signature_image as homeroom_teacher_sig
            FROM users u
            LEFT JOIN classes c ON u.class_id = c.id
            LEFT JOIN users hr ON c.homeroom_teacher_id = hr.id
            WHERE u.id = ? AND u.role = 'siswa'
            LIMIT 1
        ");
        $stmt_stu->execute([$target_student_id]);
        $student = $stmt_stu->fetch();
    } catch (Throwable $e_stu_basic) {
        $student = null;
    }
}

if ($student) {
    // Data orang tua/wali diambil terpisah agar tidak menggandakan baris siswa.
    $parent_rows = [];
    try {
        $stmt_parent = $pdo->prepare("
            SELECT p.name, p.phone, p.address, ps.relation_type
            FROM parent_students ps
            JOIN users p ON p.id = ps.parent_id
            WHERE ps.student_id = ?
            ORDER BY FIELD(ps.relation_type, 'Ayah Kandung', 'Wali Murid', 'Ibu Kandung') DESC, ps.id ASC
        ");
        $stmt_parent->execute([$target_student_id]);
        $parent_rows = $stmt_parent->fetchAll();
    } catch (Throwable $e_parent) {
        $parent_rows = [];
    }
    $student['parent_name'] = $parent_rows[0]['name'] ?? '';
    $student['parent_phone'] = $parent_rows[0]['phone'] ?? '';
    $student['parent_address'] = $parent_rows[0]['address'] ?? '';
    $student['relation_type'] = $parent_rows[0]['relation_type'] ?? '';
    $student['fase'] = reportFaseFromGradeLevel($student['grade_level'] ?? '');
}

// Daftar siswa dan kelas untuk selector guru/admin.
$classes_list = [];
$all_students_report = [];
$prev_student_id = null;
$next_student_id = null;
$selected_class_id = isset($_GET['class_id']) && $_GET['class_id'] !== '' ? (int) $_GET['class_id'] : (int) ($student['class_id'] ?? 0);

if ($is_staff_or_teacher && $student) {
    if ($user_role === 'guru') {
        $stmt_cls = $pdo->prepare("
            SELECT DISTINCT c.id, c.name
            FROM classes c
            WHERE c.homeroom_teacher_id = ?
               OR c.id IN (SELECT class_id FROM timetables WHERE teacher_id = ?)
               OR c.id IN (SELECT class_id FROM exams WHERE teacher_id = ? AND class_id IS NOT NULL)
            ORDER BY c.name ASC
        ");
        $stmt_cls->execute([$user_id, $user_id, $user_id]);
        $classes_list = $stmt_cls->fetchAll();
    } else {
        $classes_list = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();
    }

    $allowed_class_ids = array_map('intval', array_column($classes_list, 'id'));
    if (!empty($allowed_class_ids)) {
        $in_clause = implode(',', $allowed_class_ids);
        $stu_sql = "
            SELECT u.id, u.name, u.nisn, u.class_id, c.name as class_name
            FROM users u
            LEFT JOIN classes c ON u.class_id = c.id
            WHERE u.role = 'siswa' AND u.status IN ('aktif', 'skorsing') AND u.class_id IN ($in_clause)
        ";
        $stu_params = [];
        if ($selected_class_id) {
            $stu_sql .= " AND u.class_id = ?";
            $stu_params[] = $selected_class_id;
        }
        $stu_sql .= " ORDER BY c.name ASC, u.name ASC";
        $stmt_stus = $pdo->prepare($stu_sql);
        $stmt_stus->execute($stu_params);
        $all_students_report = $stmt_stus->fetchAll();

        if (!empty($all_students_report)) {
            $ids = array_map('intval', array_column($all_students_report, 'id'));
            $curr_idx = array_search($target_student_id, $ids, true);
            if ($curr_idx !== false) {
                if ($curr_idx > 0) $prev_student_id = $ids[$curr_idx - 1];
                if ($curr_idx < count($ids) - 1) $next_student_id = $ids[$curr_idx + 1];
            }
        }
    }
}

if (!$student) {
    $page_title = __t('akademik.report_card.data_rapor_siswa', 'Data Rapor Siswa');
    require_once __DIR__ . "/../includes/header.php";
    ?>
    <div class="max-w-md mx-auto my-12 rounded-3xl border border-rose-500/30 bg-slate-900/90 p-8 text-center shadow-2xl">
        <span class="text-4xl block mb-2 text-rose-400"><i class="fa-solid fa-triangle-exclamation"></i></span>
        <h2 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('akademik.common.data_siswa_tidak_ditemukan', 'Data Siswa Tidak Ditemukan')) ?></h2>
        <p class="text-xs text-slate-400 mt-2"><?= htmlspecialchars(__t('akademik.report_card.tidak_ditemukan_data_siswa_aktif_untuk', 'Tidak ditemukan data siswa aktif untuk ditampilkan pada halaman rapor ini.')) ?></p>
        <a href="../index.php" class="mt-4 inline-flex items-center gap-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 px-6 py-2 text-xs font-bold text-white transition"><i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('akademik.common.kembali_ke_dashboard', 'Kembali ke Dashboard')) ?></a>
    </div>
    <?php
    require_once __DIR__ . "/../includes/footer.php";
    exit;
}

// -------------------------------------------------------------
// 3. OTORISASI HALAMAN RAPOR
// -------------------------------------------------------------
$scope = ['can_view' => true, 'can_edit_notes' => false, 'can_edit_subject_desc' => false, 'can_finalize' => false, 'is_homeroom' => false];
if ($is_staff_or_teacher) {
    $scope = reportAccessScope($pdo, $user_id, $user_role, (int) ($student['class_id'] ?? 0), $target_student_id);
    if (!$scope['can_view']) {
        http_response_code(403);
        $page_title = __t('akademik.common.akses_ditolak', 'Akses Ditolak');
        require_once __DIR__ . "/../includes/header.php";
        ?>
        <div class="max-w-md mx-auto my-12 rounded-3xl border border-rose-500/30 bg-slate-900/90 p-8 text-center shadow-2xl">
            <span class="text-4xl block mb-2 text-rose-400"><i class="fa-solid fa-shield-halved"></i></span>
            <h2 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('akademik.report_card.akses_rapor_ditolak', 'Akses Rapor Ditolak')) ?></h2>
            <p class="text-xs text-slate-400 mt-2"><?= htmlspecialchars(__t('akademik.report_card.anda_tidak_mengajar_di_rombel_siswa_ini', 'Anda tidak mengajar di rombel siswa ini dan bukan wali kelasnya. Hubungi administrator bila akses diperlukan.')) ?></p>
            <a href="../index.php" class="mt-4 inline-flex items-center gap-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 px-6 py-2 text-xs font-bold text-white transition"><i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('akademik.common.kembali_ke_dashboard', 'Kembali ke Dashboard')) ?></a>
        </div>
        <?php
        require_once __DIR__ . "/../includes/footer.php";
        exit;
    }
}

// -------------------------------------------------------------
// 4. STATUS FINALISASI RAPOR PERIODE INI
// -------------------------------------------------------------
$finalization = reportFetchFinalization($pdo, $target_student_id, $academic_year, $current_semester);
$report_status = (string) ($finalization['status'] ?? 'draft');
$is_finalized = in_array($report_status, ['final', 'locked'], true);
$is_locked = $report_status === 'locked';
$can_edit_report = !$is_finalized;
$report_self_url = 'report_card.php?' . http_build_query([
    'student_id' => $target_student_id,
    'class_id' => $selected_class_id,
    'semester' => $current_semester,
    'academic_year' => $academic_year,
]);

// -------------------------------------------------------------
// 5. CATATAN RAPOR (WALI KELAS)
// -------------------------------------------------------------
$stmt_rn = $pdo->prepare("
    SELECT * FROM student_report_notes
    WHERE student_id = ? AND academic_year = ? AND semester = ?
    LIMIT 1
");
$stmt_rn->execute([$target_student_id, $academic_year, $current_semester]);
$report_notes = $stmt_rn->fetch() ?: [
    'homeroom_notes' => '',
    'extracurricular' => '',
    'decision_status' => 'belum_ditetapkan',
    'target_next_class' => '',
    'subject_descriptions' => null,
    'pkl_internship' => null,
    'ukk_vocational' => null,
];

// -------------------------------------------------------------
// 6. SIMPAN CATATAN, DESKRIPSI, EKSKUL, PKL & UKK
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_report_notes') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $feedback_msg = __t('faq.invalid_token', 'Token keamanan tidak valid.');
        $feedback_type = "error";
    } elseif (!$can_edit_report) {
        $feedback_msg = __t('akademik.report_card.rapor_periode_ini_sudah_difinalisasi', 'Rapor periode ini sudah difinalisasi. Minta administrator membuka finalisasi sebelum mengubah data.');
        $feedback_type = "error";
    } elseif (!$scope['can_edit_notes'] && !$scope['can_edit_subject_desc']) {
        $feedback_msg = __t('akademik.report_card.anda_tidak_memiliki_hak_untuk_mengubah', 'Anda tidak memiliki hak untuk mengubah data rapor siswa ini.');
        $feedback_type = "error";
    } else {
        $p_student_id = (int) ($_POST['student_id'] ?? $target_student_id);
        if ($p_student_id !== $target_student_id) {
            $feedback_msg = __t('akademik.report_card.data_siswa_tidak_sesuai_dengan_halaman', 'Data siswa tidak sesuai dengan halaman yang dibuka.');
            $feedback_type = "error";
        } else {
            $can_edit_notes_now = $scope['can_edit_notes'];
            $p_notes = $can_edit_notes_now ? trim((string) ($_POST['homeroom_notes'] ?? '')) : (string) ($report_notes['homeroom_notes'] ?? '');
            $p_ekskul = $can_edit_notes_now ? trim((string) ($_POST['extracurricular'] ?? '')) : (string) ($report_notes['extracurricular'] ?? '');
            $p_decision = $can_edit_notes_now ? trim((string) ($_POST['decision_status'] ?? 'belum_ditetapkan')) : (string) ($report_notes['decision_status'] ?? 'belum_ditetapkan');
            if (!in_array($p_decision, ['naik_kelas', 'tinggal_kelas', 'lulus', 'tidak_lulus', 'belum_ditetapkan'], true)) {
                $p_decision = 'belum_ditetapkan';
            }
            $p_target_class = $can_edit_notes_now ? trim((string) ($_POST['target_next_class'] ?? '')) : (string) ($report_notes['target_next_class'] ?? '');
            $p_ukk = $can_edit_notes_now ? trim((string) ($_POST['ukk_vocational'] ?? '')) : (string) ($report_notes['ukk_vocational'] ?? '');

            // Gabungkan deskripsi mapel: hanya mapel yang berhak diedit,
            // deskripsi guru lain tidak boleh terhapus.
            $merged_descs = json_decode((string) ($report_notes['subject_descriptions'] ?? ''), true);
            if (!is_array($merged_descs)) {
                $merged_descs = [];
            }
            if (isset($_POST['subj_desc']) && is_array($_POST['subj_desc'])) {
                foreach ($_POST['subj_desc'] as $s_name => $s_desc) {
                    $s_name = trim((string) $s_name);
                    if ($s_name === '') {
                        continue;
                    }
                    $allowed_subject = $can_administer_students
                        || $scope['is_homeroom']
                        || reportTeachesInClass($pdo, $user_id, (int) ($student['class_id'] ?? 0), $s_name);
                    if (!$allowed_subject) {
                        continue;
                    }
                    $s_desc = trim((string) $s_desc);
                    if ($s_desc === '') {
                        unset($merged_descs[$s_name]);
                    } else {
                        $merged_descs[$s_name] = mb_substr($s_desc, 0, 1000);
                    }
                }
            }
            $p_subj_descs = !empty($merged_descs) ? json_encode($merged_descs, JSON_UNESCAPED_UNICODE) : null;

            // PKL / magang (SMK).
            $p_pkl = $report_notes['pkl_internship'] ?? null;
            if ($can_edit_notes_now) {
                $p_pkl = null;
                if (isset($_POST['pkl_mitra']) && is_array($_POST['pkl_mitra'])) {
                    $cleaned_pkl = [];
                    foreach ($_POST['pkl_mitra'] as $idx => $mitra) {
                        if (trim((string) $mitra) !== '') {
                            $cleaned_pkl[] = [
                                'mitra' => trim((string) $mitra),
                                'lokasi' => trim((string) ($_POST['pkl_lokasi'][$idx] ?? '')),
                                'durasi' => trim((string) ($_POST['pkl_durasi'][$idx] ?? '')),
                                'nilai' => trim((string) ($_POST['pkl_nilai'][$idx] ?? '')),
                                'keterangan' => trim((string) ($_POST['pkl_keterangan'][$idx] ?? '')),
                            ];
                        }
                    }
                    if (!empty($cleaned_pkl)) {
                        $p_pkl = json_encode($cleaned_pkl, JSON_UNESCAPED_UNICODE);
                    }
                }
            }

            try {
                $stmt_sn = $pdo->prepare("
                    INSERT INTO student_report_notes
                    (student_id, academic_year, semester, homeroom_notes, extracurricular, decision_status, target_next_class, subject_descriptions, pkl_internship, ukk_vocational, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        homeroom_notes = VALUES(homeroom_notes),
                        extracurricular = VALUES(extracurricular),
                        decision_status = VALUES(decision_status),
                        target_next_class = VALUES(target_next_class),
                        subject_descriptions = VALUES(subject_descriptions),
                        pkl_internship = VALUES(pkl_internship),
                        ukk_vocational = VALUES(ukk_vocational),
                        created_by = VALUES(created_by),
                        updated_at = NOW()
                ");
                $stmt_sn->execute([
                    $target_student_id,
                    $academic_year,
                    $current_semester,
                    $p_notes,
                    $p_ekskul,
                    $p_decision,
                    $p_target_class !== '' ? $p_target_class : null,
                    $p_subj_descs,
                    $p_pkl,
                    $p_ukk !== '' ? $p_ukk : null,
                    $user_id,
                ]);
                logActivity($pdo, 'SAVE_REPORT_NOTES', "Menyimpan catatan & keputusan rapor siswa ID $target_student_id periode {$academic_year} {$current_semester}");
                $feedback_msg = __t('akademik.report_card.catatan_e_rapor_deskripsi_capaian_dan', 'Catatan e-rapor, deskripsi capaian, dan keputusan kenaikan berhasil disimpan.');
                $feedback_type = "success";
                $report_notes['homeroom_notes'] = $p_notes;
                $report_notes['extracurricular'] = $p_ekskul;
                $report_notes['decision_status'] = $p_decision;
                $report_notes['target_next_class'] = $p_target_class;
                $report_notes['subject_descriptions'] = $p_subj_descs;
                $report_notes['pkl_internship'] = $p_pkl;
                $report_notes['ukk_vocational'] = $p_ukk;
            } catch (Throwable $e) {
                error_log('Save report notes failed: ' . $e->getMessage());
                $feedback_msg = __t('akademik.report_card.gagal_menyimpan_catatan_rapor', 'Gagal menyimpan catatan rapor.');
                $feedback_type = "error";
            }
        }
    }
}

$custom_subj_descs = [];
if (!empty($report_notes['subject_descriptions'])) {
    $decoded_sd = json_decode((string) $report_notes['subject_descriptions'], true);
    if (is_array($decoded_sd)) {
        $custom_subj_descs = $decoded_sd;
    }
}
$pkl_entries = [];
if (!empty($report_notes['pkl_internship'])) {
    $decoded_pkl = json_decode((string) $report_notes['pkl_internship'], true);
    if (is_array($decoded_pkl)) {
        $pkl_entries = $decoded_pkl;
    }
}

// -------------------------------------------------------------
// 7. PRESENSI, NILAI MAPEL & P5 PADA PERIODE TERPILIH
// -------------------------------------------------------------
$att = reportAttendanceSummary($pdo, $target_student_id, $period);
$att_pct = $att['pct'];

$dynamic_subjects = reportSubjectList($pdo);
foreach (array_keys($custom_subj_descs) as $custom_subject) {
    if (!in_array($custom_subject, $dynamic_subjects, true)) {
        $dynamic_subjects[] = $custom_subject;
    }
}
if (empty($dynamic_subjects)) {
    $dynamic_subjects = ['Matematika', 'Bahasa Indonesia', 'Bahasa Inggris'];
}
$grade_components = reportFetchStudentGrades($pdo, $target_student_id, $period, $dynamic_subjects);

$report_grades = [];
$total_final_sum = 0.0;
$counted_subjects = 0;
foreach ($dynamic_subjects as $subj) {
    $comp = $grade_components[$subj] ?? ['tugas' => null, 'uh' => null, 'sts' => null, 'sas' => null];
    $na = reportWeightedScore($comp, null, $report_weights);
    $has_custom = isset($custom_subj_descs[$subj]) && trim((string) $custom_subj_descs[$subj]) !== '';

    if ($has_custom) {
        $deskripsi = trim((string) $custom_subj_descs[$subj]);
    } elseif ($na === null) {
        $deskripsi = __t('akademik.report_card.belum_ada_penilaian_sumatif', 'Belum ada penilaian sumatif pada periode ini.');
    } else {
        $narrative = localAiReportNarrative([
            'subject' => $subj,
            'score' => $na,
            'predicate' => '',
            'show_predicate' => false,
            'show_threshold' => false,
            'components' => array_filter([
                'Tugas' => $comp['tugas'],
                'Sumatif Lingkup Materi' => $comp['uh'],
                'STS' => $comp['sts'],
                'SAS/US' => $comp['sas'],
            ], fn($v) => $v !== null),
            'attendance' => (float) ($att_pct ?? 100),
        ]);
        $deskripsi = "Capaian Tertinggi: {$narrative['strength']} Perlu Peningkatan: {$narrative['growth']}";
    }

    if ($na !== null) {
        $total_final_sum += $na;
        $counted_subjects++;
    }

    $report_grades[] = [
        'subject' => $subj,
        'tugas' => $comp['tugas'],
        'uh' => $comp['uh'],
        'sts' => $comp['sts'],
        'sas' => $comp['sas'],
        'na' => $na,
        'deskripsi' => $deskripsi,
        'custom_used' => $has_custom,
        'raw_custom' => (string) ($custom_subj_descs[$subj] ?? ''),
    ];
}
$average_score = $counted_subjects > 0 ? round($total_final_sum / $counted_subjects, 1) : null;

$p5_data = reportP5Data($pdo, $target_student_id, $academic_year, $current_semester, $period);

// -------------------------------------------------------------
// 8. RAPOR FINAL: GUNAKAN SNAPSHOT YANG SUDAH DISAHKAN
// -------------------------------------------------------------
if ($is_finalized && !empty($finalization['snapshot'])) {
    $snapshot = $finalization['snapshot'];
    if (isset($snapshot['grades']) && is_array($snapshot['grades'])) {
        $report_grades = $snapshot['grades'];
    }
    if (isset($snapshot['attendance']) && is_array($snapshot['attendance'])) {
        $att = array_merge($att, $snapshot['attendance']);
        $att_pct = $att['pct'] ?? $att_pct;
    }
    if (array_key_exists('average', $snapshot)) {
        $average_score = $snapshot['average'];
    }
    if (isset($snapshot['p5']) && is_array($snapshot['p5'])) {
        $p5_data = $snapshot['p5'];
    }
    if (isset($snapshot['notes']) && is_array($snapshot['notes'])) {
        $report_notes = array_merge($report_notes, $snapshot['notes']);
        $custom_subj_descs = [];
        if (!empty($report_notes['subject_descriptions'])) {
            $decoded_sd = json_decode((string) $report_notes['subject_descriptions'], true);
            if (is_array($decoded_sd)) {
                $custom_subj_descs = $decoded_sd;
            }
        }
        $pkl_entries = [];
        if (!empty($report_notes['pkl_internship'])) {
            $decoded_pkl = json_decode((string) $report_notes['pkl_internship'], true);
            if (is_array($decoded_pkl)) {
                $pkl_entries = $decoded_pkl;
            }
        }
    }
}

// -------------------------------------------------------------
// 9. FINALISASI / KUNCI / BUKA RAPOR
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['finalize_report', 'lock_report', 'unlock_report'], true)) {
    $report_action = (string) $_POST['action'];
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $feedback_msg = __t('faq.invalid_token', 'Token keamanan tidak valid.');
        $feedback_type = "error";
    } elseif ($report_action === 'finalize_report') {
        if (!$scope['can_finalize']) {
            $feedback_msg = __t('akademik.report_card.hanya_wali_kelas_atau_administrator_yang', 'Hanya wali kelas atau administrator yang dapat memfinalisasi rapor.');
            $feedback_type = "error";
        } elseif ($is_finalized) {
            $feedback_msg = __t('akademik.report_card.rapor_sudah_difinalisasi_buka_finalisasi', 'Rapor sudah difinalisasi. Buka finalisasi terlebih dahulu.');
            $feedback_type = "error";
        } else {
            $snapshot = [
                'grades' => $report_grades,
                'attendance' => $att,
                'average' => $average_score,
                'p5' => $p5_data,
                'notes' => [
                    'homeroom_notes' => $report_notes['homeroom_notes'] ?? '',
                    'extracurricular' => $report_notes['extracurricular'] ?? '',
                    'decision_status' => $report_notes['decision_status'] ?? 'belum_ditetapkan',
                    'target_next_class' => $report_notes['target_next_class'] ?? '',
                    'subject_descriptions' => $report_notes['subject_descriptions'] ?? null,
                    'pkl_internship' => $report_notes['pkl_internship'] ?? null,
                    'ukk_vocational' => $report_notes['ukk_vocational'] ?? null,
                ],
                'meta' => [
                    'student' => $student['name'],
                    'class' => $student['class_name'] ?? '',
                    'academic_year' => $academic_year,
                    'semester' => $current_semester,
                    'finalized_label' => reportIndonesianDate(date('Y-m-d')),
                ],
            ];
            try {
                reportFinalize($pdo, $target_student_id, $academic_year, $current_semester, $snapshot, $average_score, $user_id);
                logActivity($pdo, 'FINALIZE_REPORT', "Memfinalisasi rapor siswa ID $target_student_id periode {$academic_year} {$current_semester}");
                $_SESSION['report_card_flash'] = ['msg' => __t('akademik.report_card.rapor_berhasil_difinalisasi_dan_dikunci', 'Rapor berhasil difinalisasi dan dikunci dari perubahan.'), 'type' => 'success'];
                header('Location: ' . $report_self_url);
                exit;
            } catch (Throwable $e) {
                error_log('Finalize report failed: ' . $e->getMessage());
                $feedback_msg = __t('akademik.report_card.gagal_memfinalisasi_rapor', 'Gagal memfinalisasi rapor.');
                $feedback_type = "error";
            }
        }
    } elseif ($report_action === 'lock_report') {
        if (!$is_administrator) {
            $feedback_msg = __t('akademik.report_card.hanya_administrator_yang_dapat', 'Hanya administrator yang dapat mengesahkan rapor.');
            $feedback_type = "error";
        } elseif (reportLock($pdo, $target_student_id, $academic_year, $current_semester, $user_id)) {
            logActivity($pdo, 'LOCK_REPORT', "Mengesahkan rapor siswa ID $target_student_id periode {$academic_year} {$current_semester}");
            $_SESSION['report_card_flash'] = ['msg' => __t('akademik.report_card.rapor_disahkan_dan_dikunci_permanen', 'Rapor disahkan dan dikunci permanen.'), 'type' => 'success'];
            header('Location: ' . $report_self_url);
            exit;
        } else {
            $feedback_msg = __t('akademik.report_card.rapor_belum_berstatus_final_sehingga', 'Rapor belum berstatus final sehingga tidak dapat disahkan.');
            $feedback_type = "error";
        }
    } else {
        if (!$is_administrator) {
            $feedback_msg = __t('akademik.report_card.hanya_administrator_yang_dapat_membuka', 'Hanya administrator yang dapat membuka finalisasi rapor.');
            $feedback_type = "error";
        } else {
            reportUnlock($pdo, $target_student_id, $academic_year, $current_semester);
            logActivity($pdo, 'UNLOCK_REPORT', "Membuka finalisasi rapor siswa ID $target_student_id periode {$academic_year} {$current_semester}");
            $_SESSION['report_card_flash'] = ['msg' => __t('akademik.report_card.finalisasi_rapor_dibuka_data_kembali', 'Finalisasi rapor dibuka. Data kembali berstatus draf.'), 'type' => 'success'];
            header('Location: ' . $report_self_url);
            exit;
        }
    }
}

// -------------------------------------------------------------
// 10. REKAM PRESTASI, BK, DAN STATUS ADMINISTRASI
// -------------------------------------------------------------
$ekskul_achievements = [];
try {
    $stmt_stu_ach = $pdo->prepare("
        SELECT ach.*, e.name as ekskul_name
        FROM extracurricular_achievements ach
        LEFT JOIN extracurriculars e ON ach.extracurricular_id = e.id
        WHERE ach.student_id = ? AND ach.verified_by IS NOT NULL
        ORDER BY ach.achievement_date DESC LIMIT 5
    ");
    $stmt_stu_ach->execute([$target_student_id]);
    $ekskul_achievements = $stmt_stu_ach->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e_ach) {
    $ekskul_achievements = [];
}

$student_ekskul_list = [];
try {
    $stmt_stu_ekskul = $pdo->prepare("
        SELECT em.*, e.name as ekskul_name, e.category as ekskul_category
        FROM extracurricular_members em
        JOIN extracurriculars e ON em.extracurricular_id = e.id
        WHERE em.student_id = ? AND em.status = 'aktif'
        ORDER BY e.category DESC, e.name ASC
    ");
    $stmt_stu_ekskul->execute([$target_student_id]);
    $student_ekskul_list = $stmt_stu_ekskul->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e_ek) {
    $student_ekskul_list = [];
}

$bk_achievements = [];
try {
    $stmt_bk_ach = $pdo->prepare("
        SELECT title, category, `date` as incident_date, points
        FROM counseling_records
        WHERE student_id = ? AND type = 'prestasi'
        ORDER BY `date` DESC LIMIT 3
    ");
    $stmt_bk_ach->execute([$target_student_id]);
    $bk_achievements = $stmt_bk_ach->fetchAll();
} catch (Throwable $e_bk1) {
    $bk_achievements = [];
}

$bk_violation_points = 0;
$bk_violation_count = 0;
try {
    $stmt_bk_pts = $pdo->prepare("
        SELECT COALESCE(SUM(points), 0) as total_violations, COUNT(*) as count_violations
        FROM counseling_records
        WHERE student_id = ? AND type = 'pelanggaran'
    ");
    $stmt_bk_pts->execute([$target_student_id]);
    $bk_violation_stat = $stmt_bk_pts->fetch();
    $bk_violation_points = (int) ($bk_violation_stat['total_violations'] ?? 0);
    $bk_violation_count = (int) ($bk_violation_stat['count_violations'] ?? 0);
} catch (Throwable $e_bk2) {
    $bk_violation_points = 0;
    $bk_violation_count = 0;
}

$clearance = getStudentClearanceStatus($pdo, $target_student_id);
$show_clearance_warning = !$is_staff_or_teacher && !$clearance['is_cleared'];
$page_title = __t('akademik.report_card.e_rapor_digital', 'E-Rapor Digital - ') . htmlspecialchars($student['name']);
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $page_title ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 15mm 15mm 15mm;
        }
        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body { 
                background: white !important; 
                color: #0f172a !important; 
                padding: 0 !important; 
                font-size: 10.5pt !important;
            }
            .no-print { display: none !important; }
            .print-only { display: block !important; }
            .print-paper { 
                border: none !important; 
                box-shadow: none !important; 
                max-width: 100% !important; 
                padding: 0 !important;
                background: transparent !important;
                color: #000 !important;
            }
            .print-paper * {
                color: #000 !important;
                border-color: #334155 !important;
            }
            .print-paper .text-white { color: #000 !important; }
            .print-paper .text-slate-300, .print-paper .text-slate-400 { color: #333 !important; }
            .print-paper .bg-slate-950, .print-paper .bg-slate-900, .print-paper .bg-white\/5 {
                background: transparent !important;
            }
            table { border-collapse: collapse !important; width: 100% !important; }
            th, td { border: 1px solid #333 !important; }
            thead th { background-color: #f1f5f9 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .page-break {
                page-break-after: always;
                break-after: page;
            }
            /* Control active tab printing vs full bundle printing */
            body.print-active-only .tab-pane:not(.active-tab) {
                display: none !important;
            }
            body.print-bundle-all .tab-pane {
                display: block !important;
                margin-bottom: 25mm !important;
            }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col items-center p-3 sm:p-6 font-sans antialiased print-active-only">

    <?php 
    $is_my_homeroom_student = ($is_staff_or_teacher && !empty($student['homeroom_teacher_id']) && (int)$student['homeroom_teacher_id'] === $user_id);
    ?>

    <!-- Top Action & Navigation Bar (No-Print) -->
    <div class="no-print w-full max-w-4xl mb-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <a href="../index.php" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
                    <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('pub.dashboard', 'Dashboard')) ?>
                </a>
                <a href="gradebook.php" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs font-semibold text-slate-300 hover:bg-white/10 transition">
                    <i class="fa-solid fa-chart-column"></i> <?= htmlspecialchars(__t('akademik.report_card.leger_nilai', 'Leger Nilai')) ?>
                </a>
                <a href="p5_report.php?student_id=<?= $target_student_id ?>" class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3 py-1.5 text-xs font-bold text-emerald-400 transition">
                    <i class="fa-solid fa-award"></i> <?= htmlspecialchars(__t('akademik.report_card.rapor_p5', 'Rapor P5')) ?>
                </a>
                <?php if ($is_my_homeroom_student): ?>
                    <span class="inline-flex items-center gap-1.5 rounded-xl border border-blue-500/30 bg-blue-500/15 px-3 py-1.5 text-xs font-bold text-blue-300 shadow-sm" title="<?= htmlspecialchars(__t('akademik.report_card.anda_bertindak_sebagai_wali_kelas_resmi', 'Anda bertindak sebagai Wali Kelas resmi untuk rombel ini'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-chalkboard-user"></i> <?= htmlspecialchars(__t('akademik.common.wali_kelas', 'Wali Kelas:')) ?> <?= htmlspecialchars($student['class_name'] ?? 'Binaan') ?>
                    </span>
                <?php elseif ($user_role === 'guru'): ?>
                    <span class="inline-flex items-center gap-1.5 rounded-xl border border-purple-500/30 bg-purple-500/10 px-3 py-1.5 text-xs font-semibold text-purple-300">
                        <i class="fa-solid fa-user-tie"></i> <?= htmlspecialchars(__t('akademik.common.guru_pengampu', 'Guru Pengampu')) ?>
                    </span>
                <?php endif; ?>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <?php if ($can_edit_report && ($scope['can_edit_notes'] || $scope['can_edit_subject_desc'])): ?>
                    <button type="button" onclick="document.getElementById('modalEditNotes').classList.remove('hidden')" class="inline-flex items-center gap-1.5 rounded-xl border border-purple-500/30 bg-purple-500/15 hover:bg-purple-500/25 px-3.5 py-2 text-xs font-bold text-purple-300 transition cursor-pointer shadow-sm">
                        <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('akademik.report_card.edit_catatan_nilai', 'Edit Catatan & Nilai')) ?>
                    </button>
                <?php endif; ?>

                <?php if ($can_edit_report && $scope['can_finalize']): ?>
                    <form method="POST" action="<?= htmlspecialchars($report_self_url) ?>" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('akademik.report_card.finalisasi_rapor_periode_ini_nilai_akan', 'Finalisasi rapor periode ini? Nilai akan dikunci dari perubahan sampai dibuka kembali oleh administrator.')), ENT_QUOTES, 'UTF-8') ?>);">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="finalize_report">
                        <button class="inline-flex items-center gap-1.5 rounded-xl border border-blue-500/30 bg-blue-500/15 hover:bg-blue-500/25 px-3.5 py-2 text-xs font-bold text-blue-300 transition cursor-pointer shadow-sm">
                            <i class="fa-solid fa-lock"></i> <?= htmlspecialchars(__t('akademik.report_card.finalisasi_rapor', 'Finalisasi Rapor')) ?>
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($report_status === 'final' && $is_administrator): ?>
                    <form method="POST" action="<?= htmlspecialchars($report_self_url) ?>" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('akademik.report_card.sahkan_dan_kunci_permanen_rapor_ini', 'Sahkan dan kunci permanen rapor ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="lock_report">
                        <button class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/15 hover:bg-emerald-500/25 px-3.5 py-2 text-xs font-bold text-emerald-300 transition cursor-pointer shadow-sm">
                            <i class="fa-solid fa-stamp"></i> <?= htmlspecialchars(__t('akademik.report_card.sahkan_kunci', 'Sahkan & Kunci')) ?>
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($is_finalized && $is_administrator): ?>
                    <form method="POST" action="<?= htmlspecialchars($report_self_url) ?>" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('akademik.report_card.buka_finalisasi_rapor_nilai_kembali', 'Buka finalisasi rapor? Nilai kembali menjadi draf dan dapat berubah.')), ENT_QUOTES, 'UTF-8') ?>);">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="unlock_report">
                        <button class="inline-flex items-center gap-1.5 rounded-xl border border-amber-500/30 bg-amber-500/15 hover:bg-amber-500/25 px-3.5 py-2 text-xs font-bold text-amber-300 transition cursor-pointer shadow-sm">
                            <i class="fa-solid fa-lock-open"></i> <?= htmlspecialchars(__t('akademik.report_card.buka_finalisasi', 'Buka Finalisasi')) ?>
                        </button>
                    </form>
                <?php endif; ?>

                <!-- Tombol Cetak Lembar Aktif -->
                <button type="button" onclick="printActiveSheet()" class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition cursor-pointer">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('akademik.report_card.cetak_lembar_aktif', 'Cetak Lembar Aktif')) ?>
                </button>

                <!-- Tombol Cetak Berkas Lengkap (Cover + Biodata + Nilai) -->
                <button type="button" onclick="printBundleComplete()" class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/15 hover:bg-emerald-500/25 px-4 py-2 text-xs font-bold text-emerald-300 shadow-sm transition cursor-pointer" title="<?= htmlspecialchars(__t('akademik.report_card.cetak_bundel_resmi_e_rapor_sekaligus', 'Cetak bundel resmi e-rapor sekaligus (Cover, Biodata, dan Lembar Nilai)'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-book-bookmark"></i> <?= htmlspecialchars(__t('akademik.report_card.cetak_1_berkas_lengkap', 'Cetak 1 Berkas Lengkap')) ?>
                </button>
            </div>
        </div>

        <!-- View Switcher Tabs (Nilai Akademik, Cover Rapor, Biodata Peserta Didik) -->
        <div class="flex items-center justify-between flex-wrap gap-2 pt-1 border-t border-white/10">
            <div class="inline-flex p-1 rounded-2xl bg-slate-900 border border-white/10 gap-1 text-xs">
                <button id="btnTabReport" type="button" onclick="switchReportTab('paneReport')" class="inline-flex items-center gap-1.5 rounded-xl border border-blue-500/40 bg-blue-500/20 px-3.5 py-1.5 text-xs font-bold text-blue-300 transition">
                    <i class="fa-solid fa-file-lines"></i> <?= htmlspecialchars(__t('akademik.report_card.1_lembar_nilai_akademik', '1. Lembar Nilai Akademik')) ?>
                </button>
                <button id="btnTabCover" type="button" onclick="switchReportTab('paneCover')" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-1.5 text-xs font-semibold text-slate-300 transition">
                    <i class="fa-solid fa-shield-halved"></i> <?= htmlspecialchars(__t('akademik.report_card.2_halaman_sampul_cover', '2. Halaman Sampul (Cover)')) ?>
                </button>
                <button id="btnTabBiodata" type="button" onclick="switchReportTab('paneBiodata')" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-1.5 text-xs font-semibold text-slate-300 transition">
                    <i class="fa-solid fa-id-card"></i> <?= htmlspecialchars(__t('akademik.report_card.3_biodata_siswa_buku_induk', '3. Biodata Siswa (Buku Induk)')) ?>
                </button>
            </div>

            <div class="text-[11px] text-slate-400">
                <span><?= htmlspecialchars(__t('akademik.report_card.format_e_rapor', 'Format e-Rapor')) ?> <strong><?= htmlspecialchars(__t('akademik.report_card.kurikulum_merdeka', 'Kurikulum Merdeka')) ?></strong> <?= htmlspecialchars(__t('akademik.report_card.o_nilai_sumatif_per_periode', '• nilai sumatif per periode')) ?></span>
            </div>
        </div>

        <?php if (!empty($feedback_msg)): ?>
            <div class="rounded-xl border p-3 text-xs <?= $feedback_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
                <i class="fa-solid <?= $feedback_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-rose-400' ?> mr-1.5"></i>
                <?= htmlspecialchars($feedback_msg) ?>
            </div>
        <?php endif; ?>

        <!-- Status finalisasi rapor periode ini -->
        <div class="rounded-2xl border p-3.5 text-xs flex flex-wrap items-center justify-between gap-3 <?= $report_status === 'locked' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-200' : ($report_status === 'final' ? 'border-blue-500/30 bg-blue-500/10 text-blue-200' : 'border-amber-500/30 bg-amber-500/10 text-amber-200') ?>">
            <div class="flex items-center gap-2">
                <?php if ($report_status === 'locked'): ?>
                    <i class="fa-solid fa-stamp text-emerald-400"></i>
                    <span><strong><?= htmlspecialchars(__t('akademik.report_card.rapor_disahkan_terkunci', 'Rapor disahkan & terkunci.')) ?></strong> <?= htmlspecialchars(__t('akademik.report_card.disahkan_oleh', 'Disahkan oleh')) ?> <?= htmlspecialchars($finalization['approved_by_name'] ?? 'Administrator') ?> <?= htmlspecialchars(__t('akademik.common.pada', 'pada')) ?> <?= htmlspecialchars(reportIndonesianDate($finalization['approved_at'] ?? null)) ?>.</span>
                <?php elseif ($report_status === 'final'): ?>
                    <i class="fa-solid fa-lock text-blue-400"></i>
                    <span><strong><?= htmlspecialchars(__t('akademik.report_card.rapor_final', 'Rapor final.')) ?></strong> <?= htmlspecialchars(__t('akademik.report_card.difinalisasi_oleh', 'Difinalisasi oleh')) ?> <?= htmlspecialchars($finalization['finalized_by_name'] ?? __t('akademik.report_card.wali_kelas', 'Wali Kelas')) ?> <?= htmlspecialchars(__t('akademik.common.pada', 'pada')) ?> <?= htmlspecialchars(reportIndonesianDate($finalization['finalized_at'] ?? null)) ?><?= htmlspecialchars(__t('akademik.report_card.menunggu_pengesahan_administrator', '; menunggu pengesahan administrator.')) ?></span>
                <?php else: ?>
                    <i class="fa-solid fa-pen-ruler text-amber-400"></i>
                    <span><strong><?= htmlspecialchars(__t('akademik.report_card.draf', 'Draf.')) ?></strong> <?= htmlspecialchars(__t('akademik.report_card.nilai_dan_catatan_masih_dapat_berubah', 'Nilai dan catatan masih dapat berubah sampai wali kelas memfinalisasi rapor.')) ?></span>
                <?php endif; ?>
            </div>
            <?php if ($report_status === 'draft'): ?>
                <span class="text-[10px] font-mono uppercase tracking-wider opacity-70"><?= htmlspecialchars($period['label']) ?></span>
            <?php endif; ?>
        </div>

        <?php if ($show_clearance_warning): ?>
            <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs text-amber-100">
                <div class="flex items-center gap-2 font-bold text-amber-300 mb-1.5">
                    <i class="fa-solid fa-circle-info"></i>
                    <span><?= htmlspecialchars(__t('akademik.report_card.administrasi_sekolah_belum_sepenuhnya', 'Administrasi sekolah belum sepenuhnya selesai (rapor tetap dapat diakses).')) ?></span>
                </div>
                <div class="space-y-1 text-[11px] text-amber-200/90">
                    <?php if (!$clearance['finance']['status']): ?>
                        <p><?= htmlspecialchars(__t('akademik.report_card.keuangan', 'Keuangan:')) ?> <?= (int)$clearance['finance']['unpaid_bills'] ?> <?= htmlspecialchars(__t('akademik.report_card.tagihan_belum_lunas', 'tagihan belum lunas (')) ?><?= formatRupiah($clearance['finance']['total_unpaid']) ?>).</p>
                    <?php endif; ?>
                    <?php if (!$clearance['library']['status']): ?>
                        <p><?= htmlspecialchars(__t('akademik.report_card.perpustakaan', 'Perpustakaan:')) ?> <?= (int)$clearance['library']['active_loans'] ?> <?= htmlspecialchars(__t('akademik.report_card.buku_pinjaman_aktif_denda', 'buku pinjaman aktif / denda')) ?> <?= formatRupiah($clearance['library']['fines']) ?>.</p>
                    <?php endif; ?>
                    <?php if (!$clearance['counseling']['status']): ?>
                        <p><?= htmlspecialchars(__t('akademik.report_card.bimbingan_konseling_perlu_konfirmasi', 'Bimbingan konseling: perlu konfirmasi pembinaan (poin')) ?> <?= (int)$clearance['counseling']['points'] ?>).</p>
                    <?php endif; ?>
                </div>
                <p class="mt-2 text-[10px] text-amber-300/70"><?= htmlspecialchars(__t('akademik.report_card.rapor_adalah_hak_akademik_peserta_didik', 'Rapor adalah hak akademik peserta didik dan tidak ditahan karena alasan administratif. Silakan hubungi tata usaha sekolah untuk penyelesaian administrasi.')) ?></p>
            </div>
        <?php endif; ?>

        <!-- Selector Bar for Teachers/Admin -->
        <?php if ($is_staff_or_teacher): ?>
            <div class="rounded-2xl border border-white/10 bg-slate-900/80 p-3.5 backdrop-blur flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2.5">
                    <span class="text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('akademik.common.pilih_siswa', 'Pilih Siswa:')) ?></span>
                    
                    <form method="GET" class="flex flex-wrap items-center gap-2">
                        <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none">
                            <option value=""><?= htmlspecialchars(__t('akademik.common.semua_rombel_2', 'Semua Rombel')) ?></option>
                            <?php foreach ($classes_list as $cl): ?>
                                <option value="<?= $cl['id'] ?>" <?= ($selected_class_id == $cl['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(__t('akademik.common.kelas', 'Kelas')) ?> <?= htmlspecialchars($cl['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <select name="student_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none max-w-[200px]">
                            <?php foreach ($all_students_report as $st): ?>
                                <option value="<?= $st['id'] ?>" <?= ($target_student_id == $st['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($st['name']) ?> (<?= htmlspecialchars($st['class_name'] ?: 'Umum') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <!-- Pilihan Semester (Preset + Manual) -->
                        <select name="semester" onchange="this.form.submit()" class="rounded-xl border border-purple-500/30 bg-purple-500/10 px-3 py-1.5 text-xs font-semibold text-purple-300 focus:outline-none">
                            <option value="Ganjil" <?= ($current_semester === 'Ganjil') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.common.sem_ganjil', 'Sem. Ganjil')) ?></option>
                            <option value="Genap" <?= ($current_semester === 'Genap') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.common.sem_genap', 'Sem. Genap')) ?></option>
                            <?php if (!in_array($current_semester, ['Ganjil', 'Genap'])): ?>
                                <option value="<?= htmlspecialchars($current_semester) ?>" selected><?= htmlspecialchars($current_semester) ?> <?= htmlspecialchars(__t('akademik.common.manual', '(Manual)')) ?></option>
                            <?php endif; ?>
                        </select>

                        <!-- Pilihan / Input Tahun Ajaran -->
                        <div class="inline-flex items-center gap-1 rounded-xl border border-white/10 bg-slate-950 px-2 py-1">
                            <span class="text-[10px] text-slate-400 font-mono"><?= htmlspecialchars(__t('akademik.common.t_a', 'T.A:')) ?></span>
                            <input type="text" name="academic_year" value="<?= htmlspecialchars($academic_year) ?>" 
                                   title="<?= htmlspecialchars(__t('akademik.common.tekan_enter_untuk_menerapkan_tahun_ajaran', 'Tekan Enter untuk menerapkan Tahun Ajaran kustom'), ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="2026/2027" 
                                   class="w-20 bg-transparent text-xs font-mono text-white focus:outline-none text-center">
                            <button type="submit" class="text-[10px] text-blue-400 hover:text-white px-1" title="<?= htmlspecialchars(__t('akademik.common.terapkan', 'Terapkan'), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-check"></i></button>
                        </div>
                    </form>
                </div>

                <!-- Next/Prev Buttons -->
                <div class="flex items-center gap-1.5">
                    <?php if ($prev_student_id): ?>
                        <a href="report_card.php?student_id=<?= $prev_student_id ?>&class_id=<?= $selected_class_id ?>&semester=<?= urlencode($current_semester) ?>&academic_year=<?= urlencode($academic_year) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-2.5 py-1.5 text-xs text-slate-300">
                            <?= htmlspecialchars(__t('akademik.report_card.sebelumnya', '◀ Sebelumnya')) ?>
                        </a>
                    <?php endif; ?>

                    <?php if ($next_student_id): ?>
                        <a href="report_card.php?student_id=<?= $next_student_id ?>&class_id=<?= $selected_class_id ?>&semester=<?= urlencode($current_semester) ?>&academic_year=<?= urlencode($academic_year) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-2.5 py-1.5 text-xs text-slate-300">
                            <?= htmlspecialchars(__t('akademik.report_card.berikutnya', 'Berikutnya ▶')) ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($user_role === 'orang_tua' && count($parent_children) > 1): ?>
            <div class="rounded-2xl border border-blue-500/30 bg-blue-950/40 p-3.5 backdrop-blur flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-bold text-blue-300"><i class="fa-solid fa-children mr-1"></i> <?= htmlspecialchars(__t('akademik.common.pilih_data_anak', 'Pilih Data Anak:')) ?></span>
                    <form method="GET" class="inline-flex items-center gap-2">
                        <select name="student_id" onchange="this.form.submit()" class="rounded-xl border border-blue-500/40 bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white focus:outline-none">
                            <?php foreach ($parent_children as $pk): ?>
                                <option value="<?= $pk['id'] ?>" <?= ($target_student_id == $pk['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($pk['name']) ?> (<?= htmlspecialchars($pk['class_name'] ?: 'Umum') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="semester" value="<?= htmlspecialchars($current_semester) ?>">
                        <input type="hidden" name="academic_year" value="<?= htmlspecialchars($academic_year) ?>">
                    </form>
                </div>
                <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.menampilkan_buku_rapor_untuk_anak_terpilih', 'Menampilkan buku rapor untuk anak terpilih')) ?></span>
            </div>
        <?php endif; ?>
    </div>

    <!-- ========================================================= -->
    <!-- LEMBAR 1: LAPORAN NILAI HASIL BELAJAR AKADEMIK (A4)       -->
    <!-- ========================================================= -->
    <div id="paneReport" class="tab-pane active-tab print-paper w-full max-w-4xl rounded-3xl border border-white/15 bg-slate-900/95 p-6 sm:p-10 shadow-2xl backdrop-blur page-break">
        
        <!-- Kop Surat Resmi -->
        <div class="flex items-center gap-4 border-b-2 border-white/20 pb-5 mb-5">
            <?php 
                $clean_kop_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                $kop_logo_exists = !empty($clean_kop_logo) && (strpos($clean_kop_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
            ?>
            <?php if ($kop_logo_exists): ?>
                <img src="<?= htmlspecialchars($clean_kop_logo) ?>" alt="<?= htmlspecialchars(__t('akademik.common.logo', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" class="h-20 w-20 object-contain shrink-0">
            <?php else: ?>
                <div class="h-16 w-16 rounded-2xl bg-blue-600/20 border border-blue-500/40 text-blue-400 flex items-center justify-center text-3xl font-black shrink-0">
                    <i class="fa-solid fa-school"></i>
                </div>
            <?php endif; ?>
            <div class="flex-1 text-center pr-6">
                <h1 class="text-2xl sm:text-3xl font-black uppercase tracking-tight text-white">
                    <?= htmlspecialchars($school_info['school_name']) ?>
                </h1>
                <p class="text-xs text-slate-300 mt-1"><?= htmlspecialchars($school_info['school_address']) ?></p>
                <p class="text-xs text-slate-400 font-mono"><?= htmlspecialchars(__t('akademik.common.telepon', 'Telepon:')) ?> <?= htmlspecialchars($school_info['school_phone']) ?> <?= htmlspecialchars(__t('akademik.common.email', '| Email:')) ?> <?= htmlspecialchars($school_info['school_email']) ?></p>
                <div class="inline-block mt-2 px-4 py-0.5 rounded-full border border-white/20 bg-white/5 text-[11px] font-bold uppercase tracking-widest text-blue-400">
                    <?= htmlspecialchars(__t('akademik.common.laporan_hasil_belajar_peserta_didik_e', 'Laporan Hasil Belajar Peserta Didik (E-Rapor)')) ?>
                </div>
            </div>
        </div>

        <!-- Identitas Siswa -->
        <div class="grid grid-cols-2 gap-4 text-xs mb-5 bg-slate-950/60 p-4 rounded-2xl border border-white/10">
            <div class="space-y-1.5">
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nama_peserta_didik', 'Nama Peserta Didik')) ?></span><span class="font-bold text-white">: <?= htmlspecialchars($student['name']) ?></span></div>
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.common.nis_nisn', 'NIS / NISN')) ?></span><span class="font-mono text-slate-200">: <?= htmlspecialchars(($student['registration_no'] ?? '') ?: '-') ?> / <?= htmlspecialchars($student['nisn'] ?: '-') ?></span></div>
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.common.kelas_rombel', 'Kelas / Rombel')) ?></span><span class="font-semibold text-slate-200">: <?= htmlspecialchars($student['class_name'] ?? __t('akademik.report_card.belum_ditentukan', 'Belum ditentukan')) ?></span></div>
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.common.fase', 'Fase')) ?></span><span class="font-semibold text-slate-200">: <?= htmlspecialchars($student['fase'] ?? '-') ?></span></div>
            </div>
            <div class="space-y-1.5">
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.common.semester', 'Semester')) ?></span><span class="font-semibold text-white">: <?= htmlspecialchars($current_semester) ?></span></div>
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.common.tahun_ajaran', 'Tahun Ajaran')) ?></span><span class="text-slate-200">: <?= htmlspecialchars($academic_year) ?></span></div>
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('menu.homeroom', 'Wali Kelas')) ?></span><span class="text-slate-200">: <?= htmlspecialchars(($student['homeroom_teacher_name'] ?? '') ?: '-') ?></span></div>
                <div class="flex"><span class="w-32 shrink-0 text-slate-400"><?= htmlspecialchars(__t('akademik.common.status_rapor', 'Status Rapor')) ?></span><span class="font-semibold <?= $report_status === 'locked' ? 'text-emerald-400' : ($report_status === 'final' ? 'text-blue-400' : 'text-amber-400') ?>">: <?= $report_status === 'locked' ? 'Disahkan (terkunci)' : ($report_status === 'final' ? 'Final' : 'Draf') ?></span></div>
            </div>
        </div>

        <!-- A. Tabel Capaian Akademik (Kurikulum Merdeka) -->
        <div class="mb-5">
            <div class="flex items-center justify-between mb-2">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300"><?= htmlspecialchars(__t('akademik.report_card.a_nilai_sumatif_capaian_pembelajaran', 'A. Nilai Sumatif Capaian Pembelajaran')) ?></h3>
                <span class="text-[10px] text-slate-400 font-mono italic"><?= htmlspecialchars(__t('akademik.report_card.skala_0_100', 'Skala 0 - 100')) ?></span>
            </div>
            <div class="overflow-x-auto rounded-2xl border border-white/10">
                <table class="w-full text-left text-xs text-slate-300">
                    <thead class="border-b border-white/10 bg-white/5 text-[10px] uppercase font-bold text-slate-400">
                        <tr>
                            <th class="px-3 py-2.5 text-center w-8"><?= htmlspecialchars(__t('akademik.common.no', 'No')) ?></th>
                            <th class="px-4 py-2.5"><?= htmlspecialchars(__t('akademik.common.mata_pelajaran', 'Mata Pelajaran')) ?></th>
                            <th class="px-3 py-2.5 text-center w-20"><?= htmlspecialchars(__t('akademik.common.nilai_sumatif', 'Nilai Sumatif')) ?></th>
                            <th class="px-4 py-2.5"><?= htmlspecialchars(__t('akademik.report_card.deskripsi_capaian_kompetensi', 'Deskripsi Capaian Kompetensi')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        <?php foreach ($report_grades as $i => $rg): ?>
                            <tr>
                                <td class="px-3 py-2.5 text-center font-mono text-slate-500"><?= $i + 1 ?></td>
                                <td class="px-4 py-2.5 font-semibold text-white">
                                    <?= htmlspecialchars($rg['subject']) ?>
                                    <?php if (!empty($rg['custom_used'])): ?>
                                        <span class="text-[9px] text-purple-400 ml-1 no-print font-normal" title="<?= htmlspecialchars(__t('akademik.report_card.deskripsi_telah_disunting_oleh_guru', 'Deskripsi telah disunting oleh guru'), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-pen-nib"></i></span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-2.5 text-center font-mono font-bold <?= $rg['na'] !== null ? 'text-white' : 'text-slate-500' ?>">
                                    <?= $rg['na'] !== null ? number_format((float)$rg['na'], 1) : '-' ?>
                                </td>
                                <td class="px-4 py-2.5 text-[11px] text-slate-300 leading-relaxed"><?= nl2br(htmlspecialchars((string)$rg['deskripsi'], ENT_QUOTES, 'UTF-8')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Rincian komponen: untuk guru, tidak ikut tercetak pada rapor resmi -->
            <details class="no-print mt-2 rounded-2xl border border-white/10 bg-slate-950/60 p-3 text-xs text-slate-300">
                <summary class="cursor-pointer font-semibold text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.rincian_komponen_nilai_internal_guru', 'Rincian komponen nilai (internal guru, tidak dicetak)')) ?></summary>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-left text-[11px]">
                        <thead class="text-[10px] uppercase text-slate-500">
                            <tr>
                                <th class="px-2 py-1.5"><?= htmlspecialchars(__t('akademik.common.mata_pelajaran', 'Mata Pelajaran')) ?></th>
                                <th class="px-2 py-1.5 text-center"><?= htmlspecialchars(__t('notif.badge_assignment', 'Tugas')) ?></th>
                                <th class="px-2 py-1.5 text-center"><?= htmlspecialchars(__t('akademik.report_card.sumatif_lingkup_materi', 'Sumatif Lingkup Materi')) ?></th>
                                <th class="px-2 py-1.5 text-center"><?= htmlspecialchars(__t('akademik.report_card.sts', 'STS')) ?></th>
                                <th class="px-2 py-1.5 text-center"><?= htmlspecialchars(__t('akademik.report_card.sas_us', 'SAS / US')) ?></th>
                                <th class="px-2 py-1.5 text-center font-bold text-white"><?= htmlspecialchars(__t('akademik.common.nilai_akhir', 'Nilai Akhir')) ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            <?php foreach ($report_grades as $rg_detail): ?>
                                <tr>
                                    <td class="px-2 py-1.5"><?= htmlspecialchars($rg_detail['subject']) ?></td>
                                    <td class="px-2 py-1.5 text-center font-mono"><?= $rg_detail['tugas'] !== null ? $rg_detail['tugas'] : '-' ?></td>
                                    <td class="px-2 py-1.5 text-center font-mono"><?= $rg_detail['uh'] !== null ? $rg_detail['uh'] : '-' ?></td>
                                    <td class="px-2 py-1.5 text-center font-mono"><?= $rg_detail['sts'] !== null ? $rg_detail['sts'] : '-' ?></td>
                                    <td class="px-2 py-1.5 text-center font-mono"><?= $rg_detail['sas'] !== null ? $rg_detail['sas'] : '-' ?></td>
                                    <td class="px-2 py-1.5 text-center font-mono font-bold text-white"><?= $rg_detail['na'] !== null ? number_format((float)$rg_detail['na'], 1) : '-' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-[10px] text-slate-500"><?= htmlspecialchars(__t('akademik.report_card.nilai_akhir_dihitung_dari_rata_rata', 'Nilai akhir dihitung dari rata-rata berbobot komponen sumatif yang tersedia pada periode terpilih. Komponen yang belum ada tidak dihitung sebagai nol. Mapel tanpa asesmen tidak diberi nilai.')) ?></p>
            </details>
        </div>

        <!-- B & C. Ketidakhadiran & Ekstrakurikuler -->
        <div class="mb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <!-- B. Presensi -->
            <div>
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.b_rekapitulasi_ketidakhadiran', 'B. Rekapitulasi Ketidakhadiran')) ?></h3>
                <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-3.5 text-xs space-y-1.5">
                    <div class="flex justify-between border-b border-white/5 pb-1"><span><?= htmlspecialchars(__t('akademik.report_card.1_sakit_s', '1. Sakit (S)')) ?></span><strong class="font-mono"><?= (int)$att['sakit'] ?> <?= htmlspecialchars(__t('akademik.common.hari', 'hari')) ?></strong></div>
                    <div class="flex justify-between border-b border-white/5 pb-1"><span><?= htmlspecialchars(__t('akademik.report_card.2_izin_i', '2. Izin (I)')) ?></span><strong class="font-mono"><?= (int)$att['izin'] ?> <?= htmlspecialchars(__t('akademik.common.hari', 'hari')) ?></strong></div>
                    <div class="flex justify-between border-b border-white/5 pb-1"><span><?= htmlspecialchars(__t('akademik.report_card.3_tanpa_keterangan_alpa_a', '3. Tanpa Keterangan / Alpa (A)')) ?></span><strong class="font-mono <?= $att['alpa'] > 0 ? 'text-rose-400' : '' ?>"><?= (int)$att['alpa'] ?> <?= htmlspecialchars(__t('akademik.common.hari', 'hari')) ?></strong></div>
                    <div class="flex justify-between pt-1"><span><?= htmlspecialchars(__t('akademik.report_card.hadir_termasuk_terlambat', 'Hadir (termasuk terlambat)')) ?></span><strong class="font-mono text-emerald-400"><?= (int)$att['present'] ?> <?= htmlspecialchars(__t('akademik.common.hari_2', 'hari (')) ?><?= $att['pct'] !== null ? $att['pct'] . '%' : '-' ?>)</strong></div>
                </div>
            </div>

            <!-- C. Ekstrakurikuler -->
            <div>
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.c_kegiatan_ekstrakurikuler', 'C. Kegiatan Ekstrakurikuler')) ?></h3>
                <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-3 text-xs text-slate-200 min-h-[110px]">
                    <?php if (!empty($student_ekskul_list)): ?>
                        <div class="space-y-2">
                            <?php foreach ($student_ekskul_list as $sek): ?>
                                <div class="p-2 rounded-xl bg-white/[0.03] border border-white/5 flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <span class="font-bold text-white block text-[11px] truncate"><?= htmlspecialchars($sek['ekskul_name']) ?> (<?= ucfirst($sek['ekskul_category']) ?>)</span>
                                        <?php if (!empty($sek['grade_notes'])): ?>
                                            <p class="text-[10px] text-slate-400 italic line-clamp-1">"<?= htmlspecialchars($sek['grade_notes']) ?>"</p>
                                        <?php endif; ?>
                                    </div>
                                    <span class="inline-flex items-center justify-center w-6 h-6 rounded-lg font-bold text-xs bg-blue-500/20 text-blue-300 border border-blue-500/30 shrink-0">
                                        <?= htmlspecialchars($sek['grade_predicate'] ?: '-') ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif (trim((string)($report_notes['extracurricular'] ?? '')) !== ''): ?>
                        <div class="whitespace-pre-line leading-relaxed"><?= htmlspecialchars($report_notes['extracurricular']) ?></div>
                    <?php else: ?>
                        <p class="text-slate-500 italic text-[11px]"><?= htmlspecialchars(__t('akademik.report_card.belum_ada_data_ekstrakurikuler_pada', 'Belum ada data ekstrakurikuler pada periode ini.')) ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- D. Rekam Prestasi Siswa (data BK tetap internal, tidak dicetak) -->
        <div class="mb-5">
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.d_rekam_prestasi_peserta_didik', 'D. Rekam Prestasi Peserta Didik')) ?></h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-3.5 space-y-1.5">
                    <span class="text-slate-400 font-semibold block text-[11px] mb-1">
                        <i class="fa-solid fa-trophy text-amber-400 mr-1"></i> <?= htmlspecialchars(__t('akademik.report_card.prestasi_apresiasi_sekolah', 'Prestasi & Apresiasi Sekolah')) ?>
                    </span>
                    <?php if (!empty($ekskul_achievements)): ?>
                        <?php foreach ($ekskul_achievements as $ach): ?>
                            <div class="flex items-center justify-between border-b border-white/5 pb-1 gap-2">
                                <div class="min-w-0">
                                    <span class="text-white font-bold block truncate text-[11px]"><?= htmlspecialchars($ach['rank_achieved']) ?> - <?= htmlspecialchars($ach['competition_name']) ?></span>
                                    <span class="text-[9px] text-amber-400 uppercase font-mono"><?= htmlspecialchars(__t('akademik.report_card.tingkat', 'Tingkat')) ?> <?= htmlspecialchars($ach['level']) ?></span>
                                </div>
                                <span class="font-mono text-amber-400 font-bold shrink-0 text-[10px] bg-amber-500/10 px-1.5 py-0.5 rounded border border-amber-500/20"><?= htmlspecialchars(__t('akademik.report_card.juara', 'Juara')) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if (!empty($bk_achievements)): ?>
                        <?php foreach ($bk_achievements as $ach): ?>
                            <div class="flex items-center justify-between border-b border-white/5 pb-1">
                                <span class="text-slate-200 truncate"><?= htmlspecialchars($ach['title']) ?></span>
                                <span class="font-mono text-emerald-400 font-bold shrink-0">+<?= $ach['points'] ?> <?= htmlspecialchars(__t('akademik.common.poin', 'Poin')) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if (empty($ekskul_achievements) && empty($bk_achievements)): ?>
                        <p class="text-slate-500 italic text-[11px]"><?= htmlspecialchars(__t('akademik.report_card.belum_ada_catatan_perlombaan_penghargaan', 'Belum ada catatan perlombaan / penghargaan semester ini.')) ?></p>
                    <?php endif; ?>
                </div>

                <?php if ($is_staff_or_teacher): ?>
                <div class="no-print rounded-2xl border border-white/10 bg-slate-950/60 p-3.5 space-y-1.5">
                    <span class="text-slate-400 font-semibold block text-[11px] mb-1">
                        <i class="fa-solid fa-shield-halved text-blue-400 mr-1"></i> <?= htmlspecialchars(__t('akademik.report_card.indeks_kepatuhan_tata_tertib', 'Indeks Kepatuhan Tata Tertib')) ?> <span class="normal-case font-normal text-slate-500"><?= htmlspecialchars(__t('akademik.report_card.internal_bk_tidak_dicetak', '(internal BK - tidak dicetak)')) ?></span>
                    </span>
                    <div class="flex items-center justify-between border-b border-white/5 pb-1">
                        <span class="text-slate-200"><?= htmlspecialchars(__t('akademik.report_card.total_poin_pelanggaran', 'Total Poin Pelanggaran')) ?></span>
                        <strong class="font-mono <?= $bk_violation_points > 0 ? 'text-amber-400' : 'text-emerald-400' ?>"><?= $bk_violation_points ?> <?= htmlspecialchars(__t('akademik.common.poin_2', 'Poin (')) ?><?= $bk_violation_count ?> <?= htmlspecialchars(__t('akademik.report_card.kejadian', 'Kejadian)')) ?></strong>
                    </div>
                    <div class="flex items-center justify-between pt-1">
                        <span class="text-slate-200"><?= htmlspecialchars(__t('akademik.report_card.status_sikap_perilaku', 'Status Sikap & Perilaku')) ?></span>
                        <strong class="text-emerald-400"><?= $bk_violation_points == 0 ? __t('akademik.report_card.sangat_baik_terpuji', 'Sangat Baik (Terpuji)') : ($bk_violation_points < 20 ? __t('akademik.report_card.baik_kooperatif', 'Baik & Kooperatif') : __t('akademik.report_card.dalam_bimbingan_khusus', 'Dalam Bimbingan Khusus')) ?></strong>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- E. Catatan Perkembangan Karakter & Rekomendasi Wali Kelas -->
        <div class="mb-5">
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.e_catatan_wali_kelas_karakter', 'E. Catatan Wali Kelas & Karakter')) ?></h3>
            <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-4 text-xs text-slate-200 leading-relaxed italic">
                <?php if (trim((string)($report_notes['homeroom_notes'] ?? '')) !== ''): ?>
                    "<?= nl2br(htmlspecialchars($report_notes['homeroom_notes'])) ?>"
                <?php else: ?>
                    <span class="text-slate-500"><?= htmlspecialchars(__t('akademik.common.belum_diisi_oleh_wali_kelas', 'Belum diisi oleh wali kelas.')) ?></span>
                <?php endif; ?>
            </div>
        </div>

        <!-- F. Praktik Kerja Lapangan (PKL) / Magang (Opsional - Terutama SMK/Vokasi) -->
        <?php if (!empty($pkl_entries)): ?>
        <div class="mb-5">
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.f_praktik_kerja_lapangan_pkl_magang', 'F. Praktik Kerja Lapangan (PKL) & Magang Industri')) ?></h3>
            <div class="overflow-x-auto rounded-2xl border border-white/10">
                <table class="w-full text-left text-xs text-slate-300">
                    <thead class="border-b border-white/10 bg-white/5 text-[10px] uppercase font-bold text-slate-400">
                        <tr>
                            <th class="px-3 py-2 text-center w-8"><?= htmlspecialchars(__t('akademik.common.no', 'No')) ?></th>
                            <th class="px-4 py-2"><?= htmlspecialchars(__t('akademik.report_card.mitra_dunia_usaha_industri_dudi', 'Mitra Dunia Usaha / Industri (DUDI)')) ?></th>
                            <th class="px-3 py-2"><?= htmlspecialchars(__t('akademik.common.lokasi', 'Lokasi')) ?></th>
                            <th class="px-3 py-2 text-center"><?= htmlspecialchars(__t('akademik.common.durasi', 'Durasi')) ?></th>
                            <th class="px-3 py-2 text-center"><?= htmlspecialchars(__t('akademik.common.nilai', 'Nilai')) ?></th>
                            <th class="px-4 py-2"><?= htmlspecialchars(__t('akademik.report_card.keterangan_kompetensi_yang_dikuasai', 'Keterangan / Kompetensi yang Dikuasai')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        <?php foreach ($pkl_entries as $idx_pkl => $pkl): ?>
                            <tr>
                                <td class="px-3 py-2 text-center font-mono text-slate-500"><?= $idx_pkl + 1 ?></td>
                                <td class="px-4 py-2 font-semibold text-white"><?= htmlspecialchars($pkl['mitra'] ?? '-') ?></td>
                                <td class="px-3 py-2 text-slate-300"><?= htmlspecialchars($pkl['lokasi'] ?? '-') ?></td>
                                <td class="px-3 py-2 text-center text-slate-300"><?= htmlspecialchars($pkl['durasi'] ?? '-') ?></td>
                                <td class="px-3 py-2 text-center font-mono font-bold text-emerald-400"><?= htmlspecialchars($pkl['nilai'] ?? '-') ?></td>
                                <td class="px-4 py-2 text-[11px] text-slate-300"><?= htmlspecialchars($pkl['keterangan'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- G. Rapor Projek Penguatan Profil Pelajar Pancasila (P5) -->
        <div class="mb-5">
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.g_projek_penguatan_profil_pelajar', 'G. Projek Penguatan Profil Pelajar Pancasila (P5)')) ?></h3>
            <?php if (!empty($p5_data)): ?>
                <div class="space-y-3">
                    <?php foreach ($p5_data as $project): ?>
                        <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-3.5 text-xs">
                            <div class="border-b border-white/5 pb-2 mb-2">
                                <span class="font-bold text-white"><?= htmlspecialchars($project['title'] ?? '-') ?></span>
                                <span class="block text-[10px] text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.tema', 'Tema:')) ?> <?= htmlspecialchars($project['theme'] ?? '-') ?> &bull; <?= htmlspecialchars($project['phase'] ?? '-') ?> <?= htmlspecialchars(__t('akademik.report_card.o_t_a', '• T.A')) ?> <?= htmlspecialchars($project['academic_year'] ?? $academic_year) ?></span>
                            </div>
                            <?php if (!empty($project['dimensions'])): ?>
                                <div class="space-y-1.5">
                                    <?php foreach ($project['dimensions'] as $dim): ?>
                                        <div class="flex items-start justify-between gap-3 border-b border-white/5 pb-1">
                                            <div class="min-w-0">
                                                <span class="text-slate-200"><?= htmlspecialchars($dim['dimension'] ?? '-') ?></span>
                                                <span class="block text-[10px] text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.sub_elemen', 'Sub-elemen:')) ?> <?= htmlspecialchars($dim['sub_element'] ?? '-') ?></span>
                                            </div>
                                            <span class="font-mono text-[10px] whitespace-nowrap <?= ($dim['predicate'] ?? null) !== null ? 'text-emerald-300' : 'text-slate-500' ?>"><?= htmlspecialchars(reportP5PredicateLabel($dim['predicate'] ?? null)) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="text-[11px] text-slate-500 italic"><?= htmlspecialchars(__t('akademik.report_card.rubrik_dimensi_projek_belum_dikonfigurasi', 'Rubrik dimensi projek belum dikonfigurasi.')) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($project['note'])): ?>
                                <p class="mt-2 text-[11px] italic text-slate-400">"<?= nl2br(htmlspecialchars($project['note'])) ?>"</p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-4 text-xs text-slate-500 italic"><?= htmlspecialchars(__t('akademik.report_card.belum_ada_projek_p5_pada_tahun_ajaran_ini', 'Belum ada projek P5 pada tahun ajaran ini.')) ?></div>
            <?php endif; ?>
        </div>

        <!-- H. Uji Kompetensi Keahlian (SMK) -->
        <?php if (trim((string)($report_notes['ukk_vocational'] ?? '')) !== ''): ?>
            <div class="mb-5">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-2"><?= htmlspecialchars(__t('akademik.report_card.h_uji_kompetensi_keahlian_ukk_smk', 'H. Uji Kompetensi Keahlian (UKK) - SMK')) ?></h3>
                <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-4 text-xs text-slate-200 leading-relaxed whitespace-pre-line"><?= htmlspecialchars($report_notes['ukk_vocational']) ?></div>
            </div>
        <?php endif; ?>

        <!-- KOTAK KEPUTUSAN KENAIKAN KELAS / KELULUSAN (Standar Resmi Rapor Akhir Tahun / Semester Genap) -->
        <?php
        $decision_status = $report_notes['decision_status'] ?? 'belum_ditetapkan';
        $target_next_class = $report_notes['target_next_class'] ?? '';
        ?>
        <div class="mb-6 rounded-2xl border-2 <?= $decision_status === 'tinggal_kelas' || $decision_status === 'tidak_lulus' ? 'border-rose-500/40 bg-rose-500/5' : 'border-blue-500/40 bg-blue-500/5' ?> p-4 text-xs">
            <div class="flex items-center justify-between mb-2">
                <h3 class="font-black uppercase tracking-wider text-white flex items-center gap-2">
                    <i class="fa-solid fa-graduation-cap text-blue-400"></i>
                    <?= htmlspecialchars(__t('akademik.common.keputusan_hasil_akhir_pembelajaran', 'Keputusan Hasil Akhir Pembelajaran')) ?>
                </h3>
                <span class="text-[10px] font-mono uppercase px-2 py-0.5 rounded-full border border-white/20 bg-white/5 text-slate-300">
                    <?= htmlspecialchars(__t('akademik.common.semester', 'Semester')) ?> <?= htmlspecialchars($current_semester) ?> <?= htmlspecialchars(__t('akademik.common.t_a_2', '- T.A')) ?> <?= htmlspecialchars($academic_year) ?>
                </span>
            </div>
            
            <div class="text-slate-200 leading-relaxed">
                <?php if ($is_genap || in_array($decision_status, ['naik_kelas', 'tinggal_kelas', 'lulus', 'tidak_lulus'])): ?>
                    <p class="mb-2"><?= htmlspecialchars(__t('akademik.report_card.berdasarkan_pencapaian_seluruh_tujuan', 'Berdasarkan pencapaian seluruh tujuan pembelajaran, rekapitulasi kehadiran, serta rapat pleno dewan guru, peserta didik dinyatakan:')) ?></p>
                    <div class="p-3 rounded-xl border border-white/10 bg-slate-950/80 font-bold text-sm flex flex-wrap items-center gap-3">
                        <?php if ($decision_status === 'naik_kelas'): ?>
                            <span class="inline-flex items-center gap-1.5 text-emerald-400">
                                <i class="fa-solid fa-circle-check text-base"></i> <?= htmlspecialchars(__t('akademik.report_card.naik_ke_kelas', 'NAIK KE KELAS:')) ?>
                            </span>
                            <span class="px-3 py-1 rounded-lg bg-emerald-500/20 text-emerald-300 border border-emerald-500/40 tracking-wide">
                                <?= htmlspecialchars(!empty($target_next_class) ? $target_next_class : 'Tingkat Selanjutnya') ?>
                            </span>
                        <?php elseif ($decision_status === 'tinggal_kelas'): ?>
                            <span class="inline-flex items-center gap-1.5 text-rose-400">
                                <i class="fa-solid fa-circle-xmark text-base"></i> <?= htmlspecialchars(__t('akademik.report_card.tinggal_di_kelas', 'TINGGAL DI KELAS:')) ?>
                            </span>
                            <span class="px-3 py-1 rounded-lg bg-rose-500/20 text-rose-300 border border-rose-500/40 tracking-wide">
                                <?= htmlspecialchars(!empty($target_next_class) ? $target_next_class : ($student['class_name'] ?? __t('akademik.report_card.kelas_semula', 'Kelas Semula'))) ?>
                            </span>
                        <?php elseif ($decision_status === 'lulus'): ?>
                            <span class="inline-flex items-center gap-1.5 text-emerald-400">
                                <i class="fa-solid fa-certificate text-base"></i> <?= htmlspecialchars(__t('akademik.report_card.lulus', 'LULUS')) ?>
                            </span>
                            <span class="text-xs text-slate-300 font-normal"><?= htmlspecialchars(__t('akademik.report_card.telah_menyelesaikan_seluruh_program', 'Telah menyelesaikan seluruh program pembelajaran di jenjang pendidikan ini.')) ?></span>
                        <?php elseif ($decision_status === 'tidak_lulus'): ?>
                            <span class="inline-flex items-center gap-1.5 text-rose-400">
                                <i class="fa-solid fa-triangle-exclamation text-base"></i> <?= htmlspecialchars(__t('akademik.report_card.tidak_lulus', 'TIDAK LULUS')) ?>
                            </span>
                        <?php else: ?>
                            <span class="text-amber-400 italic font-medium">
                                <i class="fa-solid fa-clock-rotate-left mr-1"></i> <?= htmlspecialchars(__t('akademik.report_card.status_kenaikan_kelulusan_belum', 'Status kenaikan/kelulusan belum ditetapkan oleh Wali Kelas.')) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="p-2.5 rounded-xl border border-white/10 bg-slate-950/60 flex items-center justify-between text-slate-300">
                        <span><i class="fa-solid fa-circle-info text-blue-400 mr-1.5"></i> <strong><?= htmlspecialchars(__t('akademik.common.semester_ganjil_2', 'Semester Ganjil:')) ?></strong> <?= htmlspecialchars(__t('akademik.common.peserta_didik_melanjutkan_kegiatan', 'Peserta didik melanjutkan kegiatan pembelajaran ke Semester Genap.')) ?></span>
                        <span class="text-emerald-400 font-bold"><i class="fa-solid fa-check-circle"></i> <?= htmlspecialchars(__t('akademik.report_card.berkelanjutan', 'Berkelanjutan')) ?></span>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($is_staff_or_teacher): ?>
                <p class="no-print mt-2 text-[10px] text-slate-500"><?= htmlspecialchars(__t('akademik.report_card.keputusan_ini_bersifat_akademik', 'Keputusan ini bersifat akademik. Perpindahan rombel/kelulusan dieksekusi di modul Kenaikan Kelas agar data kelas tetap konsisten.')) ?><?php if ($is_administrator): ?> <a href="../admin/promotion.php" class="text-blue-400 underline"><?= htmlspecialchars(__t('akademik.report_card.buka_modul_kenaikan_kelas', 'Buka modul Kenaikan Kelas')) ?></a><?php endif; ?></p>
            <?php endif; ?>
        </div>

        <!-- Tanda Tangan Tiga Pihak -->
        <div class="grid grid-cols-3 gap-4 text-center text-xs text-slate-300 pt-5 border-t border-white/10">
            <div>
                <p class="text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.orang_tua_wali_murid', 'Orang Tua / Wali Murid,')) ?></p>
                <div class="h-16"></div>
                <p class="font-bold underline text-white"><?= htmlspecialchars(($student['parent_name'] ?? '') !== '' ? $student['parent_name'] : '..........................................') ?></p>
            </div>
            <div>
                <?= renderOfficialSignatureHtml($pdo, 'wali_kelas', [
                    'teacher_id' => $student['homeroom_teacher_id'] ?? 0,
                    'custom_name' => !empty($student['homeroom_teacher_name']) ? ($student['homeroom_teacher_name'] . (!empty($student['homeroom_teacher_degree']) ? ', ' . $student['homeroom_teacher_degree'] : '')) : null,
                    'custom_nip' => $student['homeroom_teacher_nip'] ?? null,
                    'custom_signature_image' => $student['homeroom_teacher_sig'] ?? null,
                    'custom_title' => __t('akademik.report_card.wali_kelas', 'Wali Kelas') . ($student['class_name'] ?? ''),
                    'doc_type' => 'RAPOR',
                    'doc_num' => 'RAPOR-' . $student['id'] . '-' . ($student['nisn'] ?: '2026'),
                    'student_name' => $student['name'],
                    'show_city_date' => true,
                    'align' => 'center'
                ]) ?>
            </div>
            <div>
                <p class="text-slate-400"><?= htmlspecialchars(__t('akademik.common.mengetahui', 'Mengetahui,')) ?></p>
                <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                    'doc_type' => 'RAPOR',
                    'doc_num' => 'RAPOR-' . $student['id'] . '-' . ($student['nisn'] ?: '2026'),
                    'student_name' => $student['name'],
                    'show_city_date' => false,
                    'align' => 'center'
                ]) ?>
            </div>
        </div>

    </div>

    <!-- ========================================================= -->
    <!-- LEMBAR 2: HALAMAN SAMPUL (COVER RAPOR PESERTA DIDIK)      -->
    <!-- ========================================================= -->
    <div id="paneCover" class="tab-pane hidden print-paper w-full max-w-4xl rounded-3xl border border-white/15 bg-slate-900/95 p-8 sm:p-14 shadow-2xl backdrop-blur text-center flex flex-col justify-between min-h-[920px] page-break">
        <div class="border-4 border-double border-white/20 p-8 sm:p-12 rounded-2xl h-full flex flex-col justify-between">
            
            <!-- Logo & Kementerian -->
            <div class="space-y-4">
                <?php 
                    $clean_cov_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                    $cov_logo_exists = !empty($clean_cov_logo) && (strpos($clean_cov_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
                ?>
                <?php if ($cov_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_cov_logo) ?>" alt="<?= htmlspecialchars(__t('akademik.common.logo', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" class="inline-block h-24 w-24 object-contain mb-2">
                <?php else: ?>
                    <div class="inline-flex items-center justify-center w-24 h-24 rounded-3xl bg-blue-500/10 border-2 border-blue-500/30 text-blue-400 text-5xl mb-2 shadow-inner">
                        <i class="fa-solid fa-graduation-cap"></i>
                    </div>
                <?php endif; ?>
                <h2 class="text-xs sm:text-sm font-bold uppercase tracking-widest text-slate-300 leading-relaxed">
                    <?= htmlspecialchars(reportMinistryName($school_info)) ?>
                    <?php $dinas_line = reportSchoolDinasLine($school_info); ?>
                    <?php if ($dinas_line !== ''): ?><br><?= htmlspecialchars($dinas_line) ?><?php endif; ?>
                </h2>
                <div class="pt-6">
                    <h1 class="text-3xl sm:text-4xl font-black uppercase tracking-tight text-white">
                        <?= htmlspecialchars(__t('akademik.report_card.rapor_peserta_didik', 'RAPOR PESERTA DIDIK')) ?>
                    </h1>
                    <p class="text-xs sm:text-sm font-bold tracking-widest text-blue-400 mt-1 uppercase">
                        <?= htmlspecialchars(__t('akademik.report_card.kurikulum_merdeka_2', 'KURIKULUM MERDEKA')) ?>
                    </p>
                </div>
            </div>

            <!-- Identitas Sekolah -->
            <div class="my-8 space-y-2.5">
                <p class="text-[11px] uppercase font-bold tracking-widest text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nama_satuan_pendidikan', 'Nama Satuan Pendidikan:')) ?></p>
                <div class="inline-block px-8 py-3.5 rounded-2xl border-2 border-white/20 bg-white/5 max-w-md w-full">
                    <h3 class="text-xl sm:text-2xl font-black uppercase text-white tracking-wide">
                        <?= htmlspecialchars($school_info['school_name']) ?>
                    </h3>
                    <p class="text-xs text-slate-300 mt-1"><?= htmlspecialchars(__t('akademik.common.npsn', 'NPSN:')) ?> <?= htmlspecialchars(($school_info['school_npsn'] ?? '') ?: '-') ?></p>
                </div>
            </div>

            <!-- Identitas Siswa -->
            <div class="my-6 max-w-md mx-auto w-full">
                <p class="text-[11px] uppercase font-bold tracking-widest text-slate-400 mb-2"><?= htmlspecialchars(__t('akademik.report_card.identitas_peserta_didik', 'Identitas Peserta Didik:')) ?></p>
                <div class="rounded-2xl border border-white/20 bg-slate-950/70 p-5 text-left space-y-2 text-xs">
                    <div class="flex"><span class="w-32 text-slate-400 font-semibold"><?= htmlspecialchars(__t('akademik.common.nama_lengkap', 'Nama Lengkap')) ?></span><span class="font-bold text-sm text-white">: <?= htmlspecialchars($student['name']) ?></span></div>
                    <div class="flex"><span class="w-32 text-slate-400 font-semibold"><?= htmlspecialchars(__t('akademik.common.nis_nisn', 'NIS / NISN')) ?></span><span class="font-mono text-slate-200">: <?= htmlspecialchars(($student['registration_no'] ?? '') ?: '-') ?> / <?= htmlspecialchars($student['nisn'] ?: '-') ?></span></div>
                    <div class="flex"><span class="w-32 text-slate-400 font-semibold"><?= htmlspecialchars(__t('akademik.report_card.kelas_fase', 'Kelas / Fase')) ?></span><span class="font-semibold text-slate-200">: <?= htmlspecialchars($student['class_name'] ?? '-') ?> <?= htmlspecialchars(__t('akademik.report_card.fase', '/ Fase')) ?> <?= htmlspecialchars($student['fase'] ?? '-') ?></span></div>
                    <div class="flex"><span class="w-32 text-slate-400 font-semibold"><?= htmlspecialchars(__t('akademik.common.semester', 'Semester')) ?></span><span class="font-semibold text-slate-200">: <?= htmlspecialchars($current_semester) ?></span></div>
                </div>
            </div>

            <!-- Bagian Bawah Cover -->
            <div class="space-y-1 text-xs text-slate-300 pt-6 border-t border-white/10">
                <p class="font-bold text-white"><?= htmlspecialchars($school_info['school_address']) ?></p>
                <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('akademik.common.tahun_ajaran_2', 'Tahun Ajaran:')) ?> <strong class="text-white"><?= htmlspecialchars($academic_year) ?></strong> <?= htmlspecialchars(__t('akademik.report_card.o_semester', '• Semester:')) ?> <strong class="text-white"><?= htmlspecialchars($current_semester) ?></strong></p>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- LEMBAR 3: BIODATA PESERTA DIDIK (BUKU INDUK DAPODIK)       -->
    <!-- ========================================================= -->
    <div id="paneBiodata" class="tab-pane hidden print-paper w-full max-w-4xl rounded-3xl border border-white/15 bg-slate-900/95 p-6 sm:p-10 shadow-2xl backdrop-blur page-break">
        
        <!-- Header Biodata -->
        <div class="text-center border-b-2 border-white/20 pb-4 mb-6">
            <h2 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-white">
                <?= htmlspecialchars(__t('akademik.report_card.keterangan_tentang_diri_peserta_didik', 'KETERANGAN TENTANG DIRI PESERTA DIDIK')) ?>
            </h2>
            <p class="text-xs text-slate-400 mt-1 uppercase tracking-wider"><?= htmlspecialchars(__t('akademik.report_card.buku_laporan_hasil_belajar_buku_induk', 'Buku Laporan Hasil Belajar (Buku Induk Peserta Didik)')) ?></p>
        </div>

        <!-- Tabel Biodata Lengkap -->
        <div class="space-y-2 text-xs text-slate-200 mb-8">
            <table class="w-full text-left text-xs border-collapse">
                <tbody class="divide-y divide-white/10">
                    <tr><td class="py-2.5 w-8 font-mono text-slate-400">1.</td><td class="py-2.5 w-60 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nama_lengkap_peserta_didik', 'Nama Lengkap Peserta Didik')) ?></td><td class="py-2.5 font-bold text-white">: <?= htmlspecialchars($student['name']) ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">2.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nomor_induk_siswa_nasional_nisn', 'Nomor Induk Siswa Nasional (NISN)')) ?></td><td class="py-2.5 font-mono">: <?= htmlspecialchars($student['nisn'] ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">3.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nomor_induk_siswa_nis', 'Nomor Induk Siswa (NIS)')) ?></td><td class="py-2.5 font-mono">: <?= htmlspecialchars(($student['registration_no'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">4.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.tempat_tanggal_lahir', 'Tempat, Tanggal Lahir')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['birth_place'] ?? '') ?: '-') ?>, <?= htmlspecialchars(reportIndonesianDate($student['birth_date'] ?? null)) ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">5.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.jenis_kelamin', 'Jenis Kelamin')) ?></td><td class="py-2.5">: <?= ($student['gender'] ?? '') === 'L' ? 'Laki-laki (L)' : ((($student['gender'] ?? '') === 'P') ? 'Perempuan (P)' : '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">6.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.agama', 'Agama')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['religion'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">7.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.status_dalam_keluarga', 'Status dalam Keluarga')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['relation_type'] ?? '') ?: '-') ?><?= !empty($student['child_order']) ? __t('akademik.report_card.anak_ke', '(anak ke-') . (int)$student['child_order'] . (!empty($student['num_siblings']) ? __t('akademik.report_card.dari', 'dari') . (int)$student['num_siblings'] . ' bersaudara' : '') . ')' : '' ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">8.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.alamat_tempat_tinggal_peserta_didik', 'Alamat Tempat Tinggal Peserta Didik')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['address'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">9.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nomor_telepon_whatsapp_siswa', 'Nomor Telepon / WhatsApp Siswa')) ?></td><td class="py-2.5 font-mono">: <?= htmlspecialchars(($student['phone'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">10.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.sekolah_asal_jenjang_sebelumnya', 'Sekolah Asal (Jenjang Sebelumnya)')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['previous_school'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">11.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.diterima_di_sekolah_ini', 'Diterima di Sekolah Ini')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['class_name'] ?? '') ?: '-') ?><?= !empty($student['accepted_date']) ? __t('akademik.report_card.pada_tanggal', 'pada tanggal') . htmlspecialchars(reportIndonesianDate($student['accepted_date'])) : '' ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">12.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nama_orang_tua_wali', 'Nama Orang Tua / Wali')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['parent_name'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">13.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.alamat_orang_tua_wali', 'Alamat Orang Tua / Wali')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['parent_address'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">14.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nomor_telepon_orang_tua_wali', 'Nomor Telepon Orang Tua / Wali')) ?></td><td class="py-2.5 font-mono">: <?= htmlspecialchars(($student['parent_phone'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">15.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nama_ayah_kandung', 'Nama Ayah Kandung')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['father_name'] ?? '') ?: '-') ?></td></tr>
                    <tr><td class="py-2.5 font-mono text-slate-400">16.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.nama_ibu_kandung', 'Nama Ibu Kandung')) ?></td><td class="py-2.5">: <?= htmlspecialchars(($student['mother_name'] ?? '') ?: '-') ?></td></tr>
                    <?php if (!empty($student['special_needs']) && strcasecmp((string)$student['special_needs'], 'Tidak Ada') !== 0): ?>
                        <tr><td class="py-2.5 font-mono text-slate-400">17.</td><td class="py-2.5 text-slate-400"><?= htmlspecialchars(__t('akademik.report_card.kebutuhan_khusus', 'Kebutuhan Khusus')) ?></td><td class="py-2.5">: <?= htmlspecialchars((string)$student['special_needs']) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pas Foto 3x4 & Tanda Tangan Kepala Sekolah -->
        <div class="pt-6 border-t border-white/10 flex items-center justify-between gap-6">
            <div class="w-32 h-44 rounded-xl border-2 border-dashed border-white/20 bg-slate-950/60 flex flex-col items-center justify-center text-center p-2 text-slate-400 shrink-0">
                <i class="fa-solid fa-user text-3xl mb-1 opacity-50"></i>
                <span class="text-[10px] font-mono leading-tight"><?= htmlspecialchars(__t('akademik.report_card.pas_foto_siswa', 'Pas Foto Siswa')) ?><br><?= htmlspecialchars(__t('akademik.report_card.3_x_4_cm', '3 x 4 cm')) ?></span>
            </div>

            <div class="w-72 text-center text-xs">
                <p class="text-slate-400"><?= htmlspecialchars($school_info['doc_city'] ?? 'Jakarta') ?>, <?= htmlspecialchars(reportIndonesianDate(date('Y-m-d'))) ?></p>
                <p class="font-bold text-white mt-1"><?= htmlspecialchars(__t('akademik.report_card.kepala_sekolah', 'Kepala Sekolah,')) ?></p>
                <?= renderOfficialSignatureHtml($pdo, 'headmaster', [
                    'doc_type' => 'BIODATA',
                    'doc_num' => 'BIO-' . $student['id'] . '-' . ($student['nisn'] ?: '2026'),
                    'student_name' => $student['name'],
                    'show_city_date' => false,
                    'align' => 'center'
                ]) ?>
            </div>
        </div>
    </div>

    <!-- ========================================================= -->
    <!-- MODAL EDIT CATATAN & KEPUTUSAN RAPOR (GURU & WALI KELAS) -->
    <!-- ========================================================= -->
    <?php if ($is_staff_or_teacher): ?>
        <div id="modalEditNotes" class="fixed inset-0 z-50 hidden bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
            <div class="relative w-full max-w-2xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl text-slate-100 max-h-[92vh] flex flex-col">
                
                <!-- Modal Header -->
                <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-4 shrink-0">
                    <div>
                        <h3 class="text-lg font-bold text-white flex items-center gap-2">
                            <i class="fa-solid fa-pen-to-square text-purple-400"></i>
                            <?= htmlspecialchars(__t('akademik.report_card.kelola_catatan_keputusan_rapor', 'Kelola Catatan & Keputusan Rapor')) ?>
                        </h3>
                        <p class="text-xs text-purple-400 font-semibold"><?= htmlspecialchars($student['name']) ?> (<?= htmlspecialchars($student['class_name'] ?? __t('akademik.report_card.kelas', 'Kelas')) ?>)</p>
                    </div>
                    <button type="button" onclick="document.getElementById('modalEditNotes').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
                </div>

                <!-- Modal Sub-Tabs -->
                <div class="flex items-center gap-1.5 p-1 rounded-xl bg-slate-950 border border-white/10 mb-4 shrink-0 text-xs overflow-x-auto">
                    <button id="btn_tabNotes" type="button" onclick="switchModalTab('tabNotes')" class="px-3 py-1.5 rounded-lg bg-purple-600 text-white font-bold text-xs whitespace-nowrap">
                        <?= htmlspecialchars(__t('akademik.report_card.1_catatan_bk', '1. Catatan & BK')) ?>
                    </button>
                    <button id="btn_tabDecision" type="button" onclick="switchModalTab('tabDecision')" class="px-3 py-1.5 rounded-lg bg-white/5 text-slate-400 hover:text-white font-medium text-xs whitespace-nowrap">
                        <?= htmlspecialchars(__t('akademik.report_card.2_keputusan_kenaikan', '2. Keputusan Kenaikan')) ?>
                    </button>
                    <button id="btn_tabEkskul" type="button" onclick="switchModalTab('tabEkskul')" class="px-3 py-1.5 rounded-lg bg-white/5 text-slate-400 hover:text-white font-medium text-xs whitespace-nowrap">
                        <?= htmlspecialchars(__t('akademik.report_card.3_ekskul_pkl_smk', '3. Ekskul & PKL (SMK)')) ?>
                    </button>
                    <button id="btn_tabSubjects" type="button" onclick="switchModalTab('tabSubjects')" class="px-3 py-1.5 rounded-lg bg-white/5 text-slate-400 hover:text-white font-medium text-xs whitespace-nowrap">
                        <?= htmlspecialchars(__t('akademik.report_card.4_kustomisasi_deskripsi_mapel', '4. Kustomisasi Deskripsi Mapel')) ?>
                    </button>
                </div>

                <!-- Modal Form Body -->
                <form method="POST" action="<?= htmlspecialchars($report_self_url) ?>" class="flex-1 overflow-y-auto space-y-4 pr-1 text-xs">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_report_notes">
                    <input type="hidden" name="student_id" value="<?= $target_student_id ?>">
                    <input type="hidden" name="academic_year" value="<?= htmlspecialchars($academic_year) ?>">
                    <input type="hidden" name="semester" value="<?= htmlspecialchars($current_semester) ?>">

                    <!-- TAB 1: CATATAN WALI KELAS & REKOMENDASI -->
                    <div id="content_tabNotes" class="space-y-4">
                        <div>
                            <div class="flex items-center justify-between mb-1.5 flex-wrap gap-1">
                                <label class="block text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('akademik.report_card.catatan_perkembangan_karakter_motivasi', 'Catatan Perkembangan Karakter & Motivasi Wali Kelas:')) ?></label>
                                <?php if ($scope['can_edit_notes']): ?>
                                    <button type="button" onclick="autoGenerateHomeroomNotes()"
                                            class="inline-flex items-center gap-1 text-[11px] font-bold text-amber-400 hover:text-amber-300 bg-amber-500/10 hover:bg-amber-500/20 px-2.5 py-1 rounded-lg border border-amber-500/30 transition cursor-pointer"
                                            title="<?= htmlspecialchars(__t('akademik.report_card.generate_catatan_otomatis_berdasarkan', 'Generate catatan otomatis berdasarkan prestasi BK, poin kedisiplinan, dan nilai rata-rata'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-wand-magic-sparkles"></i> <?= htmlspecialchars(__t('akademik.report_card.tarik_rekomendasi_cerdas_bk_nilai', 'Tarik Rekomendasi Cerdas (BK & Nilai)')) ?>
                                    </button>
                                <?php endif; ?>
                            </div>
                            <textarea id="homeroomNotesInput" name="homeroom_notes" rows="5" <?= $scope['can_edit_notes'] ? 'required' : 'disabled' ?> class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-purple-500 focus:outline-none transition leading-relaxed disabled:opacity-50"><?= htmlspecialchars($report_notes['homeroom_notes'] ?? '') ?></textarea>
                            <span class="text-[10px] text-slate-400 block mt-1"><?= $scope['can_edit_notes'] ? __t('akademik.report_card.dapat_disunting_bebas_sebelum_disimpan_ke', 'Dapat disunting bebas sebelum disimpan ke e-rapor resmi.') : __t('akademik.report_card.hanya_wali_kelas_yang_dapat_mengubah', 'Hanya wali kelas yang dapat mengubah catatan ini.') ?></span>
                        </div>
                    </div>

                    <!-- TAB 2: KEPUTUSAN KENAIKAN KELAS / KELULUSAN -->
                    <div id="content_tabDecision" class="hidden space-y-4">
                        <div class="p-3 rounded-xl border border-blue-500/30 bg-blue-500/10 text-slate-300">
                            <span class="font-bold text-white block mb-0.5"><i class="fa-solid fa-circle-info text-blue-400 mr-1"></i> <?= htmlspecialchars(__t('akademik.report_card.penentuan_status_kenaikan_kelulusan', 'Penentuan Status Kenaikan / Kelulusan')) ?></span>
                            <p class="text-[11px] leading-relaxed"><?= htmlspecialchars(__t('akademik.report_card.pada_semester_genap_akhir_tahun_pelajaran', 'Pada Semester Genap / Akhir Tahun Pelajaran, hasil keputusan ini akan dicetak resmi pada kotak keputusan e-rapor.')) ?></p>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('akademik.report_card.status_keputusan', 'Status Keputusan:')) ?></label>
                            <select name="decision_status" <?= $scope['can_edit_notes'] ? '' : 'disabled' ?> class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-purple-500 focus:outline-none transition disabled:opacity-50">
                                <option value="belum_ditetapkan" <?= ($decision_status === 'belum_ditetapkan') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.report_card.belum_ditetapkan', 'Belum Ditetapkan')) ?></option>
                                <option value="naik_kelas" <?= ($decision_status === 'naik_kelas') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.report_card.naik_ke_kelas_semester_genap', 'Naik ke Kelas (Semester Genap)')) ?></option>
                                <option value="tinggal_kelas" <?= ($decision_status === 'tinggal_kelas') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.report_card.tinggal_di_kelas_2', 'Tinggal di Kelas')) ?></option>
                                <option value="lulus" <?= ($decision_status === 'lulus') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.report_card.lulus_tingkat_akhir', 'Lulus (Tingkat Akhir)')) ?></option>
                                <option value="tidak_lulus" <?= ($decision_status === 'tidak_lulus') ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.common.tidak_lulus', 'Tidak Lulus')) ?></option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('akademik.report_card.target_rombel_kelas_selanjutnya', 'Target Rombel / Kelas Selanjutnya:')) ?></label>
                            <input type="text" name="target_next_class" value="<?= htmlspecialchars($target_next_class) ?>" placeholder="<?= htmlspecialchars(__t('akademik.report_card.contoh_xi_mipa_1_xii_rpl_2_atau_kelas_8b', 'Contoh: XI MIPA 1, XII RPL 2, atau Kelas 8B'), ENT_QUOTES, 'UTF-8') ?>" <?= $scope['can_edit_notes'] ? '' : 'disabled' ?>
                                   class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-purple-500 focus:outline-none transition disabled:opacity-50">
                            <span class="text-[10px] text-slate-400 block mt-1"><?= htmlspecialchars(__t('akademik.report_card.isi_dengan_nama_rombel_atau_tingkat_kelas', 'Isi dengan nama rombel atau tingkat kelas kenaikan siswa.')) ?></span>
                        </div>
                    </div>

                    <!-- TAB 3: EKSTRAKURIKULER & PKL / MAGANG (SMK) -->
                    <div id="content_tabEkskul" class="hidden space-y-4">
                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('akademik.report_card.kegiatan_ekstrakurikuler_predikat', 'Kegiatan Ekstrakurikuler & Predikat:')) ?></label>
                            <textarea name="extracurricular" rows="3" <?= $scope['can_edit_notes'] ? '' : 'disabled' ?> class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-purple-500 focus:outline-none transition leading-relaxed disabled:opacity-50"><?= htmlspecialchars($report_notes['extracurricular'] ?? '') ?></textarea>
                            <span class="text-[10px] text-slate-400 block mt-1"><?= htmlspecialchars(__t('akademik.report_card.contoh_ekskul', 'Contoh: 1. Pramuka (A - Sangat Aktif) \n 2. Paskibra (B - Baik)')) ?></span>
                        </div>

                        <div class="pt-3 border-t border-white/10">
                            <h4 class="font-bold text-white mb-2 flex items-center gap-1.5">
                                <i class="fa-solid fa-briefcase text-emerald-400"></i>
                                <?= htmlspecialchars(__t('akademik.report_card.praktik_kerja_lapangan_pkl_magang', 'Praktik Kerja Lapangan (PKL) / Magang Industri (Opsional SMK)')) ?>
                            </h4>
                            
                            <?php 
                            $pkl_0 = $pkl_entries[0] ?? [];
                            ?>
                            <div class="space-y-3 rounded-2xl border border-white/10 bg-slate-950/60 p-3.5">
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.report_card.mitra_dudi_perusahaan', 'Mitra DUDI / Perusahaan')) ?></label>
                                        <input type="text" name="pkl_mitra[]" value="<?= htmlspecialchars($pkl_0['mitra'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('akademik.report_card.pt_telkom_indonesia', 'PT Telkom Indonesia'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white">
                                    </div>
                                    <div>
                                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.report_card.lokasi_pkl', 'Lokasi PKL')) ?></label>
                                        <input type="text" name="pkl_lokasi[]" value="<?= htmlspecialchars($pkl_0['lokasi'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('akademik.report_card.jakarta_pusat', 'Jakarta Pusat'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white">
                                    </div>
                                </div>
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.report_card.durasi_pelaksanaan', 'Durasi Pelaksanaan')) ?></label>
                                        <input type="text" name="pkl_durasi[]" value="<?= htmlspecialchars($pkl_0['durasi'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('akademik.report_card.6_bulan', '6 Bulan'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white">
                                    </div>
                                    <div>
                                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.report_card.nilai_akhir_pkl', 'Nilai Akhir PKL')) ?></label>
                                        <input type="text" name="pkl_nilai[]" value="<?= htmlspecialchars($pkl_0['nilai'] ?? '') ?>" placeholder="88.5" class="w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white">
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('akademik.report_card.keterangan_kompetensi', 'Keterangan / Kompetensi')) ?></label>
                                    <input type="text" name="pkl_keterangan[]" value="<?= htmlspecialchars($pkl_0['keterangan'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('akademik.report_card.sangat_kompeten_dalam_konfigurasi', 'Sangat kompeten dalam konfigurasi jaringan LAN & fiber optic'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white">
                                </div>
                            </div>
                        </div>

                        <div class="pt-3 border-t border-white/10">
                            <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('akademik.report_card.uji_kompetensi_keahlian_ukk_smk', 'Uji Kompetensi Keahlian (UKK) - SMK:')) ?></label>
                            <textarea name="ukk_vocational" rows="3" <?= $scope['can_edit_notes'] ? '' : 'disabled' ?> class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-purple-500 focus:outline-none transition leading-relaxed disabled:opacity-50" placeholder="<?= htmlspecialchars(__t('akademik.report_card.contoh_kompetensi_keahlian_rekayasa', 'Contoh: Kompetensi Keahlian Rekayasa Perangkat Lunak - Predikat Kompeten.'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($report_notes['ukk_vocational'] ?? '') ?></textarea>
                            <span class="text-[10px] text-slate-400 block mt-1"><?= htmlspecialchars(__t('akademik.report_card.kosongkan_bila_sekolah_tidak_menerapkan', 'Kosongkan bila sekolah tidak menerapkan UKK vokasional.')) ?></span>
                        </div>
                    </div>

                    <!-- TAB 4: KUSTOMISASI DESKRIPSI MAPEL -->
                    <div id="content_tabSubjects" class="hidden space-y-4">
                        <div class="p-3 rounded-xl border border-purple-500/30 bg-purple-500/10 text-slate-300">
                            <span class="font-bold text-white block mb-0.5"><i class="fa-solid fa-wand-magic-sparkles text-purple-400 mr-1"></i> <?= htmlspecialchars(__t('akademik.report_card.penyesuaian_narasi_capaian_pembelajaran', 'Penyesuaian Narasi Capaian Pembelajaran')) ?></span>
                            <p class="text-[11px] leading-relaxed"><?= htmlspecialchars(__t('akademik.report_card.secara_default_narasi_dihasilkan_otomatis', 'Secara default, narasi dihasilkan otomatis mencakup')) ?> <strong><?= htmlspecialchars(__t('akademik.report_card.capaian_tertinggi', 'Capaian Tertinggi')) ?></strong> <?= htmlspecialchars(__t('akademik.report_card.dan', 'dan')) ?> <strong><?= htmlspecialchars(__t('akademik.report_card.perlu_peningkatan', 'Perlu Peningkatan')) ?></strong><?= htmlspecialchars(__t('akademik.report_card.anda_dapat_menuliskan_narasi_spesifik_di', '. Anda dapat menuliskan narasi spesifik di bawah ini bila diperlukan.')) ?></p>
                        </div>

                        <div class="space-y-3">
                            <?php foreach ($report_grades as $rg_item):
                                $s_name = $rg_item['subject'];
                                $s_raw = $rg_item['raw_custom'];
                                $desc_allowed = $can_administer_students || $scope['is_homeroom'] || reportTeachesInClass($pdo, $user_id, (int)($student['class_id'] ?? 0), $s_name);
                            ?>
                                <div class="rounded-xl border border-white/10 bg-slate-950/60 p-3">
                                    <div class="flex items-center justify-between mb-1.5">
                                        <span class="font-bold text-white"><?= htmlspecialchars($s_name) ?></span>
                                        <span class="text-[10px] text-slate-400 font-mono"><?= htmlspecialchars(__t('akademik.report_card.nilai', 'Nilai:')) ?> <?= $rg_item['na'] !== null ? number_format((float)$rg_item['na'], 1) : '-' ?></span>
                                    </div>
                                    <textarea name="subj_desc[<?= htmlspecialchars($s_name) ?>]" rows="2" placeholder="<?= htmlspecialchars(__t('akademik.report_card.kosongkan_untuk_menggunakan_narasi', 'Kosongkan untuk menggunakan narasi otomatis...'), ENT_QUOTES, 'UTF-8') ?>" <?= $desc_allowed ? '' : 'disabled' ?>
                                              class="w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-purple-500 focus:outline-none disabled:opacity-50"><?= htmlspecialchars($s_raw) ?></textarea>
                                    <?php if (!$desc_allowed): ?>
                                        <span class="text-[10px] text-slate-500 block mt-1"><?= htmlspecialchars(__t('akademik.report_card.anda_tidak_mengajar_mapel_ini_deskripsi', 'Anda tidak mengajar mapel ini; deskripsi tidak dapat diubah.')) ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Modal Submit Bar -->
                    <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10 shrink-0">
                        <button type="button" onclick="document.getElementById('modalEditNotes').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition">
                            <?= htmlspecialchars(__t('cancel', 'Batal')) ?>
                        </button>
                        <button type="submit" class="inline-flex items-center gap-1.5 rounded-xl bg-purple-600 hover:bg-purple-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-purple-600/25 transition cursor-pointer">
                            <i class="fa-solid fa-floppy-disk"></i> <?= $scope['can_edit_notes'] ? __t('akademik.report_card.simpan_catatan_keputusan', 'Simpan Catatan & Keputusan') : __t('akademik.report_card.simpan_deskripsi_mapel', 'Simpan Deskripsi Mapel') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        function switchReportTab(tabName) {
            const panes = ['paneReport', 'paneCover', 'paneBiodata'];
            const buttons = ['btnTabReport', 'btnTabCover', 'btnTabBiodata'];
            
            panes.forEach(p => {
                const el = document.getElementById(p);
                if (el) {
                    if (p === tabName) {
                        el.classList.remove('hidden');
                        el.classList.add('active-tab');
                    } else {
                        el.classList.add('hidden');
                        el.classList.remove('active-tab');
                    }
                }
            });

            buttons.forEach(b => {
                const btn = document.getElementById(b);
                if (btn) {
                    const match = b.toLowerCase().replace('btntab', '') === tabName.toLowerCase().replace('pane', '');
                    if (match) {
                        btn.className = "inline-flex items-center gap-1.5 rounded-xl border border-blue-500/40 bg-blue-500/20 px-3.5 py-1.5 text-xs font-bold text-blue-300 transition";
                    } else {
                        btn.className = "inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-1.5 text-xs font-semibold text-slate-300 transition";
                    }
                }
            });
        }

        function switchModalTab(tabId) {
            const tabs = ['tabNotes', 'tabDecision', 'tabEkskul', 'tabSubjects'];
            tabs.forEach(t => {
                const content = document.getElementById('content_' + t);
                const btn = document.getElementById('btn_' + t);
                if (content && btn) {
                    if (t === tabId) {
                        content.classList.remove('hidden');
                        btn.className = "px-3 py-1.5 rounded-lg bg-purple-600 text-white font-bold text-xs whitespace-nowrap";
                    } else {
                        content.classList.add('hidden');
                        btn.className = "px-3 py-1.5 rounded-lg bg-white/5 text-slate-400 hover:text-white font-medium text-xs whitespace-nowrap";
                    }
                }
            });
        }

        function printActiveSheet() {
            document.body.classList.remove('print-bundle-all');
            document.body.classList.add('print-active-only');
            window.print();
        }

        function printBundleComplete() {
            document.body.classList.remove('print-active-only');
            document.body.classList.add('print-bundle-all');
            window.print();
        }

        function autoGenerateHomeroomNotes() {
            const stuName = <?= json_encode($student['name'] ?? 'Ananda') ?>;
            const avgScore = <?= (float)($average_score ?? 0) ?>;
            const hasAvg = <?= $counted_subjects > 0 ? 'true' : 'false' ?>;
            const attRate = <?= (float)($att_pct ?? 0) ?>;
            const bkPoints = <?= (int)$bk_violation_points ?>;
            const achCount = <?= count($bk_achievements) + count($ekskul_achievements) ?>;

            let text = `Ananda ${stuName} `;
            if (!hasAvg) {
                text += `${<?= json_encode(__t('akademik.report_card.menunjukkan_perkembangan_belajar_yang', 'menunjukkan perkembangan belajar yang positif pada semester ini.')) ?>} `;
            } else if (avgScore >= 85) {
                text += `menunjukkan capaian akademik yang sangat unggul dengan rata-rata nilai ${avgScore}. `;
            } else if (avgScore >= 75) {
                text += `${<?= json_encode(__t('akademik.report_card.menunjukkan_konsistensi_belajar_yang_baik', 'menunjukkan konsistensi belajar yang baik dan tuntas mencapai seluruh target kompetensi (rata-rata')) ?>} ${avgScore}). `;
            } else {
                text += `${<?= json_encode(__t('akademik.report_card.telah_berusaha_dengan_baik_di_semester', 'telah berusaha dengan baik di semester ini (rata-rata')) ?>} ${avgScore}${<?= json_encode(__t('akademik.report_card.namun_memerlukan_bimbingan_lebih_pada', ') namun memerlukan bimbingan lebih pada pemahaman konsep mandiri.')) ?>} `;
            }

            if (achCount > 0) {
                text += `${<?= json_encode(__t('akademik.report_card.aktif_berprestasi_dan_mengharumkan_nama', 'Aktif berprestasi dan mengharumkan nama sekolah dalam kegiatan ekstrakurikuler/kejuaraan.')) ?>} `;
            }

            if (bkPoints === 0 && attRate >= 95) {
                text += `${<?= json_encode(__t('akademik.report_card.memiliki_rekam_kedisiplinan_sempurna', 'Memiliki rekam kedisiplinan sempurna (tanpa catatan pelanggaran) serta tingkat kehadiran prima (')) ?>}${attRate}%). `;
            } else if (bkPoints > 0) {
                text += `${<?= json_encode(__t('akademik.report_card.diharapkan_lebih_memperhatikan_tata', 'Diharapkan lebih memperhatikan tata tertib sekolah dan meningkatkan kedisiplinan waktu.')) ?>} `;
            }

            text += `${<?= json_encode(__t('akademik.report_card.pertahankan_semangat_belajar_budi_pekerti', 'Pertahankan semangat belajar, budi pekerti yang luhur, dan terus kembangkan potensi terbaik di semester berikutnya.')) ?>}`;

            const noteInput = document.getElementById('homeroomNotesInput');
            if (noteInput) {
                noteInput.value = text;
                noteInput.focus();
            }
        }
        </script>
    <?php endif; ?>

</body>
</html>
