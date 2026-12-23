<?php

use App\Http\Controllers\Api\BloodRequestController;
use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BankDonorHistoryController;
use App\Http\Controllers\Api\V1\BankVoluntaryRequestController;
use App\Http\Controllers\Api\V1\BloodBankController;
use App\Http\Controllers\Api\V1\BloodRequestNoticeController;
use App\Http\Controllers\Api\V1\BloodRequestResponseController;
use App\Http\Controllers\Api\V1\BloodTypeVerificationController;
use App\Http\Controllers\Api\V1\DonorEmailChangeController;
use App\Http\Controllers\Api\V1\DonorProfileController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\VoluntaryRequestController;
use App\Http\Middleware\EnsureDonorAccount;
use App\Http\Middleware\EnsureSprintFourBank;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/auth/email/verify', [EmailVerificationController::class, 'verify'])->middleware('throttle:verify-email');
    Route::post('/auth/email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:resend-verification');
    Route::patch('/auth/email', [EmailVerificationController::class, 'updateEmail'])->middleware('throttle:resend-verification');
    Route::post('/auth/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:forgot-password');
    Route::post('/auth/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:reset-password');
    Route::get('/lookups/blood-types', [LookupController::class, 'bloodTypes'])->middleware('throttle:api');
    Route::get('/lookups/blood-banks', [LookupController::class, 'bloodBanks'])->middleware('throttle:api');
    Route::get('/lookups/locations', [LookupController::class, 'locations'])->middleware('throttle:api');

    Route::prefix('donor')->middleware(['auth:sanctum', EnsureDonorAccount::class, 'active.account', 'throttle:api'])
        ->group(function (): void {
            Route::get('/profile', [DonorProfileController::class, 'show']);
            Route::patch('/profile', [DonorProfileController::class, 'update']);
            Route::patch('/preferences', [DonorProfileController::class, 'preferences']);
            Route::get('/requests', [BloodRequestResponseController::class, 'index']);
            Route::get('/requests/{id}', [BloodRequestResponseController::class, 'show'])->whereNumber('id');
            Route::put('/requests/{id}/response', [BloodRequestResponseController::class, 'respond'])->whereNumber('id');
            Route::get('/active-commitment', [BloodRequestResponseController::class, 'active']);
            Route::get('/notifications', [BloodRequestNoticeController::class, 'index'])->name('donor.notices.index');
            Route::patch('/notifications/{id}/read', [BloodRequestNoticeController::class, 'read'])->whereNumber('id')->name('donor.notices.read');
            Route::patch('/notifications/read-all', [BloodRequestNoticeController::class, 'readAll'])->name('donor.notices.read-all');
            Route::post('/profile/email/change', [DonorEmailChangeController::class, 'start'])->middleware('throttle:donor-email-send');
            Route::post('/profile/email/resend', [DonorEmailChangeController::class, 'resend'])->middleware('throttle:donor-email-send');
            Route::post('/profile/email/verify', [DonorEmailChangeController::class, 'verify']);
            Route::delete('/profile/email/change', [DonorEmailChangeController::class, 'cancel']);

            // Sprint 6 - الطلبات الطوعية والمواعيد للمتبرع
            Route::prefix('voluntary-requests')->group(function (): void {
                Route::get('/', [VoluntaryRequestController::class, 'index']);
                Route::post('/', [VoluntaryRequestController::class, 'store']);
                Route::get('/active', [VoluntaryRequestController::class, 'active']);
                Route::get('/{voluntaryRequest}', [VoluntaryRequestController::class, 'show'])->whereNumber('voluntaryRequest');
                Route::post('/{voluntaryRequest}/cancel', [VoluntaryRequestController::class, 'cancel'])->whereNumber('voluntaryRequest');
                Route::put('/{voluntaryRequest}/appointment/reply', [VoluntaryRequestController::class, 'respondAppointment'])->whereNumber('voluntaryRequest');
                // Alias للتوافق مع أي استدعاء سابق
                Route::post('/{voluntaryRequest}/appointment/respond', [VoluntaryRequestController::class, 'respondAppointment'])->whereNumber('voluntaryRequest');
            });

            // Sprint 6 - رد المتبرع على موعد استجابة حملة (فعّليها بعد إضافة الدالة في Controller)
            // Route::put('/requests/{id}/appointment/reply', [BloodRequestResponseController::class, 'replyAppointment'])->whereNumber('id');
        });

    Route::middleware(['auth:sanctum', 'active.account', 'throttle:api'])->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/banks', [BloodBankController::class, 'index']);
        Route::post('/banks', [BloodBankController::class, 'store']);
        Route::patch('/banks/{bankId}/location', [BloodBankController::class, 'updateLocation'])->whereNumber('bankId');
        Route::patch('/banks/{bankId}/status', [BloodBankController::class, 'updateStatus'])->whereNumber('bankId');
        Route::delete('/banks/{bankId}/permanent', [BloodBankController::class, 'destroyPermanently'])->whereNumber('bankId');
        Route::get('/admin/users', [AdminUserController::class, 'index']);
        Route::patch('/admin/users/{userId}/status', [AdminUserController::class, 'updateStatus'])->whereNumber('userId');
        Route::delete('/admin/users/{userId}/permanent', [AdminUserController::class, 'destroyPermanently'])->whereNumber('userId');
        Route::get('/org/staff', [StaffController::class, 'index']);
        Route::post('/org/staff', [StaffController::class, 'store']);
        Route::patch('/org/staff/{staffId}/status', [StaffController::class, 'updateStatus'])->whereNumber('staffId');
        Route::delete('/org/staff/{staffId}/permanent', [StaffController::class, 'destroyPermanently'])->whereNumber('staffId');

        // Sprint 6 - توثيق فصيلة الدم (تأكدي من اسم middleware الممثل الرسمي أو التحقق داخل الكنترولر بإرجاع 403 لـ STAFF)
        Route::post('/blood-type-verifications', [BloodTypeVerificationController::class, 'store']);
    });
});

