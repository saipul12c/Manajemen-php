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
        $message = __t('uks.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
    } else {
        if (isset($_POST['save_visit'])) {
            $sid = (int)($_POST['student_id'] ?? 0);
            $complaint = trim($_POST['complaint'] ?? '');
            $diagnosis = trim($_POST['diagnosis'] ?? '');
            $treatment = trim($_POST['treatment'] ?? '');
            $med = trim($_POST['medicine_given'] ?? '');
            $medId = (int)($_POST['medicine_id'] ?? 0);
            $status = in_array($_POST['status'] ?? '', ['ditangani', 'istirahat', 'pulang', 'rujuk_puskesmas'], true) ? $_POST['status'] : 'ditangani';
            if ($sid > 0 && $complaint !== '') {
                if ($medId > 0) {
                    $stmtMed = $pdo->prepare("SELECT name, stock FROM uks_medicines WHERE id = ? LIMIT 1");
                    $stmtMed->execute([$medId]);
                    if ($medRow = $stmtMed->fetch(PDO::FETCH_ASSOC)) {
                        if ($med === '') {
                            $med = $medRow['name'];
                        }
                        if ((int)$medRow['stock'] > 0) {
                            $pdo->prepare("UPDATE uks_medicines SET stock = stock - 1 WHERE id = ? AND stock > 0")->execute([$medId]);
                        }
                    }
                }
                $pdo->prepare("INSERT INTO uks_visits (student_id, complaint, diagnosis, treatment, medicine_given, status, officer_id) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$sid, $complaint, $diagnosis, $treatment, $med, $status, $user_id]);
                $message = __t('uks.index.visit_saved', 'Kunjungan UKS berhasil dicatat.');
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
                $message = __t('uks.index.medicine_saved', 'Stok obat UKS berhasil ditambahkan.');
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
                $message = __t('uks.index.health_saved', 'Rekam medis siswa berhasil diperbarui.');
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

$stmtHr = $pdo->prepare("
    SELECT hr.*, u.name AS student_name, u.nisn
    FROM uks_health_records hr
    JOIN users u ON hr.student_id = u.id
    " . str_replace('v.student_id', 'hr.student_id', $whereVisits) . "
    ORDER BY u.name ASC LIMIT 50
");
$stmtHr->execute($visitParams);
$healthRecords = $stmtHr->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-kit-medical text-rose-400"></i>
            <?= htmlspecialchars(__t('uks.index.title', 'UKS & Rekam Medis Siswa')) ?>
        </h1>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('uks.index.subtitle', 'Pencatatan kunjungan pasien UKS, riwayat alergi/golongan darah siswa, serta inventaris stok obat P3K.')) ?></p>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf', 'guru'], true)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('uks.index.visit_form_title', 'Catat Kunjungan UKS')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('uks.index.select_student', '-- Pilih Siswa --')) ?></option>
                    <?php foreach ($students as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="complaint" required placeholder="<?= htmlspecialchars(__t('uks.index.complaint_placeholder', 'Keluhan (mis. Pusing, Demam, Luka ringan)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <select name="medicine_id" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                        <option value=""><?= htmlspecialchars(__t('uks.index.medicine_optional', '-- Ambil dari Stok Obat (Opsional) --')) ?></option>
                        <?php foreach ($medicines as $m): ?>
                            <?php if ((int)$m['stock'] > 0): ?>
                                <option value="<?= (int)$m['id'] ?>"><?= htmlspecialchars($m['name'] . ' (' . (int)$m['stock'] . ' ' . $m['unit'] . ')') ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" name="medicine_given" placeholder="<?= htmlspecialchars(__t('uks.index.medicine_placeholder', 'Obat / Tindakan'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <select name="status" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                        <option value="ditangani"><?= htmlspecialchars(__t('uks.index.status_treated', 'Ditangani & Kembali ke Kelas')) ?></option>
                        <option value="istirahat"><?= htmlspecialchars(__t('uks.index.status_rest', 'Istirahat di UKS')) ?></option>
                        <option value="pulang"><?= htmlspecialchars(__t('uks.index.status_home', 'Dipulangkan (Izin Sakit)')) ?></option>
                        <option value="rujuk_puskesmas"><?= htmlspecialchars(__t('uks.index.status_referral', 'Rujuk Puskesmas / RS')) ?></option>
                    </select>
                </div>
                <button type="submit" name="save_visit" value="1" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('uks.index.save_visit', 'Simpan Kunjungan')) ?></button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('uks.index.medicine_form_title', 'Tambah Stok Obat P3K')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('uks.index.medicine_name_placeholder', 'Nama Obat (mis. Paracetamol 500mg)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-3 gap-3">
                    <input type="number" name="stock" min="1" value="10" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white" placeholder="<?= htmlspecialchars(__t('uks.index.stock_placeholder', 'Stok'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="text" name="unit" value="Strip" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white" placeholder="<?= htmlspecialchars(__t('uks.index.unit_placeholder', 'Satuan'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="date" name="expired_date" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="save_medicine" value="1" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('uks.index.add_medicine', 'Tambah Obat')) ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
            <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('uks.index.visit_history', 'Riwayat Kunjungan UKS')) ?></h3></div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                        <tr><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_time', 'Waktu')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_student', 'Siswa')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_complaint', 'Keluhan')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_action', 'Tindakan/Obat')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_status', 'Status')) ?></th></tr>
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
            <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('uks.index.medicine_stock', 'Stok Obat UKS')) ?></h3></div>
            <div class="p-4 space-y-2.5 text-xs">
                <?php foreach ($medicines as $m): ?>
                <div class="flex items-center justify-between rounded-xl bg-slate-950/60 px-3 py-2 border border-white/5">
                    <div>
                        <p class="font-semibold text-white"><?= htmlspecialchars($m['name']) ?></p>
                        <p class="text-[10px] text-slate-500"><?= htmlspecialchars(__t('uks.index.exp', 'Exp')) ?>: <?= htmlspecialchars($m['expired_date'] ?: '-') ?></p>
                    </div>
                    <span class="font-mono font-bold text-emerald-400"><?= (int)$m['stock'] . ' ' . htmlspecialchars($m['unit']) ?></span>
                </div>
                <?php endforeach; ?>
                <?php if (empty($medicines)): ?><p class="text-slate-500 text-center py-4"><?= htmlspecialchars(__t('uks.index.no_medicines', 'Belum ada data obat.')) ?></p><?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf', 'guru'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('uks.index.health_form_title', 'Perbarui Rekam Medis & Alergi Siswa')) ?></h3>
        <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <?= csrfField() ?>
            <select name="student_id" required class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <option value=""><?= htmlspecialchars(__t('uks.index.select_student', '-- Pilih Siswa --')) ?></option>
                <?php foreach ($students as $st): ?>
                    <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="blood_type" placeholder="<?= htmlspecialchars(__t('uks.index.blood_placeholder', 'Gol. Darah (A/B/AB/O)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
            <input type="text" name="allergies" placeholder="<?= htmlspecialchars(__t('uks.index.allergy_placeholder', 'Riwayat Alergi'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
            <input type="text" name="chronic_conditions" placeholder="<?= htmlspecialchars(__t('uks.index.chronic_placeholder', 'Kondisi Kronis (Asma, dll)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
            <div class="flex gap-2">
                <input type="text" name="emergency_contact" placeholder="<?= htmlspecialchars(__t('uks.index.emergency_placeholder', 'Kontak Darurat'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <button type="submit" name="save_health_record" value="1" class="shrink-0 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('uks.index.save', 'Simpan')) ?></button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('uks.index.health_records', 'Rekam Medis & Alergi Siswa')) ?></h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_student', 'Siswa')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_blood', 'Gol. Darah')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_allergy', 'Alergi')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_chronic', 'Kondisi Kronis')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('uks.index.th_emergency', 'Kontak Darurat')) ?></th></tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php if (empty($healthRecords)): ?>
                        <tr><td colspan="5" class="px-4 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('uks.index.no_health_records', 'Belum ada data rekam medis siswa.')) ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($healthRecords as $hr): ?>
                        <tr>
                            <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($hr['student_name']) ?></td>
                            <td class="px-4 py-2.5 font-mono text-rose-300"><?= htmlspecialchars($hr['blood_type'] ?: '-') ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($hr['allergies'] ?: '-') ?></td>
                            <td class="px-4 py-2.5 text-slate-400"><?= htmlspecialchars($hr['chronic_conditions'] ?: '-') ?></td>
                            <td class="px-4 py-2.5 font-mono text-slate-300"><?= htmlspecialchars($hr['emergency_contact'] ?: '-') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
