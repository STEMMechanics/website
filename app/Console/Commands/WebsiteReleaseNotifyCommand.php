<?php

namespace App\Console\Commands;

use App\Jobs\SendEmail;
use App\Mail\WebsiteReleaseUpdated;
use App\Models\SiteOption;
use App\Services\AdminRecipientService;
use App\Services\WebsiteReleaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class WebsiteReleaseNotifyCommand extends Command
{
    protected $signature = 'website:release-notify {from} {to} {commit}';

    protected $description = 'Notify administrators after a successful pinned release deployment.';

    public function handle(AdminRecipientService $admins, WebsiteReleaseService $releases): int
    {
        $from = (string) $this->argument('from');
        $to = (string) $this->argument('to');
        $commit = (string) $this->argument('commit');
        if ((! WebsiteReleaseService::stableVersion($from) && preg_match('/\Amain@[0-9a-f]{10}\z/', $from) !== 1)
            || ! WebsiteReleaseService::stableVersion($to)
            || $from === $to
            || ! WebsiteReleaseService::commitHash($commit)
            || $to !== config('app.version') || $commit !== config('app.commit')
            || app()->isDownForMaintenance()) {
            $this->error('Cannot notify: deployed version or commit does not match the successful release.');

            return self::FAILURE;
        }

        try {
            $recipients = WebsiteReleaseService::notificationAddresses(SiteOption::value(WebsiteReleaseService::NOTIFICATION_RECIPIENTS_OPTION));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($recipients === []) {
            $recipients = $admins->emails(fallbackToSender: false);
        }
        if ($recipients === []) {
            $this->warn('No valid administrator email addresses were found.');

            return self::FAILURE;
        }

        $notes = null;
        try {
            $notes = $releases->notesFor($to, $commit);
        } catch (Throwable) {
            // A GitHub outage must not suppress notification of a successful deployment.
            Log::warning('Website release notes unavailable; notification will include the release link.', ['version' => $to]);
        }

        $failures = 0;
        foreach ($recipients as $recipient) {
            $key = 'website-release-notified:'.hash('sha256', $commit.':'.$recipient);
            if (! Cache::add($key, true, now()->addYear())) {
                continue;
            }
            try {
                SendEmail::dispatch($recipient, new WebsiteReleaseUpdated($from, $to, $notes));
            } catch (Throwable $exception) {
                Cache::forget($key);
                report($exception);
                $failures++;
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
