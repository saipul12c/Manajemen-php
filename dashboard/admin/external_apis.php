<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator']);

$message = "";
$message_type = "";

// -------------------------------------------------------------
// AJAX ENDPOINTS (AUTO-SAVE, TEST KONEKSI, TOGGLE STATUS)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_REQUEST['ajax']) && $_REQUEST['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');

    // Validasi CSRF Token
    $csrf = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($csrf) || !validateCsrfToken($csrf, false)) {
        echo json_encode([
            'success' => false,
            'message' => __t('admin.external_apis.session_expired', 'Sesi keamanan / CSRF token telah berakhir. Silakan muat ulang halaman.')
        ]);
        exit;
    }

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    // 1. Auto-Save Single Field secara Instan
    if ($action === 'auto_save') {
        $id    = (int)($_POST['id'] ?? 0);
        $field = is_string($_POST['field'] ?? null) ? trim($_POST['field']) : '';
        $value = $_POST['value'] ?? '';

        if ($id <= 0 || empty($field)) {
            echo json_encode(['success' => false, 'message' => __t('admin.external_apis.invalid_params', 'Parameter ID atau nama field tidak valid.')]);
            exit;
        }

        $success = updateExternalApiField($pdo, $id, $field, $value);
        if ($success) {
            logActivity($pdo, 'AUTO_SAVE_API', "Auto-save field '$field' pada API ID #$id");
            echo json_encode([
                'success' => true,
                'message' => __t('admin.external_apis.autosaved', 'Tersimpan otomatis ke database'),
                'timestamp' => date('H:i:s'),
                'id' => $id,
                'field' => $field
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => __t('admin.external_apis.update_failed', 'Gagal memperbarui database.')]);
        }
        exit;
    }

    // 2. Toggle Status Aktif / Nonaktif
    if ($action === 'toggle_active') {
        $id = (int)($_POST['id'] ?? 0);
        $status = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;

        $success = updateExternalApiField($pdo, $id, 'is_active', $status);
        if ($success) {
            logActivity($pdo, 'TOGGLE_API_STATUS', "Mengubah status API ID #$id menjadi: " . ($status ? 'AKTIF' : 'NONAKTIF'));
            echo json_encode([
                'success' => true,
                'message' => __t('admin.external_apis.status_updated', 'Status API berhasil diperbarui'),
                'is_active' => $status,
                'timestamp' => date('H:i:s')
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => __t('admin.external_apis.status_failed', 'Gagal mengubah status API.')]);
        }
        exit;
    }

    // 3. Uji Koneksi / Ping API Real-time
    if ($action === 'test_connection') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => __t('admin.external_apis.invalid_api_id', 'ID API tidak valid.')]);
            exit;
        }

        $result = testExternalApiConnection($pdo, $id);
        logActivity($pdo, 'TEST_EXTERNAL_API', "Uji koneksi API ID #$id: HTTP {$result['status_code']}");
        echo json_encode([
            'success' => true,
            'result' => $result
        ]);
        exit;
    }

    // 4. Hapus API Luar
    if ($action === 'delete_api') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'message' => __t('admin.external_apis.invalid_api_id', 'ID API tidak valid.')]);
            exit;
        }

        $deleted = deleteExternalApi($pdo, $id);
        if ($deleted) {
            logActivity($pdo, 'DELETE_EXTERNAL_API', "Menghapus API luar ID #$id");
            echo json_encode(['success' => true, 'message' => __t('admin.external_apis.api_deleted', 'Integrasi API berhasil dihapus dari database.')]);
        } else {
            echo json_encode(['success' => false, 'message' => __t('admin.external_apis.core_delete_forbidden', 'API sistem inti tidak dapat dihapus. Anda hanya dapat menonaktifkannya.')]);
        }
        exit;
    }

    echo json_encode(['success' => false, 'message' => __t('admin.external_apis.unknown_ajax', 'Aksi AJAX tidak dikenali.')]);
    exit;
}

