<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/mail_helper.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_staff = in_array($user_role, ['staf', 'administrator'], true);

$message = "";
$message_type = "";
$letter_categories = getOfficialLetterCatalog();
$official_letter_types = [];
foreach ($letter_categories as $categoryItems) {
    foreach ($categoryItems as $typeName => $description) {
        $official_letter_types[$typeName] = $description;
    }
}
$self_service_letter_types = getSelfServiceLetterTypes();

// Buat direktori upload lampiran surat jika belum ada
$upload_letter_dir = __DIR__ . "/../../uploads/letters";
if (!is_dir($upload_letter_dir)) {
    mkdir($upload_letter_dir, 0755, true);
}

// -------------------------------------------------------------
// 1. SISWA / ORANG TUA: AJUKAN PERMOHONAN SURAT BARU
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_request') {
    if (!validateCsrfToken()) {
        $message = __t('surat.requests.msg.invalid_csrf_retry', 'Token keamanan tidak valid. Silakan coba lagi.');
        $message_type = "error";
    } else {
        $request_type = trim($_POST['request_type'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $target_date = !empty($_POST['target_date']) ? $_POST['target_date'] : date('Y-m-d');
        $attachment_url = null;
        $documentData = [];

        // Handle Upload Berkas / Surat Dokter dengan validasi keamanan terpusat
        if (isset($_FILES['attachment_file']) && $_FILES['attachment_file']['error'] === UPLOAD_ERR_OK) {
            $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
            $uploadRes = saveSecureUpload(
                $_FILES['attachment_file'],
                'letters',
                $allowed,
                [],
                10 * 1024 * 1024,
                "surat_{$user_id}"
            );
            if ($uploadRes['success']) {
                $attachment_url = $uploadRes['path'];
            } else {
                $message = $uploadRes['error'];
                $message_type = "error";
            }
        }

        if ($message_type !== 'error') {
            if (!in_array($request_type, $self_service_letter_types, true)
                || ($request_type === 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)' && $user_role !== 'orang_tua')) {
                $message = __t('surat.requests.msg.type_unavailable', 'Jenis dokumen tidak tersedia untuk permohonan mandiri.');
                $message_type = "error";
            } else {
                // Resolusi user target surat (Siswa vs Orang Tua mewakili Siswa)
                $req_user_id = $user_id;
                if ($user_role === 'orang_tua') {
                    $child_input = (int)($_POST['student_id'] ?? 0);
                    $stmt_c = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? AND student_id = ? LIMIT 1");
                    $stmt_c->execute([$user_id, $child_input]);
                    $req_user_id = (int)($stmt_c->fetchColumn() ?: 0);
                    // Fallback hanya bila pemohon tidak mengirim pilihan anak sama sekali.
                    if ($req_user_id <= 0 && $child_input === 0) {
                        $stmt_c = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? ORDER BY student_id LIMIT 1");
                        $stmt_c->execute([$user_id]);
                        $req_user_id = (int)($stmt_c->fetchColumn() ?: 0);
                    }
                }

                if ($req_user_id <= 0 || ($user_role === 'siswa' && $req_user_id !== $user_id)) {
                    $message = __t('surat.requests.msg.parent_not_linked', 'Akun orang tua belum terhubung ke siswa yang dipilih. Hubungi Tata Usaha untuk memperbarui hubungan wali.');
                    $message_type = "error";
                }

                if ($request_type === 'Surat Keterangan Domisili Siswa (Data Sekolah)') {
                    $documentData['domicile_address'] = trim((string)($_POST['domicile_address'] ?? ''));
                    if ($documentData['domicile_address'] === '' || mb_strlen($documentData['domicile_address']) > 1000) {
                        $message = __t('surat.requests.msg.address_required', 'Alamat yang akan dicantumkan wajib diisi dan maksimal 1.000 karakter.');
                        $message_type = "error";
                    }
                }

                if ($request_type === 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)') {
                    $guardianName = trim((string)($_POST['guardian_name'] ?? ''));
                    $monthlyIncome = trim((string)($_POST['monthly_income'] ?? ''));
                    $incomeSource = trim((string)($_POST['income_source'] ?? ''));
                    if ($guardianName === '' || mb_strlen($guardianName) > 150
                        || !preg_match('/^\d{1,12}$/', $monthlyIncome)
                        || $incomeSource === '' || mb_strlen($incomeSource) > 200) {
                        $message = __t('surat.requests.msg.income_invalid', 'Nama orang tua/wali, penghasilan bulanan dalam rupiah, dan sumber penghasilan wajib diisi dengan benar.');
                        $message_type = "error";
                    } else {
                        $documentData['guardian_name'] = $guardianName;
                        $documentData['monthly_income'] = $monthlyIncome;
                        $documentData['income_source'] = $incomeSource;
                        $documentData['declaration_by'] = (string)($_SESSION['user_name'] ?? $guardianName);
                    }
                }

                if ($request_type === 'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah' && $attachment_url === null) {
                    $message = __t('surat.requests.msg.sktm_attachment_request', 'Lampiran bukti pendukung wajib disertakan untuk permohonan SKTM.');
                    $message_type = "error";
                }

                // Bebas tanggungan hanya boleh diajukan bila seluruh tanggungan sudah selesai.
                if ($message_type !== 'error' && $request_type === 'Surat Keterangan Bebas Tanggungan Sekolah' && $req_user_id > 0) {
                    $clr_req = getStudentClearanceStatus($pdo, $req_user_id);
                    if (!$clr_req['is_cleared']) {
                        $message = __t('surat.requests.msg.clearance_hold', 'Permohonan Bebas Tanggungan ditangguhkan: masih ada tanggungan perpustakaan, keuangan, atau BK. Selesaikan seluruh tanggungan terlebih dahulu.');
                        $message_type = "error";
                    }
                }

                // Validasi Integrasi BK untuk Surat Keterangan Berkelakuan Baik (SKBB)
                $is_skbb_req = (stripos($request_type, 'Berkelakuan Baik') !== false || stripos($request_type, 'SKBB') !== false);
                if ($is_skbb_req && $message_type !== 'error') {
                    $stmt_bk_check = $pdo->prepare("
                        SELECT COALESCE(SUM(points), 0) as total_pts, COUNT(*) as viol_count 
                        FROM counseling_records 
                        WHERE student_id = ? AND type = 'pelanggaran'
                    ");
                    $stmt_bk_check->execute([$req_user_id]);
                    $bk_info = $stmt_bk_check->fetch();
                    $bk_pts = (int)($bk_info['total_pts'] ?? 0);

                    if ($bk_pts >= 30) {
                        $message = __tf('surat.requests.msg.skbb_hold', ['points' => $bk_pts], 'Pengajuan SKBB ditangguhkan oleh sistem: Siswa memiliki akumulasi :points poin pelanggaran kedisiplinan di modul Bimbingan Konseling (BK). Silakan temui Guru BK di ruang konseling untuk bimbingan/pemulihan karakter sebelum permohonan SKBB dapat diajukan.');
                        $message_type = "error";
                    }
                }

                if ($message_type === 'error' && $attachment_url !== null) {
                    // Jangan tinggalkan berkas yatim saat permohonan gagal validasi.
                    deleteStoredUpload($attachment_url);
                    $attachment_url = null;
                }

                if ($message_type !== 'error') {
                    $stmt_in = $pdo->prepare("
                        INSERT INTO service_requests (user_id, request_type, target_date, notes, attachment_url, document_data_json, status)
                        VALUES (?, ?, ?, ?, ?, ?, 'menunggu')
                    ");
                    $documentJson = $documentData ? json_encode($documentData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
                    $stmt_in->execute([$req_user_id, $request_type, $target_date, $notes, $attachment_url, $documentJson]);
                    logActivity($pdo, 'SUBMIT_REQUEST', "Mengajukan permohonan: $request_type untuk user #$req_user_id");

                    // Beri tahu staf TU bahwa ada permohonan baru.
                    try {
                        $staffIds = $pdo->query("SELECT id FROM users WHERE role IN ('staf', 'administrator') AND status = 'aktif'")->fetchAll(PDO::FETCH_COLUMN);
                        if ($staffIds) {
                            sendUserNotification($pdo, $staffIds, 'service', 'Permohonan surat baru', $request_type . ' menunggu verifikasi TU.', 'surat/requests.php');
                        }
                    } catch (Throwable $e_notif_new) {}

                    $message = __t('surat.requests.msg.request_sent', 'Permohonan surat berhasil dikirim ke bagian Tata Usaha.');
                    $message_type = "success";
                }
            }
        }
    }
}

// -------------------------------------------------------------
// 2. STAF / ADMIN: TERBITKAN SURAT RESMI LANGSUNG (SISWA / GURU / STAF)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'staff_create_letter' && $is_staff) {
    if (!validateCsrfToken()) {
        $message = __t('surat.requests.msg.invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $recipient_mode = $_POST['recipient_mode'] ?? 'existing';
        $recipient_id = (int) ($_POST['recipient_id'] ?? 0);
        $request_type = trim($_POST['request_type'] ?? '');
        $target_date = !empty($_POST['target_date']) ? $_POST['target_date'] : date('Y-m-d');
        $notes = trim($_POST['notes'] ?? '');
        $recipientName = trim((string)($_POST['external_recipient_name'] ?? ''));
        $recipientOrganization = trim((string)($_POST['external_recipient_organization'] ?? ''));
        $recipientAddress = trim((string)($_POST['external_recipient_address'] ?? ''));
        $documentData = [];
        $attachmentUrl = null;
        $externalAllowedTypes = getExternalRecipientLetterTypes();
        $isExternalRecipient = $recipient_mode === 'external';
        $target_user = null;

        if (isset($_FILES['attachment_file']) && $_FILES['attachment_file']['error'] === UPLOAD_ERR_OK) {
            $uploadRes = saveSecureUpload($_FILES['attachment_file'], 'letters', ['pdf', 'jpg', 'jpeg', 'png'], [], 10 * 1024 * 1024, "surat_{$user_id}");
            if ($uploadRes['success']) {
                $attachmentUrl = $uploadRes['path'];
            } else {
                $message = $uploadRes['error'];
                $message_type = 'error';
            }
        }

        if ($request_type === '' || !isset($official_letter_types[$request_type])) {
            $message = __t('surat.requests.msg.official_type_invalid', 'Jenis surat resmi tidak valid.');
            $message_type = "error";
        } elseif ($isExternalRecipient && !in_array($request_type, $externalAllowedTypes, true)) {
            $message = __t('surat.requests.msg.external_type_limit', 'Penerima eksternal hanya tersedia untuk surat edaran dan surat kerja sama/kunjungan.');
            $message_type = "error";
        } elseif (!$isExternalRecipient) {
            $stmt_chk = $pdo->prepare("SELECT id, name, role FROM users WHERE id = ? AND role IN ('siswa', 'guru', 'staf')");
            $stmt_chk->execute([$recipient_id]);
            $target_user = $stmt_chk->fetch(PDO::FETCH_ASSOC);
        }

        if ($message_type === 'error') {
            // Keep the validation message shown above.
        } elseif ($isExternalRecipient && ($recipientName === '' && $recipientOrganization === '' || mb_strlen($recipientName) > 200 || mb_strlen($recipientOrganization) > 200 || mb_strlen($recipientAddress) > 1000)) {
            $message = __t('surat.requests.msg.recipient_data_invalid', 'Nama penerima atau instansi wajib diisi; panjang data penerima tidak boleh melebihi batas.');
            $message_type = "error";
        } elseif (!$isExternalRecipient && !$target_user) {
            $message = __t('surat.requests.msg.recipient_invalid', 'Pilih penerima surat yang valid (siswa, guru, atau tenaga kependidikan).');
            $message_type = "error";
        } elseif (!$isExternalRecipient && !isOfficialLetterRecipientRoleAllowed($request_type, (string)$target_user['role'])) {
            $message = __t('surat.requests.msg.student_only', 'Jenis surat ini hanya dapat diterbitkan untuk peserta didik.');
            $message_type = "error";
        } elseif ($request_type === 'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah' && $attachmentUrl === null) {
            $message = __t('surat.requests.msg.sktm_attachment_staff', 'Lampiran bukti pendukung wajib disertakan untuk penerbitan SKTM.');
            $message_type = "error";
        } else {
            $monthlyIncome = trim((string)($_POST['monthly_income'] ?? ''));
            if ($request_type === 'Surat Keterangan Domisili Siswa (Data Sekolah)') {
                $documentData['domicile_address'] = trim((string)($_POST['domicile_address'] ?? ''));
                if ($documentData['domicile_address'] === '' || mb_strlen($documentData['domicile_address']) > 1000) {
                    $message = __t('surat.requests.msg.address_required', 'Alamat yang akan dicantumkan wajib diisi dan maksimal 1.000 karakter.');
                    $message_type = "error";
                }
            }
            if ($request_type === 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)') {
                $guardianName = trim((string)($_POST['guardian_name'] ?? ''));
                $incomeSource = trim((string)($_POST['income_source'] ?? ''));
                if ($guardianName === '' || mb_strlen($guardianName) > 150
                    || !preg_match('/^\d{1,12}$/', $monthlyIncome)
                    || $incomeSource === '' || mb_strlen($incomeSource) > 200) {
                    $message = __t('surat.requests.msg.income_required', 'Nama orang tua/wali, penghasilan bulanan dalam rupiah, dan sumber penghasilan wajib diisi.');
                    $message_type = "error";
                } else {
                    $documentData['guardian_name'] = $guardianName;
                    $documentData['monthly_income'] = $monthlyIncome;
                    $documentData['income_source'] = $incomeSource;
                    $documentData['declaration_by'] = (string)($_SESSION['user_name'] ?? $guardianName);
                }
            }

            if ($request_type === 'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)') {
                foreach (['skpi_old_name' => 150, 'skpi_new_name' => 150, 'skpi_old_nisn' => 30, 'skpi_new_nisn' => 30] as $field => $maxLen) {
                    $value = trim((string)($_POST[$field] ?? ''));
                    if ($value !== '') {
                        $documentData[$field] = mb_substr($value, 0, $maxLen);
                    }
                }
            }
            if ($request_type === 'Surat Keterangan Ranking Paralel & Prestasi Siswa') {
                foreach (['ranking_position' => 20, 'ranking_average' => 10, 'ranking_predicate' => 40] as $field => $maxLen) {
                    $value = trim((string)($_POST[$field] ?? ''));
                    if ($value !== '') {
                        $documentData[$field] = mb_substr($value, 0, $maxLen);
                    }
                }
            }
            if ($request_type === 'Berita Acara Pelaksanaan Asesmen / Ujian (BAP)') {
                foreach (['bap_registered', 'bap_present', 'bap_absent'] as $field) {
                    $value = trim((string)($_POST[$field] ?? ''));
                    if ($value !== '' && preg_match('/^\d{1,6}$/', $value)) {
                        $documentData[$field] = $value;
                    }
                }
            }

            if ($message_type !== 'error' && $request_type === 'Surat Keterangan Bebas Tanggungan Sekolah'
                && !$isExternalRecipient && $target_user && $target_user['role'] === 'siswa') {
                $clr_staff = getStudentClearanceStatus($pdo, $recipient_id);
                if (!$clr_staff['is_cleared']) {
                    $message = __t('surat.requests.msg.clearance_issue_blocked', 'Surat Bebas Tanggungan tidak dapat diterbitkan: masih ada tanggungan perpustakaan, keuangan, atau BK.');
                    $message_type = "error";
                }
            }
        }

        if ($message_type === 'error' && $attachmentUrl !== null) {
            deleteStoredUpload($attachmentUrl);
            $attachmentUrl = null;
        }

        if ($message_type !== 'error') {
            $subjectId = $isExternalRecipient ? $user_id : $recipient_id;
            $documentJson = $documentData ? json_encode($documentData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $stmt_ins = $pdo->prepare("
                INSERT INTO service_requests
                    (user_id, request_type, target_date, notes, attachment_url, recipient_name, recipient_organization, recipient_address, document_data_json, status, processed_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'selesai', ?)
            ");
            $stmt_ins->execute([
                $subjectId,
                $request_type,
                $target_date,
                $notes,
                $attachmentUrl,
                $isExternalRecipient && $recipientName !== '' ? $recipientName : null,
                $isExternalRecipient && $recipientOrganization !== '' ? $recipientOrganization : null,
                $isExternalRecipient && $recipientAddress !== '' ? $recipientAddress : null,
                $documentJson,
                $user_id,
            ]);
            $new_letter_id = $pdo->lastInsertId();

            // Jika surat dispensasi atau izin sakit untuk siswa, sinkronisasi otomatis ke presensi
            if (!$isExternalRecipient && $target_user['role'] === 'siswa') {
                $is_leave = (stripos($request_type, 'Izin') !== false || stripos($request_type, 'Sakit') !== false || stripos($request_type, 'Dispensasi') !== false);
                if ($is_leave) {
                    $att_status = (stripos($request_type, 'Sakit') !== false) ? 'sakit' : 'izin';
                    $att_notes  = "Diterbitkan TU via Surat #" . $new_letter_id . " (" . $request_type . ")";
                    $stmt_att_sync = $pdo->prepare("
                        INSERT INTO student_attendance (student_id, date, status, notes, recorded_by)
                        VALUES (?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE status = VALUES(status), notes = VALUES(notes), recorded_by = VALUES(recorded_by)
                    ");
                    $stmt_att_sync->execute([$recipient_id, $target_date, $att_status, $att_notes, $user_id]);
                }
            }

            // Otomatisasi Kearsipan: Catat ke Buku Agenda Surat Keluar (AG-OUT)
            $arch_id = recordServiceRequestToArchive($pdo, (int)$new_letter_id, $user_id);

            // Beri tahu penerima dan seluruh orang tua/wali bahwa surat telah terbit.
            if (!$isExternalRecipient) {
                try {
                    foreach (getServiceRequestAudience($pdo, (int)$recipient_id) as $person) {
                        sendUserNotification($pdo, [(int)$person['id']], 'service', 'Surat siap diambil', $request_type . ' telah diterbitkan Tata Usaha.', 'surat/requests.php');
                        if ($person['phone'] !== '') {
                            sendWhatsAppNotification($pdo, $person['phone'], $person['name'], "Yth. {$person['name']}, surat {$request_type} telah diterbitkan Tata Usaha dan siap diambil/dicetak melalui portal sekolah.", 'surat');
                        }
                        if ($person['email'] !== '') {
                            sendTransactionalEmail($pdo, $person['email'], 'Surat Siap - ' . $request_type, "Yth. {$person['name']},\n\nSurat {$request_type} telah diterbitkan Tata Usaha dan siap diambil/dicetak melalui portal sekolah.", 'surat');
                        }
                    }
                } catch (Throwable $e_notif_issue) {
                    error_log('Issued letter notification failed: ' . $e_notif_issue->getMessage());
                }
            }

            $recipientLabel = $isExternalRecipient
                ? trim($recipientName . ($recipientOrganization !== '' ? ' · ' . $recipientOrganization : ''))
                : $target_user['name'] . ' (' . ucfirst($target_user['role']) . ')';
            logActivity($pdo, 'CREATE_OFFICIAL_LETTER', "Menerbitkan $request_type untuk $recipientLabel (#$new_letter_id)");
            $message = __tf('surat.requests.msg.staff_letter_created', ['type' => htmlspecialchars($request_type), 'recipient' => htmlspecialchars($recipientLabel)], 'Surat resmi (:type) untuk :recipient berhasil diterbitkan, otomatis dicatat di Buku Agenda (AG-OUT), dan siap dicetak!');
            $message_type = "success";
        }
    }
}

// -------------------------------------------------------------
// 3. STAF / ADMIN: PERBARUI STATUS PERMOHONAN & INTEGRASI PRESENSI
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_request_status' && $is_staff) {
    if (!validateCsrfToken()) {
        $message = __t('surat.requests.msg.invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $update_id = (int) ($_POST['update_id'] ?? 0);
        $new_status = $_POST['new_status'] ?? '';
        $rejection_notes = trim((string)($_POST['rejection_notes'] ?? ''));

        $valid_statuses = ['menunggu', 'diproses', 'selesai', 'ditolak', 'dibatalkan'];
        if (in_array($new_status, $valid_statuses, true)) {
            $stmt_get = $pdo->prepare("
                SELECT r.*, u.role as applicant_role 
                FROM service_requests r 
                JOIN users u ON r.user_id = u.id 
                WHERE r.id = ?
            ");
            $stmt_get->execute([$update_id]);
            $req_data = $stmt_get->fetch();

            if ($req_data) {
                $status_blocked = false;
                if ($new_status === 'selesai' && $req_data['request_type'] === 'Surat Keterangan Bebas Tanggungan Sekolah') {
                    $clr_approve = getStudentClearanceStatus($pdo, (int)$req_data['user_id']);
                    if (!$clr_approve['is_cleared']) {
                        $message = __t('surat.requests.msg.complete_blocked', 'Permohonan tidak dapat diselesaikan: siswa masih memiliki tanggungan perpustakaan, keuangan, atau BK.');
                        $message_type = "error";
                        $status_blocked = true;
                    }
                }

                if (!$status_blocked) {
                $stmt_up = $pdo->prepare("UPDATE service_requests SET status = ?, processed_by = ?, rejection_notes = ? WHERE id = ?");
                $stmt_up->execute([
                    $new_status,
                    $user_id,
                    $new_status === 'ditolak' ? ($rejection_notes !== '' ? $rejection_notes : null) : null,
                    $update_id,
                ]);

                // Jika disetujui ('selesai') dan berupa surat izin/sakit, sinkron otomatis ke tabel student_attendance!
                if ($new_status === 'selesai') {
                    $rtype = $req_data['request_type'];
                    $is_leave = (stripos($rtype, 'Izin') !== false || stripos($rtype, 'Sakit') !== false || stripos($rtype, 'Dispensasi') !== false);

                    if ($is_leave) {
                        $stu_id = null;
                        if ($req_data['applicant_role'] === 'siswa') {
                            $stu_id = (int) $req_data['user_id'];
                        } elseif ($req_data['applicant_role'] === 'orang_tua') {
                            $c_id = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? LIMIT 1");
                            $c_id->execute([$req_data['user_id']]);
                            $stu_id = $c_id->fetchColumn();
                        }

                        if ($stu_id) {
                            $att_date = $req_data['target_date'] ?: date('Y-m-d');
                            $att_status = (stripos($rtype, 'Sakit') !== false) ? 'sakit' : 'izin';
                            $att_notes  = "Disetujui TU via Permohonan #" . $req_data['id'] . " (" . $rtype . ")";

                            $stmt_att_sync = $pdo->prepare("
                                INSERT INTO student_attendance (student_id, date, status, notes, recorded_by)
                                VALUES (?, ?, ?, ?, ?)
                                ON DUPLICATE KEY UPDATE
                                    status = VALUES(status),
                                    notes = VALUES(notes),
                                    recorded_by = VALUES(recorded_by)
                            ");
                            $stmt_att_sync->execute([$stu_id, $att_date, $att_status, $att_notes, $user_id]);
                        }
                    }

                    // Otomatisasi Kearsipan: Catat ke Buku Agenda Surat Keluar (AG-OUT)
                    $arch_id = recordServiceRequestToArchive($pdo, (int)$update_id, $user_id);

                }

                // Notifikasi ke siswa dan seluruh orang tua/wali yang tertaut.
                try {
                    $status_labels = ['menunggu' => 'MENUNGGU', 'diproses' => 'DIPROSES', 'selesai' => 'SELESAI', 'ditolak' => 'DITOLAK', 'dibatalkan' => 'DIBATALKAN'];
                    $status_label = $status_labels[$new_status] ?? strtoupper($new_status);
                    $notif_body = $req_data['request_type']
                        . ($new_status === 'ditolak' && $rejection_notes !== '' ? ' - Alasan: ' . $rejection_notes : '');
                    foreach (getServiceRequestAudience($pdo, (int)$req_data['user_id']) as $person) {
                        sendUserNotification($pdo, [(int)$person['id']], 'service', 'Permohonan surat ' . strtolower($status_label), $notif_body, 'surat/requests.php');
                        if (!in_array($new_status, ['selesai', 'ditolak'], true)) {
                            continue;
                        }
                        if ($person['phone'] !== '') {
                            $wa_msg = "Halo {$person['name']},\n\nPermohonan surat *{$req_data['request_type']}* telah *{$status_label}* oleh Tata Usaha."
                                . ($new_status === 'ditolak' && $rejection_notes !== '' ? "\nAlasan: {$rejection_notes}" : '')
                                . "\n\nDokumen dapat diakses melalui Portal Layanan Surat Sekolah. Terima kasih.";
                            sendWhatsAppNotification($pdo, $person['phone'], $person['name'], $wa_msg, 'surat');
                        }
                        if ($person['email'] !== '') {
                            sendTransactionalEmail(
                                $pdo,
                                $person['email'],
                                'Status Permohonan Surat: ' . $status_label,
                                "Yth. {$person['name']},\n\nPermohonan {$req_data['request_type']} berstatus {$status_label}."
                                    . ($new_status === 'ditolak' && $rejection_notes !== '' ? "\nAlasan: {$rejection_notes}" : '')
                                    . "\n\nSilakan buka Portal Layanan Surat Sekolah untuk detail dan cetak dokumen.",
                                'surat'
                            );
                        }
                    }
                } catch (Throwable $e_notify_req) {
                    error_log('Service request notification failed: ' . $e_notify_req->getMessage());
                }

                logActivity($pdo, 'UPDATE_REQUEST', "Mengubah status permohonan #$update_id menjadi: $new_status");
                $message = __tf('surat.requests.msg.status_updated', ['status' => strtoupper($new_status)], 'Status permohonan surat berhasil diubah menjadi: :status');
                $message_type = "success";
                }
            }
        }
    }
}

// -------------------------------------------------------------
// 2b. PEMOHON: BATALKAN PERMOHONAN YANG BELUM SELESAI
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'cancel_request') {
    if (!validateCsrfToken()) {
        $message = __t('surat.requests.msg.invalid_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $cancel_id = (int)($_POST['cancel_id'] ?? 0);
        $stmt_c = $pdo->prepare("SELECT * FROM service_requests WHERE id = ?");
        $stmt_c->execute([$cancel_id]);
        $row_c = $stmt_c->fetch();
        $is_owner = false;
        if ($row_c) {
            if ((int)$row_c['user_id'] === $user_id) {
                $is_owner = true;
            } elseif ($user_role === 'orang_tua') {
                $chk_ps = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ?");
                $chk_ps->execute([$user_id, (int)$row_c['user_id']]);
                $is_owner = (bool)$chk_ps->fetch();
            }
        }
        if (!$row_c || !$is_owner) {
            $message = __t('surat.requests.msg.not_found', 'Permohonan tidak ditemukan atau bukan milik Anda.');
            $message_type = "error";
        } elseif (!in_array($row_c['status'], ['menunggu', 'diproses'], true)) {
            $message = __t('surat.requests.msg.cancel_window', 'Permohonan hanya dapat dibatalkan selama statusnya masih menunggu atau diproses.');
            $message_type = "error";
        } else {
            $stmt_cancel = $pdo->prepare("UPDATE service_requests SET status = 'dibatalkan', rejection_notes = ? WHERE id = ? AND status IN ('menunggu', 'diproses')");
            $stmt_cancel->execute(['Dibatalkan oleh pemohon', $cancel_id]);
            if ($stmt_cancel->rowCount() > 0) {
                logActivity($pdo, 'CANCEL_REQUEST', "Membatalkan permohonan surat #$cancel_id");
                try {
                    $staffIds = $pdo->query("SELECT id FROM users WHERE role IN ('staf', 'administrator') AND status = 'aktif'")->fetchAll(PDO::FETCH_COLUMN);
                    if ($staffIds) {
                        sendUserNotification($pdo, $staffIds, 'service', 'Permohonan surat dibatalkan', $row_c['request_type'] . ' dibatalkan oleh pemohon.', 'surat/requests.php');
                    }
                } catch (Throwable $e_notif_cancel) {}
                $message = __t('surat.requests.msg.cancelled', 'Permohonan surat berhasil dibatalkan.');
                $message_type = "success";
            } else {
                $message = __t('surat.requests.msg.status_changed_reload', 'Permohonan sudah berubah status. Muat ulang halaman.');
                $message_type = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 4. DAFTAR SISWA & GURU/PEGAWAI UNTUK DROPDOWN STAF
// -------------------------------------------------------------
$students_list = [];
$staff_teachers_list = [];
if ($is_staff) {
    $students_list = $pdo->query("
        SELECT u.id, u.name, u.nisn, c.name as class_name 
        FROM users u 
        LEFT JOIN classes c ON u.class_id = c.id 
        WHERE u.role = 'siswa' 
        ORDER BY c.grade_level ASC, c.name ASC, u.name ASC
    ")->fetchAll();

    $staff_teachers_list = $pdo->query("
        SELECT u.id, u.name, u.role, u.email
        FROM users u
        WHERE u.role IN ('guru', 'staf')
        ORDER BY u.role DESC, u.name ASC
    ")->fetchAll();
}

$parent_children = [];
if ($user_role === 'orang_tua') {
    $stmt_pk = $pdo->prepare("
        SELECT u.id, u.name, c.name as class_name 
        FROM parent_students ps
        JOIN users u ON ps.student_id = u.id
        LEFT JOIN classes c ON u.class_id = c.id
        WHERE ps.parent_id = ?
        ORDER BY u.name ASC
    ");
    $stmt_pk->execute([$user_id]);
    $parent_children = $stmt_pk->fetchAll();
}

// -------------------------------------------------------------
// 5. QUERY DAN FILTER PERMOHONAN SURAT
// -------------------------------------------------------------
$search = trim($_GET['search'] ?? '');
$filter_status = trim($_GET['status'] ?? '');
$filter_type = trim($_GET['type'] ?? '');

$sql = "
    SELECT r.*, u.name as applicant_name, u.role as applicant_role, u.email as applicant_email, 
           c.name as class_name, p.name as processor_name
    FROM service_requests r
    JOIN users u ON r.user_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    LEFT JOIN users p ON r.processed_by = p.id
    WHERE 1=1
";
$params = [];

if (!$is_staff) {
    if ($user_role === 'orang_tua') {
        $sql .= " AND (r.user_id = ? OR r.user_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?))";
        $params[] = $user_id;
        $params[] = $user_id;
    } else {
        $sql .= " AND r.user_id = ?";
        $params[] = $user_id;
    }
}

if ($search !== '') {
    $sql .= " AND (u.name LIKE ? OR r.recipient_name LIKE ? OR r.recipient_organization LIKE ? OR r.request_type LIKE ? OR r.notes LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($filter_status !== '' && in_array($filter_status, ['menunggu', 'diproses', 'selesai', 'ditolak', 'dibatalkan'], true)) {
    $sql .= " AND r.status = ?";
    $params[] = $filter_status;
}

if ($filter_type !== '') {
    $sql .= " AND r.request_type = ?";
    $params[] = $filter_type;
}

$sql .= " ORDER BY r.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests_list = $stmt->fetchAll();

// Hitung Ringkasan Statistik
if ($is_staff) {
    $stats_total = $pdo->query("SELECT COUNT(*) FROM service_requests")->fetchColumn();
    $stats_pending = $pdo->query("SELECT COUNT(*) FROM service_requests WHERE status = 'menunggu'")->fetchColumn();
    $stats_process = $pdo->query("SELECT COUNT(*) FROM service_requests WHERE status = 'diproses'")->fetchColumn();
    $stats_done = $pdo->query("SELECT COUNT(*) FROM service_requests WHERE status = 'selesai'")->fetchColumn();
} else {
    if ($user_role === 'orang_tua') {
        $stmt_st = $pdo->prepare("
            SELECT status, COUNT(*) as cnt 
            FROM service_requests 
            WHERE (user_id = ? OR user_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?)) 
            GROUP BY status
        ");
        $stmt_st->execute([$user_id, $user_id]);
    } else {
        $stmt_st = $pdo->prepare("SELECT status, COUNT(*) as cnt FROM service_requests WHERE user_id = ? GROUP BY status");
        $stmt_st->execute([$user_id]);
    }
    $user_stats = $stmt_st->fetchAll(PDO::FETCH_KEY_PAIR);
    $stats_total = array_sum($user_stats);
    $stats_pending = $user_stats['menunggu'] ?? 0;
    $stats_process = $user_stats['diproses'] ?? 0;
    $stats_done = $user_stats['selesai'] ?? 0;
}

// Identifikasi Clearance Siswa untuk Siswa / Orang Tua
$clearance_student_id = 0;
if ($user_role === 'siswa') {
    $clearance_student_id = $user_id;
} elseif ($user_role === 'orang_tua') {
    $stmt_ch = $pdo->prepare("SELECT student_id FROM parent_students WHERE parent_id = ? LIMIT 1");
    $stmt_ch->execute([$user_id]);
    $clearance_student_id = (int)($stmt_ch->fetchColumn() ?: 0);
}
$student_clearance = ($clearance_student_id > 0) ? getStudentClearanceStatus($pdo, $clearance_student_id) : null;

$page_title = __t('surat.requests.title', 'Layanan Surat Tata Usaha');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white flex items-center gap-2">
            <span class="text-blue-400"><i class="fa-solid fa-envelope-open-text"></i></span> <?= htmlspecialchars(__t('surat.requests.title', 'Layanan Surat Tata Usaha')) ?>
        </h1>
        <p class="mt-1 text-sm text-slate-400">
            <?= $is_staff ? htmlspecialchars(__t('surat.requests.subtitle.staff', 'Kelola permohonan surat siswa, terbitkan surat resmi, dan cetak dokumen berkop resmi sekolah.')) : htmlspecialchars(__t('surat.requests.subtitle.requester', 'Ajukan surat keterangan aktif, SKBB, bebas tanggungan 3-in-1, dispensasi, dan izin sakit resmi sekolah.')) ?>
        </p>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
        <?php if ($is_staff): ?>
            <button onclick="document.getElementById('modalStaffLetter').classList.remove('hidden')" 
                    class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
                <i class="fa-solid fa-file-circle-plus"></i> <?= htmlspecialchars(__t('surat.requests.action.issue_official', 'Terbitkan Surat Resmi')) ?>
            </button>
            <button onclick="document.getElementById('modalLetterCatalog').classList.remove('hidden')" 
                    class="rounded-xl border border-blue-500/30 bg-blue-500/10 hover:bg-blue-500/20 px-3.5 py-2.5 text-sm font-semibold text-blue-300 transition flex items-center gap-2 cursor-pointer"
                    title="<?= htmlspecialchars(__t('surat.requests.action.catalog_title_attr', 'Lihat 20 master format surat terstandarisasi'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-book-bookmark"></i> <?= htmlspecialchars(__t('surat.requests.action.catalog', 'Standar 20 Surat TU')) ?>
            </button>
            <a href="archives.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-sm font-semibold text-slate-300 transition flex items-center gap-2">
                <i class="fa-solid fa-box-archive"></i> <?= htmlspecialchars(__t('surat.requests.action.archives', 'Arsip Surat Keluar')) ?>
            </a>
            <a href="letter_registry.php" class="rounded-xl border border-cyan-500/30 bg-cyan-500/10 hover:bg-cyan-500/20 px-3.5 py-2.5 text-sm font-semibold text-cyan-300 transition flex items-center gap-2">
                <i class="fa-solid fa-hashtag"></i> <?= htmlspecialchars(__t('surat.requests.action.registry', 'Register Nomor Surat')) ?>
            </a>
            <a href="../presensi/attendance_report.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-sm font-semibold text-slate-300 transition flex items-center gap-2">
                <i class="fa-solid fa-file-invoice"></i> <?= htmlspecialchars(__t('surat.requests.action.attendance', 'Laporan Presensi TU')) ?>
            </a>
        <?php else: ?>
            <button onclick="document.getElementById('modalCreateRequest').classList.remove('hidden')" 
                    class="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-blue-500/20 transition cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('surat.requests.action.new_request', 'Ajukan Permohonan Surat')) ?>
            </button>
        <?php endif; ?>
    </div>
</div>

<!-- Alert Notifikasi -->
<?php if ($message !== ''): ?>
    <div class="mb-6 rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
        <div class="flex items-center gap-3">
            <span><i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-amber-400' ?>"></i></span>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <button onclick="this.parentElement.remove()" class="text-xs font-semibold opacity-70 hover:opacity-100 cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
    </div>
<?php endif; ?>

<!-- ========================================================= -->
<!-- WIDGET INTEGRASI FASE 1: STATUS BEBAS TANGGUNGAN TERPADU 3-IN-1 -->
<!-- ========================================================= -->
<?php if ($student_clearance): ?>
    <div class="mb-8 rounded-3xl border border-white/10 bg-gradient-to-r from-slate-900/90 via-slate-900/70 to-blue-950/40 p-5 sm:p-6 shadow-xl backdrop-blur">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-4 border-b border-white/10">
            <div>
                <span class="inline-flex items-center gap-1.5 rounded-full border border-blue-500/30 bg-blue-500/10 px-3 py-1 text-xs font-bold text-blue-400">
                    <i class="fa-solid fa-shield-halved"></i> <?= htmlspecialchars(__t('surat.requests.clearance.badge', 'One-Stop Student Clearance (3-in-1)')) ?>
                </span>
                <h3 class="text-base sm:text-lg font-bold text-white mt-2">
                    <?= htmlspecialchars(__t('surat.requests.clearance.title', 'Status Bebas Tanggungan Siswa')) ?>
                </h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.clearance.description', 'Pengecekan otomatis real-time lintas modul Perpustakaan, Keuangan (SPP), dan Bimbingan Konseling.')) ?></p>
            </div>
            <div>
                <?php if ($student_clearance['is_cleared']): ?>
                    <span class="inline-flex items-center gap-2 rounded-2xl border border-emerald-500/40 bg-emerald-500/20 px-4 py-2 text-xs font-black uppercase text-emerald-300 shadow-lg shadow-emerald-500/10">
                        <i class="fa-solid fa-circle-check text-base"></i> <?= htmlspecialchars(__t('surat.requests.clearance.all_clear', 'All Clear (Bebas Tanggungan)')) ?>
                    </span>
                <?php else: ?>
                    <span class="inline-flex items-center gap-2 rounded-2xl border border-rose-500/40 bg-rose-500/20 px-4 py-2 text-xs font-black uppercase text-rose-300 shadow-lg shadow-rose-500/10">
                        <i class="fa-solid fa-triangle-exclamation text-base"></i> <?= htmlspecialchars(__t('surat.requests.clearance.has_obligations', 'Ada Tanggungan Aktif')) ?>
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-4">
            <!-- 1. Perpustakaan -->
            <div class="rounded-2xl border <?= $student_clearance['library']['status'] ? 'border-emerald-500/20 bg-emerald-500/5' : 'border-rose-500/20 bg-rose-500/5' ?> p-4">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold <?= $student_clearance['library']['status'] ? 'text-emerald-400' : 'text-rose-400' ?> flex items-center gap-1.5">
                        <i class="fa-solid fa-book"></i> <?= htmlspecialchars(__t('surat.requests.clearance.library', 'Perpustakaan')) ?>
                    </span>
                    <i class="fa-solid <?= $student_clearance['library']['status'] ? 'fa-check text-emerald-400' : 'fa-xmark text-rose-400' ?>"></i>
                </div>
                <p class="text-sm font-bold text-white mt-2">
                    <?= $student_clearance['library']['status'] ? htmlspecialchars(__t('surat.requests.clearance.library_clear', 'Bebas Pustaka')) : htmlspecialchars(__tf('surat.requests.clearance.books_borrowed', ['count' => $student_clearance['library']['active_loans']], ':count Buku Dipinjam')) ?>
                </p>
                <p class="text-[11px] text-slate-400 mt-0.5">
                    <?= $student_clearance['library']['fines'] > 0 ? htmlspecialchars(__tf('surat.requests.clearance.library_fine', ['amount' => number_format($student_clearance['library']['fines'], 0, ',', '.')], 'Denda: Rp :amount')) : htmlspecialchars(__t('surat.requests.clearance.library_no_fine', 'Tidak ada tunggakan buku / denda')) ?>
                </p>
            </div>

            <!-- 2. Keuangan SPP -->
            <div class="rounded-2xl border <?= $student_clearance['finance']['status'] ? 'border-emerald-500/20 bg-emerald-500/5' : 'border-rose-500/20 bg-rose-500/5' ?> p-4">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold <?= $student_clearance['finance']['status'] ? 'text-emerald-400' : 'text-rose-400' ?> flex items-center gap-1.5">
                        <i class="fa-solid fa-wallet"></i> <?= htmlspecialchars(__t('surat.requests.clearance.finance', 'Keuangan (SPP)')) ?>
                    </span>
                    <i class="fa-solid <?= $student_clearance['finance']['status'] ? 'fa-check text-emerald-400' : 'fa-xmark text-rose-400' ?>"></i>
                </div>
                <p class="text-sm font-bold text-white mt-2">
                    <?= $student_clearance['finance']['status'] ? htmlspecialchars(__t('surat.requests.clearance.finance_paid', 'Lunas (Nihil)')) : htmlspecialchars(__tf('surat.requests.clearance.finance_arrears', ['amount' => number_format($student_clearance['finance']['total_unpaid'], 0, ',', '.')], 'Tunggakan: Rp :amount')) ?>
                </p>
                <p class="text-[11px] text-slate-400 mt-0.5">
                    <?= $student_clearance['finance']['unpaid_bills'] > 0 ? htmlspecialchars(__tf('surat.requests.clearance.unpaid_bills', ['count' => $student_clearance['finance']['unpaid_bills']], ':count tagihan belum dibayar')) : htmlspecialchars(__t('surat.requests.clearance.all_bills_paid', 'Seluruh tagihan sekolah lunas')) ?>
                </p>
            </div>

            <!-- 3. Bimbingan Konseling -->
            <div class="rounded-2xl border <?= $student_clearance['counseling']['status'] ? 'border-emerald-500/20 bg-emerald-500/5' : 'border-amber-500/20 bg-amber-500/5' ?> p-4">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold <?= $student_clearance['counseling']['status'] ? 'text-emerald-400' : 'text-amber-400' ?> flex items-center gap-1.5">
                        <i class="fa-solid fa-handshake-angle"></i> <?= htmlspecialchars(__t('surat.requests.clearance.counseling', 'Kedisiplinan BK')) ?>
                    </span>
                    <i class="fa-solid <?= $student_clearance['counseling']['status'] ? 'fa-check text-emerald-400' : 'fa-triangle-exclamation text-amber-400' ?>"></i>
                </div>
                <p class="text-sm font-bold text-white mt-2">
                    <?= $student_clearance['counseling']['status'] ? htmlspecialchars(__t('surat.requests.clearance.counseling_clear', 'Tertib & Memenuhi Syarat')) : htmlspecialchars(__tf('surat.requests.clearance.counseling_points', ['points' => $student_clearance['counseling']['points']], 'Poin Pelanggaran: :points')) ?>
                </p>
                <p class="text-[11px] text-slate-400 mt-0.5">
                    <?= htmlspecialchars(__tf('surat.requests.clearance.counseling_summary', ['achievements' => $student_clearance['counseling']['achievements'], 'violations' => $student_clearance['counseling']['violations']], ':achievements Prestasi tercatat, :violations catatan kedisiplinan')) ?>
                </p>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Kartu Ringkasan Status Surat -->
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-slate-400"><?= htmlspecialchars(__t('surat.requests.stats.total', 'Total Berkas')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-blue-500/20 text-blue-400"><i class="fa-solid fa-folder-open text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stats_total) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('surat.requests.stats.total_hint', 'Semua permohonan & penerbitan')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-amber-400"><?= htmlspecialchars(__t('surat.requests.stats.pending', 'Menunggu Review')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400"><i class="fa-solid fa-clock text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stats_pending) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('surat.requests.stats.pending_hint', 'Menanti verifikasi Staf TU')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-cyan-400"><?= htmlspecialchars(__t('surat.requests.stats.process', 'Sedang Diproses')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-cyan-500/20 text-cyan-400"><i class="fa-solid fa-spinner text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stats_process) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('surat.requests.stats.process_hint', 'Dalam penyusunan berkas')) ?></span>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 shadow-lg backdrop-blur">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-emerald-400"><?= htmlspecialchars(__t('surat.requests.stats.done', 'Selesai / Terbit')) ?></span>
            <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-500/20 text-emerald-400"><i class="fa-solid fa-circle-check text-xs"></i></span>
        </div>
        <p class="text-2xl font-black text-white mt-2"><?= number_format($stats_done) ?></p>
        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('surat.requests.stats.done_hint', 'Siap dicetak / disimpan PDF')) ?></span>
    </div>
</div>

<!-- Filter dan Pencarian -->
<div class="mb-6 rounded-2xl border border-white/10 bg-slate-900/60 p-4">
    <form method="GET" class="flex flex-col md:flex-row gap-3">
        <div class="flex-1">
            <input 
                type="text" 
                name="search" 
                value="<?= htmlspecialchars($search) ?>" 
                placeholder="<?= htmlspecialchars(__t('surat.requests.filter.search_placeholder', 'Cari nama siswa, jenis surat, atau keterangan...')) ?>" 
                class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white placeholder-slate-500 outline-none focus:border-blue-500"
            >
        </div>

        <div class="md:w-44">
            <select name="status" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-blue-500">
                <option value=""><?= htmlspecialchars(__t('surat.requests.filter.all_status', 'Semua Status')) ?></option>
                <option value="menunggu" <?= $filter_status === 'menunggu' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.requests.status.pending', 'Menunggu')) ?></option>
                <option value="diproses" <?= $filter_status === 'diproses' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.requests.status.process', 'Diproses')) ?></option>
                <option value="selesai" <?= $filter_status === 'selesai' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.requests.status.done', 'Selesai')) ?></option>
                <option value="ditolak" <?= $filter_status === 'ditolak' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.requests.status.rejected', 'Ditolak')) ?></option>
                <option value="dibatalkan" <?= $filter_status === 'dibatalkan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('surat.requests.status.cancelled', 'Dibatalkan')) ?></option>
            </select>
        </div>

        <div class="md:w-56">
            <select name="type" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-blue-500 truncate">
                <option value=""><?= htmlspecialchars(__tf('surat.requests.filter.all_types', ['count' => count($official_letter_types)], 'Semua Jenis Surat (:count Format)')) ?></option>
                <?php foreach ($letter_categories as $cat_title => $items): ?>
                    <optgroup label="<?= htmlspecialchars($cat_title) ?>">
                        <?php foreach ($items as $t => $desc): ?>
                            <option value="<?= htmlspecialchars($t) ?>" <?= $filter_type === $t ? 'selected' : '' ?>><?= htmlspecialchars($t) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="flex gap-2">
            <button type="submit" class="rounded-xl bg-slate-800 hover:bg-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-magnifying-glass text-xs"></i> <?= htmlspecialchars(__t('surat.requests.filter.apply', 'Filter')) ?>
            </button>
            <?php if ($search !== '' || $filter_status !== '' || $filter_type !== ''): ?>
                <a href="requests.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-sm font-semibold text-slate-400 transition">
                    <?= htmlspecialchars(__t('surat.requests.filter.reset', 'Reset')) ?>
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Tabel Permohonan & Penerbitan Surat -->
<div class="overflow-hidden rounded-3xl border border-white/10 bg-slate-900/60 shadow-2xl backdrop-blur">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm text-slate-300">
            <thead class="border-b border-white/10 bg-white/5 text-xs uppercase tracking-wider text-slate-400">
                <tr>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('surat.requests.table.letter_type', 'Jenis Surat')) ?><</th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('surat.requests.table.applicant', 'Siswa / Pemohon')) ?><</th>
                    <th class="px-4 py-4 font-semibold"><?= htmlspecialchars(__t('surat.requests.table.purpose_date', 'Tgl Keperluan')) ?><</th>
                    <th class="px-6 py-4 font-semibold text-center"><?= htmlspecialchars(__t('surat.requests.table.status', 'Status')) ?><</th>
                    <th class="px-6 py-4 font-semibold"><?= htmlspecialchars(__t('surat.requests.table.created_at', 'Waktu Buat')) ?><</th>
                    <th class="px-6 py-4 font-semibold text-right"><?= htmlspecialchars(__t('surat.requests.table.actions', 'Aksi & Dokumen')) ?><</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                <?php if (empty($requests_list)): ?>
                    <tr>
                        <td colspan="6" class="py-12 text-center text-slate-400 text-sm">
                            <?= htmlspecialchars(__t('surat.requests.table.empty', 'Tidak ada arsip atau permohonan surat yang sesuai kriteria.')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php $clearance_cache = []; $bk_points_cache = []; ?>
                    <?php foreach ($requests_list as $r): ?>
                        <tr class="hover:bg-white/[0.02] transition">
                            <td class="px-6 py-4">
                                <div class="font-semibold text-white flex items-center gap-2">
                                    <span><?= htmlspecialchars($r['request_type']) ?></span>
                                    <?php 
                                    $is_clearance_letter = (stripos($r['request_type'], 'Bebas Tanggungan') !== false || stripos($r['request_type'], 'Lulus') !== false || stripos($r['request_type'], 'SKL') !== false || stripos($r['request_type'], 'Pindah') !== false);
                                    if ($is_clearance_letter && $r['applicant_role'] === 'siswa'): 
                                        $clearance_uid = (int)$r['user_id'];
                                        if (!isset($clearance_cache[$clearance_uid])) {
                                            $clearance_cache[$clearance_uid] = getStudentClearanceStatus($pdo, $clearance_uid);
                                        }
                                        $row_clearance = $clearance_cache[$clearance_uid];
                                    ?>
                                        <?php if ($row_clearance['is_cleared']): ?>
                                            <span class="inline-flex items-center gap-1 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0.5 text-[10px] font-bold text-emerald-400" title="<?= htmlspecialchars(__t('surat.requests.badge.clearance_title_attr', 'Verifikasi 3-in-1: Bebas Pustaka, SPP Lunas, BK Bersih'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-shield-check"></i> <?= htmlspecialchars(__t('surat.requests.badge.clearance_clear', '3-in-1 Clear')) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="inline-flex items-center gap-1 rounded-md border border-rose-500/30 bg-rose-500/10 px-1.5 py-0.5 text-[10px] font-bold text-rose-400" title="<?= htmlspecialchars(__t('surat.requests.badge.clearance_blocked_title_attr', 'Terdapat tanggungan aktif: Perpustakaan / SPP / BK'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__t('surat.requests.badge.clearance_blocked', 'Ada Tanggungan')) ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <?php 
                                    $is_skbb_row = (stripos($r['request_type'], 'Berkelakuan Baik') !== false || stripos($r['request_type'], 'SKBB') !== false);
                                    if ($is_skbb_row && $r['applicant_role'] === 'siswa'):
                                        $bk_uid = (int)$r['user_id'];
                                        if (!isset($bk_points_cache[$bk_uid])) {
                                            $stmt_bk_row = $pdo->prepare("SELECT COALESCE(SUM(points), 0) as pts FROM counseling_records WHERE student_id = ? AND type = 'pelanggaran'");
                                            $stmt_bk_row->execute([$bk_uid]);
                                            $bk_points_cache[$bk_uid] = (int)$stmt_bk_row->fetchColumn();
                                        }
                                        $bk_pts_row = $bk_points_cache[$bk_uid];
                                    ?>
                                        <?php if ($bk_pts_row === 0): ?>
                                            <span class="inline-flex items-center gap-1 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0.5 text-[10px] font-bold text-emerald-400" title="<?= htmlspecialchars(__t('surat.requests.badge.bk_clean_title_attr', 'Rekam disiplin bersih: 0 Poin'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-certificate"></i> <?= htmlspecialchars(__t('surat.requests.badge.bk_clean', 'Disiplin Bersih (0 Poin)')) ?>
                                            </span>
                                        <?php elseif ($bk_pts_row < 30): ?>
                                            <span class="inline-flex items-center gap-1 rounded-md border border-amber-500/30 bg-amber-500/10 px-1.5 py-0.5 text-[10px] font-bold text-amber-400" title="<?= htmlspecialchars(__t('surat.requests.badge.bk_minor_title_attr', 'Ada catatan pelanggaran ringan'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-circle-exclamation"></i> <?= htmlspecialchars(__tf('surat.requests.badge.bk_points', ['points' => $bk_pts_row], ':points Poin Pelanggaran')) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="inline-flex items-center gap-1 rounded-md border border-rose-500/30 bg-rose-500/10 px-1.5 py-0.5 text-[10px] font-bold text-rose-400" title="<?= htmlspecialchars(__t('surat.requests.badge.bk_verify_title_attr', 'Pelanggaran akumulatif: Perlu verifikasi Guru BK'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__tf('surat.requests.badge.bk_verify', ['points' => $bk_pts_row], ':points Poin (Perlu Verifikasi BK)')) ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($r['notes'])): ?>
                                    <div class="text-xs text-slate-400 mt-1 italic pl-9">
                                        "<?= htmlspecialchars($r['notes']) ?>"
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($r['attachment_url'])): ?>
                                    <div class="pl-9 mt-1">
                                        <a href="<?= htmlspecialchars(resolveAssetUrl($r['attachment_url'], '../../')) ?>" target="_blank" class="inline-flex items-center gap-1 text-[11px] text-blue-400 hover:underline">
                                            <i class="fa-solid fa-paperclip"></i> <?= htmlspecialchars(__t('surat.requests.row.attachment', 'Lampiran Berkas')) ?> <i class="fa-solid fa-arrow-up-right-from-square text-[9px] ml-0.5"></i>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-4">
                                <div class="font-semibold text-slate-100"><?= htmlspecialchars($r['recipient_name'] ?: ($r['recipient_organization'] ?: $r['applicant_name'])) ?></div>
                                <?php if (!empty($r['recipient_organization']) && !empty($r['recipient_name'])): ?><div class="text-xs text-slate-400"><?= htmlspecialchars($r['recipient_organization']) ?></div><?php endif; ?>
                                <div class="text-xs text-slate-400 flex items-center gap-2 mt-0.5">
                                    <?php if (!empty($r['class_name'])): ?>
                                        <span class="text-cyan-300 font-medium"><?= htmlspecialchars($r['class_name']) ?></span>
                                    <?php endif; ?>
                                    <span class="inline-flex items-center rounded border px-1.5 py-0.2 text-[10px] <?= getRoleBadge($r['applicant_role']) ?>">
                                        <?= htmlspecialchars(getRoleLabel($r['applicant_role'])) ?>
                                    </span>
                                </div>
                            </td>
                            <td class="px-4 py-4 text-xs font-mono text-slate-300">
                                <?= $r['target_date'] ? date('d M Y', strtotime($r['target_date'])) : '-' ?>
                            </td>
                            <td class="px-6 py-4 text-center">
                                <span class="inline-flex items-center rounded-lg border px-2.5 py-1 text-xs font-semibold uppercase tracking-wider <?= getStatusBadge($r['status']) ?>">
                                    <?= htmlspecialchars($r['status']) ?>
                                </span>
                                <?php if (!empty($r['processor_name'])): ?>
                                    <div class="text-[10px] text-slate-500 mt-1 font-mono"><?= htmlspecialchars(__t('surat.requests.row.officer', 'Petugas')) ?>: <?= htmlspecialchars($r['processor_name']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($r['rejection_notes'])): ?>
                                    <div class="text-[10px] text-rose-300/90 mt-1 max-w-[180px] whitespace-normal"><?= htmlspecialchars((string)$r['rejection_notes']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-4 text-xs text-slate-400 font-mono">
                                <?= date('d M Y, H:i', strtotime($r['created_at'])) ?>
                            </td>
                            <td class="px-6 py-4 text-right">
                                <div class="flex items-center justify-end gap-1.5 flex-wrap">
                                    <?php if ($r['status'] === 'selesai'): ?>
                                        <a href="request_print.php?id=<?= $r['id'] ?>" target="_blank" 
                                           class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3 py-1.5 text-xs font-bold text-emerald-300 transition inline-flex items-center gap-1.5 cursor-pointer shadow-sm">
                                            <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('surat.requests.action.print', 'Cetak Surat')) ?>
                                        </a>
                                    <?php endif; ?>

                                    <?php if ($is_staff): ?>
                                        <?php if ($r['status'] === 'menunggu'): ?>
                                            <form method="POST" class="inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="update_request_status">
                                                <input type="hidden" name="update_id" value="<?= $r['id'] ?>">
                                                <input type="hidden" name="new_status" value="diproses">
                                                <button type="submit" class="rounded-xl border border-blue-500/30 bg-blue-500/10 px-2.5 py-1.5 text-xs font-medium text-blue-300 hover:bg-blue-500/20 transition cursor-pointer" title="<?= htmlspecialchars(__t('surat.requests.action.process_title_attr', 'Ubah status ke Diproses'), ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= htmlspecialchars(__t('surat.requests.action.process', 'Proses')) ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($r['status'], ['menunggu', 'diproses'], true)): ?>
                                            <form method="POST" class="inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="update_request_status">
                                                <input type="hidden" name="update_id" value="<?= $r['id'] ?>">
                                                <input type="hidden" name="new_status" value="selesai">
                                                <button type="submit" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1.5 text-xs font-medium text-emerald-300 hover:bg-emerald-500/20 transition cursor-pointer" title="<?= htmlspecialchars(__t('surat.requests.action.approve_title_attr', 'Setujui & Terbitkan'), ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= htmlspecialchars(__t('surat.requests.action.approve', 'Setujui')) ?>
                                                </button>
                                            </form>
                                            <button type="button" onclick="openRejectModal(<?= (int)$r['id'] ?>)" class="rounded-xl border border-rose-500/30 bg-rose-500/10 px-2.5 py-1.5 text-xs font-medium text-rose-300 hover:bg-rose-500/20 transition cursor-pointer" title="<?= htmlspecialchars(__t('surat.requests.action.reject_title_attr', 'Tolak Permohonan'), ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars(__t('surat.requests.action.reject', 'Tolak')) ?>
                                            </button>
                                        <?php endif; ?>
                                    <?php elseif (in_array($r['status'], ['menunggu', 'diproses'], true)): ?>
                                        <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('surat.requests.confirm.cancel', 'Batalkan permohonan surat ini?')), ENT_QUOTES, 'UTF-8') ?>);">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="cancel_request">
                                            <input type="hidden" name="cancel_id" value="<?= $r['id'] ?>">
                                            <button type="submit" class="rounded-xl border border-slate-500/30 bg-slate-500/10 px-2.5 py-1.5 text-xs font-medium text-slate-300 hover:bg-slate-500/20 transition cursor-pointer" title="<?= htmlspecialchars(__t('surat.requests.action.cancel_title_attr', 'Batalkan Permohonan'), ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars(__t('surat.requests.action.cancel', 'Batalkan')) ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: TERBITKAN SURAT RESMI LANGSUNG (KHUSUS STAF / TU) -->
<!-- ========================================================= -->
<?php if ($is_staff): ?>
<div id="modalStaffLetter" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-blue-400"><i class="fa-solid fa-file-circle-plus"></i></span> <?= htmlspecialchars(__t('surat.requests.staff.modal_title', 'Terbitkan Surat Resmi Sekolah')) ?>
            </h3>
            <button onclick="document.getElementById('modalStaffLetter').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4" id="staffLetterForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="staff_create_letter">

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.staff.recipient_type', 'Jenis penerima')) ?></label>
                <select name="recipient_mode" id="staffRecipientMode" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white">
                    <option value="existing"><?= htmlspecialchars(__t('surat.requests.staff.recipient_existing', 'Akun siswa/guru/staf')) ?></option>
                    <option value="external"><?= htmlspecialchars(__t('surat.requests.staff.recipient_external', 'Pihak/instansi eksternal (surat edaran/kerja sama)')) ?></option>
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.staff.owner_label', 'Pilih pemilik/subjek dokumen *')) ?></label>
                <select name="recipient_id" id="staffExistingRecipient" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                    <option value=""><?= htmlspecialchars(__t('surat.requests.staff.recipient_placeholder', '-- Pilih Penerima Surat Resmi --')) ?></option>
                    <optgroup label="<?= htmlspecialchars(__t('surat.requests.staff.optgroup_students', 'Peserta Didik (Siswa Aktif)')) ?>">
                        <?php foreach ($students_list as $st): ?>
                            <option value="<?= $st['id'] ?>">
                                <?= htmlspecialchars($st['name']) ?> (<?= htmlspecialchars(__t('surat.requests.staff.option_class', 'Kelas')) ?>: <?= htmlspecialchars($st['class_name'] ?? __t('surat.requests.staff.no_class', 'Belum ada kelas')) ?> | NISN: <?= htmlspecialchars($st['nisn'] ?: '-') ?>)
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="<?= htmlspecialchars(__t('surat.requests.staff.optgroup_staff', 'Pendidik & Tenaga Kependidikan (Guru / Staf)')) ?>">
                        <?php foreach ($staff_teachers_list as $tc): ?>
                            <option value="<?= $tc['id'] ?>">
                                [<?= strtoupper($tc['role']) ?>] <?= htmlspecialchars($tc['name']) ?> (<?= htmlspecialchars($tc['email'] ?? '-') ?>)
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>
            </div>
            <div id="externalRecipientFields" class="hidden space-y-3 rounded-xl border border-cyan-500/20 bg-cyan-500/5 p-3">
                <p class="text-xs text-cyan-200"><?= htmlspecialchars(__t('surat.requests.staff.external_note', 'Data pihak tujuan dicantumkan sebagai penerima surat. Untuk dokumen organisasi ini, akun staf penerbit tercatat sebagai pemilik record internal.')) ?></p>
                <label class="block text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.external_name', 'Nama penerima (opsional jika nama instansi diisi)')) ?><input name="external_recipient_name" maxlength="200" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="block text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.external_org', 'Nama instansi/organisasi')) ?><input name="external_recipient_organization" maxlength="200" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="block text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.external_address', 'Alamat tujuan')) ?><input name="external_recipient_address" maxlength="1000" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__tf('surat.requests.staff.letter_type_label', ['count' => count($official_letter_types)], 'Jenis Surat Resmi (:count format) *')) ?></label>
                <select id="staffLetterTypeSelect" name="request_type" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                    <option value=""><?= htmlspecialchars(__t('surat.requests.staff.letter_type_placeholder', '-- Pilih Jenis Surat Resmi --')) ?></option>
                    <?php foreach ($letter_categories as $cat_title => $items): ?>
                        <optgroup label="<?= htmlspecialchars($cat_title) ?>">
                            <?php foreach ($items as $type_name => $type_desc): ?>
                                <option value="<?= htmlspecialchars($type_name) ?>"><?= htmlspecialchars($type_name) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.staff.letter_date', 'Tanggal Surat / Tanggal Keperluan *')) ?></label>
                <input type="date" name="target_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.staff.notes_label', 'Keterangan / Keperluan / Catatan Tambahan')) ?></label>
                <textarea name="notes" rows="3" placeholder="<?= htmlspecialchars(__t('surat.requests.staff.notes_placeholder', 'Contoh: Pengurusan Beasiswa KIP-K / Panggilan Orang Tua terkait kehadiran / Mutasi ke SMAN 1 Jakarta...')) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"></textarea>
                <p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('surat.requests.staff.notes_hint', 'Isian ini akan otomatis dicetak ke dalam paragraf isi surat dinas resmi.')) ?></p>
            </div>
            <div id="staffDomicileFields" class="hidden">
                <label class="block text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.domicile_label', 'Alamat sesuai data yang diverifikasi')) ?><input name="domicile_address" maxlength="1000" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <div id="staffIncomeFields" class="hidden grid gap-3 sm:grid-cols-2">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.guardian_name', 'Nama orang tua/wali')) ?><input name="guardian_name" maxlength="150" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.monthly_income', 'Penghasilan per bulan (rupiah)')) ?><input name="monthly_income" inputmode="numeric" pattern="[0-9]{1,12}" maxlength="12" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400 sm:col-span-2"><?= htmlspecialchars(__t('surat.requests.staff.income_source', 'Sumber penghasilan')) ?><input name="income_source" maxlength="200" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <div id="staffSkpiFields" class="hidden grid gap-3 sm:grid-cols-2 rounded-xl border border-cyan-500/20 bg-cyan-500/5 p-3">
                <p class="sm:col-span-2 text-xs text-cyan-200"><?= htmlspecialchars(__t('surat.requests.staff.skpi_note', 'Ralat data dokumen: isi nilai yang tercatat keliru dan nilai yang seharusnya.')) ?></p>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.skpi_old_name', 'Nama semula')) ?><input name="skpi_old_name" maxlength="150" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.skpi_new_name', 'Nama seharusnya')) ?><input name="skpi_new_name" maxlength="150" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.skpi_old_nisn', 'NISN semula')) ?><input name="skpi_old_nisn" maxlength="30" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.skpi_new_nisn', 'NISN seharusnya')) ?><input name="skpi_new_nisn" maxlength="30" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <div id="staffRankingFields" class="hidden grid gap-3 sm:grid-cols-3">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.ranking_position', 'Peringkat')) ?><input name="ranking_position" maxlength="20" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.ranking_average', 'Rata-rata nilai')) ?><input name="ranking_average" maxlength="10" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.ranking_predicate', 'Predikat')) ?><input name="ranking_predicate" maxlength="40" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <div id="staffBapFields" class="hidden grid gap-3 sm:grid-cols-3">
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.bap_registered', 'Peserta terdaftar')) ?><input name="bap_registered" inputmode="numeric" pattern="[0-9]{1,6}" maxlength="6" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.bap_present', 'Peserta hadir')) ?><input name="bap_present" inputmode="numeric" pattern="[0-9]{1,6}" maxlength="6" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
                <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.staff.bap_absent', 'Peserta absen')) ?><input name="bap_absent" inputmode="numeric" pattern="[0-9]{1,6}" maxlength="6" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white"></label>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.staff.attachment', 'Lampiran pendukung (wajib untuk SKTM)')) ?></label>
                <input type="file" name="attachment_file" accept=".pdf,.jpg,.jpeg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-300">
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalStaffLetter').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('surat.requests.action.cancel_modal', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-blue-500/25 cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-stamp"></i> <?= htmlspecialchars(__t('surat.requests.staff.submit', 'Terbitkan & Siapkan Cetak')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================= -->
<!-- MODAL: KATALOG & STANDAR 20 SURAT DINAS RESMI TATA USAHA  -->
<!-- ========================================================= -->
<div id="modalLetterCatalog" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-4xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <div>
                <h3 class="text-lg font-bold text-white flex items-center gap-2">
                    <span class="text-blue-400"><i class="fa-solid fa-book-bookmark"></i></span> <?= htmlspecialchars(__t('surat.requests.catalog.modal_title', 'Katalog Dokumen & Surat Dinas Tata Usaha')) ?>
                </h3>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('surat.requests.catalog.description', 'Format bantu administrasi sekolah; isi dan kewenangan penandatangan harus ditinjau sebelum dokumen digunakan.')) ?></p>
            </div>
            <button onclick="document.getElementById('modalLetterCatalog').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <div class="space-y-6">
            <?php foreach ($letter_categories as $cat_name => $cat_items): ?>
                <div class="rounded-2xl border border-white/10 bg-white/5 p-4 sm:p-5">
                    <h4 class="text-sm font-bold text-blue-400 flex items-center gap-2 mb-3">
                        <i class="fa-solid fa-folder-closed text-xs"></i> <?= htmlspecialchars($cat_name) ?>
                        <span class="ml-auto text-[11px] px-2 py-0.5 rounded-full bg-blue-500/20 text-blue-300 font-mono"><?= htmlspecialchars(__tf('surat.requests.catalog.doc_count', ['count' => count($cat_items)], ':count Dokumen')) ?></span>
                    </h4>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <?php foreach ($cat_items as $l_title => $l_desc): ?>
                            <div class="p-3.5 rounded-xl border border-white/5 bg-slate-950/60 hover:border-blue-500/40 transition flex flex-col justify-between gap-2">
                                <div>
                                    <h5 class="text-xs font-bold text-white flex items-center gap-1.5">
                                        <i class="fa-regular fa-file-lines text-slate-400"></i> <?= htmlspecialchars($l_title) ?>
                                    </h5>
                                    <p class="text-[11px] text-slate-400 mt-1 leading-relaxed"><?= htmlspecialchars($l_desc) ?></p>
                                </div>
                                <div class="pt-2 border-t border-white/5 flex items-center justify-between">
                                    <span class="text-[10px] text-slate-500 font-mono"><?= htmlspecialchars(__t('surat.requests.catalog.valid_format', 'Format Dinas Sah')) ?></span>
                                    <button type="button" 
                                            onclick="openStaffLetterWithType('<?= htmlspecialchars(addslashes($l_title)) ?>')" 
                                            class="text-[11px] text-blue-400 hover:text-blue-300 font-semibold flex items-center gap-1 cursor-pointer">
                                        <span><?= htmlspecialchars(__t('surat.requests.catalog.issue', 'Terbitkan')) ?></span> <i class="fa-solid fa-arrow-right text-[9px]"></i>
                                    </button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="mt-6 flex justify-end pt-4 border-t border-white/10">
            <button type="button" onclick="document.getElementById('modalLetterCatalog').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-5 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                <?= htmlspecialchars(__t('surat.requests.catalog.close', 'Tutup Katalog')) ?>
            </button>
        </div>
    </div>
