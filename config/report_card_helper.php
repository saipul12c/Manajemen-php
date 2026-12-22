<?php
/**
 * Helper bersama modul e-Rapor (report_card.php, report_card_bulk.php, p5_report.php).
 *
 * Prinsip:
 * - Nilai rapor hanya memakai asesmen pada periode akademik terpilih.
 * - Komponen yang belum ada tidak dihitung sebagai nol (bobot dinormalisasi ulang).
 * - Mapel tanpa asesmen akademik tidak diberi nilai semu.
 * - Tidak ada data identitas yang dikarang; tampilkan "-" bila kosong.
 */

if (!function_exists('reportNormalizeAcademicYear')) {
    /**
     * Menyeragamkan tahun ajaran ke format "YYYY/YYYY".
     * Menerima "2026/2027", "2026-2027", "2026/27", atau "2026/2027 Ganjil".
     */
    function reportNormalizeAcademicYear(?string $value, ?string $fallback = null): string {
        $value = trim((string)$value);
        if (preg_match('/(\d{4})\s*[\/\-–]\s*(\d{2,4})/', $value, $m)) {
            $start = (int)$m[1];
            $end = (int)$m[2];
            if ($end < 100) {
                $end = (int)(substr((string)$start, 0, 2) . str_pad((string)$end, 2, '0', STR_PAD_LEFT));
            }
            if ($end <= $start) {
                $end = $start + 1;
            }
            return $start . '/' . $end;
        }
        if (preg_match('/(\d{4})/', $value, $m)) {
            $start = (int)$m[1];
            return $start . '/' . ($start + 1);
        }
        if ($fallback !== null && trim($fallback) !== '' && $fallback !== $value) {
            return reportNormalizeAcademicYear($fallback);
        }
        return '2026/2027';
    }
}

if (!function_exists('reportNormalizeSemester')) {
    /** Menyeragamkan semester menjadi "Ganjil" atau "Genap". */
    function reportNormalizeSemester(?string $value): string {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return 'Ganjil';
        }
        if (str_contains($value, 'genap') || in_array($value, ['2', 'ii', 'sem 2', 'semester 2'], true)) {
            return 'Genap';
        }
        return 'Ganjil';
    }
}

if (!function_exists('reportPeriod')) {
    /**
     * Periode akademik + rentang tanggalnya.
     * Semester Ganjil: 1 Juli - 31 Desember. Semester Genap: 1 Januari - 30 Juni tahun berikutnya.
     *
     * @return array{year:string,semester:string,start:string,end:string,start_datetime:string,end_datetime:string,label:string}
     */
    function reportPeriod(?string $academicYear, ?string $semester, ?string $fallbackYear = null): array {
        $year = reportNormalizeAcademicYear($academicYear, $fallbackYear);
        $semester = reportNormalizeSemester($semester);
        $startYear = (int)explode('/', $year)[0];
        if ($semester === 'Genap') {
            $start = ($startYear + 1) . '-01-01';
            $end = ($startYear + 1) . '-06-30';
        } else {
            $start = $startYear . '-07-01';
            $end = $startYear . '-12-31';
        }
        return [
            'year' => $year,
            'semester' => $semester,
            'start' => $start,
            'end' => $end,
            'start_datetime' => $start . ' 00:00:00',
            'end_datetime' => $end . ' 23:59:59',
            'label' => "Semester {$semester} T.A {$year}",
        ];
    }
}

if (!function_exists('reportIsGenap')) {
    function reportIsGenap(?string $semester): bool {
        return reportNormalizeSemester($semester) === 'Genap';
    }
}

