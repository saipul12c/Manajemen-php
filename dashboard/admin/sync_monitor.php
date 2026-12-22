<?php
require_once __DIR__ . '/../../config/database.php';
requireRole(['administrator', 'staf']);
requireStaffCapability('academic.mass');

$statusFilter = $_GET['status'] ?? '';
$allowedStatuses = ['running', 'succeeded', 'partial', 'failed'];
$where = '';
$params = [];
if (in_array($statusFilter, $allowedStatuses, true)) {
    $where = 'WHERE r.status = ?';
    $params[] = $statusFilter;
}

$stmt = $pdo->prepare("
    SELECT r.*, u.name AS initiated_by_name
    FROM integration_sync_runs r
    LEFT JOIN users u ON u.id = r.initiated_by
    {$where}
    ORDER BY r.started_at DESC, r.id DESC
    LIMIT 200
");
$stmt->execute($params);
$runs = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('admin.sync.title', 'Pemantauan Sinkronisasi')) ?></h1>
        <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('admin.sync.subtitle', 'Riwayat impor/ekspor CSV Dapodik dan status operasinya. Ini bukan koneksi langsung ke API Dapodik.')) ?></p>
    </header>
    <nav class="flex flex-wrap gap-2 text-xs">
        <a href="sync_monitor.php" class="rounded-lg border border-white/10 px-3 py-2 <?= $statusFilter === '' ? 'bg-blue-600 text-white' : 'text-slate-300' ?>"><?= htmlspecialchars(__t('admin.sync.all', 'Semua')) ?></a>
        <?php foreach ($allowedStatuses as $status): ?><a href="?status=<?= urlencode($status) ?>" class="rounded-lg border border-white/10 px-3 py-2 <?= $statusFilter === $status ? 'bg-blue-600 text-white' : 'text-slate-300' ?>"><?= htmlspecialchars($status) ?></a><?php endforeach; ?>
    </nav>
    <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <table class="w-full min-w-[850px] text-left text-sm">
            <thead class="bg-white/5 text-xs uppercase text-slate-400"><tr><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_started', 'Mulai')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_integration', 'Integrasi / arah')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_status', 'Status')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_user', 'Pengguna')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_read', 'Dibaca')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_changes', 'Baru / berubah / lewati')) ?></th><th class="p-3"><?= htmlspecialchars(__t('admin.sync.col_duration', 'Durasi')) ?></th></tr></thead>
            <tbody class="divide-y divide-white/5">
                <?php foreach ($runs as $run): ?>
                    <?php $duration = $run['completed_at'] ? max(0, strtotime($run['completed_at']) - strtotime($run['started_at'])) : null; ?>
                    <tr>
                        <td class="p-3 text-xs text-slate-400"><?= htmlspecialchars($run['started_at']) ?><?php if ($run['completed_at']): ?><span class="block text-slate-600"><?= htmlspecialchars(__t('admin.sync.finished', 'selesai')) ?> <?= htmlspecialchars($run['completed_at']) ?></span><?php endif; ?></td>
                        <td class="p-3 text-white"><?= htmlspecialchars($run['integration_code']) ?><span class="block text-xs text-slate-500"><?= htmlspecialchars($run['direction']) ?></span></td>
                        <td class="p-3"><span class="rounded-full px-2 py-1 text-xs <?= $run['status'] === 'succeeded' ? 'bg-emerald-500/15 text-emerald-300' : ($run['status'] === 'failed' ? 'bg-rose-500/15 text-rose-300' : 'bg-amber-500/15 text-amber-300') ?>"><?= htmlspecialchars($run['status']) ?></span><?php if ($run['error_message']): ?><p class="mt-1 max-w-xs text-xs text-rose-300"><?= htmlspecialchars($run['error_message']) ?></p><?php endif; ?></td>
                        <td class="p-3 text-xs text-slate-400"><?= htmlspecialchars($run['initiated_by_name'] ?? '—') ?></td>
                        <td class="p-3 text-slate-300"><?= (int)$run['records_read'] ?></td>
                        <td class="p-3 text-xs text-slate-300"><?= (int)$run['records_created'] ?> / <?= (int)$run['records_updated'] ?> / <?= (int)$run['records_skipped'] ?></td>
                        <td class="p-3 text-xs text-slate-400"><?= $duration !== null ? $duration . ' ' . htmlspecialchars(__t('admin.sync.seconds_short', 'dtk')) : htmlspecialchars(__t('admin.sync.running', 'Berjalan')) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$runs): ?><tr><td colspan="7" class="p-6 text-center text-slate-400"><?= htmlspecialchars(__t('admin.sync.empty', 'Belum ada operasi sinkronisasi tercatat.')) ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </section>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
