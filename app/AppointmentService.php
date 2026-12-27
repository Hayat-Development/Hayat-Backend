<?php

namespace App;

use App\Models\Appointment;
use App\Models\BloodBank;
use App\Models\BloodRequest;
use App\Models\User;
use App\Models\VoluntaryRequest;
use App\Services\BloodRequestCoordination;
use App\Support\DonationWaitingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AppointmentService
{
    public function __construct(private BloodRequestCoordination $coordination) {}

    public function donor(int $id, bool $donation): User
    {
        $donor = User::lockForUpdate()->findOrFail($id);
        abort_unless($donor->isActive() && $donor->email_verified_at, 403);
        $profile = $donor->donorProfile()->lockForUpdate()->firstOrFail();
        $donor->setRelation('donorProfile', $profile);
        if ($donation && DonationWaitingPeriod::forDate($profile->last_donation_date?->toDateString())['is_blocked']) {
            throw new ConflictHttpException('DONATION_WAITING_PERIOD: لم تنتهِ فترة الانتظار البالغة 90 يومًا.');
        }
        if ($donation && ! $profile->blood_type) {
            throw ValidationException::withMessages(['kind' => 'اطلب فحص الفصيلة أولاً.']);
        }

        return $donor;
    }

    public function voluntary(Request $request, VoluntaryRequest $item, bool $reply): array
    {
        $actor = $request->user();
        abort_unless($reply ? $item->donor_id === $actor->id : $item->bank_id === $actor->blood_bank_id, 404);

        return DB::transaction(function () use ($request, $item, $reply, $actor) {
            $this->activeBank($item->bank_id);
            abort_unless($item->donor_id, 404);
            $this->donor($item->donor_id, $item->kind === 'donation');
            $row = VoluntaryRequest::lockForUpdate()->findOrFail($item->id);
            $data = $this->validateInput($request, $reply, 1);
            $row->checkVersion((int) $data['expected_version']);
            if (! $row->isActive() || ($reply && $row->status !== 'accepted')) {
                throw new ConflictHttpException('REQUEST_CLOSED: الطلب غير متاح للموعد.');
            }
            $appointment = $row->appointments()->latest('id')->lockForUpdate()->first()
                ?? new Appointment($row->only('bank_id', 'donor_id') + ['voluntary_request_id' => $row->id]);
            $this->change($appointment, $actor, $data, $reply);
            $wasPending = $row->status === 'pending';
            $row->update(['status' => 'accepted', 'version' => $row->version + 1,
                'decided_by' => $row->decided_by ?? $actor->id, 'decided_at' => $row->decided_at ?? now()]);
            if ($wasPending) {
                $this->audit($actor, 'voluntary_accepted', ['id' => $row->id, 'version' => $row->version, 'previous_status' => 'pending']);
            }

            return ['request' => $row->details(! $reply), 'appointment' => $appointment->details()];
        });
    }

    public function campaign(Request $request, int $id, ?int $responseId = null): array
    {
        $actor = $request->user();
        $reply = $responseId === null;

        return DB::transaction(function () use ($request, $id, $responseId, $actor, $reply) {
            $bankId = BloodRequest::findOrFail($id)->bank_id;
            abort_unless($reply || $bankId === $actor->blood_bank_id, 404);
            $this->activeBank($bankId);
            $campaign = BloodRequest::lockForUpdate()->findOrFail($id);
            $query = DB::table('blood_request_responses')->where('request_id', $id);
            $reply ? $query->where('donor_id', $actor->id) : $query->where('id', $responseId);
            $response = $query->firstOrFail();
            if (! $response->active_donor_id || $campaign->status !== 'active') {
                throw new ConflictHttpException('REQUEST_CLOSED: التنسيق غير متاح.');
            }
            $this->donor($response->donor_id, true);
            $response = $query->lockForUpdate()->firstOrFail();
            if ($response->status !== 'accepted' || $response->active_donor_id !== $response->donor_id) {
                throw new ConflictHttpException('REQUEST_CLOSED: الاستجابة غير جارية.');
            }
            $data = $this->validateInput($request, $reply, $reply ? 1 : 0);
            $appointment = Appointment::where('response_id', $response->id)->where('status', '!=', 'cancelled')
                ->latest('id')->lockForUpdate()->first() ?? new Appointment([
                    'response_id' => $response->id, 'blood_request_id' => $id,
                    'donor_id' => $response->donor_id, 'bank_id' => $bankId,
                ]);
            if ((int) $data['expected_version'] !== (int) $appointment->appointment_version) {
                throw new ConflictHttpException('STALE_APPOINTMENT: حدّث بيانات الموعد.');
            }
            $this->change($appointment, $actor, $data, $reply);

            return ['response_id' => $response->id, 'appointment' => $appointment->details(),
                'appointment_version' => $appointment->appointment_version];
        });
    }

    private function activeBank(?int $id): void
    {
        if (! BloodBank::where('status', 'active')->lockForUpdate()->find($id)) {
            throw new ConflictHttpException('REQUEST_CLOSED: المؤسسة غير متاحة.');
        }
    }

    private function validateInput(Request $request, bool $reply, int $min): array
    {
        return $request->validate(['expected_version' => "required|integer|min:$min"] + ($reply ? [
            'status' => 'required|in:accepted,change_requested',
            'requested_at' => 'required_if:status,change_requested|nullable|string|date',
        ] : ['scheduled_at' => 'required|string|date', 'note' => 'nullable|string|max:400']));
    }

    private function change(Appointment $slot, User $actor, array $data, bool $reply): void
    {
        $before = $slot->details();
        if ($reply ? ($slot->status !== 'proposed' || ! $slot->scheduled_at->isFuture())
            : ($slot->exists && $slot->status !== 'change_requested')) {
            throw new ConflictHttpException('STALE_APPOINTMENT: الموعد منتهٍ أو غير قابل للتعديل.');
        }
        if (! $reply || $data['status'] === 'change_requested') {
            $field = $reply ? 'requested_at' : 'scheduled_at';
            $value = $data[$field];
            if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value)) {
                throw ValidationException::withMessages([$field => 'أدخل الوقت بصيغة ISO 8601 مع المنطقة الزمنية.']);
            }
            $time = CarbonImmutable::parse($value)->utc()->startOfSecond();
            if (! $time->isFuture() || ($reply && $time->equalTo($slot->scheduled_at))) {
                throw ValidationException::withMessages([$field => 'اختر وقتًا مستقبليًا مختلفًا.']);
            }
            $slot->scheduled_at = $time;
        }
        if (! $reply) {
            $slot->proposed_by = $actor->id;
            $slot->note = $data['note'] ?? null;
        }
        $slot->status = $reply ? $data['status'] : 'proposed';
        $slot->responded_at = $reply ? now() : null;
        $slot->appointment_version = (int) $slot->appointment_version + 1;
        $slot->save();
        $this->appointmentEvent($slot, $actor, $before);
    }

    public function cancelResponse(int $id, User $actor): void
    {
        Appointment::where('response_id', $id)->whereIn('status', ['proposed', 'accepted', 'change_requested'])
            ->lockForUpdate()->get()->each(fn ($slot) => $this->finish($slot, $actor));
    }

    public function suspend(User $actor, ?int $bank = null, ?int $donor = null): void
    {
        $rows = VoluntaryRequest::whereIn('status', ['pending', 'accepted'])
            ->where($bank ? 'bank_id' : 'donor_id', $bank ?? $donor)->orderBy('donor_id')->get();
        foreach ($rows as $item) {
            User::withTrashed()->lockForUpdate()->find($item->donor_id);
            $row = VoluntaryRequest::lockForUpdate()->find($item->id);
            if (! $row?->isActive()) {
                continue;
            }
            $row->update(['status' => 'cancelled', 'version' => $row->version + 1,
                'decision_reason' => $bank ? 'إيقاف المؤسسة' : 'إيقاف المتبرع',
                'decided_by' => $actor->id, 'decided_at' => now()]);
            if ($slot = $row->latestAppointment) {
                $this->finish($slot, $actor);
            }
            $this->event($row, $actor, 'أُلغي الطلب بسبب '.$row->decision_reason);
        }
        if ($donor) {
            $active = DB::table('blood_request_responses')->where('active_donor_id', $donor)->lockForUpdate()->first();
            if ($active) {
                $this->cancelResponse($active->id, $actor);
                DB::table('blood_request_responses')->where('id', $active->id)
                    ->update(['active_donor_id' => null, 'released_at' => now()]);
            }
        }
    }

    public function finish(Appointment $slot, User $actor, string $status = 'cancelled'): void
    {
        $before = $slot->details();
        $slot->update(['status' => $status, 'appointment_version' => $slot->appointment_version + 1]);
        $this->appointmentEvent($slot, $actor, $before);
    }

    private function appointmentEvent(Appointment $slot, User $actor, array $before): void
    {
        $type = ($slot->voluntary_request_id ? 'voluntary' : 'campaign').'_appointment_'.$slot->status;
        $this->audit($actor, $type, ['before' => $before, 'after' => $slot->details()]);
        if ($slot->status === 'completed') {
            return;
        }
        $title = match ($slot->status) {
            'proposed' => 'اقترحت المؤسسة موعدًا جديدًا',
            'accepted' => 'وافق المتبرع على الموعد',
            'change_requested' => 'طلب المتبرع وقتًا آخر',
            'cancelled' => 'أُلغي الموعد',
        };
        $bank = $slot->status !== 'proposed';
        $this->notify($type, "slot:$slot->id:$slot->appointment_version", $title,
            $bank ? null : $slot->donor_id, $bank ? $slot->bank_id : null,
            $slot->voluntary_request_id, $slot->blood_request_id, $slot->response_id);
    }

    public function event(VoluntaryRequest $row, User $actor, string $title): void
    {
        $type = 'voluntary_'.$row->status;
        $this->audit($actor, $type, $row->only('id', 'status', 'version', 'decision_reason', 'bank_id', 'donor_id'));
        $key = "vol:$row->id:$row->version";
        if ($row->status !== 'cancelled' || $actor->id !== $row->donor_id) {
            $this->notify($type, "$key:donor", $title, $row->donor_id, null, $row->id);
        }
        if (in_array($row->status, ['pending', 'cancelled'], true)) {
            $this->notify($type, "$key:bank", $row->status === 'pending' ? 'طلب طوعي جديد' : $title, null, $row->bank_id, $row->id);
        }
    }

    private function notify(string $type, string $key, string $title, ?int $donor, ?int $bank,
        ?int $voluntary, ?int $campaign = null, ?int $response = null): void
    {
        DB::table('blood_request_notices')->upsert([$this->coordination->notice(
            $campaign, $key, $type, $title, 'افتح تفاصيل الطلب لمراجعة الحالة.', $donor, $bank,
            ['voluntary_request_id' => $voluntary, 'response_id' => $response]
        )], ['event_key'], ['event_key']);
    }

    public function audit(User $actor, string $action, array $details): void
    {
        DB::table('audit_logs')->insert(['user_id' => $actor->id, 'action' => $action,
            'description' => json_encode(['actor_id' => $actor->id] + $details, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}
