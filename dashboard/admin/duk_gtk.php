<?php
/**
 * Daftar Urut Kepangkatan (DUK) Guru & Tenaga Kependidikan (GTK)
 * Standar Tata Usaha Urusan Kepegawaian Sekolah - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('hr.manage');

$school_info = getSchoolSettings($pdo);
$page_title  = __t('admin.duk.page_title', 'Daftar Urut Kepangkatan (DUK) GTK');

// Nama bulan Indonesia
$bulan_indo = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
    7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
];

function formatTglIndo(?string $date_str, array $bulan_indo): string {
    if (!$date_str || $date_str === '0000-00-00') return '-';
    $t = strtotime($date_str);
    if (!$t) return '-';
    return date('j', $t) . ' ' . ($bulan_indo[(int)date('n', $t)] ?? '') . ' ' . date('Y', $t);
}

// 1. Auto-create tabel profil kepegawaian GTK jika belum ada
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `gtk_profiles` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL UNIQUE,
        `nip` VARCHAR(35) DEFAULT NULL,
        `nuptk` VARCHAR(35) DEFAULT NULL,
        `rank_group` VARCHAR(30) DEFAULT 'Penata Muda (III/a)',
        `position` VARCHAR(100) DEFAULT 'Guru Mata Pelajaran',
        `tmt_rank` DATE DEFAULT NULL,
        `tmt_position` DATE DEFAULT NULL,
        `education_level` VARCHAR(25) DEFAULT 'S1',
        `major` VARCHAR(100) DEFAULT 'Pendidikan',
        `birth_place` VARCHAR(100) DEFAULT 'Jakarta',
        `birth_date` DATE DEFAULT NULL,
        `employment_status` ENUM('PNS', 'PPPK', 'GTY', 'PTT', 'Honorer') DEFAULT 'GTY',
        `certification_status` ENUM('sudah', 'belum') DEFAULT 'sudah',
        `notes` TEXT DEFAULT NULL,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT `fk_gtk_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// Pastikan kolom KGB, penugasan staf, dan e-dossier tersedia
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `tmt_kgb` DATE DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `staff_department` VARCHAR(100) DEFAULT 'Umum'"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `staff_level` VARCHAR(30) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `file_sk_pangkat` VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `file_sk_kgb` VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `file_ijazah` VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE gtk_profiles ADD COLUMN `file_sertifikat` VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}

$message = "";
$message_type = "";

// 2. Simpan / Perbarui Profil Kepegawaian GTK
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_gtk_profile') {
    if (!validateCsrfToken()) {
        $message = __t('admin.duk.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $target_user_id       = (int)($_POST['user_id'] ?? 0);
        $nip                  = trim($_POST['nip'] ?? '');
        $nuptk                = trim($_POST['nuptk'] ?? '');
        $rank_group           = trim($_POST['rank_group'] ?? 'Penata Muda (III/a)');
        $position             = trim($_POST['position'] ?? 'Guru Mata Pelajaran');
        $tmt_rank             = !empty($_POST['tmt_rank']) ? $_POST['tmt_rank'] : null;
        $tmt_position         = !empty($_POST['tmt_position']) ? $_POST['tmt_position'] : null;
        $tmt_kgb              = !empty($_POST['tmt_kgb']) ? $_POST['tmt_kgb'] : null;
        $staff_department     = trim($_POST['staff_department'] ?? 'Umum');
        // Hanya Administrator yang boleh mengubah tingkatan staf (cegah eskalasi diri).
        $staff_level          = ($_SESSION['user_role'] ?? '') === 'administrator' ? trim($_POST['staff_level'] ?? '') : '';
        if ($staff_level !== '' && !array_key_exists($staff_level, STAFF_LEVELS)) {
            $staff_level = '';
        }
        $education_level      = trim($_POST['education_level'] ?? 'S1');
        $major                = trim($_POST['major'] ?? 'Pendidikan');
        $birth_place          = trim($_POST['birth_place'] ?? 'Jakarta');
        $birth_date           = !empty($_POST['birth_date']) ? $_POST['birth_date'] : null;
        $employment_status    = $_POST['employment_status'] ?? 'GTY';
        $certification_status = $_POST['certification_status'] ?? 'sudah';
        $notes                = trim($_POST['notes'] ?? '');

        if ($target_user_id > 0) {
            // Upload Berkas Dossier jika ada
            $file_sk_pangkat = null;
            $file_sk_kgb = null;
            $file_ijazah = null;
            $file_sertifikat = null;

            if (isset($_FILES['file_sk_pangkat']) && $_FILES['file_sk_pangkat']['error'] === UPLOAD_ERR_OK) {
                $up = saveSecureUpload($_FILES['file_sk_pangkat'], 'gtk_dossier', ['pdf', 'jpg', 'png'], [], 3145728, 'sk_pkt_' . $target_user_id);
                if ($up['success']) $file_sk_pangkat = $up['path'];
            }
            if (isset($_FILES['file_sk_kgb']) && $_FILES['file_sk_kgb']['error'] === UPLOAD_ERR_OK) {
                $up = saveSecureUpload($_FILES['file_sk_kgb'], 'gtk_dossier', ['pdf', 'jpg', 'png'], [], 3145728, 'sk_kgb_' . $target_user_id);
                if ($up['success']) $file_sk_kgb = $up['path'];
            }
            if (isset($_FILES['file_ijazah']) && $_FILES['file_ijazah']['error'] === UPLOAD_ERR_OK) {
                $up = saveSecureUpload($_FILES['file_ijazah'], 'gtk_dossier', ['pdf', 'jpg', 'png'], [], 3145728, 'ijazah_' . $target_user_id);
                if ($up['success']) $file_ijazah = $up['path'];
            }
            if (isset($_FILES['file_sertifikat']) && $_FILES['file_sertifikat']['error'] === UPLOAD_ERR_OK) {
                $up = saveSecureUpload($_FILES['file_sertifikat'], 'gtk_dossier', ['pdf', 'jpg', 'png'], [], 3145728, 'serdik_' . $target_user_id);
                if ($up['success']) $file_sertifikat = $up['path'];
            }

            $stmt_upsert = $pdo->prepare("
                INSERT INTO gtk_profiles 
                (user_id, nip, nuptk, rank_group, position, tmt_rank, tmt_position, tmt_kgb, staff_department, staff_level, education_level, major, birth_place, birth_date, employment_status, certification_status, notes, file_sk_pangkat, file_sk_kgb, file_ijazah, file_sertifikat)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    nip = VALUES(nip),
                    nuptk = VALUES(nuptk),
                    rank_group = VALUES(rank_group),
                    position = VALUES(position),
                    tmt_rank = VALUES(tmt_rank),
                    tmt_position = VALUES(tmt_position),
                    tmt_kgb = VALUES(tmt_kgb),
                    staff_department = VALUES(staff_department),
                    staff_level = COALESCE(VALUES(staff_level), staff_level),
                    education_level = VALUES(education_level),
                    major = VALUES(major),
                    birth_place = VALUES(birth_place),
                    birth_date = VALUES(birth_date),
                    employment_status = VALUES(employment_status),
                    certification_status = VALUES(certification_status),
                    notes = VALUES(notes),
                    file_sk_pangkat = COALESCE(VALUES(file_sk_pangkat), file_sk_pangkat),
                    file_sk_kgb = COALESCE(VALUES(file_sk_kgb), file_sk_kgb),
                    file_ijazah = COALESCE(VALUES(file_ijazah), file_ijazah),
                    file_sertifikat = COALESCE(VALUES(file_sertifikat), file_sertifikat)
            ");
            $stmt_upsert->execute([
                $target_user_id, $nip, $nuptk, $rank_group, $position, $tmt_rank, $tmt_position, $tmt_kgb, $staff_department,
                $staff_level !== '' ? $staff_level : null,
                $education_level, $major, $birth_place, $birth_date, $employment_status, $certification_status, $notes,
                $file_sk_pangkat, $file_sk_kgb, $file_ijazah, $file_sertifikat
            ]);

            // Selaraskan juga NIP ke users.nisn jika diisi
            if ($nip !== '') {
                $pdo->prepare("UPDATE users SET nisn = ? WHERE id = ?")->execute([$nip, $target_user_id]);
            }

            logActivity($pdo, 'UPDATE_GTK_PROFILE', "Memperbarui profil kepegawaian DUK untuk user #$target_user_id ($nip)");
            $message = __t('admin.duk.msg_saved', 'Data kepegawaian, TMT KGB, dan berkas e-dossier berhasil diperbarui!');
            $message_type = "success";
        }
    }
}

// 3. Query Seluruh Guru & Staf beserta Profil DUK
$sql = "
    SELECT u.id, u.name, u.email, u.role, u.gender, u.phone, u.created_at, u.nisn as user_nisn,
           p.nip, p.nuptk, p.rank_group, p.position, p.tmt_rank, p.tmt_position, p.tmt_kgb, p.staff_department, p.staff_level,
           p.education_level, p.major, p.birth_place, p.birth_date, p.employment_status, 
           p.certification_status, p.notes,
           p.file_sk_pangkat, p.file_sk_kgb, p.file_ijazah, p.file_sertifikat
    FROM users u
    LEFT JOIN gtk_profiles p ON u.id = p.user_id
    WHERE u.role IN ('guru', 'staf')
    ORDER BY 
        CASE 
            WHEN p.rank_group LIKE '%IV%' THEN 1
            WHEN p.rank_group LIKE '%III%' THEN 2
            WHEN p.rank_group LIKE '%II%' THEN 3
            ELSE 4
        END ASC,
        p.tmt_rank ASC,
        u.role ASC,
        u.name ASC
";
$stmt = $pdo->query($sql);
$gtk_raw = $stmt->fetchAll();

// Kalkulasi Peringatan KGB & Pangkat (< 90 hari)
$due_threshold = date('Y-m-d', strtotime('+90 days'));
$count_kgb_due = 0;
$count_pangkat_due = 0;
$count_certified = 0;
$count_staf = 0;

$gtk_list = [];
foreach ($gtk_raw as $g) {
    // KGB: setiap 2 tahun dari tmt_kgb atau tmt_rank
    $ref_kgb = !empty($g['tmt_kgb']) ? $g['tmt_kgb'] : (!empty($g['tmt_rank']) ? $g['tmt_rank'] : null);
    $g['next_kgb'] = $ref_kgb ? date('Y-m-d', strtotime($ref_kgb . ' +2 years')) : null;
    $g['is_kgb_due'] = $g['next_kgb'] && ($g['next_kgb'] <= $due_threshold);
    if ($g['is_kgb_due']) $count_kgb_due++;

    // Pangkat: setiap 4 tahun dari tmt_rank
    $g['next_pangkat'] = !empty($g['tmt_rank']) ? date('Y-m-d', strtotime($g['tmt_rank'] . ' +4 years')) : null;
    $g['is_pangkat_due'] = $g['next_pangkat'] && ($g['next_pangkat'] <= $due_threshold);
    if ($g['is_pangkat_due']) $count_pangkat_due++;

    if (($g['certification_status'] ?? '') === 'sudah') $count_certified++;
    if (($g['role'] ?? '') === 'staf') $count_staf++;

    $gtk_list[] = $g;
}

// Filter Tab / Kategori
$filter_view = $_GET['view'] ?? 'all';
if ($filter_view === 'kgb') {
    $gtk_list = array_filter($gtk_list, fn($x) => $x['is_kgb_due']);
} elseif ($filter_view === 'pangkat') {
    $gtk_list = array_filter($gtk_list, fn($x) => $x['is_pangkat_due']);
} elseif ($filter_view === 'staf') {
    $gtk_list = array_filter($gtk_list, fn($x) => $x['role'] === 'staf');
} elseif ($filter_view === 'guru') {
    $gtk_list = array_filter($gtk_list, fn($x) => $x['role'] === 'guru');
}

// Handler Ekspor CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="DUK_GTK_Sekolah_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    fputcsv($out, [__t('admin.duk.csv_title', 'DAFTAR URUT KEPANGKATAN (DUK) GURU & TENAGA KEPENDIDIKAN')]);
    fputcsv($out, [$school_info['school_name']]);
    fputcsv($out, [__t('admin.duk.academic_year', 'Tahun Ajaran'), $school_info['academic_year']]);
    fputcsv($out, []);
    fputcsv($out, [
        __t('admin.duk.csv_no', 'No Urut DUK'), __t('admin.duk.csv_name', 'Nama Pegawai / Pendidik'), __t('admin.duk.csv_nip', 'NIP / ID'), __t('admin.duk.csv_nuptk', 'NUPTK'), __t('admin.duk.csv_rank', 'Pangkat / Golongan'),
        __t('admin.duk.csv_tmt_rank', 'TMT Golongan'), __t('admin.duk.csv_position', 'Jabatan / Tugas Pokok'), __t('admin.duk.csv_tmt_position', 'TMT Jabatan'), __t('admin.duk.csv_education', 'Pendidikan Terakhir'), __t('admin.duk.csv_major', 'Jurusan'),
        __t('admin.duk.csv_employment_status', 'Status Pegawai'), __t('admin.duk.csv_certification', 'Sertifikasi TPG'), __t('admin.duk.csv_phone', 'No Telepon')
    ]);

    $no = 1;
    foreach ($gtk_list as $g) {
        fputcsv($out, [
            $no++,
            sanitizeCsvCell($g['name']),
            sanitizeCsvCell($g['nip'] ?: ($g['user_nisn'] ?: '-')),
            sanitizeCsvCell($g['nuptk'] ?: '-'),
            sanitizeCsvCell($g['rank_group'] ?: 'Penata Muda (III/a)'),
            sanitizeCsvCell($g['tmt_rank'] ?: '-'),
            sanitizeCsvCell($g['position'] ?: ($g['role'] === 'guru' ? 'Guru Mata Pelajaran' : 'Tenaga Administrasi TU')),
            sanitizeCsvCell($g['tmt_position'] ?: '-'),
            sanitizeCsvCell($g['education_level'] ?: 'S1'),
            sanitizeCsvCell($g['major'] ?: 'Pendidikan'),
            sanitizeCsvCell($g['employment_status'] ?: 'GTY'),
            sanitizeCsvCell(strtoupper($g['certification_status'] ?: 'sudah')),
            sanitizeCsvCell($g['phone'] ?: '-')
        ]);
    }
    fclose($out);
    exit;
}

require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2.5">
            <span class="text-amber-400"><i class="fa-solid fa-ranking-star"></i></span> <?= htmlspecialchars(__t('admin.duk.title', 'Daftar Urut Kepangkatan (DUK) GTK')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= htmlspecialchars(__t('admin.duk.subtitle', 'Rekapitulasi pangkat golongan, NIP/NUPTK, TMT dinas, jabatan, dan kelayakan sertifikasi pendidik & tenaga kependidikan.')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <a href="duk_gtk.php?export=csv" 
           class="rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-3.5 py-2.5 text-xs font-semibold text-amber-300 transition flex items-center gap-2">
            <i class="fa-solid fa-file-excel"></i> <?= htmlspecialchars(__t('admin.duk.download_csv', 'Unduh CSV DUK')) ?>
        </a>
        <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2 cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('admin.duk.print_document', 'Cetak Dokumen DUK')) ?>
        </button>
        <a href="users.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-2">
            <i class="fa-solid fa-users"></i> <?= htmlspecialchars(__t('admin.duk.manage_users', 'Kelola Pengguna')) ?>
        </a>
    </div>
</div>

<!-- Alert Notifikasi -->
<?php if ($message !== ''): ?>
    <div class="mb-6 rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
        <span><?= htmlspecialchars($message) ?></span>
        <button onclick="this.parentElement.remove()" class="text-xs font-semibold opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<!-- KPI & Peringatan Kenaikan Gaji Berkala (KGB) & Kenaikan Pangkat -->
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6 no-print">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <span class="text-[10px] uppercase font-bold text-slate-400"><?= htmlspecialchars(__t('admin.duk.kpi_total', 'Total GTK Terdaftar')) ?></span>
        <div class="flex items-baseline gap-2 mt-1">
            <span class="text-2xl font-black text-white"><?= count($gtk_raw) ?></span>
            <span class="text-xs text-slate-400">(<?= htmlspecialchars(__tf('admin.duk.kpi_total_breakdown', ['teachers' => count($gtk_raw) - $count_staf, 'staff' => $count_staf], count($gtk_raw) - $count_staf . ' Guru, ' . $count_staf . ' Staf')) ?>)</span>
        </div>
    </div>
    
    <a href="duk_gtk.php?view=kgb" class="rounded-2xl border <?= $count_kgb_due > 0 ? 'border-amber-500/40 bg-amber-500/10 hover:bg-amber-500/15' : 'border-white/10 bg-slate-900/60' ?> p-4 transition group">
        <div class="flex items-center justify-between">
            <span class="text-[10px] uppercase font-bold text-amber-400"><?= htmlspecialchars(__t('admin.duk.kpi_kgb_due', 'Jatuh Tempo KGB (< 90 Hari)')) ?></span>
            <i class="fa-solid fa-bell text-amber-400 <?= $count_kgb_due > 0 ? 'animate-bounce' : '' ?>"></i>
        </div>
        <div class="text-2xl font-black text-amber-300 mt-1"><?= $count_kgb_due ?> <?= htmlspecialchars(__t('admin.duk.employees_suffix', 'Pegawai')) ?></div>
        <span class="text-[10px] text-slate-400 group-hover:text-amber-300"><?= htmlspecialchars(__t('admin.duk.click_to_filter', 'Klik untuk filter data')) ?></span>
    </a>

    <a href="duk_gtk.php?view=pangkat" class="rounded-2xl border <?= $count_pangkat_due > 0 ? 'border-purple-500/40 bg-purple-500/10 hover:bg-purple-500/15' : 'border-white/10 bg-slate-900/60' ?> p-4 transition group">
        <div class="flex items-center justify-between">
            <span class="text-[10px] uppercase font-bold text-purple-400"><?= htmlspecialchars(__t('admin.duk.kpi_pangkat_due', 'Jatuh Tempo Pangkat (< 90 Hari)')) ?></span>
            <i class="fa-solid fa-award text-purple-400"></i>
        </div>
        <div class="text-2xl font-black text-purple-300 mt-1"><?= $count_pangkat_due ?> <?= htmlspecialchars(__t('admin.duk.employees_suffix', 'Pegawai')) ?></div>
        <span class="text-[10px] text-slate-400 group-hover:text-purple-300"><?= htmlspecialchars(__t('admin.duk.click_to_filter', 'Klik untuk filter data')) ?></span>
    </a>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <span class="text-[10px] uppercase font-bold text-emerald-400"><?= htmlspecialchars(__t('admin.duk.kpi_certified', 'Sertifikasi Pendidik (TPG)')) ?></span>
        <div class="text-2xl font-black text-emerald-300 mt-1"><?= $count_certified ?> <?= htmlspecialchars(__t('admin.duk.teachers_suffix', 'Guru')) ?></div>
        <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.duk.kpi_certified_hint', 'Tersertifikasi resmi')) ?></span>
    </div>
</div>

<!-- Tab Filter View -->
<div class="flex items-center gap-2 mb-4 p-1.5 rounded-2xl bg-slate-900/80 border border-white/10 w-fit no-print">
    <a href="duk_gtk.php?view=all" class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition <?= $filter_view === 'all' ? 'bg-amber-600 text-white' : 'text-slate-400 hover:text-white' ?>"><?= htmlspecialchars(__tf('admin.duk.tab_all', ['count' => count($gtk_raw)], 'Semua (' . count($gtk_raw) . ')')) ?></a>
    <a href="duk_gtk.php?view=kgb" class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition flex items-center gap-1.5 <?= $filter_view === 'kgb' ? 'bg-amber-500 text-slate-950 font-black' : 'text-amber-400 hover:text-white' ?>">
        <span><?= htmlspecialchars(__t('admin.duk.tab_kgb', 'Usulan KGB')) ?></span>
        <span class="px-1.5 py-0.2 rounded-full text-[9px] font-black <?= $filter_view === 'kgb' ? 'bg-slate-950 text-amber-300' : 'bg-amber-500/20 text-amber-300' ?>"><?= $count_kgb_due ?></span>
    </a>
    <a href="duk_gtk.php?view=pangkat" class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition flex items-center gap-1.5 <?= $filter_view === 'pangkat' ? 'bg-purple-600 text-white font-black' : 'text-purple-400 hover:text-white' ?>">
        <span><?= htmlspecialchars(__t('admin.duk.tab_pangkat', 'Usulan Pangkat')) ?></span>
        <span class="px-1.5 py-0.2 rounded-full text-[9px] font-black <?= $filter_view === 'pangkat' ? 'bg-purple-950 text-purple-200' : 'bg-purple-500/20 text-purple-300' ?>"><?= $count_pangkat_due ?></span>
    </a>
    <a href="duk_gtk.php?view=staf" class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition <?= $filter_view === 'staf' ? 'bg-blue-600 text-white' : 'text-slate-400 hover:text-white' ?>"><?= htmlspecialchars(__tf('admin.duk.tab_staff', ['count' => $count_staf], 'Staf TU (' . $count_staf . ')')) ?></a>
    <a href="duk_gtk.php?view=guru" class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition <?= $filter_view === 'guru' ? 'bg-indigo-600 text-white' : 'text-slate-400 hover:text-white' ?>"><?= htmlspecialchars(__t('admin.duk.tab_teachers', 'Guru Saja')) ?></a>
</div>

<!-- KOP KHUSUS CETAK RESMI DUK (PRINT ONLY) -->
<div class="hidden print:block pb-3 mb-4 border-b-4 border-slate-900 font-serif" style="border-bottom-style: double;">
    <div class="text-center font-sans">
        <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('admin.duk.print_region', 'PEMERINTAH DAERAH PROVINSI / KABUPATEN')) ?></h3>
        <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('admin.duk.print_office', 'DINAS PENDIDIKAN DAN KEBUDAYAAN')) ?></h4>
        <h1 class="text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
            <?= htmlspecialchars($school_info['school_name']) ?>
        </h1>
        <p class="text-xs text-slate-600">
            <?= htmlspecialchars($school_info['school_address']) ?> | <?= htmlspecialchars(__t('admin.duk.print_phone', 'Telp')) ?>: <?= htmlspecialchars($school_info['school_phone']) ?>
        </p>
        <div class="mt-2 pt-1 border-t border-slate-300">
            <h2 class="text-sm font-black uppercase text-slate-900"><?= htmlspecialchars(__t('admin.duk.print_title', 'DAFTAR URUT KEPANGKATAN (DUK) PENDIDIK & TENAGA KEPENDIDIKAN')) ?></h2>
            <p class="text-xs text-slate-600 font-mono"><?= htmlspecialchars(__t('admin.duk.print_academic_year', 'Keadaan Tahun Ajaran')) ?>: <?= htmlspecialchars($school_info['academic_year']) ?> | <?= htmlspecialchars(__t('admin.duk.print_date', 'Tanggal Cetak')) ?>: <?= date('d F Y') ?></p>
        </div>
    </div>
</div>

<!-- TABEL UTAMA DUK GTK -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur print:border-none print:shadow-none print:bg-white print:text-black">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs text-slate-300 print:text-slate-900 print:text-[10px] border-collapse">
            <thead class="border-b border-white/10 bg-white/5 uppercase tracking-wider text-slate-400 print:bg-slate-100 print:text-slate-900 print:border-slate-800">
                <tr>
                    <th class="p-3 text-center border-r border-white/10 print:border-slate-400 w-10"><?= htmlspecialchars(__t('admin.duk.col_no', 'No')) ?></th>
                    <th class="p-3 border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_name', 'Nama Lengkap & Gelar')) ?></th>
                    <th class="p-3 border-r border-white/10 print:border-slate-400 font-mono"><?= htmlspecialchars(__t('admin.duk.col_nip', 'NIP / NUPTK')) ?></th>
                    <th class="p-3 border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_rank', 'Pangkat & Golongan')) ?></th>
                    <th class="p-3 text-center border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_tmt_rank', 'TMT Gol')) ?></th>
                    <th class="p-3 border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_position', 'Jabatan & Tugas')) ?></th>
                    <th class="p-3 text-center border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_education', 'Pendidikan')) ?></th>
                    <th class="p-3 text-center border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_status', 'Status')) ?></th>
                    <th class="p-3 text-center border-r border-white/10 print:border-slate-400"><?= htmlspecialchars(__t('admin.duk.col_certification', 'Sertifikasi')) ?></th>
                    <th class="p-3 text-right no-print"><?= htmlspecialchars(__t('admin.duk.col_actions', 'Aksi Tata Usaha')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 print:divide-slate-300 font-sans">
                <?php if (empty($gtk_list)): ?>
                    <tr>
                        <td colspan="10" class="p-8 text-center text-slate-400 italic">
                            <?= htmlspecialchars(__t('admin.duk.empty', 'Belum ada data pendidik atau tenaga kependidikan terdaftar.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php $no = 1; foreach ($gtk_list as $g): ?>
                        <tr class="hover:bg-white/5 transition print:hover:bg-transparent">
                            <td class="p-3 text-center font-mono font-bold border-r border-white/5 print:border-slate-300 text-slate-400 print:text-slate-700"><?= $no++ ?></td>
                            <td class="p-3 border-r border-white/5 print:border-slate-300">
                                <span class="font-bold text-white print:text-slate-900 block"><?= htmlspecialchars($g['name']) ?></span>
                                <span class="text-[10px] text-slate-400 print:text-slate-600 block"><?= htmlspecialchars($g['email']) ?></span>
                            </td>
                            <td class="p-3 font-mono border-r border-white/5 print:border-slate-300 text-slate-300 print:text-slate-900">
                                <span class="block">NIP: <strong><?= htmlspecialchars($g['nip'] ?: ($g['user_nisn'] ?: '-')) ?></strong></span>
                                <span class="text-[10px] text-slate-500 block">NUPTK: <?= htmlspecialchars($g['nuptk'] ?: '-') ?></span>
                            </td>
                            <td class="p-3 border-r border-white/5 print:border-slate-300">
                                <span class="font-semibold text-amber-300 print:text-slate-900 block"><?= htmlspecialchars($g['rank_group'] ?: 'Penata Muda (III/a)') ?></span>
                                <span class="text-[10px] text-slate-400 block">
                                    <?= $g['role'] === 'guru' ? htmlspecialchars(__t('admin.duk.role_teacher', 'Tenaga Pendidik')) : (htmlspecialchars(__t('admin.duk.role_staff', 'Staf TU')) . ' • ' . htmlspecialchars($g['staff_department'] ?: 'Umum') . ($g['staff_level'] ? ' • ' . htmlspecialchars(getStaffLevelLabel($g['staff_level'])) : '')) ?>
                                </span>
                                <?php if ($g['is_pangkat_due']): ?>
                                    <span class="inline-flex items-center gap-1 mt-1 px-1.5 py-0.2 rounded bg-purple-500/20 text-purple-300 text-[9px] font-bold border border-purple-500/30 no-print animate-pulse">
                                        <i class="fa-solid fa-award text-[8px]"></i> <?= htmlspecialchars(__t('admin.duk.badge_pangkat', 'Usulan Pangkat')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="p-3 text-center font-mono border-r border-white/5 print:border-slate-300 text-slate-300 print:text-slate-900">
                                <span class="block"><?= $g['tmt_rank'] ? date('d/m/Y', strtotime($g['tmt_rank'])) : '-' ?></span>
                                <?php if ($g['tmt_kgb']): ?>
                                    <span class="text-[9px] text-slate-400 block mt-0.5" title="<?= htmlspecialchars(__t('admin.duk.tmt_kgb_hint', 'TMT Gaji Berkala Terakhir'), ENT_QUOTES, 'UTF-8') ?>">KGB: <?= date('d/m/y', strtotime($g['tmt_kgb'])) ?></span>
                                <?php endif; ?>
                                <?php if ($g['is_kgb_due']): ?>
                                    <span class="inline-flex items-center gap-1 mt-1 px-1.5 py-0.2 rounded bg-amber-500/20 text-amber-300 text-[9px] font-bold border border-amber-500/30 no-print animate-pulse">
                                        <i class="fa-solid fa-bell text-[8px]"></i> <?= htmlspecialchars(__t('admin.duk.badge_kgb', 'Waktunya KGB')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="p-3 border-r border-white/5 print:border-slate-300 font-medium text-slate-200 print:text-slate-900">
                                <div><?= htmlspecialchars($g['position'] ?: ($g['role'] === 'guru' ? 'Guru Mata Pelajaran' : 'Tenaga Administrasi')) ?></div>
                                <?php 
                                    $has_dossier = !empty($g['file_sk_pangkat']) || !empty($g['file_sk_kgb']) || !empty($g['file_ijazah']) || !empty($g['file_sertifikat']);
                                ?>
                                <?php if ($has_dossier): ?>
                                    <div class="flex items-center gap-1.5 mt-1 no-print">
                                        <?php if (!empty($g['file_sk_pangkat'])): ?><a href="../../<?= htmlspecialchars($g['file_sk_pangkat']) ?>" target="_blank" class="text-[9px] text-purple-400 hover:underline" title="<?= htmlspecialchars(__t('admin.duk.file_sk_pangkat_title', 'SK Pangkat'), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-file-pdf"></i> SK-Pkt</a><?php endif; ?>
                                        <?php if (!empty($g['file_sk_kgb'])): ?><a href="../../<?= htmlspecialchars($g['file_sk_kgb']) ?>" target="_blank" class="text-[9px] text-amber-400 hover:underline" title="<?= htmlspecialchars(__t('admin.duk.file_sk_kgb_title', 'SK KGB'), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-file-pdf"></i> SK-KGB</a><?php endif; ?>
                                        <?php if (!empty($g['file_ijazah'])): ?><a href="../../<?= htmlspecialchars($g['file_ijazah']) ?>" target="_blank" class="text-[9px] text-blue-400 hover:underline" title="<?= htmlspecialchars(__t('admin.duk.file_ijazah_title', 'Ijazah'), ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-file-pdf"></i> <?= htmlspecialchars(__t('admin.duk.file_ijazah', 'Ijazah')) ?></a><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="p-3 text-center border-r border-white/5 print:border-slate-300">
                                <span class="font-bold block"><?= htmlspecialchars($g['education_level'] ?: 'S1') ?></span>
                                <span class="text-[10px] text-slate-500 block truncate max-w-[120px]"><?= htmlspecialchars($g['major'] ?: 'Pendidikan') ?></span>
                            </td>
                            <td class="p-3 text-center border-r border-white/5 print:border-slate-300">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= in_array($g['employment_status'] ?? 'GTY', ['PNS', 'PPPK']) ? 'bg-emerald-500/20 text-emerald-300 border border-emerald-500/30' : 'bg-slate-800 text-slate-300' ?> print:border-none print:p-0">
                                    <?= htmlspecialchars($g['employment_status'] ?: 'GTY') ?>
                                </span>
                            </td>
                            <td class="p-3 text-center border-r border-white/5 print:border-slate-300">
                                <?php if (($g['certification_status'] ?? 'sudah') === 'sudah'): ?>
                                    <span class="text-emerald-400 font-bold print:text-emerald-900"><i class="fa-solid fa-certificate text-xs mr-1 no-print"></i> TPG</span>
                                <?php else: ?>
                                    <span class="text-slate-500"><?= htmlspecialchars(__t('admin.duk.not_certified', 'Belum')) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="p-3 text-right no-print">
                                <div class="flex items-center justify-end gap-1.5">
                                    <button onclick="openEditGtkModal(<?= htmlspecialchars(json_encode($g), ENT_QUOTES, 'UTF-8') ?>)" 
                                            class="rounded-lg border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-2.5 py-1.5 text-xs font-semibold text-amber-300 transition cursor-pointer flex items-center gap-1" title="<?= htmlspecialchars(__t('admin.duk.edit_profile_title', 'Edit Profil Kepegawaian & DUK'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('admin.duk.edit_duk', 'Edit DUK')) ?>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL: EDIT PROFIL KEPEGAWAIAN DUK GTK -->
<div id="modalEditGtk" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-amber-400"><i class="fa-solid fa-user-tie"></i></span> <?= htmlspecialchars(__t('admin.duk.modal_title', 'Kelola Data Kepegawaian & Pangkat DUK')) ?>
            </h3>
            <button onclick="document.getElementById('modalEditGtk').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_gtk_profile">
            <input type="hidden" name="user_id" id="gtk_user_id">

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_name', 'Nama Pegawai')) ?></label>
                <input type="text" id="gtk_user_name" disabled class="w-full rounded-xl border border-white/10 bg-slate-950/50 px-4 py-2 text-sm text-slate-400 cursor-not-allowed">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_nip', 'NIP (Nomor Induk Pegawai)')) ?></label>
                    <input type="text" name="nip" id="gtk_nip" placeholder="<?= htmlspecialchars(__t('admin.duk.form_nip_placeholder', 'Contoh: 19780512 200501 1 003'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1">NUPTK</label>
                    <input type="text" name="nuptk" id="gtk_nuptk" placeholder="<?= htmlspecialchars(__t('admin.duk.form_nuptk_placeholder', '16 Digit NUPTK'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_rank_group', 'Pangkat & Golongan Ruang')) ?></label>
                    <select name="rank_group" id="gtk_rank_group" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value="Pembina Utama (IV/e)"><?= htmlspecialchars(__t('admin.duk.rank_utama', 'Pembina Utama (IV/e)')) ?></option>
                        <option value="Pembina Utama Madya (IV/d)"><?= htmlspecialchars(__t('admin.duk.rank_utama_madya', 'Pembina Utama Madya (IV/d)')) ?></option>
                        <option value="Pembina Utama Muda (IV/c)"><?= htmlspecialchars(__t('admin.duk.rank_utama_muda', 'Pembina Utama Muda (IV/c)')) ?></option>
                        <option value="Pembina Tk.I (IV/b)"><?= htmlspecialchars(__t('admin.duk.rank_pembina_tk1', 'Pembina Tk.I (IV/b)')) ?></option>
                        <option value="Pembina (IV/a)"><?= htmlspecialchars(__t('admin.duk.rank_pembina', 'Pembina (IV/a)')) ?></option>
                        <option value="Penata Tk.I (III/d)"><?= htmlspecialchars(__t('admin.duk.rank_penata_tk1', 'Penata Tk.I (III/d)')) ?></option>
                        <option value="Penata (III/c)"><?= htmlspecialchars(__t('admin.duk.rank_penata', 'Penata (III/c)')) ?></option>
                        <option value="Penata Muda Tk.I (III/b)"><?= htmlspecialchars(__t('admin.duk.rank_penata_muda_tk1', 'Penata Muda Tk.I (III/b)')) ?></option>
                        <option value="Penata Muda (III/a)"><?= htmlspecialchars(__t('admin.duk.rank_penata_muda', 'Penata Muda (III/a)')) ?></option>
                        <option value="Pengatur Tk.I (II/d)"><?= htmlspecialchars(__t('admin.duk.rank_pengatur_tk1', 'Pengatur Tk.I (II/d)')) ?></option>
                        <option value="Pengatur (II/c)"><?= htmlspecialchars(__t('admin.duk.rank_pengatur', 'Pengatur (II/c)')) ?></option>
                        <option value="Pengatur Muda Tk.I (II/b)"><?= htmlspecialchars(__t('admin.duk.rank_pengatur_muda_tk1', 'Pengatur Muda Tk.I (II/b)')) ?></option>
                        <option value="Pengatur Muda (II/a)"><?= htmlspecialchars(__t('admin.duk.rank_pengatur_muda', 'Pengatur Muda (II/a)')) ?></option>
                        <option value="Non-Golongan / Honor"><?= htmlspecialchars(__t('admin.duk.rank_non_golongan', 'Non-Golongan / Honor')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_tmt_rank', 'TMT Golongan (Pangkat)')) ?></label>
                    <input type="date" name="tmt_rank" id="gtk_tmt_rank" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_tmt_kgb', 'TMT Gaji Berkala (KGB) Terakhir')) ?></label>
                    <input type="date" name="tmt_kgb" id="gtk_tmt_kgb" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                    <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.duk.form_tmt_kgb_hint', 'Sistem akan mengingatkan KGB tiap 2 tahun.')) ?></p>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_staff_department', 'Bidang Tugas Staf (Jika Tendik)')) ?></label>
                    <select name="staff_department" id="gtk_staff_department" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value="Umum"><?= htmlspecialchars(__t('admin.duk.dept_general', 'Umum / Semua Bidang')) ?></option>
                        <option value="Administrasi Kesiswaan & PPDB"><?= htmlspecialchars(__t('admin.duk.dept_student_affairs', 'Administrasi Kesiswaan & PPDB')) ?></option>
                        <option value="Kepegawaian & GTK"><?= htmlspecialchars(__t('admin.duk.dept_hr', 'Kepegawaian & GTK')) ?></option>
                        <option value="Persuratan, Kearsipan & PTSP"><?= htmlspecialchars(__t('admin.duk.dept_archive', 'Persuratan, Kearsipan & PTSP')) ?></option>
                        <option value="Keuangan & Bendahara"><?= htmlspecialchars(__t('admin.duk.dept_finance', 'Keuangan & Bendahara')) ?></option>
                        <option value="Sarana & Prasarana"><?= htmlspecialchars(__t('admin.duk.dept_facilities', 'Sarana & Prasarana')) ?></option>
                        <option value="Perpustakaan"><?= htmlspecialchars(__t('admin.duk.dept_library', 'Perpustakaan')) ?></option>
                    </select>
                </div>
            </div>

            <?php if (($_SESSION['user_role'] ?? '') === 'administrator'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_staff_level', 'Tingkatan Staf (Jika Tendik)')) ?></label>
                    <select name="staff_level" id="gtk_staff_level" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value=""><?= htmlspecialchars(__t('staff.level.no_change', 'Tidak diubah (biarkan seperti sekarang)')) ?></option>
                        <?php foreach (STAFF_LEVELS as $lvl_key => $lvl_label): ?>
                            <option value="<?= htmlspecialchars($lvl_key) ?>"><?= htmlspecialchars(getStaffLevelLabel($lvl_key)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="flex items-end">
                    <p class="text-[10px] text-slate-500 leading-relaxed"><?= htmlspecialchars(__t('admin.duk.form_staff_level_hint', 'Tingkatan menentukan modul Tata Usaha yang dapat dibuka staf. Hanya berlaku untuk role Staf.')) ?></p>
                </div>
            </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_position', 'Jabatan / Tugas Pokok')) ?></label>
                    <input type="text" name="position" id="gtk_position" placeholder="<?= htmlspecialchars(__t('admin.duk.form_position_placeholder', 'Contoh: Guru Matematika / Staf Kepegawaian TU'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_employment_status', 'Status Kepegawaian')) ?></label>
                    <select name="employment_status" id="gtk_employment_status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value="PNS"><?= htmlspecialchars(__t('admin.duk.emp_pns', 'PNS (Pegawai Negeri Sipil)')) ?></option>
                        <option value="PPPK"><?= htmlspecialchars(__t('admin.duk.emp_pppk', 'PPPK (P3K)')) ?></option>
                        <option value="GTY"><?= htmlspecialchars(__t('admin.duk.emp_gty', 'GTY (Guru Tetap Yayasan)')) ?></option>
                        <option value="PTT"><?= htmlspecialchars(__t('admin.duk.emp_ptt', 'PTT (Pegawai Tidak Tetap)')) ?></option>
                        <option value="Honorer"><?= htmlspecialchars(__t('admin.duk.emp_honorer', 'Honorer / Guru Pengganti')) ?></option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_education', 'Pendidikan Terakhir')) ?></label>
                    <select name="education_level" id="gtk_education_level" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                        <option value="S3"><?= htmlspecialchars(__t('admin.duk.edu_s3', 'S3 (Doktor)')) ?></option>
                        <option value="S2"><?= htmlspecialchars(__t('admin.duk.edu_s2', 'S2 (Magister)')) ?></option>
                        <option value="S1"><?= htmlspecialchars(__t('admin.duk.edu_s1', 'S1 (Sarjana)')) ?></option>
                        <option value="D4"><?= htmlspecialchars(__t('admin.duk.edu_d4', 'D4 (Diploma IV)')) ?></option>
                        <option value="D3"><?= htmlspecialchars(__t('admin.duk.edu_d3', 'D3 (Diploma III)')) ?></option>
                        <option value="SMA/SMK"><?= htmlspecialchars(__t('admin.duk.edu_sma', 'SMA / SMK / Sederajat')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_major', 'Jurusan / Program Studi')) ?></label>
                    <input type="text" name="major" id="gtk_major" placeholder="<?= htmlspecialchars(__t('admin.duk.form_major_placeholder', 'Contoh: Pendidikan Matematika'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-amber-500">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.duk.form_certification', 'Status Sertifikasi Pendidik (TPG)')) ?></label>
                <select name="certification_status" id="gtk_certification_status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-amber-500">
                    <option value="sudah"><?= htmlspecialchars(__t('admin.duk.cert_yes', 'Sudah Tersertifikasi (Penerima TPG)')) ?></option>
                    <option value="belum"><?= htmlspecialchars(__t('admin.duk.cert_no', 'Belum Tersertifikasi')) ?></option>
                </select>
            </div>

            <!-- E-Dossier / Berkas Digital Pegawai -->
            <div class="rounded-2xl border border-white/10 bg-slate-950/40 p-4 space-y-3">
                <div class="text-xs font-bold text-amber-300 uppercase tracking-wider flex items-center gap-1.5">
                    <i class="fa-solid fa-folder-open"></i> <?= htmlspecialchars(__t('admin.duk.dossier_title', 'E-Dossier Berkas Digital GTK (PDF / Gambar)')) ?>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.duk.upload_sk_pangkat', 'Upload SK Pangkat Terakhir')) ?></label>
                        <input type="file" name="file_sk_pangkat" accept=".pdf,.jpg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-2 file:py-0.5 file:px-2 file:rounded file:border-0 file:bg-slate-800 file:text-xs">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.duk.upload_sk_kgb', 'Upload SK KGB Terakhir')) ?></label>
                        <input type="file" name="file_sk_kgb" accept=".pdf,.jpg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-2 file:py-0.5 file:px-2 file:rounded file:border-0 file:bg-slate-800 file:text-xs">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.duk.upload_ijazah', 'Upload Ijazah Terakhir')) ?></label>
                        <input type="file" name="file_ijazah" accept=".pdf,.jpg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-2 file:py-0.5 file:px-2 file:rounded file:border-0 file:bg-slate-800 file:text-xs">
                    </div>
                    <div>
                        <label class="block text-[11px] text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.duk.upload_certificate', 'Upload Sertifikat Pendidik / Pelatihan')) ?></label>
                        <input type="file" name="file_sertifikat" accept=".pdf,.jpg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-2 file:py-0.5 file:px-2 file:rounded file:border-0 file:bg-slate-800 file:text-xs">
                    </div>
                </div>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalEditGtk').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('admin.duk.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-amber-500/25 cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('admin.duk.save', 'Simpan Data DUK')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- PENGESAHAN KEPALA SEKOLAH (PRINT ONLY) -->
<div class="hidden print:grid grid-cols-2 gap-8 pt-6 mt-8 border-t border-slate-400 text-xs text-slate-900">
    <div>
        <p><?= htmlspecialchars(__t('admin.duk.sign_officer', 'Petugas Pengelola Kepegawaian,')) ?></p>
        <p class="font-bold mt-1"><?= htmlspecialchars(__t('admin.duk.sign_officer_role', 'Staf Tata Usaha Urusan Kepegawaian')) ?></p>
        <div class="h-16"></div>
        <p class="font-bold underline"><?= htmlspecialchars($_SESSION['user_name'] ?? __t('admin.duk.sign_officer_fallback', 'Staf Tata Usaha')) ?></p>
        <p class="text-[10px] font-mono">NIP / ID: <?= htmlspecialchars($_SESSION['user_nisn'] ?? 'TU-KEPEGAWAIAN') ?></p>
    </div>
    <div class="text-right">
        <p>Jakarta, <?= date('d F Y') ?></p>
        <p class="font-bold mt-1"><?= htmlspecialchars(__t('admin.duk.sign_headmaster', 'Mengetahui, Kepala Sekolah')) ?></p>
        <div class="h-16"></div>
        <p class="font-bold underline"><?= htmlspecialchars($school_info['headmaster_name'] ?? __t('admin.duk.sign_headmaster_fallback', 'Kepala Sekolah')) ?></p>
        <p class="text-[10px] font-mono">NIP: <?= htmlspecialchars($school_info['headmaster_nip'] ?? '-') ?></p>
    </div>
</div>

<script>
function openEditGtkModal(data) {
    document.getElementById('gtk_user_id').value = data.id;
    document.getElementById('gtk_user_name').value = data.name + ' (' + data.role.toUpperCase() + ')';
    document.getElementById('gtk_nip').value = data.nip || data.user_nisn || '';
    document.getElementById('gtk_nuptk').value = data.nuptk || '';
    document.getElementById('gtk_rank_group').value = data.rank_group || 'Penata Muda (III/a)';
    document.getElementById('gtk_tmt_rank').value = data.tmt_rank || '';
    document.getElementById('gtk_tmt_kgb').value = data.tmt_kgb || '';
    document.getElementById('gtk_staff_department').value = data.staff_department || 'Umum';
    var gtkLevelSelect = document.getElementById('gtk_staff_level');
    if (gtkLevelSelect) gtkLevelSelect.value = data.staff_level || '';
    document.getElementById('gtk_position').value = data.position || (data.role === 'guru' ? 'Guru Mata Pelajaran' : 'Tenaga Administrasi TU');
    document.getElementById('gtk_employment_status').value = data.employment_status || 'GTY';
    document.getElementById('gtk_education_level').value = data.education_level || 'S1';
    document.getElementById('gtk_major').value = data.major || 'Pendidikan';
    document.getElementById('gtk_certification_status').value = data.certification_status || 'sudah';
    document.getElementById('modalEditGtk').classList.remove('hidden');
}
</script>

<style>
@media print {
    body { background: white !important; color: black !important; padding: 0 !important; margin: 0 !important; }
    .no-print { display: none !important; }
    @page { size: A4 landscape; margin: 10mm 12mm 10mm 12mm; }
}
</style>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

