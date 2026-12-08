<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SecurityMonitor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireFreshSecurityMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() instanceof User && $request->user()->isAdmin()) {
            $challenge = self::challenge($request);
            if ($challenge !== null) {
                return $challenge;
            }
        }

        return $next($request);
    }

    public static function challenge(Request $request, ?string $returnTo = null, bool $always = false): ?Response
    {
        if (! $always && ! config('security.sensitive_action_mfa')) {
            return null;
        }

        $user = $request->user();
        abort_unless($user instanceof User && $user->isAdmin() && ! $request->attributes->has('view_as.admin'), 403);

        $proof = $request->session()->get('privileged_mfa', []);
        if (RequirePrivilegedMfa::hasSessionConfirmation($request, $user)
            && is_array($proof) && ($proof['confirmed_at'] ?? 0) > now()->subMinutes(5)->timestamp) {
            return null;
        }

        app(SecurityMonitor::class)->record($request, 'step_up_required', 'denied', 'warning');
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Fresh two-factor verification is required.', 'verification_url' => route('security.mfa.show')], 403);
        }

        // Only resume safe GET requests; never store or replay the body of a write.
        $request->session()->put('security_mfa_return', $returnTo ?? (
            $request->isMethod('GET') ? $request->getRequestUri() : route('admin.dashboard', absolute: false)
        ));

        return redirect()->route('security.mfa.show')->with('security_step_up', true);
    }
}
