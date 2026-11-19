<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class BloodBankController extends Controller{
    /**
     * عرض قائمة بنوك الدم (خاص بمدير النظام)
     */
    public function index(Request $request): JsonResponse
    {
        // جلب البنوك مع ممثليهم الرسميين إن وُجدوا
        $banks = BloodBank::with(['users' => function($query) {
            $query->where('role', 'bank_rep');
        }])->get();

        return response()->json([
            'status' => 'success',
            'data' => $banks
        ]);
    }

    /**
     * إنشاء بنك دم جديد مع الممثل الرسمي الأول في عملية واحدة (DB::transaction)
     */
   public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'email', 'unique:blood_banks,email', 'unique:users,email'],
            'phone' => ['required', 'string', 'unique:users,phone'], // تم إزالة الشرط الخاص بجدول blood_banks إذا لم يكن العمود موجوداً
            'region' => ['required', 'string'],
            
            // بيانات الممثل الرسمي الأول
            'rep_name' => ['required', 'string'],
            'rep_email' => ['required', 'email', 'unique:users,email'],
            'rep_phone' => ['required', 'string', 'unique:users,phone'],
        ]);

        return DB::transaction(function () use ($validated) {
            // 1. إنشاء بنك الدم بحالة active افتراضياً (بدون تمرير phone إذا لم يكن العمود موجوداً، أو أضيفي العمود للجدول)
            $bank = BloodBank::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'region' => $validated['region'],
                'status' => 'active',
            ]);

            // 2. إنشاء الممثل الرسمي الأول وربطه بالبنك ودور bank_rep
           // 2. إنشاء الممثل الرسمي الأول وربطه بالبنك ودور bank_rep
            $rep = User::create([
                'name' => $validated['rep_name'],
                'email' => $validated['rep_email'],
                'phone' => $validated['rep_phone'],
                'national_id' => '123456789', // إضافة قيمة مؤقتة لـ national_id لتجاوز الخطأ
                'password' => Hash::make('12345678'), 
                'role' => 'bank_rep',
                'blood_bank_id' => $bank->id,
                'status' => 'pending', 
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'تم إنشاء بنك الدم وممثله الرسمي بنجاح',
                'data' => [
                    'bank' => $bank,
                    'representative' => $rep
                ]
            ], 201);
        });
    }

    /**
     * إيقاف أو تفعيل بنك الدم (خاص بمدير النظام) 2.8-US
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $bank = BloodBank::findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', 'in:active,suspended']
        ]);

        $bank->update([
            'status' => $validated['status']
        ]);

        // إذا تم إيقاف المؤسسة، نقوم بحذف توكنات كافة موظفيها وممثلها لتسجيل خروجهم فوراً
        if ($validated['status'] === 'suspended') {
            User::where('blood_bank_id', $bank->id)->each(function ($user) {
                $user->tokens()->delete();
            });
        }

        return response()->json([
            'status' => 'success',
            'message' => $validated['status'] === 'suspended' ? 'تم إيقاف المؤسسة بنجاح' : 'تم إعادة تفعيل المؤسسة بنجاح',
            'data' => $bank
        ]);
    }
}