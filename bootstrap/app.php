<?php

use App\Http\Middleware\BlockIp;
use App\Http\Middleware\BlockWhileImpersonating;
use App\Http\Middleware\EnforceSessionLimits;
use App\Http\Middleware\EnsureAdminAccess;
use App\Http\Middleware\EnsureMfaEnrolled;
use App\Http\Middleware\EnsureOrdersOpen;
use App\Http\Middleware\EnsureSiteUnlocked;
use App\Http\Middleware\EnsureStaff;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HermesToken;
use App\Http\Middleware\HideAdminFromCustomers;
use App\Http\Middleware\KeepStaffOutOfStoreSession;
use App\Http\Middleware\PreventAreaRequestForgery;
use App\Http\Middleware\RedirectForStoreAccount;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\SetStoreContext;
use App\Http\Middleware\ThrottlePerRoute;
use App\Http\Middleware\UseAreaSession;
use App\Services\SiteLock;
use App\Services\VisitorTracker;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeadersMiddleware::class);
        $middleware->append(EnsureSiteUnlocked::class);
        // Rute bernama "login" tidak ada (login adalah halaman SPA/toko). Tanpa ini, permintaan /api tanpa header Accept JSON berakhir 500, bukan 401.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');
        // Laravel mengurutkan throttle di depan middleware yang tidak terdaftar; token Hermes harus diperiksa lebih dulu agar permintaan tanpa token tidak memakai kuota.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: HermesToken::class);
        // Gerbang staf harus mendahului binding model, supaya pelanggan tidak bisa membedakan data ada (403) dan tidak ada (404).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureStaff::class);
        // D-205: batas login per role (tidak aktif dan maksimal sejak login); berjalan setelah sesi dan CSRF di grup web.
        // D-207: sesi admin dan toko terpisah. Nama cookie dipilih sebelum StartSession; staf tidak pernah aktif di sesi toko.
        // Global, bukan di grup web: urutan prioritas Laravel bisa menarik StartSession ke depan middleware grup (rute /api).
        $middleware->append(UseAreaSession::class);
        // Sebelum auth: di rute /api urutan prioritas menarik auth ke depan middleware grup web.
        $middleware->appendToPriorityList(StartSession::class, KeepStaffOutOfStoreSession::class);
        $middleware->web(
            append: [KeepStaffOutOfStoreSession::class, EnforceSessionLimits::class],
            replace: [PreventRequestForgery::class => PreventAreaRequestForgery::class],
        );
        $middleware->alias([
            'throttle' => ThrottlePerRoute::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'active' => EnsureUserIsActive::class,
            'staff' => EnsureStaff::class,
            'mfa.enrolled' => EnsureMfaEnrolled::class,
            'store.account' => RedirectForStoreAccount::class,
            'admin.area' => HideAdminFromCustomers::class,
            'ip.block' => BlockIp::class,
            'orders.open' => EnsureOrdersOpen::class,
            'admin.access' => EnsureAdminAccess::class,
            'impersonation.guard' => BlockWhileImpersonating::class,
        ]);
        // Pilihan bahasa ditulis JavaScript toko; nilainya tetap diperiksa SetStoreContext.
        // Gerbang situs berjalan global, sebelum EncryptCookies: cookie aksesnya tidak dienkripsi, keasliannya dari tanda tangan HMAC.
        $middleware->encryptCookies(except: [SetStoreContext::COOKIE, SiteLock::COOKIE]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
        // D-184: batas akses yang terlewati dicatat (IP, 14 hari) untuk halaman Pengunjung; tampilan 429 tetap bawaan.
        $exceptions->renderable(function (ThrottleRequestsException $e, Request $request) {
            try {
                app(VisitorTracker::class)->rateLimited($request);
            } catch (Throwable $error) {
                report($error);
            }

            return null;
        });
        $exceptions->renderable(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => 'Unauthenticated.', 'errors' => []], 401);
            }
        });
        $exceptions->renderable(function (AuthorizationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => 'This action is unauthorized.', 'errors' => []], 403);
            }
        });
        $exceptions->renderable(function (UnauthorizedException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => 'User does not have the right roles or permissions.', 'errors' => []], 403);
            }
        });
    })->create();
