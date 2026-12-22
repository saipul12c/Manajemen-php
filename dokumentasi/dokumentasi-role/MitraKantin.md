# 🏪 Panduan Operasional Peran: Mitra Kantin (Kemitraan Usaha Kantin Sekolah)
**Sistem Informasi Manajemen Sekolah Terpadu — Manajemen-PHP v1.3.0**

---

## 1. Ringkasan Peran & Ruang Lingkup Usaha

Peran **Mitra Kantin** (`mitra_kantin`) adalah pemilik atau penanggung jawab usaha kantin yang telah lolos verifikasi kemitraan sekolah. Mitra bukan pegawai sekolah dan **tidak mendaftar akun sendiri**: akun dibuat otomatis oleh sistem setelah pengajuan kemitraannya disetujui oleh Administrator atau Staf Tata Usaha.

Wewenang utama mitra:
- Mengelola katalog produk **miliknya sendiri** (tambah, ubah, nonaktifkan, unggah foto).
- Memantau stok, produk aktif, penjualan hari ini/bulan ini, dan jumlah transaksi.
- Mengunduh dan mencetak surat izin kemitraan, serta membagikan tautan verifikasi publiknya.

### 🛡️ Batasan Wewenang & Kontrol Akses (RBAC)
- **Isolasi Data Mitra:** seluruh aksi produk dibatasi `partner_id` milik akun yang login. Mitra tidak dapat melihat atau mengubah produk mitra lain.
- **Bukan Operator Kasir:** halaman POS kantin (`dashboard/kantin/index.php`) terbuka untuk Staf TU/Administrator serta pembeli Siswa/Orang Tua; role mitra tidak memiliki akses ke halaman POS. Mitra hanya melihat rekap penjualan dari transaksi yang memuat produknya.
- **Tidak Ada Akses Tata Kelola:** mitra tidak dapat menyetujui pengajuan, membuat akun, mengubah izin, atau membuka modul administrasi sekolah.
- **Akun Diterbitkan Sekolah:** persetujuan, penerbitan nomor izin, kode verifikasi, dan masa berlaku surat izin sepenuhnya dilakukan pihak sekolah.

---

## 2. Alur Kemitraan: Pengajuan → Verifikasi → Akun

```
Pemohon (publik, tanpa akun)
  └─ isi formulir di mitra_kantin.php
       └─ status: pending
            ├─ DITOLAK ──► boleh banding (maks. 3x)
            │                ├─ banding ditolak lagi … s.d. 3x
            │                └─ setelah 3x: exhausted (final, akun tidak dapat dibuat)
            └─ DISETUJUI
                 └─ sistem membuat akun mitra_kantin + kata sandi sementara
                    + nomor izin, kode verifikasi, tanggal terbit & masa berlaku
                      └─ mitra login → ganti kata sandi → kelola produk
```

Status pengajuan yang dikenal sistem: `pending`, `approved`, `rejected`, `appealing`, `exhausted`.

Formulir kualifikasi memuat: produk yang dijual, standar higiene & keamanan pangan, pengalaman usaha, jumlah tenaga kerja, rencana jam operasional, kisaran harga, serta pernyataan komitmen kesehatan dan regulasi.

Halaman publik:
- `mitra_kantin.php` — pengajuan, cek status (kode pengajuan + email), dan banding.
- `verify_mitra_kantin.php?code=...` — verifikasi keaslian surat izin mitra.

> Catatan: beberapa menu umum tetap tampil di sidebar karena navigasi dipakai bersama seluruh role. Fitur yang relevan dan menjadi tanggung jawab mitra adalah yang tercantum pada tabel di bagian 3.

---

## 3. Navigasi & Menu Mitra Kantin

| Kelompok Menu | Halaman / Fitur | File Eksekusi | Deskripsi Tugas |
| :--- | :--- | :--- | :--- |
| **Menu Utama** | Beranda Dasbor | `dashboard/index.php` | Ringkasan aktivitas sesuai peran, pengumuman, & notifikasi. |
| | Pasang Aplikasi (Hub) | `dashboard/apps_hub.php` | Panduan instalasi aplikasi PWA sekolah (CBT, Presensi, E-Perpus). |
| | Pengumuman Sekolah | `dashboard/informasi/announcements.php` | Pengumuman yang ditujukan untuk seluruh civitas atau peran mitra. |
| | Pesan & Konsultasi | `dashboard/pesan/messages.php` | Komunikasi privat dengan pihak sekolah. |
| **Kantin Mitra** | Dasbor Kemitraan | `dashboard/kantin/partner.php` | Surat izin, ringkasan usaha, katalog produk, & formulir produk baru. |
| | Surat Izin Kemitraan | `dashboard/kantin/permit_print.php` | Cetak surat izin resmi ber-nomor, kode verifikasi, & masa berlaku. |
| | Verifikasi Publik Izin | `verify_mitra_kantin.php` | Halaman publik untuk memeriksa keaslian izin berdasarkan kode. |
| | Pengajuan & Banding | `mitra_kantin.php` | Portal publik pengajuan, cek status, & banding (tanpa login). |
| **Akun Saya** | Profil Pengguna | `dashboard/profile.php` | Perbarui data diri, foto profil, dan kata sandi akun. |

