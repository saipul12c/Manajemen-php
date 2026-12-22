<?php
/**
 * Helper Modul Kelas Live / Video Conference.
 *
 * Menyediakan migrasi skema idempoten, matriks hak akses, siklus status sesi,
 * integrasi kalender/jurnal/presensi, serta notifikasi peserta.
 */

if (!function_exists('initLiveClassTables')) {
    /**
     * Migrasi idempoten kolom & tabel pendukung modul Kelas Live.
     */
    function initLiveClassTables(PDO $pdo): void {
        static $initialized = false;
        if ($initialized || $pdo instanceof OfflinePDO) {
            return;
        }
        $lockFile = __DIR__ . '/.live_class_migrated';
        if (file_exists($lockFile)) {
            $initialized = true;
            return;
        }

        $statements = [
            // --- Kolom baru live_classes ---
            "ALTER TABLE `live_classes` ADD COLUMN `subject_id` INT DEFAULT NULL AFTER `subject`",
            "ALTER TABLE `live_classes` ADD COLUMN `timetable_id` INT DEFAULT NULL AFTER `subject_id`",
            "ALTER TABLE `live_classes` ADD COLUMN `zoom_meeting_id` VARCHAR(50) DEFAULT NULL AFTER `meeting_url`",
            "ALTER TABLE `live_classes` ADD COLUMN `host_url` VARCHAR(255) DEFAULT NULL AFTER `zoom_meeting_id`",
            "ALTER TABLE `live_classes` ADD COLUMN `meeting_password` VARCHAR(100) DEFAULT NULL AFTER `host_url`",
            "ALTER TABLE `live_classes` ADD COLUMN `started_at` DATETIME DEFAULT NULL AFTER `status`",
            "ALTER TABLE `live_classes` ADD COLUMN `ended_at` DATETIME DEFAULT NULL AFTER `started_at`",
            "ALTER TABLE `live_classes` ADD COLUMN `recording_url` VARCHAR(255) DEFAULT NULL AFTER `ended_at`",
            "ALTER TABLE `live_classes` ADD COLUMN `minutes_notes` TEXT DEFAULT NULL AFTER `recording_url`",
            "ALTER TABLE `live_classes` ADD COLUMN `calendar_event_id` INT DEFAULT NULL AFTER `minutes_notes`",
            "ALTER TABLE `live_classes` ADD COLUMN `journal_id` INT DEFAULT NULL AFTER `calendar_event_id`",
            "ALTER TABLE `live_classes` ADD COLUMN `academic_year` VARCHAR(20) DEFAULT NULL AFTER `journal_id`",
            "ALTER TABLE `live_classes` ADD COLUMN `semester` VARCHAR(20) DEFAULT NULL AFTER `academic_year`",
            "ALTER TABLE `live_classes` ADD COLUMN `allow_self_attendance` TINYINT(1) NOT NULL DEFAULT 1 AFTER `semester`",
            "ALTER TABLE `live_classes` ADD COLUMN `sync_to_presence` TINYINT(1) NOT NULL DEFAULT 0 AFTER `allow_self_attendance`",
            "ALTER TABLE `live_classes` ADD COLUMN `reminder_sent_at` DATETIME DEFAULT NULL AFTER `sync_to_presence`",
            "ALTER TABLE `live_classes` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`",
            "ALTER TABLE `live_classes` ADD INDEX `idx_lc_schedule` (`scheduled_at`)",
            "ALTER TABLE `live_classes` ADD INDEX `idx_lc_class` (`class_id`)",
            "ALTER TABLE `live_classes` ADD INDEX `idx_lc_teacher` (`teacher_id`)",
            "ALTER TABLE `live_classes` ADD INDEX `idx_lc_status` (`status`)",

            // --- Kolom baru presensi live ---
            "ALTER TABLE `live_class_attendance` ADD COLUMN `status` ENUM('hadir', 'izin', 'sakit', 'alpa') NOT NULL DEFAULT 'hadir' AFTER `user_id`",
            "ALTER TABLE `live_class_attendance` ADD COLUMN `left_at` TIMESTAMP NULL DEFAULT NULL AFTER `joined_at`",
            "ALTER TABLE `live_class_attendance` ADD COLUMN `minutes_attended` INT NOT NULL DEFAULT 0 AFTER `left_at`",
            "ALTER TABLE `live_class_attendance` ADD COLUMN `ip_address` VARCHAR(45) DEFAULT NULL AFTER `minutes_attended`",
            "ALTER TABLE `live_class_attendance` ADD COLUMN `device` VARCHAR(255) DEFAULT NULL AFTER `ip_address`",
            "ALTER TABLE `live_class_attendance` ADD COLUMN `notes` VARCHAR(255) DEFAULT NULL AFTER `device`",
            "ALTER TABLE `live_class_attendance` ADD COLUMN `marked_by` INT DEFAULT NULL AFTER `notes`",
            "ALTER TABLE `live_class_attendance` ADD INDEX `idx_lca_user` (`user_id`)",

            // --- Sumber daya / lampiran sesi ---
            "CREATE TABLE IF NOT EXISTS `live_class_resources` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `live_class_id` INT NOT NULL,
                `resource_type` ENUM('materi', 'tugas', 'ujian', 'tautan') NOT NULL DEFAULT 'tautan',
                `resource_id` INT DEFAULT NULL,
                `title` VARCHAR(200) NOT NULL,
                `url` VARCHAR(255) DEFAULT NULL,
                `created_by` INT DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_lcr_class` (`live_class_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            // --- Umpan balik / refleksi siswa ---
            "CREATE TABLE IF NOT EXISTS `live_class_feedback` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `live_class_id` INT NOT NULL,
                `student_id` INT NOT NULL,
                `rating` TINYINT NOT NULL DEFAULT 5,
                `feedback` TEXT DEFAULT NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_lcf_student` (`live_class_id`, `student_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];

        foreach ($statements as $stmt) {
            try {
                $pdo->exec($stmt);
            } catch (PDOException $e_stmt) {
                // Kolom/index/tabel sudah ada atau engine tidak mendukung.
            }
        }

        // Tandai selesai hanya bila kolom kunci benar-benar tersedia.
        try {
            $column_ready = (bool)$pdo->query("SHOW COLUMNS FROM `live_classes` LIKE 'started_at'")->fetch();
        } catch (Throwable $e_check) {
            $column_ready = false;
        }
        if ($column_ready) {
            @file_put_contents($lockFile, date('c'));
            $initialized = true;
        }
    }
}

