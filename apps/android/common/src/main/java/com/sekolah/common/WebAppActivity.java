package com.sekolah.common;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.view.View;
import android.view.WindowInsets;
import android.view.WindowInsetsController;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.GeolocationPermissions;
import android.webkit.PermissionRequest;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

import java.net.URISyntaxException;
import java.util.Locale;

/**
 * Aktivitas WebView bersama untuk aplikasi CBT, Presensi, dan Perpustakaan.
 *
 * Semua konfigurasi (URL server, mode kiosk, kamera, GPS, dsb.) diambil dari
 * BuildConfig masing-masing aplikasi yang di-generate oleh Gradle dari
 * apps/android/app_config.json.
 */
public abstract class WebAppActivity extends Activity {

    private static final int REQUEST_CAMERA = 101;
    private static final int REQUEST_LOCATION = 102;
    private static final int REQUEST_FILE_CHOOSER = 201;

    private WebView webView;
    private String allowedHost;

    private ValueCallback<Uri[]> filePathCallback;
    private PermissionRequest pendingPermissionRequest;
    private GeolocationPermissions.Callback pendingGeoCallback;
    private String pendingGeoOrigin;
    private long backPressedTime = 0L;

    /** URL halaman utama aplikasi, misal http://server/manajemen-php/dashboard/presensi/attendance.php */
    protected abstract String appUrl();

    /** Aktifkan mode ujian: layar penuh, anti-screenshot, dan screen pinning. */
    protected abstract boolean kioskMode();

    protected abstract boolean fullscreen();

    protected abstract boolean keepScreenOn();

    /** Izinkan halaman memakai kamera (scan QR / barcode). */
    protected abstract boolean cameraEnabled();

    /** Izinkan halaman memakai GPS (geofencing presensi guru). */
    protected abstract boolean geolocationEnabled();

    /** Izinkan pemilihan berkas untuk upload (misal cover buku / e-book). */
    protected abstract boolean fileChooserEnabled();

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        allowedHost = Uri.parse(appUrl()).getHost();

        if (fullscreen() || kioskMode()) {
            getWindow().setFlags(WindowManager.LayoutParams.FLAG_FULLSCREEN,
                    WindowManager.LayoutParams.FLAG_FULLSCREEN);
        }
        if (keepScreenOn() || kioskMode()) {
            getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        }
        if (kioskMode()) {
            // FLAG_SECURE mencegah screenshot dan rekaman layar selama ujian.
            getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        }

        webView = new WebView(this);
        setContentView(webView);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setMediaPlaybackRequiresUserGesture(false);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(false);

