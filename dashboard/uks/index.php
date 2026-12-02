<?php
/**
 * Modul UKS (Usaha Kesehatan Sekolah) - Rekam Medis, Kunjungan, & Stok Obat
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'staf', 'guru', 'siswa', 'orang_tua']);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('uks');
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($user_role, ['administrator', 'staf', 'guru'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } else {
        if (isset($_POST['save_visit'])) {
            $sid = (int)($_POST['student_id'] ?? 0);
            $complaint = trim($_POST['complaint'] ?? '');
            $diagnosis = trim($_POST['diagnosis'] ?? '');
            $treatment = trim($_POST['treatment'] ?? '');
            $med = trim($_POST['medicine_given'] ?? '');
            $status = in_array($_POST['status'] ?? '', ['ditangani', 'istirahat', 'pulang', 'rujuk_puskesmas'], true) ? $_POST['status'] : 'ditangani';
            if ($sid > 0 && $complaint !== '') {
                $pdo->prepare("INSERT INTO uks_visits (student_id, complaint, diagnosis, treatment, medicine_given, status, officer_id) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$sid, $complaint, $diagnosis, $treatment, $med, $status, $user_id]);
                $message = 'Kunjungan UKS berhasil dicatat.';
            }
        } elseif (isset($_POST['save_medicine'])) {
            $name = trim($_POST['name'] ?? '');
            $cat = trim($_POST['category'] ?? 'Obat Umum');
            $stock = max(0, (int)($_POST['stock'] ?? 0));
            $unit = trim($_POST['unit'] ?? 'Strip');
            $exp = $_POST['expired_date'] ?: null;
            if ($name !== '') {
                $pdo->prepare("INSERT INTO uks_medicines (name, category, stock, unit, expired_date) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$name, $cat, $stock, $unit, $exp]);
                $message = 'Stok obat UKS berhasil ditambahkan.';
            }
        } elseif (isset($_POST['save_health_record'])) {
            $sid = (int)($_POST['student_id'] ?? 0);
            $blood = trim($_POST['blood_type'] ?? '');
            $allergy = trim($_POST['allergies'] ?? '');
            $chronic = trim($_POST['chronic_conditions'] ?? '');
            $emerg = trim($_POST['emergency_contact'] ?? '');
            if ($sid > 0) {
                $pdo->prepare("INSERT INTO uks_health_records (student_id, blood_type, allergies, chronic_conditions, emergency_contact) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE blood_type=VALUES(blood_type), allergies=VALUES(allergies), chronic_conditions=VALUES(chronic_conditions), emergency_contact=VALUES(emergency_contact)")
                    ->execute([$sid, $blood, $allergy, $chronic, $emerg]);
                $message = 'Rekam medis siswa berhasil diperbarui.';
            }
        }
    }
}

$students = in_array($user_role, ['administrator', 'staf', 'guru'], true)
    ? $pdo->query("SELECT id, name, nisn FROM users WHERE role = 'siswa' AND status = 'aktif' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$visitParams = [];
if ($user_role === 'siswa') {
    $whereVisits = "WHERE v.student_id = ?";
    $visitParams[] = $user_id;
} elseif ($user_role === 'orang_tua') {
    $whereVisits = "WHERE v.student_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?)";
    $visitParams[] = $user_id;
} else {
    $whereVisits = "";
}
$stmtVisits = $pdo->prepare("
    SELECT v.*, u.name AS student_name, o.name AS officer_name
    FROM uks_visits v
    JOIN users u ON v.student_id = u.id
    LEFT JOIN users o ON v.officer_id = o.id
    $whereVisits
    ORDER BY v.visit_date DESC LIMIT 30
");
$stmtVisits->execute($visitParams);
$visits = $stmtVisits->fetchAll(PDO::FETCH_ASSOC);
$medicines = $pdo->query("SELECT * FROM uks_medicines ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-kit-medical text-rose-400"></i>
            UKS & Rekam Medis Siswa
        </h1>
        <p class="text-xs text-slate-400 mt-1">Pencatatan kunjungan pasien UKS, riwayat alergi/golongan darah siswa, serta inventaris stok obat P3K.</p>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf', 'guru'], true)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3">Catat Kunjungan UKS</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value="">-- Pilih Siswa --</option>
                    <?php foreach ($students as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="complaint" required placeholder="Keluhan (mis. Pusing, Demam, Luka ringan)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-2 gap-3">
                    <input type="text" name="medicine_given" placeholder="Obat / Tindakan" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <select name="status" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                        <option value="ditangani">Ditangani & Kembali ke Kelas</option>
                        <option value="istirahat">Istirahat di UKS</option>
                        <option value="pulang">Dipulangkan (Izin Sakit)</option>
                        <option value="rujuk_puskesmas">Rujuk Puskesmas / RS</option>
                    </select>
                </div>
                <button type="submit" name="save_visit" value="1" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2 text-xs font-bold text-white cursor-pointer">Simpan Kunjungan</button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3">Tambah Stok Obat P3K</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <input type="text" name="name" required placeholder="Nama Obat (mis. Paracetamol 500mg)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-3 gap-3">
                    <input type="number" name="stock" min="1" value="10" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white" placeholder="Stok">
                    <input type="text" name="unit" value="Strip" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white" placeholder="Satuan">
                    <input type="date" name="expired_date" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="save_medicine" value="1" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white cursor-pointer">Tambah Obat</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
            <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white">Riwayat Kunjungan UKS</h3></div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                        <tr><th class="px-4 py-3">Waktu</th><th class="px-4 py-3">Siswa</th><th class="px-4 py-3">Keluhan</th><th class="px-4 py-3">Tindakan/Obat</th><th class="px-4 py-3">Status</th></tr>
                    </thead>
                    <tbody class="divide-y divide-white/5 text-slate-200">
                        <?php foreach ($visits as $v): ?>
                        <tr>
                            <td class="px-4 py-2.5 font-mono text-[11px] text-slate-400"><?= date('d/m H:i', strtotime($v['visit_date'])) ?></td>
                            <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($v['student_name']) ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($v['complaint']) ?></td>
                            <td class="px-4 py-2.5 text-slate-400"><?= htmlspecialchars($v['medicine_given'] ?: '-') ?></td>
                            <td class="px-4 py-2.5"><span class="px-2 py-0.5 rounded bg-rose-500/20 text-rose-300 text-[10px] font-bold uppercase"><?= htmlspecialchars($v['status']) ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
            <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white">Stok Obat UKS</h3></div>
            <div class="p-4 space-y-2.5 text-xs">
                <?php foreach ($medicines as $m): ?>
                <div class="flex items-center justify-between rounded-xl bg-slate-950/60 px-3 py-2 border border-white/5">
                    <div>
                        <p class="font-semibold text-white"><?= htmlspecialchars($m['name']) ?></p>
                        <p class="text-[10px] text-slate-500">Exp: <?= htmlspecialchars($m['expired_date'] ?: '-') ?></p>
                    </div>
                    <span class="font-mono font-bold text-emerald-400"><?= (int)$m['stock'] . ' ' . htmlspecialchars($m['unit']) ?></span>
                </div>
                <?php endforeach; ?>
                <?php if (empty($medicines)): ?><p class="text-slate-500 text-center py-4">Belum ada data obat.</p><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