// -------------------------------------------------------------
// POST HANDLER (FORM LENGKAP SIMPAN / BUAT BARU)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('admin.external_apis.csrf_invalid', 'Token keamanan CSRF tidak valid. Silakan coba kembali.');
        $message_type = "error";
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'save_api_full') {
            $api_id = saveExternalApi($pdo, $_POST);
            if ($api_id > 0) {
                logActivity($pdo, 'SAVE_EXTERNAL_API', "Menyimpan konfigurasi lengkap API luar: " . ($_POST['name'] ?? ''));
                $message = __tf('admin.external_apis.saved', ['name' => htmlspecialchars($_POST['name'] ?? '')], "Konfigurasi API ':name' berhasil disimpan ke database!");
                $message_type = "success";
            } else {
                $message = __t('admin.external_apis.save_failed', 'Terjadi kegagalan saat menyimpan API.');
                $message_type = "error";
            }
        } elseif ($action === 'reset_core_apis') {
            // Re-seed default core apis jika diperlukan
            $pdo->exec("
                INSERT IGNORE INTO `external_apis` 
                (`api_code`, `name`, `category`, `provider`, `endpoint_url`, `api_key`, `api_secret`, `auth_type`, `auth_header_name`, `http_method`, `custom_headers`, `payload_template`, `is_active`, `environment`, `timeout_seconds`, `description`)
                VALUES
                ('wa_gateway', 'WhatsApp Notification Gateway', 'whatsapp', 'Fonnte', 'https://api.fonnte.com/send', '', '', 'header', 'Authorization', 'POST', '{\"Accept\":\"application/json\"}', '{\n  \"target\": \"{target_phone}\",\n  \"message\": \"{message_text}\"\n}', 1, 'production', 10, 'Layanan API pengiriman pesan WhatsApp otomatis untuk notifikasi presensi, tagihan SPP, dan pengumuman sekolah.'),
                ('payment_gateway', 'Payment Gateway & Virtual Account (Midtrans)', 'payment', 'Midtrans Snap & Core API', 'https://app.midtrans.com/snap/v1/transactions', '', '', 'basic', 'Authorization', 'POST', '{\"Accept\":\"application/json\",\"Content-Type\":\"application/json\"}', '{\n  \"transaction_details\": {\n    \"order_id\": \"BILL-EXAMPLE-001\",\n    \"gross_amount\": 350000\n  }\n}', 1, 'production', 15, 'Integrasi gateway pembayaran online instan untuk tagihan SPP siswa (QRIS, VA BCA, Mandiri, BNI, BRI).'),
                ('email_service', 'Layanan Email Transaksional & SMTP API', 'mail', 'SendGrid / Resend API', 'https://api.sendgrid.com/v3/mail/send', '', '', 'bearer', 'Authorization', 'POST', '{\"Content-Type\":\"application/json\"}', '{\n  \"personalizations\": [\n    {\"to\": [{\"email\": \"{recipient_email}\"}]}\n  ],\n  \"from\": {\"email\": \"noreply@binabangsa.sch.id\"},\n  \"subject\": \"{subject}\",\n  \"content\": [{\"type\": \"text/plain\", \"value\": \"{body}\"}]\n}', 1, 'production', 10, 'Pengiriman surat elektronik otomatis untuk kuitansi pembayaran SPP, kartu ujian siswa, dan verifikasi PPDB.'),
                ('maps_geocoding', 'Peta Lokasi & Geocoding Geofencing', 'maps', 'Nominatim OpenStreetMap', 'https://nominatim.openstreetmap.org/search', '', '', 'none', 'Authorization', 'GET', '{\"User-Agent\":\"ManajemenPHP-SchoolSystem/1.0\"}', '{}', 1, 'production', 10, 'Verifikasi koordinat GPS latitude/longitude sekolah dan validasi radius geofencing presensi mandiri guru.'),
                ('weather_api', 'Prakiraan Cuaca Terbuka (BMKG / Open-Meteo)', 'weather', 'Open-Meteo Weather API', 'https://api.open-meteo.com/v1/forecast?latitude=-6.2088&longitude=106.8456&current_weather=true', '', '', 'none', '', 'GET', '{\"Accept\":\"application/json\"}', '{}', 1, 'production', 8, 'Data cuaca dan prakiraan suhu lingkungan sekolah secara langsung untuk monitoring kegiatan upacara dan olahraga luar ruangan.'),
                ('rfid_gateway', 'REST API Gerbang Presensi RFID / IoT', 'iot', 'ESP32 / Arduino RFID Gate', 'api/rfid_attendance.php', 'rfid_school_gate_token_2026', '', 'header', 'X-API-KEY', 'POST', '{\"Content-Type\":\"application/json\"}', '{\\n  \"card_uid\": \"04A1B2C3D4\",\\n  \"device_id\": \"GATE-01-MAIN\"\\n}', 1, 'production', 5, 'Kunci otentikasi API perangkat keras gerbang sekolah (ESP32/RFID/Barcode Scanner) untuk presensi tap kartu otomatis.');
            ");
            $message = __t('admin.external_apis.presets_restored', 'Daftar preset integrasi API bawaan sistem berhasil dipulihkan!');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// AMBIL DATA API LUAR DARI DATABASE
// -------------------------------------------------------------
$apis = getExternalApis($pdo);

// Statistik
$total_apis   = count($apis);
$active_apis  = count(array_filter($apis, fn($a) => (int)$a['is_active'] === 1));
$tested_ok    = count(array_filter($apis, fn($a) => (int)($a['last_status_code'] ?? 0) >= 200 && (int)($a['last_status_code'] ?? 0) < 400));
$sandbox_apis = count(array_filter($apis, fn($a) => ($a['environment'] ?? '') === 'sandbox'));

// Helper Icon & Warna Kategori
function getCategoryMeta(string $cat): array {
    switch ($cat) {
        case 'whatsapp':
            return ['icon' => 'fa-brands fa-whatsapp', 'color' => 'emerald', 'bg' => 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20', 'label' => __t('admin.external_apis.cat_whatsapp', 'WhatsApp Gateway')];
        case 'payment':
            return ['icon' => 'fa-solid fa-credit-card', 'color' => 'blue', 'bg' => 'bg-blue-500/10 text-blue-400 border-blue-500/20', 'label' => __t('admin.external_apis.cat_payment', 'Payment Gateway')];

        case 'mail':
            return ['icon' => 'fa-solid fa-envelope', 'color' => 'amber', 'bg' => 'bg-amber-500/10 text-amber-400 border-amber-500/20', 'label' => __t('admin.external_apis.cat_mail', 'Email & SMTP')];
        case 'maps':
            return ['icon' => 'fa-solid fa-map-location-dot', 'color' => 'rose', 'bg' => 'bg-rose-500/10 text-rose-400 border-rose-500/20', 'label' => __t('admin.external_apis.cat_maps', 'Maps & Geocoding')];
        case 'weather':
            return ['icon' => 'fa-solid fa-cloud-sun', 'color' => 'cyan', 'bg' => 'bg-cyan-500/10 text-cyan-400 border-cyan-500/20', 'label' => __t('admin.external_apis.cat_weather', 'Cuaca & BMKG')];
        case 'iot':
            return ['icon' => 'fa-solid fa-microchip', 'color' => 'teal', 'bg' => 'bg-teal-500/10 text-teal-400 border-teal-500/20', 'label' => __t('admin.external_apis.cat_iot', 'IoT & Hardware RFID')];
        default:
            return ['icon' => 'fa-solid fa-plug', 'color' => 'indigo', 'bg' => 'bg-indigo-500/10 text-indigo-400 border-indigo-500/20', 'label' => __t('admin.external_apis.cat_custom', 'Kustom REST API')];
    }
}

$page_title = __t('admin.external_apis.page_title', 'Pengaturan API Luar & Integrasi');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-8">
    <!-- Top Header & Breadcrumb -->
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs text-slate-400 mb-1">
                <a href="<?= $dash_url ?>index.php" class="hover:text-white transition"><?= htmlspecialchars(__t('admin.external_apis.breadcrumb_dashboard', 'Dashboard')) ?></a>
                <span>/</span>
                <a href="<?= $dash_url ?>admin/settings.php" class="hover:text-white transition"><?= htmlspecialchars(__t('admin.external_apis.breadcrumb_settings', 'Pengaturan')) ?></a>
                <span>/</span>
                <span class="text-blue-400 font-medium"><?= htmlspecialchars(__t('admin.external_apis.breadcrumb_apis', 'API Luar & Integrasi')) ?></span>
            </div>
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-tr from-cyan-600 via-blue-600 to-indigo-600 text-white shadow-lg shadow-blue-500/20">
                    <i class="fa-solid fa-cloud-arrow-up text-xl"></i>
                </div>
                <div>
                    <h1 class="text-2xl font-black text-white tracking-tight flex items-center gap-3">
                        <?= htmlspecialchars(__t('admin.external_apis.title', 'Pengaturan Integrasi API Luar')) ?>
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/10 px-3 py-0.5 text-xs font-semibold text-emerald-400 border border-emerald-500/20">
                            <span class="h-2 w-2 rounded-full bg-emerald-400 animate-pulse"></span> <?= htmlspecialchars(__t('admin.external_apis.autosave_active', 'Auto-Save DB Aktif')) ?>
                        </span>
                    </h1>
                    <p class="text-sm text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.subtitle', 'Atur kredensial, endpoint eksternal, dan uji respon API secara langsung dengan penyimpanan otomatis ke database.')) ?></p>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <button type="button" onclick="openAddModal()" 
                    class="rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-white px-4 py-2.5 text-xs font-bold transition shadow-lg shadow-blue-600/30 flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('admin.external_apis.add_api', 'Tambah API Luar')) ?>
            </button>
            <button type="button" onclick="testAllApis()" id="btnTestAll"
                    class="rounded-xl border border-white/10 bg-slate-800/80 hover:bg-slate-700/80 text-slate-200 px-4 py-2.5 text-xs font-semibold transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-satellite-dish text-cyan-400"></i> <?= htmlspecialchars(__t('admin.external_apis.test_all', 'Uji Semua Koneksi')) ?>
            </button>
            <a href="wa_gateway.php" class="rounded-xl border border-emerald-500/20 bg-emerald-500/10 hover:bg-emerald-500/20 text-emerald-300 px-3.5 py-2.5 text-xs font-semibold transition flex items-center gap-1.5">
                <i class="fa-brands fa-whatsapp text-sm"></i> <?= htmlspecialchars(__t('admin.external_apis.wa_log_panel', 'Panel Log WA')) ?>
            </a>
        </div>
    </div>

    <!-- Alert Notifikasi Flash -->
    <?php if ($message): ?>
        <div class="rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-lg"></i>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-xs font-semibold opacity-70 hover:opacity-100 cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    <?php endif; ?>

    <?php
    $guideScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $guideHost = function_exists('getSafeHttpHost') ? getSafeHttpHost() : ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $guideScriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/dashboard/admin/external_apis.php'));
    $guideRootPath = rtrim(dirname(dirname($guideScriptDir)), '/');
    $guideBaseUrl = $guideScheme . '://' . $guideHost . $guideRootPath;
    $guideWebhookUrl = $guideBaseUrl . '/api/payment_webhook.php';
    $guideGoogleRedirect = $guideBaseUrl . '/auth/google_callback.php';
    ?>
    <!-- Panduan Konfigurasi Integrasi -->
    <details class="rounded-2xl border border-white/10 bg-slate-900/60 shadow-sm" <?= isset($_GET['panduan']) ? 'open' : '' ?>>
        <summary class="cursor-pointer px-5 py-4 text-sm font-bold text-white flex items-center gap-2">
            <i class="fa-solid fa-book-open text-blue-400"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_title', 'Panduan Konfigurasi Integrasi (WhatsApp, Midtrans, Email, Google SSO, Web Push, RFID)')) ?>
            <span class="ml-auto text-[11px] font-medium text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.guide_click', 'Klik untuk langkah demi langkah')) ?></span>
        </summary>
        <div class="px-5 pb-5 space-y-4 text-sm text-slate-300">
            <!-- Ringkasan pemetaan kolom per integrasi: setiap provider berbeda -->
            <div class="overflow-x-auto rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <p class="font-bold text-white text-xs mb-2"><i class="fa-solid fa-table-list text-blue-400 mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_summary', 'Ringkasan: nilai apa masuk ke kolom mana?')) ?></p>
                <table class="w-full min-w-[720px] text-left text-[11px]">
                    <thead class="text-slate-400 uppercase text-[9px]"><tr><th class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.th_integration', 'Integrasi')) ?></th><th class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.th_api_key', 'API Key')) ?></th><th class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.th_api_secret', 'API Secret / Client Secret')) ?></th><th class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.th_endpoint', 'Endpoint URL')) ?></th><th class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.th_configured_from', 'Diatur dari')) ?></th></tr></thead>
                    <tbody class="divide-y divide-white/5 text-slate-300">
                        <tr><td class="py-1.5 pr-3 font-semibold text-emerald-300">WhatsApp (Fonnte)</td><td class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.device_token', 'Token perangkat')) ?></td><td class="py-1.5 pr-3 text-slate-500">—</td><td class="py-1.5 pr-3 font-mono">https://api.fonnte.com/send</td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel_wa', 'Panel ini / Panel Log WA')) ?></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-purple-300">Midtrans</td><td class="py-1.5 pr-3">Server Key</td><td class="py-1.5 pr-3">Client Key</td><td class="py-1.5 pr-3 font-mono">app.midtrans.com/snap/v1/transactions</td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel', 'Panel ini')) ?></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-amber-300">Email (SendGrid/Resend/Brevo)</td><td class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.provider_api_key', 'API Key penyedia')) ?></td><td class="py-1.5 pr-3 text-slate-500">—</td><td class="py-1.5 pr-3 font-mono"><?= htmlspecialchars(__t('admin.external_apis.per_provider', 'sesuai penyedia')) ?></td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel', 'Panel ini')) ?></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-sky-300">Telegram</td><td class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.bot_token', 'Bot token')) ?></td><td class="py-1.5 pr-3">Chat ID</td><td class="py-1.5 pr-3 font-mono">https://api.telegram.org</td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel', 'Panel ini')) ?> (<?= htmlspecialchars(__t('admin.external_apis.add_api', 'tambah API')) ?> <code>telegram_gateway</code>) / env</td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-indigo-300">Zoom</td><td class="py-1.5 pr-3">Client ID</td><td class="py-1.5 pr-3">Client Secret + <em>Custom Headers</em> <code>{"account_id":"…"}</code></td><td class="py-1.5 pr-3 font-mono">https://zoom.us/oauth/token</td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel', 'Panel ini')) ?> (preset Zoom) / env</td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-teal-300">SMS (Twilio)</td><td class="py-1.5 pr-3">Account SID</td><td class="py-1.5 pr-3">Auth Token</td><td class="py-1.5 pr-3 font-mono">api.twilio.com/2010-04-01/Accounts/{sid}/Messages.json</td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel', 'Panel ini')) ?> + env <code>TWILIO_FROM</code></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-cyan-300">FCM (push mobile)</td><td class="py-1.5 pr-3" colspan="3">JSON service account Firebase (<?= htmlspecialchars(__t('admin.external_apis.one_column', 'satu kolom')) ?>)</td><td class="py-1.5">Env <code>FCM_SERVICE_ACCOUNT_JSON</code> <?= htmlspecialchars(__t('admin.external_apis.or_row', 'atau baris')) ?> <code>fcm_gateway</code></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-rose-300"><?= htmlspecialchars(__t('admin.external_apis.rfid_gate', 'RFID gerbang')) ?></td><td class="py-1.5 pr-3"><?= htmlspecialchars(__t('admin.external_apis.gate_api_key', 'Kunci API gerbang')) ?></td><td class="py-1.5 pr-3 text-slate-500">—</td><td class="py-1.5 pr-3 font-mono">internal (api/rfid_*.php)</td><td class="py-1.5"><?= htmlspecialchars(__t('admin.external_apis.this_panel', 'Panel ini')) ?> (<code>rfid_gateway</code>)</td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-rose-300">Google / Microsoft SSO</td><td class="py-1.5 pr-3">Client ID</td><td class="py-1.5 pr-3">Client Secret</td><td class="py-1.5 pr-3 text-slate-500">—</td><td class="py-1.5"><?= htmlspecialchars(__tf('admin.external_apis.school_settings_section', ['section' => 9], 'Pengaturan Sekolah §:section')) ?></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-teal-300">Captcha (Turnstile)</td><td class="py-1.5 pr-3">Site Key</td><td class="py-1.5 pr-3">Secret Key</td><td class="py-1.5 pr-3 text-slate-500">—</td><td class="py-1.5"><?= htmlspecialchars(__tf('admin.external_apis.school_settings_section', ['section' => 10], 'Pengaturan Sekolah §:section')) ?></td></tr>
                        <tr><td class="py-1.5 pr-3 font-semibold text-cyan-300">Web Push (VAPID)</td><td class="py-1.5 pr-3" colspan="3">Public/Private Key + Subject</td><td class="py-1.5"><?= htmlspecialchars(__tf('admin.external_apis.school_settings_section', ['section' => 11], 'Pengaturan Sekolah §:section')) ?> (<?= htmlspecialchars(__t('admin.external_apis.env_optional', 'env opsional')) ?>)</td></tr>
                    </tbody>
                </table>
                <p class="mt-2 text-[10px] text-slate-500"><?= htmlspecialchars(__t('admin.external_apis.guide_note', 'Semua kolom kartu di halaman ini (endpoint, API Key, Secret, tipe auth, header, method, custom headers, template payload, environment, timeout, status aktif) dapat diubah langsung dari frontend dan tersimpan otomatis.')) ?></p>
            </div>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4" open>
                <summary class="cursor-pointer font-bold text-emerald-300"><i class="fa-brands fa-whatsapp mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_wa_title', 'WhatsApp Gateway — Fonnte (default)')) ?></summary>
                <ol class="list-decimal ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_wa_open', 'Buka')) ?> <a class="text-blue-400 underline" href="https://www.fonnte.com" target="_blank" rel="noopener">www.fonnte.com</a><?= htmlspecialchars(__t('admin.external_apis.guide_wa_step1', ', daftar/masuk, lalu hubungkan nomor perangkat (scan QR) di dashboard Fonnte.')) ?></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_wa_copy', 'Salin')) ?> <strong>API Token</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_wa_device', 'perangkat dari dashboard Fonnte.')) ?></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_wa_on_card', 'Pada kartu')) ?> <strong>WhatsApp Notification Gateway</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_wa_on_page', 'di halaman ini (atau menu')) ?> <em><?= htmlspecialchars(__t('admin.external_apis.guide_wa_menu', 'Panel Log WA → Konfigurasi API')) ?></em><?= htmlspecialchars(__t('admin.external_apis.guide_wa_fill', '), isi kolom')) ?> <strong>API Key / Token</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_wa_with_token', 'dengan token tersebut. Endpoint default')) ?> <code class="text-emerald-300">https://api.fonnte.com/send</code> <?= htmlspecialchars(__t('admin.external_apis.guide_wa_no_change', 'tidak perlu diubah.')) ?></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_wa_click', 'Klik')) ?> <strong><?= htmlspecialchars(__t('admin.external_apis.guide_wa_test_btn', 'Uji Koneksi (Ping)')) ?></strong><?= htmlspecialchars(__t('admin.external_apis.guide_wa_step4', ', lalu kirim pesan uji dari halaman Panel Log WA. Bila token kosong, fitur WA otomatis nonaktif dan halaman lain menampilkan labelnya.')) ?></li>
                </ol>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-purple-300"><i class="fa-solid fa-credit-card mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_payment_title', 'Payment Gateway — Midtrans Snap (Bayar Online)')) ?></summary>
                <ol class="list-decimal ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_open', 'Buka')) ?> <a class="text-blue-400 underline" href="https://dashboard.midtrans.com" target="_blank" rel="noopener">dashboard.midtrans.com</a><?= htmlspecialchars(__t('admin.external_apis.guide_pay_step1', ', aktifkan akun merchant, lalu masuk')) ?> <strong>Settings &rarr; Access keys</strong>.</li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_copy', 'Salin')) ?> <strong>Server Key</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_to_column', 'ke kolom')) ?> <strong>API Key</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_pay_card', 'pada kartu Payment Gateway, dan')) ?> <strong>Client Key</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_to_column', 'ke kolom')) ?> <em>Client Secret / Merchant ID</em>.</li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_pay_env', 'Sesuaikan lingkungan: Sandbox memakai Server Key')) ?> <code>SB-Mid-server-…</code><?= htmlspecialchars(__t('admin.external_apis.guide_endpoint', ', Endpoint')) ?> <code>https://app.sandbox.midtrans.com/snap/v1/transactions</code><?= htmlspecialchars(__t('admin.external_apis.guide_environment', ', Environment')) ?> <em>Sandbox</em>. <?= htmlspecialchars(__t('admin.external_apis.guide_pay_prod', 'Production memakai')) ?> <code>Mid-server-…</code><?= htmlspecialchars(__t('admin.external_apis.guide_endpoint', ', Endpoint')) ?> <code>https://app.midtrans.com/snap/v1/transactions</code><?= htmlspecialchars(__t('admin.external_apis.guide_environment', ', Environment')) ?> <em>Production</em>.</li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_pay_webhook', 'Di Midtrans (')) ?><strong>Settings &rarr; Configuration / Payment Notification URL</strong><?= htmlspecialchars(__t('admin.external_apis.guide_pay_webhook2', '), daftarkan webhook berikut agar tagihan otomatis lunas setelah pembayaran terverifikasi:')) ?><br><code class="text-purple-300 break-all"><?= htmlspecialchars($guideWebhookUrl) ?></code></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_click', 'Klik')) ?> <strong><?= htmlspecialchars(__t('admin.external_apis.guide_test_ping', 'Uji Koneksi (Ping)')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_pay_step5', 'di kartu ini. Tombol "Bayar Online" hanya muncul untuk siswa/orang tua setelah kartu ini terkonfigurasi; bila belum, tombol diganti label "Belum Aktif".')) ?></li>
                </ol>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-amber-300"><i class="fa-solid fa-envelope mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_email_title', 'Email Transaksional — SendGrid / Resend / Brevo')) ?></summary>
                <ol class="list-decimal ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_email_pick', 'Pilih penyedia:')) ?> <a class="text-blue-400 underline" href="https://app.sendgrid.com" target="_blank" rel="noopener">SendGrid</a><?= htmlspecialchars(__t('admin.external_apis.guide_email_sendgrid', ' (Settings → API Keys, verifikasi')) ?> <em>Single Sender</em>), <a class="text-blue-400 underline" href="https://resend.com/api-keys" target="_blank" rel="noopener">Resend</a><?= htmlspecialchars(__t('admin.external_apis.guide_email_resend', ' (verifikasi domain pengirim), atau')) ?> <a class="text-blue-400 underline" href="https://app.brevo.com" target="_blank" rel="noopener">Brevo</a><?= htmlspecialchars(__t('admin.external_apis.guide_email_brevo', ' (menu SMTP & API).')) ?></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_fill', 'Isi')) ?> <strong>API Key</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_and', 'dan')) ?> <strong>Endpoint URL</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_email_step2', 'penyedia pada kartu Layanan Email di halaman ini (default seeded: SendGrid). Alamat pengirim diambil dari')) ?> <em><?= htmlspecialchars(__t('admin.external_apis.guide_school_email', 'Email Sekolah')) ?></em> <?= htmlspecialchars(__t('admin.external_apis.guide_in_settings', 'di Pengaturan Sekolah.')) ?></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_email_placeholders', 'Bila memakai template JSON sendiri, placeholder yang diganti otomatis:')) ?> <code>{recipient_email}</code>, <code>{subject}</code>, <code>{body}</code>, <code>{from_email}</code>.</li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_email_step4', 'Email dipakai untuk tautan pemulihan kata sandi dan notifikasi transaksional. Bila kartu ini belum terkonfigurasi, fungsi email nonaktif dan halaman terkait menampilkannya sebagai pesan error, bukan seolah-olah terkirim.')) ?></li>
                </ol>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-rose-300"><i class="fa-brands fa-google mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_google_title', 'Login Google SSO (OAuth)')) ?></summary>
                <ol class="list-decimal ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_open', 'Buka')) ?> <a class="text-blue-400 underline" href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console &rarr; APIs &amp; Services &rarr; Credentials</a><?= htmlspecialchars(__t('admin.external_apis.guide_google_create', ', buat')) ?> <strong>OAuth client ID</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_google_type', 'tipe')) ?> <em>Web application</em>.</li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_add', 'Tambahkan')) ?> <strong>Authorized redirect URI</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_exactly', 'berikut persis sama:')) ?><br><code class="text-rose-300 break-all"><?= htmlspecialchars($guideGoogleRedirect) ?></code></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_fill', 'Isi')) ?> <strong>Client ID</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_and', 'dan')) ?> <strong>Client Secret</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_google_on', 'pada bagian')) ?> <em><?= htmlspecialchars(__t('admin.external_apis.guide_google_sso', 'SSO Google')) ?></em> <?= htmlspecialchars(__t('admin.external_apis.guide_google_in_menu', 'di menu Pengaturan Sekolah (atau env')) ?> <code>GOOGLE_CLIENT_ID</code>/<code>GOOGLE_CLIENT_SECRET</code> <?= htmlspecialchars(__t('admin.external_apis.guide_on_server', 'di server).')) ?></li>
                    <li><?= htmlspecialchars(__t('admin.external_apis.guide_google_step4', 'Bila belum diisi, tombol "Login dengan Google" di halaman login tampil nonaktif berlabel belum dikonfigurasi — login biasa tetap berfungsi.')) ?></li>
                </ol>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-cyan-300"><i class="fa-solid fa-bell mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_push_title', 'Web Push & RFID / Perangkat Eksternal')) ?></summary>
                <ul class="list-disc ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><strong>Web Push:</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_push_configured', 'diatur di')) ?> <a class="text-blue-400 underline" href="settings.php"><?= htmlspecialchars(__t('admin.external_apis.guide_school_settings11', 'Pengaturan Sekolah §11')) ?></a><?= htmlspecialchars(__t('admin.external_apis.guide_push_fill', ' (isi Public/Private Key & Subject, atau klik')) ?> <em><?= htmlspecialchars(__t('admin.external_apis.guide_generate_vapid', 'Generate Kunci VAPID')) ?></em><?= htmlspecialchars(__t('admin.external_apis.guide_push_env', '). Env')) ?> <code>VAPID_PUBLIC_KEY</code>/<code>VAPID_PRIVATE_KEY</code>/<code>VAPID_SUBJECT</code> <?= htmlspecialchars(__t('admin.external_apis.guide_push_fallback', 'tetap didukung sebagai fallback. Bila kosong, tombol push di header nonaktif berlabel "Web Push belum dikonfigurasi" dan notifikasi tetap masuk ke pusat notifikasi dalam aplikasi.')) ?></li>
                    <li><strong><?= htmlspecialchars(__t('admin.external_apis.guide_rfid_gate', 'Gerbang RFID:')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_rfid_fill', 'isi API Key pada kartu integrasi RFID (atau setting')) ?> <code>api_gateway_key</code><?= htmlspecialchars(__t('admin.external_apis.guide_rfid_send', '), lalu perangkat mengirim header')) ?> <code>X-API-KEY</code> / <code>Authorization: Bearer</code> <?= htmlspecialchars(__t('admin.external_apis.guide_to', 'ke')) ?> <code><?= htmlspecialchars($guideBaseUrl) ?>/api/rfid_attendance.php</code>.</li>
                    <li><strong><?= htmlspecialchars(__t('admin.external_apis.guide_other_api', 'API lain (Maps, cuaca, webhook custom):')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_other_add', 'tambah melalui tombol')) ?> <em><?= htmlspecialchars(__t('admin.external_apis.guide_add_api', 'Tambah API Luar')) ?></em><?= htmlspecialchars(__t('admin.external_apis.guide_other_note', '; kartu hanya berfungsi sebagai konfigurasi + uji koneksi + event broadcast, tidak ada fitur aplikasi lain yang bergantung padanya.')) ?></li>
                </ul>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-sky-300"><i class="fa-brands fa-telegram mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_telegram_title', 'Telegram Alert Admin/IT & Zoom Kelas Live')) ?></summary>
                <ul class="list-disc ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><strong>Telegram:</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_tg_create', 'buat bot via')) ?> <span class="font-mono">@BotFather</span><?= htmlspecialchars(__t('admin.external_apis.guide_tg_copy', ', salin token; dapatkan chat ID (kirim pesan ke bot lalu buka')) ?> <span class="font-mono">api.telegram.org/bot&lt;token&gt;/getUpdates</span><?= htmlspecialchars(__t('admin.external_apis.guide_tg_save', '). Simpan sebagai baris')) ?> <span class="font-mono">telegram_gateway</span><?= htmlspecialchars(__t('admin.external_apis.guide_tg_or_env', ' (API Key = token, API Secret = chat ID) atau env')) ?> <span class="font-mono">TELEGRAM_BOT_TOKEN</span>/<span class="font-mono">TELEGRAM_CHAT_ID</span><?= htmlspecialchars(__t('admin.external_apis.guide_tg_used', '. Dipakai alert backup database dan pembayaran gateway masuk.')) ?></li>
                    <li><strong>Zoom:</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_zoom_create', 'buat Server-to-Server OAuth app di Zoom Marketplace; isi Client ID, Client Secret, dan Account ID (Account ID disimpan di')) ?> <em>Custom Headers</em> <?= htmlspecialchars(__t('admin.external_apis.guide_zoom_json', 'berformat JSON')) ?> <span class="font-mono">{"account_id":"..."}</span><?= htmlspecialchars(__t('admin.external_apis.guide_zoom_note', '). Bila belum dikonfigurasi, pembuatan kelas Zoom otomatis nonaktif dan guru diminta menempel tautan manual.')) ?></li>
                </ul>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-rose-300"><i class="fa-solid fa-stamp mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_tte_title', 'TTE Tersertifikasi (BSrE) & e-Meterai (PERURI) & SMS Gateway')) ?></summary>
                <ul class="list-disc ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><strong>TTE/e-Meterai:</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_tte_need', 'memerlukan kontrak resmi dengan BSrE (Badan Siber dan Sandi Negara) atau PERURI. Setelah kredensial diterima, isi baris')) ?> <span class="font-mono">bsre_esign</span> / <span class="font-mono">emeterai_peruri</span> <?= htmlspecialchars(__t('admin.external_apis.guide_tte_panel', 'di panel ini. Selama belum ada, dokumen tetap memakai TTE QR lokal yang dihasilkan sistem (bukan tanda tangan elektronik tersertifikasi).')) ?></li>
                    <li><strong>SMS Gateway:</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_sms_fill', 'isi baris')) ?> <span class="font-mono">sms_gateway</span> <?= htmlspecialchars(__t('admin.external_apis.guide_sms_twilio', '(Twilio: Endpoint')) ?> <span class="font-mono">https://api.twilio.com/2010-04-01/Accounts/{sid}/Messages.json</span><?= htmlspecialchars(__t('admin.external_apis.guide_sms_keys', ', API Key = Account SID, API Secret = Auth Token) dan nomor pengirim di env')) ?> <span class="font-mono">TWILIO_FROM</span> <?= htmlspecialchars(__t('admin.external_apis.guide_or_setting', 'atau setting')) ?> <span class="font-mono">sms_sender_number</span><?= htmlspecialchars(__t('admin.external_apis.guide_sms_note', '. Dipakai sebagai saluran alternatif OTP pemulihan sandi.')) ?></li>
                    <li><strong><?= htmlspecialchars(__t('admin.external_apis.guide_fcm', 'Push mobile (FCM):')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_fcm_fill', 'unduh service account Firebase lalu isi env')) ?> <span class="font-mono">FCM_SERVICE_ACCOUNT_JSON</span> <?= htmlspecialchars(__t('admin.external_apis.guide_fcm_json', '(isi JSON atau path berkas) atau baris')) ?> <span class="font-mono">fcm_gateway</span> <?= htmlspecialchars(__t('admin.external_apis.guide_fcm_panel', 'di panel ini. Aplikasi mobile mendaftarkan token lewat REST API')) ?> <span class="font-mono">POST ?route=device_token</span><?= htmlspecialchars(__t('admin.external_apis.guide_fcm_note', '. Tanpa kredensial, push browser (Web Push) tetap berjalan.')) ?></li>
                </ul>
            </details>

            <details class="rounded-xl border border-white/10 bg-slate-950/60 p-4">
                <summary class="cursor-pointer font-bold text-blue-300"><i class="fa-solid fa-plug mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.guide_support_title', 'Xendit, SLiMS Perpustakaan & Cuaca Open-Meteo (integrasi pendukung)')) ?></summary>
                <ul class="list-disc ml-5 mt-2 space-y-1 text-xs leading-relaxed">
                    <li><strong><?= htmlspecialchars(__t('admin.external_apis.guide_xendit', 'Xendit (alternatif payment gateway):')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_open', 'Buka')) ?> <a class="text-blue-400 underline" href="https://dashboard.xendit.co" target="_blank" rel="noopener">dashboard.xendit.co</a> &rarr; <em>Settings &rarr; Developers &rarr; API Keys</em><?= htmlspecialchars(__t('admin.external_apis.guide_xendit_copy', ', salin Secret Key ke')) ?> <strong>API Key</strong> <?= htmlspecialchars(__t('admin.external_apis.guide_xendit_auth', '(tipe auth')) ?> <em>Basic</em><?= htmlspecialchars(__t('admin.external_apis.guide_xendit_empty', ', API Secret dikosongkan), Endpoint')) ?> <span class="font-mono">https://api.xendit.co/v2/invoices</span><?= htmlspecialchars(__t('admin.external_apis.guide_xendit_note', '. Catatan: tombol "Bayar Online" saat ini hanya membuat transaksi Midtrans; konfigurasi Xendit dipakai untuk webhook HMAC-SHA256 (header')) ?> <span class="font-mono">x-callback-token</span> <?= htmlspecialchars(__t('admin.external_apis.guide_xendit_secret', 'sebagai secret) dan event broadcast.')) ?></li>
                    <li><strong><?= htmlspecialchars(__t('admin.external_apis.guide_slims', 'SLiMS Perpustakaan:')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_slims_install', 'pasang SLiMS di server perpustakaan dan aktifkan REST API-nya, lalu isi endpoint katalog (mis.')) ?> <span class="font-mono">http://server-slims/slims/api/item</span><?= htmlspecialchars(__t('admin.external_apis.guide_slims_key', ') + API key bila ada. Untuk akses database langsung, class')) ?> <span class="font-mono">SentinelDatabaseManager</span> <?= htmlspecialchars(__t('admin.external_apis.guide_slims_env', 'membaca env')) ?> <span class="font-mono">DB_SLIMS_HOST/NAME/USER/PASS/PORT</span> <?= htmlspecialchars(__t('admin.external_apis.guide_or_row', 'atau baris')) ?> <span class="font-mono">db_slims</span><?= htmlspecialchars(__t('admin.external_apis.guide_slims_note', '. Tanpa konfigurasi, katalog perpustakaan lokal tetap berjalan normal.')) ?></li>
                    <li><strong><?= htmlspecialchars(__t('admin.external_apis.guide_weather', 'Cuaca Open-Meteo:')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.guide_weather_note', 'tidak memerlukan kunci API. Widget cuaca di header dashboard otomatis memakai koordinat sekolah dari Pengaturan Sekolah. Preset Open-Meteo di panel ini hanya diperlukan bila ingin endpoint kustom.')) ?></li>
                </ul>
            </details>
        </div>
    </details>

    <!-- Summary Metrics Cards -->
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.metric_total', 'Total API Terdaftar')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/10 text-blue-400">
                    <i class="fa-solid fa-network-wired text-sm"></i>
                </span>
            </div>
            <p class="mt-2 text-2xl font-bold text-white"><?= $total_apis ?></p>
            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('admin.external_apis.metric_total_sub', 'Integrasi sistem')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.metric_active', 'API Aktif')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-400">
                    <i class="fa-solid fa-toggle-on text-sm"></i>
                </span>
            </div>
            <p class="mt-2 text-2xl font-bold text-emerald-400"><?= $active_apis ?></p>
            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('admin.external_apis.metric_active_sub', 'Siap digunakan aplikasi')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.metric_verified', 'Koneksi Terverifikasi')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-cyan-500/10 text-cyan-400">
                    <i class="fa-solid fa-check-double text-sm"></i>
                </span>
            </div>
            <p class="mt-2 text-2xl font-bold text-cyan-400"><?= $tested_ok ?></p>
            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('admin.external_apis.metric_verified_sub', 'Status HTTP OK (2xx/3xx)')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-sm">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.metric_sandbox', 'Mode Sandbox')) ?></span>
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/10 text-amber-400">
                    <i class="fa-solid fa-flask-vial text-sm"></i>
                </span>
            </div>
            <p class="mt-2 text-2xl font-bold text-amber-400"><?= $sandbox_apis ?></p>
            <p class="text-[11px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('admin.external_apis.metric_sandbox_sub', 'Uji coba / testing')) ?></p>
        </div>
    </div>

    <!-- Filter & Search Toolbar -->
    <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 bg-slate-900/40 p-3 rounded-2xl border border-white/10">
        <!-- Search Input -->
        <div class="relative flex-1 max-w-md">
            <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-xs text-slate-400"></i>
            <input type="text" id="searchInput" oninput="filterCards()" placeholder="<?= htmlspecialchars(__t('admin.external_apis.search_placeholder', 'Cari nama API, provider, atau URL endpoint...'), ENT_QUOTES, 'UTF-8') ?>"
                   class="w-full rounded-xl border border-white/10 bg-slate-950/80 pl-9 pr-4 py-2 text-xs text-white placeholder-slate-500 focus:border-blue-500 focus:outline-none transition">
        </div>

        <!-- Category Pills -->
        <div class="flex items-center gap-1.5 overflow-x-auto pb-1 sm:pb-0 custom-scrollbar text-xs">
            <button type="button" onclick="setCategoryFilter('semua', this)" class="category-btn active px-3 py-1.5 rounded-xl font-semibold transition border border-blue-500/30 bg-blue-600/20 text-blue-300">
                <?= htmlspecialchars(__tf('admin.external_apis.cat_all', ['count' => $total_apis], 'Semua (:count)')) ?>
            </button>
            <button type="button" onclick="setCategoryFilter('whatsapp', this)" class="category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white">
                <i class="fa-brands fa-whatsapp text-emerald-400 mr-1"></i> WhatsApp
            </button>
            <button type="button" onclick="setCategoryFilter('payment', this)" class="category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white">
                <i class="fa-solid fa-credit-card text-blue-400 mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.cat_payment', 'Payment')) ?>
            </button>
            <button type="button" onclick="setCategoryFilter('mail', this)" class="category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white">
                <i class="fa-solid fa-envelope text-amber-400 mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.cat_email', 'Email')) ?>
            </button>
            <button type="button" onclick="setCategoryFilter('maps', this)" class="category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white">
                <i class="fa-solid fa-map-location-dot text-rose-400 mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.cat_maps', 'Maps')) ?>
            </button>
            <button type="button" onclick="setCategoryFilter('weather', this)" class="category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white">
                <i class="fa-solid fa-cloud-sun text-cyan-400 mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.cat_weather', 'Cuaca')) ?>
            </button>
            <button type="button" onclick="setCategoryFilter('custom', this)" class="category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white">
                <i class="fa-solid fa-plug text-indigo-400 mr-1"></i> <?= htmlspecialchars(__t('admin.external_apis.cat_custom', 'Kustom')) ?>
            </button>
        </div>
    </div>

    <!-- Live Grid Cards: Dedicated API Cards -->
    <div id="apiCardsGrid" class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <?php foreach ($apis as $api):
            $catMeta = getCategoryMeta($api['category']);
            $is_active = ((int)$api['is_active'] === 1);
            $is_core = in_array($api['api_code'], ['wa_gateway', 'payment_gateway'], true);
            $apiConfigured = function_exists('isExternalApiConfigured')
                ? isExternalApiConfigured($pdo, (string)$api['api_code'])
                : (trim((string)($api['api_key'] ?? '')) !== '' || trim((string)($api['api_secret'] ?? '')) !== '');
        ?>
        <div class="api-card rounded-3xl border border-white/10 bg-slate-900/70 p-6 backdrop-blur shadow-xl transition hover:border-white/20 flex flex-col justify-between"
             data-category="<?= htmlspecialchars($api['category']) ?>"
             data-name="<?= htmlspecialchars(strtolower($api['name'] . ' ' . $api['provider'] . ' ' . $api['endpoint_url'])) ?>"
             id="card-api-<?= $api['id'] ?>">

            <div>
                <!-- Card Header -->
                <div class="flex items-start justify-between gap-4 pb-4 border-b border-white/10">
                    <div class="flex items-center gap-3">
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl border <?= $catMeta['bg'] ?> text-lg shadow-inner">
                            <i class="<?= $catMeta['icon'] ?>"></i>
                        </div>
                        <div>
                            <div class="flex items-center gap-2 flex-wrap">
                                <h3 class="font-bold text-white text-base tracking-tight"><?= htmlspecialchars($api['name']) ?></h3>
                                <span class="rounded-md border border-white/10 bg-white/5 px-2 py-0.5 text-[10px] font-mono text-slate-300">
                                    <?= htmlspecialchars($api['api_code']) ?>
                                </span>
                                <?php if ($apiConfigured): ?>
                                    <span class="rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.external_apis.configured', 'Terkonfigurasi')) ?></span>
                                <?php else: ?>
                                    <span class="rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"><?= htmlspecialchars(__t('admin.external_apis.not_configured', 'Belum Dikonfigurasi')) ?></span>
                                <?php endif; ?>
                            </div>
                            <p class="text-xs text-slate-400 mt-0.5 flex items-center gap-2">
                                <span class="inline-flex items-center gap-1 font-medium text-slate-300">
                                    <i class="fa-solid fa-server text-[10px] text-blue-400"></i> <?= htmlspecialchars($api['provider']) ?>
                                </span>
                                <span>•</span>
                                <span class="text-[11px] <?= ($api['environment'] ?? '') === 'production' ? 'text-emerald-400' : 'text-amber-400' ?>">
                                    â— <?= ucfirst($api['environment'] ?? 'production') ?>
                                </span>
                            </p>
                        </div>
                    </div>

                    <!-- Instant Toggle Switch -->
                    <div class="flex flex-col items-end gap-1 shrink-0">
                        <label class="relative inline-flex items-center cursor-pointer">
                            <input type="checkbox" class="sr-only peer" 
                                   <?= $is_active ? 'checked' : '' ?> 
                                   onchange="toggleApiStatus(<?= $api['id'] ?>, this)">
                            <div class="w-11 h-6 bg-slate-800 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-emerald-600"></div>
                        </label>
                        <span class="text-[10px] font-semibold status-label <?= $is_active ? 'text-emerald-400' : 'text-slate-500' ?>" id="status-label-<?= $api['id'] ?>">
                            <?= htmlspecialchars($is_active ? __t('admin.external_apis.active', 'Aktif') : __t('admin.external_apis.inactive', 'Nonaktif')) ?>
                        </span>
                    </div>
                </div>

                <!-- Auto-Save Status Bar Realtime -->
                <div class="flex items-center justify-between text-[11px] pt-3 pb-2 text-slate-400" id="save-indicator-<?= $api['id'] ?>">
                    <span class="flex items-center gap-1.5 text-slate-500 font-mono text-[10px]">
                        <i class="fa-solid fa-clock text-[9px]"></i> <?= htmlspecialchars(__t('admin.external_apis.updated_label', 'Pembaruan:')) ?> <span id="last-update-<?= $api['id'] ?>"><?= date('H:i:s', strtotime($api['updated_at'] ?? 'now')) ?></span>
                    </span>
                    <span class="save-status-msg text-emerald-400/90 font-medium flex items-center gap-1 text-[11px]">
                        <i class="fa-solid fa-check text-[10px]"></i> <?= htmlspecialchars(__t('admin.external_apis.ready_db', 'Siap / Terhubung DB')) ?>
                    </span>
                </div>

                <!-- Main Form Inputs with Instant Auto-Save (onchange & oninput debounce) -->
                <div class="space-y-3.5 mt-2">
                    <!-- Endpoint URL -->
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="text-xs font-semibold text-slate-300 flex items-center gap-1.5">
                                <?= htmlspecialchars(__t('admin.external_apis.endpoint_label', 'Endpoint URL API Luar')) ?> <span class="text-rose-400">*</span>
                            </label>
                            <div class="flex items-center gap-2">
                                <span class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-slate-800 text-slate-300 font-bold border border-white/10">
                                    <?= htmlspecialchars($api['http_method'] ?? 'POST') ?>
                                </span>
                                <button type="button" onclick="copyToClipboard('<?= htmlspecialchars(addslashes($api['endpoint_url'])) ?>')" 
                                        class="text-[11px] text-slate-400 hover:text-white transition" title="<?= htmlspecialchars(__t('admin.external_apis.copy_url', 'Salin URL'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-regular fa-copy"></i>
                                </button>
                            </div>
                        </div>
                        <div class="flex rounded-xl border border-white/10 bg-slate-950 focus-within:border-blue-500 transition overflow-hidden">
                            <select class="bg-slate-900 border-r border-white/10 px-2.5 py-2 text-xs font-bold text-blue-400 focus:outline-none"
                                    data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="http_method">
                                <option value="POST" <?= ($api['http_method'] ?? 'POST') === 'POST' ? 'selected' : '' ?>>POST</option>
                                <option value="GET" <?= ($api['http_method'] ?? '') === 'GET' ? 'selected' : '' ?>>GET</option>
                                <option value="PUT" <?= ($api['http_method'] ?? '') === 'PUT' ? 'selected' : '' ?>>PUT</option>
                                <option value="DELETE" <?= ($api['http_method'] ?? '') === 'DELETE' ? 'selected' : '' ?>>DELETE</option>
                            </select>
                            <input type="url" required value="<?= htmlspecialchars($api['endpoint_url']) ?>" 
                                   placeholder="https://api.provider.com/v1/endpoint"
                                   data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="endpoint_url"
                                   class="w-full bg-transparent px-3 py-2 text-xs text-white placeholder-slate-600 focus:outline-none font-mono">
                        </div>
                    </div>

                    <!-- API Key / Token & Provider -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.provider_label', 'Nama Provider / Layanan')) ?></label>
                            <input type="text" value="<?= htmlspecialchars($api['provider']) ?>" 
                                   data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="provider"
                                   placeholder="<?= htmlspecialchars(__t('admin.external_apis.provider_placeholder', 'Contoh: Fonnte, Midtrans, SendGrid'), ENT_QUOTES, 'UTF-8') ?>"
                                   class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                        </div>

                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('admin.external_apis.api_key_label', 'API Key / Token Rahasia')) ?></label>
                                <button type="button" onclick="toggleSecretVisibility('api-key-<?= $api['id'] ?>', this)" 
                                        class="text-[10px] text-slate-400 hover:text-white transition">
                                    <i class="fa-regular fa-eye"></i> <?= htmlspecialchars(__t('admin.external_apis.show', 'Tampil')) ?>
                                </button>
                            </div>
                            <div class="relative">
                                <input type="password" id="api-key-<?= $api['id'] ?>" value="<?= htmlspecialchars($api['api_key'] ?? '') ?>" 
                                       data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="api_key"
                                       placeholder="<?= htmlspecialchars(__t('admin.external_apis.api_key_placeholder', 'Token / Bearer / Server Key...'), ENT_QUOTES, 'UTF-8') ?>"
                                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:border-blue-500 focus:outline-none">
                            </div>
                        </div>
                    </div>

                    <!-- Autentikasi & Environment -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.auth_type_label', 'Tipe Autentikasi')) ?></label>
                            <select data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="auth_type"
                                    class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                                <option value="bearer" <?= ($api['auth_type'] ?? '') === 'bearer' ? 'selected' : '' ?>>Bearer Token</option>
                                <option value="header" <?= ($api['auth_type'] ?? '') === 'header' ? 'selected' : '' ?>>Custom Header (Auth)</option>
                                <option value="basic" <?= ($api['auth_type'] ?? '') === 'basic' ? 'selected' : '' ?>>Basic Auth</option>
                                <option value="query" <?= ($api['auth_type'] ?? '') === 'query' ? 'selected' : '' ?>>URL Query Param (?key=)</option>
                                <option value="none" <?= ($api['auth_type'] ?? '') === 'none' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.external_apis.no_auth_public', 'Tanpa Auth / Publik')) ?></option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.environment_label', 'Lingkungan (Env)')) ?></label>
                            <select data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="environment"
                                    class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none font-semibold">
                                <option value="production" <?= ($api['environment'] ?? '') === 'production' ? 'selected' : '' ?>>â— <?= htmlspecialchars(__t('admin.external_apis.production_live', 'Production (Live)')) ?></option>
                                <option value="sandbox" <?= ($api['environment'] ?? '') === 'sandbox' ? 'selected' : '' ?>>▲ <?= htmlspecialchars(__t('admin.external_apis.sandbox_testing', 'Sandbox / Testing')) ?></option>
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.timeout_label', 'Timeout (Detik)')) ?></label>
                            <input type="number" min="3" max="60" value="<?= (int)($api['timeout_seconds'] ?? 10) ?>" 
                                   data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="timeout_seconds"
                                   class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none text-center font-mono">
                        </div>
                    </div>

                    <!-- Client Secret & Auth Header Name (Jika relevan) -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <div>
                            <label class="block text-[11px] font-medium text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.external_apis.auth_header_label', 'Nama Header Autentikasi')) ?></label>
                            <input type="text" value="<?= htmlspecialchars($api['auth_header_name'] ?? 'Authorization') ?>" 
                                   data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="auth_header_name"
                                   placeholder="Authorization / x-api-key / apikey"
                                   class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white font-mono focus:border-blue-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.external_apis.client_secret_label', 'Client Secret / Merchant ID (Opsional)')) ?></label>
                            <input type="password" value="<?= htmlspecialchars($api['api_secret'] ?? '') ?>" 
                                   data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="api_secret"
                                   placeholder="<?= htmlspecialchars(__t('admin.external_apis.client_secret_placeholder', 'Diperlukan untuk Midtrans / Xendit dll'), ENT_QUOTES, 'UTF-8') ?>"
                                   class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white font-mono focus:border-blue-500 focus:outline-none">
                        </div>
                    </div>

                    <!-- Keterangan / Deskripsi -->
                    <div>
                        <label class="block text-[11px] font-medium text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.external_apis.description_label', 'Deskripsi & Catatan Penggunaan')) ?></label>
                        <input type="text" value="<?= htmlspecialchars($api['description'] ?? '') ?>" 
                               data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="description"
                               placeholder="<?= htmlspecialchars(__t('admin.external_apis.description_placeholder', 'Contoh: Notifikasi tagihan SPP bulanan ke orang tua'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 focus:border-blue-500 focus:outline-none">
                    </div>

                    <!-- Collapsible Advanced: Payload & Headers -->
                    <div class="pt-1">
                        <button type="button" onclick="toggleAdvanced(<?= $api['id'] ?>)" 
                                class="text-[11px] text-blue-400 hover:text-blue-300 font-semibold flex items-center gap-1.5 cursor-pointer">
                            <i class="fa-solid fa-sliders text-xs"></i> 
                            <span id="adv-btn-text-<?= $api['id'] ?>"><?= htmlspecialchars(__t('admin.external_apis.show_advanced', 'Tampilkan Header Kustom & Format JSON')) ?></span>
                            <i class="fa-solid fa-chevron-down text-[10px] transition-transform" id="adv-arrow-<?= $api['id'] ?>"></i>
                        </button>

                        <div id="adv-panel-<?= $api['id'] ?>" class="hidden mt-3 space-y-3 pt-3 border-t border-white/5">
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.custom_headers_label', 'Header Kustom Tambahan (JSON)')) ?></label>
                                <textarea rows="2" data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="custom_headers"
                                          placeholder='{"Accept": "application/json", "x-signature": "xxx"}'
                                          class="w-full rounded-xl border border-white/10 bg-slate-950 p-2.5 text-[11px] text-emerald-400 font-mono focus:border-blue-500 focus:outline-none"><?= htmlspecialchars($api['custom_headers'] ?? '') ?></textarea>
                            </div>

                            <div>
                                <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.payload_label', 'Format Template Payload (JSON Body)')) ?></label>
                                <textarea rows="3" data-api-autosave="true" data-id="<?= $api['id'] ?>" data-field="payload_template"
                                          placeholder='{"target": "{phone}", "message": "{message}"}'
                                          class="w-full rounded-xl border border-white/10 bg-slate-950 p-2.5 text-[11px] text-cyan-300 font-mono focus:border-blue-500 focus:outline-none"><?= htmlspecialchars($api['payload_template'] ?? '') ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card Action Footer & Live Ping Status -->
            <div class="mt-6 pt-4 border-t border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="flex items-center gap-2 flex-wrap">
                    <button type="button" onclick="testConnection(<?= $api['id'] ?>)" id="btn-test-<?= $api['id'] ?>"
                            class="rounded-xl border border-blue-500/30 bg-blue-600/10 hover:bg-blue-600/20 text-blue-300 px-3.5 py-1.5 text-xs font-semibold transition flex items-center gap-1.5 cursor-pointer">
                        <i class="fa-solid fa-satellite-dish"></i> <?= htmlspecialchars(__t('admin.external_apis.test_ping', 'Uji Koneksi (Ping)')) ?>
                    </button>

                    <button type="button" onclick="showCurlSnippet(<?= htmlspecialchars(json_encode($api)) ?>)" 
                            class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 text-slate-300 px-3 py-1.5 text-xs font-medium transition flex items-center gap-1.5 cursor-pointer" title="<?= htmlspecialchars(__t('admin.external_apis.view_curl', 'Lihat Contoh CURL'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-terminal text-slate-400"></i> CURL
                    </button>

                    <?php if (!$is_core): ?>
                        <button type="button" onclick="deleteApi(<?= $api['id'] ?>, '<?= htmlspecialchars(addslashes($api['name'])) ?>')" 
                                class="rounded-xl border border-rose-500/20 bg-rose-500/10 hover:bg-rose-500/20 text-rose-300 px-2.5 py-1.5 text-xs font-semibold transition flex items-center gap-1 cursor-pointer" title="<?= htmlspecialchars(__t('admin.external_apis.delete_api_title', 'Hapus Integrasi API'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-regular fa-trash-can"></i>
                        </button>
                    <?php endif; ?>
                </div>

                <!-- Last Test Result Badge -->
                <div id="test-result-badge-<?= $api['id'] ?>" class="text-right">
                    <?php if (!empty($api['last_tested_at'])): 
                        $code = (int)($api['last_status_code'] ?? 0);
                        $badgeClass = ($code >= 200 && $code < 400) 
                            ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20' 
                            : ($code > 0 ? 'bg-amber-500/10 text-amber-400 border-amber-500/20' : 'bg-rose-500/10 text-rose-400 border-rose-500/20');
                    ?>
                        <span class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[11px] font-mono font-medium <?= $badgeClass ?>"
                              title="<?= htmlspecialchars($api['last_response'] ?? '') ?>">
                            <span class="h-1.5 w-1.5 rounded-full <?= ($code >= 200 && $code < 400) ? 'bg-emerald-400' : 'bg-amber-400' ?>"></span>
                            HTTP <?= $code ?: 'Err' ?>
                            <span class="text-[10px] opacity-75">(<?= date('d/m H:i', strtotime($api['last_tested_at'])) ?>)</span>
                        </span>
                    <?php else: ?>
                        <span class="text-[11px] text-slate-400 italic"><?= htmlspecialchars(__t('admin.external_apis.not_tested', 'Belum diuji')) ?></span>
                    <?php endif; ?>
                </div>
            </div>

        </div>
        <?php endforeach; ?>
    </div>

    <!-- Empty State jika tidak ada kartu cocok -->
    <div id="emptySearchState" class="hidden rounded-3xl border border-white/10 bg-slate-900/40 p-12 text-center">
        <i class="fa-solid fa-magnifying-glass text-3xl text-slate-600 mb-3"></i>
        <h4 class="text-base font-bold text-white"><?= htmlspecialchars(__t('admin.external_apis.empty_title', 'Tidak ada API Luar yang cocok')) ?></h4>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('admin.external_apis.empty_sub', 'Coba sesuaikan kata kunci pencarian atau kategori yang Anda pilih.')) ?></p>
    </div>

    <!-- Informasi / Petunjuk Keamanan API -->
    <div class="rounded-3xl border border-white/10 bg-gradient-to-r from-slate-900/90 via-slate-900/60 to-blue-950/40 p-6 backdrop-blur shadow-xl">
        <div class="flex items-start gap-4">
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-500/10 text-blue-400 border border-blue-500/20 text-lg">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
            <div class="space-y-2">
                <h4 class="text-sm font-bold text-white tracking-tight"><?= htmlspecialchars(__t('admin.external_apis.info_title', 'Mekanisme Auto-Save & Keamanan API Eksternal')) ?></h4>
                <p class="text-xs text-slate-300 leading-relaxed">
                    <?= htmlspecialchars(__t('admin.external_apis.info_desc', 'Setiap perubahan pada formulir (URL, API Key, Provider, Tipe Autentikasi, maupun status on/off) akan')) ?> <strong><?= htmlspecialchars(__t('admin.external_apis.info_desc_strong', 'langsung tersimpan otomatis ke database')) ?></strong> <?= htmlspecialchars(__t('admin.external_apis.info_desc2', 'saat Anda selesai mengetik atau mengubah pilihan tanpa harus memuat ulang halaman.')) ?>
                </p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 text-[11px] text-slate-400">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-check text-emerald-400"></i> <?= htmlspecialchars(__t('admin.external_apis.info_sync', 'Sinkronisasi otomatis ke WhatsApp Gateway')) ?>
                    </div>
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-check text-cyan-400"></i> <?= htmlspecialchars(__t('admin.external_apis.info_test', 'Tes koneksi langsung via cURL Server')) ?>
                    </div>
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-check text-indigo-400"></i> <?= htmlspecialchars(__t('admin.external_apis.info_audit', 'Terintegrasi Audit Log Aktivitas')) ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL: TAMBAH API LUAR BARU -->
<!-- ============================================================== -->
<div id="addApiModal" class="fixed inset-0 z-50 hidden bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-2xl rounded-3xl border border-white/15 bg-slate-900 p-6 sm:p-8 shadow-2xl my-8">
        <div class="flex items-center justify-between pb-4 border-b border-white/10">
            <div class="flex items-center gap-3">
                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-600/20 text-blue-400 border border-blue-500/30">
                    <i class="fa-solid fa-plus text-base"></i>
                </div>
                <div>
                    <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('admin.external_apis.add_modal_title', 'Tambah Integrasi API Luar Baru')) ?></h3>
                    <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.external_apis.add_modal_sub', 'Pilih template siap pakai atau daftarkan custom REST API')) ?></p>
                </div>
            </div>
            <button type="button" onclick="closeAddModal()" class="rounded-xl p-2 text-slate-400 hover:text-white hover:bg-white/10 transition cursor-pointer">
                <i class="fa-solid fa-xmark text-lg"></i>
            </button>
        </div>

        <!-- Preset Template Quick Selector -->
        <div class="mt-4 p-3 rounded-2xl bg-blue-500/10 border border-blue-500/20">
            <label class="block text-xs font-semibold text-blue-300 mb-1.5 flex items-center gap-1.5">
                <i class="fa-solid fa-wand-magic-sparkles"></i> <?= htmlspecialchars(__t('admin.external_apis.quick_template', 'Gunakan Template Cepat (Auto-Fill):')) ?>
            </label>
            <select id="presetSelector" onchange="applyPreset(this.value)" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none font-medium">
                <option value=""><?= htmlspecialchars(__t('admin.external_apis.choose_template', '-- Pilih Template Layanan API Populer --')) ?></option>
                <option value="rfid">📡 ESP32 / RFID Reader <?= htmlspecialchars(__t('admin.external_apis.preset_rfid_gate', 'Gerbang Sekolah')) ?></option>
                <option value="slims">📚 SLiMS <?= htmlspecialchars(__t('admin.external_apis.preset_slims', 'Perpustakaan')) ?> External Database API</option>
                <option value="telegram">Telegram Bot Notification API</option>
                <option value="wablas">Wablas WhatsApp Gateway API</option>
                <option value="ultramsg">UltraMsg WhatsApp Multi-Device</option>
                <option value="xendit">Xendit Payment Gateway API</option>
                <option value="zoom">Zoom Meeting API (<?= htmlspecialchars(__t('admin.external_apis.preset_zoom', 'Kelas Live')) ?>)</option>
                <option value="brevo">Brevo (Sendinblue) Email SMTP API</option>
                <option value="resend">Resend Transactional Mail API</option>
                <option value="openmeteo">Open-Meteo <?= htmlspecialchars(__t('admin.external_apis.preset_openmeteo', 'Cuaca Realtime')) ?></option>
                <option value="custom">Custom Webhook / REST Endpoint <?= htmlspecialchars(__t('admin.external_apis.preset_custom', 'Lainnya')) ?></option>
            </select>
        </div>

        <form method="POST" class="space-y-4 mt-5">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_api_full">
            <input type="hidden" name="id" value="0">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.api_code_label', 'Kode Unik API (Slug) *')) ?></label>
                    <input type="text" name="api_code" id="modal_api_code" required placeholder="<?= htmlspecialchars(__t('admin.external_apis.api_code_placeholder', 'misal: telegram_bot, custom_api'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.api_name_label', 'Nama Integrasi API *')) ?></label>
                    <input type="text" name="name" id="modal_name" required placeholder="<?= htmlspecialchars(__t('admin.external_apis.api_name_placeholder', 'misal: Bot Telegram Sekolah'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.api_category_label', 'Kategori API *')) ?></label>
                    <select name="category" id="modal_category" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                        <option value="custom"><?= htmlspecialchars(__t('admin.external_apis.cat_opt_custom', 'Kustom / Lainnya')) ?></option>
                        <option value="iot"><?= htmlspecialchars(__t('admin.external_apis.cat_opt_iot', 'IoT & Hardware RFID Gerbang')) ?></option>
                        <option value="whatsapp">WhatsApp Gateway</option>
                        <option value="payment">Payment Gateway</option>
                        <option value="mail"><?= htmlspecialchars(__t('admin.external_apis.cat_opt_mail', 'Email Transaksional')) ?></option>
                        <option value="maps"><?= htmlspecialchars(__t('admin.external_apis.cat_opt_maps', 'Peta & Geocoding')) ?></option>
                        <option value="weather"><?= htmlspecialchars(__t('admin.external_apis.cat_opt_weather', 'Cuaca / Prakiraan')) ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.provider_vendor_label', 'Nama Provider / Vendor *')) ?></label>
                    <input type="text" name="provider" id="modal_provider" required placeholder="<?= htmlspecialchars(__t('admin.external_apis.provider_vendor_placeholder', 'misal: Telegram, SendGrid, Wablas'), ENT_QUOTES, 'UTF-8') ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.http_method_label', 'Metode HTTP *')) ?></label>
                    <select name="http_method" id="modal_http_method" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none font-bold text-blue-400">
                        <option value="POST">POST</option>
                        <option value="GET">GET</option>
                        <option value="PUT">PUT</option>
                        <option value="DELETE">DELETE</option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.endpoint_label', 'Endpoint URL API Luar')) ?> *</label>
                <input type="url" name="endpoint_url" id="modal_endpoint_url" required placeholder="https://api.domain.com/v1/resource" 
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:border-blue-500 focus:outline-none">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.api_key_label', 'API Key / Token Rahasia')) ?></label>
                    <input type="text" name="api_key" id="modal_api_key" placeholder="Bearer token / API Secret" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.auth_type_label', 'Tipe Autentikasi')) ?></label>
                    <select name="auth_type" id="modal_auth_type" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                        <option value="bearer">Bearer Token</option>
                        <option value="header">Custom Header</option>
                        <option value="basic">Basic Auth</option>
                        <option value="query">URL Query (?key=)</option>
                        <option value="none"><?= htmlspecialchars(__t('admin.external_apis.no_auth', 'Tanpa Autentikasi')) ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.payload_optional_label', 'Format Template Payload JSON (Opsional)')) ?></label>
                <textarea name="payload_template" id="modal_payload_template" rows="2" placeholder='{"pesan": "halo", "tujuan": "123"}'
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white font-mono focus:border-blue-500 focus:outline-none"></textarea>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.external_apis.short_description_label', 'Deskripsi Singkat')) ?></label>
                <input type="text" name="description" id="modal_description" placeholder="<?= htmlspecialchars(__t('admin.external_apis.short_description_placeholder', 'Penjelasan fungsi API ini...'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="closeAddModal()" class="rounded-xl px-4 py-2 text-xs font-semibold text-slate-400 hover:text-white transition cursor-pointer">
                    <?= htmlspecialchars(__t('admin.external_apis.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 text-white px-5 py-2 text-xs font-bold transition shadow-lg shadow-blue-600/30 flex items-center gap-2 cursor-pointer">
                    <i class="fa-solid fa-cloud-arrow-up"></i> <?= htmlspecialchars(__t('admin.external_apis.save_to_db', 'Simpan ke Database')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL: HASIL UJI KONEKSI & SNIPPET CURL -->
<!-- ============================================================== -->
<div id="infoModal" class="fixed inset-0 z-50 hidden bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4">
    <div class="relative w-full max-w-xl rounded-3xl border border-white/15 bg-slate-900 p-6 shadow-2xl">
        <div class="flex items-center justify-between pb-3 border-b border-white/10">
            <h3 class="text-sm font-bold text-white flex items-center gap-2" id="infoModalTitle">
                <i class="fa-solid fa-terminal text-blue-400"></i> <?= htmlspecialchars(__t('admin.external_apis.info_api_title', 'Detail Informasi API')) ?>
            </h3>
            <button type="button" onclick="closeInfoModal()" class="text-slate-400 hover:text-white transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="mt-4">
            <pre id="infoModalContent" class="rounded-2xl border border-white/10 bg-slate-950 p-4 text-xs text-slate-200 font-mono overflow-x-auto max-h-80 custom-scrollbar whitespace-pre-wrap"></pre>
        </div>
        <div class="mt-4 flex justify-end">
            <button type="button" onclick="copyModalContent()" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 text-white px-4 py-1.5 text-xs font-semibold transition flex items-center gap-1.5 cursor-pointer">
                <i class="fa-regular fa-copy"></i> <?= htmlspecialchars(__t('admin.external_apis.copy_content', 'Salin Konten')) ?>
            </button>
        </div>
    </div>
</div>

<!-- CSRF Token Meta untuk Javascript Fetch -->
<input type="hidden" id="csrf_master_token" value="<?= htmlspecialchars(generateCsrfToken(false), ENT_QUOTES, 'UTF-8') ?>">

<!-- ============================================================== -->
<!-- SCRIPT: REALTIME AUTO-SAVE & INTERAKTIVITAS API -->
<!-- ============================================================== -->
<script>
const CSRF_TOKEN = document.getElementById('csrf_master_token').value;
const debounceTimers = {};

// 1. Tangani Auto-Save saat input berubah (Debounce 600ms untuk ketikan, instant untuk dropdown/toggle)
document.addEventListener('DOMContentLoaded', () => {
    const autosaveElements = document.querySelectorAll('[data-api-autosave="true"]');
    
    autosaveElements.forEach(el => {
        const isTextInput = (el.tagName === 'INPUT' && (el.type === 'text' || el.type === 'password' || el.type === 'url' || el.type === 'number')) || el.tagName === 'TEXTAREA';
        
        if (isTextInput) {
            el.addEventListener('input', () => {
                const apiId = el.getAttribute('data-id');
                const field = el.getAttribute('data-field');
                const value = el.value;
                const timerKey = `${apiId}_${field}`;

                showSavingIndicator(apiId);

                clearTimeout(debounceTimers[timerKey]);
                debounceTimers[timerKey] = setTimeout(() => {
                    executeAutoSave(apiId, field, value);
                }, 600);
            });
        } else {
            // Select atau checkbox
            el.addEventListener('change', () => {
                const apiId = el.getAttribute('data-id');
                const field = el.getAttribute('data-field');
                const value = el.value;
                showSavingIndicator(apiId);
                executeAutoSave(apiId, field, value);
            });
        }
    });
});

// Eksekusi POST AJAX Auto-Save
function executeAutoSave(id, field, value) {
    const formData = new FormData();
    formData.append('ajax', '1');
    formData.append('action', 'auto_save');
    formData.append('id', id);
    formData.append('field', field);
    formData.append('value', value);
    formData.append('csrf_token', CSRF_TOKEN);

    fetch('external_apis.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showSavedIndicator(id, data.timestamp);
        } else {
            showErrorIndicator(id, data.message);
        }
    })
    .catch(err => {
        showErrorIndicator(id, <?= json_encode(__t('admin.external_apis.js_network_lost', 'Koneksi jaringan terputus')) ?>);
    });
}

// Tampilkan Status "Menyimpan..."
function showSavingIndicator(id) {
    const el = document.getElementById(`save-indicator-${id}`);
    if (!el) return;
    const msgEl = el.querySelector('.save-status-msg');
    if (msgEl) {
        msgEl.className = 'save-status-msg text-blue-400 font-medium flex items-center gap-1.5 text-[11px] animate-pulse';
        msgEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-[10px]"></i> ' + <?= json_encode(__t('admin.external_apis.js_saving', 'Menyimpan ke DB...')) ?>;
    }
}

// Tampilkan Status "Tersimpan Otomatis"
function showSavedIndicator(id, timestamp) {
    const el = document.getElementById(`save-indicator-${id}`);
    if (!el) return;
    const msgEl = el.querySelector('.save-status-msg');
    const timeEl = document.getElementById(`last-update-${id}`);
    if (timeEl && timestamp) {
        timeEl.innerText = timestamp;
    }
    if (msgEl) {
        msgEl.className = 'save-status-msg text-emerald-400 font-semibold flex items-center gap-1 text-[11px]';
        msgEl.innerHTML = '<i class="fa-solid fa-circle-check text-[10px]"></i> ' + <?= json_encode(__t('admin.external_apis.js_saved', 'Tersimpan di database')) ?>;
    }
}

// Tampilkan Status Error
function showErrorIndicator(id, msg) {
    const el = document.getElementById(`save-indicator-${id}`);
    if (!el) return;
    const msgEl = el.querySelector('.save-status-msg');
    if (msgEl) {
        msgEl.className = 'save-status-msg text-rose-400 font-medium flex items-center gap-1 text-[11px]';
        msgEl.innerHTML = `<i class="fa-solid fa-triangle-exclamation text-[10px]"></i> ${msg}`;
    }
}

// 2. Toggle Status Aktif / Nonaktif
function toggleApiStatus(id, checkboxEl) {
    const isActive = checkboxEl.checked ? 1 : 0;
    const labelEl = document.getElementById(`status-label-${id}`);
    
    showSavingIndicator(id);

    const formData = new FormData();
    formData.append('ajax', '1');
    formData.append('action', 'toggle_active');
    formData.append('id', id);
    formData.append('is_active', isActive);
    formData.append('csrf_token', CSRF_TOKEN);

    fetch('external_apis.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showSavedIndicator(id, data.timestamp);
            if (labelEl) {
                labelEl.innerText = isActive ? <?= json_encode(__t('admin.external_apis.active', 'Aktif')) ?> : <?= json_encode(__t('admin.external_apis.inactive', 'Nonaktif')) ?>;
                labelEl.className = `text-[10px] font-semibold status-label ${isActive ? 'text-emerald-400' : 'text-slate-500'}`;
            }
        } else {
            checkboxEl.checked = !isActive;
            showErrorIndicator(id, data.message);
        }
    })
    .catch(() => {
        checkboxEl.checked = !isActive;
        showErrorIndicator(id, <?= json_encode(__t('admin.external_apis.js_server_failed', 'Gagal terhubung server')) ?>);
    });
}

// 3. Uji Koneksi API / Live Ping
function testConnection(id) {
    const btn = document.getElementById(`btn-test-${id}`);
    const badgeContainer = document.getElementById(`test-result-badge-${id}`);
    const originalText = btn.innerHTML;

    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i> ' + <?= json_encode(__t('admin.external_apis.js_testing', 'Menguji...')) ?>;

    const formData = new FormData();
    formData.append('ajax', '1');
    formData.append('action', 'test_connection');
    formData.append('id', id);
    formData.append('csrf_token', CSRF_TOKEN);

    fetch('external_apis.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalText;

        if (data.success && data.result) {
            const r = data.result;
            const isOk = (r.status_code >= 200 && r.status_code < 400);
            const badgeClass = isOk 
                ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' 
                : (r.status_code > 0 ? 'bg-amber-500/15 text-amber-300 border-amber-500/30' : 'bg-rose-500/15 text-rose-300 border-rose-500/30');

            badgeContainer.innerHTML = `
                <button type="button" onclick="showResponseDetails('${r.status_code}', '${r.latency_ms}', '${escapeHtml(r.response_snippet)}')" 
                        class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[11px] font-mono font-bold transition hover:scale-105 cursor-pointer ${badgeClass}">
                    <span class="h-2 w-2 rounded-full ${isOk ? 'bg-emerald-400' : 'bg-amber-400'}"></span>
                    HTTP ${r.status_code || 'Err'} (${r.latency_ms}ms)
                </button>
            `;
            showSavedIndicator(id);
        } else {
            badgeContainer.innerHTML = `<span class="text-rose-400 text-xs font-semibold">${<?= json_encode(__t('admin.external_apis.js_test_failed', 'Gagal Uji')) ?>}</span>`;
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        badgeContainer.innerHTML = `<span class="text-rose-400 text-xs font-semibold">${<?= json_encode(__t('admin.external_apis.js_network_error', 'Kesalahan Jaringan')) ?>}</span>`;
    });
}

// 4. Batch Test All APIs
function testAllApis() {
    const cards = document.querySelectorAll('.api-card');
    const btnAll = document.getElementById('btnTestAll');
    if (!cards.length) return;

    btnAll.disabled = true;
    btnAll.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-cyan-400"></i> ' + <?= json_encode(__t('admin.external_apis.js_testing_all', 'Menguji Semua...')) ?>;

    let index = 0;
    function runNext() {
        if (index >= cards.length) {
            btnAll.disabled = false;
            btnAll.innerHTML = '<i class="fa-solid fa-satellite-dish text-cyan-400"></i> ' + <?= json_encode(__t('admin.external_apis.js_test_all_done', 'Uji Semua Selesai')) ?>;
            setTimeout(() => {
                btnAll.innerHTML = '<i class="fa-solid fa-satellite-dish text-cyan-400"></i> ' + <?= json_encode(__t('admin.external_apis.test_all', 'Uji Semua Koneksi')) ?>;
            }, 3000);
            return;
        }
        const cardIdStr = cards[index].id;
        const apiId = cardIdStr.replace('card-api-', '');
        testConnection(apiId);
        index++;
        setTimeout(runNext, 400); // interval antar pengujian agar tidak throttling
    }
    runNext();
}

// 5. Hapus API Eksternal
function deleteApi(id, name) {
    if (!confirm(<?= json_encode(__tf('admin.external_apis.js_confirm_delete', ['name' => '__NAME__'], 'Apakah Anda yakin ingin menghapus integrasi API "__NAME__" dari sistem?')) ?>.replace('__NAME__', name))) {
        return;
    }

    const formData = new FormData();
    formData.append('ajax', '1');
    formData.append('action', 'delete_api');
    formData.append('id', id);
    formData.append('csrf_token', CSRF_TOKEN);

    fetch('external_apis.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            const card = document.getElementById(`card-api-${id}`);
            if (card) {
                card.classList.add('opacity-0', 'scale-95');
                setTimeout(() => card.remove(), 250);
            }
        } else {
            alert(data.message);
        }
    })
    .catch(() => alert(<?= json_encode(__t('admin.external_apis.js_contact_failed', 'Gagal menghubungi server.')) ?>));
}

