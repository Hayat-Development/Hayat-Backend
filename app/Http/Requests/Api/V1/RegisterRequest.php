<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use App\Rules\UniqueNationalId;
use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $bloodType = trim((string) $this->input('blood_type'));

        $this->merge([
            'name' => trim((string) $this->input('name')),
            'email' => mb_strtolower(trim((string) $this->input('email'))),
            'phone' => Digits::normalize((string) $this->input('phone')),
            'national_id' => Digits::normalize((string) $this->input('national_id')),
            'blood_type' => $bloodType === '' || $bloodType === 'unknown' ? null : mb_strtoupper($bloodType),
            'city' => trim((string) $this->input('city')),
            'area' => trim((string) $this->input('area')),
        ]);
    }

    public function rules(): array
    {
        $email = Rule::email()->rfcCompliant();

        if (config('hayat.registration.require_email_dns')) {
            $email->validateMxRecord();
        }

        return [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'max:254', $email, Rule::unique(User::class, 'email')],
            'phone' => ['required', 'regex:/^059\d{7}$/', Rule::unique(User::class, 'phone')],
            'national_id' => ['required', 'regex:/^\d{9}$/', app(UniqueNationalId::class)],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
            'blood_type' => ['nullable', Rule::in(['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'])],
            'city' => ['required', 'string', 'max:100'],
            'area' => ['required', 'string', 'max:100'],
            'last_donation_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'يجب أن يتكون رقم الجوال من 10 أرقام ويبدأ بـ 059.',
            'phone.unique' => 'رقم الجوال مستخدم مسبقًا.',
            'email.unique' => 'البريد الإلكتروني مستخدم مسبقًا.',
            'email.email' => 'أدخل بريدًا إلكترونيًا حقيقيًا بصيغة صحيحة ونطاق صالح.',
            'national_id.regex' => 'يجب أن يتكون رقم الهوية من 9 أرقام.',
            'password.confirmed' => 'كلمتا المرور غير متطابقتين.',
            'last_donation_date.before_or_equal' => 'لا يمكن أن يكون تاريخ آخر تبرع في المستقبل.',
        ];
    }
}
