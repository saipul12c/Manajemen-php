# Aplikasi Android Sekolah (CBT, Presensi, Perpustakaan)

Proyek Gradle untuk menghasilkan tiga installer Android (`.apk`) dari satu basis kode
WebView yang sama. Semua aplikasi memakai backend dan database Manajemen-PHP yang sama.

| Modul              | Paket                    | Fungsi                                                            |
| ------------------ | ------------------------ | ----------------------------------------------------------------- |
| `cbt-app/`         | `com.sekolah.cbt`        | Ujian CBT: layar penuh, kiosk/screen pinning, anti-screenshot     |
| `presensi-app/`    | `com.sekolah.presensi`   | Presensi QR/barcode (kamera) + GPS geofencing presensi guru      |
| `perpustakaan-app/`| `com.sekolah.perpustakaan`| Katalog & e-book, scan barcode, upload berkas                     |
| `common/`          | `com.sekolah.common`     | Library bersama: WebView, izin kamera/GPS, unduhan, file chooser  |

## 1. Konfigurasi (satu tempat)

Semua pengaturan ada di [`app_config.json`](app_config.json) dan dibaca otomatis oleh
Gradle saat build (menjadi `BuildConfig`), jadi tidak ada URL yang perlu diedit manual
di file Java.

```json
{
  "server_base_url": "https://sekolah.sch.id",
  "allow_cleartext": true,
  "apps": {
    "cbt": {
      "target_url": "/dashboard/Modul-ujian/exams.php",
      "features": { "kiosk_mode": true, "fullscreen": true }
    }
  }
}
```

- **`server_base_url`**: alamat server sekolah. `http://10.0.2.2/manajemen-php` hanya
  berfungsi di emulator Android. Untuk HP/tablet nyata gunakan domain sekolah
  (`https://sekolah.sch.id`) atau IP LAN (`http://192.168.1.10/manajemen-php`).
- **`allow_cleartext`**: `true` hanya bila server masih memakai HTTP (Wi-Fi lokal).
  Set `false` bila server sudah HTTPS.
- **`features`** per aplikasi:
  - `kiosk_mode` – layar penuh, `FLAG_SECURE` (anti-screenshot/rekaman), dan screen pinning.
  - `fullscreen` – sembunyikan status bar & navigation bar.
  - `keep_screen_on` – layar tidak mati saat ujian.
  - `camera_permission` – izinkan kamera untuk scan QR/barcode.
  - `geolocation` – izinkan GPS untuk geofencing presensi guru.
  - `file_chooser` – izinkan upload berkas (cover buku/e-book).

## 2. Build

Kebutuhan: **JDK 17** dan **Android SDK Platform 35** (Android Studio terbaru sudah menyediakan keduanya).

### Android Studio

1. Buka folder **`apps/android`** (bukan folder per aplikasi) sebagai project.
2. Tunggu Gradle sync selesai.
3. Pilih modul `cbt-app`, `presensi-app`, atau `perpustakaan-app` pada dropdown run configuration.
4. Menu **Build > Build Bundle(s) / APK(s) > Build APK(s)**.

### Command line

```bash
cd apps/android

# Windows
gradlew.bat assembleDebug

# Linux / macOS (sekali saja: git update-index --chmod=+x gradlew)
./gradlew assembleDebug
```

Hasil build:

```
apps/android/cbt-app/build/outputs/apk/debug/cbt-app-debug.apk
apps/android/presensi-app/build/outputs/apk/debug/presensi-app-debug.apk
apps/android/perpustakaan-app/build/outputs/apk/debug/perpustakaan-app-debug.apk
```

APK debug ditandatangani dengan debug key sehingga bisa langsung dipasang (aktifkan
"Install unknown apps"). Untuk distribusi resmi, buat signing config release sendiri.

## 3. Menjadikan APK dapat diunduh dari website

Salin hasil build ke `uploads/apps/` dengan nama persis berikut:

```
uploads/apps/cbt-app.apk
uploads/apps/presensi-app.apk
uploads/apps/perpustakaan-app.apk
```

Tombol unduh di `apps.php` dan `dashboard/apps_hub.php` akan aktif otomatis.

## 4. Catatan keamanan & perilaku

- **Kiosk penuh** membutuhkan perangkat yang di-provision sebagai *device owner*
  (`adb shell dpm set-device-owner ...`). Tanpa itu, Android menampilkan dialog
  konfirmasi screen pinning yang bisa ditolak pengguna.
- `FLAG_SECURE` mencegah screenshot dan rekaman layar saat `kiosk_mode` aktif.
- Izin kamera dan lokasi diminta saat runtime, hanya untuk origin server yang
  dikonfigurasi. Halaman lain dibuka di browser (kecuali mode kiosk).
- Login Google/Microsoft boleh berjalan di dalam WebView agar sesi OAuth kembali ke aplikasi.
- Unduhan berkas dari server diteruskan ke DownloadManager (dengan cookie sesi),
  sehingga ekspor CSV/PDF/e-book tetap bekerja.
- Ikon launcher dihasilkan dari ikon PWA masing-masing modul di
  `dashboard/<modul>/icons/`.
