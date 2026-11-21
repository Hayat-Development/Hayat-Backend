<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\UniqueNationalId;
use App\Support\Digits;
use App\Support\NationalIdProtector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rep = $this->requireRepresentative($request);
        $staff = User::query()->where('blood_bank_id', $rep->blood_bank_id)
            ->where('role', UserRole::BankStaff->value)
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request): void {
                $search = $request->string('search')->toString();
                $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            })->latest()->paginate(10);
        return response()->json(['data' => $staff]);
    }

    public function store(Request $request, NationalIdProtector $nationalIds): JsonResponse
    {
        $rep = $this->requireRepresentative($request);
        $request->merge([
            'email' => mb_strtolower(trim((string) $request->input('email'))),
            'phone' => Digits::normalize((string) $request->input('phone')),
            'national_id' => Digits::normalize((string) $request->input('national_id')),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:10', 'unique:users,phone'],
            'national_id' => ['required', 'digits:9', app(UniqueNationalId::class)],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
        ], [
            'email.unique' => 'البريد الإلكتروني مستخدم مسبقاً.',
            'phone.unique' => 'رقم الجوال مستخدم مسبقاً.',
            'national_id.digits' => 'رقم الهوية يجب أن يتكون من 9 أرقام.',
            'password.min' => 'كلمة المرور يجب أن تتكون من 8 أحرف على الأقل.',
            'password.letters' => 'كلمة المرور يجب أن تحتوي على حرف واحد على الأقل.',
            'password.mixed' => 'كلمة المرور يجب أن تحتوي على حرف كبير وحرف صغير على الأقل.',
            'password.numbers' => 'كلمة المرور يجب أن تحتوي على رقم واحد على الأقل.',
            'password.confirmed' => 'كلمتا المرور غير متطابقتين.',
        ]);
        $staff = DB::transaction(function () use ($data, $rep, $nationalIds): User {
            $staff = User::create([
                ...$data, 'national_id_hash' => $nationalIds->fingerprint($data['national_id']),
                'blood_bank_id' => $rep->blood_bank_id, 'role' => UserRole::BankStaff,
                'status' => UserStatus::PendingVerification, 'password' => $data['password'],
            ]);
            DB::table('audit_logs')->insert([
                'user_id' => $rep->id, 'action' => 'CREATE_STAFF',
                'description' => 'Created staff user '.$staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return $staff;
        });
        return response()->json(['message' => 'تمت إضافة الموظف. عند أول تسجيل دخول سيُطلب منه تأكيد بريده.', 'data' => $staff], 201);
    }

    public function updateStatus(Request $request, User $staff): JsonResponse
    {
        $rep = $this->requireRepresentative($request);
        abort_unless($staff->role === UserRole::BankStaff && $staff->blood_bank_id === $rep->blood_bank_id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in([UserStatus::Active->value, UserStatus::Suspended->value])],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required_if' => 'سبب التوقيف مطلوب.',
            'reason.min' => 'سبب التوقيف يجب أن يكون 3 أحرف على الأقل.',
        ]);
        DB::transaction(function () use ($staff, $rep, $data): void {
            $reason = $data['status'] === UserStatus::Suspended->value ? trim($data['reason']) : null;
            $staff->update(['status' => $data['status'], 'suspension_reason' => $reason]);
            if ($data['status'] === UserStatus::Suspended->value) {
                $staff->tokens()->delete();
            }
            DB::table('audit_logs')->insert([
                'user_id' => $rep->id, 'action' => 'UPDATE_STAFF_STATUS',
                'description' => 'Changed staff '.$staff->id.' status to '.$data['status'].($reason ? ': '.$reason : ''),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return response()->json(['message' => 'تم تحديث حالة الموظف بنجاح.', 'data' => $staff->fresh()]);
    }

    private function requireRepresentative(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->role === UserRole::BloodBankRep && $user->blood_bank_id, 403, 'إدارة الموظفين للممثل الرسمي فقط.');
        return $user;
    }
}
