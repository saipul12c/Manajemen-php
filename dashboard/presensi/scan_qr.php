<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['guru', 'staf', 'administrator']);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';
$database_available = isDbConnected() && !($pdo instanceof OfflinePDO);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'db_health') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$database_available) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'db_offline' => true,
            'message' => __t('presensi.scan.db_unavailable', 'Database sekolah tidak tersedia.')
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    echo json_encode(['success' => true, 'db_available' => true]);
    exit;
}

// -------------------------------------------------------------
// 1. AJAX HANDLER: PENCATATAN PRESENSI DARI QR / BARCODE SCAN
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'scan_attend') {
    header('Content-Type: application/json');

    if (!$database_available) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'db_offline' => true,
            'message' => __t('presensi.scan.db_unavailable_scanner', 'Database sekolah tidak tersedia. Scanner dinonaktifkan; scan tidak dicatat.')
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // Endpoint ini dipanggil berulang dari halaman yang sama (scan manual beruntun
    // dan loop sinkronisasi offline multi-record), jadi token tidak boleh sekali pakai.
    // Replay scan yang sama dicegah oleh idempotensi request_id + unique presensi harian.
    if (!validateCsrfToken($_POST['csrf_token'] ?? '', false)) {
        echo json_encode(['success' => false, 'message' => __t('presensi.scan.csrf_invalid', 'Token keamanan CSRF tidak valid.')]);
        exit;
    }

    $request_id = strtolower(trim($_POST['request_id'] ?? ''));
    if ($request_id !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $request_id)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => __t('presensi.scan.request_id_invalid', 'ID pemindaian tidak valid.')]);
        exit;
    }

    $qr_code = trim($_POST['qr_code'] ?? '');
    $attend_mode = trim($_POST['attend_mode'] ?? 'masuk'); // 'masuk' atau 'pulang'

    if (!in_array($attend_mode, ['masuk', 'pulang'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => __t('presensi.scan.mode_invalid', 'Mode presensi tidak valid.')]);
        exit;
    }

    if (empty($qr_code)) {
        echo json_encode(['success' => false, 'message' => __t('presensi.scan.code_empty', 'Kode QR atau Barcode kosong.')]);
        exit;
    }
    if (strlen($qr_code) > 255) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => __t('presensi.scan.code_too_long', 'Kode QR atau Barcode terlalu panjang.')]);
        exit;
    }

    if ($request_id === '') {
        // Klien lama tanpa request_id: turunkan ID deterministik per menit agar retry
        // dalam menit yang sama ter-deduplikasi, bukan UUID acak baru di setiap percobaan.
        $request_hex = hash('sha256', $user_id . '|' . $qr_code . '|' . $attend_mode . '|' . date('YmdHi'));
        $request_id = substr($request_hex, 0, 8) . '-' . substr($request_hex, 8, 4) . '-4'
            . substr($request_hex, 13, 3) . '-a' . substr($request_hex, 17, 3) . '-'
            . substr($request_hex, 20, 12);
    }

    // Ekstrak kode jika berformat ID-X atau STUDENT:X atau NISN murni
    $cleaned_code = $qr_code;
    if (strpos($qr_code, ':') !== false) {
        $parts = explode(':', $qr_code);
        $cleaned_code = end($parts);
    }
    $cleaned_code = str_replace('ID-', '', $cleaned_code);

    // Cari siswa berdasarkan NISN atau ID
    $stmt_find = $pdo->prepare("
        SELECT u.id, u.name, u.nisn, u.gender, c.name as class_name
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE (u.nisn = ? OR u.id = ?) AND u.role = 'siswa'
        LIMIT 1
    ");
    $stmt_find->execute([$cleaned_code, is_numeric($cleaned_code) ? (int)$cleaned_code : 0]);
    $student = $stmt_find->fetch();

    if (!$student) {
        echo json_encode([
            'success' => false,
            'message' => __tf('presensi.scan.student_not_found', ['code' => $cleaned_code], 'Data siswa tidak ditemukan untuk kode: :code')
        ]);
        exit;
    }

    // Idempotensi: request_id yang sama hanya dianggap duplikat bila payload cocok.
    $stmt_event = $pdo->prepare("
        SELECT e.*, u.name AS student_name, u.nisn, u.gender, c.name AS class_name
        FROM attendance_scan_events e
        JOIN users u ON e.student_id = u.id
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE e.recorded_by = ? AND e.request_id = ?
        LIMIT 1
    ");
    $stmt_event->execute([$user_id, $request_id]);
    $saved_event = $stmt_event->fetch();
    if ($saved_event) {
        if ((int)$saved_event['student_id'] !== (int)$student['id'] || $saved_event['attend_mode'] !== $attend_mode) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'message' => __t('presensi.scan.request_id_conflict', 'ID pemindaian sudah digunakan untuk scan yang berbeda. Muat ulang halaman lalu pindai kembali.')
            ]);
            exit;
        }
        echo json_encode([
            'success' => true,
            'student_id' => (int)$saved_event['student_id'],
            'student_name' => $saved_event['student_name'],
            'nisn' => $saved_event['nisn'],
            'class_name' => $saved_event['class_name'] ?: __t('presensi.scan.class_regular', 'Reguler'),
            'gender' => $saved_event['gender'] ?? 'L',
            'time' => date('H:i', strtotime($saved_event['scan_time'])),
            'mode' => $saved_event['attend_mode'],
            'is_late' => (bool)$saved_event['is_late'],
            'message' => $saved_event['status_message'],
            'duplicate' => true
        ]);
        exit;
    }

    $client_scanned_at = trim($_POST['client_scanned_at'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $client_scanned_at)) {
        $client_scanned_at = null;
    }

    // Tanggal & keterlambatan dihitung dari waktu scan klien (scan offline), bukan
    // dari waktu sinkronisasi. Tolak timestamp masa depan (>5 menit) / terlalu lampau.
    $scan_ts = time();
    if ($client_scanned_at !== null) {
        $client_ts = strtotime($client_scanned_at);
        if ($client_ts !== false && $client_ts <= time() + 300 && $client_ts >= strtotime('-30 days')) {
            $scan_ts = $client_ts;
        }
    }

    $today = date('Y-m-d', $scan_ts);
    $time_now = date('H:i:s', $scan_ts);
    $time_formatted = date('H:i', $scan_ts);
    $scan_datetime = $today . ' ' . $time_now;

    // Tentukan status keterlambatan jika mode masuk (batas jam 07:15)
    $is_late = false;
    if ($attend_mode === 'masuk') {
        $limit_time = '07:15:00';
        $is_late = ($time_now > $limit_time);
        if ($is_late) {
            $notes_text = __tf('presensi.scan.note_late_in', ['time' => $time_formatted], 'Terlambat Masuk (Pindai Pukul :time WIB)');
            $status_msg = __tf('presensi.scan.status_late_in', ['time' => $time_formatted], 'TERLAMBAT MASUK (:time WIB)');
        } else {
            $notes_text = __tf('presensi.scan.note_on_time', ['time' => $time_formatted], 'Hadir Tepat Waktu (Pindai Pukul :time WIB)');
            $status_msg = __tf('presensi.scan.status_on_time', ['time' => $time_formatted], 'HADIR TEPAT WAKTU (:time WIB)');
        }
    } else {
        $notes_text = __tf('presensi.scan.note_out', ['time' => $time_formatted], 'Presensi Pulang Sekolah (Pindai Pukul :time WIB)');
        $status_msg = __tf('presensi.scan.status_out', ['time' => $time_formatted], 'PULANG SEKOLAH (:time WIB)');
    }

    $pdo->beginTransaction();
    try {
        $stmt_add_event = $pdo->prepare("
            INSERT INTO attendance_scan_events
                (request_id, recorded_by, student_id, attend_mode, is_late, scan_time, status_message, client_scanned_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt_add_event->execute([
            $request_id,
            $user_id,
            $student['id'],
            $attend_mode,
            $is_late ? 1 : 0,
            $scan_datetime,
            $status_msg,
            $client_scanned_at
        ]);
        // Cek apakah sudah ada presensi hari ini (di dalam transaksi yang sama)
        $stmt_chk = $pdo->prepare("SELECT id, status, notes FROM student_attendance WHERE student_id = ? AND date = ?");
        $stmt_chk->execute([$student['id'], $today]);
        $existing = $stmt_chk->fetch();

        if ($existing) {
            $merged_notes = $existing['notes'] ? ($existing['notes'] . " | " . $notes_text) : $notes_text;
            $merged_notes = mb_strimwidth($merged_notes, 0, 255, '');
            // Jika mode masuk, update status sesuai ketepatan waktu. Jika mode pulang, pertahankan status presensi awal.
            $target_status = ($attend_mode === 'masuk') ? ($is_late ? 'terlambat' : 'hadir') : $existing['status'];
            $stmt_up = $pdo->prepare("
                UPDATE student_attendance
                SET status = ?, notes = ?, recorded_by = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt_up->execute([$target_status, $merged_notes, $user_id, $existing['id']]);
        } else {
            $initial_status = ($attend_mode === 'masuk' && $is_late) ? 'terlambat' : 'hadir';
            $stmt_ins = $pdo->prepare("
                INSERT INTO student_attendance (student_id, date, status, notes, recorded_by)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt_ins->execute([$student['id'], $today, $initial_status, $notes_text, $user_id]);
        }
        $pdo->commit();
    } catch (PDOException $event_error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($event_error->getCode() !== '23000') {
            throw $event_error;
        }

        // Race: event scan duplikat ATAU presensi harian duplikat (dua operator bersamaan).
        $stmt_retry_event = $pdo->prepare("
            SELECT e.*, u.name AS student_name, u.nisn, u.gender, c.name AS class_name
            FROM attendance_scan_events e
            JOIN users u ON e.student_id = u.id
            LEFT JOIN classes c ON u.class_id = c.id
            WHERE e.recorded_by = ? AND e.request_id = ?
            LIMIT 1
        ");
        $stmt_retry_event->execute([$user_id, $request_id]);
        $saved_event = $stmt_retry_event->fetch();
        if ($saved_event) {
            if ((int)$saved_event['student_id'] !== (int)$student['id'] || $saved_event['attend_mode'] !== $attend_mode) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => __t('presensi.scan.request_id_conflict', 'ID pemindaian sudah digunakan untuk scan yang berbeda. Muat ulang halaman lalu pindai kembali.')]);
                exit;
            }
            echo json_encode([
                'success' => true,
                'student_id' => (int)$saved_event['student_id'],
                'student_name' => $saved_event['student_name'],
                'nisn' => $saved_event['nisn'],
                'class_name' => $saved_event['class_name'] ?: __t('presensi.scan.class_regular', 'Reguler'),
                'gender' => $saved_event['gender'] ?? 'L',
                'time' => date('H:i', strtotime($saved_event['scan_time'])),
                'mode' => $saved_event['attend_mode'],
                'is_late' => (bool)$saved_event['is_late'],
                'message' => $saved_event['status_message'],
                'duplicate' => true
            ]);
            exit;
        }

        // Bukan duplikat event: gabungkan ke presensi yang dibuat operator lain.
        $pdo->beginTransaction();
        try {
            try {
                $pdo->prepare("
                    INSERT INTO attendance_scan_events
                        (request_id, recorded_by, student_id, attend_mode, is_late, scan_time, status_message, client_scanned_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$request_id, $user_id, $student['id'], $attend_mode, $is_late ? 1 : 0, $scan_datetime, $status_msg, $client_scanned_at]);
            } catch (PDOException $innerEventError) {
                if ($innerEventError->getCode() !== '23000') {
                    throw $innerEventError;
                }
            }
            $stmt_chk2 = $pdo->prepare("SELECT id, status, notes FROM student_attendance WHERE student_id = ? AND date = ?");
            $stmt_chk2->execute([$student['id'], $today]);
            $existing2 = $stmt_chk2->fetch();
            if ($existing2) {
                $merged_notes2 = mb_strimwidth($existing2['notes'] ? ($existing2['notes'] . " | " . $notes_text) : $notes_text, 0, 255, '');
                $target_status2 = ($attend_mode === 'masuk') ? ($is_late ? 'terlambat' : 'hadir') : $existing2['status'];
                $pdo->prepare("UPDATE student_attendance SET status = ?, notes = ?, recorded_by = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$target_status2, $merged_notes2, $user_id, $existing2['id']]);
            } else {
                $initial_status2 = ($attend_mode === 'masuk' && $is_late) ? 'terlambat' : 'hadir';
                $pdo->prepare("INSERT INTO student_attendance (student_id, date, status, notes, recorded_by) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$student['id'], $today, $initial_status2, $notes_text, $user_id]);
            }
            $pdo->commit();
        } catch (Throwable $recoveryError) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $recoveryError;
        }

        echo json_encode([
            'success' => true,
            'student_id' => (int)$student['id'],
            'student_name' => $student['name'],
            'nisn' => $student['nisn'],
            'class_name' => $student['class_name'] ?: __t('presensi.scan.class_regular', 'Reguler'),
            'gender' => $student['gender'] ?? 'L',
            'time' => $time_formatted,
            'mode' => $attend_mode,
            'is_late' => $is_late,
            'message' => $status_msg,
            'duplicate' => true
        ]);
        exit;
    }

    // Integrasi Notifikasi Real-time ke Orang Tua via WA Gateway
    $wa_status = 'tidak_ada_nomor';
    try {
        $stmt_p = $pdo->prepare("
            SELECT u_p.name as parent_name, u_p.phone as parent_phone 
            FROM parent_students ps
            JOIN users u_p ON ps.parent_id = u_p.id
            WHERE ps.student_id = ?
            LIMIT 1
        ");
        $stmt_p->execute([$student['id']]);
        $parent = $stmt_p->fetch();
        if ($parent && !empty($parent['parent_phone'])) {
            $mode_str = ($attend_mode === 'masuk') ? __t('presensi.scan.wa_mode_in', 'MASUK SEKOLAH') : __t('presensi.scan.wa_mode_out', 'PULANG SEKOLAH');
            $status_str = $is_late ? "⚠ï¸ " . __tf('presensi.scan.wa_status_late', ['time' => $time_formatted], 'TERLAMBAT (Pukul :time WIB)') : "✅ " . __tf('presensi.scan.wa_status_on_time', ['time' => $time_formatted], 'TEPAT WAKTU (Pukul :time WIB)');
            $wa_scan_msg = __tf('presensi.scan.wa_message', ['parent' => $parent['parent_name'], 'student' => $student['name'], 'mode' => $mode_str, 'status' => $status_str], "Halo Bpk/Ibu *:parent*,\n\nPemberitahuan presensi: Ananda *:student* telah melakukan pemindaian QR presensi *:mode* hari ini dengan status *:status*.\n\nTerima kasih, salam dari Tim Kesiswaan.");
            $wa_result = sendWhatsAppNotification($pdo, $parent['parent_phone'], $parent['parent_name'], $wa_scan_msg, 'presensi');
            $wa_status = !empty($wa_result['success']) ? 'terkirim' : (!empty($wa_result['disabled']) ? 'belum_dikonfigurasi' : 'gagal');
        }
    } catch (Exception $e_scan_wa) {
        $wa_status = 'gagal';
    }

    logActivity($pdo, 'SCAN_ATTENDANCE', "Pindai presensi [$attend_mode] {$student['name']} ($cleaned_code)");

    echo json_encode([
        'success'      => true,
        'student_id'   => $student['id'],
        'student_name' => $student['name'],
        'nisn'         => $student['nisn'],
        'class_name'   => $student['class_name'] ?: __t('presensi.scan.class_regular', 'Reguler'),
        'gender'       => $student['gender'] ?? 'L',
        'time'         => $time_formatted,
        'mode'         => $attend_mode,
        'is_late'      => $is_late,
        'message'      => $status_msg,
        'wa_status'    => $wa_status
    ]);
    exit;
}

// -------------------------------------------------------------
// 2. QUERY DAFTAR HADIR HARI INI
// -------------------------------------------------------------
$today = date('Y-m-d');
$stmt_today = $pdo->prepare("
    SELECT sa.*, u.name as student_name, u.nisn, c.name as class_name, rec.name as recorder_name
    FROM student_attendance sa
    JOIN users u ON sa.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    JOIN users rec ON sa.recorded_by = rec.id
    WHERE sa.date = ?
    ORDER BY sa.updated_at DESC LIMIT 30
");
$stmt_today->execute([$today]);
$today_records = $stmt_today->fetchAll();

$page_title = __t('presensi.scan.page_title', 'Scanner Presensi Cepat QR & Barcode');
require_once __DIR__ . "/../includes/header.php";
?>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>

<div class="space-y-6">

    <!-- Header Action Bar -->
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-500/20 text-emerald-400 text-xl border border-emerald-500/30 shadow-lg shadow-emerald-500/10">
                    <i class="fa-solid fa-camera"></i>
                </span>
                <div>
                    <h1 class="text-2xl font-bold tracking-tight text-white"><?= htmlspecialchars(__t('presensi.scan.heading', 'Scanner Presensi Cepat Digital')) ?></h1>
                    <p class="text-xs sm:text-sm text-slate-400">
                        <?= htmlspecialchars(__t('presensi.scan.subheading', 'Mendukung Kamera HP (Kamera Depan/Belakang), Barcode Laser USB/Bluetooth, dan QR Code.')) ?>
                    </p>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a href="attendance.php" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-slate-800 px-3.5 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-700 transition">
                <i class="fa-solid fa-calendar-days"></i> <?= htmlspecialchars(__t('presensi.scan.nav_recap', 'Rekap Presensi')) ?>
            </a>
            <a href="qr_card.php" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2 text-xs font-bold text-white shadow-lg shadow-blue-500/25 hover:bg-blue-500 transition">
                <i class="fa-solid fa-id-card"></i> <?= htmlspecialchars(__t('presensi.scan.nav_print_card', 'Cetak Kartu Pelajar')) ?>
            </a>
        </div>
    </div>

    <div id="attendanceDatabaseNotice" class="<?= $database_available ? 'hidden' : '' ?> rounded-2xl border border-rose-500/40 bg-rose-950/40 p-4 text-sm text-rose-100" role="alert" aria-live="assertive">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-xs leading-relaxed"><?= htmlspecialchars(__t('presensi.scan.db_notice', 'Database sekolah tidak tersedia. Scanner dan sinkronisasi antrean dinonaktifkan; scan baru tidak akan masuk antrean atau tercatat.')) ?></p>
            <button type="button" onclick="window.location.reload()" class="shrink-0 rounded-lg border border-rose-300/30 px-3 py-2 text-xs font-semibold"><?= htmlspecialchars(__t('presensi.scan.retry', 'Coba lagi')) ?></button>
        </div>
    </div>

    <div id="attendanceQueueNotice" class="hidden rounded-2xl border border-amber-500/30 bg-amber-950/30 p-4 text-sm text-amber-100" role="status" aria-live="polite">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p id="attendanceQueueMessage" class="text-xs leading-relaxed"></p>
            <div class="flex shrink-0 gap-2">
                <button type="button" id="syncAttendanceQueueButton" onclick="syncOfflineAttendance()" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-50"><?= htmlspecialchars(__t('presensi.scan.sync_queue', 'Sinkronkan antrean')) ?></button>
                <button type="button" id="retryFailedAttendanceButton" onclick="retryFailedAttendanceScans()" class="hidden rounded-lg border border-amber-400/30 px-3 py-2 text-xs font-semibold text-amber-100"><?= htmlspecialchars(__t('presensi.scan.retry_failed', 'Coba ulang gagal')) ?></button>
                <button type="button" id="clearFailedAttendanceButton" onclick="clearFailedAttendanceScans()" class="hidden rounded-lg border border-rose-400/30 px-3 py-2 text-xs font-semibold text-rose-200"><?= htmlspecialchars(__t('presensi.scan.clear_failed', 'Hapus scan gagal')) ?></button>
            </div>
        </div>
    </div>

    <!-- Scanner & Today's Attendance Layout -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">

        <!-- Left: Camera Viewport & Controls (7 Cols) -->
        <div id="attendanceScannerPanel" data-requires-db class="lg:col-span-7 space-y-4">
            
            <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 shadow-2xl backdrop-blur space-y-4">
                
                <!-- Mode Presensi Pill Selector -->
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="text-xs font-bold text-slate-300 uppercase tracking-wider"><?= htmlspecialchars(__t('presensi.scan.mode_label', 'Mode:')) ?></span>
                        <div class="inline-flex rounded-xl p-1 bg-slate-950 border border-white/10">
                            <button type="button" onclick="setAttendMode('masuk')" id="btnModeMasuk" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1 text-xs font-bold bg-emerald-600 text-white shadow transition cursor-pointer">
                                <i class="fa-solid fa-circle-play text-emerald-300"></i> <?= htmlspecialchars(__t('presensi.scan.mode_in', 'Masuk Pagi (Batas 07:15)')) ?>
                            </button>
                            <button type="button" onclick="setAttendMode('pulang')" id="btnModePulang" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1 text-xs font-bold text-slate-400 hover:text-white transition cursor-pointer">
                                <i class="fa-solid fa-house text-blue-400"></i> <?= htmlspecialchars(__t('presensi.scan.mode_out', 'Pulang Sekolah')) ?>
                            </button>
                        </div>
                    </div>

                    <span id="scanStatusIndicator" class="text-xs font-mono text-emerald-400 font-semibold flex items-center gap-1.5">
                        <span class="h-2 w-2 rounded-full bg-emerald-400 animate-ping"></span> <?= htmlspecialchars(__t('presensi.scan.status_ready', 'Siap Memindai')) ?>
                    </span>
                </div>

                <!-- Video Viewport -->
                <div class="relative overflow-hidden rounded-2xl bg-black border border-white/10 flex flex-col items-center justify-center min-h-[330px]">
                    <div id="qr-reader" class="w-full"></div>
                </div>

                <!-- Camera Selection Dropdown & Controls -->
                <div class="space-y-3 pt-1">
                    <div class="flex flex-col sm:flex-row sm:items-center gap-2 rounded-xl border border-white/5 bg-slate-950/70 p-2.5">
                        <label for="cameraSelect" class="text-xs text-slate-300 font-semibold shrink-0 flex items-center gap-1.5">
                            <i class="fa-solid fa-video text-blue-400"></i> <?= htmlspecialchars(__t('presensi.scan.camera_select_label', 'Pilih Perangkat Kamera:')) ?>
                        </label>
                        <select id="cameraSelect" onchange="onCameraChange()" class="flex-1 rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-slate-200 focus:border-blue-500 focus:outline-none">
                            <option value=""><?= htmlspecialchars(__t('presensi.scan.camera_detecting', 'Deteksi perangkat kamera...')) ?></option>
                        </select>
                    </div>

                    <div class="flex flex-wrap items-center justify-center gap-2.5">
                        <button type="button" id="btnStartScan" onclick="startScanner()" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2 text-xs sm:text-sm font-bold text-white shadow-md hover:bg-emerald-500 transition cursor-pointer">
                            <i class="fa-solid fa-play"></i> <?= htmlspecialchars(__t('presensi.scan.camera_start', 'Nyalakan Kamera')) ?>
                        </button>
                        <button type="button" id="btnFlipCamera" onclick="flipCamera()" class="inline-flex items-center gap-2 rounded-xl border border-blue-500/30 bg-blue-500/10 px-3.5 py-2 text-xs sm:text-sm font-semibold text-blue-300 hover:bg-blue-500/20 transition cursor-pointer hidden">
                            <i class="fa-solid fa-camera-rotate"></i> <?= htmlspecialchars(__t('presensi.scan.camera_flip', 'Putar (Depan/Belakang)')) ?>
                        </button>
                        <button type="button" id="btnStopScan" onclick="stopScanner()" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-slate-800 px-4 py-2 text-xs sm:text-sm font-semibold text-slate-300 hover:bg-slate-700 transition cursor-pointer hidden">
                            <i class="fa-solid fa-stop"></i> <?= htmlspecialchars(__t('presensi.scan.camera_stop', 'Hentikan Kamera')) ?>
                        </button>
                    </div>
                </div>

                <!-- Grand Toast Feedback (Terlihat Jelas dari Jarak 2 Meter) -->
                <div id="grandFeedbackCard" class="hidden rounded-2xl border p-5 shadow-2xl transition-all duration-300">
                    <div class="flex items-center gap-4">
                        <div id="grandFeedbackIcon" class="flex h-16 w-16 items-center justify-center rounded-2xl text-2xl font-bold shrink-0">
                            <i class="fa-solid fa-circle-check"></i>
                        </div>
                        <div class="flex-1 min-w-0">
                            <span id="grandFeedbackBadge" class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider mb-1">
                                <?= htmlspecialchars(__t('presensi.scan.feedback_on_time', 'HADIR TEPAT WAKTU')) ?>
                            </span>
                            <h3 id="grandFeedbackName" class="text-lg sm:text-xl font-black text-white leading-tight truncate">
                                Ahmad Fauzi
                            </h3>
                            <p id="grandFeedbackBio" class="text-xs text-slate-300 mt-0.5">
                                NISN: 0081234567 • <?= htmlspecialchars(__t('presensi.scan.class_label', 'Kelas')) ?> X MIPA 1
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <span id="grandFeedbackTime" class="text-xl sm:text-2xl font-black text-white font-mono block">
                                07:05
                            </span>
                            <span class="text-[10px] text-slate-400 font-mono">WIB</span>
                        </div>
                    </div>
                </div>

                <!-- USB / Bluetooth Barcode Laser Indicator & Manual Fallback -->
                <div class="border-t border-white/10 pt-4 space-y-2">
                    <div class="flex items-center justify-between text-xs text-slate-400">
                        <span class="flex items-center gap-1.5 font-medium">
                            <span class="text-blue-400"><i class="fa-solid fa-barcode"></i></span> <strong><?= htmlspecialchars(__t('presensi.scan.barcode_label', 'Scanner Barcode Laser USB:')) ?></strong> <?= htmlspecialchars(__t('presensi.scan.barcode_desc', 'Otomatis aktif di latar belakang (cukup tembak barcode pada kartu).')) ?>
                        </span>
                    </div>

                    <form onsubmit="handleManualSubmit(event)" class="flex gap-2 pt-1">
                        <input type="text" id="manualNisnInput" placeholder="<?= htmlspecialchars(__t('presensi.scan.manual_placeholder', 'Ketik atau tempelkan NISN siswa secara manual...'), ENT_QUOTES, 'UTF-8') ?>" class="flex-1 rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-blue-500 focus:outline-none font-mono">
                        <button type="submit" class="rounded-xl bg-blue-600 px-4 py-2 text-xs sm:text-sm font-semibold text-white hover:bg-blue-500 transition cursor-pointer">
                            <?= htmlspecialchars(__t('presensi.scan.submit', 'Kirim')) ?>
                        </button>
                    </form>
                </div>
            </div>

        </div>

        <!-- Right: Real-time Attendance Feed Today (5 Cols) -->
        <div class="lg:col-span-5 space-y-4">
            <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 shadow-2xl backdrop-blur flex flex-col h-full">
                <div class="flex items-center justify-between border-b border-white/10 pb-3 mb-4">
                    <div>
                        <h3 class="text-sm font-bold uppercase tracking-wider text-slate-200"><?= htmlspecialchars(__t('presensi.scan.today_title', 'Presensi Hari Ini')) ?></h3>
                        <p class="text-xs text-slate-400"><?= date('l, d F Y') ?></p>
                    </div>
                    <span id="todayCountBadge" class="rounded-lg bg-emerald-500/10 border border-emerald-500/30 px-2.5 py-1 text-xs font-bold text-emerald-300">
                        <?= htmlspecialchars(__tf('presensi.scan.today_count', ['count' => count($today_records)], ':count Tercatat')) ?>
                    </span>
                </div>

                <div id="todayRecordsList" class="space-y-2.5 overflow-y-auto max-h-[520px] pr-1">
                    <?php if (empty($today_records)): ?>
                        <div id="noRecordsNotice" class="py-12 text-center text-xs text-slate-500">
                            <?= htmlspecialchars(__t('presensi.scan.today_empty', 'Belum ada aktivitas presensi yang tercatat hari ini.')) ?>
                        </div>
                    <?php else: ?>
                        <?php foreach ($today_records as $rec): ?>
                            <div class="rounded-xl border border-white/5 bg-slate-950/60 p-3 hover:border-white/15 transition flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($rec['student_name']) ?></h4>
                                    <p class="text-[11px] text-slate-400">NISN: <?= htmlspecialchars($rec['nisn']) ?> • <?= htmlspecialchars(__t('presensi.scan.class_label', 'Kelas')) ?> <?= htmlspecialchars($rec['class_name'] ?: __t('presensi.scan.class_regular', 'Reguler')) ?></p>
                                    <p class="text-[10px] text-slate-500 italic mt-0.5"><?= htmlspecialchars($rec['notes'] ?: __t('presensi.scan.note_present', 'Hadir')) ?></p>
                                </div>
                                <div class="text-right">
                                    <span class="rounded-md border px-2 py-0.5 text-[10px] font-bold border-emerald-500/30 bg-emerald-500/10 text-emerald-300">
                                        <?= htmlspecialchars(__t('presensi.scan.badge_present', 'HADIR')) ?>
                                    </span>
                                    <p class="text-[10px] text-slate-400 font-mono mt-1">
                                        <?= date('H:i', strtotime($rec['updated_at'])) ?> WIB
                                    </p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    </div>

</div>

<!-- CSRF Token Hidden Holder -->
<input type="hidden" id="csrfToken" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

<script src="../offline-storage.js"></script>
<script>
const OFFLINE_ATTENDANCE_USER_ID = <?= $user_id ?>;
let attendanceDbAvailable = <?= $database_available ? 'true' : 'false' ?>;
let html5QrCode = null;
let isProcessing = false;
let isSyncingOfflineAttendance = false;
let isCheckingAttendanceDb = false;
let attendanceDbHealthTimer = null;
let currentCameraMode = "environment"; // default kamera belakang HP
let currentAttendMode = "masuk"; // default masuk
let selectedCameraId = null;

// Deteksi daftar kamera saat halaman dimuat
document.addEventListener("DOMContentLoaded", () => {
    initCameraDevices();
    refreshOfflineAttendanceQueue();
    syncOfflineAttendance();
});
window.addEventListener('online', () => {
    if (attendanceDbAvailable) syncOfflineAttendance();
    else checkAttendanceDatabase();
});

function setAttendanceDatabaseUnavailable() {
    attendanceDbAvailable = false;
    document.getElementById('attendanceDatabaseNotice').classList.remove('hidden');
    const panel = document.getElementById('attendanceScannerPanel');
    panel.classList.add('opacity-60', 'pointer-events-none');
    panel.querySelectorAll('button, input, select, textarea').forEach((control) => {
        control.disabled = true;
    });
    document.getElementById('scanStatusIndicator').innerText = <?= json_encode(__t('presensi.scan.js_db_unavailable', 'Database tidak tersedia')) ?>;
    if (html5QrCode && html5QrCode.isScanning) {
        html5QrCode.stop().catch((error) => console.warn('Kamera gagal dihentikan:', error));
    }
    refreshOfflineAttendanceQueue();
}

async function checkAttendanceDatabase(force = false) {
    if (!navigator.onLine || (!force && attendanceDbAvailable) || isCheckingAttendanceDb) return;
    isCheckingAttendanceDb = true;
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), 8000);
    try {
        const response = await fetch('scan_qr.php?action=db_health', {
            cache: 'no-store',
            signal: controller.signal
        });
        const data = await response.json();
        if (response.ok && data.db_available === true) {
            if (!attendanceDbAvailable) {
                clearInterval(attendanceDbHealthTimer);
                attendanceDbHealthTimer = null;
                window.location.reload();
            }
        } else if (data.db_offline === true) {
            setAttendanceDatabaseUnavailable();
        }
    } catch (error) {
        console.warn('Status database presensi belum dapat diperiksa:', error);
    } finally {
        clearTimeout(timeoutId);
        isCheckingAttendanceDb = false;
    }
}

if (!attendanceDbAvailable) setAttendanceDatabaseUnavailable();
attendanceDbHealthTimer = setInterval(() => checkAttendanceDatabase(true), 30000);

function initCameraDevices() {
    const select = document.getElementById('cameraSelect');
    if (!select) return;

    if (typeof Html5Qrcode !== "undefined" && Html5Qrcode.getCameras) {
        Html5Qrcode.getCameras().then(devices => {
            select.innerHTML = '';
            if (devices && devices.length > 0) {
                devices.forEach((device, index) => {
                    const opt = document.createElement('option');
                    opt.value = device.id;
                    opt.text = device.label ? `${device.label}` : <?= json_encode(__t('presensi.scan.js_camera_number', 'Kamera :number')) ?>.replace(':number', index + 1);
                    select.appendChild(opt);
                });
                if (!selectedCameraId) {
                    selectedCameraId = devices[0].id;
                } else {
                    select.value = selectedCameraId;
                }
            } else {
                select.innerHTML = '<option value="">' + <?= json_encode(__t('presensi.scan.js_no_camera', 'Tidak ada kamera terdeteksi')) ?> + '</option>';
            }
        }).catch(err => {
            select.innerHTML = '<option value="">' + <?= json_encode(__t('presensi.scan.js_camera_hint', '(Klik Nyalakan Kamera untuk deteksi nama perangkat)')) ?> + '</option>';
        });
    }
}

function onCameraChange() {
    const select = document.getElementById('cameraSelect');
    selectedCameraId = select.value;
    if (html5QrCode && html5QrCode.isScanning) {
        html5QrCode.stop().then(() => {
            startScanner();
        });
    }
}

function setAttendMode(mode) {
    currentAttendMode = mode;
    const btnMasuk = document.getElementById('btnModeMasuk');
    const btnPulang = document.getElementById('btnModePulang');
    if (mode === 'masuk') {
        btnMasuk.className = "rounded-lg px-3 py-1 text-xs font-bold bg-emerald-600 text-white shadow transition cursor-pointer";
        btnPulang.className = "rounded-lg px-3 py-1 text-xs font-bold text-slate-400 hover:text-white transition cursor-pointer";
    } else {
        btnPulang.className = "rounded-lg px-3 py-1 text-xs font-bold bg-blue-600 text-white shadow transition cursor-pointer";
        btnMasuk.className = "rounded-lg px-3 py-1 text-xs font-bold text-slate-400 hover:text-white transition cursor-pointer";
    }
}

// Audio Chime Synthesizer via Web Audio API (No external sound file needed)
function playBeep(success = true) {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);

        if (success) {
            osc.frequency.setValueAtTime(587.33, audioCtx.currentTime); // D5
            osc.frequency.setValueAtTime(880, audioCtx.currentTime + 0.1); // A5
            gain.gain.setValueAtTime(0.3, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.35);
            osc.start(audioCtx.currentTime);
            osc.stop(audioCtx.currentTime + 0.35);
        } else {
            osc.frequency.setValueAtTime(220, audioCtx.currentTime); // Low A3
            gain.gain.setValueAtTime(0.3, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.3);
            osc.start(audioCtx.currentTime);
            osc.stop(audioCtx.currentTime + 0.3);
        }
    } catch (e) {}
}

