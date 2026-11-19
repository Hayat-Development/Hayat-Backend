<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    /**
     * عرض قائمة الموظفين
     */
    public function index(Request $request): JsonResponse
    {
        $query = DB::table('users')->where('role', 'staff');

        // البحث بالاسم أو البريد الإلكتروني
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $staff = $query->paginate(10);

        return response()->json([
            'status' => 'success',
            'data' => $staff
        ], 200);
    }

    /**
     * إضافة موظف جديد
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'unique:users,phone'],
            'blood_bank_id' => ['required', 'exists:blood_banks,id'],
        ]);

        // توليد رقم هويّة وهمي فريد لتجنب تكرار الـ Unique Key
        $uniqueNationalId = 'ID-' . uniqid() . '-' . rand(100, 999);

        $userId = DB::table('users')->insertGetId([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'],
            'national_id' => $uniqueNationalId,
            'blood_bank_id' => $validated['blood_bank_id'],
            'role' => 'staff',
            'status' => 'pending',
            'password' => Hash::make(uniqid()), // كلمة مرور مؤقتة
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // تسجيل العملية في سجل التدقيق (Audit Logs)
        DB::table('audit_logs')->insert([
            'user_id' => null, // يمكن وضعه auth()->id() لاحقاً عند تفعيل المصادقة الكاملة
            'action' => 'CREATE_STAFF',
            'description' => 'تم إضافة موظف جديد بريد: ' . $validated['email'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم إضافة الموظف بنجاح وحالته معلقة بانتظار التفعيل.',
            'data' => [
                'id' => $userId,
                'email' => $validated['email']
            ]
        ], 201);
    }

    /**
     * تحديث حالة الموظف (تفعيل / إيقاف)
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended'])],
        ]);

        $user = DB::table('users')->where('id', $id)->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'الموظف غير موجود.'
            ], 404);
        }

        DB::table('users')->where('id', $id)->update([
            'status' => $validated['status'],
            'updated_at' => now(),
        ]);

        // تسجيل العملية في سجل التدقيق
        DB::table('audit_logs')->insert([
            'user_id' => null,
            'action' => 'UPDATE_STAFF_STATUS',
            'description' => 'تم تغيير حالة الموظف صاحب البريد ' . $user->email . ' إلى: ' . $validated['status'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث حالة الموظف بنجاح.',
        ], 200);
    }
}