Route::middleware(['auth:sanctum', EnsureSprintFourBank::class, 'throttle:api'])
    ->prefix('v1/bank')->group(function (): void {
        Route::get('/requests', [BloodRequestController::class, 'index']);
        Route::post('/requests', [BloodRequestController::class, 'store']);
        Route::get('/requests/{id}', [BloodRequestController::class, 'show'])->whereNumber('id');
        Route::patch('/requests/{id}', [BloodRequestController::class, 'update'])->whereNumber('id');
        Route::post('/requests/{id}/cancel', [BloodRequestController::class, 'cancel'])->whereNumber('id');
        Route::get('/requests/{id}/candidates', [BloodRequestController::class, 'candidates'])->whereNumber('id');
        Route::post('/requests/{id}/invitations', [BloodRequestResponseController::class, 'invite'])->whereNumber('id');
        Route::get('/requests/{id}/responses', [BloodRequestResponseController::class, 'responses'])->whereNumber('id');
        Route::get('/notifications', [BloodRequestNoticeController::class, 'index'])->name('bank.notices.index');
        Route::patch('/notifications/{id}/read', [BloodRequestNoticeController::class, 'read'])->whereNumber('id')->name('bank.notices.read');
        Route::patch('/notifications/read-all', [BloodRequestNoticeController::class, 'readAll'])->name('bank.notices.read-all');
        Route::get('/donors', [BankDonorHistoryController::class, 'lookup']);
        Route::patch('/donors/{id}/donation-history', [BankDonorHistoryController::class, 'update'])->whereNumber('id');

        // Sprint 6 - إدارة الطلبات الطوعية والمواعيد للمؤسسة
        Route::prefix('voluntary-requests')->group(function (): void {
            Route::get('/', [BankVoluntaryRequestController::class, 'index']);
            Route::get('/{voluntaryRequest}', [BankVoluntaryRequestController::class, 'show'])->whereNumber('voluntaryRequest');
            Route::post('/{voluntaryRequest}/appointment', [BankVoluntaryRequestController::class, 'proposeAppointment'])->whereNumber('voluntaryRequest');
            Route::post('/{voluntaryRequest}/decline', [BankVoluntaryRequestController::class, 'decline'])->whereNumber('voluntaryRequest');
            Route::post('/{voluntaryRequest}/complete', [BankVoluntaryRequestController::class, 'complete'])->whereNumber('voluntaryRequest');
        });

        // Sprint 6 - تحديد موعد استجابة حملة (فعّليها بعد إضافة الدالة في Controller)
        // Route::post('/requests/{id}/responses/{responseId}/appointment', [BloodRequestResponseController::class, 'scheduleAppointment'])
        //     ->whereNumber(['id', 'responseId']);
    });