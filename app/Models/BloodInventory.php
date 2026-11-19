<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BloodInventory extends Model
{
    use HasFactory;

    protected $fillable = [
        'blood_bank_id',
        'blood_type',
        'quantity',
        'expires_at',
    ];

    public function bloodBank()
    {
        return $this->belongsTo(BloodBank::class);
    }
}