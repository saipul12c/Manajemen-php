<?php
/**
 * Modul Kantin & Koperasi Cashless (POS)
 * Terintegrasi dengan Tabungan / Dompet Digital Siswa, Limit Harian/Mingguan/Bulanan,
 * Scan QR/RFID, barcode produk, pembatalan transaksi, mutasi stok & struk.
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
requireLogin();
requireRole(['administrator', 'staf', 'siswa', 'orang_tua']);
initKantinTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_staff = in_array($user_role, ['administrator', 'staf'], true);
$page_title = __t('kantin.index.page_title', 'Kantin & Koperasi Cashless');
$message = '';
$message_type = 'success';
$receiptLink = '';

// Token bersama untuk seluruh form di halaman ini (sekali pakai; halaman
// dirender ulang setelah POST sehingga form lain mendapat token baru).
$csrf = csrfField();

// =========================================================================
// SHIFT KASIR (Admin/Staf)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['open_shift']) && $is_staff) {
    if (!validateCsrfToken()) {
        $message = __t('kantin.index.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
        $shiftResult = kantinOpenShift($pdo, $user_id, trim((string)($_POST['shift_notes'] ?? '')));
        $message = $shiftResult['message'];
        $message_type = $shiftResult['ok'] ? 'success' : 'error';
        if ($shiftResult['ok']) {
            logActivity($pdo, 'KANTIN_SHIFT_OPEN', 'Membuka shift kasir ' . $shiftResult['shift']['shift_code']);
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['close_shift']) && $is_staff) {
    if (!validateCsrfToken()) {
        $message = __t('kantin.index.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
        $shiftId = (int)($_POST['shift_id'] ?? 0);
        $shiftResult = kantinCloseShift($pdo, $shiftId, $user_id, trim((string)($_POST['shift_notes'] ?? '')));
        $message = $shiftResult['message'];
        $message_type = $shiftResult['ok'] ? 'success' : 'error';
        if ($shiftResult['ok']) {
            logActivity($pdo, 'KANTIN_SHIFT_CLOSE', "Menutup shift kasir ID $shiftId");
        }
    }
}

// =========================================================================
// EXPORT CSV REKAP TRANSAKSI (Admin/Staf) - streaming + filter tanggal
// =========================================================================
if ($is_staff && ($_GET['export'] ?? '') === 'csv') {
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $where = [];
    $params = [];
    if ($from !== '' && strtotime($from) !== false) {
        $where[] = 'o.created_at >= ?';
        $params[] = date('Y-m-d 00:00:00', strtotime($from));
    }
    if ($to !== '' && strtotime($to) !== false) {
        $where[] = 'o.created_at <= ?';
        $params[] = date('Y-m-d 23:59:59', strtotime($to));
    }
    $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rekap-kantin-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [__t('kantin.index.csv_code', 'Kode Transaksi'), __t('kantin.index.csv_date', 'Tanggal'), __t('kantin.common.student', 'Siswa'), 'NISN', __t('kantin.index.csv_method', 'Metode'), __t('kantin.common.status', 'Status'), __t('kantin.index.csv_total', 'Total (Rp)'), __t('kantin.common.note', 'Catatan')]);
    $stmt = $pdo->prepare("SELECT o.order_code, o.created_at, u.name, u.nisn, o.payment_method, o.status, o.total_amount, o.notes
        FROM kantin_orders o JOIN users u ON o.student_id = u.id
        {$sqlWhere} ORDER BY o.created_at DESC");
    $stmt->execute($params);
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, array_map('sanitizeCsvCell', [
            $r['order_code'],
            $r['created_at'],
            $r['name'],
            $r['nisn'] ?: '-',
            $r['payment_method'],
            $r['status'] ?? 'paid',
            $r['total_amount'],
            $r['notes'] ?? '',
        ]));
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('kantin.index.csrf_invalid', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
        // =================================================================
        // ATUR LIMIT BELANJA (Admin/Staf/Orang Tua)
        // =================================================================
        if (isset($_POST['save_limits']) && ($is_staff || $user_role === 'orang_tua')) {
            $limitResult = kantinSaveLimitsFromRequest($pdo, $user_id, $user_role, $_POST);
            $message = $limitResult['message'];
            $message_type = $limitResult['ok'] ? 'success' : 'error';
            if ($limitResult['ok']) {
                logActivity($pdo, 'KANTIN_LIMIT_UPDATE', 'Memperbarui limit belanja siswa ID ' . (int)($_POST['limit_student_id'] ?? 0));
            }
        }

        // =================================================================
        // RESET PIN SISWA (Admin/Staf)
        // =================================================================
        if (isset($_POST['reset_student_pin']) && $is_staff) {
            $target_sid = (int)($_POST['limit_student_id'] ?? 0);
            if ($target_sid > 0) {
                kantinEnsureSavingsAccount($pdo, $target_sid);
                $pdo->prepare("UPDATE student_savings_accounts SET pin_hash = NULL WHERE student_id = ?")->execute([$target_sid]);
                logActivity($pdo, 'KANTIN_PIN_RESET', "Mereset PIN dompet siswa ID $target_sid");
                $message = __t('kantin.index.pin_reset', 'PIN siswa berhasil direset. Siswa dapat membuat PIN baru.');
            }
        }

        // =================================================================
        // ATUR PIN SENDIRI (Siswa)
        // =================================================================
        if (isset($_POST['save_pin']) && $user_role === 'siswa') {
            $newPin = trim((string)($_POST['new_pin'] ?? ''));
            $confirmPin = trim((string)($_POST['confirm_pin'] ?? ''));
            if (!preg_match('/^\d{4,6}$/', $newPin)) {
                $message = __t('kantin.index.pin_invalid', 'PIN harus berupa 4-6 digit angka.');
                $message_type = 'error';
            } elseif ($newPin !== $confirmPin) {
                $message = __t('kantin.index.pin_mismatch', 'Konfirmasi PIN tidak sama.');
                $message_type = 'error';
            } else {
                kantinEnsureSavingsAccount($pdo, $user_id);
                $pdo->prepare("UPDATE student_savings_accounts SET pin_hash = ? WHERE student_id = ?")
                    ->execute([password_hash($newPin, PASSWORD_DEFAULT), $user_id]);
                $message = __t('kantin.index.pin_saved', 'PIN dompet berhasil disimpan.');
            }
        }

        // =================================================================
        // TAMBAH / EDIT PRODUK (Admin/Staf)
        // =================================================================
        if (isset($_POST['save_product']) && $is_staff) {
            $pid = (int)($_POST['product_id'] ?? 0);
            $pname = trim((string)($_POST['name'] ?? ''));
            $pcat = in_array($_POST['category'] ?? '', kantinProductCategories(), true) ? $_POST['category'] : 'makanan';
            $psku = trim((string)($_POST['sku'] ?? ''));
            $pprice = kantinRoundMoney(max(0, (float)($_POST['price'] ?? 0)));
            $pcost = kantinRoundMoney(max(0, (float)($_POST['cost_price'] ?? 0)));
            $pstock = max(0, (int)($_POST['stock'] ?? 0));
            $pmin = max(0, (int)($_POST['min_stock'] ?? 5));
            $psupplier = trim((string)($_POST['supplier'] ?? ''));
            $removePhoto = isset($_POST['remove_photo']);

            // Foto produk (opsional): berkas disimpan aman di uploads/, path-nya di DB.
            $newPhoto = null;
            $uploadError = '';
            if (!empty($_FILES['photo']['name']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $uploadRes = saveSecureUpload(
                    $_FILES['photo'],
                    'kantin',
                    ['jpg', 'jpeg', 'png', 'webp'],
                    ['image/jpeg', 'image/png', 'image/webp'],
                    2 * 1024 * 1024,
                    'produk'
                );
                if ($uploadRes['success']) {
                    $newPhoto = (string)$uploadRes['path'];
                } else {
                    $uploadError = (string)($uploadRes['error'] ?? __t('kantin.index.upload_failed', 'Foto produk gagal diunggah.'));
                }
            }

            if ($pname === '' || $pprice <= 0) {
                $message = __t('kantin.index.name_price_required', 'Nama produk dan harga wajib diisi dengan benar.');
                $message_type = 'error';
            } elseif ($uploadError !== '') {
                $message = $uploadError;
                $message_type = 'error';
            } else {
                try {
                    if ($pid > 0) {
                        $stmtOld = $pdo->prepare("SELECT stock, photo_url FROM kantin_products WHERE id = ? LIMIT 1");
                        $stmtOld->execute([$pid]);
                        $oldProduct = $stmtOld->fetch(PDO::FETCH_ASSOC);
                        if (!$oldProduct) {
                            if ($newPhoto !== null) {
                                deleteStoredUpload($newPhoto);
                            }
                            $message = __t('kantin.index.product_not_found', 'Produk tidak ditemukan.');
                            $message_type = 'error';
                        } else {
                            $oldPhoto = (string)($oldProduct['photo_url'] ?? '');
                            $finalPhoto = $newPhoto !== null ? $newPhoto : ($removePhoto ? null : $oldPhoto);
                            $pdo->prepare("UPDATE kantin_products SET name = ?, category = ?, sku = ?, price = ?, cost_price = ?, stock = ?, min_stock = ?, supplier = ?, photo_url = ? WHERE id = ?")
                                ->execute([$pname, $pcat, $psku !== '' ? $psku : null, $pprice, $pcost, $pstock, $pmin, $psupplier !== '' ? $psupplier : null, $finalPhoto, $pid]);
                            if (($newPhoto !== null || $removePhoto) && $oldPhoto !== '') {
                                deleteStoredUpload($oldPhoto);
                            }
                            if ((int)$oldProduct['stock'] !== $pstock) {
                                $diff = $pstock - (int)$oldProduct['stock'];
                                kantinRecordStockMovement($pdo, $pid, $diff, $diff > 0 ? 'restock' : 'adjustment', 'Edit produk', $user_id);
                            }
                            logActivity($pdo, 'KANTIN_PRODUCT_EDIT', "Memperbarui produk kantin ID $pid: $pname");
                            $message = __t('kantin.index.product_updated', 'Produk berhasil diperbarui.');
                        }
                    } else {
                        $pdo->prepare("INSERT INTO kantin_products (name, category, sku, price, cost_price, stock, min_stock, supplier, photo_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                            ->execute([$pname, $pcat, $psku !== '' ? $psku : null, $pprice, $pcost, $pstock, $pmin, $psupplier !== '' ? $psupplier : null, $newPhoto]);
                        $newPid = (int)$pdo->lastInsertId();
                        if ($pstock > 0) {
                            kantinRecordStockMovement($pdo, $newPid, $pstock, 'initial', 'Stok awal', $user_id);
                        }
                        logActivity($pdo, 'KANTIN_PRODUCT_ADD', "Menambah produk kantin: $pname");
                        $message = __t('kantin.index.product_added', 'Produk baru berhasil ditambahkan.');
                    }
                } catch (PDOException $e_prod) {
                    if ($newPhoto !== null) {
                        deleteStoredUpload($newPhoto);
                    }
                    if ((string)$e_prod->getCode() === '23000') {
                        $message = __t('kantin.index.sku_used', 'SKU/barcode sudah digunakan produk lain.');
                    } else {
                        error_log('Kantin product save failed: ' . $e_prod->getMessage());
                        $message = __t('kantin.index.save_failed', 'Gagal menyimpan produk.');
                    }
                    $message_type = 'error';
                }
            }
        }

        // =================================================================
        // NONAKTIFKAN / AKTIFKAN PRODUK (Admin/Staf)
        // =================================================================
        if (isset($_POST['delete_product']) && $is_staff) {
            $pid = (int)($_POST['product_id'] ?? 0);
            if ($pid > 0) {
                $pdo->prepare("UPDATE kantin_products SET is_active = 0 WHERE id = ?")->execute([$pid]);
                logActivity($pdo, 'KANTIN_PRODUCT_DEACTIVATE', "Menonaktifkan produk kantin ID $pid");
                $message = __t('kantin.index.product_deactivated', 'Produk dinonaktifkan dari katalog.');
            }
        }
        if (isset($_POST['activate_product']) && $is_staff) {
            $pid = (int)($_POST['product_id'] ?? 0);
            if ($pid > 0) {
                $pdo->prepare("UPDATE kantin_products SET is_active = 1 WHERE id = ?")->execute([$pid]);
                logActivity($pdo, 'KANTIN_PRODUCT_ACTIVATE', "Mengaktifkan kembali produk kantin ID $pid");
                $message = __t('kantin.index.product_activated', 'Produk diaktifkan kembali.');
            }
        }

        // =================================================================
        // CHECKOUT POS (Admin/Staf)
        // =================================================================
        if (isset($_POST['checkout_pos']) && $is_staff) {
            if (kantinRateLimited('kantin_checkout_rate', 10, 60)) {
                $message = __t('kantin.index.rate_limited', 'Terlalu banyak percobaan transaksi. Tunggu satu menit lalu coba lagi.');
                $message_type = 'error';
            } elseif (!hash_equals((string)($_SESSION['kantin_pos_token'] ?? ''), (string)($_POST['checkout_token'] ?? ''))) {
                $message = __t('kantin.index.invalid_checkout', 'Sesi checkout tidak valid atau sudah diproses. Silakan ulangi transaksi.');
                $message_type = 'error';
            } else {
                unset($_SESSION['kantin_pos_token']);
                $student_id = (int)($_POST['student_id'] ?? 0);
                $cart = json_decode((string)($_POST['cart_json'] ?? '[]'), true);
                $checkout = kantinCheckout(
                    $pdo,
                    $student_id,
                    is_array($cart) ? $cart : [],
                    (string)($_POST['payment_method'] ?? 'cashless_savings'),
                    isset($_POST['pos_student_pin']) ? (string)$_POST['pos_student_pin'] : null,
                    trim((string)($_POST['notes'] ?? '')),
                    $user_id
                );
                if ($checkout['ok']) {
                    $receiptLink = 'receipt.php?code=' . urlencode((string)$checkout['order_code']);
                    $message = __tf('kantin.index.checkout_success', ['code' => $checkout['order_code'], 'total' => formatRupiah((float)$checkout['total'])], 'Transaksi :code berhasil! Total: :total.');
                    logActivity($pdo, 'KANTIN_CHECKOUT', 'Transaksi POS ' . $checkout['order_code'] . ' sebesar ' . (float)$checkout['total']);

                    $stmtName = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                    $stmtName->execute([$student_id]);
                    $studentName = (string)($stmtName->fetchColumn() ?: __t('kantin.common.student', 'Siswa'));
                    kantinNotifyParents($pdo, $student_id, $studentName, (float)$checkout['total'], $checkout['balance'] !== null ? (float)$checkout['balance'] : null);
                } else {
                    $message = $checkout['message'];
                    $message_type = 'error';
                }
            }
        }

        // =================================================================
        // BATALKAN TRANSAKSI / VOID (Admin/Staf)
        // =================================================================
        if (isset($_POST['void_order']) && $is_staff) {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $void = kantinVoidOrder($pdo, $orderId, (string)($_POST['void_reason'] ?? ''), $user_id);
            $message = $void['message'];
            $message_type = $void['ok'] ? 'success' : 'error';
            if ($void['ok']) {
                logActivity($pdo, 'KANTIN_VOID', "Membatalkan transaksi ID $orderId sebesar " . (float)$void['total']);
            }
        }
    }
}

// Token checkout baru untuk form berikutnya.
$posToken = bin2hex(random_bytes(16));
$_SESSION['kantin_pos_token'] = $posToken;

// =========================================================================
// DATA UNTUK TAMPILAN
// =========================================================================
$products = $pdo->query("SELECT * FROM kantin_products WHERE is_active = 1 ORDER BY category ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
$inactiveProducts = $is_staff
    ? $pdo->query("SELECT * FROM kantin_products WHERE is_active = 0 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$lowStockProducts = array_values(array_filter($products, static function (array $p): bool {
    return (int)$p['stock'] <= (int)($p['min_stock'] ?? 5);
}));

$students = $is_staff
    ? $pdo->query("SELECT u.id, u.name, u.nisn, u.rfid_uid, COALESCE(s.balance, 0) AS balance,
            s.daily_spend_limit, s.weekly_spend_limit, s.monthly_spend_limit, s.blocked_categories,
            (s.pin_hash IS NOT NULL) AS has_pin
        FROM users u LEFT JOIN student_savings_accounts s ON u.id = s.student_id
        WHERE u.role = 'siswa' AND u.status = 'aktif' ORDER BY u.name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$my_children = [];
if ($user_role === 'orang_tua') {
    $stmtC = $pdo->prepare("SELECT u.id, u.name, u.nisn, COALESCE(s.balance, 0) AS balance,
            s.daily_spend_limit, s.weekly_spend_limit, s.monthly_spend_limit, s.blocked_categories
        FROM users u JOIN parent_students ps ON u.id = ps.student_id
        LEFT JOIN student_savings_accounts s ON u.id = s.student_id
        WHERE ps.parent_id = ? ORDER BY u.name ASC");
    $stmtC->execute([$user_id]);
    $my_children = $stmtC->fetchAll(PDO::FETCH_ASSOC);
    foreach ($my_children as &$child) {
        $child['limits'] = kantinLimitsFromRow($child);
        $child['spent'] = kantinSpentByStudent($pdo, (int)$child['id']);
        $child['remaining'] = kantinRemainingLimits($child['limits'], $child['spent']);
    }
    unset($child);
}

$my_wallet = null;
if ($user_role === 'siswa') {
    kantinEnsureSavingsAccount($pdo, $user_id);
    $stmtW = $pdo->prepare("SELECT balance, pin_hash, daily_spend_limit, weekly_spend_limit, monthly_spend_limit FROM student_savings_accounts WHERE student_id = ? LIMIT 1");
    $stmtW->execute([$user_id]);
    $walletRow = $stmtW->fetch(PDO::FETCH_ASSOC) ?: [];
    $my_wallet = [
        'balance' => (float)($walletRow['balance'] ?? 0),
        'has_pin' => !empty($walletRow['pin_hash']),
        'limits' => kantinLimitsFromRow($walletRow),
        'spent' => kantinSpentByStudent($pdo, $user_id),
    ];
    $my_wallet['remaining'] = kantinRemainingLimits($my_wallet['limits'], $my_wallet['spent']);
}

$activeShift = null;
$activeShiftTotals = null;
$recentShifts = [];
$today_stats = ['total' => 0.0, 'cashless' => 0.0, 'tunai' => 0.0, 'count' => 0, 'void' => 0];
if ($is_staff) {
    $dayStart = date('Y-m-d 00:00:00');
    $dayEnd = date('Y-m-d H:i:s', strtotime('tomorrow'));
    $stmtStat = $pdo->prepare("SELECT
            SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) AS cnt,
            COALESCE(SUM(CASE WHEN status = 'paid' THEN total_amount ELSE 0 END), 0) AS tot,
            COALESCE(SUM(CASE WHEN status = 'paid' AND payment_method = 'cashless_savings' THEN total_amount ELSE 0 END), 0) AS cashless,
            COALESCE(SUM(CASE WHEN status = 'paid' AND payment_method = 'tunai' THEN total_amount ELSE 0 END), 0) AS tunai,
            SUM(CASE WHEN status = 'void' THEN 1 ELSE 0 END) AS void_cnt
        FROM kantin_orders WHERE created_at >= ? AND created_at < ?");
    $stmtStat->execute([$dayStart, $dayEnd]);
    $st = $stmtStat->fetch(PDO::FETCH_ASSOC) ?: [];
    $today_stats = [
        'total' => (float)($st['tot'] ?? 0),
        'cashless' => (float)($st['cashless'] ?? 0),
        'tunai' => (float)($st['tunai'] ?? 0),
        'count' => (int)($st['cnt'] ?? 0),
        'void' => (int)($st['void_cnt'] ?? 0),
    ];

    $orders = $pdo->query("SELECT o.*, u.name AS student_name, u.nisn FROM kantin_orders o JOIN users u ON o.student_id = u.id ORDER BY o.created_at DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
    $stockMovements = $pdo->query("SELECT m.*, p.name AS product_name, u.name AS officer_name
        FROM kantin_stock_movements m
        JOIN kantin_products p ON p.id = m.product_id
        LEFT JOIN users u ON u.id = m.officer_id
        ORDER BY m.id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);

    $activeShift = kantinActiveShift($pdo, $user_id);
    $activeShiftTotals = $activeShift ? kantinShiftTotals($pdo, (int)$activeShift['id']) : null;
    $recentShifts = $pdo->query("SELECT s.*, u.name AS officer_name FROM kantin_shifts s LEFT JOIN users u ON u.id = s.officer_id ORDER BY s.id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($recentShifts as &$shiftRow) {
        $shiftRow['totals'] = kantinShiftTotals($pdo, (int)$shiftRow['id']);
    }
    unset($shiftRow);
} elseif ($user_role === 'siswa') {
    $stmtO = $pdo->prepare("SELECT o.*, u.name AS student_name FROM kantin_orders o JOIN users u ON o.student_id = u.id WHERE o.student_id = ? ORDER BY o.created_at DESC LIMIT 20");
    $stmtO->execute([$user_id]);
    $orders = $stmtO->fetchAll(PDO::FETCH_ASSOC);
    $stockMovements = [];
} else {
    $stmtO = $pdo->prepare("SELECT o.*, u.name AS student_name FROM kantin_orders o JOIN users u ON o.student_id = u.id JOIN parent_students ps ON o.student_id = ps.student_id WHERE ps.parent_id = ? ORDER BY o.created_at DESC LIMIT 20");
    $stmtO->execute([$user_id]);
    $orders = $stmtO->fetchAll(PDO::FETCH_ASSOC);
    $stockMovements = [];
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900"><?= htmlspecialchars(__t('kantin.index.heading', 'Kantin & Koperasi Cashless')) ?></h1>
            <p class="text-sm text-slate-500 mt-1"><?= htmlspecialchars(__t('kantin.index.subtitle', 'POS non-tunai dengan QR/RFID kartu siswa, limit belanja berlapis, pembatalan transaksi, mutasi stok, dan cetak struk.')) ?></p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?php if ($is_staff): ?>
            <a href="closing.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-700 text-xs font-semibold">
                <i class="fa-solid fa-cash-register"></i> <?= htmlspecialchars(__t('kantin.index.close_register', 'Tutup Kasir')) ?>
            </a>
            <form method="GET" class="flex flex-wrap items-center gap-2 bg-white border border-slate-200 rounded-xl px-3 py-2">
                <input type="hidden" name="export" value="csv">
                <input type="date" name="from" class="rounded-lg border-slate-300 text-xs" title="<?= htmlspecialchars(__t('kantin.index.date_from', 'Dari tanggal'), ENT_QUOTES, 'UTF-8') ?>">
                <input type="date" name="to" class="rounded-lg border-slate-300 text-xs" title="<?= htmlspecialchars(__t('kantin.index.date_to', 'Sampai tanggal'), ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold">
                    <i class="fa-solid fa-file-csv"></i> <?= htmlspecialchars(__t('kantin.index.export_csv', 'Ekspor CSV')) ?>
                </button>
            </form>
            <?php endif; ?>
            <a href="../keuangan/savings.php" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-sm font-semibold transition">
                <i class="fa-solid fa-wallet"></i> <?= htmlspecialchars(__t('kantin.index.savings_balance', 'Saldo Tabungan')) ?>
            </a>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="p-4 rounded-xl border <?= $message_type === 'error' ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800' ?> text-sm">
            <?= htmlspecialchars($message) ?>
            <?php if ($receiptLink !== ''): ?>
                <a href="<?= htmlspecialchars($receiptLink) ?>" target="_blank" class="underline font-bold ml-1"><?= htmlspecialchars(__t('kantin.index.print_receipt', 'Cetak Struk')) ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($is_staff): ?>
    <!-- Ringkasan Omzet Hari Ini -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-sm">
            <div class="text-xs font-semibold text-slate-500 uppercase"><?= htmlspecialchars(__tf('kantin.index.today_revenue', ['count' => (int)$today_stats['count']], 'Omzet Hari Ini (:count Transaksi)')) ?></div>
            <div class="text-2xl font-bold text-slate-900 mt-1"><?= formatRupiah($today_stats['total']) ?></div>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-sm">
            <div class="text-xs font-semibold text-indigo-600 uppercase"><?= htmlspecialchars(__t('kantin.common.cashless_savings', 'Cashless Tabungan')) ?></div>
            <div class="text-2xl font-bold text-indigo-700 mt-1"><?= formatRupiah($today_stats['cashless']) ?></div>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-sm">
            <div class="text-xs font-semibold text-emerald-600 uppercase"><?= htmlspecialchars(__t('kantin.index.cash_payments', 'Pembayaran Tunai')) ?></div>
            <div class="text-2xl font-bold text-emerald-700 mt-1"><?= formatRupiah($today_stats['tunai']) ?></div>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200 p-4 shadow-sm">
            <div class="text-xs font-semibold text-rose-600 uppercase"><?= htmlspecialchars(__t('kantin.index.voided_today', 'Dibatalkan Hari Ini')) ?></div>
            <div class="text-2xl font-bold text-rose-700 mt-1"><?= (int)$today_stats['void'] ?> <?= htmlspecialchars(__t('kantin.index.tx_lower', 'transaksi')) ?></div>
        </div>
    </div>

    <!-- Shift Kasir -->
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-bold text-slate-800"><i class="fa-solid fa-user-clock mr-1 text-indigo-500"></i> <?= htmlspecialchars(__t('kantin.index.shift_heading', 'Shift Kasir')) ?></h2>
            <?php if ($activeShift): ?>
                <span class="text-xs font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded"><?= htmlspecialchars(__tf('kantin.index.shift_active', ['code' => $activeShift['shift_code'], 'opened' => $activeShift['opened_at']], 'Shift aktif: :code (sejak :opened)')) ?></span>
            <?php else: ?>
                <span class="text-xs font-semibold text-slate-500 bg-slate-100 px-2 py-0.5 rounded"><?= htmlspecialchars(__t('kantin.index.shift_none', 'Belum ada shift aktif')) ?> &mdash; <?= htmlspecialchars(__t('kantin.index.shift_none_hint', 'transaksi tetap bisa diproses, tetapi tidak masuk rekap shift')) ?></span>
            <?php endif; ?>
        </div>

        <?php if ($activeShift && $activeShiftTotals): ?>
        <div class="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
            <div class="rounded-xl bg-slate-50 p-3"><div class="text-[11px] uppercase font-semibold text-slate-500"><?= htmlspecialchars(__t('kantin.index.tx_label', 'Transaksi')) ?></div><div class="font-bold text-slate-800 mt-0.5"><?= (int)$activeShiftTotals['tx_count'] ?></div></div>
            <div class="rounded-xl bg-indigo-50 p-3"><div class="text-[11px] uppercase font-semibold text-indigo-600"><?= htmlspecialchars(__t('kantin.common.cashless', 'Cashless')) ?></div><div class="font-bold text-indigo-700 mt-0.5"><?= formatRupiah($activeShiftTotals['cashless']) ?></div></div>
            <div class="rounded-xl bg-emerald-50 p-3"><div class="text-[11px] uppercase font-semibold text-emerald-600"><?= htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?></div><div class="font-bold text-emerald-700 mt-0.5"><?= formatRupiah($activeShiftTotals['cash']) ?></div></div>
            <div class="rounded-xl bg-rose-50 p-3"><div class="text-[11px] uppercase font-semibold text-rose-600"><?= htmlspecialchars(__t('kantin.common.void', 'Void')) ?></div><div class="font-bold text-rose-700 mt-0.5"><?= formatRupiah($activeShiftTotals['void']) ?></div></div>
        </div>
        <form method="POST" class="mt-3 flex flex-wrap gap-2 items-center">
            <?= $csrf ?>
            <input type="hidden" name="shift_id" value="<?= (int)$activeShift['id'] ?>">
            <input type="text" name="shift_notes" maxlength="255" placeholder="<?= htmlspecialchars(__t('kantin.index.shift_close_notes', 'Catatan tutup shift (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border-slate-300 text-sm flex-1 min-w-[200px]">
            <button type="submit" name="close_shift" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.index.confirm_close_shift', 'Tutup shift ini? Pastikan uang tunai sudah dihitung.')), ENT_QUOTES, 'UTF-8') ?>);" class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold"><?= htmlspecialchars(__t('kantin.index.close_shift', 'Tutup Shift')) ?></button>
        </form>
        <?php else: ?>
        <form method="POST" class="mt-3 flex flex-wrap gap-2 items-center">
            <?= $csrf ?>
            <input type="text" name="shift_notes" maxlength="255" placeholder="<?= htmlspecialchars(__t('kantin.index.shift_open_notes', 'Catatan buka shift (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border-slate-300 text-sm flex-1 min-w-[200px]">
            <button type="submit" name="open_shift" class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold"><?= htmlspecialchars(__t('kantin.index.open_shift', 'Buka Shift')) ?></button>
        </form>
        <?php endif; ?>

        <?php if ($recentShifts): ?>
        <details class="mt-3">
            <summary class="cursor-pointer text-xs font-semibold text-slate-600"><?= htmlspecialchars(__t('kantin.index.shift_history', 'Riwayat shift terakhir')) ?></summary>
            <div class="overflow-x-auto mt-2">
                <table class="w-full text-xs text-left">
                    <thead class="text-slate-500 uppercase bg-slate-50">
                        <tr>
                            <th class="px-3 py-2"><?= htmlspecialchars(__t('kantin.common.code', 'Kode')) ?></th>
                            <th class="px-3 py-2"><?= htmlspecialchars(__t('kantin.common.cashier', 'Kasir')) ?></th>
                            <th class="px-3 py-2"><?= htmlspecialchars(__t('kantin.common.status', 'Status')) ?></th>
                            <th class="px-3 py-2"><?= htmlspecialchars(__t('kantin.index.shift_open', 'Buka')) ?></th>
                            <th class="px-3 py-2"><?= htmlspecialchars(__t('kantin.index.shift_close', 'Tutup')) ?></th>
                            <th class="px-3 py-2 text-right"><?= htmlspecialchars(__t('kantin.common.cashless', 'Cashless')) ?></th>
                            <th class="px-3 py-2 text-right"><?= htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?></th>
                            <th class="px-3 py-2 text-right"><?= htmlspecialchars(__t('kantin.common.void', 'Void')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach ($recentShifts as $shiftRow): ?>
                        <tr>
                            <td class="px-3 py-2 font-mono"><?= htmlspecialchars($shiftRow['shift_code']) ?></td>
                            <td class="px-3 py-2"><?= htmlspecialchars($shiftRow['officer_name'] ?? '-') ?></td>
                            <td class="px-3 py-2"><span class="px-1.5 py-0.5 rounded text-[10px] font-bold uppercase <?= $shiftRow['status'] === 'open' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?>"><?= $shiftRow['status'] === 'open' ? htmlspecialchars(__t('kantin.index.shift_open', 'Buka')) : htmlspecialchars(__t('kantin.index.shift_close', 'Tutup')) ?></span></td>
                            <td class="px-3 py-2 text-slate-500"><?= htmlspecialchars($shiftRow['opened_at']) ?></td>
                            <td class="px-3 py-2 text-slate-500"><?= htmlspecialchars($shiftRow['closed_at'] ?? '-') ?></td>
                            <td class="px-3 py-2 text-right"><?= formatRupiah($shiftRow['totals']['cashless']) ?></td>
                            <td class="px-3 py-2 text-right"><?= formatRupiah($shiftRow['totals']['cash']) ?></td>
                            <td class="px-3 py-2 text-right"><?= formatRupiah($shiftRow['totals']['void']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Katalog Produk -->
        <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                <h2 class="font-bold text-slate-800"><?= htmlspecialchars(__t('kantin.index.catalog_heading', 'Katalog Produk Kantin & Koperasi')) ?></h2>
                <div class="flex items-center gap-2">
                    <input type="text" id="productScanInput" placeholder="<?= htmlspecialchars(__t('kantin.index.scan_product_ph', 'Scan barcode/SKU + Enter'), ENT_QUOTES, 'UTF-8') ?>" onkeydown="if(event.key==='Enter'){event.preventDefault();scanProductCode();}" class="rounded-lg border-slate-300 text-xs w-52">
                    <button type="button" onclick="openProductModal(null)" class="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold">
                        + <?= htmlspecialchars(__t('kantin.index.add_product', 'Tambah Produk')) ?>
                    </button>
                </div>
            </div>
            <?php if ($lowStockProducts): ?>
                <div class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    <i class="fa-solid fa-triangle-exclamation mr-1"></i>
                    <?= htmlspecialchars(__tf('kantin.index.low_stock_warning', ['count' => count($lowStockProducts)], ':count produk stoknya menipis:')) ?> <?= htmlspecialchars(implode(', ', array_slice(array_column($lowStockProducts, 'name'), 0, 5))) ?><?= count($lowStockProducts) > 5 ? ', ...' : '' ?>
                </div>
            <?php endif; ?>
            <?php if (empty($products)): ?>
                <p class="text-sm text-slate-500 py-8 text-center"><?= htmlspecialchars(__t('kantin.index.no_products', 'Belum ada produk. Klik "+ Tambah Produk" untuk memulai.')) ?></p>
            <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3">
                    <?php foreach ($products as $p): ?>
                        <div class="border border-slate-200 rounded-xl p-3 flex flex-col justify-between hover:border-indigo-300 transition">
                            <div>
                                <?php if (!empty($p['photo_url'])): ?>
                                    <img src="<?= htmlspecialchars(resolveAssetUrl($p['photo_url'], '../../')) ?>" alt="<?= htmlspecialchars($p['name']) ?>" class="mb-2 h-24 w-full rounded-lg border border-slate-200 object-cover">
                                <?php endif; ?>
                                <div class="flex items-center justify-between gap-1">
                                    <span class="inline-block text-[10px] uppercase font-bold px-2 py-0.5 rounded bg-slate-100 text-slate-600"><?= htmlspecialchars($p['category']) ?></span>
                                    <?php if ((int)$p['stock'] <= (int)($p['min_stock'] ?? 5)): ?>
                                        <span class="text-[10px] font-bold text-amber-700 bg-amber-100 px-1.5 py-0.5 rounded"><?= htmlspecialchars(__t('kantin.index.stock_low', 'Stok menipis')) ?></span>
                                    <?php endif; ?>
                                </div>
                                <h3 class="font-semibold text-slate-800 mt-1 text-sm"><?= htmlspecialchars($p['name']) ?></h3>
                                <?php if (!empty($p['sku'])): ?><p class="text-[10px] font-mono text-slate-400">SKU: <?= htmlspecialchars($p['sku']) ?></p><?php endif; ?>
                                <p class="text-indigo-600 font-bold text-sm mt-0.5"><?= formatRupiah((float)$p['price']) ?></p>
                                <?php if ((float)($p['cost_price'] ?? 0) > 0): ?>
                                    <p class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('kantin.index.margin', 'Margin')) ?>: <?= formatRupiah((float)$p['price'] - (float)$p['cost_price']) ?></p>
                                <?php endif; ?>
                                <p class="text-xs text-slate-500"><?= htmlspecialchars(__t('kantin.common.stock', 'Stok')) ?>: <?= (int)$p['stock'] ?><?= $p['supplier'] ? ' &middot; ' . htmlspecialchars($p['supplier']) : '' ?></p>
                            </div>
                            <div class="mt-3 flex items-center gap-2">
                                <button type="button" onclick="addToCart(<?= (int)$p['id'] ?>, <?= json_encode((string)$p['name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= (float)$p['price'] ?>, <?= (int)$p['stock'] ?>)" class="flex-1 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold" <?= (int)$p['stock'] <= 0 ? 'disabled' : '' ?>>
                                    + <?= htmlspecialchars(__t('kantin.index.add_to_cart', 'Keranjang')) ?>
                                </button>
                                <button type="button"
                                    data-id="<?= (int)$p['id'] ?>"
                                    data-name="<?= htmlspecialchars($p['name']) ?>"
                                    data-category="<?= htmlspecialchars($p['category']) ?>"
                                    data-sku="<?= htmlspecialchars($p['sku'] ?? '') ?>"
                                    data-price="<?= (float)$p['price'] ?>"
                                    data-cost="<?= (float)($p['cost_price'] ?? 0) ?>"
                                    data-stock="<?= (int)$p['stock'] ?>"
                                    data-min_stock="<?= (int)($p['min_stock'] ?? 5) ?>"
                                    data-supplier="<?= htmlspecialchars($p['supplier'] ?? '') ?>"
                                    data-photo="<?= htmlspecialchars($p['photo_url'] ?? '') ?>"
                                    onclick="openProductModal(this)" class="px-2 py-1.5 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-600 text-xs">
                                    <i class="fa-solid fa-pen"></i>
                                </button>
                                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.index.confirm_deactivate', 'Nonaktifkan produk ini?')), ENT_QUOTES, 'UTF-8') ?>)">
                                    <?= $csrf ?>
                                    <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" name="delete_product" class="px-2 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-xs">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Kasir POS -->
        <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <h2 class="font-bold text-slate-800"><?= htmlspecialchars(__t('kantin.index.pos_heading', 'Kasir POS')) ?></h2>
                <button type="button" onclick="openQrScanner()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold">
                    <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('kantin.index.scan_camera', 'Scan Kamera')) ?>
                </button>
            </div>
            <form method="POST" id="posForm" onsubmit="return submitPos()">
                <?= $csrf ?>
                <input type="hidden" name="checkout_pos" value="1">
                <input type="hidden" name="checkout_token" value="<?= htmlspecialchars($posToken) ?>">
                <input type="hidden" name="cart_json" id="cart_json" value="[]">
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.select_student', 'Pilih Siswa')) ?></label>
                        <input type="text" id="studentScanInput" placeholder="<?= htmlspecialchars(__t('kantin.index.scan_student_ph', 'Scan QR/RFID/NISN kartu siswa + Enter'), ENT_QUOTES, 'UTF-8') ?>" onkeydown="if(event.key==='Enter'){event.preventDefault();scanStudentCode();}" class="w-full rounded-xl border-slate-300 text-sm mb-2">
                        <select name="student_id" id="student_id" required onchange="updatePinVisibility()" class="w-full rounded-xl border-slate-300 text-sm">
                            <option value=""><?= htmlspecialchars(__t('kantin.index.choose_student', '-- Pilih Siswa --')) ?></option>
                            <?php foreach ($students as $s): ?>
                                <option value="<?= (int)$s['id'] ?>"
                                    data-nisn="<?= htmlspecialchars($s['nisn'] ?? '') ?>"
                                    data-rfid="<?= htmlspecialchars($s['rfid_uid'] ?? '') ?>"
                                    data-has-pin="<?= (int)($s['has_pin'] ?? 0) ?>">
                                    <?= htmlspecialchars($s['name']) ?> (<?= htmlspecialchars($s['nisn'] ?: 'ID-' . $s['id']) ?>) - <?= htmlspecialchars(__t('kantin.common.balance', 'Saldo')) ?>: <?= formatRupiah((float)$s['balance']) ?><?= $s['daily_spend_limit'] !== null ? ' - ' . htmlspecialchars(__t('kantin.index.daily_limit_label', 'Limit/hari')) . ': ' . formatRupiah((float)$s['daily_spend_limit']) : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.payment_method', 'Metode Pembayaran')) ?></label>
                        <select name="payment_method" id="payment_method" onchange="updatePinVisibility()" class="w-full rounded-xl border-slate-300 text-sm">
                            <option value="cashless_savings"><?= htmlspecialchars(__t('kantin.index.pay_cashless_savings', 'Cashless (Potong Saldo Tabungan)')) ?></option>
                            <option value="tunai"><?= htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?></option>
                        </select>
                    </div>
                    <div id="pinWrap" class="hidden">
                        <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.student_pin', 'PIN Siswa')) ?></label>
                        <input type="password" name="pos_student_pin" id="pos_student_pin" inputmode="numeric" autocomplete="off" placeholder="<?= htmlspecialchars(__t('kantin.index.wallet_pin_ph', 'PIN dompet siswa'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                    </div>
                    <div class="border-t border-slate-200 pt-3">
                        <p class="text-xs font-semibold text-slate-600 mb-2"><?= htmlspecialchars(__t('kantin.index.cart_heading', 'Keranjang Belanja')) ?></p>
                        <div id="cartList" class="space-y-2 max-h-48 overflow-y-auto text-sm text-slate-500">
                            <p class="text-xs italic"><?= htmlspecialchars(__t('kantin.index.cart_empty', 'Belum ada item.')) ?></p>
                        </div>
                        <div class="flex items-center justify-between font-bold text-slate-900 mt-3 pt-2 border-t border-slate-200">
                            <span><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></span>
                            <span id="cartTotal">Rp 0</span>
                        </div>
                    </div>
                    <input type="text" name="notes" placeholder="<?= htmlspecialchars(__t('kantin.index.notes_optional', 'Catatan (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                    <button type="submit" id="posSubmitBtn" class="w-full py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-sm">
                        <?= htmlspecialchars(__t('kantin.index.process_payment', 'Proses Pembayaran')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Kelola Limit & PIN Siswa -->
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
        <details>
            <summary class="cursor-pointer font-bold text-slate-800"><i class="fa-solid fa-sliders mr-1 text-indigo-500"></i> <?= htmlspecialchars(__t('kantin.index.manage_limits_heading', 'Kelola Limit Belanja & PIN Siswa')) ?></summary>
            <form method="POST" id="staffLimitForm" class="mt-4 grid grid-cols-1 md:grid-cols-6 gap-3 items-end">
                <?= $csrf ?>
                <div class="md:col-span-2">
                    <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.common.student', 'Siswa')) ?></label>
                    <select name="limit_student_id" required onchange="syncLimitForm(this)" class="w-full rounded-xl border-slate-300 text-sm">
                        <option value=""><?= htmlspecialchars(__t('kantin.index.choose_student', '-- Pilih Siswa --')) ?></option>
                        <?php foreach ($students as $s): ?>
                            <option value="<?= (int)$s['id'] ?>"
                                data-daily="<?= $s['daily_spend_limit'] !== null ? (int)$s['daily_spend_limit'] : '' ?>"
                                data-weekly="<?= $s['weekly_spend_limit'] !== null ? (int)$s['weekly_spend_limit'] : '' ?>"
                                data-monthly="<?= $s['monthly_spend_limit'] !== null ? (int)$s['monthly_spend_limit'] : '' ?>"
                                data-blocked="<?= htmlspecialchars((string)($s['blocked_categories'] ?? '')) ?>">
                                <?= htmlspecialchars($s['name']) ?> (<?= htmlspecialchars($s['nisn'] ?: 'ID-' . $s['id']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.daily_limit', 'Limit Harian')) ?></label>
                    <input type="number" id="staffDailyLimit" name="daily_spend_limit" min="0" step="1000" placeholder="<?= htmlspecialchars(__t('kantin.index.no_limit_ph', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.weekly_limit', 'Limit Mingguan')) ?></label>
                    <input type="number" id="staffWeeklyLimit" name="weekly_spend_limit" min="0" step="1000" placeholder="<?= htmlspecialchars(__t('kantin.index.no_limit_ph', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.monthly_limit', 'Limit Bulanan')) ?></label>
                    <input type="number" id="staffMonthlyLimit" name="monthly_spend_limit" min="0" step="1000" placeholder="<?= htmlspecialchars(__t('kantin.index.no_limit_ph', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                </div>
                <div class="flex gap-2">
                    <button type="submit" name="save_limits" class="flex-1 px-3 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold"><?= htmlspecialchars(__t('kantin.common.save', 'Simpan')) ?></button>
                    <button type="submit" name="reset_student_pin" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.index.confirm_reset_pin', 'Reset PIN dompet siswa ini?')), ENT_QUOTES, 'UTF-8') ?>);" class="px-3 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 text-xs font-semibold" title="<?= htmlspecialchars(__t('kantin.index.reset_pin_title', 'Reset PIN'), ENT_QUOTES, 'UTF-8') ?>">PIN</button>
                </div>
                <div class="md:col-span-6 flex flex-wrap items-center gap-3 text-[11px] text-slate-600">
                    <span class="font-semibold"><?= htmlspecialchars(__t('kantin.index.block_categories', 'Blokir kategori:')) ?></span>
                    <?php foreach (kantinProductCategories() as $cat): ?>
                        <label class="inline-flex items-center gap-1"><input type="checkbox" name="blocked_categories[]" value="<?= $cat ?>" class="rounded border-slate-300"> <?= ucfirst($cat) ?></label>
                    <?php endforeach; ?>
                    <input type="hidden" name="blocked_categories_present" value="1">
                </div>
            </form>
            <p class="text-[11px] text-slate-500 mt-2"><?= htmlspecialchars(__t('kantin.index.limit_hint_prefix', 'Kosongkan kolom untuk tanpa batas; isi')) ?> <strong>0</strong> <?= htmlspecialchars(__t('kantin.index.limit_hint_block', 'untuk memblokir belanja.')) ?> <?= htmlspecialchars(__t('kantin.index.limit_hint_cashless', 'Limit hanya berlaku untuk pembayaran cashless.')) ?></p>
        </details>
    </div>

    <!-- Mutasi Stok -->
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
        <details>
            <summary class="cursor-pointer font-bold text-slate-800"><i class="fa-solid fa-boxes-stacked mr-1 text-emerald-500"></i> <?= htmlspecialchars(__t('kantin.index.stock_movements_heading', 'Mutasi Stok Terakhir')) ?></summary>
            <div class="overflow-x-auto mt-3">
                <table class="w-full text-sm text-left">
                    <thead class="text-xs uppercase text-slate-500 bg-slate-50">
                        <tr><th class="px-4 py-2"><?= htmlspecialchars(__t('kantin.common.time', 'Waktu')) ?></th><th class="px-4 py-2"><?= htmlspecialchars(__t('kantin.common.product', 'Produk')) ?></th><th class="px-4 py-2"><?= htmlspecialchars(__t('kantin.index.type', 'Tipe')) ?></th><th class="px-4 py-2"><?= htmlspecialchars(__t('kantin.index.qty', 'Qty')) ?></th><th class="px-4 py-2"><?= htmlspecialchars(__t('kantin.index.reference', 'Referensi')) ?></th><th class="px-4 py-2"><?= htmlspecialchars(__t('kantin.index.officer', 'Petugas')) ?></th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php if (empty($stockMovements)): ?>
                            <tr><td colspan="6" class="px-4 py-4 text-center text-slate-500"><?= htmlspecialchars(__t('kantin.index.no_stock_movements', 'Belum ada mutasi stok.')) ?></td></tr>
                        <?php else: foreach ($stockMovements as $m): ?>
                            <tr>
                                <td class="px-4 py-2 text-xs text-slate-500"><?= htmlspecialchars($m['created_at']) ?></td>
                                <td class="px-4 py-2 font-medium text-slate-800"><?= htmlspecialchars($m['product_name']) ?></td>
                                <td class="px-4 py-2"><span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $m['movement_type'] === 'sale' ? 'bg-indigo-50 text-indigo-700' : ($m['movement_type'] === 'void' ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700') ?>"><?= htmlspecialchars($m['movement_type']) ?></span></td>
                                <td class="px-4 py-2 font-semibold <?= (int)$m['qty_change'] < 0 ? 'text-rose-600' : 'text-emerald-600' ?>"><?= (int)$m['qty_change'] > 0 ? '+' : '' ?><?= (int)$m['qty_change'] ?></td>
                                <td class="px-4 py-2 text-xs font-mono text-slate-500"><?= htmlspecialchars($m['reference'] ?? '-') ?></td>
                                <td class="px-4 py-2 text-xs text-slate-500"><?= htmlspecialchars($m['officer_name'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </div>

    <?php if ($inactiveProducts): ?>
    <!-- Produk Nonaktif -->
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
        <details>
            <summary class="cursor-pointer font-bold text-slate-800"><i class="fa-solid fa-box-archive mr-1 text-slate-500"></i> <?= htmlspecialchars(__t('kantin.index.inactive_products', 'Produk Nonaktif')) ?> (<?= count($inactiveProducts) ?>)</summary>
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3">
                <?php foreach ($inactiveProducts as $p): ?>
                    <div class="border border-slate-200 rounded-xl p-3 flex items-center justify-between gap-2">
                        <div>
                            <div class="text-sm font-semibold text-slate-700"><?= htmlspecialchars($p['name']) ?></div>
                            <div class="text-xs text-slate-500"><?= formatRupiah((float)$p['price']) ?> &middot; <?= htmlspecialchars(__t('kantin.common.stock', 'Stok')) ?> <?= (int)$p['stock'] ?></div>
                        </div>
                        <form method="POST">
                            <?= $csrf ?>
                            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                            <button type="submit" name="activate_product" class="px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 text-xs font-semibold"><?= htmlspecialchars(__t('kantin.index.activate', 'Aktifkan')) ?></button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($user_role === 'orang_tua' && !empty($my_children)): ?>
    <!-- Kontrol Limit Belanja Orang Tua -->
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
        <h2 class="font-bold text-slate-800 mb-3"><?= htmlspecialchars(__t('kantin.index.parent_limits_heading', 'Kontrol Limit Belanja Anak')) ?></h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <?php foreach ($my_children as $ch): ?>
            <form method="POST" class="border border-slate-200 rounded-xl p-4 flex flex-col gap-3">
                <?= $csrf ?>
                <input type="hidden" name="limit_student_id" value="<?= (int)$ch['id'] ?>">
                <div class="flex items-center justify-between">
                    <span class="font-bold text-slate-800"><?= htmlspecialchars($ch['name']) ?></span>
                    <span class="text-xs font-semibold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded"><?= htmlspecialchars(__t('kantin.common.balance', 'Saldo')) ?>: <?= formatRupiah((float)$ch['balance']) ?></span>
                </div>
                <div class="text-xs text-slate-500">
                    <?= htmlspecialchars(__t('kantin.index.spent_today', 'Terpakai hari ini:')) ?> <strong><?= formatRupiah($ch['spent']['daily']) ?></strong> &middot;
                    <?= htmlspecialchars(__t('kantin.index.spent_week', 'minggu ini:')) ?> <strong><?= formatRupiah($ch['spent']['weekly']) ?></strong> &middot;
                    <?= htmlspecialchars(__t('kantin.index.spent_month', 'bulan ini:')) ?> <strong><?= formatRupiah($ch['spent']['monthly']) ?></strong>
                </div>
                <div class="grid grid-cols-3 gap-2">
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.period_daily', 'Harian')) ?></label>
                        <input type="number" name="daily_spend_limit" min="0" step="1000" value="<?= $ch['limits']['daily'] !== null ? (int)$ch['limits']['daily'] : '' ?>" placeholder="<?= htmlspecialchars(__t('kantin.index.no_limit_ph', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border-slate-300 text-sm">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.period_weekly', 'Mingguan')) ?></label>
                        <input type="number" name="weekly_spend_limit" min="0" step="1000" value="<?= $ch['limits']['weekly'] !== null ? (int)$ch['limits']['weekly'] : '' ?>" placeholder="<?= htmlspecialchars(__t('kantin.index.no_limit_ph', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border-slate-300 text-sm">
                    </div>
                    <div>
                        <label class="block text-[11px] font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.period_monthly', 'Bulanan')) ?></label>
                        <input type="number" name="monthly_spend_limit" min="0" step="1000" value="<?= $ch['limits']['monthly'] !== null ? (int)$ch['limits']['monthly'] : '' ?>" placeholder="<?= htmlspecialchars(__t('kantin.index.no_limit_ph', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border-slate-300 text-sm">
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-3 text-[11px] text-slate-600">
                    <span class="font-semibold"><?= htmlspecialchars(__t('kantin.index.block_categories', 'Blokir kategori:')) ?></span>
                    <?php $blockedList = kantinParseBlockedCategories($ch['blocked_categories'] ?? ''); ?>
                    <?php foreach (kantinProductCategories() as $cat): ?>
                        <label class="inline-flex items-center gap-1"><input type="checkbox" name="blocked_categories[]" value="<?= $cat ?>" <?= in_array($cat, $blockedList, true) ? 'checked' : '' ?> class="rounded border-slate-300"> <?= ucfirst($cat) ?></label>
                    <?php endforeach; ?>
                    <input type="hidden" name="blocked_categories_present" value="1">
                </div>
                <button type="submit" name="save_limits" class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold"><?= htmlspecialchars(__t('kantin.index.save_limits', 'Simpan Limit')) ?></button>
            </form>
            <?php endforeach; ?>
        </div>
        <p class="text-[11px] text-slate-500 mt-2"><?= htmlspecialchars(__t('kantin.index.limit_hint_prefix', 'Kosongkan kolom untuk tanpa batas; isi')) ?> <strong>0</strong> <?= htmlspecialchars(__t('kantin.index.parent_limit_hint_block', 'untuk memblokir belanja anak.')) ?></p>
    </div>
    <?php endif; ?>

    <?php if ($user_role === 'siswa' && $my_wallet): ?>
    <!-- Dompet Siswa -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
            <h2 class="font-bold text-slate-800 mb-3"><?= htmlspecialchars(__t('kantin.index.wallet_heading', 'Dompet & Sisa Limit Anda')) ?></h2>
            <div class="text-3xl font-black text-emerald-700"><?= formatRupiah($my_wallet['balance']) ?></div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-4 text-sm">
                <?php foreach (['daily' => __t('kantin.index.period_daily', 'Harian'), 'weekly' => __t('kantin.index.period_weekly', 'Mingguan'), 'monthly' => __t('kantin.index.period_monthly', 'Bulanan')] as $key => $label): ?>
                    <div class="rounded-xl border border-slate-200 p-3">
                        <div class="text-[11px] font-semibold uppercase text-slate-500"><?= htmlspecialchars(__t('kantin.index.limit_label', 'Limit')) ?> <?= htmlspecialchars($label) ?></div>
                        <?php if ($my_wallet['limits'][$key] === null): ?>
                            <div class="font-bold text-slate-700 mt-1"><?= htmlspecialchars(__t('kantin.index.no_limit', 'Tanpa batas')) ?></div>
                        <?php else: ?>
                            <div class="font-bold text-slate-800 mt-1"><?= htmlspecialchars(__tf('kantin.index.remaining', ['amount' => formatRupiah($my_wallet['remaining'][$key])], ':amount tersisa')) ?></div>
                            <div class="text-[11px] text-slate-500"><?= htmlspecialchars(__tf('kantin.index.from_amount', ['amount' => formatRupiah($my_wallet['limits'][$key])], 'dari :amount')) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
            <h2 class="font-bold text-slate-800 mb-3"><?= $my_wallet['has_pin'] ? htmlspecialchars(__t('kantin.index.change_pin', 'Ubah PIN Dompet')) : htmlspecialchars(__t('kantin.index.create_pin', 'Buat PIN Dompet')) ?></h2>
            <form method="POST" class="space-y-3">
                <?= $csrf ?>
                <input type="password" name="new_pin" inputmode="numeric" pattern="\d{4,6}" required placeholder="<?= htmlspecialchars(__t('kantin.index.new_pin_ph', 'PIN baru (4-6 digit)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                <input type="password" name="confirm_pin" inputmode="numeric" pattern="\d{4,6}" required placeholder="<?= htmlspecialchars(__t('kantin.index.confirm_pin_ph', 'Ulangi PIN baru'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                <button type="submit" name="save_pin" class="w-full py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold"><?= htmlspecialchars(__t('kantin.index.save_pin', 'Simpan PIN')) ?></button>
                <p class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('kantin.index.pin_hint', 'PIN diminta kasir saat pembayaran cashless. Jangan bagikan PIN Anda.')) ?></p>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Riwayat Transaksi -->
    <div class="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm">
        <h2 class="font-bold text-slate-800 mb-4"><?= htmlspecialchars(__t('kantin.index.history_heading', 'Riwayat Transaksi Kantin & Koperasi')) ?></h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="text-xs uppercase text-slate-500 bg-slate-50">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.code', 'Kode')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.student', 'Siswa')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.index.method', 'Metode')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.total', 'Total')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.status', 'Status')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.time', 'Waktu')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.index.receipt', 'Struk')) ?></th>
                        <?php if ($is_staff): ?><th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.index.action', 'Aksi')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (empty($orders)): ?>
                        <tr><td colspan="<?= $is_staff ? 8 : 7 ?>" class="px-4 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('kantin.index.no_transactions', 'Belum ada transaksi kantin.')) ?></td></tr>
                    <?php else: foreach ($orders as $o): ?>
                        <tr class="<?= ($o['status'] ?? 'paid') === 'void' ? 'bg-rose-50/50' : '' ?>">
                            <td class="px-4 py-3 font-mono text-xs"><?= htmlspecialchars($o['order_code']) ?></td>
                            <td class="px-4 py-3 font-medium text-slate-800"><?= htmlspecialchars($o['student_name']) ?></td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold <?= $o['payment_method'] === 'cashless_savings' ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-100 text-slate-700' ?>">
                                    <?= $o['payment_method'] === 'cashless_savings' ? htmlspecialchars(__t('kantin.common.cashless_savings', 'Cashless Tabungan')) : htmlspecialchars(__t('kantin.common.cash', 'Tunai')) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 font-semibold text-slate-900"><?= formatRupiah((float)$o['total_amount']) ?></td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold <?= ($o['status'] ?? 'paid') === 'void' ? 'bg-rose-100 text-rose-700' : 'bg-emerald-100 text-emerald-700' ?>">
                                    <?= ($o['status'] ?? 'paid') === 'void' ? htmlspecialchars(__t('kantin.index.status_void', 'Dibatalkan')) : htmlspecialchars(__t('kantin.index.status_paid', 'Lunas')) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-slate-500 text-xs"><?= htmlspecialchars($o['created_at']) ?></td>
                            <td class="px-4 py-3">
                                <a href="receipt.php?code=<?= urlencode($o['order_code']) ?>" target="_blank" class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">
                                    <i class="fa-solid fa-receipt"></i> <?= htmlspecialchars(__t('kantin.index.receipt', 'Struk')) ?>
                                </a>
                            </td>
                            <?php if ($is_staff): ?>
                            <td class="px-4 py-3">
                                <?php if (($o['status'] ?? 'paid') !== 'void'): ?>
                                <details>
                                    <summary class="cursor-pointer text-xs font-semibold text-rose-600"><?= htmlspecialchars(__t('kantin.index.cancel', 'Batalkan')) ?></summary>
                                    <form method="POST" class="mt-2 flex flex-col gap-1.5 min-w-[180px]">
                                        <?= $csrf ?>
                                        <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                        <input type="text" name="void_reason" required maxlength="255" placeholder="<?= htmlspecialchars(__t('kantin.index.void_reason_ph', 'Alasan pembatalan'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border-slate-300 text-xs">
                                        <button type="submit" name="void_order" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.index.confirm_void', 'Batalkan transaksi ini? Stok dan saldo akan dikembalikan.')), ENT_QUOTES, 'UTF-8') ?>);" class="px-2 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-semibold"><?= htmlspecialchars(__t('kantin.index.confirm_void_btn', 'Konfirmasi Void')) ?></button>
                                    </form>
                                </details>
                                <?php else: ?>
                                    <span class="text-[11px] text-slate-400" title="<?= htmlspecialchars($o['void_reason'] ?? '') ?>"><?= htmlspecialchars(mb_substr((string)($o['void_reason'] ?? '-'), 0, 20)) ?></span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($is_staff): ?>
<!-- Modal Produk (Tambah / Edit) -->
<div id="modalProduct" class="hidden fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl">
        <div class="flex items-center justify-between mb-4">
            <h3 id="productModalTitle" class="font-bold text-slate-800"><?= htmlspecialchars(__t('kantin.index.product_modal_add', 'Tambah Produk Kantin / Koperasi')) ?></h3>
            <button type="button" onclick="document.getElementById('modalProduct').classList.add('hidden')" class="text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" id="productForm" enctype="multipart/form-data" class="space-y-3">
            <?= $csrf ?>
            <input type="hidden" name="product_id" value="">
            <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('kantin.index.ph_product_name', 'Nama Produk'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
            <div class="grid grid-cols-2 gap-3">
                <select name="category" class="w-full rounded-xl border-slate-300 text-sm">
                    <option value="makanan"><?= htmlspecialchars(__t('kantin.common.category_makanan', 'Makanan')) ?></option>
                    <option value="minuman"><?= htmlspecialchars(__t('kantin.common.category_minuman', 'Minuman')) ?></option>
                    <option value="atk"><?= htmlspecialchars(__t('kantin.common.category_atk', 'ATK / Alat Tulis')) ?></option>
                    <option value="seragam"><?= htmlspecialchars(__t('kantin.common.category_seragam', 'Seragam')) ?></option>
                    <option value="lainnya"><?= htmlspecialchars(__t('kantin.common.category_lainnya', 'Lainnya')) ?></option>
                </select>
                <input type="text" name="sku" placeholder="SKU / Barcode" class="w-full rounded-xl border-slate-300 text-sm">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <input type="number" name="price" required min="100" step="100" placeholder="<?= htmlspecialchars(__t('kantin.index.ph_sell_price', 'Harga Jual (Rp)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                <input type="number" name="cost_price" min="0" step="100" placeholder="<?= htmlspecialchars(__t('kantin.index.ph_cost_price', 'Harga Modal (Rp)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <input type="number" name="stock" required min="0" placeholder="<?= htmlspecialchars(__t('kantin.common.stock', 'Stok'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
                <input type="number" name="min_stock" min="0" value="5" placeholder="<?= htmlspecialchars(__t('kantin.index.ph_min_stock', 'Stok Minimum'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
            </div>
            <input type="text" name="supplier" placeholder="<?= htmlspecialchars(__t('kantin.index.ph_supplier', 'Pemasok / Supplier (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border-slate-300 text-sm">
            <div>
                <label class="block text-xs font-semibold text-slate-600 mb-1"><?= htmlspecialchars(__t('kantin.index.photo_label', 'Foto Produk (JPG/PNG/WEBP, maks 2 MB)')) ?></label>
                <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs text-slate-700">
                <p id="currentPhotoInfo" class="mt-1 text-[11px] text-slate-500"></p>
                <label class="mt-1 inline-flex items-center gap-1.5 text-[11px] text-rose-600"><input type="checkbox" name="remove_photo" value="1" class="rounded border-slate-300"> <?= htmlspecialchars(__t('kantin.index.remove_photo', 'Hapus foto saat ini')) ?></label>
            </div>
            <button type="submit" name="save_product" class="w-full py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-sm"><?= htmlspecialchars(__t('kantin.index.save_product', 'Simpan Produk')) ?></button>
        </form>
    </div>
</div>

<!-- Modal Scan QR Kamera -->
<div id="modalQrScanner" class="hidden fixed inset-0 z-50 bg-slate-900/60 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-5 shadow-xl">
        <div class="flex items-center justify-between mb-3">
            <h3 class="font-bold text-slate-800"><?= htmlspecialchars(__t('kantin.index.qr_modal_title', 'Scan QR Kartu Pelajar')) ?></h3>
            <button type="button" onclick="closeQrScanner()" class="text-slate-400 hover:text-slate-600 text-xl">&times;</button>
        </div>
        <div id="kantinQrReader" class="w-full rounded-xl overflow-hidden bg-slate-100"></div>
        <p id="qrStatusText" class="text-xs text-slate-500 mt-2 text-center"><?= htmlspecialchars(__t('kantin.index.qr_hint', 'Arahkan kamera ke QR Code pada kartu pelajar.')) ?></p>
    </div>
</div>

<script src="https://unpkg.com/html5-qrcode"></script>
<script>
const cart = [];
const productCatalog = <?= json_encode(array_map(static function (array $p): array {
    return ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'price' => (float)$p['price'], 'stock' => (int)$p['stock'], 'sku' => (string)($p['sku'] ?? '')];
}, $products), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let qrScannerInstance = null;

function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function addToCart(id, name, price, maxStock) {
    const existing = cart.find(i => i.id === id);
    if (existing) {
        if (existing.qty < maxStock) existing.qty++;
    } else {
        cart.push({ id, name, price, qty: 1, maxStock });
    }
    renderCart();
}
function changeQty(id, delta) {
    const item = cart.find(i => i.id === id);
    if (!item) return;
    item.qty += delta;
    if (item.qty <= 0) {
        cart.splice(cart.indexOf(item), 1);
    } else if (item.qty > item.maxStock) {
        item.qty = item.maxStock;
    }
    renderCart();
}
function removeFromCart(id) {
    const idx = cart.findIndex(i => i.id === id);
    if (idx > -1) cart.splice(idx, 1);
    renderCart();
}
function renderCart() {
    const el = document.getElementById('cartList');
    const totalEl = document.getElementById('cartTotal');
    if (cart.length === 0) {
        el.innerHTML = '<p class="text-xs italic">' + <?= json_encode(__t('kantin.index.cart_empty', 'Belum ada item.')) ?> + '</p>';
        totalEl.textContent = 'Rp 0';
        return;
    }
    let total = 0;
    el.innerHTML = cart.map(i => {
        const sub = i.price * i.qty;
        total += sub;
        return `<div class="flex items-center justify-between bg-slate-50 px-2.5 py-1.5 rounded-lg">
            <div><div class="font-medium text-slate-800 text-xs">${escapeHtml(i.name)}</div><div class="text-[11px] text-slate-500">${i.qty} x Rp ${i.price.toLocaleString('id-ID')}</div></div>
            <div class="flex items-center gap-1">
                <button type="button" onclick="changeQty(${i.id}, -1)" class="text-slate-600 text-xs font-bold px-1">&minus;</button>
                <button type="button" onclick="changeQty(${i.id}, 1)" class="text-slate-600 text-xs font-bold px-1">+</button>
                <button type="button" onclick="removeFromCart(${i.id})" class="text-rose-500 text-xs font-bold px-1">&times;</button>
            </div>
        </div>`;
    }).join('');
    totalEl.textContent = 'Rp ' + total.toLocaleString('id-ID');
}
function submitPos() {
    if (cart.length === 0) { alert(<?= json_encode(__t('kantin.index.js_cart_empty', 'Keranjang masih kosong.')) ?>); return false; }
    const total = cart.reduce((sum, i) => sum + i.price * i.qty, 0);
    if (!confirm(<?= json_encode(__t('kantin.index.js_confirm_pay', 'Proses pembayaran sebesar Rp :total?')) ?>.replace(':total', total.toLocaleString('id-ID')))) return false;
    document.getElementById('cart_json').value = JSON.stringify(cart);
    const btn = document.getElementById('posSubmitBtn');
    if (btn) { btn.disabled = true; btn.classList.add('opacity-60'); btn.textContent = <?= json_encode(__t('kantin.index.js_processing', 'Memproses...')) ?>; }
    return true;
}

function updatePinVisibility() {
    const sel = document.getElementById('student_id');
    const opt = sel && sel.options[sel.selectedIndex];
    const method = document.getElementById('payment_method').value;
    const needsPin = !!(opt && opt.dataset.hasPin === '1') && method === 'cashless_savings';
    document.getElementById('pinWrap').classList.toggle('hidden', !needsPin);
    document.getElementById('pos_student_pin').required = needsPin;
}

function syncLimitForm(sel) {
    const opt = sel.options[sel.selectedIndex];
    if (!opt) return;
    document.getElementById('staffDailyLimit').value = opt.dataset.daily || '';
    document.getElementById('staffWeeklyLimit').value = opt.dataset.weekly || '';
    document.getElementById('staffMonthlyLimit').value = opt.dataset.monthly || '';
    const blocked = (opt.dataset.blocked || '').split(',').filter(Boolean);
    document.querySelectorAll('#staffLimitForm input[name="blocked_categories[]"]').forEach(cb => {
        cb.checked = blocked.includes(cb.value);
    });
}

function selectStudentByCode(val) {
    const sel = document.getElementById('student_id');
    for (const opt of sel.options) {
        if (!opt.value) continue;
        const nisn = opt.dataset.nisn || '';
        const rfid = opt.dataset.rfid || '';
        if ((nisn && nisn === val) || (rfid && rfid === val) || ('ID-' + opt.value) === val || opt.value === val) {
            sel.value = opt.value;
            updatePinVisibility();
            return true;
        }
    }
    return false;
}
function scanStudentCode() {
    const input = document.getElementById('studentScanInput');
    const val = input.value.trim();
    if (!val) return;
    input.value = '';
    if (!selectStudentByCode(val)) {
        alert(<?= json_encode(__t('kantin.index.js_card_unknown', 'Kartu siswa tidak dikenali: :code')) ?>.replace(':code', val));
    }
}
function scanProductCode() {
    const input = document.getElementById('productScanInput');
    const code = input.value.trim();
    if (!code) return;
    input.value = '';
    const match = productCatalog.find(p => (p.sku && p.sku === code) || String(p.id) === code);
    if (!match) {
        alert(<?= json_encode(__t('kantin.index.js_product_not_found', 'Produk dengan kode ":code" tidak ditemukan.')) ?>.replace(':code', code));
        return;
    }
    if (match.stock <= 0) {
        alert(<?= json_encode(__t('kantin.index.js_out_of_stock', 'Stok produk habis.')) ?>);
        return;
    }
    addToCart(match.id, match.name, match.price, match.stock);
}

function openProductModal(btn) {
    const modal = document.getElementById('modalProduct');
    const form = document.getElementById('productForm');
    form.reset();
    form.product_id.value = btn ? btn.dataset.id : '';
    document.getElementById('currentPhotoInfo').textContent = btn && btn.dataset.photo ? <?= json_encode(__t('kantin.index.js_current_photo', 'Foto saat ini: :file')) ?>.replace(':file', btn.dataset.photo.split('/').pop()) : '';
    document.getElementById('productModalTitle').textContent = btn ? <?= json_encode(__t('kantin.index.product_modal_edit', 'Edit Produk Kantin / Koperasi')) ?> : <?= json_encode(__t('kantin.index.product_modal_add', 'Tambah Produk Kantin / Koperasi')) ?>;
    if (btn) {
        form.name.value = btn.dataset.name;
        form.category.value = btn.dataset.category;
        form.sku.value = btn.dataset.sku;
        form.price.value = btn.dataset.price;
        form.cost_price.value = btn.dataset.cost;
        form.stock.value = btn.dataset.stock;
        form.min_stock.value = btn.dataset.min_stock;
        form.supplier.value = btn.dataset.supplier;
    }
    modal.classList.remove('hidden');
}

function openQrScanner() {
    document.getElementById('modalQrScanner').classList.remove('hidden');
    if (typeof Html5Qrcode === 'undefined') {
        document.getElementById('qrStatusText').textContent = <?= json_encode(__t('kantin.index.js_qr_library_failed', 'Library QR scanner gagal dimuat.')) ?>;
        return;
    }
    qrScannerInstance = new Html5Qrcode('kantinQrReader');
    qrScannerInstance.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 220, height: 220 } },
        (decodedText) => {
            const val = decodedText.trim();
            if (selectStudentByCode(val)) {
                closeQrScanner();
            } else {
                document.getElementById('qrStatusText').textContent = <?= json_encode(__t('kantin.index.js_qr_student_not_found', 'Siswa dengan QR ":code" tidak ditemukan.')) ?>.replace(':code', val);
            }
        },
        () => {}
    ).catch(err => {
        document.getElementById('qrStatusText').textContent = <?= json_encode(__t('kantin.index.js_camera_unavailable', 'Kamera tidak tersedia: :error')) ?>.replace(':error', err);
    });
}
function closeQrScanner() {
    document.getElementById('modalQrScanner').classList.add('hidden');
    if (qrScannerInstance) {
        qrScannerInstance.stop().catch(() => {});
        qrScannerInstance = null;
    }
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
