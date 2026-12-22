<?php
require_once __DIR__ . "/../../config/database.php";

// Akses diberikan kepada Administrator dan Staf Tata Usaha
requireRole(['administrator', 'staf']);
// Pengelolaan akun kesiswaan minimal memerlukan tingkatan Staf Administrasi.
requireStaffCapability('students.manage');

// -------------------------------------------------------------
// SELF-HEALING DATABASE MIGRATION (DEFENSIVE RUNTIME COMPATIBILITY)
// Memastikan tabel gtk_profiles dan kolom kesiswaan modern tersedia di database host
// -------------------------------------------------------------
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `gtk_profiles` (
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
            `major` VARCHAR(100) DEFAULT 'Pendidikan',
            `birth_place` VARCHAR(100) DEFAULT 'Jakarta',
            `birth_date` DATE DEFAULT NULL,
            `employment_status` ENUM('PNS', 'PPPK', 'GTY', 'PTT', 'Honorer') DEFAULT 'GTY',
            `certification_status` ENUM('sudah', 'belum') DEFAULT 'sudah',
            `file_sk_pangkat` VARCHAR(255) DEFAULT NULL,
            `file_sk_kgb` VARCHAR(255) DEFAULT NULL,
            `file_ijazah` VARCHAR(255) DEFAULT NULL,
            `file_sertifikat` VARCHAR(255) DEFAULT NULL,
            `notes` TEXT DEFAULT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e_gtk_init) {}

$alter_users_schema = [
    "ALTER TABLE `users` ADD COLUMN `status` ENUM('aktif', 'skorsing', 'dikeluarkan', 'mutasi', 'lulus') NOT NULL DEFAULT 'aktif' AFTER `role`",
    "ALTER TABLE `users` ADD COLUMN `status_reason` TEXT DEFAULT NULL AFTER `status`",
    "ALTER TABLE `users` ADD COLUMN `status_updated_at` DATETIME DEFAULT NULL AFTER `status_reason`",
    "ALTER TABLE `users` ADD COLUMN `status_updated_by` INT DEFAULT NULL AFTER `status_updated_at`",
    "ALTER TABLE `users` ADD COLUMN `nip` VARCHAR(35) DEFAULT NULL AFTER `nisn`",
    "ALTER TABLE `users` ADD COLUMN `title_degree` VARCHAR(100) DEFAULT NULL AFTER `name`",
    "ALTER TABLE `users` ADD COLUMN `signature_image` VARCHAR(255) DEFAULT NULL AFTER `address`",
    "ALTER TABLE `gtk_profiles` ADD COLUMN `staff_department` VARCHAR(100) DEFAULT 'Tata Usaha Umum' AFTER `position`",
    "ALTER TABLE `gtk_profiles` ADD COLUMN `staff_level` VARCHAR(30) DEFAULT NULL AFTER `staff_department`"
];
foreach ($alter_users_schema as $aq) {
    try { $pdo->exec($aq); } catch (Exception $e_col) {}
}

// Deteksi ketersediaan kolom & tabel secara aman untuk query tahan banting
$has_status_col     = false;
$has_reason_col     = false;
$has_updated_at_col = false;
$has_gtk_table      = false;
$has_dept_col       = false;
$has_level_col      = false;

try {
    $c_status = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'status'")->fetch();
    $has_status_col = !empty($c_status);
    $c_reason = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'status_reason'")->fetch();
    $has_reason_col = !empty($c_reason);
    $c_upd = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'status_updated_at'")->fetch();
    $has_updated_at_col = !empty($c_upd);
    $t_gtk = $pdo->query("SHOW TABLES LIKE 'gtk_profiles'")->fetch();
    $has_gtk_table = !empty($t_gtk);
    if ($has_gtk_table) {
        $c_dept = $pdo->query("SHOW COLUMNS FROM `gtk_profiles` LIKE 'staff_department'")->fetch();
        $has_dept_col = !empty($c_dept);
        $c_level = $pdo->query("SHOW COLUMNS FROM `gtk_profiles` LIKE 'staff_level'")->fetch();
        $has_level_col = !empty($c_level);
    }
} catch (Exception $e_schema_det) {
    // Abaikan jika database memiliki hak SHOW terbatas
}

// Handler Unduh Template CSV Siswa
if (isset($_GET['download_template']) && $_GET['download_template'] === 'csv_siswa') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=template_import_siswa.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, [
        __t('admin.users.csv_name', 'Nama Lengkap'),
        __t('admin.users.csv_email', 'Email'),
        __t('admin.users.csv_nisn', 'NISN'),
        __t('admin.users.csv_class', 'Nama Kelas'),
        __t('admin.users.csv_phone', 'No HP'),
        __t('admin.users.csv_address', 'Alamat'),
        __t('admin.users.csv_password', 'Password')
    ]);
    fputcsv($output, ['Budi Santoso', 'budi.santoso@siswa.sekolah.sch.id', '0081234567', 'X MIPA 1', '081234567890', 'Jl. Pendidikan No. 10 Jakarta', 'Siswa2026!']);
    fputcsv($output, ['Citra Dewi', 'citra.dewi@siswa.sekolah.sch.id', '0089876543', 'X MIPA 2', '089876543210', 'Jl. Merdeka No. 45 Jakarta', 'Siswa2026!']);
    fclose($output);
    exit;
}

$message = "";
$message_type = "";

