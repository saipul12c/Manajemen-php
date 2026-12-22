# 🗺️ Peta Internasionalisasi (i18n) Manajemen-PHP

> **Bahasa yang didukung:** Indonesia (`id`, default) dan Inggris (`en`).
> **Status dokumen:** peta hidup (living map) — perbarui bila ada halaman/modul baru.
> **Terakhir dipetakan:** 21 Desember 2026.
>
> **Status penerapan terakhir (snapshot):**
> - Kamus: **13.330 kunci** di `lang/id.php` & `lang/en.php`, paritas 100% (0 kunci hilang/ekstra, 0 duplikat, 0 nilai kosong).
> - **166 dari 245** file PHP sudah memakai `__t()`/`__tf()`, total **14.600+ pemakaian**.
> - **0 kunci hilang** dari pemeriksaan otomatis seluruh pemakaian literal.
> - 79 file tanpa `__t()` adalah berkas non-UI: pengalihan (`auth/logout.php`, `auth/register.php`),
>   alias (`dashboard/admin/live_support.php`), router error (`error/index.php`), 20 pembungkus tipis
>   `error/<kode>.php`, serta backend `api/`, `config/`, `cron/`, dan `engine/NLP/`.
> - **Penting:** "sudah memakai `__t()`" tidak berarti halaman sudah 100% diterjemahkan. Sebagian besar
>   halaman berstatus **🟡 Sebagian** — masih ada teks Indonesia hardcoded, terutama pesan panjang,
>   template WhatsApp/email, dan label yang disimpan ke database. Lihat tabel per file di bagian 5.
> - Halaman publik penuh: `index.php`, `about.php`, `faq.php`, `apps.php`, `cbt.php`, `informasi.php`,
>   `berita.php`, `pengumuman.php`, `mitra_kantin.php`, `tracer_publik.php`, `verify_mitra_kantin.php`,
>   `verify_document.php`, `kontak.php`, `perpustakaan.php`, `ppdb/*`, `auth/login.php`, `auth/forgot_password.php`.
> - Shell dashboard, `dashboard/index.php`, `profile.php`, `notifications.php`,
>   `parent_overview.php`, `privacy_center.php`, `support_tickets.php`, dan `apps_hub.php`
>   juga sudah tertangani.

Dokumen ini memetakan **seluruh fitur, halaman, dan modul** PHP di repositori ini beserta
status dukungan dua bahasanya, konvensi kunci terjemahan, dan urutan pengerjaan yang disarankan.

---

## 1. Arsitektur i18n yang Sudah Ada

| Komponen | Lokasi | Fungsi |
| --- | --- | --- |
| Helper inti | `config/i18n.php` | `getSupportedLangs()`, `getCurrentLang()`, `getReplyLang()`, `getTranslations()`, `__t()`, `__tf()`, `__tLang()`, `__tfLang()`, `detectTextLanguage()`, `i18nJs()`, `langSwitchUrl()`, `formatI18nDate()`, `i18nDayNames()`, `i18nMonthNames()`, `i18nMonthShortNames()` |
| Kamus Indonesia | `lang/id.php` | `return [ 'kunci' => 'teks', ... ];` |
| Kamus Inggris | `lang/en.php` | Harus memiliki **kunci yang sama persis** dengan `lang/id.php` |
| Pemuatan | `config/database.php` (baris akhir) | `require_once __DIR__ . '/i18n.php';` — hampir semua halaman sudah memuatnya |
| Penyimpanan pilihan | `$_SESSION['app_lang']` + cookie `app_lang` (30 hari) | Urutan: `?lang=` → sesi → cookie → `id` |
| Tombol ganti bahasa | `dashboard/includes/header.php` (desktop) & `includes/navbar.php` (publik, desktop + mobile) | Tautan `?lang=id` / `?lang=en` yang mempertahankan query string |
| Atribut bahasa dokumen | `<html lang="...">` | Sudah dinamis di 54+ halaman; halaman lain memakai fallback aman |

### Alur singkat

```
Pengguna klik ID/EN
  → ?lang=en (langSwitchUrl mempertahankan parameter lain)
  → getCurrentLang() menyimpan ke sesi + cookie
  → getTranslations() memuat lang/id.php & lang/en.php
  → __t('kunci') mengembalikan teks sesuai bahasa aktif
  → fallback: bahasa aktif → Indonesia → default/kunci
```

### Prinsip yang wajib diikuti

1. **Paritas kunci** — setiap kunci baru **wajib** ditambahkan ke `lang/id.php` **dan** `lang/en.php`.
2. **Escape saat output** — kamus berisi teks biasa; gunakan `htmlspecialchars(__t('kunci'))` untuk HTML,
   `json_encode` untuk JavaScript, dan `ENT_QUOTES, 'UTF-8'` di atribut.
3. **Jangan menerjemahkan data pengguna** (mis. judul pengumuman, nama berita, jawaban chat) —
   hanya teks antarmuka statis yang diterjemahkan.
4. **Placeholder** memakai format `:nama` dan diisi lewat `__tf('kunci', ['nama' => $nilai])`.
   `__tf()` mengganti placeholder dalam satu lintasan, jadi `:to` tidak akan merusak `:total`
   dan `:page` tidak akan merusak `:pages`.