function startScanner() {
    if (!attendanceDbAvailable) return;
    if (!html5QrCode) {
        html5QrCode = new Html5Qrcode("qr-reader");
    }

    const config = { fps: 15, qrbox: { width: 250, height: 250 } };
    const select = document.getElementById('cameraSelect');
    if (select && select.value) {
        selectedCameraId = select.value;
    }

    // Gunakan deviceId spesifik jika sudah dipilih, atau facingMode sebagai cadangan
    const cameraTarget = selectedCameraId ? selectedCameraId : { facingMode: currentCameraMode };

    html5QrCode.start(
        cameraTarget,
        config,
        onScanSuccess
    ).then(() => {
        document.getElementById('btnStartScan').classList.add('hidden');
        document.getElementById('btnStopScan').classList.remove('hidden');
        document.getElementById('btnFlipCamera').classList.remove('hidden');
        document.getElementById('scanStatusIndicator').innerHTML = '<span class="h-2 w-2 rounded-full bg-emerald-400 animate-ping"></span> ' + <?= json_encode(__t('presensi.scan.js_camera_active', 'Kamera Aktif')) ?>;

        // Segarkan nama perangkat di dropdown setelah izin kamera diberikan browser
        initCameraDevices();
    }).catch(err => {
        alert(<?= json_encode(__t('presensi.scan.js_camera_error', 'Tidak dapat menyalakan kamera: :error. Silakan gunakan input manual atau scanner USB laser.')) ?>.replace(':error', err));
    });
}

