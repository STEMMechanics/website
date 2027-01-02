<?php

namespace App\Http\Controllers;

use App\Models\MinecraftArchiveDownload;
use App\Models\SiteOption;
use App\Services\Finance\ProductCostAllocation;
use App\Services\NewsletterWorkshopSelectionService;
use App\Services\OnlineVisitors;
use App\Services\ProductRecipeService;
use App\Services\ServerMaintenanceService;
use App\Services\SiteListControls;
use App\Services\WebsiteReleaseService;
use App\Support\EndOfDaysCopy;
use App\Support\HomeHero;
use App\Support\ListPageSize;
use App\Support\MinecraftArchiveFiles;
use App\Support\NewsletterSending;
use App\Support\RequestMemo;
use App\Support\ShopShippingSettings;
use App\Support\SponsorshipVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SiteOptionController extends Controller
{
    public function index(Request $request): View
    {
        SiteOption::ensureDefaultOptionsExist();

        $query = SiteOption::query()->where('name', '!=', EndOfDaysCopy::OPTION);
        $query->where('name', 'not like', 'moderation.%');
        $query->where('name', 'not like', 'minecraft.rcon-%');
        $query->where('name', 'not like', 'minecraft.management-%');

        if ($request->filled('search')) {
            $search = $request->string('search')->trim()->value();
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', '%'.$search.'%')
                    ->orWhere('value', 'like', '%'.$search.'%');
            });
        }

        return view('admin.site-option.index', [
            'siteOptions' => $query->orderBy('name')->tap(fn ($listingQuery) => app(SiteListControls::class)->apply($listingQuery))->paginate(ListPageSize::resolve(25))->onEachSide(1),
        ]);
    }

    public function hero(): View
    {
        $hero = HomeHero::content();

        return view('admin.site-option.hero', ['hero' => $hero, 'heroImageUrl' => HomeHero::imageUrl($hero)]);
    }

    public function updateHero(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'hero_image' => ['nullable', 'string', 'max:255'],
            'caption' => ['nullable', 'string', 'max:200'],
            'eyebrow' => ['nullable', 'string', 'max:80'],
            'heading' => ['required', 'string', 'max:220'],
            'body' => ['nullable', 'string', 'max:2400'],
        ]);
        if (! empty($data['hero_image']) && ! HomeHero::publicImages()->whereKey($data['hero_image'])->exists()) {
            throw ValidationException::withMessages(['hero_image' => 'Choose a public image without password protection.']);
        }
        $hero = ['image' => $data['hero_image'] ?? ''];
        foreach (['caption', 'eyebrow', 'heading', 'body'] as $key) {
            $hero[$key] = $data[$key] ?? '';
        }
        SiteOption::updateOrCreate(['name' => HomeHero::OPTION], ['value' => json_encode($hero, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

        return redirect()->route('admin.site_option.hero')->with(['message' => 'Homepage settings updated.', 'message-title' => 'Changes saved', 'message-type' => 'success']);
    }

    public function endOfDays(MinecraftArchiveFiles $files): View
    {
        return view('admin.site-option.end-of-days', [
            'groups' => EndOfDaysCopy::groups(),
            'copy' => EndOfDaysCopy::content(),
            'archiveFolderReady' => $files->ready(),
            'unpublishedFiles' => $files->unpublished(),
            'publishedFiles' => MinecraftArchiveDownload::query()->oldest()->get()->map(fn (MinecraftArchiveDownload $archive): array => [
                'archive' => $archive,
                'available' => $files->publishedPath($archive) !== null,
            ]),
        ]);
    }

    public function updateEndOfDays(Request $request): RedirectResponse
    {
        $data = $request->validate(EndOfDaysCopy::rules());
        $copy = array_replace(EndOfDaysCopy::content(), array_map(fn ($value): string => (string) $value, $data));
        SiteOption::query()->updateOrCreate(
            ['name' => EndOfDaysCopy::OPTION],
            ['value' => json_encode($copy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );

        return redirect()->route('admin.site_option.end-of-days')->with([
            'message' => 'Farewell and archive text updated.',
            'message-title' => 'Changes saved',
            'message-type' => 'success',
        ]);
    }

    public function create(): View
    {
        return view('admin.site-option.edit');
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $this->validateRequest($request);
        if ($validated['name'] === NewsletterSending::ENABLED_OPTION || in_array($validated['name'], [
            'finance.fortnight-start',
            'finance.cash-buffer',
            'finance.owner-hourly-rate',
            'finance.document.multi-workshop-default-hours',
            'finance.document.multi-workshop-default-seats',
            'media.variant-quality',
            'media.editor-quality',
            'media.flyer-quality',
            'stemcraft.monthly-challenge.reminder-enabled',
            WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION,
            SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION,
        ], true)
            || str_starts_with($validated['name'], 'store.costing.')) {
            $validated['value'] = $this->validateValueRequest($request, $validated['name'])['value'];
        }
        if (SiteOption::isSecret((string) $validated['name']) && trim((string) ($validated['value'] ?? '')) !== '') {
            $validated['value'] = SiteOption::encryptSecretValue($validated['value']);
        }

        $siteOption = DB::transaction(function () use ($validated): SiteOption {
            $option = SiteOption::query()->create($validated);
            $this->refreshProductPricing($option->name);

            return $option;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'option' => $this->siteOptionPayload($siteOption),
            ]);
        }

        session()->flash('message', 'Site option has been created');
        session()->flash('message-title', 'Site option created');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.site_option.index');
    }

    public function edit(SiteOption $siteOption): View
    {
        return view('admin.site-option.edit', [
            'siteOption' => $siteOption,
        ]);
    }

    public function update(Request $request, SiteOption $siteOption): RedirectResponse|JsonResponse
    {
        $validated = $this->validateValueRequest($request, (string) $siteOption->name);

        if (! (SiteOption::isSecret((string) $siteOption->name) && trim((string) ($validated['value'] ?? '')) === '')) {
            $siteOption->value = SiteOption::isSecret((string) $siteOption->name)
                ? SiteOption::encryptSecretValue($validated['value'] ?? '')
                : ($validated['value'] ?? null);
        }

        DB::transaction(function () use ($siteOption): void {
            $siteOption->save();
            $this->refreshProductPricing($siteOption->name);
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'option' => $this->siteOptionPayload($siteOption),
            ]);
        }

        session()->flash('message', 'Site option has been updated');
        session()->flash('message-title', 'Site option updated');
        session()->flash('message-type', 'success');

        return redirect()->back();
    }

    public function destroy(Request $request, SiteOption $siteOption): RedirectResponse|JsonResponse
    {
        abort_if(SiteOption::hasDefault((string) $siteOption->name), 422, 'Built-in settings cannot be deleted. Use Restore default instead.');

        $siteOption->delete();

        session()->flash('message', 'Site option has been deleted');
        session()->flash('message-title', 'Site option deleted');
        session()->flash('message-type', 'success');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'redirect' => route('admin.site_option.index'),
            ]);
        }

        return redirect()->route('admin.site_option.index');
    }

    public function resetDefault(SiteOption $siteOption): RedirectResponse|JsonResponse
    {
        if (! SiteOption::hasDefault((string) $siteOption->name)) {
            abort(404);
        }

        $siteOption = DB::transaction(function () use ($siteOption): ?SiteOption {
            $option = SiteOption::resetToDefault((string) $siteOption->name);
            $this->refreshProductPricing((string) $siteOption->name);

            return $option;
        });

        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'option' => $siteOption ? $this->siteOptionPayload($siteOption) : null,
            ]);
        }

        session()->flash('message', 'Site option has been reset to its default value');
        session()->flash('message-title', 'Site option reset');
        session()->flash('message-type', 'success');

        return redirect()->back();
    }

    public function resetAllDefaults(): RedirectResponse|JsonResponse
    {
        DB::transaction(function (): void {
            SiteOption::resetAllToDefaults();
            $this->refreshProductPricing();
        });

        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Default site options were restored.',
            ]);
        }

        session()->flash('message', 'Default site options have been reset and any missing options were created');
        session()->flash('message-title', 'Defaults restored');
        session()->flash('message-type', 'success');

        return redirect()->route('admin.site_option.index');
    }

    public function refreshMaintenance(Request $request, ServerMaintenanceService $serverMaintenanceService): RedirectResponse|JsonResponse
    {
        abort_unless((bool) ($request->user()?->isAdmin() ?? false), 403);

        app(OnlineVisitors::class)->ensureDisruptionConfirmed($request->boolean('online_visitors_confirmed'));
        $result = $serverMaintenanceService->refreshCachesAndRestartQueue();

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 500);
        }

        session()->flash('message', $result['message']);
        session()->flash('message-title', $result['success'] ? 'Maintenance complete' : 'Maintenance failed');
        session()->flash('message-type', $result['success'] ? 'success' : 'danger');

        return redirect()->route('admin.site_option.index');
    }

    private function validateRequest(Request $request, ?SiteOption $siteOption = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:190',
                'regex:/^[a-z0-9._-]+$/',
                Rule::unique('site_options')->ignore($siteOption?->id),
            ],
            'value' => ['nullable', 'string'],
        ], [
            'name.regex' => 'Name may only contain lowercase letters, numbers, dots, hyphens, and underscores.',
        ]);
    }

    private function refreshProductPricing(?string $optionName = null): void
    {
        if ($optionName !== null && ! str_starts_with($optionName, 'store.costing.')) {
            return;
        }
        app(RequestMemo::class)->clear();
        if ($optionName === ProductCostAllocation::REMAINDER_OPTION) {
            return;
        }
        app(ProductRecipeService::class)->refreshPrices();
    }

    private function validateValueRequest(Request $request, string $optionName): array
    {
        $rules = [
            'value' => ['nullable', 'string'],
        ];

        if ($optionName === WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION) {
            $rules['value'] = ['nullable', 'string', 'max:4096', function ($attribute, $value, $fail): void {
                try {
                    WebsiteReleaseService::notificationAddresses($value);
                } catch (\InvalidArgumentException $exception) {
                    $fail($exception->getMessage());
                }
            }];
        }

        if ($optionName === 'finance.fortnight-start') {
            $rules['value'] = ['required', 'date_format:Y-m-d'];
        }
        if ($optionName === 'finance.cash-buffer') {
            $rules['value'] = ['required', 'numeric', 'min:0', 'max:10000000'];
        }

        if ($optionName === 'finance.owner-hourly-rate') {
            $rules['value'] = ['required', 'numeric', 'min:0', 'max:10000', 'decimal:0,2'];
        }
        if ($optionName === 'finance.document.multi-workshop-default-hours') {
            $rules['value'] = ['required', 'numeric', 'min:0.01', 'max:24', 'decimal:0,2'];
        }
        if ($optionName === 'finance.document.multi-workshop-default-seats') {
            $rules['value'] = ['required', 'integer', 'min:0', 'max:10000'];
        }
        if ($optionName === NewsletterSending::ENABLED_OPTION) {
            $rules['value'] = ['required', Rule::in(['0', '1'])];
        }
        if ($optionName === NewsletterWorkshopSelectionService::SEND_DAY_OPTION) {
            $rules['value'] = ['required', 'integer', 'min:0', 'max:6'];
        }
        if ($optionName === NewsletterWorkshopSelectionService::SEND_TIME_OPTION) {
            $rules['value'] = ['required', 'date_format:H:i'];
        }
        if (str_starts_with($optionName, 'store.costing.')) {
            $rules['value'] = ['required', 'numeric', 'min:0', 'max:10000', 'decimal:0,2'];
        }
        if ($optionName === 'store.costing.bulk-discount-percent') {
            $rules['value'] = ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'];
        }

        if ($optionName === 'tickets.hold-minutes') {
            $rules['value'] = ['required', 'integer', 'min:1', 'max:240'];
        }

        if ($optionName === 'media.upload.non-admin-max-bytes') {
            $rules['value'] = ['required', 'integer', 'min:1', 'max:1099511627776'];
        }

        if (in_array($optionName, [
            'media.variant-quality',
            'media.editor-quality',
            'media.flyer-quality',
        ], true)) {
            $rules['value'] = ['required', 'integer', 'min:1', 'max:100'];
        }

        if (in_array($optionName, [
            'backup.database.keep',
            'backup.files.keep',
            'backup.files.full.keep',
            'backup.files.incremental.keep',
        ], true)) {
            $rules['value'] = ['required', 'integer', 'min:1', 'max:10000'];
        }

        if (in_array($optionName, [
            'backup.remote.include-database',
            'backup.remote.include-files',
            'stemcraft.server-status.enabled',
            SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION,
        ], true)) {
            $rules['value'] = ['required', Rule::in(['0', '1'])];
        }

        if ($optionName === 'backup.remote.files-mode') {
            $rules['value'] = ['required', Rule::in(['full', 'incremental'])];
        }

        if ($optionName === 'backup.remote.file-sources') {
            $rules['value'] = ['required', 'json'];
        }

        if ($optionName === ShopShippingSettings::TRACKING_LINK_TEMPLATES_OPTION) {
            $rules['value'] = ['required', 'json'];
        }

        if ($optionName === 'store.shipping.max-satchel-weight-grams' || $optionName === 'shop.shipping.max-satchel-weight-grams') {
            $rules['value'] = ['required', 'integer', 'min:0', 'max:50000'];
        }

        if ($optionName === 'store.shipping.boxed-shipping-amount' || $optionName === 'shop.shipping.boxed-shipping-amount') {
            $rules['value'] = ['nullable', 'numeric', 'min:0', 'max:9999.99'];
        }

        if (in_array($optionName, [
            'moderation.content-filter.min-all-caps-letters',
            'moderation.content-filter.max-repeated-character-run',
            'moderation.content-filter.max-repeated-word-run',
        ], true)) {
            $rules['value'] = ['required', 'integer', 'min:1', 'max:100'];
        }

        if (in_array($optionName, [
            'moderation.content-filter.enabled',
            'moderation.content-filter.block-all-caps',
        ], true)) {
            $rules['value'] = ['required', Rule::in(['0', '1'])];
        }

        if ($optionName === 'stemcraft.server-status.endpoint-url') {
            $rules['value'] = ['nullable', 'url', 'max:2048'];
        }

        if ($optionName === 'stemcraft.server-status.api-key') {
            $rules['value'] = ['nullable', 'string', 'max:2048'];
        }

        if ($optionName === 'stemcraft.server-status.server-address') {
            $rules['value'] = ['nullable', 'string', 'max:255'];
        }

        if (in_array($optionName, [
            'stemcraft.server-status.cache-seconds',
            'stemcraft.server-status.timeout-seconds',
        ], true)) {
            $rules['value'] = ['required', 'integer', 'min:1', 'max:3600'];
        }

        if ($optionName === 'stemcraft.server-status.maintenance-message') {
            $rules['value'] = ['nullable', 'string', 'max:500'];
        }

        if (str_starts_with($optionName, 'stemcraft.monthly-challenge.')
            || str_starts_with($optionName, 'stemcraft.community-builds.')) {
            $rules['value'] = ['nullable', 'string', 'max:2048'];
        }

        if ($optionName === 'stemcraft.monthly-challenge.reminder-enabled') {
            $rules['value'] = ['required', Rule::in(['0', '1'])];
        }

        if ($optionName === ProductCostAllocation::REMAINDER_OPTION) {
            $rules['value'] = ['required', 'string', 'max:10000'];
            $data = $request->validate($rules);
            $data['value'] = json_encode((object) app(ProductCostAllocation::class)->parseRemainder($data['value'], 'value'));

            return $data;
        }

        return $request->validate($rules);
    }

    private function siteOptionPayload(SiteOption $siteOption): array
    {
        $name = (string) $siteOption->name;
        $isSecret = SiteOption::isSecret($name);
        $value = (string) ($siteOption->value ?? '');

        return [
            'id' => (int) $siteOption->id,
            'name' => $name,
            'value' => $isSecret ? '' : $value,
            'has_value' => $value !== '',
            'is_secret' => $isSecret,
            'has_default' => SiteOption::hasDefault($name),
            'input_type' => SiteOption::inputType($name),
        ];
    }
}
