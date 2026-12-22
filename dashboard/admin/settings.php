<?php
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator']);

$message = "";
$message_type = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_settings') {
    if (!validateCsrfToken()) {
        $message = __t('admin.settings.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $fields = [
            'school_name', 'school_address', 'school_phone', 'school_email',
            'school_website', 'headmaster_name', 'headmaster_nip', 'headmaster_title', 'academic_year', 'academic_semester', 'school_logo',
            'school_npsn', 'school_accreditation', 'school_curriculum',
            'report_ministry_name', 'report_dinas_name',
            'report_weight_tugas', 'report_weight_uh', 'report_weight_sts', 'report_weight_sas', 'report_weight_presensi',
            'school_history', 'school_vision', 'school_mission',
            'school_work_hours_weekday', 'school_work_hours_weekend',
            'social_instagram', 'social_youtube', 'social_facebook', 'social_tiktok',
            'maps_embed_url',
            'ppdb_status', 'ppdb_wave_name', 'ppdb_quota', 'ppdb_start_date', 'ppdb_end_date', 'ppdb_closed_message', 'ppdb_registration_fee',
            'captcha_site_key', 'captcha_secret_key',
            'ppdb_next_wave_name', 'ppdb_next_open_date', 'ppdb_announcement_date', 'ppdb_re_registration_date', 'ppdb_contact_phone',
            'ppdb_available_majors',
            'hero_title', 'hero_description',
            'school_latitude', 'school_longitude', 'school_radius_meters',
            'tu_head_name', 'tu_head_nip', 'tu_head_title',
            'bk_coordinator_name', 'bk_coordinator_nip', 'bk_coordinator_title',
            'treasurer_name', 'treasurer_nip', 'treasurer_title',
            'curriculum_head_name', 'curriculum_head_nip', 'curriculum_head_title',
            'library_head_name', 'library_head_nip', 'library_head_title',
            'signature_mode', 'doc_city', 'doc_verification_enabled', 'show_school_stamp',
            'google_sso_client_id', 'google_sso_client_secret',
            'microsoft_sso_client_id', 'microsoft_sso_client_secret',
            'vapid_public_key', 'vapid_private_key', 'vapid_subject'
        ];

        // Tombol "Generate Kunci VAPID": buat pasangan kunci baru (butuh library web-push terpasang).
        if (isset($_POST['generate_vapid'])) {
            $vapidAutoload = __DIR__ . '/../../vendor/autoload.php';
            if (is_file($vapidAutoload)) {
                require_once $vapidAutoload;
            }
            if (class_exists('\Minishlink\WebPush\VAPID')) {
                try {
                    $vapidKeys = \Minishlink\WebPush\VAPID::createVapidKeys();
                    $_POST['vapid_public_key'] = $vapidKeys['publicKey'];
                    $_POST['vapid_private_key'] = $vapidKeys['privateKey'];
                    if (trim((string)($_POST['vapid_subject'] ?? '')) === '') {
                        $_POST['vapid_subject'] = 'mailto:' . trim((string)($_POST['school_email'] ?? 'admin@sekolah.id'));
                    }
                    $message = __t('admin.settings.msg_vapid_created', 'Kunci VAPID baru berhasil dibuat. ');
                } catch (Throwable $e_vapid) {
                    $message = __tf('admin.settings.msg_vapid_failed', ['error' => $e_vapid->getMessage()], "Kunci VAPID gagal dibuat: " . $e_vapid->getMessage() . ". ");
                }
            } else {
                $message = __t('admin.settings.msg_vapid_library_missing', 'Library web-push belum terpasang di server (jalankan composer install). Kunci VAPID tidak dibuat. ');
            }
        }

        foreach ($fields as $f) {
            if (isset($_POST[$f])) {
                updateSchoolSetting($pdo, $f, trim($_POST[$f]));
            }
        }

        // Upload Berkas Gambar TTD & Stempel
        $file_mappings = [
            'headmaster_signature_file' => 'headmaster_signature_image',
            'tu_head_signature_file' => 'tu_head_signature_image',
            'bk_coordinator_signature_file' => 'bk_coordinator_signature_image',
            'treasurer_signature_file' => 'treasurer_signature_image',
            'curriculum_head_signature_file' => 'curriculum_head_signature_image',
            'library_head_signature_file' => 'library_head_signature_image',
            'school_stamp_file' => 'school_stamp_image',
        ];

        $upload_dir = __DIR__ . '/../../uploads/signatures/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        foreach ($file_mappings as $input_name => $setting_key) {
            if (isset($_FILES[$input_name]) && $_FILES[$input_name]['error'] === UPLOAD_ERR_OK) {
                $uploadRes = saveSecureUpload(
                    $_FILES[$input_name],
                    'signatures',
                    ['png', 'jpg', 'jpeg', 'webp'],
                    [],
                    2 * 1024 * 1024,
                    $setting_key
                );
                if ($uploadRes['success']) {
                    updateSchoolSetting($pdo, $setting_key, $uploadRes['path']);
                } else {
                    $message = __tf('admin.settings.msg_upload_failed', ['error' => $uploadRes['error']], "Gagal mengunggah berkas: " . $uploadRes['error']);
                    $message_type = "error";
                }
            }
        }

        if (!empty($_POST['reset_target'])) {
            $target = $_POST['reset_target'];
            $defaults_map = [
                'headmaster_signature_image' => 'uploads/signatures/default_headmaster_ttd.svg',
                'tu_head_signature_image' => 'uploads/signatures/default_tu_ttd.svg',
                'bk_coordinator_signature_image' => 'uploads/signatures/default_bk_ttd.svg',
                'treasurer_signature_image' => 'uploads/signatures/default_tu_ttd.svg',
                'curriculum_head_signature_image' => 'uploads/signatures/default_headmaster_ttd.svg',
                'library_head_signature_image' => 'uploads/signatures/default_library_ttd.svg',
                'school_stamp_image' => 'uploads/signatures/default_stamp.svg',
            ];
            if (isset($defaults_map[$target])) {
                updateSchoolSetting($pdo, $target, $defaults_map[$target]);
                logActivity($pdo, 'RESET_SIGNATURE', "Mereset berkas tanda tangan/stempel $target ke bawaan");
            }
        }

        logActivity($pdo, 'UPDATE_SETTINGS', 'Memperbarui profil lembaga, TTD Digital & Stempel, PPDB Online, dan Geofencing GPS');
        $message = $message . __t('admin.settings.msg_saved', 'Pengaturan identitas sekolah, TTD Digital & Stempel, PPDB, dan radius GPS berhasil disimpan!');
        $message_type = "success";
    }
}

// Handler Reset Berkas TTD / Stempel ke Standar Bawaan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_signature') {
    if (!validateCsrfToken()) {
        $message = __t('admin.settings.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $target = $_POST['target_key'] ?? '';
        $defaults_map = [
            'headmaster_signature_image' => 'uploads/signatures/default_headmaster_ttd.svg',
            'tu_head_signature_image' => 'uploads/signatures/default_tu_ttd.svg',
            'bk_coordinator_signature_image' => 'uploads/signatures/default_bk_ttd.svg',
            'treasurer_signature_image' => 'uploads/signatures/default_tu_ttd.svg',
            'curriculum_head_signature_image' => 'uploads/signatures/default_headmaster_ttd.svg',
            'library_head_signature_image' => 'uploads/signatures/default_library_ttd.svg',
            'school_stamp_image' => 'uploads/signatures/default_stamp.svg',
        ];
        if (isset($defaults_map[$target])) {
            updateSchoolSetting($pdo, $target, $defaults_map[$target]);
            logActivity($pdo, 'RESET_SIGNATURE', "Mereset berkas tanda tangan/stempel $target ke bawaan");
            $message = __t('admin.settings.msg_signature_reset', 'Berkas tanda tangan/stempel berhasil dikembalikan ke grafis bawaan resmi!');
            $message_type = "success";
        }
    }
}

$school_info = getSchoolSettings($pdo);

$page_title = __t('admin.settings.page_title', 'Pengaturan Sekolah & Lembaga');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <div class="flex items-center gap-3">
            <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-slate-800 text-slate-200 text-lg border border-white/10 shadow-lg">
                <i class="fa-solid fa-gear"></i>
            </span>
            <div>
                <h1 class="text-2xl font-bold text-white tracking-tight"><?= htmlspecialchars(__t('admin.settings.title', 'Pengaturan Profil Lembaga & PPDB')) ?></h1>
                <p class="text-sm text-slate-400"><?= htmlspecialchars(__t('admin.settings.subtitle', 'Identitas sekolah, periode akademik, serta kontrol buka/tutup dan kuota pendaftaran siswa baru')) ?></p>
            </div>
        </div>
    </div>

    <div class="flex items-center gap-3">
        <a href="external_apis.php" class="rounded-xl border border-cyan-500/20 bg-cyan-500/10 hover:bg-cyan-500/20 px-4 py-2 text-xs font-semibold text-cyan-300 transition flex items-center gap-2">
            <i class="fa-solid fa-cloud-arrow-up"></i> <?= htmlspecialchars(__t('admin.settings.manage_external_api', 'Kelola API Luar')) ?>
        </a>
        <a href="ppdb.php" class="rounded-xl border border-emerald-500/20 bg-emerald-500/10 hover:bg-emerald-500/20 px-4 py-2 text-xs font-semibold text-emerald-300 transition flex items-center gap-2">
            <i class="fa-solid fa-graduation-cap"></i> <?= htmlspecialchars(__t('admin.settings.ppdb_panel', 'Panel PPDB')) ?>
        </a>
        <a href="audit_logs.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition flex items-center gap-2">
            <i class="fa-solid fa-shield-halved text-blue-400"></i> <?= htmlspecialchars(__t('admin.settings.audit_log', 'Audit Log')) ?>
        </a>
    </div>
</div>

