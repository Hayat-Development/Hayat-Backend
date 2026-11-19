<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationStatus;
use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->isActive()) {
            return response()->json(['message' => 'الحساب غير نشط.', 'code' => 'ACCOUNT_INACTIVE'], 403);
        }
        if (in_array($user->role, [UserRole::BloodBankRep, UserRole::BankStaff], true)) {
            if (! $user->bloodBank) {
                return response()->json(['message' => 'الحساب غير مرتبط ببنك دم.', 'code' => 'BLOOD_BANK_MISSING'], 403);
            }
            if ($user->bloodBank->status !== 'active') {
                return response()->json(['message' => 'المؤسسة موقوفة حالياً.', 'code' => 'ORGANIZATION_SUSPENDED'], 403);
            }
        }
        if ($user->role === UserRole::OrganizationRepresentative) {
            $membership = $user->organizationMembership()->with('organization')->first();
            if (! $membership || $membership->status !== 'active') {
                return response()->json(['message' => 'عضوية المؤسسة غير نشطة.', 'code' => 'ORGANIZATION_MEMBERSHIP_INACTIVE'], 403);
            }
            if ($membership->organization->status !== OrganizationStatus::Active) {
                return response()->json(['message' => 'المؤسسة موقوفة حالياً.', 'code' => 'ORGANIZATION_SUSPENDED'], 403);
            }
        }
        return $next($request);
    }
}
