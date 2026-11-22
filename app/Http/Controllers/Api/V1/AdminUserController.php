<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $users = User::query()
            ->with('donorProfile:user_id,blood_type,blood_type_status,blood_type_verified_at,blood_type_verified_by_blood_bank_id,blood_type_verified_by_user_id')
            ->with('donorProfile.bloodTypeVerifiedByBank:id,name')
            ->where('role', '!=', UserRole::SystemAdmin->value)
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request): void {
                $search = $request->string('search')->toString();
                $query->where(fn ($nested) => $nested
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%"));
            })
            ->latest()
            ->paginate(20);

        return response()->json(['data' => $users]);
    }

    public function updateStatus(Request $request, User $user): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        abort_if($user->role === UserRole::SystemAdmin, 403, 'لا يمكن تعديل حالة مدير نظام آخر.');

        $data = $request->validate([
            'status' => ['required', Rule::in([UserStatus::Active->value, UserStatus::Suspended->value])],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required_if' => 'سبب التوقيف مطلوب.',
            'reason.min' => 'سبب التوقيف يجب أن يكون 3 أحرف على الأقل.',
        ]);

        DB::transaction(function () use ($admin, $user, $data): void {
            $reason = $data['status'] === UserStatus::Suspended->value ? trim($data['reason']) : null;
            $user->update(['status' => $data['status'], 'suspension_reason' => $reason]);

            if ($data['status'] === UserStatus::Suspended->value) {
                $user->tokens()->delete();
            }

            DB::table('audit_logs')->insert([
                'user_id' => $admin->id,
                'action' => 'ADMIN_UPDATE_USER_STATUS',
                'description' => 'Changed user '.$user->id.' status to '.$data['status'].($reason ? ': '.$reason : ''),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'message' => 'تم تحديث حالة المستخدم بنجاح.',
            'data' => $user->fresh(),
        ]);
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->role === UserRole::SystemAdmin, 403, 'لا تملك صلاحية تنفيذ هذا الإجراء.');

        return $user;
    }
}
