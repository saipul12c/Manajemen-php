<?php
/**
 * Cron: pengingat Kelas Live (H-30 menit) + sinkronisasi status.
 * Jalankan tiap 5-10 menit: php cron/live_class_reminders.php
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/live_class_helper.php';

initLiveClassTables($pdo);
refreshLiveClassStatuses($pdo);

$sent = 0;
$window_end = date('Y-m-d H:i:s', time() + 30 * 60);
$window_start = date('Y-m-d H:i:s');

try {
    $stmt = $pdo->prepare("
        SELECT * FROM live_classes
        WHERE status IN ('scheduled', 'live')
          AND reminder_sent_at IS NULL
          AND scheduled_at BETWEEN ? AND ?
        ORDER BY scheduled_at ASC
        LIMIT 200
    ");
    $stmt->execute([$window_start, $window_end]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $session) {
        notifyLiveClassParticipants($pdo, $session, 'reminder');
        $pdo->prepare("UPDATE live_classes SET reminder_sent_at = NOW() WHERE id = ?")->execute([(int)$session['id']]);
        $sent++;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Live class reminder failed: ' . $e->getMessage() . PHP_EOL);
}

echo "Live class reminders sent: $sent" . PHP_EOL;
