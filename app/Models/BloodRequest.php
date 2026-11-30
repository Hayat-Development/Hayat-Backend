<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BloodRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'bank_id',
        'blood_type',
        'units',
        'priority',
        'notes',
        'status',
        'cancel_reason',
        'cancelled_at',
    ];

    // علاقة الطلب بنك الدم (كل طلب يتبع لبنك دم واحد)
    public function bank()
    {
        return $this->belongsTo(BloodBank::class, 'bank_id');
    }
}