<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:30,1` bawaan Laravel memakai satu kunci per pengguna (atau per IP untuk tamu) untuk SEMUA rute,
 * sehingga batas 6/menit di satu rute ikut terpakai oleh rute lain dan admin yang berpindah halaman cepat kena 429.
 * Di sini kuncinya ditambah method dan URI rute, jadi setiap rute punya kuota sendiri. Limiter bernama
 * (throttle:login, dll.) tidak lewat sini dan tidak berubah.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();

        return sha1(parent::resolveRequestSignature($request).'|'.$request->method().'|'.($route?->uri() ?? ''));
    }
}
