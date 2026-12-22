<?php
/**
 * Automated Test Suite (Unit + SQLite Integration + Syntax Check)
 * Jalankan via CLI: php tests/run_tests.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/i18n.php';
require_once __DIR__ . '/../config/jwt_helper.php';
require_once __DIR__ . '/../config/push_helper.php';
require_once __DIR__ . '/../config/live_class_helper.php';
require_once __DIR__ . '/../config/feature_helper.php';
require_once __DIR__ . '/../config/payment_helper.php';
require_once __DIR__ . '/../config/mail_helper.php';
require_once __DIR__ . '/../config/payroll_helper.php';
require_once __DIR__ . '/../config/sms_helper.php';
require_once __DIR__ . '/../config/evoting_helper.php';
require_once __DIR__ . '/../config/kantin_helper.php';
require_once __DIR__ . '/../config/kantin_partner_helper.php';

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

// 0. Official-letter catalog and recipient constraints
$letterCatalog = getOfficialLetterCatalog();
$letterTypes = [];
foreach ($letterCatalog as $categoryItems) {
    $letterTypes = array_merge($letterTypes, array_keys($categoryItems));
}
$selfServiceTypes = getSelfServiceLetterTypes();
assertTrue(count($letterTypes) === 23 && count(array_unique($letterTypes)) === 23, 'Official letter catalog contains 23 unique types');
assertTrue(count($selfServiceTypes) === 14 && count(array_diff($selfServiceTypes, $letterTypes)) === 0, 'Self-service letters are a subset of the staff catalog');
assertTrue(in_array('Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)', $selfServiceTypes, true), 'Guardian income declaration is available for self-service requests');
assertTrue(getExternalRecipientLetterTypes() === ['Surat Edaran Resmi Sekolah', 'Surat Permohonan Kerjasama / Kunjungan Luar'], 'Only approved institutional letters allow external recipients');
assertTrue(isOfficialLetterRecipientRoleAllowed('Surat Keterangan Aktif Siswa', 'siswa'), 'Student certificates can target students');
assertTrue(!isOfficialLetterRecipientRoleAllowed('Surat Keterangan Domisili Siswa (Data Sekolah)', 'guru'), 'Student-only certificates reject non-student recipients');
assertTrue(!isOfficialLetterRecipientRoleAllowed('Surat Keterangan Aktif Siswa', 'orang_tua'), 'Staff-issued letters reject parent accounts as document subjects');
assertTrue(getOfficialLetterCodePrefix('Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah') === '421.4/SKTM', 'SKTM archive and print numbers use the correct classification');
assertTrue(getOfficialLetterCodePrefix('Surat Keterangan Lulus (SKL) Sementara') === '421.3/SKL', 'SKL archive and print numbers do not collide with SK Kepala Sekolah');
$allLetterTypesHaveNumberCodes = true;
foreach ($letterTypes as $letterType) {
    if (getOfficialLetterCodePrefix($letterType) === '421.3/SRT') {
        $allLetterTypesHaveNumberCodes = false;
        break;
    }
}
assertTrue($allLetterTypesHaveNumberCodes, 'Every catalog letter type has a defined classification prefix');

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

// 2b. Paritas kamus: setiap kunci wajib ada di kedua bahasa.
$idDict = require __DIR__ . '/../lang/id.php';
$enDict = require __DIR__ . '/../lang/en.php';
assertTrue(array_diff_key($idDict, $enDict) === [], 'i18n Indonesian dictionary has no keys missing from English');
assertTrue(array_diff_key($enDict, $idDict) === [], 'i18n English dictionary has no keys missing from Indonesian');
assertTrue(!in_array('', array_map('strval', $idDict), true) && !in_array('', array_map('strval', $enDict), true), 'i18n dictionaries contain no empty translations');
assertTrue(str_contains(__tf('home.quick_info_sub', ['count' => 3]), '3'), 'i18n interpolation fills :placeholders');
assertTrue(json_decode(i18nJs(['home' => 'pub.home']), true)['home'] === __t('pub.home'), 'i18n exports a JS dictionary object');

// 2b. Test Push Subscription Endpoint Validation
assertTrue(isAllowedWebPushEndpoint('https://fcm.googleapis.com/fcm/send/test'), 'Web Push allows the FCM push service');
assertTrue(isAllowedWebPushEndpoint('https://updates.push.services.mozilla.com/wpush/v2/test'), 'Web Push allows the Mozilla push service');
assertTrue(!isAllowedWebPushEndpoint('https://127.0.0.1/admin'), 'Web Push rejects private IP endpoints');
assertTrue(!isAllowedWebPushEndpoint('https://example.com/push'), 'Web Push rejects unrecognized push endpoints');

$pushRecipientsPdo = new PDO('sqlite::memory:');
$pushRecipientsPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pushRecipientsPdo->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT NOT NULL, class_id INTEGER);
    CREATE TABLE parent_students (parent_id INTEGER NOT NULL, student_id INTEGER NOT NULL);
    INSERT INTO users (id, role, class_id) VALUES
        (1, 'administrator', NULL),
        (2, 'guru', NULL),
        (3, 'siswa', 10),
        (4, 'siswa', 20),
        (5, 'orang_tua', NULL),
        (6, 'orang_tua', NULL);
    INSERT INTO parent_students (parent_id, student_id) VALUES (5, 3), (6, 4);
");
$classParents = getAnnouncementPushRecipientIds($pushRecipientsPdo, 'orang_tua', 10, 1);
sort($classParents);
assertTrue($classParents === [5], 'Class announcement targets only parents with a child in that class');
$classStudents = getAnnouncementPushRecipientIds($pushRecipientsPdo, 'siswa', 10, 1);
sort($classStudents);
assertTrue($classStudents === [3], 'Class announcement targets only students in that class');
$studentFamily = getStudentFamilyPushRecipientIds($pushRecipientsPdo, 3);
sort($studentFamily);
assertTrue($studentFamily === [3, 5], 'Payment notifications target the student and linked parent');

$featurePdo = new PDO('sqlite::memory:');
$featurePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$featurePdo->exec("
    CREATE TABLE school_feature_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL);
    INSERT INTO school_feature_settings (setting_key, setting_value) VALUES ('risk_thresholds', '{\"absence_days\":3}');
    CREATE TABLE support_sla_policies (category TEXT, priority TEXT, first_response_minutes INTEGER, resolution_minutes INTEGER, is_active INTEGER);
    INSERT INTO support_sla_policies VALUES ('general', 'normal', 10, 120, 1);
    CREATE TABLE integration_sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, integration_code TEXT NOT NULL, direction TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'running', initiated_by INTEGER, request_id TEXT
    );
    CREATE TABLE privacy_access_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, actor_id INTEGER, subject_user_id INTEGER,
        data_category TEXT, action TEXT, reason TEXT, ip_address TEXT
    );
    CREATE TABLE notification_preferences (
        user_id INTEGER, category TEXT, in_app_enabled INTEGER, push_enabled INTEGER,
        PRIMARY KEY (user_id, category)
    );
    CREATE TABLE user_notifications (
        id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, category TEXT, title TEXT, body TEXT,
        target_url TEXT, push_status TEXT, push_attempted_at TEXT, push_error TEXT
    );
    CREATE TABLE workflow_approvals (
        id INTEGER PRIMARY KEY AUTOINCREMENT, workflow_type TEXT, record_id INTEGER, action TEXT,
        requested_by INTEGER, approver_role TEXT, status TEXT, payload_json TEXT, decision_notes TEXT,
        decided_by INTEGER, decided_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE workflow_approval_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT, approval_id INTEGER, actor_id INTEGER,
        event_type TEXT, notes TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
    );
    INSERT INTO notification_preferences VALUES (21, 'service', 1, 0), (22, 'service', 0, 0);
    CREATE TABLE mail_archives (agenda_no TEXT);
");
$featurePdo->exec("INSERT INTO mail_archives (agenda_no) VALUES ('AG-OUT/" . date('Y/m') . "/001'), ('AG-OUT/" . date('Y/m') . "/003')");
assertTrue(generateNextAgendaNumber($featurePdo, 'keluar') === 'AG-OUT/' . date('Y/m') . '/004', 'Next agenda number uses the highest existing number');
assertTrue(formatRomanMonth(1) === 'I' && formatRomanMonth(12) === 'XII', 'Letter month formatting uses roman numerals');
$riskSettings = getSchoolFeatureSetting($featurePdo, 'risk_thresholds', ['absence_days' => 5, 'score' => 60]);
assertTrue($riskSettings['absence_days'] === 3 && $riskSettings['score'] === 60, 'Feature setting JSON merges with defaults');
$slaStart = time();
$sla = getSupportSlaDeadlines($featurePdo, 'facilities', 'normal');
$slaDelta = strtotime($sla['first_response_due_at']) - $slaStart;
assertTrue($slaDelta >= 599 && $slaDelta <= 602, 'Support SLA falls back to general policy and calculates deadline');
$syncRunId = startIntegrationSyncRun($featurePdo, 'dapodik_csv_students', 'import', 7);
assertTrue($syncRunId === 1, 'Integration sync run creates a traceable run ID');
$_SESSION['user_id'] = 7;
recordSensitiveDataAccess($featurePdo, 12, 'student_profile_360', 'view', 'Unit test');
assertTrue((int)$featurePdo->query('SELECT COUNT(*) FROM privacy_access_logs')->fetchColumn() === 1, 'Sensitive data access is auditable');
queueWorkflowApproval($featurePdo, 'news', 101, 'publish', 31, 'administrator_or_staff');
$pendingWorkflow = getPendingWorkflowApproval($featurePdo, 'news', 101, 'publish');
assertTrue($pendingWorkflow !== null && (int)$pendingWorkflow['requested_by'] === 31, 'Workflow approval stores its maker identity');
$selfApprovalBlocked = false;
try {
    decideWorkflowApproval($featurePdo, (int)$pendingWorkflow['id'], 31, 'approved');
} catch (RuntimeException $e) {
    $selfApprovalBlocked = true;
}
assertTrue($selfApprovalBlocked, 'Maker cannot approve their own workflow request');
decideWorkflowApproval($featurePdo, (int)$pendingWorkflow['id'], 32, 'approved');
queueWorkflowApproval($featurePdo, 'news', 101, 'publish', 33, 'administrator_or_staff');
queueWorkflowApproval($featurePdo, 'news', 101, 'publish', 34, 'administrator_or_staff');
$workflowStatuses = $featurePdo->query("SELECT status FROM workflow_approvals ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
assertTrue($workflowStatuses === ['approved', 'cancelled', 'pending'], 'New workflow submission cancels older pending requests and records history');
sendUserNotification($featurePdo, [21], 'service', 'Ticket update', 'Saved in inbox', 'support_tickets.php?id=1');
sendUserNotification($featurePdo, [22], 'service', 'Disabled update', 'Not saved', 'support_tickets.php?id=2');
$savedNotice = $featurePdo->query("SELECT push_status, target_url FROM user_notifications WHERE user_id = 21")->fetch(PDO::FETCH_ASSOC);
assertTrue($savedNotice['push_status'] === 'skipped' && $savedNotice['target_url'] === 'support_tickets.php?id=1', 'Notification preference stores in-app-only notices and internal URL');
assertTrue((int)$featurePdo->query('SELECT COUNT(*) FROM user_notifications WHERE user_id = 22')->fetchColumn() === 0, 'Disabled in-app and push preferences suppress notification');
assertTrue(sanitizePushTargetUrl('keuangan/payments.php') === 'keuangan/payments.php', 'Internal push target URL is preserved');
assertTrue(sanitizePushTargetUrl('https://evil.example/phish') === '' && sanitizePushTargetUrl('//evil.example') === '' && sanitizePushTargetUrl('../secret.php') === '' && sanitizePushTargetUrl('javascript:alert(1)') === '', 'External/dangerous push target URLs are rejected');

$payrollDeductions = calculatePayrollDeductions(5000000, []);
assertTrue(abs(($payrollDeductions['bpjs_health'] + $payrollDeductions['bpjs_jht'] + $payrollDeductions['bpjs_jp']) - 200000) < 0.01, 'Payroll BPJS employee deductions use configured percentages');
assertTrue(abs($payrollDeductions['pph21'] - 15000) < 0.01, 'Payroll PPh21 estimate uses progressive brackets after PTKP');
assertTrue(abs($payrollDeductions['total'] - 215000) < 0.01, 'Payroll total deduction combines BPJS and PPh21');
$payrollNoTax = calculatePayrollDeductions(5000000, ['pph21_enabled' => '0']);
assertTrue($payrollNoTax['pph21'] === 0.0 && abs($payrollNoTax['total'] - 200000) < 0.01, 'Payroll PPh21 can be disabled while BPJS stays');
assertTrue(normalizePhoneE164('081234567890') === '+6281234567890' && normalizePhoneE164('') === '', 'SMS phone normalization converts local numbers to E.164');

$featurePdo->exec("CREATE TABLE IF NOT EXISTS external_apis (api_code TEXT PRIMARY KEY, api_key TEXT, api_secret TEXT, endpoint_url TEXT, environment TEXT, auth_type TEXT, auth_header_name TEXT, payload_template TEXT, is_active INTEGER)");
$featurePdo->exec("DELETE FROM external_apis");
$featurePdo->exec("INSERT INTO external_apis VALUES ('payment_gateway', 'SB-Mid-server-demo-token', 'SB-Mid-client-demo-token', 'https://app.sandbox.midtrans.com/snap/v1/transactions', 'sandbox', 'basic', 'Authorization', '', 1)");
assertTrue(isMidtransConfigured($featurePdo) === false, 'Midtrans stays disabled with unconfigured placeholder server key');
$midtransDisabled = createMidtransTransaction($featurePdo, ['id' => 1, 'title' => 'SPP', 'amount' => 100000, 'student_id' => 5], ['name' => 'Siswa Uji', 'email' => 'siswa@example.com', 'phone' => '0812'], 100000, 'https://sekolah.example/dashboard/keuangan/payments.php');
assertTrue(($midtransDisabled['disabled'] ?? false) === true && ($midtransDisabled['success'] ?? true) === false, 'Midtrans charge creation short-circuits when not configured');
$featurePdo->exec("UPDATE external_apis SET api_key = 'SB-Mid-server-realkey123' WHERE api_code = 'payment_gateway'");
assertTrue(isMidtransConfigured($featurePdo) === true, 'Midtrans enables with a real server key on the Snap endpoint');

$featurePdo->exec("INSERT INTO external_apis VALUES ('email_service', 'SG.demo_sendgrid_token_example', '', 'https://api.sendgrid.com/v3/mail/send', 'production', 'bearer', 'Authorization', '', 1)");
$emailDisabled = sendTransactionalEmail($featurePdo, 'wali@example.com', 'Uji', 'Isi uji');
assertTrue(($emailDisabled['disabled'] ?? false) === true && ($emailDisabled['success'] ?? true) === false, 'Transactional email stays disabled with unconfigured placeholder API key');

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

// 3b. E-Voting helpers: schedule, eligibility, result visibility & anonymous ballots
assertTrue(normalizeEvotingTargetRole('SISWA') === 'siswa', 'E-Voting normalizes target role case');
assertTrue(normalizeEvotingTargetRole('orang_tua') === 'orang_tua', 'E-Voting accepts guardian target role');
assertTrue(normalizeEvotingTargetRole('hacker') === 'siswa', 'E-Voting falls back to student target for unknown roles');

$scheduleOk = parseEvotingSchedule('2026-12-20T08:00', '2026-12-20T12:00');
assertTrue($scheduleOk['ok'] && $scheduleOk['end_ts'] > $scheduleOk['start_ts'], 'E-Voting accepts a valid schedule');
$scheduleReversed = parseEvotingSchedule('2026-12-20T12:00', '2026-12-20T08:00');
assertTrue(!$scheduleReversed['ok'] && $scheduleReversed['error'] !== '', 'E-Voting rejects end before start');
assertTrue(!parseEvotingSchedule('', '')['ok'], 'E-Voting rejects an empty schedule');

$openElection = [
    'status' => 'active',
    'start_at' => '2026-12-20 08:00:00',
    'end_at' => '2026-12-20 12:00:00',
    'target_role' => 'siswa',
    'target_class_id' => null,
];
$midElectionTs = strtotime('2026-12-20 10:00:00');
assertTrue(isEvotingOpen($openElection, $midElectionTs), 'E-Voting is open inside its time window');
assertTrue(!isEvotingOpen($openElection, strtotime('2026-12-20 07:59:59')), 'E-Voting is closed before it starts');
assertTrue(!isEvotingOpen($openElection, strtotime('2026-12-20 12:00:01')), 'E-Voting is closed after it ends');
assertTrue(!isEvotingOpen(['status' => 'closed'] + $openElection, $midElectionTs), 'E-Voting respects the closed status');

assertTrue(canRoleVoteInEvoting($openElection, 'siswa', 10, $midElectionTs), 'E-Voting allows the targeted role to vote');
assertTrue(!canRoleVoteInEvoting($openElection, 'guru', null, $midElectionTs), 'E-Voting rejects roles outside the target');
$classElection = $openElection;
$classElection['target_class_id'] = 10;
assertTrue(canRoleVoteInEvoting($classElection, 'siswa', 10, $midElectionTs), 'E-Voting allows a student from the targeted class');
assertTrue(!canRoleVoteInEvoting($classElection, 'siswa', 11, $midElectionTs), 'E-Voting rejects a student from another class');

assertTrue(!shouldRevealEvotingResults($openElection, false, false, $midElectionTs), 'E-Voting hides results from a non-voter while open');
assertTrue(shouldRevealEvotingResults($openElection, true, false, $midElectionTs), 'E-Voting reveals results after voting');
assertTrue(shouldRevealEvotingResults($openElection, false, true, $midElectionTs), 'E-Voting reveals results to managers');
assertTrue(shouldRevealEvotingResults($openElection, false, false, strtotime('2026-12-21 00:00:00')), 'E-Voting reveals results after closing');

$tally = tallyEvotingCandidates([['total_votes' => 3], ['total_votes' => 1], ['total_votes' => 0]]);
assertTrue($tally['total'] === 4 && $tally['rows'][0]['pct'] == 75.0 && $tally['rows'][2]['pct'] == 0.0, 'E-Voting tally computes totals and percentages');
$emptyTally = tallyEvotingCandidates([]);
assertTrue($emptyTally['total'] === 0 && $emptyTally['rows'] === [], 'E-Voting tally is empty-safe');

[$eligibleWhere, $eligibleParams] = evotingEligibleWhere(['target_role' => 'siswa', 'target_class_id' => 10]);
assertTrue(str_contains($eligibleWhere, 'role = ?') && str_contains($eligibleWhere, 'class_id = ?') && $eligibleParams === ['siswa', 10], 'E-Voting audience query filters role and class');
[$allWhere, $allParams] = evotingEligibleWhere(['target_role' => 'semua']);
assertTrue(!str_contains($allWhere, 'role = ?') && $allParams === [], 'E-Voting audience query is unrestricted for everyone target');

$eligibleUsersDb = new PDO('sqlite::memory:');
$eligibleUsersDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$eligibleUsersDb->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, class_id INT)");
$eligibleUsersDb->exec("INSERT INTO users (id, role, class_id) VALUES (1, 'siswa', 10), (2, 'siswa', 11), (3, 'guru', NULL)");
$stmtEligible = $eligibleUsersDb->prepare("SELECT COUNT(*) FROM users WHERE {$eligibleWhere}");
$stmtEligible->execute($eligibleParams);
assertTrue((int)$stmtEligible->fetchColumn() === 1, 'E-Voting audience query runs and filters correctly');
$stmtEligibleAll = $eligibleUsersDb->prepare("SELECT COUNT(*) FROM users WHERE {$allWhere}");
$stmtEligibleAll->execute($allParams);
assertTrue((int)$stmtEligibleAll->fetchColumn() === 3, 'E-Voting audience query returns everyone for the everyone target');

$ballotDb = new PDO('sqlite::memory:');
$ballotDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ballotDb->exec("CREATE TABLE evoting_voters (id INTEGER PRIMARY KEY AUTOINCREMENT, election_id INT, voter_id INT, UNIQUE(election_id, voter_id))");
$ballotDb->exec("CREATE TABLE evoting_ballots (id INTEGER PRIMARY KEY AUTOINCREMENT, election_id INT, candidate_id INT, receipt TEXT UNIQUE)");
$ballotDb->exec("INSERT INTO evoting_voters (election_id, voter_id) VALUES (1, 100)");
$duplicateVoterBlocked = false;
try {
    $ballotDb->exec("INSERT INTO evoting_voters (election_id, voter_id) VALUES (1, 100)");
} catch (Throwable $e) {
    $duplicateVoterBlocked = true;
}
assertTrue($duplicateVoterBlocked, 'E-Voting participation enforces one vote per voter');
$ballotDb->exec("INSERT INTO evoting_ballots (election_id, candidate_id, receipt) VALUES (1, 2, 'RCPT-1')");
$ballotColumns = array_column($ballotDb->query("PRAGMA table_info(evoting_ballots)")->fetchAll(PDO::FETCH_ASSOC), 'name');
assertTrue(!in_array('voter_id', $ballotColumns, true), 'E-Voting ballots store no voter identity');

// 3c. Kantin helpers: limit semantics, periods, checkout, PIN & void integrity
assertTrue(kantinParseLimitInput('')['value'] === null, 'Kantin empty limit means unlimited');
assertTrue(kantinParseLimitInput('0')['value'] === 0.0, 'Kantin zero limit is kept as a blocking limit');
assertTrue(kantinParseLimitInput('5000')['value'] === 5000.0, 'Kantin parses a positive limit');
assertTrue(!kantinParseLimitInput('-1')['ok'], 'Kantin rejects a negative limit');
assertTrue(!kantinParseLimitInput('abc')['ok'], 'Kantin rejects a non-numeric limit');

$limitBlocked = kantinCanSpend(['daily' => 1000.0, 'weekly' => null, 'monthly' => null], ['daily' => 900.0, 'weekly' => 0.0, 'monthly' => 0.0], 200.0);
assertTrue(!$limitBlocked['ok'], 'Kantin blocks spending above the daily limit');
$zeroBlocked = kantinCanSpend(['daily' => 0.0, 'weekly' => null, 'monthly' => null], ['daily' => 0.0, 'weekly' => 0.0, 'monthly' => 0.0], 100.0);
assertTrue(!$zeroBlocked['ok'], 'Kantin zero limit blocks any spending');
$weeklyAllowed = kantinCanSpend(['daily' => null, 'weekly' => 5000.0, 'monthly' => null], ['daily' => 100.0, 'weekly' => 4000.0, 'monthly' => 100.0], 1000.0);
assertTrue($weeklyAllowed['ok'], 'Kantin allows spending within the weekly limit');

$remainingLimits = kantinRemainingLimits(['daily' => 1000.0, 'weekly' => null, 'monthly' => 0.0], ['daily' => 250.0, 'weekly' => 50.0, 'monthly' => 0.0]);
assertTrue($remainingLimits['daily'] === 750.0 && $remainingLimits['weekly'] === null && $remainingLimits['monthly'] === 0.0, 'Kantin computes remaining limits');

// 20 Desember 2026 adalah hari Minggu: minggu berjalan dimulai Senin 14 Desember.
$period = kantinPeriodStarts(strtotime('2026-12-20 10:00:00'));
assertTrue(date('Y-m-d', $period['daily']) === '2026-12-20' && date('Y-m-d', $period['weekly']) === '2026-12-14' && date('Y-m-d', $period['monthly']) === '2026-12-01', 'Kantin period starts use calendar day, Monday week and month');

assertTrue(kantinCartTotal([['price' => 1500.5, 'qty' => 2], ['price' => 250, 'qty' => 1]]) === 3251.0, 'Kantin cart total is rounded');

$kantinDb = new PDO('sqlite::memory:');
$kantinDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$kantinDb->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, role TEXT, status TEXT DEFAULT 'aktif')");
$kantinDb->exec("CREATE TABLE kantin_products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, category TEXT DEFAULT 'makanan', price REAL, stock INT, is_active INT DEFAULT 1, partner_id INT)");
$kantinDb->exec("CREATE TABLE kantin_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_code TEXT UNIQUE, student_id INT, officer_id INT, shift_id INT, total_amount REAL, payment_method TEXT, items_json TEXT, notes TEXT, status TEXT DEFAULT 'paid', void_reason TEXT, voided_by INT, voided_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$kantinDb->exec("CREATE TABLE kantin_shifts (id INTEGER PRIMARY KEY AUTOINCREMENT, shift_code TEXT UNIQUE, officer_id INT, status TEXT DEFAULT 'open', opening_notes TEXT, closing_notes TEXT, opened_at TEXT, closed_at TEXT)");
$kantinDb->exec("CREATE TABLE kantin_stock_movements (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INT, qty_change INT, movement_type TEXT, reference TEXT, officer_id INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$kantinDb->exec("CREATE TABLE student_savings_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INT UNIQUE, balance REAL DEFAULT 0, pin_hash TEXT, daily_spend_limit REAL, weekly_spend_limit REAL, monthly_spend_limit REAL, blocked_categories TEXT)");
$kantinDb->exec("CREATE TABLE student_savings_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INT, tx_type TEXT, amount REAL, balance_after REAL, description TEXT, officer_id INT, reference_type TEXT, reference_id INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$kantinDb->exec("CREATE TABLE student_savings_topups (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INT, amount REAL, gateway_order_id TEXT UNIQUE, gateway_status TEXT DEFAULT 'pending', payment_channel TEXT, created_by INT, paid_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$kantinDb->exec("CREATE TABLE parent_students (parent_id INT, student_id INT)");
$kantinDb->exec("INSERT INTO users (id, name, role, status) VALUES (10, 'Siswa Uji', 'siswa', 'aktif'), (11, 'Siswa Lain', 'siswa', 'aktif'), (5, 'Orang Tua Uji', 'orang_tua', 'aktif')");
$kantinDb->exec("INSERT INTO kantin_products (id, name, category, price, stock, is_active) VALUES (1, 'Roti', 'makanan', 5000, 10, 1), (2, 'Susu', 'minuman', 4000, 2, 1)");
$kantinDb->exec("INSERT INTO student_savings_accounts (student_id, balance) VALUES (10, 50000)");
$kantinDb->exec("INSERT INTO parent_students (parent_id, student_id) VALUES (5, 10)");

$shiftOpen = kantinOpenShift($kantinDb, 1, 'Shift pagi');
assertTrue($shiftOpen['ok'], 'Kantin opens a cashier shift');
$shiftId = (int)$shiftOpen['shift']['id'];
$secondOpen = kantinOpenShift($kantinDb, 1);
assertTrue(!$secondOpen['ok'], 'Kantin rejects a second open shift for the same officer');
$activeShiftRow = kantinActiveShift($kantinDb, 1);
assertTrue($activeShiftRow !== null && (int)$activeShiftRow['id'] === $shiftId, 'Kantin finds the active shift');

$checkout = kantinCheckout($kantinDb, 10, [['id' => 1, 'qty' => 2]], 'cashless_savings', null, '', 1);
assertTrue($checkout['ok'] && $checkout['total'] === 10000.0, 'Kantin checkout succeeds and prices come from the database');
assertTrue((float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn() === 40000.0, 'Kantin checkout deducts the wallet balance');
assertTrue((int)$kantinDb->query("SELECT stock FROM kantin_products WHERE id = 1")->fetchColumn() === 8, 'Kantin checkout reduces stock');
assertTrue((int)$kantinDb->query("SELECT COUNT(*) FROM kantin_stock_movements WHERE movement_type = 'sale'")->fetchColumn() === 1, 'Kantin checkout records a stock movement');
assertTrue((int)$kantinDb->query("SELECT COUNT(*) FROM kantin_orders")->fetchColumn() === 1, 'Kantin checkout records the order');
assertTrue((int)$kantinDb->query("SELECT COUNT(*) FROM student_savings_transactions t JOIN kantin_orders o ON o.id = t.reference_id WHERE t.reference_type = 'kantin_order'")->fetchColumn() === 1, 'Kantin checkout links the savings mutation to the order');
assertTrue((int)$kantinDb->query("SELECT shift_id FROM kantin_orders ORDER BY id ASC LIMIT 1")->fetchColumn() === $shiftId, 'Kantin checkout links the order to the open shift');

$checkoutStockFail = kantinCheckout($kantinDb, 10, [['id' => 2, 'qty' => 5]], 'cashless_savings', null, '', 1);
assertTrue(!$checkoutStockFail['ok'], 'Kantin checkout rejects insufficient stock');
assertTrue((float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn() === 40000.0, 'A failed checkout leaves the balance untouched');
assertTrue((int)$kantinDb->query("SELECT stock FROM kantin_products WHERE id = 2")->fetchColumn() === 2, 'A failed checkout leaves stock untouched');

$firstOrderId = (int)$kantinDb->query("SELECT id FROM kantin_orders ORDER BY id ASC LIMIT 1")->fetchColumn();
$kantinDb->prepare("UPDATE kantin_orders SET created_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $firstOrderId]);
$kantinDb->exec("UPDATE student_savings_accounts SET daily_spend_limit = 0 WHERE student_id = 10");
$checkoutLimitFail = kantinCheckout($kantinDb, 10, [['id' => 1, 'qty' => 1]], 'cashless_savings', null, '', 1);
assertTrue(!$checkoutLimitFail['ok'] && str_contains($checkoutLimitFail['message'], 'limit'), 'Kantin checkout enforces a zero daily limit');
$kantinDb->exec("UPDATE student_savings_accounts SET daily_spend_limit = 12000 WHERE student_id = 10");
$checkoutDailyFail = kantinCheckout($kantinDb, 10, [['id' => 1, 'qty' => 1]], 'cashless_savings', null, '', 1);
assertTrue(!$checkoutDailyFail['ok'], 'Kantin checkout enforces the daily limit against today spending');
$kantinDb->exec("UPDATE student_savings_accounts SET daily_spend_limit = NULL WHERE student_id = 10");

assertTrue(kantinParseBlockedCategories('makanan, Minuman, xxx') === ['makanan', 'minuman'], 'Kantin normalizes blocked categories');
$kantinDb->exec("UPDATE student_savings_accounts SET blocked_categories = 'makanan' WHERE student_id = 10");
$checkoutBlockedCategory = kantinCheckout($kantinDb, 10, [['id' => 1, 'qty' => 1]], 'cashless_savings', null, '', 1);
assertTrue(!$checkoutBlockedCategory['ok'] && str_contains($checkoutBlockedCategory['message'], 'diblokir'), 'Kantin checkout enforces parent-blocked categories');
$kantinDb->exec("UPDATE student_savings_accounts SET blocked_categories = NULL WHERE student_id = 10");

$kantinDb->prepare("UPDATE student_savings_accounts SET pin_hash = ? WHERE student_id = 10")->execute([password_hash('1234', PASSWORD_DEFAULT)]);
$checkoutWrongPin = kantinCheckout($kantinDb, 10, [['id' => 1, 'qty' => 1]], 'cashless_savings', '9999', '', 1);
assertTrue(!$checkoutWrongPin['ok'], 'Kantin checkout rejects a wrong wallet PIN');
$checkoutPin = kantinCheckout($kantinDb, 10, [['id' => 1, 'qty' => 1]], 'cashless_savings', '1234', '', 1);
assertTrue($checkoutPin['ok'], 'Kantin checkout accepts the correct wallet PIN');

$pinOrderId = (int)$kantinDb->query("SELECT id FROM kantin_orders ORDER BY id DESC LIMIT 1")->fetchColumn();
$stockBeforeVoid = (int)$kantinDb->query("SELECT stock FROM kantin_products WHERE id = 1")->fetchColumn();
$balanceBeforeVoid = (float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn();
$voidResult = kantinVoidOrder($kantinDb, $pinOrderId, 'Salah input', 1);
assertTrue($voidResult['ok'], 'Kantin void succeeds');
assertTrue((int)$kantinDb->query("SELECT stock FROM kantin_products WHERE id = 1")->fetchColumn() === $stockBeforeVoid + 1, 'Kantin void restores stock');
assertTrue((float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn() === $balanceBeforeVoid + 5000.0, 'Kantin void refunds the wallet');
$doubleVoid = kantinVoidOrder($kantinDb, $pinOrderId, 'Lagi', 1);
assertTrue(!$doubleVoid['ok'], 'Kantin void cannot run twice');
assertTrue((int)$kantinDb->query("SELECT COUNT(*) FROM student_savings_transactions WHERE reference_type = 'kantin_void'")->fetchColumn() === 1, 'Kantin void links the refund to the order');

$shiftTotals = kantinShiftTotals($kantinDb, $shiftId);
assertTrue($shiftTotals['tx_count'] === 2 && $shiftTotals['cashless'] === 10000.0 && $shiftTotals['void'] === 5000.0, 'Kantin shift recap separates paid, void and transaction count');
$wrongOfficerClose = kantinCloseShift($kantinDb, $shiftId, 2, '');
assertTrue(!$wrongOfficerClose['ok'], 'Kantin shift cannot be closed by another officer');
$shiftClose = kantinCloseShift($kantinDb, $shiftId, 1, 'Selesai');
assertTrue($shiftClose['ok'], 'Kantin closes the shift');
$doubleClose = kantinCloseShift($kantinDb, $shiftId, 1, 'Lagi');
assertTrue(!$doubleClose['ok'], 'Kantin shift cannot be closed twice');
assertTrue(kantinActiveShift($kantinDb, 1) === null, 'Kantin has no active shift after closing');

$kantinDb->exec("UPDATE kantin_orders SET created_at = '2026-12-20 10:00:00'");
$spentAfterVoid = kantinSpentByStudent($kantinDb, 10, strtotime('2026-12-20 12:00:00'));
assertTrue($spentAfterVoid['daily'] === 10000.0 && $spentAfterVoid['weekly'] === 10000.0 && $spentAfterVoid['monthly'] === 10000.0, 'Kantin spending recap excludes voided orders');

$limitAuthParent = kantinSaveLimitsFromRequest($kantinDb, 5, 'orang_tua', ['limit_student_id' => 10, 'daily_spend_limit' => '2000']);
assertTrue($limitAuthParent['ok'], 'Kantin lets a parent set their own child limit');
$limitAuthOther = kantinSaveLimitsFromRequest($kantinDb, 5, 'orang_tua', ['limit_student_id' => 11, 'daily_spend_limit' => '2000']);
assertTrue(!$limitAuthOther['ok'], 'Kantin rejects a parent setting another child limit');
$limitAuthTeacher = kantinSaveLimitsFromRequest($kantinDb, 3, 'guru', ['limit_student_id' => 10, 'daily_spend_limit' => '2000']);
assertTrue(!$limitAuthTeacher['ok'], 'Kantin rejects limit changes from non-managing roles');

$topupId = kantinCreateTopup($kantinDb, 10, 25000, 5);
$kantinDb->prepare("UPDATE student_savings_topups SET gateway_order_id = ? WHERE id = ?")->execute(['TOPUP-1-123', $topupId]);
$balanceBeforeTopup = (float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn();
$topupCredit = kantinCreditTopup($kantinDb, $topupId, 'TOPUP-1-123', 25000.0, 'qris');
assertTrue($topupCredit['ok'] && !$topupCredit['already'], 'Kantin top up credits the wallet');
assertTrue((float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn() === $balanceBeforeTopup + 25000.0, 'Kantin top up increases the balance');
assertTrue((int)$kantinDb->query("SELECT COUNT(*) FROM student_savings_transactions WHERE reference_type = 'savings_topup'")->fetchColumn() === 1, 'Kantin top up records a linked savings mutation');
assertTrue($kantinDb->query("SELECT gateway_status FROM student_savings_topups WHERE id = $topupId")->fetchColumn() === 'paid', 'Kantin top up marks the gateway payment as paid');
$repeatTopup = kantinCreditTopup($kantinDb, $topupId, 'TOPUP-1-123', 25000.0, 'qris');
assertTrue($repeatTopup['ok'] && $repeatTopup['already'], 'Kantin top up is idempotent for repeated callbacks');
assertTrue((float)$kantinDb->query("SELECT balance FROM student_savings_accounts WHERE student_id = 10")->fetchColumn() === $balanceBeforeTopup + 25000.0, 'Kantin top up does not double credit');

$topup2 = kantinCreateTopup($kantinDb, 10, 10000, 5);
$kantinDb->prepare("UPDATE student_savings_topups SET gateway_order_id = ? WHERE id = ?")->execute(['TOPUP-2-456', $topup2]);
assertTrue(!kantinCreditTopup($kantinDb, $topup2, 'TOPUP-2-456', 5000.0)['ok'], 'Kantin top up rejects a mismatched amount');
assertTrue(!kantinCreditTopup($kantinDb, $topup2, 'TOPUP-9-999', 10000.0)['ok'], 'Kantin top up rejects a wrong gateway order');

// 3d. Kemitraan kantin: validasi, banding maksimal 3x, akun otomatis & surat izin
$partnerInput = [
    'applicant_name' => 'Ibu Sari',
    'applicant_email' => 'sari@example.com',
    'applicant_phone' => '081234567890',
    'identity_no' => '3171234567890123',
    'business_name' => 'Kantin Sari',
    'business_type' => 'Kantin',
    'business_address' => 'Jl. Sekolah No. 1',
    'answers' => [
        'products' => 'Makanan ringan, minuman',
        'hygiene' => 'ya',
        'experience' => '5 tahun',
        'workers' => '3',
        'hours' => '07.00 - 15.00',
        'price_range' => '2000 - 15000',
        'health_commitment' => '1',
        'regulation_commitment' => '1',
    ],
    'consent' => '1',
];
$validPartner = kantinPartnerValidateApplication($partnerInput);
assertTrue($validPartner['ok'], 'Kantin partner application accepts complete data');
$missingConsent = $partnerInput;
unset($missingConsent['consent']);
assertTrue(!kantinPartnerValidateApplication($missingConsent)['ok'], 'Kantin partner application requires consent');
$badEmail = $partnerInput;
$badEmail['applicant_email'] = 'bukan-email';
assertTrue(isset(kantinPartnerValidateApplication($badEmail)['errors']['applicant_email']), 'Kantin partner application validates email');
$badNik = $partnerInput;
$badNik['identity_no'] = '123';
assertTrue(isset(kantinPartnerValidateApplication($badNik)['errors']['identity_no']), 'Kantin partner application validates NIK length');

$partnerDb = new PDO('sqlite::memory:');
$partnerDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$partnerDb->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT UNIQUE, password TEXT, role TEXT DEFAULT 'siswa', status TEXT DEFAULT 'aktif', phone TEXT)");
$partnerDb->exec("CREATE TABLE kantin_partners (id INTEGER PRIMARY KEY AUTOINCREMENT, application_code TEXT UNIQUE, user_id INT, applicant_name TEXT, applicant_email TEXT, applicant_phone TEXT, identity_no TEXT, business_name TEXT, business_type TEXT, business_address TEXT, document_url TEXT, answers_json TEXT, status TEXT DEFAULT 'pending', appeal_count INT DEFAULT 0, decision_note TEXT, decided_by INT, decided_at TEXT, permit_number TEXT, permit_code TEXT, permit_issued_at TEXT, permit_valid_until TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT)");
$partnerDb->exec("CREATE TABLE kantin_partner_appeals (id INTEGER PRIMARY KEY AUTOINCREMENT, partner_id INT, appeal_no INT, reason TEXT, status TEXT DEFAULT 'pending', decision_note TEXT, decided_by INT, decided_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(partner_id, appeal_no))");

$partnerApplication = kantinPartnerSubmitApplication($partnerDb, $validPartner['clean'], $validPartner['answers']);
assertTrue($partnerApplication['ok'] && $partnerApplication['code'] !== '', 'Kantin partner application is stored with a tracking code');
$duplicateApplication = kantinPartnerSubmitApplication($partnerDb, $validPartner['clean'], $validPartner['answers']);
assertTrue(!$duplicateApplication['ok'], 'Kantin partner rejects a duplicate application for the same email');

$partnerRow = kantinPartnerFindByCodeAndEmail($partnerDb, $partnerApplication['code'], 'sari@example.com');
assertTrue($partnerRow !== null, 'Kantin partner status can be looked up by code and email');
assertTrue(kantinPartnerFindByCodeAndEmail($partnerDb, $partnerApplication['code'], 'lain@example.com') === null, 'Kantin partner lookup rejects a wrong email');

$partnerId = (int)$partnerRow['id'];
$initialReject = kantinPartnerReject($partnerDb, $partnerId, 1, 'Dokumen kurang lengkap');
assertTrue($initialReject['ok'], 'Kantin partner application can be rejected with a note');
assertTrue(!kantinPartnerReject($partnerDb, $partnerId, 1, '')['ok'], 'Kantin partner rejection requires a note');

$partnerRow = kantinPartnerFindByCodeAndEmail($partnerDb, $partnerApplication['code'], 'sari@example.com');
assertTrue(kantinPartnerCanAppeal($partnerRow) && kantinPartnerAppealRemaining($partnerRow) === 3, 'Kantin partner can appeal three times after rejection');

for ($appealNo = 1; $appealNo <= 3; $appealNo++) {
    $appealResult = kantinPartnerSubmitAppeal($partnerDb, $partnerApplication['code'], 'sari@example.com', 'Banding ke-' . $appealNo);
    assertTrue($appealResult['ok'], 'Kantin partner appeal #' . $appealNo . ' is accepted');
    $appeals = kantinPartnerAppeals($partnerDb, $partnerId);
    $pendingAppeal = end($appeals);
    $rejectAppeal = kantinPartnerReject($partnerDb, $partnerId, 1, 'Banding ditolak', (int)$pendingAppeal['id']);
    assertTrue($rejectAppeal['ok'], 'Kantin partner appeal #' . $appealNo . ' can be rejected');
}

$partnerRow = kantinPartnerFindByCodeAndEmail($partnerDb, $partnerApplication['code'], 'sari@example.com');
assertTrue($partnerRow['status'] === 'exhausted', 'Kantin partner becomes final after the third rejected appeal');
assertTrue(!kantinPartnerCanAppeal($partnerRow), 'Kantin partner cannot appeal after three rejections');
assertTrue(!kantinPartnerSubmitAppeal($partnerDb, $partnerApplication['code'], 'sari@example.com', 'Banding keempat')['ok'], 'Kantin partner fourth appeal is rejected');
$reapply = kantinPartnerSubmitApplication($partnerDb, $validPartner['clean'], $validPartner['answers']);
assertTrue(!$reapply['ok'] && str_contains($reapply['message'], 'final'), 'Kantin partner with a final rejection cannot create a new account application');

$partnerInput2 = $partnerInput;
$partnerInput2['applicant_email'] = 'budi@example.com';
$partnerInput2['business_name'] = 'Kantin Budi';
$validPartner2 = kantinPartnerValidateApplication($partnerInput2);
$application2 = kantinPartnerSubmitApplication($partnerDb, $validPartner2['clean'], $validPartner2['answers']);
assertTrue($application2['ok'], 'Kantin partner second application is accepted');
$approveResult = kantinPartnerApprove($partnerDb, (int)$application2['id'], 1, 'Dokumen lengkap');
assertTrue($approveResult['ok'] && strlen((string)$approveResult['temp_password']) > 0, 'Kantin partner approval creates a temporary password');
$stmtApproved = $partnerDb->prepare("SELECT * FROM kantin_partners WHERE id = ? LIMIT 1");
$stmtApproved->execute([(int)$application2['id']]);
$approvedRow = $stmtApproved->fetch(PDO::FETCH_ASSOC);
assertTrue($approvedRow['status'] === 'approved' && str_starts_with((string)$approvedRow['permit_number'], '421.4/'), 'Kantin partner approval issues a permit number');
assertTrue(!empty($approvedRow['permit_code']) && $approvedRow['permit_valid_until'] !== null, 'Kantin partner approval issues a verification code and validity date');
$createdMitra = $partnerDb->query("SELECT role, email FROM users WHERE email = 'budi@example.com' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
assertTrue($createdMitra && $createdMitra['role'] === 'mitra_kantin', 'Kantin partner approval creates a mitra_kantin account');
assertTrue(!kantinPartnerApprove($partnerDb, (int)$application2['id'], 1, 'Lagi')['ok'], 'Kantin partner approval cannot run twice');

// 4. Test PHP Syntax (php -l) across all new & modified files
$filesToLint = [
    'config/i18n.php',
    'config/jwt_helper.php',
    'config/push_helper.php',
    'config/feature_helper.php',
    'config/payment_helper.php',
    'config/mail_helper.php',
    'config/live_class_helper.php',
    'config/zoom_helper.php',
    'dashboard/akademik/live_classes.php',
    'dashboard/akademik/live_class_detail.php',
    'cron/live_class_reminders.php',
    'cron/backup_database.php',
    'cron/retry_notifications.php',
    'cron/retention_cleanup.php',
    'cron/daily_reminders.php',
    'tracer_publik.php',
    'dashboard/sarpras/preventif.php',
    'dashboard/keuangan/bos_report.php',
    'dashboard/keuangan/payments.php',
    'api/payment_webhook.php',
    'config/database.php',
    'config/evoting_helper.php',
    'config/kantin_helper.php',
    'config/kantin_partner_helper.php',
    'cron/evoting_scheduler.php',
    'dashboard/includes/header.php',
    'dashboard/akademik/dapodik_sync.php',
    'dashboard/notifications.php',
    'dashboard/surat/requests.php',
    'dashboard/surat/request_print.php',
    'dashboard/surat/letter_registry.php',
    'dashboard/parent_overview.php',
    'dashboard/support_tickets.php',
    'dashboard/privacy_center.php',
    'dashboard/admin/student_risk.php',
    'dashboard/admin/competency_analytics.php',
    'dashboard/admin/sync_monitor.php',
    'dashboard/informasi/news.php',
    'dashboard/admin/student_360.php',
    'dashboard/akademik/timetable_auto.php',
    'dashboard/akademik/live_classes.php',
    'dashboard/akademik/pkl.php',
    'dashboard/Modul-ujian/exam_import.php',
    'dashboard/Modul-ujian/exam_item_analysis.php',
    'dashboard/keuangan/savings.php',
    'dashboard/kantin/index.php',
    'dashboard/kantin/receipt.php',
    'dashboard/kantin/closing.php',
    'dashboard/kantin/partners.php',
    'dashboard/kantin/partner.php',
    'dashboard/kantin/permit_print.php',
    'mitra_kantin.php',
    'verify_mitra_kantin.php',
    'dashboard/keuangan/scholarships.php',
    'dashboard/uks/index.php',
    'dashboard/evoting/index.php',
    'dashboard/ekskul/index.php',
    'dashboard/ekskul/detail.php',
    'dashboard/ekskul/attendance.php',
    'dashboard/ekskul/achievements.php',
    'dashboard/ekskul/print_certificate.php',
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

// 5a. Test helper modul ekstrakurikuler (normalisasi, kuota, hak akses sertifikat)
assertTrue(normalizeEkskulCategory('Wajib') === 'wajib' && normalizeEkskulCategory('PILIHAN') === 'pilihan' && normalizeEkskulCategory(null) === 'pilihan', 'Ekskul category normalizes legacy casing');
assertTrue(isEkskulMandatory('Wajib') && !isEkskulMandatory('pilihan'), 'Mandatory ekskul check is case-insensitive');
assertTrue(getEkskulPredicateLabel('A') === 'Sangat Baik' && getEkskulPredicateLabel('d') === 'Kurang' && getEkskulPredicateLabel('Z') === 'Baik', 'Ekskul predicate labels map A-D safely');

$ekskulPdo = new PDO('sqlite::memory:');
$ekskulPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ekskulPdo->exec("
    CREATE TABLE extracurricular_members (id INTEGER PRIMARY KEY AUTOINCREMENT, extracurricular_id INTEGER, student_id INTEGER, status TEXT);
    CREATE TABLE parent_students (parent_id INTEGER, student_id INTEGER);
    INSERT INTO extracurricular_members (extracurricular_id, student_id, status) VALUES (1, 10, 'aktif'), (1, 11, 'menunggu');
    INSERT INTO parent_students VALUES (5, 10), (5, 12);
");
assertTrue(hasEkskulQuota($ekskulPdo, 1, 2), 'Ekskul quota counts only active members');
$ekskulPdo->exec("INSERT INTO extracurricular_members (extracurricular_id, student_id, status) VALUES (1, 12, 'aktif')");
assertTrue(!hasEkskulQuota($ekskulPdo, 1, 2), 'Ekskul quota is exhausted by active members');
assertTrue(hasEkskulQuota($ekskulPdo, 1, 0), 'Zero max members means unlimited ekskul quota');
assertTrue(canAccessEkskulCertificate($ekskulPdo, 'siswa', 10, 10), 'Student can access their own certificate');
assertTrue(!canAccessEkskulCertificate($ekskulPdo, 'siswa', 10, 11), 'Student cannot access another student certificate');
assertTrue(canAccessEkskulCertificate($ekskulPdo, 'orang_tua', 5, 12), 'Parent can access their child certificate');
assertTrue(!canAccessEkskulCertificate($ekskulPdo, 'orang_tua', 5, 11), 'Parent cannot access an unrelated student certificate');
assertTrue(canAccessEkskulCertificate($ekskulPdo, 'guru', 99, 11), 'Teacher can access any school certificate');

// 5b. Test helper modul Kelas Live (validasi URL, status, durasi, akses)
assertTrue(normalizeLiveClassMeetingUrl('https://meet.jit.si/MJP-TEST') === 'https://meet.jit.si/MJP-TEST', 'Live class accepts a valid https meeting URL');
assertTrue(normalizeLiveClassMeetingUrl('javascript:alert(1)') === null && normalizeLiveClassMeetingUrl('//evil.example') === null && normalizeLiveClassMeetingUrl('') === null, 'Live class rejects non-http(s) meeting URLs');
$lcLive = ['status' => 'live', 'scheduled_at' => date('Y-m-d H:i:s', time() - 600), 'duration_minutes' => 60];
assertTrue(isLiveClassJoinable($lcLive), 'Live session is joinable while live');
$lcEnded = ['status' => 'ended', 'scheduled_at' => date('Y-m-d H:i:s'), 'duration_minutes' => 60];
assertTrue(!isLiveClassJoinable($lcEnded), 'Ended session is not joinable');
$lcFuture = ['status' => 'scheduled', 'scheduled_at' => date('Y-m-d H:i:s', time() + 86400), 'duration_minutes' => 60];
assertTrue(!isLiveClassJoinable($lcFuture), 'Far-future session is not joinable yet');
$lcSoon = ['status' => 'scheduled', 'scheduled_at' => date('Y-m-d H:i:s', time() + 300), 'duration_minutes' => 60];
assertTrue(isLiveClassJoinable($lcSoon), 'Session is joinable within 15 minutes of start');
assertTrue(calculateLiveClassMinutes(date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s')) === 60, 'Live class duration calculates 60 minutes');
assertTrue(calculateLiveClassMinutes(null) === 0, 'Live class duration is zero without join time');
assertTrue(getLiveClassStatusLabel('live') === 'Berlangsung' && getLiveClassStatusLabel('unknown') === 'Dijadwalkan', 'Live class status labels fall back safely');

$lcPdo = new PDO('sqlite::memory:');
$lcPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$lcPdo->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, class_id INTEGER);
    CREATE TABLE parent_students (parent_id INTEGER, student_id INTEGER);
    INSERT INTO users (id, role, class_id) VALUES (1, 'administrator', NULL), (2, 'guru', NULL), (3, 'siswa', 10), (4, 'siswa', 20), (5, 'orang_tua', NULL), (6, 'orang_tua', NULL);
    INSERT INTO parent_students (parent_id, student_id) VALUES (5, 3), (6, 4);
");
$lcRow = ['id' => 1, 'class_id' => 10, 'teacher_id' => 2, 'status' => 'live', 'scheduled_at' => date('Y-m-d H:i:s'), 'duration_minutes' => 60, 'meeting_url' => 'https://meet.jit.si/MJP-TEST'];
assertTrue(canAccessLiveClass($lcPdo, $lcRow, 'siswa', 3), 'Student can access a session for their class');
assertTrue(!canAccessLiveClass($lcPdo, $lcRow, 'siswa', 4), 'Student cannot access another class session');
assertTrue(canAccessLiveClass($lcPdo, $lcRow, 'orang_tua', 5), 'Parent can access their child class session');
assertTrue(!canAccessLiveClass($lcPdo, $lcRow, 'orang_tua', 6), 'Parent cannot access an unrelated class session');
assertTrue(canManageLiveClass($lcRow, 'guru', 2) && !canManageLiveClass($lcRow, 'guru', 9) && canManageLiveClass($lcRow, 'administrator', 1), 'Live class management follows teacher ownership and admin rights');

// 5b. Test WhatsApp sender disabled path (database.php sudah dimuat di atas)
$waDisabled = sendWhatsAppNotification($featurePdo, '081234567890', 'Penerima Uji', 'Pesan uji WA', 'sistem');
assertTrue(($waDisabled['disabled'] ?? false) === true && ($waDisabled['success'] ?? true) === false, 'WhatsApp sender reports disabled when no gateway token is configured');

// 5c. Sentinel personal context (role-scoped, privacy-safe)
require_once __DIR__ . '/../config/ai_chat_helper.php';

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$sentinelPdo = new PDO('sqlite::memory:');
$sentinelPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sentinelPdo->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, role TEXT, class_id INTEGER);
    CREATE TABLE classes (id INTEGER PRIMARY KEY, name TEXT, homeroom_teacher_id INTEGER);
    CREATE TABLE parent_students (parent_id INTEGER, student_id INTEGER);
    CREATE TABLE student_attendance (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER, date TEXT, status TEXT);
    CREATE TABLE exams (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, subject TEXT, class_id INTEGER, teacher_id INTEGER, start_time TEXT, due_date TEXT);
    CREATE TABLE exam_submissions (id INTEGER PRIMARY KEY AUTOINCREMENT, exam_id INTEGER, student_id INTEGER, score REAL);
    CREATE TABLE library_books (id INTEGER PRIMARY KEY, title TEXT);
    CREATE TABLE library_loans (id INTEGER PRIMARY KEY AUTOINCREMENT, book_id INTEGER, user_id INTEGER, borrow_date TEXT, due_date TEXT, status TEXT);
    CREATE TABLE extracurriculars (id INTEGER PRIMARY KEY, name TEXT, is_active INTEGER DEFAULT 1);
    CREATE TABLE extracurricular_members (id INTEGER PRIMARY KEY AUTOINCREMENT, extracurricular_id INTEGER, student_id INTEGER, role TEXT, status TEXT);
    CREATE TABLE service_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, request_type TEXT, status TEXT, letter_number TEXT, created_at TEXT);
    CREATE TABLE timetables (id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, teacher_id INTEGER, subject_name TEXT, day TEXT, start_time TEXT, end_time TEXT, room TEXT);
    CREATE TABLE ppdb_registrations (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT);
    CREATE TABLE contact_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT);
    CREATE TABLE student_bills (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT, amount REAL, title TEXT);
    CREATE TABLE live_chat_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, needs_human INTEGER, status TEXT);
    CREATE TABLE assignments (id INTEGER PRIMARY KEY, title TEXT, subject TEXT, due_date TEXT);
    CREATE TABLE assignment_submissions (id INTEGER PRIMARY KEY AUTOINCREMENT, assignment_id INTEGER, student_id INTEGER, status TEXT, score REAL);
    CREATE TABLE user_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, title TEXT, read_at TEXT, created_at TEXT);
    CREATE TABLE subjects (id INTEGER PRIMARY KEY, name TEXT, kkm INTEGER);
    CREATE TABLE bill_payments (id INTEGER PRIMARY KEY AUTOINCREMENT, bill_id INTEGER, student_id INTEGER, amount_paid REAL, payment_method TEXT, payment_date TEXT, status TEXT);
    CREATE TABLE announcements (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, category TEXT, status TEXT, target_role TEXT, class_id INTEGER, is_pinned INTEGER DEFAULT 0, created_at TEXT);
    CREATE TABLE library_visitors (id INTEGER PRIMARY KEY AUTOINCREMENT, visit_date TEXT);

    INSERT INTO users (id, name, role, class_id) VALUES
        (1, 'Admin Uji', 'administrator', NULL),
        (2, 'Guru Uji', 'guru', NULL),
        (5, 'Ibu Uji', 'orang_tua', NULL),
        (10, 'Siswa Uji', 'siswa', 3),
        (11, 'Siswa Lain', 'siswa', 3);
    INSERT INTO classes (id, name, homeroom_teacher_id) VALUES (3, 'X-1', 2);
    INSERT INTO parent_students (parent_id, student_id) VALUES (5, 10);
    INSERT INTO student_attendance (student_id, date, status) VALUES (10, '$today', 'hadir'), (10, '$yesterday', 'alpa'), (11, '$today', 'sakit');
    INSERT INTO exams (title, subject, class_id, teacher_id, due_date) VALUES ('UTS Matematika', 'Matematika', 3, 2, '2030-01-01 10:00:00');
    INSERT INTO exam_submissions (exam_id, student_id, score) VALUES (1, 10, 88.5);
    INSERT INTO library_books (id, title) VALUES (1, 'Buku Uji');
    INSERT INTO library_loans (book_id, user_id, borrow_date, due_date, status) VALUES (1, 10, '$yesterday', '$today', 'dipinjam');
    INSERT INTO extracurriculars (id, name) VALUES (1, 'Robotik');
    INSERT INTO extracurricular_members (extracurricular_id, student_id, role, status) VALUES (1, 10, 'ketua', 'aktif');
    INSERT INTO service_requests (user_id, request_type, status, letter_number, created_at) VALUES (10, 'Surat Aktif', 'diproses', '421.3/001', '$today');
    INSERT INTO assignments (id, title, subject, due_date) VALUES (1, 'Tugas Sendiri', 'Matematika', '2030-01-01'), (2, 'Tugas Lain', 'Fisika', '2030-01-02');
    INSERT INTO assignment_submissions (assignment_id, student_id, status, score) VALUES (1, 10, 'selesai', 90), (2, 11, 'belum', NULL);
    INSERT INTO user_notifications (user_id, title, read_at, created_at) VALUES (10, 'Notif Uji', NULL, '$today'), (11, 'Notif Lain', NULL, '$today'), (10, 'Notif Dibaca', '$today', '$today');
    INSERT INTO library_loans (book_id, user_id, borrow_date, due_date, status) VALUES (1, 11, '$yesterday', '$today', 'dipinjam');
    INSERT INTO ppdb_registrations (status) VALUES ('menunggu_verifikasi'), ('diterima');
    INSERT INTO contact_messages (status) VALUES ('baru');
    INSERT INTO student_bills (status, amount) VALUES ('belum_lunas', 150000), ('lunas', 100000);
    INSERT INTO subjects (id, name, kkm) VALUES (1, 'Matematika', 75);
    INSERT INTO bill_payments (bill_id, student_id, amount_paid, payment_method, payment_date, status) VALUES (1, 10, 150000, 'transfer_bank', '$today', 'diterima');
    INSERT INTO announcements (title, category, status, target_role, class_id, is_pinned, created_at) VALUES
        ('Pengumuman Siswa', 'umum', 'published', 'siswa', NULL, 0, '$today'),
        ('Pengumuman Guru', 'umum', 'published', 'guru', NULL, 0, '$today'),
        ('Pengumuman Publik', 'umum', 'published', 'semua', NULL, 0, '$today');
    INSERT INTO library_visitors (visit_date) VALUES ('$today'), ('$today'), ('2000-01-01');
");

$guestCtx = getSentinelUserContext($sentinelPdo, null);
assertTrue($guestCtx['authenticated'] === false && $guestCtx['role'] === 'tamu', 'Sentinel guest context contains no personal data');

$studentCtx = getSentinelUserContext($sentinelPdo, 10);
assertTrue($studentCtx['authenticated'] === true && $studentCtx['role'] === 'siswa', 'Sentinel student context is authenticated with DB role');
assertTrue($studentCtx['attendance']['hadir'] === 1 && $studentCtx['attendance']['alpa'] === 1 && $studentCtx['attendance']['total'] === 2, 'Sentinel attendance only counts the logged-in student');
assertTrue($studentCtx['profile']['class_name'] === 'X-1' && $studentCtx['profile']['homeroom'] === 'Guru Uji', 'Sentinel profile resolves class and homeroom');
assertTrue(count($studentCtx['loans']) === 1 && $studentCtx['ekskul'][0]['name'] === 'Robotik', 'Sentinel gathers own loans and ekskul memberships');
assertTrue(count($studentCtx['exams']) === 1 && (float)$studentCtx['scores'][0]['score'] === 88.5, 'Sentinel gathers own exams and scores');

$parentCtx = getSentinelUserContext($sentinelPdo, 5);
assertTrue($parentCtx['role'] === 'orang_tua' && count($parentCtx['children']) === 1 && (int)$parentCtx['children'][0]['id'] === 10, 'Sentinel parent context only lists linked children');
assertTrue(($parentCtx['children'][0]['attendance']['alpa'] ?? 0) === 1, 'Sentinel parent sees child attendance summary');

$staffCtx = getSentinelUserContext($sentinelPdo, 1);
assertTrue($staffCtx['role'] === 'administrator' && ($staffCtx['staff_overview']['ppdb_menunggu'] ?? -1) === 1, 'Sentinel staff overview reports aggregate counters');
assertTrue(($staffCtx['staff_overview']['tagihan_tertunggak'] ?? -1) === 1 && ($staffCtx['staff_overview']['kontak_baru'] ?? -1) === 1, 'Sentinel staff overview counts operational queues');
assertTrue(empty($staffCtx['children']) && empty($staffCtx['attendance']), 'Sentinel staff context contains no personal records');

// Peran tidak dapat dipalsukan lewat label sesi: user 10 tetap siswa.
$spoofCtx = getSentinelUserContext($sentinelPdo, 10);
assertTrue($spoofCtx['role'] === 'siswa' && empty($spoofCtx['staff_overview']), 'Sentinel role is derived from database, not chat label');

$attendanceText = formatSentinelAttendance(['hadir' => 3, 'terlambat' => 1, 'izin' => 0, 'sakit' => 1, 'alpa' => 0, 'total' => 5]);
assertTrue(str_contains($attendanceText, 'tingkat kehadiran 80%'), 'Sentinel attendance formatter computes presence rate');
assertTrue(formatSentinelAttendance([]) === 'Belum ada catatan presensi pada periode ini.', 'Sentinel attendance formatter handles empty data');

assertTrue(formatSentinelPersonalContext('absensi saya', $studentCtx) !== null, 'Sentinel answers attendance for logged-in student');
assertTrue(str_contains((string)formatSentinelPersonalContext('status surat saya', $studentCtx), 'Surat Aktif'), 'Sentinel answers own letter status');
assertTrue(str_contains((string)formatSentinelPersonalContext('nilai anak saya', $parentCtx), '88,5'), 'Sentinel answers child scores for parent');
assertTrue(formatSentinelPersonalContext('anak saya', $studentCtx) === null, 'Sentinel refuses parent-only data for student');
assertTrue(formatSentinelPersonalContext('absensi saya', $guestCtx) === null, 'Sentinel refuses personal data for guest');
assertTrue(formatSentinelPersonalContext('jam buka perpustakaan', $studentCtx) === null, 'Sentinel personal formatter ignores general questions');

$englishAttendance = (string)formatSentinelPersonalContext('absensi saya', $studentCtx, 'en');
assertTrue(
    str_contains($englishAttendance, __tLang('ai.personal.attendance_header', 'en'))
    && !str_contains($englishAttendance, __tLang('ai.personal.attendance_header', 'id')),
    'Sentinel personal formatter honors an explicit reply language'
);

// Katalog modul Sentinel: isolasi data, batas peran, dan agregat staf.
$tugasModule = getSentinelModuleData($sentinelPdo, 10, 'siswa', ['tugas']);
$tugasText = implode(' ', $tugasModule['tugas']['lines'] ?? []);
assertTrue(str_contains($tugasText, 'Tugas Sendiri') && !str_contains($tugasText, 'Tugas Lain'), 'Sentinel module data is scoped to the logged-in student');

$forbiddenModule = getSentinelModuleData($sentinelPdo, 10, 'siswa', ['keuangan_ringkas']);
assertTrue(empty($forbiddenModule), 'Sentinel module catalog enforces role restrictions');

$childModule = getSentinelModuleData($sentinelPdo, 5, 'orang_tua', ['pinjaman_anak']);
$childText = implode(' ', $childModule['pinjaman_anak']['lines'] ?? []);
assertTrue(str_contains($childText, 'Siswa Uji') && !str_contains($childText, 'Siswa Lain'), 'Sentinel children module only exposes linked children');

$staffModule = getSentinelModuleData($sentinelPdo, 1, 'administrator', ['keuangan_ringkas']);
$staffText = implode(' ', $staffModule['keuangan_ringkas']['lines'] ?? []);
assertTrue(str_contains($staffText, 'Rp 150.000'), 'Sentinel staff module formats aggregate finance counters');

$notifModule = getSentinelModuleData($sentinelPdo, 10, 'siswa', ['notifikasi']);
$notifText = implode(' ', $notifModule['notifikasi']['lines'] ?? []);
assertTrue(str_contains($notifText, 'Notif Uji') && !str_contains($notifText, 'Notif Dibaca') && !str_contains($notifText, 'Notif Lain'), 'Sentinel notifications are own and unread only');

$roleKeys = getSentinelModuleKeysForMessage('pinjaman buku saya', 'orang_tua');
assertTrue(in_array('pinjaman_anak', $roleKeys, true) && !in_array('tugas', $roleKeys, true), 'Sentinel module intent mapping respects role');
assertTrue(getSentinelModuleKeysForMessage('halo', 'siswa') === [], 'Sentinel module intent mapping ignores unrelated text');

assertTrue(empty(getSentinelModuleData($sentinelPdo, null, 'tamu', ['tugas'])), 'Sentinel module data refuses guest access');

$mapelModule = getSentinelModuleData($sentinelPdo, 10, 'siswa', ['mapel']);
assertTrue(str_contains(implode(' ', $mapelModule['mapel']['lines'] ?? []), 'Matematika'), 'Sentinel module renders public subject list');

$bayarModule = getSentinelModuleData($sentinelPdo, 10, 'siswa', ['pembayaran']);
assertTrue(str_contains(implode(' ', $bayarModule['pembayaran']['lines'] ?? []), 'Rp 150.000'), 'Sentinel module renders own payment history');

$bayarAnak = getSentinelModuleData($sentinelPdo, 5, 'orang_tua', ['pembayaran_anak']);
assertTrue(str_contains(implode(' ', $bayarAnak['pembayaran_anak']['lines'] ?? []), 'Siswa Uji'), 'Sentinel children payment module labels the child');

$annModule = getSentinelModuleData($sentinelPdo, 10, 'siswa', ['pengumuman']);
$annText = implode(' ', $annModule['pengumuman']['lines'] ?? []);
assertTrue(str_contains($annText, 'Pengumuman Siswa') && !str_contains($annText, 'Pengumuman Guru'), 'Sentinel announcement module filters by role');

$visitorModule = getSentinelModuleData($sentinelPdo, 1, 'administrator', ['kunjungan_perpus']);
assertTrue(str_contains(implode(' ', $visitorModule['kunjungan_perpus']['lines'] ?? []), 'Pengunjung hari ini: **2**'), 'Sentinel staff module renders today counters');

$capabilityReply = (string)formatSentinelPersonalContext('data apa saja yang bisa kamu akses', $studentCtx);
assertTrue(str_contains($capabilityReply, 'Tugas & pengumpulan terakhir'), 'Sentinel explains accessible data scope');
assertTrue(!str_contains($capabilityReply, 'Ringkasan PPDB'), 'Sentinel capability list excludes other roles modules');

// 6. Test Public Snapshot Cache
savePublicCache('test_snapshot_unit', ['title' => 'Pengumuman Cached', 'count' => 5]);
$loadedCache = loadPublicCache('test_snapshot_unit', []);
assertTrue(is_array($loadedCache) && ($loadedCache['title'] ?? '') === 'Pengumuman Cached' && ($loadedCache['count'] ?? 0) === 5, 'Public cache saves and loads snapshot');
@unlink(getPublicCachePath('test_snapshot_unit'));

// 7. Local AI Helper (100% lokal, tanpa API/model eksternal)
require_once __DIR__ . '/../config/local_ai_helper.php';

assertTrue(localAiSimilarity('pembayaran SPP belum masuk', 'pembayaran SPP belum masuk') === 1.0, 'Local AI similarity returns 1 for identical text');
assertTrue(localAiSimilarity('wifi rusak', 'jadwal ujian matematika') === 0.0, 'Local AI similarity returns 0 for unrelated text');

$longText = 'Perpustakaan sekolah menambah koleksi buku baru pada awal semester ini. Banyak siswa antusias mengunjungi perpustakaan pada jam istirahat untuk membaca dan meminjam. Buku sejarah dan matematika paling banyak dipinjam selama dua bulan terakhir. Petugas perpustakaan mengingatkan agar buku dikembalikan tepat waktu supaya siswa lain dapat memakainya. Kepala sekolah mengapresiasi peningkatan minat baca tersebut dan berharap koleksi digital ikut dimanfaatkan.';
$summary = localAiSummarize($longText, 2);
assertTrue($summary !== '' && mb_strlen($summary) < mb_strlen($longText), 'Local AI summary is shorter than the source');
assertTrue(array_key_exists(0, preg_split('/(?<=[.!?])\s+/u', $summary) ?: []) && str_starts_with($summary, 'Perpustakaan'), 'Local AI summary keeps original sentence order');

$classified = localAiClassify('Tidak bisa login ke portal karena wifi error', ['it' => ['wifi', 'login', 'error'], 'finance' => ['spp', 'bayar']]);
assertTrue($classified['label'] === 'it' && $classified['score'] > 0, 'Local AI classifier picks the matching label');

$triage = localAiTriageTicket('Tidak bisa bayar SPP', 'Pembayaran transfer belum masuk ke tagihan', 'contact');
assertTrue($triage['category'] === 'keuangan', 'Local AI triage maps SPP complaint to finance');
assertTrue($triage['priority'] === 'urgent', 'Local AI triage escalates payment blockage');
assertTrue($triage['keywords'] !== [] && $triage['summary'] !== '', 'Local AI triage returns keywords and summary');

$risk = localAiRiskScore([
    ['key' => 'attendance', 'label' => 'Alpa berulang', 'value' => 8, 'threshold' => 3, 'weight' => 1.5],
    ['key' => 'academic', 'label' => 'Nilai rendah', 'value' => 50, 'threshold' => 60, 'direction' => 'below', 'weight' => 2.0],
    ['key' => 'counseling', 'label' => 'Poin BK', 'value' => 120, 'threshold' => 50, 'weight' => 1.5],
]);
assertTrue($risk['severity'] === 'high' && $risk['score'] >= 65, 'Local AI risk score escalates multiple signals');
assertTrue(count($risk['factors']) === 3 && $risk['factors'][0]['contribution'] >= $risk['factors'][1]['contribution'], 'Local AI risk factors are ranked by contribution');
$riskEmpty = localAiRiskScore([]);
assertTrue($riskEmpty['score'] === 0 && $riskEmpty['severity'] === 'low', 'Local AI risk score is empty-safe');

$anomaly = localAiAnomalyScores([10, 10, 11, 9, 10, 10, 10, 10, 80]);
assertTrue($anomaly['items'][8]['is_anomaly'] === true && $anomaly['items'][0]['is_anomaly'] === false, 'Local AI anomaly detector flags the outlier');

$ranked = localAiRankByQuery([
    ['title' => 'Sejarah Indonesia Modern', 'description' => 'Buku pelajaran sejarah'],
    ['title' => 'Matematika untuk Kelas X', 'description' => 'Aljabar dan geometri'],
], 'matematika kelas 10', ['title', 'description']);
assertTrue($ranked[0]['title'] === 'Matematika untuk Kelas X' && isset($ranked[0]['_ai_score']), 'Local AI semantic ranking puts the relevant book first');

$recommendations = localAiRecommendBooks(
    [['category' => 'Sejarah', 'author' => 'A. Penulis', 'title' => 'Sejarah Lama']],
    [
        ['id' => 1, 'title' => 'Sejarah Baru', 'author' => 'B. Penulis', 'category' => 'Sejarah', 'stock_available' => 1],
        ['id' => 2, 'title' => 'Sejarah Lama', 'author' => 'A. Penulis', 'category' => 'Sejarah', 'stock_available' => 1],
        ['id' => 3, 'title' => 'Fisika Dasar', 'author' => 'C. Penulis', 'category' => 'Sains', 'stock_available' => 1],
        ['id' => 4, 'title' => 'Sejarah Habis', 'author' => 'D. Penulis', 'category' => 'Sejarah', 'stock_available' => 0],
    ],
    2
);
assertTrue($recommendations[0]['id'] === 1, 'Local AI book recommendation prefers matching category and skips borrowed title');
assertTrue(count(array_filter($recommendations, fn($b) => (int)$b['id'] === 4)) === 0, 'Local AI book recommendation skips unavailable stock');

$itemAdvice = localAiItemAdvice(0.5, -0.1, ['A' => 10, 'B' => 2, 'C' => 0, 'D' => 1], 'A', 20);
assertTrue($itemAdvice['level'] === 'critical' && str_contains(strtolower($itemAdvice['advice']), 'kunci'), 'Local AI item advice flags negative discrimination');
assertTrue(count(array_filter($itemAdvice['actions'], fn($a) => str_contains($a, 'Pengecoh C'))) === 1, 'Local AI item advice flags unused distractor');

$narrative = localAiReportNarrative([
    'subject' => 'Matematika',
    'score' => 60,
    'kkm' => 75,
    'predicate' => 'C',
    'components' => ['Tugas' => 90, 'UTS' => 40, 'Presensi' => 80],
    'attendance' => 80,
]);
assertTrue(str_contains($narrative['strength'], 'Tugas') && str_contains($narrative['growth'], 'UTS'), 'Local AI report narrative identifies strongest and weakest components');
assertTrue(str_contains($narrative['growth'], 'KKTP') && str_contains($narrative['growth'], 'kehadiran'), 'Local AI report narrative mentions KKTP and attendance');

$p5Note = localAiP5Note(['Bernalar Kritis' => 'SB', 'Mandiri' => 'MB'], 'Kearifan Lokal');
assertTrue(str_contains($p5Note, 'Bernalar Kritis') && str_contains($p5Note, 'Mulai Berkembang'), 'Local AI P5 note reflects dominant and lowest dimensions');
assertTrue(localAiP5Note([], '') !== '', 'Local AI P5 note is empty-safe');

$knowledgeHit = localAiAnswerFromKnowledge('cara daftar ppdb', [['question' => 'Bagaimana cara daftar PPDB?', 'answer' => 'Buka portal PPDB.']]);
assertTrue($knowledgeHit !== null && $knowledgeHit['item']['answer'] === 'Buka portal PPDB.', 'Local AI knowledge matching returns the closest answer');
assertTrue(localAiAnswerFromKnowledge('warna langit', [['question' => 'Bagaimana cara daftar PPDB?', 'answer' => 'Buka portal PPDB.']]) === null, 'Local AI knowledge matching rejects weak matches');

$draftReply = localAiDraftReply('TKT-001', 'SPP', 'Pembayaran belum masuk', 'keuangan', 'Sekolah Uji');
assertTrue(str_contains($draftReply, 'TKT-001') && str_contains($draftReply, 'bendahara'), 'Local AI reply draft includes ticket code and category step');

// 8. Sentinel AI multi-bahasa (i18n)
assertTrue(detectTextLanguage('How can I check my attendance?') === 'en', 'Language detection recognizes English input');
assertTrue(detectTextLanguage('Bagaimana cara cek absensi saya?') === 'id', 'Language detection recognizes Indonesian input');
assertTrue(detectTextLanguage('halo') === null, 'Language detection stays neutral on ambiguous input');
assertTrue(detectTextLanguage('siapa nama kamu') === 'id', 'Language detection recognizes short Indonesian phrases');
assertTrue(detectTextLanguage('terima kasih ya') === 'id', 'Language detection recognizes Indonesian gratitude');
assertTrue(detectTextLanguage('Where is the library?') === 'en', 'Language detection recognizes short English questions');
assertTrue(detectTextLanguage('saya mau check my attendance') === null, 'Language detection stays neutral on balanced mixed input');
assertTrue(__tLang('evoting', 'en') === 'School E-Voting' && __tLang('evoting', 'id') === 'E-Voting Sekolah', '__tLang resolves an explicit language without switching the active one');
assertTrue(__tfLang('ai.attendance.summary', ['present' => 3, 'late' => 1, 'excused' => 0, 'sick' => 1, 'absent' => 0, 'total' => 5, 'rate' => 80], 'en') === 'Present: 3 · Late: 1 · Excused: 0 · Sick: 1 · Absent: 0 (total 5 days, attendance rate 80%)', '__tfLang interpolates placeholders in the requested language');
assertTrue(str_contains(normalizeIndonesianChatSlang('my attendance'), 'absensi'), 'English input maps to the existing Indonesian intents');
assertTrue(str_contains(normalizeIndonesianChatSlang('where is the school'), 'alamat'), 'English location question maps to the address intent');
assertTrue(detectHandoffIntent('I want to talk to a human agent'), 'English handoff request is detected');
assertTrue(sentinelLang('Please check my grades') === 'en', 'Sentinel replies in the language of the message');
assertTrue(formatSentinelAttendance([], 'en') === 'No attendance records for this period yet.' && formatSentinelAttendance([]) === 'Belum ada catatan presensi pada periode ini.', 'Attendance formatting follows the requested language with an Indonesian default');
assertTrue(str_contains(sentinelT('welcome', null, 'en'), 'Hello, welcome'), 'Sentinel translations resolve from the ai.* namespace');

$englishDayReply = Sentinel\NLP\MathSolver::solve('what day is it') ?? [];
assertTrue(
    ($englishDayReply['type'] ?? '') === 'day_query'
    && str_contains((string)($englishDayReply['reply'] ?? ''), i18nDayNames('en')[date('l')] ?? ''),
    'Math day query localizes day names to the detected language'
);

$ppdbSubIntent = null;
set_error_handler(static function (int $errno, string $errstr): bool {
    throw new ErrorException($errstr, 0, $errno);
});
try {
    $ppdbSubIntent = evaluateSingleQueryIntent(
        'info ppdb',
        ['ppdb' => ['status' => 'buka', 'wave' => 'Gelombang 1', 'quota' => '150']],
        'Sekolah Uji',
        'id'
    );
} catch (Throwable $e) {
    $ppdbSubIntent = null;
} finally {
    restore_error_handler();
}
assertTrue(
    is_array($ppdbSubIntent) && ($ppdbSubIntent['intent'] ?? '') === 'ppdb',
    'PPDB compound sub-intent runs without undefined variable warnings'
);

assertTrue(
    sentinelAnnouncementRole('Administrator') === 'staf'
    && sentinelAnnouncementRole('Siswa') === 'siswa'
    && sentinelAnnouncementRole('Orang_tua') === 'orang_tua',
    'Announcement role labels map to database target_role values'
);

$mappedHistory = normalizeLiveChatHistory([
    ['sender_type' => 'guest', 'sender_name' => 'Tamu', 'message' => 'halo'],
    ['sender_type' => 'bot', 'sender_name' => 'Sentinel', 'message' => 'hai'],
    ['sender_type' => 'admin', 'sender_name' => 'Petugas', 'message' => ''],
]);
assertTrue(
    count($mappedHistory) === 2
    && $mappedHistory[0]['role'] === 'user'
    && $mappedHistory[1]['role'] === 'assistant'
    && $mappedHistory[1]['content'] === 'hai',
    'Live chat history maps to role/content for memory engines'
);

// 9. Deteksi bahasa luas (skrip non-Latin & profil bahasa Latin)
$langCases = [
    'Hola, ¿cómo puedo pagar la matrícula?' => 'es',
    'Bonjour, où est la bibliothèque ?' => 'fr',
    'Wie kann ich meine Noten sehen?' => 'de',
    'Merhaba, kütüphane nerede?' => 'tr',
    'Piye carane ndelok jadwal?' => 'jv',
    'مرحبا، كيف حالك؟' => 'ar',
    '你好，请问图书馆在哪里？' => 'zh',
    'こんにちは、図書館はどこですか？' => 'ja',
    '안녕하세요, 도서관이 어디에 있나요?' => 'ko',
    'Привет, как дела?' => 'ru',
    'नमस्ते, आप कैसे हैं?' => 'hi',
    'สวัสดีครับ สบายดีไหม' => 'th',
];
$langFailures = [];
foreach ($langCases as $sample => $expected) {
    if (detectTextLanguage($sample) !== $expected) {
        $langFailures[] = $sample . ' => ' . (detectTextLanguage($sample) ?? 'null');
    }
}
assertTrue(empty($langFailures), 'Language detection covers Latin, Arabic, CJK, Cyrillic, Devanagari and Thai' . (empty($langFailures) ? '' : ': ' . implode('; ', $langFailures)));
assertTrue(getReplyLang('en') === 'en' && getReplyLang('es') === getCurrentLang(), 'Unsupported detected languages clamp to the active reply language');
assertTrue(detectTextLanguage('Hello') === 'en' && detectTextLanguage('halo') === null, 'English greetings are detected while ambiguous "halo" stays neutral');

// 10. Normalisasi tidak merusak angka dan negasi Inggris
assertTrue(str_contains(normalizeIndonesianChatSlang('hitung 1000 + 250000'), '250000'), 'Slang normalizer preserves repeated digits in numbers');
assertTrue(!str_contains(normalizeIndonesianChatSlang('I have no schedule'), 'nomor'), 'Slang normalizer keeps English negation "no"');
assertTrue(str_contains(normalizeIndonesianChatSlang('no wa sekolah'), 'nomor whatsapp'), 'Slang normalizer expands "no wa" to "nomor whatsapp"');

// 11. Bahasa balasan diteruskan ke sub-engine
$timeReply = Sentinel\NLP\MathSolver::solve('what time is it', 'en') ?? [];
assertTrue(str_contains((string)($timeReply['reply'] ?? ''), 'current time'), 'Math solver honors an explicit reply language');
$normalizedMath = Sentinel\NLP\MathSolver::solve('apa is 5 plus 3', 'en') ?? [];
assertTrue(str_contains((string)($normalizedMath['reply'] ?? ''), 'Calculation Result'), 'Normalized English arithmetic still replies in English');

// 12. "X anak saya" memakai data anak, bukan data orang tua
$parentProbeCtx = [
    'authenticated' => true,
    'role' => 'orang_tua',
    'profile' => ['name' => 'Ibu Uji'],
    'children' => [['id' => 10, 'name' => 'Anak Uji', 'class_name' => 'X-1', 'attendance' => [], 'scores' => []]],
    'loans' => [['title' => 'Buku Milik Ibu', 'due_date' => '2026-01-10']],
    'attendance' => [], 'scores' => [], 'report' => [], 'ekskul' => [], 'exams' => [],
    'schedule' => [], 'requests' => [], 'staff_overview' => [], 'modules' => [],
];
$parentLoanReply = (string)formatSentinelPersonalContext('pinjaman buku anak saya', $parentProbeCtx);
assertTrue(!str_contains($parentLoanReply, 'Buku Milik Ibu') && str_contains($parentLoanReply, 'Anak Uji'), 'Parent child query does not fall back to the parent own records');

// 12b. Kepemilikan data PPDB & kunci memori live chat
assertTrue(sentinelCanViewPpdbDetail(10, 'Siswa', 10) === true, 'PPDB detail is visible to the registration owner');
assertTrue(sentinelCanViewPpdbDetail(5, 'Orang_tua', 10, [10]) === true, 'PPDB detail is visible to a linked parent');
assertTrue(sentinelCanViewPpdbDetail(11, 'Siswa', 10) === false, 'PPDB detail is hidden from other students');
assertTrue(sentinelCanViewPpdbDetail(null, 'Tamu', 10) === false, 'PPDB detail is hidden from guests');
assertTrue(sentinelCanViewPpdbDetail(2, 'Staf', 10) === true, 'PPDB detail is visible to staff');
assertTrue(
    sentinelLiveChatMemoryId(10, 3) === 'livechat_user_10' && sentinelLiveChatMemoryId(null, 3) === 'livechat_session_3',
    'Live chat memory is scoped per user or guest session'
);

// 13. RAG menolak dokumen yang hanya berbagi kata umum
$ragTestDir = sys_get_temp_dir() . '/sentinel_rag_test_' . getmypid();
@mkdir($ragTestDir, 0777, true);
$ragProbe = new Sentinel\NLP\DocumentRAG(Sentinel\NLP\DocumentRAG::GLOBAL_SESSION_ID, $ragTestDir);
$ragProbe->ingestDocument('Tata Tertib Uji', 'Siswa wajib hadir pukul tujuh pagi. Guru bimbingan konseling mencatat pelanggaran. Perpustakaan dibuka setelah pelajaran.');
$ragIrrelevant = $ragProbe->query('siapa guru bk');
$ragRelevant = $ragProbe->query('kapan perpustakaan dibuka');
assertTrue($ragIrrelevant === null || ($ragIrrelevant['coverage'] ?? 0) < 0.4, 'RAG coverage rejects questions that only share generic words');
assertTrue($ragRelevant !== null && ($ragRelevant['coverage'] ?? 0) >= 0.4, 'RAG coverage accepts questions grounded in the document');

echo "\nSummary: $passed passed, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
