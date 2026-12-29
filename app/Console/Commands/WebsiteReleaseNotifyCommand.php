<?php

namespace App\Console\Commands;

use App\Jobs\SendEmail;
use App\Mail\WebsiteReleaseUpdated;
use App\Services\AdminRecipientService;
use App\Services\WebsiteReleaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WebsiteReleaseNotifyCommand extends Command
{
    protected $signature = 'website:release-notify {from} {to} {commit}';

    protected $description = 'Notify administrators after a successful pinned release deployment.';

    public function handle(AdminRecipientService $admins): int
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

        $recipients = $admins->emails(fallbackToSender: false);
        if ($recipients === []) {
            $this->warn('No valid administrator email addresses were found.');

            return self::FAILURE;
        }

        $failures = 0;
        foreach ($recipients as $recipient) {
            $key = 'website-release-notified:'.hash('sha256', $commit.':'.$recipient);
            if (! Cache::add($key, true, now()->addYear())) {
                continue;
            }
            try {
                SendEmail::dispatch($recipient, new WebsiteReleaseUpdated($from, $to));
            } catch (Throwable $exception) {
                Cache::forget($key);
                report($exception);
                $failures++;
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