function flipCamera() {
    const select = document.getElementById('cameraSelect');
    if (select && select.options.length > 1) {
        let nextIndex = (select.selectedIndex + 1) % select.options.length;
        select.selectedIndex = nextIndex;
        onCameraChange();
    } else {
        currentCameraMode = (currentCameraMode === "environment") ? "user" : "environment";
        selectedCameraId = null;
        if (html5QrCode && html5QrCode.isScanning) {
            html5QrCode.stop().then(() => {
                startScanner();
            });
        }
    }
}

function stopScanner() {
    if (html5QrCode) {
        html5QrCode.stop().then(() => {
            document.getElementById('btnStartScan').classList.remove('hidden');
            document.getElementById('btnStopScan').classList.add('hidden');
            document.getElementById('btnFlipCamera').classList.add('hidden');
            document.getElementById('scanStatusIndicator').innerText = <?= json_encode(__t('presensi.scan.js_camera_stopped', 'Kamera Dimatikan')) ?>;
        });
    }
}

function onScanSuccess(decodedText) {
    if (isProcessing) return;
    isProcessing = true;

    processAttendance(decodedText);

    // Debounce scan berikutnya selama 2.5 detik
    setTimeout(() => {
        isProcessing = false;
    }, 2500);
}

function handleManualSubmit(e) {
    e.preventDefault();
    const val = document.getElementById('manualNisnInput').value.trim();
    if (val) {
        processAttendance(val);
        document.getElementById('manualNisnInput').value = '';
    }
}

