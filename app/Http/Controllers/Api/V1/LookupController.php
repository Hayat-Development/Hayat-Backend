<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use Illuminate\Http\JsonResponse;

class LookupController extends Controller
{
    public function bloodBanks(): JsonResponse
    {
        return response()->json([
            'data' => BloodBank::where('status', 'active')->orderBy('name')->get(['id', 'name', 'region']),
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
