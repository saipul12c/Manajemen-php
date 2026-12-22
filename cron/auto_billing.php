<?php
/**
 * Cron Job: Auto-Billing SPP Bulanan & Pengingat WA Jatuh Tempo (H-3)
 * Jalankan via CLI: php cron/auto_billing.php
 * Atau via HTTP dengan ?secret=CRON_SECRET
 */
require_once __DIR__ . '/../config/database.php';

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

$billingMonth = date('Y-m');
$monthLabel = date('F Y');
$dueDate = date('Y-m-10');
$defaultSppAmount = (float)getSetting($pdo, 'default_spp_amount', '250000');

$createdCount = 0;
$waSentCount = 0;

// 1. Generate tagihan SPP bulanan untuk siswa aktif yang belum punya tagihan bulan ini
$students = $pdo->query("SELECT id, name, phone FROM users WHERE role = 'siswa' AND status = 'aktif'")->fetchAll(PDO::FETCH_ASSOC);
$stmtCheck = $pdo->prepare("SELECT id FROM student_bills WHERE student_id = ? AND title LIKE ? LIMIT 1");
$stmtSch = $pdo->prepare("SELECT discount_type, discount_value FROM student_scholarships WHERE student_id = ? AND status = 'aktif' LIMIT 1");
$stmtIns = $pdo->prepare("INSERT INTO student_bills (student_id, title, amount, due_date, status) VALUES (?, ?, ?, ?, 'belum_lunas')");

$billTitle = "SPP Bulan $monthLabel";
foreach ($students as $st) {
    $stmtCheck->execute([$st['id'], "SPP Bulan $monthLabel%"]);
    if ($stmtCheck->fetch()) continue;

    $amount = $defaultSppAmount;
    $stmtSch->execute([$st['id']]);
    if ($sch = $stmtSch->fetch(PDO::FETCH_ASSOC)) {
        if ($sch['discount_type'] === 'percent') {
            $amount = max(0, $amount - ($amount * ((float)$sch['discount_value'] / 100)));
        } else {
            $amount = max(0, $amount - (float)$sch['discount_value']);
        }
    }
    $stmtIns->execute([$st['id'], $billTitle, $amount, $dueDate]);
    $createdCount++;
}

// 2. Pengingat WA otomatis H-3 jatuh tempo (prioritas nomor orang tua/wali)
$targetDue = date('Y-m-d', strtotime('+3 days'));
$dueBills = $pdo->prepare("
    SELECT b.id AS bill_pk, b.title, b.amount, b.due_date, u.name,
           u.phone AS student_phone, p.phone AS parent_phone, p.name AS parent_name
    FROM student_bills b
    JOIN users u ON b.student_id = u.id
    LEFT JOIN parent_students ps ON ps.student_id = u.id
    LEFT JOIN users p ON ps.parent_id = p.id
    WHERE b.status != 'lunas' AND b.due_date = ?
      AND COALESCE(NULLIF(p.phone, ''), NULLIF(u.phone, '')) IS NOT NULL
    ORDER BY b.id ASC, (NULLIF(p.phone, '') IS NOT NULL) DESC, p.id ASC
");
$dueBills->execute([$targetDue]);

// Satu pengingat per tagihan: baris pertama (wali dengan nomor HP) diprioritaskan;
// sapaan memakai nama pemilik nomor yang benar-benar dituju.
$processedBills = [];
foreach ($dueBills->fetchAll(PDO::FETCH_ASSOC) as $b) {
    $billPk = (int)$b['bill_pk'];
    if (isset($processedBills[$billPk])) {
        continue;
    }
    $processedBills[$billPk] = true;

    $useParent = trim((string)($b['parent_phone'] ?? '')) !== '';
    $b['target_phone'] = $useParent ? $b['parent_phone'] : $b['student_phone'];
    $b['target_name'] = $useParent && trim((string)($b['parent_name'] ?? '')) !== ''
        ? $b['parent_name']
        : $b['name'];
    $msg = "Yth. {$b['target_name']}" . ($useParent ? " (Wali dari {$b['name']})" : '') . ", pengingat tagihan {$b['title']} sebesar " . formatRupiah((float)$b['amount']) . " jatuh tempo pada {$b['due_date']}. Terima kasih.";
    try {
        if (function_exists('sendWhatsAppNotification')) {
            $res = sendWhatsAppNotification($pdo, (string)$b['target_phone'], (string)$b['target_name'], $msg, 'keuangan');
            if (!empty($res['success'])) {
                $waSentCount++;
            }
        }
    } catch (Throwable $e) {}
}

try {
    $pdo->prepare("INSERT INTO auto_billing_logs (billing_month, bills_created, wa_reminders_sent, executed_by) VALUES (?, ?, ?, ?)")
        ->execute([$billingMonth, $createdCount, $waSentCount, $isCli ? 'cli' : 'http']);
} catch (Throwable $e) {}

$result = [
    'status' => 'ok',
    'billing_month' => $billingMonth,
    'bills_created' => $createdCount,
    'wa_reminders_sent' => $waSentCount,
];

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
