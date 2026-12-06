<x-layout title="Your workshop booking">
    <x-mast>{{ $workshop->title }}</x-mast>
    <x-container class="max-w-3xl mt-6 mx-auto">
        <div class="grid gap-5 rounded-lg border border-gray-200 bg-white p-5 shadow-sm md:grid-cols-[minmax(0,1fr)_12rem]">
            <aside class="min-w-0 space-y-2 md:col-start-2 md:row-start-1" aria-label="Current booking">
                @include('workshop.tickets.partials.hold-countdown', ['holdExpiresAt' => $session['expires_at'], 'inFlow' => true])
                @php
                    $original = $cartSummary['workshops'][$workshop->id] ?? null;
                @endphp
                <div class="rounded-md bg-gray-50 px-3 py-2 text-xs leading-5 text-gray-600">
                    <p class="font-medium text-gray-500">Current booking</p>
                    <p class="font-semibold text-gray-900">{{ $workshop->title }}</p>
                    <p>{{ $workshop->getTicketTimeRangeLabel() }}</p>
                    <p>{{ $workshop->getLocationDisplay(true) }}</p>
                    @if($original)
                        <p class="font-medium text-gray-900">{{ $original['count'] }} {{ \Illuminate\Support\Str::plural('ticket', $original['count']) }} · {{ $original['price'] }}</p>
                    @endif
                </div>
            </aside>
            <div class="min-w-0 md:col-start-1 md:row-start-1" x-data="$SM.workshopSuggestions({{ \Illuminate\Support\Js::encode([
                'availability' => $availability,
                'bookingId' => $workshop->id,
                'selected' => $session['workshop_ids'],
                'cartSummary' => $cartSummary,
                'offers' => $offers,
                'url' => route('workshop.ticket.flow.cart.update', $workshop),
                'csrf' => csrf_token(),
            ]) }})">
                <section aria-labelledby="optional-workshops-heading">
                    <div class="mb-2 flex items-start gap-3">
                        <x-ui.row-action label="Back" icon="fa-arrow-left" :href="route('workshop.ticket.flow.start', $workshop)" />
                        <h2 id="optional-workshops-heading" class="text-2xl font-bold">
                            Add another workshop? <span class="text-sm font-normal text-gray-500">(Optional)</span>
                        </h2>
                    </div>
                    <p x-show="error" x-text="error" x-cloak class="mb-4 text-sm text-red-600" role="alert"></p>
                    @foreach($errors->all() as $error)<p class="mb-3 text-sm text-red-600" role="alert">{{ $error }}</p>@endforeach
                    <p class="mt-1 mb-4 text-sm text-gray-600">These are separate events. They aren’t included unless you add them to this booking.</p>
                    <div class="grid grid-cols-1 gap-4">
                        @foreach($additionalWorkshops as $additional)
                            @php
                                $added = in_array($additional->id, $session['workshop_ids'], true);
                                $offer = $offers[$additional->id] ?? null;
                                $held = $cartSummary['workshops'][$additional->id] ?? null;
                                $initialPrice = $held ? $held['count'].' '.\Illuminate\Support\Str::plural('ticket', $held['count']).' · '.$held['price'] :
                                    ($offer && $offer['count'] > 0 ? $offer['price'].' for '.$offer['count'].' '.\Illuminate\Support\Str::plural('ticket', $offer['count']) : '');
                            @endphp
                            <article class="rounded-xl border border-gray-200 bg-gray-50 p-4">
                                <div class="mb-2 flex gap-3">
                                    @if($additional->hero)<img src="{{ $additional->hero->url }}" alt="" class="h-16 w-16 shrink-0 rounded-lg object-cover" loading="lazy">@endif
                                    <div class="min-w-0">
                                        <h4 class="font-semibold">{{ $additional->title }}</h4>
                                        <p class="mt-1 text-sm font-semibold">{{ $additional->getTicketTimeRangeLabel() }}</p>
                                        <p class="text-sm text-gray-600">{{ $additional->getLocationDisplay(true) }}</p>
                                        <p class="text-sm text-gray-600">Ages: {{ $additional->ages }}</p>
                                    </div>
                                </div>
                                <p class="mt-2 text-sm font-semibold" x-text="selected.includes($el.dataset.workshopId) ? heldLabel($el.dataset.workshopId) : offerLabel($el.dataset.workshopId)" data-workshop-id="{{ $additional->id }}">{{ $initialPrice }}</p>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                                    <a class="text-sm text-primary-color underline" href="{{ route('workshop.show', $additional) }}" target="_blank" rel="noopener" aria-label="View {{ $additional->title }} (opens in a new tab)">View workshop</a>
                                    <div class="flex flex-wrap items-center gap-3">
                                        <span class="text-sm font-semibold text-green-700" x-show="selected.includes({{ \Illuminate\Support\Js::encode($additional->id) }})" x-cloak>Added to your booking</span>
                                        <x-ui.button type="button" color="secondary" class="whitespace-normal break-words" data-workshop-id="{{ $additional->id }}" data-workshop-title="{{ $additional->title }}"
                                            x-on:click="change($el.dataset.workshopId)"
                                            x-bind:disabled="busy || (!selected.includes($el.dataset.workshopId) && (selected.length >= 10 || soldOut($el.dataset.workshopId)))"
                                            x-bind:aria-label="selected.includes($el.dataset.workshopId) ? 'Remove ' + $el.dataset.workshopTitle : label($el.dataset.workshopId, $el.dataset.workshopTitle)"
                                            x-text="label($el.dataset.workshopId, $el.dataset.workshopTitle)">{{ $added ? 'Remove' : 'Add '.$additional->title }}</x-ui.button>
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>
                    <p class="mt-3 text-xs text-gray-600">Review who’s attending each workshop before you pay. Ticket prices and availability are confirmed when you add a workshop.</p>
                </section>
                <div class="my-5 flex items-baseline justify-between gap-3 border-t border-gray-200 pt-4 font-bold" role="status">
                    <span>Ticket subtotal <span class="block text-xs font-normal text-gray-600" x-text="workshopCountLabel()">{{ count($session['workshop_ids']) }} {{ \Illuminate\Support\Str::plural('workshop', count($session['workshop_ids'])) }}</span></span>
                    <span class="shrink-0" x-text="summary.subtotal">{{ $cartSummary['subtotal'] }}</span>
                </div>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-between">
                    <form method="POST" action="{{ route('workshop.ticket.flow.cancel', $workshop) }}">
                        @csrf
                        <x-ui.button type="submit" color="danger-outline" class="w-full sm:w-auto" x-bind:disabled="busy">Cancel</x-ui.button>
                    </form>
                    <form method="POST" action="{{ route('workshop.ticket.flow.cart.update', $workshop) }}">
                        @csrf
                        <input type="hidden" name="action" value="continue">
                        <x-ui.button type="submit" class="w-full whitespace-normal sm:w-auto" x-bind:disabled="busy" x-text="reviewLabel()">{{ count($session['workshop_ids']) === 1 ? 'Continue with one workshop' : 'Review booking' }}</x-ui.button>
                    </form>
                </div>
            </div>
        </div>
    </x-container>
</x-layout>
