<?php

namespace App\Services;

use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\BloodRequest;
use App\Models\User;
use App\Models\VoluntaryRequest;
use App\Support\DonationWaitingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class BloodRequestCoordination
{
    public const COMPATIBLE = [
        'O-' => ['O-'],
        'O+' => ['O+', 'O-'],
        'A-' => ['A-', 'O-'],
        'A+' => ['A+', 'A-', 'O+', 'O-'],
        'B-' => ['B-', 'O-'],
        'B+' => ['B+', 'B-', 'O+', 'O-'],
        'AB-' => ['AB-', 'A-', 'B-', 'O-'],
        'AB+' => ['O-', 'O+', 'A-', 'A+', 'B-', 'B+', 'AB-', 'AB+'],
    ];

    public function candidates(BloodRequest $request): Builder
    {
        $cutoff = CarbonImmutable::today(DonationWaitingPeriod::TIMEZONE)->subDays(DonationWaitingPeriod::DAYS)->toDateString();
        $city = $request->bank?->city;

        return User::query()->where('role', UserRole::Donor->value)->where('status', UserStatus::Active->value)
            ->whereNotNull('email_verified_at')
            ->whereHas('donorProfile', fn ($profile) => $profile->where('is_available', true)->where('visible_to_banks', true)
                ->where('city', $city)->whereNotNull('city')->where('blood_type_status', BloodTypeStatus::Verified->value)
                ->whereNotNull('donation_history_verified_at')->whereIn('blood_type', self::COMPATIBLE[$request->blood_type])
                ->where(fn ($date) => $date->whereNull('last_donation_date')->orWhere('last_donation_date', '<=', $cutoff)))
            ->whereNotExists(fn ($active) => $active->selectRaw('1')->from('blood_request_responses')
                ->whereColumn('active_donor_id', 'users.id'))
            ->whereNotExists(fn ($voluntary) => $voluntary->selectRaw('1')->from('voluntary_requests')
                ->whereColumn('donor_id', 'users.id')
                ->whereIn('status', [VoluntaryRequest::STATUS_PENDING, VoluntaryRequest::STATUS_ACCEPTED]))
            ->whereNotExists(fn ($legacy) => $legacy->selectRaw('1')->from('donation_responses')
                ->join('donation_requests', 'donation_requests.id', '=', 'donation_responses.donation_request_id')
                ->whereColumn('donation_responses.user_id', 'users.id')->where('donation_responses.status', 'accepted')
                ->where('donation_requests.status', 'pending')->whereNull('donation_requests.institution_archived_at'));
    }

    public function matchingRequests(User $donor, bool $ignoreCommitment = false): Builder
    {
        $profile = $donor->donorProfile;
        $types = array_keys(array_filter(self::COMPATIBLE, fn ($types) => in_array($profile?->blood_type, $types, true)));
        $requests = BloodRequest::query()->where('status', 'active')->whereIn('blood_type', $types)
            ->whereHas('bank', fn ($bank) => $bank->where('status', 'active')->where('city', $profile?->city)->whereNotNull('city'));
        if (! $donor->isActive() || ! $profile?->is_available || ! $profile->visible_to_banks
            || $profile->blood_type_status !== BloodTypeStatus::Verified || ! $profile->donation_history_verified_at
            || DonationWaitingPeriod::forDate($profile->last_donation_date?->toDateString())['is_blocked']
            || (! $ignoreCommitment && $this->hasCommitment($donor->id))) {
            $requests->whereRaw('1 = 0');
        }

        return $requests;
    }

    public function hasActiveVoluntaryCommitment(int $donorId, ?int $exceptVoluntary = null): bool
    {
        return DB::table('voluntary_requests')
            ->where('donor_id', $donorId)
            ->when($exceptVoluntary !== null, fn ($query) => $query->where('id', '!=', $exceptVoluntary))
            ->whereIn('status', [VoluntaryRequest::STATUS_PENDING, VoluntaryRequest::STATUS_ACCEPTED])
            ->exists();
    }

    public function hasCommitment(int $donorId, ?int $exceptResponse = null, ?int $exceptVoluntary = null): bool
    {
        return DB::table('blood_request_responses')->where('active_donor_id', $donorId)
            ->when($exceptResponse !== null, fn ($query) => $query->where('id', '!=', $exceptResponse))->exists()
            || $this->hasActiveVoluntaryCommitment($donorId, $exceptVoluntary)
            || DB::table('donation_responses')->join('donation_requests', 'donation_requests.id', '=', 'donation_responses.donation_request_id')
                ->where('donation_responses.user_id', $donorId)->where('donation_responses.status', 'accepted')
                ->where('donation_requests.status', 'pending')->whereNull('donation_requests.institution_archived_at')->exists();
    }

    public function notifyMatches(BloodRequest $request): void
    {
        $this->candidates($request)->whereHas('donorProfile', fn ($profile) => $profile->where('notify_enabled', true))
            ->select('users.id')->chunkById(250, function ($donors) use ($request): void {
                DB::table('blood_request_notices')->upsert($donors->map(fn ($donor) => $this->matchNotice($request, $donor->id))->all(),
                    ['event_key'], ['event_key']);
            });
    }

    public function refreshDonor(User $donor): void
    {
        if (! $donor->donorProfile?->notify_enabled) {
            return;
        }
        $this->matchingRequests($donor)->select('blood_requests.id')->chunkById(250, function ($requests) use ($donor): void {
            DB::table('blood_request_notices')->upsert($requests->map(fn ($request) => $this->matchNotice($request, $donor->id))->all(),
                ['event_key'], ['event_key']);
        });
    }

    private function matchNotice(BloodRequest $request, int $donor): array
    {
        return $this->notice($request->id, "match:{$request->id}:{$donor}", 'matching_request',
            'طلب دم مناسب', 'يوجد طلب دم يمكنك الاطلاع عليه.', donor: $donor);
    }

    public function notice(?int $request, string $key, string $type, string $title, string $body, ?int $donor = null, ?int $bank = null, array $extra = []): array
    {
        return array_merge([
            'request_id' => $request, 'event_key' => $key, 'type' => $type, 'title' => $title, 'body' => $body,
            'donor_id' => $donor, 'bank_id' => $bank, 'created_at' => now(),
        ], $extra);
    }

    public function accountNotice(int $donor, string $type, string $title, string $body, int $revision = 1, ?int $voluntaryId = null): void
    {
        DB::table('blood_request_notices')->upsert([
            $this->notice(null, "{$type}:{$donor}:{$revision}", $type, $title, $body, donor: $donor, extra: ['voluntary_request_id' => $voluntaryId]),
        ], ['event_key'], ['event_key']);
    }

    public function release(BloodRequest $request, string $event, User $actor): void
    {
        $active = DB::table('blood_request_responses')->where('request_id', $request->id)
            ->whereNotNull('active_donor_id')->orderBy('active_donor_id')->get();
        foreach ($active as $response) {
            User::withTrashed()->lockForUpdate()->find($response->active_donor_id);
            app(\App\AppointmentService::class)->cancelResponse($response->id, $actor);
        }
        DB::table('blood_request_responses')->where('request_id', $request->id)->whereNotNull('active_donor_id')
            ->update(['active_donor_id' => null, 'released_at' => now()]);

        $recipients = DB::table('blood_request_notices')->where('request_id', $request->id)->whereNotNull('donor_id')->select('donor_id')
            ->union(DB::table('blood_request_responses')->where('request_id', $request->id)->whereNotNull('donor_id')->select('donor_id'))
            ->get();
        foreach ($recipients as $recipient) {
            [$title, $body] = match ($event) {
                'request_cancelled' => ['أُلغي طلب الدم', 'ألغت المؤسسة طلب الدم وتم إنهاء التنسيق المرتبط به.'],
                'campaign_fulfilled' => ['اكتملت حملة الدم', 'وصلت الحملة للعدد المطلوب وأنهت التنسيق الجاري.'],
                default => ['طلب الدم غير متاح مؤقتًا', 'أوقفت المؤسسة وتم إنهاء التنسيق المرتبط بطلبها.'],
            };
            DB::table('blood_request_notices')->upsert([$this->notice(
                $request->id, "{$event}:{$request->id}:{$recipient->donor_id}", $event,
                $title, $body,
                donor: $recipient->donor_id,
            )], ['event_key'], ['event_key']);
        }

        if ($event === 'campaign_fulfilled' && $request->bank_id) {
            DB::table('blood_request_notices')->upsert([$this->notice(
                $request->id, "bank-fulfilled:{$request->id}", $event, 'اكتملت حملة الدم',
                'وصلت الحملة إلى عدد التبرعات المطلوب.', bank: $request->bank_id,
            )], ['event_key'], ['event_key']);
        }

        if ($event === 'request_cancelled' && $request->bank_id) {
            DB::table('blood_request_notices')->upsert([$this->notice(
                $request->id, "bank-cancelled:{$request->id}", $event, 'أُلغي طلب الدم',
                'أُلغي طلب مؤسستك وتم إنهاء التنسيق المرتبط به.', bank: $request->bank_id,
            )], ['event_key'], ['event_key']);
        }
    }
}