// -------------------------------------------------------------
// 1. HAPUS PENGGUNA
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'delete_user') {
    if (!validateCsrfToken()) {
        $message = __t('admin.users.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $delete_id = (int) ($_POST['user_id'] ?? 0);

        if ($delete_id === (int) $_SESSION['user_id']) {
            $message = __t('admin.users.msg_delete_self', 'Anda tidak dapat menghapus akun Anda sendiri!');
            $message_type = "error";
        } else {
            // Ambil info target pengguna terlebih dahulu
            $stmt_target = $pdo->prepare("SELECT id, name, role FROM users WHERE id = ?");
            $stmt_target->execute([$delete_id]);
            $target_user = $stmt_target->fetch();

            if (!$target_user) {
                $message = __t('admin.users.msg_user_not_found', 'Pengguna tidak ditemukan.');
                $message_type = "error";
            } elseif ($_SESSION['user_role'] === 'staf' && !in_array($target_user['role'], ['siswa', 'orang_tua'], true)) {
                $message = __tf('admin.users.msg_delete_forbidden', ['role' => getRoleLabel($target_user['role'])], "Staf Tata Usaha tidak memiliki wewenang untuk menghapus akun " . getRoleLabel($target_user['role']) . ".");
                $message_type = "error";
            } else {
                try {
                    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                    $stmt->execute([$delete_id]);
                    logActivity($pdo, 'DELETE_USER', "Menghapus akun: " . $target_user['name'] . " (" . $target_user['role'] . ")");
                    $message = __tf('admin.users.msg_deleted', ['name' => htmlspecialchars($target_user['name'])], "Pengguna " . htmlspecialchars($target_user['name']) . " berhasil dihapus dari sistem.");
                    $message_type = "success";
                } catch (PDOException $e) {
                    error_log("Delete user error: " . $e->getMessage());
                    $message = __t('admin.users.msg_delete_failed', 'Gagal menghapus pengguna. Akun kemungkinan masih terhubung dengan data akademik atau transaksi lain.');
                    $message_type = "error";
                }
            }
        }
    }
}

// -------------------------------------------------------------
// 2. SIMPAN TAMBAH PENGGUNA
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'create_user') {
    if (!validateCsrfToken()) {
        $message = __t('admin.users.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $role = $_POST['role'] ?? 'siswa';
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if (!array_key_exists($role, ROLES)) {
            $role = 'siswa';
        }

        // Proteksi: Staf TU hanya boleh menambah role siswa atau orang_tua
        if ($_SESSION['user_role'] === 'staf' && !in_array($role, ['siswa', 'orang_tua'], true)) {
            $message = __t('admin.users.msg_staff_create_forbidden', 'Staf Tata Usaha hanya diizinkan menambahkan akun Siswa atau Orang Tua.');
            $message_type = "error";
        } elseif ($name === '' || $email === '' || $password === '') {
            $message = __t('admin.users.msg_fields_required', 'Nama, email, dan password wajib diisi.');
            $message_type = "error";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = __t('admin.users.msg_invalid_email', 'Format email tidak valid.');
            $message_type = "error";
        } elseif (strlen($password) < 6) {
            $message = __t('admin.users.msg_password_min', 'Password minimal 6 karakter.');
            $message_type = "error";
        } else {
            $stmt_check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt_check->execute([$email]);
            if ($stmt_check->fetch()) {
                $message = __t('admin.users.msg_email_used', 'Email sudah digunakan oleh akun lain.');
                $message_type = "error";
            } else {
                $hashed = password_hash($password, PASSWORD_DEFAULT);
                $stmt_ins = $pdo->prepare("INSERT INTO users (name, email, password, role, phone, address) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt_ins->execute([$name, $email, $hashed, $role, $phone, $address]);
                $new_user_id = (int)$pdo->lastInsertId();
                // Staf baru dimulai dari tingkatan operasional terendah (least privilege).
                if ($role === 'staf' && $has_gtk_table && $has_level_col) {
                    try {
                        $stmt_new_lvl = $pdo->prepare("
                            INSERT INTO gtk_profiles (user_id, staff_level)
                            VALUES (?, 'pelaksana')
                            ON DUPLICATE KEY UPDATE staff_level = COALESCE(staff_level, VALUES(staff_level))
                        ");
                        $stmt_new_lvl->execute([$new_user_id]);
                    } catch (Exception $e_new_lvl) {}
                }
                logActivity($pdo, 'CREATE_USER', "Menambahkan akun baru: $name ($role)");
                $message = __tf('admin.users.msg_created', ['name' => htmlspecialchars($name)], "Pengguna baru (" . htmlspecialchars($name) . ") berhasil ditambahkan.");
                $message_type = "success";
            }
        }
    } // end CSRF check
}

// -------------------------------------------------------------
// 3. SIMPAN EDIT PENGGUNA
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'edit_user') {
    if (!validateCsrfToken()) {
        $message = __t('admin.users.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $edit_id = (int) ($_POST['user_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $role = $_POST['role'] ?? 'siswa';
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $new_password = $_POST['new_password'] ?? '';

        if (!array_key_exists($role, ROLES)) {
            $role = 'siswa';
        }

        // Cek target akun yang ingin diedit
        $stmt_cur = $pdo->prepare("SELECT id, name, role FROM users WHERE id = ?");
        $stmt_cur->execute([$edit_id]);
        $target_user = $stmt_cur->fetch();

        if (!$target_user) {
            $message = __t('admin.users.msg_user_not_found', 'Pengguna tidak ditemukan.');
            $message_type = "error";
        } elseif ($_SESSION['user_role'] === 'staf' && (!in_array($target_user['role'], ['siswa', 'orang_tua'], true) || !in_array($role, ['siswa', 'orang_tua'], true))) {
            $message = __t('admin.users.msg_staff_edit_forbidden', 'Staf Tata Usaha hanya memiliki wewenang mengelola data akun Siswa dan Orang Tua.');
            $message_type = "error";
        } elseif ($edit_id === (int) $_SESSION['user_id'] && $role !== $_SESSION['user_role']) {
            $message = __t('admin.users.msg_self_role_change', 'Anda tidak dapat mengubah role akun Anda sendiri!');
            $message_type = "error";
        } elseif ($name === '' || $email === '') {
            $message = __t('admin.users.msg_name_email_required', 'Nama dan email wajib diisi.');
            $message_type = "error";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = __t('admin.users.msg_invalid_email', 'Format email tidak valid.');
            $message_type = "error";
        } else {
            // Cek duplikasi email pada user lain
            $stmt_check = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $stmt_check->execute([$email, $edit_id]);
            if ($stmt_check->fetch()) {
                $message = __t('admin.users.msg_email_used', 'Email sudah digunakan oleh akun lain.');
                $message_type = "error";
            } else {
                $status = $_POST['status'] ?? 'aktif';
                $status_reason = trim($_POST['status_reason'] ?? '');
                $valid_statuses = ['aktif', 'skorsing', 'dikeluarkan', 'mutasi', 'lulus'];
                if (!in_array($status, $valid_statuses, true)) {
                    $status = 'aktif';
                }

                $nip = trim($_POST['nip'] ?? ($target_user['nip'] ?? ''));
                $title_degree = trim($_POST['title_degree'] ?? ($target_user['title_degree'] ?? ''));
                $sig_update_sql = "";
                $sig_update_param = null;

                if (isset($_POST['reset_signature']) && $_POST['reset_signature'] === '1') {
                    $sig_update_sql = ", signature_image = 'uploads/signatures/default_teacher_ttd.svg'";
                } elseif (isset($_FILES['signature_file']) && $_FILES['signature_file']['error'] === UPLOAD_ERR_OK) {
                    $sigRes = saveSecureUpload(
                        $_FILES['signature_file'],
                        'signatures',
                        ['png', 'webp', 'jpg', 'jpeg'],
                        [],
                        2 * 1024 * 1024,
                        "teacher_{$edit_id}"
                    );
                    if ($sigRes['success']) {
                        $sig_update_sql = ", signature_image = ?";
                        $sig_update_param = $sigRes['path'];
                    }
                }

                if ($new_password !== '') {
                    if (strlen($new_password) < 8 || !preg_match('/[A-Z]/', $new_password) || !preg_match('/[a-z]/', $new_password) || !preg_match('/[0-9]/', $new_password) || !preg_match('/[!@#$%^&*()_+\-=\[\]{};\':"\\\\|,.<>\/?]/', $new_password)) {
                        $message = __t('admin.users.msg_strong_password', 'Password baru minimal 8 karakter dan wajib memadukan huruf besar, huruf kecil, angka, dan simbol khusus.');
                        $message_type = "error";
                    } else {
                        $hashed = password_hash($new_password, PASSWORD_DEFAULT);
                        try {
                            if ($has_status_col) {
                                $sql = "UPDATE users 
                                        SET name = ?, email = ?, role = ?, phone = ?, address = ?, password = ?, 
                                            status = ?, status_reason = ?, status_updated_at = NOW(), status_updated_by = ?,
                                            nip = ?, title_degree = ? {$sig_update_sql}
                                        WHERE id = ?";
                                $params = [$name, $email, $role, $phone, $address, $hashed, $status, $status_reason ?: null, $_SESSION['user_id'], $nip ?: null, $title_degree ?: null];
                                if ($sig_update_param !== null) {
                                    $params[] = $sig_update_param;
                                }
                                $params[] = $edit_id;
                                $stmt_up = $pdo->prepare($sql);
                                $stmt_up->execute($params);
                            } else {
                                $sql = "UPDATE users SET name = ?, email = ?, role = ?, phone = ?, address = ?, password = ? WHERE id = ?";
                                $stmt_up = $pdo->prepare($sql);
                                $stmt_up->execute([$name, $email, $role, $phone, $address, $hashed, $edit_id]);
                            }
                        } catch (Exception $e_up_full) {
                            $sql = "UPDATE users SET name = ?, email = ?, role = ?, phone = ?, address = ?, password = ? WHERE id = ?";
                            $stmt_up = $pdo->prepare($sql);
                            $stmt_up->execute([$name, $email, $role, $phone, $address, $hashed, $edit_id]);
                        }

                        // Sinkronisasi sub-bidang & tingkatan staf TU jika tabel gtk_profiles tersedia
                        if ($role === 'staf' && isset($_POST['staff_department']) && $has_gtk_table) {
                            try {
                                $dept = trim($_POST['staff_department']);
                                $level = trim($_POST['staff_level'] ?? '');
                                if ($level !== '' && !array_key_exists($level, STAFF_LEVELS)) {
                                    $level = '';
                                }
                                if ($has_level_col) {
                                    $stmt_gtk = $pdo->prepare("
                                        INSERT INTO gtk_profiles (user_id, staff_department, staff_level)
                                        VALUES (?, ?, ?)
                                        ON DUPLICATE KEY UPDATE
                                            staff_department = VALUES(staff_department),
                                            staff_level = COALESCE(VALUES(staff_level), staff_level)
                                    ");
                                    $stmt_gtk->execute([$edit_id, $dept, $level !== '' ? $level : null]);
                                } else {
                                    $stmt_gtk = $pdo->prepare("
                                        INSERT INTO gtk_profiles (user_id, staff_department) 
                                        VALUES (?, ?) 
                                        ON DUPLICATE KEY UPDATE staff_department = VALUES(staff_department)
                                    ");
                                    $stmt_gtk->execute([$edit_id, $dept]);
                                }
                            } catch (Exception $e_gtk_up) {}
                        }

                        logActivity($pdo, 'EDIT_USER', "Memperbarui akun dan password: $name ($role), status: $status");
                        $message = __t('admin.users.msg_updated_with_password', 'Data pengguna, kredensial, dan password berhasil diperbarui.');
                        $message_type = "success";
                    }
                } else {
                    try {
                        if ($has_status_col) {
                            $sql = "UPDATE users 
                                    SET name = ?, email = ?, role = ?, phone = ?, address = ?, 
                                        status = ?, status_reason = ?, status_updated_at = NOW(), status_updated_by = ?,
                                        nip = ?, title_degree = ? {$sig_update_sql}
                                    WHERE id = ?";
                            $params = [$name, $email, $role, $phone, $address, $status, $status_reason ?: null, $_SESSION['user_id'], $nip ?: null, $title_degree ?: null];
                            if ($sig_update_param !== null) {
                                $params[] = $sig_update_param;
                            }
                            $params[] = $edit_id;
                            $stmt_up = $pdo->prepare($sql);
                            $stmt_up->execute($params);
                        } else {
                            $sql = "UPDATE users SET name = ?, email = ?, role = ?, phone = ?, address = ? WHERE id = ?";
                            $stmt_up = $pdo->prepare($sql);
                            $stmt_up->execute([$name, $email, $role, $phone, $address, $edit_id]);
                        }
                    } catch (Exception $e_up_no_pwd) {
                        $sql = "UPDATE users SET name = ?, email = ?, role = ?, phone = ?, address = ? WHERE id = ?";
                        $stmt_up = $pdo->prepare($sql);
                        $stmt_up->execute([$name, $email, $role, $phone, $address, $edit_id]);
                    }

                    // Sinkronisasi sub-bidang & tingkatan staf TU jika tabel gtk_profiles tersedia
                    if ($role === 'staf' && isset($_POST['staff_department']) && $has_gtk_table) {
                        try {
                            $dept = trim($_POST['staff_department']);
                            $level = trim($_POST['staff_level'] ?? '');
                            if ($level !== '' && !array_key_exists($level, STAFF_LEVELS)) {
                                $level = '';
                            }
                            if ($has_level_col) {
                                $stmt_gtk = $pdo->prepare("
                                    INSERT INTO gtk_profiles (user_id, staff_department, staff_level)
                                    VALUES (?, ?, ?)
                                    ON DUPLICATE KEY UPDATE
                                        staff_department = VALUES(staff_department),
                                        staff_level = COALESCE(VALUES(staff_level), staff_level)
                                ");
                                $stmt_gtk->execute([$edit_id, $dept, $level !== '' ? $level : null]);
                            } else {
                                $stmt_gtk = $pdo->prepare("
                                    INSERT INTO gtk_profiles (user_id, staff_department) 
                                    VALUES (?, ?) 
                                    ON DUPLICATE KEY UPDATE staff_department = VALUES(staff_department)
                                ");
                                $stmt_gtk->execute([$edit_id, $dept]);
                            }
                        } catch (Exception $e_gtk_up2) {}
                    }

                    logActivity($pdo, 'EDIT_USER', "Memperbarui akun: $name ($role), status: $status");
                    $message = __t('admin.users.msg_updated', 'Data pengguna dan kredensial berhasil diperbarui.');
                    $message_type = "success";
                }

                // Jika mengedit akun diri sendiri, perbarui data session juga
                if ($edit_id === (int) $_SESSION['user_id']) {
                    $_SESSION['user_name'] = $name;
                    $_SESSION['user_email'] = $email;
                }
            }
        }
    } // end CSRF check
}

// -------------------------------------------------------------
// 3B. IMPOR SISWA MASSAL (CSV)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_type']) && $_POST['form_type'] === 'import_csv_students') {
    if (!validateCsrfToken()) {
        $message = __t('admin.users.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
            $csv_tmp = $_FILES['csv_file']['tmp_name'];
            $file_ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));

            if (!in_array($file_ext, ['csv', 'txt'], true)) {
                $message = __t('admin.users.msg_csv_extension', 'Format berkas harus berupa file CSV (.csv).');
                $message_type = "error";
            } else {
                $handle = fopen($csv_tmp, 'r');
                $imported_count = 0;
                $skipped_count = 0;
                $row_idx = 0;

                // Siapkan pemetaan nama kelas -> class_id secara defensif
                $classes_map = [];
                try {
                    $classes_map = $pdo->query("SELECT LOWER(name), id FROM classes")->fetchAll(PDO::FETCH_KEY_PAIR);
                } catch (Exception $e_cls) {
                    $classes_map = [];
                }

                while (($row = fgetcsv($handle, 1000, ",")) !== false) {
                    $row_idx++;
                    if ($row_idx === 1) {
                        // Lewati baris header judul
                        continue;
                    }
                    if (empty($row[0]) || empty($row[1])) {
                        continue;
                    }

                    $name     = trim($row[0]);
                    $email    = trim($row[1]);
                    $nisn     = trim($row[2] ?? '');
                    $c_name   = strtolower(trim($row[3] ?? ''));
                    $phone    = trim($row[4] ?? '');
                    $address  = trim($row[5] ?? '');
                    $pass_raw = !empty($row[6]) ? trim($row[6]) : 'Siswa' . date('Y') . '!';

                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $skipped_count++;
                        continue;
                    }

                    $class_id = $classes_map[$c_name] ?? null;

                    // Cek duplikasi email
                    $stmt_chk = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                    $stmt_chk->execute([$email]);
                    if ($stmt_chk->fetch()) {
                        $skipped_count++;
                        continue;
                    }

                    $hashed_pwd = password_hash($pass_raw, PASSWORD_DEFAULT);
                    try {
                        $stmt_ins = $pdo->prepare("
                            INSERT INTO users (name, email, password, role, nisn, class_id, phone, address)
                            VALUES (?, ?, ?, 'siswa', ?, ?, ?, ?)
                        ");
                        $stmt_ins->execute([$name, $email, $hashed_pwd, $nisn, $class_id, $phone, $address]);
                        $imported_count++;
                    } catch (Exception $e_ins_csv) {
                        // Coba insert dasar jika kolom tambahan belum lengkap
                        try {
                            $stmt_ins2 = $pdo->prepare("
                                INSERT INTO users (name, email, password, role, phone, address)
                                VALUES (?, ?, ?, 'siswa', ?, ?)
                            ");
                            $stmt_ins2->execute([$name, $email, $hashed_pwd, $phone, $address]);
                            $imported_count++;
                        } catch (Exception $e_ins_csv2) {
                            $skipped_count++;
                        }
                    }
                }
                fclose($handle);

                logActivity($pdo, 'IMPORT_STUDENTS_CSV', "Mengimpor $imported_count siswa massal via CSV ($skipped_count dilewati)");
                $message = __tf('admin.users.msg_import_done', ['imported' => $imported_count, 'skipped' => $skipped_count], "Proses impor selesai: Berhasil menambahkan $imported_count siswa baru ($skipped_count baris dilewati/duplikat).");
                $message_type = "success";
            }
        } else {
            $message = __t('admin.users.msg_csv_required', 'Pilih berkas CSV untuk diimpor.');
            $message_type = "error";
        }
    }
}

// -------------------------------------------------------------
// 4. DATA EDIT (Jika sedang mode edit)
// -------------------------------------------------------------
$editing_user = null;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $edit_id = (int) $_GET['id'];
    try {
        if ($has_gtk_table && ($has_dept_col || $has_level_col)) {
            $dept_sel = $has_dept_col ? "g.staff_department" : "'' AS staff_department";
            $level_sel = $has_level_col ? "g.staff_level" : "'' AS staff_level";
            $stmt_fetch = $pdo->prepare("
                SELECT u.*, {$dept_sel}, {$level_sel}
                FROM users u 
                LEFT JOIN gtk_profiles g ON u.id = g.user_id 
                WHERE u.id = ?
            ");
        } else {
            $stmt_fetch = $pdo->prepare("SELECT u.*, '' as staff_department, '' as staff_level FROM users u WHERE u.id = ?");
        }
        $stmt_fetch->execute([$edit_id]);
        $editing_user = $stmt_fetch->fetch();
    } catch (Exception $e_edit_fetch) {
        $editing_user = null;
    }

    // Validasi keamanan: cegah staf membuka modal edit untuk role selain siswa/ortu
    if ($editing_user && $_SESSION['user_role'] === 'staf' && !in_array($editing_user['role'], ['siswa', 'orang_tua'], true)) {
        $message = __t('admin.users.msg_staff_edit_forbidden_short', 'Staf Tata Usaha hanya memiliki wewenang untuk mengedit akun Siswa dan Orang Tua.');
        $message_type = "error";
        $editing_user = null;
    }
}

// Role yang diizinkan untuk dikelola oleh pengguna yang sedang login
$manageable_roles = ($_SESSION['user_role'] === 'staf')
    ? ['siswa' => ROLES['siswa'], 'orang_tua' => ROLES['orang_tua']]
    : ROLES;

// -------------------------------------------------------------
// 5. QUERY DAFTAR PENGGUNA (Search, Filter Role & Status) + Server-Side Pagination
// -------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$filter_role = trim($_GET['role'] ?? '');
$filter_status = trim($_GET['status'] ?? '');
$requested_limit = (int)($_GET['limit'] ?? 25);
$limit = in_array($requested_limit, [10, 25, 50, 100], true) ? $requested_limit : 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

// Klausa Where Dinamis
$where_clauses = ["1=1"];
$params = [];

if ($search !== '') {
    $where_clauses[] = "(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)";
    $term = "%$search%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

if ($filter_role !== '' && array_key_exists($filter_role, ROLES)) {
    $where_clauses[] = "u.role = ?";
    $params[] = $filter_role;
}

if ($has_status_col && $filter_status !== '' && in_array($filter_status, ['aktif', 'skorsing', 'dikeluarkan', 'mutasi', 'lulus'], true)) {
    $where_clauses[] = "u.status = ?";
    $params[] = $filter_status;
}

$where_sql = implode(" AND ", $where_clauses);

// 1. Hitung Total Data dengan Parameterized COUNT (Dilindungi Try-Catch)
$total_users = 0;
try {
    $stmt_count = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE $where_sql");
    $stmt_count->execute($params);
    $total_users = (int)$stmt_count->fetchColumn();
} catch (Exception $e_cnt) {
    try {
        $total_users = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    } catch (Exception $e_cnt2) {
        $total_users = 0;
    }
}

$total_pages = max(1, (int)ceil($total_users / $limit));
if ($page > $total_pages && $total_users > 0) {
    $page = $total_pages;
    $offset = ($page - 1) * $limit;
}

// 2. Ambil Potongan Data dengan LIMIT & OFFSET Secara Adaptif & Tahan Banting
$status_col_expr   = $has_status_col ? "u.status" : "'aktif' AS status";
$reason_col_expr   = $has_reason_col ? "u.status_reason" : "'' AS status_reason";
$upd_col_expr      = $has_updated_at_col ? "u.status_updated_at" : "NULL AS status_updated_at";
$dept_col_expr     = ($has_gtk_table && $has_dept_col) ? "g.staff_department" : "'' AS staff_department";
$level_col_expr    = ($has_gtk_table && $has_level_col) ? "g.staff_level" : "'' AS staff_level";
$gtk_join_clause   = ($has_gtk_table && ($has_dept_col || $has_level_col)) ? "LEFT JOIN gtk_profiles g ON u.id = g.user_id" : "";

$sql = "SELECT u.id, u.name, u.email, u.role, u.phone, u.address, u.created_at, 
               {$status_col_expr}, {$reason_col_expr}, {$upd_col_expr}, {$dept_col_expr}, {$level_col_expr}
        FROM users u 
        {$gtk_join_clause} 
        WHERE $where_sql 
        ORDER BY u.id DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

$users_list = [];
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users_list = $stmt->fetchAll();
} catch (Exception $e_query_main) {
    // Fallback query tanpa join dan tanpa kolom dinamis jika ada galat tak terduga
    try {
        $stmt_fallback = $pdo->prepare("SELECT u.id, u.name, u.email, u.role, u.phone, u.address, u.created_at FROM users u ORDER BY u.id DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset);
        $stmt_fallback->execute();
        $users_list = $stmt_fallback->fetchAll();
    } catch (Exception $e_fb) {
        $users_list = [];
    }
}

// Normalisasi atribut pengguna agar rendering tabel terbebas dari notice/warning/error
foreach ($users_list as &$uRow) {
    if (!isset($uRow['status']) || empty($uRow['status'])) $uRow['status'] = 'aktif';
    if (!isset($uRow['status_reason'])) $uRow['status_reason'] = '';
    if (!isset($uRow['status_updated_at'])) $uRow['status_updated_at'] = null;
    if (!isset($uRow['staff_department'])) $uRow['staff_department'] = '';
    if (!isset($uRow['staff_level'])) $uRow['staff_level'] = '';
    if (!isset($uRow['phone'])) $uRow['phone'] = '';
    if (!isset($uRow['address'])) $uRow['address'] = '';
}
unset($uRow);

// 3. Statistik Cepat Agregat Ringan (Dilindungi Try-Catch Defensif)
$stats_user = [
    'total'       => $total_users,
    'total_siswa' => 0,
    'total_guru'  => 0,
    'total_staf'  => 0,
    'total_ortu'  => 0,
    'total_aktif' => $total_users,
];

try {
    $stats_aktif_expr = $has_status_col ? "COUNT(CASE WHEN status = 'aktif' THEN 1 END)" : "COUNT(*)";
    $stats_query = "
        SELECT 
            COUNT(*) as total,
            COUNT(CASE WHEN role = 'siswa' THEN 1 END) as total_siswa,
            COUNT(CASE WHEN role = 'guru' THEN 1 END) as total_guru,
            COUNT(CASE WHEN role = 'staf' THEN 1 END) as total_staf,
            COUNT(CASE WHEN role = 'orang_tua' THEN 1 END) as total_ortu,
            {$stats_aktif_expr} as total_aktif
        FROM users
    ";
    $fetched_stats = $pdo->query($stats_query)->fetch();
    if ($fetched_stats) {
        $stats_user = $fetched_stats;
    }
} catch (Exception $e_stats) {
    // Pertahankan nilai bawaan aman
}

// Staf yang belum dipetakan ke tingkatan: masih memakai akses penuh (mode transisi).
$unassigned_staff_count = 0;
if ($_SESSION['user_role'] === 'administrator' && $has_gtk_table && $has_level_col) {
    try {
        $unassigned_staff_count = (int)$pdo->query("
            SELECT COUNT(*)
            FROM users u
            LEFT JOIN gtk_profiles g ON g.user_id = u.id
            WHERE u.role = 'staf' AND (g.staff_level IS NULL OR g.staff_level = '')
        ")->fetchColumn();
    } catch (Exception $e_unassigned) {}
}

$page_title = ($_SESSION['user_role'] === 'staf') ? __t('admin.users.page_title_staff', 'Kelola Siswa & Orang Tua') : __t('admin.users.page_title', 'Manajemen Pengguna');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
            <i class="fa-solid fa-users text-blue-400"></i> <?= $_SESSION['user_role'] === 'staf' ? htmlspecialchars(__t('admin.users.title_staff', 'Kelola Siswa & Orang Tua')) : htmlspecialchars(__t('admin.users.title', 'Manajemen Pengguna')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= $_SESSION['user_role'] === 'staf' ? htmlspecialchars(__t('admin.users.subtitle_staff', 'Kelola akun Siswa dan Orang Tua / Wali untuk administrasi kesiswaan & data pokok.')) : htmlspecialchars(__t('admin.users.subtitle', 'Kelola data akun, peran akses, dan kredensial 5 role dalam sistem.')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <a href="klapper.php" 
           class="inline-flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3.5 py-2.5 text-sm font-semibold text-emerald-300 transition" title="<?= htmlspecialchars(__t('admin.users.klapper_title', 'Buku Klapper Kesiswaan Indeks A-Z'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fa-solid fa-address-book"></i> <?= htmlspecialchars(__t('admin.users.klapper', 'Buku Klapper (A–Z)')) ?>
        </a>
        <a href="duk_gtk.php" 
           class="inline-flex items-center gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-3.5 py-2.5 text-sm font-semibold text-amber-300 transition" title="<?= htmlspecialchars(__t('admin.users.duk_title', 'Daftar Urut Kepangkatan (DUK) Kepegawaian GTK'), ENT_QUOTES, 'UTF-8') ?>">
            <i class="fa-solid fa-ranking-star"></i> <?= htmlspecialchars(__t('admin.users.duk', 'DUK GTK')) ?>
        </a>
        <button onclick="document.getElementById('modalImportCsv').classList.remove('hidden')" 
                class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-sm font-semibold text-emerald-400 transition cursor-pointer">
            <i class="fa-solid fa-file-csv"></i> <?= htmlspecialchars(__t('admin.users.import_csv', 'Impor Siswa (CSV)')) ?>
        </button>
        <button onclick="document.getElementById('modalCreate').classList.remove('hidden')" 
                class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
            <i class="fa-solid fa-plus"></i> <?= $_SESSION['user_role'] === 'staf' ? htmlspecialchars(__t('admin.users.add_student_parent', 'Tambah Siswa / Ortu')) : htmlspecialchars(__t('admin.users.add_user', 'Tambah Pengguna')) ?>
        </button>
    </div>
</div>

<!-- Kartu Ringkasan Statistik Data Skalabilitas Tinggi -->
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-6">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.users.stat_total', 'Total Akun')) ?></div>
        <div class="text-xl font-bold text-white mt-1"><?= number_format((int)($stats_user['total'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-emerald-500/20 bg-emerald-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-emerald-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.users.stat_active', 'Aktif')) ?></div>
        <div class="text-xl font-bold text-emerald-300 mt-1"><?= number_format((int)($stats_user['total_aktif'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-cyan-500/20 bg-cyan-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-cyan-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.users.stat_students', 'Siswa')) ?></div>
        <div class="text-xl font-bold text-cyan-300 mt-1"><?= number_format((int)($stats_user['total_siswa'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-indigo-500/20 bg-indigo-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-indigo-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.users.stat_teachers', 'Guru')) ?></div>
        <div class="text-xl font-bold text-indigo-300 mt-1"><?= number_format((int)($stats_user['total_guru'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-amber-500/20 bg-amber-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-amber-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.users.stat_parents', 'Orang Tua')) ?></div>
        <div class="text-xl font-bold text-amber-300 mt-1"><?= number_format((int)($stats_user['total_ortu'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-purple-500/20 bg-purple-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-purple-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.users.stat_staff', 'Staf TU')) ?></div>
        <div class="text-xl font-bold text-purple-300 mt-1"><?= number_format((int)($stats_user['total_staf'] ?? 0)) ?></div>
    </div>
</div>

<?php if ($unassigned_staff_count > 0): ?>
<div class="mb-6 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
    <div class="flex items-start gap-3">
        <i class="fa-solid fa-triangle-exclamation text-amber-400 mt-0.5"></i>
        <span><?= htmlspecialchars(__tf('admin.users.staff_level_unassigned', ['count' => $unassigned_staff_count], $unassigned_staff_count . ' akun staf belum memiliki tingkatan dan masih memakai akses penuh. Tetapkan tingkatan lewat edit akun atau DUK GTK.')) ?></span>
    </div>
    <a href="users.php?role=staf" class="shrink-0 rounded-xl border border-amber-500/40 bg-amber-500/20 hover:bg-amber-500/30 px-3 py-2 text-xs font-bold text-amber-100 transition">
        <?= htmlspecialchars(__t('admin.users.staff_level_unassigned_action', 'Lihat akun staf')) ?>
    </a>
</div>
<?php endif; ?>

<!-- Alert Notifikasi -->
<?php if ($message !== ''): ?>
    <div class="mb-6 rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/20 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/20 bg-rose-500/10 text-rose-300' ?>">
        <div class="flex items-center gap-3">
            <span><?= $message_type === 'success' ? '<i class="fa-solid fa-circle-check text-emerald-400"></i>' : '<i class="fa-solid fa-triangle-exclamation text-rose-400"></i>' ?></span>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <button onclick="this.parentElement.remove()" class="text-xs opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<!-- Filter & Pencarian -->
<div class="mb-6 rounded-2xl border border-white/10 bg-white/5 p-4">
    <form method="GET" class="flex flex-col sm:flex-row gap-3">
        <div class="flex-1">
            <input 
                type="text" 
                name="search" 
                value="<?= htmlspecialchars($search) ?>" 
                placeholder="<?= htmlspecialchars(__t('admin.users.search_placeholder', 'Cari berdasarkan nama, email, atau telepon...'), ENT_QUOTES, 'UTF-8') ?>" 
                class="w-full rounded-xl border border-white/10 bg-slate-900 px-4 py-2 text-sm text-white placeholder-slate-500 outline-none focus:border-blue-500"
            >
        </div>

        <div class="sm:w-44">
            <select name="role" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-blue-500">
                <option value=""><?= htmlspecialchars(__t('admin.users.filter_all_roles', 'Semua Role (5)')) ?></option>
                <?php foreach (ROLES as $k => $lbl): ?>
                    <option value="<?= $k ?>" <?= $filter_role === $k ? 'selected' : '' ?>>
                        <?= $lbl ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="sm:w-44">
            <select name="status" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-blue-500">
                <option value=""><?= htmlspecialchars(__t('admin.users.filter_all_status', 'Semua Status')) ?></option>
                <option value="aktif" <?= $filter_status === 'aktif' ? 'selected' : '' ?>>🟢 <?= htmlspecialchars(__t('admin.users.status_active', 'Aktif')) ?></option>
                <option value="skorsing" <?= $filter_status === 'skorsing' ? 'selected' : '' ?>>🟠 <?= htmlspecialchars(__t('admin.users.status_suspended', 'Skorsing')) ?></option>
                <option value="dikeluarkan" <?= $filter_status === 'dikeluarkan' ? 'selected' : '' ?>>🔴 <?= htmlspecialchars(__t('admin.users.status_expelled', 'Dikeluarkan (DO)')) ?></option>
                <option value="mutasi" <?= $filter_status === 'mutasi' ? 'selected' : '' ?>>🔵 <?= htmlspecialchars(__t('admin.users.status_transferred', 'Mutasi')) ?></option>
                <option value="lulus" <?= $filter_status === 'lulus' ? 'selected' : '' ?>>🟣 <?= htmlspecialchars(__t('admin.users.status_graduated', 'Lulus')) ?></option>
            </select>
        </div>

        <div class="sm:w-28">
            <select name="limit" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-blue-500" title="<?= htmlspecialchars(__t('admin.users.per_page_title', 'Jumlah data per halaman'), ENT_QUOTES, 'UTF-8') ?>">
                <option value="10" <?= $limit === 10 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('admin.users.per_page', ['count' => 10], '10 / hal')) ?></option>
                <option value="25" <?= $limit === 25 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('admin.users.per_page', ['count' => 25], '25 / hal')) ?></option>
                <option value="50" <?= $limit === 50 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('admin.users.per_page', ['count' => 50], '50 / hal')) ?></option>
                <option value="100" <?= $limit === 100 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('admin.users.per_page', ['count' => 100], '100 / hal')) ?></option>
            </select>
        </div>

        <div class="flex gap-2">
            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-magnifying-glass text-xs"></i> <?= htmlspecialchars(__t('admin.users.filter_button', 'Filter')) ?>
            </button>
            <?php if ($search !== '' || $filter_role !== '' || $filter_status !== '' || $limit !== 25): ?>
                <a href="users.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-sm font-semibold text-slate-400 transition">
                    <?= htmlspecialchars(__t('admin.users.reset', 'Reset')) ?>
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Tabel Pengguna -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-white/5 shadow-2xl">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                <tr>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('admin.users.col_user', 'Pengguna')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('admin.users.col_role', 'Peran (Role)')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('admin.users.col_status', 'Status')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('admin.users.col_contact', 'Kontak')) ?></th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('admin.users.col_registered', 'Terdaftar')) ?></th>
                    <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('admin.users.col_actions', 'Aksi')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                <?php if (empty($users_list)): ?>
                    <tr>
                        <td colspan="6" class="py-12 text-center text-slate-400 text-sm">
                            <?= htmlspecialchars(__t('admin.users.empty', 'Tidak ada data pengguna yang sesuai dengan filter pencarian.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($users_list as $u): ?>
                        <tr class="hover:bg-white/[0.02] transition">
                            <td class="px-6 py-4">
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-800 text-base font-bold text-slate-200">
                                        <?= strtoupper(function_exists('mb_substr') ? mb_substr($u['name'] ?? '', 0, 1) : substr($u['name'] ?? '', 0, 1)) ?>
                                    </div>
                                    <div>
                                        <div class="font-semibold text-white flex items-center gap-2">
                                            <?= htmlspecialchars($u['name']) ?>
                                            <?php if ($u['id'] === (int)$_SESSION['user_id']): ?>
                                                <span class="rounded bg-blue-500/20 px-1.5 py-0.5 text-[10px] text-blue-300 font-normal"><?= htmlspecialchars(__t('admin.users.you_badge', 'Anda')) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="text-xs text-slate-400"><?= htmlspecialchars($u['email']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-6 py-4">
                                <span class="inline-flex items-center rounded-lg border px-2.5 py-1 text-xs font-semibold tracking-wide <?= getRoleBadge($u['role']) ?>">
                                    <?= htmlspecialchars(getRoleLabel($u['role'])) ?>
                                </span>
                                <?php if ($u['role'] === 'staf' && !empty($u['staff_department'])): ?>
                                    <div class="text-[11px] text-teal-400 font-medium mt-1 flex items-center gap-1">
                                        <i class="fa-solid fa-briefcase text-[10px]"></i> <?= htmlspecialchars($u['staff_department']) ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($u['role'] === 'staf' && !empty($u['staff_level'])): ?>
                                    <div class="text-[11px] text-amber-300 font-medium mt-1 flex items-center gap-1">
                                        <i class="fa-solid fa-layer-group text-[10px]"></i> <?= htmlspecialchars(getStaffLevelLabel($u['staff_level'])) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-4">
                                <div>
                                    <?= getUserStatusBadge($u['status'] ?? 'aktif') ?>
                                    <?php if (!empty($u['status_reason'])): ?>
                                        <div class="text-[11px] text-slate-400 mt-1 max-w-[190px] truncate" title="<?= htmlspecialchars($u['status_reason']) ?>">
                                            <i class="fa-solid fa-circle-info text-[9px] mr-1 text-slate-500"></i><?= htmlspecialchars($u['status_reason']) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="px-6 py-4 text-xs text-slate-300">
                                <div><?= htmlspecialchars($u['phone'] ?: '-') ?></div>
                                <?php if (!empty($u['address'])): ?>
                                    <div class="text-[11px] text-slate-500 truncate max-w-xs"><?= htmlspecialchars($u['address']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-4 text-xs text-slate-400">
                                <?= date('d M Y, H:i', strtotime($u['created_at'])) ?>
                            </td>
                            <td class="px-6 py-4 text-right">
                                <?php 
                                $can_manage_row = ($_SESSION['user_role'] === 'administrator') || 
                                    ($_SESSION['user_role'] === 'staf' && in_array($u['role'], ['siswa', 'orang_tua'], true));
                                ?>
                                <?php if ($can_manage_row): ?>
                                    <div class="inline-flex items-center gap-1.5 flex-wrap justify-end">
                                        <?php if ($u['role'] === 'siswa'): ?>
                                            <a href="student_360.php?id=<?= $u['id'] ?>" 
                                               class="rounded-lg border border-indigo-500/30 bg-indigo-500/10 px-2 py-1.5 text-xs font-semibold text-indigo-300 hover:bg-indigo-500/20 transition inline-flex items-center gap-1" title="<?= htmlspecialchars(__t('admin.users.student_360_title', 'Profil Terpadu Siswa 360° (Akademik, Presensi, BK, SPP, Perpus)'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-id-card-clip text-xs text-indigo-400"></i> 360°
                                            </a>
                                            <a href="student_profile_print.php?id=<?= $u['id'] ?>" target="_blank" 
                                               class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 px-2 py-1.5 text-xs font-semibold text-emerald-400 hover:bg-emerald-500/20 transition inline-flex items-center gap-1" title="<?= htmlspecialchars(__t('admin.users.master_book_title', 'Cetak Lembar Buku Induk Siswa'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-address-book text-xs"></i> <?= htmlspecialchars(__t('admin.users.master_book', 'Buku Induk')) ?>
                                            </a>
                                            <?php if (($u['status'] ?? '') === 'dikeluarkan'): ?>
                                                <a href="../bk/counseling_letter.php?student_id=<?= $u['id'] ?>&type=do" target="_blank" 
                                                   class="rounded-lg border border-rose-500/30 bg-rose-500/15 px-2 py-1.5 text-xs font-bold text-rose-300 hover:bg-rose-500/25 transition inline-flex items-center gap-1" title="<?= htmlspecialchars(__t('admin.users.sk_do_title', 'Cetak SK Pengembalian Peserta Didik (DO)'), ENT_QUOTES, 'UTF-8') ?>">
                                                    <i class="fa-solid fa-ban text-xs"></i> <?= htmlspecialchars(__t('admin.users.sk_do', 'SK DO')) ?>
                                                </a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <a href="users.php?action=edit&id=<?= $u['id'] ?>" 
                                           class="rounded-lg border border-white/10 bg-white/5 px-2.5 py-1.5 text-xs font-semibold text-slate-200 hover:bg-white/10 transition inline-flex items-center gap-1">
                                            <i class="fa-solid fa-pen-to-square text-xs"></i> <?= htmlspecialchars(__t('admin.users.edit', 'Edit')) ?>
                                        </a>
                                        <?php if ($u['id'] !== (int)$_SESSION['user_id']): ?>
                                            <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('admin.users.confirm_delete', ['name' => $u['name']], 'Yakin ingin menghapus pengguna ' . $u['name'] . '? Data yang dihapus tidak dapat dipulihkan!')), ENT_QUOTES, 'UTF-8') ?>);">
                                                <input type="hidden" name="form_type" value="delete_user">
                                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                                <?= csrfField() ?>
                                                <button type="submit" class="rounded-lg border border-rose-500/20 bg-rose-500/10 px-2 py-1.5 text-xs font-semibold text-rose-400 hover:bg-rose-500/20 transition inline-flex items-center gap-1 cursor-pointer">
                                                    <i class="fa-solid fa-trash text-xs"></i> <?= htmlspecialchars(__t('admin.users.delete', 'Hapus')) ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1.5 rounded-lg border border-white/5 bg-white/5 px-2.5 py-1 text-xs font-medium text-slate-500" title="<?= htmlspecialchars(__t('admin.users.protected_title', 'Akun dilindungi hanya dapat dikelola Administrator'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-lock text-[10px]"></i> <?= htmlspecialchars(__t('admin.users.protected', 'Dilindungi')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
// Helper untuk tautan paginasi dengan mempertahankan filter pencarian
function getUserPaginationUrl(int $p, string $search, string $filter_role, string $filter_status, int $limit): string {
    $params = ['page' => $p, 'limit' => $limit];
    if ($search !== '') $params['search'] = $search;
    if ($filter_role !== '') $params['role'] = $filter_role;
    if ($filter_status !== '') $params['status'] = $filter_status;
    return 'users.php?' . http_build_query($params);
}
?>

<!-- Paginasi Server-Side Modern Glassmorphic -->
<div class="mt-4 flex flex-col sm:flex-row items-center justify-between gap-4 rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
    <div class="text-xs text-slate-400">
        <?= __tf('admin.users.showing', ['from' => $total_users > 0 ? number_format($offset + 1) : 0, 'to' => number_format(min($total_users, $offset + $limit)), 'total' => number_format($total_users)], 'Menampilkan') ?> <strong class="text-white"><?= $total_users > 0 ? number_format($offset + 1) : 0 ?></strong> - <strong class="text-white"><?= number_format(min($total_users, $offset + $limit)) ?></strong> <?= htmlspecialchars(__t('admin.users.from_total', 'dari')) ?> <strong class="text-white"><?= number_format($total_users) ?></strong> <?= htmlspecialchars(__t('admin.users.total_users', 'total pengguna')) ?>
        <?php if ($total_pages > 1): ?>
            <span class="text-slate-500 ml-1">(<?= htmlspecialchars(__t('admin.users.page_short', 'Hal.')) ?> <strong class="text-blue-400"><?= $page ?></strong> / <?= $total_pages ?>)</span>
        <?php endif; ?>
    </div>

    <?php if ($total_pages > 1): ?>
        <div class="inline-flex items-center gap-1.5 flex-wrap justify-center">
            <!-- Tombol Previous -->
            <?php if ($page > 1): ?>
                <a href="<?= getUserPaginationUrl($page - 1, $search, $filter_role, $filter_status, $limit) ?>" 
                   class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('admin.users.prev', 'Prev')) ?>
                </a>
            <?php else: ?>
                <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('admin.users.prev', 'Prev')) ?>
                </span>
            <?php endif; ?>

            <!-- Nomor Halaman Pintar (Windowing) -->
            <?php 
            $start_p = max(1, $page - 2);
            $end_p   = min($total_pages, $page + 2);

            if ($start_p > 1): ?>
                <a href="<?= getUserPaginationUrl(1, $search, $filter_role, $filter_status, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition">1</a>
                <?php if ($start_p > 2): ?>
                    <span class="px-1 text-xs text-slate-500">...</span>
                <?php endif; ?>
            <?php endif; ?>

            <?php for ($p = $start_p; $p <= $end_p; $p++): ?>
                <?php if ($p === $page): ?>
                    <span class="rounded-xl bg-blue-600 px-3 py-1.5 text-xs font-bold text-white shadow-lg shadow-blue-500/25"><?= $p ?></span>
                <?php else: ?>
                    <a href="<?= getUserPaginationUrl($p, $search, $filter_role, $filter_status, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $p ?></a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($end_p < $total_pages): ?>
                <?php if ($end_p < $total_pages - 1): ?>
                    <span class="px-1 text-xs text-slate-500">...</span>
                <?php endif; ?>
                <a href="<?= getUserPaginationUrl($total_pages, $search, $filter_role, $filter_status, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $total_pages ?></a>
            <?php endif; ?>

            <!-- Tombol Next -->
            <?php if ($page < $total_pages): ?>
                <a href="<?= getUserPaginationUrl($page + 1, $search, $filter_role, $filter_status, $limit) ?>" 
                   class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                    <?= htmlspecialchars(__t('admin.users.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </a>
            <?php else: ?>
                <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                    <?= htmlspecialchars(__t('admin.users.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- ========================================================= -->
<!-- MODAL: TAMBAH PENGGUNA BARU -->
<!-- ========================================================= -->
<div id="modalCreate" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-user-plus text-blue-400"></i> <?= $_SESSION['user_role'] === 'staf' ? htmlspecialchars(__t('admin.users.create_modal_staff', 'Tambah Siswa / Orang Tua')) : htmlspecialchars(__t('admin.users.create_modal', 'Tambah Pengguna Baru')) ?>
            </h3>
            <button onclick="document.getElementById('modalCreate').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <input type="hidden" name="form_type" value="create_user">
            <?= csrfField() ?>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_name', 'Nama Lengkap')) ?> *</label>
                <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('admin.users.form_name_placeholder', 'Contoh: Budi Santoso'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_email', 'Email')) ?> *</label>
                <input type="email" name="email" required placeholder="nama@sekolah.id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_role', 'Peran (Role)')) ?> *</label>
                    <select name="role" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <?php foreach ($manageable_roles as $k => $lbl): ?>
                            <option value="<?= $k ?>"><?= $lbl ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_initial_password', 'Password Awal')) ?> *</label>
                    <input type="password" name="password" required placeholder="<?= htmlspecialchars(__t('admin.users.form_password_placeholder', 'Min 6 karakter'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_phone_optional', 'Nomor Telepon (Opsional)')) ?></label>
                <input type="text" name="phone" placeholder="081234567890" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_address_optional', 'Alamat / Keterangan (Opsional)')) ?></label>
                <textarea name="address" rows="2" placeholder="<?= htmlspecialchars(__t('admin.users.form_address_placeholder', 'Alamat tinggal atau domisili...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalCreate').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.users.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition cursor-pointer">
                    <?= htmlspecialchars(__t('admin.users.save_user', 'Simpan Pengguna')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: EDIT PENGGUNA -->
<!-- ========================================================= -->
<?php if ($editing_user): ?>
<div id="modalEdit" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-user-pen text-blue-400"></i> <?= htmlspecialchars(__t('admin.users.edit_modal_title', 'Edit Pengguna')) ?>: <?= htmlspecialchars($editing_user['name']) ?>
            </h3>
            <a href="users.php" class="text-slate-400 hover:text-white text-lg"><i class="fa-solid fa-xmark"></i></a>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <input type="hidden" name="form_type" value="edit_user">
            <input type="hidden" name="user_id" value="<?= $editing_user['id'] ?>">
            <?= csrfField() ?>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_name', 'Nama Lengkap')) ?> *</label>
                <input type="text" name="name" required value="<?= htmlspecialchars($editing_user['name']) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_email', 'Email')) ?> *</label>
                <input type="email" name="email" required value="<?= htmlspecialchars($editing_user['email']) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_role', 'Peran (Role)')) ?> *</label>
                    <select name="role" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <?php foreach ($manageable_roles as $k => $lbl): ?>
                            <option value="<?= $k ?>" <?= $editing_user['role'] === $k ? 'selected' : '' ?>>
                                <?= $lbl ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_new_password', 'Ganti Password (Opsional)')) ?></label>
                    <input type="password" name="new_password" placeholder="<?= htmlspecialchars(__t('admin.users.form_new_password_placeholder', 'Kosongkan jika tetap'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_status', 'Status Akun / Kesiswaan')) ?> *</label>
                    <select name="status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <option value="aktif" <?= ($editing_user['status'] ?? 'aktif') === 'aktif' ? 'selected' : '' ?>>🟢 <?= htmlspecialchars(__t('admin.users.status_active', 'Aktif')) ?></option>
                        <option value="skorsing" <?= ($editing_user['status'] ?? '') === 'skorsing' ? 'selected' : '' ?>>🟠 <?= htmlspecialchars(__t('admin.users.status_suspended_full', 'Skorsing (Sanksi Disiplin)')) ?></option>
                        <option value="dikeluarkan" <?= ($editing_user['status'] ?? '') === 'dikeluarkan' ? 'selected' : '' ?>>🔴 <?= htmlspecialchars(__t('admin.users.status_expelled_full', 'Dikeluarkan / DO (Drop Out)')) ?></option>
                        <option value="mutasi" <?= ($editing_user['status'] ?? '') === 'mutasi' ? 'selected' : '' ?>>🔵 <?= htmlspecialchars(__t('admin.users.status_transferred_full', 'Mutasi (Pindah Sekolah)')) ?></option>
                        <option value="lulus" <?= ($editing_user['status'] ?? '') === 'lulus' ? 'selected' : '' ?>>🟣 <?= htmlspecialchars(__t('admin.users.status_graduated_full', 'Lulus (Alumni)')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_phone', 'Nomor Telepon')) ?></label>
                    <input type="text" name="phone" value="<?= htmlspecialchars($editing_user['phone'] ?? '') ?>" placeholder="081234567890" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_status_reason', 'Alasan Status / No. SK / Catatan Sanksi')) ?></label>
                <textarea name="status_reason" rows="2" placeholder="<?= htmlspecialchars(__t('admin.users.form_status_reason_placeholder', 'Contoh: SK Pengembalian No. 421.3/SK-DO.105/2026 tgl 27/09/2026 karena akumulasi pelanggaran berat...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-xs text-white outline-none focus:border-blue-500"><?= htmlspecialchars($editing_user['status_reason'] ?? '') ?></textarea>
                <p class="text-[11px] text-slate-500 mt-1 flex items-start gap-1.5">
                    <i class="fa-solid fa-circle-info text-amber-400 mt-0.5 shrink-0"></i>
                    <span><?= htmlspecialchars(__t('admin.users.form_status_note_1', 'Pengguna dengan status')) ?> <strong><?= htmlspecialchars(__t('admin.users.status_expelled', 'Dikeluarkan (DO)')) ?></strong> <?= htmlspecialchars(__t('admin.users.form_status_note_2', 'atau')) ?> <strong><?= htmlspecialchars(__t('admin.users.status_suspended', 'Skorsing')) ?></strong> <?= htmlspecialchars(__t('admin.users.form_status_note_3', 'tidak dapat login ke portal, namun seluruh riwayat nilai, rapor, dan arsip BK tetap tersimpan aman.')) ?></span>
                </p>
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_address', 'Alamat Tempat Tinggal')) ?></label>
                <textarea name="address" rows="2" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"><?= htmlspecialchars($editing_user['address'] ?? '') ?></textarea>
            </div>

            <?php if ($editing_user['role'] === 'guru' || $editing_user['role'] === 'staf'): ?>
            <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-4 space-y-3">
                <h4 class="text-xs font-bold text-blue-400 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-signature"></i> <?= htmlspecialchars(__t('admin.users.signature_section', 'Identitas Akademik & Tanda Tangan Digital (TTD)')) ?>
                </h4>
                
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-[11px] font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_nip', 'NIP / NUPTK')) ?></label>
                        <input type="text" name="nip" value="<?= htmlspecialchars($editing_user['nip'] ?? '') ?>" placeholder="19820415 200801 2 015" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500 font-mono">
                    </div>
                    <div>
                        <label class="mb-1 block text-[11px] font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_title_degree', 'Gelar Akademik')) ?></label>
                        <input type="text" name="title_degree" value="<?= htmlspecialchars($editing_user['title_degree'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('admin.users.form_title_degree_placeholder', 'Contoh: S.Pd, M.Pd'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500">
                    </div>
                </div>

                <?php if ($editing_user['role'] === 'staf'): ?>
                <div>
                    <label class="mb-1 block text-[11px] font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_staff_department', 'Sub-Bidang Penugasan Staf TU')) ?></label>
                    <select name="staff_department" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500">
                        <?php
                        $staf_depts = [
                            'Administrasi Umum & Persuratan',
                            'Kepegawaian & GTK',
                            'Keuangan & Pengelolaan BOS',
                            'Kesiswaan & Pelayanan Mutasi',
                            'Sarana, Prasarana & Inventaris',
                            'Kurikulum & Evaluasi',
                            'Perpustakaan & Laboratorium',
                            'Teknologi Informasi & Data Pokok (Dapodik)'
                        ];
                        $staf_dept_labels = [
                            'Administrasi Umum & Persuratan' => __t('admin.users.dept_general', 'Administrasi Umum & Persuratan'),
                            'Kepegawaian & GTK' => __t('admin.users.dept_hr', 'Kepegawaian & GTK'),
                            'Keuangan & Pengelolaan BOS' => __t('admin.users.dept_finance', 'Keuangan & Pengelolaan BOS'),
                            'Kesiswaan & Pelayanan Mutasi' => __t('admin.users.dept_students', 'Kesiswaan & Pelayanan Mutasi'),
                            'Sarana, Prasarana & Inventaris' => __t('admin.users.dept_facilities', 'Sarana, Prasarana & Inventaris'),
                            'Kurikulum & Evaluasi' => __t('admin.users.dept_curriculum', 'Kurikulum & Evaluasi'),
                            'Perpustakaan & Laboratorium' => __t('admin.users.dept_library', 'Perpustakaan & Laboratorium'),
                            'Teknologi Informasi & Data Pokok (Dapodik)' => __t('admin.users.dept_it', 'Teknologi Informasi & Data Pokok (Dapodik)')
                        ];
                        $cur_dept = $editing_user['staff_department'] ?? 'Administrasi Umum & Persuratan';
                        foreach ($staf_depts as $dept): ?>
                            <option value="<?= $dept ?>" <?= $cur_dept === $dept ? 'selected' : '' ?>><?= htmlspecialchars($staf_dept_labels[$dept] ?? $dept) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-[11px] font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.form_staff_level', 'Tingkatan Staf TU')) ?></label>
                    <select name="staff_level" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500">
                        <option value=""><?= htmlspecialchars(__t('staff.level.no_change', 'Tidak diubah (biarkan seperti sekarang)')) ?></option>
                        <?php foreach (STAFF_LEVELS as $lvl_key => $lvl_label): ?>
                            <option value="<?= htmlspecialchars($lvl_key) ?>" <?= (($editing_user['staff_level'] ?? '') === $lvl_key) ? 'selected' : '' ?>><?= htmlspecialchars(getStaffLevelLabel($lvl_key)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="mt-1 text-[10px] text-slate-500"><?= htmlspecialchars(__t('admin.users.form_staff_level_hint', 'Membatasi modul yang dapat dibuka staf ini. Opsi pertama tidak mengubah tingkatan yang tersimpan.')) ?></p>
                </div>
                <?php endif; ?>

                <div>
                    <label class="mb-1 block text-[11px] font-medium text-slate-300"><?= htmlspecialchars(__t('admin.users.current_signature', 'Tanda Tangan Digital Saat Ini')) ?>:</label>
                    <div class="flex items-center gap-3 bg-slate-950 p-2.5 rounded-xl border border-white/10">
                        <div class="h-12 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center shrink-0">
                            <?php 
                                $user_ttd = !empty($editing_user['signature_image']) ? $editing_user['signature_image'] : 'uploads/signatures/default_teacher_ttd.svg';
                            ?>
                            <img src="<?= htmlspecialchars(resolveAssetUrl($user_ttd, '../../')) ?>" alt="TTD" class="max-h-full max-w-full object-contain">
                        </div>
                        <div class="flex-1 text-[11px] text-slate-400">
                            <label class="block text-[10px] text-slate-500 uppercase font-semibold mb-0.5"><?= htmlspecialchars(__t('admin.users.change_signature_file', 'Ganti Berkas TTD (PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="signature_file" accept=".png,.svg,.webp,.jpg,.jpeg" class="w-full text-[11px] text-slate-300 file:mr-2 file:py-1 file:px-2 file:rounded-lg file:border-0 file:text-[10px] file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500 cursor-pointer">
                        </div>
                    </div>
                    <label class="inline-flex items-center gap-2 mt-2 text-[11px] text-slate-400 cursor-pointer">
                        <input type="checkbox" name="reset_signature" value="1" class="rounded border-white/20 bg-slate-950 text-blue-600 focus:ring-0">
                        <span><?= htmlspecialchars(__t('admin.users.reset_signature', 'Reset tanda tangan ke grafis vektor SVG bawaan')) ?></span>
                    </label>
                </div>
            </div>
            <?php endif; ?>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <a href="users.php" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10">
                    <?= htmlspecialchars(__t('admin.users.cancel', 'Batal')) ?>
                </a>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition">
                    <?= htmlspecialchars(__t('admin.users.save_changes', 'Simpan Perubahan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ========================================================= -->
<!-- MODAL: IMPOR SISWA MASSAL (CSV) -->
<!-- ========================================================= -->
<div id="modalImportCsv" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-file-csv text-emerald-400"></i> <?= htmlspecialchars(__t('admin.users.import_modal_title', 'Impor Siswa Massal (CSV)')) ?>
            </h3>
            <button onclick="document.getElementById('modalImportCsv').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="mb-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 p-4 text-xs text-emerald-300">
            <p class="font-bold flex items-center gap-1.5 mb-1 text-sm text-emerald-200">
                <i class="fa-solid fa-circle-info"></i> <?= htmlspecialchars(__t('admin.users.import_instructions', 'Petunjuk Format Berkas CSV')) ?>:
            </p>
            <p class="mb-2 text-slate-300"><?= htmlspecialchars(__t('admin.users.import_columns_intro', 'File CSV harus memiliki kolom urutan')) ?>: <strong><?= htmlspecialchars(__t('admin.users.import_columns', 'Nama Lengkap, Email, NISN, Nama Kelas, No HP, Alamat, Password')) ?></strong>.</p>
            <a href="users.php?download_template=csv_siswa" class="inline-flex items-center gap-1.5 font-bold underline text-emerald-400 hover:text-emerald-300">
                <i class="fa-solid fa-download"></i> <?= htmlspecialchars(__t('admin.users.download_template', 'Unduh File Template CSV (.csv) Contoh')) ?>
            </a>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="form_type" value="import_csv_students">

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('admin.users.import_select_file', 'Pilih Berkas CSV')) ?> *</label>
                <input type="file" name="csv_file" required accept=".csv,.txt" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-600 file:text-white hover:file:bg-emerald-500">
                <p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.users.import_note', 'Gunakan pemisah koma (comma-separated values). Password default: Siswa2026! jika kolom password kosong.')) ?></p>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalImportCsv').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.users.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-emerald-500/25 cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-upload"></i> <?= htmlspecialchars(__t('admin.users.import_start', 'Mulai Impor Data')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
