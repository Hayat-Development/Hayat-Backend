<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;

class VerifyEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => Digits::normalize((string) $this->input('code'))]);
    }

    public function rules(): array
    {
        return [
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'regex:/^\d{6}$/'],
        ];
    }

    public function messages(): array
    {
        return ['code.regex' => 'يجب أن يتكون رمز التحقق من 6 أرقام.'];
    }
}
