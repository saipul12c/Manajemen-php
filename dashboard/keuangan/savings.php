<?php
/**
 * Tabungan Siswa & Dompet Digital Cashless (Kantin / Koperasi)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'staf', 'siswa', 'orang_tua']);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('savings');
$message = '';
$message_type = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tx_submit']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid.';
        $message_type = 'error';
    } else {
    $student_id = (int)($_POST['student_id'] ?? 0);
    $tx_type = in_array($_POST['tx_type'] ?? '', ['setor', 'tarik', 'kantin', 'koperasi'], true) ? $_POST['tx_type'] : 'setor';
    $amount = max(0, (float)($_POST['amount'] ?? 0));
    $desc = trim($_POST['description'] ?? '');

    if ($student_id > 0 && $amount > 0) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT IGNORE INTO student_savings_accounts (student_id, balance) VALUES (?, 0.00)")->execute([$student_id]);
            $stmtBal = $pdo->prepare("SELECT balance FROM student_savings_accounts WHERE student_id = ? FOR UPDATE");
            $stmtBal->execute([$student_id]);
            $currentBal = (float)$stmtBal->fetchColumn();

            if ($tx_type !== 'setor' && $currentBal < $amount) {
                $pdo->rollBack();
                $message = 'Saldo tabungan siswa tidak mencukupi untuk transaksi ini.';
                $message_type = 'error';
            } else {
                $newBal = ($tx_type === 'setor') ? ($currentBal + $amount) : ($currentBal - $amount);
                $pdo->prepare("UPDATE student_savings_accounts SET balance = ? WHERE student_id = ?")->execute([$newBal, $student_id]);
                $pdo->prepare("INSERT INTO student_savings_transactions (student_id, tx_type, amount, balance_after, description, officer_id) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$student_id, $tx_type, $amount, $newBal, $desc ?: ucfirst($tx_type) . ' Tunai/Cashless', $user_id]);
                $pdo->commit();
                $message = 'Transaksi berhasil dicatat. Saldo akhir: ' . formatRupiah($newBal);
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = 'Gagal memproses transaksi.';
            $message_type = 'error';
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
                Tabungan Siswa & Dompet Digital (Cashless)
            </h1>
            <p class="text-xs text-slate-400 mt-1">Pencatatan setor/tarik tabungan siswa serta transaksi non-tunai kantin & koperasi sekolah.</p>
        </div>
        <?php if ($user_role === 'siswa'): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-5 py-3 text-right">
            <span class="text-[10px] uppercase tracking-wider text-emerald-300 font-bold block">Saldo Anda</span>
            <span class="text-lg font-extrabold text-white"><?= formatRupiah($myBalance) ?></span>
        </div>
        <?php endif; ?>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <h3 class="text-sm font-bold text-white mb-4">Catat Transaksi Tabungan / Cashless</h3>
        <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <?= csrfField() ?>
            <select name="student_id" required class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value="">-- Pilih Siswa --</option>
                <?php foreach ($students as $st): ?>
                    <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name'] . ' (' . ($st['nisn'] ?? '-') . ')') ?></option>
                <?php endforeach; ?>
            </select>
            <select name="tx_type" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value="setor">Setor Tabungan (+)</option>
                <option value="tarik">Tarik Tunai (-)</option>
                <option value="kantin">Belanja Kantin Cashless (-)</option>
                <option value="koperasi">Belanja Koperasi (-)</option>
            </select>
            <input type="number" name="amount" min="500" step="500" required placeholder="Nominal (Rp)" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="text" name="description" placeholder="Keterangan (opsional)" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <button type="submit" name="tx_submit" value="1" class="sm:col-span-2 lg:col-span-4 rounded-xl bg-emerald-600 hover:bg-emerald-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-check mr-1.5"></i> Proses Transaksi
            </button>
        </form>
    </div>
    <?php endif; ?>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white">Riwayat Mutasi Tabungan</h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3">Waktu</th>
                        <th class="px-4 py-3">Siswa</th>
                        <th class="px-4 py-3">Jenis</th>
                        <th class="px-4 py-3">Nominal</th>
                        <th class="px-4 py-3">Saldo Akhir</th>
                        <th class="px-4 py-3">Keterangan</th>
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
