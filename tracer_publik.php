<?php
/**
 * Tracer Study Publik untuk Alumni.
 *
 * Alumni yang tidak lagi memiliki akun aktif dapat mengisi tracer study
 * setelah memverifikasi diri dengan NISN + email yang terdaftar di
 * alumni_records. Data tersimpan ke tabel yang sama dengan tracer study
 * dashboard (alumni_tracer_studies) sehingga langsung terbaca di laporan
 * akreditasi dan ekspor CSV dashboard/alumni/tracer_study.php.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/captcha_helper.php';

$school = getSchoolSettings($pdo);
$schoolName = $school['school_name'] ?? 'Sekolah';
$dbOffline = function_exists('isDbConnected') && !isDbConnected();
$message = '';
$message_type = '';
$verifiedAlumni = null;

$verifiedId = isset($_SESSION['tracer_verified_alumni_id']) ? (int)$_SESSION['tracer_verified_alumni_id'] : 0;
if ($verifiedId > 0 && !$dbOffline) {
    try {
        $stmt_v = $pdo->prepare("SELECT * FROM alumni_records WHERE id = ? LIMIT 1");
        $stmt_v->execute([$verifiedId]);
        $verifiedAlumni = $stmt_v->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $verifiedAlumni = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($dbOffline) {
        $message = __t('tracer.db_disabled');
        $message_type = 'error';
    } elseif (!empty($_POST['website'])) {
        // Honeypot anti-bot.
        $message = __t('tracer.invalid_request');
        $message_type = 'error';
    } elseif ($action === 'verify_alumni' && validateCsrfToken($_POST['csrf_token'] ?? '')) {
        if (!verifyCaptchaToken($pdo, $_POST['cf-turnstile-response'] ?? null, $_SERVER['REMOTE_ADDR'] ?? null)) {
            $message = __t('tracer.captcha_failed');
            $message_type = 'error';
        } elseif (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'tracer_publik_verify', 10, 60)) {
            $message = __t('tracer.rate_limited');
            $message_type = 'error';
        } else {
            $nisn = trim((string)($_POST['nisn'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $stmt = $pdo->prepare("SELECT * FROM alumni_records WHERE nisn = ? AND LOWER(email) = ? AND status = 'lulus' LIMIT 1");
            $stmt->execute([$nisn, $email]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $_SESSION['tracer_verified_alumni_id'] = (int)$row['id'];
                $verifiedAlumni = $row;
                $message = __t('tracer.verify_success');
                $message_type = 'success';
            } else {
                $message = __t('tracer.verify_failed');
                $message_type = 'error';
            }
        }
    } elseif ($action === 'submit_tracer_public' && validateCsrfToken($_POST['csrf_token'] ?? '')) {
        if (!$verifiedAlumni) {
            $message = __t('tracer.session_missing');
            $message_type = 'error';
        } else {
            $activity = trim((string)($_POST['current_activity'] ?? ''));
            $alignment = trim((string)($_POST['alignment'] ?? 'selaras'));
            if (!in_array($activity, ['kuliah', 'bekerja', 'wirausaha', 'mencari_kerja', 'lainnya'], true)
                || !in_array($alignment, ['sangat_selaras', 'selaras', 'kurang_selaras', 'tidak_selaras'], true)) {
                $message = __t('tracer.invalid_activity');
                $message_type = 'error';
            } else {
                $fields = [
                    'phone' => trim((string)($_POST['phone'] ?? '')),
                    'campus_name' => trim((string)($_POST['campus_name'] ?? '')),
                    'campus_major' => trim((string)($_POST['campus_major'] ?? '')),
                    'degree_level' => trim((string)($_POST['degree_level'] ?? '')),
                    'admission_track' => trim((string)($_POST['admission_track'] ?? '')),
                    'company_name' => trim((string)($_POST['company_name'] ?? '')),
                    'job_title' => trim((string)($_POST['job_title'] ?? '')),
                    'job_sector' => trim((string)($_POST['job_sector'] ?? '')),
                    'income_range' => trim((string)($_POST['income_range'] ?? '')),
                    'business_name' => trim((string)($_POST['business_name'] ?? '')),
                    'business_field' => trim((string)($_POST['business_field'] ?? '')),
                    'business_revenue' => trim((string)($_POST['business_revenue'] ?? '')),
                    'testimonial' => trim((string)($_POST['testimonial'] ?? '')),
                ];
                try {
                    $stmt_existing = $pdo->prepare("SELECT id FROM alumni_tracer_studies WHERE alumni_id = ? LIMIT 1");
                    $stmt_existing->execute([(int)$verifiedAlumni['id']]);
                    $existingId = $stmt_existing->fetchColumn();
                    if ($existingId) {
                        $pdo->prepare("
                            UPDATE alumni_tracer_studies SET phone=?, current_activity=?, campus_name=?, campus_major=?,
                                degree_level=?, admission_track=?, company_name=?, job_title=?, job_sector=?, income_range=?,
                                business_name=?, business_field=?, business_revenue=?, alignment=?, testimonial=?, submitted_at=NOW()
                            WHERE id = ?
                        ")->execute([
                            $fields['phone'] ?: null, $activity, $fields['campus_name'] ?: null, $fields['campus_major'] ?: null,
                            $fields['degree_level'] ?: null, $fields['admission_track'] ?: null, $fields['company_name'] ?: null,
                            $fields['job_title'] ?: null, $fields['job_sector'] ?: null, $fields['income_range'] ?: null,
                            $fields['business_name'] ?: null, $fields['business_field'] ?: null, $fields['business_revenue'] ?: null,
                            $alignment, $fields['testimonial'] ?: null, $existingId,
                        ]);
                    } else {
                        $pdo->prepare("
                            INSERT INTO alumni_tracer_studies
                                (alumni_id, user_id, full_name, nisn, graduation_year, phone, email, current_activity,
                                 campus_name, campus_major, degree_level, admission_track, company_name, job_title,
                                 job_sector, income_range, business_name, business_field, business_revenue, alignment, testimonial)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ")->execute([
                            (int)$verifiedAlumni['id'], $verifiedAlumni['user_id'] ?? null,
                            $verifiedAlumni['full_name'], $verifiedAlumni['nisn'], $verifiedAlumni['graduation_year'],
                            $fields['phone'] ?: ($verifiedAlumni['phone'] ?? null), $verifiedAlumni['email'], $activity,
                            $fields['campus_name'] ?: null, $fields['campus_major'] ?: null, $fields['degree_level'] ?: null,
                            $fields['admission_track'] ?: null, $fields['company_name'] ?: null, $fields['job_title'] ?: null,
                            $fields['job_sector'] ?: null, $fields['income_range'] ?: null, $fields['business_name'] ?: null,
                            $fields['business_field'] ?: null, $fields['business_revenue'] ?: null, $alignment, $fields['testimonial'] ?: null,
                        ]);
                    }
                    try {
                        logActivity($pdo, 'SUBMIT_TRACER_PUBLIK', 'Tracer study publik alumni: ' . $verifiedAlumni['full_name'] . ' (' . $verifiedAlumni['graduation_year'] . ' - ' . $activity . ')');
                    } catch (Throwable $e_log) {
                    }
                    $message = __t('tracer.save_success');
                    $message_type = 'success';
                } catch (Throwable $e_save) {
                    error_log('Public tracer submit failed: ' . $e_save->getMessage());
                    $message = __t('tracer.save_error');
                    $message_type = 'error';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('tracer.title')) ?> — <?= htmlspecialchars($schoolName) ?></title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
</head>
<body class="bg-slate-950 text-slate-200 min-h-screen">
<main class="mx-auto max-w-2xl px-4 py-10">
    <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('tracer.heading')) ?></h1>
    <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__tf('tracer.subtitle', ['school' => $schoolName])) ?></p>

    <?php if ($message !== ''): ?>
        <div class="mt-5 rounded-xl border p-4 text-sm <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-200' : 'border-rose-500/30 bg-rose-500/10 text-rose-200' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if (!$verifiedAlumni): ?>
        <form method="POST" class="mt-6 rounded-2xl border border-white/10 bg-slate-900/60 p-6 space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="verify_alumni">
            <input type="text" name="website" class="hidden" tabindex="-1" autocomplete="off">
            <div class="flex justify-center"><?= captchaWidgetHtml($pdo) ?></div>
            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.nisn')) ?></label>
                <input type="text" name="nisn" required class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white" placeholder="<?= htmlspecialchars(__t('tracer.nisn_placeholder')) ?>">
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.email_registered')) ?></label>
                <input type="email" name="email" required class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white" placeholder="<?= htmlspecialchars(__t('tracer.email_placeholder')) ?>">
            </div>
            <button type="submit" class="rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('tracer.verify_continue')) ?></button>
        </form>
    <?php else: ?>
        <form method="POST" class="mt-6 rounded-2xl border border-white/10 bg-slate-900/60 p-6 space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_tracer_public">
            <p class="text-sm text-slate-300"><?= __tf('tracer.verified_as', ['name' => '<strong class="text-white">' . htmlspecialchars($verifiedAlumni['full_name']) . '</strong>', 'year' => htmlspecialchars((string)$verifiedAlumni['graduation_year'])]) ?></p>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.phone')) ?></label>
                    <input type="text" name="phone" value="<?= htmlspecialchars((string)($verifiedAlumni['phone'] ?? '')) ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.activity')) ?></label>
                    <select name="current_activity" required class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white">
                        <option value="kuliah"><?= htmlspecialchars(__t('tracer.activity_kuliah')) ?></option>
                        <option value="bekerja"><?= htmlspecialchars(__t('tracer.activity_bekerja')) ?></option>
                        <option value="wirausaha"><?= htmlspecialchars(__t('tracer.activity_wirausaha')) ?></option>
                        <option value="mencari_kerja"><?= htmlspecialchars(__t('tracer.activity_mencari_kerja')) ?></option>
                        <option value="lainnya"><?= htmlspecialchars(__t('tracer.activity_lainnya')) ?></option>
                    </select>
                </div>
                <div><label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.campus')) ?></label><input type="text" name="campus_name" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white"></div>
                <div><label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.major')) ?></label><input type="text" name="campus_major" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white"></div>
                <div><label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.company')) ?></label><input type="text" name="company_name" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white"></div>
                <div><label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.job_title')) ?></label><input type="text" name="job_title" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white"></div>
                <div><label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.business_name')) ?></label><input type="text" name="business_name" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white"></div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.alignment')) ?></label>
                    <select name="alignment" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white">
                        <option value="sangat_selaras"><?= htmlspecialchars(__t('tracer.alignment_sangat')) ?></option>
                        <option value="selaras" selected><?= htmlspecialchars(__t('tracer.alignment_selaras')) ?></option>
                        <option value="kurang_selaras"><?= htmlspecialchars(__t('tracer.alignment_kurang')) ?></option>
                        <option value="tidak_selaras"><?= htmlspecialchars(__t('tracer.alignment_tidak')) ?></option>
                    </select>
                </div>
            </div>
            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('tracer.testimonial')) ?></label>
                <textarea name="testimonial" rows="3" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white"></textarea>
            </div>
            <button type="submit" class="rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('tracer.save')) ?></button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