<?php if ($message): ?>
    <div class="mb-6 rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
        <span><?= htmlspecialchars($message) ?></span>
        <button onclick="this.parentElement.remove()" class="text-xs font-semibold opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<div class="max-w-4xl rounded-3xl border border-white/10 bg-slate-900/60 p-6 sm:p-8 shadow-xl backdrop-blur">
    <form method="POST" enctype="multipart/form-data" class="space-y-6">
        <?= csrfField() ?>
        <input type="hidden" id="formActionField" name="action" value="save_settings">
        <input type="hidden" id="resetTargetKey" name="target_key" value="">

        <div>
            <h3 class="text-sm font-bold uppercase tracking-wider text-blue-400 mb-4 border-b border-white/10 pb-2">
                1. <?= htmlspecialchars(__t('admin.settings.section_identity', 'Identitas Sekolah')) ?>
            </h3>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_name', 'Nama Resmi Lembaga / Sekolah')) ?> *</label>
                    <input type="text" name="school_name" required value="<?= htmlspecialchars($school_info['school_name']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_logo', 'Simbol / Logo Singkat')) ?></label>
                    <input type="text" name="school_logo" value="<?= htmlspecialchars($school_info['school_logo']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none text-center">
                </div>
            </div>

            <div class="mt-4">
                <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_address', 'Alamat Lengkap Lembaga')) ?> *</label>
                <textarea name="school_address" rows="2" required 
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none"><?= htmlspecialchars($school_info['school_address']) ?></textarea>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_phone', 'No. Telepon Sekolah')) ?></label>
                    <input type="text" name="school_phone" value="<?= htmlspecialchars($school_info['school_phone']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_email', 'Email Resmi')) ?></label>
                    <input type="email" name="school_email" value="<?= htmlspecialchars($school_info['school_email']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_website', 'Website Sekolah')) ?></label>
                    <input type="text" name="school_website" value="<?= htmlspecialchars($school_info['school_website']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
            </div>

            <!-- Legalitas & Akreditasi Resmi -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-4 pt-4 border-t border-white/5">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_npsn', 'NPSN (Nomor Pokok Sekolah)')) ?></label>
                    <input type="text" name="school_npsn" value="<?= htmlspecialchars($school_info['school_npsn'] ?? '20108921') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.npsn_placeholder', 'Contoh: 20108921'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_accreditation', 'Status Akreditasi')) ?></label>
                    <input type="text" name="school_accreditation" value="<?= htmlspecialchars($school_info['school_accreditation'] ?? 'Akreditasi A (Unggul)') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.accreditation_placeholder', 'Contoh: Akreditasi A (Unggul)'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_curriculum', 'Kurikulum Pembelajaran')) ?></label>
                    <input type="text" name="school_curriculum" value="<?= htmlspecialchars($school_info['school_curriculum'] ?? 'Kurikulum Merdeka') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.curriculum_placeholder', 'Contoh: Kurikulum Merdeka'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.report_ministry_name', 'Kop Rapor - Kementerian')) ?></label>
                    <input type="text" name="report_ministry_name" value="<?= htmlspecialchars($school_info['report_ministry_name'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.report_ministry_placeholder', 'Kosongkan untuk otomatis'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.report_dinas_name', 'Kop Rapor - Dinas/Pemda')) ?></label>
                    <input type="text" name="report_dinas_name" value="<?= htmlspecialchars($school_info['report_dinas_name'] ?? '') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.report_dinas_placeholder', 'Contoh: Dinas Pendidikan Provinsi DKI Jakarta'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
            </div>
        </div>

        <div class="pt-4">
            <h3 class="text-sm font-bold uppercase tracking-wider text-purple-400 mb-4 border-b border-white/10 pb-2">
                2. <?= htmlspecialchars(__t('admin.settings.section_leadership', 'Pimpinan & Periode Akademik')) ?>
            </h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.headmaster_name', 'Nama Kepala Sekolah')) ?> *</label>
                    <input type="text" name="headmaster_name" required value="<?= htmlspecialchars($school_info['headmaster_name']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.headmaster_nip', 'NIP Kepala Sekolah')) ?></label>
                    <input type="text" name="headmaster_nip" value="<?= htmlspecialchars($school_info['headmaster_nip']) ?>" 
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-blue-500 focus:outline-none font-mono">
                </div>
            </div>

            <!-- Pengaturan Tahun Ajaran & Semester (Preset Dropdown + Manual Input) -->
            <div class="mt-5 pt-4 border-t border-white/10 space-y-4">
                <div class="flex items-center justify-between">
                    <label class="block text-xs font-bold uppercase tracking-wider text-purple-400">
                        <i class="fa-solid fa-calendar-days mr-1"></i> <?= htmlspecialchars(__t('admin.settings.academic_period', 'Periode Tahun Ajaran & Semester Aktif')) ?>
                    </label>
                    <span class="text-[11px] text-slate-400 italic"><?= htmlspecialchars(__t('admin.settings.academic_period_hint', 'Pilih via opsi cepat atau ketik manual bebas')) ?></span>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <!-- Kolom 1: Tahun Ajaran -->
                    <div class="space-y-2 p-3.5 rounded-2xl bg-slate-950/60 border border-white/5">
                        <div class="flex items-center justify-between">
                            <label class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('admin.settings.academic_year', 'Tahun Ajaran')) ?> *</label>
                            <span class="text-[10px] text-blue-400 font-mono"><?= htmlspecialchars(__t('admin.settings.saved_value', 'Tersimpan')) ?>: <?= htmlspecialchars($school_info['academic_year'] ?? '2026/2027') ?></span>
                        </div>
                        
                        <!-- Pilihan Cepat Dropdown -->
                        <div class="space-y-1">
                            <span class="text-[10px] text-slate-400 block"><?= htmlspecialchars(__t('admin.settings.quick_choice', 'Pilihan Cepat')) ?>:</span>
                            <select id="select_year_preset" onchange="syncAcademicYear(this.value)" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-500">
                                <?php 
                                $cur_y = $school_info['academic_year'] ?? '2026/2027';
                                $years_preset = ['2023/2024', '2024/2025', '2025/2026', '2026/2027', '2027/2028', '2028/2029', '2029/2030'];
                                $is_custom_year = !in_array($cur_y, $years_preset);
                                ?>
                                <?php foreach ($years_preset as $yp): ?>
                                    <option value="<?= $yp ?>" <?= ($cur_y === $yp) ? 'selected' : '' ?>><?= htmlspecialchars(__tf('admin.settings.academic_year_option', ['year' => $yp], 'T.A. ' . $yp)) ?></option>
                                <?php endforeach; ?>
                                <option value="custom" <?= $is_custom_year ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.settings.type_manually_option', '[Ketik Manual Sendiri...]')) ?></option>
                            </select>
                        </div>

                        <!-- Input Manual Bebas (Selalu Ada & Bisa Diedit) -->
                        <div class="space-y-1 pt-1">
                            <span class="text-[10px] text-slate-400 flex items-center justify-between">
                                <span><?= htmlspecialchars(__t('admin.settings.manual_input', 'Input Teks Manual')) ?>:</span>
                                <span class="text-[10px] text-emerald-400"><i class="fa-solid fa-pen"></i> <?= htmlspecialchars(__t('admin.settings.manual_input_hint', 'Bisa ketik manual bebas')) ?></span>
                            </span>
                            <input type="text" id="input_academic_year" name="academic_year" required 
                                   value="<?= htmlspecialchars($school_info['academic_year'] ?? '2026/2027') ?>" 
                                   placeholder="<?= htmlspecialchars(__t('admin.settings.academic_year_placeholder', 'Contoh: 2026/2027 atau format khusus'), ENT_QUOTES, 'UTF-8') ?>" 
                                   class="w-full rounded-xl border border-white/10 bg-slate-900 px-3.5 py-2 text-xs text-white focus:border-purple-500 focus:outline-none font-mono">
                        </div>
                    </div>

                    <!-- Kolom 2: Semester -->
                    <div class="space-y-2 p-3.5 rounded-2xl bg-slate-950/60 border border-white/5">
                        <div class="flex items-center justify-between">
                            <label class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('admin.settings.current_semester', 'Semester Berjalan')) ?> *</label>
                            <span class="text-[10px] text-purple-400 font-mono"><?= htmlspecialchars(__t('admin.settings.saved_value', 'Tersimpan')) ?>: <?= htmlspecialchars($school_info['academic_semester'] ?? 'Ganjil') ?></span>
                        </div>

                        <!-- Pilihan Cepat Dropdown -->
                        <div class="space-y-1">
                            <span class="text-[10px] text-slate-400 block"><?= htmlspecialchars(__t('admin.settings.quick_choice', 'Pilihan Cepat')) ?>:</span>
                            <select id="select_sem_preset" onchange="syncAcademicSemester(this.value)" class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:outline-none focus:border-purple-500">
                                <?php 
                                $cur_sem = $school_info['academic_semester'] ?? 'Ganjil';
                                $sem_presets = ['Ganjil', 'Genap'];
                                $is_custom_sem = !in_array($cur_sem, $sem_presets);
                                ?>
                                <option value="Ganjil" <?= ($cur_sem === 'Ganjil') ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.settings.semester_odd', 'Semester Ganjil (1)')) ?></option>
                                <option value="Genap" <?= ($cur_sem === 'Genap') ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.settings.semester_even', 'Semester Genap (2)')) ?></option>
                                <option value="custom" <?= $is_custom_sem ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.settings.type_manually_option', '[Ketik Manual Sendiri...]')) ?></option>
                            </select>
                        </div>

                        <!-- Input Manual Bebas (Selalu Ada & Bisa Diedit) -->
                        <div class="space-y-1 pt-1">
                            <span class="text-[10px] text-slate-400 flex items-center justify-between">
                                <span><?= htmlspecialchars(__t('admin.settings.manual_input', 'Input Teks Manual')) ?>:</span>
                                <span class="text-[10px] text-emerald-400"><i class="fa-solid fa-pen"></i> <?= htmlspecialchars(__t('admin.settings.manual_input_hint', 'Bisa ketik manual bebas')) ?></span>
                            </span>
                            <input type="text" id="input_academic_semester" name="academic_semester" required 
                                   value="<?= htmlspecialchars($school_info['academic_semester'] ?? 'Ganjil') ?>" 
                                   placeholder="<?= htmlspecialchars(__t('admin.settings.semester_placeholder', 'Contoh: Ganjil, Genap, atau Semester Pendek'), ENT_QUOTES, 'UTF-8') ?>" 
                                   class="w-full rounded-xl border border-white/10 bg-slate-900 px-3.5 py-2 text-xs text-white focus:border-purple-500 focus:outline-none font-mono">
                        </div>
                    </div>
                </div>

                <!-- Bobot Nilai Rapor (dinormalisasi otomatis bila ada komponen kosong) -->
                <div class="p-3.5 rounded-2xl bg-slate-950/60 border border-white/5">
                    <div class="flex flex-wrap items-center justify-between gap-1 mb-2">
                        <label class="text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('admin.settings.report_weights', 'Bobot Komponen Nilai Rapor')) ?></label>
                        <span class="text-[10px] text-slate-400 italic"><?= htmlspecialchars(__t('admin.settings.report_weights_hint', 'Bobot relatif; presensi 0 = tidak masuk nilai mata pelajaran')) ?></span>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
                        <label class="text-slate-400"><?= htmlspecialchars(__t('admin.settings.weight_assignment', 'Tugas')) ?>
                            <input type="number" min="0" max="100" step="0.1" name="report_weight_tugas" value="<?= htmlspecialchars((string)(float)($school_info['report_weight_tugas'] ?? 20)) ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </label>
                        <label class="text-slate-400"><?= htmlspecialchars(__t('admin.settings.weight_uh', 'Sumatif Lingkup Materi')) ?>
                            <input type="number" min="0" max="100" step="0.1" name="report_weight_uh" value="<?= htmlspecialchars((string)(float)($school_info['report_weight_uh'] ?? 20)) ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </label>
                        <label class="text-slate-400"><?= htmlspecialchars(__t('admin.settings.weight_sts', 'STS')) ?>
                            <input type="number" min="0" max="100" step="0.1" name="report_weight_sts" value="<?= htmlspecialchars((string)(float)($school_info['report_weight_sts'] ?? 25)) ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </label>
                        <label class="text-slate-400"><?= htmlspecialchars(__t('admin.settings.weight_sas', 'SAS / US')) ?>
                            <input type="number" min="0" max="100" step="0.1" name="report_weight_sas" value="<?= htmlspecialchars((string)(float)($school_info['report_weight_sas'] ?? 25)) ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </label>
                        <label class="text-slate-400"><?= htmlspecialchars(__t('admin.settings.weight_attendance', 'Presensi')) ?>
                            <input type="number" min="0" max="100" step="0.1" name="report_weight_presensi" value="<?= htmlspecialchars((string)(float)($school_info['report_weight_presensi'] ?? 0)) ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </label>
                    </div>
                </div>
            </div>
        </div>
        <script>
        function syncAcademicYear(val) {
            const inputYear = document.getElementById('input_academic_year');
            if (val !== 'custom') {
                inputYear.value = val;
            } else {
                inputYear.focus();
                inputYear.select();
            }
        }

        function syncAcademicSemester(val) {
            const inputSem = document.getElementById('input_academic_semester');
            if (val !== 'custom') {
                inputSem.value = val;
            } else {
                inputSem.focus();
                inputSem.select();
            }
        }
        </script>

        <!-- 3. PROFIL, VISI, MISI & DEDIKASI LEMBAGA -->
        <div class="pt-4">
            <h3 class="text-sm font-bold uppercase tracking-wider text-indigo-400 mb-4 border-b border-white/10 pb-2 flex items-center gap-2">
                <i class="fa-solid fa-bullseye"></i> 3. <?= htmlspecialchars(__t('admin.settings.section_profile', 'Profil, Visi, Misi & Dedikasi Lembaga')) ?>
            </h3>
            <div class="space-y-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_vision', 'Visi Sekolah')) ?> *</label>
                    <textarea name="school_vision" rows="2" required 
                              placeholder="<?= htmlspecialchars(__t('admin.settings.school_vision_placeholder', 'Ketik visi resmi lembaga pendidikan...'), ENT_QUOTES, 'UTF-8') ?>"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs sm:text-sm text-white focus:border-indigo-500 focus:outline-none"><?= htmlspecialchars($school_info['school_vision'] ?? 'Menjadi lembaga pendidikan terdepan yang menghasilkan insan berkarakter mulia, cerdas berteknologi, berwawasan lingkungan, serta unggul dalam persaingan global pada tahun 2030.') ?></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5 flex items-center justify-between">
                        <span><?= htmlspecialchars(__t('admin.settings.school_mission', 'Misi Utama Sekolah (1 Butir per Baris)')) ?> *</span>
                        <span class="text-[10px] text-slate-400 italic"><?= htmlspecialchars(__t('admin.settings.school_mission_hint', 'Tekan Enter untuk menambah butir misi baru')) ?></span>
                    </label>
                    <textarea name="school_mission" rows="4" required 
                              placeholder="<?= htmlspecialchars(__t('admin.settings.school_mission_placeholder', "Menyelenggarakan proses pembelajaran aktif...\nMenanamkan nilai-nilai religiusitas..."), ENT_QUOTES, 'UTF-8') ?>"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs sm:text-sm text-white focus:border-indigo-500 focus:outline-none font-mono"><?= htmlspecialchars($school_info['school_mission'] ?? "Menyelenggarakan proses pembelajaran aktif, kreatif, dan berbasis teknologi mutakhir.\nMenanamkan nilai-nilai religiusitas, kejujuran, dan toleransi dalam kehidupan bersosial.\nMenerapkan tata kelola digital terpadu yang transparan, akuntabel, dan bebas kertas (paperless).\nMempererat sinergi aktif antara guru, orang tua, dan masyarakat demi perkembangan siswa.") ?></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_history', 'Narasi Pengantar / Sejarah Lembaga')) ?></label>
                    <textarea name="school_history" rows="3" 
                              placeholder="<?= htmlspecialchars(__t('admin.settings.school_history_placeholder', 'Deskripsi sejarah, dedikasi, atau komitmen pembelajaran sekolah...'), ENT_QUOTES, 'UTF-8') ?>"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs sm:text-sm text-white focus:border-indigo-500 focus:outline-none"><?= htmlspecialchars($school_info['school_history'] ?? 'Didirikan dengan komitmen tinggi terhadap kualitas pembelajaran, kami memadukan kurikulum nasional berbasis kompetensi dengan pembelajaran digital modern. Sistem ini dirancang untuk memfasilitasi setiap aspek akademik, administratif, dan komunikasi antar stakeholder sekolah secara instan dan tanpa sekat birokrasi konvensional.') ?></textarea>
                </div>
            </div>
        </div>

        <!-- 4. JAM LAYANAN KANTOR & MEDIA SOSIAL RESMI -->
        <div class="pt-4">
            <h3 class="text-sm font-bold uppercase tracking-wider text-teal-400 mb-4 border-b border-white/10 pb-2 flex items-center gap-2">
                <i class="fa-solid fa-clock"></i> 4. <?= htmlspecialchars(__t('admin.settings.section_hours', 'Jam Operasional Layanan & Media Sosial Resmi')) ?>
            </h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.work_hours_weekday', 'Jam Layanan Hari Kerja (Senin - Jumat)')) ?></label>
                    <input type="text" name="school_work_hours_weekday" value="<?= htmlspecialchars($school_info['school_work_hours_weekday'] ?? 'Senin – Jumat: 07.30 – 15.30 WIB') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.work_hours_weekday_placeholder', 'Contoh: Senin – Jumat: 07.30 – 15.30 WIB'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.work_hours_weekend', 'Jam Layanan Akhir Pekan (Sabtu / Piket)')) ?></label>
                    <input type="text" name="school_work_hours_weekend" value="<?= htmlspecialchars($school_info['school_work_hours_weekend'] ?? 'Sabtu: 08.00 – 12.00 WIB (Terbatas)') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.work_hours_weekend_placeholder', 'Contoh: Sabtu: 08.00 – 12.00 WIB (Terbatas)'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none">
                </div>
            </div>

            <!-- Tautan Media Sosial -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mt-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5 flex items-center gap-1.5">
                        <i class="fa-brands fa-instagram text-rose-400"></i> <?= htmlspecialchars(__t('admin.settings.social_instagram', 'Akun Instagram Resmi')) ?>
                    </label>
                    <input type="url" name="social_instagram" value="<?= htmlspecialchars($school_info['social_instagram'] ?? '') ?>" placeholder="https://instagram.com/namasekolah"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5 flex items-center gap-1.5">
                        <i class="fa-brands fa-youtube text-red-500"></i> <?= htmlspecialchars(__t('admin.settings.social_youtube', 'Kanal YouTube Resmi')) ?>
                    </label>
                    <input type="url" name="social_youtube" value="<?= htmlspecialchars($school_info['social_youtube'] ?? '') ?>" placeholder="https://youtube.com/@namasekolah"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5 flex items-center gap-1.5">
                        <i class="fa-brands fa-facebook text-blue-500"></i> <?= htmlspecialchars(__t('admin.settings.social_facebook', 'Halaman Facebook')) ?>
                    </label>
                    <input type="url" name="social_facebook" value="<?= htmlspecialchars($school_info['social_facebook'] ?? '') ?>" placeholder="https://facebook.com/namasekolah"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5 flex items-center gap-1.5">
                        <i class="fa-brands fa-tiktok text-slate-200"></i> <?= htmlspecialchars(__t('admin.settings.social_tiktok', 'Akun TikTok Sekolah')) ?>
                    </label>
                    <input type="url" name="social_tiktok" value="<?= htmlspecialchars($school_info['social_tiktok'] ?? '') ?>" placeholder="https://tiktok.com/@namasekolah"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none">
                </div>
            </div>

            <!-- Google Maps Embed URL -->
            <div class="mt-4">
                <label class="block text-xs font-semibold text-slate-300 mb-1.5 flex items-center gap-1.5">
                    <i class="fa-solid fa-map-location-dot text-teal-400"></i> <?= htmlspecialchars(__t('admin.settings.maps_embed_url', 'URL Embed Google Maps (Opsional)')) ?>
                </label>
                <input type="text" name="maps_embed_url" value="<?= htmlspecialchars($school_info['maps_embed_url'] ?? '') ?>" placeholder="https://www.google.com/maps/embed?pb=..."
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-teal-500 focus:outline-none font-mono text-xs">
                <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('admin.settings.maps_embed_hint', "Salin link 'src' dari fitur Bagikan Peta -> Sematkan Peta pada Google Maps.")) ?></span>
            </div>
        </div>

        <!-- 5. PENGATURAN PPDB ONLINE & PILIHAN JURUSAN -->
        <div class="pt-4">
            <div class="flex items-center justify-between border-b border-white/10 pb-2 mb-4">
                <h3 class="text-sm font-bold uppercase tracking-wider text-emerald-400 flex items-center gap-2">
                    <i class="fa-solid fa-graduation-cap"></i> 5. <?= htmlspecialchars(__t('admin.settings.section_ppdb', 'Kontrol Buka / Tutup, Kuota & Pilihan Jurusan PPDB')) ?>
                </h3>
                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-bold <?= ($school_info['ppdb_status'] ?? 'buka') === 'buka' ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' : 'bg-rose-500/20 text-rose-400 border border-rose-500/30' ?>">
                    â— <?= htmlspecialchars(__t('admin.settings.status_label', 'Status')) ?>: <?= ($school_info['ppdb_status'] ?? 'buka') === 'buka' ? htmlspecialchars(__t('admin.settings.ppdb_registration_open', 'Pendaftaran DIBUKA')) : htmlspecialchars(__t('admin.settings.ppdb_registration_closed', 'Pendaftaran DITUTUP')) ?>
                </span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_status', 'Status Pendaftaran PPDB')) ?> *</label>
                    <select name="ppdb_status" required
                            class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none font-medium">
                        <option value="buka" <?= ($school_info['ppdb_status'] ?? 'buka') === 'buka' ? 'selected' : '' ?>>🟢 <?= htmlspecialchars(__t('admin.settings.ppdb_open_option', 'Buka Pendaftaran')) ?></option>
                        <option value="tutup" <?= ($school_info['ppdb_status'] ?? 'buka') === 'tutup' ? 'selected' : '' ?>>🔴 <?= htmlspecialchars(__t('admin.settings.ppdb_close_option', 'Tutup Pendaftaran')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_wave_name', 'Nama Gelombang Aktif')) ?> *</label>
                    <input type="text" name="ppdb_wave_name" required value="<?= htmlspecialchars($school_info['ppdb_wave_name'] ?? 'Gelombang 1') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_wave_name_placeholder', 'Contoh: Gelombang 1'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_quota', 'Batas Kuota Pendaftar')) ?> *</label>
                    <input type="number" min="1" max="10000" name="ppdb_quota" required value="<?= htmlspecialchars((string)($school_info['ppdb_quota'] ?? 150)) ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_quota_placeholder', 'Contoh: 150'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none font-mono">
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('admin.settings.ppdb_quota_hint', 'Formulir otomatis terkunci saat kuota tercapai.')) ?></span>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_fee', 'Biaya Pendaftaran PPDB (Rp, 0 = Gratis)')) ?></label>
                    <input type="number" min="0" max="100000000" name="ppdb_registration_fee" value="<?= htmlspecialchars((string)($school_info['ppdb_registration_fee'] ?? 0)) ?>" placeholder="0"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-emerald-500 focus:outline-none font-mono">
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('admin.settings.ppdb_fee_hint', 'Pendaftar baru membayar lewat halaman pembayaran PPDB (Midtrans) bila nominal > 0 dan gateway terkonfigurasi.')) ?></span>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mt-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_start_date', 'Tanggal Buka Pendaftaran (Opsional)')) ?></label>
                    <input type="date" name="ppdb_start_date" value="<?= htmlspecialchars($school_info['ppdb_start_date'] ?? '') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_end_date', 'Tanggal Berakhir Pendaftaran (Opsional)')) ?></label>
                    <input type="date" name="ppdb_end_date" value="<?= htmlspecialchars($school_info['ppdb_end_date'] ?? '') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none">
                </div>
            </div>

            <div class="mt-4">
                <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_closed_message', 'Pesan Pengumuman Saat Pendaftaran Ditutup')) ?></label>
                <textarea name="ppdb_closed_message" rows="2" 
                          placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_closed_message_placeholder', 'Pesan yang akan ditampilkan kepada calon pendaftar jika pendaftaran sedang ditutup atau kuota penuh...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none"><?= htmlspecialchars($school_info['ppdb_closed_message'] ?? __t('ppdb.closed.default_message')) ?></textarea>
            </div>

            <!-- Pilihan Jurusan / Peminatan PPDB -->
            <div class="mt-4 p-4 rounded-2xl bg-white/[0.02] border border-white/5 space-y-2">
                <div class="flex items-center justify-between">
                    <label class="block text-xs font-bold text-emerald-400 uppercase tracking-wider flex items-center gap-1.5">
                        <i class="fa-solid fa-list-check"></i> <?= htmlspecialchars(__t('admin.settings.ppdb_majors', 'Pilihan Jurusan / Peminatan PPDB (1 Baris = 1 Opsi)')) ?>
                    </label>
                    <span class="text-[11px] text-slate-400 italic"><?= htmlspecialchars(__t('admin.settings.ppdb_majors_hint', 'Muncul otomatis di form pendaftaran siswa baru')) ?></span>
                </div>
                <textarea name="ppdb_available_majors" rows="4" 
                          placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_majors_placeholder', "MIPA (Matematika & IPA)\nIPS (Ilmu Pengetahuan Sosial)\nBahasa & Budaya\nTeknologi Informasi & Jaringan"), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs sm:text-sm text-white focus:border-emerald-500 focus:outline-none font-mono"><?= htmlspecialchars($school_info['ppdb_available_majors'] ?? "MIPA (Matematika & IPA)\nIPS (Ilmu Pengetahuan Sosial)\nBahasa & Budaya\nTeknologi Informasi & Jaringan") ?></textarea>
                <p class="text-[11px] text-slate-400">
                    <?= htmlspecialchars(__t('admin.settings.ppdb_majors_note_1', 'Ketik setiap jurusan pada baris terpisah. Untuk jenjang SMP/SD yang tidak memiliki penjurusan, cukup ketik')) ?> <code>Umum / Reguler</code>.
                </p>
            </div>

            <!-- Informasi Gelombang Berikutnya & Hotline Seleksi -->
            <div class="mt-4 p-4 rounded-2xl bg-white/[0.02] border border-white/5 space-y-4">
                <span class="text-xs font-bold text-amber-400 uppercase tracking-wider flex items-center gap-1.5">
                    <i class="fa-solid fa-calendar-plus"></i> <?= htmlspecialchars(__t('admin.settings.ppdb_next_wave_info', 'Informasi Gelombang Berikutnya & Jadwal Seleksi')) ?>
                </span>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_next_wave_name', 'Nama Gelombang Berikutnya')) ?></label>
                        <input type="text" name="ppdb_next_wave_name" value="<?= htmlspecialchars($school_info['ppdb_next_wave_name'] ?? 'Gelombang 2 (Jalur Reguler & Zonasi)') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_next_wave_name_placeholder', 'Contoh: Gelombang 2 (Jalur Reguler & Zonasi)'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_next_open_date', 'Tanggal Buka Gelombang Berikutnya')) ?></label>
                        <input type="date" name="ppdb_next_open_date" value="<?= htmlspecialchars($school_info['ppdb_next_open_date'] ?? '2026-07-01') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_announcement_date', 'Tanggal Pengumuman Kelulusan')) ?></label>
                        <input type="text" name="ppdb_announcement_date" value="<?= htmlspecialchars($school_info['ppdb_announcement_date'] ?? '18 Juli 2026') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_announcement_date_placeholder', 'Contoh: 18 Juli 2026'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_re_registration', 'Jadwal Daftar Ulang')) ?></label>
                        <input type="text" name="ppdb_re_registration_date" value="<?= htmlspecialchars($school_info['ppdb_re_registration_date'] ?? '20 - 25 Juli 2026') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_re_registration_placeholder', 'Contoh: 20 - 25 Juli 2026'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.ppdb_contact_phone', 'No. WhatsApp Panitia PPDB (Hotline)')) ?></label>
                        <input type="text" name="ppdb_contact_phone" value="<?= htmlspecialchars($school_info['ppdb_contact_phone'] ?? '081234567890') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ppdb_contact_phone_placeholder', 'Contoh: 081234567890'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white focus:border-emerald-500 focus:outline-none font-mono">
                    </div>
                </div>
            </div>
        </div>

        <!-- 6. KONTEN BERANDA & HERO LANDING PAGE -->
        <div class="pt-4">
            <h3 class="text-sm font-bold uppercase tracking-wider text-sky-400 mb-4 border-b border-white/10 pb-2 flex items-center gap-2">
                <i class="fa-solid fa-window-maximize"></i> 6. <?= htmlspecialchars(__t('admin.settings.section_hero', 'Konten Beranda & Hero Landing Page')) ?>
            </h3>
            <div class="space-y-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.hero_title', 'Judul Utama Hero Landing Page')) ?></label>
                    <input type="text" name="hero_title" value="<?= htmlspecialchars($school_info['hero_title'] ?? 'Pusat Informasi & Administrasi Digital') ?>" 
                           placeholder="<?= htmlspecialchars(__t('admin.settings.hero_title_placeholder', 'Contoh: Pusat Informasi & Administrasi Digital'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-sky-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.hero_description', 'Deskripsi Ringkas / Sambutan Hero')) ?></label>
                    <textarea name="hero_description" rows="3" 
                              placeholder="<?= htmlspecialchars(__t('admin.settings.hero_description_placeholder', 'Deskripsi singkat yang tampil di banner beranda utama...'), ENT_QUOTES, 'UTF-8') ?>"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs sm:text-sm text-white focus:border-sky-500 focus:outline-none"><?= htmlspecialchars($school_info['hero_description'] ?? 'Platform cerdas operasional sekolah yang mengintegrasikan Papan Pengumuman Resmi, Katalog Perpustakaan & E-Book, PPDB Online, hingga portal akademik terpadu untuk 5 role pengguna.') ?></textarea>
                </div>
            </div>
        </div>

        <!-- 7. GEOFENCING GPS & RADIUS PRESENSI GURU -->
        <div class="pt-4">
            <div class="flex items-center justify-between border-b border-white/10 pb-2 mb-4">
                <h3 class="text-sm font-bold uppercase tracking-wider text-cyan-400 flex items-center gap-2">
                    <i class="fa-solid fa-location-dot"></i> 7. <?= htmlspecialchars(__t('admin.settings.section_geofencing', 'Titik Koordinat GPS & Radius Presensi (Geofencing)')) ?>
                </h3>
                <button type="button" onclick="detectCurrentLocation()" 
                        class="inline-flex items-center gap-1.5 rounded-lg border border-cyan-500/30 bg-cyan-500/10 px-2.5 py-1 text-xs font-semibold text-cyan-300 hover:bg-cyan-500/20 transition cursor-pointer">
                    <i class="fa-solid fa-crosshairs"></i> <?= htmlspecialchars(__t('admin.settings.detect_location', 'Deteksi Lokasi Saya Saat Ini')) ?>
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_latitude', 'Latitude Gerbang Sekolah')) ?> *</label>
                    <input type="text" name="school_latitude" id="school_latitude" required 
                           value="<?= htmlspecialchars($school_info['school_latitude'] ?? '-6.208800') ?>" 
                           placeholder="-6.208800"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-cyan-500 focus:outline-none font-mono">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_longitude', 'Longitude Gerbang Sekolah')) ?> *</label>
                    <input type="text" name="school_longitude" id="school_longitude" required 
                           value="<?= htmlspecialchars($school_info['school_longitude'] ?? '106.845600') ?>" 
                           placeholder="106.845600"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-cyan-500 focus:outline-none font-mono">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.school_radius', 'Radius Maksimal (Meter)')) ?> *</label>
                    <input type="number" min="10" max="5000" name="school_radius_meters" required 
                           value="<?= htmlspecialchars((string)($school_info['school_radius_meters'] ?? 150)) ?>" 
                           placeholder="150"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-cyan-500 focus:outline-none font-mono">
                    <span class="text-[10px] text-slate-400 mt-1 block"><?= htmlspecialchars(__t('admin.settings.school_radius_hint', 'Guru hanya dapat presensi jika berada dalam batas radius ini.')) ?></span>
                </div>
            </div>

            <div id="gps-status-info" class="hidden mt-3 p-3 rounded-xl bg-cyan-950/40 border border-cyan-500/30 text-xs text-cyan-300 flex items-center gap-2">
                <i class="fa-solid fa-satellite-dish text-cyan-400"></i>
                <span id="gps-status-text"><?= htmlspecialchars(__t('admin.settings.gps_detecting', 'Mendeteksi koordinat...')) ?></span>
            </div>
        </div>

        <!-- 8. MANAJEMEN TANDA TANGAN DIGITAL (TTE), STEMPEL & QR CODE -->
        <div class="pt-6 border-t border-white/10">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between border-b border-white/10 pb-3 mb-6 gap-2">
                <div>
                    <h3 class="text-sm font-bold uppercase tracking-wider text-amber-400 flex items-center gap-2">
                        <i class="fa-solid fa-signature"></i> 8. <?= htmlspecialchars(__t('admin.settings.section_signature', 'Manajemen Pengesahan Dokumen, Stempel & Tanda Tangan Digital (TTE)')) ?>
                    </h3>
                    <p class="text-xs text-slate-400 mt-0.5">
                        <?= htmlspecialchars(__t('admin.settings.section_signature_desc', 'Konfigurasi mode tanda tangan (manual, gambar scan, QR TTE, atau hybrid), stempel sekolah, serta pejabat berwenang.')) ?>
                    </p>
                </div>
                <a href="../../verify_document.php?doc_type=SKBB&doc_num=421.3/CONTOH-VERIFIKASI/2026&student_name=Budi+Santoso" target="_blank" 
                   class="inline-flex items-center gap-1.5 rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-1.5 text-xs font-semibold text-amber-300 hover:bg-amber-500/20 transition">
                    <i class="fa-solid fa-qrcode text-xs"></i> <?= htmlspecialchars(__t('admin.settings.test_qr_page', 'Uji Halaman Verifikasi QR')) ?>
                </a>
            </div>

            <!-- Pengaturan Global Mode Pengesahan & Stempel -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.signature_mode', 'Mode Pengesahan Dokumen')) ?> *</label>
                    <select name="signature_mode" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-xs sm:text-sm text-white focus:border-amber-500 focus:outline-none">
                        <option value="digital_qr" <?= ($school_info['signature_mode'] ?? 'digital_qr') === 'digital_qr' ? 'selected' : '' ?>>
                            📱 <?= htmlspecialchars(__t('admin.settings.signature_mode_qr', 'Standar TTE Digital (Hanya QR Code Resmi — Standar Kedinasan Nasional)')) ?>
                        </option>
                        <option value="digital_image" <?= ($school_info['signature_mode'] ?? '') === 'digital_image' ? 'selected' : '' ?>>
                            🖋ï¸ <?= htmlspecialchars(__t('admin.settings.signature_mode_image', 'Gambar TTD & Stempel (Gaya Konvensional Tanpa QR)')) ?>
                        </option>
                        <option value="manual" <?= ($school_info['signature_mode'] ?? '') === 'manual' ? 'selected' : '' ?>>
                            📄 <?= htmlspecialchars(__t('admin.settings.signature_mode_manual', 'Manual (Kolom Kosong untuk Cetak Fisik & Pulpen)')) ?>
                        </option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.doc_city', 'Kota Penerbitan Surat')) ?> *</label>
                    <input type="text" name="doc_city" required value="<?= htmlspecialchars($school_info['doc_city'] ?? 'Jakarta') ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.doc_city_placeholder', 'Contoh: Jakarta'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-xs sm:text-sm text-white focus:border-amber-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('admin.settings.show_stamp', 'Tampilkan Stempel Resmi')) ?> *</label>
                    <select name="show_school_stamp" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-xs sm:text-sm text-white focus:border-amber-500 focus:outline-none">
                        <option value="1" <?= ($school_info['show_school_stamp'] ?? '1') === '1' ? 'selected' : '' ?>>🔵 <?= htmlspecialchars(__t('admin.settings.show_stamp_yes', 'Tampilkan Stempel Digital')) ?></option>
                        <option value="0" <?= ($school_info['show_school_stamp'] ?? '1') === '0' ? 'selected' : '' ?>>⚪ <?= htmlspecialchars(__t('admin.settings.show_stamp_no', 'Tanpa Stempel Digital')) ?></option>
                    </select>
                </div>
            </div>

            <!-- Upload Berkas Stempel Resmi Sekolah -->
            <div class="p-4 rounded-2xl bg-slate-950/70 border border-white/10 mb-6 flex flex-col sm:flex-row items-center justify-between gap-4">
                <div class="flex items-center gap-3.5">
                    <div class="h-16 w-16 shrink-0 rounded-2xl border border-blue-500/30 bg-white/5 flex items-center justify-center p-1.5 overflow-hidden">
                        <?php 
                        $stamp_prev = $school_info['school_stamp_image'] ?? 'uploads/signatures/default_stamp.svg';
                        ?>
                        <img src="../../<?= ltrim($stamp_prev, '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.school_stamp_alt', 'Stempel Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                    </div>
                    <div>
                        <h4 class="text-xs sm:text-sm font-bold text-white flex items-center gap-1.5">
                            <i class="fa-solid fa-stamp text-blue-400"></i> <?= htmlspecialchars(__t('admin.settings.school_stamp', 'Stempel Resmi Lembaga (Cap Sekolah)')) ?>
                        </h4>
                        <p class="text-[11px] text-slate-400 mt-0.5">
                            <?= htmlspecialchars(__t('admin.settings.school_stamp_format', 'Format berkas: PNG transparan, SVG, atau WEBP. Ukuran rekomendasi: 200x200 px.')) ?>
                        </p>
                        <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='school_stamp_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_stamp', 'Kembalikan stempel ke grafis stempel resmi bawaan sistem?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                class="mt-1 text-[10px] text-amber-400 hover:text-amber-300 inline-flex items-center gap-1 cursor-pointer">
                            <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset_to_default', 'Reset ke Grafis Bawaan')) ?>
                        </button>
                    </div>
                </div>
                <div class="w-full sm:w-auto">
                    <input type="file" name="school_stamp_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                           class="w-full text-xs text-slate-300 file:mr-2 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500 cursor-pointer">
                </div>
            </div>

            <!-- Daftar Pejabat Berwenang Menandatangani -->
            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-300 mb-4 flex items-center gap-1.5">
                <i class="fa-solid fa-users-gear text-amber-400"></i> <?= htmlspecialchars(__t('admin.settings.officials_data', 'Data Pejabat Penandatangan & Berkas TTD')) ?>
            </h4>

            <div class="space-y-4">

                <!-- 1. Kepala Sekolah -->
                <div class="p-4 rounded-2xl bg-slate-950/50 border border-white/10">
                    <div class="flex items-center justify-between mb-3 border-b border-white/5 pb-2">
                        <span class="text-xs font-bold text-amber-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-award"></i> 1. <?= htmlspecialchars(__t('admin.settings.official_headmaster', 'Kepala Sekolah (Pimpinan Lembaga)')) ?>
                        </span>
                        <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('admin.settings.official_headmaster_used', 'Digunakan pada: Rapor, SKL, SKBB, Kartu Ujian, dll')) ?></span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.full_name_degree', 'Nama Lengkap & Gelar')) ?> *</label>
                            <input type="text" name="headmaster_name" required value="<?= htmlspecialchars($school_info['headmaster_name']) ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.headmaster_nip', 'NIP Kepala Sekolah')) ?></label>
                            <input type="text" name="headmaster_nip" value="<?= htmlspecialchars($school_info['headmaster_nip']) ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none font-mono">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.position_title', 'Sebutan Jabatan')) ?></label>
                            <input type="text" name="headmaster_title" value="<?= htmlspecialchars($school_info['headmaster_title'] ?? 'Kepala Sekolah') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-amber-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="mt-3 pt-3 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.settings.current_signature', 'TTD Saat Ini')) ?>:</span>
                            <div class="h-10 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center">
                                <img src="../../<?= ltrim($school_info['headmaster_signature_image'] ?? 'uploads/signatures/default_headmaster_ttd.svg', '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.sig_alt_headmaster', 'TTD KS'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                            </div>
                            <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='headmaster_signature_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_headmaster', 'Kembalikan tanda tangan Kepala Sekolah ke grafis SVG bawaan?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                    class="text-[11px] text-amber-400 hover:text-amber-300 inline-flex items-center gap-1 cursor-pointer">
                                <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset', 'Reset')) ?>
                            </button>
                        </div>
                        <div>
                            <label class="text-[11px] text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.settings.change_signature_file', 'Ganti Berkas TTD (Scan PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="headmaster_signature_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                                    class="text-xs text-slate-300 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-amber-600 file:text-white hover:file:bg-amber-500 cursor-pointer">
                        </div>
                    </div>
                </div>

                <!-- 2. Kepala Bagian Tata Usaha -->
                <div class="p-4 rounded-2xl bg-slate-950/50 border border-white/10">
                    <div class="flex items-center justify-between mb-3 border-b border-white/5 pb-2">
                        <span class="text-xs font-bold text-blue-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-building-user"></i> 2. <?= htmlspecialchars(__t('admin.settings.official_tu_head', 'Kepala Bagian Tata Usaha (TU)')) ?>
                        </span>
                        <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('admin.settings.official_tu_head_used', 'Digunakan pada: Surat Pengantar, Arsip TU, Biodata Siswa')) ?></span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.full_name_degree', 'Nama Lengkap & Gelar')) ?> *</label>
                            <input type="text" name="tu_head_name" required value="<?= htmlspecialchars($school_info['tu_head_name'] ?? 'Hj. Siti Rahmawati, S.Sos') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.tu_head_nip', 'NIP Kepala TU')) ?></label>
                            <input type="text" name="tu_head_nip" value="<?= htmlspecialchars($school_info['tu_head_nip'] ?? '19800415 200501 2 007') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none font-mono">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.position_title', 'Sebutan Jabatan')) ?></label>
                            <input type="text" name="tu_head_title" value="<?= htmlspecialchars($school_info['tu_head_title'] ?? 'Kepala Bagian Tata Usaha') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-blue-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="mt-3 pt-3 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.settings.current_signature', 'TTD Saat Ini')) ?>:</span>
                            <div class="h-10 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center">
                                <img src="../../<?= ltrim($school_info['tu_head_signature_image'] ?? 'uploads/signatures/default_tu_ttd.svg', '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.sig_alt_tu', 'TTD TU'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                            </div>
                            <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='tu_head_signature_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_tu', 'Kembalikan tanda tangan Kepala TU ke grafis SVG bawaan?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                    class="text-[11px] text-blue-400 hover:text-blue-300 inline-flex items-center gap-1 cursor-pointer">
                                <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset', 'Reset')) ?>
                            </button>
                        </div>
                        <div>
                            <label class="text-[11px] text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.settings.change_signature_file', 'Ganti Berkas TTD (Scan PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="tu_head_signature_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                                    class="text-xs text-slate-300 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500 cursor-pointer">
                        </div>
                    </div>
                </div>

                <!-- 3. Koordinator Bimbingan Konseling (BK) -->
                <div class="p-4 rounded-2xl bg-slate-950/50 border border-white/10">
                    <div class="flex items-center justify-between mb-3 border-b border-white/5 pb-2">
                        <span class="text-xs font-bold text-rose-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-scale-balanced"></i> 3. <?= htmlspecialchars(__t('admin.settings.official_bk', 'Koordinator Bimbingan Konseling (BK)')) ?>
                        </span>
                        <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('admin.settings.official_bk_used', 'Digunakan pada: Surat Panggilan Orang Tua, SP 1/2/3, SK DO')) ?></span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.full_name_degree', 'Nama Lengkap & Gelar')) ?> *</label>
                            <input type="text" name="bk_coordinator_name" required value="<?= htmlspecialchars($school_info['bk_coordinator_name'] ?? 'Ahmad Rizky, S.Psi., M.Pd') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-rose-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.bk_nip', 'NIP Koordinator BK')) ?></label>
                            <input type="text" name="bk_coordinator_nip" value="<?= htmlspecialchars($school_info['bk_coordinator_nip'] ?? '19850612 201001 1 018') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-rose-500 focus:outline-none font-mono">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.position_title', 'Sebutan Jabatan')) ?></label>
                            <input type="text" name="bk_coordinator_title" value="<?= htmlspecialchars($school_info['bk_coordinator_title'] ?? 'Koordinator Bimbingan Konseling') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-rose-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="mt-3 pt-3 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.settings.current_signature', 'TTD Saat Ini')) ?>:</span>
                            <div class="h-10 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center">
                                <img src="../../<?= ltrim($school_info['bk_coordinator_signature_image'] ?? 'uploads/signatures/default_bk_ttd.svg', '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.sig_alt_bk', 'TTD BK'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                            </div>
                            <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='bk_coordinator_signature_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_bk', 'Kembalikan tanda tangan BK ke grafis SVG bawaan?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                    class="text-[11px] text-rose-400 hover:text-rose-300 inline-flex items-center gap-1 cursor-pointer">
                                <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset', 'Reset')) ?>
                            </button>
                        </div>
                        <div>
                            <label class="text-[11px] text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.settings.change_signature_file', 'Ganti Berkas TTD (Scan PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="bk_coordinator_signature_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                                    class="text-xs text-slate-300 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-rose-600 file:text-white hover:file:bg-rose-500 cursor-pointer">
                        </div>
                    </div>
                </div>

                <!-- 4. Bendahara Sekolah & Keuangan -->
                <div class="p-4 rounded-2xl bg-slate-950/50 border border-white/10">
                    <div class="flex items-center justify-between mb-3 border-b border-white/5 pb-2">
                        <span class="text-xs font-bold text-emerald-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-wallet"></i> 4. <?= htmlspecialchars(__t('admin.settings.official_treasurer', 'Bendahara Sekolah / Keuangan')) ?>
                        </span>
                        <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('admin.settings.official_treasurer_used', 'Digunakan pada: Slip Gaji Guru, Kuitansi SPP, Laporan BKU')) ?></span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.treasurer_name', 'Nama Bendahara')) ?> *</label>
                            <input type="text" name="treasurer_name" required value="<?= htmlspecialchars($school_info['treasurer_name'] ?? 'Dewi Lestari, S.E') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-emerald-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.treasurer_nip', 'NIP Bendahara')) ?></label>
                            <input type="text" name="treasurer_nip" value="<?= htmlspecialchars($school_info['treasurer_nip'] ?? '19880920 201201 2 015') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-emerald-500 focus:outline-none font-mono">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.position_title', 'Sebutan Jabatan')) ?></label>
                            <input type="text" name="treasurer_title" value="<?= htmlspecialchars($school_info['treasurer_title'] ?? 'Bendahara Sekolah') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-emerald-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="mt-3 pt-3 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.settings.current_signature', 'TTD Saat Ini')) ?>:</span>
                            <div class="h-10 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center">
                                <img src="../../<?= ltrim($school_info['treasurer_signature_image'] ?? 'uploads/signatures/default_tu_ttd.svg', '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.sig_alt_treasurer', 'TTD Bendahara'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                            </div>
                            <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='treasurer_signature_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_treasurer', 'Kembalikan tanda tangan Bendahara ke grafis SVG bawaan?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                    class="text-[11px] text-emerald-400 hover:text-emerald-300 inline-flex items-center gap-1 cursor-pointer">
                                <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset', 'Reset')) ?>
                            </button>
                        </div>
                        <div>
                            <label class="text-[11px] text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.settings.change_signature_file', 'Ganti Berkas TTD (Scan PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="treasurer_signature_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                                    class="text-xs text-slate-300 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-emerald-600 file:text-white hover:file:bg-emerald-500 cursor-pointer">
                        </div>
                    </div>
                </div>

                <!-- 5. Waka Bidang Kurikulum -->
                <div class="p-4 rounded-2xl bg-slate-950/50 border border-white/10">
                    <div class="flex items-center justify-between mb-3 border-b border-white/5 pb-2">
                        <span class="text-xs font-bold text-purple-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-book-open-reader"></i> 5. <?= htmlspecialchars(__t('admin.settings.official_curriculum', 'Waka Bidang Kurikulum')) ?>
                        </span>
                        <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('admin.settings.official_curriculum_used', 'Digunakan pada: Jadwal Pelajaran, Dokumen Ujian, Leger Nilai')) ?></span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.curriculum_head_name', 'Nama Waka Kurikulum')) ?> *</label>
                            <input type="text" name="curriculum_head_name" required value="<?= htmlspecialchars($school_info['curriculum_head_name'] ?? 'Muhammad Fauzi, M.Pd') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.curriculum_head_nip', 'NIP Waka Kurikulum')) ?></label>
                            <input type="text" name="curriculum_head_nip" value="<?= htmlspecialchars($school_info['curriculum_head_nip'] ?? '19820311 200801 1 012') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-purple-500 focus:outline-none font-mono">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.position_title', 'Sebutan Jabatan')) ?></label>
                            <input type="text" name="curriculum_head_title" value="<?= htmlspecialchars($school_info['curriculum_head_title'] ?? 'Waka Bidang Kurikulum') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-purple-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="mt-3 pt-3 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.settings.current_signature', 'TTD Saat Ini')) ?>:</span>
                            <div class="h-10 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center">
                                <img src="../../<?= ltrim($school_info['curriculum_head_signature_image'] ?? 'uploads/signatures/default_headmaster_ttd.svg', '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.sig_alt_curriculum', 'TTD Kurikulum'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                            </div>
                            <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='curriculum_head_signature_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_curriculum', 'Kembalikan tanda tangan Waka Kurikulum ke grafis SVG bawaan?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                    class="text-[11px] text-purple-400 hover:text-purple-300 inline-flex items-center gap-1 cursor-pointer">
                                <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset', 'Reset')) ?>
                            </button>
                        </div>
                        <div>
                            <label class="text-[11px] text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.settings.change_signature_file', 'Ganti Berkas TTD (Scan PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="curriculum_head_signature_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                                    class="text-xs text-slate-300 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-purple-600 file:text-white hover:file:bg-purple-500 cursor-pointer">
                        </div>
                    </div>
                </div>

                <!-- 6. Kepala Perpustakaan Sekolah -->
                <div class="p-4 rounded-2xl bg-slate-950/50 border border-white/10">
                    <div class="flex items-center justify-between mb-3 border-b border-white/5 pb-2">
                        <span class="text-xs font-bold text-teal-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-book-bookmark"></i> 6. <?= htmlspecialchars(__t('admin.settings.official_library', 'Kepala Perpustakaan Sekolah')) ?>
                        </span>
                        <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('admin.settings.official_library_used', 'Digunakan pada: Surat Bebas Perpustakaan, Kartu Anggota')) ?></span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.library_head_name', 'Nama Kepala Perpustakaan')) ?> *</label>
                            <input type="text" name="library_head_name" required value="<?= htmlspecialchars($school_info['library_head_name'] ?? 'Dra. Hj. Nurul Hidayati, M.Pd') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.library_head_nip', 'NIP Kepala Perpustakaan')) ?></label>
                            <input type="text" name="library_head_nip" value="<?= htmlspecialchars($school_info['library_head_nip'] ?? '19780512 200501 2 006') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none font-mono">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-400 mb-1"><?= htmlspecialchars(__t('admin.settings.position_title', 'Sebutan Jabatan')) ?></label>
                            <input type="text" name="library_head_title" value="<?= htmlspecialchars($school_info['library_head_title'] ?? 'Kepala Perpustakaan Sekolah') ?>" 
                                    class="w-full rounded-xl border border-white/10 bg-slate-900 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none">
                        </div>
                    </div>
                    <div class="mt-3 pt-3 border-t border-white/5 flex flex-col sm:flex-row items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.settings.current_signature', 'TTD Saat Ini')) ?>:</span>
                            <div class="h-10 w-28 bg-white/5 border border-white/10 rounded-lg p-1 flex items-center justify-center">
                                <img src="../../<?= ltrim($school_info['library_head_signature_image'] ?? 'uploads/signatures/default_library_ttd.svg', '/') ?>" alt="<?= htmlspecialchars(__t('admin.settings.sig_alt_library', 'TTD Perpustakaan'), ENT_QUOTES, 'UTF-8') ?>" class="max-h-full max-w-full object-contain">
                            </div>
                            <button type="submit" formnovalidate onclick="document.getElementById('formActionField').value='reset_signature'; document.getElementById('resetTargetKey').value='library_head_signature_image'; return confirm(<?= htmlspecialchars(json_encode(__t('admin.settings.confirm_reset_library', 'Kembalikan tanda tangan Kepala Perpustakaan ke grafis SVG bawaan?')), ENT_QUOTES, 'UTF-8') ?>);" 
                                    class="text-[11px] text-teal-400 hover:text-teal-300 inline-flex items-center gap-1 cursor-pointer">
                                <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('admin.settings.reset', 'Reset')) ?>
                            </button>
                        </div>
                        <div>
                            <label class="text-[11px] text-slate-400 block mb-1"><?= htmlspecialchars(__t('admin.settings.change_signature_file', 'Ganti Berkas TTD (Scan PNG/SVG Transparan)')) ?>:</label>
                            <input type="file" name="library_head_signature_file" accept=".png,.svg,.jpg,.jpeg,.webp" 
                                    class="text-xs text-slate-300 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-teal-600 file:text-white hover:file:bg-teal-500 cursor-pointer">
                        </div>
                    </div>
                </div>

            </div>

            <!-- Preview Langsung Hasil TTD Dokumen -->
            <div class="mt-6 p-4 rounded-2xl bg-white text-slate-900 border border-white/20 shadow-lg">
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-2">
                    <i class="fa-solid fa-eye text-blue-600 mr-1"></i> <?= htmlspecialchars(__t('admin.settings.signature_preview', 'Pratinjau Tampilan Tanda Tangan pada Lembar Cetak Dokumen')) ?>:
                </span>
                <div class="border-t border-dashed border-slate-300 pt-3 flex justify-end">
                    <?= renderOfficialSignatureHtml($pdo, 'headmaster', ['doc_type' => 'SURAT_KETERANGAN', 'doc_num' => '421.3 / SAMPLE / ' . date('Y')]) ?>
                </div>
            </div>

        </div>

        <!-- 9. LOGIN GOOGLE SSO (OAuth) -->
        <div class="pt-6 border-t border-white/10">
            <?php
            $googleClientIdSet = trim(getSetting($pdo, 'google_sso_client_id', $_ENV['GOOGLE_CLIENT_ID'] ?? ''));
            $googleClientSecretSet = trim(getSetting($pdo, 'google_sso_client_secret', $_ENV['GOOGLE_CLIENT_SECRET'] ?? ''));
            $googleSsoConfigured = $googleClientIdSet !== '' && $googleClientSecretSet !== '';
            $googleScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $googleHost = function_exists('getSafeHttpHost') ? getSafeHttpHost() : ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $googleScriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/dashboard/admin/settings.php'));
            $googleRootPath = rtrim(dirname(dirname($googleScriptDir)), '/');
            $googleRedirectUri = $googleScheme . '://' . $googleHost . $googleRootPath . '/auth/google_callback.php';
            ?>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-white/10 pb-3 mb-4">
                <h3 class="text-sm font-bold uppercase tracking-wider text-rose-400 flex items-center gap-2">
                    <i class="fa-brands fa-google"></i> 9. <?= htmlspecialchars(__t('admin.settings.sso_section', 'Login SSO (Google & Microsoft OAuth)')) ?>
                </h3>
                <?php if ($googleSsoConfigured): ?>
                    <span class="rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.settings.sso_configured', 'Terkonfigurasi — tombol Google aktif di halaman login')) ?></span>
                <?php else: ?>
                    <span class="rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"><?= htmlspecialchars(__t('admin.settings.sso_not_configured', 'Belum Dikonfigurasi — tombol Google nonaktif di halaman login')) ?></span>
                <?php endif; ?>
            </div>
            <div class="rounded-xl border border-white/10 bg-slate-950/60 p-3.5 text-xs text-slate-400 space-y-1 mb-4">
                <p>1. <?= htmlspecialchars(__t('admin.settings.sso_open', 'Buka')) ?> <a class="text-blue-400 underline" href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console &rarr; Credentials</a>, <?= htmlspecialchars(__t('admin.settings.sso_create', 'buat')) ?> <strong>OAuth client ID</strong> <?= htmlspecialchars(__t('admin.settings.sso_type', 'tipe')) ?> <em>Web application</em>.</p>
                <p>2. <?= htmlspecialchars(__t('admin.settings.sso_add', 'Tambahkan')) ?> <strong>Authorized redirect URI</strong> <?= htmlspecialchars(__t('admin.settings.sso_exact', 'berikut persis sama:')) ?> <code class="text-rose-300 break-all"><?= htmlspecialchars($googleRedirectUri) ?></code></p>
                <p>3. <?= htmlspecialchars(__t('admin.settings.sso_fill', 'Isi Client ID & Client Secret di bawah (atau env server')) ?> <code>GOOGLE_CLIENT_ID</code> / <code>GOOGLE_CLIENT_SECRET</code>). <?= htmlspecialchars(__t('admin.settings.sso_guide', 'Panduan lengkap ada di menu')) ?> <em><?= htmlspecialchars(__t('admin.settings.sso_guide_menu', 'Pengaturan API Luar &rarr; Panduan Konfigurasi Integrasi')) ?></em>.</p>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Google Client ID</label>
                    <input type="text" name="google_sso_client_id" value="<?= htmlspecialchars($googleClientIdSet) ?>" placeholder="xxxx.apps.googleusercontent.com" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-rose-500 focus:outline-none font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Google Client Secret</label>
                    <input type="password" name="google_sso_client_secret" value="<?= htmlspecialchars($googleClientSecretSet) ?>" placeholder="GOCSPX-..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-rose-500 focus:outline-none font-mono">
                </div>
            </div>

            <?php
            $msClientIdSet = trim(getSetting($pdo, 'microsoft_sso_client_id', $_ENV['MICROSOFT_CLIENT_ID'] ?? ''));
            $msClientSecretSet = trim(getSetting($pdo, 'microsoft_sso_client_secret', $_ENV['MICROSOFT_CLIENT_SECRET'] ?? ''));
            $msConfigured = $msClientIdSet !== '' && $msClientSecretSet !== '';
            $msRedirectUri = $googleScheme . '://' . $googleHost . $googleRootPath . '/auth/microsoft_callback.php';
            ?>
            <div class="mt-6 pt-4 border-t border-white/10">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <h4 class="text-xs font-bold uppercase tracking-wider text-sky-400 flex items-center gap-2"><i class="fa-brands fa-microsoft"></i> Microsoft Entra ID (Office 365)</h4>
                    <?php if ($msConfigured): ?>
                        <span class="rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.settings.configured', 'Terkonfigurasi')) ?></span>
                    <?php else: ?>
                        <span class="rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"><?= htmlspecialchars(__t('admin.settings.not_configured', 'Belum Dikonfigurasi')) ?></span>
                    <?php endif; ?>
                </div>
                <p class="text-xs text-slate-400 mb-3">
                    <?= htmlspecialchars(__t('admin.settings.ms_create', 'Buat App Registration di')) ?> <a class="text-blue-400 underline" href="https://entra.microsoft.com" target="_blank" rel="noopener">Microsoft Entra admin center</a> &rarr; App registrations, <?= htmlspecialchars(__t('admin.settings.ms_add', 'tambahkan')) ?> <strong>Redirect URI</strong> (Web):
                    <code class="text-rose-300 break-all"><?= htmlspecialchars($msRedirectUri) ?></code>
                </p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5">Microsoft Application (Client) ID</label>
                        <input type="text" name="microsoft_sso_client_id" value="<?= htmlspecialchars($msClientIdSet) ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-sky-500 focus:outline-none font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-slate-300 mb-1.5">Microsoft Client Secret (Value)</label>
                        <input type="password" name="microsoft_sso_client_secret" value="<?= htmlspecialchars($msClientSecretSet) ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.ms_secret_placeholder', 'Secret value dari Certificates & secrets'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-sky-500 focus:outline-none font-mono">
                    </div>
                </div>
            </div>
        </div>

        <!-- 10. CAPTCHA FORMULIR PUBLIK (Cloudflare Turnstile) -->
        <div class="pt-6 border-t border-white/10">
            <?php
            $captchaConfigured = trim(getSetting($pdo, 'captcha_secret_key', '')) !== '' && trim(getSetting($pdo, 'captcha_site_key', '')) !== '';
            ?>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-white/10 pb-3 mb-4">
                <h3 class="text-sm font-bold uppercase tracking-wider text-teal-400 flex items-center gap-2">
                    <i class="fa-solid fa-shield-halved"></i> 10. <?= htmlspecialchars(__t('admin.settings.captcha_section', 'Captcha Formulir Publik (Cloudflare Turnstile)')) ?>
                </h3>
                <?php if ($captchaConfigured): ?>
                    <span class="rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.settings.captcha_configured', 'Terkonfigurasi — captcha aktif di form publik')) ?></span>
                <?php else: ?>
                    <span class="rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"><?= htmlspecialchars(__t('admin.settings.captcha_not_configured', 'Belum Dikonfigurasi — form tetap dilindungi CSRF + honeypot')) ?></span>
                <?php endif; ?>
            </div>
            <p class="text-xs text-slate-400 mb-4"><?= htmlspecialchars(__t('admin.settings.captcha_desc_1', 'Buat site di')) ?> <a class="text-blue-400 underline" href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener">Cloudflare Dashboard &rarr; Turnstile</a><?= htmlspecialchars(__t('admin.settings.captcha_desc_2', ', tambahkan domain sekolah, lalu isi Site Key & Secret Key berikut. Berlaku untuk formulir kontak, pendaftaran PPDB, dan verifikasi tracer publik.')) ?></p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Site Key</label>
                    <input type="text" name="captcha_site_key" value="<?= htmlspecialchars(getSetting($pdo, 'captcha_site_key', '')) ?>" placeholder="0x4AAAA..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-teal-500 focus:outline-none font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Secret Key</label>
                    <input type="password" name="captcha_secret_key" value="<?= htmlspecialchars(getSetting($pdo, 'captcha_secret_key', '')) ?>" placeholder="0x4AAAA..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-teal-500 focus:outline-none font-mono">
                </div>
            </div>
        </div>

        <!-- 11. WEB PUSH (VAPID) -->
        <div class="pt-6 border-t border-white/10">
            <?php $webPushReady = function_exists('isWebPushConfigured') && isWebPushConfigured($pdo); ?>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-white/10 pb-3 mb-4">
                <h3 class="text-sm font-bold uppercase tracking-wider text-cyan-400 flex items-center gap-2">
                    <i class="fa-solid fa-bell"></i> 11. <?= htmlspecialchars(__t('admin.settings.push_section', 'Web Push Browser (VAPID)')) ?>
                </h3>
                <?php if ($webPushReady): ?>
                    <span class="rounded-md border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-bold text-emerald-300"><?= htmlspecialchars(__t('admin.settings.push_configured', 'Terkonfigurasi — tombol push aktif di header')) ?></span>
                <?php else: ?>
                    <span class="rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"><?= htmlspecialchars(__t('admin.settings.push_not_configured', 'Belum Dikonfigurasi / library web-push belum terpasang')) ?></span>
                <?php endif; ?>
            </div>
            <p class="text-xs text-slate-400 mb-4">
                <?= htmlspecialchars(__t('admin.settings.push_desc_1', 'Isi kunci di sini agar dapat dikelola dari panel. Env server')) ?> <code>VAPID_PUBLIC_KEY</code>/<code>VAPID_PRIVATE_KEY</code>/<code>VAPID_SUBJECT</code> <?= htmlspecialchars(__t('admin.settings.push_desc_2', 'tetap didukung sebagai fallback bila kolom dikosongkan.')) ?>
                <?= htmlspecialchars(__t('admin.settings.push_desc_3', 'Klik')) ?> <strong><?= htmlspecialchars(__t('admin.settings.push_generate', 'Generate Kunci VAPID')) ?></strong> <?= htmlspecialchars(__t('admin.settings.push_desc_4', 'untuk membuat pasangan kunci baru otomatis (library web-push harus terpasang). Kunci privat tersimpan di database — hanya administrator yang dapat membukanya.')) ?>
            </p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Public Key</label>
                    <input type="text" name="vapid_public_key" value="<?= htmlspecialchars(getSetting($pdo, 'vapid_public_key', $_ENV['VAPID_PUBLIC_KEY'] ?? '')) ?>" placeholder="BM..." class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-cyan-500 focus:outline-none font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Private Key</label>
                    <input type="password" name="vapid_private_key" value="<?= htmlspecialchars(getSetting($pdo, 'vapid_private_key', $_ENV['VAPID_PRIVATE_KEY'] ?? '')) ?>" placeholder="<?= htmlspecialchars(__t('admin.settings.vapid_private_placeholder', 'kunci privat VAPID'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-cyan-500 focus:outline-none font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1.5">Subject (mailto: alamat email)</label>
                    <input type="text" name="vapid_subject" value="<?= htmlspecialchars(getSetting($pdo, 'vapid_subject', $_ENV['VAPID_SUBJECT'] ?? '')) ?>" placeholder="mailto:info@sekolah.id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm text-white focus:border-cyan-500 focus:outline-none font-mono">
                </div>
            </div>
            <button type="submit" name="generate_vapid" value="1" formnovalidate
                    class="mt-3 rounded-xl border border-cyan-500/30 bg-cyan-500/10 px-4 py-2 text-xs font-bold text-cyan-200 hover:bg-cyan-500/20 transition cursor-pointer inline-flex items-center gap-2">
                <i class="fa-solid fa-key"></i> <?= htmlspecialchars(__t('admin.settings.generate_vapid', 'Generate Kunci VAPID Baru')) ?>
            </button>
        </div>

        <div class="pt-6 border-t border-white/10 flex justify-end">
            <button type="submit" class="rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 px-6 py-2.5 text-sm font-bold text-white shadow-lg shadow-blue-500/25 hover:from-blue-500 hover:to-indigo-500 transition cursor-pointer flex items-center gap-2">
                <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('admin.settings.save_all', 'Simpan Seluruh Pengaturan')) ?>
            </button>
        </div>
    </form>
