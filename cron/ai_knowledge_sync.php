<?php
/**
 * Cron Job: Sinkronisasi Basis Pengetahuan AI Lokal (Sentinel NLP).
 *
 * Menarik konten resmi yang sudah dipublikasikan (FAQ & pengumuman sekolah)
 * ke tabel sentinel_nlp_knowledge agar asisten live chat menjawab sesuai
 * sumber resmi. 100% lokal: tanpa API key, tanpa model pihak ketiga.
 *
 * Jalankan via CLI : php cron/ai_knowledge_sync.php [--dry-run] [--limit=200]
 * Atau via HTTP   : /cron/ai_knowledge_sync.php?secret=CRON_SECRET
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/local_ai_helper.php';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    $expectedSecret = $_ENV['CRON_SECRET'] ?? getenv('CRON_SECRET') ?: '';
    $provided = $_GET['secret'] ?? '';
    if ($expectedSecret === '' || !is_string($provided) || !hash_equals($expectedSecret, $provided)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized cron secret']);
        exit;
    }
}

$argvList = $isCli ? ($argv ?? []) : [];
$dryRun = in_array('--dry-run', $argvList, true);
$limit = 200;
foreach ($argvList as $arg) {
    if (preg_match('/^--limit=(\d+)$/', (string)$arg, $m)) {
        $limit = max(1, min(1000, (int)$m[1]));
    }
}

$result = [
    'status' => 'ok',
    'dry_run' => $dryRun,
    'faq_synced' => 0,
    'announcements_synced' => 0,
    'errors' => [],
];

// Pastikan tabel pengetahuan tersedia (live chat mungkin belum pernah dipakai).
try {
    initLiveChatTables($pdo);
} catch (Throwable $e) {
    // Abaikan; dicek ulang di bawah.
}
try {
    $pdo->query('SELECT 1 FROM sentinel_nlp_knowledge LIMIT 1');
} catch (Throwable $e) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `sentinel_nlp_knowledge` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `question` VARCHAR(500) NOT NULL,
                `answer` TEXT NOT NULL,
                `category` VARCHAR(100) NOT NULL DEFAULT 'pembelajaran_mandiri',
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uk_snk_question` (`question`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e2) {
        $result['status'] = 'error';
        $result['errors'][] = 'Tabel sentinel_nlp_knowledge tidak tersedia: ' . $e2->getMessage();
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(1);
    }
}

$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
if ($driver === 'sqlite') {
    $upsert = $pdo->prepare("
        INSERT INTO sentinel_nlp_knowledge (question, answer, category, updated_at)
        VALUES (?, ?, ?, datetime('now'))
        ON CONFLICT(question) DO UPDATE SET
            answer = excluded.answer,
            category = excluded.category,
            updated_at = datetime('now')
    ");
} else {
    $upsert = $pdo->prepare("
        INSERT INTO sentinel_nlp_knowledge (question, answer, category, updated_at)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            answer = VALUES(answer),
            category = VALUES(category),
            updated_at = NOW()
    ");
}

// 1. FAQ yang sudah dipublikasikan.
try {
    $stmt = $pdo->query("SELECT question, answer, category FROM faqs WHERE is_published = 1 ORDER BY id ASC LIMIT " . (int)$limit);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $question = trim((string)($row['question'] ?? ''));
        $answer = trim((string)($row['answer'] ?? ''));
        if ($question === '' || $answer === '') {
            continue;
        }
        $category = 'faq:' . (mb_substr(trim((string)($row['category'] ?? 'umum')) ?: 'umum', 0, 80));
        if (!$dryRun) {
            $upsert->execute([mb_substr($question, 0, 480), $answer, $category]);
        }
        $result['faq_synced']++;
    }
} catch (Throwable $e) {
    $result['errors'][] = 'FAQ: ' . $e->getMessage();
}

// 2. Pengumuman terbit yang belum kedaluwarsa.
try {
    $nowExpression = $driver === 'sqlite' ? "datetime('now')" : 'NOW()';
    $stmt = $pdo->query("
        SELECT title, content, category
        FROM announcements
        WHERE status = 'published'
          AND (expires_at IS NULL OR expires_at >= {$nowExpression})
        ORDER BY id DESC
        LIMIT " . (int)$limit
    );
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $title = trim((string)($row['title'] ?? ''));
        $content = trim(strip_tags((string)($row['content'] ?? '')));
        if ($title === '' || $content === '') {
            continue;
        }
        $question = mb_substr('Apa isi pengumuman "' . $title . '"?', 0, 480);
        $answer = localAiSummarize($content, 4);
        $category = 'pengumuman:' . (mb_substr(trim((string)($row['category'] ?? 'umum')) ?: 'umum', 0, 80));
        if (!$dryRun) {
            $upsert->execute([$question, $answer, $category]);
        }
        $result['announcements_synced']++;
    }
} catch (Throwable $e) {
    $result['errors'][] = 'Pengumuman: ' . $e->getMessage();
}

if ($result['errors']) {
    $result['status'] = 'partial';
}

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit($result['status'] === 'error' ? 1 : 0);
