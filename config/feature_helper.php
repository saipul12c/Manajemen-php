<?php

if (!function_exists('getOfficialLetterCatalog')) {
    function getOfficialLetterCatalog(): array {
        return [
            'Administrasi Kesiswaan & Akademik' => [
                'Surat Keterangan Aktif Siswa' => 'Keterangan status aktif sesuai data sekolah dan tahun ajaran.',
                'Surat Keterangan Berkelakuan Baik (SKBB)' => 'Keterangan berdasarkan catatan pembinaan sekolah dan peninjauan petugas.',
                'Surat Keterangan Lulus (SKL) Sementara' => 'Keterangan kelulusan sementara sesuai data kelulusan sekolah.',
                'Surat Keterangan Ranking Paralel & Prestasi Siswa' => 'Keterangan capaian/peringkat yang harus diverifikasi petugas sebelum diterbitkan.',
                'Surat Keterangan Bebas Tanggungan Sekolah' => 'Verifikasi administrasi sekolah, perpustakaan, keuangan, dan BK.',
                'Surat Keterangan Pindah / Mutasi Siswa' => 'Keterangan mutasi siswa setelah data dan administrasi ditinjau petugas.',
                'Surat Rekomendasi Usulan Bantuan PIP / KIP' => 'Rekomendasi usulan bantuan PIP/KIP berdasarkan data dan verifikasi sekolah.',
                'Surat Rekomendasi Beasiswa / Prestasi' => 'Rekomendasi sekolah untuk keperluan beasiswa atau kegiatan prestasi.',
                'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)' => 'Keterangan ralat data sesuai dokumen identitas dan dokumen sekolah yang diverifikasi.',
                'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah' => 'Keterangan/rekomendasi berdasarkan data dan bukti yang ditinjau sekolah; bukan penetapan status sosial oleh aplikasi.',
                'Surat Keterangan Domisili Siswa (Data Sekolah)' => 'Keterangan alamat yang tercatat pada data sekolah; bukan pengganti surat domisili dari pemerintah daerah.',
                'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)' => 'Pernyataan penghasilan yang disampaikan orang tua/wali dan harus diverifikasi sebelum diterbitkan.',
            ],
            'Presensi & Kedisiplinan Siswa' => [
                'Surat Izin Dispensasi Acara / Kegiatan' => 'Dispensasi tidak mengikuti pembelajaran untuk keperluan kegiatan yang diverifikasi sekolah.',
                'Surat Izin Sakit Siswa' => 'Izin sakit berdasarkan keterangan pemohon dan lampiran pendukung.',
                'Surat Undangan / Panggilan Orang Tua Murid' => 'Undangan/panggilan orang tua/wali terkait siswa.',
            ],
            'Kepegawaian GTK (Guru & Tenaga Kependidikan)' => [
                'Surat Keterangan Aktif Mengajar Guru' => 'Keterangan tugas mengajar sesuai data kepegawaian dan jadwal yang diverifikasi.',
                'Surat Keterangan Izin / Cuti Pegawai' => 'Keterangan izin/cuti pegawai sesuai persetujuan dan data kepegawaian.',
                'Surat Perintah Tugas (SPT) Guru / Pegawai' => 'Surat tugas resmi untuk guru/pegawai.',
                'Surat Keputusan (SK) Kepala Sekolah' => 'Format draf SK untuk ditinjau dan ditandatangani pejabat berwenang.',
            ],
            'Hubungan Masyarakat & Kedinasan Luar' => [
                'Surat Edaran Resmi Sekolah' => 'Surat pemberitahuan resmi sekolah kepada orang tua/wali atau pihak terkait.',
                'Surat Permohonan Kerjasama / Kunjungan Luar' => 'Surat permohonan kepada instansi/mitra eksternal.',
            ],
            'Berita Acara & Legalitas (BAST & BAP)' => [
                'Berita Acara Serah Terima (BAST) Ijazah / Dokumen' => 'Berita acara serah terima dokumen yang ditandatangani para pihak.',
                'Berita Acara Pelaksanaan Asesmen / Ujian (BAP)' => 'Berita acara pelaksanaan asesmen/ujian untuk dilengkapi dan ditandatangani panitia.',
            ],
        ];
    }
}

