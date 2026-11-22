<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDonorAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()->role !== UserRole::Donor) {
            return response()->json(['message' => 'هذا المسار مخصص للمتبرعين.', 'code' => 'FORBIDDEN'], 403);
        }

        if ($request->user()->status === UserStatus::Suspended) {
            return response()->json(['message' => 'هذا الحساب موقوف.', 'code' => 'ACCOUNT_SUSPENDED'], 403);
        }

        return $next($request);
    }
}
