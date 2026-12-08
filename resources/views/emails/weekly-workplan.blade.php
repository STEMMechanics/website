@component('mail::message')
<div style="margin:0 0 18px; color:#0f172a; font-size:32px; line-height:1.15; font-weight:800;">Fortnightly Workplan</div>

Your plan for **{{ $workplan['weekStart']->format('D j M') }}–{{ $workplan['weekEnd']->format('D j M Y') }}**.

@if($workplan['scheduledInvoices']->isNotEmpty() || $workplan['dueInvoices']->isNotEmpty() || $workplan['workshops']->isNotEmpty() || $workplan['reminders']->isNotEmpty())
<div style="margin:28px 0 14px; padding-bottom:8px; border-bottom:2px solid #0ea5e9; color:#0f172a; font-size:24px; line-height:1.2; font-weight:800;">Scheduled this fortnight</div>

@if($workplan['scheduledInvoices']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Invoices to be sent ({{ $workplan['scheduledInvoices']->count() }})</div>

@foreach($workplan['scheduledInvoices'] as $invoice)
- **{{ $invoice->issue_date->format('D j M') }}:** [{{ $invoice->invoice_number }} – {{ $invoice->user?->getName() ?: $invoice->billing_name }}]({{ route('admin.invoice.edit', $invoice) }}) ({{ money((float) $invoice->total_amount) }})
@endforeach
@endif

@if($workplan['dueInvoices']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Invoices due for payment ({{ $workplan['dueInvoices']->count() }})</div>

@foreach($workplan['dueInvoices'] as $invoice)
- **Due {{ $invoice->due_date->format('D j M') }}:** [{{ $invoice->invoice_number }} – {{ $invoice->user?->getName() ?: $invoice->billing_name }}]({{ route('admin.invoice.edit', $invoice) }}) ({{ money((float) $invoice->displayOutstandingAmount()) }} outstanding)
@endforeach
@endif

@if($workplan['workshops']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Workshops ({{ $workplan['workshops']->count() }})</div>

@foreach($workplan['workshops'] as $workshop)
- **{{ $workshop->starts_at?->format('D j M, g:ia') }}:** [{{ $workshop->title }}]({{ route('admin.workshop.edit', $workshop) }}) · {{ $workshop->getLocationName() ?: 'Location not set' }}
@endforeach
@endif

@if($workplan['reminders']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Workshop tasks and reminders ({{ $workplan['reminders']->count() }})</div>

@foreach($workplan['reminders'] as $reminder)
@php($reminderTaskName = (string) str($reminder->subject)->after('Workshop task: ')->before(' — '))
@php($reminderWorkshopName = $reminder->remindable instanceof \App\Models\Workshop ? $reminder->remindable->title : '')
@php($reminderWorkshopLocation = $reminder->remindable instanceof \App\Models\Workshop ? trim((string) $reminder->remindable->getLocationName()) : '')
- **{{ $reminder->scheduled_at->format('D j M, g:ia') }}:** [{{ $reminderWorkshopName !== '' ? $reminderWorkshopName.' · '.$reminderTaskName : $reminder->subject }}]({{ $reminder->action_url }}){{ $reminderWorkshopLocation !== '' ? ' · '.$reminderWorkshopLocation : '' }}
@endforeach
@endif
@endif

<div style="margin:26px 0 12px; padding-bottom:7px; border-bottom:2px solid #8b5cf6; color:#6d28d9; font-size:22px; line-height:1.2; font-weight:800;">Next newsletter</div>

Scheduled for **{{ $workplan['newsletter']['sendAt']->format('D j M, g:ia') }}**.

- **Subject:** {{ $workplan['newsletter']['subject'] }}
- **Heading:** {{ $workplan['newsletter']['heading'] }}
- **Introduction:** {{ $workplan['newsletter']['introduction'] }}

@if($workplan['newsletter']['workshops']->isNotEmpty())
**Workshops ({{ $workplan['newsletter']['workshops']->count() }})**
@foreach($workplan['newsletter']['workshops'] as $workshop)
- [{{ $workshop->title }}]({{ route('admin.workshop.edit', $workshop) }}) — {{ $workshop->starts_at?->format('D j M, g:ia') }} · {{ $workshop->getLocationName() ?: 'Location not set' }}
@endforeach
@endif

@if($workplan['newsletter']['storeSections']->isNotEmpty())
**Store sections ({{ $workplan['newsletter']['storeSections']->count() }})**
@foreach($workplan['newsletter']['storeSections'] as $section)
- **{{ $section['title'] }}:** {{ collect($section['products'] ?? [])->pluck('title')->join(', ') ?: 'No products selected' }}
@endforeach
@endif

[Review or change the newsletter]({{ route('admin.subscription.index') }}) before it is sent. Its subject, heading and content order remain locked unless an administrator changes them.

@if($workplan['quotes']->isNotEmpty() || $workplan['orders']->isNotEmpty() || $workplan['lowStock']->isNotEmpty() || $workplan['interests']->isNotEmpty() || $workplan['openEnquiries']->isNotEmpty() || $workplan['overdue']->isNotEmpty() || $workplan['pendingTransfers']->isNotEmpty() || ($workplan['squarePaymentsToReview'] ?? 0) > 0 || ($workplan['websiteSecurityWarnings'] ?? 0) > 0)
<div style="margin:30px 0 14px; padding-bottom:8px; border-bottom:2px solid #f59e0b; color:#0f172a; font-size:24px; line-height:1.2; font-weight:800;">Follow up</div>

@if($workplan['quotes']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Open quotes ({{ $workplan['quotes']->count() }})</div>

@foreach($workplan['quotes'] as $quote)
- [{{ $quote->quote_number }} – {{ $quote->user?->getName() }}]({{ route('admin.quote.edit', $quote) }}), {{ money((float) $quote->total_amount) }}, last updated {{ $quote->updated_at->diffForHumans() }}
@endforeach
@endif

@if($workplan['orders']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Orders needing attention ({{ $workplan['orders']->count() }})</div>

@foreach($workplan['orders'] as $order)
- [{{ $order->order_number }} – {{ $order->user?->getName() ?: $order->billing_name }}]({{ route('admin.shop.order.edit', $order) }}), {{ $order->statusLabel() }} · {{ money((float) $order->total_amount) }}
@endforeach
@endif

@if($workplan['lowStock']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Stock to replenish ({{ $workplan['lowStock']->count() }})</div>

@foreach($workplan['lowStock'] as $stock)
- [{{ $stock['title'] }}]({{ route('admin.shop.product.edit', $stock['product_id']) }}) — {{ $stock['available'] === 0 ? 'Out of stock' : $stock['available'].' remaining' }}{{ $stock['shared'] ? ' (shared stock)' : '' }}@if($stock['threshold'] !== null), low-stock threshold {{ $stock['threshold'] }}@endif
@endforeach
@endif

@if($workplan['interests']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Workshop interest without a booking ({{ $workplan['interests']->count() }} workshops)</div>

@foreach($workplan['interests'] as $interestGroup)
- **{{ $interestGroup['workshop']->title }}** · {{ $interestGroup['workshop']->getLocationName() ?: 'Location not set' }}
@foreach($interestGroup['interests'] as $interest)
  - {{ $interest->name }} ({{ $interest->email }})
@endforeach
@endforeach
@endif

@if($workplan['openEnquiries']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Recent website enquiries ({{ $workplan['openEnquiries']->count() }})</div>

@foreach($workplan['openEnquiries'] as $enquiry)
- [{{ $enquiry->name }} – {{ $enquiry->subject }}](mailto:{{ $enquiry->email }}), received {{ $enquiry->created_at->diffForHumans() }}
@endforeach
@endif

@if($workplan['overdue']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Overdue invoices ({{ $workplan['overdue']->count() }})</div>

@foreach($workplan['overdue'] as $invoice)
- [{{ $invoice->invoice_number }} – {{ $invoice->user?->getName() ?: $invoice->billing_name }}]({{ route('admin.invoice.edit', $invoice) }}), {{ money((float) $invoice->displayOutstandingAmount()) }}, due {{ $invoice->due_date?->format('j M') }}
@endforeach
@endif

@if(($workplan['websiteSecurityWarnings'] ?? 0) > 0)
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Website security warnings ({{ $workplan['websiteSecurityWarnings'] }})</div>

[Review website security]({{ route('admin.server.security.index', ['severity' => 'warning']) }})
@endif

@if(($workplan['squarePaymentsToReview'] ?? 0) > 0)
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Square payments to review ({{ $workplan['squarePaymentsToReview'] }})</div>

[Review completed Square payments that need allocating]({{ $workplan['squarePaymentReviewUrl'] }})
@endif

@if($workplan['pendingTransfers']->isNotEmpty())
<div style="margin:22px 0 10px; color:#334155; font-size:18px; line-height:1.3; font-weight:800;">Pending bank transfers ({{ $workplan['pendingTransfers']->count() }})</div>

@foreach($workplan['pendingTransfers'] as $payment)
- [{{ $payment->user?->getName() ?: 'Unknown customer' }}]({{ route('admin.payment.edit', $payment) }}), {{ money((float) $payment->total_amount) }}, received {{ $payment->received_on?->diffForHumans() }}
@endforeach
@endif
@endif

<div style="margin:30px 0 14px; padding-bottom:8px; border-bottom:2px solid #10b981; color:#0f172a; font-size:24px; line-height:1.2; font-weight:800;">Last fortnight at a glance</div>

- Page views: **{{ number_format($workplan['stats']['page_views']) }}** ({{ $workplan['websiteChanges']['page_views']['label'] }})
- Unique visitors: **{{ number_format($workplan['stats']['visitors']) }}** ({{ $workplan['websiteChanges']['visitors']['label'] }})
- Store and product views: **{{ number_format($workplan['stats']['store_views']) }}** ({{ $workplan['websiteChanges']['store_views']['label'] }})
- Workshop views: **{{ number_format($workplan['stats']['workshop_views']) }}** ({{ $workplan['websiteChanges']['workshop_views']['label'] }})
- Store orders: **{{ number_format($workplan['stats']['orders']) }}**
- Workshop tickets sold: **{{ number_format($workplan['stats']['tickets_sold']) }}**
- Income: **{{ money($workplan['stats']['income']) }}**
- Expenses: **{{ money($workplan['stats']['expenses']) }}**
- Refunds: **{{ money($workplan['stats']['refunds']) }}**

@component('mail::button', ['url' => route('admin.dashboard')])
Open admin dashboard
@endcomponent
@endcomponent