5. **JS yang membentuk teks sendiri** memakai `i18nJs([...])` atau `json_encode(__t(...))`
   (pola yang sudah dipakai `dashboard/includes/footer.php`).
6. **Tanggal** memakai `formatI18nDate()`; nama hari/bulan dari `i18nDayNames()` / `i18nMonthNames()`.
7. **Cetak/PDF** tetap mengikuti bahasa aktif halaman saat dicetak.
8. **Jangan bergantung pada halaman lain**: `includes/navbar.php` dan `includes/footer.php`
   sudah memiliki guard `require_once config/i18n.php` bila helper belum tersedia.

### Konvensi namespace kunci

Format: `modul.bagian.label` (huruf kecil, dipisah titik). Kunci lama tanpa titik dipertahankan.

| Namespace | Cakupan |
| --- | --- |
| `common.*` | Aksi & label umum (simpan, batal, cari, cetak, ekspor, …) |
| `role.*` | Nama peran pengguna |
| `shell.*` | Header/sidebar/topbar dashboard |
| `dash_footer.*` | Footer dashboard |
| `pub.*` | Navbar publik & komponen publik |
| `footer.*` | Footer publik |
| `ai.*` | Balasan Sentinel AI di live chat (mengikuti bahasa pesan/bahasa aktif) |
| `home.*` | Landing page `index.php` |
| `about.*` | Halaman `about.php` |
| `announcement.*` | Kategori & audiens pengumuman |
| `news.*` | Kategori & status berita |
| `lang.*`, `date.*` | Pemilih bahasa & lokalisasi tanggal |
| `<modul>.*` | Setiap modul dashboard (lihat tabel modul di bawah) |

---

## 2. Legenda Status

| Status | Arti |
| --- | --- |
| ✅ **Selesai** | Seluruh teks antarmuka statis halaman sudah memakai `__t()` dan kunci tersedia di kedua kamus |
| 🟡 **Sebagian** | Sebagian teks sudah memakai `__t()`; masih ada teks Indonesia hardcoded |
| 🔴 **Belum** | Belum ada teks yang memakai `__t()` |
| ⚙️ **Backend/API** | Tidak merender antarmuka (logika, konfigurasi, cron, engine) — pesan API boleh diterjemahkan nanti |
| 🖨️ **Cetak** | Halaman cetak/PDF/kartu — prioritas setelah halaman utama |

---

## 3. Peta Modul & Fitur

Ringkasan per area (jumlah file PHP, titik masuk utama, namespace yang disarankan):

