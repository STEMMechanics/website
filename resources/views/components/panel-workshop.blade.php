@props(['workshop', 'href' => null, 'showWorkshopLinkLabel' => false])

@php
    $statusClass = $workshop->publicStatus();
    $statusTitle = $workshop->publicStatusLabel();
    $isAdmin = (bool) (auth()->user()?->isAdmin() ?? false);
    $showHostedFor = $workshop->is_private && !empty($workshop->hostedFor);
    $locationLabel = $showHostedFor
        ? $workshop->hostedFor->name
        : ($workshop->is_private ? 'Private Location' : $workshop->getLocationName());
    if (!$showHostedFor
        && !$workshop->is_private
        && $workshop->location !== null
        && trim((string) $workshop->location->suburb) !== ''
        && ! $workshop->location->suburbIsContainedInNameOrAddress()) {
        $locationLabel .= ', '.$workshop->location->suburb;
    }
    $locationIcon = $showHostedFor ? 'fa-solid fa-building' : 'fa-solid fa-location-dot';
    $cardStartLabel = $workshop->courseScheduleFirstStartLabel();
    $cardCadenceLabel = $workshop->courseScheduleCadenceLabel();
    $ticketPricing = $workshop->ticketPricing();
    $ticketPriceAmount = (float) ($ticketPricing['ticketPriceAmount'] ?? 0);
    $nonDiscountAmount = (float) ($ticketPricing['nonDiscountAmount'] ?? $ticketPriceAmount);
    $earlyBirdSummary = $ticketPricing['earlyBirdSummary'] ?? null;
    $earlyBirdStatus = $ticketPricing['earlyBirdStatus'] ?? $earlyBirdSummary;
    $earlyBirdDisplay = trim((string) ($attributes->get('data-early-bird-display') ?? 'summary'));
    $showEarlyBirdBadgeOnly = $earlyBirdDisplay === 'badge';

    if($workshop->status === 'scheduled') {
        $statusClass = 'soon';
        $statusTitle = 'Opens Soon';
    }
@endphp

<a href="{{ $href ?: route('workshop.show', $workshop) }}" class="relative overflow-hidden p-0.5 hover:scale-[101%] transition-all">
    <div class="flex flex-col bg-white border border-gray-200 rounded-lg overflow-hidden hover:shadow-lg transition-all {{ $attributes->get('class') }}">
        <div class="z-10 shadow border border-gray-200 rounded px-3 py-2 absolute top-2 left-2 flex flex-col justify-center items-center bg-white {{ $cardStartLabel === 'Anytime' ? 'w-auto min-w-20' : 'w-14' }}">
            @if($cardStartLabel === 'Anytime')
                <div class="text-gray-600 text-sm font-bold leading-none whitespace-nowrap">Anytime</div>
            @else
                <div class="text-gray-600 font-bold leading-none">{{ $workshop->effectiveStartsAt()?->format('j') ?? $workshop->starts_at?->format('j') }}</div>
                <div class="text-gray-600 text-xs uppercase">{{ $workshop->effectiveStartsAt()?->format('M') ?? $workshop->starts_at?->format('M') }}</div>
            @endif
        </div>
        <div class="z-10 shadow-lg border border-white/50 absolute flex items-center justify-center top-5 -right-9 bg-gray-500 w-36 text-sm text-white font-bold uppercase py-1 rotate-45 h-8 sm-banner-{{ strtolower($statusClass) }}">{{ $statusTitle }}</div>
        <div class="relative z-5">
            <img src="{{ $workshop->hero?->url }}?md" alt="{{ $workshop->title }}" class="w-full h-64 object-cover object-center">
            @if($workshop->relationLoaded('categories') && $workshop->categories->isNotEmpty())
                <div class="absolute bottom-0 right-0">
                    <div class="mb-2 mr-2 flex flex-wrap gap-1.5">
                        @foreach($workshop->categories as $category)
                            <x-ui.badge color="gray" class="gap-1 px-2 py-0.5">
                                    <i class="{{ $category->iconClass() }}"></i>
                                    {{ $category->name }}
                                </x-ui.badge>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
        <div class="grow p-4 flex flex-col">
            <h2 class="grow {{ strlen($workshop->title) > 25 ? 'text-lg' : 'text-xl' }} font-bold mb-2 whitespace-nowrap overflow-hidden text-ellipsis">{{ $workshop->title }}</h2>
            <div class="text-gray-600 text-sm mb-1 flex gap-2">
                <div class="w-6 flex items-center justify-center">
                    <i class="fa-regular fa-calendar"></i>
                </div>{{ $cardStartLabel }}
            </div>
            <div class="text-gray-600 text-sm mb-1 flex gap-2">
                <div class="w-6 flex items-center justify-center">
                    <i class="{{ $locationIcon }}"></i>
                </div>{{ $locationLabel }}@if($cardCadenceLabel) - {{ $cardCadenceLabel }}@endif
            </div>
            @if($workshop->ages)
                <div class="text-gray-600 text-sm mb-1 flex gap-2">
                    <div class="w-6 flex items-center justify-center">
                        <i class="fa-regular fa-face-smile"></i>
                    </div>{{ $workshop->ages ? 'Ages ' . $workshop->ages : 'All ages' }}
                </div>
            @endif
            <div class="text-gray-600 text-sm mb-1 flex min-h-6 gap-2" @if($workshop->isPriceHiddenFromPublic()) aria-hidden="true" @endif>
                @if(! $workshop->isPriceHiddenFromPublic())
                    <div class="w-6 flex items-center justify-center">
                        <i class="fa-solid fa-dollar-sign"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                            <span>
                                {{ $ticketPriceAmount > 0.0001 ? number_format($ticketPriceAmount, 2) : 'Free' }}
                                @if($showEarlyBirdBadgeOnly && $earlyBirdSummary)
                                    <span class="text-gray-500 text-xs">- Early bird pricing</span>
                                @endif
                            </span>
                        </div>
                        @if(filled($workshop->price_info))
                            <div class="mt-0.5 text-xs leading-4 text-gray-500">{{ $workshop->price_info }}</div>
                        @endif
                        @if(!$showEarlyBirdBadgeOnly && $earlyBirdStatus)
                            <div class="text-xs text-gray-500 mt-0.5">{{ $earlyBirdStatus }}</div>
                        @endif
                    </div>
                @endif
            </div>
            @if($showWorkshopLinkLabel)
                <span class="mt-2 text-sm font-medium text-primary-color underline">View workshop</span>
            @endif
        </div>
    </div>
</a>
