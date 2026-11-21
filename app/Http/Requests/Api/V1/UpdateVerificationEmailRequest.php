<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateVerificationEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => mb_strtolower(trim((string) $this->input('email'))),
        ]);
    }

    public function rules(): array
    {
        $email = Rule::email()->rfcCompliant();

        if (config('hayat.registration.require_email_dns')) {
            $email->validateMxRecord();
        }

        return [
            'challenge_id' => ['required', 'uuid'],
            'email' => ['required', 'string', 'max:254', $email, Rule::unique(User::class, 'email')],
        ];
    }

    public function messages(): array
    {
        return [
            'email.email' => 'أدخل بريداً إلكترونياً صحيحاً.',
            'email.unique' => 'البريد الإلكتروني مستخدم مسبقاً.',
        ];
    }
}
