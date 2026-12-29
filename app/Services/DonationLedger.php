<?php

namespace App\Services;

use App\AppointmentService;
use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\BloodBank;
use App\Models\BloodRequest;
use App\Models\BloodTypeResult;
use App\Models\Donation;
use App\Models\DonorProfile;
use App\Models\User;
use App\Models\VoluntaryRequest;
use App\Support\DonationWaitingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class DonationLedger
{
    public function __construct(
        private BloodRequestCoordination $coordination,
        private AppointmentService $appointments,
    ) {}

    public function confirm(User $actor, array $input, ?Donation $replacementFor = null): array
    {
        $bankId = $replacementFor ? $replacementFor->bank_id : $actor->blood_bank_id;
        $fingerprint = hash('sha256', json_encode([
            $bankId, $input['donor_id'], $input['source'],
            $input['campaign_id'] ?? null, $input['response_id'] ?? null, $input['voluntary_request_id'] ?? null,
            $input['donated_on'], $input['institution_reference'], $replacementFor?->id,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $input, $replacementFor, $bankId, $fingerprint): array {
                $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->findOrFail($bankId);
                $existing = Donation::where('submission_key', $input['submission_key'])->first();
                if ($existing) {
                    abort_unless($existing->bank_id === $bank->id, 404);
                    $this->require($existing->submission_fingerprint === $fingerprint,
                        'SUBMISSION_CONFLICT', 'مفتاح الإرسال مستخدم ببيانات مختلفة.');

                    return [$existing, true];
                }

                $this->require(! Donation::where('bank_id', $bank->id)
                    ->where('institution_reference', $input['institution_reference'])->exists(),
                    'DUPLICATE_REFERENCE', 'مرجع المؤسسة مسجل مسبقًا.');

                $campaign = isset($input['campaign_id'])
                    ? BloodRequest::where('bank_id', $bank->id)->lockForUpdate()->findOrFail($input['campaign_id'])
                    : null;
                $donor = User::where('role', UserRole::Donor)->lockForUpdate()->findOrFail($input['donor_id']);
                abort_unless($donor->isActive(), 404);
                $profile = $donor->donorProfile()->lockForUpdate()->firstOrFail();
                $source = $input['source'];

                if ($replacementFor) {
                    $replacementFor = Donation::lockForUpdate()->findOrFail($replacementFor->id);
                    $this->require($replacementFor->status === 'reversed'
                        && ! Donation::confirmed()->where('replacement_for_id', $replacementFor->id)->exists(),
                        'SOURCE_CONFLICT', 'السجل لا يقبل إعادة التوثيق.');
                    $this->require(! $this->coordination->hasCommitment($donor->id),
                        'SOURCE_CONFLICT', 'يوجد تنسيق نشط للمتبرع.');
                    $response = null;
                    $voluntary = null;
                    $resultId = $replacementFor->blood_type_result_id;
                } else {
                    [$response, $voluntary, $resultId] = $this->resolveSource($bank, $donor, $profile, $input, $campaign);
                }

                if ($campaign) {
                    $this->require(($campaign->status === 'active' || ($replacementFor && $campaign->status === 'fulfilled'))
                        && $campaign->confirmedDonations()->count() < $campaign->units,
                        'SOURCE_CONFLICT', 'الحملة لا تقبل تبرعات إضافية.');
                }

                $this->validateEligibility($profile, $input['donated_on'], $replacementFor !== null);
                if ($profile->baseline_verified_at === null) {
                    $profile->baseline_verified_at = $profile->donation_history_verified_at;
                    $profile->baseline_last_donation_date = $profile->last_donation_date?->toDateString();
                }

                $donation = Donation::create([
                    'bank_id' => $bank->id, 'bank_name' => $bank->name,
                    'donor_id' => $donor->id, 'donor_name' => $donor->name,
                    'confirmed_by' => $actor->id, 'confirmed_by_name' => $actor->name,
                    'blood_type' => $profile->blood_type, 'source' => $source,
                    'campaign_id' => $campaign?->id, 'response_id' => $input['response_id'] ?? null,
                    'voluntary_request_id' => $input['voluntary_request_id'] ?? null, 'blood_type_result_id' => $resultId,
                    'replacement_for_id' => $replacementFor?->id, 'donated_on' => $input['donated_on'],
                    'institution_reference' => $input['institution_reference'], 'status' => 'confirmed',
                    'submission_key' => $input['submission_key'], 'submission_fingerprint' => $fingerprint,
                    'confirmed_at' => now(),
                ]);
                $donation->update(['public_ref' => sprintf('DON-%06d', $donation->id)]);
                $this->points($donation, 'earn', Donation::POINTS);
                $profile->forceFill([
                    'last_donation_date' => $input['donated_on'],
                    'profile_version' => $profile->profile_version + 1,
                ])->save();
                $this->completeSource($actor, $response, $voluntary);
                if ($campaign && $campaign->status === 'active' && $campaign->confirmedDonations()->count() >= $campaign->units) {
                    $campaign->update(['status' => 'fulfilled']);
                    $this->coordination->release($campaign, 'campaign_fulfilled', $actor);
                }

                $this->appointments->audit($actor, 'DONATION_CONFIRMED', [
                    'donation_id' => $donation->id, 'replacement_for_id' => $replacementFor?->id,
                    'bank_id' => $bank->id, 'donor_id' => $donor->id,
                ]);
                $this->notify($donation, 'donation_confirmed', 'تم توثيق تبرعك وإضافة 5 نقاط', 'تم توثيق تبرع جديد');

                return [$donation, false];
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            if (Donation::where('submission_key', $input['submission_key'])->exists()) {
                throw new ConflictHttpException('SUBMISSION_CONFLICT: مفتاح الإرسال مستخدم مسبقًا.');
            }

            throw $error;
        }
    }

    private function resolveSource(BloodBank $bank, User $donor, DonorProfile $profile, array $input, ?BloodRequest $campaign): array
    {
        $response = null;
        $voluntary = null;
        $resultId = null;
        if ($campaign) {
            $response = DB::table('blood_request_responses')->where('request_id', $campaign->id)
                ->where('donor_id', $donor->id)->where('id', $input['response_id'])->lockForUpdate()->firstOrFail();
            $this->require($response->status === 'accepted' && (int) $response->active_donor_id === $donor->id,
                'SOURCE_CONFLICT', 'لا توجد استجابة مقبولة ونشطة لهذا المتبرع.');
        } elseif (isset($input['voluntary_request_id'])) {
            $voluntary = VoluntaryRequest::where('bank_id', $bank->id)->where('donor_id', $donor->id)
                ->lockForUpdate()->findOrFail($input['voluntary_request_id']);
            if ($input['source'] === 'voluntary') {
                $this->require($voluntary->kind === 'donation' && $voluntary->status === 'accepted',
                    'SOURCE_CONFLICT', 'يلزم طلب تبرع طوعي مقبول.');
            } else {
                $this->require($voluntary->kind === 'blood_type_check' && $voluntary->wants_to_donate
                    && $voluntary->status === 'completed', 'SOURCE_CONFLICT', 'يلزم فحص مكتمل مع رغبة بالتبرع.');
                $resultId = BloodTypeResult::where('voluntary_request_id', $voluntary->id)->where('bank_id', $bank->id)
                    ->where('donor_id', $donor->id)->where('exam_confirmed', true)->latest('id')->value('id');
                $this->require($resultId !== null, 'SOURCE_CONFLICT', 'لم تعتمد المؤسسة نتيجة الفحص.');
            }
        } else {
            abort_unless($bank->city && $profile->city === $bank->city && $profile->visible_to_banks, 404);
        }

        $exceptVoluntary = $input['source'] === 'voluntary' ? $voluntary?->id : null;
        $this->require(! $this->coordination->hasCommitment($donor->id, $response?->id, $exceptVoluntary),
            'SOURCE_CONFLICT', 'يوجد تنسيق آخر نشط للمتبرع.');
        $this->require(! ($response && Donation::confirmed()->where('response_id', $response->id)->exists())
            && ! ($voluntary && Donation::confirmed()->where('voluntary_request_id', $voluntary->id)->exists()),
            'SOURCE_CONFLICT', 'سبق توثيق هذا التبرع.');

        return [$response, $voluntary, $resultId];
    }

    private function validateEligibility(DonorProfile $profile, string $donatedOn, bool $replacement): void
    {
        $this->require($profile->blood_type_status === BloodTypeStatus::Verified && $profile->blood_type,
            'BLOOD_TYPE_UNVERIFIED', 'اعتماد فصيلة الدم مطلوب.');
        $this->require($profile->donation_history_verified_at !== null,
            'HISTORY_UNVERIFIED', 'اعتماد سجل آخر تبرع مطلوب.');
        $today = CarbonImmutable::today(DonationWaitingPeriod::TIMEZONE);
        $this->require($replacement || $donatedOn >= $today->subDays(7)->toDateString(),
            'DONATION_DATE_TOO_OLD', 'يسمح بالتوثيق خلال سبعة أيام من التبرع.');
        $last = $profile->last_donation_date?->toDateString();
        $next = DonationWaitingPeriod::forDate($last)['next_allowed_date'];
        $this->require($next === null || $donatedOn >= $next,
            'WAITING_PERIOD', "فترة الانتظار تستمر حتى {$next}.");
    }

    private function completeSource(User $actor, ?object $response, ?VoluntaryRequest $voluntary): void
    {
        if ($response) {
            DB::table('blood_request_responses')->where('id', $response->id)
                ->update(['active_donor_id' => null, 'released_at' => now()]);
            $appointments = Appointment::where('response_id', $response->id);
        } elseif ($voluntary?->kind === 'donation') {
            $voluntary->update(['status' => 'completed', 'completed_at' => now(), 'version' => $voluntary->version + 1]);
            $appointments = $voluntary->appointments();
        } else {
            return;
        }

        foreach ($appointments->whereIn('status', ['accepted', 'proposed', 'change_requested'])->lockForUpdate()->get() as $appointment) {
            $this->appointments->finish($appointment, $actor, $appointment->status === 'accepted' ? 'completed' : 'cancelled');
        }
    }

    public function reverse(User $actor, Donation $original, array $input): array
    {
        try {
            return DB::transaction(function () use ($actor, $original, $input): array {
                if ($original->bank_id) {
                    BloodBank::withTrashed()->lockForUpdate()->find($original->bank_id);
                }
                if ($original->campaign_id) {
                    BloodRequest::lockForUpdate()->find($original->campaign_id);
                }
                $donor = $original->donor_id ? User::withTrashed()->lockForUpdate()->find($original->donor_id) : null;
                $profile = $donor?->donorProfile()->lockForUpdate()->first();
                $donation = Donation::lockForUpdate()->findOrFail($original->id);
                $previous = DB::table('donation_corrections')->where('submission_key', $input['submission_key'])->first();
                if ($previous) {
                    $this->require((int) $previous->donation_id === $donation->id && $previous->reason === $input['reason'],
                        'SUBMISSION_CONFLICT', 'مفتاح الإرسال مستخدم ببيانات مختلفة.');

                    return [$donation, true];
                }

                $this->require($donation->status === 'confirmed', 'ALREADY_REVERSED', 'سبق تصحيح هذا التبرع.');
                DB::table('donation_corrections')->insert([
                    'donation_id' => $donation->id, 'corrected_by' => $actor->id, 'corrected_by_name' => $actor->name,
                    'reason' => $input['reason'], 'corrected_at' => now(), 'submission_key' => $input['submission_key'],
                ]);
                $donation->update(['status' => 'reversed']);
                $this->points($donation, 'reversal', -Donation::POINTS);
                if ($profile) {
                    $latest = Donation::confirmed()->where('donor_id', $donor->id)->max('donated_on');
                    $date = max($profile->baseline_last_donation_date ?? '', $latest ?? '');
                    $profile->forceFill([
                        'last_donation_date' => $date ?: null,
                        'profile_version' => $profile->profile_version + 1,
                    ])->save();
                    $this->coordination->refreshDonor($donor->setRelation('donorProfile', $profile));
                }
                $this->appointments->audit($actor, 'DONATION_REVERSED', [
                    'donation_id' => $donation->id, 'reason' => $input['reason'],
                ]);
                $this->notify($donation, 'donation_reversed', 'تم تصحيح توثيق تبرع وخصم 5 نقاط', 'تم تصحيح توثيق تبرع');

                return [$donation, false];
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            if (DB::table('donation_corrections')->where('submission_key', $input['submission_key'])->exists()) {
                throw new ConflictHttpException('SUBMISSION_CONFLICT: مفتاح الإرسال مستخدم مسبقًا.');
            }

            throw $error;
        }
    }

    private function points(Donation $donation, string $type, int $amount): void
    {
        DB::table('point_transactions')->insert([
            'donor_id' => $donation->donor_id, 'donation_id' => $donation->id,
            'type' => $type, 'amount' => $amount, 'created_at' => now(),
        ]);
    }

    private function notify(Donation $donation, string $event, string $donorTitle, string $bankTitle): void
    {
        $notices = [];
        $extra = ['donation_id' => $donation->id];
        if ($donation->donor_id) {
            $notices[] = $this->coordination->notice($donation->campaign_id, "{$event}:{$donation->id}:donor",
                $event, $donorTitle, $donation->public_ref, donor: $donation->donor_id, extra: $extra);
        }
        if ($donation->bank_id) {
            $notices[] = $this->coordination->notice($donation->campaign_id, "{$event}:{$donation->id}:bank",
                $event, $bankTitle, $donation->public_ref, bank: $donation->bank_id, extra: $extra);
        }
        if ($notices) {
            DB::table('blood_request_notices')->insert($notices);
        }
    }

    private function require(bool $valid, string $code, string $message): void
    {
        if (! $valid) {
            throw new ConflictHttpException("{$code}: {$message}");
        }
    }
}
