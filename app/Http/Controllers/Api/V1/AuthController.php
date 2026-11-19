<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use App\Models\User;

class AuthController extends Controller
{
    /**
     * Activate the user account and set a new password.
     */
    public function activate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        $user->update([
            'password' => Hash::make($validated['password']),
            'status' => 'active', 
            'email_verified_at' => now(),
        ]);

        // تسجيل عملية تفعيل الحساب في سجل التدقيق
        DB::table('audit_logs')->insert([
            'user_id' => $user->id,
            'action' => 'ACTIVATE_ACCOUNT',
            'description' => 'تم تفعيل الحساب بنجاح للمستخدم: ' . $user->email,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تفعيل الحساب بنجاح، يمكنك تسجيل الدخول الآن.',
        ], 200);
    }
}