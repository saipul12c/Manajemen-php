<?php
/**
 * Buku Induk Register & Manajemen Nomor Surat Resmi Terpadu
 * Satu pintu pengelolaan, kustomisasi, pelacakan, dan audit keabsahan nomor surat
 * Manajemen-PHP
 */
session_start();
require_once __DIR__ . "/../../config/database.php";

// Akses terbatas untuk Staf Tata Usaha dan Administrator
requireRole(['staf', 'administrator']);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';
$school_settings = getSchoolSettings($pdo);

// -------------------------------------------------------------
// 1. SELF-MIGRATION: TABEL LOG RIWAYAT & KOLOM NOMOR SURAT
// -------------------------------------------------------------
// 1.1 Tabel audit log riwayat perubahan nomor surat
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `official_letter_number_logs` (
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
        INDEX idx_lookup_old (`old_letter_number`),
        INDEX idx_lookup_new (`new_letter_number`),
        INDEX idx_doc (`module_type`, `document_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// 1.2 Pastikan kolom letter_number & previous_letter_number tersedia di tabel-tabel terkait
try { $pdo->exec("ALTER TABLE `service_requests` ADD COLUMN `letter_number` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `service_requests` ADD COLUMN `previous_letter_number` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `service_requests` ADD COLUMN `letter_number_updated_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}

try { $pdo->exec("ALTER TABLE `official_travel_orders` ADD COLUMN `previous_sppd_number` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `official_travel_orders` ADD COLUMN `letter_number_updated_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}

try { $pdo->exec("ALTER TABLE `staff_leaves` ADD COLUMN `letter_number` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `staff_leaves` ADD COLUMN `previous_letter_number` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `staff_leaves` ADD COLUMN `letter_number_updated_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}

try { $pdo->exec("ALTER TABLE `student_mutations` ADD COLUMN `previous_letter_number` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `student_mutations` ADD COLUMN `previous_letter_no` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `student_mutations` ADD COLUMN `letter_number_updated_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}

try { $pdo->exec("ALTER TABLE `mail_archives` ADD COLUMN `previous_reference_no` VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE `mail_archives` ADD COLUMN `letter_number_updated_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}

$message = "";
$message_type = "";

// -------------------------------------------------------------
// 2. ACTION: PERBARUI / GANTI NOMOR SURAT
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_letter_number') {
    if (!validateCsrfToken()) {
        $message = "Token keamanan tidak valid. Silakan coba kembali.";
        $message_type = "error";
    } else {
        $module_type = trim($_POST['module_type'] ?? '');
        $doc_id = (int)($_POST['doc_id'] ?? 0);
        $current_number = trim($_POST['current_number'] ?? '');
        $new_number = trim($_POST['new_number'] ?? '');
        $change_reason = trim($_POST['change_reason'] ?? '');
        $document_title = trim($_POST['document_title'] ?? 'Dokumen Resmi');
        $recipient_name = trim($_POST['recipient_name'] ?? '-');

        if ($doc_id <= 0 || empty($module_type)) {
            $message = "Parameter dokumen tidak valid.";
            $message_type = "error";
        } elseif (empty($new_number)) {
            $message = "Nomor surat baru tidak boleh kosong.";
            $message_type = "error";
        } elseif ($new_number === $current_number) {
            $message = "Nomor surat baru sama dengan nomor yang saat ini aktif.";
            $message_type = "error";
        } elseif (empty($change_reason)) {
            $message = "Alasan penggantian nomor surat wajib diisi untuk rekam audit kedinasan.";
            $message_type = "error";
        } else {
            $success = false;

            // Update berdasarkan tipe modul
            switch ($module_type) {
                case 'service_request':
                    $stmt = $pdo->prepare("
                        UPDATE service_requests 
                        SET letter_number = ?, previous_letter_number = ?, letter_number_updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmt->execute([$new_number, $current_number, $doc_id]);
                    $success = true;
                    break;

                case 'sppd':
                    $stmt = $pdo->prepare("
                        UPDATE official_travel_orders 
                        SET sppd_number = ?, previous_sppd_number = ?, letter_number_updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmt->execute([$new_number, $current_number, $doc_id]);
                    $success = true;
                    break;

                case 'staff_leave':
                    $stmt = $pdo->prepare("
                        UPDATE staff_leaves 
                        SET letter_number = ?, previous_letter_number = ?, letter_number_updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmt->execute([$new_number, $current_number, $doc_id]);
                    $success = true;
                    break;

                case 'mutation':
                    try {
                        $stmt = $pdo->prepare("
                            UPDATE student_mutations 
                            SET letter_number = ?, previous_letter_number = ?, letter_number_updated_at = NOW() 
                            WHERE id = ?
                        ");
                        $stmt->execute([$new_number, $current_number, $doc_id]);
                    } catch (Exception $e) {
                        $stmt = $pdo->prepare("
                            UPDATE student_mutations 
                            SET letter_number = ?, previous_letter_no = ?, letter_number_updated_at = NOW() 
                            WHERE id = ?
                        ");
                        $stmt->execute([$new_number, $current_number, $doc_id]);
                    }
                    $success = true;
                    break;

                case 'mail_archive':
                    $stmt = $pdo->prepare("
                        UPDATE mail_archives 
                        SET reference_no = ?, previous_reference_no = ?, letter_number_updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $stmt->execute([$new_number, $current_number, $doc_id]);
                    $success = true;
                    break;
            }

            if ($success) {
                // Catat ke official_letter_number_logs untuk menjamin keabsahan nomor lama
                $stmt_log = $pdo->prepare("
                    INSERT INTO official_letter_number_logs 
                    (module_type, document_id, document_title, recipient_name, old_letter_number, new_letter_number, change_reason, changed_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt_log->execute([
                    $module_type, $doc_id, $document_title, $recipient_name, 
                    $current_number, $new_number, $change_reason, $user_id
                ]);

                logActivity($pdo, 'UPDATE_LETTER_NUMBER', "Mengubah nomor dokumen $module_type #$doc_id dari '$current_number' menjadi '$new_number'");
                $message = "Nomor surat berhasil diperbarui menjadi: <strong>" . htmlspecialchars($new_number) . "</strong>. Nomor lama (<strong>" . htmlspecialchars($current_number) . "</strong>) tetap diarsipkan secara sah dan tetap terpercaya saat diverifikasi!";
                $message_type = "success";
            } else {
                $message = "Gagal memperbarui nomor surat. Tipe dokumen tidak dikenal.";
                $message_type = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 3. FILTER & PARAMETER
// -------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$filter_category = trim($_GET['category'] ?? '');
$filter_status = trim($_GET['status_update'] ?? '');
$filter_year = trim($_GET['year'] ?? date('Y'));

// Helper untuk format nomor default jika belum diset kustom
$romans = [1=>'I', 2=>'II', 3=>'III', 4=>'IV', 5=>'V', 6=>'VI', 7=>'VII', 8=>'VIII', 9=>'IX', 10=>'X', 11=>'XI', 12=>'XII'];
$type_codes = [
    'Surat Keterangan Aktif Siswa'               => '421.3/KET-AKTIF',
    'Surat Keterangan Berkelakuan Baik (SKBB)'   => '421.3/SKBB',
    'Surat Keterangan Lulus (SKL) Sementara'     => '421.3/SKL',
    'Surat Keterangan Ranking Paralel & Prestasi Siswa' => '421.3/KET-RANKING',
    'Surat Keterangan Bebas Tanggungan Sekolah' => '421.3/BEBAS-SEKOLAH',
    'Surat Keterangan Pindah / Mutasi Siswa'     => '422.1/MUTASI',
    'Surat Rekomendasi Usulan Bantuan PIP / KIP' => '421.4/REK-PIP',
    'Surat Rekomendasi Beasiswa / Prestasi'      => '421.4/REK',
    'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)' => '421.3/SKPI',
    'Surat Izin Dispensasi Acara / Kegiatan'     => '421.3/DISP',
    'Surat Izin Sakit Siswa'                     => '421.3/IZIN-SAKIT',
    'Surat Undangan / Panggilan Orang Tua Murid' => '005/UND-ORTU',
    'Surat Keterangan Aktif Mengajar Guru'       => '800/KET-MENGAJAR',
    'Surat Keterangan Izin / Cuti Pegawai'       => '800/CUTI-GTK',
    'Surat Perintah Tugas (SPT) Guru / Pegawai' => '800/SPT-GTK',
    'Surat Keputusan (SK) Kepala Sekolah'       => '800/SK-KS',
    'Surat Edaran Resmi Sekolah'                 => '005/EDARAN',
    'Surat Permohonan Kerjasama / Kunjungan Luar' => '005/PERMOHONAN',
    'Berita Acara Serah Terima (BAST) Ijazah / Dokumen' => '421.3/BAST-IJAZAH',
    'Berita Acara Pelaksanaan Asesmen / Ujian (BAP)' => '421.3/BAP-UJIAN',
];

// -------------------------------------------------------------
// 4. AGREGASI SELURUH DOKUMEN DARI SEMUA MODUL
// -------------------------------------------------------------
$all_documents = [];

// 4.1 Layanan Persuratan Siswa & GTK (service_requests - status selesai)
try {
    $stmt_sr = $pdo->query("
        SELECT r.id, r.request_type, r.created_at, r.updated_at, r.letter_number, r.previous_letter_number, r.letter_number_updated_at,
               u.name as recipient_name, u.role as recipient_role, u.nisn
        FROM service_requests r
        JOIN users u ON r.user_id = u.id
        WHERE r.status = 'selesai'
        ORDER BY r.id DESC
    ");
    while ($r = $stmt_sr->fetch()) {
        $c_time = strtotime($r['created_at']);
        $m_num = (int)date('n', $c_time);
        $r_month = $romans[$m_num] ?? date('m', $c_time);
        $y = date('Y', $c_time);
        $prefix = $type_codes[$r['request_type']] ?? '421.3/SRT';
        $def_num = $prefix . "/" . sprintf('%03d', $r['id']) . "/SMA-BBN/" . $r_month . "/" . $y;
        $curr_num = !empty($r['letter_number']) ? $r['letter_number'] : $def_num;

        $all_documents[] = [
            'module_type' => 'service_request',
            'doc_id' => $r['id'],
            'category_label' => 'Layanan Persuratan',
            'category_badge' => 'border-blue-500/30 bg-blue-500/10 text-blue-300',
            'doc_title' => $r['request_type'],
            'recipient_name' => $r['recipient_name'] . ' (' . ucfirst($r['recipient_role']) . ')',
            'current_number' => $curr_num,
            'previous_number' => $r['previous_letter_number'],
            'updated_at' => $r['letter_number_updated_at'],
            'issue_date' => date('Y-m-d', $c_time),
            'print_url' => 'request_print.php?id=' . $r['id'],
            'verify_url' => '../../verify_document.php?doc_num=' . urlencode($curr_num)
        ];
    }
} catch (Exception $e) {}

// 4.2 Surat Perintah Perjalanan Dinas (official_travel_orders)
try {
    $stmt_sppd = $pdo->query("
        SELECT o.id, o.sppd_number, o.previous_sppd_number, o.purpose, o.destination, o.departure_date, o.letter_number_updated_at,
               u.name as recipient_name, u.role as recipient_role
        FROM official_travel_orders o
        JOIN users u ON o.employee_id = u.id
        ORDER BY o.id DESC
    ");
    while ($o = $stmt_sppd->fetch()) {
        $all_documents[] = [
            'module_type' => 'sppd',
            'doc_id' => $o['id'],
            'category_label' => 'SPPD Dinas',
            'category_badge' => 'border-purple-500/30 bg-purple-500/10 text-purple-300',
            'doc_title' => 'SPPD: ' . $o['destination'] . ' - ' . mb_substr($o['purpose'], 0, 45) . '...',
            'recipient_name' => $o['recipient_name'] . ' (' . ucfirst($o['recipient_role']) . ')',
            'current_number' => $o['sppd_number'],
            'previous_number' => $o['previous_sppd_number'],
            'updated_at' => $o['letter_number_updated_at'],
            'issue_date' => $o['departure_date'],
            'print_url' => 'sppd_print.php?id=' . $o['id'],
            'verify_url' => '../../verify_document.php?doc_num=' . urlencode($o['sppd_number'])
        ];
    }
} catch (Exception $e) {}

// 4.3 Surat Izin Cuti Pegawai (staff_leaves - status disetujui)
try {
    $stmt_l = $pdo->query("
        SELECT l.id, l.leave_type, l.start_date, l.letter_number, l.previous_letter_number, l.letter_number_updated_at,
               u.name as recipient_name, u.role as recipient_role
        FROM staff_leaves l
        JOIN users u ON l.user_id = u.id
        WHERE l.status = 'disetujui'
        ORDER BY l.id DESC
    ");
    while ($l = $stmt_l->fetch()) {
        $def_leave_num = sprintf("800/%03d/CUTI/%s/%s", $l['id'], date('m', strtotime($l['start_date'])), date('Y', strtotime($l['start_date'])));
        $curr_num = !empty($l['letter_number']) ? $l['letter_number'] : $def_leave_num;

        $all_documents[] = [
            'module_type' => 'staff_leave',
            'doc_id' => $l['id'],
            'category_label' => 'Cuti Pegawai',
            'category_badge' => 'border-amber-500/30 bg-amber-500/10 text-amber-300',
            'doc_title' => 'Surat Izin Cuti ' . ucfirst($l['leave_type']),
            'recipient_name' => $l['recipient_name'] . ' (' . ucfirst($l['recipient_role']) . ')',
            'current_number' => $curr_num,
            'previous_number' => $l['previous_letter_number'],
            'updated_at' => $l['letter_number_updated_at'],
            'issue_date' => $l['start_date'],
            'print_url' => '../presensi/staff_leave_print.php?id=' . $l['id'],
            'verify_url' => '../../verify_document.php?doc_num=' . urlencode($curr_num)
        ];
    }
} catch (Exception $e) {}

// 4.4 Mutasi Siswa (student_mutations)
try {
    $stmt_mut = $pdo->query("
        SELECT m.*
        FROM student_mutations m
        ORDER BY m.id DESC
    ");
    while ($m = $stmt_mut->fetch()) {
        $all_documents[] = [
            'module_type' => 'mutation',
            'doc_id' => $m['id'],
            'category_label' => 'Mutasi Siswa',
            'category_badge' => 'border-teal-500/30 bg-teal-500/10 text-teal-300',
            'doc_title' => ($m['mutation_type'] === 'keluar' ? 'SK Pindah Sekolah (Keluar)' : 'SK Diterima Mutasi (Masuk)') . ' - ' . ($m['school_partner'] ?? ''),
            'recipient_name' => $m['student_name'] . ' (Siswa)',
            'current_number' => $m['letter_number'],
            'previous_number' => $m['previous_letter_number'] ?? ($m['previous_letter_no'] ?? null),
            'updated_at' => $m['letter_number_updated_at'] ?? null,
            'issue_date' => $m['mutation_date'],
            'print_url' => '../admin/student_mutation_print.php?id=' . $m['id'],
            'verify_url' => '../../verify_document.php?doc_num=' . urlencode($m['letter_number'])
        ];
    }
} catch (Exception $e) {}

// 4.5 Buku Agenda Persuratan (mail_archives - surat keluar)
try {
    $stmt_arc = $pdo->query("
        SELECT a.id, a.mail_type, a.reference_no, a.previous_reference_no, a.subject, a.sender_or_recipient, a.mail_date, a.letter_number_updated_at
        FROM mail_archives a
        WHERE a.mail_type = 'keluar'
        ORDER BY a.id DESC
    ");
    while ($a = $stmt_arc->fetch()) {
        $all_documents[] = [
            'module_type' => 'mail_archive',
            'doc_id' => $a['id'],
            'category_label' => 'Agenda Surat Keluar',
            'category_badge' => 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300',
            'doc_title' => $a['subject'],
            'recipient_name' => $a['sender_or_recipient'] . ' (Tujuan)',
            'current_number' => $a['reference_no'],
            'previous_number' => $a['previous_reference_no'],
            'updated_at' => $a['letter_number_updated_at'],
            'issue_date' => $a['mail_date'],
            'print_url' => 'expedition_print.php?id=' . $a['id'],
            'verify_url' => '../../verify_document.php?doc_num=' . urlencode($a['reference_no'])
        ];
    }
} catch (Exception $e) {}

// Hitung Statistik KPI
$stats = [
    'total' => count($all_documents),
    'service_request' => 0,
    'sppd' => 0,
    'staff_leave' => 0,
    'mutation' => 0,
    'mail_archive' => 0,
    'updated_count' => 0
];
foreach ($all_documents as $doc) {
    if (isset($stats[$doc['module_type']])) {
        $stats[$doc['module_type']]++;
    }
    if (!empty($doc['previous_number'])) {
        $stats['updated_count']++;
    }
}

// Filter koleksi berdasarkan input pencarian dan filter
$filtered_documents = [];
foreach ($all_documents as $doc) {
    // Filter Kategori
    if ($filter_category !== '' && $doc['module_type'] !== $filter_category) {
        continue;
    }
    // Filter Status Update
    if ($filter_status === 'updated' && empty($doc['previous_number'])) {
        continue;
    }
    if ($filter_status === 'original' && !empty($doc['previous_number'])) {
        continue;
    }
    // Filter Tahun
    if ($filter_year !== '' && date('Y', strtotime($doc['issue_date'])) !== $filter_year) {
        continue;
    }
    // Filter Search
    if ($search !== '') {
        $s = mb_strtolower($search);
        $m1 = str_contains(mb_strtolower($doc['current_number']), $s);
        $m2 = str_contains(mb_strtolower((string)$doc['previous_number']), $s);
        $m3 = str_contains(mb_strtolower($doc['doc_title']), $s);
        $m4 = str_contains(mb_strtolower($doc['recipient_name']), $s);
        if (!$m1 && !$m2 && !$m3 && !$m4) {
            continue;
        }
    }
    $filtered_documents[] = $doc;
}

// Urutkan berdasarkan tanggal terbit DESC
usort($filtered_documents, function($a, $b) {
    return strtotime($b['issue_date']) - strtotime($a['issue_date']);
});

// Ambil 15 riwayat log terbaru untuk modal audit log
$recent_logs = $pdo->query("
    SELECT l.*, u.name as admin_name 
    FROM official_letter_number_logs l
    LEFT JOIN users u ON l.changed_by = u.id
    ORDER BY l.id DESC LIMIT 20
")->fetchAll();

$page_title = "Buku Register & Manajemen Nomor Surat";
require_once __DIR__ . "/../includes/header.php";
?>

<div class="p-6 space-y-6">
    <!-- Breadcrumb & Header -->
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-sm text-slate-400 mb-1">
                <a href="../index.php" class="hover:text-blue-400">Dashboard</a>
                <span>/</span>
                <span class="text-slate-300 font-medium">Layanan Administrasi</span>
                <span>/</span>
                <span class="text-white font-semibold">Register Nomor Surat Terpadu</span>
            </div>
            <h1 class="text-2xl font-bold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-stamp text-amber-400"></i> Buku Register & Manajemen Nomor Surat Resmi
            </h1>
            <p class="text-sm text-slate-400 mt-1">
                Satu pintu pengelolaan, kustomisasi nomor surat, audit nomor lama, dan pelacakan keabsahan tanda tangan elektronik (TTE).
            </p>
        </div>

        <div class="flex items-center gap-2">
            <button onclick="openModal('modalAuditLog')" class="px-4 py-2.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 text-slate-200 text-xs font-semibold flex items-center gap-2 transition">
                <i class="fa-solid fa-clock-rotate-left text-amber-400"></i> Histori Perubahan (<?= $stats['updated_count'] ?>)
            </button>
            <a href="archives.php" class="px-4 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold flex items-center gap-2 shadow-lg shadow-blue-500/20 transition">
                <i class="fa-solid fa-box-archive"></i> Agenda Surat Masuk/Keluar
            </a>
        </div>
    </div>

    <!-- Alert Messages -->
    <?php if (!empty($message)): ?>
        <div class="p-4 rounded-2xl <?= $message_type === 'success' ? 'bg-emerald-500/10 text-emerald-300 border border-emerald-500/30' : 'bg-rose-500/10 text-rose-300 border border-rose-500/30' ?> flex items-center justify-between">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?> text-lg"></i>
                <span class="text-sm font-medium"><?= $message ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
    <?php endif; ?>

    <!-- KPI Summary Cards -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <div class="bg-slate-900/60 p-4 rounded-2xl border border-white/10">
            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Terbit</p>
            <h3 class="text-2xl font-black text-white mt-1"><?= number_format($stats['total']) ?></h3>
            <p class="text-[10px] text-slate-500 mt-0.5">Semua Dokumen</p>
        </div>
        <div class="bg-slate-900/60 p-4 rounded-2xl border border-blue-500/20">
            <p class="text-[10px] font-bold uppercase tracking-wider text-blue-400">Layanan Siswa/GTK</p>
            <h3 class="text-2xl font-black text-blue-300 mt-1"><?= number_format($stats['service_request']) ?></h3>
            <p class="text-[10px] text-slate-500 mt-0.5">SK Aktif, SKBB, SKL</p>
        </div>
        <div class="bg-slate-900/60 p-4 rounded-2xl border border-purple-500/20">
            <p class="text-[10px] font-bold uppercase tracking-wider text-purple-400">SPPD Dinas</p>
            <h3 class="text-2xl font-black text-purple-300 mt-1"><?= number_format($stats['sppd']) ?></h3>
            <p class="text-[10px] text-slate-500 mt-0.5">Surat Tugas & Visum</p>
        </div>
        <div class="bg-slate-900/60 p-4 rounded-2xl border border-amber-500/20">
            <p class="text-[10px] font-bold uppercase tracking-wider text-amber-400">Cuti Pegawai</p>
            <h3 class="text-2xl font-black text-amber-300 mt-1"><?= number_format($stats['staff_leave']) ?></h3>
            <p class="text-[10px] text-slate-500 mt-0.5">Izin Resmi BKN</p>
        </div>
        <div class="bg-slate-900/60 p-4 rounded-2xl border border-teal-500/20">
            <p class="text-[10px] font-bold uppercase tracking-wider text-teal-400">Mutasi Siswa</p>
            <h3 class="text-2xl font-black text-teal-300 mt-1"><?= number_format($stats['mutation']) ?></h3>
            <p class="text-[10px] text-slate-500 mt-0.5">Pindah Masuk & Keluar</p>
        </div>
        <div class="bg-slate-900/60 p-4 rounded-2xl border border-emerald-500/20">
            <p class="text-[10px] font-bold uppercase tracking-wider text-emerald-400">Pernah Diperbarui</p>
            <h3 class="text-2xl font-black text-emerald-300 mt-1"><?= number_format($stats['updated_count']) ?></h3>
            <p class="text-[10px] text-emerald-400/80 mt-0.5 font-semibold">Tetap Sah & Terpercaya</p>
        </div>
    </div>

    <!-- Filter & Toolbar -->
    <div class="bg-slate-900/60 p-4 rounded-2xl border border-white/10">
        <form method="GET" class="flex flex-col md:flex-row gap-3">
            <div class="flex-1 relative">
                <i class="fa-solid fa-search absolute left-3.5 top-3 text-slate-500 text-xs"></i>
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Cari nomor aktif, nomor lama, nama siswa/guru, perihal surat..." class="w-full pl-9 pr-4 py-2 text-xs rounded-xl border border-white/10 bg-slate-950 text-white outline-none focus:border-blue-500">
            </div>
            <div class="w-full md:w-52">
                <select name="category" class="w-full px-3 py-2 text-xs rounded-xl border border-white/10 bg-slate-950 text-white outline-none focus:border-blue-500">
                    <option value="">-- Semua Kategori Dokumen --</option>
                    <option value="service_request" <?= $filter_category === 'service_request' ? 'selected' : '' ?>>Layanan Siswa & GTK</option>
                    <option value="sppd" <?= $filter_category === 'sppd' ? 'selected' : '' ?>>SPPD & Perjalanan Dinas</option>
                    <option value="staff_leave" <?= $filter_category === 'staff_leave' ? 'selected' : '' ?>>Surat Izin Cuti Pegawai</option>
                    <option value="mutation" <?= $filter_category === 'mutation' ? 'selected' : '' ?>>Mutasi Siswa (In/Out)</option>
                    <option value="mail_archive" <?= $filter_category === 'mail_archive' ? 'selected' : '' ?>>Agenda Surat Keluar</option>
                </select>
            </div>
            <div class="w-full md:w-48">
                <select name="status_update" class="w-full px-3 py-2 text-xs rounded-xl border border-white/10 bg-slate-950 text-white outline-none focus:border-blue-500">
                    <option value="">-- Status Riwayat Nomor --</option>
                    <option value="updated" <?= $filter_status === 'updated' ? 'selected' : '' ?>>🟡 Pernah Diperbarui Saja</option>
                    <option value="original" <?= $filter_status === 'original' ? 'selected' : '' ?>>🟢 Nomor Asli Bawaan</option>
                </select>
            </div>
            <div class="w-full md:w-32">
                <select name="year" class="w-full px-3 py-2 text-xs rounded-xl border border-white/10 bg-slate-950 text-white outline-none focus:border-blue-500">
                    <?php for ($y = date('Y') + 1; $y >= 2022; $y--): ?>
                        <option value="<?= $y ?>" <?= (string)$filter_year === (string)$y ? 'selected' : '' ?>>Tahun <?= $y ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-500 text-white rounded-xl text-xs font-semibold transition cursor-pointer flex items-center justify-center gap-1.5">
                <i class="fa-solid fa-filter"></i> Saring
            </button>
            <?php if ($search || $filter_category || $filter_status || $filter_year !== date('Y')): ?>
                <a href="letter_registry.php" class="px-3 py-2 bg-white/5 hover:bg-white/10 text-slate-300 rounded-xl text-xs font-semibold flex items-center justify-center transition" title="Reset Filter">
                    <i class="fa-solid fa-xmark"></i>
                </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Tabel Register Terpadu Seluruh Nomor Surat -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/60 overflow-hidden shadow-xl">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs text-slate-300">
                <thead class="bg-white/5 border-b border-white/10 text-slate-400 font-bold uppercase tracking-wider text-[11px]">
                    <tr>
                        <th class="px-5 py-4">Kategori & Dokumen</th>
                        <th class="px-5 py-4">Penerima / Pemohon</th>
                        <th class="px-5 py-4">Nomor Surat Aktif Saat Ini</th>
                        <th class="px-5 py-4">Riwayat Nomor Lama</th>
                        <th class="px-5 py-4">Tgl Terbit</th>
                        <th class="px-5 py-4 text-right">Kelola Nomor & Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($filtered_documents)): ?>
                        <tr>
                            <td colspan="6" class="px-5 py-12 text-center text-slate-500">
                                <i class="fa-solid fa-folder-open text-3xl mb-2 text-slate-600"></i>
                                <p>Tidak ada dokumen resmi yang cocok dengan kriteria pencarian.</p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($filtered_documents as $doc): ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="px-5 py-3.5 max-w-xs">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-bold border mb-1 <?= $doc['category_badge'] ?>">
                                        <?= htmlspecialchars($doc['category_label']) ?>
                                    </span>
                                    <div class="font-bold text-white text-xs line-clamp-2"><?= htmlspecialchars($doc['doc_title']) ?></div>
                                    <span class="text-[10px] text-slate-500 font-mono">ID: <?= strtoupper($doc['module_type']) ?> #<?= $doc['doc_id'] ?></span>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="font-semibold text-slate-200"><?= htmlspecialchars($doc['recipient_name']) ?></div>
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5 bg-slate-950 px-2.5 py-1 rounded-lg border border-white/10">
                                        <span class="font-mono text-xs font-bold text-emerald-400"><?= htmlspecialchars($doc['current_number']) ?></span>
                                        <button onclick="copyToClipboard('<?= addslashes(htmlspecialchars($doc['current_number'])) ?>')" class="text-slate-500 hover:text-white text-[11px] cursor-pointer" title="Salin Nomor">
                                            <i class="fa-regular fa-copy"></i>
                                        </button>
                                    </div>
                                    <?php if (!empty($doc['updated_at'])): ?>
                                        <div class="text-[10px] text-amber-400/80 mt-1 flex items-center gap-1">
                                            <i class="fa-solid fa-pen-to-square text-[9px]"></i> Diperbarui: <?= date('d/m/Y H:i', strtotime($doc['updated_at'])) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5">
                                    <?php if (!empty($doc['previous_number'])): ?>
                                        <div class="p-2 rounded-xl bg-amber-500/10 border border-amber-500/20 text-[11px]">
                                            <div class="font-mono text-amber-300 font-bold flex items-center gap-1">
                                                <i class="fa-solid fa-history text-[10px]"></i> <?= htmlspecialchars($doc['previous_number']) ?>
                                            </div>
                                            <div class="text-[10px] text-emerald-400 mt-0.5 font-semibold flex items-center gap-1">
                                                <i class="fa-solid fa-shield-check text-[9px]"></i> Tetap Sah & Terverifikasi
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-[11px] text-slate-500 italic">Nomor asli (belum pernah diubah)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap text-slate-400">
                                    <?= date('d M Y', strtotime($doc['issue_date'])) ?>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <div class="flex items-center justify-end gap-1.5">
                                        <!-- Tombol Edit Nomor Surat -->
                                        <button onclick='openEditNumberModal(<?= json_encode($doc) ?>)' 
                                                class="px-2.5 py-1.5 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/30 text-amber-300 font-semibold text-xs transition flex items-center gap-1 cursor-pointer" 
                                                title="Ganti / Perbarui Nomor Surat Dokumen Ini">
                                            <i class="fa-solid fa-pen-fancy"></i> Ganti Nomor
                                        </button>
                                        <!-- Tombol Cetak Dokumen -->
                                        <a href="<?= htmlspecialchars($doc['print_url']) ?>" target="_blank" 
                                           class="px-2.5 py-1.5 rounded-lg bg-blue-500/15 hover:bg-blue-500/25 border border-blue-500/30 text-blue-300 font-semibold text-xs transition flex items-center gap-1" 
                                           title="Cetak Format Lembar Dokumen">
                                            <i class="fa-solid fa-print"></i>
                                        </a>
                                        <!-- Tombol Cek Validasi Publik (TTE) -->
                                        <a href="<?= htmlspecialchars($doc['verify_url']) ?>" target="_blank" 
                                           class="px-2.5 py-1.5 rounded-lg bg-emerald-500/15 hover:bg-emerald-500/25 border border-emerald-500/30 text-emerald-300 font-semibold text-xs transition flex items-center gap-1" 
                                           title="Cek Halaman Verifikasi Keaslian / QR TTE">
                                            <i class="fa-solid fa-qrcode"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: GANTI / PERBARUI NOMOR SURAT RESMI -->
<!-- ========================================================= -->
<div id="modalEditNumber" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-5">
            <div>
                <h3 class="text-lg font-bold text-white flex items-center gap-2">
                    <i class="fa-solid fa-stamp text-amber-400"></i> Perbarui Nomor Surat Resmi
                </h3>
                <p class="text-xs text-slate-400 mt-0.5">Penyesuaian nomor buku agenda fisik, revisi dinas, atau format khusus</p>
            </div>
            <button onclick="closeModal('modalEditNumber')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_letter_number">
            <input type="hidden" id="editModuleType" name="module_type">
            <input type="hidden" id="editDocId" name="doc_id">
            <input type="hidden" id="editCurrentNumberHidden" name="current_number">
            <input type="hidden" id="editDocTitleHidden" name="document_title">
            <input type="hidden" id="editRecipientHidden" name="recipient_name">

            <div class="p-3.5 rounded-2xl bg-slate-950 border border-white/5 space-y-1">
                <div class="text-[11px] text-slate-400">Dokumen Terkait:</div>
                <div id="editDocTitleDisplay" class="font-bold text-white text-xs"></div>
                <div id="editRecipientDisplay" class="text-xs text-slate-300"></div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-400">Nomor Surat Aktif Saat Ini</label>
                <div id="editCurrentNumberDisplay" class="font-mono text-xs font-bold text-emerald-400 bg-slate-950 p-2.5 rounded-xl border border-white/10"></div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300">Nomor Surat Baru yang Dikehendaki *</label>
                <input type="text" id="editNewNumber" name="new_number" required placeholder="Contoh: 421.3/045/SMA/XI/2026" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm font-mono text-white outline-none focus:border-amber-400">
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300">Alasan Perubahan / Catatan Tata Usaha *</label>
                <textarea name="change_reason" required rows="2" placeholder="Contoh: Penomoran ulang sesuai buku register fisik TU, koreksi salah ketik tanggal..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-xs text-white outline-none focus:border-amber-400"></textarea>
            </div>

            <!-- Callout Jaminan Keabsahan Nomor Lama -->
            <div class="p-3 rounded-2xl bg-blue-500/10 border border-blue-500/20 text-xs text-blue-200 space-y-1">
                <div class="font-bold flex items-center gap-1.5 text-blue-300">
                    <i class="fa-solid fa-shield-check"></i> Jaminan Validitas & Keabsahan Terpadu:
                </div>
                <p class="text-[11px] leading-relaxed text-blue-200/90">
                    Nomor surat lama tidak akan terhapus. Sistem otomatis mencatatnya ke dalam pangkalan data histori audit. Siapapun yang memindai QR Code atau mencari menggunakan nomor lama tetap akan terverifikasi <strong>SAH & RESMI</strong> dengan catatan nomor telah diperbarui ke nomor baru ini.
                </p>
            </div>

            <div class="flex justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="closeModal('modalEditNumber')" class="px-4 py-2 bg-white/5 hover:bg-white/10 text-slate-300 rounded-xl text-xs font-semibold transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="px-5 py-2 bg-amber-500 hover:bg-amber-400 text-slate-950 rounded-xl text-xs font-bold transition shadow-lg shadow-amber-500/20 flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-save"></i> Simpan & Perbarui Nomor
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: HISTORI AUDIT LOG PERUBAHAN NOMOR SURAT -->
<!-- ========================================================= -->
<div id="modalAuditLog" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-3xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-5">
            <div>
                <h3 class="text-lg font-bold text-white flex items-center gap-2">
                    <i class="fa-solid fa-clock-rotate-left text-amber-400"></i> Pangkalan Data Histori & Audit Nomor Surat
                </h3>
                <p class="text-xs text-slate-400 mt-0.5">Seluruh nomor surat lama tetap terlacak, terverifikasi sah, dan tidak hilang</p>
            </div>
            <button onclick="closeModal('modalAuditLog')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="space-y-3">
            <?php if (empty($recent_logs)): ?>
                <div class="p-8 text-center text-slate-500 text-xs rounded-2xl bg-slate-950 border border-white/5">
                    Belum ada riwayat penggantian nomor surat yang tercatat.
                </div>
            <?php else: ?>
                <?php foreach ($recent_logs as $lg): ?>
                    <div class="p-3.5 rounded-2xl bg-slate-950 border border-white/5 space-y-2">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                            <span class="font-bold text-white"><?= htmlspecialchars($lg['document_title']) ?></span>
                            <span class="text-[10px] text-slate-500 font-mono"><?= date('d M Y, H:i', strtotime($lg['changed_at'])) ?> WIB</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 text-xs font-mono">
                            <span class="px-2 py-0.5 rounded bg-rose-500/10 text-rose-300 border border-rose-500/20" title="Nomor Lama (Tetap Sah)">
                                <i class="fa-solid fa-arrow-left text-[9px] mr-1"></i> <?= htmlspecialchars($lg['old_letter_number']) ?>
                            </span>
                            <span class="text-slate-500">→</span>
                            <span class="px-2 py-0.5 rounded bg-emerald-500/10 text-emerald-300 border border-emerald-500/20" title="Nomor Aktif Baru">
                                <i class="fa-solid fa-arrow-right text-[9px] mr-1"></i> <?= htmlspecialchars($lg['new_letter_number']) ?>
                            </span>
                        </div>
                        <div class="text-[11px] text-slate-400 bg-white/[0.02] p-2 rounded-xl border border-white/5">
                            <span class="text-slate-500 font-semibold">Alasan:</span> <?= htmlspecialchars($lg['change_reason'] ?: 'Penyesuaian tata usaha') ?>
                            <span class="text-slate-500 ml-2">• Oleh: <?= htmlspecialchars($lg['admin_name'] ?? 'Petugas TU') ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function openModal(id) {
    document.getElementById(id).classList.remove('hidden');
}
function closeModal(id) {
    document.getElementById(id).classList.add('hidden');
}

function openEditNumberModal(doc) {
    document.getElementById('editModuleType').value = doc.module_type;
    document.getElementById('editDocId').value = doc.doc_id;
    document.getElementById('editCurrentNumberHidden').value = doc.current_number;
    document.getElementById('editDocTitleHidden').value = doc.doc_title;
    document.getElementById('editRecipientHidden').value = doc.recipient_name;

    document.getElementById('editDocTitleDisplay').innerText = doc.doc_title;
    document.getElementById('editRecipientDisplay').innerText = 'Penerima / Subjek: ' + doc.recipient_name;
    document.getElementById('editCurrentNumberDisplay').innerText = doc.current_number;
    document.getElementById('editNewNumber').value = doc.current_number;

    openModal('modalEditNumber');
}

function copyToClipboard(text) {
    navigator.clipboard.writeText(text).then(function() {
        alert('Nomor surat berhasil disalin: ' + text);
    });
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
