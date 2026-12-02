<?php
/**
 * Auto-Scheduler Jadwal Pelajaran Anti-Bentrok
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();
requireRole(['administrator', 'staf', 'guru']);

$page_title = 'Auto-Scheduler Jadwal Pelajaran';
$message = '';
$message_type = 'success';
$generated_preview = [];

$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$teachers = $pdo->query("SELECT id, name FROM users WHERE role = 'guru' AND status = 'aktif' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$subjects = $pdo->query("SELECT name FROM subjects ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
if (empty($subjects)) {
    $subjects = ['Matematika', 'Bahasa Indonesia', 'Bahasa Inggris', 'IPA / Fisika', 'IPS / Sejarah', 'Informatika', 'Pendidikan Pancasila', 'PJOK'];
}

$days = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'];
$slots = [
    ['07:00', '08:30'],
    ['08:30', '10:00'],
    ['10:15', '11:45'],
    ['12:30', '14:00'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_schedule'])) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        $message_type = 'error';
    } else {
    $classId = (int)($_POST['class_id'] ?? 0);
    $applyToDb = isset($_POST['apply_to_db']) && $_POST['apply_to_db'] === '1';

    if ($classId <= 0) {
        $message = 'Silakan pilih kelas terlebih dahulu.';
        $message_type = 'error';
    } else {
        // Ambil slot yang sudah terpakai oleh guru lain di seluruh kelas (anti-bentrok guru)
        $busyTeacherSlots = [];
        $existing = $pdo->query("SELECT day, start_time, teacher_id FROM timetables")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($existing as $ex) {
            $busyTeacherSlots[$ex['day'] . '_' . substr($ex['start_time'], 0, 5) . '_' . $ex['teacher_id']] = true;
        }

        if ($applyToDb) {
            $pdo->prepare("DELETE FROM timetables WHERE class_id = ?")->execute([$classId]);
        }

        $subjIdx = 0;
        $teacherCount = max(1, count($teachers));
        $stmtInsert = $pdo->prepare("INSERT INTO timetables (class_id, subject_name, teacher_id, day, start_time, end_time, room) VALUES (?, ?, ?, ?, ?, ?, ?)");

        foreach ($days as $day) {
            foreach ($slots as $slotIdx => $slot) {
                if ($day === 'Jumat' && $slotIdx >= 3) continue; // Jumat pulang lebih awal
                $subj = $subjects[$subjIdx % count($subjects)];
                $assignedTeacher = null;

                // Cari guru yang tidak bentrok di hari & jam tersebut
                for ($offset = 0; $offset < $teacherCount; $offset++) {
                    $candidate = $teachers[($subjIdx + $offset) % $teacherCount] ?? null;
                    if (!$candidate) break;
                    $key = $day . '_' . $slot[0] . '_' . $candidate['id'];
                    if (!isset($busyTeacherSlots[$key])) {
                        $assignedTeacher = $candidate;
                        $busyTeacherSlots[$key] = true;
                        break;
                    }
                }

                if ($assignedTeacher) {
                    $room = 'R-' . (100 + ($classId % 20));
                    $generated_preview[] = [
                        'day' => $day,
                        'start' => $slot[0],
                        'end' => $slot[1],
                        'subject' => $subj,
                        'teacher' => $assignedTeacher['name'],
                        'room' => $room,
                    ];
                    if ($applyToDb) {
                        $stmtInsert->execute([$classId, $subj, $assignedTeacher['id'], $day, $slot[0] . ':00', $slot[1] . ':00', $room]);
                    }
                }
                $subjIdx++;
            }
        }

        if ($applyToDb) {
            logActivity($pdo, 'AUTO_SCHEDULE', "Menjalankan Auto-Scheduler untuk class_id=$classId (" . count($generated_preview) . " sesi).");
            $message = 'Jadwal anti-bentrok berhasil dibuat dan disimpan ke database (' . count($generated_preview) . ' sesi).';
        } else {
            $message = 'Pratinjau jadwal anti-bentrok berhasil disusun (' . count($generated_preview) . ' sesi). Centang "Simpan ke Database" untuk menerapkan.';
        }
    }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border px-4 py-3 text-sm font-medium <?= $message_type === 'error' ? 'border-rose-500/30 bg-rose-500/10 text-rose-300' : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' ?>">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-wand-magic-sparkles text-indigo-400"></i>
                Auto-Scheduler Jadwal Pelajaran Anti-Bentrok
            </h1>
            <p class="text-xs text-slate-400 mt-1">Menyusun jadwal mingguan otomatis dengan validasi ketersediaan guru lintas rombel agar tidak terjadi jam mengajar ganda.</p>
        </div>
        <a href="timetable.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-200 transition">
            <i class="fa-solid fa-arrow-left mr-1"></i> Kembali ke Jadwal
        </a>
    </div>

    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <form method="POST" class="flex flex-col sm:flex-row items-start sm:items-end gap-4">
            <?= csrfField() ?>
            <div class="w-full sm:w-64">
                <label class="block text-xs font-semibold text-slate-300 mb-1.5">Pilih Kelas / Rombel</label>
                <select name="class_id" required class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white focus:border-indigo-500 focus:outline-none">
                    <option value="">-- Pilih Kelas --</option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <label class="inline-flex items-center gap-2 text-xs text-slate-300 cursor-pointer pb-2">
                <input type="checkbox" name="apply_to_db" value="1" class="rounded border-white/20 bg-slate-950 text-indigo-600">
                <span>Simpan langsung ke Database (timpa jadwal kelas ini)</span>
            </label>
            <button type="submit" name="generate_schedule" value="1" class="rounded-xl bg-indigo-600 hover:bg-indigo-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-gears mr-1.5"></i> Generate Jadwal
            </button>
        </form>
    </div>

    <?php if (!empty($generated_preview)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 overflow-hidden">
        <div class="px-5 py-3.5 border-b border-white/10 flex items-center justify-between">
            <h3 class="text-sm font-bold text-white">Hasil Penyusunan Jadwal (<?= count($generated_preview) ?> Sesi)</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-950/60 text-slate-400 uppercase text-[10px]">
                    <tr>
                        <th class="px-4 py-3">Hari</th>
                        <th class="px-4 py-3">Jam</th>
                        <th class="px-4 py-3">Mata Pelajaran</th>
                        <th class="px-4 py-3">Guru Pengampu</th>
                        <th class="px-4 py-3">Ruang</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5 text-slate-200">
                    <?php foreach ($generated_preview as $row): ?>
                    <tr class="hover:bg-white/5">
                        <td class="px-4 py-2.5 font-semibold text-indigo-300"><?= htmlspecialchars($row['day']) ?></td>
                        <td class="px-4 py-2.5 font-mono"><?= htmlspecialchars($row['start'] . ' - ' . $row['end']) ?></td>
                        <td class="px-4 py-2.5 font-semibold"><?= htmlspecialchars($row['subject']) ?></td>
                        <td class="px-4 py-2.5"><?= htmlspecialchars($row['teacher']) ?></td>
                        <td class="px-4 py-2.5 font-mono text-slate-400"><?= htmlspecialchars($row['room']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
