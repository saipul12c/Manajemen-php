<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator']);

$user_id = (int)$_SESSION['user_id'];
$message = "";
$message_type = "";

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// -------------------------------------------------------------
// 1. GENERATE & DOWNLOAD FULL DATABASE SQL DUMP (-10: Support POST)
// -------------------------------------------------------------
if ($action === 'download_sql') {
    if (!validateCsrfToken()) {
        die(__t('admin.backup.msg_invalid_csrf', 'Token keamanan tidak valid.'));
    }

    logActivity($pdo, 'BACKUP_DATABASE', "Mengunduh cadangan lengkap basis data SQL");

    $filename = "backup_manajemen_php_" . date('Y-m-d_His') . ".sql";
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "-- =========================================================\n";
    echo "-- Backup Otomatis Database Sistem Manajemen-PHP\n";
    echo "-- Waktu Cadangan: " . date('Y-m-d H:i:s') . "\n";
    echo "-- Dibuat Oleh: " . ($_SESSION['user_name'] ?? 'Administrator') . "\n";
    echo "-- =========================================================\n\n";
    echo "SET FOREIGN_KEY_CHECKS=0;\n\n";

    // Ambil semua tabel
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        // -9 fix: Validasi nama tabel dan escaping backtick untuk cegah SQL injection pada dump
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            continue;
        }
        $escaped_table = str_replace('`', '``', $table);

        echo "-- ---------------------------------------------------------\n";
        echo "-- Struktur Tabel untuk `$escaped_table`\n";
        echo "-- ---------------------------------------------------------\n";
        echo "DROP TABLE IF EXISTS `$escaped_table`;\n";

        $create_table = $pdo->query("SHOW CREATE TABLE `$escaped_table`")->fetch();
        echo $create_table['Create Table'] . ";\n\n";

        // Dump data secara streaming hemat memori (Memory-efficient unbuffered streaming)
        $stmt_rows = $pdo->query("SELECT * FROM `$escaped_table`");
        $first = true;
        $col_list = "";
        $counter = 0;

        while ($row = $stmt_rows->fetch(PDO::FETCH_ASSOC)) {
            if ($first) {
                echo "-- Dumping data untuk tabel `$escaped_table`\n";
                $columns = array_keys($row);
                $col_list = "`" . implode("`, `", array_map(fn($c) => str_replace('`', '``', $c), $columns)) . "`";
                $first = false;
            }

            $values = [];
            foreach ($row as $val) {
                if ($val === null) {
                    $values[] = "NULL";
                } else {
                    $values[] = $pdo->quote((string)$val);
                }
            }
            echo "INSERT INTO `$escaped_table` ($col_list) VALUES (" . implode(", ", $values) . ");\n";
            $counter++;

            // Flush buffer secara berkala agar penggunaan RAM PHP tetap minimal (<5MB)
            if ($counter % 500 === 0) {
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            }
        }
        if (!$first) {
            echo "\n";
        }
    }

    echo "SET FOREIGN_KEY_CHECKS=1;\n";
    exit;
}

// -------------------------------------------------------------
// 2. EXPORT TABEL TERTENTU KE FORMAT CSV (-10: Support POST)
// -------------------------------------------------------------
if ($action === 'export_csv') {
    if (!validateCsrfToken()) {
        die(__t('admin.backup.msg_invalid_csrf', 'Token keamanan tidak valid.'));
    }

    $raw_table = $_POST['table'] ?? $_GET['table'] ?? '';
    $table_name = preg_replace('/[^a-zA-Z0-9_]/', '', $raw_table);
    if (empty($table_name)) {
        die(__t('admin.backup.msg_invalid_table', 'Nama tabel tidak valid.'));
    }

    logActivity($pdo, 'EXPORT_CSV', "Mengekspor tabel $table_name ke CSV");

    $filename = "export_" . $table_name . "_" . date('Y-m-d') . ".csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    // BOM UTF-8 agar karakter Indonesia dan simbol terbaca rapi di Excel
    fputs($output, "\xEF\xBB\xBF");

    // -9 fix: Streaming ekspor CSV baris demi baris (Hemat memori untuk tabel ratusan ribu baris)
    $escaped_table = str_replace('`', '``', $table_name);
    $stmt_csv = $pdo->query("SELECT * FROM `$escaped_table`");
    $first = true;
    while ($row = $stmt_csv->fetch(PDO::FETCH_ASSOC)) {
        if ($first) {
            fputcsv($output, array_keys($row));
            $first = false;
        }
        fputcsv($output, array_map('sanitizeCsvCell', $row));
    }
    fclose($output);
    exit;
}

