<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class LookupController extends Controller
{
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
