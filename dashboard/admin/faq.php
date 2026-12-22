<?php
/**
 * Halaman Manajemen FAQ & Pusat Bantuan
 * Khusus Akun Role Administrator & Staf TU
 * Memungkinkan kontrol penuh: Tambah, Ubah, Hapus, Urutan Prioritas,
 * Status Publikasi, dan Monitoring Rating Kepuasan Pembaca.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator', 'staf']);

$user_id   = (int)$_SESSION['user_id'];
$user_role = $_SESSION['user_role'] ?? 'staf';
$school_info = getSchoolSettings($pdo);
$school_name = $school_info['school_name'] ?? 'Sekolah';

// Inisialisasi tabel FAQ
initFaqTables($pdo);

$message_alert = "";
$message_type  = "";

// -------------------------------------------------------------
// 1. TAMBAH FAQ BARU
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_faq') {
    if (!validateCsrfToken()) {
        $message_alert = __t('admin.faq.msg_invalid_csrf_reload', 'Token keamanan tidak valid. Silakan muat ulang.');
        $message_type  = "error";
    } else {
        $question  = trim($_POST['question'] ?? '');
        $category  = trim($_POST['category'] ?? 'Umum');
        $custom_cat = trim($_POST['custom_category'] ?? '');
        if ($category === 'lainnya' && $custom_cat !== '') {
            $category = $custom_cat;
        }
        $answer    = trim($_POST['answer'] ?? '');
        $order_num = (int)($_POST['order_num'] ?? 0);
        $is_pub    = isset($_POST['is_published']) ? 1 : 0;

        if ($question === '' || $answer === '') {
            $message_alert = __t('admin.faq.msg_fields_required', 'Pertanyaan dan Jawaban wajib diisi lengkap.');
            $message_type  = "error";
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO `faqs` (`category`, `question`, `answer`, `is_published`, `order_num`, `created_by`)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$category, $question, $answer, $is_pub, $order_num, $user_id]);
                logActivity($pdo, 'CREATE_FAQ', "Menambahkan FAQ baru kategori [{$category}]: " . mb_substr($question, 0, 80));

                $message_alert = __t('admin.faq.msg_created', 'Pertanyaan FAQ baru berhasil ditambahkan.');
                $message_type  = "success";
            } catch (Exception $e) {
                $message_alert = __tf('admin.faq.msg_create_failed', ['error' => $e->getMessage()], "Gagal menyimpan FAQ: " . $e->getMessage());
                $message_type  = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 2. EDIT FAQ
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_faq') {
    if (!validateCsrfToken()) {
        $message_alert = __t('admin.faq.msg_invalid_csrf_reload', 'Token keamanan tidak valid. Silakan muat ulang.');
        $message_type  = "error";
    } else {
        $faq_id    = (int)($_POST['faq_id'] ?? 0);
        $question  = trim($_POST['question'] ?? '');
        $category  = trim($_POST['category'] ?? 'Umum');
        $custom_cat = trim($_POST['custom_category'] ?? '');
        if ($category === 'lainnya' && $custom_cat !== '') {
            $category = $custom_cat;
        }
        $answer    = trim($_POST['answer'] ?? '');
        $order_num = (int)($_POST['order_num'] ?? 0);
        $is_pub    = isset($_POST['is_published']) ? 1 : 0;

        if ($faq_id <= 0 || $question === '' || $answer === '') {
            $message_alert = __t('admin.faq.msg_invalid_data', 'Data FAQ tidak valid atau tidak lengkap.');
            $message_type  = "error";
        } elseif (!getFaqById($pdo, $faq_id)) {
            $message_alert = __t('admin.faq.msg_not_found', 'Data FAQ yang akan diubah tidak ditemukan.');
            $message_type  = "error";
        } else {
            try {
                $stmt = $pdo->prepare("
                    UPDATE `faqs` 
                    SET `category` = ?, `question` = ?, `answer` = ?, `is_published` = ?, `order_num` = ?, `updated_by` = ?
                    WHERE `id` = ?
                ");
                $stmt->execute([$category, $question, $answer, $is_pub, $order_num, $user_id, $faq_id]);
                logActivity($pdo, 'UPDATE_FAQ', "Memperbarui FAQ ID #{$faq_id}: " . mb_substr($question, 0, 80));

                $message_alert = __t('admin.faq.msg_updated', 'Data FAQ berhasil diperbarui.');
                $message_type  = "success";
            } catch (Exception $e) {
                $message_alert = __tf('admin.faq.msg_update_failed', ['error' => $e->getMessage()], "Gagal memperbarui FAQ: " . $e->getMessage());
                $message_type  = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 3. TOGGLE STATUS PUBLIKASI
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_status') {
    if (!validateCsrfToken()) {
        $message_alert = __t('admin.faq.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type  = "error";
    } else {
        $faq_id = (int)($_POST['faq_id'] ?? 0);
        if ($faq_id > 0) {
            try {
                $stmt = $pdo->prepare("UPDATE `faqs` SET `is_published` = IF(`is_published` = 1, 0, 1), `updated_by` = ? WHERE `id` = ?");
                $stmt->execute([$user_id, $faq_id]);
                logActivity($pdo, 'TOGGLE_FAQ_STATUS', "Mengubah status publikasi FAQ ID #{$faq_id}");

                $message_alert = __t('admin.faq.msg_status_changed', 'Status publikasi FAQ berhasil diubah.');
                $message_type  = "success";
            } catch (Exception $e) {
                $message_alert = __tf('admin.faq.msg_status_failed', ['error' => $e->getMessage()], "Gagal mengubah status: " . $e->getMessage());
                $message_type  = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 4. HAPUS FAQ
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_faq') {
    if (!validateCsrfToken()) {
        $message_alert = __t('admin.faq.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type  = "error";
    } else {
        $faq_id = (int)($_POST['faq_id'] ?? 0);
        if ($faq_id > 0) {
            try {
                $stmt = $pdo->prepare("DELETE FROM `faqs` WHERE `id` = ?");
                $stmt->execute([$faq_id]);
                logActivity($pdo, 'DELETE_FAQ', "Menghapus FAQ ID #{$faq_id}");

                $message_alert = __t('admin.faq.msg_deleted', 'Pertanyaan FAQ berhasil dihapus permanen.');
                $message_type  = "success";
            } catch (Exception $e) {
                $message_alert = __tf('admin.faq.msg_delete_failed', ['error' => $e->getMessage()], "Gagal menghapus FAQ: " . $e->getMessage());
                $message_type  = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// 5. RESET STATISTIK RATING & VIEW
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_stats') {
    if (!validateCsrfToken()) {
        $message_alert = __t('admin.faq.msg_invalid_csrf', 'Token keamanan tidak valid.');
        $message_type  = "error";
    } else {
        $faq_id = (int)($_POST['faq_id'] ?? 0);
        if ($faq_id > 0) {
            try {
                $stmt = $pdo->prepare("UPDATE `faqs` SET `views_count` = 0, `helpful_yes` = 0, `helpful_no` = 0 WHERE `id` = ?");
                $stmt->execute([$faq_id]);
                logActivity($pdo, 'RESET_FAQ_STATS', "Mereset statistik view/rating FAQ ID #{$faq_id}");

                $message_alert = __t('admin.faq.msg_stats_reset', 'Statistik FAQ berhasil direset ke nol.');
                $message_type  = "success";
            } catch (Exception $e) {
                $message_alert = __tf('admin.faq.msg_stats_failed', ['error' => $e->getMessage()], "Gagal mereset statistik: " . $e->getMessage());
                $message_type  = "error";
            }
        }
    }
}

// -------------------------------------------------------------
// STATISTIK KONTROL FAQ
// -------------------------------------------------------------
$statTotal     = 0;
$statPublished = 0;
$statDraft     = 0;
$statViews     = 0;
$statYes       = 0;
$statNo        = 0;

try {
    $rowStats = $pdo->query("
        SELECT 
            COUNT(*) as total,
            SUM(IF(is_published = 1, 1, 0)) as published,
            SUM(IF(is_published = 0, 1, 0)) as draft,
            COALESCE(SUM(views_count), 0) as views,
            COALESCE(SUM(helpful_yes), 0) as helpful_yes,
            COALESCE(SUM(helpful_no), 0) as helpful_no
        FROM `faqs`
    ")->fetch();

    if ($rowStats) {
        $statTotal     = (int)$rowStats['total'];
        $statPublished = (int)$rowStats['published'];
        $statDraft     = (int)$rowStats['draft'];
        $statViews     = (int)$rowStats['views'];
        $statYes       = (int)$rowStats['helpful_yes'];
        $statNo        = (int)$rowStats['helpful_no'];
    }
} catch (Exception $e) {}

$totalVotes = $statYes + $statNo;
$helpfulRate = $totalVotes > 0 ? round(($statYes / $totalVotes) * 100) : 100;

// -------------------------------------------------------------
// PARAMETER FILTER & PENCARIAN TABEL
// -------------------------------------------------------------
$filterCat    = trim($_GET['cat'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');
$filterSearch = trim($_GET['search'] ?? '');

$where = [];
$params = [];

if ($filterCat !== '') {
    $where[] = "category = ?";
    $params[] = $filterCat;
}
if ($filterStatus === 'published') {
    $where[] = "is_published = 1";
} elseif ($filterStatus === 'draft') {
    $where[] = "is_published = 0";
}
if ($filterSearch !== '') {
    $where[] = "(question LIKE ? OR answer LIKE ?)";
    $params[] = "%{$filterSearch}%";
    $params[] = "%{$filterSearch}%";
}

$sqlFaqs = "SELECT * FROM `faqs`";
if (!empty($where)) {
    $sqlFaqs .= " WHERE " . implode(' AND ', $where);
}
$sqlFaqs .= " ORDER BY `order_num` ASC, `id` ASC";

$stmtFaqs = $pdo->prepare($sqlFaqs);
$stmtFaqs->execute($params);
$faqList = $stmtFaqs->fetchAll();

// Ambil daftar kategori yang ada untuk filter
$categoriesList = getFaqCategories($pdo);

$page_title = __t('admin.faq.page_title', 'Kelola FAQ & Pusat Bantuan');
require_once __DIR__ . '/../includes/header.php';
?>

<div class="space-y-6">

    <!-- ================= ALERT NOTIFIKASI ================= -->
    <?php if ($message_alert !== ''): ?>
        <div class="rounded-2xl p-4 flex items-center justify-between border <?= $message_type === 'success' ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-300' : 'bg-rose-500/10 border-rose-500/30 text-rose-300' ?>">
            <div class="flex items-center gap-3">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-rose-400' ?> text-lg"></i>
                <span class="text-xs sm:text-sm font-semibold"><?= htmlspecialchars($message_alert) ?></span>
            </div>
            <button type="button" onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white transition cursor-pointer">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>
    <?php endif; ?>

    <!-- ================= HEADER SECTION ================= -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-white/10 pb-5">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-gradient-to-tr from-teal-600 to-cyan-500 text-white shadow-md shadow-teal-500/20">
                    <i class="fa-solid fa-circle-question text-sm"></i>
                </span>
                <h1 class="text-xl sm:text-2xl font-black text-white tracking-tight"><?= htmlspecialchars(__t('admin.faq.title', 'Kelola FAQ & Pusat Bantuan')) ?></h1>
                <span class="text-[10px] font-extrabold uppercase px-2 py-0.5 rounded-full bg-teal-500/20 text-teal-300 border border-teal-500/30">
                    <?= htmlspecialchars(ucfirst($user_role)) ?>
                </span>
            </div>
            <p class="text-xs sm:text-sm text-slate-400">
                <?= htmlspecialchars(__t('admin.faq.subtitle', 'Atur pertanyaan umum yang tampil di halaman publik dan digunakan oleh Sentinel AI Live Chat.')) ?>
            </p>
        </div>

        <div class="flex items-center gap-2.5">
            <!-- Tautan ke Halaman Publik -->
            <a href="../../faq.php" target="_blank" class="inline-flex items-center gap-2 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2.5 text-xs font-semibold text-slate-200 transition">
                <i class="fa-solid fa-arrow-up-right-from-square text-xs text-teal-400"></i>
                <span><?= htmlspecialchars(__t('admin.faq.view_public_page', 'Lihat Halaman Publik')) ?></span>
            </a>

            <!-- Tombol Tambah FAQ -->
            <button type="button" 
                    onclick="openCreateModal()" 
                    class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-teal-600 via-emerald-600 to-teal-500 hover:from-teal-500 hover:to-emerald-500 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-teal-600/30 transition cursor-pointer active:scale-95">
                <i class="fa-solid fa-plus text-xs"></i>
                <span><?= htmlspecialchars(__t('admin.faq.add_question', 'Tambah Pertanyaan')) ?></span>
            </button>
        </div>
    </div>

    <!-- ================= METRIK STATISTIK ================= -->
    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3.5 sm:gap-4">
        <!-- Total FAQ -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-md">
            <div class="flex items-center justify-between text-slate-400 mb-2">
                <span class="text-xs font-semibold"><?= htmlspecialchars(__t('admin.faq.stat_total', 'Total FAQ')) ?></span>
                <i class="fa-solid fa-list-check text-teal-400 text-sm"></i>
            </div>
            <p class="text-2xl font-black text-white"><?= number_format($statTotal) ?></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.faq.stat_total_hint', 'Pertanyaan terdaftar')) ?></p>
        </div>

        <!-- Aktif / Publikasi -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-md">
            <div class="flex items-center justify-between text-slate-400 mb-2">
                <span class="text-xs font-semibold"><?= htmlspecialchars(__t('admin.faq.stat_published', 'Aktif Publik')) ?></span>
                <i class="fa-solid fa-globe text-emerald-400 text-sm"></i>
            </div>
            <p class="text-2xl font-black text-emerald-400"><?= number_format($statPublished) ?></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.faq.stat_published_hint', 'Tampil di portal')) ?></p>
        </div>

        <!-- Draft / Arsip -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-md">
            <div class="flex items-center justify-between text-slate-400 mb-2">
                <span class="text-xs font-semibold"><?= htmlspecialchars(__t('admin.faq.stat_draft', 'Draft / Tersembunyi')) ?></span>
                <i class="fa-solid fa-eye-slash text-amber-400 text-sm"></i>
            </div>
            <p class="text-2xl font-black text-amber-400"><?= number_format($statDraft) ?></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.faq.stat_draft_hint', 'Belum dipublikasikan')) ?></p>
        </div>

        <!-- Total Views -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-md">
            <div class="flex items-center justify-between text-slate-400 mb-2">
                <span class="text-xs font-semibold"><?= htmlspecialchars(__t('admin.faq.stat_views', 'Total Pembacaan')) ?></span>
                <i class="fa-solid fa-eye text-cyan-400 text-sm"></i>
            </div>
            <p class="text-2xl font-black text-cyan-400"><?= number_format($statViews) ?></p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= htmlspecialchars(__t('admin.faq.stat_views_hint', 'Akumulasi klik baca')) ?></p>
        </div>

        <!-- Rasio Kepuasan -->
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-md col-span-2 sm:col-span-1">
            <div class="flex items-center justify-between text-slate-400 mb-2">
                <span class="text-xs font-semibold"><?= htmlspecialchars(__t('admin.faq.stat_satisfaction', 'Kepuasan Pembaca')) ?></span>
                <i class="fa-solid fa-thumbs-up text-rose-400 text-sm"></i>
            </div>
            <p class="text-2xl font-black text-white"><?= $helpfulRate ?>%</p>
            <p class="text-[11px] text-slate-500 mt-0.5"><?= $statYes ?> 👍 vs <?= $statNo ?> 👎</p>
        </div>
    </div>

    <!-- ================= FILTER & SEARCH BAR ================= -->
    <div class="rounded-2xl border border-white/10 bg-slate-900/70 p-4 backdrop-blur-md">
        <form method="GET" action="faq.php" class="flex flex-col md:flex-row items-center gap-3">
            <!-- Pencarian Kata Kunci -->
            <div class="relative flex-1 w-full">
                <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-500 text-xs"></i>
                <input type="text" 
                       name="search" 
                       value="<?= htmlspecialchars($filterSearch) ?>"
                       placeholder="<?= htmlspecialchars(__t('admin.faq.search_placeholder', 'Cari berdasarkan pertanyaan atau isi jawaban...'), ENT_QUOTES, 'UTF-8') ?>" 
                       class="w-full rounded-xl border border-white/10 bg-slate-950/60 pl-9 pr-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition">
            </div>

            <!-- Filter Kategori -->
            <div class="w-full md:w-56">
                <select name="cat" class="w-full rounded-xl border border-white/10 bg-slate-950/60 px-3 py-2.5 text-xs text-white focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition cursor-pointer">
                    <option value=""><?= htmlspecialchars(__t('admin.faq.filter_all_categories', 'Semua Kategori')) ?></option>
                    <?php foreach ($categoriesList as $cl): ?>
                        <option value="<?= htmlspecialchars($cl['category']) ?>" <?= $filterCat === $cl['category'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cl['category']) ?> (<?= (int)$cl['total'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Filter Status -->
            <div class="w-full md:w-44">
                <select name="status" class="w-full rounded-xl border border-white/10 bg-slate-950/60 px-3 py-2.5 text-xs text-white focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition cursor-pointer">
                    <option value=""><?= htmlspecialchars(__t('admin.faq.filter_all_status', 'Semua Status')) ?></option>
                    <option value="published" <?= $filterStatus === 'published' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.faq.filter_published', 'Publikasi Saja')) ?></option>
                    <option value="draft" <?= $filterStatus === 'draft' ? 'selected' : '' ?>><?= htmlspecialchars(__t('admin.faq.filter_draft', 'Draft Saja')) ?></option>
                </select>
            </div>

            <!-- Tombol Submit & Reset -->
            <div class="flex items-center gap-2 w-full md:w-auto">
                <button type="submit" class="w-full md:w-auto px-4 py-2.5 rounded-xl bg-teal-600 hover:bg-teal-500 text-xs font-bold text-white transition cursor-pointer shadow-md shadow-teal-600/20">
                    <i class="fa-solid fa-filter mr-1.5"></i> <?= htmlspecialchars(__t('admin.faq.filter_button', 'Filter')) ?>
                </button>
                <?php if ($filterSearch !== '' || $filterCat !== '' || $filterStatus !== ''): ?>
                    <a href="faq.php" class="p-2.5 rounded-xl bg-white/5 hover:bg-white/10 border border-white/10 text-slate-400 hover:text-white transition cursor-pointer" title="<?= htmlspecialchars(__t('admin.faq.reset_filter', 'Reset Filter'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="fa-solid fa-rotate-left text-xs"></i>
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- ================= TABEL DAFTAR FAQ ================= -->
    <div class="rounded-3xl border border-white/10 bg-slate-900/80 backdrop-blur-xl shadow-2xl overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs text-slate-300">
                <thead class="border-b border-white/10 bg-white/[0.02] text-[11px] font-bold uppercase tracking-wider text-slate-400">
                    <tr>
                        <th class="py-3.5 px-4 w-16 text-center"><?= htmlspecialchars(__t('admin.faq.col_order', 'Urutan')) ?></th>
                        <th class="py-3.5 px-4"><?= htmlspecialchars(__t('admin.faq.col_question', 'Pertanyaan & Cuplikan Jawaban')) ?></th>
                        <th class="py-3.5 px-4 w-36"><?= htmlspecialchars(__t('admin.faq.col_category', 'Kategori')) ?></th>
                        <th class="py-3.5 px-4 w-28 text-center"><?= htmlspecialchars(__t('admin.faq.col_status', 'Status')) ?></th>
                        <th class="py-3.5 px-4 w-32 text-center"><?= htmlspecialchars(__t('admin.faq.col_views_rating', 'Dilihat / Rating')) ?></th>
                        <th class="py-3.5 px-4 w-36 text-center"><?= htmlspecialchars(__t('admin.faq.col_actions', 'Aksi')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-white/5">
                    <?php if (empty($faqList)): ?>
                        <tr>
                            <td colspan="6" class="py-12 text-center text-slate-500">
                                <i class="fa-solid fa-circle-question text-3xl mb-2 text-slate-600"></i>
                                <p class="text-sm font-semibold text-slate-400"><?= htmlspecialchars(__t('admin.faq.empty_title', 'Tidak ada pertanyaan FAQ yang cocok.')) ?></p>
                                <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.faq.empty_desc', 'Coba sesuaikan kata kunci pencarian atau tambahkan pertanyaan baru.')) ?></p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($faqList as $row): ?>
                            <?php
                            $rowId = (int)$row['id'];
                            $isPub = (int)$row['is_published'] === 1;
                            $answerPreview = strip_tags(str_replace("\n", " ", $row['answer']));
                            if (mb_strlen($answerPreview) > 110) {
                                $answerPreview = mb_substr($answerPreview, 0, 110) . '...';
                            }
                            ?>
                            <tr class="hover:bg-white/[0.02] transition">
                                <!-- Urutan -->
                                <td class="py-3.5 px-4 text-center font-bold text-slate-400">
                                    <span class="inline-flex h-6 w-6 items-center justify-center rounded-lg bg-white/5 text-xs text-slate-300">
                                        <?= (int)$row['order_num'] ?>
                                    </span>
                                </td>

                                <!-- Pertanyaan & Jawaban -->
                                <td class="py-3.5 px-4">
                                    <h4 class="font-bold text-white text-sm hover:text-teal-300 transition">
                                        <?= htmlspecialchars($row['question']) ?>
                                    </h4>
                                    <p class="text-xs text-slate-400 mt-1 leading-relaxed">
                                        <?= htmlspecialchars($answerPreview) ?>
                                    </p>
                                </td>

                                <!-- Kategori -->
                                <td class="py-3.5 px-4">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-teal-500/10 text-teal-300 border border-teal-500/20">
                                        <i class="fa-solid fa-tag text-[9px]"></i>
                                        <span><?= htmlspecialchars($row['category']) ?></span>
                                    </span>
                                </td>

                                <!-- Status Publikasi -->
                                <td class="py-3.5 px-4 text-center">
                                    <form method="POST" action="faq.php" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="faq_id" value="<?= $rowId ?>">
                                        <button type="submit" 
                                                class="px-2.5 py-1 rounded-full text-[10px] font-bold border transition cursor-pointer <?= $isPub ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30 hover:bg-emerald-500/25' : 'bg-slate-800 text-slate-400 border-white/10 hover:bg-slate-700' ?>"
                                                title="<?= htmlspecialchars(__t('admin.faq.toggle_status_hint', 'Klik untuk beralih status'), ENT_QUOTES, 'UTF-8') ?>">
                                            <?= $isPub ? htmlspecialchars(__t('admin.faq.status_published', '● Publikasi')) : htmlspecialchars(__t('admin.faq.status_draft', '○ Draft')) ?>
                                        </button>
                                    </form>
                                </td>

                                <!-- Dilihat & Rating -->
                                <td class="py-3.5 px-4 text-center">
                                    <div class="flex flex-col items-center gap-0.5">
                                        <span class="font-semibold text-slate-200">
                                            <i class="fa-solid fa-eye text-[10px] text-cyan-400 mr-1"></i><?= number_format((int)$row['views_count']) ?>
                                        </span>
                                        <span class="text-[10px] text-slate-400">
                                            <span class="text-emerald-400 font-bold"><?= (int)$row['helpful_yes'] ?>👍</span> / 
                                            <span class="text-rose-400 font-bold"><?= (int)$row['helpful_no'] ?>👎</span>
                                        </span>
                                    </div>
                                </td>

                                <!-- Aksi -->
                                <td class="py-3.5 px-4 text-center">
                                    <div class="inline-flex items-center gap-1">
                                        <!-- Edit Modal Trigger -->
                                        <button type="button" 
                                                onclick='openEditModal(<?= json_encode($row, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                class="p-2 rounded-xl text-slate-400 hover:text-teal-300 hover:bg-teal-500/10 transition cursor-pointer" 
                                                title="<?= htmlspecialchars(__t('admin.faq.edit_question', 'Ubah Pertanyaan'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-pen-to-square text-xs"></i>
                                        </button>

                                        <!-- Pratinjau di Publik -->
                                        <a href="../../faq.php#faq_card_<?= $rowId ?>" target="_blank" 
                                           class="p-2 rounded-xl text-slate-400 hover:text-cyan-300 hover:bg-cyan-500/10 transition" 
                                            title="<?= htmlspecialchars(__t('admin.faq.preview_public', 'Lihat Pratinjau Publik'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-arrow-up-right-from-square text-xs"></i>
                                        </a>

                                        <!-- Hapus Trigger -->
                                        <button type="button" 
                                                onclick="openDeleteModal(<?= $rowId ?>, <?= htmlspecialchars(json_encode($row['question'])) ?>)" 
                                                class="p-2 rounded-xl text-slate-400 hover:text-rose-400 hover:bg-rose-500/10 transition cursor-pointer" 
                                                title="<?= htmlspecialchars(__t('admin.faq.delete_question', 'Hapus Pertanyaan'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-trash-can text-xs"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- ================= MODAL TAMBAH FAQ ================= -->
<div id="modalCreateFaq" class="hidden fixed inset-0 z-[1000] flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm animate-fade-in">
    <div class="relative w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-plus text-teal-400 text-xs"></i>
                <span><?= htmlspecialchars(__t('admin.faq.create_modal_title', 'Tambah Pertanyaan Baru')) ?></span>
            </h3>
            <button type="button" onclick="closeCreateModal()" class="text-slate-400 hover:text-white transition cursor-pointer">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <form method="POST" action="faq.php" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <input type="hidden" name="action" value="create_faq">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_question', 'Pertanyaan (Judul)')) ?> <span class="text-rose-400">*</span></label>
                <input type="text" 
                       name="question" 
                       required 
                       placeholder="<?= htmlspecialchars(__t('admin.faq.form_question_placeholder', 'Contoh: Bagaimana cara mengecek tagihan SPP bulanan?'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_category', 'Kategori')) ?></label>
                    <select name="category" 
                            id="createCategorySelect"
                            onchange="checkCustomCategory('create')"
                            class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition cursor-pointer">
                        <option value="PPDB Online"><?= htmlspecialchars(__t('admin.faq.cat_ppdb', 'PPDB Online')) ?></option>
                        <option value="Keuangan & SPP"><?= htmlspecialchars(__t('admin.faq.cat_finance', 'Keuangan & SPP')) ?></option>
                        <option value="Akademik & Nilai"><?= htmlspecialchars(__t('admin.faq.cat_academic', 'Akademik & Nilai')) ?></option>
                        <option value="Layanan Umum & TU"><?= htmlspecialchars(__t('admin.faq.cat_general', 'Layanan Umum & TU')) ?></option>
                        <option value="Bantuan Teknis & Akun"><?= htmlspecialchars(__t('admin.faq.cat_technical', 'Bantuan Teknis & Akun')) ?></option>
                        <option value="Fasilitas & Ekskul"><?= htmlspecialchars(__t('admin.faq.cat_facilities', 'Fasilitas & Ekskul')) ?></option>
                        <option value="lainnya"><?= htmlspecialchars(__t('admin.faq.cat_create_new', '+ Buat Kategori Baru...')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_order', 'Urutan Prioritas Tampil')) ?></label>
                    <input type="number" 
                           name="order_num" 
                           value="0" 
                           min="0"
                           class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition">
                </div>
            </div>

            <!-- Custom Category Input (Tersembunyi secara default) -->
            <div id="createCustomCatBox" class="hidden">
                <label class="block text-xs font-semibold text-teal-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_new_category', 'Nama Kategori Baru')) ?> <span class="text-rose-400">*</span></label>
                <input type="text" 
                       name="custom_category" 
                       id="createCustomCatInput"
                       placeholder="<?= htmlspecialchars(__t('admin.faq.form_new_category_placeholder', 'Contoh: Kurikulum Merdeka'), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-full rounded-xl border border-teal-500/30 bg-teal-500/10 px-3.5 py-2 text-xs text-white placeholder-slate-400 focus:outline-none transition">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_answer', 'Penjelasan Jawaban')) ?> <span class="text-rose-400">*</span></label>
                <textarea name="answer" 
                          rows="5" 
                          required 
                          placeholder="<?= htmlspecialchars(__t('admin.faq.form_answer_placeholder', 'Jelaskan jawaban secara rinci dan jelas. Anda dapat menggunakan format bold dengan **teks** dan baris baru.'), ENT_QUOTES, 'UTF-8') ?>"
                          class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition leading-relaxed"></textarea>
                <span class="text-[10px] text-slate-500"><?= htmlspecialchars(__t('admin.faq.form_answer_tip', 'Tips: Gunakan **teks tebal** untuk menekankan kata kunci penting.')) ?></span>
            </div>

            <div class="flex items-center gap-2 pt-1">
                <input type="checkbox" name="is_published" id="createIsPublished" checked value="1" class="rounded border-white/10 text-teal-600 focus:ring-teal-500 cursor-pointer">
                <label for="createIsPublished" class="text-xs text-slate-300 cursor-pointer select-none">
                    <?= htmlspecialchars(__t('admin.faq.form_publish_now', 'Publikasikan langsung agar tampil di halaman FAQ publik dan Live Chat')) ?>
                </label>
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-white/10">
                <button type="button" onclick="closeCreateModal()" class="px-4 py-2.5 rounded-xl bg-white/5 hover:bg-white/10 text-xs font-semibold text-slate-300 transition cursor-pointer">
                    <?= htmlspecialchars(__t('admin.faq.cancel', 'Batal')) ?>
                </button>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-teal-600 via-emerald-600 to-teal-500 hover:from-teal-500 hover:to-emerald-500 text-xs font-bold text-white shadow-lg shadow-teal-600/30 transition cursor-pointer">
                    <?= htmlspecialchars(__t('admin.faq.save_question', 'Simpan Pertanyaan')) ?>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ================= MODAL EDIT FAQ ================= -->
<div id="modalEditFaq" class="hidden fixed inset-0 z-[1000] flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm animate-fade-in">
    <div class="relative w-full max-w-xl rounded-3xl border border-white/10 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between border-b border-white/10 pb-3">
            <h3 class="text-base font-bold text-white flex items-center gap-2">
                <i class="fa-solid fa-pen-to-square text-teal-400 text-xs"></i>
                <span><?= htmlspecialchars(__t('admin.faq.edit_modal_title', 'Ubah Pertanyaan FAQ')) ?></span>
            </h3>
            <button type="button" onclick="closeEditModal()" class="text-slate-400 hover:text-white transition cursor-pointer">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <form method="POST" action="faq.php" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <input type="hidden" name="action" value="edit_faq">
            <input type="hidden" name="faq_id" id="editFaqId" value="0">

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_question', 'Pertanyaan (Judul)')) ?> <span class="text-rose-400">*</span></label>
                <input type="text" 
                       name="question" 
                       id="editQuestionInput"
                       required 
                       class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_category', 'Kategori')) ?></label>
                    <select name="category" 
                            id="editCategorySelect"
                            onchange="checkCustomCategory('edit')"
                            class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition cursor-pointer">
                        <option value="PPDB Online"><?= htmlspecialchars(__t('admin.faq.cat_ppdb', 'PPDB Online')) ?></option>
                        <option value="Keuangan & SPP"><?= htmlspecialchars(__t('admin.faq.cat_finance', 'Keuangan & SPP')) ?></option>
                        <option value="Akademik & Nilai"><?= htmlspecialchars(__t('admin.faq.cat_academic', 'Akademik & Nilai')) ?></option>
                        <option value="Layanan Umum & TU"><?= htmlspecialchars(__t('admin.faq.cat_general', 'Layanan Umum & TU')) ?></option>
                        <option value="Bantuan Teknis & Akun"><?= htmlspecialchars(__t('admin.faq.cat_technical', 'Bantuan Teknis & Akun')) ?></option>
                        <option value="Fasilitas & Ekskul"><?= htmlspecialchars(__t('admin.faq.cat_facilities', 'Fasilitas & Ekskul')) ?></option>
                        <option value="lainnya"><?= htmlspecialchars(__t('admin.faq.cat_custom', '+ Kategori Kustom...')) ?></option>
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_order_short', 'Urutan Prioritas')) ?></label>
                    <input type="number" 
                           name="order_num" 
                           id="editOrderNumInput"
                           min="0"
                           class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition">
                </div>
            </div>

            <!-- Custom Category Input Edit -->
            <div id="editCustomCatBox" class="hidden">
                <label class="block text-xs font-semibold text-teal-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_custom_category', 'Nama Kategori Kustom')) ?></label>
                <input type="text" 
                       name="custom_category" 
                       id="editCustomCatInput"
                       class="w-full rounded-xl border border-teal-500/30 bg-teal-500/10 px-3.5 py-2 text-xs text-white placeholder-slate-400 focus:outline-none transition">
            </div>

            <div>
                <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.faq.form_answer', 'Penjelasan Jawaban')) ?> <span class="text-rose-400">*</span></label>
                <textarea name="answer" 
                          id="editAnswerInput"
                          rows="5" 
                          required 
                          class="w-full rounded-xl border border-white/10 bg-slate-950/70 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition leading-relaxed"></textarea>
            </div>

            <div class="flex items-center gap-2 pt-1">
                <input type="checkbox" name="is_published" id="editIsPublished" value="1" class="rounded border-white/10 text-teal-600 focus:ring-teal-500 cursor-pointer">
                <label for="editIsPublished" class="text-xs text-slate-300 cursor-pointer select-none">
                    <?= htmlspecialchars(__t('admin.faq.form_published_active', 'Status Publikasi Aktif (Tampil di portal)')) ?>
                </label>
            </div>

            <div class="flex items-center justify-between pt-3 border-t border-white/10">
                <button type="button" onclick="submitResetStats()" class="text-xs text-slate-500 hover:text-amber-400 transition cursor-pointer">
                    <i class="fa-solid fa-rotate-left mr-1"></i> <?= htmlspecialchars(__t('admin.faq.reset_stats', 'Reset Statistik View & Rating')) ?>
                </button>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="closeEditModal()" class="px-4 py-2.5 rounded-xl bg-white/5 hover:bg-white/10 text-xs font-semibold text-slate-300 transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.faq.cancel', 'Batal')) ?>
                    </button>
                    <button type="submit" class="px-5 py-2.5 rounded-xl bg-teal-600 hover:bg-teal-500 text-xs font-bold text-white transition cursor-pointer shadow-md shadow-teal-600/30">
                        <?= htmlspecialchars(__t('admin.faq.update_faq', 'Perbarui FAQ')) ?>
                    </button>
                </div>
            </div>
        </form>

        <!-- Form tersembunyi reset statistik -->
        <form id="formResetFaqStats" method="POST" action="faq.php" class="hidden">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <input type="hidden" name="action" value="reset_stats">
            <input type="hidden" name="faq_id" id="resetFaqId" value="0">
        </form>
    </div>
</div>

<!-- ================= MODAL HAPUS FAQ ================= -->
<div id="modalDeleteFaq" class="hidden fixed inset-0 z-[1000] flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm animate-fade-in">
    <div class="relative w-full max-w-md rounded-3xl border border-rose-500/20 bg-slate-900 p-6 shadow-2xl space-y-4">
        <div class="flex items-center gap-3 text-rose-400">
            <div class="flex h-10 w-10 items-center justify-center rounded-2xl bg-rose-500/10 border border-rose-500/20">
                <i class="fa-solid fa-triangle-exclamation text-lg"></i>
            </div>
            <div>
                <h3 class="text-sm sm:text-base font-bold text-white"><?= htmlspecialchars(__t('admin.faq.delete_modal_title', 'Konfirmasi Hapus FAQ')) ?></h3>
                <p class="text-xs text-slate-400"><?= htmlspecialchars(__t('admin.faq.delete_modal_warning', 'Tindakan ini tidak dapat dibatalkan.')) ?></p>
            </div>
        </div>

        <p class="text-xs text-slate-300 leading-relaxed">
            <?= htmlspecialchars(__t('admin.faq.delete_modal_confirm', 'Apakah Anda yakin ingin menghapus pertanyaan:')) ?> <br>
            <strong id="deleteQuestionText" class="text-white mt-1 block"></strong>
        </p>

        <form method="POST" action="faq.php" class="flex items-center justify-end gap-2.5 pt-3 border-t border-white/10">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <input type="hidden" name="action" value="delete_faq">
            <input type="hidden" name="faq_id" id="deleteFaqId" value="0">

            <button type="button" onclick="closeDeleteModal()" class="px-4 py-2.5 rounded-xl bg-white/5 hover:bg-white/10 text-xs font-semibold text-slate-300 transition cursor-pointer">
                <?= htmlspecialchars(__t('admin.faq.cancel', 'Batal')) ?>
            </button>
            <button type="submit" class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-xs font-bold text-white shadow-lg shadow-rose-600/30 transition cursor-pointer">
                <?= htmlspecialchars(__t('admin.faq.delete_permanent', 'Ya, Hapus Permanen')) ?>
            </button>
        </form>
    </div>
</div>

<script>
// 1. Modal Create
function openCreateModal() {
    document.getElementById('modalCreateFaq').classList.remove('hidden');
}
function closeCreateModal() {
    document.getElementById('modalCreateFaq').classList.add('hidden');
}

// 2. Modal Edit
function openEditModal(row) {
    document.getElementById('editFaqId').value = row.id;
    document.getElementById('resetFaqId').value = row.id;
    document.getElementById('editQuestionInput').value = row.question;
    document.getElementById('editAnswerInput').value = row.answer;
    document.getElementById('editOrderNumInput').value = row.order_num;
    document.getElementById('editIsPublished').checked = (parseInt(row.is_published) === 1);

    const sel = document.getElementById('editCategorySelect');
    let matched = false;
    for (let opt of sel.options) {
        if (opt.value === row.category) {
            opt.selected = true;
            matched = true;
            break;
        }
    }
    if (!matched) {
        sel.value = 'lainnya';
        document.getElementById('editCustomCatBox').classList.remove('hidden');
        document.getElementById('editCustomCatInput').value = row.category;
    } else {
        document.getElementById('editCustomCatBox').classList.add('hidden');
        document.getElementById('editCustomCatInput').value = '';
    }

    document.getElementById('modalEditFaq').classList.remove('hidden');
}
function closeEditModal() {
    document.getElementById('modalEditFaq').classList.add('hidden');
}

// 3. Modal Delete
function openDeleteModal(id, questionText) {
    document.getElementById('deleteFaqId').value = id;
    document.getElementById('deleteQuestionText').textContent = '"' + questionText + '"';
    document.getElementById('modalDeleteFaq').classList.remove('hidden');
}
function closeDeleteModal() {
    document.getElementById('modalDeleteFaq').classList.add('hidden');
}

// 4. Custom Category Check
function checkCustomCategory(mode) {
    const sel = document.getElementById(mode + 'CategorySelect');
    const box = document.getElementById(mode + 'CustomCatBox');
    const input = document.getElementById(mode + 'CustomCatInput');
    if (sel && box) {
        if (sel.value === 'lainnya') {
            box.classList.remove('hidden');
            if (input) input.focus();
        } else {
            box.classList.add('hidden');
        }
    }
}

// 5. Reset Stats Prompt
function submitResetStats() {
    if (confirm(<?= json_encode(__t('admin.faq.js_confirm_reset', 'Apakah Anda yakin ingin mereset jumlah pembacaan (views) dan rating kepuasan FAQ ini ke 0?')) ?>)) {
        document.getElementById('formResetFaqStats').submit();
    }
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

