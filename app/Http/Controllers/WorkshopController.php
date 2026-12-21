<?php

namespace App\Http\Controllers;

use App\Helpers;
use App\Jobs\SendEmail;
use App\Mail\FinanceDocumentPdf;
use App\Mail\PaymentReceiptPdf;
use App\Mail\WorkshopInterestAdminNotification;
use App\Mail\WorkshopTicketBroadcast;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Location;
use App\Models\Media;
use App\Models\Payment;
use App\Models\PickListTemplate;
use App\Models\SiteOption;
use App\Models\TaxAdjustment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Workshop;
use App\Models\WorkshopAttendance;
use App\Models\WorkshopCategory;
use App\Models\WorkshopInterest;
use App\Services\AccountCreditService;
use App\Services\AdminWorkshopTicketService;
use App\Services\DocumentNumberService;
use App\Services\Finance\GstRate;
use App\Services\Finance\PricingVersion;
use App\Services\ManualWorkshopTicketEmailService;
use App\Services\MediaImageEditor;
use App\Services\ReminderService;
use App\Services\SiteListControls;
use App\Services\SmsFlowMessageService;
use App\Services\SmsFlowService;
use App\Services\SquareApiService;
use App\Services\WorkshopActionAttention;
use App\Services\WorkshopBlueprintService;
use App\Services\WorkshopCourseSettings;
use App\Services\WorkshopFollowUp;
use App\Services\WorkshopPickListService;
use App\Services\WorkshopRecommendationService;
use App\Services\WorkshopSessionAttendance;
use App\Services\WorkshopTicketService;
use App\Support\CsvPhoneNumber;
use App\Support\ListPageSize;
use Barryvdh\DomPDF\Facade\Pdf as DomPdf;
use Barryvdh\DomPDF\PDF;
use Carbon\Carbon;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class WorkshopController extends Controller
{
    private const ATTENDANCE_PAYMENT_METHOD_COMP = 'comp';

    private const WORKSHOP_FEED_CANCELLED_RETENTION_DAYS = 30;

    private const WORKSHOP_FEED_CANCELLED_LIMIT = 20;

    private const WORKSHOP_FEED_UPCOMING_LIMIT = 20;

    private const SCHOOL_HOLIDAYS_OPTION = 'workshops.school-holidays';

    private const SCHOOL_HOLIDAYS_LABEL_OPTION = 'workshops.school-holidays-label';

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): View
    {
        return $this->renderPublicWorkshopIndex($request, false);
    }

    /**
     * Display a listing of the resource.
     */
    public function past_index(Request $request): View
    {
        return $this->renderPublicWorkshopIndex($request, true);
    }

    public function feed(): Response
    {
        $upcoming = $this->publicWorkshopListingQuery(false)
            ->where('status', '!=', 'cancelled')
            ->limit(self::WORKSHOP_FEED_UPCOMING_LIMIT)
            ->get();

        $recentlyCancelled = $this->publicWorkshopFeedQuery()
            ->where('status', 'cancelled')
            ->where('updated_at', '>=', now()->subDays(self::WORKSHOP_FEED_CANCELLED_RETENTION_DAYS))
            ->orderByDesc('updated_at')
            ->limit(self::WORKSHOP_FEED_CANCELLED_LIMIT)
            ->get();

        $workshops = $upcoming
            ->concat($recentlyCancelled)
            ->unique('id')
            ->values()
            ->map(fn (Workshop $workshop): array => $this->workshopFeedItem($workshop));

        return response()
            ->view('workshop.feed', [
                'generatedAt' => now(),
                'items' => $workshops,
            ])
            ->header('Content-Type', 'application/rss+xml; charset=UTF-8');
    }

    /**
     * Display a listing of the resource.
     */
    public function admin_index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $view = trim((string) $request->query('view', 'list'));
        if (! in_array($view, ['list', 'month'], true)) {
            $view = 'list';
        }

        if ($view === 'month') {
            // Calendar navigation must not inherit hidden list filters.
            $controls = app(SiteListControls::class);
            foreach ([...array_keys($controls->filterFields()), 'search', 'list_sort', 'list_direction', 'page'] as $parameter) {
                $request->query->remove($parameter);
            }
            $request->query->set('show_cancelled', '1');
            $search = '';
        }

        $selectedMonth = trim((string) $request->query('month', now()->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $selectedMonth = now()->format('Y-m');
        }

        $workshopQuery = $this->buildWorkshopAdminQuery($search);
        app(SiteListControls::class)->capturePresetCounts($workshopQuery);
        if ($view === 'list') {
            $presetCounts = $request->attributes->get('collection_preset_counts', []);
            $allocationReviewCount = (int) ($presetCounts['Ready for review'] ?? 0);
            $request->attributes->set('collection_preset_counts', $presetCounts);
            $request->attributes->set('collection_preset_attention', [
                'Needs attention' => (int) ($presetCounts['Needs attention'] ?? 0) > 0,
                'Attendance' => (int) ($presetCounts['Attendance'] ?? 0) > 0,
                'Ready for review' => $allocationReviewCount > 0,
            ]);
        }
        if ($request->expectsJson() && $request->boolean('select_listing')) {
            app(SiteListControls::class)->apply($workshopQuery);
            $ids = $workshopQuery->limit(5001)->pluck('id');
            abort_if($ids->count() > 5000, 422, 'Select up to 5000 workshops at a time. Narrow your filters and try again.');

            return response()->json(['names' => $ids])->header('Cache-Control', 'no-store, private');
        }
        $monthData = $this->buildWorkshopMonthData($selectedMonth, $search);

        $workshops = $workshopQuery
            ->orderBy('starts_at', 'desc')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))
            ->onEachSide(1);
        $workshopAttentionById = $view === 'list'
            ? app(WorkshopActionAttention::class)->forWorkshops($workshops->getCollection())
            : [];

        $tabQuery = array_filter([
            'search' => $search !== '' ? $search : null,
            'view' => $view === 'month' ? 'month' : null,
            'month' => $view === 'month' ? $selectedMonth : null,
        ], fn ($value) => $value !== null && $value !== '');

        return view('admin.workshop.index', [
            'calendarWeeks' => $view === 'month' ? $monthData['calendarWeeks'] : null,
            'currentMonthLabel' => $monthData['currentMonthLabel'],
            'hasMonthWorkshops' => $monthData['hasMonthWorkshops'],
            'monthCalendarPdfRoute' => route('admin.workshop.month.pdf', array_filter([
                'search' => $search !== '' ? $search : null,
                'month' => $selectedMonth,
            ], fn ($value) => $value !== null && $value !== '')),
            'monthPickListsPdfRoute' => route('admin.workshop.month.pick-lists.pdf', array_filter([
                'search' => $search !== '' ? $search : null,
                'month' => $selectedMonth,
            ], fn ($value) => $value !== null && $value !== '')),
            'monthMaterialsPdfRoute' => route('admin.workshop.month.materials.pdf', array_filter([
                'search' => $search !== '' ? $search : null,
                'month' => $selectedMonth,
            ], fn ($value) => $value !== null && $value !== '')),
            'nextMonthRoute' => route('admin.workshop.index', array_merge($tabQuery, [
                'view' => 'month',
                'month' => $monthData['nextMonth'],
            ])),
            'previousMonthRoute' => route('admin.workshop.index', array_merge($tabQuery, [
                'view' => 'month',
                'month' => $monthData['previousMonth'],
            ])),
            'search' => $search,
            'schoolHolidayLabel' => $monthData['schoolHolidayLabel'],
            'tabs' => [
                [
                    'title' => 'List',
                    'route' => route('admin.workshop.index', array_merge($tabQuery, ['view' => 'list'])),
                    'active' => $view === 'list',
                ],
                [
                    'title' => 'Month',
                    'route' => route('admin.workshop.index', array_merge($tabQuery, [
                        'view' => 'month',
                        'month' => $selectedMonth,
                    ])),
                    'active' => $view === 'month',
                ],
            ],
            'view' => $view,
            'workshops' => $workshops,
            'workshopAttentionById' => $workshopAttentionById,
        ]);
    }

    public function admin_bulk_select(Request $request)
    {
        $validated = $request->validate([
            'workshop_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'workshop_ids.*' => ['required', 'string', 'distinct', Rule::exists('workshops', 'id')],
        ]);

        if ($request->expectsJson()) {
            return $this->renderBulkWorkshopEditor($request);
        }

        $request->session()->put('admin_workshop_bulk_selection', array_values($validated['workshop_ids']));

        return redirect()->route('admin.workshop.index');
    }

    private function renderBulkWorkshopEditor(Request $request)
    {
        $workshopIds = $this->bulkWorkshopSelection($request);
        if ($workshopIds === []) {
            return redirect()->route('admin.workshop.index')
                ->withErrors(['workshop_ids' => 'Select at least one workshop to bulk edit.']);
        }

        $selectedWorkshops = Workshop::query()
            ->with(['hero', 'categories', 'location', 'requestedBy', 'hostedFor'])
            ->whereIn('id', $workshopIds)
            ->get()
            ->sortBy(fn (Workshop $workshop) => array_search((string) $workshop->id, $workshopIds, true))
            ->values();

        $fields = [
            'type', 'location_id', 'requested_by_user_id', 'hosted_for_organisation_id',
            'status', 'is_private', 'is_hidden', 'price', 'ages', 'registration',
            'registration_data', 'max_tickets',
        ];
        $commonValues = [];
        $mixedFields = [];
        foreach ($fields as $field) {
            $values = $selectedWorkshops
                ->map(fn (Workshop $workshop) => $this->bulkWorkshopFieldValue($workshop, $field))
                ->unique(strict: true);
            $mixedFields[$field] = $values->count() !== 1;
            $commonValues[$field] = $values->count() === 1 ? $values->first() : '';
        }

        $linkedCategories = $selectedWorkshops
            ->flatMap(fn (Workshop $workshop) => $workshop->categories)
            ->groupBy(fn (WorkshopCategory $category) => (string) $category->id)
            ->map(fn ($categories) => [
                'category' => $categories->first(),
                'count' => $categories->count(),
                'total' => $selectedWorkshops->count(),
            ])
            ->sortBy(fn (array $item) => $item['category']->name)
            ->values();

        return response()->json(['html' => view('admin.workshop.partials.bulk-edit', [
            'selectedWorkshops' => $selectedWorkshops,
            'commonValues' => $commonValues,
            'mixedFields' => $mixedFields,
            'linkedCategories' => $linkedCategories,
            'workshopCategories' => WorkshopCategory::query()->orderBy('name')->get(),
            'facilitatorOptions' => $this->facilitatorOptions(),
            'locations' => Location::query()->orderBy('name')->get(),
        ])->render()])->header('Cache-Control', 'no-store, private');
    }

    public function admin_bulk_update(Request $request)
    {
        $workshopIds = $this->bulkWorkshopSelection($request);
        if ($workshopIds === []) {
            return redirect()->route('admin.workshop.index')
                ->withErrors(['workshop_ids' => 'Your bulk workshop selection has expired. Please select the workshops again.']);
        }

        $validated = $request->validate([
            'type' => ['nullable', Rule::in([...Workshop::TYPES, '__mixed'])],
            'location_id' => ['nullable', 'string', Rule::excludeIf(fn () => $request->input('location_id') === '__mixed'), Rule::exists('locations', 'id')],
            'requested_by_user_id' => ['nullable', 'string', Rule::excludeIf(fn () => $request->input('requested_by_user_id') === '__mixed'), Rule::exists('users', 'id')],
            'hosted_for_organisation_id' => ['nullable', 'string', Rule::excludeIf(fn () => $request->input('hosted_for_organisation_id') === '__mixed'), Rule::exists('organisations', 'id')],
            'status' => ['nullable', Rule::in(['draft', 'scheduled', 'open', 'full', 'closed', 'cancelled', '__mixed'])],
            'is_private' => ['nullable', Rule::in(['0', '1', '__mixed'])],
            'is_hidden' => ['nullable', Rule::in(['0', '1', '__mixed'])],
            'price' => ['nullable', 'string', 'max:255'],
            'ages' => ['nullable', 'string', 'max:255'],
            'registration' => ['nullable', Rule::in(['none', 'tickets', 'interest', 'link', 'email', 'message', '__mixed'])],
            'registration_data' => ['nullable', 'string', Rule::requiredIf(fn () => in_array($request->input('registration'), ['link', 'email', 'message'], true))],
            'max_tickets' => ['nullable', 'integer', 'min:1', Rule::requiredIf(fn () => $request->input('registration') === 'tickets')],
            'add_category_ids' => ['nullable', 'array'],
            'add_category_ids.*' => ['integer', 'distinct', Rule::exists('workshop_categories', 'id')],
            'remove_category_ids' => ['nullable', 'array'],
            'remove_category_ids.*' => ['integer', 'distinct', Rule::exists('workshop_categories', 'id')],
        ]);

        $workshops = Workshop::query()->whereIn('id', $workshopIds)->get();
        $changes = $this->bulkWorkshopChanges($workshops, $request);
        $addCategoryIds = collect($validated['add_category_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $removeCategoryIds = collect($validated['remove_category_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        DB::transaction(function () use ($workshops, $changes, $addCategoryIds, $removeCategoryIds): void {
            foreach ($workshops as $workshop) {
                $itemChanges = $changes;
                if (array_key_exists('price', $itemChanges) || (isset($itemChanges['registration']) && $itemChanges['registration'] !== 'tickets')) {
                    $itemChanges['price_is_automatic'] = false;
                }
                if (isset($itemChanges['type']) && $itemChanges['type'] !== Workshop::TYPE_PHYSICAL && ! $workshop->isCourse()) {
                    $itemChanges['location_id'] = null;
                }
                if (isset($itemChanges['registration']) && ! in_array($itemChanges['registration'], ['link', 'email', 'message'], true)) {
                    $itemChanges['registration_data'] = null;
                }
                if (isset($itemChanges['registration']) && $itemChanges['registration'] !== 'tickets') {
                    $itemChanges['max_tickets'] = null;
                }
                if (isset($itemChanges['registration']) && $itemChanges['registration'] === 'tickets') {
                    $itemChanges['max_attendance'] = null;
                }
                if ($itemChanges !== []) {
                    $workshop->update($itemChanges);
                }
                if ($removeCategoryIds->isNotEmpty()) {
                    $workshop->categories()->detach($removeCategoryIds->all());
                }
                if ($addCategoryIds->isNotEmpty()) {
                    $workshop->categories()->syncWithoutDetaching($addCategoryIds->all());
                }
            }
        });

        $request->session()->forget('admin_workshop_bulk_selection');

        if ($request->expectsJson()) {
            return response()->json(['message' => $workshops->count().' workshops updated']);
        }

        return redirect()->route('admin.workshop.index')
            ->with('message', $workshops->count().' workshop'.($workshops->count() === 1 ? '' : 's').' updated')
            ->with('message-title', 'Bulk edit complete')
            ->with('message-type', 'success')
            ->with('admin_workshop_bulk_clear_selection', true);
    }

    public function admin_month_pdf(Request $request): Response
    {
        if (! class_exists(DomPdf::class)) {
            abort(500, 'PDF renderer is not available. Please install barryvdh/laravel-dompdf.');
        }

        $search = trim((string) $request->query('search', ''));
        $selectedMonth = trim((string) $request->query('month', now()->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $selectedMonth = now()->format('Y-m');
        }

        $monthData = $this->buildWorkshopMonthData($selectedMonth, $search, true);

        return DomPdf::loadView('pdf.workshop-month-calendar', [
            'calendarWeeks' => $monthData['calendarWeeks'],
            'currentMonthLabel' => $monthData['currentMonthLabel'],
            'generatedAt' => now(),
            'search' => $search,
        ])->setOption([
            'enable_font_subsetting' => true,
        ])->setPaper('a4', 'landscape')->stream('workshop-month-'.$selectedMonth.'.pdf');
    }

    public function admin_month_pick_lists_pdf(Request $request, WorkshopPickListService $pickListService): Response
    {
        if (! class_exists(DomPdf::class)) {
            abort(500, 'PDF renderer is not available. Please install barryvdh/laravel-dompdf.');
        }

        $search = trim((string) $request->query('search', ''));
        $selectedMonth = trim((string) $request->query('month', now()->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $selectedMonth = now()->format('Y-m');
        }

        $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth.'-01', config('app.timezone'))->startOfMonth();
        $monthEnd = (clone $monthStart)->endOfMonth();

        /** @var Collection<int, Workshop> $monthWorkshops */
        $monthWorkshops = $this->buildWorkshopAdminQuery($search)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereBetween('starts_at', [$monthStart, $monthEnd])
            ->with(['pickListTemplate.items'])
            ->withCount([
                'tickets as active_tickets_count' => fn ($query) => $query->whereIn('status', Ticket::activePurchasedStatuses()),
            ])
            ->orderBy('starts_at', 'asc')
            ->get();

        $workshopPages = $monthWorkshops->map(function (Workshop $workshop) use ($pickListService): array {
            $pickListData = $pickListService->build($workshop);
            $shelfPickList = $pickListService->buildShelfPickList($workshop, $pickListData['participants'], $pickListData);

            return [
                'workshop' => $workshop,
                'participants' => $pickListData['participants'],
                'calculatedItems' => $pickListData['calculatedItems'],
                'kitSummaries' => $shelfPickList['kit_summaries'],
                'pickListNotes' => $pickListData['pickListNotes'],
            ];
        });

        return DomPdf::loadView('pdf.workshop-month-pick-lists', [
            'currentMonthLabel' => $monthStart->format('F Y'),
            'generatedAt' => now(),
            'workshopPages' => $workshopPages,
        ])->setOption([
            'enable_font_subsetting' => true,
        ])->setPaper('a4', 'portrait')->stream('workshop-month-'.$selectedMonth.'-pick-lists.pdf');
    }

    public function admin_month_materials_pdf(Request $request, WorkshopPickListService $pickListService): Response
    {
        if (! class_exists(DomPdf::class)) {
            abort(500, 'PDF renderer is not available. Please install barryvdh/laravel-dompdf.');
        }

        $search = trim((string) $request->query('search', ''));
        $selectedMonth = trim((string) $request->query('month', now()->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $selectedMonth = now()->format('Y-m');
        }

        $materialsScope = trim((string) $request->query('materials_scope', 'all'));
        if (! in_array($materialsScope, ['all', 'upcoming'], true)) {
            $materialsScope = 'all';
        }

        $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth.'-01', config('app.timezone'))->startOfMonth();
        $monthEnd = (clone $monthStart)->endOfMonth();

        /** @var Builder<Workshop> $monthWorkshopsQuery */
        $monthWorkshopsQuery = $this->buildWorkshopAdminQuery($search)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->whereBetween('starts_at', [$monthStart, $monthEnd])
            ->with(['pickListTemplate.items'])
            ->withCount([
                'tickets as active_tickets_count' => fn ($query) => $query->whereIn('status', Ticket::activePurchasedStatuses()),
            ])
            ->orderBy('starts_at', 'asc');

        if ($materialsScope === 'upcoming') {
            $monthWorkshopsQuery->where('starts_at', '>=', now());
        }

        $monthWorkshops = $monthWorkshopsQuery->get();

        $summary = $pickListService->buildMonthMaterials($monthWorkshops);

        $pdf = DomPdf::loadView('pdf.workshop-month-materials-summary', [
            'currentMonthLabel' => $monthStart->format('F Y'),
            'generatedAt' => now(),
            'materialRows' => $summary['materialRows'],
            'totalQuantity' => $summary['totalQuantity'],
            'uniqueItemCount' => $summary['uniqueItemCount'],
            'workshopSummaries' => $summary['workshopSummaries'],
        ])->setOption([
            'enable_font_subsetting' => true,
        ])->setPaper('a4', 'landscape');

        $pdf->getDomPDF()->setCallbacks([[
            'event' => 'end_document',
            'f' => function (int $pageNumber, int $pageCount, Canvas $canvas, FontMetrics $fontMetrics): void {
                $text = sprintf('Page %d of %d', $pageNumber, $pageCount);
                $font = $fontMetrics->getFont('Helvetica', 'normal');
                $size = 10;
                $textWidth = $fontMetrics->getTextWidth($text, $font, $size);
                $rightMargin = 34.0;
                $bottomOffset = 20.0;

                $canvas->text($canvas->get_width() - $rightMargin - $textWidth, $canvas->get_height() - $bottomOffset, $text, $font, $size, [0.4, 0.4, 0.4]);
            },
        ]]);

        return $pdf->stream('workshop-month-'.$selectedMonth.'-materials-summary.pdf');
    }

    /**
     * @return array{
     *     calendarWeeks: Collection<int, Collection<int, array<string, mixed>>>,
     *     currentMonthLabel: string,
     *     hasMonthWorkshops: bool,
     *     nextMonth: string,
     *     previousMonth: string,
     *     schoolHolidayLabel: string
     * }
     */
    private function buildWorkshopMonthData(string $selectedMonth, string $search, bool $excludeDrafts = false): array
    {
        $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth.'-01', config('app.timezone'))->startOfMonth();
        $monthEnd = (clone $monthStart)->endOfMonth();
        $calendarStart = (clone $monthStart)->startOfWeek(Carbon::SUNDAY);
        $calendarEnd = (clone $monthEnd)->endOfWeek(Carbon::SATURDAY);

        /** @var Collection<int, Workshop> $monthWorkshops */
        $monthWorkshops = $this->buildWorkshopAdminQuery($search)
            ->when($excludeDrafts, fn (Builder $query): Builder => $query->whereNotIn('status', ['draft', 'cancelled']))
            ->where('starts_at', '<=', $monthEnd)
            ->where('ends_at', '>=', $monthStart)
            ->orderBy('starts_at', 'asc')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->get();

        $workshopsByDate = $this->groupWorkshopsAcrossDateRange($monthWorkshops, $calendarStart, $calendarEnd);
        $workshopLanes = $this->assignWorkshopCalendarLanes($monthWorkshops, $calendarStart, $calendarEnd);
        $schoolHolidayDates = $this->schoolHolidayDateLookup($calendarStart, $calendarEnd);

        /** @var Collection<int, array<string, mixed>> $calendarDays */
        $calendarDays = collect();
        for ($cursor = $calendarStart->copy(); $cursor->lessThanOrEqualTo($calendarEnd); $cursor->addDay()) {
            $dateKey = $cursor->toDateString();
            $dayWorkshops = $workshopsByDate->get($dateKey, collect())->values();
            $calendarDays->push([
                'date' => $dateKey,
                'in_month' => $cursor->greaterThanOrEqualTo($monthStart) && $cursor->lessThanOrEqualTo($monthEnd),
                'is_school_holiday' => isset($schoolHolidayDates[$dateKey]),
                'is_today' => $cursor->isSameDay(now()),
                'label' => $cursor->format('j'),
                'full_label' => $cursor->format('D j M Y'),
                'workshops' => $dayWorkshops,
                'workshop_lanes' => $this->workshopsInCalendarLanes($dayWorkshops, $workshopLanes),
            ]);
        }

        /** @var Collection<int, Collection<int, array<string, mixed>>> $calendarWeeks */
        $calendarWeeks = $calendarDays->chunk(7)->map(
            fn (Collection $week): Collection => $week->values()
        )->values();

        return [
            'calendarWeeks' => $calendarWeeks,
            'currentMonthLabel' => $monthStart->format('F Y'),
            'hasMonthWorkshops' => $monthWorkshops->isNotEmpty(),
            'nextMonth' => $monthStart->copy()->addMonthNoOverflow()->format('Y-m'),
            'previousMonth' => $monthStart->copy()->subMonthNoOverflow()->format('Y-m'),
            'schoolHolidayLabel' => $this->schoolHolidayLabel(),
        ];
    }

    /**
     * @return array{
     *     calendarWeeks: Collection<int, Collection<int, array<string, mixed>>>,
     *     currentMonthLabel: string,
     *     hasMonthWorkshops: bool,
     *     nextMonth: string,
     *     previousMonth: string,
     *     schoolHolidayLabel: string
     * }
     */
    private function buildPublicWorkshopMonthData(string $selectedMonth): array
    {
        $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth.'-01', config('app.timezone'))->startOfMonth();
        $monthEnd = (clone $monthStart)->endOfMonth();
        $calendarStart = (clone $monthStart)->startOfWeek(Carbon::SUNDAY);
        $calendarEnd = (clone $monthEnd)->endOfWeek(Carbon::SATURDAY);

        /** @var Collection<int, Workshop> $monthWorkshops */
        $monthWorkshops = Workshop::query()
            ->publiclyVisible()
            ->with(['hero', 'location', 'hostedFor'])
            ->where('starts_at', '<=', $monthEnd)
            ->where('ends_at', '>=', $monthStart)
            ->orderBy('starts_at', 'asc')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->get();

        $workshopsByDate = $this->groupWorkshopsAcrossDateRange($monthWorkshops, $calendarStart, $calendarEnd);
        $workshopLanes = $this->assignWorkshopCalendarLanes($monthWorkshops, $calendarStart, $calendarEnd);
        $schoolHolidayDates = $this->schoolHolidayDateLookup($calendarStart, $calendarEnd);

        /** @var Collection<int, array<string, mixed>> $calendarDays */
        $calendarDays = collect();
        for ($cursor = $calendarStart->copy(); $cursor->lessThanOrEqualTo($calendarEnd); $cursor->addDay()) {
            $dateKey = $cursor->toDateString();
            $dayWorkshops = $workshopsByDate->get($dateKey, collect())->values();
            $calendarDays->push([
                'date' => $dateKey,
                'in_month' => $cursor->greaterThanOrEqualTo($monthStart) && $cursor->lessThanOrEqualTo($monthEnd),
                'is_school_holiday' => isset($schoolHolidayDates[$dateKey]),
                'is_today' => $cursor->isSameDay(now()),
                'label' => $cursor->format('j'),
                'full_label' => $cursor->format('D j M Y'),
                'workshops' => $dayWorkshops,
                'workshop_lanes' => $this->workshopsInCalendarLanes($dayWorkshops, $workshopLanes),
            ]);
        }

        /** @var Collection<int, Collection<int, array<string, mixed>>> $calendarWeeks */
        $calendarWeeks = $calendarDays->chunk(7)->map(
            fn (Collection $week): Collection => $week->values()
        )->values();

        return [
            'calendarWeeks' => $calendarWeeks,
            'currentMonthLabel' => $monthStart->format('F Y'),
            'hasMonthWorkshops' => $monthWorkshops->isNotEmpty(),
            'nextMonth' => $monthStart->copy()->addMonthNoOverflow()->format('Y-m'),
            'previousMonth' => $monthStart->copy()->subMonthNoOverflow()->format('Y-m'),
            'schoolHolidayLabel' => $this->schoolHolidayLabel(),
        ];
    }

    /**
     * @param  Collection<int, Workshop>  $workshops
     * @return Collection<string, Collection<int, Workshop>>
     */
    private function groupWorkshopsAcrossDateRange(Collection $workshops, Carbon $rangeStart, Carbon $rangeEnd): Collection
    {
        /** @var array<string, array<int, Workshop>> $workshopsByDate */
        $workshopsByDate = [];

        foreach ($workshops as $workshop) {
            if ($workshop->starts_at === null) {
                continue;
            }

            if ($workshop->isCourse()) {
                foreach ($workshop->effectiveScheduleEntries() as $session) {
                    $from = Carbon::parse($session['starts_at'])->startOfDay()->max($rangeStart);
                    $to = Carbon::parse($session['ends_at'])->subSecond()->startOfDay()->min($rangeEnd);
                    for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
                        $key = $date->toDateString();
                        if (! collect($workshopsByDate[$key] ?? [])->contains('id', $workshop->id)) {
                            $workshopsByDate[$key][] = $workshop;
                        }
                    }
                }

                continue;
            }

            $workshopStart = $workshop->starts_at->copy();
            $workshopEnd = ($workshop->ends_at ?? $workshop->starts_at)->copy();
            if ($workshopEnd->lessThan($workshopStart)) {
                $workshopEnd = $workshopStart->copy();
            } elseif ($workshopEnd->greaterThan($workshopStart) && $workshopEnd->isStartOfDay()) {
                $workshopEnd->subSecond();
            }

            $firstDay = $workshopStart->startOfDay()->greaterThan($rangeStart)
                ? $workshopStart->startOfDay()
                : $rangeStart->copy()->startOfDay();
            $lastDay = $workshopEnd->startOfDay()->lessThan($rangeEnd)
                ? $workshopEnd->startOfDay()
                : $rangeEnd->copy()->startOfDay();

            for ($date = $firstDay->copy(); $date->lessThanOrEqualTo($lastDay); $date->addDay()) {
                $dateKey = $date->toDateString();
                $workshopsByDate[$dateKey][] = $workshop;
            }
        }

        return collect($workshopsByDate)->map(fn (array $dayWorkshops) => collect($dayWorkshops));
    }

    /**
     * @param  Collection<int, Workshop>  $workshops
     * @return array<string, int>
     */
    private function assignWorkshopCalendarLanes(Collection $workshops, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        /** @var array<int, array<string, true>> $laneDates */
        $laneDates = [];
        $assignments = [];

        foreach ($workshops->sortBy('starts_at') as $workshop) {
            if ($workshop->starts_at === null) {
                continue;
            }

            $entries = $workshop->isCourse()
                ? $workshop->effectiveScheduleEntries()
                : [[
                    'starts_at' => $workshop->starts_at,
                    'ends_at' => $workshop->ends_at ?? $workshop->starts_at,
                ]];
            $occupiedDates = [];

            foreach ($entries as $entry) {
                if (empty($entry['starts_at'])) {
                    continue;
                }

                $start = Carbon::parse($entry['starts_at']);
                $end = Carbon::parse($entry['ends_at'] ?? $entry['starts_at']);
                if ($end->lessThan($start)) {
                    $end = $start->copy();
                } elseif ($end->greaterThan($start) && $end->isStartOfDay()) {
                    $end->subSecond();
                }

                $firstDate = $start->copy()->startOfDay();
                if ($firstDate->lessThan($rangeStart)) {
                    $firstDate = $rangeStart->copy()->startOfDay();
                }
                $lastDate = $end->copy()->startOfDay();
                if ($lastDate->greaterThan($rangeEnd)) {
                    $lastDate = $rangeEnd->copy()->startOfDay();
                }

                for ($date = $firstDate; $date->lessThanOrEqualTo($lastDate); $date->addDay()) {
                    $occupiedDates[$date->toDateString()] = true;
                }
            }

            if ($occupiedDates === []) {
                continue;
            }

            $lane = 0;
            $hasConflict = true;
            while ($hasConflict) {
                $hasConflict = false;
                foreach (array_keys($occupiedDates) as $date) {
                    if (isset($laneDates[$lane][$date])) {
                        $hasConflict = true;
                        $lane++;
                        break;
                    }
                }
            }

            foreach (array_keys($occupiedDates) as $date) {
                $laneDates[$lane][$date] = true;
            }

            $assignments[(string) $workshop->getKey()] = $lane;
        }

        return $assignments;
    }

    /**
     * @param  Collection<int, Workshop>  $workshops
     * @param  array<string, int>  $assignments
     * @return Collection<int, Workshop|null>
     */
    private function workshopsInCalendarLanes(Collection $workshops, array $assignments): Collection
    {
        if ($workshops->isEmpty()) {
            return collect();
        }

        $byLane = $workshops->keyBy(fn (Workshop $workshop): int => $assignments[(string) $workshop->getKey()] ?? 0);
        $highestLane = (int) $byLane->keys()->max();
        $lanes = collect();

        foreach (range(0, $highestLane) as $lane) {
            $lanes->push($byLane->get($lane));
        }

        return $lanes;
    }

    /**
     * @return array<string, true>
     */
    private function schoolHolidayDateLookup(Carbon $calendarStart, Carbon $calendarEnd): array
    {
        $configured = (string) SiteOption::value(
            self::SCHOOL_HOLIDAYS_OPTION,
            SiteOption::defaultValue(self::SCHOOL_HOLIDAYS_OPTION) ?? ''
        );

        $dates = [];
        foreach (preg_split('/\R/', $configured) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (! preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s*(?:to|-)\s*(\d{4}-\d{2}-\d{2}))?$/', $line, $matches)) {
                continue;
            }

            $start = $this->parseConfiguredDate($matches[1]);
            $end = $this->parseConfiguredDate($matches[2] ?? $matches[1]);
            if (! $start || ! $end) {
                continue;
            }

            if ($end->lessThan($start)) {
                [$start, $end] = [$end, $start];
            }

            if ($end->lessThan($calendarStart) || $start->greaterThan($calendarEnd)) {
                continue;
            }

            $rangeStart = $start->greaterThan($calendarStart) ? $start->copy() : $calendarStart->copy();
            $rangeEnd = $end->lessThan($calendarEnd) ? $end->copy() : $calendarEnd->copy();

            for ($cursor = $rangeStart; $cursor->lessThanOrEqualTo($rangeEnd); $cursor->addDay()) {
                $dates[$cursor->toDateString()] = true;
            }
        }

        return $dates;
    }

    private function parseConfiguredDate(string $date): ?Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $date, config('app.timezone'))->startOfDay();

            return $parsed->format('Y-m-d') === $date ? $parsed : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function schoolHolidayLabel(): string
    {
        $default = SiteOption::defaultValue(self::SCHOOL_HOLIDAYS_LABEL_OPTION) ?? 'School holidays';
        $configured = trim((string) SiteOption::value(self::SCHOOL_HOLIDAYS_LABEL_OPTION, $default));

        return $configured !== '' ? $configured : $default;
    }

    private function renderPublicWorkshopIndex(Request $request, bool $past): View
    {
        $selectedView = trim((string) $request->query('view', 'cards'));
        if (! in_array($selectedView, ['cards', 'calendar'], true)) {
            $selectedView = 'cards';
        }

        $selectedMonth = trim((string) $request->query('month', now()->format('Y-m')));
        if (! preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $selectedMonth = now()->format('Y-m');
        }

        $workshopCategories = WorkshopCategory::query()
            ->orderBy('name')
            ->get();
        $selectedCategorySlug = trim((string) $request->query('category', ''));
        $selectedCategory = $selectedCategorySlug !== ''
            ? $workshopCategories->first(fn (WorkshopCategory $category): bool => (string) $category->slug === $selectedCategorySlug)
            : null;

        $routeName = $past ? 'workshop.past.index' : 'workshop.index';
        $tabQuery = array_filter([
            'view' => $selectedView === 'calendar' ? 'calendar' : null,
            'month' => $selectedView === 'calendar' ? $selectedMonth : null,
            'category' => $selectedCategory instanceof WorkshopCategory ? $selectedCategory->slug : null,
        ], fn ($value) => $value !== null && $value !== '');

        $monthData = $this->buildPublicWorkshopMonthData($selectedMonth);

        $workshops = $selectedView === 'cards'
            ? $this->publicWorkshopListingQuery($past, $selectedCategory)->paginate(12)->onEachSide(1)
            : null;

        return view('workshop.index', [
            'calendarWeeks' => $selectedView === 'calendar' ? $monthData['calendarWeeks'] : null,
            'currentMonthLabel' => $monthData['currentMonthLabel'],
            'hasMonthWorkshops' => $monthData['hasMonthWorkshops'],
            'isPast' => $past,
            'nextMonthRoute' => route($routeName, array_merge($tabQuery, [
                'view' => 'calendar',
                'month' => $monthData['nextMonth'],
            ])),
            'previousMonthRoute' => route($routeName, array_merge($tabQuery, [
                'view' => 'calendar',
                'month' => $monthData['previousMonth'],
            ])),
            'schoolHolidayLabel' => $monthData['schoolHolidayLabel'],
            'selectedMonth' => $selectedMonth,
            'selectedCategory' => $selectedCategory,
            'selectedCategorySlug' => $selectedCategory instanceof WorkshopCategory ? (string) $selectedCategory->slug : '',
            'selectedView' => $selectedView,
            'tabs' => $selectedView === 'calendar' ? null : [
                [
                    'title' => 'Upcoming',
                    'route' => route('workshop.index', $tabQuery),
                    'active' => ! $past,
                ],
                [
                    'title' => 'Past',
                    'route' => route('workshop.past.index', $tabQuery),
                    'active' => $past,
                ],
            ],
            'toggleViewRoute' => route($routeName, $selectedView === 'calendar'
                ? array_filter([
                    'view' => 'cards',
                    'month' => $selectedMonth,
                    'category' => $selectedCategory instanceof WorkshopCategory ? $selectedCategory->slug : null,
                ], fn ($value) => $value !== null && $value !== '')
                : array_filter([
                    'view' => 'calendar',
                    'month' => $selectedMonth,
                    'category' => $selectedCategory instanceof WorkshopCategory ? $selectedCategory->slug : null,
                ], fn ($value) => $value !== null && $value !== '')
            ),
            'toggleViewTitle' => $selectedView === 'calendar' ? 'Card view' : 'Calendar view',
            'toggleViewIcon' => $selectedView === 'calendar' ? 'fa-solid fa-table-cells-large' : 'fa-regular fa-calendar-days',
            'view' => $selectedView,
            'workshops' => $workshops,
            'workshopCategories' => $workshopCategories,
        ]);
    }

    /**
     * @return Builder<Workshop>
     */
    private function publicWorkshopFeedQuery(): Builder
    {
        return Workshop::query()
            ->publiclyVisible()
            ->with(['categories', 'hero', 'location'])
            ->withCount([
                'tickets as active_tickets_count' => fn ($ticketQuery) => $ticketQuery->whereIn('status', Ticket::activePurchasedStatuses()),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function workshopFeedItem(Workshop $workshop): array
    {
        $descriptionParts = array_filter([
            $workshop->newsletterSummary(240),
            $this->workshopFeedDetailLine($workshop),
        ]);

        return [
            'description' => implode("\n\n", $descriptionParts),
            'guid' => route('workshop.show', $workshop),
            'id' => (string) $workshop->getKey(),
            'ages' => trim((string) ($workshop->ages ?? '')),
            'enclosure' => $this->workshopFeedEnclosure($workshop),
            'link' => route('workshop.show', $workshop),
            'location' => trim((string) $workshop->getPublicLocationLabel()),
            'price' => $this->workshopFeedPriceLabel($workshop),
            'pubDate' => $workshop->updated_at ?? $workshop->publish_at ?? $workshop->created_at ?? now(),
            'registrationType' => $this->workshopFeedRegistrationType($workshop),
            'registrationUrl' => $this->workshopFeedRegistrationUrl($workshop),
            'status' => $workshop->publicStatusLabel(),
            'statusCode' => $workshop->publicStatus(),
            'title' => $workshop->title,
            'type' => $workshop->locationType(),
            'startDate' => $workshop->effectiveStartsAt(),
            'endDate' => $workshop->effectiveEndsAt(),
        ];
    }

    private function workshopFeedRegistrationType(Workshop $workshop): string
    {
        $registration = strtolower(trim((string) ($workshop->registration ?? '')));

        return in_array($registration, ['tickets', 'link', 'interest', 'email', 'message'], true)
            ? $registration
            : 'none';
    }

    private function workshopFeedRegistrationUrl(Workshop $workshop): ?string
    {
        $registrationType = $this->workshopFeedRegistrationType($workshop);
        if ($registrationType === 'none' || $workshop->publicStatus() !== 'open' || $workshop->isPrivate()) {
            return null;
        }

        $registrationData = trim((string) ($workshop->registration_data ?? ''));

        return match ($registrationType) {
            'tickets' => route('workshop.ticket.flow.start', $workshop),
            'link' => $this->isSafeHttpUrl($registrationData)
                ? $registrationData
                : route('workshop.show', $workshop),
            'interest', 'message' => route('workshop.show', $workshop),
            'email' => filter_var($registrationData, FILTER_VALIDATE_EMAIL)
                ? 'mailto:'.$registrationData
                : route('workshop.show', $workshop),
            default => null,
        };
    }

    /**
     * @return Builder<Workshop>
     */
    private function publicWorkshopListingQuery(bool $past, ?WorkshopCategory $category = null): Builder
    {
        $query = $this->publicWorkshopFeedQuery();

        if ($category instanceof WorkshopCategory) {
            $query->whereHas('categories', fn (Builder $categoryQuery): Builder => $categoryQuery->whereKey($category->id));
        }

        if ($past) {
            return $query
                ->where(fn ($query) => $query->where(fn ($ordinary) => $ordinary->where('format', 'workshop')->where('starts_at', '<', now()))->orWhere(fn ($course) => $course->where('format', 'course')->where('ends_at', '<', now())))
                ->orderBy('starts_at', 'desc');
        }

        return $query
            ->where(fn ($query) => $query->where('starts_at', '>=', Carbon::now()->subDays(8))->orWhere(fn ($course) => $course->where('format', 'course')->where('ends_at', '>=', now())))
            ->orderBy('starts_at', 'asc');
    }

    /**
     * @return array<int, int>
     */
    private function validatedWorkshopCategoryIds(Request $request): array
    {
        return collect($request->input('category_ids', []))
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function workshopFeedDetailLine(Workshop $workshop): string
    {
        $details = [];

        if ($startsAt = $workshop->effectiveStartsAt()) {
            $details[] = $startsAt->format('D j M Y g:ia');
        }

        $location = trim($workshop->getPublicLocationLabel());
        if ($location !== '') {
            $details[] = $location;
        }

        return implode(' · ', $details);
    }

    private function workshopFeedPriceLabel(Workshop $workshop): string
    {
        if ($workshop->isPriceHiddenFromPublic()) {
            return '';
        }

        $priceAmount = $workshop->currentTicketPriceAmount();
        if ($priceAmount <= 0.0001) {
            return 'Free';
        }

        return number_format($priceAmount, 2, '.', '');
    }

    private function workshopFeedEnclosure(Workshop $workshop): ?array
    {
        $hero = $workshop->hero;
        $mimeType = trim((string) $hero->mime_type);
        if ($hero === null || $mimeType === '' || ! str_starts_with(strtolower($mimeType), 'image/')) {
            return null;
        }

        return [
            'url' => $hero->url('md') ?: $hero->url,
            'type' => $mimeType,
        ];
    }

    /**
     * @return Builder<Workshop>
     */
    private function buildWorkshopAdminQuery(string $search): Builder
    {
        $query = Workshop::query()
            ->with(['hero', 'location'])
            ->withCount([
                'interests',
                'tickets as active_tickets_count' => fn ($ticketQuery) => $ticketQuery->whereIn('status', Ticket::activePurchasedStatuses()),
            ]);

        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('title', 'like', '%'.$search.'%')
                    ->orWhere('content', 'like', '%'.$search.'%')
                    ->orWhereHas('location', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('hostedFor', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('requestedBy', fn ($query) => $query
                        ->where('firstname', 'like', '%'.$search.'%')
                        ->orWhere('surname', 'like', '%'.$search.'%')
                        ->orWhereHas('primaryOrganisation', fn ($query) => $query->where('name', 'like', '%'.$search.'%')));
            });
        }

        return $query;
    }

    /**
     * Show the form for creating a new resource.
     */
    public function admin_create(Request $request)
    {
        $blueprints = PickListTemplate::query()->with('hero')->withCount(['tasks', 'items'])->orderBy('name')->get();
        $blueprintId = $request->integer('blueprint_id') ?: null;
        if (! $request->boolean('blank') && $blueprintId === null) {
            return view('admin.workshop.create', ['blueprints' => $blueprints]);
        }

        $selectedBlueprint = $blueprintId !== null
            ? PickListTemplate::query()->with(['tasks', 'items', 'categories'])->findOrFail($blueprintId)
            : null;

        return view('admin.workshop.edit', [
            'pickListTemplates' => $blueprints,
            'selectedBlueprint' => $selectedBlueprint,
            'groupSuggestions' => $this->groupSuggestions(),
            'workshopCategories' => WorkshopCategory::query()->orderBy('name')->get(),
            'facilitatorOptions' => $this->facilitatorOptions(),
        ]);
    }

    /** @return list<array<string, mixed>>|null */
    private function submittedWorkshopTasks(Request $request, ?Workshop $workshop = null): ?array
    {
        if (! $request->exists('workshop_tasks_payload')) {
            return null;
        }

        $payload = trim((string) $request->input('workshop_tasks_payload', ''));
        if ($payload === '') {
            return [];
        }

        $tasks = json_decode($payload, true);
        if (! is_array($tasks)) {
            throw ValidationException::withMessages(['workshop_tasks_payload' => 'The workshop tasks could not be read. Reload the form and try again.']);
        }

        $taskIdRules = ['nullable', 'integer'];
        if ($workshop) {
            $taskIdRules[] = Rule::exists('workshop_run_sheet_tasks', 'id')
                ->where(fn ($query) => $query->where('workshop_id', $workshop->id));
        }

        $validated = Validator::make(['tasks' => $tasks], [
            // The editor submits an empty array for workshops with no task snapshot.
            // Empty task lists are valid and must not block unrelated workshop edits.
            'tasks' => ['present', 'array', 'max:100'],
            'tasks.*' => ['required', 'array'],
            'tasks.*.id' => $taskIdRules,
            'tasks.*.blueprint_task_id' => ['nullable', 'integer', 'exists:workshop_template_tasks,id'],
            'tasks.*.name' => ['required', 'string', 'max:255'],
            'tasks.*.notes' => ['nullable', 'string', 'max:30000'],
            'tasks.*.subtasks' => ['nullable', 'array', 'max:50'],
            'tasks.*.subtasks.*' => ['required', 'array'],
            'tasks.*.subtasks.*.title' => ['required', 'string', 'max:100'],
            'tasks.*.subtasks.*.content' => ['nullable', 'string', 'max:12000'],
            'tasks.*.reminder_enabled' => ['nullable', 'boolean'],
            'tasks.*.reminder_offset_days' => ['nullable', 'integer', 'between:-365,365'],
            'tasks.*.reminder_time' => ['nullable', Rule::in(['06:00', '12:00', '16:00'])],
        ])->validate();

        return collect($validated['tasks'] ?? [])
            ->map(fn (array $task): array => [
                'id' => isset($task['id']) ? (int) $task['id'] : null,
                'blueprint_task_id' => isset($task['blueprint_task_id']) ? (int) $task['blueprint_task_id'] : null,
                'name' => trim((string) ($task['name'] ?? '')),
                'notes' => (string) ($task['notes'] ?? ''),
                'subtasks' => $task['subtasks'] ?? [],
                'reminder_enabled' => filter_var($task['reminder_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'reminder_offset_days' => $task['reminder_offset_days'] ?? null,
                'reminder_time' => $task['reminder_time'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function admin_store(Request $request)
    {
        $request->validate([
            'title' => 'required',
            'content' => 'required',
            'summary' => 'nullable|string|max:1000',
            'type' => ['required', Rule::in(Workshop::TYPES)],
            'location_id' => 'nullable|exists:locations,id',
            'hosted_for_organisation_id' => 'nullable|exists:organisations,id',
            'requested_by_user_id' => 'nullable|exists:users,id',
            'facilitator_user_id' => ['nullable', Rule::exists('users', 'id')->whereNotNull('email')],
            'starts_at' => 'required',
            'ends_at' => 'required|after:starts_at',
            'publish_at' => 'required',
            'closes_at' => 'required',
            'status' => 'required',
            'registration' => ['required', Rule::in(['none', 'tickets', 'interest', 'link', 'email', 'message'])],
            'is_private' => 'nullable|boolean',
            'is_hidden' => 'nullable|boolean',
            'hero_media_name' => 'required|exists:media,name',
            'registration_data' => 'required_if:registration,link,email,message',
            'price' => ['nullable', 'string', 'max:255'],
            'price_info' => ['nullable', 'string', 'max:255'],
            'participant_information' => 'nullable|string',
            'participant_files' => 'nullable|string',
            'private_code' => 'nullable|string|max:120',
            'price_is_automatic' => 'nullable|boolean',
            'allow_pay_at_door' => 'nullable|boolean',
            'pricing_version_id' => 'nullable|integer|exists:finance_pricing_versions,id',
            'optional_product_ids' => 'nullable|array|max:30',
            'optional_product_ids.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereIn('product_type', ['physical', 'kit', 'digital'])],
            'max_tickets' => 'nullable|integer|min:1|required_if:registration,tickets',
            'max_attendance' => 'nullable|integer|min:1|max:5000',
            'ticket_group_slug' => 'nullable|string|max:80',
            'pick_list_template_id' => 'nullable|exists:pick_list_templates,id',
            'pick_list_notes' => 'nullable|string',
            'early_bird_price' => 'nullable|numeric|min:0',
            'early_bird_ends_at' => 'nullable|date',
            'early_bird_ticket_limit' => 'nullable|integer|min:1',
            'tickets_json' => 'nullable|string',
            'workshop_tasks_payload' => ['nullable', 'string', 'max:60000'],
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|exists:workshop_categories,id',
        ], [
            'title.required' => __('validation.custom_messages.title_required'),
            'content.required' => __('validation.custom_messages.content_required'),
            'starts_at.required' => __('validation.custom_messages.starts_at_required'),
            'ends_at.required' => __('validation.custom_messages.ends_at_required'),
            'ends_at.after' => __('validation.custom_messages.ends_at_after'),
            'publish_at.required' => __('validation.custom_messages.publish_at_required'),
            'closes_at.required' => __('validation.custom_messages.closes_at_required'),
            'status.required' => __('validation.custom_messages.status_required'),
            'registration.required' => 'Select a registration type.',
            'registration.in' => 'Choose a valid registration type.',
            'hero_media_name.required' => __('validation.custom_messages.hero_media_name_required'),
            'hero_media_name.exists' => __('validation.custom_messages.hero_media_name_exists'),
            'registration_data.required_if' => __('validation.custom_messages.registration_data_required_unless'),
        ]);

        $submittedWorkshopTasks = $this->submittedWorkshopTasks($request);

        $workshopData = $request->all();
        unset($workshopData['editor_step']);
        $workshopData = array_replace(Arr::except($workshopData, ['format', 'course_sessions', 'welcome_enabled', 'welcome_subject', 'welcome_body', 'welcome_send_at']), app(WorkshopCourseSettings::class)->validated($request));
        $workshopData['optional_product_ids'] = $request->input('optional_product_ids', []);
        $workshopData['price_is_automatic'] = $request->input('registration') === 'tickets' && $request->boolean('price_is_automatic');
        $workshopData['allow_pay_at_door'] = $request->boolean('allow_pay_at_door');
        if ($request->input('registration') === 'tickets') {
            PricingVersion::assertSelectable($request->integer('pricing_version_id') ?: null);
            $workshopData['pricing_version_id'] = PricingVersion::forDate(today()->toDateString(), $request->integer('pricing_version_id') ?: null)->id;
        }

        $categoryIds = $this->validatedWorkshopCategoryIds($request);
        $workshopData['user_id'] = auth()->user()->id;
        $workshopData['facilitator_user_id'] = $request->filled('facilitator_user_id')
            ? (string) $request->input('facilitator_user_id')
            : (string) $workshopData['user_id'];
        $participantFiles = $this->validatedParticipantAttachmentNames($request);
        unset($workshopData['category_ids'], $workshopData['participant_files'], $workshopData['workshop_tasks_payload']);
        $this->normalizeWorkshopTypeData($workshopData);
        $this->normalizeWorkshopDeliveryData($workshopData);
        $workshopData['is_private'] = $request->boolean('is_private');
        $workshopData['is_hidden'] = $request->boolean('is_hidden');
        if (($workshopData['status'] ?? null) === 'hidden') {
            $workshopData['status'] = 'open';
            $workshopData['is_hidden'] = true;
        }
        if (($workshopData['status'] ?? null) === 'private') {
            $workshopData['status'] = 'open';
            $workshopData['is_private'] = true;
        }
        if (! in_array(($workshopData['registration'] ?? 'none'), ['tickets'], true)) {
            $workshopData['max_tickets'] = null;
            $workshopData['ticket_group_slug'] = null;
        } else {
            $workshopData['max_attendance'] = null;
            $ticketGroupSlug = UserGroup::normalizeSlug((string) ($workshopData['ticket_group_slug'] ?? ''));
            $workshopData['ticket_group_slug'] = $ticketGroupSlug !== '' ? $ticketGroupSlug : null;
        }
        if (! isset($workshopData['pick_list_template_id']) || trim((string) $workshopData['pick_list_template_id']) === '') {
            $workshopData['pick_list_template_id'] = null;
        }
        if (! array_key_exists('pick_list_notes', $workshopData)) {
            $workshopData['pick_list_notes'] = null;
        }
        if (($workshopData['pick_list_template_id'] ?? null) !== null && trim((string) ($workshopData['pick_list_notes'] ?? '')) === '') {
            $templateNotes = (string) (PickListTemplate::query()
                ->where('id', (int) $workshopData['pick_list_template_id'])
                ->value('description') ?? '');
            $workshopData['pick_list_notes'] = trim($templateNotes) !== '' ? $templateNotes : null;
        }
        if (($workshopData['pick_list_template_id'] ?? null) !== null && ! filled($workshopData['workshop_run_sheet'] ?? null)) {
            $workshopData['workshop_run_sheet'] = PickListTemplate::query()
                ->whereKey($workshopData['pick_list_template_id'])
                ->value('run_sheet');
        }
        if (! in_array(($workshopData['registration'] ?? 'none'), ['link', 'email', 'message'], true)) {
            $workshopData['registration_data'] = null;
        }
        $this->normalizeWorkshopRegistrationData($workshopData);
        $workshopData['early_bird_price'] = trim((string) ($workshopData['early_bird_price'] ?? '')) !== ''
            ? round((float) $workshopData['early_bird_price'], 2)
            : null;
        $earlyBirdEndsAt = trim((string) ($workshopData['early_bird_ends_at'] ?? ''));
        $workshopData['early_bird_ends_at'] = $earlyBirdEndsAt !== '' ? Carbon::parse($earlyBirdEndsAt) : null;
        $workshopData['early_bird_ticket_limit'] = trim((string) ($workshopData['early_bird_ticket_limit'] ?? '')) !== ''
            ? (int) $workshopData['early_bird_ticket_limit']
            : null;
        if (array_key_exists('summary', $workshopData)) {
            $summary = trim((string) ($workshopData['summary'] ?? ''));
            $workshopData['summary'] = $summary !== '' ? $summary : null;
        }
        if (! $workshopData['is_private']) {
            $workshopData['private_code'] = null;
        } else {
            $privateCode = trim((string) ($workshopData['private_code'] ?? ''));
            $workshopData['private_code'] = $privateCode !== '' ? $privateCode : null;
        }
        if (! in_array(($workshopData['registration'] ?? 'none'), ['tickets'], true)) {
            $workshopData['early_bird_price'] = null;
            $workshopData['early_bird_ends_at'] = null;
            $workshopData['early_bird_ticket_limit'] = null;
        }

        if ($workshopData['status'] === 'open' && Carbon::parse($workshopData['starts_at'])->lt(Carbon::now())) {
            $workshopData['status'] = 'closed';
        }

        $workshop = DB::transaction(function () use ($workshopData): Workshop {
            $workshop = Workshop::create($workshopData);

            return $workshop;
        });
        $blueprintService = app(WorkshopBlueprintService::class);
        $hasSubmittedWorkshopTasks = collect($submittedWorkshopTasks ?? [])
            ->contains(fn (array $task): bool => trim((string) ($task['name'] ?? '')) !== '');
        if (! $hasSubmittedWorkshopTasks) {
            $blueprintService->copyTasksFromBlueprint($workshop, $workshop->pick_list_template_id ? (int) $workshop->pick_list_template_id : null);
        } else {
            $blueprintService->saveWorkshopTasks($workshop, $submittedWorkshopTasks);
        }
        $workshop->categories()->sync($categoryIds);
        $workshop->updateFiles($participantFiles, Workshop::PARTICIPANT_ATTACHMENT_COLLECTION);
        if ($request->exists('format')) {
            $workshop->updateFiles($request->input('welcome_files', []), 'welcome_attachments');
        }
        $workshop->updateFiles($request->input('files'));
        $workshop->updateFiles([], 'private');
        app(ReminderService::class)->syncWorkshop($workshop);

        session()->flash('message', 'Workshop has been created');
        session()->flash('message-title', 'Workshop created');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.edit', $workshop);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Workshop $workshop, WorkshopTicketService $ticketService)
    {
        $requestedSlug = trim((string) $request->segment(2));
        if ($requestedSlug !== '' && $requestedSlug !== (string) $workshop->slug) {
            return redirect()->route('workshop.show', $workshop, 301);
        }

        if (! (bool) (auth()->user()?->isAdmin() ?? false) && ! $workshop->isPubliclyVisible()) {
            abort(404);
        }

        $workshop->loadCount([
            'tickets as active_tickets_count' => fn ($query) => $query->whereIn('status', Ticket::activePurchasedStatuses()),
        ]);
        $workshop->loadMissing('categories');
        $ticketService->cleanupExpiredHolds($workshop);
        $availableTickets = $ticketService->availableTickets($workshop);
        $ticketPriceAmount = $ticketService->ticketPriceAmount($workshop);
        $interestCount = $workshop->interests()->count();
        $currentUserInterest = auth()->check()
            ? $workshop->interests()->where('user_id', auth()->id())->first()
            : null;
        $requiresPrivateAccessCode = $workshop->requiresPrivateAccessCode();
        $privateAccessKey = $this->privateAccessSessionKey($workshop);
        $hasPrivateAccess = ! $workshop->isPrivate()
            || (bool) (auth()->user()?->isAdmin() ?? false)
            || ($requiresPrivateAccessCode && (bool) session($privateAccessKey, false));
        $privateLockedNoCode = $workshop->isPrivate() && ! $requiresPrivateAccessCode;

        return view('workshop.show', [
            'workshop' => $workshop,
            'availableTickets' => $availableTickets,
            'canGetTickets' => $ticketService->canStartTicketCheckout($workshop),
            'interestCount' => $interestCount,
            'currentUserInterest' => $currentUserInterest,
            'ticketPriceAmount' => $ticketPriceAmount,
            'ticketHoldMinutes' => $ticketService->holdWindowMinutes($workshop),
            'adminCanViewTickets' => (bool) (auth()->user()?->isAdmin() ?? false) && in_array((string) $workshop->registration, ['tickets'], true),
            'requiresPrivateAccessCode' => $requiresPrivateAccessCode,
            'hasPrivateAccess' => $hasPrivateAccess,
            'privateLockedNoCode' => $privateLockedNoCode,
        ]);
    }

    public function suburb(string $suburb, WorkshopRecommendationService $recommendations): View
    {
        $resolvedSuburb = $recommendations->resolveSuburb($suburb);
        abort_if($resolvedSuburb === null, 404);

        $workshops = $recommendations->forSuburb($resolvedSuburb);

        return view('workshop.suburb', [
            'suburb' => $resolvedSuburb,
            'workshops' => $workshops,
            'nearbySuburbs' => $recommendations->nearbySuburbs($resolvedSuburb),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function admin_edit(Workshop $workshop, WorkshopTicketService $ticketService)
    {
        app(WorkshopBlueprintService::class)->ensureWorkshopTasks($workshop);
        $workshop->loadCount('interests');
        $workshop->loadMissing(['categories', 'pickListTemplate', 'runSheetTasks', 'requestedBy.organisations', 'hostedFor.parent']);
        $workshopTaskDrafts = app(WorkshopBlueprintService::class)->taskDraftsForWorkshop($workshop);
        $workshop->loadCount([
            'tickets as active_tickets_count' => fn ($query) => $query->whereIn('status', Ticket::activePurchasedStatuses()),
            'tickets as attended_tickets_count' => fn ($query) => $query
                ->whereIn('status', Ticket::activePurchasedStatuses())
                ->whereNotNull('attended_at'),
            'attendances as drop_in_attendees_count' => fn ($query) => $query->whereNull('ticket_id'),
        ]);
        $soldTicketCount = $workshop->activeTicketCount();
        $soldEarlyBirdTicketCount = $this->countSoldEarlyBirdTickets($workshop);
        $reservedTicketCount = $ticketService->countReservedTickets($workshop);
        $earlyBirdTicketCount = $this->countReservedEarlyBirdTickets($workshop, $ticketService);
        $maxTicketsRemaining = $workshop->max_tickets !== null
            ? max(0, (int) $workshop->max_tickets - $soldTicketCount)
            : null;
        $earlyBirdTicketLimit = $workshop->earlyBirdTicketLimit();
        $earlyBirdTicketLimitRemaining = $earlyBirdTicketLimit !== null
            ? max(0, $earlyBirdTicketLimit - $soldEarlyBirdTicketCount)
            : null;
        $ticketChangeNotificationRecipients = $this->resolveWorkshopTicketEmailRecipients($workshop);

        return view('admin.workshop.edit', [
            'workshop' => $workshop,
            'workshopTaskDrafts' => $workshopTaskDrafts,
            'pickListTemplates' => PickListTemplate::query()->withCount(['tasks', 'items'])->orderBy('name')->get(),
            'groupSuggestions' => $this->groupSuggestions(),
            'workshopCategories' => WorkshopCategory::query()->orderBy('name')->get(),
            'facilitatorOptions' => $this->facilitatorOptions(),
            'activeTicketCount' => $soldTicketCount,
            'soldTicketCount' => $soldTicketCount,
            'soldEarlyBirdTicketCount' => $soldEarlyBirdTicketCount,
            'reservedTicketCount' => $reservedTicketCount,
            'earlyBirdTicketCount' => $earlyBirdTicketCount,
            'maxTicketsRemaining' => $maxTicketsRemaining,
            'earlyBirdTicketLimitRemaining' => $earlyBirdTicketLimitRemaining,
            'ticketChangeNotificationRecipients' => $ticketChangeNotificationRecipients,
            'ticketChangeNotificationRecipientCount' => count($ticketChangeNotificationRecipients),
        ]);
    }

    public function admin_interests(Workshop $workshop)
    {
        $workshop->load([
            'interests' => fn ($query) => $query
                ->with('user')
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
        ])->loadCount('interests');

        return view('admin.workshop.interests', [
            'workshop' => $workshop,
            'interestRegistrations' => $workshop->interests,
        ]);
    }

    public function admin_media(Request $request, Workshop $workshop): View
    {
        return $request->query('section') === 'photos'
            ? $this->renderWorkshopPhotos($request, $workshop)
            : $this->renderWorkshopFiles($workshop);
    }

    public function admin_files(Workshop $workshop): RedirectResponse
    {
        return redirect()->route('admin.workshop.media', array_merge(
            request()->query(),
            ['workshop' => $workshop],
            ['section' => 'files'],
        ));
    }

    private function renderWorkshopFiles(Workshop $workshop): View
    {
        $attachedFileNames = $workshop->files()
            ->pluck('media.name')
            ->values()
            ->all();

        $files = $workshop->files()
            ->when(trim((string) request()->query('search')) !== '', function ($query) {
                $search = trim((string) request()->query('search'));
                $query->where(function ($builder) use ($search) {
                    $builder->where('title', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%')
                        ->orWhere('consent_notes', 'like', '%'.$search.'%')
                        ->orWhere('file_type', 'like', '%'.$search.'%');
                });
            })
            ->when(request()->query('visibility') === 'public', function ($query) {
                $query->where('visibility', 'public');
            })
            ->when(request()->query('visibility') === 'protected', function ($query) {
                $query->where('visibility', 'protected');
            })
            ->when(request()->query('visibility') === 'private', function ($query) {
                $query->where(function ($builder) {
                    $builder->whereNull('visibility')
                        ->orWhere('visibility', 'private');
                });
            })
            ->orderBy('name')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))
            ->withQueryString();

        return view('admin.workshop.files', [
            'workshop' => $workshop,
            'files' => $files,
            'attachedFileNames' => $attachedFileNames,
            'mediaSection' => 'files',
        ]);
    }

    public function admin_files_update(Request $request, Workshop $workshop): RedirectResponse
    {
        $request->validate([
            'files' => 'nullable|string',
            'files_staged_order' => 'nullable|string',
            'pending_file_keys' => 'nullable|string',
            'pending_files' => 'nullable|array',
            'pending_files.*' => 'file|max:'.max((int) round(Helpers::getMaxUploadSize(auth()->user()) / 1024), 1),
            'pending_files_meta' => 'nullable|array',
            'pending_files_meta.*.title' => 'nullable|string|max:255',
            'pending_files_meta.*.visibility' => ['nullable', Rule::in(['private', 'protected', 'public'])],
            'pending_files_meta.*.notes' => 'nullable|string',
        ]);

        if ($request->hasAny(['files', 'files_staged_order', 'pending_file_keys', 'pending_files'])) {
            $this->syncWorkshopFilesFromRequest($workshop, $request);
            $workshop->updateFiles([], 'private');
        }

        session()->flash('message', 'Workshop files have been updated.');
        session()->flash('message-title', 'Workshop files updated');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'files']);
    }

    public function admin_files_upload(Request $request, Workshop $workshop): JsonResponse
    {
        if ($request->filled('upload_token')) {
            $request->files->set('pending_files', [
                $this->consumeChunkUpload($request, (string) $request->input('upload_token'), (string) $request->input('filename', 'upload')),
            ]);
        }

        $request->validate([
            'pending_file_keys' => 'required|string',
            'pending_files' => 'required|array|size:1',
            'pending_files.*' => 'required|file|max:'.max((int) round(Helpers::getMaxUploadSize(auth()->user()) / 1024), 1),
            'pending_files_meta' => 'nullable|array',
            'pending_files_meta.*.title' => 'nullable|string|max:255',
            'pending_files_meta.*.visibility' => ['nullable', Rule::in(['private', 'protected', 'public'])],
            'pending_files_meta.*.notes' => 'nullable|string',
        ]);

        $before = $workshop->files()->pluck('media.name');
        $uploadedFile = collect($request->file('pending_files', []))->first();
        $duplicateMedia = $uploadedFile instanceof UploadedFile
            ? Media::query()->where('hash', hash_file('sha256', $uploadedFile->path()))->oldest()->first()
            : null;
        $alreadyAttached = $duplicateMedia instanceof Media && $before->contains($duplicateMedia->name);
        $pendingId = trim((string) collect(json_decode((string) $request->input('pending_file_keys'), true))->first());
        $order = $before->map(fn ($name) => ['kind' => 'existing', 'name' => $name])->push([
            'kind' => 'pending',
            'pending_id' => $pendingId,
        ]);

        $request->merge([
            'files' => $before->implode(','),
            'files_staged_order' => $order->toJson(),
        ]);
        $this->syncWorkshopFilesFromRequest($workshop, $request);

        $media = $duplicateMedia instanceof Media
            ? $duplicateMedia
            : $workshop->files()->whereNotIn('media.name', $before)->latest('media.created_at')->first();
        abort_unless($media, 422, 'The uploaded file could not be saved.');

        return response()->json([
            'reused' => $duplicateMedia instanceof Media,
            'already_attached' => $alreadyAttached,
            'uploaded_name' => (string) $request->input('filename', $uploadedFile?->getClientOriginalName() ?? 'upload'),
            'file' => [
                'kind' => 'existing',
                'key' => 'existing:'.$media->name,
                'is_pending_attachment' => true,
                'name' => $media->name,
                'title' => $media->title,
                'mime_type' => $media->mime_type ?? '',
                'size' => (int) ($media->size ?? 0),
                'thumbnail' => $media->thumbnail ?? asset('/thumbnails/unknown.webp'),
                'url' => $media->url ?? '/media/'.rawurlencode($media->name),
                'download_url' => $media->download_url ?? (($media->url ?? '/media/'.rawurlencode($media->name)).'?download=1'),
                'edit_url' => route('admin.media.edit', $media),
                'visibility' => $media->visibility ?? 'private',
                'storage_disk' => $media->storageDiskName(),
                'file_type' => $media->file_type ?? 'File',
                'notes' => $media->consent_notes ?? '',
                'selected' => false,
            ],
        ]);
    }

    public function admin_files_attach(Request $request, Workshop $workshop): JsonResponse
    {
        $validated = $request->validate([
            'media_names' => ['required', 'array', 'min:1', 'max:100'],
            'media_names.*' => ['required', 'string', 'distinct', Rule::exists('media', 'name')],
        ]);
        $existingNames = $workshop->files()->whereIn('media.name', $validated['media_names'])->pluck('media.name');
        $newNames = collect($validated['media_names'])->diff($existingNames)->values();
        foreach ($newNames as $name) {
            $workshop->files()->attach($name, ['collection' => null]);
        }

        return response()->json(['attached' => $newNames->count()]);
    }

    public function admin_files_destroy(Workshop $workshop, Media $media): RedirectResponse
    {
        $workshop->files()->detach($media->name);

        session()->flash('message', 'File removed from workshop.');
        session()->flash('message-title', 'Workshop file removed');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'files']);
    }

    public function admin_files_bulk_update(Request $request, Workshop $workshop): JsonResponse
    {
        $validated = $request->validate([
            'media_names' => ['required', 'array', 'min:1', 'max:100'],
            'media_names.*' => ['required', 'string', 'distinct', Rule::exists('media', 'name')],
            'storage_disk' => ['nullable', Rule::in(['media', 'archive'])],
            'visibility' => ['nullable', Rule::in(['private', 'protected', 'public'])],
        ]);
        $files = $workshop->files()->whereIn('media.name', $validated['media_names'])->get();
        abort_if($files->count() !== count($validated['media_names']), 404);
        foreach ($files as $file) {
            $oldStorageDisk = $file->storageDiskName();
            $changes = array_filter([
                'storage_disk' => $validated['storage_disk'] ?? null,
                'visibility' => $validated['visibility'] ?? null,
            ], fn ($value) => $value !== null && $value !== '');
            if ($changes === []) {
                continue;
            }
            $file->update($changes);
            if (isset($changes['storage_disk']) && $oldStorageDisk !== $file->storageDiskName()) {
                $this->moveWorkshopMediaOriginalToStorageDisk($file, $oldStorageDisk);
            }
        }

        return response()->json(['updated' => $files->count()]);
    }

    public function admin_files_zip(Request $request, Workshop $workshop): BinaryFileResponse
    {
        $validated = $request->validate([
            'media_names' => ['required', 'array', 'min:1', 'max:100'],
            'media_names.*' => ['required', 'string', 'distinct', Rule::exists('media', 'name')],
        ]);
        $files = $workshop->files()->whereIn('media.name', $validated['media_names'])->get();
        abort_if($files->count() !== count($validated['media_names']), 404);
        $zipPath = tempnam(sys_get_temp_dir(), 'workshop-files-');
        abort_if($zipPath === false, 500, 'Could not create zip file.');
        $zip = new \ZipArchive;
        abort_if($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true, 500, 'Could not open zip file.');
        foreach ($files as $file) {
            $path = $file->path();
            if ($path !== null && is_file($path)) {
                $zip->addFile($path, $file->name);
            }
        }
        $zip->close();

        return response()->download($zipPath, 'workshop-'.$workshop->id.'-files.zip')->deleteFileAfterSend(true);
    }

    public function admin_photos(Request $request, Workshop $workshop): RedirectResponse
    {
        return redirect()->route('admin.workshop.media', array_merge(
            $request->query(),
            ['workshop' => $workshop],
            ['section' => 'photos'],
        ));
    }

    private function renderWorkshopPhotos(Request $request, Workshop $workshop): View
    {
        $attachedPhotoNames = $workshop->photos()
            ->pluck('media.name')
            ->values()
            ->all();

        $photos = $workshop->photos()
            ->with('user')
            ->when(trim((string) $request->query('search')) !== '', function ($query) use ($request) {
                $search = trim((string) $request->query('search'));
                $query->where(function ($builder) use ($search) {
                    $builder->where('title', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%')
                        ->orWhere('caption', 'like', '%'.$search.'%')
                        ->orWhere('tags', 'like', '%'.$search.'%');
                });
            })
            ->when($request->query('visibility') === 'public', function ($query) {
                $query->where('visibility', 'public');
            })
            ->when($request->query('visibility') === 'private', function ($query) {
                $query->where(function ($builder) {
                    $builder->whereNull('visibility')
                        ->orWhere('visibility', '!=', 'public');
                });
            })
            ->orderByDesc('photographed_at')
            ->orderByDesc('media.created_at')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))
            ->withQueryString();

        return view('admin.workshop.photos', [
            'workshop' => $workshop,
            'photos' => $photos,
            'attachedPhotoNames' => $attachedPhotoNames,
            'tagOptions' => $this->mediaTagOptions(),
            'mediaSection' => 'photos',
        ]);
    }

    public function admin_photos_store(Request $request, Workshop $workshop): RedirectResponse|JsonResponse
    {
        if ($request->filled('upload_token')) {
            $request->files->set('photos', [
                $this->consumeChunkUpload($request, (string) $request->input('upload_token'), (string) $request->input('filename', 'upload')),
            ]);
        }

        $maxSize = Helpers::getMaxUploadSize(auth()->user());
        $validated = $request->validate([
            'photos' => ['nullable', 'array', 'required_without:existing_media_names'],
            'photos.*' => ['file', 'mimetypes:image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime,video/webm,video/x-msvideo,video/x-m4v', 'max:'.max((int) round($maxSize / 1024), 1)],
            'existing_media_names' => ['nullable', 'array', 'required_without:photos'],
            'existing_media_names.*' => ['string', 'distinct', 'exists:media,name'],
            'existing_media_meta' => ['nullable', 'array'],
            'existing_media_meta.*.storage_disk' => ['nullable', Rule::in(['media', 'archive'])],
            'existing_media_meta.*.visibility' => ['nullable', Rule::in(['private', 'public'])],
            'existing_media_meta.*.tags' => ['nullable', 'string', 'max:255'],
            'photos_meta' => ['nullable', 'array'],
            'photos_meta.*.title' => ['nullable', 'string', 'max:255'],
            'photos_meta.*.visibility' => ['nullable', Rule::in(['private', 'public'])],
            'photos_meta.*.storage_disk' => ['nullable', Rule::in(['media', 'archive'])],
            'photos_meta.*.photographed_at' => ['required', 'date'],
            'photos_meta.*.tags' => ['nullable', 'string', 'max:255'],
            'photos_meta.*.caption' => ['nullable', 'string'],
            'photos_meta.*.consent_notes' => ['nullable', 'string'],
            'photos_meta.*.edit_rotation' => ['nullable', 'integer'],
            'photos_meta.*.edit_crop_top' => ['nullable', 'numeric'],
            'photos_meta.*.edit_crop_right' => ['nullable', 'numeric'],
            'photos_meta.*.edit_crop_bottom' => ['nullable', 'numeric'],
            'photos_meta.*.edit_crop_left' => ['nullable', 'numeric'],
        ], [
            'photos.*.uploaded' => 'The selected media file could not be uploaded. It may exceed the server upload limit of '.Helpers::bytesToString((int) $maxSize).'.',
            'photos.*.max' => 'The selected media file is larger than the upload limit of '.Helpers::bytesToString((int) $maxSize).'.',
            'photos.*.mimetypes' => 'The selected media file must be a JPG, PNG, WebP, GIF, MP4, MOV, WebM, AVI, or M4V file.',
        ]);

        $created = 0;
        $attached = 0;
        $reused = 0;
        $alreadyAttached = 0;

        $existingMedia = Media::query()
            ->whereIn('name', $validated['existing_media_names'] ?? [])
            ->get();

        $existingNames = array_values($validated['existing_media_names'] ?? []);
        foreach ($existingMedia as $media) {
            if (! str_starts_with((string) $media->mime_type, 'image/')
                && ! str_starts_with((string) $media->mime_type, 'video/')) {
                throw ValidationException::withMessages([
                    'existing_media_names' => 'Only existing images or videos can be added to Workshop Photos.',
                ]);
            }

            $wasAttached = $workshop->photos()
                ->where('media.name', $media->name)
                ->wherePivot('collection', 'workshop_photos')
                ->exists();

            $workshop->photos()->syncWithoutDetaching([
                $media->name => ['collection' => 'workshop_photos'],
            ]);

            $metaIndex = array_search($media->name, $existingNames, true);
            $meta = $metaIndex !== false ? (array) (($validated['existing_media_meta'][$metaIndex] ?? [])) : [];
            $oldStorageDisk = $media->storageDiskName();
            $media->update([
                'storage_disk' => $meta['storage_disk'] ?? $media->storageDiskName(),
                'visibility' => $meta['visibility'] ?? $media->visibility,
                'tags' => array_key_exists('tags', $meta) ? (trim((string) $meta['tags']) ?: null) : $media->tags,
            ]);
            if ($oldStorageDisk !== $media->storageDiskName()) {
                $this->moveWorkshopMediaOriginalToStorageDisk($media, $oldStorageDisk);
            }

            if (! $wasAttached) {
                $attached++;
            } else {
                $alreadyAttached++;
            }
        }

        $imageEditor = app(MediaImageEditor::class);
        foreach ($request->file('photos', []) as $index => $file) {
            $meta = (array) ($validated['photos_meta'][$index] ?? []);
            if ($imageEditor->supportsMime($file->getMimeType()) && $imageEditor->hasEdits([
                'rotation' => $meta['edit_rotation'] ?? 0,
                'crop_top' => $meta['edit_crop_top'] ?? 0,
                'crop_right' => $meta['edit_crop_right'] ?? 0,
                'crop_bottom' => $meta['edit_crop_bottom'] ?? 0,
                'crop_left' => $meta['edit_crop_left'] ?? 0,
            ])) {
                $file = $imageEditor->applyToUploadedFile($file, [
                    'rotation' => $meta['edit_rotation'] ?? 0,
                    'crop_top' => $meta['edit_crop_top'] ?? 0,
                    'crop_right' => $meta['edit_crop_right'] ?? 0,
                    'crop_bottom' => $meta['edit_crop_bottom'] ?? 0,
                    'crop_left' => $meta['edit_crop_left'] ?? 0,
                ]);
            }

            $hash = hash_file('sha256', $file->path());
            $duplicateMedia = Media::query()
                ->where('hash', $hash)
                ->oldest()
                ->first();

            if ($duplicateMedia instanceof Media) {
                $wasAttached = $workshop->photos()
                    ->where('media.name', $duplicateMedia->name)
                    ->wherePivot('collection', 'workshop_photos')
                    ->exists();

                $workshop->photos()->syncWithoutDetaching([
                    $duplicateMedia->name => ['collection' => 'workshop_photos'],
                ]);

                if ($wasAttached) {
                    $alreadyAttached++;
                } else {
                    $attached++;
                    $reused++;
                }

                continue;
            }

            $fileName = $this->uniqueMediaFileName($file->getClientOriginalName());
            $storageDisk = in_array((string) ($meta['storage_disk'] ?? 'media'), ['media', 'archive'], true)
                ? (string) ($meta['storage_disk'] ?? 'media')
                : 'media';
            $storage = Storage::disk($storageDisk);
            $exists = $storage->exists($hash);

            if (! $exists && $file->storeAs('/', $hash, $storageDisk) === false) {
                continue;
            }

            $visibility = in_array((string) ($meta['visibility'] ?? 'public'), ['private', 'public'], true)
                ? (string) ($meta['visibility'] ?? 'public')
                : 'public';

            $photographedAt = ! empty($meta['photographed_at'])
                ? (string) $meta['photographed_at']
                : $this->photoTakenAt($file, $workshop)->toDateString();

            $media = Media::create([
                'title' => trim((string) ($meta['title'] ?? '')) ?: Helpers::filenameToTitle($fileName),
                'user_id' => auth()->id(),
                'name' => $fileName,
                'size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'hash' => $hash,
                'storage_disk' => $storageDisk,
                'visibility' => $visibility,
                'photographed_at' => $photographedAt,
                'tags' => trim((string) ($meta['tags'] ?? '')) ?: null,
                'caption' => trim((string) ($meta['caption'] ?? '')) ?: null,
                'consent_notes' => trim((string) ($meta['consent_notes'] ?? '')) ?: null,
            ]);

            if (! $exists) {
                $media->generateVariants(false);
            } else {
                $mediaWithVariants = Media::where('hash', $hash)->where('variants', '!=', '')->orderBy('created_at')->first();
                if ($mediaWithVariants) {
                    $media->variants = $mediaWithVariants->variants;
                    $media->save();
                }
            }

            $workshop->photos()->syncWithoutDetaching([
                $media->name => ['collection' => 'workshop_photos'],
            ]);
            $created++;
        }

        if ($request->expectsJson()) {
            $total = $created + $attached;

            return response()->json([
                'message' => $total.' workshop media item'.($total === 1 ? '' : 's').' added.',
                'created' => $created,
                'attached' => $attached,
                'reused' => $reused,
                'already_attached' => $alreadyAttached,
            ]);
        }

        $total = $created + $attached;
        session()->flash('message', $total.' workshop media item'.($total === 1 ? '' : 's').' added.');
        session()->flash('message-title', 'Media added');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'photos']);
    }

    public function admin_photos_update(Request $request, Workshop $workshop, Media $media): RedirectResponse|JsonResponse
    {
        $this->ensureWorkshopPhoto($workshop, $media);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'visibility' => ['required', Rule::in(['private', 'public'])],
            'storage_disk' => ['required', Rule::in(['media', 'archive'])],
            'caption' => ['nullable', 'string'],
            'consent_notes' => ['nullable', 'string'],
            'tags' => ['nullable', 'string', 'max:255'],
            'photographed_at' => ['nullable', 'date'],
        ]);

        $visibility = in_array((string) $validated['visibility'], ['private', 'public'], true)
            ? (string) $validated['visibility']
            : 'private';

        $oldStorageDisk = $media->storageDiskName();
        $media->update([
            'title' => $validated['title'],
            'visibility' => $visibility,
            'caption' => trim((string) ($validated['caption'] ?? '')) ?: null,
            'consent_notes' => trim((string) ($validated['consent_notes'] ?? '')) ?: null,
            'tags' => trim((string) ($validated['tags'] ?? '')) ?: null,
            'photographed_at' => $validated['photographed_at'] ?? null,
            'storage_disk' => $validated['storage_disk'],
        ]);
        if ($oldStorageDisk !== $media->storageDiskName()) {
            $this->moveWorkshopMediaOriginalToStorageDisk($media, $oldStorageDisk);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Workshop photo metadata updated.',
                'storage_disk' => $media->storageDiskName(),
            ]);
        }

        session()->flash('message', 'Workshop photo metadata updated.');
        session()->flash('message-title', 'Photo updated');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'photos']);
    }

    public function admin_photos_bulk_update(Request $request, Workshop $workshop): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'photos' => ['required', 'array'],
            'photos.*.title' => ['required', 'string', 'max:255'],
            'photos.*.visibility' => ['required', Rule::in(['private', 'public'])],
            'photos.*.storage_disk' => ['required', Rule::in(['media', 'archive'])],
            'photos.*.caption' => ['nullable', 'string'],
            'photos.*.consent_notes' => ['nullable', 'string'],
            'photos.*.tags' => ['nullable', 'string', 'max:255'],
            'photos.*.photographed_at' => ['nullable', 'date'],
        ]);

        $updated = 0;
        foreach ((array) $validated['photos'] as $mediaName => $photoData) {
            $media = Media::find((string) $mediaName);
            if (! $media instanceof Media) {
                continue;
            }

            $this->ensureWorkshopPhoto($workshop, $media);

            $visibility = in_array((string) $photoData['visibility'], ['private', 'public'], true)
                ? (string) $photoData['visibility']
                : 'private';

            $oldStorageDisk = $media->storageDiskName();
            $media->update([
                'title' => $photoData['title'],
                'visibility' => $visibility,
                'caption' => trim((string) ($photoData['caption'] ?? '')) ?: null,
                'consent_notes' => trim((string) ($photoData['consent_notes'] ?? '')) ?: null,
                'tags' => trim((string) ($photoData['tags'] ?? '')) ?: null,
                'photographed_at' => $photoData['photographed_at'] ?? null,
                'storage_disk' => $photoData['storage_disk'],
            ]);
            if ($oldStorageDisk !== $media->storageDiskName()) {
                $this->moveWorkshopMediaOriginalToStorageDisk($media, $oldStorageDisk);
            }
            $updated++;
        }

        session()->flash('message', $updated.' workshop photo'.($updated === 1 ? '' : 's').' updated.');
        session()->flash('message-title', 'Photos updated');
        session()->flash('message-type', 'success');

        if ($request->wantsJson()) {
            return response()->json(['updated' => $updated]);
        }

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'photos']);
    }

    private function moveWorkshopMediaOriginalToStorageDisk(Media $media, string $fromDisk): void
    {
        $hash = trim((string) ($media->hash ?? ''));
        if ($hash === '' || $fromDisk === $media->storageDiskName()) {
            return;
        }

        $source = Storage::disk($fromDisk);
        $target = $media->sourceStorage();
        if (! $source->exists($hash)) {
            return;
        }
        if (! $target->exists($hash)) {
            $stream = $source->readStream($hash);
            if (is_resource($stream)) {
                $target->put($hash, $stream);
            }
        }
        if (! Media::query()->where('hash', $hash)->where('storage_disk', $fromDisk)->where('name', '!=', $media->getKey())->exists()) {
            $source->delete($hash);
        }
    }

    public function admin_photos_destroy(Workshop $workshop, Media $media): RedirectResponse
    {
        $this->ensureWorkshopPhoto($workshop, $media);
        $workshop->photos()->detach($media->name);

        session()->flash('message', 'Photo removed from this workshop. The media file remains in the library.');
        session()->flash('message-title', 'Photo removed');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'photos']);
    }

    public function admin_photos_delete(Workshop $workshop, Media $media): RedirectResponse|JsonResponse
    {
        $this->ensureWorkshopPhoto($workshop, $media);
        $media->delete();

        session()->flash('message', 'Photo has been permanently deleted.');
        session()->flash('message-title', 'Photo deleted');
        session()->flash('message-type', 'danger');

        if (request()->wantsJson()) {
            return response()->json([
                'success' => true,
                'redirect' => route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'photos']),
            ]);
        }

        return redirect()->route('admin.workshop.media', ['workshop' => $workshop, 'section' => 'photos']);
    }

    public function admin_photos_media(Request $request, Workshop $workshop, Media $media): BinaryFileResponse
    {
        $this->ensureWorkshopPhoto($workshop, $media);

        $file = $media->path();
        $mimeType = $media->mime_type;
        $name = $media->name;
        $variant = trim((string) $request->query('variant'));

        if ($variant !== '') {
            $variantFile = $media->getClosestVariant($variant);
            if (! is_string($variantFile['file'] ?? null) || ! is_file((string) $variantFile['file'])) {
                $variant = '';
            }
        }

        if ($variant !== '') {
            $variantFile = $media->getClosestVariant($variant);
            if (! is_string($variantFile['file'] ?? null) || ! is_file((string) $variantFile['file'])) {
                abort(404);
            }
            $file = $variantFile['file'];
            $mimeType = $variantFile['mime_type'];
            $name = $variantFile['name'];
        }

        if ($file === null || ! is_file($file)) {
            abort(404);
        }

        return response()->file($file, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => ($request->boolean('download') ? 'attachment; ' : '').'filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function admin_photos_zip(Request $request, Workshop $workshop): BinaryFileResponse
    {
        $validated = $request->validate([
            'media_names' => ['required', 'array', 'min:1', 'max:100'],
            'media_names.*' => ['required', 'string', 'distinct', Rule::exists('media', 'name')],
        ]);
        $selectedNames = array_values($validated['media_names']);
        $photos = $workshop->photos()->whereIn('media.name', $selectedNames)->get();
        abort_if($photos->count() !== count($selectedNames), 404);

        $zipPath = tempnam(sys_get_temp_dir(), 'workshop-photos-');
        if ($zipPath === false) {
            abort(500, 'Could not create zip file.');
        }

        $zip = new \ZipArchive;
        if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Could not open zip file.');
        }

        foreach ($photos as $photo) {
            $path = $photo->path();
            if ($path !== null && is_file($path)) {
                $zip->addFile($path, $photo->name);
            }
        }
        $zip->close();

        return response()->download($zipPath, 'workshop-'.$workshop->id.'-photos.zip')->deleteFileAfterSend(true);
    }

    private function uniqueMediaFileName(string $originalName): string
    {
        $extension = pathinfo($originalName, PATHINFO_EXTENSION);
        $name = Helpers::cleanFileName(pathinfo($originalName, PATHINFO_FILENAME));
        if ($name === '') {
            $name = 'workshop-photo';
        }

        $fileName = $extension !== '' ? $name.'.'.$extension : $name;
        if (Media::find($fileName) === null) {
            return $fileName;
        }

        $increment = 1;
        do {
            $fileName = $extension !== '' ? $name.'-'.$increment.'.'.$extension : $name.'-'.$increment;
            $increment++;
        } while (Media::find($fileName) !== null);

        return $fileName;
    }

    private function consumeChunkUpload(Request $request, string $uploadToken, string $originalName): UploadedFile
    {
        $chunkUploads = $request->session()->get('chunk_uploads', []);
        $path = $chunkUploads[$uploadToken] ?? null;
        if (! is_string($path) || ! is_file($path)) {
            throw ValidationException::withMessages([
                'upload_token' => 'The uploaded file could not be found. Please select it again.',
            ]);
        }

        unset($chunkUploads[$uploadToken]);
        $request->session()->put('chunk_uploads', $chunkUploads);
        app()->terminating(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        $fileName = Helpers::cleanFileName($originalName);
        if ($fileName === '') {
            $fileName = 'upload';
        }
        $mimeType = mime_content_type($path) ?: 'application/octet-stream';

        return new UploadedFile($path, $fileName, $mimeType, null, true);
    }

    private function ensureWorkshopPhoto(Workshop $workshop, Media $media): void
    {
        if (! $workshop->photos()->where('media.name', $media->name)->exists()) {
            abort(404);
        }
    }

    private function photoTakenAt(UploadedFile $file, ?Workshop $workshop = null): Carbon
    {
        if (function_exists('exif_read_data') && is_file($file->path())) {
            try {
                $exif = @exif_read_data($file->path());
                $date = is_array($exif) ? ($exif['DateTimeOriginal'] ?? $exif['DateTimeDigitized'] ?? $exif['DateTime'] ?? null) : null;
                if (is_string($date) && trim($date) !== '') {
                    return Carbon::createFromFormat('Y:m:d H:i:s', trim($date)) ?: now();
                }
            } catch (Throwable) {
                //
            }
        }

        return $workshop?->starts_at?->copy() ?? now();
    }

    private function mediaTagOptions(): array
    {
        return Media::query()
            ->whereNotNull('tags')
            ->pluck('tags')
            ->flatMap(fn ($tags) => array_map('trim', explode(',', (string) $tags)))
            ->filter()
            ->unique(fn ($tag) => strtolower((string) $tag))
            ->sort()
            ->values()
            ->all();
    }

    private function syncWorkshopFilesFromRequest(Workshop $workshop, Request $request): void
    {
        $existingNames = collect(Helpers::stringToArray((string) $request->input('files', '')))
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->values();

        $pendingFiles = $request->file('pending_files', []);
        $pendingFileKeys = collect(json_decode((string) $request->input('pending_file_keys', '[]'), true))
            ->map(fn ($value) => trim((string) $value))
            ->values();
        $pendingMeta = collect((array) $request->input('pending_files_meta', []));
        $pendingNameMap = [];

        foreach ($pendingFiles as $index => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $pendingId = $pendingFileKeys->get((int) $index, trim((string) ($index ?? '')));
            $meta = (array) ($pendingMeta->get($pendingId) ?? []);
            $hash = hash_file('sha256', $file->path());
            $duplicateMedia = Media::query()->where('hash', $hash)->oldest()->first();
            if ($duplicateMedia instanceof Media) {
                $pendingNameMap[$pendingId] = $duplicateMedia->name;

                continue;
            }

            $fileName = $this->uniqueMediaFileName($file->getClientOriginalName());
            $storage = Storage::disk('archive');
            $exists = $storage->exists($hash);

            if (! $exists && $file->storeAs('/', $hash, 'archive') === false) {
                continue;
            }

            $visibility = in_array((string) ($meta['visibility'] ?? 'public'), ['private', 'protected', 'public'], true)
                ? (string) ($meta['visibility'] ?? 'public')
                : 'public';

            $media = Media::create([
                'title' => trim((string) ($meta['title'] ?? '')) ?: Helpers::filenameToTitle($fileName),
                'user_id' => auth()->id(),
                'name' => $fileName,
                'size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'hash' => $hash,
                'storage_disk' => 'archive',
                'visibility' => $visibility,
                'consent_notes' => trim((string) ($meta['notes'] ?? '')) ?: null,
            ]);

            if (! $exists) {
                $media->generateVariants(false);
            } else {
                $mediaWithVariants = Media::where('hash', $hash)->where('variants', '!=', '')->orderBy('created_at')->first();
                if ($mediaWithVariants) {
                    $media->variants = $mediaWithVariants->variants;
                    $media->save();
                }
            }

            $pendingNameMap[$pendingId] = $media->name;
        }

        $orderedFiles = collect(json_decode((string) $request->input('files_staged_order', '[]'), true))
            ->map(function ($item) use ($pendingNameMap) {
                if (! is_array($item)) {
                    return;
                }

                if (($item['kind'] ?? null) === 'existing') {
                    $name = trim((string) ($item['name'] ?? ''));

                    return $name !== '' ? $name : null;
                }

                if (($item['kind'] ?? null) === 'pending') {
                    $pendingId = trim((string) ($item['pending_id'] ?? ''));

                    return $pendingNameMap[$pendingId] ?? null;
                }

            })
            ->filter()
            ->values()
            ->all();

        if ($orderedFiles === []) {
            $orderedFiles = array_values(array_unique([
                ...$existingNames->all(),
                ...array_values($pendingNameMap),
            ]));
        }

        $workshop->updateFiles($orderedFiles);
    }

    /**
     * Update the specified resource in storage.
     */
    public function admin_update(Request $request, Workshop $workshop, WorkshopTicketService $ticketService, SquareApiService $squareApi)
    {
        $request->validate([
            'title' => 'required',
            'content' => 'required',
            'summary' => 'nullable|string|max:1000',
            'type' => ['required', Rule::in(Workshop::TYPES)],
            'location_id' => 'nullable|exists:locations,id',
            'hosted_for_organisation_id' => 'nullable|exists:organisations,id',
            'requested_by_user_id' => 'nullable|exists:users,id',
            'facilitator_user_id' => ['nullable', Rule::exists('users', 'id')->whereNotNull('email')],
            'starts_at' => 'required',
            'ends_at' => 'required|after:starts_at',
            'publish_at' => 'required',
            'closes_at' => 'required',
            'status' => 'required',
            'registration' => ['required', Rule::in(['none', 'tickets', 'interest', 'link', 'email', 'message'])],
            'is_private' => 'nullable|boolean',
            'is_hidden' => 'nullable|boolean',
            'hero_media_name' => 'required|exists:media,name',
            'registration_data' => 'required_if:registration,link,email,message',
            'price' => ['nullable', 'string', 'max:255'],
            'price_info' => ['nullable', 'string', 'max:255'],
            'participant_information' => 'nullable|string',
            'participant_files' => 'nullable|string',
            'private_code' => 'nullable|string|max:120',
            'price_is_automatic' => 'nullable|boolean',
            'allow_pay_at_door' => 'nullable|boolean',
            'pricing_version_id' => 'nullable|integer|exists:finance_pricing_versions,id',
            'optional_product_ids' => 'nullable|array|max:30',
            'optional_product_ids.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereIn('product_type', ['physical', 'kit', 'digital'])],
            'max_tickets' => 'nullable|integer|min:1|required_if:registration,tickets',
            'max_attendance' => 'nullable|integer|min:1|max:5000',
            'ticket_group_slug' => 'nullable|string|max:80',
            'pick_list_template_id' => 'nullable|exists:pick_list_templates,id',
            'pick_list_notes' => 'nullable|string',
            'early_bird_price' => 'nullable|numeric|min:0',
            'early_bird_ends_at' => 'nullable|date',
            'early_bird_ticket_limit' => 'nullable|integer|min:1',
            'reset_pick_list_customization' => 'nullable|boolean',
            'tickets_json' => 'nullable|string',
            'files_staged_order' => 'nullable|string',
            'pending_files' => 'nullable|array',
            'pending_files.*' => 'file|max:'.max((int) round(Helpers::getMaxUploadSize(auth()->user()) / 1024), 1),
            'pending_files_meta' => 'nullable|array',
            'pending_files_meta.*.title' => 'nullable|string|max:255',
            'pending_files_meta.*.visibility' => ['nullable', Rule::in(['private', 'protected', 'public'])],
            'pending_files_meta.*.notes' => 'nullable|string',
            'notify_ticket_holders' => 'nullable|boolean',
            'ticket_change_email_notes' => 'nullable|string',
            'ticket_change_email_to' => 'nullable|string|max:5000',
            'ticket_change_email_cc' => 'nullable|string|max:5000',
            'ticket_change_email_bcc' => 'nullable|string|max:5000',
            'ticket_change_email_subject' => 'nullable|string|max:255',
            'ticket_change_email_body' => 'nullable|string|max:50000',
            'workshop_tasks_payload' => ['nullable', 'string', 'max:60000'],
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|exists:workshop_categories,id',
        ], [
            'title.required' => __('validation.custom_messages.title_required'),
            'content.required' => __('validation.custom_messages.content_required'),
            'starts_at.required' => __('validation.custom_messages.starts_at_required'),
            'ends_at.required' => __('validation.custom_messages.ends_at_required'),
            'ends_at.after' => __('validation.custom_messages.ends_at_after'),
            'publish_at.required' => __('validation.custom_messages.publish_at_required'),
            'closes_at.required' => __('validation.custom_messages.closes_at_required'),
            'status.required' => __('validation.custom_messages.status_required'),
            'registration.required' => 'Select a registration type.',
            'registration.in' => 'Choose a valid registration type.',
            'hero_media_name.required' => __('validation.custom_messages.hero_media_name_required'),
            'hero_media_name.exists' => __('validation.custom_messages.hero_media_name_exists'),
            'registration_data.required_if' => __('validation.custom_messages.registration_data_required_unless'),
        ]);

        $submittedWorkshopTasks = $this->submittedWorkshopTasks($request, $workshop);

        $workshopData = $request->all();
        unset($workshopData['editor_step']);
        $workshopData = array_replace(Arr::except($workshopData, ['format', 'course_sessions', 'welcome_enabled', 'welcome_subject', 'welcome_body', 'welcome_send_at']), app(WorkshopCourseSettings::class)->validated($request, $workshop));
        $workshopData['optional_product_ids'] = $request->input('optional_product_ids', []);
        $workshopData['price_is_automatic'] = $request->input('registration') === 'tickets' && $request->boolean('price_is_automatic');
        $workshopData['allow_pay_at_door'] = $request->boolean('allow_pay_at_door', (bool) $workshop->allow_pay_at_door);
        if ($request->input('registration') === 'tickets') {
            $savedPlan = DB::table('finance_budgets')->where('workshop_id', $workshop->id)->value('pricing_version_id');
            PricingVersion::assertSelectable($request->integer('pricing_version_id') ?: null, $savedPlan ?? $workshop->pricing_version_id);
            $workshopData['pricing_version_id'] = $savedPlan ?? PricingVersion::forDate(today()->toDateString(), $request->integer('pricing_version_id') ?: ($workshop->pricing_version_id ?? null))->id;
        }

        $workshopData['facilitator_user_id'] = $request->filled('facilitator_user_id')
            ? (string) $request->input('facilitator_user_id')
            : $this->defaultFacilitatorUserId($workshop);
        $categoryIds = $this->validatedWorkshopCategoryIds($request);
        $shouldNotifyTicketHolders = $request->boolean('notify_ticket_holders');
        $ticketChangeEmailNotes = trim((string) $request->input('ticket_change_email_notes', ''));
        $ticketChangeEmailTo = trim((string) $request->input('ticket_change_email_to', ''));
        $ticketChangeEmailCc = trim((string) $request->input('ticket_change_email_cc', ''));
        $ticketChangeEmailBcc = trim((string) $request->input('ticket_change_email_bcc', ''));
        $ticketChangeEmailSubject = trim((string) $request->input('ticket_change_email_subject', ''));
        $ticketChangeEmailBody = trim((string) $request->input('ticket_change_email_body', ''));
        $toRecipients = $this->parseAdditionalEmailRecipients($ticketChangeEmailTo);
        $ccRecipients = $this->parseAdditionalEmailRecipients($ticketChangeEmailCc);
        $additionalBccRecipients = $this->parseAdditionalEmailRecipients($ticketChangeEmailBcc);
        if (count($toRecipients) > 1) {
            throw ValidationException::withMessages([
                'ticket_change_email_to' => 'Enter one To address. Use CC or BCC for additional recipients.',
            ]);
        }
        $workshopCancelReason = trim((string) $request->input('workshop_cancel_reason', ''));
        $resetPickListCustomization = $request->boolean('reset_pick_list_customization');
        $participantFiles = $this->validatedParticipantAttachmentNames($request);
        unset($workshopData['category_ids'], $workshopData['notify_ticket_holders'], $workshopData['ticket_change_email_notes'], $workshopData['participant_files'], $workshopData['workshop_tasks_payload']);
        unset($workshopData['ticket_change_email_to'], $workshopData['ticket_change_email_cc'], $workshopData['ticket_change_email_bcc'], $workshopData['ticket_change_email_subject'], $workshopData['ticket_change_email_body']);
        $this->normalizeWorkshopTypeData($workshopData);
        $this->normalizeWorkshopDeliveryData($workshopData);
        $workshopData['is_private'] = $request->boolean('is_private');
        $workshopData['is_hidden'] = $request->boolean('is_hidden');
        if (($workshopData['status'] ?? null) === 'hidden') {
            $workshopData['status'] = 'open';
            $workshopData['is_hidden'] = true;
        }
        if (($workshopData['status'] ?? null) === 'private') {
            $workshopData['status'] = 'open';
            $workshopData['is_private'] = true;
        }
        if (($workshopData['status'] ?? '') === 'cancelled') {
            $shouldNotifyTicketHolders = false;
        }
        if (! in_array(($workshopData['registration'] ?? 'none'), ['tickets'], true)) {
            $workshopData['max_tickets'] = null;
            $workshopData['ticket_group_slug'] = null;
        } else {
            $workshopData['max_attendance'] = null;
            $ticketGroupSlug = UserGroup::normalizeSlug((string) ($workshopData['ticket_group_slug'] ?? ''));
            $workshopData['ticket_group_slug'] = $ticketGroupSlug !== '' ? $ticketGroupSlug : null;
        }
        if (! isset($workshopData['pick_list_template_id']) || trim((string) $workshopData['pick_list_template_id']) === '') {
            $workshopData['pick_list_template_id'] = null;
        }
        $existingTemplateId = $workshop->pick_list_template_id !== null ? (int) $workshop->pick_list_template_id : null;
        $newTemplateId = $workshopData['pick_list_template_id'] !== null ? (int) $workshopData['pick_list_template_id'] : null;
        $templateChanged = $resetPickListCustomization || $existingTemplateId !== $newTemplateId;
        $pickListIsCustomized = $resetPickListCustomization ? false : (bool) $workshop->pick_list_is_customized;

        if ($templateChanged) {
            $workshopData['run_sheet_completed_task_ids'] = null;
            $workshopData['workshop_run_sheet'] = $newTemplateId !== null
                ? PickListTemplate::query()->whereKey($newTemplateId)->value('run_sheet')
                : null;
        }

        if ($resetPickListCustomization) {
            $workshopData['pick_list_is_customized'] = false;
            $workshopData['pick_list_custom_items'] = null;
        }

        if (! $pickListIsCustomized && $templateChanged) {
            if ($newTemplateId === null) {
                $workshopData['pick_list_notes'] = null;
            } else {
                $templateNotes = (string) (PickListTemplate::query()
                    ->where('id', $newTemplateId)
                    ->value('description') ?? '');
                $workshopData['pick_list_notes'] = trim($templateNotes) !== '' ? $templateNotes : null;
            }
        } else {
            if (! array_key_exists('pick_list_notes', $workshopData)) {
                $workshopData['pick_list_notes'] = $workshop->pick_list_notes;
            }
            if (($workshopData['pick_list_template_id'] ?? null) !== null && trim((string) ($workshopData['pick_list_notes'] ?? '')) === '') {
                $templateNotes = (string) (PickListTemplate::query()
                    ->where('id', (int) $workshopData['pick_list_template_id'])
                    ->value('description') ?? '');
                $workshopData['pick_list_notes'] = trim($templateNotes) !== '' ? $templateNotes : null;
            }
        }
        if (! in_array(($workshopData['registration'] ?? 'none'), ['link', 'email', 'message'], true)) {
            $workshopData['registration_data'] = null;
        }
        $this->normalizeWorkshopRegistrationData($workshopData);
        $workshopData['early_bird_price'] = trim((string) ($workshopData['early_bird_price'] ?? '')) !== ''
            ? round((float) $workshopData['early_bird_price'], 2)
            : null;
        $earlyBirdEndsAt = trim((string) ($workshopData['early_bird_ends_at'] ?? ''));
        $workshopData['early_bird_ends_at'] = $earlyBirdEndsAt !== '' ? Carbon::parse($earlyBirdEndsAt) : null;
        $workshopData['early_bird_ticket_limit'] = trim((string) ($workshopData['early_bird_ticket_limit'] ?? '')) !== ''
            ? (int) $workshopData['early_bird_ticket_limit']
            : null;
        if (array_key_exists('summary', $workshopData)) {
            $summary = trim((string) ($workshopData['summary'] ?? ''));
            $workshopData['summary'] = $summary !== '' ? $summary : null;
        }
        if (! $workshopData['is_private']) {
            $workshopData['private_code'] = null;
        } else {
            $privateCode = trim((string) ($workshopData['private_code'] ?? ''));
            $workshopData['private_code'] = $privateCode !== '' ? $privateCode : null;
        }
        if (! in_array(($workshopData['registration'] ?? 'none'), ['tickets'], true)) {
            $workshopData['early_bird_price'] = null;
            $workshopData['early_bird_ends_at'] = null;
            $workshopData['early_bird_ticket_limit'] = null;
        }

        if (in_array(($workshopData['registration'] ?? 'none'), ['tickets'], true)) {
            $reservedTicketCount = $ticketService->countReservedTickets($workshop);
            $earlyBirdTicketCount = $this->countReservedEarlyBirdTickets($workshop, $ticketService);

            if (($workshopData['max_tickets'] ?? null) !== null) {
                $newMaxTickets = (int) $workshopData['max_tickets'];
                if ($newMaxTickets < $reservedTicketCount) {
                    throw ValidationException::withMessages([
                        'max_tickets' => 'At least '.$reservedTicketCount.' ticket'.($reservedTicketCount === 1 ? '' : 's').' are already sold or reserved.',
                    ]);
                }
            }

            if (($workshopData['early_bird_ticket_limit'] ?? null) !== null) {
                $newEarlyBirdTicketLimit = (int) $workshopData['early_bird_ticket_limit'];
                if ($newEarlyBirdTicketLimit < $earlyBirdTicketCount) {
                    throw ValidationException::withMessages([
                        'early_bird_ticket_limit' => 'At least '.$earlyBirdTicketCount.' early-bird ticket'.($earlyBirdTicketCount === 1 ? '' : 's').' are already sold or reserved.',
                    ]);
                }
            }
        }

        $originalEarlyBirdTicketLimit = $workshop->earlyBirdTicketLimit() ?? 0;
        $newEarlyBirdTicketLimit = ($workshopData['early_bird_ticket_limit'] ?? null) !== null
            ? (int) $workshopData['early_bird_ticket_limit']
            : null;
        $shouldReflagEarlyBirdTickets = $newEarlyBirdTicketLimit !== null && $newEarlyBirdTicketLimit > $originalEarlyBirdTicketLimit;

        if ($workshopData['status'] === 'open' && Carbon::parse($workshopData['starts_at'])->lt(Carbon::now())) {
            $workshopData['status'] = 'closed';
        }

        $ticketChangeSummary = $this->buildWorkshopTicketChangeSummary($workshop, $workshopData);
        $previousStatus = (string) $workshop->status;

        $changingAwayFromManagedTickets = $workshop->registration === 'tickets'
            && ! in_array(($workshopData['registration'] ?? 'none'), ['tickets'], true);
        if ($changingAwayFromManagedTickets) {
            $hasActiveTickets = Ticket::query()
                ->where('workshop_id', $workshop->id)
                ->whereIn('status', Ticket::activePurchasedStatuses())
                ->exists();

            if ($hasActiveTickets) {
                session()->flash('message', 'This workshop cannot be changed from managed tickets while active tickets exist. Cancel/refund active tickets first.');
                session()->flash('message-title', 'Update blocked');
                session()->flash('message-type', 'danger');

                return redirect()->route('admin.workshop.edit', $workshop);
            }
        }

        DB::transaction(function () use ($workshop, $workshopData): void {
            $workshop->update($workshopData);
        });
        $blueprintService = app(WorkshopBlueprintService::class);
        $hasSubmittedWorkshopTasks = collect($submittedWorkshopTasks ?? [])
            ->contains(fn (array $task): bool => trim((string) ($task['name'] ?? '')) !== '');
        if ($templateChanged && ! $hasSubmittedWorkshopTasks) {
            $blueprintService->copyTasksFromBlueprint($workshop, $newTemplateId);
        } elseif ($submittedWorkshopTasks !== null) {
            $blueprintService->saveWorkshopTasks($workshop, $submittedWorkshopTasks);
        } else {
            $blueprintService->ensureWorkshopTasks($workshop);
        }
        $workshop->categories()->sync($categoryIds);
        $workshop->updateFiles($participantFiles, Workshop::PARTICIPANT_ATTACHMENT_COLLECTION);
        if ($request->exists('format')) {
            $workshop->updateFiles($request->input('welcome_files', []), 'welcome_attachments');
        }
        app(ReminderService::class)->syncWorkshop($workshop->fresh());
        if ($shouldReflagEarlyBirdTickets && $newEarlyBirdTicketLimit !== null) {
            $this->reflagEarlyBirdTicketsForLimit($workshop, $newEarlyBirdTicketLimit);
        }
        $cancelSummary = null;
        $workshopCancelled = $previousStatus !== 'cancelled' && ($workshopData['status'] ?? '') === 'cancelled';
        $usesManagedTickets = in_array((string) ($workshopData['registration'] ?? $workshop->registration), ['tickets'], true);
        if ($workshopCancelled && $usesManagedTickets) {
            $activeTicketIds = Ticket::query()
                ->where('workshop_id', $workshop->id)
                ->whereIn('status', Ticket::activePurchasedStatuses())
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->values()
                ->all();

            if ($activeTicketIds !== []) {
                $bulkRequest = Request::create(route('admin.ticket.cancel.bulk'), 'POST', [
                    'ticket_ids' => $activeTicketIds,
                    'process_square_refund' => 1,
                    'email_customer' => 1,
                    'reason' => $workshopCancelReason !== ''
                        ? $workshopCancelReason
                        : "We're sorry, but this workshop has been cancelled. Please see below for your refund or credit details.",
                ]);
                $bulkRequest->setLaravelSession($request->session());
                $bulkRequest->setUserResolver(fn () => $request->user());
                $bulkRequest->headers->set('Accept', 'application/json');

                $bulkResponse = app(TicketController::class)->adminBulkCancel($bulkRequest, $squareApi);
                $cancelSummary = $bulkResponse instanceof JsonResponse ? $bulkResponse->getData(true) : null;
            }
        }

        $message = 'Workshop has been updated.';
        $messageTitle = 'Workshop updated';
        $messageType = 'success';

        if ($workshopCancelled) {
            $message = 'Workshop has been cancelled.';
            $messageTitle = 'Workshop cancelled';
        }

        if (is_array($cancelSummary)) {
            $cancelledCount = (int) ($cancelSummary['cancelled_count'] ?? 0);
            $failedCount = (int) ($cancelSummary['failed_count'] ?? 0);
            $message = 'Workshop has been cancelled and '.$cancelledCount.' ticket'.($cancelledCount === 1 ? '' : 's').' were cancelled.';
            if ($failedCount > 0) {
                $message .= ' '.$failedCount.' ticket'.($failedCount === 1 ? ' could' : 's could').' not be cancelled.';
            }
            $messageTitle = 'Workshop cancelled';
            $messageType = $failedCount > 0 ? 'warning' : 'success';
        }

        if ($shouldNotifyTicketHolders && $ticketChangeSummary !== null) {
            try {
                $recipientCount = $this->notifyWorkshopTicketHoldersOfChange(
                    $workshop->fresh('location'),
                    $ticketChangeSummary,
                    $ticketChangeEmailNotes,
                    $additionalBccRecipients,
                    $toRecipients,
                    $ccRecipients,
                    $ticketChangeEmailSubject,
                    $ticketChangeEmailBody,
                );

                if ($recipientCount > 0) {
                    $message = 'Workshop has been updated and an email was queued to '
                        .$recipientCount.' recipient'.($recipientCount === 1 ? '' : 's').'.';
                } else {
                    $message = 'Workshop has been updated, but no active ticket-holder email addresses were found for this change notice.';
                    $messageType = 'warning';
                }
            } catch (Throwable $e) {
                report($e);

                $message = 'Workshop has been updated, but the change email could not be queued.';
                $messageTitle = 'Workshop updated';
                $messageType = 'warning';
            }
        }

        session()->flash('message', $message);
        session()->flash('message-title', $messageTitle);
        session()->flash('message-type', $messageType);

        return redirect()->route('admin.workshop.edit', $workshop);
    }

    public function privateAccess(Request $request, Workshop $workshop): RedirectResponse
    {
        if (! (bool) (auth()->user()?->isAdmin() ?? false) && ! $workshop->isPubliclyVisible()) {
            abort(404);
        }

        if (! $workshop->isPrivate() || ! $workshop->requiresPrivateAccessCode()) {
            return redirect()->route('workshop.show', $workshop);
        }

        $validated = $request->validate([
            'private_code' => ['required', 'string', 'max:120'],
        ]);

        if (! $workshop->matchesPrivateAccessCode($validated['private_code'] ?? null)) {
            throw ValidationException::withMessages([
                'private_code' => 'The access code is incorrect.',
            ]);
        }

        session()->put($this->privateAccessSessionKey($workshop), true);

        if ($workshop->registration === 'link' && trim((string) ($workshop->registration_data ?? '')) !== '') {
            $registrationUrl = trim((string) ($workshop->registration_data ?? ''));
            if ($this->isSafeHttpUrl($registrationUrl)) {
                return redirect()->route('workshop.registration.redirect', $workshop);
            }
        }

        return redirect()->route('workshop.show', $workshop);
    }

    public function registrationRedirect(Workshop $workshop): RedirectResponse
    {
        if (! (bool) (auth()->user()?->isAdmin() ?? false) && ! $workshop->isPubliclyVisible()) {
            abort(404);
        }

        $hasPrivateAccess = ! $workshop->isPrivate()
            || (bool) (auth()->user()?->isAdmin() ?? false)
            || ($workshop->requiresPrivateAccessCode()
                && (bool) session($this->privateAccessSessionKey($workshop), false));

        $registrationUrl = trim((string) ($workshop->registration_data ?? ''));
        if ($workshop->registration !== 'link' || ! $hasPrivateAccess || ! $this->isSafeHttpUrl($registrationUrl)) {
            return redirect()->route('workshop.show', $workshop);
        }

        return redirect()->away($registrationUrl);
    }

    public function interest(Request $request, Workshop $workshop): RedirectResponse
    {
        if (! (bool) (auth()->user()?->isAdmin() ?? false) && ! $workshop->isPubliclyVisible()) {
            abort(404);
        }

        if ($workshop->status !== 'open' || $workshop->registration !== 'interest') {
            abort(404);
        }

        $requiresPrivateAccessCode = $workshop->requiresPrivateAccessCode();
        $hasPrivateAccess = ! $workshop->isPrivate()
            || (bool) (auth()->user()?->isAdmin() ?? false)
            || ($requiresPrivateAccessCode && (bool) session($this->privateAccessSessionKey($workshop), false));
        if (! $hasPrivateAccess) {
            abort(404);
        }

        if (auth()->check()) {
            $action = trim((string) $request->input('action', 'add'));
            $user = $request->user();
            if (! $user instanceof User) {
                abort(403);
            }

            if ($action === 'remove') {
                WorkshopInterest::query()
                    ->where('workshop_id', $workshop->id)
                    ->where('user_id', $user->id)
                    ->delete();

                session()->flash('message', 'Your interest has been removed.');
                session()->flash('message-title', 'Interest updated');
                session()->flash('message-type', 'success');

                return redirect()->route('workshop.show', $workshop);
            }

            $interest = WorkshopInterest::query()->firstOrCreate(
                [
                    'workshop_id' => $workshop->id,
                    'user_id' => $user->id,
                ],
                [
                    'name' => trim((string) $user->getName()),
                    'email' => strtolower(trim((string) $user->email)),
                    'phone' => trim((string) ($user->phone ?? '')),
                ],
            );

            if ($interest->wasRecentlyCreated) {
                $this->notifyAdminOfWorkshopInterest($workshop, $interest);
            }

            session()->flash('message', 'Thanks, your interest has been recorded.');
            session()->flash('message-title', 'Interest recorded');
            session()->flash('message-type', 'success');

            return redirect()->route('workshop.show', $workshop);
        }

        $validated = Validator::make($request->all(), [
            'interest_name' => ['required', 'string', 'max:120'],
            'interest_email' => ['required', 'email', 'max:255'],
            'interest_phone' => ['nullable', 'string', 'max:60'],
        ])->validate();

        $name = trim((string) ($validated['interest_name'] ?? ''));
        $email = strtolower(trim((string) ($validated['interest_email'] ?? '')));
        $phone = trim((string) ($validated['interest_phone'] ?? ''));

        $existingUser = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existingUser instanceof User) {
            $alreadyInterested = WorkshopInterest::query()
                ->where('workshop_id', $workshop->id)
                ->where('user_id', $existingUser->id)
                ->exists();

            if ($alreadyInterested) {
                session()->flash('message', 'Your interest has already been recorded.');
                session()->flash('message-title', 'Already interested');
                session()->flash('message-type', 'warning');

                return redirect()->route('workshop.show', $workshop);
            }
        }

        [$firstname, $surname] = $this->splitFullName($name);
        $userId = $this->resolveAttendanceUserId($email, $firstname, $surname, $phone);

        if ($userId === null || $userId === '') {
            throw ValidationException::withMessages([
                'interest_email' => 'We could not create a contact for this expression of interest.',
            ]);
        }

        $interest = WorkshopInterest::query()->create([
            'workshop_id' => $workshop->id,
            'user_id' => $userId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
        ]);

        $this->notifyAdminOfWorkshopInterest($workshop, $interest);

        session()->flash('message', 'Thanks, your interest has been recorded.');
        session()->flash('message-title', 'Interest recorded');
        session()->flash('message-type', 'success');

        return redirect()->route('workshop.show', $workshop);
    }

    private function notifyAdminOfWorkshopInterest(Workshop $workshop, WorkshopInterest $interest): void
    {
        $recipients = $this->workshopInterestAdminRecipients();
        if ($recipients === []) {
            return;
        }

        $workshop->loadMissing('location');
        $adminUrl = route('admin.workshop.interests', $workshop);
        $publicUrl = route('workshop.show', $workshop);

        foreach ($recipients as $recipient) {
            dispatch(new SendEmail(
                $recipient,
                new WorkshopInterestAdminNotification($workshop, $interest, $adminUrl, $publicUrl)
            ))->onQueue('mail');
        }
    }

    /**
     * @return array<int, string>
     */
    private function workshopInterestAdminRecipients(): array
    {
        $configured = preg_split('/[;,]+/', (string) config('mail.admin_bcc', 'admin@stemmechanics.com.au')) ?: [];

        return collect($configured)
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->filter(fn ($email) => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    public function admin_tickets(Workshop $workshop, Request $request)
    {
        $bulkEmailRecipientCount = count($this->resolveWorkshopTicketEmailRecipients($workshop));
        $smsRecipients = $this->resolveWorkshopTicketSmsRecipients($workshop);
        $smsRecipientCount = count(array_filter($smsRecipients, fn (array $recipient): bool => (bool) $recipient['can_message']));
        $smsDefaultRecipientIds = array_map(
            fn (array $recipient): string => (string) $recipient['ticket_id'],
            array_values(array_filter($smsRecipients, fn (array $recipient): bool => (bool) $recipient['can_message']))
        );
        $availableTicketCount = app(WorkshopTicketService::class)->availableTickets($workshop);
        $smsFlowConfigured = app(SmsFlowService::class)->isConfigured();

        $activeTicketCount = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->count();
        $workshop->setAttribute('active_tickets_count', $activeTicketCount);

        $showInvoiceColumn = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->where('status', '!=', Ticket::STATUS_HOLD)
            ->whereNotNull('invoice_id')
            ->exists();

        $query = Ticket::query()
            ->with(['user', 'invoice.allocations.customerPayment'])
            ->where('workshop_id', $workshop->id)
            ->where('status', '!=', Ticket::STATUS_HOLD);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search', ''));
            $query->where(function ($builder) use ($search) {
                $builder->where('reference_code', 'like', '%'.$search.'%')
                    ->orWhere('firstname', 'like', '%'.$search.'%')
                    ->orWhere('surname', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%');
            });
        }

        $tickets = $query
            ->orderByRaw(
                'CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END ASC',
                [Ticket::STATUS_CANCELLED, Ticket::STATUS_REISSUED]
            )
            ->orderByDesc('created_at')
            ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))
            ->onEachSide(1);

        return view('admin.workshop.tickets', [
            'workshop' => $workshop,
            'tickets' => $tickets,
            'activeTicketCount' => $activeTicketCount,
            'availableTicketCount' => $availableTicketCount,
            'showInvoiceColumn' => $showInvoiceColumn,
            'bulkEmailRecipientCount' => $bulkEmailRecipientCount,
            'smsRecipients' => $smsRecipients,
            'smsRecipientCount' => $smsRecipientCount,
            'smsDefaultRecipientIds' => $smsDefaultRecipientIds,
            'smsFlowConfigured' => $smsFlowConfigured,
        ]);
    }

    public function admin_ticket_attendee_options(Workshop $workshop, Request $request): JsonResponse
    {
        abort_unless((string) $workshop->registration === 'tickets', 404);

        $validated = $request->validate(['search' => ['nullable', 'string', 'max:254']]);
        $search = mb_strtolower(trim($validated['search'] ?? ''));
        if (mb_strlen($search) < 3) {
            return response()->json(['users' => []]);
        }

        $prefix = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $users = User::query()
            ->whereNull('anonymized_at')
            ->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$prefix.'%'])
            ->orderBy('email')
            ->limit(8)
            ->get(['id', 'email', 'firstname', 'surname', 'phone'])
            ->map(fn (User $user): array => [
                'id' => (string) $user->id,
                'email' => (string) $user->email,
                'firstname' => (string) $user->firstname,
                'surname' => (string) $user->surname,
                'phone' => (string) $user->phone,
            ]);

        return response()->json(['users' => $users]);
    }

    public function admin_tickets_store(
        Request $request,
        Workshop $workshop,
        AdminWorkshopTicketService $adminWorkshopTicketService,
        ManualWorkshopTicketEmailService $manualWorkshopTicketEmailService
    ): RedirectResponse {
        $validated = $request->validate([
            'manual_ticket_type' => ['required', Rule::in(['free', 'reserve'])],
            'firstname' => ['required', 'string', 'max:120'],
            'surname' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:60'],
            'email_ticket' => ['nullable', 'boolean'],
        ]);

        $manualTicketType = (string) ($validated['manual_ticket_type'] ?? 'free');
        $shouldEmailTicket = $request->boolean('email_ticket', true);
        $result = $adminWorkshopTicketService->create($workshop, [
            'firstname' => trim((string) ($validated['firstname'] ?? '')),
            'surname' => trim((string) ($validated['surname'] ?? '')),
            'email' => strtolower(trim((string) ($validated['email'] ?? ''))),
            'phone' => trim((string) ($validated['phone'] ?? '')),
        ], $manualTicketType);

        $ticket = $result['ticket'];
        $invoice = $result['invoice'];
        $ticketReference = (string) ($ticket->reference_code ?: $ticket->id);
        $messageType = 'success';
        $message = $invoice
            ? 'Reserved ticket '.$ticketReference.' created with invoice '.$invoice->invoice_number.'.'
            : 'Free ticket '.$ticketReference.' created.';

        if ($shouldEmailTicket) {
            try {
                $manualWorkshopTicketEmailService->sendCreatedTicket($ticket, $invoice, $manualTicketType);
                $message .= ' Ticket email queued to '.strtolower(trim((string) ($ticket->email ?? ''))).'.';
            } catch (Throwable $e) {
                report($e);
                $messageType = 'warning';
                $message .= ' The ticket was created, but the email could not be queued.';
            }
        }

        session()->flash('message', $message);
        session()->flash('message-title', 'Ticket created');
        session()->flash('message-type', $messageType);

        return redirect()->route('admin.workshop.tickets', $workshop);
    }

    public function admin_tickets_email(Request $request, Workshop $workshop): RedirectResponse
    {
        $validated = $request->validate([
            'email_subject' => ['required', 'string', 'max:255'],
            'email_message' => ['required', 'string'],
        ]);

        $subject = trim((string) ($validated['email_subject'] ?? ''));
        $message = trim((string) ($validated['email_message'] ?? ''));
        $recipients = $this->resolveWorkshopTicketEmailRecipients($workshop);

        if ($recipients === []) {
            session()->flash('message', 'No ticket-holder or linked-user email addresses were found for this workshop.');
            session()->flash('message-title', 'No recipients');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        [$initiatedByEmail, $initiatedByName] = $this->getMailInitiatorIdentity();
        $toEmail = $initiatedByEmail;
        if ($toEmail === null) {
            $fallback = trim((string) config('mail.from.address', ''));
            $toEmail = $fallback !== '' ? $fallback : null;
        }
        if ($toEmail === null) {
            $fallback = trim((string) config('mail.admin_bcc', ''));
            $toEmail = $fallback !== '' ? $fallback : null;
        }

        if ($toEmail === null || ! filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            session()->flash('message', 'Unable to send email: no valid sender/admin email address is configured.');
            session()->flash('message-title', 'Email failed');
            session()->flash('message-type', 'danger');

            return redirect()->back();
        }

        try {
            dispatch(new SendEmail($toEmail, new WorkshopTicketBroadcast(
                subjectLine: $subject,
                workshopTitle: (string) ($workshop->title ?? 'Workshop'),
                messageBody: $message,
                bccRecipients: $recipients,
                initiatedByEmail: $initiatedByEmail,
                initiatedByName: $initiatedByName,
            )))->onQueue('mail');
        } catch (Throwable $e) {
            report($e);

            session()->flash('message', 'Workshop email failed: '.$e->getMessage());
            session()->flash('message-title', 'Email failed');
            session()->flash('message-type', 'danger');

            return redirect()->back();
        }

        session()->flash('message', 'Email sent to '.count($recipients).' recipient'.(count($recipients) == 1 ? '' : 's').'.');
        session()->flash('message-title', 'Email queued');
        session()->flash('message-type', 'success');

        return redirect()->back();
    }

    public function admin_tickets_sms(
        Request $request,
        Workshop $workshop,
        SmsFlowService $smsFlowService,
        SmsFlowMessageService $smsFlowMessageService
    ): RedirectResponse {
        if (! $smsFlowService->isConfigured()) {
            session()->flash('message', 'SMSFlow API key is not configured.');
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $validated = $request->validate([
            'sms_message' => ['required', 'string', 'max:500'],
            'sms_recipient_ids' => ['required', 'array', 'min:1'],
            'sms_recipient_ids.*' => ['required', 'integer'],
        ]);

        $message = trim((string) ($validated['sms_message'] ?? ''));
        $selectedRecipientIds = collect($validated['sms_recipient_ids'] ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($selectedRecipientIds->isEmpty()) {
            session()->flash('message', 'Select at least one ticket holder to message.');
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $tickets = Ticket::query()
            ->with('user')
            ->where('workshop_id', $workshop->id)
            ->whereIn('id', $selectedRecipientIds->all())
            ->where('status', '!=', Ticket::STATUS_HOLD)
            ->orderBy('reference_code')
            ->orderBy('id')
            ->get();

        if ($tickets->isEmpty()) {
            session()->flash('message', 'No selected ticket holders could be found.');
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $sendTargets = [];
        $missingPhones = [];

        foreach ($tickets as $ticket) {
            $phone = $this->resolveWorkshopTicketSmsPhone($ticket);

            if ($phone === null) {
                $missingPhones[] = (string) ($ticket->reference_code ?: '#'.$ticket->id);

                continue;
            }

            $sendTargets[] = [
                'ticket_id' => (int) $ticket->id,
                'reference' => (string) ($ticket->reference_code ?: '#'.$ticket->id),
                'name' => trim((string) (($ticket->firstname ?? '').' '.($ticket->surname ?? ''))) ?: null,
                'phone' => $phone,
            ];
        }

        if ($sendTargets === []) {
            session()->flash('message', 'None of the selected ticket holders have a mobile number available.');
            session()->flash('message-title', 'SMS not sent');
            session()->flash('message-type', 'warning');

            return redirect()->back();
        }

        $successfulSends = 0;
        $failedSends = [];
        $referenceBase = 'workshop-'.$workshop->id;

        foreach ($sendTargets as $target) {
            try {
                $smsFlowMessageService->send(
                    (string) $target['phone'],
                    $message,
                    [
                        'reference' => $referenceBase.'-ticket-'.$target['ticket_id'],
                        'origin' => 'admin.workshop.tickets',
                        'recipient_name' => (string) ($target['name'] ?? ''),
                        'initiated_by_user_id' => (string) (auth()->id() ?? ''),
                        'initiated_by_name' => trim((string) (auth()->user()?->getName() ?? '')) ?: null,
                        'context' => [
                            'source' => 'admin.workshop.tickets',
                            'workshop_id' => (int) $workshop->id,
                            'ticket_id' => (int) $target['ticket_id'],
                        ],
                    ]
                );
                $successfulSends++;
            } catch (Throwable $e) {
                report($e);
                $failedSends[] = [
                    'ticket' => (string) $target['reference'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        if ($successfulSends === 0) {
            $errorMessage = 'SMS delivery failed.';
            if ($failedSends !== []) {
                $errorMessage .= ' '.implode(' ', array_map(
                    fn (array $failure): string => $failure['ticket'].': '.$failure['error'],
                    array_slice($failedSends, 0, 2)
                ));
            }
            if ($missingPhones !== []) {
                $errorMessage .= ' '.count($missingPhones).' selected ticket holder'.(count($missingPhones) === 1 ? ' was' : 's were').' skipped because no mobile number was available.';
            }

            session()->flash('message', $errorMessage);
            session()->flash('message-title', 'SMS failed');
            session()->flash('message-type', 'danger');

            return redirect()->back();
        }

        $messageText = 'SMS sent to '.$successfulSends.' recipient'.($successfulSends === 1 ? '' : 's').'.';
        if ($missingPhones !== []) {
            $messageText .= ' '.count($missingPhones).' selected ticket holder'.(count($missingPhones) === 1 ? ' was' : 's were').' skipped because no mobile number was available.';
        }
        if ($failedSends !== []) {
            $messageText .= ' '.count($failedSends).' failed.';
        }

        session()->flash('message', $messageText);
        session()->flash('message-title', 'SMS queued');
        session()->flash('message-type', ($failedSends === [] && $missingPhones === []) ? 'success' : 'warning');

        return redirect()->back();
    }

    public function admin_tickets_pdf(Workshop $workshop): Response
    {
        if (! class_exists(DomPdf::class)) {
            abort(500, 'PDF renderer is not available. Please install barryvdh/laravel-dompdf.');
        }

        $currentTickets = Ticket::query()->with(['user', 'invoice'])
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->orderBy('firstname')
            ->orderBy('surname')
            ->orderBy('id')
            ->get();

        request()->attributes->set('security_export_count', $currentTickets->count());

        return DomPdf::loadView('pdf.workshop-ticket-roll', [
            'workshop' => $workshop->loadMissing('location'),
            'currentTickets' => $currentTickets,
            'session' => app(WorkshopSessionAttendance::class)->selected($workshop, request('session_id')),
        ])->setPaper('a4', 'landscape')->setOption([
            'enable_font_subsetting' => true,
        ])->stream($this->workshopExportFilename($workshop, 'Sign-In', 'pdf'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function admin_destroy(Request $request, Workshop $workshop): RedirectResponse|JsonResponse
    {
        $hasActiveTickets = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->exists();
        if ($hasActiveTickets) {
            session()->flash('message', 'This workshop cannot be deleted while active tickets exist. Cancel/refund active tickets first.');
            session()->flash('message-title', 'Delete blocked');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.workshop.edit', $workshop);
        }

        $hasHistoricalTickets = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->where('status', '!=', Ticket::STATUS_HOLD)
            ->exists();
        if ($hasHistoricalTickets) {
            session()->flash('message', 'This workshop cannot be deleted because ticket records must be retained.');
            session()->flash('message-title', 'Delete blocked');
            session()->flash('message-type', 'danger');

            return redirect()->route('admin.workshop.edit', $workshop);
        }

        $workshop->delete();
        session()->flash('message', 'Workshop has been deleted');
        session()->flash('message-title', 'Workshop deleted');
        session()->flash('message-type', 'danger');

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'redirect' => route('admin.workshop.index'),
            ]);
        }

        return redirect()->route('admin.workshop.index');
    }

    public function admin_attendance(Workshop $workshop): Response|\Illuminate\Contracts\View\View
    {
        $courseSession = app(WorkshopSessionAttendance::class)->selected($workshop, request('session_id'));
        request()->attributes->set('course_session', $courseSession);
        $isKiosk = request()->boolean('kiosk') && ! in_array((string) $workshop->registration, ['tickets'], true);
        $search = trim((string) request()->query('search', ''));
        $showCancelledTickets = request()->boolean('show_cancelled');
        $attendanceTicketQuery = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', [...Ticket::activePurchasedStatuses(), Ticket::STATUS_CANCELLED]);
        $dropInAttendanceCount = WorkshopAttendance::query()
            ->where('workshop_id', $workshop->id)
            ->whereNull('ticket_id')
            ->count();
        request()->attributes->set('collection_preset_counts', [
            'Current' => (clone $attendanceTicketQuery)->where('status', '!=', Ticket::STATUS_CANCELLED)->count() + $dropInAttendanceCount,
            'Including cancelled' => (clone $attendanceTicketQuery)->count() + $dropInAttendanceCount,
        ]);
        $activeTickets = collect();
        $cancelledTickets = collect();
        $attendanceInvoiceMeta = [];
        $availableEftposPayments = [];
        $paymentMethodLabels = collect(Payment::PAYMENT_METHODS)
            ->mapWithKeys(fn (string $method): array => [$method => Payment::paymentMethodLabel($method)])
            ->put(self::ATTENDANCE_PAYMENT_METHOD_COMP, 'Waived')
            ->all();
        $ticketPaymentRows = [];
        if (in_array((string) $workshop->registration, ['tickets'], true)) {
            $applyTicketSearch = function ($builder) use ($search): void {
                if ($search === '') {
                    return;
                }

                $builder->where(function ($query) use ($search): void {
                    $query->where('reference_code', 'like', '%'.$search.'%')
                        ->orWhere('firstname', 'like', '%'.$search.'%')
                        ->orWhere('surname', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%');
                });
            };

            $activeTicketsQuery = Ticket::query()
                ->with(['invoice', 'invoiceLine'])
                ->where('workshop_id', $workshop->id)
                ->whereIn('status', Ticket::activePurchasedStatuses());
            $applyTicketSearch($activeTicketsQuery);

            $activeTickets = $activeTicketsQuery
                ->orderBy('firstname')
                ->orderBy('surname')
                ->orderBy('id')
                ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->get();

            if ($showCancelledTickets) {
                $cancelledTicketsQuery = Ticket::query()
                    ->with('invoice')
                    ->where('workshop_id', $workshop->id)
                    ->where('status', Ticket::STATUS_CANCELLED);
                $applyTicketSearch($cancelledTicketsQuery);

                $cancelledTickets = $cancelledTicketsQuery
                    ->orderBy('firstname')
                    ->orderBy('surname')
                    ->orderBy('id')
                    ->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->get();
            }

            [$attendanceInvoiceMeta, $relevantInvoiceUserIds] = $this->buildAttendanceInvoiceContext($activeTickets);
            $availableEftposPayments = $this->buildAttendanceEftposPaymentOptions($relevantInvoiceUserIds);

            $fallbackTicketPrice = $workshop->currentTicketPriceAmount();

            $ticketPaymentRows = $activeTickets->map(function (Ticket $ticket) use ($attendanceInvoiceMeta, $fallbackTicketPrice): array {
                $invoiceId = (int) ($ticket->invoice_id ?? 0);
                $invoiceMeta = $invoiceId > 0 ? ($attendanceInvoiceMeta[$invoiceId] ?? null) : null;
                $ticketPrice = round((float) ($ticket->invoice_line_id !== null ? $ticket->invoiceLine->line_total_inc_tax : 0), 2);
                if ($ticketPrice <= 0.0001) {
                    $ticketPrice = $fallbackTicketPrice;
                }

                return [
                    'id' => (int) $ticket->id,
                    'reference' => (string) ($ticket->reference_code ?: $ticket->id),
                    'attendee' => trim((string) (($ticket->firstname ?? '').' '.($ticket->surname ?? ''))) ?: '-',
                    'invoice_id' => $invoiceId > 0 ? $invoiceId : null,
                    'invoice_number' => $invoiceMeta['number'] ?? null,
                    'invoice_user_id' => $ticket->invoice ? (string) ($ticket->invoice->user_id ?? '') : '',
                    'invoice_outstanding' => (float) ($invoiceMeta['outstanding'] ?? 0),
                    'ticket_price' => max(0, $ticketPrice),
                ];
            })->values()->all();
        }

        $dropIns = WorkshopAttendance::query()
            ->with('user')
            ->where('workshop_id', $workshop->id)
            ->whereNull('ticket_id')
            ->orderByDesc('attended_at')
            ->orderByDesc('id')
            ->get();
        $hasTicketAttendance = Ticket::query()->where('workshop_id', $workshop->id)->whereNotNull('attended_at')->exists()
            || DB::table('workshop_session_attendance')->where('workshop_id', $workshop->id)->exists();
        $canConfirmNoAttendees = app(WorkshopFollowUp::class)->hasEnded($workshop);

        $view = $isKiosk ? 'admin.workshop.attendance-kiosk' : 'admin.workshop.attendance';

        return response()->view($view, [
            'workshop' => $workshop->loadMissing('location'),
            'activeTickets' => $activeTickets,
            'cancelledTickets' => $cancelledTickets,
            'showCancelledTickets' => $showCancelledTickets,
            'attendanceInvoiceMeta' => $attendanceInvoiceMeta,
            'ticketPaymentRows' => $ticketPaymentRows,
            'availableEftposPayments' => $availableEftposPayments,
            'paymentMethodLabels' => $paymentMethodLabels,
            'dropIns' => $dropIns,
            'hasTicketAttendance' => $hasTicketAttendance,
            'canConfirmNoAttendees' => $canConfirmNoAttendees,
            'isKiosk' => $isKiosk,
        ]);
    }

    public function admin_attendance_eftpos_payments(Request $request, Workshop $workshop): JsonResponse
    {
        if (! in_array((string) $workshop->registration, ['tickets'], true)) {
            return response()->json([
                'message' => 'This workshop does not use managed tickets.',
            ], 422)->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        $validated = $request->validate([
            'ticket_ids' => ['nullable', 'array'],
            'ticket_ids.*' => ['integer', 'min:1'],
        ]);

        $selectedTicketIds = collect($validated['ticket_ids'] ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($selectedTicketIds === []) {
            return response()->json([
                'availableEftposPayments' => [],
                'accountCreditAvailable' => 0,
                'selectedTicketIds' => [],
                'refreshedAtDisplay' => now()->format('M j, Y g:i a'),
            ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        $tickets = Ticket::query()
            ->with(['invoice'])
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->whereIn('id', $selectedTicketIds)
            ->get();

        [$attendanceInvoiceMeta, $relevantInvoiceUserIds] = $this->buildAttendanceInvoiceContext($tickets);
        $availableEftposPayments = $this->buildAttendanceEftposPaymentOptions($relevantInvoiceUserIds);

        $invoices = $tickets->pluck('invoice')->unique('id');
        $invoice = $invoices->count() === 1 ? $invoices->first() : null;
        $creditUser = $invoice instanceof Invoice ? $invoice->user : null;

        return response()->json([
            'availableEftposPayments' => $availableEftposPayments,
            'accountCreditAvailable' => app(AccountCreditService::class)->availableCreditForUser($creditUser, clearedOnly: true),
            'selectedTicketIds' => $tickets->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all(),
            'attendanceInvoiceMeta' => $attendanceInvoiceMeta,
            'refreshedAtDisplay' => now()->format('M j, Y g:i a'),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    private function workshopExportFilename(Workshop $workshop, string $label, string $extension): string
    {
        $workshopName = trim(preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii($workshop->title)), '-') ?: 'Workshop';
        $datePrefix = $workshop->starts_at?->format('ymd');

        return ($datePrefix ? $datePrefix.'-' : '').$workshopName.'-'.$label.'.'.$extension;
    }

    public function admin_attendance_csv(Workshop $workshop)
    {
        $rows = $this->buildAttendanceExportRows($workshop);
        request()->attributes->set('security_export_count', count($rows));

        $filename = $this->workshopExportFilename($workshop, 'Attendance', 'csv');

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if (! is_resource($out)) {
                return;
            }

            fputcsv($out, [
                'Source',
                'Attendee Name',
                'Age',
                'Parent/Guardian Name',
                'Email',
                'Phone',
                'Media Consent',
                'Ticket Reference',
                'Status',
                'Recorded At',
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['source'],
                    $row['child_name'],
                    $row['age'],
                    $row['guardian_name'],
                    $row['email'],
                    CsvPhoneNumber::format($row['phone']),
                    $row['media_consent'],
                    $row['ticket_reference'],
                    $row['status'],
                    $row['recorded_at'],
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function admin_attendance_pdf(Workshop $workshop): Response
    {
        if (! class_exists(DomPdf::class)) {
            abort(500, 'PDF renderer is not available. Please install barryvdh/laravel-dompdf.');
        }

        $rows = $this->buildAttendanceExportRows($workshop);
        request()->attributes->set('security_export_count', count($rows));

        return DomPdf::loadView('pdf.workshop-attendance-sheet', [
            'workshop' => $workshop->loadMissing('location'),
            'rows' => collect($rows),
            'generatedAt' => now(),
        ])->setPaper('a4', 'landscape')->stream($this->workshopExportFilename($workshop, 'Attendance', 'pdf'));
    }

    public function admin_attendance_tickets(Request $request, Workshop $workshop): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'attended_ticket_ids' => ['nullable', 'array'],
            'attended_ticket_ids.*' => ['integer'],
        ]);

        if (! in_array((string) $workshop->registration, ['tickets'], true)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'This workshop does not use managed tickets.',
                ], 422);
            }

            session()->flash('message', 'This workshop does not use managed tickets.');
            session()->flash('message-title', 'Attendance update skipped');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.workshop.attendance', $workshop);
        }

        if ($workshop->attendance_no_attendees_confirmed_at !== null) {
            $workshop->attendance_no_attendees_confirmed_at = null;
            $workshop->save();
        }

        if ($workshop->isCourse()) {
            $request->validate(['session_id' => ['required', Rule::in(array_column($workshop->effectiveScheduleEntries(), 'id'))]]);
            $activeIds = $workshop->tickets()->whereIn('status', Ticket::activePurchasedStatuses())->pluck('id')->all();
            $selected = array_values(array_intersect($validated['attended_ticket_ids'] ?? [], $activeIds));
            $sessionId = $request->string('session_id')->toString();
            app(WorkshopSessionAttendance::class)->sync($workshop, $sessionId, $selected, $activeIds);

            return $request->expectsJson() ? response()->json([
                'message' => 'Session attendance saved.', 'attended_ticket_ids' => $selected,
                'saved_at_iso' => now()->toIso8601String(), 'saved_at_display' => now()->format('M j, Y g:i a'),
            ]) : redirect()->route('admin.workshop.attendance', [$workshop, 'session_id' => $sessionId]);
        }

        $selectedIds = collect($validated['attended_ticket_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $query = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses());
        $activeTickets = (clone $query)
            ->select(['id', 'attended_at'])
            ->get();
        $allActiveIds = $activeTickets
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $currentlyAttendedIds = $activeTickets
            ->filter(fn (Ticket $ticket): bool => $ticket->attended_at !== null)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $validSelected = array_values(array_intersect($selectedIds, $allActiveIds));
        $toMark = array_values(array_diff($validSelected, $currentlyAttendedIds));
        $toClear = array_values(array_diff($currentlyAttendedIds, $validSelected));

        $savedAt = now();

        if ($toMark !== []) {
            Ticket::query()
                ->where('workshop_id', $workshop->id)
                ->whereIn('id', $toMark)
                ->update(['attended_at' => $savedAt]);
        }

        if ($toClear !== []) {
            Ticket::query()
                ->where('workshop_id', $workshop->id)
                ->whereIn('id', $toClear)
                ->update(['attended_at' => null]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Ticket attendance has been updated.',
                'attended_ticket_ids' => $validSelected,
                'saved_at_iso' => $savedAt->toIso8601String(),
                'saved_at_display' => $savedAt->format('M j, Y g:i a'),
            ]);
        }

        session()->flash('message', 'Ticket attendance has been updated.');
        session()->flash('message-title', 'Attendance saved');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.attendance', $workshop);
    }

    public function admin_attendance_payments(Request $request, Workshop $workshop): RedirectResponse
    {
        if (! in_array((string) $workshop->registration, ['tickets'], true)) {
            session()->flash('message', 'This workshop does not use managed tickets.');
            session()->flash('message-title', 'Payment not recorded');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.workshop.attendance', [$workshop, 'session_id' => $request->input('session_id')]);
        }

        $rawPaymentRows = $request->input('payments', []);
        if (is_array($rawPaymentRows)) {
            $request->merge([
                'payments' => collect($rawPaymentRows)
                    ->map(function ($row): ?array {
                        if (! is_array($row)) {
                            return null;
                        }

                        return [
                            'method' => trim((string) ($row['method'] ?? '')),
                            'amount' => trim((string) ($row['amount'] ?? '')),
                            'received_on' => trim((string) ($row['received_on'] ?? '')),
                            'reference' => trim((string) ($row['reference'] ?? '')),
                            'notes' => trim((string) ($row['notes'] ?? '')),
                        ];
                    })
                    ->filter()
                    ->filter(function (array $row): bool {
                        return $row['amount'] !== ''
                            || $row['reference'] !== ''
                            || $row['notes'] !== '';
                    })
                    ->values()
                    ->all(),
            ]);
        }

        $validated = $request->validate([
            'ticket_ids' => ['required', 'array', 'min:1'],
            'ticket_ids.*' => ['integer', 'min:1'],
            'attended_ticket_ids' => ['nullable', 'array'],
            'attended_ticket_ids.*' => ['integer', 'min:1'],
            'existing_payment_ids' => ['nullable', 'array'],
            'existing_payment_ids.*' => ['integer', 'min:1'],
            'account_credit_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required', Rule::in(array_merge(Payment::PAYMENT_METHODS, [self::ATTENDANCE_PAYMENT_METHOD_COMP]))],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.received_on' => ['nullable', 'date'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'payments.*.notes' => ['nullable', 'string'],
            'sync_attendance' => ['nullable', 'boolean'],
            'mark_attended' => ['nullable', 'boolean'],
            'email_receipt' => ['nullable', 'boolean'],
        ]);

        $selectedTicketIds = collect($validated['ticket_ids'] ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        if ($selectedTicketIds === []) {
            throw ValidationException::withMessages([
                'ticket_ids' => 'Select at least one ticket.',
            ]);
        }

        $tickets = Ticket::query()
            ->with('invoice')
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->whereIn('id', $selectedTicketIds)
            ->get();
        if ($tickets->isEmpty()) {
            throw ValidationException::withMessages([
                'ticket_ids' => 'No eligible tickets were selected.',
            ]);
        }
        $selectedTicketIds = $tickets->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $attendedTicketIds = collect($validated['attended_ticket_ids'] ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->intersect($selectedTicketIds)
            ->unique()
            ->values()
            ->all();

        $invoiceIds = $tickets->pluck('invoice_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        if ($invoiceIds === []) {
            throw ValidationException::withMessages([
                'ticket_ids' => 'Selected tickets are not linked to an invoice.',
            ]);
        }

        $invoices = Invoice::query()
            ->whereIn('id', $invoiceIds)
            ->get()
            ->keyBy(fn (Invoice $invoice): int => (int) $invoice->id);
        $outstandingByInvoiceId = [];
        foreach ($invoiceIds as $invoiceId) {
            $invoice = $invoices->get($invoiceId);
            if (! $invoice) {
                continue;
            }

            $outstanding = max(0, round((float) $invoice->outstandingAmount(), 2));
            if ($outstanding > 0.0001) {
                $outstandingByInvoiceId[$invoiceId] = $outstanding;
            }
        }

        if ($outstandingByInvoiceId === []) {
            session()->flash('message', 'The selected tickets are already fully paid.');
            session()->flash('message-title', 'No payment needed');
            session()->flash('message-type', 'warning');

            return redirect()->route('admin.workshop.attendance', [$workshop, 'session_id' => $request->input('session_id')]);
        }

        $invoiceUserIds = collect($invoiceIds)
            ->map(function (int $invoiceId) use ($invoices): string {
                $invoice = $invoices->get($invoiceId);

                return $invoice !== null ? (string) $invoice->user_id : '';
            })
            ->filter(fn (string $userId): bool => trim($userId) !== '')
            ->unique()
            ->values()
            ->all();
        $resolvedUserId = count($invoiceUserIds) === 1 ? $invoiceUserIds[0] : null;

        $selectedExistingPaymentIds = collect($validated['existing_payment_ids'] ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $paymentRows = collect($validated['payments'] ?? [])
            ->filter(fn ($line): bool => is_array($line))
            ->map(function (array $line): array {
                return [
                    'method' => trim((string) ($line['method'] ?? '')),
                    'amount' => round((float) ($line['amount'] ?? 0), 2),
                    'received_on' => trim((string) ($line['received_on'] ?? '')),
                    'reference' => trim((string) ($line['reference'] ?? '')),
                    'notes' => trim((string) ($line['notes'] ?? '')),
                ];
            })
            ->values();
        $compPaymentLines = $paymentRows
            ->filter(fn (array $line): bool => $line['method'] === self::ATTENDANCE_PAYMENT_METHOD_COMP)
            ->values();
        $recordedPaymentLines = $paymentRows
            ->filter(fn (array $line): bool => $line['method'] !== self::ATTENDANCE_PAYMENT_METHOD_COMP)
            ->filter(fn (array $line): bool => $line['amount'] > 0.0001)
            ->values();

        $requestedCredit = round((float) ($validated['account_credit_amount'] ?? 0), 2);
        if ($requestedCredit > 0 && (count($invoiceIds) !== 1 || $resolvedUserId === null)) {
            throw ValidationException::withMessages([
                'account_credit_amount' => 'Select a single invoice linked to the customer’s account to use account credit.',
            ]);
        }
        if ($requestedCredit > 0 && ($compPaymentLines->isNotEmpty() || $selectedExistingPaymentIds !== [])) {
            throw ValidationException::withMessages([
                'account_credit_amount' => 'Account credit cannot be combined with a waiver or a linked EFTPOS transaction. Save those separately.',
            ]);
        }

        if ($compPaymentLines->isNotEmpty()) {
            if ($selectedExistingPaymentIds !== [] || $recordedPaymentLines->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'payments' => 'Waived cannot be combined with recorded payments or linked EFTPOS transactions.',
                ]);
            }
        }

        if ($compPaymentLines->isEmpty() && $recordedPaymentLines->isEmpty() && $selectedExistingPaymentIds === [] && $requestedCredit <= 0) {
            throw ValidationException::withMessages([
                'payments' => $paymentRows->isNotEmpty()
                    ? 'Enter a payment amount greater than $0.00, or choose Waived.'
                    : 'Select an existing EFTPOS transaction or add at least one payment amount.',
            ]);
        }

        $totalOutstanding = round((float) collect($outstandingByInvoiceId)->sum(), 2);
        $totalPaymentAmount = round((float) $recordedPaymentLines->sum('amount'), 2);
        $compReason = 'Waived at workshop attendance';
        if ($workshop->isCourse()) {
            $request->validate(['session_id' => ['required', Rule::in(array_column($workshop->effectiveScheduleEntries(), 'id'))]]);
        }
        $courseAttendance = function () use ($workshop, $request, $selectedTicketIds, $attendedTicketIds): void {
            if ($workshop->isCourse() && ($request->boolean('sync_attendance') || $request->boolean('mark_attended'))) {
                app(WorkshopSessionAttendance::class)->sync($workshop, $request->string('session_id')->toString(),
                    $request->boolean('sync_attendance') ? $attendedTicketIds : $selectedTicketIds, $selectedTicketIds);
            }
        };
        $syncAttendance = ! $workshop->isCourse() && $request->boolean('sync_attendance', false);
        $markAttended = ! $workshop->isCourse() && $request->boolean('mark_attended', false);
        $attendanceWasMarked = $workshop->isCourse()
            ? (($request->boolean('sync_attendance') && $attendedTicketIds !== [])
                || ($request->boolean('mark_attended') && $selectedTicketIds !== []))
            : (($syncAttendance && $attendedTicketIds !== [])
                || ($markAttended && $selectedTicketIds !== []));
        $emailReceipt = $request->boolean('email_receipt', false);
        $now = now();
        $syncInvoiceIds = array_keys($outstandingByInvoiceId);
        $receiptEmailPayloads = [];
        $waiverEmailPayloads = [];
        $compAppliedTotal = 0.0;
        $compInvoiceIds = [];
        $usingCompPayment = $compPaymentLines->isNotEmpty();
        $remainingAfterExisting = $totalOutstanding;

        if ($usingCompPayment) {
            $compInvoiceIds = $tickets->pluck('invoice_id')
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();

            DB::transaction(function () use (
                $courseAttendance,
                $tickets,
                $selectedTicketIds,
                $attendedTicketIds,
                $syncAttendance,
                $markAttended,
                $now,
                $compReason,
                &$compAppliedTotal,
                &$waiverEmailPayloads
            ): void {
                $courseAttendance();
                $selectedTicketsByInvoice = $tickets->groupBy(fn (Ticket $ticket): string => (string) ((int) ($ticket->invoice_id ?? 0)));

                foreach ($selectedTicketsByInvoice as $invoiceIdString => $invoiceTickets) {
                    $invoiceId = (int) $invoiceIdString;
                    if ($invoiceId <= 0) {
                        continue;
                    }

                    $invoice = Invoice::query()
                        ->with(['lines', 'taxAdjustments'])
                        ->whereKey($invoiceId)
                        ->lockForUpdate()
                        ->first();
                    if (! $invoice instanceof Invoice) {
                        continue;
                    }

                    if ((float) $invoice->settledAmount() > 0.0001) {
                        throw ValidationException::withMessages([
                            'payments' => 'Waived can only be used before a payment has been recorded on the invoice.',
                        ]);
                    }

                    $remainingOutstanding = round((float) $invoice->outstandingAmount(), 2);
                    $creditLines = [];
                    $selectedCreditTotal = 0.0;

                    foreach ($invoiceTickets as $ticket) {
                        $invoiceLine = $this->resolveAttendanceInvoiceLineForTicket($ticket, $invoice);
                        $creditLine = $this->buildAttendanceCompCreditLineForTicket($ticket, $invoice, $invoiceLine);
                        $selectedCreditTotal = round($selectedCreditTotal + (float) $creditLine['line_total_inc_tax'], 2);
                        $creditLines[] = $creditLine;
                    }

                    if ($creditLines === []) {
                        continue;
                    }

                    if ($selectedCreditTotal > ($remainingOutstanding + 0.0001)) {
                        throw ValidationException::withMessages([
                            'payments' => 'Waived exceeds the remaining outstanding total for invoice #'.($invoice->invoice_number ?: $invoice->id).'.',
                        ]);
                    }

                    $taxAdjustment = $this->createAttendanceCompTaxAdjustmentNote($invoice, $creditLines, $compReason, app(DocumentNumberService::class));
                    $waiverEmailPayloads[] = [
                        'invoice_id' => (int) $invoice->id,
                        'tax_adjustment_id' => (int) $taxAdjustment->id,
                    ];
                    $compAppliedTotal = round($compAppliedTotal + $selectedCreditTotal, 2);
                    Ticket::query()
                        ->whereIn('id', $invoiceTickets->pluck('id')->all())
                        ->update(['status' => Ticket::STATUS_DONE]);

                    $invoice->syncPaidState();
                    $invoice->refresh();
                    if ((string) $invoice->status === Invoice::STATUS_PAID) {
                        Ticket::query()
                            ->where('invoice_id', $invoice->id)
                            ->whereIn('status', [Ticket::STATUS_PENDING_DOOR, Ticket::STATUS_PENDING_XFER, Ticket::STATUS_ACCOUNT])
                            ->update(['status' => Ticket::STATUS_DONE]);
                    }
                }

                if ($syncAttendance) {
                    if ($attendedTicketIds !== []) {
                        Ticket::query()
                            ->whereIn('id', $attendedTicketIds)
                            ->update(['attended_at' => $now]);
                    }

                    $toClearAttendance = array_values(array_diff($selectedTicketIds, $attendedTicketIds));
                    if ($toClearAttendance !== []) {
                        Ticket::query()
                            ->whereIn('id', $toClearAttendance)
                            ->update(['attended_at' => null]);
                    }

                    return;
                }

                if ($markAttended && $selectedTicketIds !== []) {
                    Ticket::query()
                        ->whereIn('id', $selectedTicketIds)
                        ->update(['attended_at' => $now]);
                }
            });
        } else {
            $remainingByInvoice = $outstandingByInvoiceId;
            $remainingAfterExisting = $totalOutstanding;

            if ($selectedExistingPaymentIds !== []) {
                $existingPayments = Payment::query()
                    ->whereIn('id', $selectedExistingPaymentIds)
                    ->get()
                    ->keyBy(fn (Payment $payment): int => (int) $payment->id);
                $existingAvailableAmount = 0.0;

                foreach ($selectedExistingPaymentIds as $paymentId) {
                    $existingPayment = $existingPayments->get($paymentId);
                    if (! $existingPayment instanceof Payment) {
                        throw ValidationException::withMessages([
                            'existing_payment_ids' => 'One or more selected EFTPOS transactions could not be found.',
                        ]);
                    }

                    $eligibilityError = $this->attendanceExistingPaymentEligibilityError($existingPayment, $resolvedUserId);
                    if ($eligibilityError !== null) {
                        throw ValidationException::withMessages([
                            'existing_payment_ids' => $eligibilityError,
                        ]);
                    }

                    $existingAvailableAmount += $this->attendancePaymentUnallocatedAmount($existingPayment);
                }

                $remainingAfterExisting = max(0, round($totalOutstanding - min($totalOutstanding, $existingAvailableAmount), 2));
            } else {
                $remainingAfterExisting = $totalOutstanding;
            }

            if ($totalPaymentAmount > ($remainingAfterExisting + 0.0001)) {
                throw ValidationException::withMessages([
                    'payments' => 'Payment total cannot exceed remaining outstanding total of $'.number_format($remainingAfterExisting, 2).' after linked EFTPOS transactions.',
                ]);
            }

            DB::transaction(function () use (
                $courseAttendance,
                $selectedExistingPaymentIds,
                $recordedPaymentLines,
                $outstandingByInvoiceId,
                $resolvedUserId,
                $syncInvoiceIds,
                $selectedTicketIds,
                $attendedTicketIds,
                $syncAttendance,
                $markAttended,
                $now,
                $requestedCredit,
                $totalPaymentAmount,
                &$receiptEmailPayloads
            ): void {
                $remainingByInvoice = $outstandingByInvoiceId;
                if ($requestedCredit > 0) {
                    $invoiceId = (int) array_key_first($outstandingByInvoiceId);
                    $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);
                    if (! $invoice instanceof Invoice || (string) $invoice->user_id !== $resolvedUserId) {
                        throw ValidationException::withMessages(['account_credit_amount' => 'The invoice account changed. Refresh and try again.']);
                    }

                    $outstanding = round((float) $invoice->outstandingAmount(), 2);
                    if ($requestedCredit + $totalPaymentAmount > $outstanding + 0.0001) {
                        throw ValidationException::withMessages(['account_credit_amount' => 'Account credit and new payments cannot exceed the invoice balance.']);
                    }

                    $applied = app(AccountCreditService::class)->applyCreditToInvoice($invoice, $invoice->user, $requestedCredit, clearedOnly: true);
                    if ($applied < $requestedCredit - 0.0001) {
                        throw ValidationException::withMessages(['account_credit_amount' => 'Available account credit changed. Check the balance and try again.']);
                    }

                    $remainingByInvoice[$invoiceId] = round($outstanding - $applied, 2);
                }

                $courseAttendance();

                foreach ($selectedExistingPaymentIds as $paymentId) {
                    $existingPayment = Payment::query()->lockForUpdate()->find($paymentId);
                    if (! $existingPayment instanceof Payment) {
                        throw ValidationException::withMessages([
                            'existing_payment_ids' => 'One or more selected EFTPOS transactions could not be found.',
                        ]);
                    }

                    $eligibilityError = $this->attendanceExistingPaymentEligibilityError($existingPayment, $resolvedUserId);
                    if ($eligibilityError !== null) {
                        throw ValidationException::withMessages([
                            'existing_payment_ids' => $eligibilityError,
                        ]);
                    }

                    $availableAmount = $this->attendancePaymentUnallocatedAmount($existingPayment);
                    if ($availableAmount <= 0.0001) {
                        continue;
                    }

                    if ($resolvedUserId !== null && trim((string) ($existingPayment->user_id ?? '')) === '') {
                        $existingPayment->user_id = $resolvedUserId;
                        $existingPayment->save();
                    }

                    $allocationSummary = $this->allocateAttendancePaymentAcrossInvoices($existingPayment, $remainingByInvoice, $availableAmount);
                    if ($allocationSummary['allocated_total'] > 0.0001) {
                        $receiptEmailPayloads[] = [
                            'payment_id' => (int) $existingPayment->id,
                            'outstanding_before_summary' => $this->formatAttendanceReceiptMoneySummary(
                                (float) ($allocationSummary['outstanding_before_total'] ?? 0),
                                count($allocationSummary['invoice_ids'] ?? [])
                            ),
                            'applied_amount_summary' => $this->formatAttendanceReceiptMoneySummary(
                                (float) $allocationSummary['allocated_total'],
                                count($allocationSummary['invoice_ids'] ?? [])
                            ),
                            'status_summary' => $this->formatAttendanceReceiptOutstandingSummary(
                                (float) ($allocationSummary['outstanding_after_total'] ?? 0),
                                count($allocationSummary['invoice_ids'] ?? [])
                            ),
                        ];
                    }
                }

                foreach ($recordedPaymentLines as $line) {
                    $lineAmount = round((float) $line['amount'], 2);
                    if ($lineAmount <= 0.0001) {
                        continue;
                    }

                    $remainingOutstandingTotal = round((float) collect($remainingByInvoice)->sum(), 2);
                    if ($lineAmount > ($remainingOutstandingTotal + 0.0001)) {
                        throw ValidationException::withMessages([
                            'payments' => 'Outstanding balance changed while saving. Refresh and try again.',
                        ]);
                    }

                    $payment = new Payment;
                    $payment->kind = Payment::KIND_PAYMENT;
                    $payment->user_id = $resolvedUserId;
                    $payment->created_by = auth()->id();
                    $payment->received_on = $line['received_on'] !== '' ? Carbon::parse($line['received_on']) : $now;
                    $payment->payment_method = $line['method'];
                    $payment->reference = $line['reference'] !== '' ? $line['reference'] : null;
                    $payment->total_amount = $lineAmount;
                    $payment->gst_amount = 0;
                    $payment->notes = $line['notes'] !== '' ? $line['notes'] : null;
                    $payment->save();

                    $allocationSummary = $this->allocateAttendancePaymentAcrossInvoices($payment, $remainingByInvoice, $lineAmount);
                    if ($allocationSummary['allocated_total'] > 0.0001) {
                        $receiptEmailPayloads[] = [
                            'payment_id' => (int) $payment->id,
                            'outstanding_before_summary' => $this->formatAttendanceReceiptMoneySummary(
                                (float) ($allocationSummary['outstanding_before_total'] ?? 0),
                                count($allocationSummary['invoice_ids'] ?? [])
                            ),
                            'applied_amount_summary' => $this->formatAttendanceReceiptMoneySummary(
                                (float) $allocationSummary['allocated_total'],
                                count($allocationSummary['invoice_ids'] ?? [])
                            ),
                            'status_summary' => $this->formatAttendanceReceiptOutstandingSummary(
                                (float) ($allocationSummary['outstanding_after_total'] ?? 0),
                                count($allocationSummary['invoice_ids'] ?? [])
                            ),
                        ];
                    }
                }

                $this->syncTicketInvoicesFromAllocations($syncInvoiceIds);

                if ($syncAttendance) {
                    if ($attendedTicketIds !== []) {
                        Ticket::query()
                            ->whereIn('id', $attendedTicketIds)
                            ->update(['attended_at' => $now]);
                    }

                    $toClearAttendance = array_values(array_diff($selectedTicketIds, $attendedTicketIds));
                    if ($toClearAttendance !== []) {
                        Ticket::query()
                            ->whereIn('id', $toClearAttendance)
                            ->update(['attended_at' => null]);
                    }

                    return;
                }

                if ($markAttended && $selectedTicketIds !== []) {
                    Ticket::query()
                        ->whereIn('id', $selectedTicketIds)
                        ->update(['attended_at' => $now]);
                }
            });
        }

        if ($attendanceWasMarked && $workshop->attendance_no_attendees_confirmed_at !== null) {
            $workshop->attendance_no_attendees_confirmed_at = null;
            $workshop->save();
        }

        $receiptEmailPayloads = collect($receiptEmailPayloads)
            ->filter(fn (array $payload): bool => $payload['payment_id'] > 0)
            ->unique('payment_id')
            ->values()
            ->all();
        $queuedReceiptEmails = 0;
        $skippedReceiptEmails = 0;
        if ($emailReceipt) {
            foreach ($receiptEmailPayloads as $receiptPayload) {
                $payment = Payment::query()->find((int) $receiptPayload['payment_id']);
                if (! $payment instanceof Payment) {
                    continue;
                }

                if ($this->sendAttendancePaymentReceiptEmail($payment, $receiptPayload)) {
                    $queuedReceiptEmails++;
                } else {
                    $skippedReceiptEmails++;
                }
            }

            foreach (collect($waiverEmailPayloads)
                ->filter(fn (array $payload): bool => (int) $payload['tax_adjustment_id'] > 0)
                ->unique('tax_adjustment_id')
                ->values()
                ->all() as $waiverPayload) {
                $invoice = Invoice::query()->with('user')->find((int) $waiverPayload['invoice_id']);
                $taxAdjustment = TaxAdjustment::query()->with('lines', 'invoice.user')->find((int) $waiverPayload['tax_adjustment_id']);
                if (! $invoice instanceof Invoice || ! $taxAdjustment instanceof TaxAdjustment) {
                    continue;
                }

                if ($this->sendAttendanceWaiverEmail($invoice, $taxAdjustment)) {
                    $queuedReceiptEmails++;
                } else {
                    $skippedReceiptEmails++;
                }
            }
        }

        $messageParts = [];
        if ($requestedCredit > 0) {
            $messageParts[] = 'using $'.number_format($requestedCredit, 2).' in account credit';
        }
        if ($selectedExistingPaymentIds !== []) {
            $messageParts[] = 'linked '.count($selectedExistingPaymentIds).' existing EFTPOS transaction'.(count($selectedExistingPaymentIds) === 1 ? '' : 's');
        }
        if ($recordedPaymentLines->isNotEmpty()) {
            $messageParts[] = 'recorded '.$recordedPaymentLines->count().' new payment'.($recordedPaymentLines->count() === 1 ? '' : 's');
        }
        if ($compPaymentLines->isNotEmpty()) {
            $messageParts[] = 'waived '.count($compInvoiceIds ?: $syncInvoiceIds).' invoice'.((count($compInvoiceIds ?: $syncInvoiceIds) === 1) ? '' : 's');
        }
        $appliedTotal = $usingCompPayment
            ? round($compAppliedTotal, 2)
            : round(min($totalOutstanding, max(0, ($totalOutstanding - $remainingAfterExisting) + $totalPaymentAmount + $requestedCredit)), 2);

        session()->flash(
            'message',
            'Applied $'.number_format($appliedTotal, 2)
            .($messageParts !== [] ? ' by '.implode(' and ', $messageParts).'.' : '.')
            .($queuedReceiptEmails > 0 ? ' Queued '.number_format($queuedReceiptEmails).' receipt email'.($queuedReceiptEmails === 1 ? '' : 's').'.' : '')
            .($skippedReceiptEmails > 0 ? ' Could not email '.number_format($skippedReceiptEmails).' receipt'.($skippedReceiptEmails === 1 ? '' : 's').' because no single recipient email could be resolved.' : '')
        );
        session()->flash('message-title', 'Ticket payment saved');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.attendance', [$workshop, 'session_id' => $request->input('session_id')]);
    }

    public function admin_attendance_dropin_store(Request $request, Workshop $workshop)
    {
        $validated = $request->validate([
            'child_name' => ['required', 'string', 'max:180'],
            'guardian_name' => ['required_if:kiosk,1', 'nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'media_consent' => ['nullable', 'boolean'],
            'kiosk' => ['nullable', 'boolean'],
            'submit_action' => ['nullable', 'string', Rule::in(['save', 'save_and_add_another'])],
        ]);

        $email = strtolower(trim((string) ($validated['email'] ?? '')));
        $childName = trim((string) ($validated['child_name'] ?? ''));
        $guardianName = trim((string) ($validated['guardian_name'] ?? ''));
        $phone = trim((string) ($validated['phone'] ?? ''));
        $mediaConsent = array_key_exists('media_consent', $validated)
            ? (bool) $validated['media_consent']
            : false;

        $userId = $this->resolveAttendanceUserId($email, $childName, '', $phone);

        WorkshopAttendance::query()->create([
            'workshop_id' => $workshop->id,
            'ticket_id' => null,
            'user_id' => $userId,
            'created_by' => auth()->id(),
            'source' => 'dropin',
            'child_name' => $childName !== '' ? $childName : null,
            'firstname' => null,
            'surname' => null,
            'guardian_name' => $guardianName !== '' ? $guardianName : null,
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'media_consent' => $mediaConsent,
            'attended_at' => now(),
        ]);
        if ($workshop->attendance_no_attendees_confirmed_at !== null) {
            $workshop->attendance_no_attendees_confirmed_at = null;
            $workshop->save();
        }
        session()->flash('message', 'Your attendance has been recorded. Thank you.');
        session()->flash('message-title', 'Attendance saved');
        session()->flash('message-type', 'success');

        $routeParams = ['workshop' => $workshop];
        $isKiosk = $request->boolean('kiosk') && ! in_array((string) $workshop->registration, ['tickets'], true);
        if ($isKiosk) {
            $routeParams['kiosk'] = 1;
        }

        if ($isKiosk && ($validated['submit_action'] ?? 'save') === 'save_and_add_another') {
            return redirect()
                ->route('admin.workshop.attendance', $routeParams)
                ->withInput([
                    'child_name' => '',
                    'guardian_name' => $guardianName,
                    'email' => $email,
                    'phone' => $phone,
                    'media_consent' => $mediaConsent ? 1 : 0,
                ]);
        }

        return redirect()->route('admin.workshop.attendance', $routeParams);
    }

    public function admin_attendance_dropin_sync(Request $request, Workshop $workshop)
    {
        $rawEntries = collect($request->input('entries', []))
            ->filter(fn ($row) => is_array($row))
            ->map(function (array $row): array {
                return [
                    'id' => (int) ($row['id'] ?? 0),
                    'is_anonymous' => (bool) ($row['is_anonymous'] ?? false),
                    'child_name' => trim((string) ($row['child_name'] ?? '')),
                    'guardian_name' => trim((string) ($row['guardian_name'] ?? '')),
                    'email' => strtolower(trim((string) ($row['email'] ?? ''))),
                    'phone' => trim((string) ($row['phone'] ?? '')),
                    'media_consent' => (bool) ($row['media_consent'] ?? false),
                ];
            });

        $legacyAnonymousCount = $rawEntries->filter(fn (array $row): bool => $row['is_anonymous'])->count();
        $entries = $rawEntries
            ->filter(fn (array $row): bool => ! $row['is_anonymous']
                && ($row['child_name'] !== ''
                || $row['guardian_name'] !== ''
                || $row['email'] !== ''
                || $row['phone'] !== ''))
            ->values()
            ->all();
        $hasAnonymousCount = $request->has('anonymous_count');
        $anonymousCountInput = $hasAnonymousCount ? $request->input('anonymous_count') : null;

        $confirmNoAttendees = $request->boolean('confirm_no_attendees');
        validator([
            'anonymous_count' => $anonymousCountInput,
            'entries' => $entries,
            'confirm_no_attendees' => $request->input('confirm_no_attendees'),
        ], [
            'anonymous_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'entries' => ['nullable', 'array'],
            'confirm_no_attendees' => ['nullable', 'boolean'],
            'entries.*.id' => ['nullable', 'integer', 'min:0'],
            'entries.*.is_anonymous' => ['nullable', 'boolean'],
            'entries.*.child_name' => ['nullable', 'string', 'max:180'],
            'entries.*.guardian_name' => ['nullable', 'string', 'max:160'],
            'entries.*.email' => ['nullable', 'email', 'max:255'],
            'entries.*.phone' => ['nullable', 'string', 'max:60'],
            'entries.*.media_consent' => ['nullable', 'boolean'],
        ])->validate();
        $targetAnonymousCount = $hasAnonymousCount ? (int) $anonymousCountInput : $legacyAnonymousCount;

        if ($confirmNoAttendees) {
            if (! app(WorkshopFollowUp::class)->hasEnded($workshop)) {
                throw ValidationException::withMessages([
                    'confirm_no_attendees' => 'Attendance can only be completed after the workshop has ended.',
                ]);
            }

            if ($entries !== [] || $targetAnonymousCount > 0) {
                throw ValidationException::withMessages([
                    'confirm_no_attendees' => 'Remove the attendee records before confirming no attendees.',
                ]);
            }

            $hasTicketAttendance = Ticket::query()->where('workshop_id', $workshop->id)->whereNotNull('attended_at')->exists()
                || DB::table('workshop_session_attendance')->where('workshop_id', $workshop->id)->exists();
            if ($hasTicketAttendance) {
                throw ValidationException::withMessages([
                    'confirm_no_attendees' => 'Ticket attendance is already recorded for this workshop.',
                ]);
            }
        }

        $existing = WorkshopAttendance::query()
            ->where('workshop_id', $workshop->id)
            ->whereNull('ticket_id')
            ->get()
            ->keyBy(fn (WorkshopAttendance $entry): int => (int) $entry->id);

        DB::transaction(function () use ($entries, $existing, $targetAnonymousCount, $workshop): void {
            $retainedNamedIds = [];

            foreach ($entries as $row) {
                $entryId = (int) $row['id'];
                $userId = $this->resolveAttendanceUserId(
                    $row['email'],
                    $row['child_name'],
                    '',
                    $row['phone']
                );

                if ($entryId > 0 && $existing->has($entryId)) {
                    /** @var WorkshopAttendance $entry */
                    $entry = $existing->get($entryId);
                    $entry->is_anonymous = false;
                    $entry->source = 'dropin';
                    $entry->child_name = $row['child_name'];
                    $entry->guardian_name = $row['guardian_name'] !== '' ? $row['guardian_name'] : null;
                    $entry->email = $row['email'] !== '' ? $row['email'] : null;
                    $entry->phone = $row['phone'] !== '' ? $row['phone'] : null;
                    $entry->media_consent = $row['media_consent'];
                    $entry->user_id = $userId;
                    $entry->save();

                    $retainedNamedIds[] = (int) $entry->id;

                    continue;
                }

                $created = WorkshopAttendance::query()->create([
                    'workshop_id' => $workshop->id,
                    'ticket_id' => null,
                    'user_id' => $userId,
                    'created_by' => auth()->id(),
                    'source' => 'dropin',
                    'is_anonymous' => false,
                    'child_name' => $row['child_name'],
                    'firstname' => null,
                    'surname' => null,
                    'guardian_name' => $row['guardian_name'] !== '' ? $row['guardian_name'] : null,
                    'email' => $row['email'] !== '' ? $row['email'] : null,
                    'phone' => $row['phone'] !== '' ? $row['phone'] : null,
                    'media_consent' => $row['media_consent'],
                    'attended_at' => now(),
                ]);

                $retainedNamedIds[] = (int) $created->id;
            }

            $deleteNamedIds = $existing
                ->filter(fn (WorkshopAttendance $entry): bool => ! $entry->is_anonymous)
                ->keys()
                ->map(fn ($id): int => (int) $id)
                ->reject(fn (int $id): bool => in_array($id, $retainedNamedIds, true))
                ->values()
                ->all();

            if ($deleteNamedIds !== []) {
                WorkshopAttendance::query()
                    ->where('workshop_id', $workshop->id)
                    ->whereNull('ticket_id')
                    ->whereIn('id', $deleteNamedIds)
                    ->delete();
            }

            $anonymousEntries = WorkshopAttendance::query()
                ->where('workshop_id', $workshop->id)
                ->whereNull('ticket_id')
                ->where('is_anonymous', true)
                ->orderBy('id')
                ->get();
            $currentAnonymousCount = $anonymousEntries->count();

            if ($targetAnonymousCount < $currentAnonymousCount) {
                WorkshopAttendance::query()
                    ->where('workshop_id', $workshop->id)
                    ->whereNull('ticket_id')
                    ->whereIn('id', $anonymousEntries->slice($targetAnonymousCount)->pluck('id')->all())
                    ->delete();
            } elseif ($targetAnonymousCount > $currentAnonymousCount) {
                $now = now();
                $rows = [];
                for ($index = $currentAnonymousCount; $index < $targetAnonymousCount; $index++) {
                    $rows[] = [
                        'workshop_id' => $workshop->id,
                        'ticket_id' => null,
                        'user_id' => null,
                        'created_by' => auth()->id(),
                        'source' => 'anonymous',
                        'is_anonymous' => true,
                        'child_name' => null,
                        'firstname' => null,
                        'surname' => null,
                        'guardian_name' => null,
                        'email' => null,
                        'phone' => null,
                        'media_consent' => false,
                        'attended_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach (array_chunk($rows, 500) as $chunk) {
                    WorkshopAttendance::query()->insert($chunk);
                }
            }
        });
        if ($confirmNoAttendees) {
            $workshop->attendance_no_attendees_confirmed_at = now();
            $workshop->save();
        } elseif ($workshop->attendance_no_attendees_confirmed_at !== null) {
            $workshop->attendance_no_attendees_confirmed_at = null;
            $workshop->save();
        }
        session()->flash('message', $confirmNoAttendees
            ? 'Attendance is marked complete with no attendees.'
            : 'Attendance records have been updated.');
        session()->flash('message-title', $confirmNoAttendees ? 'Attendance complete' : 'Attendance saved');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.attendance', $workshop);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function buildAttendanceExportRows(Workshop $workshop): array
    {
        $rows = [];
        $session = app(WorkshopSessionAttendance::class)->selected($workshop, request('session_id'));
        $attendance = $session ? DB::table('workshop_session_attendance')->where('workshop_id', $workshop->id)
            ->where('session_id', $session['id'])->pluck('attended_at', 'ticket_id') : collect();

        $dropIns = WorkshopAttendance::query()
            ->where('workshop_id', $workshop->id)
            ->whereNull('ticket_id')
            ->orderBy('attended_at')
            ->orderBy('id')
            ->get();

        foreach ($dropIns as $entry) {
            $childName = trim((string) ($entry->child_name ?? ''));
            if ($childName === '') {
                $childName = trim((string) (($entry->firstname ?? '').' '.($entry->surname ?? '')));
            }

            $rows[] = [
                'source' => $entry->is_anonymous ? 'anonymous' : 'dropin',
                'child_name' => $entry->is_anonymous && $childName === '' ? 'Anonymous attendee' : $childName,
                'age' => '',
                'guardian_name' => trim((string) ($entry->guardian_name ?? '')),
                'email' => trim((string) ($entry->email ?? '')),
                'phone' => trim((string) ($entry->phone ?? '')),
                'media_consent' => $entry->media_consent ? 'Yes' : 'No',
                'ticket_reference' => '',
                'status' => 'Recorded',
                'recorded_at' => $entry->attended_at?->format('Y-m-d H:i:s') ?? '',
            ];
        }

        if (in_array((string) $workshop->registration, ['tickets'], true)) {
            $tickets = Ticket::query()->with(['user', 'invoice'])
                ->where('workshop_id', $workshop->id)
                ->whereIn('status', Ticket::activePurchasedStatuses())
                ->orderBy('firstname')
                ->orderBy('surname')
                ->orderBy('id')
                ->get();

            foreach ($tickets as $ticket) {
                if ($session) {
                    $ticket->attended_at = $attendance->get($ticket->id);
                }
                $rows[] = [
                    'source' => $session ? 'ticket: '.Carbon::parse($session['starts_at'])->format('j M Y g:ia') : 'ticket',
                    'child_name' => trim((string) (($ticket->firstname ?? '').' '.($ticket->surname ?? ''))),
                    'age' => (string) ($ticket->age ?? ''),
                    'guardian_name' => $ticket->guardianName(),
                    'email' => trim((string) ($ticket->email ?? '')),
                    'phone' => trim((string) ($ticket->phone ?? '')),
                    'media_consent' => '',
                    'ticket_reference' => (string) ($ticket->reference_code ?: $ticket->id),
                    'status' => $ticket->attended_at ? 'Attended' : 'Not marked',
                    'recorded_at' => $ticket->attended_at?->format('Y-m-d H:i:s') ?? '',
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array{0: array<int, array{id:int, number:string, status:string, outstanding:float}>, 1: array<int, string>}
     */
    private function buildAttendanceInvoiceContext(Collection $tickets): array
    {
        $attendanceInvoiceMeta = [];
        $relevantInvoiceUserIds = [];

        $invoiceIds = $tickets->pluck('invoice_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($invoiceIds === []) {
            return [$attendanceInvoiceMeta, $relevantInvoiceUserIds];
        }

        $invoices = Invoice::query()
            ->with(['allocations.customerPayment', 'taxAdjustments'])
            ->whereIn('id', $invoiceIds)
            ->get();

        foreach ($invoices as $invoice) {
            $outstanding = round((float) $invoice->outstandingAmount(), 2);

            $attendanceInvoiceMeta[(int) $invoice->id] = [
                'id' => (int) $invoice->id,
                'number' => (string) $invoice->invoice_number,
                'status' => (string) $invoice->status,
                'outstanding' => $outstanding,
            ];

            $invoiceUserId = trim((string) ($invoice->user_id ?? ''));
            if ($invoiceUserId !== '') {
                $relevantInvoiceUserIds[] = $invoiceUserId;
            }
        }

        return [$attendanceInvoiceMeta, array_values(array_unique($relevantInvoiceUserIds))];
    }

    private function syncTicketInvoicesFromAllocations(array $invoiceIds): void
    {
        foreach ($invoiceIds as $invoiceId) {
            $invoice = Invoice::query()->find((int) $invoiceId);
            if (! $invoice) {
                continue;
            }

            $allocated = $invoice->settledAmount();
            $invoiceTotal = $invoice->dueAmount();
            $isPaid = $allocated >= ($invoiceTotal - 0.0001);

            if ($isPaid) {
                $invoice->status = Invoice::STATUS_PAID;
                $invoice->save();

                if ($this->invoiceHasTicketContent($invoice)) {
                    Ticket::query()
                        ->where('invoice_id', $invoice->id)
                        ->whereIn('status', [Ticket::STATUS_PENDING_DOOR, Ticket::STATUS_PENDING_XFER])
                        ->update(['status' => Ticket::STATUS_DONE]);
                }

                continue;
            }

            if ($invoice->status === Invoice::STATUS_PAID) {
                $invoice->status = Invoice::STATUS_ISSUED;
                $invoice->save();
            }
        }
    }

    private function invoiceHasTicketContent(Invoice $invoice): bool
    {
        if ($invoice->lines()->where('kind', 'ticket')->exists()) {
            return true;
        }

        return Ticket::query()->where('invoice_id', $invoice->id)->exists();
    }

    private function buildAttendanceEftposPaymentOptions(array $relevantUserIds = []): array
    {
        $relevantUserIds = collect($relevantUserIds)
            ->map(fn ($id): string => trim((string) $id))
            ->filter(fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();

        $query = Payment::query()
            ->with('user')
            ->withSum('allocations as allocated_amount_sum', 'allocated_amount')
            ->withSum('refunds as refunded_amount_sum', 'total_amount')
            ->whereNull('refund_of_payment_id')
            ->where('kind', Payment::KIND_PAYMENT)
            ->where('payment_method', Payment::PAYMENT_METHOD_EFTPOS);

        if ($relevantUserIds !== []) {
            $query->where(function ($builder) use ($relevantUserIds): void {
                $builder->whereNull('user_id')
                    ->orWhereIn('user_id', $relevantUserIds);
            });
        } else {
            $query->whereNull('user_id');
        }

        return $query
            ->orderByDesc('received_on')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(function (Payment $payment): ?array {
                $availableAmount = max(0, round(
                    (float) $payment->total_amount
                    - (float) ($payment->allocated_amount_sum ?? 0)
                    - (float) ($payment->refunded_amount_sum ?? 0),
                    2
                ));
                if ($availableAmount <= 0.0001) {
                    return null;
                }

                return [
                    'id' => (int) $payment->id,
                    'user_id' => trim((string) ($payment->user_id ?? '')),
                    'customer_name' => $payment->user?->getName() ?? '',
                    'received_on' => $payment->received_on?->format('Y-m-d\TH:i') ?? '',
                    'received_on_display' => $payment->received_on?->format('M j, Y g:i a') ?? '-',
                    'reference' => (string) ($payment->reference ?? ''),
                    'notes' => (string) ($payment->notes ?? ''),
                    'available_amount' => $availableAmount,
                    'square_payment_id' => trim((string) ($payment->square_payment_id ?? '')),
                    'square_receipt_url' => (string) ($payment->square_receipt_url ?? ''),
                    'payment_edit_url' => route('admin.payment.edit', $payment),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function resolveAttendanceInvoiceLineForTicket(Ticket $ticket, Invoice $invoice): ?InvoiceLine
    {
        if ($ticket->invoice_line_id) {
            $line = $invoice->lines->firstWhere('id', (int) $ticket->invoice_line_id);
            if ($line instanceof InvoiceLine) {
                return $line;
            }
        }

        $ticketLine = $invoice->lines->first(fn (InvoiceLine $line) => (string) $line->kind === 'ticket' && (float) $line->quantity > 0.0001);
        if ($ticketLine instanceof InvoiceLine) {
            return $ticketLine;
        }

        return null;
    }

    private function buildAttendanceCompCreditLineForTicket(Ticket $ticket, Invoice $invoice, ?InvoiceLine $invoiceLine): array
    {
        $ticketCount = max(1, Ticket::query()->where('invoice_id', $invoice->id)->count());
        $quantityBase = $invoiceLine ? max(1, (int) round(abs((float) $invoiceLine->quantity))) : $ticketCount;
        $lineTotalEx = $invoiceLine ? (float) $invoiceLine->line_total_ex_tax : round(((float) $invoice->subtotal_amount) / max(1, $ticketCount), 2);
        $lineTotalInc = $invoiceLine ? (float) $invoiceLine->line_total_inc_tax : round(((float) $invoice->total_amount) / max(1, $ticketCount), 2);
        $taxRate = $invoiceLine ? (float) $invoiceLine->tax_rate : GstRate::forDate($ticket->created_at);
        $description = ($invoiceLine?->description) ?: (($ticket->workshop->title ?? 'Workshop').' - Ticket waived');

        $unitEx = round($lineTotalEx / max(1, $quantityBase), 2);
        $lineEx = round($unitEx, 2);
        $taxAmount = round($lineEx * $taxRate, 2);
        $lineInc = round($lineEx + $taxAmount, 2);

        return [
            'invoice_line_id' => $invoiceLine?->id,
            'line_number' => 1,
            'description' => $description,
            'notes' => 'Waived at attendance for ticket '.($ticket->reference_code ?: $ticket->id),
            'quantity' => 1,
            'unit_price_ex_tax' => $lineEx,
            'tax_rate' => $taxRate,
            'line_total_ex_tax' => $lineEx,
            'tax_amount' => $taxAmount,
            'line_total_inc_tax' => $lineInc,
        ];
    }

    private function createAttendanceCompTaxAdjustmentNote(
        Invoice $invoice,
        array $creditLines,
        string $reason,
        DocumentNumberService $documentNumbers
    ): TaxAdjustment {
        $subtotal = round((float) collect($creditLines)->sum('line_total_ex_tax'), 2);
        $gst = round((float) collect($creditLines)->sum('tax_amount'), 2);
        $total = round((float) collect($creditLines)->sum('line_total_inc_tax'), 2);

        $adjustment = new TaxAdjustment;
        $adjustment->invoice_id = $invoice->id;
        $adjustment->adjustment_number = $documentNumbers->nextTaxAdjustmentNumber();
        $adjustment->issue_date = now()->startOfDay();
        $adjustment->subtotal_amount = -1 * abs($subtotal);
        $adjustment->gst_amount = -1 * abs($gst);
        $adjustment->total_amount = -1 * abs($total);
        $adjustment->notes = trim(implode("\n", array_filter([
            'Waived at attendance for invoice '.$invoice->invoice_number,
            $reason,
        ])));
        $adjustment->save();

        foreach (array_values($creditLines) as $index => $line) {
            $adjustment->lines()->create([
                'invoice_line_id' => $line['invoice_line_id'] ?? null,
                'line_number' => $index + 1,
                'description' => (string) ($line['description'] ?? ''),
                'notes' => (string) ($line['notes'] ?? ''),
                'quantity' => abs((float) ($line['quantity'] ?? 1)),
                'unit_price_ex_tax' => abs((float) ($line['unit_price_ex_tax'] ?? 0)),
                'tax_rate' => (float) ($line['tax_rate'] ?? 0),
                'line_total_ex_tax' => abs((float) ($line['line_total_ex_tax'] ?? 0)),
                'tax_amount' => abs((float) ($line['tax_amount'] ?? 0)),
                'line_total_inc_tax' => abs((float) ($line['line_total_inc_tax'] ?? 0)),
            ]);
        }

        return $adjustment;
    }

    private function attendanceExistingPaymentEligibilityError(Payment $payment, ?string $resolvedUserId = null): ?string
    {
        if ($payment->refund_of_payment_id !== null || $payment->isRefund()) {
            return 'Selected EFTPOS transaction #'.$payment->id.' is a refund and cannot be linked here.';
        }

        if ((string) ($payment->kind ?? Payment::KIND_PAYMENT) !== Payment::KIND_PAYMENT) {
            return 'Selected EFTPOS transaction #'.$payment->id.' is not a customer payment.';
        }

        if ((string) ($payment->payment_method ?? '') !== Payment::PAYMENT_METHOD_EFTPOS) {
            return 'Selected transaction #'.$payment->id.' is not an EFTPOS payment.';
        }

        $paymentUserId = trim((string) ($payment->user_id ?? ''));
        if ($resolvedUserId !== null && $paymentUserId !== '' && $paymentUserId !== $resolvedUserId) {
            return 'Selected EFTPOS transaction #'.$payment->id.' belongs to a different customer.';
        }

        if ($this->attendancePaymentUnallocatedAmount($payment) <= 0.0001) {
            return 'Selected EFTPOS transaction #'.$payment->id.' no longer has any unallocated balance.';
        }

        return null;
    }

    private function attendancePaymentUnallocatedAmount(Payment $payment): float
    {
        $allocated = (float) $payment->allocations()->sum('allocated_amount');
        $refunded = (float) $payment->refunds()->sum('total_amount');
        $unallocatedBeforeRefund = max(0, round((float) $payment->total_amount - $allocated, 2));

        return max(0, round($unallocatedBeforeRefund - $refunded, 2));
    }

    private function allocateAttendancePaymentAcrossInvoices(Payment $payment, array &$remainingByInvoice, float $availableAmount): array
    {
        $unallocatedAmount = round(max(0, $availableAmount), 2);
        $allocatedTotal = 0.0;
        $allocatedInvoiceIds = [];
        $outstandingBeforeTotal = 0.0;
        $outstandingAfterTotal = 0.0;

        foreach ($remainingByInvoice as $invoiceId => $remainingBalance) {
            if ($unallocatedAmount <= 0.0001) {
                break;
            }
            if ($remainingBalance <= 0.0001) {
                continue;
            }

            $allocatedAmount = round(min($remainingBalance, $unallocatedAmount), 2);
            if ($allocatedAmount <= 0.0001) {
                continue;
            }

            $allocatedInvoiceIds[] = (int) $invoiceId;
            $outstandingBeforeTotal = round($outstandingBeforeTotal + (float) $remainingBalance, 2);

            $payment->allocations()->create([
                'invoice_id' => (int) $invoiceId,
                'allocated_amount' => $allocatedAmount,
            ]);

            $remainingByInvoice[$invoiceId] = round($remainingBalance - $allocatedAmount, 2);
            $unallocatedAmount = round($unallocatedAmount - $allocatedAmount, 2);
            $allocatedTotal = round($allocatedTotal + $allocatedAmount, 2);
            $outstandingAfterTotal = round($outstandingAfterTotal + (float) $remainingByInvoice[$invoiceId], 2);
        }

        return [
            'allocated_total' => $allocatedTotal,
            'invoice_ids' => array_values(array_unique($allocatedInvoiceIds)),
            'outstanding_before_total' => $outstandingBeforeTotal,
            'outstanding_after_total' => $outstandingAfterTotal,
        ];
    }

    private function sendAttendancePaymentReceiptEmail(Payment $payment, array $emailSnapshot = []): bool
    {
        $payment->loadMissing('user', 'allocations.invoice.user', 'allocations.taxAdjustment');

        [$recipientEmail, $recipientName] = $this->resolveAttendancePaymentReceiptRecipient($payment);
        if ($recipientEmail === '') {
            return false;
        }

        [, $invoiceSummary] = $this->attendancePaymentReceiptInvoiceSummary($payment);
        $pdfBinary = $this->buildAttendancePaymentReceiptPdf($payment)->output();

        dispatch(new SendEmail($recipientEmail, new PaymentReceiptPdf(
            recipientName: $recipientName !== '' ? $recipientName : $recipientEmail,
            invoiceNumber: $invoiceSummary,
            receiptNumber: (string) $payment->id,
            amount: money(abs((float) $payment->total_amount)),
            paidOn: $payment->received_on?->format('M j, Y g:i a') ?? now()->format('M j, Y g:i a'),
            paymentMethod: Payment::paymentMethodLabel((string) ($payment->payment_method ?? Payment::PAYMENT_METHOD_OTHER)),
            receiptUrl: (string) ($payment->square_receipt_url ?? ''),
            isRefund: $payment->isRefund(),
            pdfContent: $pdfBinary,
            pdfFilename: ($payment->isRefund() ? 'refund-receipt-' : 'payment-receipt-').((int) $payment->id).'.pdf',
            invoiceSummary: $this->attendancePaymentReceiptItemSummary($payment),
            statusSummary: (string) ($emailSnapshot['status_summary'] ?? $this->attendancePaymentReceiptStatusSummary($payment)),
            outstandingBeforeSummary: (string) ($emailSnapshot['outstanding_before_summary'] ?? $this->attendancePaymentReceiptOutstandingBeforeSummary($payment)),
            appliedAmountSummary: (string) ($emailSnapshot['applied_amount_summary'] ?? $this->attendancePaymentReceiptAppliedAmountSummary($payment)),
            creditSummary: $this->attendancePaymentReceiptCreditSummary($payment),
        )))->onQueue('mail');

        return true;
    }

    private function sendAttendanceWaiverEmail(Invoice $invoice, TaxAdjustment $taxAdjustment): bool
    {
        $invoice->loadMissing('user');
        $taxAdjustment->loadMissing('lines', 'invoice.user');

        $recipientEmail = strtolower(trim((string) ($invoice->billing_email ?: ($invoice->user instanceof User ? $invoice->user->email : ''))));
        if ($recipientEmail === '') {
            return false;
        }

        if (! class_exists(DomPdf::class)) {
            return false;
        }

        $pdfBinary = DomPdf::loadView('pdf.tax-adjustment', [
            'invoice' => $invoice,
            'adjustment' => $taxAdjustment,
        ])->setOption([
            'enable_font_subsetting' => true,
        ])->output([
            'compress' => 1,
        ]);
        $invoicePdfBinary = $this->buildInvoicePdfBinary($invoice);

        [$initiatedByEmail, $initiatedByName] = $this->getMailInitiatorIdentity();
        $recipientName = trim((string) ($invoice->billing_name ?: ($invoice->user?->getName() ?? '')));
        $mailable = new FinanceDocumentPdf(
            documentType: 'tax adjustment note',
            documentNumber: (string) $taxAdjustment->adjustment_number,
            recipientName: $recipientName !== '' ? $recipientName : $recipientEmail,
            pdfContent: $pdfBinary,
            pdfFilename: 'tax-adjustment-'.$taxAdjustment->adjustment_number.'.pdf',
            initiatedByEmail: $initiatedByEmail,
            initiatedByName: $initiatedByName,
            extraAttachments: $invoicePdfBinary !== null ? [
                [
                    'filename' => 'invoice-'.($invoice->invoice_number ?: $invoice->id).'.pdf',
                    'content' => $invoicePdfBinary,
                    'mime' => 'application/pdf',
                ],
            ] : [],
        );
        if ($initiatedByEmail !== null && strcasecmp($initiatedByEmail, $recipientEmail) !== 0) {
            $mailable->cc($initiatedByEmail);
        }

        try {
            dispatch(new SendEmail($recipientEmail, $mailable))->onQueue('mail');
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    private function buildInvoicePdfBinary(Invoice $invoice): ?string
    {
        if (! class_exists(DomPdf::class)) {
            return null;
        }

        $invoice->loadMissing('user', 'lines');
        $itemPages = [$invoice->lines->map(function ($line): array {
            return [
                'description' => (string) $line->description,
                'notes' => (string) ($line->notes ?? ''),
                'quantity' => (float) $line->quantity,
                'unit_price_ex_tax' => (float) $line->unit_price_ex_tax,
                'line_total_ex_tax' => (float) $line->line_total_ex_tax,
                'tax_rate' => (float) $line->tax_rate,
                'tax_amount' => (float) $line->tax_amount,
                'line_total_inc_tax' => (float) $line->line_total_inc_tax,
            ];
        })->values()->all()];

        if ($itemPages[0] === []) {
            $itemPages = [[]];
        }

        return DomPdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'itemPages' => $itemPages,
        ])->setOption([
            'enable_font_subsetting' => true,
        ])->output([
            'compress' => 1,
        ]);
    }

    private function resolveAttendancePaymentReceiptRecipient(Payment $payment): array
    {
        $payment->loadMissing('user', 'allocations.invoice.user');

        $invoiceRecipients = $payment->allocations
            ->filter(fn ($allocation): bool => abs((float) $allocation->allocated_amount) > 0.0001 && $allocation->invoice instanceof Invoice)
            ->map(function ($allocation): array {
                $invoice = $allocation->invoice;
                $invoiceUser = $invoice->user;
                $email = strtolower(trim((string) ($invoice->billing_email ?: ($invoiceUser instanceof User ? $invoiceUser->email : ''))));
                $name = trim((string) ($invoice->billing_name ?: ($invoiceUser instanceof User ? $invoiceUser->getName() : '')));

                return [
                    'email' => $email,
                    'name' => $name,
                ];
            })
            ->filter(fn (array $recipient): bool => $recipient['email'] !== '')
            ->unique('email')
            ->values();

        if ($invoiceRecipients->count() === 1) {
            $recipient = $invoiceRecipients->first();

            return [
                (string) ($recipient['email'] ?? ''),
                (string) ($recipient['name'] ?? ''),
            ];
        }

        if ($invoiceRecipients->count() > 1) {
            return ['', ''];
        }

        $paymentUser = $payment->user;

        return [
            strtolower(trim((string) ($paymentUser instanceof User ? $paymentUser->email : ''))),
            trim((string) ($paymentUser instanceof User ? $paymentUser->getName() : '')),
        ];
    }

    private function attendancePaymentReceiptInvoiceSummary(Payment $payment): array
    {
        $allocationRows = $payment->allocations
            ->filter(fn ($allocation) => abs((float) $allocation->allocated_amount) > 0.0001 && ($allocation->invoice || $allocation->taxAdjustment))
            ->map(fn ($allocation) => [
                'document' => $allocation->taxAdjustment
                    ? ('Tax Adjustment '.$allocation->taxAdjustment->adjustment_number)
                    : ('Invoice '.(string) ($allocation->invoice->invoice_number ?? '-')),
                'amount' => (float) $allocation->allocated_amount,
            ])
            ->values();

        $allocatedTotal = (float) $allocationRows->sum('amount');
        $totalAmount = abs((float) $payment->total_amount);
        $creditAmount = max(0, round($totalAmount - $allocatedTotal, 2));

        $invoiceSummaryLines = $allocationRows
            ->map(function ($row) {
                $amount = (float) $row['amount'];
                $prefix = $amount < 0 ? '-' : '';

                return $row['document'].' ('.$prefix.'$'.number_format(abs($amount), 2).')';
            })
            ->values()
            ->all();
        if ($creditAmount > 0.0001) {
            $invoiceSummaryLines[] = 'CREDIT ($'.number_format($creditAmount, 2).')';
        }
        $invoiceSummaryLines[] = 'PAYMENT TOTAL ($'.number_format($totalAmount, 2).')';

        $invoiceLabel = 'Invoice / Credit Allocation (as at '.now()->format('M j, Y').')';
        $invoiceSummary = implode("\n", $invoiceSummaryLines);

        return [$invoiceLabel, $invoiceSummary];
    }

    private function attendancePaymentReceiptItemSummary(Payment $payment): ?string
    {
        $invoices = $this->attendancePaymentReceiptAllocatedInvoices($payment);
        if ($invoices->isEmpty()) {
            return null;
        }

        $lineSummaries = $invoices
            ->flatMap(function (Invoice $invoice) {
                $invoice->loadMissing('lines');

                return $invoice->lines
                    ->map(function ($line): ?array {
                        $description = preg_replace('/\s+/', ' ', trim((string) ($line->description ?? ''))) ?? '';
                        if ($description === '') {
                            return null;
                        }

                        $quantity = round(max(0.01, (float) ($line->quantity ?? 1)), 2);

                        return [
                            'description' => $description,
                            'quantity' => $quantity,
                        ];
                    })
                    ->filter()
                    ->values()
                    ->all();
            })
            ->groupBy('description')
            ->map(function ($rows, string $description): string {
                $quantity = round((float) collect($rows)->sum('quantity'), 2);
                if (abs($quantity - 1.0) <= 0.0001) {
                    return $description;
                }

                $quantityLabel = floor($quantity) === $quantity
                    ? (string) ((int) $quantity)
                    : rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');

                return $quantityLabel.' x '.$description;
            })
            ->values();

        if ($lineSummaries->isEmpty()) {
            $ticketCount = Ticket::query()
                ->whereIn('invoice_id', $invoices->pluck('id')->all())
                ->count();
            if ($ticketCount > 0) {
                return $ticketCount.' workshop ticket'.($ticketCount === 1 ? '' : 's');
            }

            return null;
        }

        $summary = $lineSummaries->take(3)->implode(', ');
        if ($lineSummaries->count() > 3) {
            $summary .= ', +'.($lineSummaries->count() - 3).' more';
        }

        return $summary;
    }

    private function attendancePaymentReceiptStatusSummary(Payment $payment): ?string
    {
        $invoices = $this->attendancePaymentReceiptAllocatedInvoices($payment);
        if ($invoices->isEmpty()) {
            return null;
        }

        $outstanding = round((float) $invoices->sum(fn (Invoice $invoice): float => $invoice->outstandingAmount()), 2);
        if ($outstanding <= 0.0001) {
            return $invoices->count() === 1
                ? 'Paid in full'
                : 'Paid in full across '.$invoices->count().' linked invoices';
        }

        return $invoices->count() === 1
            ? money($outstanding).' still owing'
            : money($outstanding).' still owing across '.$invoices->count().' linked invoices';
    }

    private function attendancePaymentReceiptOutstandingBeforeSummary(Payment $payment): ?string
    {
        $invoices = $this->attendancePaymentReceiptAllocatedInvoices($payment);
        if ($invoices->isEmpty()) {
            return null;
        }

        $outstandingBefore = round((float) $invoices->sum(
            fn (Invoice $invoice): float => $invoice->outstandingAmount((int) $payment->id)
        ), 2);

        return $invoices->count() === 1
            ? money($outstandingBefore)
            : money($outstandingBefore).' across '.$invoices->count().' linked invoices';
    }

    private function attendancePaymentReceiptAppliedAmountSummary(Payment $payment): ?string
    {
        $invoices = $this->attendancePaymentReceiptAllocatedInvoices($payment);
        if ($invoices->isEmpty()) {
            return null;
        }

        $appliedAmount = round((float) $payment->allocations
            ->filter(fn ($allocation): bool => abs((float) $allocation->allocated_amount) > 0.0001 && $allocation->invoice instanceof Invoice)
            ->sum('allocated_amount'), 2);

        return $invoices->count() === 1
            ? money($appliedAmount)
            : money($appliedAmount).' across '.$invoices->count().' linked invoices';
    }

    private function attendancePaymentReceiptCreditSummary(Payment $payment): ?string
    {
        $creditAmount = $this->attendancePaymentUnallocatedAmount($payment);
        if ($creditAmount <= 0.0001) {
            return null;
        }

        return 'You now have '.money($creditAmount).' sitting in credit on your account. Please contact us to discuss your options.';
    }

    private function formatAttendanceReceiptMoneySummary(float $amount, int $invoiceCount): string
    {
        return $invoiceCount <= 1
            ? money($amount)
            : money($amount).' across '.$invoiceCount.' linked invoices';
    }

    private function formatAttendanceReceiptOutstandingSummary(float $outstandingAmount, int $invoiceCount): string
    {
        if ($outstandingAmount <= 0.0001) {
            return $invoiceCount <= 1
                ? 'This invoice is now paid in full.'
                : 'These linked invoices are now paid in full.';
        }

        return $invoiceCount <= 1
            ? 'There is '.money($outstandingAmount).' now remaining on this invoice.'
            : 'There is '.money($outstandingAmount).' now remaining across these linked invoices.';
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function attendancePaymentReceiptAllocatedInvoices(Payment $payment)
    {
        return $payment->allocations
            ->filter(fn ($allocation): bool => abs((float) $allocation->allocated_amount) > 0.0001 && $allocation->invoice instanceof Invoice)
            ->map(fn ($allocation) => $allocation->invoice)
            ->filter()
            ->unique('id')
            ->values();
    }

    private function buildAttendancePaymentReceiptPdf(Payment $payment): PDF
    {
        if (! class_exists(DomPdf::class)) {
            abort(500, 'Payment receipt PDF generation requires barryvdh/laravel-dompdf.');
        }

        [$invoiceLabel, $invoiceSummary] = $this->attendancePaymentReceiptInvoiceSummary($payment);

        $amountRaw = (float) $payment->total_amount;
        $isRefund = $payment->isRefund();
        $gatewayProcessedAtRaw = trim((string) ($payment->square_gateway_updated_at ?? $payment->square_gateway_created_at ?? ''));
        $gatewayProcessedAt = '';
        if ($gatewayProcessedAtRaw !== '') {
            try {
                $gatewayProcessedAt = Carbon::parse($gatewayProcessedAtRaw)->format('M j, Y g:i a');
            } catch (Throwable) {
                $gatewayProcessedAt = '';
            }
        }

        return DomPdf::loadView('pdf.payment-receipt', [
            'isRefund' => $isRefund,
            'receiptTitle' => $isRefund ? 'Refund Receipt' : 'Payment Receipt',
            'amountLabel' => $isRefund ? 'Amount Refunded' : 'Amount Paid',
            'receiptNumber' => (string) $payment->id,
            'invoiceLabel' => $invoiceLabel,
            'invoiceNumber' => $invoiceSummary,
            'customerName' => $payment->user?->getName() ?: 'Customer',
            'amountPaid' => $amountRaw,
            'gstAmount' => abs((float) $payment->gst_amount),
            'paymentMethod' => Payment::paymentMethodLabel((string) ($payment->payment_method ?? Payment::PAYMENT_METHOD_OTHER)),
            'paidOn' => $payment->received_on?->format('M j, Y g:i a') ?? now()->format('M j, Y g:i a'),
            'reference' => (string) ($payment->reference ?? ''),
            'gatewayProvider' => (string) ($payment->gateway_provider ?? ''),
            'gatewayStatus' => (string) ($payment->gateway_status ?? ''),
            'transactionId' => trim((string) ($payment->square_payment_id ?: $payment->gateway_reference_id)),
            'squareOrderId' => (string) ($payment->square_order_id ?? ''),
            'cardBrand' => (string) ($payment->square_card_brand ?? ''),
            'cardLast4' => (string) ($payment->square_card_last4 ?? ''),
            'squareReceiptUrl' => (string) ($payment->square_receipt_url ?? ''),
            'gatewayProcessedAt' => $gatewayProcessedAt,
            'footerMessage' => $isRefund ? 'This receipt confirms the refund transaction.' : 'Thank you for your payment.',
        ])->setOption([
            'enable_font_subsetting' => true,
        ]);
    }

    public function admin_attendance_dropin_update(Request $request, Workshop $workshop, WorkshopAttendance $attendance)
    {
        abort_if($attendance->workshop_id !== $workshop->id, 404);
        abort_if($attendance->ticket_id !== null, 403);

        $validated = $request->validate([
            'child_name' => ['required', 'string', 'max:180'],
            'guardian_name' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'media_consent' => ['nullable', 'boolean'],
        ]);

        $email = strtolower(trim((string) ($validated['email'] ?? '')));
        $childName = trim((string) ($validated['child_name'] ?? ''));
        $guardianName = trim((string) ($validated['guardian_name'] ?? ''));
        $phone = trim((string) ($validated['phone'] ?? ''));
        $mediaConsent = array_key_exists('media_consent', $validated)
            ? (bool) $validated['media_consent']
            : false;

        $attendance->child_name = $childName !== '' ? $childName : null;
        $attendance->guardian_name = $guardianName !== '' ? $guardianName : null;
        $attendance->email = $email !== '' ? $email : null;
        $attendance->phone = $phone !== '' ? $phone : null;
        $attendance->media_consent = $mediaConsent;
        $attendance->save();
        session()->flash('message', 'Attendance entry updated.');
        session()->flash('message-title', 'Attendance saved');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.attendance', $workshop);
    }

    public function admin_attendance_dropin_destroy(Workshop $workshop, WorkshopAttendance $attendance)
    {
        abort_if($attendance->workshop_id !== $workshop->id, 404);
        abort_if($attendance->ticket_id !== null, 403);

        $attendance->delete();

        session()->flash('message', 'Drop-in attendance entry removed.');
        session()->flash('message-title', 'Attendance updated');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.attendance', $workshop);
    }

    /**
     * Duplicate the specified resource.
     */
    public function admin_duplicate(Workshop $workshop)
    {
        $workshop->loadMissing('categories');

        $newWorkshop = $workshop->replicate();
        $newWorkshop->title = $newWorkshop->title.' (copy)';
        $newWorkshop->status = 'draft';
        $newWorkshop->stock_reconciled_at = null;
        $newWorkshop->stock_reconciled_by = null;
        $newWorkshop->save();
        $newWorkshop->categories()->sync($workshop->categories->modelKeys());

        foreach ($workshop->files()->get() as $file) {
            $newWorkshop->files()->attach($file->name);
        }
        foreach ($workshop->files('private')->get() as $file) {
            if (! $newWorkshop->files()->where('name', $file->name)->exists()) {
                $newWorkshop->files()->attach($file->name);
            }
        }

        session()->flash('message', 'Workshop has been duplicated');
        session()->flash('message-title', 'Workshop duplicated');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.workshop.edit', $newWorkshop);
    }

    private function resolveAttendanceUserId(string $email, string $firstname, string $surname, string $phone): ?string
    {
        if ($email === '') {
            return null;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            $user = new User;
            $user->email = $email;
            $user->firstname = $firstname !== '' ? $firstname : null;
            $user->surname = $surname !== '' ? $surname : null;
            $user->phone = $phone !== '' ? $phone : null;
            $user->save();

            return (string) $user->id;
        }

        if ($user->email_verified_at === null) {
            if ($firstname !== '') {
                $user->firstname = $firstname;
            }
            if ($surname !== '') {
                $user->surname = $surname;
            }
            if ($phone !== '') {
                $user->phone = $phone;
            }
            $user->save();
        }

        return (string) $user->id;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitFullName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $parts = array_values(array_filter($parts, static fn ($part): bool => trim((string) $part) !== ''));
        if ($parts === []) {
            return ['', ''];
        }

        $firstname = (string) array_shift($parts);
        $surname = trim(implode(' ', $parts));

        return [$firstname, $surname];
    }

    private function privateAccessSessionKey(Workshop $workshop): string
    {
        return 'workshop.private_access.'.$workshop->id;
    }

    private function normalizeWorkshopRegistrationData(array &$workshopData): void
    {
        $registration = (string) ($workshopData['registration'] ?? 'none');
        $registrationData = trim((string) ($workshopData['registration_data'] ?? ''));

        if ($registrationData === '') {
            $workshopData['registration_data'] = null;

            return;
        }

        if ($registration === 'link' && ! $this->isSafeHttpUrl($registrationData)) {
            throw ValidationException::withMessages([
                'registration_data' => 'Registration URL must be a valid http:// or https:// URL.',
            ]);
        }

        $workshopData['registration_data'] = $registrationData;
    }

    private function normalizeWorkshopTypeData(array &$workshopData): void
    {
        $type = (string) ($workshopData['type'] ?? 'online');
        if (! in_array($type, Workshop::TYPES, true)) {
            $type = Workshop::TYPE_ONLINE;
        }

        if (($workshopData['format'] ?? 'workshop') === 'course') {
            $location = Location::find($workshopData['location_id'] ?? null);
            $type = ! $location || $location->isOnline() ? Workshop::TYPE_ONLINE : Workshop::TYPE_PHYSICAL;
        }
        $workshopData['type'] = $type;

        if ($type !== Workshop::TYPE_PHYSICAL && ($workshopData['format'] ?? 'workshop') !== 'course') {
            $workshopData['location_id'] = null;

            return;
        }

        $locationId = trim((string) ($workshopData['location_id'] ?? ''));
        $workshopData['location_id'] = $locationId !== '' ? $locationId : null;
    }

    private function normalizeWorkshopDeliveryData(array &$workshopData): void
    {
        foreach (['hosted_for_organisation_id', 'requested_by_user_id'] as $field) {
            $value = trim((string) ($workshopData[$field] ?? ''));
            $workshopData[$field] = $value !== '' ? $value : null;
        }

        if ($workshopData['hosted_for_organisation_id'] === null && $workshopData['requested_by_user_id'] !== null) {
            $requester = User::query()->find($workshopData['requested_by_user_id']);
            if ($requester instanceof User) {
                $organisationIds = $requester->organisations()
                    ->orderBy('organisation_user.id')
                    ->pluck('organisations.id')
                    ->map(fn ($id): string => (string) $id)
                    ->when($requester->primary_organisation_id !== null, fn ($ids) => $ids->push((string) $requester->primary_organisation_id))
                    ->unique()
                    ->values()
                    ->all();
                if (count($organisationIds) === 1) {
                    $workshopData['hosted_for_organisation_id'] = $organisationIds[0];
                } elseif ($organisationIds === [] && $requester->primary_organisation_id !== null) {
                    $workshopData['hosted_for_organisation_id'] = $requester->primary_organisation_id;
                }
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function facilitatorOptions(): Collection
    {
        return User::query()
            ->select(['id', 'firstname', 'surname', 'email'])
            ->whereNotNull('email')
            ->whereRaw("TRIM(email) <> ''")
            ->orderBy('firstname')
            ->orderBy('surname')
            ->get();
    }

    private function defaultFacilitatorUserId(Workshop $workshop): ?string
    {
        $creatorId = User::query()->whereKey($workshop->user_id)->value('id');
        if (is_string($creatorId) && $creatorId !== '') {
            return $creatorId;
        }

        $jamesId = User::query()->where('email', 'james@stemmechanics.com.au')->value('id');
        if (is_string($jamesId) && $jamesId !== '') {
            return $jamesId;
        }

        $authenticatedId = auth()->id();

        return is_string($authenticatedId) && $authenticatedId !== '' ? $authenticatedId : null;
    }

    /**
     * @return array<int, string>
     */
    private function resolveWorkshopTicketEmailRecipients(Workshop $workshop): array
    {
        $tickets = Ticket::query()
            ->with('user')
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->get();

        $normalized = [];
        foreach ($tickets as $ticket) {
            $addresses = [
                trim((string) ($ticket->email ?? '')),
                trim((string) ($ticket->user->email ?? '')),
            ];

            foreach ($addresses as $email) {
                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }

                $normalized[strtolower($email)] = $email;
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{
     *     ticket_id: int,
     *     reference: string,
     *     name: string,
     *     phone: ?string,
     *     formatted_phone: string,
     *     can_message: bool
     * }>
     */
    private function resolveWorkshopTicketSmsRecipients(Workshop $workshop): array
    {
        $smsFlowService = app(SmsFlowService::class);
        $tickets = Ticket::query()
            ->with('user')
            ->where('workshop_id', $workshop->id)
            ->where('status', '!=', Ticket::STATUS_HOLD)
            ->orderBy('reference_code')
            ->orderBy('id')
            ->get();

        $recipients = [];

        foreach ($tickets as $ticket) {
            $phone = $this->resolveWorkshopTicketSmsPhone($ticket);
            $name = trim((string) (($ticket->firstname ?? '').' '.($ticket->surname ?? '')));
            if ($name === '') {
                $name = 'Ticket #'.(string) ($ticket->reference_code ?: $ticket->id);
            }

            if ($phone === null) {
                $recipients[] = [
                    'recipient_key' => 'ticket-'.$ticket->id,
                    'ticket_id' => (int) $ticket->id,
                    'ticket_ids' => [(int) $ticket->id],
                    'reference' => (string) ($ticket->reference_code ?: $ticket->id),
                    'name' => $name,
                    'phone' => null,
                    'formatted_phone' => '',
                    'can_message' => false,
                ];

                continue;
            }

            $normalizedPhone = null;

            try {
                $normalizedPhone = $smsFlowService->normalizePhoneNumber($phone);
            } catch (Throwable) {
                $normalizedPhone = null;
            }

            $recipientKey = $normalizedPhone !== null
                ? 'phone-'.$normalizedPhone
                : 'phone-'.preg_replace('/\D+/', '', $phone);

            if (isset($recipients[$recipientKey])) {
                $recipients[$recipientKey]['ticket_ids'][] = (int) $ticket->id;

                continue;
            }

            $recipients[$recipientKey] = [
                'recipient_key' => $recipientKey,
                'ticket_id' => (int) $ticket->id,
                'ticket_ids' => [(int) $ticket->id],
                'reference' => (string) ($ticket->reference_code ?: $ticket->id),
                'name' => $name,
                'phone' => $phone,
                'formatted_phone' => formatPhoneNumber($phone) ?: $phone,
                'can_message' => true,
            ];
        }

        return array_values($recipients);
    }

    private function resolveWorkshopTicketSmsPhone(Ticket $ticket): ?string
    {
        $phone = trim((string) ($ticket->phone ?? ''));
        if ($phone !== '') {
            return $phone;
        }

        $userPhone = trim((string) ($ticket->user->phone ?? ''));
        if ($userPhone !== '') {
            return $userPhone;
        }

        return null;
    }

    private function countReservedEarlyBirdTickets(Workshop $workshop, WorkshopTicketService $ticketService): int
    {
        $threshold = now()->subMinutes($ticketService->holdWindowMinutes($workshop));

        return Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->where('is_early_bird', true)
            ->where(function ($builder) use ($threshold) {
                $builder->whereIn('status', Ticket::activePurchasedStatuses())
                    ->orWhere(function ($holdQuery) use ($threshold) {
                        $holdQuery->where('status', Ticket::STATUS_HOLD)
                            ->where('created_at', '>=', $threshold);
                    });
            })
            ->count();
    }

    private function countSoldEarlyBirdTickets(Workshop $workshop): int
    {
        return Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->where('is_early_bird', true)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->count();
    }

    private function reflagEarlyBirdTicketsForLimit(Workshop $workshop, int $newLimit): void
    {
        $orderedTicketIds = Ticket::query()
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        if ($orderedTicketIds === []) {
            return;
        }

        $earlyBirdTicketIds = array_slice($orderedTicketIds, 0, max(0, $newLimit));
        $eligibleTicketIds = $orderedTicketIds;

        Ticket::query()
            ->whereIn('id', $eligibleTicketIds)
            ->update(['is_early_bird' => false]);

        if ($earlyBirdTicketIds !== []) {
            Ticket::query()
                ->whereIn('id', $earlyBirdTicketIds)
                ->update(['is_early_bird' => true]);
        }
    }

    /**
     * @param  array<string, mixed>  $workshopData
     * @return array<string, string|array<int, string>>|null
     */
    private function buildWorkshopTicketChangeSummary(Workshop $workshop, array $workshopData): ?array
    {
        $originalStartsAt = $workshop->starts_at ? Carbon::parse($workshop->starts_at)->format('Y-m-d H:i') : null;
        $updatedStartsAt = isset($workshopData['starts_at']) ? Carbon::parse((string) $workshopData['starts_at'])->format('Y-m-d H:i') : $originalStartsAt;
        $originalEndsAt = $workshop->ends_at ? Carbon::parse($workshop->ends_at)->format('Y-m-d H:i') : null;
        $updatedEndsAt = isset($workshopData['ends_at']) ? Carbon::parse((string) $workshopData['ends_at'])->format('Y-m-d H:i') : $originalEndsAt;
        $originalLocationId = trim((string) ($workshop->location_id ?? ''));
        $updatedLocationId = trim((string) ($workshopData['location_id'] ?? ''));
        $originalLocationType = $workshop->locationType();
        $updatedLocationType = (string) ($workshopData['type'] ?? $originalLocationType);
        $changedFields = [];

        if ($originalStartsAt !== $updatedStartsAt || $originalEndsAt !== $updatedEndsAt
            || (isset($workshopData['course_sessions']) && $workshopData['course_sessions'] !== ($workshop->course_sessions ?? []))) {
            $changedFields[] = 'schedule';
        }

        if ($originalLocationType !== $updatedLocationType || $originalLocationId !== $updatedLocationId) {
            $changedFields[] = 'location';
        }

        if ($changedFields === []) {
            return null;
        }

        return [
            'changed_fields' => $changedFields,
            'old_schedule' => $workshop->isCourse() ? implode("\n", $workshop->courseScheduleDisplayLines()) : $this->formatWorkshopTicketChangeSchedule($workshop->starts_at, $workshop->ends_at),
            'new_schedule' => ($workshopData['format'] ?? $workshop->format) === 'course' ? implode("\n", (new Workshop($workshopData))->courseScheduleDisplayLines()) : $this->formatWorkshopTicketChangeSchedule(
                $workshopData['starts_at'] ?? $workshop->starts_at,
                $workshopData['ends_at'] ?? $workshop->ends_at
            ),
            'old_location' => $this->resolveWorkshopLocationLabel($originalLocationId, $originalLocationType),
            'new_location' => $this->resolveWorkshopLocationLabel($updatedLocationId, $updatedLocationType),
        ];
    }

    private function formatWorkshopTicketChangeSchedule(mixed $startsAt, mixed $endsAt): string
    {
        if ($startsAt === null || $endsAt === null) {
            return '-';
        }

        return Helpers::createTicketTimeDurationStr(
            Carbon::parse($startsAt)->toDateTimeString(),
            Carbon::parse($endsAt)->toDateTimeString()
        );
    }

    private function resolveWorkshopLocationLabel(?string $locationId, string $type = Workshop::TYPE_ONLINE): string
    {
        if ($type === Workshop::TYPE_STEMCRAFT) {
            return 'STEMCraft';
        }

        if ($type === Workshop::TYPE_ONLINE) {
            return 'Online';
        }

        $normalizedLocationId = trim((string) ($locationId ?? ''));
        if ($normalizedLocationId === '') {
            return 'Online';
        }

        $locationName = trim((string) (DB::table('locations')
            ->where('id', $normalizedLocationId)
            ->value('name') ?? ''));

        return $locationName !== '' ? $locationName : 'Unknown location';
    }

    /**
     * @param  array<string, string|array<int, string>>  $ticketChangeSummary
     */
    private function notifyWorkshopTicketHoldersOfChange(
        Workshop $workshop,
        array $ticketChangeSummary,
        string $additionalNotes = '',
        array $additionalBccRecipients = [],
        array $toRecipients = [],
        array $ccRecipients = [],
        string $subject = '',
        string $body = '',
    ): int {
        $recipients = array_values(array_unique([...$additionalBccRecipients]));
        if ($recipients === []) {
            return 0;
        }

        [$initiatedByEmail, $initiatedByName] = $this->getMailInitiatorIdentity();
        $toEmail = $toRecipients[0] ?? null;
        if ($toEmail === null) {
            $fallback = trim((string) config('mail.admin_bcc', 'admin@stemmechanics.com.au'));
            $toEmail = $fallback !== '' ? $fallback : null;
        }
        if ($toEmail === null) {
            $toEmail = $initiatedByEmail;
        }
        if ($toEmail === null) {
            $fallback = trim((string) config('mail.admin_bcc', ''));
            $toEmail = $fallback !== '' ? $fallback : null;
        }

        if ($toEmail === null || ! filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'notify_ticket_holders' => 'Unable to send email: no valid sender/admin email address is configured.',
            ]);
        }

        dispatch(new SendEmail($toEmail, new WorkshopTicketBroadcast(
            subjectLine: $subject !== '' ? $subject : 'Workshop update: '.trim((string) ($workshop->title ?? 'Workshop')),
            workshopTitle: (string) ($workshop->title ?? 'Workshop'),
            messageBody: $this->replaceWorkshopTicketEmailPlaceholders(
                $body !== '' ? $body : $this->buildWorkshopTicketChangeMessage($workshop, $ticketChangeSummary, $additionalNotes),
                $workshop,
                $recipients,
            ),
            ccRecipients: array_values(array_diff($ccRecipients, [$toEmail], $recipients)),
            bccRecipients: $recipients,
            initiatedByEmail: $initiatedByEmail,
            initiatedByName: $initiatedByName,
        )))->onQueue('mail');

        return count($recipients);
    }

    private function replaceWorkshopTicketEmailPlaceholders(string $body, Workshop $workshop, array $bccRecipients): string
    {
        $name = count($bccRecipients) === 1
            ? $this->resolveWorkshopTicketEmailRecipientName($workshop, $bccRecipients[0])
            : 'there';
        $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $firstName = $parts[0] ?? 'there';
        $lastName = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';
        $supportEmail = trim((string) config('mail.admin_bcc', 'admin@stemmechanics.com.au'));
        $safeBody = strip_tags($body, '<p><br><strong><em><u><s><ul><ol><li><a>');

        return str_replace(
            ['{{first_name}}', '{{last_name}}', '{{full_name}}', '{{support_email}}'],
            [e($firstName), e($lastName), e($name), e($supportEmail)],
            $safeBody,
        );
    }

    private function resolveWorkshopTicketEmailRecipientName(Workshop $workshop, string $email): string
    {
        $tickets = Ticket::query()
            ->with('user')
            ->where('workshop_id', $workshop->id)
            ->whereIn('status', Ticket::activePurchasedStatuses())
            ->get();

        foreach ($tickets as $ticket) {
            $ticketEmails = [
                strtolower(trim((string) ($ticket->email ?? ''))),
                strtolower(trim((string) ($ticket->user->email ?? ''))),
            ];
            if (! in_array(strtolower($email), $ticketEmails, true)) {
                continue;
            }

            $name = trim((string) (($ticket->firstname ?? '').' '.($ticket->surname ?? '')));
            if ($name === '') {
                $name = trim((string) ($ticket->user?->getName() ?? ''));
            }

            return $name !== '' ? $name : 'there';
        }

        return 'there';
    }

    /** @return array<int, string> */
    private function parseAdditionalEmailRecipients(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }

        $recipients = preg_split('/[;,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $normalized = [];
        foreach ($recipients as $recipient) {
            $email = strtolower(trim((string) $recipient));
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages([
                    'ticket_change_email_bcc' => 'Enter valid email addresses separated by commas, semicolons, or new lines.',
                ]);
            }
            $normalized[$email] = $email;
        }

        return array_values($normalized);
    }

    /**
     * @param  array<string, string|array<int, string>>  $ticketChangeSummary
     */
    private function buildWorkshopTicketChangeMessage(Workshop $workshop, array $ticketChangeSummary, string $additionalNotes = ''): string
    {
        $message = [
            'We wanted to let you know that a few details for your upcoming "'.trim((string) ($workshop->title ?? 'Workshop')).'" workshop have changed.',
            '',
            'Updated details:',
            '- Date/Time: '.(string) ($ticketChangeSummary['new_schedule'] ?? '-'),
            '- Location: '.(string) ($ticketChangeSummary['new_location'] ?? '-'),
            '',
            'For reference, the previous details were:',
            '- Date/Time: '.(string) ($ticketChangeSummary['old_schedule'] ?? '-'),
            '- Location: '.(string) ($ticketChangeSummary['old_location'] ?? '-'),
        ];

        $trimmedNotes = trim($additionalNotes);
        if ($trimmedNotes !== '') {
            $message[] = '';
            $message[] = 'Additional notes:';
            $message[] = $trimmedNotes;
        }

        return '<p>Hi {{first_name}},</p>'.collect($message)
            ->map(fn (string $line): string => $line === '' ? '<p>&nbsp;</p>' : '<p>'.e($line).'</p>')
            ->implode('').'<p>We’re sorry for any inconvenience this change may cause. If you have any questions or need a hand, please contact us at {{support_email}}.</p><p>We look forward to seeing you there!</p>';
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function getMailInitiatorIdentity(): array
    {
        $user = auth()->user();
        $email = trim((string) ($user->email ?? ''));
        $firstName = trim((string) ($user->firstname ?? ''));
        $surname = trim((string) ($user->surname ?? ''));
        $name = trim($firstName.' '.$surname);
        if ($name === '') {
            $name = trim((string) ($user?->getName() ?? ''));
        }

        return [
            $email !== '' ? $email : null,
            $name !== '' ? $name : null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function bulkWorkshopSelection(Request $request): array
    {
        if ($request->expectsJson()) {
            $validated = $request->validate([
                'workshop_ids' => ['required', 'array', 'min:1', 'max:5000'],
                'workshop_ids.*' => ['required', 'string', 'distinct', Rule::exists('workshops', 'id')],
            ]);

            return array_values($validated['workshop_ids']);
        }

        return collect($request->session()->get('admin_workshop_bulk_selection', []))
            ->map(fn ($id) => trim((string) $id))
            ->filter()
            ->unique()
            ->take(500)
            ->values()
            ->all();
    }

    private function bulkWorkshopFieldValue(Workshop $workshop, string $field): string
    {
        if (in_array($field, ['is_private', 'is_hidden'], true)) {
            return $workshop->{$field} ? '1' : '0';
        }

        return trim((string) ($workshop->{$field} ?? ''));
    }

    /**
     * @param  iterable<int, Workshop>  $workshops
     * @return array<string, mixed>
     */
    /**
     * @return array<int, string>
     */
    private function validatedParticipantAttachmentNames(Request $request): array
    {
        $decoded = json_decode((string) $request->input('participant_files', '[]'), true);
        if (! is_array($decoded)) {
            return [];
        }

        $names = collect($decoded)
            ->filter(fn ($name): bool => is_string($name))
            ->map(fn (string $name): string => trim($name))
            ->filter()
            ->unique()
            ->values();

        if ($names->isEmpty()) {
            return [];
        }

        return Media::query()
            ->whereIn('name', $names->all())
            ->pluck('name')
            ->all();
    }

    private function bulkWorkshopChanges(iterable $workshops, Request $request): array
    {
        $changes = [];
        $fields = [
            'type', 'location_id', 'requested_by_user_id', 'hosted_for_organisation_id',
            'status', 'is_private', 'is_hidden', 'price', 'ages', 'registration',
            'registration_data', 'max_tickets',
        ];

        foreach ($fields as $field) {
            if (! $request->exists($field)) {
                continue;
            }

            $submitted = trim((string) $request->input($field, ''));
            if ($submitted === '__mixed') {
                continue;
            }

            $currentValues = collect($workshops)
                ->map(fn (Workshop $workshop) => $this->bulkWorkshopFieldValue($workshop, $field))
                ->unique(strict: true);

            if ($currentValues->count() === 1 && $currentValues->first() === $submitted) {
                continue;
            }
            if ($currentValues->count() > 1 && $submitted === '') {
                continue;
            }

            $changes[$field] = $submitted !== '' ? $submitted : null;
        }

        foreach (['is_private', 'is_hidden'] as $field) {
            if (array_key_exists($field, $changes)) {
                $changes[$field] = $changes[$field] === '1';
            }
        }
        if (array_key_exists('max_tickets', $changes) && $changes['max_tickets'] !== null) {
            $changes['max_tickets'] = (int) $changes['max_tickets'];
        }

        return $changes;
    }

    private function groupSuggestions(): array
    {
        return UserGroup::query()
            ->select('slug')
            ->distinct()
            ->orderBy('slug')
            ->pluck('slug')
            ->map(fn ($slug) => (string) $slug)
            ->filter(fn ($slug) => $slug !== '')
            ->values()
            ->all();
    }

    private function isSafeHttpUrl(string $url): bool
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = trim((string) parse_url($url, PHP_URL_HOST));

        return $host !== '';
    }
}