</div>

<script>
function openStaffLetterWithType(letterType) {
    document.getElementById('modalLetterCatalog').classList.add('hidden');
    var selectEl = document.getElementById('staffLetterTypeSelect');
    if (selectEl) {
        selectEl.value = letterType;
    }
    document.getElementById('modalStaffLetter').classList.remove('hidden');
    updateStaffLetterFields();
}

function updateStaffLetterFields() {
    var typeSelect = document.getElementById('staffLetterTypeSelect');
    var recipientMode = document.getElementById('staffRecipientMode');
    var externalFields = document.getElementById('externalRecipientFields');
    var existingSelect = document.getElementById('staffExistingRecipient');
    var isExternalType = typeSelect && ['Surat Edaran Resmi Sekolah', 'Surat Permohonan Kerjasama / Kunjungan Luar'].indexOf(typeSelect.value) !== -1;
    var useExternal = isExternalType && recipientMode && recipientMode.value === 'external';
    if (externalFields) externalFields.classList.toggle('hidden', !useExternal);
    if (existingSelect) existingSelect.required = !useExternal;
    if (externalFields) {
        externalFields.querySelectorAll('input').forEach(function (input) { input.required = false; });
    }
    var incomeFields = document.getElementById('staffIncomeFields');
    var domicileFields = document.getElementById('staffDomicileFields');
    var isIncome = typeSelect && typeSelect.value === 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)';
    var isDomicile = typeSelect && typeSelect.value === 'Surat Keterangan Domisili Siswa (Data Sekolah)';
    if (incomeFields) {
        incomeFields.classList.toggle('hidden', !isIncome);
        incomeFields.querySelectorAll('input').forEach(function (input) { input.required = isIncome; });
    }
    if (domicileFields) {
        domicileFields.classList.toggle('hidden', !isDomicile);
        var domicileAddress = domicileFields.querySelector('[name="domicile_address"]');
        if (domicileAddress) domicileAddress.required = isDomicile;
    }
    var skpiFields = document.getElementById('staffSkpiFields');
    var rankingFields = document.getElementById('staffRankingFields');
    var bapFields = document.getElementById('staffBapFields');
    if (skpiFields) skpiFields.classList.toggle('hidden', !(typeSelect && typeSelect.value === 'Surat Keterangan Pembetulan / Ralat Data Dokumen (SKPI)'));
    if (rankingFields) rankingFields.classList.toggle('hidden', !(typeSelect && typeSelect.value === 'Surat Keterangan Ranking Paralel & Prestasi Siswa'));
    if (bapFields) bapFields.classList.toggle('hidden', !(typeSelect && typeSelect.value === 'Berita Acara Pelaksanaan Asesmen / Ujian (BAP)'));
    var staffAttachment = document.querySelector('#staffLetterForm [name="attachment_file"]');
    if (staffAttachment) staffAttachment.required = !!typeSelect && typeSelect.value === 'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah';
    if (recipientMode) {
        var externalOption = recipientMode.querySelector('option[value="external"]');
        if (externalOption) externalOption.disabled = !isExternalType;
        if (!isExternalType) recipientMode.value = 'existing';
    }
}

