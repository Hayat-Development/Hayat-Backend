<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $login = trim((string) $this->input('login'));

        $this->merge([
            'login' => str_contains($login, '@') ? mb_strtolower($login) : Digits::normalize($login),
            'device_name' => trim((string) $this->input('device_name', 'web')) ?: 'web',
        ]);
    }

    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
        ];
    }
}
