<?php
/**
 * Helper Modul Kantin & Koperasi Cashless.
 *
 * Berisi:
 * - Logika murni (limit belanja, periode rekap, total keranjang) agar mudah diuji.
 * - Operasi inti POS: checkout, pembatalan (void), dan pencatatan mutasi stok.
 * - initKantinTables(): upgrade skema sekali per instalasi (marker file).
 */

function kantinRoundMoney(float $amount): float
{
    return round($amount, 2);
}

function kantinRupiah(float $amount): string
{
    return 'Rp ' . number_format($amount, 0, ',', '.');
}

/**
 * Parse input limit belanja.
 * - kosong  => null (tanpa batas)
 * - "0"     => 0.0 (belanja diblokir)
 * - > 0     => nominal batas
 *
 * @return array{ok: bool, value: ?float, error: string}
 */
function kantinParseLimitInput(?string $raw): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return ['ok' => true, 'value' => null, 'error' => ''];
    }
    if (!is_numeric($raw)) {
        return ['ok' => false, 'value' => null, 'error' => 'Limit harus berupa angka.'];
    }
    $value = (float)$raw;
    if ($value < 0) {
        return ['ok' => false, 'value' => null, 'error' => 'Limit tidak boleh negatif.'];
    }
    return ['ok' => true, 'value' => kantinRoundMoney($value), 'error' => ''];
}

/**
 * Awal periode rekap limit: hari ini, minggu berjalan (mulai Senin), bulan berjalan.
 *
 * @return array{daily: int, weekly: int, monthly: int}
 */
function kantinPeriodStarts(?int $now = null): array
{
    $now = $now ?? time();
    return [
        'daily' => (int)strtotime('today', $now),
        'weekly' => (int)strtotime('monday this week', $now),
        'monthly' => (int)strtotime(date('Y-m-01', $now)),
    ];
}

/**
 * Cek apakah nominal transaksi masih berada dalam semua limit yang dipasang.
 *
 * @param array{daily: ?float, weekly: ?float, monthly: ?float} $limits
 * @param array{daily: float, weekly: float, monthly: float} $spent
 * @return array{ok: bool, reason: string}
 */
function kantinCanSpend(array $limits, array $spent, float $amount): array
{
    $labels = ['daily' => 'harian', 'weekly' => 'mingguan', 'monthly' => 'bulanan'];
    foreach ($labels as $key => $label) {
        $limit = $limits[$key] ?? null;
        if ($limit === null) {
            continue;
        }
        $used = (float)($spent[$key] ?? 0);
        if ($used + $amount > (float)$limit) {
            return [
                'ok' => false,
                'reason' => 'Melebihi limit belanja ' . $label . ' (' . kantinRupiah((float)$limit) . '). Terpakai: ' . kantinRupiah($used) . '.',
            ];
        }
    }
    return ['ok' => true, 'reason' => ''];
}

/**
 * Sisa limit untuk ditampilkan (null = tanpa batas).
 *
 * @return array{daily: ?float, weekly: ?float, monthly: ?float}
 */
function kantinRemainingLimits(array $limits, array $spent): array
{
    $remaining = [];
    foreach (['daily', 'weekly', 'monthly'] as $key) {
        $limit = $limits[$key] ?? null;
        $remaining[$key] = $limit === null ? null : max(0.0, kantinRoundMoney((float)$limit - (float)($spent[$key] ?? 0)));
    }
    return $remaining;
}

function kantinCartTotal(array $items): float
{
    $total = 0.0;
    foreach ($items as $item) {
        $total += (float)($item['price'] ?? 0) * max(1, (int)($item['qty'] ?? 1));
    }
    return kantinRoundMoney($total);
}

function kantinProductCategories(): array
{
    return ['makanan', 'minuman', 'atk', 'seragam', 'lainnya'];
}

/**
 * Normalisasi daftar kategori yang diblokir orang tua.
 */
function kantinParseBlockedCategories($raw): array
{
    $list = is_array($raw) ? $raw : explode(',', (string)$raw);
    $clean = [];
    foreach ($list as $value) {
        $value = strtolower(trim((string)$value));
        if ($value !== '') {
            $clean[] = $value;
        }
    }
    return array_values(array_intersect(kantinProductCategories(), array_unique($clean)));
}

/**
 * Suffix penguncian baris; SQLite (dipakai test) tidak mendukung FOR UPDATE.
 */
function kantinLockSuffix(PDO $pdo): string
{
    try {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    } catch (Throwable $e) {
        return '';
    }
}

function kantinEnsureSavingsAccount(PDO $pdo, int $studentId): void
{
    try {
        $pdo->prepare("INSERT INTO student_savings_accounts (student_id, balance) VALUES (?, 0.00)")->execute([$studentId]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() !== '23000') {
            throw $e;
        }
    }
}

