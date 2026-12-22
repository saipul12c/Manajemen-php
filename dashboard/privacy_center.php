<?php
require_once __DIR__ . '/../config/database.php';
requireLogin();

$userId = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$isAdministrator = $role === 'administrator';
$errors = [];
$message = $_SESSION['privacy_center_flash'] ?? '';
unset($_SESSION['privacy_center_flash']);
$consentPurposes = [
    'school_communications' => __t('privacy.purpose_school'),
    'optional_analytics' => __t('privacy.purpose_analytics'),
];
$policyVersion = '2026-01';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $errors[] = __t('privacy.err_csrf');
    } elseif (($_POST['action'] ?? '') === 'consent') {
        $purpose = $_POST['purpose'] ?? '';
        $status = $_POST['status'] ?? '';
        if (!isset($consentPurposes[$purpose]) || !in_array($status, ['granted', 'revoked'], true)) {
            $errors[] = __t('privacy.err_consent_invalid');
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO privacy_consents (user_id, purpose, policy_version, status, source, recorded_by, granted_at, revoked_at)
                VALUES (?, ?, ?, ?, 'portal', ?, IF(? = 'granted', NOW(), NULL), IF(? = 'revoked', NOW(), NULL))
            ");
            $stmt->execute([$userId, $purpose, $policyVersion, $status, $userId, $status, $status]);
            $message = $status === 'granted' ? __t('privacy.msg_granted') : __t('privacy.msg_revoked');
        }
    } elseif (($_POST['action'] ?? '') === 'retention') {
        if (!$isAdministrator) {
            http_response_code(403);
            $errors[] = __t('privacy.err_admin_only');
        } else {
            $recordType = trim((string)($_POST['record_type'] ?? ''));
            $days = filter_var($_POST['retention_days'] ?? null, FILTER_VALIDATE_INT);
            $autoDelete = isset($_POST['auto_delete_enabled']) ? 1 : 0;
            if ($recordType === '' || mb_strlen($recordType) > 80 || $days === false || $days < 0 || $days > 36500 || ($autoDelete === 1 && $days === 0)) {
                $errors[] = __t('privacy.err_retention_invalid');
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO data_retention_policies (record_type, retention_days, auto_delete_enabled, updated_by)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE retention_days = VALUES(retention_days), auto_delete_enabled = VALUES(auto_delete_enabled), updated_by = VALUES(updated_by)
                ");
                $stmt->execute([$recordType, $days, $autoDelete, $userId]);
                $message = $autoDelete === 1
                    ? __t('privacy.msg_retention_auto')
                    : __t('privacy.msg_retention_manual');
            }
        }
    } else {
        $errors[] = __t('privacy.err_unknown');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $message !== '' && !$errors) {
    $_SESSION['privacy_center_flash'] = $message;
    header('Location: privacy_center.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT purpose, status, policy_version, granted_at, revoked_at, created_at
    FROM privacy_consents
    WHERE user_id = ? ORDER BY created_at DESC, id DESC
");
$stmt->execute([$userId]);
$consentRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$currentConsents = [];
foreach ($consentRows as $consentRow) {
    if (!isset($currentConsents[$consentRow['purpose']])) {
        $currentConsents[$consentRow['purpose']] = $consentRow;
    }
}

$retentionPolicies = [];
$accessLogs = [];
if ($isAdministrator) {
    $retentionPolicies = $pdo->query('SELECT record_type, retention_days, auto_delete_enabled, updated_at FROM data_retention_policies ORDER BY record_type')->fetchAll(PDO::FETCH_ASSOC);
    $accessLogs = $pdo->query("
        SELECT l.*, actor.name AS actor_name, subject.name AS subject_name
        FROM privacy_access_logs l
        LEFT JOIN users actor ON actor.id = l.actor_id
        JOIN users subject ON subject.id = l.subject_user_id
        ORDER BY l.created_at DESC LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('privacy.heading')) ?></h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-400"><?= htmlspecialchars(__t('privacy.subtitle')) ?></p>
    </header>
    <?php foreach ($errors as $error): ?><div class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200"><?= htmlspecialchars($error) ?></div><?php endforeach; ?>
    <?php if ($message !== ''): ?><div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-200"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('privacy.consent_title')) ?></h2>
        <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars(__t('privacy.consent_desc')) ?></p>
        <div class="mt-4 divide-y divide-white/5">
            <?php foreach ($consentPurposes as $purpose => $label): $current = $currentConsents[$purpose] ?? null; ?>
                <div class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div><p class="font-medium text-white"><?= htmlspecialchars($label) ?></p><p class="text-xs text-slate-500"><?= htmlspecialchars(__t('privacy.status')) ?> <?= htmlspecialchars($current['status'] ?? __t('privacy.not_granted')) ?><?= $current ? ' · ' . htmlspecialchars(__t('privacy.policy')) . ' ' . htmlspecialchars($current['policy_version']) : '' ?></p></div>
                    <div class="flex gap-2">
                        <form method="post"><?= csrfField() ?><input type="hidden" name="action" value="consent"><input type="hidden" name="purpose" value="<?= htmlspecialchars($purpose) ?>"><input type="hidden" name="status" value="granted"><button class="rounded-lg border border-emerald-400/20 px-3 py-2 text-xs text-emerald-200"><?= htmlspecialchars(__t('privacy.approve')) ?></button></form>
                        <form method="post"><?= csrfField() ?><input type="hidden" name="action" value="consent"><input type="hidden" name="purpose" value="<?= htmlspecialchars($purpose) ?>"><input type="hidden" name="status" value="revoked"><button class="rounded-lg border border-rose-400/20 px-3 py-2 text-xs text-rose-200"><?= htmlspecialchars(__t('privacy.revoke')) ?></button></form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($consentRows): ?><details class="mt-2 text-xs text-slate-400"><summary class="cursor-pointer"><?= htmlspecialchars(__t('privacy.history')) ?></summary><ul class="mt-2 space-y-1"><?php foreach ($consentRows as $row): ?><li><?= htmlspecialchars($row['purpose'] . ' · ' . $row['status'] . ' · ' . $row['created_at'] . ' · ' . $row['policy_version']) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
    </section>

    <?php if ($isAdministrator): ?>
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="font-semibold text-white"><?= htmlspecialchars(__t('privacy.retention_title')) ?></h2>
            <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars(__t('privacy.retention_desc')) ?></p>
            <form method="post" class="mt-4 grid gap-3 sm:grid-cols-[1fr_160px_auto_auto]">
                <?= csrfField() ?><input type="hidden" name="action" value="retention">
                <input name="record_type" maxlength="80" required placeholder="<?= htmlspecialchars(__t('privacy.record_type_placeholder')) ?>" class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                <input type="number" name="retention_days" min="0" max="36500" required placeholder="<?= htmlspecialchars(__t('privacy.days_placeholder')) ?>" class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                <label class="flex items-center gap-2 text-xs text-rose-200 cursor-pointer"><input type="checkbox" name="auto_delete_enabled" value="1" class="h-4 w-4 accent-rose-500"> <?= htmlspecialchars(__t('privacy.auto_delete')) ?></label>
                <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white"><?= htmlspecialchars(__t('privacy.save_policy')) ?></button>
            </form>
            <div class="mt-4 overflow-x-auto"><table class="w-full min-w-[400px] text-left text-sm"><thead class="text-xs text-slate-500"><tr><th class="p-2"><?= htmlspecialchars(__t('privacy.th_record_type')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_days')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_auto_delete')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_updated')) ?></th></tr></thead><tbody class="divide-y divide-white/5">
                <?php foreach ($retentionPolicies as $policy): ?><tr><td class="p-2 text-white"><?= htmlspecialchars($policy['record_type']) ?></td><td class="p-2 text-slate-300"><?= (int)$policy['retention_days'] ?></td><td class="p-2 <?= (int)$policy['auto_delete_enabled'] === 1 ? 'text-rose-300 font-semibold' : 'text-emerald-300' ?>"><?= (int)$policy['auto_delete_enabled'] === 1 ? htmlspecialchars(__t('privacy.status_active')) : htmlspecialchars(__t('privacy.status_inactive')) ?></td><td class="p-2 text-xs text-slate-500"><?= htmlspecialchars($policy['updated_at']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </section>
        <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="mb-3 font-semibold text-white"><?= htmlspecialchars(__t('privacy.access_log_title')) ?></h2>
            <table class="w-full min-w-[700px] text-left text-xs"><thead class="text-slate-500"><tr><th class="p-2"><?= htmlspecialchars(__t('privacy.th_time')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_user')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_subject')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_category')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_action')) ?></th><th class="p-2"><?= htmlspecialchars(__t('privacy.th_reason')) ?></th></tr></thead><tbody class="divide-y divide-white/5">
                <?php foreach ($accessLogs as $log): ?><tr><td class="p-2 text-slate-400"><?= htmlspecialchars($log['created_at']) ?></td><td class="p-2 text-slate-300"><?= htmlspecialchars($log['actor_name'] ?? __t('privacy.system')) ?></td><td class="p-2 text-slate-300"><?= htmlspecialchars($log['subject_name']) ?></td><td class="p-2 text-slate-300"><?= htmlspecialchars($log['data_category']) ?></td><td class="p-2 text-slate-300"><?= htmlspecialchars($log['action']) ?></td><td class="p-2 text-slate-500"><?= htmlspecialchars($log['reason'] ?? '') ?></td></tr><?php endforeach; ?>
                <?php if (!$accessLogs): ?><tr><td colspan="6" class="p-4 text-slate-500"><?= htmlspecialchars(__t('privacy.no_logs')) ?></td></tr><?php endif; ?>
            </tbody></table>
        </section>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
