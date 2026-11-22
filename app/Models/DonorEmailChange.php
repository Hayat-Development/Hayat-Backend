<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DonorEmailChange extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['pending_email', 'code_hash', 'attempts', 'last_sent_at', 'expires_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['last_sent_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime'];
    }
}
