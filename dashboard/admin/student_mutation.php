<?php
/**
 * Modul Mutasi Peserta Didik (Mutasi Masuk & Mutasi Keluar)
 * Standar Pelaporan Administrasi Tata Usaha ke Dinas Pendidikan - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('students.manage');

$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';
$school_info = getSchoolSettings($pdo);
$page_title  = __t('admin.student_mutation.page_title', 'Manajemen Mutasi Siswa (Masuk & Keluar)');

// 1. Auto-create tabel student_mutations
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `student_mutations` (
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
        `status` ENUM('diajukan', 'disetujui', 'selesai', 'dibatalkan') NOT NULL DEFAULT 'disetujui',
        `processed_by` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`mutation_type`),
        INDEX (`mutation_date`),
        INDEX (`student_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";

// 2. Handler POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('admin.student_mutation.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // A. Proses Mutasi Keluar Siswa
        if ($action === 'create_mutation_out') {
            $student_id     = (int)($_POST['student_id'] ?? 0);
            $school_target  = trim($_POST['school_target'] ?? '');
            $reason         = trim($_POST['reason'] ?? 'Mengikuti Kepindahan Domisili Orang Tua');
            $mutation_date  = $_POST['mutation_date'] ?? date('Y-m-d');
            $letter_number  = trim($_POST['letter_number'] ?? '');
            $dinas_no       = trim($_POST['dinas_validation_no'] ?? '');

            if ($student_id <= 0 || empty($school_target)) {
                $message = __t('admin.student_mutation.error_student_target', 'Siswa dan nama sekolah tujuan wajib diisi.');
                $message_type = "error";
            } else {
                $stmt_st = $pdo->prepare("SELECT id, name, nisn, gender, class_id FROM users WHERE id = ? AND role = 'siswa'");
                $stmt_st->execute([$student_id]);
                $st = $stmt_st->fetch();

                if ($st) {
                    if (empty($letter_number)) {
                        $clean_seq = (int)$pdo->query("SELECT COUNT(*) FROM student_mutations WHERE YEAR(mutation_date) = YEAR(CURDATE())")->fetchColumn() + 1;
                        $letter_number = sprintf("421.2/%03d/MUT-OUT/%s/%s", $clean_seq, date('m', strtotime($mutation_date)), date('Y', strtotime($mutation_date)));
                    }

                    $stmt_ins = $pdo->prepare("
                        INSERT INTO student_mutations 
                        (mutation_type, student_id, student_name, nisn, gender, class_id, school_partner, letter_number, mutation_date, reason, dinas_validation_no, status, processed_by)
                        VALUES ('keluar', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'disetujui', ?)
                    ");
                    $stmt_ins->execute([
                        $st['id'], $st['name'], $st['nisn'], $st['gender'] ?: 'L', $st['class_id'],
                        $school_target, $letter_number, $mutation_date, $reason, $dinas_no, $user_id
                    ]);
                    $mut_id = $pdo->lastInsertId();

                    // Lepaskan siswa dari rombel kelas aktif (class_id = NULL) dan tandai alamat mutasi
                    $pdo->prepare("UPDATE users SET class_id = NULL WHERE id = ?")->execute([$student_id]);

                    // Catat ke Buku Agenda Surat Keluar TU
                    $pdo->prepare("
                        INSERT INTO mail_archives 
                        (mail_type, agenda_no, reference_no, sender_or_recipient, subject, mail_date, received_or_sent_date, status, created_by)
                        VALUES ('keluar', ?, ?, ?, ?, ?, ?, 'terkirim', ?)
                    ")->execute([
                        "AG-MUT-" . str_pad($mut_id, 4, '0', STR_PAD_LEFT),
                        $letter_number,
                        $school_target,
                        "Surat Keterangan Pindah Sekolah (Mutasi Keluar) a.n. " . $st['name'],
                        $mutation_date,
                        $mutation_date,
                        $user_id
                    ]);

                    logActivity($pdo, 'MUTATION_OUT', "Memproses mutasi keluar siswa #$student_id ({$st['name']}) ke $school_target");
                    $message = __tf('admin.student_mutation.out_success', ['name' => htmlspecialchars($st['name'])], 'Mutasi keluar siswa (:name) berhasil diproses! Surat Keterangan Pindah Sekolah siap dicetak.');
                    $message_type = "success";
                }
            }
        }

        // B. Proses Mutasi Masuk Siswa
        elseif ($action === 'create_mutation_in') {
            $student_name   = trim($_POST['student_name'] ?? '');
            $nisn           = trim($_POST['nisn'] ?? '');
            $gender         = $_POST['gender'] ?? 'L';
            $target_class_id= (int)($_POST['target_class_id'] ?? 0);
            $school_origin  = trim($_POST['school_origin'] ?? '');
            $letter_number  = trim($_POST['letter_number'] ?? '');
            $mutation_date  = $_POST['mutation_date'] ?? date('Y-m-d');
            $reason         = trim($_POST['reason'] ?? 'Pindah domisili mengikuti orang tua');
            $phone          = trim($_POST['phone'] ?? '');

            if (empty($student_name) || empty($school_origin)) {
                $message = __t('admin.student_mutation.error_name_origin', 'Nama siswa dan nama sekolah asal wajib diisi.');
                $message_type = "error";
            } else {
                // Generate username email otomatis
                $clean_user = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $student_name));
                $email = $clean_user . '_' . substr(uniqid('', true), -6) . "@siswa.sekolah.id";
                $chk_email = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                $chk_email->execute([$email]);
                if ($chk_email->fetch()) {
                    $email = $clean_user . '_' . uniqid() . "@siswa.sekolah.id";
                }
                $default_pass = password_hash('password', PASSWORD_DEFAULT);

                // Tambahkan akun siswa ke tabel users
                $stmt_u = $pdo->prepare("
                    INSERT INTO users (name, email, password, role, class_id, nisn, gender, phone)
                    VALUES (?, ?, ?, 'siswa', ?, ?, ?, ?)
                ");
                $stmt_u->execute([$student_name, $email, $default_pass, $target_class_id ?: null, $nisn, $gender, $phone]);
                $new_student_id = $pdo->lastInsertId();

                if (empty($letter_number)) {
                    $clean_seq = (int)$pdo->query("SELECT COUNT(*) FROM student_mutations WHERE YEAR(mutation_date) = YEAR(CURDATE())")->fetchColumn() + 1;
                    $letter_number = sprintf("421.2/%03d/MUT-IN/%s/%s", $clean_seq, date('m', strtotime($mutation_date)), date('Y', strtotime($mutation_date)));
                }

                // Simpan riwayat mutasi masuk
                $stmt_ins = $pdo->prepare("
                    INSERT INTO student_mutations 
                    (mutation_type, student_id, student_name, nisn, gender, class_id, school_partner, letter_number, mutation_date, reason, status, processed_by)
                    VALUES ('masuk', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'disetujui', ?)
                ");
                $stmt_ins->execute([
                    $new_student_id, $student_name, $nisn, $gender, $target_class_id ?: null,
                    $school_origin, $letter_number, $mutation_date, $reason, $user_id
                ]);

                logActivity($pdo, 'MUTATION_IN', "Memproses mutasi masuk siswa #$new_student_id ($student_name) dari $school_origin");
                $message = __tf('admin.student_mutation.in_success', ['name' => $student_name], 'Siswa mutasi masuk (:name) berhasil didaftarkan dan ditempatkan di rombel!');
                $message_type = "success";
            }
        }
    }
}

// Filter Data Mutasi
$filter_type  = $_GET['type'] ?? '';
$filter_year  = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
$search       = trim($_GET['search'] ?? '');

$where = [];
$params = [];

if ($filter_type !== '' && in_array($filter_type, ['masuk', 'keluar'], true)) {
    $where[] = "m.mutation_type = ?";
    $params[] = $filter_type;
}

if ($filter_year > 0) {
    $where[] = "YEAR(m.mutation_date) = ?";
    $params[] = $filter_year;
}

if ($search !== '') {
    $where[] = "(m.student_name LIKE ? OR m.nisn LIKE ? OR m.school_partner LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$where_sql = $where ? "WHERE " . implode(" AND ", $where) : "";

$stmt_mutations = $pdo->prepare("
    SELECT m.*, c.name as class_name, u.name as processor_name
    FROM student_mutations m
    LEFT JOIN classes c ON m.class_id = c.id
    LEFT JOIN users u ON m.processed_by = u.id
    {$where_sql}
    ORDER BY m.mutation_date DESC, m.id DESC
");
$stmt_mutations->execute($params);
$mutations = $stmt_mutations->fetchAll();

// Daftar Siswa Aktif untuk Mutasi Keluar
$active_students = $pdo->query("
    SELECT u.id, u.name, u.nisn, c.name as class_name 
    FROM users u 
    LEFT JOIN classes c ON u.class_id = c.id 
    WHERE u.role = 'siswa' AND u.class_id IS NOT NULL 
    ORDER BY c.name ASC, u.name ASC
")->fetchAll();

// Daftar Kelas untuk Mutasi Masuk
$classes = $pdo->query("SELECT id, name, grade_level FROM classes ORDER BY grade_level ASC, name ASC")->fetchAll();

// KPI Stats
$stat_keluar_year = (int)$pdo->query("SELECT COUNT(*) FROM student_mutations WHERE mutation_type = 'keluar' AND YEAR(mutation_date) = YEAR(CURDATE())")->fetchColumn();
$stat_masuk_year  = (int)$pdo->query("SELECT COUNT(*) FROM student_mutations WHERE mutation_type = 'masuk' AND YEAR(mutation_date) = YEAR(CURDATE())")->fetchColumn();

require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Flash Messages -->
    <?php if ($message): ?>
        <div class="rounded-2xl border p-4 flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/20 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/20 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-rose-400' ?> text-lg"></i>
                <span class="text-xs sm:text-sm font-semibold"><?= htmlspecialchars($message) ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
    <?php endif; ?>

    <!-- Header Section -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-rose-400 mb-1">
                <span><?= htmlspecialchars(__t('admin.student_mutation.breadcrumb_section', 'Administrasi Kesiswaan & Tata Usaha')) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars(__t('admin.student_mutation.breadcrumb_standard', 'Standar Dinas Pendidikan')) ?></span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-rose-500/20 text-rose-400 border border-rose-500/30">
                    <i class="fa-solid fa-right-left text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('admin.student_mutation.title', 'Mutasi Siswa (Masuk & Keluar)')) ?>
            </h1>
            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('admin.student_mutation.subtitle', 'Pencatatan perpindahan peserta didik, penerbitan Surat Keterangan Pindah Sekolah resmi, dan pelaporan berkala dinas.')) ?>
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <button onclick="document.getElementById('modalMutationOut').classList.remove('hidden')" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-rose-500/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-arrow-right-from-bracket"></i> <?= htmlspecialchars(__t('admin.student_mutation.btn_out', 'Proses Mutasi Keluar')) ?>
            </button>
            <button onclick="document.getElementById('modalMutationIn').classList.remove('hidden')" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-emerald-500/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-arrow-right-to-bracket"></i> <?= htmlspecialchars(__t('admin.student_mutation.btn_in', 'Catat Mutasi Masuk')) ?>
            </button>
            <a href="student_monthly_report.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
                <i class="fa-solid fa-chart-pie text-blue-400"></i> <?= htmlspecialchars(__t('admin.student_mutation.form1', 'Form 1 Dinas')) ?>
            </a>
        </div>
    </div>

    <!-- KPI Summary Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-rose-500/30 bg-rose-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-rose-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__tf('admin.student_mutation.kpi_out_title', ['year' => date('Y')], 'Mutasi Keluar Tahun :year')) ?></span>
                <i class="fa-solid fa-arrow-up-right-from-square text-rose-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= htmlspecialchars(__tf('admin.student_mutation.kpi_unit', ['count' => $stat_keluar_year], ':count Siswa')) ?></div>
            <div class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__t('admin.student_mutation.kpi_out_sub', 'Pindah ke sekolah lain')) ?></div>
        </div>

        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-emerald-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__tf('admin.student_mutation.kpi_in_title', ['year' => date('Y')], 'Mutasi Masuk Tahun :year')) ?></span>
                <i class="fa-solid fa-arrow-down-left-and-up-right-to-center text-emerald-400"></i>
            </div>
            <div class="text-3xl font-black text-white"><?= htmlspecialchars(__tf('admin.student_mutation.kpi_unit', ['count' => $stat_masuk_year], ':count Siswa')) ?></div>
            <div class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__t('admin.student_mutation.kpi_in_sub', 'Pindahan dari sekolah lain')) ?></div>
        </div>

        <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-4">
            <div class="flex items-center justify-between text-xs text-blue-300 font-semibold mb-2">
                <span><?= htmlspecialchars(__t('admin.student_mutation.kpi_form_title', 'Integrasi Form 1 Dinas')) ?></span>
                <i class="fa-solid fa-sync text-blue-400"></i>
            </div>
            <div class="text-sm font-bold text-white mt-1"><?= htmlspecialchars(__t('admin.student_mutation.kpi_form_status', 'Sinkron Otomatis')) ?></div>
            <div class="text-[10px] text-slate-400 mt-1"><?= htmlspecialchars(__t('admin.student_mutation.kpi_form_sub', 'Mempengaruhi rekap siswa bulanan dinas')) ?></div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.filter_type', 'Jenis Mutasi')) ?></label>
                    <select name="type" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-rose-500">
                        <option value=""><?= htmlspecialchars(__t('admin.student_mutation.all_mutations', 'Semua Mutasi')) ?></option>
                        <option value="keluar" <?= $filter_type === 'keluar' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_mutation.opt_out', 'Mutasi Keluar (Pindah ke Luar)')) ?></option>
                        <option value="masuk" <?= $filter_type === 'masuk' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_mutation.opt_in', 'Mutasi Masuk (Siswa Pindahan)')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.filter_year', 'Tahun Mutasi')) ?></label>
                    <select name="year" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-rose-500">
                        <?php for ($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                            <option value="<?= $y ?>" <?= $filter_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.filter_search', 'Cari Nama / Sekolah')) ?></label>
                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('admin.student_mutation.search_placeholder', 'Nama siswa atau sekolah...'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-rose-500 w-52">
                </div>

                <div class="self-end">
                    <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-1.5 text-xs font-bold text-white transition"><?= htmlspecialchars(__t('admin.student_mutation.filter', 'Filter')) ?></button>
                    <?php if ($filter_type !== '' || $search !== ''): ?>
                        <a href="student_mutation.php" class="rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs text-slate-400 hover:text-white"><?= htmlspecialchars(__t('admin.student_mutation.reset', 'Reset')) ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-xs text-slate-400 self-end">
                <?= htmlspecialchars(__t('admin.student_mutation.showing', 'Menampilkan')) ?> <strong class="text-white"><?= count($mutations) ?></strong> <?= htmlspecialchars(__t('admin.student_mutation.history_unit', 'riwayat mutasi')) ?>
            </div>
        </form>
    </div>

    <!-- Table Mutasi -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_mutation.th_type', 'Jenis')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_mutation.th_student', 'Nama Siswa & NISN')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_mutation.th_class', 'Kelas')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_mutation.th_school', 'Sekolah Asal / Tujuan')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_mutation.th_letter', 'Nomor Surat')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_mutation.th_date', 'Tanggal Mutasi')) ?></th>
                        <th class="py-3 px-4 text-right"><?= htmlspecialchars(__t('admin.student_mutation.th_action', 'Aksi Dokumen')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($mutations)): ?>
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-arrows-split-up-and-left text-3xl mb-2 block"></i>
                                <?= htmlspecialchars(__t('admin.student_mutation.empty', 'Belum ada riwayat mutasi siswa pada periode ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($mutations as $m): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3.5 px-4">
                                    <?php if ($m['mutation_type'] === 'keluar'): ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-rose-500/15 text-rose-300 border border-rose-500/30">
                                            <i class="fa-solid fa-arrow-up-right-from-square"></i> <?= htmlspecialchars(__t('admin.student_mutation.badge_out', 'Mutasi Keluar')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                                            <i class="fa-solid fa-arrow-down-left-and-up-right-to-center"></i> <?= htmlspecialchars(__t('admin.student_mutation.badge_in', 'Mutasi Masuk')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($m['student_name']) ?></div>
                                    <div class="text-[11px] text-slate-400 font-mono">NISN: <?= htmlspecialchars($m['nisn'] ?: '-') ?> (<?= $m['gender'] === 'L' ? htmlspecialchars(__t('admin.student_mutation.gender_male', 'Laki-Laki')) : htmlspecialchars(__t('admin.student_mutation.gender_female', 'Perempuan')) ?>)</div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <?= htmlspecialchars($m['class_name'] ?: __t('admin.student_mutation.class_general', 'Umum / Mutasi')) ?>
                                </td>
                                <td class="py-3.5 px-4 font-semibold text-white">
                                    <?= htmlspecialchars($m['school_partner']) ?>
                                    <div class="text-[10px] text-slate-400 font-normal"><?= htmlspecialchars($m['reason']) ?></div>
                                </td>
                                <td class="py-3.5 px-4 font-mono text-[11px] text-slate-300">
                                    <?= htmlspecialchars($m['letter_number']) ?>
                                </td>
                                <td class="py-3.5 px-4 font-mono text-[11px]">
                                    <?= date('d/m/Y', strtotime($m['mutation_date'])) ?>
                                </td>
                                <td class="py-3.5 px-4 text-right">
                                    <a href="student_mutation_print.php?id=<?= $m['id'] ?>" target="_blank" class="rounded-lg bg-rose-500/10 hover:bg-rose-500/20 border border-rose-500/30 px-2.5 py-1 text-[11px] font-bold text-rose-300 transition inline-flex items-center gap-1">
                                        <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('admin.student_mutation.print_letter', 'Cetak Surat Mutasi')) ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Mutasi Keluar -->
<div id="modalMutationOut" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-white/10">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-arrow-right-from-bracket text-rose-400"></i> <?= htmlspecialchars(__t('admin.student_mutation.modal_out_title', 'Form Siswa Mutasi Keluar')) ?>
            </h3>
            <button onclick="document.getElementById('modalMutationOut').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_mutation_out">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.select_student', 'Pilih Peserta Didik yang Pindah *')) ?></label>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                    <option value=""><?= htmlspecialchars(__t('admin.student_mutation.choose_active', '-- Pilih Siswa Aktif --')) ?></option>
                    <?php foreach ($active_students as $as): ?>
                        <option value="<?= $as['id'] ?>">
                            <?= htmlspecialchars($as['name']) ?> (<?= htmlspecialchars($as['class_name'] ?? __t('admin.student_mutation.class_general_short', 'Umum')) ?>) - NISN: <?= htmlspecialchars($as['nisn'] ?: '-') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.school_target', 'Sekolah Tujuan Kepindahan *')) ?></label>
                <input type="text" name="school_target" required placeholder="<?= htmlspecialchars(__t('admin.student_mutation.school_target_placeholder', 'Contoh: SMAN 1 Yogyakarta / SMPN 3 Surabaya'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.effective_date', 'Tanggal Efektif Mutasi *')) ?></label>
                    <input type="date" name="mutation_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.letter_optional', 'Nomor Surat (Opsional)')) ?></label>
                    <input type="text" name="letter_number" placeholder="<?= htmlspecialchars(__t('admin.student_mutation.letter_placeholder', 'Otomatis digenerate sistem'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500 font-mono">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.reason_label', 'Alasan Kepindahan')) ?></label>
                <textarea name="reason" rows="2" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-rose-500">Mengikuti kepindahan domisili orang tua / wali murid</textarea>
            </div>

            <div class="rounded-xl border border-rose-500/20 bg-rose-500/10 p-3 text-[11px] text-rose-300">
                <i class="fa-solid fa-info-circle mr-1"></i> <?= htmlspecialchars(__t('admin.student_mutation.out_note', 'Setelah diproses, siswa akan otomatis dilepas dari rombel kelas dan Surat Keterangan Pindah Sekolah resmi dapat langsung dicetak.')) ?>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalMutationOut').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_mutation.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-rose-500/20 hover:bg-rose-500 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_mutation.btn_out', 'Proses Mutasi Keluar')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Mutasi Masuk -->
<div id="modalMutationIn" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-white/10">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-arrow-right-to-bracket text-emerald-400"></i> <?= htmlspecialchars(__t('admin.student_mutation.modal_in_title', 'Pendaftaran Siswa Mutasi Masuk')) ?>
            </h3>
            <button onclick="document.getElementById('modalMutationIn').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_mutation_in">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.new_student_name', 'Nama Lengkap Siswa Baru *')) ?></label>
                <input type="text" name="student_name" required placeholder="<?= htmlspecialchars(__t('admin.student_mutation.new_student_placeholder', 'Nama lengkap sesuai akta lahir'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.nisn_label', 'NISN *')) ?></label>
                    <input type="text" name="nisn" required placeholder="<?= htmlspecialchars(__t('admin.student_mutation.nisn_placeholder', '10 Digit NISN'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.gender_label', 'Jenis Kelamin')) ?></label>
                    <select name="gender" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
                        <option value="L"><?= htmlspecialchars(__t('admin.student_mutation.opt_male', 'Laki-Laki (L)')) ?></option>
                        <option value="P"><?= htmlspecialchars(__t('admin.student_mutation.opt_female', 'Perempuan (P)')) ?></option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.origin_school', 'Sekolah Asal Sebelumnya *')) ?></label>
                    <input type="text" name="school_origin" required placeholder="<?= htmlspecialchars(__t('admin.student_mutation.origin_placeholder', 'Nama sekolah asal'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.place_class', 'Tempatkan di Rombel Kelas')) ?></label>
                    <select name="target_class_id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
                        <option value="0"><?= htmlspecialchars(__t('admin.student_mutation.not_determined', '-- Belum Ditentukan --')) ?></option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars(__t('admin.student_mutation.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.entry_date', 'Tanggal Masuk *')) ?></label>
                    <input type="date" name="mutation_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_mutation.phone_label', 'No. HP Siswa / Ortu')) ?></label>
                    <input type="text" name="phone" placeholder="08xxxxxxxx" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-emerald-500">
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalMutationIn').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_mutation.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-emerald-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-emerald-500/20 hover:bg-emerald-500 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_mutation.register_in', 'Daftarkan Siswa Mutasi Masuk')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

