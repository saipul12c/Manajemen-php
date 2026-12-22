<?php
/**
 * Helper Modul E-Voting Sekolah (Pemilihan OSIS / MPK / Komite)
 *
 * Berisi:
 * - Logika murni (validasi jadwal, hak suara, rekap hasil) agar mudah diuji.
 * - Inisialisasi skema bilik suara anonim (evoting_voters + evoting_ballots)
 *   beserta migrasi data dari tabel suara lama (evoting_votes).
 */

function evotingTargetRoles(): array
{
    // 'siswa' pertama agar form default ke pemilih siswa (konteks pemilihan OSIS).
    return ['siswa', 'semua', 'guru', 'staf', 'orang_tua'];
}

function evotingTargetLabel(?string $role): string
{
    $labels = [
        'semua' => 'Semua Pengguna',
        'siswa' => 'Siswa',
        'guru' => 'Guru',
        'staf' => 'Staf',
        'orang_tua' => 'Orang Tua / Wali',
    ];
    $role = (string)$role;
    return $labels[$role] ?? $role;
}

function normalizeEvotingTargetRole(?string $role): string
{
    $role = strtolower(trim((string)$role));
    return in_array($role, evotingTargetRoles(), true) ? $role : 'siswa';
}

/**
 * Validasi jadwal pemilihan.
 *
 * @return array{ok: bool, error: string, start_ts: ?int, end_ts: ?int}
 */
function parseEvotingSchedule(?string $start, ?string $end): array
{
    $startTs = strtotime(trim((string)$start));
    $endTs = strtotime(trim((string)$end));

    if ($startTs === false || $endTs === false) {
        return [
            'ok' => false,
            'error' => 'Tanggal mulai dan selesai wajib diisi dengan format yang valid.',
            'start_ts' => null,
            'end_ts' => null,
        ];
    }
    if ($endTs <= $startTs) {
        return [
            'ok' => false,
            'error' => 'Waktu selesai harus lebih lambat dari waktu mulai.',
            'start_ts' => $startTs,
            'end_ts' => $endTs,
        ];
    }

    return ['ok' => true, 'error' => '', 'start_ts' => $startTs, 'end_ts' => $endTs];
}

/**
 * Pemilihan sedang terbuka: status aktif dan waktu sekarang di dalam jendela jadwal.
 */
function isEvotingOpen(array $election, ?int $now = null): bool
{
    $now = $now ?? time();
    $start = strtotime((string)($election['start_at'] ?? ''));
    $end = strtotime((string)($election['end_at'] ?? ''));
    if ($start === false || $end === false) {
        return false;
    }
    return ($election['status'] ?? 'draft') === 'active' && $start <= $now && $now <= $end;
}

/**
 * Role (dan kelas, bila dibatasi) berhak memberikan suara pada pemilihan ini.
 */
function canRoleVoteInEvoting(array $election, string $role, ?int $classId = null, ?int $now = null): bool
{
    if (!isEvotingOpen($election, $now)) {
        return false;
    }

    $targetRole = (string)($election['target_role'] ?? 'semua');
    if ($targetRole !== 'semua' && $targetRole !== $role) {
        return false;
    }

    $targetClassId = (int)($election['target_class_id'] ?? 0);
    if ($targetClassId > 0 && $role === 'siswa' && (int)$classId !== $targetClassId) {
        return false;
    }

    return true;
}

/**
 * Hasil hanya ditampilkan ke panitia, pemilih yang sudah memilih, atau setelah pemilihan tidak berjalan.
 */
function shouldRevealEvotingResults(array $election, bool $hasVoted, bool $isManager, ?int $now = null): bool
{
    return $isManager || $hasVoted || !isEvotingOpen($election, $now);
}

/**
 * Rekap suara kandidat: total, jumlah suara, dan persentase tiap kandidat.
 *
 * @return array{total: int, rows: array<int, array>}
 */
function tallyEvotingCandidates(array $candidates): array
{
    $total = 0;
    foreach ($candidates as $candidate) {
        $total += (int)($candidate['total_votes'] ?? 0);
    }

    $rows = [];
    foreach ($candidates as $candidate) {
        $votes = (int)($candidate['total_votes'] ?? 0);
        $candidate['votes'] = $votes;
        $candidate['pct'] = $total > 0 ? round($votes / $total * 100, 1) : 0.0;
        $rows[] = $candidate;
    }

    return ['total' => $total, 'rows' => $rows];
}

