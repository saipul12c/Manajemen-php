<?php
require_once __DIR__ . "/../config/database.php";
if (function_exists('initSecureSession')) {
    initSecureSession();
} else {
    session_start();
}

// -07 fix: Handle Logout via POST with CSRF validation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'logout') {
    if (validateCsrfToken()) {
        session_unset();
        session_destroy();
        header("Location: ../index.php");
        exit;
    }
}

// Verifikasi Wajib Login
requireLogin();

// Handle konfirmasi baca pengumuman darurat dari pop-up modal (Fase 1 & Fase 2)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'ack_announcement') {
    if (validateCsrfToken()) {
        $ack_id = (int) ($_POST['announcement_id'] ?? 0);
        $curr_uid = (int) $_SESSION['user_id'];
        if ($ack_id > 0) {
            $stmt_ack = $pdo->prepare("INSERT IGNORE INTO announcement_reads (announcement_id, user_id) VALUES (?, ?)");
            $stmt_ack->execute([$ack_id, $curr_uid]);
            logActivity($pdo, 'ack_announcement', "Konfirmasi baca pengumuman darurat ID: $ack_id");
            header("Location: index.php?msg=ack_success");
            exit;
        }
    }
}

// Handle Sakelar Cepat dari Master Control Cockpit (Khusus Administrator)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'administrator' && validateCsrfToken()) {
        if ($_POST['action'] === 'admin_quick_toggle_ai') {
            $curr_ai = (getSchoolSettings($pdo)['livechat_ai_enabled'] ?? '1') === '1' ? '0' : '1';
            updateSchoolSetting($pdo, 'livechat_ai_enabled', $curr_ai);
            logActivity($pdo, 'TOGGLE_AI', 'Mengubah status Sentinel AI menjadi ' . ($curr_ai === '1' ? 'Aktif' : 'Nonaktif'));
            header("Location: index.php?msg=" . ($curr_ai === '1' ? 'ai_enabled' : 'ai_disabled'));
            exit;
        } elseif ($_POST['action'] === 'admin_quick_toggle_ppdb') {
            $curr_ppdb = (getSchoolSettings($pdo)['ppdb_status'] ?? 'buka') === 'buka' ? 'tutup' : 'buka';
            updateSchoolSetting($pdo, 'ppdb_status', $curr_ppdb);
            logActivity($pdo, 'TOGGLE_PPDB', 'Mengubah status pendaftaran PPDB menjadi ' . strtoupper($curr_ppdb));
            header("Location: index.php?msg=" . ($curr_ppdb === 'buka' ? 'ppdb_opened' : 'ppdb_closed'));
            exit;
        }
    }
}

$page_title = __t('dash.home.page_title', 'Dashboard');
require_once __DIR__ . "/includes/header.php";

// -------------------------------------------------------------
// PENGAMBILAN DATA DINAMIS BERDASARKAN ROLE & KELAS (Fase 1)
// -------------------------------------------------------------
$class_filter_sql = "";
$class_params = [];
if ($user_role === 'siswa') {
    $stmt_class = $pdo->prepare("SELECT class_id FROM users WHERE id = ?");
    $stmt_class->execute([$user_id]);
    $std_class = $stmt_class->fetchColumn();
    if ($std_class) {
        $class_filter_sql = " AND (a.class_id IS NULL OR a.class_id = ?)";
        $class_params[] = (int) $std_class;
    } else {
        $class_filter_sql = " AND a.class_id IS NULL";
    }
} elseif ($user_role === 'orang_tua') {
    $stmt_pck = $pdo->prepare("
        SELECT DISTINCT u.class_id 
        FROM parent_students ps 
        JOIN users u ON ps.student_id = u.id 
        WHERE ps.parent_id = ? AND u.class_id IS NOT NULL
    ");
    $stmt_pck->execute([$user_id]);
    $p_classes = $stmt_pck->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($p_classes)) {
        $in_cl = implode(',', array_fill(0, count($p_classes), '?'));
        $class_filter_sql = " AND (a.class_id IS NULL OR a.class_id IN ($in_cl))";
        foreach ($p_classes as $pcl) { $class_params[] = (int) $pcl; }
    } else {
        $class_filter_sql = " AND a.class_id IS NULL";
    }
}