function createAttendanceRequestId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
        return window.crypto.randomUUID();
    }
    if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') {
        throw new Error(<?= json_encode(__t('presensi.scan.js_no_secure_id', 'Browser tidak menyediakan generator ID yang aman.')) ?>);
    }
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function showAttendanceResult(data, qrCode) {
    const card = document.getElementById('grandFeedbackCard');
    const icon = document.getElementById('grandFeedbackIcon');
    const badge = document.getElementById('grandFeedbackBadge');
    const name = document.getElementById('grandFeedbackName');
    const bio = document.getElementById('grandFeedbackBio');
    const time = document.getElementById('grandFeedbackTime');

    card.classList.remove('hidden');

    if (data.success) {
        playBeep(true);
        if (data.is_late) {
            card.className = "rounded-2xl border border-amber-500/40 bg-gradient-to-r from-amber-950/80 to-slate-900 p-5 shadow-2xl transition duration-300";
            icon.className = "flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-300 text-2xl shrink-0";
            icon.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i>';
            badge.className = "inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider mb-1 bg-amber-500/20 border border-amber-500/40 text-amber-300";
            badge.innerText = <?= json_encode(__t('presensi.scan.feedback_late', 'TERLAMBAT MASUK')) ?>;
        } else if (data.mode === 'pulang') {
            card.className = "rounded-2xl border border-blue-500/40 bg-gradient-to-r from-blue-950/80 to-slate-900 p-5 shadow-2xl transition duration-300";
            icon.className = "flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-500/20 text-blue-300 text-2xl shrink-0";
            icon.innerHTML = '<i class="fa-solid fa-house"></i>';
            badge.className = "inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider mb-1 bg-blue-500/20 border border-blue-500/40 text-blue-300";
            badge.innerText = <?= json_encode(__t('presensi.scan.feedback_out', 'PULANG SEKOLAH')) ?>;
        } else {
            card.className = "rounded-2xl border border-emerald-500/40 bg-gradient-to-r from-emerald-950/80 to-slate-900 p-5 shadow-2xl transition duration-300";
            icon.className = "flex h-16 w-16 items-center justify-center rounded-2xl bg-emerald-500/20 text-emerald-300 text-2xl shrink-0";
            icon.innerHTML = '<i class="fa-solid fa-circle-check"></i>';
            badge.className = "inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider mb-1 bg-emerald-500/20 border border-emerald-500/40 text-emerald-300";
            badge.innerText = <?= json_encode(__t('presensi.scan.feedback_on_time', 'HADIR TEPAT WAKTU')) ?>;
        }

        name.innerText = data.student_name;
        const waNotes = {
            terkirim: '\n' + <?= json_encode(__t('presensi.scan.js_wa_sent', 'Notifikasi WA orang tua: terkirim')) ?>,
            belum_dikonfigurasi: '\n' + <?= json_encode(__t('presensi.scan.js_wa_not_configured', 'Notifikasi WA orang tua: belum dikonfigurasi (cek Panel Log WA)')) ?>,
            gagal: '\n' + <?= json_encode(__t('presensi.scan.js_wa_failed', 'Notifikasi WA orang tua: gagal terkirim')) ?>,
            tidak_ada_nomor: '\n' + <?= json_encode(__t('presensi.scan.js_wa_no_number', 'Notifikasi WA orang tua: nomor tidak tersedia')) ?>
        };
        const classLabel = <?= json_encode(__t('presensi.scan.class_label', 'Kelas')) ?>;
        bio.innerText = `NISN: ${data.nisn} • ${classLabel} ${data.class_name}` + (waNotes[data.wa_status] || '');
        time.innerText = data.time;
        prependTodayRecord(data);
    } else {
        playBeep(false);
        card.className = "rounded-2xl border border-rose-500/40 bg-gradient-to-r from-rose-950/80 to-slate-900 p-5 shadow-2xl transition duration-300";
        icon.className = "flex h-16 w-16 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-300 text-2xl shrink-0";
        icon.innerHTML = '<i class="fa-solid fa-circle-xmark"></i>';
        badge.className = "inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider mb-1 bg-rose-500/20 border border-rose-500/40 text-rose-300";
        badge.innerText = <?= json_encode(__t('presensi.scan.feedback_failed', 'PEMINDAIAN GAGAL')) ?>;
        name.innerText = <?= json_encode(__t('presensi.scan.js_unverified', 'Pemindaian tidak dapat diverifikasi')) ?>;
        bio.innerText = data.message || (<?= json_encode(__t('presensi.scan.js_code_prefix', 'Kode: ')) ?> + qrCode);
        time.innerText = "--:--";
    }
}