/**
 * Rekap belanja cashless seorang siswa untuk periode limit.
 *
 * @return array{daily: float, weekly: float, monthly: float}
 */
function kantinSpentByStudent(PDO $pdo, int $studentId, ?int $now = null): array
{
    $starts = kantinPeriodStarts($now);
    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN created_at >= ? THEN total_amount ELSE 0 END), 0) AS daily,
            COALESCE(SUM(CASE WHEN created_at >= ? THEN total_amount ELSE 0 END), 0) AS weekly,
            COALESCE(SUM(CASE WHEN created_at >= ? THEN total_amount ELSE 0 END), 0) AS monthly
        FROM kantin_orders
        WHERE student_id = ?
          AND payment_method = 'cashless_savings'
          AND status = 'paid'
          AND created_at >= ?
    ");
    $stmt->execute([
        date('Y-m-d H:i:s', $starts['daily']),
        date('Y-m-d H:i:s', $starts['weekly']),
        date('Y-m-d H:i:s', $starts['monthly']),
        $studentId,
        date('Y-m-d H:i:s', $starts['monthly']),
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'daily' => (float)($row['daily'] ?? 0),
        'weekly' => (float)($row['weekly'] ?? 0),
        'monthly' => (float)($row['monthly'] ?? 0),
    ];
}

/**
 * @return array{daily: ?float, weekly: ?float, monthly: ?float}
 */
function kantinLimitsFromRow(array $row): array
{
    return [
        'daily' => isset($row['daily_spend_limit']) && $row['daily_spend_limit'] !== null ? (float)$row['daily_spend_limit'] : null,
        'weekly' => isset($row['weekly_spend_limit']) && $row['weekly_spend_limit'] !== null ? (float)$row['weekly_spend_limit'] : null,
        'monthly' => isset($row['monthly_spend_limit']) && $row['monthly_spend_limit'] !== null ? (float)$row['monthly_spend_limit'] : null,
    ];
}

