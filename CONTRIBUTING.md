# Panduan Kontribusi

Terima kasih atas ketertarikan Anda untuk berkontribusi pada **Manajemen-PHP**! Setiap kontribusi — baik berupa laporan bug, usulan fitur, perbaikan dokumentasi, maupun *Pull Request* — sangat kami hargai.

Dengan berkontribusi pada proyek ini, Anda setuju untuk mematuhi [Kode Etik (Code of Conduct)](CODE_OF_CONDUCT.md) kami.

---

## Cara Berkontribusi

### 1. Melaporkan Bug
- Periksa terlebih dahulu daftar [Issues](https://github.com/saipul12c/Manajemen-php/issues) untuk memastikan bug belum pernah dilaporkan.
- Gunakan template **Laporan Bug** saat membuat issue baru dan sertakan langkah reproduksi serta detail lingkungan (versi PHP, MySQL, dan browser/server).
- Untuk celah keamanan, **jangan** buka issue publik — ikuti prosedur di [SECURITY.md](SECURITY.md).

### 2. Mengusulkan Fitur Baru
- Gunakan template **Permintaan Fitur** untuk menjelaskan masalah yang ingin diselesaikan, solusi yang diusulkan, serta modul/role yang terdampak.

### 3. Mengirim Pull Request (PR)

1. **Fork** repositori ini ke akun GitHub Anda.
2. **Clone** hasil fork ke komputer lokal:
   ```bash
   git clone https://github.com/<username-anda>/Manajemen-php.git
   cd Manajemen-php
   ```
3. **Tambahkan remote upstream** agar mudah sinkronisasi:
   ```bash
   git remote add upstream https://github.com/saipul12c/Manajemen-php.git
   ```
4. **Buat branch baru** dari `main` dengan nama yang deskriptif:
   ```bash
   git checkout -b feat/nama-fitur
   # atau: fix/nama-perbaikan, docs/nama-dokumentasi
   ```
5. **Siapkan lingkungan lokal**:
   - Pastikan **PHP 8.0+**, **MySQL 8.0+**, dan Apache (XAMPP/Laragon) sudah berjalan.
   - Konfigurasikan file `.env` sesuai kredensial database lokal Anda.
   - Buka aplikasi di browser — mekanisme *auto-migration* akan membuat tabel dan data awal secara otomatis.
6. **Lakukan perubahan dan uji secara menyeluruh** pada seluruh role yang terkait (Administrator, Staf, Guru, Orang Tua, Siswa).
7. **Commit perubahan** menggunakan format *Conventional Commits*:
   ```bash
   git commit -m "feat: tambah fitur rekap presensi bulanan"
   ```
8. **Push ke branch** di fork Anda dan **buat Pull Request** ke branch `main`:
   ```bash
   git push origin feat/nama-fitur
   ```

---

## Konvensi Pesan Commit

Gunakan prefiks berikut agar riwayat perubahan tetap rapi:

| Prefiks     | Kegunaan                                             |
| ----------- | ---------------------------------------------------- |
| `feat:`     | Penambahan fitur baru                                |
| `fix:`      | Perbaikan bug                                        |
| `docs:`     | Perubahan dokumentasi                                |
| `style:`    | Perubahan tampilan/CSS/formatting tanpa ubah logika  |
| `refactor:` | Refaktor kode tanpa mengubah perilaku/fitur          |
| `perf:`     | Peningkatan performa                                 |
| `test:`     | Penambahan atau perbaikan pengujian                  |
| `chore:`    | Perubahan konfigurasi, tooling, atau pemeliharaan    |

---

## Standar Kode & Keamanan

Karena proyek ini dibangun dengan **PHP 8.0+ Native**, mohon perhatikan standar berikut sebelum mengajukan Pull Request:

- **Database**: Wajib menggunakan **PDO Prepared Statements** (`prepare` & `execute`) — dilarang menggabungkan input pengguna langsung ke dalam query SQL.
- **Proteksi XSS**: Selalu escape output HTML yang berasal dari input pengguna atau database menggunakan `htmlspecialchars($val, ENT_QUOTES, 'UTF-8')`.
- **Proteksi CSRF**: Pastikan setiap form atau aksi pengubah data memvalidasi token CSRF sesuai mekanisme di `config/database.php`.
- **Unggahan Berkas**: Gunakan helper terpusat `handleSecureUpload()` di `config/upload_helper.php` untuk setiap fitur upload file baru.
- **Kontrol Akses (RBAC)**: Pastikan setiap halaman di `dashboard/` dan endpoint di `api/` memeriksa sesi login serta hak akses role yang sesuai.
- **Kerahasiaan**: Jangan pernah menyertakan file `.env`, kredensial API, atau data sensitif produksi dalam commit.
