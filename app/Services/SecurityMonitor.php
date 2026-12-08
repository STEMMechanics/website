<?php

namespace App\Services;

use App\Jobs\SendEmail;
use App\Mail\WebsiteSecurityAlert;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SecurityMonitor
{
    private const WINDOW = 120;

    private const LIMIT = 5;

    private const COOLDOWN = 120;

    public function record(Request $request, string $kind, string $outcome, string $severity = 'info', ?User $subject = null, ?int $count = null): ?SecurityEvent
    {
        try {
            $event = SecurityEvent::create([
                'kind' => $kind, 'outcome' => $outcome, 'severity' => $severity,
                'actor_id' => $request->user()?->getAuthIdentifier(),
                'subject_id' => $subject?->getKey(),
                'route' => $request->route()?->getName(),
                'record_count' => $count,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if ($severity === 'high') {
            $this->notify($event);
        }

        return $event;
    }

    public function blockKey(Request $request, string $identity, string $scope): string
    {
        return hash_hmac('sha256', $scope.'|'.mb_strtolower(trim($identity)).'|'.$request->ip(), (string) config('app.key'));
    }

    public function cooldown(Request $request, string $identity, string $scope): ?Response
    {
        $key = $this->blockKey($request, $identity, $scope);
        $block = SecurityEvent::query()->where('block_key', $key)->whereNull('released_at')
            ->where('blocked_until', '>', now())->latest()->first();
        if (! $block) {
            return null;
        }

        $expires = $block->blocked_until;
        if ($expires === null) {
            return null;
        }

        return response('Too many failed attempts. Try again shortly.', 429)
            ->header('Retry-After', (string) max(1, $expires->timestamp - now()->timestamp));
    }

    public function failure(Request $request, string $identity, string $scope, string $kind, ?User $subject): void
    {
        $key = $this->blockKey($request, $identity, $scope);
        $attempts = RateLimiter::hit('security-failure:'.$key, self::WINDOW);
        // Keep detailed initial failures, not an unbounded log entry for every retry.
        if ($attempts <= self::LIMIT) {
            $this->record($request, $kind, 'denied', 'warning', $subject);
        }
        if ($attempts < self::LIMIT || ! Cache::add('security-block-created:'.$key, true, self::COOLDOWN)) {
            return;
        }

        try {
            $notify = $subject?->isAdmin() === true;
            $event = SecurityEvent::create([
                'kind' => $scope === 'verify' ? 'verification_cooldown' : 'login_cooldown',
                'outcome' => 'blocked', 'severity' => $notify ? 'high' : 'warning',
                'actor_id' => $request->user()?->getAuthIdentifier(), 'subject_id' => $subject?->getKey(),
                'route' => $request->route()?->getName(), 'block_key' => $key,
                'blocked_until' => now()->addSeconds(self::COOLDOWN),
            ]);
            if ($notify) {
                $this->notify($event);
            }
        } catch (Throwable $exception) {
            Cache::forget('security-block-created:'.$key);
            report($exception);
        }
    }

    public function adminLogin(Request $request, User $user, bool $knownDevice): void
    {
        $failures = SecurityEvent::query()->where('subject_id', $user->getKey())
            ->whereIn('kind', ['password_failed', 'mfa_failed'])
            ->where('created_at', '>=', now()->subMinutes(10))->count();
        $this->record($request, $failures >= 3 ? 'admin_login_after_failures' : 'admin_login',
            'allowed', $failures >= 3 ? 'high' : 'info', $user);
        if (! $knownDevice) {
            $this->record($request, 'admin_new_device', 'allowed', 'warning', $user);
        }
    }

    public function release(Request $request, SecurityEvent $event): bool
    {
        if (! in_array($event->kind, ['login_cooldown', 'verification_cooldown'], true)
            || ! $event->isBlocked() || ! is_string($event->block_key)) {
            return false;
        }
        $released = SecurityEvent::query()->whereKey($event->getKey())->whereNull('released_at')
            ->where('blocked_until', '>', now())->update([
                'released_at' => now(), 'released_by' => $request->user()?->getAuthIdentifier(),
            ]);
        if ($released !== 1) {
            return false;
        }

        RateLimiter::clear('security-failure:'.$event->block_key);
        Cache::forget('security-block-created:'.$event->block_key);
        $this->record($request, 'cooldown_released', 'allowed');

        return true;
    }

    public function notify(SecurityEvent $event): void
    {
        try {
            $recipients = app(AdminRecipientService::class)->emails(dashboardOnly: true);
            if ($recipients === []) {
                return;
            }
            $scope = $event->subject_id ?? $event->actor_id ?? 'site';
            if (! Cache::add('security-alert:'.$event->kind.':'.$scope, true, 900)) {
                return;
            }
            foreach ($recipients as $email) {
                SendEmail::dispatch($email, new WebsiteSecurityAlert(
                    (string) $event->getKey(), $event->label(), $event->blocked_until !== null
                ))->afterCommit();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