function showPendingAttendance(qrCode) {
    const card = document.getElementById('grandFeedbackCard');
    card.className = "rounded-2xl border border-amber-500/40 bg-gradient-to-r from-amber-950/80 to-slate-900 p-5 shadow-2xl transition duration-300";
    card.classList.remove('hidden');
    document.getElementById('grandFeedbackIcon').className = "flex h-16 w-16 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-300 text-2xl shrink-0";
    document.getElementById('grandFeedbackIcon').innerHTML = '<i class="fa-solid fa-clock"></i>';
    document.getElementById('grandFeedbackBadge').className = "inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider mb-1 bg-amber-500/20 border border-amber-500/40 text-amber-300";
    document.getElementById('grandFeedbackBadge').innerText = <?= json_encode(__t('presensi.scan.js_pending_badge', 'MENUNGGU VERIFIKASI SERVER')) ?>;
    document.getElementById('grandFeedbackName').innerText = <?= json_encode(__t('presensi.scan.js_pending_name', 'Scan belum tercatat')) ?>;
    document.getElementById('grandFeedbackBio').innerText = <?= json_encode(__t('presensi.scan.js_pending_bio', 'Kode :code tersimpan lokal; waktu/status ditentukan server setelah sinkronisasi.')) ?>.replace(':code', qrCode);
    document.getElementById('grandFeedbackTime').innerText = <?= json_encode(__t('presensi.scan.js_pending_time', 'TUNDA')) ?>;
    playBeep(false);
}

