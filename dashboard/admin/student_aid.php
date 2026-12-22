<?php
/**
 * Register Bantuan Sosial Kesiswaan (PIP / KIP / Beasiswa / Afirmasi)
 * Standar Tata Usaha Urusan Kesiswaan - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('students.manage');

$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';
$school_info = getSchoolSettings($pdo);
$page_title  = __t('admin.student_aid.page_title', 'Bantuan Sosial & Beasiswa Kesiswaan (PIP / KIP)');

// 1. Auto-create tabel student_aid
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `student_aid` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `student_id` INT NOT NULL,
        `aid_type` ENUM('PIP_Kemendikbud', 'KIP_Sekolah', 'Beasiswa_Prestasi', 'Beasiswa_Tahfidz', 'Bantuan_Afirmasi', 'Lainnya') NOT NULL DEFAULT 'PIP_Kemendikbud',
        `stage_batch` VARCHAR(100) NOT NULL DEFAULT 'Tahap I',
        `academic_year` VARCHAR(20) NOT NULL DEFAULT '2026/2027',
        `nominal` DECIMAL(12,2) NOT NULL DEFAULT 1000000.00,
        `bank_name` VARCHAR(50) NOT NULL DEFAULT 'Bank BRI / BNI',
        `account_number` VARCHAR(50) DEFAULT NULL,
        `virtual_account` VARCHAR(50) DEFAULT NULL,
        `distribution_status` ENUM('usulan', 'sk_nominasi', 'sk_pemberian', 'rekening_aktif', 'cair', 'diterima_siswa') NOT NULL DEFAULT 'sk_nominasi',
        `distribution_date` DATE DEFAULT NULL,
        `notes` TEXT DEFAULT NULL,
        `recorded_by` INT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`student_id`),
        INDEX (`aid_type`),
        INDEX (`distribution_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$message = "";
$message_type = "";

// 2. Handler POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('admin.student_aid.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        // A. Tambah Usulan / Penetapan Bantuan
        if ($action === 'add_aid') {
            $student_id     = (int)($_POST['student_id'] ?? 0);
            $aid_type       = $_POST['aid_type'] ?? 'PIP_Kemendikbud';
            $stage_batch    = trim($_POST['stage_batch'] ?? 'Tahap I');
            $nominal        = (float)($_POST['nominal'] ?? 1000000);
            $bank_name      = trim($_POST['bank_name'] ?? 'Bank BRI');
            $acc_number     = trim($_POST['account_number'] ?? '');
            $va_number      = trim($_POST['virtual_account'] ?? '');
            $status         = $_POST['distribution_status'] ?? 'sk_nominasi';
            $dist_date      = !empty($_POST['distribution_date']) ? $_POST['distribution_date'] : null;
            $notes          = trim($_POST['notes'] ?? '');

            if ($student_id <= 0) {
                $message = __t('admin.student_aid.select_student_error', 'Pilih peserta didik penerima bantuan.');
                $message_type = "error";
            } else {
                $stmt_ins = $pdo->prepare("
                    INSERT INTO student_aid 
                    (student_id, aid_type, stage_batch, academic_year, nominal, bank_name, account_number, virtual_account, distribution_status, distribution_date, notes, recorded_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt_ins->execute([
                    $student_id, $aid_type, $stage_batch, $school_info['academic_year'] ?? '2026/2027',
                    $nominal, $bank_name, $acc_number, $va_number, $status, $dist_date, $notes, $user_id
                ]);

                // Update flag pip_recipient di student_master_profiles jika ada
                if (strpos($aid_type, 'PIP') !== false) {
                    $pdo->prepare("
                        INSERT INTO student_master_profiles (student_id, pip_recipient)
                        VALUES (?, 'ya')
                        ON DUPLICATE KEY UPDATE pip_recipient = 'ya'
                    ")->execute([$student_id]);
                }

                logActivity($pdo, 'ADD_STUDENT_AID', "Mendaftarkan bantuan $aid_type untuk siswa #$student_id (Nominal: $nominal)");
                $message = __t('admin.student_aid.saved', 'Data bantuan kesiswaan berhasil dicatat!');
                $message_type = "success";
            }
        }

        // B. Update Status Penyaluran Bantuan
        elseif ($action === 'update_aid_status') {
            $aid_id     = (int)($_POST['aid_id'] ?? 0);
            $new_status = $_POST['new_status'] ?? 'cair';
            $dist_date  = !empty($_POST['distribution_date']) ? $_POST['distribution_date'] : date('Y-m-d');

            $stmt_up = $pdo->prepare("
                UPDATE student_aid 
                SET distribution_status = ?, distribution_date = ? 
                WHERE id = ?
            ");
            $stmt_up->execute([$new_status, $dist_date, $aid_id]);

            logActivity($pdo, 'UPDATE_AID_STATUS', "Memperbarui status bantuan #$aid_id menjadi $new_status");
            $message = __t('admin.student_aid.status_updated', 'Status penyaluran dana bantuan berhasil diperbarui!');
            $message_type = "success";
        }
    }
}

// Filter Data
$filter_type   = $_GET['type'] ?? '';
$filter_status = $_GET['status'] ?? '';
$filter_class  = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
$search        = trim($_GET['search'] ?? '');

$where = [];
$params = [];

if ($filter_type !== '') {
    $where[] = "a.aid_type = ?";
    $params[] = $filter_type;
}

if ($filter_status !== '') {
    $where[] = "a.distribution_status = ?";
    $params[] = $filter_status;
}

if ($filter_class > 0) {
    $where[] = "u.class_id = ?";
    $params[] = $filter_class;
}

if ($search !== '') {
    $where[] = "(u.name LIKE ? OR u.nisn LIKE ? OR a.virtual_account LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$where_sql = $where ? "WHERE " . implode(" AND ", $where) : "";

$stmt_aids = $pdo->prepare("
    SELECT a.*, u.name as student_name, u.nisn, u.gender, c.name as class_name,
           rec.name as recorder_name
    FROM student_aid a
    JOIN users u ON a.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN users rec ON a.recorded_by = rec.id
    {$where_sql}
    ORDER BY a.id DESC
");
$stmt_aids->execute($params);
$aids = $stmt_aids->fetchAll();

// KPI Stats
$stat_total_nominal = (float)$pdo->query("SELECT COALESCE(SUM(nominal), 0) FROM student_aid WHERE distribution_status IN ('cair', 'diterima_siswa')")->fetchColumn();
$stat_recipient_cnt = (int)$pdo->query("SELECT COUNT(DISTINCT student_id) FROM student_aid")->fetchColumn();
$stat_pending_cnt   = (int)$pdo->query("SELECT COUNT(*) FROM student_aid WHERE distribution_status IN ('sk_nominasi', 'sk_pemberian', 'rekening_aktif')")->fetchColumn();

// Dropdown Siswa & Kelas
$active_students = $pdo->query("
    SELECT u.id, u.name, u.nisn, c.name as class_name 
    FROM users u 
    LEFT JOIN classes c ON u.class_id = c.id 
    WHERE u.role = 'siswa' 
    ORDER BY c.name ASC, u.name ASC
")->fetchAll();

$classes = $pdo->query("SELECT id, name, grade_level FROM classes ORDER BY grade_level ASC, name ASC")->fetchAll();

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
            <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-amber-400 mb-1">
                <span><?= htmlspecialchars(__t('admin.student_aid.breadcrumb_section', 'Administrasi Kesiswaan & Tata Usaha')) ?></span>
                <span>•</span>
                <span><?= htmlspecialchars(__t('admin.student_aid.breadcrumb_program', 'Program Indonesia Pintar (PIP) & Beasiswa')) ?></span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-amber-500/20 text-amber-400 border border-amber-500/30">
                    <i class="fa-solid fa-hand-holding-dollar text-lg"></i>
                </span>
                <?= htmlspecialchars(__t('admin.student_aid.title', 'Bantuan Kesiswaan & PIP')) ?>
            </h1>
            <p class="text-xs sm:text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('admin.student_aid.subtitle', 'Pencatatan SK Nominasi/Pemberian PIP, aktivasi rekening SimPel, pemantauan penyaluran beasiswa, dan berita acara penyerahan dana.')) ?>
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <button onclick="document.getElementById('modalAddAid').classList.remove('hidden')" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2.5 text-xs font-bold text-slate-950 shadow-lg shadow-amber-500/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('admin.student_aid.add_recipient', 'Tambah Penerima Bantuan')) ?>
            </button>
            <a href="student_master_book.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5">
                <i class="fa-solid fa-book-bookmark text-violet-400"></i> <?= htmlspecialchars(__t('admin.student_aid.master_book', 'Buku Induk')) ?>
            </a>
        </div>
    </div>

    <!-- KPI Stats Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/5 p-4">
            <span class="text-[10px] uppercase font-bold text-amber-300"><?= htmlspecialchars(__t('admin.student_aid.kpi_total', 'Total Dana Tersalurkan')) ?></span>
            <div class="text-2xl font-black text-white mt-1 font-mono">Rp <?= number_format($stat_total_nominal, 0, ',', '.') ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.student_aid.kpi_total_sub', 'Status cair & diterima siswa')) ?></span>
        </div>

        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-4">
            <span class="text-[10px] uppercase font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.student_aid.kpi_recipients', 'Total Siswa Penerima')) ?></span>
            <div class="text-2xl font-black text-white mt-1"><?= number_format($stat_recipient_cnt) ?> <?= htmlspecialchars(__t('admin.student_aid.kpi_recipients_unit', 'Peserta Didik')) ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.student_aid.kpi_recipients_sub', 'Penerima manfaat bantuan')) ?></span>
        </div>

        <div class="rounded-2xl border border-blue-500/30 bg-blue-500/5 p-4">
            <span class="text-[10px] uppercase font-bold text-blue-300"><?= htmlspecialchars(__t('admin.student_aid.kpi_pending', 'Tahap Nominasi / Belum Cair')) ?></span>
            <div class="text-2xl font-black text-white mt-1"><?= number_format($stat_pending_cnt) ?> <?= htmlspecialchars(__t('admin.student_aid.kpi_pending_unit', 'Pengajuan')) ?></div>
            <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.student_aid.kpi_pending_sub', 'Butuh aktivasi rekening / pencairan')) ?></span>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_aid.filter_program', 'Jenis Program')) ?></label>
                    <select name="type" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-amber-500">
                        <option value=""><?= htmlspecialchars(__t('admin.student_aid.all_programs', 'Semua Program Bantuan')) ?></option>
                        <option value="PIP_Kemendikbud" <?= $filter_type === 'PIP_Kemendikbud' ? 'selected' : '' ?>>PIP Kemendikbud</option>
                        <option value="KIP_Sekolah" <?= $filter_type === 'KIP_Sekolah' ? 'selected' : '' ?>>KIP Sekolah</option>
                        <option value="Beasiswa_Prestasi" <?= $filter_type === 'Beasiswa_Prestasi' ? 'selected' : '' ?>>Beasiswa Prestasi</option>
                        <option value="Beasiswa_Tahfidz" <?= $filter_type === 'Beasiswa_Tahfidz' ? 'selected' : '' ?>>Beasiswa Tahfidz</option>
                        <option value="Bantuan_Afirmasi" <?= $filter_type === 'Bantuan_Afirmasi' ? 'selected' : '' ?>>Bantuan Afirmasi Komite</option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_aid.filter_status', 'Status Penyaluran')) ?></label>
                    <select name="status" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-amber-500">
                        <option value=""><?= htmlspecialchars(__t('admin.student_aid.all_statuses', 'Semua Status')) ?></option>
                        <option value="sk_nominasi" <?= $filter_status === 'sk_nominasi' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_aid.status_nomination', 'SK Nominasi (Belum Aktivasi)')) ?></option>
                        <option value="rekening_aktif" <?= $filter_status === 'rekening_aktif' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_aid.status_account_active', 'Rekening Aktif')) ?></option>
                        <option value="cair" <?= $filter_status === 'cair' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_aid.status_disbursed', 'Dana Cair di Bank')) ?></option>
                        <option value="diterima_siswa" <?= $filter_status === 'diterima_siswa' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_aid.status_received', 'Telah Diterima Siswa')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] uppercase font-bold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.student_aid.filter_class', 'Kelas')) ?></label>
                    <select name="class_id" onchange="this.form.submit()" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white outline-none focus:border-amber-500">
                        <option value="0"><?= htmlspecialchars(__t('admin.student_aid.all_classes', 'Semua Kelas')) ?></option>
                        <?php foreach ($classes as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $filter_class === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.student_aid.class_prefix', 'Kelas')) ?> <?= htmlspecialchars($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="self-end">
                    <?php if ($filter_type !== '' || $filter_status !== '' || $filter_class > 0 || $search !== ''): ?>
                        <a href="student_aid.php" class="rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs text-slate-400 hover:text-white"><?= htmlspecialchars(__t('admin.student_aid.reset', 'Reset')) ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-xs text-slate-400 self-end">
                <?= htmlspecialchars(__t('admin.student_aid.showing', 'Menampilkan')) ?> <strong class="text-white"><?= count($aids) ?></strong> <?= htmlspecialchars(__t('admin.student_aid.distribution_data', 'data penyaluran bantuan')) ?>
            </div>
        </form>
    </div>

    <!-- Table Penerima Bantuan -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-slate-950 text-slate-400 uppercase tracking-wider font-semibold border-b border-white/10">
                    <tr>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_aid.th_program', 'Program & Tahap')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_aid.th_student', 'Nama Siswa & NISN')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_aid.th_class', 'Kelas')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_aid.th_nominal', 'Nominal (Rp)')) ?></th>
                        <th class="py-3 px-4"><?= htmlspecialchars(__t('admin.student_aid.th_account', 'Rekening / VA SimPel')) ?></th>
                        <th class="py-3 px-4 text-center"><?= htmlspecialchars(__t('admin.student_aid.th_status', 'Status Penyaluran')) ?></th>
                        <th class="py-3 px-4 text-right"><?= htmlspecialchars(__t('admin.student_aid.th_action', 'Aksi Tata Usaha')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($aids)): ?>
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-wallet text-3xl mb-2 block"></i>
                                <?= htmlspecialchars(__t('admin.student_aid.empty', 'Belum ada data penyaluran bantuan kesiswaan pada filter ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($aids as $a): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-amber-300"><?= str_replace('_', ' ', $a['aid_type']) ?></div>
                                    <div class="text-[11px] text-slate-400"><?= htmlspecialchars($a['stage_batch']) ?> (<?= htmlspecialchars($a['academic_year']) ?>)</div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($a['student_name']) ?></div>
                                    <div class="text-[11px] text-slate-400 font-mono">NISN: <?= htmlspecialchars($a['nisn'] ?: '-') ?></div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-bold bg-blue-500/10 text-blue-300 border border-blue-500/20">
                                        <?= htmlspecialchars($a['class_name'] ?? __t('admin.student_aid.general', 'Umum')) ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-4 font-mono font-bold text-emerald-400">
                                    Rp <?= number_format($a['nominal'], 0, ',', '.') ?>
                                </td>
                                <td class="py-3.5 px-4 text-[11px]">
                                    <div class="font-semibold text-slate-200"><?= htmlspecialchars($a['bank_name']) ?></div>
                                    <div class="font-mono text-slate-400"><?= htmlspecialchars($a['virtual_account'] ?: ($a['account_number'] ?: __t('admin.student_aid.not_activated', 'Belum Aktivasi'))) ?></div>
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    <?php if ($a['distribution_status'] === 'diterima_siswa'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 px-2.5 py-0.5 text-[10px] font-bold text-emerald-300">
                                            <i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('admin.student_aid.badge_received', 'Diterima Siswa')) ?>
                                        </span>
                                    <?php elseif ($a['distribution_status'] === 'cair'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-blue-500/15 border border-blue-500/30 px-2.5 py-0.5 text-[10px] font-bold text-blue-300">
                                            <i class="fa-solid fa-money-bill-transfer"></i> <?= htmlspecialchars(__t('admin.student_aid.badge_disbursed', 'Dana Cair')) ?>
                                        </span>
                                    <?php elseif ($a['distribution_status'] === 'rekening_aktif'): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-teal-500/15 border border-teal-500/30 px-2.5 py-0.5 text-[10px] font-bold text-teal-300">
                                            <i class="fa-solid fa-credit-card"></i> <?= htmlspecialchars(__t('admin.student_aid.badge_account_active', 'Rekening Aktif')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 rounded-full bg-amber-500/15 border border-amber-500/30 px-2.5 py-0.5 text-[10px] font-bold text-amber-300">
                                            <i class="fa-solid fa-clock"></i> <?= htmlspecialchars(__t('admin.student_aid.badge_nomination', 'SK Nominasi')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-4 text-right">
                                    <button onclick="openUpdateStatusModal(<?= $a['id'] ?>, '<?= htmlspecialchars(addslashes($a['student_name'])) ?>', '<?= $a['distribution_status'] ?>')" class="rounded-lg bg-amber-500/10 hover:bg-amber-500/20 border border-amber-500/30 px-2.5 py-1 text-[11px] font-bold text-amber-300 transition cursor-pointer">
                                        <i class="fa-solid fa-sliders"></i> <?= htmlspecialchars(__t('admin.student_aid.update_status', 'Update Status')) ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Tambah Bantuan -->
<div id="modalAddAid" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-white/10">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-hand-holding-dollar text-amber-400"></i> <?= htmlspecialchars(__t('admin.student_aid.add_modal_title', 'Tambah Penerima Bantuan Sosial / PIP')) ?>
            </h3>
            <button onclick="document.getElementById('modalAddAid').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_aid">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.select_student', 'Pilih Peserta Didik *')) ?></label>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                    <option value=""><?= htmlspecialchars(__t('admin.student_aid.choose_student', '-- Pilih Siswa Penerima --')) ?></option>
                    <?php foreach ($active_students as $st): ?>
                        <option value="<?= $st['id'] ?>">
                            <?= htmlspecialchars($st['name']) ?> (<?= htmlspecialchars($st['class_name'] ?? __t('admin.student_aid.general', 'Umum')) ?>) - NISN: <?= htmlspecialchars($st['nisn'] ?: '-') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.aid_type', 'Jenis Bantuan')) ?></label>
                    <select name="aid_type" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                        <option value="PIP_Kemendikbud">PIP Kemendikbud</option>
                        <option value="KIP_Sekolah">KIP Sekolah</option>
                        <option value="Beasiswa_Prestasi">Beasiswa Prestasi</option>
                        <option value="Beasiswa_Tahfidz">Beasiswa Tahfidz</option>
                        <option value="Bantuan_Afirmasi">Bantuan Afirmasi Komite</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.stage_batch', 'Tahap / Gelombang')) ?></label>
                    <input type="text" name="stage_batch" value="Tahap I / SK Nominasi" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.nominal', 'Nominal Bantuan (Rp) *')) ?></label>
                    <input type="number" name="nominal" required value="1000000" step="50000" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.bank', 'Bank Penyalur')) ?></label>
                    <input type="text" name="bank_name" value="Bank BRI (SimPel)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.account_number', 'Nomor Rekening / Virtual Account')) ?></label>
                    <input type="text" name="virtual_account" placeholder="<?= htmlspecialchars(__t('admin.student_aid.account_placeholder', 'Nomor rekening SimPel...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500 font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.filter_status', 'Status Penyaluran')) ?></label>
                    <select name="distribution_status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                        <option value="sk_nominasi"><?= htmlspecialchars(__t('admin.student_aid.status_nomination', 'SK Nominasi (Belum Aktivasi)')) ?></option>
                        <option value="rekening_aktif"><?= htmlspecialchars(__t('admin.student_aid.status_account_active', 'Rekening Aktif')) ?></option>
                        <option value="cair"><?= htmlspecialchars(__t('admin.student_aid.status_disbursed', 'Dana Cair di Bank')) ?></option>
                        <option value="diterima_siswa"><?= htmlspecialchars(__t('admin.student_aid.status_received', 'Telah Diterima Siswa')) ?></option>
                    </select>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalAddAid').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_aid.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-amber-600 px-5 py-2 text-xs font-bold text-slate-950 shadow-lg shadow-amber-500/20 hover:bg-amber-500 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_aid.save_recipient', 'Simpan Penerima Bantuan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Update Status Penyaluran -->
<div id="modalUpdateStatus" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <h3 class="text-base font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-sliders text-amber-400"></i> <?= htmlspecialchars(__t('admin.student_aid.update_modal_title', 'Update Status Penyaluran Dana')) ?>
        </h3>
        <p class="text-xs text-slate-300">
            <?= htmlspecialchars(__t('admin.student_aid.student_label', 'Siswa:')) ?> <strong id="stat_student_name" class="text-white"></strong>
        </p>

        <form method="POST" class="space-y-3.5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_aid_status">
            <input type="hidden" name="aid_id" id="stat_aid_id">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.new_status', 'Status Baru Penyaluran')) ?></label>
                <select name="new_status" id="stat_new_status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
                    <option value="sk_nominasi"><?= htmlspecialchars(__t('admin.student_aid.new_status_nomination', 'SK Nominasi (Perlu Aktivasi)')) ?></option>
                    <option value="rekening_aktif"><?= htmlspecialchars(__t('admin.student_aid.new_status_account', 'Rekening Telah Diaktivasi')) ?></option>
                    <option value="cair"><?= htmlspecialchars(__t('admin.student_aid.new_status_disbursed', 'Dana Telah Masuk / Cair di Bank')) ?></option>
                    <option value="diterima_siswa"><?= htmlspecialchars(__t('admin.student_aid.new_status_received', 'Dana Telah Diserahkan / Diterima Siswa')) ?></option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.student_aid.transaction_date', 'Tanggal Transaksi / Penyerahan')) ?></label>
                <input type="date" name="distribution_date" value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:outline-none focus:border-amber-500">
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalUpdateStatus').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_aid.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-amber-600 px-5 py-2 text-xs font-bold text-slate-950 shadow-lg shadow-amber-500/20 hover:bg-amber-500 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.student_aid.save_changes', 'Simpan Perubahan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openUpdateStatusModal(id, name, status) {
    document.getElementById('stat_aid_id').value = id;
    document.getElementById('stat_student_name').innerText = name;
    document.getElementById('stat_new_status').value = status;
    document.getElementById('modalUpdateStatus').classList.remove('hidden');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

