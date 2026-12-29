<?php

namespace App\Console\Commands;

use App\Models\SiteOption;
use App\Services\OnlineVisitors;
use App\Services\WebsiteReleaseService;
use Illuminate\Console\Command;

class WebsiteUpdatesEnabledCommand extends Command
{
    protected $signature = 'website:updates-enabled';

    protected $description = 'Check whether unattended release deployment is enabled and safe to start.';

    public function handle(OnlineVisitors $visitors): int
    {
        if (! SiteOption::booleanValue(WebsiteReleaseService::OPTION) || app()->isDownForMaintenance()) {
            $this->info('Automatic release updates are disabled or the site is already in maintenance.');

            return self::FAILURE;
        }

        if ($visitors->count() !== 0) {
            $this->info('Automatic release update deferred: visitors are online or their count is unavailable.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