</div>

<!-- Card Promosi Integrasi API Luar -->
<div class="max-w-3xl mt-6 rounded-3xl border border-cyan-500/20 bg-gradient-to-r from-slate-900/90 via-slate-900/60 to-cyan-950/30 p-6 shadow-xl backdrop-blur">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div class="flex items-start gap-3.5">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-cyan-500/10 text-cyan-400 border border-cyan-500/20 text-xl shadow-inner">
                <i class="fa-solid fa-cloud-arrow-up"></i>
            </div>
            <div>
                <h3 class="text-sm font-bold text-white tracking-tight flex items-center gap-2">
                    <?= htmlspecialchars(__t('admin.settings.api_promo_title', 'Pusat Pengaturan Integrasi API Luar')) ?>
                    <span class="rounded-md bg-emerald-500/10 px-2 py-0.5 text-[10px] font-semibold text-emerald-400 border border-emerald-500/20">Auto-Save DB</span>
                </h3>
                <p class="text-xs text-slate-300 mt-1">
                    <?= htmlspecialchars(__t('admin.settings.api_promo_desc', 'Kelola endpoint eksternal, kunci API (WhatsApp, Midtrans, Email/SendGrid, Open-Meteo), serta pengujian koneksi live langsung ke server. Panduan langkah demi langkah tersedia di halaman tersebut.')) ?>
                </p>
            </div>
        </div>
        <a href="external_apis.php" class="shrink-0 rounded-xl bg-cyan-600 hover:bg-cyan-500 text-slate-950 font-bold px-4 py-2.5 text-xs transition flex items-center gap-2 shadow-lg shadow-cyan-600/20">
            <i class="fa-solid fa-sliders"></i> <?= htmlspecialchars(__t('admin.settings.open_api_settings', 'Buka Pengaturan API')) ?>
        </a>
    </div>
