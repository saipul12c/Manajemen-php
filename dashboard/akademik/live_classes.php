<?php
/**
 * Kelas Live / Video Conference Terintegrasi (Jitsi / Zoom / GMeet)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/zoom_helper.php';
require_once __DIR__ . '/../../config/live_class_helper.php';
requireLogin();

initLiveClassTables($pdo);
refreshLiveClassStatuses($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$user_name = $_SESSION['user_name'] ?? 'Pengguna';
$page_title = __t('live_classes');
$message = '';
$message_type = 'success';

$ctx = getLiveClassViewerContext($pdo, $user_role, $user_id);
$is_manager_role = in_array($user_role, ['administrator', 'staf', 'guru'], true);

// Pesan flash setelah redirect (Post/Redirect/Get).
$flash_map = [
    'created'  => [__t('akademik.live_classes.sesi_dijadwalkan', 'Sesi Kelas Live berhasil dijadwalkan.'), 'success'],
    'updated'  => [__t('akademik.live_classes.sesi_diperbarui', 'Sesi Kelas Live berhasil diperbarui.'), 'success'],
    'deleted'  => [__t('akademik.live_classes.sesi_dihapus', 'Sesi Kelas Live berhasil dihapus.'), 'success'],
    'started'  => [__t('akademik.live_classes.sesi_berlangsung', 'Sesi ditandai berlangsung. Peserta sekarang dapat bergabung.'), 'success'],
    'ended'    => [__t('akademik.live_classes.sesi_diakhiri', 'Sesi telah diakhiri. Jurnal dan presensi telah diproses bila diaktifkan.'), 'success'],
    'joined'   => [__t('akademik.live_classes.kehadiran_tercatat', 'Kehadiran Anda tercatat. Selamat mengikuti kelas!'), 'success'],
    'left'     => [__t('akademik.live_classes.durasi_disimpan', 'Durasi kehadiran Anda telah disimpan.'), 'success'],
    'unauthorized' => [__t('akademik.live_classes.tidak_berwenang', 'Anda tidak berwenang melakukan tindakan tersebut.'), 'error'],
    'invalid'  => [__t('akademik.live_classes.data_tidak_valid', 'Data sesi tidak ditemukan atau tidak valid.'), 'error'],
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
        $action = $_POST['action'] ?? $_POST['create_live'] ?? '';
        if ($action === '1') {
            $action = 'create_live';
        }

        // Baca & validasi form bersama untuk create/update.
        $title = trim($_POST['title'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $class_id = !empty($_POST['class_id']) ? (int)$_POST['class_id'] : null;
        $platform = in_array($_POST['platform'] ?? '', ['jitsi', 'zoom', 'gmeet', 'lainnya'], true) ? $_POST['platform'] : 'jitsi';
        $scheduled_raw = trim($_POST['scheduled_at'] ?? '');
        $scheduled_ts = strtotime($scheduled_raw);
        $scheduled_at = $scheduled_ts ? date('Y-m-d H:i:s', $scheduled_ts) : date('Y-m-d H:i:s');
        $duration = max(15, min(600, (int)($_POST['duration_minutes'] ?? 60)));
        $notes = trim($_POST['notes'] ?? '');
        $meeting_url_input = trim($_POST['meeting_url'] ?? '');
        $meeting_url = normalizeLiveClassMeetingUrl($meeting_url_input);
        $meeting_password = trim($_POST['meeting_password'] ?? '');
        $allow_self_attendance = isset($_POST['allow_self_attendance']) ? 1 : 0;
        $sync_to_presence = isset($_POST['sync_to_presence']) ? 1 : 0;
        $send_notification = isset($_POST['send_notification']);
        $form_errors = [];

        if ($title === '' || mb_strlen($title) > 200) {
            $form_errors[] = __t('akademik.live_classes.judul_wajib', 'Judul pertemuan wajib diisi (maksimal 200 karakter).');
        }
        if ($subject === '' || mb_strlen($subject) > 100) {
            $form_errors[] = __t('akademik.live_classes.mapel_wajib', 'Mata pelajaran wajib diisi (maksimal 100 karakter).');
        }
        if ($class_id !== null) {
            $stmt_class_exists = $pdo->prepare("SELECT id FROM classes WHERE id = ?");
            $stmt_class_exists->execute([$class_id]);
            if (!$stmt_class_exists->fetchColumn()) {
                $form_errors[] = __t('akademik.live_classes.kelas_tidak_ditemukan', 'Kelas yang dipilih tidak ditemukan.');
                $class_id = null;
            }
        }
        if ($meeting_url_input !== '' && $meeting_url === null) {
            $form_errors[] = __t('akademik.live_classes.url_meeting_invalid', 'URL meeting harus berupa tautan http/https yang valid.');
        }

        $can_submit = in_array($action, ['create_live', 'update_live'], true) && $is_manager_role;
        $target_session = null;

        if ($action === 'update_live') {
            $stmt_target = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
            $stmt_target->execute([(int)($_POST['live_class_id'] ?? 0)]);
            $target_session = $stmt_target->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$target_session || !canManageLiveClass($target_session, $user_role, $user_id)) {
                $can_submit = false;
                $form_errors[] = __t('akademik.live_classes.tidak_berwenang_ubah', 'Anda tidak berwenang mengubah sesi ini.');
            }
        }

        if ($can_submit && empty($form_errors)) {
            $room_code = $target_session['room_code'] ?? ('MJP-' . strtoupper(bin2hex(random_bytes(4))));
            $zoom_meeting_id = $target_session['zoom_meeting_id'] ?? null;
            $host_url = $target_session['host_url'] ?? null;

            if ($meeting_url === null) {
                if ($platform === 'jitsi') {
                    $meeting_url = 'https://meet.jit.si/' . $room_code;
                } elseif ($platform === 'zoom') {
                    $zoomResult = createZoomMeeting($pdo, $title . ' - ' . $subject, $duration, $scheduled_at);
                    if (!empty($zoomResult['success'])) {
                        $meeting_url = (string)$zoomResult['join_url'];
                        $zoom_meeting_id = $zoomResult['meeting_id'] ?: null;
                        $host_url = $zoomResult['start_url'] ?: null;
                    } else {
                        $form_errors[] = ($zoomResult['message'] ?? __t('akademik.live_classes.zoom_belum_dikonfigurasi', 'Zoom belum dikonfigurasi')) . __t('akademik.live_classes.tempel_tautan_zoom', ' Tempel tautan Zoom manual untuk melanjutkan.');
                    }
                } else {
                    $form_errors[] = __tf('akademik.live_classes.url_meeting_platform', ['platform' => strtoupper($platform)], 'URL meeting wajib diisi untuk platform :platform.');
                }
            }

            if (empty($form_errors) && $meeting_url !== null) {
                $now = time();
                $start_ts = strtotime($scheduled_at) ?: $now;
                $end_ts = $start_ts + $duration * 60;
                $computed_status = $now > $end_ts ? 'ended' : ($now >= $start_ts ? 'live' : 'scheduled');

                try {
                    if ($action === 'create_live') {
                        $stmt = $pdo->prepare("
                            INSERT INTO live_classes
                            (title, subject, class_id, teacher_id, platform, room_code, meeting_url, meeting_password, zoom_meeting_id, host_url,
                             scheduled_at, duration_minutes, status, notes, allow_self_attendance, sync_to_presence)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([
                            $title, $subject, $class_id, $user_id, $platform, $room_code, $meeting_url, $meeting_password ?: null,
                            $zoom_meeting_id, $host_url, $scheduled_at, $duration, $computed_status,
                            $notes !== '' ? $notes : null, $allow_self_attendance, $sync_to_presence,
                        ]);
                        $live_class_id = (int)$pdo->lastInsertId();
                        $log_action = 'CREATE_LIVE_CLASS';
                    } else {
                        $live_class_id = (int)$target_session['id'];
                        // Perbarui meeting Zoom bila jadwal/judul berubah.
                        if (!empty($zoom_meeting_id) && ($target_session['scheduled_at'] !== $scheduled_at || $target_session['title'] !== $title || (int)$target_session['duration_minutes'] !== $duration)) {
                            updateZoomMeeting($pdo, (string)$zoom_meeting_id, [
                                'topic' => $title . ' - ' . $subject,
                                'start_time' => $scheduled_at,
                                'duration' => $duration,
                            ]);
                        }
                        $status_to_save = ($target_session['scheduled_at'] !== $scheduled_at)
                            ? $computed_status
                            : $target_session['status'];
                        $stmt = $pdo->prepare("
                            UPDATE live_classes
                            SET title = ?, subject = ?, class_id = ?, platform = ?, meeting_url = ?, meeting_password = ?, zoom_meeting_id = ?,
                                host_url = ?, scheduled_at = ?, duration_minutes = ?, status = ?, notes = ?,
                                allow_self_attendance = ?, sync_to_presence = ?, updated_at = NOW()
                            WHERE id = ?
                        ");
                        $zoom_replaced = !empty($target_session['zoom_meeting_id']) && ($platform !== 'zoom' || $target_session['meeting_url'] !== $meeting_url);
                        $stmt->execute([
                            $title, $subject, $class_id, $platform, $meeting_url, $meeting_password ?: null,
                            $zoom_replaced ? null : $zoom_meeting_id, $zoom_replaced ? null : $host_url,
                            $scheduled_at, $duration, $status_to_save, $notes !== '' ? $notes : null,
                            $allow_self_attendance, $sync_to_presence, $live_class_id,
                        ]);
                        if ($zoom_replaced) {
                            deleteZoomMeeting($pdo, (string)$target_session['zoom_meeting_id']);
                        }
                        $log_action = 'UPDATE_LIVE_CLASS';
                    }

                    $stmt_fetch = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
                    $stmt_fetch->execute([$live_class_id]);
                    $saved_session = $stmt_fetch->fetch(PDO::FETCH_ASSOC);

                    if ($saved_session) {
                        $calendar_event_id = syncLiveClassCalendarEvent($pdo, $saved_session);
                        if ($calendar_event_id) {
                            $pdo->prepare("UPDATE live_classes SET calendar_event_id = ? WHERE id = ?")->execute([$calendar_event_id, $live_class_id]);
                        }
                        if ($send_notification) {
                            notifyLiveClassParticipants($pdo, $saved_session, $action === 'create_live' ? 'created' : 'updated');
                        }
                    }
                    logActivity($pdo, $log_action, "$title (ID #$live_class_id)");
                    header('Location: live_classes.php?msg=' . ($action === 'create_live' ? 'created' : 'updated'));
                    exit;
                } catch (Exception $e_save) {
                    $form_errors[] = __t('akademik.live_classes.gagal_menyimpan_sesi', 'Gagal menyimpan sesi: ') . $e_save->getMessage();
                }
            }
        }

        if (!empty($form_errors) && in_array($action, ['create_live', 'update_live'], true)) {
            $message = implode(' ', $form_errors);
            $message_type = 'error';
        }

        // --- Aksi lain: mulai, akhiri, hapus ---
        if ($action === 'start_live' || $action === 'end_live' || $action === 'delete_live') {
            $lc_id = (int)($_POST['live_class_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
            $stmt->execute([$lc_id]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$session || !canManageLiveClass($session, $user_role, $user_id)) {
                $message = __t('akademik.live_classes.anda_tidak_berwenang_mengelola_sesi', 'Anda tidak berwenang mengelola sesi tersebut.');
                $message_type = 'error';
            } elseif ($action === 'start_live') {
                $pdo->prepare("UPDATE live_classes SET status = 'live', started_at = COALESCE(started_at, NOW()) WHERE id = ?")->execute([$lc_id]);
                logActivity($pdo, 'START_LIVE_CLASS', 'Memulai sesi ID #' . $lc_id);
                header('Location: live_classes.php?msg=started');
                exit;
            } elseif ($action === 'end_live') {
                $pdo->prepare("UPDATE live_classes SET status = 'ended', ended_at = NOW() WHERE id = ?")->execute([$lc_id]);
                $stmt_fetch = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
                $stmt_fetch->execute([$lc_id]);
                $ended_session = $stmt_fetch->fetch(PDO::FETCH_ASSOC) ?: $session;
                $journal_id = createLiveClassJournal($pdo, $ended_session);
                if ($journal_id) {
                    $pdo->prepare("UPDATE live_classes SET journal_id = ? WHERE id = ?")->execute([$journal_id, $lc_id]);
                }
                $synced = syncLiveClassAttendanceToPresence($pdo, $ended_session, $user_id);
                logActivity($pdo, 'END_LIVE_CLASS', 'Mengakhiri sesi ID #' . $lc_id . '; presensi tersinkron: ' . $synced);
                header('Location: live_classes.php?msg=ended');
                exit;
            } else {
                try {
                    $pdo->beginTransaction();
                    foreach (['live_class_resources', 'live_class_feedback', 'live_class_attendance'] as $child_table) {
                        $stmt_child = $pdo->prepare("DELETE FROM `$child_table` WHERE live_class_id = ?");
                        $stmt_child->execute([$lc_id]);
                    }
                    $pdo->prepare("DELETE FROM live_classes WHERE id = ?")->execute([$lc_id]);
                    $pdo->commit();

                    if (!empty($session['calendar_event_id'])) {
                        $pdo->prepare("DELETE FROM calendar_events WHERE id = ?")->execute([(int)$session['calendar_event_id']]);
                    }
                    if (!empty($session['zoom_meeting_id'])) {
                        deleteZoomMeeting($pdo, (string)$session['zoom_meeting_id']);
                    }
                    logActivity($pdo, 'DELETE_LIVE_CLASS', 'Menghapus sesi ID #' . $lc_id);
                    header('Location: live_classes.php?msg=deleted');
                    exit;
                } catch (Exception $e_delete) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = __t('akademik.live_classes.gagal_menghapus_sesi', 'Gagal menghapus sesi: ') . $e_delete->getMessage();
                    $message_type = 'error';
                }
            }
        }
    }
}

// -----------------------------------------------------------------------------
// DATA: KELAS, FILTER, STATISTIK, PAGINASI
// -----------------------------------------------------------------------------
$classes = $is_manager_role
    ? $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

// Slot jadwal pelajaran untuk prefill cepat saat membuat sesi.
$timetable_options = [];
if ($is_manager_role) {
    try {
        $timetable_options = $pdo->query("
            SELECT t.id, t.class_id, t.subject_name, t.day, t.start_time, t.end_time,
                   c.name AS class_name, u.name AS teacher_name
            FROM timetables t
            LEFT JOIN classes c ON t.class_id = c.id
            LEFT JOIN users u ON t.teacher_id = u.id
            ORDER BY FIELD(t.day, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'), t.start_time ASC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e_tt) {
        $timetable_options = [];
    }
}

$filter_status = $_GET['status'] ?? '';
$filter_class = (int)($_GET['class_id'] ?? 0);
$search_q = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 12;

$where = " WHERE 1=1";
$params = [];
[$scope_sql, $scope_params] = getLiveClassScopeSql($ctx, 'lc');
$where .= $scope_sql;
$params = array_merge($params, $scope_params);

if (in_array($filter_status, ['scheduled', 'live', 'ended'], true)) {
    $where .= " AND lc.status = ?";
    $params[] = $filter_status;
}
if ($filter_class > 0) {
    $where .= " AND lc.class_id = ?";
    $params[] = $filter_class;
}
if ($search_q !== '') {
    $where .= " AND (lc.title LIKE ? OR lc.subject LIKE ? OR u.name LIKE ?)";
    $params[] = "%$search_q%";
    $params[] = "%$search_q%";
    $params[] = "%$search_q%";
}

$stmt_count = $pdo->prepare("SELECT COUNT(*) FROM live_classes lc LEFT JOIN users u ON lc.teacher_id = u.id $where");
$stmt_count->execute($params);
$total_rows = (int)$stmt_count->fetchColumn();
$total_pages = max(1, (int)ceil($total_rows / $per_page));
if ($page > $total_pages) {
    $page = $total_pages;
}
$offset = ($page - 1) * $per_page;

$stmt_sessions = $pdo->prepare("
    SELECT lc.*, u.name AS teacher_name, c.name AS class_name,
           (SELECT COUNT(*) FROM live_class_attendance lca WHERE lca.live_class_id = lc.id) AS attendee_count,
           (SELECT COUNT(*) FROM live_class_resources lcr WHERE lcr.live_class_id = lc.id) AS resource_count
    FROM live_classes lc
    LEFT JOIN users u ON lc.teacher_id = u.id
    LEFT JOIN classes c ON lc.class_id = c.id
    $where
    ORDER BY FIELD(lc.status, 'live', 'scheduled', 'ended'), lc.scheduled_at DESC
    LIMIT $per_page OFFSET $offset
");
$stmt_sessions->execute($params);
$sessions = $stmt_sessions->fetchAll(PDO::FETCH_ASSOC);

$stmt_stats = $pdo->prepare("
    SELECT COUNT(*) AS total,
           SUM(CASE WHEN lc.status = 'live' THEN 1 ELSE 0 END) AS live_count,
           SUM(CASE WHEN lc.status = 'scheduled' THEN 1 ELSE 0 END) AS scheduled_count,
           SUM(CASE WHEN lc.status = 'ended' THEN 1 ELSE 0 END) AS ended_count
    FROM live_classes lc
    LEFT JOIN users u ON lc.teacher_id = u.id
    $where
");
$stmt_stats->execute($params);
$stats = $stmt_stats->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'live_count' => 0, 'scheduled_count' => 0, 'ended_count' => 0];

$query_base = array_filter([
    'status' => $filter_status !== '' ? $filter_status : null,
    'class_id' => $filter_class > 0 ? $filter_class : null,
    'q' => $search_q !== '' ? $search_q : null,
]);
$pagination_url = function (int $targetPage) use ($query_base): string {
    return 'live_classes.php?' . http_build_query(array_merge($query_base, ['page' => $targetPage]));
};

$platform_meta = [
    'jitsi'   => ['label' => 'Jitsi Meet', 'icon' => 'fa-video', 'color' => 'text-blue-400'],
    'zoom'    => ['label' => 'Zoom', 'icon' => 'fa-video', 'color' => 'text-sky-400'],
    'gmeet'   => ['label' => 'Google Meet', 'icon' => 'fa-video', 'color' => 'text-emerald-400'],
    'lainnya' => ['label' => 'Lainnya', 'icon' => 'fa-link', 'color' => 'text-slate-400'],
];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- Header -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-video text-rose-400"></i>
                <?= htmlspecialchars(__t('akademik.live_classes.kelas_live_video_conference', 'Kelas Live & Video Conference')) ?>
            </h1>
            <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('akademik.live_classes.pembelajaran_tatap_muka_daring', 'Pembelajaran tatap muka daring terintegrasi Jitsi Meet, Zoom, & Google Meet dengan pencatatan kehadiran, kalender, jurnal, dan notifikasi.')) ?></p>
        </div>
        <?php if ($is_manager_role): ?>
            <button type="button" onclick="openSessionModal('create')"
                    class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2.5 text-xs font-bold text-white transition cursor-pointer self-start md:self-auto">
                <i class="fa-solid fa-plus mr-1.5"></i> <?= htmlspecialchars(__t('akademik.live_classes.buat_sesi_baru', 'Buat Sesi Baru')) ?>
            </button>
        <?php endif; ?>
    </div>

    <!-- Statistik -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('akademik.live_classes.total_sesi', 'Total Sesi')) ?></span>
            <span class="block text-2xl font-black text-white mt-1"><?= (int)$stats['total'] ?></span>
        </div>
        <div class="rounded-2xl border border-rose-500/20 bg-rose-500/5 p-4">
            <span class="text-[10px] font-bold uppercase tracking-wider text-rose-400"><?= htmlspecialchars(__t('akademik.live_classes.berlangsung', 'Berlangsung')) ?></span>
            <span class="block text-2xl font-black text-rose-300 mt-1"><?= (int)$stats['live_count'] ?></span>
        </div>
        <div class="rounded-2xl border border-amber-500/20 bg-amber-500/5 p-4">
            <span class="text-[10px] font-bold uppercase tracking-wider text-amber-400"><?= htmlspecialchars(__t('akademik.live_classes.dijadwalkan', 'Dijadwalkan')) ?></span>
            <span class="block text-2xl font-black text-amber-300 mt-1"><?= (int)$stats['scheduled_count'] ?></span>
        </div>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('akademik.common.selesai', 'Selesai')) ?></span>
            <span class="block text-2xl font-black text-slate-300 mt-1"><?= (int)$stats['ended_count'] ?></span>
        </div>
    </div>

    <!-- Filter -->
    <form method="GET" class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 flex flex-wrap items-center gap-2.5">
        <select name="status" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-200">
            <option value=""><?= htmlspecialchars(__t('akademik.common.semua_status', 'Semua Status')) ?></option>
            <option value="live" <?= $filter_status === 'live' ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.live_classes.berlangsung', 'Berlangsung')) ?></option>
            <option value="scheduled" <?= $filter_status === 'scheduled' ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.live_classes.dijadwalkan', 'Dijadwalkan')) ?></option>
            <option value="ended" <?= $filter_status === 'ended' ? 'selected' : '' ?>><?= htmlspecialchars(__t('akademik.common.selesai', 'Selesai')) ?></option>
        </select>
        <?php if ($is_manager_role): ?>
            <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-200">
                <option value=""><?= htmlspecialchars(__t('akademik.common.semua_kelas', 'Semua Kelas')) ?></option>
                <?php foreach ($classes as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $filter_class === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <div class="relative flex-1 sm:max-w-xs">
            <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="<?= htmlspecialchars(__t('akademik.live_classes.cari_judul_mapel_guru', 'Cari judul / mapel / guru...'), ENT_QUOTES, 'UTF-8') ?>"
                   class="w-full rounded-xl border border-white/10 bg-slate-950 pl-8 pr-3 py-1.5 text-xs text-slate-200 placeholder:text-slate-500">
            <i class="fa-solid fa-magnifying-glass absolute left-3 top-2.5 text-[11px] text-slate-500"></i>
        </div>
        <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-3.5 py-1.5 text-xs font-bold text-white transition"><?= htmlspecialchars(__t('common.filter', 'Filter')) ?></button>
        <?php if ($filter_status !== '' || $filter_class > 0 || $search_q !== ''): ?>
            <a href="live_classes.php" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-3 py-1.5 text-xs font-semibold text-slate-400 transition"><?= htmlspecialchars(__t('berita.reset', 'Reset')) ?></a>
        <?php endif; ?>
    </form>

    <!-- Daftar Sesi -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        <?php foreach ($sessions as $s):
            $platform_info = $platform_meta[$s['platform']] ?? $platform_meta['lainnya'];
            $is_joinable = canJoinLiveClass($pdo, $s, $user_role, $user_id);
            $is_manage = canManageLiveClass($s, $user_role, $user_id);
            $start_ts = strtotime($s['scheduled_at']);
            $end_ts = $start_ts + max(15, (int)$s['duration_minutes']) * 60;
        ?>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 flex flex-col justify-between space-y-4 hover:border-rose-500/30 transition">
            <div>
                <div class="flex items-center justify-between gap-2 mb-2">
                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase bg-rose-500/20 text-rose-300 border border-rose-500/30 flex items-center gap-1">
                        <i class="fa-solid <?= $platform_info['icon'] ?>"></i> <?= htmlspecialchars($platform_info['label']) ?>
                    </span>
                    <span class="px-2 py-0.5 rounded-full text-[9px] font-extrabold uppercase tracking-wider border <?= getLiveClassStatusBadge($s['status']) ?>">
                        <?= htmlspecialchars(getLiveClassStatusLabel($s['status'])) ?>
                    </span>
                </div>
                <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($s['title']) ?></h4>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars($s['subject']) ?> • <?= htmlspecialchars($s['class_name'] ?? __t('akademik.live_class_detail.semua_kelas', 'Semua Kelas')) ?></p>
                <p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('akademik.live_classes.pengajar', 'Pengajar:')) ?> <?= htmlspecialchars($s['teacher_name'] ?? '-') ?></p>
                <p class="text-[11px] text-slate-400 mt-2 font-mono">
                    <i class="fa-regular fa-clock mr-1"></i><?= date('d M Y H:i', $start_ts) ?> <?= htmlspecialchars(__t('akademik.common.wib', 'WIB')) ?>
                    <span class="text-slate-600">•</span> <?= (int)$s['duration_minutes'] ?> <?= htmlspecialchars(__t('akademik.common.menit', 'menit')) ?>
                </p>
                <?php if ($s['notes']): ?>
                    <p class="text-[11px] text-slate-500 mt-1 line-clamp-2"><?= htmlspecialchars($s['notes']) ?></p>
                <?php endif; ?>
            </div>

            <div class="space-y-2">
                <div class="flex items-center justify-between text-[11px] text-slate-400">
                    <span class="text-emerald-400 font-semibold"><i class="fa-solid fa-users mr-1"></i> <?= (int)$s['attendee_count'] ?> <?= htmlspecialchars(__t('akademik.common.hadir', 'Hadir')) ?></span>
                    <?php if ((int)$s['resource_count'] > 0): ?>
                        <span><i class="fa-solid fa-paperclip mr-1"></i><?= (int)$s['resource_count'] ?> <?= htmlspecialchars(__t('info.stat_attachments', 'Lampiran')) ?></span>
                    <?php endif; ?>
                </div>

                <div class="flex items-center gap-2">
                    <a href="live_class_detail.php?id=<?= (int)$s['id'] ?>" class="flex-1 text-center rounded-xl bg-slate-800 hover:bg-slate-700 px-3 py-2 text-xs font-bold text-white transition">
                        <i class="fa-solid fa-circle-info mr-1"></i> <?= htmlspecialchars(__t('common.detail', 'Detail')) ?>
                    </a>
                    <?php if ($is_joinable): ?>
                        <a href="live_class_detail.php?id=<?= (int)$s['id'] ?>#ruang" class="flex-1 text-center rounded-xl bg-blue-600 hover:bg-blue-500 px-3 py-2 text-xs font-bold text-white transition">
                            <i class="fa-solid fa-right-to-bracket mr-1"></i> <?= htmlspecialchars(__t('pub.login', 'Masuk')) ?>
                        </a>
                    <?php endif; ?>
                    <?php if ($is_manage): ?>
                        <button type="button" onclick="openSessionModal('edit', <?= htmlspecialchars(json_encode($s), ENT_QUOTES, 'UTF-8') ?>)"
                                class="rounded-xl bg-white/5 hover:bg-white/10 p-2 text-slate-300 transition" title="<?= htmlspecialchars(__t('akademik.live_classes.edit_sesi', 'Edit Sesi'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-pen-to-square text-xs"></i>
                        </button>
                    <?php endif; ?>
                </div>

                <?php if ($is_manage): ?>
                    <div class="flex items-center gap-2 pt-1">
                        <?php if ($s['status'] !== 'live' && $s['status'] !== 'ended'): ?>
                            <form method="POST" class="flex-1">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="start_live">
                                <input type="hidden" name="live_class_id" value="<?= (int)$s['id'] ?>">
                                <button type="submit" class="w-full rounded-xl bg-emerald-600/80 hover:bg-emerald-500 px-2 py-1.5 text-[11px] font-bold text-white transition">
                                    <i class="fa-solid fa-play mr-1"></i> <?= htmlspecialchars(__t('akademik.common.mulai', 'Mulai')) ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        <?php if ($s['status'] === 'live'): ?>
                            <form method="POST" class="flex-1">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="end_live">
                                <input type="hidden" name="live_class_id" value="<?= (int)$s['id'] ?>">
                                <button type="submit" class="w-full rounded-xl bg-rose-600/80 hover:bg-rose-500 px-2 py-1.5 text-[11px] font-bold text-white transition">
                                    <i class="fa-solid fa-stop mr-1"></i> <?= htmlspecialchars(__t('akademik.common.akhiri', 'Akhiri')) ?>
                                </button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('akademik.live_classes.hapus_sesi_ini_beserta_presensi_lampiran', 'Hapus sesi ini beserta presensi, lampiran, dan umpan baliknya?')), ENT_QUOTES, 'UTF-8') ?>);" class="flex-1">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_live">
                            <input type="hidden" name="live_class_id" value="<?= (int)$s['id'] ?>">
                            <button type="submit" class="w-full rounded-xl bg-slate-800 hover:bg-rose-600/60 px-2 py-1.5 text-[11px] font-bold text-rose-300 transition">
                                <i class="fa-solid fa-trash-can mr-1"></i> <?= htmlspecialchars(__t('delete', 'Hapus')) ?>
                            </button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (empty($sessions)): ?>
            <div class="col-span-full rounded-2xl border border-white/10 bg-slate-900/40 p-8 text-center text-xs text-slate-400">
                <?= htmlspecialchars(__t('akademik.live_classes.belum_ada_sesi_kelas_live_yang_sesuai', 'Belum ada sesi Kelas Live yang sesuai filter.')) ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Paginasi -->
    <?php if ($total_pages > 1): ?>
        <div class="flex items-center justify-center gap-2">
            <?php if ($page > 1): ?>
                <a href="<?= htmlspecialchars($pagination_url($page - 1)) ?>" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-3 py-1.5 text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('akademik.common.sebelumnya', 'Sebelumnya')) ?></a>
            <?php endif; ?>
            <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('akademik.live_classes.halaman', 'Halaman')) ?> <?= $page ?> <?= htmlspecialchars(__t('akademik.common.dari', 'dari')) ?> <?= $total_pages ?></span>
            <?php if ($page < $total_pages): ?>
                <a href="<?= htmlspecialchars($pagination_url($page + 1)) ?>" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-3 py-1.5 text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('common.next', 'Berikutnya')) ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($is_manager_role): ?>
<!-- Modal Buat / Edit Sesi -->
<div id="sessionModal" class="fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm hidden flex items-center justify-center p-4">
    <div class="bg-slate-900 border border-white/10 rounded-3xl max-w-2xl w-full p-6 shadow-2xl space-y-4 max-h-[92vh] overflow-y-auto custom-scrollbar">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 id="sessionModalTitle" class="text-sm font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-video text-rose-400"></i>
                <span><?= htmlspecialchars(__t('akademik.common.buat_sesi_kelas_live', 'Buat Sesi Kelas Live')) ?></span>
            </h3>
            <button type="button" onclick="closeSessionModal()" class="text-slate-400 hover:text-white"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" id="session_action" value="create_live">
            <input type="hidden" name="live_class_id" id="session_id">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.ambil_dari_jadwal_pelajaran_opsional', 'Ambil dari Jadwal Pelajaran (opsional)')) ?></label>
                    <select id="session_timetable" onchange="applyTimetable()" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                        <option value=""><?= htmlspecialchars(__t('akademik.live_classes.pilih_slot_jadwal_untuk_mengisi_otomatis', '-- Pilih slot jadwal untuk mengisi otomatis --')) ?></option>
                        <?php foreach ($timetable_options as $tt): ?>
                            <option value="<?= (int)$tt['id'] ?>">
                                <?= htmlspecialchars($tt['day']) ?> <?= htmlspecialchars(substr((string)$tt['start_time'], 0, 5)) ?>-<?= htmlspecialchars(substr((string)$tt['end_time'], 0, 5)) ?>
                                • <?= htmlspecialchars($tt['subject_name']) ?>
                                • <?= htmlspecialchars($tt['class_name'] ?? __t('akademik.live_class_detail.semua_kelas', 'Semua Kelas')) ?>
                                <?= !empty($tt['teacher_name']) ? '• ' . htmlspecialchars($tt['teacher_name']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.judul_pertemuan', 'Judul Pertemuan')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="title" id="session_title" required maxlength="200" placeholder="<?= htmlspecialchars(__t('akademik.live_classes.mis_pembahasan_bab_3_integral', 'mis. Pembahasan Bab 3: Integral'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.common.mata_pelajaran', 'Mata Pelajaran')) ?> <span class="text-rose-400">*</span></label>
                    <input type="text" name="subject" id="session_subject" required maxlength="100" placeholder="<?= htmlspecialchars(__t('akademik.live_classes.matematika', 'Matematika'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.common.kelas', 'Kelas')) ?></label>
                    <select name="class_id" id="session_class" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                        <option value=""><?= htmlspecialchars(__t('akademik.common.semua_kelas', 'Semua Kelas')) ?></option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.platform', 'Platform')) ?></label>
                    <select name="platform" id="session_platform" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                        <option value="jitsi"><?= htmlspecialchars(__t('akademik.live_classes.jitsi_meet_auto_room_gratis', 'Jitsi Meet (Auto-Room Gratis)')) ?></option>
                        <option value="zoom"><?= htmlspecialchars(__t('akademik.live_classes.zoom_meeting', 'Zoom Meeting')) ?></option>
                        <option value="gmeet"><?= htmlspecialchars(__t('akademik.live_classes.google_meet', 'Google Meet')) ?></option>
                        <option value="lainnya"><?= htmlspecialchars(__t('tracer.activity_lainnya', 'Lainnya')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.url_meeting', 'URL Meeting')) ?></label>
                    <input type="url" name="meeting_url" id="session_url" placeholder="<?= htmlspecialchars(__t('akademik.live_classes.kosongkan_untuk_jitsi_zoom_otomatis', 'Kosongkan untuk Jitsi/Zoom otomatis'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.password_meeting_opsional', 'Password Meeting (opsional)')) ?></label>
                    <input type="text" name="meeting_password" id="session_password" maxlength="100" placeholder="<?= htmlspecialchars(__t('akademik.live_classes.kode_akses_ruang', 'Kode akses ruang'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.jadwal_mulai', 'Jadwal Mulai')) ?></label>
                    <input type="datetime-local" name="scheduled_at" id="session_schedule" value="<?= date('Y-m-d\TH:i') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.durasi_menit', 'Durasi (menit)')) ?></label>
                    <input type="number" name="duration_minutes" id="session_duration" min="15" max="600" value="60"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('akademik.live_classes.catatan_sesi', 'Catatan Sesi')) ?></label>
                    <textarea name="notes" id="session_notes" rows="2" placeholder="<?= htmlspecialchars(__t('akademik.live_classes.agenda_bab_yang_dibahas_atau_instruksi', 'Agenda, bab yang dibahas, atau instruksi peserta...'), ENT_QUOTES, 'UTF-8') ?>"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white"></textarea>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-4 text-xs text-slate-300">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="allow_self_attendance" id="session_self_att" checked class="rounded border-white/20 bg-slate-950 text-rose-500">
                    <?= htmlspecialchars(__t('akademik.live_classes.izinkan_siswa_menandai_kehadiran_sendiri', 'Izinkan siswa menandai kehadiran sendiri')) ?>
                </label>
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="sync_to_presence" id="session_sync" class="rounded border-white/20 bg-slate-950 text-rose-500">
                    <?= htmlspecialchars(__t('akademik.live_classes.sinkronkan_ke_presensi_harian_saat_sesi', 'Sinkronkan ke presensi harian saat sesi berakhir')) ?>
                </label>
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="send_notification" id="session_notify" checked class="rounded border-white/20 bg-slate-950 text-rose-500">
                    <?= htmlspecialchars(__t('akademik.live_classes.kirim_notifikasi_peserta', 'Kirim notifikasi peserta')) ?>
                </label>
            </div>

            <div class="pt-3 border-t border-white/10 flex items-center justify-end gap-2">
                <button type="button" onclick="closeSessionModal()" class="rounded-xl bg-slate-800 px-4 py-2 text-xs font-semibold text-white"><?= htmlspecialchars(__t('cancel', 'Batal')) ?></button>
                <button type="submit" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-rose-500/20">
                    <i class="fa-solid fa-floppy-disk mr-1"></i> <?= htmlspecialchars(__t('akademik.live_classes.simpan_sesi', 'Simpan Sesi')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const timetableData = <?= json_encode(array_combine(
    array_map(fn($t) => (int)$t['id'], $timetable_options),
    array_map(fn($t) => [
        'class_id' => (int)($t['class_id'] ?? 0),
        'subject' => $t['subject_name'],
        'day' => $t['day'],
        'start' => substr((string)$t['start_time'], 0, 5),
        'end' => substr((string)$t['end_time'], 0, 5),
    ], $timetable_options)
), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function nextDateForDay(dayName) {
    const dayMap = { Minggu: 0, Senin: 1, Selasa: 2, Rabu: 3, Kamis: 4, Jumat: 5, Sabtu: 6 };
    const target = dayMap[dayName];
    if (target === undefined) return new Date();
    const now = new Date();
    const diff = (target - now.getDay() + 7) % 7;
    return new Date(now.getFullYear(), now.getMonth(), now.getDate() + diff);
}
function applyTimetable() {
    const id = document.getElementById('session_timetable').value;
    const data = timetableData[id];
    if (!data) return;

    document.getElementById('session_title').value = <?= json_encode(__t('akademik.live_classes.kelas_live', 'Kelas Live ')) ?> + data.subject;
    document.getElementById('session_subject').value = data.subject;
    document.getElementById('session_class').value = data.class_id || '';

    const target = nextDateForDay(data.day);
    const yyyy = target.getFullYear();
    const mm = String(target.getMonth() + 1).padStart(2, '0');
    const dd = String(target.getDate()).padStart(2, '0');
    document.getElementById('session_schedule').value = yyyy + '-' + mm + '-' + dd + 'T' + data.start;

    const startParts = data.start.split(':');
    const endParts = data.end.split(':');
    const minutes = (+endParts[0] * 60 + +endParts[1]) - (+startParts[0] * 60 + +startParts[1]);
    if (minutes > 0) {
        document.getElementById('session_duration').value = Math.min(600, Math.max(15, minutes));
    }
}
function openSessionModal(mode, data) {
    data = data || {};
    const isEdit = mode === 'edit';
    document.getElementById('session_action').value = isEdit ? 'update_live' : 'create_live';
    document.getElementById('session_id').value = data.id || '';
    document.getElementById('sessionModalTitle').innerHTML = isEdit
        ? '<i class="fa-solid fa-pen-to-square text-rose-400"></i><span><?= htmlspecialchars(__t('akademik.live_classes.edit_sesi_kelas_live', 'Edit Sesi Kelas Live')) ?></span>'
        : '<i class="fa-solid fa-video text-rose-400"></i><span><?= htmlspecialchars(__t('akademik.common.buat_sesi_kelas_live', 'Buat Sesi Kelas Live')) ?></span>';
    document.getElementById('session_title').value = data.title || '';
    document.getElementById('session_subject').value = data.subject || '';
    document.getElementById('session_class').value = data.class_id || '';
    document.getElementById('session_platform').value = data.platform || 'jitsi';
    document.getElementById('session_url').value = data.meeting_url || '';
    document.getElementById('session_password').value = data.meeting_password || '';
    document.getElementById('session_schedule').value = data.scheduled_at ? data.scheduled_at.replace(' ', 'T').slice(0, 16) : '<?= date('Y-m-d\TH:i') ?>';
    document.getElementById('session_duration').value = data.duration_minutes || 60;
    document.getElementById('session_notes').value = data.notes || '';
    document.getElementById('session_self_att').checked = data.allow_self_attendance === undefined ? true : Number(data.allow_self_attendance) === 1;
    document.getElementById('session_sync').checked = Number(data.sync_to_presence) === 1;
    document.getElementById('session_notify').checked = !isEdit;
    document.getElementById('session_timetable').value = '';
    document.getElementById('sessionModal').classList.remove('hidden');
}
function closeSessionModal() {
    document.getElementById('sessionModal').classList.add('hidden');
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