function kantinLimitsForStudent(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("SELECT daily_spend_limit, weekly_spend_limit, monthly_spend_limit FROM student_savings_accounts WHERE student_id = ? LIMIT 1");
    $stmt->execute([$studentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'daily' => isset($row['daily_spend_limit']) && $row['daily_spend_limit'] !== null ? (float)$row['daily_spend_limit'] : null,
        'weekly' => isset($row['weekly_spend_limit']) && $row['weekly_spend_limit'] !== null ? (float)$row['weekly_spend_limit'] : null,
        'monthly' => isset($row['monthly_spend_limit']) && $row['monthly_spend_limit'] !== null ? (float)$row['monthly_spend_limit'] : null,
    ];
}

function kantinSaveLimits(PDO $pdo, int $studentId, ?float $daily, ?float $weekly, ?float $monthly): void
{
    kantinEnsureSavingsAccount($pdo, $studentId);
    $pdo->prepare("UPDATE student_savings_accounts SET daily_spend_limit = ?, weekly_spend_limit = ?, monthly_spend_limit = ? WHERE student_id = ?")
        ->execute([
            $daily === null ? null : kantinRoundMoney($daily),
            $weekly === null ? null : kantinRoundMoney($weekly),
            $monthly === null ? null : kantinRoundMoney($monthly),
            $studentId,
        ]);
}

/**
 * Validasi otorisasi + simpan limit dari request (dipakai halaman web & API).
 *
 * @return array{ok: bool, message: string}
 */
function kantinSaveLimitsFromRequest(PDO $pdo, int $actorId, string $actorRole, array $post): array
{
    $isStaff = in_array($actorRole, ['administrator', 'staf'], true);
    if (!$isStaff && $actorRole !== 'orang_tua') {
        return ['ok' => false, 'message' => 'Tidak diizinkan mengubah limit belanja.'];
    }

    $studentId = (int)($post['limit_student_id'] ?? 0);
    if ($studentId <= 0) {
        return ['ok' => false, 'message' => 'Pilih siswa terlebih dahulu.'];
    }

    $allowed = $isStaff;
    if (!$allowed) {
        $chk = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?");
        $chk->execute([$actorId, $studentId]);
        $allowed = (bool)$chk->fetchColumn();
    }
    if (!$allowed) {
        return ['ok' => false, 'message' => 'Tidak diizinkan mengubah limit siswa tersebut.'];
    }

    $daily = kantinParseLimitInput($post['daily_spend_limit'] ?? '');
    $weekly = kantinParseLimitInput($post['weekly_spend_limit'] ?? '');
    $monthly = kantinParseLimitInput($post['monthly_spend_limit'] ?? '');
    if (!$daily['ok'] || !$weekly['ok'] || !$monthly['ok']) {
        return ['ok' => false, 'message' => $daily['error'] ?: ($weekly['error'] ?: $monthly['error'])];
    }

    kantinSaveLimits($pdo, $studentId, $daily['value'], $weekly['value'], $monthly['value']);

    // Kategori yang diblokir hanya diubah bila form memang mengirimkannya.
    if (isset($post['blocked_categories_present'])) {
        $blocked = kantinParseBlockedCategories($post['blocked_categories'] ?? []);
        $pdo->prepare("UPDATE student_savings_accounts SET blocked_categories = ? WHERE student_id = ?")
            ->execute([$blocked ? implode(',', $blocked) : null, $studentId]);
    }

    return ['ok' => true, 'message' => 'Limit belanja diperbarui. Kosong = tanpa batas, 0 = belanja diblokir.'];
}

/**
 * Buat baris top up saldo online (status pending).
 */
function kantinCreateTopup(PDO $pdo, int $studentId, float $amount, int $createdBy): int
{
    $pdo->prepare("INSERT INTO student_savings_topups (student_id, amount, created_by, gateway_status) VALUES (?, ?, ?, 'pending')")
        ->execute([$studentId, kantinRoundMoney($amount), $createdBy]);
    return (int)$pdo->lastInsertId();
}

/**
 * Kredit saldo dari webhook gateway (idempoten terhadap callback berulang).
 *
 * @return array{ok: bool, already: bool, message: string, student_id: int, amount: float, balance: ?float}
 */
function kantinCreditTopup(PDO $pdo, int $topupId, string $gatewayOrderId, float $paidAmount, string $channel = 'QRIS'): array
{
    $fail = static fn(string $message): array => ['ok' => false, 'already' => false, 'message' => $message, 'student_id' => 0, 'amount' => 0.0, 'balance' => null];
    if ($topupId <= 0 || trim($gatewayOrderId) === '') {
        return $fail('Data top up tidak valid.');
    }

    try {
        $pdo->beginTransaction();
        $lock = kantinLockSuffix($pdo);
        $stmt = $pdo->prepare("SELECT * FROM student_savings_topups WHERE id = ? AND gateway_order_id = ? LIMIT 1{$lock}");
        $stmt->execute([$topupId, trim($gatewayOrderId)]);
        $topup = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$topup) {
            $pdo->rollBack();
            return $fail('Data top up tidak ditemukan untuk order gateway ini.');
        }

        $studentId = (int)$topup['student_id'];
        $amount = (float)$topup['amount'];
        if ($topup['gateway_status'] === 'paid') {
            $pdo->rollBack();
            return ['ok' => true, 'already' => true, 'message' => 'Top up sudah diproses sebelumnya.', 'student_id' => $studentId, 'amount' => $amount, 'balance' => null];
        }
        if ($paidAmount > 0 && abs($paidAmount - $amount) > 0.01) {
            $pdo->rollBack();
            return $fail('Nominal pembayaran gateway tidak sesuai dengan data top up.');
        }

        kantinEnsureSavingsAccount($pdo, $studentId);
        $stmtBal = $pdo->prepare("SELECT balance FROM student_savings_accounts WHERE student_id = ? LIMIT 1{$lock}");
        $stmtBal->execute([$studentId]);
        $balance = (float)$stmtBal->fetchColumn();
        $newBalance = kantinRoundMoney($balance + $amount);

        $pdo->prepare("UPDATE student_savings_accounts SET balance = ? WHERE student_id = ?")->execute([$newBalance, $studentId]);
        $pdo->prepare("INSERT INTO student_savings_transactions (student_id, tx_type, amount, balance_after, description, officer_id, reference_type, reference_id) VALUES (?, 'setor', ?, ?, ?, NULL, 'savings_topup', ?)")
            ->execute([$studentId, $amount, $newBalance, 'Top up saldo online via ' . $channel, $topupId]);
        $pdo->prepare("UPDATE student_savings_topups SET gateway_status = 'paid', payment_channel = ?, paid_at = ? WHERE id = ?")
            ->execute([mb_substr($channel, 0, 40), date('Y-m-d H:i:s'), $topupId]);

        $pdo->commit();
        return ['ok' => true, 'already' => false, 'message' => 'Saldo top up berhasil ditambahkan.', 'student_id' => $studentId, 'amount' => $amount, 'balance' => $newBalance];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Kantin topup credit failed: ' . $e->getMessage());
        return $fail('Gagal memproses top up.');
    }
}

