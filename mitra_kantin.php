<?php
/**
 * Portal Pendaftaran & Status Kemitraan Kantin Sekolah
 * Manajemen-PHP
 *
 * Publik (tanpa akun): pengajuan kemitraan, cek status, dan mengajukan banding
 * (maksimal 3 kali). Akun mitra dibuat otomatis oleh sistem setelah disetujui
 * administrator/staf.
 */
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/kantin_helper.php';
require_once __DIR__ . '/config/kantin_partner_helper.php';
require_once __DIR__ . '/config/captcha_helper.php';

initKantinPartnerTables($pdo);

$school = getSchoolSettings($pdo);
$message = '';
$message_type = 'success';
$errors = [];
$success_code = '';
$status_result = null;
$status_appeals = [];
$lookup_code = '';
$lookup_email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $honeypot = trim((string)($_POST['website'] ?? ''));

    // Rate limit sederhana per sesi.
    $now = time();
    $rate = $_SESSION['mitra_kantin_rate_limit'] ?? ['start' => $now, 'count' => 0];
    if (!is_array($rate) || $now - (int)($rate['start'] ?? 0) > 60) {
        $rate = ['start' => $now, 'count' => 0];
    }
    $rate['count'] = (int)($rate['count'] ?? 0) + 1;
    $_SESSION['mitra_kantin_rate_limit'] = $rate;

    if ($honeypot !== '') {
        $message = __t('mitra.err_generic');
        $message_type = 'error';
    } elseif ($rate['count'] > 15 || !checkApiRateLimit($pdo, 'mitra_kantin_portal', 15, 60)) {
        $message = __t('mitra.err_rate');
        $message_type = 'error';
    } elseif (!validateCsrfToken()) {
        $message = __t('mitra.err_csrf');
        $message_type = 'error';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'apply_mitra') {
            $validation = kantinPartnerValidateApplication($_POST);
            $errors = $validation['errors'];
            $turnstileToken = isset($_POST['cf-turnstile-response']) && is_string($_POST['cf-turnstile-response']) ? $_POST['cf-turnstile-response'] : null;
            if (!verifyCaptchaToken($pdo, $turnstileToken, $_SERVER['REMOTE_ADDR'] ?? null)) {
                $message = __t('mitra.err_captcha');
                $message_type = 'error';
            } elseif (!$validation['ok']) {
                $message = __t('mitra.err_form');
                $message_type = 'error';
            } else {
                $result = kantinPartnerSubmitApplication($pdo, $validation['clean'], $validation['answers']);
                if ($result['ok']) {
                    $success_code = $result['code'];
                    kantinPartnerNotifyAdmins(
                        $pdo,
                        __t('mitra.notify_new_title'),
                        __tf('mitra.notify_new_body', ['business' => $validation['clean']['business_name'], 'code' => $result['code']])
                    );
                } else {
                    $message = $result['message'];
                    $message_type = 'error';
                }
            }
        } elseif ($action === 'check_status') {
            $lookup_code = strtoupper(trim((string)($_POST['application_code'] ?? '')));
            $lookup_email = trim((string)($_POST['email'] ?? ''));
            $status_result = kantinPartnerFindByCodeAndEmail($pdo, $lookup_code, $lookup_email);
            if (!$status_result) {
                $message = __t('mitra.err_not_found');
                $message_type = 'error';
            } else {
                $status_appeals = kantinPartnerAppeals($pdo, (int)$status_result['id']);
            }
        } elseif ($action === 'submit_appeal') {
            $lookup_code = strtoupper(trim((string)($_POST['application_code'] ?? '')));
            $lookup_email = trim((string)($_POST['email'] ?? ''));
            $result = kantinPartnerSubmitAppeal($pdo, $lookup_code, $lookup_email, (string)($_POST['appeal_reason'] ?? ''));
            $message = $result['message'];
            $message_type = $result['ok'] ? 'success' : 'error';
            $status_result = kantinPartnerFindByCodeAndEmail($pdo, $lookup_code, $lookup_email);
            if ($status_result) {
                $status_appeals = kantinPartnerAppeals($pdo, (int)$status_result['id']);
                if ($result['ok']) {
                    kantinPartnerNotifyAdmins($pdo, __t('mitra.notify_appeal_title'), __tf('mitra.notify_appeal_body', ['business' => $status_result['business_name'], 'code' => $lookup_code]));
                }
            }
        }
    }
}

