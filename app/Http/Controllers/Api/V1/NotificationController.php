<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    // جلب جميع إشعارات المستخدم الحالي
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        
        // جلب الإشعارات مرتبة من الأحدث للأقدم
        $notifications = $user->notifications()->latest()->get();

        return response()->json([
            'status' => 'success',
            'data' => $notifications
        ]);
    }

    // تحديد إشعار معين أنه مقروء
    public function markAsRead(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        
        $notification = $user->notifications()->where('id', $id)->first();

        if (!$notification) {
            return response()->json([
                'status' => 'error',
                'message' => 'الإشعار غير موجود'
            ], 404);
        }

        $notification->update(['read_at' => now()]);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تحديث الإشعار كمقروء'
        ]);
    }
}