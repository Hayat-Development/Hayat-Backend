<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BloodInventory;
use App\Models\BloodBank;
use App\Models\DonationRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    // جلب الإحصائيات العامة للمشرف أو بنك الدم
    public function statistics(Request $request): JsonResponse
    {
        // إحصائيات عامة
        $totalUsers = User::count();
        $totalDonors = User::where('role', 'donor')->count(); // أو حسب عمود الدور لديكِ
        $totalBloodBanks = BloodBank::count();
        $totalRequests = DonationRequest::count();
        
        // طلبات التبرع مقسمة حسب الحالة
        $requestsByStatus = DonationRequest::selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        // مخزون الدم الإجمالي متصنفاً حسب فصيلة الدم
        $bloodInventory = BloodInventory::selectRaw('blood_type, sum(quantity) as total_quantity')
            ->groupBy('blood_type')
            ->get();

        return response()->json([
            'status' => 'success',
            'message' => 'تم جلب الإحصائيات بنجاح',
            'data' => [
                'overview' => [
                    'total_users' => $totalUsers,
                    'total_donors' => $totalDonors,
                    'total_blood_banks' => $totalBloodBanks,
                    'total_donation_requests' => $totalRequests,
                ],
                'requests_by_status' => $requestsByStatus,
                'blood_inventory_summary' => $bloodInventory,
            ]
        ], 200);
    }
}