| Modul / Area | File | Titik masuk utama | Namespace | Status area |
| --- | ---: | --- | --- | --- |
| Landing & portal publik | 14 | `index.php`, `about.php`, `kontak.php`, `faq.php`, `informasi.php`, `berita.php`, `perpustakaan.php`, `apps.php`, `cbt.php`, `pengumuman.php` | `home.*`, `about.*`, `contact.*`, `faq.*`, `info.*`, `news.*`, `library.*`, `apps.*`, `cbt.*` | 🟡 `index`, `about`, `faq`, `apps`, `cbt` selesai; sisanya belum |
| Shell publik | 3 | `includes/navbar.php`, `includes/footer.php`, `includes/live_chat_widget.php` | `pub.*`, `footer.*`, `chat.*` | ✅ navbar/footer; 🟡 live chat |
| Autentikasi | 6 | `auth/login.php`, `auth/forgot_password.php`, `auth/google_callback.php`, `auth/microsoft_callback.php`, `auth/logout.php`, `auth/register.php` | `auth.*` | ✅ login; 🟡 forgot password & callback |
| Shell dashboard | 7 | `dashboard/index.php`, `dashboard/includes/header.php`, `dashboard/includes/footer.php`, `dashboard/profile.php`, `dashboard/notifications.php`, `dashboard/parent_overview.php`, `dashboard/privacy_center.php`, `dashboard/support_tickets.php`, `dashboard/apps_hub.php` | `shell.*`, `dash_footer.*`, `page.*`, `notif.*`, `dash.*`, `profile.*` | ✅ shell, judul modul & notifikasi; 🟡 isi halaman |
| Administrasi (`dashboard/admin`) | 27 | `users.php`, `settings.php`, `ppdb.php`, `classes.php`, `promotion.php`, `student_*`, `duk_gtk.php`, `backup.php`, `audit_logs.php`, `live_chat.php`, `faq.php`, `guest_book.php`, `contact_messages.php`, `wa_gateway.php`, `external_apis.php`, `sync_monitor.php`, `student_360.php`, `student_risk.php`, `competency_analytics.php` | `admin.*` | 🟡 |
| Akademik (`dashboard/akademik`) | 20 | `timetable.php`, `timetable_auto.php`, `journal.php`, `curriculum.php`, `materials.php`, `assignments.php`, `gradebook.php`, `report_card.php`, `report_card_bulk.php`, `p5_*`, `homeroom.php`, `calendar.php`, `pkl.php`, `dapodik_sync.php`, `live_classes.php`, `live_class_detail.php` | `akademik.*` | 🟡 `live_classes`, `pkl`, `dapodik_sync` parsial |
| Ujian / CBT (`dashboard/Modul-ujian`) | 10 | `exams.php`, `exam_questions.php`, `exam_take.php`, `exam_results.php`, `exam_card.php`, `exam_print.php`, `exam_import.php`, `exam_export.php`, `exam_autosave.php`, `exam_item_analysis.php` | `exam.*` | 🟡 |
| Keuangan (`dashboard/keuangan`) | 12 | `payments.php`, `expenses.php`, `savings.php`, `scholarships.php`, `payroll.php`, `payroll_slip.php`, `financial_report.php`, `financial_export.php`, `financial_print.php`, `bos_report.php`, `receipt.php`, `receipt_verify.php` | `keuangan.*` | 🟡 `savings` & `scholarships` 1 kunci |
| Kantin (`dashboard/kantin`) | 6 | `index.php`, `partner.php`, `partners.php`, `closing.php`, `receipt.php`, `permit_print.php` | `kantin.*` | 🟡 |
| Asrama (`dashboard/asrama`) | 1 | `index.php` | `asrama.*` | 🟡 |
| Perpustakaan (`dashboard/perpustakaan`) | 11 | `books.php`, `loans.php`, `scan.php`, `visitors.php`, `reservations.php`, `clearance.php`, `stock_opname.php`, `print_labels.php`, `member_card.php`, `reader.php`, `_nav.php` | `perpus.*` | 🟡 |
| Presensi (`dashboard/presensi`) | 9 | `attendance.php`, `attendance_report.php`, `attendance_export.php`, `attendance_print.php`, `scan_qr.php`, `teacher_attendance.php`, `staff_leave.php`, `staff_leave_print.php`, `qr_card.php` | `presensi.*` | 🟡 |
| Surat-menyurat (`dashboard/surat`) | 8 | `requests.php`, `request_print.php`, `letter_registry.php`, `archives.php`, `sppd.php`, `sppd_print.php`, `disposition_print.php`, `expedition_print.php` | `surat.*` | 🟡 |
| Sarpras (`dashboard/sarpras`) | 6 | `inventory.php`, `consumables.php`, `maintenance_tickets.php`, `preventif.php`, `inventory_labels.php`, `kir_print.php` | `sarpras.*` | 🟡 |
| Ekskul (`dashboard/ekskul`) | 5 | `index.php`, `detail.php`, `attendance.php`, `achievements.php`, `print_certificate.php` | `ekskul.*` | 🟡 |
| BK (`dashboard/bk`) | 2 | `counseling.php`, `counseling_letter.php` | `bk.*` | 🟡 |
| Alumni (`dashboard/alumni`) | 3 | `legalisir.php`, `legalisir_print.php`, `tracer_study.php` | `alumni.*` | 🟡 |
| Informasi (`dashboard/informasi`) | 3 | `announcements.php`, `news.php`, `print_announcement.php` | `info.*` | 🟡 |
| UKS (`dashboard/uks`) | 1 | `index.php` | `uks.*` | 🟡 1 kunci |
| E-Voting (`dashboard/evoting`) | 1 | `index.php` | `evoting.*` | 🟡 1 kunci |
| Pesan (`dashboard/pesan`) | 1 | `messages.php` | `pesan.*` | 🟡 |
| PPDB publik (`ppdb/`) | 6 | `ppdb.php`, `ppdb_cbt.php`, `ppdb_card.php`, `ppdb_payment.php`, `ppdb_statement.php`, `ppdb_verify.php` | `ppdb.*` | 🟡 |
| Verifikasi & mitra publik | 2 | `verify_document.php`, `mitra_kantin.php`, `verify_mitra_kantin.php`, `tracer_publik.php` | `verify.*`, `mitra.*`, `tracer.*` | 🟡 |
| API | 8 | `api/v1/index.php`, `api/v1/docs.php`, `api/live_chat.php`, `api/payment_webhook.php`, `api/push_subscribe.php`, `api/rfid_attendance.php`, `api/rfid_library.php`, `api/live_support.php` | `api.*` | ⚙️ |
| Error | 22 | `error/render.php`, `error/error_data.php`, `error/*.php` (400–504) | `error.*` | 🟡 (render.php) |
| Konfigurasi & helper | 24 | `config/*.php` | `config.*` | ⚙️ |
| Cron | 8 | `cron/*.php` | — (log saja) | ⚙️ |
| Engine NLP | 18 | `engine/NLP/*.php` | `ai.*` | ⚙️ |
| Tes | 1 | `tests/run_tests.php` | — | ⚙️ |

> Catatan: pesan kesalahan backend/API umumnya berbahasa Indonesia dan dibaca pengguna akhir.
> Terjemahkannya disarankan setelah UI halaman selesai, dengan namespace `error.*` dan `api.*`.

---

## 4. Gelombang Pengerjaan (Roadmap)