if (!function_exists('getSelfServiceLetterTypes')) {
    function getSelfServiceLetterTypes(): array {
        return [
            'Surat Keterangan Aktif Siswa',
            'Surat Keterangan Berkelakuan Baik (SKBB)',
            'Surat Keterangan Lulus (SKL) Sementara',
            'Surat Keterangan Ranking Paralel & Prestasi Siswa',
            'Surat Keterangan Bebas Tanggungan Sekolah',
            'Surat Keterangan Pindah / Mutasi Siswa',
            'Surat Rekomendasi Usulan Bantuan PIP / KIP',
            'Surat Rekomendasi Beasiswa / Prestasi',
            'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)',
            'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah',
            'Surat Keterangan Domisili Siswa (Data Sekolah)',
            'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)',
            'Surat Izin Dispensasi Acara / Kegiatan',
            'Surat Izin Sakit Siswa',
        ];
    }
}

if (!function_exists('getExternalRecipientLetterTypes')) {
    function getExternalRecipientLetterTypes(): array {
        return [
            'Surat Edaran Resmi Sekolah',
            'Surat Permohonan Kerjasama / Kunjungan Luar',
        ];
    }
}

if (!function_exists('getOfficialLetterCodePrefix')) {
    function getOfficialLetterCodePrefix(string $requestType): string {
        $prefixes = [
            'Surat Keterangan Aktif Siswa' => '421.3/KET-AKTIF',
            'Surat Keterangan Berkelakuan Baik (SKBB)' => '421.3/SKBB',
            'Surat Keterangan Lulus (SKL) Sementara' => '421.3/SKL',
            'Surat Keterangan Ranking Paralel & Prestasi Siswa' => '421.3/KET-RANKING',
            'Surat Keterangan Bebas Tanggungan Sekolah' => '421.3/BEBAS-SEKOLAH',
            'Surat Keterangan Pindah / Mutasi Siswa' => '422.1/MUTASI',
            'Surat Rekomendasi Usulan Bantuan PIP / KIP' => '421.4/REK-PIP',
            'Surat Rekomendasi Beasiswa / Prestasi' => '421.4/REK',
            'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)' => '421.3/SKPI',
            'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah' => '421.4/SKTM',
            'Surat Keterangan Domisili Siswa (Data Sekolah)' => '421.3/KET-DOM',
            'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)' => '421.4/KET-PGH',
            'Surat Izin Dispensasi Acara / Kegiatan' => '421.3/DISP',
            'Surat Izin Sakit Siswa' => '421.3/IZIN-SAKIT',
            'Surat Undangan / Panggilan Orang Tua Murid' => '005/UND-ORTU',
            'Surat Keterangan Aktif Mengajar Guru' => '800/KET-MENGAJAR',
            'Surat Keterangan Izin / Cuti Pegawai' => '800/CUTI-GTK',
            'Surat Perintah Tugas (SPT) Guru / Pegawai' => '800/SPT-GTK',
            'Surat Keputusan (SK) Kepala Sekolah' => '800/SK-KS',
            'Surat Edaran Resmi Sekolah' => '005/EDARAN',
            'Surat Permohonan Kerjasama / Kunjungan Luar' => '005/PERMOHONAN',
            'Berita Acara Serah Terima (BAST) Ijazah / Dokumen' => '421.3/BAST-IJAZAH',
            'Berita Acara Pelaksanaan Asesmen / Ujian (BAP)' => '421.3/BAP-UJIAN',
        ];
        return $prefixes[$requestType] ?? '421.3/SRT';
    }
}

if (!function_exists('isOfficialLetterRecipientRoleAllowed')) {
    function isOfficialLetterRecipientRoleAllowed(string $requestType, string $recipientRole): bool {
        if (!in_array($recipientRole, ['siswa', 'guru', 'staf'], true)) {
            return false;
        }

        $studentOnlyTypes = [
            'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah',
            'Surat Keterangan Domisili Siswa (Data Sekolah)',
            'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)',
        ];
        return !in_array($requestType, $studentOnlyTypes, true) || $recipientRole === 'siswa';
    }
}

if (!function_exists('getSchoolFeatureSetting')) {
    function getSchoolFeatureSetting(PDO $pdo, string $key, array $default): array {
        $stmt = $pdo->prepare('SELECT setting_value FROM school_feature_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            return $default;
        }

        $decoded = json_decode((string)$value, true);
        if (!is_array($decoded)) {
            error_log('Invalid JSON in school feature setting: ' . $key);
            return $default;
        }
        return array_replace($default, $decoded);
    }
}

if (!function_exists('saveSchoolFeatureSetting')) {
    function saveSchoolFeatureSetting(PDO $pdo, string $key, array $value, int $updatedBy): void {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to encode school feature setting.');
        }
        $stmt = $pdo->prepare("
            INSERT INTO school_feature_settings (setting_key, setting_value, updated_by)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)
        ");
        $stmt->execute([$key, $encoded, $updatedBy]);
    }
}

