-- -----------------------------------------------------------------------------
-- Hardening modul Ekstrakurikuler & Prestasi (20 Desember 2026)
-- Aman dijalankan berulang kali: setiap kolom/index dicek lebih dulu melalui
-- information_schema sebelum ditambahkan (MySQL 8.0 tidak mengenal
-- ADD COLUMN IF NOT EXISTS seperti MariaDB).
-- Jalankan manual bila auto-migrasi di config/database.php tidak berjalan:
--   mysql -u root -p website_login < sql/migrations/20261220_ekskul_hardening.sql
-- -----------------------------------------------------------------------------

-- 1. Normalisasi kategori lama ('Wajib'/'Pilihan' -> huruf kecil). Idempoten.
UPDATE `extracurriculars` SET `category` = LOWER(`category`);

-- =============================================================================
-- 2. Kolom alur verifikasi prestasi siswa
-- =============================================================================

-- Catat dulu apakah kolom verification_status belum ada; dipakai untuk
-- backfill di bagian 3 agar tidak dijalankan ulang pada run berikutnya.
SET @verification_status_missing := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_achievements' AND COLUMN_NAME = 'verification_status') = 0;

-- verification_status
SET @ddl := IF(@verification_status_missing,
    'ALTER TABLE `extracurricular_achievements` ADD COLUMN `verification_status` ENUM(''menunggu'', ''terverifikasi'', ''ditolak'') NOT NULL DEFAULT ''terverifikasi'' AFTER `verified_by`',
    'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- verification_notes
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_achievements' AND COLUMN_NAME = 'verification_notes') = 0,
    'ALTER TABLE `extracurricular_achievements` ADD COLUMN `verification_notes` TEXT DEFAULT NULL AFTER `verification_status`', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- =============================================================================
-- 3. Prestasi lama yang belum punya verifikator dianggap menunggu verifikasi.
--    Hanya dijalankan saat kolom verification_status baru saja dibuat, supaya
--    run ulang tidak mengubah data yang sudah diverifikasi.
-- =============================================================================
SET @ddl := IF(@verification_status_missing,
    'UPDATE `extracurricular_achievements` SET `verification_status` = ''menunggu'' WHERE `verified_by` IS NULL AND `verification_status` = ''terverifikasi''',
    'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- =============================================================================
-- 4. Index pendukung query anggota/prestasi/presensi
-- =============================================================================

-- idx_ekskul_members_student
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_members' AND INDEX_NAME = 'idx_ekskul_members_student') = 0,
    'ALTER TABLE `extracurricular_members` ADD INDEX `idx_ekskul_members_student` (`student_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_ekskul_activities_ekskul
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_activities' AND INDEX_NAME = 'idx_ekskul_activities_ekskul') = 0,
    'ALTER TABLE `extracurricular_activities` ADD INDEX `idx_ekskul_activities_ekskul` (`extracurricular_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_ekskul_attendance_student
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_attendance' AND INDEX_NAME = 'idx_ekskul_attendance_student') = 0,
    'ALTER TABLE `extracurricular_attendance` ADD INDEX `idx_ekskul_attendance_student` (`student_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_ekskul_achievements_student
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_achievements' AND INDEX_NAME = 'idx_ekskul_achievements_student') = 0,
    'ALTER TABLE `extracurricular_achievements` ADD INDEX `idx_ekskul_achievements_student` (`student_id`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;

-- idx_ekskul_achievements_status
SET @ddl := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'extracurricular_achievements' AND INDEX_NAME = 'idx_ekskul_achievements_status') = 0,
    'ALTER TABLE `extracurricular_achievements` ADD INDEX `idx_ekskul_achievements_status` (`verification_status`)', 'SET @mig_noop = 0');
PREPARE mig_stmt FROM @ddl; EXECUTE mig_stmt; DEALLOCATE PREPARE mig_stmt;
