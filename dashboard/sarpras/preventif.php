<?php
/**
 * Pemeliharaan Preventif Sarpras Terjadwal.
 * Jadwal pemeliharaan berulang per aset/lokasi; item yang jatuh tempo dapat
 * diubah menjadi tiket kerusakan pada helpdesk maintenance_tickets.php.
 */
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator', 'staf', 'guru']);
requireStaffCapability('assets.preventive');

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'guru';
$can_manage = in_array($user_role, ['administrator', 'staf'], true);
$page_title = __t('sarpras.preventif.title', 'Pemeliharaan Preventif Sarpras');
$message = '';
$message_type = '';

// Tabel jadwal (dibuat di sini mengikuti pola modul sarpras lain) + pastikan tabel tiket ada.
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `facility_maintenance_schedules` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `item_name` VARCHAR(150) NOT NULL,
        `location` VARCHAR(150) NOT NULL,
        `interval_days` INT NOT NULL DEFAULT 90,
        `last_done_date` DATE DEFAULT NULL,
        `next_due_date` DATE NOT NULL,
        `notes` TEXT DEFAULT NULL,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_by` INT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`next_due_date`),
        INDEX (`is_active`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `facility_maintenance_tickets` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ticket_code` VARCHAR(50) NOT NULL UNIQUE,
        `reporter_id` INT NOT NULL,
        `location` VARCHAR(150) NOT NULL,
        `facility_name` VARCHAR(150) NOT NULL,
        `urgency` ENUM('rendah', 'sedang', 'tinggi', 'darurat') NOT NULL DEFAULT 'sedang',
        `damage_description` TEXT NOT NULL,
        `photo_url` VARCHAR(255) DEFAULT NULL,
        `status` ENUM('menunggu', 'diverifikasi', 'dalam_pengerjaan', 'selesai', 'ditolak') NOT NULL DEFAULT 'menunggu',
        `technician_name` VARCHAR(100) DEFAULT NULL,
        `action_taken` TEXT DEFAULT NULL,
        `repair_cost` DECIMAL(12,2) NOT NULL DEFAULT 0,
        `completed_at` DATETIME DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`status`), INDEX (`urgency`), INDEX (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can_manage) {
        $message = __t('sarpras.preventif.err_forbidden', 'Hanya administrator/staf yang dapat mengelola jadwal preventif.');
        $message_type = 'error';
    } elseif (!validateCsrfToken()) {
        $message = __t('sarpras.preventif.err_csrf', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_schedule') {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                $itemName = trim((string)($_POST['item_name'] ?? ''));
                $location = trim((string)($_POST['location'] ?? ''));
                $intervalDays = max(1, min(3650, (int)($_POST['interval_days'] ?? 90)));
                $lastDone = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['last_done_date'] ?? '')) ? $_POST['last_done_date'] : date('Y-m-d');
                $notes = trim((string)($_POST['notes'] ?? ''));
                $nextDue = date('Y-m-d', strtotime($lastDone . ' +' . $intervalDays . ' days'));
                if ($itemName === '' || $location === '') {
                    $message = __t('sarpras.preventif.err_required', 'Nama aset dan lokasi wajib diisi.');
                    $message_type = 'error';
                } elseif ($scheduleId > 0) {
                    $pdo->prepare("UPDATE facility_maintenance_schedules SET item_name=?, location=?, interval_days=?, last_done_date=?, next_due_date=?, notes=? WHERE id=?")
                        ->execute([$itemName, $location, $intervalDays, $lastDone, $nextDue, $notes ?: null, $scheduleId]);
                    $message = __t('sarpras.preventif.msg_updated', 'Jadwal pemeliharaan diperbarui.');
                    $message_type = 'success';
                } else {
                    $pdo->prepare("INSERT INTO facility_maintenance_schedules (item_name, location, interval_days, last_done_date, next_due_date, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$itemName, $location, $intervalDays, $lastDone, $nextDue, $notes ?: null, $user_id]);
                    $message = __t('sarpras.preventif.msg_added', 'Jadwal pemeliharaan berhasil ditambahkan.');
                    $message_type = 'success';
                }
            } elseif ($action === 'mark_done') {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                $stmtS = $pdo->prepare("SELECT interval_days FROM facility_maintenance_schedules WHERE id = ? AND is_active = 1 LIMIT 1");
                $stmtS->execute([$scheduleId]);
                $intervalDays = (int)$stmtS->fetchColumn();
                if ($scheduleId > 0 && $intervalDays > 0) {
                    $today = date('Y-m-d');
                    $nextDue = date('Y-m-d', strtotime($today . ' +' . $intervalDays . ' days'));
                    $pdo->prepare("UPDATE facility_maintenance_schedules SET last_done_date=?, next_due_date=? WHERE id=?")
                        ->execute([$today, $nextDue, $scheduleId]);
                    $message = __tf('sarpras.preventif.msg_marked_done', ['date' => date('d M Y', strtotime($nextDue))], 'Pemeliharaan ditandai selesai. Jadwal berikutnya: :date.');
                    $message_type = 'success';
                }
            } elseif ($action === 'generate_ticket') {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                $stmtS = $pdo->prepare("SELECT * FROM facility_maintenance_schedules WHERE id = ? AND is_active = 1 LIMIT 1");
                $stmtS->execute([$scheduleId]);
                $schedule = $stmtS->fetch(PDO::FETCH_ASSOC);
                if ($schedule) {
                    $ticketCode = 'TCK-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $pdo->prepare("
                        INSERT INTO facility_maintenance_tickets (ticket_code, reporter_id, location, facility_name, urgency, damage_description, status)
                        VALUES (?, ?, ?, ?, 'sedang', ?, 'menunggu')
                    ")->execute([
                        $ticketCode, $user_id, $schedule['location'], $schedule['item_name'],
                        __tf('sarpras.preventif.ticket_desc', ['date' => $schedule['next_due_date'], 'notes' => $schedule['notes'] ?? __t('sarpras.preventif.ticket_desc_default', 'Periksa dan lakukan perawatan rutin sesuai jadwal.')], 'Pemeliharaan preventif terjadwal (jatuh tempo :date): :notes'),
                    ]);
                    logActivity($pdo, 'PREVENTIF_TICKET', "Tiket preventif {$ticketCode} dari jadwal #{$scheduleId} ({$schedule['item_name']})");
                    $message = __tf('sarpras.preventif.msg_ticket_created', ['code' => $ticketCode], 'Tiket :code berhasil dibuat dari jadwal ini.');
                    $message_type = 'success';
                }
            } elseif ($action === 'toggle_active') {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                if ($scheduleId > 0) {
                    $pdo->prepare("UPDATE facility_maintenance_schedules SET is_active = 1 - is_active WHERE id = ?")->execute([$scheduleId]);
                    $message = __t('sarpras.preventif.msg_toggled', 'Status jadwal diperbarui.');
                    $message_type = 'success';
                }
            } elseif ($action === 'delete_schedule') {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                if ($scheduleId > 0) {
                    $pdo->prepare("DELETE FROM facility_maintenance_schedules WHERE id = ?")->execute([$scheduleId]);
                    $message = __t('sarpras.preventif.msg_deleted', 'Jadwal pemeliharaan dihapus.');
                    $message_type = 'success';
                }
            }
        } catch (Throwable $e_prev) {
            error_log('Preventif schedule action failed: ' . $e_prev->getMessage());
            $message = __t('sarpras.preventif.err_failed', 'Aksi gagal diproses. Silakan coba kembali.');
            $message_type = 'error';
        }
    }
}

