<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResendVerificationRequest;
use App\Http\Requests\Api\V1\VerifyEmailRequest;
use App\Notifications\EmailVerificationCodeNotification;
use App\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;

class EmailVerificationController extends Controller
{
    public function __construct(private readonly EmailVerificationService $verification) {}

    public function verify(VerifyEmailRequest $request): JsonResponse
    {
        $user = $this->verification->verify(
            $request->validated('challenge_id'),
            $request->validated('code'),
        );

        return response()->json([
            'message' => 'تم تأكيد البريد الإلكتروني بنجاح. يمكنك الآن تسجيل الدخول.',
            'data' => ['email_verified_at' => $user->email_verified_at?->toISOString()],
        ]);
    }

    public function resend(ResendVerificationRequest $request): JsonResponse
    {
        $issue = $this->verification->resend($request->validated('challenge_id'));

        $issue['challenge']->user->notify(new EmailVerificationCodeNotification(
            $issue['code'],
            (int) config('hayat.email_verification.expires_minutes'),
        ));

        return response()->json([
            'message' => 'تم إرسال رمز تحقق جديد إلى بريدك الإلكتروني.',
            'data' => [
                'challenge_id' => $issue['challenge']->id,
                'expires_in_seconds' => (int) config('hayat.email_verification.expires_minutes') * 60,
            ],
        ], 202);
    }
}
