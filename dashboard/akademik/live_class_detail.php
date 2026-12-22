<?php
/**
 * Detail & Ruang Kelas Live.
 * Menangani kehadiran, embed Jitsi, lampiran sesi, presensi manual, umpan balik,
 * rekaman/notulen, dan ekspor CSV.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/live_class_helper.php';
require_once __DIR__ . '/../../config/upload_helper.php';
requireLogin();

initLiveClassTables($pdo);
refreshLiveClassStatuses($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$user_name = $_SESSION['user_name'] ?? 'Pengguna';

$lc_id = (int)($_GET['id'] ?? 0);
if ($lc_id <= 0) {
    header('Location: live_classes.php?msg=invalid');
    exit;
}

$stmt = $pdo->prepare("
    SELECT lc.*, u.name AS teacher_name, u.nip AS teacher_nip, c.name AS class_name
    FROM live_classes lc
    LEFT JOIN users u ON lc.teacher_id = u.id
    LEFT JOIN classes c ON lc.class_id = c.id
    WHERE lc.id = ? LIMIT 1
");
$stmt->execute([$lc_id]);
$session = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$session) {
    header('Location: live_classes.php?msg=invalid');
    exit;
}
if (!canAccessLiveClass($pdo, $session, $user_role, $user_id)) {
    header('Location: live_classes.php?msg=unauthorized');
    exit;
}

$can_manage = canManageLiveClass($session, $user_role, $user_id);
$can_join = canJoinLiveClass($pdo, $session, $user_role, $user_id);
$is_joinable = isLiveClassJoinable($session);
$safe_meeting_url = normalizeLiveClassMeetingUrl($session['meeting_url']);
$jitsi_room = '';
if ($session['platform'] === 'jitsi' && $safe_meeting_url) {
    $jitsi_room = trim((string)parse_url($safe_meeting_url, PHP_URL_PATH), '/');
}

$message = '';
$message_type = 'success';
$flash_map = [
    'joined'           => [__t('akademik.live_class_detail.kehadiran_tercatat', 'Kehadiran tercatat. Selamat mengikuti kelas!'), 'success'],
    'left'             => [__t('akademik.live_class_detail.durasi_disimpan', 'Durasi kehadiran Anda berhasil disimpan.'), 'success'],
    'presence_saved'   => [__t('akademik.live_class_detail.presensi_diperbarui', 'Data presensi peserta berhasil diperbarui.'), 'success'],
    'resource_added'   => [__t('akademik.live_class_detail.lampiran_ditambahkan', 'Lampiran berhasil ditambahkan ke sesi.'), 'success'],
    'resource_removed' => [__t('akademik.live_class_detail.lampiran_dihapus', 'Lampiran berhasil dihapus.'), 'success'],
    'feedback_saved'   => [__t('akademik.live_class_detail.umpan_balik_tersimpan', 'Umpan balik Anda tersimpan. Terima kasih!'), 'success'],
    'meta_saved'       => [__t('akademik.live_class_detail.rekaman_tersimpan', 'Rekaman/notulen sesi berhasil disimpan.'), 'success'],
    'absence_saved'    => [__t('akademik.live_class_detail.absensi_terkirim', 'Keterangan ketidakhadiran berhasil dikirim.'), 'success'],
];
if (!empty($_GET['msg']) && isset($flash_map[$_GET['msg']])) {
    [$message, $message_type] = $flash_map[$_GET['msg']];
}

// -----------------------------------------------------------------------------
// POST HANDLER
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('akademik.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        $device = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'), 0, 250);
        $ip = function_exists('getClientIp') ? getClientIp() : null;
        $redirect_back = 'live_class_detail.php?id=' . $lc_id;

        // 1. HADIR & GABUNG
        if ($action === 'join_live') {
            if (!$can_join) {
                $message = __t('akademik.live_class_detail.anda_tidak_dapat_bergabung_pada_sesi_ini', 'Anda tidak dapat bergabung pada sesi ini (kelas tidak sesuai, jadwal berakhir, atau peran tidak diizinkan).');
                $message_type = 'error';
            } elseif (!$safe_meeting_url) {
                $message = __t('akademik.live_class_detail.tautan_meeting_sesi_ini_belum_valid', 'Tautan meeting sesi ini belum valid. Hubungi guru pengampu.');
                $message_type = 'error';
            } elseif (!$session['allow_self_attendance'] && !$can_manage) {
                $message = __t('akademik.live_class_detail.presensi_sesi_ini_ditandai_oleh_guru', 'Presensi sesi ini ditandai oleh guru. Hubungi pembina untuk kehadiran Anda.');
                $message_type = 'error';
            } else {
                try {
                    $stmt_join = $pdo->prepare("
                        INSERT INTO live_class_attendance (live_class_id, user_id, status, joined_at, ip_address, device)
                        VALUES (?, ?, 'hadir', NOW(), ?, ?)
                        ON DUPLICATE KEY UPDATE
                            joined_at = IF(left_at IS NULL AND status = 'hadir', joined_at, NOW()),
                            left_at = NULL,
                            status = 'hadir',
                            ip_address = VALUES(ip_address),
                            device = VALUES(device)
                    ");
                    $stmt_join->execute([$lc_id, $user_id, $ip, $device]);
                    logActivity($pdo, 'JOIN_LIVE_CLASS', 'Bergabung ke sesi ID #' . $lc_id);

                    if ($session['platform'] !== 'jitsi' && $safe_meeting_url) {
                        header('Location: ' . $safe_meeting_url);
                        exit;
                    }
                    header('Location: ' . $redirect_back . '?msg=joined#ruang');
                    exit;
                } catch (Exception $e_join) {
                    $message = __t('akademik.live_class_detail.gagal_mencatat_kehadiran', 'Gagal mencatat kehadiran: ') . $e_join->getMessage();
                    $message_type = 'error';
                }
            }
        }

        // 2. KELUAR / SIMPAN DURASI
        elseif ($action === 'leave_live') {
            $pdo->prepare("
                UPDATE live_class_attendance
                SET left_at = NOW(),
                    minutes_attended = minutes_attended + GREATEST(0, TIMESTAMPDIFF(MINUTE, joined_at, NOW()))
                WHERE live_class_id = ? AND user_id = ? AND left_at IS NULL AND joined_at IS NOT NULL
            ")->execute([$lc_id, $user_id]);
            header('Location: ' . $redirect_back . '?msg=left');
            exit;
        }

        // 3. KETERANGAN IZIN / SAKIT MANDIRI
        elseif ($action === 'self_absence') {
            $absence_status = in_array($_POST['absence_status'] ?? '', ['izin', 'sakit'], true) ? $_POST['absence_status'] : 'izin';
            $absence_notes = mb_substr(trim($_POST['absence_notes'] ?? ''), 0, 255);

            if (!$can_join) {
                $message = __t('akademik.live_class_detail.anda_tidak_terdaftar_sebagai_peserta_sesi', 'Anda tidak terdaftar sebagai peserta sesi ini.');
                $message_type = 'error';
            } elseif (!$session['allow_self_attendance'] && !$can_manage) {
                $message = __t('akademik.live_class_detail.presensi_sesi_ini_ditandai_oleh_guru_2', 'Presensi sesi ini ditandai oleh guru. Hubungi pembina untuk keterangan Anda.');
                $message_type = 'error';
            } else {
                $stmt_abs = $pdo->prepare("
                    INSERT INTO live_class_attendance (live_class_id, user_id, status, notes)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE status = VALUES(status), notes = VALUES(notes)
                ");
                $stmt_abs->execute([$lc_id, $user_id, $absence_status, $absence_notes ?: null]);
                logActivity($pdo, 'LIVE_CLASS_ABSENCE', 'Sesi ID #' . $lc_id . ': ' . $absence_status);
                header('Location: ' . $redirect_back . '?msg=absence_saved');
                exit;
            }
        }

        // 4. PRESENSI MANUAL OLEH GURU/ADMIN
        elseif ($action === 'bulk_mark_attendance' && $can_manage) {
            $statuses = $_POST['status'] ?? [];
            $notes = $_POST['notes'] ?? [];
            $valid = ['hadir', 'izin', 'sakit', 'alpa'];

            $stmt_rows = $pdo->prepare("SELECT user_id FROM live_class_attendance WHERE live_class_id = ?");
            $stmt_rows->execute([$lc_id]);
            $allowed_ids = array_map('intval', $stmt_rows->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($session['class_id'])) {
                $stmt_class_students = $pdo->prepare("SELECT id FROM users WHERE role = 'siswa' AND class_id = ?");
                $stmt_class_students->execute([(int)$session['class_id']]);
                $allowed_ids = array_values(array_unique(array_merge($allowed_ids, array_map('intval', $stmt_class_students->fetchAll(PDO::FETCH_COLUMN)))));
            }

            $stmt_upsert = $pdo->prepare("
                INSERT INTO live_class_attendance (live_class_id, user_id, status, notes, marked_by)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE status = VALUES(status), notes = VALUES(notes), marked_by = VALUES(marked_by)
            ");
            $saved = 0;
            foreach ($allowed_ids as $uid_row) {
                if (!isset($statuses[$uid_row]) || !in_array($statuses[$uid_row], $valid, true)) {
                    continue;
                }
                $note = mb_substr(trim((string)($notes[$uid_row] ?? '')), 0, 255);
                $stmt_upsert->execute([$lc_id, $uid_row, $statuses[$uid_row], $note ?: null, $user_id]);
                $saved++;
            }
            logActivity($pdo, 'MARK_LIVE_CLASS_ATTENDANCE', 'Sesi ID #' . $lc_id . ', ' . $saved . ' peserta');
            header('Location: ' . $redirect_back . '?msg=presence_saved#presensi');
            exit;
        }

        // 5. TAMBAH LAMPIRAN SESI
        elseif ($action === 'add_resource' && $can_manage) {
            $resource_type = in_array($_POST['resource_type'] ?? '', ['materi', 'tugas', 'ujian', 'tautan'], true) ? $_POST['resource_type'] : 'tautan';
            $resource_id = (int)($_POST['resource_id'] ?? 0);
            $resource_title = trim($_POST['resource_title'] ?? '');
            $resource_url = trim($_POST['resource_url'] ?? '');
            $resolved_title = '';
            $resolved_url = '';

            if ($resource_type === 'materi' && $resource_id > 0) {
                $stmt_res = $pdo->prepare("SELECT title, file_url, link_url FROM learning_materials WHERE id = ?");
                $stmt_res->execute([$resource_id]);
                $row = $stmt_res->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $resolved_title = (string)$row['title'];
                    $resolved_url = (string)($row['link_url'] ?: $row['file_url']);
                }
            } elseif ($resource_type === 'tugas' && $resource_id > 0) {
                $stmt_res = $pdo->prepare("SELECT title FROM assignments WHERE id = ?");
                $stmt_res->execute([$resource_id]);
                $resolved_title = (string)($stmt_res->fetchColumn() ?: '');
                $resolved_url = 'assignments.php';
            } elseif ($resource_type === 'ujian' && $resource_id > 0) {
                $stmt_res = $pdo->prepare("SELECT title FROM exams WHERE id = ?");
                $stmt_res->execute([$resource_id]);
                $resolved_title = (string)($stmt_res->fetchColumn() ?: '');
                $resolved_url = '../Modul-ujian/exams.php';
            } else {
                $resource_type = 'tautan';
                $resolved_title = $resource_title;
                $normalized = normalizeLiveClassMeetingUrl($resource_url);
                if ($normalized === null) {
                    $resolved_title = '';
                } else {
                    $resolved_url = $normalized;
                }
            }

            if ($resolved_title === '') {
                $message = __t('akademik.live_class_detail.judul_lampiran_tidak_valid_pilih_sumber', 'Judul/lampiran tidak valid. Pilih sumber daya yang ada atau isi tautan dengan benar.');
                $message_type = 'error';
            } else {
                $stmt_add_res = $pdo->prepare("INSERT INTO live_class_resources (live_class_id, resource_type, resource_id, title, url, created_by) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt_add_res->execute([$lc_id, $resource_type, $resource_id > 0 ? $resource_id : null, $resolved_title, $resolved_url ?: null, $user_id]);
                header('Location: ' . $redirect_back . '?msg=resource_added#lampiran');
                exit;
            }
        }

        // 6. HAPUS LAMPIRAN
        elseif ($action === 'remove_resource' && $can_manage) {
            $pdo->prepare("DELETE FROM live_class_resources WHERE id = ? AND live_class_id = ?")->execute([(int)($_POST['resource_id'] ?? 0), $lc_id]);
            header('Location: ' . $redirect_back . '?msg=resource_removed#lampiran');
            exit;
        }

        // 7. UMPAN BALIK SISWA
        elseif ($action === 'submit_feedback') {
            $rating = max(1, min(5, (int)($_POST['rating'] ?? 5)));
            $feedback = mb_substr(trim($_POST['feedback'] ?? ''), 0, 2000);

            $stmt_is_student = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'siswa'");
            $stmt_is_student->execute([$user_id]);
            if (!$stmt_is_student->fetchColumn() || !canAccessLiveClass($pdo, $session, 'siswa', $user_id)) {
                $message = __t('akademik.live_class_detail.hanya_peserta_didik_pada_sesi_ini_yang', 'Hanya peserta didik pada sesi ini yang dapat mengirim umpan balik.');
                $message_type = 'error';
            } else {
                $stmt_fb = $pdo->prepare("
                    INSERT INTO live_class_feedback (live_class_id, student_id, rating, feedback)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE rating = VALUES(rating), feedback = VALUES(feedback)
                ");
                $stmt_fb->execute([$lc_id, $user_id, $rating, $feedback ?: null]);
                header('Location: ' . $redirect_back . '?msg=feedback_saved#umpanbalik');
                exit;
            }
        }

        // 8. REKAMAN / NOTULEN
        elseif ($action === 'update_meta' && $can_manage) {
            $recording_input = trim($_POST['recording_url'] ?? '');
            $recording_url = $recording_input !== '' ? normalizeLiveClassMeetingUrl($recording_input) : '';
            if ($recording_input !== '' && $recording_url === null) {
                $message = __t('akademik.live_class_detail.url_rekaman_harus_berupa_tautan_http', 'URL rekaman harus berupa tautan http/https yang valid.');
                $message_type = 'error';
            } else {
                $minutes_notes = trim($_POST['minutes_notes'] ?? '');
                $pdo->prepare("UPDATE live_classes SET recording_url = ?, minutes_notes = ? WHERE id = ?")
                    ->execute([$recording_url ?: null, $minutes_notes ?: null, $lc_id]);
                header('Location: ' . $redirect_back . '?msg=meta_saved#meta');
                exit;
            }
        }
    }
}

// -----------------------------------------------------------------------------
// DATA TAMPILAN
// -----------------------------------------------------------------------------
$stmt_att = $pdo->prepare("
    SELECT lca.*, u.name AS user_name, u.role, u.nisn, c.name AS class_name
    FROM live_class_attendance lca
    JOIN users u ON lca.user_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE lca.live_class_id = ?
    ORDER BY FIELD(lca.status, 'hadir', 'izin', 'sakit', 'alpa'), u.name ASC
");
$stmt_att->execute([$lc_id]);
$attendance_rows = $stmt_att->fetchAll(PDO::FETCH_ASSOC);

$my_attendance = null;
foreach ($attendance_rows as $att_row) {
    if ((int)$att_row['user_id'] === $user_id) {
        $my_attendance = $att_row;
        break;
    }
}
$present_count = count(array_filter($attendance_rows, fn($r) => $r['status'] === 'hadir'));

// Daftar peserta untuk form presensi manual: seluruh siswa kelas (jika kelas spesifik)
// digabung dengan data kehadiran yang sudah tercatat.
$presence_rows = $attendance_rows;
if ($can_manage && !empty($session['class_id'])) {
    $stmt_presence = $pdo->prepare("
        SELECT u.id AS user_id, u.name AS user_name, u.role, u.nisn, c.name AS class_name,
               COALESCE(lca.status, '') AS status, lca.joined_at, lca.left_at,
               COALESCE(lca.minutes_attended, 0) AS minutes_attended, lca.notes, lca.marked_by
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        LEFT JOIN live_class_attendance lca ON lca.user_id = u.id AND lca.live_class_id = ?
        WHERE u.role = 'siswa' AND u.class_id = ?
        ORDER BY u.name ASC
    ");
    $stmt_presence->execute([$lc_id, (int)$session['class_id']]);
    $presence_rows = $stmt_presence->fetchAll(PDO::FETCH_ASSOC);
}

$is_student_participant = $user_role === 'siswa' && canAccessLiveClass($pdo, $session, $user_role, $user_id);

$stmt_res = $pdo->prepare("SELECT lcr.*, u.name AS creator_name FROM live_class_resources lcr LEFT JOIN users u ON lcr.created_by = u.id WHERE lcr.live_class_id = ? ORDER BY lcr.id ASC");
$stmt_res->execute([$lc_id]);
$resources = $stmt_res->fetchAll(PDO::FETCH_ASSOC);

$stmt_fb = $pdo->prepare("SELECT f.*, u.name AS student_name FROM live_class_feedback f JOIN users u ON f.student_id = u.id WHERE f.live_class_id = ? ORDER BY f.created_at DESC");
$stmt_fb->execute([$lc_id]);
$feedback_rows = $stmt_fb->fetchAll(PDO::FETCH_ASSOC);
$feedback_avg = !empty($feedback_rows) ? round(array_sum(array_column($feedback_rows, 'rating')) / count($feedback_rows), 1) : null;
$my_feedback = null;
foreach ($feedback_rows as $fb) {
    if ((int)$fb['student_id'] === $user_id) {
        $my_feedback = $fb;
        break;
    }
}

// Pilihan sumber daya untuk form lampiran (khusus pengelola).
$material_options = $assignment_options = $exam_options = [];
if ($can_manage) {
    $material_options = $pdo->query("SELECT id, title, subject FROM learning_materials ORDER BY created_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    $assignment_options = $pdo->query("SELECT id, title, subject FROM assignments ORDER BY due_date DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    $exam_options = $pdo->query("SELECT id, title, subject FROM exams ORDER BY created_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
}

// Ekspor CSV presensi.
if ($can_manage && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="presensi_kelas_live_' . $lc_id . '_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, [__t('akademik.live_class_detail.presensi_kelas_live', 'PRESENSI KELAS LIVE: ') . $session['title']]);
    fputcsv($out, [__t('akademik.live_class_detail.jadwal', 'Jadwal'), date('d/m/Y H:i', strtotime($session['scheduled_at'])) . ' WIB', __t('akademik.live_class_detail.kelas', 'Kelas'), $session['class_name'] ?? __t('akademik.live_class_detail.semua_kelas', 'Semua Kelas')]);
    fputcsv($out, []);
    fputcsv($out, ['No', 'Nama', 'NISN', 'Kelas', 'Status', 'Bergabung', 'Keluar', 'Menit', 'Catatan']);
    $no = 1;
    foreach ($attendance_rows as $row) {
        fputcsv($out, array_map('sanitizeCsvCell', [
            $no++,
            $row['user_name'],
            $row['nisn'] ?: '-',
            $row['class_name'] ?: '-',
            getLiveClassAttendanceLabel($row['status']),
            $row['joined_at'] ? date('d/m/Y H:i', strtotime($row['joined_at'])) : '-',
            $row['left_at'] ? date('d/m/Y H:i', strtotime($row['left_at'])) : '-',
            (int)$row['minutes_attended'],
            $row['notes'] ?? '',
        ]));
    }
    fclose($out);
    exit;
}

$page_title = __t('akademik.live_class_detail.kelas_live', 'Kelas Live: ') . $session['title'];
require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- Header Sesi -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 space-y-4">
        <div class="flex flex-col md:flex-row md:items-start justify-between gap-4">
            <div class="space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <a href="live_classes.php" class="text-xs text-slate-400 hover:text-blue-400"><i class="fa-solid fa-arrow-left mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.daftar_kelas_live', 'Daftar Kelas Live')) ?></a>
                    <span class="text-slate-600">•</span>
                    <span class="px-2 py-0.5 rounded-full text-[9px] font-extrabold uppercase tracking-wider border <?= getLiveClassStatusBadge($session['status']) ?>">
                        <?= htmlspecialchars(getLiveClassStatusLabel($session['status'])) ?>
                    </span>
                    <span class="px-2 py-0.5 rounded-full text-[9px] font-bold uppercase bg-white/5 border border-white/10 text-slate-300">
                        <?= htmlspecialchars(strtoupper($session['platform'])) ?>
                    </span>
                </div>
                <h1 class="text-2xl font-extrabold text-white"><?= htmlspecialchars($session['title']) ?></h1>
                <p class="text-xs text-slate-400">
                    <?= htmlspecialchars($session['subject']) ?>
                    • <?= htmlspecialchars($session['class_name'] ?? __t('akademik.live_class_detail.semua_kelas', 'Semua Kelas')) ?>
                    <?= htmlspecialchars(__t('akademik.live_class_detail.o_pengajar', '• Pengajar:')) ?> <?= htmlspecialchars($session['teacher_name'] ?? '-') ?>
                </p>
                <p class="text-xs text-slate-300 font-mono">
                    <i class="fa-regular fa-clock mr-1 text-rose-400"></i>
                    <?= date('d F Y, H:i', strtotime($session['scheduled_at'])) ?> <?= htmlspecialchars(__t('akademik.common.wib', 'WIB')) ?>
                    <span class="text-slate-600">•</span> <?= (int)$session['duration_minutes'] ?> <?= htmlspecialchars(__t('akademik.common.menit', 'menit')) ?>
                </p>
                <?php if ($session['notes']): ?>
                    <p class="text-xs text-slate-400 max-w-3xl"><?= nl2br(htmlspecialchars($session['notes'])) ?></p>
                <?php endif; ?>
            </div>

            <?php if ($can_manage): ?>
                <div class="flex flex-wrap items-center gap-2">
                    <?php if ($session['status'] !== 'live' && $session['status'] !== 'ended'): ?>
                        <form method="POST" action="live_classes.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="start_live">
                            <input type="hidden" name="live_class_id" value="<?= $lc_id ?>">
                            <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-3.5 py-2 text-xs font-bold text-white"><i class="fa-solid fa-play mr-1"></i><?= htmlspecialchars(__t('akademik.common.mulai', 'Mulai')) ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if ($session['status'] === 'live'): ?>
                        <form method="POST" action="live_classes.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="end_live">
                            <input type="hidden" name="live_class_id" value="<?= $lc_id ?>">
                            <button type="submit" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-3.5 py-2 text-xs font-bold text-white"><i class="fa-solid fa-stop mr-1"></i><?= htmlspecialchars(__t('akademik.common.akhiri', 'Akhiri')) ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if (!empty($session['host_url'])): ?>
                        <a href="<?= htmlspecialchars($session['host_url']) ?>" target="_blank" rel="noopener" class="rounded-xl bg-sky-600 hover:bg-sky-500 px-3.5 py-2 text-xs font-bold text-white"><i class="fa-solid fa-crown mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.mulai_sebagai_host', 'Mulai sebagai Host')) ?></a>
                    <?php endif; ?>
                    <a href="live_classes.php" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-3.5 py-2 text-xs font-bold text-slate-200"><i class="fa-solid fa-pen-to-square mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.edit_di_daftar', 'Edit di Daftar')) ?></a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Ruang Kelas -->
    <div id="ruang" class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <div class="lg:col-span-2 rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-door-open text-blue-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.ruang_kelas', 'Ruang Kelas')) ?></h2>
                <?php if ($my_attendance): ?>
                    <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded-full border <?= getLiveClassAttendanceBadge($my_attendance['status']) ?>">
                        <?= htmlspecialchars(__t('akademik.live_class_detail.anda', 'Anda:')) ?> <?= htmlspecialchars(getLiveClassAttendanceLabel($my_attendance['status'])) ?>
                    </span>
                <?php endif; ?>
            </div>

            <?php if ($session['status'] === 'ended'): ?>
                <div class="rounded-2xl border border-white/10 bg-slate-950/50 p-6 text-center text-xs text-slate-400">
                    <i class="fa-solid fa-flag-checkered text-2xl text-slate-500 mb-2"></i>
                    <p><?= htmlspecialchars(__t('akademik.live_class_detail.sesi_ini_telah_berakhir', 'Sesi ini telah berakhir.')) ?></p>
                </div>
            <?php elseif (!$can_join): ?>
                <div class="rounded-2xl border border-white/10 bg-slate-950/50 p-6 text-center text-xs text-slate-400">
                    <i class="fa-solid fa-lock text-2xl text-slate-500 mb-2"></i>
                    <p><?= htmlspecialchars(__t('akademik.live_class_detail.anda_hanya_dapat_melihat_ringkasan_sesi', 'Anda hanya dapat melihat ringkasan sesi. Akun orang tua tidak dapat bergabung ke ruang kelas.')) ?></p>
                </div>
            <?php elseif (!$is_joinable): ?>
                <div class="rounded-2xl border border-amber-500/20 bg-amber-500/5 p-6 text-center text-xs text-amber-300">
                    <i class="fa-solid fa-hourglass-half text-2xl mb-2"></i>
                    <p><?= htmlspecialchars(__t('akademik.live_class_detail.ruang_dapat_dimasuki_15_menit_sebelum', 'Ruang dapat dimasuki 15 menit sebelum jadwal hingga sesi berakhir.')) ?></p>
                </div>
            <?php else: ?>
                <!-- Aksi kehadiran -->
                <div class="flex flex-wrap items-center gap-2">
                    <form method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="join_live">
                        <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-bold text-white">
                            <i class="fa-solid fa-right-to-bracket mr-1"></i>
                            <?= $session['platform'] === 'jitsi' ? htmlspecialchars(__t('akademik.live_class.catat_hadir')) : htmlspecialchars(__t('akademik.live_class.hadir_buka_meeting')) ?>
                        </button>
                    </form>
                    <?php if ($my_attendance && empty($my_attendance['left_at']) && !empty($my_attendance['joined_at'])): ?>
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="leave_live">
                            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-xs font-bold text-slate-200">
                                <i class="fa-solid fa-right-from-bracket mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.keluar_simpan_durasi', 'Keluar & Simpan Durasi')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($safe_meeting_url): ?>
                        <a href="<?= htmlspecialchars($safe_meeting_url) ?>" target="_blank" rel="noopener" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-xs font-bold text-slate-200">
                            <i class="fa-solid fa-arrow-up-right-from-square mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.buka_meeting', 'Buka Meeting')) ?>
                        </a>
                    <?php endif; ?>
                    <?php if (!empty($session['meeting_password'])): ?>
                        <span class="rounded-xl bg-slate-950 border border-white/10 px-3 py-2 text-[11px] text-slate-300">
                            <i class="fa-solid fa-key mr-1 text-amber-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.password', 'Password:')) ?> <code class="text-white font-bold"><?= htmlspecialchars($session['meeting_password']) ?></code>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if (!$my_attendance || $my_attendance['status'] === 'hadir'): ?>
                    <details class="rounded-2xl border border-white/5 bg-slate-950/40 p-3">
                        <summary class="text-xs font-semibold text-slate-300 cursor-pointer"><?= htmlspecialchars(__t('akademik.live_class_detail.tidak_bisa_hadir_ajukan_izin_sakit', 'Tidak bisa hadir? Ajukan izin/sakit')) ?></summary>
                        <form method="POST" class="mt-3 grid grid-cols-1 sm:grid-cols-4 gap-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="self_absence">
                            <select name="absence_status" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                                <option value="izin"><?= htmlspecialchars(__t('akademik.live_class_detail.izin', 'Izin')) ?></option>
                                <option value="sakit"><?= htmlspecialchars(__t('akademik.live_class_detail.sakit', 'Sakit')) ?></option>
                            </select>
                            <input type="text" name="absence_notes" maxlength="255" placeholder="<?= htmlspecialchars(__t('akademik.live_class_detail.alasan_singkat', 'Alasan singkat...'), ENT_QUOTES, 'UTF-8') ?>" class="sm:col-span-2 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                            <button type="submit" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-3 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('akademik.live_class_detail.kirim', 'Kirim')) ?></button>
                        </form>
                    </details>
                <?php endif; ?>

                <?php if ($session['platform'] === 'jitsi' && $jitsi_room !== ''): ?>
                    <div class="rounded-2xl overflow-hidden border border-white/10 bg-slate-950">
                        <div id="jitsi-container" class="w-full" style="height: 480px;"></div>
                    </div>
                    <script src="https://meet.jit.si/external_api.js"></script>
                    <script>
                    (function () {
                        const domain = 'meet.jit.si';
                        const options = {
                            roomName: <?= json_encode($jitsi_room, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                            parentNode: document.querySelector('#jitsi-container'),
                            width: '100%',
                            height: 480,
                            userInfo: { displayName: <?= json_encode($user_name, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> },
                            configOverwrite: { prejoinPageEnabled: true, startWithAudioMuted: true },
                            interfaceConfigOverwrite: { SHOW_JITSI_WATERMARK: false }
                        };
                        if (window.JitsiMeetExternalAPI) {
                            new JitsiMeetExternalAPI(domain, options);
                        }
                    })();
                    </script>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <!-- Panel Info Peserta -->
        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-users text-emerald-400"></i><?= htmlspecialchars(__t('akademik.common.peserta', 'Peserta')) ?></h2>
            <div class="grid grid-cols-2 gap-2 text-center text-xs">
                <div class="rounded-xl bg-emerald-500/10 border border-emerald-500/20 p-3">
                    <span class="block text-lg font-black text-emerald-300"><?= $present_count ?></span>
                    <span class="text-[10px] text-emerald-400 uppercase font-bold"><?= htmlspecialchars(__t('akademik.common.hadir', 'Hadir')) ?></span>
                </div>
                <div class="rounded-xl bg-slate-950/60 border border-white/5 p-3">
                    <span class="block text-lg font-black text-white"><?= count($attendance_rows) ?></span>
                    <span class="text-[10px] text-slate-400 uppercase font-bold"><?= htmlspecialchars(__t('akademik.common.tercatat', 'Tercatat')) ?></span>
                </div>
            </div>
            <div class="space-y-1.5 max-h-64 overflow-y-auto custom-scrollbar pr-1">
                <?php foreach ($attendance_rows as $att): ?>
                    <div class="flex items-center justify-between gap-2 rounded-xl bg-slate-950/50 border border-white/5 px-3 py-2 text-[11px]">
                        <div class="min-w-0">
                            <span class="font-semibold text-slate-200 truncate block"><?= htmlspecialchars($att['user_name']) ?></span>
                            <span class="text-[9px] text-slate-500"><?= htmlspecialchars(ucfirst($att['role'])) ?> • <?= htmlspecialchars($att['class_name'] ?? '-') ?></span>
                        </div>
                        <span class="px-2 py-0.5 rounded-full border text-[9px] font-bold uppercase shrink-0 <?= getLiveClassAttendanceBadge($att['status']) ?>">
                            <?= htmlspecialchars(getLiveClassAttendanceLabel($att['status'])) ?>
                        </span>
                    </div>
                <?php endforeach; ?>
                <?php if (empty($attendance_rows)): ?>
                    <p class="text-[11px] text-slate-500 text-center py-4"><?= htmlspecialchars(__t('akademik.live_class_detail.belum_ada_peserta_tercatat', 'Belum ada peserta tercatat.')) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Presensi Manual (Guru/Admin) -->
    <?php if ($can_manage): ?>
    <div id="presensi" class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-clipboard-user text-amber-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.kelola_presensi_peserta', 'Kelola Presensi Peserta')) ?></h2>
            <a href="live_class_detail.php?id=<?= $lc_id ?>&export=csv" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-3 py-1.5 text-[11px] font-bold text-emerald-300">
                <i class="fa-solid fa-file-csv mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.ekspor_csv', 'Ekspor CSV')) ?>
            </a>
        </div>

        <?php if (!empty($attendance_rows)): ?>
            <form method="POST" class="space-y-2">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="bulk_mark_attendance">
                <div class="overflow-x-auto rounded-2xl border border-white/5">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px] tracking-wider">
                            <tr>
                                <th class="px-3 py-2"><?= htmlspecialchars(__t('akademik.live_class_detail.nama', 'Nama')) ?></th>
                                <th class="px-3 py-2"><?= htmlspecialchars(__t('status', 'Status')) ?></th>
                                <th class="px-3 py-2"><?= htmlspecialchars(__t('akademik.live_class_detail.catatan', 'Catatan')) ?></th>
                                <th class="px-3 py-2"><?= htmlspecialchars(__t('akademik.common.durasi', 'Durasi')) ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5">
                            <?php foreach ($presence_rows as $att): ?>
                                <tr>
                                    <td class="px-3 py-2">
                                        <span class="font-semibold text-white block"><?= htmlspecialchars($att['user_name']) ?></span>
                                        <span class="text-[9px] text-slate-500"><?= htmlspecialchars($att['class_name'] ?? '-') ?></span>
                                    </td>
                                    <td class="px-3 py-2">
                                        <select name="status[<?= (int)$att['user_id'] ?>]" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1 text-[11px] text-white">
                                            <option value=""><?= htmlspecialchars(__t('akademik.live_class_detail.pilih', '-- Pilih --')) ?></option>
                                            <?php foreach (['hadir', 'izin', 'sakit', 'alpa'] as $st): ?>
                                                <option value="<?= $st ?>" <?= $att['status'] === $st ? 'selected' : '' ?>><?= getLiveClassAttendanceLabel($st) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td class="px-3 py-2">
                                        <input type="text" name="notes[<?= (int)$att['user_id'] ?>]" value="<?= htmlspecialchars($att['notes'] ?? '') ?>" maxlength="255"
                                               class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1 text-[11px] text-slate-200">
                                    </td>
                                    <td class="px-3 py-2 text-[10px] text-slate-400 font-mono">
                                        <?= (int)$att['minutes_attended'] ?> <?= htmlspecialchars(__t('akademik.common.mnt', 'mnt')) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2 text-xs font-bold text-white">
                        <i class="fa-solid fa-floppy-disk mr-1"></i><?= htmlspecialchars(__t('akademik.live_class_detail.simpan_presensi', 'Simpan Presensi')) ?>
                    </button>
                </div>
            </form>
        <?php else: ?>
            <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('akademik.live_class_detail.belum_ada_peserta_presensi_manual', 'Belum ada peserta. Presensi manual tersedia setelah siswa bergabung atau tercatat.')) ?></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Lampiran Sesi -->
    <div id="lampiran" class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-4">
        <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-paperclip text-blue-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.materi_tugas_lampiran_sesi', 'Materi, Tugas & Lampiran Sesi')) ?></h2>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
            <?php foreach ($resources as $res): 
                $res_url = (string)($res['url'] ?? '');
                if ($res_url !== '' && !preg_match('#^(https?://|//)#i', $res_url)) {
                    $res_url = str_starts_with($res_url, 'uploads/') ? resolveAssetUrl($res_url, '../../') : $res_url;
                }
                $res_icon = match ($res['resource_type']) {
                    'materi' => 'fa-book-open',
                    'tugas'  => 'fa-list-check',
                    'ujian'  => 'fa-file-pen',
                    default  => 'fa-link',
                };
            ?>
                <div class="rounded-2xl border border-white/5 bg-slate-950/50 p-3 flex items-start justify-between gap-2">
                    <?php if ($res_url !== ''): ?>
                        <a href="<?= htmlspecialchars($res_url) ?>" target="_blank" rel="noopener" class="min-w-0 group">
                            <span class="text-[9px] font-bold uppercase tracking-wider text-blue-400 block"><i class="fa-solid <?= $res_icon ?> mr-1"></i><?= htmlspecialchars($res['resource_type']) ?></span>
                            <span class="text-xs font-semibold text-white group-hover:text-blue-300 block truncate"><?= htmlspecialchars($res['title']) ?></span>
                        </a>
                    <?php else: ?>
                        <div class="min-w-0">
                            <span class="text-[9px] font-bold uppercase tracking-wider text-slate-500 block"><i class="fa-solid <?= $res_icon ?> mr-1"></i><?= htmlspecialchars($res['resource_type']) ?></span>
                            <span class="text-xs font-semibold text-slate-300 block truncate"><?= htmlspecialchars($res['title']) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($can_manage): ?>
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="remove_resource">
                            <input type="hidden" name="resource_id" value="<?= (int)$res['id'] ?>">
                            <button type="submit" class="text-slate-500 hover:text-rose-400 transition" title="<?= htmlspecialchars(__t('akademik.live_class_detail.hapus_lampiran', 'Hapus lampiran'), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-xmark text-xs"></i></button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if (empty($resources)): ?>
                <p class="text-xs text-slate-500 sm:col-span-2 lg:col-span-3"><?= htmlspecialchars(__t('akademik.live_class_detail.belum_ada_materi_atau_tautan_yang', 'Belum ada materi atau tautan yang dilampirkan pada sesi ini.')) ?></p>
            <?php endif; ?>
        </div>

        <?php if ($can_manage): ?>
            <details class="rounded-2xl border border-white/5 bg-slate-950/40 p-3">
                <summary class="text-xs font-semibold text-slate-300 cursor-pointer"><?= htmlspecialchars(__t('akademik.live_class_detail.tambah_lampiran_baru', 'Tambah lampiran baru')) ?></summary>
                <form method="POST" class="mt-3 grid grid-cols-1 sm:grid-cols-5 gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_resource">
                    <select name="resource_type" id="resource_type" onchange="switchResourceType()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                        <option value="materi"><?= htmlspecialchars(__t('akademik.live_class_detail.materi', 'Materi')) ?></option>
                        <option value="tugas"><?= htmlspecialchars(__t('notif.badge_assignment', 'Tugas')) ?></option>
                        <option value="ujian"><?= htmlspecialchars(__t('akademik.live_class_detail.ujian', 'Ujian')) ?></option>
                        <option value="tautan"><?= htmlspecialchars(__t('akademik.live_class_detail.tautan', 'Tautan')) ?></option>
                    </select>

                    <select name="resource_id" id="resource_id" class="sm:col-span-2 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                        <?php foreach ($material_options as $mo): ?>
                            <option value="<?= (int)$mo['id'] ?>"><?= htmlspecialchars($mo['title']) ?> (<?= htmlspecialchars($mo['subject']) ?>)</option>
                        <?php endforeach; ?>
                    </select>

                    <input type="text" name="resource_title" id="resource_title" maxlength="200" placeholder="<?= htmlspecialchars(__t('akademik.live_class_detail.judul_tautan', 'Judul tautan'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white hidden">
                    <input type="url" name="resource_url" id="resource_url" placeholder="https://..." class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white hidden">

                    <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-3 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('common.add', 'Tambah')) ?></button>
                </form>
            </details>
        <?php endif; ?>
    </div>

    <!-- Umpan Balik -->
    <div id="umpanbalik" class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <?php if ($is_student_participant): ?>
            <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
                <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-comment-dots text-purple-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.umpan_balik_siswa', 'Umpan Balik Siswa')) ?></h2>
                <form method="POST" class="space-y-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="submit_feedback">
                    <div class="flex items-center gap-2">
                        <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('akademik.live_class_detail.rating', 'Rating:')) ?></span>
                        <select name="rating" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white">
                            <?php for ($i = 5; $i >= 1; $i--): ?>
                                <option value="<?= $i ?>" <?= $my_feedback && (int)$my_feedback['rating'] === $i ? 'selected' : '' ?>><?= $i ?> - <?= $i === 5 ? __t('akademik.live_class_detail.sangat_baik', 'Sangat Baik') : ($i === 1 ? __t('akademik.live_class_detail.kurang', 'Kurang') : __t('akademik.live_class_detail.cukup', 'Cukup')) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <textarea name="feedback" rows="3" placeholder="<?= htmlspecialchars(__t('akademik.live_class_detail.masukan_untuk_sesi_ini', 'Masukan untuk sesi ini...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white"><?= htmlspecialchars($my_feedback['feedback'] ?? '') ?></textarea>
                    <button type="submit" class="rounded-xl bg-purple-600 hover:bg-purple-500 px-4 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('akademik.live_class_detail.kirim_umpan_balik', 'Kirim Umpan Balik')) ?></button>
                </form>
            </div>
        <?php endif; ?>

        <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-star text-amber-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.rekap_umpan_balik', 'Rekap Umpan Balik')) ?></h2>
                <?php if ($feedback_avg !== null): ?>
                    <span class="text-xs font-bold text-amber-300"><i class="fa-solid fa-star mr-1"></i><?= $feedback_avg ?> / 5</span>
                <?php endif; ?>
            </div>
            <div class="space-y-2 max-h-56 overflow-y-auto custom-scrollbar pr-1">
                <?php foreach ($feedback_rows as $fb): ?>
                    <div class="rounded-xl bg-slate-950/50 border border-white/5 p-2.5 text-[11px]">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-slate-200"><?= htmlspecialchars($fb['student_name']) ?></span>
                            <span class="text-amber-400"><?= str_repeat('★', (int)$fb['rating']) ?><?= str_repeat('☆', 5 - (int)$fb['rating']) ?></span>
                        </div>
                        <?php if (!empty($fb['feedback'])): ?>
                            <p class="text-slate-400 mt-1"><?= htmlspecialchars($fb['feedback']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if (empty($feedback_rows)): ?>
                    <p class="text-xs text-slate-500"><?= htmlspecialchars(__t('akademik.live_class_detail.belum_ada_umpan_balik', 'Belum ada umpan balik.')) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Rekaman & Notulen -->
    <div id="meta" class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
        <h2 class="text-sm font-bold text-white flex items-center gap-2"><i class="fa-solid fa-photo-film text-rose-400"></i><?= htmlspecialchars(__t('akademik.live_class_detail.rekaman_notulen', 'Rekaman & Notulen')) ?></h2>
        <?php if (!empty($session['recording_url'])): ?>
            <a href="<?= htmlspecialchars($session['recording_url']) ?>" target="_blank" rel="noopener" class="inline-flex items-center gap-2 rounded-xl bg-rose-500/10 border border-rose-500/30 px-3 py-2 text-xs font-semibold text-rose-300">
                <i class="fa-solid fa-circle-play"></i> <?= htmlspecialchars(__t('akademik.live_class_detail.tonton_rekaman_sesi', 'Tonton Rekaman Sesi')) ?>
            </a>
        <?php endif; ?>
        <?php if (!empty($session['minutes_notes'])): ?>
            <div class="rounded-2xl bg-slate-950/50 border border-white/5 p-3 text-xs text-slate-300 whitespace-pre-line"><?= htmlspecialchars($session['minutes_notes']) ?></div>
        <?php endif; ?>

        <?php if ($can_manage): ?>
            <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_meta">
                <input type="url" name="recording_url" value="<?= htmlspecialchars($session['recording_url'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('akademik.live_class_detail.url_rekaman_youtube_drive', 'URL rekaman (YouTube/Drive)...'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                <textarea name="minutes_notes" rows="2" placeholder="<?= htmlspecialchars(__t('akademik.live_class_detail.notulen_kesimpulan_sesi', 'Notulen / kesimpulan sesi...'), ENT_QUOTES, 'UTF-8') ?>" class="sm:col-span-2 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white"><?= htmlspecialchars($session['minutes_notes'] ?? '') ?></textarea>
                <div class="sm:col-span-2 flex justify-end">
                    <button type="submit" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('akademik.live_class_detail.simpan_rekaman_notulen', 'Simpan Rekaman & Notulen')) ?></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<script>
function fillResourceSelect(options) {
    const select = document.getElementById('resource_id');
    select.innerHTML = '';
    options.forEach(function (o) {
        const opt = document.createElement('option');
        opt.value = o.id;
        opt.textContent = o.label;
        select.appendChild(opt);
    });
}
function switchResourceType() {
    const typeEl = document.getElementById('resource_type');
    if (!typeEl) return;
    const type = typeEl.value;
    const select = document.getElementById('resource_id');
    const title = document.getElementById('resource_title');
    const url = document.getElementById('resource_url');
    const data = {
        materi: <?= json_encode(array_map(fn($m) => ['id' => (int)$m['id'], 'label' => $m['title'] . ' (' . $m['subject'] . ')'], $material_options), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?><?= htmlspecialchars(__t('akademik.live_class_detail.tugas', ', tugas:')) ?> <?= json_encode(array_map(fn($m) => ['id' => (int)$m['id'], 'label' => $m['title'] . ' (' . $m['subject'] . ')'], $assignment_options), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?><?= htmlspecialchars(__t('akademik.live_class_detail.ujian_2', ', ujian:')) ?> <?= json_encode(array_map(fn($m) => ['id' => (int)$m['id'], 'label' => $m['title'] . ' (' . $m['subject'] . ')'], $exam_options), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
    };

    if (type === 'tautan') {
        select.classList.add('hidden');
        select.innerHTML = '';
    } else {
        select.classList.remove('hidden');
        fillResourceSelect(data[type] || []);
    }

    title.classList.toggle('hidden', type !== 'tautan');
    url.classList.toggle('hidden', type !== 'tautan');
}
if (document.getElementById('resource_type')) {
    switchResourceType();
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
