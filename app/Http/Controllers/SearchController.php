<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Ticket;
use App\Models\Workshop;
use App\Services\SiteListControls;
use App\Services\StoreCartService;
use App\Support\ListPageSize;
use App\Support\ShopAvailability;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class SearchController extends Controller
{
    public function __construct(private readonly ShopAvailability $shopAvailability) {}

    public function index(Request $request, StoreCartService $cart)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'include_products' => ['sometimes', 'boolean'],
            'include_workshops' => ['sometimes', 'boolean'],
            'include_media' => ['sometimes', 'boolean'],
            'include_finance' => ['sometimes', 'boolean'],
            'media_type' => ['nullable', 'in:image,video,audio,pdf,other'],
            'media_visibility' => ['nullable', 'in:public,protected,private'],
            'finance_type' => ['nullable', 'in:quote,invoice,expense'],
            'media_sort' => ['nullable', 'in:newest,oldest,name,filename'],
            'finance_sort' => ['nullable', 'in:newest,oldest,number_asc,number_desc'],
        ]);
        $isAdmin = (bool) ($request->user()?->isAdmin() ?? false);
        $searchProducts = $request->boolean('include_products', true);
        $searchWorkshops = $request->boolean('include_workshops', true);
        $searchMedia = $isAdmin && $request->boolean('include_media', true);
        $searchFinance = $isAdmin && $request->boolean('include_finance', true);
        $searchScopeError = ! $searchProducts && ! $searchWorkshops && ! $searchMedia && ! $searchFinance;
        // Old per-section search boxes no longer refine the shared search term.
        $request->query->remove('search_products_search');
        $request->query->remove('search_workshops_search');
        $request->query->remove('search_products_title');
        $request->query->remove('search_workshops_title');
        $search = trim((string) ($validated['q'] ?? ''));
        $searchWords = collect(preg_split('/\s+/', $search) ?: [])
            ->map(fn ($word) => trim((string) $word))
            ->filter()
            ->values();

        $workshops = $searchWorkshops ? $this->searchWorkshops($searchWords) : null;
        $storeSearchEnabled = $this->shopAvailability->isPublicEnabled();
        $products = $storeSearchEnabled && $searchProducts ? $this->searchProducts($searchWords) : null;
        $adminMedia = $searchMedia && $searchWords->isNotEmpty()
            ? $this->searchAdminMedia($searchWords, $validated['media_type'] ?? null, $validated['media_visibility'] ?? null, $validated['media_sort'] ?? 'newest')
            : collect();
        $adminFinance = $searchFinance && $search !== ''
            ? $this->searchAdminFinance($search, $validated['finance_type'] ?? null, $validated['finance_sort'] ?? 'newest')
            : collect();

        return view('search', [
            'searchProducts' => $searchProducts,
            'searchWorkshops' => $searchWorkshops,
            'searchMedia' => $searchMedia,
            'searchFinance' => $searchFinance,
            'searchScopeError' => $searchScopeError,
            'workshops' => $workshops,
            'products' => $products,
            'bestSellerProductIds' => Product::bestSellerIds(),
            'search' => $search,
            'isAdmin' => $isAdmin,
            'adminMedia' => $adminMedia,
            'adminFinance' => $adminFinance,
            'storeSearchEnabled' => $storeSearchEnabled,
            'cartPayload' => $cart->payload([
                'shipping_country' => 'Australia',
                'user' => $request->user(),
            ]),
        ]);
    }

    private function searchAdminMedia(Collection $searchWords, ?string $type, ?string $visibility, string $sort): Collection
    {
        $query = Media::query();

        foreach ($searchWords as $word) {
            $pattern = $this->containsPattern((string) $word);
            $query->where(fn ($matches) => $matches
                ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(title) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(caption) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(tags) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereExists(function ($exists) use ($pattern): void {
                    $exists->selectRaw('1')
                        ->from('mediables')
                        ->join('workshops', function ($join): void {
                            $join->on('workshops.id', '=', 'mediables.mediable_id')
                                ->where('mediables.mediable_type', Workshop::class);
                        })
                        ->leftJoin('locations', 'locations.id', '=', 'workshops.location_id')
                        ->leftJoin('organisations', 'organisations.id', '=', 'workshops.hosted_for_organisation_id')
                        ->whereColumn('mediables.media_name', 'media.name')
                        ->where('mediables.collection', 'workshop_photos')
                        ->where(function ($relatedMatches) use ($pattern): void {
                            $relatedMatches
                                ->whereRaw("LOWER(workshops.title) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER(organisations.name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER(locations.name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER(locations.address) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
                        });
                }));
        }

        match ($type) {
            'image', 'video', 'audio' => $query->where('mime_type', 'like', $type.'/%'),
            'pdf' => $query->where('mime_type', 'application/pdf'),
            'other' => $query
                ->where('mime_type', 'not like', 'image/%')
                ->where('mime_type', 'not like', 'video/%')
                ->where('mime_type', 'not like', 'audio/%')
                ->where('mime_type', '!=', 'application/pdf'),
            default => null,
        };

        match ($visibility) {
            'public' => $query->where(fn ($matches) => $matches->whereNull('visibility')->orWhere('visibility', 'public')),
            'protected' => $query->where('visibility', 'protected'),
            'private' => $query->where(fn ($matches) => $matches->whereNull('visibility')->orWhereIn('visibility', ['private', 'internal'])),
            default => null,
        };

        match ($sort) {
            'oldest' => $query->orderBy('created_at')->orderBy('name'),
            'name' => $query->orderBy('title')->orderBy('name'),
            'filename' => $query->orderBy('name'),
            default => $query->orderByDesc('created_at')->orderBy('name'),
        };

        return $query->limit(10)->get(['name', 'title', 'mime_type', 'created_at']);
    }

    private function searchAdminFinance(string $search, ?string $financeType, string $sort): Collection
    {
        $pattern = $this->containsPattern($search);
        $matchingFiles = fn ($files) => $files
            ->whereRaw("LOWER(finance_files.original_name) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        $matchingMediaFiles = fn ($files) => $files
            ->whereRaw("LOWER(media.name) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        $driver = (new Quote())->getConnection()->getDriverName();
        $jsonTextType = $driver === 'pgsql' ? 'TEXT' : 'CHAR';
        $quoteLineItemsText = "CAST(line_items AS {$jsonTextType})";
        $invoiceLineMatches = fn ($lines) => $lines->where(fn ($lineMatches) => $lineMatches
            ->whereRaw("LOWER(description) LIKE LOWER(?) ESCAPE '!'", [$pattern])
            ->orWhereRaw("LOWER(notes) LIKE LOWER(?) ESCAPE '!'", [$pattern])
            ->orWhereRaw("LOWER(CAST(details_json AS {$jsonTextType})) LIKE LOWER(?) ESCAPE '!'", [$pattern]));

        $quoteQuery = Quote::query()
            ->where(fn ($matches) => $matches
                ->whereRaw("LOWER(purchase_order_number) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereHas('financeFiles', $matchingFiles)
                ->orWhereHas('privateMediaFiles', $matchingMediaFiles)
                ->orWhereRaw("LOWER({$quoteLineItemsText}) LIKE LOWER(?) ESCAPE '!'", [$pattern]))
            ->with([
                'user',
                'financeFiles' => $matchingFiles,
                'privateMediaFiles' => $matchingMediaFiles,
            ]);
        if ($sort === 'oldest') {
            $quoteQuery->orderBy('quote_date')->orderBy('id');
        } elseif (in_array($sort, ['number_asc', 'number_desc'], true)) {
            $quoteQuery->orderBy('quote_number', $sort === 'number_asc' ? 'asc' : 'desc')->orderBy('id', $sort === 'number_asc' ? 'asc' : 'desc');
        } else {
            $quoteQuery->orderByDesc('quote_date')->orderByDesc('id');
        }
        $quotes = in_array($financeType, ['invoice', 'expense'], true) ? collect() : $quoteQuery->limit(10)
            ->get()
            ->map(fn (Quote $quote): array => [
                'kind' => 'Quote',
                'number' => $quote->quote_number,
                'customer' => $quote->user?->getName() ?? 'No customer',
                'status' => $quote->statusLabel(),
                'match' => $this->financeMatchLabel($quote, $search),
                'url' => route('admin.quote.edit', $quote),
                'sort_at' => $quote->quote_date?->getTimestamp() ?? $quote->created_at?->getTimestamp() ?? 0,
            ]);

        $invoiceQuery = Invoice::query()
            ->where(fn ($matches) => $matches
                ->whereRaw("LOWER(purchase_order_number) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereHas('financeFiles', $matchingFiles)
                ->orWhereHas('privateMediaFiles', $matchingMediaFiles)
                ->orWhereHas('lines', $invoiceLineMatches))
            ->with([
                'user',
                'financeFiles' => $matchingFiles,
                'privateMediaFiles' => $matchingMediaFiles,
                'lines' => $invoiceLineMatches,
            ]);
        if ($sort === 'oldest') {
            $invoiceQuery->orderBy('issue_date')->orderBy('id');
        } elseif (in_array($sort, ['number_asc', 'number_desc'], true)) {
            $invoiceQuery->orderBy('invoice_number', $sort === 'number_asc' ? 'asc' : 'desc')->orderBy('id', $sort === 'number_asc' ? 'asc' : 'desc');
        } else {
            $invoiceQuery->orderByDesc('issue_date')->orderByDesc('id');
        }
        $invoices = in_array($financeType, ['quote', 'expense'], true) ? collect() : $invoiceQuery->limit(10)
            ->get()
            ->map(fn (Invoice $invoice): array => [
                'kind' => 'Invoice',
                'number' => $invoice->invoice_number,
                'customer' => $invoice->user?->getName() ?? 'No customer',
                'status' => $invoice->displayStatusLabel(),
                'match' => $this->financeMatchLabel($invoice, $search),
                'url' => route('admin.invoice.edit', $invoice),
                'sort_at' => $invoice->issue_date?->getTimestamp() ?? $invoice->created_at?->getTimestamp() ?? 0,
            ]);

        $expenseQuery = Expense::query()
            ->where(fn ($matches) => $matches
                ->whereRaw("LOWER(invoice_id) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(supplier) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(description) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(receipt_document_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(receipt_document_original_name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(receipt_document_text) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        if ($sort === 'oldest') {
            $expenseQuery->orderBy('paid_on')->orderBy('id');
        } elseif (in_array($sort, ['number_asc', 'number_desc'], true)) {
            $expenseQuery->orderBy('invoice_id', $sort === 'number_asc' ? 'asc' : 'desc')->orderBy('id', $sort === 'number_asc' ? 'asc' : 'desc');
        } else {
            $expenseQuery->orderByDesc('paid_on')->orderByDesc('id');
        }
        $expenses = in_array($financeType, ['quote', 'invoice'], true) ? collect() : $expenseQuery->limit(10)
            ->get()
            ->map(fn (Expense $expense): array => [
                'kind' => 'Expense',
                'number' => trim((string) $expense->invoice_id) !== '' ? $expense->invoice_id : 'Expense #'.$expense->id,
                'customer' => trim((string) $expense->supplier) !== '' ? $expense->supplier : 'No supplier',
                'status' => $expense->paid_on?->format('j M Y') ?? 'Date not set',
                'match' => $this->expenseMatchLabel($expense, $search),
                'url' => route('admin.expense.edit', $expense),
                'sort_at' => $expense->paid_on?->getTimestamp() ?? $expense->created_at?->getTimestamp() ?? 0,
            ]);

        $compare = match ($sort) {
            'oldest' => fn (array $left, array $right): int => $left['sort_at'] <=> $right['sort_at'],
            'number_asc' => fn (array $left, array $right): int => strnatcasecmp($left['number'], $right['number']),
            'number_desc' => fn (array $left, array $right): int => strnatcasecmp($right['number'], $left['number']),
            default => fn (array $left, array $right): int => $right['sort_at'] <=> $left['sort_at'],
        };

        return $quotes->concat($invoices)->concat($expenses)->sort($compare)->take(12)->values();
    }

    private function expenseMatchLabel(Expense $expense, string $search): string
    {
        $originalReceiptName = trim((string) $expense->receipt_document_original_name);
        if ($originalReceiptName !== '' && mb_stripos($originalReceiptName, $search) !== false) {
            return 'Original receipt filename: '.$originalReceiptName;
        }

        $receiptName = trim((string) $expense->receipt_document_name);
        if ($receiptName !== '' && mb_stripos($receiptName, $search) !== false) {
            return 'Receipt file: '.$receiptName;
        }

        if (mb_stripos((string) $expense->receipt_document_text, $search) !== false) {
            return 'Receipt contents';
        }

        if (mb_stripos((string) $expense->invoice_id, $search) !== false) {
            return 'Invoice ID: '.$expense->invoice_id;
        }

        if (mb_stripos((string) $expense->description, $search) !== false) {
            return 'Description: '.$expense->description;
        }

        return 'Supplier: '.$expense->supplier;
    }

    private function financeMatchLabel(Quote|Invoice $record, string $search): string
    {
        $financeFile = $record->financeFiles->first();
        $mediaFile = $record->privateMediaFiles->first();
        $filename = $financeFile !== null
            ? $financeFile->original_name
            : ($mediaFile !== null ? $mediaFile->name : null);

        if ($filename !== null) {
            return 'Attached file: '.$filename;
        }

        if ($record instanceof Invoice) {
            $line = $record->lines->first();
            if ($line !== null) {
                return 'Line item: '.(trim((string) $line->description) ?: trim((string) $line->notes) ?: 'details');
            }
        } else {
            foreach ($record->line_items as $line) {
                if (! is_array($line)) {
                    continue;
                }

                $description = trim((string) ($line['description'] ?? ''));
                $notes = trim((string) ($line['notes'] ?? ''));
                if (mb_stripos($description, $search) !== false) {
                    return 'Line item: '.$description;
                }
                if (mb_stripos($notes, $search) !== false) {
                    return 'Line item: '.($description !== '' ? $description : $notes);
                }
                if (mb_stripos(json_encode($line) ?: '', $search) !== false) {
                    return 'Line item: '.($description !== '' ? $description : 'details');
                }
            }
        }

        return $record->purchase_order_number
            ? 'Purchase order: '.$record->purchase_order_number
            : 'Line item details';
    }

    private function containsPattern(string $value): string
    {
        return '%'.strtr(mb_strtolower($value), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function searchWorkshops(Collection $searchWords): LengthAwarePaginator
    {
        $workshopQuery = Workshop::query()
            ->publiclyVisible()
            ->withCount([
                'tickets as active_tickets_count' => fn ($query) => $query->whereIn('status', Ticket::activePurchasedStatuses()),
            ]);

        if ($searchWords->isEmpty()) {
            return $workshopQuery
                ->whereRaw('1 = 0')
                ->pipe(fn ($query) => (new SiteListControls('search_workshops'))->reportQuery($query))->paginate(ListPageSize::resolve(6, 'workshop'), ['*'], 'workshop')
                ->onEachSide(1);
        }

        $workshopQuery->where(function ($query) use ($searchWords): void {
            foreach ($searchWords as $word) {
                $query->orWhere(function ($subQuery) use ($word): void {
                    $subQuery->where('title', 'like', '%'.$word.'%')
                        ->orWhere('content', 'like', '%'.$word.'%')
                        ->orWhereHas('location', function ($locationQuery) use ($word): void {
                            $locationQuery->where('name', 'like', '%'.$word.'%');
                        });
                });
            }
        });

        return $workshopQuery->orderBy('starts_at', 'desc')
            ->pipe(fn ($query) => (new SiteListControls('search_workshops'))->reportQuery($query))->paginate(ListPageSize::resolve(6, 'workshop'), ['*'], 'workshop')
            ->onEachSide(1);
    }

    private function searchProducts(Collection $searchWords): LengthAwarePaginator
    {
        $productQuery = Product::query()->sellable()
            ->active()
            ->with(['hero', 'categories', 'variants' => fn ($query) => $query->where('is_active', true)]);

        if ($searchWords->isEmpty()) {
            return $productQuery
                ->whereRaw('1 = 0')
                ->pipe(fn ($query) => (new SiteListControls('search_products'))->reportQuery($query))->paginate(ListPageSize::resolve(6, 'product'), ['*'], 'product')
                ->onEachSide(1);
        }

        $productQuery->where(function ($query) use ($searchWords): void {
            foreach ($searchWords as $word) {
                $query->orWhere(function ($subQuery) use ($word): void {
                    $subQuery->where('title', 'like', '%'.$word.'%')
                        ->orWhere('subtitle', 'like', '%'.$word.'%')
                        ->orWhere('category', 'like', '%'.$word.'%')
                        ->orWhere('short_description', 'like', '%'.$word.'%')
                        ->orWhere('description', 'like', '%'.$word.'%')
                        ->orWhere('search_terms', 'like', '%'.$word.'%')
                        ->orWhere('sku', 'like', '%'.$word.'%')
                        ->orWhereHas('categories', fn ($categoryQuery) => $categoryQuery
                            ->where('name', 'like', '%'.$word.'%')
                            ->orWhere('slug', 'like', '%'.$word.'%'))
                        ->orWhereHas('variants', function ($variantQuery) use ($word): void {
                            $variantQuery->where('is_active', true)->where(function ($variantSearch) use ($word): void {
                                $variantSearch->where('name', 'like', '%'.$word.'%')
                                    ->orWhere('sku', 'like', '%'.$word.'%');
                            });
                        });
                });
            }
        });

        return $productQuery->orderBy('title')
            ->pipe(fn ($query) => (new SiteListControls('search_products'))->reportQuery($query))->paginate(ListPageSize::resolve(6, 'product'), ['*'], 'product')
            ->onEachSide(1);
    }
}
