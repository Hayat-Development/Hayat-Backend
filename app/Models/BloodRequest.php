<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BloodRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'bank_id',
        'bank_name',
        'bank_city',
        'bank_area',
        'blood_type',
        'units',
        'priority',
        'notes',
        'status',
        'cancel_reason',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return ['cancelled_at' => 'datetime'];
    }

    // علاقة الطلب بنك الدم (كل طلب يتبع لبنك دم واحد)
    public function confirmedDonations(): HasMany
    {
        return $this->hasMany(Donation::class, 'campaign_id')->confirmed();
    }

    public function bank()
    {
        return $this->belongsTo(BloodBank::class, 'bank_id');
    }
}
