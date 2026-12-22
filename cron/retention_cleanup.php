<?php
/**
 * Cron Penegakan Retensi Data (penghapusan otomatis).
 *
 * CLI  : php cron/retention_cleanup.php
 * HTTP : GET cron/retention_cleanup.php?secret=<CRON_SECRET>
 *
 * Hanya kebijakan di data_retention_policies dengan auto_delete_enabled = 1
 * dan retention_days > 0 yang diterapkan, dan hanya untuk peta tabel di bawah
 * (tabel log berisiko rendah). Jenis data lain sengaja dilewati agar tidak ada
 * data operasional yang terhapus tanpa jalur pengelolaan khusus.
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

if (!function_exists('isDbConnected') || !isDbConnected() || $pdo instanceof OfflinePDO) {
    echo "Retention cleanup gagal: database tidak tersedia.\n";
    exit(1);
}

// record_type => [tabel, kolom tanggal, syarat tambahan opsional]
$supported = [
    'privacy_access_logs' => ['privacy_access_logs', 'created_at', ''],
    'wa_notification_logs' => ['wa_notification_logs', 'sent_at', ''],
    'email_notification_logs' => ['email_notification_logs', 'created_at', ''],
    'integration_sync_runs' => ['integration_sync_runs', 'started_at', ''],
    'user_notifications' => ['user_notifications', 'read_at', 'AND read_at IS NOT NULL'],
];

$totalDeleted = 0;
$skipped = [];
try {
    $policies = $pdo->query("SELECT record_type, retention_days FROM data_retention_policies WHERE auto_delete_enabled = 1 AND retention_days > 0 ORDER BY record_type ASC")
        ->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    echo "Retention cleanup gagal membaca kebijakan: " . $e->getMessage() . "\n";
    exit(1);
}

foreach ($policies as $policy) {
    $recordType = (string)$policy['record_type'];
    $days = (int)$policy['retention_days'];
    if (!isset($supported[$recordType])) {
        $skipped[] = $recordType;
        continue;
    }
    [$table, $column, $extra] = $supported[$recordType];
    try {
        $stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE `{$column}` < DATE_SUB(NOW(), INTERVAL {$days} DAY) {$extra}");
        $stmt->execute();
        $count = $stmt->rowCount();
        $totalDeleted += $count;
        echo "Dihapus {$count} baris {$recordType} (> {$days} hari).\n";
    } catch (Throwable $e) {
        error_log("Retention cleanup {$recordType} failed: " . $e->getMessage());
        echo "Gagal membersihkan {$recordType}: " . $e->getMessage() . "\n";
    }
}

if ($skipped) {
    echo "Dilewati (tidak didukung penghapusan otomatis): " . implode(', ', $skipped) . "\n";
}
echo "Retention cleanup selesai. Total terhapus: {$totalDeleted}.\n";
