import type { CapacitorConfig } from '@capacitor/cli';

// Aplikasi toko Tuffero tahap A (D-224): WebView yang memuat toko production. appId TIDAK BOLEH diubah setelah rilis
// pertama; tahap B (native) memakai ID yang sama supaya terpasang sebagai update.
// Uji ke server lain: TUFFERO_URL=https://dev.example.com npx cap sync (jangan dipakai untuk build rilis).
const url = process.env.TUFFERO_URL || 'https://tuffero.com';

const config: CapacitorConfig = {
  appId: 'com.tuffero.app',
  appName: 'Tuffero',
  webDir: 'www',
  // Dibaca server (App\Support\InApp) hanya untuk tampilan: menyembunyikan kartu pasang PWA dan memakai login native.
  appendUserAgent: 'TufferoApp/1.0.0',
  backgroundColor: '#F6F0E5',
  server: {
    url,
    cleartext: false,
    // Halaman lokal saat toko tidak bisa dimuat (tanpa koneksi).
    errorPath: 'offline.html',
    // Halaman pembayaran yang bisa membuka seluruh layar tetap di dalam aplikasi lalu kembali ke toko.
    // Alamat lain (WhatsApp, peta, tautan luar) dibuka di browser HP.
    allowNavigation: ['app.midtrans.com', 'app.sandbox.midtrans.com', '*.doku.com'],
  },
  android: {
    allowMixedContent: false,
  },
  ios: {
    contentInset: 'never',
    limitsNavigationsToAppBoundDomains: false,
  },
  plugins: {
    SocialLogin: {
      providers: { google: true, apple: true, facebook: false, twitter: false },
      logLevel: 1,
    },
    FirebaseMessaging: {
      presentationOptions: ['badge', 'sound', 'alert'],
    },
  },
};

export default config;
