<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\UniqueNationalId;
use App\Services\UserSuspensionService;
use App\Support\Digits;
use App\Support\NationalIdProtector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class StaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rep = $this->requireRepresentative($request);
        $staff = $this->bankStaff($rep)
            ->inSuspensionList($request->has('suspended') ? $request->boolean('suspended') : null)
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

    public function updateStatus(Request $request, int $staffId, UserSuspensionService $suspensions): JsonResponse
    {
        $rep = $this->requireRepresentative($request);
        $staff = $suspensions->update($request, $this->bankStaff($rep), $staffId, 'UPDATE_STAFF_STATUS');

        return response()->json(['message' => 'تم تحديث حالة الموظف بنجاح.', 'data' => $staff]);
    }

    public function destroyPermanently(Request $request, int $staffId, UserSuspensionService $suspensions): JsonResponse
    {
        $rep = $this->requireRepresentative($request);
        $suspensions->deletePermanently($rep, $this->bankStaff($rep), $staffId, 'DELETE_STAFF');

        return response()->json(['message' => 'تم حذف الموظف نهائيًا.']);
    }

    private function bankStaff(User $rep): Builder
    {
        return User::query()->where('blood_bank_id', $rep->blood_bank_id)->where('role', UserRole::BankStaff->value);
    }

    private function requireRepresentative(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->role === UserRole::BloodBankRep && $user->blood_bank_id, 403, 'إدارة الموظفين للممثل الرسمي فقط.');
        return $user;
    }
}