</div>

<script>
function detectCurrentLocation() {
    const info = document.getElementById('gps-status-info');
    const text = document.getElementById('gps-status-text');
    info.classList.remove('hidden');
    text.innerText = <?= json_encode(__t('admin.settings.js_gps_access', 'Mengakses satelit GPS browser... Mohon izinkan akses lokasi.')) ?>;

    if (!navigator.geolocation) {
        text.innerText = <?= json_encode(__t('admin.settings.js_geolocation_unsupported', 'Perangkat / browser Anda tidak mendukung Geolocation API.')) ?>;
        return;
    }

    navigator.geolocation.getCurrentPosition(
        (pos) => {
            const lat = pos.coords.latitude.toFixed(6);
            const lng = pos.coords.longitude.toFixed(6);
            document.getElementById('school_latitude').value = lat;
            document.getElementById('school_longitude').value = lng;
            text.innerHTML = <?= json_encode(__t('admin.settings.js_location_found', 'Berhasil mendeteksi lokasi saat ini')) ?> + `: <strong>${lat}, ${lng}</strong> (` + <?= json_encode(__t('admin.settings.js_accuracy', 'Akurasi')) ?> + `: ±${Math.round(pos.coords.accuracy)}m)`;
        },
        (err) => {
            text.innerText = <?= json_encode(__t('admin.settings.js_location_error', 'Gagal mengambil koordinat')) ?> + ': ' + err.message + <?= json_encode(__t('admin.settings.js_location_error_hint', '. Pastikan GPS dan izin lokasi aktif.')) ?>;
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
    );
}
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
