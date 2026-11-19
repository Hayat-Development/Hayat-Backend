<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BloodInventoryController;
use App\Http\Controllers\Api\V1\BloodBankController;
use App\Http\Controllers\Api\V1\DonationRequestController;
use App\Http\Controllers\Api\V1\DonationResponseController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\NotificationController;
// مسار عام لجلب معلومات المستخدم الحالي
Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// مسارات الـ API للنسخة الأولى (V1)
Route::prefix('v1')->group(function () {

    // مسارات المصادقة وتفعيل الحساب
    Route::post('/auth/activate', [AuthController::class, 'activate']);

    // مسارات الموظفين الخاصة بالممثل الرسمي (Organization Staff)
    Route::get('/org/staff', [StaffController::class, 'index']);          
    Route::post('/org/staff', [StaffController::class, 'store']);         
    Route::patch('/org/staff/{id}/status', [StaffController::class, 'updateStatus']); 

    // مسارات مخزون الدم (Blood Inventories)
    Route::get('/blood-inventories', [BloodInventoryController::class, 'index']);      
    Route::post('/blood-inventories', [BloodInventoryController::class, 'store']);     

    // مسارات بنوك الدم (Blood Banks)
    Route::get('/banks', [BloodBankController::class, 'index']);                  
    Route::post('/banks', [BloodBankController::class, 'store']);                 
    Route::patch('/banks/{id}/status', [BloodBankController::class, 'updateStatus']); 

    // مسارات طلبات التبرع (Donation Requests)
    Route::get('/donation-requests', [DonationRequestController::class, 'index']);   // عرض طلبات التبرع
    Route::post('/donation-requests', [DonationRequestController::class, 'store']);  // إنشاء طلب تبرع جديد
    // مسارات استجابات المتبرعين (Donation Responses)
    Route::get('/donation-responses', [DonationResponseController::class, 'index']);
    Route::post('/donation-responses', [DonationResponseController::class, 'store']);
    // مسار التقارير والإحصائيات (Reports)
    Route::get('/reports/statistics', [ReportController::class, 'statistics']);
    // مسارات الإشعارات (Notifications) - تتطلب مصادقة المستخدم
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    });
});