<?php

namespace App\Http\Middleware;

use App\Services\SecurityMonitor;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ObserveSecurityDownloads
{
    public function handle(Request $request, Closure $next, string $kind = 'sensitive_download'): Response
    {
        try {
            $response = $next($request);
        } catch (AuthorizationException $exception) {
            app(SecurityMonitor::class)->record($request, 'permission_denied', 'denied', 'warning');

            throw $exception;
        }
        if (! $request->isMethod('HEAD') && $response->isSuccessful()
            && ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse
                || $response->headers->has('Content-Disposition'))) {
            $count = $request->attributes->get('security_export_count');
            app(SecurityMonitor::class)->record($request, $kind, 'served',
                $kind === 'database_export' ? 'high' : 'info', count: is_int($count) ? $count : null);
        }

        return $response;
    }
}