function kantinRecordStockMovement(PDO $pdo, int $productId, int $qtyChange, string $movementType, ?string $reference = null, ?int $officerId = null): void
{
    try {
        $pdo->prepare("INSERT INTO kantin_stock_movements (product_id, qty_change, movement_type, reference, officer_id) VALUES (?, ?, ?, ?, ?)")
            ->execute([$productId, $qtyChange, $movementType, $reference, $officerId]);
    } catch (PDOException $e) {
        error_log('Kantin stock movement failed: ' . $e->getMessage());
    }
}

/**
 * Proses checkout POS (stok, saldo, limit, PIN) dalam satu transaksi.
 *
 * @return array{ok: bool, message: string, order_code: ?string, total: float, balance: ?float, items: array}
 */
function kantinCheckout(PDO $pdo, int $studentId, array $cart, string $paymentMethod, ?string $pin, string $notes, int $officerId): array
{
    $fail = static function (string $message): array {
        return ['ok' => false, 'message' => $message, 'order_code' => null, 'total' => 0.0, 'balance' => null, 'items' => []];
    };

    $paymentMethod = $paymentMethod === 'tunai' ? 'tunai' : 'cashless_savings';
    if ($studentId <= 0 || empty($cart)) {
        return $fail('Pilih siswa dan minimal 1 item belanja.');
    }

    try {
        $pdo->beginTransaction();

        $stmtSiswa = $pdo->prepare("SELECT id, name, role, status FROM users WHERE id = ? LIMIT 1");
        $stmtSiswa->execute([$studentId]);
        $siswa = $stmtSiswa->fetch(PDO::FETCH_ASSOC);
        if (!$siswa || $siswa['role'] !== 'siswa' || ($siswa['status'] ?? 'aktif') !== 'aktif') {
            $pdo->rollBack();
            return $fail('Siswa tidak ditemukan atau tidak aktif.');
        }

        $lock = kantinLockSuffix($pdo);
        $total = 0.0;
        $verifiedItems = [];
        foreach ($cart as $item) {
            $pid = (int)($item['id'] ?? 0);
            $qty = max(1, (int)($item['qty'] ?? 1));
            $stmtP = $pdo->prepare("SELECT id, name, category, price, stock, partner_id FROM kantin_products WHERE id = ? AND is_active = 1 LIMIT 1{$lock}");
            $stmtP->execute([$pid]);
            $prod = $stmtP->fetch(PDO::FETCH_ASSOC);
            if (!$prod || (int)$prod['stock'] < $qty) {
                $pdo->rollBack();
                return $fail('Stok tidak mencukupi untuk produk: ' . ($prod['name'] ?? ('#' . $pid)));
            }
            $subtotal = kantinRoundMoney((float)$prod['price'] * $qty);
            $total = kantinRoundMoney($total + $subtotal);
            $verifiedItems[] = [
                'id' => (int)$prod['id'],
                'name' => $prod['name'],
                'category' => $prod['category'],
                'partner_id' => isset($prod['partner_id']) ? (int)$prod['partner_id'] : null,
                'price' => (float)$prod['price'],
                'qty' => $qty,
                'subtotal' => $subtotal,
            ];
        }

        $currentBalance = null;
        if ($paymentMethod === 'cashless_savings') {
            kantinEnsureSavingsAccount($pdo, $studentId);
            $stmtBal = $pdo->prepare("SELECT balance, pin_hash, daily_spend_limit, weekly_spend_limit, monthly_spend_limit, blocked_categories FROM student_savings_accounts WHERE student_id = ? LIMIT 1{$lock}");
            $stmtBal->execute([$studentId]);
            $acc = $stmtBal->fetch(PDO::FETCH_ASSOC) ?: [];
            $currentBalance = (float)($acc['balance'] ?? 0);

            if (!empty($acc['pin_hash'])) {
                if ($pin === null || $pin === '' || !password_verify($pin, (string)$acc['pin_hash'])) {
                    $pdo->rollBack();
                    return $fail('PIN siswa salah atau belum diisi.');
                }
            }

            $blockedCategories = kantinParseBlockedCategories($acc['blocked_categories'] ?? '');
            foreach ($verifiedItems as $item) {
                if (in_array((string)$item['category'], $blockedCategories, true)) {
                    $pdo->rollBack();
                    return $fail('Kategori "' . $item['category'] . '" diblokir oleh orang tua untuk pembelian ini.');
                }
            }

            $limits = [
                'daily' => $acc['daily_spend_limit'] !== null ? (float)$acc['daily_spend_limit'] : null,
                'weekly' => $acc['weekly_spend_limit'] !== null ? (float)$acc['weekly_spend_limit'] : null,
                'monthly' => $acc['monthly_spend_limit'] !== null ? (float)$acc['monthly_spend_limit'] : null,
            ];
            $limitCheck = kantinCanSpend($limits, kantinSpentByStudent($pdo, $studentId), $total);
            if (!$limitCheck['ok']) {
                $pdo->rollBack();
                return $fail($limitCheck['reason']);
            }

            if ($currentBalance < $total) {
                $pdo->rollBack();
                return $fail('Saldo tabungan siswa tidak mencukupi (Saldo: ' . kantinRupiah($currentBalance) . ', Total: ' . kantinRupiah($total) . ').');
            }
        }

        // Tautkan ke shift kasir yang sedang terbuka (jika ada).
        $shiftId = null;
        try {
            $stmtShift = $pdo->prepare("SELECT id FROM kantin_shifts WHERE officer_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
            $stmtShift->execute([$officerId]);
            $shiftId = $stmtShift->fetchColumn() ?: null;
        } catch (PDOException $e) {
            $shiftId = null;
        }

        $orderCode = 'KNT-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $pdo->prepare("INSERT INTO kantin_orders (order_code, student_id, officer_id, shift_id, total_amount, payment_method, items_json, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$orderCode, $studentId, $officerId, $shiftId, $total, $paymentMethod, json_encode($verifiedItems, JSON_UNESCAPED_UNICODE), $notes]);
        $orderId = (int)$pdo->lastInsertId();

        $newBalance = null;
        if ($paymentMethod === 'cashless_savings') {
            $newBalance = kantinRoundMoney((float)$currentBalance - $total);
            $pdo->prepare("UPDATE student_savings_accounts SET balance = ? WHERE student_id = ?")->execute([$newBalance, $studentId]);
            $pdo->prepare("INSERT INTO student_savings_transactions (student_id, tx_type, amount, balance_after, description, officer_id, reference_type, reference_id) VALUES (?, 'kantin', ?, ?, ?, ?, 'kantin_order', ?)")
                ->execute([$studentId, $total, $newBalance, 'Belanja Kantin/Koperasi (' . count($verifiedItems) . ' item) #' . $orderCode, $officerId, $orderId]);
        }

        foreach ($verifiedItems as $item) {
            $pdo->prepare("UPDATE kantin_products SET stock = stock - ? WHERE id = ?")->execute([$item['qty'], $item['id']]);
            kantinRecordStockMovement($pdo, $item['id'], -$item['qty'], 'sale', $orderCode, $officerId);
        }

        $pdo->commit();
        return [
            'ok' => true,
            'message' => 'Transaksi berhasil.',
            'order_code' => $orderCode,
            'total' => $total,
            'balance' => $newBalance,
            'items' => $verifiedItems,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Kantin checkout failed: ' . $e->getMessage());
        return $fail('Transaksi gagal diproses. Silakan coba kembali atau hubungi administrator.');
    }
}

/**
 * Batalkan transaksi: kembalikan stok dan saldo, tandai order void.
 *
 * @return array{ok: bool, message: string, total: float}
 */
function kantinVoidOrder(PDO $pdo, int $orderId, string $reason, int $officerId): array
{
    $reason = trim($reason);
    if ($reason === '') {
        return ['ok' => false, 'message' => 'Alasan pembatalan wajib diisi.', 'total' => 0.0];
    }

    try {
        $pdo->beginTransaction();
        $lock = kantinLockSuffix($pdo);
        $stmt = $pdo->prepare("SELECT * FROM kantin_orders WHERE id = ? LIMIT 1{$lock}");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Transaksi tidak ditemukan.', 'total' => 0.0];
        }
        if (($order['status'] ?? 'paid') === 'void') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Transaksi ini sudah dibatalkan.', 'total' => 0.0];
        }

        $total = (float)$order['total_amount'];
        $items = json_decode((string)($order['items_json'] ?? '[]'), true) ?: [];
        foreach ($items as $item) {
            $pid = (int)($item['id'] ?? 0);
            $qty = max(1, (int)($item['qty'] ?? 1));
            if ($pid <= 0) {
                continue;
            }
            $pdo->prepare("UPDATE kantin_products SET stock = stock + ? WHERE id = ?")->execute([$qty, $pid]);
            kantinRecordStockMovement($pdo, $pid, $qty, 'void', (string)$order['order_code'], $officerId);
        }

        if (($order['payment_method'] ?? '') === 'cashless_savings') {
            $studentId = (int)$order['student_id'];
            kantinEnsureSavingsAccount($pdo, $studentId);
            $stmtBal = $pdo->prepare("SELECT balance FROM student_savings_accounts WHERE student_id = ? LIMIT 1{$lock}");
            $stmtBal->execute([$studentId]);
            $balance = (float)$stmtBal->fetchColumn();
            $newBalance = kantinRoundMoney($balance + $total);
            $pdo->prepare("UPDATE student_savings_accounts SET balance = ? WHERE student_id = ?")->execute([$newBalance, $studentId]);
            $pdo->prepare("INSERT INTO student_savings_transactions (student_id, tx_type, amount, balance_after, description, officer_id, reference_type, reference_id) VALUES (?, 'setor', ?, ?, ?, ?, 'kantin_void', ?)")
                ->execute([$studentId, $total, $newBalance, 'Refund pembatalan kantin ' . $order['order_code'], $officerId, $orderId]);
        }

        $pdo->prepare("UPDATE kantin_orders SET status = 'void', void_reason = ?, voided_by = ?, voided_at = ? WHERE id = ?")
            ->execute([$reason, $officerId, date('Y-m-d H:i:s'), $orderId]);

        $pdo->commit();
        return ['ok' => true, 'message' => 'Transaksi ' . $order['order_code'] . ' dibatalkan.', 'total' => $total];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Kantin void failed: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Pembatalan gagal diproses.', 'total' => 0.0];
    }
}

