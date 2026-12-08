<x-layout>
    <x-mast>Website Security</x-mast>
    <section class="mx-auto max-w-6xl space-y-5 px-4 py-6">
        <nav class="flex gap-4" aria-label="Audit pages">
            <a class="link" href="{{ route('admin.server.audit') }}">Audit Log</a>
            <a class="link" aria-current="page" href="{{ route('admin.server.security.index') }}">Security</a>
        </nav>
        @if($event)
            <a class="link" href="{{ route('admin.server.security.index') }}">All security events</a>
            <div class="space-y-3 rounded border p-4">
                <h2 class="text-lg font-semibold">{{ $event->label() }}</h2>
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                    <dt>Time</dt><dd>{{ $event->created_at->format('j M Y, g:i:s a T') }}</dd>
                    <dt>Outcome</dt><dd>{{ ucfirst($event->outcome) }}</dd>
                    <dt>Priority</dt><dd>{{ ucfirst($event->severity) }}</dd>
                    <dt>Account ID</dt><dd>{{ $event->actor_id ?? 'Not signed in' }}</dd>
                    @if($event->subject_id && $event->subject_id !== $event->actor_id)
                        <dt>Affected account ID</dt><dd>{{ $event->subject_id }}</dd>
                    @endif
                    <dt>Action</dt><dd>{{ $event->route ?? 'Not recorded' }}</dd>
                    @if($event->record_count !== null)
                        <dt>Records</dt><dd>{{ number_format($event->record_count) }}</dd>
                    @endif
                    @if($event->blocked_until)
                        <dt>Cooldown</dt><dd>{{ $event->released_at ? 'Lifted' : ($event->isBlocked() ? 'Active until '.$event->blocked_until->format('g:i:s a T') : 'Expired') }}</dd>
                    @endif
                    <dt>Review</dt><dd>{{ $event->reviewed_at ? 'Reviewed '.$event->reviewed_at->format('j M Y, g:i a T') : 'Not reviewed' }}</dd>
                </dl>
                <div class="flex flex-wrap gap-3">
                    @if(!$event->reviewed_at)
                        <form method="POST" action="{{ route('admin.server.security.review', $event) }}">
                            @csrf
                            <x-ui.button type="submit" color="outline">Mark reviewed</x-ui.button>
                        </form>
                    @endif
                    @if($event->isBlocked())
                        <form method="POST" action="{{ route('admin.server.security.release', $event) }}">
                            @csrf
                            <x-ui.button type="submit" color="outline">Lift cooldown</x-ui.button>
                        </form>
                    @endif
                </div>
            </div>
        @else
            <p class="text-sm">Review unusual sign-ins, blocked attempts and sensitive downloads. A served download is not proof that it was saved or stolen.</p>
            <form method="GET" class="flex flex-wrap items-end gap-4">
                <label>Priority
                    <select name="severity">
                        <option value="">All</option>
                        @foreach(['high', 'warning', 'info'] as $severity)
                            <option value="{{ $severity }}" @selected(request('severity') === $severity)>{{ ucfirst($severity) }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Event
                    <select name="kind">
                        <option value="">All</option>
                        @foreach(\App\Models\SecurityEvent::LABELS as $kind => $label)
                            <option value="{{ $kind }}" @selected(request('kind') === $kind)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label><input type="checkbox" name="unreviewed" value="1" @checked(request()->boolean('unreviewed'))> Unreviewed only</label>
                <x-ui.button type="submit" color="outline">Filter</x-ui.button>
            </form>
            <ul class="divide-y rounded border">
                @forelse($events as $row)
                    <li class="flex flex-wrap items-center justify-between gap-2 p-3">
                        <a class="link" href="{{ route('admin.server.security.show', $row) }}">{{ $row->label() }}</a>
                        <span class="text-sm">{{ ucfirst($row->severity) }} · {{ ucfirst($row->outcome) }} · {{ $row->created_at->format('j M Y, g:i a T') }}{{ $row->reviewed_at ? ' · Reviewed' : '' }}</span>
                    </li>
                @empty
                    <li class="p-3">No security events match these filters.</li>
                @endforelse
            </ul>
            {{ $events->links() }}
        @endif
    </section>
</x-layout>