// 6. Tampilkan / Sembunyikan Advanced Panel
function toggleAdvanced(id) {
    const panel = document.getElementById(`adv-panel-${id}`);
    const arrow = document.getElementById(`adv-arrow-${id}`);
    const text  = document.getElementById(`adv-btn-text-${id}`);
    if (panel.classList.contains('hidden')) {
        panel.classList.remove('hidden');
        arrow.classList.add('rotate-180');
        text.innerText = <?= json_encode(__t('admin.external_apis.hide_advanced', 'Sembunyikan Header Kustom & Payload')) ?>;
    } else {
        panel.classList.add('hidden');
        arrow.classList.remove('rotate-180');
        text.innerText = <?= json_encode(__t('admin.external_apis.show_advanced', 'Tampilkan Header Kustom & Format JSON')) ?>;
    }
}

// 7. Tampilkan Password / Masked Key
function toggleSecretVisibility(inputId, btn) {
    const input = document.getElementById(inputId);
    if (!input) return;
    if (input.type === 'password') {
        input.type = 'text';
        btn.innerHTML = '<i class="fa-regular fa-eye-slash"></i> ' + <?= json_encode(__t('admin.external_apis.js_hide', 'Sembunyi')) ?>;
    } else {
        input.type = 'password';
        btn.innerHTML = '<i class="fa-regular fa-eye"></i> ' + <?= json_encode(__t('admin.external_apis.show', 'Tampil')) ?>;
    }
}