/**
 * Klausa WHERE untuk pengguna yang berhak memilih pada suatu pemilihan.
 *
 * @return array{0: string, 1: array<int, mixed>}
 */
function evotingEligibleWhere(array $election): array
{
    $where = ['1 = 1'];
    $params = [];

    $targetRole = (string)($election['target_role'] ?? 'semua');
    if ($targetRole !== 'semua') {
        $where[] = 'role = ?';
        $params[] = $targetRole;
    }

    $targetClassId = (int)($election['target_class_id'] ?? 0);
    if ($targetClassId > 0 && $targetRole === 'siswa') {
        $where[] = 'class_id = ?';
        $params[] = $targetClassId;
    }

    return [implode(' AND ', $where), $params];
}

/**
 * Kirim notifikasi in-app/push ke seluruh pengguna yang berhak memilih.
 * Mengembalikan jumlah penerima; kegagalan tidak boleh mengganggu aksi utama.
 */
function notifyEvotingAudience(PDO $pdo, array $election, string $title, string $body): int
{
    if (!function_exists('sendUserNotification')) {
        return 0;
    }
    try {
        [$where, $params] = evotingEligibleWhere($election);
        $stmt = $pdo->prepare("SELECT id FROM users WHERE {$where}");
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) {
            return 0;
        }
        return sendUserNotification($pdo, $ids, 'evoting', $title, $body, 'evoting/index.php');
    } catch (Throwable $e) {
        error_log('E-Voting notification failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Siapkan skema ballot anonim dan migrasikan suara lama.
 * Dijalankan sekali per instalasi, ditandai oleh file marker.
 */
function initEvotingTables(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $marker = __DIR__ . '/.evoting_ballots_migrated';
    if (file_exists($marker)) {
        $done = true;
        return;
    }

    $statements = [
        "CREATE TABLE IF NOT EXISTS `evoting_voters` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `election_id` INT NOT NULL,
            `voter_id` INT NOT NULL,
            `voted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_election_voter` (`election_id`, `voter_id`),
            KEY `idx_evoting_voters_user` (`voter_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `evoting_ballots` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `election_id` INT NOT NULL,
            `candidate_id` INT NOT NULL,
            `receipt` VARCHAR(64) NOT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uk_evoting_ballot_receipt` (`receipt`),
            KEY `idx_evoting_ballot_tally` (`election_id`, `candidate_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE `evoting_elections` MODIFY COLUMN `target_role` ENUM('semua','siswa','guru','staf','orang_tua') NOT NULL DEFAULT 'siswa'",
        "ALTER TABLE `evoting_elections` ADD COLUMN `target_class_id` INT DEFAULT NULL AFTER `target_role`",
        "ALTER TABLE `evoting_candidates` ADD UNIQUE KEY `uk_election_candidate_number` (`election_id`, `candidate_number`)",
    ];
    foreach ($statements as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // Tabel/kolom/index sudah ada atau data lama tidak memenuhi constraint.
        }
    }

    // Migrasi suara lama: partisipasi dipisah dari pilihan (idempoten).
    try {
        $pdo->exec("INSERT IGNORE INTO `evoting_voters` (`election_id`, `voter_id`, `voted_at`)
            SELECT `election_id`, `voter_id`, `voted_at` FROM `evoting_votes`");
        $pdo->exec("INSERT INTO `evoting_ballots` (`election_id`, `candidate_id`, `receipt`, `created_at`)
            SELECT v.`election_id`, v.`candidate_id`, CONCAT('LEGACY-', v.`id`, '-', MD5(v.`vote_hash`)), v.`voted_at`
            FROM `evoting_votes` v
            WHERE NOT EXISTS (
                SELECT 1 FROM `evoting_ballots` b
                WHERE b.`receipt` = CONCAT('LEGACY-', v.`id`, '-', MD5(v.`vote_hash`))
            )");
    } catch (PDOException $e) {
        error_log('E-Voting legacy vote migration failed: ' . $e->getMessage());
    }

    // Marker hanya ditulis bila tabel dan kolom baru benar-benar siap, agar bisa dicoba ulang.
    try {
        $pdo->query("SELECT 1 FROM `evoting_ballots` LIMIT 1");
        $pdo->query("SELECT 1 FROM `evoting_voters` LIMIT 1");
        $pdo->query("SELECT `target_class_id` FROM `evoting_elections` LIMIT 1");
        @file_put_contents($marker, date('Y-m-d H:i:s'));
        $done = true;
    } catch (PDOException $e) {
        // Biarkan tanpa marker; percobaan berikutnya akan mengulang.
    }
}
