<?php

use App\Jobs\SendEmail;
use App\Mail\UpcomingWorkshops;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\Quote;
use App\Models\SponsorshipInvoiceRequest;
use App\Models\SponsorshipPayment;
use App\Models\Ticket;
use App\Services\DashboardSnapshot;
use App\Services\ExpenseImportBatchService;
use App\Services\FileBackupUploadService;
use App\Services\Finance\FinancePlanner;
use App\Services\NewsletterProductSelectionService;
use App\Services\NewsletterWorkshopSelectionService;
use App\Services\SponsorshipBillingScheduleService;
use App\Services\SponsorshipService;
use App\Services\WorkshopWelcomeService;
use App\Support\NewsletterSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

/**
 * The scheduler is run from a cronjob on the server every minute.
 * To access the cronjob, run `crontab -u www-data -e` and add the following line:
 * * * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
 */
Artisan::command('email:send', function () {
    if (! NewsletterSending::isEnabled()) {
        $this->info('Newsletter sending is disabled.');

        return;
    }

    $subjects = [
        '🚀 Your STEM Adventure Awaits!',
        '⚡ Spark Your STEM Skills in a Workshop',
        '🔬 Unleash Your Curiosity in a Workshop',
        '🧠 Boost Your Brain with STEM Workshops',
        '🌟 Become a STEM Star: Join Our Workshops',
        '🔧 Tinker, Create, Learn in a Workshop',
        '🎨 Where Science Meets Creativity',
        '🏆 Level Up Your STEM Skills',
        '🌈 Discover the STEM Spectrum',
        '🔮 Future Innovators: Workshops Unveiled',
    ];

    $subject = $subjects[array_rand($subjects)];
    $selector = app(NewsletterProductSelectionService::class);
    $storeSelection = $selector->selection();
    new UpcomingWorkshops('', storeSelection: $storeSelection);
    $storeSelection = $selector->selection();

    $subscribers = DB::table('email_subscriptions')
        ->whereNotNull('confirmed')
        ->get();

    foreach ($subscribers as $subscriber) {
        dispatch(new SendEmail($subscriber->email, new UpcomingWorkshops($subscriber->email, $subject, $storeSelection)))->onQueue('mail');
    }

    if ($subscribers->isNotEmpty()) {
        $draft = $selector->draft();
        $selector->clearLocks($draft);
        $selector->clearPresentation($draft);
        new UpcomingWorkshops('', storeSelection: $selector->selection());
    }
})->purpose('Send newsletter to confirmed subscribers')
    ->everyMinute()
    ->when(function (): bool {
        if (! NewsletterSending::isEnabled()) {
            return false;
        }

        $newsletterSchedule = app(NewsletterWorkshopSelectionService::class);
        $now = now();

        return $now->dayOfWeek === $newsletterSchedule->sendDay()
            && $now->format('H:i') === $newsletterSchedule->sendTime();
    })
    ->timezone((string) config('app.timezone', 'UTC'));

Artisan::command('cleanup', function () {

    // Clean up expired tokens
    DB::table('tokens')
        ->where('expires_at', '<', now())
        ->delete();

    // Published scheduled posts
    DB::table('posts')
        ->where('status', '!=', 'scheduled')
        ->where('published_at', '<', now())
        ->update(['status' => 'published']);

    // Close workshops
    DB::table('workshops')
        ->whereIn('status', ['open', 'full'])
        ->where('closes_at', '<', now())
        ->update(['status' => 'closed']);

    // Expire held workshop tickets older than 10 minutes.
    Ticket::query()
        ->where('status', Ticket::STATUS_HOLD)
        ->where('created_at', '<', now()->subMinutes(10))
        ->delete();

    SponsorshipInvoiceRequest::query()
        ->where('expires_at', '<', now())
        ->orderBy('id')
        ->limit(100)
        ->get()
        ->each(function (SponsorshipInvoiceRequest $invoiceRequest): void {
            $temporaryLogo = data_get($invoiceRequest->payload, 'details.recognition_logo_temp_path');
            if (is_string($temporaryLogo) && str_starts_with($temporaryLogo, 'sponsorship-assets/pending/')) {
                Storage::disk('local')->delete($temporaryLogo);
            }
            $invoiceRequest->delete();
        });

    app(ExpenseImportBatchService::class)->cleanupExpired();

})->purpose('Clean up expired data')->everyMinute();

Artisan::command('regenerate-thumbnails', function () {
    $media = Media::all();

    foreach ($media as $m) {
        $m->generateVariants(false);
    }
})->purpose('Regenerate thumbnails');

Artisan::command('invoices:mark-overdue', function () {
    $updated = Invoice::query()
        ->where('total_amount', '>', 0)
        ->whereDate('due_date', '<', today())
        ->whereIn('status', [
            Invoice::STATUS_ISSUED,
            Invoice::STATUS_SENT,
        ])
        ->update([
            'status' => Invoice::STATUS_OVERDUE,
        ]);

    SponsorshipPayment::query()
        ->where('status', SponsorshipPayment::STATUS_PENDING)
        ->whereHas('sponsorship', fn ($query) => $query->where('frequency', 'monthly')->where('billing_method', 'invoice'))
        ->whereHas('invoice', fn ($query) => $query->where('status', Invoice::STATUS_OVERDUE))
        ->with('invoice')
        ->get()
        ->each(fn ($payment) => app(SponsorshipService::class)->syncOverdueInvoice($payment->invoice));

    $this->info('Marked '.$updated.' invoice'.($updated === 1 ? '' : 's').' as overdue.');
})->purpose('Mark overdue invoices as overdue')
    ->hourly()
    ->withoutOverlapping();

