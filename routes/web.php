<?php

use App\Http\Controllers\AppLinksController;
use App\Http\Controllers\PwaManifestController;
use App\Http\Controllers\SiteLockController;
use App\Http\Controllers\Store\GoogleAuthController;
use App\Http\Controllers\Store\StorefrontController;
use App\Http\Controllers\StudioPreviewController;
use App\Http\Middleware\RecordVisit;
use App\Http\Middleware\SetStoreContext;
use Illuminate\Support\Facades\Route;

// Manifest PWA (D-144). Didaftarkan sebelum /admin/{any?} supaya tidak tertangkap SPA.
Route::get('/manifest.webmanifest', PwaManifestController::class)->defaults('app', 'store');
Route::get('/admin/manifest.webmanifest', PwaManifestController::class)->defaults('app', 'admin');
// Service worker Web Push admin (D-202): file statis dari resources/js, tanpa cache supaya pembaruan cepat terpasang.
// Bukan di public/admin/: folder itu akan membuat server web melayani /admin sebagai direktori.
// Tanpa ekstensi .js: blok nginx CloudPanel melayani *.js sebagai berkas statis (404) sebelum sampai ke Laravel.
Route::get('/admin/sw', fn () => response()->file(resource_path('js/admin-sw.js'), ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'no-cache']));

// Area admin: Vue 3 SPA dengan Blade sendiri (D-053). CSS Bootstrap template toko menimpa token design system.
// Pelanggan yang sudah masuk melihat 404 toko di sini (HideAdminFromCustomers), bukan kerangka admin.
Route::middleware('admin.area')->group(function () {
    Route::view('/login', 'admin');
    Route::view('/lupa-kata-sandi', 'admin');
    Route::view('/admin/{any?}', 'admin')->where('any', '.*');
});

// Password situs (D-162). Didaftarkan sebelum fallback toko.
Route::get('/akses', [SiteLockController::class, 'show']);
Route::post('/akses', [SiteLockController::class, 'unlock'])->middleware('throttle:site-lock');

// Link preview Studio Video (5 Des 2026): tanpa login, token rahasia 64 heksa di URL, berlaku 7 hari, bisa dicabut.
Route::prefix('lihat/{token}')->where(['token' => '[a-f0-9]{64}'])->middleware('throttle:studio-preview')->controller(StudioPreviewController::class)->group(function () {
    Route::get('/', 'show');
    Route::get('/video', 'video');
    Route::get('/komentar/{comment}/gambar', 'attachment')->whereUlid('comment');
    Route::post('/komentar', 'comment')->middleware('throttle:studio-preview-comment');
});

Route::get('/sitemap.xml', [StorefrontController::class, 'sitemap']);

// Tautan langsung aplikasi toko (D-224): Android App Links dan iOS Universal Links. Isinya dari config, bukan rahasia.
Route::get('/.well-known/assetlinks.json', [AppLinksController::class, 'android']);
Route::get('/.well-known/apple-app-site-association', [AppLinksController::class, 'apple']);

// Masuk pelanggan dengan Google. Hanya pengunjung yang belum masuk; dibatasi agar tidak dipakai membanjiri Google atau log.
Route::middleware(['store.account:guest', 'throttle:20,1'])->prefix('auth/google')->controller(GoogleAuthController::class)->group(function () {
    Route::get('/', 'redirect');
    Route::get('/callback', 'callback');
});

// Halaman toko: Blade + Alpine (D-053). RecordVisit: statistik pengunjung tanpa cookie (D-184).
Route::middleware([SetStoreContext::class, RecordVisit::class])->controller(StorefrontController::class)->group(function () {
    Route::get('/', 'home');
    Route::get('/tentang-kami', 'about');
    Route::get('/layanan', 'services');
    Route::get('/galeri', 'gallery');
    Route::get('/kontak', 'contact');
    Route::get('/produk', 'catalog');
    Route::get('/produk/{sku}', 'product');
    Route::get('/produk/{sku}/ulasan', 'productReviews');
    Route::get('/kategori/{slug}', 'category');
    Route::get('/voucher', 'vouchers');
    Route::get('/promo', 'promos');
    Route::get('/promo/{slug}', 'promo');
    Route::get('/keranjang', 'cart');
    Route::get('/checkout', 'checkout');
    Route::get('/pesanan/{ref}', 'order');
    // D-272: tautan di WhatsApp dan email, langsung ke status pesanan; tanda tangan diperiksa di controller.
    Route::get('/pesanan/{ref}/buka', 'openOrder')->whereUuid('ref')->name('order.open');
    // Retur/refund dan penilaian satu pesanan di halaman sendiri (D-252); akses sama dengan halaman pesanan.
    Route::get('/pesanan/{ref}/{section}', 'order')->whereIn('section', ['retur', 'penilaian']);
    Route::get('/cek-pesanan', 'lookup');
    // D-264: penilaian lewat tautan bertanda tangan (tanpa masuk); tanda tangan diperiksa di controller.
    Route::get('/nilai/{ref}', 'guestReview')->whereUuid('ref')->name('review.guest');
    Route::get('/ajukan-refund', 'refund');

    Route::middleware('store.account:guest')->group(function () {
        Route::get('/masuk', 'signIn');
        Route::get('/daftar', 'register');
        // Data verifikasi hanya ada di memori browser; membuka alamat ini langsung selalu kembali ke daftar.
        Route::redirect('/masuk/verifikasi', '/daftar');
    });

    Route::middleware('store.account:customer')->group(function () {
        Route::get('/akun', 'account');
        Route::get('/akun/pesanan', 'accountOrders');
        Route::get('/akun/alamat', 'accountAddresses');
        Route::get('/akun/voucher', 'accountVouchers');
        Route::get('/akun/penilaian', 'accountReviews');
    });

    Route::fallback('missing');
});