document.addEventListener('DOMContentLoaded', function () {
    var typeSelect = document.getElementById('staffLetterTypeSelect');
    var recipientMode = document.getElementById('staffRecipientMode');
    if (typeSelect) typeSelect.addEventListener('change', updateStaffLetterFields);
    if (recipientMode) recipientMode.addEventListener('change', updateStaffLetterFields);
    updateStaffLetterFields();
});
</script>
<?php endif; ?>

<!-- ========================================================= -->
<!-- MODAL: AJUKAN SURAT (SISWA & ORANG TUA) -->
<!-- ========================================================= -->
<?php if (!$is_staff): ?>
<div id="modalCreateRequest" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-6">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-blue-400"><i class="fa-solid fa-envelope-open-text"></i></span> <?= htmlspecialchars(__t('surat.requests.self.modal_title', 'Permohonan Surat Tata Usaha')) ?>
            </h3>
            <button onclick="document.getElementById('modalCreateRequest').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_request">

            <?php if ($user_role === 'orang_tua' && !empty($parent_children)): ?>
                <div>
                    <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.self.child_label', 'Pilih Putra / Putri Terkait *')) ?></label>
                    <select name="student_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                        <?php foreach ($parent_children as $child): ?>
                            <option value="<?= $child['id'] ?>"><?= htmlspecialchars($child['name']) ?> (<?= htmlspecialchars($child['class_name'] ?? __t('surat.requests.self.general_class', 'Umum')) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.self.letter_type_label', 'Jenis Surat yang Dibutuhkan *')) ?></label>
                <select name="request_type" id="selfServiceLetterType" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm text-white outline-none focus:border-blue-500">
                    <option value=""><?= htmlspecialchars(__t('surat.requests.self.letter_type_placeholder', '-- Pilih Jenis Surat Permohonan --')) ?></option>
                    <?php foreach ($letter_categories as $categoryName => $categoryItems): ?>
                        <?php $requestableItems = array_intersect_key($categoryItems, array_flip($self_service_letter_types)); ?>
                        <?php if ($user_role !== 'orang_tua'): unset($requestableItems['Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)']); endif; ?>
                        <?php if ($requestableItems): ?>
                            <optgroup label="<?= htmlspecialchars($categoryName) ?>">
                                <?php foreach ($requestableItems as $typeName => $description): ?>
                                    <option value="<?= htmlspecialchars($typeName) ?>"><?= htmlspecialchars($typeName) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="selfDomicileFields" class="hidden">
                <label class="block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.self.domicile_label', 'Alamat yang tercatat/akan diverifikasi *')) ?>
                    <textarea name="domicile_address" maxlength="1000" rows="2" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white"></textarea>
                </label>
                <p class="mt-1 text-[11px] text-slate-500"><?= htmlspecialchars(__t('surat.requests.self.domicile_hint', 'Surat hanya menerangkan data alamat yang diperiksa sekolah, bukan pengganti surat domisili pemerintah daerah.')) ?></p>
            </div>

            <?php if ($user_role === 'orang_tua'): ?>
                <div id="selfIncomeFields" class="hidden space-y-3 rounded-xl border border-amber-500/20 bg-amber-500/5 p-3">
                    <p class="text-xs text-amber-200"><?= htmlspecialchars(__t('surat.requests.self.income_note', 'Data berikut adalah pernyataan orang tua/wali dan harus diperiksa oleh petugas sebelum surat diterbitkan.')) ?></p>
                    <label class="block text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.self.declaration_name', 'Nama orang tua/wali yang membuat pernyataan *')) ?>
                        <input name="guardian_name" maxlength="150" value="<?= htmlspecialchars($_SESSION['user_name'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.self.monthly_income', 'Penghasilan per bulan (rupiah) *')) ?>
                            <input name="monthly_income" inputmode="numeric" pattern="[0-9]{1,12}" maxlength="12" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                        </label>
                        <label class="text-xs text-slate-400"><?= htmlspecialchars(__t('surat.requests.self.income_source', 'Sumber penghasilan *')) ?>
                            <input name="income_source" maxlength="200" class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm text-white">
                        </label>
                    </div>
                </div>
            <?php endif; ?>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.self.permit_date', 'Tanggal Keperluan / Izin *')) ?></label>
                <input type="date" name="target_date" required value="<?= date('Y-m-d') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500">
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.self.attachment', 'Lampiran Bukti / Surat Dokter (Opsional)')) ?></label>
                <input type="file" id="selfAttachmentFile" name="attachment_file" accept=".pdf,.jpg,.jpeg,.png" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500">
                <p id="selfAttachmentHint" class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('surat.requests.self.attachment_hint', 'Format: JPG, PNG, atau PDF. Maksimal 10 MB. Lampiran wajib untuk permohonan SKTM.')) ?></p>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.self.notes_label', 'Catatan / Keterangan Keperluan')) ?></label>
                <textarea name="notes" rows="3" placeholder="<?= htmlspecialchars(__t('surat.requests.self.notes_placeholder', 'Tuliskan tujuan surat atau alasan izin secara lengkap...')) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-blue-500"></textarea>
            </div>

            <div class="mt-6 flex justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalCreateRequest').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer">
                    <?= htmlspecialchars(__t('surat.requests.action.cancel_modal', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-blue-500/25 cursor-pointer">
                    <?= htmlspecialchars(__t('surat.requests.self.submit', 'Kirim Permohonan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($is_staff): ?>
<!-- ========================================================= -->
<!-- MODAL: TOLAK PERMOHONAN DENGAN ALASAN                     -->
<!-- ========================================================= -->
<div id="modalRejectRequest" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur p-4 hidden">
    <div class="w-full max-w-md rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl">
        <div class="flex items-center justify-between pb-4 border-b border-white/10 mb-5">
            <h3 class="text-lg font-bold text-white flex items-center gap-2">
                <span class="text-rose-400"><i class="fa-solid fa-circle-xmark"></i></span> <?= htmlspecialchars(__t('surat.requests.reject.modal_title', 'Tolak Permohonan Surat')) ?>
            </h3>
            <button type="button" onclick="document.getElementById('modalRejectRequest').classList.add('hidden')" class="text-slate-400 hover:text-white text-lg font-bold cursor-pointer"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_request_status">
            <input type="hidden" name="new_status" value="ditolak">
            <input type="hidden" id="rejectRequestId" name="update_id" value="">
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase text-slate-300"><?= htmlspecialchars(__t('surat.requests.reject.reason_label', 'Alasan Penolakan *')) ?></label>
                <textarea name="rejection_notes" rows="3" required maxlength="1000" placeholder="<?= htmlspecialchars(__t('surat.requests.reject.reason_placeholder', 'Contoh: lampiran belum lengkap / data belum sesuai dengan buku induk...')) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-sm text-white outline-none focus:border-rose-500"></textarea>
                <p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('surat.requests.reject.reason_hint', 'Alasan akan dikirim ke pemohon melalui notifikasi, WhatsApp, dan email (bila dikonfigurasi).')) ?></p>
            </div>
            <div class="flex justify-end gap-3 pt-3 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalRejectRequest').classList.add('hidden')" class="rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-300 hover:bg-white/10 cursor-pointer"><?= htmlspecialchars(__t('surat.requests.action.cancel_modal', 'Batal')) ?></button>
                <button type="submit" class="rounded-xl bg-rose-600 hover:bg-rose-500 px-5 py-2 text-sm font-semibold text-white transition shadow-lg shadow-rose-500/25 cursor-pointer">
                    <i class="fa-solid fa-paper-plane mr-1"></i> <?= htmlspecialchars(__t('surat.requests.reject.submit', 'Kirim Penolakan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>
<script>
function openRejectModal(id) {
    document.getElementById('rejectRequestId').value = id;
    document.getElementById('modalRejectRequest').classList.remove('hidden');
}
</script>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var typeSelect = document.getElementById('selfServiceLetterType');
    if (!typeSelect) return;
    var domicileFields = document.getElementById('selfDomicileFields');
    var incomeFields = document.getElementById('selfIncomeFields');
    var attachment = document.getElementById('selfAttachmentFile');
    var updateFields = function () {
        var type = typeSelect.value;
        if (domicileFields) {
            domicileFields.classList.toggle('hidden', type !== 'Surat Keterangan Domisili Siswa (Data Sekolah)');
            var address = domicileFields.querySelector('[name="domicile_address"]');
            if (address) address.required = type === 'Surat Keterangan Domisili Siswa (Data Sekolah)';
        }
        if (incomeFields) {
            incomeFields.classList.toggle('hidden', type !== 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)');
            incomeFields.querySelectorAll('input').forEach(function (input) {
                input.required = type === 'Surat Keterangan Penghasilan Orang Tua/Wali (Pernyataan)';
            });
        }
        if (attachment) {
            attachment.required = type === 'Surat Keterangan Tidak Mampu (SKTM) Berdasarkan Data Sekolah';
        }
    };
    typeSelect.addEventListener('change', updateFields);
    updateFields();
});
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>
