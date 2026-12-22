<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/payment_helper.php";
require_once __DIR__ . "/../../config/mail_helper.php";

requireLogin();

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$can_manage = in_array($user_role, ['staf', 'administrator'], true);
$midtransConfigured = isMidtransConfigured($pdo);

$message = "";
$message_type = "";

// Buat folder upload bukti jika belum ada
$upload_dir = __DIR__ . "/../../uploads/payments";
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// -------------------------------------------------------------
// 1. RESOLUSI SISWA TERKAIT (UNTUK SISWA & ORANG TUA)
// -------------------------------------------------------------
$target_student_id = null;
$parent_children = [];
$child_info = null;

if ($user_role === 'siswa') {
    $target_student_id = $user_id;
} elseif ($user_role === 'orang_tua') {
    $stmt_child = $pdo->prepare("
        SELECT u.id, u.name, u.nisn, c.name as class_name 
        FROM parent_students ps
        JOIN users u ON ps.student_id = u.id
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE ps.parent_id = ?
        ORDER BY u.name ASC
    ");
    $stmt_child->execute([$user_id]);
    $parent_children = $stmt_child->fetchAll();
    $p_kids_ids = array_map('intval', array_column($parent_children, 'id'));

    $req_kid = isset($_GET['student_id']) && is_numeric($_GET['student_id']) ? (int)$_GET['student_id'] : (isset($_GET['child_id']) ? (int)$_GET['child_id'] : 0);
    if ($req_kid > 0 && in_array($req_kid, $p_kids_ids, true)) {
        $target_student_id = $req_kid;
    } else {
        $target_student_id = !empty($p_kids_ids) ? (int)$p_kids_ids[0] : 0;
    }

    foreach ($parent_children as $pk) {
        if ((int)$pk['id'] === $target_student_id) {
            $child_info = $pk;
            break;
        }
    }
}

// -------------------------------------------------------------
// 2. BUAT TAGIHAN BARU (Staf & Admin)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_bill' && $can_manage) {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.payments.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $title = trim($_POST['title'] ?? '');
        $amount = (float)($_POST['amount'] ?? 0);
        $due_date = $_POST['due_date'] ?? date('Y-m-d', strtotime('+14 days'));
        $month_period = trim($_POST['month_period'] ?? date('F Y'));
        $target_mode = $_POST['target_mode'] ?? 'single'; // 'single' atau 'class'
        $single_student_id = (int)($_POST['student_id'] ?? 0);
        $class_id = (int)($_POST['class_id'] ?? 0);

        if (empty($title) || $amount <= 0) {
            $message = __t('keuangan.payments.err_bill_fields', 'Judul tagihan dan nominal biaya wajib valid.');
            $message_type = "error";
        } else {
            $students_to_bill = [];
            if ($target_mode === 'class' && $class_id > 0) {
                $stmt_cls = $pdo->prepare("SELECT id FROM users WHERE role = 'siswa' AND class_id = ?");
                $stmt_cls->execute([$class_id]);
                $students_to_bill = $stmt_cls->fetchAll(PDO::FETCH_COLUMN);
            } elseif ($single_student_id > 0) {
                $students_to_bill = [$single_student_id];
            }

            if (empty($students_to_bill)) {
                $message = __t('keuangan.payments.err_no_students', 'Tidak ada siswa yang dipilih untuk dibuatkan tagihan.');
                $message_type = "error";
            } else {
                $stmt_ins_bill = $pdo->prepare("
                    INSERT INTO student_bills (student_id, title, amount, due_date, month_period, status)
                    VALUES (?, ?, ?, ?, ?, 'belum_lunas')
                ");
                foreach ($students_to_bill as $sid) {
                    $stmt_ins_bill->execute([$sid, $title, $amount, $due_date, $month_period]);
                }
                logActivity($pdo, 'CREATE_BILLS', "Membuat tagihan $title senilai Rp $amount untuk " . count($students_to_bill) . " siswa");
                $message = __tf('keuangan.payments.bill_created', ['count' => count($students_to_bill)], 'Tagihan berhasil diterbitkan untuk :count siswa.');
                $message_type = "success";
            }
        }
    }
}

// -------------------------------------------------------------
// 3. KONFIRMASI PEMBAYARAN / UPLOAD BUKTI (Siswa & Orang Tua)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_payment') {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.payments.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $bill_id = (int)($_POST['bill_id'] ?? 0);
        $payment_method = $_POST['payment_method'] ?? 'transfer_bank';
        if (!in_array($payment_method, ['transfer_bank', 'qris', 'tunai'], true)) {
            $payment_method = 'transfer_bank';
        }
        $notes = trim($_POST['notes'] ?? '');
        $proof_url = null;

        // Gunakan transaction + FOR UPDATE untuk cegah race condition duplikasi pembayaran
        $pdo->beginTransaction();
        try {
            // Ambil info tagihan dengan row lock
            $stmt_b = $pdo->prepare("SELECT * FROM student_bills WHERE id = ? FOR UPDATE");
            $stmt_b->execute([$bill_id]);
            $bill = $stmt_b->fetch();

            if (!$bill) {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_bill_not_found', 'Tagihan tidak ditemukan.');
                $message_type = "error";
            // -1 fix: Cek kepemilikan tagihan — siswa hanya tagihan sendiri, orang tua untuk anak-anaknya yang terdaftar
            } elseif (!$can_manage && ($user_role === 'orang_tua' ? !in_array((int)$bill['student_id'], $p_kids_ids, true) : (int)$bill['student_id'] !== $target_student_id)) {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_no_access', 'Anda tidak memiliki akses ke tagihan ini.');
                $message_type = "error";
            // -6 fix: Cegah pembayaran ganda jika status sudah bukan belum_lunas
            } elseif ($bill['status'] !== 'belum_lunas') {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_bill_processing', 'Tagihan ini sudah dalam proses pembayaran atau sudah lunas.');
                $message_type = "error";
            } else {
                // -7 & -8 fix: Validasi ukuran file (maks 5MB) dan MIME type pada upload bukti pembayaran
                $upload_error = false;
                if (isset($_FILES['proof_file']) && $_FILES['proof_file']['error'] === UPLOAD_ERR_OK) {
                    $uploadRes = saveSecureUpload(
                        $_FILES['proof_file'],
                        'payments',
                        ['jpg', 'jpeg', 'png', 'pdf'],
                        [],
                        5 * 1024 * 1024,
                        'pay'
                    );
                    if ($uploadRes['success']) {
                        $proof_url = $uploadRes['path'];
                    } else {
                        $pdo->rollBack();
                        $message = $uploadRes['error'];
                        $message_type = "error";
                        $upload_error = true;
                    }
                }

                if (!$upload_error) {
                    // Simpan transaksi pembayaran
                    $stmt_ins_pay = $pdo->prepare("
                        INSERT INTO bill_payments (bill_id, student_id, amount_paid, payment_method, payment_date, proof_url, status, notes)
                        VALUES (?, ?, ?, ?, CURRENT_DATE(), ?, 'menunggu', ?)
                    ");
                    $stmt_ins_pay->execute([$bill_id, $bill['student_id'], $bill['amount'], $payment_method, $proof_url, $notes]);

                    // Update status tagihan jadi menunggu_verifikasi
                    $pdo->prepare("UPDATE student_bills SET status = 'menunggu_verifikasi' WHERE id = ?")->execute([$bill_id]);

                    $pdo->commit();

                    logActivity($pdo, 'SUBMIT_PAYMENT', "Mengajukan pembayaran tagihan ID $bill_id metode $payment_method senilai " . $bill['amount']);
                    if ($payment_method === 'tunai') {
                        $message = __t('keuangan.payments.cash_submitted', 'Konfirmasi pembayaran tunai berhasil dikirim. Silakan serahkan setoran di loket Tata Usaha sekolah (jam kerja 07.30 - 15.00 WIB) untuk verifikasi langsung.');
                    } else {
                        $message = __t('keuangan.payments.payment_submitted', 'Konfirmasi pembayaran berhasil dikirim. Staf Tata Usaha akan segera memverifikasi mutasi rekening Anda.');
                    }
                    $message_type = "success";
                }
            }
        } catch (Exception $e_pay) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = __t('keuangan.payments.err_payment_failed', 'Gagal memproses pembayaran. Silakan coba lagi.');
            $message_type = "error";
        }
    }
}

// -------------------------------------------------------------
// 3b. CHECKOUT ONLINE MIDTRANS (Siswa, Orang Tua, Staf)
// Membuat transaksi Snap untuk sisa tagihan, lalu mengalihkan ke halaman bayar Midtrans.
// Pelunasan dicatat webhook (api/payment_webhook.php) setelah signature terverifikasi.
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'midtrans_checkout') {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.payments.err_csrf_reload', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = "error";
    } else {
        $bill_id = (int)($_POST['bill_id'] ?? 0);
        $stmt_bill = $pdo->prepare("
            SELECT b.*, u.name AS student_name, u.email AS student_email, u.phone AS student_phone
            FROM student_bills b
            JOIN users u ON b.student_id = u.id
            WHERE b.id = ?
        ");
        $stmt_bill->execute([$bill_id]);
        $bill = $stmt_bill->fetch(PDO::FETCH_ASSOC);

        $allowed = false;
        if ($bill) {
            if ($can_manage) {
                $allowed = true;
            } elseif ($user_role === 'siswa' && (int)$bill['student_id'] === $user_id) {
                $allowed = true;
            } elseif ($user_role === 'orang_tua') {
                $stmt_child = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ? LIMIT 1");
                $stmt_child->execute([$user_id, (int)$bill['student_id']]);
                $allowed = (bool)$stmt_child->fetchColumn();
            }
        }

        if (!$bill || !$allowed) {
            $message = __t('keuangan.payments.err_bill_not_allowed', 'Tagihan tidak ditemukan atau Anda tidak berhak membayarnya.');
            $message_type = "error";
        } elseif (!in_array($bill['status'], ['belum_lunas', 'unpaid'], true)) {
            $message = __t('keuangan.payments.err_bill_paid_verifying', 'Tagihan ini sudah lunas atau sedang dalam proses verifikasi.');
            $message_type = "error";
        } else {
            $stmt_paid = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM bill_payments WHERE bill_id = ? AND status = 'diterima'");
            $stmt_paid->execute([$bill_id]);
            $remaining = (int)round((float)$bill['amount'] - (float)$stmt_paid->fetchColumn());

            if ($remaining <= 0) {
                $message = __t('keuangan.payments.err_fully_paid', 'Tagihan ini sudah terbayar penuh.');
                $message_type = "error";
            } else {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = function_exists('getSafeHttpHost') ? getSafeHttpHost() : ($_SERVER['HTTP_HOST'] ?? 'localhost');
                $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/dashboard/keuangan/payments.php')), '/');
                $finishUrl = $scheme . '://' . $host . $scriptDir . '/payments.php';
                $result = createMidtransTransaction($pdo, $bill, [
                    'name' => $bill['student_name'],
                    'email' => $bill['student_email'] ?? '',
                    'phone' => $bill['student_phone'] ?? '',
                ], $remaining, $finishUrl);

                if (!empty($result['success'])) {
                    $redirectUrl = (string)($result['redirect_url'] ?? '');
                    $redirectHost = strtolower((string)parse_url($redirectUrl, PHP_URL_HOST));
                    if ($redirectUrl !== '' && str_ends_with($redirectHost, 'midtrans.com') && str_starts_with(strtolower($redirectUrl), 'https://')) {
                        logActivity($pdo, 'MIDTRANS_CHECKOUT', "Checkout Midtrans tagihan ID $bill_id order {$result['order_id']} senilai $remaining");
                        header('Location: ' . $redirectUrl);
                        exit;
                    }
                    $message = __t('keuangan.payments.err_gateway_url', 'Transaksi gateway dibuat tanpa URL pembayaran yang valid. Hubungi administrator.');
                    $message_type = "error";
                } else {
                    $message = $result['message'] ?? __t('keuangan.payments.err_online_failed', 'Pembayaran online gagal dibuat.');
                    $message_type = "error";
                }
            }
        }
    }
}

