-- =============================================================================
-- MANAJEMEN-PHP - MODULE SCHEMA & SEED PACK
-- File      : sql/migrations/20261220_module_schema_and_seed.sql
-- Tujuan    : Melengkapi 46 tabel fitur yang sebelumnya hanya dibuat otomatis
--             oleh runtime migration (config/*.php) agar TIDAK ADA modul yang
--             kosong, dan mengisi data contoh yang konsisten untuk setiap modul.
-- Cakupan   : Asrama, UKS, Kantin & Tabungan Siswa, Keuangan, PKL, Live Class,
--             LMS Kompetensi, E-Voting, Pusat Layanan (Support), Workflow
--             Persetujuan, Privasi & Retensi, Notifikasi, Integrasi, Sarpras
--             Preventif, serta antrean pembelajaran AI.
-- Prasyarat : Jalankan SETELAH sql/database.sql pada database yang sama.
-- Cara      : mysql -u root -p NAMA_DATABASE < sql/migrations/20261220_module_schema_and_seed.sql
-- Sifat     : IDEMPOTEN - CREATE TABLE IF NOT EXISTS + INSERT IGNORE dengan ID
--             tetap, sehingga aman dijalankan berulang tanpa menggandakan data
--             dan tidak menimpa data asli yang sudah ada.
-- Catatan   : Tabel transien/keamanan (login_rate_limits, password_resets) dan
--             state runtime AI (sentinel_nlp_sessions/documents,
--             student_report_finalizations) sengaja TIDAK diisi karena akan
--             mengganggu alur kerja nyata / menyimpan data sensitif palsu.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- #############################################################################
-- MODUL 1: ASRAMA (rooms, placements, permissions, duties)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `asrama_rooms` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `building_name` VARCHAR(100) NOT NULL,
    `room_number` VARCHAR(40) NOT NULL,
    `gender` ENUM('L', 'P') NOT NULL DEFAULT 'L',
    `capacity` INT NOT NULL DEFAULT 4,
    `supervisor_name` VARCHAR(120) DEFAULT NULL,
    `status` ENUM('tersedia', 'penuh', 'perbaikan') NOT NULL DEFAULT 'tersedia',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `asrama_rooms` (`id`, `building_name`, `room_number`, `gender`, `capacity`, `supervisor_name`, `status`) VALUES
(1, 'Gedung Putra A', 'A-101', 'L', 6, 'Ust. Mahmud Hidayat', 'tersedia'),
(2, 'Gedung Putra A', 'A-102', 'L', 6, 'Ust. Mahmud Hidayat', 'penuh'),
(3, 'Gedung Putri B', 'B-201', 'P', 8, 'Ustzh. Fatimah Az-Zahra', 'tersedia'),
(4, 'Gedung Putri B', 'B-202', 'P', 8, 'Ustzh. Fatimah Az-Zahra', 'perbaikan');

CREATE TABLE IF NOT EXISTS `asrama_placements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `room_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `check_in_date` DATE NOT NULL,
    `status` ENUM('aktif', 'keluar') NOT NULL DEFAULT 'aktif',
    `notes` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `asrama_placements` (`id`, `room_id`, `student_id`, `check_in_date`, `status`, `notes`) VALUES
(1, 1, 5, '2026-07-13', 'aktif', 'Kamar A-101, tempat tidur 3'),
(2, 2, 6, '2026-07-13', 'aktif', 'Kamar A-102, tempat tidur 1'),
(3, 3, 7, '2025-07-14', 'aktif', 'Kamar B-201, tempat tidur 2'),
(4, 2, 8, '2024-07-15', 'keluar', 'Mengakhiri masa asrama karena lulus 2026');

CREATE TABLE IF NOT EXISTS `asrama_permissions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `type` ENUM('pulang', 'keluar_sementara', 'sakit') NOT NULL DEFAULT 'keluar_sementara',
    `reason` TEXT NOT NULL,
    `departure_at` DATETIME NOT NULL,
    `expected_return_at` DATETIME NOT NULL,
    `actual_return_at` DATETIME DEFAULT NULL,
    `status` ENUM('menunggu', 'disetujui', 'ditolak', 'kembali') NOT NULL DEFAULT 'menunggu',
    `approved_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `asrama_permissions` (`id`, `student_id`, `type`, `reason`, `departure_at`, `expected_return_at`, `actual_return_at`, `status`, `approved_by`) VALUES
(1, 5, 'pulang', 'Menghadiri acara keluarga (pernikahan kakak)', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_SUB(NOW(), INTERVAL 8 DAY), DATE_SUB(NOW(), INTERVAL 8 DAY), 'kembali', 2),
(2, 6, 'keluar_sementara', 'Kontrol kesehatan ke klinik mitra', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY), 'kembali', 2),
(3, 7, 'sakit', 'Demam tinggi, perlu pemeriksaan dokter', NOW(), DATE_ADD(NOW(), INTERVAL 2 DAY), NULL, 'disetujui', 2),
(4, 5, 'pulang', 'Acara keluarga akhir pekan', DATE_ADD(NOW(), INTERVAL 5 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY), NULL, 'menunggu', NULL);

CREATE TABLE IF NOT EXISTS `asrama_duties` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `room_id` INT NOT NULL,
    `duty_date` DATE NOT NULL,
    `duty_type` VARCHAR(100) NOT NULL DEFAULT 'Piket Harian',
    `pic_student_name` VARCHAR(120) DEFAULT NULL,
    `cleanliness_score` TINYINT UNSIGNED DEFAULT NULL,
    `notes` VARCHAR(255) DEFAULT NULL,
    `recorded_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `asrama_duties` (`id`, `room_id`, `duty_date`, `duty_type`, `pic_student_name`, `cleanliness_score`, `notes`, `recorded_by`) VALUES
(1, 1, DATE_SUB(CURRENT_DATE(), INTERVAL 2 DAY), 'Piket Harian', 'Ahmad Fauzi', 88, 'Kebersihan kamar dan lorong terjaga.', 2),
(2, 2, DATE_SUB(CURRENT_DATE(), INTERVAL 2 DAY), 'Piket Harian', 'Rian Pratama', 84, 'Sampah sudah dikosongkan.', 2),
(3, 3, DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY), 'Piket Harian', 'Siti Nur Aisyah', 92, 'Kamar mandi bersih dan air lancar.', 2),
(4, 1, CURRENT_DATE(), 'Inspeksi Kebersihan', 'Ahmad Fauzi', 90, 'Inspeksi mingguan oleh pengasuh.', 3);

-- #############################################################################
-- MODUL 2: UKS (obat, rekam kesehatan, kunjungan)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `uks_medicines` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `category` VARCHAR(80) DEFAULT 'Obat Umum',
    `stock` INT NOT NULL DEFAULT 0,
    `unit` VARCHAR(30) NOT NULL DEFAULT 'Strip',
    `expired_date` DATE DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `uks_medicines` (`id`, `name`, `category`, `stock`, `unit`, `expired_date`) VALUES
(1, 'Paracetamol 500 mg', 'Obat Umum', 120, 'Strip', '2027-08-31'),
(2, 'Amoxicillin 500 mg', 'Antibiotik', 40, 'Strip', '2027-02-28'),
(3, 'Minyak Kayu Putih 30 ml', 'Obat Luar', 25, 'Botol', '2028-01-31'),
(4, 'Oralit', 'Obat Umum', 80, 'Sachet', '2027-12-31'),
(5, 'Plester Hansaplast', 'Alat Kesehatan', 15, 'Kotak', '2029-05-31'),
(6, 'Betadine 30 ml', 'Obat Luar', 18, 'Botol', '2027-06-30');

CREATE TABLE IF NOT EXISTS `uks_health_records` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL UNIQUE,
    `blood_type` VARCHAR(5) DEFAULT NULL,
    `allergies` TEXT DEFAULT NULL,
    `chronic_conditions` TEXT DEFAULT NULL,
    `emergency_contact` VARCHAR(100) DEFAULT NULL,
    `height_cm` DECIMAL(5,2) DEFAULT NULL,
    `weight_kg` DECIMAL(5,2) DEFAULT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `uks_health_records` (`id`, `student_id`, `blood_type`, `allergies`, `chronic_conditions`, `emergency_contact`, `height_cm`, `weight_kg`) VALUES
(1, 5, 'O', 'Debu dan serbuk sari', NULL, '081234567893 (Hendra Wijaya - Ayah)', 165.50, 55.20),
(2, 6, 'A', NULL, 'Asma ringan', '081298765432 (Ibu Rina)', 170.00, 60.50),
(3, 7, 'B', 'Makanan laut', NULL, '081345678901 (Ibu Sari)', 158.00, 48.00);

CREATE TABLE IF NOT EXISTS `uks_visits` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `visit_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `complaint` VARCHAR(255) NOT NULL,
    `diagnosis` VARCHAR(255) DEFAULT NULL,
    `treatment` TEXT DEFAULT NULL,
    `medicine_given` VARCHAR(150) DEFAULT NULL,
    `status` ENUM('ditangani','istirahat','pulang','rujuk_puskesmas') NOT NULL DEFAULT 'ditangani',
    `officer_id` INT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `uks_visits` (`id`, `student_id`, `visit_date`, `complaint`, `diagnosis`, `treatment`, `medicine_given`, `status`, `officer_id`) VALUES
(1, 5, DATE_SUB(NOW(), INTERVAL 2 DAY), 'Demam dan pusing', 'Febris ringan', 'Istirahat 15 menit, kompres hangat', 'Paracetamol 500 mg', 'ditangani', 2),
(2, 7, DATE_SUB(NOW(), INTERVAL 1 DAY), 'Nyeri perut saat istirahat', 'Dyspepsia ringan', 'Diberi minuman hangat dan observasi', 'Oralit', 'istirahat', 2),
(3, 6, DATE_SUB(NOW(), INTERVAL 5 DAY), 'Sesak napas ringan setelah olahraga', 'Serangan asma ringan', 'Duduk tegak, inhaler pribadi', NULL, 'ditangani', 2),
(4, 7, NOW(), 'Sakit kepala berat', 'Migrain', 'Dirujuk ke puskesmas mitra', NULL, 'rujuk_puskesmas', 2);

-- #############################################################################
-- MODUL 3: KANTIN & TABUNGAN SISWA (cashless)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `kantin_products` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `category` ENUM('makanan', 'minuman', 'atk', 'seragam', 'lainnya') NOT NULL DEFAULT 'makanan',
    `price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `stock` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `kantin_products` (`id`, `name`, `category`, `price`, `stock`, `is_active`) VALUES
(1, 'Nasi Goreng Sekolah', 'makanan', 12000.00, 25, 1),
(2, 'Bakso Sapi Kuah', 'makanan', 10000.00, 30, 1),
(3, 'Es Teh Manis', 'minuman', 3000.00, 100, 1),
(4, 'Air Mineral 600 ml', 'minuman', 4000.00, 120, 1),
(5, 'Pulpen Standar', 'atk', 2500.00, 40, 1),
(6, 'Seragam Olahraga', 'seragam', 85000.00, 10, 0);

CREATE TABLE IF NOT EXISTS `kantin_orders` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `order_code` VARCHAR(40) NOT NULL UNIQUE,
    `student_id` INT NOT NULL,
    `officer_id` INT NOT NULL,
    `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `payment_method` ENUM('cashless_savings', 'tunai') NOT NULL DEFAULT 'cashless_savings',
    `items_json` LONGTEXT DEFAULT NULL,
    `notes` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `kantin_orders` (`id`, `order_code`, `student_id`, `officer_id`, `total_amount`, `payment_method`, `items_json`, `notes`) VALUES
(1, 'KTN-20261215-0001', 5, 2, 15000.00, 'cashless_savings', '[{"product_id":1,"name":"Nasi Goreng Sekolah","qty":1,"price":12000},{"product_id":3,"name":"Es Teh Manis","qty":1,"price":3000}]', 'Makan siang'),
(2, 'KTN-20261215-0002', 6, 2, 14000.00, 'cashless_savings', '[{"product_id":2,"name":"Bakso Sapi Kuah","qty":1,"price":10000},{"product_id":4,"name":"Air Mineral 600 ml","qty":1,"price":4000}]', NULL),
(3, 'KTN-20261216-0001', 7, 2, 5500.00, 'cashless_savings', '[{"product_id":3,"name":"Es Teh Manis","qty":1,"price":3000},{"product_id":5,"name":"Pulpen Standar","qty":1,"price":2500}]', 'Alat tulis untuk ujian'),
(4, 'KTN-20261216-0002', 5, 1, 10000.00, 'tunai', '[{"product_id":2,"name":"Bakso Sapi Kuah","qty":1,"price":10000}]', 'Bayar tunai di loket');

CREATE TABLE IF NOT EXISTS `student_savings_accounts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL UNIQUE,
    `balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `daily_spend_limit` DECIMAL(12,2) DEFAULT NULL,
    `pin_hash` VARCHAR(255) DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `student_savings_accounts` (`student_id`, `balance`, `daily_spend_limit`, `pin_hash`, `is_active`) VALUES
(5, 125000.00, 25000.00, NULL, 1),
(6, 84500.00, 20000.00, NULL, 1),
(7, 200000.00, 30000.00, NULL, 1);

CREATE TABLE IF NOT EXISTS `student_savings_transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `tx_type` ENUM('setor','tarik','kantin','koperasi') NOT NULL DEFAULT 'setor',
    `amount` DECIMAL(14,2) NOT NULL,
    `balance_after` DECIMAL(14,2) NOT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `officer_id` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `student_savings_transactions` (`id`, `student_id`, `tx_type`, `amount`, `balance_after`, `description`, `officer_id`) VALUES
(1, 5, 'setor', 100000.00, 100000.00, 'Setoran awal tabungan siswa', 2),
(2, 5, 'kantin', 15000.00, 85000.00, 'Pembelian kantin KTN-20261215-0001', 2),
(3, 5, 'setor', 55000.00, 140000.00, 'Setoran rutin bulanan', 2),
(4, 5, 'kantin', 15000.00, 125000.00, 'Pembelian kantin KTN-20261216-0002', 2),
(5, 6, 'setor', 100000.00, 100000.00, 'Setoran awal tabungan siswa', 2),
(6, 6, 'kantin', 14000.00, 86000.00, 'Pembelian kantin KTN-20261215-0002', 2),
(7, 6, 'koperasi', 1500.00, 84500.00, 'Pembelian alat tulis koperasi', 2),
(8, 7, 'setor', 200000.00, 200000.00, 'Setoran tabungan siswa', 2);

-- #############################################################################
-- MODUL 4: KEUANGAN (cicilan tagihan, auto billing, beasiswa)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `bill_installments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `bill_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `installment_no` INT NOT NULL DEFAULT 1,
    `amount` DECIMAL(14,2) NOT NULL,
    `due_date` DATE NOT NULL,
    `status` ENUM('belum_bayar','lunas') NOT NULL DEFAULT 'belum_bayar',
    `paid_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_bill_installment_no` (`bill_id`, `installment_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `bill_installments` (`id`, `bill_id`, `student_id`, `installment_no`, `amount`, `due_date`, `status`, `paid_at`) VALUES
(1, 2, 5, 1, 175000.00, '2026-10-10', 'lunas', '2026-10-05 09:30:00'),
(2, 2, 5, 2, 175000.00, '2026-11-10', 'belum_bayar', NULL),
(3, 1, 5, 1, 350000.00, '2026-09-10', 'lunas', '2026-09-08 10:15:00'),
(4, 3, 5, 1, 150000.00, '2026-09-30', 'lunas', '2026-09-12 11:20:00');

CREATE TABLE IF NOT EXISTS `auto_billing_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `billing_month` VARCHAR(7) NOT NULL,
    `bills_created` INT NOT NULL DEFAULT 0,
    `wa_reminders_sent` INT NOT NULL DEFAULT 0,
    `executed_by` VARCHAR(60) NOT NULL DEFAULT 'cron',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `auto_billing_logs` (`id`, `billing_month`, `bills_created`, `wa_reminders_sent`, `executed_by`) VALUES
(1, '2026-09', 12, 10, 'cron'),
(2, '2026-10', 15, 14, 'cron'),
(3, '2026-11', 18, 17, 'admin:1');

CREATE TABLE IF NOT EXISTS `student_scholarships` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `program_name` VARCHAR(150) NOT NULL,
    `discount_type` ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
    `discount_value` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `valid_from` DATE DEFAULT NULL,
    `valid_until` DATE DEFAULT NULL,
    `status` ENUM('aktif','nonaktif') NOT NULL DEFAULT 'aktif',
    `notes` TEXT DEFAULT NULL,
    `approved_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `student_scholarships` (`id`, `student_id`, `program_name`, `discount_type`, `discount_value`, `valid_from`, `valid_until`, `status`, `notes`, `approved_by`) VALUES
(1, 5, 'Beasiswa Prestasi Akademik', 'percent', 50.00, '2026-07-01', '2027-06-30', 'aktif', 'Peringkat 1 paralel semester sebelumnya.', 1),
(2, 6, 'Beasiswa Tahfidz Al-Qur''an', 'fixed', 150000.00, '2026-07-01', '2027-06-30', 'aktif', 'Potongan SPP bulanan untuk program tahfidz.', 1),
(3, 7, 'Bantuan KIP Sekolah', 'percent', 100.00, '2026-07-01', '2027-06-30', 'aktif', 'Penerima KIP dari pemerintah pusat.', 1);

-- #############################################################################
-- MODUL 5: PKL / PRAKTIK KERJA LAPANGAN
-- #############################################################################

CREATE TABLE IF NOT EXISTS `pkl_companies` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(200) NOT NULL,
    `sector` VARCHAR(120) DEFAULT NULL,
    `address` TEXT DEFAULT NULL,
    `contact_person` VARCHAR(120) DEFAULT NULL,
    `phone` VARCHAR(40) DEFAULT NULL,
    `quota` INT NOT NULL DEFAULT 5,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `pkl_companies` (`id`, `name`, `sector`, `address`, `contact_person`, `phone`, `quota`) VALUES
(1, 'PT Bengkel Teknologi Nusantara', 'Teknologi Informasi', 'Jl. Gatot Subroto Kav. 12, Jakarta Selatan', 'Rudi Hartono', '021-55667788', 8),
(2, 'CV Karya Desain Mandiri', 'Desain Grafis & Multimedia', 'Jl. Kemang Raya No. 8, Jakarta Selatan', 'Sari Wulandari', '021-77889900', 5),
(3, 'Kantor Kecamatan Kebayoran Baru', 'Administrasi Publik', 'Jl. Pangeran Antasari No. 2, Jakarta Selatan', 'Drs. Hadi Purnomo', '021-7200123', 4);

CREATE TABLE IF NOT EXISTS `pkl_placements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `company_id` INT NOT NULL,
    `supervisor_id` INT DEFAULT NULL,
    `mentor_name` VARCHAR(120) DEFAULT NULL,
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `status` ENUM('aktif','selesai','batal') NOT NULL DEFAULT 'aktif',
    `final_score` DECIMAL(5,2) DEFAULT NULL,
    `evaluation_notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `pkl_placements` (`id`, `student_id`, `company_id`, `supervisor_id`, `mentor_name`, `start_date`, `end_date`, `status`, `final_score`, `evaluation_notes`) VALUES
(1, 5, 1, 3, 'Rudi Hartono', '2026-09-01', '2026-12-31', 'aktif', NULL, NULL),
(2, 6, 2, 3, 'Sari Wulandari', '2026-09-01', '2026-12-31', 'aktif', NULL, NULL),
(3, 7, 3, 3, 'Drs. Hadi Purnomo', '2025-09-01', '2025-12-31', 'selesai', 92.50, 'Disiplin, inisiatif, dan pelayanan publik sangat baik.');

CREATE TABLE IF NOT EXISTS `pkl_journals` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `placement_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `log_date` DATE NOT NULL,
    `activity` TEXT NOT NULL,
    `competency` VARCHAR(200) DEFAULT NULL,
    `status` ENUM('pending','approved','revision') NOT NULL DEFAULT 'pending',
    `supervisor_note` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `pkl_journals` (`id`, `placement_id`, `student_id`, `log_date`, `activity`, `competency`, `status`, `supervisor_note`) VALUES
(1, 1, 5, DATE_SUB(CURRENT_DATE(), INTERVAL 6 DAY), 'Instalasi dan konfigurasi jaringan kantor cabang', 'Jaringan Komputer', 'approved', 'Konfigurasi VLAN sudah sesuai standar.'),
(2, 1, 5, DATE_SUB(CURRENT_DATE(), INTERVAL 5 DAY), 'Perawatan server file dan backup harian', 'Administrasi Server', 'approved', 'Backup terdokumentasi dengan rapi.'),
(3, 2, 6, DATE_SUB(CURRENT_DATE(), INTERVAL 4 DAY), 'Desain ulang banner promosi sekolah', 'Desain Grafis', 'revision', 'Perbesar kontras teks judul agar mudah dibaca.'),
(4, 2, 6, DATE_SUB(CURRENT_DATE(), INTERVAL 3 DAY), 'Editing video profil perusahaan', 'Multimedia', 'pending', NULL),
(5, 3, 7, '2025-12-15', 'Rekap arsip surat masuk kecamatan', 'Administrasi Publik', 'approved', 'Arsip digital tersusun berdasarkan agenda.');

-- #############################################################################
-- MODUL 6: LIVE CLASS / KELAS DARING
-- #############################################################################

CREATE TABLE IF NOT EXISTS `live_classes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `subject` VARCHAR(100) NOT NULL,
    `subject_id` INT DEFAULT NULL,
    `timetable_id` INT DEFAULT NULL,
    `class_id` INT DEFAULT NULL,
    `teacher_id` INT NOT NULL,
    `platform` ENUM('jitsi','zoom','gmeet','lainnya') NOT NULL DEFAULT 'jitsi',
    `room_code` VARCHAR(120) NOT NULL,
    `meeting_url` VARCHAR(255) NOT NULL,
    `zoom_meeting_id` VARCHAR(50) DEFAULT NULL,
    `host_url` VARCHAR(255) DEFAULT NULL,
    `meeting_password` VARCHAR(100) DEFAULT NULL,
    `scheduled_at` DATETIME NOT NULL,
    `duration_minutes` INT NOT NULL DEFAULT 60,
    `status` ENUM('scheduled','live','ended') NOT NULL DEFAULT 'scheduled',
    `started_at` DATETIME DEFAULT NULL,
    `ended_at` DATETIME DEFAULT NULL,
    `recording_url` VARCHAR(255) DEFAULT NULL,
    `minutes_notes` TEXT DEFAULT NULL,
    `calendar_event_id` INT DEFAULT NULL,
    `journal_id` INT DEFAULT NULL,
    `academic_year` VARCHAR(20) DEFAULT NULL,
    `semester` VARCHAR(20) DEFAULT NULL,
    `allow_self_attendance` TINYINT(1) NOT NULL DEFAULT 1,
    `sync_to_presence` TINYINT(1) NOT NULL DEFAULT 0,
    `reminder_sent_at` DATETIME DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_lc_schedule` (`scheduled_at`),
    INDEX `idx_lc_class` (`class_id`),
    INDEX `idx_lc_teacher` (`teacher_id`),
    INDEX `idx_lc_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `live_classes` (`id`, `title`, `subject`, `subject_id`, `class_id`, `teacher_id`, `platform`, `room_code`, `meeting_url`, `scheduled_at`, `duration_minutes`, `status`, `started_at`, `ended_at`, `recording_url`, `minutes_notes`, `academic_year`, `semester`, `allow_self_attendance`, `sync_to_presence`, `notes`) VALUES
(1, 'Matematika: Persamaan Linear Satu Variabel', 'Matematika', 1, 1, 3, 'jitsi', 'mtk-x-101', 'https://meet.jit.si/mtk-x-101', DATE_ADD(NOW(), INTERVAL 2 DAY), 90, 'scheduled', NULL, NULL, NULL, NULL, '2026/2027', 'Ganjil', 1, 0, 'Kelas daring pengganti jam kosong.'),
(2, 'Bahasa Indonesia: Analisis Teks Eksposisi', 'Bahasa Indonesia', 2, 1, 3, 'jitsi', 'bindo-x-102', 'https://meet.jit.si/bindo-x-102', DATE_SUB(NOW(), INTERVAL 2 DAY), 60, 'ended', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 46 HOUR), 'uploads/live/recording-bindo-102.mp4', 'Materi dilanjutkan pekan depan.', '2026/2027', 'Ganjil', 1, 0, NULL),
(3, 'Biologi: Ekosistem dan Rantai Makanan', 'Biologi', 5, 2, 3, 'jitsi', 'bio-xi-201', 'https://meet.jit.si/bio-xi-201', DATE_SUB(NOW(), INTERVAL 1 HOUR), 45, 'live', DATE_SUB(NOW(), INTERVAL 1 HOUR), NULL, NULL, NULL, '2026/2027', 'Ganjil', 1, 1, 'Kelas live saat ini berlangsung.');

CREATE TABLE IF NOT EXISTS `live_class_attendance` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `live_class_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `status` ENUM('hadir', 'izin', 'sakit', 'alpa') NOT NULL DEFAULT 'hadir',
    `joined_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `left_at` TIMESTAMP NULL DEFAULT NULL,
    `minutes_attended` INT NOT NULL DEFAULT 0,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `device` VARCHAR(255) DEFAULT NULL,
    `notes` VARCHAR(255) DEFAULT NULL,
    `marked_by` INT DEFAULT NULL,
    UNIQUE KEY `uk_lc_user` (`live_class_id`, `user_id`),
    INDEX `idx_lca_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `live_class_attendance` (`id`, `live_class_id`, `user_id`, `status`, `joined_at`, `left_at`, `minutes_attended`, `ip_address`, `device`, `notes`, `marked_by`) VALUES
(1, 2, 5, 'hadir', '2026-12-18 08:00:00', '2026-12-18 08:58:00', 58, '10.0.0.15', 'Chrome/Android', NULL, NULL),
(2, 2, 6, 'hadir', '2026-12-18 08:02:00', '2026-12-18 08:57:00', 55, '10.0.0.16', 'Chrome/Windows', NULL, NULL),
(3, 2, 7, 'izin', NULL, NULL, 0, NULL, NULL, 'Izin sakit, ada surat dokter.', 3),
(4, 3, 5, 'hadir', DATE_SUB(NOW(), INTERVAL 55 MINUTE), NULL, 55, '10.0.0.15', 'Chrome/Android', NULL, NULL),
(5, 3, 6, 'hadir', DATE_SUB(NOW(), INTERVAL 50 MINUTE), NULL, 50, '10.0.0.16', 'Chrome/Windows', NULL, NULL),
(6, 3, 7, 'alpa', NULL, NULL, 0, NULL, NULL, NULL, NULL);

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

INSERT IGNORE INTO `live_class_resources` (`id`, `live_class_id`, `resource_type`, `resource_id`, `title`, `url`, `created_by`) VALUES
(1, 2, 'materi', 1, 'Slide: Struktur Teks Eksposisi', 'uploads/live/teks-eksposisi.pdf', 3),
(2, 2, 'tugas', 1, 'Tugas Analisis Artikel Media Massa', 'dashboard/akademik/assignments.php', 3),
(3, 3, 'tautan', NULL, 'Artikel: Rantai Makanan di Ekosistem Sawah', 'uploads/live/rantai-makanan.pdf', 3),
(4, 1, 'materi', 2, 'Modul Persamaan Linear', 'uploads/live/persamaan-linear.pdf', 3);

CREATE TABLE IF NOT EXISTS `live_class_feedback` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `live_class_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `rating` TINYINT NOT NULL DEFAULT 5,
    `feedback` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_lcf_student` (`live_class_id`, `student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `live_class_feedback` (`id`, `live_class_id`, `student_id`, `rating`, `feedback`) VALUES
(1, 2, 5, 5, 'Penjelasan guru sangat jelas dan contohnya mudah dipahami.'),
(2, 2, 6, 4, 'Materi bagus, durasi sedikit terlalu cepat di bagian akhir.'),
(3, 3, 5, 5, 'Sesi live interaktif, banyak latihan soal.');

-- #############################################################################
-- MODUL 7: LMS & CAPAIAN KOMPETENSI
-- #############################################################################

CREATE TABLE IF NOT EXISTS `learning_competencies` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `subject_name` VARCHAR(120) NOT NULL,
    `competency_code` VARCHAR(40) NOT NULL,
    `title` VARCHAR(200) NOT NULL,
    `grade_level` VARCHAR(30) DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_learning_competency` (`subject_name`, `competency_code`, `grade_level`),
    KEY `idx_learning_competency_subject` (`subject_name`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `learning_competencies` (`id`, `subject_name`, `competency_code`, `title`, `grade_level`, `description`, `is_active`, `created_by`) VALUES
(1, 'Matematika', 'MAT-10-01', 'Persamaan dan Pertidaksamaan Linear Satu Variabel', '10', 'Menyelesaikan persamaan linear satu variabel dan menerapkannya pada masalah kontekstual.', 1, 3),
(2, 'Matematika', 'MAT-10-02', 'Sistem Persamaan Linear Dua Variabel', '10', 'Menyelesaikan SPLDV dengan substitusi, eliminasi, dan grafik.', 1, 3),
(3, 'Bahasa Indonesia', 'BIN-10-01', 'Struktur dan Kaidah Teks Eksposisi', '10', 'Mengidentifikasi struktur dan menganalisis kaidah kebahasaan teks eksposisi.', 1, 3),
(4, 'Biologi', 'BIO-10-01', 'Ekosistem dan Interaksi Antar Komponen', '10', 'Menganalisis komponen ekosistem dan aliran energi dalam rantai makanan.', 1, 3),
(5, 'Sejarah Indonesia', 'SEJ-11-01', 'Pergerakan Nasional Indonesia', '11', 'Menganalisis kronologi dan dampak pergerakan nasional.', 0, 3),
(6, 'Bahasa Inggris', 'ENG-10-01', 'Descriptive Text', '10', 'Menulis dan memahami descriptive text.', 1, 3);

CREATE TABLE IF NOT EXISTS `learning_competency_assessments` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `competency_id` INT NOT NULL,
    `assessment_type` ENUM('assignment', 'exam') NOT NULL,
    `assessment_id` INT NOT NULL,
    `weight` DECIMAL(6,3) NOT NULL DEFAULT 1.000,
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_competency_assessment` (`competency_id`, `assessment_type`, `assessment_id`),
    KEY `idx_competency_assessment_source` (`assessment_type`, `assessment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `learning_competency_assessments` (`id`, `competency_id`, `assessment_type`, `assessment_id`, `weight`, `created_by`) VALUES
(1, 1, 'assignment', 1, 0.400, 3),
(2, 1, 'exam', 1, 0.600, 3),
(3, 2, 'exam', 1, 1.000, 3),
(4, 3, 'assignment', 2, 1.000, 3);

-- #############################################################################
-- MODUL 8: E-VOTING (pemilihan OSIS & ekstrakurikuler)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `evoting_elections` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `target_role` ENUM('semua','siswa','guru','staf','orang_tua') NOT NULL DEFAULT 'siswa',
    `target_class_id` INT DEFAULT NULL,
    `start_at` DATETIME NOT NULL,
    `end_at` DATETIME NOT NULL,
    `status` ENUM('draft','active','closed') NOT NULL DEFAULT 'draft',
    `created_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `evoting_elections` (`id`, `title`, `description`, `target_role`, `start_at`, `end_at`, `status`, `created_by`) VALUES
(1, 'Pemilihan Ketua OSIS 2026/2027', 'Pemilihan ketua dan wakil ketua OSIS periode 2026/2027 secara elektronik.', 'siswa', DATE_SUB(NOW(), INTERVAL 7 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY), 'active', 1),
(2, 'Pemilihan Ketua Ekstrakurikuler Pramuka', 'Pemilihan ketua gugus depan putra.', 'siswa', DATE_SUB(NOW(), INTERVAL 60 DAY), DATE_SUB(NOW(), INTERVAL 30 DAY), 'closed', 1);

CREATE TABLE IF NOT EXISTS `evoting_candidates` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `election_id` INT NOT NULL,
    `candidate_number` INT NOT NULL DEFAULT 1,
    `name` VARCHAR(200) NOT NULL,
    `vice_name` VARCHAR(200) DEFAULT NULL,
    `class_info` VARCHAR(100) DEFAULT NULL,
    `vision` TEXT DEFAULT NULL,
    `mission` TEXT DEFAULT NULL,
    `photo_url` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_election_candidate_number` (`election_id`, `candidate_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `evoting_candidates` (`id`, `election_id`, `candidate_number`, `name`, `vice_name`, `class_info`, `vision`, `mission`, `photo_url`) VALUES
(1, 1, 1, 'Rian Pratama', 'Salsabila Putri', 'XI MIPA 2', 'Mewujudkan OSIS yang aktif, transparan, dan dekat dengan siswa.', 'Menambah forum aspirasi bulanan; menghidupkan kembali klub debat.', NULL),
(2, 1, 2, 'Siti Nur Aisyah', 'Bagas Setiawan', 'XI MIPA 2', 'OSIS digital dan inklusif untuk semua ekstrakurikuler.', 'Digitalisasi agenda OSIS; program mentoring kelas X.', NULL),
(3, 1, 3, 'Ahmad Fauzi', 'Nadia Rahma', 'X MIPA 1', 'Sekolah sehat, nyaman, dan menyenangkan.', 'Kampanye kantin sehat; pengadaan tempat sampah terpilah.', NULL),
(4, 2, 1, 'Ahmad Fauzi', NULL, 'X MIPA 1', 'Pramuka modern dan mandiri.', 'Kemah bakti sosial semester genap.', NULL);

-- Tabel suara lama (legacy). Data dimigrasikan otomatis oleh initEvotingTables()
-- ke evoting_voters + evoting_ballots saat halaman E-Voting pertama kali dibuka.
CREATE TABLE IF NOT EXISTS `evoting_votes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `election_id` INT NOT NULL,
    `candidate_id` INT NOT NULL,
    `voter_id` INT NOT NULL,
    `vote_hash` VARCHAR(64) NOT NULL,
    `voted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_election_voter` (`election_id`, `voter_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `evoting_votes` (`id`, `election_id`, `candidate_id`, `voter_id`, `vote_hash`) VALUES
(1, 1, 1, 5, 'e44b604c7c04984f07252cfd3609eb3dba607c2bb131dda3935593a35e129cc1'),
(2, 1, 3, 6, 'a98e10d335b812c2aa3442abb65c1f296beca9e0c1d431db84864c2008f34e30'),
(3, 1, 2, 7, 'a15fa5943da4498d89b9819fa1203e17eb5b06353a8b0fa6493d8e462192ce92'),
(4, 2, 4, 5, 'c038b485fa9ed5c1716d840d8c911343fc895ea8ad47c925eb7a4681fa1d3554'),
(5, 2, 4, 6, '91deaee95785a416fe19c49ddb5eef95d02fe02684e2c5a3d41920e66abadc30');

-- Partisipasi pemilih (1 akun 1 suara), terpisah dari pilihan agar ballot anonim.
CREATE TABLE IF NOT EXISTS `evoting_voters` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `election_id` INT NOT NULL,
    `voter_id` INT NOT NULL,
    `voted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_election_voter` (`election_id`, `voter_id`),
    KEY `idx_evoting_voters_user` (`voter_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bilik suara anonim: tidak menyimpan identitas pemilih.
CREATE TABLE IF NOT EXISTS `evoting_ballots` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `election_id` INT NOT NULL,
    `candidate_id` INT NOT NULL,
    `receipt` VARCHAR(64) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_evoting_ballot_receipt` (`receipt`),
    KEY `idx_evoting_ballot_tally` (`election_id`, `candidate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- #############################################################################
-- MODUL 9: PUSAT LAYANAN / SUPPORT TICKET
-- #############################################################################

CREATE TABLE IF NOT EXISTS `support_sla_policies` (
    `category` VARCHAR(60) NOT NULL,
    `priority` ENUM('low', 'normal', 'high', 'urgent') NOT NULL,
    `first_response_minutes` INT UNSIGNED NOT NULL DEFAULT 480,
    `resolution_minutes` INT UNSIGNED NOT NULL DEFAULT 2880,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_by` INT DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`category`, `priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `support_sla_policies` (`category`, `priority`, `first_response_minutes`, `resolution_minutes`, `is_active`, `updated_by`) VALUES
('general', 'low', 1440, 4320, 1, 1),
('general', 'normal', 480, 2880, 1, 1),
('general', 'high', 120, 1440, 1, 1),
('general', 'urgent', 30, 240, 1, 1),
('akademik', 'normal', 480, 2880, 1, 1),
('akademik', 'high', 120, 1440, 1, 1),
('keuangan', 'high', 60, 720, 1, 1),
('it', 'urgent', 30, 240, 1, 1);

CREATE TABLE IF NOT EXISTS `support_tickets` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ticket_code` VARCHAR(32) NOT NULL UNIQUE,
    `requester_id` INT NOT NULL,
    `student_id` INT DEFAULT NULL,
    `category` VARCHAR(60) NOT NULL DEFAULT 'general',
    `subject` VARCHAR(200) NOT NULL,
    `description` TEXT NOT NULL,
    `priority` ENUM('low', 'normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    `status` ENUM('open', 'in_progress', 'waiting_user', 'resolved', 'closed') NOT NULL DEFAULT 'open',
    `assigned_to` INT DEFAULT NULL,
    `first_response_due_at` DATETIME DEFAULT NULL,
    `resolution_due_at` DATETIME DEFAULT NULL,
    `first_response_at` DATETIME DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `closed_at` DATETIME DEFAULT NULL,
    `feedback_rating` TINYINT UNSIGNED DEFAULT NULL,
    `feedback_comment` VARCHAR(500) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_support_ticket_queue` (`status`, `priority`, `resolution_due_at`),
    KEY `idx_support_ticket_requester` (`requester_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `support_tickets` (`id`, `ticket_code`, `requester_id`, `student_id`, `category`, `subject`, `description`, `priority`, `status`, `assigned_to`, `first_response_due_at`, `resolution_due_at`, `first_response_at`, `resolved_at`, `closed_at`, `feedback_rating`, `feedback_comment`) VALUES
(1, 'TKT-20261210-0001', 5, 5, 'akademik', 'Nilai tugas belum muncul di portal', 'Tugas Bahasa Indonesia yang saya kumpulkan pekan lalu belum tampil nilainya di halaman nilai.', 'normal', 'resolved', 3, '2026-12-10 20:00:00', '2026-12-12 20:00:00', '2026-12-10 09:15:00', '2026-12-11 10:00:00', NULL, 5, 'Dijawab cepat dan jelas.'),
(2, 'TKT-20261212-0002', 4, 5, 'keuangan', 'Tagihan SPP ganda untuk bulan Oktober', 'Portal menampilkan dua tagihan SPP Oktober untuk anak saya.', 'high', 'in_progress', 2, '2026-12-12 13:00:00', '2026-12-13 13:00:00', '2026-12-12 08:45:00', NULL, NULL, NULL, NULL),
(3, 'TKT-20261215-0003', 6, 6, 'it', 'Tidak bisa login setelah reset password', 'Password baru selalu ditolak saat login di HP.', 'urgent', 'waiting_user', 1, '2026-12-15 09:30:00', '2026-12-15 13:30:00', '2026-12-15 07:35:00', NULL, NULL, NULL, NULL),
(4, 'TKT-20261218-0004', 7, 7, 'general', 'Kartu perpustakaan hilang', 'Kartu anggota perpustakaan hilang, mohon bantuan cetak ulang.', 'low', 'open', NULL, '2026-12-19 10:00:00', '2026-12-20 10:00:00', NULL, NULL, NULL, NULL, NULL);

CREATE TABLE IF NOT EXISTS `support_ticket_messages` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ticket_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT NOT NULL,
    `message` TEXT NOT NULL,
    `is_internal` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_support_ticket_messages` (`ticket_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `support_ticket_messages` (`id`, `ticket_id`, `user_id`, `message`, `is_internal`) VALUES
(1, 1, 5, 'Nilai tugas Bahasa Indonesia saya belum muncul, sudah dikumpulkan tanggal 8.', 0),
(2, 1, 3, 'Terima kasih laporannya, saya cek ke gradebook dulu ya.', 0),
(3, 1, 3, 'Nilai sudah disinkronkan ulang dari modul ujian. Silakan refresh portal.', 0),
(4, 2, 4, 'Mohon dicek, tagihan Oktober muncul dua kali di halaman pembayaran.', 0),
(5, 2, 2, 'Kami verifikasi ke riwayat pembayaran. Satu tagihan duplikat akan dihapus.', 0),
(6, 3, 1, 'Internal: reset token di database sudah dikirim ulang ke email siswa.', 1);

CREATE TABLE IF NOT EXISTS `support_ticket_history` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ticket_id` BIGINT UNSIGNED NOT NULL,
    `actor_id` INT NOT NULL,
    `event_type` VARCHAR(40) NOT NULL,
    `old_value` VARCHAR(255) DEFAULT NULL,
    `new_value` VARCHAR(255) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_support_ticket_history` (`ticket_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `support_ticket_history` (`id`, `ticket_id`, `actor_id`, `event_type`, `old_value`, `new_value`, `notes`) VALUES
(1, 1, 5, 'created', NULL, 'open', 'Tiket dibuat oleh siswa'),
(2, 1, 3, 'assigned', NULL, '3', 'Ditugaskan ke guru Bahasa Indonesia'),
(3, 1, 3, 'status_changed', 'in_progress', 'resolved', 'Nilai sudah muncul di portal'),
(4, 2, 2, 'status_changed', 'open', 'in_progress', 'Verifikasi data pembayaran'),
(5, 3, 1, 'priority_changed', 'high', 'urgent', 'Siswa tidak bisa masuk portal'),
(6, 4, 7, 'created', NULL, 'open', 'Tiket dibuat oleh siswa');

-- #############################################################################
-- MODUL 10: WORKFLOW PERSETUJUAN (approval)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `workflow_approvals` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `workflow_type` VARCHAR(60) NOT NULL,
    `record_id` BIGINT UNSIGNED NOT NULL,
    `action` VARCHAR(60) NOT NULL,
    `requested_by` INT NOT NULL,
    `approver_role` VARCHAR(40) NOT NULL,
    `status` ENUM('pending', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending',
    `payload_json` LONGTEXT DEFAULT NULL,
    `decision_notes` TEXT DEFAULT NULL,
    `decided_by` INT DEFAULT NULL,
    `decided_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_workflow_approvals_queue` (`status`, `approver_role`, `created_at`),
    KEY `idx_workflow_approvals_record` (`workflow_type`, `record_id`, `action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `workflow_approvals` (`id`, `workflow_type`, `record_id`, `action`, `requested_by`, `approver_role`, `status`, `payload_json`, `decision_notes`, `decided_by`, `decided_at`) VALUES
(1, 'student_leave', 1, 'create', 5, 'guru', 'approved', '{"days":2,"reason":"Acara keluarga"}', 'Disetujui, surat izin diterbitkan.', 3, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(2, 'financial_expense', 1, 'create', 2, 'administrator', 'pending', '{"amount":680000,"title":"Belanja ATK"}', NULL, NULL, NULL),
(3, 'student_mutation', 1, 'update', 2, 'administrator', 'rejected', '{"from_class":"X MIPA 1","to_class":"XI MIPA 2"}', 'Dokumen mutasi belum lengkap.', 1, DATE_SUB(NOW(), INTERVAL 5 DAY)),
(4, 'student_leave', 2, 'create', 6, 'guru', 'cancelled', '{"days":1,"reason":"Kontrol dokter"}', 'Dibatalkan karena siswa mengajukan ulang.', 2, DATE_SUB(NOW(), INTERVAL 1 DAY));

CREATE TABLE IF NOT EXISTS `workflow_approval_history` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `approval_id` BIGINT UNSIGNED NOT NULL,
    `actor_id` INT NOT NULL,
    `event_type` VARCHAR(40) NOT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_approval_history_record` (`approval_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `workflow_approval_history` (`id`, `approval_id`, `actor_id`, `event_type`, `notes`) VALUES
(1, 1, 5, 'requested', 'Approval requested'),
(2, 1, 3, 'approved', 'Disetujui, surat izin diterbitkan.'),
(3, 2, 2, 'requested', 'Approval requested'),
(4, 3, 2, 'requested', 'Approval requested'),
(5, 3, 1, 'rejected', 'Dokumen mutasi belum lengkap.'),
(6, 4, 6, 'requested', 'Approval requested'),
(7, 4, 2, 'cancelled', 'Dibatalkan karena siswa mengajukan ulang.');

-- #############################################################################
-- MODUL 10B: RISIKO SISWA (indikator & tinjauan oleh BK)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `student_risk_reviews` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `indicator` VARCHAR(60) NOT NULL,
    `period_key` VARCHAR(20) NOT NULL,
    `severity` ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'medium',
    `evidence_json` LONGTEXT NOT NULL,
    `status` ENUM('open', 'in_review', 'resolved', 'dismissed') NOT NULL DEFAULT 'open',
    `assigned_to` INT DEFAULT NULL,
    `review_notes` TEXT DEFAULT NULL,
    `reviewed_by` INT DEFAULT NULL,
    `reviewed_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_student_risk_period` (`student_id`, `indicator`, `period_key`),
    KEY `idx_student_risk_queue` (`status`, `severity`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `student_risk_reviews` (`id`, `student_id`, `indicator`, `period_key`, `severity`, `evidence_json`, `status`, `assigned_to`, `review_notes`, `reviewed_by`, `reviewed_at`) VALUES
(1, 5, 'attendance', '2026-12', 'medium', '{"indicator_label":"Alpa berulang","window_days":30,"unexcused_absences":5,"attendance_records":22,"threshold":5}', 'open', 3, NULL, NULL, NULL),
(2, 6, 'academic', '2026-12', 'medium', '{"indicator_label":"Rata-rata asesmen rendah","window_days":90,"average_score":58.5,"assessment_count":4,"threshold":65}', 'in_review', 3, 'Perlu pendampingan belajar dan komunikasi dengan orang tua.', NULL, NULL),
(3, 7, 'attendance', '2026-11', 'high', '{"indicator_label":"Alpa berulang","window_days":30,"unexcused_absences":8,"attendance_records":20,"threshold":5}', 'resolved', 3, 'Orang tua sudah dihubungi dan siswa kembali aktif.', 3, '2026-11-28 10:00:00');

-- #############################################################################
-- MODUL 11: PRIVASI, PERSETUJUAN & RETENSI DATA
-- #############################################################################

CREATE TABLE IF NOT EXISTS `privacy_consents` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `purpose` VARCHAR(80) NOT NULL,
    `policy_version` VARCHAR(40) NOT NULL,
    `status` ENUM('granted', 'revoked') NOT NULL,
    `source` VARCHAR(40) NOT NULL DEFAULT 'portal',
    `recorded_by` INT DEFAULT NULL,
    `granted_at` DATETIME DEFAULT NULL,
    `revoked_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_privacy_consent_user` (`user_id`, `purpose`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `privacy_consents` (`id`, `user_id`, `purpose`, `policy_version`, `status`, `source`, `recorded_by`, `granted_at`, `revoked_at`) VALUES
(1, 5, 'portal_services', 'v2.1', 'granted', 'portal', 1, DATE_SUB(NOW(), INTERVAL 30 DAY), NULL),
(2, 4, 'parent_access', 'v2.1', 'granted', 'portal', 1, DATE_SUB(NOW(), INTERVAL 30 DAY), NULL),
(3, 7, 'analytics', 'v2.1', 'revoked', 'portal', 1, DATE_SUB(NOW(), INTERVAL 60 DAY), DATE_SUB(NOW(), INTERVAL 5 DAY)),
(4, 6, 'push_notifications', 'v2.1', 'granted', 'mobile_app', NULL, DATE_SUB(NOW(), INTERVAL 14 DAY), NULL);

CREATE TABLE IF NOT EXISTS `privacy_access_logs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `actor_id` INT DEFAULT NULL,
    `subject_user_id` INT NOT NULL,
    `data_category` VARCHAR(60) NOT NULL,
    `action` VARCHAR(40) NOT NULL,
    `reason` VARCHAR(255) DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_privacy_access_subject` (`subject_user_id`, `created_at`),
    KEY `idx_privacy_access_actor` (`actor_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `privacy_access_logs` (`id`, `actor_id`, `subject_user_id`, `data_category`, `action`, `reason`, `ip_address`) VALUES
(1, 3, 5, 'nilai_akademik', 'view', 'Penilaian tugas Bahasa Indonesia', '10.0.0.15'),
(2, 2, 4, 'data_keuangan', 'view', 'Verifikasi tagihan orang tua', '10.0.0.10'),
(3, 1, 7, 'data_pribadi', 'export', 'Permintaan salinan data oleh sekolah', '10.0.0.2'),
(4, 3, 6, 'hasil_ujian', 'view', 'Analisis butir soal', '10.0.0.15');

CREATE TABLE IF NOT EXISTS `data_retention_policies` (
    `record_type` VARCHAR(80) NOT NULL PRIMARY KEY,
    `retention_days` INT UNSIGNED NOT NULL DEFAULT 0,
    `auto_delete_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_by` INT DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `data_retention_policies` (`record_type`, `retention_days`, `auto_delete_enabled`, `updated_by`) VALUES
('audit_logs', 730, 1, 1),
('contact_messages', 365, 0, 1),
('user_notifications', 90, 1, 1),
('privacy_access_logs', 1095, 0, 1),
('live_chat_messages', 180, 1, 1);

-- #############################################################################
-- MODUL 12: NOTIFIKASI (preferensi, in-app, push, device, email)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `notification_preferences` (
    `user_id` INT NOT NULL,
    `category` VARCHAR(40) NOT NULL DEFAULT 'system',
    `in_app_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `push_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `notification_preferences` (`user_id`, `category`, `in_app_enabled`, `push_enabled`) VALUES
(5, 'akademik', 1, 1),
(5, 'keuangan', 1, 0),
(5, 'pengumuman', 1, 1),
(6, 'akademik', 1, 1),
(6, 'system', 0, 0),
(7, 'pengumuman', 1, 1);

CREATE TABLE IF NOT EXISTS `user_notifications` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `category` VARCHAR(40) NOT NULL DEFAULT 'system',
    `title` VARCHAR(200) NOT NULL,
    `body` TEXT NOT NULL,
    `target_url` VARCHAR(500) DEFAULT NULL,
    `read_at` DATETIME DEFAULT NULL,
    `push_status` ENUM('not_requested', 'pending', 'sent', 'failed', 'skipped') NOT NULL DEFAULT 'not_requested',
    `push_attempted_at` DATETIME DEFAULT NULL,
    `push_error` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_user_notifications_unread` (`user_id`, `read_at`, `created_at`),
    KEY `idx_user_notifications_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `user_notifications` (`id`, `user_id`, `category`, `title`, `body`, `target_url`, `read_at`, `push_status`, `push_attempted_at`, `push_error`) VALUES
(1, 5, 'keuangan', 'Tagihan SPP Oktober menunggu pembayaran', 'Tagihan SPP Oktober 2026 sebesar Rp 350.000 jatuh tempo 10 Oktober 2026.', 'dashboard/keuangan/payments.php', DATE_SUB(NOW(), INTERVAL 3 DAY), 'sent', DATE_SUB(NOW(), INTERVAL 3 DAY), NULL),
(2, 5, 'akademik', 'Nilai tugas Bahasa Indonesia sudah keluar', 'Nilai tugas analisis teks eksposisi Anda sudah tersedia di portal.', 'dashboard/akademik/gradebook.php', NULL, 'sent', DATE_SUB(NOW(), INTERVAL 1 DAY), NULL),
(3, 6, 'akademik', 'Jadwal ujian tengah semester diperbarui', 'Silakan cek jadwal terbaru di menu CBT.', 'dashboard/Modul-ujian/exams.php', NULL, 'pending', NULL, NULL),
(4, 7, 'pengumuman', 'Kegiatan Class Meeting pekan depan', 'Class meeting akan dilaksanakan pekan depan di lapangan utama.', 'dashboard/informasi/announcements.php', DATE_SUB(NOW(), INTERVAL 1 DAY), 'sent', DATE_SUB(NOW(), INTERVAL 2 DAY), NULL),
(5, 3, 'system', 'Backup database berhasil', 'Backup otomatis harian selesai pada 02.00 WIB.', 'dashboard/admin/backup.php', DATE_SUB(NOW(), INTERVAL 2 DAY), 'not_requested', NULL, NULL),
(6, 4, 'keuangan', 'Kuitansi pembayaran tersedia', 'Kuitansi pembayaran SPP dapat diunduh pada portal orang tua.', 'dashboard/keuangan/receipt.php', NULL, 'failed', NOW(), 'Endpoint push tidak aktif');

CREATE TABLE IF NOT EXISTS `push_subscriptions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `endpoint_hash` VARCHAR(64) NOT NULL UNIQUE,
    `endpoint` TEXT NOT NULL,
    `p256dh_key` VARCHAR(255) DEFAULT NULL,
    `auth_key` VARCHAR(255) DEFAULT NULL,
    `user_agent` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `push_subscriptions` (`id`, `user_id`, `endpoint_hash`, `endpoint`, `p256dh_key`, `auth_key`, `user_agent`) VALUES
(1, 5, '05172be1bf5620094016af879a142cf9173e82ed8c8bf67cf0e58e74a6cfd51f', 'https://fcm.googleapis.com/fcm/send/demo-endpoint-siswa-01', 'BOr5tXDemoKeySiswa01', 'demo-auth-siswa-01', 'Mozilla/5.0 (Linux; Android 14) Chrome/126'),
(2, 3, '671b1fcb57fe47677e4d878b0b40f842b3e334a3595172116c49b491f6d9afe4', 'https://fcm.googleapis.com/fcm/send/demo-endpoint-guru-02', 'BNc7DemoKeyGuru02', 'demo-auth-guru-02', 'Mozilla/5.0 (Windows NT 10.0) Chrome/126');

CREATE TABLE IF NOT EXISTS `device_tokens` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `token` VARCHAR(255) NOT NULL,
    `platform` VARCHAR(30) NOT NULL DEFAULT 'android',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_device_token` (`token`),
    KEY `idx_device_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `device_tokens` (`id`, `user_id`, `token`, `platform`) VALUES
(1, 5, 'demo-fcm-token-android-siswa-0001', 'android'),
(2, 3, 'demo-fcm-token-web-guru-0002', 'web');

CREATE TABLE IF NOT EXISTS `email_notification_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `recipient_email` VARCHAR(191) NOT NULL,
    `subject` VARCHAR(200) DEFAULT NULL,
    `category` VARCHAR(40) NOT NULL DEFAULT 'sistem',
    `status` ENUM('terkirim', 'gagal') NOT NULL DEFAULT 'gagal',
    `provider` VARCHAR(100) DEFAULT NULL,
    `response_payload` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_email_logs_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `email_notification_logs` (`id`, `recipient_email`, `subject`, `category`, `status`, `provider`, `response_payload`) VALUES
(1, 'siswa@sekolah.id', 'Kuitansi SPP Oktober 2026', 'keuangan', 'terkirim', 'SMTP Sekolah', '{"message_id":"demo-mail-001"}'),
(2, 'orangtua@sekolah.id', 'Pemberitahuan Tagihan SPP', 'keuangan', 'terkirim', 'SMTP Sekolah', '{"message_id":"demo-mail-002"}'),
(3, 'alumni@sekolah.id', 'Verifikasi Legalisir Ijazah', 'akademik', 'gagal', 'SMTP Sekolah', '{"error":"mailbox_unavailable"}');

-- #############################################################################
-- MODUL 13: INTEGRASI, FITUR SEKOLAH & RATE LIMIT API
-- #############################################################################

CREATE TABLE IF NOT EXISTS `integration_sync_runs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `integration_code` VARCHAR(60) NOT NULL,
    `direction` ENUM('import', 'export', 'push', 'pull') NOT NULL,
    `status` ENUM('running', 'succeeded', 'partial', 'failed') NOT NULL DEFAULT 'running',
    `initiated_by` INT DEFAULT NULL,
    `request_id` VARCHAR(80) DEFAULT NULL,
    `records_read` INT UNSIGNED NOT NULL DEFAULT 0,
    `records_created` INT UNSIGNED NOT NULL DEFAULT 0,
    `records_updated` INT UNSIGNED NOT NULL DEFAULT 0,
    `records_skipped` INT UNSIGNED NOT NULL DEFAULT 0,
    `error_message` TEXT DEFAULT NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME DEFAULT NULL,
    KEY `idx_sync_runs_status` (`integration_code`, `status`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `integration_sync_runs` (`id`, `integration_code`, `direction`, `status`, `initiated_by`, `request_id`, `records_read`, `records_created`, `records_updated`, `records_skipped`, `error_message`, `started_at`, `completed_at`) VALUES
(1, 'dapodik', 'pull', 'succeeded', 2, 'req-dapodik-20261218', 320, 12, 180, 128, NULL, '2026-12-18 01:00:00', '2026-12-18 01:04:30'),
(2, 'wa_gateway', 'push', 'partial', 1, 'req-wa-20261219', 150, 0, 148, 2, '2 pesan gagal: nomor tidak aktif', '2026-12-19 08:00:00', '2026-12-19 08:02:10'),
(3, 'payment_gateway', 'pull', 'failed', 2, 'req-pay-20261220', 0, 0, 0, 0, 'Koneksi ke gateway timeout setelah 15 detik', '2026-12-20 07:00:00', '2026-12-20 07:00:15');

CREATE TABLE IF NOT EXISTS `school_feature_settings` (
    `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
    `setting_value` LONGTEXT NOT NULL,
    `updated_by` INT DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `school_feature_settings` (`setting_key`, `setting_value`, `updated_by`) VALUES
('student_risk_thresholds', '{"unexcused_absences":5,"minimum_assessments":3,"low_score_threshold":65}', 1);

CREATE TABLE IF NOT EXISTS `api_rate_limits` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `endpoint_key` VARCHAR(60) NOT NULL,
    `ip_address` VARCHAR(45) NOT NULL,
    `hit_time` INT NOT NULL,
    INDEX `idx_rate_limit` (`endpoint_key`, `ip_address`, `hit_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `api_rate_limits` (`id`, `endpoint_key`, `ip_address`, `hit_time`) VALUES
(1, 'api_v1_attendance', '10.0.0.15', 1766200000),
(2, 'api_v1_attendance', '10.0.0.16', 1766200300),
(3, 'ppdb_public', '10.0.0.20', 1766200600);

-- #############################################################################
-- MODUL 14: SARPRAS - JADWAL PEMELIHARAAN PREVENTIF
-- #############################################################################

CREATE TABLE IF NOT EXISTS `facility_maintenance_schedules` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `item_name` VARCHAR(150) NOT NULL,
    `location` VARCHAR(150) NOT NULL,
    `interval_days` INT NOT NULL DEFAULT 90,
    `last_done_date` DATE DEFAULT NULL,
    `next_due_date` DATE NOT NULL,
    `notes` TEXT DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`next_due_date`),
    INDEX (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `facility_maintenance_schedules` (`id`, `item_name`, `location`, `interval_days`, `last_done_date`, `next_due_date`, `notes`, `is_active`, `created_by`) VALUES
(1, 'AC Split 1.5 PK', 'Ruang Guru Lt. 2', 90, DATE_SUB(CURRENT_DATE(), INTERVAL 30 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 60 DAY), 'Cuci filter dan cek freon.', 1, 2),
(2, 'Proyektor Epson EB-X06', 'Lab Komputer 1', 180, DATE_SUB(CURRENT_DATE(), INTERVAL 150 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 30 DAY), 'Bersihkan lensa dan ganti filter udara.', 1, 2),
(3, 'Genset 5000 Watt', 'Ruang Panel Listrik', 30, DATE_SUB(CURRENT_DATE(), INTERVAL 20 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 10 DAY), 'Cek oli dan bahan bakar.', 1, 2),
(4, 'Pompa Air Sumur', 'Area Belakang UKS', 60, DATE_SUB(CURRENT_DATE(), INTERVAL 45 DAY), DATE_ADD(CURRENT_DATE(), INTERVAL 15 DAY), 'Servis impeler dan seal.', 0, 2);

-- #############################################################################
-- MODUL 15: ANTREAN PEMBELAJARAN AI (pertanyaan pengguna yang perlu dijawab)
-- #############################################################################

CREATE TABLE IF NOT EXISTS `sentinel_nlp_learning_queue` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `question` VARCHAR(500) NOT NULL,
    `occurrences` INT NOT NULL DEFAULT 1,
    `suggested_answer` TEXT DEFAULT NULL,
    `status` ENUM('pending', 'approved', 'dismissed') NOT NULL DEFAULT 'pending',
    `last_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_snlq_question` (`question`),
    INDEX `idx_snlq_status` (`status`, `last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `sentinel_nlp_learning_queue` (`id`, `question`, `occurrences`, `suggested_answer`, `status`) VALUES
(1, 'Bagaimana cara mengajukan surat keterangan aktif sekolah?', 7, 'Ajukan melalui menu Layanan Surat > Permohonan Surat, pilih Surat Keterangan Aktif Siswa.', 'pending'),
(2, 'Kapan jadwal pembayaran SPP bulanan?', 4, 'Tagihan SPP diterbitkan setiap awal bulan dan dapat dibayar sampai tanggal 10.', 'approved'),
(3, 'Bagaimana cara reset password portal siswa?', 3, NULL, 'pending');

-- #############################################################################
-- MODUL 15B: TABEL RUNTIME TAMBAHAN YANG AMAN DIISI CONTOH
-- (definisi tabel sudah ada di sql/database.sql; hanya menambah data)
-- #############################################################################

-- Log scan presensi QR/RFID siswa
INSERT IGNORE INTO `attendance_scan_events` (`id`, `request_id`, `recorded_by`, `student_id`, `attend_mode`, `is_late`, `scan_time`, `status_message`, `client_scanned_at`) VALUES
(1, 'a1f0c9e2-5b7d-4c1e-9f2a-0d3e8b6c4a11', 3, 5, 'masuk', 0, DATE_SUB(NOW(), INTERVAL 2 DAY), 'Presensi masuk berhasil: Hadir tepat waktu', '2026-12-18 07:02:11'),
(2, 'b2e1d0f3-6c8e-4d2f-8a3b-1e4f9c7d5b22', 3, 6, 'masuk', 1, DATE_SUB(NOW(), INTERVAL 2 DAY), 'Presensi masuk berhasil: Terlambat 12 menit', '2026-12-18 07:17:42'),
(3, 'c3f2e1a4-7d9f-4e3a-9b4c-2f5a0d8e6c33', 3, 5, 'pulang', 0, DATE_SUB(NOW(), INTERVAL 2 DAY), 'Presensi pulang berhasil dicatat', '2026-12-18 15:31:05'),
(4, 'd4a3f2b5-8e0a-4f4b-8c5d-3a6b1e9f7d44', 3, 7, 'masuk', 0, DATE_SUB(NOW(), INTERVAL 1 DAY), 'Presensi masuk berhasil: Hadir tepat waktu', '2026-12-19 06:58:20');

-- Status finalisasi rapor (draft - aman, akan diperbarui otomatis oleh reportFinalize)
INSERT IGNORE INTO `student_report_finalizations` (`id`, `student_id`, `academic_year`, `semester`, `status`, `snapshot_json`, `average_score`, `finalized_by`, `finalized_at`, `approved_by`, `approved_at`) VALUES
(1, 5, '2026/2027', 'Ganjil', 'draft', NULL, NULL, NULL, NULL, NULL, NULL),
(2, 6, '2026/2027', 'Ganjil', 'draft', NULL, NULL, NULL, NULL, NULL, NULL);

-- Sesi memori AI (format JSON sesuai ConversationMemory)
INSERT IGNORE INTO `sentinel_nlp_sessions` (`session_id`, `memory_data`) VALUES
('demo_siswa_001', '{"session_id":"demo_siswa_001","created_at":"2026-12-10 08:00:00","updated_at":"2026-12-10 08:05:00","profile":{"name":"Ahmad Fauzi","role":"siswa","location":null,"hobby":null,"skills":[]},"last_entity":null,"entities":[],"facts":["Siswa kelas X MIPA 1"],"session_learned":["Menanyakan jadwal pembayaran SPP"],"topics":["keuangan","ppdb"],"emotional_trajectory":[],"episodic_fragments":[]}');

-- Dokumen RAG contoh (format sesuai DocumentRAG::ingestDocument)
INSERT IGNORE INTO `sentinel_nlp_documents` (`id`, `session_id`, `title`, `source`, `doc_data`) VALUES
('doc_demo_001', 'demo_siswa_001', 'Tata Tertib Sekolah', 'user_upload', '{"id":"doc_demo_001","title":"Tata Tertib Sekolah","source":"user_upload","created_at":"2026-12-10 08:01:00","total_words":13,"chunk_count":1,"content_raw":"Siswa wajib hadir tepat waktu, memakai seragam lengkap, dan menjaga kebersihan lingkungan sekolah.","chunks":[{"index":0,"text":"Siswa wajib hadir tepat waktu, memakai seragam lengkap, dan menjaga kebersihan lingkungan sekolah.","word_count":13}]}');

-- #############################################################################
-- MODUL 16: DEFAULT KONFIGURASI SEKOLAH YANG BELUM PERNAH DI-SEED
-- (INSERT IGNORE: tidak menimpa pengaturan admin yang sudah ada)
-- #############################################################################

INSERT IGNORE INTO `school_settings` (`setting_key`, `setting_value`) VALUES
('academic_semester', 'Ganjil'),
('ppdb_status', 'buka'),
('ppdb_wave_name', 'Gelombang 1'),
('ppdb_quota', '150'),
('ppdb_closed_message', 'Pendaftaran Peserta Didik Baru (PPDB) saat ini sedang ditutup atau batas kuota telah terpenuhi.'),
('ppdb_registration_fee', '50000'),
('ppdb_admission_fee', '250000'),
('ppdb_contact_phone', '081234567890'),
('livechat_ai_enabled', '1'),
('livechat_ai_bot_name', 'AI Asisten Sekolah'),
('livechat_ai_auto_handoff', '1'),
('bpjs_health_pct', '1'),
('bpjs_jht_pct', '2'),
('bpjs_jp_pct', '1'),
('pph21_enabled', '1'),
('pph21_ptkp_tahunan', '54000000'),
('report_weight_tugas', '20'),
('report_weight_uh', '20'),
('report_weight_sts', '25'),
('report_weight_sas', '25'),
('report_weight_presensi', '0'),
('doc_city', 'Jakarta Selatan'),
('school_city', 'Jakarta Selatan'),
('api_gateway_key', ''),
('letter_school_code', 'SMA-BBN');

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
-- SELESAI. 46 tabel modul kini tersedia beserta data contoh yang saling terkait.
-- =============================================================================
