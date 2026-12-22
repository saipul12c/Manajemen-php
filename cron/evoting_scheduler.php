<?php
/**
 * Cron Penjadwal E-Voting:
 * 1. Menutup otomatis pemilihan yang sudah melewati waktu selesai (end_at).
 * 2. Mengirim notifikasi hasil ke pemilih saat pemilihan ditutup otomatis.
 *
 * Jalankan via CLI: php cron/evoting_scheduler.php
 * Atau via HTTP: cron/evoting_scheduler.php?cron_key=SECRET
 */
if (php_sapi_name() !== 'cli') {
    $expectedSecret = $_ENV['CRON_SECRET'] ?? getenv('CRON_SECRET') ?: '';
    $provided = $_GET['cron_key'] ?? '';
    if ($expectedSecret === '' || !is_string($provided) || !hash_equals($expectedSecret, $provided)) {
        http_response_code(403);
        exit('CLI only');
    }
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/evoting_helper.php';

$closedCount = 0;

try {
    // Bandingkan dengan waktu PHP agar konsisten dengan validasi di halaman E-Voting.
    $stmt = $pdo->prepare("SELECT * FROM evoting_elections WHERE status = 'active' AND end_at < ?");
    $stmt->execute([date('Y-m-d H:i:s')]);
    $endedElections = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmtClose = $pdo->prepare("UPDATE evoting_elections SET status = 'closed' WHERE id = ? AND status = 'active'");
    foreach ($endedElections as $election) {
        $stmtClose->execute([(int)$election['id']]);
        if ($stmtClose->rowCount() > 0) {
            $closedCount++;
            notifyEvotingAudience(
                $pdo,
                $election,
                'Pemilihan ditutup: ' . $election['title'],
                'Waktu pemungutan suara telah berakhir. Hasil pemilihan sudah dapat dilihat.'
            );
        }
    }
} catch (Throwable $e) {
    echo 'Cron evoting_scheduler gagal: ' . $e->getMessage() . "\n";
    exit(1);
}

echo "Cron evoting_scheduler selesai. Pemilihan ditutup otomatis: {$closedCount}\n";