// -------------------------------------------------------------
// 4. VERIFIKASI PEMBAYARAN (Staf & Admin)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'verify_payment' && $can_manage) {
    if (validateCsrfToken()) {
        $payment_id = (int)($_POST['payment_id'] ?? 0);
        $decision = $_POST['decision'] ?? 'terima'; // 'terima' atau 'tolak'
        $admin_notes = trim($_POST['admin_notes'] ?? '');

        // Transaksi + FOR UPDATE + update bersyarat status awal agar dua verifikasi
        // bersamaan terserialisasi dan tidak mengirim notifikasi dari snapshot basi.
        $pdo->beginTransaction();
        $payment = false;
        $paymentUpdated = false;
        $paymentStatusChanged = false;
        $new_status = ($decision === 'terima') ? 'diterima' : 'ditolak';
        try {
            $stmt_p = $pdo->prepare("SELECT * FROM bill_payments WHERE id = ? FOR UPDATE");
            $stmt_p->execute([$payment_id]);
            $payment = $stmt_p->fetch();

            if ($payment) {
                $paymentStatusChanged = $payment['status'] !== $new_status;
                $stmt_up_p = $pdo->prepare("
                    UPDATE bill_payments
                    SET status = ?, verified_by = ?, verified_at = NOW(), notes = CONCAT(IFNULL(notes,''), ' | ', ?)
                    WHERE id = ? AND status = ?
                ");
                $stmt_up_p->execute([$new_status, $user_id, $admin_notes ?: ($decision === 'terima' ? 'Terverifikasi' : 'Ditolak'), $payment_id, $payment['status']]);
                $paymentUpdated = $stmt_up_p->rowCount() === 1;

                if ($paymentUpdated) {
                    // Update status tagihan induk
                    $bill_status = ($decision === 'terima') ? 'lunas' : 'belum_lunas';
                    $pdo->prepare("UPDATE student_bills SET status = ? WHERE id = ?")->execute([$bill_status, $payment['bill_id']]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e_verify) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Payment verification failed: ' . $e_verify->getMessage());
            $payment = false;
            $paymentUpdated = false;
            $paymentStatusChanged = false;
            $message = __t('keuangan.payments.err_verify_failed', 'Verifikasi pembayaran gagal diproses. Silakan coba kembali.');
            $message_type = 'error';
        }

        if ($payment && $paymentUpdated) {
            logActivity($pdo, 'VERIFY_PAYMENT', "Verifikasi pembayaran ID $payment_id ($new_status)");
            if ($paymentStatusChanged) {
                $pushTitle = $decision === 'terima' ? __t('keuangan.payments.push_verified_title', 'Pembayaran terverifikasi') : __t('keuangan.payments.push_rejected_title', 'Pembayaran ditolak');
                $pushBody = $decision === 'terima'
                    ? __t('keuangan.payments.push_verified_body', 'Pembayaran tagihan Anda telah diterima.')
                    : __t('keuangan.payments.push_rejected_body', 'Pembayaran tagihan Anda ditolak. Silakan periksa catatan verifikasi.');
                queueStudentFamilyPushNotification(
                    $pdo,
                    (int)$payment['student_id'],
                    $pushTitle,
                    $pushBody,
                    'keuangan/payments.php'
                );
            }

            if ($decision === 'terima') {
                broadcastExternalEvent($pdo, 'payment.verified', [
                    'bill_id' => $payment['bill_id'],
                    'payment_id' => $payment_id,
                    'amount' => (float)$payment['amount_paid'],
                ]);
                sendBillPaymentEmail($pdo, (int)$payment['bill_id'], (float)$payment['amount_paid'], 'verifikasi pembayaran');
            }

            // Notifikasi WhatsApp ke Orang Tua jika Pembayaran Diterima
            if ($decision === 'terima') {
                try {
                    $stmt_parent = $pdo->prepare("
                        SELECT u_p.name as parent_name, u_p.phone as parent_phone, u_s.name as student_name, b.title as bill_title
                        FROM student_bills b
                        JOIN users u_s ON b.student_id = u_s.id
                        LEFT JOIN parent_students ps ON u_s.id = ps.student_id
                        LEFT JOIN users u_p ON ps.parent_id = u_p.id
                        WHERE b.id = ? LIMIT 1
                    ");
                    $stmt_parent->execute([$payment['bill_id']]);
                    $p_pay = $stmt_parent->fetch();
                    if ($p_pay && !empty($p_pay['parent_phone'])) {
                        $formatted_amount = "Rp " . number_format((float)$payment['amount_paid'], 0, ',', '.');
                        $wa_pay_msg = "Halo Bpk/Ibu *{$p_pay['parent_name']}*,\n\n"
                                    . "Pembayaran tagihan *{$p_pay['bill_title']}* untuk ananda *{$p_pay['student_name']}* sebesar *{$formatted_amount}* telah berhasil *DIVERIFIKASI & LUNAS* oleh Bagian Keuangan.\n\n"
                                    . "Kuitansi digital resmi ber-QR Code validasi keaslian dapat diunduh pada portal sekolah. Terima kasih.";
                        sendWhatsAppNotification($pdo, $p_pay['parent_phone'], $p_pay['parent_name'], $wa_pay_msg, 'keuangan');
                    }
                } catch (Exception $e_wa_p) {}
            }

            $message = __tf('keuangan.payments.status_updated', ['status' => strtoupper($new_status)], 'Status pembayaran berhasil diperbarui menjadi: :status');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 5. PEMBAYARAN TUNAI LOKET (Staf & Admin)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'quick_cash_pay' && $can_manage) {
    if (validateCsrfToken()) {
        $bill_id = (int)($_POST['bill_id'] ?? 0);

        // -6 fix: Gunakan transaction + FOR UPDATE untuk cegah race condition
        $pdo->beginTransaction();
        try {
            $stmt_b = $pdo->prepare("SELECT * FROM student_bills WHERE id = ? FOR UPDATE");
            $stmt_b->execute([$bill_id]);
            $bill = $stmt_b->fetch();

            if (!$bill) {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_bill_not_found', 'Tagihan tidak ditemukan.');
                $message_type = "error";
            } elseif ($bill['status'] === 'lunas') {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_already_paid', 'Tagihan ini sudah berstatus LUNAS.');
                $message_type = "error";
            } else {
                // Catat hanya sisa tagihan: termin cicilan yang sudah dibayar tidak boleh
                // tercatat dua kali (kuitansi menjumlahkan semua pembayaran 'diterima').
                $stmtPaid = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM bill_payments WHERE bill_id = ? AND status = 'diterima'");
                $stmtPaid->execute([$bill_id]);
                $remainingAmount = round((float)$bill['amount'] - (float)$stmtPaid->fetchColumn(), 2);
                if ($remainingAmount <= 0) {
                    $pdo->rollBack();
                    $message = __t('keuangan.payments.err_already_paid', 'Tagihan ini sudah berstatus LUNAS.');
                    $message_type = "error";
                    $bill = null;
                } else {
                $stmt_ins = $pdo->prepare("
                    INSERT INTO bill_payments (bill_id, student_id, amount_paid, payment_method, payment_date, status, notes, verified_by, verified_at)
                    VALUES (?, ?, ?, 'tunai', CURRENT_DATE(), 'diterima', 'Pembayaran tunai langsung di loket TU', ?, NOW())
                ");
                $stmt_ins->execute([$bill_id, $bill['student_id'], $remainingAmount, $user_id]);

                $pdo->prepare("UPDATE student_bills SET status = 'lunas' WHERE id = ?")->execute([$bill_id]);

                $pdo->commit();

                logActivity($pdo, 'CASH_PAYMENT', "Pembayaran tunai tagihan ID $bill_id senilai " . $bill['amount']);
                queueStudentFamilyPushNotification(
                    $pdo,
                    (int)$bill['student_id'],
                    __t('keuangan.payments.push_paid_title', 'Pembayaran diterima'),
                    __tf('keuangan.payments.push_paid_body', ['title' => $bill['title']], 'Pembayaran tagihan ":title" telah dicatat dan berstatus lunas.'),
                    'keuangan/payments.php'
                );

                broadcastExternalEvent($pdo, 'payment.verified', [
                    'bill_id' => $bill_id,
                    'method' => 'tunai',
                    'amount' => (float)$bill['amount'],
                ]);
                sendBillPaymentEmail($pdo, $bill_id, (float)$remainingAmount, 'loket TU');

                // Notifikasi WhatsApp ke Orang Tua untuk Pembayaran Tunai Loket
                try {
                    $stmt_parent = $pdo->prepare("
                        SELECT u_p.name as parent_name, u_p.phone as parent_phone, u_s.name as student_name, b.title as bill_title
                        FROM student_bills b
                        JOIN users u_s ON b.student_id = u_s.id
                        LEFT JOIN parent_students ps ON u_s.id = ps.student_id
                        LEFT JOIN users u_p ON ps.parent_id = u_p.id
                        WHERE b.id = ? LIMIT 1
                    ");
                    $stmt_parent->execute([$bill_id]);
                    $p_pay = $stmt_parent->fetch();
                    if ($p_pay && !empty($p_pay['parent_phone'])) {
                        $formatted_amount = "Rp " . number_format((float)$bill['amount'], 0, ',', '.');
                        $wa_pay_msg = "Halo Bpk/Ibu *{$p_pay['parent_name']}*,\n\n"
                                    . "Setoran tunai tagihan *{$p_pay['bill_title']}* untuk ananda *{$p_pay['student_name']}* sebesar *{$formatted_amount}* di loket TU telah berhasil dicatat dan status telah *LUNAS*.\n\n"
                                    . "Kuitansi digital sah dapat dicetak melalui portal sekolah. Terima kasih.";
                        sendWhatsAppNotification($pdo, $p_pay['parent_phone'], $p_pay['parent_name'], $wa_pay_msg, 'keuangan');
                    }
                } catch (Exception $e_wa_c) {}

                $message = __t('keuangan.payments.cash_success', 'Pembayaran tunai tagihan berhasil dicatat dan status telah LUNAS.');
                $message_type = "success";
                }
            }
        } catch (Exception $e_cash) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = __t('keuangan.payments.err_cash_failed', 'Gagal memproses pembayaran tunai. Silakan coba lagi.');
            $message_type = "error";
        }
    }
}

// -------------------------------------------------------------
// 6. CATAT PEMBAYARAN GATEWAY OLEH STAF (QRIS & Virtual Account)
// Mencatat pembayaran yang sudah diterima melalui kanal gateway eksternal;
// pembayaran online langsung oleh orang tua memakai Midtrans (midtrans_checkout).
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'instant_gateway_pay') {
    // -2 fix: Gateway payment settlement hanya boleh dilakukan oleh Staf & Admin
    if (!$can_manage) {
        $message = __t('keuangan.payments.err_gateway_forbidden', 'Anda tidak memiliki wewenang untuk mencatat pembayaran gateway.');
        $message_type = "error";
    } elseif (!validateCsrfToken()) {
        $message = __t('keuangan.payments.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } elseif (mb_strlen(trim((string)($_POST['gateway_ref'] ?? ''))) < 4) {
        $message = __t('keuangan.payments.err_gateway_ref', 'Referensi transaksi gateway wajib diisi (minimal 4 karakter) agar pencatatan dapat ditelusur ke mutasi.');
        $message_type = "error";
    } else {
        $bill_id = (int)($_POST['bill_id'] ?? 0);
        $channel = trim($_POST['payment_channel'] ?? 'QRIS');
        $trx_id  = mb_substr(preg_replace('/[^A-Za-z0-9\-_\/:]/', '', trim((string)$_POST['gateway_ref'])) ?? '', 0, 100);
        $va_num  = trim($_POST['va_number'] ?? '');

        // -6 fix: Gunakan transaction + FOR UPDATE untuk cegah race condition
        $pdo->beginTransaction();
        try {
            $stmt_b = $pdo->prepare("
                SELECT sb.*, u.name as student_name, u.phone as student_phone, u.id as student_user_id 
                FROM student_bills sb 
                JOIN users u ON sb.student_id = u.id 
                WHERE sb.id = ? FOR UPDATE
            ");
            $stmt_b->execute([$bill_id]);
            $bill = $stmt_b->fetch();

            if (!$bill) {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_bill_not_found', 'Tagihan tidak ditemukan.');
                $message_type = "error";
            } elseif ($bill['status'] === 'lunas') {
                $pdo->rollBack();
                $message = __t('keuangan.payments.err_already_paid', 'Tagihan ini sudah berstatus LUNAS.');
                $message_type = "error";
            } else {
                $stmt_upd = $pdo->prepare("
                    UPDATE student_bills 
                    SET status = 'lunas',
                        payment_channel = ?,
                        gateway_trx_id = ?,
                        va_number = ?,
                        paid_at = CURRENT_TIMESTAMP,
                        notes = CONCAT(COALESCE(notes, ''), ' | Lunas via ', ?, ' (Trx: ', ?, ')')
                    WHERE id = ?
                ");
                $stmt_upd->execute([$channel, $trx_id, $va_num ?: null, $channel, $trx_id, $bill_id]);

                // Catat di bill_payments agar kuitansi cetak otomatis tersedia.
                // Hanya sisa tagihan yang dicatat agar termin cicilan yang sudah dibayar
                // tidak tercatat dua kali pada kuitansi (SUM pembayaran 'diterima').
                $stmtPaidGw = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM bill_payments WHERE bill_id = ? AND status = 'diterima'");
                $stmtPaidGw->execute([$bill_id]);
                $gatewayAmount = round((float)$bill['amount'] - (float)$stmtPaidGw->fetchColumn(), 2);
                if ($gatewayAmount > 0) {
                    $stmt_ins_p = $pdo->prepare("
                        INSERT INTO bill_payments (bill_id, student_id, amount_paid, payment_method, payment_date, status, verified_by, verified_at, notes)
                        VALUES (?, ?, ?, 'online_gateway', CURRENT_DATE(), 'diterima', ?, NOW(), ?)
                    ");
                    $stmt_ins_p->execute([$bill_id, $bill['student_id'], $gatewayAmount, $user_id, "Settlement Otomatis Gateway $channel (ID: $trx_id)"]);
                }

                $pdo->commit();

                queueStudentFamilyPushNotification(
                    $pdo,
                    (int)$bill['student_id'],
                    __t('keuangan.payments.push_paid_title', 'Pembayaran diterima'),
                    __tf('keuangan.payments.push_gateway_body', ['title' => $bill['title']], 'Pembayaran tagihan ":title" telah berhasil dan berstatus lunas.'),
                    'keuangan/payments.php'
                );
                if ($gatewayAmount > 0) {
                    sendBillPaymentEmail($pdo, $bill_id, (float)$gatewayAmount, 'gateway');
                }

                // Kirim notifikasi WA ke Orang Tua
                try {
                    $stmt_parent = $pdo->prepare("
                        SELECT u_p.name, u_p.phone 
                        FROM parent_students ps
                        JOIN users u_p ON ps.parent_id = u_p.id
                        WHERE ps.student_id = ?
                        LIMIT 1
                    ");
                    $stmt_parent->execute([$bill['student_user_id']]);
                    $parent = $stmt_parent->fetch();

                    $target_phone = $parent['phone'] ?? $bill['student_phone'] ?? '';
                    $target_name  = $parent['name'] ?? $bill['student_name'];

                    if (!empty($target_phone)) {
                        $nominal_fmt = "Rp " . number_format($bill['amount'], 0, ',', '.');
                        $wa_msg = "PEMBAYARAN DIVERIFIKASI (LUNAS)\n\n" .
                                  "Yth. Bpk/Ibu $target_name,\n" .
                                  "Pembayaran tagihan *" . $bill['title'] . "* untuk *" . $bill['student_name'] . "* sebesar *$nominal_fmt* telah BERHASIL terverifikasi lunas melalui kanal *$channel* (Trx: $trx_id).\n\n" .
                                  "Kuitansi resmi digital telah tersedia pada portal keuangan sekolah. Terima kasih.\n\n- Bagian Keuangan Sekolah";
                        sendWhatsAppNotification($pdo, $target_phone, $target_name, $wa_msg, 'keuangan');
                    }
                } catch (Exception $e_wa_gw) {}

                logActivity($pdo, 'GATEWAY_PAYMENT', "Pembayaran tagihan ID $bill_id (" . $bill['title'] . ") lunas via gateway $channel");
                $message = __tf('keuangan.payments.gateway_success', ['channel' => $channel], 'Pembayaran via :channel sukses diverifikasi! Kuitansi digital telah terbit.');
                $message_type = "success";
            }
        } catch (Exception $e_gw) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = __t('keuangan.payments.err_gateway_failed', 'Gagal memproses settlement gateway. Silakan coba lagi.');
            $message_type = "error";
        }
    }
}

// -------------------------------------------------------------
// 7. AMBIL DATA TAGIHAN & PEMBAYARAN + Server-Side Pagination
// -------------------------------------------------------------
$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll();
// Batasi muatan dropdown siswa maksimal 200 data aktif terurut nama agar tidak membengkakkan memori HTML
$all_students = $pdo->query("SELECT id, name, nisn, class_id FROM users WHERE role = 'siswa' AND (status = 'aktif' OR status IS NULL) ORDER BY name ASC LIMIT 200")->fetchAll();

$filter_status = $_GET['status'] ?? '';
$filter_class = isset($_GET['class_id']) && $_GET['class_id'] !== '' ? (int)$_GET['class_id'] : null;
$limit = (int)($_GET['limit'] ?? 20);
if (!in_array($limit, [10, 20, 50, 100], true)) {
    $limit = 20;
}
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

// Klausa Where Dinamis
$where_bills = ["1=1"];
$params_bills = [];

if (!$can_manage) {
    // Siswa & Orang Tua hanya melihat tagihan milik siswa yang bersangkutan
    $where_bills[] = "b.student_id = ?";
    $params_bills[] = $target_student_id ?: 0;
} else {
    if ($filter_status !== '') {
        $where_bills[] = "b.status = ?";
        $params_bills[] = $filter_status;
    }
    if ($filter_class !== null) {
        $where_bills[] = "u.class_id = ?";
        $params_bills[] = $filter_class;
    }
}

$where_bills_sql = implode(" AND ", $where_bills);

// 1. Hitung Agregat Statistik Keuangan & Total Baris Sekaligus via SQL (1 Query Berkecepatan Tinggi)
$sql_stats = "
    SELECT 
        COUNT(*) as total_count,
        COALESCE(SUM(b.amount), 0) as total_amount,
        COALESCE(SUM(CASE WHEN b.status = 'lunas' THEN b.amount ELSE 0 END), 0) as paid_amount,
        COALESCE(SUM(CASE WHEN b.status != 'lunas' THEN b.amount ELSE 0 END), 0) as unpaid_amount
    FROM student_bills b
    JOIN users u ON b.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE $where_bills_sql
";
$stmt_stats = $pdo->prepare($sql_stats);
$stmt_stats->execute($params_bills);
$stats_data = $stmt_stats->fetch();

$total_bills_count = (int)($stats_data['total_count'] ?? 0);
$stat_total_bills  = (float)($stats_data['total_amount'] ?? 0);
$stat_paid_bills   = (float)($stats_data['paid_amount'] ?? 0);
$stat_unpaid_bills = (float)($stats_data['unpaid_amount'] ?? 0);
$total_pages       = max(1, (int)ceil($total_bills_count / max(1, $limit)));

if ($page > $total_pages && $total_bills_count > 0) {
    $page = $total_pages;
    $offset = ($page - 1) * $limit;
}

// 2. Ambil Potongan Data Tagihan Terpaginasi
$sql_bills = "
    SELECT b.*, u.name as student_name, u.nisn, c.name as class_name,
           (SELECT p.id FROM bill_payments p WHERE p.bill_id = b.id AND p.status = 'diterima' LIMIT 1) as verified_payment_id
    FROM student_bills b
    JOIN users u ON b.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE $where_bills_sql
    ORDER BY FIELD(b.status, 'menunggu_verifikasi', 'belum_lunas', 'lunas'), b.due_date ASC
    LIMIT " . (int)$limit . " OFFSET " . (int)$offset . "
";
$stmt_b_list = $pdo->prepare($sql_bills);
$stmt_b_list->execute($params_bills);
$bills = $stmt_b_list->fetchAll();

// Pembayaran pending menunggu verifikasi (khusus Admin & Staf, dibatasi 50 data teratas)
$pending_verifications = [];
if ($can_manage) {
    $stmt_pv = $pdo->query("
        SELECT p.*, b.title as bill_title, u.name as student_name, u.nisn, c.name as class_name
        FROM bill_payments p
        JOIN student_bills b ON p.bill_id = b.id
        JOIN users u ON p.student_id = u.id
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE p.status = 'menunggu'
        ORDER BY p.id ASC
        LIMIT 50
    ");
    $pending_verifications = $stmt_pv->fetchAll();
}

$page_title = __t('keuangan.payments.page_title', 'Manajemen Keuangan & SPP');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Top Header -->
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-white flex items-center gap-2.5">
                <i class="fa-solid fa-credit-card text-blue-400"></i> <?= htmlspecialchars(__t('keuangan.payments.heading', 'Keuangan & Pembayaran SPP')) ?>
            </h1>
            <p class="text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('keuangan.payments.subtitle', 'Layanan administrasi SPP bulanan, uang kegiatan, monitoring tagihan, dan cetak kuitansi resmi.')) ?>
            </p>
        </div>

        <?php if ($can_manage): ?>
            <div class="flex items-center gap-2">
                <a href="financial_report.php" class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-medium text-slate-300 transition hover:bg-white/10 cursor-pointer">
                    <i class="fa-solid fa-chart-simple"></i> <?= htmlspecialchars(__t('keuangan.payments.nav_report', 'Laporan Keuangan & PDF')) ?>
                </a>
                <button onclick="document.getElementById('modalCreateBill').classList.remove('hidden')" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2 text-sm font-medium text-white shadow-lg shadow-blue-500/25 transition hover:bg-blue-500 cursor-pointer self-start sm:self-auto">
                    <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_create_bill', 'Terbitkan Tagihan Baru')) ?>
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- Alert Message -->
    <?php if (!empty($message)): ?>
        <div class="rounded-xl border p-4 <?= $message_type === 'success' ? 'border-emerald-500/20 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/20 bg-rose-500/10 text-rose-300' ?> text-sm">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- Financial Stats Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('keuangan.payments.stat_total', 'Total Tagihan Terdata')) ?></span>
            <div class="text-xl sm:text-2xl font-bold text-white mt-1">
                <?= formatRupiah($stat_total_bills) ?>
            </div>
            <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__tf('keuangan.payments.stat_total_sub', ['count' => number_format($total_bills_count)], ':count tagihan siswa')) ?></p>
        </div>

        <div class="rounded-2xl border border-emerald-500/20 bg-emerald-950/20 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-emerald-400 uppercase tracking-wider"><?= htmlspecialchars(__t('keuangan.payments.stat_paid', 'Lunas Terbayar')) ?></span>
            <div class="text-xl sm:text-2xl font-bold text-emerald-300 mt-1">
                <?= formatRupiah($stat_paid_bills) ?>
            </div>
            <p class="text-xs text-emerald-500/70 mt-1"><?= htmlspecialchars(__t('keuangan.payments.stat_paid_sub', 'Dana telah terverifikasi bendahara')) ?></p>
        </div>

        <div class="rounded-2xl border border-amber-500/20 bg-amber-950/20 p-4 backdrop-blur">
            <span class="text-xs font-semibold text-amber-400 uppercase tracking-wider"><?= htmlspecialchars(__t('keuangan.payments.stat_unpaid', 'Sisa Belum Lunas')) ?></span>
            <div class="text-xl sm:text-2xl font-bold text-amber-300 mt-1">
                <?= formatRupiah($stat_unpaid_bills) ?>
            </div>
            <p class="text-xs text-amber-500/70 mt-1"><?= htmlspecialchars(__t('keuangan.payments.stat_unpaid_sub', 'Menunggu pembayaran / verifikasi')) ?></p>
        </div>
    </div>

    <!-- Student & Parent Guidance Banner -->
    <?php if (!$can_manage): ?>
        <div class="rounded-2xl border border-blue-500/20 bg-gradient-to-r from-blue-950/40 via-slate-900/60 to-slate-900/40 p-4 backdrop-blur shadow-lg">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="space-y-1">
                    <h4 class="text-sm font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-lightbulb text-amber-400"></i> <?= htmlspecialchars(__t('keuangan.payments.guide_title', 'Panduan Pembayaran Uang Sekolah & SPP')) ?>
                    </h4>
                    <p class="text-xs text-slate-300">
                        <?= htmlspecialchars(__t('keuangan.payments.guide_prefix', 'Sistem mendukung pembayaran via')) ?> <strong class="text-emerald-400"><i class="fa-solid fa-money-bill-wave mr-1"></i><?= htmlspecialchars(__t('keuangan.payments.guide_cash', 'Setor Tunai (Cash di Loket TU)')) ?></strong>, <strong class="text-blue-400"><i class="fa-solid fa-building-columns mr-1"></i><?= htmlspecialchars(__t('keuangan.payments.guide_transfer', 'Transfer Bank')) ?></strong>, <?= htmlspecialchars(__t('keuangan.payments.guide_or', 'maupun')) ?> <strong class="text-purple-400"><i class="fa-solid fa-qrcode mr-1"></i><?= htmlspecialchars(__t('keuangan.payments.guide_qris', 'QRIS Instan')) ?></strong>.
                    </p>
                </div>
                <div class="flex items-center gap-2 text-xs text-slate-300">
                    <span class="rounded-lg bg-emerald-500/10 border border-emerald-500/20 text-emerald-400 px-2.5 py-1 font-medium inline-flex items-center gap-1.5"><i class="fa-solid fa-money-bill-wave"></i> <?= htmlspecialchars(__t('keuangan.payments.badge_cash', 'Cash / Loket TU')) ?></span>
                    <span class="rounded-lg bg-blue-500/10 border border-blue-500/20 text-blue-400 px-2.5 py-1 font-medium inline-flex items-center gap-1.5"><i class="fa-solid fa-building-columns"></i> <?= htmlspecialchars(__t('keuangan.payments.guide_transfer', 'Transfer Bank')) ?></span>
                    <span class="rounded-lg bg-purple-500/10 border border-purple-500/20 text-purple-400 px-2.5 py-1 font-medium inline-flex items-center gap-1.5"><i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('keuangan.payments.badge_qris', 'QRIS')) ?></span>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($user_role === 'orang_tua' && count($parent_children) > 1): ?>
        <div class="rounded-2xl border border-blue-500/30 bg-blue-950/40 p-4 backdrop-blur flex flex-wrap items-center justify-between gap-3 shadow-lg">
            <div class="flex items-center gap-2">
                <span class="text-xs font-bold text-blue-300"><i class="fa-solid fa-children mr-1"></i> <?= htmlspecialchars(__t('keuangan.payments.select_child', 'Pilih Data Tagihan Anak:')) ?></span>
                <form method="GET" class="inline-flex items-center gap-2">
                    <select name="student_id" onchange="this.form.submit()" class="rounded-xl border border-blue-500/40 bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white focus:outline-none">
                        <?php foreach ($parent_children as $pk): ?>
                            <option value="<?= $pk['id'] ?>" <?= ($target_student_id == $pk['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pk['name']) ?> (<?= htmlspecialchars($pk['class_name'] ?: __t('keuangan.payments.class_general', 'Umum')) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <span class="text-xs text-slate-400"><?= htmlspecialchars(__t('keuangan.payments.select_child_hint', 'Menampilkan tagihan SPP dan status pembayaran untuk anak terpilih')) ?></span>
        </div>
    <?php endif; ?>

    <!-- Pending Verification Section (Khusus Admin & Staf) -->
    <?php if ($can_manage && !empty($pending_verifications)): ?>
        <div class="rounded-2xl border border-amber-500/30 bg-amber-950/20 p-5 shadow-lg space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-base font-bold text-amber-200 flex items-center gap-2">
                    <i class="fa-solid fa-clock text-amber-400"></i> <?= htmlspecialchars(__tf('keuangan.payments.pending_title', ['count' => count($pending_verifications)], 'Verifikasi Pembayaran Menunggu Konfirmasi (:count)')) ?>
                </h3>
                <span class="text-xs text-amber-400 font-medium"><?= htmlspecialchars(__t('keuangan.payments.pending_hint', 'Periksa bukti transfer dan cocokkan mutasi rekening')) ?></span>
            </div>

            <div class="overflow-x-auto rounded-xl border border-white/10 bg-slate-950">
                <table class="w-full text-left text-sm text-slate-300">
                    <thead class="bg-white/5 text-xs uppercase font-semibold text-slate-400">
                        <tr>
                            <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.payments.th_student_class', 'Siswa / Kelas')) ?></th>
                            <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.payments.th_bill', 'Tagihan')) ?></th>
                            <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.payments.th_amount', 'Nominal')) ?></th>
                            <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.payments.th_method', 'Metode')) ?></th>
                            <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.payments.th_proof', 'Bukti Transfer')) ?></th>
                            <th class="px-4 py-3 text-right"><?= htmlspecialchars(__t('keuangan.payments.th_action', 'Aksi')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        <?php foreach ($pending_verifications as $pv): ?>
                            <tr>
                                <td class="px-4 py-3">
                                    <div class="font-bold text-white"><?= htmlspecialchars($pv['student_name']) ?></div>
                                    <div class="text-xs text-slate-400">NISN: <?= htmlspecialchars($pv['nisn']) ?> (<?= htmlspecialchars($pv['class_name']) ?>)</div>
                                </td>
                                <td class="px-4 py-3 font-medium text-slate-200"><?= htmlspecialchars($pv['bill_title']) ?></td>
                                <td class="px-4 py-3 font-bold text-emerald-400"><?= formatRupiah($pv['amount_paid']) ?></td>
                                <td class="px-4 py-3">
                                    <?php if ($pv['payment_method'] === 'tunai'): ?>
                                        <span class="inline-flex items-center gap-1.5 rounded-md bg-emerald-500/10 px-2 py-0.5 text-xs font-semibold text-emerald-400 border border-emerald-500/20">
                                            <i class="fa-solid fa-money-bill-wave"></i> <?= htmlspecialchars(__t('keuangan.payments.method_cash', 'Tunai (Kasir TU)')) ?>
                                        </span>
                                    <?php elseif ($pv['payment_method'] === 'qris'): ?>
                                        <span class="inline-flex items-center gap-1.5 rounded-md bg-purple-500/10 px-2 py-0.5 text-xs font-semibold text-purple-400 border border-purple-500/20">
                                            <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('keuangan.payments.method_qris', 'QRIS')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1.5 rounded-md bg-blue-500/10 px-2 py-0.5 text-xs font-semibold text-blue-400 border border-blue-500/20">
                                            <i class="fa-solid fa-building-columns"></i> <?= htmlspecialchars(__t('keuangan.payments.method_transfer', 'Transfer Bank')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3">
                                    <?php if (!empty($pv['proof_url'])): ?>
                                        <a href="<?= htmlspecialchars(resolveAssetUrl($pv['proof_url'], '../../')) ?>" target="_blank" class="inline-flex items-center gap-1.5 text-xs text-blue-400 underline hover:text-blue-300">
                                            <i class="fa-regular fa-image"></i> <?= htmlspecialchars(__t('keuangan.payments.view_proof', 'Lihat Bukti')) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-xs text-slate-500"><?= htmlspecialchars($pv['payment_method'] === 'tunai' ? __t('keuangan.payments.proof_physical', 'Setoran Fisik di TU') : __t('keuangan.payments.proof_none', 'Tanpa Bukti File')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <form method="POST" class="inline-flex items-center gap-2">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="verify_payment">
                                        <input type="hidden" name="payment_id" value="<?= $pv['id'] ?>">
                                        <button type="submit" name="decision" value="terima" class="rounded-lg bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-500 transition cursor-pointer inline-flex items-center gap-1">
                                            <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('keuangan.payments.approve', 'Setujui')) ?>
                                        </button>
                                        <button type="submit" name="decision" value="tolak" class="rounded-lg bg-rose-600/80 px-2.5 py-1 text-xs font-semibold text-white hover:bg-rose-500 transition cursor-pointer inline-flex items-center gap-1" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('keuangan.payments.confirm_reject', 'Tolak konfirmasi pembayaran ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                                            <i class="fa-solid fa-xmark"></i> <?= htmlspecialchars(__t('keuangan.payments.reject', 'Tolak')) ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <!-- Filter Bar for Staff / Admin -->
    <?php if ($can_manage): ?>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur">
            <form method="GET" class="flex flex-wrap items-center gap-3">
                <span class="text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('keuangan.payments.filter_status', 'Filter Status:')) ?></span>
                <select name="status" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('keuangan.payments.all_status', 'Semua Status')) ?></option>
                    <option value="belum_lunas" <?= $filter_status === 'belum_lunas' ? 'selected' : '' ?>><?= htmlspecialchars(__t('keuangan.payments.status_unpaid', 'Belum Lunas')) ?></option>
                    <option value="menunggu_verifikasi" <?= $filter_status === 'menunggu_verifikasi' ? 'selected' : '' ?>><?= htmlspecialchars(__t('keuangan.payments.status_waiting', 'Menunggu Verifikasi')) ?></option>
                    <option value="lunas" <?= $filter_status === 'lunas' ? 'selected' : '' ?>><?= htmlspecialchars(__t('keuangan.payments.status_paid', 'Lunas')) ?></option>
                </select>

                <select name="class_id" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none">
                    <option value=""><?= htmlspecialchars(__t('keuangan.payments.all_classes', 'Semua Kelas')) ?></option>
                    <?php foreach ($classes as $cl): ?>
                        <option value="<?= $cl['id'] ?>" <?= ($filter_class !== null && $filter_class == $cl['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars(__tf('keuangan.payments.class_option', ['name' => $cl['name']], 'Kelas :name')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="limit" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none" title="<?= htmlspecialchars(__t('keuangan.payments.per_page_title', 'Jumlah data per halaman'), ENT_QUOTES, 'UTF-8') ?>">
                    <option value="10" <?= $limit === 10 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('keuangan.payments.per_page', ['count' => 10], ':count / hal')) ?></option>
                    <option value="20" <?= $limit === 20 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('keuangan.payments.per_page', ['count' => 20], ':count / hal')) ?></option>
                    <option value="50" <?= $limit === 50 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('keuangan.payments.per_page', ['count' => 50], ':count / hal')) ?></option>
                    <option value="100" <?= $limit === 100 ? 'selected' : '' ?>><?= htmlspecialchars(__tf('keuangan.payments.per_page', ['count' => 100], ':count / hal')) ?></option>
                </select>

                <button type="submit" class="rounded-xl bg-slate-800 px-4 py-1.5 text-xs font-medium text-slate-200 hover:bg-slate-700 transition cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.payments.apply', 'Terapkan')) ?>
                </button>

                <?php if ($filter_status !== '' || $filter_class !== null || $limit !== 20): ?>
                    <a href="payments.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-medium text-slate-400 transition">
                        <?= htmlspecialchars(__t('keuangan.payments.reset', 'Reset')) ?>
                    </a>
                <?php endif; ?>
            </form>
        </div>
    <?php endif; ?>

    <!-- Bills Table -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/50 shadow-lg backdrop-blur overflow-hidden">
        <div class="border-b border-white/10 px-5 py-4 flex items-center justify-between">
            <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('keuangan.payments.list_title', 'Daftar Tagihan Biaya Pendidikan')) ?></h3>
            <span class="text-xs text-slate-400">
                <?= htmlspecialchars(__tf('keuangan.payments.showing_range', ['from' => $total_bills_count > 0 ? ($offset + 1) : 0, 'to' => min($total_bills_count, $offset + $limit), 'total' => number_format($total_bills_count)], 'Menampilkan :from - :to dari :total data')) ?>
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="bg-slate-950/60 text-xs uppercase font-semibold text-slate-400">
                    <tr>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('keuangan.payments.th_bill_name', 'Nama Tagihan')) ?></th>
                        <?php if ($can_manage): ?>
                            <th class="px-5 py-3.5"><?= htmlspecialchars(__t('keuangan.payments.th_student_class', 'Siswa / Kelas')) ?></th>
                        <?php endif; ?>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('keuangan.payments.th_period', 'Periode')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('keuangan.payments.th_amount', 'Nominal')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('keuangan.payments.th_due', 'Jatuh Tempo')) ?></th>
                        <th class="px-5 py-3.5"><?= htmlspecialchars(__t('keuangan.payments.th_status', 'Status')) ?></th>
                        <th class="px-5 py-3.5 text-right"><?= htmlspecialchars(__t('keuangan.payments.th_actions', 'Tindakan')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($bills)): ?>
                        <tr>
                            <td colspan="7" class="px-5 py-8 text-center text-slate-500">
                                <?= htmlspecialchars(__t('keuangan.payments.empty', 'Tidak ada data tagihan yang sesuai.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($bills as $bill): ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <td class="px-5 py-4">
                                    <div class="font-bold text-white"><?= htmlspecialchars($bill['title']) ?></div>
                                    <?php if (!empty($bill['notes'])): ?>
                                        <div class="text-xs text-slate-400 mt-0.5"><?= htmlspecialchars($bill['notes']) ?></div>
                                    <?php endif; ?>
                                </td>

                                <?php if ($can_manage): ?>
                                    <td class="px-5 py-4">
                                        <div class="font-medium text-slate-200"><?= htmlspecialchars($bill['student_name']) ?></div>
                                        <div class="text-xs text-slate-500">NISN: <?= htmlspecialchars($bill['nisn']) ?> (<?= htmlspecialchars($bill['class_name']) ?>)</div>
                                    </td>
                                <?php endif; ?>

                                <td class="px-5 py-4 text-xs font-medium text-slate-400">
                                    <?= htmlspecialchars($bill['month_period'] ?: '-') ?>
                                </td>

                                <td class="px-5 py-4 font-bold text-white">
                                    <?= formatRupiah($bill['amount']) ?>
                                </td>

                                <td class="px-5 py-4 text-xs font-mono text-slate-400">
                                    <?= date('d M Y', strtotime($bill['due_date'])) ?>
                                </td>

                                <td class="px-5 py-4">
                                    <span class="rounded-lg border px-2.5 py-1 text-xs font-semibold <?= getBillStatusBadge($bill['status']) ?>">
                                        <?= getBillStatusLabel($bill['status']) ?>
                                    </span>
                                </td>

                                <td class="px-5 py-4 text-right">
                                    <?php if ($bill['status'] === 'lunas'): ?>
                                        <div class="flex flex-col items-end gap-1">
                                            <?php if (!empty($bill['payment_channel'])): ?>
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-bold rounded-md bg-purple-500/20 text-purple-300 border border-purple-500/30 uppercase font-mono">
                                                    <i class="fa-solid fa-bolt text-[9px]"></i> <?= htmlspecialchars(strtoupper(str_replace('_', ' ', $bill['payment_channel']))) ?>
                                                </span>
                                            <?php endif; ?>
                                            <a href="receipt.php?bill_id=<?= $bill['id'] ?>" target="_blank" class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3 py-1.5 text-xs font-semibold text-emerald-300 hover:bg-emerald-500/20 transition">
                                                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_receipt', 'Kuitansi')) ?>
                                            </a>
                                        </div>
                                    <?php elseif ($bill['status'] === 'belum_lunas'): ?>
                                        <div class="flex items-center justify-end gap-1.5 flex-wrap">
                                            <?php if ($midtransConfigured): ?>
                                                <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('keuangan.payments.confirm_midtrans', 'Lanjut ke pembayaran online Midtrans untuk tagihan ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="midtrans_checkout">
                                                    <input type="hidden" name="bill_id" value="<?= $bill['id'] ?>">
                                                    <button type="submit" class="rounded-xl bg-gradient-to-r from-purple-600 to-indigo-600 px-3 py-1.5 text-xs font-semibold text-white shadow-md shadow-purple-500/20 hover:from-purple-500 hover:to-indigo-500 transition cursor-pointer inline-flex items-center gap-1.5">
                                                        <i class="fa-solid fa-credit-card text-amber-300"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_pay_online', 'Bayar Online')) ?>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <?php if ($can_manage): ?>
                                            <button type="button" onclick="openGatewayModal(<?= $bill['id'] ?>, '<?= htmlspecialchars($bill['title'], ENT_QUOTES) ?>', <?= $bill['amount'] ?>, '<?= htmlspecialchars($bill['student_name'] ?? ($current_user['name'] ?? 'Siswa'), ENT_QUOTES) ?>', '<?= htmlspecialchars($bill['nisn'] ?? '0098765432', ENT_QUOTES) ?>')" class="rounded-xl bg-gradient-to-r from-purple-600 to-indigo-600 px-3 py-1.5 text-xs font-semibold text-white shadow-md shadow-purple-500/20 hover:from-purple-500 hover:to-indigo-500 transition cursor-pointer inline-flex items-center gap-1.5">
                                                <i class="fa-solid fa-bolt text-amber-300"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_record_gateway', 'Catat Pembayaran Gateway')) ?>
                                            </button>
                                            <?php endif; ?>
                                            
                                            <?php if ($can_manage): ?>
                                                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('keuangan.payments.confirm_cash', 'Catat pembayaran tunai lunas di kasir TU?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="quick_cash_pay">
                                                    <input type="hidden" name="bill_id" value="<?= $bill['id'] ?>">
                                                    <button type="submit" class="rounded-xl bg-emerald-600/90 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-500 transition cursor-pointer inline-flex items-center gap-1">
                                                        <i class="fa-solid fa-money-bill-wave"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_cash', 'Tunai')) ?>
                                                    </button>
                                                </form>
                                            <?php elseif (in_array($user_role, ['siswa', 'orang_tua'], true)): ?>
                                                <?php if (!$midtransConfigured): ?>
                                                    <span title="<?= htmlspecialchars(__t('keuangan.payments.title_online_inactive', 'Sekolah belum mengaktifkan pembayaran online (Midtrans). Gunakan unggah bukti transfer atau setor tunai di loket TU.'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-dashed border-amber-500/40 bg-amber-500/10 px-2.5 py-1.5 text-xs font-medium text-amber-300 inline-flex items-center gap-1 cursor-not-allowed" aria-disabled="true">
                                                        <i class="fa-solid fa-credit-card"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_online_inactive', 'Bayar Online (Belum Aktif)')) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <button onclick="openPaymentModal(<?= $bill['id'] ?>, '<?= htmlspecialchars($bill['title'], ENT_QUOTES) ?>', <?= $bill['amount'] ?>)" class="rounded-xl border border-white/10 bg-slate-800 px-2.5 py-1.5 text-xs font-medium text-slate-300 hover:bg-slate-700 transition cursor-pointer inline-flex items-center gap-1">
                                                    <i class="fa-solid fa-upload"></i> <?= htmlspecialchars(__t('keuangan.payments.btn_upload_proof', 'Unggah Bukti')) ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 text-xs text-amber-400 bg-amber-500/10 px-2.5 py-1 rounded-lg border border-amber-500/20">
                                            <i class="fa-solid fa-hourglass-half"></i> <?= htmlspecialchars(__t('keuangan.payments.badge_verifying', 'Sedang Diverifikasi')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php
// Helper untuk URL paginasi tagihan
function getBillPaginationUrl(int $p, string $filter_status, ?int $filter_class, int $limit, int $target_student_id = 0): string {
    $params = ['page' => $p, 'limit' => $limit];
    if ($filter_status !== '') $params['status'] = $filter_status;
    if ($filter_class !== null) $params['class_id'] = $filter_class;
    if ($target_student_id > 0) $params['student_id'] = $target_student_id;
    return 'payments.php?' . http_build_query($params);
}
?>

    <?php if ($total_pages > 1): ?>
        <div class="mt-4 flex flex-col sm:flex-row items-center justify-between gap-4 rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
            <div class="text-xs text-slate-400">
                <?= htmlspecialchars(__t('keuangan.payments.pagination_showing_prefix', 'Menampilkan')) ?> <strong class="text-white"><?= $total_bills_count > 0 ? number_format($offset + 1) : 0 ?></strong> - <strong class="text-white"><?= number_format(min($total_bills_count, $offset + $limit)) ?></strong> <?= htmlspecialchars(__t('keuangan.payments.pagination_showing_mid', 'dari')) ?> <strong class="text-white"><?= number_format($total_bills_count) ?></strong> <?= htmlspecialchars(__t('keuangan.payments.pagination_showing_suffix', 'total tagihan')) ?>
                <span class="text-slate-500 ml-1">(<?= htmlspecialchars(__t('keuangan.payments.page_abbr', 'Hal.')) ?> <strong class="text-blue-400"><?= $page ?></strong> / <?= $total_pages ?>)</span>
            </div>

            <div class="inline-flex items-center gap-1.5 flex-wrap justify-center">
                <!-- Tombol Prev -->
                <?php if ($page > 1): ?>
                    <a href="<?= getBillPaginationUrl($page - 1, $filter_status, $filter_class, $limit, (int)($target_student_id ?? 0)) ?>" 
                       class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                        <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('keuangan.payments.prev', 'Prev')) ?>
                    </a>
                <?php else: ?>
                    <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                        <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('keuangan.payments.prev', 'Prev')) ?>
                    </span>
                <?php endif; ?>

                <!-- Windowing Numbers -->
                <?php 
                $start_p = max(1, $page - 2);
                $end_p   = min($total_pages, $page + 2);

                if ($start_p > 1): ?>
                    <a href="<?= getBillPaginationUrl(1, $filter_status, $filter_class, $limit, (int)($target_student_id ?? 0)) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition">1</a>
                    <?php if ($start_p > 2): ?>
                        <span class="px-1 text-xs text-slate-500">...</span>
                    <?php endif; ?>
                <?php endif; ?>

                <?php for ($p = $start_p; $p <= $end_p; $p++): ?>
                    <?php if ($p === $page): ?>
                        <span class="rounded-xl bg-blue-600 px-3 py-1.5 text-xs font-bold text-white shadow-lg shadow-blue-500/25"><?= $p ?></span>
                    <?php else: ?>
                        <a href="<?= getBillPaginationUrl($p, $filter_status, $filter_class, $limit, (int)($target_student_id ?? 0)) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $p ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($end_p < $total_pages): ?>
                    <?php if ($end_p < $total_pages - 1): ?>
                        <span class="px-1 text-xs text-slate-500">...</span>
                    <?php endif; ?>
                    <a href="<?= getBillPaginationUrl($total_pages, $filter_status, $filter_class, $limit, (int)($target_student_id ?? 0)) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $total_pages ?></a>
                <?php endif; ?>

                <!-- Tombol Next -->
                <?php if ($page < $total_pages): ?>
                    <a href="<?= getBillPaginationUrl($page + 1, $filter_status, $filter_class, $limit, (int)($target_student_id ?? 0)) ?>" 
                       class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                        <?= htmlspecialchars(__t('keuangan.payments.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                    </a>
                <?php else: ?>
                    <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                        <?= htmlspecialchars(__t('keuangan.payments.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                    </span>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

</div>

<!-- Modal Konfirmasi Pembayaran (Siswa & Orang Tua) -->
<div id="modalPayBill" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm hidden">
    <div class="w-full max-w-md rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-credit-card text-blue-400"></i> <?= htmlspecialchars(__t('keuangan.payments.modal_pay_title', 'Konfirmasi Pembayaran')) ?>
            </h3>
            <button onclick="document.getElementById('modalPayBill').classList.add('hidden')" class="rounded-lg p-1 text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_payment">
            <input type="hidden" name="bill_id" id="pay_bill_id" value="">

            <div>
                <label class="block text-xs font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.payments.label_bill', 'Tagihan')) ?></label>
                <div id="pay_bill_title" class="text-sm font-bold text-white"></div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.payments.label_total', 'Total Biaya')) ?></label>
                <div id="pay_bill_amount" class="text-xl font-extrabold text-emerald-400"></div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.label_method', 'Metode Pembayaran')) ?></label>
                <select name="payment_method" id="pay_method_select" onchange="handlePaymentMethodChange(this.value)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white focus:outline-none">
                    <option value="transfer_bank"><?= htmlspecialchars(__t('keuangan.payments.opt_transfer', 'Transfer Bank (BCA / Mandiri / BNI)')) ?></option>
                    <option value="qris"><?= htmlspecialchars(__t('keuangan.payments.opt_qris', 'QRIS Standar Pembayaran')) ?></option>
                    <option value="tunai"><?= htmlspecialchars(__t('keuangan.payments.opt_cash', 'Setor Tunai / Cash (Loket Tata Usaha)')) ?></option>
                </select>
            </div>

            <!-- Dynamic Info Boxes based on payment method -->
            <div id="info_transfer_bank" class="rounded-xl border border-blue-500/20 bg-blue-950/30 p-3.5 text-xs text-blue-200 space-y-1.5">
                <div class="font-bold flex items-center gap-1.5 text-blue-300">
                    <i class="fa-solid fa-building-columns"></i> <?= htmlspecialchars(__t('keuangan.payments.bank_title', 'Rekening Resmi Sekolah:')) ?>
                </div>
                <div class="space-y-0.5">
                    <div>• BCA: <strong class="text-white font-mono">123-456-7890</strong> (<?= htmlspecialchars(__t('keuangan.payments.on_behalf', 'a.n')) ?> Yayasan Pendidikan Bina Bangsa)</div>
                    <div>• Bank Mandiri: <strong class="text-white font-mono">123-00-9876543-2</strong> (<?= htmlspecialchars(__t('keuangan.payments.on_behalf', 'a.n')) ?> Bina Bangsa School)</div>
                </div>
                <div class="text-[11px] text-blue-400/80 pt-0.5"><?= htmlspecialchars(__t('keuangan.payments.transfer_hint', 'Transfer sesuai nominal, lalu foto/unggah bukti transfer Anda di bawah.')) ?></div>
            </div>

            <div id="info_qris" class="hidden rounded-xl border border-purple-500/20 bg-purple-950/30 p-3.5 text-xs text-purple-200 space-y-1.5">
                <div class="font-bold flex items-center gap-1.5 text-purple-300">
                    <i class="fa-solid fa-qrcode"></i> <?= htmlspecialchars(__t('keuangan.payments.qris_title', 'Pembayaran QRIS Instan:')) ?>
                </div>
                <div>NMID: <strong class="text-white font-mono">ID1020030040506</strong> (Bina Bangsa Education Official)</div>
                <div class="text-[11px] text-purple-400/80"><?= htmlspecialchars(__t('keuangan.payments.qris_hint', 'Dapat discan melalui BCA Mobile, Livin\' Mandiri, GoPay, OVO, Dana, LinkAja, atau ShopeePay. Harap screenshot bukti transaksi sukses.')) ?></div>
            </div>

            <div id="info_tunai" class="hidden rounded-xl border border-emerald-500/20 bg-emerald-950/30 p-3.5 text-xs text-emerald-200 space-y-1.5">
                <div class="font-bold flex items-center gap-1.5 text-emerald-300">
                    <i class="fa-solid fa-money-bill-wave"></i> <?= htmlspecialchars(__t('keuangan.payments.cash_title', 'Petunjuk Pembayaran Tunai (Cash):')) ?>
                </div>
                <div><?= htmlspecialchars(__t('keuangan.payments.cash_location_label', 'Lokasi:')) ?> <strong class="text-white"><?= htmlspecialchars(__t('keuangan.payments.cash_location', 'Loket Tata Usaha (Gedung Utama Lt. 1)')) ?></strong></div>
                <div><?= htmlspecialchars(__t('keuangan.payments.cash_hours_label', 'Jam Layanan:')) ?> <strong class="text-white"><?= htmlspecialchars(__t('keuangan.payments.cash_hours', 'Senin s.d. Jumat (07.30 - 15.00 WIB)')) ?></strong></div>
                <div class="text-[11px] text-emerald-400/80"><?= htmlspecialchars(__t('keuangan.payments.cash_hint', 'Silakan serahkan uang tunai ke petugas kasir. Jika Anda sudah membayar dan memegang slip tanda terima fisik dari kasir, Anda dapat mengunggah fotonya di bawah untuk konfirmasi sistem (opsional).')) ?></div>
            </div>

            <div>
                <label id="proof_label" class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.upload_label', 'Unggah Struk / Bukti Transfer')) ?></label>
                <input type="file" name="proof_file" id="proof_file_input" accept=".jpg,.jpeg,.png,.pdf" class="w-full rounded-xl border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-slate-300 file:mr-2 file:rounded-lg file:border-0 file:bg-blue-600 file:px-2.5 file:py-1 file:text-xs file:font-semibold file:text-white cursor-pointer">
                <p id="proof_hint" class="text-[11px] text-slate-400 mt-1"><?= htmlspecialchars(__t('keuangan.payments.file_hint', 'Format file: JPG, JPEG, PNG, atau PDF (Maks. 5MB)')) ?></p>
            </div>

            <div>
                <label id="notes_label" class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.notes_label', 'Catatan Tambahan (Pengirim / Penyetor)')) ?></label>
                <input type="text" name="notes" id="notes_input" placeholder="<?= htmlspecialchars(__t('keuangan.payments.notes_placeholder', 'Contoh: Transfer via BCA a.n Hendra Wijaya'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalPayBill').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-sm font-medium text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.payments.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 px-5 py-2 text-sm font-medium text-white shadow-lg shadow-blue-500/25 hover:bg-blue-500 cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.payments.submit_confirm', 'Kirim Konfirmasi')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Terbitkan Tagihan Baru (Admin & Staf) -->
<?php if ($can_manage): ?>
<div id="modalCreateBill" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm hidden">
    <div class="w-full max-w-lg rounded-2xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-plus text-blue-400"></i> <?= htmlspecialchars(__t('keuangan.payments.modal_bill_title', 'Terbitkan Tagihan Siswa')) ?>
            </h3>
            <button onclick="document.getElementById('modalCreateBill').classList.add('hidden')" class="rounded-lg p-1 text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_bill">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.bill_name_label', 'Nama / Judul Tagihan')) ?></label>
                <input type="text" name="title" required placeholder="<?= htmlspecialchars(__t('keuangan.payments.bill_name_placeholder', 'Contoh: SPP Bulan November 2026'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.bill_amount_label', 'Nominal Biaya (Rp)')) ?></label>
                    <input type="number" name="amount" required min="1000" step="500" value="350000" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.due_label', 'Jatuh Tempo')) ?></label>
                    <input type="date" name="due_date" required value="<?= date('Y-m-d', strtotime('+14 days')) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.bill_period_label', 'Periode Bulan / Keterangan')) ?></label>
                <input type="text" name="month_period" placeholder="<?= htmlspecialchars(__t('keuangan.payments.bill_period_placeholder', 'Contoh: November 2026 atau Semester Ganjil'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.bill_target_label', 'Target Penerima Tagihan')) ?></label>
                <div class="flex items-center gap-4 py-1">
                    <label class="flex items-center gap-2 text-xs text-slate-300 cursor-pointer">
                        <input type="radio" name="target_mode" value="class" checked onchange="toggleBillTarget('class')" class="text-blue-600">
                        <?= htmlspecialchars(__t('keuangan.payments.target_class', 'Massal Satu Kelas')) ?>
                    </label>
                    <label class="flex items-center gap-2 text-xs text-slate-300 cursor-pointer">
                        <input type="radio" name="target_mode" value="single" onchange="toggleBillTarget('single')" class="text-blue-600">
                        <?= htmlspecialchars(__t('keuangan.payments.target_single', 'Siswa Tertentu')) ?>
                    </label>
                </div>
            </div>

            <div id="targetClassBox">
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.select_class', 'Pilih Kelas')) ?></label>
                <select name="class_id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
                    <?php foreach ($classes as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars(__tf('keuangan.payments.class_option', ['name' => $c['name']], 'Kelas :name')) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="targetStudentBox" class="hidden">
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.select_student', 'Pilih Siswa')) ?></label>
                <select name="student_id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white focus:outline-none">
                    <?php foreach ($all_students as $st): ?>
                        <option value="<?= $st['id'] ?>">
                            <?= htmlspecialchars($st['name']) ?> (NISN: <?= htmlspecialchars($st['nisn']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalCreateBill').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-sm font-medium text-slate-300 hover:bg-white/5 cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.payments.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 px-5 py-2 text-sm font-medium text-white shadow-lg shadow-blue-500/25 hover:bg-blue-500 cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.payments.btn_issue', 'Terbitkan Tagihan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal Catat Pembayaran Gateway (Settlement Manual Staf) -->
<div id="modalGatewayPay" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/85 p-4 backdrop-blur-md hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 shadow-2xl overflow-hidden animate-in fade-in zoom-in-95 duration-200">
        <!-- Header -->
        <div class="relative bg-gradient-to-r from-purple-900/60 via-indigo-900/50 to-slate-900 p-6 border-b border-white/10">
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-2.5">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-purple-500/20 text-purple-300 border border-purple-500/30">
                        <i class="fa-solid fa-bolt text-lg"></i>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-white flex items-center gap-2">
                            <?= htmlspecialchars(__t('keuangan.payments.modal_gateway_title', 'Catat Pembayaran Gateway')) ?>
                            <span class="rounded-full bg-emerald-500/20 text-emerald-400 border border-emerald-500/30 text-[10px] font-mono px-2 py-0.5 font-bold uppercase tracking-wider">
                                <?= htmlspecialchars(__t('keuangan.payments.badge_staff', 'Staf TU')) ?>
                            </span>
                        </h3>
                        <p class="text-xs text-slate-300"><?= htmlspecialchars(__t('keuangan.payments.gateway_desc', 'Catat pembayaran yang telah diterima melalui kanal gateway (QRIS/VA/e-wallet) untuk melunasi tagihan.')) ?></p>
                    </div>
                </div>
                <button type="button" onclick="document.getElementById('modalGatewayPay').classList.add('hidden')" class="rounded-xl p-2 text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>

            <!-- Bill Info Banner -->
            <div class="mt-4 rounded-2xl bg-slate-950/60 p-4 border border-white/5 flex items-center justify-between">
                <div>
                    <div id="gw_bill_title" class="text-xs font-semibold text-slate-300 line-clamp-1"></div>
                    <div id="gw_student_name" class="text-[11px] text-slate-400 font-mono"></div>
                </div>
                <div class="text-right">
                    <div class="text-[10px] text-slate-400 uppercase font-semibold"><?= htmlspecialchars(__t('keuangan.payments.gw_total_label', 'Total Tagihan')) ?></div>
                    <div id="gw_bill_amount" class="text-lg font-black text-emerald-400 font-mono"></div>
                </div>
            </div>
        </div>

        <!-- Body Form -->
        <form method="POST" id="formGatewayPay" class="p-6 space-y-5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="instant_gateway_pay">
            <input type="hidden" name="bill_id" id="gw_bill_id" value="">
            <input type="hidden" name="payment_channel" id="gw_payment_channel" value="qris">

            <!-- Channel Selector Tabs -->
            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-2"><?= htmlspecialchars(__t('keuangan.payments.gw_channel_label', 'Pilih Saluran Pembayaran (Channel):')) ?></label>
                <div class="grid grid-cols-3 gap-2">
                    <button type="button" onclick="selectGatewayChannel('qris')" id="tab_channel_qris" class="gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-purple-500/50 bg-purple-500/10 text-white font-semibold text-xs transition">
                        <i class="fa-solid fa-qrcode text-base mb-1 text-purple-400"></i>
                        <span>QRIS</span>
                    </button>
                    <button type="button" onclick="selectGatewayChannel('bca_va')" id="tab_channel_bca_va" class="gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-white/10 bg-slate-950 text-slate-300 font-semibold text-xs hover:border-white/20 transition">
                        <i class="fa-solid fa-building-columns text-base mb-1 text-blue-400"></i>
                        <span>BCA VA</span>
                    </button>
                    <button type="button" onclick="selectGatewayChannel('mandiri_va')" id="tab_channel_mandiri_va" class="gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-white/10 bg-slate-950 text-slate-300 font-semibold text-xs hover:border-white/20 transition">
                        <i class="fa-solid fa-building-columns text-base mb-1 text-amber-400"></i>
                        <span>Mandiri VA</span>
                    </button>
                    <button type="button" onclick="selectGatewayChannel('bri_va')" id="tab_channel_bri_va" class="gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-white/10 bg-slate-950 text-slate-300 font-semibold text-xs hover:border-white/20 transition">
                        <i class="fa-solid fa-building-columns text-base mb-1 text-cyan-400"></i>
                        <span>BRI VA</span>
                    </button>
                    <button type="button" onclick="selectGatewayChannel('bni_va')" id="tab_channel_bni_va" class="gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-white/10 bg-slate-950 text-slate-300 font-semibold text-xs hover:border-white/20 transition">
                        <i class="fa-solid fa-building-columns text-base mb-1 text-emerald-400"></i>
                        <span>BNI VA</span>
                    </button>
                    <div class="flex flex-col items-center justify-center p-2.5 rounded-xl border border-dashed border-white/10 bg-slate-950/40 text-slate-500 text-[10px] text-center">
                        <i class="fa-solid fa-wallet text-sm mb-0.5"></i>
                        <span>E-Wallet</span>
                    </div>
                </div>
            </div>

            <!-- Panel Content: Kanal Terpilih -->
            <div id="panel_channel_gateway" class="rounded-2xl border border-purple-500/20 bg-purple-950/20 p-4 space-y-3">
                <div class="text-[11px] text-slate-300 space-y-1">
                    <p><?= htmlspecialchars(__t('keuangan.payments.gw_info_prefix', 'Gunakan modal ini hanya untuk pembayaran yang **sudah diterima** sekolah melalui kanal gateway terpilih (mutasi terlihat di dashboard merchant/bank). Untuk pembayaran online langsung oleh orang tua, gunakan tombol')) ?> <strong><?= htmlspecialchars(__t('keuangan.payments.btn_pay_online', 'Bayar Online')) ?></strong> <?= htmlspecialchars(__t('keuangan.payments.gw_info_suffix', '(Midtrans) pada baris tagihan.')) ?></p>
                    <p><?= htmlspecialchars(__t('keuangan.payments.gw_ref_note', 'Referensi transaksi wajib diisi agar pencatatan dapat ditelusur kembali ke mutasi gateway.')) ?></p>
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('keuangan.payments.gw_ref_label', 'Referensi Transaksi Gateway (ID trx / no. VA / keterangan mutasi) *')) ?></label>
                    <input type="text" name="gateway_ref" required minlength="4" maxlength="100" placeholder="<?= htmlspecialchars(__t('keuangan.payments.gw_ref_placeholder', 'cth. 000123456789 atau INV-2026-0001'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-sm text-white font-mono">
                </div>
            </div>

            <!-- Dampak Pencatatan -->
            <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3.5 text-xs text-emerald-200 flex items-start gap-2.5">
                <i class="fa-solid fa-circle-check text-emerald-400 text-base mt-0.5"></i>
                <div class="space-y-0.5">
                    <div class="font-bold text-emerald-300"><?= htmlspecialchars(__t('keuangan.payments.gw_impact_title', 'Dampak Pencatatan')) ?></div>
                    <div class="text-[11px] text-emerald-200/80">
                        <?= htmlspecialchars(__t('keuangan.payments.gw_impact_prefix', 'Menyimpan formulir akan menandai tagihan')) ?> <strong><?= htmlspecialchars(__t('keuangan.payments.gw_impact_paid', 'LUNAS')) ?></strong><?= htmlspecialchars(__t('keuangan.payments.gw_impact_suffix', ', mencatat pembayaran pada Buku Kas Umum, serta mengirim notifikasi ke orang tua. Pastikan dana sudah diterima sebelum mencatat.')) ?>
                    </div>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center justify-end gap-3 pt-2">
                <button type="button" onclick="document.getElementById('modalGatewayPay').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2.5 text-xs font-semibold text-slate-300 hover:bg-white/5 transition cursor-pointer">
                    <?= htmlspecialchars(__t('keuangan.payments.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 px-6 py-2.5 text-xs font-bold text-white shadow-lg shadow-emerald-500/25 hover:from-emerald-500 hover:to-teal-500 transition cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-bolt"></i> <?= htmlspecialchars(__t('keuangan.payments.gw_submit', 'Catat Pembayaran & Tandai Lunas')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function handlePaymentMethodChange(method) {
    const infoBank = document.getElementById('info_transfer_bank');
    const infoQris = document.getElementById('info_qris');
    const infoTunai = document.getElementById('info_tunai');
    const proofLabel = document.getElementById('proof_label');
    const proofHint = document.getElementById('proof_hint');
    const notesLabel = document.getElementById('notes_label');
    const notesInput = document.getElementById('notes_input');

    if (infoBank) infoBank.classList.add('hidden');
    if (infoQris) infoQris.classList.add('hidden');
    if (infoTunai) infoTunai.classList.add('hidden');

    if (method === 'tunai') {
        if (infoTunai) infoTunai.classList.remove('hidden');
        if (proofLabel) proofLabel.innerText = <?= json_encode(__t('keuangan.payments.js_proof_cash', 'Unggah Foto Slip / Tanda Terima Loket (Opsional)')) ?>;
        if (proofHint) proofHint.innerText = <?= json_encode(__t('keuangan.payments.js_proof_cash_hint', 'Jika sudah membayar di loket TU dan menerima slip kuitansi fisik, Anda dapat mengunggah fotonya di sini.')) ?>;
        if (notesLabel) notesLabel.innerText = <?= json_encode(__t('keuangan.payments.js_notes_cash', 'Catatan Penyetor Tunai')) ?>;
        if (notesInput) notesInput.placeholder = <?= json_encode(__t('keuangan.payments.js_notes_cash_ph', 'Contoh: Disetorkan langsung oleh Ibu Dewi (Wali Murid) di loket TU')) ?>;
    } else if (method === 'qris') {
        if (infoQris) infoQris.classList.remove('hidden');
        if (proofLabel) proofLabel.innerText = <?= json_encode(__t('keuangan.payments.js_proof_qris', 'Unggah Tangkapan Layar (Screenshot) Bukti QRIS')) ?>;
        if (proofHint) proofHint.innerText = <?= json_encode(__t('keuangan.payments.js_proof_qris_hint', 'Screenshot layar bukti pembayaran sukses dari aplikasi GoPay/OVO/Dana/BCA.')) ?>;
        if (notesLabel) notesLabel.innerText = <?= json_encode(__t('keuangan.payments.js_notes_qris', 'Catatan Transaksi QRIS')) ?>;
        if (notesInput) notesInput.placeholder = <?= json_encode(__t('keuangan.payments.js_notes_qris_ph', 'Contoh: Transaksi QRIS via GoPay / BCA atas nama Siswa')) ?>;
    } else {
        if (infoBank) infoBank.classList.remove('hidden');
        if (proofLabel) proofLabel.innerText = <?= json_encode(__t('keuangan.payments.upload_label', 'Unggah Struk / Bukti Transfer')) ?>;
        if (proofHint) proofHint.innerText = <?= json_encode(__t('keuangan.payments.file_hint', 'Format file: JPG, JPEG, PNG, atau PDF (Maks. 5MB)')) ?>;
        if (notesLabel) notesLabel.innerText = <?= json_encode(__t('keuangan.payments.js_notes_bank', 'Catatan Tambahan (Rekening / Nama Pengirim)')) ?>;
        if (notesInput) notesInput.placeholder = <?= json_encode(__t('keuangan.payments.notes_placeholder', 'Contoh: Transfer via BCA a.n Hendra Wijaya')) ?>;
    }
}

function openPaymentModal(id, title, amount) {
    document.getElementById('pay_bill_id').value = id;
    document.getElementById('pay_bill_title').innerText = title;
    document.getElementById('pay_bill_amount').innerText = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(amount);
    
    const methodSelect = document.getElementById('pay_method_select');
    if (methodSelect) {
        methodSelect.value = 'transfer_bank';
        handlePaymentMethodChange('transfer_bank');
    }
    const fileInput = document.getElementById('proof_file_input');
    if (fileInput) fileInput.value = '';
    const notesInput = document.getElementById('notes_input');
    if (notesInput) notesInput.value = '';

    document.getElementById('modalPayBill').classList.remove('hidden');
}

function openGatewayModal(id, title, amount, studentName, studentNisn) {
    document.getElementById('gw_bill_id').value = id;
    document.getElementById('gw_bill_title').innerText = title;
    document.getElementById('gw_student_name').innerText = <?= json_encode(__t('keuangan.payments.js_student_prefix', 'Siswa: ')) ?> + studentName + (studentNisn ? ' (' + studentNisn + ')' : '');
    document.getElementById('gw_bill_amount').innerText = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(amount);

    selectGatewayChannel('qris');
    document.getElementById('modalGatewayPay').classList.remove('hidden');
}

function selectGatewayChannel(channel) {
    document.getElementById('gw_payment_channel').value = channel;

    // Update tab styling
    document.querySelectorAll('.gw-channel-tab').forEach(el => {
        el.className = 'gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-white/10 bg-slate-950 text-slate-300 font-semibold text-xs hover:border-white/20 transition';
    });
    const activeTab = document.getElementById('tab_channel_' + channel);
    if (activeTab) {
        activeTab.className = 'gw-channel-tab flex flex-col items-center justify-center p-2.5 rounded-xl border border-purple-500/50 bg-purple-500/15 text-white font-semibold text-xs transition';
    }
}

function toggleBillTarget(mode) {
    if (mode === 'class') {
        document.getElementById('targetClassBox').classList.remove('hidden');
        document.getElementById('targetStudentBox').classList.add('hidden');
    } else {
        document.getElementById('targetClassBox').classList.add('hidden');
        document.getElementById('targetStudentBox').classList.remove('hidden');
    }
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
