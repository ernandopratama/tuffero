<?php

namespace App\Http\Middleware;

use App\Support\SessionArea;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** D-207: pilih cookie sesi menurut area. Middleware global, jadi pasti berjalan sebelum StartSession. */
class UseAreaSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $name = config(SessionArea::isAdmin($request) ? 'session.admin_cookie' : 'session.store_cookie');
        config(['session.cookie' => $name]);
        // Driver sesi bisa sudah dibuat dengan nama lama (tes, worker panjang), jadi namanya ikut diganti.
        app('session')->driver()->setName($name);

        return $next($request);
    }
}
