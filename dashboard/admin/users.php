<?php
require_once __DIR__ . "/../../config/database.php";

// Akses diberikan kepada Administrator dan Staf Tata Usaha
requireRole(['administrator', 'staf']);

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
    "ALTER TABLE `gtk_profiles` ADD COLUMN `staff_department` VARCHAR(100) DEFAULT 'Tata Usaha Umum' AFTER `position`"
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
    }
} catch (Exception $e_schema_det) {
    // Abaikan jika database memiliki hak SHOW terbatas
}

// Handler Unduh Template CSV Siswa
if (isset($_GET['download_template']) && $_GET['download_template'] === 'csv_siswa') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=template_import_siswa.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Nama Lengkap', 'Email', 'NISN', 'Nama Kelas', 'No HP', 'Alamat', 'Password']);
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
        $message = "Token keamanan tidak valid.";
        $message_type = "error";
    } else {
        $delete_id = (int) ($_POST['user_id'] ?? 0);

        if ($delete_id === (int) $_SESSION['user_id']) {
            $message = "Anda tidak dapat menghapus akun Anda sendiri!";
            $message_type = "error";
        } else {
            // Ambil info target pengguna terlebih dahulu
            $stmt_target = $pdo->prepare("SELECT id, name, role FROM users WHERE id = ?");
            $stmt_target->execute([$delete_id]);
            $target_user = $stmt_target->fetch();

            if (!$target_user) {
                $message = "Pengguna tidak ditemukan.";
                $message_type = "error";
            } elseif ($_SESSION['user_role'] === 'staf' && !in_array($target_user['role'], ['siswa', 'orang_tua'], true)) {
                $message = "Staf Tata Usaha tidak memiliki wewenang untuk menghapus akun " . getRoleLabel($target_user['role']) . ".";
                $message_type = "error";
            } else {
                try {
                    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                    $stmt->execute([$delete_id]);
                    logActivity($pdo, 'DELETE_USER', "Menghapus akun: " . $target_user['name'] . " (" . $target_user['role'] . ")");
                    $message = "Pengguna " . htmlspecialchars($target_user['name']) . " berhasil dihapus dari sistem.";
                    $message_type = "success";
                } catch (PDOException $e) {
                    error_log("Delete user error: " . $e->getMessage());
                    $message = "Gagal menghapus pengguna. Akun kemungkinan masih terhubung dengan data akademik atau transaksi lain.";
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
        $message = "Token keamanan tidak valid.";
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
            $message = "Staf Tata Usaha hanya diizinkan menambahkan akun Siswa atau Orang Tua.";
            $message_type = "error";
        } elseif ($name === '' || $email === '' || $password === '') {
            $message = "Nama, email, dan password wajib diisi.";
            $message_type = "error";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = "Format email tidak valid.";
            $message_type = "error";
        } elseif (strlen($password) < 6) {
            $message = "Password minimal 6 karakter.";
            $message_type = "error";
        } else {
            $stmt_check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt_check->execute([$email]);
            if ($stmt_check->fetch()) {
                $message = "Email sudah digunakan oleh akun lain.";
                $message_type = "error";
            } else {
                $hashed = password_hash($password, PASSWORD_DEFAULT);
                $stmt_ins = $pdo->prepare("INSERT INTO users (name, email, password, role, phone, address) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt_ins->execute([$name, $email, $hashed, $role, $phone, $address]);
                logActivity($pdo, 'CREATE_USER', "Menambahkan akun baru: $name ($role)");
                $message = "Pengguna baru (" . htmlspecialchars($name) . ") berhasil ditambahkan.";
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
        $message = "Token keamanan tidak valid.";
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
            $message = "Pengguna tidak ditemukan.";
            $message_type = "error";
        } elseif ($_SESSION['user_role'] === 'staf' && (!in_array($target_user['role'], ['siswa', 'orang_tua'], true) || !in_array($role, ['siswa', 'orang_tua'], true))) {
            $message = "Staf Tata Usaha hanya memiliki wewenang mengelola data akun Siswa dan Orang Tua.";
            $message_type = "error";
        } elseif ($edit_id === (int) $_SESSION['user_id'] && $role !== $_SESSION['user_role']) {
            $message = "Anda tidak dapat mengubah role akun Anda sendiri!";
            $message_type = "error";
        } elseif ($name === '' || $email === '') {
            $message = "Nama dan email wajib diisi.";
            $message_type = "error";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = "Format email tidak valid.";
            $message_type = "error";
        } else {
            // Cek duplikasi email pada user lain
            $stmt_check = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $stmt_check->execute([$email, $edit_id]);
            if ($stmt_check->fetch()) {
                $message = "Email sudah digunakan oleh akun lain.";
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
                        $message = "Password baru minimal 8 karakter dan wajib memadukan huruf besar, huruf kecil, angka, dan simbol khusus.";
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

                        // Sinkronisasi sub-bidang tugas staf TU jika tabel gtk_profiles tersedia
                        if ($role === 'staf' && isset($_POST['staff_department']) && $has_gtk_table) {
                            try {
                                $dept = trim($_POST['staff_department']);
                                $stmt_gtk = $pdo->prepare("
                                    INSERT INTO gtk_profiles (user_id, staff_department) 
                                    VALUES (?, ?) 
                                    ON DUPLICATE KEY UPDATE staff_department = VALUES(staff_department)
                                ");
                                $stmt_gtk->execute([$edit_id, $dept]);
                            } catch (Exception $e_gtk_up) {}
                        }

                        logActivity($pdo, 'EDIT_USER', "Memperbarui akun dan password: $name ($role), status: $status");
                        $message = "Data pengguna, kredensial, dan password berhasil diperbarui.";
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

                    // Sinkronisasi sub-bidang tugas staf TU jika tabel gtk_profiles tersedia
                    if ($role === 'staf' && isset($_POST['staff_department']) && $has_gtk_table) {
                        try {
                            $dept = trim($_POST['staff_department']);
                            $stmt_gtk = $pdo->prepare("
                                INSERT INTO gtk_profiles (user_id, staff_department) 
                                VALUES (?, ?) 
                                ON DUPLICATE KEY UPDATE staff_department = VALUES(staff_department)
                            ");
                            $stmt_gtk->execute([$edit_id, $dept]);
                        } catch (Exception $e_gtk_up2) {}
                    }

                    logActivity($pdo, 'EDIT_USER', "Memperbarui akun: $name ($role), status: $status");
                    $message = "Data pengguna dan kredensial berhasil diperbarui.";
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
        $message = "Token keamanan tidak valid.";
        $message_type = "error";
    } else {
        if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
            $csv_tmp = $_FILES['csv_file']['tmp_name'];
            $file_ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));

            if (!in_array($file_ext, ['csv', 'txt'], true)) {
                $message = "Format berkas harus berupa file CSV (.csv).";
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
                $message = "Proses impor selesai: Berhasil menambahkan $imported_count siswa baru ($skipped_count baris dilewati/duplikat).";
                $message_type = "success";
            }
        } else {
            $message = "Pilih berkas CSV untuk diimpor.";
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
        if ($has_gtk_table && $has_dept_col) {
            $stmt_fetch = $pdo->prepare("
                SELECT u.*, g.staff_department 
                FROM users u 
                LEFT JOIN gtk_profiles g ON u.id = g.user_id 
                WHERE u.id = ?
            ");
        } else {
            $stmt_fetch = $pdo->prepare("SELECT u.*, '' as staff_department FROM users u WHERE u.id = ?");
        }
        $stmt_fetch->execute([$edit_id]);
        $editing_user = $stmt_fetch->fetch();
    } catch (Exception $e_edit_fetch) {
        $editing_user = null;
    }

    // Validasi keamanan: cegah staf membuka modal edit untuk role selain siswa/ortu
    if ($editing_user && $_SESSION['user_role'] === 'staf' && !in_array($editing_user['role'], ['siswa', 'orang_tua'], true)) {
        $message = "Staf Tata Usaha hanya memiliki wewenang untuk mengedit akun Siswa dan Orang Tua.";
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
$limit = in_array((int)($_GET['limit'] ?? 25), [10, 25, 50, 100], true) ? (int)$_GET['limit'] : 25;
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
$gtk_join_clause   = ($has_gtk_table && $has_dept_col) ? "LEFT JOIN gtk_profiles g ON u.id = g.user_id" : "";

$sql = "SELECT u.id, u.name, u.email, u.role, u.phone, u.address, u.created_at, 
               {$status_col_expr}, {$reason_col_expr}, {$upd_col_expr}, {$dept_col_expr}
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

$page_title = ($_SESSION['user_role'] === 'staf') ? "Kelola Siswa & Orang Tua" : "Manajemen Pengguna";
require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
            <i class="fa-solid fa-users text-blue-400"></i> <?= $_SESSION['user_role'] === 'staf' ? 'Kelola Siswa & Orang Tua' : 'Manajemen Pengguna' ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= $_SESSION['user_role'] === 'staf' ? 'Kelola akun Siswa dan Orang Tua / Wali untuk administrasi kesiswaan & data pokok.' : 'Kelola data akun, peran akses, dan kredensial 5 role dalam sistem.' ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <a href="klapper.php" 
           class="inline-flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3.5 py-2.5 text-sm font-semibold text-emerald-300 transition" title="Buku Klapper Kesiswaan Indeks A-Z">
            <i class="fa-solid fa-address-book"></i> Buku Klapper (A–Z)
        </a>
        <a href="duk_gtk.php" 
           class="inline-flex items-center gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-3.5 py-2.5 text-sm font-semibold text-amber-300 transition" title="Daftar Urut Kepangkatan (DUK) Kepegawaian GTK">
            <i class="fa-solid fa-ranking-star"></i> DUK GTK
        </a>
        <button onclick="document.getElementById('modalImportCsv').classList.remove('hidden')" 
                class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2.5 text-sm font-semibold text-emerald-400 transition cursor-pointer">
            <i class="fa-solid fa-file-csv"></i> Impor Siswa (CSV)
        </button>
        <button onclick="document.getElementById('modalCreate').classList.remove('hidden')" 
                class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
            <i class="fa-solid fa-plus"></i> <?= $_SESSION['user_role'] === 'staf' ? 'Tambah Siswa / Ortu' : 'Tambah Pengguna' ?>
        </button>
    </div>
</div>

<!-- Kartu Ringkasan Statistik Data Skalabilitas Tinggi -->
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-6">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Total Akun</div>
        <div class="text-xl font-bold text-white mt-1"><?= number_format((int)($stats_user['total'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-emerald-500/20 bg-emerald-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-emerald-400 uppercase tracking-wider">Aktif</div>
        <div class="text-xl font-bold text-emerald-300 mt-1"><?= number_format((int)($stats_user['total_aktif'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-cyan-500/20 bg-cyan-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-cyan-400 uppercase tracking-wider">Siswa</div>
        <div class="text-xl font-bold text-cyan-300 mt-1"><?= number_format((int)($stats_user['total_siswa'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-indigo-500/20 bg-indigo-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-indigo-400 uppercase tracking-wider">Guru</div>
        <div class="text-xl font-bold text-indigo-300 mt-1"><?= number_format((int)($stats_user['total_guru'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-amber-500/20 bg-amber-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-amber-400 uppercase tracking-wider">Orang Tua</div>
        <div class="text-xl font-bold text-amber-300 mt-1"><?= number_format((int)($stats_user['total_ortu'] ?? 0)) ?></div>
    </div>
    <div class="rounded-2xl border border-purple-500/20 bg-purple-950/20 p-3.5 backdrop-blur">
        <div class="text-[11px] font-semibold text-purple-400 uppercase tracking-wider">Staf TU</div>
        <div class="text-xl font-bold text-purple-300 mt-1"><?= number_format((int)($stats_user['total_staf'] ?? 0)) ?></div>
    </div>
</div>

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
                placeholder="Cari berdasarkan nama, email, atau telepon..." 
                class="w-full rounded-xl border border-white/10 bg-slate-900 px-4 py-2 text-sm text-white placeholder-slate-500 outline-none focus:border-blue-500"
            >
        </div>

        <div class="sm:w-44">
            <select name="role" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-blue-500">
                <option value="">Semua Role (5)</option>
                <?php foreach (ROLES as $k => $lbl): ?>
                    <option value="<?= $k ?>" <?= $filter_role === $k ? 'selected' : '' ?>>
                        <?= $lbl ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="sm:w-44">
            <select name="status" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-blue-500">
                <option value="">Semua Status</option>
                <option value="aktif" <?= $filter_status === 'aktif' ? 'selected' : '' ?>>🟢 Aktif</option>
                <option value="skorsing" <?= $filter_status === 'skorsing' ? 'selected' : '' ?>>🟠 Skorsing</option>
                <option value="dikeluarkan" <?= $filter_status === 'dikeluarkan' ? 'selected' : '' ?>>🔴 Dikeluarkan (DO)</option>
                <option value="mutasi" <?= $filter_status === 'mutasi' ? 'selected' : '' ?>>🔵 Mutasi</option>
                <option value="lulus" <?= $filter_status === 'lulus' ? 'selected' : '' ?>>🟣 Lulus</option>
            </select>
        </div>

        <div class="sm:w-28">
            <select name="limit" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-blue-500" title="Jumlah data per halaman">
                <option value="10" <?= $limit === 10 ? 'selected' : '' ?>>10 / hal</option>
                <option value="25" <?= $limit === 25 ? 'selected' : '' ?>>25 / hal</option>
                <option value="50" <?= $limit === 50 ? 'selected' : '' ?>>50 / hal</option>
                <option value="100" <?= $limit === 100 ? 'selected' : '' ?>>100 / hal</option>
            </select>
        </div>

        <div class="flex gap-2">
            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-magnifying-glass text-xs"></i> Filter
            </button>
            <?php if ($search !== '' || $filter_role !== '' || $filter_status !== '' || $limit !== 25): ?>
                <a href="users.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-sm font-semibold text-slate-400 transition">
                    Reset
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
                    <th class="px-6 py-4 font-semibold">Pengguna</th>
                    <th class="px-6 py-4 font-semibold">Peran (Role)</th>
                    <th class="px-6 py-4 font-semibold">Status</th>
                    <th class="px-6 py-4 font-semibold">Kontak</th>
                    <th class="px-6 py-4 font-semibold">Terdaftar</th>
                    <th class="px-6 py-4 font-semibold text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                <?php if (empty($users_list)): ?>
                    <tr>
                        <td colspan="6" class="py-12 text-center text-slate-400 text-sm">
                            Tidak ada data pengguna yang sesuai dengan filter pencarian.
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
                                                <span class="rounded bg-blue-500/20 px-1.5 py-0.5 text-[10px] text-blue-300 font-normal">Anda</span>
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
                                               class="rounded-lg border border-indigo-500/30 bg-indigo-500/10 px-2 py-1.5 text-xs font-semibold text-indigo-300 hover:bg-indigo-500/20 transition inline-flex items-center gap-1" title="Profil Terpadu Siswa 360° (Akademik, Presensi, BK, SPP, Perpus)">
                                                <i class="fa-solid fa-id-card-clip text-xs text-indigo-400"></i> 360°
                                            </a>
                                            <a href="student_profile_print.php?id=<?= $u['id'] ?>" target="_blank" 
                                               class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 px-2 py-1.5 text-xs font-semibold text-emerald-400 hover:bg-emerald-500/20 transition inline-flex items-center gap-1" title="Cetak Lembar Buku Induk Siswa">
                                                <i class="fa-solid fa-address-book text-xs"></i> Buku Induk
                                            </a>
                                            <?php if (($u['status'] ?? '') === 'dikeluarkan'): ?>
                                                <a href="../bk/counseling_letter.php?student_id=<?= $u['id'] ?>&type=do" target="_blank" 
                                                   class="rounded-lg border border-rose-500/30 bg-rose-500/15 px-2 py-1.5 text-xs font-bold text-rose-300 hover:bg-rose-500/25 transition inline-flex items-center gap-1" title="Cetak SK Pengembalian Peserta Didik (DO)">
                                                    <i class="fa-solid fa-ban text-xs"></i> SK DO
                                                </a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <a href="users.php?action=edit&id=<?= $u['id'] ?>" 
                                           class="rounded-lg border border-white/10 bg-white/5 px-2.5 py-1.5 text-xs font-semibold text-slate-200 hover:bg-white/10 transition inline-flex items-center gap-1">
                                            <i class="fa-solid fa-pen-to-square text-xs"></i> Edit
                                        </a>
                                        <?php if ($u['id'] !== (int)$_SESSION['user_id']): ?>
                                            <form method="POST" class="inline" onsubmit="return confirm('Yakin ingin menghapus pengguna <?= addslashes(htmlspecialchars($u['name'])) ?>? Data yang dihapus tidak dapat dipulihkan!');">
                                                <input type="hidden" name="form_type" value="delete_user">
                                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                                <?= csrfField() ?>
                                                <button type="submit" class="rounded-lg border border-rose-500/20 bg-rose-500/10 px-2 py-1.5 text-xs font-semibold text-rose-400 hover:bg-rose-500/20 transition inline-flex items-center gap-1 cursor-pointer">
                                                    <i class="fa-solid fa-trash text-xs"></i> Hapus
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1.5 rounded-lg border border-white/5 bg-white/5 px-2.5 py-1 text-xs font-medium text-slate-500" title="Akun dilindungi hanya dapat dikelola Administrator">
                                        <i class="fa-solid fa-lock text-[10px]"></i> Dilindungi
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
        Menampilkan <strong class="text-white"><?= $total_users > 0 ? number_format($offset + 1) : 0 ?></strong> - <strong class="text-white"><?= number_format(min($total_users, $offset + $limit)) ?></strong> dari <strong class="text-white"><?= number_format($total_users) ?></strong> total pengguna
        <?php if ($total_pages > 1): ?>
            <span class="text-slate-500 ml-1">(Hal. <strong class="text-blue-400"><?= $page ?></strong> / <?= $total_pages ?>)</span>
        <?php endif; ?>
    </div>

    <?php if ($total_pages > 1): ?>
        <div class="inline-flex items-center gap-1.5 flex-wrap justify-center">
            <!-- Tombol Previous -->
            <?php if ($page > 1): ?>
                <a href="<?= getUserPaginationUrl($page - 1, $search, $filter_role, $filter_status, $limit) ?>" 
                   class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i> Prev
                </a>
            <?php else: ?>
                <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                    <i class="fa-solid fa-chevron-left text-[10px]"></i> Prev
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
                    Next <i class="fa-solid fa-chevron-right text-[10px]"></i>
                </a>
            <?php else: ?>
                <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                    Next <i class="fa-solid fa-chevron-right text-[10px]"></i>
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
                <i class="fa-solid fa-user-plus text-blue-400"></i> <?= $_SESSION['user_role'] === 'staf' ? 'Tambah Siswa / Orang Tua' : 'Tambah Pengguna Baru' ?>
            </h3>
            <button onclick="document.getElementById('modalCreate').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <input type="hidden" name="form_type" value="create_user">
            <?= csrfField() ?>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Nama Lengkap *</label>
                <input type="text" name="name" required placeholder="Contoh: Budi Santoso" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Email *</label>
                <input type="email" name="email" required placeholder="nama@sekolah.id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300">Peran (Role) *</label>
                    <select name="role" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <?php foreach ($manageable_roles as $k => $lbl): ?>
                            <option value="<?= $k ?>"><?= $lbl ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300">Password Awal *</label>
                    <input type="password" name="password" required placeholder="Min 6 karakter" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Nomor Telepon (Opsional)</label>
                <input type="text" name="phone" placeholder="081234567890" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Alamat / Keterangan (Opsional)</label>
                <textarea name="address" rows="2" placeholder="Alamat tinggal atau domisili..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalCreate').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition cursor-pointer">
                    Simpan Pengguna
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
                <i class="fa-solid fa-user-pen text-blue-400"></i> Edit Pengguna: <?= htmlspecialchars($editing_user['name']) ?>
            </h3>
            <a href="users.php" class="text-slate-400 hover:text-white text-lg"><i class="fa-solid fa-xmark"></i></a>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <input type="hidden" name="form_type" value="edit_user">
            <input type="hidden" name="user_id" value="<?= $editing_user['id'] ?>">
            <?= csrfField() ?>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Nama Lengkap *</label>
                <input type="text" name="name" required value="<?= htmlspecialchars($editing_user['name']) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Email *</label>
                <input type="email" name="email" required value="<?= htmlspecialchars($editing_user['email']) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300">Peran (Role) *</label>
                    <select name="role" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <?php foreach ($manageable_roles as $k => $lbl): ?>
                            <option value="<?= $k ?>" <?= $editing_user['role'] === $k ? 'selected' : '' ?>>
                                <?= $lbl ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300">Ganti Password (Opsional)</label>
                    <input type="password" name="new_password" placeholder="Kosongkan jika tetap" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300">Status Akun / Kesiswaan *</label>
                    <select name="status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <option value="aktif" <?= ($editing_user['status'] ?? 'aktif') === 'aktif' ? 'selected' : '' ?>>🟢 Aktif</option>
                        <option value="skorsing" <?= ($editing_user['status'] ?? '') === 'skorsing' ? 'selected' : '' ?>>🟠 Skorsing (Sanksi Disiplin)</option>
                        <option value="dikeluarkan" <?= ($editing_user['status'] ?? '') === 'dikeluarkan' ? 'selected' : '' ?>>🔴 Dikeluarkan / DO (Drop Out)</option>
                        <option value="mutasi" <?= ($editing_user['status'] ?? '') === 'mutasi' ? 'selected' : '' ?>>🔵 Mutasi (Pindah Sekolah)</option>
                        <option value="lulus" <?= ($editing_user['status'] ?? '') === 'lulus' ? 'selected' : '' ?>>🟣 Lulus (Alumni)</option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-300">Nomor Telepon</label>
                    <input type="text" name="phone" value="<?= htmlspecialchars($editing_user['phone'] ?? '') ?>" placeholder="081234567890" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Alasan Status / No. SK / Catatan Sanksi</label>
                <textarea name="status_reason" rows="2" placeholder="Contoh: SK Pengembalian No. 421.3/SK-DO.105/2026 tgl 27/09/2026 karena akumulasi pelanggaran berat..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-xs text-white outline-none focus:border-blue-500"><?= htmlspecialchars($editing_user['status_reason'] ?? '') ?></textarea>
                <p class="text-[11px] text-slate-500 mt-1 flex items-start gap-1.5">
                    <i class="fa-solid fa-circle-info text-amber-400 mt-0.5 shrink-0"></i>
                    <span>Pengguna dengan status <strong>Dikeluarkan</strong> atau <strong>Skorsing</strong> tidak dapat login ke portal, namun seluruh riwayat nilai, rapor, dan arsip BK tetap tersimpan aman.</span>
                </p>
            </div>

            <div>
                <label class="mb-1 block text-xs font-medium text-slate-300">Alamat Tempat Tinggal</label>
                <textarea name="address" rows="2" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"><?= htmlspecialchars($editing_user['address'] ?? '') ?></textarea>
            </div>

            <?php if ($editing_user['role'] === 'guru' || $editing_user['role'] === 'staf'): ?>
            <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-4 space-y-3">
                <h4 class="text-xs font-bold text-blue-400 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-signature"></i> Identitas Akademik & Tanda Tangan Digital (TTD)
                </h4>
                
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-[11px] font-medium text-slate-300">NIP / NUPTK</label>
                        <input type="text" name="nip" value="<?= htmlspecialchars($editing_user['nip'] ?? '') ?>" placeholder="19820415 200801 2 015" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500 font-mono">
                    </div>
                    <div>
                        <label class="mb-1 block text-[11px] font-medium text-slate-300">Gelar Akademik</label>
                        <input type="text" name="title_degree" value="<?= htmlspecialchars($editing_user['title_degree'] ?? '') ?>" placeholder="Contoh: S.Pd, M.Pd" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white outline-none focus:border-blue-500">
                    </div>
                </div>

                <?php if ($editing_user['role'] === 'staf'): ?>
                <div>
                    <label class="mb-1 block text-[11px] font-medium text-slate-300">Sub-Bidang Penugasan Staf TU</label>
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
                        $cur_dept = $editing_user['staff_department'] ?? 'Administrasi Umum & Persuratan';
                        foreach ($staf_depts as $dept): ?>
                            <option value="<?= $dept ?>" <?= $cur_dept === $dept ? 'selected' : '' ?>><?= $dept ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div>
                    <label class="mb-1 block text-[11px] font-medium text-slate-300">Tanda Tangan Digital Saat Ini:</label>
                    <div class="flex items-center gap-3 bg-slate-950 p-2.5 rounded-xl border border-white/10">
                        <div class="h-12 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center shrink-0">
                            <?php 
                                $user_ttd = !empty($editing_user['signature_image']) ? $editing_user['signature_image'] : 'uploads/signatures/default_teacher_ttd.svg';
                            ?>
                            <img src="<?= htmlspecialchars(resolveAssetUrl($user_ttd, '../../')) ?>" alt="TTD" class="max-h-full max-w-full object-contain">
                        </div>
                        <div class="flex-1 text-[11px] text-slate-400">
                            <label class="block text-[10px] text-slate-500 uppercase font-semibold mb-0.5">Ganti Berkas TTD (PNG/SVG Transparan):</label>
                            <input type="file" name="signature_file" accept=".png,.svg,.webp,.jpg,.jpeg" class="w-full text-[11px] text-slate-300 file:mr-2 file:py-1 file:px-2 file:rounded-lg file:border-0 file:text-[10px] file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500 cursor-pointer">
                        </div>
                    </div>
                    <label class="inline-flex items-center gap-2 mt-2 text-[11px] text-slate-400 cursor-pointer">
                        <input type="checkbox" name="reset_signature" value="1" class="rounded border-white/20 bg-slate-950 text-blue-600 focus:ring-0">
                        <span>Reset tanda tangan ke grafis vektor SVG bawaan</span>
                    </label>
                </div>
            </div>
            <?php endif; ?>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <a href="users.php" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10">
                    Batal
                </a>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition">
                    Simpan Perubahan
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
                <i class="fa-solid fa-file-csv text-emerald-400"></i> Impor Siswa Massal (CSV)
            </h3>
            <button onclick="document.getElementById('modalImportCsv').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="mb-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 p-4 text-xs text-emerald-300">
            <p class="font-bold flex items-center gap-1.5 mb-1 text-sm text-emerald-200">
                <i class="fa-solid fa-circle-info"></i> Petunjuk Format Berkas CSV:
            </p>
            <p class="mb-2 text-slate-300">File CSV harus memiliki kolom urutan: <strong>Nama Lengkap, Email, NISN, Nama Kelas, No HP, Alamat, Password</strong>.</p>
            <a href="users.php?download_template=csv_siswa" class="inline-flex items-center gap-1.5 font-bold underline text-emerald-400 hover:text-emerald-300">
                <i class="fa-solid fa-download"></i> Unduh File Template CSV (.csv) Contoh
            </a>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="form_type" value="import_csv_students">

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300">Pilih Berkas CSV *</label>
                <input type="file" name="csv_file" required accept=".csv,.txt" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-600 file:text-white hover:file:bg-emerald-500">
                <p class="text-[11px] text-slate-500 mt-1">Gunakan pemisah koma (comma-separated values). Password default: Siswa2026! jika kolom password kosong.</p>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalImportCsv').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-emerald-500/25 cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-upload"></i> Mulai Impor Data
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
