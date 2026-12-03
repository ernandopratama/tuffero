<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ThrottlePerRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_throttled_route_has_its_own_quota(): void
    {
        Route::get('/_throttle/a', fn () => 'a')->middleware('throttle:1,1');
        Route::get('/_throttle/b', fn () => 'b')->middleware('throttle:1,1');

        $this->get('/_throttle/a')->assertOk();
        // Dulu kuota dipakai bersama semua rute, jadi rute kedua langsung 429.
        $this->get('/_throttle/b')->assertOk();
        $this->get('/_throttle/a')->assertStatus(429);
    }
}
