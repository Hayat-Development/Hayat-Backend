<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LookupController extends Controller
{
    public function bloodBanks(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $banks = BloodBank::where('status', 'active');
        if ($user?->role === UserRole::Donor) {
            $banks->where('city', $user->donorProfile?->city)->whereNotNull('city');
        }
        return response()->json([
            'data' => $banks->orderBy('name')->get(['id', 'name', 'region', 'city', 'area']),
        ]);
    }

    public function locations(): JsonResponse
    {
        $locations = collect(config('hayat_locations'))
            ->map(fn (array $areas, string $city): array => ['city' => $city, 'areas' => $areas])
            ->values();

        return response()->json(['data' => $locations]);
    }

    public function bloodTypes(): JsonResponse
    {
        return response()->json([
            'data' => [
                ['value' => null, 'label' => 'لا أعرف فصيلة دمي'],
                ['value' => 'O+', 'label' => 'O+'],
                ['value' => 'O-', 'label' => 'O-'],
                ['value' => 'A+', 'label' => 'A+'],
                ['value' => 'A-', 'label' => 'A-'],
                ['value' => 'B+', 'label' => 'B+'],
                ['value' => 'B-', 'label' => 'B-'],
                ['value' => 'AB+', 'label' => 'AB+'],
                ['value' => 'AB-', 'label' => 'AB-'],
            ],
        ]);
    }
}
