<x-layout>
    <x-admin.server.audit-mast :event="$event" />

    <x-container>
        @if($event)
            <div class="my-4 rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                <h2 class="mb-3 text-lg font-bold">Event details</h2>
                @php
                    $fields = [
                        'Time' => $event->created_at->format('M j, Y g:i:s a T'),
                        'Outcome' => ucfirst($event->outcome),
                        'Account ID' => $event->actor_id ?? 'Not signed in',
                        'Action' => $event->route ?? 'Not recorded',
                        'Review' => $event->reviewed_at ? 'Reviewed '.$event->reviewed_at->format('M j, Y g:i a T') : 'Not reviewed',
                    ];
                    if ($event->subject_id && $event->subject_id !== $event->actor_id) {
                        $fields['Affected account ID'] = $event->subject_id;
                    }
                    if ($event->record_count !== null) {
                        $fields['Records'] = number_format($event->record_count);
                    }
                    if ($event->blocked_until) {
                        $fields['Cooldown'] = $event->released_at ? 'Lifted' : ($event->isBlocked() ? 'Active until '.$event->blocked_until->format('g:i:s a T') : 'Expired');
                    }
                @endphp
                <dl class="grid min-w-0 grid-cols-1 gap-x-8 gap-y-2 text-sm md:grid-cols-2">
                    <div class="border-b border-gray-100 py-1">
                        <dt class="inline font-semibold">Priority:</dt>
                        <dd class="inline"><x-ui.badge :color="match($event->severity) { 'high' => 'danger', 'warning' => 'warning', default => 'gray' }">{{ ucfirst($event->severity) }}</x-ui.badge></dd>
                    </div>
                    @foreach($fields as $label => $value)
                        <div class="min-w-0 wrap-break-word border-b border-gray-100 py-1">
                            <dt class="inline font-semibold">{{ $label }}:</dt>
                            <dd class="inline">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if(!$event->reviewed_at || $event->isBlocked())
                    <div class="mt-4 flex flex-wrap justify-end gap-3">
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
                @endif
            </div>
        @else
            <x-ui.dynamic-list name="admin-server-security">
                <form method="GET" action="{{ route('admin.server.security.index') }}" data-dynamic-form class="my-4 flex flex-wrap items-end gap-3 rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                    <input type="hidden" name="per_page" value="{{ $events->perPage() }}">
                    <x-ui.select name="severity" label="Priority" class="mb-0 w-full sm:w-40">
                        <option value="">All priorities</option>
                        @foreach(['high', 'warning', 'info'] as $severity)
                            <option value="{{ $severity }}" @selected(request('severity') === $severity)>{{ ucfirst($severity) }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.select name="kind" label="Event" class="mb-0 w-full min-w-0 sm:max-w-xs sm:flex-1">
                        <option value="">All events</option>
                        @foreach(\App\Models\SecurityEvent::LABELS as $kind => $label)
                            <option value="{{ $kind }}" @selected(request('kind') === $kind)>{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                    <div class="self-center sm:self-end sm:pb-2">
                        <x-ui.checkbox name="unreviewed" value="1" label="Unreviewed only" :checked="request()->boolean('unreviewed')" no-wrapper small />
                    </div>
                    <div class="flex w-full gap-2 sm:ml-auto sm:w-auto">
                        <x-ui.button type="submit" color="primary">Filter</x-ui.button>
                        @if(request()->filled('severity') || request()->filled('kind') || request()->boolean('unreviewed'))
                            <x-ui.button :href="route('admin.server.security.index')" color="outline" data-dynamic-link>Clear</x-ui.button>
                        @endif
                    </div>
                </form>

                @if($events->total() === 0)
                    <x-none-found item="security events" message="No security events match these filters." />
                @else
                    <x-ui.table variant="listing" caption="Website security events">
                        <x-slot:header>
                            <x-ui.list-heading label="Event" />
                            <x-ui.list-heading label="Priority" />
                            <x-ui.list-heading label="When" />
                            <x-ui.list-heading class="hidden md:table-cell" label="Outcome" />
                            <x-ui.list-heading class="hidden lg:table-cell" label="Review" />
                        </x-slot:header>
                        <x-slot:body>
                            @foreach($events as $row)
                                @php($isNew = $showUnseen && $row->severity === 'high' && !$row->seen_by_viewer)
                                <tr @if($isNew) data-security-unseen class="bg-amber-50" @endif>
                                    <td>
                                        <a class="font-semibold text-primary-color hover:underline" href="{{ route('admin.server.security.show', $row) }}">{{ $row->label() }}</a>
                                        @if($isNew)
                                            <x-ui.badge color="warning" class="ml-1">New</x-ui.badge>
                                        @endif
                                        <div class="text-xs text-gray-500 md:hidden">{{ ucfirst($row->outcome) }}</div>
                                        <div class="text-xs text-gray-500 lg:hidden">{{ $row->reviewed_at ? 'Reviewed' : 'Not reviewed' }}</div>
                                    </td>
                                    <td><x-ui.badge :color="match($row->severity) { 'high' => 'danger', 'warning' => 'warning', default => 'gray' }">{{ ucfirst($row->severity) }}</x-ui.badge></td>
                                    <td class="whitespace-nowrap">
                                        <x-ui.date-time>{{ $row->created_at->format('M j, Y') }}</x-ui.date-time><br>
                                        <x-ui.date-time>{{ $row->created_at->format('g:i a') }}</x-ui.date-time>
                                    </td>
                                    <td class="hidden md:table-cell">{{ ucfirst($row->outcome) }}</td>
                                    <td class="hidden lg:table-cell">{{ $row->reviewed_at ? 'Reviewed' : 'Not reviewed' }}</td>
                                </tr>
                            @endforeach
                        </x-slot:body>
                    </x-ui.table>
                    <x-ui.list-pagination :paginator="$events" label="events" />
                @endif
                <p class="my-4 text-xs text-gray-500">A served download is not proof that it was saved or stolen.</p>
            </x-ui.dynamic-list>
        @endif
    </x-container>
</x-layout>
