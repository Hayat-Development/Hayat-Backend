<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DonationResponse extends Model
{
    use HasFactory;

    protected $fillable = [
        'donation_request_id',
        'user_id',
        'status',
        'notes',
    ];

    /**
     * علاقة استجابة التبرع بطلب التبرع الأساسي
     */
    public function donationRequest(): BelongsTo
    {
        return $this->belongsTo(DonationRequest::class);
    }

    /**
     * علاقة استجابة التبرع بالمستخدم (المتبرع)
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}