<?php
/**
 * E-Voting Sekolah (Pemilihan Ketua OSIS / MPK / Komite)
 * Manajemen-PHP
 *
 * Prinsip:
 * - Satu akun satu suara: partisipasi dicatat di evoting_voters.
 * - Ballot anonim: pilihan disimpan terpisah di evoting_ballots (tanpa voter_id).
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/evoting_helper.php';
requireLogin();
initEvotingTables($pdo);

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('evoting');
$message = '';
$message_type = 'success';
$can_manage_evoting = in_array($user_role, ['administrator', 'staf'], true);

// Satu token CSRF dipakai bersama seluruh form di halaman ini. Token bersifat
// sekali pakai dan halaman selalu dirender ulang setelah POST, sehingga form
// lain otomatis menerima token baru. Ini juga menghindari penumpukan token
// ketika satu halaman menampilkan banyak kandidat/pemilihan.
$csrf = csrfField();

// Kelas pemilih (untuk pemilihan yang dibatasi per kelas).
$user_class_id = 0;
try {
    $stmtUserClass = $pdo->prepare("SELECT class_id FROM users WHERE id = ? LIMIT 1");
    $stmtUserClass->execute([$user_id]);
    $user_class_id = (int)$stmtUserClass->fetchColumn();
} catch (Throwable $e) {
}

// Daftar kelas untuk pembatasan pemilih.
$classOptions = [];
try {
    $classOptions = $pdo->query("SELECT id, name FROM classes ORDER BY grade_level, name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}
$classNames = array_column($classOptions, 'name', 'id');

// =========================================================================
// BUAT PEMILIHAN BARU (Admin/Staf)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_election']) && $can_manage_evoting) {
    if (!validateCsrfToken()) {
        $message = __t('evoting.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $target_role = normalizeEvotingTargetRole($_POST['target_role'] ?? null);
        $target_class_id = (int)($_POST['target_class_id'] ?? 0);
        if ($target_role !== 'siswa' || $target_class_id <= 0) {
            $target_class_id = null;
        }
        $schedule = parseEvotingSchedule($_POST['start_at'] ?? '', $_POST['end_at'] ?? '');

        if ($title === '') {
            $message = __t('evoting.index.err_title_required', 'Judul pemilihan wajib diisi.');
            $message_type = 'error';
        } elseif (!$schedule['ok']) {
            $message = $schedule['error'];
            $message_type = 'error';
        } else {
            $pdo->prepare("INSERT INTO evoting_elections (title, description, target_role, target_class_id, start_at, end_at, status, created_by) VALUES (?, ?, ?, ?, ?, ?, 'active', ?)")
                ->execute([
                    $title,
                    $desc,
                    $target_role,
                    $target_class_id,
                    date('Y-m-d H:i:s', $schedule['start_ts']),
                    date('Y-m-d H:i:s', $schedule['end_ts']),
                    $user_id,
                ]);
            $newElectionId = (int)$pdo->lastInsertId();
            logActivity($pdo, 'EVOTING_CREATE', "Membuat pemilihan E-Voting ID $newElectionId: $title");

            $notified = notifyEvotingAudience(
                $pdo,
                ['target_role' => $target_role, 'target_class_id' => $target_class_id],
                __tf('evoting.index.notif_open_title', ['title' => $title], 'Pemilihan dibuka: :title'),
                __tf('evoting.index.notif_open_body', ['date' => date('d/m/Y H:i', $schedule['end_ts'])], 'Silakan berikan suara Anda sebelum :date.')
            );
            $message = __t('evoting.index.success_created', 'Agenda pemilihan E-Voting berhasil dibuat dan diaktifkan!') . ($notified > 0 ? ' ' . __tf('evoting.index.notif_sent', ['count' => $notified], 'Notifikasi terkirim ke :count pengguna.') : '');
        }
    }
}

// =========================================================================
// TAMBAH KANDIDAT (Admin/Staf)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_candidate']) && $can_manage_evoting) {
    if (!validateCsrfToken()) {
        $message = __t('evoting.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $elId = (int)($_POST['election_id'] ?? 0);
        $num = max(1, (int)($_POST['candidate_number'] ?? 1));
        $name = trim($_POST['name'] ?? '');
        $vice = trim($_POST['vice_name'] ?? '');
        $classInfo = trim($_POST['class_info'] ?? '');
        $vision = trim($_POST['vision'] ?? '');
        $mission = trim($_POST['mission'] ?? '');

        $stmtEl = $pdo->prepare("SELECT id, status FROM evoting_elections WHERE id = ? LIMIT 1");
        $stmtEl->execute([$elId]);
        $elRow = $stmtEl->fetch(PDO::FETCH_ASSOC);

        if (!$elRow || $elRow['status'] === 'closed') {
            $message = __t('evoting.index.err_election_closed', 'Pemilihan tidak ditemukan atau sudah ditutup.');
            $message_type = 'error';
        } elseif ($name === '') {
            $message = __t('evoting.index.err_candidate_name', 'Nama kandidat wajib diisi.');
            $message_type = 'error';
        } else {
            $stmtNum = $pdo->prepare("SELECT COUNT(*) FROM evoting_candidates WHERE election_id = ? AND candidate_number = ?");
            $stmtNum->execute([$elId, $num]);
            if ((int)$stmtNum->fetchColumn() > 0) {
                $message = __tf('evoting.index.err_number_used', ['number' => $num], 'Nomor urut :number sudah digunakan kandidat lain pada pemilihan ini.');
                $message_type = 'error';
            } else {
                $pdo->prepare("INSERT INTO evoting_candidates (election_id, candidate_number, name, vice_name, class_info, vision, mission) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$elId, $num, $name, $vice, $classInfo, $vision, $mission]);
                logActivity($pdo, 'EVOTING_CANDIDATE_ADD', "Menambah kandidat nomor $num pada election_id=$elId");
                $message = __t('evoting.index.success_candidate_added', 'Kandidat berhasil ditambahkan.');
            }
        }
    }
}

// =========================================================================
// EDIT / HAPUS KANDIDAT (Admin/Staf)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['edit_candidate']) || isset($_POST['delete_candidate'])) && $can_manage_evoting) {
    if (!validateCsrfToken()) {
        $message = __t('evoting.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $candId = (int)($_POST['candidate_id'] ?? 0);
        $stmtCand = $pdo->prepare("SELECT * FROM evoting_candidates WHERE id = ? LIMIT 1");
        $stmtCand->execute([$candId]);
        $cand = $stmtCand->fetch(PDO::FETCH_ASSOC);

        if (!$cand) {
            $message = __t('evoting.index.err_candidate_not_found', 'Kandidat tidak ditemukan.');
            $message_type = 'error';
        } else {
            $stmtCandBallots = $pdo->prepare("SELECT COUNT(*) FROM evoting_ballots WHERE candidate_id = ?");
            $stmtCandBallots->execute([$candId]);
            $candBallots = (int)$stmtCandBallots->fetchColumn();

            if (isset($_POST['delete_candidate'])) {
                if ($candBallots > 0) {
                    $message = __t('evoting.index.err_candidate_has_votes', 'Kandidat sudah menerima suara sehingga tidak dapat dihapus.');
                    $message_type = 'error';
                } else {
                    $pdo->prepare("DELETE FROM evoting_candidates WHERE id = ?")->execute([$candId]);
                    logActivity($pdo, 'EVOTING_CANDIDATE_DELETE', "Menghapus kandidat ID $candId dari election_id=" . (int)$cand['election_id']);
                    $message = __t('evoting.index.success_candidate_deleted', 'Kandidat berhasil dihapus.');
                }
            } else {
                $num = max(1, (int)($_POST['candidate_number'] ?? 1));
                $name = trim($_POST['name'] ?? '');
                $vice = trim($_POST['vice_name'] ?? '');
                $classInfo = trim($_POST['class_info'] ?? '');
                $vision = trim($_POST['vision'] ?? '');
                $mission = trim($_POST['mission'] ?? '');

                $stmtNum = $pdo->prepare("SELECT COUNT(*) FROM evoting_candidates WHERE election_id = ? AND candidate_number = ? AND id <> ?");
                $stmtNum->execute([(int)$cand['election_id'], $num, $candId]);
                $stmtElBallots = $pdo->prepare("SELECT COUNT(*) FROM evoting_ballots WHERE election_id = ?");
                $stmtElBallots->execute([(int)$cand['election_id']]);
                $electionBallots = (int)$stmtElBallots->fetchColumn();

                if ($name === '') {
                    $message = __t('evoting.index.err_candidate_name', 'Nama kandidat wajib diisi.');
                    $message_type = 'error';
                } elseif ((int)$stmtNum->fetchColumn() > 0) {
                    $message = __tf('evoting.index.err_number_used', ['number' => $num], 'Nomor urut :number sudah digunakan kandidat lain pada pemilihan ini.');
                    $message_type = 'error';
                } elseif ($num !== (int)$cand['candidate_number'] && $electionBallots > 0) {
                    $message = __t('evoting.index.err_number_locked', 'Nomor urut tidak dapat diubah karena pemilihan ini sudah memiliki suara.');
                    $message_type = 'error';
                } else {
                    $pdo->prepare("UPDATE evoting_candidates SET candidate_number = ?, name = ?, vice_name = ?, class_info = ?, vision = ?, mission = ? WHERE id = ?")
                        ->execute([$num, $name, $vice, $classInfo, $vision, $mission, $candId]);
                    logActivity($pdo, 'EVOTING_CANDIDATE_EDIT', "Memperbarui kandidat ID $candId pada election_id=" . (int)$cand['election_id']);
                    $message = __t('evoting.index.success_candidate_updated', 'Data kandidat berhasil diperbarui.');
                }
            }
        }
    }
}

// =========================================================================
// BERIKAN SUARA (1 akun = 1 suara, ballot anonim)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cast_vote'])) {
    // Rate limit: maksimal 10 percobaan per menit per sesi.
    $now = time();
    $rate = $_SESSION['evoting_rate_limit'] ?? ['start' => $now, 'count' => 0];
    if (!is_array($rate) || $now - (int)($rate['start'] ?? 0) > 60) {
        $rate = ['start' => $now, 'count' => 0];
    }
    $rate['count'] = (int)($rate['count'] ?? 0) + 1;
    $_SESSION['evoting_rate_limit'] = $rate;

    if ($rate['count'] > 10) {
        $message = __t('evoting.index.err_rate_limit', 'Terlalu banyak percobaan memilih. Tunggu satu menit lalu coba lagi.');
        $message_type = 'error';
    } elseif (!validateCsrfToken()) {
        $message = __t('evoting.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $elId = (int)($_POST['election_id'] ?? 0);
        $candId = (int)($_POST['candidate_id'] ?? 0);

        $stmtEl = $pdo->prepare("SELECT * FROM evoting_elections WHERE id = ? LIMIT 1");
        $stmtEl->execute([$elId]);
        $elRow = $stmtEl->fetch(PDO::FETCH_ASSOC);

        // Kandidat wajib benar-benar milik pemilihan yang dipilih.
        $stmtCand = $pdo->prepare("SELECT id FROM evoting_candidates WHERE id = ? AND election_id = ? LIMIT 1");
        $stmtCand->execute([$candId, $elId]);
        $candidateValid = $stmtCand->fetchColumn();

        if (!$elRow) {
            $message = __t('evoting.index.err_election_not_found', 'Pemilihan tidak ditemukan.');
            $message_type = 'error';
        } elseif (!isEvotingOpen($elRow)) {
            $message = __t('evoting.index.err_election_not_open', 'Pemilihan belum dimulai, sudah berakhir, atau ditutup.');
            $message_type = 'error';
        } elseif (!$candidateValid) {
            $message = __t('evoting.index.err_candidate_invalid', 'Kandidat tidak valid untuk pemilihan ini.');
            $message_type = 'error';
        } elseif (!canRoleVoteInEvoting($elRow, $user_role, $user_class_id)) {
            $message = __t('evoting.index.err_not_eligible', 'Anda tidak memiliki hak suara pada pemilihan ini.');
            $message_type = 'error';
        } else {
            $receipt = strtoupper(bin2hex(random_bytes(8)));
            try {
                // Partisipasi dan pilihan disimpan terpisah agar ballot tetap anonim.
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO evoting_voters (election_id, voter_id) VALUES (?, ?)")->execute([$elId, $user_id]);
                $pdo->prepare("INSERT INTO evoting_ballots (election_id, candidate_id, receipt) VALUES (?, ?, ?)")->execute([$elId, $candId, $receipt]);
                $pdo->commit();

                logActivity($pdo, 'EVOTING_CAST', "Memberikan suara pada election_id=$elId");
                $message = __tf('evoting.index.success_vote', ['receipt' => $receipt], 'Suara Anda berhasil direkam. Bukti suara: :receipt. Simpan bukti ini.');
            } catch (PDOException $e_vote) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ((string)$e_vote->getCode() === '23000') {
                    $message = __t('evoting.index.err_already_voted', 'Anda sudah memberikan suara pada pemilihan ini.');
                } else {
                    error_log('E-Voting vote failed: ' . $e_vote->getMessage());
                    $message = __t('evoting.index.err_vote_failed', 'Suara Anda gagal disimpan karena kesalahan sistem. Silakan coba lagi.');
                }
                $message_type = 'error';
            }
        }
    }
}

// =========================================================================
// TUTUP / BUKA KEMBALI PEMILIHAN (Admin/Staf)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_election_status']) && $can_manage_evoting) {
    if (!validateCsrfToken()) {
        $message = __t('evoting.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $elId = (int)($_POST['election_id'] ?? 0);
        $stmtEl = $pdo->prepare("SELECT * FROM evoting_elections WHERE id = ? LIMIT 1");
        $stmtEl->execute([$elId]);
        $elRow = $stmtEl->fetch(PDO::FETCH_ASSOC);
        if ($elRow) {
            $newStatus = $elRow['status'] === 'closed' ? 'active' : 'closed';
            $pdo->prepare("UPDATE evoting_elections SET status = ? WHERE id = ?")->execute([$newStatus, $elId]);
            logActivity($pdo, 'EVOTING_STATUS', "Mengubah status election_id=$elId menjadi $newStatus");
            $message = $newStatus === 'closed' ? __t('evoting.index.closed_ok', 'Pemilihan berhasil ditutup.') : __t('evoting.index.reopened_ok', 'Pemilihan dibuka kembali.');
            if ($newStatus === 'closed') {
                notifyEvotingAudience($pdo, $elRow, __tf('evoting.index.notif_close_title', ['title' => $elRow['title']], 'Pemilihan ditutup: :title'), __t('evoting.index.notif_close_body', 'Hasil pemilihan sudah dapat dilihat.'));
            }
        }
    }
}

// =========================================================================
// RESET SUARA (Administrator, hanya untuk pemilihan yang sudah ditutup)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_election_votes']) && $user_role === 'administrator') {
    if (!validateCsrfToken()) {
        $message = __t('evoting.index.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        $elId = (int)($_POST['election_id'] ?? 0);
        $stmtEl = $pdo->prepare("SELECT id, status FROM evoting_elections WHERE id = ? LIMIT 1");
        $stmtEl->execute([$elId]);
        $elRow = $stmtEl->fetch(PDO::FETCH_ASSOC);
        if (!$elRow || $elRow['status'] !== 'closed') {
            $message = __t('evoting.index.err_reset_closed_only', 'Hanya pemilihan berstatus ditutup yang dapat direset.');
            $message_type = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $stmtDelBallots = $pdo->prepare("DELETE FROM evoting_ballots WHERE election_id = ?");
                $stmtDelBallots->execute([$elId]);
                $deletedBallots = $stmtDelBallots->rowCount();
                $stmtDelVoters = $pdo->prepare("DELETE FROM evoting_voters WHERE election_id = ?");
                $stmtDelVoters->execute([$elId]);
                $pdo->commit();
                logActivity($pdo, 'EVOTING_RESET', "Menghapus $deletedBallots suara pada election_id=$elId");
                $message = __tf('evoting.index.reset_ok', ['count' => $deletedBallots], 'Seluruh suara pemilihan ini dihapus (:count suara). Pemilihan tetap berstatus ditutup.');
            } catch (PDOException $e_reset) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('E-Voting reset failed: ' . $e_reset->getMessage());
                $message = __t('evoting.index.err_reset_failed', 'Gagal mereset suara pemilihan. Silakan coba lagi.');
                $message_type = 'error';
            }
        }
    }
}

// =========================================================================
// EXPORT HASIL (CSV, Admin/Staf)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['export_csv']) && $can_manage_evoting) {
    $elId = (int)$_GET['export_csv'];
    $stmtEl = $pdo->prepare("SELECT * FROM evoting_elections WHERE id = ? LIMIT 1");
    $stmtEl->execute([$elId]);
    $elRow = $stmtEl->fetch(PDO::FETCH_ASSOC);

    if ($elRow) {
        $stmtC = $pdo->prepare("
            SELECT c.*, (SELECT COUNT(*) FROM evoting_ballots b WHERE b.candidate_id = c.id AND b.election_id = c.election_id) AS total_votes
            FROM evoting_candidates c
            WHERE c.election_id = ?
            ORDER BY c.candidate_number ASC
        ");
        $stmtC->execute([$elId]);
        $tally = tallyEvotingCandidates($stmtC->fetchAll(PDO::FETCH_ASSOC));

        $stmtVoted = $pdo->prepare("SELECT COUNT(*) FROM evoting_voters WHERE election_id = ?");
        $stmtVoted->execute([$elId]);
        $votedCount = (int)$stmtVoted->fetchColumn();
        [$eligibleWhere, $eligibleParams] = evotingEligibleWhere($elRow);
        $stmtEligible = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$eligibleWhere}");
        $stmtEligible->execute($eligibleParams);
        $eligibleCount = (int)$stmtEligible->fetchColumn();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hasil-pemilihan-' . $elId . '-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, [__t('evoting.index.csv_result', 'HASIL PEMILIHAN'), sanitizeCsvCell($elRow['title'])]);
        fputcsv($out, [__t('evoting.index.csv_status', 'Status'), sanitizeCsvCell($elRow['status'])]);
        fputcsv($out, [__t('evoting.index.csv_period', 'Periode'), sanitizeCsvCell($elRow['start_at'] . ' ' . __t('evoting.index.csv_period_sep', 's/d') . ' ' . $elRow['end_at'])]);
        fputcsv($out, [__t('evoting.index.csv_target', 'Target Pemilih'), sanitizeCsvCell(evotingTargetLabel($elRow['target_role']))]);
        if ((int)($elRow['target_class_id'] ?? 0) > 0) {
            fputcsv($out, [__t('evoting.index.csv_class', 'Kelas'), sanitizeCsvCell($classNames[(int)$elRow['target_class_id']] ?? ('#' . (int)$elRow['target_class_id']))]);
        }
        fputcsv($out, [__t('evoting.index.csv_total', 'Total Suara Masuk'), $tally['total']]);
        fputcsv($out, [__t('evoting.index.csv_turnout', 'Partisipasi'), __tf('evoting.index.csv_turnout_value', ['voted' => $votedCount, 'eligible' => $eligibleCount], ':voted dari :eligible pemilih terdaftar')]);
        fputcsv($out, [__t('evoting.index.csv_downloaded', 'Diunduh'), date('d/m/Y H:i:s')]);
        fputcsv($out, []);
        fputcsv($out, [__t('evoting.index.csv_no', 'No Urut'), __t('evoting.index.csv_candidate', 'Nama Calon'), __t('evoting.index.csv_vice', 'Nama Wakil'), __t('evoting.index.csv_votes', 'Suara'), __t('evoting.index.csv_pct', 'Persentase (%)')]);
        foreach ($tally['rows'] as $row) {
            fputcsv($out, array_map('sanitizeCsvCell', [
                $row['candidate_number'],
                $row['name'],
                $row['vice_name'] ?? '',
                $row['votes'],
                $row['pct'],
            ]));
        }
        fclose($out);
        exit;
    }
}

// =========================================================================
// DATA UNTUK TAMPILAN
// =========================================================================
$stmtHasVoted = $pdo->prepare("SELECT 1 FROM evoting_voters WHERE election_id = ? AND voter_id = ? LIMIT 1");
$stmtVotedCount = $pdo->prepare("SELECT COUNT(*) FROM evoting_voters WHERE election_id = ?");
$stmtCandidates = $pdo->prepare("
    SELECT c.*, (SELECT COUNT(*) FROM evoting_ballots b WHERE b.candidate_id = c.id AND b.election_id = c.election_id) AS total_votes
    FROM evoting_candidates c
    WHERE c.election_id = ?
    ORDER BY c.candidate_number ASC
");

$elections = $pdo->query("SELECT * FROM evoting_elections ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

// Tampilan arsip: hanya pemilihan yang sudah ditutup.
$archivedView = ($_GET['arsip'] ?? '') === '1';
$elections = array_values(array_filter($elections, static function (array $election) use ($archivedView): bool {
    return $archivedView ? $election['status'] === 'closed' : $election['status'] !== 'closed';
}));

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6">
        <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
            <i class="fa-solid fa-check-to-slot text-indigo-400"></i>
            <?= htmlspecialchars(__t('evoting.index.title', 'E-Voting Sekolah (Pemilihan OSIS / MPK / Komite)')) ?>
        </h1>
        <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars(__t('evoting.index.subtitle', 'Pemungutan suara elektronik dengan prinsip 1 akun 1 suara dan ballot anonim. Rekap real-time untuk panitia, hasil terbuka setelah pemilih memberikan suara atau pemilihan ditutup.')) ?></p>
        <div class="mt-3">
            <?php if ($archivedView): ?>
                <a href="?" class="text-[11px] font-semibold text-indigo-300 hover:text-indigo-200"><i class="fa-solid fa-arrow-left mr-1"></i><?= htmlspecialchars(__t('evoting.index.back_active', 'Kembali ke pemilihan aktif')) ?></a>
            <?php else: ?>
                <a href="?arsip=1" class="text-[11px] font-semibold text-slate-300 hover:text-white"><i class="fa-solid fa-box-archive mr-1"></i><?= htmlspecialchars(__t('evoting.index.view_archive', 'Lihat arsip pemilihan')) ?></a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($can_manage_evoting && !$archivedView): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('evoting.index.create_title', 'Buat Pemilihan Baru')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= $csrf ?>
                <input type="text" name="title" required placeholder="<?= htmlspecialchars(__t('evoting.index.title_placeholder', 'Judul (mis. Pemilihan Ketua OSIS 2026/2027)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <input type="text" name="description" placeholder="<?= htmlspecialchars(__t('evoting.index.desc_placeholder', 'Deskripsi singkat'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <select name="target_role" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <?php foreach (evotingTargetRoles() as $roleOption): ?>
                        <option value="<?= htmlspecialchars($roleOption) ?>"><?= htmlspecialchars(__tf('evoting.index.voter_option', ['target' => evotingTargetLabel($roleOption)], 'Pemilih: :target')) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="target_class_id" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value="0"><?= htmlspecialchars(__t('evoting.index.all_classes', 'Semua Kelas (khusus target Siswa)')) ?></option>
                    <?php foreach ($classOptions as $classOption): ?>
                        <option value="<?= (int)$classOption['id'] ?>"><?= htmlspecialchars(__tf('evoting.index.limit_class', ['class' => $classOption['name']], 'Batasi kelas: :class')) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="grid grid-cols-2 gap-3">
                    <input type="datetime-local" name="start_at" required value="<?= date('Y-m-d\TH:i') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="datetime-local" name="end_at" required value="<?= date('Y-m-d\TH:i', strtotime('+3 days')) ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <button type="submit" name="create_election" value="1" class="rounded-xl bg-indigo-600 hover:bg-indigo-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('evoting.index.activate', 'Aktifkan Pemilihan')) ?></button>
            </form>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h3 class="text-sm font-bold text-white mb-3"><?= htmlspecialchars(__t('evoting.index.add_candidate_title', 'Tambah Paslon / Kandidat')) ?></h3>
            <form method="POST" class="space-y-3">
                <?= $csrf ?>
                <select name="election_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('evoting.index.select_election', '-- Pilih Pemilihan --')) ?></option>
                    <?php foreach ($elections as $el): ?>
                        <?php if ($el['status'] === 'closed') continue; ?>
                        <option value="<?= (int)$el['id'] ?>"><?= htmlspecialchars($el['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="grid grid-cols-3 gap-3">
                    <input type="number" name="candidate_number" min="1" value="1" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.no_placeholder', 'No. Urut'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="text" name="name" required placeholder="<?= htmlspecialchars(__t('evoting.index.candidate_name_placeholder', 'Nama Calon Ketua'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                    <input type="text" name="vice_name" placeholder="<?= htmlspecialchars(__t('evoting.index.vice_placeholder', 'Nama Wakil'), ENT_QUOTES, 'UTF-8') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                </div>
                <input type="text" name="class_info" placeholder="<?= htmlspecialchars(__t('evoting.index.class_placeholder', 'Kelas (mis. XI MIPA 2)'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <input type="text" name="vision" placeholder="<?= htmlspecialchars(__t('evoting.index.vision_placeholder', 'Visi Singkat'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <input type="text" name="mission" placeholder="<?= htmlspecialchars(__t('evoting.index.mission_placeholder', 'Misi Singkat'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white">
                <button type="submit" name="add_candidate" value="1" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('evoting.index.add_candidate_btn', 'Tambah Kandidat')) ?></button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php foreach ($elections as $el):
        $elId = (int)$el['id'];
        $targetClassId = (int)($el['target_class_id'] ?? 0);
        $startTs = strtotime($el['start_at']);
        $endTs = strtotime($el['end_at']);

        $stmtHasVoted->execute([$elId, $user_id]);
        $hasVoted = (bool)$stmtHasVoted->fetchColumn();

        $stmtCandidates->execute([$elId]);
        $tally = tallyEvotingCandidates($stmtCandidates->fetchAll(PDO::FETCH_ASSOC));
        $sumVotes = $tally['total'];
        $maxVotes = 0;
        foreach ($tally['rows'] as $row) {
            $maxVotes = max($maxVotes, (int)$row['votes']);
        }

        $isOpen = isEvotingOpen($el);
        $canVote = canRoleVoteInEvoting($el, $user_role, $user_class_id);
        $showResults = shouldRevealEvotingResults($el, $hasVoted, $can_manage_evoting);
        $canToggleStatus = $can_manage_evoting && ($el['status'] !== 'closed' || $endTs > time());
        $canResetVotes = $user_role === 'administrator' && $el['status'] === 'closed' && $sumVotes > 0;

        if ($el['status'] === 'closed') {
            $statusLabel = __t('evoting.index.status_closed', 'Ditutup');
            $statusClass = 'bg-slate-500/20 text-slate-300 border-slate-500/30';
        } elseif ($startTs > time()) {
            $statusLabel = __t('evoting.index.status_upcoming', 'Akan Datang');
            $statusClass = 'bg-amber-500/20 text-amber-300 border-amber-500/30';
        } elseif ($endTs < time()) {
            $statusLabel = __t('evoting.index.status_ended', 'Berakhir');
            $statusClass = 'bg-slate-500/20 text-slate-300 border-slate-500/30';
        } else {
            $statusLabel = __t('evoting.index.status_ongoing', 'Berlangsung');
            $statusClass = 'bg-emerald-500/20 text-emerald-300 border-emerald-500/30';
        }

        $turnout = null;
        if ($can_manage_evoting) {
            [$eligibleWhere, $eligibleParams] = evotingEligibleWhere($el);
            $stmtEligible = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$eligibleWhere}");
            $stmtEligible->execute($eligibleParams);
            $eligibleCount = (int)$stmtEligible->fetchColumn();
            $stmtVotedCount->execute([$elId]);
            $votedCount = (int)$stmtVotedCount->fetchColumn();
            $turnout = [
                'voted' => $votedCount,
                'eligible' => $eligibleCount,
                'pct' => $eligibleCount > 0 ? round($votedCount / $eligibleCount * 100, 1) : 0,
            ];
        }
    ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-white/10 pb-3">
            <div>
                <h3 class="text-base font-bold text-white"><?= htmlspecialchars($el['title']) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars($el['description'] ?? '') ?></p>
                <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border <?= $statusClass ?>"><?= $statusLabel ?></span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-white/5 text-slate-300 border border-white/10">
                        <?= htmlspecialchars(__tf('evoting.index.voter_badge', ['target' => evotingTargetLabel($el['target_role'])], 'Pemilih: :target')) ?>
                    </span>
                    <?php if ($targetClassId > 0): ?>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-white/5 text-slate-300 border border-white/10">
                            <?= htmlspecialchars(__tf('evoting.index.class_badge', ['class' => $classNames[$targetClassId] ?? ('#' . $targetClassId)], 'Kelas: :class')) ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($turnout !== null): ?>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-sky-500/10 text-sky-300 border border-sky-500/30">
                            <?= htmlspecialchars(__tf('evoting.index.turnout_badge', ['voted' => $turnout['voted'], 'eligible' => $turnout['eligible'], 'pct' => $turnout['pct']], 'Partisipasi: :voted/:eligible (:pct%)')) ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <?php if ($showResults): ?>
                <span class="px-3 py-1 rounded-full text-[11px] font-bold bg-indigo-500/20 text-indigo-300 border border-indigo-500/30">
                    <?= htmlspecialchars(__tf('evoting.index.total_votes_badge', ['count' => $sumVotes], 'Total Suara Masuk: :count')) ?>
                </span>
                <?php else: ?>
                <span class="px-3 py-1 rounded-full text-[11px] font-bold bg-slate-500/20 text-slate-300 border border-slate-500/30">
                    <?= htmlspecialchars(__t('evoting.index.results_hidden', 'Hasil disembunyikan sampai pemilihan ditutup')) ?>
                </span>
                <?php endif; ?>
                <?php if ($can_manage_evoting): ?>
                <a href="?export_csv=<?= $elId ?>" class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-2.5 py-1.5 text-[11px] font-semibold text-emerald-300 transition" title="<?= htmlspecialchars(__t('evoting.index.export_title', 'Unduh hasil pemilihan (CSV)'), ENT_QUOTES, 'UTF-8') ?>">
                    <i class="fa-solid fa-file-csv"></i> CSV
                </a>
                <?php endif; ?>
                <?php if ($canToggleStatus): ?>
                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode($el['status'] === 'closed' ? __t('evoting.index.confirm_reopen', 'Buka kembali pemilihan ini?') : __t('evoting.index.confirm_close', 'Tutup pemilihan ini? Pemilih tidak dapat memberikan suara setelahnya.')), ENT_QUOTES, 'UTF-8') ?>);">
                    <?= $csrf ?>
                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                    <button type="submit" name="toggle_election_status" value="1" class="rounded-lg border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-2.5 py-1.5 text-[11px] font-semibold text-amber-300 transition cursor-pointer">
                        <i class="fa-solid <?= $el['status'] === 'closed' ? 'fa-lock-open' : 'fa-lock' ?>"></i> <?= $el['status'] === 'closed' ? htmlspecialchars(__t('evoting.index.reopen', 'Buka Kembali')) : htmlspecialchars(__t('evoting.index.close', 'Tutup')) ?>
                    </button>
                </form>
                <?php endif; ?>
                <?php if ($canResetVotes): ?>
                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('evoting.index.confirm_reset', 'Hapus SELURUH suara pada pemilihan ini? Tindakan ini tercatat di audit log dan tidak dapat dibatalkan.')), ENT_QUOTES, 'UTF-8') ?>);">
                    <?= $csrf ?>
                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                    <button type="submit" name="reset_election_votes" value="1" class="rounded-lg border border-rose-500/30 bg-rose-500/10 hover:bg-rose-500/20 px-2.5 py-1.5 text-[11px] font-semibold text-rose-300 transition cursor-pointer">
                        <i class="fa-solid fa-rotate-left"></i> <?= htmlspecialchars(__t('evoting.index.reset_votes', 'Reset Suara')) ?>
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($hasVoted): ?>
        <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-[11px] font-semibold text-emerald-300">
            <i class="fa-solid fa-circle-check mr-1"></i> <?= htmlspecialchars(__t('evoting.index.already_voted', 'Anda sudah memberikan suara pada pemilihan ini.')) ?>
        </div>
        <?php endif; ?>

        <?php if (!$tally['rows']): ?>
            <p class="text-xs text-slate-400 italic"><?= htmlspecialchars(__t('evoting.index.no_candidates', 'Belum ada kandidat pada pemilihan ini.')) ?></p>
        <?php endif; ?>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <?php foreach ($tally['rows'] as $c):
                $isTop = !$isOpen && $sumVotes > 0 && (int)$c['votes'] === $maxVotes;
            ?>
            <div class="rounded-2xl border border-white/10 bg-slate-950/60 p-4 flex flex-col justify-between space-y-3">
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="h-7 w-7 rounded-lg bg-indigo-600 text-white font-extrabold text-xs flex items-center justify-center"><?= (int)$c['candidate_number'] ?></span>
                        <div class="flex items-center gap-1.5">
                            <?php if ($isTop): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/30"><i class="fa-solid fa-trophy mr-1"></i><?= htmlspecialchars(__t('evoting.index.top_badge', 'Terbanyak')) ?></span>
                            <?php endif; ?>
                            <?php if ($showResults): ?>
                                <span class="text-xs font-mono font-bold text-indigo-300"><?= htmlspecialchars(__tf('evoting.index.votes_count', ['votes' => (int)$c['votes'], 'pct' => $c['pct']], ':votes suara (:pct%)')) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($c['name']) ?></h4>
                    <?php if (!empty($c['vice_name'])): ?><p class="text-xs text-slate-400">&amp; <?= htmlspecialchars($c['vice_name']) ?></p><?php endif; ?>
                    <?php if (!empty($c['class_info'])): ?><p class="text-[11px] text-slate-500"><?= htmlspecialchars($c['class_info']) ?></p><?php endif; ?>
                    <p class="text-[11px] text-slate-400 mt-2 italic">"<?= htmlspecialchars($c['vision'] ?: __t('evoting.index.default_vision', 'Siap memajukan organisasi siswa.')) ?>"</p>
                    <?php if (!empty($c['mission'])): ?><p class="text-[11px] text-slate-500 mt-1"><?= htmlspecialchars(__t('evoting.index.mission_label', 'Misi')) ?>: <?= htmlspecialchars($c['mission']) ?></p><?php endif; ?>
                </div>

                <div class="space-y-2">
                    <?php if ($showResults): ?>
                    <div class="w-full h-2 rounded-full bg-slate-800 overflow-hidden">
                        <div class="h-full bg-indigo-500" style="width: <?= $c['pct'] ?>%"></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($canVote && !$hasVoted): ?>
                        <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__tf('evoting.index.confirm_vote', ['number' => (int)$c['candidate_number']], 'Yakin memilih Paslon No. :number? Pilihan tidak dapat diubah.')), ENT_QUOTES, 'UTF-8') ?>);">
                            <?= $csrf ?>
                            <input type="hidden" name="election_id" value="<?= $elId ?>">
                            <input type="hidden" name="candidate_id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" name="cast_vote" value="1" class="w-full rounded-xl bg-indigo-600 hover:bg-indigo-500 py-2 text-xs font-bold text-white cursor-pointer">
                                <i class="fa-solid fa-check-to-slot mr-1"></i> <?= htmlspecialchars(__tf('evoting.index.vote_button', ['number' => (int)$c['candidate_number']], 'Pilih Paslon :number')) ?>
                            </button>
                        </form>
                    <?php endif; ?>

                    <?php if ($can_manage_evoting): ?>
                    <details class="rounded-xl border border-white/10 bg-slate-900/60 px-3 py-2">
                        <summary class="cursor-pointer text-[11px] font-semibold text-amber-300"><i class="fa-solid fa-pen-to-square mr-1"></i> <?= htmlspecialchars(__t('evoting.index.manage_candidate', 'Kelola kandidat')) ?></summary>
                        <form method="POST" class="mt-2 space-y-2">
                            <?= $csrf ?>
                            <input type="hidden" name="candidate_id" value="<?= (int)$c['id'] ?>">
                            <div class="grid grid-cols-3 gap-2">
                                <input type="number" name="candidate_number" min="1" value="<?= (int)$c['candidate_number'] ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.no_field', 'No'), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="text" name="name" required value="<?= htmlspecialchars($c['name']) ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.candidate_field', 'Nama calon'), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="text" name="vice_name" value="<?= htmlspecialchars($c['vice_name'] ?? '') ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.vice_field', 'Wakil'), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <input type="text" name="class_info" value="<?= htmlspecialchars($c['class_info'] ?? '') ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.class_field', 'Kelas'), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="text" name="vision" value="<?= htmlspecialchars($c['vision'] ?? '') ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.vision_field', 'Visi singkat'), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="text" name="mission" value="<?= htmlspecialchars($c['mission'] ?? '') ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-1.5 text-[11px] text-white" placeholder="<?= htmlspecialchars(__t('evoting.index.mission_field', 'Misi singkat'), ENT_QUOTES, 'UTF-8') ?>">
                            <div class="flex gap-2">
                                <button type="submit" name="edit_candidate" value="1" class="rounded-lg bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 text-[11px] font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('evoting.index.save', 'Simpan')) ?></button>
                                <button type="submit" name="delete_candidate" value="1" formnovalidate onclick="return confirm(<?= htmlspecialchars(json_encode(__t('evoting.index.confirm_delete_candidate', 'Hapus kandidat ini?')), ENT_QUOTES, 'UTF-8') ?>);" class="rounded-lg bg-rose-600 hover:bg-rose-500 px-3 py-1.5 text-[11px] font-bold text-white cursor-pointer"><?= htmlspecialchars(__t('evoting.index.delete', 'Hapus')) ?></button>
                            </div>
                        </form>
                    </details>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
