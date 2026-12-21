@php
    $manualRefundCount = (int) ($manualRefundCount ?? 0);
    $actionRequiredCount = (int) ($actionRequiredCount ?? 0);
    $pendingCount = (int) ($pendingCount ?? 0);
    $completedCount = (int) ($completedCount ?? 0);
    $manualRefundTotal = (float) ($manualRefundTotal ?? 0);
    $hideCompleted = (bool) ($hideCompleted ?? false);
@endphp

<x-layout>
    <x-mast title="Refunds" />

    <x-container class="py-5 sm:py-8">
        <x-ui.dynamic-list name="admin-payment-refunds">
        <x-ui.collection-controls class="my-4" />

        @if($manualRefunds->isEmpty())
            <x-none-found item="manual refund items" search="{{ request()->get('search') }}" />
        @else
            <div data-list-results class="space-y-4 md:hidden">
                @foreach($manualRefunds as $manualRefund)
                    @php
                        $ticket = $manualRefund->ticket;
                        $invoice = $manualRefund->invoice;
                        $order = $invoice?->storeOrders?->first();
                        $payment = $manualRefund->customerPayment;
                        $statusKey = $manualRefund->isResolvedByCreditReuse()
                            ? \App\Models\SquareRefundOperation::STATUS_COMPLETED
                            : (string) $manualRefund->status;
                        $statusLabel = match ($statusKey) {
                            \App\Models\SquareRefundOperation::STATUS_PENDING => 'Pending',
                            \App\Models\SquareRefundOperation::STATUS_COMPLETED => 'Completed',
                            \App\Models\SquareRefundOperation::STATUS_FAILED => 'Failed',
                            \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED => 'Manual',
                            default => ucfirst(str_replace(' required', '', str_replace('_', ' ', $statusKey))),
                        };
                        $statusTone = match ($statusKey) {
                            \App\Models\SquareRefundOperation::STATUS_PENDING => 'sky',
                            \App\Models\SquareRefundOperation::STATUS_COMPLETED => 'success',
                            \App\Models\SquareRefundOperation::STATUS_FAILED => 'danger',
                            \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED => 'warning',
                            default => 'gray',
                        };
                        $needsManualAction = in_array($statusKey, [
                            \App\Models\SquareRefundOperation::STATUS_FAILED,
                            \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED,
                        ], true);
                        $alertSilenced = $needsManualAction && $manualRefund->notification_silenced_at !== null;
                        $ticketReference = (string) ($ticket?->reference_code ?: ($ticket?->id ? '#'.$ticket->id : '-'));
                        $invoiceNumber = (string) ($invoice?->invoice_number ?: '-');
                        $orderNumber = $order?->order_number ? '#'.$order->order_number : '-';
                        $customerName = trim((string) (($invoice?->billing_name ?? '') ?: ($payment?->user?->getName() ?? '')));
                        $customerEmail = trim((string) ($invoice?->billing_email ?? $payment?->user?->email ?? ''));
                        $paymentUrl = $payment ? route('admin.payment.edit', $payment) : null;
                        $invoiceUrl = $invoice ? route('admin.invoice.edit', $invoice) : null;
                        $workshopUrl = $ticket?->workshop ? route('admin.workshop.tickets', $ticket->workshop) : null;
                        $orderUrl = $order ? route('admin.shop.order.edit', $order) : null;
                        $markCompletedUrl = route('admin.payment.refunds.complete', $manualRefund);
                        $silenceAlertUrl = route($alertSilenced ? 'admin.payment.refunds.restore-alert' : 'admin.payment.refunds.silence-alert', $manualRefund);
                        $refundAmount = round($manualRefund->unresolvedCents() / 100, 2);
                        $refundReceivedOn = now()->format('Y-m-d\TH:i');
                        $refundPaymentId = (int) data_get($manualRefund->payload, 'manual_refund.refund_payment_id', 0);
                        if ($refundPaymentId <= 0 && $payment) {
                            $refundPaymentId = (int) optional($payment->refunds->sortByDesc(fn ($refund) => optional($refund->received_on)->timestamp ?? optional($refund->created_at)->timestamp ?? 0)->first())->id;
                        }
                        $displayNumber = $refundPaymentId > 0 ? $refundPaymentId : $manualRefund->id;
                        $queueNumber = '#'.$manualRefund->id;
                        $resolutionLabel = match ((string) data_get($manualRefund->payload, 'manual_refund.resolution', '')) {
                            'credit_retained' => 'Left as account credit',
                            'refund_paid_out' => $refundPaymentId > 0 ? 'Refund payment #'.$refundPaymentId : 'Refund paid out',
                            default => '',
                        };
                        $defaultReason = trim((string) $manualRefund->failure_message);
                        $defaultReason = $defaultReason !== ''
                            ? 'Square refund failed for refund queue item #'.((int) $manualRefund->id).($payment ? ' (payment #'.((int) $payment->id).($payment->square_payment_id ? ' Square payment '.(string) $payment->square_payment_id : '').')' : '').': '.$defaultReason
                            : 'Manual refund recorded for refund queue item #'.((int) $manualRefund->id).($payment ? ' (payment #'.((int) $payment->id).($payment->square_payment_id ? ' Square payment '.(string) $payment->square_payment_id : '').')' : '');
                        if ($payment && $refundPaymentId > 0) {
                            $paymentUrl = route('admin.payment.edit', ['payment' => $payment, 'highlight_refund' => $refundPaymentId]);
                        }
                    @endphp
                    <div x-data="{ refundModalOpen: false, leaveAsCredit: false }" class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <div class="whitespace-nowrap font-semibold">{{ $displayNumber }}</div>
                                <div class="text-xs text-gray-500">{{ $manualRefund->created_at?->format('M j, Y g:i a') ?? '-' }}</div>
                            </div>
                            <div class="flex flex-col items-end gap-1">
                                <x-ui.badge :color="$statusTone" size="xs">{{ $statusLabel }}</x-ui.badge>
                                @if($alertSilenced)
                                    <div class="text-right text-xs text-slate-500"><i class="fa-solid fa-bell-slash mr-1" aria-hidden="true"></i>Alert silenced</div>
                                @endif
                            </div>
                        </div>

                        <div class="mt-4 space-y-3">
                            <div>
                                <div class="text-[11px] font-semibold uppercase tracking-[0.14em] text-gray-500">Refund Payment</div>
                                <div class="mt-1 font-medium text-gray-900">
                                    @if($ticketReference !== '-')
                                        <a href="{{ $workshopUrl ?? $invoiceUrl ?? '#' }}" class="text-primary-color hover:underline">{{ $ticketReference }}</a>
                                    @elseif($orderNumber !== '-')
                                        <a href="{{ $orderUrl ?? $invoiceUrl ?? '#' }}" class="text-primary-color hover:underline">Order {{ $orderNumber }}</a>
                                    @else
                                        -
                                    @endif
                                </div>
                                <div class="mt-1 text-xs text-gray-600">
                                    @if($invoiceUrl)
                                        <a href="{{ $invoiceUrl }}" class="text-primary-color hover:underline">Invoice #{{ $invoiceNumber }}</a>
                                    @else
                                        Invoice #{{ $invoiceNumber }}
                                    @endif
                                </div>
                                @if($orderNumber !== '-')
                                    <div class="text-xs text-gray-600">
                                        @if($orderUrl)
                                            <a href="{{ $orderUrl }}" class="text-primary-color hover:underline">Order {{ $orderNumber }}</a>
                                        @else
                                            Order {{ $orderNumber }}
                                        @endif
                                    </div>
                                @endif
                                @if($customerName !== '' || $customerEmail !== '')
                                    <div class="text-xs text-gray-600">
                                        {{ $customerName !== '' ? $customerName : 'Customer' }}
                                        @if($customerEmail !== '')
                                            ({{ $customerEmail }})
                                        @endif
                                    </div>
                                @endif
                                @if($needsManualAction && trim((string) $manualRefund->failure_message) !== '')
                                    <div class="mt-1 text-xs text-amber-700">{{ $manualRefund->failure_message }}</div>
                                @endif
                            </div>

                            <div>
                                <div class="text-[11px] font-semibold uppercase tracking-[0.14em] text-gray-500">Amounts</div>
                                @if((int) $manualRefund->credit_reused_cents > 0)
                                    <div class="font-semibold text-gray-950">Remaining: {{ money($needsManualAction ? $refundAmount : 0) }}</div>
                                    <div class="text-xs text-gray-600">Originally requested: {{ money(((int) $manualRefund->requested_cents) / 100) }}</div>
                                @else
                                    <div class="mt-1 font-semibold text-gray-950">{{ money(((int) $manualRefund->requested_cents) / 100) }}</div>
                                @endif
                                @if((int) $manualRefund->refunded_cents > 0)
                                    <div class="text-xs text-gray-600">Refunded: {{ money(((int) $manualRefund->refunded_cents) / 100) }}</div>
                                @endif
                                @if((int) $manualRefund->credit_reused_cents > 0)
                                    <div class="text-xs font-medium text-gray-600">
                                        Credit used: {{ money($manualRefund->credit_reused_cents / 100) }}
                                        @foreach($manualRefund->credit_reuse_invoice_ids ?? [] as $creditInvoiceId)
                                            @if($creditInvoice = $creditInvoicesById->get((int) $creditInvoiceId))
                                                <a class="text-primary-color hover:underline" href="{{ route('admin.invoice.edit', $creditInvoice) }}">View invoice #{{ $creditInvoice->invoice_number }}</a>
                                            @endif
                                        @endforeach
                                    </div>
                                @endif
                                @if($resolutionLabel !== '')
                                    <div class="mt-1 text-xs font-medium text-gray-600">{{ $resolutionLabel }}</div>
                                @endif
                                @if($payment)
                                    <div class="mt-1 text-xs text-gray-600">Payment #{{ $payment->id }}</div>
                                @endif
                            </div>
                        </div>

                        <x-ui.row-actions class="mt-4">
                            @if($paymentUrl)
                                <x-ui.row-action label="Open payment" icon="fa-solid fa-pen-to-square" tone="primary" href="{{ $paymentUrl }}" />
                            @endif
                            @if($invoiceUrl)
                                <x-ui.row-action label="Open invoice" icon="fa-regular fa-file-lines" tone="neutral" href="{{ $invoiceUrl }}" />
                            @endif
                            @if($workshopUrl)
                                <x-ui.row-action label="Open workshop tickets" icon="fa-solid fa-ticket" tone="neutral" href="{{ $workshopUrl }}" />
                            @endif
                            @if($needsManualAction)
                                <x-ui.row-action label="Resolve refund" icon="fa-solid fa-money-bill-transfer" tone="primary" type="button" x-on:click="$SM.setDataValues($el, { leaveAsCredit: false, refundModalOpen: true })" />
                                <form method="POST" action="{{ $silenceAlertUrl }}">
                                    @csrf
                                    <x-ui.row-action
                                        :label="$alertSilenced ? 'Restore alert' : 'Silence alert'"
                                        :icon="$alertSilenced ? 'fa-solid fa-bell' : 'fa-solid fa-bell-slash'"
                                        :tone="$alertSilenced ? 'warning' : 'neutral'"
                                        type="submit"
                                    />
                                </form>
                            @endif
                        </x-ui.row-actions>

                        @if($needsManualAction)
                            <div
                                x-cloak
                                x-show="refundModalOpen"
                                x-on:keydown.escape.window="refundModalOpen = false"
                                class="fixed inset-0 z-220 flex items-center justify-center p-4"
                                role="dialog"
                                aria-modal="true"
                            >
                                <div class="absolute inset-0 bg-black/40" x-on:click="refundModalOpen = false"></div>
                                <div class="relative w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl">
                                    <div class="mb-4 flex items-start justify-between gap-4">
                                        <div>
                                            <h3 class="text-lg font-semibold text-gray-950">Record manual refund</h3>
                                            <p class="text-sm text-gray-600">Mark this item complete and record the actual refund details.</p>
                                        </div>
                                        <x-ui.button size="icon-small" aria-label="Close manual refund" variant="text" color="secondary" type="button"  x-on:click="refundModalOpen = false">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                        </x-ui.button>
                                    </div>

                                    <form
                                        method="POST"
                                        action="{{ $markCompletedUrl }}"
                                        class="space-y-4"
                                        x-data
                                        x-on:submit.prevent="$el.submit()"
                                    >
                                        @csrf
                                        <input type="hidden" name="amount" value="{{ number_format($refundAmount, 2, '.', '') }}">
                                        <label class="flex items-start gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                                            <x-ui.checkbox bare small name="leave_as_credit" value="1" x-model="leaveAsCredit" class="mt-1" />
                                            <span>
                                                <span class="block text-sm font-semibold text-gray-900">No refund, leave as account credit</span>
                                                <span class="block text-xs text-gray-600">Use this when the amount should remain on the customer account instead of being paid out.</span>
                                            </span>
                                        </label>

                                        <div x-show="!leaveAsCredit" x-cloak class="space-y-4">
                                            <x-ui.select label="Refund Method" name="payment_method">
                                                <option value="{{ \App\Models\Payment::PAYMENT_METHOD_CASH }}">Cash</option>
                                                <option value="{{ \App\Models\Payment::PAYMENT_METHOD_BANK_TRANSFER }}" selected>Bank Transfer</option>
                                            </x-ui.select>
                                            <x-ui.input type="datetime-local" label="Refund Date/Time" name="received_on" value="{{ $refundReceivedOn }}" />
                                            <x-ui.input label="Transfer / Cash Reference" name="reference" value="" info="Optional receipt number, transfer note, or cash reference." />
                                        </div>
                                        <x-ui.input label="Internal Notes" name="reason" value="{{ $defaultReason }}" />

                                        <div class="flex justify-end gap-3 pt-1">
                                            <x-ui.button type="button" color="secondary" x-on:click="refundModalOpen = false">Cancel</x-ui.button>
                                            <x-ui.button type="submit" color="dark">Mark complete</x-ui.button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            <div class="hidden md:block">
                <x-ui.table variant="listing">
                    <x-slot:header>
                        <x-ui.list-heading label="Refund Payment" />
                        <x-ui.list-heading label="Details" />
                        <x-ui.list-heading class="text-center!" label="Amount" />
                        <x-ui.list-heading class="text-center!" label="Status" />
                        <x-ui.list-heading class="text-center!" label="Actions" />
                    </x-slot:header>
                    <x-slot:body>
                        @foreach($manualRefunds as $manualRefund)
                            @php
                                $ticket = $manualRefund->ticket;
                                $invoice = $manualRefund->invoice;
                                $order = $invoice?->storeOrders?->first();
                                $payment = $manualRefund->customerPayment;
                        $statusKey = $manualRefund->isResolvedByCreditReuse()
                            ? \App\Models\SquareRefundOperation::STATUS_COMPLETED
                            : (string) $manualRefund->status;
                        $statusLabel = match ($statusKey) {
                            \App\Models\SquareRefundOperation::STATUS_PENDING => 'Pending',
                            \App\Models\SquareRefundOperation::STATUS_COMPLETED => 'Completed',
                            \App\Models\SquareRefundOperation::STATUS_FAILED => 'Failed',
                            \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED => 'Manual',
                            default => ucfirst(str_replace(' required', '', str_replace('_', ' ', $statusKey))),
                        };
                        $statusTone = match ($statusKey) {
                            \App\Models\SquareRefundOperation::STATUS_PENDING => 'sky',
                            \App\Models\SquareRefundOperation::STATUS_COMPLETED => 'success',
                            \App\Models\SquareRefundOperation::STATUS_FAILED => 'danger',
                            \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED => 'warning',
                            default => 'gray',
                        };
                        $needsManualAction = in_array($statusKey, [
                            \App\Models\SquareRefundOperation::STATUS_FAILED,
                            \App\Models\SquareRefundOperation::STATUS_MANUAL_REQUIRED,
                        ], true);
                                $alertSilenced = $needsManualAction && $manualRefund->notification_silenced_at !== null;
                                $ticketReference = (string) ($ticket?->reference_code ?: ($ticket?->id ? '#'.$ticket->id : '-'));
                                $invoiceNumber = (string) ($invoice?->invoice_number ?: '-');
                                $orderNumber = $order?->order_number ? '#'.$order->order_number : '-';
                                $customerName = trim((string) (($invoice?->billing_name ?? '') ?: ($payment?->user?->getName() ?? '')));
                                $customerEmail = trim((string) ($invoice?->billing_email ?? $payment?->user?->email ?? ''));
                        $paymentUrl = $payment ? route('admin.payment.edit', $payment) : null;
                        $invoiceUrl = $invoice ? route('admin.invoice.edit', $invoice) : null;
                        $workshopUrl = $ticket?->workshop ? route('admin.workshop.tickets', $ticket->workshop) : null;
                        $orderUrl = $order ? route('admin.shop.order.edit', $order) : null;
                        $markCompletedUrl = route('admin.payment.refunds.complete', $manualRefund);
                        $silenceAlertUrl = route($alertSilenced ? 'admin.payment.refunds.restore-alert' : 'admin.payment.refunds.silence-alert', $manualRefund);
                        $refundAmount = round($manualRefund->unresolvedCents() / 100, 2);
                        $refundReceivedOn = now()->format('Y-m-d\TH:i');
                        $refundPaymentId = (int) data_get($manualRefund->payload, 'manual_refund.refund_payment_id', 0);
                        if ($refundPaymentId <= 0 && $payment) {
                            $refundPaymentId = (int) optional($payment->refunds->sortByDesc(fn ($refund) => optional($refund->received_on)->timestamp ?? optional($refund->created_at)->timestamp ?? 0)->first())->id;
                        }
                        $displayNumber = $refundPaymentId > 0 ? $refundPaymentId : $manualRefund->id;
                        $queueNumber = '#'.$manualRefund->id;
                        $resolutionLabel = match ((string) data_get($manualRefund->payload, 'manual_refund.resolution', '')) {
                            'credit_retained' => 'Left as account credit',
                            'refund_paid_out' => $refundPaymentId > 0 ? 'Refund payment #'.$refundPaymentId : 'Refund paid out',
                            default => '',
                        };
                        $defaultReason = trim((string) $manualRefund->failure_message);
                        $defaultReason = $defaultReason !== ''
                            ? 'Square refund failed for refund queue item #'.((int) $manualRefund->id).($payment ? ' (payment #'.((int) $payment->id).($payment->square_payment_id ? ' Square payment '.(string) $payment->square_payment_id : '').')' : '').': '.$defaultReason
                            : 'Manual refund recorded for refund queue item #'.((int) $manualRefund->id).($payment ? ' (payment #'.((int) $payment->id).($payment->square_payment_id ? ' Square payment '.(string) $payment->square_payment_id : '').')' : '');
                        if ($payment && $refundPaymentId > 0) {
                            $paymentUrl = route('admin.payment.edit', ['payment' => $payment, 'highlight_refund' => $refundPaymentId]);
                        }
                    @endphp
                            <tr x-data="{ refundModalOpen: false, leaveAsCredit: false }">
                                <td class="align-top">
                                    <div class="whitespace-nowrap font-semibold">{{ $displayNumber }}</div>
                                    <div class="text-xs text-gray-500"><x-ui.date-time>{{ $manualRefund->created_at?->format('M j, Y g:i a') ?? '-' }}</x-ui.date-time></div>
                                </td>
                                <td class="align-top">
                                    <div class="font-medium text-gray-900">
                                        @if($ticketReference !== '-')
                                            <a href="{{ $workshopUrl ?? $invoiceUrl ?? '#' }}" class="text-primary-color hover:underline">{{ $ticketReference }}</a>
                                        @elseif($orderNumber !== '-')
                                            <a href="{{ $orderUrl ?? $invoiceUrl ?? '#' }}" class="text-primary-color hover:underline">Order {{ $orderNumber }}</a>
                                        @else
                                            -
                                        @endif
                                    </div>
                                    <div class="text-xs text-gray-600">
                                        @if($invoiceUrl)
                                            <a href="{{ $invoiceUrl }}" class="text-primary-color hover:underline">Invoice #{{ $invoiceNumber }}</a>
                                        @else
                                            Invoice #{{ $invoiceNumber }}
                                        @endif
                                    </div>
                                    @if($orderNumber !== '-')
                                        <div class="text-xs text-gray-600">
                                            @if($orderUrl)
                                                <a href="{{ $orderUrl }}" class="text-primary-color hover:underline">Order {{ $orderNumber }}</a>
                                            @else
                                                Order {{ $orderNumber }}
                                            @endif
                                        </div>
                                    @endif
                                    @if($customerName !== '' || $customerEmail !== '')
                                        <div class="text-xs text-gray-600">
                                            {{ $customerName !== '' ? $customerName : 'Customer' }}
                                            @if($customerEmail !== '')
                                                ({{ $customerEmail }})
                                            @endif
                                        </div>
                                    @endif
                                    @if($needsManualAction && trim((string) $manualRefund->failure_message) !== '')
                                        <div class="mt-1 text-xs text-amber-700">{{ $manualRefund->failure_message }}</div>
                                    @endif
                                </td>
                                <td class="align-top text-center!">
                                    @if((int) $manualRefund->credit_reused_cents > 0)
                                        <div class="font-semibold text-gray-950">Remaining: {{ money($needsManualAction ? $refundAmount : 0) }}</div>
                                        <div class="text-xs text-gray-600">Originally requested: {{ money(((int) $manualRefund->requested_cents) / 100) }}</div>
                                    @else
                                        <div class="font-semibold text-gray-950">{{ money(((int) $manualRefund->requested_cents) / 100) }}</div>
                                    @endif
                                @if((int) $manualRefund->refunded_cents > 0)
                                    <div class="text-xs text-gray-600">Refunded: {{ money(((int) $manualRefund->refunded_cents) / 100) }}</div>
                                @endif
                                @if((int) $manualRefund->credit_reused_cents > 0)
                                    <div class="text-xs font-medium text-gray-600">
                                        Credit used: {{ money($manualRefund->credit_reused_cents / 100) }}
                                        @foreach($manualRefund->credit_reuse_invoice_ids ?? [] as $creditInvoiceId)
                                            @if($creditInvoice = $creditInvoicesById->get((int) $creditInvoiceId))
                                                <a class="text-primary-color hover:underline" href="{{ route('admin.invoice.edit', $creditInvoice) }}">View invoice #{{ $creditInvoice->invoice_number }}</a>
                                            @endif
                                        @endforeach
                                    </div>
                                @endif
                                @if($resolutionLabel !== '')
                                    <div class="mt-1 text-xs font-medium text-gray-600">{{ $resolutionLabel }}</div>
                                @endif
                                @if($payment)
                                    <div class="mt-1 text-xs text-gray-600">Payment #{{ $payment->id }}</div>
                                @endif
                                </td>
                                <td class="align-top text-center!">
                                    <div class="flex flex-col items-center gap-1">
                                        <x-ui.badge :color="$statusTone" size="xs">{{ $statusLabel }}</x-ui.badge>
                                        @if($alertSilenced)
                                            <div class="text-xs text-slate-500"><i class="fa-solid fa-bell-slash mr-1" aria-hidden="true"></i>Alert silenced</div>
                                        @endif
                                    </div>
                                </td>
                                <td class="align-top">
                                    <x-ui.row-actions class="whitespace-nowrap">
                                        @if($paymentUrl)
                                            <x-ui.row-action label="Open payment" icon="fa-solid fa-pen-to-square" tone="primary" href="{{ $paymentUrl }}" />
                                        @endif
                                        @if($invoiceUrl)
                                            <x-ui.row-action label="Open invoice" icon="fa-regular fa-file-lines" tone="neutral" href="{{ $invoiceUrl }}" />
                                        @endif
                                        @if($workshopUrl)
                                            <x-ui.row-action label="Open workshop tickets" icon="fa-solid fa-ticket" tone="neutral" href="{{ $workshopUrl }}" />
                                        @endif
                                        @if($needsManualAction)
                                            <x-ui.row-action label="Resolve refund" icon="fa-solid fa-money-bill-transfer" tone="primary" type="button" x-on:click="$SM.setDataValues($el, { leaveAsCredit: false, refundModalOpen: true })" />
                                            <form method="POST" action="{{ $silenceAlertUrl }}">
                                                @csrf
                                                <x-ui.row-action
                                                    :label="$alertSilenced ? 'Restore alert' : 'Silence alert'"
                                                    :icon="$alertSilenced ? 'fa-solid fa-bell' : 'fa-solid fa-bell-slash'"
                                                    :tone="$alertSilenced ? 'warning' : 'neutral'"
                                                    type="submit"
                                                />
                                            </form>
                                        @endif
                                    </x-ui.row-actions>
                                    @if($needsManualAction)
                                        <div
                                            x-cloak
                                            x-show="refundModalOpen"
                                            x-on:keydown.escape.window="refundModalOpen = false"
                                            class="fixed inset-0 z-220 flex items-center justify-center p-4"
                                            role="dialog"
                                            aria-modal="true"
                                        >
                                            <div class="absolute inset-0 bg-black/40" @click="refundModalOpen = false"></div>
                                            <div class="relative w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl">
                                                <div class="mb-4 flex items-start justify-between gap-4">
                                                    <div>
                                                        <h3 class="text-lg font-semibold text-gray-950">Record manual refund</h3>
                                                        <p class="text-sm text-gray-600">Mark this item complete and record the actual refund details.</p>
                                                    </div>
                                                    <x-ui.row-action label="Close dialog" icon="fa-solid fa-xmark" tone="neutral" type="button" x-on:click="refundModalOpen = false" />
                                                </div>

                                                <form
                                                    method="POST"
                                                    action="{{ $markCompletedUrl }}"
                                                    class="space-y-4"
                                                    x-data
                                                    x-on:submit.prevent="$el.submit()"
                                                >
                                                    @csrf
                                                    <input type="hidden" name="amount" value="{{ number_format($refundAmount, 2, '.', '') }}">
                                                    <label class="flex items-start gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                                                        <x-ui.checkbox bare small name="leave_as_credit" value="1" x-model="leaveAsCredit" class="mt-1" />
                                                        <span>
                                                            <span class="block text-sm font-semibold text-gray-900">No refund, leave as account credit</span>
                                                            <span class="block text-xs text-gray-600">Use this when the amount should remain on the customer account instead of being paid out.</span>
                                                        </span>
                                                    </label>

                                                    <div x-show="!leaveAsCredit" x-cloak class="space-y-4">
                                                        <x-ui.select label="Refund Method" name="payment_method">
                                                            <option value="{{ \App\Models\Payment::PAYMENT_METHOD_CASH }}">Cash</option>
                                                            <option value="{{ \App\Models\Payment::PAYMENT_METHOD_BANK_TRANSFER }}" selected>Bank Transfer</option>
                                                        </x-ui.select>
                                                        <x-ui.input type="datetime-local" label="Refund Date/Time" name="received_on" value="{{ $refundReceivedOn }}" />
                                                        <x-ui.input label="Transfer / Cash Reference" name="reference" value="" info="Optional receipt number, transfer note, or cash reference." />
                                                    </div>
                                                    <x-ui.input label="Internal Notes" name="reason" value="{{ $defaultReason }}" />

                                                    <div class="flex justify-end gap-3 pt-1">
                                                        <x-ui.button type="button" color="secondary" x-on:click="refundModalOpen = false">Cancel</x-ui.button>
                                                        <x-ui.button type="submit" color="dark">Mark complete</x-ui.button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-slot:body>
                </x-ui.table>
            </div>

            <x-ui.list-pagination :paginator="$manualRefunds" />
        @endif

        </x-ui.dynamic-list>
    </x-container>
</x-layout>
