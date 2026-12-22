<?php
/**
 * Helper Payment Gateway Midtrans (Snap).
 *
 * Konfigurasi dibaca dari tabel external_apis (api_code = 'payment_gateway'):
 *  - api_key     : Midtrans Server Key (SB-Mid-server-... sandbox / Mid-server-... production)
 *  - api_secret  : Midtrans Client Key (dipakai frontend Snap bila diperlukan)
 *  - endpoint_url: https://app.sandbox.midtrans.com/snap/v1/transactions (sandbox)
 *                  https://app.midtrans.com/snap/v1/transactions (production)
 *  - environment : sandbox | production
 *
 * Webhook penerima (api/payment_webhook.php) memverifikasi signature SHA512
 * dengan Server Key sebagai secret: settings.payment_gateway_secret bila diisi,
 * selain itu api_secret non-demo, selain itu api_key.
 */

if (!function_exists('getMidtransConfig')) {
    function getMidtransConfig(PDO $pdo): array {
        $config = [
            'enabled' => false,
            'server_key' => '',
            'client_key' => '',
            'endpoint' => 'https://app.sandbox.midtrans.com/snap/v1/transactions',
            'environment' => 'sandbox',
        ];

        try {
            $stmt = $pdo->prepare("SELECT api_key, api_secret, endpoint_url, environment, is_active FROM external_apis WHERE api_code = 'payment_gateway' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $row = false;
        }
        if (!$row) {
            return $config;
        }

        $serverKey = trim((string)($row['api_key'] ?? ''));
        $endpoint = trim((string)($row['endpoint_url'] ?? ''));
        $host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));

        $config['server_key'] = $serverKey;
        $config['client_key'] = trim((string)($row['api_secret'] ?? ''));
        $config['environment'] = ($row['environment'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox';
        if ($endpoint !== '') {
            $config['endpoint'] = $endpoint;
        } elseif ($config['environment'] === 'production') {
            $config['endpoint'] = 'https://app.midtrans.com/snap/v1/transactions';
        }

        $isDemoKey = $serverKey === '' || stripos($serverKey, 'demo') !== false || stripos($serverKey, 'example') !== false;
        $isMidtransHost = $host === '' || str_ends_with($host, 'midtrans.com');
        $config['enabled'] = ((int)($row['is_active'] ?? 0) === 1) && !$isDemoKey && $isMidtransHost
            && str_starts_with(strtolower($config['endpoint']), 'https://');

        return $config;
    }
}

if (!function_exists('isMidtransConfigured')) {
    function isMidtransConfigured(PDO $pdo): bool {
        return getMidtransConfig($pdo)['enabled'];
    }
}

if (!function_exists('createMidtransTransaction')) {
    /**
     * Buat transaksi Snap Midtrans untuk pelunasan tagihan.
     *
     * @param array $bill    Baris student_bills (id, title, amount, student_id)
     * @param array $student Baris users siswa (name, email, phone)
     * @param int   $amount  Nominal yang ditagihkan (sisa tagihan, Rupiah penuh)
     * @return array{success:bool, disabled?:bool, order_id?:string, token?:string, redirect_url?:string, message:string}
     */
    function createMidtransTransaction(PDO $pdo, array $bill, array $student, int $amount, string $finishUrl = '', string $orderPrefix = 'BILL'): array {
        $config = getMidtransConfig($pdo);
        if (!$config['enabled']) {
            return [
                'success' => false,
                'disabled' => true,
                'message' => 'Payment gateway Midtrans belum dikonfigurasi (Server Key kosong/demo atau gateway nonaktif). Hubungi administrator sekolah.',
            ];
        }
        if ($amount <= 0) {
            return ['success' => false, 'message' => 'Nominal pembayaran tidak valid.'];
        }

        $billId = (int)$bill['id'];
        $orderPrefix = preg_replace('/[^A-Z]/', '', strtoupper($orderPrefix)) ?: 'BILL';
        $orderId = $orderPrefix . '-' . $billId . '-' . time();

        $customer = ['first_name' => mb_substr(trim((string)($student['name'] ?? 'Siswa')), 0, 50)];
        $email = trim((string)($student['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $customer['email'] = $email;
        }
        $phone = preg_replace('/[^0-9+]/', '', trim((string)($student['phone'] ?? '')));
        if ($phone !== '' && $phone !== '-') {
            $customer['phone'] = $phone;
        }

        $payload = [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $amount,
            ],
            'item_details' => [[
                'id' => (string)$billId,
                'price' => $amount,
                'quantity' => 1,
                'name' => mb_substr(trim((string)($bill['title'] ?? 'Tagihan sekolah')), 0, 50),
            ]],
            'customer_details' => $customer,
        ];
        if ($finishUrl !== '') {
            $payload['callbacks'] = [
                'finish' => $finishUrl,
                'error' => $finishUrl,
                'unfinish' => $finishUrl,
            ];
        }

        $ch = curl_init($config['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Basic ' . base64_encode($config['server_key'] . ':'),
            ],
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

        if ($raw === false || $curlError !== '') {
            error_log('Midtrans create transaction failed: ' . $curlError);
            return ['success' => false, 'message' => 'Gagal menghubungi payment gateway. Silakan coba kembali beberapa saat lagi.'];
        }

        $resp = json_decode((string)$raw, true);
        if (!is_array($resp) || (($resp['token'] ?? '') === '' && ($resp['redirect_url'] ?? '') === '')) {
            error_log('Midtrans create transaction rejected (HTTP ' . $httpCode . '): ' . (string)$raw);
            return ['success' => false, 'message' => 'Payment gateway menolak pembuatan transaksi. Periksa konfigurasi Server Key di panel API eksternal.'];
        }

        // Simpan order_id terakhir pada tagihan agar webhook dapat mencocokkan callback.
        // Prefix lain (mis. PPDB) disimpan pemanggil pada tabelnya masing-masing.
        if ($orderPrefix === 'BILL') {
            try {
                $pdo->prepare("UPDATE student_bills SET gateway_trx_id = ?, payment_channel = 'midtrans_snap' WHERE id = ?")
                    ->execute([$orderId, $billId]);
            } catch (Throwable $e) {
                error_log('Failed to persist Midtrans order_id: ' . $e->getMessage());
            }
        }

        return [
            'success' => true,
            'order_id' => $orderId,
            'token' => (string)($resp['token'] ?? ''),
            'redirect_url' => (string)($resp['redirect_url'] ?? ''),
            'message' => 'Transaksi Midtrans berhasil dibuat.',
        ];
    }
}
