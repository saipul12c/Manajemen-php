<?php
/**
 * DOKUMEN CETAK RESMI EVALUASI CBT & SELEKSI PPDB
 * Standar Kementerian Pendidikan, Kebudayaan, Riset, dan Teknologi
 * Mendukung:
 * 1. Berita Acara & Rekapitulasi Nilai (mode=rekap)
 * 2. Berita Acara Pelaksanaan Ruang Ujian / BAP (mode=bap)
 * 3. Daftar Hadir Fisik Peserta Ujian / Presensi Zig-Zag (mode=presensi)
 */
require_once __DIR__ . "/../../config/database.php";

requireLogin();

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

// Hanya guru, admin, dan staf yang diizinkan mencetak Berita Acara & Daftar Nilai resmi
if (!in_array($user_role, ['guru', 'administrator', 'staf'], true)) {
    header("Location: exams.php?error=unauthorized");
    exit;
}

$exam_id = (int) ($_GET['id'] ?? 0);
if ($exam_id <= 0) {
    header("Location: exams.php");
    exit;
}

$mode = $_GET['mode'] ?? 'rekap'; // 'rekap', 'bap', 'presensi'
if (!in_array($mode, ['rekap', 'bap', 'presensi'], true)) {
    $mode = 'rekap';
}

$selected_proctor_id = (int)($_GET['proctor_id'] ?? 0);

