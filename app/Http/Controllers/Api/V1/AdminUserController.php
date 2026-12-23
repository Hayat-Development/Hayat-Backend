<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\UserSuspensionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $users = $this->manageUsers()
            ->inSuspensionList($request->has('suspended') ? $request->boolean('suspended') : null)
            ->with('donorProfile:user_id,blood_type,blood_type_status,blood_type_verified_at,blood_type_verified_by_blood_bank_id,blood_type_verified_by_user_id')
            ->with('donorProfile.bloodTypeVerifiedByBank:id,name')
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

    public function updateStatus(Request $request, int $userId, UserSuspensionService $suspensions): JsonResponse
    {
        $this->requireAdmin($request);
        $user = $suspensions->update($request, $this->manageUsers(), $userId, 'ADMIN_UPDATE_USER_STATUS');

        return response()->json(['message' => 'تم تحديث حالة المستخدم بنجاح.', 'data' => $user]);
    }

    public function destroyPermanently(Request $request, int $userId, UserSuspensionService $suspensions): JsonResponse
    {
        $suspensions->deletePermanently($this->requireAdmin($request), $this->manageUsers(), $userId, 'ADMIN_DELETE_USER');

        return response()->json(['message' => 'تم حذف المستخدم نهائيًا.']);
    }

    private function manageUsers(): Builder
    {
        return User::query()->where('role', '!=', UserRole::SystemAdmin->value);
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->role === UserRole::SystemAdmin, 403, 'لا تملك صلاحية تنفيذ هذا الإجراء.');

        return $user;
    }
}
