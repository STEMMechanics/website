@if(!empty($holdExpiresAt))
    <div @class([
        'rounded-lg border border-amber-300 bg-amber-50 p-2 text-sm',
        'absolute top-0 right-0 z-10 m-4 shadow-md' => !($inFlow ?? false),
    ]) x-data="$SM.workshopHoldCountdown({{ \Illuminate\Support\Js::encode($holdExpiresAt) }}, {{ \Illuminate\Support\Js::encode($workshop->id) }})" x-cloak>
        <div x-show="remainingSeconds > 0" @class(['flex items-center gap-2', 'w-34' => !($inFlow ?? false)]) aria-label="Ticket reservation time remaining">
            <span>Remaining:</span>
            <strong class="flex-1 text-center tabular-nums" x-text="timeRemaining"></strong>
        </div>
        <div x-show="remainingSeconds === 0">
            Hold expired. <a class="font-semibold underline" href="{{ route('workshop.ticket.flow.start', $workshop) }}">Restart checkout</a>
        </div>
    </div>
@endif
