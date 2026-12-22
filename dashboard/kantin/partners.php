<?php
/**
 * Verifikasi & Persetujuan Mitra Kantin (Administrator/Staf)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/kantin_helper.php';
require_once __DIR__ . '/../../config/kantin_partner_helper.php';
require_once __DIR__ . '/../../config/mail_helper.php';
requireLogin();
requireRole(['administrator', 'staf']);
initKantinTables($pdo);
initKantinPartnerTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$page_title = __t('kantin.partners.title', 'Kemitraan Kantin');
$message = '';
$message_type = 'success';
$temp_password = '';
$csrf = csrfField();

// =========================================================================
// KEPUTUSAN ATAS PENGAJUAN / BANDING
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('kantin.partners.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $note = trim((string)($_POST['decision_note'] ?? ''));
        $appealId = isset($_POST['appeal_id']) && (int)$_POST['appeal_id'] > 0 ? (int)$_POST['appeal_id'] : null;

        if (isset($_POST['approve_partner'])) {
            $result = kantinPartnerApprove($pdo, $partnerId, $user_id, $note);
            $message = $result['message'];
            $message_type = $result['ok'] ? 'success' : 'error';
            if ($result['ok']) {
                $temp_password = (string)$result['temp_password'];
                logActivity($pdo, 'KANTIN_PARTNER_APPROVE', "Menyetujui pengajuan mitra kantin ID $partnerId");
                $stmtInfo = $pdo->prepare("SELECT user_id, applicant_email, business_name FROM kantin_partners WHERE id = ? LIMIT 1");
                $stmtInfo->execute([$partnerId]);
                $partnerInfo = $stmtInfo->fetch(PDO::FETCH_ASSOC) ?: [];
                kantinPartnerNotifyUser($pdo, (int)($partnerInfo['user_id'] ?? 0), __t('kantin.partners.notify_approved_title', 'Kemitraan kantin disetujui'), __t('kantin.partners.notify_approved_body', 'Akun mitra Anda sudah aktif. Silakan masuk dan segera ganti kata sandi.'));

                if (!empty($partnerInfo['applicant_email']) && function_exists('sendTransactionalEmail')) {
                    try {
                        $mailBody = __tf('kantin.partners.mail_approved_body', [
                            'business' => ($partnerInfo['business_name'] ?? '-'),
                            'email' => $partnerInfo['applicant_email'],
                            'password' => $temp_password,
                        ], "Halo,\n\nPengajuan kemitraan kantin untuk usaha \":business\" telah DISETUJUI.\n\n"
                            . "Akun mitra Anda sudah dibuat oleh sistem.\n"
                            . "Email login: :email\n"
                            . "Kata sandi sementara: :password\n\n"
                            . "Silakan masuk ke dashboard, segera ganti kata sandi, dan unduh surat izin kemitraan Anda.\n\n"
                            . "Hormat kami,\nPanitia Kemitraan Kantin");
                        sendTransactionalEmail($pdo, (string)$partnerInfo['applicant_email'], __t('kantin.partners.mail_approved_subject', 'Kemitraan Kantin Disetujui'), $mailBody, 'kantin');
                    } catch (Throwable $e_mail) {
                        error_log('Kantin partner approval email failed: ' . $e_mail->getMessage());
                    }
                }
            }
        } elseif (isset($_POST['reject_partner'])) {
            $result = kantinPartnerReject($pdo, $partnerId, $user_id, $note, $appealId);
            $message = $result['message'];
            $message_type = $result['ok'] ? 'success' : 'error';
            if ($result['ok']) {
                logActivity($pdo, 'KANTIN_PARTNER_REJECT', "Menolak " . ($appealId ? "banding ID $appealId" : "pengajuan") . " mitra kantin ID $partnerId");

                $stmtInfo = $pdo->prepare("SELECT applicant_email, business_name, appeal_count, status FROM kantin_partners WHERE id = ? LIMIT 1");
                $stmtInfo->execute([$partnerId]);
                $partnerInfo = $stmtInfo->fetch(PDO::FETCH_ASSOC) ?: [];
                if (!empty($partnerInfo['applicant_email']) && function_exists('sendTransactionalEmail')) {
                    try {
                        $nextStep = ($partnerInfo['status'] ?? '') === 'exhausted'
                            ? __t('kantin.partners.mail_next_final', 'Pengajuan ini telah ditolak final setelah 3 kali banding dan akun mitra tidak dapat dibuat.')
                            : __t('kantin.partners.mail_next_appeal', 'Anda masih dapat mengajukan banding melalui halaman Kemitraan Kantin (maksimal 3 kali).');
                        $mailBody = __tf('kantin.partners.mail_rejected_body', [
                            'business' => ($partnerInfo['business_name'] ?? '-'),
                            'note' => $note,
                            'next_step' => $nextStep,
                        ], "Halo,\n\nPengajuan kemitraan kantin untuk usaha \":business\" belum dapat disetujui.\n\n"
                            . "Catatan panitia: :note\n"
                            . ":next_step\n\n"
                            . "Hormat kami,\nPanitia Kemitraan Kantin");
                        sendTransactionalEmail($pdo, (string)$partnerInfo['applicant_email'], __t('kantin.partners.mail_rejected_subject', 'Keputusan Pengajuan Kemitraan Kantin'), $mailBody, 'kantin');
                    } catch (Throwable $e_mail) {
                        error_log('Kantin partner rejection email failed: ' . $e_mail->getMessage());
                    }
                }
            }
        }
    }
}

// =========================================================================
// DATA
// =========================================================================
$filterStatus = (string)($_GET['status'] ?? '');
$validStatuses = ['pending', 'approved', 'rejected', 'appealing', 'exhausted'];
if (in_array($filterStatus, $validStatuses, true)) {
    $stmtList = $pdo->prepare("SELECT * FROM kantin_partners WHERE status = ? ORDER BY id DESC LIMIT 100");
    $stmtList->execute([$filterStatus]);
    $partnersList = $stmtList->fetchAll(PDO::FETCH_ASSOC);
} else {
    $partnersList = $pdo->query("SELECT * FROM kantin_partners ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
}

$statusCounts = array_fill_keys($validStatuses, 0);
foreach ($pdo->query("SELECT status, COUNT(*) AS total FROM kantin_partners GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $countRow) {
    $statusCounts[$countRow['status']] = (int)$countRow['total'];
}

$detailId = (int)($_GET['id'] ?? 0);
$detail = null;
$detailAppeals = [];
$detailProducts = [];
if ($detailId > 0) {
    $stmtDetail = $pdo->prepare("SELECT * FROM kantin_partners WHERE id = ? LIMIT 1");
    $stmtDetail->execute([$detailId]);
    $detail = $stmtDetail->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($detail) {
        $detailAppeals = kantinPartnerAppeals($pdo, $detailId);
        $stmtProducts = $pdo->prepare("SELECT * FROM kantin_products WHERE partner_id = ? ORDER BY name ASC");
        $stmtProducts->execute([$detailId]);
        $detailProducts = $stmtProducts->fetchAll(PDO::FETCH_ASSOC);
    }
}

$questions = kantinPartnerQuestions();
$detailAnswers = $detail ? (json_decode((string)($detail['answers_json'] ?? '[]'), true) ?: []) : [];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-handshake text-emerald-400"></i> <?= htmlspecialchars(__t('kantin.partners.title', 'Kemitraan Kantin')) ?>
        </h1>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('kantin.partners.subtitle', 'Tinjau pengajuan mitra kantin, putuskan banding (maksimal 3 kali), dan terbitkan surat izin.')) ?></p>
    </div>

    <?php if ($message !== ''): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
            <?php if ($temp_password !== ''): ?>
                <div class="mt-2 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-amber-200">
                    <?= htmlspecialchars(__t('kantin.partners.temp_password', 'Kata sandi sementara mitra:')) ?> <span class="font-mono text-base font-bold"><?= htmlspecialchars($temp_password) ?></span>
                    <div class="text-[11px] mt-1"><?= htmlspecialchars(__t('kantin.partners.temp_password_hint', 'Serahkan sekali ini kepada mitra. Mitra dapat menggantinya melalui menu lupa kata sandi.')) ?></div>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Statistik status -->
    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
        <?php foreach ($validStatuses as $statusKey): ?>
        <a href="?status=<?= $statusKey ?>" class="rounded-2xl border <?= $filterStatus === $statusKey ? 'border-indigo-500/50 bg-indigo-500/10' : 'border-white/10 bg-slate-900/60' ?> p-4 hover:border-indigo-500/40 transition">
            <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(kantinPartnerStatusLabel($statusKey)) ?></div>
            <div class="text-2xl font-black text-white mt-1"><?= (int)$statusCounts[$statusKey] ?></div>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- Daftar pengajuan -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10 flex items-center justify-between">
            <h2 class="text-sm font-bold text-white"><?= htmlspecialchars(__t('kantin.partners.list_heading', 'Daftar Pengajuan')) ?> <?= $filterStatus !== '' ? '- ' . htmlspecialchars(kantinPartnerStatusLabel($filterStatus)) : '' ?></h2>
            <?php if ($filterStatus !== ''): ?><a href="partners.php" class="text-xs text-indigo-300 hover:text-indigo-200"><?= htmlspecialchars(__t('kantin.partners.show_all', 'Tampilkan semua')) ?></a><?php endif; ?>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.code', 'Kode')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.partners.col_business', 'Usaha')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.partners.col_applicant', 'Pemohon')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.common.status', 'Status')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.partners.col_appeal', 'Banding')) ?></th>
                        <th class="px-4 py-3"><?= htmlspecialchars(__t('kantin.partners.col_submitted', 'Diajukan')) ?></th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php if (!$partnersList): ?>
                        <tr><td colspan="7" class="px-4 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('kantin.partners.no_applications', 'Belum ada pengajuan.')) ?></td></tr>
                    <?php else: foreach ($partnersList as $partnerRow): ?>
                        <tr class="hover:bg-white/5">
                            <td class="px-4 py-2.5 font-mono text-[11px]"><?= htmlspecialchars($partnerRow['application_code']) ?></td>
                            <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($partnerRow['business_name']) ?></td>
                            <td class="px-4 py-2.5"><?= htmlspecialchars($partnerRow['applicant_name']) ?><div class="text-[10px] text-slate-500"><?= htmlspecialchars($partnerRow['applicant_email']) ?></div></td>
                            <td class="px-4 py-2.5"><span class="rounded-full border px-2 py-0.5 text-[10px] font-bold <?= kantinPartnerStatusBadge((string)$partnerRow['status']) ?>"><?= htmlspecialchars(kantinPartnerStatusLabel((string)$partnerRow['status'])) ?></span></td>
                            <td class="px-4 py-2.5"><?= (int)$partnerRow['appeal_count'] ?>/3</td>
                            <td class="px-4 py-2.5 text-slate-400"><?= htmlspecialchars((string)$partnerRow['created_at']) ?></td>
                            <td class="px-4 py-2.5"><a href="?id=<?= (int)$partnerRow['id'] ?>" class="rounded-lg bg-indigo-500/10 border border-indigo-500/30 px-2.5 py-1 text-[11px] font-semibold text-indigo-300 hover:bg-indigo-500/20"><?= htmlspecialchars(__t('kantin.partners.review', 'Tinjau')) ?></a></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Detail pengajuan -->
    <?php if ($detail): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-white/10 pb-3">
            <div>
                <h2 class="text-base font-bold text-white"><?= htmlspecialchars($detail['business_name']) ?></h2>
                <div class="text-xs text-slate-400"><?= htmlspecialchars($detail['application_code']) ?> &middot; <?= htmlspecialchars($detail['applicant_email']) ?> &middot; <?= htmlspecialchars((string)$detail['applicant_phone']) ?></div>
            </div>
            <div class="flex items-center gap-2">
                <span class="rounded-full border px-3 py-1 text-[11px] font-bold <?= kantinPartnerStatusBadge((string)$detail['status']) ?>"><?= htmlspecialchars(kantinPartnerStatusLabel((string)$detail['status'])) ?></span>
                <a href="partners.php" class="text-xs text-slate-400 hover:text-white"><?= htmlspecialchars(__t('kantin.partners.close', 'Tutup')) ?></a>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
            <div class="rounded-xl border border-white/10 bg-slate-950/50 p-3 space-y-1">
                <div class="text-[10px] font-bold uppercase text-slate-500"><?= htmlspecialchars(__t('kantin.partners.applicant_data', 'Data Pemohon')) ?></div>
                <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_name', 'Nama:')) ?></span> <?= htmlspecialchars($detail['applicant_name']) ?></div>
                <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_email', 'Email:')) ?></span> <?= htmlspecialchars($detail['applicant_email']) ?></div>
                <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_phone', 'Telepon:')) ?></span> <?= htmlspecialchars((string)$detail['applicant_phone']) ?></div>
                <div><span class="text-slate-400">NIK:</span> <?= htmlspecialchars($detail['identity_no'] ?: '-') ?></div>
            </div>
            <div class="rounded-xl border border-white/10 bg-slate-950/50 p-3 space-y-1">
                <div class="text-[10px] font-bold uppercase text-slate-500"><?= htmlspecialchars(__t('kantin.partners.business_data', 'Data Usaha')) ?></div>
                <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_business', 'Usaha:')) ?></span> <?= htmlspecialchars($detail['business_name']) ?></div>
                <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_type', 'Jenis:')) ?></span> <?= htmlspecialchars($detail['business_type'] ?: '-') ?></div>
                <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_address', 'Alamat:')) ?></span> <?= nl2br(htmlspecialchars((string)$detail['business_address'])) ?></div>
                <?php if (!empty($detail['document_url'])): ?>
                    <div><span class="text-slate-400"><?= htmlspecialchars(__t('kantin.partners.label_document', 'Dokumen:')) ?></span> <a href="<?= htmlspecialchars($detail['document_url']) ?>" target="_blank" rel="noopener" class="text-sky-300 underline"><?= htmlspecialchars(__t('kantin.partners.open_link', 'buka tautan')) ?></a></div>
                <?php endif; ?>
            </div>
        </div>

        <div>
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-2"><?= htmlspecialchars(__t('kantin.partners.qualification_answers', 'Jawaban Kualifikasi')) ?></h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-2 text-xs">
                <?php foreach ($questions as $key => $question): ?>
                    <div class="rounded-xl border border-white/10 bg-slate-950/50 p-3">
                        <div class="text-[10px] text-slate-500"><?= htmlspecialchars($question['label']) ?></div>
                        <?php
                        $answerRaw = (string)($detailAnswers[$key] ?? '-');
                        $answerDisplay = $question['type'] === 'checkbox'
                            ? ($answerRaw === '1' ? __t('kantin.partners.answer_approved', 'Disetujui') : __t('kantin.partners.answer_not_approved', 'Tidak disetujui'))
                            : ($question['type'] === 'select' ? ($question['options'][$answerRaw] ?? $answerRaw) : $answerRaw);
                        ?>
                        <div class="mt-0.5 font-semibold text-slate-200"><?= nl2br(htmlspecialchars($answerDisplay !== '' ? $answerDisplay : '-')) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if (!empty($detail['decision_note'])): ?>
            <div class="rounded-xl border border-white/10 bg-white/5 p-3 text-xs text-slate-300"><strong class="text-slate-200"><?= htmlspecialchars(__t('kantin.partners.last_decision_note', 'Catatan keputusan terakhir:')) ?></strong> <?= nl2br(htmlspecialchars((string)$detail['decision_note'])) ?></div>
        <?php endif; ?>

        <?php if ($detail['status'] === 'approved'): ?>
            <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-xs text-emerald-200">
                <div class="font-bold"><?= htmlspecialchars(__t('kantin.partners.permit_label', 'Surat izin:')) ?> <span class="font-mono"><?= htmlspecialchars((string)$detail['permit_number']) ?></span></div>
                <div><?= htmlspecialchars(__t('kantin.partners.valid_until', 'Berlaku sampai')) ?> <?= htmlspecialchars((string)$detail['permit_valid_until']) ?> &middot;
                    <a class="underline" href="permit_print.php?id=<?= (int)$detail['id'] ?>" target="_blank"><?= htmlspecialchars(__t('kantin.partners.print_permit', 'Cetak surat izin')) ?></a> &middot;
                    <a class="underline" href="../verify_mitra_kantin.php?code=<?= urlencode((string)$detail['permit_code']) ?>" target="_blank"><?= htmlspecialchars(__t('kantin.partners.verify_page', 'Halaman verifikasi')) ?></a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Keputusan -->
        <?php if (in_array($detail['status'], ['pending', 'rejected', 'appealing'], true)): ?>
        <form method="POST" class="rounded-xl border border-white/10 bg-slate-950/50 p-4 space-y-2">
            <?= $csrf ?>
            <input type="hidden" name="partner_id" value="<?= (int)$detail['id'] ?>">
            <label class="block text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('kantin.partners.decision_note_label', 'Catatan keputusan (wajib untuk penolakan)')) ?></label>
            <textarea name="decision_note" rows="2" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white" placeholder="<?= htmlspecialchars(__t('kantin.partners.decision_note_ph', 'Pertimbangan panitia...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
            <div class="flex flex-wrap gap-2">
                <button type="submit" name="approve_partner" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.partners.confirm_approve', 'Setujui pengajuan ini? Akun mitra akan dibuat otomatis dan surat izin diterbitkan.')), ENT_QUOTES, 'UTF-8') ?>);" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white"><i class="fa-solid fa-check mr-1"></i> <?= htmlspecialchars(__t('kantin.partners.approve_issue', 'Setujui & Terbitkan Izin')) ?></button>
                <button type="submit" name="reject_partner" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('kantin.partners.confirm_reject', 'Tolak pengajuan ini?')), ENT_QUOTES, 'UTF-8') ?>);" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-4 py-2 text-xs font-bold text-white"><i class="fa-solid fa-xmark mr-1"></i> <?= htmlspecialchars(__t('kantin.partners.reject', 'Tolak')) ?></button>
            </div>
        </form>
        <?php endif; ?>

        <!-- Banding -->
        <?php if ($detailAppeals): ?>
        <div>
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-2"><?= htmlspecialchars(__t('kantin.partners.appeal_history', 'Riwayat Banding (maks. 3)')) ?></h3>
            <div class="space-y-2">
                <?php foreach ($detailAppeals as $appeal): ?>
                    <div class="rounded-xl border border-white/10 bg-slate-950/50 p-3 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-slate-200"><?= htmlspecialchars(__tf('kantin.partners.appeal_no', ['no' => (int)$appeal['appeal_no']], 'Banding ke-:no')) ?></span>
                            <span class="rounded-full px-2 py-0.5 font-bold <?= $appeal['status'] === 'approved' ? 'bg-emerald-500/15 text-emerald-300' : ($appeal['status'] === 'rejected' ? 'bg-rose-500/15 text-rose-300' : 'bg-amber-500/15 text-amber-300') ?>"><?= htmlspecialchars(ucfirst((string)$appeal['status'])) ?></span>
                        </div>
                        <p class="mt-1 text-slate-300"><?= nl2br(htmlspecialchars((string)$appeal['reason'])) ?></p>
                        <?php if (!empty($appeal['decision_note'])): ?><p class="mt-1 text-slate-400"><?= htmlspecialchars(__t('kantin.partners.decision_label', 'Keputusan:')) ?> <?= htmlspecialchars((string)$appeal['decision_note']) ?></p><?php endif; ?>
                        <?php if ($appeal['status'] === 'pending'): ?>
                            <div class="mt-2 flex gap-2">
                                <form method="POST">
                                    <?= $csrf ?>
                                    <input type="hidden" name="partner_id" value="<?= (int)$detail['id'] ?>">
                                    <input type="hidden" name="appeal_id" value="<?= (int)$appeal['id'] ?>">
                                    <input type="hidden" name="decision_note" value="<?= htmlspecialchars(__t('kantin.partners.appeal_approved_note', 'Banding disetujui oleh panitia.'), ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit" name="approve_partner" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-white"><?= htmlspecialchars(__t('kantin.partners.approve_appeal', 'Setujui Banding')) ?></button>
                                </form>
                                <form method="POST" class="flex items-center gap-2">
                                    <?= $csrf ?>
                                    <input type="hidden" name="partner_id" value="<?= (int)$detail['id'] ?>">
                                    <input type="hidden" name="appeal_id" value="<?= (int)$appeal['id'] ?>">
                                    <input type="text" name="decision_note" required placeholder="<?= htmlspecialchars(__t('kantin.partners.appeal_reject_reason', 'Alasan menolak banding'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white">
                                    <button type="submit" name="reject_partner" class="rounded-lg bg-rose-600 hover:bg-rose-500 px-3 py-1.5 text-[11px] font-bold text-white"><?= htmlspecialchars(__t('kantin.partners.reject_appeal', 'Tolak Banding')) ?></button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($detailProducts): ?>
        <div>
            <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-2"><?= htmlspecialchars(__t('kantin.partners.partner_products', 'Produk Mitra Ini')) ?></h3>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 text-xs">
                <?php foreach ($detailProducts as $productRow): ?>
                    <div class="rounded-xl border border-white/10 bg-slate-950/50 p-3">
                        <div class="font-semibold text-slate-200"><?= htmlspecialchars($productRow['name']) ?></div>
                        <div class="text-slate-400"><?= formatRupiah((float)$productRow['price']) ?> &middot; <?= htmlspecialchars(__t('kantin.common.stock', 'Stok')) ?> <?= (int)$productRow['stock'] ?> &middot; <?= (int)$productRow['is_active'] === 1 ? htmlspecialchars(__t('kantin.common.active', 'Aktif')) : htmlspecialchars(__t('kantin.common.inactive', 'Nonaktif')) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
