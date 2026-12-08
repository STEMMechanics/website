<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireFreshSecurityMfa;
use App\Models\SecurityEvent;
use App\Services\SecurityEventViews;
use App\Services\SecurityMonitor;
use App\Support\ListPageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class SecurityEventsController extends Controller
{
    public function index(Request $request, SecurityEventViews $views): View
    {
        $viewer = $views->viewer($request);
        $events = SecurityEvent::query()
            ->when($viewer !== null, fn ($query) => $query->withExists([
                'viewers as seen_by_viewer' => fn ($viewers) => $viewers->whereKey($viewer?->getKey()),
            ]))
            ->when($request->boolean('unreviewed'), fn ($query) => $query->whereNull('reviewed_at'))
            ->when(in_array($request->input('severity'), ['info', 'warning', 'high'], true),
                fn ($query) => $query->where('severity', $request->input('severity')))
            ->when(in_array($request->input('kind'), array_keys(SecurityEvent::LABELS), true),
                fn ($query) => $query->where('kind', $request->input('kind')))
            ->latest()->orderByDesc('id')->paginate(ListPageSize::resolve())->withQueryString();

        return view('admin.server.security', ['events' => $events, 'event' => null, 'showUnseen' => $viewer !== null]);
    }

    public function show(Request $request, SecurityEvent $event, SecurityEventViews $views): Response
    {
        $views->recordDetailView($request, $event);

        return response()->view('admin.server.security', ['events' => null, 'event' => $event])
            ->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, SecurityEvent $event): RedirectResponse
    {
        abort_if($request->attributes->has('view_as.admin'), 403);
        SecurityEvent::query()->whereKey($event->getKey())->whereNull('reviewed_at')->update([
            'reviewed_at' => now(), 'reviewed_by' => $request->user()?->getAuthIdentifier(),
        ]);

        return redirect()->route('admin.server.security.show', $event);
    }

    public function release(Request $request, SecurityEvent $event, SecurityMonitor $security): Response
    {
        abort_unless($event->isBlocked(), 409, 'This cooldown is no longer active.');
        $challenge = RequireFreshSecurityMfa::challenge($request, route('admin.server.security.show', $event, absolute: false), always: true);
        if ($challenge !== null) {
            return $challenge;
        }
        abort_unless($security->release($request, $event), 409, 'This cooldown is no longer active.');

        return redirect()->route('admin.server.security.show', $event)
            ->with('message', 'Cooldown lifted. Normal sign-in checks still apply.');
    }
}
