<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\BloodBankController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\StaffController;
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

    Route::middleware(['auth:sanctum', 'active.account', 'throttle:api'])->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/banks', [BloodBankController::class, 'index']);
        Route::post('/banks', [BloodBankController::class, 'store']);
        Route::patch('/banks/{bank}/status', [BloodBankController::class, 'updateStatus']);
        Route::get('/admin/users', [AdminUserController::class, 'index']);
        Route::patch('/admin/users/{user}/status', [AdminUserController::class, 'updateStatus']);
        Route::get('/org/staff', [StaffController::class, 'index']);
        Route::post('/org/staff', [StaffController::class, 'store']);
        Route::patch('/org/staff/{staff}/status', [StaffController::class, 'updateStatus']);
    });
});
