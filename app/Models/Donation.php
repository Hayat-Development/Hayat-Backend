<?php

namespace App\Models;

use App\Enums\BloodTypeStatus;
use App\Support\DonationWaitingPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Donation extends Model
{
    public const POINTS = 5;

    public const SOURCES = ['campaign', 'voluntary', 'check_and_donate', 'direct'];

    public $timestamps = false;

    protected $fillable = [
        'public_ref', 'bank_id', 'donor_id', 'confirmed_by', 'campaign_id', 'response_id',
        'voluntary_request_id', 'blood_type_result_id', 'replacement_for_id', 'bank_name', 'donor_name',
        'confirmed_by_name', 'blood_type', 'source', 'donated_on', 'institution_reference', 'status',
        'submission_key', 'submission_fingerprint', 'confirmed_at',
    ];

    protected $casts = ['donated_on' => 'date:Y-m-d', 'confirmed_at' => 'datetime'];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'campaign_id');
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', 'confirmed');
    }

    public static function summary(int $donorId): array
    {
        return [
            'confirmed_donations' => self::confirmed()->where('donor_id', $donorId)->count(),
            'points_balance' => (int) DB::table('point_transactions')->where('donor_id', $donorId)->sum('amount'),
        ];
    }

    public static function eligibleProfile(?DonorProfile $profile): bool
    {
        return $profile !== null
            && $profile->blood_type_status === BloodTypeStatus::Verified
            && filled($profile->blood_type)
            && $profile->donation_history_verified_at !== null
            && ! DonationWaitingPeriod::forDate($profile->last_donation_date?->toDateString())['is_blocked'];
    }

    public static function sourceDetails(?self $record, bool $canRecord): array
    {
        return [
            'can_record_donation' => $canRecord && $record === null,
            'donation' => $record?->only('id', 'public_ref', 'status'),
        ];
    }
}