$postedAnswers = is_array($_POST['answers'] ?? null) ? $_POST['answers'] : [];
$fieldValue = static function (string $key): string {
    return htmlspecialchars(trim((string)($_POST[$key] ?? '')));
};
$answerValue = static function (string $key) use ($postedAnswers): string {
    return htmlspecialchars(trim((string)($postedAnswers[$key] ?? '')));
};
$fieldError = static function (string $key) use ($errors): string {
    return isset($errors[$key]) ? '<p class="mt-1 text-xs text-rose-400">' . htmlspecialchars($errors[$key]) . '</p>' : '';
};

$inputClass = 'w-full rounded-xl border border-white/10 bg-slate-900 px-3.5 py-2.5 text-sm text-slate-100 placeholder-slate-500 focus:border-emerald-500 focus:outline-none';
$labelClass = 'mb-1 block text-xs font-semibold text-slate-300';

$questions = kantinPartnerQuestions();
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('mitra.title')) ?> - <?= htmlspecialchars($school['school_name'] ?? 'Sekolah') ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Plus Jakarta Sans', sans-serif; }</style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased selection:bg-emerald-500 selection:text-white">
    <?php
    $base_path = '';
    $nav_active = 'mitra_kantin';
    require_once __DIR__ . '/includes/navbar.php';
    ?>

    <main class="mx-auto max-w-5xl px-4 py-8 sm:px-6 sm:py-12 space-y-6">
        <div class="rounded-3xl border border-emerald-500/20 bg-gradient-to-br from-emerald-950/60 via-slate-900 to-slate-950 p-6 sm:p-8">
            <div class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-500/20 text-emerald-300"><i class="fa-solid fa-store text-lg"></i></span>
                <div>
                    <h1 class="text-xl font-extrabold text-white sm:text-2xl"><?= htmlspecialchars(__t('mitra.heading')) ?></h1>
                    <p class="text-xs text-slate-400"><?= htmlspecialchars(__tf('mitra.subtitle', ['school' => $school['school_name'] ?? 'sekolah'])) ?></p>
                </div>
            </div>
            <p class="mt-4 text-sm text-slate-300 leading-relaxed">
                <?= htmlspecialchars(__t('mitra.intro')) ?>
            </p>
            <div class="mt-4 grid gap-2 text-xs text-slate-400 sm:grid-cols-3">
                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><strong class="text-slate-200"><?= htmlspecialchars(__t('mitra.fact_appeal')) ?></strong> <?= htmlspecialchars(__t('mitra.fact_appeal_desc')) ?></div>
                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><strong class="text-slate-200"><?= htmlspecialchars(__t('mitra.fact_account')) ?></strong> <?= htmlspecialchars(__t('mitra.fact_account_desc')) ?></div>
                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><strong class="text-slate-200"><?= htmlspecialchars(__t('mitra.fact_permit')) ?></strong> <?= htmlspecialchars(__t('mitra.fact_permit_desc')) ?></div>
            </div>
        </div>

        <?php if ($message !== ''): ?>
            <div class="rounded-xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if ($success_code !== ''): ?>
            <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-200">
                <p class="font-bold"><?= htmlspecialchars(__t('mitra.success_title')) ?></p>
                <p class="mt-1"><?= htmlspecialchars(__t('mitra.success_code')) ?> <span class="rounded bg-slate-950 px-2 py-0.5 font-mono text-base font-bold text-emerald-300"><?= htmlspecialchars($success_code) ?></span></p>
                <p class="mt-1 text-xs text-emerald-300/80"><?= htmlspecialchars(__t('mitra.success_hint')) ?></p>
            </div>
        <?php endif; ?>

        <!-- ============================ FORM PENGAJUAN ============================ -->
        <section class="rounded-2xl border border-white/10 bg-slate-900/70 p-5 sm:p-6">
            <h2 class="text-base font-bold text-white"><i class="fa-solid fa-file-signature mr-2 text-emerald-400"></i><?= htmlspecialchars(__t('mitra.form_title')) ?></h2>
            <form method="POST" class="mt-4 space-y-5">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="apply_mitra">
                <input type="text" name="website" value="" class="hidden" tabindex="-1" autocomplete="off" aria-hidden="true">

                <div>
                    <h3 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('mitra.section_applicant')) ?></h3>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_name')) ?></label>
                            <input type="text" name="applicant_name" required value="<?= $fieldValue('applicant_name') ?>" class="<?= $inputClass ?>">
                            <?= $fieldError('applicant_name') ?>
                        </div>
                        <div>
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_email')) ?></label>
                            <input type="email" name="applicant_email" required value="<?= $fieldValue('applicant_email') ?>" class="<?= $inputClass ?>">
                            <?= $fieldError('applicant_email') ?>
                        </div>
                        <div>
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_phone')) ?></label>
                            <input type="text" name="applicant_phone" required value="<?= $fieldValue('applicant_phone') ?>" class="<?= $inputClass ?>">
                            <?= $fieldError('applicant_phone') ?>
                        </div>
                        <div>
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_nik')) ?></label>
                            <input type="text" name="identity_no" inputmode="numeric" maxlength="16" value="<?= $fieldValue('identity_no') ?>" class="<?= $inputClass ?>">
                            <?= $fieldError('identity_no') ?>
                        </div>
                    </div>
                </div>

                <div>
                    <h3 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('mitra.section_business')) ?></h3>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_business')) ?></label>
                            <input type="text" name="business_name" required value="<?= $fieldValue('business_name') ?>" class="<?= $inputClass ?>">
                            <?= $fieldError('business_name') ?>
                        </div>
                        <div>
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_business_type')) ?></label>
                            <input type="text" name="business_type" value="<?= $fieldValue('business_type') ?>" placeholder="<?= htmlspecialchars(__t('mitra.placeholder_business_type')) ?>" class="<?= $inputClass ?>">
                        </div>
                    </div>
                    <div class="mt-3">
                        <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_address')) ?></label>
                        <textarea name="business_address" rows="2" required class="<?= $inputClass ?>"><?= $fieldValue('business_address') ?></textarea>
                        <?= $fieldError('business_address') ?>
                    </div>
                    <div class="mt-3">
                        <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.label_document')) ?></label>
                        <input type="url" name="document_url" value="<?= $fieldValue('document_url') ?>" placeholder="https://..." class="<?= $inputClass ?>">
                        <?= $fieldError('document_url') ?>
                    </div>
                </div>

                <div>
                    <h3 class="mb-2 text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('mitra.section_questions')) ?></h3>
                    <div class="space-y-3">
                        <?php foreach ($questions as $key => $question): ?>
                            <?php $errorKey = 'answers_' . $key; ?>
                            <div class="rounded-xl border border-white/10 bg-slate-950/50 p-3">
                                <label class="block text-xs font-semibold text-slate-300"><?= htmlspecialchars($question['label']) ?><?= $question['required'] ? ' *' : '' ?></label>
                                <?php if ($question['type'] === 'textarea'): ?>
                                    <textarea name="answers[<?= $key ?>]" rows="2" class="mt-1.5 <?= $inputClass ?>"><?= $answerValue($key) ?></textarea>
                                <?php elseif ($question['type'] === 'select'): ?>
                                    <select name="answers[<?= $key ?>]" class="mt-1.5 <?= $inputClass ?>">
                                        <option value=""><?= htmlspecialchars(__t('mitra.select_placeholder')) ?></option>
                                        <?php foreach ($question['options'] as $optionValue => $optionLabel): ?>
                                            <option value="<?= htmlspecialchars($optionValue) ?>" <?= ($postedAnswers[$key] ?? '') === $optionValue ? 'selected' : '' ?>><?= htmlspecialchars($optionLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php elseif ($question['type'] === 'checkbox'): ?>
                                    <label class="mt-1.5 flex items-start gap-2 text-xs text-slate-300">
                                        <input type="checkbox" name="answers[<?= $key ?>]" value="1" <?= ($postedAnswers[$key] ?? '') === '1' ? 'checked' : '' ?> class="mt-0.5 rounded border-white/20 bg-slate-900">
                                        <span><?= htmlspecialchars(__t('mitra.consent_checkbox')) ?></span>
                                    </label>
                                <?php elseif ($question['type'] === 'number'): ?>
                                    <input type="number" name="answers[<?= $key ?>]" min="0" value="<?= $answerValue($key) ?>" class="mt-1.5 <?= $inputClass ?>">
                                <?php else: ?>
                                    <input type="text" name="answers[<?= $key ?>]" value="<?= $answerValue($key) ?>" class="mt-1.5 <?= $inputClass ?>">
                                <?php endif; ?>
                                <?= $fieldError($errorKey) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-200">
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="consent" value="1" <?= ($_POST['consent'] ?? '') === '1' ? 'checked' : '' ?> class="mt-0.5 rounded border-amber-400/40 bg-slate-900">
                        <span><?= htmlspecialchars(__t('mitra.consent_text')) ?></span>
                    </label>
                    <?= $fieldError('consent') ?>
                </div>

                <div class="self-center"><?= captchaWidgetHtml($pdo) ?></div>

                <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white transition hover:bg-emerald-500 sm:w-auto sm:px-8">
                    <i class="fa-solid fa-paper-plane mr-1"></i> <?= htmlspecialchars(__t('mitra.submit')) ?>
                </button>
            </form>
        </section>

        <!-- ============================ CEK STATUS / BANDING ============================ -->
        <section class="rounded-2xl border border-white/10 bg-slate-900/70 p-5 sm:p-6" id="status">
            <h2 class="text-base font-bold text-white"><i class="fa-solid fa-magnifying-glass mr-2 text-sky-400"></i><?= htmlspecialchars(__t('mitra.status_title')) ?></h2>
            <form method="POST" class="mt-4 grid gap-3 sm:grid-cols-3 sm:items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="check_status">
                <div>
                    <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.status_code')) ?></label>
                    <input type="text" name="application_code" required value="<?= htmlspecialchars($lookup_code) ?>" placeholder="MKT-YYYYMMDD-XXXXXX" class="<?= $inputClass ?>">
                </div>
                <div>
                    <label class="<?= $labelClass ?>"><?= htmlspecialchars(__t('mitra.status_email')) ?></label>
                    <input type="email" name="email" required value="<?= htmlspecialchars($lookup_email) ?>" class="<?= $inputClass ?>">
                </div>
                <button type="submit" class="rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-sky-500"><?= htmlspecialchars(__t('mitra.status_check')) ?></button>
            </form>

            <?php if ($status_result): ?>
                <div class="mt-5 rounded-2xl border border-white/10 bg-slate-950/60 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <div class="text-sm font-bold text-white"><?= htmlspecialchars($status_result['business_name']) ?></div>
                            <div class="text-xs text-slate-400"><?= htmlspecialchars($status_result['application_code']) ?> &middot; <?= htmlspecialchars(__t('mitra.status_submitted')) ?> <?= htmlspecialchars(formatI18nDate($status_result['created_at'], 'medium')) ?></div>
                        </div>
                        <span class="rounded-full border px-3 py-1 text-[11px] font-bold <?= kantinPartnerStatusBadge((string)$status_result['status']) ?>">
                            <?= htmlspecialchars(kantinPartnerStatusLabel((string)$status_result['status'])) ?>
                        </span>
                    </div>

                    <?php if (!empty($status_result['decision_note'])): ?>
                        <div class="mt-3 rounded-xl border border-white/10 bg-white/5 p-3 text-xs text-slate-300">
                            <strong class="text-slate-200"><?= htmlspecialchars(__t('mitra.status_committee_note')) ?></strong> <?= htmlspecialchars((string)$status_result['decision_note']) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($status_result['status'] === 'approved'): ?>
                        <div class="mt-3 grid gap-2 text-xs sm:grid-cols-2">
                            <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-emerald-200">
                                <div class="font-bold"><?= htmlspecialchars(__t('mitra.permit_issued')) ?></div>
                                <div><?= htmlspecialchars(__t('mitra.permit_number')) ?> <span class="font-mono"><?= htmlspecialchars((string)$status_result['permit_number']) ?></span></div>
                                <div><?= htmlspecialchars(__t('mitra.permit_valid')) ?> <?= htmlspecialchars(formatI18nDate((string)$status_result['permit_valid_until'], 'medium')) ?></div>
                                <a class="mt-1 inline-block underline" href="verify_mitra_kantin.php?code=<?= urlencode((string)$status_result['permit_code']) ?>" target="_blank"><?= htmlspecialchars(__t('mitra.permit_verify')) ?></a>
                            </div>
                            <div class="rounded-xl border border-white/10 bg-white/5 p-3 text-slate-300">
                                <?= htmlspecialchars(__t('mitra.account_note')) ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($status_appeals): ?>
                        <div class="mt-4">
                            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('mitra.appeal_history')) ?></h4>
                            <ul class="mt-2 space-y-2">
                                <?php foreach ($status_appeals as $appeal): ?>
                                    <li class="rounded-xl border border-white/10 bg-white/5 p-3 text-xs">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-bold text-slate-200"><?= htmlspecialchars(__tf('mitra.appeal_no', ['number' => (int)$appeal['appeal_no']])) ?></span>
                                            <span class="rounded-full px-2 py-0.5 font-bold <?= $appeal['status'] === 'approved' ? 'bg-emerald-500/15 text-emerald-300' : ($appeal['status'] === 'rejected' ? 'bg-rose-500/15 text-rose-300' : 'bg-amber-500/15 text-amber-300') ?>"><?= htmlspecialchars(ucfirst((string)$appeal['status'])) ?></span>
                                        </div>
                                        <p class="mt-1 text-slate-300"><?= nl2br(htmlspecialchars((string)$appeal['reason'])) ?></p>
                                        <?php if (!empty($appeal['decision_note'])): ?><p class="mt-1 text-slate-400"><?= htmlspecialchars(__t('mitra.appeal_decision')) ?> <?= htmlspecialchars((string)$appeal['decision_note']) ?></p><?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <?php if (kantinPartnerCanAppeal($status_result)): ?>
                        <form method="POST" class="mt-4 space-y-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="submit_appeal">
                            <input type="hidden" name="application_code" value="<?= htmlspecialchars((string)$status_result['application_code']) ?>">
                            <input type="hidden" name="email" value="<?= htmlspecialchars((string)$status_result['applicant_email']) ?>">
                            <label class="<?= $labelClass ?>"><?= htmlspecialchars(__tf('mitra.appeal_reason_label', ['remaining' => kantinPartnerAppealRemaining($status_result)])) ?></label>
                            <textarea name="appeal_reason" rows="3" required class="<?= $inputClass ?>"></textarea>
                            <button type="submit" class="rounded-xl bg-amber-600 px-4 py-2 text-sm font-bold text-white transition hover:bg-amber-500"><?= htmlspecialchars(__t('mitra.appeal_submit')) ?></button>
                        </form>
                    <?php elseif ($status_result['status'] === 'exhausted'): ?>
                        <div class="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-200">
                            <?= htmlspecialchars(__t('mitra.exhausted')) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
