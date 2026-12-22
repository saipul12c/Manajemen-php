<?php
/**
 * Helper Kemitraan Kantin (role mitra_kantin).
 *
 * Alur:
 * 1. Pemohon/mitra mengisi formulir kualifikasi (tanpa akun).
 * 2. Administrator/Staf meninjau: setujui (akun dibuat otomatis + surat izin)
 *    atau tolak dengan catatan.
 * 3. Penolakan dapat dibanding maksimal 3 kali. Jika ketiga banding ditolak,
 *    pengajuan berstatus final dan akun tidak dapat dibuat.
 */

function kantinPartnerQuestions(): array
{
    return [
        'products' => ['label' => 'Produk apa saja yang akan dijual?', 'type' => 'textarea', 'required' => true],
        'hygiene' => [
            'label' => 'Apakah produk memenuhi standar higiene & keamanan pangan?',
            'type' => 'select',
            'options' => ['ya' => 'Ya, bersertifikat', 'sebagian' => 'Sebagian', 'tidak' => 'Belum'],
            'required' => true,
        ],
        'experience' => ['label' => 'Pengalaman mengelola kantin / koperasi / usaha', 'type' => 'text', 'required' => true],
        'workers' => ['label' => 'Jumlah tenaga kerja', 'type' => 'number', 'required' => true],
        'hours' => ['label' => 'Rencana jam operasional', 'type' => 'text', 'required' => true],
        'price_range' => ['label' => 'Kisaran harga produk', 'type' => 'text', 'required' => true],
        'health_commitment' => ['label' => 'Bersedia menjaga kebersihan dan tidak menjual rokok/produk berbahaya', 'type' => 'checkbox', 'required' => true],
        'regulation_commitment' => ['label' => 'Bersedia mematuhi peraturan pemerintah, ketentuan sekolah, dan UUD 1945', 'type' => 'checkbox', 'required' => true],
    ];
}

function kantinPartnerStatusLabel(string $status): string
{
    $labels = [
        'pending' => 'Menunggu Verifikasi',
        'approved' => 'Disetujui',
        'rejected' => 'Ditolak - dapat mengajukan banding',
        'appealing' => 'Banding sedang ditinjau',
        'exhausted' => 'Ditolak final - tidak dapat membuat akun',
    ];
    return $labels[$status] ?? ucfirst($status);
}

function kantinPartnerStatusBadge(string $status): string
{
    return [
        'pending' => 'bg-amber-500/15 text-amber-300 border-amber-500/30',
        'approved' => 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
        'rejected' => 'bg-rose-500/15 text-rose-300 border-rose-500/30',
        'appealing' => 'bg-sky-500/15 text-sky-300 border-sky-500/30',
        'exhausted' => 'bg-slate-500/15 text-slate-300 border-slate-500/30',
    ][$status] ?? 'bg-slate-500/15 text-slate-300 border-slate-500/30';
}

/**
 * Pemohon masih boleh banding (maksimal 3 kali, tidak ada banding yang menunggu).
 */
function kantinPartnerCanAppeal(array $partner): bool
{
    return ($partner['status'] ?? '') === 'rejected' && (int)($partner['appeal_count'] ?? 0) < 3;
}

function kantinPartnerAppealRemaining(array $partner): int
{
    return max(0, 3 - (int)($partner['appeal_count'] ?? 0));
}

/**
 * Validasi formulir pengajuan kemitraan.
 *
 * @return array{ok: bool, errors: array<string, string>, clean: array, answers: array}
 */
