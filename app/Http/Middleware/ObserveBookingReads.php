<?php

namespace App\Http\Middleware;

use App\Services\SecurityMonitor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ObserveBookingReads
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $id = $request->user()?->getAuthIdentifier();
        if ($id !== null && $request->isMethod('GET') && $response->isSuccessful()) {
            $key = 'security-booking-reads:'.$id;
            $count = RateLimiter::hit($key, 60);
            if ($count >= 30 && Cache::add($key.':observed', true, 900)) {
                app(SecurityMonitor::class)->record($request, 'rapid_booking_reads', 'observed', 'warning', count: $count);
            }
        }

        return $response;
    }
}
