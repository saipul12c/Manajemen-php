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
$page_title = __t('scholarships');
$message = '';

// Tambah Beasiswa / Potongan SPP (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_scholarship']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid.';
    } else {
    $student_id = (int)($_POST['student_id'] ?? 0);
    $program = trim($_POST['program_name'] ?? '');
    $dtype = $_POST['discount_type'] === 'fixed' ? 'fixed' : 'percent';
    $dval = max(0, (float)($_POST['discount_value'] ?? 0));
    $notes = trim($_POST['notes'] ?? '');
    if ($student_id > 0 && $program !== '') {
        $pdo->prepare("INSERT INTO student_scholarships (student_id, program_name, discount_type, discount_value, status, notes, approved_by) VALUES (?, ?, ?, ?, 'aktif', ?, ?)")
            ->execute([$student_id, $program, $dtype, $dval, $notes, $user_id]);
        $message = 'Program beasiswa/keringanan SPP berhasil ditetapkan.';
    }
    }
}

// Buat Skema Cicilan untuk Tagihan Tertentu (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_installment']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid.';
    } else {
    $bill_id = (int)($_POST['bill_id'] ?? 0);
    $terms = max(2, min(12, (int)($_POST['terms'] ?? 3)));

    $stmtB = $pdo->prepare("SELECT id, student_id, amount FROM student_bills WHERE id = ? AND status != 'lunas' LIMIT 1");
    $stmtB->execute([$bill_id]);
    $bill = $stmtB->fetch(PDO::FETCH_ASSOC);
    if ($bill) {
        $perTerm = round((float)$bill['amount'] / $terms, 2);
        $stmtIns = $pdo->prepare("INSERT INTO bill_installments (bill_id, student_id, installment_no, amount, due_date) VALUES (?, ?, ?, ?, ?)");
        for ($i = 1; $i <= $terms; $i++) {
            $due = date('Y-m-d', strtotime("+$i month"));
            $stmtIns->execute([$bill['id'], $bill['student_id'], $i, $perTerm, $due]);
        }
        $message = "Skema cicilan $terms termin berhasil dibuat untuk tagihan #{$bill['id']}.";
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

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-hand-holding-heart text-purple-400"></i>
            Beasiswa, Subsidi, & Skema Cicilan SPP
        </h1>
        <p class="text-xs text-slate-400 mt-1">Kelola penerima beasiswa prestasi/keringanan biaya serta pemecahan tagihan SPP menjadi termin cicilan bulanan.</p>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3">Tetapkan Beasiswa / Potongan SPP</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value="">-- Pilih Siswa --</option>
                    <?php foreach ($students as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="program_name" required placeholder="Nama Program (mis. Beasiswa Prestasi / KIP)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-2 gap-3">
                    <select name="discount_type" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                        <option value="percent">Persentase (%)</option>
                        <option value="fixed">Nominal Tetap (Rp)</option>
                    </select>
                    <input type="number" name="discount_value" min="1" required placeholder="Nilai Potongan" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="add_scholarship" value="1" class="rounded-xl bg-purple-600 hover:bg-purple-500 px-4 py-2 text-xs font-bold text-white cursor-pointer">Simpan Beasiswa</button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3">Buat Skema Cicilan Tagihan</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="bill_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value="">-- Pilih Tagihan Belum Lunas --</option>
                    <?php foreach ($unpaidBills as $ub): ?>
                        <option value="<?= (int)$ub['id'] ?>"><?= htmlspecialchars($ub['student_name'] . ' - ' . $ub['title'] . ' (' . formatRupiah((float)$ub['amount']) . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="number" name="terms" min="2" max="12" value="3" required placeholder="Jumlah Termin (2-12 bulan)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <button type="submit" name="create_installment" value="1" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-bold text-white cursor-pointer">Generate Cicilan</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white">Daftar Penerima Beasiswa & Keringanan</h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3">Siswa</th>
                        <th class="px-4 py-3">Program</th>
                        <th class="px-4 py-3">Potongan</th>
                        <th class="px-4 py-3">Status</th>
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
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
