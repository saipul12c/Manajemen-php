<?php
/**
 * Verifikasi Publik Surat Izin Mitra Kantin
 * Manajemen-PHP
 */
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/kantin_partner_helper.php';

initKantinPartnerTables($pdo);

$school = getSchoolSettings($pdo);
$code = trim((string)($_GET['code'] ?? ''));
$partner = null;
if ($code !== '') {
    try {
        $stmt = $pdo->prepare("SELECT * FROM kantin_partners WHERE permit_code = ? AND status = 'approved' LIMIT 1");
        $stmt->execute([$code]);
        $partner = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        $partner = null;
    }
}

$today = date('Y-m-d');
$isValid = $partner !== null && !empty($partner['permit_valid_until']) && $partner['permit_valid_until'] >= $today;
$isExpired = $partner !== null && !$isValid;
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('verify_mitra.title')) ?> - <?= htmlspecialchars($school['school_name'] ?? 'Sekolah') ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased">
    <?php
    $base_path = '';
    $nav_active = 'verify_mitra';
    require_once __DIR__ . '/includes/navbar.php';
    ?>

    <main class="mx-auto max-w-2xl px-4 py-10 sm:px-6">
        <div class="rounded-3xl border border-white/10 bg-slate-900/80 p-6 sm:p-8">
            <h1 class="text-xl font-extrabold text-white"><i class="fa-solid fa-shield-halved mr-2 text-sky-400"></i><?= htmlspecialchars(__t('verify_mitra.heading')) ?></h1>
            <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars(__t('verify_mitra.desc')) ?></p>

            <form method="GET" class="mt-4 flex gap-2">
                <input type="text" name="code" value="<?= htmlspecialchars($code) ?>" placeholder="<?= htmlspecialchars(__t('verify_mitra.code_placeholder')) ?>" class="flex-1 rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-sm text-white placeholder-slate-500 focus:border-sky-500 focus:outline-none">
                <button type="submit" class="rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-sky-500"><?= htmlspecialchars(__t('verify_mitra.submit')) ?></button>
            </form>

            <?php if ($code !== ''): ?>
                <div class="mt-5 rounded-2xl border p-4 <?= $isValid ? 'border-emerald-500/30 bg-emerald-500/10' : 'border-rose-500/30 bg-rose-500/10' ?>">
                    <?php if ($isValid): ?>
                        <div class="flex items-center gap-2 text-sm font-bold text-emerald-300"><i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars(__t('verify_mitra.valid')) ?></div>
                    <?php elseif ($isExpired): ?>
                        <div class="flex items-center gap-2 text-sm font-bold text-rose-300"><i class="fa-solid fa-circle-xmark"></i> <?= htmlspecialchars(__t('verify_mitra.expired')) ?></div>
                    <?php else: ?>
                        <div class="flex items-center gap-2 text-sm font-bold text-rose-300"><i class="fa-solid fa-circle-xmark"></i> <?= htmlspecialchars(__t('verify_mitra.not_found')) ?></div>
                    <?php endif; ?>

                    <?php if ($partner): ?>
                        <dl class="mt-3 grid gap-2 text-xs sm:grid-cols-2">
                            <div><dt class="text-slate-400"><?= htmlspecialchars(__t('verify_mitra.business_name')) ?></dt><dd class="font-semibold text-white"><?= htmlspecialchars((string)$partner['business_name']) ?></dd></div>
                            <div><dt class="text-slate-400"><?= htmlspecialchars(__t('verify_mitra.permit_number')) ?></dt><dd class="font-mono text-white"><?= htmlspecialchars((string)$partner['permit_number']) ?></dd></div>
                            <div><dt class="text-slate-400"><?= htmlspecialchars(__t('verify_mitra.issued')) ?></dt><dd class="text-white"><?= htmlspecialchars(formatI18nDate((string)$partner['permit_issued_at'], 'medium')) ?></dd></div>
                            <div><dt class="text-slate-400"><?= htmlspecialchars(__t('verify_mitra.valid_until')) ?></dt><dd class="text-white"><?= htmlspecialchars(formatI18nDate((string)$partner['permit_valid_until'], 'medium')) ?></dd></div>
                        </dl>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <p class="mt-4 text-[11px] text-slate-500"><?= htmlspecialchars(__tf('verify_mitra.disclaimer', ['school' => $school['school_name'] ?? 'sekolah'])) ?></p>
        </div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
