<?php

namespace App\Support;

use App\Models\SiteOption;

final class SponsorshipVisibility
{
    public const HIDE_PUBLIC_PAGES_OPTION = 'sponsorship.hide-public-pages';

    public static function isHidden(): bool
    {
        return SiteOption::value(self::HIDE_PUBLIC_PAGES_OPTION, '0') === '1';
    }
}
