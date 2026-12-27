<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    use HasFactory;

    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_CHANGE_REQUESTED = 'change_requested';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'appointments';

    protected $fillable = [
        'voluntary_request_id',
        'response_id',
        'blood_request_id',
        'bank_id',
        'donor_id',
        'scheduled_at',
        'status',
        'appointment_version',
        'note',
        'proposed_by',
        'responded_at',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'responded_at' => 'datetime',
        'appointment_version' => 'integer',
    ];

    public function voluntaryRequest(): BelongsTo
    {
        return $this->belongsTo(VoluntaryRequest::class, 'voluntary_request_id');
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(BloodBank::class, 'bank_id');
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'donor_id');
    }

    public function proposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function details(): array
    {
        return $this->only('id', 'status', 'scheduled_at', 'appointment_version', 'note', 'responded_at',
            'voluntary_request_id', 'blood_request_id', 'response_id');
    }
}
