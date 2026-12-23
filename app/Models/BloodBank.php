<?php

namespace App\Models;

use App\Models\Concerns\FiltersSuspendedRecords;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BloodBank extends Model
{
    use FiltersSuspendedRecords, SoftDeletes;

    protected $fillable = ['name', 'email', 'phone', 'region', 'city', 'area', 'address', 'status', 'suspension_reason'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
