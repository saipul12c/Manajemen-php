<?php
/**
 * Buku Klapper Kesiswaan (Indeks Alfabetis Peserta Didik A-Z)
 * Standar Tata Usaha & Kesiswaan Sekolah - Manajemen-PHP
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['administrator', 'staf']);
requireStaffCapability('students.manage');

$school_info = getSchoolSettings($pdo);
$page_title  = __t('klapper.page_title');

// Parameter Filter
$letter_filter = strtoupper(trim($_GET['letter'] ?? ''));
if ($letter_filter !== '' && !preg_match('/^[A-Z]$/', $letter_filter)) {
    $letter_filter = '';
}
$class_filter  = (int)($_GET['class_id'] ?? 0);
$search        = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status'] ?? 'aktif');

// Handler Ekspor CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Buku_Klapper_Siswa_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    fputcsv($out, [__t('klapper.csv_title')]);
    fputcsv($out, [$school_info['school_name']]);
    fputcsv($out, [__t('klapper.csv_academic_year'), $school_info['academic_year']]);
    fputcsv($out, []);
    fputcsv($out, [__t('klapper.col_no'), __t('klapper.col_letter'), __t('klapper.col_name'), __t('klapper.col_gender'), __t('klapper.col_nis'), __t('klapper.col_nisn'), __t('klapper.col_class'), __t('klapper.col_phone'), __t('klapper.col_address'), __t('klapper.col_registered')]);

    $sql_csv = "
        SELECT u.*, c.name as class_name 
        FROM users u 
        LEFT JOIN classes c ON u.class_id = c.id 
        WHERE u.role = 'siswa'
    ";
    $params_csv = [];
    if ($letter_filter !== '') {
        $sql_csv .= " AND u.name LIKE ?";
        $params_csv[] = $letter_filter . '%';
    }
    if ($class_filter > 0) {
        $sql_csv .= " AND u.class_id = ?";
        $params_csv[] = $class_filter;
    }
    if ($search !== '') {
        $sql_csv .= " AND (u.name LIKE ? OR u.nisn LIKE ? OR u.email LIKE ?)";
        $params_csv[] = "%$search%";
        $params_csv[] = "%$search%";
        $params_csv[] = "%$search%";
    }
    if ($status_filter !== '' && $status_filter !== 'semua') {
        $sql_csv .= " AND u.status = ?";
        $params_csv[] = $status_filter;
    }
    $sql_csv .= " ORDER BY u.name ASC";
    $stmt_csv = $pdo->prepare($sql_csv);
    $stmt_csv->execute($params_csv);
    $no = 1;
    while ($r = $stmt_csv->fetch()) {
        fputcsv($out, [
            $no++,
            sanitizeCsvCell(strtoupper(substr($r['name'], 0, 1))),
            sanitizeCsvCell($r['name']),
            sanitizeCsvCell($r['gender'] ?: '-'),
            sanitizeCsvCell($r['nisn'] ?: '-'),
            sanitizeCsvCell($r['nisn'] ?: '-'),
            sanitizeCsvCell($r['class_name'] ?? __t('klapper.no_class')),
            sanitizeCsvCell($r['phone'] ?: '-'),
            sanitizeCsvCell($r['address'] ?: '-'),
            date('d/m/Y', strtotime($r['created_at']))
        ]);
    }
    fclose($out);
    exit;
}

// Ambil Daftar Rombel
$classes = $pdo->query("SELECT id, name FROM classes ORDER BY grade_level ASC, name ASC")->fetchAll();

// Query Data Siswa Terurut Alfabetis
$sql = "
    SELECT u.*, c.name as class_name 
    FROM users u 
    LEFT JOIN classes c ON u.class_id = c.id 
    WHERE u.role = 'siswa'
";
$params = [];

if ($letter_filter !== '') {
    $sql .= " AND u.name LIKE ?";
    $params[] = $letter_filter . '%';
}
if ($class_filter > 0) {
    $sql .= " AND u.class_id = ?";
    $params[] = $class_filter;
}
if ($search !== '') {
    $sql .= " AND (u.name LIKE ? OR u.nisn LIKE ? OR u.email LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
if ($status_filter !== '' && $status_filter !== 'semua') {
    $sql .= " AND u.status = ?";
    $params[] = $status_filter;
}

$sql .= " ORDER BY u.name ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

// Total statistik
$total_count = count($students);

require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2.5">
            <span class="text-emerald-400"><i class="fa-solid fa-address-book"></i></span> <?= htmlspecialchars(__t('klapper.heading')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= htmlspecialchars(__t('klapper.subtitle')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <a href="klapper.php?export=csv<?= $letter_filter ? '&letter='.$letter_filter : '' ?><?= $class_filter ? '&class_id='.$class_filter : '' ?><?= $search ? '&search='.urlencode($search) : '' ?>" 
           class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3.5 py-2.5 text-xs font-semibold text-emerald-300 transition flex items-center gap-2">
            <i class="fa-solid fa-file-excel"></i> <?= htmlspecialchars(__t('klapper.export_csv')) ?>
        </a>
        <button onclick="window.print()" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-blue-500/20 transition flex items-center gap-2 cursor-pointer">
            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('klapper.print')) ?>
        </button>
        <a href="users.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-300 transition flex items-center gap-2">
            <i class="fa-solid fa-users"></i> <?= htmlspecialchars(__t('klapper.manage_students')) ?>
        </a>
    </div>
</div>

<!-- BARIS HURUF INDEKS ALFABETIS (A - Z QUICK JUMP) -->
<div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-3 shadow-lg backdrop-blur no-print">
    <div class="flex items-center justify-between gap-2 overflow-x-auto pb-1 text-xs font-bold scrollbar-thin">
        <a href="klapper.php<?= $class_filter ? '?class_id='.$class_filter : '' ?>" 
           class="px-3 py-1.5 rounded-xl transition <?= $letter_filter === '' ? 'bg-emerald-600 text-white shadow-md' : 'text-slate-400 hover:text-white hover:bg-white/5' ?>">
            <?= htmlspecialchars(__t('klapper.all')) ?>
        </a>
        <?php foreach (range('A', 'Z') as $char): ?>
            <a href="klapper.php?letter=<?= $char ?><?= $class_filter ? '&class_id='.$class_filter : '' ?><?= $search ? '&search='.urlencode($search) : '' ?>" 
               class="h-8 w-8 flex items-center justify-center rounded-xl transition shrink-0 <?= $letter_filter === $char ? 'bg-emerald-600 text-white shadow-md shadow-emerald-500/30 scale-105' : 'text-slate-400 hover:text-white hover:bg-white/5' ?>">
                <?= $char ?>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- FILTER & PENCARIAN -->
<div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur no-print">
    <form method="GET" class="flex flex-col md:flex-row gap-3">
        <?php if ($letter_filter !== ''): ?>
            <input type="hidden" name="letter" value="<?= htmlspecialchars($letter_filter) ?>">
        <?php endif; ?>

        <div class="flex-1">
            <div class="relative">
                <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-3 text-xs text-slate-400"></i>
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('klapper.search_placeholder')) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 pl-9 pr-4 py-2 text-sm text-white placeholder-slate-500 outline-none focus:border-emerald-500">
            </div>
        </div>

        <div class="md:w-56">
            <select name="class_id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-emerald-500">
                <option value=""><?= htmlspecialchars(__t('klapper.all_classes')) ?></option>
                <?php foreach ($classes as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $class_filter === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="flex gap-2">
            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-filter text-xs"></i> <?= htmlspecialchars(__t('klapper.apply')) ?>
            </button>
            <?php if ($letter_filter !== '' || $class_filter > 0 || $search !== ''): ?>
                <a href="klapper.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-sm font-semibold text-slate-400 transition">
                    <?= htmlspecialchars(__t('klapper.reset')) ?>
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- KOP KHUSUS CETAK RESMI (HANYA MUNCUL DI PRINT) -->
<div class="hidden print:block pb-3 mb-4 border-b-4 border-slate-900 font-serif" style="border-bottom-style: double;">
    <div class="text-center font-sans">
        <h3 class="text-xs font-bold uppercase tracking-widest text-slate-600"><?= htmlspecialchars(__t('klapper.print_government')) ?></h3>
        <h4 class="text-xs font-bold uppercase tracking-widest text-slate-700"><?= htmlspecialchars(__t('klapper.print_office')) ?></h4>
        <h1 class="text-2xl font-black uppercase tracking-tight text-slate-950 mt-0.5">
            <?= htmlspecialchars($school_info['school_name']) ?>
        </h1>
        <p class="text-xs text-slate-600">
            <?= htmlspecialchars($school_info['school_address']) ?> | <?= htmlspecialchars(__t('klapper.print_phone')) ?> <?= htmlspecialchars($school_info['school_phone']) ?>
        </p>
        <div class="mt-2 pt-1 border-t border-slate-300">
            <h2 class="text-sm font-black uppercase text-slate-900"><?= htmlspecialchars(__t('klapper.print_title')) ?></h2>
            <p class="text-xs text-slate-600 font-mono"><?= htmlspecialchars(__t('klapper.print_year')) ?> <?= htmlspecialchars($school_info['academic_year']) ?> <?= $letter_filter ? '| ' . htmlspecialchars(__t('klapper.print_letter_index')) . ' ' . $letter_filter : '' ?></p>
        </div>
    </div>
</div>

<!-- TABEL BUKU KLAPPER KESISWAAN -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur print:border-none print:shadow-none print:bg-white print:text-black">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm text-slate-300 print:text-slate-900 print:text-xs">
            <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400 print:bg-slate-100 print:text-slate-900 print:border-slate-800">
                <tr>
                    <th class="px-4 py-3.5 font-semibold text-center w-12"><?= htmlspecialchars(__t('klapper.th_no')) ?></th>
                    <th class="px-3 py-3.5 font-semibold text-center w-12"><?= htmlspecialchars(__t('klapper.th_letter')) ?></th>
                    <th class="px-6 py-3.5 font-semibold"><?= htmlspecialchars(__t('klapper.th_student')) ?></th>
                    <th class="px-3 py-3.5 font-semibold text-center w-14"><?= htmlspecialchars(__t('klapper.th_gender')) ?></th>
                    <th class="px-4 py-3.5 font-semibold font-mono"><?= htmlspecialchars(__t('klapper.col_nisn')) ?></th>
                    <th class="px-4 py-3.5 font-semibold"><?= htmlspecialchars(__t('klapper.th_class')) ?></th>
                    <th class="px-4 py-3.5 font-semibold"><?= htmlspecialchars(__t('klapper.th_address')) ?></th>
                    <th class="px-4 py-3.5 font-semibold text-center"><?= htmlspecialchars(__t('klapper.th_entry_date')) ?></th>
                    <th class="px-4 py-3.5 font-semibold text-right no-print"><?= htmlspecialchars(__t('klapper.th_action')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 print:divide-slate-300">
                <?php if (empty($students)): ?>
                    <tr>
                        <td colspan="9" class="p-8 text-center text-slate-400 italic">
                            <?= htmlspecialchars(__t('klapper.empty')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php $no = 1; foreach ($students as $st): ?>
                        <tr class="hover:bg-white/5 transition print:hover:bg-transparent">
                            <td class="px-4 py-3 text-center font-mono text-slate-400 print:text-slate-700"><?= $no++ ?></td>
                            <td class="px-3 py-3 text-center font-bold text-emerald-400 font-mono print:text-slate-900">
                                <?= strtoupper(substr($st['name'], 0, 1)) ?>
                            </td>
                            <td class="px-6 py-3 font-semibold text-white print:text-slate-900">
                                <?= htmlspecialchars($st['name']) ?>
                            </td>
                            <td class="px-3 py-3 text-center font-semibold <?= ($st['gender'] ?? 'L') === 'L' ? 'text-blue-400' : 'text-pink-400' ?> print:text-slate-900">
                                <?= htmlspecialchars($st['gender'] ?: 'L') ?>
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-300 print:text-slate-900">
                                <?= htmlspecialchars($st['nisn'] ?: '-') ?>
                            </td>
                            <td class="px-4 py-3 text-slate-300 print:text-slate-900">
                                <span class="px-2 py-0.5 rounded-lg border border-white/10 bg-white/5 text-xs font-semibold print:border-none print:p-0">
                                    <?= htmlspecialchars($st['class_name'] ?? __t('klapper.class_general')) ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs text-slate-400 print:text-slate-700 max-w-xs truncate">
                                <?= htmlspecialchars($st['address'] ?: __t('klapper.address_fallback')) ?>
                            </td>
                            <td class="px-4 py-3 text-center font-mono text-xs text-slate-400 print:text-slate-700">
                                <?= date('d/m/Y', strtotime($st['created_at'])) ?>
                            </td>
                            <td class="px-4 py-3 text-right no-print">
                                <div class="flex items-center justify-end gap-1.5">
                                    <a href="student_profile_print.php?id=<?= $st['id'] ?>" target="_blank" 
                                       class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 px-2 py-1.5 text-xs font-semibold text-emerald-400 hover:bg-emerald-500/20 transition inline-flex items-center gap-1" title="<?= htmlspecialchars(__t('klapper.master_book_title')) ?>">
                                        <i class="fa-solid fa-address-book text-xs"></i> <?= htmlspecialchars(__t('klapper.master_book')) ?>
                                    </a>
                                    <a href="../presensi/qr_card.php?student_id=<?= $st['id'] ?>" target="_blank" 
                                       class="rounded-lg border border-blue-500/20 bg-blue-500/10 px-2 py-1.5 text-xs font-semibold text-blue-400 hover:bg-blue-500/20 transition inline-flex items-center gap-1" title="<?= htmlspecialchars(__t('klapper.card_title')) ?>">
                                        <i class="fa-solid fa-id-card text-xs"></i> <?= htmlspecialchars(__t('klapper.card')) ?>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- PENGESAHAN KEPALA SEKOLAH & TATA USAHA (PRINT ONLY) -->
<div class="hidden print:grid grid-cols-2 gap-8 pt-6 mt-8 border-t border-slate-400 text-xs text-slate-900">
    <div>
        <p><?= htmlspecialchars(__t('klapper.sign_staff_heading')) ?></p>
        <p class="font-bold mt-1"><?= htmlspecialchars(__t('klapper.sign_staff_role')) ?></p>
        <div class="h-16"></div>
        <p class="font-bold underline"><?= htmlspecialchars($_SESSION['user_name'] ?? __t('klapper.sign_staff_fallback')) ?></p>
        <p class="text-[10px] font-mono">NIP: <?= htmlspecialchars($_SESSION['user_nisn'] ?? 'TU-KESISWAAN') ?></p>
    </div>
    <div class="text-right">
        <p>Jakarta, <?= htmlspecialchars(formatI18nDate('now')) ?></p>
        <p class="font-bold mt-1"><?= htmlspecialchars(__t('klapper.sign_headmaster_heading')) ?></p>
        <div class="h-16"></div>
        <p class="font-bold underline"><?= htmlspecialchars($school_info['headmaster_name'] ?? 'Kepala Sekolah') ?></p>
        <p class="text-[10px] font-mono">NIP: <?= htmlspecialchars($school_info['headmaster_nip'] ?? '-') ?></p>
    </div>
</div>

<style>
@media print {
    body { background: white !important; color: black !important; padding: 0 !important; margin: 0 !important; }
    .no-print { display: none !important; }
    @page { size: A4 landscape; margin: 10mm 12mm 10mm 12mm; }
}
</style>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

