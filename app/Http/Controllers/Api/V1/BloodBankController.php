<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\User;
use App\Rules\UniqueNationalId;
use App\Support\Digits;
use App\Support\NationalIdProtector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class BloodBankController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        return response()->json(['data' => BloodBank::query()
            ->with(['users' => fn ($query) => $query->where('role', UserRole::BloodBankRep->value)])
            ->latest()->paginate(15)]);
    }

    public function store(Request $request, NationalIdProtector $nationalIds): JsonResponse
    {
        $this->requireAdmin($request);
        $request->merge([
            'representative' => array_merge((array) $request->input('representative', []), [
                'email' => mb_strtolower(trim((string) $request->input('representative.email'))),
                'phone' => Digits::normalize((string) $request->input('representative.phone')),
                'national_id' => Digits::normalize((string) $request->input('representative.national_id')),
            ]),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'region' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:500'],
            'representative.name' => ['required', 'string', 'max:255'],
            'representative.email' => ['required', 'email', 'max:255', 'unique:users,email', 'unique:blood_banks,email'],
            'representative.phone' => ['required', 'string', 'max:10', 'unique:users,phone', 'unique:blood_banks,phone'],
            'representative.national_id' => ['required', 'digits:9', app(UniqueNationalId::class)],
            'representative.password' => ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
        ]);

        $result = DB::transaction(function () use ($data, $nationalIds): array {
            $bank = BloodBank::create([
                'name' => $data['name'],
                'email' => $data['representative']['email'],
                'phone' => $data['representative']['phone'],
                'region' => $data['region'], 'address' => $data['address'] ?? null, 'status' => 'active',
            ]);
            $rep = User::create([
                'name' => $data['representative']['name'], 'email' => $data['representative']['email'],
                'phone' => $data['representative']['phone'],
                'national_id' => $data['representative']['national_id'],
                'national_id_hash' => $nationalIds->fingerprint($data['representative']['national_id']),
                'password' => $data['representative']['password'], 'role' => UserRole::BloodBankRep,
                'status' => UserStatus::Active, 'email_verified_at' => now(), 'blood_bank_id' => $bank->id,
            ]);
            DB::table('audit_logs')->insert([
                'user_id' => request()->user()->id, 'action' => 'CREATE_BLOOD_BANK',
                'description' => 'Created blood bank '.$bank->id.' and representative '.$rep->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return compact('bank', 'rep');
        });

        return response()->json(['message' => 'تم إنشاء بنك الدم والممثل الرسمي بنجاح.', 'data' => [
            'bank' => $result['bank'], 'representative' => $result['rep'],
        ]], 201);
    }

    public function updateStatus(Request $request, BloodBank $bank): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required_if' => 'سبب التوقيف مطلوب.',
            'reason.min' => 'سبب التوقيف يجب أن يكون 3 أحرف على الأقل.',
        ]);
        DB::transaction(function () use ($bank, $data): void {
            $reason = $data['status'] === 'suspended' ? trim($data['reason']) : null;
            $bank->update(['status' => $data['status'], 'suspension_reason' => $reason]);
            if ($data['status'] === 'suspended') {
                User::where('blood_bank_id', $bank->id)->each(fn (User $user) => $user->tokens()->delete());
            }
            DB::table('audit_logs')->insert([
                'user_id' => request()->user()->id, 'action' => 'UPDATE_BLOOD_BANK_STATUS',
                'description' => 'Changed blood bank '.$bank->id.' status to '.$data['status'].($reason ? ': '.$reason : ''),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return response()->json(['message' => 'تم تحديث حالة المؤسسة بنجاح.', 'data' => $bank->fresh()]);
    }

    private function requireAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === UserRole::SystemAdmin, 403, 'لا تملك صلاحية تنفيذ هذا الإجراء.');
    }
}
