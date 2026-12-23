<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BloodInventory;
use Illuminate\Http\Request;

class BloodInventoryController extends Controller
{
    // استعراض مخزون الدم
    public function index()
    {
        $inventories = BloodInventory::with('bloodBank')->get();

        return response()->json([
            'status' => 'success',
            'data' => $inventories
        ]);
    }

    // إضافة أو تحديث مخزون الدم
    public function store(Request $request)
    {
        $validated = $request->validate([
            'blood_bank_id' => 'required|exists:blood_banks,id',
            'blood_type' => 'required|string|in:A+,A-,B+,B-,AB+,AB-,O+,O-',
            'quantity' => 'required|integer|min:0',
        ]);

        $inventory = BloodInventory::updateOrCreate(
            [
                'blood_bank_id' => $validated['blood_bank_id'],
                'blood_type' => $validated['blood_type'],
            ],
            [
                'quantity' => $validated['quantity'],
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Blood inventory saved successfully',
            'data' => $inventory
        ], 201);
    }
}