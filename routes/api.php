<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\BloodBankController;
use App\Http\Controllers\Api\V1\DonorEmailChangeController;
use App\Http\Controllers\Api\V1\DonorProfileController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Middleware\EnsureDonorAccount;
use App\Http\Middleware\EnsureSprintFourBank;
use App\Http\Controllers\Api\V1\BankDonorHistoryController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\BloodRequestController;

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
            Route::post('/profile/email/change', [DonorEmailChangeController::class, 'start'])->middleware('throttle:donor-email-send');
            Route::post('/profile/email/resend', [DonorEmailChangeController::class, 'resend'])->middleware('throttle:donor-email-send');
            Route::post('/profile/email/verify', [DonorEmailChangeController::class, 'verify']);
            Route::delete('/profile/email/change', [DonorEmailChangeController::class, 'cancel']);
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
        Route::get('/donors', [BankDonorHistoryController::class, 'lookup']);
        Route::patch('/donors/{id}/donation-history', [BankDonorHistoryController::class, 'update'])->whereNumber('id');
    });
