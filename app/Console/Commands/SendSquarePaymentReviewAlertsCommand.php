<?php

namespace App\Console\Commands;

use App\Jobs\SendEmail;
use App\Mail\SquarePaymentNeedsReview;
use App\Models\Payment;
use App\Services\AdminRecipientService;
use App\Services\SquarePaymentReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendSquarePaymentReviewAlertsCommand extends Command
{
    protected $signature = 'payments:send-square-review-alerts';

    protected $description = 'Queue a one-time admin email for each completed Square EFTPOS payment needing allocation';

    public function handle(SquarePaymentReview $review, AdminRecipientService $admins): int
    {
        $recipients = $admins->emails(dashboardOnly: true);
        if ($recipients === []) {
            return self::SUCCESS;
        }

        $review->query()->whereNull('square_review_alert_queued_at')->select('payments.id')
            ->eachById(function (Payment $candidate) use ($review, $recipients): void {
                DB::transaction(function () use ($candidate, $review, $recipients): void {
                    $payment = $review->query()->whereKey($candidate->getKey())
                        ->whereNull('square_review_alert_queued_at')->lockForUpdate()->first();

                    if ($payment === null) {
                        return;
                    }

                    // With the site's database queue, the queued mail and marker commit together.
                    foreach ($recipients as $email) {
                        SendEmail::dispatch($email, new SquarePaymentNeedsReview((string) $payment->getKey()));
                    }

                    $payment->forceFill(['square_review_alert_queued_at' => now()])->saveQuietly();
                });
            });

        return self::SUCCESS;
    }
}
