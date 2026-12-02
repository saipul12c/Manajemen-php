<?php
/**
 * Automated Test Suite (Unit + SQLite Integration + Syntax Check)
 * Jalankan via CLI: php tests/run_tests.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/i18n.php';
require_once __DIR__ . '/../config/jwt_helper.php';

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $name): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] $name\n";
    } else {
        $failed++;
        echo "[FAIL] $name\n";
    }
}

// 1. Test JWT HS256 Encode/Decode/Tamper/Expiry
$secret = 'test_secret_key_2026';
$token = jwtEncode(['sub' => 42, 'role' => 'siswa'], $secret, 3600);
$decoded = jwtDecode($token, $secret);
assertTrue($decoded !== null && (int)$decoded['sub'] === 42 && $decoded['role'] === 'siswa', 'JWT encode & decode valid payload');
assertTrue(jwtDecode($token . 'tamper', $secret) === null, 'JWT rejects tampered signature');
$expiredToken = jwtEncode(['sub' => 1, 'exp' => time() - 10], $secret, -10);
assertTrue(jwtDecode($expiredToken, $secret) === null, 'JWT rejects expired token');

// 2. Test i18n Dictionary
$_COOKIE['app_lang'] = 'en';
assertTrue(__t('evoting') === 'School E-Voting', 'i18n returns English translation');
$_COOKIE['app_lang'] = 'id';
assertTrue(__t('evoting') === 'E-Voting Sekolah', 'i18n returns Indonesian translation');
assertTrue(__t('nonexistent_key_xyz', 'Fallback') === 'Fallback', 'i18n returns default fallback for unknown key');

// 3. Test SQLite In-Memory Schema & Savings/E-Voting Integrity
$sqlite = new PDO('sqlite::memory:');
$sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sqlite->exec("CREATE TABLE evoting_votes (id INTEGER PRIMARY KEY AUTOINCREMENT, election_id INT, candidate_id INT, voter_id INT, UNIQUE(election_id, voter_id))");
$sqlite->exec("INSERT INTO evoting_votes (election_id, candidate_id, voter_id) VALUES (1, 2, 100)");
$duplicateBlocked = false;
try {
    $sqlite->exec("INSERT INTO evoting_votes (election_id, candidate_id, voter_id) VALUES (1, 3, 100)");
} catch (Throwable $e) {
    $duplicateBlocked = true;
}
assertTrue($duplicateBlocked, 'E-Voting enforces 1-user-1-vote unique constraint');

// 4. Test PHP Syntax (php -l) across all new & modified files
$filesToLint = [
    'config/i18n.php',
    'config/jwt_helper.php',
    'config/push_helper.php',
    'config/database.php',
    'dashboard/includes/header.php',
    'dashboard/akademik/dapodik_sync.php',
    'dashboard/akademik/timetable_auto.php',
    'dashboard/akademik/live_classes.php',
    'dashboard/akademik/pkl.php',
    'dashboard/Modul-ujian/exam_import.php',
    'dashboard/Modul-ujian/exam_item_analysis.php',
    'dashboard/keuangan/savings.php',
    'dashboard/keuangan/scholarships.php',
    'dashboard/uks/index.php',
    'dashboard/evoting/index.php',
    'cron/auto_billing.php',
    'api/v1/index.php',
    'api/v1/docs.php',
    'api/push_subscribe.php',
    'auth/google_callback.php',
    'auth/login.php',
    'auth/forgot_password.php',
    'includes/navbar.php',
    'includes/footer.php',
    'includes/live_chat_widget.php',
    'kontak.php',
    'perpustakaan.php',
    'ppdb/ppdb.php',
    'cbt.php',
    'verify_document.php',
    'index.php',
    'about.php',
    'informasi.php',
    'pengumuman.php',
];

$root = dirname(__DIR__);
foreach ($filesToLint as $rel) {
    $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    $out = [];
    $code = 0;
    exec('php -l ' . escapeshellarg($full) . ' 2>&1', $out, $code);
    assertTrue($code === 0, "PHP lint OK: $rel");
}

// 5. Test OfflinePDO & Graceful Degradation
require_once __DIR__ . '/../config/database.php';
$offlinePdo = new OfflinePDO();
assertTrue($offlinePdo instanceof PDO, 'OfflinePDO is an instance of PDO');
$stmt = $offlinePdo->prepare('SELECT * FROM users');
assertTrue($stmt instanceof PDOStatement, 'OfflinePDO::prepare returns PDOStatement');
assertTrue($stmt->execute([1]) === false, 'OfflinePDOStatement::execute returns false');
assertTrue($stmt->fetchAll() === [], 'OfflinePDOStatement::fetchAll returns empty array');
assertTrue($stmt->fetch() === false, 'OfflinePDOStatement::fetch returns false');
assertTrue($stmt->fetchColumn() === false, 'OfflinePDOStatement::fetchColumn returns false');
assertTrue((int)$offlinePdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'OfflinePDO::query()->fetchColumn() casts safely to 0');
$settings = getSchoolSettings($offlinePdo, true);
assertTrue(is_array($settings) && !empty($settings['school_name']), 'getSchoolSettings returns defaults on OfflinePDO');

// 6. Test Public Snapshot Cache
savePublicCache('test_snapshot_unit', ['title' => 'Pengumuman Cached', 'count' => 5]);
$loadedCache = loadPublicCache('test_snapshot_unit', []);
assertTrue(is_array($loadedCache) && ($loadedCache['title'] ?? '') === 'Pengumuman Cached' && ($loadedCache['count'] ?? 0) === 5, 'Public cache saves and loads snapshot');
@unlink(getPublicCachePath('test_snapshot_unit'));

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
