<?php

namespace App\Http\Middleware;

use App\Support\EndOfDays;
use Closure;
use Illuminate\Http\RedirectResponse;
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

        if ($request->routeIs('end-of-days.portfolio', 'end-of-days.portfolio-legacy', 'minecraft.archive', 'login', 'login.store', 'logout', 'logout.show', 'view-as.exit')) {
            return $next($request);
        }

        if (self::isRetainedRoute($request) || self::hasAdminAccess($request)) {
            return $next($request);
        }

        if (self::isPublicPageVisit($request)) {
            return redirect('/');
        }

        abort(404);
    }

    /**
     * Laravel can raise a missing model before the web middleware reaches the mode gate.
     * Use the same public-visibility policy without rewriting errors from retained routes.
     */
    public static function redirectMissingPublicModel(Request $request): ?RedirectResponse
    {
        if (! self::isPublicPageVisit($request) || self::isRetainedRoute($request)
            || self::hasAdminAccess($request) || ! EndOfDays::enabled()) {
            return null;
        }

        return redirect('/')->header('Cache-Control', 'private, no-store');
    }

    private static function isPublicPageVisit(Request $request): bool
    {
        return ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && ! $request->expectsJson()
            && ! $request->is('downloads/*', 'minecraft/downloads/*', 'livewire-*/*');
    }

    private static function isRetainedRoute(Request $request): bool
    {
        // Already-issued links remain usable but public discovery and new checkouts do not.
        return $request->routeIs(
            'minecraft.archive.download', 'tickets.*', 'invoice.magic', 'invoice.magic.*', 'invoice.receipt.pdf', 'invoice.public.*',
            'quote.magic.*', 'sponsor.manage.*', 'sponsor.invoice-request.complete',
            'shop.order.tracking*', 'unsubscribe', 'workshop-interest-reminders.unsubscribe',
        );
    }

    private static function hasAdminAccess(Request $request): bool
    {
        // Let the route's own admin middleware handle sign-in, authorisation and MFA.
        return in_array('admin', $request->route()?->gatherMiddleware() ?? [], true)
            || ($request->user()?->isAdmin() && ! $request->attributes->has('view_as.admin'));
    }
}
