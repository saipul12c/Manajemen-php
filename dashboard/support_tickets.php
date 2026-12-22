<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/local_ai_helper.php';
requireLogin();

// Pratinjau triase AI lokal untuk formulir tiket (read-only, tidak menyimpan apa pun).
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'triage_preview') {
    header('Content-Type: application/json; charset=utf-8');
    $previewSubject = trim((string)($_GET['subject'] ?? ''));
    $previewDescription = trim((string)($_GET['description'] ?? ''));
    echo json_encode(localAiTriageTicket($previewSubject, $previewDescription, 'support'), JSON_UNESCAPED_UNICODE);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$staff = in_array($role, ['administrator', 'staf'], true);
$errors = [];
$message = $_SESSION['support_tickets_flash'] ?? '';
unset($_SESSION['support_tickets_flash']);
$ticketId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $errors[] = __t('dash.support.csrf_invalid', 'Token keamanan tidak valid. Muat ulang halaman lalu coba kembali.');
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_sla_policy') {
                if (!$staff) {
                    http_response_code(403);
                    throw new RuntimeException(__t('dash.support.err_sla_staff_only', 'Hanya petugas yang dapat mengubah kebijakan SLA.'));
                }
                $priority = $_POST['priority'] ?? '';
                $firstResponse = filter_var($_POST['first_response_minutes'] ?? null, FILTER_VALIDATE_INT);
                $resolution = filter_var($_POST['resolution_minutes'] ?? null, FILTER_VALIDATE_INT);
                if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)
                    || $firstResponse === false || $firstResponse < 1 || $firstResponse > 525600
                    || $resolution === false || $resolution < $firstResponse || $resolution > 525600) {
                    throw new InvalidArgumentException(__t('dash.support.err_sla_invalid', 'Target SLA harus berupa menit yang valid; target penyelesaian tidak boleh lebih cepat dari respons awal.'));
                }
                $stmt = $pdo->prepare("
                    INSERT INTO support_sla_policies (category, priority, first_response_minutes, resolution_minutes, is_active, updated_by)
                    VALUES ('general', ?, ?, ?, 1, ?)
                    ON DUPLICATE KEY UPDATE first_response_minutes = VALUES(first_response_minutes),
                        resolution_minutes = VALUES(resolution_minutes), is_active = 1, updated_by = VALUES(updated_by)
                ");
                $stmt->execute([$priority, $firstResponse, $resolution, $userId]);
                $message = __t('dash.support.sla_updated', 'Kebijakan SLA umum diperbarui.');
            } elseif ($action === 'create') {
                $subject = trim((string)($_POST['subject'] ?? ''));
                $description = trim((string)($_POST['description'] ?? ''));
                $category = $_POST['category'] ?? 'general';
                $priority = $_POST['priority'] ?? 'normal';
                $allowedCategories = ['general', 'it', 'facilities', 'academic', 'finance', 'other'];
                if ($subject === '' || $description === '' || mb_strlen($subject) > 200 || mb_strlen($description) > 10000
                    || !in_array($category, $allowedCategories, true) || !in_array($priority, ['low', 'normal', 'high'], true)) {
                    throw new InvalidArgumentException(__t('dash.support.err_create_invalid', 'Lengkapi subjek, uraian, kategori, dan prioritas yang valid.'));
                }
                $deadlines = getSupportSlaDeadlines($pdo, $category, $priority);
                $pdo->beginTransaction();
                $ticketCode = 'TKT-' . date('ym') . '-' . strtoupper(bin2hex(random_bytes(4)));
                $stmt = $pdo->prepare("
                    INSERT INTO support_tickets
                        (ticket_code, requester_id, category, subject, description, priority, first_response_due_at, resolution_due_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$ticketCode, $userId, $category, $subject, $description, $priority, $deadlines['first_response_due_at'], $deadlines['resolution_due_at']]);
                $ticketId = (int)$pdo->lastInsertId();
                $stmt = $pdo->prepare("INSERT INTO support_ticket_history (ticket_id, actor_id, event_type, new_value, notes) VALUES (?, ?, 'created', 'open', ?)");
                $stmt->execute([$ticketId, $userId, 'Ticket created']);
                $pdo->commit();
                $staffStmt = $pdo->query("SELECT id FROM users WHERE role IN ('administrator', 'staf')");
                $staffIds = array_map('intval', $staffStmt->fetchAll(PDO::FETCH_COLUMN));
                sendUserNotification($pdo, $staffIds, 'service', __t('dash.support.notif_new_ticket', 'Tiket bantuan baru'), __tf('dash.support.notif_ticket_number', ['code' => $ticketCode], 'Nomor tiket: :code'), 'support_tickets.php?id=' . $ticketId);
                header('Location: support_tickets.php?id=' . $ticketId . '&created=1');
                exit;
            } elseif ($action === 'reply' || $action === 'update_status' || $action === 'feedback') {
                $postedTicketId = filter_var($_POST['ticket_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$postedTicketId) {
                    throw new InvalidArgumentException(__t('dash.support.err_ticket_invalid', 'Tiket tidak valid.'));
                }
                $stmt = $pdo->prepare('SELECT * FROM support_tickets WHERE id = ?');
                $stmt->execute([$postedTicketId]);
                $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$ticket || (!$staff && (int)$ticket['requester_id'] !== $userId)) {
                    http_response_code(404);
                    throw new RuntimeException(__t('dash.support.ticket_not_found', 'Tiket tidak ditemukan.'));
                }
                if ($action === 'update_status' && $ticket['status'] === 'closed') {
                    throw new RuntimeException(__t('dash.support.err_ticket_closed', 'Tiket yang sudah ditutup tidak dapat diubah.'));
                }

                if ($action === 'reply') {
                    $reply = trim((string)($_POST['message'] ?? ''));
                    if ($reply === '' || mb_strlen($reply) > 10000 || $ticket['status'] === 'closed') {
                        throw new InvalidArgumentException(__t('dash.support.err_reply_invalid', 'Balasan kosong, terlalu panjang, atau tiket sudah ditutup.'));
                    }
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("INSERT INTO support_ticket_messages (ticket_id, user_id, message) VALUES (?, ?, ?)");
                    $stmt->execute([$postedTicketId, $userId, $reply]);
                    if ($staff && $ticket['first_response_at'] === null) {
                        $stmt = $pdo->prepare("UPDATE support_tickets SET first_response_at = NOW(), status = IF(status = 'open', 'in_progress', status), assigned_to = COALESCE(assigned_to, ?) WHERE id = ?");
                        $stmt->execute([$userId, $postedTicketId]);
                    }
                    $stmt = $pdo->prepare("INSERT INTO support_ticket_history (ticket_id, actor_id, event_type, notes) VALUES (?, ?, 'message', 'Public reply added')");
                    $stmt->execute([$postedTicketId, $userId]);
                    $pdo->commit();
                    if ($staff) {
                        sendUserNotification($pdo, [(int)$ticket['requester_id']], 'service', __tf('dash.support.notif_ticket_update', ['code' => $ticket['ticket_code']], 'Pembaruan tiket :code'), __t('dash.support.notif_reply_desc', 'Ada balasan baru pada tiket bantuan.'), 'support_tickets.php?id=' . $postedTicketId);
                    } elseif ((int)($ticket['assigned_to'] ?? 0) > 0) {
                        sendUserNotification($pdo, [(int)$ticket['assigned_to']], 'service', __tf('dash.support.notif_new_reply', ['code' => $ticket['ticket_code']], 'Balasan baru pada tiket :code'), __t('dash.support.notif_requester_info', 'Pemohon menambahkan informasi pada tiket bantuan.'), 'support_tickets.php?id=' . $postedTicketId);
                    } else {
                        $staffStmt = $pdo->query("SELECT id FROM users WHERE role IN ('administrator', 'staf')");
                        $staffIds = array_map('intval', $staffStmt->fetchAll(PDO::FETCH_COLUMN));
                        sendUserNotification($pdo, $staffIds, 'service', __tf('dash.support.notif_new_reply', ['code' => $ticket['ticket_code']], 'Balasan baru pada tiket :code'), __t('dash.support.notif_requester_info', 'Pemohon menambahkan informasi pada tiket bantuan.'), 'support_tickets.php?id=' . $postedTicketId);
                    }
                    header('Location: support_tickets.php?id=' . $postedTicketId . '#conversation');
                    exit;
                }

                if ($action === 'update_status') {
                    if (!$staff) {
                        http_response_code(403);
                        throw new RuntimeException(__t('dash.support.err_status_staff_only', 'Hanya petugas yang dapat mengubah status tiket.'));
                    }
                    $status = $_POST['status'] ?? '';
                    if (!in_array($status, ['in_progress', 'waiting_user', 'resolved', 'closed'], true)) {
                        throw new InvalidArgumentException(__t('dash.support.err_status_invalid', 'Status tiket tidak valid.'));
                    }
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("
                        UPDATE support_tickets
                        SET status = ?, assigned_to = COALESCE(assigned_to, ?),
                            resolved_at = IF(? = 'resolved', NOW(), IF(? IN ('open', 'in_progress', 'waiting_user'), NULL, resolved_at)),
                            closed_at = IF(? = 'closed', NOW(), IF(? = 'resolved', closed_at, NULL))
                        WHERE id = ?
                    ");
                    $stmt->execute([$status, $userId, $status, $status, $status, $status, $postedTicketId]);
                    $stmt = $pdo->prepare("INSERT INTO support_ticket_history (ticket_id, actor_id, event_type, new_value) VALUES (?, ?, 'status', ?)");
                    $stmt->execute([$postedTicketId, $userId, $status]);
                    $pdo->commit();
                    sendUserNotification($pdo, [(int)$ticket['requester_id']], 'service', __t('dash.support.notif_status_title', 'Status tiket diperbarui'), __tf('dash.support.notif_status_desc', ['code' => $ticket['ticket_code'], 'status' => $status], 'Tiket :code sekarang berstatus :status.'), 'support_tickets.php?id=' . $postedTicketId);
                    header('Location: support_tickets.php?id=' . $postedTicketId);
                    exit;
                }

                if ($action === 'feedback') {
                    $rating = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
                    $comment = trim((string)($_POST['feedback_comment'] ?? ''));
                    if ($staff || $ticket['status'] !== 'resolved' || (int)$ticket['requester_id'] !== $userId
                        || $rating === false || $rating < 1 || $rating > 5 || mb_strlen($comment) > 500 || !empty($ticket['feedback_rating'])) {
                        throw new InvalidArgumentException(__t('dash.support.err_feedback_invalid', 'Umpan balik hanya dapat diberikan pemohon untuk tiket selesai; nilai harus 1–5.'));
                    }
                    $stmt = $pdo->prepare("UPDATE support_tickets SET feedback_rating = ?, feedback_comment = ? WHERE id = ? AND requester_id = ? AND status = 'resolved' AND feedback_rating IS NULL");
                    $stmt->execute([$rating, $comment !== '' ? $comment : null, $postedTicketId, $userId]);
                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException(__t('dash.support.err_feedback_dupe', 'Umpan balik tiket ini sudah pernah dicatat.'));
                    }
                    $message = __t('dash.support.feedback_thanks', 'Terima kasih atas umpan balik Anda.');
                }
            } else {
                throw new InvalidArgumentException(__t('dash.support.err_unknown_action', 'Aksi tiket tidak dikenal.'));
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) {
                $errors[] = $e->getMessage();
            } else {
                error_log('Support ticket action failed: ' . $e->getMessage());
                $errors[] = __t('dash.support.err_generic', 'Permintaan tiket gagal diproses. Silakan coba kembali.');
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $message !== '' && !$errors) {
    $_SESSION['support_tickets_flash'] = $message;
    header('Location: support_tickets.php' . ($ticketId > 0 ? '?id=' . $ticketId : ''));
    exit;
}

