<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSetting extends Model
{
    use HasFactory;

    public const PRO_INACTIVE = 0;
    public const PRO_MONTHLY = 1;
    public const PRO_YEARLY = 2;

    protected $fillable = [
        'user_id',
        'notifications_comments',
        'notifications_votes',
        'notifications_location',
        'notifications_startup_mahalas',
        'locale',
        'pro_status',
        'pro_started_at',
        'pro_ends_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'notifications_comments' => 'boolean',
            'notifications_votes' => 'boolean',
            'notifications_location' => 'boolean',
            'notifications_startup_mahalas' => 'boolean',
            'pro_status' => 'integer',
            'pro_started_at' => 'datetime',
            'pro_ends_at' => 'datetime',
            'revenuecat_pro_status' => 'integer',
            'revenuecat_pro_started_at' => 'datetime',
            'revenuecat_pro_ends_at' => 'datetime',
        ];
    }

    public function effectiveProSettings(): array
    {
        $now = now();
        $effective = [
            'pro_status' => self::PRO_INACTIVE,
            'pro_started_at' => null,
            'pro_ends_at' => null,
        ];

        foreach (['', 'revenuecat_'] as $prefix) {
            $status = $this->getAttribute($prefix.'pro_status');
            $startsAt = $this->getAttribute($prefix.'pro_started_at');
            $endsAt = $this->getAttribute($prefix.'pro_ends_at');

            if (!in_array($status, [self::PRO_MONTHLY, self::PRO_YEARLY], true)
                || ($startsAt && $startsAt->gt($now)) || ($endsAt && $endsAt->lte($now))) {
                continue;
            }

            $currentEnd = $effective['pro_ends_at'];
            if ($effective['pro_status'] === self::PRO_INACTIVE || ($currentEnd && (!$endsAt || $endsAt->gt($currentEnd)))) {
                $effective = [
                    'pro_status' => $status,
                    'pro_started_at' => $startsAt,
                    'pro_ends_at' => $endsAt,
                ];
            }
        }

        return $effective;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
