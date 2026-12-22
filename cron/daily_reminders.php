<?php
/**
 * Cron Pengingat Harian Otomatis:
 * 1. Tagihan SPP jatuh tempo (belum lunas)
 * 2. Keterlambatan pengembalian buku perpustakaan
 * 3. Siswa asrama yang melewati batas jam kembali izin
 *
 * Jalankan via CLI: php cron/daily_reminders.php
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

$sentCount = 0;

function logReminderWa(PDO $pdo, string $phone, string $name, string $msg, string $category): bool {
    if (trim($phone) === '') return false;
    // Dedupe pengingat yang sama pada hari yang sama (termasuk yang benar-benar terkirim).
    $chk = $pdo->prepare("SELECT 1 FROM wa_notification_logs WHERE recipient_phone = ? AND message = ? AND status = 'terkirim' AND DATE(sent_at) = CURDATE() LIMIT 1");
    $chk->execute([$phone, $msg]);
    if ($chk->fetchColumn()) return false;

    // Kirim sungguhan lewat gateway; hanya keberhasilan gateway yang dihitung/dicatat terkirim.
    $result = sendWhatsAppNotification($pdo, $phone, $name, $msg, $category);
    return !empty($result['success']);
}

// 1. Tagihan SPP Jatuh Tempo
try {
    $bills = $pdo->query("SELECT b.title, b.amount, b.due_date, u.name AS student_name, p.phone AS parent_phone, p.name AS parent_name
        FROM student_bills b
        JOIN users u ON b.student_id = u.id
        JOIN parent_students ps ON ps.student_id = u.id
        JOIN users p ON ps.parent_id = p.id
        WHERE b.status IN ('unpaid', 'belum_lunas') AND b.due_date <= CURDATE()
        LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($bills as $b) {
        $msg = "[Keuangan Sekolah] Pengingat: Tagihan '{$b['title']}' ananda {$b['student_name']} sebesar " . formatRupiah((float)$b['amount']) . " telah jatuh tempo ({$b['due_date']}).";
        if (logReminderWa($pdo, (string)$b['parent_phone'], (string)$b['parent_name'], $msg, 'keuangan')) $sentCount++;
    }
} catch (Throwable $e) {}

// 2. Keterlambatan Pengembalian Buku Perpustakaan
try {
    $loans = $pdo->query("SELECT l.due_date, bk.title AS book_title, u.name, u.phone
        FROM library_loans l
        JOIN library_books bk ON l.book_id = bk.id
        JOIN users u ON l.user_id = u.id
        WHERE l.status = 'dipinjam' AND l.due_date < CURDATE()
        LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($loans as $ln) {
        $msg = "[Perpustakaan] Pengingat untuk {$ln['name']}: Buku '{$ln['book_title']}' melewati batas pengembalian ({$ln['due_date']}). Harap segera dikembalikan.";
        if (logReminderWa($pdo, (string)$ln['phone'], (string)$ln['name'], $msg, 'sistem')) $sentCount++;
    }
} catch (Throwable $e) {}

// 3. Keterlambatan Kembali Izin Asrama
try {
    $overdueAsrama = $pdo->query("SELECT ap.expected_return_at, u.name AS student_name, p.phone AS parent_phone, p.name AS parent_name
        FROM asrama_permissions ap
        JOIN users u ON ap.student_id = u.id
        JOIN parent_students ps ON ps.student_id = u.id
        JOIN users p ON ps.parent_id = p.id
        WHERE ap.status = 'disetujui' AND ap.actual_return_at IS NULL AND ap.expected_return_at < NOW()
        LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($overdueAsrama as $oa) {
        $msg = "[Asrama Sekolah] Peringatan: Ananda {$oa['student_name']} belum kembali ke asrama melewati batas waktu ({$oa['expected_return_at']}).";
        if (logReminderWa($pdo, (string)$oa['parent_phone'], (string)$oa['parent_name'], $msg, 'sistem')) $sentCount++;
    }
} catch (Throwable $e) {}

echo "Cron daily_reminders selesai. Total pengingat WA terkirim: {$sentCount}\n";
