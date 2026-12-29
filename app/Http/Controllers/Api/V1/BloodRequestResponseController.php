<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\BloodRequestController;
use App\Http\Controllers\Controller;
use App\AppointmentService;
use App\Models\Appointment;
use App\Models\BloodBank;
use App\Models\BloodRequest;
use App\Models\Donation;
use App\Models\User;
use App\Services\BloodRequestCoordination;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BloodRequestResponseController extends Controller
{
    public function __construct(private BloodRequestCoordination $coordination) {}

    public function scheduleAppointment(Request $request, int $id, int $responseId, AppointmentService $service): JsonResponse
    {
        return response()->json(['data' => $service->campaign($request, $id, $responseId)]);
    }

    public function replyAppointment(Request $request, int $id, AppointmentService $service): JsonResponse
    {
        return response()->json(['data' => $service->campaign($request, $id)]);
    }

    public function index(Request $request, BloodRequestController $bloodRequests): JsonResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:120', 'sort' => 'sometimes|in:latest,oldest', 'page' => 'sometimes|integer|min:1']);
        $donor = $request->user();
        $this->coordination->refreshDonor($donor);
        $direction = ($data['sort'] ?? '') === 'oldest' ? 'asc' : 'desc';
        $query = $this->coordination->matchingRequests($donor)->with('bank');
        if (isset($data['q'])) {
            $term = '%'.$data['q'].'%';
            $query->where(fn ($filter) => $filter->where('blood_type', 'like', $term)
                ->orWhereHas('bank', fn ($bank) => $bank->where('name', 'like', $term)->orWhere('area', 'like', $term)));
        }
        $page = $query->orderBy('created_at', $direction)->orderBy('id', $direction)->paginate(20);
        $responses = DB::table('blood_request_responses')->where('donor_id', $donor->id)
            ->whereIn('request_id', $page->getCollection()->modelKeys())->get()->keyBy('request_id');

        return $bloodRequests->page($page, $page->getCollection()->map(fn ($row) => $this->donorDetails($row, $responses->get($row->id), true, $bloodRequests)));
    }

    public function show(Request $request, int $id, BloodRequestController $bloodRequests): JsonResponse
    {
        $donor = $request->user();
        $row = BloodRequest::with('bank')->find($id);
        $response = $this->responseQuery($id, $donor->id)->first();
        $matches = $row && $this->coordination->matchingRequests($donor)->whereKey($id)->exists();
        if (! $row || (! $matches && ! $response && ! $this->hasNotice($id, $donor->id)
            && ! $this->coordination->matchingRequests($donor, ignoreCommitment: true)->whereKey($id)->exists())) {
            return $this->error('REQUEST_NOT_FOUND', 'الطلب غير متاح.', 404);
        }

        return response()->json(['data' => $this->donorDetails($row, $response, $matches, $bloodRequests)]);
    }

    public function active(Request $request, BloodRequestController $bloodRequests): JsonResponse
    {
        $response = DB::table('blood_request_responses')->where('active_donor_id', $request->user()->id)->first();
        $row = $response ? BloodRequest::with('bank')->find($response->request_id) : null;

        return response()->json(['data' => $row ? $this->donorDetails($row, $response, false, $bloodRequests) : null]);
    }

    public function respond(Request $request, int $id): JsonResponse
    {
        $status = $request->validate(['status' => 'required|in:accepted,declined,withdrawn'])['status'];
        $existing = BloodRequest::find($id);
        if (! $existing) {
            return $this->error('REQUEST_NOT_FOUND', 'الطلب غير متاح.', 404);
        }

        return DB::transaction(function () use ($request, $existing, $id, $status): JsonResponse {
            $bank = BloodBank::query()->lockForUpdate()->find($existing->bank_id);
            $row = BloodRequest::query()->lockForUpdate()->findOrFail($id);
            $donor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! $donor->isActive()) {
                return $this->error('ACCOUNT_SUSPENDED', 'الحساب غير متاح.', 403);
            }
            $previous = $this->responseQuery($id, $donor->id)->lockForUpdate()->first();
            $matches = $bank && $bank->status === 'active' && $row->status === 'active'
                && $this->coordination->matchingRequests($donor, ignoreCommitment: true)->whereKey($id)->exists();
            if (! $matches && ! $previous && ! $this->hasNotice($id, $donor->id)) {
                return $this->error('REQUEST_NOT_FOUND', 'الطلب غير متاح.', 404);
            }
            if ($previous && $previous->status === $status && ($status !== 'accepted' || $previous->active_donor_id)) {
                return response()->json(['data' => $this->formatResponse($previous)]);
            }
            if ($status === 'withdrawn') {
                if (! $previous?->active_donor_id) {
                    return $this->error('NO_ACTIVE_RESPONSE', 'لا توجد استجابة جارية لهذا الطلب.', 409);
                }
            } else {
                if (! $bank || $bank->status !== 'active' || $row->status !== 'active') {
                    return $this->error('REQUEST_CLOSED', 'الطلب غير متاح للاستجابة.', 409);
                }
                if ($this->coordination->hasCommitment($donor->id)) {
                    $active = DB::table('blood_request_responses')->where('active_donor_id', $donor->id)->value('request_id');
                    return response()->json([
                        'code' => 'ACTIVE_COMMITMENT', 'message' => 'عندك تنسيق جارٍ بالفعل.',
                        'data' => ['request_id' => $active],
                    ], 409);
                }
                if (! $matches) {
                    return $this->error('DONOR_NOT_ELIGIBLE', 'الطلب غير مطابق لأهليتك الحالية.', 409);
                }
            }
            $values = [
                'status' => $status, 'donor_name' => $donor->name, 'responded_at' => now(),
                'active_donor_id' => $status === 'accepted' ? $donor->id : null,
                'released_at' => $status === 'withdrawn' ? now() : null,
                'revision' => ($previous->revision ?? 0) + 1,
            ];
            if ($previous) {
                $this->responseQuery($id, $donor->id)->update($values);
            } else {
                DB::table('blood_request_responses')->insert([...$values, 'request_id' => $id, 'donor_id' => $donor->id]);
            }
            $response = $this->responseQuery($id, $donor->id)->first();
            $title = match ($status) {
                'accepted' => 'قبول طلب الدم',
                'declined' => 'اعتذار عن طلب الدم',
                'withdrawn' => 'تراجع عن التنسيق',
            };
            if ($bank) {
                DB::table('blood_request_notices')->insert($this->coordination->notice($id,
                    "response:{$response->id}:{$response->revision}", "response_{$status}", $title, $donor->name, bank: $bank->id, extra: ['response_id' => $response->id]));
            }
            if ($status === 'withdrawn') {
                app(AppointmentService::class)->cancelResponse($response->id, $donor);
                $this->coordination->refreshDonor($donor);
            }

            return response()->json(['data' => $this->formatResponse($response)]);
        }, 3);
    }

    public function invite(Request $request, int $id): JsonResponse
    {
        $donorId = $request->validate(['donor_id' => 'required|integer|min:1'])['donor_id'];
        return DB::transaction(function () use ($request, $id, $donorId): JsonResponse {
            $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->find($request->user()->blood_bank_id);
            $row = $bank ? BloodRequest::where('bank_id', $bank->id)->lockForUpdate()->find($id) : null;
            if (! $row) {
                return $this->error('REQUEST_NOT_FOUND', 'الطلب غير متاح.', 404);
            }
            $key = "invite:{$id}:{$donorId}";
            $notice = DB::table('blood_request_notices')->where('event_key', $key)->lockForUpdate()->first();
            if ($notice) {
                return response()->json(['data' => ['id' => $notice->id, 'request_id' => $id, 'donor_id' => (int) $donorId]]);
            }
            if ($row->status !== 'active') {
                return $this->error('REQUEST_CLOSED', 'الطلب مغلق.', 409);
            }
            User::query()->whereKey($donorId)->lockForUpdate()->first();
            $row->setRelation('bank', $bank);
            if (! $this->coordination->candidates($row)->whereKey($donorId)->exists()) {
                return $this->error('DONOR_NOT_ELIGIBLE', 'المتبرع غير مؤهل لهذا الطلب.', 409);
            }
            $noticeId = DB::table('blood_request_notices')->insertGetId($this->coordination->notice($id,
                $key, 'donation_invitation', 'دعوة للتبرع', "وصلتك دعوة من {$bank->name}.", donor: $donorId));

            return response()->json(['data' => ['id' => $noticeId, 'request_id' => $id, 'donor_id' => (int) $donorId]], 201);
        }, 3);
    }

    public function responses(Request $request, int $id, BloodRequestController $bloodRequests): JsonResponse
    {
        $campaign = BloodRequest::where('bank_id', $request->user()->blood_bank_id)->find($id);
        if (! $campaign) {
            return $this->error('REQUEST_NOT_FOUND', 'الطلب غير متاح.', 404);
        }
        $data = $request->validate(['q' => 'nullable|string|max:120', 'status' => 'sometimes|in:accepted,declined,withdrawn',
            'sort' => 'sometimes|in:latest,oldest', 'page' => 'sometimes|integer|min:1']);
        $query = DB::table('blood_request_responses')->where('request_id', $id);
        if (isset($data['q'])) {
            $query->where('donor_name', 'like', '%'.$data['q'].'%');
        }
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        $direction = ($data['sort'] ?? '') === 'oldest' ? 'asc' : 'desc';
        $page = $query->orderBy('responded_at', $direction)->orderBy('id', $direction)->paginate(20);

        $slots = Appointment::whereIn('response_id', $page->pluck('id'))->where('status', '!=', 'cancelled')
            ->orderBy('id')->get()->keyBy('response_id');

        $donations = Donation::whereIn('response_id', $page->pluck('id'))->oldest('id')->get()->keyBy('response_id');
        $donors = User::with('donorProfile')->whereIn('id', $page->pluck('donor_id')->filter())->get()->keyBy('id');
        $hasCapacity = $campaign->status === 'active' && $campaign->confirmedDonations()->count() < $campaign->units;

        return $bloodRequests->page($page, $page->getCollection()->map(fn ($row) => [
            ...$this->formatResponse($row, $slots),
            ...Donation::sourceDetails($donations->get($row->id), $hasCapacity && $row->status === 'accepted'
                && $row->active_donor_id && $donors->get($row->donor_id)?->isActive()
                && Donation::eligibleProfile($donors->get($row->donor_id)?->donorProfile)
                && ! $this->coordination->hasCommitment($row->donor_id, exceptResponse: $row->id)),
            'donor' => ['id' => $row->donor_id, 'name' => $row->donor_name],
        ]));
    }

    private function donorDetails(BloodRequest $row, ?object $response, bool $matches, BloodRequestController $bloodRequests): array
    {
        $data = $bloodRequests->format($row);
        unset($data['can_edit'], $data['can_cancel'], $data['can_view_candidates'], $data['accepted_count']);
        return [
            ...$data, 'bank' => [...$data['bank'], 'phone' => $row->bank?->phone],
            'bank_available' => $row->bank?->status === 'active',
            'my_response' => $response ? $this->formatResponse($response) + Donation::sourceDetails(
                Donation::where('response_id', $response->id)->latest('id')->first(), false
            ) : null,
            'can_accept' => $matches, 'can_decline' => $matches && $response?->status !== 'declined',
            'can_withdraw' => (bool) $response?->active_donor_id,
        ];
    }

    private function formatResponse(object $response, $slots = null): array
    {
        $slot = $slots !== null ? $slots->get($response->id) : Appointment::where('response_id', $response->id)
            ->where('status', '!=', 'cancelled')->latest('id')->first();

        return [
            'appointment' => $slot?->details(),
            'can_schedule' => (bool) $response->active_donor_id && (! $slot || $slot->status === 'change_requested'),
            'can_reply_appointment' => (bool) $response->active_donor_id && $slot?->status === 'proposed' && $slot->scheduled_at->isFuture(),
            'id' => $response->id, 'request_id' => $response->request_id, 'status' => $response->status,
            'responded_at' => CarbonImmutable::parse($response->responded_at)->toISOString(),
            'released_at' => $response->released_at ? CarbonImmutable::parse($response->released_at)->toISOString() : null,
            'is_active' => (bool) $response->active_donor_id,
        ];
    }

    private function responseQuery(int $request, int $donor): Builder
    {
        return DB::table('blood_request_responses')->where('request_id', $request)->where('donor_id', $donor);
    }

    private function hasNotice(int $request, int $donor): bool
    {
        return DB::table('blood_request_notices')->where('request_id', $request)->where('donor_id', $donor)->exists();
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(compact('code', 'message'), $status);
    }
}