// -------------------------------------------------------------
// 2b. RESTORE DATABASE DARI FILE SQL (khusus administrator)
// -------------------------------------------------------------
if ($action === 'restore_sql') {
    if (!validateCsrfToken()) {
        $message = __t('admin.backup.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } elseif (trim((string)($_POST['confirm_restore'] ?? '')) !== 'RESTORE') {
        $message = __t('admin.backup.msg_confirm_restore', 'Konfirmasi pemulihan harus mengetikkan kata RESTORE.');
        $message_type = "error";
    } elseif (!isset($_FILES['restore_file']) || ($_FILES['restore_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $message = __t('admin.backup.msg_file_required', 'Berkas SQL pemulihan wajib diunggah.');
        $message_type = "error";
    } elseif (strtolower(pathinfo($_FILES['restore_file']['name'] ?? '', PATHINFO_EXTENSION)) !== 'sql') {
        $message = __t('admin.backup.msg_file_extension', 'Berkas pemulihan harus berekstensi .sql.');
        $message_type = "error";
    } elseif ((int)($_FILES['restore_file']['size'] ?? 0) > 25 * 1024 * 1024) {
        $message = __t('admin.backup.msg_file_too_large', 'Ukuran berkas SQL melebihi batas 25 MB.');
        $message_type = "error";
    } else {
        $sql = (string)@file_get_contents($_FILES['restore_file']['tmp_name']);
        if ($sql === '') {
            $message = __t('admin.backup.msg_file_empty', 'Berkas SQL kosong atau tidak terbaca.');
            $message_type = "error";
        } else {
            // Pisahkan statement dengan menghormati string literal & komentar.
            $statements = [];
            $buffer = '';
            $len = strlen($sql);
            $inSingle = false; $inDouble = false; $inBacktick = false;
            for ($i = 0; $i < $len; $i++) {
                $ch = $sql[$i];
                $next = $i + 1 < $len ? $sql[$i + 1] : '';
                if (!$inSingle && !$inDouble && !$inBacktick) {
                    if ($ch === '-' && $next === '-') { while ($i < $len && $sql[$i] !== "\n") { $i++; } continue; }
                    if ($ch === '/' && $next === '*') { $i += 2; while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) { $i++; } $i++; continue; }
                }
                if ($inSingle) {
                    $buffer .= $ch;
                    if ($ch === '\\') { if ($i + 1 < $len) { $buffer .= $sql[++$i]; } }
                    elseif ($ch === "'") { $inSingle = false; }
                    continue;
                }
                if ($inDouble) {
                    $buffer .= $ch;
                    if ($ch === '\\') { if ($i + 1 < $len) { $buffer .= $sql[++$i]; } }
                    elseif ($ch === '"') { $inDouble = false; }
                    continue;
                }
                if ($inBacktick) {
                    $buffer .= $ch;
                    if ($ch === '`') { $inBacktick = false; }
                    continue;
                }
                if ($ch === "'") { $inSingle = true; $buffer .= $ch; continue; }
                if ($ch === '"') { $inDouble = true; $buffer .= $ch; continue; }
                if ($ch === '`') { $inBacktick = true; $buffer .= $ch; continue; }
                if ($ch === ';') {
                    $statement = trim($buffer);
                    if ($statement !== '') { $statements[] = $statement; }
                    $buffer = '';
                    continue;
                }
                $buffer .= $ch;
            }
            if (trim($buffer) !== '') { $statements[] = trim($buffer); }

            // Whitelist jenis statement yang diizinkan pada berkas pemulihan.
            $allowedPrefixes = ['SET ', 'DROP TABLE', 'CREATE TABLE', 'INSERT INTO', 'LOCK TABLES', 'UNLOCK TABLES'];
            $rejected = false;
            foreach ($statements as $statement) {
                $upper = strtoupper($statement);
                $ok = false;
                foreach ($allowedPrefixes as $prefix) {
                    if (str_starts_with($upper, $prefix)) { $ok = true; break; }
                }
                if (!$ok) { $rejected = true; break; }
            }

            if ($rejected || empty($statements)) {
                $message = __t('admin.backup.msg_statements_not_allowed', 'Berkas SQL mengandung jenis statement yang tidak diizinkan untuk pemulihan. Hanya SET/DROP TABLE/CREATE TABLE/INSERT yang diperbolehkan.');
                $message_type = "error";
            } else {
                $executed = 0;
                $restoreError = '';
                try {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                    foreach ($statements as $statement) {
                        $pdo->exec($statement);
                        $executed++;
                    }
                } catch (Throwable $e_restore) {
                    $restoreError = $e_restore->getMessage();
                } finally {
                    try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Throwable $e_fk) {}
                }
                logActivity($pdo, 'RESTORE_DATABASE', "Pemulihan database dari berkas " . basename((string)($_FILES['restore_file']['name'] ?? 'restore.sql')) . " ({$executed} statement" . ($restoreError !== '' ? ", berhenti karena error: {$restoreError}" : '') . ")");
                if ($restoreError !== '') {
                    $message = __tf('admin.backup.msg_restore_stopped', ['count' => $executed, 'error' => $restoreError], "Pemulihan berhenti setelah {$executed} statement. Error: {$restoreError}");
                    $message_type = "error";
                } else {
                    $message = __tf('admin.backup.msg_restore_done', ['count' => $executed], "Pemulihan database selesai. {$executed} statement berhasil dijalankan.");
                    $message_type = "success";
                }
            }
        }
    }
}

// -------------------------------------------------------------
// 3. STATISTIK INVENTORY TABEL & DATABASE
// -------------------------------------------------------------
$tables_info = [];
$total_db_size = 0;
$total_rows_all = 0;

try {
    $stmt_status = $pdo->query("SHOW TABLE STATUS");
    while ($row = $stmt_status->fetch()) {
        $data_len = (int)($row['Data_length'] ?? 0);
        $index_len = (int)($row['Index_length'] ?? 0);
        $size_kb = round(($data_len + $index_len) / 1024, 2);
        $total_db_size += ($data_len + $index_len);
        $total_rows_all += (int)($row['Rows'] ?? 0);

        $tables_info[] = [
            'name'       => $row['Name'],
            'engine'     => $row['Engine'],
            'rows'       => (int)($row['Rows'] ?? 0),
            'size_kb'    => $size_kb,
            'collation'  => $row['Collation'] ?? '-',
            'updated_at' => $row['Update_time'] ?? '-'
        ];
    }
} catch (Exception $e) {}

$total_db_size_mb = round($total_db_size / (1024 * 1024), 2);
$db_version = $pdo->query("SELECT VERSION()")->fetchColumn();

$page_title = __t('admin.backup.page_title', 'Backup & Pemulihan Database');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Top Header -->
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-white flex items-center gap-2.5">
                <i class="fa-solid fa-database text-blue-400"></i> <?= htmlspecialchars(__t('admin.backup.title', 'Backup & Ekspor Basis Data')) ?>
            </h1>
            <p class="text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('admin.backup.subtitle', 'Utilitas pengamanan data sekolah, pencadangan 1-klik format SQL dump, dan ekspor tabel spreadsheet.')) ?>
            </p>
        </div>

        <form method="POST" action="backup.php" class="inline self-start sm:self-auto m-0 p-0">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="download_sql">
            <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white shadow-lg shadow-blue-500/30 hover:bg-blue-500 transition cursor-pointer">
                <i class="fa-solid fa-download"></i> <?= htmlspecialchars(__t('admin.backup.download_full', 'Unduh Backup SQL Penuh (1-Klik)')) ?>
            </button>
        </form>
    </div>

    <?php if ($message !== ''): ?>
        <div class="p-4 rounded-xl border <?= $message_type === 'error' ? 'bg-rose-500/10 border-rose-500/30 text-rose-200' : 'bg-emerald-500/10 border-emerald-500/30 text-emerald-200' ?> text-sm">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- Restore Database -->
    <div class="rounded-2xl border border-rose-500/30 bg-rose-500/5 p-5">
        <h3 class="text-base font-bold text-rose-200 flex items-center gap-2">
            <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__t('admin.backup.restore_title', 'Pemulihan Database (Restore)')) ?>
        </h3>
        <p class="text-xs text-rose-200/70 mt-1">
            <?= htmlspecialchars(__t('admin.backup.restore_desc', 'Unggah berkas SQL hasil unduhan backup halaman ini. Statement `DROP TABLE`/`CREATE TABLE` pada berkas akan dijalankan — data saat ini akan tertimpa. Hanya administrator. Unduh backup terbaru sebelum memulihkan.')) ?>
        </p>
        <form method="POST" action="backup.php" enctype="multipart/form-data" class="mt-4 flex flex-col md:flex-row gap-3 md:items-end" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('admin.backup.confirm_restore', 'Yakin memulihkan database dari berkas ini? Data saat ini akan tertimpa.')), ENT_QUOTES, 'UTF-8') ?>);">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="restore_sql">
            <div class="flex-1">
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.backup.sql_file_label', 'Berkas SQL (.sql, maks 25 MB)')) ?></label>
                <input type="file" name="restore_file" accept=".sql" required class="w-full text-sm text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:bg-rose-600 file:text-white file:text-xs file:font-bold hover:file:bg-rose-500">
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.backup.confirm_label', 'Ketik RESTORE untuk konfirmasi')) ?></label>
                <input type="text" name="confirm_restore" required autocomplete="off" placeholder="RESTORE" class="w-full md:w-48 rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
            </div>
            <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-rose-600 px-5 py-2.5 text-sm font-bold text-white shadow-lg shadow-rose-500/30 hover:bg-rose-500 transition cursor-pointer">
                <i class="fa-solid fa-upload"></i> <?= htmlspecialchars(__t('admin.backup.restore_button', 'Pulihkan Database')) ?>
            </button>
        </form>
    </div>

    <!-- Health & Stats Overview -->
    <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.backup.stat_total_size', 'Total Ukuran Basis Data')) ?></span>
            <div class="text-2xl font-bold text-white mt-1">
                <?= $total_db_size_mb ?> MB
            </div>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.backup.stat_data_index', 'Data & Index MySQL')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.backup.stat_active_tables', 'Jumlah Tabel Aktif')) ?></span>
            <div class="text-2xl font-bold text-blue-400 mt-1">
                <?= count($tables_info) ?> <?= htmlspecialchars(__t('admin.backup.tables_suffix', 'Tabel')) ?>
            </div>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.backup.stat_schema_synced', 'Tersinkronisasi skema sistem')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.backup.stat_total_records', 'Total Record / Baris')) ?></span>
            <div class="text-2xl font-bold text-emerald-400 mt-1">
                <?= number_format($total_rows_all) ?>
            </div>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.backup.stat_total_entries', 'Total akumulasi seluruh entri')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.backup.stat_server_version', 'Versi Server Mesin')) ?></span>
            <div class="text-base font-bold text-purple-300 mt-1.5 truncate">
                <?= htmlspecialchars($db_version) ?>
            </div>
            <p class="text-xs text-slate-500 mt-1">InnoDB Engine UTF-8</p>
        </div>
    </div>

    <!-- Table Inventory & Specific CSV Export -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/50 shadow-lg backdrop-blur overflow-hidden">
        <div class="border-b border-white/10 px-5 py-4 flex items-center justify-between">
            <div>
                <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('admin.backup.inventory_title', 'Inventaris Tabel Basis Data')) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.backup.inventory_desc', 'Pilih tabel tertentu untuk diekspor ke format Excel / CSV')) ?></p>
            </div>
            <span class="text-xs text-slate-400 font-mono"><?= htmlspecialchars(__t('admin.backup.database_label', 'Database')) ?>: <strong><?= htmlspecialchars($dbname) ?></strong></span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="bg-slate-950/60 text-xs uppercase font-semibold text-slate-400">
                    <tr>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('admin.backup.col_table_name', 'Nama Tabel')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('admin.backup.col_engine', 'Engine')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('admin.backup.col_rows', 'Jumlah Baris')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('admin.backup.col_size', 'Ukuran')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('admin.backup.col_collation', 'Collation')) ?></th>
                        <th class="px-5 py-3.5 text-right"><?= htmlspecialchars(__t('admin.backup.col_export', 'Ekspor CSV')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php foreach ($tables_info as $tbl): ?>
                        <tr class="hover:bg-white/[0.02] transition">
                            <td class="px-5 py-3.5 font-mono font-bold text-white">
                                <i class="fa-solid fa-table text-blue-400 text-xs mr-2"></i><?= htmlspecialchars($tbl['name']) ?>
                            </td>
                            <td class="px-5 py-3.5 text-xs text-slate-400">
                                <?= htmlspecialchars($tbl['engine']) ?>
                            </td>
                            <td class="px-5 py-3.5 text-xs font-semibold text-slate-200">
                                <?= number_format($tbl['rows']) ?> <?= htmlspecialchars(__t('admin.backup.rows_suffix', 'baris')) ?>
                            </td>
                            <td class="px-5 py-3.5 text-xs font-mono text-slate-400">
                                <?= $tbl['size_kb'] ?> KB
                            </td>
                            <td class="px-5 py-3.5 text-xs text-slate-500">
                                <?= htmlspecialchars($tbl['collation']) ?>
                            </td>
                            <td class="px-5 py-3.5 text-right">
                                <form method="POST" action="backup.php" class="inline m-0 p-0">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="export_csv">
                                    <input type="hidden" name="table" value="<?= htmlspecialchars($tbl['name']) ?>">
                                    <button type="submit" class="inline-flex items-center gap-1.5 rounded-lg border border-white/10 bg-slate-800 px-3 py-1 text-xs font-medium text-slate-300 hover:bg-slate-700 hover:text-white transition cursor-pointer">
                                        <i class="fa-solid fa-file-csv text-emerald-400"></i> <?= htmlspecialchars(__t('admin.backup.export_csv', 'Ekspor CSV')) ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
