package com.tuffero.app;

import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.net.Uri;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebView;
import com.getcapacitor.Bridge;
import com.getcapacitor.BridgeWebViewClient;
import java.net.URISyntaxException;
import java.util.Locale;

/**
 * Tautan pembayaran di dalam aplikasi toko (D-224).
 * - Halaman di dalam iframe (Midtrans Snap, DOKU, 3DS bank) tetap di iframe. Bawaan Capacitor melempar navigasi iframe ke host
 *   di luar allowNavigation ke browser, sehingga verifikasi 3DS bisa putus. iOS sudah berperilaku seperti ini.
 * - Tautan intent:// (beberapa e-wallet) dibuka sebagai aplikasi; bila aplikasinya tidak ada, ke browser_fallback_url (https saja)
 *   atau Play Store. Komponen dan selector dikosongkan supaya halaman web tidak bisa membuka activity internal mana pun.
 */
public class TufferoWebViewClient extends BridgeWebViewClient {

    private final Bridge bridge;

    public TufferoWebViewClient(Bridge bridge) {
        super(bridge);
        this.bridge = bridge;
    }

    @Override
    public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
        Uri url = request.getUrl();
        String scheme = url.getScheme() == null ? "" : url.getScheme().toLowerCase(Locale.ROOT);

        if ("intent".equals(scheme)) {
            openIntentUri(url.toString());
            return true;
        }

        if (!request.isForMainFrame() && "https".equals(scheme)) {
            return false;
        }

        return super.shouldOverrideUrlLoading(view, request);
    }

    /**
     * Bawaan Capacitor membuka halaman tanpa koneksi untuk setiap jawaban HTTP >= 400 di frame utama, termasuk formulir /akses
     * (401) dan halaman galat toko (404, 419, 500). Halaman galat itu sudah dibuat server, jadi biarkan tampil. Halaman tanpa
     * koneksi tetap muncul lewat onReceivedError saat jaringan benar-benar gagal.
     */
    @Override
    public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse errorResponse) {
        // Sengaja tidak memanggil super: tidak ada plugin terpasang yang memakai WebViewListener.onReceivedHttpError.
    }

    private void openIntentUri(String uri) {
        Intent intent;
        try {
            intent = Intent.parseUri(uri, Intent.URI_INTENT_SCHEME);
        } catch (URISyntaxException e) {
            return;
        }

        intent.addCategory(Intent.CATEGORY_BROWSABLE);
        intent.setComponent(null);
        intent.setSelector(null);

        try {
            bridge.getContext().startActivity(intent);
            return;
        } catch (ActivityNotFoundException ignored) {
            // Aplikasi e-wallet belum terpasang: lanjut ke cadangan di bawah.
        }

        String fallback = intent.getStringExtra("browser_fallback_url");
        Uri target = null;
        if (fallback != null && fallback.toLowerCase(Locale.ROOT).startsWith("https://")) {
            target = Uri.parse(fallback);
        } else if (intent.getPackage() != null && intent.getPackage().matches("[A-Za-z0-9_.]+")) {
            target = Uri.parse("https://play.google.com/store/apps/details?id=" + intent.getPackage());
        }

        if (target != null) {
            try {
                bridge.getContext().startActivity(new Intent(Intent.ACTION_VIEW, target));
            } catch (ActivityNotFoundException ignored) {
                // Tidak ada browser sama sekali; tidak ada yang bisa dilakukan.
            }
        }
    }
}