if (!function_exists('reportIndonesianDate')) {
    /** Tanggal berbahasa Indonesia, mis. "20 Desember 2026". */
    function reportIndonesianDate(?string $date, bool $withWeekday = false): string {
        if ($date === null || trim($date) === '' || $date === '0000-00-00') {
            return '-';
        }
        $timestamp = strtotime($date);
        if ($timestamp === false) {
            return '-';
        }
        $months = [
            1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];
        $result = date('j', $timestamp) . ' ' . $months[(int)date('n', $timestamp)] . ' ' . date('Y', $timestamp);
        if ($withWeekday) {
            $days = [0 => 'Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
            $result = $days[(int)date('w', $timestamp)] . ', ' . $result;
        }
        return $result;
    }
}

if (!function_exists('reportFaseFromGradeLevel')) {
    /** Fase Kurikulum Merdeka (A-F) dari tingkat kelas 1-12. */
    function reportFaseFromGradeLevel($gradeLevel): string {
        $value = strtolower(trim((string)$gradeLevel));
        $value = (string)preg_replace('/^kelas\s+/', '', $value);
        $number = null;
        if (preg_match('/^(\d{1,2})\b/', $value, $m)) {
            $number = (int)$m[1];
        } else {
            $romans = ['xii' => 12, 'xi' => 11, 'x' => 10, 'ix' => 9, 'viii' => 8, 'vii' => 7, 'vi' => 6, 'v' => 5, 'iv' => 4, 'iii' => 3, 'ii' => 2, 'i' => 1];
            foreach ($romans as $roman => $equivalent) {
                if (preg_match('/^' . $roman . '(\s|$)/', $value)) {
                    $number = $equivalent;
                    break;
                }
            }
        }
        if ($number === null || $number < 1 || $number > 12) {
            return '-';
        }
        if ($number <= 2) return 'A';
        if ($number <= 4) return 'B';
        if ($number <= 6) return 'C';
        if ($number <= 9) return 'D';
        if ($number === 10) return 'E';
        return 'F';
    }
}

if (!function_exists('reportNormalizeSubjectKey')) {
    function reportNormalizeSubjectKey(string $name): string {
        $name = strtolower(trim($name));
        return (string)preg_replace('/[^a-z0-9]+/', '', $name);
    }
}

if (!function_exists('reportCanonicalSubject')) {
    /**
     * Satukan variasi nama mapel ("PJOK" vs "PJOK / Penjas", "Matematika Wajib"
     * vs "Matematika") ke nama resmi pada tabel subjects.
     *
     * @param array<int,string> $masterSubjects
     */
    function reportCanonicalSubject(string $name, array $masterSubjects): string {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        foreach ($masterSubjects as $master) {
            if (strcasecmp(trim((string)$master), $name) === 0) {
                return trim((string)$master);
            }
        }
        $key = reportNormalizeSubjectKey($name);
        foreach ($masterSubjects as $master) {
            if (reportNormalizeSubjectKey((string)$master) === $key) {
                return trim((string)$master);
            }
        }
        foreach ($masterSubjects as $master) {
            $masterKey = reportNormalizeSubjectKey((string)$master);
            if ($masterKey !== '' && $key !== '' && (str_contains($masterKey, $key) || str_contains($key, $masterKey))) {
                return trim((string)$master);
            }
        }
        return $name;
    }
}

if (!function_exists('reportSubjectList')) {
    /**
     * Daftar mapel rapor: seluruh mapel kurikulum di tabel subjects, ditambah
     * mapel yang hanya muncul di asesmen (dinormalisasi agar tidak ganda).
     *
     * @return array<int,string>
     */
    function reportSubjectList(PDO $pdo): array {
        $master = [];
        try {
            $master = $pdo->query('SELECT name FROM subjects ORDER BY name ASC')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $master = [];
        }
        $master = array_values(array_filter(array_map('trim', $master), fn($v) => $v !== ''));

        $used = [];
        try {
            $used = $pdo->query("
                SELECT subject FROM assignments
                UNION
                SELECT subject FROM exams WHERE is_ppdb IS NULL OR is_ppdb = 0
            ")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $used = [];
        }

        $list = [];
        foreach ($master as $name) {
            $list[reportNormalizeSubjectKey($name)] = $name;
        }
        foreach ($used as $name) {
            $canonical = reportCanonicalSubject((string)$name, $master);
            $key = reportNormalizeSubjectKey($canonical);
            if ($key !== '' && !isset($list[$key])) {
                $list[$key] = $canonical;
            }
        }
        return array_values($list);
    }
}

if (!function_exists('reportExamComponent')) {
    /**
     * Kelompokkan kategori asesmen ke komponen rapor.
     * Kuis/latihan/tryout bersifat formatif sehingga tidak masuk nilai rapor.
     */
    function reportExamComponent(?string $category): ?string {
        $category = strtolower(trim((string)$category));
        $map = [
            'slm' => 'uh', 'ujian_harian' => 'uh', 'harian' => 'uh', 'ulangan_harian' => 'uh', 'ph' => 'uh',
            'sts' => 'sts', 'uts' => 'sts', 'pts' => 'sts',
            'sas' => 'sas', 'uas' => 'sas', 'pas' => 'sas', 'ukk' => 'sas', 'sat' => 'sas', 'pat' => 'sas', 'us' => 'sas',
        ];
        return $map[$category] ?? null;
    }
}

if (!function_exists('reportAverage')) {
    /** @param array<int,mixed> $values */
    function reportAverage(array $values): ?float {
        $clean = [];
        foreach ($values as $value) {
            if ($value !== null && $value !== '' && is_numeric($value)) {
                $clean[] = (float)$value;
            }
        }
        return $clean ? round(array_sum($clean) / count($clean), 1) : null;
    }
}

if (!function_exists('reportWeightedScore')) {
    /**
     * Nilai akhir berbobot dengan normalisasi ulang komponen yang tersedia.
     * Mapel tanpa komponen akademik mengembalikan null (tidak diberi nilai semu).
     *
     * @param array{tugas?:?float,uh?:?float,sts?:?float,sas?:?float} $components
     * @param array<string,float>|null $weights
     */
    function reportWeightedScore(array $components, ?float $attendancePct = null, ?array $weights = null): ?float {
        $defaults = ['tugas' => 20.0, 'uh' => 20.0, 'sts' => 25.0, 'sas' => 25.0, 'presensi' => 10.0];
        $weights = array_merge($defaults, is_array($weights) ? $weights : []);
        $sum = 0.0;
        $weightSum = 0.0;
        $hasAcademic = false;
        foreach ($weights as $key => $weight) {
            $weight = (float)$weight;
            if ($weight <= 0) {
                continue;
            }
            $value = $key === 'presensi' ? $attendancePct : ($components[$key] ?? null);
            if ($value === null || !is_numeric($value)) {
                continue;
            }
            if ($key !== 'presensi') {
                $hasAcademic = true;
            }
            $sum += (float)$value * $weight;
            $weightSum += $weight;
        }
        if (!$hasAcademic || $weightSum <= 0) {
            return null;
        }
        return round($sum / $weightSum, 1);
    }

    /**
     * Bobot nilai rapor dari pengaturan sekolah. Presensi default 0 karena
     * presensi dilaporkan terpisah, bukan bagian nilai mata pelajaran.
     *
     * @return array<string,float>
     */
    function reportWeightsFromSettings(array $schoolInfo): array {
        $weight = static function (string $key, float $default) use ($schoolInfo): float {
            $raw = trim((string)($schoolInfo[$key] ?? ''));
            return $raw === '' ? $default : max(0.0, (float)$raw);
        };
        $weights = [
            'tugas' => $weight('report_weight_tugas', 20.0),
            'uh' => $weight('report_weight_uh', 20.0),
            'sts' => $weight('report_weight_sts', 25.0),
            'sas' => $weight('report_weight_sas', 25.0),
            'presensi' => $weight('report_weight_presensi', 0.0),
        ];
        // Jangan biarkan seluruh bobot 0 menghapus semua nilai.
        if (array_sum($weights) <= 0) {
            return ['tugas' => 20.0, 'uh' => 20.0, 'sts' => 25.0, 'sas' => 25.0, 'presensi' => 0.0];
        }
        return $weights;
    }
}

if (!function_exists('reportAttendanceSummary')) {
    /**
     * Rekap presensi pada periode terpilih. "terlambat" dihitung hadir untuk
     * persentase, tetapi tetap ditampilkan terpisah.
     *
     * @param array{start:string,end:string} $period
     * @return array{hadir:int,terlambat:int,sakit:int,izin:int,alpa:int,total:int,present:int,pct:?float}
     */
    function reportAttendanceSummary(PDO $pdo, int $studentId, array $period): array {
        $empty = ['hadir' => 0, 'terlambat' => 0, 'sakit' => 0, 'izin' => 0, 'alpa' => 0, 'total' => 0, 'present' => 0, 'pct' => null];
        try {
            $stmt = $pdo->prepare("
                SELECT
                    COUNT(CASE WHEN status = 'hadir' THEN 1 END) AS hadir,
                    COUNT(CASE WHEN status = 'terlambat' THEN 1 END) AS terlambat,
                    COUNT(CASE WHEN status = 'sakit' THEN 1 END) AS sakit,
                    COUNT(CASE WHEN status = 'izin' THEN 1 END) AS izin,
                    COUNT(CASE WHEN status = 'alpa' THEN 1 END) AS alpa,
                    COUNT(*) AS total
                FROM student_attendance
                WHERE student_id = ? AND `date` BETWEEN ? AND ?
            ");
            $stmt->execute([$studentId, $period['start'], $period['end']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return $empty;
            }
            $result = [
                'hadir' => (int)$row['hadir'],
                'terlambat' => (int)$row['terlambat'],
                'sakit' => (int)$row['sakit'],
                'izin' => (int)$row['izin'],
                'alpa' => (int)$row['alpa'],
                'total' => (int)$row['total'],
            ];
            $result['present'] = $result['hadir'] + $result['terlambat'];
            $result['pct'] = $result['total'] > 0 ? round($result['present'] / $result['total'] * 100, 1) : null;
            return $result;
        } catch (Throwable $e) {
            return $empty;
        }
    }
}

if (!function_exists('reportFetchStudentGrades')) {
    /**
     * Ambil komponen nilai per mapel pada periode terpilih.
     *
     * @param array<int,string> $subjects daftar mapel kanonik
     * @param array{start:string,end:string} $period
     * @return array<string,array{tugas:?float,uh:?float,sts:?float,sas:?float}>
     */
    function reportFetchStudentGrades(PDO $pdo, int $studentId, array $period, array $subjects): array {
        $bucket = [];
        foreach ($subjects as $subject) {
            $bucket[$subject] = ['tugas' => [], 'uh' => [], 'sts' => [], 'sas' => []];
        }
        $resolve = function (string $rawSubject) use ($subjects, &$bucket): ?string {
            $canonical = reportCanonicalSubject($rawSubject, $subjects);
            return isset($bucket[$canonical]) ? $canonical : null;
        };

        // Nilai tugas pada periode terpilih.
        try {
            $stmt = $pdo->prepare("
                SELECT a.subject, s.score
                FROM assignment_submissions s
                JOIN assignments a ON a.id = s.assignment_id
                WHERE s.student_id = ?
                  AND s.status = 'selesai'
                  AND s.score IS NOT NULL
                  AND DATE(COALESCE(a.due_date, a.created_at)) BETWEEN ? AND ?
            ");
            $stmt->execute([$studentId, $period['start'], $period['end']]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $subject = $resolve((string)$row['subject']);
                if ($subject !== null) {
                    $bucket[$subject]['tugas'][] = (float)$row['score'];
                }
            }
        } catch (Throwable $e) {
            // Biarkan komponen tugas kosong bila skema belum mendukung.
        }

        // Nilai ujian CBT pada periode terpilih.
        try {
            $stmt = $pdo->prepare("
                SELECT e.id, e.subject, e.category, es.score
                FROM exam_submissions es
                JOIN exams e ON e.id = es.exam_id
                WHERE es.student_id = ?
                  AND (e.is_ppdb IS NULL OR e.is_ppdb = 0)
                  AND DATE(COALESCE(e.start_time, e.due_date, e.created_at)) BETWEEN ? AND ?
                ORDER BY COALESCE(e.start_time, e.due_date, e.created_at) ASC, e.id ASC
            ");
            $stmt->execute([$studentId, $period['start'], $period['end']]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $component = reportExamComponent((string)($row['category'] ?? ''));
                if ($component === null) {
                    continue;
                }
                $subject = $resolve((string)$row['subject']);
                if ($subject !== null) {
                    $bucket[$subject][$component][] = (float)$row['score'];
                }
            }
        } catch (Throwable $e) {
            // Biarkan komponen ujian kosong bila skema belum mendukung.
        }

        $result = [];
        foreach ($bucket as $subject => $components) {
            $result[$subject] = [
                'tugas' => reportAverage($components['tugas']),
                'uh' => reportAverage($components['uh']),
                'sts' => reportAverage($components['sts']),
                'sas' => reportAverage($components['sas']),
            ];
        }
        return $result;
    }
}

if (!function_exists('reportP5Data')) {
    /**
     * Data rapor P5 per projek pada tahun ajaran terpilih.
     *
     * @return array<int,array{id:int,title:string,theme:string,phase:string,academic_year:string,note:string,dimensions:array<int,array{dimension:string,element:string,sub_element:string,predicate:?string}>}>
     */
    function reportP5Data(PDO $pdo, int $studentId, string $academicYear, ?string $semester = null, ?array $period = null): array {
        try {
            $sql = "
                SELECT p.id AS project_id, p.title, p.theme, p.phase, p.academic_year, p.semester,
                       d.id AS dimension_id, d.dimension, d.element, d.sub_element,
                       a.predicate, n.facilitator_notes
                FROM p5_projects p
                LEFT JOIN p5_project_dimensions d ON d.project_id = p.id
                LEFT JOIN p5_student_assessments a ON a.dimension_id = d.id AND a.student_id = ?
                LEFT JOIN p5_student_notes n ON n.project_id = p.id AND n.student_id = ?
                WHERE SUBSTRING_INDEX(TRIM(p.academic_year), ' ', 1) = ?
            ";
            $params = [$studentId, $studentId, $academicYear];
            if ($semester !== null) {
                $sql .= " AND (p.semester = ?";
                $params[] = $semester;
                if ($period !== null) {
                    $sql .= " OR (p.semester IS NULL AND p.created_at BETWEEN ? AND ?)";
                    $params[] = $period['start_datetime'];
                    $params[] = $period['end_datetime'];
                }
                $sql .= ")";
            }
            $sql .= " ORDER BY p.id ASC, d.id ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } catch (Throwable $e) {
            return [];
        }

        $projects = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $projectId = (int)$row['project_id'];
            if (!isset($projects[$projectId])) {
                $projects[$projectId] = [
                    'id' => $projectId,
                    'title' => (string)$row['title'],
                    'theme' => (string)$row['theme'],
                    'phase' => (string)$row['phase'],
                    'academic_year' => (string)$row['academic_year'],
                    'note' => (string)($row['facilitator_notes'] ?? ''),
                    'dimensions' => [],
                ];
            }
            if (!empty($row['dimension_id'])) {
                $projects[$projectId]['dimensions'][] = [
                    'dimension' => (string)$row['dimension'],
                    'element' => (string)$row['element'],
                    'sub_element' => (string)$row['sub_element'],
                    'predicate' => $row['predicate'] !== null ? (string)$row['predicate'] : null,
                ];
            }
        }
        return array_values($projects);
    }
}

if (!function_exists('reportP5PredicateLabel')) {
    function reportP5PredicateLabel(?string $predicate): string {
        return match (strtoupper(trim((string)$predicate))) {
            'SB' => 'Sangat Berkembang (SB)',
            'BSH' => 'Berkembang Sesuai Harapan (BSH)',
            'MB' => 'Mulai Berkembang (MB)',
            'BB' => 'Belum Berkembang (BB)',
            default => '-',
        };
    }
}

if (!function_exists('reportFetchFinalization')) {
    /** Snapshot rapor final terkunci untuk satu siswa/periode, atau null. */
    function reportFetchFinalization(PDO $pdo, int $studentId, string $academicYear, string $semester): ?array {
        try {
            $stmt = $pdo->prepare("
                SELECT f.*, uf.name AS finalized_by_name, ua.name AS approved_by_name
                FROM student_report_finalizations f
                LEFT JOIN users uf ON uf.id = f.finalized_by
                LEFT JOIN users ua ON ua.id = f.approved_by
                WHERE f.student_id = ? AND f.academic_year = ? AND f.semester = ?
                LIMIT 1
            ");
            $stmt->execute([$studentId, $academicYear, $semester]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $row['snapshot'] = json_decode((string)($row['snapshot_json'] ?? ''), true) ?: [];
            return $row;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('reportFinalize')) {
    /** Simpan snapshot nilai rapor sebagai final (draft -> final). */
    function reportFinalize(PDO $pdo, int $studentId, string $academicYear, string $semester, array $snapshot, ?float $average, int $userId): void {
        $stmt = $pdo->prepare("
            INSERT INTO student_report_finalizations
                (student_id, academic_year, semester, status, snapshot_json, average_score, finalized_by, finalized_at)
            VALUES (?, ?, ?, 'final', ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                status = 'final',
                snapshot_json = VALUES(snapshot_json),
                average_score = VALUES(average_score),
                finalized_by = VALUES(finalized_by),
                finalized_at = NOW(),
                approved_by = NULL,
                approved_at = NULL
        ");
        $stmt->execute([
            $studentId,
            $academicYear,
            $semester,
            json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            $average,
            $userId,
        ]);
    }
}

if (!function_exists('reportLock')) {
    /** Sahkan & kunci rapor final (final -> locked). */
    function reportLock(PDO $pdo, int $studentId, string $academicYear, string $semester, int $userId): bool {
        $stmt = $pdo->prepare("
            UPDATE student_report_finalizations
            SET status = 'locked', approved_by = ?, approved_at = NOW()
            WHERE student_id = ? AND academic_year = ? AND semester = ? AND status = 'final'
        ");
        $stmt->execute([$userId, $studentId, $academicYear, $semester]);
        return $stmt->rowCount() > 0;
    }
}

if (!function_exists('reportUnlock')) {
    /** Buka finalisasi/kunci kembali ke draft (administrator). */
    function reportUnlock(PDO $pdo, int $studentId, string $academicYear, string $semester): void {
        $stmt = $pdo->prepare("
            UPDATE student_report_finalizations
            SET status = 'draft', approved_by = NULL, approved_at = NULL
            WHERE student_id = ? AND academic_year = ? AND semester = ?
        ");
        $stmt->execute([$studentId, $academicYear, $semester]);
    }
}

if (!function_exists('reportIsHomeroom')) {
    function reportIsHomeroom(PDO $pdo, int $teacherId, int $classId): bool {
        if ($classId <= 0) {
            return false;
        }
        try {
            $stmt = $pdo->prepare('SELECT 1 FROM classes WHERE id = ? AND homeroom_teacher_id = ? LIMIT 1');
            $stmt->execute([$classId, $teacherId]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('reportTeachesInClass')) {
    /** Apakah guru mengajar (mapel tertentu) di rombel tersebut. */
    function reportTeachesInClass(PDO $pdo, int $teacherId, int $classId, ?string $subject = null): bool {
        if ($classId <= 0) {
            return false;
        }
        try {
            $sql = 'SELECT 1 FROM timetables WHERE teacher_id = ? AND class_id = ?';
            $params = [$teacherId, $classId];
            if ($subject !== null && trim($subject) !== '') {
                $sql .= ' AND LOWER(TRIM(subject_name)) = LOWER(TRIM(?))';
                $params[] = $subject;
            }
            $stmt = $pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            if ($stmt->fetchColumn()) {
                return true;
            }

            $sql = 'SELECT 1 FROM exams WHERE teacher_id = ? AND (class_id = ? OR class_id IS NULL)';
            $params = [$teacherId, $classId];
            if ($subject !== null && trim($subject) !== '') {
                $sql .= ' AND LOWER(TRIM(subject)) = LOWER(TRIM(?))';
                $params[] = $subject;
            }
            $stmt = $pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('reportAccessScope')) {
    /**
     * Hak akses rapor untuk staf/guru pada satu siswa.
     *
     * @return array{can_view:bool,can_edit_notes:bool,can_edit_subject_desc:bool,can_finalize:bool,is_homeroom:bool}
     */
    function reportAccessScope(PDO $pdo, int $userId, string $role, int $classId, int $studentId): array {
        if ($role === 'administrator') {
            return ['can_view' => true, 'can_edit_notes' => true, 'can_edit_subject_desc' => true, 'can_finalize' => true, 'is_homeroom' => false];
        }
        if ($role === 'staf') {
            // Tata usaha boleh membantu input data, tetapi keputusan & finalisasi rapor
            // tetap di wali kelas/administrator.
            return ['can_view' => true, 'can_edit_notes' => true, 'can_edit_subject_desc' => true, 'can_finalize' => false, 'is_homeroom' => false];
        }
        if ($role !== 'guru') {
            return ['can_view' => false, 'can_edit_notes' => false, 'can_edit_subject_desc' => false, 'can_finalize' => false, 'is_homeroom' => false];
        }
        $isHomeroom = reportIsHomeroom($pdo, $userId, $classId);
        $teaches = reportTeachesInClass($pdo, $userId, $classId);
        return [
            'can_view' => $isHomeroom || $teaches,
            'can_edit_notes' => $isHomeroom,
            'can_edit_subject_desc' => $isHomeroom || $teaches,
            'can_finalize' => $isHomeroom,
            'is_homeroom' => $isHomeroom,
        ];
    }
}

if (!function_exists('reportCanPrintClass')) {
    function reportCanPrintClass(PDO $pdo, int $userId, string $role, int $classId): bool {
        if (in_array($role, ['administrator', 'staf'], true)) {
            return true;
        }
        return $role === 'guru' && reportIsHomeroom($pdo, $userId, $classId);
    }
}

if (!function_exists('reportMinistryName')) {
    /** Nama kementerian pada kop rapor; dapat dioverride lewat school_settings. */
    function reportMinistryName(array $schoolInfo): string {
        $override = trim((string)($schoolInfo['report_ministry_name'] ?? ''));
        if ($override !== '') {
            return $override;
        }
        $identity = strtolower(trim((string)($schoolInfo['school_name'] ?? '') . ' ' . (string)($schoolInfo['school_address'] ?? '')));
        if (preg_match('/madrasah|\bmi\b|\bmts\b|\bma\b|kemenag/', $identity)) {
            return 'KEMENTERIAN AGAMA REPUBLIK INDONESIA';
        }
        return 'KEMENTERIAN PENDIDIKAN DASAR DAN MENENGAH REPUBLIK INDONESIA';
    }
}

if (!function_exists('reportSchoolDinasLine')) {
    /** Baris dinas pendidikan/pemerintah daerah (opsional, dari pengaturan). */
    function reportSchoolDinasLine(array $schoolInfo): string {
        return trim((string)($schoolInfo['report_dinas_name'] ?? ''));
    }
}
