<?php
/**
 * Helper Email Transaksional.
 *
 * Konfigurasi dibaca dari tabel external_apis (api_code = 'email_service'),
 * yang sudah dapat dikelola di dashboard/admin/external_apis.php:
 *  - endpoint_url     : URL API penyedia (SendGrid / Resend / Brevo / custom)
 *  - api_key          : API key penyedia (bukan nilai demo)
 *  - auth_type        : bearer | header | basic
 *  - payload_template : opsional; bila berisi {recipient_email} {subject} {body}
 *                       {from_email}, template JSON itu dipakai apa adanya setelah
 *                       substitusi. Tanpa template, bentuk payload dipilih dari host
 *                       endpoint (SendGrid / Resend / Brevo / generik).
 *
 * Bila gateway belum dikonfigurasi / masih demo, fungsi mengembalikan
 * ['success' => false, 'disabled' => true] tanpa mencoba mengirim.
 */

if (!function_exists('sendTransactionalEmail')) {
    function sendTransactionalEmail(PDO $pdo, string $to, string $subject, string $bodyText, string $category = 'sistem'): array {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'disabled' => false, 'message' => 'Alamat email tujuan tidak valid.'];
        }

        $row = false;
        try {
            $stmt = $pdo->prepare("SELECT endpoint_url, api_key, auth_type, auth_header_name, payload_template, is_active, provider FROM external_apis WHERE api_code = 'email_service' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $row = false;
        }

        $apiKey = trim((string)($row['api_key'] ?? ''));
        $endpoint = trim((string)($row['endpoint_url'] ?? ''));
        $isDemo = $apiKey === '' || stripos($apiKey, 'demo') !== false || stripos($apiKey, 'example') !== false;
        if (!$row || (int)($row['is_active'] ?? 0) !== 1 || $isDemo || !str_starts_with(strtolower($endpoint), 'https://')) {
            return ['success' => false, 'disabled' => true, 'message' => 'Layanan email transaksional belum dikonfigurasi.'];
        }

        if (function_exists('validateExternalUrlAntiSsrf')) {
            $ssrf = validateExternalUrlAntiSsrf($endpoint, false);
            if (!($ssrf['valid'] ?? false)) {
                return ['success' => false, 'disabled' => false, 'message' => 'URL endpoint email tidak valid: ' . ($ssrf['message'] ?? 'SSRF check failed')];
            }
        }

        $fromEmail = 'noreply@sekolah.id';
        try {
            $settingEmail = trim(getSetting($pdo, 'school_email', ''));
            if (filter_var($settingEmail, FILTER_VALIDATE_EMAIL)) {
                $fromEmail = $settingEmail;
            }
        } catch (Throwable $e) {
        }

        $host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
        $payload = null;
        $template = trim((string)($row['payload_template'] ?? ''));
        if ($template !== '' && str_contains($template, '{recipient_email}')) {
            $rendered = str_replace(
                ['{recipient_email}', '{subject}', '{body}', '{from_email}'],
                [$to, $subject, $bodyText, $fromEmail],
                $template
            );
            $decoded = json_decode($rendered, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        if ($payload === null) {
            if (str_contains($host, 'sendgrid')) {
                $payload = [
                    'personalizations' => [['to' => [['email' => $to]]]],
                    'from' => ['email' => $fromEmail],
                    'subject' => $subject,
                    'content' => [['type' => 'text/plain', 'value' => $bodyText]],
                ];
            } elseif (str_contains($host, 'resend')) {
                $payload = ['from' => $fromEmail, 'to' => [$to], 'subject' => $subject, 'text' => $bodyText];
            } elseif (str_contains($host, 'brevo') || str_contains($host, 'sendinblue')) {
                $payload = [
                    'sender' => ['email' => $fromEmail],
                    'to' => [['email' => $to]],
                    'subject' => $subject,
                    'textContent' => $bodyText,
                ];
            } else {
                $payload = ['from' => $fromEmail, 'to' => $to, 'subject' => $subject, 'body' => $bodyText];
            }
        }

        $authHeaderName = trim((string)($row['auth_header_name'] ?? 'Authorization')) ?: 'Authorization';
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (($row['auth_type'] ?? 'bearer') === 'basic') {
            $headers[] = $authHeaderName . ': Basic ' . base64_encode($apiKey);
        } elseif (($row['auth_type'] ?? 'bearer') === 'header') {
            $headers[] = $authHeaderName . ': ' . $apiKey;
        } else {
            $headers[] = $authHeaderName . ': Bearer ' . $apiKey;
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $success = $raw !== false && $curlError === '' && $httpCode >= 200 && $httpCode < 300;
        $provider = trim((string)($row['provider'] ?? 'Email API'));

        try {
            $pdo->prepare("
                INSERT INTO email_notification_logs (recipient_email, subject, category, status, provider, response_payload)
                VALUES (?, ?, ?, ?, ?, ?)
            ")->execute([
                $to,
                mb_substr($subject, 0, 200),
                mb_substr($category, 0, 40),
                $success ? 'terkirim' : 'gagal',
                mb_substr($provider, 0, 100),
                mb_substr((string)($raw !== false ? $raw : $curlError), 0, 2000),
            ]);
        } catch (Throwable $e) {
            // Tabel log boleh belum ada pada skema lama; pengiriman tetap dilaporkan apa adanya.
        }

        if (!$success) {
            error_log('Transactional email failed (HTTP ' . $httpCode . '): ' . ($curlError !== '' ? $curlError : (string)$raw));
            return ['success' => false, 'disabled' => false, 'provider' => $provider, 'message' => 'Pengiriman email gagal (HTTP ' . $httpCode . ').'];
        }

        return ['success' => true, 'disabled' => false, 'provider' => $provider, 'message' => 'Email berhasil dikirim.'];
    }
}

if (!function_exists('sendBillPaymentEmail')) {
    /**
     * Kirim pemberitahuan pembayaran tagihan yang diterima ke email siswa/orang tua.
     * Best-effort: kegagalan email tidak menggagalkan pencatatan pembayaran.
     *
     * @return array{sent:int, disabled:bool} jumlah email terkirim & status konfigurasi
     */
    function sendBillPaymentEmail(PDO $pdo, int $billId, float $amountPaid, string $channelLabel = ''): array {
        $result = ['sent' => 0, 'disabled' => false];
        try {
            $stmt = $pdo->prepare("
                SELECT b.title, b.amount, b.status, u.name AS student_name, u.email AS student_email
                FROM student_bills b
                JOIN users u ON b.student_id = u.id
                WHERE b.id = ? LIMIT 1
            ");
            $stmt->execute([$billId]);
            $bill = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bill) {
                return $result;
            }

            $recipients = [];
            if (!empty($bill['student_email'])) {
                $recipients[(string)$bill['student_email']] = (string)$bill['student_name'];
            }
            try {
                $stmtP = $pdo->prepare("
                    SELECT u_p.name, u_p.email FROM parent_students ps
                    JOIN users u_p ON ps.parent_id = u_p.id
                    WHERE ps.student_id = ? AND u_p.email IS NOT NULL AND u_p.email != ''
                ");
                $stmtStu = $pdo->prepare("SELECT student_id FROM student_bills WHERE id = ?");
                $stmtStu->execute([$billId]);
                $studentId = (int)$stmtStu->fetchColumn();
                $stmtP->execute([$studentId]);
                foreach ($stmtP->fetchAll(PDO::FETCH_ASSOC) as $parent) {
                    $recipients[(string)$parent['email']] = (string)$parent['name'];
                }
            } catch (Throwable $e) {
            }

            if (!$recipients) {
                return $result;
            }

            $amountText = 'Rp ' . number_format($amountPaid, 0, ',', '.');
            $statusText = $bill['status'] === 'lunas' ? 'LUNAS' : 'tercatat';
            foreach ($recipients as $email => $name) {
                $body = "Yth. {$name},\n\n"
                    . "Pembayaran tagihan \"{$bill['title']}\" ananda {$bill['student_name']} sebesar {$amountText}"
                    . ($channelLabel !== '' ? " melalui {$channelLabel}" : '')
                    . " telah diterima dan berstatus {$statusText}.\n\n"
                    . "Kuitansi digital dapat diunduh melalui portal sekolah. Terima kasih.";
                $send = sendTransactionalEmail($pdo, $email, 'Pembayaran Diterima - ' . $bill['title'], $body, 'keuangan');
                if (!empty($send['disabled'])) {
                    $result['disabled'] = true;
                }
                if (!empty($send['success'])) {
                    $result['sent']++;
                }
            }
        } catch (Throwable $e) {
            error_log('sendBillPaymentEmail failed: ' . $e->getMessage());
        }
        return $result;
    }
}
