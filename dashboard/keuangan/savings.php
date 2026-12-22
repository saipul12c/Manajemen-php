<?php
/**
 * Tabungan Siswa & Dompet Digital Cashless (Kantin / Koperasi)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
require_once __DIR__ . '/../../config/payment_helper.php';
requireLogin();
requireRole(['administrator', 'staf', 'siswa', 'orang_tua']);
initKantinTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('savings', 'Tabungan & Cashless');
$message = '';
$message_type = 'success';

// Orang tua mengatur limit belanja anak dari halaman dompet.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_child_limits']) && $user_role === 'orang_tua') {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.savings.err_csrf', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
        $limitResult = kantinSaveLimitsFromRequest($pdo, $user_id, $user_role, $_POST);
        $message = $limitResult['message'];
        $message_type = $limitResult['ok'] ? 'success' : 'error';
    }
}

// Top Up Saldo Online (Siswa / Orang Tua) via Midtrans Snap.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['online_topup']) && in_array($user_role, ['siswa', 'orang_tua'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.savings.err_csrf', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } elseif (!isMidtransConfigured($pdo)) {
        $message = __t('keuangan.savings.err_midtrans_inactive', 'Top up online belum aktif: payment gateway Midtrans belum dikonfigurasi administrator.');
        $message_type = 'error';
    } else {
        $topup_student = $user_role === 'siswa' ? $user_id : (int)($_POST['topup_student_id'] ?? 0);
        $allowed = $user_role === 'siswa';
        if (!$allowed && $topup_student > 0) {
            $chk = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?");
            $chk->execute([$user_id, $topup_student]);
            $allowed = (bool)$chk->fetchColumn();
        }
        $topup_amount = (int)round(max(0, (float)($_POST['topup_amount'] ?? 0)));

        if (!$allowed || $topup_student <= 0) {
            $message = __t('keuangan.savings.err_topup_student', 'Siswa tujuan top up tidak valid.');
            $message_type = 'error';
        } elseif ($topup_amount < 10000 || $topup_amount > 5000000) {
            $message = __t('keuangan.savings.err_topup_amount', 'Nominal top up harus antara Rp 10.000 dan Rp 5.000.000.');
            $message_type = 'error';
        } else {
            $stmtS = $pdo->prepare("SELECT id, name, email, phone FROM users WHERE id = ? AND role = 'siswa' LIMIT 1");
            $stmtS->execute([$topup_student]);
            $topupStudent = $stmtS->fetch(PDO::FETCH_ASSOC);
            if (!$topupStudent) {
                $message = __t('keuangan.savings.err_student_not_found', 'Siswa tidak ditemukan.');
                $message_type = 'error';
            } else {
                $topupId = 0;
                try {
                    $topupId = kantinCreateTopup($pdo, $topup_student, $topup_amount, $user_id);
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host = function_exists('getSafeHttpHost') ? getSafeHttpHost() : ($_SERVER['HTTP_HOST'] ?? 'localhost');
                    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/dashboard/keuangan/savings.php')), '/');
                    $finishUrl = $scheme . '://' . $host . $scriptDir . '/savings.php?topup=finish';

                    $result = createMidtransTransaction(
                        $pdo,
                        ['id' => $topupId, 'title' => __t('keuangan.savings.topup_title', 'Top Up Saldo Tabungan')],
                        $topupStudent,
                        $topup_amount,
                        $finishUrl,
                        'TOPUP'
                    );

                    $redirectUrl = (string)($result['redirect_url'] ?? '');
                    $redirectHost = strtolower((string)parse_url($redirectUrl, PHP_URL_HOST));
                    if (!empty($result['success'])) {
                        $pdo->prepare("UPDATE student_savings_topups SET gateway_order_id = ? WHERE id = ?")->execute([$result['order_id'], $topupId]);
                        if ($redirectUrl !== '' && str_ends_with($redirectHost, 'midtrans.com') && str_starts_with(strtolower($redirectUrl), 'https://')) {
                            logActivity($pdo, 'SAVINGS_TOPUP_CHECKOUT', "Checkout top up saldo ID $topupId order {$result['order_id']} senilai $topup_amount");
                            header('Location: ' . $redirectUrl);
                            exit;
                        }
                        $message = __t('keuangan.savings.err_no_payment_url', 'Transaksi dibuat tanpa URL pembayaran yang valid. Hubungi administrator.');
                    } else {
                        $message = $result['message'] ?? __t('keuangan.savings.err_topup_failed', 'Top up online gagal dibuat.');
                    }
                    $message_type = 'error';
                    $pdo->prepare("DELETE FROM student_savings_topups WHERE id = ? AND gateway_order_id IS NULL")->execute([$topupId]);
                } catch (Throwable $e_topup) {
                    if ($topupId > 0) {
                        $pdo->prepare("DELETE FROM student_savings_topups WHERE id = ? AND gateway_order_id IS NULL")->execute([$topupId]);
                    }
                    error_log('Savings topup create failed: ' . $e_topup->getMessage());
                    $message = __t('keuangan.savings.err_topup_exception', 'Top up online gagal diproses.');
                    $message_type = 'error';
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tx_submit']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.savings.err_csrf', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
        $requested_type = (string)($_POST['tx_type'] ?? 'setor');
        if (in_array($requested_type, ['kantin', 'koperasi'], true)) {
            $message = __t('keuangan.savings.err_kantin_pos', 'Belanja kantin/koperasi dicatat otomatis lewat modul Kantin (POS), bukan di halaman ini.');
            $message_type = 'error';
        } else {
            $student_id = (int)($_POST['student_id'] ?? 0);
            $tx_type = in_array($requested_type, ['setor', 'tarik'], true) ? $requested_type : 'setor';
            $amount = kantinRoundMoney(max(0, (float)($_POST['amount'] ?? 0)));
            $desc = trim($_POST['description'] ?? '');

            if ($student_id > 0 && $amount > 0) {
                $pdo->beginTransaction();
                try {
                    kantinEnsureSavingsAccount($pdo, $student_id);
                    $stmtBal = $pdo->prepare("SELECT balance FROM student_savings_accounts WHERE student_id = ? LIMIT 1" . kantinLockSuffix($pdo));
                    $stmtBal->execute([$student_id]);
                    $currentBal = (float)$stmtBal->fetchColumn();

                    if ($tx_type !== 'setor' && $currentBal < $amount) {
                        $pdo->rollBack();
                        $message = __t('keuangan.savings.err_insufficient', 'Saldo tabungan siswa tidak mencukupi untuk transaksi ini.');
                        $message_type = 'error';
                    } else {
                        $newBal = kantinRoundMoney(($tx_type === 'setor') ? ($currentBal + $amount) : ($currentBal - $amount));
                        $pdo->prepare("UPDATE student_savings_accounts SET balance = ? WHERE student_id = ?")->execute([$newBal, $student_id]);
                        $pdo->prepare("INSERT INTO student_savings_transactions (student_id, tx_type, amount, balance_after, description, officer_id) VALUES (?, ?, ?, ?, ?, ?)")
                            ->execute([$student_id, $tx_type, $amount, $newBal, $desc ?: ($tx_type === 'setor' ? __t('keuangan.savings.tx_desc_setor', 'Setor Tunai/Cashless') : __t('keuangan.savings.tx_desc_tarik', 'Tarik Tunai/Cashless')), $user_id]);
                        $pdo->commit();
                        $message = __tf('keuangan.savings.msg_tx_success', ['balance' => formatRupiah($newBal)], 'Transaksi berhasil dicatat. Saldo akhir: :balance');
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = __t('keuangan.savings.err_tx_failed', 'Gagal memproses transaksi.');
                    $message_type = 'error';
                }
            }
        }
    }
}

$students = in_array($user_role, ['administrator', 'staf'], true)
    ? $pdo->query("SELECT id, name, nisn FROM users WHERE role = 'siswa' AND status = 'aktif' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$myBalance = 0.0;
if ($user_role === 'siswa') {
    $stmt = $pdo->prepare("SELECT balance FROM student_savings_accounts WHERE student_id = ?");
    $stmt->execute([$user_id]);
    $myBalance = (float)($stmt->fetchColumn() ?: 0);
}

$whereTx = "";
$txParams = [];
if ($user_role === 'siswa') {
    $whereTx = "WHERE t.student_id = ?";
    $txParams[] = $user_id;
} elseif ($user_role === 'orang_tua') {
    $whereTx = "WHERE t.student_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?)";
    $txParams[] = $user_id;
}
$stmtTx = $pdo->prepare("
    SELECT t.*, u.name AS student_name, u.nisn, o.name AS officer_name
    FROM student_savings_transactions t
    JOIN users u ON t.student_id = u.id
    LEFT JOIN users o ON t.officer_id = o.id
    $whereTx
    ORDER BY t.created_at DESC LIMIT 40
");
$stmtTx->execute($txParams);
$transactions = $stmtTx->fetchAll(PDO::FETCH_ASSOC);

$topupHistory = [];
if (in_array($user_role, ['siswa', 'orang_tua'], true)) {
    try {
        if ($user_role === 'siswa') {
            $stmtTop = $pdo->prepare("SELECT t.*, u.name AS student_name FROM student_savings_topups t JOIN users u ON u.id = t.student_id WHERE t.student_id = ? ORDER BY t.id DESC LIMIT 5");
            $stmtTop->execute([$user_id]);
        } else {
            $stmtTop = $pdo->prepare("SELECT t.*, u.name AS student_name FROM student_savings_topups t JOIN users u ON u.id = t.student_id JOIN parent_students ps ON ps.student_id = t.student_id WHERE ps.parent_id = ? ORDER BY t.id DESC LIMIT 5");
            $stmtTop->execute([$user_id]);
        }
        $topupHistory = $stmtTop->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e_topup_history) {
        $topupHistory = [];
    }
}

$my_wallet = null;
if ($user_role === 'siswa') {
    $stmtW = $pdo->prepare("SELECT balance, daily_spend_limit, weekly_spend_limit, monthly_spend_limit FROM student_savings_accounts WHERE student_id = ? LIMIT 1");
    $stmtW->execute([$user_id]);
    $walletRow = $stmtW->fetch(PDO::FETCH_ASSOC) ?: [];
    $walletLimits = kantinLimitsFromRow($walletRow);
    $walletSpent = kantinSpentByStudent($pdo, $user_id);
    $my_wallet = [
        'limits' => $walletLimits,
        'spent' => $walletSpent,
        'remaining' => kantinRemainingLimits($walletLimits, $walletSpent),
    ];
}

$my_children = [];
if ($user_role === 'orang_tua') {
    $stmtChild = $pdo->prepare("SELECT u.id, u.name, u.nisn, COALESCE(s.balance, 0) AS balance,
            s.daily_spend_limit, s.weekly_spend_limit, s.monthly_spend_limit, s.blocked_categories
        FROM users u JOIN parent_students ps ON u.id = ps.student_id
        LEFT JOIN student_savings_accounts s ON u.id = s.student_id
        WHERE ps.parent_id = ? ORDER BY u.name ASC");
    $stmtChild->execute([$user_id]);
    $my_children = $stmtChild->fetchAll(PDO::FETCH_ASSOC);
    foreach ($my_children as &$child) {
        $child['limits'] = kantinLimitsFromRow($child);
        $child['spent'] = kantinSpentByStudent($pdo, (int)$child['id']);
        $child['remaining'] = kantinRemainingLimits($child['limits'], $child['spent']);
    }
    unset($child);
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-piggy-bank text-emerald-400"></i>
                <?= htmlspecialchars(__t('keuangan.savings.heading', 'Tabungan Siswa & Dompet Digital (Cashless)')) ?>
            </h1>
            <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('keuangan.savings.heading_desc', 'Pencatatan setor/tarik tabungan siswa serta transaksi non-tunai kantin & koperasi sekolah.')) ?></p>
        </div>
        <?php if ($user_role === 'siswa'): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-5 py-3 text-right">
            <span class="text-[10px] uppercase tracking-wider text-emerald-300 font-bold block"><?= htmlspecialchars(__t('keuangan.savings.balance_label', 'Saldo Anda')) ?></span>
            <span class="text-lg font-extrabold text-white"><?= formatRupiah($myBalance) ?></span>
        </div>
        <?php endif; ?>
    </div>

    <?php if (in_array($user_role, ['siswa', 'orang_tua'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('keuangan.savings.topup_heading', 'Top Up Saldo Online')) ?></h3>
            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('keuangan.savings.topup_methods', 'QRIS / Virtual Account / E-Wallet')) ?></span>
        </div>
        <?php if (!isMidtransConfigured($pdo)): ?>
            <p class="mt-2 text-xs text-slate-400"><?= htmlspecialchars(__t('keuangan.savings.topup_inactive', 'Fitur belum aktif. Administrator dapat mengonfigurasi payment gateway pada menu API eksternal.')) ?></p>
        <?php elseif ($user_role === 'orang_tua' && empty($my_children)): ?>
            <p class="mt-2 text-xs text-slate-400"><?= htmlspecialchars(__t('keuangan.savings.no_children', 'Belum ada siswa yang terhubung ke akun Anda.')) ?></p>
        <?php else: ?>
        <form method="POST" class="mt-3 flex flex-wrap items-end gap-2">
            <?= csrfField() ?>
            <?php if ($user_role === 'orang_tua'): ?>
            <div class="min-w-[200px] flex-1">
                <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.savings.student', 'Siswa')) ?></label>
                <select name="topup_student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    <?php foreach ($my_children as $ch): ?>
                        <option value="<?= (int)$ch['id'] ?>"><?= htmlspecialchars(__tf('keuangan.savings.child_option', ['name' => $ch['name'], 'balance' => formatRupiah((float)$ch['balance'])], ':name - Saldo :balance')) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="min-w-[160px] flex-1">
                <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('keuangan.savings.topup_amount_label', 'Nominal (Rp 10.000 - Rp 5.000.000)')) ?></label>
                <input type="number" name="topup_amount" min="10000" max="5000000" step="1000" required placeholder="<?= htmlspecialchars(__t('keuangan.savings.topup_amount_placeholder', 'Contoh: 50000'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
            </div>
            <button type="submit" name="online_topup" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white">
                <i class="fa-solid fa-credit-card mr-1"></i> <?= htmlspecialchars(__t('keuangan.savings.btn_pay_online', 'Bayar Online')) ?>
            </button>
        </form>
        <p class="mt-2 text-[11px] text-slate-500"><?= htmlspecialchars(__t('keuangan.savings.topup_note', 'Saldo bertambah otomatis setelah gateway mengonfirmasi pembayaran.')) ?></p>
        <?php endif; ?>

        <?php if (($_GET['topup'] ?? '') === 'finish'): ?>
            <p class="mt-2 rounded-lg border border-sky-500/30 bg-sky-500/10 px-3 py-2 text-[11px] text-sky-300"><?= htmlspecialchars(__t('keuangan.savings.topup_finish', 'Pembayaran selesai diproses gateway. Saldo akan masuk setelah notifikasi pembayaran diterima.')) ?></p>
        <?php endif; ?>

        <?php if ($topupHistory): ?>
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-[11px]">
                <thead class="text-slate-400 uppercase text-[10px]"><tr><th class="py-1.5"><?= htmlspecialchars(__t('keuangan.savings.th_time', 'Waktu')) ?></th><th><?= htmlspecialchars(__t('keuangan.savings.th_student', 'Siswa')) ?></th><th><?= htmlspecialchars(__t('keuangan.savings.th_amount', 'Nominal')) ?></th><th><?= htmlspecialchars(__t('keuangan.savings.th_status', 'Status')) ?></th></tr></thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php foreach ($topupHistory as $top): ?>
                    <tr>
                        <td class="py-1.5 font-mono text-slate-500"><?= htmlspecialchars((string)$top['created_at']) ?></td>
                        <td><?= htmlspecialchars((string)$top['student_name']) ?></td>
                        <td class="font-semibold"><?= formatRupiah((float)$top['amount']) ?></td>
                        <td><span class="rounded px-1.5 py-0.5 text-[10px] font-bold uppercase <?= $top['gateway_status'] === 'paid' ? 'bg-emerald-500/15 text-emerald-300' : ($top['gateway_status'] === 'pending' ? 'bg-amber-500/15 text-amber-300' : 'bg-slate-500/15 text-slate-300') ?>"><?= htmlspecialchars((string)$top['gateway_status']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($user_role === 'siswa' && $my_wallet): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <h3 class="text-sm font-bold text-white mb-1"><?= htmlspecialchars(__t('keuangan.savings.wallet_heading', 'Sisa Limit Belanja Kantin')) ?></h3>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-3">
            <?php foreach (['daily' => __t('keuangan.savings.period_daily', 'Harian'), 'weekly' => __t('keuangan.savings.period_weekly', 'Mingguan'), 'monthly' => __t('keuangan.savings.period_monthly', 'Bulanan')] as $key => $label): ?>
            <div class="rounded-xl border border-white/10 bg-slate-950/60 p-3">
                <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__tf('keuangan.savings.limit_label', ['period' => $label], 'Limit :period')) ?></div>
                <?php if ($my_wallet['limits'][$key] === null): ?>
                    <div class="text-sm font-bold text-slate-200 mt-1"><?= htmlspecialchars(__t('keuangan.savings.unlimited', 'Tanpa batas')) ?></div>
                <?php else: ?>
                    <div class="text-sm font-bold text-emerald-300 mt-1"><?= htmlspecialchars(__tf('keuangan.savings.remaining', ['amount' => formatRupiah($my_wallet['remaining'][$key])], ':amount tersisa')) ?></div>
                    <div class="text-[11px] text-slate-400"><?= htmlspecialchars(__tf('keuangan.savings.limit_from', ['amount' => formatRupiah($my_wallet['limits'][$key])], 'dari :amount')) ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($user_role === 'orang_tua' && $my_children): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <h3 class="text-sm font-bold text-white mb-4"><?= htmlspecialchars(__t('keuangan.savings.children_heading', 'Limit Belanja Kantin Anak')) ?></h3>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <?php foreach ($my_children as $ch): ?>
            <form method="POST" class="rounded-xl border border-white/10 bg-slate-950/50 p-4 space-y-3">
                <?= csrfField() ?>
                <input type="hidden" name="limit_student_id" value="<?= (int)$ch['id'] ?>">
                <div class="flex items-center justify-between">
                    <span class="text-sm font-bold text-white"><?= htmlspecialchars($ch['name']) ?></span>
                    <span class="text-[11px] font-semibold text-emerald-300 bg-emerald-500/10 border border-emerald-500/30 px-2 py-0.5 rounded"><?= htmlspecialchars(__tf('keuangan.savings.balance_inline', ['balance' => formatRupiah((float)$ch['balance'])], 'Saldo: :balance')) ?></span>
                </div>
                <div class="text-[11px] text-slate-400">
                    <?= htmlspecialchars(__t('keuangan.savings.spent_today', 'Terpakai hari ini')) ?> <strong class="text-slate-200"><?= formatRupiah($ch['spent']['daily']) ?></strong> &middot;
                    <?= htmlspecialchars(__t('keuangan.savings.spent_week', 'minggu ini')) ?> <strong class="text-slate-200"><?= formatRupiah($ch['spent']['weekly']) ?></strong> &middot;
                    <?= htmlspecialchars(__t('keuangan.savings.spent_month', 'bulan ini')) ?> <strong class="text-slate-200"><?= formatRupiah($ch['spent']['monthly']) ?></strong>
                </div>
                <div class="grid grid-cols-3 gap-2">
                    <?php foreach (['daily' => __t('keuangan.savings.period_daily', 'Harian'), 'weekly' => __t('keuangan.savings.period_weekly', 'Mingguan'), 'monthly' => __t('keuangan.savings.period_monthly', 'Bulanan')] as $key => $label): ?>
                    <div>
                        <label class="block text-[10px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars($label) ?></label>
                        <input type="number" name="<?= $key ?>_spend_limit" min="0" step="1000" value="<?= $ch['limits'][$key] !== null ? (int)$ch['limits'][$key] : '' ?>" placeholder="<?= htmlspecialchars(__t('keuangan.savings.unlimited', 'Tanpa batas'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-white">
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="flex flex-wrap items-center gap-3 text-[11px] text-slate-400">
                    <span class="font-semibold"><?= htmlspecialchars(__t('keuangan.savings.block_categories', 'Blokir kategori:')) ?></span>
                    <?php $blockedList = kantinParseBlockedCategories($ch['blocked_categories'] ?? ''); ?>
                    <?php foreach (kantinProductCategories() as $cat): ?>
                        <label class="inline-flex items-center gap-1"><input type="checkbox" name="blocked_categories[]" value="<?= $cat ?>" <?= in_array($cat, $blockedList, true) ? 'checked' : '' ?> class="rounded border-white/20 bg-slate-950"> <?= ucfirst($cat) ?></label>
                    <?php endforeach; ?>
                    <input type="hidden" name="blocked_categories_present" value="1">
                </div>
                <button type="submit" name="save_child_limits" class="w-full rounded-xl bg-indigo-600 hover:bg-indigo-500 px-4 py-2 text-xs font-bold text-white"><?= htmlspecialchars(__t('keuangan.savings.btn_save_limits', 'Simpan Limit')) ?></button>
            </form>
            <?php endforeach; ?>
        </div>
        <p class="text-[11px] text-slate-400 mt-2"><?= htmlspecialchars(__t('keuangan.savings.limits_help', 'Kosongkan kolom untuk tanpa batas; isi')) ?> <strong class="text-slate-200">0</strong> <?= htmlspecialchars(__t('keuangan.savings.limits_help_zero', 'untuk memblokir belanja.')) ?></p>
    </div>
    <?php endif; ?>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <h3 class="text-sm font-bold text-white mb-4"><?= htmlspecialchars(__t('keuangan.savings.tx_heading', 'Catat Transaksi Tabungan / Cashless')) ?></h3>
        <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <?= csrfField() ?>
            <select name="student_id" required class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value=""><?= htmlspecialchars(__t('keuangan.savings.select_student', '-- Pilih Siswa --')) ?></option>
                <?php foreach ($students as $st): ?>
                    <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name'] . ' (' . ($st['nisn'] ?? '-') . ')') ?></option>
                <?php endforeach; ?>
            </select>
            <select name="tx_type" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value="setor"><?= htmlspecialchars(__t('keuangan.savings.tx_deposit', 'Setor Tabungan (+)')) ?></option>
                <option value="tarik"><?= htmlspecialchars(__t('keuangan.savings.tx_withdraw', 'Tarik Tunai (-)')) ?></option>
            </select>
            <input type="number" name="amount" min="500" step="500" required placeholder="<?= htmlspecialchars(__t('keuangan.savings.tx_amount_placeholder', 'Nominal (Rp)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="text" name="description" placeholder="<?= htmlspecialchars(__t('keuangan.savings.tx_desc_placeholder', 'Keterangan (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <button type="submit" name="tx_submit" value="1" class="sm:col-span-2 lg:col-span-4 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-check mr-1.5"></i> <?= htmlspecialchars(__t('keuangan.savings.btn_process_tx', 'Proses Transaksi')) ?>
            </button>
        </form>
    </div>
    <?php endif; ?>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('keuangan.savings.history_heading', 'Riwayat Mutasi Tabungan')) ?></h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.savings.th_time', 'Waktu')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.savings.th_student', 'Siswa')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.savings.th_type', 'Jenis')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.savings.th_amount', 'Nominal')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.savings.th_balance_after', 'Saldo Akhir')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.savings.th_desc', 'Keterangan')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php foreach ($transactions as $t): ?>
                    <tr>
                        <td class="px-4 py-2.5 font-mono text-[11px] text-slate-400"><?= date('d/m/Y H:i', strtotime($t['created_at'])) ?></td>
                        <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($t['student_name']) ?></td>
                        <td class="px-4 py-2.5"><span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $t['tx_type'] === 'setor' ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/20 text-amber-300' ?>"><?= htmlspecialchars($t['tx_type']) ?></span></td>
                        <td class="px-4 py-2.5 font-bold <?= $t['tx_type'] === 'setor' ? 'text-emerald-400' : 'text-rose-400' ?>"><?= ($t['tx_type'] === 'setor' ? '+' : '-') . formatRupiah((float)$t['amount']) ?></td>
                        <td class="px-4 py-2.5 font-mono"><?= formatRupiah((float)$t['balance_after']) ?></td>
                        <td class="px-4 py-2.5 text-slate-400"><?= htmlspecialchars($t['description'] ?? '-') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
