<?php
/**
 * Buku Induk Peserta Didik (Student Master Book)
 * Standar Buku Induk Kesiswaan Nasional Kemendikbudristek - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('students.manage');

$school_info = getSchoolSettings($pdo);
$page_title  = __t('admin.student_master_book.page_title', 'Buku Induk Peserta Didik');

// 1. Auto-create tabel student_master_profiles
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `student_master_profiles` (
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
        `num_siblings` INT DEFAULT 0,
        `blood_type` VARCHAR(5) DEFAULT '-',
        `special_needs` VARCHAR(50) DEFAULT 'Tidak Ada',
        `residence_type` VARCHAR(50) DEFAULT 'Bersama Orang Tua',
        `transportation` VARCHAR(50) DEFAULT 'Sepeda Motor',
        `father_name` VARCHAR(150) DEFAULT NULL,
        `father_nik` VARCHAR(30) DEFAULT NULL,
        `father_education` VARCHAR(50) DEFAULT 'SMA/SMK',
        `father_job` VARCHAR(100) DEFAULT 'Wiraswasta',
        `mother_name` VARCHAR(150) DEFAULT NULL,
        `mother_nik` VARCHAR(30) DEFAULT NULL,
        `mother_education` VARCHAR(50) DEFAULT 'SMA/SMK',
        `mother_job` VARCHAR(100) DEFAULT 'Ibu Rumah Tangga',
        `previous_school` VARCHAR(150) DEFAULT NULL,
        `ijazah_no` VARCHAR(50) DEFAULT NULL,
        `accepted_date` DATE DEFAULT NULL,
        `pip_recipient` ENUM('ya', 'tidak') DEFAULT 'tidak',
        `height_cm` INT DEFAULT 0,
        `weight_kg` INT DEFAULT 0,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT `fk_smp_user` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";

// 2. Simpan Data Buku Induk Siswa
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_master_book') {
    if (!validateCsrfToken()) {
        $message = __t('admin.student_master_book.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $student_id       = (int)($_POST['student_id'] ?? 0);
        $nisn             = trim($_POST['nisn'] ?? '');
        $nik              = trim($_POST['nik'] ?? '');
        $no_kk            = trim($_POST['no_kk'] ?? '');
        $no_akta          = trim($_POST['no_akta'] ?? '');
        $birth_place      = trim($_POST['birth_place'] ?? '');
        $birth_date       = !empty($_POST['birth_date']) ? $_POST['birth_date'] : null;
        $religion         = trim($_POST['religion'] ?? 'Islam');
        $nationality      = trim($_POST['nationality'] ?? 'WNI');
        $child_order      = (int)($_POST['child_order'] ?? 1);
        $num_siblings     = (int)($_POST['num_siblings'] ?? 0);
        $blood_type       = trim($_POST['blood_type'] ?? '-');
        $residence_type   = trim($_POST['residence_type'] ?? 'Bersama Orang Tua');
        $transportation   = trim($_POST['transportation'] ?? 'Sepeda Motor');
        $father_name      = trim($_POST['father_name'] ?? '');
        $father_nik       = trim($_POST['father_nik'] ?? '');
        $father_education = trim($_POST['father_education'] ?? 'SMA/SMK');
        $father_job       = trim($_POST['father_job'] ?? 'Wiraswasta');
        $mother_name      = trim($_POST['mother_name'] ?? '');
        $mother_nik       = trim($_POST['mother_nik'] ?? '');
        $mother_education = trim($_POST['mother_education'] ?? 'SMA/SMK');
        $mother_job       = trim($_POST['mother_job'] ?? 'Ibu Rumah Tangga');
        $previous_school  = trim($_POST['previous_school'] ?? '');
        $ijazah_no        = trim($_POST['ijazah_no'] ?? '');
        $accepted_date    = !empty($_POST['accepted_date']) ? $_POST['accepted_date'] : null;
        $pip_recipient    = $_POST['pip_recipient'] ?? 'tidak';
        $height_cm        = (int)($_POST['height_cm'] ?? 0);
        $weight_kg        = (int)($_POST['weight_kg'] ?? 0);

        if ($student_id > 0) {
            // Update juga nisn di tabel users jika diubah
            if ($nisn !== '') {
                $pdo->prepare("UPDATE users SET nisn = ? WHERE id = ?")->execute([$nisn, $student_id]);
            }

            $stmt_upsert = $pdo->prepare("
                INSERT INTO student_master_profiles 
                (student_id, nik, no_kk, no_akta, birth_place, birth_date, religion, nationality, child_order, num_siblings, blood_type, residence_type, transportation, father_name, father_nik, father_education, father_job, mother_name, mother_nik, mother_education, mother_job, previous_school, ijazah_no, accepted_date, pip_recipient, height_cm, weight_kg)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    nik = VALUES(nik),
                    no_kk = VALUES(no_kk),
                    no_akta = VALUES(no_akta),
                    birth_place = VALUES(birth_place),
                    birth_date = VALUES(birth_date),
                    religion = VALUES(religion),
                    nationality = VALUES(nationality),
                    child_order = VALUES(child_order),
                    num_siblings = VALUES(num_siblings),
                    blood_type = VALUES(blood_type),
                    residence_type = VALUES(residence_type),
                    transportation = VALUES(transportation),
                    father_name = VALUES(father_name),
                    father_nik = VALUES(father_nik),
                    father_education = VALUES(father_education),
                    father_job = VALUES(father_job),
                    mother_name = VALUES(mother_name),
                    mother_nik = VALUES(mother_nik),
                    mother_education = VALUES(mother_education),
                    mother_job = VALUES(mother_job),
                    previous_school = VALUES(previous_school),
                    ijazah_no = VALUES(ijazah_no),
                    accepted_date = VALUES(accepted_date),
                    pip_recipient = VALUES(pip_recipient),
                    height_cm = VALUES(height_cm),
                    weight_kg = VALUES(weight_kg)
            ");
            $stmt_upsert->execute([
                $student_id, $nik, $no_kk, $no_akta, $birth_place, $birth_date, $religion, $nationality,
                $child_order, $num_siblings, $blood_type, $residence_type, $transportation,
                $father_name, $father_nik, $father_education, $father_job,
                $mother_name, $mother_nik, $mother_education, $mother_job,
                $previous_school, $ijazah_no, $accepted_date, $pip_recipient, $height_cm, $weight_kg
            ]);

            logActivity($pdo, 'UPDATE_MASTER_BOOK', "Memperbarui lembar Buku Induk Siswa #$student_id ($nisn)");
            $message = __t('admin.student_master_book.saved', 'Lembar Buku Induk Siswa berhasil disimpan!');
            $message_type = "success";
        }
    }
}

// Filter Data
$class_id = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$search   = trim($_GET['search'] ?? '');

$where = ["u.role = 'siswa'"];
$params = [];

if ($class_id > 0) {
    $where[] = "u.class_id = ?";
    $params[] = $class_id;
}

if ($search !== '') {
    $where[] = "(u.name LIKE ? OR u.nisn LIKE ? OR smp.nik LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$where_sql = implode(" AND ", $where);

// Ambil Seluruh Siswa beserta Lembar Buku Induk
$stmt_students = $pdo->prepare("
    SELECT u.id, u.name, u.email, u.gender, u.phone, u.address, u.nisn, u.created_at,
           c.name as class_name, c.grade_level,
           smp.nik, smp.no_kk, smp.no_akta, smp.birth_place, smp.birth_date, smp.religion, smp.nationality,
           smp.child_order, smp.num_siblings, smp.blood_type, smp.residence_type, smp.transportation,
           smp.father_name, smp.father_nik, smp.father_education, smp.father_job,
           smp.mother_name, smp.mother_nik, smp.mother_education, smp.mother_job,
           smp.previous_school, smp.ijazah_no, smp.accepted_date, smp.pip_recipient, smp.height_cm, smp.weight_kg
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN student_master_profiles smp ON u.id = smp.student_id
    WHERE {$where_sql}
    ORDER BY c.grade_level ASC, c.name ASC, u.name ASC
");
$stmt_students->execute($params);
$students = $stmt_students->fetchAll();

// Daftar Kelas untuk Filter
$classes = $pdo->query("SELECT id, name, grade_level FROM classes ORDER BY grade_level ASC, name ASC")->fetchAll();

// Hitung Statistik Buku Induk
$total_students = count($students);
$complete_count = 0;
foreach ($students as $st) {
    // Kriteria lengkap: ada NIK, TTL, nama ayah/ibu, asal sekolah
    if (!empty($st['nik']) && !empty($st['birth_date']) && !empty($st['father_name'] || !empty($st['mother_name'])) && !empty($st['previous_school'])) {
        $complete_count++;
    }
}
$completion_pct = $total_students > 0 ? round(($complete_count / $total_students) * 100) : 0;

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
            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-violet-400 mb-1">
                <span><?= htmlspecialchars(__t('admin.student_master_book.breadcrumb_section', 'Administrasi Kesiswaan & Tata Usaha')) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars(__t('admin.student_master_book.breadcrumb_document', 'Dokumen Abadi Sekolah')) ?></span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-violet-500/20 text-violet-400 border border-violet-500/30">
                    <i class="fa-solid fa-book-bookmark text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('admin.student_master_book.title', 'Buku Induk Peserta Didik')) ?>
            </h1>
            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('admin.student_master_book.subtitle', 'Register pokok kesiswaan lengkap (NIK, Akta, No KK, Data Orang Tua, Asal Sekolah, Imunisasi) standar format dinas pendidikan.')) ?>
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <a href="klapper.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
                <i class="fa-solid fa-arrow-down-a-z text-violet-400"></i> <?= htmlspecialchars(__t('admin.student_master_book.klapper', 'Buku Klapper (A-Z)')) ?>
            </a>
            <a href="student_monthly_report.php" class="rounded-xl border border-blue-500/30 bg-blue-500/10 hover:bg-blue-500/20 px-3.5 py-2.5 text-xs font-semibold text-blue-300 transition flex items-center gap-1.5">
                <i class="fa-solid fa-chart-pie"></i> <?= htmlspecialchars(__t('admin.student_master_book.monthly_report', 'Laporan Keadaan Form 1')) ?>
            </a>
        </div>
    </div>

    <!-- Summary Stats -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
            <span class="text-[10px] uppercase font-bold text-slate-400"><?= htmlspecialchars(__t('admin.student_master_book.total_registered', 'Total Siswa Terdaftar')) ?></span>
            <div class="text-2xl font-black text-white mt-1"><?= number_format($total_students) ?> <?= htmlspecialchars(__t('admin.student_master_book.students_unit', 'Siswa')) ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.student_master_book.in_database', 'Dalam database kesiswaan')) ?></span>
        </div>

        <div class="rounded-2xl border border-violet-500/30 bg-violet-500/5 p-4">
            <span class="text-[10px] uppercase font-bold text-violet-300"><?= htmlspecialchars(__t('admin.student_master_book.completeness', 'Kelengkapan Buku Induk')) ?></span>
            <div class="flex items-baseline gap-2 mt-1">
                <span class="text-2xl font-black text-white"><?= $completion_pct ?>%</span>
                <span class="text-xs text-slate-400">(<?= htmlspecialchars(__tf('admin.student_master_book.complete_ratio', ['complete' => $complete_count, 'total' => $total_students], ':complete / :total lengkap')) ?>)</span>
            </div>
            <div class="mt-2 w-full bg-slate-800 rounded-full h-1.5 overflow-hidden">
                <div class="bg-violet-500 h-1.5 rounded-full" style="width: <?= $completion_pct ?>%"></div>
            </div>
        </div>

        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-4">
            <span class="text-[10px] uppercase font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.student_master_book.print_format', 'Format Cetak Resmi')) ?></span>
            <div class="text-sm font-bold text-white mt-1"><?= htmlspecialchars(__t('admin.student_master_book.print_standard', 'Standar 2 Lembar Folio / A4')) ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.student_master_book.print_note', 'Lengkap kop, pasfoto, dan tanda tangan kepsek')) ?></span>
        </div>
    </div>

    <!-- Filter & Search Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.filter_class', 'Rombel / Kelas')) ?></label>
                    <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-violet-500">
                        <option value="0"><?= htmlspecialchars(__t('admin.student_master_book.all_classes', 'Semua Kelas')) ?></option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $class_id === (int)$c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars(__tf('admin.student_master_book.class_option', ['name' => $c['name'], 'grade' => $c['grade_level']], 'Kelas :name (Tingkat :grade)')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.search_label', 'Cari Nama / NISN / NIK')) ?></label>
                    <div class="relative">
                        <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('admin.student_master_book.search_placeholder', 'Ketik nama atau NISN...'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 pl-8 pr-3 py-1.5 text-xs text-white outline-none focus:border-violet-500 w-64">
                        <i class="fa-solid fa-magnifying-glass absolute left-2.5 top-2 text-slate-500 text-xs"></i>
                    </div>
                </div>

                <div class="self-end">
                    <button type="submit" class="rounded-xl bg-violet-600 hover:bg-violet-500 px-4 py-1.5 text-xs font-bold text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.student_master_book.filter', 'Filter')) ?>
                    </button>
                    <?php if ($class_id > 0 || $search !== ''): ?>
                        <a href="student_master_book.php" class="rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs text-slate-400 hover:text-white"><?= htmlspecialchars(__t('admin.student_master_book.reset', 'Reset')) ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-xs text-slate-400 self-end">
                <?= htmlspecialchars(__t('admin.student_master_book.showing', 'Menampilkan')) ?> <strong class="text-white"><?= count($students) ?></strong> <?= htmlspecialchars(__t('admin.student_master_book.students_unit_lower', 'peserta didik')) ?>
            </div>
        </form>
    </div>

    <!-- Table Buku Induk Siswa -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-3 px-4 text-center w-12">No</th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_master_book.th_name', 'Nama Lengkap Siswa')) ?></th>
                        <th class="py-3 px-4 font-mono">NISN / NIK</th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_master_book.th_class', 'Kelas')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_master_book.th_birth', 'Tempat, Tgl Lahir')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_master_book.th_parent', 'Nama Orang Tua')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('admin.student_master_book.th_data_status', 'Status Data')) ?></th>
                        <th class="py-3 px-4 text-right"><?= htmlspecialchars(__t('admin.student_master_book.th_action', 'Aksi Tata Usaha')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($students)): ?>
                        <tr>
                            <td colspan="8" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-user-slash text-3xl mb-2 block"></i>
                                <?= htmlspecialchars(__t('admin.student_master_book.empty', 'Tidak ada data siswa yang cocok dengan kriteria filter.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $no = 1; foreach ($students as $st): 
                            $is_comp = !empty($st['nik']) && !empty($st['birth_date']) && (!empty($st['father_name']) || !empty($st['mother_name'])) && !empty($st['previous_school']);
                        ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3 px-4 text-center font-mono text-slate-400"><?= $no++ ?></td>
                                <td class="py-3 px-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($st['name']) ?></div>
                                    <div class="text-[11px] text-slate-400 font-mono"><?= htmlspecialchars(__t('admin.student_master_book.master_id', 'ID Induk:')) ?> #<?= sprintf('%04d', $st['id']) ?> • <?= $st['gender'] === 'L' ? htmlspecialchars(__t('admin.student_master_book.gender_male', 'Laki-Laki')) : ($st['gender'] === 'P' ? htmlspecialchars(__t('admin.student_master_book.gender_female', 'Perempuan')) : '-') ?></div>
                                </td>
                                <td class="py-3 px-4 font-mono text-[11px]">
                                    <div class="text-white font-semibold">NISN: <?= htmlspecialchars($st['nisn'] ?: '-') ?></div>
                                    <div class="text-slate-400 text-[10px]">NIK: <?= htmlspecialchars($st['nik'] ?: __t('admin.student_master_book.not_filled', 'Belum diisi')) ?></div>
                                </td>
                                <td class="py-3 px-4">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-bold bg-blue-500/10 text-blue-300 border border-blue-500/20">
                                        <?= htmlspecialchars($st['class_name'] ?? __t('admin.student_master_book.no_class', 'Belum Ada Kelas')) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-4 text-[11px]">
                                    <?= htmlspecialchars($st['birth_place'] ?: '-') ?>, <?= $st['birth_date'] ? date('d/m/Y', strtotime($st['birth_date'])) : '-' ?>
                                </td>
                                <td class="py-3 px-4 text-[11px]">
                                    <div class="text-slate-200"><?= htmlspecialchars(__t('admin.student_master_book.father_initial', 'A:')) ?> <?= htmlspecialchars($st['father_name'] ?: '-') ?></div>
                                    <div class="text-slate-400"><?= htmlspecialchars(__t('admin.student_master_book.mother_initial', 'I:')) ?> <?= htmlspecialchars($st['mother_name'] ?: '-') ?></div>
                                </td>
                                <td class="py-3 px-4 text-center">
                                    <?php if ($is_comp): ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                                            <i class="fa-solid fa-circle-check text-[9px]"></i> <?= htmlspecialchars(__t('admin.student_master_book.complete', 'Lengkap')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/15 text-amber-300 border border-amber-500/30">
                                            <i class="fa-solid fa-triangle-exclamation text-[9px]"></i> <?= htmlspecialchars(__t('admin.student_master_book.incomplete', 'Belum Lengkap')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-4 text-right space-x-1 whitespace-nowrap">
                                    <button onclick="openMasterBookModal(<?= htmlspecialchars(json_encode($st), ENT_QUOTES, 'UTF-8') ?>)" class="rounded-lg bg-violet-600/80 hover:bg-violet-600 px-2.5 py-1 text-[11px] font-bold text-white transition cursor-pointer" title="<?= htmlspecialchars(__t('admin.student_master_book.edit_title', 'Edit Rincian Buku Induk'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('admin.student_master_book.edit', 'Edit')) ?>
                                    </button>
                                    <a href="student_profile_print.php?id=<?= $st['id'] ?>" target="_blank" class="rounded-lg bg-blue-600/80 hover:bg-blue-600 px-2.5 py-1 text-[11px] font-bold text-white transition inline-flex items-center gap-1" title="<?= htmlspecialchars(__t('admin.student_master_book.print_title', 'Cetak Lembar Dokumen Buku Induk'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('admin.student_master_book.master_sheet', 'Lembar Induk')) ?>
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

<!-- Modal Edit Buku Induk Siswa -->
<div id="modalMasterBook" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-2xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-white/10 mb-4">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-book-open text-violet-400"></i> <?= htmlspecialchars(__t('admin.student_master_book.modal_title', 'Kelola Lembar Buku Induk Siswa')) ?>
            </h3>
            <button onclick="document.getElementById('modalMasterBook').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_master_book">
            <input type="hidden" name="student_id" id="mb_student_id">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.modal_name', 'Nama Lengkap Peserta Didik')) ?></label>
                <input type="text" id="mb_student_name" disabled class="w-full rounded-xl border border-white/10 bg-slate-950/50 px-3 py-2 text-xs text-slate-400 cursor-not-allowed">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1">NISN *</label>
                    <input type="text" name="nisn" id="mb_nisn" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500 font-mono">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.modal_nik', 'NIK Siswa (KTP/KIA) *')) ?></label>
                    <input type="text" name="nik" id="mb_nik" placeholder="<?= htmlspecialchars(__t('admin.student_master_book.nik_placeholder', '16 Digit NIK'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500 font-mono">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.modal_kk', 'Nomor Kartu Keluarga (KK)')) ?></label>
                    <input type="text" name="no_kk" id="mb_no_kk" placeholder="<?= htmlspecialchars(__t('admin.student_master_book.kk_placeholder', '16 Digit No. KK'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500 font-mono">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.modal_akta', 'No. Registrasi Akta Lahir')) ?></label>
                    <input type="text" name="no_akta" id="mb_no_akta" placeholder="<?= htmlspecialchars(__t('admin.student_master_book.akta_placeholder', 'Contoh: 3171-LT-...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.birth_place', 'Tempat Lahir')) ?></label>
                    <input type="text" name="birth_place" id="mb_birth_place" placeholder="<?= htmlspecialchars(__t('admin.student_master_book.birth_place_placeholder', 'Kota Kelahiran'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.birth_date', 'Tanggal Lahir')) ?></label>
                    <input type="date" name="birth_date" id="mb_birth_date" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.religion', 'Agama')) ?></label>
                    <select name="religion" id="mb_religion" class="w-full rounded-xl border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                        <option value="Islam">Islam</option>
                        <option value="Kristen">Kristen</option>
                        <option value="Katolik">Katolik</option>
                        <option value="Hindu">Hindu</option>
                        <option value="Buddha">Buddha</option>
                        <option value="Konghucu">Konghucu</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.blood_type', 'Golongan Darah')) ?></label>
                    <select name="blood_type" id="mb_blood_type" class="w-full rounded-xl border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                        <option value="-">-</option>
                        <option value="A">A</option>
                        <option value="B">B</option>
                        <option value="AB">AB</option>
                        <option value="O">O</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.child_order', 'Anak Ke-')) ?></label>
                    <input type="number" name="child_order" id="mb_child_order" min="1" class="w-full rounded-xl border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.num_siblings', 'Jumlah Saudara')) ?></label>
                    <input type="number" name="num_siblings" id="mb_num_siblings" min="0" class="w-full rounded-xl border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                </div>
            </div>

            <!-- Bagian Orang Tua -->
            <div class="rounded-2xl border border-white/10 bg-slate-950/40 p-3.5 space-y-3">
                <div class="text-xs font-bold text-violet-300 uppercase tracking-wider">
                    <?= htmlspecialchars(__t('admin.student_master_book.parent_data', 'Data Pokok Orang Tua / Wali')) ?>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-0.5"><?= htmlspecialchars(__t('admin.student_master_book.father_name', 'Nama Ayah Kandung')) ?></label>
                        <input type="text" name="father_name" id="mb_father_name" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-0.5"><?= htmlspecialchars(__t('admin.student_master_book.father_job', 'Pekerjaan Ayah')) ?></label>
                        <input type="text" name="father_job" id="mb_father_job" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-0.5"><?= htmlspecialchars(__t('admin.student_master_book.mother_name', 'Nama Ibu Kandung')) ?></label>
                        <input type="text" name="mother_name" id="mb_mother_name" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-0.5"><?= htmlspecialchars(__t('admin.student_master_book.mother_job', 'Pekerjaan Ibu')) ?></label>
                        <input type="text" name="mother_job" id="mb_mother_job" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                    </div>
                </div>
            </div>

            <!-- Asal Sekolah & Bantuan -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.previous_school', 'Sekolah Asal Sebelumnya')) ?></label>
                    <input type="text" name="previous_school" id="mb_previous_school" placeholder="<?= htmlspecialchars(__t('admin.student_master_book.previous_school_placeholder', 'Contoh: SMP Negeri 1 Jakarta'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.ijazah_no', 'Nomor Ijazah Sebelumnya')) ?></label>
                    <input type="text" name="ijazah_no" id="mb_ijazah_no" placeholder="DN-01/..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500 font-mono">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_master_book.pip_recipient', 'Penerima KIP / PIP?')) ?></label>
                    <select name="pip_recipient" id="mb_pip_recipient" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none focus:border-violet-500">
                        <option value="tidak"><?= htmlspecialchars(__t('admin.student_master_book.no', 'Tidak')) ?></option>
                        <option value="ya"><?= htmlspecialchars(__t('admin.student_master_book.yes_pip', 'Ya (Penerima Program Indonesia Pintar)')) ?></option>
                    </select>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalMasterBook').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_master_book.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-violet-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-violet-500/20 hover:bg-violet-500 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_master_book.save_sheet', 'Simpan Lembar Buku Induk')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openMasterBookModal(data) {
    document.getElementById('mb_student_id').value = data.id;
    document.getElementById('mb_student_name').value = data.name + ' (' + (data.class_name || <?= json_encode(__t('admin.student_master_book.no_class_short', 'Tanpa Kelas')) ?>) + ')';
    document.getElementById('mb_nisn').value = data.nisn || '';
    document.getElementById('mb_nik').value = data.nik || '';
    document.getElementById('mb_no_kk').value = data.no_kk || '';
    document.getElementById('mb_no_akta').value = data.no_akta || '';
    document.getElementById('mb_birth_place').value = data.birth_place || '';
    document.getElementById('mb_birth_date').value = data.birth_date || '';
    document.getElementById('mb_religion').value = data.religion || 'Islam';
    document.getElementById('mb_blood_type').value = data.blood_type || '-';
    document.getElementById('mb_child_order').value = data.child_order || 1;
    document.getElementById('mb_num_siblings').value = data.num_siblings || 0;
    document.getElementById('mb_father_name').value = data.father_name || '';
    document.getElementById('mb_father_job').value = data.father_job || '';
    document.getElementById('mb_mother_name').value = data.mother_name || '';
    document.getElementById('mb_mother_job').value = data.mother_job || '';
    document.getElementById('mb_previous_school').value = data.previous_school || '';
    document.getElementById('mb_ijazah_no').value = data.ijazah_no || '';
    document.getElementById('mb_pip_recipient').value = data.pip_recipient || 'tidak';

    document.getElementById('modalMasterBook').classList.remove('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

