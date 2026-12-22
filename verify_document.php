<?php
/**
 * Portal Verifikasi Keaslian Dokumen Resmi & Tanda Tangan Elektronik (TTE)
 * Sistem Manajemen Informasi Lembaga Pendidikan
 *
 * Mendukung:
 * 1. Verifikasi otomatis melalui pemindaian Kode QR Dokumen Resmi (TTE Kriptografis SHA/MD5).
 * 2. Verifikasi berkas Legalisir Ijazah & Dokumen Akademik Resmi.
 * 3. Pencarian & Validasi Mandiri (Input Nomor Registrasi, Kode Legalisir, No Surat, atau Token).
 * 4. Pemindai Kamera Langsung (HTML5 Real-Time QR Scanner & Unggah Berkas Gambar).
 * 5. Cetak Lembar Bukti Hasil Verifikasi Resmi (Print Verification Certificate Slip).
 */

declare(strict_types=1);
require_once __DIR__ . "/config/database.php";

$school = getSchoolSettings($pdo);

// Parameter query verifikasi (kompatibilitas penuh dengan template dokumen yang ada)
$raw_doc_type   = trim($_GET['doc_type'] ?? '');
$raw_doc_num    = trim($_GET['doc_num'] ?? '');
$raw_doc_title  = trim($_GET['doc_title'] ?? '');
$raw_student    = trim($_GET['student_name'] ?? '');
$raw_date       = trim($_GET['date'] ?? '');
$raw_role       = trim($_GET['signer_role'] ?? '');
$raw_name       = trim($_GET['signer_name'] ?? '');
$raw_nip        = trim($_GET['signer_nip'] ?? '');
$raw_hash       = trim($_GET['hash'] ?? '');
$search_q       = trim($_GET['q'] ?? $_GET['search'] ?? '');

// Inisialisasi variabel tampilan (disimpan mentah, di-escape saat output HTML)
$doc_type     = !empty($raw_doc_type) ? $raw_doc_type : __t('verify.default_doc_type', 'DOKUMEN RESMI SEKOLAH');
$doc_num      = !empty($raw_doc_num) ? $raw_doc_num : '';
$doc_title    = !empty($raw_doc_title) ? $raw_doc_title : 'Surat / Dokumen Pelayanan Administrasi Sekolah';
$student_name = !empty($raw_student) ? $raw_student : '';
$issue_date   = !empty($raw_date) ? $raw_date : date('d F Y');
$signer_role  = !empty($raw_role) ? $raw_role : __t('verify.headmaster_role', 'Kepala Sekolah');
$signer_name  = !empty($raw_name) ? $raw_name : ($school['headmaster_name'] ?? __t('verify.headmaster_role', 'Kepala Sekolah'));
$signer_nip   = !empty($raw_nip) ? $raw_nip : ($school['headmaster_nip'] ?? '-');

$is_doc_valid = false;
$verify_error = "";
$verify_match_source = "";
$legacy_letter_notice = "";
$legacy_old_number = "";

// Kamus label nama dokumen yang ramah pengguna
$doc_type_labels = [
    'SURAT_KETERANGAN'  => __t('verify.doctype.surat_keterangan', 'Surat Keterangan Sekolah'),
    'SURAT_EDARAN'      => __t('verify.doctype.surat_edaran', 'Surat Edaran Resmi Sekolah'),
    'SKBB'              => __t('verify.doctype.skbb', 'Surat Keterangan Berkelakuan Baik (SKBB)'),
    'SKL'               => __t('verify.doctype.skl', 'Surat Keterangan Lulus (SKL)'),
    'SPT'               => __t('verify.doctype.spt', 'Surat Perintah Tugas (SPT Dinas Guru/Staf)'),
    'KARTU_UJIAN'       => __t('verify.doctype.kartu_ujian', 'Kartu Peserta Ujian Resmi (Smart Clearance)'),
    'KARTU_PPDB'        => __t('verify.doctype.kartu_ppdb', 'Kartu Tanda Peserta PPDB Resmi'),
    'RAPOR'             => __t('verify.doctype.rapor', 'Laporan Hasil Belajar Siswa (Buku Rapor Digital)'),
    'RAPOR_P5'          => __t('verify.doctype.rapor_p5', 'Rapor Projek Penguatan Profil Pelajar Pancasila (P5)'),
    'LEGER_NILAI'       => __t('verify.doctype.leger', 'Leger Rekapitulasi Nilai Akademik Siswa'),
    'SK_DISIPLIN_DO'    => __t('verify.doctype.sk_do', 'Surat Keputusan Pengembalian Siswa ke Orang Tua (DO)'),
    'SP_BK'             => __t('verify.doctype.sp_bk', 'Surat Pembinaan / Peringatan BK'),
    'SLIP_GAJI'         => __t('verify.doctype.slip_gaji', 'Slip Gaji & Honorarium Pendidik'),
    'BUKU_INDUK'        => __t('verify.doctype.buku_induk', 'Lembar Biodata Buku Induk Siswa (Master Archive)'),
    'BEBAS_PUSTAKA'     => __t('verify.doctype.bebas_pustaka', 'Surat Bebas Pustaka / Perpustakaan Resmi'),
    'KUITANSI_SPP'      => __t('verify.doctype.kuitansi_spp', 'Bukti Pembayaran / Kuitansi Sah SPP'),
    'KUITANSI'          => __t('verify.doctype.kuitansi', 'Kuitansi / Bukti Pembayaran Keuangan'),
    'LAPORAN_KEUANGAN'  => __t('verify.doctype.laporan_keuangan', 'Buku Kas Umum / Laporan Realisasi Keuangan'),
    'REKAP_PRESENSI'    => __t('verify.doctype.rekap_presensi', 'Rekapitulasi Kehadiran & Presensi Akademik'),
    'DOKUMEN_UJIAN'     => __t('verify.doctype.dokumen_ujian', 'Naskah & Kisi-Kisi Ujian Terverifikasi'),
    'KARTU_PELAJAR'     => __t('verify.doctype.kartu_pelajar', 'Kartu Tanda Siswa / Kartu Pelajar Digital Resmi'),
    'SERTIFIKAT_EKSKUL' => __t('verify.doctype.sertifikat_ekskul', 'Sertifikat & Piagam Keaktifan Ekstrakurikuler'),
    'PIAGAM_PRESTASI'   => __t('verify.doctype.piagam', 'Piagam Penghargaan & Sertifikat Prestasi Siswa'),
    'LEGALISIR'         => __t('verify.doctype.legalisir', 'Pengesahan Legalisir Digital Ijazah & Dokumen Akademik Sah'),
    'BUKU_EKSPEDISI'    => __t('verify.doctype.buku_ekspedisi', 'Buku Ekspedisi Surat Keluar Tata Usaha')
];

// Deteksi apakah pengguna membuka halaman landing (tanpa parameter pencarian/hash)
$is_landing_mode = empty($raw_hash) 
    && empty($search_q) 
    && (empty($raw_doc_type) || $raw_doc_type !== 'LEGALISIR') 
    && empty($raw_doc_num);

