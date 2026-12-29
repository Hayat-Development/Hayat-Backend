<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\BloodRequestCoordination;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BloodRequestNoticeController extends Controller
{
    public function index(Request $request, BloodRequestCoordination $coordination): JsonResponse
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:120', 'status' => 'sometimes|in:read,unread',
            'sort' => 'sometimes|in:latest,oldest', 'page' => 'sometimes|integer|min:1',
        ]);
        if ($request->routeIs('donor.notices.*')) {
            $coordination->refreshDonor($request->user());
        }
        $query = $this->scope($request);
        $unread = (clone $query)->whereNull('read_at')->count();
        if (isset($data['status'])) {
            $data['status'] === 'read' ? $query->whereNotNull('read_at') : $query->whereNull('read_at');
        }
        if (isset($data['q'])) {
            $pattern = '%'.$data['q'].'%';
            $query->where(fn (Builder $match) => $match->where('title', 'like', $pattern)->orWhere('body', 'like', $pattern));
        }
        $sort = ($data['sort'] ?? '') === 'oldest' ? 'asc' : 'desc';
        $page = $query->orderBy('created_at', $sort)->orderBy('id', $sort)->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($notice) => [
                'id' => $notice->id, 'type' => $notice->type, 'request_id' => $notice->request_id,
                'donation_id' => $notice->donation_id, 'voluntary_request_id' => $notice->voluntary_request_id, 'response_id' => $notice->response_id,
                'title' => $notice->title, 'body' => $notice->body, 'read' => $notice->read_at !== null,
                'created_at' => CarbonImmutable::parse($notice->created_at)->toISOString(),
            ]),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(), 'unread_count' => $unread],
        ]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $query = $this->scope($request)->where('id', $id);
        if (! (clone $query)->exists()) {
            return response()->json(['code' => 'NOTICE_NOT_FOUND', 'message' => 'الإشعار غير متاح.'], 404);
        }
        $query->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['id' => $id, 'read' => true, 'unread_count' => $this->unread($request)]]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $count = $this->scope($request)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => $count, 'unread_count' => $this->unread($request)]]);
    }

    private function scope(Request $request): Builder
    {
        return $request->routeIs('donor.notices.*')
            ? DB::table('blood_request_notices')->where('donor_id', $request->user()->id)
            : DB::table('blood_request_notices')->where('bank_id', $request->user()->blood_bank_id);
    }

    private function unread(Request $request): int
    {
        return $this->scope($request)->whereNull('read_at')->count();
    }
}