/**
 * Shift kasir yang sedang terbuka untuk seorang petugas (null bila tidak ada).
 */
function kantinActiveShift(PDO $pdo, int $officerId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM kantin_shifts WHERE officer_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$officerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * @return array{ok: bool, message: string, shift: ?array}
 */
function kantinOpenShift(PDO $pdo, int $officerId, string $notes = ''): array
{
    if (kantinActiveShift($pdo, $officerId)) {
        return ['ok' => false, 'message' => 'Anda masih memiliki shift kasir yang terbuka.', 'shift' => null];
    }
    $shiftCode = 'SHF-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $pdo->prepare("INSERT INTO kantin_shifts (shift_code, officer_id, status, opening_notes, opened_at) VALUES (?, ?, 'open', ?, ?)")
        ->execute([$shiftCode, $officerId, $notes !== '' ? $notes : null, date('Y-m-d H:i:s')]);
    return [
        'ok' => true,
        'message' => 'Shift kasir dibuka: ' . $shiftCode,
        'shift' => ['id' => (int)$pdo->lastInsertId(), 'shift_code' => $shiftCode],
    ];
}

/**
 * Rekap transaksi yang tertaut ke satu shift.
 *
 * @return array{tx_count: int, cashless: float, cash: float, void: float}
 */
function kantinShiftTotals(PDO $pdo, int $shiftId): array
{
    $stmt = $pdo->prepare("SELECT
            COUNT(*) AS tx_count,
            COALESCE(SUM(CASE WHEN status = 'paid' AND payment_method = 'cashless_savings' THEN total_amount ELSE 0 END), 0) AS cashless,
            COALESCE(SUM(CASE WHEN status = 'paid' AND payment_method = 'tunai' THEN total_amount ELSE 0 END), 0) AS cash,
            COALESCE(SUM(CASE WHEN status = 'void' THEN total_amount ELSE 0 END), 0) AS void_total
        FROM kantin_orders WHERE shift_id = ?");
    $stmt->execute([$shiftId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'tx_count' => (int)($row['tx_count'] ?? 0),
        'cashless' => (float)($row['cashless'] ?? 0),
        'cash' => (float)($row['cash'] ?? 0),
        'void' => (float)($row['void_total'] ?? 0),
    ];
}

/**
 * @return array{ok: bool, message: string, totals: array}
 */
function kantinCloseShift(PDO $pdo, int $shiftId, int $officerId, string $notes = ''): array
{
    $emptyTotals = ['tx_count' => 0, 'cashless' => 0.0, 'cash' => 0.0, 'void' => 0.0];
    $stmt = $pdo->prepare("SELECT * FROM kantin_shifts WHERE id = ? AND officer_id = ? LIMIT 1");
    $stmt->execute([$shiftId, $officerId]);
    $shift = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$shift) {
        return ['ok' => false, 'message' => 'Shift tidak ditemukan atau bukan milik Anda.', 'totals' => $emptyTotals];
    }
    if ($shift['status'] !== 'open') {
        return ['ok' => false, 'message' => 'Shift ini sudah ditutup.', 'totals' => $emptyTotals];
    }

    $totals = kantinShiftTotals($pdo, $shiftId);
    $stmtClose = $pdo->prepare("UPDATE kantin_shifts SET status = 'closed', closing_notes = ?, closed_at = ? WHERE id = ? AND status = 'open'");
    $stmtClose->execute([$notes !== '' ? $notes : null, date('Y-m-d H:i:s'), $shiftId]);
    if ($stmtClose->rowCount() === 0) {
        return ['ok' => false, 'message' => 'Shift ini sudah ditutup.', 'totals' => $emptyTotals];
    }

    return [
        'ok' => true,
        'message' => 'Shift ditutup. Cashless: ' . kantinRupiah($totals['cashless']) . ', Tunai: ' . kantinRupiah($totals['cash']) . ', Void: ' . kantinRupiah($totals['void']) . '.',
        'totals' => $totals,
    ];
}

/**
 * Notifikasi orang tua setelah anak berbelanja (in-app/push).
 */
function kantinNotifyParents(PDO $pdo, int $studentId, string $studentName, float $total, ?float $balance): int
{
    if (!function_exists('sendUserNotification')) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("SELECT parent_id FROM parent_students WHERE student_id = ?");
        $stmt->execute([$studentId]);
        $parentIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$parentIds) {
            return 0;
        }
        $body = 'Belanja kantin ' . $studentName . ' sebesar ' . kantinRupiah($total) . '.';
        if ($balance !== null) {
            $body .= ' Sisa saldo: ' . kantinRupiah($balance) . '.';
            if ($balance < 10000) {
                $body .= ' Saldo menipis, mohon lakukan top up.';
            }
        }
        return sendUserNotification($pdo, $parentIds, 'kantin', 'Transaksi kantin ' . $studentName, $body, 'kantin/index.php');
    } catch (Throwable $e) {
        error_log('Kantin parent notification failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Rate limit sederhana berbasis sesi.
 */
function kantinRateLimited(string $key, int $max = 10, int $windowSeconds = 60): bool
{
    $now = time();
    $rate = $_SESSION[$key] ?? ['start' => $now, 'count' => 0];
    if (!is_array($rate) || $now - (int)($rate['start'] ?? 0) > $windowSeconds) {
        $rate = ['start' => $now, 'count' => 0];
    }
    $rate['count'] = (int)($rate['count'] ?? 0) + 1;
    $_SESSION[$key] = $rate;
    return $rate['count'] > $max;
}

/**
 * Upgrade skema kantin sekali per instalasi.
 */
function initKantinTables(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $marker = __DIR__ . '/.kantin_upgraded_v4';
    if (file_exists($marker)) {
        $done = true;
        return;
    }

    $statements = [
        "CREATE TABLE IF NOT EXISTS `kantin_shifts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `shift_code` VARCHAR(40) NOT NULL,
            `officer_id` INT NOT NULL,
            `status` ENUM('open','closed') NOT NULL DEFAULT 'open',
            `opening_notes` VARCHAR(255) DEFAULT NULL,
            `closing_notes` VARCHAR(255) DEFAULT NULL,
            `opened_at` DATETIME NOT NULL,
            `closed_at` DATETIME DEFAULT NULL,
            UNIQUE KEY `uk_kantin_shift_code` (`shift_code`),
            KEY `idx_kantin_shift_officer` (`officer_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE `kantin_orders` ADD COLUMN `shift_id` INT DEFAULT NULL AFTER `officer_id`",
        "ALTER TABLE `kantin_orders` ADD COLUMN `status` ENUM('paid','void') NOT NULL DEFAULT 'paid' AFTER `notes`",
        "ALTER TABLE `kantin_orders` ADD COLUMN `void_reason` VARCHAR(255) DEFAULT NULL AFTER `status`",
        "ALTER TABLE `kantin_orders` ADD COLUMN `voided_by` INT DEFAULT NULL AFTER `void_reason`",
        "ALTER TABLE `kantin_orders` ADD COLUMN `voided_at` DATETIME DEFAULT NULL AFTER `voided_by`",
        "ALTER TABLE `kantin_orders` ADD KEY `idx_kantin_student_created` (`student_id`, `created_at`)",
        "ALTER TABLE `kantin_orders` ADD KEY `idx_kantin_created` (`created_at`)",
        "ALTER TABLE `kantin_products` ADD COLUMN `sku` VARCHAR(60) DEFAULT NULL AFTER `category`",
        "ALTER TABLE `kantin_products` ADD COLUMN `cost_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `price`",
        "ALTER TABLE `kantin_products` ADD COLUMN `min_stock` INT NOT NULL DEFAULT 5 AFTER `stock`",
        "ALTER TABLE `kantin_products` ADD COLUMN `supplier` VARCHAR(150) DEFAULT NULL AFTER `min_stock`",
        "ALTER TABLE `kantin_products` ADD COLUMN `partner_id` INT DEFAULT NULL AFTER `supplier`",
        "ALTER TABLE `kantin_products` ADD KEY `idx_kantin_product_partner` (`partner_id`)",
        "ALTER TABLE `kantin_products` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`",
        "ALTER TABLE `kantin_products` ADD UNIQUE KEY `uk_kantin_sku` (`sku`)",
        "ALTER TABLE `student_savings_accounts` ADD COLUMN `weekly_spend_limit` DECIMAL(12,2) DEFAULT NULL AFTER `daily_spend_limit`",
        "ALTER TABLE `student_savings_accounts` ADD COLUMN `monthly_spend_limit` DECIMAL(12,2) DEFAULT NULL AFTER `weekly_spend_limit`",
        "ALTER TABLE `student_savings_accounts` ADD COLUMN `blocked_categories` VARCHAR(255) DEFAULT NULL AFTER `monthly_spend_limit`",
        "ALTER TABLE `student_savings_transactions` ADD COLUMN `reference_type` VARCHAR(30) DEFAULT NULL AFTER `officer_id`",
        "ALTER TABLE `student_savings_transactions` ADD COLUMN `reference_id` INT DEFAULT NULL AFTER `reference_type`",
        "CREATE TABLE IF NOT EXISTS `student_savings_topups` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `amount` DECIMAL(14,2) NOT NULL,
            `gateway_order_id` VARCHAR(80) DEFAULT NULL,
            `gateway_status` ENUM('pending','paid','expired','failed') NOT NULL DEFAULT 'pending',
            `payment_channel` VARCHAR(40) DEFAULT NULL,
            `created_by` INT DEFAULT NULL,
            `paid_at` DATETIME DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_topup_order` (`gateway_order_id`),
            KEY `idx_topup_student` (`student_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `kantin_stock_movements` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `product_id` INT NOT NULL,
            `qty_change` INT NOT NULL,
            `movement_type` ENUM('initial','restock','sale','void','adjustment') NOT NULL DEFAULT 'adjustment',
            `reference` VARCHAR(80) DEFAULT NULL,
            `officer_id` INT DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_kantin_stock_product` (`product_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // Constraint DB yang aman: relasi terjaga tanpa menghapus riwayat keuangan
        // (penghapusan user yang masih punya transaksi memang ditolak).
        "ALTER TABLE `kantin_shifts` ADD CONSTRAINT `fk_kantin_shift_officer` FOREIGN KEY (`officer_id`) REFERENCES `users` (`id`)",
        "ALTER TABLE `kantin_orders` ADD CONSTRAINT `fk_kantin_order_shift` FOREIGN KEY (`shift_id`) REFERENCES `kantin_shifts` (`id`) ON DELETE SET NULL",
        "ALTER TABLE `kantin_orders` ADD CONSTRAINT `fk_kantin_order_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`)",
        "ALTER TABLE `kantin_orders` ADD CONSTRAINT `fk_kantin_order_officer` FOREIGN KEY (`officer_id`) REFERENCES `users` (`id`)",
        "ALTER TABLE `kantin_stock_movements` ADD CONSTRAINT `fk_kantin_stock_product` FOREIGN KEY (`product_id`) REFERENCES `kantin_products` (`id`) ON DELETE CASCADE",
        "ALTER TABLE `kantin_products` ADD CONSTRAINT `chk_kantin_product_stock` CHECK (`stock` >= 0)",
        "ALTER TABLE `kantin_orders` ADD CONSTRAINT `chk_kantin_order_total` CHECK (`total_amount` >= 0)",
    ];
    foreach ($statements as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // Kolom/index sudah ada atau data lama tidak memenuhi constraint.
        }
    }

    // Marker hanya ditulis bila kolom dan tabel baru benar-benar siap.
    try {
        $pdo->query("SELECT `status`, `void_reason`, `voided_by`, `voided_at`, `shift_id` FROM `kantin_orders` LIMIT 1");
        $pdo->query("SELECT 1 FROM `kantin_shifts` LIMIT 1");
        $pdo->query("SELECT `sku`, `cost_price`, `min_stock`, `supplier`, `partner_id` FROM `kantin_products` LIMIT 1");
        $pdo->query("SELECT `weekly_spend_limit`, `monthly_spend_limit`, `blocked_categories` FROM `student_savings_accounts` LIMIT 1");
        $pdo->query("SELECT `reference_type`, `reference_id` FROM `student_savings_transactions` LIMIT 1");
        $pdo->query("SELECT 1 FROM `kantin_stock_movements` LIMIT 1");
        $pdo->query("SELECT 1 FROM `student_savings_topups` LIMIT 1");
        @file_put_contents($marker, date('Y-m-d H:i:s'));
        $done = true;
    } catch (PDOException $e) {
        // Biarkan tanpa marker; percobaan berikutnya mengulang.
    }
}
