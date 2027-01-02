<?php

namespace App\Models;

use App\Services\AnalyticsIpFilter;
use App\Services\ExternalBackupService;
use App\Services\WebsiteReleaseService;
use App\Support\EndOfDays;
use App\Support\HomeHero;
use App\Support\NewsletterSending;
use App\Support\RequestMemo;
use App\Support\SponsorshipVisibility;
use App\Support\StemcraftFaqs;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\HtmlString;

class SiteOption extends Model
{
    use HasFactory;

    /**
     * @return array<string, array{value: string, description: string, input_type?: string, min?: string, max?: string, step?: string}>
     */
    public static function defaultDefinitions(): array
    {
        return [
            'finance.fortnight-start' => [
                'value' => '2026-07-06',
                'description' => 'First day of a pay fortnight. Timesheet periods run for 14 days from this date.',
                'input_type' => 'date',
            ],
            'finance.owner-hourly-rate' => [
                'value' => '40.00',
                'description' => 'Owner remuneration per hour for new timesheet entries, in dollars. Existing entries retain their saved rate. Does not change allocation planner rates.',
                'input_type' => 'number',
            ],
            'finance.cash-buffer' => [
                'value' => '0.00',
                'description' => 'Minimum business cash buffer in dollars. Retained when calculating available drawings, after GST, protected cost-centre funds and pending drawings. Set 0 for no extra buffer.',
                'input_type' => 'number',
            ],
            'finance.document.multi-workshop-default-hours' => [
                'value' => '1',
                'description' => 'Default hours for each new row in a multi-workshop quote or invoice. Changing this does not alter rows already entered.',
                'input_type' => 'number',
                'min' => '0.01',
                'max' => '24',
                'step' => '0.01',
            ],
            'finance.document.multi-workshop-default-seats' => [
                'value' => '10',
                'description' => 'Default seats for each new row in a multi-workshop quote or invoice. Changing this does not alter rows already entered.',
                'input_type' => 'number',
                'min' => '0',
                'max' => '10000',
                'step' => '1',
            ],
            HomeHero::OPTION => [
                'value' => json_encode(HomeHero::defaults(), JSON_UNESCAPED_SLASHES),
                'description' => 'Homepage hero image and text. Use Homepage settings for a live preview.',
            ],
            EndOfDays::OPTION => [
                'value' => '0',
                'description' => 'End-of-days mode: show the farewell and Minecraft archive, restrict sign-ins to administrators, and pause newsletters. Existing payment and fulfilment links and webhooks continue to work.',
                'input_type' => 'boolean',
            ],
            'deployment.auto-update' => [
                'value' => '0',
                'description' => 'Automatically install new published website releases during the overnight maintenance window when no visitors are online. A verified database backup is required. Administrators receive the version change and release notes after a successful update.',
                'input_type' => 'boolean',
            ],
            WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION => [
                'value' => '',
                'description' => 'Optional release update email recipients. Separate email addresses with commas, spaces or new lines. Leave blank to notify all administrators. Only these addresses receive release emails when set.',
            ],
            'app.notice' => [
                'value' => '',
                'description' => 'Optional notice bar shown across the site.',
            ],
            NewsletterSending::ENABLED_OPTION => [
                'value' => '1',
                'description' => 'Allow scheduled, manual and test newsletters. Turning this off also skips queued newsletters but does not affect receipts, booking emails or subscriptions.',
                'input_type' => 'boolean',
            ],
            'newsletter.send-day' => [
                'value' => '3',
                'description' => 'Day of the week for the newsletter. Use 0 for Sunday through 6 for Saturday.',
                'input_type' => 'number',
            ],
            'newsletter.send-time' => [
                'value' => '16:00',
                'description' => 'Local application time when the newsletter is sent, in 24-hour HH:MM format.',
                'input_type' => 'time',
            ],
            AnalyticsIpFilter::OPTION => [
                'value' => '125.63.25.220',
                'description' => 'Exact IPv4 or IPv6 addresses excluded from online visitors and analytics. Defaults to 125.63.25.220. Separate addresses with spaces, commas, or new lines.',
            ],
            'media.upload.non-admin-max-bytes' => [
                'value' => (string) (25 * 1024 * 1024),
                'description' => 'Maximum upload size in bytes for non-admin media uploads. Admin accounts are not limited by this site option.',
                'input_type' => 'number',
            ],
            'media.variant-quality' => [
                'value' => '75',
                'description' => 'WebP quality used for generated media variants such as thumbnails and scaled images. Higher values preserve more detail but use more storage.',
                'input_type' => 'number',
            ],
            'media.editor-quality' => [
                'value' => '90',
                'description' => 'Image quality used when saving a rotated or cropped uploaded image before its media variants are generated.',
                'input_type' => 'number',
            ],
            'media.flyer-quality' => [
                'value' => '84',
                'description' => 'JPEG quality used for workshop promotional flyer images embedded in generated PDFs.',
                'input_type' => 'number',
            ],
            'backup.database.keep' => [
                'value' => '168',
                'description' => 'Number of database backup files to retain when database:backup runs without an explicit --keep value.',
                'input_type' => 'number',
            ],
            'backup.files.full.keep' => [
                'value' => '12',
                'description' => 'Number of full file backup runs to retain when files:backup --full runs without an explicit --keep value.',
                'input_type' => 'number',
            ],
            'backup.files.incremental.keep' => [
                'value' => '35',
                'description' => 'Number of incremental file backup runs to retain when files:backup --incremental runs without an explicit --keep value.',
                'input_type' => 'number',
            ],
            'backup.files.keep' => [
                'value' => '35',
                'description' => 'Legacy fallback retention used if the full or incremental file backup keep counts are not set.',
                'input_type' => 'number',
            ],
            'backup.remote.disk' => [
                'value' => '',
                'description' => 'Laravel filesystem disk used for offsite backups, for example an SFTP or S3 disk configured in config/filesystems.php.',
            ],
            'backup.remote.path' => [
                'value' => 'offsite-backups',
                'description' => 'Base folder on the remote backup disk where backup runs and manifests are written.',
            ],
            'backup.remote.include-database' => [
                'value' => '1',
                'description' => 'Whether offsite backups should include a full compressed database dump.',
                'input_type' => 'boolean',
            ],
            'backup.remote.include-files' => [
                'value' => '1',
                'description' => 'Whether offsite backups should include configured file sources.',
                'input_type' => 'boolean',
            ],
            'backup.remote.files-mode' => [
                'value' => 'incremental',
                'description' => 'File backup mode for offsite backups. Use full to upload every selected file each run, or incremental to upload only changed/new files while still taking a full database backup.',
            ],
            'backup.remote.file-sources' => [
                'value' => json_encode(ExternalBackupService::defaultFileSources(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]',
                'description' => 'JSON array of file sources for offsite backups. Each item should define key, disk, path, and label.',
            ],
            'document.business-info' => [
                'value' => "STEMMechanics\n63 Dalton Street\nWestcourt, QLD, 4870\nABN 15 772 281 735\n\n0400 130 190\nhello@stemmechanics.com.au\nstemmechanics.com.au",
                'description' => 'Business contact block shown on PDF documents.',
            ],
            SponsorshipVisibility::HIDE_PUBLIC_PAGES_OPTION => [
                'value' => '0',
                'description' => 'Hide public sponsorship pages, checkout and footer links. Existing sponsors can still manage their sponsorships and invoices. This does not stop recurring payments.',
                'input_type' => 'boolean',
            ],
            'sponsorship.tax.gst-free-exports-enabled' => [
                'value' => '1',
                'description' => 'Allow sponsorship payments declared as non-resident and outside Australia to use GST-free export rules.',
                'input_type' => 'boolean',
            ],
            'sponsorship.invoice.recipient-details-threshold' => [
                'value' => '1000',
                'description' => 'Payment total above which sponsorship checkout requires recipient billing address details for the local invoice.',
                'input_type' => 'number',
            ],
            'document.footer.payment' => [
                'value' => 'We accept cash, bank transfer and credit cards (Over the phone payments attract a 2.5% fee).',
                'description' => 'Footer payment text for invoice, quote, and tax adjustment PDFs.',
            ],
            'document.footer.terms' => [
                'value' => 'Payment terms are strictly 28 days from the invoice date. Long-term scheduled deliveries will be invoiced quarterly.',
                'description' => 'Fallback terms for PDF documents. Add document.footer.terms.invoice, document.footer.terms.quote, or document.footer.terms.adjustment to override a document type. A blank override hides its Terms section.',
            ],
            'document.footer.travel' => [
                'value' => 'Travel generally includes the first 30 minutes at no charge, with additional travel charged at {travel_rate_ex_gst} (ex GST) per 15 minutes, unless otherwise agreed.',
                'description' => 'Footer travel text for invoice, quote, and tax adjustment PDFs. Use {travel_rate_ex_gst} for the saved travel rate per 15 minutes, including the dollar sign. Mixed or unavailable rates show “Travel charges are as itemised or otherwise agreed.”',
            ],
            'document.footer.questions' => [
                'value' => 'If you have any questions about this {document}, please feel free to contact us.',
                'description' => 'Footer questions text for invoice, quote, and tax adjustment PDFs. Use {document} to insert the current document type.',
            ],
            'document.footer.bank-reference' => [
                'value' => 'Please include the invoice number as the payment description.',
                'description' => 'Bank-reference note shown in PDF document footers.',
            ],
            'checkout.bank-transfer-notice' => [
                'value' => 'Bank transfer details will be shown on the next screen.',
                'description' => 'Shown on ticket checkout when Bank Transfer is selected.',
            ],
            'checkout.pay-at-door-notice' => [
                'value' => 'EFTPOS and cash are available at the venue. Please bring correct change if paying by cash.',
                'description' => 'Shown on ticket checkout when Pay at Door is selected.',
            ],
            'store.shipping.satchels' => [
                'value' => json_encode(config('store.shipping.satchels', []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]',
                'description' => 'JSON list of satchel options used by the store shipping calculator. Prefer editing this from the Store Settings admin page.',
            ],
            'store.shipping.max-satchel-weight-grams' => [
                'value' => (string) config('store.shipping.max_satchel_weight_grams', 5000),
                'description' => 'Maximum known packed weight allowed in a satchel before the cart is split into another parcel.',
                'input_type' => 'number',
            ],
            'store.shipping.boxed-shipping-label' => [
                'value' => (string) config('store.shipping.boxed_shipping.label', 'Boxed shipping required'),
                'description' => 'Label shown when an order must ship in a box instead of satchels.',
            ],
            'store.shipping.boxed-shipping-message' => [
                'value' => (string) config('store.shipping.boxed_shipping.message', 'This order cannot be packed into satchels and needs boxed shipping.'),
                'description' => 'Message shown when boxed shipping is required.',
            ],
            'store.shipping.boxed-shipping-amount' => [
                'value' => config('store.shipping.boxed_shipping.amount') !== null ? (string) config('store.shipping.boxed_shipping.amount') : '',
                'description' => 'Optional boxed shipping charge. Leave blank to require a manual quote.',
                'input_type' => 'number',
            ],
            'store.shipping.processing-pause-until' => [
                'value' => '',
                'description' => 'Optional date that pauses shipping processing while the store is away. Orders can still be placed and will be processed from this date onward.',
                'input_type' => 'date',
            ],
            'store.shipping.sidebar-notice' => [
                'value' => '',
                'description' => 'Optional plain-text notice below the store categories. For example: Flat rate shipping $12.95. Free on orders $150 and over. Leave blank to hide. Also editable in Store Settings.',
            ],
            'store.shipping.sidebar-notice-image' => [
                'value' => '',
                'description' => 'Optional media image shown instead of the store sidebar notice text. Select a public image without password protection in Store Settings. Clear to show the text notice.',
                'input_type' => 'media',
            ],
            'store.shipping.sidebar-notice-image-alt' => [
                'value' => '',
                'description' => 'Text alternative for the sidebar notice image. Include any shipping prices or thresholds shown in the image.',
            ],
            'store.shipping.sidebar-notice-divider' => [
                'value' => '1',
                'description' => 'Show a divider above the store sidebar notice or image.',
                'input_type' => 'boolean',
            ],
            'store.shipping.request-quote-sort-order' => [
                'value' => '2',
                'description' => 'Sort order of the system Request Quote checkout option.',
                'input_type' => 'number',
            ],
            'store.shipping.tracking-link-templates' => [
                'value' => '{}',
                'description' => 'JSON object of courier-name keys to tracking URL templates. Use {tracking} as the placeholder for the parcel number.',
            ],
            'store.costing.markup-percent' => ['value' => '30', 'description' => 'Default markup percentage for suggested Store Item prices. Products can override it. Automatic pricing is enabled per product.', 'input_type' => 'number'],
            'store.costing.bulk-discount-percent' => ['value' => (string) config('product-costing.bulk_discount_percent', 20), 'description' => 'Default bulk discount percentage for larger selling packs, relative to the smallest active pack. Products and individual variants can override it. Cost-based minimum prices still apply.', 'input_type' => 'number'],
            'store.costing.remainder-allocation' => ['value' => '{}', 'description' => 'Default allocation of store funds remaining after purchase costs, operational allowance and owner remuneration. Products can override it. Unassigned funds remain available business cash.'],
            'store.costing.item-operational' => ['value' => '0.50', 'description' => 'Default operational allowance per Store Item, excluding GST.', 'input_type' => 'number'],
            'store.costing.kit-operational' => ['value' => '1.00', 'description' => 'Default operational allowance per kit, excluding GST.', 'input_type' => 'number'],
            'store.costing.item-time' => ['value' => '3.50', 'description' => 'Default time allowance per Store Item, excluding GST.', 'input_type' => 'number'],
            'store.costing.workshop-material-budget' => ['value' => '3.50', 'description' => 'Workshop planning allowance for materials per participant, excluding GST.', 'input_type' => 'number'],
            'store.public-enabled' => [
                'value' => '1',
                'description' => 'Master switch for the public store storefront, cart, and checkout. Existing order links still work when disabled.',
                'input_type' => 'boolean',
            ],
            'store.order.ready-for-pickup-message' => [
                'value' => 'To arrange a suitable collection time, please contact James on 0400 130 190.',
                'description' => 'Customer-facing sentence added to order update emails when an order becomes ready for pickup.',
            ],
            'payments.bank-account-name' => [
                'value' => 'STEMMechanics',
                'description' => 'Bank account name shown for bank transfer payments.',
            ],
            'payments.bank-bsb' => [
                'value' => '062-692',
                'description' => 'Bank BSB shown for bank transfer payments.',
            ],
            'payments.bank-account-number' => [
                'value' => '732-6629',
                'description' => 'Bank account number shown for bank transfer payments.',
            ],
            'tickets.hold-minutes' => [
                'value' => '10',
                'description' => 'Number of minutes ticket checkout holds remain reserved before expiring. Workshops with optional equipment use 20 minutes.',
                'input_type' => 'number',
            ],
            'workshops.school-holidays' => [
                'value' => '',
                'description' => 'School holiday dates shaded on workshop calendars. Enter one date or date range per line, for example 2026-06-27 to 2026-07-12.',
            ],
            'workshops.school-holidays-label' => [
                'value' => 'School holidays',
                'description' => 'Label shown in the workshop calendar key for shaded school holiday dates.',
            ],
            'workshops.public-holidays' => [
                'value' => '',
                'description' => 'Public holidays relevant to your workshops. Enter one date per line, optionally followed by a label separated by |, for example 2026-12-25 | Christmas Day.',
            ],
            'stemcraft.server-status.enabled' => [
                'value' => '0',
                'description' => 'Enable the read-only STEMCraft server status card and internal status endpoint.',
                'input_type' => 'boolean',
            ],
            'stemcraft.server-status.endpoint-url' => [
                'value' => '',
                'description' => 'Server-side endpoint used to fetch basic STEMCraft server status JSON.',
            ],
            'stemcraft.server-status.api-key' => [
                'value' => '',
                'description' => 'Secret API key sent server-side when requesting STEMCraft server status. This value is masked in the admin interface.',
                'input_type' => 'secret',
            ],
            'stemcraft.server-status.server-address' => [
                'value' => 'play.stemcraft.com.au',
                'description' => 'Public server address shown to STEMCraft participants.',
            ],
            'stemcraft.server-status.cache-seconds' => [
                'value' => '60',
                'description' => 'Number of seconds to cache a successful STEMCraft server status response.',
                'input_type' => 'number',
            ],
            'stemcraft.server-status.timeout-seconds' => [
                'value' => '3',
                'description' => 'Number of seconds before the STEMCraft server status request times out.',
                'input_type' => 'number',
            ],
            'stemcraft.server-status.maintenance-message' => [
                'value' => '',
                'description' => 'Optional public maintenance message shown on the STEMCraft server status card.',
            ],
            'stemcraft.monthly-challenge.reminder-enabled' => [
                'value' => '1',
                'description' => 'Show the monthly STEMCraft challenge update reminder on the admin dashboard.',
                'input_type' => 'boolean',
            ],
            'stemcraft.monthly-challenge.title' => [
                'value' => 'Build your dream treehouse',
                'description' => 'Heading shown in the monthly STEMCraft challenge section.',
            ],
            'stemcraft.monthly-challenge.description' => [
                'value' => 'Create a treehouse with at least two levels and use redstone to add one moving or interactive feature.',
                'description' => 'Main copy shown in the monthly STEMCraft challenge section. Supports basic Markdown.',
            ],
            'stemcraft.monthly-challenge.prompt' => [
                'value' => 'Think about access, storage, lighting and what would make your treehouse unique.',
                'description' => 'Short prompt shown in the monthly STEMCraft challenge callout. Supports basic Markdown.',
            ],
            'stemcraft.monthly-challenge.image' => [
                'value' => '/stemcraft-technical-build.webp',
                'description' => 'Image shown beside the monthly STEMCraft challenge. Select uploaded media or use a public path/URL.',
                'input_type' => 'media',
            ],
            'stemcraft.monthly-challenge.image-alt' => [
                'value' => 'A STEMCraft build showing a creative engineering challenge',
                'description' => 'Accessible alt text for the monthly challenge image.',
            ],
            'stemcraft.community-builds.1.title' => [
                'value' => 'Castle Build',
                'description' => 'Title for the first STEMCraft community build card.',
            ],
            'stemcraft.community-builds.1.description' => [
                'value' => 'A detailed medieval castle designed with towers, bridges and spaces to explore.',
                'description' => 'Description for the first STEMCraft community build card.',
            ],
            'stemcraft.community-builds.1.image' => [
                'value' => '/stemcraft-calm-build.webp',
                'description' => 'Image for the first STEMCraft community build card. Select uploaded media or use a public path/URL.',
                'input_type' => 'media',
            ],
            'stemcraft.community-builds.1.image-alt' => [
                'value' => 'A detailed castle-style build in STEMCraft',
                'description' => 'Accessible alt text for the first STEMCraft community build image.',
            ],
            'stemcraft.community-builds.2.title' => [
                'value' => 'Creative City',
                'description' => 'Title for the second STEMCraft community build card.',
            ],
            'stemcraft.community-builds.2.description' => [
                'value' => 'A growing shared city filled with streets, homes, public spaces and imaginative details.',
                'description' => 'Description for the second STEMCraft community build card.',
            ],
            'stemcraft.community-builds.2.image' => [
                'value' => '/community-minecraft.webp',
                'description' => 'Image for the second STEMCraft community build card. Select uploaded media or use a public path/URL.',
                'input_type' => 'media',
            ],
            'stemcraft.community-builds.2.image-alt' => [
                'value' => 'A creative city build made by STEMCraft participants',
                'description' => 'Accessible alt text for the second STEMCraft community build image.',
            ],
            'stemcraft.community-builds.3.title' => [
                'value' => 'Working Machine',
                'description' => 'Title for the third STEMCraft community build card.',
            ],
            'stemcraft.community-builds.3.description' => [
                'value' => 'A redstone-powered creation that combines engineering, experimentation and problem-solving.',
                'description' => 'Description for the third STEMCraft community build card.',
            ],
            'stemcraft.community-builds.3.image' => [
                'value' => '/stemcraft-workshop-map.webp',
                'description' => 'Image for the third STEMCraft community build card. Select uploaded media or use a public path/URL.',
                'input_type' => 'media',
            ],
            'stemcraft.community-builds.3.image-alt' => [
                'value' => 'A working STEMCraft mechanism and build area',
                'description' => 'Accessible alt text for the third STEMCraft community build image.',
            ],
            StemcraftFaqs::OPTION => [
                'value' => StemcraftFaqs::defaultJson(),
                'description' => 'Ordered STEMCraft FAQ items. Managed through the dedicated STEMCraft Content admin screen.',
            ],
            'moderation.content-filter.enabled' => [
                'value' => '1',
                'description' => 'Master switch for configurable content filtering.',
                'input_type' => 'boolean',
            ],
            'moderation.content-filter.custom-patterns' => [
                'value' => '',
                'description' => 'One regex pattern per line, applied after the profanity package. Patterns are wrapped as case-insensitive Unicode regexes.',
            ],
            'moderation.content-filter.exception-words' => [
                'value' => '',
                'description' => 'One word or phrase per line that should be treated as a false positive by Blasp and allowed through the profanity filter. Matching checks both the captured text and Blasp’s resolved word.',
            ],
            'moderation.content-filter.minimum-severity' => [
                'value' => 'mild',
                'description' => 'Lowest Blasp severity that should be blocked. Mild matches the current “block all detected profanity” behaviour.',
            ],
            'moderation.content-filter.profanity-mask-character' => [
                'value' => '*',
                'description' => 'Single character used when profane Minecraft messages can be masked instead of fully hidden.',
            ],
            'moderation.content-filter.blocked-message-placeholder' => [
                'value' => '[Message blocked by moderation filter]',
                'description' => 'Placeholder shown on Minecraft messaging views when a blocked message has no filtered version available.',
            ],
            'moderation.content-filter.block-all-caps' => [
                'value' => '1',
                'description' => 'Block content that appears to be written entirely in capital letters above the minimum length.',
                'input_type' => 'boolean',
            ],
            'moderation.content-filter.min-all-caps-letters' => [
                'value' => '12',
                'description' => 'Minimum number of letters before an all-caps message is blocked.',
                'input_type' => 'number',
            ],
            'moderation.content-filter.max-repeated-character-run' => [
                'value' => '6',
                'description' => 'Maximum allowed run of the same letter or number before content is blocked.',
                'input_type' => 'number',
            ],
            'moderation.content-filter.max-repeated-word-run' => [
                'value' => '4',
                'description' => 'Maximum allowed run of the same repeated word before content is blocked.',
                'input_type' => 'number',
            ],
        ];
    }

    public static function hasDefault(string $name): bool
    {
        return array_key_exists($name, static::defaultDefinitions());
    }

    public static function defaultValue(string $name): ?string
    {
        return static::defaultDefinitions()[$name]['value'] ?? null;
    }

    public static function defaultDescription(string $name): ?string
    {
        return static::defaultDefinitions()[$name]['description'] ?? null;
    }

    public static function inputType(string $name): string
    {
        return static::defaultDefinitions()[$name]['input_type'] ?? 'textarea';
    }

    /** @return array{min?: string, max?: string, step?: string} */
    public static function inputConstraints(string $name): array
    {
        $definition = static::defaultDefinitions()[$name] ?? [];

        return array_filter([
            'min' => isset($definition['min']) ? (string) $definition['min'] : null,
            'max' => isset($definition['max']) ? (string) $definition['max'] : null,
            'step' => isset($definition['step']) ? (string) $definition['step'] : null,
        ], fn (?string $value): bool => $value !== null);
    }

    public static function isSecret(string $name): bool
    {
        return static::inputType($name) === 'secret';
    }

    public static function encryptSecretValue(?string $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? '' : Crypt::encryptString($value);
    }

    public static function decryptSecretValue(?string $value): string
    {
        $value = (string) ($value ?? '');
        if ($value === '') {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    public static function resetToDefault(string $name): ?self
    {
        if (! static::hasDefault($name)) {
            return null;
        }

        return tap(static::query()->firstOrNew(['name' => $name]), function (self $option) use ($name): void {
            $option->value = (string) static::defaultValue($name);
            $option->save();
        });
    }

    public static function ensureDefaultOptionsExist(): void
    {
        foreach (static::defaultDefinitions() as $name => $definition) {
            static::query()->firstOrCreate(
                ['name' => $name],
                ['value' => (string) $definition['value']],
            );
        }
    }

    public static function resetAllToDefaults(): void
    {
        static::query()->delete();

        foreach (static::defaultDefinitions() as $name => $definition) {
            static::query()->create(
                [
                    'name' => $name,
                    'value' => (string) $definition['value'],
                ]
            );
        }
    }

    protected $fillable = [
        'name',
        'value',
    ];

    public function getValueToHtmlAttribute(): HtmlString
    {
        return new HtmlString(nl2br(e((string) ($this->value ?? ''))));
    }

    public static function value(string $name, ?string $default = null): ?string
    {
        $value = app(RequestMemo::class)->remember('site-option:'.$name, fn () => static::query()
            ->where('name', $name)
            ->value('value'));

        return $value ?? $default;
    }

    public static function secretValue(string $name, ?string $default = null): ?string
    {
        $value = static::value($name, $default);

        return static::decryptSecretValue($value);
    }

    public static function valueToHtml(string $name, ?string $default = null): HtmlString
    {
        return new HtmlString(nl2br(e((string) static::value($name, $default))));
    }

    public static function mediaUrl(string $name, ?string $default = null, string $variant = 'md'): string
    {
        $value = trim((string) (static::value($name, static::defaultValue($name) ?? $default) ?? $default ?? ''));
        if ($value === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }

        if (str_starts_with($value, '/')) {
            return asset(ltrim($value, '/'));
        }

        $media = Media::query()->find($value);
        if ($media instanceof Media) {
            return $media->url($variant);
        }

        return asset(ltrim($value, '/'));
    }

    public static function booleanValue(string $name, bool $default = false): bool
    {
        $fallback = $default ? '1' : '0';
        $raw = trim((string) (static::value($name, static::defaultValue($name) ?? $fallback) ?? $fallback));

        return in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);
    }

    public static function intValue(string $name, int $default = 0): int
    {
        $raw = trim((string) (static::value($name, static::defaultValue($name) ?? (string) $default) ?? $default));

        return is_numeric($raw) ? (int) $raw : $default;
    }
}