| Gelombang | Cakupan | Alasan prioritas | Status |
| --- | --- | --- | --- |
| **0. Fondasi** | `config/i18n.php`, kamus, pemilih bahasa, `<html lang>`, parity test | Semua halaman bergantung pada lapisan ini | ✅ selesai |
| **1. Shell publik** | `includes/navbar.php`, `includes/footer.php` | Muncul di seluruh halaman publik | ✅ selesai |
| **2. Halaman publik inti** | `index.php`, `about.php`, `faq.php`, `apps.php`, `cbt.php`, `informasi.php`, `berita.php`, `perpustakaan.php`, `kontak.php` | Wajah pertama sekolah, tanpa login | 🟡 berjalan (`index`, `about`, `faq`, `apps`, `cbt` selesai) |
| **3. PPDB & verifikasi publik** | `ppdb/*`, `verify_document.php`, `mitra_kantin.php`, `tracer_publik.php` | Digunakan calon siswa & masyarakat | 🟡 |
| **4. Login & dashboard inti** | `auth/login.php`, `auth/forgot_password.php`, `dashboard/index.php`, `profile.php`, `notifications.php`, `parent_overview.php` | Titik masuk semua peran | 🟡 |
| **5. Shell dashboard lanjutan** | `dashboard/includes/header.php` (judul modul & notifikasi), `dashboard/index.php` | Judul halaman terlihat di semua modul | 🟡 |
| **6. Modul layanan** | admin, akademik, ujian, keuangan, perpustakaan, presensi, surat, sarpras, ekskul, kantin, asrama, BK, alumni, informasi, UKS, e-voting, pesan | Modul operasional harian | 🟡 |
| **7. Cetak/PDF/kartu** | seluruh file `*_print.php`, `*_card.php`, `receipt.php`, `slip`, `certificate` | Mengikuti bahasa halaman induk | 🟡 |
| **8. API, error & engine** | `api/*`, `error/*`, pesan helper | Pengguna akhir membaca pesan error | 🟡 |

---

## 5. Inventaris Lengkap Per File

Kolom **Peran**: `Halaman`, `Cetak`, `API`, `Include`, `Config`, `Cron`, `Engine`, `Tes`.
Kolom **i18n**: jumlah pemakaian `__t()` saat pemindaian terakhir (0 = belum tersentuh).
Kolom **Status** mengikuti legenda di atas.