if (!function_exists('normalizeLiveClassMeetingUrl')) {
    /**
     * Validasi URL meeting: hanya http/https absolut. Mengembalikan null bila tidak sah.
     */
    function normalizeLiveClassMeetingUrl(?string $url): ?string {
        $url = trim((string)$url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = (string)parse_url($url, PHP_URL_HOST);
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        return $url;
    }
}

if (!function_exists('getLiveClassStatusLabel')) {
    function getLiveClassStatusLabel(?string $status): string {
        return match ($status) {
            'live'      => 'Berlangsung',
            'ended'     => 'Selesai',
            default     => 'Dijadwalkan',
        };
    }
}

if (!function_exists('getLiveClassStatusBadge')) {
    function getLiveClassStatusBadge(?string $status): string {
        return match ($status) {
            'live'  => 'bg-rose-500/15 text-rose-300 border-rose-500/30',
            'ended' => 'bg-slate-800 text-slate-400 border-slate-700',
            default => 'bg-amber-500/15 text-amber-300 border-amber-500/30',
        };
    }
}

if (!function_exists('getLiveClassAttendanceLabel')) {
    function getLiveClassAttendanceLabel(?string $status): string {
        return match ($status) {
            'izin'  => 'Izin',
            'sakit' => 'Sakit',
            'alpa'  => 'Alpa',
            default => 'Hadir',
        };
    }
}

if (!function_exists('getLiveClassAttendanceBadge')) {
    function getLiveClassAttendanceBadge(?string $status): string {
        return match ($status) {
            'izin'  => 'bg-blue-500/15 text-blue-300 border-blue-500/30',
            'sakit' => 'bg-amber-500/15 text-amber-300 border-amber-500/30',
            'alpa'  => 'bg-rose-500/15 text-rose-300 border-rose-500/30',
            default => 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
        };
    }
}

if (!function_exists('getLiveClassEndTimestamp')) {
    function getLiveClassEndTimestamp(array $liveClass): int {
        $start = strtotime((string)($liveClass['scheduled_at'] ?? ''));
        if ($start === false) {
            return time();
        }
        return $start + max(15, (int)($liveClass['duration_minutes'] ?? 60)) * 60;
    }
}

if (!function_exists('isLiveClassJoinable')) {
    /**
     * Sesi bisa digabung saat berstatus live, atau dalam jendela 15 menit
     * sebelum jadwal hingga durasi berakhir.
     */
    function isLiveClassJoinable(array $liveClass): bool {
        $status = (string)($liveClass['status'] ?? 'scheduled');
        if ($status === 'ended') {
            return false;
        }
        $start = strtotime((string)($liveClass['scheduled_at'] ?? ''));
        if ($start === false) {
            return $status === 'live';
        }
        $now = time();
        $end = getLiveClassEndTimestamp($liveClass);
        return $status === 'live' || ($now >= $start - 900 && $now <= $end);
    }
}

if (!function_exists('calculateLiveClassMinutes')) {
    function calculateLiveClassMinutes(?string $joinedAt, ?string $leftAt = null): int {
        if (empty($joinedAt)) {
            return 0;
        }
        $start = strtotime($joinedAt);
        $end = !empty($leftAt) ? strtotime($leftAt) : time();
        if ($start === false || $end === false || $end <= $start) {
            return 0;
        }
        return max(0, (int)round(($end - $start) / 60));
    }
}

if (!function_exists('getLiveClassViewerContext')) {
    /**
     * @return array{role:string,user_id:int,class_ids:int[],student_ids:int[],can_manage:bool,can_join:bool}
     */
    function getLiveClassViewerContext(PDO $pdo, string $role, int $userId): array {
        $ctx = [
            'role' => $role,
            'user_id' => $userId,
            'class_ids' => [],
            'student_ids' => [],
            'can_manage' => in_array($role, ['administrator', 'staf', 'guru'], true),
            'can_join' => in_array($role, ['siswa', 'guru', 'administrator', 'staf'], true),
        ];

        try {
            if ($role === 'siswa') {
                $stmt = $pdo->prepare("SELECT class_id FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $classId = $stmt->fetchColumn();
                if (!empty($classId)) {
                    $ctx['class_ids'] = [(int)$classId];
                }
                $ctx['student_ids'] = [$userId];
            } elseif ($role === 'orang_tua') {
                $stmt = $pdo->prepare("SELECT u.id, u.class_id FROM parent_students ps JOIN users u ON ps.student_id = u.id WHERE ps.parent_id = ?");
                $stmt->execute([$userId]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $ctx['student_ids'][] = (int)$row['id'];
                    if (!empty($row['class_id'])) {
                        $ctx['class_ids'][] = (int)$row['class_id'];
                    }
                }
                $ctx['class_ids'] = array_values(array_unique($ctx['class_ids']));
                $ctx['can_join'] = false;
            }
        } catch (Throwable $e_ctx) {
            // Biarkan konteks minimal; halaman tetap bisa menampilkan sesi umum.
        }

        return $ctx;
    }
}

if (!function_exists('getLiveClassScopeSql')) {
    /**
     * Potongan WHERE untuk membatasi daftar sesuai peran.
     * @return array{0:string,1:array}
     */
    function getLiveClassScopeSql(array $ctx, string $alias = 'lc'): array {
        if (!in_array($ctx['role'] ?? '', ['siswa', 'orang_tua'], true)) {
            return ['', []];
        }
        $classIds = array_values(array_filter(array_map('intval', $ctx['class_ids'] ?? [])));
        if (empty($classIds)) {
            return [" AND $alias.class_id IS NULL", []];
        }
        $placeholders = implode(',', array_fill(0, count($classIds), '?'));
        return [" AND ($alias.class_id IS NULL OR $alias.class_id IN ($placeholders))", $classIds];
    }
}

if (!function_exists('canAccessLiveClass')) {
    function canAccessLiveClass(PDO $pdo, array $liveClass, string $role, int $userId): bool {
        if (in_array($role, ['administrator', 'staf', 'guru'], true)) {
            return true;
        }
        if (!in_array($role, ['siswa', 'orang_tua'], true)) {
            return false;
        }
        if ($liveClass['class_id'] === null) {
            return true;
        }
        $ctx = getLiveClassViewerContext($pdo, $role, $userId);
        return in_array((int)$liveClass['class_id'], $ctx['class_ids'], true);
    }
}

if (!function_exists('canManageLiveClass')) {
    function canManageLiveClass(array $liveClass, string $role, int $userId): bool {
        if (in_array($role, ['administrator', 'staf'], true)) {
            return true;
        }
        return $role === 'guru' && (int)($liveClass['teacher_id'] ?? 0) === $userId;
    }
}

if (!function_exists('canJoinLiveClass')) {
    function canJoinLiveClass(PDO $pdo, array $liveClass, string $role, int $userId): bool {
        if (!in_array($role, ['siswa', 'guru', 'administrator', 'staf'], true)) {
            return false;
        }
        return canAccessLiveClass($pdo, $liveClass, $role, $userId) && isLiveClassJoinable($liveClass);
    }
}

if (!function_exists('refreshLiveClassStatuses')) {
    /**
     * Sinkronisasi status berbasis waktu: scheduled -> live / ended.
     * Sesi yang sudah live tidak diakhiri otomatis agar guru bisa mengakhiri sendiri.
     */
    function refreshLiveClassStatuses(PDO $pdo): void {
        try {
            $pdo->exec("UPDATE live_classes
                        SET status = 'live', started_at = COALESCE(started_at, NOW())
                        WHERE status = 'scheduled'
                          AND scheduled_at <= NOW()
                          AND DATE_ADD(scheduled_at, INTERVAL duration_minutes MINUTE) >= NOW()");
            $pdo->exec("UPDATE live_classes
                        SET status = 'ended', ended_at = COALESCE(ended_at, DATE_ADD(scheduled_at, INTERVAL duration_minutes MINUTE))
                        WHERE status = 'scheduled'
                          AND DATE_ADD(scheduled_at, INTERVAL duration_minutes MINUTE) < NOW()");
        } catch (Throwable $e_refresh) {
            // Offline / engine tanpa fungsi waktu: biarkan status apa adanya.
        }
    }
}

if (!function_exists('getLiveClassRecipientIds')) {
    /**
     * Penerima notifikasi: guru pengampu, siswa kelas terkait, dan orang tuanya.
     * @return int[]
     */
    function getLiveClassRecipientIds(PDO $pdo, array $liveClass): array {
        $ids = [(int)($liveClass['teacher_id'] ?? 0)];
        $classId = $liveClass['class_id'] !== null ? (int)$liveClass['class_id'] : 0;

        try {
            if ($classId > 0) {
                $stmt = $pdo->prepare("SELECT id FROM users WHERE role = 'siswa' AND class_id = ?");
                $stmt->execute([$classId]);
                $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

                $stmt = $pdo->prepare("SELECT DISTINCT ps.parent_id FROM parent_students ps JOIN users u ON ps.student_id = u.id WHERE u.role = 'siswa' AND u.class_id = ?");
                $stmt->execute([$classId]);
                $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            } else {
                $stmt = $pdo->query("SELECT id FROM users WHERE role = 'siswa'");
                $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            }
        } catch (Throwable $e_recipients) {
        }

        return array_values(array_unique(array_filter($ids, fn($id) => $id > 0)));
    }
}

if (!function_exists('notifyLiveClassParticipants')) {
    /**
     * Kirim notifikasi in-app/push. $event: created|updated|cancelled|reminder.
     * @return int jumlah penerima yang diproses
     */
    function notifyLiveClassParticipants(PDO $pdo, array $liveClass, string $event = 'created'): int {
        require_once __DIR__ . '/push_helper.php';
        if (!function_exists('sendUserNotification')) {
            return 0;
        }
        $recipients = getLiveClassRecipientIds($pdo, $liveClass);
        if (empty($recipients)) {
            return 0;
        }
        $action = match ($event) {
            'created'   => 'dijadwalkan',
            'updated'   => 'diperbarui',
            'cancelled' => 'dibatalkan',
            'reminder'  => 'segera dimulai',
            default     => 'diperbarui',
        };
        $when = !empty($liveClass['scheduled_at']) ? date('d M Y H:i', strtotime((string)$liveClass['scheduled_at'])) : '-';
        $title = 'Kelas Live: ' . mb_substr((string)($liveClass['title'] ?? 'Pertemuan Daring'), 0, 120);
        $body = ucfirst($action) . ' • ' . $when . ' WIB • ' . ($liveClass['subject'] ?? '-');
        $url = 'akademik/live_class_detail.php?id=' . (int)($liveClass['id'] ?? 0);

        try {
            return sendUserNotification($pdo, $recipients, 'akademik', $title, $body, $url);
        } catch (Throwable $e_notify) {
            return 0;
        }
    }
}

if (!function_exists('syncLiveClassCalendarEvent')) {
    /**
     * Buat/perbarui event kalender akademik untuk sesi. Mengembalikan event id.
     */
    function syncLiveClassCalendarEvent(PDO $pdo, array $liveClass): ?int {
        $startTs = strtotime((string)($liveClass['scheduled_at'] ?? ''));
        if ($startTs === false) {
            return null;
        }
        $eventDate = date('Y-m-d', $startTs);
        $title = '[Kelas Live] ' . mb_substr((string)($liveClass['title'] ?? 'Pertemuan Daring'), 0, 150);
        $description = 'Mapel: ' . ($liveClass['subject'] ?? '-')
            . ' • Platform: ' . strtoupper((string)($liveClass['platform'] ?? 'jitsi'))
            . ' • Durasi: ' . (int)($liveClass['duration_minutes'] ?? 60) . ' menit';
        $eventId = !empty($liveClass['calendar_event_id']) ? (int)$liveClass['calendar_event_id'] : 0;

        try {
            if ($eventId > 0) {
                $stmt = $pdo->prepare("UPDATE calendar_events SET title = ?, description = ?, event_date = ? WHERE id = ?");
                $stmt->execute([$title, $description, $eventDate, $eventId]);
                return $eventId;
            }
            $stmt = $pdo->prepare("INSERT INTO calendar_events (title, description, event_date, category, color, created_by) VALUES (?, ?, ?, 'akademik', 'rose', ?)");
            $stmt->execute([$title, $description, $eventDate, (int)($liveClass['teacher_id'] ?? 0)]);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e_cal) {
            return null;
        }
    }
}

if (!function_exists('createLiveClassJournal')) {
    /**
     * Buat jurnal mengajar otomatis saat sesi diakhiri. Mengembalikan journal id.
     */
    function createLiveClassJournal(PDO $pdo, array $liveClass): ?int {
        if (empty($liveClass['class_id']) || empty($liveClass['subject'])) {
            return null;
        }
        if (!empty($liveClass['journal_id'])) {
            return (int)$liveClass['journal_id'];
        }
        $startTs = strtotime((string)($liveClass['scheduled_at'] ?? ''));
        if ($startTs === false) {
            $startTs = time();
        }
        $duration = max(15, (int)($liveClass['duration_minutes'] ?? 60));
        $date = date('Y-m-d', $startTs);
        $startTime = date('H:i:s', $startTs);
        $endTime = date('H:i:s', $startTs + $duration * 60);

        try {
            $stmtCounts = $pdo->prepare("SELECT status, COUNT(*) AS total FROM live_class_attendance WHERE live_class_id = ? GROUP BY status");
            $stmtCounts->execute([(int)$liveClass['id']]);
            $counts = ['hadir' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0];
            foreach ($stmtCounts->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[$row['status']] = (int)$row['total'];
            }
            $summary = sprintf('Hadir %d, Izin %d, Sakit %d, Alpa %d', $counts['hadir'], $counts['izin'], $counts['sakit'], $counts['alpa']);

            $stmt = $pdo->prepare("
                INSERT INTO teaching_journals
                (teacher_id, class_id, subject_name, date, start_time, end_time, topic, student_attendance_summary, class_condition_notes, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'terlaksana')
            ");
            $stmt->execute([
                (int)$liveClass['teacher_id'],
                (int)$liveClass['class_id'],
                (string)$liveClass['subject'],
                $date,
                $startTime,
                $endTime,
                'Kelas Live: ' . mb_substr((string)$liveClass['title'], 0, 240),
                $summary,
                'Otomatis dari modul Kelas Live (' . strtoupper((string)$liveClass['platform']) . ')',
            ]);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e_journal) {
            return null;
        }
    }
}

if (!function_exists('syncLiveClassAttendanceToPresence')) {
    /**
     * Salin kehadiran sesi ke presensi harian (tidak menimpa record yang sudah ada).
     * @return int jumlah record presensi baru
     */
    function syncLiveClassAttendanceToPresence(PDO $pdo, array $liveClass, int $actorId): int {
        if (empty($liveClass['sync_to_presence']) || empty($liveClass['class_id'])) {
            return 0;
        }
        $startTs = strtotime((string)($liveClass['scheduled_at'] ?? ''));
        if ($startTs === false) {
            return 0;
        }
        $date = date('Y-m-d', $startTs);
        $statusMap = ['hadir' => 'hadir', 'izin' => 'izin', 'sakit' => 'sakit', 'alpa' => 'alpa'];

        try {
            $stmt = $pdo->prepare("
                SELECT lca.user_id, lca.status
                FROM live_class_attendance lca
                JOIN users u ON lca.user_id = u.id
                WHERE lca.live_class_id = ? AND u.role = 'siswa'
            ");
            $stmt->execute([(int)$liveClass['id']]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $check = $pdo->prepare("SELECT id FROM student_attendance WHERE student_id = ? AND date = ? LIMIT 1");
            $insert = $pdo->prepare("INSERT INTO student_attendance (student_id, date, status, notes, recorded_by) VALUES (?, ?, ?, ?, ?)");
            $synced = 0;
            foreach ($rows as $row) {
                $check->execute([(int)$row['user_id'], $date]);
                if ($check->fetchColumn()) {
                    continue;
                }
                $status = $statusMap[$row['status']] ?? 'hadir';
                $insert->execute([
                    (int)$row['user_id'],
                    $date,
                    $status,
                    'Kelas Live: ' . mb_substr((string)$liveClass['subject'], 0, 200),
                    $actorId,
                ]);
                $synced++;
            }
            return $synced;
        } catch (Throwable $e_sync) {
            return 0;
        }
    }
}
