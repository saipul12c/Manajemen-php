<?php
/**
 * Modul Manajemen Asrama / Boarding School
 *
 * Fitur: kamar (tambah/ubah/hapus/status perbaikan), penghuni dengan validasi
 * kapasitas & gender, perizinan keluar/pulang (+ notifikasi WA orang tua),
 * jadwal piket & skor kebersihan, serta statistik keterisian asrama.
 *
 * Hak akses: administrator/staf/guru mengelola; siswa & orang tua hanya melihat
 * dan mengajukan izin untuk diri sendiri / anaknya.
 *
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$is_manager = in_array($user_role, ['administrator', 'staf', 'guru'], true);
$page_title = __t('asrama.index.page_title', 'Manajemen Asrama');
$message = '';
$message_type = 'success';

$permissionStatuses = [
    'menunggu'  => ['label' => __t('asrama.index.status_pending', 'Menunggu'),  'badge' => 'border-amber-500/30 bg-amber-500/10 text-amber-300'],
    'disetujui' => ['label' => __t('asrama.index.status_approved', 'Disetujui'), 'badge' => 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'],
    'ditolak'   => ['label' => __t('asrama.index.status_rejected', 'Ditolak'),   'badge' => 'border-rose-500/30 bg-rose-500/10 text-rose-300'],
    'kembali'   => ['label' => __t('asrama.index.status_returned', 'Kembali'),   'badge' => 'border-blue-500/30 bg-blue-500/10 text-blue-300'],
];
$permissionTypes = [
    'pulang' => __t('asrama.index.type_home', 'Izin Pulang'),
    'keluar_sementara' => __t('asrama.index.type_leave', 'Keluar Sementara'),
    'sakit' => __t('asrama.index.type_sick', 'Izin Sakit'),
];

/**
 * Format datetime dari database dengan aman (null / tidak valid -> '-').
 */
function asramaDate(?string $value, string $format = 'd/m/Y H:i'): string {
    if ($value === null || $value === '' || str_starts_with($value, '0000-00-00')) {
        return '-';
    }
    $ts = strtotime($value);
    return $ts !== false ? date($format, $ts) : '-';
}

/**
 * Ambil nilai GET berupa string (aman terhadap parameter array).
 */
