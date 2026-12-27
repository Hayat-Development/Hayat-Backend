<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\BloodRequest;
use App\Services\BloodRequestCoordination;
use App\Models\User;
use App\Rules\UniqueNationalId;
use App\Support\Digits;
use App\Support\NationalIdProtector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class BloodBankController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        return response()->json(['data' => BloodBank::query()
            ->inSuspensionList($request->has('suspended') ? $request->boolean('suspended') : null)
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
            'region' => ['required_without:city', 'nullable', 'string', 'max:120'],
            ...$this->locationRules($request, false),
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
                'city' => $data['city'] ?? null, 'area' => $data['area'] ?? null,
                'region' => isset($data['city']) ? $data['city'].'، '.$data['area'] : $data['region'],
                'address' => $data['address'] ?? null, 'status' => 'active',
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

    public function updateLocation(Request $request, int $bankId): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate($this->locationRules($request, true));
        $bank = BloodBank::query()->findOrFail($bankId);
        $bank->update([...$data, 'region' => $data['city'].'، '.$data['area']]);

        return response()->json(['data' => $bank]);
    }

    private function locationRules(Request $request, bool $required): array
    {
        $areas = config('hayat_locations');

        return [
            'city' => [$required ? 'required' : 'required_with:area', 'string', Rule::in(array_keys($areas))],
            'area' => [$required ? 'required' : 'required_with:city', 'string', Rule::in($areas[$request->string('city')->toString()] ?? [])],
        ];
    }

    public function updateStatus(Request $request, int $bankId, BloodRequestCoordination $coordination): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required_if' => 'سبب التوقيف مطلوب.',
            'reason.min' => 'سبب التوقيف يجب أن يكون 3 أحرف على الأقل.',
        ]);
        $bank = DB::transaction(function () use ($bankId, $data, $coordination, $request): BloodBank {
            $bank = BloodBank::withTrashed()->lockForUpdate()->findOrFail($bankId);
            abort_if($bank->trashed() && $data['status'] === 'suspended', 409, 'هذه المؤسسة موقوفة بالفعل.');
            $reason = $data['status'] === 'suspended' ? trim($data['reason']) : null;
            $bank->fill(['status' => $data['status'], 'suspension_reason' => $reason]);
            if ($bank->trashed()) {
                $bank->restore();
            } else {
                $bank->save();
            }
            if ($data['status'] === 'suspended') {
                app(\App\AppointmentService::class)->suspend($request->user(), bank: $bankId);
                $this->revokeBankTokens($bank);
                BloodRequest::where('bank_id', $bankId)->where('status', 'active')->lockForUpdate()->eachById(
                    fn (BloodRequest $row) => $coordination->release($row, 'bank_suspended', $request->user()));
            }
            DB::table('audit_logs')->insert([
                'user_id' => request()->user()->id, 'action' => 'UPDATE_BLOOD_BANK_STATUS',
                'description' => 'Changed blood bank '.$bank->id.' status to '.$data['status'].($reason ? ': '.$reason : ''),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $bank;
        });
        return response()->json(['message' => 'تم تحديث حالة المؤسسة بنجاح.', 'data' => $bank]);
    }

    public function destroyPermanently(Request $request, int $bankId, BloodRequestCoordination $coordination): JsonResponse
    {
        $this->requireAdmin($request);

        DB::transaction(function () use ($request, $bankId, $coordination): void {
            $bank = BloodBank::withTrashed()->lockForUpdate()->findOrFail($bankId);
            abort_unless($bank->trashed() || $bank->status === 'suspended', 409, 'أوقف المؤسسة قبل حذفها نهائيًا.');
            app(\App\AppointmentService::class)->suspend($request->user(), bank: $bankId);
            BloodRequest::where('bank_id', $bankId)->where('status', 'active')->lockForUpdate()->eachById(function (BloodRequest $row) use ($coordination, $request): void {
                $row->update(['status' => 'cancelled', 'cancel_reason' => 'حُذفت المؤسسة.', 'cancelled_at' => now()]);
                $coordination->release($row, 'request_cancelled', $request->user());
            });

            $team = $bank->users()->withTrashed()
                ->whereIn('role', [UserRole::BloodBankRep->value, UserRole::BankStaff->value])
                ->lockForUpdate()->get();

            DB::table('donation_requests')
                ->where(fn ($query) => $query->where('institution_id', $bankId)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('institution_id')
                        ->whereIn('blood_bank_id', $team->modelKeys())))
                ->update([
                    'institution_name' => $bank->name,
                    'institution_archived_at' => now(),
                ]);

            foreach ($team as $member) {
                $member->tokens()->delete();
                $member->organizationMembership()->delete();
                DB::table('password_reset_tokens')->where('email', $member->email)->delete();
                $member->forceDelete();
            }
            DB::table('blood_requests')->where('bank_id', $bankId)->whereNull('bank_name')->update([
                'bank_name' => $bank->name, 'bank_city' => $bank->city, 'bank_area' => $bank->area,
            ]);
            $bank->forceDelete();
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id,
                'action' => 'DELETE_BLOOD_BANK',
                'description' => 'Permanently deleted blood bank '.$bankId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => 'تم حذف المؤسسة نهائيًا.']);
    }

    private function revokeBankTokens(BloodBank $bank): void
    {
        PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $bank->users()->withTrashed()->select('id'))
            ->delete();
    }

    private function requireAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === UserRole::SystemAdmin, 403, 'لا تملك صلاحية تنفيذ هذا الإجراء.');
    }
}
