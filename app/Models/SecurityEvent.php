<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property bool|null $seen_by_viewer
 * @property Carbon|null $blocked_until
 * @property Carbon|null $released_at
 * @property Carbon|null $reviewed_at
 */
class SecurityEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const LABELS = [
        'admin_login' => 'Administrator signed in',
        'admin_login_after_failures' => 'Administrator signed in after failed attempts',
        'admin_new_device' => 'Administrator signed in from an unrecognised device',
        'password_failed' => 'Password rejected',
        'mfa_failed' => 'Verification code rejected',
        'login_link_failed' => 'Invalid or expired sign-in link',
        'login_cooldown' => 'Sign-in attempts temporarily blocked',
        'verification_cooldown' => 'Verification attempts temporarily blocked',
        'cooldown_released' => 'Sign-in cooldown lifted',
        'permission_denied' => 'Access denied',
        'step_up_required' => 'Fresh verification required',
        'square_signature_failed' => 'Square webhook signature rejected',
        'admin_granted' => 'Administrator access granted',
        'admin_removed' => 'Administrator access removed',
        'admin_password_changed' => 'Administrator password changed',
        'admin_mfa_changed' => 'Administrator two-factor settings changed',
        'database_export' => 'Database export served',
        'sensitive_download' => 'Sensitive download served',
        'rapid_booking_reads' => 'Unusually frequent booking reads',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'blocked_until' => 'datetime', 'released_at' => 'datetime', 'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<User, $this> */
    public function viewers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'security_event_views');
    }

    public function label(): string
    {
        return self::LABELS[$this->kind] ?? 'Security event';
    }

    public function isBlocked(): bool
    {
        return $this->blocked_until !== null && $this->blocked_until->isFuture() && $this->released_at === null;
    }
}
