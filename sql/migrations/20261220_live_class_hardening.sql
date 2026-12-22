-- -----------------------------------------------------------------------------
-- Hardening modul Kelas Live / Video Conference (20 Desember 2026)
-- Aman dijalankan berulang kali: setiap kolom/index dicek lebih dulu melalui
-- information_schema sebelum ditambahkan (MySQL 8.0 tidak mengenal
-- ADD COLUMN IF NOT EXISTS seperti MariaDB).
-- Jalankan manual bila auto-migrasi di config/live_class_helper.php tidak berjalan:
--   mysql -u root -p website_login < sql/migrations/20261220_live_class_hardening.sql
-- -----------------------------------------------------------------------------

-- =============================================================================
-- 1. Kolom baru live_classes
-- =============================================================================

-- subject_id
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'subject_id') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `subject_id` INT DEFAULT NULL AFTER `subject`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- timetable_id
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'timetable_id') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `timetable_id` INT DEFAULT NULL AFTER `subject_id`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- zoom_meeting_id
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'zoom_meeting_id') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `zoom_meeting_id` VARCHAR(50) DEFAULT NULL AFTER `meeting_url`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- host_url
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'host_url') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `host_url` VARCHAR(255) DEFAULT NULL AFTER `zoom_meeting_id`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- meeting_password
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'meeting_password') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `meeting_password` VARCHAR(100) DEFAULT NULL AFTER `host_url`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- started_at
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'started_at') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `started_at` DATETIME DEFAULT NULL AFTER `status`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- ended_at
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'ended_at') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `ended_at` DATETIME DEFAULT NULL AFTER `started_at`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- recording_url
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'recording_url') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `recording_url` VARCHAR(255) DEFAULT NULL AFTER `ended_at`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- minutes_notes
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'minutes_notes') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `minutes_notes` TEXT DEFAULT NULL AFTER `recording_url`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- calendar_event_id
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'calendar_event_id') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `calendar_event_id` INT DEFAULT NULL AFTER `minutes_notes`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- journal_id
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'journal_id') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `journal_id` INT DEFAULT NULL AFTER `calendar_event_id`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- academic_year
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'academic_year') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `academic_year` VARCHAR(20) DEFAULT NULL AFTER `journal_id`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- semester
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'semester') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `semester` VARCHAR(20) DEFAULT NULL AFTER `academic_year`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- allow_self_attendance
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'allow_self_attendance') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `allow_self_attendance` TINYINT(1) NOT NULL DEFAULT 1 AFTER `semester`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- sync_to_presence
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'sync_to_presence') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `sync_to_presence` TINYINT(1) NOT NULL DEFAULT 0 AFTER `allow_self_attendance`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- reminder_sent_at
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'reminder_sent_at') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `reminder_sent_at` DATETIME DEFAULT NULL AFTER `sync_to_presence`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- updated_at
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND COLUMN_NAME = 'updated_at') = 0,
    'ALTER TABLE `live_classes` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- =============================================================================
-- 2. Index live_classes
-- =============================================================================

-- idx_lc_schedule
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND INDEX_NAME = 'idx_lc_schedule') = 0,
    'ALTER TABLE `live_classes` ADD INDEX `idx_lc_schedule` (`scheduled_at`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_lc_class
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND INDEX_NAME = 'idx_lc_class') = 0,
    'ALTER TABLE `live_classes` ADD INDEX `idx_lc_class` (`class_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_lc_teacher
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND INDEX_NAME = 'idx_lc_teacher') = 0,
    'ALTER TABLE `live_classes` ADD INDEX `idx_lc_teacher` (`teacher_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_lc_status
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_classes' AND INDEX_NAME = 'idx_lc_status') = 0,
    'ALTER TABLE `live_classes` ADD INDEX `idx_lc_status` (`status`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- =============================================================================
-- 3. Kolom baru presensi live (live_class_attendance)
-- =============================================================================

-- status
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'status') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `status` ENUM(''hadir'', ''izin'', ''sakit'', ''alpa'') NOT NULL DEFAULT ''hadir'' AFTER `user_id`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- left_at
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'left_at') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `left_at` TIMESTAMP NULL DEFAULT NULL AFTER `joined_at`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- minutes_attended
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'minutes_attended') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `minutes_attended` INT NOT NULL DEFAULT 0 AFTER `left_at`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- ip_address
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'ip_address') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `ip_address` VARCHAR(45) DEFAULT NULL AFTER `minutes_attended`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- device
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'device') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `device` VARCHAR(255) DEFAULT NULL AFTER `ip_address`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- notes
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'notes') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `notes` VARCHAR(255) DEFAULT NULL AFTER `device`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- marked_by
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND COLUMN_NAME = 'marked_by') = 0,
    'ALTER TABLE `live_class_attendance` ADD COLUMN `marked_by` INT DEFAULT NULL AFTER `notes`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_lca_user
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_class_attendance' AND INDEX_NAME = 'idx_lca_user') = 0,
    'ALTER TABLE `live_class_attendance` ADD INDEX `idx_lca_user` (`user_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- =============================================================================
-- 4. Tabel pendukung
-- =============================================================================

-- Sumber daya / lampiran sesi
CREATE TABLE IF NOT EXISTS `live_class_resources` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `live_class_id` INT NOT NULL,
    `resource_type` ENUM('materi', 'tugas', 'ujian', 'tautan') NOT NULL DEFAULT 'tautan',
    `resource_id` INT DEFAULT NULL,
    `title` VARCHAR(200) NOT NULL,
    `url` VARCHAR(255) DEFAULT NULL,
    `created_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_lcr_class` (`live_class_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Umpan balik / refleksi siswa
CREATE TABLE IF NOT EXISTS `live_class_feedback` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `live_class_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `rating` TINYINT NOT NULL DEFAULT 5,
    `feedback` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_lcf_student` (`live_class_id`, `student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
