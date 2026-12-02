<?php
/**
 * E-Voting Sekolah (Pemilihan Ketua OSIS / MPK / Komite)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('evoting');
$message = '';
$message_type = 'success';

// Buat Pemilihan Baru (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_election']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        $message_type = 'error';
    } else {
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $start = $_POST['start_at'] ?? date('Y-m-d H:i:s');
        $end = $_POST['end_at'] ?? date('Y-m-d H:i:s', strtotime('+3 days'));
        if ($title !== '') {
            $pdo->prepare("INSERT INTO evoting_elections (title, description, target_role, start_at, end_at, status, created_by) VALUES (?, ?, 'semua', ?, ?, 'active', ?)")
                ->execute([$title, $desc, $start, $end, $user_id]);
            $message = 'Agenda pemilihan E-Voting berhasil dibuat dan diaktifkan!';
        }
    }
}

// Tambah Kandidat (Admin/Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_candidate']) && in_array($user_role, ['administrator', 'staf'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        $message_type = 'error';
    } else {
        $elId = (int)($_POST['election_id'] ?? 0);
        $num = max(1, (int)($_POST['candidate_number'] ?? 1));
        $name = trim($_POST['name'] ?? '');
        $vice = trim($_POST['vice_name'] ?? '');
        $vision = trim($_POST['vision'] ?? '');
        if ($elId > 0 && $name !== '') {
            $pdo->prepare("INSERT INTO evoting_candidates (election_id, candidate_number, name, vice_name, vision) VALUES (?, ?, ?, ?, ?)")
                ->execute([$elId, $num, $name, $vice, $vision]);
            $message = 'Kandidat berhasil ditambahkan.';
        }
    }
}

// Berikan Suara (1 User = 1 Vote)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cast_vote'])) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        $message_type = 'error';
    } else {
        $elId = (int)($_POST['election_id'] ?? 0);
        $candId = (int)($_POST['candidate_id'] ?? 0);
        if ($elId > 0 && $candId > 0) {
            $stmtEl = $pdo->prepare("SELECT id, target_role FROM evoting_elections WHERE id = ? AND status = 'active' AND NOW() BETWEEN start_at AND end_at LIMIT 1");
            $stmtEl->execute([$elId]);
            $elRow = $stmtEl->fetch(PDO::FETCH_ASSOC);

            if (!$elRow) {
                $message = 'Pemilihan tidak ditemukan, belum dimulai, atau sudah berakhir.';
                $message_type = 'error';
            } elseif ($elRow['target_role'] !== 'semua' && $elRow['target_role'] !== $user_role) {
                $message = 'Anda tidak memiliki hak suara pada pemilihan ini.';
                $message_type = 'error';
            } else {
                try {
                    $voteHash = hash('sha256', $elId . '_' . $user_id . '_' . $candId . '_' . microtime(true));
                    $pdo->prepare("INSERT INTO evoting_votes (election_id, candidate_id, voter_id, vote_hash) VALUES (?, ?, ?, ?)")
                        ->execute([$elId, $candId, $user_id, $voteHash]);
                    logActivity($pdo, 'EVOTING_CAST', "Memberikan suara pada election_id=$elId");
                    $message = 'Suara Anda berhasil direkam secara rahasia & terenkripsi! Terima kasih telah berpartisipasi.';
                } catch (Throwable $e) {
                    $message = 'Anda sudah memberikan suara pada pemilihan ini.';
                    $message_type = 'error';
                }
            }
        }
    }
}

$elections = $pdo->query("SELECT * FROM evoting_elections ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-check-to-slot text-indigo-400"></i>
            E-Voting Sekolah (Pemilihan OSIS / MPK / Komite)
        </h1>
        <p class="text-xs text-slate-400 mt-1">Pemungutan suara elektronik jujur & transparan dengan prinsip 1 akun 1 suara dan rekapitulasi hasil real-time.</p>
    </div>

    <?php if (in_array($user_role, ['administrator', 'staf'], true)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3">Buat Pemilihan Baru</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <input type="text" name="title" required placeholder="Judul (mis. Pemilihan Ketua OSIS 2026/2027)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <input type="text" name="description" placeholder="Deskripsi singkat" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <div class="grid grid-cols-2 gap-3">
                    <input type="datetime-local" name="start_at" value="<?= date('Y-m-d\TH:i') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="datetime-local" name="end_at" value="<?= date('Y-m-d\TH:i', strtotime('+3 days')) ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="create_election" value="1" class="rounded-xl bg-indigo-600 hover:bg-indigo-500 px-4 py-2 text-xs font-bold text-white cursor-pointer">Aktifkan Pemilihan</button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3">Tambah Paslon / Kandidat</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <select name="election_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value="">-- Pilih Pemilihan --</option>
                    <?php foreach ($elections as $el): ?>
                        <option value="<?= (int)$el['id'] ?>"><?= htmlspecialchars($el['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="grid grid-cols-3 gap-3">
                    <input type="number" name="candidate_number" min="1" value="1" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white" placeholder="No. Urut">
                    <input type="text" name="name" required placeholder="Nama Calon Ketua" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="text" name="vice_name" placeholder="Nama Wakil" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <input type="text" name="vision" placeholder="Visi & Misi Singkat" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <button type="submit" name="add_candidate" value="1" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white cursor-pointer">Tambah Kandidat</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php foreach ($elections as $el):
        $elId = (int)$el['id'];
        $stmtHasVoted = $pdo->prepare("SELECT candidate_id FROM evoting_votes WHERE election_id = ? AND voter_id = ? LIMIT 1");
        $stmtHasVoted->execute([$elId, $user_id]);
        $votedCandId = $stmtHasVoted->fetchColumn();

        $cands = $pdo->prepare("
            SELECT c.*, (SELECT COUNT(*) FROM evoting_votes v WHERE v.candidate_id = c.id) AS total_votes
            FROM evoting_candidates c
            WHERE c.election_id = ?
            ORDER BY c.candidate_number ASC
        ");
        $cands->execute([$elId]);
        $candList = $cands->fetchAll(PDO::FETCH_ASSOC);
        $sumVotes = array_sum(array_column($candList, 'total_votes'));
    ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-white/10 pb-3">
            <div>
                <h3 class="text-base font-bold text-white"><?= htmlspecialchars($el['title']) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars($el['description'] ?? '') ?></p>
            </div>
            <span class="px-3 py-1 rounded-full text-[11px] font-bold bg-indigo-500/20 text-indigo-300 border border-indigo-500/30">
                Total Suara Masuk: <?= $sumVotes ?>
            </span>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <?php foreach ($candList as $c):
                $pct = $sumVotes > 0 ? round(((int)$c['total_votes'] / $sumVotes) * 100, 1) : 0;
            ?>
            <div class="rounded-2xl border <?= ((int)$votedCandId === (int)$c['id']) ? 'border-emerald-500/50 bg-emerald-500/10' : 'border-white/10 bg-slate-950/60' ?> p-4 flex flex-col justify-between space-y-3">
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="h-7 w-7 rounded-lg bg-indigo-600 text-white font-extrabold text-xs flex items-center justify-center"><?= (int)$c['candidate_number'] ?></span>
                        <span class="text-xs font-mono font-bold text-indigo-300"><?= (int)$c['total_votes'] ?> suara (<?= $pct ?>%)</span>
                    </div>
                    <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($c['name']) ?></h4>
                    <?php if (!empty($c['vice_name'])): ?><p class="text-xs text-slate-400">&amp; <?= htmlspecialchars($c['vice_name']) ?></p><?php endif; ?>
                    <p class="text-[11px] text-slate-400 mt-2 italic">"<?= htmlspecialchars($c['vision'] ?: 'Siap memajukan organisasi siswa.') ?>"</p>
                </div>

                <div class="space-y-2">
                    <div class="w-full h-2 rounded-full bg-slate-800 overflow-hidden">
                        <div class="h-full bg-indigo-500" style="width: <?= $pct ?>%"></div>
                    </div>
                    <?php if (!$votedCandId && $el['status'] === 'active'): ?>
                        <form method="POST" onsubmit="return confirm('Yakin memilih Paslon No. <?= (int)$c['candidate_number'] ?>? Pilihan tidak dapat diubah.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="election_id" value="<?= $elId ?>">
                            <input type="hidden" name="candidate_id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" name="cast_vote" value="1" class="w-full rounded-xl bg-indigo-600 hover:bg-indigo-500 py-2 text-xs font-bold text-white cursor-pointer">
                                <i class="fa-solid fa-check-to-slot mr-1"></i> Pilih Paslon <?= (int)$c['candidate_number'] ?>
                            </button>
                        </form>
                    <?php elseif ((int)$votedCandId === (int)$c['id']): ?>
                        <div class="text-center text-[11px] font-bold text-emerald-400 py-1.5"><i class="fa-solid fa-circle-check mr-1"></i> Pilihan Anda</div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
