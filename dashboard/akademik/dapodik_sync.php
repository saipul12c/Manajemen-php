<?php
/**
 * Sinkronisasi Dapodik & Ekspor E-Rapor Kemendikbud
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'staf', 'guru']);

$user_role = $_SESSION['user_role'] ?? 'guru';
$page_title = __t('dapodik_sync');
$message = '';
$message_type = 'success';

// Handle Export CSV (Dapodik Siswa, GTK, Rombel, atau E-Rapor Nilai)
if (isset($_GET['export'])) {
    $type = $_GET['export'];
    $filename = 'export_' . $type . '_' . date('Ymd_His') . '.csv';

    if ($type === 'dapodik_siswa') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['Nama', 'NISN', 'NIPD/NIS', 'Email', 'Rombel', 'No HP', 'Alamat', 'Status']);
        $rows = $pdo->query("
            SELECT u.name, u.nisn, u.email, c.name AS class_name, u.phone, u.address, u.status
            FROM users u
            LEFT JOIN classes c ON u.class_id = c.id
            WHERE u.role = 'siswa'
            ORDER BY c.name ASC, u.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            fputcsv($out, array_map('sanitizeCsvCell', [$r['name'], $r['nisn'] ?? '', $r['nisn'] ?? '', $r['email'], $r['class_name'] ?? '-', $r['phone'] ?? '', $r['address'] ?? '', $r['status']]));
        }
        fclose($out);
        exit;
    }

    if ($type === 'dapodik_gtk') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['Nama Lengkap', 'NIP', 'Gelar', 'Email', 'Jabatan/Role', 'No HP', 'Status']);
        $rows = $pdo->query("SELECT name, nip, title_degree, email, role, phone, status FROM users WHERE role IN ('guru', 'staf') ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            fputcsv($out, array_map('sanitizeCsvCell', [$r['name'], $r['nip'] ?? '', $r['title_degree'] ?? '', $r['email'], strtoupper($r['role']), $r['phone'] ?? '', $r['status']]));
        }
        fclose($out);
        exit;
    }

    if ($type === 'erapor_nilai') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['NISN', 'Nama Siswa', 'Rombel', 'Mata Pelajaran', 'Rata-rata Tugas', 'Rata-rata Ujian', 'Nilai Akhir Rapor', 'Predikat']);
        $sql = "
            SELECT u.id AS student_id, u.nisn, u.name AS student_name, c.name AS class_name,
                   COALESCE(a.subject, e.subject) AS subject,
                   ROUND(AVG(asub.score), 2) AS avg_task,
                   ROUND(AVG(esub.score), 2) AS avg_exam
            FROM users u
            LEFT JOIN classes c ON u.class_id = c.id
            LEFT JOIN assignment_submissions asub ON asub.student_id = u.id AND asub.score IS NOT NULL
            LEFT JOIN assignments a ON a.id = asub.assignment_id
            LEFT JOIN exam_submissions esub ON esub.student_id = u.id AND esub.score IS NOT NULL
            LEFT JOIN exams e ON e.id = esub.exam_id
            WHERE u.role = 'siswa' AND (a.subject IS NOT NULL OR e.subject IS NOT NULL)
            GROUP BY u.id, COALESCE(a.subject, e.subject)
            ORDER BY c.name, u.name
        ";
        try {
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $t = (float)($r['avg_task'] ?? 0);
                $ex = (float)($r['avg_exam'] ?? 0);
                $final = ($t > 0 && $ex > 0) ? round(($t + $ex) / 2, 1) : max($t, $ex);
                $pred = $final >= 90 ? 'A' : ($final >= 80 ? 'B' : ($final >= 70 ? 'C' : 'D'));
                fputcsv($out, array_map('sanitizeCsvCell', [$r['nisn'] ?? '-', $r['student_name'], $r['class_name'] ?? '-', $r['subject'], $t, $ex, $final, $pred]));
            }
        } catch (Throwable $e) {}
        fclose($out);
        exit;
    }
}

// Handle Import CSV Dapodik Siswa
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_dapodik'])) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        $message_type = 'error';
    } elseif (!in_array($user_role, ['administrator', 'staf'], true)) {
        $message = 'Hanya Administrator atau Staf TU yang dapat melakukan impor data Dapodik.';
        $message_type = 'error';
    } elseif (!empty($_FILES['csv_file']['tmp_name'])) {
        $ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            $message = 'Format berkas harus berupa CSV (.csv).';
            $message_type = 'error';
        } else {
            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            $header = fgetcsv($handle);
            $inserted = 0;
            $skipped = 0;
            $defaultPass = password_hash('Siswa123!', PASSWORD_DEFAULT);

            $classesMap = [];
            foreach ($pdo->query("SELECT id, name FROM classes")->fetchAll() as $cl) {
                $classesMap[strtolower(trim($cl['name']))] = (int)$cl['id'];
            }

            $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? OR (nisn IS NOT NULL AND nisn = ? AND nisn != '') LIMIT 1");
            $stmtIns = $pdo->prepare("INSERT INTO users (name, email, password, role, nisn, class_id, phone, address, status) VALUES (?, ?, ?, 'siswa', ?, ?, ?, ?, 'aktif')");

            while (($row = fgetcsv($handle)) !== false) {
                $name = trim($row[0] ?? '');
                $nisn = trim($row[1] ?? '');
                $email = trim($row[3] ?? '');
                $className = strtolower(trim($row[4] ?? ''));
                $phone = trim($row[5] ?? '');
                $address = trim($row[6] ?? '');
                if ($name === '' || $email === '') {
                    $skipped++;
                    continue;
                }
                $stmtCheck->execute([$email, $nisn]);
                if ($stmtCheck->fetch()) {
                    $skipped++;
                    continue;
                }
                $classId = $classesMap[$className] ?? null;
                $stmtIns->execute([$name, $email, $defaultPass, $nisn ?: null, $classId, $phone ?: null, $address ?: null]);
                $inserted++;
            }
            fclose($handle);
            logActivity($pdo, 'DAPODIK_IMPORT', "Impor CSV Dapodik Siswa: $inserted berhasil, $skipped dilewati.");
            $message = "Sinkronisasi selesai: $inserted siswa baru ditambahkan, $skipped baris dilewati (duplikat/tidak valid).";
        }
    }
}

$stats = [
    'siswa' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'siswa'")->fetchColumn(),
    'gtk'   => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('guru','staf')")->fetchColumn(),
    'rombel'=> (int)$pdo->query("SELECT COUNT(*) FROM classes")->fetchColumn(),
];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm font-medium <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div>
                <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                    <i class="fa-solid fa-arrows-rotate text-cyan-400"></i>
                    Sinkronisasi Dapodik & Ekspor E-Rapor Kemendikbud
                </h1>
                <p class="text-xs text-slate-400 mt-1">Ekspor/impor data Peserta Didik, GTK, Rombel, serta leger nilai siap unggah ke E-Rapor Dinas.</p>
            </div>
            <div class="flex flex-wrap gap-2 text-xs">
                <span class="px-3 py-1.5 rounded-xl bg-blue-500/15 text-blue-300 border border-blue-500/20 font-bold"><?= $stats['siswa'] ?> Siswa</span>
                <span class="px-3 py-1.5 rounded-xl bg-amber-500/15 text-amber-300 border border-amber-500/20 font-bold"><?= $stats['gtk'] ?> GTK</span>
                <span class="px-3 py-1.5 rounded-xl bg-emerald-500/15 text-emerald-300 border border-emerald-500/20 font-bold"><?= $stats['rombel'] ?> Rombel</span>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="h-10 w-10 rounded-xl bg-blue-500/20 text-blue-400 flex items-center justify-center"><i class="fa-solid fa-user-graduate"></i></div>
            <h3 class="text-sm font-bold text-white">Ekspor Data Siswa (Dapodik)</h3>
            <p class="text-xs text-slate-400">Unduh format CSV standar berisi Nama, NISN, Email, Rombel, No HP, dan Status Aktif.</p>
            <a href="?export=dapodik_siswa" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-download"></i> Unduh CSV Siswa
            </a>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="h-10 w-10 rounded-xl bg-amber-500/20 text-amber-400 flex items-center justify-center"><i class="fa-solid fa-chalkboard-user"></i></div>
            <h3 class="text-sm font-bold text-white">Ekspor Data GTK (Guru & TU)</h3>
            <p class="text-xs text-slate-400">Unduh data Pendidik & Tenaga Kependidikan lengkap dengan NIP dan gelar akademik.</p>
            <a href="?export=dapodik_gtk" class="inline-flex items-center gap-2 rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-download"></i> Unduh CSV GTK
            </a>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="h-10 w-10 rounded-xl bg-emerald-500/20 text-emerald-400 flex items-center justify-center"><i class="fa-solid fa-award"></i></div>
            <h3 class="text-sm font-bold text-white">Ekspor Nilai E-Rapor</h3>
            <p class="text-xs text-slate-400">Agregasi otomatis nilai tugas & ujian CBT menjadi leger nilai akhir siap impor ke E-Rapor.</p>
            <a href="?export=erapor_nilai" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-file-csv"></i> Unduh CSV E-Rapor
            </a>
        </div>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <h3 class="text-sm font-bold text-white mb-2 flex items-center gap-2">
            <i class="fa-solid fa-file-import text-cyan-400"></i> Impor Data Siswa dari CSV Dapodik
        </h3>
        <p class="text-xs text-slate-400 mb-4">Gunakan format kolom yang sama dengan hasil ekspor CSV Siswa (Kolom: Nama, NISN, NIPD, Email, Rombel, No HP, Alamat). Password bawaan siswa baru: <code class="text-cyan-300">Siswa123!</code></p>
        <form method="POST" enctype="multipart/form-data" class="flex flex-col sm:flex-row items-start sm:items-center gap-3">
            <?= csrfField() ?>
            <input type="file" name="csv_file" accept=".csv" required class="text-xs text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:bg-slate-800 file:text-white hover:file:bg-slate-700">
            <button type="submit" name="import_dapodik" value="1" class="rounded-xl bg-cyan-600 hover:bg-cyan-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-upload mr-1.5"></i> Mulai Impor CSV
            </button>
        </form>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
