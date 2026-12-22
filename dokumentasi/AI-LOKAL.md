# Integrasi AI Lokal (Tanpa API Pihak Ketiga)

Semua kecerdasan buatan dalam perubahan ini berjalan **100% di server sekolah** menggunakan PHP murni:
tanpa API key, tanpa model pra-terlatih, tanpa kuota token, dan tanpa mengirim data siswa ke pihak luar.

## 1. Komponen Inti

`config/local_ai_helper.php` menyediakan fungsi murni yang dapat dipakai ulang:

| Fungsi | Kegunaan |
| :--- | :--- |
| `localAiTokens()` / `localAiNormalize()` | Tokenisasi, normalisasi, pembuangan stopword Indonesia/Inggris |
| `localAiSimilarity()` | Kemiripan kosinus berbasis term frequency |
| `localAiSummarize()` | Ringkasan ekstraktif (memilih kalimat paling representatif) |
| `localAiKeywords()` | Ekstraksi kata kunci |
| `localAiClassify()` | Klasifikasi teks berbasis kata kunci berbobot |
| `localAiAnswerFromKnowledge()` | Pencocokan Q&A untuk basis pengetahuan |
| `localAiTriageTicket()` | Triase kategori & prioritas tiket/pesan |
| `localAiDraftReply()` | Draf balasan resmi berbasis kategori |
| `localAiRiskScore()` | Skor risiko multi-sinyal yang dapat dijelaskan |
| `localAiAnomalyScores()` | Deteksi anomali statistik (z-score) |
| `localAiRankByQuery()` | Ranking pencarian semantik ringan |
| `localAiRecommendBooks()` | Rekomendasi buku dari afinitas riwayat pinjam |
| `localAiItemAdvice()` | Saran revisi butir soal CBT |
| `localAiReportNarrative()` | Narasi rapor dua sisi dari komponen nilai nyata |
| `localAiP5Note()` | Catatan proses P5 per kombinasi predikat dimensi |

## 2. Titik Integrasi yang Sudah Terpasang

1. **E-Rapor** - `dashboard/akademik/report_card.php`
   Deskripsi capaian tidak lagi template per rentang nilai; disusun dari Tugas, Ulangan Harian, UTS, UKK, dan Presensi siswa tersebut.
2. **Penilaian P5** - `dashboard/akademik/p5_assessment.php`
   Setiap siswa mendapat saran catatan dari kombinasi predikat rubriknya, tombol **Saran Lokal**, dan tombol rekomendasi massal memakai saran per siswa.
3. **Analisis Butir CBT** - `dashboard/Modul-ujian/exam_item_analysis.php`
   Kolom **Saran Lokal** menandai butir terlalu mudah/sukar, daya beda negatif, dan pengecoh yang tidak dipilih.
4. **Perpustakaan Digital** - `perpustakaan.php`, `dashboard/perpustakaan/books.php`
   Pencarian memakai ranking semantik (typo/sinonim/deskripsi tetap ketemu), plus panel rekomendasi buku dari riwayat pinjam pengguna.
5. **Antrean Pembelajaran AI** - `config/ai_chat_helper.php`, `api/live_chat.php`, `dashboard/admin/live_chat.php`
   Pertanyaan yang tidak dikenali chatbot otomatis masuk antrean. Staf meninjau, mengisi jawaban resmi, lalu menyetujui agar dipelajari Sentinel NLP. Tidak ada jawaban yang diajarkan otomatis tanpa persetujuan.
6. **Sinkronisasi Pengetahuan** - `cron/ai_knowledge_sync.php`
   Menarik FAQ terbit dan pengumuman aktif ke `sentinel_nlp_knowledge` agar jawaban chatbot sesuai sumber resmi.
7. **Triase Tiket Bantuan** - `dashboard/support_tickets.php`
   Saat pengguna mengetik subjek/uraian, asisten lokal menyarankan kategori dan prioritas (bisa diterapkan 1 klik, tidak memaksa).
8. **Kotak Masuk Pesan Tamu** - `dashboard/admin/contact_messages.php`
   Setiap pesan diberi badge saran kategori/prioritas, dan tombol balas WhatsApp memakai draf balasan resmi sesuai kategori.
9. **Sinyal Risiko Siswa** - `dashboard/admin/student_risk.php`
   Skor gabungan dari alpa berulang, nilai rendah, poin BK, dan tunggakan; setiap faktor ditampilkan dengan kontribusinya dan tetap wajib ditinjau manusia.
10. **Buku Kas Umum** - `dashboard/keuangan/expenses.php`
    Nominal pengeluaran yang menyimpang jauh dari pola periode ditandai **Perlu ditinjau** (z-score).

## 3. Menjalankan Sinkronisasi Pengetahuan

```bash
php cron/ai_knowledge_sync.php --dry-run
php cron/ai_knowledge_sync.php
```

Atau via HTTP dengan `CRON_SECRET`:

```text
https://sekolah.example/cron/ai_knowledge_sync.php?secret=RAHASIA
```

Jadwalkan harian setelah jadwal backup, misalnya pukul 02.00.

## 4. Batasan yang Disengaja

Tanpa model pihak ketiga, fitur berikut **tidak** dapat diimplementasikan secara akurat dan karena itu tidak dikerjakan:

- OCR dokumen (bukti transfer, KK, akta, ijazah, surat masuk)
- Analisis gambar/vision (proctoring webcam, deteksi tanda tangan palsu)
- Speech-to-text / text-to-speech
- Model generatif besar untuk esai panjang atau chat bebas

Yang tersedia sebagai gantinya adalah NLP statistik lokal, klasifikasi kata kunci, ringkasan ekstraktif, skor risiko, anomali, dan rekomendasi berbasis aturan data - semuanya dapat diaudit dan tidak memerlukan layanan luar.

## 5. Pengujian

```bash
php tests/run_tests.php
```

Test suite mencakup 24 pengujian baru untuk seluruh fungsi `localAi*` (termasuk kasus teks kosong, data kurang, dan pencocokan lemah).
