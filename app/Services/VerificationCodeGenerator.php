<?php

namespace App\Services;

class VerificationCodeGenerator
{
    public function generate(): string
    {
        $fixedCode = config('hayat.email_verification.fixed_code');

        if ($fixedCode === null && app()->environment('local', 'demo')) {
            return '111111';
        }

        if (app()->environment('local', 'testing', 'demo')
            && is_string($fixedCode)
            && preg_match('/\A[0-9]{6}\z/', $fixedCode) === 1) {
            return $fixedCode;
        }

        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }
}
