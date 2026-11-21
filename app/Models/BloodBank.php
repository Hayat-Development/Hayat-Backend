<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BloodBank extends Model
{
    protected $fillable = ['name', 'email', 'phone', 'region', 'address', 'status', 'suspension_reason'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