| File | Peran | `__t()` | Status |
| --- | --- | ---: | --- |
| `about.php` | Halaman | 77 | Selesai |
| `api\live_chat.php` | API | 0 | Backend/API |
| `api\live_support.php` | API | 0 | Backend/API |
| `api\payment_webhook.php` | API | 0 | Backend/API |
| `api\push_subscribe.php` | API | 0 | Backend/API |
| `api\rfid_attendance.php` | API | 0 | Backend/API |
| `api\rfid_library.php` | API | 0 | Backend/API |
| `api\v1\docs.php` | API | 10 | Sebagian |
| `api\v1\index.php` | API | 0 | Backend/API |
| `apps.php` | Halaman | 81 | Selesai |
| `auth\forgot_password.php` | Halaman | 71 | Sebagian |
| `auth\google_callback.php` | Halaman | 8 | Selesai |
| `auth\login.php` | Halaman | 59 | Selesai |
| `auth\logout.php` | Halaman | 0 | Belum |
| `auth\microsoft_callback.php` | Halaman | 8 | Selesai |
| `auth\register.php` | Halaman | 0 | Belum |
| `berita.php` | Halaman | 75 | Selesai |
| `cbt.php` | Halaman | 48 | Selesai |
| `config\ai_chat_helper.php` | Config | 0 | Backend/API |
| `config\captcha_helper.php` | Config | 0 | Backend/API |
| `config\database.php` | Config | 0 | Backend/API |
| `config\esign_helper.php` | Config | 0 | Backend/API |
| `config\evoting_helper.php` | Config | 0 | Backend/API |
| `config\fcm_helper.php` | Config | 0 | Backend/API |
| `config\feature_helper.php` | Config | 0 | Backend/API |
| `config\i18n.php` | Config | 22 | Sebagian |
| `config\jwt_helper.php` | Config | 0 | Backend/API |
| `config\kantin_helper.php` | Config | 0 | Backend/API |
| `config\kantin_partner_helper.php` | Config | 0 | Backend/API |
| `config\live_class_helper.php` | Config | 0 | Backend/API |
| `config\local_ai_helper.php` | Config | 0 | Backend/API |
| `config\mail_helper.php` | Config | 0 | Backend/API |
| `config\payment_helper.php` | Config | 0 | Backend/API |
| `config\payroll_helper.php` | Config | 0 | Backend/API |
| `config\push_helper.php` | Config | 0 | Backend/API |
| `config\report_card_helper.php` | Config | 0 | Backend/API |
| `config\sms_helper.php` | Config | 0 | Backend/API |
| `config\telegram_helper.php` | Config | 0 | Backend/API |
| `config\thermal_helper.php` | Config | 0 | Backend/API |
| `config\upload_helper.php` | Config | 0 | Backend/API |
| `config\weather_helper.php` | Config | 0 | Backend/API |
| `config\zoom_helper.php` | Config | 0 | Backend/API |
| `cron\ai_knowledge_sync.php` | Cron | 0 | Backend/API |
| `cron\auto_billing.php` | Cron | 0 | Backend/API |
| `cron\backup_database.php` | Cron | 0 | Backend/API |
| `cron\daily_reminders.php` | Cron | 0 | Backend/API |
| `cron\evoting_scheduler.php` | Cron | 0 | Backend/API |
| `cron\live_class_reminders.php` | Cron | 0 | Backend/API |
| `cron\retention_cleanup.php` | Cron | 0 | Backend/API |
| `cron\retry_notifications.php` | Cron | 0 | Backend/API |
| `dashboard\admin\audit_logs.php` | Halaman | 12 | Sebagian |
| `dashboard\admin\backup.php` | Halaman | 39 | Sebagian |
| `dashboard\admin\classes.php` | Halaman | 43 | Sebagian |
| `dashboard\admin\competency_analytics.php` | Halaman | 53 | Sebagian |
| `dashboard\admin\contact_messages.php` | Halaman | 69 | Sebagian |
| `dashboard\admin\duk_gtk.php` | Halaman | 128 | Sebagian |
| `dashboard\admin\external_apis.php` | Halaman | 276 | Sebagian |
| `dashboard\admin\faq.php` | Halaman | 91 | Sebagian |
| `dashboard\admin\guest_book.php` | Halaman | 90 | Sebagian |
| `dashboard\admin\klapper.php` | Halaman | 50 | Selesai |
| `dashboard\admin\live_chat.php` | Halaman | 261 | Sebagian |
| `dashboard\admin\live_support.php` | Halaman | 0 | Belum |
| `dashboard\admin\ppdb.php` | Halaman | 383 | Sebagian |
| `dashboard\admin\ppdb_attendance_print.php` | Halaman | 46 | Sebagian |
| `dashboard\admin\promotion.php` | Halaman | 85 | Sebagian |
| `dashboard\admin\settings.php` | Halaman | 240 | Sebagian |
| `dashboard\admin\student_360.php` | Halaman | 98 | Sebagian |
| `dashboard\admin\student_aid.php` | Halaman | 75 | Sebagian |
| `dashboard\admin\student_master_book.php` | Halaman | 73 | Sebagian |
| `dashboard\admin\student_monthly_report.php` | Halaman | 57 | Sebagian |
| `dashboard\admin\student_mutation.php` | Halaman | 71 | Sebagian |
| `dashboard\admin\student_mutation_print.php` | Halaman | 40 | Sebagian |
| `dashboard\admin\student_profile_print.php` | Halaman | 43 | Sebagian |
| `dashboard\admin\student_risk.php` | Halaman | 25 | Sebagian |
| `dashboard\admin\sync_monitor.php` | Halaman | 14 | Sebagian |
| `dashboard\admin\users.php` | Halaman | 146 | Sebagian |
| `dashboard\admin\wa_gateway.php` | Halaman | 90 | Sebagian |
| `dashboard\akademik\assignments.php` | Halaman | 78 | Sebagian |
| `dashboard\akademik\calendar.php` | Halaman | 77 | Sebagian |
| `dashboard\akademik\curriculum.php` | Halaman | 83 | Sebagian |
| `dashboard\akademik\dapodik_sync.php` | Halaman | 44 | Sebagian |
| `dashboard\akademik\gradebook.php` | Halaman | 53 | Sebagian |
| `dashboard\akademik\gradebook_export.php` | Halaman | 25 | Sebagian |
| `dashboard\akademik\gradebook_print.php` | Halaman | 47 | Sebagian |
| `dashboard\akademik\homeroom.php` | Halaman | 85 | Sebagian |
| `dashboard\akademik\journal.php` | Halaman | 98 | Sebagian |
| `dashboard\akademik\live_class_detail.php` | Halaman | 85 | Sebagian |
| `dashboard\akademik\live_classes.php` | Halaman | 85 | Sebagian |
| `dashboard\akademik\materials.php` | Halaman | 48 | Sebagian |
| `dashboard\akademik\p5_assessment.php` | Halaman | 69 | Sebagian |
| `dashboard\akademik\p5_projects.php` | Halaman | 83 | Sebagian |
| `dashboard\akademik\p5_report.php` | Halaman | 66 | Sebagian |
| `dashboard\akademik\pkl.php` | Halaman | 44 | Sebagian |
| `dashboard\akademik\report_card.php` | Halaman | 262 | Sebagian |
| `dashboard\akademik\report_card_bulk.php` | Halaman | 73 | Sebagian |
| `dashboard\akademik\timetable.php` | Halaman | 35 | Sebagian |
| `dashboard\akademik\timetable_auto.php` | Halaman | 20 | Sebagian |
| `dashboard\alumni\legalisir.php` | Halaman | 87 | Sebagian |
| `dashboard\alumni\legalisir_print.php` | Halaman | 45 | Sebagian |
| `dashboard\alumni\tracer_study.php` | Halaman | 207 | Sebagian |
| `dashboard\apps_hub.php` | Halaman | 82 | Sebagian |
| `dashboard\asrama\index.php` | Halaman | 141 | Sebagian |
| `dashboard\bk\counseling.php` | Halaman | 95 | Sebagian |
| `dashboard\bk\counseling_letter.php` | Halaman | 58 | Sebagian |
| `dashboard\ekskul\achievements.php` | Halaman | 116 | Sebagian |
| `dashboard\ekskul\attendance.php` | Halaman | 30 | Sebagian |
| `dashboard\ekskul\detail.php` | Halaman | 156 | Sebagian |
| `dashboard\ekskul\index.php` | Halaman | 108 | Sebagian |
| `dashboard\ekskul\print_certificate.php` | Cetak | 31 | Sebagian |
| `dashboard\evoting\index.php` | Halaman | 89 | Sebagian |
| `dashboard\includes\footer.php` | Include | 13 | Selesai |
| `dashboard\includes\header.php` | Include | 209 | Selesai |
| `dashboard\index.php` | Halaman | 562 | Sebagian |
| `dashboard\informasi\announcements.php` | Halaman | 129 | Sebagian |
| `dashboard\informasi\news.php` | Halaman | 170 | Sebagian |
| `dashboard\informasi\print_announcement.php` | Cetak | 31 | Sebagian |
| `dashboard\kantin\closing.php` | Halaman | 56 | Sebagian |
| `dashboard\kantin\index.php` | Halaman | 191 | Sebagian |
| `dashboard\kantin\partner.php` | Halaman | 52 | Sebagian |
| `dashboard\kantin\partners.php` | Halaman | 57 | Sebagian |
| `dashboard\kantin\permit_print.php` | Halaman | 30 | Sebagian |
| `dashboard\kantin\receipt.php` | Cetak | 20 | Sebagian |
| `dashboard\keuangan\bos_report.php` | Halaman | 73 | Sebagian |
| `dashboard\keuangan\expenses.php` | Halaman | 58 | Sebagian |
| `dashboard\keuangan\financial_export.php` | Halaman | 31 | Sebagian |
| `dashboard\keuangan\financial_print.php` | Halaman | 38 | Sebagian |
| `dashboard\keuangan\financial_report.php` | Halaman | 41 | Sebagian |
| `dashboard\keuangan\payments.php` | Halaman | 177 | Sebagian |
| `dashboard\keuangan\payroll.php` | Halaman | 108 | Sebagian |
| `dashboard\keuangan\payroll_slip.php` | Cetak | 42 | Sebagian |
| `dashboard\keuangan\receipt.php` | Cetak | 37 | Sebagian |
| `dashboard\keuangan\receipt_verify.php` | Halaman | 26 | Sebagian |
| `dashboard\keuangan\savings.php` | Halaman | 65 | Sebagian |
| `dashboard\keuangan\scholarships.php` | Halaman | 44 | Sebagian |
| `dashboard\Modul-ujian\exam_autosave.php` | Halaman | 16 | Sebagian |
| `dashboard\Modul-ujian\exam_card.php` | Cetak | 44 | Sebagian |
| `dashboard\Modul-ujian\exam_export.php` | Halaman | 27 | Sebagian |
| `dashboard\Modul-ujian\exam_import.php` | Halaman | 17 | Sebagian |
| `dashboard\Modul-ujian\exam_item_analysis.php` | Halaman | 17 | Sebagian |
| `dashboard\Modul-ujian\exam_print.php` | Halaman | 123 | Sebagian |
| `dashboard\Modul-ujian\exam_questions.php` | Halaman | 122 | Sebagian |
| `dashboard\Modul-ujian\exam_results.php` | Halaman | 256 | Sebagian |
| `dashboard\Modul-ujian\exam_take.php` | Halaman | 157 | Sebagian |
| `dashboard\Modul-ujian\exams.php` | Halaman | 277 | Sebagian |
| `dashboard\notifications.php` | Halaman | 32 | Selesai |
| `dashboard\parent_overview.php` | Halaman | 13 | Selesai |
| `dashboard\perpustakaan\_nav.php` | Halaman | 20 | Sebagian |
| `dashboard\perpustakaan\books.php` | Halaman | 158 | Sebagian |
| `dashboard\perpustakaan\clearance.php` | Halaman | 38 | Sebagian |
| `dashboard\perpustakaan\loans.php` | Halaman | 111 | Sebagian |
| `dashboard\perpustakaan\member_card.php` | Cetak | 78 | Sebagian |
| `dashboard\perpustakaan\print_labels.php` | Cetak | 19 | Sebagian |
| `dashboard\perpustakaan\reader.php` | Halaman | 16 | Sebagian |
| `dashboard\perpustakaan\reservations.php` | Halaman | 59 | Sebagian |
| `dashboard\perpustakaan\scan.php` | Halaman | 134 | Sebagian |
| `dashboard\perpustakaan\stock_opname.php` | Halaman | 94 | Sebagian |
| `dashboard\perpustakaan\visitors.php` | Halaman | 126 | Sebagian |
| `dashboard\pesan\messages.php` | Halaman | 23 | Sebagian |
| `dashboard\presensi\attendance.php` | Halaman | 84 | Sebagian |
| `dashboard\presensi\attendance_export.php` | Halaman | 61 | Sebagian |
| `dashboard\presensi\attendance_print.php` | Halaman | 79 | Sebagian |
| `dashboard\presensi\attendance_report.php` | Halaman | 60 | Sebagian |
| `dashboard\presensi\qr_card.php` | Cetak | 43 | Sebagian |
| `dashboard\presensi\scan_qr.php` | Halaman | 92 | Sebagian |
| `dashboard\presensi\staff_leave.php` | Halaman | 71 | Sebagian |
| `dashboard\presensi\staff_leave_print.php` | Halaman | 53 | Sebagian |
| `dashboard\presensi\teacher_attendance.php` | Halaman | 70 | Sebagian |
| `dashboard\privacy_center.php` | Halaman | 42 | Selesai |
| `dashboard\profile.php` | Halaman | 112 | Sebagian |
| `dashboard\sarpras\consumables.php` | Halaman | 87 | Sebagian |
| `dashboard\sarpras\inventory.php` | Halaman | 162 | Sebagian |
| `dashboard\sarpras\inventory_labels.php` | Halaman | 19 | Sebagian |
| `dashboard\sarpras\kir_print.php` | Halaman | 42 | Sebagian |
| `dashboard\sarpras\maintenance_tickets.php` | Halaman | 88 | Sebagian |
| `dashboard\sarpras\preventif.php` | Halaman | 37 | Sebagian |
| `dashboard\support_tickets.php` | Halaman | 76 | Sebagian |
| `dashboard\surat\archives.php` | Halaman | 106 | Sebagian |
| `dashboard\surat\disposition_print.php` | Halaman | 55 | Sebagian |
| `dashboard\surat\expedition_print.php` | Halaman | 24 | Sebagian |
| `dashboard\surat\letter_registry.php` | Halaman | 104 | Sebagian |
| `dashboard\surat\request_print.php` | Halaman | 400 | Sebagian |
| `dashboard\surat\requests.php` | Halaman | 159 | Sebagian |
| `dashboard\surat\sppd.php` | Halaman | 67 | Sebagian |
| `dashboard\surat\sppd_print.php` | Halaman | 76 | Sebagian |
| `dashboard\uks\index.php` | Halaman | 45 | Sebagian |
| `engine\NLP\ChatbotAI.php` | Engine | 0 | Backend/API |
| `engine\NLP\CodeAssistant.php` | Engine | 0 | Backend/API |
| `engine\NLP\CognitiveEquilibrium.php` | Engine | 0 | Backend/API |
| `engine\NLP\CognitiveSynthesizer.php` | Engine | 0 | Backend/API |
| `engine\NLP\ConversationMemory.php` | Engine | 0 | Backend/API |
| `engine\NLP\DiscourseOrchestrator.php` | Engine | 0 | Backend/API |
| `engine\NLP\DocumentRAG.php` | Engine | 0 | Backend/API |
| `engine\NLP\EmotionalIntelligence.php` | Engine | 0 | Backend/API |
| `engine\NLP\EpisodicSlicer.php` | Engine | 0 | Backend/API |
| `engine\NLP\KnowledgeBank.php` | Engine | 0 | Backend/API |
| `engine\NLP\LogicPuzzleSolver.php` | Engine | 0 | Backend/API |
| `engine\NLP\MathSolver.php` | Engine | 0 | Backend/API |
| `engine\NLP\PersonaEngine.php` | Engine | 0 | Backend/API |
| `engine\NLP\Reasoner.php` | Engine | 0 | Backend/API |
| `engine\NLP\SemanticEmbeddings.php` | Engine | 0 | Backend/API |
| `engine\NLP\TextGenerator.php` | Engine | 0 | Backend/API |
| `engine\NLP\TextProcessor.php` | Engine | 0 | Backend/API |
| `engine\NLP\TfIdfMatcher.php` | Engine | 0 | Backend/API |
| `error\400.php` | Halaman | 0 | Belum |
| `error\401.php` | Halaman | 0 | Belum |
| `error\402.php` | Halaman | 0 | Belum |
| `error\403.php` | Halaman | 0 | Belum |
| `error\404.php` | Halaman | 0 | Belum |
| `error\405.php` | Halaman | 0 | Belum |
| `error\408.php` | Halaman | 0 | Belum |
| `error\409.php` | Halaman | 0 | Belum |
| `error\410.php` | Halaman | 0 | Belum |
| `error\413.php` | Halaman | 0 | Belum |
| `error\414.php` | Halaman | 0 | Belum |
| `error\415.php` | Halaman | 0 | Belum |
| `error\419.php` | Halaman | 0 | Belum |
| `error\422.php` | Halaman | 0 | Belum |
| `error\429.php` | Halaman | 0 | Belum |
| `error\500.php` | Halaman | 0 | Belum |
| `error\502.php` | Halaman | 0 | Belum |
| `error\503.php` | Halaman | 0 | Belum |
| `error\504.php` | Halaman | 0 | Belum |
| `error\error_data.php` | Halaman | 189 | Sebagian |
| `error\index.php` | Halaman | 0 | Belum |
| `error\render.php` | Halaman | 65 | Sebagian |
| `faq.php` | Halaman | 40 | Selesai |
| `includes\footer.php` | Include | 20 | Selesai |
| `includes\live_chat_widget.php` | Include | 81 | Sebagian |
| `includes\navbar.php` | Include | 72 | Selesai |
| `index.php` | Halaman | 77 | Selesai |
| `informasi.php` | Halaman | 74 | Selesai |
| `kontak.php` | Halaman | 255 | Sebagian |
| `mitra_kantin.php` | Halaman | 52 | Selesai |
| `pengumuman.php` | Halaman | 40 | Selesai |
| `perpustakaan.php` | Halaman | 137 | Sebagian |
| `ppdb\ppdb.php` | Halaman | 334 | Sebagian |
| `ppdb\ppdb_card.php` | Halaman | 81 | Sebagian |
| `ppdb\ppdb_cbt.php` | Halaman | 68 | Sebagian |
| `ppdb\ppdb_payment.php` | Halaman | 23 | Sebagian |
| `ppdb\ppdb_statement.php` | Halaman | 62 | Sebagian |
| `ppdb\ppdb_verify.php` | Halaman | 19 | Sebagian |
| `tests\run_tests.php` | Tes | 4 | Sebagian |
| `tracer_publik.php` | Halaman | 36 | Selesai |
| `verify_document.php` | Halaman | 153 | Sebagian |
| `verify_mitra_kantin.php` | Halaman | 12 | Selesai |
---

