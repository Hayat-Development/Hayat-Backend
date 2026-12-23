<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSprintFourBank
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! in_array($user->role, [UserRole::BloodBankRep, UserRole::BankStaff], true)) {
            return response()->json(['code' => 'FORBIDDEN_ROLE', 'message' => 'هذا الإجراء متاح لفريق المؤسسة فقط.'], 403);
        }
        if (! $user->isActive()) {
            return response()->json(['code' => 'ACCOUNT_SUSPENDED', 'message' => 'الحساب غير متاح.'], 403);
        }
        if (! $user->bloodBank()->where('status', 'active')->exists()) {
            return response()->json(['code' => 'BANK_SUSPENDED', 'message' => 'المؤسسة غير متاحة.'], 403);
        }

        return $next($request);
    }
}
