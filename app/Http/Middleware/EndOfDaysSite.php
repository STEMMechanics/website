<?php

namespace App\Http\Middleware;

use App\Support\EndOfDays;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EndOfDaysSite
{
    public function handle(Request $request, Closure $next): Response
    {
        // Existing machine endpoints keep their own authentication and responses.
        if ($request->routeIs('webhook.square', 'webhook.smsflow', 'security.csp-report') || ! EndOfDays::enabled()) {
            return $next($request);
        }

        $user = $request->user();
        if ($user && ! $user->isAdmin() && ! $request->attributes->has('view_as.admin')) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $read = $request->isMethod('GET') || $request->isMethod('HEAD');
        if ($request->routeIs('index')) {
            return response()->view('end-of-days.home');
        }

        if ($read && preg_match('/^(?:cairns-minecraft|cairnsminecraft|stemcraft)/', $request->decodedPath()) === 1) {
            // Temporary so switching the site back on restores its original URLs.
            return redirect('/minecraft');
        }

        if ($request->routeIs('minecraft.archive', 'login', 'login.store', 'logout', 'logout.show', 'view-as.exit')) {
            return $next($request);
        }

        // Already-issued links remain usable but public discovery and new checkouts do not.
        if ($request->routeIs(
            'tickets.*', 'invoice.magic', 'invoice.magic.*', 'invoice.receipt.pdf', 'invoice.public.*',
            'quote.magic.*', 'sponsor.manage.*', 'sponsor.invoice-request.complete',
            'shop.order.tracking*', 'unsubscribe', 'workshop-interest-reminders.unsubscribe',
        )) {
            return $next($request);
        }

        // Let the route's own admin middleware handle sign-in, authorisation and MFA.
        if (in_array('admin', $request->route()?->gatherMiddleware() ?? [], true)
            || ($user?->isAdmin() && ! $request->attributes->has('view_as.admin'))) {
            return $next($request);
        }

        if ($read && ! $request->expectsJson() && ! $request->is('downloads/*', 'livewire-*/*')) {
            return redirect('/');
        }

        abort(404);
    }
}