// 1. Pengumuman Terkait
$stmt_ann = $pdo->prepare("
    SELECT a.*, u.name as author_name 
    FROM announcements a 
    JOIN users u ON a.author_id = u.id 
    WHERE a.status = 'published'
      AND (a.expires_at IS NULL OR a.expires_at > NOW())
      AND a.target_role IN ('semua', ?) 
      $class_filter_sql
    ORDER BY a.is_pinned DESC, a.id DESC LIMIT 5
");
$stmt_ann->execute(array_merge([$user_role], $class_params));
$latest_announcements = $stmt_ann->fetchAll();

// Ambil pengumuman darurat/penting yang di-pin untuk alert banner
$stmt_urgent = $pdo->prepare("
    SELECT a.*, u.name as author_name 
    FROM announcements a 
    JOIN users u ON a.author_id = u.id 
    WHERE a.status = 'published'
      AND (a.expires_at IS NULL OR a.expires_at > NOW())
      AND a.target_role IN ('semua', ?) 
      AND (a.category IN ('darurat', 'penting') OR a.is_pinned = 1)
      $class_filter_sql
    ORDER BY FIELD(a.category, 'darurat', 'penting') ASC, a.id DESC LIMIT 3
");
$stmt_urgent->execute(array_merge([$user_role], $class_params));
$urgent_announcements = $stmt_urgent->fetchAll();

// Cek Pengumuman Darurat yang BELUM dibaca untuk Auto Pop-up Modal saat login (Fase 2)
$unread_emergency_announcement = null;
$stmt_em = $pdo->prepare("
    SELECT a.*, u.name as author_name 
    FROM announcements a
    JOIN users u ON a.author_id = u.id
    LEFT JOIN announcement_reads ar ON ar.announcement_id = a.id AND ar.user_id = ?
    WHERE a.status = 'published'
      AND (a.expires_at IS NULL OR a.expires_at > NOW())
      AND a.target_role IN ('semua', ?)
      AND a.category IN ('darurat', 'penting')
      AND ar.id IS NULL
      $class_filter_sql
    ORDER BY FIELD(a.category, 'darurat', 'penting') ASC, a.id DESC LIMIT 1
");
$stmt_em->execute(array_merge([$user_id, $user_role], $class_params));
$unread_emergency_announcement = $stmt_em->fetch();

// 2. Data Khusus Admin
$total_users = 0;
$role_counts = [];
$total_requests_pending = 0;
$total_assignments = 0;
$total_exams = 0;

$cockpit_settings = [];
$cockpit_ai_enabled = true;
$cockpit_ppdb_status = 'buka';
$cockpit_ppdb_quota = 150;
$cockpit_ppdb_registered = 0;
$cockpit_ppdb_remaining = 150;
$cockpit_active_apis = 0;
$cockpit_db_version = 'MySQL';
$cockpit_today_audit = 0;

if ($user_role === 'administrator') {
    try {
        $total_users = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        
        $stmt_r = $pdo->query("SELECT role, COUNT(*) as c FROM users GROUP BY role");
        while ($row = $stmt_r->fetch()) {
            $role_counts[$row['role']] = (int) $row['c'];
        }

        $total_requests_pending = (int) $pdo->query("SELECT COUNT(*) FROM service_requests WHERE status = 'menunggu'")->fetchColumn();
        $total_assignments = (int) $pdo->query("SELECT COUNT(*) FROM assignments")->fetchColumn();
        $total_exams = (int) $pdo->query("SELECT COUNT(*) FROM exams")->fetchColumn();

        // Data Cockpit Master Admin
        $cockpit_settings = getSchoolSettings($pdo);
        $cockpit_ai_enabled = ($cockpit_settings['livechat_ai_enabled'] ?? '1') === '1';
        $cockpit_ppdb_status = $cockpit_settings['ppdb_status'] ?? 'buka';
        $cockpit_ppdb_quota = (int)($cockpit_settings['ppdb_quota'] ?? 150);

        try {
            $cockpit_ppdb_registered = (int)$pdo->query("SELECT COUNT(*) FROM ppdb_registrations")->fetchColumn();
        } catch (Exception $e) {}
        $cockpit_ppdb_remaining = max(0, $cockpit_ppdb_quota - $cockpit_ppdb_registered);

        try {
            $cockpit_active_apis = (int)$pdo->query("SELECT COUNT(*) FROM external_apis WHERE is_active = 1")->fetchColumn();
        } catch (Exception $e) {}

        try {
            $cockpit_db_version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (Exception $e) {}

        try {
            $cockpit_today_audit = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE DATE(created_at) = CURRENT_DATE()")->fetchColumn();
        } catch (Exception $e) {}
    } catch (PDOException $e) {}
}

// 3. Data Khusus Staf
$pending_requests = [];
$staf_recent_processed_requests = [];
$staf_pending_ppdb = [];
$staf_recent_mail = [];
$staf_active_loans = [];
$staf_active_visitors_cnt = 0;
$staf_total_visitors_today = 0;
$staf_active_loans_cnt = 0;
$staf_unread_contacts_cnt = 0;

if ($user_role === 'staf') {
    // 1. Permohonan surat menunggu
    try {
        $stmt_staf_req = $pdo->query("
            SELECT r.*, u.name as applicant_name, u.role as applicant_role 
            FROM service_requests r 
            JOIN users u ON r.user_id = u.id 
            WHERE r.status = 'menunggu' 
            ORDER BY r.id DESC LIMIT 8
        ");
        $pending_requests = $stmt_staf_req->fetchAll();
    } catch (Exception $e) {}

    // Permohonan surat yang baru selesai diproses (riwayat cepat)
    try {
        $staf_recent_processed_requests = $pdo->query("
            SELECT r.*, u.name as applicant_name, u.role as applicant_role 
            FROM service_requests r 
            JOIN users u ON r.user_id = u.id 
            WHERE r.status = 'selesai' 
            ORDER BY r.id DESC LIMIT 3
        ")->fetchAll();
    } catch (Exception $e) {}

    // 2. Pendaftar PPDB menunggu verifikasi
    try {
        $staf_pending_ppdb = $pdo->query("
            SELECT id, registration_no, full_name, track_type, previous_school, created_at, status 
            FROM ppdb_registrations 
            WHERE status = 'menunggu_verifikasi' 
            ORDER BY id DESC LIMIT 6
        ")->fetchAll();
    } catch (Exception $e) {}

    // 3. Agenda surat masuk & keluar terbaru
    try {
        $staf_recent_mail = $pdo->query("
            SELECT id, mail_type, agenda_no, reference_no, sender_or_recipient, subject, mail_date, disposition_instruction, disposition_target 
            FROM mail_archives 
            ORDER BY id DESC LIMIT 6
        ")->fetchAll();
    } catch (Exception $e) {}

    // 4. Peminjaman sarpras aktif
    try {
        $staf_active_loans = $pdo->query("
            SELECT l.*, i.item_name, i.item_code, i.room_location 
            FROM inventory_loans l
            JOIN inventory_items i ON l.item_id = i.id
            WHERE l.status = 'dipinjam'
            ORDER BY l.loan_date DESC LIMIT 5
        ")->fetchAll();
        $staf_active_loans_cnt = (int)$pdo->query("SELECT COUNT(*) FROM inventory_loans WHERE status = 'dipinjam'")->fetchColumn();
    } catch (Exception $e) {}

    // 5. Buku tamu kedinasan hari ini
    try {
        $staf_active_visitors_cnt = (int)$pdo->query("SELECT COUNT(*) FROM school_visitors WHERE visit_date = CURDATE() AND status = 'aktif'")->fetchColumn();
        $staf_total_visitors_today = (int)$pdo->query("SELECT COUNT(*) FROM school_visitors WHERE visit_date = CURDATE()")->fetchColumn();
    } catch (Exception $e) {}

    // 6. Pesan kontak tamu belum dibaca
    try {
        $staf_unread_contacts_cnt = (int)$pdo->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'baru'")->fetchColumn();
    } catch (Exception $e) {}

    // 7. Pengajuan Cuti Menunggu Verifikasi
    $staf_pending_leaves_cnt = 0;
    $staf_pending_leaves_list = [];
    try {
        $staf_pending_leaves_cnt = (int)$pdo->query("SELECT COUNT(*) FROM staff_leaves WHERE status = 'menunggu'")->fetchColumn();
        $staf_pending_leaves_list = $pdo->query("
            SELECT l.*, u.name as employee_name, u.role as employee_role 
            FROM staff_leaves l
            JOIN users u ON l.user_id = u.id
            WHERE l.status = 'menunggu'
            ORDER BY l.id DESC LIMIT 5
        ")->fetchAll();
    } catch (Exception $e) {}

    // 8. Tiket Kerusakan Fasilitas Sekolah
    $staf_open_tickets_cnt = 0;
    $staf_open_tickets_list = [];
    try {
        $staf_open_tickets_cnt = (int)$pdo->query("SELECT COUNT(*) FROM facility_maintenance_tickets WHERE status IN ('menunggu', 'diproses')")->fetchColumn();
        $staf_open_tickets_list = $pdo->query("
            SELECT t.*, u.name as reporter_name 
            FROM facility_maintenance_tickets t
            JOIN users u ON t.reporter_id = u.id
            WHERE t.status IN ('menunggu', 'diproses')
            ORDER BY t.created_at DESC LIMIT 5
        ")->fetchAll();
    } catch (Exception $e) {}

    // 9. Stok ATK Menipis / Kritis
    $staf_low_stock_atk_cnt = 0;
    $staf_low_stock_atk_list = [];
    try {
        $staf_low_stock_atk_cnt = (int)$pdo->query("SELECT COUNT(*) FROM inventory_consumables WHERE current_stock <= min_stock")->fetchColumn();
        $staf_low_stock_atk_list = $pdo->query("
            SELECT * FROM inventory_consumables 
            WHERE current_stock <= min_stock 
            ORDER BY current_stock ASC LIMIT 5
        ")->fetchAll();
    } catch (Exception $e) {}
}

// 4. Data Khusus Guru
$my_assignments = [];
$my_exams = [];
if ($user_role === 'guru') {
    $stmt_guru_as = $pdo->prepare("SELECT * FROM assignments WHERE teacher_id = ? ORDER BY due_date ASC LIMIT 4");
    $stmt_guru_as->execute([$user_id]);
    $my_assignments = $stmt_guru_as->fetchAll();

    $stmt_guru_ex = $pdo->prepare("
        SELECT e.*, 
               (SELECT COUNT(*) FROM exam_submissions WHERE exam_id = e.id) as sub_count, 
               (SELECT COUNT(*) FROM exam_questions WHERE exam_id = e.id) as q_count 
        FROM exams e 
        WHERE e.teacher_id = ? 
        ORDER BY e.id DESC LIMIT 4
    ");
    $stmt_guru_ex->execute([$user_id]);
    $my_exams = $stmt_guru_ex->fetchAll();
}

// 5. Data Khusus Siswa & Orang Tua
$active_assignments = [];
$my_submissions = [];
$active_exams = [];
$my_exam_subs = [];

if (in_array($user_role, ['siswa', 'orang_tua'], true)) {
    $stmt_active_as = $pdo->query("
        SELECT a.*, u.name as teacher_name 
        FROM assignments a 
        JOIN users u ON a.teacher_id = u.id 
        ORDER BY a.due_date ASC LIMIT 4
    ");
    $active_assignments = $stmt_active_as->fetchAll();

    // Query Asesmen & Ujian Aktif (disesuaikan dengan kelas siswa / orang tua & kecualikan ujian PPDB)
    if ($user_role === 'siswa') {
        if (!empty($std_class)) {
            $stmt_act_ex = $pdo->prepare("
                SELECT e.*, u.name as teacher_name, 
                       (SELECT COUNT(*) FROM exam_questions WHERE exam_id = e.id) as q_count 
                FROM exams e 
                JOIN users u ON e.teacher_id = u.id 
                WHERE e.status = 'aktif' 
                  AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
                  AND (e.class_id IS NULL OR e.class_id = 0 OR e.class_id = ?)
                ORDER BY e.id DESC LIMIT 4
            ");
            $stmt_act_ex->execute([(int)$std_class]);
        } else {
            $stmt_act_ex = $pdo->prepare("
                SELECT e.*, u.name as teacher_name, 
                       (SELECT COUNT(*) FROM exam_questions WHERE exam_id = e.id) as q_count 
                FROM exams e 
                JOIN users u ON e.teacher_id = u.id 
                WHERE e.status = 'aktif' 
                  AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
                  AND (e.class_id IS NULL OR e.class_id = 0)
                ORDER BY e.id DESC LIMIT 4
            ");
            $stmt_act_ex->execute();
        }
    } elseif ($user_role === 'orang_tua' && !empty($p_classes)) {
        $in_pcl = implode(',', array_fill(0, count($p_classes), '?'));
        $stmt_act_ex = $pdo->prepare("
            SELECT e.*, u.name as teacher_name, 
                   (SELECT COUNT(*) FROM exam_questions WHERE exam_id = e.id) as q_count 
            FROM exams e 
            JOIN users u ON e.teacher_id = u.id 
            WHERE e.status = 'aktif' 
              AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
              AND (e.class_id IS NULL OR e.class_id = 0 OR e.class_id IN ($in_pcl))
            ORDER BY e.id DESC LIMIT 4
        ");
        $stmt_act_ex->execute($p_classes);
    } else {
        $stmt_act_ex = $pdo->query("
            SELECT e.*, u.name as teacher_name, 
                   (SELECT COUNT(*) FROM exam_questions WHERE exam_id = e.id) as q_count 
            FROM exams e 
            JOIN users u ON e.teacher_id = u.id 
            WHERE e.status = 'aktif' 
              AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
            ORDER BY e.id DESC LIMIT 4
        ");
    }
    $active_exams = $stmt_act_ex->fetchAll();

    if ($user_role === 'siswa') {
        $stmt_sub = $pdo->prepare("SELECT assignment_id, status FROM assignment_submissions WHERE student_id = ?");
        $stmt_sub->execute([$user_id]);
        while ($r = $stmt_sub->fetch()) {
            $my_submissions[$r['assignment_id']] = $r['status'];
        }

        $stmt_ex_s = $pdo->prepare("SELECT exam_id, score, remedial_granted FROM exam_submissions WHERE student_id = ?");
        $stmt_ex_s->execute([$user_id]);
        while ($rx = $stmt_ex_s->fetch()) {
            $my_exam_subs[$rx['exam_id']] = [
                'score' => $rx['score'],
                'remedial_granted' => $rx['remedial_granted'] ?? 0
            ];
        }
    }
}

// Deteksi Data PPDB & Status Kelas untuk Siswa
$my_ppdb_reg = null;
$student_class_name = null;
if ($user_role === 'siswa') {
    try {
        $stmt_my_ppdb = $pdo->prepare("SELECT * FROM ppdb_registrations WHERE user_id = ? OR email = ? ORDER BY id DESC LIMIT 1");
        $stmt_my_ppdb->execute([$user_id, $user_email]);
        $my_ppdb_reg = $stmt_my_ppdb->fetch();

        if (!empty($std_class)) {
            $stmt_cls_name = $pdo->prepare("SELECT name FROM classes WHERE id = ?");
            $stmt_cls_name->execute([(int)$std_class]);
            $student_class_name = $stmt_cls_name->fetchColumn();
        }
    } catch (Exception $e) {}
}

// 6. Data Presensi & Kalender untuk Dashboard
$my_attendance_stats = ['hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0, 'total' => 0, 'rate' => 100];
$linked_child = null;
$child_alpa_today = false;
$child_remedial_exams = [];
$child_due_assignments = [];

if (in_array($user_role, ['siswa', 'orang_tua'], true)) {
    $att_student_id = $user_id;
    if ($user_role === 'orang_tua') {
        $parent_children = [];
        try {
            $stmt_all_kids = $pdo->prepare("
                SELECT u.id, u.name, u.nisn, u.gender, c.name as class_name, 
                       hr.name as homeroom_name, hr.phone as homeroom_phone
                FROM parent_students ps
                JOIN users u ON ps.student_id = u.id
                LEFT JOIN classes c ON u.class_id = c.id
                LEFT JOIN users hr ON c.homeroom_teacher_id = hr.id
                WHERE ps.parent_id = ?
                ORDER BY u.name ASC
            ");
            $stmt_all_kids->execute([$user_id]);
            $parent_children = $stmt_all_kids->fetchAll();
        } catch (Exception $e) {}

        $selected_child_id = isset($_GET['child_id']) ? (int)$_GET['child_id'] : 0;
        if ($selected_child_id > 0) {
            foreach ($parent_children as $pk) {
                if ((int)$pk['id'] === $selected_child_id) {
                    $linked_child = $pk;
                    break;
                }
            }
        }
        if (!$linked_child && !empty($parent_children)) {
            $linked_child = $parent_children[0];
        }

        if ($linked_child) {
            $att_student_id = (int)$linked_child['id'];
        }

        // Statistik Presensi Anak Bulan Berjalan
        $child_att_stats = ['hadir' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0, 'total' => 0, 'rate' => 100];
        try {
            $stmt_ch_att_m = $pdo->prepare("
                SELECT 
                    COUNT(CASE WHEN status = 'hadir' THEN 1 END) as hadir,
                    COUNT(CASE WHEN status = 'sakit' THEN 1 END) as sakit,
                    COUNT(CASE WHEN status = 'izin' THEN 1 END) as izin,
                    COUNT(CASE WHEN status = 'alpa' THEN 1 END) as alpa,
                    COUNT(*) as total
                FROM student_attendance
                WHERE student_id = ? AND DATE_FORMAT(date, '%Y-%m') = DATE_FORMAT(CURRENT_DATE(), '%Y-%m')
            ");
            $stmt_ch_att_m->execute([$att_student_id]);
            $ch_m_row = $stmt_ch_att_m->fetch();
            if ($ch_m_row && (int)$ch_m_row['total'] > 0) {
                $child_att_stats = [
                    'hadir' => (int)$ch_m_row['hadir'],
                    'sakit' => (int)$ch_m_row['sakit'],
                    'izin'  => (int)$ch_m_row['izin'],
                    'alpa'  => (int)$ch_m_row['alpa'],
                    'total' => (int)$ch_m_row['total'],
                    'rate'  => round(((int)$ch_m_row['hadir'] / (int)$ch_m_row['total']) * 100, 1)
                ];
            }
        } catch (Exception $e) {}

        // Cek peringatan anak untuk orang tua
        try {
            // 1. Alpa hari ini
            $stmt_alp = $pdo->prepare("SELECT COUNT(*) FROM student_attendance WHERE student_id = ? AND date = CURRENT_DATE() AND status = 'alpa'");
            $stmt_alp->execute([$att_student_id]);
            if ($stmt_alp->fetchColumn() > 0) {
                $child_alpa_today = true;
            }

            // 2. Remedial ujian
            $stmt_rem = $pdo->prepare("
                SELECT e.title, e.subject, es.score, e.passing_grade 
                FROM exam_submissions es
                JOIN exams e ON es.exam_id = e.id
                WHERE es.student_id = ? AND (es.remedial_granted = 1 OR es.score < e.passing_grade)
                LIMIT 3
            ");
            $stmt_rem->execute([$att_student_id]);
            $child_remedial_exams = $stmt_rem->fetchAll();

            // 3. Tugas mepet deadline (<= 2 hari) belum dikumpulkan
            $stmt_due = $pdo->prepare("
                SELECT a.id, a.title, a.subject, a.due_date, DATEDIFF(a.due_date, CURRENT_DATE()) as days_left
                FROM assignments a
                WHERE a.due_date >= CURRENT_DATE() AND a.due_date <= DATE_ADD(CURRENT_DATE(), INTERVAL 2 DAY)
                AND NOT EXISTS (
                    SELECT 1 FROM assignment_submissions sub WHERE sub.assignment_id = a.id AND sub.student_id = ? AND sub.status = 'selesai'
                )
                LIMIT 3
            ");
            $stmt_due->execute([$att_student_id]);
            $child_due_assignments = $stmt_due->fetchAll();

            // 4. Data Holistik 360° Anak (Fase 3: Student 360° Radar)
            $child_today_att = null;
            $child_total_unpaid = 0.0;
            $child_unpaid_count = 0;
            $child_bk_points = 0;
            $child_active_loans_count = 0;

            // Presensi hari ini
            $stmt_att_today = $pdo->prepare("SELECT status, notes FROM student_attendance WHERE student_id = ? AND date = CURRENT_DATE() LIMIT 1");
            $stmt_att_today->execute([$att_student_id]);
            $child_today_att = $stmt_att_today->fetch();

            // Tagihan belum lunas
            $stmt_child_bills = $pdo->prepare("
                SELECT b.amount,
                       COALESCE((SELECT SUM(amount_paid) FROM bill_payments WHERE bill_id = b.id AND status = 'diterima'), 0) as paid_amount
                FROM student_bills b
                WHERE b.student_id = ? AND b.status != 'lunas'
            ");
            $stmt_child_bills->execute([$att_student_id]);
            while ($bl = $stmt_child_bills->fetch()) {
                $rem = max(0, (float)$bl['amount'] - (float)$bl['paid_amount']);
                $child_total_unpaid += $rem;
                $child_unpaid_count++;
            }

            // Poin Pelanggaran BK
            $stmt_ch_bk = $pdo->prepare("SELECT COALESCE(SUM(points), 0) FROM counseling_records WHERE student_id = ? AND type = 'pelanggaran'");
            $stmt_ch_bk->execute([$att_student_id]);
            $child_bk_points = (int)$stmt_ch_bk->fetchColumn();

            // Pinjaman Buku Perpustakaan Aktif
            $stmt_ch_lib = $pdo->prepare("SELECT COUNT(*) FROM library_loans WHERE user_id = ? AND status = 'dipinjam'");
            $stmt_ch_lib->execute([$att_student_id]);
            $child_active_loans_count = (int)$stmt_ch_lib->fetchColumn();

        } catch (Exception $e) {}
    }

    try {
        $stmt_att_dash = $pdo->prepare("
            SELECT 
                COUNT(CASE WHEN status = 'hadir' THEN 1 END) as hadir,
                COUNT(CASE WHEN status = 'sakit' THEN 1 END) as sakit,
                COUNT(CASE WHEN status = 'izin' THEN 1 END) as izin,
                COUNT(CASE WHEN status = 'alpa' THEN 1 END) as alpa,
                COUNT(*) as total
            FROM student_attendance
            WHERE student_id = ?
        ");
        $stmt_att_dash->execute([$att_student_id]);
        $row_att = $stmt_att_dash->fetch();
        if ($row_att) {
            $tot = (int)$row_att['total'];
            $had = (int)$row_att['hadir'];
            $my_attendance_stats = [
                'hadir' => $had,
                'sakit' => (int)$row_att['sakit'],
                'izin'  => (int)$row_att['izin'],
                'alpa'  => (int)$row_att['alpa'],
                'total' => $tot,
                'rate'  => ($tot > 0) ? round(($had / $tot) * 100, 1) : 100
            ];
        }
    } catch (Exception $e) {}
}

// Agenda Kalender Terdekat untuk Dashboard
$dash_upcoming = [];
try {
    $stmt_up_dash = $pdo->query("
        SELECT * FROM (
            SELECT id, title, event_date as date, category, 'event' as src FROM calendar_events WHERE event_date >= CURRENT_DATE()
            UNION ALL
            SELECT id, CONCAT('[Ujian] ', subject, ' - ', title) as title, DATE(due_date) as date, 'ujian' as category, 'exam' as src FROM exams WHERE due_date >= CURRENT_TIMESTAMP
            UNION ALL
            SELECT id, CONCAT('[Tugas] ', subject, ' - ', title) as title, due_date as date, 'akademik' as category, 'assignment' as src FROM assignments WHERE due_date >= CURRENT_DATE()
        ) as combined
        ORDER BY date ASC
        LIMIT 3
    ");
    $dash_upcoming = $stmt_up_dash->fetchAll();
} catch (Exception $e) {}

// Data Tambahan Modul Baru untuk Dashboard
$days_id_map = [
    'Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu',
    'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu', 'Sunday' => 'Minggu'
];
$today_id_name = $days_id_map[date('l')] ?? 'Senin';

$dash_today_schedules = [];
try {
    if ($user_role === 'guru') {
        $stmt_tt_dash = $pdo->prepare("
            SELECT t.*, c.name as class_name 
            FROM timetables t
            JOIN classes c ON t.class_id = c.id
            WHERE t.teacher_id = ? AND t.day = ?
            ORDER BY t.start_time ASC
        ");
        $stmt_tt_dash->execute([$user_id, $today_id_name]);
        $dash_today_schedules = $stmt_tt_dash->fetchAll();
    } elseif (in_array($user_role, ['siswa', 'orang_tua'], true)) {
        $target_cl_id = null;
        if ($user_role === 'siswa') {
            $stmt_cl_s = $pdo->prepare("SELECT class_id FROM users WHERE id = ?");
            $stmt_cl_s->execute([$user_id]);
            $target_cl_id = $stmt_cl_s->fetchColumn();
        } elseif ($linked_child) {
            $target_cl_id = $linked_child['id'] ? $pdo->query("SELECT class_id FROM users WHERE id = {$linked_child['id']}")->fetchColumn() : null;
        }
        if ($target_cl_id) {
            $stmt_tt_dash = $pdo->prepare("
                SELECT t.*, u.name as teacher_name 
                FROM timetables t
                JOIN users u ON t.teacher_id = u.id
                WHERE t.class_id = ? AND t.day = ?
                ORDER BY t.start_time ASC
            ");
            $stmt_tt_dash->execute([$target_cl_id, $today_id_name]);
            $dash_today_schedules = $stmt_tt_dash->fetchAll();
        }
    }
} catch (Exception $e) {}

// Ringkasan Tagihan Keuangan Belum Lunas
$dash_unpaid_bills = [];
$dash_total_unpaid = 0;
if (in_array($user_role, ['siswa', 'orang_tua'], true) && isset($att_student_id)) {
    try {
        $stmt_ub = $pdo->prepare("SELECT * FROM student_bills WHERE student_id = ? AND status != 'lunas' ORDER BY due_date ASC LIMIT 3");
        $stmt_ub->execute([$att_student_id]);
        $dash_unpaid_bills = $stmt_ub->fetchAll();

        $stmt_ub_tot = $pdo->prepare("
            SELECT b.amount,
                   COALESCE((SELECT SUM(amount_paid) FROM bill_payments WHERE bill_id = b.id AND status = 'diterima'), 0) as paid_amount
            FROM student_bills b
            WHERE b.student_id = ? AND b.status != 'lunas'
        ");
        $stmt_ub_tot->execute([$att_student_id]);
        while ($ub_row = $stmt_ub_tot->fetch()) {
            $dash_total_unpaid += max(0, (float)$ub_row['amount'] - (float)$ub_row['paid_amount']);
        }
    } catch (Exception $e) {}
}

// Poin BK & Prestasi
$dash_counseling_points = ['reward' => 0, 'penalty' => 0];
if (in_array($user_role, ['siswa', 'orang_tua'], true) && isset($att_student_id)) {
    try {
        $stmt_cp = $pdo->prepare("
            SELECT 
                SUM(CASE WHEN type = 'prestasi' THEN points ELSE 0 END) as reward,
                SUM(CASE WHEN type = 'pelanggaran' THEN points ELSE 0 END) as penalty
            FROM counseling_records WHERE student_id = ?
        ");
        $stmt_cp->execute([$att_student_id]);
        $cp_row = $stmt_cp->fetch();
        if ($cp_row) {
            $dash_counseling_points['reward'] = (int)($cp_row['reward'] ?? 0);
            $dash_counseling_points['penalty'] = (int)($cp_row['penalty'] ?? 0);
        }
    } catch (Exception $e) {}
}

// Data Modul Perpustakaan & PPDB untuk Quick Stats
$dash_book_count = 0;
$dash_ppdb_pending = 0;
try {
    $dash_book_count = (int)$pdo->query("SELECT COUNT(*) FROM `library_books`")->fetchColumn();
    $dash_ppdb_pending = (int)$pdo->query("SELECT COUNT(*) FROM `ppdb_registrations` WHERE `status` = 'menunggu_verifikasi'")->fetchColumn();
} catch (Exception $e) {}

// Data Sistem Berita Terintegrasi untuk Dashboard
$dash_pending_news_count = 0;
$dash_my_news_stats = ['published' => 0, 'pending' => 0, 'rejected' => 0, 'draft' => 0];
$dash_latest_news = [];
try {
    if (in_array($user_role, ['administrator', 'staf'], true)) {
        $dash_pending_news_count = (int)$pdo->query("SELECT COUNT(*) FROM `news` WHERE `status` = 'pending'")->fetchColumn();
    }
    if ($user_role === 'guru') {
        $stmt_mn = $pdo->prepare("
            SELECT 
                COUNT(CASE WHEN status = 'published' THEN 1 END) as pub,
                COUNT(CASE WHEN status = 'pending' THEN 1 END) as pnd,
                COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rej,
                COUNT(CASE WHEN status = 'draft' THEN 1 END) as drf
            FROM news WHERE author_id = ?
        ");
        $stmt_mn->execute([$user_id]);
        $mn_row = $stmt_mn->fetch();
        if ($mn_row) {
            $dash_my_news_stats = [
                'published' => (int)$mn_row['pub'],
                'pending'   => (int)$mn_row['pnd'],
                'rejected'  => (int)$mn_row['rej'],
                'draft'     => (int)$mn_row['drf']
            ];
        }
    }
    $dash_latest_news = $pdo->query("
        SELECT n.id, n.title, n.slug, n.category, n.thumbnail, n.created_at, n.views, u.name as author_name, u.role as author_role
        FROM news n
        JOIN users u ON n.author_id = u.id
        WHERE n.status = 'published'
        ORDER BY n.published_at DESC LIMIT 4
    ")->fetchAll();
} catch (Exception $e) {}

// Data Guru Tambahan untuk Beranda
$teacher_att_today = null;
$teacher_journals_today = 0;
$teacher_pending_submissions = 0;
if ($user_role === 'guru') {
    try {
        $stmt_ta_now = $pdo->prepare("SELECT * FROM teacher_attendance WHERE teacher_id = ? AND date = CURRENT_DATE() LIMIT 1");
        $stmt_ta_now->execute([$user_id]);
        $teacher_att_today = $stmt_ta_now->fetch();

        $stmt_tj_now = $pdo->prepare("SELECT COUNT(*) FROM teaching_journals WHERE teacher_id = ? AND date = CURRENT_DATE()");
        $stmt_tj_now->execute([$user_id]);
        $teacher_journals_today = (int)$stmt_tj_now->fetchColumn();

        $stmt_t_sub = $pdo->prepare("
            SELECT COUNT(*) 
            FROM assignment_submissions sub
            JOIN assignments a ON sub.assignment_id = a.id
            WHERE a.teacher_id = ? AND sub.status = 'selesai' AND sub.score IS NULL
        ");
        $stmt_t_sub->execute([$user_id]);
        $teacher_pending_submissions = (int)$stmt_t_sub->fetchColumn();
    } catch (Exception $e) {}
}

// Deteksi Integrasi API Cuaca Eksternal Aktif (Fase API Luar)
$dash_weather_active = false;
$dash_weather_url = '';
try {
    $stmt_w = $pdo->query("SELECT endpoint_url FROM external_apis WHERE api_code = 'weather_api' AND is_active = 1 LIMIT 1");
    $dash_weather_url = $stmt_w ? $stmt_w->fetchColumn() : '';
    if (!empty($dash_weather_url)) {
        $dash_weather_active = true;
    }
} catch (Exception $e) {}
?>

<?php if (isset($_GET['error']) && $_GET['error'] === 'unauthorized'): ?>
    <div class="mb-6 rounded-2xl border border-rose-500/20 bg-rose-500/10 p-4 text-sm text-rose-300 flex items-center justify-between">
        <div class="flex items-center gap-3">
            <span class="text-xl"><i class="fa-solid fa-ban text-rose-400"></i></span>
            <span><?= htmlspecialchars(__t('dash.home.access_denied', 'Akses ditolak! Anda tidak memiliki izin untuk membuka halaman tersebut.')) ?></span>
        </div>
        <a href="index.php" class="text-xs font-semibold text-rose-400 hover:underline"><?= htmlspecialchars(__t('dash.home.close', 'Tutup')) ?></a>
    </div>
<?php endif; ?>

<!-- Welcome Banner -->
<div class="relative overflow-hidden rounded-3xl border border-white/10 bg-gradient-to-r from-blue-900/30 via-slate-900/70 to-slate-900/40 p-6 sm:p-8 backdrop-blur shadow-2xl mb-8">
    <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-6">
        <div>
            <div class="flex items-center gap-2 flex-wrap mb-3">
                <div class="inline-flex items-center gap-2 rounded-full border px-3 py-1 text-xs font-semibold uppercase tracking-wider <?= getRoleBadge($user_role) ?>">
                    <i class="<?= getRoleIcon($user_role) ?> text-[10px]"></i>
                    <span><?= htmlspecialchars(__t('dash.home.role_prefix', 'Peran:')) ?> <?= htmlspecialchars(getRoleLabel($user_role)) ?></span>
                </div>
                <?php if ($dash_weather_active): ?>
                    <div id="school-weather-badge" class="inline-flex items-center gap-1.5 rounded-full border border-cyan-500/30 bg-cyan-500/10 px-3 py-1 text-xs font-semibold text-cyan-300 shadow-sm" title="<?= htmlspecialchars(__t('dash.home.weather_tooltip', 'Prakiraan Cuaca Real-time Sekolah via External API'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-cloud-sun text-cyan-400" id="weather-icon"></i>
                        <span id="school-weather-text"><?= htmlspecialchars(__t('dash.home.weather_loading', 'Cuaca: Memuat...')) ?></span>
                    </div>
                <?php endif; ?>
            </div>
            <h1 class="text-2xl sm:text-3xl lg:text-4xl font-extrabold text-white tracking-tight">
                <?= htmlspecialchars(__tf('dash.home.greeting', ['name' => $user_name], 'Selamat Datang, :name 👋')) ?>
            </h1>
            <p class="mt-2 text-sm text-slate-300 max-w-2xl leading-relaxed">
                <?= htmlspecialchars(__t('dash.home.welcome_desc', 'Akses semua layanan akademik, presensi, ujian CBT, dan administrasi sekolah secara terpadu melalui menu sidebar di sebelah kiri.')) ?>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <?php if ($user_role === 'administrator'): ?>
                <a href="admin/external_apis.php" class="rounded-xl border border-cyan-500/30 bg-cyan-500/15 hover:bg-cyan-500/25 text-cyan-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-cloud-arrow-up"></i> <?= htmlspecialchars(__t('dash.home.btn_manage_external_api', 'Kelola API Luar')) ?>
                </a>
                <a href="admin/users.php" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-users"></i> <?= htmlspecialchars(__t('dash.home.btn_manage_users', 'Kelola Pengguna')) ?>
                </a>
                <a href="admin/classes.php" class="rounded-xl border border-indigo-500/30 bg-indigo-500/15 hover:bg-indigo-500/25 text-indigo-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-school"></i> <?= htmlspecialchars(__t('dash.home.btn_classes', 'Rombel & Kelas')) ?>
                </a>
                <a href="informasi/news.php" class="rounded-xl border border-sky-500/30 bg-sky-500/15 hover:bg-sky-500/25 text-sky-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-newspaper"></i> <?= htmlspecialchars(__t('dash.home.btn_school_news', 'Berita Sekolah')) ?>
                </a>
                <a href="informasi/announcements.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-bullhorn text-slate-300"></i> <?= htmlspecialchars(__t('dash.home.btn_announcements', 'Pengumuman')) ?>
                </a>
            <?php elseif ($user_role === 'guru'): ?>
                <a href="presensi/teacher_attendance.php" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-emerald-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-user-clock"></i> <?= htmlspecialchars(__t('dash.home.btn_self_attendance', 'Presensi Mandiri')) ?>
                </a>
                <a href="akademik/journal.php" class="rounded-xl border border-amber-500/30 bg-amber-500/15 hover:bg-amber-500/25 text-amber-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-book-bookmark"></i> <?= htmlspecialchars(__t('dash.home.btn_journal', 'Jurnal KBM')) ?>
                </a>
                <a href="akademik/assignments.php" class="rounded-xl border border-blue-500/30 bg-blue-500/15 hover:bg-blue-500/25 text-blue-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-list-check"></i> <?= htmlspecialchars(__t('dash.home.btn_student_assignments', 'Tugas Siswa')) ?>
                </a>
                <?php if (!empty($is_homeroom_teacher)): ?>
                    <a href="akademik/homeroom.php" class="rounded-xl border border-purple-500/30 bg-purple-500/15 hover:bg-purple-500/25 text-purple-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                        <i class="fa-solid fa-chalkboard-user"></i> <?= htmlspecialchars(__t('dash.home.btn_homeroom', 'Wali Kelas')) ?>
                    </a>
                <?php endif; ?>
            <?php elseif ($user_role === 'siswa'): ?>
                <a href="akademik/timetable.php" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-calendar-days"></i> <?= htmlspecialchars(__t('dash.home.btn_timetable', 'Jadwal Pelajaran')) ?>
                </a>
                <a href="Modul-ujian/exams.php" class="rounded-xl border border-purple-500/30 bg-purple-500/15 hover:bg-purple-500/25 text-purple-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-file-pen"></i> <?= htmlspecialchars(__t('dash.home.btn_cbt', 'Ujian CBT')) ?>
                </a>
                <a href="akademik/report_card.php" class="rounded-xl border border-blue-500/30 bg-blue-500/15 hover:bg-blue-500/25 text-blue-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-chart-line"></i> <?= htmlspecialchars(__t('dash.home.btn_report_card', 'E-Rapor')) ?>
                </a>
            <?php elseif ($user_role === 'orang_tua'): ?>
                <a href="akademik/report_card.php<?= $linked_child ? '?student_id='.$linked_child['id'] : '' ?>" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-chart-line"></i> <?= htmlspecialchars(__t('dash.home.btn_child_report', 'Rapor Anak')) ?>
                </a>
                <a href="surat/requests.php" class="rounded-xl border border-emerald-500/30 bg-emerald-500/15 hover:bg-emerald-500/25 text-emerald-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-file-lines"></i> <?= htmlspecialchars(__t('dash.home.btn_permission_sick', 'Izin / Sakit')) ?>
                </a>
            <?php elseif ($user_role === 'staf'): ?>
                <a href="informasi/news.php" class="rounded-xl bg-sky-600 hover:bg-sky-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-sky-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-newspaper"></i> <?= htmlspecialchars(__t('dash.home.btn_manage_news', 'Kelola Berita')) ?>
                </a>
                <a href="surat/requests.php" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-amber-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-inbox"></i> <?= htmlspecialchars(__t('dash.home.btn_incoming_mail', 'Surat Masuk')) ?>
                </a>
                <a href="presensi/attendance_report.php" class="rounded-xl border border-emerald-500/30 bg-emerald-500/15 hover:bg-emerald-500/25 text-emerald-300 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2">
                    <i class="fa-solid fa-chart-pie"></i> <?= htmlspecialchars(__t('dash.home.btn_attendance_summary', 'Rekap Presensi')) ?>
                </a>
            <?php elseif ($user_role === 'mitra_kantin'): ?>
                <a href="kantin/partner.php" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2.5 text-xs font-semibold text-white shadow-lg shadow-emerald-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-store"></i> <?= htmlspecialchars(__t('dash.home.btn_canteen_products', 'Kelola Produk Kantin')) ?>
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============================================================== -->
<!-- BANNER PERSETUJUAN BERITA GURU (Khusus Admin / Staf / Guru) -->
<!-- ============================================================== -->
<?php if (in_array($user_role, ['administrator', 'staf'], true) && $dash_pending_news_count > 0): ?>
    <div class="mb-6 p-4 sm:p-5 rounded-2xl bg-gradient-to-r from-amber-950/40 via-slate-900 to-amber-900/20 border border-amber-500/40 shadow-lg shadow-amber-500/10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div class="flex items-start gap-3.5">
            <div class="h-10 w-10 rounded-2xl bg-amber-500/20 border border-amber-500/30 flex items-center justify-center text-amber-400 shrink-0 text-lg animate-pulse">
                <i class="fa-solid fa-clock-rotate-left"></i>
            </div>
            <div>
                <h4 class="text-sm font-bold text-white flex items-center gap-2">
                    <?= htmlspecialchars(__t('dash.home.news_moderation_title', 'Moderasi Berita Guru Menunggu Persetujuan')) ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-amber-400 text-slate-950"><?= $dash_pending_news_count ?> <?= htmlspecialchars(__t('dash.home.news_unit', 'Berita')) ?></span>
                </h4>
                <p class="text-xs text-slate-300 mt-0.5 leading-relaxed">
                    <?= htmlspecialchars(__t('dash.home.news_moderation_desc', 'Terdapat tulisan berita dari dewan guru yang menunggu peninjauan dan persetujuan dari Staf atau Administrator sebelum tayang ke publik.')) ?>
                </p>
            </div>
        </div>
        <a href="informasi/news.php?status=pending" class="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 font-bold text-xs shadow-md shadow-amber-500/20 transition whitespace-nowrap flex items-center gap-1.5 self-start sm:self-auto">
            <span><?= htmlspecialchars(__t('dash.home.check_approve', 'Periksa & Setujui')) ?></span>
            <i class="fa-solid fa-arrow-right text-[11px]"></i>
        </a>
    </div>
<?php elseif ($user_role === 'guru' && ($dash_my_news_stats['pending'] > 0 || $dash_my_news_stats['rejected'] > 0)): ?>
    <div class="mb-6 p-4 rounded-2xl bg-slate-900 border border-blue-500/30 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-blue-500/20 text-blue-400 text-sm">
                <i class="fa-solid fa-feather-pointed"></i>
            </span>
            <div class="text-xs">
                <p class="font-bold text-white"><?= htmlspecialchars(__t('dash.home.news_publication_status', 'Status Publikasi Tulisan Berita Anda:')) ?></p>
                <p class="text-slate-300">
                    <span class="text-emerald-400 font-semibold"><?= $dash_my_news_stats['published'] ?> <?= htmlspecialchars(__t('dash.home.news_status_published', 'Terbit')) ?></span> • 
                    <span class="text-amber-400 font-semibold"><?= $dash_my_news_stats['pending'] ?> <?= htmlspecialchars(__t('dash.home.news_status_pending', 'Menunggu Persetujuan')) ?></span> • 
                    <?php if ($dash_my_news_stats['rejected'] > 0): ?>
                        <span class="text-rose-400 font-semibold"><?= $dash_my_news_stats['rejected'] ?> <?= htmlspecialchars(__t('dash.home.news_status_revision', 'Perlu Revisi')) ?></span>
                    <?php else: ?>
                        <span class="text-slate-400"><?= $dash_my_news_stats['draft'] ?> <?= htmlspecialchars(__t('dash.home.news_status_draft', 'Draf')) ?></span>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <a href="informasi/news.php?scope=my" class="px-3.5 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold transition whitespace-nowrap self-start sm:self-auto">
            <?= htmlspecialchars(__t('dash.home.manage_my_news', 'Kelola Berita Saya →')) ?>
        </a>
    </div>
<?php endif; ?>

<!-- ============================================================== -->
<!-- WIDGET KHUSUS GURU: AKTIVITAS & MONITORING HARIAN -->
<!-- ============================================================== -->
<?php if ($user_role === 'guru'): ?>
    <div class="mb-8 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- Card 1: Status Presensi Hari Ini -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl <?= $teacher_att_today ? ($teacher_att_today['status'] === 'hadir' ? 'bg-emerald-500/20 text-emerald-400' : 'bg-amber-500/20 text-amber-400') : 'bg-rose-500/20 text-rose-400' ?>">
                    <i class="fa-solid <?= $teacher_att_today ? 'fa-user-check' : 'fa-user-clock' ?> text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.btn_self_attendance', 'Presensi Mandiri')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5">
                        <?php if ($teacher_att_today): ?>
                            <span class="capitalize text-emerald-400"><?= htmlspecialchars($teacher_att_today['status']) ?></span>
                            <span class="text-xs text-slate-400">(<?= substr($teacher_att_today['check_in_time'] ?? '', 0, 5) ?>)</span>
                        <?php else: ?>
                            <span class="text-rose-400"><?= htmlspecialchars(__t('dash.home.not_clocked_in', 'Belum Clock-In')) ?></span>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <a href="presensi/teacher_attendance.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.open_attendance', 'Buka Presensi'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>

        <!-- Card 2: Jurnal Mengajar Hari Ini -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400">
                    <i class="fa-solid fa-book-bookmark text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.journal_today', 'Jurnal KBM Hari Ini')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5"><?= $teacher_journals_today ?> <?= htmlspecialchars(__t('dash.home.notes_filled', 'Catatan Terisi')) ?></p>
                </div>
            </div>
            <a href="akademik/journal.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.write_journal', 'Tulis Jurnal'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-plus text-xs"></i>
            </a>
        </div>

        <!-- Card 3: Tugas Siswa Perlu Dinilai -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-blue-500/20 text-blue-400">
                    <i class="fa-solid fa-list-check text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.pending_grading', 'Tugas Menunggu Nilai')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5"><?= $teacher_pending_submissions ?> <?= htmlspecialchars(__t('dash.home.submissions_unit', 'Submission')) ?></p>
                </div>
            </div>
            <a href="akademik/assignments.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.check_assignments', 'Periksa Tugas'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>

        <!-- Card 4: Wali Kelas / Perangkat Ajar -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-violet-500/20 text-violet-400">
                    <i class="fa-solid <?= !empty($is_homeroom_teacher) ? 'fa-chalkboard-user' : 'fa-folder-tree' ?> text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= !empty($is_homeroom_teacher) ? __t('dash.home.homeroom_teacher', 'Wali Kelas') : __t('dash.home.teaching_tools', 'Perangkat Ajar') ?></p>
                    <p class="text-sm font-bold text-white mt-0.5 truncate max-w-[120px]"><?= !empty($is_homeroom_teacher) ? htmlspecialchars($homeroom_class_info['name']) : __t('dash.home.rpp_modules', 'RPP & Modul') ?></p>
                </div>
            </div>
            <a href="<?= !empty($is_homeroom_teacher) ? 'akademik/homeroom.php' : 'akademik/curriculum.php' ?>" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.open_module', 'Buka Modul'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>
    </div>
<?php endif; ?>

<!-- ============================================================== -->
<!-- WIDGET KHUSUS ORANG TUA: RADAR 360° MONITORING ANAK -->
<!-- ============================================================== -->
<?php if ($user_role === 'orang_tua'): ?>
    <div class="mb-8 space-y-4">
        
        <!-- Header & Multi-Child Switcher -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-gradient-to-r from-purple-950/40 via-slate-900 to-indigo-950/30 p-4 sm:p-5 rounded-3xl border border-purple-500/30 shadow-xl backdrop-blur">
            <div class="flex items-center gap-3.5">
                <div class="h-12 w-12 rounded-2xl bg-gradient-to-tr from-purple-600 to-indigo-600 flex items-center justify-center text-white text-xl shadow-lg shadow-purple-600/30 shrink-0">
                    <i class="fa-solid fa-child-reaching"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-full bg-purple-500/20 text-purple-300 border border-purple-500/30">
                            <?= htmlspecialchars(__t('dash.home.parent_radar_badge', 'Radar 360° Perkembangan Anak')) ?>
                        </span>
                        <?php if ($child_alpa_today): ?>
                            <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-rose-500/20 text-rose-300 border border-rose-500/30 animate-pulse">
                                <?= htmlspecialchars(__t('dash.home.absent_today_badge', '⚠️ Alpa Hari Ini')) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <h3 class="text-base sm:text-lg font-bold text-white mt-1">
                        <?= $linked_child ? htmlspecialchars($linked_child['name']) : __t('dash.home.no_linked_student', 'Belum Ada Siswa Terhubung') ?>
                    </h3>
                    <p class="text-xs text-slate-300">
                        <?php if ($linked_child): ?>
                            NISN: <span class="font-mono text-purple-300"><?= htmlspecialchars($linked_child['nisn'] ?: '-') ?></span> • 
                            <?= htmlspecialchars(__t('dash.home.class_group_label', 'Rombel:')) ?> <span class="text-white font-medium"><?= htmlspecialchars($linked_child['class_name'] ?: __t('dash.home.general_class', 'Umum')) ?></span>
                            <?php if (!empty($linked_child['homeroom_name'])): ?>
                                • <?= htmlspecialchars(__t('dash.home.homeroom_label', 'Wali Kelas:')) ?> <span class="text-slate-200"><?= htmlspecialchars($linked_child['homeroom_name']) ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <?= htmlspecialchars(__t('dash.home.link_account_hint', 'Silakan hubungi staf Tata Usaha untuk menautkan akun dengan data siswa.')) ?>
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <!-- Multi-Child Pills / Action -->
            <div class="flex items-center gap-2 flex-wrap self-start sm:self-auto">
                <?php if (count($parent_children) > 1): ?>
                    <div class="flex items-center gap-1.5 p-1 rounded-2xl bg-slate-950/60 border border-white/10 text-xs">
                        <span class="text-[11px] text-slate-400 pl-2 font-medium"><?= htmlspecialchars(__t('dash.home.select_child', 'Pilih Anak:')) ?></span>
                        <?php foreach ($parent_children as $ch): ?>
                            <a href="index.php?child_id=<?= $ch['id'] ?>" 
                               class="px-3 py-1 rounded-xl text-xs font-semibold transition <?= ((int)$ch['id'] === $att_student_id) ? 'bg-purple-600 text-white shadow-md' : 'text-slate-300 hover:text-white hover:bg-white/5' ?>">
                                <?= htmlspecialchars(explode(' ', $ch['name'])[0]) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($linked_child && !empty($linked_child['homeroom_phone'])): ?>
                    <?php 
                    $clean_wa = preg_replace('/[^0-9]/', '', $linked_child['homeroom_phone']);
                    if (str_starts_with($clean_wa, '0')) { $clean_wa = '62' . substr($clean_wa, 1); }
                    ?>
                    <a href="https://wa.me/<?= $clean_wa ?>?text=Halo%20Bapak%2FIbu%20Wali%20Kelas%2C%20saya%20orang%20tua%20dari%20<?= urlencode($linked_child['name']) ?>" 
                       target="_blank" 
                       class="px-3.5 py-2 rounded-xl bg-emerald-600/90 hover:bg-emerald-500 text-white text-xs font-semibold shadow-md shadow-emerald-600/20 transition flex items-center gap-1.5"
                       title="<?= htmlspecialchars(__t('dash.home.contact_homeroom_wa', 'Hubungi Wali Kelas via WhatsApp'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-brands fa-whatsapp text-sm"></i>
                        <span><?= htmlspecialchars(__t('dash.home.homeroom_teacher', 'Wali Kelas')) ?></span>
                    </a>
                <?php endif; ?>

                <?php if ($linked_child): ?>
                    <a href="akademik/report_card.php?student_id=<?= $linked_child['id'] ?>" 
                       class="px-3.5 py-2 rounded-xl bg-purple-600 hover:bg-purple-500 text-white text-xs font-semibold shadow-md shadow-purple-600/20 transition flex items-center gap-1.5">
                        <i class="fa-solid fa-chart-line text-xs"></i>
                        <span><?= htmlspecialchars(__t('dash.home.open_report', 'Buka Rapor')) ?></span>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($linked_child): ?>
            <!-- 4 Grid Radar Metrik -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                
                <!-- 1. Presensi Hari Ini & Rekap Bulanan -->
                <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex flex-col justify-between shadow-lg">
                    <div>
                        <div class="flex items-center justify-between">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('dash.home.attendance_today', 'Presensi Hari Ini')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-xl <?= $child_today_att ? ($child_today_att['status'] === 'hadir' ? 'bg-emerald-500/20 text-emerald-400' : 'bg-amber-500/20 text-amber-400') : 'bg-slate-800 text-slate-400' ?>">
                                <i class="fa-solid fa-clipboard-user text-sm"></i>
                            </span>
                        </div>
                        <p class="text-sm font-bold text-white mt-2">
                            <?php if ($child_today_att): ?>
                                <span class="capitalize <?= $child_today_att['status'] === 'hadir' ? 'text-emerald-400' : ($child_today_att['status'] === 'alpa' ? 'text-rose-400' : 'text-amber-400') ?>">
                                    <?= htmlspecialchars($child_today_att['status']) ?>
                                </span>
                            <?php else: ?>
                                <span class="text-slate-400"><?= htmlspecialchars(__t('dash.home.not_recorded', 'Belum Tercatat')) ?></span>
                            <?php endif; ?>
                        </p>
                        <div class="mt-3">
                            <div class="flex justify-between text-[11px] mb-1">
                                <span class="text-slate-400"><?= htmlspecialchars(__t('dash.home.attendance_this_month', 'Kehadiran Bulan Ini')) ?></span>
                                <strong class="text-emerald-400 font-mono"><?= $child_att_stats['rate'] ?>%</strong>
                            </div>
                            <div class="h-1.5 w-full bg-slate-800 rounded-full overflow-hidden">
                                <div class="h-full bg-emerald-500 rounded-full" style="width: <?= min(100, $child_att_stats['rate']) ?>%"></div>
                            </div>
                            <p class="text-[10px] text-slate-400 mt-1">
                                H: <?= $child_att_stats['hadir'] ?> &bull; S: <?= $child_att_stats['sakit'] ?> &bull; I: <?= $child_att_stats['izin'] ?> &bull; A: <span class="<?= $child_att_stats['alpa'] > 0 ? 'text-rose-400 font-bold' : '' ?>"><?= $child_att_stats['alpa'] ?></span>
                            </p>
                        </div>
                    </div>
                    <div class="pt-3 border-t border-white/5 mt-3">
                        <a href="surat/requests.php" class="text-xs font-semibold text-emerald-400 hover:text-emerald-300 flex items-center gap-1">
                            <span><?= htmlspecialchars(__t('dash.home.request_permission_online', 'Ajukan Izin / Sakit Online')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>
                </div>

                <!-- 2. Tugas & Deadline Mendatang -->
                <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex flex-col justify-between shadow-lg">
                    <div>
                        <div class="flex items-center justify-between">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('dash.home.homework_title', 'Pekerjaan Rumah (PR)')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-xl <?= !empty($child_due_assignments) ? 'bg-amber-500/20 text-amber-400' : 'bg-blue-500/20 text-blue-400' ?>">
                                <i class="fa-solid fa-list-check text-sm"></i>
                            </span>
                        </div>
                        <p class="text-sm font-bold text-white mt-2">
                            <?= count($child_due_assignments) > 0 ? count($child_due_assignments) . ' ' . __t('dash.home.assignments_near_deadline', 'Tugas Mendekati Batas') : __t('dash.home.all_assignments_done', 'Semua Tugas Selesai') ?>
                        </p>
                        <div class="mt-2 space-y-1.5">
                            <?php if (!empty($child_due_assignments)): ?>
                                <?php foreach (array_slice($child_due_assignments, 0, 2) as $da): ?>
                                    <div class="p-1.5 rounded-lg bg-white/5 text-[11px] flex justify-between items-center">
                                        <span class="truncate text-slate-300 max-w-[130px]"><?= htmlspecialchars($da['title']) ?></span>
                                        <span class="text-[10px] px-1.5 py-0.5 rounded font-mono font-bold bg-amber-500/20 text-amber-300">
                                            <?= $da['days_left'] == 0 ? __t('dash.home.today', 'Hari ini') : ($da['days_left'] . ' ' . __t('dash.home.hours_left_suffix', 'hr lagi')) ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-xs text-slate-400 leading-relaxed">
                                    <?= htmlspecialchars(__t('dash.home.no_due_assignments', 'Tidak ada tugas mendekati batas waktu dalam 2 hari ke depan.')) ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="pt-3 border-t border-white/5 mt-3">
                        <a href="akademik/assignments.php" class="text-xs font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                            <span><?= htmlspecialchars(__t('dash.home.track_assignments', 'Pantau Penugasan')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>
                </div>

                <!-- 3. Asesmen CBT & Nilai Ujian -->
                <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex flex-col justify-between shadow-lg">
                    <div>
                        <div class="flex items-center justify-between">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('dash.home.assessment_cbt', 'Asesmen & CBT')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-xl <?= !empty($child_remedial_exams) ? 'bg-rose-500/20 text-rose-400' : 'bg-purple-500/20 text-purple-400' ?>">
                                <i class="fa-solid fa-file-pen text-sm"></i>
                            </span>
                        </div>
                        <p class="text-sm font-bold text-white mt-2">
                            <?= !empty($child_remedial_exams) ? count($child_remedial_exams) . ' ' . __t('dash.home.exams_need_remedial', 'Ujian Butuh Remedial') : __t('dash.home.exam_achievement_good', 'Pencapaian Ujian Baik') ?>
                        </p>
                        <div class="mt-2 space-y-1.5">
                            <?php if (!empty($child_remedial_exams)): ?>
                                <?php foreach ($child_remedial_exams as $re): ?>
                                    <div class="p-1.5 rounded-lg bg-rose-500/10 border border-rose-500/20 text-[11px] flex justify-between items-center">
                                        <span class="truncate text-slate-200 max-w-[120px]"><?= htmlspecialchars($re['subject']) ?></span>
                                        <span class="font-mono text-rose-300 font-bold text-[10px]">
                                            <?= htmlspecialchars(__t('dash.home.score_label', 'Skor:')) ?> <?= number_format((float)$re['score'], 0) ?> (KKM <?= $re['passing_grade'] ?>)
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-xs text-slate-400 leading-relaxed">
                                    <?= htmlspecialchars(__t('dash.home.kktp_note', 'Hasil ujian siswa telah memenuhi Kriteria Ketercapaian Tujuan Pembelajaran (KKTP).')) ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="pt-3 border-t border-white/5 mt-3">
                        <a href="Modul-ujian/exams.php" class="text-xs font-semibold text-purple-400 hover:text-purple-300 flex items-center gap-1">
                            <span><?= htmlspecialchars(__t('dash.home.view_exam_schedule', 'Lihat Jadwal Ujian')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>
                </div>

                <!-- 4. Keuangan & Tagihan SPP -->
                <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex flex-col justify-between shadow-lg">
                    <div>
                        <div class="flex items-center justify-between">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('dash.home.finance_bills', 'Tagihan Keuangan')) ?></span>
                            <span class="flex h-8 w-8 items-center justify-center rounded-xl <?= $child_unpaid_count > 0 ? 'bg-amber-500/20 text-amber-400' : 'bg-emerald-500/20 text-emerald-400' ?>">
                                <i class="fa-solid fa-wallet text-sm"></i>
                            </span>
                        </div>
                        <p class="text-sm font-bold mt-2 font-mono <?= $child_unpaid_count > 0 ? 'text-amber-400' : 'text-emerald-400' ?>">
                            <?= $child_unpaid_count > 0 ? formatRupiah($child_total_unpaid) : __t('dash.home.all_paid_check', 'Semua Lunas ✓') ?>
                        </p>
                        <p class="text-xs text-slate-400 mt-1">
                            <?= $child_unpaid_count > 0 ? $child_unpaid_count . ' ' . __t('dash.home.bills_waiting_suffix', 'tagihan menunggu pembayaran') : __t('dash.home.no_outstanding_bills', 'Tidak ada tagihan tertunggak') ?>
                        </p>
                        <div class="mt-3 flex items-center gap-2 text-[11px] text-slate-300">
                            <span><i class="fa-solid fa-book-bookmark text-teal-400 mr-1"></i> <?= htmlspecialchars(__t('dash.home.library_label', 'Perpus:')) ?> <strong><?= $child_active_loans_count ?> <?= htmlspecialchars(__t('dash.home.books_on_loan_unit', 'Pinjam')) ?></strong></span>
                            <span>&bull;</span>
                            <span><i class="fa-solid fa-shield-halved text-blue-400 mr-1"></i> <?= htmlspecialchars(__t('dash.home.bk_label', 'BK:')) ?> <strong class="<?= $child_bk_points > 0 ? 'text-amber-400' : 'text-emerald-400' ?>"><?= $child_bk_points ?> <?= htmlspecialchars(__t('dash.home.points_unit', 'Poin')) ?></strong></span>
                        </div>
                    </div>
                    <div class="pt-3 border-t border-white/5 mt-3">
                        <a href="keuangan/payments.php" class="text-xs font-semibold text-amber-400 hover:text-amber-300 flex items-center gap-1">
                            <span><?= htmlspecialchars(__t('dash.home.pay_online_qris', 'Bayar Online / QRIS')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>
                </div>

            </div>
        <?php endif; ?>

    </div>
<?php endif; ?>

<!-- ============================================================== -->
<!-- WIDGET KHUSUS STAF: RADAR OPERASIONAL TATA USAHA (TU KPI) -->
<!-- ============================================================== -->
<?php if ($user_role === 'staf'): ?>
    <div class="mb-8 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- 1. Permohonan Surat Menunggu -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl <?= count($pending_requests) > 0 ? 'bg-amber-500/20 text-amber-400' : 'bg-emerald-500/20 text-emerald-400' ?>">
                    <i class="fa-solid fa-envelope-open-text text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.mail_queue', 'Antrean Surat')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5">
                        <span class="<?= count($pending_requests) > 0 ? 'text-amber-400' : 'text-emerald-400' ?>"><?= count($pending_requests) ?> <?= htmlspecialchars(__t('dash.home.requests_unit', 'Permohonan')) ?></span>
                    </p>
                </div>
            </div>
            <a href="surat/requests.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.open_letter_service', 'Buka Layanan Surat'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>

        <!-- 2. Verifikasi PPDB Siswa Baru -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl <?= $dash_ppdb_pending > 0 ? 'bg-purple-500/20 text-purple-400 animate-pulse' : 'bg-blue-500/20 text-blue-400' ?>">
                    <i class="fa-solid fa-graduation-cap text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.ppdb_verification', 'Verifikasi PPDB')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5"><?= $dash_ppdb_pending ?> <?= htmlspecialchars(__t('dash.home.prospective_students_unit', 'Calon Siswa')) ?></p>
                </div>
            </div>
            <a href="admin/ppdb.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.open_ppdb', 'Buka PPDB'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>

        <!-- 3. Buku Tamu Kedinasan PTSP -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400">
                    <i class="fa-solid fa-address-book text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.guest_book_ptsp', 'Buku Tamu PTSP')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5">
                        <span class="text-white"><?= $staf_total_visitors_today ?> <?= htmlspecialchars(__t('dash.home.visitors_unit', 'Tamu')) ?></span>
                        <span class="text-xs text-emerald-400 font-normal">(<?= $staf_active_visitors_cnt ?> <?= htmlspecialchars(__t('dash.home.active_suffix', 'Aktif')) ?>)</span>
                    </p>
                </div>
            </div>
            <a href="admin/guest_book.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.open_guest_book', 'Buka Buku Tamu'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>

        <!-- 4. Peminjaman Sarpras & Aset -->
        <div class="p-4 rounded-2xl border border-white/10 bg-slate-900/60 backdrop-blur flex items-center justify-between shadow-lg">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-teal-500/20 text-teal-400">
                    <i class="fa-solid fa-boxes-stacked text-lg"></i>
                </span>
                <div>
                    <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.loan_assets', 'Pinjam Sarpras')) ?></p>
                    <p class="text-sm font-bold text-white mt-0.5"><?= $staf_active_loans_cnt ?> <?= htmlspecialchars(__t('dash.home.units_borrowed', 'Unit Dipinjam')) ?></p>
                </div>
            </div>
            <a href="sarpras/inventory.php" class="p-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white transition" title="<?= htmlspecialchars(__t('dash.home.open_assets', 'Buka Sarpras'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-right text-xs"></i>
            </a>
        </div>
    </div>
<?php endif; ?>

<!-- Section Title: Modul Akses Cepat -->
<div class="flex items-center justify-between mb-4">
    <div class="flex items-center gap-2">
        <span class="flex h-6 w-6 items-center justify-center rounded-lg bg-blue-500/10 text-blue-400 text-xs">
            <i class="fa-solid fa-grip"></i>
        </span>
        <h3 class="text-sm font-bold text-white uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.quick_access_title', 'Akses Cepat Modul Utama')) ?></h3>
    </div>
    <span class="text-xs text-slate-400 hidden sm:inline"><?= htmlspecialchars(__t('dash.home.quick_access_desc', 'Pintasan praktis fitur sekolah harian')) ?></span>
</div>

<!-- Grid Modul & Akses Cepat (Rapi & Terstruktur) -->
<div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-8">
    <a href="akademik/timetable.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-blue-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-500/15 text-blue-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-calendar-days text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-blue-400 transition"><?= htmlspecialchars(__t('dash.home.qa_timetable', 'Jadwal KBM')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.day_prefix', 'Hari')) ?> <?= $today_id_name ?></p>
        </div>
        <span class="text-xs font-semibold text-blue-400 mt-3 block truncate">
            <?= count($dash_today_schedules) > 0 ? count($dash_today_schedules) . ' ' . __t('dash.home.class_sessions', 'Sesi Kelas') : __t('dash.home.view_schedule', 'Lihat Jadwal →') ?>
        </span>
    </a>

    <a href="akademik/materials.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-emerald-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-500/15 text-emerald-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-book-open-reader text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-emerald-400 transition"><?= htmlspecialchars(__t('dash.home.qa_materials', 'Bahan Ajar')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.qa_materials_desc', 'Modul & E-Learning')) ?></p>
        </div>
        <span class="text-xs font-semibold text-emerald-400 mt-3 block"><?= htmlspecialchars(__t('dash.home.open_materials', 'Buka Materi →')) ?></span>
    </a>

    <a href="perpustakaan/books.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-teal-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-teal-500/15 text-teal-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-book-bookmark text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-teal-400 transition"><?= htmlspecialchars(__t('dash.home.qa_library', 'Perpustakaan')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.qa_library_desc', 'Katalog & E-Book')) ?></p>
        </div>
        <span class="text-xs font-semibold text-teal-400 mt-3 block">
            <?= $dash_book_count > 0 ? $dash_book_count . ' ' . __t('dash.home.book_titles_unit', 'Judul Buku') : __t('dash.home.open_library', 'Buka Perpus →') ?>
        </span>
    </a>

    <a href="keuangan/payments.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-amber-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-500/15 text-amber-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-wallet text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-amber-400 transition"><?= htmlspecialchars(__t('dash.home.qa_finance', 'Keuangan SPP')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.qa_finance_desc', 'Iuran & Kas')) ?></p>
        </div>
        <span class="text-xs font-semibold text-amber-400 mt-3 block truncate">
            <?= in_array($user_role, ['siswa', 'orang_tua'], true) ? ($dash_total_unpaid > 0 ? formatRupiah($dash_total_unpaid) : __t('dash.home.paid', 'Lunas') . ' <i class="fa-solid fa-check text-emerald-400 ml-1"></i>') : __t('dash.home.manage_cash', 'Kelola Kas →') ?>
        </span>
    </a>

    <a href="bk/counseling.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-purple-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-purple-500/15 text-purple-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-scale-balanced text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-purple-400 transition"><?= htmlspecialchars(__t('dash.home.qa_counseling', 'Bimbingan BK')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.qa_counseling_desc', 'Prestasi & Disiplin')) ?></p>
        </div>
        <span class="text-xs font-semibold text-purple-400 mt-3 block">
            <?= in_array($user_role, ['siswa', 'orang_tua'], true) ? '+' . $dash_counseling_points['reward'] . ' ' . __t('dash.home.points_unit', 'Poin') : __t('dash.home.case_records', 'Rekam Kasus →') ?>
        </span>
    </a>

    <a href="ekskul/index.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-amber-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-500/15 text-amber-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-trophy text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-amber-400 transition"><?= htmlspecialchars(__t('dash.home.qa_ekskul', 'Ekstrakurikuler')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.qa_ekskul_desc', 'Bakat, Presensi & Prestasi')) ?></p>
        </div>
        <span class="text-xs font-semibold text-amber-400 mt-3 block"><?= htmlspecialchars(__t('dash.home.open_ekskul', 'Buka Ekskul →')) ?></span>
    </a>

    <a href="pesan/messages.php" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-cyan-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-cyan-500/15 text-cyan-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-comments text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-cyan-400 transition"><?= htmlspecialchars(__t('dash.home.qa_consultation', 'Konsultasi')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.qa_consultation_desc', 'Pesan & Diskusi')) ?></p>
        </div>
        <span class="text-xs font-semibold text-cyan-400 mt-3 block truncate">
            <?= $unread_msg_count > 0 ? $unread_msg_count . ' ' . __t('dash.home.new_messages', 'Pesan Baru') . ' <i class="fa-solid fa-bell text-cyan-400 ml-1"></i>' : __t('dash.home.open_chat', 'Buka Obrolan →') ?>
        </span>
    </a>

    <a href="<?= in_array($user_role, ['guru', 'staf', 'administrator'], true) ? 'presensi/scan_qr.php' : 'presensi/qr_card.php' ?>" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-indigo-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-500/15 text-indigo-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid <?= in_array($user_role, ['guru', 'staf', 'administrator'], true) ? 'fa-qrcode' : 'fa-id-card' ?> text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-indigo-400 transition">
                <?= in_array($user_role, ['guru', 'staf', 'administrator'], true) ? __t('dash.home.scan_qr', 'Scan QR') : __t('dash.home.student_qr_card', 'Kartu Pelajar QR') ?>
            </h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.quick_attendance', 'Presensi Cepat')) ?></p>
        </div>
        <span class="text-xs font-semibold text-indigo-400 mt-3 block">
            <?= in_array($user_role, ['guru', 'staf', 'administrator'], true) ? __t('dash.home.camera_attendance', 'Kamera Absen →') : __t('dash.home.view_card', 'Lihat Kartu →') ?>
        </span>
    </a>

    <a href="<?= in_array($user_role, ['administrator', 'staf'], true) ? 'admin/ppdb.php' : '../ppdb/ppdb.php' ?>" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur hover:border-rose-500/40 hover:bg-slate-900/90 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
        <div>
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-rose-500/15 text-rose-400 group-hover:scale-110 transition duration-200">
                <i class="fa-solid fa-graduation-cap text-base"></i>
            </span>
            <h4 class="text-sm font-bold text-white mt-3 group-hover:text-rose-400 transition"><?= htmlspecialchars(__t('dash.home.ppdb_online', 'PPDB Online')) ?></h4>
            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.new_students', 'Siswa Baru')) ?></p>
        </div>
        <span class="text-xs font-semibold text-rose-400 mt-3 block truncate">
            <?= in_array($user_role, ['administrator', 'staf'], true) ? ($dash_ppdb_pending > 0 ? $dash_ppdb_pending . ' ' . __t('dash.home.waiting_short', 'Menunggu') : __t('dash.home.ppdb_committee', 'Panitia PPDB →')) : __t('dash.home.ppdb_portal', 'Portal PPDB →') ?>
        </span>
    </a>
</div>

<!-- ============================================================== -->
<!-- WIDGET: KABAR & BERITA TERKINI SEKOLAH -->
<!-- ============================================================== -->
<?php if (!empty($dash_latest_news)): ?>
<div class="mb-8">
    <div class="flex items-center justify-between mb-4">
        <div class="flex items-center gap-2">
            <span class="flex h-6 w-6 items-center justify-center rounded-lg bg-sky-500/10 text-sky-400 text-xs">
                <i class="fa-solid fa-newspaper"></i>
            </span>
            <h3 class="text-sm font-bold text-white uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.latest_news_title', 'Kabar & Berita Sekolah Terkini')) ?></h3>
        </div>
        <div class="flex items-center gap-3">
            <?php if (in_array($user_role, ['administrator', 'staf', 'guru'], true)): ?>
                <a href="informasi/news.php" class="text-xs font-semibold text-blue-400 hover:text-blue-300 transition flex items-center gap-1">
                    <span><?= htmlspecialchars(__t('dash.home.btn_manage_news', 'Kelola Berita')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[10px]"></i>
                </a>
            <?php endif; ?>
            <a href="../berita.php" class="text-xs font-semibold text-slate-400 hover:text-white transition">
                <?= htmlspecialchars(__t('dash.home.public_portal', 'Portal Publik →')) ?>
            </a>
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <?php foreach ($dash_latest_news as $ln): ?>
            <?php 
                $ln_cat = NEWS_CATEGORIES[$ln['category']] ?? ['label' => ucfirst($ln['category']), 'badge' => 'border-slate-500/30 bg-slate-500/10 text-slate-300'];
                $ln_thumb = !empty($ln['thumbnail']) ? resolveAssetUrl($ln['thumbnail'], '../') : null;
            ?>
            <a href="../berita.php?id=<?= $ln['id'] ?>" class="group rounded-2xl border border-white/10 bg-slate-900/70 overflow-hidden hover:border-sky-500/40 hover:bg-slate-900/95 transition duration-300 flex flex-col justify-between shadow-lg">
                <div>
                    <div class="h-28 w-full bg-slate-950 relative overflow-hidden">
                        <?php if ($ln_thumb): ?>
                            <img src="<?= $ln_thumb ?>" alt="<?= htmlspecialchars($ln['title']) ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                        <?php else: ?>
                            <div class="w-full h-full bg-gradient-to-tr from-slate-950 to-indigo-950/60 flex items-center justify-center text-slate-700">
                                <i class="fa-solid fa-newspaper text-3xl"></i>
                            </div>
                        <?php endif; ?>
                        <div class="absolute top-2 left-2">
                            <span class="px-2 py-0.5 rounded-full text-[9px] font-bold uppercase tracking-wider backdrop-blur-md border <?= $ln_cat['badge'] ?>">
                                <?= htmlspecialchars($ln_cat['label']) ?>
                            </span>
                        </div>
                    </div>

                    <div class="p-3.5 space-y-1.5">
                        <h4 class="text-xs sm:text-sm font-bold text-white line-clamp-2 group-hover:text-sky-400 transition leading-snug">
                            <?= htmlspecialchars($ln['title']) ?>
                        </h4>
                        <p class="text-[10px] text-slate-400">
                            <?= htmlspecialchars(__t('dash.home.by_prefix', 'Oleh:')) ?> <strong class="text-slate-300"><?= htmlspecialchars($ln['author_name']) ?></strong> (<?= htmlspecialchars(getRoleLabel($ln['author_role'])) ?>)
                        </p>
                    </div>
                </div>

                <div class="p-3.5 pt-0 border-t border-white/5 flex items-center justify-between text-[10px] text-slate-400 mt-2">
                    <span><?= date('d M Y', strtotime($ln['created_at'])) ?></span>
                    <span class="text-sky-400 font-semibold group-hover:underline flex items-center gap-1">
                        <?= htmlspecialchars(__t('dash.home.read_link', 'Baca')) ?> <i class="fa-solid fa-chevron-right text-[8px]"></i>
                    </span>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- Modal Pop-up Pengumuman Darurat Otomatis Saat Login (Fase 2) -->
<?php if (!empty($unread_emergency_announcement)): ?>
<div id="modalEmergencyPopup" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/85 backdrop-blur-md p-4">
    <div class="w-full max-w-xl rounded-3xl border border-rose-500/40 bg-slate-900 p-6 sm:p-8 shadow-2xl ring-1 ring-rose-500/20">
        
        <div class="flex items-center gap-3 pb-4 border-b border-rose-500/20">
            <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-400 text-lg">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </span>
            <div>
                <span class="inline-flex items-center rounded-lg border border-rose-500/30 bg-rose-500/10 px-2.5 py-0.5 text-xs font-black uppercase tracking-wider text-rose-300">
                    <?= htmlspecialchars(__t('dash.home.emergency_notice', 'PEMBERITAHUAN MENDESAK')) ?> (<?= strtoupper($unread_emergency_announcement['category']) ?>)
                </span>
                <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.emergency_modal_desc', 'Wajib dibaca dan dikonfirmasi oleh penerima informasi')) ?></p>
            </div>
        </div>

        <div class="py-5 space-y-3">
            <h2 class="text-xl font-extrabold text-white">
                <?= htmlspecialchars($unread_emergency_announcement['title']) ?>
            </h2>

            <div class="text-xs text-slate-400 flex items-center gap-3">
                <span><i class="fa-solid fa-user text-slate-400 mr-1"></i> <?= htmlspecialchars($unread_emergency_announcement['author_name']) ?></span>
                <span><i class="fa-solid fa-calendar-day text-slate-400 mr-1"></i> <?= date('d M Y, H:i', strtotime($unread_emergency_announcement['created_at'])) ?></span>
            </div>

            <div class="max-h-60 overflow-y-auto rounded-2xl border border-white/5 bg-slate-950/60 p-4 text-sm text-slate-200 leading-relaxed announcement-rendered-content">
                <?= sanitizeAnnouncementHtml($unread_emergency_announcement['content']) ?>
            </div>

            <?php if (!empty($unread_emergency_announcement['attachment_url'])): ?>
                <div class="p-3 rounded-xl border border-white/10 bg-slate-950/40 flex items-center justify-between text-xs">
                    <span class="text-slate-300 truncate"><i class="fa-solid fa-paperclip text-slate-400 mr-1"></i> <?= htmlspecialchars(__t('dash.home.attachment_label', 'Lampiran:')) ?> <?= htmlspecialchars($unread_emergency_announcement['attachment_url']) ?></span>
                    <a href="../uploads/announcements/<?= htmlspecialchars($unread_emergency_announcement['attachment_url']) ?>" target="_blank" download class="text-blue-400 hover:underline shrink-0">
                        <?= htmlspecialchars(__t('dash.home.download_file', 'Unduh Berkas')) ?> <i class="fa-solid fa-download ml-1"></i>
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <div class="pt-4 border-t border-white/10 flex flex-col sm:flex-row items-center justify-between gap-3">
            <a href="informasi/print_announcement.php?id=<?= $unread_emergency_announcement['id'] ?>" target="_blank" class="w-full sm:w-auto text-center px-4 py-2.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 text-xs font-semibold text-slate-300 transition">
                <i class="fa-solid fa-print mr-1"></i> <?= htmlspecialchars(__t('dash.home.print_official_doc', 'Cetak Dokumen Resmi')) ?>
            </a>

            <div class="flex items-center gap-2 w-full sm:w-auto justify-end">
                <button type="button" onclick="document.getElementById('modalEmergencyPopup').remove()" class="px-3.5 py-2.5 rounded-xl border border-white/10 text-xs font-semibold text-slate-400 hover:text-white transition cursor-pointer">
                    <?= htmlspecialchars(__t('dash.home.close_temporarily', 'Tutup Sementara')) ?>
                </button>
                <form method="POST" class="inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="ack_announcement">
                    <input type="hidden" name="announcement_id" value="<?= $unread_emergency_announcement['id'] ?>">
                    <button type="submit" class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-xs font-extrabold text-white transition shadow-lg shadow-rose-600/30 cursor-pointer">
                        <i class="fa-solid fa-check mr-1"></i> <?= htmlspecialchars(__t('dash.home.i_have_read', 'Saya Sudah Membaca')) ?>
                    </button>
                </form>
            </div>
        </div>

    </div>
</div>
<?php endif; ?>

<!-- Flash Message Konfirmasi Baca & Sakelar Cockpit -->
<?php if (isset($_GET['msg']) && $_GET['msg'] === 'ack_success'): ?>
    <div class="mb-6 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-300 flex items-center justify-between">
        <div class="flex items-center gap-3">
            <i class="fa-solid fa-circle-check text-emerald-400 text-lg"></i>
            <span><?= htmlspecialchars(__t('dash.home.flash_ack_success', 'Terima kasih! Pengumuman mendesak telah Anda konfirmasi sebagai sudah dibaca & dipahami.')) ?></span>
        </div>
        <button onclick="this.parentElement.remove()" class="text-xs opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php elseif (isset($_GET['msg']) && in_array($_GET['msg'], ['ai_enabled', 'ai_disabled', 'ppdb_opened', 'ppdb_closed'], true)): ?>
    <div class="mb-6 rounded-2xl border border-indigo-500/30 bg-indigo-500/10 p-4 text-sm text-indigo-300 flex items-center justify-between shadow-lg">
        <div class="flex items-center gap-3">
            <i class="fa-solid fa-circle-check text-indigo-400 text-lg"></i>
            <span class="font-medium">
                <?php
                if ($_GET['msg'] === 'ai_enabled') echo __t('dash.home.flash_ai_enabled', 'Respon Otomatis Sentinel AI 24/7 berhasil diaktifkan secara global.');
                elseif ($_GET['msg'] === 'ai_disabled') echo __t('dash.home.flash_ai_disabled', 'Sentinel AI dinonaktifkan sementara. Pesan live chat pengunjung akan langsung dialihkan ke operator staf.');
                elseif ($_GET['msg'] === 'ppdb_opened') echo __t('dash.home.flash_ppdb_opened', 'Pendaftaran PPDB Online berhasil dibuka kembali untuk umum.');
                elseif ($_GET['msg'] === 'ppdb_closed') echo __t('dash.home.flash_ppdb_closed', 'Pendaftaran PPDB Online berhasil ditutup.');
                ?>
            </span>
        </div>
        <button onclick="this.parentElement.remove()" class="text-xs opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<!-- Banner Pengumuman Penting / Darurat -->
<?php if (!empty($urgent_announcements)): ?>
<div class="space-y-3 mb-8">
    <?php foreach ($urgent_announcements as $ua): 
        $is_darurat = (($ua['category'] ?? '') === 'darurat');
        $is_penting = (($ua['category'] ?? '') === 'penting');
        if ($is_darurat) {
            $banner_border = 'border-rose-500/40';
            $banner_bg = 'bg-gradient-to-r from-rose-950/30 via-rose-900/20 to-slate-900/30';
            $banner_icon = '<i class="fa-solid fa-triangle-exclamation"></i>';
            $banner_label = __t('dash.home.banner_urgent', 'DARURAT');
            $banner_label_cls = 'text-rose-400';
            $banner_text = 'text-rose-200';
            $banner_btn = 'bg-rose-600 hover:bg-rose-500 shadow-rose-600/30';
            $animate = 'animate-pulse';
        } elseif ($is_penting) {
            $banner_border = 'border-amber-500/40';
            $banner_bg = 'bg-gradient-to-r from-amber-950/30 via-amber-900/15 to-slate-900/30';
            $banner_icon = '<i class="fa-solid fa-bolt"></i>';
            $banner_label = __t('dash.home.banner_important', 'PENTING');
            $banner_label_cls = 'text-amber-400';
            $banner_text = 'text-amber-200';
            $banner_btn = 'bg-amber-500 hover:bg-amber-400 text-slate-950 shadow-amber-500/30';
            $animate = '';
        } else {
            $banner_border = 'border-blue-500/30';
            $banner_bg = 'bg-gradient-to-r from-blue-950/20 via-slate-900/40 to-slate-900/30';
            $banner_icon = '<i class="fa-solid fa-thumbtack"></i>';
            $banner_label = __t('dash.home.banner_pinned', 'DISEMATKAN');
            $banner_label_cls = 'text-blue-400';
            $banner_text = 'text-blue-200';
            $banner_btn = 'bg-blue-600 hover:bg-blue-500 shadow-blue-600/30';
            $animate = '';
        }
    ?>
        <div class="p-4 rounded-2xl border <?= $banner_border ?> <?= $banner_bg ?> <?= $banner_text ?> flex flex-col sm:flex-row sm:items-center justify-between gap-3 <?= $animate ?>">
            <div class="flex items-center gap-3 min-w-0">
                <span class="text-xl flex-shrink-0"><?= $banner_icon ?></span>
                <div class="min-w-0">
                    <p class="text-[10px] font-black uppercase tracking-widest <?= $banner_label_cls ?>"><?= $banner_label ?></p>
                    <h4 class="text-sm font-bold text-white truncate"><?= htmlspecialchars($ua['title']) ?></h4>
                    <p class="text-xs <?= $banner_text ?> line-clamp-1 opacity-80"><?= htmlspecialchars(mb_substr($ua['content'], 0, 120)) ?><?= mb_strlen($ua['content']) > 120 ? '...' : '' ?></p>
                </div>
            </div>
            <a href="informasi/announcements.php" class="whitespace-nowrap px-4 py-2 rounded-xl <?= $banner_btn ?> text-xs font-bold text-white transition shadow-lg text-center flex-shrink-0">
                <?= htmlspecialchars(__t('dash.home.read_more', 'Baca Selengkapnya →')) ?>
            </a>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ========================================================= -->
<!-- 1. TAMPILAN KHUSUS: ADMINISTRATOR -->
<!-- ========================================================= -->
<?php if ($user_role === 'administrator'): ?>

    <!-- ===================================================== -->
    <!-- MASTER CONTROL COCKPIT (PUSAT KENDALI SUPER ADMIN) -->
    <!-- ===================================================== -->
    <div class="mb-8 rounded-3xl border border-indigo-500/30 bg-gradient-to-br from-slate-900/95 via-indigo-950/20 to-slate-900/90 p-5 sm:p-6 shadow-2xl backdrop-blur-xl relative overflow-hidden">
        <!-- Ambient Background Glows -->
        <div class="absolute -top-24 -right-24 w-60 h-60 bg-indigo-500/10 rounded-full blur-3xl pointer-events-none"></div>
        <div class="absolute -bottom-24 -left-24 w-60 h-60 bg-teal-500/10 rounded-full blur-3xl pointer-events-none"></div>

        <!-- Cockpit Header -->
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 pb-5 border-b border-white/10 relative z-10">
            <div class="flex items-start sm:items-center gap-3.5">
                <div class="h-11 w-11 rounded-2xl bg-gradient-to-tr from-indigo-600 via-blue-600 to-teal-500 flex items-center justify-center text-white shadow-lg shadow-indigo-500/25 shrink-0">
                    <i class="fa-solid fa-sliders text-lg"></i>
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-base sm:text-lg font-extrabold text-white tracking-tight"><?= htmlspecialchars(__t('dash.home.cockpit_title', 'Pusat Kendali Sistem (Master Command Cockpit)')) ?></h2>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider bg-indigo-500/20 text-indigo-300 border border-indigo-500/30"><?= htmlspecialchars(__t('dash.home.super_admin_badge', 'Super Administrator')) ?></span>
                    </div>
                    <p class="text-xs text-slate-400 mt-0.5 leading-relaxed">
                        <?= htmlspecialchars(__t('dash.home.cockpit_desc', 'Sakelar operasional terpusat, pengawasan kecerdasan buatan, gerbang pendaftaran, dan kesehatan infrastruktur sekolah.')) ?>
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <span class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-emerald-500/10 border border-emerald-500/25 text-emerald-300 text-xs font-semibold">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span><?= htmlspecialchars(__t('dash.home.system_normal', 'Sistem Siaga Normal')) ?></span>
                </span>
                <a href="admin/settings.php" class="px-3.5 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-xs font-semibold text-slate-200 transition flex items-center gap-1.5">
                    <i class="fa-solid fa-gear text-xs text-slate-400"></i>
                    <span><?= htmlspecialchars(__t('dash.home.full_settings', 'Setelan Penuh')) ?></span>
                </a>
            </div>
        </div>

        <!-- Cockpit 4-Card Grid -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mt-5 relative z-10">
            
            <!-- 1. Sakelar Sentinel AI -->
            <div class="p-4 rounded-2xl bg-slate-950/70 border <?= $cockpit_ai_enabled ? 'border-teal-500/30 hover:border-teal-500/50' : 'border-white/10 hover:border-white/20' ?> transition duration-200 flex flex-col justify-between group">
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-1.5">
                            <i class="fa-solid fa-robot text-teal-400 text-xs"></i> <?= htmlspecialchars(__t('dash.home.sentinel_ai', 'Sentinel AI')) ?>
                        </span>
                        <?php if ($cockpit_ai_enabled): ?>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                <span class="w-1.5 h-1.5 rounded-full bg-teal-400 animate-pulse"></span> <?= htmlspecialchars(__t('dash.home.active_247', 'Aktif 24/7')) ?>
                            </span>
                        <?php else: ?>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-800 text-slate-400 border border-white/10">
                                <?= htmlspecialchars(__t('dash.home.inactive', 'Nonaktif')) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <h3 class="text-sm font-extrabold text-white"><?= htmlspecialchars(__t('dash.home.live_chat_response', 'Respon Live Chat')) ?></h3>
                    <p class="text-[11px] text-slate-400 mt-1 line-clamp-1">
                        <?= htmlspecialchars(__t('dash.home.mode_label', 'Mode:')) ?> <strong class="text-teal-300 uppercase"><?= htmlspecialchars(__t('dash.home.local_mode', 'Lokal')) ?></strong> • Auto Q&A
                    </p>
                </div>

                <div class="mt-4 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                    <form method="POST" action="index.php" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="admin_quick_toggle_ai">
                        <button type="submit" onclick="return confirm('<?= $cockpit_ai_enabled ? __t('dash.home.confirm_ai_off', 'Nonaktifkan balasan otomatis AI secara global?') : __t('dash.home.confirm_ai_on', 'Aktifkan kembali balasan otomatis AI secara global?') ?>')" 
                                class="px-2.5 py-1 rounded-lg text-[11px] font-semibold transition cursor-pointer <?= $cockpit_ai_enabled ? 'bg-amber-500/15 hover:bg-amber-500/25 text-amber-300 border border-amber-500/30' : 'bg-teal-600 hover:bg-teal-500 text-white' ?>">
                            <i class="fa-solid <?= $cockpit_ai_enabled ? 'fa-pause' : 'fa-play' ?> text-[10px] mr-1"></i>
                            <?= $cockpit_ai_enabled ? __t('dash.home.ai_off_btn', 'Matikan AI') : __t('dash.home.ai_on_btn', 'Nyalakan AI') ?>
                        </button>
                    </form>
                    <a href="admin/live_chat.php" class="text-[11px] text-teal-400 hover:text-teal-300 font-semibold flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.ai_room', 'Ruang AI')) ?></span> <i class="fa-solid fa-arrow-right text-[9px]"></i>
                    </a>
                </div>
            </div>

            <!-- 2. Sakelar PPDB Online -->
            <div class="p-4 rounded-2xl bg-slate-950/70 border <?= $cockpit_ppdb_status === 'buka' ? 'border-emerald-500/30 hover:border-emerald-500/50' : 'border-rose-500/30 hover:border-rose-500/50' ?> transition duration-200 flex flex-col justify-between group">
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-1.5">
                            <i class="fa-solid fa-graduation-cap text-emerald-400 text-xs"></i> <?= htmlspecialchars(__t('dash.home.ppdb_online', 'PPDB Online')) ?>
                        </span>
                        <?php if ($cockpit_ppdb_status === 'buka'): ?>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span> <?= htmlspecialchars(__t('dash.home.ppdb_open_badge', 'Dibuka')) ?>
                            </span>
                        <?php else: ?>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">
                                <?= htmlspecialchars(__t('dash.home.ppdb_closed_badge', 'Ditutup')) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <h3 class="text-sm font-extrabold text-white"><?= htmlspecialchars($cockpit_settings['ppdb_wave_name'] ?? __t('dash.home.wave_1', 'Gelombang 1')) ?></h3>
                    <p class="text-[11px] text-slate-400 mt-1 line-clamp-1">
                        <?= htmlspecialchars(__t('dash.home.remaining_quota', 'Sisa Kuota:')) ?> <strong class="text-emerald-300"><?= $cockpit_ppdb_remaining ?></strong> <?= htmlspecialchars(__t('dash.home.of_word', 'dari')) ?> <?= $cockpit_ppdb_quota ?>
                    </p>
                </div>

                <div class="mt-4 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                    <form method="POST" action="index.php" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="admin_quick_toggle_ppdb">
                        <button type="submit" onclick="return confirm('<?= $cockpit_ppdb_status === 'buka' ? __t('dash.home.confirm_ppdb_close', 'Tutup pendaftaran PPDB Online sekarang?') : __t('dash.home.confirm_ppdb_open', 'Buka kembali pendaftaran PPDB Online untuk umum?') ?>')" 
                                class="px-2.5 py-1 rounded-lg text-[11px] font-semibold transition cursor-pointer <?= $cockpit_ppdb_status === 'buka' ? 'bg-rose-500/15 hover:bg-rose-500/25 text-rose-300 border border-rose-500/30' : 'bg-emerald-600 hover:bg-emerald-500 text-white' ?>">
                            <i class="fa-solid <?= $cockpit_ppdb_status === 'buka' ? 'fa-lock' : 'fa-lock-open' ?> text-[10px] mr-1"></i>
                            <?= $cockpit_ppdb_status === 'buka' ? __t('dash.home.close_ppdb_btn', 'Tutup PPDB') : __t('dash.home.open_ppdb_btn', 'Buka PPDB') ?>
                        </button>
                    </form>
                    <a href="admin/ppdb.php" class="text-[11px] text-emerald-400 hover:text-emerald-300 font-semibold flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.selection', 'Seleksi')) ?></span> <i class="fa-solid fa-arrow-right text-[9px]"></i>
                    </a>
                </div>
            </div>

            <!-- 3. Integrasi API & WhatsApp Gateway -->
            <div class="p-4 rounded-2xl bg-slate-950/70 border border-cyan-500/25 hover:border-cyan-500/40 transition duration-200 flex flex-col justify-between group">
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-1.5">
                            <i class="fa-solid fa-cloud-arrow-up text-cyan-400 text-xs"></i> <?= htmlspecialchars(__t('dash.home.gateway_api', 'Gateway & API')) ?>
                        </span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-cyan-500/20 text-cyan-300 border border-cyan-500/30">
                            <?= $cockpit_active_apis ?> <?= htmlspecialchars(__t('dash.home.active_apis_suffix', 'API Aktif')) ?>
                        </span>
                    </div>
                    <h3 class="text-sm font-extrabold text-white"><?= htmlspecialchars(__t('dash.home.external_integration', 'Integrasi Eksternal')) ?></h3>
                    <p class="text-[11px] text-slate-400 mt-1 line-clamp-1">
                        <?= htmlspecialchars(__t('dash.home.integration_list', 'WA (Fonnte) • Midtrans • Email Transaksional')) ?>
                    </p>
                </div>

                <div class="mt-4 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                    <a href="admin/wa_gateway.php" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-cyan-500/15 hover:bg-cyan-500/25 text-cyan-300 border border-cyan-500/30 transition flex items-center gap-1">
                        <i class="fa-brands fa-whatsapp text-xs"></i> <?= htmlspecialchars(__t('dash.home.blast_wa', 'Blast WA')) ?>
                    </a>
                    <a href="admin/external_apis.php" class="text-[11px] text-cyan-400 hover:text-cyan-300 font-semibold flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.manage_credentials', 'Atur Kredensial')) ?></span> <i class="fa-solid fa-arrow-right text-[9px]"></i>
                    </a>
                </div>
            </div>

            <!-- 4. Basis Data & Disaster Recovery -->
            <div class="p-4 rounded-2xl bg-slate-950/70 border border-purple-500/25 hover:border-purple-500/40 transition duration-200 flex flex-col justify-between group">
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-1.5">
                            <i class="fa-solid fa-database text-purple-400 text-xs"></i> <?= htmlspecialchars(__t('dash.home.database_label', 'Basis Data')) ?>
                        </span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-500/20 text-purple-300 border border-purple-500/30 font-mono">
                            <?= htmlspecialchars(substr($cockpit_db_version, 0, 10)) ?>
                        </span>
                    </div>
                    <h3 class="text-sm font-extrabold text-white"><?= htmlspecialchars(__t('dash.home.db_health_audit', 'Kesehatan DB & Audit')) ?></h3>
                    <p class="text-[11px] text-slate-400 mt-1 line-clamp-1">
                        <?= $cockpit_today_audit ?> <?= htmlspecialchars(__t('dash.home.recorded_activity_today', 'aktivitas terekam hari ini')) ?>
                    </p>
                </div>

                <div class="mt-4 pt-3 border-t border-white/5 flex items-center justify-between gap-2">
                    <a href="admin/backup.php" class="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-purple-500/15 hover:bg-purple-500/25 text-purple-300 border border-purple-500/30 transition flex items-center gap-1">
                        <i class="fa-solid fa-hard-drive text-xs"></i> <?= htmlspecialchars(__t('dash.home.backup_db', 'Backup DB')) ?>
                    </a>
                    <a href="admin/audit_logs.php" class="text-[11px] text-purple-400 hover:text-purple-300 font-semibold flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.audit_log', 'Audit Log')) ?></span> <i class="fa-solid fa-arrow-right text-[9px]"></i>
                    </a>
                </div>
            </div>

        </div>

        <!-- Cockpit Quick Super Actions Ribbon -->
        <div class="mt-5 pt-4 border-t border-white/10 flex flex-wrap items-center justify-between gap-3 relative z-10 text-xs">
            <span class="text-slate-400 font-medium flex items-center gap-1.5">
                <i class="fa-solid fa-bolt text-amber-400"></i>
                <span class="font-bold text-slate-200"><?= htmlspecialchars(__t('dash.home.super_quick_actions', 'Aksi Cepat Super Administrator:')) ?></span>
            </span>
            <div class="flex flex-wrap items-center gap-2">
                <a href="admin/users.php?action=new" class="px-3 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-slate-300 hover:text-white transition flex items-center gap-1.5 text-[11px]">
                    <i class="fa-solid fa-user-plus text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.add_account', 'Tambah Akun')) ?>
                </a>
                <a href="surat/letter_registry.php" class="px-3 py-1.5 rounded-xl bg-cyan-500/15 hover:bg-cyan-500/25 border border-cyan-500/30 text-cyan-300 hover:text-white transition flex items-center gap-1.5 text-[11px]">
                    <i class="fa-solid fa-hashtag text-cyan-400"></i> <?= htmlspecialchars(__t('dash.home.register_letter_number', 'Register Nomor Surat')) ?>
                </a>
                <a href="admin/classes.php" class="px-3 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-slate-300 hover:text-white transition flex items-center gap-1.5 text-[11px]">
                    <i class="fa-solid fa-school text-indigo-400"></i> <?= htmlspecialchars(__t('dash.home.class_group_homeroom', 'Rombel & Wali')) ?>
                </a>
                <a href="admin/promotion.php" class="px-3 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-slate-300 hover:text-white transition flex items-center gap-1.5 text-[11px]">
                    <i class="fa-solid fa-arrows-up-to-line text-emerald-400"></i> <?= htmlspecialchars(__t('dash.home.class_rollover', 'Rollover Kelas')) ?>
                </a>
                <a href="informasi/announcements.php?action=new" class="px-3 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-slate-300 hover:text-white transition flex items-center gap-1.5 text-[11px]">
                    <i class="fa-solid fa-bullhorn text-amber-400"></i> <?= htmlspecialchars(__t('dash.home.create_announcement', 'Buat Pengumuman')) ?>
                </a>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 mb-8">
        <!-- 1. Total Pengguna -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 sm:p-5 shadow-lg backdrop-blur hover:border-blue-500/40 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('dash.home.total_accounts', 'Total Akun')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/15 text-blue-400 group-hover:scale-110 transition">
                    <i class="fa-solid fa-users text-sm"></i>
                </span>
            </div>
            <p class="text-2xl sm:text-3xl font-extrabold text-white mt-3"><?= number_format($total_users) ?></p>
            <div class="mt-2 pt-2 border-t border-white/5">
                <a href="admin/users.php" class="text-[11px] text-blue-400 hover:text-blue-300 font-semibold flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('dash.home.btn_manage_users', 'Kelola Pengguna')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                </a>
            </div>
        </div>

        <!-- 2. Surat Diproses -->
        <div class="rounded-2xl border <?= $total_requests_pending > 0 ? 'border-amber-500/30 bg-amber-500/5' : 'border-white/10 bg-slate-900/60' ?> p-4 sm:p-5 shadow-lg backdrop-blur hover:border-amber-500/50 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('dash.home.incoming_mail_stat', 'Surat Masuk')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/15 text-amber-400 group-hover:scale-110 transition">
                    <i class="fa-solid fa-file-lines text-sm"></i>
                </span>
            </div>
            <div class="flex items-baseline gap-2 mt-3">
                <p class="text-2xl sm:text-3xl font-extrabold text-amber-300"><?= $total_requests_pending ?></p>
                <?php if ($total_requests_pending > 0): ?>
                    <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-amber-500/20 text-amber-300 font-bold"><?= htmlspecialchars(__t('dash.home.queue_badge', 'Antrean')) ?></span>
                <?php endif; ?>
            </div>
            <div class="mt-2 pt-2 border-t border-white/5">
                <a href="surat/requests.php" class="text-[11px] text-amber-400 hover:text-amber-300 font-semibold flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('dash.home.view_requests', 'Lihat Permohonan')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                </a>
            </div>
        </div>

        <!-- 3. Tugas Belajar -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 sm:p-5 shadow-lg backdrop-blur hover:border-emerald-500/40 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('dash.home.active_assignments', 'Tugas Aktif')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/15 text-emerald-400 group-hover:scale-110 transition">
                    <i class="fa-solid fa-book-open text-sm"></i>
                </span>
            </div>
            <p class="text-2xl sm:text-3xl font-extrabold text-emerald-300 mt-3"><?= number_format($total_assignments) ?></p>
            <div class="mt-2 pt-2 border-t border-white/5">
                <a href="akademik/assignments.php" class="text-[11px] text-emerald-400 hover:text-emerald-300 font-semibold flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('dash.home.assignment_list', 'Daftar Tugas')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                </a>
            </div>
        </div>

        <!-- 4. Ujian & Asesmen CBT -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 sm:p-5 shadow-lg backdrop-blur hover:border-purple-500/40 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between group">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('dash.home.cbt_exam_stat', 'Ujian CBT')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-purple-500/15 text-purple-400 group-hover:scale-110 transition">
                    <i class="fa-solid fa-file-pen text-sm"></i>
                </span>
            </div>
            <p class="text-2xl sm:text-3xl font-extrabold text-purple-300 mt-3"><?= number_format($total_exams) ?></p>
            <div class="mt-2 pt-2 border-t border-white/5">
                <a href="Modul-ujian/exams.php" class="text-[11px] text-purple-400 hover:text-purple-300 font-semibold flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('dash.home.manage_assessments', 'Kelola Asesmen')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                </a>
            </div>
        </div>

        <!-- 5. Pengumuman Sekolah -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 sm:p-5 shadow-lg backdrop-blur hover:border-cyan-500/40 hover:-translate-y-0.5 transition duration-200 flex flex-col justify-between col-span-2 sm:col-span-1 group">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400 font-medium"><?= htmlspecialchars(__t('dash.home.announcements_stat', 'Pengumuman')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-cyan-500/15 text-cyan-400 group-hover:scale-110 transition">
                    <i class="fa-solid fa-bullhorn text-sm"></i>
                </span>
            </div>
            <p class="text-2xl sm:text-3xl font-extrabold text-cyan-300 mt-3"><?= count($latest_announcements) ?></p>
            <div class="mt-2 pt-2 border-t border-white/5">
                <a href="informasi/announcements.php" class="text-[11px] text-cyan-400 hover:text-cyan-300 font-semibold flex items-center justify-between">
                    <span><?= htmlspecialchars(__t('dash.home.open_information', 'Buka Informasi')) ?></span>
                    <i class="fa-solid fa-arrow-right text-[9px]"></i>
                </a>
            </div>
        </div>
    </div>

    <!-- Role Distribution & Modul Links -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
            <h3 class="text-base font-bold text-white mb-4 flex items-center gap-2">
                <i class="fa-solid fa-users text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.role_distribution', 'Distribusi 5 Role Akun')) ?>
            </h3>
            <div class="space-y-3">
                <?php foreach (ROLES as $k => $lbl): ?>
                    <div class="flex items-center justify-between p-2.5 rounded-xl bg-slate-900/60 border border-white/5 text-xs">
                        <span class="font-medium text-slate-200"><?= $lbl ?></span>
                        <div class="flex items-center gap-2">
                            <span class="font-bold text-white"><?= $role_counts[$k] ?? 0 ?></span>
                            <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] <?= getRoleBadge($k) ?>"><?= $k ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="lg:col-span-2 rounded-3xl border border-white/10 bg-white/5 p-6">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-base font-bold text-white flex items-center gap-2">
                    <i class="fa-solid fa-bullhorn text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.latest_announcements', 'Pengumuman Sekolah Terkini')) ?>
                </h3>
                <a href="informasi/announcements.php" class="text-xs text-blue-400 hover:underline"><?= htmlspecialchars(__t('dash.home.view_all', 'Semua →')) ?></a>
            </div>
            <div class="space-y-3">
                <?php foreach ($latest_announcements as $a): 
                    $a_cat = ANNOUNCEMENT_CATEGORIES[$a['category'] ?? 'umum'] ?? ANNOUNCEMENT_CATEGORIES['umum'];
                ?>
                    <div class="p-4 rounded-2xl bg-slate-900/60 border <?= !empty($a['is_pinned']) ? 'border-amber-500/30' : 'border-white/5' ?>">
                        <div class="flex items-center justify-between gap-2 mb-1">
                            <div class="flex items-center gap-2 min-w-0">
                                <?php if (!empty($a['is_pinned'])): ?>
                                    <span class="text-amber-400 text-xs flex-shrink-0"><i class="fa-solid fa-thumbtack"></i></span>
                                <?php endif; ?>
                                <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold <?= $a_cat['badge'] ?> flex-shrink-0"><?= $a_cat['icon'] ?> <?= $a_cat['label'] ?></span>
                                <h4 class="text-sm font-bold text-white truncate"><?= htmlspecialchars($a['title']) ?></h4>
                            </div>
                            <div class="flex items-center gap-1.5 flex-shrink-0">
                                <?php if (!empty($a['attachment_url'])): ?>
                                    <span class="text-[10px] text-slate-400"><i class="fa-solid fa-paperclip"></i></span>
                                <?php endif; ?>
                                <span class="text-[10px] text-slate-400"><?= date('d M Y', strtotime($a['created_at'])) ?></span>
                            </div>
                        </div>
                        <p class="text-xs text-slate-300 line-clamp-2"><?= htmlspecialchars($a['content']) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

<!-- ========================================================= -->
<!-- 2. TAMPILAN KHUSUS: STAF (RUANG KERJA TATA USAHA TERPADU) -->
<!-- ========================================================= -->
<?php elseif ($user_role === 'staf'): ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Kolom Kiri Staf (2 Kolom): Ruang Kerja Terpadu & PTSP -->
        <div class="lg:col-span-2 space-y-6">
            <!-- 1. Ruang Kerja Terpadu Tata Usaha (Sistem Tab Cerdas) -->
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
                <!-- Header: Judul, Deskripsi & Status Live Antrean -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-white/5">
                    <div class="flex items-center gap-3.5">
                        <div class="h-11 w-11 rounded-2xl bg-gradient-to-br from-amber-500/25 to-amber-600/10 border border-amber-500/30 text-amber-400 flex items-center justify-center text-lg shadow-lg shadow-amber-500/10 shrink-0">
                            <i class="fa-solid fa-briefcase"></i>
                        </div>
                        <div>
                            <div class="flex items-center gap-2">
                                <h3 class="text-base font-bold text-white tracking-tight"><?= htmlspecialchars(__t('dash.home.staff_workspace_title', 'Ruang Kerja Terpadu Tata Usaha')) ?></h3>
                                <span class="text-[10px] px-2 py-0.5 rounded-full font-semibold bg-amber-500/10 text-amber-300 border border-amber-500/20 hidden sm:inline-flex items-center gap-1">
                                    <span class="w-1.5 h-1.5 rounded-full bg-amber-400"></span> <?= htmlspecialchars(__t('dash.home.service_tu_badge', 'Layanan TU')) ?>
                                </span>
                            </div>
                            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.staff_workspace_desc', 'Pusat antrean surat, verifikasi calon siswa PPDB, kearsipan dinas, cuti GTK, dan sarana prasarana.')) ?></p>
                        </div>
                    </div>

                    <!-- Dynamic Live Queue Pill -->
                    <?php 
                        $tu_total_queue = count($pending_requests) + count($staf_pending_ppdb) + $staf_pending_leaves_cnt + ($staf_open_tickets_cnt + $staf_low_stock_atk_cnt);
                    ?>
                    <div class="shrink-0 self-start sm:self-auto">
                        <?php if ($tu_total_queue > 0): ?>
                            <div class="px-3 py-1.5 rounded-xl bg-amber-500/15 border border-amber-500/30 text-amber-300 text-xs font-semibold flex items-center gap-2 shadow-sm">
                                <span class="relative flex h-2 w-2">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-2 w-2 bg-amber-500"></span>
                                </span>
                                <span><strong><?= $tu_total_queue ?></strong> <?= htmlspecialchars(__t('dash.home.tasks_waiting', 'Tugas Menunggu')) ?></span>
                            </div>
                        <?php else: ?>
                            <div class="px-3 py-1.5 rounded-xl bg-emerald-500/15 border border-emerald-500/25 text-emerald-400 text-xs font-semibold flex items-center gap-2 shadow-sm">
                                <i class="fa-solid fa-circle-check text-emerald-400"></i>
                                <span><?= htmlspecialchars(__t('dash.home.all_queues_clear', 'Semua Antrean Bersih')) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Dedicated Full-Width Tab Navigation Bar -->
                <div class="mt-4 p-1.5 rounded-2xl bg-slate-950/80 border border-white/10 flex items-center gap-1.5 overflow-x-auto custom-scrollbar mb-6">
                    <button type="button" onclick="switchDashboardTab('staf_tu', 'tab_staf_surat', this)" 
                            class="tab-btn-staf_tu flex-1 min-w-max px-3.5 py-2 rounded-xl transition flex items-center justify-center gap-2 bg-blue-600 text-white shadow-md shadow-blue-500/20 cursor-pointer text-xs font-semibold" 
                            data-tab-group="staf_tu" data-tab-target="tab_staf_surat">
                        <i class="fa-solid fa-envelope-open-text text-xs"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_letters', 'Surat')) ?></span>
                        <span class="tab-badge px-2 py-0.5 rounded-full text-[10px] <?= count($pending_requests) > 0 ? 'bg-amber-500 text-slate-950 font-bold' : 'bg-white/20 text-white' ?>" <?= count($pending_requests) > 0 ? 'data-has-alert="true"' : '' ?>><?= count($pending_requests) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('staf_tu', 'tab_staf_ppdb', this)" 
                            class="tab-btn-staf_tu flex-1 min-w-max px-3.5 py-2 rounded-xl transition flex items-center justify-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer text-xs font-semibold" 
                            data-tab-group="staf_tu" data-tab-target="tab_staf_ppdb">
                        <i class="fa-solid fa-graduation-cap text-xs"></i>
                        <span>PPDB</span>
                        <span class="tab-badge px-2 py-0.5 rounded-full text-[10px] <?= count($staf_pending_ppdb) > 0 ? 'bg-purple-500 text-white font-bold' : 'bg-white/10 text-slate-300' ?>" <?= count($staf_pending_ppdb) > 0 ? 'data-has-alert="true"' : '' ?>><?= count($staf_pending_ppdb) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('staf_tu', 'tab_staf_agenda', this)" 
                            class="tab-btn-staf_tu flex-1 min-w-max px-3.5 py-2 rounded-xl transition flex items-center justify-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer text-xs font-semibold" 
                            data-tab-group="staf_tu" data-tab-target="tab_staf_agenda">
                        <i class="fa-solid fa-box-archive text-xs"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_letter_agenda', 'Agenda Surat')) ?></span>
                        <span class="tab-badge px-2 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($staf_recent_mail) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('staf_tu', 'tab_staf_sarpras', this)" 
                            class="tab-btn-staf_tu flex-1 min-w-max px-3.5 py-2 rounded-xl transition flex items-center justify-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer text-xs font-semibold" 
                            data-tab-group="staf_tu" data-tab-target="tab_staf_sarpras">
                        <i class="fa-solid fa-boxes-stacked text-xs"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_assets', 'Sarpras')) ?></span>
                        <span class="tab-badge px-2 py-0.5 rounded-full text-[10px] <?= count($staf_active_loans) > 0 ? 'bg-teal-500 text-white font-bold' : 'bg-white/10 text-slate-300' ?>" <?= count($staf_active_loans) > 0 ? 'data-has-alert="true"' : '' ?>><?= count($staf_active_loans) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('staf_tu', 'tab_staf_cuti', this)" 
                            class="tab-btn-staf_tu flex-1 min-w-max px-3.5 py-2 rounded-xl transition flex items-center justify-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer text-xs font-semibold" 
                            data-tab-group="staf_tu" data-tab-target="tab_staf_cuti">
                        <i class="fa-solid fa-calendar-check text-xs"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_staff_leave', 'Cuti GTK')) ?></span>
                        <span class="tab-badge px-2 py-0.5 rounded-full text-[10px] <?= $staf_pending_leaves_cnt > 0 ? 'bg-amber-500 text-slate-950 font-bold' : 'bg-white/10 text-slate-300' ?>" <?= $staf_pending_leaves_cnt > 0 ? 'data-has-alert="true"' : '' ?>><?= $staf_pending_leaves_cnt ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('staf_tu', 'tab_staf_tiket', this)" 
                            class="tab-btn-staf_tu flex-1 min-w-max px-3.5 py-2 rounded-xl transition flex items-center justify-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer text-xs font-semibold" 
                            data-tab-group="staf_tu" data-tab-target="tab_staf_tiket">
                        <i class="fa-solid fa-screwdriver-wrench text-xs"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_tickets_atk', 'Tiket & ATK')) ?></span>
                        <span class="tab-badge px-2 py-0.5 rounded-full text-[10px] <?= ($staf_open_tickets_cnt + $staf_low_stock_atk_cnt) > 0 ? 'bg-rose-500 text-white font-bold' : 'bg-white/10 text-slate-300' ?>" <?= ($staf_open_tickets_cnt + $staf_low_stock_atk_cnt) > 0 ? 'data-has-alert="true"' : '' ?>><?= $staf_open_tickets_cnt + $staf_low_stock_atk_cnt ?></span>
                    </button>
                </div>

                <!-- TAB 1: PERMOHONAN SURAT MENUNGGU -->
                <div id="tab_staf_surat" class="tab-panel-staf_tu space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3.5 rounded-2xl bg-blue-500/10 border border-blue-500/20 text-xs text-blue-200">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="h-6 w-6 rounded-lg bg-blue-500/20 text-blue-400 flex items-center justify-center text-xs shrink-0"><i class="fa-solid fa-envelope-open-text"></i></span>
                            <span class="truncate"><?= htmlspecialchars(__t('dash.home.letter_requests_desc', 'Permohonan surat resmi dari siswa dan orang tua yang menunggu pemrosesan TU:')) ?></span>
                        </div>
                        <a href="surat/requests.php" class="font-bold text-blue-300 hover:text-white flex items-center gap-1.5 transition self-start sm:self-auto shrink-0">
                            <span><?= htmlspecialchars(__t('dash.home.manage_letters', 'Kelola Persuratan')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <?php if (empty($pending_requests)): ?>
                        <div class="py-10 px-6 text-center rounded-2xl bg-slate-900/40 border border-white/5 border-dashed flex flex-col items-center justify-center">
                            <div class="h-14 w-14 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-400 flex items-center justify-center text-2xl mb-3 shadow-lg shadow-emerald-500/10">
                                <i class="fa-solid fa-circle-check"></i>
                            </div>
                            <h4 class="text-sm font-bold text-white mb-1"><?= htmlspecialchars(__t('dash.home.all_letter_requests_done', 'Semua Permohonan Surat Selesai')) ?></h4>
                            <p class="text-xs text-slate-400 max-w-md mb-4"><?= htmlspecialchars(__t('dash.home.no_letter_queue', 'Tidak ada antrean permohonan surat masuk yang menunggu tindakan saat ini. Seluruh berkas telah diproses oleh tim TU.')) ?></p>
                            <div class="flex flex-wrap items-center justify-center gap-2.5">
                                <a href="surat/requests.php" class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white font-semibold transition text-xs shadow-md shadow-blue-500/20 flex items-center gap-1.5 cursor-pointer">
                                    <i class="fa-solid fa-plus text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.issue_official_letter', 'Terbitkan Surat Resmi')) ?>
                                </a>
                                <a href="surat/letter_registry.php" class="px-3.5 py-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white font-semibold transition text-xs border border-white/10 flex items-center gap-1.5 cursor-pointer">
                                    <i class="fa-solid fa-hashtag text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.letter_number_register', 'Buku Register Nomor')) ?>
                                </a>
                                <a href="surat/archives.php" class="px-3.5 py-2 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white font-semibold transition text-xs border border-white/10 flex items-center gap-1.5 cursor-pointer">
                                    <i class="fa-solid fa-box-archive text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.letter_agenda_book', 'Buku Agenda Surat')) ?>
                                </a>
                            </div>
                        </div>

                        <?php if (!empty($staf_recent_processed_requests)): ?>
                            <div class="mt-4 pt-4 border-t border-white/5">
                                <div class="flex items-center justify-between text-xs text-slate-400 mb-2.5">
                                    <span class="font-bold text-slate-300 flex items-center gap-1.5">
                                        <i class="fa-solid fa-clock-rotate-left text-slate-400"></i> <?= htmlspecialchars(__t('dash.home.recent_processed_requests', 'Permohonan Surat Terakhir yang Selesai Diproses:')) ?>
                                    </span>
                                    <a href="surat/requests.php" class="text-blue-400 hover:underline"><?= htmlspecialchars(__t('dash.home.all_archives', 'Semua Arsip →')) ?></a>
                                </div>
                                <div class="space-y-2">
                                    <?php foreach ($staf_recent_processed_requests as $spr): ?>
                                        <div class="p-3 rounded-xl bg-slate-900/50 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-xs">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                <span class="h-6 w-6 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center text-[10px] shrink-0">
                                                    <i class="fa-solid fa-check"></i>
                                                </span>
                                                <div class="min-w-0">
                                                    <div class="font-bold text-white truncate"><?= htmlspecialchars($spr['request_type']) ?></div>
                                                    <div class="text-[11px] text-slate-400 truncate">
                                                        <?= htmlspecialchars(__t('dash.home.requester_label', 'Pemohon:')) ?> <span class="text-slate-300"><?= htmlspecialchars($spr['applicant_name']) ?></span> 
                                                        • <?= htmlspecialchars(__t('dash.home.number_abbr', 'No:')) ?> <span class="font-mono text-slate-300"><?= htmlspecialchars($spr['letter_number'] ?: __t('dash.home.draft_no_number', 'Draft/Tanpa No')) ?></span>
                                                    </div>
                                                </div>
                                            </div>
                                            <span class="text-[10px] px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 font-semibold self-start sm:self-auto shrink-0">
                                                <?= htmlspecialchars(__t('dash.home.status_done', 'Selesai')) ?>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                    <?php else: ?>
                        <div class="space-y-2.5">
                            <?php foreach ($pending_requests as $req): ?>
                                <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:border-amber-500/25 transition">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($req['request_type']) ?></h4>
                                            <span class="text-[10px] px-2 py-0.5 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 font-semibold"><?= htmlspecialchars(__t('dash.home.status_waiting', 'Menunggu')) ?></span>
                                        </div>
                                        <p class="text-xs text-slate-400 mt-1">
                                            <?= htmlspecialchars(__t('dash.home.requester_label', 'Pemohon:')) ?> <strong class="text-slate-200"><?= htmlspecialchars($req['applicant_name']) ?></strong> 
                                            (<?= htmlspecialchars(getRoleLabel($req['applicant_role'])) ?>) 
                                            • <?= htmlspecialchars(__t('dash.home.target_label', 'Target:')) ?> <span class="text-slate-300 font-mono"><?= date('d/m/Y', strtotime($req['target_date'] ?? $req['created_at'])) ?></span>
                                        </p>
                                        <?php if (!empty($req['notes'])): ?>
                                            <p class="text-[11px] text-slate-400 italic mt-1 bg-slate-950/40 px-2.5 py-1 rounded-lg border border-white/5 inline-block">"<?= htmlspecialchars($req['notes']) ?>"</p>
                                        <?php endif; ?>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0 self-start sm:self-auto">
                                        <form method="POST" action="surat/requests.php" class="inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="update_request_status">
                                            <input type="hidden" name="update_id" value="<?= $req['id'] ?>">
                                            <input type="hidden" name="new_status" value="diproses">
                                            <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-3.5 py-2 text-xs font-semibold text-white transition cursor-pointer flex items-center gap-1.5 shadow-sm">
                                                <i class="fa-solid fa-spinner text-[10px]"></i> <?= htmlspecialchars(__t('dash.home.action_process', 'Proses')) ?>
                                            </button>
                                        </form>
                                        <form method="POST" action="surat/requests.php" class="inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="update_request_status">
                                            <input type="hidden" name="update_id" value="<?= $req['id'] ?>">
                                            <input type="hidden" name="new_status" value="selesai">
                                            <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-3.5 py-2 text-xs font-semibold text-white transition cursor-pointer flex items-center gap-1.5 shadow-sm">
                                                <i class="fa-solid fa-check text-[10px]"></i> <?= htmlspecialchars(__t('dash.home.action_finish', 'Selesai')) ?>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- TAB 2: VERIFIKASI PPDB CALON SISWA -->
                <div id="tab_staf_ppdb" class="tab-panel-staf_tu space-y-4 hidden">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3.5 rounded-2xl bg-purple-500/10 border border-purple-500/20 text-xs text-purple-200">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="h-6 w-6 rounded-lg bg-purple-500/20 text-purple-400 flex items-center justify-center text-xs shrink-0"><i class="fa-solid fa-graduation-cap"></i></span>
                            <span class="truncate"><?= htmlspecialchars(__t('dash.home.ppdb_verification_desc', 'Calon peserta didik baru PPDB Online yang menunggu verifikasi berkas:')) ?></span>
                        </div>
                        <a href="admin/ppdb.php" class="font-bold text-purple-300 hover:text-white flex items-center gap-1.5 transition self-start sm:self-auto shrink-0">
                            <span><?= htmlspecialchars(__t('dash.home.ppdb_portal_short', 'Portal PPDB')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <?php if (empty($staf_pending_ppdb)): ?>
                        <div class="py-10 px-6 text-center rounded-2xl bg-slate-900/40 border border-white/5 border-dashed flex flex-col items-center justify-center">
                            <div class="h-14 w-14 rounded-2xl bg-purple-500/10 border border-purple-500/20 text-purple-400 flex items-center justify-center text-2xl mb-3 shadow-lg shadow-purple-500/10">
                                <i class="fa-solid fa-user-graduate"></i>
                            </div>
                            <h4 class="text-sm font-bold text-white mb-1"><?= htmlspecialchars(__t('dash.home.all_ppdb_verified', 'Semua Berkas PPDB Terverifikasi')) ?></h4>
                            <p class="text-xs text-slate-400 max-w-md mb-4"><?= htmlspecialchars(__t('dash.home.all_ppdb_verified_desc', 'Seluruh berkas calon siswa baru telah selesai diverifikasi panitia atau belum ada pendaftar baru.')) ?></p>
                            <div class="flex items-center justify-center gap-2.5">
                                <a href="admin/ppdb.php" class="px-4 py-2 rounded-xl bg-purple-600 hover:bg-purple-500 text-white font-semibold transition text-xs shadow-md shadow-purple-500/20 flex items-center gap-1.5">
                                    <i class="fa-solid fa-users text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.open_applicant_data', 'Buka Data Calon Siswa')) ?>
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="space-y-2.5">
                            <?php foreach ($staf_pending_ppdb as $p): ?>
                                <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:border-purple-500/25 transition">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($p['full_name']) ?></h4>
                                            <span class="text-[10px] font-mono px-2 py-0.5 rounded-full bg-purple-500/20 text-purple-300 border border-purple-500/30 font-semibold">
                                                <?= htmlspecialchars($p['registration_number']) ?>
                                            </span>
                                        </div>
                                        <p class="text-xs text-slate-400 mt-1">
                                            <?= htmlspecialchars(__t('dash.home.track_label', 'Jalur:')) ?> <strong class="text-slate-200 uppercase"><?= htmlspecialchars($p['track']) ?></strong> 
                                            • <?= htmlspecialchars(__t('dash.home.origin_label', 'Asal:')) ?> <?= htmlspecialchars($p['previous_school'] ?: __t('dash.home.previous_school_fallback', 'SMP / MTs Asal')) ?>
                                            • <?= htmlspecialchars(__t('dash.home.date_label', 'Tgl:')) ?> <?= date('d M Y', strtotime($p['created_at'])) ?>
                                        </p>
                                    </div>
                                    <a href="admin/ppdb.php?search=<?= urlencode($p['registration_number']) ?>" 
                                       class="rounded-xl bg-purple-600 hover:bg-purple-500 px-3.5 py-2 text-xs font-semibold text-white transition self-start sm:self-auto shrink-0 flex items-center gap-1.5 shadow-sm">
                                        <i class="fa-solid fa-clipboard-check text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.check_documents', 'Periksa Berkas')) ?>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- TAB 3: BUKU AGENDA SURAT MASUK / KELUAR -->
                <div id="tab_staf_agenda" class="tab-panel-staf_tu space-y-4 hidden">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-200">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="h-6 w-6 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center text-xs shrink-0"><i class="fa-solid fa-box-archive"></i></span>
                            <span class="truncate"><?= htmlspecialchars(__t('dash.home.mail_archive_desc', 'Arsip surat masuk dan surat keluar resmi kedinasan sekolah:')) ?></span>
                        </div>
                        <a href="surat/archives.php" class="font-bold text-amber-300 hover:text-white flex items-center gap-1.5 transition self-start sm:self-auto shrink-0">
                            <span><?= htmlspecialchars(__t('dash.home.full_agenda_book', 'Buku Agenda Lengkap')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <?php if (empty($staf_recent_mail)): ?>
                        <div class="py-10 px-6 text-center rounded-2xl bg-slate-900/40 border border-white/5 border-dashed flex flex-col items-center justify-center">
                            <div class="h-14 w-14 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-amber-400 flex items-center justify-center text-2xl mb-3 shadow-lg shadow-amber-500/10">
                                <i class="fa-solid fa-box-archive"></i>
                            </div>
                            <h4 class="text-sm font-bold text-white mb-1"><?= htmlspecialchars(__t('dash.home.no_mail_archive', 'Belum Ada Arsip Surat Tercatat')) ?></h4>
                            <p class="text-xs text-slate-400 max-w-md mb-4"><?= htmlspecialchars(__t('dash.home.no_mail_archive_desc', 'Buku agenda persuratan dinas masuk dan keluar belum memiliki catatan aktif.')) ?></p>
                            <div class="flex items-center justify-center gap-2.5">
                                <a href="surat/archives.php" class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-semibold transition text-xs shadow-md shadow-amber-500/20 flex items-center gap-1.5">
                                    <i class="fa-solid fa-plus text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.record_first_letter', 'Catat Surat Pertama')) ?>
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="space-y-2.5">
                            <?php foreach ($staf_recent_mail as $m): ?>
                                <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:border-amber-500/25 transition">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded-full <?= $m['mail_type'] === 'masuk' ? 'bg-blue-500/20 text-blue-300 border border-blue-500/30' : 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30' ?>">
                                                <?= $m['mail_type'] === 'masuk' ? __t('dash.home.incoming_letter', 'Surat Masuk') : __t('dash.home.outgoing_letter', 'Surat Keluar') ?>
                                            </span>
                                            <span class="font-mono text-xs font-bold text-white"><?= htmlspecialchars($m['reference_no']) ?></span>
                                        </div>
                                        <h4 class="text-xs font-semibold text-slate-200 mt-1"><?= htmlspecialchars($m['subject']) ?></h4>
                                        <p class="text-[11px] text-slate-400 mt-0.5">
                                            <?= $m['mail_type'] === 'masuk' ? __t('dash.home.from_label', 'Dari:') : __t('dash.home.to_label', 'Tujuan:') ?> <strong class="text-slate-300"><?= htmlspecialchars($m['sender_or_recipient']) ?></strong>
                                            • <?= htmlspecialchars(__t('dash.home.date_label', 'Tgl:')) ?> <?= date('d M Y', strtotime($m['mail_date'])) ?>
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0 self-start sm:self-auto">
                                        <?php if ($m['mail_type'] === 'masuk'): ?>
                                            <a href="surat/disposition_print.php?id=<?= $m['id'] ?>" target="_blank" 
                                               class="rounded-xl border border-purple-500/30 bg-purple-500/10 hover:bg-purple-500/20 px-3 py-1.5 text-xs font-semibold text-purple-300 transition flex items-center gap-1.5">
                                                <i class="fa-solid fa-stamp text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.disposition', 'Disposisi')) ?>
                                            </a>
                                        <?php else: ?>
                                            <a href="surat/expedition_print.php?id=<?= $m['id'] ?>" target="_blank" 
                                               class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3 py-1.5 text-xs font-semibold text-emerald-300 transition flex items-center gap-1.5" title="<?= htmlspecialchars(__t('dash.home.print_expedition_receipt', 'Cetak Lembar Tanda Terima Ekspedisi'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-truck-fast text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.expedition', 'Ekspedisi')) ?>
                                            </a>
                                        <?php endif; ?>
                                        <a href="surat/archives.php" class="rounded-xl bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition">
                                            <?= htmlspecialchars(__t('dash.home.open_agenda', 'Buka Agenda')) ?>
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- TAB 4: PINJAM SARPRAS AKTIF -->
                <div id="tab_staf_sarpras" class="tab-panel-staf_tu space-y-4 hidden">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3.5 rounded-2xl bg-teal-500/10 border border-teal-500/20 text-xs text-teal-200">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="h-6 w-6 rounded-lg bg-teal-500/20 text-teal-400 flex items-center justify-center text-xs shrink-0"><i class="fa-solid fa-boxes-stacked"></i></span>
                            <span class="truncate"><?= htmlspecialchars(__t('dash.home.assets_on_loan_desc', 'Aset sarana & prasarana yang sedang dipinjam civitas akademika:')) ?></span>
                        </div>
                        <a href="sarpras/inventory.php" class="font-bold text-teal-300 hover:text-white flex items-center gap-1.5 transition self-start sm:self-auto shrink-0">
                            <span><?= htmlspecialchars(__t('dash.home.inventory_book', 'Buku Inventaris')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <?php if (empty($staf_active_loans)): ?>
                        <div class="py-10 px-6 text-center rounded-2xl bg-slate-900/40 border border-white/5 border-dashed flex flex-col items-center justify-center">
                            <div class="h-14 w-14 rounded-2xl bg-teal-500/10 border border-teal-500/20 text-teal-400 flex items-center justify-center text-2xl mb-3 shadow-lg shadow-teal-500/10">
                                <i class="fa-solid fa-boxes-stacked"></i>
                            </div>
                            <h4 class="text-sm font-bold text-white mb-1"><?= htmlspecialchars(__t('dash.home.all_assets_safe', 'Semua Aset Sarpras Aman di Tempat')) ?></h4>
                            <p class="text-xs text-slate-400 max-w-md mb-4"><?= htmlspecialchars(__t('dash.home.all_assets_safe_desc', 'Tidak ada barang inventaris, proyektor, atau perlengkapan sekolah yang sedang dipinjam saat ini.')) ?></p>
                            <div class="flex items-center justify-center gap-2.5">
                                <a href="sarpras/inventory.php" class="px-4 py-2 rounded-xl bg-teal-600 hover:bg-teal-500 text-white font-semibold transition text-xs shadow-md shadow-teal-500/20 flex items-center gap-1.5">
                                    <i class="fa-solid fa-list-check text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.open_facilities', 'Buka Sarana Prasarana')) ?>
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="space-y-2.5">
                            <?php foreach ($staf_active_loans as $l): ?>
                                <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:border-teal-500/25 transition">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($l['item_name']) ?></h4>
                                            <span class="font-mono text-[10px] px-2 py-0.5 rounded-full bg-slate-800 text-slate-300 border border-white/10">
                                                <?= htmlspecialchars($l['item_code']) ?>
                                            </span>
                                        </div>
                                        <p class="text-xs text-slate-400 mt-1">
                                            <?= htmlspecialchars(__t('dash.home.borrower_label', 'Peminjam:')) ?> <strong class="text-slate-200"><?= htmlspecialchars($l['borrower_name']) ?></strong> 
                                            (<?= htmlspecialchars($l['borrower_role'] ?? __t('dash.home.role_general', 'Umum')) ?>)
                                            • <?= htmlspecialchars(__t('dash.home.loan_date_label', 'Tgl Pinjam:')) ?> <?= date('d M Y', strtotime($l['loan_date'])) ?>
                                            • <?= htmlspecialchars(__t('dash.home.return_due_label', 'Batas Kembali:')) ?> <span class="text-amber-400 font-semibold"><?= date('d M Y', strtotime($l['expected_return_date'])) ?></span>
                                        </p>
                                    </div>
                                    <a href="sarpras/inventory.php" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-3.5 py-2 text-xs font-semibold text-white transition self-start sm:self-auto shrink-0 flex items-center gap-1.5 shadow-sm">
                                        <i class="fa-solid fa-rotate-left text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.action_return', 'Pengembalian')) ?>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- TAB 5: PENGAJUAN CUTI & IZIN GTK -->
                <div id="tab_staf_cuti" class="tab-panel-staf_tu space-y-4 hidden">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-200">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="h-6 w-6 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center text-xs shrink-0"><i class="fa-solid fa-calendar-check"></i></span>
                            <span class="truncate"><?= htmlspecialchars(__t('dash.home.staff_leave_desc', 'Pengajuan cuti dan izin guru/staf yang memerlukan persetujuan TU:')) ?></span>
                        </div>
                        <a href="presensi/staff_leave.php" class="font-bold text-amber-300 hover:text-white flex items-center gap-1.5 transition self-start sm:self-auto shrink-0">
                            <span><?= htmlspecialchars(__t('dash.home.full_leave_management', 'Manajemen Cuti Lengkap')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <?php if (empty($staf_pending_leaves_list)): ?>
                        <div class="py-10 px-6 text-center rounded-2xl bg-slate-900/40 border border-white/5 border-dashed flex flex-col items-center justify-center">
                            <div class="h-14 w-14 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-400 flex items-center justify-center text-2xl mb-3 shadow-lg shadow-emerald-500/10">
                                <i class="fa-solid fa-calendar-check"></i>
                            </div>
                            <h4 class="text-sm font-bold text-white mb-1"><?= htmlspecialchars(__t('dash.home.no_pending_leaves', 'Tidak Ada Pengajuan Cuti Menunggu')) ?></h4>
                            <p class="text-xs text-slate-400 max-w-md mb-4"><?= htmlspecialchars(__t('dash.home.no_pending_leaves_desc', 'Seluruh pengajuan izin dan cuti guru maupun tenaga kependidikan telah ditinjau dan disetujui.')) ?></p>
                            <div class="flex items-center justify-center gap-2.5">
                                <a href="presensi/staff_leave.php" class="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-semibold transition text-xs shadow-md shadow-amber-500/20 flex items-center gap-1.5">
                                    <i class="fa-solid fa-list-check text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.open_leave_summary', 'Buka Rekap Cuti')) ?>
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="space-y-2.5">
                            <?php foreach ($staf_pending_leaves_list as $sl): ?>
                                <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:border-amber-500/25 transition">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($sl['employee_name']) ?></h4>
                                            <span class="text-[10px] uppercase px-2 py-0.5 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30 font-semibold">
                                                <?= htmlspecialchars(__t('dash.home.leave_prefix', 'Cuti')) ?> <?= ucfirst($sl['leave_type']) ?>
                                            </span>
                                        </div>
                                        <p class="text-xs text-slate-400 mt-1">
                                            <?= date('d M Y', strtotime($sl['start_date'])) ?> <?= htmlspecialchars(__t('dash.home.date_range_sep', 's/d')) ?> <?= date('d M Y', strtotime($sl['end_date'])) ?> 
                                            (<strong><?= $sl['total_days'] ?></strong> <?= htmlspecialchars(__t('dash.home.days_unit', 'hari')) ?>) 
                                            • <?= htmlspecialchars($sl['reason']) ?>
                                        </p>
                                    </div>
                                    <a href="presensi/staff_leave.php" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-3.5 py-2 text-xs font-semibold text-white transition self-start sm:self-auto shrink-0 flex items-center gap-1.5 shadow-sm">
                                        <i class="fa-solid fa-check-to-slot text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.review_leave', 'Tinjau Cuti')) ?>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- TAB 6: TIKET KERUSAKAN FASILITAS & PERINGATAN ATK -->
                <div id="tab_staf_tiket" class="tab-panel-staf_tu space-y-5 hidden">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3.5 rounded-2xl bg-rose-500/10 border border-rose-500/20 text-xs text-rose-200">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="h-6 w-6 rounded-lg bg-rose-500/20 text-rose-400 flex items-center justify-center text-xs shrink-0"><i class="fa-solid fa-screwdriver-wrench"></i></span>
                            <span class="truncate"><?= htmlspecialchars(__t('dash.home.facility_maintenance_desc', 'Pemeliharaan fasilitas sekolah dan pemantauan stok ATK habis pakai:')) ?></span>
                        </div>
                        <a href="sarpras/maintenance_tickets.php" class="font-bold text-rose-300 hover:text-white flex items-center gap-1.5 transition self-start sm:self-auto shrink-0">
                            <span><?= htmlspecialchars(__t('dash.home.manage_facilities', 'Kelola Sarpras')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                        </a>
                    </div>

                    <!-- Sub 1: Tiket Kerusakan Fasilitas -->
                    <div>
                        <div class="flex items-center justify-between text-xs text-slate-400 mb-2.5">
                            <span class="font-bold text-white flex items-center gap-2">
                                <i class="fa-solid fa-wrench text-rose-400"></i> <?= htmlspecialchars(__t('dash.home.facility_tickets_title', 'Tiket Kerusakan Fasilitas Sekolah:')) ?>
                            </span>
                            <a href="sarpras/maintenance_tickets.php" class="font-semibold text-rose-400 hover:text-rose-300 flex items-center gap-1">
                                <span><?= htmlspecialchars(__t('dash.home.all_tickets', 'Semua Tiket')) ?></span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </a>
                        </div>
                        <?php if (empty($staf_open_tickets_list)): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/40 border border-white/5 text-center text-xs text-slate-400 flex items-center justify-center gap-2">
                                <i class="fa-solid fa-circle-check text-emerald-400"></i>
                                <span><?= htmlspecialchars(__t('dash.home.no_open_facility_tickets', 'Tidak ada tiket kerusakan fasilitas terbuka. Seluruh fasilitas sekolah dalam kondisi baik.')) ?></span>
                            </div>
                        <?php else: ?>
                            <div class="space-y-2">
                                <?php foreach ($staf_open_tickets_list as $tkt): ?>
                                    <div class="p-3.5 rounded-2xl bg-slate-900/60 border border-white/5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2 flex-wrap">
                                                <span class="font-mono text-[10px] text-rose-400 font-bold bg-rose-500/10 px-2 py-0.5 rounded-full border border-rose-500/20"><?= htmlspecialchars($tkt['ticket_code']) ?></span>
                                                <span class="text-xs font-bold text-white"><?= htmlspecialchars($tkt['facility_name']) ?></span>
                                                <span class="text-[10px] px-2 py-0.5 rounded-full bg-rose-500/10 text-rose-300 border border-rose-500/20 uppercase font-semibold"><?= $tkt['urgency'] ?></span>
                                            </div>
                                            <p class="text-[11px] text-slate-400 mt-1 line-clamp-1"><?= htmlspecialchars(__t('dash.home.location_label', 'Lokasi:')) ?> <?= htmlspecialchars($tkt['location']) ?> - <?= htmlspecialchars($tkt['issue_description']) ?></p>
                                        </div>
                                        <a href="sarpras/maintenance_tickets.php" class="px-3 py-1.5 rounded-xl bg-rose-600/20 hover:bg-rose-600/30 text-rose-300 border border-rose-500/30 text-xs font-semibold shrink-0 self-start sm:self-auto transition">
                                            <?= htmlspecialchars(__t('dash.home.follow_up', 'Tindak Lanjut →')) ?>
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Sub 2: Peringatan Stok ATK Kritis -->
                    <div>
                        <div class="flex items-center justify-between text-xs text-slate-400 mb-2.5">
                            <span class="font-bold text-white flex items-center gap-2">
                                <i class="fa-solid fa-triangle-exclamation text-amber-400"></i> <?= htmlspecialchars(__t('dash.home.atk_stock_warning_title', 'Peringatan Stok ATK / Habis Pakai Menipis:')) ?>
                            </span>
                            <a href="sarpras/consumables.php" class="font-semibold text-emerald-400 hover:text-emerald-300 flex items-center gap-1">
                                <span><?= htmlspecialchars(__t('dash.home.manage_atk', 'Kelola ATK')) ?></span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </a>
                        </div>
                        <?php if (empty($staf_low_stock_atk_list)): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/40 border border-white/5 text-center text-xs text-slate-400 flex items-center justify-center gap-2">
                                <i class="fa-solid fa-circle-check text-emerald-400"></i>
                                <span><?= htmlspecialchars(__t('dash.home.all_atk_safe', 'Semua persediaan ATK aman di atas batas stok minimum.')) ?></span>
                            </div>
                        <?php else: ?>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                <?php foreach ($staf_low_stock_atk_list as $atk): ?>
                                    <div class="p-3 rounded-2xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-between">
                                        <div class="min-w-0 pr-2">
                                            <div class="text-xs font-bold text-amber-200 truncate"><?= htmlspecialchars($atk['item_name']) ?></div>
                                            <div class="text-[10px] text-slate-400 font-mono"><?= htmlspecialchars($atk['item_code']) ?></div>
                                        </div>
                                        <div class="text-right shrink-0">
                                            <span class="text-xs font-extrabold text-rose-400"><?= $atk['current_stock'] ?></span>
                                            <span class="text-[10px] text-slate-400">/ min <?= $atk['min_stock'] ?> <?= htmlspecialchars($atk['unit']) ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div> <!-- End of Ruang Kerja Terpadu Card -->

            <!-- 2. Companion Card: Meja Pelayanan Terpadu Satu Pintu (PTSP) & Standar Administrasi TU -->
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5 pb-4 border-b border-white/5">
                    <div class="flex items-center gap-3">
                        <div class="h-10 w-10 rounded-2xl bg-teal-500/15 border border-teal-500/30 text-teal-400 flex items-center justify-center text-base shrink-0">
                            <i class="fa-solid fa-id-card-clip"></i>
                        </div>
                        <div>
                            <h4 class="text-sm font-bold text-white flex items-center gap-2">
                                <?= htmlspecialchars(__t('dash.home.ptsp_title', 'Meja Pelayanan Terpadu Satu Pintu (PTSP) & Administrasi')) ?>
                            </h4>
                            <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.ptsp_desc', 'Ringkasan operasional harian front office, buku register resmi, dan pelayanan publik sekolah.')) ?></p>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-xl bg-teal-500/10 border border-teal-500/20 text-teal-300 text-xs font-medium self-start sm:self-auto shrink-0 flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-teal-400"></span> <?= htmlspecialchars(__t('dash.home.counter_open', 'Loket Buka')) ?>
                    </span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-3 mb-5">
                    <!-- Stat 1: Buku Tamu Hari Ini -->
                    <a href="admin/guest_book.php" class="p-3.5 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-amber-500/30 transition group flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.visitors_today', 'Tamu Hari Ini')) ?></span>
                            <span class="h-7 w-7 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center text-xs group-hover:scale-110 transition"><i class="fa-solid fa-address-book"></i></span>
                        </div>
                        <div>
                            <div class="text-base font-bold text-white"><?= $staf_total_visitors_today ?> <span class="text-xs font-normal text-slate-400"><?= htmlspecialchars(__t('dash.home.visitors_unit', 'Tamu')) ?></span></div>
                            <div class="text-[11px] text-emerald-400 mt-0.5"><?= $staf_active_visitors_cnt ?> <?= htmlspecialchars(__t('dash.home.active_guests_at_school', 'tamu aktif di sekolah')) ?></div>
                        </div>
                    </a>

                    <!-- Stat 2: Register Nomor Surat -->
                    <a href="surat/letter_registry.php" class="p-3.5 rounded-2xl bg-cyan-950/30 border border-cyan-500/20 hover:border-cyan-400/40 transition group flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-[11px] font-semibold text-cyan-300 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.register_number', 'Register Nomor')) ?></span>
                            <span class="h-7 w-7 rounded-lg bg-cyan-500/20 text-cyan-400 flex items-center justify-center text-xs group-hover:scale-110 transition"><i class="fa-solid fa-hashtag"></i></span>
                        </div>
                        <div>
                            <div class="text-xs font-bold text-white"><?= htmlspecialchars(__t('dash.home.valid_number_logic', 'Logika Nomor Sah')) ?></div>
                            <div class="text-[11px] text-cyan-200/70 mt-0.5"><?= htmlspecialchars(__t('dash.home.classification_master', 'Master kode klasifikasi dinas')) ?></div>
                        </div>
                    </a>

                    <!-- Stat 3: Pesan Tamu & Kontak -->
                    <a href="admin/contact_messages.php" class="p-3.5 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-teal-500/30 transition group flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.contact_messages_label', 'Pesan Kontak')) ?></span>
                            <span class="h-7 w-7 rounded-lg bg-teal-500/20 text-teal-400 flex items-center justify-center text-xs group-hover:scale-110 transition"><i class="fa-solid fa-comments"></i></span>
                        </div>
                        <div>
                            <div class="text-base font-bold text-white"><?= $staf_unread_contacts_cnt ?> <span class="text-xs font-normal text-slate-400"><?= htmlspecialchars(__t('dash.home.new_suffix', 'Baru')) ?></span></div>
                            <div class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.website_questions_incoming', 'Pertanyaan website masuk')) ?></div>
                        </div>
                    </a>

                    <!-- Stat 4: Aset Dipinjam -->
                    <a href="sarpras/inventory.php" class="p-3.5 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-indigo-500/30 transition group flex flex-col justify-between">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.loan_assets', 'Pinjam Sarpras')) ?></span>
                            <span class="h-7 w-7 rounded-lg bg-indigo-500/20 text-indigo-400 flex items-center justify-center text-xs group-hover:scale-110 transition"><i class="fa-solid fa-boxes-stacked"></i></span>
                        </div>
                        <div>
                            <div class="text-base font-bold text-white"><?= $staf_active_loans_cnt ?> <span class="text-xs font-normal text-slate-400"><?= htmlspecialchars(__t('dash.home.unit_label', 'Unit')) ?></span></div>
                            <div class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.inventory_items_on_loan', 'Barang inventaris dipinjam')) ?></div>
                        </div>
                    </a>
                </div>

                <!-- Baris Tombol Aksi Cepat PTSP -->
                <div class="flex flex-wrap items-center gap-2 pt-3 border-t border-white/5 text-xs">
                    <span class="text-slate-400 font-semibold mr-1 flex items-center gap-1.5">
                        <i class="fa-solid fa-bolt text-amber-400"></i> <?= htmlspecialchars(__t('dash.home.quick_actions_label', 'Aksi Cepat:')) ?>
                    </span>
                    <a href="admin/guest_book.php" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-white font-medium transition flex items-center gap-1.5 border border-white/10">
                        <i class="fa-solid fa-user-plus text-amber-400 text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.record_guest', 'Catat Tamu')) ?>
                    </a>
                    <a href="surat/letter_registry.php" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-white font-medium transition flex items-center gap-1.5 border border-white/10">
                        <i class="fa-solid fa-barcode text-cyan-400 text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.register_number_action', 'Registrasi Nomor')) ?>
                    </a>
                    <a href="surat/expedition_print.php" target="_blank" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-white font-medium transition flex items-center gap-1.5 border border-white/10">
                        <i class="fa-solid fa-truck-fast text-emerald-400 text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.print_expedition', 'Cetak Ekspedisi')) ?>
                    </a>
                    <a href="sarpras/kir_print.php" target="_blank" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-white font-medium transition flex items-center gap-1.5 border border-white/10">
                        <i class="fa-solid fa-clipboard-list text-teal-400 text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.print_room_kir', 'Cetak KIR Ruang')) ?>
                    </a>
                    <a href="admin/student_monthly_report.php" class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 hover:text-white font-medium transition flex items-center gap-1.5 border border-white/10">
                        <i class="fa-solid fa-file-invoice text-blue-400 text-[11px]"></i> <?= htmlspecialchars(__t('dash.home.monthly_report', 'Laporan Bulanan')) ?>
                    </a>
                </div>
            </div>
        </div>

        <!-- Sidebar Kanan Staf: Pintasan Cepat Layanan & Kontak -->
        <div class="space-y-6">
            <!-- Kartu Akses Cepat Staf TU -->
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
                <div class="flex items-center justify-between mb-4 pb-3 border-b border-white/5">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-bolt text-amber-400"></i> <?= htmlspecialchars(__t('dash.home.tu_service_shortcuts', 'Pintasan Layanan TU')) ?>
                    </h3>
                    <span class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-white/10 text-slate-300">17 <?= htmlspecialchars(__t('dash.home.modules_unit', 'Modul')) ?></span>
                </div>
                <div class="space-y-2 text-xs max-h-[660px] overflow-y-auto custom-scrollbar pr-1">
                    <a href="admin/guest_book.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-amber-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center text-xs"><i class="fa-solid fa-address-book"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-amber-400 transition"><?= htmlspecialchars(__t('dash.home.sc_guest_book', 'Buku Tamu Kedinasan')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_guest_book_desc', 'Front Office Resepsionis & PTSP')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="sarpras/inventory_labels.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-purple-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-purple-500/20 text-purple-400 flex items-center justify-center text-xs"><i class="fa-solid fa-qrcode"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-purple-400 transition"><?= htmlspecialchars(__t('dash.home.sc_asset_labels', 'Cetak Label QR Aset')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_asset_labels_desc', 'Stiker Inventaris Barang Sarpras')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="presensi/attendance_report.php?type=gtk" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-emerald-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center text-xs"><i class="fa-solid fa-clipboard-user"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-emerald-400 transition"><?= htmlspecialchars(__t('dash.home.sc_attendance_recap', 'Rekap Presensi Pegawai')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_attendance_recap_desc', 'Laporan Bulanan Guru & Staf (GTK)')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="surat/archives.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-blue-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-blue-500/20 text-blue-400 flex items-center justify-center text-xs"><i class="fa-solid fa-box-archive"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-blue-400 transition"><?= htmlspecialchars(__t('dash.home.letter_agenda_book', 'Buku Agenda Surat')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_archive_desc', 'Arsip Masuk/Keluar & Disposisi')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="surat/letter_registry.php" class="p-3 rounded-2xl bg-cyan-950/40 border border-cyan-500/30 hover:border-cyan-400 hover:bg-cyan-900/40 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-cyan-500/20 text-cyan-400 flex items-center justify-center text-xs"><i class="fa-solid fa-hashtag"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-cyan-300 transition flex items-center gap-1.5">
                                    <span><?= htmlspecialchars(__t('dash.home.sc_letter_register_full', 'Buku Register Nomor Surat')) ?></span>
                                    <span class="text-[9px] px-1.5 py-0.2 rounded bg-cyan-500/20 text-cyan-300 font-mono font-bold"><?= htmlspecialchars(__t('dash.home.master_badge', 'Master')) ?></span>
                                </div>
                                <div class="text-[10px] text-cyan-200/70"><?= htmlspecialchars(__t('dash.home.sc_letter_register_full_desc', 'Kelola Nomor Semua Dokumen & Logika Sah')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-cyan-400 group-hover:text-white transition"></i>
                    </a>

                    <a href="surat/expedition_print.php" target="_blank" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-emerald-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center text-xs"><i class="fa-solid fa-truck-fast"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-emerald-400 transition"><?= htmlspecialchars(__t('dash.home.sc_expedition', 'Buku Ekspedisi Surat')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_expedition_desc', 'Tanda Terima Surat Keluar Eksternal')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-arrow-up-right-from-square text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="sarpras/kir_print.php" target="_blank" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-teal-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-teal-500/20 text-teal-400 flex items-center justify-center text-xs"><i class="fa-solid fa-clipboard-list"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-teal-400 transition"><?= htmlspecialchars(__t('dash.home.sc_room_kir', 'Cetak KIR Ruangan')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_room_kir_desc', 'Kartu Inventaris Kelas / Lab / Kantor')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-arrow-up-right-from-square text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="admin/klapper.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-violet-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-violet-500/20 text-violet-400 flex items-center justify-center text-xs"><i class="fa-solid fa-arrow-down-a-z"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-violet-400 transition"><?= htmlspecialchars(__t('dash.home.sc_student_index', 'Buku Klapper Kesiswaan')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_student_index_desc', 'Indeks A–Z & NISN Siswa Aktif')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="admin/student_monthly_report.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-blue-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-blue-500/20 text-blue-400 flex items-center justify-center text-xs"><i class="fa-solid fa-chart-pie"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-blue-400 transition"><?= htmlspecialchars(__t('dash.home.sc_student_report', 'Laporan Keadaan Siswa')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_student_report_desc', 'Form 1 Bulanan Dinas Pendidikan')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="admin/duk_gtk.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-amber-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center text-xs"><i class="fa-solid fa-id-badge"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-amber-400 transition"><?= htmlspecialchars(__t('dash.home.sc_personnel', 'DUK Kepegawaian GTK')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_personnel_desc', 'Urut Kepangkatan & Golongan Guru')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="presensi/staff_leave.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-amber-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-amber-500/20 text-amber-400 flex items-center justify-center text-xs"><i class="fa-solid fa-calendar-check"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-amber-400 transition"><?= htmlspecialchars(__t('dash.home.sc_leave_management', 'Manajemen Cuti GTK')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_leave_management_desc', 'Persetujuan & Surat Cuti BKN')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="surat/sppd.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-blue-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-blue-500/20 text-blue-400 flex items-center justify-center text-xs"><i class="fa-solid fa-briefcase"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-blue-400 transition"><?= htmlspecialchars(__t('dash.home.sc_travel', 'SPPD & Perjalanan Dinas')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_travel_desc', 'Penerbitan Surat Tugas & SBM')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="admin/student_master_book.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-indigo-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-indigo-500/20 text-indigo-400 flex items-center justify-center text-xs"><i class="fa-solid fa-address-book"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-indigo-400 transition"><?= htmlspecialchars(__t('dash.home.sc_student_master', 'Buku Induk Peserta Didik')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_student_master_desc', 'Master Profil Siswa & Cetak')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="admin/student_mutation.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-teal-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-teal-500/20 text-teal-400 flex items-center justify-center text-xs"><i class="fa-solid fa-right-left"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-teal-400 transition"><?= htmlspecialchars(__t('dash.home.sc_mutation', 'Buku Mutasi Siswa')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_mutation_desc', 'Pindah Masuk & Keluar Sekolah')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="admin/student_aid.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-purple-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-purple-500/20 text-purple-400 flex items-center justify-center text-xs"><i class="fa-solid fa-hand-holding-dollar"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-purple-400 transition"><?= htmlspecialchars(__t('dash.home.sc_aid', 'Bantuan Kesiswaan / PIP')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_aid_desc', 'Pencairan & Rekening SimPel')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="sarpras/consumables.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-emerald-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center text-xs"><i class="fa-solid fa-box-open"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-emerald-400 transition"><?= htmlspecialchars(__t('dash.home.sc_consumables', 'Barang Habis Pakai / ATK')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_consumables_desc', 'Pencatatan Masuk & Keluar ATK')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>

                    <a href="sarpras/maintenance_tickets.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-rose-500/30 hover:bg-slate-900 flex items-center justify-between text-slate-200 transition group">
                        <div class="flex items-center gap-2.5">
                            <span class="h-7 w-7 rounded-lg bg-rose-500/20 text-rose-400 flex items-center justify-center text-xs"><i class="fa-solid fa-wrench"></i></span>
                            <div>
                                <div class="font-bold text-white group-hover:text-rose-400 transition"><?= htmlspecialchars(__t('dash.home.sc_facility_ticket', 'Tiket Kerusakan Fasilitas')) ?></div>
                                <div class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.sc_facility_ticket_desc', 'Helpdesk Sarana & Teknisi')) ?></div>
                            </div>
                        </div>
                        <i class="fa-solid fa-chevron-right text-[10px] text-slate-500 group-hover:text-white transition"></i>
                    </a>
                </div>
            </div>

            <!-- Kartu Pesan Tamu & Live Chat Respon -->
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-headset text-teal-400"></i> <?= htmlspecialchars(__t('dash.home.help_guest_title', 'Layanan Bantuan & Tamu')) ?>
                    </h3>
                    <?php if ($staf_unread_contacts_cnt > 0): ?>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500 text-slate-950">
                            <?= $staf_unread_contacts_cnt ?> <?= htmlspecialchars(__t('dash.home.new_messages', 'Pesan Baru')) ?>
                        </span>
                    <?php endif; ?>
                </div>
                <p class="text-xs text-slate-400 mb-4"><?= htmlspecialchars(__t('dash.home.monitor_visitor_questions', 'Pantau pertanyaan pengunjung website, wali murid, dan live chat operator.')) ?></p>
                <div class="grid grid-cols-2 gap-2 text-xs">
                    <a href="admin/contact_messages.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-amber-500/30 text-center transition">
                        <i class="fa-solid fa-envelope-open-text text-amber-400 text-base block mb-1"></i>
                        <span class="font-bold text-white block"><?= htmlspecialchars(__t('dash.home.contact_messages_label', 'Pesan Kontak')) ?></span>
                        <span class="text-[10px] text-slate-400"><?= $staf_unread_contacts_cnt ?> <?= htmlspecialchars(__t('dash.home.waiting_short', 'Menunggu')) ?></span>
                    </a>
                    <a href="admin/live_chat.php" class="p-3 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-teal-500/30 text-center transition">
                        <i class="fa-solid fa-comments text-teal-400 text-base block mb-1"></i>
                        <span class="font-bold text-white block"><?= htmlspecialchars(__t('dash.home.live_chat_incoming', 'Live Chat Masuk')) ?></span>
                        <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('dash.home.open_chat_session', 'Buka Sesi Chat →')) ?></span>
                    </a>
                </div>
            </div>
        </div>
    </div>

<!-- ========================================================= -->
<!-- 3. TAMPILAN KHUSUS: GURU -->
<!-- ========================================================= -->
<?php elseif ($user_role === 'guru'): ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Ruang Kerja KBM & Pembelajaran Guru (Sistem Tab Cerdas) -->
        <div class="lg:col-span-2 rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-6 pb-4 border-b border-white/5">
                <div>
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-layer-group text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.teacher_kbm_title', 'Ruang Kerja KBM Guru')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.teacher_kbm_desc', 'Kelola penugasan, paket ujian CBT, dan jadwal mengajar hari ini.')) ?></p>
                </div>
                
                <!-- Tab Navigation Pills -->
                <div class="inline-flex p-1 rounded-2xl bg-slate-950/80 border border-white/10 text-xs font-semibold self-start sm:self-auto overflow-x-auto max-w-full">
                    <button type="button" onclick="switchDashboardTab('guru_kbm', 'tab_guru_tugas', this)" 
                            class="tab-btn-guru_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 bg-blue-600 text-white shadow-md shadow-blue-500/20 cursor-pointer" 
                            data-tab-group="guru_kbm" data-tab-target="tab_guru_tugas">
                        <i class="fa-solid fa-book-open"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_assignments', 'Tugas')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/20 text-white"><?= count($my_assignments) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('guru_kbm', 'tab_guru_ujian', this)" 
                            class="tab-btn-guru_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer" 
                            data-tab-group="guru_kbm" data-tab-target="tab_guru_ujian">
                        <i class="fa-solid fa-file-pen"></i>
                        <span><?= htmlspecialchars(__t('dash.home.cbt_exam_stat', 'Ujian CBT')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($my_exams) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('guru_kbm', 'tab_guru_jadwal', this)" 
                            class="tab-btn-guru_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer" 
                            data-tab-group="guru_kbm" data-tab-target="tab_guru_jadwal">
                        <i class="fa-solid fa-calendar-day"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_today_schedule', 'Jadwal Hari Ini')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($dash_today_schedules) ?></span>
                    </button>
                </div>
            </div>

            <!-- TAB 1: TUGAS PEMBELAJARAN GURU -->
            <div id="tab_guru_tugas" class="tab-panel-guru_kbm space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.active_assignments_desc', 'Daftar tugas yang sedang aktif dan dikerjakan siswa:')) ?></span>
                    <a href="akademik/assignments.php" class="font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.manage_assignments_link', 'Kelola Tugas')) ?></span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($my_assignments)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-clipboard-check text-2xl text-slate-600 mb-1"></i>
                        <span><?= htmlspecialchars(__t('dash.home.no_active_assignments_teacher', 'Anda belum membuat tugas pelajaran aktif.')) ?></span>
                        <a href="akademik/assignments.php" class="mt-2 px-3 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white font-semibold transition text-xs">
                            <i class="fa-solid fa-plus mr-1"></i> <?= htmlspecialchars(__t('dash.home.create_new_assignment', 'Buat Tugas Baru')) ?>
                        </a>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($my_assignments as $asg): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex items-center justify-between gap-4">
                                <div>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-semibold border border-emerald-500/30 bg-emerald-500/10 text-emerald-300 mb-1 inline-block">
                                        <?= htmlspecialchars($asg['subject']) ?>
                                    </span>
                                    <h4 class="text-sm font-semibold text-white"><?= htmlspecialchars($asg['title']) ?></h4>
                                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.submission_deadline', 'Batas Pengumpulan:')) ?> <strong class="text-amber-300"><?= date('d M Y', strtotime($asg['due_date'])) ?></strong></p>
                                </div>
                                <a href="akademik/assignments.php" class="px-3 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 text-xs font-semibold text-blue-400 hover:text-blue-300 transition shrink-0">
                                    <?= htmlspecialchars(__t('dash.home.detail_and_grade', 'Detail & Nilai →')) ?>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: PAKET UJIAN CBT GURU -->
            <div id="tab_guru_ujian" class="tab-panel-guru_kbm hidden space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.exams_desc_teacher', 'Asesmen UTS, UKK, Ujian Harian, & Latihan Siswa:')) ?></span>
                    <a href="Modul-ujian/exams.php" class="font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.open_all', 'Buka Semua')) ?> (<?= count($my_exams) ?>)</span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($my_exams)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-file-circle-plus text-2xl text-slate-600 mb-1"></i>
                        <span><?= htmlspecialchars(__t('dash.home.no_exam_packages', 'Anda belum membuat paket ujian atau latihan CBT.')) ?></span>
                        <a href="Modul-ujian/exams.php" class="mt-2 px-3 py-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white font-semibold transition text-xs">
                            <i class="fa-solid fa-plus mr-1"></i> <?= htmlspecialchars(__t('dash.home.create_exam_practice', 'Buat Ujian / Latihan')) ?>
                        </a>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($my_exams as $ex): 
                            $c_info = EXAM_CATEGORIES[$ex['category']] ?? ['label' => $ex['category'], 'badge' => 'border-slate-500 bg-slate-500/10 text-slate-300', 'icon' => '<i class="fa-solid fa-file-pen"></i>'];
                        ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div>
                                    <div class="flex items-center gap-2 mb-1">
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border <?= $c_info['badge'] ?>">
                                            <?= $c_info['icon'] ?> <?= htmlspecialchars($c_info['label']) ?>
                                        </span>
                                        <span class="text-xs font-semibold text-blue-400"><?= htmlspecialchars($ex['subject']) ?></span>
                                    </div>
                                    <h4 class="text-sm font-semibold text-white"><?= htmlspecialchars($ex['title']) ?></h4>
                                    <p class="text-xs text-slate-400 mt-0.5">
                                        <?= htmlspecialchars(__t('dash.home.questions_prefix', 'Soal:')) ?> <strong class="text-slate-200"><?= $ex['q_count'] ?></strong> <?= htmlspecialchars(__t('dash.home.items_unit', 'butir')) ?> • 
                                        <?= htmlspecialchars(__t('dash.home.participants_prefix', 'Peserta:')) ?> <strong class="text-emerald-400"><?= $ex['sub_count'] ?></strong> <?= htmlspecialchars(__t('dash.home.students_unit', 'siswa')) ?> • KKM: <?= $ex['passing_grade'] ?>
                                    </p>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <a href="Modul-ujian/exam_questions.php?id=<?= $ex['id'] ?>" class="rounded-xl bg-white/10 hover:bg-white/20 px-3 py-1.5 text-xs font-semibold text-white transition">
                                        <i class="fa-solid fa-list-ol mr-1"></i> <?= htmlspecialchars(__t('dash.home.questions_label', 'Soal')) ?> (<?= $ex['q_count'] ?>)
                                    </a>
                                    <a href="Modul-ujian/exam_results.php?id=<?= $ex['id'] ?>" class="rounded-xl bg-blue-600/20 hover:bg-blue-600/30 border border-blue-500/30 px-3 py-1.5 text-xs font-semibold text-blue-300 transition">
                                        <i class="fa-solid fa-chart-simple mr-1"></i> <?= htmlspecialchars(__t('dash.home.grades_label', 'Nilai')) ?> (<?= $ex['sub_count'] ?>)
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: JADWAL MENGAJAR HARI INI GURU -->
            <div id="tab_guru_jadwal" class="tab-panel-guru_kbm hidden space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.teaching_schedule_on', 'Jadwal mengajar kelas pada hari')) ?> <strong><?= $today_id_name ?></strong>:</span>
                    <a href="akademik/timetable.php" class="font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.full_schedule', 'Lihat Jadwal Lengkap')) ?></span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($dash_today_schedules)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-mug-hot text-2xl text-slate-600 mb-1"></i>
                        <span><?= htmlspecialchars(__t('dash.home.no_teaching_schedule', 'Tidak ada jadwal mengajar pada hari')) ?> <strong><?= $today_id_name ?></strong>.</span>
                        <p class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('dash.home.free_time_tip', 'Anda dapat memanfaatkan waktu untuk menyusun RPP atau memeriksa tugas siswa.')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($dash_today_schedules as $sch): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div class="flex items-center gap-3.5">
                                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-blue-500/15 text-blue-400 shrink-0 text-base">
                                        <i class="fa-solid fa-chalkboard-user"></i>
                                    </span>
                                    <div>
                                        <div class="flex items-center gap-2 mb-0.5">
                                            <span class="text-xs font-bold px-2 py-0.5 rounded-md bg-blue-500/20 text-blue-300 border border-blue-500/30">
                                                <?= htmlspecialchars($sch['class_name'] ?? __t('dash.home.class_fallback', 'Kelas')) ?>
                                            </span>
                                            <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($sch['subject'] ?? __t('dash.home.subject_fallback', 'Pelajaran')) ?></h4>
                                        </div>
                                        <p class="text-xs text-slate-400">
                                            <i class="fa-solid fa-clock text-slate-500 mr-1"></i>
                                            <?= substr($sch['start_time'], 0, 5) ?> - <?= substr($sch['end_time'], 0, 5) ?> WIB
                                            <?php if (!empty($sch['room'])): ?>
                                                • <i class="fa-solid fa-location-dot text-slate-500 mr-1"></i> <?= htmlspecialchars(__t('dash.home.room_label', 'Ruang:')) ?> <?= htmlspecialchars($sch['room']) ?>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                </div>
                                <div class="shrink-0 flex items-center gap-2">
                                    <a href="akademik/journal.php?class_id=<?= $sch['class_id'] ?>" class="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold transition flex items-center gap-1.5 shadow-md shadow-emerald-600/20">
                                        <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('dash.home.fill_journal', 'Isi Jurnal')) ?>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pengumuman untuk Guru -->
        <div class="space-y-6">
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <h3 class="text-base font-bold text-white mb-2 flex items-center gap-2">
                    <i class="fa-solid fa-bolt text-amber-400"></i> <?= htmlspecialchars(__t('dash.home.teacher_shortcuts', 'Pintasan Cepat Guru')) ?>
                </h3>
                <p class="text-xs text-slate-400 mb-4"><?= htmlspecialchars(__t('dash.home.teacher_shortcuts_desc', 'Buat soal ujian formal atau latihan harian/mingguan untuk siswa.')) ?></p>
                <div class="space-y-2.5">
                    <a href="Modul-ujian/exams.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-center text-xs font-semibold text-white shadow-lg shadow-blue-500/25 transition">
                        <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('dash.home.create_exam_practice_new', 'Buat Ujian / Latihan Baru')) ?>
                    </a>
                    <a href="akademik/assignments.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/30 text-center text-xs font-semibold text-emerald-300 transition">
                        <i class="fa-solid fa-book-open"></i> <?= htmlspecialchars(__t('dash.home.create_study_assignment', 'Buat Tugas Belajar')) ?>
                    </a>
                    <a href="akademik/gradebook.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-amber-600/20 hover:bg-amber-600/30 border border-amber-500/30 text-center text-xs font-semibold text-amber-300 transition">
                        <i class="fa-solid fa-chart-column"></i> <?= htmlspecialchars(__t('dash.home.combined_grade_summary', 'Rekap Nilai Gabungan')) ?>
                    </a>
                </div>
            </div>

            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <h3 class="text-base font-bold text-white mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-bullhorn text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.latest_teacher_announcements', 'Pengumuman Guru Terkini')) ?>
                </h3>
                <div class="space-y-3">
                    <?php foreach ($latest_announcements as $an): 
                        $an_cat = ANNOUNCEMENT_CATEGORIES[$an['category'] ?? 'umum'] ?? ANNOUNCEMENT_CATEGORIES['umum'];
                    ?>
                        <div class="p-3 rounded-xl bg-slate-900/60 border <?= !empty($an['is_pinned']) ? 'border-amber-500/30' : 'border-white/5' ?>">
                            <div class="flex items-center gap-1.5 mb-1">
                                <?php if (!empty($an['is_pinned'])): ?><span class="text-[10px] text-amber-400"><i class="fa-solid fa-thumbtack"></i></span><?php endif; ?>
                                <span class="rounded px-1 py-0.5 text-[9px] font-semibold <?= $an_cat['badge'] ?>"><?= $an_cat['icon'] ?></span>
                                <h4 class="text-xs font-bold text-white truncate"><?= htmlspecialchars($an['title']) ?></h4>
                                <?php if (!empty($an['attachment_url'])): ?><span class="text-[10px] text-slate-400 ml-auto"><i class="fa-solid fa-paperclip"></i></span><?php endif; ?>
                            </div>
                            <p class="text-[11px] text-slate-400 line-clamp-2"><?= htmlspecialchars($an['content']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

<!-- ========================================================= -->
<!-- 4. TAMPILAN KHUSUS: ORANG TUA -->
<!-- ========================================================= -->
<?php elseif ($user_role === 'orang_tua'): ?>

    <?php if ($linked_child): ?>
        <!-- Profil Siswa yang Dipantau -->
        <div class="mb-6 rounded-3xl border border-indigo-500/30 bg-gradient-to-r from-indigo-950/40 via-slate-900/60 to-purple-950/30 p-6 backdrop-blur flex flex-col md:flex-row md:items-center justify-between gap-5 shadow-xl">
            <div class="flex items-center gap-4">
                <div class="h-14 w-14 rounded-2xl bg-indigo-500/20 border border-indigo-500/40 flex items-center justify-center text-2xl text-indigo-400 shadow-inner">
                    <i class="fa-solid fa-user-graduate"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 mb-1">
                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border border-indigo-500/30 bg-indigo-500/20 text-indigo-300">
                            <?= htmlspecialchars(__t('dash.home.carded_student_badge', 'Siswa Binaan')) ?>
                        </span>
                        <span class="text-xs text-slate-400 font-mono">NISN: <?= htmlspecialchars($linked_child['nisn'] ?? '3271012345') ?></span>
                    </div>
                    <h3 class="text-xl font-black text-white"><?= htmlspecialchars($linked_child['name']) ?></h3>
                    <p class="text-xs text-slate-300 mt-0.5">
                        <?= htmlspecialchars(__t('dash.home.class_label', 'Kelas:')) ?> <strong class="text-indigo-400"><?= htmlspecialchars($linked_child['class_name'] ?? 'X PPLG 1') ?></strong>
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                <a href="akademik/report_card.php?student_id=<?= $linked_child['id'] ?>" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2">
                    <i class="fa-solid fa-chart-line"></i> <?= htmlspecialchars(__t('dash.home.child_digital_report', 'Rapor Digital Anak')) ?>
                </a>
                <a href="Modul-ujian/exam_card.php?student_id=<?= $linked_child['id'] ?>" class="rounded-xl border border-purple-500/30 bg-purple-500/15 hover:bg-purple-500/25 text-purple-300 px-4 py-2.5 text-xs font-bold transition flex items-center gap-2">
                    <i class="fa-solid fa-id-card"></i> <?= htmlspecialchars(__t('dash.home.exam_participant_card', 'Kartu Peserta Ujian')) ?>
                </a>
                <a href="presensi/attendance.php" class="rounded-xl border border-emerald-500/30 bg-emerald-500/15 hover:bg-emerald-500/25 text-emerald-300 px-4 py-2.5 text-xs font-bold transition flex items-center gap-2">
                    <i class="fa-solid fa-calendar-check"></i> <?= htmlspecialchars(__t('dash.home.attendance_history', 'Riwayat Presensi')) ?>
                </a>
            </div>
        </div>

        <!-- ========================================================= -->
        <!-- WIDGET INTEGRASI FASE 3: STUDENT 360° EXECUTIVE RADAR -->
        <!-- ========================================================= -->
        <div class="mb-6 rounded-3xl border border-white/10 bg-slate-900/60 p-5 sm:p-6 backdrop-blur-xl shadow-xl">
            <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-4">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-500/20 text-indigo-400 text-sm font-bold border border-indigo-500/30">
                        <i class="fa-solid fa-compass"></i>
                    </span>
                    <div>
                        <h3 class="text-sm sm:text-base font-bold text-white flex items-center gap-2">
                            <?= htmlspecialchars(__t('dash.home.student_radar_title', 'Student 360° Executive Radar')) ?>
                            <span class="rounded-full bg-indigo-500/15 border border-indigo-500/30 px-2 py-0.5 text-[10px] text-indigo-300 font-bold uppercase tracking-wider"><?= htmlspecialchars(__t('dash.home.integrated_monitoring', 'Pemantauan Terpadu')) ?></span>
                        </h3>
                        <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.home.student_radar_desc', 'Ringkasan indikator kunci aktivitas ananda hari ini dalam satu tampilan.')) ?></p>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <!-- 1. Presensi Hari Ini -->
                <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-4 flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between text-xs text-slate-400 mb-1.5">
                            <span class="font-semibold flex items-center gap-1.5"><i class="fa-solid fa-clock text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.attendance_today', 'Presensi Hari Ini')) ?></span>
                            <span class="font-mono text-[10px]"><?= date('d M') ?></span>
                        </div>
                        <?php if ($child_today_att): 
                            $c_st = $child_today_att['status'];
                            $badge_color = ($c_st === 'hadir') ? 'text-emerald-400' : (($c_st === 'alpa') ? 'text-rose-400' : 'text-amber-400');
                        ?>
                            <p class="text-base font-extrabold <?= $badge_color ?> uppercase mt-1">
                                <?= $c_st === 'hadir' ? __t('dash.home.present_at_school', 'Hadir di Sekolah') : strtoupper($c_st) ?>
                            </p>
                            <p class="text-[11px] text-slate-400 mt-0.5 italic"><?= htmlspecialchars($child_today_att['notes'] ?: __t('dash.home.attendance_recorded_note', 'Tercatat pada sistem presensi')) ?></p>
                        <?php else: ?>
                            <p class="text-base font-extrabold text-slate-400 mt-1"><?= htmlspecialchars(__t('dash.home.not_recorded_yet', 'Belum Terdata')) ?></p>
                            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('dash.home.awaiting_homeroom_input', 'Menunggu input wali kelas / scan QR')) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="mt-3 pt-2 border-t border-white/5">
                        <a href="presensi/attendance.php" class="text-[11px] text-blue-400 hover:text-blue-300 font-semibold flex items-center justify-between">
                            <span><?= htmlspecialchars(__t('dash.home.recap_label', 'Rekap:')) ?> <?= $my_attendance_stats['rate'] ?>% <?= htmlspecialchars(__t('dash.home.present_suffix', 'Hadir')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[9px]"></i>
                        </a>
                    </div>
                </div>

                <!-- 2. Tagihan SPP & Keuangan -->
                <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-4 flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between text-xs text-slate-400 mb-1.5">
                            <span class="font-semibold flex items-center gap-1.5"><i class="fa-solid fa-wallet text-emerald-400"></i> <?= htmlspecialchars(__t('dash.home.finance_spp', 'Keuangan (SPP)')) ?></span>
                            <i class="fa-solid <?= $child_total_unpaid == 0 ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-amber-400' ?>"></i>
                        </div>
                        <?php if ($child_total_unpaid == 0): ?>
                            <p class="text-base font-extrabold text-emerald-400 mt-1"><?= htmlspecialchars(__t('dash.home.paid_nihil', 'Lunas (Nihil)')) ?></p>
                            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.no_fee_arrears', 'Tidak ada tunggakan iuran')) ?></p>
                        <?php else: ?>
                            <p class="text-base font-extrabold text-rose-400 mt-1 font-mono">Rp <?= number_format($child_total_unpaid, 0, ',', '.') ?></p>
                            <p class="text-[11px] text-amber-300/80 mt-0.5"><?= $child_unpaid_count ?> <?= htmlspecialchars(__t('dash.home.bills_unpaid_suffix', 'tagihan belum lunas')) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="mt-3 pt-2 border-t border-white/5">
                        <a href="keuangan/payments.php" class="text-[11px] text-emerald-400 hover:text-emerald-300 font-semibold flex items-center justify-between">
                            <span><?= $child_total_unpaid > 0 ? __t('dash.home.pay_online_now', 'Bayar Online Sekarang') : __t('dash.home.payment_history', 'Riwayat Pembayaran') ?></span>
                            <i class="fa-solid fa-arrow-right text-[9px]"></i>
                        </a>
                    </div>
                </div>

                <!-- 3. Rekam Karakter & BK -->
                <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-4 flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between text-xs text-slate-400 mb-1.5">
                            <span class="font-semibold flex items-center gap-1.5"><i class="fa-solid fa-handshake-angle text-purple-400"></i> <?= htmlspecialchars(__t('dash.home.discipline_bk', 'Kedisiplinan BK')) ?></span>
                            <span class="font-mono text-[10px]"><?= $child_bk_points ?> <?= htmlspecialchars(__t('dash.home.points_unit', 'Poin')) ?></span>
                        </div>
                        <?php if ($child_bk_points == 0): ?>
                            <p class="text-base font-extrabold text-purple-300 mt-1"><?= htmlspecialchars(__t('dash.home.very_good', 'Sangat Baik')) ?></p>
                            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.zero_violations', '0 Catatan Pelanggaran')) ?></p>
                        <?php else: ?>
                            <p class="text-base font-extrabold text-amber-400 mt-1"><?= $child_bk_points ?> <?= htmlspecialchars(__t('dash.home.points_sanction', 'Poin Sanksi')) ?></p>
                            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.needs_guidance', 'Perlu perhatian pembinaan')) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="mt-3 pt-2 border-t border-white/5">
                        <a href="bk/counseling.php" class="text-[11px] text-purple-400 hover:text-purple-300 font-semibold flex items-center justify-between">
                            <span><?= htmlspecialchars(__t('dash.home.view_bk_notes', 'Lihat Catatan BK')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[9px]"></i>
                        </a>
                    </div>
                </div>

                <!-- 4. Peminjaman Perpustakaan -->
                <div class="rounded-2xl border border-white/5 bg-slate-950/60 p-4 flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between text-xs text-slate-400 mb-1.5">
                            <span class="font-semibold flex items-center gap-1.5"><i class="fa-solid fa-book text-cyan-400"></i> <?= htmlspecialchars(__t('dash.home.library_card_label', 'Perpustakaan')) ?></span>
                            <span class="font-mono text-[10px]"><?= $child_active_loans_count ?> <?= htmlspecialchars(__t('dash.home.books_unit', 'Buku')) ?></span>
                        </div>
                        <?php if ($child_active_loans_count == 0): ?>
                            <p class="text-base font-extrabold text-cyan-300 mt-1"><?= htmlspecialchars(__t('dash.home.library_free', 'Bebas Pustaka')) ?></p>
                            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.no_books_borrowed', 'Tidak ada buku dipinjam')) ?></p>
                        <?php else: ?>
                            <p class="text-base font-extrabold text-cyan-300 mt-1"><?= $child_active_loans_count ?> <?= htmlspecialchars(__t('dash.home.books_borrowed', 'Buku Dipinjam')) ?></p>
                            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.check_due_date', 'Periksa tanggal jatuh tempo')) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="mt-3 pt-2 border-t border-white/5">
                        <a href="perpustakaan/loans.php" class="text-[11px] text-cyan-400 hover:text-cyan-300 font-semibold flex items-center justify-between">
                            <span><?= htmlspecialchars(__t('dash.home.catalog_circulation', 'Katalog & Sirkulasi')) ?></span>
                            <i class="fa-solid fa-arrow-right text-[9px]"></i>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <!-- Info: Belum Ada Siswa Terhubung -->
        <div class="mb-6 rounded-3xl border border-amber-500/30 bg-amber-500/10 p-6 backdrop-blur flex items-center gap-4 text-amber-200 shadow-xl">
            <div class="h-12 w-12 rounded-2xl bg-amber-500/20 border border-amber-500/30 flex items-center justify-center text-xl text-amber-400 shrink-0">
                <i class="fa-solid fa-circle-info"></i>
            </div>
            <div>
                <h4 class="font-bold text-white text-base"><?= htmlspecialchars(__t('dash.home.no_linked_student', 'Belum Ada Siswa Terhubung')) ?></h4>
                <p class="text-xs text-amber-300/80 mt-0.5"><?= htmlspecialchars(__t('dash.home.parent_not_linked_desc', 'Akun orang tua ini belum terhubung dengan data siswa manapun. Silakan hubungi administrator sekolah untuk menghubungkan akun Anda dengan data ananda.')) ?></p>
            </div>
        </div>
    <?php endif; ?>

    <!-- Notifikasi Peringatan Terpadu Anak -->
    <?php if ($child_alpa_today || !empty($child_remedial_exams) || !empty($child_due_assignments)): ?>
        <div class="mb-6 space-y-3">
            <?php if ($child_alpa_today): ?>
                <div class="p-4 rounded-2xl border border-rose-500/40 bg-rose-500/15 text-rose-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3 animate-pulse">
                    <div class="flex items-center gap-3">
                        <span class="text-xl text-rose-400"><i class="fa-solid fa-triangle-exclamation"></i></span>
                        <div>
                            <p class="text-xs font-black uppercase tracking-wider text-rose-400"><?= htmlspecialchars(__t('dash.home.attendance_warning_today', 'Peringatan Presensi Hari Ini')) ?></p>
                            <p class="text-sm"><?= htmlspecialchars(__t('dash.home.student_prefix', 'Ananda')) ?> <strong><?= htmlspecialchars($linked_child['name'] ?? __t('dash.home.student_fallback', 'Siswa')) ?></strong> <?= htmlspecialchars(__t('dash.home.recorded_as', 'tercatat')) ?> <strong><?= htmlspecialchars(__t('dash.home.absent_strong', 'ALPA (Tidak Masuk Tanpa Keterangan)')) ?></strong> <?= htmlspecialchars(__t('dash.home.absent_suffix', 'pada presensi hari ini!')) ?></p>
                        </div>
                    </div>
                    <a href="surat/requests.php" class="whitespace-nowrap px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-xs font-bold text-white transition shadow-lg shadow-rose-600/30 text-center">
                        <?= htmlspecialchars(__t('dash.home.request_permission_now', 'Ajukan Izin / Sakit Sekarang →')) ?>
                    </a>
                </div>
            <?php endif; ?>

            <?php if (!empty($child_remedial_exams)): ?>
                <div class="p-4 rounded-2xl border border-amber-500/30 bg-amber-500/10 text-amber-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <span class="text-xl text-amber-400"><i class="fa-solid fa-file-pen"></i></span>
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wider text-amber-400"><?= htmlspecialchars(__t('dash.home.remedial_notice', 'Pemberitahuan Remedial Ujian')) ?></p>
                            <p class="text-sm"><?= htmlspecialchars(__t('dash.home.remedial_intro', 'Ananda perlu mengikuti perbaikan nilai (remedial) untuk:')) ?> 
                                <?php foreach ($child_remedial_exams as $cre): ?>
                                    <span class="font-semibold text-white">[<?= htmlspecialchars($cre['subject']) ?> - <?= htmlspecialchars(__t('dash.home.score_short', 'Nilai:')) ?> <?= $cre['score'] ?> (KKM <?= $cre['passing_grade'] ?>)]</span>
                                <?php endforeach; ?>
                            </p>
                        </div>
                    </div>
                    <a href="Modul-ujian/exams.php" class="whitespace-nowrap px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-400 text-xs font-bold text-slate-950 transition text-center">
                        <?= htmlspecialchars(__t('dash.home.view_child_exams', 'Lihat Ujian Anak →')) ?>
                    </a>
                </div>
            <?php endif; ?>

            <?php if (!empty($child_due_assignments)): ?>
                <div class="p-4 rounded-2xl border border-blue-500/30 bg-blue-500/10 text-blue-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <span class="text-xl text-blue-400"><i class="fa-solid fa-clock"></i></span>
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wider text-blue-400"><?= htmlspecialchars(__t('dash.home.deadline_reminder', 'Pengingat Tugas Mendekati Deadline')) ?></p>
                            <p class="text-sm"><?= htmlspecialchars(__t('dash.home.due_assignments_intro', 'Ananda memiliki tugas belum diserahkan yang mendekati tenggat waktu:')) ?>
                                <?php foreach ($child_due_assignments as $cda): ?>
                                    <span class="font-semibold text-white">[<?= htmlspecialchars($cda['title']) ?> (<?= $cda['days_left'] == 0 ? __t('dash.home.today_cap', 'Hari Ini') : $cda['days_left'].' ' . __t('dash.home.days_left_suffix', 'hari lagi') ?>)]</span>
                                <?php endforeach; ?>
                            </p>
                        </div>
                    </div>
                    <a href="akademik/assignments.php" class="whitespace-nowrap px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white transition text-center">
                        <?= htmlspecialchars(__t('dash.home.remind_child', 'Ingatkan Anak →')) ?>
                    </a>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Ruang Pemantauan Belajar Anak (Sistem Tab Cerdas) -->
        <div class="lg:col-span-2 rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-6 pb-4 border-b border-white/5">
                <div>
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-shield-cat text-purple-400"></i> <?= htmlspecialchars(__t('dash.home.parent_monitoring_title', 'Pemantauan Pembelajaran Ananda')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.parent_monitoring_desc', 'Pantau tugas, rekap nilai ujian, dan jadwal pelajaran harian anak.')) ?></p>
                </div>
                
                <!-- Tab Navigation Pills -->
                <div class="inline-flex p-1 rounded-2xl bg-slate-950/80 border border-white/10 text-xs font-semibold self-start sm:self-auto overflow-x-auto max-w-full">
                    <button type="button" onclick="switchDashboardTab('parent_kbm', 'tab_parent_tugas', this)" 
                            class="tab-btn-parent_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 bg-blue-600 text-white shadow-md shadow-blue-500/20 cursor-pointer" 
                            data-tab-group="parent_kbm" data-tab-target="tab_parent_tugas">
                        <i class="fa-solid fa-book-open"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_child_assignments', 'Tugas Anak')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/20 text-white"><?= count($active_assignments) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('parent_kbm', 'tab_parent_ujian', this)" 
                            class="tab-btn-parent_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer" 
                            data-tab-group="parent_kbm" data-tab-target="tab_parent_ujian">
                        <i class="fa-solid fa-file-pen"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_exams_evaluation', 'Ujian & Evaluasi')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($active_exams) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('parent_kbm', 'tab_parent_jadwal', this)" 
                            class="tab-btn-parent_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer" 
                            data-tab-group="parent_kbm" data-tab-target="tab_parent_jadwal">
                        <i class="fa-solid fa-calendar-day"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_class_schedule', 'Jadwal Pelajaran')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($dash_today_schedules) ?></span>
                    </button>
                </div>
            </div>

            <!-- TAB 1: PANTAUAN TUGAS ANAK -->
            <div id="tab_parent_tugas" class="tab-panel-parent_kbm space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.parent_assignments_desc', 'Daftar tugas pelajaran aktif dari guru untuk ananda:')) ?></span>
                    <a href="akademik/assignments.php" class="font-semibold text-purple-400 hover:text-purple-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.open_assignment_module', 'Buka Modul Tugas')) ?></span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($active_assignments)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-circle-check text-2xl text-emerald-400 mb-1"></i>
                        <span class="text-white font-semibold"><?= htmlspecialchars(__t('dash.home.no_active_assignments_child', 'Tidak ada tugas aktif untuk ananda saat ini.')) ?></span>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('dash.home.all_submitted_or_none', 'Semua tugas telah diserahkan atau belum ada tugas baru.')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($active_assignments as $asg): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex items-center justify-between gap-4">
                                <div>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-semibold border border-purple-500/30 bg-purple-500/10 text-purple-300 mb-1 inline-block">
                                        <?= htmlspecialchars($asg['subject']) ?>
                                    </span>
                                    <h4 class="text-sm font-semibold text-white"><?= htmlspecialchars($asg['title']) ?></h4>
                                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.subject_teacher_prefix', 'Guru Pengampu:')) ?> <?= htmlspecialchars($asg['teacher_name']) ?></p>
                                </div>
                                <span class="text-xs text-amber-300 font-semibold shrink-0">
                                    <?= htmlspecialchars(__t('dash.home.deadline_prefix', 'Deadline:')) ?> <?= date('d M Y', strtotime($asg['due_date'])) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: PANTAUAN UJIAN & REMEDIAL ANAK -->
            <div id="tab_parent_ujian" class="tab-panel-parent_kbm hidden space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.exams_schedule_desc', 'Jadwal UTS, UKK, Ujian Harian, dan Latihan Rutin:')) ?></span>
                    <a href="Modul-ujian/exams.php" class="font-semibold text-purple-400 hover:text-purple-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.open_all', 'Buka Semua')) ?> (<?= count($active_exams) ?>)</span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($active_exams)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-file-shield text-2xl text-slate-600 mb-1"></i>
                        <span class="text-white font-semibold"><?= htmlspecialchars(__t('dash.home.no_ongoing_exams', 'Tidak ada ujian atau latihan yang sedang berlangsung.')) ?></span>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('dash.home.monitor_exam_announcements', 'Pantau pengumuman sekolah saat periode ujian semester.')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($active_exams as $ex): 
                            $c_info = EXAM_CATEGORIES[$ex['category']] ?? ['label' => $ex['category'], 'badge' => 'border-slate-500 bg-slate-500/10 text-slate-300', 'icon' => '<i class="fa-solid fa-file-pen"></i>'];
                        ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div>
                                    <div class="flex items-center gap-2 mb-1">
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border <?= $c_info['badge'] ?>">
                                            <?= $c_info['icon'] ?> <?= htmlspecialchars($c_info['label']) ?>
                                        </span>
                                        <span class="text-xs font-semibold text-blue-400"><?= htmlspecialchars($ex['subject']) ?></span>
                                    </div>
                                    <h4 class="text-sm font-semibold text-white"><?= htmlspecialchars($ex['title']) ?></h4>
                                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.teacher_label', 'Guru:')) ?> <?= htmlspecialchars($ex['teacher_name']) ?> • KKM: <strong class="text-white"><?= $ex['passing_grade'] ?></strong></p>
                                </div>
                                <a href="Modul-ujian/exams.php" class="rounded-xl bg-purple-600/20 hover:bg-purple-600/30 border border-purple-500/30 px-3.5 py-1.5 text-xs font-semibold text-purple-300 transition text-center shrink-0">
                                    <?= htmlspecialchars(__t('dash.home.monitor_grades', 'Pantau Nilai →')) ?>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: JADWAL PELAJARAN ANAK -->
            <div id="tab_parent_jadwal" class="tab-panel-parent_kbm hidden space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.child_class_schedule_on', 'Jadwal KBM kelas ananda pada hari')) ?> <strong><?= $today_id_name ?></strong>:</span>
                    <a href="akademik/timetable.php" class="font-semibold text-purple-400 hover:text-purple-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.compact_schedule', 'Jadwal Lengkap')) ?></span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($dash_today_schedules)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-mug-hot text-2xl text-slate-600 mb-1"></i>
                        <span class="text-white font-semibold"><?= htmlspecialchars(__t('dash.home.no_child_class_schedule', 'Tidak ada jadwal KBM ananda pada hari')) ?> <strong><?= $today_id_name ?></strong>.</span>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($dash_today_schedules as $sch): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div class="flex items-center gap-3.5">
                                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-purple-500/15 text-purple-400 shrink-0 text-base">
                                        <i class="fa-solid fa-book"></i>
                                    </span>
                                    <div>
                                        <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($sch['subject'] ?? __t('dash.home.subject_fallback', 'Pelajaran')) ?></h4>
                                        <p class="text-xs text-slate-400 mt-0.5">
                                            <i class="fa-solid fa-clock text-slate-500 mr-1"></i>
                                            <?= substr($sch['start_time'], 0, 5) ?> - <?= substr($sch['end_time'], 0, 5) ?> WIB
                                            • <i class="fa-solid fa-chalkboard-user text-slate-500 mr-1"></i> <?= htmlspecialchars($sch['teacher_name'] ?? __t('dash.home.subject_teacher_fallback', 'Guru Pengampu')) ?>
                                            <?php if (!empty($sch['room'])): ?>
                                                • <i class="fa-solid fa-location-dot text-slate-500 mr-1"></i> <?= htmlspecialchars(__t('dash.home.room_short', 'R.')) ?> <?= htmlspecialchars($sch['room']) ?>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pengumuman, Presensi & Layanan Surat Orang Tua -->
        <div class="space-y-6">
            <!-- Widget Presensi Kehadiran Anak -->
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-calendar-check text-emerald-400"></i> <?= htmlspecialchars(__t('dash.home.child_attendance_title', 'Presensi Kehadiran Anak')) ?>
                    </h3>
                    <a href="presensi/attendance.php" class="text-xs font-semibold text-emerald-400 hover:underline">
                        <?= htmlspecialchars(__t('dash.home.details_arrow', 'Rincian →')) ?>
                    </a>
                </div>
                <div class="rounded-2xl border border-emerald-500/20 bg-emerald-500/5 p-4 mb-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.home.attendance_rate', 'Tingkat Kehadiran:')) ?></span>
                        <span class="text-xl font-extrabold text-emerald-300"><?= $my_attendance_stats['rate'] ?>%</span>
                    </div>
                    <div class="w-full bg-slate-800 rounded-full h-1.5 mt-2 overflow-hidden">
                        <div class="h-1.5 bg-emerald-500 rounded-full" style="width: <?= $my_attendance_stats['rate'] ?>%"></div>
                    </div>
                </div>
                <div class="grid grid-cols-4 gap-1.5 text-center text-[11px]">
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">H</span>
                        <strong class="text-emerald-400 font-bold"><?= $my_attendance_stats['hadir'] ?></strong>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">S</span>
                        <strong class="text-amber-400 font-bold"><?= $my_attendance_stats['sakit'] ?></strong>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">I</span>
                        <strong class="text-blue-400 font-bold"><?= $my_attendance_stats['izin'] ?></strong>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">A</span>
                        <strong class="text-rose-400 font-bold"><?= $my_attendance_stats['alpa'] ?></strong>
                    </div>
                </div>
            </div>

            <!-- Widget Agenda Kalender Terdekat -->
            <?php if (!empty($dash_upcoming)): ?>
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-calendar-days text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.upcoming_agenda', 'Agenda Terdekat')) ?>
                    </h3>
                    <a href="akademik/calendar.php" class="text-xs font-semibold text-blue-400 hover:underline">
                        <?= htmlspecialchars(__t('dash.home.calendar_arrow', 'Kalender →')) ?>
                    </a>
                </div>
                <div class="space-y-2">
                    <?php foreach ($dash_upcoming as $du): ?>
                        <div class="p-2.5 rounded-xl bg-slate-900/60 border border-white/5 flex items-center justify-between gap-2">
                            <div class="truncate">
                                <p class="text-xs font-semibold text-white truncate"><?= htmlspecialchars($du['title']) ?></p>
                                <span class="text-[10px] text-slate-400 font-mono"><i class="fa-solid fa-calendar text-xs text-slate-400 mr-1"></i><?= date('d M Y', strtotime($du['date'])) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <h3 class="text-base font-bold text-white mb-2 flex items-center gap-2">
                    <i class="fa-solid fa-file-lines text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.school_letter_service', 'Layanan Surat Sekolah')) ?>
                </h3>
                <p class="text-xs text-slate-400 mb-4"><?= htmlspecialchars(__t('dash.home.school_letter_service_desc', 'Ajukan surat izin dispensasi atau permohonan dokumen untuk putra/putri Anda.')) ?></p>
                <a href="surat/requests.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-center text-xs font-semibold text-white transition">
                    <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('dash.home.submit_letter_request', 'Ajukan Permohonan Surat')) ?>
                </a>
            </div>

            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <h3 class="text-base font-bold text-white mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-bullhorn text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.parent_announcements', 'Pengumuman Wali Murid')) ?>
                </h3>
                <div class="space-y-3">
                    <?php foreach ($latest_announcements as $an): 
                        $an_cat = ANNOUNCEMENT_CATEGORIES[$an['category'] ?? 'umum'] ?? ANNOUNCEMENT_CATEGORIES['umum'];
                    ?>
                        <div class="p-3 rounded-xl bg-slate-900/60 border <?= !empty($an['is_pinned']) ? 'border-amber-500/30' : 'border-white/5' ?>">
                            <div class="flex items-center gap-1.5 mb-1">
                                <?php if (!empty($an['is_pinned'])): ?><span class="text-[10px] text-amber-400"><i class="fa-solid fa-thumbtack"></i></span><?php endif; ?>
                                <span class="rounded px-1 py-0.5 text-[9px] font-semibold <?= $an_cat['badge'] ?>"><?= $an_cat['icon'] ?></span>
                                <h4 class="text-xs font-bold text-white truncate"><?= htmlspecialchars($an['title']) ?></h4>
                                <?php if (!empty($an['attachment_url'])): ?><span class="text-[10px] text-slate-400 ml-auto"><i class="fa-solid fa-paperclip"></i></span><?php endif; ?>
                            </div>
                            <p class="text-[11px] text-slate-400 line-clamp-2"><?= htmlspecialchars($an['content']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

<!-- ========================================================= -->
<!-- 5. TAMPILAN KHUSUS: SISWA -->
<!-- ========================================================= -->
<?php else: ?>

    <!-- Banner Status Siswa / Pendaftaran PPDB -->
    <?php if ($my_ppdb_reg): 
        $reg_st = $my_ppdb_reg['status'];
    ?>
        <?php if ($reg_st === 'menunggu_verifikasi'): ?>
            <div class="mb-6 rounded-3xl border border-amber-500/40 bg-gradient-to-r from-amber-950/30 via-slate-900/60 to-slate-900/40 p-5 sm:p-6 backdrop-blur shadow-xl">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start gap-4">
                        <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-400 text-xl shrink-0">
                            <i class="fa-solid fa-clock-rotate-left"></i>
                        </span>
                        <div>
                            <div class="flex flex-wrap items-center gap-2 mb-1">
                                <span class="rounded-lg px-2.5 py-0.5 text-xs font-bold border border-amber-500/40 bg-amber-500/10 text-amber-300 uppercase tracking-wider">
                                    <?= htmlspecialchars(__t('dash.home.ppdb_waiting_verification', 'PPDB: Menunggu Verifikasi Berkas')) ?>
                                </span>
                                <span class="text-xs text-slate-400 font-mono"><?= htmlspecialchars(__t('dash.home.reg_number_label', 'No. Reg:')) ?> <?= htmlspecialchars($my_ppdb_reg['registration_no']) ?></span>
                            </div>
                            <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('dash.home.registration_under_review', 'Pendaftaran Anda Sedang Diperiksa Panitia')) ?></h3>
                            <p class="text-xs text-slate-300 mt-1 max-w-2xl leading-relaxed">
                                <?= __t('dash.home.registration_review_desc', 'Berkas pendaftaran Anda telah diterima sistem dan sedang dalam antrean verifikasi oleh staf/panitia sekolah. Modul akademik (jadwal, tugas, ujian kelas) akan aktif penuh begitu Anda dinyatakan <strong>Diterima Resmi</strong>.') ?>
                            </p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 sm:self-center shrink-0">
                        <a href="../ppdb/ppdb_card.php?reg_id=<?= $my_ppdb_reg['id'] ?>" target="_blank" class="px-3.5 py-2 rounded-xl bg-amber-500/20 hover:bg-amber-500/30 border border-amber-500/30 text-xs font-bold text-amber-300 transition flex items-center gap-1.5">
                            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('dash.home.print_ppdb_proof', 'Cetak Bukti PPDB')) ?>
                        </a>
                        <a href="../ppdb/ppdb.php?tab=cek&no=<?= urlencode($my_ppdb_reg['registration_no']) ?>" target="_blank" class="px-3.5 py-2 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-xs font-bold text-slate-300 transition flex items-center gap-1.5">
                            <i class="fa-solid fa-magnifying-glass"></i> <?= htmlspecialchars(__t('dash.home.check_documents_short', 'Cek Berkas')) ?>
                        </a>
                    </div>
                </div>
            </div>
        <?php elseif ($reg_st === 'diverifikasi'): ?>
            <div class="mb-6 rounded-3xl border border-blue-500/40 bg-gradient-to-r from-blue-950/30 via-slate-900/60 to-slate-900/40 p-5 sm:p-6 backdrop-blur shadow-xl">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start gap-4">
                        <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-blue-500/20 text-blue-400 text-xl shrink-0">
                            <i class="fa-solid fa-file-circle-check"></i>
                        </span>
                        <div>
                            <div class="flex flex-wrap items-center gap-2 mb-1">
                                <span class="rounded-lg px-2.5 py-0.5 text-xs font-bold border border-blue-500/40 bg-blue-500/10 text-blue-300 uppercase tracking-wider">
                                    <?= htmlspecialchars(__t('dash.home.ppdb_docs_verified', 'PPDB: Berkas Sah & Terverifikasi')) ?>
                                </span>
                                <span class="text-xs text-slate-400 font-mono"><?= htmlspecialchars(__t('dash.home.reg_number_label', 'No. Reg:')) ?> <?= htmlspecialchars($my_ppdb_reg['registration_no']) ?></span>
                            </div>
                            <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('dash.home.ranking_selection_stage', 'Tahap Pemeringkatan & Seleksi Nilai')) ?></h3>
                            <p class="text-xs text-slate-300 mt-1 max-w-2xl leading-relaxed">
                                <?= htmlspecialchars(__t('dash.home.ranking_desc', 'Berkas persyaratan Anda dinyatakan lengkap dan valid. Data Anda saat ini sedang dalam proses pemeringkatan seleksi masuk gelombang ini.')) ?>
                            </p>
                        </div>
                    </div>
                    <a href="../ppdb/ppdb_card.php?reg_id=<?= $my_ppdb_reg['id'] ?>" target="_blank" class="px-3.5 py-2 rounded-xl bg-blue-600/20 hover:bg-blue-600/30 border border-blue-500/40 text-xs font-bold text-blue-300 transition flex items-center gap-1.5 self-start sm:self-center shrink-0">
                        <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('dash.home.registration_card', 'Kartu Pendaftaran')) ?>
                    </a>
                </div>
            </div>
        <?php elseif ($reg_st === 'lulus_seleksi'): ?>
            <div class="mb-6 rounded-3xl border border-indigo-500/40 bg-gradient-to-r from-indigo-950/35 via-purple-950/20 to-slate-900/40 p-5 sm:p-6 backdrop-blur shadow-xl">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start gap-4">
                        <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-500/20 text-indigo-400 text-xl shrink-0">
                            <i class="fa-solid fa-award"></i>
                        </span>
                        <div>
                            <div class="flex flex-wrap items-center gap-2 mb-1">
                                <span class="rounded-lg px-2.5 py-0.5 text-xs font-bold border border-indigo-500/40 bg-indigo-500/20 text-indigo-300 uppercase tracking-wider">
                                    <?= htmlspecialchars(__t('dash.home.ppdb_passed', '🎉 LULUS SELEKSI PPDB')) ?>
                                </span>
                                <span class="text-xs text-slate-400 font-mono"><?= htmlspecialchars(__t('dash.home.reg_number_label', 'No. Reg:')) ?> <?= htmlspecialchars($my_ppdb_reg['registration_no']) ?></span>
                            </div>
                            <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('dash.home.congrats_admitted', 'Selamat! Anda Dinyatakan Lulus Seleksi Masuk')) ?></h3>
                            <p class="text-xs text-slate-300 mt-1 max-w-2xl leading-relaxed">
                                <?= htmlspecialchars(__t('dash.home.admitted_desc', 'Panitia PPDB sedang memproses penempatan rombongan belajar (kelas) dan aktivasi akun siswa Anda. Silakan hubungi tata usaha atau pantau pengumuman daftar ulang.')) ?>
                            </p>
                        </div>
                    </div>
                    <a href="../ppdb/ppdb_card.php?reg_id=<?= $my_ppdb_reg['id'] ?>" target="_blank" class="px-4 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-xs font-black text-white transition shadow-lg shadow-indigo-600/30 flex items-center gap-1.5 self-start sm:self-center shrink-0">
                        <i class="fa-solid fa-file-invoice"></i> <?= htmlspecialchars(__t('dash.home.download_pass_proof', 'Unduh Bukti Lulus')) ?>
                    </a>
                </div>
            </div>
        <?php elseif ($reg_st === 'tidak_lulus'): ?>
            <div class="mb-6 rounded-3xl border border-rose-500/40 bg-gradient-to-r from-rose-950/30 via-slate-900/60 to-slate-900/40 p-5 sm:p-6 backdrop-blur shadow-xl">
                <div class="flex items-start gap-4">
                    <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-400 text-xl shrink-0">
                        <i class="fa-solid fa-circle-xmark"></i>
                    </span>
                    <div>
                        <span class="rounded-lg px-2.5 py-0.5 text-xs font-bold border border-rose-500/40 bg-rose-500/10 text-rose-300 uppercase tracking-wider">
                            <?= htmlspecialchars(__t('dash.home.ppdb_selection_notice', 'Pemberitahuan Seleksi PPDB')) ?>
                        </span>
                        <h3 class="text-base font-bold text-white mt-1"><?= htmlspecialchars(__t('dash.home.quota_not_met', 'Belum Memenuhi Kuota Seleksi')) ?></h3>
                        <p class="text-xs text-slate-300 mt-1 max-w-2xl leading-relaxed">
                            <?= htmlspecialchars(__t('dash.home.quota_not_met_desc', 'Mohon maaf, berdasarkan kuota kursi dan nilai seleksi, pendaftaran Anda belum memenuhi kualifikasi pada gelombang ini. Terima kasih atas partisipasi Anda.')) ?>
                        </p>
                    </div>
                </div>
            </div>
        <?php elseif ($reg_st === 'diterima' || !empty($student_class_name)): ?>
            <div class="mb-6 rounded-3xl border border-emerald-500/30 bg-gradient-to-r from-emerald-950/30 via-slate-900/60 to-slate-900/40 p-4 sm:p-5 backdrop-blur flex items-center justify-between gap-4 shadow-xl">
                <div class="flex items-center gap-3.5">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400 text-lg shrink-0">
                        <i class="fa-solid fa-circle-check"></i>
                    </span>
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-bold text-emerald-300"><?= htmlspecialchars(__t('dash.home.official_active_student', 'Status: Siswa Resmi Aktif')) ?></span>
                            <span class="text-white/20">•</span>
                            <span class="text-xs font-semibold text-white"><?= htmlspecialchars(__t('dash.home.class_label', 'Kelas:')) ?> <?= htmlspecialchars($student_class_name ?? 'X PPLG') ?></span>
                        </div>
                        <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.all_features_active', 'Semua fitur KBM, Ujian CBT, E-Rapor, Presensi, dan Perpustakaan aktif 100%.')) ?></p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <a href="perpustakaan/member_card.php" class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-teal-500/30 bg-teal-500/10 text-teal-300 text-xs font-semibold hover:bg-teal-500/20 transition shrink-0">
                        <i class="fa-solid fa-id-card-clip"></i> <?= htmlspecialchars(__t('dash.home.library_card_short', 'Kartu Perpus')) ?>
                    </a>
                    <a href="presensi/qr_card.php" class="hidden sm:flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-300 text-xs font-semibold hover:bg-emerald-500/20 transition shrink-0">
                        <i class="fa-solid fa-id-card"></i> <?= htmlspecialchars(__t('dash.home.student_card', 'Kartu Pelajar')) ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>
    <?php elseif (empty($std_class)): ?>
        <div class="mb-6 rounded-3xl border border-blue-500/30 bg-gradient-to-r from-blue-950/30 via-slate-900/60 to-slate-900/40 p-5 sm:p-6 backdrop-blur shadow-xl">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="flex items-start gap-4">
                    <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-blue-500/20 text-blue-400 text-xl shrink-0">
                        <i class="fa-solid fa-graduation-cap"></i>
                    </span>
                    <div>
                        <span class="rounded-lg px-2.5 py-0.5 text-xs font-bold border border-blue-500/40 bg-blue-500/10 text-blue-300 uppercase tracking-wider">
                            <?= htmlspecialchars(__t('dash.home.independent_student_badge', 'Akun Siswa Mandiri')) ?>
                        </span>
                        <h3 class="text-base font-bold text-white mt-1"><?= htmlspecialchars(__t('dash.home.not_registered_in_class', 'Belum Terdaftar di Rombel Kelas / PPDB')) ?></h3>
                        <p class="text-xs text-slate-300 mt-1 max-w-2xl leading-relaxed">
                            <?= htmlspecialchars(__t('dash.home.not_registered_in_class_desc', 'Akun Anda telah terdaftar sebagai siswa, namun belum memiliki penempatan rombel kelas. Jika Anda merupakan calon siswa baru, silakan lengkapi formulir pendaftaran PPDB Online agar berkas Anda diproses.')) ?>
                        </p>
                    </div>
                </div>
                <a href="../ppdb/ppdb.php" class="px-4 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-xs font-bold text-white transition shadow-lg shadow-blue-500/25 flex items-center gap-1.5 self-start sm:self-center shrink-0">
                    <i class="fa-solid fa-file-signature"></i> <?= htmlspecialchars(__t('dash.home.register_ppdb_online', 'Daftar PPDB Online')) ?>
                </a>
            </div>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Ruang Belajar & Asesmen Siswa (Sistem Tab Cerdas) -->
        <div class="lg:col-span-2 rounded-3xl border border-white/10 bg-white/5 p-6 shadow-xl backdrop-blur">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-6 pb-4 border-b border-white/5">
                <div>
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-graduation-cap text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.student_learning_title', 'Ruang Belajar & Evaluasi Siswa')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.student_learning_desc', 'Pantau tugas mandiri, ikuti ujian CBT, dan cek jadwal KBM hari ini.')) ?></p>
                </div>
                
                <!-- Tab Navigation Pills -->
                <div class="inline-flex p-1 rounded-2xl bg-slate-950/80 border border-white/10 text-xs font-semibold self-start sm:self-auto overflow-x-auto max-w-full">
                    <button type="button" onclick="switchDashboardTab('siswa_kbm', 'tab_siswa_tugas', this)" 
                            class="tab-btn-siswa_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 bg-blue-600 text-white shadow-md shadow-blue-500/20 cursor-pointer" 
                            data-tab-group="siswa_kbm" data-tab-target="tab_siswa_tugas">
                        <i class="fa-solid fa-book-open-reader"></i>
                        <span><?= htmlspecialchars(__t('dash.home.active_assignments', 'Tugas Aktif')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/20 text-white"><?= count($active_assignments) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('siswa_kbm', 'tab_siswa_ujian', this)" 
                            class="tab-btn-siswa_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer" 
                            data-tab-group="siswa_kbm" data-tab-target="tab_siswa_ujian">
                        <i class="fa-solid fa-file-pen"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_exams_practice', 'Ujian & Latihan')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($active_exams) ?></span>
                    </button>
                    <button type="button" onclick="switchDashboardTab('siswa_kbm', 'tab_siswa_jadwal', this)" 
                            class="tab-btn-siswa_kbm px-3.5 py-1.5 rounded-xl transition flex items-center gap-2 text-slate-400 hover:text-white hover:bg-white/5 cursor-pointer" 
                            data-tab-group="siswa_kbm" data-tab-target="tab_siswa_jadwal">
                        <i class="fa-solid fa-calendar-day"></i>
                        <span><?= htmlspecialchars(__t('dash.home.tab_today_schedule', 'Jadwal Hari Ini')) ?></span>
                        <span class="tab-badge px-1.5 py-0.5 rounded-full text-[10px] bg-white/10 text-slate-300"><?= count($dash_today_schedules) ?></span>
                    </button>
                </div>
            </div>

            <!-- TAB 1: TUGAS BELAJAR SISWA -->
            <div id="tab_siswa_tugas" class="tab-panel-siswa_kbm space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.work_and_mark_desc', 'Kerjakan dan tandai tugas yang sudah Anda selesaikan:')) ?></span>
                    <a href="akademik/assignments.php" class="font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.view_all_assignments', 'Lihat Semua Tugas')) ?></span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($active_assignments)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-circle-check text-2xl text-emerald-400 mb-1"></i>
                        <span class="text-white font-semibold"><?= htmlspecialchars(__t('dash.home.no_active_assignments_student', 'Tidak ada tugas aktif saat ini.')) ?></span>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('dash.home.no_active_assignments_student_desc', 'Semua tugas telah diselesaikan atau belum ada penugasan baru dari guru.')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($active_assignments as $asg): 
                            $is_done = (($my_submissions[$asg['id']] ?? '') === 'selesai');
                        ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-semibold border border-blue-500/30 bg-blue-500/10 text-blue-300 mb-1 inline-block">
                                        <?= htmlspecialchars($asg['subject']) ?>
                                    </span>
                                    <h4 class="text-sm font-semibold text-white"><?= htmlspecialchars($asg['title']) ?></h4>
                                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.teacher_label', 'Guru:')) ?> <?= htmlspecialchars($asg['teacher_name']) ?> • <?= htmlspecialchars(__t('dash.home.deadline_prefix', 'Deadline:')) ?> <span class="text-amber-300 font-semibold"><?= date('d M Y', strtotime($asg['due_date'])) ?></span></p>
                                </div>
                                <div class="shrink-0">
                                    <a href="akademik/assignments.php?toggle_id=<?= $asg['id'] ?>" 
                                       class="inline-flex items-center justify-center gap-1.5 py-1.5 px-3.5 rounded-xl text-xs font-semibold transition <?= $is_done ? 'bg-emerald-600/20 text-emerald-300 border border-emerald-500/30' : 'bg-blue-600 hover:bg-blue-500 text-white shadow-md shadow-blue-500/20' ?>">
                                        <i class="fa-solid fa-check text-xs"></i> <?= $is_done ? __t('dash.home.done_status', 'Selesai') : __t('dash.home.mark_done', 'Tandai Selesai') ?>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: UJIAN CBT & LATIHAN SISWA -->
            <div id="tab_siswa_ujian" class="tab-panel-siswa_kbm hidden space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.exam_grade_desc', 'Penilaian UTS, UKK, Ujian Harian, serta Latihan Rutin:')) ?></span>
                    <a href="Modul-ujian/exams.php" class="font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.open_all', 'Buka Semua')) ?> (<?= count($active_exams) ?>)</span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($active_exams)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-mug-hot text-2xl text-slate-600 mb-1"></i>
                        <span class="text-white font-semibold"><?= htmlspecialchars(__t('dash.home.no_active_exams', 'Tidak ada ujian atau latihan yang sedang aktif.')) ?></span>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('dash.home.monitor_teacher_announcements', 'Pantau pengumuman guru untuk jadwal asesmen mendatang.')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($active_exams as $ex): 
                            $c_info = EXAM_CATEGORIES[$ex['category']] ?? ['label' => $ex['category'], 'badge' => 'border-slate-500 bg-slate-500/10 text-slate-300', 'icon' => '<i class="fa-solid fa-file-pen"></i>'];
                            $sub_info = $my_exam_subs[$ex['id']] ?? null;
                            $already_done = ($sub_info !== null);
                            $my_score = $already_done ? (float) $sub_info['score'] : 0;
                            $remedial_ready = $already_done && !empty($sub_info['remedial_granted']);
                        ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div>
                                    <div class="flex flex-wrap items-center gap-2 mb-1">
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border <?= $c_info['badge'] ?>">
                                            <?= $c_info['icon'] ?> <?= htmlspecialchars($c_info['label']) ?>
                                        </span>
                                        <span class="text-xs font-semibold text-blue-400"><?= htmlspecialchars($ex['subject']) ?></span>
                                        <?php if ($ex['duration_minutes'] == 0): ?>
                                            <span class="text-[10px] text-emerald-400 font-semibold"><i class="fa-solid fa-bolt mr-1"></i><?= htmlspecialchars(__t('dash.home.flexible', 'Fleksibel')) ?></span>
                                        <?php else: ?>
                                            <span class="text-[10px] text-amber-400 font-semibold"><i class="fa-solid fa-stopwatch mr-1"></i><?= $ex['duration_minutes'] ?> <?= htmlspecialchars(__t('dash.home.minutes_unit', 'Menit')) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($ex['token'])): ?>
                                            <span class="text-[10px] text-amber-300 font-mono font-bold bg-amber-500/10 border border-amber-500/20 px-1.5 py-0.5 rounded"><i class="fa-solid fa-lock text-[9px] mr-1"></i><?= htmlspecialchars(__t('dash.home.token_label', 'Token')) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <h4 class="text-sm font-semibold text-white"><?= htmlspecialchars($ex['title']) ?></h4>
                                    <p class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars(__t('dash.home.teacher_label', 'Guru:')) ?> <?= htmlspecialchars($ex['teacher_name']) ?> • KKM: <?= $ex['passing_grade'] ?></p>
                                </div>
                                <div class="shrink-0">
                                    <?php if ($remedial_ready): ?>
                                        <a href="Modul-ujian/exam_take.php?id=<?= $ex['id'] ?>&remedial=1" class="inline-flex items-center gap-1.5 rounded-xl bg-amber-500 hover:bg-amber-400 px-3.5 py-1.5 text-xs font-black text-slate-950 shadow-lg shadow-amber-500/25 transition">
                                            <i class="fa-solid fa-rotate mr-1"></i> <?= htmlspecialchars(__t('dash.home.do_remedial', 'Kerjakan Remedial')) ?>
                                        </a>
                                    <?php elseif ($already_done): ?>
                                        <a href="Modul-ujian/exam_results.php?id=<?= $ex['id'] ?>" class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3.5 py-1.5 text-xs font-bold text-emerald-300 hover:bg-emerald-500/20 transition">
                                            <span><?= htmlspecialchars(__t('dash.home.score_short', 'Nilai:')) ?> <?= number_format($my_score, 0) ?></span> <i class="fa-solid fa-arrow-right text-xs"></i>
                                        </a>
                                    <?php else: ?>
                                        <a href="Modul-ujian/exam_take.php?id=<?= $ex['id'] ?>" class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 px-3.5 py-1.5 text-xs font-bold text-white shadow-lg shadow-blue-500/25 transition">
                                            <i class="fa-solid fa-pen mr-1"></i> <?= htmlspecialchars(__t('dash.home.take_exam', 'Kerjakan')) ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: JADWAL PELAJARAN HARI INI SISWA -->
            <div id="tab_siswa_jadwal" class="tab-panel-siswa_kbm hidden space-y-4">
                <div class="flex items-center justify-between text-xs text-slate-400">
                    <span><?= htmlspecialchars(__t('dash.home.student_class_schedule_on', 'Jadwal KBM kelas Anda pada hari')) ?> <strong><?= $today_id_name ?></strong>:</span>
                    <a href="akademik/timetable.php" class="font-semibold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                        <span><?= htmlspecialchars(__t('dash.home.view_full_calendar', 'Lihat Kalender Lengkap')) ?></span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>

                <?php if (empty($dash_today_schedules)): ?>
                    <div class="p-8 text-center text-slate-400 text-xs rounded-2xl bg-slate-900/40 border border-white/5 flex flex-col items-center justify-center gap-2">
                        <i class="fa-solid fa-mug-hot text-2xl text-slate-600 mb-1"></i>
                        <span class="text-white font-semibold"><?= htmlspecialchars(__t('dash.home.no_class_schedule_day', 'Tidak ada jadwal KBM pada hari')) ?> <strong><?= $today_id_name ?></strong>.</span>
                        <p class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('dash.home.rest_or_review_tip', 'Gunakan hari ini untuk mengulang materi atau istirahat bersama keluarga.')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($dash_today_schedules as $sch): ?>
                            <div class="p-4 rounded-2xl bg-slate-900/60 border border-white/5 hover:border-white/10 transition flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div class="flex items-center gap-3.5">
                                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-blue-500/15 text-blue-400 shrink-0 text-base">
                                        <i class="fa-solid fa-book"></i>
                                    </span>
                                    <div>
                                        <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($sch['subject'] ?? __t('dash.home.subject_fallback', 'Pelajaran')) ?></h4>
                                        <p class="text-xs text-slate-400 mt-0.5">
                                            <i class="fa-solid fa-clock text-slate-500 mr-1"></i>
                                            <?= substr($sch['start_time'], 0, 5) ?> - <?= substr($sch['end_time'], 0, 5) ?> WIB
                                            • <i class="fa-solid fa-chalkboard-user text-slate-500 mr-1"></i> <?= htmlspecialchars($sch['teacher_name'] ?? __t('dash.home.subject_teacher_fallback', 'Guru Pengampu')) ?>
                                            <?php if (!empty($sch['room'])): ?>
                                                • <i class="fa-solid fa-location-dot text-slate-500 mr-1"></i> <?= htmlspecialchars(__t('dash.home.room_short', 'R.')) ?> <?= htmlspecialchars($sch['room']) ?>
                                            <?php endif; ?>
                                        </p>
                                    </div>
                                </div>
                                <div class="shrink-0">
                                    <a href="akademik/materials.php" class="px-3.5 py-1.5 rounded-xl bg-white/5 hover:bg-white/10 text-slate-300 text-xs font-semibold transition flex items-center gap-1.5">
                                        <i class="fa-solid fa-book-open"></i> <?= htmlspecialchars(__t('dash.home.qa_materials', 'Bahan Ajar')) ?>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pengumuman, Presensi & Layanan Surat Siswa -->
        <div class="space-y-6">
            <!-- Widget Presensi Kehadiran Siswa -->
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-calendar-check text-emerald-400"></i> <?= htmlspecialchars(__t('dash.home.attendance_title', 'Presensi Kehadiran')) ?>
                    </h3>
                    <a href="presensi/attendance.php" class="text-xs font-semibold text-emerald-400 hover:underline">
                        <?= htmlspecialchars(__t('dash.home.history_arrow', 'Riwayat →')) ?>
                    </a>
                </div>
                <div class="rounded-2xl border border-emerald-500/20 bg-emerald-500/5 p-4 mb-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.home.your_attendance', 'Kehadiran Anda:')) ?></span>
                        <span class="text-xl font-extrabold text-emerald-300"><?= $my_attendance_stats['rate'] ?>%</span>
                    </div>
                    <div class="w-full bg-slate-800 rounded-full h-1.5 mt-2 overflow-hidden">
                        <div class="h-1.5 bg-emerald-500 rounded-full" style="width: <?= $my_attendance_stats['rate'] ?>%"></div>
                    </div>
                </div>
                <div class="grid grid-cols-4 gap-1.5 text-center text-[11px]">
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">H</span>
                        <strong class="text-emerald-400 font-bold"><?= $my_attendance_stats['hadir'] ?></strong>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">S</span>
                        <strong class="text-amber-400 font-bold"><?= $my_attendance_stats['sakit'] ?></strong>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">I</span>
                        <strong class="text-blue-400 font-bold"><?= $my_attendance_stats['izin'] ?></strong>
                    </div>
                    <div class="p-2 rounded-xl bg-slate-900/60 border border-white/5">
                        <span class="text-slate-400 block text-[10px]">A</span>
                        <strong class="text-rose-400 font-bold"><?= $my_attendance_stats['alpa'] ?></strong>
                    </div>
                </div>
            </div>

            <!-- Widget Agenda Kalender Terdekat -->
            <?php if (!empty($dash_upcoming)): ?>
            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-base font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-calendar-days text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.upcoming_agenda', 'Agenda Terdekat')) ?>
                    </h3>
                    <a href="akademik/calendar.php" class="text-xs font-semibold text-blue-400 hover:underline">
                        <?= htmlspecialchars(__t('dash.home.calendar_arrow', 'Kalender →')) ?>
                    </a>
                </div>
                <div class="space-y-2">
                    <?php foreach ($dash_upcoming as $du): ?>
                        <div class="p-2.5 rounded-xl bg-slate-900/60 border border-white/5 flex items-center justify-between gap-2">
                            <div class="truncate">
                                <p class="text-xs font-semibold text-white truncate"><?= htmlspecialchars($du['title']) ?></p>
                                <span class="text-[10px] text-slate-400 font-mono"><i class="fa-solid fa-calendar text-xs text-slate-400 mr-1"></i><?= date('d M Y', strtotime($du['date'])) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <h3 class="text-base font-bold text-white mb-2 flex items-center gap-2">
                    <i class="fa-solid fa-bolt text-amber-400"></i> <?= htmlspecialchars(__t('dash.home.student_shortcuts', 'Pintasan Cepat Siswa')) ?>
                </h3>
                <p class="text-xs text-slate-400 mb-4"><?= htmlspecialchars(__t('dash.home.student_shortcuts_desc', 'Akses dokumen akademik dan layanan permohonan surat tata usaha.')) ?></p>
                <div class="space-y-2.5">
                    <a href="perpustakaan/member_card.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl border border-teal-500/30 bg-teal-500/15 hover:bg-teal-500/25 text-center text-xs font-bold text-teal-300 transition">
                        <i class="fa-solid fa-id-card-clip"></i> <?= htmlspecialchars(__t('dash.home.print_library_member_card', 'Cetak Kartu Anggota Perpustakaan')) ?>
                    </a>
                    <a href="Modul-ujian/exam_card.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl border border-purple-500/30 bg-purple-500/15 hover:bg-purple-500/25 text-center text-xs font-bold text-purple-300 transition">
                        <i class="fa-solid fa-id-card"></i> <?= htmlspecialchars(__t('dash.home.print_exam_participant_card', 'Cetak Kartu Peserta Ujian')) ?>
                    </a>
                    <a href="akademik/report_card.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-center text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition">
                        <i class="fa-solid fa-chart-line"></i> <?= htmlspecialchars(__t('dash.home.print_download_report', 'Cetak / Unduh E-Rapor Digital')) ?>
                    </a>
                    <a href="Modul-ujian/exams.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-center text-xs font-semibold text-slate-300 transition">
                        <i class="fa-solid fa-file-pen"></i> <?= htmlspecialchars(__t('dash.home.open_exams_practice', 'Buka Ujian & Latihan')) ?>
                    </a>
                    <a href="surat/requests.php" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-xl bg-white/10 hover:bg-white/20 text-center text-xs font-semibold text-white transition">
                        <i class="fa-solid fa-file-lines"></i> <?= htmlspecialchars(__t('dash.home.submit_certificate_letter', 'Ajukan Surat Keterangan / Izin')) ?>
                    </a>
                </div>
            </div>

            <div class="rounded-3xl border border-white/10 bg-white/5 p-6">
                <h3 class="text-base font-bold text-white mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-bullhorn text-blue-400"></i> <?= htmlspecialchars(__t('dash.home.school_announcements', 'Pengumuman Sekolah')) ?>
                </h3>
                <div class="space-y-3">
                    <?php foreach ($latest_announcements as $an): 
                        $an_cat = ANNOUNCEMENT_CATEGORIES[$an['category'] ?? 'umum'] ?? ANNOUNCEMENT_CATEGORIES['umum'];
                    ?>
                        <div class="p-3 rounded-xl bg-slate-900/60 border <?= !empty($an['is_pinned']) ? 'border-amber-500/30' : 'border-white/5' ?>">
                            <div class="flex items-center gap-1.5 mb-1">
                                <?php if (!empty($an['is_pinned'])): ?><span class="text-[10px] text-amber-400"><i class="fa-solid fa-thumbtack"></i></span><?php endif; ?>
                                <span class="rounded px-1 py-0.5 text-[9px] font-semibold <?= $an_cat['badge'] ?>"><?= $an_cat['icon'] ?></span>
                                <h4 class="text-xs font-bold text-white truncate"><?= htmlspecialchars($an['title']) ?></h4>
                                <?php if (!empty($an['attachment_url'])): ?><span class="text-[10px] text-slate-400 ml-auto"><i class="fa-solid fa-paperclip"></i></span><?php endif; ?>
                            </div>
                            <p class="text-[11px] text-slate-400 line-clamp-2"><?= htmlspecialchars($an['content']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

<?php endif; ?>

<!-- Script Tab Switcher Dashboard Multi-Role (KBM Guru, Siswa, Orang Tua, & Staf TU) -->
<script>
function switchDashboardTab(group, targetId, btnEl) {
    if (!group || !targetId) return;

    // 1. Sembunyikan semua panel dalam grup ini
    const panels = document.querySelectorAll('.tab-panel-' + group);
    panels.forEach(p => p.classList.add('hidden'));

    // 2. Tampilkan panel yang dipilih
    const target = document.getElementById(targetId);
    if (target) {
        target.classList.remove('hidden');
    }

    // 3. Update styling tombol tab dalam grup tombol
    if (btnEl && btnEl.parentElement) {
        const allBtns = btnEl.parentElement.querySelectorAll('.tab-btn-' + group);
        allBtns.forEach(b => {
            b.classList.remove('bg-blue-600', 'text-white', 'shadow-md', 'shadow-blue-500/20');
            b.classList.add('text-slate-400', 'hover:text-white', 'hover:bg-white/5');
            const bBadge = b.querySelector('.tab-badge');
            if (bBadge && !bBadge.dataset.hasAlert) {
                bBadge.classList.remove('bg-white/20', 'text-white');
                bBadge.classList.add('bg-white/10', 'text-slate-300');
            }
        });

        btnEl.classList.remove('text-slate-400', 'hover:text-white', 'hover:bg-white/5');
        btnEl.classList.add('bg-blue-600', 'text-white', 'shadow-md', 'shadow-blue-500/20');
        const activeBadge = btnEl.querySelector('.tab-badge');
        if (activeBadge && !activeBadge.dataset.hasAlert) {
            activeBadge.classList.remove('bg-white/10', 'text-slate-300');
            activeBadge.classList.add('bg-white/20', 'text-white');
        }
    }

    // 4. Simpan preferensi tab aktif di LocalStorage agar bertahan saat refresh
    try {
        localStorage.setItem('dash_active_tab_' + group, targetId);
    } catch(e) {}
}

// Pulihkan tab terakhir yang dibuka saat halaman dimuat
document.addEventListener('DOMContentLoaded', () => {
    ['guru_kbm', 'siswa_kbm', 'parent_kbm', 'staf_tu'].forEach(group => {
        try {
            const savedTab = localStorage.getItem('dash_active_tab_' + group);
            if (savedTab) {
                const btn = document.querySelector(`[data-tab-group="${group}"][data-tab-target="${savedTab}"]`);
                if (btn) {
                    btn.click();
                }
            }
        } catch(e) {}
    });
});
</script>

<?php if ($dash_weather_active): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const weatherUrl = <?= json_encode($dash_weather_url) ?>;
    const txtEl = document.getElementById('school-weather-text');
    const icoEl = document.getElementById('weather-icon');
    if (!weatherUrl || !txtEl) return;

    fetch(weatherUrl)
        .then(res => res.json())
        .then(data => {
            if (data && data.current_weather) {
                const temp = Math.round(data.current_weather.temperature);
                const wind = Math.round(data.current_weather.windspeed);
                const code = data.current_weather.weathercode;
                let desc = <?= json_encode(__t('dash.home.weather_clear', 'Cerah')) ?>;
                let iconClass = 'fa-solid fa-sun text-amber-400';

                if (code >= 1 && code <= 3) {
                    desc = <?= json_encode(__t('dash.home.weather_partly_cloudy', 'Cerah Berawan')) ?>;
                    iconClass = 'fa-solid fa-cloud-sun text-cyan-300';
                } else if (code >= 45 && code <= 48) {
                    desc = <?= json_encode(__t('dash.home.weather_foggy', 'Berkabut')) ?>;
                    iconClass = 'fa-solid fa-smog text-slate-400';
                } else if (code >= 51 && code <= 67) {
                    desc = <?= json_encode(__t('dash.home.weather_light_rain', 'Hujan Ringan')) ?>;
                    iconClass = 'fa-solid fa-cloud-rain text-blue-400';
                } else if (code >= 80) {
                    desc = <?= json_encode(__t('dash.home.weather_heavy_rain', 'Hujan Deras')) ?>;
                    iconClass = 'fa-solid fa-cloud-showers-heavy text-blue-500';
                }

                txtEl.innerText = `${desc} ${temp}°C (<?= json_encode(__t('dash.home.wind_label', 'Angin')) ?> ${wind} km/j)`;
                if (icoEl) icoEl.className = iconClass;
            } else {
                txtEl.innerText = <?= json_encode(__t('dash.home.weather_connected', 'Cuaca Sekolah Terhubung')) ?>;
            }
        })
        .catch(() => {
            txtEl.innerText = <?= json_encode(__t('dash.home.weather_active', 'Info Cuaca Aktif')) ?>;
        });
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . "/includes/footer.php"; ?>