        CookieManager.getInstance().setAcceptCookie(true);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return handleUri(request.getUrl());
            }

            @SuppressWarnings("deprecation")
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, String url) {
                return handleUri(Uri.parse(url));
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame() && error.getErrorCode() != ERROR_UNKNOWN) {
                    showOfflinePage();
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(PermissionRequest request) {
                handleWebPermissionRequest(request);
            }

            @Override
            public void onGeolocationPermissionsShowPrompt(String origin,
                                                           GeolocationPermissions.Callback callback) {
                handleGeolocationPrompt(origin, callback);
            }

            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback,
                                            WebChromeClient.FileChooserParams params) {
                if (!fileChooserEnabled()) {
                    return false;
                }
                return openFileChooser(callback, params);
            }
        });

        webView.setDownloadListener(this::handleDownload);
        webView.loadUrl(appUrl());

        if (cameraEnabled() && !hasPermission(Manifest.permission.CAMERA)) {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, REQUEST_CAMERA);
        }

        if (kioskMode() || fullscreen()) {
            hideSystemUI();
        }
        if (kioskMode()) {
            try {
                startLockTask();
            } catch (RuntimeException ignored) {
                // Perangkat tidak mendukung screen pinning; mode layar penuh tetap aktif.
            }
        }
    }

    // ---------------------------------------------------------------------
    // Navigasi & tautan
    // ---------------------------------------------------------------------

    private boolean handleUri(Uri uri) {
        if (uri == null) {
            return true;
        }
        String scheme = uri.getScheme();
        if (scheme == null) {
            return true;
        }

        if ("http".equalsIgnoreCase(scheme) || "https".equalsIgnoreCase(scheme)) {
            if (isAllowedHost(uri.getHost()) || isAuthHost(uri.getHost())) {
                return false; // biarkan dimuat di WebView
            }
            if (kioskMode()) {
                Toast.makeText(this, R.string.webapp_external_blocked, Toast.LENGTH_SHORT).show();
                return true;
            }
            return openExternally(uri);
        }

        // Skema internal WebView, jangan diarahkan ke aplikasi lain.
        if ("about".equalsIgnoreCase(scheme) || "data".equalsIgnoreCase(scheme)
                || "blob".equalsIgnoreCase(scheme) || "javascript".equalsIgnoreCase(scheme)) {
            return false;
        }

        if (kioskMode()) {
            Toast.makeText(this, R.string.webapp_external_blocked, Toast.LENGTH_SHORT).show();
            return true;
        }
        return openExternally(uri);
    }

    private boolean openExternally(Uri uri) {
        try {
            Intent intent;
            if ("intent".equalsIgnoreCase(uri.getScheme())) {
                intent = Intent.parseUri(uri.toString(), Intent.URI_INTENT_SCHEME);
            } else {
                intent = new Intent(Intent.ACTION_VIEW, uri);
            }
            startActivity(intent);
        } catch (ActivityNotFoundException | SecurityException | URISyntaxException e) {
            Toast.makeText(this, R.string.webapp_no_app_handler, Toast.LENGTH_SHORT).show();
        }
        return true;
    }

    private boolean isAllowedHost(String host) {
        return host != null && allowedHost != null && allowedHost.equalsIgnoreCase(host);
    }

    /**
     * Host login pihak ketiga (Google/Microsoft/Apple) yang boleh dimuat
     * di dalam WebView agar alur OAuth dapat kembali ke aplikasi.
     */
    private static boolean isAuthHost(String host) {
        if (host == null) {
            return false;
        }
        String h = host.toLowerCase(Locale.ROOT);
        return h.matches("accounts\\.google\\.[a-z]{2,3}(\\.[a-z]{2})?")
                || h.equals("accounts.youtube.com")
                || h.equals("login.microsoftonline.com")
                || h.equals("login.microsoft.com")
                || h.equals("login.live.com")
                || h.equals("appleid.apple.com")
                || h.equals("idmsa.apple.com");
    }

    // ---------------------------------------------------------------------
    // Izin kamera & GPS untuk konten WebView
    // ---------------------------------------------------------------------

    private void handleWebPermissionRequest(PermissionRequest request) {
        Uri origin = request.getOrigin();
        if (!cameraEnabled() || origin == null || !isAllowedHost(origin.getHost())) {
            request.deny();
            return;
        }
        if (hasPermission(Manifest.permission.CAMERA)) {
            request.grant(request.getResources());
            return;
        }
        pendingPermissionRequest = request;
        requestPermissions(new String[]{Manifest.permission.CAMERA}, REQUEST_CAMERA);
    }

    private void handleGeolocationPrompt(String origin, GeolocationPermissions.Callback callback) {
        Uri originUri = Uri.parse(origin);
        if (!geolocationEnabled() || !isAllowedHost(originUri.getHost())) {
            callback.invoke(origin, false, false);
            return;
        }
        if (hasPermission(Manifest.permission.ACCESS_FINE_LOCATION)) {
            callback.invoke(origin, true, false);
            return;
        }
        pendingGeoCallback = callback;
        pendingGeoOrigin = origin;
        requestPermissions(
                new String[]{Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION},
                REQUEST_LOCATION);
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        boolean granted = grantResults.length > 0
                && grantResults[0] == PackageManager.PERMISSION_GRANTED;

        if (requestCode == REQUEST_CAMERA) {
            if (pendingPermissionRequest != null) {
                if (granted) {
                    pendingPermissionRequest.grant(pendingPermissionRequest.getResources());
                } else {
                    pendingPermissionRequest.deny();
                }
                pendingPermissionRequest = null;
            }
            if (!granted) {
                Toast.makeText(this, R.string.webapp_camera_denied, Toast.LENGTH_LONG).show();
            }
        } else if (requestCode == REQUEST_LOCATION) {
            if (pendingGeoCallback != null) {
                pendingGeoCallback.invoke(pendingGeoOrigin, granted, false);
                pendingGeoCallback = null;
                pendingGeoOrigin = null;
            }
            if (!granted) {
                Toast.makeText(this, R.string.webapp_location_denied, Toast.LENGTH_LONG).show();
            }
        }
    }

    private boolean hasPermission(String permission) {
        return checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED;
    }

    // ---------------------------------------------------------------------
    // Upload berkas
    // ---------------------------------------------------------------------

    private boolean openFileChooser(ValueCallback<Uri[]> callback,
                                    WebChromeClient.FileChooserParams params) {
        if (filePathCallback != null) {
            filePathCallback.onReceiveValue(null);
        }
        filePathCallback = callback;
        Intent intent = params.createIntent();
        try {
            startActivityForResult(intent, REQUEST_FILE_CHOOSER);
            return true;
        } catch (ActivityNotFoundException e) {
            filePathCallback = null;
            Toast.makeText(this, R.string.webapp_no_app_handler, Toast.LENGTH_SHORT).show();
            return false;
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode != REQUEST_FILE_CHOOSER || filePathCallback == null) {
            return;
        }

        Uri[] results = null;
        if (resultCode == Activity.RESULT_OK && data != null) {
            if (data.getClipData() != null) {
                int count = data.getClipData().getItemCount();
                results = new Uri[count];
                for (int i = 0; i < count; i++) {
                    results[i] = data.getClipData().getItemAt(i).getUri();
                }
            } else if (data.getDataString() != null) {
                results = new Uri[]{Uri.parse(data.getDataString())};
            }
        }
        filePathCallback.onReceiveValue(results);
        filePathCallback = null;
    }

    // ---------------------------------------------------------------------
    // Unduhan berkas (e-book, CSV, bukti pembayaran, dsb.)
    // ---------------------------------------------------------------------

    private void handleDownload(String url, String userAgent, String contentDisposition,
                                String mimeType, long contentLength) {
        Uri uri = Uri.parse(url);
        if (!isAllowedHost(uri.getHost())) {
            openExternally(uri);
            return;
        }
        try {
            String fileName = URLUtil.guessFileName(url, contentDisposition, mimeType);
            DownloadManager.Request request = new DownloadManager.Request(uri);
            request.setTitle(fileName);
            if (mimeType != null) {
                request.setMimeType(mimeType);
            }
            String cookies = CookieManager.getInstance().getCookie(url);
            if (cookies != null) {
                request.addRequestHeader("Cookie", cookies);
            }
            if (userAgent != null) {
                request.addRequestHeader("User-Agent", userAgent);
            }
            request.setNotificationVisibility(
                    DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);

            DownloadManager manager = (DownloadManager) getSystemService(DOWNLOAD_SERVICE);
            if (manager == null) {
                throw new IllegalStateException("DownloadManager tidak tersedia");
            }
            manager.enqueue(request);
        } catch (RuntimeException e) {
            Toast.makeText(this, R.string.webapp_download_failed, Toast.LENGTH_SHORT).show();
        }
    }

    // ---------------------------------------------------------------------
    // Halaman offline, tampilan layar penuh, dan tombol kembali
    // ---------------------------------------------------------------------

    private void showOfflinePage() {
        String retryUrl = appUrl().replace("\\", "\\\\").replace("'", "\\'");
        String html = "<!DOCTYPE html><html lang=\"id\"><head><meta charset=\"utf-8\">"
                + "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
                + "<style>"
                + "body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;"
                + "background:#0f172a;color:#e2e8f0;font-family:system-ui,sans-serif;padding:24px;"
                + "box-sizing:border-box;text-align:center}"
                + ".card{max-width:420px;background:#1e293b;border:1px solid rgba(255,255,255,.1);"
                + "border-radius:20px;padding:28px}"
                + "h2{margin:0 0 8px}p{color:#94a3b8;font-size:14px;line-height:1.6}"
                + "button{margin-top:16px;background:#2563eb;color:#fff;border:0;border-radius:10px;"
                + "padding:10px 20px;font-weight:600}"
                + "</style></head><body><div class=\"card\"><h2>Koneksi terputus</h2>"
                + "<p>Halaman tidak dapat dimuat. Periksa koneksi internet atau Wi-Fi sekolah, lalu coba lagi.</p>"
                + "<button onclick=\"location.href='" + retryUrl + "'\">Coba lagi</button>"
                + "</div></body></html>";
        webView.loadDataWithBaseURL(appUrl(), html, "text/html", "UTF-8", null);
    }

    @SuppressWarnings("deprecation")
    private void hideSystemUI() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            getWindow().setDecorFitsSystemWindows(false);
            WindowInsetsController controller = getWindow().getInsetsController();
            if (controller != null) {
                controller.hide(WindowInsets.Type.systemBars());
                controller.setSystemBarsBehavior(
                        WindowInsetsController.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE);
            }
            return;
        }
        getWindow().getDecorView().setSystemUiVisibility(
                View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
                        | View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                        | View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                        | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_FULLSCREEN);
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus && (fullscreen() || kioskMode())) {
            hideSystemUI();
        }
    }

    @SuppressWarnings("deprecation")
    @Override
    public void onBackPressed() {
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
            return;
        }
        if (kioskMode()) {
            if (backPressedTime + 2000 > System.currentTimeMillis()) {
                super.onBackPressed();
            } else {
                Toast.makeText(this, R.string.webapp_press_back_again, Toast.LENGTH_SHORT).show();
            }
            backPressedTime = System.currentTimeMillis();
            return;
        }
        super.onBackPressed();
    }

    @Override
    protected void onPause() {
        CookieManager.getInstance().flush();
        super.onPause();
    }
}