// PROSES 1: Pencarian Mandiri via Search Input ($search_q atau $raw_doc_num tanpa hash)
if (!$is_landing_mode && empty($raw_hash) && ($raw_doc_type !== 'LEGALISIR')) {
    $lookup_key = !empty($search_q) ? $search_q : $raw_doc_num;

    if (function_exists('checkApiRateLimit') && !checkApiRateLimit($pdo, 'verify_document_search', 30, 60)) {
        $verify_error = __t('verify.error.rate_limited', 'Terlalu banyak permintaan verifikasi. Silakan tunggu beberapa saat sebelum mencoba kembali.');
    } elseif (!empty($lookup_key)) {
        // 1.0 Cek Riwayat Register & Pembaruan Nomor Dokumen (Logika Nomor Lama Sah & Terpercaya)
        try {
            $stmt_old_log = $pdo->prepare("SELECT * FROM official_letter_number_logs WHERE old_letter_number = ? OR new_letter_number = ? ORDER BY id DESC LIMIT 1");
            $stmt_old_log->execute([$lookup_key, $lookup_key]);
            $old_log = $stmt_old_log->fetch();
            if ($old_log) {
                $is_doc_valid = true;
                $doc_type = 'SURAT_KETERANGAN';
                $doc_num = $old_log['new_letter_number'];
                $legacy_old_number = $old_log['old_letter_number'];
                if (!empty($old_log['document_title'])) $doc_title = $old_log['document_title'];
                if (!empty($old_log['recipient_name'])) $student_name = $old_log['recipient_name'];
                $issue_date = date('d F Y', strtotime($old_log['changed_at']));
                $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                $verify_match_source = __t('verify.source.old_register', 'Pangkalan Data Arsip Terverifikasi (Buku Register Nomor Surat)');
                if (strcasecmp($lookup_key, $old_log['old_letter_number']) === 0) {
                    $legacy_letter_notice = __tf('verify.legacy.updated', ['old' => $old_log['old_letter_number'], 'new' => $old_log['new_letter_number'], 'date' => date('d F Y', strtotime($old_log['changed_at'])), 'reason' => ($old_log['change_reason'] ?? __t('verify.legacy.reason_default', 'Pembaruan register'))], 'Dokumen ini terdaftar resmi dan sah. Nomor awal ":old" telah diperbarui secara tertib administrasi menjadi ":new" pada :date (:reason). Naskah fisik dengan nomor lama tetap sah dan terpercaya.');
                } else {
                    $legacy_letter_notice = __tf('verify.legacy.active_history', ['old' => $old_log['old_letter_number'], 'reason' => ($old_log['change_reason'] ?? __t('verify.legacy.reason_default', 'Pembaruan register'))], 'Nomor surat ini terdaftar aktif dan terhubung dengan riwayat registrasi awal ":old" (:reason).');
                }
            }
        } catch (Exception $e) {}

        // 1.1 Cek Legalisir berdasarkan legalized_code atau document_number
        if (!$is_doc_valid) {
            try {
                $stmt_leg = $pdo->prepare("SELECT * FROM legalisir_requests WHERE (legalized_code = ? OR document_number = ?) LIMIT 1");
                $stmt_leg->execute([$lookup_key, $lookup_key]);
                $leg_row = $stmt_leg->fetch();
                if ($leg_row) {
                    $is_doc_valid = true;
                    $doc_type = 'LEGALISIR';
                    $doc_num = $leg_row['legalized_code'];
                    $student_name = $leg_row['alumni_name'];
                    if (!empty($leg_row['verified_at'])) {
                        $issue_date = date('d F Y', strtotime($leg_row['verified_at']));
                    }
                    $doc_title = __tf('verify.doc_title.legalisir', ['type' => strtoupper($leg_row['document_type']), 'number' => $leg_row['document_number']], 'Legalisir Digital :type (No. Seri: :number)');
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.legalisir_db', 'Pangkalan Data Arsip Legalisir Digital Sekolah');
                }
            } catch (Exception $e) {}
        }

        // 1.2 Cek Arsip Surat Keluar (mail_archives)
        if (!$is_doc_valid) {
            try {
                $stmt_arc = $pdo->prepare("SELECT * FROM mail_archives WHERE reference_no = ? OR previous_reference_no = ? LIMIT 1");
                $stmt_arc->execute([$lookup_key, $lookup_key]);
                $arc_row = $stmt_arc->fetch();
                if ($arc_row) {
                    $is_doc_valid = true;
                    $doc_type = 'SURAT_KETERANGAN';
                    $doc_num = $arc_row['reference_no'];
                    if (!empty($arc_row['previous_reference_no'])) $legacy_old_number = $arc_row['previous_reference_no'];
                    if (!empty($arc_row['subject'])) $doc_title = $arc_row['subject'];
                    if (!empty($arc_row['mail_date'])) $issue_date = date('d F Y', strtotime($arc_row['mail_date']));
                    if (!empty($arc_row['sender_or_recipient']) && empty($student_name)) {
                        $student_name = $arc_row['sender_or_recipient'];
                    }
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.mail_archive', 'Buku Agenda Surat Keluar & Tata Usaha');
                    if (!empty($arc_row['previous_reference_no']) && strcasecmp($lookup_key, $arc_row['previous_reference_no']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.updated_simple', ['old' => $arc_row['previous_reference_no'], 'new' => $arc_row['reference_no']], 'Nomor surat awal ":old" telah diperbarui menjadi ":new". Naskah fisik lama tetap sah dan terpercaya.');
                    }
                }
            } catch (Exception $e) {}
        }

        // 1.3 Cek Permohonan Pelayanan Siswa (service_requests)
        if (!$is_doc_valid) {
            try {
                $stmt_sr = $pdo->prepare("SELECT r.*, u.name as real_name FROM service_requests r JOIN users u ON r.user_id = u.id WHERE (r.letter_number = ? OR r.previous_letter_number = ?) LIMIT 1");
                $stmt_sr->execute([$lookup_key, $lookup_key]);
                $sr_row = $stmt_sr->fetch();
                if (!$sr_row) {
                    $sr_id = 0;
                    if (preg_match('/\/(\d+)\//', $lookup_key, $m_sr)) {
                        $sr_id = (int)$m_sr[1];
                    }
                    if ($sr_id > 0) {
                        $stmt_sr2 = $pdo->prepare("SELECT r.*, u.name as real_name FROM service_requests r JOIN users u ON r.user_id = u.id WHERE r.id = ? AND r.status = 'selesai'");
                        $stmt_sr2->execute([$sr_id]);
                        $candidate = $stmt_sr2->fetch();
                        // Hanya terima bila nomor yang dicari sama persis dengan nomor efektif
                        // dokumen; mencegah nomor fiktif apa pun yang mengandung ID valid lolos.
                        if ($candidate && strcasecmp(getServiceRequestLetterNumber($pdo, $candidate), $lookup_key) === 0) {
                            $sr_row = $candidate;
                        }
                    }
                }
                if ($sr_row) {
                    $is_doc_valid = true;
                    $doc_type = 'SURAT_KETERANGAN';
                    $doc_num = !empty($sr_row['letter_number']) ? $sr_row['letter_number'] : $lookup_key;
                    if (!empty($sr_row['previous_letter_number'])) $legacy_old_number = $sr_row['previous_letter_number'];
                    $recipientLabel = trim((string)($sr_row['recipient_name'] ?? ''));
                    if (!empty($sr_row['recipient_organization'])) {
                        $recipientLabel = trim($recipientLabel . ' · ' . $sr_row['recipient_organization']);
                    }
                    $student_name = $recipientLabel !== '' ? $recipientLabel : $sr_row['real_name'];
                    $doc_title = __tf('verify.doc_title.service', ['type' => ($sr_row['request_type'] ?? 'Administrasi')], 'Surat Pelayanan: :type');
                    if (!empty($sr_row['updated_at'])) $issue_date = date('d F Y', strtotime($sr_row['updated_at']));
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.service_requests', 'Layanan Administrasi Persuratan Terpadu');
                    if (!empty($sr_row['previous_letter_number']) && strcasecmp($lookup_key, $sr_row['previous_letter_number']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.updated_official', ['old' => $sr_row['previous_letter_number'], 'new' => $sr_row['letter_number']], 'Dokumen ini terdaftar resmi dan sah. Nomor surat awal ":old" telah diperbarui menjadi ":new". Naskah fisik dengan nomor awal tetap sah dan terpercaya.');
                    }
                }
            } catch (Exception $e) {}
        }

        // 1.3b Cek Surat Cuti Pegawai (staff_leaves)
        if (!$is_doc_valid) {
            try {
                $stmt_sl = $pdo->prepare("SELECT l.*, u.name as employee_name FROM staff_leaves l JOIN users u ON l.user_id = u.id WHERE (l.letter_number = ? OR l.previous_letter_number = ?) LIMIT 1");
                $stmt_sl->execute([$lookup_key, $lookup_key]);
                $sl_row = $stmt_sl->fetch();
                if ($sl_row) {
                    $is_doc_valid = true;
                    $doc_type = 'SURAT_KETERANGAN';
                    $doc_num = !empty($sl_row['letter_number']) ? $sl_row['letter_number'] : $lookup_key;
                    if (!empty($sl_row['previous_letter_number'])) $legacy_old_number = $sl_row['previous_letter_number'];
                    $student_name = $sl_row['employee_name'];
                    $doc_title = __tf('verify.doc_title.leave', ['type' => $sl_row['leave_type']], 'Surat Izin Cuti Pegawai (:type)');
                    if (!empty($sl_row['approved_at'])) $issue_date = date('d F Y', strtotime($sl_row['approved_at']));
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.staff_leaves', 'Buku Register Cuti Pegawai & GTK');
                    if (!empty($sl_row['previous_letter_number']) && strcasecmp($lookup_key, $sl_row['previous_letter_number']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.leave_updated', ['old' => $sl_row['previous_letter_number'], 'new' => $sl_row['letter_number']], 'Dokumen ini sah dan terdaftar resmi. Nomor surat cuti awal ":old" telah diperbarui menjadi ":new".');
                    }
                }
            } catch (Exception $e) {}
        }

        // 1.3c Cek Surat Tugas / SPPD (official_travel_orders)
        if (!$is_doc_valid) {
            try {
                $stmt_sppd = $pdo->prepare("SELECT o.*, u.name as employee_name FROM official_travel_orders o JOIN users u ON o.employee_id = u.id WHERE (o.sppd_number = ? OR o.previous_sppd_number = ?) LIMIT 1");
                $stmt_sppd->execute([$lookup_key, $lookup_key]);
                $sppd_row = $stmt_sppd->fetch();
                if ($sppd_row) {
                    $is_doc_valid = true;
                    $doc_type = 'SPT';
                    $doc_num = $sppd_row['sppd_number'];
                    if (!empty($sppd_row['previous_sppd_number'])) $legacy_old_number = $sppd_row['previous_sppd_number'];
                    $student_name = $sppd_row['employee_name'];
                    $doc_title = __tf('verify.doc_title.travel', ['purpose' => $sppd_row['purpose']], 'Surat Perintah Perjalanan Dinas: :purpose');
                    if (!empty($sppd_row['departure_date'])) $issue_date = date('d F Y', strtotime($sppd_row['departure_date']));
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.travel_orders', 'Buku Register Perjalanan Dinas & Surat Tugas');
                    if (!empty($sppd_row['previous_sppd_number']) && strcasecmp($lookup_key, $sppd_row['previous_sppd_number']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.sppd_updated', ['old' => $sppd_row['previous_sppd_number'], 'new' => $sppd_row['sppd_number']], 'Dokumen ini sah dan terdaftar resmi. Nomor SPPD awal ":old" telah diperbarui menjadi ":new".');
                    }
                }
            } catch (Exception $e) {}
        }

        // 1.3d Cek Mutasi Siswa (student_mutations)
        if (!$is_doc_valid) {
            try {
                $stmt_mut = $pdo->prepare("SELECT * FROM student_mutations WHERE (letter_number = ? OR previous_letter_number = ? OR previous_letter_no = ?) LIMIT 1");
                $stmt_mut->execute([$lookup_key, $lookup_key, $lookup_key]);
                $mut_row = $stmt_mut->fetch();
                if ($mut_row) {
                    $is_doc_valid = true;
                    $doc_type = 'SURAT_KETERANGAN';
                    $doc_num = $mut_row['letter_number'];
                    $mut_prev = $mut_row['previous_letter_number'] ?? ($mut_row['previous_letter_no'] ?? '');
                    if ($mut_prev !== '') $legacy_old_number = $mut_prev;
                    $student_name = $mut_row['student_name'];
                    $doc_title = __tf('verify.doc_title.mutation', ['type' => strtoupper($mut_row['mutation_type'])], 'Surat Keterangan Mutasi / Pindah Siswa (:type)');
                    if (!empty($mut_row['mutation_date'])) $issue_date = date('d F Y', strtotime($mut_row['mutation_date']));
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.mutations', 'Buku Mutasi Siswa & Buku Induk');
                    if ($mut_prev !== '' && strcasecmp($lookup_key, $mut_prev) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.mutation_updated', ['old' => $mut_prev, 'new' => $doc_num], 'Dokumen ini sah dan terdaftar resmi. Nomor surat mutasi awal ":old" telah diperbarui menjadi ":new".');
                    }
                }
            } catch (Exception $e) {}
        }

        // 1.4 Cek Nomor Peserta PPDB (ppdb_registrations)
        if (!$is_doc_valid) {
            try {
                $stmt_ppdb = $pdo->prepare("SELECT * FROM ppdb_registrations WHERE registration_no = ? OR qr_token = ? LIMIT 1");
                $stmt_ppdb->execute([$lookup_key, $lookup_key]);
                $p_row = $stmt_ppdb->fetch();
                if ($p_row) {
                    $is_doc_valid = true;
                    $doc_type = 'KARTU_PPDB';
                    $doc_num = $p_row['registration_no'];
                    $student_name = $p_row['full_name'];
                    $doc_title = __t('verify.doc_title.ppdb_card', 'Kartu Tanda Peserta PPDB Online Resmi');
                    if (!empty($p_row['created_at'])) $issue_date = date('d F Y', strtotime($p_row['created_at']));
                    $raw_hash = !empty($p_row['qr_token']) ? strtoupper(substr($p_row['qr_token'], 0, 16)) : generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                    $verify_match_source = __t('verify.source.ppdb', 'Pangkalan Data Seleksi PPDB Online Terpadu');
                }
            } catch (Exception $e) {}
        }

        // 1.5 Cek Kuitansi / Tagihan Pembayaran Siswa (student_bills) - wajib format KWT/YYYY/MM/ID
        if (!$is_doc_valid && preg_match('/^KWT\/\d{4}\/\d{2}\/(\d+)$/i', $lookup_key, $m_b)) {
            try {
                $b_id = (int)$m_b[1];
                if ($b_id > 0) {
                    $stmt_b = $pdo->prepare("SELECT b.*, u.name as real_name FROM student_bills b JOIN users u ON b.student_id = u.id WHERE b.id = ? AND b.status = 'lunas'");
                    $stmt_b->execute([$b_id]);
                    $b_row = $stmt_b->fetch();
                    if ($b_row) {
                        $is_doc_valid = true;
                        $doc_type = 'KUITANSI_SPP';
                        $doc_num = "KWT/" . date('Y/m', strtotime($b_row['created_at'] ?? 'now')) . "/" . str_pad((string)$b_row['id'], 5, '0', STR_PAD_LEFT);
                        $student_name = $b_row['real_name'];
                        $doc_title = __tf('verify.doc_title.receipt', ['id' => $b_row['id']], 'Kuitansi Pembayaran Sah Tagihan #:id');
                        if (!empty($b_row['updated_at'])) $issue_date = date('d F Y', strtotime($b_row['updated_at']));
                        $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                        $verify_match_source = __t('verify.source.bills', 'Buku Kas & Riwayat Pembayaran Siswa Lunas');
                    }
                }
            } catch (Exception $e) {}
        }

        if (!$is_doc_valid) {
            $verify_error = __tf('verify.error.not_found', ['code' => htmlspecialchars($lookup_key)], 'Dokumen dengan nomor registrasi atau kode ":code" tidak ditemukan dalam pangkalan data resmi sekolah.');
        }
    } else {
        $verify_error = __t('verify.error.empty_query', 'Harap masukkan nomor registrasi dokumen, nomor surat, atau kode legalisir untuk diverifikasi.');
    }
}

// PROSES 2: Verifikasi Berkas LEGALISIR Berdasarkan URL
if (!$is_landing_mode && $raw_doc_type === 'LEGALISIR') {
    if (empty($doc_num)) {
        $verify_error = __t('verify.error.legalisir_no_code', 'Nomor kode verifikasi legalisir tidak disertakan pada tautan.');
    } else {
        try {
            $stmt_leg = $pdo->prepare("SELECT * FROM legalisir_requests WHERE legalized_code = ? LIMIT 1");
            $stmt_leg->execute([$doc_num]);
            $legalisir_record = $stmt_leg->fetch();
            if ($legalisir_record) {
                $student_name = $legalisir_record['alumni_name'];
                if (!empty($legalisir_record['verified_at'])) {
                    $issue_date = date('d F Y', strtotime($legalisir_record['verified_at']));
                }
                $doc_title = __tf('verify.doc_title.legalisir', ['type' => strtoupper($legalisir_record['document_type']), 'number' => $legalisir_record['document_number']], 'Legalisir Digital :type (No. Seri: :number)');
                $is_doc_valid = true;
                $verify_match_source = __t('verify.source.legalisir_ijazah', 'Pangkalan Data Arsip Legalisir Digital Ijazah');
                if (empty($raw_hash)) {
                    $raw_hash = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                }
            } else {
                $verify_error = __t('verify.error.legalisir_not_found', 'Kode legalisir tidak ditemukan pada basis data arsip resmi sekolah.');
            }
        } catch (Exception $e) {
            error_log("Verify legalisir error: " . $e->getMessage());
            $verify_error = __t('verify.error.legalisir_system', 'Gagal memverifikasi catatan legalisir. Terjadi kesalahan pada sistem.');
        }
    }
}

// PROSES 3: Validasi Hash Tanda Tangan Digital TTE Standar (HMAC-SHA256)
if (!$is_landing_mode && !empty($raw_hash) && !$is_doc_valid) {
    $hmac_hash_1 = generateDocumentHmac($doc_num . '|' . $raw_doc_type, 16);
    $hmac_hash_2 = generateDocumentHmac($doc_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
    // QR TTE guru/wali kelas ditandatangani dengan NIP penandatangan pada parameter URL.
    $hmac_hash_3 = !empty($raw_nip) ? generateDocumentHmac($doc_num . '|' . $raw_nip, 16) : '';

    $clean_hash = strtoupper($raw_hash);
    $hash_matched = (
        hash_equals($hmac_hash_1, $clean_hash) ||
        hash_equals($hmac_hash_2, $clean_hash) ||
        ($hmac_hash_3 !== '' && hash_equals($hmac_hash_3, $clean_hash))
    );

    // Cek toleransi apabila dokumen membawa nomor lama atau baru dari buku register
    if (!$hash_matched) {
        try {
            $stmt_log_chk = $pdo->prepare("SELECT * FROM official_letter_number_logs WHERE old_letter_number = ? OR new_letter_number = ? LIMIT 1");
            $stmt_log_chk->execute([$doc_num, $doc_num]);
            $log_chk = $stmt_log_chk->fetch();
            if ($log_chk) {
                $alt_num = (strcasecmp($doc_num, $log_chk['old_letter_number']) === 0) ? $log_chk['new_letter_number'] : $log_chk['old_letter_number'];
                $alt_hmac = generateDocumentHmac($alt_num . '|' . ($school['headmaster_nip'] ?? ''), 16);
                if (hash_equals($alt_hmac, $clean_hash)) {
                    $hash_matched = true;
                }
            }
        } catch (Exception $e) {}
    }

    if (!$hash_matched) {
        $verify_error = __t('verify.error.hash_mismatch', 'Token tanda tangan digital tidak cocok. Dokumen berpotensi telah dimodifikasi atau tidak sah.');
    } else {
        // Verifikasi integritas terhadap pangkalan data arsip resmi
        $db_found = false;

        // 0. Cek di Buku Register Pembaruan Nomor (official_letter_number_logs) - Validasi Nomor Lama & Baru
        try {
            $stmt_old_log = $pdo->prepare("SELECT * FROM official_letter_number_logs WHERE old_letter_number = ? OR new_letter_number = ? ORDER BY id DESC LIMIT 1");
            $stmt_old_log->execute([$doc_num, $doc_num]);
            $old_log = $stmt_old_log->fetch();
            if ($old_log) {
                $db_found = true;
                if (!empty($old_log['document_title'])) $doc_title = $old_log['document_title'];
                if (!empty($old_log['recipient_name']) && empty($student_name)) $student_name = $old_log['recipient_name'];
                $verify_match_source = __t('verify.source.register_verified', 'Buku Register Nomor Surat Resmi (Pembaruan Terverifikasi)');
                if (strcasecmp($doc_num, $old_log['old_letter_number']) === 0) {
                    $legacy_old_number = $old_log['old_letter_number'];
                    $legacy_letter_notice = __tf('verify.legacy.physical_updated', ['old' => $old_log['old_letter_number'], 'new' => $old_log['new_letter_number'], 'date' => date('d F Y', strtotime($old_log['changed_at'])), 'reason' => htmlspecialchars($old_log['change_reason'] ?? __t('verify.legacy.reason_default', 'Pembaruan register'))], 'Dokumen fisik yang Anda verifikasi membawa nomor registrasi awal ":old". Nomor ini terdaftar sah dan telah diperbarui secara tertib administrasi menjadi ":new" pada :date (:reason). Naskah fisik dengan nomor lama tetap sah dan terpercaya.');
                } else {
                    $legacy_letter_notice = __tf('verify.legacy.active_history_simple', ['old' => $old_log['old_letter_number']], 'Nomor surat ini terdaftar aktif dan terhubung dengan riwayat registrasi awal ":old".');
                }
            }
        } catch (Exception $e) {}

        // 1. Cek Arsip Surat Keluar (mail_archives)
        if (!$db_found) {
            try {
                $stmt_arc = $pdo->prepare("SELECT * FROM mail_archives WHERE reference_no = ? OR previous_reference_no = ? LIMIT 1");
                $stmt_arc->execute([$doc_num, $doc_num]);
                $arc = $stmt_arc->fetch();
                if ($arc) {
                    $db_found = true;
                    if (!empty($arc['previous_reference_no'])) $legacy_old_number = $arc['previous_reference_no'];
                    if (!empty($arc['subject'])) $doc_title = $arc['subject'];
                    $verify_match_source = __t('verify.source.mail_archive_official', 'Arsip Surat Keluar Resmi Tata Usaha');
                    if (!empty($arc['previous_reference_no']) && strcasecmp($doc_num, $arc['previous_reference_no']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.updated_simple', ['old' => $arc['previous_reference_no'], 'new' => $arc['reference_no']], 'Nomor surat awal ":old" telah diperbarui menjadi ":new". Naskah fisik lama tetap sah dan terpercaya.');
                    }
                }
            } catch (Exception $e) {}
        }

        // 2. Cek Permohonan Pelayanan Surat (service_requests)
        if (!$db_found) {
            try {
                $stmt_req = $pdo->prepare("SELECT r.*, u.name as real_name FROM service_requests r JOIN users u ON r.user_id = u.id WHERE (r.letter_number = ? OR r.previous_letter_number = ?) LIMIT 1");
                $stmt_req->execute([$doc_num, $doc_num]);
                $req_row = $stmt_req->fetch();
                if (!$req_row && preg_match('/\/(\d+)\//', $doc_num, $m_id)) {
                    $req_id = (int)$m_id[1];
                    $stmt_req2 = $pdo->prepare("SELECT r.*, u.name as real_name FROM service_requests r JOIN users u ON r.user_id = u.id WHERE r.id = ? AND r.status = 'selesai'");
                    $stmt_req2->execute([$req_id]);
                    $req_row = $stmt_req2->fetch();
                }
                if ($req_row) {
                    $db_found = true;
                    $recipientLabel = trim((string)($req_row['recipient_name'] ?? ''));
                    if (!empty($req_row['recipient_organization'])) {
                        $recipientLabel = trim($recipientLabel . ' · ' . $req_row['recipient_organization']);
                    }
                    $student_name = $recipientLabel !== '' ? $recipientLabel : $req_row['real_name'];
                    if (!empty($req_row['previous_letter_number'])) $legacy_old_number = $req_row['previous_letter_number'];
                    $verify_match_source = __t('verify.source.service_letters', 'Buku Pelayanan Surat Administrasi Siswa');
                    if (!empty($req_row['previous_letter_number']) && strcasecmp($doc_num, $req_row['previous_letter_number']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.physical_initial', ['old' => $req_row['previous_letter_number'], 'new' => $req_row['letter_number']], 'Dokumen fisik membawa nomor awal ":old" yang telah diperbarui menjadi ":new". Naskah fisik dengan nomor awal tetap sah dan terpercaya.');
                    }
                }
            } catch (Exception $e) {}
        }

        // 2b. Cek Surat Cuti Pegawai (staff_leaves)
        if (!$db_found) {
            try {
                $stmt_sl = $pdo->prepare("SELECT l.*, u.name as employee_name FROM staff_leaves l JOIN users u ON l.user_id = u.id WHERE (l.letter_number = ? OR l.previous_letter_number = ?) LIMIT 1");
                $stmt_sl->execute([$doc_num, $doc_num]);
                $sl_row = $stmt_sl->fetch();
                if ($sl_row) {
                    $db_found = true;
                    if (empty($student_name)) $student_name = $sl_row['employee_name'];
                    if (!empty($sl_row['previous_letter_number'])) $legacy_old_number = $sl_row['previous_letter_number'];
                    $doc_title = __tf('verify.doc_title.leave', ['type' => $sl_row['leave_type']], 'Surat Izin Cuti Pegawai (:type)');
                    $verify_match_source = __t('verify.source.staff_leaves', 'Buku Register Cuti Pegawai & GTK');
                    if (!empty($sl_row['previous_letter_number']) && strcasecmp($doc_num, $sl_row['previous_letter_number']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.leave_initial', ['old' => $sl_row['previous_letter_number'], 'new' => $sl_row['letter_number']], 'Dokumen membawa nomor izin cuti awal ":old" yang telah diperbarui menjadi ":new". Naskah fisik lama tetap sah.');
                    }
                }
            } catch (Exception $e) {}
        }

        // 2c. Cek Surat Tugas / SPPD (official_travel_orders)
        if (!$db_found) {
            try {
                $stmt_sppd = $pdo->prepare("SELECT o.*, u.name as employee_name FROM official_travel_orders o JOIN users u ON o.employee_id = u.id WHERE (o.sppd_number = ? OR o.previous_sppd_number = ?) LIMIT 1");
                $stmt_sppd->execute([$doc_num, $doc_num]);
                $sppd_row = $stmt_sppd->fetch();
                if ($sppd_row) {
                    $db_found = true;
                    if (empty($student_name)) $student_name = $sppd_row['employee_name'];
                    if (!empty($sppd_row['previous_sppd_number'])) $legacy_old_number = $sppd_row['previous_sppd_number'];
                    $doc_title = __tf('verify.doc_title.travel', ['purpose' => $sppd_row['purpose']], 'Surat Perintah Perjalanan Dinas: :purpose');
                    $verify_match_source = __t('verify.source.travel_orders', 'Buku Register Perjalanan Dinas & Surat Tugas');
                    if (!empty($sppd_row['previous_sppd_number']) && strcasecmp($doc_num, $sppd_row['previous_sppd_number']) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.sppd_initial', ['old' => $sppd_row['previous_sppd_number'], 'new' => $sppd_row['sppd_number']], 'Dokumen membawa nomor SPPD awal ":old" yang telah diperbarui menjadi ":new". Naskah fisik lama tetap sah.');
                    }
                }
            } catch (Exception $e) {}
        }

        // 2d. Cek Mutasi Siswa (student_mutations)
        if (!$db_found) {
            try {
                $stmt_mut = $pdo->prepare("SELECT * FROM student_mutations WHERE (letter_number = ? OR previous_letter_number = ? OR previous_letter_no = ?) LIMIT 1");
                $stmt_mut->execute([$doc_num, $doc_num, $doc_num]);
                $mut_row = $stmt_mut->fetch();
                if ($mut_row) {
                    $db_found = true;
                    if (empty($student_name)) $student_name = $mut_row['student_name'];
                    $mut_prev = $mut_row['previous_letter_number'] ?? ($mut_row['previous_letter_no'] ?? '');
                    if ($mut_prev !== '') $legacy_old_number = $mut_prev;
                    $doc_title = __tf('verify.doc_title.mutation', ['type' => strtoupper($mut_row['mutation_type'])], 'Surat Keterangan Mutasi / Pindah Siswa (:type)');
                    $verify_match_source = __t('verify.source.mutations', 'Buku Mutasi Siswa & Buku Induk');
                    if ($mut_prev !== '' && strcasecmp($doc_num, $mut_prev) === 0) {
                        $legacy_letter_notice = __tf('verify.legacy.mutation_initial', ['old' => $mut_prev, 'new' => $mut_row['letter_number']], 'Dokumen membawa nomor surat mutasi awal ":old" yang telah diperbarui menjadi ":new".');
                    }
                }
            } catch (Exception $e) {}
        }

        // 3. Cek Kuitansi Pembayaran (student_bills)
        if (!$db_found && (str_contains($raw_doc_type, 'KUITANSI') || str_contains($raw_doc_type, 'SPP'))) {
            if (preg_match('/(\d+)$/', $doc_num, $m_bill)) {
                try {
                    $bill_id = (int)$m_bill[1];
                    $stmt_b = $pdo->prepare("SELECT b.*, u.name as real_name FROM student_bills b JOIN users u ON b.student_id = u.id WHERE b.id = ? AND b.status = 'lunas'");
                    $stmt_b->execute([$bill_id]);
                    $b_row = $stmt_b->fetch();
                    if ($b_row) {
                        $db_found = true;
                        $student_name = $b_row['real_name'];
                        $verify_match_source = __t('verify.source.bill_history', 'Buku Kas & Riwayat Tagihan Siswa Lunas');
                    }
                } catch (Exception $e) {}
            }
        }

        // 4. Validasi Keberadaan Subjek Siswa jika disertakan
        if (!$db_found && !empty($student_name)) {
            try {
                $stmt_u = $pdo->prepare("SELECT name FROM users WHERE name = ? LIMIT 1");
                $stmt_u->execute([$student_name]);
                if ($stmt_u->fetch()) {
                    $db_found = true;
                    $verify_match_source = __t('verify.source.users_master', 'Buku Induk Kependidikan & Peserta Didik Aktif');
                } else {
                    $stmt_ppdb = $pdo->prepare("SELECT full_name FROM ppdb_registrations WHERE full_name = ? LIMIT 1");
                    $stmt_ppdb->execute([$student_name]);
                    if ($stmt_ppdb->fetch()) {
                        $db_found = true;
                        $verify_match_source = __t('verify.source.ppdb_registrants', 'Pangkalan Data Pendaftar PPDB Resmi');
                    }
                }
            } catch (Exception $e) {}
        }

        // 5. Cek Nomor Pendaftaran PPDB (KARTU_PPDB)
        if (!$db_found && $raw_doc_type === 'KARTU_PPDB') {
            try {
                $stmt_ppdb2 = $pdo->prepare("SELECT full_name FROM ppdb_registrations WHERE registration_no = ? LIMIT 1");
                $stmt_ppdb2->execute([$doc_num]);
                $ppdb_row2 = $stmt_ppdb2->fetch();
                if ($ppdb_row2) {
                    $db_found = true;
                    if (empty($student_name)) {
                        $student_name = $ppdb_row2['full_name'];
                    }
                    $verify_match_source = __t('verify.source.ppdb_verified', 'Pangkalan Data Pendaftar PPDB Terverifikasi');
                }
            } catch (Exception $e) {}
        }

        // 6. Dokumen institusional umum / laporan administratif dengan token hash sah
        if (!$db_found && in_array($raw_doc_type, ['LAPORAN_KEUANGAN', 'REKAP_PRESENSI', 'SURAT_EDARAN', 'DOKUMEN_UJIAN', 'LEGER_NILAI', 'RAPOR_P5', 'BUKU_EKSPEDISI'], true)) {
            $db_found = true;
            $verify_match_source = __t('verify.source.institutional', 'Arsip Digital Laporan Institusional Lembaga');
        }

        if ($db_found) {
            $is_doc_valid = true;
        } else {
            $verify_error = __t('verify.error.archive_not_found', 'Catatan berkas, nomor dokumen, atau subjek terkait tidak ditemukan dalam pangkalan data arsip resmi sekolah.');
        }
    }
}

// Format teks tampilan
$display_type = $doc_type_labels[$raw_doc_type] ?? ($doc_type_labels[$doc_type] ?? $doc_type);
$hash_display = !empty($raw_hash) ? $raw_hash : '-';
$current_verify_timestamp = date('d F Y, H:i:s') . ' WIB';
$verification_session_code = 'VERIF-' . strtoupper(substr(md5($doc_num . $hash_display . date('Ymd')), 0, 8)) . '-' . date('Y');

// Logo sekolah
$clean_v_logo = !empty($school['school_logo']) ? resolveAssetUrl($school['school_logo']) : '';
$v_logo_exists = !empty($clean_v_logo) && (strpos($clean_v_logo, 'http') === 0 || file_exists(__DIR__ . '/' . resolveAssetUrl($school['school_logo'])));

// URL absolut saat ini untuk disalin
$current_full_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . getSafeHttpHost() . ($_SERVER['REQUEST_URI'] ?? '');
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(__t('verify.title', 'Verifikasi Keaslian Dokumen Resmi')) ?> - <?= htmlspecialchars($school['school_name'] ?? 'Sistem Sekolah') ?></title>
    
    <!-- Fonts & Icons -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    
    <!-- Tailwind CSS v4 Browser Engine -->
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    
    <!-- HTML5 QR Code Scanner Library (CDN Fallback Graceful) -->
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>

    <style>
        :root {
            --font-sans: 'Plus Jakarta Sans', system-ui, sans-serif;
            --font-mono: 'JetBrains Mono', monospace;
        }
        body {
            font-family: var(--font-sans);
        }
        .font-mono-code {
            font-family: var(--font-mono);
        }
        * {
            scrollbar-width: thin;
            scrollbar-color: rgba(148, 163, 184, 0.35) transparent;
        }
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-thumb {
            background: rgba(148, 163, 184, 0.3);
            border-radius: 9999px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: rgba(148, 163, 184, 0.6);
        }

        /* Certificate Guilloche Watermark Pattern */
        .certificate-watermark {
            background-image: radial-gradient(circle at 50% 50%, rgba(16, 185, 129, 0.05) 0%, transparent 60%),
                              radial-gradient(circle at 10% 20%, rgba(59, 130, 246, 0.04) 0%, transparent 40%),
                              radial-gradient(circle at 90% 80%, rgba(139, 92, 246, 0.04) 0%, transparent 40%);
        }

        /* Khusus Media Cetak / Print Styles */
        @media print {
            body {
                background: #ffffff !important;
                color: #0f172a !important;
                padding: 0 !important;
            }
            .no-print {
                display: none !important;
            }
            .print-card {
                border: 2px solid #0f172a !important;
                box-shadow: none !important;
                background: #ffffff !important;
                color: #0f172a !important;
                border-radius: 0 !important;
                padding: 24px !important;
            }
            .print-exact {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .certificate-watermark {
                background: none !important;
            }
        }
    </style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex flex-col justify-between p-3 sm:p-6 transition-colors duration-200">

    <!-- Top Utility Bar (No-Print) -->
    <header class="no-print max-w-4xl mx-auto w-full flex items-center justify-between pb-4 pt-1 text-xs">
        <a href="index.php" class="inline-flex items-center gap-2 text-slate-400 hover:text-white transition font-medium">
            <i class="fa-solid fa-arrow-left"></i>
            <span><?= htmlspecialchars(__t('verify.back_home', 'Kembali ke Beranda Utama')) ?></span>
        </a>
        <div class="flex items-center gap-2">
            <!-- Theme Toggle Button -->
            <button id="themeToggleBtn" type="button" onclick="toggleTheme()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-slate-900 border border-slate-800 text-slate-300 hover:text-white hover:border-slate-700 transition" title="<?= htmlspecialchars(__t('verify.toggle_theme_title', 'Ganti Tema (Terang / Gelap)'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-sun text-amber-400" id="themeIcon"></i>
                <span id="themeLabel" class="hidden sm:inline"><?= htmlspecialchars(__t('verify.theme', 'Tema')) ?></span>
            </button>
            <?php if (!$is_landing_mode): ?>
                <a href="verify_document.php" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-blue-600/20 border border-blue-500/30 text-blue-300 hover:bg-blue-600/30 transition">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <span class="hidden sm:inline"><?= htmlspecialchars(__t('verify.search_other', 'Cari Dokumen Lain')) ?></span>
                </a>
            <?php endif; ?>
        </div>
    </header>

    <!-- Main Container -->
    <main class="max-w-4xl mx-auto w-full my-auto py-2 sm:py-6">

        <!-- KOP / Header Identitas Resmi Instansi -->
        <div class="text-center mb-6 print:mb-4">
            <div class="flex items-center justify-center gap-4 mb-2">
                <?php if ($v_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_v_logo) ?>" alt="<?= htmlspecialchars(__t('verify.logo_alt', 'Logo Instansi'), ENT_QUOTES, 'UTF-8') ?>" class="h-16 w-16 sm:h-20 sm:w-20 object-contain drop-shadow-md">
                <?php else: ?>
                    <div class="flex h-16 w-16 sm:h-18 sm:w-18 items-center justify-center rounded-2xl bg-gradient-to-tr from-blue-600 to-indigo-600 text-white text-3xl shadow-xl shadow-blue-500/20 border border-white/20">
                        <i class="fa-solid fa-building-columns"></i>
                    </div>
                <?php endif; ?>
                <div class="text-left">
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[10px] font-bold tracking-wider uppercase bg-blue-500/10 text-blue-400 border border-blue-500/20 mb-1">
                        <i class="fa-solid fa-shield-halved"></i> <?= htmlspecialchars(__t('verify.portal_badge', 'Portal Layanan Validasi Digital Resmi')) ?>
                    </span>
                    <h1 class="text-xl sm:text-2xl font-black uppercase tracking-tight text-white print:text-black">
                        <?= htmlspecialchars($school['school_name'] ?? __t('common.school_system_name')) ?>
                    </h1>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-slate-400 print:text-slate-600">
                        <?php if (!empty($school['school_npsn'])): ?>
                            <span>NPSN: <strong class="text-slate-300 print:text-black"><?= htmlspecialchars($school['school_npsn']) ?></strong></span>
                            <span>•</span>
                        <?php endif; ?>
                        <?php if (!empty($school['school_accreditation'])): ?>
                            <span><?= htmlspecialchars(__t('verify.accreditation', 'Akreditasi:')) ?> <strong class="text-amber-400 print:text-black"><?= htmlspecialchars($school['school_accreditation']) ?></strong></span>
                            <span>•</span>
                        <?php endif; ?>
                        <span><?= htmlspecialchars(__t('verify.tte_system', 'Sistem TTE Terverifikasi')) ?></span>
                    </div>
                </div>
            </div>
            <p class="text-xs text-slate-400 print:text-slate-600 max-w-xl mx-auto">
                <?= htmlspecialchars($school['school_address'] ?? __t('verify.address_fallback', 'Alamat Resmi Sekolah')) ?>
            </p>
            <p class="text-[11px] text-slate-500 print:text-slate-500 font-mono mt-0.5">
                <?= htmlspecialchars(__t('verify.phone_label', 'Telp:')) ?> <?= htmlspecialchars($school['school_phone'] ?? '-') ?> | <?= htmlspecialchars(__t('verify.email_label', 'Pos-el:')) ?> <?= htmlspecialchars($school['school_email'] ?? '-') ?>
            </p>
        </div>

        <?php if ($is_landing_mode): ?>
            <!-- ============================================================== -->
            <!-- STATE 1: MODE LANDING / PENCARIAN & PEMINDAIAN MANDIRI       -->
            <!-- ============================================================== -->
            <div class="rounded-3xl border border-slate-800 bg-slate-900/90 p-6 sm:p-10 shadow-2xl backdrop-blur relative overflow-hidden certificate-watermark">
                <!-- Ambient Accent Glow -->
                <div class="absolute -right-20 -top-20 h-64 w-64 rounded-full bg-blue-500/10 blur-3xl pointer-events-none"></div>
                <div class="absolute -left-20 -bottom-20 h-64 w-64 rounded-full bg-indigo-500/10 blur-3xl pointer-events-none"></div>

                <div class="max-w-2xl mx-auto text-center space-y-4">
                    <div class="inline-flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-500/20 text-blue-400 text-3xl border border-blue-500/30 shadow-lg shadow-blue-500/10">
                        <i class="fa-solid fa-qrcode"></i>
                    </div>
                    <h2 class="text-2xl sm:text-3xl font-black text-white tracking-tight">
                        <?= htmlspecialchars(__t('verify.landing.heading', 'Pemeriksaan Keabsahan Dokumen Sekolah')) ?>
                    </h2>
                    <p class="text-sm text-slate-300 leading-relaxed">
                        <?= htmlspecialchars(__t('verify.landing.desc', 'Layanan terbuka untuk publik, perguruan tinggi, kedinasan, dan perusahaan guna memverifikasi keaslian dokumen resmi (Surat Keterangan, Ijazah Legalisir, Rapor Digital, Kuitansi, Kartu Ujian, dsb.) yang diterbitkan oleh institusi.')) ?>
                    </p>

                    <!-- Formulir Pencarian Manual -->
                    <form method="GET" action="verify_document.php" class="mt-8 text-left space-y-3">
                        <label for="searchQueryInput" class="block text-xs font-bold text-slate-300 uppercase tracking-wider">
                            <i class="fa-solid fa-keyboard mr-1 text-blue-400"></i> <?= htmlspecialchars(__t('verify.search.label', 'Masukkan Nomor Dokumen / Kode Legalisir / Token TTE:')) ?>
                        </label>
                        <div class="flex flex-col sm:flex-row gap-2">
                            <div class="relative flex-1">
                                <span class="absolute inset-y-0 left-0 flex items-center pl-4 text-slate-500 pointer-events-none">
                                    <i class="fa-solid fa-barcode"></i>
                                </span>
                                <input type="text" 
                                       id="searchQueryInput" 
                                       name="q" 
                                       placeholder="<?= htmlspecialchars(__t('verify.search.placeholder', 'Contoh: 421.3/REG/2026 atau LEG-2026-0001 atau No. Peserta PPDB'), ENT_QUOTES, 'UTF-8') ?>" 
                                       required
                                       class="w-full pl-11 pr-4 py-3.5 rounded-2xl bg-slate-950 border border-slate-700 text-sm text-white placeholder-slate-500 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition">
                            </div>
                            <button type="submit" class="inline-flex items-center justify-center gap-2 px-6 py-3.5 rounded-2xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-white font-bold text-sm shadow-lg shadow-blue-500/25 transition active:scale-98">
                                <i class="fa-solid fa-magnifying-glass"></i>
                                <span><?= htmlspecialchars(__t('verify.search.submit', 'Verifikasi')) ?></span>
                            </button>
                        </div>
                    </form>

                    <!-- Opsi Pemindai Kamera & Unggah QR -->
                    <div class="pt-6 border-t border-slate-800/80 flex flex-col sm:flex-row items-center justify-center gap-3">
                        <button type="button" onclick="startCameraScanner()" class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-5 py-3 rounded-2xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-white text-xs font-bold transition">
                            <i class="fa-solid fa-camera text-emerald-400"></i>
                            <span><?= htmlspecialchars(__t('verify.scan_camera', 'Pindai Kode QR via Kamera')) ?></span>
                        </button>
                        <label class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-5 py-3 rounded-2xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-white text-xs font-bold cursor-pointer transition">
                            <i class="fa-solid fa-file-image text-cyan-400"></i>
                            <span><?= htmlspecialchars(__t('verify.upload_qr', 'Unggah Foto / Screenshot QR')) ?></span>
                            <input type="file" id="qrFileInput" accept="image/*" class="hidden" onchange="handleQrFileUpload(this)">
                        </label>
                    </div>

                    <!-- Panduan / Letak Kode QR -->
                    <div class="mt-8 p-4 rounded-2xl bg-slate-950/70 border border-slate-800 text-left text-xs text-slate-400 space-y-2">
                        <div class="font-bold text-slate-200 flex items-center gap-2">
                            <i class="fa-solid fa-circle-info text-blue-400"></i> <?= htmlspecialchars(__t('verify.qr_help.title', 'Di mana letak kode verifikasi?')) ?>
                        </div>
                        <ul class="list-disc list-inside space-y-1 text-slate-400 pl-1">
                            <li><strong class="text-slate-300"><?= htmlspecialchars(__t('verify.qr_help.letter_label', 'Surat Keterangan & Rapor:')) ?></strong> <?= htmlspecialchars(__t('verify.qr_help.letter_desc', 'Pada blok tanda tangan Kepala Sekolah di sudut kanan bawah naskah.')) ?></li>
                            <li><strong class="text-slate-300"><?= htmlspecialchars(__t('verify.qr_help.legalisir_label', 'Lembar Legalisir Digital:')) ?></strong> <?= htmlspecialchars(__t('verify.qr_help.legalisir_desc', 'Pada stempel resmi TTE atau kolom kode registrasi legalisir (format:')) ?> <span class="font-mono text-cyan-300">LEG-YYYY-XXXX</span>).</li>
                            <li><strong class="text-slate-300"><?= htmlspecialchars(__t('verify.qr_help.card_label', 'Kartu Ujian / Kartu PPDB:')) ?></strong> <?= htmlspecialchars(__t('verify.qr_help.card_desc', 'Pada lencana keamanan barcode/QR smart clearance di sisi kanan kartu.')) ?></li>
                        </ul>
                    </div>
                </div>
            </div>

        <?php elseif ($is_doc_valid): ?>
            <!-- ============================================================== -->
            <!-- STATE 2: DOKUMEN RESMI TERVERIFIKASI SAH                     -->
            <!-- ============================================================== -->
            <div class="print-card relative overflow-hidden rounded-3xl border border-emerald-500/40 bg-gradient-to-b from-slate-900 via-slate-900 to-emerald-950/20 p-6 sm:p-10 shadow-2xl backdrop-blur certificate-watermark print:border-2 print:border-black print:bg-white print:p-6">
                
                <!-- Background Accent Glow -->
                <div class="absolute -right-20 -top-20 h-64 w-64 rounded-full bg-emerald-500/10 blur-3xl pointer-events-none no-print"></div>
                <div class="absolute -left-20 -bottom-20 h-64 w-64 rounded-full bg-blue-500/10 blur-3xl pointer-events-none no-print"></div>

                <!-- Banner Status Keaslian Dokumen -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-emerald-500/20 pb-6 mb-6 print:border-black print:pb-4 print:mb-4">
                    <div class="flex items-start sm:items-center gap-4">
                        <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl bg-emerald-500/20 border border-emerald-500/40 text-emerald-400 text-3xl shadow-lg shadow-emerald-500/20 print:bg-emerald-100 print:text-emerald-700 print:border-emerald-600">
                            <i class="fa-solid fa-circle-check"></i>
                        </div>
                        <div>
                            <div class="flex flex-wrap items-center gap-2 mb-1">
                                <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-0.5 text-[11px] font-black uppercase tracking-wider bg-emerald-500/20 text-emerald-300 border border-emerald-500/40 print:bg-emerald-50 print:text-emerald-800 print:border-emerald-700">
                                    <i class="fa-solid fa-shield-halved text-[10px]"></i> <?= htmlspecialchars(__t('verify.valid.badge', 'Tanda Tangan Elektronik Sah')) ?>
                                </span>
                                <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[10px] font-mono font-semibold bg-slate-800 text-slate-300 border border-slate-700 print:border-black print:text-black">
                                    <i class="fa-solid fa-hashtag text-[9px]"></i> <?= htmlspecialchars($verification_session_code) ?>
                                </span>
                            </div>
                            <h2 class="text-xl sm:text-2xl font-black text-white print:text-black tracking-tight">
                                <?= htmlspecialchars(__t('verify.valid.heading', 'Dokumen Resmi Dinyatakan Sah & Terverifikasi')) ?>
                            </h2>
                            <p class="text-xs text-slate-400 print:text-slate-600 mt-0.5">
                                <?= htmlspecialchars(__t('verify.valid.verified_at_prefix', 'Diverifikasi melalui Pangkalan Data Arsip Resmi Lembaga pada')) ?> <strong class="text-slate-200 print:text-black"><?= $current_verify_timestamp ?></strong>.
                            </p>
                        </div>
                    </div>

                    <!-- Seal Hologram Visual (Cetak & Layar) -->
                    <div class="hidden sm:flex flex-col items-center justify-center p-3 rounded-2xl bg-emerald-950/40 border border-emerald-500/30 text-center shrink-0 print:border print:border-black print:bg-white">
                        <i class="fa-solid fa-stamp text-emerald-400 text-xl print:text-black"></i>
                        <span class="text-[9px] font-black uppercase tracking-wider text-emerald-300 print:text-black mt-1">SEAL OF AUTHENTICITY</span>
                        <span class="text-[8px] font-mono text-slate-400 print:text-slate-600"><?= date('Y') ?> VERIFIED</span>
                    </div>
                </div>

                <?php if (!empty($legacy_letter_notice)): ?>
                    <!-- Keterangan Validasi Nomor Surat Lama Tetap Sah & Terpercaya -->
                    <div class="mb-4 p-4 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-xs text-amber-200 print:border-amber-700 print:bg-amber-50 print:text-amber-900 space-y-1.5 shadow-inner">
                        <div class="flex items-center gap-2 font-bold text-amber-300 print:text-amber-800 text-sm">
                            <i class="fa-solid fa-clock-rotate-left text-amber-400"></i>
                            <span><?= htmlspecialchars(__t('verify.legacy.title', 'Catatan Resmi Verifikasi Nomor Surat (Tertib Administrasi)')) ?></span>
                        </div>
                        <p class="leading-relaxed">
                            <?= htmlspecialchars($legacy_letter_notice) ?>
                        </p>
                        <div class="flex items-center gap-2 text-[11px] text-amber-300/80 print:text-amber-700 font-medium">
                            <i class="fa-solid fa-shield-check text-emerald-400"></i>
                            <span><?= htmlspecialchars(__t('verify.legacy.status_label', 'Status Kepemilikan:')) ?> <strong><?= htmlspecialchars(__t('verify.legacy.status_value', 'Fisik naskah asli lama tetap diakui SAH, BERLAKU, dan TERPERCAYA')) ?></strong> <?= htmlspecialchars(__t('verify.legacy.status_suffix', 'dalam pangkalan data resmi lembaga.')) ?></span>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Rincian Data Metadata Dokumen -->
                <div class="space-y-3.5 text-xs sm:text-sm">
                    
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="p-3.5 rounded-2xl bg-slate-950/70 border border-slate-800/80 print:bg-white print:border-slate-300">
                            <span class="text-[11px] font-bold text-slate-400 print:text-slate-600 uppercase tracking-wider block mb-1">
                                <i class="fa-solid fa-file-contract mr-1 text-emerald-400"></i> <?= htmlspecialchars(__t('verify.meta.doc_type', 'Jenis Dokumen:')) ?>
                            </span>
                            <strong class="text-sm font-black text-white print:text-black"><?= htmlspecialchars((string)$display_type, ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>

                        <div class="p-3.5 rounded-2xl bg-slate-950/70 border border-slate-800/80 print:bg-white print:border-slate-300">
                            <span class="text-[11px] font-bold text-slate-400 print:text-slate-600 uppercase tracking-wider block mb-1">
                                <i class="fa-solid fa-fingerprint mr-1 text-cyan-400"></i> <?= htmlspecialchars(__t('verify.meta.doc_num', 'Nomor Registrasi / Berkas:')) ?>
                            </span>
                            <div class="flex items-center justify-between gap-2">
                                <strong class="text-sm font-mono font-bold text-cyan-300 print:text-black truncate"><?= htmlspecialchars((string)$doc_num, ENT_QUOTES, 'UTF-8') ?></strong>
                                <button type="button" onclick="copyToClipboard(<?= htmlspecialchars(json_encode((string)$doc_num), ENT_QUOTES, 'UTF-8') ?>, '<?= htmlspecialchars(__t('verify.js.doc_number', 'Nomor Dokumen'), ENT_QUOTES, 'UTF-8') ?>')" class="no-print text-slate-400 hover:text-white text-xs px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 transition" title="<?= htmlspecialchars(__t('verify.copy_number', 'Salin Nomor'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-regular fa-copy"></i>
                                </button>
                            </div>
                            <?php if (!empty($legacy_old_number)): ?>
                                <div class="mt-1.5 pt-1.5 border-t border-slate-800 text-[10px] text-amber-300 print:text-amber-800 flex items-center justify-between">
                                    <span><?= htmlspecialchars(__t('verify.meta.old_reg', 'Eks Reg Awal:')) ?> <strong class="font-mono"><?= htmlspecialchars($legacy_old_number, ENT_QUOTES, 'UTF-8') ?></strong></span>
                                    <span class="inline-flex items-center gap-1 text-[9px] bg-amber-500/20 px-1.5 py-0.5 rounded text-amber-300 font-semibold"><i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('verify.meta.trusted', 'Sah & Terpercaya')) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($doc_title) && $doc_title !== 'Surat / Dokumen Pelayanan Administrasi Sekolah'): ?>
                        <div class="p-3.5 rounded-2xl bg-slate-950/70 border border-slate-800/80 print:bg-white print:border-slate-300">
                            <span class="text-[11px] font-bold text-slate-400 print:text-slate-600 uppercase tracking-wider block mb-1">
                                <i class="fa-solid fa-heading mr-1 text-indigo-400"></i> <?= htmlspecialchars(__t('verify.meta.doc_title', 'Perihal / Judul Berkas:')) ?>
                            </span>
                            <strong class="text-slate-200 print:text-black font-semibold"><?= htmlspecialchars((string)$doc_title, ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($student_name)): ?>
                        <div class="p-3.5 rounded-2xl bg-slate-950/70 border border-slate-800/80 print:bg-white print:border-slate-300">
                            <span class="text-[11px] font-bold text-slate-400 print:text-slate-600 uppercase tracking-wider block mb-1">
                                <i class="fa-solid fa-user-check mr-1 text-amber-400"></i> <?= htmlspecialchars(__t('verify.meta.subject', 'Subjek / Nama Pemilik Dokumen:')) ?>
                            </span>
                            <strong class="text-base font-black text-amber-300 print:text-black"><?= htmlspecialchars((string)$student_name, ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>
                    <?php endif; ?>

                    <div class="p-3.5 rounded-2xl bg-slate-950/70 border border-slate-800/80 print:bg-white print:border-slate-300">
                        <span class="text-[11px] font-bold text-slate-400 print:text-slate-600 uppercase tracking-wider block mb-1">
                            <i class="fa-solid fa-calendar-check mr-1 text-blue-400"></i> <?= htmlspecialchars(__t('verify.meta.issue_date', 'Tanggal Pengesahan Resmi:')) ?>
                        </span>
                        <span class="text-slate-200 print:text-black font-semibold"><?= htmlspecialchars((string)$issue_date, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>

                    <!-- Blok Otorisasi Penandatangan Digital -->
                    <div class="p-4 sm:p-5 rounded-2xl bg-blue-950/20 border border-blue-500/30 print:border-slate-400 print:bg-slate-50 mt-4 space-y-3">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-blue-400 print:text-blue-900 block">
                            <i class="fa-solid fa-signature mr-1.5"></i> <?= htmlspecialchars(__t('verify.meta.authorization', 'Otorisasi Pengesahan Tanda Tangan Elektronik:')) ?>
                        </span>
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <p class="text-base sm:text-lg font-black text-white print:text-black"><?= htmlspecialchars((string)$signer_name, ENT_QUOTES, 'UTF-8') ?></p>
                                <p class="text-xs text-slate-400 print:text-slate-700 font-mono">NIP. <?= htmlspecialchars((string)$signer_nip, ENT_QUOTES, 'UTF-8') ?></p>
                                <p class="text-xs text-blue-300 print:text-blue-800 font-semibold mt-0.5"><?= htmlspecialchars((string)$signer_role, ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($school['school_name'] ?? 'Lembaga Pendidikan', ENT_QUOTES, 'UTF-8') ?></p>
                            </div>
                            <div class="text-left sm:text-right shrink-0">
                                <span class="inline-flex items-center gap-1.5 rounded-xl border border-blue-500/40 bg-blue-500/20 px-3.5 py-1.5 text-xs font-bold text-blue-200 print:border-blue-700 print:bg-blue-100 print:text-blue-900">
                                    <i class="fa-solid fa-certificate text-xs"></i> <?= htmlspecialchars(__t('verify.meta.registered', 'TERDAFTAR & DIAKREDITASI')) ?>
                                </span>
                                <?php if (!empty($verify_match_source)): ?>
                                    <p class="text-[10px] text-slate-400 print:text-slate-600 mt-1"><?= htmlspecialchars(__t('verify.meta.source', 'Sumber:')) ?> <?= htmlspecialchars($verify_match_source) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Checklist Audit Keamanan Kriptografis 4 Poin -->
                    <div class="mt-4 p-4 rounded-2xl bg-slate-950/60 border border-slate-800 print:border-slate-300 print:bg-white space-y-2.5">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-slate-400 print:text-slate-700 block mb-1">
                            <i class="fa-solid fa-list-check mr-1 text-emerald-400"></i> <?= htmlspecialchars(__t('verify.audit.title', 'Hasil Audit Keamanan Sistem:')) ?>
                        </span>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                            <div class="flex items-center gap-2 text-slate-300 print:text-slate-800">
                                <i class="fa-solid fa-check text-emerald-400"></i>
                                <span><strong><?= htmlspecialchars(__t('verify.audit.integrity_label', 'Integritas Dokumen:')) ?></strong> <?= htmlspecialchars(__t('verify.audit.integrity_desc', 'Berkas utuh & tidak dimodifikasi.')) ?></span>
                            </div>
                            <div class="flex items-center gap-2 text-slate-300 print:text-slate-800">
                                <i class="fa-solid fa-check text-emerald-400"></i>
                                <span><strong><?= htmlspecialchars(__t('verify.audit.signer_label', 'Identitas Penandatangan:')) ?></strong> <?= htmlspecialchars(__t('verify.audit.signer_desc', 'Pejabat sah terdaftar aktif.')) ?></span>
                            </div>
                            <div class="flex items-center gap-2 text-slate-300 print:text-slate-800">
                                <i class="fa-solid fa-check text-emerald-400"></i>
                                <span><strong><?= htmlspecialchars(__t('verify.audit.database_label', 'Pangkalan Data:')) ?></strong> <?= htmlspecialchars(__t('verify.audit.database_desc', 'Terdaftar di arsip master sekolah.')) ?></span>
                            </div>
                            <div class="flex items-center gap-2 text-slate-300 print:text-slate-800">
                                <i class="fa-solid fa-check text-emerald-400"></i>
                                <span><strong><?= htmlspecialchars(__t('verify.audit.legal_label', 'Payung Hukum:')) ?></strong> <?= htmlspecialchars(__t('verify.audit.legal_desc', 'Sah mengacu UU ITE Pasal 5 & 11.')) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Accordion / Detail Teknis Hash TTE Kriptografis -->
                    <div class="p-3.5 rounded-2xl bg-slate-950/80 border border-slate-800/80 font-mono-code text-[11px] print:border-slate-300 print:bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2 mt-4">
                        <div class="flex items-center gap-2 text-slate-400 print:text-slate-700">
                            <i class="fa-solid fa-fingerprint text-purple-400 print:text-purple-700 text-sm"></i>
                            <span><?= htmlspecialchars(__t('verify.meta.hash', 'SHA / TTE Checksum Digest:')) ?></span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-purple-300 print:text-purple-900 font-bold tracking-wider truncate max-w-xs sm:max-w-md"><?= htmlspecialchars((string)$hash_display, ENT_QUOTES, 'UTF-8') ?></span>
                            <button type="button" onclick="copyToClipboard(<?= htmlspecialchars(json_encode((string)$hash_display), ENT_QUOTES, 'UTF-8') ?>, '<?= htmlspecialchars(__t('verify.js.crypto_hash', 'Hash Kriptografis'), ENT_QUOTES, 'UTF-8') ?>')" class="no-print text-slate-400 hover:text-white px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 transition" title="<?= htmlspecialchars(__t('verify.copy_hash', 'Salin Hash'), ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-regular fa-copy"></i>
                            </button>
                        </div>
                    </div>

                </div>

                <!-- Action Toolbar Pasca-Verifikasi (No-Print) -->
                <div class="no-print mt-8 pt-6 border-t border-slate-800 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" onclick="window.print()" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs shadow-lg shadow-emerald-500/20 transition active:scale-98">
                            <i class="fa-solid fa-print"></i>
                            <span><?= htmlspecialchars(__t('verify.print', 'Cetak Lembar Bukti')) ?></span>
                        </button>
                        <button type="button" onclick="copyCurrentUrl()" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-2xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-xs font-semibold transition active:scale-98">
                            <i class="fa-solid fa-share-nodes text-blue-400"></i>
                            <span><?= htmlspecialchars(__t('verify.share', 'Bagikan / Salin Tautan')) ?></span>
                        </button>
                    </div>
                    <div class="flex items-center gap-3 text-xs">
                        <a href="verify_document.php" class="text-blue-400 hover:text-blue-300 font-semibold inline-flex items-center gap-1.5">
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <span><?= htmlspecialchars(__t('verify.new_verify', 'Verifikasi Dokumen Baru')) ?></span>
                        </a>
                    </div>
                </div>

                <!-- Footer Khusus Cetak -->
                <div class="hidden print:block mt-8 pt-4 border-t border-slate-300 text-[10px] text-slate-500 text-center leading-relaxed">
                    <p><?= __tf('verify.print_footer', ['school' => htmlspecialchars($school['school_name'] ?? 'Sekolah'), 'date' => $current_verify_timestamp], 'Lembar Bukti Hasil Verifikasi Resmi ini dicetak secara otomatis dari Sistem Manajemen Informasi :school pada :date.') ?></p>
                    <p><?= htmlspecialchars(__t('verify.print_legal', 'Keabsahan tanda tangan elektronik dilindungi oleh Undang-Undang Republik Indonesia Nomor 11 Tahun 2008 tentang Informasi dan Transaksi Elektronik (UU ITE) serta PP Nomor 71 Tahun 2019.')) ?></p>
                </div>

            </div>

        <?php else: ?>
            <!-- ============================================================== -->
            <!-- STATE 3: VERIFIKASI GAGAL / DOKUMEN TIDAK VALID              -->
            <!-- ============================================================== -->
            <div class="relative overflow-hidden rounded-3xl border border-rose-500/40 bg-gradient-to-b from-slate-900 via-slate-900 to-rose-950/20 p-6 sm:p-10 shadow-2xl backdrop-blur certificate-watermark">
                <!-- Background Accent Glow -->
                <div class="absolute -right-20 -top-20 h-64 w-64 rounded-full bg-rose-500/10 blur-3xl pointer-events-none"></div>

                <div class="flex flex-col sm:flex-row sm:items-center gap-4 border-b border-rose-500/20 pb-6 mb-6">
                    <div class="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl bg-rose-500/20 border border-rose-500/40 text-rose-400 text-3xl shadow-lg shadow-rose-500/20">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                    </div>
                    <div>
                        <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-0.5 text-[11px] font-black uppercase tracking-wider bg-rose-500/20 text-rose-300 border border-rose-500/40 mb-1">
                            <i class="fa-solid fa-shield-xmark text-[10px]"></i> <?= htmlspecialchars(__t('verify.invalid.badge', 'Verifikasi Tidak Berhasil')) ?>
                        </span>
                        <h2 class="text-xl sm:text-2xl font-black text-white tracking-tight">
                            <?= htmlspecialchars(__t('verify.invalid.heading', 'Keaslian Dokumen Tidak Dapat Dikonfirmasi')) ?>
                        </h2>
                        <p class="text-xs text-rose-300 font-medium mt-0.5">
                            <?= !empty($verify_error) ? htmlspecialchars($verify_error) : htmlspecialchars(__t('verify.invalid.default_error', 'Dokumen tidak terdaftar atau token verifikasi tidak cocok dengan pangkalan data resmi.')) ?>
                        </p>
                    </div>
                </div>

                <div class="space-y-4 text-xs sm:text-sm">
                    <div class="p-4 rounded-2xl bg-slate-950/70 border border-slate-800 space-y-2">
                        <span class="text-xs font-bold text-slate-300 uppercase tracking-wider block">
                            <i class="fa-solid fa-circle-question mr-1 text-rose-400"></i> <?= htmlspecialchars(__t('verify.invalid.causes_title', 'Kemungkinan Penyebab:')) ?>
                        </span>
                        <ul class="list-disc list-inside space-y-1 text-slate-400 text-xs pl-1">
                            <li><?= htmlspecialchars(__t('verify.invalid.cause_1', 'Nomor registrasi dokumen atau kode legalisir salah ketik saat pencarian manual.')) ?></li>
                            <li><?= htmlspecialchars(__t('verify.invalid.cause_2', 'Tautan verifikasi terpotong saat disalin atau kode QR buram/rusak pada cetakan fisik.')) ?></li>
                            <li><?= htmlspecialchars(__t('verify.invalid.cause_3', 'Dokumen merupakan draf lampau yang telah dibatalkan atau ditarik kembali oleh pihak sekolah.')) ?></li>
                            <li><?= htmlspecialchars(__t('verify.invalid.cause_4', 'Kandungan teks atau tanda tangan pada dokumen telah dimodifikasi di luar pangkalan data resmi.')) ?></li>
                        </ul>
                    </div>

                    <!-- Formulir Coba Lagi -->
                    <div class="p-5 rounded-2xl bg-slate-950/80 border border-slate-800 space-y-3">
                        <span class="text-xs font-bold text-slate-200 block">
                            <i class="fa-solid fa-rotate-right mr-1 text-blue-400"></i> <?= htmlspecialchars(__t('verify.invalid.retry_title', 'Coba Periksa Ulang dengan Nomor / Kode Lain:')) ?>
                        </span>
                        <form method="GET" action="verify_document.php" class="flex flex-col sm:flex-row gap-2">
                            <input type="text" 
                                   name="q" 
                                   value="<?= htmlspecialchars($search_q ?: $doc_num) ?>" 
                                   placeholder="<?= htmlspecialchars(__t('verify.invalid.retry_placeholder', 'Masukkan Nomor Dokumen / Kode Legalisir'), ENT_QUOTES, 'UTF-8') ?>" 
                                   required
                                   class="flex-1 px-4 py-2.5 rounded-xl bg-slate-900 border border-slate-700 text-sm text-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                            <button type="submit" class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white font-bold text-xs transition">
                                <i class="fa-solid fa-magnifying-glass"></i>
                                <span><?= htmlspecialchars(__t('verify.invalid.retry_button', 'Periksa Ulang')) ?></span>
                            </button>
                        </form>
                    </div>

                    <!-- Tindakan Lanjutan -->
                    <div class="pt-4 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs">
                        <a href="verify_document.php" class="text-slate-400 hover:text-white inline-flex items-center gap-1.5 font-medium">
                            <i class="fa-solid fa-house"></i>
                            <span><?= htmlspecialchars(__t('verify.invalid.back_verify', 'Kembali ke Halaman Verifikasi Utama')) ?></span>
                        </a>
                        <a href="kontak.php" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 font-bold border border-slate-700 transition">
                            <i class="fa-solid fa-headset text-emerald-400"></i>
                            <span><?= htmlspecialchars(__t('verify.invalid.contact', 'Hubungi Layanan Tata Usaha Sekolah')) ?></span>
                        </a>
                    </div>
                </div>
            </div>

        <?php endif; ?>

        <!-- Footer Hak Cipta & Keamanan (No-Print) -->
        <footer class="no-print mt-8 text-center space-y-2 text-xs text-slate-500">
            <p>
                <i class="fa-solid fa-lock text-emerald-400 mr-1"></i> <?= htmlspecialchars(__t('verify.footer.security', 'Keabsahan dan integritas dokumen dilindungi oleh UU ITE No. 11/2008 & Sistem Informasi Sekolah.')) ?>
            </p>
            <p>
                &copy; <?= date('Y') ?> <strong class="text-slate-400"><?= htmlspecialchars($school['school_name'] ?? 'Sistem Sekolah') ?></strong>. <?= htmlspecialchars(__t('verify.footer.copyright', 'Seluruh hak cipta dilindungi undang-undang.')) ?>
            </p>
        </footer>

    </main>

    <!-- ============================================================== -->
    <!-- MODAL PEMINDAI KAMERA QR (HTML5 QR CODE SCANNER)              -->
    <!-- ============================================================== -->
    <div id="cameraScannerModal" class="no-print fixed inset-0 z-50 hidden bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="relative w-full max-w-lg rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl space-y-4">
            <div class="flex items-center justify-between border-b border-slate-800 pb-3">
                <div class="flex items-center gap-2 text-white font-bold text-sm">
                    <i class="fa-solid fa-camera text-emerald-400"></i>
                    <span><?= htmlspecialchars(__t('verify.camera.title', 'Pindai Kode QR Dokumen')) ?></span>
                </div>
                <button type="button" onclick="stopCameraScanner()" class="h-8 w-8 rounded-full bg-slate-800 hover:bg-slate-700 text-slate-400 hover:text-white flex items-center justify-center transition">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            
            <p class="text-xs text-slate-400">
                <?= htmlspecialchars(__t('verify.camera.desc', 'Arahkan kamera ke Kode QR tanda tangan elektronik pada dokumen fisik atau layar Anda.')) ?>
            </p>

            <!-- Video Viewport -->
            <div id="qrReaderViewport" class="overflow-hidden rounded-2xl bg-black aspect-square w-full max-w-sm mx-auto flex items-center justify-center border border-slate-800">
                <span class="text-xs text-slate-500"><?= htmlspecialchars(__t('verify.camera.preparing', 'Menyiapkan kamera...')) ?></span>
            </div>

            <div class="flex items-center justify-between text-xs text-slate-400 pt-2">
                <span><?= htmlspecialchars(__t('verify.camera.hint', 'Pencahayaan terang membantu pembacaan lebih cepat.')) ?></span>
                <button type="button" onclick="stopCameraScanner()" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-200">
                    <?= htmlspecialchars(__t('verify.camera.cancel', 'Batal')) ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Toast Notification Element -->
    <div id="toastNotification" class="no-print fixed bottom-6 right-6 z-50 transform translate-y-20 opacity-0 transition-all duration-300 pointer-events-none flex items-center gap-3 px-4 py-3 rounded-2xl bg-slate-900 border border-slate-700 text-white text-xs shadow-2xl">
        <i class="fa-solid fa-circle-check text-emerald-400 text-base" id="toastIcon"></i>
        <span id="toastMessage"><?= htmlspecialchars(__t('verify.toast.success', 'Tindakan berhasil!')) ?></span>
    </div>

    <!-- JavaScript Interaktif -->
    <script>
        // 1. Manajer Tema (Terang / Gelap)
        function initTheme() {
            const savedTheme = localStorage.getItem('v_doc_theme');
            const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            const isDark = savedTheme ? (savedTheme === 'dark') : true; // Default dark elegan
            applyTheme(isDark);
        }

        function applyTheme(isDark) {
            const htmlEl = document.documentElement;
            const themeIcon = document.getElementById('themeIcon');
            const themeLabel = document.getElementById('themeLabel');
            
            if (isDark) {
                htmlEl.classList.add('dark');
                if (themeIcon) themeIcon.className = 'fa-solid fa-sun text-amber-400';
                if (themeLabel) themeLabel.textContent = <?= json_encode(__t('verify.js.theme_light', 'Mode Terang')) ?>;
                localStorage.setItem('v_doc_theme', 'dark');
            } else {
                htmlEl.classList.remove('dark');
                if (themeIcon) themeIcon.className = 'fa-solid fa-moon text-indigo-400';
                if (themeLabel) themeLabel.textContent = <?= json_encode(__t('verify.js.theme_dark', 'Mode Gelap')) ?>;
                localStorage.setItem('v_doc_theme', 'light');
            }
        }

        function toggleTheme() {
            const isCurrentlyDark = document.documentElement.classList.contains('dark');
            applyTheme(!isCurrentlyDark);
        }

        // 2. Notifikasi Toast
        function showToast(message, isError = false) {
            const toast = document.getElementById('toastNotification');
            const toastMessage = document.getElementById('toastMessage');
            const toastIcon = document.getElementById('toastIcon');
            if (!toast || !toastMessage) return;

            toastMessage.textContent = message;
            if (isError) {
                toastIcon.className = 'fa-solid fa-circle-exclamation text-rose-400 text-base';
            } else {
                toastIcon.className = 'fa-solid fa-circle-check text-emerald-400 text-base';
            }

            toast.classList.remove('translate-y-20', 'opacity-0');
            toast.classList.add('translate-y-0', 'opacity-100');

            setTimeout(() => {
                toast.classList.remove('translate-y-0', 'opacity-100');
                toast.classList.add('translate-y-20', 'opacity-0');
            }, 3000);
        }

        // 3. Salin ke Papan Klip (Clipboard)
        function copyToClipboard(text, label = <?= json_encode(__t('verify.js.text_default', 'Teks')) ?>) {
            if (!text || text === '-') return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    showToast(label + ' ' + <?= json_encode(__t('verify.js.copied_clipboard', 'berhasil disalin ke papan klip!')) ?>);
                }).catch(() => {
                    fallbackCopy(text, label);
                });
            } else {
                fallbackCopy(text, label);
            }
        }

        function fallbackCopy(text, label) {
            const temp = document.createElement('textarea');
            temp.value = text;
            document.body.appendChild(temp);
            temp.select();
            document.execCommand('copy');
            document.body.removeChild(temp);
            showToast(label + ' ' + <?= json_encode(__t('verify.js.copied', 'berhasil disalin!')) ?>);
        }

        function copyCurrentUrl() {
            copyToClipboard(window.location.href, <?= json_encode(__t('verify.js.verify_link', 'Tautan Verifikasi Dokumen')) ?>);
        }

        // 4. Integrasi Pemindai Kamera QR (HTML5 QR Code)
        let html5QrScannerInstance = null;

        function startCameraScanner() {
            const modal = document.getElementById('cameraScannerModal');
            if (!modal) return;
            modal.classList.remove('hidden');

            if (typeof Html5Qrcode === 'undefined') {
                showToast(<?= json_encode(__t('verify.js.scanner_not_ready', 'Pustaka pemindai belum siap. Gunakan input manual atau unggah gambar.')) ?>, true);
                return;
            }

            if (!html5QrScannerInstance) {
                html5QrScannerInstance = new Html5Qrcode("qrReaderViewport");
            }

            const config = { fps: 10, qrbox: { width: 250, height: 250 } };
            html5QrScannerInstance.start(
                { facingMode: "environment" },
                config,
                onQrCodeScanned,
                (errorMessage) => {
                    // Scanning ongoing, abaikan log frame
                }
            ).catch(err => {
                showToast(<?= json_encode(__t('verify.js.camera_error_prefix', 'Tidak dapat mengakses kamera:')) ?> + ' ' + err, true);
                stopCameraScanner();
            });
        }

        function stopCameraScanner() {
            const modal = document.getElementById('cameraScannerModal');
            if (modal) modal.classList.add('hidden');
            if (html5QrScannerInstance) {
                html5QrScannerInstance.stop().then(() => {
                    html5QrScannerInstance.clear();
                }).catch(() => {});
            }
        }

        function onQrCodeScanned(decodedText) {
            stopCameraScanner();
            showToast(<?= json_encode(__t('verify.js.qr_detected', 'Kode QR terdeteksi! Memverifikasi...')) ?>);
            // Jika decodedText adalah URL yang menuju ke sistem ini
            if (decodedText.startsWith('http://') || decodedText.startsWith('https://')) {
                window.location.href = decodedText;
            } else {
                window.location.href = 'verify_document.php?q=' + encodeURIComponent(decodedText);
            }
        }

        function handleQrFileUpload(input) {
            if (!input.files || input.files.length === 0) return;
            const file = input.files[0];

            if (typeof Html5Qrcode === 'undefined') {
                showToast(<?= json_encode(__t('verify.js.scanner_not_loaded', 'Pustaka pemindai belum termuat.')) ?>, true);
                return;
            }

            const scanner = new Html5Qrcode("qrReaderViewport");
            scanner.scanFile(file, true)
                .then(decodedText => {
                    onQrCodeScanned(decodedText);
                })
                .catch(err => {
                    showToast(<?= json_encode(__t('verify.js.qr_not_detected', 'Kode QR tidak terdeteksi pada gambar. Pastikan gambar jelas.')) ?>, true);
                });
        }

        // Inisialisasi saat halaman dimuat
        document.addEventListener('DOMContentLoaded', () => {
            initTheme();
        });
    </script>

<?php if (function_exists('renderDbOfflineScript')) { renderDbOfflineScript(); } ?>
</body>
</html>