// 8. Salin ke Clipboard
function copyToClipboard(text) {
    navigator.clipboard.writeText(text).then(() => {
        alert(<?= json_encode(__t('admin.external_apis.js_copied', 'Teks berhasil disalin ke clipboard!')) ?>);
    }).catch(() => {
        prompt(<?= json_encode(__t('admin.external_apis.js_copy_manual', 'Salin teks secara manual:')) ?>, text);
    });
}

// 9. Template Presets Cepat
const PRESETS = {
    telegram: {
        code: 'telegram_bot',
        name: 'Telegram Bot Notification API',
        category: 'custom',
        provider: 'Telegram Bot API',
        method: 'POST',
        url: 'https://api.telegram.org/bot{YOUR_BOT_TOKEN}/sendMessage',
        key: '',
        auth_type: 'none',
        payload: '{\n  "chat_id": "-100123456789",\n  "text": "Notifikasi Sekolah: Ujian KBM Gasal dimulai.",\n  "parse_mode": "HTML"\n}',
        desc: 'Kirim notifikasi otomatis ke Channel / Grup Telegram Guru atau Pengurus Sekolah.'
    },
    wablas: {
        code: 'wablas_gateway',
        name: 'Wablas WhatsApp Gateway API',
        category: 'whatsapp',
        provider: 'Wablas',
        method: 'POST',
        url: 'https://kudus.wablas.com/api/send-message',
        key: 'YOUR_WABLAS_API_TOKEN',
        auth_type: 'header',
        payload: '{\n  "phone": "{phone}",\n  "message": "{message}"\n}',
        desc: 'Gateway pengiriman WhatsApp broadcast dan notifikasi presensi siswa.'
    },
    ultramsg: {
        code: 'ultramsg_wa',
        name: 'UltraMsg WhatsApp Multi-Device',
        category: 'whatsapp',
        provider: 'UltraMsg',
        method: 'POST',
        url: 'https://api.ultramsg.com/instance12345/messages/chat',
        key: 'YOUR_ULTRAMSG_TOKEN',
        auth_type: 'header',
        payload: '{\n  "to": "{phone}",\n  "body": "{message}"\n}',
        desc: 'WhatsApp Gateway berbasis UltraMsg Instance Cloud.'
    },
    xendit: {
        code: 'xendit_payment',
        name: 'Xendit Invoice & Virtual Account',
        category: 'payment',
        provider: 'Xendit',
        method: 'POST',
        url: 'https://api.xendit.co/v2/invoices',
        key: 'xnd_development_SecretKeyExample',
        auth_type: 'basic',
        payload: '{\n  "external_id": "SPP-2026-001",\n  "amount": 350000,\n  "payer_email": "ortu@example.com"\n}',
        desc: 'Pembuatan invoice tagihan SPP online via Virtual Account BCA, Mandiri, QRIS.'
    },
    zoom: {
        code: 'zoom_gateway',
        name: 'Zoom Meeting API (Server-to-Server OAuth)',
        category: 'custom',
        provider: 'Zoom',
        method: 'POST',
        url: 'https://zoom.us/oauth/token',
        key: 'Client ID dari Zoom Marketplace',
        auth_type: 'basic',
        payload: '{\n  "account_id": "isi Account ID di Custom Headers: {\\"account_id\\":\\"...\\"}"\n}',
        desc: 'Pembuatan meeting Zoom otomatis untuk Kelas Live (API Key = Client ID, API Secret = Client Secret, Account ID di Custom Headers JSON).'
    },
    brevo: {
        code: 'brevo_email',
        name: 'Brevo (Sendinblue) Transactional Mail',
        category: 'mail',
        provider: 'Brevo',
        method: 'POST',
        url: 'https://api.brevo.com/v3/smtp/email',
        key: 'xkeysib-xxxxxxxxxxxxxxxxxxxx',
        auth_type: 'header',
        payload: '{\n  "sender": {"name": "SMA Bina Bangsa", "email": "info@binabangsa.sch.id"},\n  "to": [{"email": "siswa@example.com"}],\n  "subject": "Bukti Pembayaran SPP",\n  "htmlContent": "<p>Terima kasih telah membayar SPP.</p>"\n}',
        desc: 'Pengiriman email resmi kuitansi pembayaran dan verifikasi pendaftaran PPDB.'
    },
    resend: {
        code: 'resend_mail',
        name: 'Resend Transactional Mail API',
        category: 'mail',
        provider: 'Resend',
        method: 'POST',
        url: 'https://api.resend.com/emails',
        key: 're_123456789_abcdef',
        auth_type: 'bearer',
        payload: '{\n  "from": "noreply@binabangsa.sch.id",\n  "to": ["ortu@example.com"],\n  "subject": "Laporan E-Rapor Semester",\n  "text": "E-Rapor digital telah terbit."\n}',
        desc: 'Layanan email pengiriman rapor digital dan peringatan kehadiran siswa.'
    },
    openmeteo: {
        code: 'open_meteo',
        name: 'Open-Meteo Cuaca Sekolah',
        category: 'weather',
        provider: 'Open-Meteo Public API',
        method: 'GET',
        url: 'https://api.open-meteo.com/v1/forecast?latitude=-6.2088&longitude=106.8456&current_weather=true',
        key: '',
        auth_type: 'none',
        payload: '{}',
        desc: 'Pemantauan suhu, cuaca, dan curah hujan real-time di koordinat sekolah.'
    },
    rfid: {
        code: 'rfid_gateway',
        name: 'REST API Gerbang Presensi RFID / IoT',
        category: 'iot',
        provider: 'ESP32 / Arduino RFID Gate',
        method: 'POST',
        url: 'api/rfid_attendance.php',
        key: 'rfid_school_gate_token_2026',
        auth_type: 'header',
        payload: '{\n  "card_uid": "04A1B2C3D4",\n  "device_id": "GATE-01-MAIN"\n}',
        desc: 'Kunci otentikasi API perangkat keras gerbang sekolah (ESP32/RFID/Barcode Scanner) untuk presensi tap kartu otomatis.'
    },
    slims: {
        code: 'slims_library',
        name: 'Katalog SLiMS Senayan Library API',
        category: 'custom',
        provider: 'SLiMS Perpustakaan',
        method: 'GET',
        url: 'http://localhost/slims/api/item',
        key: '',
        auth_type: 'none',
        payload: '{}',
        desc: 'Integrasi penelusuran katalog koleksi buku perpustakaan SLiMS otomatis oleh Sentinel AI.'
    }
};

