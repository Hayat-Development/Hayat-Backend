<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DonationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DonationRequestController extends Controller
{
    // عرض جميع طلبات التبرع
    public function index(Request $request): JsonResponse
    {
        $requests = DonationRequest::with('bloodBank')->latest()->get();

        return response()->json([
            'status' => 'success',
            'data' => $requests
        ]);
    }

    // إنشاء طلب تبرع جديد بدون إشعارات
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        // التحقق من صحة البيانات المدخلة
        $validated = $request->validate([
            'blood_bank_id' => ['required', 'exists:blood_banks,id'],
            'blood_type' => ['required', 'string', 'max:10'],
            'quantity' => ['required', 'integer', 'min:1'],
            'urgency_level' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
        ]);

        // إنشاء طلب التبرع
        $donationRequest = DonationRequest::create([
            'blood_bank_id' => $validated['blood_bank_id'],
            'blood_type' => $validated['blood_type'],
            'quantity' => $validated['quantity'],
            'urgency_level' => $validated['urgency_level'] ?? 'normal',
            'notes' => $validated['notes'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم إنشاء طلب التبرع بنجاح',
            'data' => $donationRequest
        ], 201);
    }
}