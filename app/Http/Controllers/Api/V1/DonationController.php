<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Donation;
use App\Models\DonorProfile;
use App\Services\DonationLedger;
use App\Support\DonationWaitingPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DonationController extends Controller
{
    public function __construct(private DonationLedger $ledger) {}

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateConfirmation($request, [
            'donor_id' => 'required|integer|min:1',
            'source' => ['required', Rule::in(Donation::SOURCES)],
            'campaign_id' => 'required_if:source,campaign|prohibited_unless:source,campaign|integer|min:1',
            'response_id' => 'required_if:source,campaign|prohibited_unless:source,campaign|integer|min:1',
            'voluntary_request_id' => 'required_if:source,voluntary,check_and_donate|prohibited_unless:source,voluntary,check_and_donate|integer|min:1',
        ]);

        [$donation, $replay] = $this->ledger->confirm($request->user(), $data);

        return response()->json(['data' => $this->format($donation, includeSummary: false), 'idempotent' => $replay], $replay ? 200 : 201);
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->scope($request);
        $input = $request->validate([
            'q' => 'nullable|string|max:120',
            'status' => 'sometimes|in:confirmed,reversed',
            'source' => ['sometimes', Rule::in(Donation::SOURCES)],
            'bank_id' => $request->routeIs('admin.donations.*') ? 'sometimes|integer|min:1' : 'prohibited',
            'donor_id' => $request->routeIs('bank.donations.*', 'admin.donations.*') ? 'sometimes|integer|min:1' : 'prohibited',
            'campaign_id' => 'sometimes|integer|min:1',
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'page' => 'sometimes|integer|min:1',
        ]);
        foreach (['status', 'source', 'bank_id', 'donor_id', 'campaign_id'] as $filter) {
            if (isset($input[$filter])) {
                $query->where($filter, $input[$filter]);
            }
        }
        if (isset($input['from'])) {
            $query->where('donated_on', '>=', $input['from']);
        }
        if (isset($input['to'])) {
            $query->where('donated_on', '<=', $input['to']);
        }
        if (filled($input['q'] ?? null)) {
            $term = '%'.$input['q'].'%';
            $query->where(fn (Builder $query) => $query->where('public_ref', 'like', $term)
                ->orWhere('institution_reference', 'like', $term)->orWhere('donor_name', 'like', $term)
                ->orWhere('bank_name', 'like', $term));
        }
        $page = $query->latest('donated_on')->latest('id')->paginate(20);

        return response()->json($this->page($page, $page->map(fn (Donation $donation) => $this->format($donation, false))));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $donation = $this->scope($request)->findOrFail($id);

        return response()->json(['data' => $this->format($donation, admin: $request->routeIs('admin.donations.*'),
            includeSummary: ! $request->routeIs('bank.donations.*'))]);
    }

    public function points(Request $request): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|min:1']);
        $donor = $request->user();
        $page = DB::table('point_transactions as points')->join('donations', 'donations.id', '=', 'points.donation_id')
            ->where('points.donor_id', $donor->id)->latest('points.id')->paginate(20, [
                'points.id', 'points.donation_id', 'points.type', 'points.amount', 'points.created_at',
                'donations.public_ref', 'donations.bank_name', 'donations.source',
            ]);

        return response()->json($this->page($page, $page->items()) + ['summary' => Donation::summary($donor->id)]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $donation = $this->scope($request)->findOrFail($id);
        $data = $request->validate(['reason' => 'required|string|min:5|max:400', 'submission_key' => 'required|uuid']);
        [$record, $replay] = $this->ledger->reverse($request->user(), $donation, $data);

        return response()->json(['data' => $this->format($record, true, true), 'idempotent' => $replay]);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $original = $this->scope($request)->findOrFail($id);
        $data = $this->validateConfirmation($request, [
            'donor_id' => 'prohibited', 'source' => 'prohibited', 'campaign_id' => 'prohibited',
            'response_id' => 'prohibited', 'voluntary_request_id' => 'prohibited',
        ]);
        abort_unless($original->donor_id && $original->bank_id, 404);
        [$record, $replay] = $this->ledger->confirm($request->user(), $data + $original->only(
            'donor_id', 'source', 'campaign_id', 'response_id', 'voluntary_request_id'
        ), $original);

        return response()->json(['data' => $this->format($record, true, true), 'idempotent' => $replay], $replay ? 200 : 201);
    }

    private function validateConfirmation(Request $request, array $sourceRules): array
    {
        $reference = $request->input('institution_reference');
        if (is_string($reference)) {
            $request->merge(['institution_reference' => mb_strtoupper(preg_replace('/\s+/u', ' ', trim($reference)))]);
        }

        return $request->validate($sourceRules + [
            'bank_id' => 'prohibited', 'points' => 'prohibited', 'points_awarded' => 'prohibited',
            'donated_on' => 'required|date_format:Y-m-d|before_or_equal:'.now(DonationWaitingPeriod::TIMEZONE)->toDateString(),
            'institution_reference' => ['required', 'string', 'min:3', 'max:80', 'regex:/^[\pL\pN][\pL\pN ._\/-]*$/u'],
            'donation_confirmed' => 'required|accepted',
            'submission_key' => 'required|uuid',
        ]);
    }

    private function scope(Request $request): Builder
    {
        $actor = $request->user();
        if ($request->routeIs('admin.donations.*')) {
            abort_unless($actor->role === UserRole::SystemAdmin, 403);

            return Donation::query();
        }

        return $request->routeIs('bank.donations.*')
            ? Donation::where('bank_id', $actor->blood_bank_id)
            : Donation::where('donor_id', $actor->id);
    }

    private function format(Donation $donation, bool $details = true, bool $admin = false, bool $includeSummary = true): array
    {
        $data = $donation->only('id', 'public_ref', 'bank_id', 'bank_name', 'donor_id', 'donor_name',
            'blood_type', 'source', 'campaign_id', 'response_id', 'voluntary_request_id', 'blood_type_result_id',
            'replacement_for_id', 'status', 'institution_reference', 'confirmed_at');
        $data['donated_on'] = $donation->donated_on->toDateString();
        $data['points_awarded'] = $donation->status === 'confirmed' ? Donation::POINTS : 0;
        if (! $details) {
            return $data;
        }

        $data['waiting'] = DonationWaitingPeriod::forDate($donation->donor_id
            ? DonorProfile::where('user_id', $donation->donor_id)->first()?->last_donation_date?->toDateString()
            : null);
        if ($includeSummary) {
            $data['summary'] = $donation->donor_id ? Donation::summary($donation->donor_id) : null;
        }
        $campaign = $donation->campaign;
        $data['campaign'] = $campaign ? $campaign->only('id', 'units', 'status') + [
            'confirmed_donations' => $campaign->confirmedDonations()->count(),
        ] : null;

        if ($admin) {
            $data['confirmed_by'] = $donation->confirmed_by;
            $data['confirmed_by_name'] = $donation->confirmed_by_name;
            $data['correction'] = DB::table('donation_corrections')->where('donation_id', $donation->id)
                ->first(['reason', 'corrected_by', 'corrected_by_name', 'corrected_at']);
            $data['point_transactions'] = DB::table('point_transactions')->where('donation_id', $donation->id)
                ->orderBy('id')->get(['id', 'type', 'amount', 'created_at']);
            $data['can_replace'] = $donation->status === 'reversed' && $donation->bank_id && $donation->donor_id
                && ! Donation::confirmed()->where('replacement_for_id', $donation->id)->exists();
        }

        return $data;
    }

    private function page(LengthAwarePaginator $page, iterable $data): array
    {
        return ['data' => $data, 'meta' => [
            'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }
}
