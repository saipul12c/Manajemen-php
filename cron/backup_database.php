<?php
/**
 * Cron Backup Database terjadwal.
 *
 * CLI  : php cron/backup_database.php
 * HTTP : GET cron/backup_database.php?secret=<CRON_SECRET>
 *
 * Menghasilkan dump SQL lengkap ke folder backups/ di root proyek dan
 * menghapus berkas yang lebih tua dari masa retensi (setting
 * backup_retention_days, default 7 hari; 0 = tidak pernah dihapus).
 */
if (php_sapi_name() !== 'cli') {
    $expectedSecret = $_ENV['CRON_SECRET'] ?? getenv('CRON_SECRET') ?: '';
    $provided = $_GET['secret'] ?? '';
    if ($expectedSecret === '' || !is_string($provided) || !hash_equals($expectedSecret, $provided)) {
        http_response_code(403);
        exit('Unauthorized cron secret');
    }
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/telegram_helper.php';

$alertTelegram = static function (string $text) use ($pdo): void {
    try {
        sendTelegramMessage($pdo, $text);
    } catch (Throwable $e) {
    }
};

if (!function_exists('isDbConnected') || !isDbConnected() || $pdo instanceof OfflinePDO) {
    $alertTelegram("⚠️ Backup database GAGAL: database tidak tersedia (" . date('Y-m-d H:i') . ").");
    echo "Backup gagal: database tidak tersedia.\n";
    exit(1);
}

$backupDir = __DIR__ . '/../backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true)) {
    $alertTelegram("⚠️ Backup database GAGAL: folder backups/ tidak dapat dibuat (" . date('Y-m-d H:i') . ").");
    echo "Backup gagal: folder backups/ tidak dapat dibuat.\n";
    exit(1);
}

$filename = 'backup_' . date('Ymd_His') . '.sql';
$path = $backupDir . '/' . $filename;
$out = fopen($path, 'w');
if ($out === false) {
    $alertTelegram("⚠️ Backup database GAGAL: berkas tujuan tidak dapat dibuka (" . date('Y-m-d H:i') . ").");
    echo "Backup gagal: berkas tujuan tidak dapat dibuka.\n";
    exit(1);
}

fwrite($out, "-- Backup terjadwal Manajemen-PHP " . date('Y-m-d H:i:s') . "\n");
fwrite($out, "SET FOREIGN_KEY_CHECKS=0;\n\n");

$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', (string)$table)) {
        continue;
    }
    $escaped = str_replace('`', '``', (string)$table);
    fwrite($out, "-- Struktur Tabel `$escaped`\n");
    fwrite($out, "DROP TABLE IF EXISTS `$escaped`;\n");
    $create = $pdo->query("SHOW CREATE TABLE `$escaped`")->fetch(PDO::FETCH_ASSOC);
    fwrite($out, ($create['Create Table'] ?? '') . ";\n\n");

    $stmtRows = $pdo->query("SELECT * FROM `$escaped`");
    $colList = null;
    while ($row = $stmtRows->fetch(PDO::FETCH_ASSOC)) {
        if ($colList === null) {
            $colList = '`' . implode('`, `', array_map(static fn($c) => str_replace('`', '``', (string)$c), array_keys($row))) . '`';
        }
        $values = [];
        foreach ($row as $val) {
            $values[] = $val === null ? 'NULL' : $pdo->quote((string)$val);
        }
        fwrite($out, "INSERT INTO `$escaped` ($colList) VALUES (" . implode(', ', $values) . ");\n");
    }
    fwrite($out, "\n");
}
fwrite($out, "SET FOREIGN_KEY_CHECKS=1;\n");
fclose($out);

$retentionDays = (int)getSetting($pdo, 'backup_retention_days', '7');
$deleted = 0;
if ($retentionDays > 0) {
    $cutoff = time() - ($retentionDays * 86400);
    foreach (glob($backupDir . '/backup_*.sql') ?: [] as $oldFile) {
        if ((int)@filemtime($oldFile) < $cutoff && @unlink($oldFile)) {
            $deleted++;
        }
    }
}

$alertTelegram("✅ Backup database selesai: {$filename} (retensi {$retentionDays} hari, {$deleted} berkas lama dihapus).");
echo "Backup selesai: {$filename} (retensi {$retentionDays} hari, {$deleted} berkas lama dihapus).\n";
