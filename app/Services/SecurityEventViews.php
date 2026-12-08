<?php

namespace App\Services;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SecurityEventViews
{
    public function viewer(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User && $user->isAdmin() && ! $request->attributes->has('view_as.admin')
            ? $user : null;
    }

    public function unseenCount(Request $request): int
    {
        $user = $this->viewer($request);
        if ($user === null) {
            return 0;
        }

        $key = 'security-unseen:'.$user->getKey();
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, SecurityEvent::query()
                ->where('severity', 'high')
                ->whereDoesntHave('viewers', fn ($query) => $query->whereKey($user->getKey()))
                ->count());
        }

        return (int) $request->attributes->get($key);
    }

    public function recordDetailView(Request $request, SecurityEvent $event): void
    {
        // Only a view receipt changes here, never review, cooldown or alert state.
        // Skip previews and HEAD requests so they cannot clear someone's badge.
        if ($event->severity !== 'high' || ! $request->isMethod('GET')
            || ($request->headers->has('Sec-Fetch-Mode') && $request->header('Sec-Fetch-Mode') !== 'navigate')
            || str_contains(strtolower($request->header('Sec-Purpose', '').' '.$request->header('Purpose', '')), 'prefetch')) {
            return;
        }

        $user = $this->viewer($request);
        if ($user !== null) {
            DB::table('security_event_views')->insertOrIgnore([
                'user_id' => $user->getKey(), 'security_event_id' => $event->getKey(),
            ]);
        }
    }
}
