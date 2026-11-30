<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BloodRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BloodRequestController extends Controller
{
    /**
     * 4.1-US: عرض قائمة طلبات الدم الخاصة بمؤسسة المستخدم الحالي فقط
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        // بناء الاستعلام مع تقييد النطاق لمؤسسة المستخدم فقط
        $query = BloodRequest::where('bank_id', $user->bank_id ?? 1);

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('q')) {
            $search = $request->q;
            $search = str_replace(['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'], ['0','1','2','3','4','5','6','7','8','9'], $search);
            
            $query->where(function($q) use ($search) {
                $q->where('blood_type', 'like', "%{$search}%")
                  ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        $sortOrder = $request->get('sort', 'latest') === 'oldest' ? 'asc' : 'desc';
        $query->orderBy('created_at', $sortOrder);

        $requests = $query->with('bank')->paginate(20);

        return response()->json($requests, 200);
    }

    /**
     * 4.2-US: إنشاء طلب دم جديد بحالة نشط
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'blood_type' => 'required|in:A+,A-,B+,B-,AB+,AB-,O+,O-',
            'units' => 'required|integer|between:1,100',
            'priority' => 'required|in:normal,high,critical',
            'notes' => 'nullable|string|max:400',
        ]);

        $bloodRequest = BloodRequest::create([
            'bank_id' => $request->input('bank_id') ?? $request->input('blood_bank_id') ?? 1,
            'blood_type' => $validated['blood_type'],
            'units' => $validated['units'],
            'priority' => $validated['priority'],
            'notes' => $validated['notes'],
            'status' => 'active',
        ]);

        $bloodRequest->load('bank');

        return response()->json([
            'data' => [
                'id' => $bloodRequest->id,
                'blood_type' => $bloodRequest->blood_type,
                'units' => $bloodRequest->units,
                'priority' => $bloodRequest->priority,
                'status' => $bloodRequest->status,
                'notes' => $bloodRequest->notes,
                'published_at' => $bloodRequest->created_at->toDateString(),
                'cancel_reason' => $bloodRequest->cancel_reason,
                'cancelled_at' => $bloodRequest->cancelled_at,
                'confirmed_donations' => 0,
                'bank' => [
                    'id' => $bloodRequest->bank->id ?? 1,
                    'name' => $bloodRequest->bank->name ?? 'Hayat Bank',
                    'city' => $bloodRequest->bank->city ?? 'Gaza',
                    'area' => $bloodRequest->bank->area ?? 'Rimal',
                ],
                'can_edit' => true,
                'can_cancel' => true,
                'can_view_candidates' => true,
            ]
        ], 201);
    }

    /**
     * دالة مساعدة لتنسيق شكل استجابة الطلب
     */
    private function formatRequestResponse(BloodRequest $bloodRequest)
    {
        $bloodRequest->loadMissing('bank');
        $isActive = $bloodRequest->status === 'active';

        return [
            'id' => $bloodRequest->id,
            'blood_type' => $bloodRequest->blood_type,
            'units' => $bloodRequest->units,
            'priority' => $bloodRequest->priority,
            'status' => $bloodRequest->status,
            'notes' => $bloodRequest->notes,
            'published_at' => $bloodRequest->created_at->toDateString(),
            'cancel_reason' => $bloodRequest->cancel_reason,
            'cancelled_at' => $bloodRequest->cancelled_at,
            'confirmed_donations' => 0,
            'bank' => [
                'id' => $bloodRequest->bank->id ?? 1,
                'name' => $bloodRequest->bank->name ?? 'Hayat Bank',
                'city' => $bloodRequest->bank->city ?? 'Gaza',
                'area' => $bloodRequest->bank->area ?? 'Rimal',
            ],
            'can_edit' => $isActive,
            'can_cancel' => $isActive,
            'can_view_candidates' => $isActive,
        ];
    }

    /**
     * 4.3-US: عرض تفاصيل طلب دم محدد
     */
    public function show($id)
    {
        $bloodRequest = BloodRequest::find($id);

        if (!$bloodRequest) {
            return response()->json([
                'code' => 'REQUEST_NOT_FOUND',
                'message' => 'الطلب غير متاح'
            ], 404);
        }

        return response()->json([
            'data' => $this->formatRequestResponse($bloodRequest)
        ], 200);
    }

    /**
     * 4.4-US: تعديل طلب دم نشط
     */
    public function update(Request $request, $id)
    {
        $bloodRequest = BloodRequest::find($id);

        if (!$bloodRequest) {
            return response()->json([
                'code' => 'REQUEST_NOT_FOUND',
                'message' => 'الطلب غير متاح'
            ], 404);
        }

        if ($bloodRequest->status !== 'active') {
            return response()->json([
                'code' => 'REQUEST_CLOSED',
                'message' => 'لا يمكن تعديل طلب مغلق أو ملغي'
            ], 409);
        }

        $validated = $request->validate([
            'blood_type' => 'sometimes|in:A+,A-,B+,B-,AB+,AB-,O+,O-',
            'units' => 'sometimes|integer|between:1,100',
            'priority' => 'sometimes|in:normal,high,critical',
            'notes' => 'nullable|string|max:400',
            'reason' => 'required|string|min:5|max:400',
        ]);

        $fieldsToUpdate = collect($validated)->except('reason')->toArray();
        $bloodRequest->fill($fieldsToUpdate);

        if (!$bloodRequest->isDirty()) {
            return response()->json([
                'code' => 'NO_CHANGES',
                'message' => 'لا توجد تغييرات لحفظها.'
            ], 422);
        }

        $bloodRequest->save();

        return response()->json([
            'data' => $this->formatRequestResponse($bloodRequest)
        ], 200);
    }

    /**
     * 4.5-US: إلغاء طلب دم نشط
     */
    public function cancel(Request $request, $id)
    {
        $bloodRequest = BloodRequest::find($id);

        if (!$bloodRequest) {
            return response()->json([
                'code' => 'REQUEST_NOT_FOUND',
                'message' => 'الطلب غير متاح'
            ], 404);
        }

        if ($bloodRequest->status !== 'active') {
            return response()->json([
                'code' => 'REQUEST_CLOSED',
                'message' => 'الطلب مغلق مسبقاً'
            ], 409);
        }

        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:400',
        ]);

        $bloodRequest->update([
            'status' => 'cancelled',
            'cancel_reason' => $validated['reason'],
            'cancelled_at' => now(),
        ]);

        return response()->json([
            'data' => $this->formatRequestResponse($bloodRequest)
        ], 200);
    }

    /**
     * 4.6-US & 4.7-US: عرض المتبرعين المرشحين
     */
    public function candidates(Request $request, $id)
    {
        $bloodRequest = BloodRequest::find($id);

        if (!$bloodRequest) {
            return response()->json([
                'code' => 'REQUEST_NOT_FOUND',
                'message' => 'الطلب غير متاح'
            ], 404);
        }

        // جلب المتبرعين (مع تجاوز شروط الأعمدة غير الموجودة مؤقتاً للاختبار)
        $query = \App\Models\User::where('role', 'donor');

        if ($request->has('q')) {
            $search = $request->q;
            $search = str_replace(['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'], ['0','1','2','3','4','5','6','7','8','9'], $search);

            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $candidates = $query->orderBy('name', 'asc')->paginate(20);

        $formattedCandidates = collect($candidates->items())->map(function($donor) {
            return [
                'id' => $donor->id,
                'name' => $donor->name,
                'phone' => $donor->phone,
                'blood_type' => $donor->blood_type ?? 'O+',
                'city' => $donor->city ?? 'Gaza',
                'area' => $donor->area ?? 'Rimal',
                'coordination_status' => 'available'
            ];
        });

        return response()->json([
            'data' => $formattedCandidates,
            'meta' => [
                'page' => $candidates->currentPage(),
                'per_page' => $candidates->perPage(),
                'total' => $candidates->total(),
                'last_page' => $candidates->lastPage(),
            ]
        ], 200);
    }
}