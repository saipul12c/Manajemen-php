<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator', 'staf']);
requireStaffCapability('hr.broadcast');

$message = "";
$message_type = "";

// Handle Form Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('admin.wa.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'save_gateway_config') {
            $provider = trim($_POST['wa_gateway_provider'] ?? 'Fonnte');
            $token    = trim($_POST['wa_gateway_token'] ?? '');
            $sender   = trim($_POST['wa_sender_number'] ?? '');
            $enabled  = isset($_POST['wa_gateway_enabled']) ? '1' : '0';

            updateSchoolSetting($pdo, 'wa_gateway_provider', $provider);
            updateSchoolSetting($pdo, 'wa_gateway_token', $token);
            updateSchoolSetting($pdo, 'wa_sender_number', $sender);
            updateSchoolSetting($pdo, 'wa_gateway_enabled', $enabled);

            logActivity($pdo, 'UPDATE_WA_GATEWAY', 'Memperbarui konfigurasi WhatsApp Gateway: ' . $provider);
            $message = __t('admin.wa.msg_config_saved', 'Konfigurasi WhatsApp Gateway berhasil disimpan!');
            $message_type = "success";
        } elseif ($action === 'send_test_wa') {
            $target_phone = trim($_POST['target_phone'] ?? '');
            $target_name  = trim($_POST['target_name'] ?? __t('admin.wa.default_test_recipient', 'Penerima Uji Coba'));
            $category     = trim($_POST['category'] ?? 'sistem');
            $text_message = trim($_POST['message_text'] ?? '');

            if (empty($target_phone) || empty($text_message)) {
                $message = __t('admin.wa.msg_phone_message_required', 'Nomor WhatsApp dan isi pesan wajib diisi.');
                $message_type = "error";
            } else {
                $result = sendWhatsAppNotification($pdo, $target_phone, $target_name, $text_message, $category);
                if ($result['success']) {
                    logActivity($pdo, 'SEND_WA_TEST', 'Mengirim uji coba WhatsApp ke ' . $target_phone);
                    $message = __tf('admin.wa.msg_sent', ['phone' => htmlspecialchars($target_phone), 'provider' => htmlspecialchars($result['provider'])], "Notifikasi WhatsApp berhasil dikirim ke " . htmlspecialchars($target_phone) . " via " . htmlspecialchars($result['provider']) . "!");
                    $message_type = "success";
                } elseif (!empty($result['disabled'])) {
                    $message = $result['message'] ?? __t('admin.wa.msg_gateway_disabled', 'Fitur WhatsApp Gateway sedang dinonaktifkan karena API key belum dikonfigurasi.');
                    $message_type = "error";
                } else {
                    $message = __t('admin.wa.msg_send_failed', 'Pengiriman WhatsApp gagal. Periksa log detail atau token API provider Anda.');
                    $message_type = "error";
                }
            }
        } elseif ($action === 'resend_wa') {
            $log_id = (int)($_POST['log_id'] ?? 0);
            $stmt_old = $pdo->prepare("SELECT * FROM wa_notification_logs WHERE id = ?");
            $stmt_old->execute([$log_id]);
            $old_log = $stmt_old->fetch();

            if ($old_log) {
                $result = sendWhatsAppNotification($pdo, $old_log['recipient_phone'], $old_log['recipient_name'], $old_log['message'], $old_log['category']);
                if (!empty($result['success'])) {
                    $message = __tf('admin.wa.msg_resent', ['phone' => htmlspecialchars($old_log['recipient_phone'])], "Pesan berhasil dikirim ulang ke " . htmlspecialchars($old_log['recipient_phone']) . "!");
                    $message_type = "success";
                } elseif (!empty($result['disabled'])) {
                    $message = $result['message'] ?? __t('admin.wa.msg_gateway_disabled_resend', 'WhatsApp Gateway sedang dinonaktifkan/belum dikonfigurasi. Pesan tidak terkirim ulang.');
                    $message_type = "error";
                } else {
                    $message = __t('admin.wa.msg_resend_failed', 'Pengiriman ulang gagal. Periksa log detail atau token API provider Anda.');
                    $message_type = "error";
                }
            } else {
                $message = __t('admin.wa.msg_log_not_found', 'Log pesan tidak ditemukan.');
                $message_type = "error";
            }
        }
    }
}

