<?php

namespace App\Models;

use App\Enums\BloodTypeStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DonorProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'blood_type',
        'blood_type_status',
        'city',
        'area',
        'last_donation_date',
        'is_available',
        'visible_to_banks',
        'notify_enabled',
    ];

    protected function casts(): array
    {
        return [
            'blood_type_status' => BloodTypeStatus::class,
            'last_donation_date' => 'date:Y-m-d',
            'donation_history_verified_at' => 'datetime',
            'is_available' => 'boolean',
            'visible_to_banks' => 'boolean',
            'notify_enabled' => 'boolean',
            'profile_version' => 'integer',
            'blood_type_verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bloodTypeVerifiedByBank(): BelongsTo
    {
        return $this->belongsTo(BloodBank::class, 'blood_type_verified_by_blood_bank_id');
    }
}
