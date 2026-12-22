<?php
/**
 * Konsol Manajemen Live Chat Real-time
 * Dashboard Administrator & Staf TU untuk memantau, merespons, dan mengelola 
 * obrolan langsung dari pengunjung publik (sebelum login) serta civitas sekolah (sesudah login).
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/database.php";

requireRole(['administrator', 'staf']);

$user_id   = (int)$_SESSION['user_id'];
$user_name = $_SESSION['user_name'] ?? 'Petugas';
$user_role = $_SESSION['user_role'] ?? 'staf';

$school_info = function_exists('getSchoolSettings') ? getSchoolSettings($pdo) : [];
$school_name = $school_info['school_name'] ?? 'Sekolah';

// Inisialisasi tabel defensif
initLiveChatTables($pdo);

// CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Tindakan POST synchronous jika ada (misal: Hapus sesi dari admin)
$message_alert = '';
$message_type  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!validateCsrfToken()) {
        $message_alert = __t('admin.live_chat.csrf_invalid', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        $message_type  = 'error';
    } else {
        $post_action = $_POST['action'];

        if ($post_action === 'delete_session' && $user_role === 'administrator') {
            $sess_id = (int)($_POST['session_id'] ?? 0);
            if ($sess_id > 0) {
                try {
                    $stmt_del = $pdo->prepare("DELETE FROM live_chat_sessions WHERE id = ?");
                    $stmt_del->execute([$sess_id]);
                    logActivity($pdo, 'DELETE_LIVE_CHAT', "Menghapus sesi live chat ID $sess_id");
                    $message_alert = __t('admin.live_chat.session_deleted', 'Sesi live chat berhasil dihapus.');
                    $message_type  = "success";
                } catch (Exception $e) {
                    $message_alert = __tf('admin.live_chat.delete_failed', ['error' => $e->getMessage()], 'Gagal menghapus sesi: :error');
                    $message_type  = "error";
                }
            }
        } elseif ($post_action === 'bulk_close') {
            try {
                $pdo->exec("UPDATE live_chat_sessions SET status = 'closed', updated_at = NOW() WHERE status = 'active'");
                logActivity($pdo, 'CLOSE_ALL_LIVE_CHAT', "Menandai seluruh sesi live chat aktif sebagai selesai");
                $message_alert = __t('admin.live_chat.all_closed', 'Seluruh sesi aktif telah ditandai selesai.');
                $message_type  = "success";
            } catch (Exception $e) {
                $message_alert = __tf('admin.live_chat.update_failed', ['error' => $e->getMessage()], 'Gagal memperbarui status: :error');
                $message_type  = "error";
            }
        }
    }
}

// Statistik Singkat
$totalSessions = (int)$pdo->query("SELECT COUNT(*) FROM live_chat_sessions")->fetchColumn();
$activeSessions = (int)$pdo->query("SELECT COUNT(*) FROM live_chat_sessions WHERE status = 'active'")->fetchColumn();
$unreadMessages = (int)$pdo->query("SELECT COUNT(*) FROM live_chat_messages WHERE is_read = 0 AND sender_type IN ('guest', 'user')")->fetchColumn();
$guestSessions  = (int)$pdo->query("SELECT COUNT(*) FROM live_chat_sessions WHERE user_id IS NULL")->fetchColumn();
$userSessions   = (int)$pdo->query("SELECT COUNT(*) FROM live_chat_sessions WHERE user_id IS NOT NULL")->fetchColumn();

$page_title = __t('admin.live_chat.page_title', 'Layanan Live Chat Masuk');
require_once __DIR__ . "/../includes/header.php";
?>

<div class="space-y-6">

    <!-- HEADER & STATS CARD -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2.5">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-gradient-to-tr from-teal-600 via-emerald-600 to-cyan-500 text-white shadow-lg shadow-teal-500/25">
                    <i class="fa-solid fa-headset text-lg"></i>
                </span>
                <div>
                    <h1 class="text-xl sm:text-2xl font-extrabold text-white tracking-tight"><?= htmlspecialchars(__t('admin.live_chat.title', 'Konsol Live Chat Masuk')) ?></h1>
                    <p class="text-xs text-slate-400">
                        <?= htmlspecialchars(__t('admin.live_chat.subtitle', 'Pusat obrolan langsung realtime dari pengunjung publik (sebelum login) dan civitas sekolah (sesudah login).')) ?>
                    </p>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2.5">
            <!-- Tombol Modal Pengaturan AI -->
            <button type="button" 
                    onclick="openLocalAiSettingsModal()" 
                    class="inline-flex items-center gap-1.5 rounded-xl border border-indigo-500/30 bg-indigo-500/10 hover:bg-indigo-500/20 px-3.5 py-2 text-xs font-semibold text-indigo-300 transition cursor-pointer shadow-sm shadow-indigo-500/10">
                <i class="fa-solid fa-robot text-xs text-indigo-400"></i>
                <span><?= htmlspecialchars(__t('admin.live_chat.ai_settings', 'Pengaturan AI')) ?></span>
            </button>

            <button type="button" 
                    onclick="fetchSessionList(true)" 
                    class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3.5 py-2 text-xs font-semibold text-slate-200 transition cursor-pointer">
                <i id="btnRefreshIcon" class="fa-solid fa-rotate text-xs"></i>
                <span><?= htmlspecialchars(__t('admin.live_chat.refresh', 'Segarkan')) ?></span>
            </button>

            <?php if ($user_role === 'administrator'): ?>
                <form method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('admin.live_chat.confirm_close_all', 'Tandai seluruh sesi obrolan aktif sebagai Selesai?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <input type="hidden" name="action" value="bulk_close">
                    <button type="submit" class="inline-flex items-center gap-1.5 rounded-xl border border-rose-500/30 bg-rose-500/10 hover:bg-rose-500/20 px-3.5 py-2 text-xs font-semibold text-rose-300 transition cursor-pointer">
                        <i class="fa-solid fa-check-double text-xs"></i>
                        <span><?= htmlspecialchars(__t('admin.live_chat.close_all', 'Selesaikan Semua')) ?></span>
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Alert Notifikasi -->
    <?php if (!empty($message_alert)): ?>
        <div class="rounded-2xl border p-4 text-xs font-medium flex items-center justify-between <?= $message_type === 'success' ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300' : 'border-rose-500/30 bg-rose-500/10 text-rose-300' ?>">
            <div class="flex items-center gap-2">
                <i class="fa-solid <?= $message_type === 'success' ? 'fa-circle-check text-emerald-400' : 'fa-triangle-exclamation text-rose-400' ?> text-sm"></i>
                <span><?= htmlspecialchars($message_alert) ?></span>
            </div>
            <button type="button" onclick="this.parentElement.remove()" class="text-slate-400 hover:text-white">&times;</button>
        </div>
    <?php endif; ?>

    <!-- STATS COUNTER -->
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 sm:gap-4">
        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-xl">
            <div class="flex items-center justify-between">
                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.stat_unread', 'Pesan Belum Dibaca')) ?></p>
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-rose-500/20 text-rose-400 text-xs">
                    <i class="fa-solid fa-envelope"></i>
                </span>
            </div>
            <p id="statUnreadCount" class="text-2xl font-black text-rose-400 mt-2"><?= $unreadMessages ?></p>
            <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.live_chat.stat_unread_sub', 'Butuh respon segera')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-xl">
            <div class="flex items-center justify-between">
                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.stat_active', 'Sesi Aktif')) ?></p>
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-teal-500/20 text-teal-400 text-xs">
                    <i class="fa-solid fa-comments"></i>
                </span>
            </div>
            <p id="statActiveCount" class="text-2xl font-black text-teal-400 mt-2"><?= $activeSessions ?></p>
            <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.live_chat.stat_active_sub', 'Obrolan sedang berlangsung')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-xl">
            <div class="flex items-center justify-between">
                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.stat_guest', 'Tamu (Sebelum Login)')) ?></p>
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-amber-500/20 text-amber-400 text-xs">
                    <i class="fa-solid fa-user-tag"></i>
                </span>
            </div>
            <p class="text-2xl font-black text-amber-300 mt-2"><?= $guestSessions ?></p>
            <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.live_chat.stat_guest_sub', 'Pengunjung & Calon Siswa')) ?></p>
        </div>

        <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-4 backdrop-blur-xl">
            <div class="flex items-center justify-between">
                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.stat_users', 'Civitas Terdaftar')) ?></p>
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-blue-500/20 text-blue-400 text-xs">
                    <i class="fa-solid fa-graduation-cap"></i>
                </span>
            </div>
            <p class="text-2xl font-black text-blue-400 mt-2"><?= $userSessions ?></p>
            <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.live_chat.stat_users_sub', 'Siswa, Guru, Staf, Ortu')) ?></p>
        </div>
    </div>

    <!-- MAIN TWO-COLUMN LIVE CHAT DESK -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 min-h-[620px] h-[calc(100vh-280px)]">

        <!-- KOLOM KIRI: DAFTAR PERCAKAPAN (lg:col-span-4) -->
        <div class="lg:col-span-4 flex flex-col rounded-3xl border border-white/10 bg-slate-900/70 backdrop-blur-xl overflow-hidden shadow-xl">
            
            <!-- Filter & Search Bar -->
            <div class="p-3.5 border-b border-white/10 space-y-2.5 bg-slate-950/40">
                <div class="relative">
                    <input type="text" 
                           id="searchChatQuery" 
                           placeholder="<?= htmlspecialchars(__t('admin.live_chat.search_placeholder', 'Cari nama, email, pesan...'), ENT_QUOTES, 'UTF-8') ?>" 
                           oninput="debounceSearch()"
                           class="w-full rounded-xl border border-white/10 bg-white/5 pl-9 pr-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none transition">
                    <i class="fa-solid fa-magnifying-glass absolute left-3 top-2.5 text-xs text-slate-500"></i>
                </div>

                <!-- Tab Filter Kategori -->
                <div class="flex items-center gap-1 overflow-x-auto no-scrollbar pb-0.5 text-[11px]">
                    <button type="button" onclick="setSessionFilter('all', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-bold bg-teal-600 text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_all', 'Semua')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('needs_human', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-rose-500/10 text-rose-300 hover:text-white transition cursor-pointer flex items-center gap-1">
                        <i class="fa-solid fa-triangle-exclamation text-[10px]"></i> <?= htmlspecialchars(__t('admin.live_chat.filter_needs_human', 'Butuh Petugas')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('mine', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_mine', 'Obrolan Saya')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('unclaimed', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_unclaimed', 'Antrean Bebas')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('unread', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_unread', 'Belum Dibaca')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('active', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_active', 'Aktif')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('guest', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_guest', 'Tamu')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('user', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_user', 'Civitas')) ?>
                    </button>
                    <button type="button" onclick="setSessionFilter('closed', this)" class="session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer">
                        <?= htmlspecialchars(__t('admin.live_chat.filter_closed', 'Selesai')) ?>
                    </button>
                </div>
            </div>

            <!-- List Sesi Percakapan (Scrollable) -->
            <div id="sessionListContainer" class="flex-1 overflow-y-auto divide-y divide-white/5">
                <div class="p-8 text-center text-xs text-slate-500">
                    <i class="fa-solid fa-spinner fa-spin text-lg text-teal-400 mb-2"></i>
                    <p><?= htmlspecialchars(__t('admin.live_chat.loading_sessions', 'Memuat daftar live chat...')) ?></p>
                </div>
            </div>

            <!-- Footer Kolom Kiri -->
            <div class="p-3 border-t border-white/10 bg-slate-950/60 flex items-center justify-between text-[11px] text-slate-500">
                <span id="sessionListCountText"><?= htmlspecialchars(__tf('admin.live_chat.sessions_count', ['count' => 0], ':count obrolan')) ?></span>
                <span class="flex items-center gap-1 text-emerald-400">
                    <span class="h-2 w-2 rounded-full bg-emerald-400 animate-pulse"></span>
                    <span><?= htmlspecialchars(__t('admin.live_chat.polling_active', 'Realtime Polling Aktif')) ?></span>
                </span>
            </div>

        </div>

        <!-- KOLOM KANAN: RUANG CHAT & BALASAN ADMIN (lg:col-span-8) -->
        <div class="lg:col-span-8 flex flex-col rounded-3xl border border-white/10 bg-slate-900/70 backdrop-blur-xl overflow-hidden shadow-xl">
            
            <!-- STATE A: KOSONG (Belum Ada Sesi Dipilih) -->
            <div id="chatEmptyState" class="flex-1 flex flex-col items-center justify-center p-8 text-center">
                <div class="h-20 w-20 rounded-3xl border border-white/10 bg-white/5 flex items-center justify-center text-3xl text-slate-600 mb-4">
                    <i class="fa-solid fa-comments"></i>
                </div>
                <h3 class="text-base font-bold text-white"><?= htmlspecialchars(__t('admin.live_chat.empty_title', 'Belum Ada Percakapan Dipilih')) ?></h3>
                <p class="text-xs text-slate-400 max-w-sm mt-1">
                    <?= htmlspecialchars(__t('admin.live_chat.empty_sub', 'Silakan pilih salah satu sesi obrolan di sebelah kiri untuk melihat percakapan lengkap dan membalas pengunjung.')) ?>
                </p>
            </div>

            <!-- STATE B: OBROLAN AKTIF -->
            <div id="chatActiveThread" class="hidden flex-1 flex flex-col min-h-0">
                
                <!-- 1. Header Lawan Bicara -->
                <div class="p-4 border-b border-white/10 bg-slate-950/60 flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="relative shrink-0">
                            <span id="threadAvatar" class="flex h-11 w-11 items-center justify-center rounded-2xl bg-teal-500/20 text-teal-400 text-lg font-bold border border-teal-500/30">
                                T
                            </span>
                            <span id="threadStatusIndicator" class="absolute -bottom-0.5 -right-0.5 h-3.5 w-3.5 rounded-full bg-emerald-400 border-2 border-slate-900"></span>
                        </div>

                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <h3 id="threadName" class="text-sm font-bold text-white truncate"><?= htmlspecialchars(__t('admin.live_chat.visitor_name', 'Nama Pengunjung')) ?></h3>
                                <span id="threadRoleBadge" class="text-[9px] font-extrabold px-2 py-0.5 rounded-full bg-slate-800 text-slate-300 border border-white/10 uppercase">
                                    <?= htmlspecialchars(__t('admin.live_chat.role_guest', 'Tamu')) ?>
                                </span>
                                <span id="threadDeptBadge" class="text-[9px] font-bold px-2 py-0.5 rounded-md bg-teal-500/10 text-teal-300 border border-teal-500/20">
                                    <?= htmlspecialchars(__t('admin.live_chat.dept_general', 'Layanan Umum')) ?>
                                </span>
                            </div>

                            <p id="threadContactInfo" class="text-[11px] text-slate-400 truncate mt-0.5">
                                email@domain.com • IP: 127.0.0.1
                            </p>
                        </div>
                    </div>

                    <!-- Tombol Aksi Cepat Header Chat -->
                    <div class="flex items-center gap-2 shrink-0">
                        <!-- Klaim / Tangani Obrolan (Agent Claiming) -->
                        <button type="button" 
                                id="btnThreadClaim" 
                                onclick="toggleCurrentSessionClaim()" 
                                class="inline-flex items-center gap-1.5 rounded-xl border border-teal-500/30 bg-teal-500/10 hover:bg-teal-500/20 px-3 py-1.5 text-xs font-semibold text-teal-300 transition cursor-pointer" 
                                title="<?= htmlspecialchars(__t('admin.live_chat.claim_title', 'Klaim penanganan sesi ini'), ENT_QUOTES, 'UTF-8') ?>">
                            <i id="threadClaimIcon" class="fa-solid fa-user-plus text-xs"></i>
                            <span id="threadClaimText"><?= htmlspecialchars(__t('admin.live_chat.claim_chat', 'Klaim Chat')) ?></span>
                        </button>

                        <!-- Toggle AI Sesi Ini (Ambil Alih / Serahkan ke AI) -->
                        <button type="button" 
                                id="btnThreadAiToggle" 
                                onclick="toggleCurrentSessionAi()" 
                                class="inline-flex items-center gap-1.5 rounded-xl border border-indigo-500/30 bg-indigo-500/10 hover:bg-indigo-500/20 px-3 py-1.5 text-xs font-semibold text-indigo-300 transition cursor-pointer" 
                                title="<?= htmlspecialchars(__t('admin.live_chat.ai_toggle_title', 'Ambil alih obrolan atau aktifkan AI kembali'), ENT_QUOTES, 'UTF-8') ?>">
                            <i id="threadAiIcon" class="fa-solid fa-robot text-xs text-indigo-400"></i>
                            <span id="threadAiText"><?= htmlspecialchars(__t('admin.live_chat.ai_active', 'AI Aktif')) ?></span>
                        </button>

                        <!-- Direct WhatsApp -->
                        <a id="btnThreadWa" href="#" target="_blank" class="hidden inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 hover:bg-emerald-500/20 px-3 py-1.5 text-xs font-semibold text-emerald-300 transition">
                            <i class="fa-brands fa-whatsapp"></i>
                            <span class="hidden sm:inline">WhatsApp</span>
                        </a>

                        <!-- Direct Email -->
                        <a id="btnThreadMail" href="#" class="hidden inline-flex items-center gap-1.5 rounded-xl border border-sky-500/30 bg-sky-500/10 hover:bg-sky-500/20 px-3 py-1.5 text-xs font-semibold text-sky-300 transition">
                            <i class="fa-solid fa-envelope"></i>
                            <span class="hidden sm:inline">Email</span>
                        </a>

                        <!-- Toggle Status (Selesaikan / Buka Kembali) -->
                        <button type="button" 
                                id="btnToggleStatus" 
                                onclick="toggleCurrentSessionStatus()"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition cursor-pointer">
                            <i id="btnStatusIcon" class="fa-solid fa-circle-check text-xs"></i>
                            <span id="btnStatusText"><?= htmlspecialchars(__t('admin.live_chat.status_done', 'Selesai')) ?></span>
                        </button>

                        <!-- Cetak Transkrip Arsip -->
                        <button type="button" 
                                onclick="printAdminChatTranscript()" 
                                class="inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-white/5 hover:bg-white/10 px-3 py-1.5 text-xs font-semibold text-slate-300 transition cursor-pointer" 
                                title="<?= htmlspecialchars(__t('admin.live_chat.print_title', 'Cetak Transkrip Obrolan'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-print text-xs"></i>
                            <span class="hidden sm:inline"><?= htmlspecialchars(__t('admin.live_chat.print', 'Cetak')) ?></span>
                        </button>

                        <?php if ($user_role === 'administrator'): ?>
                            <!-- Hapus Sesi -->
                            <form id="formDeleteCurrentSession" method="POST" onsubmit="return confirm(<?= htmlspecialchars(json_encode(__t('admin.live_chat.confirm_delete', 'Hapus percakapan ini secara permanen?')), ENT_QUOTES, 'UTF-8') ?>);" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <input type="hidden" name="action" value="delete_session">
                                <input type="hidden" name="session_id" id="deleteSessionId" value="0">
                                <button type="submit" class="p-2 rounded-xl text-slate-500 hover:text-rose-400 hover:bg-white/5 transition cursor-pointer" title="<?= htmlspecialchars(__t('admin.live_chat.delete_title', 'Hapus Permanen'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-trash-can text-xs"></i>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 2. Kontainer Riwayat Pesan (Scrollable) -->
                <div id="threadMessagesBox" class="flex-1 p-5 overflow-y-auto space-y-3.5 scroll-smooth bg-slate-950/20">
                    <!-- Pesan percakapan dirender via JavaScript -->
                </div>

                <!-- 3. Template Jawaban Cepat (Canned Responses) -->
                <div class="px-4 py-2 border-t border-white/5 bg-slate-950/40 flex items-center gap-2 overflow-x-auto no-scrollbar text-xs">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 shrink-0"><?= htmlspecialchars(__t('admin.live_chat.quick_templates', 'Template Cepat:')) ?></span>
                    <button type="button" onclick="insertCannedResponse('Halo, terima kasih telah menghubungi kami. Ada yang bisa kami bantu?')" class="shrink-0 px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 text-slate-300 hover:text-teal-300 border border-white/10 transition cursor-pointer text-[11px]">
                        👋 <?= htmlspecialchars(__t('admin.live_chat.canned_greeting', 'Salam Pembuka')) ?>
                    </button>
                    <button type="button" onclick="insertCannedResponse('Pendaftaran PPDB online dapat diakses melalui menu PPDB Online di halaman utama web kami.')" class="shrink-0 px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 text-slate-300 hover:text-teal-300 border border-white/10 transition cursor-pointer text-[11px]">
                        🎓 <?= htmlspecialchars(__t('admin.live_chat.canned_ppdb', 'Info PPDB')) ?>
                    </button>
                    <button type="button" onclick="insertCannedResponse('Untuk rincian tagihan dan konfirmasi pembayaran SPP, Anda dapat mengeceknya pada menu Keuangan di dashboard masing-masing.')" class="shrink-0 px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 text-slate-300 hover:text-teal-300 border border-white/10 transition cursor-pointer text-[11px]">
                        💳 <?= htmlspecialchars(__t('admin.live_chat.canned_fee', 'Biaya SPP')) ?>
                    </button>
                    <button type="button" onclick="insertCannedResponse('Layanan kantor Tata Usaha beroperasi hari Senin s.d. Jumat pukul 07.30 - 15.30 WIB.')" class="shrink-0 px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 text-slate-300 hover:text-teal-300 border border-white/10 transition cursor-pointer text-[11px]">
                        â° <?= htmlspecialchars(__t('admin.live_chat.canned_hours', 'Jam Kerja TU')) ?>
                    </button>
                    <button type="button" onclick="insertCannedResponse('Sama-sama, senang bisa membantu Anda. Jika ada pertanyaan lain, jangan ragu untuk menghubungi kami kembali!')" class="shrink-0 px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 text-slate-300 hover:text-teal-300 border border-white/10 transition cursor-pointer text-[11px]">
                        ✅ <?= htmlspecialchars(__t('admin.live_chat.canned_closing', 'Salam Penutup')) ?>
                    </button>
                </div>

                <!-- 4. Kotak Formulir Balasan Petugas -->
                <div class="p-4 border-t border-white/10 bg-slate-950/80 shrink-0">
                    <!-- Preview Lampiran Admin -->
                    <div id="adminAttachmentPreview" class="hidden mb-2 items-center justify-between text-xs text-teal-300 bg-teal-500/10 px-3.5 py-1.5 rounded-xl border border-teal-500/20">
                        <div class="flex items-center gap-2 truncate">
                            <i class="fa-solid fa-paperclip text-xs"></i>
                            <span id="adminAttachmentName" class="truncate font-medium">lampiran.jpg</span>
                        </div>
                        <button type="button" onclick="cancelAdminAttachment()" class="text-slate-400 hover:text-rose-400 transition cursor-pointer ml-2">
                            <i class="fa-solid fa-xmark text-xs"></i>
                        </button>
                    </div>

                    <form id="formAdminReply" onsubmit="handleSendAdminReply(event)" class="flex items-end gap-2.5">
                        <input type="file" id="adminAttachmentInput" class="hidden" accept="image/*,.pdf,.doc,.docx" onchange="handleAdminAttachmentSelected(this)">
                        
                        <!-- Tombol Lampiran Admin -->
                        <button type="button" 
                                onclick="document.getElementById('adminAttachmentInput').click()" 
                                class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl border border-white/10 bg-white/5 hover:bg-white/10 text-slate-400 hover:text-teal-300 transition cursor-pointer" 
                                title="<?= htmlspecialchars(__t('admin.live_chat.attachment_title', 'Kirim Berkas / Foto (Maks 5MB)'), ENT_QUOTES, 'UTF-8') ?>">
                            <i class="fa-solid fa-paperclip text-xs"></i>
                        </button>

                        <div class="relative flex-1">
                            <textarea id="adminReplyInput" 
                                      rows="2" 
                                      maxlength="3000"
                                      placeholder="<?= htmlspecialchars(__t('admin.live_chat.reply_placeholder', 'Ketik balasan untuk pengunjung ini... (Tekan Enter untuk mengirim, Shift+Enter untuk baris baru)'), ENT_QUOTES, 'UTF-8') ?>"
                                      onkeydown="handleAdminKeyDown(event)"
                                      class="w-full resize-none rounded-2xl border border-white/10 bg-white/5 px-4 py-3 text-xs text-white placeholder-slate-500 focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500 transition leading-relaxed"></textarea>
                        </div>

                        <button type="submit" 
                                id="btnAdminSend"
                                class="inline-flex items-center justify-center gap-2 rounded-2xl bg-gradient-to-tr from-teal-600 via-emerald-600 to-cyan-500 hover:from-teal-500 hover:to-cyan-400 px-5 py-3.5 text-xs font-bold text-white shadow-lg shadow-teal-500/25 transition cursor-pointer shrink-0">
                            <span><?= htmlspecialchars(__t('admin.live_chat.send', 'Kirim')) ?></span>
                            <i class="fa-solid fa-paper-plane text-xs"></i>
                        </button>
                    </form>
                    <p class="text-[10px] text-slate-500 mt-2 flex items-center justify-between">
                        <span><?= htmlspecialchars(__t('admin.live_chat.reply_hint', 'Balasan Anda akan langsung muncul di widget live chat pengunjung.')) ?></span>
                        <span><?= htmlspecialchars(__t('admin.live_chat.shift_enter', 'Shift+Enter untuk baris baru')) ?></span>
                    </p>
                </div>

            </div>

        </div>

    </div>

</div>

<!-- ================= MODAL PENGATURAN AI LIVE CHAT ================= -->
<div id="modalAiSettings" class="hidden fixed inset-0 z-[100050] overflow-y-auto bg-slate-950/80 backdrop-blur-md flex items-center justify-center p-4">
    <div class="relative w-full max-w-3xl rounded-3xl border border-white/10 bg-slate-900 shadow-2xl shadow-black/80 overflow-hidden animate-fade-in text-slate-100">
        
        <!-- Modal Header -->
        <div class="flex items-center justify-between border-b border-white/10 bg-slate-950/70 px-6 py-4">
            <div class="flex items-center gap-3">
                <span class="flex h-10 w-10 items-center justify-center rounded-2xl bg-gradient-to-br from-indigo-500/20 to-teal-500/20 text-indigo-400 border border-indigo-500/30 text-lg">
                    <i class="fa-solid fa-robot"></i>
                </span>
                <div>
                    <h3 class="text-sm font-bold text-white flex items-center gap-2">
                        <span><?= htmlspecialchars(__t('admin.live_chat.ai_modal_title', 'Pusat Kendali Kecerdasan Buatan (AI) Live Chat')) ?></span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-500/20 text-emerald-400 border border-emerald-500/30"><?= htmlspecialchars(__t('admin.live_chat.ai_nlp_active', 'Sentinel NLP Active')) ?></span>
                    </h3>
                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.ai_modal_sub', 'Konfigurasi mesin NLP mandiri in-house dan pelatihan pengetahuan')) ?></p>
                </div>
            </div>
            <button type="button" onclick="closeAiSettingsModal()" class="p-2 rounded-xl text-slate-400 hover:text-white hover:bg-white/5 transition cursor-pointer">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <!-- Tab Navigation -->
        <div class="flex items-center gap-2 border-b border-white/10 px-6 pt-3 bg-slate-950/40 overflow-x-auto no-scrollbar">
            <button type="button" onclick="switchAiTab('config')" id="tabBtnAiConfig" class="px-4 py-2 text-xs font-bold border-b-2 border-indigo-500 text-indigo-400 transition flex items-center gap-2 shrink-0">
                <i class="fa-solid fa-sliders text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.tab_config', 'Konfigurasi Mesin')) ?></span>
            </button>
            <button type="button" onclick="switchAiTab('nlp')" id="tabBtnAiNlp" class="px-4 py-2 text-xs font-semibold border-b-2 border-transparent text-slate-400 hover:text-slate-200 transition flex items-center gap-2 shrink-0">
                <i class="fa-solid fa-brain text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.tab_nlp', 'Sentinel NLP & Pelatihan')) ?></span>
            </button>
            <button type="button" onclick="switchAiTab('bench')" id="tabBtnAiBench" class="px-4 py-2 text-xs font-semibold border-b-2 border-transparent text-slate-400 hover:text-slate-200 transition flex items-center gap-2 shrink-0">
                <i class="fa-solid fa-flask text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.tab_bench', 'Uji Coba & CoT')) ?></span>
            </button>
            <button type="button" onclick="switchAiTab('feedback')" id="tabBtnAiFeedback" class="px-4 py-2 text-xs font-semibold border-b-2 border-transparent text-slate-400 hover:text-slate-200 transition flex items-center gap-2 shrink-0">
                <i class="fa-solid fa-thumbs-up text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.tab_feedback', 'Evaluasi Respon (RLHF)')) ?></span>
            </button>
        </div>

        <!-- Modal Body Content -->
        <div class="p-6 max-h-[72vh] overflow-y-auto space-y-5">
            
            <!-- ================= TAB 1: KONFIGURASI MESIN ================= -->
            <div id="aiTabContentConfig" class="space-y-4">
                <form id="formAiSettings" onsubmit="handleSaveAiSettings(event)" class="space-y-4">
                    <!-- Toggle Aktifkan AI Global -->
                    <div class="flex items-center justify-between p-3.5 rounded-2xl border border-white/10 bg-white/5">
                        <div>
                            <h4 class="text-xs font-bold text-white"><?= htmlspecialchars(__t('admin.live_chat.ai_enable', 'Aktifkan Respon Otomatis AI')) ?></h4>
                            <p class="text-[10px] text-slate-400 mt-0.5"><?= htmlspecialchars(__t('admin.live_chat.ai_enable_sub', 'AI akan otomatis menjawab pertanyaan pengunjung & civitas 24/7')) ?></p>
                        </div>
                        <label class="relative inline-flex items-center cursor-pointer">
                            <input type="checkbox" id="aiSettingEnabled" class="sr-only peer">
                            <div class="w-11 h-6 bg-slate-700 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-teal-500"></div>
                        </label>
                    </div>

                    <!-- Quick Preset Shortcuts -->
                    <div class="p-3.5 rounded-2xl bg-indigo-500/10 border border-indigo-500/25 space-y-2">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.ai_bot_name', 'Nama Asisten AI')) ?></label>
                            <input type="text" id="aiSettingBotName" placeholder="<?= htmlspecialchars(__t('admin.live_chat.ai_bot_name_placeholder', 'Contoh: AI Asisten Sekolah'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-white/5 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-indigo-500 focus:outline-none transition">
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.ai_engine', 'Mesin AI (100% Lokal)')) ?></label>
                            <div class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-slate-200 flex items-center gap-2">
                                <option value="local">⚡ <?= htmlspecialchars(__t('admin.live_chat.ai_engine_local', 'Sentinel NLP Mandiri Murni (100% In-House, Tanpa API Key Eksternal')) ?>
                            </div>
                        </div>
                    </div>

                    <!-- System Prompt / Persona -->
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block text-xs font-semibold text-slate-300"><?= htmlspecialchars(__t('admin.live_chat.ai_prompt_label', 'Instruksi Khusus / Persona AI')) ?></label>
                            <button type="button" onclick="insertSmartCotPrompt()" class="text-[10px] text-teal-400 hover:text-teal-300 transition flex items-center gap-1 cursor-pointer font-semibold">
                                <i class="fa-solid fa-wand-magic-sparkles"></i> <?= htmlspecialchars(__t('admin.live_chat.ai_prompt_template', 'Gunakan Template Prompt Cerdas (CoT & Multi-Intent)')) ?>
                            </button>
                        </div>
                        <textarea id="aiSettingPrompt" rows="3" placeholder="<?= htmlspecialchars(__t('admin.live_chat.ai_prompt_placeholder', 'Aturan tone suara atau petunjuk khusus untuk AI...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-white/5 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-indigo-500 focus:outline-none transition leading-relaxed"></textarea>
                        <p class="text-[10px] text-slate-500 mt-1"><?= htmlspecialchars(__t('admin.live_chat.ai_prompt_note', 'Sistem secara otomatis menyertakan data profil sekolah, kuota PPDB, daftar SPP, dan jam operasional TU dari database sebagai referensi jawaban.')) ?></p>
                    </div>

                    <div id="aiSettingsSaveAlert" class="hidden text-xs p-3 rounded-xl"></div>

                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-white/10">
                        <button type="button" onclick="closeAiSettingsModal()" class="px-4 py-2 rounded-xl text-xs font-semibold text-slate-400 hover:text-white hover:bg-white/5 transition">
                            <?= htmlspecialchars(__t('admin.live_chat.cancel', 'Batal')) ?>
                        </button>
                        <button type="submit" id="btnSaveAiSettings" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-gradient-to-r from-teal-600 to-indigo-600 hover:from-teal-500 hover:to-indigo-500 text-xs font-bold text-white shadow-md transition">
                            <i class="fa-solid fa-floppy-disk text-xs"></i>
                            <span><?= htmlspecialchars(__t('admin.live_chat.save_config', 'Simpan Konfigurasi')) ?></span>
                        </button>
                    </div>
                </form>
            </div>

            <!-- ================= TAB 2: SENTINEL NLP & PELATIHAN ================= -->
            <div id="aiTabContentNlp" class="hidden space-y-5">
                <!-- Statistik Mesin NLP -->
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div class="p-3.5 rounded-2xl border border-white/10 bg-white/5 text-center">
                        <span class="block text-[10px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.live_chat.nlp_status', 'Status NLP')) ?></span>
                        <span id="nlpStatStatus" class="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-400 mt-1">
                            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                            <span><?= htmlspecialchars(__t('admin.live_chat.nlp_online', 'Online')) ?></span>
                        </span>
                    </div>
                    <div class="p-3.5 rounded-2xl border border-white/10 bg-white/5 text-center">
                        <span class="block text-[10px] font-semibold text-slate-400 uppercase tracking-wider">Total Intents</span>
                        <span id="nlpStatIntents" class="text-sm font-bold text-indigo-300 mt-1 block">-</span>
                    </div>
                    <div class="p-3.5 rounded-2xl border border-white/10 bg-white/5 text-center">
                        <span class="block text-[10px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.live_chat.nlp_patterns', 'Pola Pertanyaan')) ?></span>
                        <span id="nlpStatPatterns" class="text-sm font-bold text-teal-300 mt-1 block">-</span>
                    </div>
                    <div class="p-3.5 rounded-2xl border border-white/10 bg-white/5 text-center">
                        <span class="block text-[10px] font-semibold text-slate-400 uppercase tracking-wider"><?= htmlspecialchars(__t('admin.live_chat.nlp_learned', 'Terpelajari')) ?></span>
                        <span id="nlpStatLearned" class="text-sm font-bold text-amber-300 mt-1 block">-</span>
                    </div>
                </div>

                <!-- Form Pelatihan Mandiri (Self-Learning) -->
                <div class="p-4 rounded-2xl border border-indigo-500/30 bg-indigo-950/20 space-y-3">
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-bold text-indigo-300 flex items-center gap-2">
                            <i class="fa-solid fa-graduation-cap text-indigo-400"></i>
                            <span><?= htmlspecialchars(__t('admin.live_chat.train_title', 'Latih Pengetahuan AI Mandiri (Self-Learning Q&A)')) ?></span>
                        </h4>
                        <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.train_note', 'Tersimpan permanen di engine/data/knowledge.json')) ?></span>
                    </div>
                    <p class="text-[11px] text-slate-300 leading-relaxed">
                        <?= htmlspecialchars(__t('admin.live_chat.train_desc', 'Ajarkan pola pertanyaan baru dan jawaban resmi spesifik untuk sekolah Anda. Mesin Sentinel NLP akan otomatis mengekstrak kata kunci dan melakukan pencocokan semantik Skip-Gram & TF-IDF.')) ?>
                    </p>

                    <form id="formTeachNlp" onsubmit="handleTeachNlp(event)" class="space-y-3 pt-1">
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.train_question_label', 'Pertanyaan / Kata Kunci Baru')) ?></label>
                            <input type="text" id="teachQuestionInput" required placeholder="<?= htmlspecialchars(__t('admin.live_chat.train_question_placeholder', 'Contoh: apakah ada beasiswa prestasi untuk siswa baru?'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-indigo-500 focus:outline-none transition">
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.train_answer_label', 'Jawaban Resmi AI')) ?></label>
                            <textarea id="teachAnswerInput" required rows="3" placeholder="<?= htmlspecialchars(__t('admin.live_chat.train_answer_placeholder', 'Tuliskan jawaban lengkap yang ingin disampaikan oleh AI saat pertanyaan tersebut diajukan...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-indigo-500 focus:outline-none transition leading-relaxed"></textarea>
                        </div>
                        <div id="teachAlertBox" class="hidden text-xs p-3 rounded-xl"></div>
                        <div class="flex justify-end">
                            <button type="submit" id="btnTeachSubmit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-xs font-bold text-white shadow transition">
                                <i class="fa-solid fa-plus text-xs"></i>
                                <span><?= htmlspecialchars(__t('admin.live_chat.train_submit', 'Ajarkan ke Otak AI')) ?></span>
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Antrean Pertanyaan Belum Terjawab (Auto-Learning) -->
                <div class="p-4 rounded-2xl border border-amber-500/30 bg-amber-950/10 space-y-3">
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-bold text-amber-300 flex items-center gap-2">
                            <i class="fa-solid fa-inbox text-amber-400"></i>
                            <span><?= htmlspecialchars(__t('admin.live_chat.queue_title', 'Antrean Pertanyaan Belum Terjawab')) ?></span>
                        </h4>
                        <button type="button" onclick="loadLearningQueue()" class="text-[11px] text-amber-400 hover:text-amber-300 transition flex items-center gap-1">
                            <i class="fa-solid fa-rotate text-[10px]"></i> <?= htmlspecialchars(__t('admin.live_chat.refresh', 'Segarkan')) ?>
                        </button>
                    </div>
                    <p class="text-[11px] text-slate-300 leading-relaxed">
                        <?= htmlspecialchars(__t('admin.live_chat.queue_desc', 'Pertanyaan yang tidak dikenali Sentinel AI dikumpulkan otomatis. Tinjau, isi jawaban resmi, lalu setujui agar AI mempelajarinya. Tidak ada jawaban yang diajarkan tanpa persetujuan staf.')) ?>
                    </p>
                    <div id="nlpLearningQueueContainer" class="max-h-64 overflow-y-auto space-y-2 text-xs text-slate-400">
                        <div class="text-center py-3 text-slate-500 text-xs"><?= htmlspecialchars(__t('admin.live_chat.queue_loading', 'Memuat antrean...')) ?></div>
                    </div>
                </div>

                <!-- Daftar Pengetahuan Terpelajari -->
                <div class="space-y-2">
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-bold text-slate-200 flex items-center gap-2">
                            <i class="fa-solid fa-list-check text-slate-400"></i>
                            <span><?= htmlspecialchars(__t('admin.live_chat.learned_title', 'Daftar Pengetahuan Hasil Pelatihan Mandiri')) ?></span>
                        </h4>
                        <button type="button" onclick="loadNlpStatsAndLearned()" class="text-[11px] text-indigo-400 hover:text-indigo-300 transition flex items-center gap-1">
                            <i class="fa-solid fa-rotate text-[10px]"></i> <?= htmlspecialchars(__t('admin.live_chat.refresh', 'Segarkan')) ?>
                        </button>
                    </div>
                    <div id="nlpLearnedListContainer" class="p-3 rounded-2xl border border-white/10 bg-slate-950/60 max-h-48 overflow-y-auto space-y-2 text-xs text-slate-400">
                        <div class="text-center py-4 text-slate-500 text-xs"><?= htmlspecialchars(__t('admin.live_chat.learned_loading', 'Memuat daftar pengetahuan...')) ?></div>
                    </div>
                </div>

                <!-- Basis Dokumen Referensi (Document RAG) -->
                <div class="p-4 rounded-2xl border border-cyan-500/20 bg-cyan-950/10 space-y-3">
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-bold text-cyan-300 flex items-center gap-1.5">
                            <i class="fa-solid fa-file-lines text-xs"></i>
                            <span><?= htmlspecialchars(__t('admin.live_chat.rag_title', 'Basis Dokumen Referensi Sekolah (Document RAG)')) ?></span>
                        </h4>
                        <span class="text-[10px] text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.rag_note', 'Diindeks otomatis per potongan (chunk) ke MySQL')) ?></span>
                    </div>
                    <p class="text-[11px] text-slate-300 leading-relaxed">
                        <?= htmlspecialchars(__t('admin.live_chat.rag_desc1', 'Unggah file teks (')) ?><code class="text-cyan-300">.txt / .md / .csv</code><?= htmlspecialchars(__t('admin.live_chat.rag_desc2', ') atau tempel teks panduan resmi (mis. Tata Tertib, Panduan PPDB, Jadwal Ujian) agar Sentinel AI dapat merujuk isinya saat menjawab pengunjung.')) ?>
                    </p>

                    <form id="formIngestRagDoc" onsubmit="handleIngestRagDoc(event)" class="space-y-3 pt-1">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.rag_doc_title', 'Judul Dokumen')) ?></label>
                                <input type="text" id="ragDocTitleInput" required placeholder="<?= htmlspecialchars(__t('admin.live_chat.rag_doc_title_placeholder', 'Contoh: Panduan Tata Tertib Siswa 2026'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-cyan-500 focus:outline-none transition">
                            </div>
                            <div>
                                <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.rag_file_label', 'Unggah File Teks (Opsional, Maks. 2 MB)')) ?></label>
                                <input type="file" id="ragDocFileInput" accept=".txt,.md,.csv,.json" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-1.5 text-xs text-slate-300 file:mr-3 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-semibold file:bg-cyan-500/20 file:text-cyan-300 hover:file:bg-cyan-500/30 transition">
                            </div>
                        </div>
                        <div>
                            <label class="block text-[11px] font-semibold text-slate-300 mb-1"><?= htmlspecialchars(__t('admin.live_chat.rag_content_label', 'Isi Dokumen (Kosongkan jika mengunggah file)')) ?></label>
                            <textarea id="ragDocContentInput" rows="3" placeholder="<?= htmlspecialchars(__t('admin.live_chat.rag_content_placeholder', 'Tempel teks dokumen referensi sekolah di sini...'), ENT_QUOTES, 'UTF-8') ?>" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2 text-xs text-white placeholder-slate-500 focus:border-cyan-500 focus:outline-none transition leading-relaxed"></textarea>
                        </div>
                        <div id="ragDocAlertBox" class="hidden text-xs p-3 rounded-xl"></div>
                        <div class="flex justify-end">
                            <button type="submit" id="btnRagDocSubmit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-cyan-600 hover:bg-cyan-500 text-xs font-bold text-white shadow transition">
                                <i class="fa-solid fa-cloud-arrow-up text-xs"></i>
                                <span><?= htmlspecialchars(__t('admin.live_chat.rag_submit', 'Indeks ke Document RAG')) ?></span>
                            </button>
                        </div>
                    </form>

                    <div class="pt-2 space-y-2">
                        <div class="flex items-center justify-between">
                            <h5 class="text-[11px] font-bold text-slate-200 flex items-center gap-1.5">
                                <i class="fa-solid fa-folder-open text-cyan-400"></i>
                                <span><?= htmlspecialchars(__t('admin.live_chat.rag_docs_title', 'Dokumen Terindeks Aktif')) ?></span>
                            </h5>
                            <button type="button" onclick="loadNlpRagDocs()" class="text-[11px] text-cyan-400 hover:text-cyan-300 transition flex items-center gap-1">
                                <i class="fa-solid fa-rotate text-[10px]"></i> <?= htmlspecialchars(__t('admin.live_chat.refresh', 'Segarkan')) ?>
                            </button>
                        </div>
                        <div id="nlpRagDocsContainer" class="p-3 rounded-2xl border border-white/10 bg-slate-950/60 max-h-44 overflow-y-auto space-y-2 text-xs text-slate-400">
                            <div class="text-center py-3 text-slate-500 text-xs"><?= htmlspecialchars(__t('admin.live_chat.rag_docs_loading', 'Memuat daftar dokumen RAG...')) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ================= TAB 3: UJI COBA & CHAIN OF THOUGHT ================= -->
            <div id="aiTabContentBench" class="hidden space-y-4">
                <div>
                    <h4 class="text-xs font-bold text-indigo-300 flex items-center gap-1.5 mb-1">
                        <i class="fa-solid fa-flask text-xs"></i>
                        <span>Live Test Bench & Cognitive Inspector</span>
                    </h4>
                    <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.bench_desc', 'Uji coba penalaran Sentinel NLP secara langsung dan inspeksi alur berpikir (Chain of Thought), analisis sentimen, serta waktu inferensi.')) ?></p>
                </div>

                <!-- Pintasan Pertanyaan Populer -->
                <div class="flex flex-wrap gap-1.5 items-center">
                    <span class="text-[10px] text-slate-500 font-semibold mr-1"><?= htmlspecialchars(__t('admin.live_chat.bench_quick', 'Contoh Cepat:')) ?></span>
                    <button type="button" onclick="setAiTestQuery('Bagaimana syarat dan alur PPDB online?')" class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 border border-white/10 text-[10px] text-slate-300 transition">📋 <?= htmlspecialchars(__t('admin.live_chat.bench_ppdb', 'Info PPDB')) ?></button>
                    <button type="button" onclick="setAiTestQuery('Berapa rincian biaya SPP dan metode pembayarannya?')" class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 border border-white/10 text-[10px] text-slate-300 transition">💳 <?= htmlspecialchars(__t('admin.live_chat.bench_fee', 'Tagihan SPP')) ?></button>
                    <button type="button" onclick="setAiTestQuery('Kapan jam operasional pelayanan kantor TU?')" class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 border border-white/10 text-[10px] text-slate-300 transition">â° <?= htmlspecialchars(__t('admin.live_chat.bench_hours', 'Jam TU')) ?></button>
                    <button type="button" onclick="setAiTestQuery('Hitung 250000 * 3')" class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 border border-white/10 text-[10px] text-slate-300 transition">🧮 <?= htmlspecialchars(__t('admin.live_chat.bench_math', 'Matematika')) ?></button>
                    <button type="button" onclick="setAiTestQuery('Saya merasa sangat lelah dan sedih hari ini')" class="px-2.5 py-1 rounded-lg bg-white/5 hover:bg-white/10 border border-white/10 text-[10px] text-slate-300 transition">â¤ï¸ <?= htmlspecialchars(__t('admin.live_chat.bench_empathy', 'Empati Afektif')) ?></button>
                    <button type="button" onclick="setAiTestQuery('Bagaimana alur pendaftaran PPDB online dan berapa rincian biaya SPP serta jam buka pelayanan TU?')" class="px-2.5 py-1 rounded-lg bg-indigo-500/20 hover:bg-indigo-500/30 border border-indigo-500/30 text-[10px] text-indigo-300 transition font-medium">🔀 <?= htmlspecialchars(__t('admin.live_chat.bench_multi', 'Kalimat Majemuk (Multi-Intent)')) ?></button>
                    <button type="button" onclick="setAiTestQuery('Uang gedung mahal tapi fasilitas kelas banyak yang rusak')" class="px-2.5 py-1 rounded-lg bg-rose-500/20 hover:bg-rose-500/30 border border-rose-500/30 text-[10px] text-rose-300 transition font-medium">⚠ï¸ <?= htmlspecialchars(__t('admin.live_chat.bench_complaint', 'Komplain & Sarkasme')) ?></button>
                </div>

                <!-- Input Uji AI -->
                <div class="flex items-center gap-2">
                    <input type="text" id="aiTestQueryInput" placeholder="<?= htmlspecialchars(__t('admin.live_chat.bench_placeholder', 'Ketik pertanyaan untuk diuji oleh Sentinel NLP...'), ENT_QUOTES, 'UTF-8') ?>" class="flex-1 rounded-xl border border-white/10 bg-slate-950 px-3.5 py-2.5 text-xs text-white placeholder-slate-500 focus:border-indigo-500 focus:outline-none transition">
                    <button type="button" onclick="executeAiSimulation()" id="btnExecuteAiTest" class="px-4 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-xs font-bold text-white transition shrink-0 flex items-center gap-1.5 shadow">
                        <i class="fa-solid fa-play text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.bench_submit', 'Uji AI')) ?></span>
                    </button>
                </div>

                <!-- Box Hasil Respon & Inspeksi Chain of Thought -->
                <div id="aiTestResultBox" class="hidden p-4 rounded-2xl border border-indigo-500/25 bg-slate-950/80 space-y-3 text-xs">
                    <!-- Dinamis terisi melalui executeAiSimulation -->
                </div>
            </div>

            <!-- ================= TAB 4: EVALUASI FEEDBACK BOT (RLHF LOOP) ================= -->
            <div id="aiTabContentFeedback" class="hidden space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 p-4 rounded-2xl bg-white/5 border border-white/10">
                    <div>
                        <h4 class="text-xs font-bold text-teal-300 flex items-center gap-1.5 mb-1">
                            <i class="fa-solid fa-thumbs-up text-xs"></i>
                            <span><?= htmlspecialchars(__t('admin.live_chat.feedback_title', 'Evaluasi Umpan Balik Pengunjung (RLHF Loop)')) ?></span>
                        </h4>
                        <p class="text-[11px] text-slate-400"><?= htmlspecialchars(__t('admin.live_chat.feedback_desc', 'Pantau rating kepuasan pengunjung terhadap balasan bot AI dan sempurnakan respon yang dinilai kurang tepat.')) ?></p>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="px-3 py-1.5 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-xs flex items-center gap-1.5">
                            <i class="fa-solid fa-thumbs-up"></i>
                            <span id="statFeedbackLikes" class="font-bold">0</span> <span><?= htmlspecialchars(__t('admin.live_chat.feedback_likes', 'Suka')) ?></span>
                        </div>
                        <div class="px-3 py-1.5 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-300 text-xs flex items-center gap-1.5">
                            <i class="fa-solid fa-thumbs-down"></i>
                            <span id="statFeedbackDislikes" class="font-bold">0</span> <span><?= htmlspecialchars(__t('admin.live_chat.feedback_dislikes', 'Kurang Tepat')) ?></span>
                        </div>
                    </div>
                </div>

                <div class="space-y-2">
                    <div class="text-[11px] font-bold text-slate-300 flex items-center justify-between">
                        <span><?= htmlspecialchars(__t('admin.live_chat.feedback_list_title', 'Daftar Balasan yang Membutuhkan Koreksi (Downvoted):')) ?></span>
                        <button type="button" onclick="loadAiFeedbackEval()" class="text-teal-400 hover:text-teal-300 text-[10px] flex items-center gap-1 transition cursor-pointer">
                            <i class="fa-solid fa-rotate-right"></i> <?= htmlspecialchars(__t('admin.live_chat.refresh', 'Segarkan')) ?>
                        </button>
                    </div>
                    <div id="aiFeedbackListContainer" class="space-y-2.5 max-h-[40vh] overflow-y-auto pr-1">
                        <div class="p-6 text-center text-xs text-slate-500"><?= htmlspecialchars(__t('admin.live_chat.feedback_loading', 'Memuat data evaluasi...')) ?></div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- JAVASCRIPT KONSOL REALTIME OPERATOR -->
<script>
(function() {
    const API_URL           = '../../api/live_support.php';
    let CSRF_TOKEN          = <?= json_encode($_SESSION['csrf_token']) ?>;
    const CURRENT_USER_ID   = <?= $user_id ?>;
    const CURRENT_USER_NAME = <?= json_encode($user_name) ?>;
    const CURRENT_USER_ROLE = <?= json_encode($user_role) ?>;

    let currentFilter = 'all';
    let searchQuery = '';
    let selectedSessionId = 0;
    let selectedSession = null;
    let pollDeskTimer = null;
    let lastRenderedMsgId = 0;
    let searchDebounceTimeout = null;
    let previousTotalUnread = null;
    let knownNeedsHumanIds = new Set();

    const sessionListContainer = document.getElementById('sessionListContainer');
    const chatEmptyState = document.getElementById('chatEmptyState');
    const chatActiveThread = document.getElementById('chatActiveThread');
    const messagesBox = document.getElementById('threadMessagesBox');
    const replyInput = document.getElementById('adminReplyInput');
    const sendBtn = document.getElementById('btnAdminSend');

    // Minta izin Web Desktop Notification jika didukung
    if ('Notification' in window && Notification.permission === 'default') {
        Notification.requestPermission();
    }

    // Audio Chime & Browser Notification Helpers
    function playNotificationChime() {
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            const ctx = new AudioCtx();
            const now = ctx.currentTime;
            
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(587.33, now); // D5
            osc.frequency.exponentialRampToValueAtTime(880, now + 0.12); // A5
            gain.gain.setValueAtTime(0.12, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.35);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now);
            osc.stop(now + 0.35);
        } catch (e) {
            // Audio context restriction
        }
    }

    function triggerDesktopNotification(title, body) {
        if ('Notification' in window && Notification.permission === 'granted') {
            try {
                new Notification(title, {
                    body: body,
                    icon: '../../assets/img/icon.png'
                });
            } catch(e) {}
        }
    }

    // 1. Ambil Daftar Sesi dari Server
    window.fetchSessionList = async function(isManual = false) {
        const refreshIcon = document.getElementById('btnRefreshIcon');
        if (isManual && refreshIcon) refreshIcon.classList.add('fa-spin');

        try {
            const url = `${API_URL}?action=admin_get_sessions&filter=${encodeURIComponent(currentFilter)}&q=${encodeURIComponent(searchQuery)}`;
            const res = await fetch(url);
            const data = await res.json();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                const sessions = data.sessions || [];
                renderSessionList(sessions);

                // Update stats counter
                if (data.total_active !== undefined) {
                    const el = document.getElementById('statActiveCount');
                    if (el) el.textContent = data.total_active;
                }
                if (data.total_unread !== undefined) {
                    const el = document.getElementById('statUnreadCount');
                    if (el) el.textContent = data.total_unread;

                    const curUnread = parseInt(data.total_unread) || 0;
                    if (previousTotalUnread !== null && curUnread > previousTotalUnread) {
                        playNotificationChime();
                        triggerDesktopNotification(<?= json_encode(__t('admin.live_chat.js_school_chat', 'Live Chat Sekolah')) ?>, <?= json_encode(__t('admin.live_chat.js_new_message', 'Ada pesan baru masuk dari pengunjung/civitas.')) ?>);
                    }
                    previousTotalUnread = curUnread;
                }

                // Check for new needs_human alerts
                sessions.forEach(s => {
                    const sId = parseInt(s.id);
                    if (parseInt(s.needs_human) === 1 && !knownNeedsHumanIds.has(sId)) {
                        knownNeedsHumanIds.add(sId);
                        playNotificationChime();
                        triggerDesktopNotification(<?= json_encode(__t('admin.live_chat.js_attention', 'Perhatian: Butuh Petugas!')) ?>, <?= json_encode(__t('admin.live_chat.js_visitor_prefix', 'Pengunjung')) ?> + ' "' + (s.guest_name || s.reg_user_name || <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?>) + '" ' + <?= json_encode(__t('admin.live_chat.js_needs_staff', 'meminta bantuan staf.')) ?>);
                    }
                });
            }
        } catch (e) {
            console.error('Fetch sessions failed:', e);
        } finally {
            if (isManual && refreshIcon) {
                setTimeout(() => refreshIcon.classList.remove('fa-spin'), 500);
            }
        }
    };

    // 2. Render Daftar Sesi ke Kolom Kiri
    function renderSessionList(sessions) {
        const countText = document.getElementById('sessionListCountText');
        if (countText) countText.textContent = sessions.length + ' ' + <?= json_encode(__t('admin.live_chat.sessions_unit', 'obrolan')) ?>;

        if (sessions.length === 0) {
            sessionListContainer.innerHTML = `
                <div class="p-8 text-center text-xs text-slate-500">
                    <i class="fa-solid fa-inbox text-2xl mb-2 text-slate-600"></i>
                    <p><?= htmlspecialchars(__t('admin.live_chat.js_no_sessions', 'Tidak ada percakapan yang cocok dengan filter.')) ?></p>
                </div>
            `;
            return;
        }

        let html = '';
        sessions.forEach(sess => {
            const isSelected = (parseInt(sess.id) === selectedSessionId);
            const isGuest = !sess.user_id;
            const displayName = isGuest ? (sess.guest_name || <?= json_encode(__t('admin.live_chat.js_guest_anonymous', 'Tamu Tanpa Nama')) ?>) : (sess.reg_user_name || sess.guest_name || <?= json_encode(__t('admin.live_chat.js_user', 'Pengguna')) ?>);
            const roleLabel = isGuest ? <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?> : (sess.reg_user_role || sess.role_label || <?= json_encode(__t('admin.live_chat.role_civitas', 'Civitas')) ?>);
            const initial = displayName.charAt(0).toUpperCase();
            const unread = parseInt(sess.unread_count) || 0;
            const isClosed = sess.status === 'closed';

            let roleBadgeClass = 'border-slate-500/30 bg-slate-500/10 text-slate-300';
            if (roleLabel.toLowerCase() === 'siswa') roleBadgeClass = 'border-sky-500/30 bg-sky-500/10 text-sky-300';
            else if (roleLabel.toLowerCase() === 'guru') roleBadgeClass = 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300';
            else if (roleLabel.toLowerCase() === 'tamu') roleBadgeClass = 'border-amber-500/30 bg-amber-500/10 text-amber-300';

            const isNeedsHuman = parseInt(sess.needs_human) === 1;
            const isClaimedByMe = sess.claimed_by_id && (parseInt(sess.claimed_by_id) === CURRENT_USER_ID);

            html += `
                <div onclick="selectChatSession(${sess.id})" 
                     class="p-3.5 transition-all duration-200 cursor-pointer flex items-start gap-3 relative select-none ${isSelected ? 'bg-teal-500/15 border-l-4 border-teal-400' : (isNeedsHuman ? 'bg-rose-500/5 hover:bg-rose-500/10 border-l-4 border-rose-500' : 'hover:bg-white/5 border-l-4 border-transparent')}">
                    
                    <!-- Avatar -->
                    <div class="relative shrink-0 mt-0.5">
                        <span class="flex h-10 w-10 items-center justify-center rounded-2xl ${isGuest ? 'bg-amber-500/20 text-amber-300 border border-amber-500/30' : 'bg-blue-500/20 text-blue-300 border border-blue-500/30'} font-bold text-sm">
                            ${initial}
                        </span>
                        <span class="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full ${isClosed ? 'bg-slate-500' : 'bg-emerald-400'} border-2 border-slate-900"></span>
                    </div>

                    <!-- Detail Info Sesi -->
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center justify-between gap-1">
                            <h4 class="text-xs font-bold text-white truncate flex items-center gap-1.5">
                                <span>${escapeHtml(displayName)}</span>
                                ${isNeedsHuman ? `
                                    <span class="inline-flex items-center gap-1 text-[8px] font-black uppercase px-1.5 py-0.5 rounded bg-rose-500/20 text-rose-300 border border-rose-500/40 animate-pulse">
                                        <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars(__t('admin.live_chat.filter_needs_human', 'Butuh Petugas')) ?>
                                    </span>
                                ` : ''}
                            </h4>
                            <span class="text-[10px] text-slate-500 shrink-0">${timeAgo(sess.updated_at || sess.created_at)}</span>
                        </div>

                        <div class="flex items-center gap-1.5 mt-0.5 flex-wrap">
                            <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.2 rounded border ${roleBadgeClass}">
                                ${escapeHtml(roleLabel)}
                            </span>
                            <span class="text-[9px] text-slate-400 truncate">
                                ${escapeHtml(sess.department || <?= json_encode(__t('admin.live_chat.js_general_dept', 'Umum')) ?>)}
                            </span>
                            ${sess.claimed_by_name ? `
                                <span class="text-[8px] font-bold uppercase px-1.5 py-0.2 rounded ${isClaimedByMe ? 'bg-teal-500/20 text-teal-300 border border-teal-500/30' : 'bg-indigo-500/20 text-indigo-300 border border-indigo-500/30'} truncate max-w-[120px]" title="<?= htmlspecialchars(__t('admin.live_chat.handled_by', 'Ditangani oleh'), ENT_QUOTES, 'UTF-8') ?> ${escapeHtml(sess.claimed_by_name)}">
                                    <i class="fa-solid fa-user-check text-[7px]"></i> ${escapeHtml(sess.claimed_by_name)}
                                </span>
                            ` : `
                                <span class="text-[8px] font-semibold uppercase px-1.5 py-0.2 rounded bg-slate-800 text-slate-400 border border-slate-700">
                                    <?= htmlspecialchars(__t('admin.live_chat.filter_unclaimed', 'Antrean Bebas')) ?>
                                </span>
                            `}
                            ${sess.ai_enabled !== undefined && parseInt(sess.ai_enabled) === 0 ? `
                                <span class="text-[8px] font-semibold uppercase px-1.5 py-0.2 rounded bg-amber-500/10 text-amber-300 border border-amber-500/20">
                                    <i class="fa-solid fa-robot"></i> <?= htmlspecialchars(__t('admin.live_chat.js_ai_paused', 'AI Dijeda')) ?>
                                </span>
                            ` : ''}
                        </div>

                        <p class="text-[11px] text-slate-400 truncate mt-1">
                            ${sess.last_sender ? `<span class="text-slate-300 font-semibold">${escapeHtml(sess.last_sender)}:</span> ` : ''}
                            ${escapeHtml(sess.last_message || <?= json_encode(__t('admin.live_chat.js_no_message', 'Belum ada pesan')) ?>)}
                        </p>
                    </div>

                    <!-- Unread Badge -->
                    ${unread > 0 ? `
                        <span class="shrink-0 flex h-5 w-5 items-center justify-center rounded-full bg-rose-500 text-[10px] font-black text-white shadow-md shadow-rose-500/30">
                            ${unread}
                        </span>
                    ` : ''}

                </div>
            `;
        });

        sessionListContainer.innerHTML = html;
    }

    // 3. Pilih Percakapan Sesi Tertentu
    window.selectChatSession = async function(sessionId) {
        selectedSessionId = sessionId;
        lastRenderedMsgId = 0;

        // Buka Thread di Kanan
        chatEmptyState.classList.add('hidden');
        chatActiveThread.classList.remove('hidden');
        messagesBox.innerHTML = `
            <div class="p-8 text-center text-xs text-slate-500">
                <i class="fa-solid fa-spinner fa-spin text-lg text-teal-400 mb-2"></i>
                <p><?= htmlspecialchars(__t('admin.live_chat.js_loading_history', 'Memuat riwayat percakapan...')) ?></p>
            </div>
        `;

        if (document.getElementById('deleteSessionId')) {
            document.getElementById('deleteSessionId').value = sessionId;
        }

        await fetchChatMessages(sessionId);
        // Segarkan daftar sesi di kiri agar unread badge hilang
        fetchSessionList(false);
        setTimeout(() => replyInput?.focus(), 150);
    };

    // 4. Ambil Pesan Obrolan Sesi Terpilih
    async function fetchChatMessages(sessionId) {
        if (!sessionId) return;
        try {
            const res = await fetch(`${API_URL}?action=admin_get_chat&session_id=${sessionId}`);
            const data = await res.json();

            if (data.success && data.session) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                selectedSession = data.session;
                updateThreadHeader(data.session);
                renderThreadMessages(data.messages || []);
            }
        } catch (e) {
            console.error('Fetch chat messages error:', e);
        }
    }

    // 5. Update Header Obrolan
    function updateThreadHeader(sess) {
        const isGuest = !sess.user_id;
        const displayName = isGuest ? (sess.guest_name || <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?>) : (sess.reg_user_name || sess.guest_name || <?= json_encode(__t('admin.live_chat.js_user', 'Pengguna')) ?>);
        const roleLabel = isGuest ? <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?> : (sess.reg_user_role || sess.role_label || <?= json_encode(__t('admin.live_chat.role_civitas', 'Civitas')) ?>);
        const contact = sess.guest_email || sess.reg_user_email || sess.guest_phone || <?= json_encode(__t('admin.live_chat.js_no_contact', 'Tanpa kontak tambahan')) ?>;
        const isClosed = sess.status === 'closed';

        document.getElementById('threadAvatar').textContent = displayName.charAt(0).toUpperCase();
        document.getElementById('threadName').textContent = displayName;
        document.getElementById('threadRoleBadge').textContent = roleLabel;
        document.getElementById('threadDeptBadge').textContent = sess.department || <?= json_encode(__t('admin.live_chat.js_general_dept', 'Umum')) ?>;
        document.getElementById('threadContactInfo').textContent = `${contact} • <?= htmlspecialchars(__t('admin.live_chat.started', 'Dimulai:'), ENT_QUOTES, 'UTF-8') ?> ${formatDate(sess.created_at)}`;

        // Status Indicator
        const indicator = document.getElementById('threadStatusIndicator');
        if (indicator) {
            indicator.className = `absolute -bottom-0.5 -right-0.5 h-3.5 w-3.5 rounded-full ${isClosed ? 'bg-slate-500' : 'bg-emerald-400'} border-2 border-slate-900`;
        }

        // WhatsApp button
        const btnWa = document.getElementById('btnThreadWa');
        let phone = (sess.guest_phone || '').replace(/[^0-9]/g, '');
        if (phone.startsWith('0')) phone = '62' + phone.substring(1);
        if (phone) {
            btnWa.classList.remove('hidden');
            btnWa.href = `https://wa.me/${phone}?text=${encodeURIComponent(<?= json_encode(__t('admin.live_chat.js_wa_greeting', 'Halo ')) ?> + displayName + <?= json_encode(__t('admin.live_chat.js_wa_followup', ', menindaklanjuti pesan live chat Anda di portal sekolah, ')) ?>)}`;
        } else {
            btnWa.classList.add('hidden');
        }

        // Email button
        const btnMail = document.getElementById('btnThreadMail');
        const email = sess.guest_email || sess.reg_user_email;
        if (email) {
            btnMail.classList.remove('hidden');
            btnMail.href = `mailto:${encodeURIComponent(email)}?subject=${encodeURIComponent(<?= json_encode(__t('admin.live_chat.js_mail_subject', 'Tindak Lanjut Live Chat Sekolah')) ?>)}`;
        } else {
            btnMail.classList.add('hidden');
        }

        // Button status toggle
        const btnStatusText = document.getElementById('btnStatusText');
        const btnStatusIcon = document.getElementById('btnStatusIcon');
        if (isClosed) {
            btnStatusText.textContent = <?= json_encode(__t('admin.live_chat.js_reopen', 'Buka Kembali')) ?>;
            btnStatusIcon.className = 'fa-solid fa-rotate-left text-xs text-amber-400';
        } else {
            btnStatusText.textContent = <?= json_encode(__t('admin.live_chat.js_mark_done', 'Tandai Selesai')) ?>;
            btnStatusIcon.className = 'fa-solid fa-circle-check text-xs text-emerald-400';
        }

        // Thread AI Toggle button
        const btnAi = document.getElementById('btnThreadAiToggle');
        const iconAi = document.getElementById('threadAiIcon');
        const textAi = document.getElementById('threadAiText');
        if (btnAi) {
            const isAiOn = (sess.ai_enabled === undefined || parseInt(sess.ai_enabled) === 1);
            if (isAiOn) {
                textAi.textContent = <?= json_encode(__t('admin.live_chat.js_ai_on_takeover', 'AI Aktif (Ambil Alih)')) ?>;
                btnAi.className = 'inline-flex items-center gap-1.5 rounded-xl border border-indigo-500/30 bg-indigo-500/10 hover:bg-indigo-500/20 px-3 py-1.5 text-xs font-semibold text-indigo-300 transition cursor-pointer';
                iconAi.className = 'fa-solid fa-robot text-xs text-indigo-400';
            } else {
                textAi.textContent = <?= json_encode(__t('admin.live_chat.js_manual_enable_ai', 'Manual (Aktifkan AI)')) ?>;
                btnAi.className = 'inline-flex items-center gap-1.5 rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-3 py-1.5 text-xs font-semibold text-amber-300 transition cursor-pointer';
                iconAi.className = 'fa-solid fa-user-check text-xs text-amber-400';
            }
        }

        // Thread Claiming Button & Authority Control
        const btnClaim = document.getElementById('btnThreadClaim');
        const iconClaim = document.getElementById('threadClaimIcon');
        const textClaim = document.getElementById('threadClaimText');
        if (btnClaim) {
            const claimId = sess.claimed_by_id ? parseInt(sess.claimed_by_id) : 0;
            if (claimId === CURRENT_USER_ID) {
                textClaim.textContent = <?= json_encode(__t('admin.live_chat.js_unclaim_mine', 'Lepas Klaim Saya')) ?>;
                iconClaim.className = 'fa-solid fa-user-minus text-xs text-amber-400';
                btnClaim.className = 'inline-flex items-center gap-1.5 rounded-xl border border-amber-500/30 bg-amber-500/10 hover:bg-amber-500/20 px-3 py-1.5 text-xs font-semibold text-amber-300 transition cursor-pointer';
                btnClaim.disabled = false;
                btnClaim.title = <?= json_encode(__t('admin.live_chat.js_unclaim_title', 'Lepas penanganan sesi ini kembali ke antrean bebas')) ?>;
            } else if (claimId > 0) {
                if (CURRENT_USER_ROLE === 'administrator') {
                    textClaim.textContent = <?= json_encode(__t('admin.live_chat.js_takeover', 'Ambil Alih')) ?> + ` (${sess.claimed_by_name || <?= json_encode(__t('admin.live_chat.js_officer', 'Petugas')) ?>})`;
                    iconClaim.className = 'fa-solid fa-shield-halved text-xs text-rose-400';
                    btnClaim.className = 'inline-flex items-center gap-1.5 rounded-xl border border-rose-500/30 bg-rose-500/10 hover:bg-rose-500/20 px-3 py-1.5 text-xs font-bold text-rose-300 transition cursor-pointer';
                    btnClaim.disabled = false;
                    btnClaim.title = <?= json_encode(__t('admin.live_chat.js_takeover_title', 'Super-Admin: Ambil alih paksa penanganan obrolan dari staf lain')) ?>;
                } else {
                    textClaim.textContent = <?= json_encode(__t('admin.live_chat.js_handled_prefix', 'Ditangani:')) ?> + ` ${sess.claimed_by_name || <?= json_encode(__t('admin.live_chat.js_other_staff', 'Staf Lain')) ?>}`;
                    iconClaim.className = 'fa-solid fa-lock text-xs text-slate-400';
                    btnClaim.className = 'inline-flex items-center gap-1.5 rounded-xl border border-white/10 bg-slate-800 text-slate-400 px-3 py-1.5 text-xs font-semibold cursor-not-allowed';
                    btnClaim.disabled = true;
                    btnClaim.title = <?= json_encode(__t('admin.live_chat.js_handled_other_title', 'Sesi ini sedang ditangani oleh petugas lain')) ?>;
                }
            } else {
                textClaim.textContent = <?= json_encode(__t('admin.live_chat.js_claim_this', 'Klaim Obrolan Ini')) ?>;
                iconClaim.className = 'fa-solid fa-user-plus text-xs text-teal-400';
                btnClaim.className = 'inline-flex items-center gap-1.5 rounded-xl border border-teal-500/30 bg-teal-500/10 hover:bg-teal-500/20 px-3 py-1.5 text-xs font-semibold text-teal-300 transition cursor-pointer';
                btnClaim.disabled = false;
                btnClaim.title = <?= json_encode(__t('admin.live_chat.js_claim_title', 'Ambil dan tangani percakapan ini secara eksklusif')) ?>;
            }
        }
    }

    // 5B. Toggle Klaim Penanganan Sesi
    window.toggleCurrentSessionClaim = async function() {
        if (!selectedSession || !selectedSessionId) return;
        const claimId = selectedSession.claimed_by_id ? parseInt(selectedSession.claimed_by_id) : 0;
        const isClaimedByMe = (claimId === CURRENT_USER_ID);
        const action = isClaimedByMe ? 'admin_unclaim_session' : 'admin_claim_session';

        try {
            const formData = new FormData();
            formData.append('action', action);
            formData.append('session_id', selectedSessionId);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            if (data.success) {
                if (action === 'admin_claim_session') {
                    selectedSession.claimed_by_id = CURRENT_USER_ID;
                    selectedSession.claimed_by_name = CURRENT_USER_NAME;
                } else {
                    selectedSession.claimed_by_id = null;
                    selectedSession.claimed_by_name = null;
                }
                updateThreadHeader(selectedSession);
                fetchSessionList(false);
                fetchChatMessages(selectedSessionId);
            } else {
                alert(data.message || <?= json_encode(__t('admin.live_chat.js_claim_failed', 'Gagal mengubah status klaim.')) ?>);
            }
        } catch (e) {
            alert(<?= json_encode(__t('admin.live_chat.js_network_error', 'Terjadi kesalahan jaringan.')) ?>);
        }
    };

    // 6. Render Riwayat Pesan ke Box
    function renderThreadMessages(messages) {
        messagesBox.innerHTML = '';
        if (messages.length === 0) {
            messagesBox.innerHTML = `
                <div class="p-8 text-center text-xs text-slate-500">
                    <p><?= htmlspecialchars(__t('admin.live_chat.js_empty_thread', 'Belum ada pesan dalam sesi ini.')) ?></p>
                </div>
            `;
            return;
        }

        messages.forEach(msg => {
            appendAdminThreadMessage(msg);
            lastRenderedMsgId = Math.max(lastRenderedMsgId, parseInt(msg.id) || 0);
        });

        messagesBox.scrollTop = messagesBox.scrollHeight;
    }

    function appendAdminThreadMessage(msg) {
        if (document.getElementById('admin_msg_' + msg.id)) return;

        const isAdmin = msg.sender_type === 'admin';
        const isBot = msg.sender_type === 'bot';

        const wrapper = document.createElement('div');
        wrapper.id = 'admin_msg_' + msg.id;

        const safeText = escapeHtml(msg.message)
            .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
            .replace(/\*(.*?)\*/g, '<em>$1</em>')
            .replace(/\n/g, '<br>');

        // Render lampiran gambar atau dokumen jika ada
        let attachmentHtml = '';
        if (msg.attachment_url) {
            const attUrl = (msg.attachment_url.startsWith('http') || msg.attachment_url.startsWith('/')) 
                ? msg.attachment_url 
                : ('../../' + msg.attachment_url);
            const isImg = /\.(jpg|jpeg|png|webp|gif)$/i.test(msg.attachment_url);
            if (isImg) {
                attachmentHtml = `
                    <div class="mt-2 rounded-xl overflow-hidden border border-white/10 max-w-[260px]">
                        <a href="${attUrl}" target="_blank" title="<?= htmlspecialchars(__t('admin.live_chat.js_enlarge_image', 'Klik untuk memperbesar gambar'), ENT_QUOTES, 'UTF-8') ?>">
                            <img src="${attUrl}" alt="<?= htmlspecialchars(__t('admin.live_chat.js_attachment', 'Lampiran'), ENT_QUOTES, 'UTF-8') ?>" class="w-full h-auto max-h-52 object-cover hover:opacity-90 transition rounded-lg" loading="lazy">
                        </a>
                    </div>
                `;
            } else {
                attachmentHtml = `
                    <div class="mt-2">
                        <a href="${attUrl}" target="_blank" download class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white/10 hover:bg-white/20 text-xs font-semibold text-teal-300 transition border border-white/10">
                            <i class="fa-solid fa-file-arrow-down"></i>
                            <span class="truncate max-w-[160px]"><?= htmlspecialchars(__t('admin.live_chat.js_download_doc', 'Unduh Dokumen')) ?></span>
                        </a>
                    </div>
                `;
            }
        }

        if (isBot) {
            // Pesan Bot di Tengah
            let ratingBadge = '';
            const rating = parseInt(msg.feedback_rating) || 0;
            if (rating === 1) {
                ratingBadge = `<span class="inline-flex items-center gap-1 text-[9px] font-bold text-emerald-400 bg-emerald-500/10 px-2 py-0.5 rounded-full border border-emerald-500/20 ml-1.5"><i class="fa-solid fa-thumbs-up"></i> <?= htmlspecialchars(__t('admin.live_chat.js_liked', 'Disukai Pengunjung')) ?></span>`;
            } else if (rating === -1) {
                ratingBadge = `<span class="inline-flex items-center gap-1 text-[9px] font-bold text-rose-400 bg-rose-500/10 px-2 py-0.5 rounded-full border border-rose-500/20 ml-1.5"><i class="fa-solid fa-thumbs-down"></i> <?= htmlspecialchars(__t('admin.live_chat.feedback_dislikes', 'Kurang Tepat')) ?></span>`;
            }

            wrapper.className = 'flex justify-center my-2';
            wrapper.innerHTML = `
                <div class="max-w-[85%] rounded-2xl bg-indigo-950/40 border border-indigo-500/20 text-indigo-300 px-4 py-2 text-xs text-center leading-relaxed">
                    <span class="inline-flex items-center gap-1 font-bold text-[10px] uppercase tracking-wider text-indigo-400 mb-0.5">
                        <i class="fa-solid fa-robot text-xs"></i> <?= htmlspecialchars(__t('admin.live_chat.js_bot_label', 'Virtual Assistant Bot:')) ?>
                    </span>
                    ${ratingBadge}<br>
                    ${safeText}
                    ${attachmentHtml}
                    <div class="text-[9px] text-indigo-400/60 mt-1">${msg.time_str || ''}</div>
                </div>
            `;
        } else if (isAdmin) {
            // Pesan Balasan Petugas di Kanan
            wrapper.className = 'flex flex-col items-end space-y-1';
            wrapper.innerHTML = `
                <div class="flex items-center gap-1.5 pr-1">
                    <span class="text-[10px] font-bold text-teal-400">${escapeHtml(msg.sender_name || <?= json_encode(__t('admin.live_chat.js_officer', 'Petugas')) ?>)}</span>
                    <span class="text-[8px] font-extrabold uppercase px-1 rounded bg-teal-500/20 text-teal-300 border border-teal-500/30"><?= htmlspecialchars(__t('admin.live_chat.js_admin', 'Admin')) ?></span>
                </div>
                <div class="max-w-[78%] rounded-2xl rounded-tr-sm bg-gradient-to-r from-teal-600 to-emerald-600 text-white px-4 py-2.5 text-xs shadow-md leading-relaxed break-words">
                    ${safeText}
                    ${attachmentHtml}
                </div>
                <div class="text-[10px] text-slate-500 pr-1 flex items-center gap-1">
                    <span>${msg.time_str || ''}</span>
                    <span class="text-teal-400">✓✓</span>
                </div>
            `;
        } else {
            // Pesan Pengunjung / Tamu / Siswa di Kiri
            wrapper.className = 'flex flex-col items-start space-y-1';
            wrapper.innerHTML = `
                <div class="flex items-center gap-1.5 pl-1">
                    <span class="text-[10px] font-bold text-slate-300">${escapeHtml(msg.sender_name || <?= json_encode(__t('admin.live_chat.js_visitor', 'Pengunjung')) ?>)}</span>
                    <span class="text-[8px] font-extrabold uppercase px-1 rounded bg-white/10 text-slate-400 border border-white/10">${msg.sender_type === 'user' ? <?= json_encode(__t('admin.live_chat.role_civitas', 'Civitas')) ?> : <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?>}</span>
                </div>
                <div class="max-w-[78%] rounded-2xl rounded-tl-sm bg-slate-800 border border-white/10 text-slate-200 px-4 py-2.5 text-xs shadow-md leading-relaxed break-words">
                    ${safeText}
                    ${attachmentHtml}
                </div>
                <div class="text-[10px] text-slate-500 pl-1">
                    <span>${msg.time_str || ''}</span>
                </div>
            `;
        }

        messagesBox.appendChild(wrapper);
    }

    let adminSelectedAttachment = null;
    window.handleAdminAttachmentSelected = function(input) {
        if (!input.files || input.files.length === 0) return;
        adminSelectedAttachment = input.files[0];
        const preview = document.getElementById('adminAttachmentPreview');
        const name = document.getElementById('adminAttachmentName');
        if (preview && name) {
            name.textContent = adminSelectedAttachment.name + ` (${(adminSelectedAttachment.size / 1024).toFixed(0)} KB)`;
            preview.classList.remove('hidden');
            preview.classList.add('flex');
        }
    };

    window.cancelAdminAttachment = function() {
        adminSelectedAttachment = null;
        const fileInput = document.getElementById('adminAttachmentInput');
        if (fileInput) fileInput.value = '';
        const preview = document.getElementById('adminAttachmentPreview');
        if (preview) {
            preview.classList.add('hidden');
            preview.classList.remove('flex');
        }
    };

    // 7. Kirim Balasan Admin
    window.handleSendAdminReply = async function(e) {
        if (e) e.preventDefault();
        const text = replyInput.value.trim();
        if ((!text && !adminSelectedAttachment) || !selectedSessionId) return;

        sendBtn.disabled = true;
        sendBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';

        try {
            const formData = new FormData();
            formData.append('action', 'admin_reply');
            formData.append('session_id', selectedSessionId);
            formData.append('message', text);
            formData.append('csrf_token', CSRF_TOKEN);
            if (adminSelectedAttachment) {
                formData.append('attachment', adminSelectedAttachment);
            }

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            cancelAdminAttachment();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                replyInput.value = '';
                replyInput.style.height = 'auto';
                
                // Tambahkan pesan langsung ke UI
                appendAdminThreadMessage({
                    id: data.message_id || Date.now(),
                    sender_type: 'admin',
                    sender_name: '<?= htmlspecialchars($user_name) ?> <?= htmlspecialchars(__t('admin.live_chat.js_officer_suffix', '(Petugas)'), ENT_QUOTES, 'UTF-8') ?>',
                    message: text || <?= json_encode(__t('admin.live_chat.js_attachment_placeholder', '[Lampiran]')) ?>,
                    attachment_url: data.attachment_url || null,
                    time_str: data.time_str || <?= json_encode(__t('admin.live_chat.js_just_now', 'Baru saja')) ?>
                });
                messagesBox.scrollTop = messagesBox.scrollHeight;

                // Segarkan daftar sesi di kiri
                fetchSessionList(false);
            } else {
                alert(data.message || <?= json_encode(__t('admin.live_chat.js_send_failed', 'Gagal mengirim balasan.')) ?>);
            }
        } catch (err) {
            alert(<?= json_encode(__t('admin.live_chat.js_network_error', 'Terjadi kesalahan jaringan.')) ?>);
        } finally {
            sendBtn.disabled = false;
            sendBtn.innerHTML = '<span><?= htmlspecialchars(__t('admin.live_chat.send', 'Kirim')) ?></span> <i class="fa-solid fa-paper-plane text-xs"></i>';
            replyInput.focus();
        }
    };

    window.handleAdminKeyDown = function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            handleSendAdminReply();
        }
    };

    // 8. Masukkan Template Jawaban Cepat
    window.insertCannedResponse = function(text) {
        replyInput.value = text;
        replyInput.focus();
    };

    // 9. Ubah Status Sesi (Selesai / Aktif)
    window.toggleCurrentSessionStatus = async function() {
        if (!selectedSession || !selectedSessionId) return;
        const currentStatus = selectedSession.status || 'active';
        const newStatus = (currentStatus === 'active') ? 'closed' : 'active';

        try {
            const formData = new FormData();
            formData.append('action', 'admin_update_status');
            formData.append('session_id', selectedSessionId);
            formData.append('status', newStatus);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                selectedSession.status = newStatus;
                updateThreadHeader(selectedSession);
                fetchSessionList(false);
                fetchChatMessages(selectedSessionId);
            }
        } catch (e) {
            alert(<?= json_encode(__t('admin.live_chat.js_status_failed', 'Gagal mengubah status sesi.')) ?>);
        }
    };

    // 10. Filter & Pencarian
    window.setSessionFilter = function(filter, btn) {
        currentFilter = filter;
        document.querySelectorAll('.session-tab-btn').forEach(b => {
            b.className = 'session-tab-btn px-2.5 py-1 rounded-lg font-semibold bg-white/5 text-slate-300 hover:text-white transition cursor-pointer';
        });
        btn.className = 'session-tab-btn px-2.5 py-1 rounded-lg font-bold bg-teal-600 text-white transition cursor-pointer';
        fetchSessionList(false);
    };

    window.debounceSearch = function() {
        clearTimeout(searchDebounceTimeout);
        searchDebounceTimeout = setTimeout(() => {
            searchQuery = document.getElementById('searchChatQuery')?.value.trim() || '';
            fetchSessionList(false);
        }, 300);
    };

    // 11. Polling Otomatis Desk Operator (Tiap 3.5 detik)
    function startDeskPolling(customInterval = 3500) {
        clearInterval(pollDeskTimer);
        pollDeskTimer = setInterval(() => {
            fetchSessionList(false);
            if (selectedSessionId > 0) {
                fetchChatMessages(selectedSessionId);
            }
        }, customInterval);
    }

    // Adaptive Page Visibility Listener (Menghemat resource server InfinityFree saat tab tidak aktif)
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            fetchSessionList(false);
            if (selectedSessionId > 0) fetchChatMessages(selectedSessionId);
            startDeskPolling(3500);
        } else {
            startDeskPolling(25000);
        }
    });

    // Cetak Transkrip Arsip Admin
    window.printAdminChatTranscript = function() {
        if (!selectedSession || !selectedSessionId) {
            alert(<?= json_encode(__t('admin.live_chat.js_print_select', 'Pilih salah satu sesi obrolan terlebih dahulu untuk mencetak transkrip.')) ?>);
            return;
        }
        const msgNodes = messagesBox.children;
        if (!msgNodes || msgNodes.length === 0) {
            alert(<?= json_encode(__t('admin.live_chat.js_empty_thread', 'Belum ada pesan dalam sesi ini.')) ?>);
            return;
        }

        const sessName = escapeHtml(selectedSession.guest_name || selectedSession.reg_user_name || <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?>);
        let printContent = `
            <!DOCTYPE html>
            <html lang="<?= getCurrentLang() ?>">
            <head>
                <meta charset="UTF-8">
                <title><?= htmlspecialchars(__t('admin.live_chat.js_print_title', 'Transkrip Arsip Live Chat'), ENT_QUOTES, 'UTF-8') ?> - #${selectedSessionId} ${sessName}</title>
                <style>
                    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; padding: 25px; color: #1e293b; line-height: 1.5; font-size: 13px; }
                    .header { border-bottom: 2px solid #0d9488; padding-bottom: 12px; margin-bottom: 20px; }
                    .header h2 { margin: 0; color: #0f766e; }
                    .header p { margin: 4px 0 0; color: #64748b; font-size: 12px; }
                    .item { margin-bottom: 12px; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0; }
                    .item-admin { background: #f0fdfa; border-left: 4px solid #0d9488; margin-left: 40px; }
                    .item-client { background: #f8fafc; border-left: 4px solid #3b82f6; margin-right: 40px; }
                    .item-bot { background: #f5f3ff; border-left: 4px solid #8b5cf6; text-align: center; }
                    img { max-width: 200px; height: auto; border-radius: 6px; margin-top: 6px; }
                    @media print { body { padding: 0; } }
                </style>
            </head>
            <body>
                <div class="header">
                    <h2><?= htmlspecialchars(__t('admin.live_chat.js_print_heading', 'Arsip Konsultasi Live Chat Sekolah')) ?></h2>
                    <p><?= htmlspecialchars(__t('admin.live_chat.js_print_session_id', 'Sesi ID:'), ENT_QUOTES, 'UTF-8') ?> #${selectedSessionId} • <?= htmlspecialchars(__t('admin.live_chat.js_print_client', 'Klien:'), ENT_QUOTES, 'UTF-8') ?> <strong>${sessName}</strong> (${selectedSession.role_label || <?= json_encode(__t('admin.live_chat.role_guest', 'Tamu')) ?>}) • <?= htmlspecialchars(__t('admin.live_chat.js_print_dept', 'Departemen:'), ENT_QUOTES, 'UTF-8') ?> ${escapeHtml(selectedSession.department || <?= json_encode(__t('admin.live_chat.js_general_dept', 'Umum')) ?>)} • <?= htmlspecialchars(__t('admin.live_chat.js_print_date', 'Tanggal:'), ENT_QUOTES, 'UTF-8') ?> ${new Date().toLocaleString('id-ID')}</p>
                </div>
        `;

        Array.from(msgNodes).forEach(node => {
            const clone = node.cloneNode(true);
            const isAdm = clone.classList.contains('items-end');
            const isCenter = clone.classList.contains('justify-center');
            const cls = isCenter ? 'item-bot' : (isAdm ? 'item-admin' : 'item-client');
            printContent += `<div class="item ${cls}">${clone.innerHTML}</div>`;
        });

        printContent += `
                <div style="margin-top: 30px; text-align: center; font-size: 11px; color: #94a3b8; border-top: 1px dashed #cbd5e1; padding-top: 15px;">
                    <?= htmlspecialchars(__t('admin.live_chat.js_print_footer', 'Arsip resmi dicetak dari Konsol Operator Sistem Manajemen Sekolah.')) ?>
                </div>
                <script>window.onload = function() { window.print(); }<\/script>
            </body>
            </html>
        `;

        const printWin = window.open('', '_blank', 'width=850,height=750');
        if (printWin) {
            printWin.document.write(printContent);
            printWin.document.close();
        }
    };

    // 12. Helper Format Waktu & Teks
    function timeAgo(dateString) {
        if (!dateString) return '-';
        const d = new Date(dateString);
        const now = new Date();
        const diffMs = now - d;
        const diffSec = Math.floor(diffMs / 1000);
        const diffMin = Math.floor(diffSec / 60);
        const diffHr  = Math.floor(diffMin / 60);

        if (diffSec < 60) return <?= json_encode(__t('admin.live_chat.js_just_now', 'Baru saja')) ?>;
        if (diffMin < 60) return diffMin + ' ' + <?= json_encode(__t('admin.live_chat.js_minutes_ago', 'mnt lalu')) ?>;
        if (diffHr < 24) return diffHr + ' ' + <?= json_encode(__t('admin.live_chat.js_hours_ago', 'jam lalu')) ?>;
        return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });
    }

    function formatDate(dateString) {
        if (!dateString) return '-';
        const d = new Date(dateString);
        return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function escapeHtml(string) {
        const entityMap = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        };
        return String(string || '').replace(/[&<>"']/g, s => entityMap[s]);
    }

    // 13. AI Settings, Sentinel NLP & Test Bench Functions
    window.switchAiTab = function(tab) {
        const tabs = ['config', 'nlp', 'bench', 'feedback'];
        tabs.forEach(t => {
            const btn = document.getElementById('tabBtnAi' + t.charAt(0).toUpperCase() + t.slice(1));
            const content = document.getElementById('aiTabContent' + t.charAt(0).toUpperCase() + t.slice(1));
            if (t === tab) {
                if (btn) {
                    btn.className = 'px-4 py-2 text-xs font-bold border-b-2 border-indigo-500 text-indigo-400 transition flex items-center gap-2 shrink-0';
                }
                if (content) content.classList.remove('hidden');
            } else {
                if (btn) {
                    btn.className = 'px-4 py-2 text-xs font-semibold border-b-2 border-transparent text-slate-400 hover:text-slate-200 transition flex items-center gap-2 shrink-0';
                }
                if (content) content.classList.add('hidden');
            }
        });

        if (tab === 'nlp') {
            loadNlpStatsAndLearned();
        } else if (tab === 'feedback') {
            loadAiFeedbackEval();
        }
    };

    window.openLocalAiSettingsModal = function() {
        document.getElementById('modalAiSettings').classList.remove('hidden');
        loadAiSettings();
        loadNlpStatsAndLearned();
        loadAiFeedbackEval();
    };

    window.closeAiSettingsModal = function() {
        document.getElementById('modalAiSettings').classList.add('hidden');
        const alertBox = document.getElementById('aiSettingsSaveAlert');
        if (alertBox) alertBox.classList.add('hidden');
    };

    window.insertSmartCotPrompt = function() {
        const p = document.getElementById('aiSettingPrompt');
        if (p) {
            p.value = `Anda adalah Sentinel AI, asisten resmi sekolah yang ramah, sopan, solutif, dan beretika tinggi.

PEDOMAN PENALARAN & MENJAWAB:
1. Jawablah dalam Bahasa Indonesia yang santun, hangat, terstruktur rapi dengan markdown (bullet points atau bold).
2. Jika pengunjung menanyakan lebih dari satu hal (pertanyaan majemuk), pecah dan jawab setiap poin pertanyaan secara lengkap dan terstruktur.
3. Jika pengunjung menyampaikan keluhan atau ketidakpuasan, dahulukan kalimat empati tulus sebelum memberikan informasi solusi teknis.
4. Rujuk selalu data resmi sekolah di bawah ini sebagai sumber kebenaran (Ground Truth). Jangan mengarang fakta di luar data resmi sekolah.
5. Jika urusan memerlukan kehadiran fisik atau berkas asli, arahkan untuk datang langsung ke kantor Tata Usaha pada jam operasional kerja.`;
        }
    };

    window.loadAiSettings = async function() {
        try {
            const res = await fetch(`${API_URL}?action=admin_get_ai_settings`);
            const data = await res.json();
            if (data.success) {
                document.getElementById('aiSettingEnabled').checked = (data.livechat_ai_enabled === '1');
                document.getElementById('aiSettingBotName').value = data.livechat_ai_bot_name || <?= json_encode(__t('admin.live_chat.ai_default_name', 'AI Asisten Sekolah')) ?>;
                document.getElementById('aiSettingPrompt').value = data.livechat_ai_system_prompt || '';
            }
        } catch (e) {
            console.error('Load AI settings error:', e);
        }
    };

    window.loadNlpStatsAndLearned = async function() {
        try {
            // Ambil Statistik
            const resStats = await fetch(`${API_URL}?action=admin_get_nlp_stats`);
            const dataStats = await resStats.json();
            if (dataStats.success && dataStats.stats) {
                const s = dataStats.stats;
                const statusEl = document.getElementById('nlpStatStatus');
                if (statusEl) {
                    statusEl.innerHTML = s.status === 'online'
                        ? `<span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span> <span><?= htmlspecialchars(__t('admin.live_chat.nlp_online_prefix', 'Online (PHP'), ENT_QUOTES, 'UTF-8') ?> ${escapeHtml(s.engine_version || '2.0')})</span>`
                        : `<span class="w-2 h-2 rounded-full bg-amber-500"></span> <span><?= htmlspecialchars(__t('admin.live_chat.nlp_standby', 'Siaga')) ?></span>`;
                }
                const intentsEl = document.getElementById('nlpStatIntents');
                if (intentsEl) intentsEl.textContent = (s.total_intents || 0) + ' ' + <?= json_encode(__t('admin.live_chat.js_category_unit', 'Kategori')) ?>;

                const patternsEl = document.getElementById('nlpStatPatterns');
                if (patternsEl) patternsEl.textContent = (s.total_patterns || 0) + ' ' + <?= json_encode(__t('admin.live_chat.js_pattern_unit', 'Pola')) ?>;

                const learnedEl = document.getElementById('nlpStatLearned');
                if (learnedEl) learnedEl.textContent = (s.total_learned || 0) + ' ' + <?= json_encode(__t('admin.live_chat.js_entry_unit', 'Entri')) ?>;
            }

            // Ambil Daftar Pembelajaran Mandiri
            const resLearned = await fetch(`${API_URL}?action=admin_get_nlp_learned`);
            const dataLearned = await resLearned.json();
            const container = document.getElementById('nlpLearnedListContainer');
            if (container) {
                if (dataLearned.success && Array.isArray(dataLearned.learned) && dataLearned.learned.length > 0) {
                    let html = '';
                    dataLearned.learned.forEach(item => {
                        html += `
                            <div class="flex items-start justify-between gap-3 p-2.5 rounded-xl bg-white/5 border border-white/5 hover:border-white/10 transition">
                                <div class="space-y-1 overflow-hidden">
                                    <div class="font-bold text-slate-200 text-xs flex items-center gap-1.5">
                                        <i class="fa-solid fa-circle-question text-indigo-400 text-[10px]"></i>
                                        <span>${escapeHtml(item.question)}</span>
                                    </div>
                                    <div class="text-[11px] text-slate-300 leading-relaxed truncate">${escapeHtml(item.answer)}</div>
                                    ${item.created_at ? `<div class="text-[9px] text-slate-500"><?= htmlspecialchars(__t('admin.live_chat.js_learned_at', 'Dipelajari:'), ENT_QUOTES, 'UTF-8') ?> ${escapeHtml(item.created_at)}</div>` : ''}
                                </div>
                                <button type="button" data-question="${escapeHtml(item.question)}" onclick="deleteNlpLearned(this.getAttribute('data-question'))" class="p-1.5 rounded-lg text-slate-500 hover:text-rose-400 hover:bg-rose-500/10 transition shrink-0 cursor-pointer" title="<?= htmlspecialchars(__t('admin.live_chat.js_delete_knowledge_title', 'Hapus pengetahuan ini'), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="fa-solid fa-trash text-xs"></i>
                                </button>
                            </div>
                        `;
                    });
                    container.innerHTML = html;
                } else {
                    container.innerHTML = '<div class="text-center py-4 text-slate-500 text-xs">' + <?= json_encode(__t('admin.live_chat.js_no_learned', 'Belum ada materi pengetahuan hasil pembelajaran mandiri.')) ?> + '</div>';
                }
            }

            // Muat juga daftar dokumen RAG
            if (typeof loadNlpRagDocs === 'function') {
                loadNlpRagDocs();
            }
            // Muat antrean pertanyaan belum terjawab
            if (typeof loadLearningQueue === 'function') {
                loadLearningQueue();
            }
        } catch (e) {
            console.error('Load NLP stats error:', e);
        }
    };

    window.loadNlpRagDocs = async function() {
        const container = document.getElementById('nlpRagDocsContainer');
        if (!container) return;
        try {
            const res = await fetch(`${API_URL}?action=admin_get_nlp_docs`);
            const data = await res.json();
            if (data.success && Array.isArray(data.documents) && data.documents.length > 0) {
                let html = '';
                data.documents.forEach(doc => {
                    html += `
                        <div class="flex items-start justify-between gap-3 p-2.5 rounded-xl bg-white/5 border border-white/5 hover:border-white/10 transition">
                            <div class="space-y-0.5 overflow-hidden">
                                <div class="font-bold text-slate-200 text-xs flex items-center gap-1.5">
                                    <i class="fa-solid fa-file-lines text-cyan-400 text-[10px]"></i>
                                    <span class="truncate">${escapeHtml(doc.title)}</span>
                                </div>
                                <div class="text-[10px] text-slate-400">
                                    ${Number(doc.total_words || 0)} <?= htmlspecialchars(__t('admin.live_chat.js_words', 'kata'), ENT_QUOTES, 'UTF-8') ?> &bull; ${Number(doc.chunk_count || 0)} <?= htmlspecialchars(__t('admin.live_chat.js_chunks', 'potongan (chunks)'), ENT_QUOTES, 'UTF-8') ?>${doc.created_at ? ' &bull; ' + escapeHtml(doc.created_at) : ''}
                                </div>
                            </div>
                            <button type="button" data-doc-id="${escapeHtml(doc.id)}" data-doc-title="${escapeHtml(doc.title)}" onclick="deleteNlpRagDoc(this.getAttribute('data-doc-id'), this.getAttribute('data-doc-title'))" class="p-1.5 rounded-lg text-slate-500 hover:text-rose-400 hover:bg-rose-500/10 transition shrink-0 cursor-pointer" title="<?= htmlspecialchars(__t('admin.live_chat.js_delete_rag_title', 'Hapus dokumen RAG ini'), ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid fa-trash text-xs"></i>
                            </button>
                        </div>
                    `;
                });
                container.innerHTML = html;
            } else {
                container.innerHTML = '<div class="text-center py-3 text-slate-500 text-xs">' + <?= json_encode(__t('admin.live_chat.js_no_rag_docs', 'Belum ada dokumen referensi RAG yang diindeks.')) ?> + '</div>';
            }
        } catch (e) {
            container.innerHTML = '<div class="text-center py-3 text-rose-400 text-xs">' + <?= json_encode(__t('admin.live_chat.js_rag_load_failed', 'Gagal memuat daftar dokumen RAG.')) ?> + '</div>';
        }
    };

    window.handleIngestRagDoc = async function(e) {
        e.preventDefault();
        const titleInput = document.getElementById('ragDocTitleInput');
        const fileInput = document.getElementById('ragDocFileInput');
        const contentInput = document.getElementById('ragDocContentInput');
        const btn = document.getElementById('btnRagDocSubmit');
        const alertBox = document.getElementById('ragDocAlertBox');

        const title = titleInput.value.trim();
        const content = contentInput.value.trim();
        const hasFile = fileInput.files && fileInput.files.length > 0;

        if (!title || (!content && !hasFile)) {
            alertBox.classList.remove('hidden');
            alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
            alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation mr-1.5"></i> ' + <?= json_encode(__t('admin.live_chat.js_rag_required', 'Judul dan isi dokumen (atau file teks) wajib diisi.')) ?>;
            return;
        }

        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> ' + <?= json_encode(__t('admin.live_chat.js_indexing', 'Mengindeks...')) ?>;
        alertBox.classList.add('hidden');

        try {
            const formData = new FormData();
            formData.append('action', 'admin_nlp_ingest_doc');
            formData.append('title', title);
            formData.append('content', content);
            if (hasFile) {
                formData.append('doc_file', fileInput.files[0]);
            }
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            alertBox.classList.remove('hidden');
            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                alertBox.className = 'text-xs p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-emerald-300';
                alertBox.innerHTML = '<i class="fa-solid fa-circle-check mr-1.5"></i> ' + data.message;
                titleInput.value = '';
                contentInput.value = '';
                fileInput.value = '';
                loadNlpRagDocs();
            } else {
                alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
                alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation mr-1.5"></i> ' + (data.message || <?= json_encode(__t('admin.live_chat.js_index_failed', 'Gagal mengindeks dokumen.')) ?>);
            }
        } catch (err) {
            alertBox.classList.remove('hidden');
            alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
            alertBox.innerHTML = <?= json_encode(__t('admin.live_chat.js_server_conn_error', 'Terjadi kesalahan koneksi server.')) ?>;
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-up text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.rag_submit', 'Indeks ke Document RAG')) ?></span>';
        }
    };

    window.deleteNlpRagDoc = async function(docId, docTitle) {
        if (!confirm(<?= json_encode(__tf('admin.live_chat.js_confirm_delete_rag', ['title' => '__T__'], 'Hapus dokumen referensi RAG ":title"?')) ?>.replace('__T__', docTitle))) return;

        try {
            const formData = new FormData();
            formData.append('action', 'admin_delete_nlp_doc');
            formData.append('doc_id', docId);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                loadNlpRagDocs();
            } else {
                alert(data.message || <?= json_encode(__t('admin.live_chat.js_rag_delete_failed', 'Gagal menghapus dokumen RAG.')) ?>);
            }
        } catch (e) {
            alert(<?= json_encode(__t('admin.live_chat.js_contact_failed', 'Gagal menghubungi server.')) ?>);
        }
    };

    window.handleTeachNlp = async function(e) {
        e.preventDefault();
        const qInput = document.getElementById('teachQuestionInput');
        const aInput = document.getElementById('teachAnswerInput');
        const btn = document.getElementById('btnTeachSubmit');
        const alertBox = document.getElementById('teachAlertBox');

        const q = qInput.value.trim();
        const a = aInput.value.trim();
        if (!q || !a) return;

        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> ' + <?= json_encode(__t('admin.live_chat.js_training', 'Melatih...')) ?>;
        alertBox.classList.add('hidden');

        try {
            const formData = new FormData();
            formData.append('action', 'admin_nlp_teach');
            formData.append('question', q);
            formData.append('answer', a);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            alertBox.classList.remove('hidden');
            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                alertBox.className = 'text-xs p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-emerald-300';
                alertBox.innerHTML = '<i class="fa-solid fa-circle-check mr-1.5"></i> ' + data.message;
                qInput.value = '';
                aInput.value = '';
                loadNlpStatsAndLearned();
            } else {
                alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
                alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation mr-1.5"></i> ' + (data.message || <?= json_encode(__t('admin.live_chat.js_train_failed', 'Gagal melatih AI.')) ?>);
            }
        } catch (err) {
            alertBox.classList.remove('hidden');
            alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
            alertBox.innerHTML = <?= json_encode(__t('admin.live_chat.js_server_conn_error', 'Terjadi kesalahan koneksi server.')) ?>;
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-plus text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.train_submit', 'Ajarkan ke Otak AI')) ?></span>';
        }
    };

    window.deleteNlpLearned = async function(question) {
        if (!confirm(<?= json_encode(__tf('admin.live_chat.js_confirm_delete_learned', ['question' => '__Q__'], 'Hapus materi pengetahuan terpelajari untuk: ":question"?')) ?>.replace('__Q__', question))) return;

        try {
            const formData = new FormData();
            formData.append('action', 'admin_delete_nlp_learned');
            formData.append('question', question);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                loadNlpStatsAndLearned();
            } else {
                alert(data.message || <?= json_encode(__t('admin.live_chat.js_learned_delete_failed', 'Gagal menghapus pengetahuan.')) ?>);
            }
        } catch (e) {
            alert(<?= json_encode(__t('admin.live_chat.js_delete_conn_error', 'Terjadi kesalahan koneksi saat menghapus.')) ?>);
        }
    };

    // Antrean pertanyaan yang belum dikenali AI (auto-learn, disetujui staf).
    window.loadLearningQueue = async function() {
        const container = document.getElementById('nlpLearningQueueContainer');
        if (!container) return;
        try {
            const res = await fetch(`${API_URL}?action=admin_get_learning_queue`);
            const data = await res.json();
            if (!data.success || !Array.isArray(data.queue) || data.queue.length === 0) {
                container.innerHTML = '<div class="text-center py-3 text-slate-500 text-xs">' + <?= json_encode(__t('admin.live_chat.js_queue_empty', 'Tidak ada pertanyaan menunggu tinjauan.')) ?> + '</div>';
                return;
            }
            container.innerHTML = '';
            data.queue.forEach(item => {
                const card = document.createElement('div');
                card.className = 'p-2.5 rounded-xl border border-white/10 bg-slate-950/70 space-y-2';
                card.innerHTML = `
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-xs font-semibold text-slate-200 leading-relaxed"></p>
                        <span class="shrink-0 text-[9px] font-bold text-amber-300 bg-amber-500/10 border border-amber-500/20 rounded px-1.5 py-0.5"></span>
                    </div>
                    <textarea rows="2" class="queue-answer w-full rounded-lg border border-white/10 bg-slate-900 px-2.5 py-1.5 text-[11px] text-white placeholder-slate-500 focus:border-amber-500 focus:outline-none" placeholder="<?= htmlspecialchars(__t('admin.live_chat.js_queue_answer_placeholder', 'Tulis jawaban resmi yang akan diajarkan ke AI...'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="queue-dismiss rounded-lg border border-slate-500/30 px-2.5 py-1 text-[10px] font-bold text-slate-300 hover:bg-white/5"><?= htmlspecialchars(__t('admin.live_chat.js_queue_dismiss', 'Abaikan')) ?></button>
                        <button type="button" class="queue-approve rounded-lg bg-amber-600 hover:bg-amber-500 px-2.5 py-1 text-[10px] font-bold text-white"><?= htmlspecialchars(__t('admin.live_chat.js_queue_approve', 'Setujui & Ajarkan')) ?></button>
                    </div>`;
                card.querySelector('p').textContent = item.question || '';
                card.querySelector('span').textContent = (item.occurrences || 1) + 'x ' + <?= json_encode(__t('admin.live_chat.js_asked_times', 'ditanyakan')) ?>;
                const answerInput = card.querySelector('.queue-answer');
                answerInput.value = item.suggested_answer || '';
                card.querySelector('.queue-dismiss').addEventListener('click', () => resolveLearningQueue(item.id, 'dismiss', ''));
                card.querySelector('.queue-approve').addEventListener('click', () => resolveLearningQueue(item.id, 'approve', answerInput.value));
                container.appendChild(card);
            });
        } catch (e) {
            container.innerHTML = '<div class="text-center py-3 text-rose-400 text-xs">' + <?= json_encode(__t('admin.live_chat.js_queue_load_failed', 'Gagal memuat antrean.')) ?> + '</div>';
        }
    };

    window.resolveLearningQueue = async function(queueId, decision, answer) {
        if (decision === 'approve' && !String(answer || '').trim()) {
            alert(<?= json_encode(__t('admin.live_chat.js_answer_required', 'Isi jawaban resmi terlebih dahulu.')) ?>);
            return;
        }
        try {
            const formData = new FormData();
            formData.append('action', 'admin_resolve_learning_queue');
            formData.append('queue_id', queueId);
            formData.append('decision', decision);
            formData.append('answer', String(answer || '').trim());
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();
            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                loadLearningQueue();
                loadNlpStatsAndLearned();
            } else {
                alert(data.message || <?= json_encode(__t('admin.live_chat.js_queue_process_failed', 'Gagal memproses antrean.')) ?>);
            }
        } catch (e) {
            alert(<?= json_encode(__t('admin.live_chat.js_queue_conn_error', 'Terjadi kesalahan koneksi saat memproses antrean.')) ?>);
        }
    };

    window.setAiTestQuery = function(text) {
        const input = document.getElementById('aiTestQueryInput');
        if (input) {
            input.value = text;
            executeAiSimulation();
        }
    };

    window.handleSaveAiSettings = async function(e) {
        e.preventDefault();
        const saveBtn = document.getElementById('btnSaveAiSettings');
        const alertBox = document.getElementById('aiSettingsSaveAlert');
        alertBox.classList.add('hidden');

        saveBtn.disabled = true;
        saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> ' + <?= json_encode(__t('admin.live_chat.js_saving', 'Menyimpan...')) ?>;

        try {
            const formData = new FormData();
            formData.append('action', 'admin_save_ai_settings');
            formData.append('csrf_token', CSRF_TOKEN);
            formData.append('livechat_ai_enabled', document.getElementById('aiSettingEnabled').checked ? '1' : '0');
            formData.append('livechat_ai_bot_name', document.getElementById('aiSettingBotName').value.trim());
            formData.append('livechat_ai_system_prompt', document.getElementById('aiSettingPrompt').value.trim());

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            alertBox.classList.remove('hidden');
            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                alertBox.className = 'text-xs p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-emerald-300';
                alertBox.innerHTML = '<i class="fa-solid fa-circle-check mr-1.5"></i> ' + data.message;
                setTimeout(() => closeAiSettingsModal(), 1200);
            } else {
                alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
                alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation mr-1.5"></i> ' + (data.message || <?= json_encode(__t('admin.live_chat.js_save_failed', 'Gagal menyimpan.')) ?>);
            }
        } catch (err) {
            alertBox.classList.remove('hidden');
            alertBox.className = 'text-xs p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-300';
            alertBox.innerHTML = <?= json_encode(__t('admin.live_chat.js_server_conn_error', 'Terjadi kesalahan koneksi server.')) ?>;
        } finally {
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i class="fa-solid fa-floppy-disk text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.save_config', 'Simpan Konfigurasi')) ?></span>';
        }
    };

    window.executeAiSimulation = async function() {
        const queryInput = document.getElementById('aiTestQueryInput');
        const q = queryInput.value.trim();
        if (!q) return;

        const testBtn = document.getElementById('btnExecuteAiTest');
        const resultBox = document.getElementById('aiTestResultBox');

        testBtn.disabled = true;
        testBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
        resultBox.classList.remove('hidden');
        resultBox.innerHTML = '<div class="flex items-center gap-2 text-indigo-300"><i class="fa-solid fa-brain text-indigo-400 fa-bounce"></i> <span>' + <?= json_encode(__t('admin.live_chat.js_processing', 'Sentinel NLP sedang memproses tokenisasi, analisis afektif, dan pencocokan semantik...')) ?> + '</span></div>';

        try {
            const formData = new FormData();
            formData.append('action', 'admin_test_ai');
            formData.append('message', q);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            if (data.success && data.reply) {
                const formatted = escapeHtml(data.reply)
                    .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
                    .replace(/\*(.*?)\*/g, '<em>$1</em>')
                    .replace(/\n/g, '<br>');

                // Ekstrak metadata Sentinel NLP
                const meta = data.nlp_meta || {};
                const intentStr = meta.intent || 'sekolah_kontekstual';
                const confidencePct = meta.confidence ? Math.round(meta.confidence * 100) + '%' : '100%';
                const timeMs = meta.time_ms !== undefined ? meta.time_ms + ' ms' : '< 5 ms';
                const sentimentScore = meta.sentiment ? (meta.sentiment.score !== undefined ? meta.sentiment.score : '0') : '0';
                const isCrisis = meta.sentiment && meta.sentiment.is_crisis;

                let thoughtBlock = '';
                if (meta.thought) {
                    thoughtBlock = `
                        <details class="mt-3 pt-2.5 border-t border-white/10 group cursor-pointer">
                            <summary class="text-[11px] font-bold text-indigo-300 flex items-center justify-between hover:text-indigo-200 transition select-none">
                                <span class="flex items-center gap-1.5">
                                    <i class="fa-solid fa-diagram-project text-xs"></i>
                                    <span><?= htmlspecialchars(__t('admin.live_chat.js_thought_title', 'Inspeksi Alur Berpikir (Chain of Thought & Trace)')) ?></span>
                                </span>
                                <span class="text-[10px] text-slate-400 group-open:rotate-180 transition-transform">▼</span>
                            </summary>
                            <div class="mt-2 p-3 rounded-xl bg-slate-900 border border-white/5 font-mono text-[11px] text-slate-300 leading-relaxed overflow-x-auto whitespace-pre-wrap">${escapeHtml(meta.thought)}</div>
                        </details>
                    `;
                }

                resultBox.innerHTML = `
                    <div class="flex flex-wrap items-center gap-2 pb-2 border-b border-white/10 text-[10px]">
                        <span class="px-2 py-0.5 rounded-full font-bold bg-indigo-500/20 text-indigo-300 border border-indigo-500/30">
                            Intent: ${escapeHtml(intentStr)}
                        </span>
                        <span class="px-2 py-0.5 rounded-full font-bold bg-teal-500/20 text-teal-300 border border-teal-500/30">
                            <?= htmlspecialchars(__t('admin.live_chat.js_confidence', 'Keyakinan:'), ENT_QUOTES, 'UTF-8') ?> ${escapeHtml(confidencePct)}
                        </span>
                        <span class="px-2 py-0.5 rounded-full font-bold bg-amber-500/20 text-amber-300 border border-amber-500/30">
                            <?= htmlspecialchars(__t('admin.live_chat.js_time', 'Waktu:'), ENT_QUOTES, 'UTF-8') ?> ${escapeHtml(timeMs)}
                        </span>
                        ${isCrisis ? '<span class="px-2 py-0.5 rounded-full font-bold bg-rose-500/20 text-rose-300 border border-rose-500/30">🚨 <?= htmlspecialchars(__t('admin.live_chat.js_crisis_mode', 'Mode Krisis')) ?></span>' : ''}
                    </div>
                    <div class="space-y-1">
                        <div class="text-[10px] uppercase font-bold text-slate-400 tracking-wider"><?= htmlspecialchars(__t('admin.live_chat.js_ai_result', 'Hasil Tanggapan AI:')) ?></div>
                        <div class="text-slate-100 leading-relaxed">${formatted}</div>
                    </div>
                    ${thoughtBlock}
                `;
            } else {
                resultBox.innerHTML = `<span class="text-rose-400">${data.message || <?= json_encode(__t('admin.live_chat.js_test_process_failed', 'Gagal memproses pengujian.')) ?>}</span>`;
            }
        } catch (err) {
            resultBox.innerHTML = '<span class="text-rose-400"><?= htmlspecialchars(__t('admin.live_chat.js_test_conn_error', 'Terjadi kesalahan koneksi pengujian.')) ?></span>';
        } finally {
            testBtn.disabled = false;
            testBtn.innerHTML = '<i class="fa-solid fa-play text-xs"></i> <span><?= htmlspecialchars(__t('admin.live_chat.bench_submit', 'Uji AI')) ?></span>';
        }
    };

    window.toggleCurrentSessionAi = async function() {
        if (!selectedSession || !selectedSessionId) return;
        const currentAi = (selectedSession.ai_enabled === undefined || parseInt(selectedSession.ai_enabled) === 1);
        const newAi = currentAi ? 0 : 1;

        try {
            const formData = new FormData();
            formData.append('action', 'admin_toggle_session_ai');
            formData.append('session_id', selectedSessionId);
            formData.append('ai_enabled', newAi);
            formData.append('csrf_token', CSRF_TOKEN);

            const res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'X-CSRF-Token': CSRF_TOKEN },
                body: formData
            });
            const data = await res.json();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                selectedSession.ai_enabled = newAi;
                updateThreadHeader(selectedSession);
                fetchSessionList(false);
                fetchChatMessages(selectedSessionId);
            }
        } catch (e) {
            alert(<?= json_encode(__t('admin.live_chat.js_ai_mode_failed', 'Gagal mengubah mode AI sesi.')) ?>);
        }
    };

    window.loadAiFeedbackEval = async function() {
        const container = document.getElementById('aiFeedbackListContainer');
        if (!container) return;
        container.innerHTML = '<div class="p-4 text-center text-xs text-slate-500"><i class="fa-solid fa-spinner fa-spin mr-1"></i> ' + <?= json_encode(__t('admin.live_chat.js_feedback_loading', 'Memuat data evaluasi umpan balik...')) ?> + '</div>';

        try {
            const res = await fetch(`${API_URL}?action=admin_get_feedback_eval`);
            const data = await res.json();

            if (data.success) {
                if (data.csrf_token) CSRF_TOKEN = data.csrf_token;
                const likesEl = document.getElementById('statFeedbackLikes');
                const dislikesEl = document.getElementById('statFeedbackDislikes');
                if (likesEl) likesEl.textContent = data.total_likes || 0;
                if (dislikesEl) dislikesEl.textContent = data.total_dislikes || 0;

                const items = data.eval_items || [];
                if (items.length === 0) {
                    container.innerHTML = '<div class="p-6 text-center text-xs text-emerald-400 bg-emerald-500/5 rounded-2xl border border-emerald-500/20"><i class="fa-solid fa-circle-check text-lg mb-1"></i><p><?= htmlspecialchars(__t('admin.live_chat.js_feedback_empty', 'Hebat! Belum ada respon bot yang dinilai kurang tepat oleh pengunjung.')) ?></p></div>';
                    return;
                }

                let html = '';
                items.forEach(it => {
                    const qRaw = it.user_question || <?= json_encode(__t('admin.live_chat.js_question_unknown', 'Pertanyaan tidak tercatat')) ?>;
                    const qText = escapeHtml(qRaw);
                    const bText = escapeHtml(it.bot_reply || '');
                    html += `
                        <div class="p-3 rounded-2xl bg-slate-900 border border-rose-500/20 hover:border-rose-500/40 transition space-y-2">
                            <div class="flex items-start justify-between gap-2">
                                <div class="text-xs font-bold text-slate-200 flex items-center gap-1.5">
                                    <span class="px-1.5 py-0.5 rounded bg-rose-500/20 text-rose-300 text-[9px] font-black uppercase">Kurang Tepat</span>
                                    <span><?= htmlspecialchars(__t('admin.live_chat.js_ask_prefix', 'Tanya:'), ENT_QUOTES, 'UTF-8') ?> "${qText}"</span>
                                </div>
                                <span class="text-[10px] text-slate-500 shrink-0">${timeAgo(it.created_at)}</span>
                            </div>
                            <div class="text-[11px] text-slate-400 bg-white/5 p-2.5 rounded-xl border border-white/5 line-clamp-3">
                                <strong><?= htmlspecialchars(__t('admin.live_chat.js_bot_response', 'Respon Bot:'), ENT_QUOTES, 'UTF-8') ?></strong> ${bText}
                            </div>
                            <div class="flex justify-end pt-1">
                                <button type="button" data-question="${qText}" onclick="prefillNlpTeaching(this.getAttribute('data-question'))" class="px-3 py-1 rounded-lg bg-teal-600 hover:bg-teal-500 text-white text-[10px] font-bold transition flex items-center gap-1 shadow cursor-pointer">
                                    <i class="fa-solid fa-pen-to-square"></i> <?= htmlspecialchars(__t('admin.live_chat.js_teach_correct', 'Ajarkan Jawaban yang Benar')) ?>
                                </button>
                            </div>
                        </div>
                    `;
                });
                container.innerHTML = html;
            } else {
                container.innerHTML = `<div class="text-xs text-rose-400 text-center py-4">${data.message || <?= json_encode(__t('admin.live_chat.js_feedback_load_failed', 'Gagal memuat feedback.')) ?>}</div>`;
            }
        } catch(e) {
            container.innerHTML = '<div class="text-xs text-rose-400 text-center py-4"><?= htmlspecialchars(__t('admin.live_chat.js_eval_load_failed', 'Gagal memuat evaluasi.')) ?></div>';
        }
    };

    window.prefillNlpTeaching = function(question) {
        switchAiTab('nlp');
        const qInput = document.getElementById('teachQuestionInput');
        const aInput = document.getElementById('teachAnswerInput');
        if (qInput) {
            qInput.value = question;
            qInput.focus();
        }
        if (aInput) {
            aInput.value = '';
        }
    };

    // Start
    fetchSessionList(false);
    startDeskPolling();

})();
</script>

<?php require_once __DIR__ . "/../includes/footer.php"; ?>

