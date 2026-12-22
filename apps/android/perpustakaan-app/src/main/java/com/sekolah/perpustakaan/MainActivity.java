package com.sekolah.perpustakaan;

import com.sekolah.common.WebAppActivity;

/**
 * Aplikasi E-Perpustakaan Digital (kamera barcode + upload berkas).
 * Konfigurasi diambil dari apps/android/app_config.json melalui BuildConfig.
 */
public class MainActivity extends WebAppActivity {

    @Override
    protected String appUrl() {
        return BuildConfig.APP_URL;
    }

    @Override
    protected boolean kioskMode() {
        return BuildConfig.KIOSK_MODE;
    }

    @Override
    protected boolean fullscreen() {
        return BuildConfig.FULLSCREEN;
    }

    @Override
    protected boolean keepScreenOn() {
        return BuildConfig.KEEP_SCREEN_ON;
    }

    @Override
    protected boolean cameraEnabled() {
        return BuildConfig.CAMERA_PERMISSION;
    }

    @Override
    protected boolean geolocationEnabled() {
        return BuildConfig.GEOLOCATION;
    }

    @Override
    protected boolean fileChooserEnabled() {
        return BuildConfig.FILE_CHOOSER;
    }
}
