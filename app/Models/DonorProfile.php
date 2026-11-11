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
    ];

    protected function casts(): array
    {
        return [
            'blood_type_status' => BloodTypeStatus::class,
            'last_donation_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
