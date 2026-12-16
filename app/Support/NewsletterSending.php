<?php

namespace App\Support;

use App\Models\SiteOption;

final class NewsletterSending
{
    public const ENABLED_OPTION = 'newsletter.sending-enabled';

    public static function isEnabled(): bool
    {
        return ! EndOfDays::enabled() && SiteOption::value(self::ENABLED_OPTION, '1') === '1';
    }
}
