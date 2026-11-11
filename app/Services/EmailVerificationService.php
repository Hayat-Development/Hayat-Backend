<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class EmailVerificationService
{
    /** @return array{challenge: EmailVerificationCode, code: string} */
    public function issue(User $user): array
    {
        $user->emailVerificationCodes()->whereNull('consumed_at')->delete();

        $code = $this->generateCode();
        $now = now();

        $challenge = $user->emailVerificationCodes()->create([
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => $now->copy()->addMinutes((int) config('hayat.email_verification.expires_minutes')),
            'last_sent_at' => $now,
        ]);

        return compact('challenge', 'code');
    }

    /** @return array{challenge: EmailVerificationCode, code: string} */
    public function resend(string $challengeId): array
    {
        return DB::transaction(function () use ($challengeId): array {
            $challenge = EmailVerificationCode::query()->with('user')->lockForUpdate()->findOrFail($challengeId);
            $user = $challenge->user;

            if ($user->email_verified_at !== null) {
                throw ValidationException::withMessages(['challenge_id' => ['تم تأكيد البريد الإلكتروني مسبقًا.']]);
            }

            $availableAt = $challenge->last_sent_at->copy()->addSeconds(
                (int) config('hayat.email_verification.resend_after_seconds')
            );

            if ($availableAt->isFuture()) {
                throw ValidationException::withMessages([
                    'challenge_id' => ['يرجى الانتظار قبل إعادة إرسال رمز جديد.'],
                ]);
            }

            $code = $this->generateCode();
            $now = now();

            $challenge->update([
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => $now->copy()->addMinutes((int) config('hayat.email_verification.expires_minutes')),
                'last_sent_at' => $now,
                'consumed_at' => null,
            ]);

            return compact('challenge', 'code');
        });
    }

    public function verify(string $challengeId, string $code): User
    {
        $result = DB::transaction(function () use ($challengeId, $code): array {
            $challenge = EmailVerificationCode::query()->with('user')->lockForUpdate()->findOrFail($challengeId);
            $user = $challenge->user;

            if ($user->email_verified_at !== null) {
                return ['user' => $user];
            }

            if ($challenge->consumed_at !== null || $challenge->expires_at->isPast()) {
                return ['error' => 'انتهت صلاحية رمز التحقق. اطلب رمزًا جديدًا.'];
            }

            $maxAttempts = (int) config('hayat.email_verification.max_attempts');

            if ($challenge->attempts >= $maxAttempts) {
                return ['error' => 'تم تجاوز عدد المحاولات المسموح. اطلب رمزًا جديدًا.'];
            }

            if (! Hash::check($code, $challenge->code_hash)) {
                $challenge->increment('attempts');

                return ['error' => 'رمز التحقق غير صحيح.'];
            }

            $user->forceFill([
                'email_verified_at' => now(),
                'status' => UserStatus::Active,
            ])->save();

            $challenge->update(['consumed_at' => now()]);

            return ['user' => $user->refresh()];
        });

        if (isset($result['error'])) {
            throw ValidationException::withMessages(['code' => [$result['error']]]);
        }

        return $result['user'];
    }

    public function activeChallenge(User $user): ?EmailVerificationCode
    {
        return $user->emailVerificationCodes()
            ->whereNull('consumed_at')
            ->latest('created_at')
            ->first();
    }

    private function generateCode(): string
    {
        $length = (int) config('hayat.email_verification.code_length', 6);
        $maximum = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $maximum), $length, '0', STR_PAD_LEFT);
    }
}
