# Folder Paket APK Android

Letakkan hasil build APK Android di folder ini dengan nama file berikut:

| Nama file                | Aplikasi                  |
| ------------------------ | ------------------------- |
| `cbt-app.apk`            | CBT Ujian Sekolah        |
| `presensi-app.apk`       | Presensi Siswa & Guru    |
| `perpustakaan-app.apk`   | E-Perpustakaan Digital   |

Tombol unduh di `apps.php` dan `dashboard/apps_hub.php` aktif otomatis
begitu file-file tersebut tersedia.

## Cara build APK

Lihat panduan lengkap di `apps/android/README.md`. Singkatnya:

```bash
cd apps/android
./gradlew assembleDebug        # Linux/macOS
gradlew.bat assembleDebug      # Windows
```

File APK dihasilkan di `apps/android/<nama-app>/build/outputs/apk/debug/`.
Salin hasilnya ke folder ini dengan nama sesuai tabel di atas.

Catatan: isi `uploads/.htaccess` sudah mengizinkan file `.apk` disajikan
dengan MIME `application/vnd.android.package-archive` dan header
`Content-Disposition: attachment`.
