<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$can_manage = in_array($user_role, ['guru', 'staf', 'administrator'], true);

$message = "";
$message_type = "";

// -------------------------------------------------------------
// 1. PROSES SIMPAN / UPDATE PRESENSI (Guru / Staf / Admin)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_attendance') {
    if (!$can_manage) {
        header("Location: attendance.php?error=unauthorized");
        exit;
    }
    if (!validateCsrfToken()) {
        $message = __t('presensi.attendance.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {

    $attendance_date = $_POST['attendance_date'] ?? date('Y-m-d');
    $statuses = $_POST['status'] ?? [];
    $notes = $_POST['notes'] ?? [];

    if (empty($attendance_date)) {
        $message = __t('presensi.attendance.err_invalid_date', 'Tanggal presensi tidak valid.');
        $message_type = "error";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt_upsert = $pdo->prepare("
                INSERT INTO student_attendance (student_id, date, status, notes, recorded_by)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    status = VALUES(status),
                    notes = VALUES(notes),
                    recorded_by = VALUES(recorded_by)
            ");

            $wa_queue = [];
            $absence_notify_queue = [];

            foreach ($statuses as $student_id => $st) {
                $st_val = in_array($st, ['hadir', 'terlambat', 'sakit', 'izin', 'alpa'], true) ? $st : 'hadir';
                $note_val = trim($notes[$student_id] ?? '');
                $stmt_upsert->execute([(int)$student_id, $attendance_date, $st_val, $note_val ?: null, $user_id]);

                // Integrasi WhatsApp Gateway & Early Warning System (EWS) Presensi -> BK -> WA Orang Tua (Fase 2)
                if (in_array($st_val, ['alpa', 'terlambat', 'sakit', 'izin'], true)) {
                    try {
                        // Cek akumulasi alpa untuk Early Warning System (EWS)
                        $is_ews_triggered = false;
                        $recent_alpa_count = 0;
                        if ($st_val === 'alpa') {
                            $stmt_alpa_cnt = $pdo->prepare("
                                SELECT COUNT(*) FROM student_attendance 
                                WHERE student_id = ? AND status = 'alpa' AND date >= DATE_SUB(?, INTERVAL 30 DAY)
                            ");
                            $stmt_alpa_cnt->execute([(int)$student_id, $attendance_date]);
                            $recent_alpa_count = (int)$stmt_alpa_cnt->fetchColumn();

                            if ($recent_alpa_count >= 3) {
                                $is_ews_triggered = true;
                                // Auto-buat tiket pembinaan di counseling_records jika belum pernah dibuat dalam 14 hari terakhir
                                $stmt_bk_chk = $pdo->prepare("
                                    SELECT id FROM counseling_records 
                                    WHERE student_id = ? AND category = 'kedisiplinan' 
                                      AND title LIKE '%Alpa Berulang%' 
                                      AND date >= DATE_SUB(?, INTERVAL 14 DAY)
                                ");
                                $stmt_bk_chk->execute([(int)$student_id, $attendance_date]);
                                if (!$stmt_bk_chk->fetch()) {
                                    $stmt_ins_bk = $pdo->prepare("
                                        INSERT INTO counseling_records 
                                        (student_id, recorded_by, type, category, title, notes, points, action_taken, date)
                                        VALUES (?, ?, 'pelanggaran', 'kedisiplinan', ?, ?, 10, ?, ?)
                                    ");
                                    $bk_title = "Peringatan Dini Ketidakhadiran (Alpa Berulang: {$recent_alpa_count}x)";
                                    $bk_desc = "Sistem EWS mendeteksi siswa telah mengumpulkan {$recent_alpa_count} kali alpa dalam 30 hari terakhir. Diperlukan konseling wali kelas & bimbingan konseling.";
                                    $bk_act = "Panggilan Wali Murid & Pembinaan Guru BK";
                                    $stmt_ins_bk->execute([(int)$student_id, $user_id, $bk_title, $bk_desc, $bk_act, $attendance_date]);
                                    logActivity($pdo, 'EWS_ALPA_BK', "Auto-tiket EWS BK dibuat untuk siswa #$student_id ($recent_alpa_count alpa)");
                                }
                            }
                        }

                        if ($is_ews_triggered) {
                            $stmt_parent = $pdo->prepare("
                                SELECT u_p.name as parent_name, u_p.phone as parent_phone, u_s.name as student_name 
                                FROM parent_students ps
                                JOIN users u_p ON ps.parent_id = u_p.id
                                JOIN users u_s ON ps.student_id = u_s.id
                                WHERE ps.student_id = ?
                                LIMIT 1
                            ");
                            $stmt_parent->execute([(int)$student_id]);
                            $p_info = $stmt_parent->fetch();
                        } else {
                            $p_info = null;
                            $absence_notify_queue[] = [
                                'student_id' => (int)$student_id,
                                'status' => $st_val,
                                'notes' => $note_val
                            ];
                        }

                        if ($p_info && !empty($p_info['parent_phone'])) {
                            if ($is_ews_triggered) {
                                $wa_msg = "⚠ï¸ *PERINGATAN DINI KETIDAKHADIRAN (EWS)*\n"
                                        . "Yth. Bpk/Ibu *{$p_info['parent_name']}*,\n\n"
                                        . "Ananda *{$p_info['student_name']}* tercatat ALPA hari ini (" . date('d/m/Y', strtotime($attendance_date)) . ") dan telah mengumpulkan *{$recent_alpa_count}x ketidakhadiran tanpa keterangan* dalam 30 hari terakhir.\n\n"
                                        . "Catatan ini otomatis diteruskan ke Wali Kelas dan Guru BK untuk pembinaan. Mohon segera mengonfirmasi alasan ketidakhadiran ananda kepada pihak sekolah. Terima kasih.";
                            } else {
                                $wa_msg = "Yth. Bpk/Ibu " . $p_info['parent_name'] . ", ananda " . $p_info['student_name'] . " hari ini (" . date('d M Y', strtotime($attendance_date)) . ") tercatat " . strtoupper($st_val) . " pada KBM sekolah" . ($note_val ? " (Catatan: $note_val)" : "") . ". Mohon konfirmasi atau hubungi wali kelas. Terima kasih.";
                            }
                            // Tampung ke antrean memori sementara agar tidak mengunci transaksi database
                            $wa_queue[] = [
                                'phone' => $p_info['parent_phone'],
                                'name' => $p_info['parent_name'],
                                'msg' => $wa_msg
                            ];
                        }
                    } catch (Exception $e_wa) {
                        // Jangan hentikan transaksi presensi jika query persiapan WA error
                    }
                }
            }

            // Commit transaksi database terlebih dahulu agar baris tabel tidak ter-lock
            $pdo->commit();
            $message = __tf('presensi.attendance.msg_saved', ['date' => date('d M Y', strtotime($attendance_date))], 'Presensi tanggal :date berhasil disimpan!');
            $message_type = "success";

            // Eksekusi pengiriman WA di luar transaksi database
            foreach ($wa_queue as $wq) {
                try {
                    sendWhatsAppNotification($pdo, $wq['phone'], $wq['name'], $wq['msg'], 'presensi');
                } catch (Exception $e_send) {}
            }
            foreach ($absence_notify_queue as $anq) {
                try {
                    notifyParentAbsence($pdo, $anq['student_id'], $anq['status'], $attendance_date, $anq['notes']);
                } catch (Exception $e_abs) {}
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = __t('presensi.attendance.err_save', 'Gagal menyimpan presensi: ') . $e->getMessage();
            $message_type = "error";
        }
    }
    } // end CSRF check
}

// -------------------------------------------------------------
// 2. DATA UNTUK GURU / STAF / ADMIN
// -------------------------------------------------------------
$selected_date = $_GET['date'] ?? date('Y-m-d');
$active_tab = $_GET['tab'] ?? 'input'; // 'input' atau 'rekap'
$selected_month = $_GET['month'] ?? date('m');
$selected_year = $_GET['year'] ?? date('Y');
$selected_class_id = isset($_GET['class_id']) && $_GET['class_id'] !== '' ? (int)$_GET['class_id'] : 0;

// Daftar semua kelas untuk filter presensi
$all_classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();

$students = [];
$daily_attendance = [];
$monthly_recap = [];

if ($can_manage) {
    // Ambil siswa dengan filter kelas opsional
    $sql_students = "SELECT u.id, u.name, u.email, u.phone, u.class_id, c.name as class_name 
                     FROM users u 
                     LEFT JOIN classes c ON u.class_id = c.id 
                     WHERE u.role = 'siswa' AND (u.status = 'aktif' OR u.status IS NULL)";
    $params_students = [];
    if ($selected_class_id > 0) {
        $sql_students .= " AND u.class_id = ?";
        $params_students[] = $selected_class_id;
    }
    $sql_students .= " ORDER BY c.name ASC, u.name ASC";
    $stmt_students = $pdo->prepare($sql_students);
    $stmt_students->execute($params_students);
    $students = $stmt_students->fetchAll();

    // Presensi pada tanggal terpilih
    $stmt_daily = $pdo->prepare("SELECT student_id, status, notes FROM student_attendance WHERE date = ?");
    $stmt_daily->execute([$selected_date]);
    while ($row = $stmt_daily->fetch()) {
        $daily_attendance[$row['student_id']] = [
            'status' => $row['status'],
            'notes' => $row['notes']
        ];
    }

    // Rekapitulasi bulanan
    $sql_recap = "
        SELECT 
            u.id as student_id,
            u.name as student_name,
            u.email as student_email,
            c.name as class_name,
            COUNT(CASE WHEN sa.status = 'hadir' THEN 1 END) as total_hadir,
            COUNT(CASE WHEN sa.status = 'terlambat' THEN 1 END) as total_terlambat,
            COUNT(CASE WHEN sa.status = 'sakit' THEN 1 END) as total_sakit,
            COUNT(CASE WHEN sa.status = 'izin' THEN 1 END) as total_izin,
            COUNT(CASE WHEN sa.status = 'alpa' THEN 1 END) as total_alpa,
            COUNT(sa.id) as total_recorded
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        LEFT JOIN student_attendance sa ON u.id = sa.student_id 
            AND MONTH(sa.date) = ? AND YEAR(sa.date) = ?
        WHERE u.role = 'siswa' AND (u.status = 'aktif' OR u.status IS NULL)
    ";
    $params_recap = [$selected_month, $selected_year];
    if ($selected_class_id > 0) {
        $sql_recap .= " AND u.class_id = ?";
        $params_recap[] = $selected_class_id;
    }
    $sql_recap .= " GROUP BY u.id, u.name, u.email, c.name ORDER BY c.name ASC, u.name ASC";
    $stmt_recap = $pdo->prepare($sql_recap);
    $stmt_recap->execute($params_recap);
    $monthly_recap = $stmt_recap->fetchAll();
} else {
    // -------------------------------------------------------------
    // 3. DATA UNTUK SISWA & ORANG TUA
    // -------------------------------------------------------------
    // -12 fix: Jangan fallback ke siswa random. Cari siswa yang memang terhubung via parent_students
    $target_student_id = $user_id;
    $linked_student = null;
    $parent_children = [];
    if ($user_role === 'orang_tua') {
        try {
            $stmt_child = $pdo->prepare("
                SELECT u.id, u.name, u.nisn, c.name as class_name 
                FROM parent_students ps
                JOIN users u ON ps.student_id = u.id
                LEFT JOIN classes c ON u.class_id = c.id
                WHERE ps.parent_id = ? 
                ORDER BY u.name ASC
            ");
            $stmt_child->execute([$user_id]);
            $parent_children = $stmt_child->fetchAll();
            $p_kids_ids = array_map('intval', array_column($parent_children, 'id'));

            $req_kid = isset($_GET['student_id']) && is_numeric($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['child_id']) ? (int)$_GET['child_id'] : 0);
            if ($req_kid > 0 && in_array($req_kid, $p_kids_ids, true)) {
                $target_student_id = $req_kid;
            } else {
                $target_student_id = !empty($p_kids_ids) ? (int)$p_kids_ids[0] : 0;
            }

            foreach ($parent_children as $pk) {
                if ((int)$pk['id'] === $target_student_id) {
                    $linked_student = $pk;
                    break;
                }
            }
        } catch (Exception $e) {}
    }

    // Riwayat presensi siswa
    $stmt_history = $pdo->prepare("
        SELECT sa.*, r.name as recorded_by_name
        FROM student_attendance sa
        LEFT JOIN users r ON sa.recorded_by = r.id
        WHERE sa.student_id = ?
        ORDER BY sa.date DESC
        LIMIT 60
    ");
    $stmt_history->execute([$target_student_id]);
    $student_history = $stmt_history->fetchAll();

    // Ringkasan metrik kehadiran
    $stmt_stats = $pdo->prepare("
        SELECT 
            COUNT(CASE WHEN status = 'hadir' THEN 1 END) as hadir,
            COUNT(CASE WHEN status = 'terlambat' THEN 1 END) as terlambat,
            COUNT(CASE WHEN status = 'sakit' THEN 1 END) as sakit,
            COUNT(CASE WHEN status = 'izin' THEN 1 END) as izin,
            COUNT(CASE WHEN status = 'alpa' THEN 1 END) as alpa,
            COUNT(*) as total
        FROM student_attendance
        WHERE student_id = ?
    ");
    $stmt_stats->execute([$target_student_id]);
    $student_stats = $stmt_stats->fetch() ?: ['hadir' => 0, 'terlambat' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0, 'total' => 0];
    
    $total_days = (int) ($student_stats['total'] ?? 0);
    $hadir_days = (int) ($student_stats['hadir'] ?? 0) + (int) ($student_stats['terlambat'] ?? 0);
    $attendance_rate = $total_days > 0 ? round(($hadir_days / $total_days) * 100, 1) : 100;
}

$page_title = __t('presensi.attendance.title', 'Presensi Siswa');
require_once __DIR__ . "/../includes/header.php";

// Helper nama hari dalam bahasa Indonesia
if (!function_exists('hariIndo')) {
    function hariIndo($dateStr) {
        $days = [
            'Sunday' => __t('date.day.sunday', 'Minggu'), 'Monday' => __t('date.day.monday', 'Senin'), 'Tuesday' => __t('date.day.tuesday', 'Selasa'),
            'Wednesday' => __t('date.day.wednesday', 'Rabu'), 'Thursday' => __t('date.day.thursday', 'Kamis'), 'Friday' => __t('date.day.friday', 'Jumat'), 'Saturday' => __t('date.day.saturday', 'Sabtu')
        ];
        $dayEng = date('l', strtotime($dateStr));
        return $days[$dayEng] ?? $dayEng;
    }
}
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <div class="flex items-center gap-3">
            <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-emerald-500/20 text-emerald-400 text-lg border border-emerald-500/30 shadow-lg shadow-emerald-500/10">
                <i class="fa-solid fa-calendar-check"></i>
            </span>
            <div>
                <h1 class="text-2xl font-bold text-white tracking-tight"><?= htmlspecialchars(__t('presensi.attendance.title', 'Presensi Siswa')) ?></h1>
                <p class="text-sm text-slate-400">
                    <?= $can_manage ? htmlspecialchars(__t('presensi.attendance.subtitle_staff', 'Pencatatan kehadiran harian dan rekapitulasi statistik kehadiran siswa')) : htmlspecialchars(__t('presensi.attendance.subtitle_student', 'Pantau riwayat dan statistik kehadiran belajar di sekolah')) ?>
                </p>
            </div>
        </div>
    </div>

    <?php if ($can_manage): ?>
        <div class="flex items-center gap-2 bg-white/5 border border-white/10 p-1.5 rounded-2xl">
            <a href="attendance.php?tab=input&date=<?= htmlspecialchars($selected_date) ?>" 
               class="px-4 py-2 rounded-xl text-sm font-medium transition inline-flex items-center gap-2 <?= $active_tab === 'input' ? 'bg-blue-600 text-white shadow-lg shadow-blue-600/30' : 'text-slate-400 hover:text-white' ?>">
                <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('presensi.attendance.tab_input', 'Input Presensi')) ?>
            </a>
            <a href="attendance.php?tab=rekap&month=<?= $selected_month ?>&year=<?= $selected_year ?>" 
               class="px-4 py-2 rounded-xl text-sm font-medium transition inline-flex items-center gap-2 <?= $active_tab === 'rekap' ? 'bg-blue-600 text-white shadow-lg shadow-blue-600/30' : 'text-slate-400 hover:text-white' ?>">
                <i class="fa-solid fa-chart-column"></i> <?= htmlspecialchars(__t('presensi.attendance.tab_recap', 'Rekapitulasi')) ?>
            </a>
        </div>
    <?php endif; ?>
</div>

<!-- Alert Notifikasi -->
<?php if ($message): ?>
    <div class="mb-6 rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
        <div class="flex items-center gap-3">
            <span class="text-base"><i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-amber-400' ?>"></i></span>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <button onclick="this.parentElement.remove()" class="text-xs font-semibold opacity-70 hover:opacity-100"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<?php if ($can_manage && $active_tab === 'input'): ?>
    <!-- ========================================================= -->
    <!-- VIEW GURU / STAF / ADMIN: INPUT PRESENSI HARIAN -->
    <!-- ========================================================= -->
    
    <!-- Filter Tanggal & Aksi Cepat -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-6 backdrop-blur shadow-xl mb-6">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <form method="GET" action="attendance.php" class="flex flex-wrap items-center gap-3">
                <input type="hidden" name="tab" value="input">
                <label for="date" class="text-sm font-semibold text-slate-300 flex items-center gap-2">
                    <span><?= htmlspecialchars(__t('presensi.attendance.select_date', 'Pilih Tanggal:')) ?></span>
                </label>
                <input type="date" 
                       id="date"
                       name="date" 
                       value="<?= htmlspecialchars($selected_date) ?>" 
                       onchange="this.form.submit()"
                       class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500">
                <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <option value="0"><?= htmlspecialchars(__t('presensi.attendance.all_classes', '-- Semua Rombel / Kelas --')) ?></option>
                    <?php foreach ($all_classes as $cls): ?>
                        <option value="<?= $cls['id'] ?>" <?= $selected_class_id === (int)$cls['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars(__t('presensi.attendance.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($cls['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="text-xs font-medium text-slate-400 bg-white/5 border border-white/10 px-3 py-2 rounded-xl">
                    <?= hariIndo($selected_date) ?>, <?= date('d M Y', strtotime($selected_date)) ?>
                </span>
            </form>

            <div class="flex items-center gap-2">
                <button type="button" 
                        onclick="markAllStatus('hadir')"
                        class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3.5 py-2 text-xs font-semibold text-emerald-300 transition hover:bg-emerald-500/20 shadow-sm inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-check-double"></i> <?= htmlspecialchars(__t('presensi.attendance.mark_all_present', 'Tandai Semua Hadir')) ?>
                </button>
                <button type="button" 
                        onclick="markAllStatus('izin')"
                        class="rounded-xl border border-blue-500/30 bg-blue-500/10 px-3.5 py-2 text-xs font-semibold text-blue-300 transition hover:bg-blue-500/20 shadow-sm inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-envelope"></i> <?= htmlspecialchars(__t('presensi.attendance.mark_all_permit', 'Semua Izin')) ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Form Input Presensi -->
    <form method="POST" action="attendance.php?tab=input&date=<?= htmlspecialchars($selected_date) ?>&class_id=<?= $selected_class_id ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_attendance">
        <input type="hidden" name="attendance_date" value="<?= htmlspecialchars($selected_date) ?>">

        <div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-xl backdrop-blur">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm text-slate-300">
                    <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                        <tr>
                            <th class="px-6 py-4"><?= htmlspecialchars(__t('presensi.attendance.th_no', 'No')) ?></th>
                            <th class="px-6 py-4"><?= htmlspecialchars(__t('presensi.attendance.th_student_name', 'Nama Siswa')) ?></th>
                            <th class="px-6 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_attendance_status', 'Status Kehadiran')) ?></th>
                            <th class="px-6 py-4"><?= htmlspecialchars(__t('presensi.attendance.th_notes', 'Keterangan / Catatan')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        <?php if (empty($students)): ?>
                            <tr>
                                <td colspan="4" class="px-6 py-12 text-center text-slate-400">
                                    <span class="text-3xl block mb-2 text-slate-500"><i class="fa-solid fa-users"></i></span>
                                    <?= htmlspecialchars(__t('presensi.attendance.empty_students', 'Belum ada data akun siswa yang terdaftar di sistem.')) ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($students as $index => $stu): 
                                $current_status = $daily_attendance[$stu['id']]['status'] ?? 'hadir';
                                $current_notes = $daily_attendance[$stu['id']]['notes'] ?? '';
                            ?>
                                <tr class="hover:bg-white/[0.02] transition">
                                    <td class="px-6 py-4 font-mono text-xs text-slate-500">
                                        <?= $index + 1 ?>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="flex items-center gap-3">
                                            <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-blue-600/20 text-blue-400 font-bold text-sm border border-blue-500/20">
                                                <?= strtoupper(substr($stu['name'], 0, 1)) ?>
                                            </div>
                                            <div>
                                                <p class="font-semibold text-white"><?= htmlspecialchars($stu['name']) ?></p>
                                                <p class="text-xs text-slate-400"><?= htmlspecialchars($stu['email']) ?></p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="flex items-center justify-center gap-2">
                                            <!-- Hadir -->
                                            <label class="cursor-pointer inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-white/5 bg-slate-950/80 text-xs font-medium text-slate-300 has-[:checked]:border-emerald-500/50 has-[:checked]:bg-emerald-500/20 has-[:checked]:text-emerald-300 transition">
                                                <input type="radio" 
                                                       name="status[<?= $stu['id'] ?>]" 
                                                       value="hadir" 
                                                       class="radio-status radio-hadir accent-emerald-500" 
                                                       <?= $current_status === 'hadir' ? 'checked' : '' ?>>
                                                <span><?= htmlspecialchars(__t('presensi.attendance.status_present', 'Hadir')) ?></span>
                                            </label>

                                            <!-- Terlambat -->
                                            <label class="cursor-pointer inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-white/5 bg-slate-950/80 text-xs font-medium text-slate-300 has-[:checked]:border-orange-500/50 has-[:checked]:bg-orange-500/20 has-[:checked]:text-orange-300 transition">
                                                <input type="radio" 
                                                       name="status[<?= $stu['id'] ?>]" 
                                                       value="terlambat" 
                                                       class="radio-status radio-terlambat accent-orange-500" 
                                                       <?= $current_status === 'terlambat' ? 'checked' : '' ?>>
                                                <span><?= htmlspecialchars(__t('presensi.attendance.status_late', 'Terlambat')) ?></span>
                                            </label>

                                            <!-- Sakit -->
                                            <label class="cursor-pointer inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-white/5 bg-slate-950/80 text-xs font-medium text-slate-300 has-[:checked]:border-amber-500/50 has-[:checked]:bg-amber-500/20 has-[:checked]:text-amber-300 transition">
                                                <input type="radio" 
                                                       name="status[<?= $stu['id'] ?>]" 
                                                       value="sakit" 
                                                       class="radio-status radio-sakit accent-amber-500" 
                                                       <?= $current_status === 'sakit' ? 'checked' : '' ?>>
                                                <span><?= htmlspecialchars(__t('presensi.attendance.status_sick', 'Sakit')) ?></span>
                                            </label>

                                            <!-- Izin -->
                                            <label class="cursor-pointer inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-white/5 bg-slate-950/80 text-xs font-medium text-slate-300 has-[:checked]:border-blue-500/50 has-[:checked]:bg-blue-500/20 has-[:checked]:text-blue-300 transition">
                                                <input type="radio" 
                                                       name="status[<?= $stu['id'] ?>]" 
                                                       value="izin" 
                                                       class="radio-status radio-izin accent-blue-500" 
                                                       <?= $current_status === 'izin' ? 'checked' : '' ?>>
                                                <span><?= htmlspecialchars(__t('presensi.attendance.status_permit', 'Izin')) ?></span>
                                            </label>

                                            <!-- Alpa -->
                                            <label class="cursor-pointer inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-white/5 bg-slate-950/80 text-xs font-medium text-slate-300 has-[:checked]:border-rose-500/50 has-[:checked]:bg-rose-500/20 has-[:checked]:text-rose-300 transition">
                                                <input type="radio" 
                                                       name="status[<?= $stu['id'] ?>]" 
                                                       value="alpa" 
                                                       class="radio-status radio-alpa accent-rose-500" 
                                                       <?= $current_status === 'alpa' ? 'checked' : '' ?>>
                                                <span><?= htmlspecialchars(__t('presensi.attendance.status_absent', 'Alpa')) ?></span>
                                            </label>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <input type="text" 
                                               name="notes[<?= $stu['id'] ?>]" 
                                               value="<?= htmlspecialchars($current_notes) ?>" 
                                               placeholder="<?= htmlspecialchars(__t('presensi.attendance.notes_placeholder', 'Opsional (cth: Surat dokter / Acara keluarga)'), ENT_QUOTES, 'UTF-8') ?>" 
                                               class="w-full max-w-xs rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white placeholder-slate-500 focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="border-t border-white/10 bg-slate-950/50 p-4 sm:p-6 flex items-center justify-between">
                <p class="text-xs text-slate-400">
                    <?= htmlspecialchars(__t('presensi.attendance.total_students', 'Total Siswa:')) ?> <strong class="text-white"><?= count($students) ?></strong> <?= htmlspecialchars(__t('presensi.attendance.students_unit', 'anak')) ?>
                </p>
                <button type="submit" 
                        class="rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 px-6 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 transition hover:from-blue-500 hover:to-indigo-500 inline-flex items-center gap-2">
                    <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('presensi.attendance.save_today', 'Simpan Presensi Hari Ini')) ?>
                </button>
            </div>
        </div>
    </form>

<?php elseif ($can_manage && $active_tab === 'rekap'): ?>
    <!-- ========================================================= -->
    <!-- VIEW GURU / STAF / ADMIN: REKAPITULASI BULANAN -->
    <!-- ========================================================= -->

    <!-- Filter Bulan & Tahun -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-6 backdrop-blur shadow-xl mb-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <form method="GET" action="attendance.php" class="flex flex-wrap items-center gap-3">
                <input type="hidden" name="tab" value="rekap">
                <label class="text-sm font-semibold text-slate-300"><?= htmlspecialchars(__t('presensi.attendance.select_period', 'Pilih Periode:')) ?></label>
                
                <select name="class_id" 
                        onchange="this.form.submit()" 
                        class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <option value="0"><?= htmlspecialchars(__t('presensi.attendance.all_classes', '-- Semua Rombel / Kelas --')) ?></option>
                    <?php foreach ($all_classes as $cls): ?>
                        <option value="<?= $cls['id'] ?>" <?= $selected_class_id === (int)$cls['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars(__t('presensi.attendance.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($cls['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="month" 
                        onchange="this.form.submit()" 
                        class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <?php 
                    $months = [
                        '01' => __t('date.month.january', 'Januari'), '02' => __t('date.month.february', 'Februari'), '03' => __t('date.month.march', 'Maret'), '04' => __t('date.month.april', 'April'),
                        '05' => __t('date.month.may', 'Mei'), '06' => __t('date.month.june', 'Juni'), '07' => __t('date.month.july', 'Juli'), '08' => __t('date.month.august', 'Agustus'),
                        '09' => __t('date.month.september', 'September'), '10' => __t('date.month.october', 'Oktober'), '11' => __t('date.month.november', 'November'), '12' => __t('date.month.december', 'Desember')
                    ];
                    foreach ($months as $k => $v): ?>
                        <option value="<?= $k ?>" <?= $selected_month === $k ? 'selected' : '' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="year" 
                        onchange="this.form.submit()" 
                        class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                    <?php for ($y = date('Y') - 1; $y <= date('Y') + 1; $y++): ?>
                        <option value="<?= $y ?>" <?= (int)$selected_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
            </form>

            <div class="flex items-center gap-2">
                <button type="button" 
                        onclick="window.print()" 
                        class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/10 transition inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('presensi.attendance.print_recap', 'Cetak Rekap')) ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Tabel Rekapitulasi -->
    <div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-xl backdrop-blur">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="px-6 py-4"><?= htmlspecialchars(__t('presensi.attendance.th_no', 'No')) ?></th>
                        <th class="px-6 py-4"><?= htmlspecialchars(__t('presensi.attendance.th_student_name', 'Nama Siswa')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_present', 'Hadir (H)')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_late', 'Terlambat (T)')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_sick', 'Sakit (S)')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_permit', 'Izin (I)')) ?></th>
                        <th class="px-4 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_absent', 'Alpa (A)')) ?></th>
                        <th class="px-6 py-4 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_percentage', '% Kehadiran')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($monthly_recap)): ?>
                        <tr>
                            <td colspan="8" class="px-6 py-12 text-center text-slate-400">
                                <?= htmlspecialchars(__t('presensi.attendance.empty_recap', 'Belum ada data presensi pada periode bulan ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($monthly_recap as $i => $rec): 
                            $tot = (int) $rec['total_recorded'];
                            $had = (int) $rec['total_hadir'] + (int) ($rec['total_terlambat'] ?? 0);
                            $pct = ($tot > 0) ? round(($had / $tot) * 100, 1) : 0;
                        ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="px-6 py-4 font-mono text-xs text-slate-500"><?= $i + 1 ?></td>
                                <td class="px-6 py-4">
                                    <p class="font-semibold text-white"><?= htmlspecialchars($rec['student_name']) ?></p>
                                    <p class="text-xs text-slate-400"><?= htmlspecialchars($rec['student_email']) ?></p>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <span class="inline-block px-2.5 py-1 rounded-lg font-semibold text-xs border border-emerald-500/30 bg-emerald-500/10 text-emerald-300">
                                        <?= $rec['total_hadir'] ?>
                                    </span>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <span class="inline-block px-2.5 py-1 rounded-lg font-semibold text-xs border border-orange-500/30 bg-orange-500/10 text-orange-300">
                                        <?= $rec['total_terlambat'] ?? 0 ?>
                                    </span>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <span class="inline-block px-2.5 py-1 rounded-lg font-semibold text-xs border border-amber-500/30 bg-amber-500/10 text-amber-300">
                                        <?= $rec['total_sakit'] ?>
                                    </span>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <span class="inline-block px-2.5 py-1 rounded-lg font-semibold text-xs border border-blue-500/30 bg-blue-500/10 text-blue-300">
                                        <?= $rec['total_izin'] ?>
                                    </span>
                                </td>
                                <td class="px-4 py-4 text-center">
                                    <span class="inline-block px-2.5 py-1 rounded-lg font-semibold text-xs border border-rose-500/30 bg-rose-500/10 text-rose-300">
                                        <?= $rec['total_alpa'] ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-center">
                                    <div class="flex items-center justify-center gap-2">
                                        <div class="w-24 bg-slate-800 rounded-full h-2 overflow-hidden border border-white/5">
                                            <div class="h-2 rounded-full <?= $pct >= 85 ? 'bg-emerald-500' : ($pct >= 70 ? 'bg-amber-500' : 'bg-rose-500') ?>" style="width: <?= $pct ?>%"></div>
                                        </div>
                                        <span class="font-bold text-xs <?= $pct >= 85 ? 'text-emerald-400' : ($pct >= 70 ? 'text-amber-400' : 'text-rose-400') ?>">
                                            <?= $pct ?>%
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php else: ?>
    <!-- ========================================================= -->
    <!-- VIEW SISWA & ORANG TUA: RIWAYAT & STATISTIK PRIBADI -->
    <!-- ========================================================= -->

    <?php if ($user_role === 'orang_tua'): ?>
        <?php if ($linked_student): ?>
            <div class="mb-6 rounded-2xl border border-indigo-500/30 bg-indigo-500/10 p-4 flex flex-wrap items-center justify-between gap-3 text-indigo-200">
                <div class="flex items-center gap-3">
                    <span class="text-xl text-indigo-400"><i class="fa-solid fa-user-graduate"></i></span>
                    <div>
                        <p class="text-xs font-bold text-indigo-400 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.attendance.monitoring_child', 'Memantau Presensi Anak')) ?></p>
                        <p class="text-sm font-semibold text-white"><?= htmlspecialchars($linked_student['name']) ?> <span class="font-mono text-xs text-slate-400">(<?= htmlspecialchars(__t('presensi.attendance.nisn_label', 'NISN:')) ?> <?= htmlspecialchars($linked_student['nisn'] ?? '-') ?>)</span></p>
                    </div>
                </div>
                <?php if (count($parent_children) > 1): ?>
                    <form method="GET" class="inline-flex items-center gap-2">
                        <span class="text-xs font-bold text-indigo-300"><?= htmlspecialchars(__t('presensi.attendance.switch_child', 'Ganti Data Anak:')) ?></span>
                        <select name="student_id" onchange="this.form.submit()" class="rounded-xl border border-indigo-500/40 bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white focus:outline-none">
                            <?php foreach ($parent_children as $pk): ?>
                                <option value="<?= $pk['id'] ?>" <?= ($target_student_id == $pk['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($pk['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="mb-6 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 flex items-center gap-3 text-amber-200">
                <span class="text-xl text-amber-400"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <div>
                    <p class="text-xs font-bold text-amber-400 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.attendance.no_child_title', 'Belum Ada Siswa Terhubung')) ?></p>
                    <p class="text-sm"><?= htmlspecialchars(__t('presensi.attendance.no_child_desc', 'Akun orang tua ini belum terhubung dengan data siswa manapun. Silakan hubungi administrator sekolah.')) ?></p>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- KPI Metrics Grid -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-8">
        <!-- Persentase -->
        <div class="col-span-2 lg:col-span-1 rounded-3xl border border-white/10 bg-gradient-to-br from-blue-900/30 to-slate-900/40 p-5 shadow-xl backdrop-blur">
            <p class="text-xs font-medium text-slate-400 uppercase tracking-wider mb-2"><?= htmlspecialchars(__t('presensi.attendance.attendance_rate', 'Tingkat Kehadiran')) ?></p>
            <div class="flex items-baseline gap-2">
                <span class="text-3xl font-extrabold text-white tracking-tight"><?= $attendance_rate ?>%</span>
                <span class="text-xs font-semibold <?= $attendance_rate >= 85 ? 'text-emerald-400' : ($attendance_rate >= 75 ? 'text-amber-400' : 'text-rose-400') ?>">
                    <?= $attendance_rate >= 85 ? htmlspecialchars(__t('presensi.attendance.rate_excellent', 'Sangat Baik')) : ($attendance_rate >= 75 ? htmlspecialchars(__t('presensi.attendance.rate_good', 'Cukup')) : htmlspecialchars(__t('presensi.attendance.rate_warning', 'Perlu Perhatian'))) ?>
                </span>
            </div>
            <div class="w-full bg-slate-800 rounded-full h-1.5 mt-3 overflow-hidden">
                <div class="h-1.5 rounded-full <?= $attendance_rate >= 85 ? 'bg-emerald-500' : ($attendance_rate >= 75 ? 'bg-amber-500' : 'bg-rose-500') ?>" style="width: <?= $attendance_rate ?>%"></div>
            </div>
        </div>

        <!-- Hadir -->
        <div class="rounded-3xl border border-emerald-500/20 bg-slate-900/60 p-5 shadow-xl backdrop-blur">
            <div class="flex items-center justify-between">
                <p class="text-xs font-medium text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.attendance.status_present', 'Hadir')) ?></p>
                <span class="text-emerald-400"><i class="fa-solid fa-circle-check"></i></span>
            </div>
            <p class="text-2xl font-bold text-emerald-300 mt-2"><?= $student_stats['hadir'] ?? 0 ?></p>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('presensi.attendance.present_desc', 'Hari belajar')) ?></p>
        </div>

        <!-- Sakit -->
        <div class="rounded-3xl border border-amber-500/20 bg-slate-900/60 p-5 shadow-xl backdrop-blur">
            <div class="flex items-center justify-between">
                <p class="text-xs font-medium text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.attendance.status_sick', 'Sakit')) ?></p>
                <span class="text-amber-400"><i class="fa-solid fa-notes-medical"></i></span>
            </div>
            <p class="text-2xl font-bold text-amber-300 mt-2"><?= $student_stats['sakit'] ?? 0 ?></p>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('presensi.attendance.sick_desc', 'Dengan surat')) ?></p>
        </div>

        <!-- Izin -->
        <div class="rounded-3xl border border-blue-500/20 bg-slate-900/60 p-5 shadow-xl backdrop-blur">
            <div class="flex items-center justify-between">
                <p class="text-xs font-medium text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.attendance.status_permit', 'Izin')) ?></p>
                <span class="text-blue-400"><i class="fa-solid fa-envelope"></i></span>
            </div>
            <p class="text-2xl font-bold text-blue-300 mt-2"><?= $student_stats['izin'] ?? 0 ?></p>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('presensi.attendance.permit_desc', 'Dispensasi')) ?></p>
        </div>

        <!-- Alpa -->
        <div class="rounded-3xl border border-rose-500/20 bg-slate-900/60 p-5 shadow-xl backdrop-blur">
            <div class="flex items-center justify-between">
                <p class="text-xs font-medium text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.attendance.status_absent', 'Alpa')) ?></p>
                <span class="text-rose-400"><i class="fa-solid fa-circle-xmark"></i></span>
            </div>
            <p class="text-2xl font-bold text-rose-300 mt-2"><?= $student_stats['alpa'] ?? 0 ?></p>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('presensi.attendance.absent_desc', 'Tanpa keterangan')) ?></p>
        </div>
    </div>

    <!-- Riwayat Tabel Kehadiran -->
    <div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-xl backdrop-blur">
        <div class="border-b border-white/10 px-6 py-4 flex items-center justify-between">
            <h2 class="text-base font-semibold text-white"><?= htmlspecialchars(__t('presensi.attendance.history_title', 'Riwayat Kehadiran Terakhir')) ?></h2>
            <span class="text-xs text-slate-400"><?= htmlspecialchars(__tf('presensi.attendance.history_showing', ['count' => 60], 'Menampilkan :count catatan terbaru')) ?></span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="px-6 py-3.5"><?= htmlspecialchars(__t('presensi.attendance.th_day_date', 'Hari & Tanggal')) ?></th>
                        <th class="px-6 py-3.5 text-center"><?= htmlspecialchars(__t('presensi.attendance.th_status', 'Status')) ?></th>
                        <th class="px-6 py-3.5"><?= htmlspecialchars(__t('presensi.attendance.th_notes', 'Keterangan / Catatan')) ?></th>
                        <th class="px-6 py-3.5"><?= htmlspecialchars(__t('presensi.attendance.th_recorded_by', 'Dicatat Oleh')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($student_history)): ?>
                        <tr>
                            <td colspan="4" class="px-6 py-12 text-center text-slate-400">
                                <span class="text-3xl block mb-2 text-slate-500"><i class="fa-solid fa-clipboard-list"></i></span>
                                <?= htmlspecialchars(__t('presensi.attendance.empty_history', 'Belum ada riwayat catatan presensi untuk akun Anda.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($student_history as $his): ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="px-6 py-4">
                                    <p class="font-medium text-white"><?= hariIndo($his['date']) ?>, <?= date('d M Y', strtotime($his['date'])) ?></p>
                                    <p class="text-xs text-slate-500 font-mono"><?= $his['date'] ?></p>
                                </td>
                                <td class="px-6 py-4 text-center">
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg font-semibold text-xs border <?= getAttendanceBadge($his['status']) ?>">
                                        <?= getAttendanceIcon($his['status']) ?> <?= getAttendanceLabel($his['status']) ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-slate-300">
                                    <?= htmlspecialchars($his['notes'] ?: '-') ?>
                                </td>
                                <td class="px-6 py-4 text-xs text-slate-400">
                                    <?= htmlspecialchars($his['recorded_by_name'] ?? __t('presensi.attendance.academic_bureau', 'Biro Akademik')) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

<script>
function markAllStatus(status) {
    const radios = document.querySelectorAll('.radio-' + status);
    radios.forEach(radio => {
        radio.checked = true;
    });
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