$ticket = null;
$messages = [];
if ($ticketId > 0) {
    $stmt = $pdo->prepare("
        SELECT t.*, requester.name AS requester_name, assignee.name AS assignee_name
        FROM support_tickets t
        JOIN users requester ON requester.id = t.requester_id
        LEFT JOIN users assignee ON assignee.id = t.assigned_to
        WHERE t.id = ?
    ");
    $stmt->execute([$ticketId]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ticket || (!$staff && (int)$ticket['requester_id'] !== $userId)) {
        http_response_code(404);
        $ticket = null;
        $errors[] = __t('dash.support.ticket_not_found', 'Tiket tidak ditemukan.');
    } else {
        $stmt = $pdo->prepare("
            SELECT m.*, u.name AS sender_name, u.role AS sender_role
            FROM support_ticket_messages m JOIN users u ON u.id = m.user_id
            WHERE m.ticket_id = ? AND m.is_internal = 0 ORDER BY m.created_at
        ");
        $stmt->execute([$ticketId]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$listSql = "
    SELECT t.id, t.ticket_code, t.subject, t.category, t.priority, t.status, t.resolution_due_at, t.created_at, u.name AS requester_name
    FROM support_tickets t JOIN users u ON u.id = t.requester_id
";
$listParams = [];
if (!$staff) {
    $listSql .= ' WHERE t.requester_id = ?';
    $listParams[] = $userId;
}
$listSql .= ' ORDER BY FIELD(t.status, "open", "in_progress", "waiting_user", "resolved", "closed"), t.created_at DESC LIMIT 100';
$stmt = $pdo->prepare($listSql);
$stmt->execute($listParams);
$tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
$slaPolicies = $staff
    ? $pdo->query("SELECT priority, first_response_minutes, resolution_minutes FROM support_sla_policies WHERE category = 'general' AND is_active = 1 ORDER BY FIELD(priority, 'urgent', 'high', 'normal', 'low')")->fetchAll(PDO::FETCH_ASSOC)
    : [];

require_once __DIR__ . '/includes/header.php';
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white"><?= $staff ? htmlspecialchars(__t('dash.support.staff_heading', 'Meja Layanan & Tiket SLA')) : htmlspecialchars(__t('dash.support.user_heading', 'Layanan Bantuan Sekolah')) ?></h1>
        <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('dash.support.subtitle', 'Setiap permintaan memiliki nomor tiket, jejak status, percakapan, target respons, dan target penyelesaian.')) ?></p>
    </header>
    <?php if (!empty($_GET['created'])): ?><div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-200"><?= htmlspecialchars(__t('dash.support.created_success', 'Tiket berhasil dibuat. Simpan nomor tiket untuk tindak lanjut.')) ?></div><?php endif; ?>
    <?php foreach ($errors as $error): ?><div class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
    <?php if ($message !== ''): ?><div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-200"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <?php if ($staff): ?>
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('dash.support.sla_title', 'Kebijakan SLA umum')) ?></h2>
            <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.sla_desc', 'Dipakai seluruh kategori kecuali kebijakan khusus ditambahkan kemudian. Nilai dalam menit.')) ?></p>
            <form method="post" class="mt-3 grid gap-2 sm:grid-cols-4 sm:items-end">
                <?= csrfField() ?><input type="hidden" name="action" value="save_sla_policy">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.priority', 'Prioritas')) ?><select name="priority" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"><?php foreach (['urgent', 'high', 'normal', 'low'] as $priority): ?><option value="<?= $priority ?>"><?= htmlspecialchars($priority) ?></option><?php endforeach; ?></select></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.first_response_minutes', 'Respons awal (menit)')) ?><input type="number" min="1" max="525600" name="first_response_minutes" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.resolution_minutes', 'Penyelesaian (menit)')) ?><input type="number" min="1" max="525600" name="resolution_minutes" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('dash.support.save_sla', 'Simpan SLA')) ?></button>
            </form>
            <div class="mt-3 flex flex-wrap gap-2"><?php foreach ($slaPolicies as $policy): ?><span class="rounded-lg bg-white/5 px-3 py-2 text-xs text-slate-300"><?= htmlspecialchars($policy['priority']) ?> · <?= __t('dash.support.sla_response_short', 'respons') ?> <?= (int)$policy['first_response_minutes'] ?>m · <?= __t('dash.support.sla_resolution_short', 'selesai') ?> <?= (int)$policy['resolution_minutes'] ?>m</span><?php endforeach; ?></div>
        </section>
    <?php endif; ?>

    <?php if ($ticket): ?>
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div><p class="text-xs text-slate-400"><?= htmlspecialchars($ticket['ticket_code']) ?> · <?= htmlspecialchars($ticket['category']) ?> · <?= htmlspecialchars($ticket['priority']) ?></p><h2 class="mt-1 text-lg font-semibold text-white"><?= htmlspecialchars($ticket['subject']) ?></h2></div>
                <span class="rounded-full bg-blue-500/15 px-3 py-1 text-xs text-blue-200"><?= htmlspecialchars($ticket['status']) ?></span>
            </div>
            <p class="mt-4 whitespace-pre-line text-sm text-slate-300"><?= htmlspecialchars($ticket['description']) ?></p>
            <?php $resolutionOverdue = !empty($ticket['resolution_due_at']) && strtotime($ticket['resolution_due_at']) < time() && !in_array($ticket['status'], ['resolved', 'closed'], true); ?>
            <div class="mt-4 grid gap-2 text-xs text-slate-400 sm:grid-cols-3">
                <p><?= htmlspecialchars(__t('dash.support.created_label', 'Dibuat:')) ?> <?= htmlspecialchars($ticket['created_at']) ?></p><p><?= htmlspecialchars(__t('dash.support.first_response_target', 'Respons pertama target:')) ?> <?= htmlspecialchars($ticket['first_response_due_at'] ?? '—') ?></p><p><?= htmlspecialchars(__t('dash.support.resolution_target', 'Penyelesaian target:')) ?> <?= htmlspecialchars($ticket['resolution_due_at'] ?? '—') ?></p>
                <?php if ($resolutionOverdue): ?><p class="font-semibold text-rose-300 sm:col-span-3"><?= htmlspecialchars(__t('dash.support.sla_overdue', 'Tiket melewati target penyelesaian SLA.')) ?></p><?php endif; ?>
            </div>
            <?php if ($staff): ?>
                <form method="post" class="mt-4 flex flex-wrap items-center gap-2">
                    <?= csrfField() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="ticket_id" value="<?= (int)$ticket['id'] ?>">
                    <select name="status" class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                        <?php foreach (['in_progress', 'waiting_user', 'resolved', 'closed'] as $status): ?><option value="<?= $status ?>" <?= $ticket['status'] === $status ? 'selected' : '' ?>><?= htmlspecialchars($status) ?></option><?php endforeach; ?>
                    </select><button class="rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('dash.support.update_status', 'Perbarui status')) ?></button>
                </form>
            <?php endif; ?>
        </section>

        <section id="conversation" class="space-y-3 rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('dash.support.conversation', 'Percakapan')) ?></h2>
            <?php foreach ($messages as $chat): ?>
                <article class="rounded-xl bg-white/5 p-3"><p class="text-xs font-semibold text-blue-200"><?= htmlspecialchars($chat['sender_name']) ?> <span class="font-normal text-slate-500">· <?= htmlspecialchars($chat['created_at']) ?></span></p><p class="mt-2 whitespace-pre-line text-sm text-slate-300"><?= htmlspecialchars($chat['message']) ?></p></article>
            <?php endforeach; ?>
            <?php if (!$messages): ?><p class="text-sm text-slate-500"><?= htmlspecialchars(__t('dash.support.no_replies', 'Belum ada balasan.')) ?></p><?php endif; ?>
            <?php if ($ticket['status'] !== 'closed'): ?>
                <form method="post" class="space-y-2 border-t border-white/5 pt-4">
                    <?= csrfField() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="ticket_id" value="<?= (int)$ticket['id'] ?>">
                    <textarea name="message" rows="3" maxlength="10000" required placeholder="<?= htmlspecialchars(__t('dash.support.reply_placeholder', 'Tulis balasan...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 p-3 text-sm text-white"></textarea>
                    <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('dash.support.send_reply', 'Kirim balasan')) ?></button>
                </form>
            <?php endif; ?>
            <?php if (!$staff && $ticket['status'] === 'resolved' && empty($ticket['feedback_rating'])): ?>
                <form method="post" class="grid gap-2 border-t border-white/5 pt-4 sm:grid-cols-[120px_1fr_auto]">
                    <?= csrfField() ?><input type="hidden" name="action" value="feedback"><input type="hidden" name="ticket_id" value="<?= (int)$ticket['id'] ?>">
                    <select name="rating" required class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"><?php for ($rating = 1; $rating <= 5; $rating++): ?><option value="<?= $rating ?>"><?= $rating ?> / 5</option><?php endfor; ?></select>
                    <input name="feedback_comment" maxlength="500" placeholder="<?= htmlspecialchars(__t('dash.support.feedback_comment_placeholder', 'Komentar opsional'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                    <button class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('dash.support.send_feedback', 'Kirim umpan balik')) ?></button>
                </form>
            <?php endif; ?>
        </section>
    <?php elseif (!$staff): ?>
        <form method="post" class="grid gap-3 rounded-2xl border border-white/10 bg-slate-900/60 p-5 sm:grid-cols-2">
            <?= csrfField() ?><input type="hidden" name="action" value="create">
            <h2 class="font-semibold text-white sm:col-span-2"><?= htmlspecialchars(__t('dash.support.new_request_title', 'Buat permintaan bantuan')) ?></h2>
            <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.subject', 'Subjek')) ?><input name="subject" maxlength="200" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            <div class="grid grid-cols-2 gap-3">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.category', 'Kategori')) ?><select name="category" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"><?php foreach (['general', 'it', 'facilities', 'academic', 'finance', 'other'] as $category): ?><option value="<?= $category ?>"><?= htmlspecialchars($category) ?></option><?php endforeach; ?></select></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('dash.support.priority', 'Prioritas')) ?><select name="priority" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"><option value="normal"><?= htmlspecialchars(__t('dash.support.prio_normal', 'Normal')) ?></option><option value="low"><?= htmlspecialchars(__t('dash.support.prio_low', 'Rendah')) ?></option><option value="high"><?= htmlspecialchars(__t('dash.support.prio_high', 'Tinggi')) ?></option></select></label>
            </div>
            <label class="text-xs text-slate-400 sm:col-span-2"><?= htmlspecialchars(__t('dash.support.problem_description', 'Uraian masalah')) ?><textarea name="description" rows="4" maxlength="10000" required class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 p-3 text-sm text-white"></textarea></label>
            <div id="aiTriageHint" class="hidden rounded-xl border border-cyan-500/20 bg-cyan-500/5 px-3 py-2 text-xs text-cyan-200 sm:col-span-2"></div>
            <button class="w-fit rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white sm:col-span-2"><?= htmlspecialchars(__t('dash.support.send_ticket', 'Kirim tiket')) ?></button>
        </form>
        <script>
        (function () {
            const subject = document.querySelector('form input[name="subject"]');
            const description = document.querySelector('form textarea[name="description"]');
            const category = document.querySelector('form select[name="category"]');
            const priority = document.querySelector('form select[name="priority"]');
            const hint = document.getElementById('aiTriageHint');
            if (!subject || !description || !hint) return;

            const categoryLabels = { general: <?= json_encode(__t('dash.support.cat_general', 'Umum')) ?>, it: <?= json_encode(__t('dash.support.cat_it', 'IT / Sistem')) ?>, facilities: <?= json_encode(__t('dash.support.cat_facilities', 'Sarana & Prasarana')) ?>, academic: <?= json_encode(__t('dash.support.cat_academic', 'Akademik')) ?>, finance: <?= json_encode(__t('dash.support.cat_finance', 'Keuangan')) ?>, other: <?= json_encode(__t('dash.support.cat_other', 'Administrasi')) ?> };
            const priorityLabels = { low: <?= json_encode(__t('dash.support.prio_low', 'Rendah')) ?>, normal: <?= json_encode(__t('dash.support.prio_normal', 'Normal')) ?>, high: <?= json_encode(__t('dash.support.prio_high', 'Tinggi')) ?>, urgent: <?= json_encode(__t('dash.support.prio_urgent', 'Mendesak')) ?> };
            let lastTriage = null;
            let timer = null;

            async function refresh() {
                const s = subject.value.trim();
                const d = description.value.trim();
                if ((s + ' ' + d).trim().length < 8) { hint.classList.add('hidden'); return; }
                try {
                    const res = await fetch('support_tickets.php?action=triage_preview&subject=' + encodeURIComponent(s) + '&description=' + encodeURIComponent(d));
                    const data = await res.json();
                    lastTriage = data;
                    hint.innerHTML = <?= json_encode(__t('dash.support.js_triage_prefix', '<strong>Asisten lokal:</strong> kategori <strong>')) ?> + (categoryLabels[data.category] || data.category) + <?= json_encode(__t('dash.support.js_triage_mid', '</strong>, prioritas <strong>')) ?> + (priorityLabels[data.priority] || data.priority) + <?= json_encode(__t('dash.support.js_triage_end', '</strong>.')) ?> +
                        (data.reason ? ' ' + <?= json_encode(__t('dash.support.js_basis', 'Dasar:')) ?> + ' ' + data.reason + '.' : '') +
                        ' <button type="button" id="aiApplyTriage" class="ml-1 rounded-md border border-cyan-400/30 bg-cyan-400/10 px-2 py-0.5 text-[10px] font-bold text-cyan-200 hover:bg-cyan-400/20">' + <?= json_encode(__t('dash.support.js_apply', 'Terapkan')) ?> + '</button>';
                    hint.classList.remove('hidden');
                    document.getElementById('aiApplyTriage').addEventListener('click', function () {
                        if (!lastTriage) return;
                        if (category && lastTriage.category) category.value = lastTriage.category;
                        if (priority && lastTriage.priority) priority.value = lastTriage.priority === 'urgent' ? 'high' : lastTriage.priority;
                        this.textContent = <?= json_encode(__t('dash.support.js_applied', 'Diterapkan')) ?>;
                        this.disabled = true;
                    });
                } catch (e) { hint.classList.add('hidden'); }
            }
            function schedule() { clearTimeout(timer); timer = setTimeout(refresh, 400); }
            subject.addEventListener('input', schedule);
            description.addEventListener('input', schedule);
        })();
        </script>
    <?php endif; ?>

    <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60">
        <table class="w-full min-w-[700px] text-left text-sm"><thead class="bg-white/5 text-xs uppercase text-slate-400"><tr><th class="p-3"><?= htmlspecialchars(__t('dash.support.table_number_requester', 'Nomor / pemohon')) ?></th><th class="p-3"><?= htmlspecialchars(__t('dash.support.table_subject', 'Subjek')) ?></th><th class="p-3"><?= htmlspecialchars(__t('dash.support.table_priority', 'Prioritas')) ?></th><th class="p-3"><?= htmlspecialchars(__t('dash.support.table_status', 'Status')) ?></th><th class="p-3"><?= htmlspecialchars(__t('dash.support.table_resolution_target', 'Target selesai')) ?></th></tr></thead>
            <tbody class="divide-y divide-white/5"><?php foreach ($tickets as $item): ?><tr>
                <td class="p-3"><a class="font-semibold text-blue-300 hover:text-blue-200" href="support_tickets.php?id=<?= (int)$item['id'] ?>"><?= htmlspecialchars($item['ticket_code']) ?></a><span class="block text-xs text-slate-500"><?= htmlspecialchars($item['requester_name']) ?></span></td>
                <td class="p-3 text-white"><?= htmlspecialchars($item['subject']) ?><span class="block text-xs text-slate-500"><?= htmlspecialchars($item['category']) ?></span></td>
                <td class="p-3 text-slate-300"><?= htmlspecialchars($item['priority']) ?></td><td class="p-3 text-slate-300"><?= htmlspecialchars($item['status']) ?></td><td class="p-3 text-xs <?= !empty($item['resolution_due_at']) && strtotime($item['resolution_due_at']) < time() && !in_array($item['status'], ['resolved', 'closed'], true) ? 'text-rose-300' : 'text-slate-400' ?>"><?= htmlspecialchars($item['resolution_due_at'] ?? '—') ?></td>
            </tr><?php endforeach; ?><?php if (!$tickets): ?><tr><td colspan="5" class="p-6 text-center text-slate-400"><?= htmlspecialchars(__t('dash.support.no_tickets', 'Belum ada tiket.')) ?></td></tr><?php endif; ?></tbody>
        </table>
    </section>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
