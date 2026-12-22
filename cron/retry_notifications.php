<?php
/**
 * Cron Percobaan Ulang Notifikasi Gagal (WhatsApp & Web Push).
 *
 * CLI  : php cron/retry_notifications.php
 * HTTP : GET cron/retry_notifications.php?secret=<CRON_SECRET>
 *
 * - WhatsApp: log status 'gagal' dalam 24 jam terakhir (maks 20) dikirim ulang
 *   lewat gateway aktif; setiap percobaan dicatat sebagai baris log baru.
 * - Web Push: user_notifications dengan push_status 'failed' dalam 24 jam
 *   terakhir (maks 20 pengguna) dikirim ulang lewat langganan aktif terakhir.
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
require_once __DIR__ . '/../config/push_helper.php';

if (!function_exists('isDbConnected') || !isDbConnected() || $pdo instanceof OfflinePDO) {
    echo "Retry notifikasi gagal: database tidak tersedia.\n";
    exit(1);
}

$waRetried = 0;
$waSent = 0;
try {
    $stmt = $pdo->query("
        SELECT * FROM wa_notification_logs
        WHERE status = 'gagal' AND sent_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
        ORDER BY sent_at ASC
        LIMIT 20
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $log) {
        $waRetried++;
        $result = sendWhatsAppNotification(
            $pdo,
            (string)$log['recipient_phone'],
            (string)($log['recipient_name'] ?? 'Penerima'),
            (string)$log['message'],
            (string)($log['category'] ?? 'sistem')
        );
        if (!empty($result['success'])) {
            $waSent++;
        }
    }
} catch (Throwable $e) {
    error_log('WA retry failed: ' . $e->getMessage());
}

$pushRetried = 0;
$pushSent = 0;
try {
    $stmt = $pdo->query("
        SELECT n.user_id, n.title, n.body, n.target_url
        FROM user_notifications n
        INNER JOIN (
            SELECT user_id, MAX(id) AS max_id
            FROM user_notifications
            WHERE push_status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
            GROUP BY user_id
        ) latest ON latest.max_id = n.id
        LIMIT 20
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $notif) {
        $pushRetried++;
        $delivery = deliverPushNotificationToUsers(
            $pdo,
            [(int)$notif['user_id']],
            (string)$notif['title'],
            (string)$notif['body'],
            (string)($notif['target_url'] ?? '')
        );
        if ((int)($delivery[(int)$notif['user_id']]['sent'] ?? 0) > 0) {
            $pushSent++;
        }
    }
} catch (Throwable $e) {
    error_log('Push retry failed: ' . $e->getMessage());
}

echo "Retry notifikasi selesai. WA: {$waSent}/{$waRetried} terkirim ulang. Push: {$pushSent}/{$pushRetried} pengguna terkirim ulang.\n";
