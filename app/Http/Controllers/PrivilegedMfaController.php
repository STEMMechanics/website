<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequirePrivilegedMfa;
use App\Models\User;
use App\Services\SecurityMonitor;
use App\Support\SafeRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PrivilegedMfaController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if (! $request->user()?->tfa_secret) {
            return redirect()->route('account.show');
        }

        return view('auth.privileged-mfa');
    }

    public function verify(Request $request, SecurityMonitor $security): Response
    {
        $data = $request->validate(['code' => 'required|string|max:100']);
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAdmin() && $user->tfa_secret && ! $request->attributes->has('view_as.admin'), 403);
        $cooldown = $security->cooldown($request, (string) $user->getKey(), 'verify');
        if ($cooldown !== null) {
            return $cooldown;
        }
        $code = trim($data['code']);
        $valid = preg_match('/\A[0-9]{6}\z/', $code)
            ? AccountController::verifyTfaCode((string) $user->tfa_secret, $code)
                && Cache::add('mfa-used:'.hash('sha256', $user->id.'|'.$code), true, 300)
            : $user->verifyBackupCode($code);
        if (! $valid) {
            $security->failure($request, (string) $user->getKey(), 'verify', 'mfa_failed', $user);

            return back()->withErrors(['code' => 'The verification code is not valid.']);
        }
        $request->session()->regenerate();
        RequirePrivilegedMfa::confirm($request, $user);

        $returnTo = $request->session()->pull('security_mfa_return');
        if (is_string($returnTo) && SafeRedirect::allows($returnTo)) {
            return redirect($returnTo)->with('message', 'Verified. If your action did not run, retry it now.');
        }

        return redirect()->route('admin.dashboard');
    }
}