// Ambil info ujian
$stmt_e = $pdo->prepare("
    SELECT e.*, u.name as teacher_name, u.email as teacher_email, u.nip as teacher_nip, u.title_degree as teacher_degree, u.signature_image as teacher_signature_image,
           c.name as class_name 
    FROM exams e 
    JOIN users u ON e.teacher_id = u.id 
    LEFT JOIN classes c ON e.class_id = c.id 
    WHERE e.id = ?
");
$stmt_e->execute([$exam_id]);
$exam = $stmt_e->fetch();

if (!$exam) {
    header("Location: exams.php?error=notfound");
    exit;
}

if ($user_role === 'guru' && (int)$exam['teacher_id'] !== $user_id && !isExamProctor($pdo, $exam_id, $user_id)) {
    header("Location: exams.php?error=unauthorized");
    exit;
}

$is_ppdb_exam = (!empty($exam['is_ppdb']) && (int)$exam['is_ppdb'] === 1);

// Ambil butir soal
$stmt_q = $pdo->prepare("SELECT * FROM exam_questions WHERE exam_id = ? ORDER BY id ASC");
$stmt_q->execute([$exam_id]);
$questions = $stmt_q->fetchAll();

$total_questions = count($questions);
$essay_count = count(array_filter($questions, fn($q) => ($q['question_type'] ?? 'multiple_choice') === 'essay'));
$pg_count = $total_questions - $essay_count;

// Ambil Pengawas Ruang Terdaftar (exam_proctors)
$stmt_proc = $pdo->prepare("
    SELECT ep.*, u.name as proctor_name, u.nip as proctor_nip, u.role as proctor_role 
    FROM exam_proctors ep
    JOIN users u ON ep.teacher_id = u.id
    WHERE ep.exam_id = ?
    ORDER BY ep.room_name ASC, ep.session_number ASC
");
$stmt_proc->execute([$exam_id]);
$assigned_proctors = $stmt_proc->fetchAll();

// Proktor aktif untuk BAP
$active_proctor = null;
if ($selected_proctor_id > 0) {
    foreach ($assigned_proctors as $ap) {
        if ((int)$ap['id'] === $selected_proctor_id) {
            $active_proctor = $ap;
            break;
        }
    }
}
if (!$active_proctor && !empty($assigned_proctors)) {
    $active_proctor = $assigned_proctors[0];
}

$room_display = $active_proctor['room_name'] ?? 'Laboratorium Komputer 1';
$session_display = $active_proctor['session_number'] ?? 1;
$proctor_1_name = $active_proctor['proctor_name'] ?? $exam['teacher_name'];
$proctor_1_nip = $active_proctor['proctor_nip'] ?? ($exam['teacher_nip'] ?? '-');
$proctor_2_name = !empty($assigned_proctors[1]) ? $assigned_proctors[1]['proctor_name'] : 'Teknisi / Proktor CBT';
$proctor_2_nip = !empty($assigned_proctors[1]['proctor_nip']) ? $assigned_proctors[1]['proctor_nip'] : '-';

// Ambil data peserta & pengerjaan
$submissions = [];
$participants = [];

if ($is_ppdb_exam) {
    // Ambil dari berkas PPDB
    $stmt_p = $pdo->query("
        SELECT id, registration_no as id_number, full_name as student_name, chosen_major as class_or_track, 
               cbt_status, cbt_score, selection_score, cbt_start_time
        FROM ppdb_registrations 
        ORDER BY registration_no ASC
    ");
    $participants = $stmt_p->fetchAll();

    foreach ($participants as $p) {
        if (!empty($p['cbt_score']) || ($p['cbt_status'] ?? '') === 'selesai') {
            $submissions[] = [
                'student_name' => $p['student_name'],
                'student_email' => $p['id_number'],
                'total_correct' => '-',
                'total_questions' => $total_questions,
                'score' => (float)$p['cbt_score'],
                'selection_score' => (float)$p['selection_score'],
                'is_remedial' => 0
            ];
        }
    }
} else {
    // Siswa Reguler
    $stmt_sub = $pdo->prepare("
        SELECT es.*, u.name as student_name, u.email as student_email, u.nisn as student_nisn
        FROM exam_submissions es 
        JOIN users u ON es.student_id = u.id 
        WHERE es.exam_id = ? 
        ORDER BY u.name ASC
    ");
    $stmt_sub->execute([$exam_id]);
    $submissions = $stmt_sub->fetchAll();

    if (!empty($exam['class_id'])) {
        $stmt_all = $pdo->prepare("
            SELECT u.id, u.nisn as id_number, u.name as student_name, c.name as class_or_track, es.id as has_submitted, es.score as cbt_score
            FROM users u
            LEFT JOIN classes c ON u.class_id = c.id
            LEFT JOIN exam_submissions es ON (es.student_id = u.id AND es.exam_id = ?)
            WHERE u.class_id = ? AND u.role = 'siswa'
            ORDER BY u.name ASC
        ");
        $stmt_all->execute([$exam_id, $exam['class_id']]);
        $participants = $stmt_all->fetchAll();
    } else {
        foreach ($submissions as $s) {
            $participants[] = [
                'id_number' => $s['student_nisn'] ?: $s['student_email'],
                'student_name' => $s['student_name'],
                'class_or_track' => $exam['class_name'] ?? 'Reguler',
                'has_submitted' => 1,
                'cbt_score' => $s['score']
            ];
        }
    }
}

$total_registered = count($participants);
$total_participants = count($submissions);
$absent_count = max(0, $total_registered - $total_participants);

$pass_count = 0;
$fail_count = 0;
$total_score_sum = 0;
$highest_score = 0;
$lowest_score = 100;

if ($total_participants > 0) {
    foreach ($submissions as $s) {
        $sc = (float) $s['score'];
        $total_score_sum += $sc;
        if ($sc > $highest_score) $highest_score = $sc;
        if ($sc < $lowest_score) $lowest_score = $sc;
        if ($sc >= $exam['passing_grade']) {
            $pass_count++;
        } else {
            $fail_count++;
        }
    }
    $avg_score = $total_score_sum / $total_participants;
} else {
    $lowest_score = 0;
    $avg_score = 0;
}

$pass_percentage = ($total_participants > 0) ? round(($pass_count / $total_participants) * 100, 1) : 0;

// Format Tanggal Indonesia
function tgl_indo($timestamp) {
    $hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    $bulan = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    $w_day = $hari[date('w', $timestamp)];
    $day = date('j', $timestamp);
    $month = $bulan[(int)date('n', $timestamp)];
    $year = date('Y', $timestamp);

    return [
        'hari' => $w_day,
        'tanggal' => "$day $month $year",
        'lengkap' => "$w_day, $day $month $year"
    ];
}

$exam_date_ts = !empty($exam['start_time']) ? strtotime($exam['start_time']) : (!empty($exam['created_at']) ? strtotime($exam['created_at']) : time());
$info_tgl_ujian = tgl_indo($exam_date_ts);
$info_tgl_cetak = tgl_indo(time());

$cat_label = $is_ppdb_exam ? 'CBT SELEKSI PPDB' : (EXAM_CATEGORIES[$exam['category']]['label'] ?? strtoupper($exam['category']));
$doc_number = sprintf("421.5 / %03d / %s / %s / %s", $exam['id'], ($mode === 'bap' ? 'BAP-CBT' : ($mode === 'presensi' ? 'DH-CBT' : 'REKAP-CBT')), date('m'), date('Y'));
$school_info = getSchoolSettings($pdo);
?>
<!DOCTYPE html>
<html lang="<?= getCurrentLang() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $mode === 'bap' ? htmlspecialchars(__t('exam.print.berita_acara_bap')) : ($mode === 'presensi' ? htmlspecialchars(__t('exam.print.daftar_hadir')) : __t('exam.print.rekap_nilai', 'Rekap Nilai')) ?> - <?= htmlspecialchars($exam['title']) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        body {
            font-family: 'Times New Roman', Times, serif;
            color: #111827;
            background-color: #f3f4f6;
            line-height: 1.4;
            font-size: 11pt;
            padding: 20px;
        }
        .page-container {
            max-width: 820px;
            margin: 0 auto;
            background: #ffffff;
            padding: 35px 45px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
            border-radius: 8px;
        }
        
        /* Floating Toolbar (Screen only) */
        .toolbar {
            max-width: 820px;
            margin: 0 auto 16px auto;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            background: #1e293b;
            padding: 12px 20px;
            border-radius: 12px;
            color: #ffffff;
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 13px;
            gap: 10px;
        }
        .toolbar-group {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .toolbar a, .toolbar button, .toolbar select {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 12px;
            cursor: pointer;
            text-decoration: none;
            border: none;
            transition: all 0.15s ease;
        }
        .btn-tab {
            background: rgba(255, 255, 255, 0.1);
            color: #cbd5e1;
        }
        .btn-tab:hover {
            background: rgba(255, 255, 255, 0.2);
            color: #ffffff;
        }
        .btn-tab-active {
            background: #4f46e5;
            color: #ffffff;
            box-shadow: 0 2px 4px rgba(79, 70, 229, 0.4);
        }
        .btn-back {
            background: rgba(255, 255, 255, 0.1);
            color: #e2e8f0;
        }
        .btn-back:hover {
            background: rgba(255, 255, 255, 0.2);
            color: #ffffff;
        }
        .btn-print {
            background: #2563eb;
            color: #ffffff;
        }
        .btn-print:hover {
            background: #1d4ed8;
        }
        .proctor-select {
            background: #0f172a;
            color: #93c5fd;
            border: 1px solid rgba(255, 255, 255, 0.2);
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 11px;
        }

        /* Kop Surat Resmi */
        .kop-surat {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 20px;
            padding-bottom: 12px;
            border-bottom: 3px double #000000;
            margin-bottom: 20px;
            text-align: center;
        }
        .kop-logo {
            width: 75px;
            height: 75px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 2px solid #0f172a;
            border-radius: 14px;
            font-size: 32px;
            font-weight: bold;
            color: #1e3a8a;
            background: #f8fafc;
        }
        .kop-header h4 {
            font-size: 11pt;
            font-weight: bold;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }
        .kop-header h2 {
            font-size: 14pt;
            font-weight: 900;
            letter-spacing: 1px;
            text-transform: uppercase;
            margin: 2px 0;
            color: #0f172a;
        }
        .kop-header p {
            font-size: 9pt;
            color: #374151;
        }

        /* Judul Dokumen */
        .doc-title {
            text-align: center;
            margin-bottom: 20px;
        }
        .doc-title h3 {
            font-size: 12.5pt;
            font-weight: bold;
            text-transform: uppercase;
            text-decoration: underline;
            letter-spacing: 0.5px;
        }
        .doc-title .doc-num {
            font-size: 9.5pt;
            margin-top: 2px;
            font-weight: bold;
            color: #334155;
        }

        /* Metadata Ujian */
        .meta-table {
            width: 100%;
            margin-bottom: 16px;
            border-collapse: collapse;
            font-size: 10.5pt;
        }
        .meta-table td {
            padding: 3px 0;
            vertical-align: top;
        }
        .meta-table td.label {
            width: 28%;
            color: #1f2937;
        }
        .meta-table td.colon {
            width: 3%;
            text-align: center;
        }
        .meta-table td.value {
            width: 69%;
            font-weight: bold;
            color: #000000;
        }

        /* Teks Narasi */
        .ba-narrative {
            text-align: justify;
            margin-bottom: 16px;
            font-size: 10.5pt;
            line-height: 1.5;
            text-indent: 28px;
        }

        /* Tabel Data */
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 14px;
            margin-bottom: 16px;
            font-size: 9.5pt;
        }
        .data-table th, .data-table td {
            border: 1px solid #000000;
            padding: 5px 7px;
        }
        .data-table th {
            background-color: #f1f5f9;
            text-align: center;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 8.5pt;
        }
        .data-table td.center {
            text-align: center;
        }
        .data-table td.bold {
            font-weight: bold;
        }
        .status-lulus {
            font-weight: bold;
            color: #047857;
        }
        .status-remedial {
            font-weight: bold;
            color: #b91c1c;
        }

        /* Zig-zag Presensi Tanda Tangan */
        .sign-cell {
            padding: 8px 4px !important;
            font-size: 8.5pt;
            font-family: monospace;
            color: #1e293b;
        }

        /* Catatan Kejadian Box (BAP) */
        .incident-box {
            border: 1px solid #000000;
            padding: 10px 14px;
            margin-top: 14px;
            margin-bottom: 18px;
            font-size: 9.5pt;
            background: #fafafa;
        }
        .incident-box strong {
            display: block;
            margin-bottom: 4px;
            text-transform: uppercase;
            font-size: 9pt;
        }

        /* Ringkasan Statistik */
        .summary-box {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin-bottom: 20px;
            padding: 10px 14px;
            border: 1px dashed #475569;
            background: #fafafa;
            font-size: 9.5pt;
        }
        .summary-box .item-title {
            color: #64748b;
            font-size: 8pt;
            text-transform: uppercase;
            font-weight: bold;
        }
        .summary-box .item-val {
            font-size: 11pt;
            font-weight: bold;
            color: #0f172a;
            margin-top: 2px;
        }

        /* Tanda Tangan Dual / Triple */
        .signatures-row {
            margin-top: 28px;
            display: flex;
            justify-content: space-between;
            page-break-inside: avoid;
            font-size: 10pt;
            text-align: center;
        }
        .sign-col {
            width: 32%;
        }
        .sign-space {
            height: 60px;
        }
        .sign-name {
            font-weight: bold;
            text-decoration: underline;
        }
        .sign-nip {
            font-size: 9pt;
            color: #374151;
        }

        /* Print Media Styles */
        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body {
                background: #ffffff;
                padding: 0;
            }
            .page-container {
                box-shadow: none;
                padding: 0;
                max-width: 100%;
                border-radius: 0;
            }
            .toolbar {
                display: none !important;
            }
            @page {
                size: A4 portrait;
                margin: 15mm 15mm 15mm 15mm;
            }
            .data-table th {
                background-color: #f3f4f6 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>

    <!-- TOOLBAR LAYAR (Tidak Ikut Tercetak) -->
    <div class="toolbar">
        <div class="toolbar-group">
            <span style="font-weight: bold; color: #94a3b8; margin-right: 4px;"><?= htmlspecialchars(__t('exam.print.format_dokumen', 'Format Dokumen:')) ?></span>
            <a href="exam_print.php?id=<?= $exam_id ?>&mode=rekap<?= $selected_proctor_id ? '&proctor_id='.$selected_proctor_id : '' ?>" 
               class="btn-tab <?= $mode === 'rekap' ? 'btn-tab-active' : '' ?>">
                <i class="fa-solid fa-chart-simple"></i> <?= htmlspecialchars(__t('exam.print.rekap_nilai', 'Rekap Nilai')) ?>
            </a>
            <a href="exam_print.php?id=<?= $exam_id ?>&mode=bap<?= $selected_proctor_id ? '&proctor_id='.$selected_proctor_id : '' ?>" 
               class="btn-tab <?= $mode === 'bap' ? 'btn-tab-active' : '' ?>">
                <i class="fa-solid fa-file-signature"></i> <?= htmlspecialchars(__t('exam.print.berita_acara_bap_ruang', 'Berita Acara (BAP Ruang)')) ?>
            </a>
            <a href="exam_print.php?id=<?= $exam_id ?>&mode=presensi<?= $selected_proctor_id ? '&proctor_id='.$selected_proctor_id : '' ?>" 
               class="btn-tab <?= $mode === 'presensi' ? 'btn-tab-active' : '' ?>">
                <i class="fa-solid fa-users-viewfinder"></i> <?= htmlspecialchars(__t('exam.print.daftar_hadir_fisik', 'Daftar Hadir Fisik')) ?>
            </a>
        </div>

        <div class="toolbar-group">
            <?php if (!empty($assigned_proctors)): ?>
                <form method="GET" action="exam_print.php" style="display: inline-flex; align-items: center; gap: 4px;">
                    <input type="hidden" name="id" value="<?= $exam_id ?>">
                    <input type="hidden" name="mode" value="<?= $mode ?>">
                    <select name="proctor_id" onchange="this.form.submit()" class="proctor-select" title="<?= htmlspecialchars(__t('exam.print.pilih_ruangan_sesi_ujian', 'Pilih Ruangan & Sesi Ujian'), ENT_QUOTES, 'UTF-8') ?>">
                        <option value="0"><?= htmlspecialchars(__t('exam.print.seluruh_ruangan', '-- Seluruh Ruangan --')) ?></option>
                        <?php foreach ($assigned_proctors as $ap): ?>
                            <option value="<?= $ap['id'] ?>" <?= $selected_proctor_id === (int)$ap['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ap['room_name']) ?> <?= htmlspecialchars(__t('exam.common.sesi', '(Sesi')) ?> <?= $ap['session_number'] ?>) - <?= htmlspecialchars($ap['proctor_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>

            <a href="exam_results.php?id=<?= $exam['id'] ?>" class="btn-back">
                <i class="fa-solid fa-arrow-left"></i> <?= htmlspecialchars(__t('common.back', 'Kembali')) ?>
            </a>
            <button onclick="window.print()" class="btn-print">
                <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('info.modal_print', 'Cetak Dokumen')) ?>
            </button>
        </div>
    </div>

    <div class="page-container">

        <!-- KOP SURAT RESMI SEKOLAH -->
        <div class="kop-surat">
            <?php 
                $clean_exam_logo = !empty($school_info['school_logo']) ? resolveAssetUrl($school_info['school_logo'], '../../') : '';
                $exam_logo_exists = !empty($clean_exam_logo) && (strpos($clean_exam_logo, 'http') === 0 || file_exists(dirname(__DIR__, 2) . '/' . resolveAssetUrl($school_info['school_logo'])));
            ?>
            <div class="kop-logo">
                <?php if ($exam_logo_exists): ?>
                    <img src="<?= htmlspecialchars($clean_exam_logo) ?>" alt="<?= htmlspecialchars(__t('exam.common.logo', 'Logo'), ENT_QUOTES, 'UTF-8') ?>" style="max-height: 70px; max-width: 70px; object-fit: contain;">
                <?php else: ?>
                    <i class="fa-solid fa-graduation-cap"></i>
                <?php endif; ?>
            </div>
            <div class="kop-header">
                <h4><?= htmlspecialchars(__t('exam.print.pemerintah_daerah_provinsi_pendidikan', 'PEMERINTAH DAERAH PROVINSI PENDIDIKAN & KEBUDAYAAN')) ?></h4>
                <h2><?= htmlspecialchars($school_info['school_name'] ?? 'SISTEM MANAJEMEN AKADEMIK & CBT TERPADU') ?></h2>
                <p><?= htmlspecialchars($school_info['school_address'] ?? 'Jl. Pendidikan Raya No. 45') ?> <?= htmlspecialchars(__t('exam.common.telp', '| Telp:')) ?> <?= htmlspecialchars($school_info['school_phone'] ?? '-') ?></p>
                <p><?= htmlspecialchars(__t('exam.common.website', 'Website:')) ?> <?= htmlspecialchars($school_info['school_website'] ?? 'https://sekolah.sch.id') ?> <?= htmlspecialchars(__t('exam.common.email', '| Email:')) ?> <?= htmlspecialchars($school_info['school_email'] ?? 'info@sekolah.sch.id') ?></p>
            </div>
        </div>

        <!-- ========================================================================= -->
        <!-- MODE 1: BERITA ACARA PELAKSANAAN RUANG UJIAN (BAP)                        -->
        <!-- ========================================================================= -->
        <?php if ($mode === 'bap'): ?>
            <div class="doc-title">
                <h3><?= htmlspecialchars(__t('exam.print.berita_acara_pelaksanaan_ujian_berbasis', 'BERITA ACARA PELAKSANAAN UJIAN BERBASIS KOMPUTER (CBT)')) ?></h3>
                <div class="doc-num"><?= htmlspecialchars(__t('exam.common.nomor', 'Nomor:')) ?> <?= htmlspecialchars($doc_number) ?></div>
            </div>

            <p class="ba-narrative">
                <?= htmlspecialchars(__t('exam.common.pada_hari_ini', 'Pada hari ini,')) ?> <strong><?= $info_tgl_ujian['hari'] ?></strong> <?= htmlspecialchars(__t('exam.common.tanggal', 'tanggal')) ?> <strong><?= $info_tgl_ujian['tanggal'] ?></strong><?= htmlspecialchars(__t('exam.print.di', ', di')) ?> <strong><?= htmlspecialchars($school_info['school_name'] ?? __t('exam.print.sekolah', 'Sekolah')) ?></strong> <?= htmlspecialchars(__t('exam.print.telah_diselenggarakan_pelaksanaan_ujian', 'telah diselenggarakan Pelaksanaan Ujian Berbasis Komputer (CBT) untuk sesi ruangan dengan rincian operasional sebagai berikut:')) ?>
            </p>

            <table class="meta-table">
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.common.mata_pelajaran_paket', 'Mata Pelajaran / Paket')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars($exam['subject']) ?> &mdash; <?= htmlspecialchars($exam['title']) ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.kategori_jalur_evaluasi', 'Kategori / Jalur Evaluasi')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars($cat_label) ?> <?= htmlspecialchars(__t('exam.print.tahun_ajaran', '(Tahun Ajaran')) ?> <?= date('Y') ?>/<?= date('Y')+1 ?>)</td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.ruang_ujian_sesi', 'Ruang Ujian & Sesi')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><strong><?= htmlspecialchars($room_display) ?></strong> <?= htmlspecialchars(__t('exam.print.o_sesi', '• Sesi')) ?> <?= (int)$session_display ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.target_kelas_peminatan', 'Target Kelas / Peminatan')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= $is_ppdb_exam ? __t('exam.print.calon_siswa_baru_seleksi_ppdb', 'Calon Siswa Baru (Seleksi PPDB)') : (!empty($exam['class_name']) ? htmlspecialchars($exam['class_name']) : 'Seluruh Rombel') ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.waktu_pengerjaan', 'Waktu Pengerjaan')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= !empty($exam['start_time']) ? date('H:i', strtotime($exam['start_time'])) : '08:00' ?> <?= htmlspecialchars(__t('exam.print.s_d_selesai_durasi', 's.d. Selesai (Durasi:')) ?> <?= $exam['duration_minutes'] ?> <?= htmlspecialchars(__t('exam.print.menit', 'Menit)')) ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.statistik_kehadiran', 'Statistik Kehadiran')) ?></td>
                    <td class="colon">:</td>
                    <td class="value">
                        <?= htmlspecialchars(__t('exam.print.seharusnya', 'Seharusnya:')) ?> <strong><?= $total_registered ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></strong> <?= htmlspecialchars(__t('exam.print.hadir', '| Hadir:')) ?> <strong><?= $total_participants ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></strong> <?= htmlspecialchars(__t('exam.print.tidak_hadir', '| Tidak Hadir:')) ?> <strong><?= $absent_count ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></strong>
                    </td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.pengawas_ruang_1', 'Pengawas Ruang 1')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars($proctor_1_name) ?> <?= htmlspecialchars(__t('exam.common.nip', '(NIP:')) ?> <?= htmlspecialchars($proctor_1_nip) ?>)</td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.pengawas_ruang_2_proktor', 'Pengawas Ruang 2 / Proktor')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars($proctor_2_name) ?> <?= htmlspecialchars(__t('exam.common.nip', '(NIP:')) ?> <?= htmlspecialchars($proctor_2_nip) ?>)</td>
                </tr>
            </table>

            <!-- Catatan Kejadian Khusus Selama Pelaksanaan Ujian -->
            <div class="incident-box">
                <strong><?= htmlspecialchars(__t('exam.print.catatan_selama_pelaksanaan_ujian_ruangan', 'Catatan Selama Pelaksanaan Ujian Ruangan:')) ?></strong>
                <p style="line-height: 1.6; margin-top: 4px;">
                    <?= htmlspecialchars(__t('exam.print.1_pelaksanaan_ujian_berlangsung_secara', '1. Pelaksanaan ujian berlangsung secara aman, tertib, dan lancar sesuai dengan Standar Operasional Prosedur (SOP) CBT sekolah.')) ?><br>
                    <?= htmlspecialchars(__t('exam.print.2_seluruh_peserta_mengerjakan_lembar', '2. Seluruh peserta mengerjakan lembar ujian secara mandiri pada stasiun komputer masing-masing tanpa melakukan kecurangan.')) ?><br>
                    <?= htmlspecialchars(__t('exam.print.3_konektivitas_jaringan_lokal_lab', '3. Konektivitas jaringan lokal lab komputer dan peladen basis data berfungsi dengan prima tanpa interupsi.')) ?><br>
                    <?= htmlspecialchars(__t('exam.print.4_catatan_khusus_pengawas', '4. Catatan khusus pengawas:')) ?> <span style="font-style: italic; color: #475569;"><?= htmlspecialchars(__t('exam.print.nihil_kejadian_luar_biasa_lembar_jawaban', 'Nihil kejadian luar biasa. Lembar jawaban digital telah tersinkronisasi 100%.')) ?></span>
                </p>
            </div>

            <p style="font-size: 10pt; line-height: 1.4; margin-bottom: 14px;">
                <?= htmlspecialchars(__t('exam.print.demikian_berita_acara_ini_dibuat_dengan', 'Demikian Berita Acara ini dibuat dengan sebenarnya dalam rangkap secukupnya untuk dipergunakan sebagaimana mestinya.')) ?>
            </p>

            <!-- Tanda Tangan 3 Kolom: Pengawas 1, Pengawas 2, Kepala Sekolah -->
            <div class="signatures-row">
                <div class="sign-col">
                    <p><?= htmlspecialchars(__t('exam.common.pengawas_ruang_1', 'Pengawas Ruang 1,')) ?></p>
                    <div class="sign-space"></div>
                    <p class="sign-name"><?= htmlspecialchars($proctor_1_name) ?></p>
                    <p class="sign-nip"><?= htmlspecialchars(__t('exam.common.nip_2', 'NIP.')) ?> <?= htmlspecialchars($proctor_1_nip) ?></p>
                </div>

                <div class="sign-col">
                    <p><?= htmlspecialchars(__t('exam.common.mengetahui', 'Mengetahui,')) ?><br><?= htmlspecialchars(__t('exam.print.kepala_sekolah_ketua_panitia', 'Kepala Sekolah / Ketua Panitia')) ?></p>
                    <div class="sign-space" style="height: 46px;"></div>
                    <p class="sign-name"><?= htmlspecialchars($school_info['principal_name'] ?? __t('exam.print.kepala_sekolah', 'Kepala Sekolah')) ?></p>
                    <p class="sign-nip"><?= htmlspecialchars(__t('exam.common.nip_2', 'NIP.')) ?> <?= htmlspecialchars($school_info['principal_nip'] ?? '-') ?></p>
                </div>

                <div class="sign-col">
                    <p><?= htmlspecialchars(__t('exam.print.pengawas_ruang_2_proktor_2', 'Pengawas Ruang 2 / Proktor,')) ?></p>
                    <div class="sign-space"></div>
                    <p class="sign-name"><?= htmlspecialchars($proctor_2_name) ?></p>
                    <p class="sign-nip"><?= htmlspecialchars(__t('exam.common.nip_2', 'NIP.')) ?> <?= htmlspecialchars($proctor_2_nip) ?></p>
                </div>
            </div>

        <!-- ========================================================================= -->
        <!-- MODE 2: DAFTAR HADIR FISIK PESERTA UJIAN (PRESENSI ZIG-ZAG)               -->
        <!-- ========================================================================= -->
        <?php elseif ($mode === 'presensi'): ?>
            <div class="doc-title">
                <h3><?= htmlspecialchars(__t('exam.print.daftar_hadir_peserta_ujian_berbasis', 'DAFTAR HADIR PESERTA UJIAN BERBASIS KOMPUTER (CBT)')) ?></h3>
                <div class="doc-num"><?= htmlspecialchars(__t('exam.common.nomor', 'Nomor:')) ?> <?= htmlspecialchars($doc_number) ?></div>
            </div>

            <table class="meta-table" style="font-size: 10pt; margin-bottom: 12px;">
                <tr>
                    <td style="width: 20%; color: #374151;"><?= htmlspecialchars(__t('exam.print.mata_ujian_paket', 'Mata Ujian / Paket')) ?></td>
                    <td style="width: 3%; text-align: center;">:</td>
                    <td style="width: 42%; font-weight: bold;"><?= htmlspecialchars($exam['subject']) ?> &mdash; <?= htmlspecialchars($exam['title']) ?></td>
                    <td style="width: 15%; color: #374151;"><?= htmlspecialchars(__t('exam.print.ruang_sesi', 'Ruang / Sesi')) ?></td>
                    <td style="width: 3%; text-align: center;">:</td>
                    <td style="width: 17%; font-weight: bold;"><?= htmlspecialchars($room_display) ?> <?= htmlspecialchars(__t('exam.common.sesi', '(Sesi')) ?> <?= (int)$session_display ?>)</td>
                </tr>
                <tr>
                    <td style="color: #374151;"><?= htmlspecialchars(__t('exam.print.hari_tanggal', 'Hari, Tanggal')) ?></td>
                    <td style="text-align: center;">:</td>
                    <td style="font-weight: bold;"><?= $info_tgl_ujian['lengkap'] ?></td>
                    <td style="color: #374151;"><?= htmlspecialchars(__t('exam.print.target_kelas', 'Target Kelas')) ?></td>
                    <td style="text-align: center;">:</td>
                    <td style="font-weight: bold;"><?= $is_ppdb_exam ? 'Calon PPDB' : (!empty($exam['class_name']) ? htmlspecialchars($exam['class_name']) : __t('exam.print.semua_rombel', 'Semua Rombel')) ?></td>
                </tr>
            </table>

            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 5%;"><?= htmlspecialchars(__t('exam.common.no', 'No')) ?></th>
                        <th style="width: 22%;"><?= $is_ppdb_exam ? 'No. Registrasi PPDB' : __t('exam.print.nisn_no_ujian', 'NISN / No. Ujian') ?></th>
                        <th style="width: 33%;"><?= htmlspecialchars(__t('exam.common.nama_lengkap_peserta', 'Nama Lengkap Peserta')) ?></th>
                        <th style="width: 15%;"><?= $is_ppdb_exam ? 'Peminatan' : __t('exam.print.kelas', 'Kelas') ?></th>
                        <th style="width: 25%;" colspan="2"><?= htmlspecialchars(__t('exam.print.tanda_tangan_peserta', 'Tanda Tangan Peserta')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($participants)): ?>
                        <tr>
                            <td colspan="6" class="center" style="padding: 20px; font-style: italic; color: #64748b;">
                                <?= htmlspecialchars(__t('exam.print.belum_ada_daftar_peserta_yang_dijadwalkan', 'Belum ada daftar peserta yang dijadwalkan untuk modul ujian ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($participants as $idx => $part): ?>
                            <?php $num = $idx + 1; ?>
                            <tr>
                                <td class="center"><?= $num ?></td>
                                <td class="center font-mono" style="font-size: 8.5pt; font-weight: bold;">
                                    <?= htmlspecialchars($part['id_number'] ?: '-') ?>
                                </td>
                                <td class="bold">
                                    <?= htmlspecialchars($part['student_name']) ?>
                                </td>
                                <td class="center" style="font-size: 9pt;">
                                    <?= htmlspecialchars($part['class_or_track'] ?: '-') ?>
                                </td>
                                
                                <!-- Kolom Zig-zag Tanda Tangan: Ganjil di Kiri, Genap di Kanan -->
                                <?php if ($num % 2 !== 0): ?>
                                    <td class="sign-cell" style="width: 12.5%; border-right: none;">
                                        <?= $num ?>. .....................
                                    </td>
                                    <td class="sign-cell" style="width: 12.5%; border-left: none;"></td>
                                <?php else: ?>
                                    <td class="sign-cell" style="width: 12.5%; border-right: none;"></td>
                                    <td class="sign-cell" style="width: 12.5%; border-left: none;">
                                        <?= $num ?>. .....................
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- Rekapitulasi Presensi Bawah & TTD Pengawas -->
            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-top: 18px; font-size: 9.5pt; page-break-inside: avoid;">
                <div style="border: 1px solid #000000; padding: 8px 12px; width: 45%; background: #fafafa;">
                    <strong><?= htmlspecialchars(__t('exam.print.rekapitulasi_kehadiran_peserta', 'Rekapitulasi Kehadiran Peserta:')) ?></strong>
                    <table style="width: 100%; margin-top: 4px; font-size: 9pt;">
                        <tr>
                            <td style="width: 60%;"><?= htmlspecialchars(__t('exam.print.jumlah_peserta_seharusnya', 'Jumlah Peserta Seharusnya')) ?></td>
                            <td style="width: 10%;">:</td>
                            <td style="font-weight: bold;"><?= $total_registered ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></td>
                        </tr>
                        <tr>
                            <td><?= htmlspecialchars(__t('exam.print.jumlah_peserta_hadir', 'Jumlah Peserta Hadir')) ?></td>
                            <td>:</td>
                            <td style="font-weight: bold;"><?= $total_participants ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></td>
                        </tr>
                        <tr>
                            <td><?= htmlspecialchars(__t('exam.print.jumlah_peserta_tidak_hadir', 'Jumlah Peserta Tidak Hadir')) ?></td>
                            <td>:</td>
                            <td style="font-weight: bold; color: #b91c1c;"><?= $absent_count ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></td>
                        </tr>
                    </table>
                </div>

                <div style="width: 50%; display: flex; justify-content: space-around; text-align: center;">
                    <div style="width: 48%;">
                        <p><?= htmlspecialchars(__t('exam.common.pengawas_ruang_1', 'Pengawas Ruang 1,')) ?></p>
                        <div class="sign-space" style="height: 50px;"></div>
                        <p class="sign-name" style="font-size: 9pt;"><?= htmlspecialchars($proctor_1_name) ?></p>
                        <p class="sign-nip" style="font-size: 8.5pt;"><?= htmlspecialchars(__t('exam.common.nip_2', 'NIP.')) ?> <?= htmlspecialchars($proctor_1_nip) ?></p>
                    </div>
                    <div style="width: 48%;">
                        <p><?= htmlspecialchars(__t('exam.print.pengawas_ruang_2', 'Pengawas Ruang 2,')) ?></p>
                        <div class="sign-space" style="height: 50px;"></div>
                        <p class="sign-name" style="font-size: 9pt;"><?= htmlspecialchars($proctor_2_name) ?></p>
                        <p class="sign-nip" style="font-size: 8.5pt;"><?= htmlspecialchars(__t('exam.common.nip_2', 'NIP.')) ?> <?= htmlspecialchars($proctor_2_nip) ?></p>
                    </div>
                </div>
            </div>

        <!-- ========================================================================= -->
        <!-- MODE 3: BERITA ACARA & REKAP DAFTAR NILAI AKADEMIK (DEFAULT)              -->
        <!-- ========================================================================= -->
        <?php else: ?>
            <div class="doc-title">
                <h3><?= htmlspecialchars(__t('exam.print.berita_acara_rekapitulasi_hasil', 'BERITA ACARA & REKAPITULASI HASIL')) ?> <?= htmlspecialchars($cat_label) ?></h3>
                <div class="doc-num"><?= htmlspecialchars(__t('exam.common.nomor', 'Nomor:')) ?> <?= htmlspecialchars($doc_number) ?></div>
            </div>

            <p class="ba-narrative">
                <?= htmlspecialchars(__t('exam.common.pada_hari_ini', 'Pada hari ini,')) ?> <strong><?= $info_tgl_ujian['hari'] ?></strong> <?= htmlspecialchars(__t('exam.common.tanggal', 'tanggal')) ?> <strong><?= $info_tgl_ujian['tanggal'] ?></strong><?= htmlspecialchars(__t('exam.print.telah_diselenggarakan_pelaksanaan', ', telah diselenggarakan pelaksanaan evaluasi akademik berbasis Computer-Based Test (CBT) dengan data identitas modul dan rekapitulasi kehadiran sebagai berikut:')) ?>
            </p>

            <table class="meta-table">
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.common.mata_pelajaran_paket', 'Mata Pelajaran / Paket')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars($exam['subject']) ?> &mdash; <?= htmlspecialchars($exam['title']) ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.jenjang_kategori', 'Jenjang / Kategori')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars(getExamLevelLabel($exam['education_level'] ?? 'all')) ?> &bull; <?= htmlspecialchars($cat_label) ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.target_kelas_rombel', 'Target Kelas / Rombel')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= $is_ppdb_exam ? __t('exam.print.calon_siswa_baru_ppdb', 'Calon Siswa Baru (PPDB)') : (!empty($exam['class_name']) ? htmlspecialchars($exam['class_name']) : __t('exam.print.semua_rombel_terbuka', 'Semua Rombel (Terbuka)')) ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.guru_pengampu_penanggung_jawab', 'Guru Pengampu / Penanggung Jawab')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= htmlspecialchars($exam['teacher_name']) ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.alokasi_waktu_pengerjaan', 'Alokasi Waktu Pengerjaan')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= $exam['duration_minutes'] > 0 ? (int)$exam['duration_minutes'] . __t('exam.print.menit', 'Menit') : __t('exam.print.fleksibel_tanpa_batas_menit', 'Fleksibel (Tanpa Batas Menit)') ?></td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.komposisi_butir_soal', 'Komposisi Butir Soal')) ?></td>
                    <td class="colon">:</td>
                    <td class="value">
                        <?= htmlspecialchars(__t('exam.common.total', 'Total')) ?> <strong><?= $total_questions ?> <?= htmlspecialchars(__t('exam.common.butir', 'Butir')) ?></strong> 
                        (<?= $pg_count ?> <?= htmlspecialchars(__t('exam.print.pilihan_ganda', 'Pilihan Ganda')) ?><?= $essay_count > 0 ? ", $essay_count Esai/Uraian" : '' ?>)
                    </td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.standar_ketuntasan_kkm', 'Standar Ketuntasan (KKM)')) ?></td>
                    <td class="colon">:</td>
                    <td class="value"><?= $exam['passing_grade'] ?> / 100</td>
                </tr>
                <tr>
                    <td class="label"><?= htmlspecialchars(__t('exam.print.kehadiran_peserta_ujian', 'Kehadiran Peserta Ujian')) ?></td>
                    <td class="colon">:</td>
                    <td class="value">
                        <?= htmlspecialchars(__t('exam.print.hadir_menyelesaikan', 'Hadir & Menyelesaikan:')) ?> <strong><?= $total_participants ?> <?= htmlspecialchars(__t('exam.common.peserta', 'Peserta')) ?></strong> <?= htmlspecialchars(__t('exam.print.lulus_kkm', '| Lulus KKM:')) ?> <strong><?= $pass_count ?> <?= htmlspecialchars(__t('exam.print.peserta', 'Peserta (')) ?><?= $pass_percentage ?>%)</strong>
                    </td>
                </tr>
            </table>

            <div class="summary-box">
                <div>
                    <div class="item-title"><?= htmlspecialchars(__t('exam.print.total_peserta_hadir', 'Total Peserta Hadir')) ?></div>
                    <div class="item-val"><?= $total_participants ?> <?= htmlspecialchars(__t('exam.common.orang', 'Orang')) ?></div>
                </div>
                <div>
                    <div class="item-title"><?= htmlspecialchars(__t('exam.print.rata_rata_skor', 'Rata-Rata Skor')) ?></div>
                    <div class="item-val"><?= number_format($avg_score, 1) ?></div>
                </div>
                <div>
                    <div class="item-title"><?= htmlspecialchars(__t('exam.common.nilai_tertinggi', 'Nilai Tertinggi')) ?></div>
                    <div class="item-val"><?= number_format($highest_score, 0) ?></div>
                </div>
                <div>
                    <div class="item-title"><?= htmlspecialchars(__t('exam.print.persentase_ketuntasan', 'Persentase Ketuntasan')) ?></div>
                    <div class="item-val"><?= $pass_percentage ?>%</div>
                </div>
            </div>

            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 5%;"><?= htmlspecialchars(__t('exam.common.no', 'No')) ?></th>
                        <th style="width: 32%;"><?= htmlspecialchars(__t('exam.common.nama_lengkap_peserta', 'Nama Lengkap Peserta')) ?></th>
                        <th style="width: 25%;"><?= $is_ppdb_exam ? 'No. Registrasi PPDB' : 'Akun / Email' ?></th>
                        <th style="width: 12%;"><?= $is_ppdb_exam ? 'Skor Seleksi' : __t('exam.print.benar_pg', 'Benar (PG)') ?></th>
                        <th style="width: 10%;"><?= htmlspecialchars(__t('exam.print.skor_cbt', 'Skor CBT')) ?></th>
                        <th style="width: 16%;"><?= htmlspecialchars(__t('exam.common.status_kkm', 'Status KKM')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($submissions)): ?>
                        <tr>
                            <td colspan="6" class="center" style="padding: 20px; font-style: italic; color: #64748b;">
                                <?= htmlspecialchars(__t('exam.print.belum_ada_lembar_jawaban_yang_terkumpul', 'Belum ada lembar jawaban yang terkumpul untuk sesi ujian ini.')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($submissions as $idx => $sub): ?>
                            <?php 
                                $sc = (float) $sub['score'];
                                $is_pass = ($sc >= $exam['passing_grade']);
                                $is_remed = !empty($sub['is_remedial']) && (int)$sub['is_remedial'] === 1;
                            ?>
                            <tr>
                                <td class="center"><?= $idx + 1 ?></td>
                                <td class="bold">
                                    <?= htmlspecialchars($sub['student_name']) ?>
                                    <?php if ($is_remed): ?>
                                        <span style="font-size: 8pt; font-weight: normal; font-style: italic;"><?= htmlspecialchars(__t('exam.print.remedial', '(Remedial)')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size: 9pt; color: #374151;"><?= htmlspecialchars($sub['student_email']) ?></td>
                                <td class="center">
                                    <?= $is_ppdb_exam ? number_format((float)($sub['selection_score'] ?? 0), 1) : "{$sub['total_correct']} / {$sub['total_questions']}" ?>
                                </td>
                                <td class="center bold" style="font-size: 11pt;"><?= number_format($sc, 0) ?></td>
                                <td class="center <?= $is_pass ? __t('exam.print.status_lulus', 'status-lulus') : __t('exam.print.status_remedial', 'status-remedial') ?>">
                                    <?= $is_pass ? 'TUNTAS / LULUS' : 'REMEDIAL' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- Tanda Tangan & Pengesahan -->
            <div style="display: flex; justify-content: space-between; align-items: flex-end; margin-top: 35px; page-break-inside: avoid;">
                <div>
                    <p style="font-size: 9.5pt; color: #475569; margin-bottom: 4px; text-align: center;"><?= htmlspecialchars(__t('exam.common.mengetahui', 'Mengetahui,')) ?></p>
                    <?= renderOfficialSignatureHtml($pdo, 'curriculum_head', [
                        'doc_type' => 'DOKUMEN_UJIAN',
                        'doc_num' => 'UJIAN-' . $exam['id'] . '/' . date('Y'),
                        'doc_title' => __t('exam.print.lembar_hasil_soal_ujian', 'Lembar Hasil & Soal Ujian'),
                        'show_city_date' => false,
                        'align' => 'center'
                    ]) ?>
                </div>

                <div>
                    <?= renderOfficialSignatureHtml($pdo, 'teacher', [
                        'teacher_id' => $exam['teacher_id'],
                        'custom_name' => !empty($exam['teacher_name']) ? ($exam['teacher_name'] . (!empty($exam['teacher_degree']) ? ', ' . $exam['teacher_degree'] : '')) : null,
                        'custom_nip' => $exam['teacher_nip'] ?? null,
                        'custom_signature_image' => $exam['teacher_signature_image'] ?? null,
                        'custom_title' => $is_ppdb_exam ? 'Ketua Panitia PPDB / Penguji' : 'Guru Pengampu / Pengawas Ujian',
                        'doc_type' => 'DOKUMEN_UJIAN',
                        'doc_num' => 'UJIAN-' . $exam['id'] . '/' . date('Y'),
                        'show_city_date' => true,
                        'align' => 'center'
                    ]) ?>
                </div>
            </div>
        <?php endif; ?>

    </div>

</body>
</html>