async function refreshOfflineAttendanceQueue() {
    const notice = document.getElementById('attendanceQueueNotice');
    const message = document.getElementById('attendanceQueueMessage');
    const syncButton = document.getElementById('syncAttendanceQueueButton');
    const retryButton = document.getElementById('retryFailedAttendanceButton');
    const clearButton = document.getElementById('clearFailedAttendanceButton');

    try {
        const records = await window.OfflineAttendanceQueue.list(OFFLINE_ATTENDANCE_USER_ID);
        const pending = records.filter((record) => record.status === 'pending').length;
        const failedRecords = records.filter((record) => record.status === 'failed');
        const failed = failedRecords.length;
        notice.classList.toggle('hidden', records.length === 0);
        const failedDetail = failed ? '; ' + failed + ' ' + <?= json_encode(__t('presensi.scan.js_scans_failed', 'scan gagal')) ?> + ' (' + (failedRecords[0].error || <?= json_encode(__t('presensi.scan.js_retry_or_delete', 'perlu dicoba ulang atau dihapus')) ?>) + ')' : '';
        message.innerText = pending + ' ' + <?= json_encode(__t('presensi.scan.js_queue_pending', 'scan menunggu validasi server')) ?> + failedDetail + <?= json_encode(__t('presensi.scan.js_queue_note', '. Scan antrean belum dianggap tercatat; waktu pencatatan menggunakan waktu server saat sinkronisasi.')) ?>;
        syncButton.disabled = !navigator.onLine || !attendanceDbAvailable || pending === 0 || isSyncingOfflineAttendance;
        retryButton.classList.toggle('hidden', failed === 0);
        retryButton.disabled = !attendanceDbAvailable;
        clearButton.classList.toggle('hidden', failed === 0);
    } catch (error) {
        notice.classList.remove('hidden');
        message.innerText = <?= json_encode(__t('presensi.scan.js_queue_read_error', 'Antrean presensi lokal tidak dapat dibaca: :error')) ?>.replace(':error', error.message);
        syncButton.disabled = true;
        retryButton.classList.add('hidden');
        clearButton.classList.add('hidden');
    }
}