if (!function_exists('recordSensitiveDataAccess')) {
    function recordSensitiveDataAccess(PDO $pdo, int $subjectUserId, string $category, string $action, string $reason = ''): void {
        try {
            $actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
            $category = mb_substr($category, 0, 60);
            $action = mb_substr($action, 0, 40);

            // Satu catatan per aktor/subjek/kategori/aksi per jam: halaman yang menampilkan
            // banyak subjek (mis. antrean risiko) tidak membanjiri log audit pada setiap refresh.
            // Cutoff dihitung di PHP dan operator null-safe dipilih per driver agar
            // tetap portable (MySQL di produksi, SQLite di pengujian).
            $actorClause = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'actor_id <=> ?' : 'actor_id IS ?';
            $isDuplicate = false;
            try {
                $stmtDup = $pdo->prepare("
                    SELECT 1 FROM privacy_access_logs
                    WHERE {$actorClause} AND subject_user_id = ? AND data_category = ? AND action = ?
                      AND created_at >= ?
                    LIMIT 1
                ");
                $stmtDup->execute([$actorId, $subjectUserId, $category, $action, date('Y-m-d H:i:s', time() - 3600)]);
                $isDuplicate = (bool)$stmtDup->fetchColumn();
            } catch (Throwable $e_dup) {
                // Dedupe bersifat best-effort: bila lookup tidak tersedia (mis. skema
                // minimal), tetap catat aksesnya demi kelengkapan audit.
                $isDuplicate = false;
            }
            if ($isDuplicate) {
                return;
            }

            $stmt = $pdo->prepare("
                INSERT INTO privacy_access_logs (actor_id, subject_user_id, data_category, action, reason, ip_address)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $actorId,
                $subjectUserId,
                $category,
                $action,
                $reason !== '' ? mb_substr($reason, 0, 255) : null,
                $ipAddress !== null ? mb_substr($ipAddress, 0, 45) : null,
            ]);
        } catch (Throwable $e) {
            error_log('recordSensitiveDataAccess failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('startIntegrationSyncRun')) {
    function startIntegrationSyncRun(PDO $pdo, string $integrationCode, string $direction, ?int $initiatedBy, ?string $requestId = null): int {
        // Pencatatan audit sinkronisasi tidak boleh menggagalkan operasi utama.
        try {
            $stmt = $pdo->prepare("
                INSERT INTO integration_sync_runs (integration_code, direction, status, initiated_by, request_id)
                VALUES (?, ?, 'running', ?, ?)
            ");
            $stmt->execute([$integrationCode, $direction, $initiatedBy, $requestId]);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('startIntegrationSyncRun failed: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('finishIntegrationSyncRun')) {
    function finishIntegrationSyncRun(
        PDO $pdo,
        int $runId,
        string $status,
        int $recordsRead,
        int $recordsCreated,
        int $recordsUpdated,
        int $recordsSkipped,
        ?string $errorMessage = null
    ): void {
        if (!in_array($status, ['succeeded', 'partial', 'failed'], true)) {
            throw new InvalidArgumentException('Invalid integration run status.');
        }
        if ($runId <= 0) {
            return;
        }
        // Kegagalan pencatatan penyelesaian audit tidak boleh menutupi error operasi utama
        // (fungsi ini kerap dipanggil dari dalam blok catch pemanggil).
        try {
            $stmt = $pdo->prepare("
                UPDATE integration_sync_runs
                SET status = ?, records_read = ?, records_created = ?, records_updated = ?,
                    records_skipped = ?, error_message = ?, completed_at = NOW()
                WHERE id = ? AND status = 'running'
            ");
            $stmt->execute([
                $status,
                max(0, $recordsRead),
                max(0, $recordsCreated),
                max(0, $recordsUpdated),
                max(0, $recordsSkipped),
                $errorMessage !== null ? mb_substr($errorMessage, 0, 4000) : null,
                $runId,
            ]);
        } catch (Throwable $e) {
            error_log('finishIntegrationSyncRun failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('cancelWorkflowApprovalRequests')) {
    function cancelWorkflowApprovalRequests(
        PDO $pdo,
        string $workflowType,
        int $recordId,
        string $action,
        int $actorId,
        string $notes
    ): void {
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $lockClause = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $pdo->prepare("
                SELECT id FROM workflow_approvals
                WHERE workflow_type = ? AND record_id = ? AND action = ? AND status = 'pending'
                {$lockClause}
            ");
            $stmt->execute([$workflowType, $recordId, $action]);
            $pendingIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if ($pendingIds) {
                $placeholders = implode(',', array_fill(0, count($pendingIds), '?'));
                $stmt = $pdo->prepare("
                    UPDATE workflow_approvals
                    SET status = 'cancelled', decided_by = ?, decided_at = CURRENT_TIMESTAMP, decision_notes = ?
                    WHERE id IN ($placeholders) AND status = 'pending'
                ");
                $stmt->execute(array_merge([$actorId, $notes], $pendingIds));
                $history = $pdo->prepare("
                    INSERT INTO workflow_approval_history (approval_id, actor_id, event_type, notes)
                    VALUES (?, ?, 'cancelled', ?)
                ");
                foreach ($pendingIds as $pendingId) {
                    $history->execute([$pendingId, $actorId, $notes]);
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('queueWorkflowApproval')) {
    function queueWorkflowApproval(
        PDO $pdo,
        string $workflowType,
        int $recordId,
        string $action,
        int $requestedBy,
        string $approverRole,
        ?string $payloadJson = null
    ): int {
        if ($workflowType === '' || $recordId <= 0 || $action === '' || $requestedBy <= 0 || $approverRole === '') {
            throw new InvalidArgumentException('Invalid workflow approval request.');
        }

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            cancelWorkflowApprovalRequests($pdo, $workflowType, $recordId, $action, $requestedBy, 'Superseded by a new submission');

            $stmt = $pdo->prepare("
                INSERT INTO workflow_approvals (workflow_type, record_id, action, requested_by, approver_role, status, payload_json)
                VALUES (?, ?, ?, ?, ?, 'pending', ?)
            ");
            $stmt->execute([$workflowType, $recordId, $action, $requestedBy, $approverRole, $payloadJson]);
            $approvalId = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare("
                INSERT INTO workflow_approval_history (approval_id, actor_id, event_type, notes)
                VALUES (?, ?, 'requested', 'Approval requested')
            ");
            $stmt->execute([$approvalId, $requestedBy]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $approvalId;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('getPendingWorkflowApproval')) {
    function getPendingWorkflowApproval(PDO $pdo, string $workflowType, int $recordId, string $action): ?array {
        $stmt = $pdo->prepare("
            SELECT id, requested_by
            FROM workflow_approvals
            WHERE workflow_type = ? AND record_id = ? AND action = ? AND status = 'pending'
            ORDER BY created_at DESC, id DESC
            LIMIT 1
        ");
        $stmt->execute([$workflowType, $recordId, $action]);
        $approval = $stmt->fetch(PDO::FETCH_ASSOC);
        return $approval ?: null;
    }
}

if (!function_exists('decideWorkflowApproval')) {
    function decideWorkflowApproval(PDO $pdo, int $approvalId, int $actorId, string $decision, ?string $notes = null): void {
        if (!in_array($decision, ['approved', 'rejected'], true) || $approvalId <= 0 || $actorId <= 0) {
            throw new InvalidArgumentException('Invalid workflow approval decision.');
        }
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("
                UPDATE workflow_approvals
                SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP, decision_notes = ?
                WHERE id = ? AND status = 'pending' AND requested_by <> ?
            ");
            $stmt->execute([$decision, $actorId, $notes, $approvalId, $actorId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Approval is no longer pending or the requester cannot decide it.');
            }
            $stmt = $pdo->prepare("
                INSERT INTO workflow_approval_history (approval_id, actor_id, event_type, notes)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$approvalId, $actorId, $decision, $notes]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('getSchoolLetterCode')) {
    /**
     * Kode singkat sekolah untuk penomoran surat.
     * Dapat diatur lewat setting `letter_school_code`; bila kosong diturunkan
     * dari nama sekolah (kata pertama utuh + inisial kata berikutnya).
     */
    function getSchoolLetterCode(PDO $pdo): string {
        $explicit = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)getSetting($pdo, 'letter_school_code', '')));
        if ($explicit !== '') {
            return $explicit;
        }
        $name = trim((string)getSetting($pdo, 'school_name', 'SEKOLAH'));
        $words = preg_split('/\s+/', $name) ?: [];
        $first = '';
        $initials = '';
        foreach ($words as $word) {
            $clean = preg_replace('/[^A-Za-z0-9]/', '', $word);
            if ($clean === '') {
                continue;
            }
            if ($first === '') {
                $first = strtoupper($clean);
            } else {
                $initials .= strtoupper($clean[0]);
            }
        }
        $code = $first !== '' ? $first : 'SEKOLAH';
        return $initials !== '' ? $code . '-' . $initials : $code;
    }
}

if (!function_exists('formatRomanMonth')) {
    function formatRomanMonth(int $month): string {
        $romans = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];
        return $romans[$month] ?? sprintf('%02d', $month);
    }
}

if (!function_exists('getServiceRequestLetterNumber')) {
    /**
     * Nomor surat efektif untuk satu baris service_requests.
     * Dipakai seragam oleh halaman cetak, register, dan buku agenda.
     */
    function getServiceRequestLetterNumber(PDO $pdo, array $request): string {
        $custom = trim((string)($request['letter_number'] ?? ''));
        if ($custom !== '') {
            return $custom;
        }
        $created = !empty($request['created_at']) ? strtotime((string)$request['created_at']) : time();
        if (!$created) {
            $created = time();
        }
        return getOfficialLetterCodePrefix((string)($request['request_type'] ?? ''))
            . '/' . sprintf('%03d', (int)($request['id'] ?? 0))
            . '/' . getSchoolLetterCode($pdo)
            . '/' . formatRomanMonth((int)date('n', $created))
            . '/' . date('Y', $created);
    }
}

if (!function_exists('getServiceRequestAudience')) {
    /**
     * Penerima informasi permohonan surat: siswa yang bersangkutan dan
     * seluruh orang tua/wali yang tertaut.
     *
     * @return array<int, array{id:int, name:string, role:string, phone:string, email:string}>
     */
    function getServiceRequestAudience(PDO $pdo, int $subjectUserId): array {
        if ($subjectUserId <= 0) {
            return [];
        }
        $ids = [$subjectUserId];
        try {
            $stmt = $pdo->prepare("SELECT parent_id FROM parent_students WHERE student_id = ?");
            $stmt->execute([$subjectUserId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $parentId) {
                $ids[] = (int)$parentId;
            }
        } catch (Throwable $e) {
            error_log('getServiceRequestAudience parent lookup failed: ' . $e->getMessage());
        }
        $ids = array_values(array_unique(array_filter($ids, static function (int $id): bool {
            return $id > 0;
        })));
        if (!$ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $pdo->prepare("SELECT id, name, role, phone, email FROM users WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            return array_map(static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'name' => (string)($row['name'] ?? ''),
                    'role' => (string)($row['role'] ?? ''),
                    'phone' => (string)($row['phone'] ?? ''),
                    'email' => (string)($row['email'] ?? ''),
                ];
            }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) {
            error_log('getServiceRequestAudience users lookup failed: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('generateNextAgendaNumber')) {
    /**
     * Nomor agenda surat berikutnya berdasarkan nomor tertinggi yang sudah ada
     * (bukan COUNT, sehingga tidak bentrok setelah arsip dihapus).
     */
    function generateNextAgendaNumber(PDO $pdo, string $mailType): string {
        $prefix = $mailType === 'masuk' ? 'AG-IN' : 'AG-OUT';
        $base = $prefix . '/' . date('Y/m/');
        try {
            $stmt = $pdo->prepare("SELECT agenda_no FROM mail_archives WHERE agenda_no LIKE ?");
            $stmt->execute([$base . '%']);
            $max = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $existing) {
                $seq = (int)substr((string)$existing, strlen($base));
                if ($seq > $max) {
                    $max = $seq;
                }
            }
            return $base . sprintf('%03d', $max + 1);
        } catch (Throwable $e) {
            error_log('generateNextAgendaNumber failed: ' . $e->getMessage());
            return $base . sprintf('%03d', 1);
        }
    }
}

if (!function_exists('getSupportSlaDeadlines')) {
    function getSupportSlaDeadlines(PDO $pdo, string $category, string $priority): array {
        $stmt = $pdo->prepare("
            SELECT first_response_minutes, resolution_minutes
            FROM support_sla_policies
            WHERE category IN (?, 'general') AND priority = ? AND is_active = 1
            ORDER BY category = ? DESC
            LIMIT 1
        ");
        $stmt->execute([$category, $priority, $category]);
        $policy = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$policy) {
            $stmt->execute(['general', $priority, 'general']);
            $policy = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!$policy) {
            throw new RuntimeException('No active SLA policy found for this category and priority.');
        }

        $now = new DateTimeImmutable('now');
        return [
            'first_response_due_at' => $now->modify('+' . (int)$policy['first_response_minutes'] . ' minutes')->format('Y-m-d H:i:s'),
            'resolution_due_at' => $now->modify('+' . (int)$policy['resolution_minutes'] . ' minutes')->format('Y-m-d H:i:s'),
        ];
    }
}