## 6. Checklist QA Saat Menerjemahkan Halaman

- [ ] Semua teks UI statis memakai `__t()` dengan kunci yang ada di **kedua** kamus.
- [ ] Atribut `title`, `placeholder`, `aria-label`, `alt` ikut diterjemahkan.
- [ ] Teks yang dibentuk JavaScript memakai objek i18n (`i18nJs`/`json_encode`).
- [ ] Tanggal memakai `formatI18nDate()`; nama hari/bulan terlokalisasi.
- [ ] `php -l` bersih pada setiap file yang diubah.
- [ ] Halaman diuji dengan `?lang=id` dan `?lang=en` (desktop + mobile).
- [ ] Data dari database (judul berita, pengumuman, nama orang) tidak ikut diterjemahkan.
- [ ] Tidak ada kunci duplikat dalam satu kamus.
- [ ] Kunci yatim (dipakai `__t` tapi tidak ada di kamus) ditemukan lewat grep.

Contoh cepat pemeriksaan paritas kamus:

```powershell
php -r "require 'config/i18n.php'; $id = require 'lang/id.php'; $en = require 'lang/en.php'; var_dump(array_diff(array_keys($id), array_keys($en)));"
```

---

## 7. Menambah Bahasa Baru (mis. `ar`, `jv`)

