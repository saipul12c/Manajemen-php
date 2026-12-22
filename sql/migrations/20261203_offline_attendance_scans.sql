CREATE TABLE IF NOT EXISTS `attendance_scan_events` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `request_id` CHAR(36) NOT NULL,
    `recorded_by` INT NOT NULL,
    `student_id` INT NOT NULL,
    `attend_mode` ENUM('masuk', 'pulang') NOT NULL,
    `is_late` TINYINT(1) NOT NULL DEFAULT 0,
    `scan_time` DATETIME NOT NULL,
    `status_message` VARCHAR(100) NOT NULL,
    `client_scanned_at` VARCHAR(32) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_attendance_scan_request` (`recorded_by`, `request_id`),
    KEY `idx_attendance_scan_created` (`created_at`),
    CONSTRAINT `fk_attendance_scan_recorder` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_attendance_scan_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
