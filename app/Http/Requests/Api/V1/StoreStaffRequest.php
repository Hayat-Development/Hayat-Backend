<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        
        if (!$user) {
            return false;
        }

        $role = $user->role;
        $roleValue = is_object($role) ? $role->value : $role;

        // السماح لممثل المنظمة أو مشرف البنك
        return in_array($roleValue, ['bank_rep', 'organization_representative']);
    }

    protected function prepareForValidation(): void
    {
        // تطبيع البريد والهاتف كما نصت قواعد السبرنت
        $this->merge([
            'email' => strtolower(trim($this->email)),
            'phone' => trim($this->phone),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:50', 'unique:users,phone'],
        ];
    }
}