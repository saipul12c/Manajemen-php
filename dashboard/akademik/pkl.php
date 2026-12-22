<?php
/**
 * Manajemen PKL / Prakerin SMK (DUDI, Penempatan, Jurnal Harian, Penilaian)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('pkl');
$message = '';

// Tambah DUDI (Admin/Staf/Guru)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_company']) && in_array($user_role, ['administrator', 'staf', 'guru'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('akademik.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
    } else {
        $name = trim($_POST['name'] ?? '');
        $sector = trim($_POST['sector'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $cp = trim($_POST['contact_person'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $quota = max(1, (int)($_POST['quota'] ?? 5));
        if ($name !== '') {
            $pdo->prepare("INSERT INTO pkl_companies (name, sector, address, contact_person, phone, quota) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$name, $sector, $address, $cp, $phone, $quota]);
            $message = __t('akademik.pkl.mitra_dudi_industri_berhasil_ditambahkan', 'Mitra DUDI/Industri berhasil ditambahkan.');
        }
    }
}

// Penempatan Siswa PKL (Admin/Staf/Guru)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_pkl']) && in_array($user_role, ['administrator', 'staf', 'guru'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('akademik.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
    } else {
        $student_id = (int)($_POST['student_id'] ?? 0);
        $company_id = (int)($_POST['company_id'] ?? 0);
        $mentor = trim($_POST['mentor_name'] ?? '');
        $start = $_POST['start_date'] ?? date('Y-m-d');
        $end = $_POST['end_date'] ?? date('Y-m-d', strtotime('+3 months'));
        if ($student_id > 0 && $company_id > 0) {
            $pdo->prepare("INSERT INTO pkl_placements (student_id, company_id, supervisor_id, mentor_name, start_date, end_date, status) VALUES (?, ?, ?, ?, ?, ?, 'aktif')")
                ->execute([$student_id, $company_id, $user_id, $mentor, $start, $end]);
            $message = __t('akademik.pkl.penempatan_pkl_siswa_berhasil_disimpan', 'Penempatan PKL siswa berhasil disimpan.');
        }
    }
}

// Input Jurnal Harian PKL (Siswa)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_journal']) && $user_role === 'siswa') {
    if (!validateCsrfToken()) {
        $message = __t('akademik.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
    } else {
        $placement_id = (int)($_POST['placement_id'] ?? 0);
        $log_date = $_POST['log_date'] ?? date('Y-m-d');
        $activity = trim($_POST['activity'] ?? '');
        $competency = trim($_POST['competency'] ?? '');
        if ($placement_id > 0 && $activity !== '') {
            $stmtChkPlacement = $pdo->prepare("SELECT id FROM pkl_placements WHERE id = ? AND student_id = ? LIMIT 1");
            $stmtChkPlacement->execute([$placement_id, $user_id]);
            if ($stmtChkPlacement->fetchColumn()) {
                $pdo->prepare("INSERT INTO pkl_journals (placement_id, student_id, log_date, activity, competency) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$placement_id, $user_id, $log_date, $activity, $competency]);
                $message = __t('akademik.pkl.jurnal_kegiatan_pkl_berhasil_dikirim', 'Jurnal kegiatan PKL berhasil dikirim.');
            } else {
                $message = __t('akademik.pkl.penempatan_pkl_tidak_valid_atau_bukan', 'Penempatan PKL tidak valid atau bukan milik Anda.');
            }
        }
    }
}

// Validasi Jurnal / Nilai Akhir (Guru/Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['grade_pkl']) && in_array($user_role, ['administrator', 'guru'], true)) {
    if (!validateCsrfToken()) {
        $message = __t('akademik.common.token_keamanan_tidak_valid_silakan_muat', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
    } else {
        $pid = (int)($_POST['placement_id'] ?? 0);
        $score = (float)($_POST['final_score'] ?? 0);
        $notes = trim($_POST['evaluation_notes'] ?? '');
        if ($pid > 0) {
            $pdo->prepare("UPDATE pkl_placements SET final_score = ?, evaluation_notes = ?, status = 'selesai' WHERE id = ?")
                ->execute([$score, $notes, $pid]);
            $message = __t('akademik.pkl.nilai_akhir_pkl_berhasil_disimpan', 'Nilai akhir PKL berhasil disimpan.');
        }
    }
}

$companies = $pdo->query("SELECT * FROM pkl_companies ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$students = $pdo->query("SELECT id, name, nisn FROM users WHERE role = 'siswa' AND status = 'aktif' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

$wherePlacement = $user_role === 'siswa' ? "WHERE p.student_id = $user_id" : "";
$placements = $pdo->query("
    SELECT p.*, u.name AS student_name, u.nisn, c.name AS company_name, s.name AS supervisor_name
    FROM pkl_placements p
    JOIN users u ON p.student_id = u.id
    JOIN pkl_companies c ON p.company_id = c.id
    LEFT JOIN users s ON p.supervisor_id = s.id
    $wherePlacement
    ORDER BY p.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$journals = $pdo->query("
    SELECT j.*, u.name AS student_name, c.name AS company_name
    FROM pkl_journals j
    JOIN pkl_placements p ON j.placement_id = p.id
    JOIN users u ON j.student_id = u.id
    JOIN pkl_companies c ON p.company_id = c.id
    " . ($user_role === 'siswa' ? "WHERE j.student_id = $user_id" : "") . "
    ORDER BY j.log_date DESC LIMIT 25
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-industry text-amber-400"></i>
            <?= htmlspecialchars(__t('akademik.pkl.manajemen_pkl_prakerin_dudi_jurnal_siswa', 'Manajemen PKL / Prakerin (DUDI & Jurnal Siswa)')) ?>
        </h1>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('akademik.pkl.kelola_mitra_dunia_usaha_industri_dudi', 'Kelola mitra Dunia Usaha & Industri (DUDI), penempatan siswa prakerin, jurnal harian, dan nilai akhir industri.')) ?></p>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf', 'guru'], true)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('akademik.pkl.tambah_mitra_dudi_industri', 'Tambah Mitra DUDI / Industri')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('akademik.pkl.nama_perusahaan_instansi', 'Nama Perusahaan / Instansi'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-2 gap-3">
                    <input type="text" name="sector" placeholder="<?= htmlspecialchars(__t('akademik.pkl.bidang_mis_it_otomotif', 'Bidang (mis. IT / Otomotif)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="number" name="quota" value="5" min="1" placeholder="<?= htmlspecialchars(__t('akademik.pkl.kuota', 'Kuota'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <input type="text" name="contact_person" placeholder="<?= htmlspecialchars(__t('akademik.pkl.nama_pic_pembimbing', 'Nama PIC / Pembimbing'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="text" name="phone" placeholder="<?= htmlspecialchars(__t('akademik.pkl.no_telepon', 'No. Telepon'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <input type="text" name="address" placeholder="<?= htmlspecialchars(__t('akademik.pkl.alamat_lengkap', 'Alamat Lengkap'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <button type="submit" name="add_company" value="1" class="rounded-xl bg-amber-600 hover:bg-amber-500 px-4 py-2 text-xs font-bold text-white transition cursor-pointer"><?= htmlspecialchars(__t('akademik.pkl.simpan_dudi', 'Simpan DUDI')) ?></button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('akademik.pkl.penempatan_siswa_pkl', 'Penempatan Siswa PKL')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('akademik.pkl.pilih_siswa', '-- Pilih Siswa --')) ?></option>
                    <?php foreach ($students as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= htmlspecialchars($st['name'] . ' (' . ($st['nisn'] ?? '-') . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="company_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('akademik.pkl.pilih_mitra_dudi', '-- Pilih Mitra DUDI --')) ?></option>
                    <?php foreach ($companies as $co): ?>
                        <option value="<?= (int)$co['id'] ?>"><?= htmlspecialchars($co['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="mentor_name" placeholder="<?= htmlspecialchars(__t('akademik.pkl.nama_pembimbing_lapangan_dudi', 'Nama Pembimbing Lapangan (DUDI)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-2 gap-3">
                    <input type="date" name="start_date" value="<?= date('Y-m-d') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="date" name="end_date" value="<?= date('Y-m-d', strtotime('+3 months')) ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="assign_pkl" value="1" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-bold text-white transition cursor-pointer"><?= htmlspecialchars(__t('akademik.pkl.tempatkan_siswa', 'Tempatkan Siswa')) ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($user_role === 'siswa' && !empty($placements)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('akademik.pkl.isi_jurnal_harian_pkl', 'Isi Jurnal Harian PKL')) ?></h3>
        <form method="POST" class="space-y-3">
            <?= csrfField() ?>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <select name="placement_id" required class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <?php foreach ($placements as $pl): ?>
                        <option value="<?= (int)$pl['id'] ?>"><?= htmlspecialchars($pl['company_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="date" name="log_date" value="<?= date('Y-m-d') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <input type="text" name="competency" placeholder="<?= htmlspecialchars(__t('akademik.common.kompetensi_divisi', 'Kompetensi / Divisi'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
            </div>
            <textarea name="activity" rows="2" required placeholder="<?= htmlspecialchars(__t('akademik.pkl.uraian_kegiatan_pkl_hari_ini', 'Uraian kegiatan PKL hari ini...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white"></textarea>
            <button type="submit" name="add_journal" value="1" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white transition cursor-pointer"><?= htmlspecialchars(__t('akademik.pkl.kirim_jurnal', 'Kirim Jurnal')) ?></button>
        </form>
    </div>
    <?php endif; ?>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('akademik.pkl.daftar_penempatan_pkl', 'Daftar Penempatan PKL')) ?></h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.common.mitra_dudi', 'Mitra DUDI')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.pkl.periode', 'Periode')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('status', 'Status')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.common.nilai', 'Nilai')) ?></th>
                        <?php if (in_array($user_role, ['administrator', 'guru'], true)): ?><th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.pkl.input_nilai', 'Input Nilai')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php foreach ($placements as $pl): ?>
                    <tr>
                        <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($pl['student_name']) ?></td>
                        <td class="px-4 py-2.5"><?= htmlspecialchars($pl['company_name']) ?></td>
                        <td class="px-4 py-2.5 font-mono text-[11px]"><?= htmlspecialchars($pl['start_date'] . ' s/d ' . $pl['end_date']) ?></td>
                        <td class="px-4 py-2.5"><span class="px-2 py-0.5 rounded bg-blue-500/20 text-blue-300 text-[10px] font-bold uppercase"><?= htmlspecialchars($pl['status']) ?></span></td>
                        <td class="px-4 py-2.5 font-bold text-emerald-400"><?= $pl['final_score'] !== null ? number_format((float)$pl['final_score'], 1) : '-' ?></td>
                        <?php if (in_array($user_role, ['administrator', 'guru'], true)): ?>
                        <td class="px-4 py-2.5">
                            <form method="POST" class="flex items-center gap-1.5">
                                <?= csrfField() ?>
                                <input type="hidden" name="placement_id" value="<?= (int)$pl['id'] ?>">
                                <input type="number" name="final_score" step="0.5" min="0" max="100" value="<?= htmlspecialchars((string)($pl['final_score'] ?? '')) ?>" placeholder="0-100" class="w-16 rounded-lg border border-white/10 bg-slate-950 px-2 py-1 text-xs text-white">
                                <button type="submit" name="grade_pkl" value="1" class="rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('save', 'Simpan')) ?></button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10"><h3 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('akademik.pkl.jurnal_harian_kegiatan_pkl', 'Jurnal Harian Kegiatan PKL')) ?></h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('home.modal_date', 'Tanggal')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('role.siswa', 'Siswa')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.common.mitra_dudi', 'Mitra DUDI')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.common.kompetensi_divisi', 'Kompetensi / Divisi')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('akademik.pkl.uraian_kegiatan', 'Uraian Kegiatan')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php if (empty($journals)): ?>
                        <tr><td colspan="5" class="px-4 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('akademik.pkl.belum_ada_jurnal_kegiatan_pkl', 'Belum ada jurnal kegiatan PKL.')) ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($journals as $jn): ?>
                        <tr>
                            <td class="px-4 py-2.5 font-mono text-[11px] whitespace-nowrap"><?= htmlspecialchars($jn['log_date']) ?></td>
                            <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($jn['student_name']) ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($jn['company_name']) ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($jn['competency'] ?: '-') ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($jn['activity']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
