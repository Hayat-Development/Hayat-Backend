<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class VoluntaryRequest extends Model
{
    use HasFactory;

    public const KIND_DONATION = 'donation';

    public const KIND_BLOOD_TYPE_CHECK = 'blood_type_check';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    protected $table = 'voluntary_requests';

    protected $fillable = [
        'donor_id',
        'bank_id',
        'kind',
        'wants_to_donate',
        'status',
        'notes',
        'version',
        'decision_reason',
        'decided_by',
        'decided_at',
        'completed_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'wants_to_donate' => 'boolean',
        'decided_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function donor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'donor_id');
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(BloodBank::class, 'bank_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'voluntary_request_id');
    }

    public function latestAppointment(): HasOne
    {
        return $this->hasOne(Appointment::class, 'voluntary_request_id')->latestOfMany();
    }

    public function bloodTypeResults(): HasMany
    {
        return $this->hasMany(BloodTypeResult::class, 'voluntary_request_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_ACCEPTED], true);
    }

    public function checkVersion(int $version): void
    {
        if ($this->version !== $version) {
            throw new ConflictHttpException('STALE_VOLUNTARY_REQUEST: حدّث بيانات الطلب.');
        }
    }

    public function details(bool $forBank = false): array
    {
        $slot = $this->latestAppointment;
        $data = $this->only('id', 'kind', 'wants_to_donate', 'status', 'version', 'notes', 'decision_reason', 'created_at', 'decided_at', 'completed_at');
        $data['appointment'] = $slot?->details();
        $donation = Donation::where('voluntary_request_id', $this->id)->latest('id')->first();
        if ($forBank) {
            $donor = $this->donor;
            $data['donor'] = $donor ? $donor->only('id', 'name', 'phone') + [
                'city' => $donor->donorProfile?->city,
                'area' => $donor->donorProfile?->area,
                'blood_type' => $donor->donorProfile?->blood_type,
                'blood_type_status' => $donor->donorProfile?->blood_type_status,
                'donation_history_locked' => $donor->donorProfile?->donation_history_verified_at !== null,
            ] : null;
            $data['can_decline'] = $this->status === 'pending';
            $isVoluntary = $this->kind === self::KIND_DONATION && $this->status === self::STATUS_ACCEPTED;
            $isExam = $this->kind === self::KIND_BLOOD_TYPE_CHECK && $this->wants_to_donate
                && $this->status === self::STATUS_COMPLETED
                && $this->bloodTypeResults()->where('bank_id', $this->bank_id)->where('exam_confirmed', true)->exists();
            $data += Donation::sourceDetails($donation, $donor?->isActive() && Donation::eligibleProfile($donor->donorProfile)
                && ($isVoluntary || $isExam)
                && ! app(\App\Services\BloodRequestCoordination::class)->hasCommitment(
                    $donor->id, exceptVoluntary: $isVoluntary ? $this->id : null
                ));
            $data['can_schedule'] = $this->isActive() && (! $slot || $slot->status === 'change_requested');
        } else {
            $data['donation'] = $donation?->only('id', 'public_ref', 'status');
            $data['bank'] = $this->bank?->only('id', 'name', 'city', 'area');
            $data['can_cancel'] = $this->isActive();
            $data['can_reply_appointment'] = $this->isActive() && $slot?->status === 'proposed' && $slot->scheduled_at->isFuture();
        }

        return $data;
    }

    public static function page($page, bool $forBank = false): array
    {
        return ['data' => $page->getCollection()->map(fn ($item) => $item->details($forBank)),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'total' => $page->total(), 'per_page' => $page->perPage()]];
    }
}
