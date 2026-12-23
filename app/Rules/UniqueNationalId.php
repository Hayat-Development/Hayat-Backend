<?php

namespace App\Rules;

use App\Models\User;
use App\Support\NationalIdProtector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UniqueNationalId implements ValidationRule
{
    public function __construct(private readonly NationalIdProtector $protector) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $fingerprint = $this->protector->fingerprint((string) $value);

        if (User::withTrashed()->where('national_id_hash', $fingerprint)->exists()) {
            $fail('رقم الهوية مستخدم مسبقًا.');
        }
    }
}
