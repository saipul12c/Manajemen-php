<?php
/**
 * Modul Stock Opname Fisik Koleksi Perpustakaan
 * Fasilitas inventarisasi dan pencocokan fisik koleksi buku di rak perpustakaan menggunakan barcode scanner.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

requireLogin();
requireRole(['staf', 'administrator']);

$user_id   = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'];
$page_title = __t('perpus.so.page_title', 'Stock Opname Koleksi Buku');

$message = "";
$message_type = "";

// -------------------------------------------------------------
// AJAX HANDLERS
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');

    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => __t('perpus.so.err_csrf', 'Token keamanan CSRF tidak valid.')]);
        exit;
    }

    $ajax_action = $_POST['ajax_action'];

    // 1. PINDAI BARCODE / KODE BUKU KE SESI OPNAME AKTIF
    if ($ajax_action === 'scan_book') {
        $opname_id = (int)($_POST['opname_id'] ?? 0);
        $raw_code  = trim($_POST['code'] ?? '');

        if ($opname_id <= 0 || empty($raw_code)) {
            echo json_encode(['success' => false, 'message' => __t('perpus.so.err_params', 'Parameter sesi atau kode barcode tidak lengkap.')]);
            exit;
        }

        // Cek status sesi opname
        $stmt_s = $pdo->prepare("SELECT * FROM library_stock_opname WHERE id = ? AND status = 'berjalan'");
        $stmt_s->execute([$opname_id]);
        $session = $stmt_s->fetch();

        if (!$session) {
            echo json_encode(['success' => false, 'message' => __t('perpus.so.err_session_inactive', 'Sesi stock opname ini tidak aktif atau sudah ditutup.')]);
            exit;
        }

        // Cari buku berdasarkan kode atau ISBN
        $stmt_b = $pdo->prepare("SELECT * FROM library_books WHERE code = ? OR isbn = ? LIMIT 1");
        $stmt_b->execute([$raw_code, $raw_code]);
        $book = $stmt_b->fetch();

        if (!$book) {
            echo json_encode(['success' => false, 'message' => __tf('perpus.so.err_book_notfound', ['code' => $raw_code], "Buku dengan barcode / kode ':code' tidak ditemukan di database.")]);
            exit;
        }

        $book_id = (int)$book['id'];

        // Cek apakah buku sudah pernah dipindai pada sesi ini
        $stmt_chk = $pdo->prepare("SELECT id, scanned_at FROM library_opname_items WHERE opname_id = ? AND book_id = ?");
        $stmt_chk->execute([$opname_id, $book_id]);
        $existing = $stmt_chk->fetch();

        if ($existing) {
            echo json_encode([
                'success' => true,
                'already_scanned' => true,
                'message' => __tf('perpus.so.already_scanned', ['title' => $book['title'], 'time' => date('H:i:s', strtotime($existing['scanned_at']))], "Buku ':title' sudah pernah dipindai sebelumnya pada :time"),
                'book' => [
                    'id' => $book['id'],
                    'code' => $book['code'],
                    'title' => $book['title'],
                    'shelf' => $book['shelf_location'] ?: __t('perpus.so.default_shelf', 'Rak A-1'),
                    'category' => $book['category']
                ]
            ]);
            exit;
        }

        // Insert item pindai baru
        $stmt_ins = $pdo->prepare("
            INSERT INTO library_opname_items 
            (opname_id, book_id, scanned_at, scanned_by, status, notes)
            VALUES (?, ?, NOW(), ?, 'cocok', 'Pindai barcode fisik')
        ");
        $stmt_ins->execute([$opname_id, $book_id, $user_id]);

        // Update counter ringkasan pada library_stock_opname
        $pdo->prepare("
            UPDATE library_stock_opname 
            SET total_scanned = total_scanned + 1, total_matched = total_matched + 1 
            WHERE id = ?
        ")->execute([$opname_id]);

        // Ambil counter terbaru
        $stmt_cnt = $pdo->prepare("
            SELECT COUNT(*) as scanned_cnt,
                   (SELECT COUNT(*) FROM library_books) as total_books
            FROM library_opname_items 
            WHERE opname_id = ?
        ");
        $stmt_cnt->execute([$opname_id]);
        $cnt_res = $stmt_cnt->fetch();

        echo json_encode([
            'success' => true,
            'already_scanned' => false,
            'message' => __tf('perpus.so.scan_success', ['title' => $book['title']], 'Buku berhasil dicocokkan: :title'),
            'book' => [
                'id' => $book['id'],
                'code' => $book['code'],
                'title' => $book['title'],
                'shelf' => $book['shelf_location'] ?: __t('perpus.so.default_shelf', 'Rak A-1'),
                'category' => $book['category'],
                'scanned_time' => date('H:i:s')
            ],
            'stats' => [
                'scanned' => (int)$cnt_res['scanned_cnt'],
                'total' => (int)$cnt_res['total_books'],
                'missing' => max(0, (int)$cnt_res['total_books'] - (int)$cnt_res['scanned_cnt'])
            ]
        ]);
        exit;
    }
}

// -------------------------------------------------------------
// STANDARD FORM SUBMITS (POST)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.so.err_csrf_generic', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $action = $_POST['action'];

        // 1. BUKA SESI STOCK OPNAME BARU
        if ($action === 'create_session') {
            $title = trim($_POST['title'] ?? __t('perpus.so.default_session_title', 'Stock Opname Semester'));
            $notes = trim($_POST['notes'] ?? '');
            $code  = 'SO-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            // Hitung total buku terdaftar saat ini
            $total_expected = (int)$pdo->query("SELECT COUNT(*) FROM library_books")->fetchColumn();

            $stmt_ins = $pdo->prepare("
                INSERT INTO library_stock_opname 
                (opname_code, title, status, started_by, total_expected, notes)
                VALUES (?, ?, 'berjalan', ?, ?, ?)
            ");
            $stmt_ins->execute([$code, $title, $user_id, $total_expected, $notes]);

            $new_id = (int)$pdo->lastInsertId();
            logActivity($pdo, 'CREATE_STOCK_OPNAME', "Membuka sesi stock opname baru: $code ($title)");

            header("Location: stock_opname.php?opname_id=$new_id&created=1");
            exit;
        }

        // 2. SELESAIKAN & KUNCI SESI STOCK OPNAME
        if ($action === 'finish_session') {
            $opname_id = (int)($_POST['opname_id'] ?? 0);
            
            // Hitung statistik final
            $total_expected = (int)$pdo->query("SELECT COUNT(*) FROM library_books")->fetchColumn();
            $stmt_sc = $pdo->prepare("SELECT COUNT(*) FROM library_opname_items WHERE opname_id = ?");
            $stmt_sc->execute([$opname_id]);
            $total_scanned = (int)$stmt_sc->fetchColumn();
            $total_missing = max(0, $total_expected - $total_scanned);

            $stmt_up = $pdo->prepare("
                UPDATE library_stock_opname 
                SET status = 'selesai', completed_at = NOW(),
                    total_expected = ?, total_scanned = ?, total_matched = ?, total_missing = ?
                WHERE id = ?
            ");
            $stmt_up->execute([$total_expected, $total_scanned, $total_scanned, $total_missing, $opname_id]);

            logActivity($pdo, 'FINISH_STOCK_OPNAME', "Menyelesaikan sesi stock opname ID #$opname_id. Terpindai: $total_scanned, Hilang: $total_missing");
            $message = __t('perpus.so.msg_finished', 'Sesi Stock Opname berhasil diselesaikan dan dikunci. Laporan akhir siap dicetak!');
            $message_type = "success";
        }
    }
}

// Ambil daftar seluruh sesi stock opname
$all_sessions = $pdo->query("
    SELECT so.*, u.name as starter_name 
    FROM library_stock_opname so 
    JOIN users u ON so.started_by = u.id 
    ORDER BY (so.status = 'berjalan') DESC, so.id DESC
")->fetchAll();

// Tentukan sesi yang sedang aktif dilihat
$active_session = null;
$selected_session_id = isset($_GET['opname_id']) ? (int)$_GET['opname_id'] : 0;

if ($selected_session_id > 0) {
    foreach ($all_sessions as $s) {
        if ((int)$s['id'] === $selected_session_id) {
            $active_session = $s;
            break;
        }
    }
} elseif (!empty($all_sessions)) {
    // Default ambil sesi pertama (terutama yang sedang berjalan)
    $active_session = $all_sessions[0];
}

// Jika ada sesi yang aktif, ambil detail item yang telah dipindai
$scanned_items = [];
$missing_books = [];
$stats = [
    'expected' => 0,
    'scanned' => 0,
    'missing' => 0,
    'percent' => 0
];

if ($active_session) {
    $sess_id = (int)$active_session['id'];

    // Ambil item yang sudah dipindai
    $stmt_items = $pdo->prepare("
        SELECT oi.*, b.code as book_code, b.title as book_title, b.shelf_location, b.category, u.name as scanner_name
        FROM library_opname_items oi
        JOIN library_books b ON oi.book_id = b.id
        JOIN users u ON oi.scanned_by = u.id
        WHERE oi.opname_id = ?
        ORDER BY oi.id DESC
        LIMIT 100
    ");
    $stmt_items->execute([$sess_id]);
    $scanned_items = $stmt_items->fetchAll();

    // Hitung total data
    $total_books = (int)$pdo->query("SELECT COUNT(*) FROM library_books")->fetchColumn();
    $stmt_c = $pdo->prepare("SELECT COUNT(*) FROM library_opname_items WHERE opname_id = ?");
    $stmt_c->execute([$sess_id]);
    $total_scanned = (int)$stmt_c->fetchColumn();

    $stats['expected'] = $total_books;
    $stats['scanned']  = $total_scanned;
    $stats['missing']  = max(0, $total_books - $total_scanned);
    $stats['percent']  = ($total_books > 0) ? min(100, round(($total_scanned / $total_books) * 100, 1)) : 0;

    // Ambil daftar buku yang belum terpindai (Missing items)
    $stmt_miss = $pdo->prepare("
        SELECT b.id, b.code, b.title, b.author, b.shelf_location, b.stock_available, b.category
        FROM library_books b
        WHERE b.id NOT IN (
            SELECT book_id FROM library_opname_items WHERE opname_id = ?
        )
        ORDER BY b.shelf_location ASC, b.title ASC
        LIMIT 100
    ");
    $stmt_miss->execute([$sess_id]);
    $missing_books = $stmt_miss->fetchAll();
}

include __DIR__ . "/../includes/header.php";
?>

<!-- HTML5-QRCode Library untuk Scanner Kamera Perangkat -->
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>

<style>
@media print {
    body * {
        visibility: hidden;
    }
    #printReportArea, #printReportArea * {
        visibility: visible;
    }
    #printReportArea {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
        margin: 0;
        padding: 10mm;
        background: white !important;
        color: black !important;
    }
    .no-print {
        display: none !important;
    }
}
</style>

<div class="space-y-6">

    <!-- Sub Navigasi Modul Perpustakaan -->
    <div class="no-print">
        <?php include __DIR__ . "/_nav.php"; ?>
    </div>

    <!-- Header Section -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 no-print">
        <div>
            <div class="inline-flex items-center gap-2 rounded-full border border-teal-500/20 bg-teal-500/10 px-3 py-1 text-xs font-semibold text-teal-400 mb-2">
                <i class="fa-solid fa-boxes-stacked"></i> <?= htmlspecialchars(__t('perpus.so.badge', 'Inventarisasi Fisik Koleksi')) ?>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white"><?= htmlspecialchars(__t('perpus.so.heading', 'Stock Opname Perpustakaan')) ?></h1>
            <p class="text-sm text-slate-400 mt-1">
                <?= htmlspecialchars(__t('perpus.so.subtitle', 'Pindai cepat barcode koleksi buku di rak untuk audit ketersediaan fisik dan rekonsiliasi data inventaris.')) ?>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <?php if ($active_session): ?>
                <button onclick="window.print()" 
                        class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs sm:text-sm font-semibold text-slate-200 transition flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-print"></i> <?= htmlspecialchars(__t('perpus.so.print_report', 'Cetak Laporan')) ?>
                </button>
            <?php endif; ?>
            <button onclick="document.getElementById('modalNewSession').classList.remove('hidden')" 
                    class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2 text-xs sm:text-sm font-bold text-white shadow-lg shadow-teal-600/20 transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('perpus.so.new_session', 'Sesi Opname Baru')) ?>
            </button>
        </div>
    </div>

    <!-- Alert Notifikasi -->
    <?php if (!empty($message)): ?>
        <div class="rounded-2xl border p-4 text-sm flex items-center justify-between no-print <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-lg"></i>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-xs font-bold opacity-70 hover:opacity-100 p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    <?php endif; ?>

    <?php if (!$active_session): ?>
        <!-- State jika belum ada sesi sama sekali -->
        <div class="rounded-3xl border border-white/10 bg-slate-900/50 p-12 text-center text-slate-400 no-print">
            <i class="fa-solid fa-boxes-stacked text-5xl text-slate-600 mb-4 block"></i>
            <h3 class="text-lg font-bold text-white"><?= htmlspecialchars(__t('perpus.so.no_session_title', 'Belum Ada Sesi Stock Opname')) ?></h3>
            <p class="text-xs sm:text-sm text-slate-400 max-w-md mx-auto mt-2 mb-6">
                <?= htmlspecialchars(__t('perpus.so.no_session_desc', 'Mulai sesi stock opname baru untuk mencocokkan koleksi buku fisik di perpustakaan dengan data sistem secara real-time.')) ?>
            </p>
            <button onclick="document.getElementById('modalNewSession').classList.remove('hidden')" 
                    class="rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2.5 text-sm font-bold text-white shadow-lg shadow-teal-600/20 transition cursor-pointer">
                <i class="fa-solid fa-plus mr-1"></i> <?= htmlspecialchars(__t('perpus.so.open_first', 'Buka Sesi Pertama Sekarang')) ?>
            </button>
        </div>
    <?php else: ?>

        <!-- Panel Navigasi & Info Sesi Terpilih -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur no-print">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <form method="GET" action="stock_opname.php" class="flex items-center gap-2">
                        <label class="text-xs font-semibold text-slate-400 whitespace-nowrap"><?= htmlspecialchars(__t('perpus.so.select_session', 'Pilih Sesi:')) ?></label>
                        <select name="opname_id" onchange="this.form.submit()" 
                                class="rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-white focus:border-teal-500 focus:outline-none">
                            <?php foreach ($all_sessions as $s): ?>
                                <option value="<?= $s['id'] ?>" <?= ((int)$s['id'] === (int)$active_session['id']) ? 'selected' : '' ?>>
                                    [<?= strtoupper($s['status']) ?>] <?= htmlspecialchars($s['opname_code']) ?> - <?= htmlspecialchars($s['title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <span class="rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase <?= $active_session['status'] === 'berjalan' ? 'bg-amber-500/10 text-amber-400 border border-amber-500/20' : 'bg-emerald-500/10 text-emerald-400 border border-emerald-500/20' ?>">
                        <?= htmlspecialchars($active_session['status'] === 'berjalan' ? __t('perpus.so.status_running', 'Sedang Berjalan') : __t('perpus.so.status_finished', 'Selesai & Terkunci')) ?>
                    </span>
                </div>

                <?php if ($active_session['status'] === 'berjalan'): ?>
                    <form method="POST" action="stock_opname.php" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('perpus.so.confirm_finish', 'Apakah Anda yakin ingin menyelesaikan dan mengunci sesi stock opname ini? Rekonsiliasi data akan difinalkan.')), ENT_QUOTES, 'UTF-8') ?>);">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="finish_session">
                        <input type="hidden" name="opname_id" value="<?= $active_session['id'] ?>">
                        <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-500 px-4 py-2 text-xs font-bold text-white transition cursor-pointer flex items-center gap-2">
                            <i class="fa-solid fa-lock"></i> <?= htmlspecialchars(__t('perpus.so.lock_finish', 'Kunci & Selesaikan Sesi')) ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- KPI Metric Cards Real-Time -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 no-print">
            <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4">
                <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars(__t('perpus.so.kpi_expected', 'Total Koleksi Terdaftar')) ?></span>
                <p class="text-2xl font-black text-white mt-1"><?= number_format($stats['expected']) ?></p>
                <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('perpus.so.kpi_expected_sub', 'Buku di database')) ?></span>
            </div>

            <div class="rounded-2xl border border-teal-500/20 bg-teal-500/5 p-4">
                <span class="text-xs font-semibold text-teal-400"><?= htmlspecialchars(__t('perpus.so.kpi_scanned', 'Total Terpindai (Fisik Ada)')) ?></span>
                <p id="statScanned" class="text-2xl font-black text-teal-300 mt-1"><?= number_format($stats['scanned']) ?></p>
                <span class="text-[11px] text-teal-400/70"><?= htmlspecialchars(__t('perpus.so.kpi_scanned_sub', 'Tercocokkan di rak')) ?></span>
            </div>

            <div class="rounded-2xl border <?= $stats['missing'] > 0 ? 'border-rose-500/30 bg-rose-500/5' : 'border-white/10 bg-slate-900/50' ?> p-4">
                <span class="text-xs font-semibold <?= $stats['missing'] > 0 ? 'text-rose-400' : 'text-slate-400' ?>"><?= htmlspecialchars(__t('perpus.so.kpi_missing', 'Belum Terpindai / Selisih')) ?></span>
                <p id="statMissing" class="text-2xl font-black <?= $stats['missing'] > 0 ? 'text-rose-400' : 'text-white' ?> mt-1"><?= number_format($stats['missing']) ?></p>
                <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('perpus.so.kpi_missing_sub', 'Perlu pengecekan rak')) ?></span>
            </div>

            <div class="rounded-2xl border border-blue-500/20 bg-blue-500/5 p-4">
                <span class="text-xs font-semibold text-blue-400"><?= htmlspecialchars(__t('perpus.so.kpi_progress', 'Progres Inventarisasi')) ?></span>
                <p id="statPercent" class="text-2xl font-black text-blue-300 mt-1"><?= $stats['percent'] ?>%</p>
                <!-- Mini Progress Bar -->
                <div class="w-full bg-slate-800 rounded-full h-1.5 mt-2 overflow-hidden">
                    <div id="statProgressBar" class="bg-blue-500 h-1.5 rounded-full transition-all duration-300" style="width: <?= $stats['percent'] ?>%"></div>
                </div>
            </div>
        </div>

        <?php if ($active_session['status'] === 'berjalan'): ?>
            <!-- Area Input Scanner Cepat (Hardware Reader & Kamera) -->
            <div class="rounded-3xl border border-teal-500/30 bg-gradient-to-br from-slate-900 via-slate-950 to-teal-950/40 p-6 shadow-xl no-print">
                <div class="flex flex-col md:flex-row items-center gap-6">
                    <!-- Kolom Input Teks Barcode (Auto-Focus untuk Barcode Gun USB) -->
                    <div class="flex-1 w-full space-y-3">
                        <div class="flex items-center justify-between">
                            <label class="text-sm font-bold text-white flex items-center gap-2">
                                <i class="fa-solid fa-barcode text-teal-400"></i> <?= htmlspecialchars(__t('perpus.so.scan_title', 'Pindai Barcode / Ketik Kode Buku')) ?>
                            </label>
                            <span class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('perpus.so.scan_hint', 'Arahkan scanner gun atau ketik lalu tekan')) ?> <strong>Enter</strong></span>
                        </div>

                        <form id="barcodeScanForm" class="relative flex items-center">
                            <input type="text" id="barcodeInput" autofocus autocomplete="off"
                                   placeholder="<?= htmlspecialchars(__t('perpus.so.scan_placeholder', 'Arahkan barcode scanner gun ke stiker buku (contoh: BK-001)...'), ENT_QUOTES, 'UTF-8') ?>"
                                   class="w-full rounded-2xl border-2 border-teal-500/50 bg-slate-950 px-5 py-3.5 text-base sm:text-lg font-mono text-white placeholder-slate-500 focus:border-teal-400 focus:outline-none focus:ring-4 focus:ring-teal-500/20 transition pr-28">
                            <button type="submit" 
                                    class="absolute right-2 rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2.5 text-xs sm:text-sm font-bold text-white transition shadow-md cursor-pointer flex items-center gap-1.5">
                                <i class="fa-solid fa-check"></i> <?= htmlspecialchars(__t('perpus.so.scan_submit', 'Cocokkan')) ?>
                            </button>
                        </form>

                        <div id="scanFeedback" class="hidden rounded-xl border p-3 text-xs flex items-center gap-2.5 transition"></div>
                    </div>

                    <!-- Kolom Tombol Scanner Kamera Perangkat -->
                    <div class="w-full md:w-auto flex-shrink-0 flex flex-col items-center justify-center border-t md:border-t-0 md:border-l border-white/10 pt-4 md:pt-0 md:pl-6">
                        <button type="button" id="btnToggleCamera" onclick="toggleCameraScanner()"
                                class="rounded-2xl border border-white/10 bg-white/5 hover:bg-white/10 px-5 py-3 text-xs sm:text-sm font-semibold text-slate-200 transition flex items-center gap-2 cursor-pointer whitespace-nowrap">
                            <i class="fa-solid fa-camera text-teal-400"></i> <?= htmlspecialchars(__t('perpus.so.open_camera', 'Buka Kamera Scanner')) ?>
                        </button>
                        <span class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('perpus.so.camera_hint', 'Gunakan kamera smartphone / webcam')) ?></span>
                    </div>
                </div>

                <!-- Container Video Scanner Kamera (Hidden by default) -->
                <div id="cameraScannerContainer" class="hidden mt-6 pt-6 border-t border-white/10 flex flex-col items-center">
                    <div id="reader" class="w-full max-w-sm rounded-2xl overflow-hidden border border-white/10 bg-black"></div>
                    <button type="button" onclick="stopCameraScanner()" class="mt-3 text-xs text-rose-400 hover:text-rose-300 font-semibold cursor-pointer">
                        <i class="fa-solid fa-circle-stop mr-1"></i> <?= htmlspecialchars(__t('perpus.so.close_camera', 'Tutup Kamera Scanner')) ?>
                    </button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Tab & Tabel Data Hasil Stock Opname -->
        <div class="space-y-4 no-print">
            <div class="flex items-center justify-between border-b border-white/10 pb-2">
                <div class="flex items-center gap-2">
                    <button id="tabScannedBtn" onclick="switchOpnameTab('scanned')" class="px-4 py-2 text-xs sm:text-sm font-bold rounded-xl bg-teal-500/20 text-teal-300 border border-teal-500/40 transition">
                        <i class="fa-solid fa-circle-check mr-1 text-teal-400"></i> <?= htmlspecialchars(__t('perpus.so.tab_scanned', 'Buku Terpindai')) ?> (<?= count($scanned_items) ?>)
                    </button>
                    <button id="tabMissingBtn" onclick="switchOpnameTab('missing')" class="px-4 py-2 text-xs sm:text-sm font-bold rounded-xl text-slate-400 hover:text-slate-200 border border-transparent transition">
                        <i class="fa-solid fa-triangle-exclamation mr-1 text-rose-400"></i> <?= htmlspecialchars(__t('perpus.so.tab_missing', 'Belum Terpindai')) ?> (<?= count($missing_books) ?>)
                    </button>
                </div>
            </div>

            <!-- Tabel Buku Terpindai (Matched) -->
            <div id="panelScanned" class="rounded-3xl border border-white/10 bg-slate-900/50 backdrop-blur overflow-hidden shadow-xl">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs sm:text-sm">
                        <thead class="border-b border-white/10 bg-white/5 text-slate-300 font-bold uppercase text-[11px] tracking-wider">
                            <tr>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_book_code', 'Kode Buku')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_book_title', 'Judul Buku')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_category', 'Kategori')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_shelf', 'Lokasi Rak')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_scan_time', 'Waktu Pindai')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_officer', 'Petugas')) ?></th>
                                <th class="px-4 py-3 text-center"><?= htmlspecialchars(__t('perpus.so.th_status', 'Status')) ?></th>
                            </tr>
                        </thead>
                        <tbody id="scannedTableBody" class="divide-y divide-white/5 text-slate-200">
                            <?php if (empty($scanned_items)): ?>
                                <tr id="emptyScannedRow">
                                    <td colspan="7" class="px-6 py-10 text-center text-slate-400">
                                        <?= htmlspecialchars(__t('perpus.so.empty_scanned', 'Belum ada buku yang dipindai pada sesi ini. Mulai dengan mengarahkan scanner ke barcode buku.')) ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($scanned_items as $item): ?>
                                    <tr class="hover:bg-white/5 transition">
                                        <td class="px-4 py-3 font-mono font-bold text-teal-300"><?= htmlspecialchars($item['book_code']) ?></td>
                                        <td class="px-4 py-3 font-bold text-white"><?= htmlspecialchars($item['book_title']) ?></td>
                                        <td class="px-4 py-3 text-slate-400"><?= htmlspecialchars($item['category']) ?></td>
                                        <td class="px-4 py-3 text-slate-300">
                                            <span class="inline-flex items-center gap-1 rounded bg-slate-800 px-2 py-0.5 text-xs text-blue-300 border border-white/5">
                                                <i class="fa-solid fa-location-dot text-[10px]"></i> <?= htmlspecialchars($item['shelf_location'] ?: __t('perpus.so.default_shelf', 'Rak A-1')) ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-slate-400 font-mono text-xs"><?= date('d/m/Y H:i:s', strtotime($item['scanned_at'])) ?></td>
                                        <td class="px-4 py-3 text-slate-300"><?= htmlspecialchars($item['scanner_name']) ?></td>
                                        <td class="px-4 py-3 text-center">
                                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/10 border border-emerald-500/30 px-2.5 py-0.5 text-[10px] font-bold text-emerald-400">
                                                <i class="fa-solid fa-check text-[9px]"></i> <?= htmlspecialchars(__t('perpus.so.badge_match', 'Cocok')) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tabel Buku Belum Terpindai (Missing / Selisih) -->
            <div id="panelMissing" class="hidden rounded-3xl border border-white/10 bg-slate-900/50 backdrop-blur overflow-hidden shadow-xl">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs sm:text-sm">
                        <thead class="border-b border-white/10 bg-white/5 text-slate-300 font-bold uppercase text-[11px] tracking-wider">
                            <tr>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_book_code', 'Kode Buku')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_book_title', 'Judul Buku')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_author', 'Penulis')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_category', 'Kategori')) ?></th>
                                <th class="px-4 py-3"><?= htmlspecialchars(__t('perpus.so.th_shelf', 'Lokasi Rak')) ?></th>
                                <th class="px-4 py-3 text-center"><?= htmlspecialchars(__t('perpus.so.th_system_stock', 'Stok Sistem')) ?></th>
                                <th class="px-4 py-3 text-center"><?= htmlspecialchars(__t('perpus.so.th_audit_status', 'Status Audit')) ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-white/5 text-slate-200">
                            <?php if (empty($missing_books)): ?>
                                <tr>
                                    <td colspan="7" class="px-6 py-10 text-center text-emerald-400 font-bold">
                                        <i class="fa-solid fa-circle-check text-2xl block mb-2"></i>
                                        <?= htmlspecialchars(__t('perpus.so.missing_all_ok', 'Luar biasa! Seluruh koleksi buku perpustakaan telah cocok 100% dan tidak ada selisih.')) ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($missing_books as $mb): ?>
                                    <tr class="hover:bg-white/5 transition bg-rose-950/5">
                                        <td class="px-4 py-3 font-mono text-slate-300"><?= htmlspecialchars($mb['code']) ?></td>
                                        <td class="px-4 py-3 font-bold text-white"><?= htmlspecialchars($mb['title']) ?></td>
                                        <td class="px-4 py-3 text-slate-400"><?= htmlspecialchars($mb['author']) ?></td>
                                        <td class="px-4 py-3 text-slate-400"><?= htmlspecialchars($mb['category']) ?></td>
                                        <td class="px-4 py-3 text-slate-300">
                                            <span class="inline-flex items-center gap-1 rounded bg-slate-800 px-2 py-0.5 text-xs text-amber-300 border border-white/5">
                                                <?= htmlspecialchars($mb['shelf_location'] ?: __t('perpus.so.default_shelf', 'Rak A-1')) ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-center font-bold text-white"><?= $mb['stock_available'] ?></td>
                                        <td class="px-4 py-3 text-center">
                                            <span class="inline-flex items-center gap-1 rounded-full bg-rose-500/10 border border-rose-500/30 px-2.5 py-0.5 text-[10px] font-bold text-rose-400">
                                                <i class="fa-solid fa-clock text-[9px]"></i> <?= htmlspecialchars(__t('perpus.so.badge_not_scanned', 'Belum Terpindai')) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- AREA CETAK LAPORAN RESMI (PRINT ONLY) -->
        <div id="printReportArea" class="hidden">
            <div style="text-align: center; border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 15px;">
                <h2 style="font-size: 18px; font-weight: bold; margin: 0; text-transform: uppercase;"><?= htmlspecialchars(__t('perpus.so.report_title', 'LAPORAN HASIL STOCK OPNAME KOLEKSI BUKU')) ?></h2>
                <h3 style="font-size: 14px; font-weight: bold; margin: 4px 0;"><?= htmlspecialchars(getSetting($pdo, 'school_name', 'PERPUSTAKAAN SEKOLAH')) ?></h3>
                <p style="font-size: 11px; margin: 0; color: #555;"><?= htmlspecialchars(__t('perpus.so.report_code', 'Kode Sesi:')) ?> <?= htmlspecialchars($active_session['opname_code']) ?> | <?= htmlspecialchars(__t('perpus.so.report_date', 'Tanggal:')) ?> <?= date('d F Y', strtotime($active_session['created_at'])) ?></p>
            </div>

            <table style="width: 100%; border-collapse: collapse; margin-bottom: 15px; font-size: 11px;">
                <tr>
                    <td style="width: 25%; padding: 4px; border: 1px solid #ccc; font-weight: bold;"><?= htmlspecialchars(__t('perpus.so.report_audit_title', 'Judul Audit:')) ?></td>
                    <td style="padding: 4px; border: 1px solid #ccc;"><?= htmlspecialchars($active_session['title']) ?></td>
                    <td style="width: 25%; padding: 4px; border: 1px solid #ccc; font-weight: bold;"><?= htmlspecialchars(__t('perpus.so.report_session_status', 'Status Sesi:')) ?></td>
                    <td style="padding: 4px; border: 1px solid #ccc; text-transform: uppercase; font-weight: bold;"><?= $active_session['status'] ?></td>
                </tr>
                <tr>
                    <td style="padding: 4px; border: 1px solid #ccc; font-weight: bold;"><?= htmlspecialchars(__t('perpus.so.report_total_system', 'Total Koleksi Sistem:')) ?></td>
                    <td style="padding: 4px; border: 1px solid #ccc;"><?= htmlspecialchars(__tf('perpus.so.book_count', ['count' => $stats['expected']], ':count Buku')) ?></td>
                    <td style="padding: 4px; border: 1px solid #ccc; font-weight: bold;"><?= htmlspecialchars(__t('perpus.so.report_found', 'Fisik Ditemukan (Cocok):')) ?></td>
                    <td style="padding: 4px; border: 1px solid #ccc; font-weight: bold; color: green;"><?= htmlspecialchars(__tf('perpus.so.book_count', ['count' => $stats['scanned']], ':count Buku')) ?> (<?= $stats['percent'] ?>%)</td>
                </tr>
                <tr>
                    <td style="padding: 4px; border: 1px solid #ccc; font-weight: bold;"><?= htmlspecialchars(__t('perpus.so.report_missing', 'Selisih Belum Ditemukan:')) ?></td>
                    <td colspan="3" style="padding: 4px; border: 1px solid #ccc; font-weight: bold; color: red;"><?= htmlspecialchars(__tf('perpus.so.book_count', ['count' => $stats['missing']], ':count Buku')) ?></td>
                </tr>
            </table>

            <h4 style="font-size: 12px; margin: 10px 0 5px 0;"><?= htmlspecialchars(__t('perpus.so.report_missing_heading', 'Daftar Koleksi Belum Terpindai (Audit Selisih Rak):')) ?></h4>
            <table style="width: 100%; border-collapse: collapse; font-size: 10px;">
                <thead>
                    <tr style="background: #f1f5f9;">
                        <th style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.th_no', 'No')) ?></th>
                        <th style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.th_code', 'Kode')) ?></th>
                        <th style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.th_book_title', 'Judul Buku')) ?></th>
                        <th style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.th_author', 'Penulis')) ?></th>
                        <th style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.th_registered_shelf', 'Rak Terdaftar')) ?></th>
                        <th style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.th_note', 'Keterangan')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($missing_books)): ?>
                        <tr>
                            <td colspan="6" style="border: 1px solid #999; padding: 8px; text-align: center;"><?= htmlspecialchars(__t('perpus.so.report_all_complete', 'Seluruh koleksi lengkap 100% di rak fisik.')) ?></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($missing_books as $idx => $mb): ?>
                            <tr>
                                <td style="border: 1px solid #999; padding: 4px; text-align: center;"><?= $idx + 1 ?></td>
                                <td style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars($mb['code']) ?></td>
                                <td style="border: 1px solid #999; padding: 4px; font-weight: bold;"><?= htmlspecialchars($mb['title']) ?></td>
                                <td style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars($mb['author']) ?></td>
                                <td style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars($mb['shelf_location'] ?: __t('perpus.so.default_shelf', 'Rak A-1')) ?></td>
                                <td style="border: 1px solid #999; padding: 4px;"><?= htmlspecialchars(__t('perpus.so.report_need_investigation', 'Perlu investigasi')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <div style="margin-top: 30px; display: flex; justify-content: space-between; font-size: 11px;">
                <div style="width: 200px; text-align: center;">
                    <p><?= htmlspecialchars(__t('perpus.so.signature_knowing', 'Mengetahui,')) ?><br><?= htmlspecialchars(__t('perpus.so.signature_principal', 'Kepala Sekolah')) ?></p>
                    <br><br><br>
                    <p><strong>( ..................................... )</strong></p>
                </div>
                <div style="width: 200px; text-align: center;">
                    <p><?= htmlspecialchars(__t('perpus.so.signature_officer', 'Petugas Inventaris Pustaka,')) ?></p>
                    <br><br><br>
                    <p><strong>( <?= htmlspecialchars($_SESSION['user_name'] ?? __t('perpus.so.officer_fallback', 'Petugas Perpustakaan')) ?> )</strong></p>
                </div>
            </div>
        </div>

    <?php endif; ?>

</div>

<!-- MODAL BUKA SESI STOCK OPNAME BARU -->
<div id="modalNewSession" class="fixed inset-0 z-50 hidden bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto no-print">
    <div class="relative w-full max-w-md rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl text-slate-100">
        <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-6">
            <div>
                <h3 class="text-xl font-bold text-white"><?= htmlspecialchars(__t('perpus.so.modal_title', 'Buka Sesi Stock Opname')) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('perpus.so.modal_subtitle', 'Inventarisasi Fisik Koleksi Buku')) ?></p>
            </div>
            <button onclick="document.getElementById('modalNewSession').classList.add('hidden')" class="rounded-lg p-1 text-slate-400 hover:text-white transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="stock_opname.php" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_session">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('perpus.so.form_title', 'Judul Sesi Audit *')) ?></label>
                <input type="text" name="title" required value="<?= htmlspecialchars(__t('perpus.so.form_title_default', 'Stock Opname Periode')) ?> <?= date('F Y') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1.5"><?= htmlspecialchars(__t('perpus.so.form_notes', 'Catatan / Lingkup Audit (Opsional)')) ?></label>
                <textarea name="notes" rows="3" placeholder="<?= htmlspecialchars(__t('perpus.so.form_notes_placeholder', 'Contoh: Audit seluruh koleksi Rak Sains & Teknologi...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition"></textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="document.getElementById('modalNewSession').classList.add('hidden')" 
                        class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <?= htmlspecialchars(__t('perpus.so.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-5 py-2 text-xs font-bold text-white shadow-lg shadow-teal-600/20 transition cursor-pointer flex items-center gap-2">
                    <i class="fa-solid fa-play"></i> <?= htmlspecialchars(__t('perpus.so.start_session', 'Mulai Sesi Sekarang')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const activeSessionId = <?= json_encode($active_session['id'] ?? 0) ?>;
const csrfToken = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;
const i18nSo = {
    scanning: <?= json_encode(__t('perpus.so.js_scanning', 'Mencocokkan barcode')) ?>,
    location: <?= json_encode(__t('perpus.so.js_location', 'Lokasi:')) ?>,
    you: <?= json_encode(__t('perpus.so.js_you', 'Anda')) ?>,
    match: <?= json_encode(__t('perpus.so.badge_match', 'Cocok')) ?>,
    serverError: <?= json_encode(__t('perpus.so.js_server_error', 'Terjadi kesalahan komunikasi server.')) ?>,
    cameraError: <?= json_encode(__t('perpus.so.js_camera_error', 'Tidak dapat mengakses kamera:')) ?>
};
let html5QrCode = null;

// Audio Beep Feedback untuk Scanner
const audioSuccess = new Audio("data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQoGAACBhYqFbF1fdJivrJBhNjVgodDbqWE1PGWh1OGuYTI6ZaTU361hNTlko9Teq2E1OWSj1OCsYTQ6ZaPU3qthNTllpNTfrWE1OWWk1OCtYTQ6ZaPU3qthNTllpNTfrWE0OmWk1OCtYTM5");

function playBeep() {
    try {
        audioSuccess.currentTime = 0;
        audioSuccess.play().catch(e => {});
    } catch(e){}
}

// Tab Switching
function switchOpnameTab(tab) {
    const btnScanned = document.getElementById('tabScannedBtn');
    const btnMissing = document.getElementById('tabMissingBtn');
    const panelScanned = document.getElementById('panelScanned');
    const panelMissing = document.getElementById('panelMissing');

    if (tab === 'scanned') {
        btnScanned.className = "px-4 py-2 text-xs sm:text-sm font-bold rounded-xl bg-teal-500/20 text-teal-300 border border-teal-500/40 transition";
        btnMissing.className = "px-4 py-2 text-xs sm:text-sm font-bold rounded-xl text-slate-400 hover:text-slate-200 border border-transparent transition";
        panelScanned.classList.remove('hidden');
        panelMissing.classList.add('hidden');
    } else {
        btnMissing.className = "px-4 py-2 text-xs sm:text-sm font-bold rounded-xl bg-rose-500/20 text-rose-300 border border-rose-500/40 transition";
        btnScanned.className = "px-4 py-2 text-xs sm:text-sm font-bold rounded-xl text-slate-400 hover:text-slate-200 border border-transparent transition";
        panelMissing.classList.remove('hidden');
        panelScanned.classList.add('hidden');
    }
}

// Submit Barcode Scanner Form
const barcodeForm = document.getElementById('barcodeScanForm');
if (barcodeForm) {
    barcodeForm.addEventListener('submit', function(e) {
        e.preventDefault();
        const input = document.getElementById('barcodeInput');
        const code = input.value.trim();
        if (!code) return;
        processScanCode(code);
        input.value = '';
    });
}

function processScanCode(code) {
    if (!activeSessionId) return;

    const feedback = document.getElementById('scanFeedback');
    feedback.className = "rounded-xl border border-blue-500/30 bg-blue-500/10 text-blue-300 p-3 text-xs flex items-center gap-2.5 transition";
    const escCode = String(code ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    feedback.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> ${i18nSo.scanning} "${escCode}"...`;
    feedback.classList.remove('hidden');

    const formData = new FormData();
    formData.append('ajax_action', 'scan_book');
    formData.append('opname_id', activeSessionId);
    formData.append('code', code);
    formData.append('csrf_token', csrfToken);

    fetch('stock_opname.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            feedback.className = "rounded-xl border border-rose-500/30 bg-rose-500/10 text-rose-300 p-3 text-xs flex items-center gap-2.5 transition";
            feedback.innerHTML = `<i class="fa-solid fa-triangle-exclamation text-rose-400"></i> ${data.message}`;
        } else if (data.already_scanned) {
            feedback.className = "rounded-xl border border-amber-500/30 bg-amber-500/10 text-amber-300 p-3 text-xs flex items-center gap-2.5 transition";
            feedback.innerHTML = `<i class="fa-solid fa-circle-info text-amber-400"></i> ${data.message}`;
            playBeep();
        } else {
            feedback.className = "rounded-xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-300 p-3 text-xs flex items-center gap-2.5 transition";
            feedback.innerHTML = `<i class="fa-solid fa-circle-check text-emerald-400"></i> <strong>${data.book.code}</strong> - ${data.book.title} (${i18nSo.location} ${data.book.shelf})`;
            playBeep();

            // Perbarui Metric Counter
            if (data.stats) {
                document.getElementById('statScanned').textContent = data.stats.scanned;
                document.getElementById('statMissing').textContent = data.stats.missing;
                const p = (data.stats.total > 0) ? Math.min(100, Math.round((data.stats.scanned / data.stats.total) * 100)) : 0;
                document.getElementById('statPercent').textContent = p + '%';
                document.getElementById('statProgressBar').style.width = p + '%';
            }

            // Tambahkan baris baru ke tabel scanned
            const tbody = document.getElementById('scannedTableBody');
            const emptyRow = document.getElementById('emptyScannedRow');
            if (emptyRow) emptyRow.remove();

            const tr = document.createElement('tr');
            tr.className = "hover:bg-white/5 transition bg-emerald-950/10";
            tr.innerHTML = `
                <td class="px-4 py-3 font-mono font-bold text-teal-300">${data.book.code}</td>
                <td class="px-4 py-3 font-bold text-white">${data.book.title}</td>
                <td class="px-4 py-3 text-slate-400">${data.book.category}</td>
                <td class="px-4 py-3 text-slate-300">
                    <span class="inline-flex items-center gap-1 rounded bg-slate-800 px-2 py-0.5 text-xs text-blue-300 border border-white/5">
                        <i class="fa-solid fa-location-dot text-[10px]"></i> ${data.book.shelf}
                    </span>
                </td>
                <td class="px-4 py-3 text-slate-400 font-mono text-xs">${data.book.scanned_time}</td>
                <td class="px-4 py-3 text-slate-300">${i18nSo.you}</td>
                <td class="px-4 py-3 text-center">
                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-500/10 border border-emerald-500/30 px-2.5 py-0.5 text-[10px] font-bold text-emerald-400">
                        <i class="fa-solid fa-check text-[9px]"></i> ${i18nSo.match}
                    </span>
                </td>
            `;
            tbody.insertBefore(tr, tbody.firstChild);
        }
    })
    .catch(err => {
        feedback.className = "rounded-xl border border-rose-500/30 bg-rose-500/10 text-rose-300 p-3 text-xs flex items-center gap-2.5 transition";
        feedback.innerHTML = `<i class="fa-solid fa-triangle-exclamation text-rose-400"></i> ${i18nSo.serverError}`;
    });
}

// Camera Scanner Implementation
function toggleCameraScanner() {
    const container = document.getElementById('cameraScannerContainer');
    if (container.classList.contains('hidden')) {
        container.classList.remove('hidden');
        startCameraScanner();
    } else {
        stopCameraScanner();
    }
}

function startCameraScanner() {
    if (!html5QrCode) {
        html5QrCode = new Html5Qrcode("reader");
    }
    const config = { fps: 10, qrbox: { width: 250, height: 180 } };
    html5QrCode.start({ facingMode: "environment" }, config, (decodedText) => {
        processScanCode(decodedText);
    }).catch(err => {
        alert(i18nSo.cameraError + " " + err);
        stopCameraScanner();
    });
}

function stopCameraScanner() {
    const container = document.getElementById('cameraScannerContainer');
    if (html5QrCode) {
        html5QrCode.stop().then(() => {
            container.classList.add('hidden');
        }).catch(() => {
            container.classList.add('hidden');
        });
    } else {
        container.classList.add('hidden');
    }
}
</script>

<?php include __DIR__ . "/../includes/footer.php"; ?>

