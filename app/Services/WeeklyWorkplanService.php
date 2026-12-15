<?php

namespace App\Services;

use App\Mail\UpcomingWorkshops;
use App\Models\AnalyticsEvent;
use App\Models\ContactEnquiry;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Reminder;
use App\Models\SecurityEvent;
use App\Models\StoreOrder;
use App\Models\Ticket;
use App\Models\Workshop;
use App\Models\WorkshopInterest;
use App\Support\NewsletterSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WeeklyWorkplanService
{
    public function build(bool $hideAdminInterests = false): array
    {
        $weekStart = today();
        $weekEnd = today()->addWeek()->endOfWeek(Carbon::SATURDAY);
        $lastStart = today()->subWeeks(2);
        $lastEnd = today()->subDay()->endOfDay();
        $previousStart = today()->subWeeks(4);
        $previousEnd = $lastStart->copy()->subDay()->endOfDay();

        $scheduledInvoices = Invoice::query()->where('scheduled_email', true)->where('status', Invoice::STATUS_DRAFT)
            ->whereBetween('issue_date', [$weekStart, $weekEnd])->with('user')->orderBy('issue_date')->get();
        $dueInvoices = Invoice::query()->whereIn('status', [Invoice::STATUS_ISSUED, Invoice::STATUS_SENT])
            ->whereBetween('due_date', [$weekStart, $weekEnd])->where('total_amount', '>', 0)
            ->with('user')->orderBy('due_date')->get();
        $workshops = Workshop::query()->whereBetween('starts_at', [$weekStart, $weekEnd->copy()->endOfDay()])
            ->whereIn('status', ['open', 'scheduled'])
            ->with('location')->orderBy('starts_at')->get();
        $reminders = Reminder::query()->where(fn ($query) => $query->where('status', Reminder::STATUS_PENDING)
            ->orWhere('kind', ReminderService::WORKSHOP_TASK_KIND))
            ->where(function ($query): void {
                $query->where('kind', '!=', ReminderService::WORKSHOP_TASK_KIND)
                    ->orWhereHasMorph('remindable', [Workshop::class], fn ($query) => $query->where('status', '!=', 'cancelled'));
            })
            ->whereBetween('scheduled_at', [$weekStart, $weekEnd->copy()->endOfDay()])->with('remindable')->orderBy('scheduled_at')->get()
            ->filter(fn (Reminder $reminder) => $reminder->status === Reminder::STATUS_PENDING || $reminder->isCompletedWorkshopTask())
            ->unique(fn (Reminder $reminder) => $reminder->kind === ReminderService::WORKSHOP_TASK_KIND ? $reminder->remindable_id.':'.$reminder->source_id : 'reminder:'.$reminder->id)->values();
        $quotes = Quote::query()->whereIn('status', [Quote::STATUS_OPEN, Quote::STATUS_AWAITING_DECISION])
            ->whereNotNull('follow_up_at')->whereDate('follow_up_at', '<=', today())
            ->with('user')->orderBy('follow_up_at')->limit(10)->get();
        $orders = StoreOrder::query()->where(function ($query): void {
            $query->whereIn('status', StoreOrder::ACTION_REQUIRED_STATUSES)
                ->orWhere(fn ($query) => $query->where('status', StoreOrder::STATUS_PENDING_PAYMENT)->where('created_at', '<', now()->subDay()));
        })->with(['user', 'items'])->orderBy('created_at')->get();
        $lowStock = $this->lowStock();
        $interests = WorkshopInterest::query()
            ->when($hideAdminInterests, fn ($query) => $query->whereDoesntHave(
                'user.groups',
                fn ($groups) => $groups->where('slug', 'admin'),
            ))
            ->where('created_at', '>=', now()->subDays(30))
            ->whereHas('workshop', fn ($query) => $query
                ->where('status', 'open')
                ->where('starts_at', '>=', now()))
            ->with(['workshop.location'])
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('tickets')
                    ->whereColumn('tickets.workshop_id', 'workshop_interests.workshop_id')
                    ->whereColumn('tickets.email', 'workshop_interests.email')
                    ->whereIn('tickets.status', Ticket::activePurchasedStatuses());
            })
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('workshop_id')
            ->map(fn (Collection $workshopInterests): array => [
                'workshop' => $workshopInterests->first()->workshop,
                'interests' => $workshopInterests->values(),
            ])
            ->sortByDesc(fn (array $group): int => $group['interests']->first()?->created_at?->getTimestamp() ?? 0)
            ->take(10)
            ->values();
        $overdue = Invoice::query()->whereIn('status', [Invoice::STATUS_ISSUED, Invoice::STATUS_SENT, Invoice::STATUS_OVERDUE])
            ->whereDate('due_date', '<', today())->where('total_amount', '>', 0)->with('user')->orderBy('due_date')->limit(10)->get();
        $dashboardEnquiries = ContactEnquiry::query()->where('created_at', '>=', now()->subDays(30))
            ->where(fn ($query) => $query->whereNull('completed_at')->orWhere('completed_at', '>', now()->subDays(2)))
            ->orderByDesc('created_at')->limit(10)->get();
        $openEnquiries = ContactEnquiry::query()->where('created_at', '>=', now()->subDays(30))
            ->whereNull('completed_at')->orderByDesc('created_at')->limit(10)->get();
        $pendingTransfers = Payment::query()->pendingBankTransfers()->where('received_on', '<', now()->subDays(2))
            ->with('user')->orderBy('received_on')->limit(10)->get();
        $squareReview = app(SquarePaymentReview::class);
        $squarePaymentsToReview = $squareReview->count();
        $squarePaymentReviewUrl = $squareReview->url();
        $websiteSecurityWarnings = SecurityEvent::query()->where('severity', 'warning')
            ->where('created_at', '>=', now()->subDays(7))->count();
        $newsletter = $this->newsletterPreview();
        $stats = [
            'page_views' => AnalyticsEvent::query()->where('event_type', AnalyticsEvent::TYPE_PAGE_VIEW)->whereBetween('created_at', [$lastStart, $lastEnd])->count(),
            'visitors' => AnalyticsEvent::query()->whereBetween('created_at', [$lastStart, $lastEnd])->whereNotNull('visitor_hash')->distinct('visitor_hash')->count('visitor_hash'),
            'store_views' => AnalyticsEvent::query()->whereIn('route_name', ['shop.index', 'shop.product.show'])->whereBetween('created_at', [$lastStart, $lastEnd])->count(),
            'workshop_views' => AnalyticsEvent::query()->whereIn('route_name', ['workshop.index', 'workshop.show'])->whereBetween('created_at', [$lastStart, $lastEnd])->count(),
            'tickets_sold' => Ticket::query()->whereBetween('created_at', [$lastStart, $lastEnd])->whereIn('status', Ticket::activePurchasedStatuses())->count(),
            'orders' => StoreOrder::query()->whereBetween('created_at', [$lastStart, $lastEnd])->where('status', '!=', StoreOrder::STATUS_CANCELLED)->count(),
            'income' => (float) Payment::query()->withoutIgnoredSquarePayments()->where('kind', Payment::KIND_PAYMENT)->whereBetween('received_on', [$lastStart, $lastEnd])->sum('total_amount'),
            'refunds' => abs((float) Payment::query()->withoutIgnoredSquarePayments()->where('kind', Payment::KIND_REFUND)->whereBetween('received_on', [$lastStart, $lastEnd])->sum('total_amount')),
            'expenses' => (float) Expense::query()->whereBetween('paid_on', [$lastStart, $lastEnd])->sum('total_amount'),
        ];
        $previousWebsiteStats = [
            'page_views' => AnalyticsEvent::query()->where('event_type', AnalyticsEvent::TYPE_PAGE_VIEW)->whereBetween('created_at', [$previousStart, $previousEnd])->count(),
            'visitors' => AnalyticsEvent::query()->whereBetween('created_at', [$previousStart, $previousEnd])->whereNotNull('visitor_hash')->distinct('visitor_hash')->count('visitor_hash'),
            'store_views' => AnalyticsEvent::query()->whereIn('route_name', ['shop.index', 'shop.product.show'])->whereBetween('created_at', [$previousStart, $previousEnd])->count(),
            'workshop_views' => AnalyticsEvent::query()->whereIn('route_name', ['workshop.index', 'workshop.show'])->whereBetween('created_at', [$previousStart, $previousEnd])->count(),
        ];
        $websiteChanges = collect($previousWebsiteStats)->mapWithKeys(fn (int $previous, string $key): array => [
            $key => $this->percentageChange((int) $stats[$key], $previous),
        ])->all();

        return compact('weekStart', 'weekEnd', 'scheduledInvoices', 'dueInvoices', 'workshops', 'reminders', 'quotes', 'orders', 'interests', 'overdue', 'dashboardEnquiries', 'openEnquiries', 'pendingTransfers', 'squarePaymentsToReview', 'squarePaymentReviewUrl', 'websiteSecurityWarnings', 'newsletter', 'lowStock') + [
            'stats' => $stats,
            'websiteChanges' => $websiteChanges,
        ];
    }

    private function lowStock(): Collection
    {
        $rows = collect();
        Product::query()->active()->physical()->with('variants')
            ->chunkById(200, function ($products) use ($rows): void {
                foreach ($products as $product) {
                    $selections = [[
                        'title' => $product->shared_inventory ? $product->title : $product->displayTitle(),
                        'available' => $product->inventory_quantity,
                        'threshold' => $product->effectiveLowStockThreshold(),
                    ]];
                    if (! $product->shared_inventory) {
                        foreach ($product->variants->where('is_active', true) as $variant) {
                            $variant->setRelation('product', $product);
                            $selections[] = [
                                'title' => $product->displayTitle($variant),
                                'available' => $variant->availableInventory(),
                                'threshold' => $variant->effectiveLowStockThreshold(),
                            ];
                        }
                    }
                    foreach ($selections as $selection) {
                        if ($selection['available'] === null) {
                            continue;
                        }
                        $available = max(0, (int) $selection['available']);
                        if ($available > 0 && ($selection['threshold'] === null || $available > $selection['threshold'])) {
                            continue;
                        }
                        $rows->push(array_merge($selection, [
                            'product_id' => $product->id,
                            'available' => $available,
                            'shared' => (bool) $product->shared_inventory,
                        ]));
                    }
                }
            });

        return $rows->sortBy([['available', 'asc'], ['title', 'asc']])->values();
    }

    /** @return array{percentage: float, label: string, direction: string} */
    private function percentageChange(int $current, int $previous): array
    {
        $percentage = $previous === 0
            ? ($current === 0 ? 0.0 : 100.0)
            : round((($current - $previous) / $previous) * 100, 1);
        $direction = $percentage > 0 ? 'growth' : ($percentage < 0 ? 'decline' : 'neutral');

        return [
            'percentage' => $percentage,
            'label' => $direction === 'neutral'
                ? '0% - no change'
                : number_format(abs($percentage), 1).'% '.$direction,
            'direction' => $direction,
        ];
    }

    /** @return array<string, mixed> */
    private function newsletterPreview(): array
    {
        $sendAt = app(NewsletterWorkshopSelectionService::class)->nextRelease();
        $newsletter = new UpcomingWorkshops('', 'Upcoming Workshops 🌟', releaseAt: $sendAt);
        $workshops = $newsletter->workshops->concat($newsletter->onlineWorkshops)->sortBy('starts_at')->values();
        $storeSections = collect($newsletter->storePromotion['sections'] ?? []);
        $workshopSection = collect([[
            'type' => 'workshops',
            'title' => 'Workshops',
            'items' => $workshops,
        ]]);
        $productSections = $storeSections->map(fn (array $section): array => [
            'type' => 'store',
            'title' => $section['title'],
            'items' => collect($section['products'] ?? []),
        ]);

        return [
            'sendingEnabled' => NewsletterSending::isEnabled(),
            'sendAt' => $sendAt,
            'subject' => $newsletter->heroSubject ?: $newsletter->subject,
            'heading' => $newsletter->heroHeader,
            'introduction' => $newsletter->heroCta,
            'workshops' => $workshops,
            'storeSections' => $storeSections,
            'contentSections' => $newsletter->contentOrder === 'store'
                ? $productSections->concat($workshopSection)
                : $workshopSection->concat($productSections),
        ];
    }
}
