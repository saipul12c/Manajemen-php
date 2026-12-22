<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/kantin_helper.php';
requireRole(['orang_tua']);
initKantinTables($pdo);

$parentId = (int)$_SESSION['user_id'];
$error = '';
$children = [];

try {
    $stmt = $pdo->prepare("
        SELECT u.id, u.name, u.nisn, u.class_id, c.name AS class_name
        FROM parent_students ps
        JOIN users u ON u.id = ps.student_id AND u.role = 'siswa'
        LEFT JOIN classes c ON c.id = u.class_id
        WHERE ps.parent_id = ?
        ORDER BY u.name
    ");
    $stmt->execute([$parentId]);
    $children = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($children as &$child) {
        $studentId = (int)$child['id'];
        recordSensitiveDataAccess($pdo, $studentId, 'student_summary', 'view', 'Parent overview');

        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS school_days,
                   SUM(CASE WHEN status = 'alpa' THEN 1 ELSE 0 END) AS unexcused,
                   SUM(CASE WHEN status IN ('hadir', 'terlambat') THEN 1 ELSE 0 END) AS attended
            FROM student_attendance
            WHERE student_id = ? AND `date` >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ");
        $stmt->execute([$studentId]);
        $child['attendance'] = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("
            SELECT AVG(score) AS average_score, COUNT(score) AS assessment_count
            FROM (
                SELECT s.score
                FROM assignment_submissions s
                WHERE s.student_id = ? AND s.score IS NOT NULL AND s.updated_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
                UNION ALL
                SELECT es.score
                FROM exam_submissions es
                WHERE es.student_id = ? AND es.submitted_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)
            ) scores
        ");
        $stmt->execute([$studentId, $studentId]);
        $child['academics'] = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS open_bills, COALESCE(SUM(amount), 0) AS balance
            FROM student_bills
            WHERE student_id = ? AND status != 'lunas'
        ");
        $stmt->execute([$studentId]);
        $child['finance'] = $stmt->fetch(PDO::FETCH_ASSOC);

        $child['wallet'] = ['balance' => 0.0, 'daily_limit' => null, 'spent_today' => 0.0];
        try {
            $stmtWallet = $pdo->prepare("SELECT balance, daily_spend_limit FROM student_savings_accounts WHERE student_id = ? LIMIT 1");
            $stmtWallet->execute([$studentId]);
            $walletRow = $stmtWallet->fetch(PDO::FETCH_ASSOC) ?: [];
            $spent = kantinSpentByStudent($pdo, $studentId);
            $child['wallet'] = [
                'balance' => (float)($walletRow['balance'] ?? 0),
                'daily_limit' => isset($walletRow['daily_spend_limit']) && $walletRow['daily_spend_limit'] !== null ? (float)$walletRow['daily_spend_limit'] : null,
                'spent_today' => $spent['daily'],
            ];
        } catch (Throwable $e_wallet) {
            error_log('Parent wallet summary failed: ' . $e_wallet->getMessage());
        }
    }
    unset($child);
} catch (Throwable $e) {
    error_log('Parent overview failed: ' . $e->getMessage());
    $error = __t('parent.load_error');
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('parent.heading')) ?></h1>
        <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('parent.subtitle')) ?></p>
    </header>

    <?php if ($error !== ''): ?>
        <div class="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200"><?= htmlspecialchars($error) ?></div>
    <?php elseif (!$children): ?>
        <div class="rounded-xl border border-white/10 bg-slate-900/60 p-6 text-sm text-slate-300">
            <?= htmlspecialchars(__t('parent.no_children')) ?>
        </div>
    <?php else: ?>
        <div class="grid gap-4 xl:grid-cols-2">
            <?php foreach ($children as $child): ?>
                <?php
                $attendance = $child['attendance'];
                $academics = $child['academics'];
                $finance = $child['finance'];
                $wallet = $child['wallet'] ?? ['balance' => 0.0, 'daily_limit' => null, 'spent_today' => 0.0];
                ?>
                <article class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-white"><?= htmlspecialchars($child['name']) ?></h2>
                            <p class="text-xs text-slate-400">
                                <?= htmlspecialchars($child['class_name'] ?? __t('parent.class_unset')) ?>
                                <?php if (!empty($child['nisn'])): ?> · NISN <?= htmlspecialchars($child['nisn']) ?><?php endif; ?>
                            </p>
                        </div>
                        <a href="admin/student_360.php?id=<?= (int)$child['id'] ?>" class="rounded-lg border border-blue-400/20 bg-blue-500/10 px-3 py-2 text-xs font-semibold text-blue-200 hover:bg-blue-500/20"><?= htmlspecialchars(__t('parent.view_profile')) ?></a>
                    </div>
                    <div class="mt-5 grid gap-3 sm:grid-cols-2">
                        <div class="rounded-xl bg-white/5 p-3">
                            <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('parent.attendance')) ?></p>
                            <p class="mt-1 font-semibold text-white">
                                <?= htmlspecialchars(__tf('parent.attended', ['count' => (int)($attendance['attended'] ?? 0)])) ?>
                                <span class="text-xs font-normal text-slate-400"><?= htmlspecialchars(__tf('parent.records', ['count' => (int)($attendance['school_days'] ?? 0)])) ?></span>
                            </p>
                            <p class="mt-1 text-[11px] text-amber-300"><?= htmlspecialchars(__tf('parent.unexcused', ['count' => (int)($attendance['unexcused'] ?? 0)])) ?></p>
                        </div>
                        <div class="rounded-xl bg-white/5 p-3">
                            <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('parent.grades')) ?></p>
                            <p class="mt-1 font-semibold text-white">
                                <?= $academics['average_score'] !== null ? number_format((float)$academics['average_score'], 1) . '/100' : htmlspecialchars(__t('parent.no_grades')) ?>
                            </p>
                            <p class="mt-1 text-[11px] text-slate-500"><?= htmlspecialchars(__tf('parent.assessments', ['count' => (int)($academics['assessment_count'] ?? 0)])) ?></p>
                        </div>
                        <div class="rounded-xl bg-white/5 p-3">
                            <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('parent.bills')) ?></p>
                            <p class="mt-1 font-semibold text-white"><?= htmlspecialchars(__tf('parent.bill_count', ['count' => (int)($finance['open_bills'] ?? 0)])) ?></p>
                            <p class="mt-1 text-[11px] text-slate-400"><?= htmlspecialchars(formatRupiah((float)($finance['balance'] ?? 0))) ?></p>
                        </div>
                        <div class="rounded-xl bg-white/5 p-3">
                            <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('parent.wallet')) ?></p>
                            <p class="mt-1 font-semibold text-white"><?= htmlspecialchars(formatRupiah((float)$wallet['balance'])) ?></p>
                            <p class="mt-1 text-[11px] text-slate-400">
                                <?= htmlspecialchars(__t('parent.wallet_today')) ?> <?= htmlspecialchars(formatRupiah((float)$wallet['spent_today'])) ?>
                                <?= $wallet['daily_limit'] !== null ? '/ ' . htmlspecialchars(formatRupiah((float)$wallet['daily_limit'])) : '' ?>
                            </p>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="text-xs text-slate-500"><?= htmlspecialchars(__t('parent.disclaimer')) ?></p>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
