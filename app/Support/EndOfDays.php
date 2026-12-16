<?php

namespace App\Support;

use App\Models\SiteOption;
use App\Models\User;

final class EndOfDays
{
    public const OPTION = 'app.end-of-days';

    public static function enabled(): bool
    {
        return SiteOption::value(self::OPTION, '0') === '1';
    }

    public static function allowsLogin(User $user): bool
    {
        return ! self::enabled() || $user->isAdmin();
    }
}
