<?php
/**
 * Kelas Live / Video Conference Terintegrasi (Jitsi / Zoom / GMeet)
 * Manajemen-PHP
 */
require_once __DIR__ . '/../../config/database.php';
requireLogin();

$user_id = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'siswa';
$page_title = __t('live_classes');
$message = '';

// Buat sesi kelas live baru (Guru/Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_live']) && in_array($user_role, ['administrator', 'guru'], true)) {
    if (!validateCsrfToken()) {
        $message = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } else {
        $title = trim($_POST['title'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $class_id = !empty($_POST['class_id']) ? (int)$_POST['class_id'] : null;
        $platform = in_array($_POST['platform'] ?? '', ['jitsi', 'zoom', 'gmeet', 'lainnya'], true) ? $_POST['platform'] : 'jitsi';
        $scheduled_at = $_POST['scheduled_at'] ?? date('Y-m-d H:i:s');
        $duration = max(15, (int)($_POST['duration_minutes'] ?? 60));
        $room_code = 'MJP-' . strtoupper(bin2hex(random_bytes(4)));
        $meeting_url = trim($_POST['meeting_url'] ?? '');
        if ($platform === 'jitsi' && $meeting_url === '') {
            $meeting_url = 'https://meet.jit.si/' . $room_code;
        }

        if ($title !== '' && $subject !== '' && $meeting_url !== '') {
            $stmt = $pdo->prepare("INSERT INTO live_classes (title, subject, class_id, teacher_id, platform, room_code, meeting_url, scheduled_at, duration_minutes, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'live')");
            $stmt->execute([$title, $subject, $class_id, $user_id, $platform, $room_code, $meeting_url, $scheduled_at, $duration]);
            $message = 'Sesi Kelas Live berhasil dibuat!';
        }
    }
}

// Catat kehadiran otomatis saat klik Gabung
if (isset($_GET['join'])) {
    $lcId = (int)$_GET['join'];
    $stmt = $pdo->prepare("SELECT * FROM live_classes WHERE id = ? LIMIT 1");
    $stmt->execute([$lcId]);
    $lc = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($lc) {
        try {
            $pdo->prepare("INSERT IGNORE INTO live_class_attendance (live_class_id, user_id) VALUES (?, ?)")->execute([$lcId, $user_id]);
        } catch (Throwable $e) {}
        header('Location: ' . $lc['meeting_url']);
        exit;
    }
}

$classes = $pdo->query("SELECT id, name FROM classes ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$sessions = $pdo->query("
    SELECT lc.*, u.name AS teacher_name, c.name AS class_name,
           (SELECT COUNT(*) FROM live_class_attendance lca WHERE lca.live_class_id = lc.id) AS attendee_count
    FROM live_classes lc
    LEFT JOIN users u ON lc.teacher_id = u.id
    LEFT JOIN classes c ON lc.class_id = c.id
    ORDER BY lc.scheduled_at DESC LIMIT 30
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">
    <?php if ($message): ?>
        <div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="rounded-3xl border border-white/10 bg-slate-900/70 p-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-extrabold text-white flex items-center gap-2.5">
                <i class="fa-solid fa-video text-rose-400"></i>
                Kelas Live & Video Conference
            </h1>
            <p class="text-xs text-slate-400 mt-1">Pembelajaran tatap muka daring terintegrasi Jitsi Meet, Zoom, & Google Meet dengan pencatatan kehadiran otomatis.</p>
        </div>
    </div>

    <?php if (in_array($user_role, ['administrator', 'guru'], true)): ?>
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <h3 class="text-sm font-bold text-white mb-4">Buat Sesi Kelas Live Baru</h3>
        <form method="POST" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <?= csrfField() ?>
            <input type="text" name="title" required placeholder="Judul Pertemuan (mis. Pembahasan Bab 3)" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="text" name="subject" required placeholder="Mata Pelajaran" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <select name="class_id" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value="">Semua Kelas</option>
                <?php foreach ($classes as $c): ?>
                    <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="platform" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
                <option value="jitsi">Jitsi Meet (Auto-Room Gratis)</option>
                <option value="zoom">Zoom Meeting</option>
                <option value="gmeet">Google Meet</option>
            </select>
            <input type="url" name="meeting_url" placeholder="URL Meeting (kosongkan jika Jitsi Auto)" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <input type="datetime-local" name="scheduled_at" value="<?= date('Y-m-d\TH:i') ?>" class="rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white">
            <button type="submit" name="create_live" value="1" class="sm:col-span-2 lg:col-span-3 rounded-xl bg-rose-600 hover:bg-rose-500 px-5 py-2.5 text-xs font-bold text-white transition cursor-pointer">
                <i class="fa-solid fa-tower-broadcast mr-1.5"></i> Buka Ruang Kelas Live
            </button>
        </form>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
        <?php foreach ($sessions as $s): ?>
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-5 flex flex-col justify-between space-y-4">
            <div>
                <div class="flex items-center justify-between gap-2 mb-2">
                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase bg-rose-500/20 text-rose-300 border border-rose-500/30">
                        <?= htmlspecialchars($s['platform']) ?>
                    </span>
                    <span class="text-[11px] text-slate-400 font-mono"><?= date('d M H:i', strtotime($s['scheduled_at'])) ?></span>
                </div>
                <h4 class="text-sm font-bold text-white"><?= htmlspecialchars($s['title']) ?></h4>
                <p class="text-xs text-slate-400 mt-1"><?= htmlspecialchars($s['subject']) ?> • <?= htmlspecialchars($s['class_name'] ?? 'Semua Kelas') ?></p>
                <p class="text-[11px] text-slate-500 mt-1">Pengajar: <?= htmlspecialchars($s['teacher_name'] ?? '-') ?></p>
            </div>
            <div class="flex items-center justify-between pt-3 border-t border-white/10">
                <span class="text-[11px] text-emerald-400 font-semibold"><i class="fa-solid fa-users mr-1"></i> <?= (int)$s['attendee_count'] ?> Hadir</span>
                <a href="?join=<?= (int)$s['id'] ?>" target="_blank" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-3.5 py-2 text-xs font-bold text-white transition">
                    <i class="fa-solid fa-right-to-bracket mr-1"></i> Gabung
                </a>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (empty($sessions)): ?>
            <div class="col-span-full rounded-2xl border border-white/10 bg-slate-900/40 p-8 text-center text-xs text-slate-400">
                Belum ada sesi Kelas Live yang dijadwalkan.
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
