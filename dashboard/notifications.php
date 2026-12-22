<?php
require_once __DIR__ . '/../config/database.php';
requireLogin();

$userId = (int)$_SESSION['user_id'];
$pageTitle = __t('notif_pref.page_title');
$message = $_SESSION['notifications_flash'] ?? '';
unset($_SESSION['notifications_flash']);
$messageType = 'success';
$categories = [
    'announcement' => __t('notif_pref.cat_announcement'),
    'payment' => __t('notif_pref.cat_payment'),
    'academic' => __t('notif_pref.cat_academic'),
    'service' => __t('notif_pref.cat_service'),
    'system' => __t('notif_pref.cat_system'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('notif_pref.msg_csrf');
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'mark_read') {
            $notificationId = (int)($_POST['notification_id'] ?? 0);
            $stmt = $pdo->prepare('UPDATE user_notifications SET read_at = NOW() WHERE id = ? AND user_id = ? AND read_at IS NULL');
            $stmt->execute([$notificationId, $userId]);
            $message = __t('notif_pref.msg_marked');
        } elseif ($action === 'mark_all_read') {
            $stmt = $pdo->prepare('UPDATE user_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL');
            $stmt->execute([$userId]);
            $message = __t('notif_pref.msg_all_marked');
        } elseif ($action === 'save_preferences') {
            $submittedPreferences = $_POST['preferences'] ?? [];
            if (!is_array($submittedPreferences)) {
                $submittedPreferences = [];
            }
            $stmt = $pdo->prepare("
                INSERT INTO notification_preferences (user_id, category, in_app_enabled, push_enabled)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    in_app_enabled = VALUES(in_app_enabled),
                    push_enabled = VALUES(push_enabled)
            ");
            foreach ($categories as $category => $_label) {
                $preference = $submittedPreferences[$category] ?? [];
                $stmt->execute([
                    $userId,
                    $category,
                    isset($preference['in_app']) ? 1 : 0,
                    isset($preference['push']) ? 1 : 0,
                ]);
            }
            $message = __t('notif_pref.msg_prefs_saved');
        } else {
            http_response_code(400);
            $message = __t('notif_pref.msg_unknown');
            $messageType = 'error';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $message !== '' && $messageType === 'success') {
    $_SESSION['notifications_flash'] = $message;
    header('Location: notifications.php');
    exit;
}

$stmtPreferences = $pdo->prepare('SELECT category, in_app_enabled, push_enabled FROM notification_preferences WHERE user_id = ?');
$stmtPreferences->execute([$userId]);
$preferences = [];
foreach ($stmtPreferences->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $preferences[$row['category']] = $row;
}

$stmtNotifications = $pdo->prepare("
    SELECT n.*
    FROM user_notifications n
    LEFT JOIN notification_preferences p ON p.user_id = n.user_id AND p.category = n.category
    WHERE n.user_id = ? AND COALESCE(p.in_app_enabled, 1) = 1
    ORDER BY n.created_at DESC, n.id DESC
    LIMIT 100
");
$stmtNotifications->execute([$userId]);
$notifications = $stmtNotifications->fetchAll(PDO::FETCH_ASSOC);
$unreadCount = 0;
foreach ($notifications as $notification) {
    if ($notification['read_at'] === null) {
        $unreadCount++;
    }
}
$pageCsrfToken = generateCsrfToken();

require_once __DIR__ . '/includes/header.php';
?>

<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('notif_pref.heading')) ?></h1>
            <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('notif_pref.subtitle')) ?></p>
        </div>
        <?php if ($unreadCount > 0): ?>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($pageCsrfToken) ?>">
                <input type="hidden" name="action" value="mark_all_read">
                <button class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm text-slate-200 hover:bg-white/10">
                    <?= htmlspecialchars(__tf('notif_pref.mark_all', ['count' => $unreadCount])) ?>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($message !== ''): ?>
        <div class="rounded-xl border p-4 text-sm <?= $messageType === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <div class="mb-4 flex items-center justify-between">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('notif_pref.history')) ?></h2>
            <span class="text-xs text-slate-400"><?= htmlspecialchars(__tf('notif_pref.count', ['count' => count($notifications)])) ?></span>
        </div>
        <?php if (empty($notifications)): ?>
            <div class="rounded-xl border border-dashed border-white/10 px-4 py-10 text-center text-sm text-slate-400">
                <?= htmlspecialchars(__t('notif_pref.empty')) ?>
            </div>
        <?php else: ?>
            <div class="divide-y divide-white/5">
                <?php foreach ($notifications as $notification): ?>
                    <?php
                    $category = $notification['category'];
                    $label = $categories[$category] ?? __t('notif_pref.cat_system');
                    $targetUrl = (string)($notification['target_url'] ?? '');
                    if ($targetUrl === '' || !preg_match('/^[A-Za-z0-9_./?=&%#-]+$/', $targetUrl) || str_starts_with($targetUrl, '/') || str_contains($targetUrl, '..')) {
                        $targetUrl = 'notifications.php';
                    }
                    $pushStatusLabels = [
                        'not_requested' => __t('notif_pref.push_not_requested'),
                        'pending' => __t('notif_pref.push_pending'),
                        'sent' => __t('notif_pref.push_sent'),
                        'failed' => __t('notif_pref.push_failed'),
                        'skipped' => __t('notif_pref.push_skipped'),
                    ];
                    ?>
                    <article class="flex flex-col gap-3 py-4 sm:flex-row sm:items-start sm:justify-between <?= $notification['read_at'] === null ? 'bg-blue-500/5' : '' ?>">
                        <div class="min-w-0">
                            <div class="mb-1 flex flex-wrap items-center gap-2">
                                <span class="rounded-md bg-white/10 px-2 py-0.5 text-[10px] font-semibold text-slate-300"><?= htmlspecialchars($label) ?></span>
                                <?php if ($notification['read_at'] === null): ?>
                                    <span class="rounded-md bg-blue-500/15 px-2 py-0.5 text-[10px] font-semibold text-blue-300"><?= htmlspecialchars(__t('notif_pref.new')) ?></span>
                                <?php endif; ?>
                                <span class="text-[11px] text-slate-500"><?= htmlspecialchars(formatI18nDate($notification['created_at'])) ?> <?= date('H:i', strtotime($notification['created_at'])) ?></span>
                            </div>
                            <h3 class="font-semibold text-white"><?= htmlspecialchars($notification['title']) ?></h3>
                            <p class="mt-1 whitespace-pre-line text-sm text-slate-300"><?= htmlspecialchars($notification['body']) ?></p>
                            <p class="mt-2 text-[11px] text-slate-500"><?= htmlspecialchars($pushStatusLabels[$notification['push_status']] ?? __t('notif_pref.push_unknown')) ?></p>
                            <a href="<?= htmlspecialchars($targetUrl) ?>" class="mt-2 inline-flex text-xs font-semibold text-blue-300 hover:text-blue-200"><?= htmlspecialchars(__t('notif_pref.open_related')) ?></a>
                        </div>
                        <?php if ($notification['read_at'] === null): ?>
                            <form method="POST" class="shrink-0">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($pageCsrfToken) ?>">
                                <input type="hidden" name="action" value="mark_read">
                                <input type="hidden" name="notification_id" value="<?= (int)$notification['id'] ?>">
                                <button class="rounded-lg border border-white/10 px-3 py-1.5 text-xs text-slate-300 hover:bg-white/5"><?= htmlspecialchars(__t('notif_pref.mark_read')) ?></button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('notif_pref.channel_prefs')) ?></h2>
        <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars(__t('notif_pref.channel_desc')) ?></p>
        <?php if (function_exists('isWebPushConfigured') && !isWebPushConfigured()): ?>
            <p class="mt-2 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-200">
                <?= htmlspecialchars(__t('notif_pref.push_unconfigured')) ?>
            </p>
        <?php endif; ?>
        <form method="POST" class="mt-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($pageCsrfToken) ?>">
            <input type="hidden" name="action" value="save_preferences">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[420px] text-left text-sm">
                    <thead class="text-xs uppercase text-slate-500">
                        <tr>
                            <th class="pb-3"><?= htmlspecialchars(__t('notif_pref.th_category')) ?></th>
                            <th class="pb-3 text-center"><?= htmlspecialchars(__t('notif_pref.th_in_app')) ?></th>
                            <th class="pb-3 text-center"><?= htmlspecialchars(__t('notif_pref.th_push')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        <?php foreach ($categories as $category => $label): ?>
                            <?php $preference = $preferences[$category] ?? ['in_app_enabled' => 1, 'push_enabled' => 1]; ?>
                            <tr>
                                <td class="py-3 text-slate-200"><?= htmlspecialchars($label) ?></td>
                                <td class="py-3 text-center">
                                    <input type="checkbox" name="preferences[<?= htmlspecialchars($category) ?>][in_app]" value="1" <?= (int)$preference['in_app_enabled'] === 1 ? 'checked' : '' ?>>
                                </td>
                                <td class="py-3 text-center">
                                    <input type="checkbox" name="preferences[<?= htmlspecialchars($category) ?>][push]" value="1" <?= (int)$preference['push_enabled'] === 1 ? 'checked' : '' ?>>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button class="mt-4 rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('notif_pref.save')) ?></button>
        </form>
    </section>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