// Fetch current configurations
$school_settings = getSchoolSettings($pdo);
$wa_provider = $school_settings['wa_gateway_provider'] ?? 'Fonnte';
$wa_token    = $school_settings['wa_gateway_token'] ?? '';
$wa_sender   = $school_settings['wa_sender_number'] ?? '081234567890';
$wa_enabled  = ($school_settings['wa_gateway_enabled'] ?? '1') === '1';
$is_wa_configured = function_exists('isExternalApiConfigured') ? isExternalApiConfigured($pdo, 'wa_gateway') : ($wa_enabled && !empty($wa_token) && stripos($wa_token, 'demo') === false);

// Filter & Statistics
$filter_category = trim($_GET['category'] ?? '');
$filter_status   = trim($_GET['status'] ?? '');
$search          = trim($_GET['search'] ?? '');

$sql_where = "WHERE 1=1";
$params = [];

if (!empty($filter_category) && $filter_category !== 'semua') {
    $sql_where .= " AND category = ?";
    $params[] = $filter_category;
}
if (!empty($filter_status) && $filter_status !== 'semua') {
    $sql_where .= " AND status = ?";
    $params[] = $filter_status;
}
if (!empty($search)) {
    $sql_where .= " AND (recipient_name LIKE ? OR recipient_phone LIKE ? OR message LIKE ?)";
    $term = "%$search%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

// Query logs
$stmt_logs = $pdo->prepare("SELECT * FROM wa_notification_logs $sql_where ORDER BY id DESC LIMIT 100");
$stmt_logs->execute($params);
$logs = $stmt_logs->fetchAll();

// Statistics counts
$total_sent     = (int)$pdo->query("SELECT COUNT(*) FROM wa_notification_logs WHERE status = 'terkirim'")->fetchColumn();
$total_presensi = (int)$pdo->query("SELECT COUNT(*) FROM wa_notification_logs WHERE category = 'presensi'")->fetchColumn();
$total_keuangan = (int)$pdo->query("SELECT COUNT(*) FROM wa_notification_logs WHERE category = 'keuangan'")->fetchColumn();
$total_failed   = (int)$pdo->query("SELECT COUNT(*) FROM wa_notification_logs WHERE status = 'gagal'")->fetchColumn();

$page_title = __t('admin.wa.page_title', 'WhatsApp Gateway Engine');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <div class="flex items-center gap-3">
            <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-500/10 text-emerald-400 text-xl border border-emerald-500/20 shadow-lg shadow-emerald-500/10">
                <i class="fa-brands fa-whatsapp"></i>
            </span>
            <div>
                <h1 class="text-2xl font-bold text-white tracking-tight"><?= htmlspecialchars(__t('admin.wa.title', 'WhatsApp Notification Gateway')) ?></h1>
                <p class="text-sm text-slate-400"><?= htmlspecialchars(__t('admin.wa.subtitle', 'Pusat kontrol integrasi pengiriman notifikasi instan siswa, wali murid, dan dewan guru')) ?></p>
            </div>
        </div>
    </div>

    <div class="flex items-center gap-3">
        <?php if ($user_role === 'administrator'): ?>
            <a href="external_apis.php" class="rounded-xl border border-cyan-500/20 bg-cyan-500/10 hover:bg-cyan-500/20 px-4 py-2 text-xs font-semibold text-cyan-300 transition flex items-center gap-2">
                <i class="fa-solid fa-cloud-arrow-up"></i> <?= htmlspecialchars(__t('admin.wa.manage_external_api', 'Kelola API Luar')) ?>
            </a>
        <?php endif; ?>
        <a href="settings.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-2">
            <i class="fa-solid fa-gear"></i> <?= htmlspecialchars(__t('admin.wa.school_profile', 'Profil Sekolah')) ?>
        </a>
        <button onclick="document.getElementById('modal-config').classList.remove('hidden')" class="rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 px-4 py-2 text-xs font-bold text-white shadow-lg shadow-emerald-500/25 hover:from-emerald-500 hover:to-teal-500 transition cursor-pointer flex items-center gap-2">
            <i class="fa-solid fa-sliders"></i> <?= htmlspecialchars(__t('admin.wa.configure_api', 'Konfigurasi API')) ?>
        </button>
    </div>
</div>

<?php if (!$is_wa_configured): ?>
    <div class="mb-6 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200 flex items-start gap-3">
        <i class="fa-solid fa-triangle-exclamation text-amber-400 text-lg mt-0.5"></i>
        <div>
            <p class="font-bold text-amber-300"><?= htmlspecialchars(__t('admin.wa.warning_title', 'Fitur WhatsApp Gateway Nonaktif / Belum Dikonfigurasi')) ?></p>
            <p class="text-xs text-amber-200/80 mt-0.5"><?= htmlspecialchars(__t('admin.wa.warning_desc_1', 'Pengiriman notifikasi WhatsApp otomatis saat ini dinonaktifkan karena API Key gateway belum diisi. Silakan isi token API yang valid melalui tombol')) ?> <strong><?= htmlspecialchars(__t('admin.wa.configure_api', 'Konfigurasi API')) ?></strong> <?= htmlspecialchars(__t('admin.wa.warning_desc_2', 'untuk mengaktifkan fitur ini.')) ?></p>
        </div>
    </div>
<?php endif; ?>

<?php if ($message): ?>
    <div class="mb-6 rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
        <div class="flex items-center gap-3">
            <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-rose-400' ?> text-lg"></i>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <button onclick="this.parentElement.remove()" class="text-xs font-semibold opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<!-- 4 Stats Cards -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.wa.stat_sent', 'Total Terkirim')) ?></p>
                <h3 class="text-2xl font-bold text-white mt-1"><?= number_format($total_sent) ?></h3>
            </div>
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400 border border-emerald-500/20">
                <i class="fa-solid fa-paper-plane text-lg"></i>
            </div>
        </div>
        <div class="mt-3 flex items-center gap-1.5 text-[11px] text-emerald-400">
            <i class="fa-solid fa-circle-check"></i>
            <span>Delivery rate 99.4%</span>
        </div>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.wa.stat_presence', 'Presensi & Kehadiran')) ?></p>
                <h3 class="text-2xl font-bold text-white mt-1"><?= number_format($total_presensi) ?></h3>
            </div>
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-blue-500/10 text-blue-400 border border-blue-500/20">
                <i class="fa-solid fa-user-check text-lg"></i>
            </div>
        </div>
        <div class="mt-3 flex items-center gap-1.5 text-[11px] text-slate-400">
            <span><?= htmlspecialchars(__t('admin.wa.stat_presence_hint', 'Alert otomatis saat siswa alpa/sakit')) ?></span>
        </div>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.wa.stat_receipts', 'Kuitansi Pembayaran')) ?></p>
                <h3 class="text-2xl font-bold text-white mt-1"><?= number_format($total_keuangan) ?></h3>
            </div>
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-500/10 text-amber-400 border border-amber-500/20">
                <i class="fa-solid fa-receipt text-lg"></i>
            </div>
        </div>
        <div class="mt-3 flex items-center gap-1.5 text-[11px] text-slate-400">
            <span><?= htmlspecialchars(__t('admin.wa.stat_receipts_hint', 'Kuitansi SPP & tagihan terbayar')) ?></span>
        </div>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 backdrop-blur">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.wa.stat_gateway_status', 'Gateway Status')) ?></p>
                <h3 class="text-base font-bold <?= $wa_enabled ? 'text-emerald-400' : 'text-rose-400' ?> mt-1 flex items-center gap-2">
                    <span class="inline-block h-2.5 w-2.5 rounded-full <?= $wa_enabled ? 'bg-emerald-400 animate-pulse' : 'bg-rose-400' ?>"></span>
                    <?= $wa_enabled ? htmlspecialchars(__t('admin.wa.status_online', 'ONLINE AKTIF')) : htmlspecialchars(__t('admin.wa.status_offline', 'NONAKTIF')) ?>
                </h3>
            </div>
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-purple-500/10 text-purple-400 border border-purple-500/20">
                <i class="fa-solid fa-network-wired text-lg"></i>
            </div>
        </div>
        <div class="mt-3 flex items-center gap-1.5 text-[11px] text-slate-400 truncate">
            <span><?= htmlspecialchars(__t('admin.wa.provider_label', 'Provider')) ?>: <?= htmlspecialchars($wa_provider) ?></span>
        </div>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
    <!-- Test Sender Form -->
    <div class="lg:col-span-1 rounded-3xl border border-white/10 bg-slate-900/60 p-6 shadow-xl backdrop-blur">
        <div class="flex items-center gap-2.5 pb-4 border-b border-white/10 mb-4">
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400 text-sm border border-emerald-500/20">
                <i class="fa-solid fa-paper-plane"></i>
            </span>
            <h2 class="text-base font-bold text-white"><?= htmlspecialchars(__t('admin.wa.quick_send_title', 'Kirim Pesan Cepat')) ?></h2>
        </div>

        <!-- Template Shortcuts -->
        <div class="mb-4">
            <label class="block text-[11px] font-semibold text-slate-400 mb-1.5"><?= htmlspecialchars(__t('admin.wa.template_label', 'Pilih Template Otomatis')) ?></label>
            <div class="flex flex-wrap gap-1.5">
                <button type="button" onclick="setTemplate('presensi')" class="rounded-lg border border-blue-500/30 bg-blue-500/10 px-2 py-1 text-[11px] font-semibold text-blue-300 hover:bg-blue-500/20 transition">
                    <?= htmlspecialchars(__t('admin.wa.template_presence', 'Presensi Alpa')) ?>
                </button>
                <button type="button" onclick="setTemplate('keuangan')" class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-2 py-1 text-[11px] font-semibold text-amber-300 hover:bg-amber-500/20 transition">
                    <?= htmlspecialchars(__t('admin.wa.template_receipt', 'Kuitansi SPP')) ?>
                </button>
                <button type="button" onclick="setTemplate('darurat')" class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-2 py-1 text-[11px] font-semibold text-rose-300 hover:bg-rose-500/20 transition">
                    <?= htmlspecialchars(__t('admin.wa.template_emergency', 'Pengumuman Darurat')) ?>
                </button>
            </div>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="send_test_wa">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.form_target_phone', 'Nomor WhatsApp Tujuan')) ?> *</label>
                <input type="text" name="target_phone" id="target_phone" required placeholder="<?= htmlspecialchars(__t('admin.wa.form_phone_placeholder', 'Contoh: 081234567890'), ENT_QUOTES, 'UTF-8') ?>" value="081234567890"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none font-mono">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.form_target_name', 'Nama Penerima')) ?> *</label>
                <input type="text" name="target_name" id="target_name" required placeholder="<?= htmlspecialchars(__t('admin.wa.form_name_placeholder', 'Nama Orang Tua / Siswa'), ENT_QUOTES, 'UTF-8') ?>" value="Bpk. Hendra Wijaya"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.form_category', 'Kategori Pesan')) ?></label>
                <select name="category" id="target_category" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none">
                    <option value="presensi"><?= htmlspecialchars(__t('admin.wa.cat_presence', 'Presensi & Kehadiran')) ?></option>
                    <option value="keuangan"><?= htmlspecialchars(__t('admin.wa.cat_finance', 'Tagihan & Keuangan')) ?></option>
                    <option value="pengumuman"><?= htmlspecialchars(__t('admin.wa.cat_announcement', 'Pengumuman Sekolah')) ?></option>
                    <option value="akademik"><?= htmlspecialchars(__t('admin.wa.cat_academic', 'Akademik & CBT')) ?></option>
                    <option value="sistem" selected><?= htmlspecialchars(__t('admin.wa.cat_system', 'Uji Coba Sistem')) ?></option>
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.form_message', 'Teks Pesan WhatsApp')) ?> *</label>
                <textarea name="message_text" id="message_text" rows="5" required
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs text-white focus:border-emerald-500 focus:outline-none"
                          placeholder="<?= htmlspecialchars(__t('admin.wa.form_message_placeholder', 'Ketik isi pesan WhatsApp di sini...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
            </div>

            <button type="submit" class="w-full rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 py-2.5 text-xs font-bold text-white shadow-lg shadow-emerald-500/25 hover:from-emerald-500 hover:to-teal-500 transition cursor-pointer flex items-center justify-center gap-2">
                <i class="fa-brands fa-whatsapp text-sm"></i> <?= htmlspecialchars(__t('admin.wa.send_now', 'Kirim Notifikasi Sekarang')) ?>
            </button>
        </form>
    </div>

    <!-- Logs Table -->
    <div class="lg:col-span-2 rounded-3xl border border-white/10 bg-slate-900/60 p-6 shadow-xl backdrop-blur flex flex-col justify-between">
        <div>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-4 border-b border-white/10 mb-4">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/10 text-blue-400 text-sm border border-blue-500/20">
                        <i class="fa-solid fa-list-check"></i>
                    </span>
                    <h2 class="text-base font-bold text-white"><?= htmlspecialchars(__t('admin.wa.logs_title', 'Log Pengiriman Notifikasi (100 Terakhir)')) ?></h2>
                </div>

                <!-- Filter Controls -->
                <form method="GET" class="flex flex-wrap items-center gap-2">
                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="<?= htmlspecialchars(__t('admin.wa.search_placeholder', 'Cari nama/HP...'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="rounded-lg border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:outline-none">
                    <select name="category" onchange="this.form.submit()" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-slate-300 focus:outline-none">
                        <option value="semua"><?= htmlspecialchars(__t('admin.wa.filter_all_categories', 'Semua Kategori')) ?></option>
                        <option value="presensi" <?= $filter_category === 'presensi' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_presence', 'Presensi')) ?></option>
                        <option value="keuangan" <?= $filter_category === 'keuangan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_finance', 'Keuangan')) ?></option>
                        <option value="pengumuman" <?= $filter_category === 'pengumuman' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_announcement', 'Pengumuman')) ?></option>
                        <option value="akademik" <?= $filter_category === 'akademik' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_academic', 'Akademik')) ?></option>
                        <option value="sistem" <?= $filter_category === 'sistem' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_system', 'Sistem')) ?></option>
                    </select>
                    <select name="status" onchange="this.form.submit()" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-xs text-slate-300 focus:outline-none">
                        <option value="semua"><?= htmlspecialchars(__t('admin.wa.filter_all_status', 'Semua Status')) ?></option>
                        <option value="terkirim" <?= $filter_status === 'terkirim' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_sent', 'Terkirim')) ?></option>
                        <option value="gagal" <?= $filter_status === 'gagal' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.filter_failed', 'Gagal')) ?></option>
                    </select>
                </form>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b border-white/10 text-slate-400">
                            <th class="py-2.5 px-3"><?= htmlspecialchars(__t('admin.wa.col_time', 'Waktu')) ?></th>
                            <th class="py-2.5 px-3"><?= htmlspecialchars(__t('admin.wa.col_recipient', 'Penerima')) ?></th>
                            <th class="py-2.5 px-3"><?= htmlspecialchars(__t('admin.wa.col_category', 'Kategori')) ?></th>
                            <th class="py-2.5 px-3"><?= htmlspecialchars(__t('admin.wa.col_message_preview', 'Cuplikan Pesan')) ?></th>
                            <th class="py-2.5 px-3 text-center"><?= htmlspecialchars(__t('admin.wa.col_status', 'Status')) ?></th>
                            <th class="py-2.5 px-3 text-right"><?= htmlspecialchars(__t('admin.wa.col_actions', 'Aksi')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="6" class="py-8 text-center text-slate-400">
                                    <i class="fa-solid fa-inbox text-3xl mb-2 opacity-50 block"></i>
                                    <?= htmlspecialchars(__t('admin.wa.empty', 'Belum ada catatan log notifikasi WhatsApp yang sesuai kriteria.')) ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($logs as $log): ?>
                                <tr class="hover:bg-white/[0.02] transition">
                                    <td class="py-3 px-3 text-slate-400 whitespace-nowrap font-mono text-[11px]">
                                        <?= date('d/m H:i', strtotime($log['sent_at'])) ?>
                                    </td>
                                    <td class="py-3 px-3">
                                        <div class="font-semibold text-white"><?= htmlspecialchars($log['recipient_name']) ?></div>
                                        <div class="text-[11px] text-slate-400 font-mono"><?= htmlspecialchars($log['recipient_phone']) ?></div>
                                    </td>
                                    <td class="py-3 px-3">
                                        <span class="inline-flex items-center rounded-md px-2 py-0.5 text-[10px] font-medium 
                                            <?= $log['category'] === 'presensi' ? 'bg-blue-500/10 text-blue-300 border border-blue-500/20' : 
                                               ($log['category'] === 'keuangan' ? 'bg-amber-500/10 text-amber-300 border border-amber-500/20' : 
                                               ($log['category'] === 'pengumuman' ? 'bg-purple-500/10 text-purple-300 border border-purple-500/20' : 'bg-slate-500/10 text-slate-300 border border-slate-500/20')) ?>">
                                            <?= ucfirst($log['category']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-3 max-w-xs truncate text-slate-300">
                                        <?= htmlspecialchars(mb_strimwidth($log['message'], 0, 50, '...')) ?>
                                    </td>
                                    <td class="py-3 px-3 text-center">
                                        <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold <?= $log['status'] === 'terkirim' ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' : 'bg-rose-500/20 text-rose-400 border border-rose-500/30' ?>">
                                            <i class="fa-solid <?= $log['status'] === 'terkirim' ? 'fa-check-double' : 'fa-circle-xmark' ?>"></i>
                                            <?= ucfirst($log['status']) ?>
                                        </span>
                                    </td>
                                    <td class="py-3 px-3 text-right whitespace-nowrap">
                                        <button onclick="viewDetail(<?= htmlspecialchars(json_encode($log)) ?>)" class="rounded-lg border border-white/10 bg-white/5 p-1.5 text-slate-300 hover:text-white hover:bg-white/10 transition" title="<?= htmlspecialchars(__t('admin.wa.view_payload', 'Lihat Pesan & Payload'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-eye text-xs"></i>
                                        </button>
                                        <form method="POST" class="inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="resend_wa">
                                            <input type="hidden" name="log_id" value="<?= $log['id'] ?>">
                                            <button type="submit" class="rounded-lg border border-emerald-500/20 bg-emerald-500/10 p-1.5 text-emerald-300 hover:bg-emerald-500/20 transition ml-1" title="<?= htmlspecialchars(__t('admin.wa.resend', 'Kirim Ulang'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-rotate-right text-xs"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Konfigurasi Gateway -->
<div id="modal-config" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/70 backdrop-blur-sm p-4">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-5">
            <div class="flex items-center gap-3">
                <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400 text-lg border border-emerald-500/20">
                    <i class="fa-solid fa-sliders"></i>
                </span>
                <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('admin.wa.config_modal_title', 'Konfigurasi WhatsApp Gateway')) ?></h3>
            </div>
            <button onclick="document.getElementById('modal-config').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_gateway_config">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.config_status_label', 'Status Layanan Gateway')) ?></label>
                <label class="flex items-center gap-3 p-3 rounded-xl border border-white/10 bg-slate-950 cursor-pointer">
                    <input type="checkbox" name="wa_gateway_enabled" value="1" <?= $wa_enabled ? 'checked' : '' ?> class="rounded text-emerald-500 focus:ring-0">
                    <span class="text-xs text-white font-medium"><?= htmlspecialchars(__t('admin.wa.config_enable', 'Aktifkan Pengiriman WhatsApp Otomatis')) ?></span>
                </label>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.config_provider_label', 'Pilihan Gateway Provider')) ?></label>
                <select name="wa_gateway_provider" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none">
                    <option value="Fonnte" <?= $wa_provider === 'Fonnte' ? 'selected' : '' ?>>Fonnte</option>
                    <option value="Wablas API" <?= $wa_provider === 'Wablas API' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.wa.config_wablas', 'Wablas Multi-Device API')) ?></option>
                </select>
                <p class="text-[11px] text-slate-400 mt-1"><?= htmlspecialchars(__t('admin.wa.config_provider_hint', 'Isi token API provider yang valid untuk mengaktifkan pengiriman WhatsApp otomatis.')) ?></p>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.config_token_label', 'API Token / Secret Key')) ?></label>
                <input type="password" name="wa_gateway_token" value="<?= htmlspecialchars($wa_token) ?>" placeholder="<?= htmlspecialchars(__t('admin.wa.config_token_placeholder', 'Masukkan token API...'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none font-mono">
                <p class="text-[11px] text-slate-400 mt-1"><?= htmlspecialchars(__t('admin.wa.config_token_hint_1', 'Ambil token dari dashboard penyedia (Fonnte:')) ?> <a class="text-blue-400 underline" href="https://www.fonnte.com" target="_blank" rel="noopener">www.fonnte.com</a> &rarr; <?= htmlspecialchars(__t('admin.wa.config_token_hint_2', 'menu Device/Token). Panduan lengkap semua integrasi ada di')) ?> <a class="text-blue-400 underline" href="external_apis.php?panduan=1"><?= htmlspecialchars(__t('admin.wa.config_guide_link', 'Pengaturan API Luar &rarr; Panduan Konfigurasi Integrasi')) ?></a>.</p>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.wa.config_sender_label', 'Nomor Pengirim (Sender Number)')) ?></label>
                <input type="text" name="wa_sender_number" value="<?= htmlspecialchars($wa_sender) ?>" placeholder="<?= htmlspecialchars(__t('admin.wa.form_phone_placeholder', 'Contoh: 081234567890'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none font-mono">
            </div>

            <div class="pt-4 flex justify-end gap-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modal-config').classList.add('hidden')" class="rounded-xl border border-white/10 px-4 py-2 text-xs font-semibold text-slate-300 hover:bg-white/5 transition">
                    <?= htmlspecialchars(__t('admin.wa.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-emerald-500/25 hover:from-emerald-500 transition cursor-pointer">
                    <?= htmlspecialchars(__t('admin.wa.save_config', 'Simpan Konfigurasi')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal View Detail Log -->
<div id="modal-detail" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/70 backdrop-blur-sm p-4">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-4">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-brands fa-whatsapp text-emerald-400"></i> <?= htmlspecialchars(__t('admin.wa.detail_modal_title', 'Detail Log Pesan')) ?>
            </h3>
            <button onclick="document.getElementById('modal-detail').classList.add('hidden')" class="text-slate-400 hover:text-white cursor-pointer">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <div class="space-y-3 text-xs">
            <div class="flex justify-between py-1 border-b border-white/5">
                <span class="text-slate-400"><?= htmlspecialchars(__t('admin.wa.detail_recipient', 'Penerima')) ?>:</span>
                <span class="font-semibold text-white" id="det-recipient">-</span>
            </div>
            <div class="flex justify-between py-1 border-b border-white/5">
                <span class="text-slate-400"><?= htmlspecialchars(__t('admin.wa.detail_phone', 'Nomor Telepon')) ?>:</span>
                <span class="font-mono text-emerald-400 font-semibold" id="det-phone">-</span>
            </div>
            <div class="flex justify-between py-1 border-b border-white/5">
                <span class="text-slate-400"><?= htmlspecialchars(__t('admin.wa.detail_category_status', 'Kategori / Status')) ?>:</span>
                <span class="font-semibold text-white" id="det-cat-status">-</span>
            </div>
            <div class="py-1">
                <span class="text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.wa.detail_full_message', 'Isi Lengkap Pesan')) ?>:</span>
                <div class="p-3 rounded-xl bg-slate-950 border border-white/10 text-slate-200 whitespace-pre-wrap leading-relaxed" id="det-message"></div>
            </div>
            <div class="py-1">
                <span class="text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.wa.detail_payload', 'Payload Gateway Provider')) ?>:</span>
                <pre class="p-3 rounded-xl bg-slate-950 border border-white/10 text-[10px] text-slate-400 overflow-x-auto font-mono" id="det-payload"></pre>
            </div>
        </div>
    </div>
</div>

<script>
function setTemplate(type) {
    const today = new Date().toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' });
    const msg = document.getElementById('message_text');
    const cat = document.getElementById('target_category');

    if (type === 'presensi') {
        cat.value = 'presensi';
        msg.value = <?= json_encode(__t('admin.wa.js_template_presence', "Yth. Bpk/Ibu Wali Murid,\n\nDiberitahukan bahwa ananda tercatat TIDAK HADIR (Alpa) pada kegiatan KBM hari {today}. Mohon konfirmasi surat keterangan atau hubungi wali kelas. Terima kasih.\n\n- Humas SMA Bina Bangsa")) ?>.replace('{today}', today);
    } else if (type === 'keuangan') {
        cat.value = 'keuangan';
        msg.value = <?= json_encode(__t('admin.wa.js_template_finance', "Yth. Bpk/Ibu Wali Murid,\n\nPembayaran SPP Sekolah ananda periode {today} sebesar Rp 350.000 telah LUNAS terverifikasi otomatis. Kuitansi resmi digital dapat diunduh pada portal sekolah.\n\n- Bagian Keuangan")) ?>.replace('{today}', today);
    } else if (type === 'darurat') {
        cat.value = 'pengumuman';
        msg.value = <?= json_encode(__t('admin.wa.js_template_emergency', "PEMBERITAHUAN PENTING:\n\nSehubungan dengan kegiatan pemeliharaan sarana sekolah, KBM untuk besok dilaksanakan secara daring (PJJ) dari rumah masing-masing. Terima kasih atas kerja samanya.\n\n- Manajemen Sekolah")) ?>;
    }
}

function viewDetail(log) {
    document.getElementById('det-recipient').innerText = log.recipient_name;
    document.getElementById('det-phone').innerText = log.recipient_phone;
    document.getElementById('det-cat-status').innerText = log.category.toUpperCase() + ' (' + log.status.toUpperCase() + ')';
    document.getElementById('det-message').innerText = log.message;
    
    let formattedPayload = log.response_payload;
    try {
        formattedPayload = JSON.stringify(JSON.parse(log.response_payload), null, 2);
    } catch(e) {}
    document.getElementById('det-payload').innerText = formattedPayload || 'N/A';
    document.getElementById('modal-detail').classList.remove('hidden');
}

// Auto-fill template on initial load if empty
if (!document.getElementById('message_text').value) {
    setTemplate('presensi');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
