<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SecurityMonitor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class Admin
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /* @var User $user */
        $user = Auth::user();

        if ($user) {
            if ($user->isAdmin()) {
                return $next($request);
            }

            if (Cache::add('security-admin-denied:'.$user->id, true, 60)) {
                app(SecurityMonitor::class)->record($request, 'permission_denied', 'denied', 'warning');
            }
            abort(403, 'Forbidden');
        }

        if ($request->isMethod('GET') && ! $request->expectsJson() && ! $request->ajax()) {
            session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('login');
    }
}