function asramaGet(string $key): string {
    $value = $_GET[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

/**
 * Ambil nilai POST berupa string (aman terhadap parameter array).
 */
function asramaPost(string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

// -------------------------------------------------------------
// 1. AKSI POST
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken()) {
        $message = __t('asrama.index.msg_csrf', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type = 'error';
    } else {
        // ---- Tambah Kamar ----
        if (isset($_POST['save_room'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_add_room', 'Anda tidak berwenang menambah kamar.');
                $message_type = 'error';
            } else {
                $bname = asramaPost('building_name');
                $rnum  = asramaPost('room_number');
                $gender = asramaPost('gender') === 'P' ? 'P' : 'L';
                $cap = max(1, min(100, (int)($_POST['capacity'] ?? 4)));
                $sup = asramaPost('supervisor_name');
                $rstatus = asramaPost('room_status') === 'perbaikan' ? 'perbaikan' : 'tersedia';

                if ($bname === '' || $rnum === '') {
                    $message = __t('asrama.index.msg_room_fields_required', 'Nama gedung dan nomor kamar wajib diisi.');
                    $message_type = 'error';
                } else {
                    $stmtDup = $pdo->prepare("SELECT COUNT(*) FROM asrama_rooms WHERE building_name = ? AND room_number = ?");
                    $stmtDup->execute([$bname, $rnum]);
                    if ((int)$stmtDup->fetchColumn() > 0) {
                        $message = __tf('asrama.index.msg_room_exists', ['building' => $bname, 'room' => $rnum], 'Kamar :building - :room sudah terdaftar.');
                        $message_type = 'error';
                    } else {
                        $pdo->prepare("INSERT INTO asrama_rooms (building_name, room_number, gender, capacity, supervisor_name, status) VALUES (?, ?, ?, ?, ?, ?)")
                            ->execute([$bname, $rnum, $gender, $cap, $sup !== '' ? $sup : null, $rstatus]);
                        logActivity($pdo, 'ASRAMA_ADD_ROOM', "Menambah kamar asrama {$bname} - {$rnum} (kapasitas {$cap}).");
                        $message = __tf('asrama.index.msg_room_added', ['building' => $bname, 'room' => $rnum], 'Kamar :building - :room berhasil ditambahkan.');
                    }
                }
            }
        }

        // ---- Ubah Kamar ----
        if (isset($_POST['update_room'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_update_room', 'Anda tidak berwenang mengubah kamar.');
                $message_type = 'error';
            } else {
                $rid = (int)($_POST['room_id'] ?? 0);
                $bname = asramaPost('building_name');
                $rnum  = asramaPost('room_number');
                $gender = asramaPost('gender') === 'P' ? 'P' : 'L';
                $cap = max(1, min(100, (int)($_POST['capacity'] ?? 4)));
                $sup = asramaPost('supervisor_name');
                $wantPerbaikan = asramaPost('room_status') === 'perbaikan';

                if ($rid <= 0 || $bname === '' || $rnum === '') {
                    $message = __t('asrama.index.msg_room_incomplete', 'Data kamar tidak lengkap.');
                    $message_type = 'error';
                } else {
                    $stmtOcc = $pdo->prepare("SELECT COUNT(*) FROM asrama_placements WHERE room_id = ? AND status = 'aktif'");
                    $stmtOcc->execute([$rid]);
                    $occ = (int)$stmtOcc->fetchColumn();

                    $stmtDup = $pdo->prepare("SELECT COUNT(*) FROM asrama_rooms WHERE building_name = ? AND room_number = ? AND id <> ?");
                    $stmtDup->execute([$bname, $rnum, $rid]);

                    if ((int)$stmtDup->fetchColumn() > 0) {
                        $message = __tf('asrama.index.msg_room_used', ['building' => $bname, 'room' => $rnum], 'Kamar :building - :room sudah dipakai kamar lain.');
                        $message_type = 'error';
                    } elseif ($cap < $occ) {
                        $message = __tf('asrama.index.msg_capacity_below_occupants', ['count' => $occ], 'Kapasitas tidak boleh lebih kecil dari jumlah penghuni aktif (:count).');
                        $message_type = 'error';
                    } else {
                        $newStatus = $wantPerbaikan ? 'perbaikan' : ($occ >= $cap ? 'penuh' : 'tersedia');
                        $pdo->prepare("UPDATE asrama_rooms SET building_name = ?, room_number = ?, gender = ?, capacity = ?, supervisor_name = ?, status = ? WHERE id = ?")
                            ->execute([$bname, $rnum, $gender, $cap, $sup !== '' ? $sup : null, $newStatus, $rid]);
                        logActivity($pdo, 'ASRAMA_UPDATE_ROOM', "Memperbarui kamar asrama #{$rid} menjadi {$bname} - {$rnum} (kapasitas {$cap}, status {$newStatus}).");
                        $message = __t('asrama.index.msg_room_updated', 'Data kamar berhasil diperbarui.');
                    }
                }
            }
        }

        // ---- Hapus Kamar ----
        if (isset($_POST['delete_room'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_delete_room', 'Anda tidak berwenang menghapus kamar.');
                $message_type = 'error';
            } else {
                $rid = (int)($_POST['room_id'] ?? 0);
                if ($rid <= 0) {
                    $message = __t('asrama.index.msg_room_not_found', 'Kamar tidak ditemukan.');
                    $message_type = 'error';
                } else {
                    $stmtUse = $pdo->prepare("SELECT (SELECT COUNT(*) FROM asrama_placements WHERE room_id = ?) + (SELECT COUNT(*) FROM asrama_duties WHERE room_id = ?)");
                    $stmtUse->execute([$rid, $rid]);
                    if ((int)$stmtUse->fetchColumn() > 0) {
                        $message = __t('asrama.index.msg_room_has_history', 'Kamar tidak dapat dihapus karena masih memiliki riwayat penghuni atau piket. Ubah statusnya menjadi Perbaikan bila tidak dipakai.');
                        $message_type = 'error';
                    } else {
                        $pdo->prepare("DELETE FROM asrama_rooms WHERE id = ?")->execute([$rid]);
                        logActivity($pdo, 'ASRAMA_DELETE_ROOM', "Menghapus kamar asrama #{$rid}.");
                        $message = __t('asrama.index.msg_room_deleted', 'Kamar berhasil dihapus.');
                    }
                }
            }
        }

        // ---- Penempatan Siswa ke Kamar (validasi kapasitas & gender) ----
        if (isset($_POST['assign_student'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_assign', 'Anda tidak berwenang menempatkan penghuni.');
                $message_type = 'error';
            } else {
                $room_id = (int)($_POST['room_id'] ?? 0);
                $student_id = (int)($_POST['student_id'] ?? 0);
                $check_in = preg_match('/^\d{4}-\d{2}-\d{2}$/', asramaPost('check_in_date')) ? asramaPost('check_in_date') : date('Y-m-d');

                if ($room_id <= 0 || $student_id <= 0) {
                    $message = __t('asrama.index.msg_choose_room_student', 'Pilih kamar dan siswa terlebih dahulu.');
                    $message_type = 'error';
                } else {
                    // Transaksi + kunci baris kamar: pemeriksaan kapasitas dan insert
                    // terserialisasi sehingga dua penempatan bersamaan tidak bisa melampaui kapasitas.
                    $pdo->beginTransaction();
                    try {
                        $stmtRm = $pdo->prepare("SELECT id, gender, capacity, status, (SELECT COUNT(*) FROM asrama_placements p WHERE p.room_id = asrama_rooms.id AND p.status = 'aktif') AS occupied FROM asrama_rooms WHERE id = ? FOR UPDATE");
                        $stmtRm->execute([$room_id]);
                        $rmInfo = $stmtRm->fetch(PDO::FETCH_ASSOC);

                        $stmtStu = $pdo->prepare("SELECT role, gender, status FROM users WHERE id = ? LIMIT 1");
                        $stmtStu->execute([$student_id]);
                        $stuInfo = $stmtStu->fetch(PDO::FETCH_ASSOC);

                        // Hindari menghitung kamar asal siswa yang sama sebagai slot baru.
                        $stmtOwn = $pdo->prepare("SELECT room_id FROM asrama_placements WHERE student_id = ? AND status = 'aktif' LIMIT 1");
                        $stmtOwn->execute([$student_id]);
                        $ownRoomId = (int)$stmtOwn->fetchColumn();

                        if (!$rmInfo) {
                            $message = __t('asrama.index.msg_room_not_found', 'Kamar tidak ditemukan.');
                            $message_type = 'error';
                        } elseif ($rmInfo['status'] === 'perbaikan') {
                            $message = __t('asrama.index.msg_room_repair', 'Kamar sedang dalam perbaikan dan belum dapat diisi.');
                            $message_type = 'error';
                        } elseif (!$stuInfo || $stuInfo['role'] !== 'siswa' || ($stuInfo['status'] ?? 'aktif') !== 'aktif') {
                            $message = __t('asrama.index.msg_not_active_student', 'Pengguna yang dipilih bukan siswa aktif.');
                            $message_type = 'error';
                        } elseif (!empty($stuInfo['gender']) && !empty($rmInfo['gender']) && $stuInfo['gender'] !== $rmInfo['gender']) {
                            $message = __t('asrama.index.msg_gender_mismatch', 'Gender siswa tidak sesuai dengan gender kamar (Putra/Putri).');
                            $message_type = 'error';
                        } elseif ($ownRoomId === $room_id) {
                            $pdo->prepare("UPDATE asrama_placements SET check_in_date = ? WHERE student_id = ? AND status = 'aktif'")->execute([$check_in, $student_id]);
                            $message = __t('asrama.index.msg_same_room', 'Siswa memang sudah berada di kamar ini; tanggal masuk diperbarui.');
                        } elseif ((int)$rmInfo['occupied'] >= (int)$rmInfo['capacity']) {
                            $message = __tf('asrama.index.msg_room_full', ['occupied' => (int)$rmInfo['occupied'], 'capacity' => (int)$rmInfo['capacity']], 'Kamar sudah penuh (:occupied/:capacity). Pilih kamar lain.');
                            $message_type = 'error';
                        } else {
                            $pdo->prepare("UPDATE asrama_placements SET status = 'keluar' WHERE student_id = ? AND status = 'aktif'")->execute([$student_id]);
                            $pdo->prepare("INSERT INTO asrama_placements (room_id, student_id, check_in_date, status) VALUES (?, ?, ?, 'aktif')")
                                ->execute([$room_id, $student_id, $check_in]);
                            $newOcc = (int)$rmInfo['occupied'] + 1;
                            $pdo->prepare("UPDATE asrama_rooms SET status = ? WHERE id = ? AND status <> 'perbaikan'")
                                ->execute([$newOcc >= (int)$rmInfo['capacity'] ? 'penuh' : 'tersedia', $room_id]);
                            logActivity($pdo, 'ASRAMA_ASSIGN', "Menempatkan siswa #{$student_id} ke kamar #{$room_id}.");
                            $message = __t('asrama.index.msg_assigned', 'Siswa berhasil ditempatkan ke kamar asrama.');
                        }
                        $pdo->commit();
                    } catch (Throwable $e_assign) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('Asrama placement failed: ' . $e_assign->getMessage());
                        $message = __t('asrama.index.msg_assign_failed', 'Penempatan siswa gagal diproses. Silakan coba kembali.');
                        $message_type = 'error';
                    }
                }
            }
        }

        // ---- Keluarkan Penghuni dari Kamar ----
        if (isset($_POST['remove_occupant'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_remove', 'Anda tidak berwenang mengeluarkan penghuni.');
                $message_type = 'error';
            } else {
                $pl_id = (int)($_POST['placement_id'] ?? 0);
                if ($pl_id <= 0) {
                    $message = __t('asrama.index.msg_occupant_invalid', 'Data penghuni tidak valid.');
                    $message_type = 'error';
                } else {
                    $pdo->beginTransaction();
                    try {
                        $stmtPl = $pdo->prepare("SELECT room_id FROM asrama_placements WHERE id = ? AND status = 'aktif' FOR UPDATE");
                        $stmtPl->execute([$pl_id]);
                        $plRow = $stmtPl->fetch(PDO::FETCH_ASSOC);
                        if (!$plRow) {
                            $message = __t('asrama.index.msg_occupant_not_found', 'Penghuni tidak ditemukan atau sudah keluar.');
                            $message_type = 'error';
                        } else {
                            $realRoom = (int)$plRow['room_id'];
                            $pdo->prepare("UPDATE asrama_placements SET status = 'keluar' WHERE id = ?")->execute([$pl_id]);

                            $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM asrama_placements WHERE room_id = ? AND status = 'aktif'");
                            $stmtCnt->execute([$realRoom]);
                            $left = (int)$stmtCnt->fetchColumn();
                            $stmtRoom = $pdo->prepare("SELECT capacity, status FROM asrama_rooms WHERE id = ?");
                            $stmtRoom->execute([$realRoom]);
                            $roomRow = $stmtRoom->fetch(PDO::FETCH_ASSOC);
                            if ($roomRow && $roomRow['status'] !== 'perbaikan' && $left < (int)$roomRow['capacity']) {
                                $pdo->prepare("UPDATE asrama_rooms SET status = 'tersedia' WHERE id = ?")->execute([$realRoom]);
                            }
                            logActivity($pdo, 'ASRAMA_REMOVE_OCCUPANT', "Mengeluarkan penghuni placement #{$pl_id} dari kamar #{$realRoom}.");
                            $message = __t('asrama.index.msg_occupant_removed', 'Penghuni dikeluarkan dari kamar.');
                        }
                        $pdo->commit();
                    } catch (Throwable $e_rm) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('Asrama remove occupant failed: ' . $e_rm->getMessage());
                        $message = __t('asrama.index.msg_remove_failed', 'Gagal mengeluarkan penghuni. Silakan coba kembali.');
                        $message_type = 'error';
                    }
                }
            }
        }

        // ---- Pengajuan Izin Keluar/Pulang Asrama ----
        if (isset($_POST['request_permission'])) {
            $target_student_id = $is_manager ? (int)($_POST['student_id'] ?? 0) : $user_id;
            $permission_allowed = true;
            if ($user_role === 'orang_tua') {
                $target_student_id = (int)($_POST['student_id'] ?? 0);
                $stmtChild = $pdo->prepare("SELECT 1 FROM parent_students WHERE parent_id = ? AND student_id = ? LIMIT 1");
                $stmtChild->execute([$user_id, $target_student_id]);
                $permission_allowed = (bool)$stmtChild->fetchColumn();
            }

            $ptype = in_array(asramaPost('type'), array_keys($permissionTypes), true) ? asramaPost('type') : 'keluar_sementara';
            $reason = asramaPost('reason');
            $depTs = strtotime(asramaPost('departure_at'));
            $retTs = strtotime(asramaPost('expected_return_at'));

            $targetIsStudent = false;
            if ($target_student_id > 0) {
                $stmtTarget = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
                $stmtTarget->execute([$target_student_id]);
                $targetIsStudent = $stmtTarget->fetchColumn() === 'siswa';
            }

            if (!$permission_allowed) {
                $message = __t('asrama.index.msg_no_perm_request', 'Anda tidak dapat mengajukan izin untuk siswa tersebut.');
                $message_type = 'error';
            } elseif (!$targetIsStudent) {
                $message = __t('asrama.index.msg_invalid_student', 'Siswa yang dipilih tidak valid.');
                $message_type = 'error';
            } elseif ($reason === '') {
                $message = __t('asrama.index.msg_reason_required', 'Alasan izin wajib diisi.');
                $message_type = 'error';
            } elseif ($depTs === false || $retTs === false || $retTs <= $depTs) {
                $message = __t('asrama.index.msg_return_after_departure', 'Waktu kembali harus setelah waktu berangkat.');
                $message_type = 'error';
            } else {
                $status = $is_manager ? 'disetujui' : 'menunggu';
                $approver = $is_manager ? $user_id : null;
                $pdo->prepare("INSERT INTO asrama_permissions (student_id, type, reason, departure_at, expected_return_at, status, approved_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$target_student_id, $ptype, $reason, date('Y-m-d H:i:s', $depTs), date('Y-m-d H:i:s', $retTs), $status, $approver]);
                logActivity($pdo, 'ASRAMA_PERMISSION_REQUEST', "Izin asrama ({$ptype}) untuk siswa #{$target_student_id} diajukan dengan status {$status}.");
                $message = $is_manager
                    ? __t('asrama.index.msg_permission_recorded', 'Izin asrama dicatat dan langsung disetujui.')
                    : __t('asrama.index.msg_permission_sent', 'Pengajuan izin asrama berhasil dikirim dan menunggu persetujuan.');
            }
        }

        // ---- Update Status Izin + Notifikasi WA ke Orang Tua ----
        if (isset($_POST['update_permission'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_process', 'Anda tidak berwenang memproses izin asrama.');
                $message_type = 'error';
            } else {
                $perm_id = (int)($_POST['perm_id'] ?? 0);
                $new_status = in_array(asramaPost('update_permission'), ['disetujui', 'ditolak', 'kembali'], true) ? asramaPost('update_permission') : '';

                if ($perm_id <= 0 || $new_status === '') {
                    $message = __t('asrama.index.msg_permission_update_invalid', 'Permintaan pembaruan izin tidak valid.');
                    $message_type = 'error';
                } else {
                    // Update bersyarat status awal: dua pengelola yang memproses bersamaan
                    // tidak mengirim notifikasi ganda dari snapshot basi.
                    if ($new_status === 'kembali') {
                        $stmtUp = $pdo->prepare("UPDATE asrama_permissions SET status = 'kembali', actual_return_at = NOW() WHERE id = ? AND status = 'disetujui'");
                        $stmtUp->execute([$perm_id]);
                    } else {
                        $stmtUp = $pdo->prepare("UPDATE asrama_permissions SET status = ?, approved_by = ? WHERE id = ? AND status = 'menunggu'");
                        $stmtUp->execute([$new_status, $user_id, $perm_id]);
                    }

                    if ($stmtUp->rowCount() < 1) {
                        $message = __t('asrama.index.msg_permission_stale', 'Status izin sudah berubah atau data tidak ditemukan. Muat ulang halaman.');
                        $message_type = 'error';
                    } else {
                        // Kirim notifikasi WA ke orang tua siswa (best-effort).
                        try {
                            $stmtInfo = $pdo->prepare("SELECT u.name AS student_name, p.phone AS parent_phone, p.name AS parent_name
                                FROM asrama_permissions ap
                                JOIN users u ON ap.student_id = u.id
                                JOIN parent_students ps ON ps.student_id = u.id
                                JOIN users p ON ps.parent_id = p.id
                                WHERE ap.id = ? LIMIT 1");
                            $stmtInfo->execute([$perm_id]);
                            $info = $stmtInfo->fetch(PDO::FETCH_ASSOC);
                            if ($info && !empty($info['parent_phone'])) {
                                $waMsg = __tf('asrama.index.wa_permission_update', ['name' => $info['student_name'], 'status' => strtoupper($new_status)], "[Asrama Sekolah] Pemberitahuan izin ananda :name: status diperbarui menjadi ':status'.");
                                sendWhatsAppNotification($pdo, $info['parent_phone'], $info['parent_name'], $waMsg, 'sistem');
                            }
                        } catch (Throwable $e_wa) {
                            error_log('Asrama permission WA failed: ' . $e_wa->getMessage());
                        }
                        logActivity($pdo, 'ASRAMA_PERMISSION_UPDATE', "Perizinan asrama #{$perm_id} diperbarui menjadi {$new_status}.");
                        $message = $new_status === 'kembali'
                            ? __t('asrama.index.msg_permission_updated_returned', 'Status perizinan asrama diperbarui (siswa kembali).')
                            : __t('asrama.index.msg_permission_updated', 'Status perizinan asrama diperbarui.');
                    }
                }
            }
        }

        // ---- Catat Jadwal Piket & Poin Kebersihan ----
        if (isset($_POST['save_duty'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_duty', 'Anda tidak berwenang mencatat piket.');
                $message_type = 'error';
            } else {
                $d_room = (int)($_POST['duty_room_id'] ?? 0);
                $d_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', asramaPost('duty_date')) ? asramaPost('duty_date') : date('Y-m-d');
                $d_type = asramaPost('duty_type') !== '' ? asramaPost('duty_type') : __t('asrama.index.duty_default_type', 'Piket Harian');
                $d_pic = asramaPost('pic_student_name');
                $rawScore = asramaPost('cleanliness_score');
                $d_score = $rawScore !== '' ? max(0, min(100, (int)$rawScore)) : null;
                $d_notes = asramaPost('duty_notes');

                if ($d_room <= 0) {
                    $message = __t('asrama.index.msg_choose_duty_room', 'Pilih kamar untuk jadwal piket.');
                    $message_type = 'error';
                } else {
                    $chkRoom = $pdo->prepare("SELECT COUNT(*) FROM asrama_rooms WHERE id = ?");
                    $chkRoom->execute([$d_room]);
                    if ((int)$chkRoom->fetchColumn() < 1) {
                        $message = __t('asrama.index.msg_duty_room_not_found', 'Kamar yang dipilih tidak ditemukan.');
                        $message_type = 'error';
                    } else {
                        $pdo->prepare("INSERT INTO asrama_duties (room_id, duty_date, duty_type, pic_student_name, cleanliness_score, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                            ->execute([$d_room, $d_date, $d_type, $d_pic !== '' ? $d_pic : null, $d_score, $d_notes !== '' ? $d_notes : null, $user_id]);
                        logActivity($pdo, 'ASRAMA_ADD_DUTY', "Mencatat piket kamar #{$d_room} tanggal {$d_date} (skor: " . ($d_score ?? '-') . ').');
                        $message = __t('asrama.index.msg_duty_saved', 'Jadwal piket & nilai kebersihan kamar berhasil dicatat.');
                    }
                }
            }
        }

        // ---- Hapus Catatan Piket ----
        if (isset($_POST['delete_duty'])) {
            if (!$is_manager) {
                $message = __t('asrama.index.msg_no_perm_delete_duty', 'Anda tidak berwenang menghapus catatan piket.');
                $message_type = 'error';
            } else {
                $did = (int)($_POST['duty_id'] ?? 0);
                if ($did > 0) {
                    $pdo->prepare("DELETE FROM asrama_duties WHERE id = ?")->execute([$did]);
                    logActivity($pdo, 'ASRAMA_DELETE_DUTY', "Menghapus catatan piket asrama #{$did}.");
                    $message = __t('asrama.index.msg_duty_deleted', 'Catatan piket berhasil dihapus.');
                }
            }
        }
    }
}

// -------------------------------------------------------------
// 2. FILTER
// -------------------------------------------------------------
$room_q = asramaGet('room_q');
$room_gender = in_array(asramaGet('room_gender'), ['L', 'P'], true) ? asramaGet('room_gender') : '';
$room_status = in_array(asramaGet('room_status'), ['tersedia', 'penuh', 'perbaikan'], true) ? asramaGet('room_status') : '';
$perm_status_filter = array_key_exists(asramaGet('perm_status'), $permissionStatuses) ? asramaGet('perm_status') : '';

/**
 * Bangun URL halaman dengan mempertahankan filter aktif.
 */
function asramaUrl(array $overrides = []): string {
    $params = array_merge([
        'room_q' => $_GET['room_q'] ?? '',
        'room_gender' => $_GET['room_gender'] ?? '',
        'room_status' => $_GET['room_status'] ?? '',
        'perm_status' => $_GET['perm_status'] ?? '',
    ], $overrides);
    $params = array_filter($params, static fn($v) => is_string($v) && $v !== '');
    return 'index.php' . ($params ? '?' . http_build_query($params) : '');
}

// -------------------------------------------------------------
// 3. DATA KAMAR & PENGHUNI
// -------------------------------------------------------------
$roomWhere = [];
$roomParams = [];
if ($room_q !== '') {
    $roomWhere[] = '(r.building_name LIKE ? OR r.room_number LIKE ? OR r.supervisor_name LIKE ?)';
    $like = '%' . $room_q . '%';
    array_push($roomParams, $like, $like, $like);
}
if ($room_gender !== '') {
    $roomWhere[] = 'r.gender = ?';
    $roomParams[] = $room_gender;
}
if ($room_status !== '') {
    $roomWhere[] = 'r.status = ?';
    $roomParams[] = $room_status;
}
$roomWhereSql = $roomWhere ? ' WHERE ' . implode(' AND ', $roomWhere) : '';

$stmtRooms = $pdo->prepare("
    SELECT r.*, (SELECT COUNT(*) FROM asrama_placements p WHERE p.room_id = r.id AND p.status = 'aktif') AS occupied
    FROM asrama_rooms r
    {$roomWhereSql}
    ORDER BY r.building_name ASC, r.room_number ASC
");
$stmtRooms->execute($roomParams);
$rooms = $stmtRooms->fetchAll(PDO::FETCH_ASSOC);

// Penghuni aktif per kamar — hanya pengelola yang melihat semua penghuni;
// siswa/orang tua hanya melihat diri sendiri / anaknya pada daftar ini.
$occupants_by_room = [];
if ($is_manager) {
    $occRows = $pdo->query("SELECT p.id AS placement_id, p.room_id, p.check_in_date, u.name, u.nisn FROM asrama_placements p JOIN users u ON p.student_id = u.id WHERE p.status = 'aktif' ORDER BY u.name ASC")->fetchAll(PDO::FETCH_ASSOC);
} elseif ($user_role === 'siswa') {
    $stmtOcc = $pdo->prepare("SELECT p.id AS placement_id, p.room_id, p.check_in_date, u.name, u.nisn FROM asrama_placements p JOIN users u ON p.student_id = u.id WHERE p.status = 'aktif' AND p.student_id = ? ORDER BY u.name ASC");
    $stmtOcc->execute([$user_id]);
    $occRows = $stmtOcc->fetchAll(PDO::FETCH_ASSOC);
} elseif ($user_role === 'orang_tua') {
    $stmtOcc = $pdo->prepare("SELECT p.id AS placement_id, p.room_id, p.check_in_date, u.name, u.nisn FROM asrama_placements p JOIN users u ON p.student_id = u.id JOIN parent_students ps ON ps.student_id = p.student_id WHERE p.status = 'aktif' AND ps.parent_id = ? ORDER BY u.name ASC");
    $stmtOcc->execute([$user_id]);
    $occRows = $stmtOcc->fetchAll(PDO::FETCH_ASSOC);
} else {
    $occRows = [];
}
foreach ($occRows as $or) {
    $occupants_by_room[(int)$or['room_id']][] = $or;
}

// Daftar siswa pada form: pengelola = siswa aktif (dibatasi 300), orang tua = anaknya.
$students = [];
if ($is_manager) {
    $students = $pdo->query("SELECT id, name, nisn, gender FROM users WHERE role = 'siswa' AND (status = 'aktif' OR status IS NULL) ORDER BY name ASC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
} elseif ($user_role === 'orang_tua') {
    $stmtStudents = $pdo->prepare("SELECT u.id, u.name, u.nisn, u.gender FROM users u JOIN parent_students ps ON u.id = ps.student_id WHERE ps.parent_id = ? ORDER BY u.name ASC");
    $stmtStudents->execute([$user_id]);
    $students = $stmtStudents->fetchAll(PDO::FETCH_ASSOC);
}

// -------------------------------------------------------------
// 4. DATA PERIZINAN (dengan filter status)
// -------------------------------------------------------------
$permWhere = [];
$permParams = [];
if ($perm_status_filter !== '') {
    $permWhere[] = 'ap.status = ?';
    $permParams[] = $perm_status_filter;
}
if (!$is_manager) {
    if ($user_role === 'siswa') {
        $permWhere[] = 'ap.student_id = ?';
        $permParams[] = $user_id;
    } elseif ($user_role === 'orang_tua') {
        $permWhere[] = 'ap.student_id IN (SELECT student_id FROM parent_students WHERE parent_id = ?)';
        $permParams[] = $user_id;
    }
}
$permWhereSql = $permWhere ? ' WHERE ' . implode(' AND ', $permWhere) : '';
$stmtPerm = $pdo->prepare("SELECT ap.*, u.name AS student_name FROM asrama_permissions ap JOIN users u ON ap.student_id = u.id{$permWhereSql} ORDER BY ap.created_at DESC, ap.id DESC LIMIT 50");
$stmtPerm->execute($permParams);
$permissions = $stmtPerm->fetchAll(PDO::FETCH_ASSOC);

// -------------------------------------------------------------
// 5. DATA PIKET & KEBERSIHAN
// -------------------------------------------------------------
$dutyWhere = [];
$dutyParams = [];
if (!$is_manager) {
    if ($user_role === 'siswa') {
        $dutyWhere[] = "d.room_id IN (SELECT room_id FROM asrama_placements WHERE student_id = ? AND status = 'aktif')";
        $dutyParams[] = $user_id;
    } elseif ($user_role === 'orang_tua') {
        $dutyWhere[] = "d.room_id IN (SELECT mp.room_id FROM asrama_placements mp JOIN parent_students ps ON ps.student_id = mp.student_id WHERE ps.parent_id = ? AND mp.status = 'aktif')";
        $dutyParams[] = $user_id;
    }
}
$dutyWhereSql = $dutyWhere ? ' WHERE ' . implode(' AND ', $dutyWhere) : '';
$stmtDuty = $pdo->prepare("SELECT d.*, r.building_name, r.room_number FROM asrama_duties d JOIN asrama_rooms r ON d.room_id = r.id{$dutyWhereSql} ORDER BY d.duty_date DESC, d.id DESC LIMIT 30");
$stmtDuty->execute($dutyParams);
$duties = $stmtDuty->fetchAll(PDO::FETCH_ASSOC);

$avgCleanliness = $is_manager
    ? $pdo->query("SELECT ROUND(AVG(cleanliness_score), 1) FROM asrama_duties WHERE cleanliness_score IS NOT NULL")->fetchColumn()
    : null;

// -------------------------------------------------------------
// 6. STATISTIK
// -------------------------------------------------------------
$statRooms = (int)$pdo->query("SELECT COUNT(*) FROM asrama_rooms")->fetchColumn();
$statCapacity = (int)$pdo->query("SELECT COALESCE(SUM(capacity), 0) FROM asrama_rooms")->fetchColumn();
$statOccupied = (int)$pdo->query("SELECT COUNT(*) FROM asrama_placements WHERE status = 'aktif'")->fetchColumn();
$occupancyPct = $statCapacity > 0 ? round($statOccupied / $statCapacity * 100, 1) : 0.0;

$statPending = 0;
if ($is_manager) {
    $statPending = (int)$pdo->query("SELECT COUNT(*) FROM asrama_permissions WHERE status = 'menunggu'")->fetchColumn();
} elseif ($user_role === 'siswa') {
    $stmtPending = $pdo->prepare("SELECT COUNT(*) FROM asrama_permissions WHERE student_id = ? AND status = 'menunggu'");
    $stmtPending->execute([$user_id]);
    $statPending = (int)$stmtPending->fetchColumn();
} elseif ($user_role === 'orang_tua') {
    $stmtPending = $pdo->prepare("SELECT COUNT(*) FROM asrama_permissions ap JOIN parent_students ps ON ps.student_id = ap.student_id WHERE ps.parent_id = ? AND ap.status = 'menunggu'");
    $stmtPending->execute([$user_id]);
    $statPending = (int)$stmtPending->fetchColumn();
}

$inputClass = 'w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-sm text-white placeholder:text-slate-500 focus:border-blue-500 focus:outline-none';
$btnPrimary = 'rounded-xl bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-500 transition cursor-pointer';

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <!-- Judul -->
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars(__t('asrama.index.title', 'Manajemen Asrama / Boarding School')) ?></h1>
            <p class="mt-1 text-sm text-slate-400"><?= htmlspecialchars(__t('asrama.index.subtitle', 'Kamar & penghuni, perizinan keluar/pulang, piket kebersihan, dan notifikasi orang tua.')) ?></p>
        </div>
        <div class="flex flex-wrap gap-2 text-xs">
            <span class="rounded-lg border border-white/10 bg-white/5 px-3 py-1.5 font-semibold text-slate-300"><i class="fa-solid fa-bed mr-1 text-cyan-400"></i><?= htmlspecialchars(__tf('asrama.index.stat_rooms_short', ['count' => $statRooms], ':count kamar')) ?></span>
            <span class="rounded-lg border border-white/10 bg-white/5 px-3 py-1.5 font-semibold text-slate-300"><i class="fa-solid fa-users mr-1 text-emerald-400"></i><?= htmlspecialchars(__tf('asrama.index.stat_occupants_short', ['occupied' => $statOccupied, 'capacity' => $statCapacity], ':occupied/:capacity penghuni')) ?></span>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="rounded-xl border p-4 text-sm <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-200' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-200' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <!-- Statistik -->
    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between text-xs font-semibold uppercase tracking-wider text-slate-400">
                <span><?= htmlspecialchars(__t('asrama.index.stat_rooms', 'Kamar Asrama')) ?></span><i class="fa-solid fa-bed text-cyan-400"></i>
            </div>
            <div class="mt-2 text-2xl font-bold text-white"><?= $statRooms ?></div>
            <div class="mt-1 text-xs text-slate-500"><?= htmlspecialchars(__tf('asrama.index.stat_capacity_total', ['count' => $statCapacity], 'Kapasitas total :count tempat')) ?></div>
        </div>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between text-xs font-semibold uppercase tracking-wider text-slate-400">
                <span><?= htmlspecialchars(__t('asrama.index.stat_occupants', 'Penghuni Aktif')) ?></span><i class="fa-solid fa-users text-emerald-400"></i>
            </div>
            <div class="mt-2 text-2xl font-bold text-white"><?= $statOccupied ?></div>
            <div class="mt-1 text-xs text-slate-500"><?= htmlspecialchars(__tf('asrama.index.stat_beds', ['count' => $statCapacity], 'Dari :count tempat tidur tersedia')) ?></div>
        </div>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between text-xs font-semibold uppercase tracking-wider text-slate-400">
                <span><?= htmlspecialchars(__t('asrama.index.stat_occupancy', 'Keterisian')) ?></span><i class="fa-solid fa-chart-simple text-amber-400"></i>
            </div>
            <div class="mt-2 text-2xl font-bold text-white"><?= $occupancyPct ?>%</div>
            <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-800">
                <div class="h-full <?= $occupancyPct >= 100 ? 'bg-rose-500' : ($occupancyPct >= 80 ? 'bg-amber-500' : 'bg-emerald-500') ?>" style="width: <?= min(100, $occupancyPct) ?>%"></div>
            </div>
        </div>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="flex items-center justify-between text-xs font-semibold uppercase tracking-wider text-slate-400">
                <span><?= htmlspecialchars(__t('asrama.index.stat_pending', 'Izin Menunggu')) ?></span><i class="fa-solid fa-clock text-rose-400"></i>
            </div>
            <div class="mt-2 text-2xl font-bold <?= $statPending > 0 ? 'text-amber-300' : 'text-white' ?>"><?= $statPending ?></div>
            <div class="mt-1 text-xs text-slate-500"><?= htmlspecialchars($is_manager ? __t('asrama.index.stat_pending_manager', 'Perlu ditinjau pengelola asrama') : __t('asrama.index.stat_pending_user', 'Pengajuan Anda yang belum diproses')) ?></div>
        </div>
    </section>

    <?php if ($is_manager): ?>
    <!-- Form pengelolaan -->
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <!-- Tambah Kamar -->
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="mb-3 font-bold text-white"><?= htmlspecialchars(__t('asrama.index.add_room', 'Tambah Kamar Asrama')) ?></h2>
            <form method="POST" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <?= csrfInput() ?>
                <input type="text" name="building_name" required placeholder="<?= htmlspecialchars(__t('asrama.index.ph_building', 'Nama Gedung (mis: Gedung A)'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <input type="text" name="room_number" required placeholder="<?= htmlspecialchars(__t('asrama.index.ph_room', 'No. Kamar (mis: A-101)'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <select name="gender" class="<?= $inputClass ?>">
                    <option value="L"><?= htmlspecialchars(__t('asrama.index.opt_male_dorm', 'Asrama Putra (L)')) ?></option>
                    <option value="P"><?= htmlspecialchars(__t('asrama.index.opt_female_dorm', 'Asrama Putri (P)')) ?></option>
                </select>
                <input type="number" name="capacity" min="1" max="100" value="4" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_capacity', 'Kapasitas'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <input type="text" name="supervisor_name" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_supervisor', 'Nama Pembina / Musyrif'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?> sm:col-span-2">
                <select name="room_status" class="<?= $inputClass ?> sm:col-span-2">
                    <option value="aktif"><?= htmlspecialchars(__t('asrama.index.opt_active_room', 'Aktif (dapat diisi penghuni)')) ?></option>
                    <option value="perbaikan"><?= htmlspecialchars(__t('asrama.index.opt_repair_room', 'Perbaikan (tutup sementara)')) ?></option>
                </select>
                <button type="submit" name="save_room" class="rounded-xl bg-indigo-600 py-2.5 text-sm font-semibold text-white hover:bg-indigo-500 sm:col-span-2"><?= htmlspecialchars(__t('asrama.index.btn_save_room', 'Simpan Kamar')) ?></button>
            </form>
        </section>

        <!-- Penempatan Siswa -->
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="mb-3 font-bold text-white"><?= htmlspecialchars(__t('asrama.index.assign_title', 'Penempatan Penghuni Kamar')) ?></h2>
            <form method="POST" class="space-y-3">
                <?= csrfInput() ?>
                <select name="room_id" required class="<?= $inputClass ?>">
                    <option value=""><?= htmlspecialchars(__t('asrama.index.opt_choose_room', '-- Pilih Kamar --')) ?></option>
                    <?php foreach ($rooms as $r): ?>
                        <option value="<?= (int)$r['id'] ?>" <?= ((int)$r['occupied'] >= (int)$r['capacity'] || $r['status'] === 'perbaikan') ? 'disabled' : '' ?>>
                            <?= htmlspecialchars($r['building_name'] . ' - ' . $r['room_number']) ?> (<?= (int)$r['occupied'] ?>/<?= (int)$r['capacity'] ?>)<?= $r['status'] === 'perbaikan' ? ' [' . htmlspecialchars(__t('asrama.index.badge_repair', 'PERBAIKAN')) . ']' : (((int)$r['occupied'] >= (int)$r['capacity']) ? ' [' . htmlspecialchars(__t('asrama.index.badge_full', 'PENUH')) . ']' : '') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="student_id" required class="<?= $inputClass ?>">
                    <option value=""><?= htmlspecialchars(__t('asrama.index.opt_choose_student', '-- Pilih Siswa --')) ?></option>
                    <?php foreach ($students as $s): ?>
                        <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['name']) ?> (<?= htmlspecialchars($s['nisn'] ?: '-') ?>)</option>
                    <?php endforeach; ?>
                </select>
                <input type="date" name="check_in_date" value="<?= date('Y-m-d') ?>" class="<?= $inputClass ?>">
                <button type="submit" name="assign_student" class="w-full rounded-xl bg-emerald-600 py-2.5 text-sm font-semibold text-white hover:bg-emerald-500"><?= htmlspecialchars(__t('asrama.index.btn_assign', 'Tempatkan Siswa')) ?></button>
            </form>
        </section>
    </div>
    <?php endif; ?>

    <!-- Daftar Kamar & Penghuni -->
    <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-bold text-white"><?= htmlspecialchars(__t('asrama.index.rooms_title', 'Daftar Kamar & Penghuni Aktif')) ?></h2>
            <form method="GET" class="flex flex-wrap items-center gap-2 text-xs">
                <?php if ($perm_status_filter !== ''): ?>
                    <input type="hidden" name="perm_status" value="<?= htmlspecialchars($perm_status_filter) ?>">
                <?php endif; ?>
                <input type="text" name="room_q" value="<?= htmlspecialchars($room_q) ?>" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_search_room', 'Cari gedung / kamar / pembina'), ENT_QUOTES, 'UTF-8') ?>" class="w-48 rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white placeholder:text-slate-500">
                <select name="room_gender" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('asrama.index.filter_all_genders', 'Semua Gender')) ?></option>
                    <option value="L" <?= $room_gender === 'L' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.male', 'Putra')) ?></option>
                    <option value="P" <?= $room_gender === 'P' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.female', 'Putri')) ?></option>
                </select>
                <select name="room_status" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white">
                    <option value=""><?= htmlspecialchars(__t('asrama.index.filter_all_status', 'Semua Status')) ?></option>
                    <option value="tersedia" <?= $room_status === 'tersedia' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.status_available', 'Tersedia')) ?></option>
                    <option value="penuh" <?= $room_status === 'penuh' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.status_full', 'Penuh')) ?></option>
                    <option value="perbaikan" <?= $room_status === 'perbaikan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.status_repair', 'Perbaikan')) ?></option>
                </select>
                <button class="rounded-xl bg-slate-800 px-3 py-1.5 font-semibold text-slate-200 hover:bg-slate-700"><?= htmlspecialchars(__t('asrama.index.btn_filter', 'Filter')) ?></button>
                <?php if ($room_q !== '' || $room_gender !== '' || $room_status !== ''): ?>
                    <a href="<?= htmlspecialchars(asramaUrl(['room_q' => '', 'room_gender' => '', 'room_status' => ''])) ?>" class="text-slate-400 hover:text-white"><?= htmlspecialchars(__t('asrama.index.btn_reset', 'Reset')) ?></a>
                <?php endif; ?>
            </form>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            <?php if (empty($rooms)): ?>
                <p class="col-span-full py-6 text-center text-sm text-slate-500"><?= htmlspecialchars(__t('asrama.index.rooms_empty', 'Belum ada data kamar asrama yang cocok dengan filter.')) ?></p>
            <?php else: foreach ($rooms as $r): $occs = $occupants_by_room[(int)$r['id']] ?? []; $isFull = (int)$r['occupied'] >= (int)$r['capacity']; ?>
                <div class="flex flex-col justify-between rounded-xl border border-white/10 bg-slate-950/40 p-4">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="rounded-md border border-indigo-500/30 bg-indigo-500/10 px-2 py-0.5 text-[10px] font-bold text-indigo-300"><?= htmlspecialchars($r['gender'] === 'P' ? __t('asrama.index.female', 'Putri') : __t('asrama.index.male', 'Putra')) ?></span>
                                <?php if ($r['status'] === 'perbaikan'): ?>
                                    <span class="rounded-md border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 text-[10px] font-bold text-rose-300"><?= htmlspecialchars(__t('asrama.index.status_repair', 'Perbaikan')) ?></span>
                                <?php elseif ($isFull): ?>
                                    <span class="rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-[10px] font-bold text-amber-300"><?= htmlspecialchars(__t('asrama.index.status_full', 'Penuh')) ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="text-xs font-semibold <?= $isFull ? 'text-rose-400' : 'text-slate-400' ?>"><?= (int)$r['occupied'] ?> / <?= (int)$r['capacity'] ?></span>
                        </div>
                        <h3 class="mt-2 font-bold text-white"><?= htmlspecialchars($r['building_name']) ?> - <?= htmlspecialchars($r['room_number']) ?></h3>
                        <p class="mt-0.5 text-xs text-slate-400"><?= htmlspecialchars(__t('asrama.index.supervisor_prefix', 'Pembina:')) ?> <?= htmlspecialchars($r['supervisor_name'] ?: '-') ?></p>
                    </div>

                    <div class="mt-3 space-y-1 border-t border-white/5 pt-2">
                        <?php if (empty($occs)): ?>
                            <p class="text-[11px] italic text-slate-500"><?= htmlspecialchars($is_manager ? __t('asrama.index.room_empty_manager', 'Kamar kosong') : __t('asrama.index.room_empty_related', 'Tidak ada penghuni terkait Anda')) ?></p>
                        <?php else: foreach ($occs as $oc): ?>
                            <div class="flex items-center justify-between gap-2 text-xs text-slate-300">
                                <span class="truncate" title="<?= htmlspecialchars(__tf('asrama.index.check_in_title', ['date' => asramaDate($oc['check_in_date'], 'd/m/Y')], 'Masuk: :date'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-user mr-1 text-slate-500"></i><?= htmlspecialchars($oc['name']) ?>
                                    <span class="ml-1 text-[10px] text-slate-500"><?= htmlspecialchars(asramaDate($oc['check_in_date'], 'd/m/Y')) ?></span>
                                </span>
                                <?php if ($is_manager): ?>
                                    <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('asrama.index.confirm_remove_occupant', 'Keluarkan penghuni dari kamar?')), ENT_QUOTES, 'UTF-8') ?>)" class="shrink-0">
                                        <?= csrfInput() ?>
                                        <input type="hidden" name="placement_id" value="<?= (int)$oc['placement_id'] ?>">
                                        <button type="submit" name="remove_occupant" class="px-1 font-bold text-rose-400 hover:text-rose-300" title="<?= htmlspecialchars(__t('asrama.index.remove_occupant_title', 'Keluarkan'), ENT_QUOTES, 'UTF-8') ?>">&times;</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; endif; ?>
                    </div>

                    <?php if ($is_manager): ?>
                        <details class="mt-2 border-t border-white/5 pt-2">
                            <summary class="cursor-pointer text-[11px] font-semibold text-slate-400 hover:text-slate-200"><?= htmlspecialchars(__t('asrama.index.manage_room', 'Kelola kamar')) ?></summary>
                            <form method="POST" class="mt-2 space-y-2">
                                <?= csrfInput() ?>
                                <input type="hidden" name="room_id" value="<?= (int)$r['id'] ?>">
                                <div class="grid grid-cols-2 gap-2">
                                    <input type="text" name="building_name" value="<?= htmlspecialchars($r['building_name']) ?>" required class="rounded-lg border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white">
                                    <input type="text" name="room_number" value="<?= htmlspecialchars($r['room_number']) ?>" required class="rounded-lg border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white">
                                    <select name="gender" class="rounded-lg border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white">
                                        <option value="L" <?= $r['gender'] === 'L' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.male', 'Putra')) ?></option>
                                        <option value="P" <?= $r['gender'] === 'P' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.female', 'Putri')) ?></option>
                                    </select>
                                    <input type="number" name="capacity" min="1" max="100" value="<?= (int)$r['capacity'] ?>" class="rounded-lg border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white">
                                </div>
                                <input type="text" name="supervisor_name" value="<?= htmlspecialchars((string)($r['supervisor_name'] ?? '')) ?>" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_supervisor_short', 'Pembina / musyrif'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white">
                                <select name="room_status" class="w-full rounded-lg border border-white/10 bg-slate-950 px-2.5 py-1.5 text-xs text-white">
                                    <option value="aktif" <?= $r['status'] !== 'perbaikan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.opt_active_auto', 'Aktif (tersedia/penuh otomatis)')) ?></option>
                                    <option value="perbaikan" <?= $r['status'] === 'perbaikan' ? 'selected' : '' ?>><?= htmlspecialchars(__t('asrama.index.opt_repair_room', 'Perbaikan (tutup sementara)')) ?></option>
                                </select>
                                <div class="flex gap-2">
                                    <button type="submit" name="update_room" class="flex-1 rounded-lg bg-blue-600 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-blue-500"><?= htmlspecialchars(__t('asrama.index.btn_save_changes', 'Simpan Perubahan')) ?></button>
                                    <button type="submit" name="delete_room" onclick="return confirm(<?= htmlspecialchars(json_encode(__t('asrama.index.confirm_delete_room', 'Hapus kamar ini? Hanya berhasil bila belum ada riwayat penghuni/piket.')), ENT_QUOTES, 'UTF-8') ?>)" class="rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-1.5 text-[11px] font-bold text-rose-300 hover:bg-rose-500/20"><?= htmlspecialchars(__t('asrama.index.btn_delete', 'Hapus')) ?></button>
                                </div>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </section>

    <!-- Perizinan Keluar/Masuk Asrama -->
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="mb-3 font-bold text-white"><?= htmlspecialchars(__t('asrama.index.permission_title', 'Ajukan Izin Asrama')) ?></h2>
            <form method="POST" class="space-y-3">
                <?= csrfInput() ?>
                <?php if ($is_manager || $user_role === 'orang_tua'): ?>
                    <select name="student_id" required class="<?= $inputClass ?>">
                        <option value=""><?= htmlspecialchars(__t('asrama.index.opt_choose_student', '-- Pilih Siswa --')) ?></option>
                        <?php foreach ($students as $s): ?>
                            <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <div class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-slate-400">
                        <?= htmlspecialchars(__tf('asrama.index.permission_self', ['name' => $_SESSION['user_name'] ?? __t('asrama.index.student', 'Siswa')], 'Izin diajukan untuk akun Anda sendiri (:name).')) ?>
                    </div>
                <?php endif; ?>
                <select name="type" class="<?= $inputClass ?>">
                    <?php foreach ($permissionTypes as $typeKey => $typeLabel): ?>
                        <option value="<?= $typeKey ?>"><?= htmlspecialchars($typeLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <textarea name="reason" required rows="2" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_reason', 'Alasan izin...'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>"></textarea>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('asrama.index.departure', 'Berangkat')) ?></label>
                        <input type="datetime-local" name="departure_at" value="<?= date('Y-m-d\TH:i') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    </div>
                    <div>
                        <label class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('asrama.index.expected_return', 'Rencana Kembali')) ?></label>
                        <input type="datetime-local" name="expected_return_at" value="<?= date('Y-m-d\TH:i', strtotime('+4 hours')) ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white">
                    </div>
                </div>
                <button type="submit" name="request_permission" class="w-full rounded-xl bg-indigo-600 py-2.5 text-sm font-semibold text-white hover:bg-indigo-500"><?= htmlspecialchars(__t('asrama.index.btn_submit_permission', 'Kirim Pengajuan')) ?></button>
            </form>
        </section>

        <section class="overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60 p-5 lg:col-span-2">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-bold text-white"><?= htmlspecialchars(__t('asrama.index.permission_history', 'Riwayat Perizinan Asrama')) ?></h2>
                <div class="flex flex-wrap gap-1.5 text-[11px]">
                    <a href="<?= htmlspecialchars(asramaUrl(['perm_status' => ''])) ?>" class="rounded-lg border px-2.5 py-1 font-semibold <?= $perm_status_filter === '' ? 'border-blue-500/40 bg-blue-500/15 text-blue-300' : 'border-white/10 bg-white/5 text-slate-400 hover:bg-white/10' ?>"><?= htmlspecialchars(__t('asrama.index.filter_all', 'Semua')) ?></a>
                    <?php foreach ($permissionStatuses as $stKey => $stMeta): ?>
                        <a href="<?= htmlspecialchars(asramaUrl(['perm_status' => $stKey])) ?>" class="rounded-lg border px-2.5 py-1 font-semibold <?= $perm_status_filter === $stKey ? 'border-blue-500/40 bg-blue-500/15 text-blue-300' : 'border-white/10 bg-white/5 text-slate-400 hover:bg-white/10' ?>"><?= $stMeta['label'] ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <table class="w-full text-left text-sm">
                <thead class="text-[10px] uppercase text-slate-400">
                    <tr>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_student', 'Siswa')) ?></th>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_type_reason', 'Jenis & Alasan')) ?></th>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_time', 'Waktu')) ?></th>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_status', 'Status')) ?></th>
                        <?php if ($is_manager): ?><th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_action', 'Aksi')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($permissions)): ?>
                        <tr><td colspan="<?= $is_manager ? 5 : 4 ?>" class="px-3 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('asrama.index.permissions_empty', 'Belum ada pengajuan izin.')) ?></td></tr>
                    <?php else: foreach ($permissions as $pm): ?>
                        <?php
                            $pmMeta = $permissionStatuses[$pm['status']] ?? ['label' => ucfirst((string)$pm['status']), 'badge' => 'border-slate-500/30 bg-slate-500/10 text-slate-300'];
                            $isOverdue = $pm['status'] === 'disetujui' && empty($pm['actual_return_at'])
                                && strtotime((string)$pm['expected_return_at']) !== false
                                && strtotime((string)$pm['expected_return_at']) < time();
                        ?>
                        <tr>
                            <td class="px-3 py-2.5 font-medium text-white"><?= htmlspecialchars($pm['student_name']) ?></td>
                            <td class="px-3 py-2.5">
                                <span class="text-xs font-semibold uppercase text-indigo-300"><?= htmlspecialchars($permissionTypes[$pm['type']] ?? (string)$pm['type']) ?></span>
                                <p class="text-xs text-slate-400"><?= nl2br(htmlspecialchars((string)$pm['reason'])) ?></p>
                            </td>
                            <td class="px-3 py-2.5 text-xs text-slate-400">
                                <div><?= htmlspecialchars(__tf('asrama.index.departure_at', ['date' => asramaDate($pm['departure_at'])], 'Berangkat: :date')) ?></div>
                                <div><?= htmlspecialchars(__tf('asrama.index.expected_return_at', ['date' => asramaDate($pm['expected_return_at'])], 'Rencana kembali: :date')) ?></div>
                                <?php if (!empty($pm['actual_return_at'])): ?>
                                    <div class="text-emerald-400"><?= htmlspecialchars(__tf('asrama.index.actual_return_at', ['date' => asramaDate($pm['actual_return_at'])], 'Aktual kembali: :date')) ?></div>
                                <?php endif; ?>
                                <?php if ($isOverdue): ?>
                                    <span class="mt-1 inline-flex items-center gap-1 rounded-md border border-rose-500/30 bg-rose-500/10 px-1.5 py-0.5 text-[10px] font-bold text-rose-300"><i class="fa-solid fa-clock"></i> <?= htmlspecialchars(__t('asrama.index.overdue', 'Melewati batas kembali')) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-2.5">
                                <span class="rounded-full border px-2 py-0.5 text-[10px] font-bold <?= $pmMeta['badge'] ?>"><?= htmlspecialchars($pmMeta['label']) ?></span>
                            </td>
                            <?php if ($is_manager): ?>
                                <td class="px-3 py-2.5">
                                    <form method="POST" class="flex flex-wrap gap-1.5">
                                        <?= csrfInput() ?>
                                        <input type="hidden" name="perm_id" value="<?= (int)$pm['id'] ?>">
                                        <?php if ($pm['status'] === 'menunggu'): ?>
                                            <button type="submit" name="update_permission" value="disetujui" class="rounded-md bg-emerald-600 px-2 py-1 text-[11px] font-bold text-white hover:bg-emerald-500"><?= htmlspecialchars(__t('asrama.index.btn_approve', 'Setujui')) ?></button>
                                            <button type="submit" name="update_permission" value="ditolak" class="rounded-md bg-rose-600 px-2 py-1 text-[11px] font-bold text-white hover:bg-rose-500"><?= htmlspecialchars(__t('asrama.index.btn_reject', 'Tolak')) ?></button>
                                        <?php elseif ($pm['status'] === 'disetujui'): ?>
                                            <button type="submit" name="update_permission" value="kembali" class="rounded-md bg-indigo-600 px-2 py-1 text-[11px] font-bold text-white hover:bg-indigo-500"><?= htmlspecialchars(__t('asrama.index.btn_mark_returned', 'Tandai Kembali')) ?></button>
                                        <?php else: ?>
                                            <span class="text-[11px] text-slate-500">&minus;</span>
                                        <?php endif; ?>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </section>
    </div>

    <!-- Jadwal Piket & Poin Kebersihan Kamar -->
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <?php if ($is_manager): ?>
        <section class="rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <h2 class="mb-3 font-bold text-white"><?= htmlspecialchars(__t('asrama.index.duty_title', 'Catat Piket & Kebersihan')) ?></h2>
            <form method="POST" class="space-y-3">
                <?= csrfInput() ?>
                <select name="duty_room_id" required class="<?= $inputClass ?>">
                    <option value=""><?= htmlspecialchars(__t('asrama.index.opt_choose_room', '-- Pilih Kamar --')) ?></option>
                    <?php foreach ($rooms as $r): ?>
                        <option value="<?= (int)$r['id'] ?>"><?= htmlspecialchars($r['building_name'] . ' - ' . $r['room_number']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="date" name="duty_date" value="<?= date('Y-m-d') ?>" class="<?= $inputClass ?>">
                <input type="text" name="duty_type" value="<?= htmlspecialchars(__t('asrama.index.val_duty_type', 'Piket Kebersihan Harian'), ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_duty_type', 'Jenis Kegiatan / Piket'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <input type="text" name="pic_student_name" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_pic', 'Penanggung Jawab (Siswa)'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <input type="number" name="cleanliness_score" min="0" max="100" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_score', 'Skor Kebersihan (0-100)'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <input type="text" name="duty_notes" placeholder="<?= htmlspecialchars(__t('asrama.index.ph_notes', 'Catatan (opsional)'), ENT_QUOTES, 'UTF-8') ?>" class="<?= $inputClass ?>">
                <button type="submit" name="save_duty" class="w-full rounded-xl bg-teal-600 py-2.5 text-sm font-semibold text-white hover:bg-teal-500"><?= htmlspecialchars(__t('asrama.index.btn_save_duty', 'Simpan Penilaian')) ?></button>
            </form>
        </section>
        <?php endif; ?>

        <section class="<?= $is_manager ? 'lg:col-span-2' : 'lg:col-span-3' ?> overflow-x-auto rounded-2xl border border-white/10 bg-slate-900/60 p-5">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-bold text-white"><?= htmlspecialchars(__t('asrama.index.duty_list_title', 'Jadwal Piket & Skor Kebersihan Kamar')) ?></h2>
                <?php if ($avgCleanliness !== null && $avgCleanliness !== false): ?>
                    <span class="rounded-lg border border-white/10 bg-white/5 px-2.5 py-1 text-[11px] font-semibold text-slate-300"><i class="fa-solid fa-star mr-1 text-amber-400"></i><?= htmlspecialchars(__tf('asrama.index.avg_score', ['score' => $avgCleanliness], 'Rata-rata skor: :score/100')) ?></span>
                <?php endif; ?>
            </div>
            <table class="w-full text-left text-sm">
                <thead class="text-[10px] uppercase text-slate-400">
                    <tr>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_date', 'Tanggal')) ?></th>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_room', 'Kamar')) ?></th>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_duty_pic', 'Piket & PJ')) ?></th>
                        <th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_score', 'Skor')) ?></th>
                        <?php if ($is_manager): ?><th class="px-3 py-2.5"><?= htmlspecialchars(__t('asrama.index.th_action', 'Aksi')) ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-300">
                    <?php if (empty($duties)): ?>
                        <tr><td colspan="<?= $is_manager ? 5 : 4 ?>" class="px-3 py-6 text-center text-slate-500"><?= htmlspecialchars(__t('asrama.index.duties_empty', 'Belum ada catatan piket kamar.')) ?></td></tr>
                    <?php else: foreach ($duties as $dt): ?>
                        <tr>
                            <td class="px-3 py-2.5 text-xs text-slate-400"><?= htmlspecialchars(asramaDate($dt['duty_date'], 'd/m/Y')) ?></td>
                            <td class="px-3 py-2.5 font-medium text-white"><?= htmlspecialchars($dt['building_name'] . ' - ' . $dt['room_number']) ?></td>
                            <td class="px-3 py-2.5">
                                <div class="text-xs font-semibold text-slate-200"><?= htmlspecialchars($dt['duty_type']) ?></div>
                                <div class="text-xs text-slate-500"><?= htmlspecialchars(__t('asrama.index.pic_prefix', 'PJ:')) ?> <?= htmlspecialchars($dt['pic_student_name'] ?: '-') ?></div>
                                <?php if (!empty($dt['notes'])): ?>
                                    <div class="text-[11px] text-slate-500"><?= htmlspecialchars($dt['notes']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-2.5">
                                <?php if ($dt['cleanliness_score'] !== null): ?>
                                    <span class="rounded-full border px-2 py-0.5 text-xs font-bold <?= (int)$dt['cleanliness_score'] >= 80 ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-amber-500/30 bg-amber-500/10 text-amber-300' ?>"><?= (int)$dt['cleanliness_score'] ?>/100</span>
                                <?php else: ?>
                                    <span class="text-xs text-slate-500">&minus;</span>
                                <?php endif; ?>
                            </td>
                            <?php if ($is_manager): ?>
                                <td class="px-3 py-2.5">
                                    <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('asrama.index.confirm_delete_duty', 'Hapus catatan piket ini?')), ENT_QUOTES, 'UTF-8') ?>)">
                                        <?= csrfInput() ?>
                                        <input type="hidden" name="duty_id" value="<?= (int)$dt['id'] ?>">
                                        <button type="submit" name="delete_duty" class="rounded-md border border-rose-500/30 bg-rose-500/10 px-2 py-1 text-[11px] font-bold text-rose-300 hover:bg-rose-500/20"><?= htmlspecialchars(__t('asrama.index.btn_delete', 'Hapus')) ?></button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