async function queueOfflineAttendance(record) {
    record.queuedOffline = true;
    await window.OfflineAttendanceQueue.save(record);
    showPendingAttendance(record.qrCode);
    await refreshOfflineAttendanceQueue();
}

async function sendAttendance(record) {
    const body = new URLSearchParams({
        action: 'scan_attend',
        qr_code: record.qrCode,
        attend_mode: record.mode,
        request_id: record.requestId,
        csrf_token: document.getElementById('csrfToken').value
    });
    if (record.queuedOffline) body.set('client_scanned_at', record.queuedAt);
    const response = await fetch('scan_qr.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body
    });
    let data;
    try {
        data = await response.json();
    } catch (error) {
        data = {
            success: false,
            message: response.status >= 500
                ? <?= json_encode(__t('presensi.scan.js_server_busy', 'Server sementara gagal memproses scan.')) ?>
                : <?= json_encode(__t('presensi.scan.js_server_unreadable', 'Server mengirim respons yang tidak dapat dibaca.')) ?>
        };
    }
    if (!data || typeof data !== 'object' || Array.isArray(data)) {
        data = { success: false, message: <?= json_encode(__t('presensi.scan.js_server_invalid', 'Server mengirim respons yang tidak valid.')) ?> };
    }
    return { response, data };
}

async function processAttendance(qrCode) {
    if (!attendanceDbAvailable) {
        showAttendanceResult({ success: false, message: <?= json_encode(__t('presensi.scan.js_db_scan_not_queued', 'Database sekolah tidak tersedia. Scan tidak masuk antrean dan tidak tercatat.')) ?> }, String(qrCode).slice(0, 60));
        return;
    }
    if (typeof qrCode !== 'string' || qrCode.length === 0 || qrCode.length > 255) {
        showAttendanceResult({ success: false, message: <?= json_encode(__t('presensi.scan.js_code_invalid', 'Kode QR atau Barcode tidak valid (maksimal 255 karakter).')) ?> }, String(qrCode).slice(0, 60));
        return;
    }
    const record = {
        requestId: createAttendanceRequestId(),
        userId: OFFLINE_ATTENDANCE_USER_ID,
        qrCode,
        mode: currentAttendMode,
        queuedAt: new Date().toISOString(),
        status: 'pending'
    };

    if (!navigator.onLine) {
        try {
            await queueOfflineAttendance(record);
        } catch (error) {
            showAttendanceResult({ success: false, message: <?= json_encode(__t('presensi.scan.js_local_save_error', 'Scan tidak tersimpan lokal: :error')) ?>.replace(':error', error.message) }, qrCode);
        }
        return;
    }

    let result;
    try {
        result = await sendAttendance(record);
    } catch (error) {
        if (error instanceof TypeError || !navigator.onLine) {
            try {
                await queueOfflineAttendance(record);
            } catch (queueError) {
                showAttendanceResult({ success: false, message: <?= json_encode(__t('presensi.scan.js_connection_lost', 'Koneksi putus dan scan tidak tersimpan lokal: :error')) ?>.replace(':error', queueError.message) }, qrCode);
            }
            return;
        }
        showAttendanceResult({ success: false, message: <?= json_encode(__t('presensi.scan.js_scan_failed', 'Pemindaian gagal: :error')) ?>.replace(':error', error.message) }, qrCode);
        return;
    }

    const { response, data } = result;
    if (data.db_offline === true) {
        setAttendanceDatabaseUnavailable();
        showAttendanceResult({ success: false, message: data.message || <?= json_encode(__t('presensi.scan.js_db_scan_not_recorded', 'Database sekolah tidak tersedia. Scan tidak tercatat.')) ?> }, qrCode);
        return;
    }
    if (!response.ok) {
        if (response.status >= 500) {
            await checkAttendanceDatabase(true);
            showAttendanceResult({
                success: false,
                message: attendanceDbAvailable
                    ? (data.message || <?= json_encode(__t('presensi.scan.js_server_process_failed', 'Server gagal memproses scan. Scan tidak masuk antrean.')) ?>)
                    : <?= json_encode(__t('presensi.scan.js_db_scan_not_queued', 'Database sekolah tidak tersedia. Scan tidak masuk antrean dan tidak tercatat.')) ?>
            }, qrCode);
            return;
        }
        showAttendanceResult({ success: false, message: data.message || <?= json_encode(__t('presensi.scan.js_server_rejected', 'Server menolak pemindaian.')) ?> }, qrCode);
        return;
    }
    showAttendanceResult(data, qrCode);
}