Artisan::command('media:requeue-stuck {--minutes=15} {--limit=200} {--dry-run}', function () {
    $minutes = max(1, (int) $this->option('minutes'));
    $limit = max(1, (int) $this->option('limit'));
    $dryRun = (bool) $this->option('dry-run');

    $threshold = now()->subMinutes($minutes);

    $candidates = Media::query()
        ->whereIn('status', ['queued', 'processing'])
        ->where('updated_at', '<', $threshold)
        ->orderBy('updated_at')
        ->limit($limit)
        ->get();

    $checked = 0;
    $queued = 0;
    $ready = 0;
    $skipped = 0;

    foreach ($candidates as $media) {
        $checked++;

        $variantTypes = $media->getVariantTypes();
        if ($variantTypes === []) {
            $skipped++;

            continue;
        }

        $missing = false;
        foreach (array_keys($variantTypes) as $variantName) {
            if (! $media->hasVariant($variantName)) {
                $missing = true;
                break;
            }
        }

        if ($missing) {
            $queued++;
            if (! $dryRun) {
                $media->generateVariants(false);
            }

            continue;
        }

        $ready++;
        if (! $dryRun) {
            $media->status = 'ready';
            $media->save();
        }
    }

    $this->info('Checked: '.$checked);
    $this->info('Queued for regeneration: '.$queued);
    $this->info('Marked ready (already complete): '.$ready);
    $this->info('Skipped (unsupported type): '.$skipped);
    if ($dryRun) {
        $this->comment('Dry run mode: no records were modified.');
    }
})->purpose('Requeue stuck media variants and recover stale media statuses')
    ->everyTenMinutes()
    ->withoutOverlapping();

Schedule::command('website:release-update')
    ->dailyAt('03:30')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping(180)
    ->runInBackground();

Schedule::command('database:backup')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('files:backup --incremental --window=24h')
    ->dailyAt('01:15')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Schedule::command('files:backup --full')
    ->monthlyOn(1, '02:15')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Artisan::command('file-backups:cleanup-uploads', function () {
    app(FileBackupUploadService::class)->cleanupAbandonedUploads();
    $this->info('Expired file-backup upload staging has been cleaned up.');
})->purpose('Remove abandoned file-backup upload chunks')->hourly()->withoutOverlapping();

Schedule::command('store:orders:send-update-digests')
    ->dailyAt('20:00')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Schedule::command('store:products:send-low-stock-alerts')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('reminders:send-due')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('payments:send-pending-bank-transfer-reminders')
    ->dailyAt('08:00')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Schedule::command('invoices:process-scheduled')
    ->dailyAt('08:00')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Artisan::command('sponsorships:process-monthly', function () {
    $result = app(SponsorshipService::class)->processDueMonthlyPayments();
    $this->info('Monthly sponsorship billing actions processed: '.$result['processed'].'. Failed: '.$result['failed'].'. Skipped: '.$result['skipped'].'.');
})->purpose('Charge saved cards and send recurring sponsorship invoices');

Schedule::command('sponsorships:process-monthly')
    ->dailyAt('08:00')
    ->timezone(SponsorshipBillingScheduleService::TIMEZONE)
    ->withoutOverlapping();

Artisan::command('sponsorships:reconcile-pending', function () {
    $result = app(SponsorshipService::class)->reconcilePendingMonthlyPayments();
    $this->info('Pending monthly sponsorship payments reconciled: '.$result['processed'].'. Failed: '.$result['failed'].'. Still pending or skipped: '.$result['skipped'].'.');
})->purpose('Reconcile pending monthly sponsorship payments');

Schedule::command('sponsorships:reconcile-pending')
    ->everyFiveMinutes()
    ->timezone(SponsorshipBillingScheduleService::TIMEZONE)
    ->withoutOverlapping();

Schedule::command('payments:send-square-review-alerts')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('workplan:send-fortnightly')
    ->weeklyOn(0, '08:00')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Artisan::command('analytics:snapshot', function () {
    foreach (DashboardSnapshot::PERIODS as $period) {
        app(DashboardSnapshot::class)->refresh($period);
    }
    $this->info('Dashboard snapshots refreshed.');
})->purpose('Precompute administrator dashboard aggregates')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('queue:prune-failed --hours=168')->daily()->withoutOverlapping();

Schedule::command('media:scan-similar')
    ->dailyAt('02:30')
    ->timezone((string) config('app.timezone', 'UTC'))
    ->withoutOverlapping();

Artisan::command('finance:allocate', function () {
    $count = app(FinancePlanner::class)->automate();
    $this->info("Created {$count} workshop budgets; refreshed eligible invoice line allocations.");
})->purpose('Create and refresh opted-in workshop and invoice allocations using effective pricing versions')->hourly()->withoutOverlapping();

Artisan::command('quotes:expire', function () {
    Quote::expireOpenQuotes();
    $this->info('Expired quotes updated.');
})->purpose('Expire open quotes outside page rendering')->everyMinute()->withoutOverlapping();

Artisan::command('workshops:send-welcomes', function () {
    $count = app(WorkshopWelcomeService::class)->queueDue();
    $this->info("Queued {$count} workshop welcome emails.");
})->purpose('Queue due welcome emails and catch up late active bookings');

Schedule::command('workshops:send-welcomes')->everyMinute()->withoutOverlapping();

Schedule::command('workshops:send-interest-reminders')->everyMinute()->withoutOverlapping();
