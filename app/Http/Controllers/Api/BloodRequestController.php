<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\BloodRequest;
use App\Models\User;
use App\Services\BloodRequestCoordination;
use App\Support\Digits;
use App\Support\DonationWaitingPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BloodRequestController extends Controller
{
    public function __construct(private BloodRequestCoordination $coordination) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'fulfilled', 'cancelled'])],
            'sort' => ['sometimes', Rule::in(['latest', 'oldest'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $this->requests($request)->with('bank')->withCount('confirmedDonations');
        if (isset($input['status'])) {
            $query->where('status', $input['status']);
        }
        if (isset($input['q'])) {
            $term = '%'.Digits::normalize($input['q']).'%';
            $query->where(fn ($q) => $q->where('blood_type', 'like', $term)
                ->orWhere('notes', 'like', $term)->orWhere('status', 'like', $term)
                ->orWhereHas('bank', fn ($bank) => $bank->where('name', 'like', $term)));
        }
        $order = ($input['sort'] ?? 'latest') === 'oldest' ? 'asc' : 'desc';
        $page = $query->orderBy('created_at', $order)->orderBy('id', $order)->paginate(20);

        return $this->page($page, $page->getCollection()->map(fn (BloodRequest $row) => $this->format($row)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->fieldRules(required: true));
        return DB::transaction(function () use ($request, $data): JsonResponse {
            $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->find($request->user()->blood_bank_id);
            if (! $bank) {
                return $this->error('BANK_SUSPENDED', 'المؤسسة غير متاحة.', 403);
            }
            if (blank($bank->city) || blank($bank->area)) {
                return $this->error('BANK_PROFILE_INCOMPLETE', 'أكمل المدينة والمنطقة من إدارة المؤسسة.', 422);
            }

            $row = BloodRequest::create([
                ...$data, 'bank_id' => $bank->id, 'status' => 'active',
                'bank_name' => $bank->name, 'bank_city' => $bank->city, 'bank_area' => $bank->area,
            ]);
            $row->setRelation('bank', $bank);
            $this->coordination->notifyMatches($row);

            return response()->json(['data' => $this->format($row)], 201);
        });
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $row = $this->requests($request)->with('bank')->find($id);

        return $row ? response()->json(['data' => $this->format($row)]) : $this->notFound();
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->mutate($request, $id, cancel: false);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->mutate($request, $id, cancel: true);
    }

    private function mutate(Request $request, int $id, bool $cancel): JsonResponse
    {
        return DB::transaction(function () use ($request, $id, $cancel): JsonResponse {
            $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->find($request->user()->blood_bank_id);
            if (! $bank) {
                return $this->error('BANK_SUSPENDED', 'المؤسسة غير متاحة.', 403);
            }
            $row = $this->requests($request)->lockForUpdate()->find($id);
            if (! $row) {
                return $this->notFound();
            }
            if ($row->status !== 'active') {
                return $this->error('REQUEST_CLOSED', 'الطلب مغلق ولا يقبل هذا الإجراء.', 409);
            }
            $data = $request->validate([
                ...($cancel ? [] : $this->fieldRules()),
                'reason' => ['required', 'string', 'min:5', 'max:400'],
            ]);
            $reason = $data['reason'];
            unset($data['reason']);
            if (isset($data['blood_type']) && $data['blood_type'] !== $row->blood_type && ($row->accepted_count > 0 || $row->confirmedDonations()->exists())) {
                return $this->error('ACTIVE_RESPONSES', 'لا يمكن تغيير الفصيلة أثناء وجود تنسيق جارٍ.', 409);
            }
            $fulfilled = false;
            if (isset($data['units'])) {
                $confirmed = $row->confirmedDonations()->count();
                if ($data['units'] < $confirmed) {
                    return $this->error('SOURCE_CONFLICT', 'عدد الوحدات المطلوب أقل من عدد التبرعات المؤكدة.', 409);
                }
                $fulfilled = (int) $data['units'] === $confirmed;
                if ($fulfilled) {
                    $data['status'] = 'fulfilled';
                }
            }

            $row->fill($cancel ? [
                'status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_at' => now(),
            ] : $data);
            if (! $row->isDirty()) {
                return $this->error('NO_CHANGES', 'لا توجد تغييرات لحفظها.', 422);
            }
            $before = array_intersect_key($row->getOriginal(), $row->getDirty());
            $after = $row->getDirty();
            $row->save();
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id,
                'action' => $cancel ? 'BLOOD_REQUEST_CANCELLED' : 'BLOOD_REQUEST_UPDATED',
                'description' => json_encode([
                    'request_id' => $row->id, 'bank_id' => $bank->id, 'reason' => $reason,
                    'before' => $before, 'after' => $after,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $row->setRelation('bank', $bank);
            if ($cancel) {
                $this->coordination->release($row, 'request_cancelled', $request->user());
                $row->accepted_count = 0;
            } elseif ($fulfilled) {
                $this->coordination->release($row, 'campaign_fulfilled', $request->user());
                $row->accepted_count = 0;
            } elseif (array_key_exists('blood_type', $after)) {
                $this->coordination->notifyMatches($row);
            }

            return response()->json(['data' => $this->format($row)]);
        });
    }

    public function candidates(Request $request, int $id): JsonResponse
    {
        $row = $this->requests($request)->with('bank')->find($id);
        if (! $row) {
            return $this->notFound();
        }
        if ($row->status !== 'active') {
            return $this->error('REQUEST_CLOSED', 'الطلب مغلق ولا يمكن عرض المرشحين.', 409);
        }
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'blood_type' => ['sometimes', Rule::in(array_keys(BloodRequestCoordination::COMPATIBLE))],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $this->coordination->candidates($row)->with('donorProfile')->select('users.*')
            ->addSelect(['invitation_id' => DB::table('blood_request_notices')->select('id')
                ->whereColumn('donor_id', 'users.id')->where('request_id', $id)->where('type', 'donation_invitation')->limit(1)]);
        if (isset($data['blood_type'])) {
            $query->whereHas('donorProfile', fn ($profile) => $profile->where('blood_type', $data['blood_type']));
        }
        if (isset($data['q'])) {
            $term = '%'.Digits::normalize($data['q']).'%';
            $query->where(fn ($match) => $match->where('name', 'like', $term)
                ->orWhere('phone', 'like', $term)->orWhere('email', 'like', $term));
        }
        $page = $query->orderBy('name')->orderBy('id')->paginate(20);
        $rows = $page->getCollection()->map(fn (User $donor) => [
            'id' => $donor->id, 'name' => $donor->name, 'phone' => $donor->phone,
            'blood_type' => $donor->donorProfile->blood_type,
            'city' => $donor->donorProfile->city, 'area' => $donor->donorProfile->area,
            'coordination_status' => 'available',
            'can_invite' => $donor->invitation_id === null,
        ]);

        return $this->page($page, $rows);
    }

    private function requests(Request $request): Builder
    {
        return BloodRequest::query()->where('bank_id', $request->user()->blood_bank_id)
            ->select('blood_requests.*')->addSelect(['accepted_count' => DB::table('blood_request_responses')->selectRaw('count(*)')
                ->whereColumn('request_id', 'blood_requests.id')->whereNotNull('active_donor_id')]);
    }

    private function fieldRules(bool $required = false): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'blood_type' => [$presence, Rule::in(array_keys(BloodRequestCoordination::COMPATIBLE))],
            'units' => [$presence, 'integer', 'between:1,100'],
            'priority' => [$presence, Rule::in(['normal', 'high', 'critical'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:400'],
        ];
    }

    public function format(BloodRequest $row): array
    {
        $bank = $row->bank;
        $active = $row->status === 'active';

        return [
            'id' => $row->id, 'blood_type' => $row->blood_type, 'units' => $row->units,
            'priority' => $row->priority, 'status' => $row->status, 'notes' => $row->notes,
            'published_at' => $row->created_at->copy()->setTimezone(DonationWaitingPeriod::TIMEZONE)->toDateString(),
            'cancel_reason' => $row->cancel_reason, 'cancelled_at' => $row->cancelled_at?->toISOString(),
            'confirmed_donations' => $row->confirmed_donations_count ?? $row->confirmedDonations()->count(),
            'accepted_count' => (int) $row->accepted_count,
            'bank' => [
                'id' => $row->bank_id, 'name' => $bank?->name ?? $row->bank_name,
                'city' => $bank?->city ?? $row->bank_city, 'area' => $bank?->area ?? $row->bank_area,
            ],
            'can_edit' => $active, 'can_cancel' => $active, 'can_view_candidates' => $active,
        ];
    }

    public function page(LengthAwarePaginator $page, iterable $data): JsonResponse
    {
        return response()->json(['data' => $data, 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]]);
    }

    private function notFound(): JsonResponse
    {
        return $this->error('REQUEST_NOT_FOUND', 'الطلب غير متاح.', 404);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(compact('code', 'message'), $status);
    }
}
