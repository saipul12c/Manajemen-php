<?php
/**
 * Manajemen Beasiswa, Subsidi, & Skema Cicilan SPP
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'staf', 'siswa', 'orang_tua']);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('scholarships', 'Beasiswa & Cicilan');
$message = '';
$message_type = 'success';

// Tambah Beasiswa / Potongan SPP (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_scholarship']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.scholarships.err_csrf', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
    $student_id = (int)($_POST['student_id'] ?? 0);
    $program = trim($_POST['program_name'] ?? '');
    $dtype = $_POST['discount_type'] === 'fixed' ? 'fixed' : 'percent';
    $dval = max(0, (float)($_POST['discount_value'] ?? 0));
    $notes = trim($_POST['notes'] ?? '');
    if ($student_id > 0 && $program !== '') {
        $pdo->prepare("INSERT INTO student_scholarships (student_id, program_name, discount_type, discount_value, status, notes, approved_by) VALUES (?, ?, ?, ?, 'aktif', ?, ?)")
            ->execute([$student_id, $program, $dtype, $dval, $notes, $user_id]);
        $message = __t('keuangan.scholarships.msg_added', 'Program beasiswa/keringanan SPP berhasil ditetapkan.');
    }
    }
}

// Buat Skema Cicilan untuk Tagihan Tertentu (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_installment']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.scholarships.err_csrf', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
    $bill_id = (int)($_POST['bill_id'] ?? 0);
    $terms = max(2, min(12, (int)($_POST['terms'] ?? 3)));

    // Transaksi + kunci baris tagihan agar dua pembuatan skema bersamaan
    // terserialisasi dan pemeriksaan duplikat tidak bisa dilewati (race).
    $pdo->beginTransaction();
    try {
        $stmtB = $pdo->prepare("SELECT id, student_id, amount FROM student_bills WHERE id = ? AND status != 'lunas' LIMIT 1 FOR UPDATE");
        $stmtB->execute([$bill_id]);
        $bill = $stmtB->fetch(PDO::FETCH_ASSOC);
        if ($bill) {
            $stmtChkInst = $pdo->prepare("SELECT COUNT(*) FROM bill_installments WHERE bill_id = ?");
            $stmtChkInst->execute([$bill_id]);
            if ((int)$stmtChkInst->fetchColumn() > 0) {
                $message = __tf('keuangan.scholarships.err_installment_exists', ['bill' => $bill['id']], 'Tagihan #:bill sudah memiliki skema cicilan aktif.');
                $message_type = 'error';
            } else {
                $perTerm = round((float)$bill['amount'] / $terms, 2);
                $stmtIns = $pdo->prepare("INSERT INTO bill_installments (bill_id, student_id, installment_no, amount, due_date) VALUES (?, ?, ?, ?, ?)");
                for ($i = 1; $i <= $terms; $i++) {
                    $due = date('Y-m-d', strtotime("+$i month"));
                    $termAmount = $i === $terms
                        ? round((float)$bill['amount'] - ($perTerm * ($terms - 1)), 2)
                        : $perTerm;
                    $stmtIns->execute([$bill['id'], $bill['student_id'], $i, $termAmount, $due]);
                }
                $message = __tf('keuangan.scholarships.msg_installment_created', ['terms' => $terms, 'bill' => $bill['id']], 'Skema cicilan :terms termin berhasil dibuat untuk tagihan #:bill.');
            }
        }
        $pdo->commit();
    } catch (Throwable $e_inst) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Create installment schedule failed: ' . $e_inst->getMessage());
        $message = __t('keuangan.scholarships.err_installment_failed', 'Skema cicilan gagal dibuat. Silakan coba kembali.');
        $message_type = 'error';
    }
    }
}

// Tandai Termin Cicilan Lunas (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pay_installment']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('keuangan.scholarships.err_csrf', 'Token keamanan tidak valid.');
        $message_type = 'error';
    } else {
        $inst_id = (int)($_POST['installment_id'] ?? 0);
        $paymentMethod = (string)($_POST['payment_method'] ?? '');
        if (!in_array($paymentMethod, ['transfer_bank', 'tunai', 'qris'], true)) {
            $message = __t('keuangan.scholarships.err_payment_method', 'Metode pembayaran tidak valid.');
            $message_type = 'error';
        } elseif ($inst_id > 0) {
            $paymentRecorded = false;
            try {
                $pdo->beginTransaction();
                $stmtInstBill = $pdo->prepare("SELECT bill_id, student_id, amount, installment_no FROM bill_installments WHERE id = ? FOR UPDATE");
                $stmtInstBill->execute([$inst_id]);
                $installment = $stmtInstBill->fetch(PDO::FETCH_ASSOC);
                $billId = (int)($installment['bill_id'] ?? 0);

                if ($billId > 0) {
                    $stmtLockBill = $pdo->prepare("SELECT status FROM student_bills WHERE id = ? FOR UPDATE");
                    $stmtLockBill->execute([$billId]);
                    $billStatus = $stmtLockBill->fetchColumn();

                    if ($billStatus === false) {
                        $message = __t('keuangan.scholarships.err_bill_not_found', 'Tagihan cicilan tidak ditemukan.');
                        $message_type = 'error';
                    } elseif ($billStatus === 'lunas') {
                        $message = __t('keuangan.scholarships.err_bill_paid', 'Tagihan ini sudah berstatus lunas.');
                        $message_type = 'error';
                    } else {
                        $stmtMarkPaid = $pdo->prepare("UPDATE bill_installments SET status = 'lunas', paid_at = NOW() WHERE id = ? AND status != 'lunas'");
                        $stmtMarkPaid->execute([$inst_id]);
                        if ($stmtMarkPaid->rowCount() > 0) {
                            $stmtPayment = $pdo->prepare("
                                INSERT INTO bill_payments
                                    (bill_id, student_id, amount_paid, payment_method, payment_date, status, notes, verified_by, verified_at)
                                VALUES (?, ?, ?, ?, CURRENT_DATE(), 'diterima', ?, ?, NOW())
                            ");
                            $stmtPayment->execute([
                                $billId,
                                (int)$installment['student_id'],
                                (float)$installment['amount'],
                                $paymentMethod,
                                __tf('keuangan.scholarships.payment_note', ['no' => (int)$installment['installment_no']], 'Pembayaran cicilan termin :no'),
                                $user_id,
                            ]);
                            $paymentRecorded = true;
                        }

                        $stmtRemaining = $pdo->prepare("SELECT COUNT(*) FROM bill_installments WHERE bill_id = ? AND status != 'lunas'");
                        $stmtRemaining->execute([$billId]);
                        if ((int)$stmtRemaining->fetchColumn() === 0) {
                            $pdo->prepare("UPDATE student_bills SET status = 'lunas', paid_at = NOW() WHERE id = ?")->execute([$billId]);
                        }
                        $message = __tf('keuangan.scholarships.msg_installment_paid', ['id' => $inst_id], 'Termin cicilan #:id ditandai lunas.');
                    }
                } else {
                    $message = __t('keuangan.scholarships.err_installment_not_found', 'Termin cicilan tidak ditemukan.');
                    $message_type = 'error';
                }
                $pdo->commit();
                if ($paymentRecorded) {
                    queueStudentFamilyPushNotification(
                        $pdo,
                        (int)$installment['student_id'],
                        __t('keuangan.scholarships.push_title', 'Pembayaran cicilan diterima'),
                        __tf('keuangan.scholarships.push_body', ['no' => (int)$installment['installment_no']], 'Pembayaran cicilan termin :no telah dicatat.'),
                        'keuangan/payments.php'
                    );
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Failed to mark bill installment as paid: ' . $e->getMessage());
                $message = __t('keuangan.scholarships.err_installment_update', 'Gagal memperbarui status pembayaran termin.');
                $message_type = 'error';
            }
        }
    }
}

$isAdminOrStaff = in_array($user_role, ['administrator', 'staf'], true);
$students = $isAdminOrStaff
    ? $pdo->query("SELECT id, name, nisn FROM users WHERE role = 'siswa' AND status = 'aktif' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$unpaidBills = $isAdminOrStaff
    ? $pdo->query("SELECT b.id, b.title, b.amount, u.name AS student_name FROM student_bills b JOIN users u ON b.student_id = u.id WHERE b.status != 'lunas' ORDER BY b.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$whereSch = "";
$schParams = [];
if ($user_role === 'siswa') {
    $whereSch = "WHERE s.student_id = ?";
    $schParams[] = $user_id;
} elseif ($user_role === 'orang_tua') {
    $whereSch = "WHERE s.student_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?)";
    $schParams[] = $user_id;
}
$stmtSch = $pdo->prepare("
    SELECT s.*, u.name AS student_name, u.nisn
    FROM student_scholarships s
    JOIN users u ON s.student_id = u.id
    $whereSch
    ORDER BY s.created_at DESC
");
$stmtSch->execute($schParams);
$scholarships = $stmtSch->fetchAll(PDO::FETCH_ASSOC);

$stmtInst = $pdo->prepare("
    SELECT bi.*, b.title AS bill_title, b.status AS bill_status,
           CASE WHEN b.status = 'lunas' THEN 'lunas' ELSE bi.status END AS display_status,
           u.name AS student_name
    FROM bill_installments bi
    JOIN student_bills b ON bi.bill_id = b.id
    JOIN users u ON bi.student_id = u.id
    " . str_replace('s.student_id', 'bi.student_id', $whereSch) . "
    ORDER BY bi.due_date ASC, bi.installment_no ASC
    LIMIT 50
");
$stmtInst->execute($schParams);
$installments = $stmtInst->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-hand-holding-heart text-purple-400"></i>
            <?= htmlspecialchars(__t('keuangan.scholarships.heading', 'Beasiswa, Subsidi, & Skema Cicilan SPP')) ?>
        </h1>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('keuangan.scholarships.heading_desc', 'Kelola penerima beasiswa prestasi/keringanan biaya serta pemecahan tagihan SPP menjadi termin cicilan bulanan.')) ?></p>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('keuangan.scholarships.form_scholarship_heading', 'Tetapkan Beasiswa / Potongan SPP')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('keuangan.scholarships.select_student', '-- Pilih Siswa --')) ?></option>
                    <?php foreach ($students as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="program_name" required placeholder="<?= htmlspecialchars(__t('keuangan.scholarships.program_placeholder', 'Nama Program (mis. Beasiswa Prestasi / KIP)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-2 gap-3">
                    <select name="discount_type" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                        <option value="percent"><?= htmlspecialchars(__t('keuangan.scholarships.discount_percent', 'Persentase (%)')) ?></option>
                        <option value="fixed"><?= htmlspecialchars(__t('keuangan.scholarships.discount_fixed', 'Nominal Tetap (Rp)')) ?></option>
                    </select>
                    <input type="number" name="discount_value" min="1" required placeholder="<?= htmlspecialchars(__t('keuangan.scholarships.discount_value_placeholder', 'Nilai Potongan'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="add_scholarship" value="1" class="rounded-xl bg-purple-600 hover:bg-purple-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('keuangan.scholarships.btn_save_scholarship', 'Simpan Beasiswa')) ?></button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('keuangan.scholarships.form_installment_heading', 'Buat Skema Cicilan Tagihan')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="bill_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('keuangan.scholarships.select_bill', '-- Pilih Tagihan Belum Lunas --')) ?></option>
                    <?php foreach ($unpaidBills as $ub): ?>
                        <option value="<?= (int)$ub['id'] ?>"><?= htmlspecialchars($ub['student_name'] . ' - ' . $ub['title'] . ' (' . formatRupiah((float)$ub['amount']) . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="number" name="terms" min="2" max="12" value="3" required placeholder="<?= htmlspecialchars(__t('keuangan.scholarships.terms_placeholder', 'Jumlah Termin (2-12 bulan)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <button type="submit" name="create_installment" value="1" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('keuangan.scholarships.btn_generate_installment', 'Generate Cicilan')) ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('keuangan.scholarships.list_heading', 'Daftar Penerima Beasiswa & Keringanan')) ?></h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_student', 'Siswa')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_program', 'Program')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_discount', 'Potongan')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_status', 'Status')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php foreach ($scholarships as $sc): ?>
                    <tr>
                        <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($sc['student_name']) ?></td>
                        <td class="px-4 py-2.5"><?= htmlspecialchars($sc['program_name']) ?></td>
                        <td class="px-4 py-2.5 font-bold text-purple-300"><?= $sc['discount_type'] === 'percent' ? ((float)$sc['discount_value'] . '%') : formatRupiah((float)$sc['discount_value']) ?></td>
                        <td class="px-4 py-2.5"><span class="px-2 py-0.5 rounded bg-emerald-500/20 text-emerald-300 text-[10px] font-bold uppercase"><?= htmlspecialchars($sc['status']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('keuangan.scholarships.schedule_heading', 'Jadwal Termin Cicilan SPP')) ?></h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_student', 'Siswa')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_bill', 'Tagihan')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_installment', 'Termin')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_amount', 'Nominal')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_due', 'Jatuh Tempo')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_status', 'Status')) ?></th>
                        <?php if ($isAdminOrStaff): ?><th class="px-4 py-3"><?= htmlspecialchars(__t('keuangan.scholarships.th_action', 'Aksi')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php if (empty($installments)): ?>
                        <tr><td colspan="<?= $isAdminOrStaff ? 7 : 6 ?>" class="px-4 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('keuangan.scholarships.empty_installments', 'Belum ada jadwal cicilan SPP.')) ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($installments as $in): ?>
                        <tr>
                            <?php $installmentStatus = $in['display_status'] ?? $in['status'] ?? 'belum_bayar'; ?>
                            <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($in['student_name']) ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($in['bill_title']) ?></td>
                            <td class="px-4 py-2.5 font-mono"><?= htmlspecialchars(__tf('keuangan.scholarships.installment_no', ['no' => (int)$in['installment_no']], 'Ke-:no')) ?></td>
                            <td class="px-4 py-2.5 font-bold text-cyan-300"><?= formatRupiah((float)$in['amount']) ?></td>
                            <td class="px-4 py-2.5 font-mono text-slate-400"><?= htmlspecialchars($in['due_date']) ?></td>
                            <td class="px-4 py-2.5">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $installmentStatus === 'lunas' ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/20 text-amber-300' ?>">
                                    <?= htmlspecialchars($installmentStatus) ?>
                                </span>
                            </td>
                            <?php if ($isAdminOrStaff): ?>
                            <td class="px-4 py-2.5">
                                <?php if ($installmentStatus !== 'lunas'): ?>
                                <form method="POST" class="inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="installment_id" value="<?= (int)$in['id'] ?>">
                                    <select name="payment_method" required class="rounded border border-white/10 bg-slate-950 px-1.5 py-1 text-[10px] text-slate-200">
                                        <option value="tunai"><?= htmlspecialchars(__t('keuangan.scholarships.method_cash', 'Tunai')) ?></option>
                                        <option value="transfer_bank"><?= htmlspecialchars(__t('keuangan.scholarships.method_transfer', 'Transfer')) ?></option>
                                        <option value="qris"><?= htmlspecialchars(__t('keuangan.scholarships.method_qris', 'QRIS')) ?></option>
                                    </select>
                                    <button type="submit" name="pay_installment" value="1" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-2.5 py-1 text-[10px] font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('keuangan.scholarships.btn_mark_paid', 'Tandai Lunas')) ?></button>
                                </form>
                                <?php else: ?>
                                    <span class="text-[10px] text-slate-500"><?= htmlspecialchars(__t('keuangan.scholarships.done', 'Selesai')) ?></span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