function applyPreset(key) {
    if (!key || !PRESETS[key]) return;
    const p = PRESETS[key];
    document.getElementById('modal_api_code').value = p.code;
    document.getElementById('modal_name').value = p.name;
    document.getElementById('modal_category').value = p.category;
    document.getElementById('modal_provider').value = p.provider;
    document.getElementById('modal_http_method').value = p.method;
    document.getElementById('modal_endpoint_url').value = p.url;
    document.getElementById('modal_api_key').value = p.key;
    document.getElementById('modal_auth_type').value = p.auth_type;
    document.getElementById('modal_payload_template').value = p.payload;
    document.getElementById('modal_description').value = p.desc;
}

// 10. Filter & Pencarian
let currentCategory = 'semua';
function setCategoryFilter(category, btn) {
    currentCategory = category;
    document.querySelectorAll('.category-btn').forEach(b => {
        b.className = 'category-btn px-3 py-1.5 rounded-xl font-semibold transition border border-white/5 bg-slate-800/50 text-slate-400 hover:text-white';
    });
    btn.className = 'category-btn active px-3 py-1.5 rounded-xl font-semibold transition border border-blue-500/30 bg-blue-600/20 text-blue-300';
    filterCards();
}

function filterCards() {
    const searchVal = document.getElementById('searchInput').value.toLowerCase().trim();
    const cards = document.querySelectorAll('.api-card');
    let visibleCount = 0;

    cards.forEach(card => {
        const cat = card.getAttribute('data-category');
        const nameData = card.getAttribute('data-name');

        const matchesCat = (currentCategory === 'semua' || cat === currentCategory);
        const matchesSearch = (searchVal === '' || nameData.includes(searchVal));

        if (matchesCat && matchesSearch) {
            card.classList.remove('hidden');
            visibleCount++;
        } else {
            card.classList.add('hidden');
        }
    });

    const emptyEl = document.getElementById('emptySearchState');
    if (visibleCount === 0) {
        emptyEl.classList.remove('hidden');
    } else {
        emptyEl.classList.add('hidden');
    }
}