function kantinPartnerValidateApplication(array $input): array
{
    $text = static function ($value): string {
        return is_scalar($value) ? trim((string)$value) : '';
    };

    $errors = [];
    $clean = [
        'applicant_name' => $text($input['applicant_name'] ?? ''),
        'applicant_email' => strtolower($text($input['applicant_email'] ?? '')),
        'applicant_phone' => $text($input['applicant_phone'] ?? ''),
        'identity_no' => preg_replace('/\D/', '', $text($input['identity_no'] ?? '')),
        'business_name' => $text($input['business_name'] ?? ''),
        'business_type' => $text($input['business_type'] ?? ''),
        'business_address' => $text($input['business_address'] ?? ''),
        'document_url' => $text($input['document_url'] ?? ''),
    ];

    if ($clean['applicant_name'] === '') {
        $errors['applicant_name'] = 'Nama pemohon wajib diisi.';
    }
    if (!filter_var($clean['applicant_email'], FILTER_VALIDATE_EMAIL) || strlen($clean['applicant_email']) > 100) {
        $errors['applicant_email'] = 'Email tidak valid atau terlalu panjang (maksimal 100 karakter).';
    }
    if (!preg_match('/^[0-9+\-\s]{8,20}$/', $clean['applicant_phone'])) {
        $errors['applicant_phone'] = 'Nomor telepon tidak valid.';
    }
    if ($clean['identity_no'] !== '' && strlen($clean['identity_no']) !== 16) {
        $errors['identity_no'] = 'NIK harus 16 digit.';
    }
    if ($clean['business_name'] === '') {
        $errors['business_name'] = 'Nama usaha wajib diisi.';
    }
    if ($clean['business_address'] === '') {
        $errors['business_address'] = 'Alamat usaha wajib diisi.';
    }
    if ($clean['document_url'] !== '' && (!filter_var($clean['document_url'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $clean['document_url']))) {
        $errors['document_url'] = 'Tautan dokumen pendukung harus berupa URL http(s) yang valid.';
    }

    $answersInput = is_array($input['answers'] ?? null) ? $input['answers'] : [];
    $answers = [];
    foreach (kantinPartnerQuestions() as $key => $question) {
        $raw = $answersInput[$key] ?? null;
        if ($question['type'] === 'checkbox') {
            $answers[$key] = ($raw === '1' || $raw === 'on' || $raw === true) ? '1' : '0';
            if ($question['required'] && $answers[$key] !== '1') {
                $errors['answers_' . $key] = 'Pernyataan ini wajib disetujui.';
            }
        } else {
            $value = $text($raw);
            if ($question['type'] === 'select' && $value !== '' && !isset($question['options'][$value])) {
                $value = '';
            }
            $answers[$key] = $value;
            if ($question['required'] && $value === '') {
                $errors['answers_' . $key] = 'Pertanyaan ini wajib dijawab.';
            } elseif ($question['type'] === 'number' && $value !== '' && (!is_numeric($value) || (float)$value < 0)) {
                $errors['answers_' . $key] = 'Isian harus berupa angka yang valid.';
            }
        }
    }

    if (($input['consent'] ?? '') !== '1') {
        $errors['consent'] = 'Pernyataan kebenaran data dan persetujuan wajib dicentang.';
    }

    return ['ok' => !$errors, 'errors' => $errors, 'clean' => $clean, 'answers' => $answers];
}

/**
 * Ajukan aplikasi kemitraan baru. Satu email hanya boleh punya satu pengajuan aktif.
 *
 * @return array{ok: bool, message: string, code: string, id: int}
 */
function kantinPartnerSubmitApplication(PDO $pdo, array $clean, array $answers): array
{
    $fail = static fn(string $message): array => ['ok' => false, 'message' => $message, 'code' => '', 'id' => 0];

    $stmt = $pdo->prepare("SELECT status FROM kantin_partners WHERE LOWER(applicant_email) = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([strtolower((string)$clean['applicant_email'])]);
    $existingStatus = $stmt->fetchColumn();
    if ($existingStatus !== false) {
        if ($existingStatus === 'exhausted') {
            return $fail('Pengajuan dengan email ini sudah ditolak final setelah 3 kali banding sehingga tidak dapat membuat akun baru.');
        }
        return $fail('Email ini sudah memiliki pengajuan kemitraan (' . kantinPartnerStatusLabel((string)$existingStatus) . '). Silakan cek status pengajuan Anda.');
    }

    $stmtUser = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmtUser->execute([$clean['applicant_email']]);
    if ($stmtUser->fetchColumn()) {
        return $fail('Email ini sudah terdaftar sebagai pengguna sistem. Gunakan email lain atau masuk ke akun Anda.');
    }

    $code = 'MKT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $pdo->prepare("INSERT INTO kantin_partners (application_code, applicant_name, applicant_email, applicant_phone, identity_no, business_name, business_type, business_address, document_url, answers_json, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')")
        ->execute([
            $code,
            $clean['applicant_name'],
            $clean['applicant_email'],
            $clean['applicant_phone'],
            $clean['identity_no'] !== '' ? $clean['identity_no'] : null,
            $clean['business_name'],
            $clean['business_type'] !== '' ? $clean['business_type'] : null,
            $clean['business_address'],
            $clean['document_url'] !== '' ? $clean['document_url'] : null,
            json_encode($answers, JSON_UNESCAPED_UNICODE),
        ]);

    return ['ok' => true, 'message' => 'Pengajuan kemitraan berhasil dikirim.', 'code' => $code, 'id' => (int)$pdo->lastInsertId()];
}

function kantinPartnerFindByCodeAndEmail(PDO $pdo, string $code, string $email): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM kantin_partners WHERE application_code = ? AND LOWER(applicant_email) = ? LIMIT 1");
    $stmt->execute([trim($code), strtolower(trim($email))]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function kantinPartnerAppeals(PDO $pdo, int $partnerId): array
{
    $stmt = $pdo->prepare("SELECT a.*, u.name AS decided_by_name FROM kantin_partner_appeals a LEFT JOIN users u ON u.id = a.decided_by WHERE a.partner_id = ? ORDER BY a.appeal_no ASC");
    $stmt->execute([$partnerId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return array{ok: bool, message: string}
 */
function kantinPartnerSubmitAppeal(PDO $pdo, string $code, string $email, string $reason): array
{
    $reason = trim($reason);
    if ($reason === '') {
        return ['ok' => false, 'message' => 'Alasan banding wajib diisi.'];
    }

    $partner = kantinPartnerFindByCodeAndEmail($pdo, $code, $email);
    if (!$partner) {
        return ['ok' => false, 'message' => 'Kode pengajuan dan email tidak cocok.'];
    }
    if (!kantinPartnerCanAppeal($partner)) {
        return ['ok' => false, 'message' => 'Pengajuan ini tidak dapat dibanding saat ini (maksimal 3 kali banding).'];
    }

    $appealNo = (int)$partner['appeal_count'] + 1;
    try {
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO kantin_partner_appeals (partner_id, appeal_no, reason) VALUES (?, ?, ?)")
            ->execute([(int)$partner['id'], $appealNo, $reason]);
        $pdo->prepare("UPDATE kantin_partners SET status = 'appealing', appeal_count = ? WHERE id = ?")
            ->execute([$appealNo, (int)$partner['id']]);
        $pdo->commit();
        return ['ok' => true, 'message' => "Banding ke-{$appealNo} berhasil dikirim dan akan ditinjau panitia."];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'message' => 'Banding gagal dikirim. Silakan coba lagi.'];
    }
}

function kantinPartnerPermitNumber(int $partnerId, ?int $now = null): string
{
    return sprintf('421.4/%d/IZIN-KANTIN/%d', $partnerId, (int)date('Y', $now ?? time()));
}

/**
 * Setujui pengajuan: buat akun mitra_kantin otomatis + terbitkan surat izin.
 *
 * @return array{ok: bool, message: string, temp_password: ?string}
 */
function kantinPartnerApprove(PDO $pdo, int $partnerId, int $deciderId, string $note = ''): array
{
    $fail = static fn(string $message): array => ['ok' => false, 'message' => $message, 'temp_password' => null];

    $stmt = $pdo->prepare("SELECT * FROM kantin_partners WHERE id = ? LIMIT 1");
    $stmt->execute([$partnerId]);
    $partner = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$partner) {
        return $fail('Pengajuan tidak ditemukan.');
    }
    if ($partner['status'] === 'approved') {
        return $fail('Pengajuan ini sudah disetujui.');
    }
    if ($partner['status'] === 'exhausted') {
        return $fail('Pengajuan ini sudah ditolak final dan tidak dapat disetujui.');
    }

    $stmtEmail = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmtEmail->execute([$partner['applicant_email']]);
    if ($stmtEmail->fetchColumn()) {
        return $fail('Email pemohon sudah terdaftar sebagai pengguna. Selesaikan konflik akun terlebih dahulu.');
    }

    $tempPassword = bin2hex(random_bytes(4));
    try {
        $pdo->beginTransaction();

        // users.name dibatasi 100 karakter, sedangkan business_name sampai 150.
        $accountName = mb_substr((string)$partner['business_name'], 0, 100);
        $pdo->prepare("INSERT INTO users (name, email, password, role, status, phone) VALUES (?, ?, ?, 'mitra_kantin', 'aktif', ?)")
            ->execute([
                $accountName,
                $partner['applicant_email'],
                password_hash($tempPassword, PASSWORD_DEFAULT),
                $partner['applicant_phone'],
            ]);
        $newUserId = (int)$pdo->lastInsertId();

        $issuedAt = date('Y-m-d H:i:s');
        $permitNumber = kantinPartnerPermitNumber($partnerId);
        $permitCode = bin2hex(random_bytes(12));

        $pdo->prepare("UPDATE kantin_partners SET status = 'approved', user_id = ?, decision_note = ?, decided_by = ?, decided_at = ?, permit_number = ?, permit_code = ?, permit_issued_at = ?, permit_valid_until = ? WHERE id = ?")
            ->execute([
                $newUserId,
                $note !== '' ? $note : null,
                $deciderId,
                $issuedAt,
                $permitNumber,
                $permitCode,
                $issuedAt,
                date('Y-m-d', strtotime('+1 year')),
                $partnerId,
            ]);

        // Banding yang masih menunggu ikut diputuskan sebagai disetujui.
        $pdo->prepare("UPDATE kantin_partner_appeals SET status = 'approved', decision_note = ?, decided_by = ?, decided_at = ? WHERE partner_id = ? AND status = 'pending'")
            ->execute([$note !== '' ? $note : 'Disetujui bersama pengajuan utama.', $deciderId, $issuedAt, $partnerId]);

        $pdo->commit();
        return ['ok' => true, 'message' => 'Pengajuan disetujui. Akun mitra dibuat dengan email ' . $partner['applicant_email'] . '.', 'temp_password' => $tempPassword];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Kantin partner approve failed: ' . $e->getMessage());
        return $fail('Persetujuan gagal diproses.');
    }
}

/**
 * Tolak pengajuan atau banding. Banding ke-3 yang ditolak membuat status final.
 *
 * @return array{ok: bool, message: string}
 */
function kantinPartnerReject(PDO $pdo, int $partnerId, int $deciderId, string $note, ?int $appealId = null): array
{
    $note = trim($note);
    if ($note === '') {
        return ['ok' => false, 'message' => 'Catatan alasan penolakan wajib diisi.'];
    }

    $stmt = $pdo->prepare("SELECT * FROM kantin_partners WHERE id = ? LIMIT 1");
    $stmt->execute([$partnerId]);
    $partner = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$partner) {
        return ['ok' => false, 'message' => 'Pengajuan tidak ditemukan.'];
    }
    if ($partner['status'] === 'approved') {
        return ['ok' => false, 'message' => 'Pengajuan ini sudah disetujui.'];
    }

    $decidedAt = date('Y-m-d H:i:s');
    if ($appealId !== null) {
        $stmtA = $pdo->prepare("SELECT * FROM kantin_partner_appeals WHERE id = ? AND partner_id = ? AND status = 'pending' LIMIT 1");
        $stmtA->execute([$appealId, $partnerId]);
        $appeal = $stmtA->fetch(PDO::FETCH_ASSOC);
        if (!$appeal) {
            return ['ok' => false, 'message' => 'Banding tidak ditemukan atau sudah diputuskan.'];
        }

        $newStatus = ((int)$appeal['appeal_no'] >= 3) ? 'exhausted' : 'rejected';
        $stmtUpdateAppeal = $pdo->prepare("UPDATE kantin_partner_appeals SET status = 'rejected', decision_note = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $stmtUpdateAppeal->execute([$note, $deciderId, $decidedAt, $appealId]);
        if ($stmtUpdateAppeal->rowCount() === 0) {
            return ['ok' => false, 'message' => 'Banding sudah diputuskan oleh pengguna lain.'];
        }
        $pdo->prepare("UPDATE kantin_partners SET status = ?, decision_note = ?, decided_by = ?, decided_at = ? WHERE id = ?")
            ->execute([$newStatus, $note, $deciderId, $decidedAt, $partnerId]);

        return [
            'ok' => true,
            'message' => $newStatus === 'exhausted'
                ? 'Banding ke-3 ditolak. Pengajuan berstatus final dan akun tidak dapat dibuat.'
                : 'Banding ditolak. Pemohon masih dapat banding ' . (3 - (int)$appeal['appeal_no']) . ' kali lagi.',
        ];
    }

    $pdo->prepare("UPDATE kantin_partners SET status = 'rejected', decision_note = ?, decided_by = ?, decided_at = ? WHERE id = ?")
        ->execute([$note, $deciderId, $decidedAt, $partnerId]);
    return ['ok' => true, 'message' => 'Pengajuan ditolak. Pemohon dapat mengajukan banding maksimal 3 kali.'];
}

/**
 * Notifikasi untuk administrator/staf (in-app/push).
 */
function kantinPartnerNotifyAdmins(PDO $pdo, string $title, string $body): int
{
    if (!function_exists('sendUserNotification')) {
        return 0;
    }
    try {
        $ids = $pdo->query("SELECT id FROM users WHERE role IN ('administrator','staf') AND status = 'aktif'")->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            return 0;
        }
        return sendUserNotification($pdo, array_map('intval', $ids), 'kantin', $title, $body, 'kantin/partners.php');
    } catch (Throwable $e) {
        error_log('Kantin partner admin notification failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Notifikasi untuk akun mitra (mis. saat disetujui/ditolak).
 */
function kantinPartnerNotifyUser(PDO $pdo, int $userId, string $title, string $body): int
{
    if (!function_exists('sendUserNotification') || $userId <= 0) {
        return 0;
    }
    try {
        return sendUserNotification($pdo, [$userId], 'kantin', $title, $body, 'kantin/partner.php');
    } catch (Throwable $e) {
        error_log('Kantin partner user notification failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Upgrade skema kemitraan kantin sekali per instalasi.
 */
function initKantinPartnerTables(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $marker = __DIR__ . '/.kantin_partner_migrated';
    if (file_exists($marker)) {
        $done = true;
        return;
    }

    $statements = [
        "ALTER TABLE `users` MODIFY COLUMN `role` ENUM('administrator','staf','guru','orang_tua','siswa','mitra_kantin') NOT NULL DEFAULT 'siswa'",
        "CREATE TABLE IF NOT EXISTS `kantin_partners` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `application_code` VARCHAR(40) NOT NULL,
            `user_id` INT DEFAULT NULL,
            `applicant_name` VARCHAR(150) NOT NULL,
            `applicant_email` VARCHAR(150) NOT NULL,
            `applicant_phone` VARCHAR(30) NOT NULL,
            `identity_no` VARCHAR(30) DEFAULT NULL,
            `business_name` VARCHAR(150) NOT NULL,
            `business_type` VARCHAR(100) DEFAULT NULL,
            `business_address` TEXT DEFAULT NULL,
            `document_url` VARCHAR(255) DEFAULT NULL,
            `answers_json` LONGTEXT DEFAULT NULL,
            `status` ENUM('pending','approved','rejected','appealing','exhausted') NOT NULL DEFAULT 'pending',
            `appeal_count` INT NOT NULL DEFAULT 0,
            `decision_note` TEXT DEFAULT NULL,
            `decided_by` INT DEFAULT NULL,
            `decided_at` DATETIME DEFAULT NULL,
            `permit_number` VARCHAR(80) DEFAULT NULL,
            `permit_code` VARCHAR(40) DEFAULT NULL,
            `permit_issued_at` DATETIME DEFAULT NULL,
            `permit_valid_until` DATE DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_partner_application_code` (`application_code`),
            UNIQUE KEY `uk_partner_permit_code` (`permit_code`),
            KEY `idx_partner_status` (`status`),
            KEY `idx_partner_email` (`applicant_email`),
            KEY `idx_partner_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `kantin_partner_appeals` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `partner_id` INT NOT NULL,
            `appeal_no` TINYINT NOT NULL,
            `reason` TEXT NOT NULL,
            `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            `decision_note` TEXT DEFAULT NULL,
            `decided_by` INT DEFAULT NULL,
            `decided_at` DATETIME DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_partner_appeal_no` (`partner_id`, `appeal_no`),
            KEY `idx_partner_appeal_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($statements as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // Tabel/kolom sudah ada atau data lama tidak memenuhi constraint.
        }
    }

    try {
        $pdo->query("SELECT 1 FROM `kantin_partners` LIMIT 1");
        $pdo->query("SELECT 1 FROM `kantin_partner_appeals` LIMIT 1");
        $roleColumn = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'role'")->fetch(PDO::FETCH_ASSOC);
        $roleReady = $roleColumn && str_contains((string)($roleColumn['Type'] ?? ''), 'mitra_kantin');
        if ($roleReady) {
            @file_put_contents($marker, date('Y-m-d H:i:s'));
            $done = true;
        }
    } catch (PDOException $e) {
        // Biarkan tanpa marker; percobaan berikutnya mengulang.
    }
}