---

## 4. Prosedur Operasional Mitra Kantin

### A. Login Pertama & Pengamanan Akun
1. Setelah pengajuan disetujui, mitra menerima email (bila gateway email aktif) atau kata sandi sementara dari sekolah, berisi alamat login dan kredensial awal.
2. Masuk melalui `auth/login.php`, lalu segera buka **Profil Pengguna** dan ganti kata sandi sementara.
3. Jangan membagikan kata sandi sementara kepada siapa pun; setiap akun terpisah per usaha.

### B. Menambah Produk Baru (`partner.php`)
1. Buka menu **Kantin Mitra** → panel **Tambah Produk Baru**.
2. Isi nama produk, kategori, SKU/barcode (opsional), harga jual, harga modal, stok awal, stok minimum, dan supplier (opsional).
3. Unggah foto produk (JPG/PNG/WebP, maksimal 2 MB). Foto disimpan aman di folder unggahan dan hanya path-nya yang masuk basis data.
4. Klik **Tambah Produk**. Produk langsung tampil di katalog kantin dengan `partner_id` milik mitra tersebut.
5. Stok awal otomatis tercatat sebagai pergerakan stok (`initial`).

### C. Mengubah & Menonaktifkan Produk
1. Pada kartu produk, buka **Edit / nonaktifkan**.
2. Ubah nama, kategori, SKU, harga jual/modal, stok, stok minimum, supplier, atau foto.
3. **Simpan.** Jika stok berubah, selisihnya dicatat sebagai `restock` (naik) atau `adjustment` (turun) di riwayat pergerakan stok.
4. **Nonaktifkan** menyembunyikan produk dari katalog tanpa menghapus riwayat transaksi. Produk nonaktif ditandai redup pada daftar.
5. SKU wajib unik antar produk; jika bentrok, sistem menolak dengan pesan "SKU/barcode sudah digunakan produk lain".

### D. Memantau Penjualan
Panel **Ringkasan** menampilkan:
- Jumlah produk aktif terhadap total produk.
- Total stok.
- Penjualan hari ini dan bulan ini (Rupiah).
- Jumlah transaksi bulan ini.

Angka penjualan dihitung dari item keranjang pada pesanan kantin berstatus `paid` yang memuat `partner_id` mitra. Transaksi di luar sistem POS kantin tidak termasuk.

### E. Surat Izin & Verifikasi
1. Pada panel **Surat Izin Kemitraan** terlihat nomor izin, tanggal terbit, masa berlaku, dan nama usaha.
2. Klik **Cetak Surat Izin** untuk mengunduh/mencetak dokumen resmi.
3. Klik **Halaman Verifikasi** untuk membuka `verify_mitra_kantin.php?code=...`; tautan ini dapat diberikan kepada pihak ketiga (misalnya orang tua atau instansi) untuk memastikan izin asli.

### F. Banding atas Penolakan (`mitra_kantin.php`)
1. Buka portal **Kemitraan Kantin** publik → **Cek Status** dengan kode pengajuan dan email yang didaftarkan.
2. Jika status `rejected` dan kuota banding tersedia, ajukan banding beserta alasannya.
3. Kuota banding maksimal **3 kali**. Setelah ketiganya ditolak, status menjadi `exhausted` yang bersifat final: akun mitra tidak dapat dibuat dan pengajuan baru dengan data yang sama tidak diterima.

---

## 5. Catatan Penting untuk Mitra

- **Stok adalah sumber kebenaran katalog:** perubahan stok manual langsung memengaruhi ketersediaan produk di layar kasir kantin.
- **Harga jual menentukan transaksi POS:** harga yang tersimpan di produk mitra dipakai saat penjualan, bukan harga di luar sistem.
- **Foto dan berkas** diverifikasi tipe MIME-nya oleh `config/upload_helper.php`; unggahan berbahaya ditolak.
- **Data usaha bersifat privat:** mitra hanya dapat membuka produk dan rekap miliknya sendiri.
- **Pengajuan ganda ditolak:** pengajuan baru dengan email yang sama tidak diterima sistem.

## 6. Rekomendasi Praktik Keamanan

- Ganti kata sandi sementara segera setelah login pertama.
- Logout setelah memakai perangkat bersama (warung/meja kasir).
- Jangan mengunggah foto berisi dokumen pribadi yang tidak diperlukan.
- Laporkan kepada sekolah jika surat izin hilang, masa berlaku habis, atau ada perubahan kepemilikan usaha.
- Gunakan tautan verifikasi resmi saat menyerahkan bukti izin kepada pihak luar.
