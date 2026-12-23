<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\DonationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonationRequestController extends Controller
{
    // عرض جميع طلبات التبرع
    public function index(Request $request): JsonResponse
    {
        $requests = DonationRequest::with(['bloodBank', 'institution'])->latest()->get();

        return response()->json([
            'status' => 'success',
            'data' => $requests
        ]);
    }

    // إنشاء طلب تبرع جديد بدون إشعارات
    public function store(Request $request): JsonResponse
    {
        // التحقق من صحة البيانات المدخلة
        $validated = $request->validate([
            'blood_bank_id' => ['required', Rule::exists('blood_banks', 'id')->where('status', 'active')->whereNull('deleted_at')],
            'blood_type' => ['required', 'string', 'max:10'],
            'quantity' => ['required', 'integer', 'min:1'],
            'urgency_level' => ['nullable', Rule::in(['normal', 'urgent', 'critical'])],
            'notes' => ['nullable', 'string'],
        ]);

        // إنشاء طلب التبرع
        $donationRequest = DB::transaction(function () use ($validated): DonationRequest {
            $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->find($validated['blood_bank_id']);
            if (! $bank) {
                throw ValidationException::withMessages(['blood_bank_id' => 'المؤسسة غير متاحة للطلبات الجديدة.']);
            }

            return DonationRequest::create([
                'institution_id' => $bank->id,
                'institution_name' => $bank->name,
                'blood_type' => $validated['blood_type'],
                'quantity' => $validated['quantity'],
                'urgency' => $validated['urgency_level'] ?? 'normal',
                'notes' => $validated['notes'] ?? null,
                'status' => 'pending',
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'تم إنشاء طلب التبرع بنجاح',
            'data' => $donationRequest
        ], 201);
    }
}
