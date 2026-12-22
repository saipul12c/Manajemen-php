<?php
/**
 * Katalog Perpustakaan & E-Book Sekolah
 * Menampilkan katalog koleksi buku cetak, modul digital (e-book), lokasi rak, dan ketersediaan stok.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../config/local_ai_helper.php";

// Jika pengunjung belum login, arahkan ke Katalog Terbuka Online (OPAC Publik)
if (!isset($_SESSION['user_id'])) {
    header("Location: ../../perpustakaan.php");
    exit;
}

requireLogin();

$user_id   = (int) $_SESSION['user_id'];
$user_role = $_SESSION['user_role'];
$page_title = __t('perpus.books.page_title', 'Katalog Perpustakaan & E-Book');

$is_librarian = in_array($user_role, ['administrator', 'staf'], true);

$message = "";
$message_type = "";

// Handler AJAX untuk mengambil daftar ulasan buku
if (isset($_GET['ajax_reviews']) && (int)$_GET['ajax_reviews'] > 0) {
    header('Content-Type: application/json');
    $b_id = (int)$_GET['ajax_reviews'];
    $stmt_r_list = $pdo->prepare("
        SELECT lr.*, u.name as reviewer_name, u.role as reviewer_role 
        FROM library_reviews lr 
        JOIN users u ON lr.user_id = u.id 
        WHERE lr.book_id = ? 
        ORDER BY lr.id DESC
    ");
    $stmt_r_list->execute([$b_id]);
    echo json_encode($stmt_r_list->fetchAll());
    exit;
}

// 1. TAMBAH BUKU BARU (Admin & Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_book') {
    if (!$is_librarian) {
        $message = __t('perpus.books.err_no_manage_perm', 'Anda tidak memiliki izin mengelola data buku.');
        $message_type = "error";
    } elseif (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.books.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $code           = trim($_POST['code'] ?? '');
        $isbn           = trim($_POST['isbn'] ?? '');
        $title          = trim($_POST['title'] ?? '');
        $author         = trim($_POST['author'] ?? '');
        $publisher      = trim($_POST['publisher'] ?? '');
        $year           = !empty($_POST['year']) ? (int)$_POST['year'] : null;
        $category       = trim($_POST['category'] ?? 'Umum');
        $stock_total    = max(1, (int)($_POST['stock_total'] ?? 1));
        $shelf_location = trim($_POST['shelf_location'] ?? 'Rak A-1');
        $ddc_code       = trim($_POST['ddc_code'] ?? '000');
        $call_number    = trim($_POST['call_number'] ?? '');
        $description    = trim($_POST['description'] ?? '');
        $ebook_file     = trim($_POST['ebook_file'] ?? '');

        if (empty($code) || empty($title) || empty($author)) {
            $message = __t('perpus.books.err_required_fields', 'Kode buku, judul, dan nama penulis wajib diisi.');
            $message_type = "error";
        } else {
            try {
                // Upload Sampul Buku jika ada dengan validasi keamanan terpusat & strip EXIF
                $cover_image = null;
                if (isset($_FILES['cover_file']) && $_FILES['cover_file']['error'] === UPLOAD_ERR_OK) {
                    $uploadRes = saveSecureUpload(
                        $_FILES['cover_file'],
                        'books',
                        ['jpg', 'jpeg', 'png', 'webp'],
                        [],
                        3 * 1024 * 1024,
                        'book'
                    );
                    if ($uploadRes['success']) {
                        $cover_image = $uploadRes['path'];
                    } else {
                        $message = $uploadRes['error'];
                        $message_type = "error";
                    }
                }

                $stmt = $pdo->prepare("
                    INSERT INTO library_books 
                    (code, isbn, title, author, publisher, year, category, stock_total, stock_available, shelf_location, ddc_code, call_number, cover_image, ebook_file, description)
                    VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $code, $isbn, $title, $author, $publisher, $year, $category,
                    $stock_total, $stock_total, $shelf_location, $ddc_code, $call_number, $cover_image, $ebook_file, $description
                ]);

                logActivity($pdo, 'CREATE_BOOK', "Menambahkan buku baru: $title ($code)");
                $message = __tf('perpus.books.msg_created', ['title' => $title], "Buku ':title' berhasil ditambahkan ke katalog perpustakaan!");
                $message_type = "success";
            } catch (Exception $e) {
                error_log("Create book error: " . $e->getMessage());
                $message = __t('perpus.books.err_save_book', 'Gagal menyimpan data buku. Pastikan kode buku atau ISBN belum pernah digunakan sebelumnya.');
                $message_type = "error";
            }
        }
    }
}

// 2. EDIT BUKU (Admin & Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_book') {
    if (!$is_librarian) {
        $message = __t('perpus.books.err_no_edit_perm', 'Anda tidak memiliki izin mengedit data buku.');
        $message_type = "error";
    } elseif (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.books.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $book_id        = (int)($_POST['book_id'] ?? 0);
        $code           = trim($_POST['code'] ?? '');
        $isbn           = trim($_POST['isbn'] ?? '');
        $title          = trim($_POST['title'] ?? '');
        $author         = trim($_POST['author'] ?? '');
        $publisher      = trim($_POST['publisher'] ?? '');
        $year           = !empty($_POST['year']) ? (int)$_POST['year'] : null;
        $category       = trim($_POST['category'] ?? 'Umum');
        $stock_total    = max(1, (int)($_POST['stock_total'] ?? 1));
        $shelf_location = trim($_POST['shelf_location'] ?? 'Rak A-1');
        $ddc_code       = trim($_POST['ddc_code'] ?? '000');
        $call_number    = trim($_POST['call_number'] ?? '');
        $description    = trim($_POST['description'] ?? '');
        $ebook_file     = trim($_POST['ebook_file'] ?? '');

        try {
            // Ambil data buku saat ini untuk perhitungan stok
            $stmt_old = $pdo->prepare("SELECT stock_total, stock_available FROM library_books WHERE id = ?");
            $stmt_old->execute([$book_id]);
            $old_book = $stmt_old->fetch();

            if ($old_book) {
                $borrowed = (int)$old_book['stock_total'] - (int)$old_book['stock_available'];
                $new_available = max(0, $stock_total - $borrowed);

                $stmt_up = $pdo->prepare("
                    UPDATE library_books 
                    SET code = ?, isbn = ?, title = ?, author = ?, publisher = ?, year = ?, category = ?, 
                        stock_total = ?, stock_available = ?, shelf_location = ?, ddc_code = ?, call_number = ?, ebook_file = ?, description = ?
                    WHERE id = ?
                ");
                $stmt_up->execute([
                    $code, $isbn, $title, $author, $publisher, $year, $category,
                    $stock_total, $new_available, $shelf_location, $ddc_code, $call_number, $ebook_file, $description, $book_id
                ]);

                // Upload update sampul buku jika ada
                if (isset($_FILES['cover_file']) && $_FILES['cover_file']['error'] === UPLOAD_ERR_OK) {
                    $uploadRes = saveSecureUpload(
                        $_FILES['cover_file'],
                        'books',
                        ['jpg', 'jpeg', 'png', 'webp'],
                        [],
                        3 * 1024 * 1024,
                        'book'
                    );
                    if ($uploadRes['success']) {
                        $pdo->prepare("UPDATE library_books SET cover_image = ? WHERE id = ?")->execute([$uploadRes['path'], $book_id]);
                    }
                }

                logActivity($pdo, 'UPDATE_BOOK', "Memperbarui buku ID $book_id: $title");
                $message = __tf('perpus.books.msg_updated', ['title' => $title], "Informasi buku ':title' berhasil diperbarui!");
                $message_type = "success";
            }
        } catch (Exception $e) {
            $message = __t('perpus.books.err_update', 'Gagal memperbarui buku: ') . $e->getMessage();
            $message_type = "error";
        }
    }
}

// 3. HAPUS BUKU (Admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_book') {
    if ($user_role !== 'administrator') {
        $message = __t('perpus.books.err_delete_perm', 'Hanya administrator yang diizinkan menghapus koleksi buku.');
        $message_type = "error";
    } elseif (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.books.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $del_id = (int)($_POST['book_id'] ?? 0);
        try {
            // Cek apakah sedang ada yang meminjam buku ini
            $stmt_chk_l = $pdo->prepare("SELECT COUNT(*) FROM library_loans WHERE book_id = ? AND status = 'dipinjam'");
            $stmt_chk_l->execute([$del_id]);
            if ($stmt_chk_l->fetchColumn() > 0) {
                $message = __t('perpus.books.err_delete_loaned', 'Buku tidak dapat dihapus karena saat ini masih dalam masa peminjaman aktif oleh siswa/guru.');
                $message_type = "error";
            } else {
                $stmt_del = $pdo->prepare("DELETE FROM library_books WHERE id = ?");
                $stmt_del->execute([$del_id]);
                logActivity($pdo, 'DELETE_BOOK', "Menghapus buku ID $del_id");
                $message = __t('perpus.books.msg_deleted', 'Buku berhasil dihapus dari katalog.');
                $message_type = "success";
            }
        } catch (Exception $e) {
            $message = __t('perpus.books.err_delete', 'Gagal menghapus buku: ') . $e->getMessage();
            $message_type = "error";
        }
    }
}

// 4. REVIEW & RATING BUKU (Siswa, Guru, Staf)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_review') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $message = __t('perpus.books.err_csrf', 'Token keamanan tidak valid.');
        $message_type = "error";
    } else {
        $book_id = (int)($_POST['book_id'] ?? 0);
        $rating = max(1, min(5, (int)($_POST['rating'] ?? 5)));
        $review_text = trim($_POST['review_text'] ?? '');

        if ($book_id <= 0 || empty($review_text)) {
            $message = __t('perpus.books.err_review_empty', 'Ulasan dan rating buku tidak boleh kosong.');
            $message_type = "error";
        } else {
            try {
                $stmt_rev = $pdo->prepare("
                    INSERT INTO library_reviews (book_id, user_id, rating, review_text)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE rating = VALUES(rating), review_text = VALUES(review_text), created_at = CURRENT_TIMESTAMP
                ");
                $stmt_rev->execute([$book_id, $user_id, $rating, $review_text]);

                // Update aggregate rating di library_books
                $pdo->prepare("
                    UPDATE library_books 
                    SET rating_avg = (SELECT ROUND(AVG(rating), 2) FROM library_reviews WHERE book_id = ?),
                        rating_count = (SELECT COUNT(*) FROM library_reviews WHERE book_id = ?)
                    WHERE id = ?
                ")->execute([$book_id, $book_id, $book_id]);

                logActivity($pdo, 'SUBMIT_BOOK_REVIEW', "Memberikan ulasan bintang $rating untuk buku ID $book_id");
                $message = __t('perpus.books.msg_review_saved', 'Terima kasih! Ulasan dan rating buku Anda berhasil disimpan.');
                $message_type = "success";
            } catch (Exception $e) {
                $message = __t('perpus.books.err_review_save', 'Gagal menyimpan ulasan: ') . $e->getMessage();
                $message_type = "error";
            }
        }
    }
}

// Filter & Pencarian
$filter_cat = trim($_GET['cat'] ?? '');
$search_q   = trim($_GET['q'] ?? '');

$sql_where = [];
$sql_params = [];

if (!empty($filter_cat)) {
    $sql_where[] = "category = ?";
    $sql_params[] = $filter_cat;
}

// Pencarian teks dilakukan setelah pengambilan kandidat (ranking semantik lokal),
// sehingga typo dan deskripsi tetap menemukan buku yang relevan.
$semantic_search = !empty($search_q);

$where_clause = !empty($sql_where) ? "WHERE " . implode(" AND ", $sql_where) : "";

// Konfigurasi Paginasi Server-Side Katalog Buku
$requested_limit = (int)($_GET['limit'] ?? 24);
$limit = in_array($requested_limit, [12, 24, 48, 96], true) ? $requested_limit : 24;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

if ($semantic_search) {
    // Ambil seluruh kandidat (filter non-teks tetap di SQL), peringkatkan secara
    // semantik, lalu potong sesuai halaman. Katalog sekolah masih dalam skala aman.
    $stmt_all = $pdo->prepare("SELECT * FROM library_books $where_clause ORDER BY id DESC");
    $stmt_all->execute($sql_params);
    $ranked_books = localAiRankByQuery($stmt_all->fetchAll(), $search_q, ['title', 'author', 'code', 'isbn', 'category', 'description']);
    $total_books_found = count($ranked_books);
    $total_pages = max(1, (int)ceil($total_books_found / $limit));
    if ($page > $total_pages && $total_books_found > 0) {
        $page = $total_pages;
        $offset = ($page - 1) * $limit;
    }
    $books = array_slice($ranked_books, $offset, $limit);
} else {
    // 1. Hitung Total Data dengan Parameterized COUNT
    $stmt_count = $pdo->prepare("SELECT COUNT(*) FROM library_books $where_clause");
    $stmt_count->execute($sql_params);
    $total_books_found = (int)$stmt_count->fetchColumn();
    $total_pages = max(1, (int)ceil($total_books_found / $limit));

    if ($page > $total_pages && $total_books_found > 0) {
        $page = $total_pages;
        $offset = ($page - 1) * $limit;
    }

    // 2. Data Buku Terpaginasi
    $stmt_b = $pdo->prepare("SELECT * FROM library_books $where_clause ORDER BY id DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset);
    $stmt_b->execute($sql_params);
    $books = $stmt_b->fetchAll();
}

// Daftar Kategori Unik
$categories = $pdo->query("SELECT DISTINCT category FROM library_books ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);

// Statistik Singkat
$stat_total_books  = (int)$pdo->query("SELECT COUNT(*) FROM library_books")->fetchColumn();
$stat_total_copies = (int)$pdo->query("SELECT COALESCE(SUM(stock_total), 0) FROM library_books")->fetchColumn();
$stat_available    = (int)$pdo->query("SELECT COALESCE(SUM(stock_available), 0) FROM library_books")->fetchColumn();
$stat_borrowed     = (int)$pdo->query("SELECT COUNT(*) FROM library_loans WHERE status = 'dipinjam'")->fetchColumn();

// Duta Literasi (Top 5 Peminjam Buku Paling Rajin)
$top_readers = $pdo->query("
    SELECT u.id, u.name, u.role, u.nisn, c.name as class_name, COUNT(l.id) as total_borrowed
    FROM library_loans l
    JOIN users u ON l.user_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE u.role IN ('siswa', 'guru')
    GROUP BY u.id, u.name, u.role, u.nisn, c.name
    ORDER BY total_borrowed DESC
    LIMIT 5
")->fetchAll();

// Rekomendasi buku lokal dari afinitas kategori/penulis pada riwayat pinjam pengguna.
$ai_recommendations = [];
if (in_array($user_role, ['siswa', 'guru', 'orang_tua'], true)) {
    try {
        $stmt_hist = $pdo->prepare("
            SELECT lb.category, lb.author, lb.title
            FROM library_loans ll
            JOIN library_books lb ON lb.id = ll.book_id
            WHERE ll.user_id = ?
            ORDER BY ll.id DESC
            LIMIT 40
        ");
        $stmt_hist->execute([$user_id]);
        $loanHistory = $stmt_hist->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($loanHistory)) {
            $catalogCandidates = $pdo->query("
                SELECT id, title, author, category, stock_available, cover_image
                FROM library_books
                WHERE stock_available > 0
                ORDER BY id DESC
                LIMIT 400
            ")->fetchAll(PDO::FETCH_ASSOC);
            $ai_recommendations = localAiRecommendBooks($loanHistory, $catalogCandidates, 3);
        }
    } catch (Throwable $e) {
        $ai_recommendations = [];
    }
}

include __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- Sub Navigasi Modul Perpustakaan -->
    <?php include __DIR__ . "/_nav.php"; ?>

    <!-- Header Section -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <div class="inline-flex items-center gap-2 rounded-full border border-teal-500/20 bg-teal-500/10 px-3 py-1 text-xs font-semibold text-teal-400 mb-2">
                <i class="fa-solid fa-book-bookmark"></i> <?= htmlspecialchars(__t('perpus.books.hero_badge', 'Fasilitas Akademik & Literasi Sekolah')) ?>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white"><?= htmlspecialchars(__t('perpus.books.page_title', 'Katalog Perpustakaan & E-Book')) ?></h1>
            <p class="text-sm text-slate-400 mt-1"><?= htmlspecialchars(__t('perpus.books.hero_desc', 'Eksplorasi ribuan koleksi buku teks pelajaran, karya sastra fiksi, ensiklopedia referensi, dan materi bacaan digital.')) ?></p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <button onclick="document.getElementById('modalTopReaders').classList.remove('hidden')" 
                    class="rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-3.5 py-2 text-xs sm:text-sm font-semibold text-amber-300 transition flex items-center gap-1.5 cursor-pointer">
                <i class="fa-solid fa-trophy text-amber-400"></i> <?= htmlspecialchars(__t('perpus.books.top_readers_btn', 'Duta Literasi')) ?>
            </button>
            <a href="loans.php" 
               class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-4 py-2 text-xs sm:text-sm font-semibold text-slate-200 transition flex items-center gap-1.5">
                <i class="fa-solid fa-arrows-rotate"></i> <?= htmlspecialchars(__t('perpus.books.circulation', 'Sirkulasi')) ?> <?= $stat_borrowed > 0 ? "($stat_borrowed)" : "" ?>
            </a>
            <?php if ($is_librarian): ?>
                <button onclick="openCreateModal()" 
                        class="rounded-xl bg-teal-600 hover:bg-teal-500 px-4 py-2 text-xs sm:text-sm font-semibold text-white shadow-lg shadow-teal-600/20 transition flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-plus"></i> <?= htmlspecialchars(__t('perpus.books.add_book', 'Tambah Buku Baru')) ?>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Alert Message -->
    <?php if (!empty($message)): ?>
        <div class="rounded-2xl border p-4 text-sm flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-lg"></i>
                <span><?= htmlspecialchars($message) ?></span>
            </div>
            <button onclick="this.parentElement.remove()" class="text-xs font-bold opacity-70 hover:opacity-100 p-1">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    <?php endif; ?>

    <!-- Statistik Ringkas -->
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3.5">
        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4">
            <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars(__t('perpus.books.stat_titles', 'Judul Buku')) ?></span>
            <p class="text-2xl font-black text-white mt-1"><?= $stat_total_books ?></p>
            <span class="text-[11px] text-teal-400"><?= htmlspecialchars(__t('perpus.books.stat_titles_sub', 'Koleksi Terdaftar')) ?></span>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-4">
            <span class="text-xs font-semibold text-slate-400"><?= htmlspecialchars(__t('perpus.books.stat_copies', 'Total Eksemplar')) ?></span>
            <p class="text-2xl font-black text-white mt-1"><?= $stat_total_copies ?></p>
            <span class="text-[11px] text-slate-500"><?= htmlspecialchars(__t('perpus.books.stat_copies_sub', 'Fisik di Perpustakaan')) ?></span>
        </div>

        <div class="rounded-2xl border border-emerald-500/20 bg-emerald-500/5 p-4">
            <span class="text-xs font-semibold text-emerald-400"><?= htmlspecialchars(__t('perpus.books.stat_available', 'Stok Tersedia')) ?></span>
            <p class="text-2xl font-black text-emerald-300 mt-1"><?= $stat_available ?></p>
            <span class="text-[11px] text-emerald-400/70"><?= htmlspecialchars(__t('perpus.books.stat_available_sub', 'Siap Dipinjam')) ?></span>
        </div>

        <div class="rounded-2xl border border-blue-500/20 bg-blue-500/5 p-4">
            <span class="text-xs font-semibold text-blue-400"><?= htmlspecialchars(__t('perpus.books.stat_borrowed', 'Sedang Dipinjam')) ?></span>
            <p class="text-2xl font-black text-blue-300 mt-1"><?= $stat_borrowed ?></p>
            <span class="text-[11px] text-blue-400/70"><?= htmlspecialchars(__t('perpus.books.stat_borrowed_sub', 'Sirkulasi Berjalan')) ?></span>
        </div>
    </div>

    <?php if (!empty($ai_recommendations)): ?>
        <!-- Rekomendasi Buku Lokal (dari riwayat pinjam) -->
        <div class="rounded-2xl border border-cyan-500/20 bg-cyan-500/5 p-4">
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-sm font-bold text-cyan-300 flex items-center gap-2">
                    <i class="fa-solid fa-wand-magic-sparkles"></i> <?= htmlspecialchars(__t('perpus.books.rec_title', 'Rekomendasi untuk Anda')) ?>
                </h3>
                <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('perpus.books.rec_subtitle', 'Dari riwayat peminjaman Anda')) ?></span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <?php foreach ($ai_recommendations as $rec): ?>
                    <div class="rounded-xl border border-white/10 bg-slate-950/60 p-3">
                        <p class="text-xs font-bold text-white truncate" title="<?= htmlspecialchars($rec['title']) ?>"><?= htmlspecialchars($rec['title']) ?></p>
                        <p class="text-[11px] text-slate-400 truncate"><?= htmlspecialchars($rec['author'] ?: '-') ?> &middot; <?= htmlspecialchars($rec['category'] ?: __t('perpus.books.category_general', 'Umum')) ?></p>
                        <p class="mt-1 text-[10px] text-cyan-400/80"><?= htmlspecialchars($rec['_ai_reason'] ?? __t('perpus.books.rec_local', 'Rekomendasi lokal')) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Filter & Search Bar -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4">
        <form method="GET" class="grid grid-cols-1 sm:grid-cols-12 gap-3">
            <div class="sm:col-span-6">
                <input type="text" name="q" value="<?= htmlspecialchars($search_q) ?>" placeholder="<?= htmlspecialchars(__t('perpus.books.search_placeholder', 'Cari judul buku, penulis, kode (BK-001), atau ISBN...'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
            </div>

            <div class="sm:col-span-4">
                <select name="cat" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                    <option value=""><?= htmlspecialchars(__t('perpus.books.all_categories', '-- Semua Kategori Koleksi --')) ?></option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat) ?>" <?= $filter_cat === $cat ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="sm:col-span-2 flex items-center gap-2">
                <button type="submit" class="w-full rounded-xl bg-teal-600 hover:bg-teal-500 py-2 text-xs sm:text-sm font-semibold text-white transition inline-flex items-center justify-center gap-1.5">
                    <i class="fa-solid fa-magnifying-glass"></i> <?= htmlspecialchars(__t('perpus.books.search_btn', 'Cari Buku')) ?>
                </button>
                <?php if (!empty($filter_cat) || !empty($search_q)): ?>
                    <a href="books.php" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-2 text-xs text-slate-300 transition" title="<?= htmlspecialchars(__t('perpus.books.reset', 'Reset'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-xmark"></i>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Grid Buku Modern Card View -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
        <?php if (empty($books)): ?>
            <div class="col-span-full rounded-3xl border border-white/10 bg-slate-900/40 p-12 text-center text-slate-400">
                <i class="fa-solid fa-book-open text-slate-500 text-4xl block mb-2"></i>
                <p class="text-base font-semibold text-white"><?= htmlspecialchars(__t('perpus.books.empty_title', 'Tidak ada buku yang cocok dengan kriteria pencarian.')) ?></p>
                <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('perpus.books.empty_desc', 'Coba gunakan kata kunci pencarian yang lebih umum atau reset filter.')) ?></p>
            </div>
        <?php else: ?>
            <?php foreach ($books as $b): 
                $is_available = (int)$b['stock_available'] > 0;
            ?>
                <div class="rounded-3xl border border-white/10 bg-slate-900/50 p-5 backdrop-blur hover:border-teal-500/40 hover:bg-slate-900/80 transition flex flex-col justify-between group shadow-xl">
                    <div>
                        <!-- Header Card: Category & Status Stock -->
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <span class="inline-flex rounded-lg border border-teal-500/30 bg-teal-500/10 px-2.5 py-0.5 text-[11px] font-semibold text-teal-300">
                                <?= htmlspecialchars($b['category']) ?>
                            </span>

                            <span class="inline-flex items-center gap-1.5 rounded-lg border px-2 py-0.5 text-[11px] font-bold <?= $is_available ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
                                <span class="h-1.5 w-1.5 rounded-full <?= $is_available ? 'bg-emerald-400' : 'bg-rose-400' ?>"></span>
                                <?= $b['stock_available'] ?> / <?= $b['stock_total'] ?> <?= htmlspecialchars(__t('perpus.books.available', 'Tersedia')) ?>
                            </span>
                        </div>

                        <?php if (!empty($b['cover_image'])): ?>
                            <div class="mb-3 overflow-hidden rounded-2xl border border-white/10 bg-slate-950 aspect-[16/9] max-h-36 flex items-center justify-center">
                                <img src="<?= htmlspecialchars(resolveAssetUrl($b['cover_image'], '../../')) ?>" alt="<?= htmlspecialchars($b['title']) ?>" class="w-full h-full object-cover">
                            </div>
                        <?php endif; ?>

                        <!-- Book Title & Author -->
                        <h3 class="text-base font-bold text-white group-hover:text-teal-300 transition line-clamp-2">
                            <?= htmlspecialchars($b['title']) ?>
                        </h3>
                        <p class="text-xs text-slate-400 mt-1">
                            <?= htmlspecialchars(__t('perpus.books.author_label', 'Penulis:')) ?> <strong class="text-slate-200"><?= htmlspecialchars($b['author']) ?></strong>
                            <?php if (!empty($b['publisher'])): ?>
                                • <?= htmlspecialchars($b['publisher']) ?> (<?= $b['year'] ?: '-' ?>)
                            <?php endif; ?>
                        </p>

                        <!-- Rating & Review Summary -->
                        <div class="flex items-center gap-1.5 mt-1.5 text-xs">
                            <div class="flex items-center text-amber-400">
                                <?php 
                                $r_val = (float)($b['rating_avg'] ?? 0);
                                for ($st = 1; $st <= 5; $st++): ?>
                                    <i class="fa-solid fa-star <?= ($st <= round($r_val)) ? 'text-amber-400' : 'text-slate-700' ?> text-[10px]"></i>
                                <?php endfor; ?>
                            </div>
                            <span class="font-bold text-white text-[11px]"><?= ($r_val > 0) ? number_format($r_val, 1) : htmlspecialchars(__t('perpus.books.rating_new', 'Baru')) ?></span>
                            <button type="button" onclick="openReviewModal(<?= (int)$b['id'] ?>, <?= htmlspecialchars(json_encode($b['title']), ENT_QUOTES) ?>)" class="text-teal-400 hover:underline text-[11px] cursor-pointer">
                                (<?= htmlspecialchars(__tf('perpus.books.review_count', ['count' => (int)($b['rating_count'] ?? 0)], ':count ulasan')) ?>)
                            </button>
                        </div>

                        <!-- Description snippet -->
                        <?php if (!empty($b['description'])): ?>
                            <p class="text-xs text-slate-400 mt-2.5 line-clamp-2 leading-relaxed">
                                <?= htmlspecialchars($b['description']) ?>
                            </p>
                        <?php endif; ?>

                        <!-- Metadata Badges: Shelf & Code -->
                        <div class="mt-4 flex flex-wrap items-center gap-2 text-[11px]">
                            <span class="rounded-lg bg-slate-950 px-2.5 py-1 text-slate-300 border border-white/5 flex items-center gap-1.5 font-mono">
                                <i class="fa-solid fa-tag text-teal-400"></i> <?= htmlspecialchars($b['code']) ?>
                            </span>
                            <span class="rounded-lg bg-slate-950 px-2.5 py-1 text-slate-300 border border-white/5 flex items-center gap-1.5">
                                <i class="fa-solid fa-location-dot text-blue-400"></i> <?= htmlspecialchars($b['shelf_location'] ?: __t('perpus.books.default_shelf', 'Rak A-1')) ?>
                            </span>
                            <?php if (!empty($b['ddc_code']) && $b['ddc_code'] !== '000'): ?>
                                <span class="rounded-lg bg-slate-950 px-2.5 py-1 text-teal-300 border border-white/5 font-mono text-[10px]" title="<?= htmlspecialchars(__t('perpus.books.ddc_title', 'Klasifikasi DDC'), ENT_QUOTES, 'UTF-8') ?>">
                                    DDC: <?= htmlspecialchars($b['ddc_code']) ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($b['call_number'])): ?>
                                <span class="rounded-lg bg-slate-950 px-2.5 py-1 text-indigo-300 border border-white/5 font-mono text-[10px]" title="<?= htmlspecialchars(__t('perpus.books.call_number_title', 'Nomor Panggil Buku'), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($b['call_number']) ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($b['isbn'])): ?>
                                <span class="rounded-lg bg-slate-950 px-2.5 py-1 text-slate-400 border border-white/5 font-mono text-[10px]">
                                    ISBN: <?= htmlspecialchars($b['isbn']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Footer Action Buttons -->
                    <div class="mt-5 pt-4 border-t border-white/10 flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <?php if (!empty($b['ebook_file'])): ?>
                                <a href="reader.php?book_id=<?= $b['id'] ?>" 
                                   class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3 py-1.5 text-xs font-semibold text-emerald-300 transition flex items-center gap-1.5 cursor-pointer">
                                    <i class="fa-solid fa-book-open"></i> <?= htmlspecialchars(__t('perpus.books.read_ebook', 'Baca E-Book')) ?>
                                </a>
                            <?php endif; ?>

                            <button type="button" onclick="openReviewModal(<?= (int)$b['id'] ?>, <?= htmlspecialchars(json_encode($b['title']), ENT_QUOTES) ?>)"
                                    class="rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-2.5 py-1.5 text-xs font-semibold text-amber-300 transition flex items-center gap-1 cursor-pointer"
                                    title="<?= htmlspecialchars(__t('perpus.books.rate_review_title', 'Beri Rating & Baca Ulasan'), ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid fa-star text-amber-400"></i> <span class="hidden sm:inline"><?= htmlspecialchars(__t('perpus.books.review_btn', 'Ulasan')) ?></span>
                            </button>

                            <a href="loans.php?book_id=<?= $b['id'] ?>" 
                               class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/15 px-3 py-1.5 text-xs font-semibold text-slate-200 transition inline-flex items-center gap-1">
                                <?= htmlspecialchars($is_librarian ? __t('perpus.books.lend', 'Pinjamkan') : __t('perpus.books.borrow', 'Pinjam')) ?> <i class="fa-solid fa-arrow-right"></i>
                            </a>

                            <?php if (in_array($user_role, ['administrator', 'staf', 'guru'], true)): ?>
                                <a href="../informasi/news.php?action=create&source=book&book_id=<?= $b['id'] ?>&title=<?= urlencode(__tf('perpus.books.news_review_title', ['title' => $b['title']], 'Resensi Buku: :title')) ?>&excerpt=<?= urlencode(__tf('perpus.books.news_review_excerpt', ['title' => $b['title'], 'author' => $b['author']], 'Ulasan dan rekomendasi buku :title karya :author yang tersedia di Perpustakaan Sekolah.')) ?>&category=artikel" 
                                   class="rounded-xl border border-teal-500/30 bg-teal-500/10 hover:bg-teal-500/20 px-2.5 py-1.5 text-xs font-semibold text-teal-300 transition inline-flex items-center gap-1"
                                   title="<?= htmlspecialchars(__t('perpus.books.news_review_link_title', 'Tulis Resensi / Review Buku di Portal Berita Sekolah'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-feather-pointed"></i>
                                    <span class="hidden sm:inline"><?= htmlspecialchars(__t('perpus.books.news_review_btn', 'Resensi')) ?></span>
                                </a>
                            <?php endif; ?>
                        </div>

                        <?php if ($is_librarian): ?>
                            <div class="flex items-center gap-1">
                                <a href="print_labels.php?book_id=<?= $b['id'] ?>"
                                   class="rounded-lg border border-white/10 bg-white/5 hover:bg-white/15 p-2 text-xs text-teal-400 transition"
                                   title="<?= htmlspecialchars(__t('perpus.books.print_label_title', 'Cetak Label & Barcode Buku'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-tags"></i>
                                </a>
                                <button onclick="openEditModal(<?= htmlspecialchars(json_encode($b)) ?>)"
                                        class="rounded-lg border border-white/10 bg-white/5 hover:bg-white/15 p-2 text-xs text-slate-300 transition"
                                        title="<?= htmlspecialchars(__t('perpus.books.edit_title_attr', 'Edit Buku'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </button>
                                <?php if ($user_role === 'administrator'): ?>
                                    <form method="POST" class="inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('perpus.books.confirm_delete', 'Hapus buku ini dari katalog?')), ENT_QUOTES, 'UTF-8') ?>);">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_book">
                                        <input type="hidden" name="book_id" value="<?= $b['id'] ?>">
                                        <button type="submit" class="rounded-lg border border-rose-500/20 bg-rose-500/10 hover:bg-rose-500/20 p-2 text-xs text-rose-400 transition" title="<?= htmlspecialchars(__t('perpus.books.delete_title', 'Hapus'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

<?php
// Helper tautan paginasi katalog buku
function getBookPaginationUrl(int $p, string $filter_cat, string $search_q, int $limit): string {
    $params = ['page' => $p, 'limit' => $limit];
    if ($filter_cat !== '') $params['cat'] = $filter_cat;
    if ($search_q !== '') $params['q'] = $search_q;
    return 'books.php?' . http_build_query($params);
}
?>

    <!-- Paginasi Server-Side Katalog Buku -->
    <div class="flex flex-col sm:flex-row items-center justify-between gap-4 rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur shadow-lg">
        <div class="text-xs text-slate-400">
            <?= htmlspecialchars(__t('perpus.books.showing', 'Menampilkan')) ?> <strong class="text-white"><?= $total_books_found > 0 ? number_format($offset + 1) : 0 ?></strong> - <strong class="text-white"><?= number_format(min($total_books_found, $offset + $limit)) ?></strong> <?= htmlspecialchars(__t('perpus.books.of', 'dari')) ?> <strong class="text-white"><?= number_format($total_books_found) ?></strong> <?= htmlspecialchars(__t('perpus.books.titles_unit', 'judul buku')) ?>
            <?php if ($total_pages > 1): ?>
                <span class="text-slate-500 ml-1">(<?= htmlspecialchars(__t('perpus.books.page_abbr', 'Hal.')) ?> <strong class="text-teal-400"><?= $page ?></strong> / <?= $total_pages ?>)</span>
            <?php endif; ?>
        </div>

        <?php if ($total_pages > 1): ?>
            <div class="inline-flex items-center gap-1.5 flex-wrap justify-center">
                <!-- Tombol Prev -->
                <?php if ($page > 1): ?>
                    <a href="<?= getBookPaginationUrl($page - 1, $filter_cat, $search_q, $limit) ?>" 
                       class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                        <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('perpus.books.prev', 'Prev')) ?>
                    </a>
                <?php else: ?>
                    <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                        <i class="fa-solid fa-chevron-left text-[10px]"></i> <?= htmlspecialchars(__t('perpus.books.prev', 'Prev')) ?>
                    </span>
                <?php endif; ?>

                <!-- Windowing Numbers -->
                <?php 
                $start_p = max(1, $page - 2);
                $end_p   = min($total_pages, $page + 2);

                if ($start_p > 1): ?>
                    <a href="<?= getBookPaginationUrl(1, $filter_cat, $search_q, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition">1</a>
                    <?php if ($start_p > 2): ?>
                        <span class="px-1 text-xs text-slate-500">...</span>
                    <?php endif; ?>
                <?php endif; ?>

                <?php for ($p = $start_p; $p <= $end_p; $p++): ?>
                    <?php if ($p === $page): ?>
                        <span class="rounded-xl bg-teal-600 px-3 py-1.5 text-xs font-bold text-white shadow-lg shadow-teal-500/25"><?= $p ?></span>
                    <?php else: ?>
                        <a href="<?= getBookPaginationUrl($p, $filter_cat, $search_q, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $p ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($end_p < $total_pages): ?>
                    <?php if ($end_p < $total_pages - 1): ?>
                        <span class="px-1 text-xs text-slate-500">...</span>
                    <?php endif; ?>
                    <a href="<?= getBookPaginationUrl($total_pages, $filter_cat, $search_q, $limit) ?>" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition"><?= $total_pages ?></a>
                <?php endif; ?>

                <!-- Tombol Next -->
                <?php if ($page < $total_pages): ?>
                    <a href="<?= getBookPaginationUrl($page + 1, $filter_cat, $search_q, $limit) ?>" 
                       class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition inline-flex items-center gap-1">
                        <?= htmlspecialchars(__t('perpus.books.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                    </a>
                <?php else: ?>
                    <span class="rounded-xl border border-white/5 bg-white/[0.02] px-3 py-1.5 text-xs font-semibold text-slate-600 cursor-not-allowed inline-flex items-center gap-1">
                        <?= htmlspecialchars(__t('perpus.books.next', 'Next')) ?> <i class="fa-solid fa-chevron-right text-[10px]"></i>
                    </span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

</div>

<?php if ($is_librarian): ?>
<!-- MODAL TAMBAH BUKU -->
<div id="createModal" class="fixed inset-0 z-50 hidden bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-2xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl text-slate-100 my-8">
        <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-6">
            <h3 class="text-xl font-bold text-white"><?= htmlspecialchars(__t('perpus.books.create_modal_title', 'Tambah Koleksi Buku Baru')) ?></h3>
            <button onclick="closeCreateModal()" class="rounded-lg p-1 text-slate-400 hover:text-white hover:bg-white/10 transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="books.php" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_book">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_code', 'Kode Buku / Barcode *')) ?></label>
                    <input type="text" id="createCode" name="code" required placeholder="<?= htmlspecialchars(__t('perpus.books.ph_code', 'Contoh: BK-006'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('perpus.books.field_isbn_optional', 'ISBN (Opsional)')) ?></label>
                        <span id="isbnStatusCreate" class="text-[10px] text-teal-400 font-semibold hidden"></span>
                    </div>
                    <div class="flex gap-1.5">
                        <input type="text" id="createIsbn" name="isbn" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_isbn', 'Contoh: 9786020123451'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                        <button type="button" onclick="autoFillIsbn('create')" id="btnFetchIsbnCreate"
                                class="rounded-xl bg-indigo-600/30 hover:bg-indigo-600/50 border border-indigo-500/40 px-3 py-2 text-xs font-bold text-indigo-300 transition flex items-center gap-1.5 shrink-0 cursor-pointer"
                                title="<?= htmlspecialchars(__t('perpus.books.autofill_create_title', 'Ambil otomatis judul, penulis, penerbit, tahun, dan sinopsis dari Google Books API'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-wand-magic-sparkles text-xs"></i>
                            <span class="hidden sm:inline"><?= htmlspecialchars(__t('perpus.books.autofill', 'Auto-Fill')) ?></span>
                        </button>
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_title', 'Judul Buku *')) ?></label>
                    <input type="text" id="createTitle" name="title" required placeholder="<?= htmlspecialchars(__t('perpus.books.ph_title', 'Judul lengkap buku...'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_author', 'Penulis / Pengarang *')) ?></label>
                    <input type="text" id="createAuthor" name="author" required placeholder="<?= htmlspecialchars(__t('perpus.books.ph_author', 'Nama penulis...'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_publisher_year', 'Penerbit & Tahun')) ?></label>
                    <div class="grid grid-cols-2 gap-2">
                        <input type="text" id="createPublisher" name="publisher" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_publisher', 'Penerbit'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none transition">
                        <input type="number" id="createYear" name="year" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_year', 'Tahun'), ENT_QUOTES, 'UTF-8') ?>" value="<?= date('Y') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none transition">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_category', 'Kategori Buku *')) ?></label>
                    <select id="createCategory" name="category" required
                            class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                        <option value="Sains & Teknologi"><?= htmlspecialchars(__t('perpus.books.cat_science', 'Sains & Teknologi')) ?></option>
                        <option value="Novel & Sastra"><?= htmlspecialchars(__t('perpus.books.cat_novel', 'Novel & Sastra')) ?></option>
                        <option value="Referensi & Bahasa"><?= htmlspecialchars(__t('perpus.books.cat_reference', 'Referensi & Bahasa')) ?></option>
                        <option value="IPS & Sejarah"><?= htmlspecialchars(__t('perpus.books.cat_social', 'IPS & Sejarah')) ?></option>
                        <option value="Teknologi & Komputer"><?= htmlspecialchars(__t('perpus.books.cat_computer', 'Teknologi & Komputer')) ?></option>
                        <option value="Agama & Moral"><?= htmlspecialchars(__t('perpus.books.cat_religion', 'Agama & Moral')) ?></option>
                        <option value="Umum"><?= htmlspecialchars(__t('perpus.books.category_general', 'Umum')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_stock', 'Jumlah Eksemplar (Stok) *')) ?></label>
                    <input type="number" name="stock_total" min="1" value="5" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_shelf', 'Lokasi Rak Buku *')) ?></label>
                    <input type="text" name="shelf_location" value="Rak A-1" required placeholder="<?= htmlspecialchars(__t('perpus.books.ph_shelf', 'Contoh: Rak Sains B-2'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_ddc', 'Kode DDC (Dewey Decimal)')) ?></label>
                    <input type="text" name="ddc_code" value="000" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_ddc', 'Contoh: 530 (Fisika)'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_call_number', 'Nomor Panggil (Call Number)')) ?></label>
                    <input type="text" name="call_number" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_call_number', 'Contoh: 530 BAM f'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_ebook', 'Tautan E-Book / PDF (Opsional)')) ?></label>
                    <input type="url" name="ebook_file" placeholder="https://..."
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_cover', 'Sampul Buku / Cover (JPG, PNG, WEBP - Maks. 3MB)')) ?></label>
                    <input type="file" name="cover_file" accept="image/jpeg,image/png,image/webp"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-teal-600 file:text-white hover:file:bg-teal-500">
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_desc', 'Deskripsi Singkat / Sinopsis')) ?></label>
                    <textarea id="createDescription" name="description" rows="2.5" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_desc', 'Rangkuman ringkas isi buku...'), ENT_QUOTES, 'UTF-8') ?>"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition"></textarea>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="closeCreateModal()" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-5 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <?= htmlspecialchars(__t('perpus.books.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-teal-600 hover:bg-teal-500 px-6 py-2 text-xs font-bold text-white shadow-lg shadow-teal-600/20 transition cursor-pointer inline-flex items-center gap-2">
                    <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('perpus.books.save_book', 'Simpan Buku')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL EDIT BUKU -->
<div id="editModal" class="fixed inset-0 z-50 hidden bg-black/70 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-2xl rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl text-slate-100 my-8">
        <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-6">
            <h3 class="text-xl font-bold text-white"><?= htmlspecialchars(__t('perpus.books.edit_modal_title', 'Edit Informasi Buku')) ?></h3>
            <button onclick="closeEditModal()" class="rounded-lg p-1 text-slate-400 hover:text-white hover:bg-white/10 transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="books.php" enctype="multipart/form-data" class="space-y-4">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_book">
            <input type="hidden" name="book_id" id="editBookId">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_code', 'Kode Buku / Barcode *')) ?></label>
                    <input type="text" name="code" id="editCode" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label class="block text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('perpus.books.isbn_label', 'ISBN')) ?></label>
                        <span id="isbnStatusEdit" class="text-[10px] text-teal-400 font-semibold hidden"></span>
                    </div>
                    <div class="flex gap-1.5">
                        <input type="text" name="isbn" id="editIsbn"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                        <button type="button" onclick="autoFillIsbn('edit')" id="btnFetchIsbnEdit"
                                class="rounded-xl bg-indigo-600/30 hover:bg-indigo-600/50 border border-indigo-500/40 px-3 py-2 text-xs font-bold text-indigo-300 transition flex items-center gap-1.5 shrink-0 cursor-pointer"
                                title="<?= htmlspecialchars(__t('perpus.books.autofill_edit_title', 'Auto-Fill dari Google Books'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-wand-magic-sparkles text-xs"></i>
                            <span class="hidden sm:inline"><?= htmlspecialchars(__t('perpus.books.autofill', 'Auto-Fill')) ?></span>
                        </button>
                    </div>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_title', 'Judul Buku *')) ?></label>
                    <input type="text" name="title" id="editTitle" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_author', 'Penulis / Pengarang *')) ?></label>
                    <input type="text" name="author" id="editAuthor" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_publisher_year', 'Penerbit & Tahun')) ?></label>
                    <div class="grid grid-cols-2 gap-2">
                        <input type="text" name="publisher" id="editPublisher" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_publisher', 'Penerbit'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none transition">
                        <input type="number" name="year" id="editYear" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_year', 'Tahun'), ENT_QUOTES, 'UTF-8') ?>"
                               class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-xs text-white focus:border-teal-500 focus:outline-none transition">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_category', 'Kategori Buku *')) ?></label>
                    <input type="text" name="category" id="editCategory" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_stock_total', 'Total Stok *')) ?></label>
                    <input type="number" name="stock_total" id="editStockTotal" min="1" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_shelf_short', 'Lokasi Rak *')) ?></label>
                    <input type="text" name="shelf_location" id="editShelf" required
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_ddc', 'Kode DDC (Dewey Decimal)')) ?></label>
                    <input type="text" name="ddc_code" id="editDdc" value="000" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_ddc_edit', 'Contoh: 530'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_call_number', 'Nomor Panggil (Call Number)')) ?></label>
                    <input type="text" name="call_number" id="editCallNumber" placeholder="<?= htmlspecialchars(__t('perpus.books.ph_call_number', 'Contoh: 530 BAM f'), ENT_QUOTES, 'UTF-8') ?>"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_ebook_optional', 'Tautan E-Book (Opsional)')) ?></label>
                    <input type="url" name="ebook_file" id="editEbook" placeholder="https://..."
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition">
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_cover_replace', 'Ganti Sampul Buku / Cover (Opsional)')) ?></label>
                    <input type="file" name="cover_file" accept="image/jpeg,image/png,image/webp"
                           class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-3 file:py-1 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500">
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.field_desc_short', 'Deskripsi Singkat')) ?></label>
                    <textarea name="description" id="editDescription" rows="2.5"
                              class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition"></textarea>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-white/10">
                <button type="button" onclick="closeEditModal()" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-5 py-2 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <?= htmlspecialchars(__t('perpus.books.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-500 px-6 py-2 text-xs font-bold text-white shadow-lg shadow-blue-600/20 transition cursor-pointer inline-flex items-center gap-2">
                    <i class="fa-solid fa-floppy-disk"></i> <?= htmlspecialchars(__t('perpus.books.save_changes', 'Simpan Perubahan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('createModal').classList.remove('hidden');
}
function closeCreateModal() {
    document.getElementById('createModal').classList.add('hidden');
}
function openEditModal(data) {
    document.getElementById('editBookId').value = data.id;
    document.getElementById('editCode').value = data.code;
    document.getElementById('editIsbn').value = data.isbn || '';
    document.getElementById('editTitle').value = data.title;
    document.getElementById('editAuthor').value = data.author;
    document.getElementById('editPublisher').value = data.publisher || '';
    document.getElementById('editYear').value = data.year || '';
    document.getElementById('editCategory').value = data.category;
    document.getElementById('editStockTotal').value = data.stock_total;
    document.getElementById('editShelf').value = data.shelf_location || '';
    document.getElementById('editDdc').value = data.ddc_code || '000';
    document.getElementById('editCallNumber').value = data.call_number || '';
    document.getElementById('editEbook').value = data.ebook_file || '';
    document.getElementById('editDescription').value = data.description || '';
    document.getElementById('editModal').classList.remove('hidden');
}
function closeEditModal() {
    document.getElementById('editModal').classList.add('hidden');
}

// -------------------------------------------------------------
// FITUR: AUTO-FILL ISBN VIA GOOGLE BOOKS & OPENLIBRARY API
// -------------------------------------------------------------
async function autoFillIsbn(mode) {
    const isCreate = mode === 'create';
    const isbnInput = document.getElementById(isCreate ? 'createIsbn' : 'editIsbn');
    const btn = document.getElementById(isCreate ? 'btnFetchIsbnCreate' : 'btnFetchIsbnEdit');
    const statusText = document.getElementById(isCreate ? 'isbnStatusCreate' : 'isbnStatusEdit');

    const rawIsbn = (isbnInput.value || '').trim();
    const cleanIsbn = rawIsbn.replace(/[^0-9X]/gi, '');

    if (!cleanIsbn || cleanIsbn.length < 10) {
        alert(<?= json_encode(__t('perpus.books.js_isbn_min', 'Harap masukkan minimal 10 atau 13 digit angka ISBN terlebih dahulu.')) ?>);
        isbnInput.focus();
        return;
    }

    const origBtnHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i> <span>' + <?= json_encode(__t('perpus.books.js_searching', 'Mencari...')) ?> + '</span>';
    if (statusText) {
        statusText.classList.remove('hidden', 'text-rose-400', 'text-teal-400');
        statusText.classList.add('text-indigo-400');
        statusText.textContent = <?= json_encode(__t('perpus.books.js_searching_api', 'Mencari ke Google Books API...')) ?>;
    }

    try {
        let bookData = null;

        // 1. Coba Google Books API
        try {
            const resp = await fetch(`https://www.googleapis.com/books/v1/volumes?q=isbn:${cleanIsbn}`);
            const data = await resp.json();
            if (data && data.totalItems > 0 && data.items && data.items[0].volumeInfo) {
                const vi = data.items[0].volumeInfo;
                bookData = {
                    title: vi.title || '',
                    author: (vi.authors || []).join(', '),
                    publisher: vi.publisher || '',
                    year: vi.publishedDate ? vi.publishedDate.substring(0, 4) : '',
                    description: vi.description || '',
                    categories: (vi.categories || []).join(', ')
                };
            }
        } catch (e1) {
            console.warn('Google Books API failed, trying OpenLibrary...', e1);
        }

        // 2. Fallback OpenLibrary API jika Google Books tidak menemukan
        if (!bookData) {
            try {
                const olResp = await fetch(`https://openlibrary.org/api/books?bibkeys=ISBN:${cleanIsbn}&format=json&jscmd=data`);
                const olData = await olResp.json();
                const key = `ISBN:${cleanIsbn}`;
                if (olData && olData[key]) {
                    const olItem = olData[key];
                    bookData = {
                        title: olItem.title || '',
                        author: (olItem.authors || []).map(a => a.name).join(', '),
                        publisher: (olItem.publishers || []).map(p => p.name).join(', '),
                        year: olItem.publish_date ? (olItem.publish_date.match(/\d{4}/) ? olItem.publish_date.match(/\d{4}/)[0] : '') : '',
                        description: typeof olItem.notes === 'string' ? olItem.notes : '',
                        categories: (olItem.subjects || []).map(s => s.name).join(', ')
                    };
                }
            } catch (e2) {
                console.warn('OpenLibrary fallback failed', e2);
            }
        }

        if (bookData) {
            const prefix = isCreate ? 'create' : 'edit';
            if (bookData.title) document.getElementById(`${prefix}Title`).value = bookData.title;
            if (bookData.author) document.getElementById(`${prefix}Author`).value = bookData.author;
            if (bookData.publisher) document.getElementById(`${prefix}Publisher`).value = bookData.publisher;
            if (bookData.year) document.getElementById(`${prefix}Year`).value = bookData.year;
            if (bookData.description) document.getElementById(`${prefix}Description`).value = bookData.description;

            // Map category jika cocok
            const catSelect = document.getElementById(`${prefix}Category`);
            if (catSelect) {
                const cLower = (bookData.categories + ' ' + bookData.title).toLowerCase();
                let matchedCat = '';
                if (cLower.includes('science') || cLower.includes('physics') || cLower.includes('chemistry') || cLower.includes('biology') || cLower.includes('math') || cLower.includes('fisika') || cLower.includes('matematika')) {
                    matchedCat = 'Sains & Teknologi';
                } else if (cLower.includes('fiction') || cLower.includes('novel') || cLower.includes('literature') || cLower.includes('poetry') || cLower.includes('sastra')) {
                    matchedCat = 'Novel & Sastra';
                } else if (cLower.includes('computer') || cLower.includes('programming') || cLower.includes('software') || cLower.includes('web') || cLower.includes('technology') || cLower.includes('komputer')) {
                    matchedCat = 'Teknologi & Komputer';
                } else if (cLower.includes('history') || cLower.includes('social') || cLower.includes('geography') || cLower.includes('sejarah') || cLower.includes('ips')) {
                    matchedCat = 'IPS & Sejarah';
                } else if (cLower.includes('language') || cLower.includes('dictionary') || cLower.includes('kamus') || cLower.includes('grammar') || cLower.includes('bahasa')) {
                    matchedCat = 'Referensi & Bahasa';
                } else if (cLower.includes('religion') || cLower.includes('islam') || cLower.includes('moral') || cLower.includes('agama')) {
                    matchedCat = 'Agama & Moral';
                }
                if (matchedCat) {
                    catSelect.value = matchedCat;
                }
            }

            if (statusText) {
                statusText.classList.remove('text-indigo-400', 'text-rose-400');
                statusText.classList.add('text-teal-400');
                statusText.innerHTML = '<i class="fa-solid fa-check"></i> ' + <?= json_encode(__t('perpus.books.js_found', 'Data ditemukan & otomatis terisi!')) ?>;
            }
        } else {
            if (statusText) {
                statusText.classList.remove('text-indigo-400', 'text-teal-400');
                statusText.classList.add('text-rose-400');
                statusText.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> ' + <?= json_encode(__t('perpus.books.js_not_found', 'Tidak ditemukan di Google Books.')) ?>;
            }
            alert(<?= json_encode(__t('perpus.books.js_isbn_not_found', 'Tidak dapat menemukan data untuk ISBN: :isbn. Silakan lengkapi informasi buku secara manual.')) ?>.replace(':isbn', () => rawIsbn));
        }
    } catch (err) {
        console.error(err);
        alert(<?= json_encode(__t('perpus.books.js_api_failed', 'Gagal menghubungi API ISBN. Pastikan perangkat Anda terhubung ke internet.')) ?>);
    } finally {
        btn.disabled = false;
        btn.innerHTML = origBtnHtml;
    }
}
</script>
<?php endif; ?>

<!-- MODAL IN-BROWSER E-BOOK READER -->
<div id="ebookReaderModal" class="fixed inset-0 z-50 hidden bg-black/85 backdrop-blur-md flex flex-col p-2 sm:p-4">
    <div class="flex items-center justify-between bg-slate-900 border border-white/10 rounded-2xl px-4 py-3 mb-2 text-white shadow-xl">
        <div class="flex items-center gap-2.5">
            <div class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-500/20 text-emerald-400">
                <i class="fa-solid fa-book-open-reader"></i>
            </div>
            <div>
                <h4 id="ebookModalTitle" class="text-sm font-bold text-white line-clamp-1"><?= htmlspecialchars(__t('perpus.books.ebook_default_title', 'Judul E-Book')) ?></h4>
                <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('perpus.books.ebook_subtitle', 'In-Browser E-Book & Modul Reader Perpustakaan')) ?></p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a id="ebookExternalLink" href="#" target="_blank" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5" title="<?= htmlspecialchars(__t('perpus.books.new_tab_title', 'Buka Tab Baru'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-arrow-up-right-from-square"></i> <span class="hidden sm:inline"><?= htmlspecialchars(__t('perpus.books.new_tab', 'Tab Baru')) ?></span>
            </a>
            <button onclick="toggleEbookFullscreen()" class="rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition flex items-center gap-1.5 cursor-pointer" title="<?= htmlspecialchars(__t('perpus.books.fullscreen_title', 'Layar Penuh'), ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa-solid fa-expand"></i>
            </button>
            <button onclick="closeEbookReader()" class="rounded-xl bg-rose-600/80 hover:bg-rose-500 px-3.5 py-1.5 text-xs font-bold text-white transition flex items-center gap-1.5 cursor-pointer">
                <i class="fa-solid fa-xmark"></i> <?= htmlspecialchars(__t('perpus.books.close', 'Tutup')) ?>
            </button>
        </div>
    </div>
    <div id="ebookFrameContainer" class="flex-1 rounded-2xl overflow-hidden border border-white/10 bg-slate-950 shadow-2xl relative">
        <iframe id="ebookIframe" src="" class="w-full h-full border-none" allow="fullscreen"></iframe>
    </div>
</div>

<script>
function openEbookReader(title, fileUrl) {
    document.getElementById('ebookModalTitle').textContent = title;
    document.getElementById('ebookExternalLink').href = fileUrl;
    document.getElementById('ebookIframe').src = fileUrl;
    document.getElementById('ebookReaderModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeEbookReader() {
    document.getElementById('ebookIframe').src = '';
    document.getElementById('ebookReaderModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function toggleEbookFullscreen() {
    const elem = document.getElementById('ebookReaderModal');
    if (!document.fullscreenElement) {
        elem.requestFullscreen().catch(err => console.error(err));
    } else {
        document.exitFullscreen().catch(err => console.error(err));
    }
}
</script>

<!-- MODAL REVIEW & ULASAN BUKU -->
<div id="reviewModal" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900 p-6 sm:p-8 shadow-2xl text-slate-100 my-8">
        <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-4">
            <div>
                <h3 class="text-lg font-bold text-white flex items-center gap-2">
                    <i class="fa-solid fa-star text-amber-400"></i> <?= htmlspecialchars(__t('perpus.books.review_modal_title', 'Ulasan & Rating Buku')) ?>
                </h3>
                <p id="reviewModalBookTitle" class="text-xs text-teal-400 font-semibold line-clamp-1 mt-0.5"><?= htmlspecialchars(__t('perpus.books.review_default_book', 'Judul Buku')) ?></p>
            </div>
            <button onclick="closeReviewModal()" class="rounded-lg p-1 text-slate-400 hover:text-white hover:bg-white/10 transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Form Tulis Ulasan -->
        <form method="POST" action="books.php" class="space-y-3 pb-4 border-b border-white/10">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="submit_review">
            <input type="hidden" name="book_id" id="reviewBookId">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.rating_label', 'Beri Bintang (1 - 5):')) ?></label>
                <div class="flex items-center gap-2">
                    <div id="starPicker" class="flex items-center gap-1.5 cursor-pointer text-xl text-amber-400">
                        <i class="fa-solid fa-star" data-val="1" onclick="setRating(1)"></i>
                        <i class="fa-solid fa-star" data-val="2" onclick="setRating(2)"></i>
                        <i class="fa-solid fa-star" data-val="3" onclick="setRating(3)"></i>
                        <i class="fa-solid fa-star" data-val="4" onclick="setRating(4)"></i>
                        <i class="fa-solid fa-star" data-val="5" onclick="setRating(5)"></i>
                    </div>
                    <span id="ratingLabel" class="text-xs font-bold text-amber-300 ml-2"><?= htmlspecialchars(__t('perpus.books.rating_5', '5 / 5 (Sangat Baik)')) ?></span>
                    <input type="hidden" name="rating" id="reviewRatingInput" value="5">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('perpus.books.review_field', 'Resensi / Ulasan Anda *')) ?></label>
                <textarea name="review_text" rows="2.5" required placeholder="<?= htmlspecialchars(__t('perpus.books.review_placeholder', 'Tuliskan kesan, intisari, atau rekomendasi buku ini untuk pembaca lain...'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs sm:text-sm text-white focus:border-teal-500 focus:outline-none transition"></textarea>
            </div>

            <div class="flex justify-end">
                <button type="submit" class="rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 px-4 py-2 text-xs font-bold shadow-md transition flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-paper-plane"></i> <?= htmlspecialchars(__t('perpus.books.submit_review', 'Kirim Ulasan')) ?>
                </button>
            </div>
        </form>

        <!-- Daftar Ulasan Pembaca Lain -->
        <div class="mt-4">
            <h4 class="text-xs font-bold text-slate-300 uppercase tracking-wider mb-2"><?= htmlspecialchars(__t('perpus.books.readers_reviews', 'Ulasan Pembaca:')) ?></h4>
            <div id="reviewsListContainer" class="space-y-2.5 max-h-56 overflow-y-auto pr-1">
                <div class="text-xs text-slate-400 text-center py-4"><?= htmlspecialchars(__t('perpus.books.loading_reviews', 'Memuat ulasan pembaca...')) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL DUTA LITERASI (TOP PEMBACA) -->
<div id="modalTopReaders" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
    <div class="relative w-full max-w-md rounded-3xl border border-amber-500/30 bg-gradient-to-b from-slate-900 to-slate-950 p-6 sm:p-8 shadow-2xl text-slate-100 my-8">
        <div class="flex items-center justify-between border-b border-white/10 pb-4 mb-4">
            <div class="flex items-center gap-2.5">
                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-500/20 text-amber-400">
                    <i class="fa-solid fa-trophy text-lg"></i>
                </div>
                <div>
                    <h3 class="text-lg font-black text-white"><?= htmlspecialchars(__t('perpus.books.leaderboard_title', 'Leaderboard Duta Literasi')) ?></h3>
                    <p class="text-xs text-amber-400 font-semibold"><?= htmlspecialchars(__t('perpus.books.leaderboard_subtitle', 'Top Peminjam & Pembaca Teraktif')) ?></p>
                </div>
            </div>
            <button onclick="document.getElementById('modalTopReaders').classList.add('hidden')" class="rounded-lg p-1 text-slate-400 hover:text-white transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="space-y-3">
            <?php if (empty($top_readers)): ?>
                <div class="text-center py-8 text-xs text-slate-400">
                    <?= htmlspecialchars(__t('perpus.books.leaderboard_empty', 'Belum ada data sirkulasi peminjaman untuk klasifikasi Duta Literasi.')) ?>
                </div>
            <?php else: ?>
                <?php foreach ($top_readers as $idx => $tr): 
                    $medal_color = match($idx) {
                        0 => 'bg-amber-500/20 text-amber-400 border-amber-500/40',
                        1 => 'bg-slate-300/20 text-slate-200 border-slate-300/40',
                        2 => 'bg-amber-700/20 text-amber-500 border-amber-700/40',
                        default => 'bg-slate-800 text-slate-400 border-white/5'
                    };
                ?>
                    <div class="flex items-center justify-between p-3 rounded-2xl border border-white/5 bg-white/[0.02] hover:bg-white/5 transition">
                        <div class="flex items-center gap-3">
                            <div class="flex h-8 w-8 items-center justify-center rounded-xl font-black text-xs border <?= $medal_color ?>">
                                #<?= $idx + 1 ?>
                            </div>
                            <div>
                                <div class="text-xs font-bold text-white"><?= htmlspecialchars($tr['name']) ?></div>
                                <div class="text-[10px] text-slate-400 flex items-center gap-1.5 mt-0.5">
                                    <span class="uppercase font-semibold text-teal-400"><?= htmlspecialchars($tr['role']) ?></span>
                                    <?php if (!empty($tr['class_name'])): ?>
                                        <span>• <?= htmlspecialchars($tr['class_name']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="text-right">
                            <span class="text-xs font-black text-amber-400"><?= (int)$tr['total_borrowed'] ?></span>
                            <span class="block text-[9px] text-slate-400"><?= htmlspecialchars(__t('perpus.books.books_read', 'buku dibaca')) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="mt-5 pt-3 border-t border-white/10 text-center">
            <p class="text-[11px] text-slate-400 italic">"<?= htmlspecialchars(__t('perpus.books.reading_quote', 'Membaca adalah jendela dunia. Tingkatkan frekuensi literasi Anda setiap pekan!')) ?>"</p>
        </div>
    </div>
</div>

<script>
function openReviewModal(bookId, bookTitle) {
    document.getElementById('reviewBookId').value = bookId;
    document.getElementById('reviewModalBookTitle').textContent = bookTitle;
    document.getElementById('reviewModal').classList.remove('hidden');

    // Fetch daftar ulasan via AJAX
    const container = document.getElementById('reviewsListContainer');
    container.innerHTML = '<div class="text-xs text-slate-400 text-center py-4"><i class="fa-solid fa-spinner fa-spin mr-1"></i> ' + <?= json_encode(__t('perpus.books.js_loading_reviews', 'Memuat ulasan...')) ?> + '</div>';

    fetch(`books.php?ajax_reviews=${bookId}`)
        .then(r => r.json())
        .then(data => {
            if (!data || data.length === 0) {
                container.innerHTML = '<div class="text-xs text-slate-500 text-center py-4 italic">' + <?= json_encode(__t('perpus.books.js_no_reviews', 'Belum ada ulasan untuk buku ini. Jadilah yang pertama memberikan review!')) ?> + '</div>';
            } else {
                container.innerHTML = data.map(rev => `
                    <div class="p-3 rounded-xl bg-slate-950 border border-white/5 space-y-1">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold text-white">${escapeHtml(rev.reviewer_name)}</span>
                            <div class="text-amber-400 text-[10px]">
                                ${'★'.repeat(rev.rating)}${'☆'.repeat(5 - rev.rating)}
                            </div>
                        </div>
                        <p class="text-xs text-slate-300 leading-relaxed">${escapeHtml(rev.review_text)}</p>
                        <div class="text-[9px] text-slate-500">${rev.created_at}</div>
                    </div>
                `).join('');
            }
        })
        .catch(err => {
            container.innerHTML = '<div class="text-xs text-rose-400 text-center py-4">' + <?= json_encode(__t('perpus.books.js_reviews_failed', 'Gagal memuat ulasan.')) ?> + '</div>';
        });
}

function closeReviewModal() {
    document.getElementById('reviewModal').classList.add('hidden');
}

function setRating(val) {
    document.getElementById('reviewRatingInput').value = val;
    const labels = {
        1: <?= json_encode(__t('perpus.books.rating_1', '1 / 5 (Kurang)')) ?>,
        2: <?= json_encode(__t('perpus.books.rating_2', '2 / 5 (Cukup)')) ?>,
        3: <?= json_encode(__t('perpus.books.rating_3', '3 / 5 (Lumayan)')) ?>,
        4: <?= json_encode(__t('perpus.books.rating_4', '4 / 5 (Bagus)')) ?>,
        5: <?= json_encode(__t('perpus.books.rating_5', '5 / 5 (Sangat Baik)')) ?>
    };
    document.getElementById('ratingLabel').textContent = labels[val] || (val + ' / 5');
    
    const stars = document.querySelectorAll('#starPicker i');
    stars.forEach(s => {
        const starVal = parseInt(s.getAttribute('data-val'));
        if (starVal <= val) {
            s.className = "fa-solid fa-star text-amber-400";
        } else {
            s.className = "fa-regular fa-star text-slate-600";
        }
    });
}

function escapeHtml(text) {
    if (!text) return '';
    const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
    return text.replace(/[&<>"']/g, m => map[m]);
}
</script>

<?php include __DIR__ . "/../includes/footer.php"; ?>
