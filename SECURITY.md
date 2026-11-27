# Kebijakan Keamanan (Security Policy)

Keamanan sistem **Manajemen-PHP** adalah prioritas utama kami. Dokumen ini menjelaskan versi yang didukung serta prosedur pelaporan kerentanan keamanan secara bertanggung jawab (*responsible disclosure*).

## Versi yang Didukung

Pembaruan keamanan hanya diberikan untuk versi rilis terbaru berikut:

| Versi   | Didukung           |
| ------- | ------------------ |
| 1.3.x   | :white_check_mark: |
| < 1.3.0 | :x:                |

## Melaporkan Kerentanan

**Mohon untuk TIDAK membuat GitHub Issue publik** untuk melaporkan kerentanan keamanan agar tidak membahayakan pengguna lain sebelum perbaikan tersedia.

Jika Anda menemukan celah keamanan (seperti SQL Injection, XSS, CSRF bypass, RCE, kebocoran data sensitif, atau celah autentikasi/otorisasi), silakan laporkan melalui salah satu saluran berikut:

1. **GitHub Security Advisories (Direkomendasikan)**:
   Laporkan secara privat melalui menu **Security → Advisories → Report a vulnerability** di repositori:
   `https://github.com/saipul12c/Manajemen-php/security/advisories/new`
2. **Email Langsung**:
   Kirim detail temuan ke **uju355@gmail.com** dengan subjek `[SECURITY] Manajemen-PHP - <Ringkasan Singkat>`.

### Informasi yang Perlu Disertakan

Agar tim pengelola dapat memverifikasi dan menangani laporan dengan cepat, mohon sertakan informasi berikut:

- **Jenis kerentanan** (misalnya: SQLi, XSS, IDOR, Path Traversal, Broken Access Control).
- **Lokasi kode / endpoint** yang terdampak (nama file, parameter, atau URL).
- **Langkah-langkah reproduksi** (*step-by-step*) atau *Proof of Concept* (PoC) yang jelas.
- **Dampak potensial** dari kerentanan tersebut.
- **Lingkungan pengujian** (versi Manajemen-PHP, versi PHP, versi MySQL, dan web server).

## Alur Penanganan Laporan

1. **Konfirmasi Penerimaan**: Kami akan mengonfirmasi penerimaan laporan Anda maksimal dalam **2 × 24 jam**.
2. **Investigasi & Validasi**: Pengelola akan mereproduksi dan menilai tingkat keparahan kerentanan.
3. **Perbaikan**: Kami akan menyiapkan *patch* keamanan serta menguji dampaknya terhadap modul terkait.
4. **Rilis & Publikasi**: Setelah *patch* dirilis pada versi terbaru, informasi perbaikan akan dicantumkan di catatan rilis (dengan kredit kepada pelapor jika diinginkan).

## Praktik Keamanan Deployment

Untuk penggunaan di lingkungan produksi, pastikan hal-hal berikut diterapkan:

- Simpan kredensial sensitif hanya di file `.env` dan pastikan file `.env` tidak dapat diakses publik serta tidak di-commit ke repositori.
- Gunakan **HTTPS** agar flag cookie sesi `Secure`, `HttpOnly`, dan `SameSite=Lax` bekerja optimal.
- Pastikan aturan `.htaccess` di root dan `uploads/.htaccess` aktif (eksekusi skrip PHP di folder `uploads/` harus tetap nonaktif).
- Segera ubah seluruh kata sandi/kredensial demo bawaan sebelum sistem digunakan secara resmi.
