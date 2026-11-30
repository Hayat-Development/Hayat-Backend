<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class DonationWaitingPeriod
{
    public const TIMEZONE = 'Asia/Gaza';
    public const DAYS = 90;

    public static function forDate(?string $lastDonationDate): array
    {
        $today = CarbonImmutable::today(self::TIMEZONE);
        $nextDate = $lastDonationDate === null ? null
            : CarbonImmutable::parse($lastDonationDate, self::TIMEZONE)->addDays(self::DAYS);

        return [
            'last_donation_date' => $lastDonationDate,
            'next_allowed_date' => $nextDate?->toDateString(),
            'remaining_days' => $nextDate === null ? null : max(0, (int) $today->diffInDays($nextDate, false)),
            'is_blocked' => $nextDate?->greaterThan($today) ?? false,
        ];
    }
}
