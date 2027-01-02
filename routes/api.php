<?php

use App\Http\Controllers\Api\V1\AccountAddressController;
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AccountPhoneController;
use App\Http\Controllers\Api\V1\AccountPrivacyController;
use App\Http\Controllers\Api\V1\AccountReviewController;
use App\Http\Controllers\Api\V1\AccountVoucherController;
use App\Http\Controllers\Api\V1\Admin\AkcController;
use App\Http\Controllers\Api\V1\Admin\AkcMetricController;
use App\Http\Controllers\Api\V1\Admin\ApprovalController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\CampaignController;
use App\Http\Controllers\Api\V1\Admin\CancellationController;
use App\Http\Controllers\Api\V1\Admin\CaptionGeneratorController;
use App\Http\Controllers\Api\V1\Admin\CategoryController;
use App\Http\Controllers\Api\V1\Admin\ChatFaqController;
use App\Http\Controllers\Api\V1\Admin\CommentController;
use App\Http\Controllers\Api\V1\Admin\ComplaintController;
use App\Http\Controllers\Api\V1\Admin\CustomerBlockController;
use App\Http\Controllers\Api\V1\Admin\CustomerController;
use App\Http\Controllers\Api\V1\Admin\CustomerEmailController;
use App\Http\Controllers\Api\V1\Admin\CustomerHistoryController;
use App\Http\Controllers\Api\V1\Admin\CustomerNotificationController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\DiscountController;
use App\Http\Controllers\Api\V1\Admin\FollowUpController;
use App\Http\Controllers\Api\V1\Admin\GalleryPhotoController;
use App\Http\Controllers\Api\V1\Admin\ImpersonationController;
use App\Http\Controllers\Api\V1\Admin\IntegrationController;
use App\Http\Controllers\Api\V1\Admin\IpBlockController;
use App\Http\Controllers\Api\V1\Admin\MarketingDraftController;
use App\Http\Controllers\Api\V1\Admin\MarketingDraftMetricController;
use App\Http\Controllers\Api\V1\Admin\NewsItemController;
use App\Http\Controllers\Api\V1\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\OrderReviewController;
use App\Http\Controllers\Api\V1\Admin\PrivacyRequestController;
use App\Http\Controllers\Api\V1\Admin\ProductController;
use App\Http\Controllers\Api\V1\Admin\ProductImportController;
use App\Http\Controllers\Api\V1\Admin\ProductReviewController;
use App\Http\Controllers\Api\V1\Admin\ProfileController;
use App\Http\Controllers\Api\V1\Admin\PromoContentController;
use App\Http\Controllers\Api\V1\Admin\PushSubscriptionController;
use App\Http\Controllers\Api\V1\Admin\QuickSearchController;
use App\Http\Controllers\Api\V1\Admin\RefundController as AdminRefundController;
use App\Http\Controllers\Api\V1\Admin\ReplyTemplateController;
use App\Http\Controllers\Api\V1\Admin\ReportController;
use App\Http\Controllers\Api\V1\Admin\ReturnBlockRuleController;
use App\Http\Controllers\Api\V1\Admin\ReviewController;
use App\Http\Controllers\Api\V1\Admin\RoleController;
use App\Http\Controllers\Api\V1\Admin\SalesExportController;
use App\Http\Controllers\Api\V1\Admin\SeoController;
use App\Http\Controllers\Api\V1\Admin\SettingController;
use App\Http\Controllers\Api\V1\Admin\SocialConnectionController;
use App\Http\Controllers\Api\V1\Admin\SocialMetricController;
use App\Http\Controllers\Api\V1\Admin\StaffSessionController;
use App\Http\Controllers\Api\V1\Admin\StockController;
use App\Http\Controllers\Api\V1\Admin\StudioVideoController;
use App\Http\Controllers\Api\V1\Admin\SupportChatController as AdminSupportChatController;
use App\Http\Controllers\Api\V1\Admin\SystemHealthController;
use App\Http\Controllers\Api\V1\Admin\TermsController;
use App\Http\Controllers\Api\V1\Admin\UserController;
use App\Http\Controllers\Api\V1\Admin\VideoProductionController;
use App\Http\Controllers\Api\V1\Admin\VisitorController;
use App\Http\Controllers\Api\V1\Admin\VoKnowledgeController;
use App\Http\Controllers\Api\V1\Admin\VoScriptController;
use App\Http\Controllers\Api\V1\Admin\VoucherController;
use App\Http\Controllers\Api\V1\Admin\WarehouseController;
use App\Http\Controllers\Api\V1\AppAuthController;
use App\Http\Controllers\Api\V1\AppDeviceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BiteshipWebhookController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\DokuWebhookController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\HermesAccountMetricController;
use App\Http\Controllers\Api\V1\HermesDraftController;
use App\Http\Controllers\Api\V1\HermesMetricController;
use App\Http\Controllers\Api\V1\HermesReminderController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\MidtransWebhookController;
use App\Http\Controllers\Api\V1\Store\CartController;
use App\Http\Controllers\Api\V1\Store\ChatController;
use App\Http\Controllers\Api\V1\Store\CheckoutController;
use App\Http\Controllers\Api\V1\Store\CheckoutVoucherController;
use App\Http\Controllers\Api\V1\Store\OrderController;
use App\Http\Controllers\Api\V1\Store\PhoneOtpController;
use App\Http\Controllers\Api\V1\Store\RefundController as StoreRefundController;
use App\Http\Controllers\Api\V1\Store\RegisterController;
use App\Http\Controllers\Api\V1\Store\SupportChatController;
use App\Http\Controllers\Api\V1\VideoEditorDraftController;
use App\Http\Controllers\Api\V1\VideoWorkerController;
use App\Http\Controllers\Api\V1\WhatsAppWebhookController;
use App\Http\Middleware\HermesToken;
use App\Services\Social\SocialConnectionService;
use Illuminate\Support\Facades\Route;

// ==========================================
// V1 API ROUTES
// ==========================================