async function syncOfflineAttendance() {
    if (!navigator.onLine || !attendanceDbAvailable || isSyncingOfflineAttendance) return;
    isSyncingOfflineAttendance = true;
    await refreshOfflineAttendanceQueue();
    try {
        const records = await window.OfflineAttendanceQueue.list(OFFLINE_ATTENDANCE_USER_ID);
        for (const record of records.filter((item) => item.status === 'pending')) {
            try {
                const { response, data } = await sendAttendance(record);
                if (data.db_offline === true) {
                    setAttendanceDatabaseUnavailable();
                    break;
                }
                if (response.status >= 500) {
                    await checkAttendanceDatabase(true);
                    break;
                }
                if (!response.ok || !data.success) {
                    record.status = 'failed';
                    record.error = data.message || <?= json_encode(__t('presensi.scan.js_server_rejected_status', 'Server menolak pemindaian (:status).')) ?>.replace(':status', response.status);
                    await window.OfflineAttendanceQueue.save(record);
                    continue;
                }
                await window.OfflineAttendanceQueue.remove(record.requestId);
                showAttendanceResult(data, record.qrCode);
            } catch (error) {
                if (!(error instanceof TypeError) && navigator.onLine) {
                    record.status = 'failed';
                    record.error = error.message;
                    await window.OfflineAttendanceQueue.save(record);
                    continue;
                }
                break;
            }
        }
    } catch (error) {
        console.error('Sinkronisasi antrean presensi gagal:', error);
    } finally {
        isSyncingOfflineAttendance = false;
        await refreshOfflineAttendanceQueue();
    }
}

async function clearFailedAttendanceScans() {
    if (!confirm(<?= json_encode(__t('presensi.scan.js_confirm_clear', 'Hapus antrean scan gagal? Data yang dihapus tidak dapat dipulihkan.')) ?>)) return;
    try {
        const records = await window.OfflineAttendanceQueue.list(OFFLINE_ATTENDANCE_USER_ID);
        for (const record of records.filter((item) => item.status === 'failed')) {
            await window.OfflineAttendanceQueue.remove(record.requestId);
        }
        await refreshOfflineAttendanceQueue();
    } catch (error) {
        console.error('Antrean scan gagal tidak dapat dibersihkan:', error);
        alert(<?= json_encode(__t('presensi.scan.js_clear_error', 'Antrean gagal dibersihkan: :error')) ?>.replace(':error', error.message));
    }
}

async function retryFailedAttendanceScans() {
    if (!attendanceDbAvailable) return;
    try {
        const records = await window.OfflineAttendanceQueue.list(OFFLINE_ATTENDANCE_USER_ID);
        for (const record of records.filter((item) => item.status === 'failed')) {
            record.status = 'pending';
            delete record.error;
            await window.OfflineAttendanceQueue.save(record);
        }
        await refreshOfflineAttendanceQueue();
        await syncOfflineAttendance();
    } catch (error) {
        console.error('Scan gagal tidak dapat dimasukkan ulang:', error);
        alert(<?= json_encode(__t('presensi.scan.js_retry_error', 'Scan gagal tidak dapat dicoba ulang: :error')) ?>.replace(':error', error.message));
    }
}

function escapeScanHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function prependTodayRecord(student) {
    const list = document.getElementById('todayRecordsList');
    const notice = document.getElementById('noRecordsNotice');
    if (notice) notice.remove();

    const row = document.createElement('div');
    const badgeColor = student.is_late 
        ? "border-amber-500/30 bg-amber-500/10 text-amber-300"
        : (student.mode === 'pulang' ? "border-blue-500/30 bg-blue-500/10 text-blue-300" : "border-emerald-500/30 bg-emerald-500/10 text-emerald-300");

    row.className = "rounded-xl border border-emerald-500/30 bg-emerald-950/20 p-3 flex items-center justify-between transition animate-pulse";
    const classLabel = <?= json_encode(__t('presensi.scan.class_label', 'Kelas')) ?>;
    const presentBadge = <?= json_encode(__t('presensi.scan.badge_present', 'HADIR')) ?>;
    row.innerHTML = `
        <div>
            <h4 class="text-sm font-bold text-white">${escapeScanHtml(student.student_name)}</h4>
            <p class="text-[11px] text-slate-400">NISN: ${escapeScanHtml(student.nisn)} • ${classLabel} ${escapeScanHtml(student.class_name)}</p>
            <p class="text-[10px] text-slate-400 italic mt-0.5">${escapeScanHtml(student.message)}</p>
        </div>
        <div class="text-right">
            <span class="rounded-md border px-2 py-0.5 text-[10px] font-bold ${badgeColor}">
                ${presentBadge}
            </span>
            <p class="text-[10px] text-slate-300 font-mono mt-1">
                ${escapeScanHtml(student.time)} WIB
            </p>
        </div>
    `;

    list.prepend(row);
    setTimeout(() => {
        row.classList.remove('animate-pulse');
    }, 1500);
}

// -------------------------------------------------------------
// Global USB / Bluetooth Barcode Laser Scanner Auto-Listener
// -------------------------------------------------------------
let barcodeBuffer = '';
let lastKeyTime = Date.now();

window.addEventListener('keydown', function(e) {
    // Jangan tangkap jika user sedang mengetik di input manual biasa
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;

    const currentTime = Date.now();
    if (currentTime - lastKeyTime > 150) {
        barcodeBuffer = '';
    }
    lastKeyTime = currentTime;

    if (e.key === 'Enter') {
        if (barcodeBuffer.length >= 3) {
            processAttendance(barcodeBuffer.trim());
            barcodeBuffer = '';
        }
    } else if (e.key.length === 1) {
        barcodeBuffer += e.key;
    }
});
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
