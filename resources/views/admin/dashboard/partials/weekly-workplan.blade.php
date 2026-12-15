@php
    $followUpCount = $workplan['quotes']->count()
        + $workplan['orders']->count()
        + $workplan['interests']->count()
        + $workplan['overdue']->count()
        + $workplan['pendingTransfers']->count()
        + $workplan['lowStock']->count()
        + $workplan['dashboardEnquiries']->count();
    $outstandingReminderCount = $workplan['reminders']
        ->reject(fn ($reminder) => $reminder->isCompletedWorkshopTask())
        ->count() + count($allocationTasks ?? []);
@endphp

<details open class="w-full group rounded-2xl border border-gray-200 bg-white shadow-sm">
    <summary class="flex cursor-pointer list-none items-center justify-between gap-4 p-5 [&::-webkit-details-marker]:hidden">
        <div>
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-chevron-right text-xs text-gray-400 transition-transform group-open:rotate-90"></i>
                <h2 class="text-lg font-semibold text-gray-900">Fortnightly Workplan</h2>
            </div>
            <p class="mt-1 pl-4 text-sm text-gray-500">{{ $workplan['weekStart']->format('D j M') }} to {{ $workplan['weekEnd']->format('D j M Y') }}.</p>
        </div>
        <div x-data class="flex items-center gap-2" x-on:click="$event.stopPropagation()">
            <a href="{{ route('admin.dashboard.workplan.pdf') }}" target="_blank" rel="noopener noreferrer" class="flex size-11 items-center justify-center text-2xl text-gray-700 transition hover:text-primary-color" title="Open printable PDF" aria-label="Open printable PDF"><i class="fa-regular fa-file-pdf" aria-hidden="true"></i></a>
        </div>
    </summary>

    <div class="border-t border-gray-100 p-5">
        <div class="space-y-5">
            <section class="grid grid-cols-2 gap-3 md:grid-cols-5">
                <div class="flex justify-between items-center rounded-xl border border-sky-100 bg-sky-50 p-4"><div class="text-xs font-semibold uppercase tracking-wide text-sky-700">Scheduled invoices</div><div class="text-3xl font-bold text-sky-700">{{ $workplan['scheduledInvoices']->count() }}</div></div>
                <div class="flex justify-between items-center rounded-xl border border-pink-100 bg-pink-50 p-4"><div class="text-xs font-semibold uppercase tracking-wide text-pink-700">Invoices due</div><div class="text-3xl font-bold text-pink-700">{{ $workplan['dueInvoices']->count() }}</div></div>
                <div class="flex justify-between items-center rounded-xl border border-violet-100 bg-violet-50 p-4"><div class="text-xs font-semibold uppercase tracking-wide text-violet-700">Workshops</div><div class="text-3xl font-bold text-violet-700">{{ $workplan['workshops']->count() }}</div></div>
                <div class="flex justify-between items-center rounded-xl border border-emerald-100 bg-emerald-50 p-4"><div class="text-xs font-semibold uppercase tracking-wide text-emerald-700">Tasks / reminders</div><div class="text-3xl font-bold text-emerald-700" x-data="{ count: {{ $outstandingReminderCount }} }" @workplan-task-checked.window="$SM.incrementDataValue($el, 'count', $event.detail.change)" x-text="count">{{ $outstandingReminderCount }}</div></div>
                <div class="flex justify-between items-center rounded-xl border border-amber-100 bg-amber-50 p-4"><div class="text-xs font-semibold uppercase tracking-wide text-amber-700">Follow-ups</div><div class="text-3xl font-bold text-amber-700">{{ $followUpCount }}</div></div>
            </section>

            <div class="columns-1 gap-5 md:columns-2" x-data="$SM.workplanLayout()">
            <section class="mb-5 min-w-0 break-inside-avoid self-start">
                <h3 class="font-semibold text-gray-900">Coming up this fortnight</h3>
                <div class="mt-2 divide-y divide-gray-100 rounded-xl border border-gray-200">
                    @foreach($workplan['scheduledInvoices'] as $invoice)
                        <a href="{{ route('admin.invoice.edit', $invoice) }}" class="flex items-start gap-3 p-3 text-sm hover:bg-gray-50"><i class="fa-solid fa-paper-plane mt-0.5 w-4 text-sky-600"></i><span class="min-w-0 flex-1"><span class="block font-semibold text-gray-900">Invoice email scheduled · {{ $invoice->invoice_number }}</span><span class="text-xs text-gray-500">Sends {{ $invoice->issue_date?->format('D j M') }} to {{ $invoice->user?->getName() ?: $invoice->billing_name }} · {{ money((float) $invoice->total_amount) }}</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                    @endforeach
                    @foreach($workplan['dueInvoices'] as $invoice)
                        <a href="{{ route('admin.invoice.edit', $invoice) }}" class="flex items-start gap-3 p-3 text-sm hover:bg-gray-50"><i class="fa-solid fa-calendar-check mt-0.5 w-4 text-gray-500"></i><span class="min-w-0 flex-1"><span class="block font-semibold text-gray-900">Payment due · {{ $invoice->invoice_number }} · {{ $invoice->user?->getName() ?: $invoice->billing_name }}</span><span class="text-xs text-gray-500">Due {{ $invoice->due_date?->format('D j M') }} · {{ money((float) $invoice->displayOutstandingAmount()) }} outstanding</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                    @endforeach
                    @foreach($workplan['workshops'] as $workshop)
                        @php($workshopLocation = trim((string) $workshop->getLocationName()))
                        <div class="workplan-checkoff flex items-start gap-3 p-3 text-sm hover:bg-gray-50" x-data="$SM.workplanCheckoff({{ \Illuminate\Support\Js::encode(route('admin.workplan.workshop.checkoff', $workshop)) }}, {{ \Illuminate\Support\Js::encode((bool) $workshop->workplan_checked) }})" :data-checked="checked" data-checked="{{ $workshop->workplan_checked ? 'true' : 'false' }}">
                            <i class="fa-solid fa-bullhorn mt-0.5 w-4 text-violet-600" aria-hidden="true"></i>
                            <x-ui.checkbox bare small labelHidden :label="'Items picked and ready to deliver: '.$workshop->title" title="Items picked and ready to deliver" x-model="checked" @change="save()" x-bind:disabled="saving" :checked="$workshop->workplan_checked" />
                            <a data-workplan-label href="{{ route('workshop.show', $workshop) }}" class="flex min-w-0 flex-1 items-start gap-3"><span class="min-w-0 flex-1"><span class="block font-semibold text-gray-900">{{ $workshop->title }}</span><span class="text-xs text-gray-500">{{ $workshop->starts_at?->format('D j M, g:ia') }}{{ $workshopLocation !== '' ? ' · '.$workshopLocation : '' }}</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                        </div>
                    @endforeach
                    @foreach($allocationTasks ?? [] as $task)
                        <a href="{{ route('admin.workshop.allocation.edit', $task['workshop']) }}" class="flex items-start gap-3 p-3 text-sm hover:bg-gray-50">
                            <i class="fa-solid fa-circle-exclamation mt-0.5 w-4 text-amber-600" aria-hidden="true"></i>
                            <span class="min-w-0 flex-1"><span class="block font-semibold text-gray-900">{{ $task['workshop']->title }} · Review allocation</span><span class="text-xs text-gray-500">{{ $task['workshop']->starts_at?->format('D j M Y') }} · {{ $task['status'] }}</span></span>
                            <i class="fa-solid fa-arrow-right mt-1 text-xs text-gray-400" aria-hidden="true"></i>
                        </a>
                    @endforeach
                    @foreach($workplan['reminders'] as $reminder)
                        @php($reminderTaskName = (string) str($reminder->subject)->after('Workshop task: ')->before(' — '))
                        @php($reminderWorkshopName = $reminder->remindable instanceof \App\Models\Workshop ? $reminder->remindable->title : '')
                        @php($reminderWorkshopLocation = $reminder->remindable instanceof \App\Models\Workshop ? trim((string) $reminder->remindable->getLocationName()) : '')
                        @php($reminderCompleted = $reminder->isCompletedWorkshopTask())
                        @if($reminder->kind === \App\Services\ReminderService::WORKSHOP_TASK_KIND && $reminder->remindable instanceof \App\Models\Workshop && is_numeric($reminder->source_id))
                        <div class="workplan-checkoff flex items-start gap-3 p-3 text-sm hover:bg-gray-50" x-data="$SM.workplanCheckoff({{ \Illuminate\Support\Js::encode(route('admin.workplan.task.checkoff', ['workshop' => $reminder->remindable, 'task' => $reminder->source_id])) }}, {{ \Illuminate\Support\Js::encode($reminderCompleted) }})" :data-checked="checked" data-checked="{{ $reminderCompleted ? 'true' : 'false' }}">
                            <i class="fa-regular fa-bell mt-0.5 w-4 text-emerald-600" aria-hidden="true"></i>
                            <x-ui.checkbox bare small labelHidden :label="'Complete '.$reminderTaskName.' for '.$reminderWorkshopName" x-model="checked" @change="save(true)" x-bind:disabled="saving" :checked="$reminderCompleted" />
                            <a data-workplan-label href="{{ $reminder->action_url ?: '#' }}" class="flex min-w-0 flex-1 items-start gap-3"><span class="min-w-0 flex-1" :class="checked ? 'text-gray-400 line-through' : ''"><span class="block font-semibold text-gray-900">{{ $reminderWorkshopName }} · {{ $reminderTaskName }}</span><span class="text-xs text-gray-500">{{ $reminder->scheduled_at?->format('D j M, g:ia') }}{{ $reminderWorkshopLocation !== '' ? ' · '.$reminderWorkshopLocation : '' }}</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                        </div>
                        @else
                        <a href="{{ $reminder->action_url ?: '#' }}" class="flex items-start gap-3 p-3 text-sm hover:bg-gray-50"><i class="fa-regular fa-bell mt-0.5 w-4 {{ $reminderCompleted ? 'text-gray-400' : 'text-emerald-600' }}"></i><span class="min-w-0 flex-1 {{ $reminderCompleted ? 'text-gray-400 line-through' : '' }}"><span class="block font-semibold {{ $reminderCompleted ? '' : 'text-gray-900' }}">{{ $reminderWorkshopName !== '' ? $reminderWorkshopName.' · '.$reminderTaskName : $reminder->subject }}</span><span class="text-xs {{ $reminderCompleted ? '' : 'text-gray-500' }}">{{ $reminder->scheduled_at?->format('D j M, g:ia') }}{{ $reminderWorkshopLocation !== '' ? ' · '.$reminderWorkshopLocation : '' }}</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                        @endif
                    @endforeach
                    @if($workplan['scheduledInvoices']->isEmpty() && $workplan['dueInvoices']->isEmpty() && $workplan['workshops']->isEmpty() && $workplan['reminders']->isEmpty() && empty($allocationTasks))
                        <p class="p-4 text-sm text-gray-500">Nothing is currently scheduled for the rest of this fortnight.</p>
                    @endif
                </div>
            </section>

            <section class="mb-5 min-w-0 break-inside-avoid self-start md:break-before-column">
                <h3 class="font-semibold text-gray-900">Suggested follow-ups</h3>
                <div class="mt-2 divide-y divide-gray-100 rounded-xl border border-gray-200">
                    @foreach($workplan['quotes'] as $quote)
                        <div class="flex items-start gap-2 p-3 text-sm hover:bg-gray-50">
                            <a href="{{ route('admin.quote.edit', $quote) }}" class="flex min-w-0 flex-1 items-start gap-2"><span class="min-w-0 flex-1"><span class="font-semibold text-gray-900">Quote {{ $quote->quote_number }} · {{ $quote->user?->getName() }}</span><span class="block text-xs text-gray-500">{{ $quote->statusLabel() }} · follow-up due {{ $quote->follow_up_at?->format('j M Y') }}</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                            <form method="POST" action="{{ route('admin.quote.snooze-follow-up', $quote) }}" class="shrink-0">
                                @csrf
                                <x-ui.button variant="plain" type="submit" class="flex size-5 items-center justify-center text-xs text-gray-400 transition hover:text-primary-color" title="Snooze follow-up for 7 days" aria-label="Snooze follow-up for 7 days"><i class="fa-solid fa-clock" aria-hidden="true"></i></x-ui.button>
                            </form>
                        </div>
                    @endforeach
                    @foreach($workplan['orders'] as $order)
                        <a href="{{ route('admin.shop.order.edit', $order) }}" class="flex items-start gap-3 p-3 text-sm hover:bg-gray-50"><i class="fa-solid fa-box mt-0.5 w-4 text-orange-600" aria-hidden="true"></i><span class="min-w-0 flex-1"><span class="font-semibold text-gray-900">Order {{ $order->order_number }} · {{ $order->user?->getName() ?: $order->billing_name }}</span><span class="block text-xs text-gray-500">{{ $order->statusLabel() }} · {{ money((float) $order->total_amount) }}</span>@foreach($order->items as $item)<span class="block text-xs text-gray-500">• {{ $item->displayTitle() }} · <span class="whitespace-nowrap">Qty {{ $item->quantity }}</span></span>@endforeach@if($order->shipping_package_summary)<span class="block text-xs text-gray-500">Postage: {{ $order->shipping_package_summary }}</span>@endif</span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                    @endforeach
                    @foreach($workplan['lowStock'] as $stock)
                        <a href="{{ route('admin.shop.product.edit', $stock['product_id']) }}" class="flex items-start gap-3 p-3 text-sm hover:bg-gray-50">
                            <i class="fa-solid fa-box-open mt-0.5 w-4 text-amber-600" aria-hidden="true"></i>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold text-gray-900">Restock · {{ $stock['title'] }}</span>
                                <span class="block text-xs text-amber-700">{{ $stock['available'] === 0 ? 'Out of stock' : $stock['available'].' remaining' }}{{ $stock['shared'] ? ' · Shared stock' : '' }}@if($stock['threshold'] !== null) · Low-stock threshold {{ $stock['threshold'] }}@endif</span>
                            </span>
                            <i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i>
                        </a>
                    @endforeach
                    @foreach($workplan['overdue'] as $invoice)
                        @include('admin.dashboard.partials.invoice-follow-up', ['invoice' => $invoice])
                    @endforeach
                    @foreach($workplan['pendingTransfers'] as $payment)
                        <a href="{{ route('admin.payment.edit', $payment) }}" class="flex items-start gap-2 p-3 text-sm hover:bg-gray-50"><span class="min-w-0 flex-1"><span class="font-semibold text-gray-900">Pending transfer · {{ $payment->user?->getName() ?: 'Unknown customer' }}</span><span class="block text-xs text-gray-500">{{ money((float) $payment->total_amount) }} · received {{ $payment->received_on?->diffForHumans() }}</span></span><i class="fa-solid fa-arrow-up-right-from-square mt-1 text-xs text-gray-400" aria-hidden="true"></i></a>
                    @endforeach
                    @foreach($workplan['interests'] as $interestGroup)
                        @php($interestWorkshop = $interestGroup['workshop'])
                        <div class="flex items-start gap-2 p-3 text-sm hover:bg-gray-50">
                            <i class="fa-solid fa-thumbs-up mt-0.5 w-4 text-amber-600" aria-hidden="true"></i>
                            <div class="min-w-0 flex-1">
                                <a href="{{ route('admin.workshop.interests', $interestWorkshop) }}" class="block font-semibold text-gray-900 hover:text-primary-color hover:underline">{{ $interestWorkshop->title }}</a>
                                <ul class="mt-1 list-disc space-y-0.5 pl-4 text-xs text-gray-500">
                                    @foreach($interestGroup['interests'] as $interest)
                                        <li><a href="mailto:{{ $interest->email }}" class="hover:text-primary-color hover:underline">{{ $interest->name ?: '-' }}</a> · {{ $interest->email }}</li>
                                    @endforeach
                                </ul>
                            </div>
                            <a href="{{ route('admin.workshop.interests', $interestWorkshop) }}" class="mt-1 text-xs text-gray-400 hover:text-primary-color" title="View workshop interests" aria-label="View interests for {{ $interestWorkshop->title }}"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                        </div>
                    @endforeach
                    @foreach($workplan['dashboardEnquiries'] as $enquiry)
                        <div class="workplan-checkoff flex items-start gap-3 p-3 text-sm hover:bg-gray-50" x-data="$SM.workplanCheckoff({{ \Illuminate\Support\Js::encode(route('admin.workplan.enquiry.follow-up', $enquiry)) }}, {{ \Illuminate\Support\Js::encode($enquiry->completed_at !== null) }})" :data-checked="checked" data-checked="{{ $enquiry->completed_at !== null ? 'true' : 'false' }}">
                            <i class="fa-regular fa-envelope mt-0.5 w-4 text-sky-600" aria-hidden="true"></i>
                            <x-ui.checkbox bare small title="Mark website enquiry complete" :aria-label="'Mark website enquiry from '.$enquiry->name.' complete'" x-model="checked" @change="save()" x-bind:disabled="saving" :checked="$enquiry->completed_at !== null" />
                            <div data-workplan-label class="min-w-0 flex-1">
                                <a href="mailto:{{ $enquiry->email }}" class="block min-w-0 hover:text-primary-color">
                                    <span class="block font-semibold text-gray-900">Website enquiry · {{ $enquiry->name }}</span>
                                    <span class="block text-xs text-gray-500">{{ $enquiry->subject }} · {{ $enquiry->email }}</span>
                                </a>
                                <span x-show="checked" x-cloak class="block text-xs text-gray-500">Completed · hidden from PDF · removed from Dashboard after 2 days</span>
                                <span x-show="!checked" class="block text-xs text-gray-500">Received {{ $enquiry->created_at->diffForHumans() }}</span>
                            </div>
                        </div>
                    @endforeach
                    @if($followUpCount === 0)
                        <p class="p-4 text-sm text-gray-500">No follow-ups are currently suggested.</p>
                    @endif
                </div>
            </section>

            <section class="mb-5 min-w-0 break-inside-avoid self-start">
                <h3 class="font-semibold text-gray-900">Next newsletter</h3>
                <div class="mt-2 divide-y divide-gray-100 rounded-xl border border-gray-200">
                    <div class="flex items-start gap-3 p-3 text-sm">
                        <i class="fa-regular fa-envelope mt-0.5 w-4 text-indigo-600"></i>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold text-gray-900">Subject: {{ $workplan['newsletter']['subject'] }}</span>
                            @if($workplan['newsletter']['sendingEnabled'])
                                <span class="text-xs text-gray-500">Sends {{ $workplan['newsletter']['sendAt']->format('D j M, g:ia') }} · {{ $workplan['newsletter']['heading'] }}</span>
                            @else
                                <span class="text-xs text-amber-800">Newsletter sending is off.</span>
                            @endif
                        </span>
                    </div>
                    @foreach($workplan['newsletter']['contentSections'] as $section)
                        <div class="flex items-start gap-3 p-3 text-sm">
                            <i class="fa-solid {{ $section['type'] === 'workshops' ? 'fa-bullhorn text-violet-600' : 'fa-bag-shopping text-emerald-600' }} mt-0.5 w-4"></i>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold text-gray-900">{{ $section['title'] }}</span>
                                <ul class="mt-1 list-disc space-y-1 pl-4 text-xs text-gray-500">
                                    @forelse($section['items'] as $item)
                                        @if($section['type'] === 'workshops')
                                            @php($newsletterWorkshopLocation = trim((string) $item->getLocationName()))
                                            <li><a href="{{ route('admin.workshop.edit', $item) }}" class="hover:text-primary-color hover:underline">{{ $item->title }} · {{ $item->starts_at?->format('D j M, g:ia') }}{{ $newsletterWorkshopLocation !== '' ? ' · '.$newsletterWorkshopLocation : '' }}</a></li>
                                        @else
                                            <li>{{ $item->title }}</li>
                                        @endif
                                    @empty
                                        <li>No items selected</li>
                                    @endforelse
                                </ul>
                            </span>
                        </div>
                    @endforeach
                    <a href="{{ route('admin.newsletter.index') }}" class="flex items-center gap-3 p-3 text-sm hover:bg-gray-50">
                        <i class="fa-solid fa-pen-to-square w-4 text-indigo-600"></i>
                        <span class="min-w-0 flex-1 font-semibold text-primary-color">Review newsletter</span>
                        <i class="fa-solid fa-arrow-up-right-from-square text-xs text-gray-400" aria-hidden="true"></i>
                    </a>
                </div>
            </section>

            <section class="mb-5 min-w-0 break-inside-avoid self-start">
                <h3 class="font-semibold text-gray-900">Website last fortnight</h3>
                <div class="mt-2 grid grid-cols-2 gap-2 rounded-xl border border-gray-200 p-2">
                    @foreach([
                        'page_views' => 'Page views',
                        'visitors' => 'Unique visitors',
                        'store_views' => 'Store views',
                        'workshop_views' => 'Workshop views',
                    ] as $statKey => $statLabel)
                        @php($change = $workplan['websiteChanges'][$statKey])
                        <div class="rounded-lg bg-gray-50 p-2">
                            <div class="flex items-center justify-between gap-1">
                                <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-500">{{ $statLabel }}</div>
                                <div class="text-lg font-bold text-gray-900">{{ number_format($workplan['stats'][$statKey]) }}</div>
                            </div>
                            <div class="mt-0.5 text-[10px] font-semibold {{ $change['direction'] === 'growth' ? 'text-emerald-700' : ($change['direction'] === 'decline' ? 'text-rose-700' : 'text-gray-500') }}">{{ $change['label'] }}</div>
                        </div>
                    @endforeach
                </div>
            </section>
            </div>
        </div>

    </div>
</details>
