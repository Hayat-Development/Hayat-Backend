<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DonationRequest;
use App\Models\DonationResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DonationResponseController extends Controller
{
    /**
     * عرض قائمة استجابات المتبرعين
     */
    public function index(Request $request): JsonResponse
    {
        $responses = DonationResponse::with(['donationRequest', 'user'])->latest()->get();

        return response()->json([
            'status' => 'success',
            'data' => $responses
        ]);
    }

    /**
     * تقديم استجابة جديدة من متبرع لطلب تبرع بالدم
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'donation_request_id' => ['required', 'exists:donation_requests,id'],
            'user_id' => ['nullable', 'exists:users,id'],
            'notes' => ['nullable', 'string'],
        ]);

        $donationResponse = DB::transaction(function () use ($validated, $user): DonationResponse {
            $donationRequest = DonationRequest::query()->lockForUpdate()->find($validated['donation_request_id']);
            if (! $donationRequest || $donationRequest->institution_archived_at !== null) {
                throw ValidationException::withMessages(['donation_request_id' => 'هذا الطلب مؤرشف وغير متاح لاستجابات جديدة.']);
            }

            return DonationResponse::create([
                'donation_request_id' => $validated['donation_request_id'],
                'user_id' => $user ? $user->id : ($validated['user_id'] ?? 1),
                'status' => 'pending',
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        return response()->json([
            'message' => 'تم تقديم طلب التبرع بنجاح وننتظر موافقة الجهة المعنية',
            'data' => $donationResponse
        ], 201);
    }
}