try {
    $schedules = $pdo->query("SELECT * FROM facility_maintenance_schedules ORDER BY is_active DESC, next_due_date ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $schedules = [];
}
$todayStr = date('Y-m-d');
$soonStr = date('Y-m-d', strtotime('+7 days'));
$overdueCount = 0;
foreach ($schedules as $s) {
    if ((int)$s['is_active'] === 1 && $s['next_due_date'] < $todayStr) {
        $overdueCount++;
    }
}

require_once __DIR__ . '/../includes/header.php';
?>
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-screwdriver-wrench text-blue-400"></i> <?= htmlspecialchars(__t('sarpras.preventif.heading', 'Pemeliharaan Preventif Sarpras')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('sarpras.preventif.subtitle', 'Jadwal perawatan rutin aset agar tidak menunggu rusak. Item yang jatuh tempo dapat diubah menjadi tiket helpdesk.')) ?></p>
    </header>

    <?php if ($message !== ''): ?>
        <div class="p-4 rounded-xl border text-sm <?= $message_type === 'error' ? 'bg-rose-500/10 border-rose-500/30 text-rose-200' : 'bg-emerald-500/10 border-emerald-500/30 text-emerald-200' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($overdueCount > 0): ?>
        <div class="p-4 rounded-xl border border-amber-500/30 bg-amber-500/10 text-amber-200 text-sm">
            <i class="fa-solid fa-triangle-exclamation mr-1"></i> <?= htmlspecialchars(__tf('sarpras.preventif.overdue', ['count' => $overdueCount], ':count jadwal sudah melewati jatuh tempo dan belum ditandai selesai.')) ?>
        </div>
    <?php endif; ?>

    <?php if ($can_manage): ?>
    <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <h2 class="font-semibold text-white mb-3"><?= htmlspecialchars(__t('sarpras.preventif.add_schedule', 'Tambah Jadwal')) ?></h2>
        <form method="POST" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_schedule">
            <input type="text" name="item_name" required placeholder="<?= htmlspecialchars(__t('sarpras.preventif.ph_item', 'Nama aset (mis. AC Ruang Guru)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="text" name="location" required placeholder="<?= htmlspecialchars(__t('sarpras.preventif.ph_location', 'Lokasi (mis. Gedung B Lt.2)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="number" name="interval_days" required min="1" max="3650" value="90" placeholder="<?= htmlspecialchars(__t('sarpras.preventif.ph_interval', 'Interval (hari)'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="date" name="last_done_date" value="<?= date('Y-m-d') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <button type="submit" class="rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('sarpras.preventif.save_schedule', 'Simpan Jadwal')) ?></button>
            <input type="text" name="notes" placeholder="<?= htmlspecialchars(__t('sarpras.preventif.ph_notes', 'Catatan perawatan (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="sm:col-span-2 lg:col-span-5 rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
        </form>
    </section>
    <?php endif; ?>

    <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <table class="w-full min-w-[820px] text-left text-sm">
            <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                <tr><th class="px-4 py-3"><?= htmlspecialchars(__t('sarpras.preventif.th_asset', 'Aset & Lokasi')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('sarpras.preventif.th_interval', 'Interval')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('sarpras.preventif.th_last', 'Terakhir')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('sarpras.preventif.th_next_due', 'Jatuh Tempo Berikutnya')) ?></th><th class="px-4 py-3"><?= htmlspecialchars(__t('sarpras.preventif.th_status', 'Status')) ?></th><th class="px-4 py-3 text-right"><?= htmlspecialchars(__t('sarpras.preventif.th_action', 'Aksi')) ?></th></tr>
            </thead>
            <tbody class="divide-y divide-white/5 text-slate-200">
            <?php if (!$schedules): ?>
                <tr><td colspan="6" class="px-4 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('sarpras.preventif.empty', 'Belum ada jadwal pemeliharaan preventif.')) ?></td></tr>
            <?php else: foreach ($schedules as $s): ?>
                <?php
                $isActive = (int)$s['is_active'] === 1;
                $dueState = !$isActive ? 'nonaktif' : ($s['next_due_date'] < $todayStr ? 'overdue' : ($s['next_due_date'] <= $soonStr ? 'soon' : 'ok'));
                $badge = match ($dueState) {
                    'overdue' => '<span class="rounded-full bg-rose-500/15 border border-rose-500/30 px-2 py-0.5 text-[10px] font-bold text-rose-300">' . htmlspecialchars(__t('sarpras.preventif.badge_overdue', 'Jatuh Tempo!')) . '</span>',
                    'soon' => '<span class="rounded-full bg-amber-500/15 border border-amber-500/30 px-2 py-0.5 text-[10px] font-bold text-amber-300">' . htmlspecialchars(__t('sarpras.preventif.badge_soon', 'Segera')) . '</span>',
                    'ok' => '<span class="rounded-full bg-emerald-500/15 border border-emerald-500/30 px-2 py-0.5 text-[10px] font-bold text-emerald-300">' . htmlspecialchars(__t('sarpras.preventif.badge_ok', 'Aman')) . '</span>',
                    default => '<span class="rounded-full bg-white/5 border border-white/10 px-2 py-0.5 text-[10px] font-bold text-slate-400">' . htmlspecialchars(__t('sarpras.preventif.badge_inactive', 'Nonaktif')) . '</span>',
                };
                ?>
                <tr>
                    <td class="px-4 py-3"><div class="font-semibold"><?= htmlspecialchars($s['item_name']) ?></div><div class="text-xs text-slate-500"><?= htmlspecialchars($s['location']) ?><?= !empty($s['notes']) ? ' · ' . htmlspecialchars($s['notes']) : '' ?></div></td>
                    <td class="px-4 py-3 text-xs"><?= (int)$s['interval_days'] ?> <?= htmlspecialchars(__t('sarpras.preventif.days_unit', 'hari')) ?></td>
                    <td class="px-4 py-3 text-xs"><?= $s['last_done_date'] ? date('d M Y', strtotime($s['last_done_date'])) : '-' ?></td>
                    <td class="px-4 py-3 text-xs font-semibold"><?= date('d M Y', strtotime($s['next_due_date'])) ?></td>
                    <td class="px-4 py-3"><?= $badge ?></td>
                    <td class="px-4 py-3">
                        <?php if ($can_manage): ?>
                        <div class="flex items-center justify-end gap-1.5 flex-wrap">
                            <form method="POST" class="inline"><?= csrfField() ?><input type="hidden" name="action" value="mark_done"><input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>"><button class="rounded-lg bg-emerald-600/20 border border-emerald-500/30 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-200 hover:bg-emerald-600/30"><?= htmlspecialchars(__t('sarpras.preventif.mark_done', 'Tandai Selesai')) ?></button></form>
                            <form method="POST" class="inline"><?= csrfField() ?><input type="hidden" name="action" value="generate_ticket"><input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>"><button class="rounded-lg bg-blue-600/20 border border-blue-500/30 px-2.5 py-1.5 text-[11px] font-semibold text-blue-200 hover:bg-blue-600/30"><?= htmlspecialchars(__t('sarpras.preventif.create_ticket', 'Buat Tiket')) ?></button></form>
                            <form method="POST" class="inline"><?= csrfField() ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>"><button class="rounded-lg bg-white/5 border border-white/10 px-2.5 py-1.5 text-[11px] font-semibold text-slate-300"><?= $isActive ? htmlspecialchars(__t('sarpras.preventif.deactivate', 'Nonaktifkan')) : htmlspecialchars(__t('sarpras.preventif.activate', 'Aktifkan')) ?></button></form>
                            <form method="POST" class="inline" onsubmit="return confirm('<?= htmlspecialchars(__t('sarpras.preventif.confirm_delete', 'Hapus jadwal ini?'), ENT_QUOTES) ?>');"><?= csrfField() ?><input type="hidden" name="action" value="delete_schedule"><input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>"><button class="rounded-lg bg-rose-600/20 border border-rose-500/30 px-2.5 py-1.5 text-[11px] font-semibold text-rose-200"><?= htmlspecialchars(__t('sarpras.preventif.delete', 'Hapus')) ?></button></form>
                        </div>
                        <?php else: ?>
                        <span class="text-xs text-slate-500"><?= htmlspecialchars(__t('sarpras.preventif.view_only', 'Lihat saja')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </section>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
