<?php
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['guru', 'administrator', 'staf']);

$user_id = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';

$exam_id = (int) ($_GET['id'] ?? 0);
if ($exam_id <= 0) {
    header("Location: exams.php");
    exit;
}

// Ambil info ujian
$stmt_e = $pdo->prepare("
    SELECT e.*, u.name as teacher_name, c.name as class_name 
    FROM exams e 
    JOIN users u ON e.teacher_id = u.id 
    LEFT JOIN classes c ON e.class_id = c.id 
    WHERE e.id = ?
");
$stmt_e->execute([$exam_id]);
$exam = $stmt_e->fetch();

if (!$exam) {
    header("Location: exams.php?error=not_found");
    exit;
}

// Jika guru, pastikan hanya mengekspor ujian buatannya (kecuali admin/staf)
if ($user_role === 'guru' && (int)$exam['teacher_id'] !== $user_id) {
    header("Location: exams.php?error=unauthorized");
    exit;
}

// Ambil seluruh data submission siswa
$stmt_all = $pdo->prepare("
    SELECT es.*, u.name as student_name, u.email as student_email 
    FROM exam_submissions es 
    JOIN users u ON es.student_id = u.id 
    WHERE es.exam_id = ? 
    ORDER BY es.score DESC, es.submitted_at ASC
");
$stmt_all->execute([$exam_id]);
$submissions = $stmt_all->fetchAll();

// Siapkan nama file CSV
$clean_title = preg_replace('/[^A-Za-z0-9_\-]/', '_', $exam['title']);
$filename = "Rekap_Nilai_" . substr($clean_title, 0, 30) . "_" . date('Ymd_His') . ".csv";

// Kirim header file download CSV
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// Tulis UTF-8 BOM agar terbaca sempurna di Microsoft Excel
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Baris Metadata Header
fputcsv($output, [__t('exam.export.rekapitulasi_nilai', 'REKAPITULASI NILAI UJIAN / LATIHAN SEKOLAH')]);
fputcsv($output, [__t('exam.export.judul_paket', 'Judul Paket'), $exam['title']]);
fputcsv($output, [__t('exam.export.jenjang_pendidikan', 'Jenjang Pendidikan'), getExamLevelLabel($exam['education_level'] ?? 'all')]);
fputcsv($output, [__t('exam.export.target_kelas', 'Target Kelas / Rombel'), !empty($exam['class_name']) ? $exam['class_name'] : __t('exam.export.semua_kelas_terbuka', 'Semua Kelas (Terbuka)')]);
fputcsv($output, [__t('exam.export.mata_pelajaran', 'Mata Pelajaran'), $exam['subject']]);
fputcsv($output, [__t('exam.export.kategori', 'Kategori'), getExamCategoryLabel($exam['category'])]);
fputcsv($output, [__t('exam.export.guru_pengampu', 'Guru Pengampu'), $exam['teacher_name']]);
fputcsv($output, [__t('exam.export.standar_kkm', 'Standar KKM'), $exam['passing_grade']]);
fputcsv($output, [__t('exam.export.tanggal_ekspor', 'Tanggal Ekspor'), date('d/m/Y H:i:s') . ' WIB']);
fputcsv($output, []); // Baris Kosong

// Ambil info apakah ada soal esai
$stmt_q_cnt = $pdo->prepare("SELECT COUNT(*) FROM exam_questions WHERE exam_id = ? AND question_type = 'essay'");
$stmt_q_cnt->execute([$exam_id]);
$has_essay = ((int)$stmt_q_cnt->fetchColumn()) > 0;

// Baris Judul Kolom Tabel
$csv_headers = [
    'No',
    __t('exam.export.nama_siswa', 'Nama Siswa'),
    __t('exam.export.email_siswa', 'Email Siswa'),
    __t('exam.export.jawaban_benar_pg', 'Jawaban Benar (PG)'),
    __t('exam.export.total_soal', 'Total Soal'),
    __t('exam.export.nilai_akhir', 'Nilai Akhir'),
    __t('exam.export.standar_kkm', 'Standar KKM'),
    __t('exam.export.status_kkm', 'Status KKM'),
    __t('exam.export.nilai_awal', 'Nilai Awal (Sebelum Remedial)'),
    __t('exam.export.status_sesi', 'Status Sesi'),
];
if ($has_essay) {
    $csv_headers[] = __t('exam.export.status_koreksi_esai', 'Status Koreksi Esai');
}
$csv_headers[] = __t('exam.export.waktu_pengumpulan', 'Waktu Pengumpulan');

fputcsv($output, $csv_headers);

// Baris Data Siswa
$no = 1;
foreach ($submissions as $sub) {
    $score_val = (float) $sub['score'];
    $is_pass = ($score_val >= $exam['passing_grade']);
    $is_remedial = (!empty($sub['is_remedial']) && (int)$sub['is_remedial'] === 1);
    
    $prev_score_str = '-';
    if ($is_remedial && $sub['previous_score'] !== null) {
        $prev_score_str = number_format((float)$sub['previous_score'], 1);
    }

    $row = [
        $no++,
        $sub['student_name'],
        $sub['student_email'],
        $sub['total_correct'],
        $sub['total_questions'],
        number_format($score_val, 1),
        $exam['passing_grade'],
        $is_pass ? __t('exam.export.lulus_kkm', 'Lulus KKM') : __t('exam.export.belum_tuntas', 'Belum Tuntas (Perlu Remedial)'),
        $prev_score_str,
        $is_remedial ? __t('exam.export.hasil_remedial', 'Hasil Remedial') : __t('exam.export.ujian_pertama', 'Ujian Pertama'),
    ];

    if ($has_essay) {
        $row[] = (!empty($sub['essay_graded']) && (int)$sub['essay_graded'] === 1) ? __t('exam.export.sudah_dikoreksi', 'Sudah Dikoreksi') : __t('exam.export.menunggu_koreksi', 'Menunggu Koreksi Guru');
    }

    $row[] = date('d/m/Y H:i', strtotime($sub['submitted_at']));

    fputcsv($output, $row);
}

fclose($output);
exit;
