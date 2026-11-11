<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Enums\OrganizationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use App\Services\EmailVerificationService;
use App\Support\NationalIdProtector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(private readonly EmailVerificationService $verification) {}

    public function register(RegisterRequest $request, NationalIdProtector $nationalIds): JsonResponse
    {
        $data = $request->validated();

        try {
            $result = DB::transaction(function () use ($data, $nationalIds): array {
                $user = User::query()->create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'national_id' => $data['national_id'],
                    'national_id_hash' => $nationalIds->fingerprint($data['national_id']),
                    'role' => UserRole::Donor,
                    'status' => UserStatus::PendingVerification,
                    'password' => $data['password'],
                ]);

                $user->donorProfile()->create([
                    'blood_type' => $data['blood_type'] ?? null,
                    'blood_type_status' => isset($data['blood_type'])
                        ? BloodTypeStatus::SelfReported
                        : BloodTypeStatus::Unknown,
                    'city' => $data['city'],
                    'area' => $data['area'],
                    'last_donation_date' => $data['last_donation_date'] ?? null,
                ]);

                $issue = $this->verification->issue($user);

                return ['user' => $user, ...$issue];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'account' => ['تعذر إنشاء الحساب لأن البريد أو الهاتف أو الهوية مستخدم مسبقًا.'],
            ]);
        }

        $result['user']->notify(new EmailVerificationCodeNotification(
            $result['code'],
            (int) config('hayat.email_verification.expires_minutes'),
        ));

        return response()->json([
            'message' => 'تم إنشاء الحساب. يرجى تأكيد البريد الإلكتروني.',
            'data' => [
                'challenge_id' => $result['challenge']->id,
                'email' => $this->maskEmail($result['user']->email),
                'expires_in_seconds' => (int) config('hayat.email_verification.expires_minutes') * 60,
            ],
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $login = $request->validated('login');
        $field = str_contains($login, '@') ? 'email' : 'phone';
        $user = User::query()->where($field, $login)->first();

        if (! $user || ! Hash::check($request->validated('password'), $user->password)) {
            return response()->json([
                'message' => 'بيانات تسجيل الدخول غير صحيحة.',
                'code' => 'INVALID_CREDENTIALS',
            ], 401);
        }

        if ($user->status === UserStatus::Suspended) {
            return response()->json([
                'message' => 'هذا الحساب موقوف. يرجى التواصل مع إدارة النظام.',
                'code' => 'ACCOUNT_SUSPENDED',
            ], 403);
        }

        if ($user->email_verified_at === null) {
            $challenge = $this->verification->activeChallenge($user);

            if (! $challenge) {
                $issue = $this->verification->issue($user);
                $challenge = $issue['challenge'];
                $user->notify(new EmailVerificationCodeNotification(
                    $issue['code'],
                    (int) config('hayat.email_verification.expires_minutes'),
                ));
            }

            return response()->json([
                'message' => 'يرجى تأكيد البريد الإلكتروني أولًا.',
                'code' => 'EMAIL_NOT_VERIFIED',
                'data' => ['challenge_id' => $challenge->id],
            ], 403);
        }

        $user->load(['donorProfile', 'organizationMembership.organization']);

        if ($user->role === UserRole::OrganizationRepresentative) {
            $membership = $user->organizationMembership;

            if (! $membership || $membership->status !== 'active') {
                return response()->json([
                    'message' => 'عضوية المؤسسة غير نشطة.',
                    'code' => 'ORGANIZATION_MEMBERSHIP_INACTIVE',
                ], 403);
            }

            if ($membership->organization->status !== OrganizationStatus::Active) {
                return response()->json([
                    'message' => 'المؤسسة موقوفة حاليًا.',
                    'code' => 'ORGANIZATION_SUSPENDED',
                ], 403);
            }
        }

        if ($user->status !== UserStatus::Active) {
            return response()->json([
                'message' => 'الحساب غير نشط.',
                'code' => 'ACCOUNT_INACTIVE',
            ], 403);
        }

        $expiresAt = now()->addMinutes((int) config('hayat.access_token_expiration_minutes'));
        $token = $user->createToken($request->validated('device_name'), ['*'], $expiresAt);

        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'message' => 'تم تسجيل الدخول بنجاح.',
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toISOString(),
                'user' => new UserResource($user),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['donorProfile', 'organizationMembership.organization']);

        return response()->json(['data' => ['user' => new UserResource($user)]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        } elseif ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'تم تسجيل الخروج بنجاح.']);
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.str_repeat('*', max(mb_strlen($local) - mb_strlen($visible), 2)).'@'.$domain;
    }
}
