<?php
/**
 * Sinkronisasi Dapodik & Ekspor E-Rapor Kemendikbud
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'staf', 'guru']);
requireStaffCapability('academic.mass');

$user_role = $_SESSION['user_role'] ?? 'guru';
$page_title = __t('dapodik_sync');
$message = $_SESSION['dapodik_sync_flash'] ?? '';
unset($_SESSION['dapodik_sync_flash']);
$message_type = 'success';
$dbOffline = function_exists('isDbConnected') && !isDbConnected();

// Handle Export CSV (Dapodik Siswa, GTK, Rombel, atau E-Rapor Nilai)
if (isset($_GET['export'])) {
    if ($dbOffline) {
        http_response_code(503);
        exit(__t('akademik.dapodik_sync.database_sekolah_tidak_tersedia_ekspor', 'Database sekolah tidak tersedia. Ekspor dibatalkan.'));
    }
    $type = $_GET['export'];
    $filename = 'export_' . $type . '_' . date('Ymd_His') . '.csv';

    if ($type === 'dapodik_siswa') {
        $syncRunId = startIntegrationSyncRun($pdo, 'dapodik_csv_students', 'export', (int)$_SESSION['user_id']);
        try {
            $rows = $pdo->query("
                SELECT u.name, u.nisn, u.email, c.name AS class_name, u.phone, u.address, u.status
                FROM users u
                LEFT JOIN classes c ON u.class_id = c.id
                WHERE u.role = 'siswa'
                ORDER BY c.name ASC, u.name ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
            finishIntegrationSyncRun($pdo, $syncRunId, 'succeeded', count($rows), 0, 0, 0);
        } catch (Throwable $e) {
            finishIntegrationSyncRun($pdo, $syncRunId, 'failed', 0, 0, 0, 0, $e->getMessage());
            error_log('Dapodik student CSV export failed: ' . $e->getMessage());
            http_response_code(500);
            exit(__t('akademik.dapodik_sync.ekspor_csv_gagal_periksa_pemantauan', 'Ekspor CSV gagal. Periksa pemantauan sinkronisasi.'));
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, [__t('akademik.dapodik_sync.nama', 'Nama'), 'NISN', 'NIPD/NIS', 'Email', __t('akademik.dapodik_sync.rombel', 'Rombel'), __t('akademik.dapodik_sync.no_hp', 'No HP'), __t('akademik.dapodik_sync.alamat', 'Alamat'), __t('akademik.dapodik_sync.status', 'Status')]);
        foreach ($rows as $r) {
            fputcsv($out, array_map('sanitizeCsvCell', [$r['name'], $r['nisn'] ?? '', $r['nisn'] ?? '', $r['email'], $r['class_name'] ?? '-', $r['phone'] ?? '', $r['address'] ?? '', $r['status']]));
        }
        fclose($out);
        exit;
    }

    if ($type === 'dapodik_gtk') {
        $syncRunId = startIntegrationSyncRun($pdo, 'dapodik_csv_gtk', 'export', (int)$_SESSION['user_id']);
        try {
            $rows = $pdo->query("SELECT name, nip, title_degree, email, role, phone, status FROM users WHERE role IN ('guru', 'staf') ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            finishIntegrationSyncRun($pdo, $syncRunId, 'succeeded', count($rows), 0, 0, 0);
        } catch (Throwable $e) {
            finishIntegrationSyncRun($pdo, $syncRunId, 'failed', 0, 0, 0, 0, $e->getMessage());
            error_log('Dapodik GTK CSV export failed: ' . $e->getMessage());
            http_response_code(500);
            exit(__t('akademik.dapodik_sync.ekspor_csv_gagal_periksa_pemantauan', 'Ekspor CSV gagal. Periksa pemantauan sinkronisasi.'));
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, [__t('akademik.dapodik_sync.nama_lengkap', 'Nama Lengkap'), 'NIP', __t('akademik.dapodik_sync.gelar', 'Gelar'), 'Email', __t('akademik.dapodik_sync.jabatan_role', 'Jabatan/Role'), __t('akademik.dapodik_sync.no_hp', 'No HP'), __t('akademik.dapodik_sync.status', 'Status')]);
        foreach ($rows as $r) {
            fputcsv($out, array_map('sanitizeCsvCell', [$r['name'], $r['nip'] ?? '', $r['title_degree'] ?? '', $r['email'], strtoupper($r['role']), $r['phone'] ?? '', $r['status']]));
        }
        fclose($out);
        exit;
    }

    if ($type === 'erapor_nilai') {
        $syncRunId = startIntegrationSyncRun($pdo, 'erapor_grade_csv', 'export', (int)$_SESSION['user_id']);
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
            finishIntegrationSyncRun($pdo, $syncRunId, 'succeeded', count($rows), 0, 0, 0);
        } catch (Throwable $e) {
            finishIntegrationSyncRun($pdo, $syncRunId, 'failed', 0, 0, 0, 0, $e->getMessage());
            error_log('E-rapor grade CSV export failed: ' . $e->getMessage());
            http_response_code(500);
            exit(__t('akademik.dapodik_sync.ekspor_csv_gagal_periksa_pemantauan', 'Ekspor CSV gagal. Periksa pemantauan sinkronisasi.'));
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['NISN', __t('akademik.dapodik_sync.nama_siswa', 'Nama Siswa'), __t('akademik.dapodik_sync.rombel', 'Rombel'), __t('akademik.dapodik_sync.mata_pelajaran', 'Mata Pelajaran'), __t('akademik.dapodik_sync.rata_rata_tugas', 'Rata-rata Tugas'), __t('akademik.dapodik_sync.rata_rata_ujian', 'Rata-rata Ujian'), __t('akademik.dapodik_sync.nilai_akhir_rapor', 'Nilai Akhir Rapor'), __t('akademik.dapodik_sync.predikat', 'Predikat')]);
        foreach ($rows as $r) {
            $t = (float)($r['avg_task'] ?? 0);
            $ex = (float)($r['avg_exam'] ?? 0);
            $final = ($t > 0 && $ex > 0) ? round(($t + $ex) / 2, 1) : max($t, $ex);
            $pred = $final >= 90 ? 'A' : ($final >= 80 ? 'B' : ($final >= 70 ? 'C' : 'D'));
            fputcsv($out, array_map('sanitizeCsvCell', [$r['nisn'] ?? '-', $r['student_name'], $r['class_name'] ?? '-', $r['subject'], $t, $ex, $final, $pred]));
        }
        fclose($out);
        exit;
    }
}

// Handle Import CSV Dapodik Siswa
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_dapodik'])) {
    if (!validateCsrfToken()) {
        $message = __t('akademik.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } elseif (!in_array($user_role, ['administrator', 'staf'], true)) {
        $message = __t('akademik.dapodik_sync.hanya_administrator_atau_staf_tu_yang', 'Hanya Administrator atau Staf TU yang dapat melakukan impor data Dapodik.');
        $message_type = 'error';
    } elseif ($dbOffline) {
        $message = __t('akademik.dapodik_sync.database_sekolah_tidak_tersedia_impor', 'Database sekolah tidak tersedia. Impor dibatalkan agar tidak tercatat sebagai berhasil.');
        $message_type = 'error';
    } elseif (!empty($_FILES['csv_file']['tmp_name'])) {
        $ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            $message = __t('akademik.dapodik_sync.format_berkas_harus_berupa_csv_csv', 'Format berkas harus berupa CSV (.csv).');
            $message_type = 'error';
        } else {
            $syncRunId = startIntegrationSyncRun($pdo, 'dapodik_csv_students', 'import', (int)$_SESSION['user_id']);
            $handle = false;
            $recordsRead = 0;
            $inserted = 0;
            $skipped = 0;
            try {
                $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
                if ($handle === false) {
                    throw new RuntimeException('CSV upload could not be opened.');
                }
                $header = fgetcsv($handle);
                if (!$header || count($header) < 2) {
                    throw new RuntimeException('CSV header is missing or incomplete.');
                }
                // Petakan kolom berdasarkan nama header (fleksibel terhadap format
                // ekspor Dapodik/resmi maupun ekspor aplikasi ini), bukan posisi tetap.
                $normalizeHeader = static function ($h): string {
                    $h = strtolower(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h));
                    return trim(preg_replace('/[^a-z0-9]+/', ' ', $h));
                };
                $aliases = [
                    'name' => ['nama', 'nama siswa', 'nama lengkap', 'nama peserta didik', 'nama peserta'],
                    'nisn' => ['nisn'],
                    'email' => ['email', 'e mail', 'surel'],
                    'class' => ['rombel', 'nama rombel', 'kelas', 'nama kelas'],
                    'phone' => ['no hp', 'nomor hp', 'no telepon', 'telepon', 'phone', 'handphone', 'hp'],
                    'address' => ['alamat', 'address'],
                ];
                $colMap = [];
                foreach ($header as $idx => $rawName) {
                    $normalized = $normalizeHeader($rawName);
                    foreach ($aliases as $field => $names) {
                        if (!isset($colMap[$field]) && in_array($normalized, $names, true)) {
                            $colMap[$field] = $idx;
                        }
                    }
                }
                if (!isset($colMap['name'])) {
                    throw new RuntimeException('CSV columns do not match the school/Dapodik export format (nama column is required).');
                }
                $cell = static function (array $row, string $field) use ($colMap): string {
                    return isset($colMap[$field]) ? trim((string)($row[$colMap[$field]] ?? '')) : '';
                };
                $defaultPass = password_hash('Siswa123!', PASSWORD_DEFAULT);

                $classesMap = [];
                foreach ($pdo->query("SELECT id, name FROM classes")->fetchAll() as $cl) {
                    $classesMap[strtolower(trim($cl['name']))] = (int)$cl['id'];
                }

                $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? OR (nisn IS NOT NULL AND nisn = ? AND nisn != '') LIMIT 1");
                $stmtIns = $pdo->prepare("INSERT INTO users (name, email, password, role, nisn, class_id, phone, address, status) VALUES (?, ?, ?, 'siswa', ?, ?, ?, ?, 'aktif')");

                while (($row = fgetcsv($handle)) !== false) {
                    $recordsRead++;
                    $name = $cell($row, 'name');
                    $nisn = $cell($row, 'nisn');
                    $email = $cell($row, 'email');
                    $className = strtolower($cell($row, 'class'));
                    $phone = $cell($row, 'phone');
                    $address = $cell($row, 'address');
                    if ($name === '') {
                        $skipped++;
                        continue;
                    }
                    // Ekspor Dapodik asli sering tidak memuat email: buat alamat
                    // impor unik dari NISN agar akun tetap dapat dibuat & login nanti diubah admin.
                    if ($email === '' && $nisn !== '') {
                        $email = 'siswa.' . preg_replace('/[^0-9A-Za-z]/', '', $nisn) . '@import.sekolah';
                    }
                    if ($email === '') {
                        $skipped++;
                        continue;
                    }
                    $stmtCheck->execute([$email, $nisn]);
                    if ($stmtCheck->fetch()) {
                        $skipped++;
                        continue;
                    }
                    $classId = $classesMap[$className] ?? null;
                    if ($stmtIns->execute([$name, $email, $defaultPass, $nisn ?: null, $classId, $phone ?: null, $address ?: null])) {
                        $inserted++;
                    } else {
                        $skipped++;
                    }
                }
                fclose($handle);
                $handle = false;
                finishIntegrationSyncRun($pdo, $syncRunId, 'succeeded', $recordsRead, $inserted, 0, $skipped);
                logActivity($pdo, 'DAPODIK_IMPORT', "Impor CSV Dapodik Siswa: $inserted berhasil, $skipped dilewati.");
                $message = __tf('akademik.dapodik_sync.sinkronisasi_selesai', ['inserted' => $inserted, 'skipped' => $skipped], 'Sinkronisasi selesai: :inserted siswa baru ditambahkan, :skipped baris dilewati (duplikat/tidak valid).');
            } catch (Throwable $e) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                finishIntegrationSyncRun($pdo, $syncRunId, 'failed', $recordsRead, $inserted, 0, $skipped, $e->getMessage());
                error_log('Dapodik CSV import failed: ' . $e->getMessage());
                $message = __t('akademik.dapodik_sync.impor_gagal_periksa_format_csv_dan', 'Impor gagal. Periksa format CSV dan riwayat sinkronisasi untuk rincian.');
                $message_type = 'error';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $message !== '') {
    $_SESSION['dapodik_sync_flash'] = ['message' => $message, 'type' => $message_type];
    header('Location: dapodik_sync.php');
    exit;
}

$flash = is_array($message) ? $message : null;
if ($flash) {
    $message = (string)($flash['message'] ?? '');
    $message_type = (string)($flash['type'] ?? 'success');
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
                    <?= htmlspecialchars(__t('akademik.dapodik_sync.sinkronisasi_dapodik_ekspor_e_rapor', 'Sinkronisasi Dapodik & Ekspor E-Rapor Kemendikbud')) ?>
                </h1>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('akademik.dapodik_sync.ekspor_impor_data_peserta_didik_gtk', 'Ekspor/impor data Peserta Didik, GTK, Rombel, serta leger nilai siap unggah ke E-Rapor Dinas.')) ?></p>
            </div>
            <div class="flex flex-wrap gap-2 text-xs">
                <span class="px-3 py-1.5 rounded-xl bg-blue-500/15 text-blue-300 border border-blue-500/20 font-bold"><?= $stats['siswa'] ?> <?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?></span>
                <span class="px-3 py-1.5 rounded-xl bg-amber-500/15 text-amber-300 border border-amber-500/20 font-bold"><?= $stats['gtk'] ?> <?= htmlspecialchars(__t('akademik.dapodik_sync.gtk', 'GTK')) ?></span>
                <span class="px-3 py-1.5 rounded-xl bg-emerald-500/15 text-emerald-300 border border-emerald-500/20 font-bold"><?= $stats['rombel'] ?> <?= htmlspecialchars(__t('akademik.dapodik_sync.rombel', 'Rombel')) ?></span>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="h-10 w-10 rounded-xl bg-blue-500/20 text-blue-400 flex items-center justify-center"><i class="fa-solid fa-user-graduate"></i></div>
            <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('akademik.dapodik_sync.ekspor_data_siswa_dapodik', 'Ekspor Data Siswa (Dapodik)')) ?></h3>
            <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('akademik.dapodik_sync.unduh_format_csv_standar_berisi_nama_nisn', 'Unduh format CSV standar berisi Nama, NISN, Email, Rombel, No HP, dan Status Aktif.')) ?></p>
            <a href="?export=dapodik_siswa" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-download"></i> <?= htmlspecialchars(__t('akademik.dapodik_sync.unduh_csv_siswa', 'Unduh CSV Siswa')) ?>
            </a>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="h-10 w-10 rounded-xl bg-amber-500/20 text-amber-400 flex items-center justify-center"><i class="fa-solid fa-chalkboard-user"></i></div>
            <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('akademik.dapodik_sync.ekspor_data_gtk_guru_tu', 'Ekspor Data GTK (Guru & TU)')) ?></h3>
            <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('akademik.dapodik_sync.unduh_data_pendidik_tenaga_kependidikan', 'Unduh data Pendidik & Tenaga Kependidikan lengkap dengan NIP dan gelar akademik.')) ?></p>
            <a href="?export=dapodik_gtk" class="inline-flex items-center gap-2 rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-download"></i> <?= htmlspecialchars(__t('akademik.dapodik_sync.unduh_csv_gtk', 'Unduh CSV GTK')) ?>
            </a>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-3">
            <div class="h-10 w-10 rounded-xl bg-emerald-500/20 text-emerald-400 flex items-center justify-center"><i class="fa-solid fa-award"></i></div>
            <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('akademik.dapodik_sync.ekspor_nilai_e_rapor', 'Ekspor Nilai E-Rapor')) ?></h3>
            <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('akademik.dapodik_sync.agregasi_otomatis_nilai_tugas_ujian_cbt', 'Agregasi otomatis nilai tugas & ujian CBT menjadi leger nilai akhir siap impor ke E-Rapor.')) ?></p>
            <a href="?export=erapor_nilai" class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-semibold text-white transition">
                <i class="fa-solid fa-file-csv"></i> <?= htmlspecialchars(__t('akademik.dapodik_sync.unduh_csv_e_rapor', 'Unduh CSV E-Rapor')) ?>
            </a>
        </div>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <h3 class="text-sm font-bold text-white mb-2 flex items-center gap-2">
            <i class="fa-solid fa-file-import text-cyan-400"></i> <?= htmlspecialchars(__t('akademik.dapodik_sync.impor_data_siswa_dari_csv_dapodik', 'Impor Data Siswa dari CSV Dapodik')) ?>
        </h3>
        <p class="text-xs text-slate-400 mb-4"><?= htmlspecialchars(__t('akademik.dapodik_sync.gunakan_format_kolom_yang_sama_dengan', 'Gunakan format kolom yang sama dengan hasil ekspor CSV Siswa (Kolom: Nama, NISN, NIPD, Email, Rombel, No HP, Alamat). Password bawaan siswa baru:')) ?> <code class="text-cyan-300">Siswa123!</code></p>
        <form method="POST" enctype="multipart/form-data" class="flex flex-col sm:flex-row items-start sm:items-center gap-3">
            <?= csrfField() ?>
            <input type="file" name="csv_file" accept=".csv" required class="text-xs text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:bg-slate-800 file:text-white hover:file:bg-slate-700">
            <button type="submit" name="import_dapodik" value="1" class="rounded-xl bg-cyan-600 hover:bg-cyan-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-upload mr-1.5"></i> <?= htmlspecialchars(__t('akademik.dapodik_sync.mulai_impor_csv', 'Mulai Impor CSV')) ?>
            </button>
        </form>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
