<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DonationRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'blood_bank_id',
        'institution_id',
        'institution_name',
        'blood_type',
        'quantity',
        'urgency',
        'notes',
        'status',
    ];

    // علاقة طلب التبرع ببنك الدم (المستخدم صاحب الحساب)
    public function bloodBank(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blood_bank_id');
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(BloodBank::class, 'institution_id');
    }
}
