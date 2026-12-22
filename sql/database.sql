-- =============================================================================
-- DATABASE RESMI DAN LENGKAP: MANAJEMEN-PHP (SISTEM INFORMASI SEKOLAH TERPADU)
-- Mendukung 5 Role Pengguna: administrator, staf, guru, orang_tua, siswa
-- Versi: 2.0 Enterprise Production Ready
-- =============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- 1. TABEL KELAS & ROMBEL (classes)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `classes`;
CREATE TABLE `classes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `grade_level` VARCHAR(20) NOT NULL DEFAULT '10',
    `academic_year` VARCHAR(50) NOT NULL DEFAULT '2026/2027',
    `homeroom_teacher_id` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_classes_grade` (`grade_level`),
    INDEX `idx_classes_year` (`academic_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `classes` (`id`, `name`, `grade_level`, `academic_year`, `homeroom_teacher_id`) VALUES
(1, 'X MIPA 1', '10', '2026/2027', 3),
(2, 'XI MIPA 2', '11', '2026/2027', 3),
(3, 'XII IPS 1', '12', '2026/2027', 3)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

-- -----------------------------------------------------------------------------
-- 2. TABEL PENGGUNA (users)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `title_degree` VARCHAR(100) DEFAULT NULL,
    `email` VARCHAR(100) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `two_factor_secret` VARCHAR(64) DEFAULT NULL,
    `two_factor_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `two_factor_confirmed_at` DATETIME DEFAULT NULL,
    `role` ENUM('administrator', 'staf', 'guru', 'orang_tua', 'siswa', 'mitra_kantin') NOT NULL DEFAULT 'siswa',
    `status` ENUM('aktif', 'skorsing', 'dikeluarkan', 'mutasi', 'lulus') NOT NULL DEFAULT 'aktif',
    `status_reason` TEXT DEFAULT NULL,
    `status_updated_at` DATETIME DEFAULT NULL,
    `status_updated_by` INT DEFAULT NULL,
    `class_id` INT DEFAULT NULL,
    `nisn` VARCHAR(30) DEFAULT NULL,
    `nip` VARCHAR(35) DEFAULT NULL,
    `gender` ENUM('L', 'P') DEFAULT 'L',
    `phone` VARCHAR(30) DEFAULT NULL,
    `address` TEXT DEFAULT NULL,
    `signature_image` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_users_role` (`role`),
    INDEX `idx_users_status` (`status`),
    INDEX `idx_users_class` (`class_id`),
    INDEX `idx_users_nisn` (`nisn`),
    INDEX `idx_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Password default semua akun sampel: 'password' (Hash bcrypt: $2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi)
INSERT INTO `users` (`id`, `name`, `title_degree`, `email`, `password`, `role`, `status`, `class_id`, `nisn`, `nip`, `gender`, `phone`, `address`) VALUES
(1, 'Administrator Sistem', 'S.Kom, M.T.', 'admin@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'administrator', 'aktif', NULL, NULL, '198801152012011001', 'L', '081234567890', 'Gedung Rektorat Lt. 2, Kebayoran Baru, Jakarta'),
(2, 'Budi Santoso', 'S.Kom', 'staf@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'staf', 'aktif', NULL, NULL, '198904202015021003', 'L', '081234567891', 'Ruang Tata Usaha Gedung A, Jakarta Selatan'),
(3, 'Dewi Lestari', 'M.Pd', 'guru@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'guru', 'aktif', 1, NULL, '198503152010012018', 'P', '081234567892', 'Komplek Pendidik Mandiri Blok C No. 12, Jakarta'),
(4, 'Hendra Wijaya', 'S.E.', 'orangtua@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'orang_tua', 'aktif', NULL, NULL, NULL, 'L', '081234567893', 'Jl. Melati Raya No. 45, Kebayoran Baru, Jakarta'),
(5, 'Ahmad Fauzi', NULL, 'siswa@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'siswa', 'aktif', 1, '0081234567', NULL, 'L', '081234567894', 'Jl. Melati Raya No. 45, Kebayoran Baru, Jakarta'),
(6, 'Rian Pratama', NULL, 'rian@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'siswa', 'aktif', 1, '0081234568', NULL, 'L', '081298765432', 'Jl. Kenanga No. 15, Jakarta Selatan'),
(7, 'Siti Nur Aisyah', NULL, 'siti@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'siswa', 'aktif', 2, '0087654321', NULL, 'P', '081345678901', 'Jl. Flamboyan No. 8, Cilandak, Jakarta Selatan'),
(8, 'Muhammad Fajar Pratama', 'S.Kom', 'alumni@sekolah.id', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'siswa', 'lulus', 3, '0041829301', NULL, 'L', '081298765433', 'Jl. Anggrek No. 20, Tebet, Jakarta Selatan')
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

-- -----------------------------------------------------------------------------
-- 3. TABEL PROFIL KEPEGAWAIAN GTK (gtk_profiles)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `gtk_profiles`;
CREATE TABLE `gtk_profiles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL UNIQUE,
    `nip` VARCHAR(35) DEFAULT NULL,
    `nuptk` VARCHAR(35) DEFAULT NULL,
    `rank_group` VARCHAR(30) DEFAULT 'Penata Muda (III/a)',
    `position` VARCHAR(100) DEFAULT 'Guru Mata Pelajaran',
    `staff_department` VARCHAR(100) DEFAULT 'Tata Usaha Umum',
    `staff_level` VARCHAR(30) DEFAULT NULL,
    `tmt_rank` DATE DEFAULT NULL,
    `tmt_position` DATE DEFAULT NULL,
    `tmt_kgb` DATE DEFAULT NULL,
    `education_level` VARCHAR(25) DEFAULT 'S1',
    `major` VARCHAR(100) DEFAULT 'Pendidikan Matematika',
    `birth_place` VARCHAR(100) DEFAULT 'Jakarta',
    `birth_date` DATE DEFAULT NULL,
    `employment_status` ENUM('PNS', 'PPPK', 'GTY', 'PTT', 'Honorer') DEFAULT 'PNS',
    `certification_status` ENUM('sudah', 'belum') DEFAULT 'sudah',
    `file_sk_pangkat` VARCHAR(255) DEFAULT NULL,
    `file_sk_kgb` VARCHAR(255) DEFAULT NULL,
    `file_ijazah` VARCHAR(255) DEFAULT NULL,
    `file_sertifikat` VARCHAR(255) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `gtk_profiles` 
(`user_id`, `nip`, `nuptk`, `rank_group`, `position`, `staff_department`, `tmt_rank`, `tmt_position`, `education_level`, `major`, `birth_place`, `birth_date`, `employment_status`, `certification_status`, `notes`) 
VALUES
(3, '198503152010012018', '7438763665210082', 'Penata (III/c)', 'Guru Matematika & Wali Kelas', 'Kurikulum & Pembelajaran', '2020-04-01', '2010-01-01', 'S2', 'Magister Pendidikan Matematika', 'Bandung', '1985-03-15', 'PNS', 'sudah', 'Guru Penggerak Angkatan 5 & Pembina Tim OSN Matematika Sekolah.'),
(2, '198904202015021003', '9845767669130091', 'Penata Muda Tk. I (III/b)', 'Kepala Urusan Tata Usaha & IT', 'Administrasi & Kepegawaian', '2022-10-01', '2015-02-01', 'S1', 'Sistem Informasi', 'Jakarta', '1989-04-20', 'PNS', 'sudah', 'Pengelola Aplikasi Dapodik & Server CBT Sekolah.');

-- -----------------------------------------------------------------------------
-- 4. TABEL RELASI ORANG TUA & SISWA (parent_students)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `parent_students`;
CREATE TABLE `parent_students` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `parent_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `relation_type` VARCHAR(50) DEFAULT 'Ayah Kandung',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_parent_student` (`parent_id`, `student_id`),
    CONSTRAINT `fk_ps_parent` FOREIGN KEY (`parent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ps_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `parent_students` (`parent_id`, `student_id`, `relation_type`) VALUES
(4, 5, 'Ayah Kandung'),
(4, 6, 'Wali Murid');

-- -----------------------------------------------------------------------------
-- 5. TABEL MATA PELAJARAN (subjects)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `subjects`;
CREATE TABLE `subjects` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `code` VARCHAR(20) DEFAULT NULL,
    `kkm` INT NOT NULL DEFAULT 75,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `subjects` (`id`, `name`, `code`, `kkm`) VALUES
(1, 'Matematika', 'MTK', 75),
(2, 'Bahasa Indonesia', 'BIN', 75),
(3, 'Bahasa Inggris', 'BIG', 75),
(4, 'Fisika', 'FIS', 75),
(5, 'Biologi', 'BIO', 75),
(6, 'Kimia', 'KIM', 75),
(7, 'Sejarah Indonesia', 'SEJ', 75),
(8, 'PJOK / Penjas', 'PJK', 75),
(9, 'Pendidikan Agama Islam', 'PAI', 80),
(10, 'Seni Budaya', 'SNB', 75);

-- -----------------------------------------------------------------------------
-- 6. TABEL JADWAL PELAJARAN (timetables)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `timetables`;
CREATE TABLE `timetables` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `class_id` INT NOT NULL,
    `subject_id` INT DEFAULT NULL,
    `subject_name` VARCHAR(100) NOT NULL,
    `teacher_id` INT NOT NULL,
    `day` ENUM('Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu') NOT NULL,
    `start_time` TIME NOT NULL,
    `end_time` TIME NOT NULL,
    `room` VARCHAR(50) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_tt_class_day` (`class_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `timetables` (`class_id`, `subject_id`, `subject_name`, `teacher_id`, `day`, `start_time`, `end_time`, `room`) VALUES
(1, 1, 'Matematika', 3, 'Senin', '07:30:00', '09:00:00', 'R. 101'),
(1, 4, 'Fisika', 3, 'Senin', '09:15:00', '10:45:00', 'Lab Fisika'),
(1, 2, 'Bahasa Indonesia', 3, 'Selasa', '07:30:00', '09:00:00', 'R. 101'),
(1, 3, 'Bahasa Inggris', 3, 'Selasa', '09:15:00', '10:45:00', 'R. 101'),
(1, 5, 'Biologi', 3, 'Rabu', '07:30:00', '09:30:00', 'Lab Biologi'),
(1, 6, 'Kimia', 3, 'Rabu', '09:45:00', '11:15:00', 'Lab Kimia'),
(1, 7, 'Sejarah Indonesia', 3, 'Kamis', '07:30:00', '09:00:00', 'R. 101'),
(1, 9, 'Pendidikan Agama Islam', 3, 'Kamis', '09:15:00', '10:45:00', 'R. 101'),
(1, 8, 'PJOK / Penjas', 3, 'Jumat', '07:00:00', '08:30:00', 'Lapangan Utama'),
(1, 10, 'Seni Budaya', 3, 'Sabtu', '08:00:00', '09:30:00', 'Studio Seni'),
(2, 1, 'Matematika', 3, 'Kamis', '10:45:00', '12:15:00', 'R. 202');

-- -----------------------------------------------------------------------------
-- 7. TABEL PENGUMUMAN & KONFIRMASI BACA (announcements, announcement_reads)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `announcements`;
CREATE TABLE `announcements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `content` TEXT NOT NULL,
    `target_role` ENUM('semua', 'guru', 'siswa', 'orang_tua', 'staf') NOT NULL DEFAULT 'semua',
    `class_id` INT DEFAULT NULL,
    `category` ENUM('umum', 'akademik', 'kegiatan', 'penting', 'darurat') NOT NULL DEFAULT 'umum',
    `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
    `attachment_url` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('draft', 'published') NOT NULL DEFAULT 'published',
    `expires_at` DATETIME DEFAULT NULL,
    `event_id` INT DEFAULT NULL,
    `author_id` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_announcements_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `announcements` (`id`, `title`, `content`, `target_role`, `author_id`, `category`, `is_pinned`, `status`) VALUES
(1, 'Jadwal Libur Semester Ganjil & Awal Masuk Belajar 2026', 'Diberitahukan kepada seluruh civitas akademika bahwa libur semester ganjil akan dimulai tanggal 22 Desember 2026 hingga 05 Januari 2027. KBM aktif kembali serentak hari Senin, 06 Januari 2027.', 'semua', 2, 'akademik', 1, 'published'),
(2, 'Undangan Pertemuan Wali Murid & Laporan Capaian Rapor Siswa', 'Pertemuan wali murid semester ganjil diselenggarakan pada Sabtu pukul 08.30 WIB di Aula Utama Sekolah. Diharapkan kehadiran bapak/ibu wali murid tepat waktu.', 'orang_tua', 2, 'kegiatan', 1, 'published'),
(3, 'Rapat Koordinasi Penyusunan Modul Ajar Kurikulum Merdeka Fase E & F', 'Diharapkan seluruh bapak/ibu dewan guru menghadiri rapat koordinasi sinkronisasi perangkat ajar dan rubrik asesmen autentik hari Kamis pukul 13.00 WIB.', 'guru', 1, 'penting', 0, 'published'),
(4, 'Persiapan Pekan Sumatif Tengah Semester (STS) Gasal Siswa', 'Seluruh peserta didik diimbau menyelesaikan seluruh tagihan administrasi belajar, presensi minimal 85%, dan mengecek nomor akun CBT sekolah sebelum pekan ujian dimulai.', 'siswa', 2, 'akademik', 0, 'published');

DROP TABLE IF EXISTS `announcement_reads`;
CREATE TABLE `announcement_reads` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `announcement_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `read_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_announcement_user` (`announcement_id`, `user_id`),
    CONSTRAINT `fk_reads_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reads_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `announcement_reads` (`announcement_id`, `user_id`) VALUES
(1, 5), (1, 4), (2, 4), (4, 5);

-- -----------------------------------------------------------------------------
-- 8. TABEL TUGAS & PENGUMPULAN TUGAS (assignments, assignment_submissions)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `assignments`;
CREATE TABLE `assignments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `subject` VARCHAR(100) NOT NULL,
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT NOT NULL,
    `due_date` DATE NOT NULL,
    `attachment_url` VARCHAR(255) DEFAULT NULL,
    `teacher_id` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_assignments_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `assignments` (`id`, `subject`, `title`, `description`, `due_date`, `teacher_id`) VALUES
(1, 'Matematika', 'Latihan Soal Aljabar & Fungsi Kuadrat', 'Kerjakan latihan soal buku paket halaman 45 nomor 1 sampai 10 di buku catatan atau unggah lembar PDF.', DATE_ADD(CURRENT_DATE, INTERVAL 4 DAY), 3),
(2, 'Bahasa Indonesia', 'Menulis Teks Eksplanasi Fenomena Lingkungan Hidup', 'Buat esai sepanjang 300 kata mengenai pelestarian lingkungan dan biokonversi sampah di sekitar domisili Anda.', DATE_ADD(CURRENT_DATE, INTERVAL 6 DAY), 3);

DROP TABLE IF EXISTS `assignment_submissions`;
CREATE TABLE `assignment_submissions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `assignment_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `status` ENUM('belum', 'selesai') NOT NULL DEFAULT 'belum',
    `notes` TEXT DEFAULT NULL,
    `file_url` VARCHAR(255) DEFAULT NULL,
    `score` DECIMAL(5,2) DEFAULT NULL,
    `feedback` TEXT DEFAULT NULL,
    `submitted_at` DATETIME DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_student_assignment` (`assignment_id`, `student_id`),
    CONSTRAINT `fk_sub_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `assignments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_sub_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `assignment_submissions` (`assignment_id`, `student_id`, `status`, `notes`, `file_url`, `score`, `feedback`, `submitted_at`) VALUES
(1, 5, 'selesai', 'Telah dikerjakan lengkap dengan langkah faktorisasi persamaan.', 'uploads/assignments/fauzi_matematika_tugas1.pdf', 95.00, 'Langkah penyelesaian sistematis dan grafik sangat rapi. Pertahankan!', NOW()),
(2, 5, 'selesai', 'Esai teks eksplanasi tentang pengelolaan bank sampah mandiri.', NULL, 88.00, 'Struktur sebab-akibat dijelaskan dengan baik, perhatikan kaidah konjungsi kausalitas.', NOW());

-- -----------------------------------------------------------------------------
-- 9. TABEL ASESMEN / CBT (exams, exam_questions, exam_submissions, exam_student_sessions, exam_proctors)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `exams`;
CREATE TABLE `exams` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `subject` VARCHAR(100) NOT NULL,
    `class_id` INT DEFAULT NULL,
    `education_level` ENUM('semua', 'sd', 'smp', 'sma', 'smk') NOT NULL DEFAULT 'semua',
    `category` VARCHAR(50) NOT NULL DEFAULT 'sts',
    `type` ENUM('ujian', 'latihan') NOT NULL DEFAULT 'ujian',
    `description` TEXT DEFAULT NULL,
    `duration_minutes` INT DEFAULT 0,
    `passing_grade` INT DEFAULT 75,
    `token` VARCHAR(20) DEFAULT NULL,
    `randomize_questions` TINYINT(1) DEFAULT 0,
    `hide_answers_until_due` TINYINT(1) DEFAULT 0,
    `lockdown_enabled` TINYINT(1) DEFAULT 1,
    `allowed_ip_range` VARCHAR(255) DEFAULT NULL,
    `start_time` DATETIME DEFAULT NULL,
    `due_date` DATETIME NOT NULL,
    `teacher_id` INT NOT NULL,
    `status` ENUM('aktif', 'selesai', 'draft') NOT NULL DEFAULT 'aktif',
    `is_ppdb` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_exams_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `exams` (`id`, `title`, `subject`, `class_id`, `category`, `type`, `description`, `duration_minutes`, `passing_grade`, `token`, `start_time`, `due_date`, `teacher_id`, `status`, `is_ppdb`) VALUES
(1, 'Sumatif Tengah Semester (STS) Matematika Wajib', 'Matematika', 1, 'sts', 'ujian', 'Asesmen tengah semester resmi mencakup materi Fungsi Kuadrat, Eksponensial, dan Logaritma.', 60, 75, 'STS2026', CURRENT_TIMESTAMP, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 5 DAY), 3, 'aktif', 0),
(2, 'Sumatif Akhir Tahun (SAT / UKK) Bahasa Indonesia', 'Bahasa Indonesia', 1, 'sat', 'ujian', 'Penilaian Kenaikan Kelas materi Teks Negosiasi, Debat Ilmiah, dan Resensi Karya Sastra.', 90, 75, 'SAT26', CURRENT_TIMESTAMP, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 10 DAY), 3, 'aktif', 0),
(3, 'Ulangan Harian Bab 3 - Sistem Ekskresi & Nefron Ginjal', 'Biologi', 1, 'ujian_harian', 'ujian', 'Ulangan harian formatif materi filtrasi urine dan organ ekskresi manusia.', 30, 70, NULL, CURRENT_TIMESTAMP, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 3 DAY), 3, 'aktif', 0),
(4, 'Latihan Mandiri: English Grammar & Reading Comprehension', 'Bahasa Inggris', 1, 'latihan_harian', 'latihan', 'Latihan rutin formatif tanpa batas waktu untuk memperkaya kosakata dan struktur tata bahasa.', 0, 65, NULL, CURRENT_TIMESTAMP, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 7 DAY), 3, 'aktif', 0),
(5, 'Latihan Mingguan Fisika: Dinamika Gerak & Hukum Newton', 'Fisika', 1, 'latihan_mingguan', 'latihan', 'Evaluasi mandiri pemecahan soal gaya gesek, percepatan, dan GLBB.', 45, 70, NULL, CURRENT_TIMESTAMP, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 4 DAY), 3, 'aktif', 0),
(6, 'Ujian CBT Seleksi Potensi Akademik Masuk PPDB 2026', 'Potensi Akademik', NULL, 'ujian_harian', 'ujian', 'Ujian online seleksi penerimaan siswa baru menguji logika numerik, verbal, dan sains dasar.', 45, 75, 'PPDB2026', CURRENT_TIMESTAMP, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 60 DAY), 1, 'aktif', 1);

DROP TABLE IF EXISTS `exam_questions`;
CREATE TABLE `exam_questions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `exam_id` INT NOT NULL,
    `question_type` VARCHAR(50) DEFAULT 'multiple_choice',
    `max_score` DECIMAL(5,2) DEFAULT 10.00,
    `question_text` TEXT NOT NULL,
    `image_url` VARCHAR(255) DEFAULT NULL,
    `audio_url` VARCHAR(255) DEFAULT NULL,
    `option_a` TEXT DEFAULT NULL,
    `option_b` TEXT DEFAULT NULL,
    `option_c` TEXT DEFAULT NULL,
    `option_d` TEXT DEFAULT NULL,
    `option_e` TEXT DEFAULT NULL,
    `correct_answer` TEXT DEFAULT NULL,
    `explanation` TEXT DEFAULT NULL,
    CONSTRAINT `fk_questions_exam` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `exam_questions` (`id`, `exam_id`, `question_text`, `image_url`, `option_a`, `option_b`, `option_c`, `option_d`, `option_e`, `correct_answer`, `explanation`) VALUES
(1, 1, 'Jika akar-akar persamaan kuadrat x² - 5x + 6 = 0 adalah p dan q, maka nilai dari p + q adalah...', NULL, '5', '-5', '6', '-6', '1', 'A', 'Berdasarkan rumus Vieta: p + q = -b/a = -(-5)/1 = 5.'),
(2, 1, 'Nilai dari ²log(16) + ³log(27) adalah...', NULL, '5', '6', '7', '8', '9', 'C', '²log(16) = 4 dan ³log(27) = 3. Maka 4 + 3 = 7.'),
(3, 1, 'Determinan dari matriks [[3, 2], [1, 4]] adalah...', NULL, '10', '14', '12', '8', '6', 'A', 'Determinan = (3 * 4) - (2 * 1) = 12 - 2 = 10.'),
(4, 2, 'Teks yang berisi pengajuan, penawaran, dan persetujuan antara dua pihak yang memiliki kepentingan berbeda disebut...', NULL, 'Teks Prosedur', 'Teks Negosiasi', 'Teks Eksplanasi', 'Teks Anekdot', 'Teks Narasi', 'B', 'Teks negosiasi bertujuan mencapai kesepakatan mufakat di antara pihak yang berkepentingan.'),
(5, 3, 'Perhatikan fungsi organ manusia berikut! Organ yang berfungsi memfiltrasi darah dan memproduksi urine primer di glomerulus adalah...', NULL, 'Hati', 'Paru-paru', 'Ginjal', 'Kulit', 'Pankreas', 'C', 'Ginjal memfiltrasi darah melalui unit fungsional nefron (glomerulus dan tubulus).'),
(6, 4, 'Choose the grammatically correct sentence in Simple Present Tense:', NULL, 'She go to the central library every Saturday.', 'She goes to the central library every Saturday.', 'She going to the library.', 'She gone to the library.', 'She is go to library.', 'B', 'Third person singular (She) takes verb + s/es (goes).'),
(7, 6, 'Jika deret bilangan berpola: 3, 6, 12, 24, ..., maka suku berikutnya adalah...', NULL, '36', '48', '52', '64', '72', 'B', 'Pola adalah perkalian 2 dari suku sebelumnya: 24 x 2 = 48.'),
(8, 6, 'Sebuah segitiga memiliki alas 10 cm dan tinggi 14 cm. Luas segitiga tersebut adalah...', NULL, '70 cm²', '140 cm²', '35 cm²', '50 cm²', '100 cm²', 'A', 'Luas = 1/2 x alas x tinggi = 1/2 x 10 x 14 = 70 cm².'),
(9, 6, 'Padanan kata (sinonim) yang paling tepat untuk istilah "AKUNTABEL" adalah...', NULL, 'Tertutup', 'Dapat dipertanggungjawabkan', 'Berubah-ubah', 'Sederhana', 'Tidak pasti', 'B', 'Akuntabel bermakna dapat diperiksa dan dipertanggungjawabkan sesuai tata kelola yang benar.');

DROP TABLE IF EXISTS `exam_submissions`;
CREATE TABLE `exam_submissions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `exam_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `score` DECIMAL(5,2) DEFAULT 0.00,
    `total_correct` INT DEFAULT 0,
    `total_questions` INT DEFAULT 0,
    `answers` TEXT DEFAULT NULL,
    `essay_scores` TEXT DEFAULT NULL,
    `essay_graded` TINYINT(1) DEFAULT 1,
    `status` ENUM('selesai') NOT NULL DEFAULT 'selesai',
    `violation_count` INT NOT NULL DEFAULT 0,
    `is_locked` TINYINT(1) NOT NULL DEFAULT 0,
    `is_remedial` TINYINT(1) DEFAULT 0,
    `remedial_granted` TINYINT(1) DEFAULT 0,
    `previous_score` DECIMAL(5,2) DEFAULT NULL,
    `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_exam_student` (`exam_id`, `student_id`),
    CONSTRAINT `fk_exam_sub_exam` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_exam_sub_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `exam_submissions` (`exam_id`, `student_id`, `score`, `total_correct`, `total_questions`, `answers`, `status`, `remedial_granted`) VALUES
(4, 5, 100.00, 1, 1, '{"6":"B"}', 'selesai', 0),
(3, 5, 100.00, 1, 1, '{"5":"C"}', 'selesai', 0),
(1, 5, 100.00, 3, 3, '{"1":"A","2":"C","3":"A"}', 'selesai', 0);

DROP TABLE IF EXISTS `exam_student_sessions`;
CREATE TABLE `exam_student_sessions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `exam_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `session_token` VARCHAR(64) NOT NULL,
    `start_time` DATETIME NOT NULL,
    `end_time` DATETIME NOT NULL,
    `status` ENUM('ongoing', 'submitted', 'locked', 'force_submitted') NOT NULL DEFAULT 'submitted',
    `violation_count` INT NOT NULL DEFAULT 0,
    `current_answers` LONGTEXT DEFAULT NULL,
    `current_doubts` TEXT DEFAULT NULL,
    `current_question_index` INT DEFAULT 1,
    `last_heartbeat` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `ip_address` VARCHAR(50) DEFAULT '127.0.0.1',
    `user_agent` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_exam_student_sess` (`exam_id`, `student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `exam_student_sessions` (`exam_id`, `student_id`, `session_token`, `start_time`, `end_time`, `status`, `current_answers`) VALUES
(1, 5, 'sess_cbt_token_fauzi_exam1_2026', NOW(), DATE_ADD(NOW(), INTERVAL 60 MINUTE), 'submitted', '{"1":"A","2":"C","3":"A"}');

DROP TABLE IF EXISTS `exam_proctors`;
CREATE TABLE `exam_proctors` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `exam_id` INT NOT NULL,
    `teacher_id` INT NOT NULL,
    `room_name` VARCHAR(50) NOT NULL DEFAULT 'Lab Komputer 1',
    `session_number` INT NOT NULL DEFAULT 1,
    `proctor_token` VARCHAR(10) DEFAULT 'PROCT-01',
    `token_released_at` DATETIME DEFAULT NULL,
    `notes` VARCHAR(255) DEFAULT 'Pengawas ruang CBT utama',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_proctor_exam` (`exam_id`, `teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `exam_proctors` (`exam_id`, `teacher_id`, `room_name`, `session_number`, `proctor_token`, `token_released_at`) VALUES
(1, 3, 'Lab Komputer 1', 1, 'PROCT-88', NOW()),
(6, 3, 'Lab Multimedia', 1, 'PPDB-TOK', NOW());

-- -----------------------------------------------------------------------------
-- 10. TABEL PRESENSI SISWA & GURU (student_attendance, teacher_attendance, staff_leaves)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `student_attendance`;
CREATE TABLE `student_attendance` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `date` DATE NOT NULL,
    `status` ENUM('hadir', 'terlambat', 'sakit', 'izin', 'alpa') NOT NULL DEFAULT 'hadir',
    `notes` VARCHAR(255) DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_student_attendance_date` (`student_id`, `date`),
    CONSTRAINT `fk_attendance_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `attendance_scan_events`;
CREATE TABLE `attendance_scan_events` (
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

INSERT INTO `student_attendance` (`student_id`, `date`, `status`, `notes`, `recorded_by`) VALUES
(5, CURRENT_DATE(), 'hadir', 'Tepat waktu dan berpakaian rapi', 3),
(5, DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), 'hadir', 'Hadir tepat waktu', 3),
(5, DATE_SUB(CURRENT_DATE(), INTERVAL 2 DAY), 'hadir', 'Hadir tepat waktu', 3),
(6, CURRENT_DATE(), 'hadir', 'Hadir tepat waktu', 3),
(6, DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), 'izin', 'Izin dispensasi lomba sains', 3);

DROP TABLE IF EXISTS `teacher_attendance`;
CREATE TABLE `teacher_attendance` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `teacher_id` INT NOT NULL,
    `date` DATE NOT NULL,
    `check_in_time` TIME DEFAULT NULL,
    `check_out_time` TIME DEFAULT NULL,
    `status` ENUM('hadir', 'terlambat', 'izin', 'sakit', 'cuti') NOT NULL DEFAULT 'hadir',
    `notes` TEXT DEFAULT NULL,
    `proof_doc` VARCHAR(255) DEFAULT NULL,
    `latitude` DECIMAL(10,8) DEFAULT NULL,
    `longitude` DECIMAL(11,8) DEFAULT NULL,
    `distance_meters` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_teacher_attendance_date` (`teacher_id`, `date`),
    CONSTRAINT `fk_t_att_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `teacher_attendance` (`teacher_id`, `date`, `check_in_time`, `check_out_time`, `status`, `notes`, `latitude`, `longitude`, `distance_meters`) VALUES
(3, CURRENT_DATE(), '06:45:00', NULL, 'hadir', 'Tiba sebelum bel pagi KBM jam pertama dimulai.', -6.208800, 106.845600, 25),
(3, DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), '06:50:00', '15:30:00', 'hadir', 'KBM selesai tepat waktu, mengikuti rapat koordinasi sore.', -6.208800, 106.845600, 30);

DROP TABLE IF EXISTS `staff_leaves`;
CREATE TABLE `staff_leaves` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `leave_type` ENUM('tahunan', 'sakit', 'melahirkan', 'alasan_penting', 'besar', 'studi') NOT NULL DEFAULT 'tahunan',
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `total_days` INT NOT NULL DEFAULT 1,
    `reason` TEXT NOT NULL,
    `emergency_contact` VARCHAR(100) DEFAULT NULL,
    `attachment_url` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('menunggu', 'disetujui', 'ditolak') NOT NULL DEFAULT 'menunggu',
    `approved_by` INT DEFAULT NULL,
    `approved_at` DATETIME DEFAULT NULL,
    `rejection_notes` TEXT DEFAULT NULL,
    `letter_number` VARCHAR(150) DEFAULT NULL,
    `previous_letter_number` VARCHAR(150) DEFAULT NULL,
    `letter_number_updated_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`user_id`),
    INDEX (`status`),
    INDEX (`start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `staff_leaves` (`user_id`, `leave_type`, `start_date`, `end_date`, `total_days`, `reason`, `emergency_contact`, `status`, `approved_by`, `approved_at`) VALUES
(3, 'tahunan', DATE_ADD(CURRENT_DATE(), INTERVAL 15 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 16 DAY), 2, 'Keperluan keluarga di luar kota.', '081234567890 (Suami)', 'disetujui', 1, NOW()),
(2, 'alasan_penting', DATE_ADD(CURRENT_DATE(), INTERVAL 25 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 25 DAY), 1, 'Mengurus administrasi perpanjangan dokumen kependudukan.', '081234567891', 'disetujui', 1, NOW());

-- -----------------------------------------------------------------------------
-- 11. TABEL BUKU INDUK, KESISWAAN, MUTASI & BANTUAN SISWA (student_master_profiles, student_mutations, student_aid)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `student_master_profiles`;
CREATE TABLE `student_master_profiles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL UNIQUE,
    `registration_no` VARCHAR(50) DEFAULT NULL,
    `nik` VARCHAR(30) DEFAULT NULL,
    `no_kk` VARCHAR(30) DEFAULT NULL,
    `no_akta` VARCHAR(50) DEFAULT NULL,
    `birth_place` VARCHAR(100) DEFAULT NULL,
    `birth_date` DATE DEFAULT NULL,
    `religion` VARCHAR(30) DEFAULT 'Islam',
    `nationality` VARCHAR(30) DEFAULT 'WNI',
    `child_order` INT DEFAULT 1,
    `num_siblings` INT DEFAULT 1,
    `blood_type` VARCHAR(5) DEFAULT 'O',
    `special_needs` VARCHAR(50) DEFAULT 'Tidak Ada',
    `residence_type` VARCHAR(50) DEFAULT 'Bersama Orang Tua',
    `transportation` VARCHAR(50) DEFAULT 'Sepeda Motor',
    `father_name` VARCHAR(150) DEFAULT NULL,
    `father_nik` VARCHAR(30) DEFAULT NULL,
    `father_education` VARCHAR(50) DEFAULT 'S1',
    `father_job` VARCHAR(100) DEFAULT 'Wiraswasta',
    `mother_name` VARCHAR(150) DEFAULT NULL,
    `mother_nik` VARCHAR(30) DEFAULT NULL,
    `mother_education` VARCHAR(50) DEFAULT 'S1',
    `mother_job` VARCHAR(100) DEFAULT 'Ibu Rumah Tangga',
    `previous_school` VARCHAR(150) DEFAULT 'SMP Negeri 1 Jakarta',
    `ijazah_no` VARCHAR(50) DEFAULT 'DN-01/D-SMP/23/0091823',
    `accepted_date` DATE DEFAULT '2026-07-15',
    `pip_recipient` ENUM('ya', 'tidak') DEFAULT 'tidak',
    `height_cm` INT DEFAULT 168,
    `weight_kg` INT DEFAULT 58,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_smp_user` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `student_master_profiles` 
(`student_id`, `registration_no`, `nik`, `no_kk`, `no_akta`, `birth_place`, `birth_date`, `religion`, `father_name`, `father_job`, `mother_name`, `previous_school`, `accepted_date`) 
VALUES
(5, 'REG-2026-0005', '3201011204090001', '3201011508080005', '1254/DK/2009', 'Jakarta', '2009-04-12', 'Islam', 'Hendra Wijaya', 'Wiraswasta', 'Ratna Sari', 'SMP Negeri 1 Jakarta', '2026-07-15'),
(6, 'REG-2026-0006', '3201012308090002', '3201011809080009', '1420/DK/2009', 'Jakarta', '2009-08-23', 'Islam', 'Budi Santoso', 'Wiraswasta', 'Nurjanah', 'SMP Negeri 1 Jakarta', '2026-07-15');

DROP TABLE IF EXISTS `student_mutations`;
CREATE TABLE `student_mutations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `mutation_type` ENUM('keluar', 'masuk') NOT NULL DEFAULT 'keluar',
    `student_id` INT DEFAULT NULL,
    `student_name` VARCHAR(150) NOT NULL,
    `nisn` VARCHAR(30) DEFAULT NULL,
    `gender` ENUM('L', 'P') DEFAULT 'L',
    `class_id` INT DEFAULT NULL,
    `school_partner` VARCHAR(200) NOT NULL,
    `letter_number` VARCHAR(100) NOT NULL,
    `mutation_date` DATE NOT NULL,
    `reason` TEXT NOT NULL,
    `dinas_validation_no` VARCHAR(100) DEFAULT NULL,
    `previous_letter_number` VARCHAR(150) DEFAULT NULL,
    `previous_letter_no` VARCHAR(150) DEFAULT NULL,
    `letter_number_updated_at` DATETIME DEFAULT NULL,
    `status` ENUM('diajukan', 'disetujui', 'selesai', 'dibatalkan') NOT NULL DEFAULT 'disetujui',
    `processed_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`mutation_type`),
    INDEX (`mutation_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `student_mutations` (`mutation_type`, `student_name`, `nisn`, `gender`, `class_id`, `school_partner`, `letter_number`, `mutation_date`, `reason`, `dinas_validation_no`, `status`, `processed_by`) VALUES
('keluar', 'Dimas Satria Wicaksono', '0089123841', 'L', 1, 'SMA Negeri 3 Yogyakarta', '421.3/045/SMA-MUT/VIII/2026', '2026-08-10', 'Mengikuti perpindahan tugas kedinasan orang tua ke D.I. Yogyakarta.', '420/5412/DISDIK/2026', 'selesai', 2),
('masuk', 'Nadine Anindita', '0081928472', 'P', 2, 'SMA Taruna Nusantara Magelang', '421.3/089/SMA-IN/IX/2026', '2026-09-02', 'Pindah domisili mengikuti orang tua kembali ke Jakarta Selatan.', '420/6011/DISDIK/2026', 'selesai', 2);

DROP TABLE IF EXISTS `student_aid`;
CREATE TABLE `student_aid` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `aid_type` ENUM('PIP_Kemendikbud', 'KIP_Sekolah', 'Beasiswa_Prestasi', 'Beasiswa_Tahfidz', 'Bantuan_Afirmasi', 'Lainnya') NOT NULL DEFAULT 'PIP_Kemendikbud',
    `stage_batch` VARCHAR(100) NOT NULL DEFAULT 'Tahap I',
    `academic_year` VARCHAR(20) NOT NULL DEFAULT '2026/2027',
    `nominal` DECIMAL(12,2) NOT NULL DEFAULT 1000000.00,
    `bank_name` VARCHAR(50) NOT NULL DEFAULT 'Bank BRI / BNI',
    `account_number` VARCHAR(50) DEFAULT NULL,
    `virtual_account` VARCHAR(50) DEFAULT NULL,
    `distribution_status` ENUM('usulan', 'sk_nominasi', 'sk_pemberian', 'rekening_aktif', 'cair', 'diterima_siswa') NOT NULL DEFAULT 'cair',
    `distribution_date` DATE DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`student_id`),
    INDEX (`aid_type`),
    INDEX (`distribution_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `student_aid` (`student_id`, `aid_type`, `stage_batch`, `academic_year`, `nominal`, `bank_name`, `account_number`, `distribution_status`, `distribution_date`, `notes`, `recorded_by`) VALUES
(5, 'Beasiswa_Prestasi', 'Semester Ganjil', '2026/2027', 1500000.00, 'Bank BNI', '08912384721', 'cair', CURRENT_DATE(), 'Apresiasi perolehan Juara 2 Olimpiade Sains Matematika Tingkat Kota.', 2),
(6, 'PIP_Kemendikbud', 'Tahap II Gelombang 1', '2026/2027', 1000000.00, 'Bank BRI', '109283746152', 'cair', DATE_SUB(CURRENT_DATE(), INTERVAL 10 DAY), 'Dana bantuan PIP telah aktif dan dicairkan via rekening SimPel BRI.', 2);

-- -----------------------------------------------------------------------------
-- 12. TABEL BIMBINGAN KONSELING & CATATAN RAPOR (counseling_records, student_report_notes)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `counseling_records`;
CREATE TABLE `counseling_records` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `type` ENUM('pelanggaran', 'prestasi') NOT NULL,
    `category` VARCHAR(100) NOT NULL,
    `title` VARCHAR(200) NOT NULL,
    `points` INT NOT NULL DEFAULT 0,
    `action_taken` TEXT DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `date` DATE NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_counseling_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `counseling_records` (`student_id`, `type`, `category`, `title`, `points`, `action_taken`, `notes`, `recorded_by`, `date`) VALUES
(5, 'prestasi', 'Akademik', 'Juara 2 Olimpiade Sains Matematika Tingkat Kota', 25, 'Diberikan piagam penghargaan dan beasiswa prestasi sekolah.', 'Siswa berprestasi mengharumkan nama sekolah di ajang OSN.', 3, CURRENT_DATE()),
(5, 'pelanggaran', 'Kedisiplinan', 'Terlambat Masuk Jam Pertama Sekolah (10 Menit)', 5, 'Peringatan lisan dan pembinaan tata tertib oleh guru piket.', 'Terlambat karena kendala perbaikan jalan di perjalanan.', 3, DATE_SUB(CURRENT_DATE(), INTERVAL 3 DAY));

DROP TABLE IF EXISTS `student_report_notes`;
CREATE TABLE `student_report_notes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `academic_year` VARCHAR(50) NOT NULL DEFAULT '2026/2027',
    `semester` VARCHAR(20) NOT NULL DEFAULT 'Ganjil',
    `homeroom_notes` TEXT DEFAULT NULL,
    `extracurricular` TEXT DEFAULT NULL,
    `decision_status` VARCHAR(50) NOT NULL DEFAULT 'belum_ditetapkan',
    `target_next_class` VARCHAR(50) DEFAULT NULL,
    `subject_descriptions` LONGTEXT DEFAULT NULL,
    `pkl_internship` LONGTEXT DEFAULT NULL,
    `ukk_vocational` LONGTEXT DEFAULT NULL,
    `created_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_student_report_period` (`student_id`, `academic_year`, `semester`),
    CONSTRAINT `fk_srn_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `student_report_notes` (`student_id`, `academic_year`, `semester`, `homeroom_notes`, `extracurricular`, `created_by`) VALUES
(5, '2026/2027', 'Ganjil', 'Ahmad menunjukkan ketekunan belajar dan dedikasi sains yang sangat memuaskan. Pertahankan konsistensi berdiskusi.', 'Pramuka (A - Sangat Aktif), Klub Robotika & Coding (A - Ketua Tim)', 3),
(6, '2026/2027', 'Ganjil', 'Rian memiliki kemampuan bernalar kritis yang menonjol dan berani mengemukakan argumen logis di kelas.', 'Pramuka (A), English Debate Club (A)', 3);

DROP TABLE IF EXISTS `student_report_finalizations`;
CREATE TABLE `student_report_finalizations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `academic_year` VARCHAR(50) NOT NULL,
    `semester` VARCHAR(20) NOT NULL,
    `status` ENUM('draft', 'final', 'locked') NOT NULL DEFAULT 'draft',
    `snapshot_json` LONGTEXT DEFAULT NULL,
    `average_score` DECIMAL(5,2) DEFAULT NULL,
    `finalized_by` INT DEFAULT NULL,
    `finalized_at` DATETIME DEFAULT NULL,
    `approved_by` INT DEFAULT NULL,
    `approved_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_report_finalization` (`student_id`, `academic_year`, `semester`),
    KEY `idx_report_final_status` (`status`),
    CONSTRAINT `fk_report_final_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 13. TABEL KEUANGAN, SPP & BUKU KAS (payment_types, student_bills, bill_payments, financial_expenses)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `payment_types`;
CREATE TABLE `payment_types` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `description` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `payment_types` (`id`, `name`, `amount`, `description`) VALUES
(1, 'SPP Bulanan Semester Ganjil', 350000.00, 'Iuran penyelenggaraan pendidikan rutin setiap bulan.'),
(2, 'Uang Kegiatan & Ekstrakurikuler', 150000.00, 'Iuran operasional perlombaan, seragam ekskul, dan kegiatan OSIS tahunan.'),
(3, 'Sumbangan Pengembangan Sarana Gedung', 500000.00, 'Biaya perawatan laboratorium digital dan multimedia sekolah.');

DROP TABLE IF EXISTS `student_bills`;
CREATE TABLE `student_bills` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `payment_type_id` INT DEFAULT NULL,
    `title` VARCHAR(200) NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `due_date` DATE NOT NULL,
    `month_period` VARCHAR(30) DEFAULT NULL,
    `academic_year` VARCHAR(30) DEFAULT '2026/2027',
    `status` ENUM('belum_lunas', 'menunggu_verifikasi', 'lunas') NOT NULL DEFAULT 'belum_lunas',
    `payment_channel` VARCHAR(50) DEFAULT NULL,
    `gateway_trx_id` VARCHAR(100) DEFAULT NULL,
    `va_number` VARCHAR(50) DEFAULT NULL,
    `paid_at` DATETIME DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_sb_student` (`student_id`),
    INDEX `idx_sb_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `student_bills` (`id`, `student_id`, `payment_type_id`, `title`, `amount`, `due_date`, `month_period`, `status`, `payment_channel`, `va_number`, `paid_at`, `notes`) VALUES
(1, 5, 1, 'SPP Bulanan - September 2026', 350000.00, '2026-09-10', 'September 2026', 'lunas', 'BCA Virtual Account', '9880123456780001', '2026-09-08 10:15:00', 'Lunas terverifikasi otomatis via Payment Gateway.'),
(2, 5, 1, 'SPP Bulanan - Oktober 2026', 350000.00, '2026-10-10', 'Oktober 2026', 'belum_lunas', NULL, NULL, NULL, 'Jatuh tempo tanggal 10 setiap bulan.'),
(3, 5, 2, 'Uang Kegiatan Siswa Ganjil 2026/2027', 150000.00, '2026-09-30', 'Semester Ganjil', 'lunas', 'Tunai Loket TU', NULL, '2026-09-12 11:20:00', 'Pembayaran langsung di loket Tata Usaha sekolah.');

DROP TABLE IF EXISTS `bill_payments`;
CREATE TABLE `bill_payments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `amount_paid` DECIMAL(12,2) NOT NULL,
    `payment_method` ENUM('transfer_bank', 'tunai', 'qris') NOT NULL DEFAULT 'transfer_bank',
    `payment_date` DATE NOT NULL,
    `proof_url` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('menunggu', 'diterima', 'ditolak') NOT NULL DEFAULT 'diterima',
    `notes` TEXT DEFAULT NULL,
    `verified_by` INT DEFAULT NULL,
    `verified_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_bp_bill` (`bill_id`),
    INDEX `idx_bp_student` (`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `bill_payments` (`id`, `bill_id`, `student_id`, `amount_paid`, `payment_method`, `payment_date`, `status`, `notes`, `verified_by`, `verified_at`) VALUES
(1, 1, 5, 350000.00, 'transfer_bank', '2026-09-08', 'diterima', 'Pembayaran via Virtual Account BCA terverifikasi otomatis.', 2, '2026-09-08 10:15:00'),
(2, 3, 5, 150000.00, 'tunai', '2026-09-12', 'diterima', 'Pembayaran tunai di loket Tata Usaha sekolah.', 2, '2026-09-12 11:20:00');

DROP TABLE IF EXISTS `financial_expenses`;
CREATE TABLE `financial_expenses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `expense_no` VARCHAR(50) NOT NULL UNIQUE,
    `category` VARCHAR(100) NOT NULL DEFAULT 'ATK & Operasional Kantor',
    `title` VARCHAR(200) NOT NULL,
    `expense_date` DATE NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `recipient` VARCHAR(150) DEFAULT NULL,
    `receipt_doc` VARCHAR(255) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `source_module` VARCHAR(50) DEFAULT 'manual',
    `source_ref_id` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `financial_expenses` (`expense_no`, `category`, `title`, `expense_date`, `amount`, `recipient`, `notes`, `recorded_by`) VALUES
('EXP-2026/09/001', 'ATK & Operasional Kantor', 'Belanja Kertas HVS F4/A4, Tinta Printer & Map Arsip TU', DATE_SUB(CURRENT_DATE(), INTERVAL 6 DAY), 680000.00, 'Toko Alat Tulis Grama Mandiri', 'Kebutuhan administrasi arsip dan formulir penilaian siswa.', 2),
('EXP-2026/09/002', 'Listrik & Internet', 'Pembayaran Tagihan Listrik PLN Pasca Bayar & Wi-Fi Fiber Gedung Sekolah', DATE_SUB(CURRENT_DATE(), INTERVAL 4 DAY), 1950000.00, 'PT PLN (Persero) & Telkom', 'Tagihan operasional periode pemakaian bulan berjalan.', 2),
('EXP-2026/09/003', 'Konsumsi & Rapat', 'Konsumsi Rapat Pleno Dewan Guru & Staf Tata Usaha', DATE_SUB(CURRENT_DATE(), INTERVAL 2 DAY), 450000.00, 'Katering Berkah Bersama', 'Snack dan konsumsi 30 guru & tenaga kependidikan.', 2);

-- -----------------------------------------------------------------------------
-- 14. TABEL PERPUSTAKAAN (library_books, library_loans, library_visitors, library_reservations, library_reviews, library_stock_opname, library_opname_items)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `library_books`;
CREATE TABLE `library_books` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `isbn` VARCHAR(50) DEFAULT NULL,
    `title` VARCHAR(200) NOT NULL,
    `author` VARCHAR(150) NOT NULL,
    `publisher` VARCHAR(150) DEFAULT NULL,
    `year` INT DEFAULT NULL,
    `category` VARCHAR(100) NOT NULL DEFAULT 'Umum',
    `stock_total` INT NOT NULL DEFAULT 1,
    `stock_available` INT NOT NULL DEFAULT 1,
    `shelf_location` VARCHAR(100) DEFAULT 'Rak A-1',
    `location_shelf` VARCHAR(100) DEFAULT 'Rak A-01',
    `ddc_code` VARCHAR(50) DEFAULT '000',
    `call_number` VARCHAR(50) DEFAULT NULL,
    `price` DECIMAL(10,2) NOT NULL DEFAULT 75000.00,
    `rating_avg` DECIMAL(3,2) DEFAULT 4.80,
    `rating_count` INT DEFAULT 1,
    `cover_image` VARCHAR(255) DEFAULT NULL,
    `ebook_file` VARCHAR(255) DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_lb_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_books` 
(`id`, `code`, `isbn`, `title`, `author`, `publisher`, `year`, `category`, `stock_total`, `stock_available`, `shelf_location`, `ddc_code`, `price`, `rating_avg`, `rating_count`, `description`) 
VALUES
(1, 'BK-001', '978-602-01-2345-1', 'Fisika Dasar untuk SMA/MA Kelas X', 'Prof. Bambang Subagyo', 'Erlangga', 2023, 'Sains & Teknologi', 10, 9, 'Rak Sains A-1', '530', 85000.00, 4.80, 5, 'Buku teks fisika kurikulum terbaru mencakup kinematika gerak, dinamika, dan energi.'),
(2, 'BK-002', '978-979-3062-79-2', 'Laskar Pelangi', 'Andrea Hirata', 'Bentang Pustaka', 2008, 'Novel & Sastra', 5, 5, 'Rak Sastra B-2', '813', 75000.00, 5.00, 8, 'Kisah inspiratif tentang 10 anak di Pulau Belitung yang gigih berjuang menuntut ilmu.'),
(3, 'BK-003', '978-979-22-3841-5', 'Kamus Lengkap Inggris - Indonesia', 'John M. Echols & Hassan Shadily', 'Gramedia Pustaka Utama', 2021, 'Referensi & Bahasa', 4, 3, 'Rak Referensi R-1', '423', 125000.00, 4.70, 3, 'Kamus standar acuan utama untuk pembelajaran bahasa Inggris di sekolah dan perguruan tinggi.'),
(4, 'BK-004', '978-979-407-123-4', 'Sejarah Perjuangan Kemerdekaan Indonesia', 'Dr. Nugroho Notosusanto', 'Balai Pustaka', 2019, 'IPS & Sejarah', 6, 6, 'Rak Sejarah C-1', '959', 90000.00, 4.60, 2, 'Rangkuman kronologis diplomasi dan revolusi fisik kemerdekaan Republik Indonesia 1945-1949.'),
(5, 'BK-005', '978-623-00-1122-3', 'Pemrograman Web Modern dengan PHP & MySQL', 'Dr. Budi Raharjo', 'Informatika Bandung', 2024, 'Teknologi & Komputer', 8, 8, 'Rak IT D-1', '005.1', 110000.00, 4.90, 6, 'Panduan aplikatif pembuatan aplikasi web interaktif enterprise menggunakan PHP 8+ dan PDO.');

DROP TABLE IF EXISTS `library_loans`;
CREATE TABLE `library_loans` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `book_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `borrow_date` DATE NOT NULL,
    `due_date` DATE NOT NULL,
    `return_date` DATE DEFAULT NULL,
    `fine_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `fine_status` ENUM('belum_dibayar', 'lunas', 'dibebaskan') DEFAULT 'belum_dibayar',
    `status` ENUM('dipinjam', 'kembali', 'hilang') NOT NULL DEFAULT 'dipinjam',
    `renewal_count` TINYINT NOT NULL DEFAULT 0,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_loan_book` FOREIGN KEY (`book_id`) REFERENCES `library_books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_loans` (`id`, `book_id`, `user_id`, `borrow_date`, `due_date`, `return_date`, `fine_amount`, `status`, `notes`) VALUES
(1, 1, 5, DATE_SUB(CURRENT_DATE(), INTERVAL 5 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 2 DAY), NULL, 0.00, 'dipinjam', 'Peminjaman untuk modul tugas kelompok Fisika.'),
(2, 3, 5, DATE_SUB(CURRENT_DATE(), INTERVAL 20 DAY), DATE_SUB(CURRENT_DATE(), INTERVAL 13 DAY), DATE_SUB(CURRENT_DATE(), INTERVAL 12 DAY), 0.00, 'kembali', 'Dikembalikan tepat waktu dalam kondisi fisik buku sangat baik.');

DROP TABLE IF EXISTS `library_visitors`;
CREATE TABLE `library_visitors` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT DEFAULT NULL,
    `name` VARCHAR(150) NOT NULL,
    `role` ENUM('siswa', 'guru', 'staf', 'umum') NOT NULL DEFAULT 'siswa',
    `identifier` VARCHAR(50) DEFAULT NULL,
    `class_name` VARCHAR(50) DEFAULT NULL,
    `gender` ENUM('L', 'P') DEFAULT NULL,
    `purpose` VARCHAR(150) NOT NULL DEFAULT 'Membaca / Belajar',
    `visit_date` DATE NOT NULL,
    `visit_time` TIME NOT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_visitors` (`user_id`, `name`, `role`, `identifier`, `class_name`, `gender`, `purpose`, `visit_date`, `visit_time`, `notes`) VALUES
(5, 'Ahmad Fauzi', 'siswa', '0081234567', 'X MIPA 1', 'L', 'Membaca Buku / Majalah', CURRENT_DATE(), '08:30:00', 'Membaca buku referensi fisika kinematika.'),
(6, 'Rian Pratama', 'siswa', '0081234568', 'X MIPA 1', 'L', 'Mengerjakan Tugas / Belajar Mandiri', CURRENT_DATE(), '09:15:00', 'Mengerjakan soal matematika kuadrat.'),
(3, 'Dewi Lestari, M.Pd', 'guru', '198503152010012018', 'Dewan Guru', 'P', 'Peminjaman / Pengembalian Buku', CURRENT_DATE(), '10:00:00', 'Meminjam buku ajar kurikulum baru.'),
(NULL, 'Hendra Wijaya', 'umum', 'Wali Murid', 'Umum', 'L', 'Kunjungan Perpustakaan', CURRENT_DATE(), '10:45:00', 'Melihat fasilitas pojok baca digital.');

DROP TABLE IF EXISTS `library_reservations`;
CREATE TABLE `library_reservations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `book_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `reservation_date` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `expiry_date` DATE NOT NULL,
    `status` ENUM('menunggu', 'disiapkan', 'selesai', 'dibatalkan', 'kedaluwarsa') NOT NULL DEFAULT 'menunggu',
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_res_book` FOREIGN KEY (`book_id`) REFERENCES `library_books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_reservations` (`book_id`, `user_id`, `expiry_date`, `status`, `notes`) VALUES
(5, 5, DATE_ADD(CURRENT_DATE(), INTERVAL 3 DAY), 'menunggu', 'Booking buku pemrograman web untuk praktikum ekstrakurikuler coding.');

DROP TABLE IF EXISTS `library_reviews`;
CREATE TABLE `library_reviews` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `book_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `rating` TINYINT NOT NULL DEFAULT 5,
    `review_text` TEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_book_user_rev` (`book_id`, `user_id`),
    CONSTRAINT `fk_lrev_book` FOREIGN KEY (`book_id`) REFERENCES `library_books` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_lrev_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_reviews` (`book_id`, `user_id`, `rating`, `review_text`) VALUES
(1, 5, 5, 'Buku fisika ini sangat mudah dipahami karena dilengkapi diagram warna dan contoh soal aplikatif.'),
(2, 5, 5, 'Novel yang sangat menggugah semangat belajar anak muda.');

DROP TABLE IF EXISTS `library_stock_opname`;
CREATE TABLE `library_stock_opname` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `opname_code` VARCHAR(50) NOT NULL UNIQUE,
    `title` VARCHAR(200) NOT NULL,
    `status` ENUM('berjalan', 'selesai') NOT NULL DEFAULT 'selesai',
    `started_by` INT NOT NULL,
    `completed_at` DATETIME DEFAULT NULL,
    `total_expected` INT DEFAULT 33,
    `total_scanned` INT DEFAULT 33,
    `total_matched` INT DEFAULT 33,
    `total_missing` INT DEFAULT 0,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_stock_opname` (`opname_code`, `title`, `status`, `started_by`, `completed_at`, `total_expected`, `total_scanned`, `total_matched`, `total_missing`, `notes`) VALUES
('SO-2026-09', 'Stock Opname Triwulan III Koleksi Buku Perpustakaan', 'selesai', 2, NOW(), 33, 33, 33, 0, 'Seluruh buku fisik pada rak referensi dan sains cocok dengan barcode sistem.');

DROP TABLE IF EXISTS `library_opname_items`;
CREATE TABLE `library_opname_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `opname_id` INT NOT NULL,
    `book_id` INT NOT NULL,
    `scanned_at` DATETIME NOT NULL,
    `scanned_by` INT NOT NULL,
    `status` ENUM('cocok', 'salah_rak', 'rusak') DEFAULT 'cocok',
    `notes` VARCHAR(255) DEFAULT NULL,
    UNIQUE KEY `uk_opname_book` (`opname_id`, `book_id`),
    CONSTRAINT `fk_loi_opname` FOREIGN KEY (`opname_id`) REFERENCES `library_stock_opname` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_loi_book` FOREIGN KEY (`book_id`) REFERENCES `library_books` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `library_opname_items` (`opname_id`, `book_id`, `scanned_at`, `scanned_by`, `status`, `notes`) VALUES
(1, 1, NOW(), 2, 'cocok', 'Kondisi mulus di rak Sains A-1'),
(1, 2, NOW(), 2, 'cocok', 'Kondisi baik di rak Sastra B-2'),
(1, 3, NOW(), 2, 'cocok', 'Kondisi baik di rak Referensi R-1');

-- -----------------------------------------------------------------------------
-- 15. TABEL BERITA & ARTIKEL (news)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `news`;
CREATE TABLE `news` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `slug` VARCHAR(255) NOT NULL UNIQUE,
    `excerpt` TEXT DEFAULT NULL,
    `content` LONGTEXT NOT NULL,
    `category` ENUM('kegiatan', 'prestasi', 'akademik', 'artikel', 'fasilitas', 'umum') NOT NULL DEFAULT 'kegiatan',
    `thumbnail` VARCHAR(255) DEFAULT NULL,
    `book_id` INT DEFAULT NULL,
    `event_id` INT DEFAULT NULL,
    `counseling_id` INT DEFAULT NULL,
    `author_id` INT NOT NULL,
    `status` ENUM('draft', 'pending', 'published', 'rejected') NOT NULL DEFAULT 'draft',
    `approved_by` INT DEFAULT NULL,
    `approved_at` DATETIME DEFAULT NULL,
    `rejection_note` TEXT DEFAULT NULL,
    `views` INT NOT NULL DEFAULT 0,
    `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
    `published_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_news_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `news` (`id`, `title`, `slug`, `excerpt`, `content`, `category`, `author_id`, `status`, `approved_by`, `approved_at`, `views`, `is_featured`, `published_at`) VALUES
(1, 'Siswa SMA Bina Bangsa Raih Medali Emas Olimpiade Sains Nasional (OSN) 2026', 'siswa-sma-bina-bangsa-raih-medali-emas-olimpiade-sains-nasional-osn-2026', 'Kabar membanggakan datang dari kontingen sains sekolah yang sukses meraih prestasi tertinggi di tingkat nasional.', '<p>Civitas akademika SMA Bina Bangsa kembali menorehkan prestasi gemilang di kancah nasional. Siswa perwakilan sekolah berhasil meraih <strong>Medali Emas</strong> pada ajang <em>Olimpiade Sains Nasional (OSN) 2026</em> bidang Matematika dan Informatika.</p><p>Kepala Sekolah menyampaikan rasa syukur dan apresiasi setinggi-tingginya kepada para siswa pembina dan bapak/ibu guru yang telah mendedikasikan waktu dalam program pembinaan intensif.</p>', 'prestasi', 3, 'published', 1, NOW(), 158, 1, NOW()),
(2, 'Pentas Seni & Budaya Nusantara Meriahkan Perayaan Bulan Bahasa', 'pentas-seni-budaya-nusantara-meriahkan-perayaan-bulan-bahasa', 'Ratusan siswa menampilkan karya seni tari tradisi, teater sastra, dan pameran literasi kreatif di panggung terbuka sekolah.', '<p>Suasana semarak dan penuh warna menghiasi halaman utama sekolah dalam perhelatan <strong>Pentas Seni & Budaya Nusantara</strong>. Kegiatan tahunan ini diselenggarakan dalam rangka memperingati Bulan Bahasa dan Sastra Nasional.</p>', 'kegiatan', 2, 'published', 1, NOW(), 94, 1, NOW()),
(3, 'Workshop Inovasi Pembelajaran Berbasis AI untuk Guru dan Pendidik', 'workshop-inovasi-pembelajaran-berbasis-ai-untuk-guru-dan-pendidik', 'Pelatihan pemanfaatan teknologi kecerdasan buatan etis guna menyusun bahan ajar adaptif dan asesmen interaktif.', '<p>Sebagai langkah mempercepat transformasi digital sekolah, diselenggarakan workshop bertajuk <strong>Pemanfaatan Etis Kecerdasan Buatan (AI) dalam Desain Pembelajaran Berdiferensiasi</strong> yang diikuti oleh dewan guru.</p>', 'akademik', 1, 'published', 1, NOW(), 72, 0, NOW());

-- -----------------------------------------------------------------------------
-- 16. TABEL PERSURATAN & TATA USAHA (mail_archives, official_letter_number_logs, official_travel_orders, service_requests, school_visitors)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `mail_archives`;
CREATE TABLE `mail_archives` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `mail_type` ENUM('masuk', 'keluar') NOT NULL DEFAULT 'masuk',
    `agenda_no` VARCHAR(50) NOT NULL,
    `reference_no` VARCHAR(100) NOT NULL,
    `sender_or_recipient` VARCHAR(200) NOT NULL,
    `mail_date` DATE NOT NULL,
    `received_or_sent_date` DATE NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `disposition_instruction` TEXT DEFAULT NULL,
    `disposition_target` VARCHAR(150) DEFAULT NULL,
    `disposition_target_id` INT DEFAULT NULL,
    `disposition_due_date` DATE DEFAULT NULL,
    `previous_reference_no` VARCHAR(150) DEFAULT NULL,
    `letter_number_updated_at` DATETIME DEFAULT NULL,
    `attachment_file` VARCHAR(255) DEFAULT NULL,
    `source_request_id` INT DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `mail_archives` 
(`mail_type`, `agenda_no`, `reference_no`, `sender_or_recipient`, `mail_date`, `received_or_sent_date`, `subject`, `description`, `disposition_instruction`, `disposition_target`, `recorded_by`)
VALUES
('masuk', 'AG-IN/2026/09/001', '420/1254/Disdik/IX/2026', 'Dinas Pendidikan Provinsi DKI Jakarta', DATE_SUB(CURRENT_DATE(), INTERVAL 4 DAY), DATE_SUB(CURRENT_DATE(), INTERVAL 3 DAY), 'Sosialisasi Program Indonesia Pintar (PIP) Fase 2', 'Undangan sosialisasi pencairan dana bantuan siswa PIP di Aula Dinas Pendidikan.', 'Hadiri dan siapkan data nominasi siswa penerima PIP.', 'Staf Kesiswaan & Kurikulum', 2),
('masuk', 'AG-IN/2026/09/002', '440/Pusk-KB/089/2026', 'Puskesmas Kecamatan Kebayoran Baru', DATE_SUB(CURRENT_DATE(), INTERVAL 2 DAY), DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), 'Jadwal Skrining Kesehatan Berkala Siswa', 'Pemberitahuan tim medis puskesmas untuk pemeriksaan kesehatan berkala peserta didik.', 'Koordinasikan jadwal dengan wali kelas dan UKS.', 'Pembina UKS & Tata Usaha', 2),
('keluar', 'AG-OUT/2026/09/001', '421.3/089/SMA-BBN/IX/2026', 'Kepala Balai Penjaminan Mutu Pendidikan (BPMP)', CURRENT_DATE(), CURRENT_DATE(), 'Pengantar Laporan Pemutakhiran Data Dapodik Ganjil', 'Penyampaian berkas rekap data pokok kesiswaan dan rombongan belajar tahun 2026/2027.', NULL, NULL, 2);

DROP TABLE IF EXISTS `official_letter_number_logs`;
CREATE TABLE `official_letter_number_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `module_type` VARCHAR(50) NOT NULL,
    `document_id` INT NOT NULL,
    `document_title` VARCHAR(255) NULL,
    `recipient_name` VARCHAR(200) NULL,
    `old_letter_number` VARCHAR(150) NOT NULL,
    `new_letter_number` VARCHAR(150) NOT NULL,
    `change_reason` TEXT NULL,
    `changed_by` INT NOT NULL,
    `changed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_lookup_old` (`old_letter_number`),
    INDEX `idx_lookup_new` (`new_letter_number`),
    INDEX `idx_doc` (`module_type`, `document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `official_letter_number_logs` (`module_type`, `document_id`, `document_title`, `recipient_name`, `old_letter_number`, `new_letter_number`, `change_reason`, `changed_by`) VALUES
('service_request', 1, 'Surat Keterangan Siswa Aktif', 'Ahmad Fauzi', '421.3/DRAFT/001', '421.3/014/SMA-BBN/IX/2026', 'Penomoran surat resmi diterbitkan oleh Tata Usaha', 2);

DROP TABLE IF EXISTS `official_travel_orders`;
CREATE TABLE `official_travel_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sppd_number` VARCHAR(100) NOT NULL UNIQUE,
    `st_number` VARCHAR(100) NULL,
    `employee_id` INT NOT NULL,
    `assigned_by_name` VARCHAR(150) NULL,
    `assigned_by_nip` VARCHAR(50) NULL,
    `purpose` TEXT NOT NULL,
    `transport_type` VARCHAR(100) DEFAULT 'Kendaraan Umum / Dinas',
    `origin` VARCHAR(100) DEFAULT 'Sekolah',
    `destination` VARCHAR(255) NOT NULL,
    `departure_date` DATE NOT NULL,
    `return_date` DATE NOT NULL,
    `duration_days` INT DEFAULT 1,
    `budget_source` VARCHAR(150) DEFAULT 'BOS Reguler',
    `daily_allowance` DECIMAL(12,2) DEFAULT 150000.00,
    `transport_cost` DECIMAL(12,2) DEFAULT 100000.00,
    `lodging_cost` DECIMAL(12,2) DEFAULT 0.00,
    `other_cost` DECIMAL(12,2) DEFAULT 0.00,
    `total_cost` DECIMAL(12,2) DEFAULT 250000.00,
    `notes` TEXT NULL,
    `previous_sppd_number` VARCHAR(150) DEFAULT NULL,
    `letter_number_updated_at` DATETIME DEFAULT NULL,
    `status` ENUM('draft', 'disetujui', 'selesai', 'dibatalkan') DEFAULT 'disetujui',
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `official_travel_orders` 
(`sppd_number`, `st_number`, `employee_id`, `assigned_by_name`, `assigned_by_nip`, `purpose`, `destination`, `departure_date`, `return_date`, `duration_days`, `total_cost`, `status`, `created_by`)
VALUES
('090/SPPD/SMA-BBN/IX/2026', '800/ST/089/2026', 3, 'Dr. H. Bambang Sudirman, M.Pd', '197508121999031002', 'Mendampingi kontingen siswa pada babak final Olimpiade Sains Matematika Kota', 'Pusat Kebudayaan & Sains Kota Jakarta', CURRENT_DATE(), CURRENT_DATE(), 1, 250000.00, 'disetujui', 2);

DROP TABLE IF EXISTS `service_requests`;
CREATE TABLE `service_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `request_type` VARCHAR(100) NOT NULL,
    `letter_number` VARCHAR(150) DEFAULT NULL,
    `previous_letter_number` VARCHAR(150) DEFAULT NULL,
    `letter_number_updated_at` DATETIME DEFAULT NULL,
    `target_date` DATE DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `attachment_url` VARCHAR(255) DEFAULT NULL,
    `recipient_name` VARCHAR(200) DEFAULT NULL,
    `recipient_organization` VARCHAR(200) DEFAULT NULL,
    `recipient_address` TEXT DEFAULT NULL,
    `document_data_json` LONGTEXT DEFAULT NULL,
    `rejection_notes` TEXT DEFAULT NULL,
    `status` ENUM('menunggu', 'diproses', 'selesai', 'ditolak', 'dibatalkan') NOT NULL DEFAULT 'menunggu',
    `processed_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_requests_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `service_requests` (`id`, `user_id`, `request_type`, `letter_number`, `notes`, `status`, `processed_by`) VALUES
(1, 5, 'Surat Keterangan Aktif Siswa', '421.3/014/SMA-BBN/IX/2026', 'Untuk pengajuan beasiswa prestasi dan pembaruan berkas asuransi keluarga.', 'selesai', 2),
(2, 4, 'Surat Izin Dispensasi Acara Keluarga', NULL, 'Izin mendampingi ananda menghadiri acara keluarga penting selama 2 hari.', 'selesai', 2);

DROP TABLE IF EXISTS `school_visitors`;
CREATE TABLE `school_visitors` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `guest_name` VARCHAR(150) NOT NULL,
    `institution` VARCHAR(200) NOT NULL,
    `phone` VARCHAR(30) DEFAULT NULL,
    `email` VARCHAR(100) DEFAULT NULL,
    `purpose` TEXT NOT NULL,
    `meet_with` VARCHAR(150) NOT NULL,
    `guest_type` ENUM('kedinasan', 'orang_tua', 'umum', 'kurir_vendor') NOT NULL DEFAULT 'kedinasan',
    `id_card_number` VARCHAR(50) DEFAULT NULL,
    `vehicle_number` VARCHAR(30) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `visit_date` DATE NOT NULL,
    `visit_time` TIME NOT NULL,
    `checkout_time` TIME DEFAULT NULL,
    `status` ENUM('aktif', 'selesai') NOT NULL DEFAULT 'aktif',
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_sv_date` (`visit_date`),
    INDEX `idx_sv_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `school_visitors` 
(`guest_name`, `institution`, `phone`, `email`, `purpose`, `meet_with`, `guest_type`, `visit_date`, `visit_time`, `checkout_time`, `status`, `recorded_by`)
VALUES
('Drs. Suryanto, M.M.', 'Pengawas Bina Dinas Pendidikan Wilayah I', '081198765432', 'suryanto@disdik.go.id', 'Monitoring dan Supervisi Keterlaksanaan Asesmen Kurikulum Merdeka', 'Kepala Sekolah & Tim Kurikulum', 'kedinasan', CURRENT_DATE(), '08:45:00', '11:30:00', 'selesai', 2),
('Ir. Bambang Trihatmojo', 'PT Telkom Regional Jakarta', '081298112233', 'bambang.tri@telkom.co.id', 'Pemeriksaan berkala bandwidth dedicated dan router fiber optik sekolah', 'Staf IT / TU', 'kurir_vendor', CURRENT_DATE(), '10:00:00', NULL, 'aktif', 2);

-- -----------------------------------------------------------------------------
-- 17. TABEL SARANA & PRASARANA (inventory_items, inventory_loans, facility_maintenance_tickets, inventory_consumables, inventory_consumable_logs)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `inventory_items`;
CREATE TABLE `inventory_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `item_code` VARCHAR(50) NOT NULL UNIQUE,
    `item_name` VARCHAR(150) NOT NULL,
    `category` VARCHAR(100) NOT NULL DEFAULT 'Elektronik',
    `room_location` VARCHAR(100) NOT NULL DEFAULT 'Ruang Lab Komputer',
    `condition_status` ENUM('baik', 'rusak_ringan', 'rusak_berat') NOT NULL DEFAULT 'baik',
    `quantity` INT NOT NULL DEFAULT 1,
    `unit` VARCHAR(30) NOT NULL DEFAULT 'Unit',
    `funding_source` VARCHAR(100) DEFAULT 'BOS',
    `purchase_year` INT DEFAULT 2026,
    `purchase_cost` DECIMAL(12,2) DEFAULT 0.00,
    `notes` TEXT DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `inventory_items` (`id`, `item_code`, `item_name`, `category`, `room_location`, `condition_status`, `quantity`, `unit`, `funding_source`, `purchase_year`, `purchase_cost`, `notes`, `recorded_by`) VALUES
(1, 'INV-2026-001', 'Proyektor Epson EB-X500 3600 Lumens', 'Elektronik & Multimedia', 'Ruang Multimedia / R. Guru', 'baik', 4, 'Unit', 'BOS Reguler', 2026, 6500000.00, 'Dapat dipinjam guru untuk presentasi KBM.', 2),
(2, 'INV-2026-002', 'Laptop Lenovo ThinkPad L14 Gen 4', 'Elektronik & Multimedia', 'Laboratorium Komputer', 'baik', 30, 'Unit', 'DAK Fisik', 2026, 11200000.00, 'Unit client ujian CBT dan praktikum siswa.', 2),
(3, 'INV-2026-003', 'Mikroskop Binokuler Olympus CX23', 'Alat Peraga Lab IPA', 'Laboratorium Biologi', 'baik', 8, 'Set', 'BOS Kinerja', 2025, 14500000.00, 'Lengkap dengan lensa okuler dan preparat awetan.', 2);

DROP TABLE IF EXISTS `inventory_loans`;
CREATE TABLE `inventory_loans` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `item_id` INT NOT NULL,
    `borrower_name` VARCHAR(150) NOT NULL,
    `borrower_role` VARCHAR(50) NOT NULL DEFAULT 'guru',
    `borrower_phone` VARCHAR(30) DEFAULT NULL,
    `user_id` INT DEFAULT NULL,
    `borrow_date` DATE NOT NULL,
    `expected_return_date` DATE NOT NULL,
    `actual_return_date` DATE DEFAULT NULL,
    `status` ENUM('menunggu', 'disetujui', 'dipinjam', 'kembali', 'ditolak') NOT NULL DEFAULT 'dipinjam',
    `purpose` VARCHAR(255) NOT NULL,
    `notes` TEXT DEFAULT NULL,
    `approval_notes` TEXT DEFAULT NULL,
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_inv_loan_item` FOREIGN KEY (`item_id`) REFERENCES `inventory_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `inventory_loans` (`item_id`, `borrower_name`, `borrower_role`, `borrower_phone`, `borrow_date`, `expected_return_date`, `status`, `purpose`, `recorded_by`) VALUES
(1, 'Dewi Lestari, M.Pd', 'guru', '081234567892', CURRENT_DATE(), DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY), 'dipinjam', 'Media tayang pembelajaran fungsi kuadrat di kelas X MIPA 1', 2);

DROP TABLE IF EXISTS `facility_maintenance_tickets`;
CREATE TABLE `facility_maintenance_tickets` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ticket_code` VARCHAR(50) NOT NULL UNIQUE,
    `reporter_id` INT NOT NULL,
    `location` VARCHAR(150) NOT NULL,
    `facility_name` VARCHAR(150) NOT NULL,
    `urgency` ENUM('rendah', 'sedang', 'tinggi', 'darurat') NOT NULL DEFAULT 'sedang',
    `damage_description` TEXT NOT NULL,
    `photo_url` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('menunggu', 'diverifikasi', 'dalam_pengerjaan', 'selesai', 'ditolak') NOT NULL DEFAULT 'selesai',
    `technician_name` VARCHAR(100) DEFAULT NULL,
    `action_taken` TEXT DEFAULT NULL,
    `repair_cost` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `completed_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `facility_maintenance_tickets` 
(`ticket_code`, `reporter_id`, `location`, `facility_name`, `urgency`, `damage_description`, `status`, `technician_name`, `action_taken`, `repair_cost`, `completed_at`)
VALUES
('TCK-202609-001', 3, 'Laboratorium Komputer Lt. 2', 'AC Split 2 PK Panasonic', 'tinggi', 'Pendingin ruangan tidak mengeluarkan hawa dingin dan terdengar bunyi berisik.', 'selesai', 'Pak Slamet (Teknisi AC)', 'Pembersihan evaporator, cuci outdoor unit dan pengisian freon R32.', 250000.00, NOW()),
('TCK-202609-002', 2, 'Ruang Kelas X MIPA 1', 'Kunci Pintu & Engsel Jendela', 'sedang', 'Engsel jendela longgar saat terkena angin kencang.', 'diverifikasi', 'Teknisi Sekolah', 'Pemeriksaan awal dan persiapan penggantian baut engsel.', 0.00, NULL);

DROP TABLE IF EXISTS `inventory_consumables`;
CREATE TABLE `inventory_consumables` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `item_code` VARCHAR(50) NOT NULL UNIQUE,
    `item_name` VARCHAR(150) NOT NULL,
    `category` ENUM('Kertas & Map', 'Tinta & Toner', 'Alat Tulis', 'Bahan Praktik & Lab', 'Alat Kebersihan', 'Lainnya') NOT NULL DEFAULT 'Alat Tulis',
    `unit` VARCHAR(30) NOT NULL DEFAULT 'Pcs',
    `current_stock` INT NOT NULL DEFAULT 0,
    `min_stock` INT NOT NULL DEFAULT 5,
    `storage_location` VARCHAR(100) NOT NULL DEFAULT 'Gudang TU',
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `inventory_consumables` (`item_code`, `item_name`, `category`, `unit`, `current_stock`, `min_stock`, `storage_location`, `unit_price`) VALUES
('BHP-001', 'Kertas HVS PaperOne A4 75gsm', 'Kertas & Map', 'Rim', 45, 10, 'Lemari Arsip TU Lt. 1', 52000.00),
('BHP-002', 'Kertas HVS PaperOne F4 75gsm', 'Kertas & Map', 'Rim', 38, 10, 'Lemari Arsip TU Lt. 1', 56000.00),
('BHP-003', 'Tinta Printer Epson 003 Hitam Original', 'Tinta & Toner', 'Botol', 12, 4, 'Ruang Server & Printer TU', 95000.00),
('BHP-004', 'Spidol Boardmarker Snowman Hitam', 'Alat Tulis', 'Lusin', 20, 5, 'Loker Guru Gedung B', 85000.00),
('BHP-005', 'Alkohol Medis 70% Steril 1 Liter', 'Bahan Praktik & Lab', 'Botol', 8, 3, 'Lab Biologi & Ruang UKS', 35000.00);

DROP TABLE IF EXISTS `inventory_consumable_logs`;
CREATE TABLE `inventory_consumable_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `consumable_id` INT NOT NULL,
    `type` ENUM('masuk', 'keluar') NOT NULL,
    `quantity` INT NOT NULL,
    `recipient_name` VARCHAR(150) DEFAULT NULL,
    `recipient_unit` VARCHAR(100) DEFAULT NULL,
    `purpose` TEXT DEFAULT NULL,
    `log_date` DATE NOT NULL,
    `recorded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `inventory_consumable_logs` (`consumable_id`, `type`, `quantity`, `recipient_name`, `recipient_unit`, `purpose`, `log_date`, `recorded_by`) VALUES
(1, 'masuk', 50, 'CV Sumber Kertas Mandiri', 'Gudang Logistik', 'Pengadaan bahan cetak administrasi dan bank soal semester ganjil', DATE_SUB(CURRENT_DATE(), INTERVAL 5 DAY), 2),
(1, 'keluar', 5, 'Dewi Lestari, M.Pd', 'Dewan Guru', 'Cetak modul ajar mandiri dan LKPD Matematika', CURRENT_DATE(), 2),
(4, 'keluar', 2, 'Staf Kurikulum', 'Ruang Guru', 'Distribusi spidol papan tulis kelas X dan XI', CURRENT_DATE(), 2);

-- -----------------------------------------------------------------------------
-- 18. TABEL JURNAL, PERANGKAT AJAR & PAYROLL GURU (teaching_journals, curriculum_documents, teacher_payrolls, academic_promotion_logs)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `learning_materials`;
CREATE TABLE `learning_materials` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `subject` VARCHAR(100) NOT NULL,
    `class_id` INT DEFAULT NULL,
    `teacher_id` INT NOT NULL,
    `description` TEXT DEFAULT NULL,
    `file_url` VARCHAR(255) DEFAULT NULL,
    `link_url` VARCHAR(255) DEFAULT NULL,
    `file_type` VARCHAR(50) DEFAULT 'document',
    `download_count` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `learning_materials` (`title`, `subject`, `class_id`, `teacher_id`, `description`, `file_url`, `link_url`, `file_type`, `download_count`) VALUES
('Modul Mandiri Aljabar & Fungsi Kuadrat Lengkap', 'Matematika', 1, 3, 'Bahan ajar materi fungsi kuadrat, grafik parabola, dan latihan soal persiapan UTS.', NULL, 'https://drive.google.com', 'document', 14),
('Video Pembelajaran: Dinamika Gerak & Hukum II Newton', 'Fisika', 1, 3, 'Penjelasan konsep gaya dan percepatan benda beserta fenomena sehari-hari.', NULL, 'https://www.youtube.com/watch?v=kKKM8Y-u7ds', 'video', 28),
('Slide Presentasi Struktur Teks Eksplanasi & Debat', 'Bahasa Indonesia', 1, 3, 'Panduan menyusun argumen dalam debat ilmiah dan struktur teks negosiasi.', NULL, 'https://drive.google.com', 'document', 19);

DROP TABLE IF EXISTS `teaching_journals`;
CREATE TABLE `teaching_journals` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `teacher_id` INT NOT NULL,
    `class_id` INT NOT NULL,
    `subject_id` INT DEFAULT NULL,
    `subject_name` VARCHAR(100) NOT NULL,
    `date` DATE NOT NULL,
    `start_time` TIME NOT NULL,
    `end_time` TIME NOT NULL,
    `topic` VARCHAR(255) NOT NULL,
    `competency_notes` TEXT DEFAULT NULL,
    `student_attendance_summary` VARCHAR(150) DEFAULT NULL,
    `class_condition_notes` TEXT DEFAULT NULL,
    `status` ENUM('terlaksana', 'inval', 'kendala') NOT NULL DEFAULT 'terlaksana',
    `substitute_teacher_id` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_journal_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_journal_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `teaching_journals` (`teacher_id`, `class_id`, `subject_name`, `date`, `start_time`, `end_time`, `topic`, `competency_notes`, `student_attendance_summary`, `class_condition_notes`, `status`) VALUES
(3, 1, 'Matematika Wajib', CURRENT_DATE(), '07:30:00', '09:00:00', 'Penyelesaian Sistem Persamaan Linier Tiga Variabel (SPLTV)', 'Siswa mampu menentukan himpunan penyelesaian dengan metode eliminasi-substitusi gabungan.', 'Hadir: 35, Izin: 1, Sakit: 0, Alpa: 0', 'KBM berjalan interaktif dan kondusif, seluruh siswa aktif berdiskusi.', 'terlaksana'),
(3, 2, 'Matematika Peminatan', DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), '09:15:00', '10:45:00', 'Persamaan Trigonometri Dasar Sinus dan Cosinus', 'Pemahaman konsep kuadran dan rumus sudut berelasi dalam lingkaran satuan.', 'Hadir: 34, Izin: 0, Sakit: 1, Alpa: 0', 'Siswa antusias mengerjakan latihan mandiri di papan tulis.', 'terlaksana');

DROP TABLE IF EXISTS `curriculum_documents`;
CREATE TABLE `curriculum_documents` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `teacher_id` INT NOT NULL,
    `subject_name` VARCHAR(100) NOT NULL,
    `grade_level` VARCHAR(20) NOT NULL DEFAULT '10',
    `academic_year` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `semester` ENUM('Ganjil', 'Genap') NOT NULL DEFAULT 'Ganjil',
    `doc_type` ENUM('modul_ajar', 'rpp', 'silabus', 'prota', 'promes', 'kktp', 'lainnya') NOT NULL DEFAULT 'modul_ajar',
    `title` VARCHAR(200) NOT NULL,
    `file_url` VARCHAR(255) DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `status` ENUM('draft', 'diajukan', 'disetujui', 'revisi') NOT NULL DEFAULT 'draft',
    `reviewed_by` INT DEFAULT NULL,
    `review_notes` TEXT DEFAULT NULL,
    `reviewed_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_curriculum_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `curriculum_documents` (`teacher_id`, `subject_name`, `grade_level`, `academic_year`, `semester`, `doc_type`, `title`, `description`, `status`, `reviewed_by`, `review_notes`, `reviewed_at`) VALUES
(3, 'Matematika', '10', '2026/2027', 'Ganjil', 'modul_ajar', 'Modul Ajar SPLTV Berbasis Pembelajaran Saintifik', 'Modul ajar lengkap dengan lembar kerja peserta didik (LKPD) dan rubrik asesmen formatif.', 'disetujui', 1, 'Komponen asesmen dan langkah KBM sudah sesuai standar Kurikulum Merdeka.', NOW()),
(3, 'Matematika', '10', '2026/2027', 'Ganjil', 'silabus', 'Alur Tujuan Pembelajaran (ATP) Matematika Fase E', 'Peta alur tujuan pembelajaran dan capaian kompetensi semester ganjil dan genap.', 'diajukan', NULL, NULL, NULL);

DROP TABLE IF EXISTS `teacher_payrolls`;
CREATE TABLE `teacher_payrolls` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `payroll_code` VARCHAR(50) NOT NULL UNIQUE,
    `teacher_id` INT NOT NULL,
    `month_period` VARCHAR(30) NOT NULL,
    `base_salary` DECIMAL(12,2) NOT NULL DEFAULT 3000000.00,
    `position_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `teaching_hours` INT NOT NULL DEFAULT 0,
    `teaching_rate_per_hour` DECIMAL(12,2) NOT NULL DEFAULT 50000.00,
    `total_teaching_honor` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `attendance_deductions` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `net_salary` DECIMAL(12,2) NOT NULL DEFAULT 3000000.00,
    `payment_date` DATE DEFAULT NULL,
    `status` ENUM('draft', 'disetujui', 'dibayar') NOT NULL DEFAULT 'draft',
    `payment_method` VARCHAR(50) DEFAULT 'Transfer Bank',
    `notes` TEXT DEFAULT NULL,
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_teacher_payroll_month` (`teacher_id`, `month_period`),
    CONSTRAINT `fk_payroll_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `teacher_payrolls` (`payroll_code`, `teacher_id`, `month_period`, `base_salary`, `position_allowance`, `teaching_hours`, `teaching_rate_per_hour`, `total_teaching_honor`, `attendance_deductions`, `net_salary`, `payment_date`, `status`, `payment_method`, `notes`, `created_by`) VALUES
('PAY-202609-001', 3, 'September 2026', 3200000.00, 500000.00, 48, 50000.00, 2400000.00, 0.00, 6100000.00, '2026-09-25', 'dibayar', 'Transfer Bank BNI', 'Gaji pokok + Tunjangan Wali Kelas X MIPA 1 + Honor KBM 48 JP.', 1);

DROP TABLE IF EXISTS `academic_promotion_logs`;
CREATE TABLE `academic_promotion_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `action_type` ENUM('promotion', 'graduation') NOT NULL DEFAULT 'promotion',
    `from_class` VARCHAR(50) DEFAULT NULL,
    `to_class` VARCHAR(50) DEFAULT NULL,
    `academic_year` VARCHAR(20) NOT NULL,
    `students_count` INT NOT NULL DEFAULT 0,
    `promoted_count` INT NOT NULL DEFAULT 0,
    `retained_count` INT NOT NULL DEFAULT 0,
    `executed_by` INT NOT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `academic_promotion_logs` (`action_type`, `from_class`, `to_class`, `academic_year`, `students_count`, `promoted_count`, `retained_count`, `executed_by`, `notes`) VALUES
('promotion', 'X MIPA 1', 'XI MIPA 1', '2025/2026', 36, 36, 0, 1, 'Kenaikan kelas reguler berdasarkan rapat pleno dewan guru akhir tahun ajaran.');

-- -----------------------------------------------------------------------------
-- 19. TABEL PPDB ONLINE (ppdb_registrations)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `ppdb_registrations`;
CREATE TABLE `ppdb_registrations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `registration_no` VARCHAR(50) NOT NULL UNIQUE,
    `full_name` VARCHAR(150) NOT NULL,
    `nisn` VARCHAR(20) NOT NULL,
    `nik` VARCHAR(30) DEFAULT NULL,
    `gender` ENUM('L', 'P') NOT NULL,
    `birth_place` VARCHAR(100) NOT NULL,
    `birth_date` DATE NOT NULL,
    `religion` VARCHAR(50) DEFAULT 'Islam',
    `phone` VARCHAR(30) NOT NULL,
    `email` VARCHAR(100) NOT NULL,
    `address` TEXT NOT NULL,
    `previous_school` VARCHAR(150) NOT NULL,
    `chosen_major` VARCHAR(100) NOT NULL DEFAULT 'Umum',
    `track_type` ENUM('reguler', 'zonasi', 'prestasi', 'afirmasi') NOT NULL DEFAULT 'reguler',
    `distance_km` DECIMAL(6,2) DEFAULT NULL,
    `achievement_desc` VARCHAR(255) DEFAULT NULL,
    `achievement_level` ENUM('sekolah', 'kecamatan', 'kabupaten', 'provinsi', 'nasional', 'internasional') DEFAULT NULL,
    `affirmation_no` VARCHAR(50) DEFAULT NULL,
    `score_math` DECIMAL(5,2) DEFAULT NULL,
    `score_science` DECIMAL(5,2) DEFAULT NULL,
    `score_indonesian` DECIMAL(5,2) DEFAULT NULL,
    `score_english` DECIMAL(5,2) DEFAULT NULL,
    `calculated_score` DECIMAL(5,2) DEFAULT NULL,
    `cbt_exam_id` INT DEFAULT NULL,
    `cbt_score` DECIMAL(5,2) DEFAULT NULL,
    `cbt_token` VARCHAR(30) DEFAULT NULL,
    `payment_status` ENUM('gratis', 'menunggu_pembayaran', 'lunas') NOT NULL DEFAULT 'gratis',
    `payment_amount` DECIMAL(10,2) DEFAULT 0.00,
    `payment_method` VARCHAR(50) DEFAULT NULL,
    `payment_invoice` VARCHAR(50) DEFAULT NULL,
    `parent_name` VARCHAR(150) NOT NULL,
    `parent_phone` VARCHAR(30) NOT NULL,
    `parent_job` VARCHAR(100) DEFAULT NULL,
    `report_card_doc` VARCHAR(255) DEFAULT NULL,
    `birth_cert_doc` VARCHAR(255) DEFAULT NULL,
    `family_card_doc` VARCHAR(255) DEFAULT NULL,
    `photo_doc` VARCHAR(255) DEFAULT NULL,
    `achievement_cert_doc` VARCHAR(255) DEFAULT NULL,
    `achievements_json` LONGTEXT DEFAULT NULL,
    `document_status` ENUM('lengkap', 'perlu_revisi', 'ditolak') NOT NULL DEFAULT 'lengkap',
    `rejection_reason` TEXT DEFAULT NULL,
    `status` ENUM('menunggu_verifikasi', 'diverifikasi', 'lulus_seleksi', 'tidak_lulus', 'diterima') NOT NULL DEFAULT 'menunggu_verifikasi',
    `selection_score` DECIMAL(5,2) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `exam_date` DATE DEFAULT NULL,
    `exam_time` VARCHAR(50) DEFAULT NULL,
    `exam_room` VARCHAR(100) DEFAULT NULL,
    `exam_session` VARCHAR(50) DEFAULT NULL,
    `cbt_answers` LONGTEXT DEFAULT NULL,
    `cbt_doubt_answers` LONGTEXT DEFAULT NULL,
    `cbt_start_time` DATETIME DEFAULT NULL,
    `cbt_status` ENUM('belum_mulai', 'sedang_mengerjakan', 'selesai') NOT NULL DEFAULT 'belum_mulai',
    `user_id` INT DEFAULT NULL,
    `qr_token` VARCHAR(64) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `ppdb_registrations` 
(`registration_no`, `full_name`, `nisn`, `nik`, `gender`, `birth_place`, `birth_date`, `religion`, `phone`, `email`, `address`, `previous_school`, `chosen_major`, `track_type`, `distance_km`, `achievement_desc`, `achievement_level`, `score_math`, `score_science`, `score_indonesian`, `score_english`, `calculated_score`, `parent_name`, `parent_phone`, `parent_job`, `document_status`, `status`, `selection_score`, `notes`, `qr_token`, `created_at`) 
VALUES
('PPDB-2026-0001', 'Farhan Ramadhan', '0081234567', '3201011203080001', 'L', 'Jakarta', '2008-04-12', 'Islam', '081234567890', 'farhan.pratama@gmail.com', 'Jl. Kenanga No. 15, Jakarta Selatan', 'SMP Negeri 1 Jakarta', 'MIPA (Matematika & IPA)', 'prestasi', 3.50, 'Juara 2 OSN Matematika Kota', 'kabupaten', 88.00, 90.00, 85.00, 86.00, 88.50, 'Budi Santoso', '081298765432', 'Wiraswasta', 'lengkap', 'lulus_seleksi', 88.50, 'Nilai rapor semester 1-5 sangat memuaskan.', 'a1b2c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef0', DATE_SUB(NOW(), INTERVAL 5 DAY)),
('PPDB-2026-0002', 'Siti Nurhaliza', '0087654321', '3201015607080002', 'P', 'Bandung', '2008-07-25', 'Islam', '081345678901', 'siti.aisyah@gmail.com', 'Jl. Melati No. 8, Bandung', 'SMP IT Al-Falah', 'IPS (Ilmu Pengetahuan Sosial)', 'zonasi', 0.80, NULL, NULL, 80.00, 78.00, 85.00, 82.00, 88.25, 'Ahmad Hidayat', '081387654321', 'PNS', 'lengkap', 'menunggu_verifikasi', 88.25, 'Menunggu jadwal verifikasi berkas.', 'b2c3d4e5f6a17890123456789abcdef0123456789abcdef0123456789abcdef0', DATE_SUB(NOW(), INTERVAL 2 DAY)),
('PPDB-2026-0003', 'Bayu Anggara', '0089988776', '3201012309080003', 'L', 'Bogor', '2008-09-18', 'Islam', '081456789012', 'bayu.anggara@gmail.com', 'Jl. Flamboyan No. 22, Bogor', 'SMP Budi Mulia', 'Bahasa & Budaya', 'reguler', 5.20, NULL, NULL, 82.00, 80.00, 84.00, 82.00, 82.00, 'Hendra Gunawan', '081476543210', 'Karyawan Swasta', 'lengkap', 'diverifikasi', 82.00, 'Berkas lengkap, dijadwalkan tes potensi akademik.', 'c3d4e5f6a1b27890123456789abcdef0123456789abcdef0123456789abcdef0', DATE_SUB(NOW(), INTERVAL 1 DAY));

-- -----------------------------------------------------------------------------
-- 20. TABEL ALUMNI, TRACER STUDY & LEGALISIR (alumni_records, alumni_tracer_studies, legalisir_requests)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `alumni_records`;
CREATE TABLE `alumni_records` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT DEFAULT NULL,
    `nisn` VARCHAR(30) DEFAULT NULL,
    `full_name` VARCHAR(150) NOT NULL,
    `gender` ENUM('L', 'P') DEFAULT 'L',
    `graduation_year` VARCHAR(10) NOT NULL,
    `last_class` VARCHAR(50) DEFAULT NULL,
    `diploma_number` VARCHAR(100) DEFAULT NULL,
    `final_score` DECIMAL(5,2) DEFAULT NULL,
    `phone` VARCHAR(30) DEFAULT NULL,
    `email` VARCHAR(100) DEFAULT NULL,
    `status` ENUM('lulus', 'tidak_lulus') NOT NULL DEFAULT 'lulus',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`graduation_year`),
    INDEX (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `alumni_records` 
(`user_id`, `nisn`, `full_name`, `gender`, `graduation_year`, `last_class`, `diploma_number`, `final_score`, `phone`, `email`, `status`)
VALUES 
(8, '0041829301', 'Muhammad Fajar Pratama, S.Kom', 'L', '2024', 'XII MIPA 1', 'DN-01/M-SMA/13/0089214', 88.50, '081298765432', 'fajar.pratama@gmail.com', 'lulus'),
(NULL, '0052938411', 'Aisyah Putri Rahmadani', 'P', '2025', 'XII MIPA 2', 'DN-01/M-SMA/14/0091204', 92.40, '085712348899', 'aisyah.putri@yahoo.co.id', 'lulus'),
(NULL, '0049102834', 'Rizky Kurniawan', 'L', '2025', 'XII IPS 1', 'DN-01/M-SMA/14/0091315', 84.20, '082188992211', 'rizky.kurniawan@gmail.com', 'lulus'),
(NULL, '0058291032', 'Nabila Shafa Maharani', 'P', '2025', 'XII MIPA 1', 'DN-01/M-SMA/14/0091420', 89.80, '081377884433', 'nabila.maharani@gmail.com', 'lulus');

DROP TABLE IF EXISTS `alumni_tracer_studies`;
CREATE TABLE `alumni_tracer_studies` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `alumni_id` INT DEFAULT NULL,
    `user_id` INT DEFAULT NULL,
    `full_name` VARCHAR(150) NOT NULL,
    `nisn` VARCHAR(30) DEFAULT NULL,
    `graduation_year` VARCHAR(10) NOT NULL,
    `phone` VARCHAR(30) DEFAULT NULL,
    `email` VARCHAR(100) DEFAULT NULL,
    `current_activity` ENUM('kuliah', 'bekerja', 'wirausaha', 'mencari_kerja', 'lainnya') NOT NULL DEFAULT 'kuliah',
    `campus_name` VARCHAR(150) DEFAULT NULL,
    `campus_major` VARCHAR(150) DEFAULT NULL,
    `degree_level` VARCHAR(20) DEFAULT NULL,
    `admission_track` VARCHAR(50) DEFAULT NULL,
    `company_name` VARCHAR(150) DEFAULT NULL,
    `job_title` VARCHAR(100) DEFAULT NULL,
    `job_sector` VARCHAR(100) DEFAULT NULL,
    `income_range` VARCHAR(50) DEFAULT NULL,
    `business_name` VARCHAR(150) DEFAULT NULL,
    `business_field` VARCHAR(100) DEFAULT NULL,
    `business_revenue` VARCHAR(50) DEFAULT NULL,
    `alignment` ENUM('sangat_selaras', 'selaras', 'kurang_selaras', 'tidak_selaras') DEFAULT 'selaras',
    `testimonial` TEXT DEFAULT NULL,
    `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`graduation_year`),
    INDEX (`current_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `alumni_tracer_studies`
(`full_name`, `nisn`, `graduation_year`, `phone`, `email`, `current_activity`, `campus_name`, `campus_major`, `degree_level`, `admission_track`, `company_name`, `job_title`, `job_sector`, `alignment`, `testimonial`)
VALUES
('Muhammad Fajar Pratama, S.Kom', '0041829301', '2024', '081298765432', 'fajar.pratama@gmail.com', 'bekerja', NULL, NULL, NULL, NULL, 'PT Telkom Indonesia Tbk', 'Cloud Software Engineer', 'Teknologi Informasi', 'sangat_selaras', 'Pembekalan logika dan disiplin di sekolah sangat membantu saya bersaing di industri teknologi.'),
('Aisyah Putri Rahmadani', '0052938411', '2025', '085712348899', 'aisyah.putri@yahoo.co.id', 'kuliah', 'Universitas Indonesia (UI)', 'Pendidikan Dokter', 'S1', 'SNBP (Prestasi Undangan)', NULL, NULL, NULL, 'sangat_selaras', 'Terima kasih atas bimbingan para guru yang selalu sabar memfasilitasi saya hingga lolos FK UI.');

DROP TABLE IF EXISTS `legalisir_requests`;
CREATE TABLE `legalisir_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT DEFAULT NULL,
    `alumni_name` VARCHAR(150) NOT NULL,
    `nisn` VARCHAR(30) DEFAULT NULL,
    `graduation_year` VARCHAR(10) DEFAULT NULL,
    `document_type` ENUM('ijazah', 'skl', 'rapor', 'transkrip') NOT NULL DEFAULT 'ijazah',
    `document_number` VARCHAR(100) DEFAULT NULL,
    `purpose` VARCHAR(255) DEFAULT NULL,
    `contact_whatsapp` VARCHAR(30) DEFAULT NULL,
    `contact_email` VARCHAR(100) DEFAULT NULL,
    `file_original` VARCHAR(255) DEFAULT NULL,
    `legalized_code` VARCHAR(64) UNIQUE NOT NULL,
    `status` ENUM('menunggu', 'diverifikasi', 'disetujui', 'ditolak') NOT NULL DEFAULT 'menunggu',
    `rejection_reason` TEXT DEFAULT NULL,
    `processed_by` INT DEFAULT NULL,
    `verified_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_legalisir_user` (`user_id`),
    INDEX `idx_legalisir_code` (`legalized_code`),
    INDEX `idx_legalisir_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `legalisir_requests` 
(`user_id`, `alumni_name`, `nisn`, `graduation_year`, `document_type`, `document_number`, `purpose`, `contact_whatsapp`, `contact_email`, `legalized_code`, `status`, `processed_by`, `verified_at`) VALUES
(8, 'Muhammad Fajar Pratama, S.Kom', '0041829301', '2024', 'ijazah', 'DN-01/M-SMA/13/0089214', 'Pendaftaran Seleksi Calon Pegawai Negeri Sipil (CPNS) & BUMN', '081298765432', 'fajar.pratama@gmail.com', 'LEG-202609-0842', 'disetujui', 2, NOW()),
(NULL, 'Aisyah Putri Rahmadani', '0052938411', '2025', 'skl', '421.3/SKL-SMA/089/2025', 'Registrasi Ulang Program Beasiswa Sarjana Luar Negeri', '085712348899', 'aisyah.putri@yahoo.co.id', 'LEG-202609-1129', 'menunggu', NULL, NULL);

-- -----------------------------------------------------------------------------
-- 21. TABEL PROJEK PENGUATAN PROFIL PELAJAR PANCASILA / P5 (p5_projects, dimensions, assessments, notes)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `p5_projects`;
CREATE TABLE `p5_projects` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `theme` VARCHAR(100) NOT NULL,
    `description` TEXT NOT NULL,
    `academic_year` VARCHAR(30) NOT NULL DEFAULT '2026/2027',
    `semester` VARCHAR(20) DEFAULT NULL,
    `phase` VARCHAR(20) NOT NULL DEFAULT 'Fase E',
    `target_class_ids` VARCHAR(255) DEFAULT NULL,
    `coordinator_teacher_id` INT NOT NULL,
    `status` ENUM('aktif', 'selesai', 'draf') NOT NULL DEFAULT 'aktif',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (`theme`),
    INDEX (`academic_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `p5_projects` (`id`, `title`, `theme`, `description`, `academic_year`, `phase`, `target_class_ids`, `coordinator_teacher_id`, `status`) VALUES
(1, 'Pengolahan Sampah Organik Menjadi Kompos Bernilai Ekonomis & Bank Sampah Sekolah', 'Gaya Hidup Berkelanjutan', 'Projek ini membangun kesadaran kritis peserta didik mengenai dampak limbah sekolah dan rumah tangga serta mempraktikkan biokonversi sampah organik menjadi pupuk kompos berkualitas tinggi dan pengelolaan bank sampah digital.', '2026/2027', 'Fase E', '1,2,3', 3, 'aktif'),
(2, 'Harmoni Keberagaman: Festival Kuliner & Pameran Budaya Nusantara', 'Bhinneka Tunggal Ika', 'Projek kebinekaan untuk menumbuhkan apresiasi terhadap keragaman etnis, kuliner, dan kearifan lokal kepulauan nusantara melalui pameran kebudayaan interaktif.', '2026/2027', 'Fase E', '1,2', 3, 'aktif');

DROP TABLE IF EXISTS `p5_project_dimensions`;
CREATE TABLE `p5_project_dimensions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `project_id` INT NOT NULL,
    `dimension` VARCHAR(120) NOT NULL,
    `element` VARCHAR(150) NOT NULL,
    `sub_element` VARCHAR(200) NOT NULL,
    `target_capaian` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`project_id`),
    CONSTRAINT `fk_p5_dim_project` FOREIGN KEY (`project_id`) REFERENCES `p5_projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `p5_project_dimensions` (`id`, `project_id`, `dimension`, `element`, `sub_element`, `target_capaian`) VALUES
(1, 1, 'Beriman, Bertakwa kepada Tuhan YME, dan Berakhlak Mulia', 'Akhlak kepada Alam', 'Menjaga Lingkungan Alam Sekitar', 'Mewujudkan rasa syukur dengan membangun kesadaran peduli lingkungan serta mengolah sampah organik secara mandiri.'),
(2, 1, 'Bergotong Royong', 'Kolaborasi', 'Kerja Sama & Koordinasi Sosial', 'Menyelaraskan tindakan sendiri dengan tindakan kelompok untuk melaksanakan kegiatan pengomposan sampah.'),
(3, 1, 'Bernalar Kritis', 'Memperoleh dan Memproses Informasi', 'Mengidentifikasi & Menganalisis Masalah', 'Mengidentifikasi akar permasalahan penumpukan limbah dan merumuskan formulasi kompos ramah lingkungan.'),
(4, 1, 'Kreatif', 'Menghasilkan Gagasan Orisinal', 'Inovasi Produk Turunan Kompos', 'Menghasilkan inovasi kemasan pupuk kompos organik serta materi edukasi bank sampah.');

DROP TABLE IF EXISTS `p5_student_assessments`;
CREATE TABLE `p5_student_assessments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `project_id` INT NOT NULL,
    `dimension_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `predicate` ENUM('BB', 'MB', 'BSH', 'SB') NOT NULL DEFAULT 'BSH',
    `evaluated_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_p5_assessment` (`project_id`, `dimension_id`, `student_id`),
    CONSTRAINT `fk_p5_as_project` FOREIGN KEY (`project_id`) REFERENCES `p5_projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_p5_as_dim` FOREIGN KEY (`dimension_id`) REFERENCES `p5_project_dimensions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_p5_as_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `p5_student_assessments` (`project_id`, `dimension_id`, `student_id`, `predicate`, `evaluated_by`) VALUES
(1, 1, 5, 'SB', 3),
(1, 2, 5, 'BSH', 3),
(1, 3, 5, 'SB', 3),
(1, 4, 5, 'BSH', 3),
(1, 1, 6, 'BSH', 3),
(1, 2, 6, 'SB', 3);

DROP TABLE IF EXISTS `p5_student_notes`;
CREATE TABLE `p5_student_notes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `project_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `facilitator_notes` TEXT DEFAULT NULL,
    `evaluated_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_p5_note` (`project_id`, `student_id`),
    CONSTRAINT `fk_p5_note_project` FOREIGN KEY (`project_id`) REFERENCES `p5_projects` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_p5_note_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `p5_student_notes` (`project_id`, `student_id`, `facilitator_notes`, `evaluated_by`) VALUES
(1, 5, 'Ahmad menunjukkan inisiatif kepemimpinan yang sangat baik dan aktif dalam pemilahan sampah organik.', 3),
(1, 6, 'Rian sangat terampil dalam mengorganisasi tim kerja pengemasan kompos dan dokumentasi.', 3);

-- -----------------------------------------------------------------------------
-- 22. TABEL EKSTRAKURIKULER & PRESTASI (extracurriculars, members, activities, attendance, achievements)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `extracurriculars`;
CREATE TABLE `extracurriculars` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `code` VARCHAR(30) UNIQUE NOT NULL,
    `category` VARCHAR(50) NOT NULL DEFAULT 'pilihan',
    `description` TEXT DEFAULT NULL,
    `leader_instructor_id` INT DEFAULT NULL,
    `schedule_day` ENUM('Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu') NOT NULL DEFAULT 'Jumat',
    `schedule_time` VARCHAR(50) DEFAULT '15:30 - 17:00',
    `location` VARCHAR(100) DEFAULT 'Lapangan Utama',
    `max_members` INT DEFAULT 50,
    `logo_icon` VARCHAR(50) DEFAULT 'fa-star',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `extracurriculars` (`id`, `name`, `code`, `category`, `description`, `leader_instructor_id`, `schedule_day`, `schedule_time`, `location`, `logo_icon`) VALUES
(1, 'Pramuka (Gugus Depan Inti)', 'EKS-PRA', 'wajib', 'Pendidikan kepanduan untuk pembentukan karakter, kedisiplinan, dan ketahanan di alam terbuka.', 3, 'Jumat', '14:00 - 16:00', 'Lapangan Utama & Aula Terbuka', 'fa-campground'),
(2, 'Paskibra (Pasukan Pengibar Bendera)', 'EKS-PAS', 'pilihan', 'Pembinaan baris-berbaris presisi, ketahanan fisik, dan formasi upacara kenegaraan.', 3, 'Sabtu', '07:30 - 10:00', 'Lapangan Upacara', 'fa-flag'),
(3, 'PMR & Kesehatan Remaja', 'EKS-PMR', 'pilihan', 'Pelatihan pertolongan pertama pada kecelakaan (PPPK), donor darah, dan mitigasi kesehatan.', 3, 'Kamis', '15:30 - 17:00', 'Ruang UKS & Lab Biologi', 'fa-kit-medical'),
(4, 'Futsal & Sepak Bola', 'EKS-FUT', 'pilihan', 'Pengembangan teknik dasar futsal modern, strategi permainan tim, dan kompetisi pelajar.', 3, 'Selasa', '16:00 - 18:00', 'Lapangan Olahraga Indoor', 'fa-futbol'),
(5, 'Klub IT, Robotika & Coding', 'EKS-ROB', 'pilihan', 'Eksplorasi pemrograman web, algoritma kompetitif, IoT mikrokontroler, dan robotik sains.', 1, 'Rabu', '15:30 - 17:00', 'Lab Komputer 1', 'fa-laptop-code'),
(6, 'English Debate & Speech Club', 'EKS-ENG', 'pilihan', 'Asah kemampuan berargumen Bahasa Inggris standar parlemen Asia/British dan public speaking.', 3, 'Senin', '15:30 - 17:00', 'Ruang Multimedia Bahasa', 'fa-comments');

DROP TABLE IF EXISTS `extracurricular_members`;
CREATE TABLE `extracurricular_members` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `extracurricular_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `role` ENUM('anggota', 'ketua', 'wakil_ketua', 'sekretaris', 'bendahara') NOT NULL DEFAULT 'anggota',
    `status` ENUM('menunggu', 'aktif', 'nonaktif', 'ditolak') NOT NULL DEFAULT 'aktif',
    `grade_predicate` ENUM('A', 'B', 'C', 'D') DEFAULT 'A',
    `grade_notes` TEXT DEFAULT NULL,
    `joined_at` DATE NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_ekskul_student` (`extracurricular_id`, `student_id`),
    KEY `idx_ekskul_members_student` (`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `extracurricular_members` (`extracurricular_id`, `student_id`, `role`, `status`, `grade_predicate`, `grade_notes`, `joined_at`) VALUES
(1, 5, 'ketua', 'aktif', 'A', 'Sangat aktif dalam kegiatan perkemahan dan memiliki jiwa kepemimpinan yang unggul.', '2026-07-15'),
(5, 5, 'anggota', 'aktif', 'A', 'Mampu merakit sirkuit mikrokontroler dan menunjukkan logika pemrograman yang cepat.', '2026-07-20'),
(1, 6, 'anggota', 'aktif', 'A', 'Disiplin dan selalu hadir tepat waktu.', '2026-07-15'),
(6, 6, 'ketua', 'aktif', 'A', 'Mampu menyampaikan speech persuasif dengan artikulasi dan argumen sangat tajam.', '2026-07-20');

DROP TABLE IF EXISTS `extracurricular_activities`;
CREATE TABLE `extracurricular_activities` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `extracurricular_id` INT NOT NULL,
    `activity_date` DATE NOT NULL,
    `activity_title` VARCHAR(200) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `documentation_photo` VARCHAR(255) DEFAULT NULL,
    `instructor_id` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_ekskul_activities_ekskul` (`extracurricular_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `extracurricular_activities` (`extracurricular_id`, `activity_date`, `activity_title`, `description`, `instructor_id`) VALUES
(1, DATE_SUB(CURRENT_DATE(), INTERVAL 7 DAY), 'Latihan Pionering & Sandi Morse', 'Praktik mendirikan menara pandang dengan tali-temali dan pengiriman pesan rahasia sandi rumput.', 3),
(5, DATE_SUB(CURRENT_DATE(), INTERVAL 3 DAY), 'Pemrograman Robot Line Follower & Sensor Ultrasonik', 'Kalibrasi sensor inframerah pembaca garis dan logika kendali motor PWM.', 1);

DROP TABLE IF EXISTS `extracurricular_attendance`;
CREATE TABLE `extracurricular_attendance` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `activity_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `status` ENUM('hadir', 'izin', 'sakit', 'alpa') NOT NULL DEFAULT 'hadir',
    `notes` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_act_student_att` (`activity_id`, `student_id`),
    KEY `idx_ekskul_attendance_student` (`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `extracurricular_attendance` (`activity_id`, `student_id`, `status`, `notes`) VALUES
(1, 5, 'hadir', 'Hadir tepat waktu dan memimpin apel regu.'),
(1, 6, 'hadir', 'Hadir tepat waktu.');

DROP TABLE IF EXISTS `extracurricular_achievements`;
CREATE TABLE `extracurricular_achievements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `extracurricular_id` INT DEFAULT NULL,
    `student_id` INT NOT NULL,
    `competition_name` VARCHAR(200) NOT NULL,
    `level` ENUM('sekolah', 'kecamatan', 'kabupaten', 'provinsi', 'nasional', 'internasional') NOT NULL DEFAULT 'kabupaten',
    `rank_achieved` VARCHAR(100) NOT NULL,
    `achievement_date` DATE NOT NULL,
    `certificate_doc` VARCHAR(255) DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `verified_by` INT DEFAULT NULL,
    `verification_status` ENUM('menunggu', 'terverifikasi', 'ditolak') NOT NULL DEFAULT 'terverifikasi',
    `verification_notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_ekskul_achievements_student` (`student_id`),
    KEY `idx_ekskul_achievements_status` (`verification_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `extracurricular_achievements` (`extracurricular_id`, `student_id`, `competition_name`, `level`, `rank_achieved`, `achievement_date`, `description`, `verified_by`) VALUES
(5, 5, 'Olimpiade Robotika & Inovasi Teknologi Pelajar Nasional (ORITN)', 'nasional', 'Medali Perak (Juara 2)', '2026-08-25', 'Merancang prototipe robot pemilah sampah otomatis berbasis sensor visi AI.', 1),
(1, 5, 'Lomba Tingkat Regu Pramuka Penggalang & Penegak (LT-IV)', 'provinsi', 'Juara 1 Regu Berprestasi Tinggi', '2026-06-18', 'Memimpin kontingen sekolah menjuarai cabang pionering cepat dan ketangkasan navigasi malam.', 3);

-- -----------------------------------------------------------------------------
-- 23. TABEL PUSAT BANTUAN & PESAN KONTAK (faqs, contact_messages, messages)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `faqs`;
CREATE TABLE `faqs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `category` VARCHAR(100) NOT NULL DEFAULT 'Umum',
    `question` VARCHAR(255) NOT NULL,
    `answer` TEXT NOT NULL,
    `is_published` TINYINT(1) NOT NULL DEFAULT 1,
    `order_num` INT NOT NULL DEFAULT 0,
    `views_count` INT NOT NULL DEFAULT 0,
    `helpful_yes` INT NOT NULL DEFAULT 0,
    `helpful_no` INT NOT NULL DEFAULT 0,
    `created_by` INT DEFAULT NULL,
    `updated_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_faq_category` (`category`),
    INDEX `idx_faq_published` (`is_published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `faqs` (`category`, `question`, `answer`, `is_published`, `order_num`, `views_count`, `helpful_yes`) VALUES
('PPDB Online', 'Bagaimana alur pendaftaran siswa baru secara online (PPDB)?', 'Pendaftaran dapat dilakukan secara mandiri melalui menu PPDB Online di portal sekolah ini:\n1. Buka halaman PPDB Online dan klik "Daftar Sekarang".\n2. Lengkapi formulir biodata calon siswa dan orang tua.\n3. Unggah dokumen pendukung (KK, Akta Kelahiran, dan Ijazah/SKL).\n4. Cetak bukti pendaftaran dan pantau status kelulusan berkas secara berkala.', 1, 1, 24, 10),
('PPDB Online', 'Apa saja syarat berkas yang harus disiapkan untuk PPDB?', 'Berkas utama yang dibutuhkan adalah scan/foto asli:\n- Kartu Keluarga (KK)\n- Akta Kelahiran Calon Siswa\n- Surat Keterangan Lulus (SKL) / Ijazah jenjang sebelumnya\n- Pas foto formal terbaru ukuran 3x4 latar belakang merah/biru\n- Piagam prestasi (jika memilih jalur prestasi).', 1, 2, 19, 8),
('Keuangan & SPP', 'Bagaimana cara melakukan pembayaran SPP dan biaya pendidikan?', 'Pembayaran SPP dapat dilakukan lewat:\n1. Online (Virtual Account BCA/BRI/Mandiri & QRIS): Masuk ke Dashboard Akun Siswa/Orang Tua > Menu Keuangan > Riwayat Tagihan.\n2. Loket Kasir Sekolah: Pembayaran tunai langsung di loket Tata Usaha (TU) jam kerja.', 1, 3, 31, 14),
('Keuangan & SPP', 'Kapan batas waktu pembayaran SPP setiap bulannya?', 'Batas waktu pembayaran SPP bulanan adalah tanggal 10 setiap bulannya. Kuitansi digital resmi dapat langsung diunduh secara instan setelah pembayaran berhasil diverifikasi.', 1, 4, 15, 6),
('Akademik & Nilai', 'Bagaimana cara melihat jadwal pelajaran dan rapor hasil belajar siswa?', 'Jadwal pelajaran dan rapor digital (e-Rapor) dapat diakses dengan login ke akun Siswa atau Orang Tua. Pada bilah navigasi kiri, pilih menu Akademik > Jadwal Pelajaran atau Rapor Siswa untuk mengunduh lembar nilai resmi ber-QR Code.', 1, 5, 27, 12),
('Layanan Umum & TU', 'Kapan jam operasional kantor pelayanan Tata Usaha (TU)?', 'Kantor Tata Usaha melayani pada:\n- Senin - Kamis: Pukul 07.30 - 15.30 WIB\n- Jumat: Pukul 07.30 - 14.30 WIB (Istirahat Shalat Jumat 11.30 - 13.00 WIB)\n- Sabtu: Pukul 08.00 - 12.00 WIB\n- Hari Minggu dan Libur Nasional tutup.', 1, 6, 18, 7),
('Bantuan Teknis & Akun', 'Bagaimana jika saya lupa kata sandi (password) akun portal sekolah?', 'Silakan klik tautan "Lupa Password?" pada halaman login portal dan masukkan email Anda untuk menerima tautan pemulihan. Anda juga dapat meminta reset password melalui wali kelas atau staf admin TU sekolah.', 1, 7, 22, 9);

DROP TABLE IF EXISTS `contact_messages`;
CREATE TABLE `contact_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ticket_code` VARCHAR(50) DEFAULT NULL,
    `name` VARCHAR(150) NOT NULL,
    `email` VARCHAR(150) NOT NULL,
    `phone` VARCHAR(50) DEFAULT NULL,
    `category` VARCHAR(60) NOT NULL DEFAULT 'Umum',
    `subject` VARCHAR(255) NOT NULL,
    `message` TEXT NOT NULL,
    `status` ENUM('baru', 'diproses', 'selesai') NOT NULL DEFAULT 'baru',
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `admin_notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `contact_messages` (`ticket_code`, `name`, `email`, `phone`, `category`, `subject`, `message`, `status`, `admin_notes`) VALUES
('TCK-PESAN-001', 'Ibu Ratna Dewi', 'ratna.dewi84@gmail.com', '081288992211', 'PPDB Online', 'Pertanyaan Mengenai Kuota Jalur Prestasi PPDB', 'Selamat pagi pihak panitia, apakah sertifikat kejuaraan tingkat provinsi di luar bidang akademik seperti tari tradisional dapat diakomodasi untuk jalur prestasi PPDB?', 'selesai', 'Telah dijawab via email resmi PPDB bahwa sertifikat seni budaya tingkat provinsi diakui dengan bobot nilai 85.00.'),
('TCK-PESAN-002', 'Bpk. Agus Salim', 'agus.salim@perusahaan.co.id', '081377665544', 'Kemitraan', 'Pengajuan Program Edukasi & Beasiswa CSR Perusahaan', 'Kami dari perwakilan industri teknologi ingin menjalin kerja sama program beasiswa dan pelatihan digital bagi siswa berprestasi di SMA Bina Bangsa.', 'diproses', 'Sedang dikoordinasikan dengan Kepala Sekolah dan Staf Humas.');

DROP TABLE IF EXISTS `messages`;
CREATE TABLE `messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sender_id` INT NOT NULL,
    `receiver_id` INT NOT NULL,
    `message` TEXT NOT NULL,
    `attachment_url` VARCHAR(255) DEFAULT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_msg_receiver` (`receiver_id`),
    INDEX `idx_msg_sender` (`sender_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `messages` (`sender_id`, `receiver_id`, `message`, `is_read`, `created_at`) VALUES
(4, 3, 'Selamat pagi Ibu Dewi, mohon konfirmasi untuk materi praktikum biologi anak kami Ahmad Fauzi pekan depan.', 1, DATE_SUB(NOW(), INTERVAL 2 HOUR)),
(3, 4, 'Selamat pagi Pak Hendra. Praktikum akan fokus pada materi sistem ekskresi nefron ginjal, seluruh bahan lab sudah disiapkan sekolah.', 1, DATE_SUB(NOW(), INTERVAL 1 HOUR)),
(5, 3, 'Selamat siang Ibu Dewi, apakah tugas matematika halaman 45 nomor 10 dikumpulkan dalam bentuk file PDF atau catatan?', 0, DATE_SUB(NOW(), INTERVAL 20 MINUTE));

-- -----------------------------------------------------------------------------
-- 24. TABEL LIVE CHAT & SENTINEL AI NLP (live_chat_sessions, live_chat_messages, sentinel_nlp_*)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `live_chat_sessions`;
CREATE TABLE `live_chat_sessions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `session_token` VARCHAR(64) NOT NULL UNIQUE,
    `user_id` INT DEFAULT NULL,
    `guest_name` VARCHAR(150) DEFAULT NULL,
    `guest_email` VARCHAR(150) DEFAULT NULL,
    `guest_phone` VARCHAR(50) DEFAULT NULL,
    `role_label` VARCHAR(50) NOT NULL DEFAULT 'Tamu',
    `department` VARCHAR(50) NOT NULL DEFAULT 'Umum',
    `status` ENUM('active', 'closed') NOT NULL DEFAULT 'active',
    `ai_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `needs_human` TINYINT(1) NOT NULL DEFAULT 0,
    `claimed_by_id` INT DEFAULT NULL,
    `claimed_by_name` VARCHAR(150) DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT '127.0.0.1',
    `user_agent` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_lcs_token` (`session_token`),
    INDEX `idx_lcs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `live_chat_sessions` (`session_token`, `guest_name`, `guest_email`, `role_label`, `department`, `status`) VALUES
('live_chat_demo_session_token_001', 'Calon Wali Murid PPDB', 'calon.walimurid@gmail.com', 'Tamu Publik', 'PPDB Online', 'closed');

DROP TABLE IF EXISTS `live_chat_messages`;
CREATE TABLE `live_chat_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `session_id` INT NOT NULL,
    `sender_type` ENUM('guest', 'user', 'admin', 'bot') NOT NULL DEFAULT 'guest',
    `sender_id` INT DEFAULT NULL,
    `sender_name` VARCHAR(150) NOT NULL,
    `message` TEXT NOT NULL,
    `attachment_url` VARCHAR(255) DEFAULT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 1,
    `feedback_rating` TINYINT DEFAULT 5,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_lcm_session` (`session_id`),
    CONSTRAINT `fk_lcm_session` FOREIGN KEY (`session_id`) REFERENCES `live_chat_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `live_chat_messages` (`session_id`, `sender_type`, `sender_name`, `message`) VALUES
(1, 'guest', 'Calon Wali Murid PPDB', 'Halo admin, apakah pembayaran formulir seleksi PPDB dapat menggunakan QRIS?'),
(1, 'bot', 'Asisten Cerdas Sentinel AI', 'Halo! Ya, pendaftaran seleksi PPDB dapat dibayarkan melalui QRIS secara langsung pada menu portal PPDB setelah Anda melengkapi berkas biodata.');

DROP TABLE IF EXISTS `sentinel_nlp_knowledge`;
CREATE TABLE `sentinel_nlp_knowledge` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `question` VARCHAR(500) NOT NULL,
    `answer` TEXT NOT NULL,
    `category` VARCHAR(100) NOT NULL DEFAULT 'pembelajaran_mandiri',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_snk_question` (`question`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `sentinel_nlp_knowledge` (`question`, `answer`, `category`) VALUES
('Bagaimana alur pendaftaran PPDB?', 'Pendaftaran PPDB dilakukan melalui menu PPDB Online: Isi formulir data diri, unggah berkas KK & Akta, cetak kartu bukti pendaftaran, lalu tunggu verifikasi panitia.', 'ppdb'),
('Berapa besaran biaya SPP bulanan?', 'Iuran SPP bulanan sekolah saat ini adalah Rp 350.000 dan dapat dibayar menggunakan Virtual Account BCA/BRI/Mandiri maupun QRIS.', 'keuangan'),
('Kapan jam pelayanan kantor Tata Usaha?', 'Pelayanan TU dibuka Senin-Kamis pukul 07.30-15.30 WIB dan Jumat pukul 07.30-14.30 WIB.', 'layanan_tu'),
('Bagaimana cara mengajukan legalisir ijazah online?', 'Alumni dapat membuka menu Layanan Alumni > Legalisir Online, mengisi data NISN dan nomor ijazah, serta mengunggah scan dokumen asli.', 'alumni');

DROP TABLE IF EXISTS `sentinel_nlp_sessions`;
CREATE TABLE `sentinel_nlp_sessions` (
    `session_id` VARCHAR(100) PRIMARY KEY,
    `memory_data` LONGTEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `sentinel_nlp_documents`;
CREATE TABLE `sentinel_nlp_documents` (
    `id` VARCHAR(64) PRIMARY KEY,
    `session_id` VARCHAR(100) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `source` VARCHAR(50) NOT NULL DEFAULT 'user_upload',
    `doc_data` LONGTEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 25. TABEL INTEGRASI EXTERNAL API & NOTIFIKASI WA (external_apis, wa_notification_logs)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `external_apis`;
CREATE TABLE `external_apis` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `api_code` VARCHAR(50) NOT NULL UNIQUE,
    `name` VARCHAR(150) NOT NULL,
    `category` ENUM('whatsapp', 'payment', 'ai', 'mail', 'maps', 'weather', 'custom') NOT NULL DEFAULT 'custom',
    `provider` VARCHAR(100) NOT NULL DEFAULT 'Custom Provider',
    `endpoint_url` TEXT NOT NULL,
    `api_key` TEXT DEFAULT NULL,
    `api_secret` TEXT DEFAULT NULL,
    `auth_type` ENUM('none', 'bearer', 'basic', 'header', 'query') NOT NULL DEFAULT 'bearer',
    `auth_header_name` VARCHAR(100) DEFAULT 'Authorization',
    `http_method` ENUM('GET', 'POST', 'PUT', 'DELETE') NOT NULL DEFAULT 'POST',
    `custom_headers` TEXT DEFAULT NULL,
    `payload_template` TEXT DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `environment` ENUM('production', 'sandbox') NOT NULL DEFAULT 'production',
    `timeout_seconds` INT NOT NULL DEFAULT 10,
    `last_tested_at` DATETIME DEFAULT NULL,
    `last_status_code` INT DEFAULT NULL,
    `last_response` TEXT DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `external_apis` 
(`api_code`, `name`, `category`, `provider`, `endpoint_url`, `api_key`, `api_secret`, `auth_type`, `auth_header_name`, `http_method`, `custom_headers`, `payload_template`, `is_active`, `environment`, `timeout_seconds`, `description`)
VALUES
('wa_gateway', 'WhatsApp Notification Gateway', 'whatsapp', 'Fonnte', 'https://api.fonnte.com/send', '', '', 'header', 'Authorization', 'POST', '{"Accept":"application/json"}', '{\n  "target": "{target_phone}",\n  "message": "{message_text}"\n}', 1, 'production', 10, 'Layanan API pengiriman pesan WhatsApp otomatis untuk notifikasi presensi, tagihan SPP, dan pengumuman sekolah.'),
('payment_gateway', 'Payment Gateway & Virtual Account (Midtrans)', 'payment', 'Midtrans Snap & Core API', 'https://app.midtrans.com/snap/v1/transactions', '', '', 'basic', 'Authorization', 'POST', '{"Accept":"application/json","Content-Type":"application/json"}', '{\n  "transaction_details": {\n    "order_id": "BILL-EXAMPLE-001",\n    "gross_amount": 350000\n  }\n}', 1, 'production', 15, 'Integrasi gateway pembayaran online instan untuk tagihan SPP siswa (QRIS, VA BCA, Mandiri, BNI, BRI).'),
('email_service', 'Layanan Email Transaksional & SMTP API', 'mail', 'SendGrid / Resend API', 'https://api.sendgrid.com/v3/mail/send', '', '', 'bearer', 'Authorization', 'POST', '{"Content-Type":"application/json"}', '{\n  "personalizations": [\n    {"to": [{"email": "{recipient_email}"}]}\n  ],\n  "from": {"email": "noreply@binabangsa.sch.id"},\n  "subject": "{subject}",\n  "content": [{"type": "text/plain", "value": "{body}"}]\n}', 1, 'production', 10, 'Pengiriman surat elektronik otomatis untuk kuitansi pembayaran SPP, kartu ujian siswa, dan verifikasi PPDB.'),
('maps_geocoding', 'Peta Lokasi & Geocoding Geofencing', 'maps', 'Nominatim OpenStreetMap', 'https://nominatim.openstreetmap.org/search', '', '', 'none', 'Authorization', 'GET', '{"User-Agent":"ManajemenPHP-SchoolSystem/1.0"}', '{}', 1, 'production', 10, 'Verifikasi koordinat GPS latitude/longitude sekolah dan validasi radius geofencing presensi mandiri guru.'),
('weather_api', 'Prakiraan Cuaca Terbuka (BMKG / Open-Meteo)', 'weather', 'Open-Meteo Weather API', 'https://api.open-meteo.com/v1/forecast?latitude=-6.2088&longitude=106.8456&current_weather=true', '', '', 'none', '', 'GET', '{"Accept":"application/json"}', '{}', 1, 'production', 8, 'Data cuaca dan prakiraan suhu lingkungan sekolah secara langsung untuk monitoring kegiatan upacara dan olahraga luar ruangan.');

DROP TABLE IF EXISTS `wa_notification_logs`;
CREATE TABLE `wa_notification_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `recipient_phone` VARCHAR(30) NOT NULL,
    `recipient_name` VARCHAR(150) NOT NULL,
    `message` TEXT NOT NULL,
    `category` ENUM('presensi', 'keuangan', 'pengumuman', 'akademik', 'sistem') NOT NULL DEFAULT 'sistem',
    `status` ENUM('terkirim', 'pending', 'gagal') NOT NULL DEFAULT 'terkirim',
    `gateway_provider` VARCHAR(50) NOT NULL DEFAULT 'Fonnte',
    `response_payload` TEXT DEFAULT NULL,
    `sent_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `wa_notification_logs` (`recipient_phone`, `recipient_name`, `message`, `category`, `status`, `gateway_provider`) VALUES
('081234567890', 'Bpk. Hendra Wijaya', 'Yth. Bpk/Ibu Hendra Wijaya, ananda Ahmad Fauzi hari ini tercatat HADIR tepat waktu di SMA Bina Bangsa. Terima kasih.', 'presensi', 'terkirim', 'Fonnte'),
('081234567890', 'Bpk. Hendra Wijaya', 'Yth. Wali Murid Ahmad Fauzi, tagihan SPP Bulan September 2026 sebesar Rp 350.000 telah LUNAS terverifikasi otomatis via Virtual Account BCA. Kuitansi resmi dapat diunduh pada portal.', 'keuangan', 'terkirim', 'Fonnte'),
('081298765432', 'Ibu Siti Rahmawati', 'Pemberitahuan: Jadwal Sumatif Tengah Semester (STS) Gasal akan diselenggarakan mulai Senin pekan depan. Harap mendampingi belajar ananda di rumah.', 'pengumuman', 'terkirim', 'Fonnte');

-- -----------------------------------------------------------------------------
-- 26. TABEL KEAMANAN & SISTEM (calendar_events, school_settings, password_resets, login_rate_limits, audit_logs)
-- -----------------------------------------------------------------------------
DROP TABLE IF EXISTS `calendar_events`;
CREATE TABLE `calendar_events` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `event_date` DATE NOT NULL,
    `end_date` DATE DEFAULT NULL,
    `category` ENUM('akademik', 'libur', 'kegiatan', 'ujian') NOT NULL DEFAULT 'kegiatan',
    `color` VARCHAR(20) DEFAULT 'blue',
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `calendar_events` (`id`, `title`, `description`, `event_date`, `end_date`, `category`, `color`, `created_by`) VALUES
(1, 'Rapat Pleno Dewan Guru & Staf', 'Penyelarasan silabus dan jadwal asesmen semester ganjil.', CURRENT_DATE(), NULL, 'kegiatan', 'emerald', 1),
(2, 'Pekan Sumatif Tengah Semester (STS)', 'Pelaksanaan STS serentak seluruh jenjang kelas.', DATE_ADD(CURRENT_DATE(), INTERVAL 5 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 10 DAY), 'ujian', 'purple', 3),
(3, 'Peringatan Hari Guru Nasional', 'Upacara bendera dan apresiasi kreasi kebersamaan civitas sekolah.', DATE_ADD(CURRENT_DATE(), INTERVAL 14 DAY), NULL, 'akademik', 'blue', 2),
(4, 'Libur Cuti Bersama Nasional', 'Libur pembelajaran daring dan luring sesuai surat edaran dinas.', DATE_ADD(CURRENT_DATE(), INTERVAL 20 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 21 DAY), 'libur', 'rose', 1);

DROP TABLE IF EXISTS `password_resets`;
CREATE TABLE `password_resets` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `email` VARCHAR(100) NOT NULL,
    `token` VARCHAR(64) NOT NULL UNIQUE,
    `otp_code` VARCHAR(10) NOT NULL,
    `challenge_digits` VARCHAR(10) DEFAULT NULL,
    `attempts` INT NOT NULL DEFAULT 0,
    `max_attempts` INT NOT NULL DEFAULT 3,
    `status` ENUM('pending', 'verified', 'used', 'expired') NOT NULL DEFAULT 'pending',
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `user_agent` VARCHAR(255) DEFAULT NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_token` (`token`),
    INDEX `idx_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `login_rate_limits`;
CREATE TABLE `login_rate_limits` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ip_address` VARCHAR(45) NOT NULL,
    `attempted_at` INT NOT NULL,
    INDEX `idx_ip_attempt` (`ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT DEFAULT NULL,
    `action` VARCHAR(100) NOT NULL,
    `details` TEXT DEFAULT NULL,
    `ip_address` VARCHAR(50) DEFAULT '127.0.0.1',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_al_action` (`action`),
    INDEX `idx_al_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `audit_logs` (`user_id`, `action`, `details`) VALUES
(1, 'SYSTEM_INIT', 'Inisialisasi basis data sistem manajemen sekolah terpadu versi 2.0.'),
(1, 'UPDATE_SETTINGS', 'Memperbarui profil lembaga dan pengaturan integrasi WhatsApp Gateway.'),
(3, 'SUBMIT_GRADES', 'Menginput rekap nilai harian formatif matematika kelas X MIPA 1.'),
(2, 'VERIFY_PAYMENT', 'Memverifikasi bukti pembayaran tagihan SPP siswa #5.');

DROP TABLE IF EXISTS `school_settings`;
CREATE TABLE `school_settings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `setting_key` VARCHAR(100) NOT NULL UNIQUE,
    `setting_value` TEXT DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `school_settings` (`setting_key`, `setting_value`) VALUES
('school_name', 'SMA Bina Bangsa Nusantara'),
('school_address', 'Jl. Pendidikan Nasional No. 45, Kebayoran Baru, Jakarta Selatan'),
('school_phone', '(021) 789-0123'),
('school_email', 'info@binabangsa.sch.id'),
('school_website', 'https://binabangsa.sch.id'),
('headmaster_name', 'Dr. H. Bambang Sudirman, M.Pd'),
('headmaster_nip', '19750812 199903 1 002'),
('academic_year', '2026/2027 Ganjil'),
('school_logo', '⚡'),
('school_npsn', '20108921'),
('school_accreditation', 'Akreditasi A (Unggul)'),
('school_curriculum', 'Kurikulum Merdeka'),
('school_history', 'Didirikan dengan komitmen tinggi terhadap kualitas pembelajaran, kami memadukan kurikulum nasional berbasis kompetensi dengan pembelajaran digital modern.'),
('school_vision', 'Menjadi lembaga pendidikan terdepan yang menghasilkan insan berkarakter mulia, cerdas berteknologi, berwawasan lingkungan, serta unggul dalam persaingan global.'),
('school_mission', 'Menyelenggarakan proses pembelajaran aktif, kreatif, dan berbasis teknologi mutakhir.\nMenanamkan nilai-nilai religiusitas, kejujuran, dan toleransi dalam kehidupan bersosial.\nMenerapkan tata kelola digital terpadu yang transparan, akuntabel, dan bebas kertas (paperless).'),
('school_work_hours_weekday', 'Senin – Jumat: 07.30 – 15.30 WIB'),
('school_work_hours_weekend', 'Sabtu: 08.00 – 12.00 WIB (Terbatas)'),
('social_instagram', 'https://instagram.com/binabangsa'),
('social_youtube', 'https://youtube.com/@binabangsa'),
('social_facebook', 'https://facebook.com/binabangsa'),
('social_tiktok', 'https://tiktok.com/@binabangsa'),
('maps_embed_url', ''),
('ppdb_available_majors', 'MIPA (Matematika & IPA)\nIPS (Ilmu Pengetahuan Sosial)\nBahasa & Budaya\nTeknologi Informasi & Jaringan'),
('hero_title', 'Pusat Informasi & Administrasi Digital'),
('hero_description', 'Platform cerdas operasional sekolah yang mengintegrasikan Papan Pengumuman Resmi, Katalog Perpustakaan & E-Book, PPDB Online, hingga portal akademik terpadu untuk 5 role pengguna.'),
('wa_gateway_provider', 'Fonnte'),
('wa_gateway_token', ''),
('wa_gateway_enabled', '1'),
('wa_sender_number', '081234567890'),
('school_latitude', '-6.208800'),
('school_longitude', '106.845600'),
('school_radius_meters', '150'),
('cbt_max_violations', '3'),
('cbt_strict_mode', '1'),
('payroll_teaching_rate_hour', '50000'),
('payroll_homeroom_allowance', '500000'),
('payroll_base_salary_default', '3000000')
ON DUPLICATE KEY UPDATE `setting_value`=VALUES(`setting_value`);

SET FOREIGN_KEY_CHECKS = 1;
