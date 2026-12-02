package com.sekolah.presensi;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.webkit.PermissionRequest;
import android.webkit.WebChromeClient;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

public class MainActivity extends Activity {

    // Ganti URL ini sesuai alamat server / domain sekolah Anda
    private static final String APP_URL = "http://10.0.2.2/manajemen-php/dashboard/presensi/attendance.php";
    private static final int CAMERA_PERMISSION_CODE = 101;
    private WebView webView;
    private PermissionRequest pendingPermissionRequest;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        webView = new WebView(this);
        setContentView(webView);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setMediaPlaybackRequiresUserGesture(false);

        // Minta izin kamera Android runtime jika belum diberikan
        checkCameraPermission();

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, String url) {
                if (url == null) return true;
                Uri target = Uri.parse(url);
                Uri allowed = Uri.parse(APP_URL);
                String scheme = target.getScheme();
                if (("http".equalsIgnoreCase(scheme) || "https".equalsIgnoreCase(scheme))
                        && allowed.getHost() != null
                        && allowed.getHost().equalsIgnoreCase(target.getHost())) {
                    return false;
                }
                Toast.makeText(MainActivity.this, "Navigasi ke domain eksternal tidak diizinkan.", Toast.LENGTH_SHORT).show();
                return true;
            }
        });

        // Grant izin kamera ke HTML5 QR Scanner hanya untuk origin resmi aplikasi
        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
                    Uri origin = request.getOrigin();
                    Uri allowed = Uri.parse(APP_URL);
                    boolean isTrustedOrigin = origin != null
                            && allowed.getHost() != null
                            && allowed.getHost().equalsIgnoreCase(origin.getHost())
                            && allowed.getScheme() != null
                            && allowed.getScheme().equalsIgnoreCase(origin.getScheme());
                    runOnUiThread(() -> {
                        if (isTrustedOrigin) {
                            request.grant(request.getResources());
                        } else {
                            request.deny();
                        }
                    });
                }
            }
        });

        webView.loadUrl(APP_URL);
    }

    private void checkCameraPermission() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            if (checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                requestPermissions(new String[]{Manifest.permission.CAMERA}, CAMERA_PERMISSION_CODE);
            }
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == CAMERA_PERMISSION_CODE) {
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                Toast.makeText(this, "Izin kamera pemindai QR aktif", Toast.LENGTH_SHORT).show();
                webView.reload();
            } else {
                Toast.makeText(this, "Izin kamera dibutuhkan untuk scan QR kartu absensi", Toast.LENGTH_LONG).show();
            }
        }
    }

    @Override
    public void onBackPressed() {
        if (webView.canGoBack()) {
            webView.goBack();
        } else {
            super.onBackPressed();
        }
    }
}
