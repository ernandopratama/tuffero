<?php

namespace App\Http\Middleware;

use App\Support\SessionArea;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Symfony\Component\HttpFoundation\Cookie;

/** D-207: token CSRF admin di cookie sendiri, supaya tidak ditimpa token sesi toko di browser yang sama. */
class PreventAreaRequestForgery extends PreventRequestForgery
{
    public const ADMIN_COOKIE = 'XSRF-TOKEN-ADMIN';

    protected function newCookie($request, $config)
    {
        $cookie = parent::newCookie($request, $config);

        return SessionArea::isAdmin($request)
            ? new Cookie(self::ADMIN_COOKIE, $cookie->getValue(), $cookie->getExpiresTime(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(), false, false, $cookie->getSameSite(), $cookie->isPartitioned())
            : $cookie;
    }
}
