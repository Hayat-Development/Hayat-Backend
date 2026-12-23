<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
}