Route::prefix('v1')->group(function () {

    Route::get('/health', [HealthController::class, 'check']);

    // Notifikasi Midtrans: tanpa sesi dan CSRF, keaslian dari signature_key (BR-11).
    Route::post('/webhooks/midtrans', MidtransWebhookController::class)->middleware('throttle:120,1');
    Route::post('/webhooks/doku', DokuWebhookController::class)->middleware('throttle:120,1');
    Route::post('/webhooks/biteship', BiteshipWebhookController::class)->middleware('throttle:120,1');
    Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:120,1');
    Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:120,1');
    // Laporan riset dari Hermes Agent (D-079): token bersama, bukan sesi. Batas ketat karena hanya jadwal mingguan yang memakainya.
    Route::post('/integrations/hermes/drafts', HermesDraftController::class)->middleware([HermesToken::class, 'throttle:hermes-ingest']);
    // Metrik konten untuk Hermes (D-150): hanya baca, token baca khusus (HERMES_READ_TOKEN), tanpa data pelanggan.
    Route::get('/integrations/hermes/metrics', HermesMetricController::class)->middleware([HermesToken::class.':read', 'throttle:hermes-read']);
    // Metrik akun untuk Hermes (D-151): hanya baca, token baca yang sama, tanpa catatan tes, catatan internal, atau demografi.
    Route::get('/integrations/hermes/account-metrics', HermesAccountMetricController::class)->middleware([HermesToken::class.':read', 'throttle:hermes-read']);
    // Ringkasan pengingat untuk Hermes (hanya baca, tanpa data pelanggan): dasar pesan Telegram yang tahu isi dashboard.
    Route::get('/integrations/hermes/reminders', HermesReminderController::class)->middleware([HermesToken::class, 'throttle:hermes-ingest']);
    // Bahan editor video di laptop (D-163): hanya baca, token VIDEO_EDITOR_TOKEN, hanya draf video yang sudah disetujui.
    Route::middleware([HermesToken::class.':video', 'throttle:video-editor'])->prefix('/integrations/video-editor')->group(function () {
        Route::get('/drafts', [VideoEditorDraftController::class, 'index']);
        Route::get('/drafts/{draft}', [VideoEditorDraftController::class, 'show'])->whereUlid('draft');
        Route::get('/drafts/{draft}/references/{reference}', [VideoEditorDraftController::class, 'reference'])->whereUlid(['draft', 'reference']);
    });
    // Pekerja produksi video di laptop (D-166): token VIDEO_WORKER_TOKEN; ambil antrean, lapor tahap, unggah preview dan final.
    Route::middleware([HermesToken::class.':worker', 'throttle:video-worker'])->prefix('/integrations/video-worker')->group(function () {
        Route::post('/jobs/claim', [VideoWorkerController::class, 'claim']);
        Route::post('/elevenlabs', [VideoWorkerController::class, 'elevenLabs']);
        Route::post('/jobs/{job}/progress', [VideoWorkerController::class, 'progress'])->whereUlid('job');
        Route::post('/jobs/{job}/ask', [VideoWorkerController::class, 'ask'])->whereUlid('job');
        Route::post('/jobs/{job}/fail', [VideoWorkerController::class, 'fail'])->whereUlid('job');
        Route::post('/jobs/{job}/usage', [VideoWorkerController::class, 'usage'])->whereUlid('job');
        Route::post('/jobs/{job}/preview', [VideoWorkerController::class, 'preview'])->whereUlid('job');
        Route::post('/jobs/{job}/storyboard', [VideoWorkerController::class, 'storyboard'])->whereUlid('job');
        Route::post('/jobs/{job}/final', [VideoWorkerController::class, 'final'])->whereUlid('job');
        Route::get('/jobs/{job}/references/{reference}', [VideoWorkerController::class, 'reference'])->whereUlid(['job', 'reference']);
        Route::get('/jobs/{job}/assets/{asset}', [VideoWorkerController::class, 'asset'])->whereUlid(['job', 'asset']);
    });

    Route::get('/catalog', [CatalogController::class, 'index'])->middleware('throttle:120,1');
    Route::get('/settings/public', [SettingController::class, 'publicSettings'])->middleware('throttle:120,1');
    Route::get('/reviews', [CatalogController::class, 'reviews'])->middleware('throttle:120,1');

    // Bukti pengajuan untuk pelanggan: tautannya diterbitkan OrderController::show setelah akses pesanan diperiksa.
    Route::get('/refund-evidence/{refund}/{index}', [OrderController::class, 'returnEvidence'])->whereNumber('index')->middleware(['signed:relative', 'throttle:120,1'])->name('refund.evidence');

    // ------------------------------------------
    // Toko: keranjang dan pesanan tamu (session)
    // ------------------------------------------
    Route::middleware(['web'])->group(function () {
        Route::middleware('throttle:120,1')->group(function () {
            Route::get('/cart', [CartController::class, 'show']);
            Route::post('/cart/items', [CartController::class, 'store']);
            Route::put('/cart/selection', [CartController::class, 'select']);
            Route::patch('/cart/items/{sku}', [CartController::class, 'update']);
            Route::delete('/cart/items/{sku}', [CartController::class, 'destroy']);
            Route::get('/orders/{ref}', [OrderController::class, 'show'])->whereUuid('ref');
            Route::get('/orders/{ref}/tracking', [OrderController::class, 'tracking'])->whereUuid('ref');
            Route::get('/orders/{ref}/delivery-proofs/{index}', [OrderController::class, 'deliveryProof'])->whereUuid('ref')->whereNumber('index');
            Route::get('/orders/{ref}/returns/{number}/tracking', [OrderController::class, 'returnTracking'])->whereUuid('ref')->where('number', 'RF[0-9]{4}-[0-9]{6}');
            Route::get('/orders/{ref}/returns/{number}/label', [OrderController::class, 'returnLabel'])->whereUuid('ref')->where('number', 'RF[0-9]{4}-[0-9]{6}');
        });
        // Tiap panggilan bisa memotong saldo Biteship (D-075), jadi dibatasi lebih ketat daripada rute keranjang.
        Route::post('/shipping/rates', [CheckoutController::class, 'rates'])->middleware(['orders.open', 'throttle:shipping-rates']);

        Route::get('/vouchers', [CheckoutVoucherController::class, 'index'])->middleware('throttle:120,1');
        Route::get('/vouchers/claimable', [CheckoutVoucherController::class, 'claimable'])->middleware('throttle:120,1');
        // Dibatasi ketat: mencegah menebak kode voucher.
        Route::post('/vouchers/check', [CheckoutVoucherController::class, 'check'])->middleware(['orders.open', 'throttle:20,1']);
        Route::post('/checkout', [CheckoutController::class, 'store'])->middleware(['ip.block', 'orders.open', 'throttle:checkout']);
        Route::post('/phone-otp/send', [PhoneOtpController::class, 'send'])->middleware(['ip.block', 'throttle:phone-otp']);
        Route::post('/phone-otp/verify', [PhoneOtpController::class, 'verify'])->middleware(['ip.block', 'throttle:phone-otp']);
        Route::post('/orders/lookup', [OrderController::class, 'lookup'])->middleware('throttle:order-lookup');
        Route::post('/refunds/lookup', [StoreRefundController::class, 'lookup'])->middleware('throttle:order-lookup');
        Route::post('/refunds/estimate', [StoreRefundController::class, 'estimate'])->middleware('throttle:refund-estimate');
        Route::post('/refunds/return-rates', [StoreRefundController::class, 'returnRates'])->middleware(['throttle:order-lookup', 'throttle:shipping-rates']);
        Route::post('/refunds', [StoreRefundController::class, 'store'])->middleware('throttle:checkout');
        Route::post('/refunds/{ref}/evidence', [StoreRefundController::class, 'evidence'])->whereUuid('ref')->middleware('throttle:20,1,refund-evidence');
        Route::patch('/refunds/{ref}/contact', [StoreRefundController::class, 'contact'])->whereUuid('ref')->middleware('throttle:20,1,refund-contact');
        Route::get('/chat/faqs', [ChatController::class, 'faqs'])->middleware('throttle:60,1');
        Route::post('/chat/ask', [ChatController::class, 'ask'])->middleware('throttle:chat-ai');
        Route::post('/chat/order-status', [ChatController::class, 'orderStatus'])->middleware('throttle:order-lookup');
        Route::post('/chat/shipping-rates', [ChatController::class, 'shippingRates'])->middleware('throttle:chat-rates');
        // D-283: chat dengan CS. Dibaca berkala selama jendelanya terbuka, jadi batas bacanya longgar dan batas tulisnya ketat.
        Route::get('/support-chat', [SupportChatController::class, 'show'])->middleware('throttle:support-chat-poll');
        Route::post('/support-chat', [SupportChatController::class, 'start'])->middleware(['ip.block', 'throttle:support-chat-start']);
        Route::post('/support-chat/messages', [SupportChatController::class, 'send'])->middleware(['ip.block', 'throttle:support-chat-send']);
        Route::get('/support-chat/photos/{message}', [SupportChatController::class, 'photo'])->whereNumber('message')->middleware('throttle:support-chat-poll');
        Route::post('/support-chat/read', [SupportChatController::class, 'read'])->middleware('throttle:support-chat-poll');
        Route::post('/support-chat/end', [SupportChatController::class, 'end'])->middleware('throttle:support-chat-start');
        Route::post('/orders/{ref}/payment', [OrderController::class, 'payment'])->whereUuid('ref')->middleware('throttle:checkout');
        Route::post('/orders/{ref}/payment/sync', [OrderController::class, 'syncPayment'])->whereUuid('ref')->middleware('throttle:60,1');
        Route::post('/orders/{ref}/payment/reset', [OrderController::class, 'resetPayment'])->whereUuid('ref')->middleware('throttle:checkout');
        Route::post('/orders/{ref}/cancellation', [OrderController::class, 'requestCancellation'])->whereUuid('ref')->middleware('throttle:order-cancellation');
        Route::post('/orders/{ref}/cancel', [OrderController::class, 'cancelNow'])->whereUuid('ref')->middleware('throttle:checkout');
        Route::post('/orders/{ref}/reviews', [OrderController::class, 'review'])->whereUuid('ref')->middleware('throttle:checkout');
    });

    // ------------------------------------------
    // Auth Routes (SPA / Sanctum)
    // ------------------------------------------
    Route::middleware(['web'])->prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->middleware(['ip.block', 'throttle:login']);

        // Daftar pelanggan: email dan WhatsApp keduanya wajib terverifikasi (D-145). Batas kasar per IP; batas kirim yang berbiaya ada di RegistrationService.
        Route::middleware(['ip.block', 'throttle:phone-otp'])->prefix('register')->group(function () {
            Route::post('/send', [RegisterController::class, 'send']);
            Route::post('/resend', [RegisterController::class, 'resend']);
            Route::post('/channel', [RegisterController::class, 'channel']);
            Route::post('/verify', [RegisterController::class, 'verify']);
        });

        Route::middleware('throttle:mfa')->prefix('mfa')->group(function () {
            Route::post('/setup', [MfaController::class, 'setup']);
            Route::post('/confirm', [MfaController::class, 'confirm']);
            Route::post('/verify', [MfaController::class, 'verify']);
            Route::post('/email', [MfaController::class, 'sendEmailCode']);
        });

        Route::middleware(['auth:sanctum', 'active'])->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::post('/impersonate/stop', [ImpersonationController::class, 'stop']);
            Route::get('/user', [AuthController::class, 'user']);
            // D-205: GET hanya membaca sisa waktu (bukan aktivitas); POST = "Tetap masuk".
            Route::get('/session', [AuthController::class, 'session'])->middleware('throttle:60,1');
            Route::post('/session', [AuthController::class, 'session'])->middleware('throttle:30,1');
        });
    });

    // ------------------------------------------
    // Aplikasi toko Android dan iPhone (D-224): masuk dengan login native dan token push. Hanya pelanggan.
    // ------------------------------------------
    Route::middleware(['web', 'ip.block'])->prefix('auth/app')->group(function () {
        Route::post('/nonce', [AppAuthController::class, 'nonce'])->middleware('throttle:30,1');
        Route::post('/google', [AppAuthController::class, 'google'])->middleware('throttle:login');
        Route::post('/apple', [AppAuthController::class, 'apple'])->middleware('throttle:login');
    });
    Route::middleware(['web', 'auth:sanctum', 'active', 'impersonation.guard', 'throttle:30,1'])->prefix('app/devices')->group(function () {
        Route::put('/', [AppDeviceController::class, 'upsert']);
        Route::delete('/{installation}', [AppDeviceController::class, 'destroy'])->where('installation', '[A-Za-z0-9-]{16,64}');
    });

    // ------------------------------------------
    // Akun pelanggan (D-051)
    // ------------------------------------------
    Route::middleware(['web', 'auth:sanctum', 'active', 'impersonation.guard'])->prefix('account')->group(function () {
        Route::get('/profile', [AccountController::class, 'show']);
        Route::get('/orders', [AccountController::class, 'orders'])->middleware('throttle:120,1');
        Route::post('/orders/{ref}/reorder', [CartController::class, 'reorder'])->whereUuid('ref')->middleware('throttle:20,1');
        Route::get('/reviews', [AccountReviewController::class, 'index'])->middleware('throttle:120,1');
        Route::get('/vouchers', [AccountVoucherController::class, 'index'])->middleware('throttle:120,1');
        // Permintaan data pribadi (D-186): salinan atau hapus, hanya milik akun ini.
        Route::get('/privacy-requests', [AccountPrivacyController::class, 'index'])->middleware('throttle:60,1');
        Route::post('/privacy-requests', [AccountPrivacyController::class, 'store'])->middleware('throttle:6,1');
        Route::get('/privacy-requests/{privacyRequest}/download', [AccountPrivacyController::class, 'download'])->whereUlid('privacyRequest')->middleware('throttle:30,1');
        Route::post('/vouchers/{code}/claim', [AccountVoucherController::class, 'claim'])->middleware(['orders.open', 'throttle:30,1']);

        Route::get('/addresses', [AccountAddressController::class, 'index'])->middleware('throttle:120,1');
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('/addresses', [AccountAddressController::class, 'store']);
            Route::patch('/addresses/{address}', [AccountAddressController::class, 'update'])->whereNumber('address');
            Route::delete('/addresses/{address}', [AccountAddressController::class, 'destroy'])->whereNumber('address');
            Route::post('/addresses/{address}/default', [AccountAddressController::class, 'makeDefault'])->whereNumber('address');
        });
        // Nomor WhatsApp member: kirim kode lalu verifikasi. Batas kirim berbiaya ada di PhoneOtpService.
        Route::middleware(['ip.block', 'throttle:phone-otp'])->prefix('phone')->group(function () {
            Route::post('/send', [AccountPhoneController::class, 'send']);
            Route::post('/verify', [AccountPhoneController::class, 'verify']);
        });
        Route::patch('/profile', [AccountController::class, 'update'])->middleware('throttle:profile');
        Route::put('/profile/password', [AccountController::class, 'password'])->middleware('throttle:profile');
    });

    // ------------------------------------------
    // Admin Routes
    // ------------------------------------------
    Route::middleware(['web', 'auth:sanctum', 'active', 'staff', 'admin.access', 'impersonation.guard'])->prefix('admin')->group(function () {
        // D-285: Super Admin masuk sebagai staf (tanpa kode MFA tambahan, keputusan pemilik 28 Des 2026; MFA-nya sendiri wajib sudah terpasang).
        Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'start'])->middleware(['role:super-admin', 'mfa.enrolled', 'throttle:30,1']);
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/store-hours', [DashboardController::class, 'storeHours']);
        Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view|reports.view_summary');
        // Kotak laporan AI (D-260): Claude berbayar, jadi MFA, throttle per akun, dan batas harian toko (ReportAssistant::DAILY_LIMIT).
        Route::post('/reports/ai', [ReportController::class, 'ai'])->middleware(['permission:reports.view', 'mfa.enrolled', 'throttle:5,1']);
        // Rekap Laporan sebagai xlsx (D-130, D-131): retur, pesanan dibatalkan, pendapatan. Angka agregat yang sama dengan layar, tanpa data pelanggan.
        Route::get('/reports/{kind}-export', [ReportController::class, 'export'])->whereIn('kind', ['returns', 'refunds', 'cancellations', 'revenue'])->middleware(['permission:reports.view', 'throttle:6,1']);
        // Ekspor penjualan untuk finance (D-130): memuat data pelanggan, jadi izin sendiri, MFA, dan throttle.
        Route::get('/reports/sales-export/summary', [SalesExportController::class, 'summary'])->middleware(['permission:reports.export', 'throttle:30,1']);
        Route::get('/reports/sales-export', [SalesExportController::class, 'download'])->middleware(['permission:reports.export', 'mfa.enrolled', 'throttle:6,1']);
        // D-184: statistik pengunjung toko (tanpa cookie). IP lengkap hanya untuk Super Admin.
        Route::get('/visitors', [VisitorController::class, 'index'])->middleware(['permission:visitors.view', 'throttle:60,1']);
        // D-185: blokir IP (login, checkout, kode WhatsApp) dan sesi aktif staf; hanya Super Admin.
        Route::get('/ip-blocks', [IpBlockController::class, 'index'])->middleware('permission:security.ip_block');
        Route::post('/ip-blocks', [IpBlockController::class, 'store'])->middleware(['permission:security.ip_block', 'mfa.enrolled', 'throttle:30,1']);
        Route::delete('/ip-blocks/{ipBlock}', [IpBlockController::class, 'destroy'])->whereNumber('ipBlock')->middleware(['permission:security.ip_block', 'mfa.enrolled', 'throttle:30,1']);
        Route::get('/staff-sessions', [StaffSessionController::class, 'index'])->middleware('permission:users.manage');
        // Persetujuan dua orang (D-186): semua staf melihat pengajuannya sendiri; pemutus (approvals.decide) melihat dan memutus semua.
        Route::get('/approvals', [ApprovalController::class, 'index'])->middleware('throttle:60,1');
        Route::post('/approvals/{approval}/decide', [ApprovalController::class, 'decide'])->whereUlid('approval')->middleware(['permission:approvals.decide', 'mfa.enrolled', 'throttle:30,1']);
        // Permintaan data pribadi (D-186): CS mencatat atas nama pelanggan; Super Admin memproses.
        Route::post('/customers/{user}/privacy-requests', [PrivacyRequestController::class, 'record'])->middleware(['permission:customers.view', 'mfa.enrolled', 'throttle:30,1']);
        Route::get('/privacy-requests', [PrivacyRequestController::class, 'index'])->middleware('permission:privacy.manage');
        Route::post('/privacy-requests/{privacyRequest}/process', [PrivacyRequestController::class, 'process'])->whereUlid('privacyRequest')->middleware(['permission:privacy.manage', 'mfa.enrolled', 'throttle:30,1']);
        Route::post('/privacy-requests/{privacyRequest}/reject', [PrivacyRequestController::class, 'reject'])->whereUlid('privacyRequest')->middleware(['permission:privacy.manage', 'mfa.enrolled', 'throttle:30,1']);
        Route::delete('/staff-sessions/{token}', [StaffSessionController::class, 'destroy'])->where('token', '[a-f0-9]{32}')->middleware(['permission:users.manage', 'mfa.enrolled', 'throttle:30,1']);
        Route::get('/system-health', [SystemHealthController::class, 'index'])->middleware(['permission:settings.manage', 'throttle:30,1']);
        Route::get('/server-metrics', [SystemHealthController::class, 'server'])->middleware(['permission:settings.manage', 'throttle:60,1']);
        Route::post('/system-health/log-ack', [SystemHealthController::class, 'acknowledgeLog'])->middleware(['permission:settings.manage', 'mfa.enrolled', 'throttle:6,1,log-ack']);
        Route::get('/integrations', [IntegrationController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('/integrations/check', [IntegrationController::class, 'check'])->middleware(['permission:settings.manage', 'mfa.enrolled', 'throttle:6,1,integration-check']);
        // Halaman SEO dashboard: Super Admin dan Pemilik (izin reports.view yang sudah ada, tanpa izin baru).
        Route::get('/seo/overview', [SeoController::class, 'overview'])->middleware('permission:reports.view');
        Route::get('/seo/content', [SeoController::class, 'content'])->middleware('permission:reports.view');
        Route::get('/seo/preview', [SeoController::class, 'preview'])->middleware(['permission:reports.view', 'throttle:30,1']);
        Route::post('/seo/technical/check', [SeoController::class, 'check'])->middleware(['permission:reports.view', 'mfa.enrolled', 'throttle:6,1']);
        Route::put('/seo/checklist/{key}', [SeoController::class, 'checklist'])->middleware(['permission:reports.view', 'mfa.enrolled', 'throttle:30,1']);
        // Fase 2 (D-152): data Search Console dan PageSpeed dari tabel lokal; sinkron manual hanya mengantre pekerjaan.
        Route::get('/seo/search', [SeoController::class, 'search'])->middleware('permission:reports.view');
        Route::post('/seo/search/sync', [SeoController::class, 'sync'])->middleware(['permission:reports.view', 'mfa.enrolled', 'throttle:6,1']);

        Route::get('/notifications', [AdminNotificationController::class, 'index'])->middleware('throttle:120,1');
        Route::post('/notifications/read', [AdminNotificationController::class, 'readAll']);
        Route::post('/notifications/{id}/read', [AdminNotificationController::class, 'read']);
        // Web Push perangkat ini (D-202). Hapus langganan tanpa mfa.enrolled supaya selalu bisa saat keluar.
        Route::get('/push', [PushSubscriptionController::class, 'show']);
        Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store'])->middleware(['throttle:20,1', 'mfa.enrolled']);
        Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy'])->middleware('throttle:20,1');
        Route::post('/push/test', [PushSubscriptionController::class, 'test'])->middleware(['throttle:profile', 'mfa.enrolled']);

        Route::get('/profile', [ProfileController::class, 'show']);
        Route::patch('/profile', [ProfileController::class, 'update'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::put('/profile/password', [ProfileController::class, 'password'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::post('/profile/username/code', [ProfileController::class, 'usernameCode'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::put('/profile/username', [ProfileController::class, 'username'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::post('/profile/avatar', [ProfileController::class, 'avatar'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::delete('/profile/avatar', [ProfileController::class, 'removeAvatar'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::post('/profile/mfa/start', [ProfileController::class, 'mfaStart'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::post('/profile/mfa/confirm', [ProfileController::class, 'mfaConfirm'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::get('/profile/activity', [ProfileController::class, 'activity']);
        Route::get('/profile/notifications', [ProfileController::class, 'notifications']);
        Route::put('/profile/notifications', [ProfileController::class, 'updateNotifications'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::get('/profile/sessions', [ProfileController::class, 'sessions']);
        Route::delete('/profile/sessions', [ProfileController::class, 'revokeOtherSessions'])->middleware(['throttle:profile', 'mfa.enrolled']);
        Route::delete('/profile/sessions/{token}', [ProfileController::class, 'revokeSession'])->where('token', '[a-f0-9]{32}')->middleware(['throttle:profile', 'mfa.enrolled']);

        // D-122: daftar pelanggan yang diblokir otomatis (retur berturut-turut); mencabut hanya dengan izin customers.block.
        Route::get('/customer-blocks', [CustomerBlockController::class, 'index'])->middleware('permission:customer_blocks.view');
        Route::post('/customer-blocks', [CustomerBlockController::class, 'store'])->middleware(['permission:customer_blocks.manage', 'mfa.enrolled', 'throttle:30,1']);
        Route::patch('/customer-blocks/{block}', [CustomerBlockController::class, 'update'])->middleware(['permission:customer_blocks.manage', 'mfa.enrolled']);
        Route::post('/customer-blocks/{block}/release', [CustomerBlockController::class, 'release'])->middleware(['permission:customer_blocks.manage', 'mfa.enrolled']);

        // D-133: menyalakan blokir otomatis diajukan (Super Admin, Admin Toko) dan disetujui Pemilik; mematikan langsung dengan catatan.
        Route::get('/customer-blocks/rule', [ReturnBlockRuleController::class, 'show'])->middleware('permission:customer_blocks.view');
        Route::post('/customer-blocks/rule/request', [ReturnBlockRuleController::class, 'request'])->middleware(['permission:customer_blocks.manage', 'mfa.enrolled', 'throttle:10,1']);
        Route::post('/customer-blocks/rule/disable', [ReturnBlockRuleController::class, 'disable'])->middleware(['permission:customer_blocks.manage', 'mfa.enrolled', 'throttle:10,1']);
        Route::post('/customer-blocks/rule/requests/{ruleRequest}/decide', [ReturnBlockRuleController::class, 'decide'])->whereUlid('ruleRequest')->middleware(['permission:customer_blocks.approve', 'mfa.enrolled', 'throttle:10,1']);

        Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:customers.view');
        Route::get('/customers/{user}', [CustomerController::class, 'show'])->middleware('permission:customers.view');
        Route::patch('/customers/{user}', [CustomerController::class, 'update'])->middleware(['permission:customers.deactivate', 'mfa.enrolled']);
        Route::delete('/customers/{user}', [CustomerController::class, 'destroy'])->middleware(['permission:users.manage', 'mfa.enrolled']);

        // Role dan izin (D-129): hanya Super Admin; perubahan wajib MFA dan konfirmasi kata sandi.
        Route::get('/access', [RoleController::class, 'index'])->middleware('permission:roles.manage');
        Route::middleware(['permission:roles.manage', 'mfa.enrolled', 'throttle:20,1'])->group(function () {
            Route::post('/roles', [RoleController::class, 'storeRole']);
            Route::patch('/roles/{role}', [RoleController::class, 'updateRole'])->whereUlid('role');
            Route::patch('/roles/{role}/session-limits', [RoleController::class, 'updateSessionLimits'])->whereUlid('role');
            Route::delete('/roles/{role}', [RoleController::class, 'destroyRole'])->whereUlid('role');
            Route::post('/permissions', [RoleController::class, 'storePermission']);
            Route::patch('/permissions/{permission}', [RoleController::class, 'updatePermission'])->whereUlid('permission');
            Route::delete('/permissions/{permission}', [RoleController::class, 'destroyPermission'])->whereUlid('permission');
        });

        Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.manage');
        Route::post('/users', [UserController::class, 'store'])->middleware(['permission:users.manage', 'mfa.enrolled']);
        Route::patch('/users/{user}', [UserController::class, 'update'])->middleware(['permission:users.manage', 'mfa.enrolled']);
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware(['permission:users.manage', 'mfa.enrolled']);
        Route::post('/users/{user}/logout-all', [UserController::class, 'logoutAll'])->middleware(['permission:users.manage', 'mfa.enrolled', 'throttle:10,1,logout-all']);
        Route::post('/users/{user}/reset-mfa', [UserController::class, 'resetMfa'])->middleware(['permission:users.manage_mfa', 'mfa.enrolled']);
        Route::get('/roles', [UserController::class, 'roles'])->middleware('permission:roles.manage');

        Route::get('/settings', [SettingController::class, 'index'])->middleware('permission:settings.manage|settings.manage_contact');
        Route::put('/site-lock/password', [SettingController::class, 'siteLockPassword'])->middleware(['permission:settings.manage', 'mfa.enrolled', 'throttle:6,1,site-lock']);
        Route::get('/settings/{setting:key}/history', [SettingController::class, 'history'])->middleware(['permission:settings.manage|settings.manage_contact', 'permission:audit.view', 'throttle:60,1,setting-history']);
        Route::patch('/settings/{setting:key}', [SettingController::class, 'update'])->middleware(['permission:settings.manage|settings.manage_contact', 'mfa.enrolled']);

        Route::get('/product-reviews', [ProductReviewController::class, 'index'])->middleware('permission:product_reviews.view');
        Route::patch('/product-reviews/{productReview}/visibility', [ProductReviewController::class, 'visibility'])->middleware(['permission:product_reviews.moderate', 'mfa.enrolled', 'throttle:60,1']);
        Route::middleware(['permission:product_reviews.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/product-reviews', [ProductReviewController::class, 'store']);
            Route::patch('/product-reviews/{productReview}', [ProductReviewController::class, 'update']);
            Route::delete('/product-reviews/{productReview}', [ProductReviewController::class, 'destroy']);
        });

        Route::middleware('permission:reviews.manage')->group(function () {
            Route::get('/reviews', [ReviewController::class, 'index']);
            Route::middleware('mfa.enrolled')->group(function () {
                Route::post('/reviews', [ReviewController::class, 'store']);
                Route::patch('/reviews/{review}', [ReviewController::class, 'update']);
                Route::delete('/reviews/{review}', [ReviewController::class, 'destroy']);
            });
        });

        Route::get('/faqs', [ChatFaqController::class, 'index'])->middleware('permission:faqs.manage');
        Route::middleware(['permission:faqs.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/faqs', [ChatFaqController::class, 'store']);
            Route::patch('/faqs/{faq}', [ChatFaqController::class, 'update']);
        });

        // Template balasan CS: hanya CS dan Super Admin. Mengisi variabel butuh izin lihat datanya juga.
        Route::middleware('permission:templates.manage')->group(function () {
            Route::get('/reply-templates', [ReplyTemplateController::class, 'index']);
            Route::get('/orders/{order}/reply-templates', [ReplyTemplateController::class, 'forOrder'])->middleware('permission:orders.view');
            Route::get('/refunds/{refund}/reply-templates', [ReplyTemplateController::class, 'forRefund'])->middleware('permission:refunds.view');
            Route::get('/cancellations/{cancellation}/reply-templates', [ReplyTemplateController::class, 'forCancellation'])->middleware('permission:orders.cancel_request|orders.cancel');
            Route::middleware('mfa.enrolled')->group(function () {
                // Penanda "sudah dikabari manual" (D-160): hanya audit log, tidak mengirim pesan.
                Route::post('/orders/{order}/customer-informed', [ReplyTemplateController::class, 'markInformed'])->middleware(['permission:orders.view', 'throttle:30,1']);
                Route::post('/refunds/{refund}/customer-informed', [ReplyTemplateController::class, 'markInformed'])->middleware(['permission:refunds.view', 'throttle:30,1']);
                Route::post('/cancellations/{cancellation}/customer-informed', [ReplyTemplateController::class, 'markInformed'])->middleware(['permission:orders.cancel_request|orders.cancel', 'throttle:30,1']);
                Route::post('/reply-templates', [ReplyTemplateController::class, 'store']);
                Route::patch('/reply-templates/{template}', [ReplyTemplateController::class, 'update']);
            });
        });

        // Alat CS (D-105): pencarian cepat dan penanda tindak lanjut. Izin lihat datanya dicek tambahan.
        Route::get('/quick-search', QuickSearchController::class)->middleware(['permission:search.quick', 'throttle:60,1']);
        Route::middleware('permission:followups.manage')->group(function () {
            Route::get('/orders/{order}/follow-ups', [FollowUpController::class, 'index'])->middleware('permission:orders.view');
            Route::get('/refunds/{refund}/follow-ups', [FollowUpController::class, 'index'])->middleware('permission:refunds.view');
            Route::get('/cancellations/{cancellation}/follow-ups', [FollowUpController::class, 'index'])->middleware('permission:orders.cancel_request|orders.cancel');
            Route::middleware(['mfa.enrolled', 'throttle:60,1'])->group(function () {
                Route::post('/orders/{order}/follow-ups', [FollowUpController::class, 'store'])->middleware('permission:orders.view');
                Route::post('/refunds/{refund}/follow-ups', [FollowUpController::class, 'store'])->middleware('permission:refunds.view');
                Route::post('/cancellations/{cancellation}/follow-ups', [FollowUpController::class, 'store'])->middleware('permission:orders.cancel_request|orders.cancel');
                Route::post('/follow-ups/{followUp}/done', [FollowUpController::class, 'complete']);
            });
        });

        // Riwayat pelanggan (D-107) dan email CS ke pelanggan (D-108). Izin lihat datanya dicek tambahan.
        Route::middleware('permission:search.quick')->group(function () {
            Route::get('/orders/{order}/customer-history', [CustomerHistoryController::class, 'forOrder'])->middleware('permission:orders.view');
            Route::get('/refunds/{refund}/customer-history', [CustomerHistoryController::class, 'forRefund'])->middleware('permission:refunds.view');
            Route::get('/cancellations/{cancellation}/customer-history', [CustomerHistoryController::class, 'forCancellation'])->middleware('permission:orders.cancel_request|orders.cancel');
        });
        Route::middleware('permission:emails.send')->group(function () {
            Route::get('/orders/{order}/customer-emails', [CustomerEmailController::class, 'index'])->middleware('permission:orders.view');
            Route::get('/refunds/{refund}/customer-emails', [CustomerEmailController::class, 'index'])->middleware('permission:refunds.view');
            Route::get('/cancellations/{cancellation}/customer-emails', [CustomerEmailController::class, 'index'])->middleware('permission:orders.cancel_request|orders.cancel');
            Route::middleware(['mfa.enrolled', 'throttle:10,1'])->group(function () {
                Route::post('/orders/{order}/customer-emails', [CustomerEmailController::class, 'store'])->middleware('permission:orders.view');
                Route::post('/refunds/{refund}/customer-emails', [CustomerEmailController::class, 'store'])->middleware('permission:refunds.view');
                Route::post('/cancellations/{cancellation}/customer-emails', [CustomerEmailController::class, 'store'])->middleware('permission:orders.cancel_request|orders.cancel');
                Route::post('/orders/{order}/customer-notifications/{notification}/resend', [CustomerNotificationController::class, 'resend'])->middleware('permission:orders.view');
                Route::post('/refunds/{refund}/customer-notifications/{notification}/resend', [CustomerNotificationController::class, 'resend'])->middleware('permission:refunds.view');
                Route::post('/cancellations/{cancellation}/customer-notifications/{notification}/resend', [CustomerNotificationController::class, 'resend'])->middleware('permission:orders.cancel_request|orders.cancel');
            });
        });

        Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view');

        Route::middleware('permission:products.view')->group(function () {
            Route::get('/products', [ProductController::class, 'index']);
            Route::get('/products/{product}', [ProductController::class, 'show']);
            Route::get('/categories', [CategoryController::class, 'index']);
        });

        Route::middleware(['permission:categories.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/categories', [CategoryController::class, 'store']);
            Route::patch('/categories/{category}', [CategoryController::class, 'update']);
            Route::post('/categories/{category}/types', [CategoryController::class, 'storeType']);
            Route::patch('/category-types/{type}', [CategoryController::class, 'updateType']);
        });

        Route::middleware('permission:products.view')->group(function () {
            Route::get('/campaigns', [CampaignController::class, 'index']);
            Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->whereUlid('campaign');
        });

        Route::middleware(['permission:campaigns.manage', 'mfa.enrolled'])->group(function () {
            Route::get('/campaign-variants', [CampaignController::class, 'variants']);
            Route::post('/campaigns', [CampaignController::class, 'store']);
            Route::patch('/campaigns/{campaign}', [CampaignController::class, 'update'])->whereUlid('campaign');
            Route::post('/campaigns/{campaign}/image', [CampaignController::class, 'image'])->whereUlid('campaign');
            Route::post('/campaigns/{campaign}/items', [CampaignController::class, 'storeItem'])->whereUlid('campaign');
            Route::patch('/campaign-items/{discount}', [CampaignController::class, 'updateItem']);
        });

        Route::middleware(['permission:products.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/products', [ProductController::class, 'store']);
            Route::post('/products/bulk', [ProductController::class, 'bulk']);
            Route::post('/products/import', ProductImportController::class)->middleware('throttle:20,1');
            Route::patch('/products/{product}', [ProductController::class, 'update']);
            Route::post('/products/{product}/translate', [ProductController::class, 'translate'])->middleware('throttle:20,1');
            Route::post('/products/{product}/variants', [ProductController::class, 'storeVariant']);
            Route::patch('/variants/{variant}', [ProductController::class, 'updateVariant']);
            Route::post('/variants/{variant}/discounts', [DiscountController::class, 'store']);
            Route::patch('/discounts/{discount}', [DiscountController::class, 'update']);
            Route::post('/products/{product}/images', [ProductController::class, 'storeImage']);
            Route::put('/products/{product}/images/order', [ProductController::class, 'reorderImages']);
            Route::delete('/images/{image}', [ProductController::class, 'destroyImage']);
        });

        Route::middleware('permission:stock.view')->group(function () {
            Route::get('/stock', [StockController::class, 'index']);
            Route::get('/stock/movements', [StockController::class, 'movements']);
            Route::get('/stock/history', [StockController::class, 'history']);
            Route::get('/stock/history/export', [StockController::class, 'exportHistory'])->middleware('throttle:10,1');
        });

        Route::post('/stock/adjust', [StockController::class, 'adjust'])->middleware(['permission:stock.adjust', 'mfa.enrolled']);
        Route::post('/stock/bulk-set', [StockController::class, 'bulkSet'])->middleware(['permission:stock.adjust', 'mfa.enrolled']);

        Route::get('/warehouses', [WarehouseController::class, 'index'])->middleware('permission:warehouses.view');
        Route::patch('/warehouses/{warehouse}', [WarehouseController::class, 'update'])->middleware(['permission:warehouses.manage', 'mfa.enrolled']);

        Route::get('/orders', [AdminOrderController::class, 'index'])->middleware('permission:orders.view');
        // Tinjauan pesanan (D-132). Didaftarkan sebelum /orders/{order} supaya "review-queue" tidak dibaca sebagai id.
        Route::get('/orders/review-queue', [OrderReviewController::class, 'queue'])->middleware(['permission:orders.review_alert', 'throttle:120,1']);
        Route::post('/orders/{order}/approve', [OrderReviewController::class, 'approve'])->middleware(['permission:orders.review', 'mfa.enrolled', 'throttle:30,1']);
        Route::post('/orders/{order}/reject', [OrderReviewController::class, 'reject'])->middleware(['permission:orders.review', 'mfa.enrolled', 'throttle:30,1']);
        Route::post('/orders/{order}/reviewed', [OrderReviewController::class, 'reviewed'])->middleware(['permission:orders.review', 'mfa.enrolled', 'throttle:30,1']);
        Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->middleware('permission:orders.view');
        Route::get('/orders/{order}/delivery-proofs/{index}', [AdminOrderController::class, 'deliveryProof'])->whereNumber('index')->middleware(['permission:orders.view', 'throttle:120,1']);
        // Hold pesanan: izin per jenis hold diperiksa lagi di OrderHoldService (hold dari pengajuan batal hanya Super Admin).
        Route::post('/orders/{order}/hold', [AdminOrderController::class, 'hold'])->middleware(['permission:orders.hold_manage', 'mfa.enrolled', 'throttle:30,1']);
        Route::post('/orders/{order}/release-hold', [AdminOrderController::class, 'releaseHold'])->middleware(['permission:orders.hold_manage|orders.hold_release_cancellation', 'mfa.enrolled', 'throttle:30,1']);
        Route::get('/fulfillment', [AdminOrderController::class, 'fulfillment'])->middleware('permission:orders.view_fulfillment');
        Route::get('/fulfillment/pick-list', [AdminOrderController::class, 'pickList'])->middleware(['permission:orders.view_fulfillment', 'throttle:30,1']);
        Route::get('/shipments', [AdminOrderController::class, 'shipments'])->middleware('permission:shipments.view');
        Route::get('/payments', [AdminOrderController::class, 'payments'])->middleware('permission:payments.view');
        // D-228: aksi massal; didaftarkan sebelum /orders/{order}/... supaya "bulk" tidak dibaca sebagai nomor pesanan.
        Route::post('/orders/bulk/process', [AdminOrderController::class, 'bulkProcess'])->middleware(['permission:orders.update_status', 'mfa.enrolled', 'throttle:10,1']);
        Route::post('/orders/bulk/arrange', [AdminOrderController::class, 'bulkArrange'])->middleware(['permission:shipments.manage', 'mfa.enrolled', 'throttle:20,1']);
        Route::post('/orders/{order}/process', [AdminOrderController::class, 'startProcessing'])->middleware(['permission:orders.update_status', 'mfa.enrolled']);
        Route::post('/orders/{order}/ship', [AdminOrderController::class, 'ship'])->middleware(['permission:shipments.manage', 'mfa.enrolled']);
        Route::post('/orders/{order}/arrange', [AdminOrderController::class, 'arrange'])->middleware(['permission:shipments.manage', 'mfa.enrolled']);
        Route::post('/orders/{order}/mark-shipped', [AdminOrderController::class, 'markShipped'])->middleware(['permission:shipments.manage', 'mfa.enrolled']);
        Route::get('/orders/{order}/label', [AdminOrderController::class, 'label'])->middleware('permission:shipments.manage');
        Route::post('/orders/{order}/late-payment-refunded', [AdminOrderController::class, 'markLateRefunded'])->middleware(['permission:orders.cancel', 'mfa.enrolled', 'throttle:30,1']);
        Route::post('/orders/{order}/complete', [AdminOrderController::class, 'complete'])->middleware(['permission:orders.complete', 'mfa.enrolled']);

        Route::middleware('permission:orders.view|orders.view_fulfillment')->group(function () {
            Route::get('/orders/{order}/comments', [CommentController::class, 'index']);
            Route::post('/orders/{order}/comments', [CommentController::class, 'store'])->middleware(['permission:comments.create', 'mfa.enrolled']);
        });

        Route::get('/cancellations', [CancellationController::class, 'index'])->middleware('permission:orders.cancel_request|orders.cancel|cancellations.view');
        Route::middleware('permission:orders.cancel_request|orders.cancel|cancellations.view')->group(function () {
            Route::get('/cancellations/{cancellation}/payout', [CancellationController::class, 'payout']);
            Route::get('/cancellations/{cancellation}/comments', [CommentController::class, 'index']);
            Route::post('/cancellations/{cancellation}/comments', [CommentController::class, 'store'])->middleware(['permission:comments.create', 'mfa.enrolled']);
        });
        Route::middleware('mfa.enrolled')->prefix('cancellations/{cancellation}')->group(function () {
            Route::post('/validate', [CancellationController::class, 'validateRequest'])->middleware('permission:orders.cancel_request');
            Route::post('/approve', [CancellationController::class, 'approveByStore'])->middleware('permission:orders.cancel');
            Route::post('/courier-cancel', [CancellationController::class, 'cancelCourierOrder'])->middleware('permission:orders.cancel');
            Route::post('/auto-refund', [CancellationController::class, 'autoRefund'])->middleware(['permission:orders.cancel', 'throttle:10,1']);
            Route::post('/refund-status', [CancellationController::class, 'refundStatus'])->middleware(['permission:orders.cancel', 'throttle:10,1,refund-status']);
            Route::post('/refunded', [CancellationController::class, 'markRefunded'])->middleware('permission:orders.cancel');
            Route::post('/reject', [CancellationController::class, 'reject'])->middleware('permission:orders.cancel_request|orders.cancel');
        });

        // Syarat dan Ketentuan (/terms) dan Kebijakan Privasi (/privacy, D-139): satu izin, satu controller, jenis dari default rute.
        foreach (['terms', 'privacy'] as $type) {
            Route::middleware(['permission:terms.manage', 'throttle:60,1'])->prefix($type)->group(function () use ($type) {
                Route::get('/', [TermsController::class, 'index'])->defaults('type', $type);
                Route::middleware('mfa.enrolled')->group(function () use ($type) {
                    Route::post('/', [TermsController::class, 'store'])->defaults('type', $type);
                    Route::put('/{section}', [TermsController::class, 'update'])->defaults('type', $type);
                    Route::delete('/{section}', [TermsController::class, 'destroy'])->defaults('type', $type);
                    Route::post('/{section}/move', [TermsController::class, 'move'])->defaults('type', $type);
                });
            });
        }

        // D-283: hanya Customer Service dan Super Admin.
        Route::middleware(['permission:chats.manage', 'mfa.enrolled'])->prefix('support-chats')->group(function () {
            Route::get('/', [AdminSupportChatController::class, 'index']);
            Route::get('/unanswered', [AdminSupportChatController::class, 'unanswered']);
            Route::get('/{chat}', [AdminSupportChatController::class, 'show']);
            Route::get('/{chat}/messages', [AdminSupportChatController::class, 'messages']);
            Route::get('/{chat}/templates', [AdminSupportChatController::class, 'templates']);
            Route::get('/{chat}/suggestions', [AdminSupportChatController::class, 'suggestions']);
            Route::get('/{chat}/photos/{message}', [AdminSupportChatController::class, 'photo'])->whereNumber('message');
            Route::middleware('throttle:60,1,support-chat-staff')->group(function () {
                Route::post('/{chat}/reply', [AdminSupportChatController::class, 'reply']);
                Route::post('/{chat}/order', [AdminSupportChatController::class, 'linkOrder']);
                Route::post('/{chat}/order-card', [AdminSupportChatController::class, 'sendOrder']);
                Route::post('/{chat}/product-card', [AdminSupportChatController::class, 'sendProduct']);
                Route::post('/{chat}/refund-form', [AdminSupportChatController::class, 'refundForm']);
                Route::post('/{chat}/refund-decline', [AdminSupportChatController::class, 'declineRefund']);
                Route::post('/{chat}/whatsapp', [AdminSupportChatController::class, 'whatsapp']);
                Route::post('/{chat}/close', [AdminSupportChatController::class, 'close']);
            });
        });

        Route::get('/complaints', [ComplaintController::class, 'index'])->middleware('permission:refunds.view');
        Route::middleware(['permission:refunds.process', 'mfa.enrolled', 'throttle:30,1'])->prefix('complaints')->group(function () {
            Route::post('/', [ComplaintController::class, 'store']);
            Route::post('/{complaint}/open', [ComplaintController::class, 'open']);
            Route::post('/{complaint}/close', [ComplaintController::class, 'close']);
        });
        Route::middleware('permission:refunds.view')->group(function () {
            Route::get('/refunds', [AdminRefundController::class, 'index']);
            Route::get('/refunds/{refund}', [AdminRefundController::class, 'show']);
            Route::get('/refunds/{refund}/evidence/{index}', [AdminRefundController::class, 'evidenceFile'])->whereNumber('index');
            Route::get('/refunds/{refund}/comments', [CommentController::class, 'index']);
            Route::post('/refunds/{refund}/comments', [CommentController::class, 'store'])->middleware(['permission:comments.create', 'mfa.enrolled']);
        });
        Route::middleware('permission:refunds.receive')->group(function () {
            Route::get('/refund-returns', [AdminRefundController::class, 'returns']);
            // Rincian satu barang retur untuk pemeriksa, termasuk foto dan video bukti pelanggan (tanpa kontak, alamat, dan nominal).
            Route::get('/refund-returns/{refund}', [AdminRefundController::class, 'returnShow']);
            Route::get('/refund-returns/{refund}/evidence/{index}', [AdminRefundController::class, 'evidenceFile'])->whereNumber('index');
        });
        Route::middleware('mfa.enrolled')->prefix('refunds/{refund}')->group(function () {
            Route::post('/contacted', [AdminRefundController::class, 'contacted'])->middleware('permission:refunds.process');
            Route::post('/evidence', [AdminRefundController::class, 'evidence'])->middleware('permission:refunds.process');
            Route::post('/choice', [AdminRefundController::class, 'choice'])->middleware('permission:refunds.process');
            Route::post('/refunded', [AdminRefundController::class, 'refunded'])->middleware('permission:refunds.process');
            Route::post('/auto-refund', [AdminRefundController::class, 'autoRefund'])->middleware(['permission:refunds.process', 'throttle:10,1']);
            Route::post('/refund-status', [AdminRefundController::class, 'refundStatus'])->middleware(['permission:refunds.process', 'throttle:10,1,refund-status']);
            Route::post('/cancel', [AdminRefundController::class, 'cancel'])->middleware('permission:refunds.process');
            Route::get('/amounts', [AdminRefundController::class, 'amounts'])->middleware('permission:refunds.decide');
            Route::post('/approve', [AdminRefundController::class, 'approve'])->middleware('permission:refunds.decide');
            // D-239: resi retur dibuat ulang bila gagal atau kedaluwarsa; barang diperiksa Gudang atau Admin Toko.
            Route::post('/waive-goods', [AdminRefundController::class, 'waiveGoods'])->middleware('permission:refunds.decide');
            Route::post('/return-label', [AdminRefundController::class, 'returnLabel'])->middleware(['permission:refunds.decide', 'throttle:10,1']);
            Route::post('/received', [AdminRefundController::class, 'received'])->middleware('permission:refunds.receive');
            Route::post('/reject', [AdminRefundController::class, 'reject'])->middleware('permission:refunds.decide');
        });

        Route::middleware('permission:vouchers.view')->group(function () {
            Route::get('/vouchers', [VoucherController::class, 'index']);
            Route::get('/vouchers/{voucher}/comments', [CommentController::class, 'index']);
            Route::post('/vouchers/{voucher}/comments', [CommentController::class, 'store'])->middleware(['permission:comments.create', 'mfa.enrolled']);
        });

        Route::middleware(['permission:vouchers.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/vouchers', [VoucherController::class, 'store']);
            Route::patch('/vouchers/{voucher}', [VoucherController::class, 'update']);
        });

        Route::middleware('permission:content.view')->group(function () {
            Route::get('/contents', [PromoContentController::class, 'index']);
            Route::get('/gallery-photos', [GalleryPhotoController::class, 'index']);
            Route::get('/contents/{content}/comments', [CommentController::class, 'index']);
            Route::post('/contents/{content}/comments', [CommentController::class, 'store'])->middleware(['permission:comments.create', 'mfa.enrolled']);
        });

        // Berita popup beranda (D-085): semua role admin melihat, Marketing dan Super Admin mengelola.
        Route::get('/news', [NewsItemController::class, 'index'])->middleware('permission:news.view');
        Route::middleware(['permission:news.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/news', [NewsItemController::class, 'store']);
            Route::patch('/news/{item}', [NewsItemController::class, 'update'])->whereUlid('item');
            Route::post('/news/{item}/image', [NewsItemController::class, 'storeImage'])->whereUlid('item')->middleware('throttle:30,1');
            Route::delete('/news/{item}/image', [NewsItemController::class, 'destroyImage'])->whereUlid('item');
            Route::delete('/news/{item}', [NewsItemController::class, 'destroy'])->whereUlid('item');
        });

        // Draf konten AI Marketing (D-062, D-079): semua role admin melihat, Marketing dan Super Admin menyusun, Pemilik dan Super Admin memutuskan.
        Route::get('/marketing-drafts', [MarketingDraftController::class, 'index'])->middleware('permission:marketing_drafts.view');
        Route::get('/marketing-drafts/{draft}/references/{reference}', [MarketingDraftController::class, 'showReference'])->whereUlid(['draft', 'reference'])->middleware('permission:marketing_drafts.view');
        // Produksi video (D-166): tonton preview dan hasil final untuk semua yang boleh melihat draf.
        Route::get('/marketing-drafts/{draft}/video/jobs/{job}/preview', [VideoProductionController::class, 'preview'])->whereUlid(['draft', 'job'])->middleware('permission:marketing_drafts.view');
        Route::get('/marketing-drafts/{draft}/video/final/{kind}', [VideoProductionController::class, 'file'])->whereUlid('draft')->whereIn('kind', ['video', 'cover'])->middleware('permission:marketing_drafts.view');
        Route::get('/marketing-drafts/{draft}/video/assets/{asset}', [VideoProductionController::class, 'showDraftAsset'])->whereUlid(['draft', 'asset'])->middleware('permission:marketing_drafts.view');
        // D-202: buat, ubah, pindah status, dan hapus menerima izin draf atau izin riset tren; controller memeriksa jenis drafnya.
        Route::middleware(['permission:marketing_drafts.manage|marketing_trends.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/marketing-drafts', [MarketingDraftController::class, 'store']);
            Route::patch('/marketing-drafts/{draft}', [MarketingDraftController::class, 'update'])->whereUlid('draft');
            Route::post('/marketing-drafts/{draft}/move', [MarketingDraftController::class, 'move'])->whereUlid('draft');
            Route::delete('/marketing-drafts/{draft}', [MarketingDraftController::class, 'destroy'])->whereUlid('draft');
            Route::post('/marketing-drafts/{draft}/approve-trend', [MarketingDraftController::class, 'approveTrend'])->whereUlid('draft');
        });
        Route::middleware(['permission:marketing_drafts.manage', 'mfa.enrolled'])->group(function () {
            // Foto acuan dan catatan untuk AI pada draf video; keduanya menyusun ulang storyboard di antrean.
            Route::post('/marketing-drafts/{draft}/references', [MarketingDraftController::class, 'storeReference'])->whereUlid('draft');
            Route::delete('/marketing-drafts/{draft}/references/{reference}', [MarketingDraftController::class, 'destroyReference'])->whereUlid(['draft', 'reference']);
            Route::post('/marketing-drafts/{draft}/notes', [MarketingDraftController::class, 'storeNote'])->whereUlid('draft')->middleware('throttle:marketing-ai');
            Route::patch('/marketing-drafts/{draft}/notes/{note}', [MarketingDraftController::class, 'updateNote'])->whereUlid(['draft', 'note'])->middleware('throttle:marketing-ai');
            Route::delete('/marketing-drafts/{draft}/notes/{note}', [MarketingDraftController::class, 'destroyNote'])->whereUlid(['draft', 'note'])->middleware('throttle:marketing-ai');
            Route::post('/marketing-drafts/generate', [MarketingDraftController::class, 'generate'])->middleware('throttle:marketing-ai');
            // Produksi video (D-166): mulai, revisi lewat prompt, setujui hasil (Marketing), batalkan, buat ulang caption.
            Route::post('/marketing-drafts/{draft}/video/start', [VideoProductionController::class, 'start'])->whereUlid('draft');
            // D-210: video draf dibuat di Studio Video; izin Studio (studio.brand/studio.manage) dicek controller.
            Route::post('/marketing-drafts/{draft}/studio', [StudioVideoController::class, 'fromDraft'])->whereUlid('draft');
            Route::post('/marketing-drafts/{draft}/video/revise', [VideoProductionController::class, 'revise'])->whereUlid('draft')->middleware('throttle:marketing-ai');
            Route::post('/marketing-drafts/{draft}/video/approve', [VideoProductionController::class, 'approve'])->whereUlid('draft');
            Route::post('/marketing-drafts/{draft}/video/base', [VideoProductionController::class, 'base'])->whereUlid('draft');
            Route::post('/marketing-drafts/{draft}/video/jobs/{job}/cancel', [VideoProductionController::class, 'cancel'])->whereUlid(['draft', 'job']);
            Route::post('/marketing-drafts/{draft}/video/caption', [VideoProductionController::class, 'caption'])->whereUlid('draft')->middleware('throttle:marketing-ai');
            Route::post('/marketing-drafts/{draft}/video/assets', [VideoProductionController::class, 'storeDraftAsset'])->whereUlid('draft');
            Route::delete('/marketing-drafts/{draft}/video/assets/{asset}', [VideoProductionController::class, 'destroyDraftAsset'])->whereUlid(['draft', 'asset']);
        });
        // Studio Video (D-167): video bebas Pemilik dan Super Admin, produksi lewat antrean pekerja yang sama dengan draf Marketing.
        // D-183: halaman terbuka untuk pembuat (studio.manage) dan penerima bagikan; tiap video dijaga StudioVideoPolicy.
        Route::middleware(['mfa.enrolled'])->prefix('studio-videos')->group(function () {
            Route::get('/', [StudioVideoController::class, 'index']);
            // D-188: izin dicek controller per ruang kerja (Tuffero `studio.manage`, AKC `akc.manage`).
            Route::post('/', [StudioVideoController::class, 'store']);
            Route::get('/share-targets', [StudioVideoController::class, 'shareTargets']);
            Route::get('/shares', [StudioVideoController::class, 'listShares'])->middleware('permission:studio.manage');
            Route::post('/shares', [StudioVideoController::class, 'storeShare']);
            Route::delete('/shares/{share}', [StudioVideoController::class, 'destroyShare'])->whereUlid('share');
            Route::get('/{studio}', [StudioVideoController::class, 'show'])->whereUlid('studio')->can('view', 'studio');
            Route::patch('/{studio}', [StudioVideoController::class, 'update'])->whereUlid('studio')->can('update', 'studio');
            Route::delete('/{studio}', [StudioVideoController::class, 'destroy'])->whereUlid('studio')->can('delete', 'studio');
            Route::post('/{studio}/assets', [StudioVideoController::class, 'storeAsset'])->whereUlid('studio')->can('update', 'studio');
            Route::get('/{studio}/assets/{asset}', [StudioVideoController::class, 'showAsset'])->whereUlid(['studio', 'asset'])->can('view', 'studio');
            Route::delete('/{studio}/assets/{asset}', [StudioVideoController::class, 'destroyAsset'])->whereUlid(['studio', 'asset'])->can('update', 'studio');
            Route::post('/{studio}/video/start', [StudioVideoController::class, 'startStudio'])->whereUlid('studio')->can('update', 'studio');
            Route::post('/{studio}/video/revise', [StudioVideoController::class, 'reviseStudio'])->whereUlid('studio')->can('update', 'studio')->middleware('throttle:marketing-ai');
            Route::post('/{studio}/video/approve', [StudioVideoController::class, 'approveStudio'])->whereUlid('studio')->can('update', 'studio');
            Route::post('/{studio}/video/storyboard/approve', [StudioVideoController::class, 'approveStoryboard'])->whereUlid('studio')->can('update', 'studio');
            Route::post('/{studio}/video/storyboard/audio', [StudioVideoController::class, 'storyboardAudio'])->whereUlid('studio')->can('update', 'studio');
            Route::get('/{studio}/video/jobs/{job}/storyboard/{scene}', [StudioVideoController::class, 'storyboardFrame'])->whereUlid(['studio', 'job'])->whereNumber('scene')->can('view', 'studio');
            Route::post('/{studio}/video/base', [StudioVideoController::class, 'baseStudio'])->whereUlid('studio')->can('update', 'studio');
            Route::post('/{studio}/video/jobs/{job}/cancel', [StudioVideoController::class, 'cancelStudio'])->whereUlid(['studio', 'job'])->can('update', 'studio');
            Route::post('/{studio}/video/caption', [StudioVideoController::class, 'captionStudio'])->whereUlid('studio')->can('update', 'studio')->middleware('throttle:marketing-ai');
            Route::get('/{studio}/video/jobs/{job}/preview', [StudioVideoController::class, 'previewStudio'])->whereUlid(['studio', 'job'])->can('view', 'studio');
            Route::get('/{studio}/video/final/{kind}', [StudioVideoController::class, 'fileStudio'])->whereUlid('studio')->whereIn('kind', ['video', 'cover'])->can('view', 'studio');
            // Link preview tanpa login (5 Des 2026): hanya yang boleh mengubah video membuat, mencabut, dan memakai komentarnya.
            Route::post('/{studio}/links', [StudioVideoController::class, 'storeLink'])->whereUlid('studio')->can('update', 'studio');
            Route::delete('/{studio}/links/{link}', [StudioVideoController::class, 'destroyLink'])->whereUlid(['studio', 'link'])->can('update', 'studio');
            Route::get('/{studio}/link-comments/{comment}/attachment', [StudioVideoController::class, 'showLinkAttachment'])->whereUlid(['studio', 'comment'])->can('view', 'studio');
            Route::post('/{studio}/link-comments/{comment}/use', [StudioVideoController::class, 'useLinkComment'])->whereUlid(['studio', 'comment'])->can('update', 'studio');
        });
        // Alur Kisah Cerita (D-188): Instagram @alurkisahcerita, terpisah dari data Tuffero.
        Route::middleware(['mfa.enrolled'])->prefix('akc')->group(function () {
            Route::get('/stories', [AkcController::class, 'stories'])->middleware('permission:akc.view');
            Route::get('/profile', [AkcController::class, 'profile'])->middleware('permission:akc.view');
            Route::get('/research', [AkcController::class, 'research'])->middleware('permission:akc.view');
            Route::get('/overview', [AkcController::class, 'overview'])->middleware('permission:akc.view');
            Route::get('/captions', [AkcController::class, 'captions'])->middleware('permission:akc.view');
            // Metrik (tahap 5a): lihat Admin AKC, Pemilik, Super Admin; catat Admin AKC dan Super Admin.
            Route::get('/metrics', [AkcMetricController::class, 'index'])->middleware('permission:akc.metrics');
            Route::middleware(['permission:akc.metrics', 'permission:akc.manage'])->group(function () {
                Route::post('/metrics/account', [AkcMetricController::class, 'storeAccount']);
                Route::delete('/metrics/account/{metric}', [AkcMetricController::class, 'destroyAccount'])->whereUlid('metric');
                Route::post('/stories/{story}/metrics', [AkcMetricController::class, 'storeStory'])->whereUlid('story');
                Route::delete('/story-metrics/{metric}', [AkcMetricController::class, 'destroyStory'])->whereUlid('metric');
            });
            Route::post('/stories/{story}/decide', [AkcController::class, 'decide'])->whereUlid('story')->middleware('permission:akc.approve');
            Route::middleware('permission:akc.manage')->group(function () {
                Route::post('/stories', [AkcController::class, 'store']);
                Route::patch('/stories/{story}', [AkcController::class, 'update'])->whereUlid('story');
                Route::post('/stories/{story}/move', [AkcController::class, 'move'])->whereUlid('story');
                Route::delete('/stories/{story}', [AkcController::class, 'destroy'])->whereUlid('story');
                Route::put('/profile', [AkcController::class, 'updateProfile']);
                Route::post('/research', [AkcController::class, 'generateResearch'])->middleware('throttle:marketing-ai');
                Route::delete('/research/{research}', [AkcController::class, 'destroyResearch'])->whereUlid('research');
                Route::post('/captions', [AkcController::class, 'generateCaptions'])->middleware('throttle:marketing-ai');
                Route::post('/captions/{caption}/apply', [AkcController::class, 'applyCaption'])->whereUlid('caption');
                Route::delete('/captions/{caption}', [AkcController::class, 'destroyCaption'])->whereUlid('caption');
            });
        });
        // Generator Caption (tim marketing menulis isi video atau prompt, AI membalas tiga variasi caption untuk disalin).
        Route::get('/caption-generations', [CaptionGeneratorController::class, 'index'])->middleware('permission:marketing_drafts.manage');
        Route::middleware(['permission:marketing_drafts.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/caption-generations', [CaptionGeneratorController::class, 'store'])->middleware('throttle:marketing-ai');
            Route::delete('/caption-generations/{generation}', [CaptionGeneratorController::class, 'destroy'])->whereUlid('generation');
        });
        // Generator Skrip VO (Tuffero dan King Abdi): naskah untuk disalin, tanpa persetujuan. Pembuatan dan revisi AI lewat antrean.
        Route::get('/vo-scripts', [VoScriptController::class, 'index'])->middleware('permission:marketing_drafts.manage');
        Route::get('/vo-scripts/{generation}', [VoScriptController::class, 'show'])->whereUlid('generation')->middleware('permission:marketing_drafts.manage');
        Route::middleware(['permission:marketing_drafts.manage', 'mfa.enrolled'])->group(function () {
            Route::middleware('throttle:marketing-ai')->group(function () {
                Route::post('/vo-scripts', [VoScriptController::class, 'store']);
                Route::post('/vo-scripts/{generation}/retry', [VoScriptController::class, 'retry'])->whereUlid('generation');
                Route::post('/vo-scripts/{generation}/revisions', [VoScriptController::class, 'revise'])->whereUlid('generation');
                Route::post('/vo-scripts/{generation}/revisions/{revision}/retry', [VoScriptController::class, 'retryRevision'])->whereUlid('generation')->whereNumber('revision');
            });
            Route::post('/vo-scripts/{generation}/restore', [VoScriptController::class, 'restore'])->whereUlid('generation');
            Route::patch('/vo-scripts/{generation}', [VoScriptController::class, 'update'])->whereUlid('generation');
            Route::delete('/vo-scripts/{generation}', [VoScriptController::class, 'destroy'])->whereUlid('generation');
        });
        // Data pelajaran AI Skrip VO: dilihat Marketing, dikelola Pemilik, Admin Toko, dan Super Admin. Tanpa hapus.
        Route::get('/vo-knowledge', [VoKnowledgeController::class, 'index'])->middleware('permission:marketing_drafts.manage|vo_knowledge.manage');
        Route::middleware(['permission:vo_knowledge.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/vo-knowledge', [VoKnowledgeController::class, 'store']);
            Route::patch('/vo-knowledge/{item}', [VoKnowledgeController::class, 'update'])->whereUlid('item');
        });

        // Analisis konten pribadi (rapat 14 Nov 2026 poin 28): metrik harian konten tayang, diisi manual. Lihat seperti draf, kelola seperti draf.
        Route::get('/marketing-metrics/overview', [MarketingDraftMetricController::class, 'overview'])->middleware('permission:marketing_drafts.view');
        Route::get('/marketing-metrics/top', [MarketingDraftMetricController::class, 'top'])->middleware('permission:marketing_drafts.view');
        Route::get('/social-videos', [SocialConnectionController::class, 'videos'])->middleware('permission:marketing_drafts.view');
        Route::get('/marketing-drafts/{draft}/metrics', [MarketingDraftMetricController::class, 'index'])->whereUlid('draft')->middleware('permission:marketing_drafts.view');
        Route::middleware(['permission:content_metrics.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/marketing-drafts/{draft}/metrics', [MarketingDraftMetricController::class, 'store'])->whereUlid('draft');
            Route::patch('/marketing-drafts/{draft}/metrics/{metric}', [MarketingDraftMetricController::class, 'update'])->whereUlid(['draft', 'metric'])->scopeBindings();
            Route::delete('/marketing-drafts/{draft}/metrics/{metric}', [MarketingDraftMetricController::class, 'destroy'])->whereUlid(['draft', 'metric'])->scopeBindings();
        });
        // Performa akun media sosial (D-151 tahap 1): angka akun diisi manual. Lihat seperti draf, catat dengan izin sendiri.
        Route::get('/social-metrics/overview', [SocialMetricController::class, 'overview'])->middleware('permission:marketing_drafts.view');
        // Koneksi API resmi Instagram dan TikTok (OQ-31, D-216): hanya Super Admin dengan MFA. connect dan callback adalah navigasi halaman penuh.
        Route::middleware(['permission:settings.manage', 'mfa.enrolled', 'throttle:20,1'])->prefix('social-connections')->controller(SocialConnectionController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('/{platform}/connect', 'connect')->whereIn('platform', SocialConnectionService::PLATFORMS);
            Route::get('/{platform}/callback', 'callback')->whereIn('platform', SocialConnectionService::PLATFORMS);
            Route::delete('/{platform}', 'destroy')->whereIn('platform', SocialConnectionService::PLATFORMS);
        });
        Route::middleware(['permission:social_metrics.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/social-metrics', [SocialMetricController::class, 'store']);
            Route::patch('/social-metrics/{metric}', [SocialMetricController::class, 'update'])->whereUlid('metric');
            Route::delete('/social-metrics/{metric}', [SocialMetricController::class, 'destroy'])->whereUlid('metric');
            Route::delete('/social-metrics', [SocialMetricController::class, 'destroyTestData']);
            Route::put('/social-audience', [SocialMetricController::class, 'saveAudience']);
            Route::delete('/social-audience/{snapshot}', [SocialMetricController::class, 'destroyAudience'])->whereUlid('snapshot');
        });
        Route::post('/marketing-drafts/{draft}/decide', [MarketingDraftController::class, 'decide'])->whereUlid('draft')->middleware(['permission:marketing_drafts.approve', 'mfa.enrolled']);

        Route::middleware(['permission:content.manage', 'mfa.enrolled'])->group(function () {
            Route::post('/contents', [PromoContentController::class, 'store']);
            Route::patch('/contents/{content}', [PromoContentController::class, 'update']);
            Route::post('/contents/{content}/image', [PromoContentController::class, 'storeImage']);
            Route::post('/contents/{content}/thumbnail', [PromoContentController::class, 'refreshThumbnail'])->middleware('throttle:10,1');
            Route::delete('/contents/{content}', [PromoContentController::class, 'destroy']);
            Route::post('/gallery-photos', [GalleryPhotoController::class, 'store'])->middleware('throttle:30,1');
            Route::patch('/gallery-photos/{photo}', [GalleryPhotoController::class, 'update']);
            Route::post('/gallery-photos/{photo}/image', [GalleryPhotoController::class, 'storeImage'])->middleware('throttle:30,1');
            Route::delete('/gallery-photos/{photo}', [GalleryPhotoController::class, 'destroy']);
        });
    });
});
