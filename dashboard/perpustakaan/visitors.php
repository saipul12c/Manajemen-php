<?php
/**
 * Buku Tamu & Presensi Pengunjung Perpustakaan Digital
 * Mencatat kunjungan siswa, dewan guru, staf, dan tamu umum baik secara mandiri (Kiosk Scan) maupun manual.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id   = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'];
$page_title = __t('perpus.visitors.page_title', 'Buku Tamu Perpustakaan');
$is_librarian = in_array($user_role, ['administrator', 'staf'], true);

$message = "";
$message_type = "";

// -------------------------------------------------------------
// 1. AJAX SCANNER KIOSK: PRESENSI KUNJUNGAN INSTAN
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'scan_visitor') {
    header('Content-Type: application/json');

    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => __t('perpus.visitors.err_csrf', 'Token keamanan CSRF tidak valid.')]);
        exit;
    }

    $raw_code = trim($_POST['code'] ?? '');
    $purpose  = trim($_POST['purpose'] ?? __t('perpus.visitors.purpose_reading', 'Membaca Buku / Majalah'));

    if (empty($raw_code)) {
        echo json_encode(['success' => false, 'message' => __t('perpus.visitors.err_code_empty', 'Kode identitas tidak boleh kosong.')]);
        exit;
    }

    // Ekstrak kode (bersihkan ID-, STUDENT:, dll)
    $cleaned = $raw_code;
    if (strpos($raw_code, ':') !== false) {
        $parts = explode(':', $raw_code);
        $cleaned = end($parts);
    }
    $cleaned = str_replace(['ID-', 'USER-'], '', $cleaned);

    // Cari di tabel users
    $stmt = $pdo->prepare("
        SELECT u.id, u.name, u.role, u.nisn, u.gender, c.name as class_name
        FROM users u
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE (u.nisn = ? OR u.id = ? OR u.email = ?)
        LIMIT 1
    ");
    $stmt->execute([$cleaned, is_numeric($cleaned) ? (int)$cleaned : 0, $cleaned]);
    $user_data = $stmt->fetch();

    $today = date('Y-m-d');
    $time_now = date('H:i:s');

    if ($user_data) {
        $visitor_name  = $user_data['name'];
        $visitor_role  = in_array($user_data['role'], ['siswa', 'guru', 'staf'], true) ? $user_data['role'] : 'umum';
        $identifier    = $user_data['nisn'] ?: "ID-" . $user_data['id'];
        $class_name    = $user_data['class_name'] ?: ($user_data['role'] === 'guru' ? __t('perpus.visitors.role_teachers', 'Dewan Guru') : __t('perpus.visitors.role_staff', 'Staf'));
        $gender        = $user_data['gender'] ?? 'L';
        $v_uid         = (int)$user_data['id'];
    } else {
        // Jika tidak ditemukan di database, anggap tamu terdaftar dengan nama kode
        $visitor_name  = $raw_code;
        $visitor_role  = 'umum';
        $identifier    = '-';
        $class_name    = __t('perpus.visitors.role_public', 'Umum');
        $gender        = 'L';
        $v_uid         = null;
    }

    // Cek apakah sudah pernah presensi dalam 15 menit terakhir agar tidak dobel scan tidak sengaja
    $stmt_recent = $pdo->prepare("
        SELECT id FROM library_visitors 
        WHERE (user_id = ? OR name = ?) AND visit_date = ? AND TIMESTAMPDIFF(MINUTE, CONCAT(visit_date, ' ', visit_time), NOW()) < 15
        LIMIT 1
    ");
    $stmt_recent->execute([$v_uid, $visitor_name, $today]);
    if ($stmt_recent->fetch()) {
        echo json_encode([
            'success' => true,
            'is_duplicate' => true,
            'message' => __tf('perpus.visitors.msg_duplicate', ['name' => $visitor_name], 'Halo :name, kunjungan Anda sudah tercatat beberapa saat yang lalu!'),
            'visitor' => [
                'name' => $visitor_name,
                'class_name' => $class_name,
                'role' => __t('perpus.visitors.role.' . $visitor_role, ucfirst($visitor_role)),
                'time' => date('H:i')
            ]
        ]);
        exit;
    }

    // Insert ke tabel library_visitors
    $stmt_ins = $pdo->prepare("
        INSERT INTO library_visitors 
        (user_id, name, role, identifier, class_name, gender, purpose, visit_date, visit_time, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Presensi mandiri via Kiosk')
    ");
    $stmt_ins->execute([$v_uid, $visitor_name, $visitor_role, $identifier, $class_name, $gender, $purpose, $today, $time_now]);

    logActivity($pdo, 'VISIT_LIBRARY', "Presensi kunjungan perpustakaan: $visitor_name ($visitor_role)");

    echo json_encode([
        'success' => true,
        'is_duplicate' => false,
        'message' => __tf('perpus.visitors.msg_welcome', ['name' => $visitor_name], 'Selamat Datang di Perpustakaan, :name! Selamat menikmati literasi.'),
        'visitor' => [
            'name' => $visitor_name,
            'class_name' => $class_name,
            'role' => __t('perpus.visitors.role.' . $visitor_role, ucfirst($visitor_role)),
            'purpose' => $purpose,
            'time' => date('H:i')
        ]
    ]);
    exit;
}

// -------------------------------------------------------------
// 2. INPUT MANUAL BUKU TAMU
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'manual_visitor') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.visitors.err_csrf', 'Token keamanan CSRF tidak valid.');
        $message_type = "error";
    } else {
        $name        = trim($_POST['name'] ?? '');
        $role_raw    = trim($_POST['role'] ?? 'siswa');
        $role        = in_array($role_raw, ['siswa', 'guru', 'staf', 'tamu'], true) ? $role_raw : 'siswa';
        $identifier  = trim($_POST['identifier'] ?? '');
        $class_name  = trim($_POST['class_name'] ?? '');
        $gender_raw  = trim($_POST['gender'] ?? 'L');
        $gender      = in_array($gender_raw, ['L', 'P'], true) ? $gender_raw : 'L';
        $purpose     = trim($_POST['purpose'] ?? __t('perpus.visitors.purpose_reading', 'Membaca Buku / Majalah'));
        $notes       = trim($_POST['notes'] ?? '');

        if (empty($name)) {
            $message = __t('perpus.visitors.err_name_required', 'Nama pengunjung wajib diisi.');
            $message_type = "error";
        } else {
            $today = date('Y-m-d');
            $time_now = date('H:i:s');

            $stmt_ins = $pdo->prepare("
                INSERT INTO library_visitors 
                (user_id, name, role, identifier, class_name, gender, purpose, visit_date, visit_time, notes)
                VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt_ins->execute([$name, $role, $identifier, $class_name, $gender, $purpose, $today, $time_now, $notes]);

            logActivity($pdo, 'MANUAL_VISITOR', "Pencatatan buku tamu manual: $name ($role)");
            $message = __tf('perpus.visitors.msg_manual_success', ['name' => $name], "Kunjungan ':name' berhasil dicatat ke buku tamu perpustakaan!");
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 2b. DAFTARKAN / LEPAS UID KARTU RFID ANGGOTA (Pustakawan)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bind_rfid') {
    if (!$is_librarian) {
        $message = __t('perpus.visitors.err_rfid_role', 'Hanya pustakawan (admin/staf) yang dapat mendaftarkan kartu RFID.');
        $message_type = "error";
    } elseif (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.visitors.err_csrf', 'Token keamanan CSRF tidak valid.');
        $message_type = "error";
    } else {
        $rfid_target = (int)($_POST['rfid_user_id'] ?? 0);
        $rfid_uid = strtoupper(trim($_POST['rfid_uid'] ?? ''));
        if ($rfid_target <= 0) {
            $message = __t('perpus.visitors.err_rfid_member', 'Pilih anggota terlebih dahulu.');
            $message_type = "error";
        } elseif (isset($_POST['unbind_rfid'])) {
            $pdo->prepare("UPDATE users SET rfid_uid = NULL WHERE id = ?")->execute([$rfid_target]);
            logActivity($pdo, 'RFID_UNBIND', "UID kartu RFID dilepas untuk user ID $rfid_target");
            $message = __t('perpus.visitors.msg_rfid_unbound', 'Kartu RFID berhasil dilepas dari anggota.');
            $message_type = "success";
        } elseif (!preg_match('/^[A-Z0-9:_-]{4,60}$/', $rfid_uid)) {
            $message = __t('perpus.visitors.err_rfid_invalid', 'UID kartu tidak valid (4-60 karakter huruf/angka/:/-).');
            $message_type = "error";
        } else {
            $stmt_dup = $pdo->prepare("SELECT name FROM users WHERE rfid_uid = ? AND id <> ? LIMIT 1");
            $stmt_dup->execute([$rfid_uid, $rfid_target]);
            $dup_owner = $stmt_dup->fetchColumn();
            if ($dup_owner) {
                $message = __tf('perpus.visitors.err_rfid_duplicate', ['owner' => $dup_owner], 'UID kartu tersebut sudah terdaftar untuk :owner.');
                $message_type = "error";
            } else {
                $pdo->prepare("UPDATE users SET rfid_uid = ? WHERE id = ?")->execute([$rfid_uid, $rfid_target]);
                logActivity($pdo, 'RFID_BIND', "UID kartu RFID $rfid_uid didaftarkan untuk user ID $rfid_target");
                $message = __t('perpus.visitors.msg_rfid_bound', 'Kartu RFID berhasil didaftarkan. Perangkat gerbang perpustakaan kini mengenali kartu ini.');
                $message_type = "success";
            }
        }
    }
}

// -------------------------------------------------------------
// 3. EXPORT DATA PENGUNJUNG KE CSV (Admin/Staf)
// -------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv' && $is_librarian) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=pengunjung_perpustakaan_' . date('Ymd_His') . '.csv');

    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM untuk Excel UTF-8
    fputcsv($output, [__t('perpus.visitors.csv_no', 'No'), __t('perpus.visitors.csv_date', 'Tanggal'), __t('perpus.visitors.csv_time', 'Pukul'), __t('perpus.visitors.csv_name', 'Nama Pengunjung'), __t('perpus.visitors.csv_role', 'Peran'), __t('perpus.visitors.csv_identity', 'NISN/Identitas'), __t('perpus.visitors.csv_class', 'Kelas/Instansi'), __t('perpus.visitors.csv_gender', 'Jenis Kelamin'), __t('perpus.visitors.csv_purpose', 'Keperluan'), __t('perpus.visitors.csv_notes', 'Catatan')]);

    $stmt_exp = $pdo->query("SELECT * FROM library_visitors ORDER BY visit_date DESC, visit_time DESC");
    $no = 1;
    while ($row = $stmt_exp->fetch()) {
        fputcsv($output, [
            $no++,
            $row['visit_date'],
            $row['visit_time'],
            $row['name'],
            ucfirst($row['role']),
            $row['identifier'],
            $row['class_name'],
            $row['gender'] === 'L' ? __t('perpus.visitors.gender_male', 'Laki-laki') : __t('perpus.visitors.gender_female', 'Perempuan'),
            $row['purpose'],
            $row['notes']
        ]);
    }
    fclose($output);
    exit;
}

// -------------------------------------------------------------
// 4. STATISTIK PENGUNJUNG
// -------------------------------------------------------------
$today_str = date('Y-m-d');
$month_str = date('Y-m');

$stat_today_total = (int)$pdo->query("SELECT COUNT(*) FROM library_visitors WHERE visit_date = '$today_str'")->fetchColumn();
$stat_today_siswa = (int)$pdo->query("SELECT COUNT(*) FROM library_visitors WHERE visit_date = '$today_str' AND role = 'siswa'")->fetchColumn();
$stat_today_guru  = (int)$pdo->query("SELECT COUNT(*) FROM library_visitors WHERE visit_date = '$today_str' AND role IN ('guru', 'staf')")->fetchColumn();
$stat_month_total = (int)$pdo->query("SELECT COUNT(*) FROM library_visitors WHERE visit_date LIKE '$month_str%'")->fetchColumn();

// Kelas paling aktif bulan ini
$top_classes = $pdo->query("
    SELECT class_name, COUNT(*) as total 
    FROM library_visitors 
    WHERE visit_date LIKE '$month_str%' AND class_name IS NOT NULL AND class_name != '' AND role = 'siswa'
    GROUP BY class_name 
    ORDER BY total DESC 
    LIMIT 3
")->fetchAll();

// Filter & Pencarian Daftar Pengunjung
$filter_date = trim($_GET['date'] ?? '');
$search_q    = trim($_GET['q'] ?? '');

$sql_where = [];
$sql_params = [];

if (!empty($filter_date)) {
    $sql_where[] = "visit_date = ?";
    $sql_params[] = $filter_date;
} else {
    // Default tampilkan 7 hari terakhir jika tidak memilih tanggal
    $sql_where[] = "visit_date >= DATE_SUB(CURRENT_DATE(), INTERVAL 7 DAY)";
}

if (!empty($search_q)) {
    $sql_where[] = "(name LIKE ? OR identifier LIKE ? OR class_name LIKE ? OR purpose LIKE ?)";
    $q_like = "%$search_q%";
    $sql_params = array_merge($sql_params, [$q_like, $q_like, $q_like, $q_like]);
}

$where_clause = !empty($sql_where) ? "WHERE " . implode(" AND ", $sql_where) : "";

// Hitung total pengunjung terfilter untuk Server-Side Pagination
$stmt_cnt_vis = $pdo->prepare("SELECT COUNT(*) FROM library_visitors $where_clause");
$stmt_cnt_vis->execute($sql_params);
$total_visitors = (int)$stmt_cnt_vis->fetchColumn();

$limit = isset($_GET['limit']) ? max(5, min(100, (int)$_GET['limit'])) : 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$total_pages = max(1, (int)ceil($total_visitors / $limit));
if ($page > $total_pages && $total_visitors > 0) $page = $total_pages;
$offset = ($page - 1) * $limit;

$stmt_list = $pdo->prepare("
    SELECT * FROM library_visitors
    $where_clause
    ORDER BY visit_date DESC, visit_time DESC
    LIMIT $limit OFFSET $offset
");
$stmt_list->execute($sql_params);
$visitors = $stmt_list->fetchAll();

// Duta Literasi Kunjungan (Top 5 Siswa Paling Sering Berkunjung Bulan Ini)
$top_visitors = $pdo->query("
    SELECT name, role, identifier, class_name, COUNT(*) as visit_count
    FROM library_visitors
    WHERE visit_date LIKE '$month_str%' AND role = 'siswa'
    GROUP BY name, role, identifier, class_name
    ORDER BY visit_count DESC
    LIMIT 5
")->fetchAll();

// Anggota & kartu RFID terdaftar (khusus pustakawan, untuk form pendaftaran kartu).
$rfidMembers = [];
if ($is_librarian) {
    try {
        $rfidMembers = $pdo->query("SELECT id, name, role, rfid_uid FROM users WHERE role IN ('siswa', 'guru', 'staf', 'administrator') AND status = 'aktif' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e_rfid) {
        $rfidMembers = [];
    }
}

include __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Sub Navigasi Modul Perpustakaan -->
    <?php include __DIR__ . "/_nav.php"; ?>

    <!-- Header Section -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <div class="inline-flex items-center gap-2 rounded-full border border-teal-500/20 bg-teal-500/10 px-3 py-1 text-xs font-semibold text-teal-400 mb-2">
                <i class="fa-solid fa-clipboard-user"></i> <?= htmlspecialchars(__t('perpus.visitors.badge', 'Visitor Counter & Presensi Literasi')) ?>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white"><?= htmlspecialchars(__t('perpus.visitors.page_title', 'Buku Tamu Perpustakaan')) ?></h1>
            <p class="text-sm text-slate-400 mt-1"><?= htmlspecialchars(__t('perpus.visitors.subtitle', 'Pencatatan kehadiran pengunjung ruang baca, pelacakan minat literasi, dan statistik pengunjung harian.')) ?></p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <?php if ($is_librarian): ?>
                <a href="visitors.php?export=csv" 
                   class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs sm:text-sm font-semibold text-slate-200 transition flex items-center gap-2">
                    <i class="fa-solid fa-file-excel text-emerald-400"></i> <?= htmlspecialchars(__t('perpus.visitors.export_csv', 'Ekspor CSV')) ?>
                </a>
            <?php endif; ?>
            <button onclick="openManualModal()" 
                    class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2 text-xs sm:text-sm font-semibold text-white shadow-lg shadow-teal-600/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-user-plus"></i> <?= htmlspecialchars(__t('perpus.visitors.manual_button', 'Isi Buku Tamu Manual')) ?>
            </button>
        </div>
    </div>

    <!-- Alert Message -->
    <?php if (!empty($message)): ?>
        <div class="rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-lg"></i>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-xs font-bold opacity-70 hover:opacity-100 p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    <?php endif; ?>

    <?php if ($is_librarian): ?>
    <!-- Pendaftaran Kartu RFID Anggota (Gerbang RFID Perpustakaan) -->
    <details class="rounded-2xl border border-white/10 bg-slate-900/50 p-5 backdrop-blur">
        <summary class="cursor-pointer text-sm font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-id-card text-teal-400"></i> <?= htmlspecialchars(__t('perpus.visitors.rfid_section_title', 'Kartu RFID Anggota Perpustakaan')) ?>
            <span class="ml-auto text-[11px] font-medium text-slate-400"><?= htmlspecialchars(__tf('perpus.visitors.rfid_registered_count', ['count' => count(array_filter($rfidMembers, fn($m) => !empty($m['rfid_uid'])))], ':count kartu terdaftar')) ?></span>
        </summary>
        <p class="mt-2 text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.visitors.rfid_help_pre', 'Daftarkan UID kartu agar gerbang RFID perpustakaan (')) ?><code class="text-teal-300">api/rfid_library.php</code><?= htmlspecialchars(__t('perpus.visitors.rfid_help_post', ') mengenali anggota saat menempelkan kartu.')) ?></p>
        <form method="POST" class="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_auto]">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="bind_rfid">
            <select name="rfid_user_id" required class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value=""><?= htmlspecialchars(__t('perpus.visitors.rfid_select_member', '-- Pilih Anggota --')) ?></option>
                <?php foreach ($rfidMembers as $rm): ?>
                    <option value="<?= (int)$rm['id'] ?>"><?= htmlspecialchars($rm['name'] . ' (' . $rm['role'] . ')') ?><?= !empty($rm['rfid_uid']) ? ' ' . htmlspecialchars(__tf('perpus.visitors.rfid_card_tag', ['uid' => (string)$rm['rfid_uid']], '[Kartu: :uid]')) : '' ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="rfid_uid" placeholder="<?= htmlspecialchars(__t('perpus.visitors.rfid_uid_placeholder', 'UID kartu, mis. A1B2C3D4'), ENT_QUOTES, 'UTF-8') ?>" maxlength="60" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white font-mono uppercase">
            <div class="flex gap-2">
                <button type="submit" class="rounded-xl bg-teal-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-teal-500"><?= htmlspecialchars(__t('perpus.visitors.rfid_bind', 'Daftarkan')) ?></button>
                <button type="submit" name="unbind_rfid" value="1" formnovalidate class="rounded-xl border border-rose-500/30 bg-rose-500/10 px-3 py-2.5 text-xs font-bold text-rose-200 hover:bg-rose-500/20"><?= htmlspecialchars(__t('perpus.visitors.rfid_unbind', 'Lepas')) ?></button>
            </div>
        </form>
    </details>
    <?php endif; ?>

    <!-- Statistik Ringkas -->
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3.5">
        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 backdrop-blur">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.visitors.stat_today', 'Pengunjung Hari Ini')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-teal-500/20 text-teal-400">
                    <i class="fa-solid fa-users text-sm"></i>
                </span>
            </div>
            <div class="text-2xl font-black text-white mt-2"><?= number_format($stat_today_total) ?></div>
            <span class="text-[11px] text-teal-400 font-medium"><?= date('d F Y') ?></span>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 backdrop-blur">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.visitors.stat_students', 'Peserta Didik (Siswa)')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/20 text-blue-400">
                    <i class="fa-solid fa-graduation-cap text-sm"></i>
                </span>
            </div>
            <div class="text-2xl font-black text-white mt-2"><?= number_format($stat_today_siswa) ?></div>
            <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('perpus.visitors.stat_students_sub', 'Kunjungan siswa hari ini')) ?></span>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 backdrop-blur">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.visitors.stat_teachers', 'Guru & Tenaga Kependidikan')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-purple-500/20 text-purple-400">
                    <i class="fa-solid fa-chalkboard-user text-sm"></i>
                </span>
            </div>
            <div class="text-2xl font-black text-white mt-2"><?= number_format($stat_today_guru) ?></div>
            <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('perpus.visitors.stat_teachers_sub', 'Pendidik & staf sekolah')) ?></span>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4 backdrop-blur">
            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.visitors.stat_month', 'Total Bulan Ini')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400">
                    <i class="fa-solid fa-chart-line text-sm"></i>
                </span>
            </div>
            <div class="text-2xl font-black text-white mt-2"><?= number_format($stat_month_total) ?></div>
            <span class="text-[11px] text-amber-400 font-medium"><?= htmlspecialchars(__t('perpus.visitors.month_prefix', 'Bulan')) ?> <?= date('F Y') ?></span>
        </div>
    </div>

    <!-- Leaderboard Duta Literasi & Kelas Teraktif -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <!-- Top 5 Pengunjung Teraktif (Duta Literasi Kunjungan) -->
        <div class="rounded-2xl border border-amber-500/20 bg-slate-900/60 p-4 backdrop-blur">
            <div class="flex items-center justify-between border-b border-white/10 pb-2.5 mb-3">
                <div class="flex items-center gap-2">
                    <i class="fa-solid fa-trophy text-amber-400"></i>
                    <h4 class="text-xs font-bold text-white uppercase tracking-wider"><?= htmlspecialchars(__t('perpus.visitors.top_visitors_title', 'Top 5 Duta Literasi Pengunjung (Bulan Ini)')) ?></h4>
                </div>
                <span class="text-[10px] text-amber-400 font-mono"><?= date('F Y') ?></span>
            </div>
            <div class="space-y-2">
                <?php if (empty($top_visitors)): ?>
                    <p class="text-xs text-slate-500 text-center py-2"><?= htmlspecialchars(__t('perpus.visitors.top_visitors_empty', 'Belum ada catatan presensi siswa bulan ini.')) ?></p>
                <?php else: ?>
                    <?php foreach ($top_visitors as $t_idx => $tv): ?>
                        <div class="flex items-center justify-between text-xs py-1 px-2 rounded-xl bg-white/[0.02] hover:bg-white/5 transition">
                            <div class="flex items-center gap-2">
                                <span class="flex h-5 w-5 items-center justify-center rounded-full text-[10px] font-bold <?= $t_idx === 0 ? 'bg-amber-500 text-slate-950 font-black' : ($t_idx === 1 ? 'bg-slate-300 text-slate-950' : 'bg-slate-800 text-slate-300') ?>">
                                    <?= $t_idx + 1 ?>
                                </span>
                                <div>
                                    <span class="font-bold text-white"><?= htmlspecialchars($tv['name']) ?></span>
                                    <span class="text-[10px] text-slate-400 ml-1">(<?= htmlspecialchars($tv['class_name'] ?: '-') ?>)</span>
                                </div>
                            </div>
                            <span class="font-bold text-teal-400 font-mono"><?= htmlspecialchars(__tf('perpus.visitors.visit_count', ['count' => (int)$tv['visit_count']], '{count}x kunjungan')) ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Kelas Paling Aktif Membaca -->
        <div class="rounded-2xl border border-teal-500/20 bg-slate-900/60 p-4 backdrop-blur">
            <div class="flex items-center justify-between border-b border-white/10 pb-2.5 mb-3">
                <div class="flex items-center gap-2">
                    <i class="fa-solid fa-medal text-teal-400"></i>
                    <h4 class="text-xs font-bold text-white uppercase tracking-wider"><?= htmlspecialchars(__t('perpus.visitors.top_classes_title', 'Kelas Paling Aktif Literasi')) ?></h4>
                </div>
                <span class="text-[10px] text-teal-400 font-mono"><?= date('F Y') ?></span>
            </div>
            <div class="space-y-2">
                <?php if (empty($top_classes)): ?>
                    <p class="text-xs text-slate-500 text-center py-2"><?= htmlspecialchars(__t('perpus.visitors.top_classes_empty', 'Belum ada kunjungan siswa per kelas bulan ini.')) ?></p>
                <?php else: ?>
                    <?php foreach ($top_classes as $c_idx => $tc): ?>
                        <div class="flex items-center justify-between text-xs py-1.5 px-2 rounded-xl bg-white/[0.02] hover:bg-white/5 transition">
                            <div class="flex items-center gap-2">
                                <span class="flex h-5 w-5 items-center justify-center rounded-full text-[10px] font-bold bg-teal-500/20 text-teal-300 border border-teal-500/30">
                                    #<?= $c_idx + 1 ?>
                                </span>
                                <span class="font-bold text-white"><?= htmlspecialchars($tc['class_name']) ?></span>
                            </div>
                            <span class="font-bold text-amber-400 font-mono"><?= htmlspecialchars(__tf('perpus.visitors.presence_count', ['count' => (int)$tc['total']], ':count presensi')) ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- AREA KIOSK SCANNER DIGITAL PERPUSTAKAAN -->
    <div class="rounded-3xl border border-teal-500/30 bg-gradient-to-r from-teal-950/40 via-slate-900/60 to-blue-950/40 p-6 backdrop-blur-xl shadow-2xl relative overflow-hidden">
        <div class="absolute -right-10 -bottom-10 opacity-10 pointer-events-none">
            <i class="fa-solid fa-qrcode text-[220px] text-teal-400"></i>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-center">
            
            <div class="lg:col-span-7 space-y-3">
                <div class="inline-flex items-center gap-2 rounded-lg bg-teal-500/20 border border-teal-500/40 px-2.5 py-1 text-[11px] font-bold text-teal-300">
                    <i class="fa-solid fa-bolt"></i> <?= htmlspecialchars(__t('perpus.visitors.kiosk_badge', 'KIOSK PRESENSI MANDIRI PENGUNJUNG')) ?>
                </div>
                <h3 class="text-xl sm:text-2xl font-extrabold text-white"><?= htmlspecialchars(__t('perpus.visitors.kiosk_title', 'Tempelkan Kartu QR Siswa Anda')) ?></h3>
                <p class="text-xs sm:text-sm text-slate-300 leading-relaxed max-w-xl">
                    <?= htmlspecialchars(__t('perpus.visitors.kiosk_desc', 'Siswa dan guru cukup mengarahkan kartu QR perpustakaan ke scanner di meja pintu masuk. Kehadiran Anda langsung tercatat tanpa perlu tanda tangan di buku kertas.')) ?>
                </p>

                <!-- Pilihan Keperluan Kunjungan Saat Scan -->
                <div class="pt-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('perpus.visitors.kiosk_purpose_label', 'Tujuan Kunjungan Anda:')) ?></label>
                    <div class="flex flex-wrap gap-2 text-xs">
                        <?php 
                        $purposes = [
                            'Membaca Buku / Majalah',
                            'Mengerjakan Tugas / Belajar',
                            'Peminjaman / Pengembalian',
                            'Belajar Kelompok / Diskusi',
                            'Akses Komputer & Internet'
                        ];
                        $purpose_labels = [
                            __t('perpus.visitors.purpose_reading', 'Membaca Buku / Majalah'),
                            __t('perpus.visitors.purpose_study', 'Mengerjakan Tugas / Belajar'),
                            __t('perpus.visitors.purpose_borrow', 'Peminjaman / Pengembalian'),
                            __t('perpus.visitors.purpose_group', 'Belajar Kelompok / Diskusi'),
                            __t('perpus.visitors.purpose_computer', 'Akses Komputer & Internet')
                        ];
                        foreach ($purposes as $idx => $p):
                        ?>
                            <label class="flex items-center gap-1.5 rounded-xl border border-white/10 bg-slate-950/80 px-3 py-1.5 cursor-pointer hover:border-teal-500/50 hover:bg-slate-900 transition text-slate-300">
                                <input type="radio" name="kiosk_purpose" value="<?= $p ?>" <?= $idx === 0 ? 'checked' : '' ?> class="accent-teal-500">
                                <span><?= htmlspecialchars($purpose_labels[$idx] ?? $p) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Input Laser Gun Barcode Manual untuk Kiosk -->
                <div class="pt-3 flex items-center gap-3 max-w-md">
                    <div class="relative flex-1">
                        <input type="text" id="kioskCodeInput" placeholder="<?= htmlspecialchars(__t('perpus.visitors.kiosk_scan_placeholder', 'Scan kartu siswa atau ketik NISN...'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/15 bg-slate-950 px-3.5 py-2 pl-9 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition font-mono">
                        <i class="fa-solid fa-barcode absolute left-3 top-1/2 -translate-y-1/2 text-slate-500 text-xs"></i>
                    </div>
                    <button type="button" onclick="submitKioskManual()" 
                            class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2 text-xs font-bold text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('perpus.visitors.kiosk_submit', 'Catat Masuk')) ?>
                    </button>
                </div>
            </div>

            <!-- Preview Kamera Kiosk -->
            <div class="lg:col-span-5 flex flex-col items-center">
                <div class="w-full max-w-xs rounded-2xl border border-white/15 bg-slate-950 p-2 shadow-2xl overflow-hidden relative">
                    <div class="relative aspect-square rounded-xl overflow-hidden bg-slate-900 flex items-center justify-center">
                        <div id="kioskReader" class="w-full h-full"></div>
                        <div id="kioskCameraOverlay" class="absolute inset-0 flex flex-col items-center justify-center p-4 text-center text-slate-500 bg-slate-950">
                            <i class="fa-solid fa-camera text-4xl mb-2 text-teal-500/50"></i>
                            <p class="text-xs font-bold text-slate-300"><?= htmlspecialchars(__t('perpus.visitors.camera_standby', 'Kamera Kiosk Standby')) ?></p>
                            <button type="button" onclick="startKioskCamera()" 
                                    class="mt-2.5 rounded-lg bg-teal-600/30 border border-teal-500/40 hover:bg-teal-600/50 px-3 py-1 text-[11px] font-bold text-teal-300 transition">
                                <?= htmlspecialchars(__t('perpus.visitors.camera_start', 'Nyalakan Kamera Kiosk')) ?>
                            </button>
                        </div>
                    </div>
                    <div class="p-2 text-center text-[10px] text-slate-400">
                        <?= htmlspecialchars(__t('perpus.visitors.camera_hint', 'Arahkan QR Code Kartu Pelajar tepat di depan kamera')) ?>
                    </div>
                    <!-- Pilihan Kamera Kiosk -->
                    <div class="px-2 pb-2">
                        <select id="kioskCameraSelect" onchange="onKioskCameraChange()" class="w-full rounded-lg border border-white/10 bg-slate-900 px-2 py-1 text-[11px] text-slate-200 focus:border-teal-500 focus:outline-none">
                            <option value=""><?= htmlspecialchars(__t('perpus.visitors.camera_detecting', 'Deteksi perangkat kamera...')) ?></option>
                        </select>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- TABEL RIWAYAT KUNJUNGAN & FILTER -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/60 p-5 sm:p-6 backdrop-blur-xl shadow-xl space-y-4">
        
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-white/10">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-list-check text-teal-400"></i> <?= htmlspecialchars(__t('perpus.visitors.history_title', 'Riwayat Pengunjung Perpustakaan')) ?>
            </h3>

            <!-- Filter Tanggal & Cari -->
            <form method="GET" action="visitors.php" class="flex flex-wrap items-center gap-2">
                <input type="date" name="date" value="<?= htmlspecialchars($filter_date) ?>"
                       class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-teal-500 focus:outline-none transition">
                <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="<?= htmlspecialchars(__t('perpus.visitors.search_placeholder', 'Cari nama / NISN / kelas...'), ENT_QUOTES, 'UTF-8') ?>"
                       class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-teal-500 focus:outline-none transition w-44">
                <select name="limit" class="rounded-xl border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white focus:border-teal-500 focus:outline-none transition">
                    <option value="10" <?= $limit === 10 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('perpus.visitors.per_page', ['count' => 10], ':count / hal')) ?></option>
                    <option value="25" <?= $limit === 25 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('perpus.visitors.per_page', ['count' => 25], ':count / hal')) ?></option>
                    <option value="50" <?= $limit === 50 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('perpus.visitors.per_page', ['count' => 50], ':count / hal')) ?></option>
                    <option value="100" <?= $limit === 100 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('perpus.visitors.per_page', ['count' => 100], ':count / hal')) ?></option>
                </select>
                <button type="submit" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-3 py-1.5 text-xs font-bold text-white transition cursor-pointer">
                    <i class="fa-solid fa-filter"></i> <?= htmlspecialchars(__t('perpus.visitors.filter', 'Filter')) ?>
                </button>
                <?php if (!empty($filter_date) || !empty($search_q) || $limit !== 25): ?>
                    <a href="visitors.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs text-slate-300 transition">
                        <?= htmlspecialchars(__t('perpus.visitors.reset', 'Reset')) ?>
                    </a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Tabel Pengunjung -->
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs sm:text-sm">
                <thead>
                    <tr class="border-b border-white/10 text-xs font-bold text-slate-400 uppercase tracking-wider">
                        <th class="py-3 px-3"><?= htmlspecialchars(__t('perpus.visitors.th_time', 'Waktu')) ?></th>
                        <th class="py-3 px-3"><?= htmlspecialchars(__t('perpus.visitors.th_name', 'Nama Pengunjung')) ?></th>
                        <th class="py-3 px-3"><?= htmlspecialchars(__t('perpus.visitors.th_identity', 'Identitas / Peran')) ?></th>
                        <th class="py-3 px-3"><?= htmlspecialchars(__t('perpus.visitors.th_class', 'Kelas / Bagian')) ?></th>
                        <th class="py-3 px-3"><?= htmlspecialchars(__t('perpus.visitors.th_purpose', 'Keperluan Kunjungan')) ?></th>
                        <th class="py-3 px-3"><?= htmlspecialchars(__t('perpus.visitors.th_notes', 'Catatan')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($visitors)): ?>
                        <tr>
                            <td colspan="6" class="py-10 text-center text-slate-500">
                                <i class="fa-solid fa-clipboard-user text-3xl mb-2 text-slate-700"></i>
                                <p class="text-xs"><?= htmlspecialchars(__t('perpus.visitors.empty_visitors', 'Belum ada catatan pengunjung pada kriteria filter ini.')) ?></p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($visitors as $v): ?>
                            <tr class="hover:bg-white/5 transition">
                                <td class="py-3 px-3 font-mono text-xs text-slate-400 whitespace-nowrap">
                                    <div><?= date('d/m/Y', strtotime($v['visit_date'])) ?></div>
                                    <div class="text-[11px] text-teal-400 font-bold"><?= date('H:i', strtotime($v['visit_time'])) ?> WIB</div>
                                </td>
                                <td class="py-3 px-3 font-bold text-white whitespace-nowrap">
                                    <div class="flex items-center gap-2">
                                        <div class="flex h-7 w-7 items-center justify-center rounded-lg <?= $v['gender'] === 'P' ? 'bg-rose-500/20 text-rose-300' : 'bg-blue-500/20 text-blue-300' ?> text-xs font-bold">
                                            <?= htmlspecialchars(mb_substr($v['name'], 0, 1)) ?>
                                        </div>
                                        <span><?= htmlspecialchars($v['name']) ?></span>
                                    </div>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <span class="rounded-md px-2 py-0.5 text-[10px] font-bold uppercase border <?= $v['role'] === 'siswa' ? 'bg-blue-500/10 text-blue-400 border-blue-500/20' : ($v['role'] === 'guru' ? 'bg-purple-500/10 text-purple-400 border-purple-500/20' : 'bg-slate-500/10 text-slate-400 border-slate-500/20') ?>">
                                        <?= htmlspecialchars(__t('perpus.visitors.role.' . $v['role'], ucfirst($v['role']))) ?>
                                    </span>
                                    <?php if (!empty($v['identifier']) && $v['identifier'] !== '-'): ?>
                                        <div class="text-[10px] text-slate-500 font-mono mt-0.5"><?= htmlspecialchars(__t('perpus.visitors.identity_prefix', 'ID:')) ?> <?= htmlspecialchars($v['identifier']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 px-3 text-slate-300 whitespace-nowrap">
                                    <?= htmlspecialchars($v['class_name'] ?: '-') ?>
                                </td>
                                <td class="py-3 px-3">
                                    <span class="rounded-lg bg-slate-950 px-2.5 py-1 text-xs border border-white/5 text-teal-300 inline-block">
                                        <?= htmlspecialchars($v['purpose']) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-xs text-slate-400">
                                    <?= htmlspecialchars($v['notes'] ?: '-') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php
        function getVisitorPaginationUrl(int $p, string $date, string $q, int $limit): string {
            $params = ['page' => $p, 'limit' => $limit];
            if ($date !== '') $params['date'] = $date;
            if ($q !== '') $params['q'] = $q;
            return 'visitors.php?' . http_build_query($params);
        }
        ?>

        <!-- Paginasi Server-Side Presensi Pengunjung -->
        <div class="flex flex-col sm:flex-row items-center justify-between gap-4 border-t border-white/10 pt-4">
            <div class="text-xs text-slate-400">
                <?= htmlspecialchars(__t('perpus.visitors.showing', 'Menampilkan')) ?> <strong class="text-white"><?= $total_visitors > 0 ? number_format($offset + 1) : 0 ?></strong> - <strong class="text-white"><?= number_format(min($total_visitors, $offset + $limit)) ?></strong> <?= htmlspecialchars(__t('perpus.visitors.of', 'dari')) ?> <strong class="text-white"><?= number_format($total_visitors) ?></strong> <?= htmlspecialchars(__t('perpus.visitors.history_unit', 'riwayat kunjungan')) ?>
                <?php if ($total_pages > 1): ?>
                    <span class="text-slate-500 ml-1">(<?= htmlspecialchars(__t('perpus.visitors.page', 'Halaman')) ?> <strong class="text-teal-400"><?= $page ?></strong> / <?= $total_pages ?>)</span>
                <?php endif; ?>
            </div>

            <?php if ($total_pages > 1): ?>
                <div class="inline-flex items-center gap-1.5 flex-wrap justify-center">
                    <!-- Tombol Prev -->
                    <?php if ($page > 1): ?>
                        <a href="<?= getVisitorPaginationUrl($page - 1, $filter_date, $search_q, $limit) ?>" 
                           class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                            <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('perpus.visitors.prev', 'Prev')) ?>
                        </a>
                    <?php else: ?>
                        <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                            <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('perpus.visitors.prev', 'Prev')) ?>
                        </span>
                    <?php endif; ?>

                    <!-- Nomor Halaman Pintar -->
                    <?php 
                    $start_p = max(1, $page - 2);
                    $end_p   = min($total_pages, $page + 2);

                    if ($start_p > 1): ?>
                        <a href="<?= getVisitorPaginationUrl(1, $filter_date, $search_q, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition">1</a>
                        <?php if ($start_p > 2): ?>
                            <span class="px-1 text-xs text-slate-500">...</span>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php for ($p = $start_p; $p <= $end_p; $p++): ?>
                        <?php if ($p === $page): ?>
                            <span class="rounded-xl bg-teal-600 px-3 py-1.5 text-xs font-bold text-white shadow-lg shadow-teal-500/25"><?= $p ?></span>
                        <?php else: ?>
                            <a href="<?= getVisitorPaginationUrl($p, $filter_date, $search_q, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $p ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($end_p < $total_pages): ?>
                        <?php if ($end_p < $total_pages - 1): ?>
                            <span class="px-1 text-xs text-slate-500">...</span>
                        <?php endif; ?>
                        <a href="<?= getVisitorPaginationUrl($total_pages, $filter_date, $search_q, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $total_pages ?></a>
                    <?php endif; ?>

                    <!-- Tombol Next -->
                    <?php if ($page < $total_pages): ?>
                        <a href="<?= getVisitorPaginationUrl($page + 1, $filter_date, $search_q, $limit) ?>" 
                           class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                            <?= htmlspecialchars(__t('perpus.visitors.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                        </a>
                    <?php else: ?>
                        <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                            <?= htmlspecialchars(__t('perpus.visitors.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

    </div>

</div>

<!-- MODAL POPUP SAMBUTAN KIOSK -->
<div id="welcomeKioskModal" class="fixed inset-0 z-50 hidden bg-black/80 backdrop-blur-md flex items-center justify-center p-4">
    <div class="relative w-full max-w-md rounded-3xl border border-teal-500/40 bg-slate-900 p-6 sm:p-8 shadow-2xl text-center text-white space-y-4 animate-scaleUp">
        <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-teal-500/20 text-teal-400 border border-teal-500/40 text-3xl">
            <i class="fa-solid fa-circle-check"></i>
        </div>
        <div>
            <h3 class="text-xl font-black text-white"><?= htmlspecialchars(__t('perpus.visitors.welcome_title', 'Selamat Datang!')) ?></h3>
            <p id="kioskWelcomeName" class="text-lg font-bold text-teal-400 mt-1"><?= htmlspecialchars(__t('perpus.visitors.welcome_name_default', 'Nama Siswa')) ?></p>
            <p id="kioskWelcomeDesc" class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('perpus.visitors.welcome_desc_default', 'Kelas X MIPA 1 • Waktu: 08:30 WIB')) ?></p>
        </div>
        <div class="rounded-2xl border border-white/10 bg-slate-950 p-3 text-xs text-slate-300">
            <?= htmlspecialchars(__t('perpus.visitors.welcome_desc', 'Kunjungan Anda telah berhasil dicatat ke sistem perpustakaan sekolah. Selamat membaca dan belajar!')) ?>
        </div>
        <button type="button" onclick="closeKioskModal()" 
                class="w-full rounded-xl bg-teal-600 hover:bg-teal-500 py-2.5 text-xs font-bold text-white shadow-lg shadow-teal-600/20 transition cursor-pointer">
            <?= htmlspecialchars(__t('perpus.visitors.close', 'Tutup')) ?>
        </button>
    </div>
</div>

<!-- MODAL FORM INPUT MANUAL PENGUNJUNG -->
<div id="manualModal" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-7 shadow-2xl text-slate-100 my-8">
        <div class="flex items-center justify-between border-b border-white/10 pb-3 mb-5">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-pen-to-square text-teal-400"></i> <?= htmlspecialchars(__t('perpus.visitors.manual_title', 'Catat Pengunjung Manual')) ?>
            </h3>
            <button onclick="closeManualModal()" class="rounded-lg p-1 text-slate-400 hover:text-white hover:bg-white/10 transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="visitors.php" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="manual_visitor">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_name', 'Nama Lengkap Pengunjung *')) ?></label>
                <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('perpus.visitors.form_name_placeholder', 'Contoh: Rian Pratama atau Ibu Suryani'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_role', 'Peran / Kategori *')) ?></label>
                    <select name="role" required
                            class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                        <option value="siswa"><?= htmlspecialchars(__t('perpus.visitors.role.siswa', 'Siswa')) ?></option>
                        <option value="guru"><?= htmlspecialchars(__t('perpus.visitors.role.guru', 'Guru')) ?></option>
                        <option value="staf"><?= htmlspecialchars(__t('perpus.visitors.role.staf', 'Staf')) ?></option>
                        <option value="umum"><?= htmlspecialchars(__t('perpus.visitors.role_public_guest', 'Umum / Tamu Luar')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_gender', 'Jenis Kelamin')) ?></label>
                    <select name="gender"
                            class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                        <option value="L"><?= htmlspecialchars(__t('perpus.visitors.gender_male', 'Laki-laki')) ?></option>
                        <option value="P"><?= htmlspecialchars(__t('perpus.visitors.gender_female', 'Perempuan')) ?></option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_identity', 'NISN / No. Identitas')) ?></label>
                    <input type="text" name="identifier" placeholder="<?= htmlspecialchars(__t('perpus.visitors.form_identity_placeholder', 'NISN atau NIP...'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_class', 'Kelas / Instansi')) ?></label>
                    <input type="text" name="class_name" placeholder="<?= htmlspecialchars(__t('perpus.visitors.form_class_placeholder', 'Contoh: X MIPA 1 atau Wali Murid'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_purpose', 'Keperluan Kunjungan *')) ?></label>
                <select name="purpose" required
                        class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                    <option value="Membaca Buku / Majalah"><?= htmlspecialchars(__t('perpus.visitors.purpose_reading', 'Membaca Buku / Majalah')) ?></option>
                    <option value="Mengerjakan Tugas / Belajar Mandiri"><?= htmlspecialchars(__t('perpus.visitors.purpose_study_self', 'Mengerjakan Tugas / Belajar Mandiri')) ?></option>
                    <option value="Peminjaman / Pengembalian Buku"><?= htmlspecialchars(__t('perpus.visitors.purpose_borrow_books', 'Peminjaman / Pengembalian Buku')) ?></option>
                    <option value="Belajar Kelompok / Diskusi"><?= htmlspecialchars(__t('perpus.visitors.purpose_group', 'Belajar Kelompok / Diskusi')) ?></option>
                    <option value="Akses Komputer & Internet"><?= htmlspecialchars(__t('perpus.visitors.purpose_computer', 'Akses Komputer & Internet')) ?></option>
                    <option value="Kunjungan Fasilitas / Lainnya"><?= htmlspecialchars(__t('perpus.visitors.purpose_facility', 'Kunjungan Fasilitas / Lainnya')) ?></option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.visitors.form_notes', 'Catatan Tambahan (Opsional)')) ?></label>
                <input type="text" name="notes" placeholder="<?= htmlspecialchars(__t('perpus.visitors.form_notes_placeholder', 'Keterangan keperluan...'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="closeManualModal()" 
                        class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <?= htmlspecialchars(__t('perpus.visitors.cancel', 'Batal')) ?>
                </button>
                <button type="submit" 
                        class="rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-teal-600/20 transition cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('perpus.visitors.save', 'Simpan Buku Tamu')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const CSRF_TOKEN = '<?= generateCsrfToken() ?>';
const VISITOR_I18N = {
    camera: <?= json_encode(__t('perpus.visitors.js_camera', 'Kamera')) ?>,
    noCamera: <?= json_encode(__t('perpus.visitors.js_no_camera', 'Tidak ada kamera terdeteksi')) ?>,
    cameraOff: <?= json_encode(__t('perpus.visitors.js_camera_off', '(Nyalakan kamera untuk deteksi)')) ?>,
    cameraError: <?= json_encode(__t('perpus.visitors.js_camera_error', 'Gagal menyalakan kamera:')) ?>,
    purposeReading: <?= json_encode(__t('perpus.visitors.purpose_reading', 'Membaca Buku / Majalah')) ?>,
    timePrefix: <?= json_encode(__t('perpus.visitors.js_time_prefix', 'Pukul:')) ?>
};
let kioskScanner = null;
let kioskScanActive = false;

function playKioskChime() {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.frequency.setValueAtTime(523.25, audioCtx.currentTime); // C5
        gain.gain.setValueAtTime(0.2, audioCtx.currentTime);
        osc.start();
        osc.stop(audioCtx.currentTime + 0.1);
        setTimeout(() => {
            const osc2 = audioCtx.createOscillator();
            const gain2 = audioCtx.createGain();
            osc2.connect(gain2);
            gain2.connect(audioCtx.destination);
            osc2.frequency.setValueAtTime(659.25, audioCtx.currentTime); // E5
            gain2.gain.setValueAtTime(0.2, audioCtx.currentTime);
            osc2.start();
            osc2.stop(audioCtx.currentTime + 0.15);
        }, 110);
    } catch(e) {}
}

let selectedKioskCameraId = null;

document.addEventListener("DOMContentLoaded", () => {
    initKioskCameraDevices();
});

function initKioskCameraDevices() {
    const select = document.getElementById('kioskCameraSelect');
    if (!select || typeof Html5Qrcode === "undefined" || !Html5Qrcode.getCameras) return;

    Html5Qrcode.getCameras().then(devices => {
        select.innerHTML = '';
        if (devices && devices.length > 0) {
            devices.forEach((device, index) => {
                const opt = document.createElement('option');
                opt.value = device.id;
                opt.text = device.label || `${VISITOR_I18N.camera} ${index + 1}`;
                select.appendChild(opt);
            });
            if (!selectedKioskCameraId) {
                selectedKioskCameraId = devices[0].id;
            } else {
                select.value = selectedKioskCameraId;
            }
        } else {
            select.innerHTML = '<option value="">' + VISITOR_I18N.noCamera + '</option>';
        }
    }).catch(() => {
        select.innerHTML = '<option value="">' + VISITOR_I18N.cameraOff + '</option>';
    });
}

function onKioskCameraChange() {
    const select = document.getElementById('kioskCameraSelect');
    if (select) {
        selectedKioskCameraId = select.value;
    }
    if (kioskScanner && kioskScanActive) {
        kioskScanner.stop().then(() => {
            kioskScanActive = false;
            startKioskCamera();
        });
    }
}

function startKioskCamera() {
    if (!kioskScanner) {
        kioskScanner = new Html5Qrcode("kioskReader");
    }

    const config = { fps: 12, qrbox: { width: 200, height: 200 }, aspectRatio: 1.0 };
    const select = document.getElementById('kioskCameraSelect');
    if (select && select.value) {
        selectedKioskCameraId = select.value;
    }
    const cameraTarget = selectedKioskCameraId ? selectedKioskCameraId : { facingMode: "user" };

    kioskScanner.start(
        cameraTarget,
        config,
        (decodedText) => {
            processVisitorScan(decodedText);
        },
        (error) => {}
    ).then(() => {
        kioskScanActive = true;
        document.getElementById('kioskCameraOverlay').classList.add('hidden');
        initKioskCameraDevices();
    }).catch(err => alert(VISITOR_I18N.cameraError + ' ' + err));
}

let lastVisitorScanTime = 0;
function processVisitorScan(code) {
    const now = Date.now();
    if (now - lastVisitorScanTime < 2500) return;
    lastVisitorScanTime = now;

    const selectedPurpose = document.querySelector('input[name="kiosk_purpose"]:checked')?.value || VISITOR_I18N.purposeReading;

    const fd = new FormData();
    fd.append('action', 'scan_visitor');
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('code', code);
    fd.append('purpose', selectedPurpose);

    fetch('visitors.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                playKioskChime();
                showWelcomeModal(res.visitor);
            } else {
                alert(res.message);
            }
        })
        .catch(err => console.error(err));
}

function showWelcomeModal(v) {
    document.getElementById('kioskWelcomeName').textContent = v.name;
    document.getElementById('kioskWelcomeDesc').textContent = `${v.class_name || v.role} • ${VISITOR_I18N.timePrefix} ${v.time} WIB`;
    document.getElementById('welcomeKioskModal').classList.remove('hidden');

    // Auto dismiss after 3.5 seconds
    setTimeout(() => {
        closeKioskModal();
    }, 3500);
}

function closeKioskModal() {
    document.getElementById('welcomeKioskModal').classList.add('hidden');
}

// Input manual Kiosk enter key
document.getElementById('kioskCodeInput').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        submitKioskManual();
    }
});

function submitKioskManual() {
    const input = document.getElementById('kioskCodeInput');
    const val = input.value.trim();
    if (!val) return;
    processVisitorScan(val);
    input.value = '';
}

function openManualModal() {
    document.getElementById('manualModal').classList.remove('hidden');
}
function closeManualModal() {
    document.getElementById('manualModal').classList.add('hidden');
}
</script>

<?php include __DIR__ . "/../includes/footer.php"; ?>
