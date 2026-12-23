<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\DonorProfileResource;
use App\Models\DonorEmailChange;
use App\Models\User;
use App\Notifications\DonorEmailChangeNotification;
use App\Services\VerificationCodeGenerator;
use App\Support\Digits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonorEmailChangeController extends Controller
{
    public function __construct(private readonly VerificationCodeGenerator $codes) {}

    public function start(Request $request): JsonResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        $email = Rule::email()->rfcCompliant();
        if (config('hayat.registration.require_email_dns')) {
            $email->validateMxRecord();
        }
        $data = $request->validate([
            'email' => ['required', 'string', 'max:254', $email],
            'current_password' => ['required', 'string', 'max:255'],
        ]);

        return $this->issue($request, $data);
    }

    public function resend(Request $request): JsonResponse
    {
        return $this->issue($request, null);
    }

    private function issue(Request $request, ?array $data): JsonResponse
    {
        $delivery = DB::transaction(function () use ($request, $data): array {
            $user = $this->lockUser($request);
            $change = $user->donorEmailChange;

            if ($data !== null) {
                if (! Hash::check($data['current_password'], $user->password)) {
                    throw ValidationException::withMessages(['current_password' => ['كلمة المرور الحالية غير صحيحة.']]);
                }
                $email = $data['email'];
            } else {
                $this->requirePending($change);
                $email = $change->pending_email;
            }

            if ($change) {
                $retryAt = $change->last_sent_at->addSeconds((int) config('hayat.email_verification.resend_after_seconds'));
                if ($retryAt->isFuture()) {
                    return ['response' => $this->rateLimited($retryAt->timestamp - now()->timestamp)];
                }
            }
            $this->requireUnusedEmail($email);

            $code = $this->codes->generate();
            $now = now()->toImmutable();
            $updated = $user->donorEmailChange()->updateOrCreate([], [
                'pending_email' => $email,
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'last_sent_at' => $now,
                'expires_at' => $now->addMinutes((int) config('hayat.email_verification.expires_minutes')),
            ]);
            $user->setRelation('donorEmailChange', $updated);
            if ($data !== null) {
                $user->donorProfile->increment('profile_version');
            }

            return [
                'response' => $this->profileResponse($user, 'تم إرسال رمز التأكيد إلى البريد الجديد.', 202),
                'email' => $email,
                'code' => $code,
                'old_email' => $data === null ? null : $user->email,
            ];
        });

        if (isset($delivery['code'])) {
            Notification::route('mail', $delivery['email'])->notify(new DonorEmailChangeNotification($delivery['code']));
            if ($delivery['old_email']) {
                Notification::route('mail', $delivery['old_email'])->notify(new DonorEmailChangeNotification);
            }
        }

        return $delivery['response'];
    }

    public function verify(Request $request): JsonResponse
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => Digits::normalize($request->input('code'))]);
        }
        $data = $request->validate(['code' => ['required', 'string', 'digits:6']]);

        try {
            return DB::transaction(function () use ($request, $data): JsonResponse {
                $user = $this->lockUser($request);
                $change = $user->donorEmailChange;
                $this->requirePending($change);

                if ($change->attempts >= (int) config('hayat.email_verification.max_attempts')) {
                    $retryAt = $change->last_sent_at->addSeconds((int) config('hayat.email_verification.resend_after_seconds'));

                    return $this->rateLimited(max(1, $retryAt->timestamp - now()->timestamp), 'اطلب رمز تأكيد جديدًا.');
                }
                if (! Hash::check($data['code'], $change->code_hash)) {
                    $change->increment('attempts');

                    return response()->json([
                        'message' => 'رمز التأكيد غير صحيح.',
                        'code' => 'VALIDATION_ERROR',
                        'errors' => ['code' => ['رمز التأكيد غير صحيح.']],
                    ], 422);
                }

                $this->requireUnusedEmail($change->pending_email);
                $oldEmail = $user->email;
                $user->forceFill(['email' => $change->pending_email, 'email_verified_at' => now()])->save();
                DB::table(config('auth.passwords.users.table'))->where('email', $oldEmail)->delete();
                $change->delete();
                $user->setRelation('donorEmailChange', null);
                $user->donorProfile->increment('profile_version');

                DB::table('audit_logs')->insert([
                    'user_id' => $user->id,
                    'action' => 'DONOR_EMAIL_CHANGED',
                    'description' => 'Donor confirmed new email address',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $this->profileResponse($user, 'تم تأكيد البريد الجديد.');
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => ['البريد الإلكتروني مستخدم مسبقًا.']]);
        }
    }

    public function cancel(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $user = $this->lockUser($request);
            if ($user->donorEmailChange) {
                $user->donorEmailChange->delete();
                $user->setRelation('donorEmailChange', null);
                $user->donorProfile->increment('profile_version');
            }

            return $this->profileResponse($user, 'تم إلغاء طلب تغيير البريد.');
        });
    }

    private function lockUser(Request $request): User
    {
        $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
        $user->load(['donorProfile.bloodTypeVerifiedByBank:id,name', 'donorEmailChange']);
        abort_unless($user->donorProfile, 404);

        return $user;
    }

    private function requirePending(?DonorEmailChange $change): void
    {
        if (! $change?->expires_at->isFuture()) {
            throw ValidationException::withMessages(['email' => ['لا يوجد طلب تغيير بريد صالح. ابدأ طلبًا جديدًا.']]);
        }
    }

    private function requireUnusedEmail(string $email): void
    {
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => ['اختر بريدًا جديدًا غير مستخدم.']]);
        }
    }

    private function profileResponse(User $user, string $message, int $status = 200): JsonResponse
    {
        return (new DonorProfileResource($user))->additional(['message' => $message])->response()->setStatusCode($status);
    }

    private function rateLimited(int $seconds, string $message = 'انتظر قبل إرسال رمز جديد.'): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => 'RATE_LIMITED'], 429, ['Retry-After' => $seconds]);
    }
}
