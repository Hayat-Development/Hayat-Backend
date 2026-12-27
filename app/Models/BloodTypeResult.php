<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BloodTypeResult extends Model
{
    use HasFactory;

    protected $table = 'blood_type_results';

    protected $fillable = [
        'voluntary_request_id',
        'donor_id',
        'bank_id',
        'verified_by',
        'blood_type',
        'previous_blood_type',
        'reference',
        'submission_key',
        'generated_lab_number',
        'exam_confirmed',
        'reason',
        'profile_version',
        'verified_at',
    ];

    protected $hidden = ['submission_key', 'generated_lab_number'];

    protected $casts = [
        'exam_confirmed' => 'boolean',
        'profile_version' => 'integer',
        'verified_at' => 'datetime',
    ];

    public function voluntaryRequest(): BelongsTo
    {
        return $this->belongsTo(VoluntaryRequest::class, 'voluntary_request_id');
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'donor_id');
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(BloodBank::class, 'bank_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}