1. Tambahkan kode bahasa ke `getSupportedLangs()` di `config/i18n.php`.
2. Buat `lang/<kode>.php` dengan **seluruh kunci** dari `lang/id.php`.
3. `getCurrentLang()` otomatis menerima `?lang=<kode>`; tautan pemilih bahasa mengikuti.
4. Bila perlu arah tulisan kanan-ke-kiri, tambahkan dukungan `dir="rtl"` pada shell.
5. Jalankan halaman uji `tests/run_tests.php` dan cek paritas kamus.

---

## 8. Batasan yang Diketahui

- **Konten database** (pengumuman, berita, FAQ, jawaban chat, materi) tetap dalam bahasa aslinya;
  menerjemahkannya memerlukan kolom ganda di skema atau layanan penerjemah.
- **Format angka/mata uang** masih memakai format Indonesia (`formatRupiah`, koma desimal).
- **Dokumen cetak/PDF** mengikuti bahasa aktif halaman, tetapi isi dokumen resmi
  (nomor surat, istilah hukum) tidak diubah.
- **Template pesan eksternal** (WhatsApp, email, push) belum dikelola lewat kamus.
- **Sentinel AI** mendeteksi bahasa pesan secara luas: skrip Unicode (Arab, Han, Hangul, Hiragana/Katakana, Kiril, Yunani, Devanagari, Thai, dan lainnya) serta profil kata fungsi banyak bahasa Latin (Indonesia, Inggris, Melayu, Jawa, Sunda, Spanyol, Portugis, Prancis, Italia, Jerman, Belanda, Polandia, Turki, Vietnam, Tagalog, Swedia, Finlandia, Denmark, Norwegia, Ceko, Hungaria, Rumania). Balasan tetap dibuat hanya untuk bahasa yang tersedia di `getSupportedLangs()` (Indonesia/Inggris); bahasa lain dipetakan ke bahasa aktif lewat `getReplyLang()`. Lapisan percakapan, data pribadi per modul, komponen NLP inti (memori sesi, intelijen emosional, keseimbangan kognitif, orkestrasi wacana, matematika dasar, klarifikasi persona, framing jawaban, sitasi RAG), dan respons intent umum (salam, identitas, kemampuan, kabar, terima kasih, perpisahan, bantuan, humor, tips, serta intent sekolah) sudah punya versi Inggris. Isi knowledge base/FAQ, ensiklopedia sains, dan materi kreatif (pantun, puisi, cerita) tetap mengikuti bahasa sumbernya.
- **Nama modul di sidebar dan judul halaman** di `dashboard/includes/header.php` sudah diterjemahkan
  (namespace `page.*`), tetapi **isi halaman modul** masih banyak yang berbahasa Indonesia.