// 11. Modal Detail CURL & Response
function showCurlSnippet(api) {
    const modal = document.getElementById('infoModal');
    const title = document.getElementById('infoModalTitle');
    const content = document.getElementById('infoModalContent');

    title.innerHTML = '<i class="fa-solid fa-terminal text-blue-400"></i> ' + <?= json_encode(__t('admin.external_apis.js_curl_example', 'Contoh Format CURL:')) ?> + ' ' + escapeHtml(api.name);

    let curl = `curl -X ${api.http_method || 'POST'} "${api.endpoint_url}" \\\n`;
    if (api.auth_type === 'bearer' && api.api_key) {
        curl += `  -H "Authorization: Bearer ${api.api_key}" \\\n`;
    } else if (api.auth_type === 'header' && api.api_key) {
        const hName = api.auth_header_name || 'Authorization';
        curl += `  -H "${hName}: ${api.api_key}" \\\n`;
    } else if (api.auth_type === 'basic' && api.api_key) {
        curl += `  -u "${api.api_key}:${api.api_secret || ''}" \\\n`;
    }

    curl += `  -H "Content-Type: application/json"`;
    if (api.http_method === 'POST' || api.http_method === 'PUT') {
        const payload = (api.payload_template && api.payload_template.trim() !== '') ? api.payload_template : '{"test": true}';
        curl += ` \\\n  -d '${payload.replace(/'/g, "\\'")}'`;
    }

    content.innerText = curl;
    modal.classList.remove('hidden');
}

function showResponseDetails(code, latency, snippet) {
    const modal = document.getElementById('infoModal');
    const title = document.getElementById('infoModalTitle');
    const content = document.getElementById('infoModalContent');

    title.innerHTML = '<i class="fa-solid fa-server text-cyan-400"></i> ' + <?= json_encode(__t('admin.external_apis.js_last_test', 'Hasil Uji Terakhir: HTTP')) ?> + ' ' + code + ' (' + latency + 'ms)';
    content.innerText = snippet || <?= json_encode(__t('admin.external_apis.js_no_response', 'Tidak ada konten respon.')) ?>;
    modal.classList.remove('hidden');
}

function closeInfoModal() {
    document.getElementById('infoModal').classList.add('hidden');
}

function copyModalContent() {
    const text = document.getElementById('infoModalContent').innerText;
    copyToClipboard(text);
}

// 12. Modal Tambah API
function openAddModal() {
    document.getElementById('addApiModal').classList.remove('hidden');
}
function closeAddModal() {
    document.getElementById('addApiModal').classList.add('hidden');
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
