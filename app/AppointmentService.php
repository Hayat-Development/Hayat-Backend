<?php

namespace App;


use App\Services\BloodRequestCoordination;
use App\Models\Appointment;
use App\Models\User;
use App\Models\VoluntaryRequest;
use App\Support\DonationWaitingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AppointmentService
{
    public function __construct(
        private readonly BloodRequestCoordination $coordination
    ) {}

    /**
     * المؤسسة تقبل الطلب الطوعي وتقترح موعداً مستقبلياً، أو تعيد اقتراح موعد جديد.
     */
    public function proposeForVoluntary(
        VoluntaryRequest $request,
        User $actor,
        string $scheduledAtIso,
        int $expectedVersion,
        ?string $note = null
    ): array {
        return DB::transaction(function () use ($request, $actor, $scheduledAtIso, $expectedVersion, $note) {
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($request->id);

            if (! $locked->isActive()) {
                throw new ConflictHttpException('REQUEST_CLOSED: لا يمكن تحديد موعد لطلب منتهٍ.');
            }

            if ($locked->version !== $expectedVersion) {
                throw new ConflictHttpException('STALE_VOLUNTARY_REQUEST: تم تحديث الطلب من جلسة أخرى، يرجى تحديث الصفحة.');
            }

            $scheduledAt = $this->parseFutureTimestamp($scheduledAtIso);

            // إذا كان الطلب تبرعاً طوعياً، نتأكد من عدم وجود فترة انتظار 90 يوماً
            if ($locked->kind === VoluntaryRequest::KIND_DONATION) {
                $donor = User::with('donorProfile')->findOrFail($locked->donor_id);
                $waiting = DonationWaitingPeriod::forDate($donor->donorProfile?->last_donation_date?->toDateString());
                if ($waiting['is_blocked']) {
                    throw new ConflictHttpException('DONATION_WAITING_PERIOD: المتبرع لا يزال ضمن فترة الانتظار (90 يوماً).');
                }
            }

            $latestAppointment = Appointment::query()
                ->where('voluntary_request_id', $locked->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            // منع تعديل صامت بعد قبول الموعد
            if ($latestAppointment && $latestAppointment->status === Appointment::STATUS_ACCEPTED) {
                throw new ConflictHttpException('APPOINTMENT_ALREADY_ACCEPTED: لا يمكن تعديل موعد مؤكد.');
            }

            $nextAppVersion = $latestAppointment ? ($latestAppointment->appointment_version + 1) : 1;

            if ($latestAppointment && in_array($latestAppointment->status, [Appointment::STATUS_PROPOSED, Appointment::STATUS_CHANGE_REQUESTED], true)) {
                $latestAppointment->update([
                    'scheduled_at' => $scheduledAt,
                    'status' => Appointment::STATUS_PROPOSED,
                    'appointment_version' => $nextAppVersion,
                    'note' => $note,
                    'proposed_by' => $actor->id,
                    'responded_at' => null,
                ]);
                $appointment = $latestAppointment->fresh();
            } else {
                $appointment = Appointment::create([
                    'voluntary_request_id' => $locked->id,
                    'bank_id' => $locked->bank_id,
                    'donor_id' => $locked->donor_id,
                    'scheduled_at' => $scheduledAt,
                    'status' => Appointment::STATUS_PROPOSED,
                    'appointment_version' => $nextAppVersion,
                    'note' => $note,
                    'proposed_by' => $actor->id,
                ]);
            }

            $locked->update([
                'status' => VoluntaryRequest::STATUS_ACCEPTED,
                'version' => $locked->version + 1,
                'decided_by' => $locked->decided_by ?? $actor->id,
                'decided_at' => $locked->decided_at ?? now(),
            ]);

            $this->sendNotice(
                key: "vol_appt_proposed:{$locked->id}:v{$locked->version}:a{$appointment->appointment_version}",
                type: 'voluntary_appointment_proposed',
                title: 'موعد مقترح لطلبك الطوعي',
                body: 'اقترحت المؤسسة موعداً لحضورك. يمكنك الموافقة أو طلب وقت آخر.',
                donorId: $locked->donor_id,
                voluntaryRequestId: $locked->id
            );

            return [
                'request' => $locked->fresh(),
                'appointment' => $appointment,
            ];
        });
    }

    /**
     * رد المتبرع على موعد الطلب الطوعي (قبول أو طلب وقت آخر).
     */
    public function replyForVoluntary(
        VoluntaryRequest $request,
        User $donor,
        string $status,
        int $expectedVersion,
        ?string $requestedAtIso = null
    ): array {
        return DB::transaction(function () use ($request, $donor, $status, $expectedVersion, $requestedAtIso) {
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($locked->donor_id !== $donor->id) {
                abort(404);
            }

            if ($locked->status !== VoluntaryRequest::STATUS_ACCEPTED) {
                throw new ConflictHttpException('REQUEST_CLOSED: الطلب غير متاح للرد على الموعد.');
            }

            if ($locked->version !== $expectedVersion) {
                throw new ConflictHttpException('STALE_VOLUNTARY_REQUEST: رقم الإصدار قديم، يرجى تحديث البيانات.');
            }

            $appointment = Appointment::query()
                ->where('voluntary_request_id', $locked->id)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $appointment || ! in_array($appointment->status, [Appointment::STATUS_PROPOSED], true)) {
                throw new ConflictHttpException('STALE_APPOINTMENT: لا يوجد موعد مقترح بانتظار ردك.');
            }

            if ($status === Appointment::STATUS_ACCEPTED) {
                $appointment->update([
                    'status' => Appointment::STATUS_ACCEPTED,
                    'appointment_version' => $appointment->appointment_version + 1,
                    'responded_at' => now(),
                ]);
                $noticeType = 'voluntary_appointment_accepted';
                $noticeTitle = 'وافق المتبرع على الموعد';
                $noticeBody = 'أكد المتبرع موافقته على الموعد المقترح للطلب.';
            } elseif ($status === Appointment::STATUS_CHANGE_REQUESTED) {
                if (! $requestedAtIso) {
                    throw ValidationException::withMessages(['requested_at' => ['الوقت البديل مطلوب عند طلب تغيير الموعد.']]);
                }
                $requestedAt = $this->parseFutureTimestamp($requestedAtIso);
                $appointment->update([
                    'scheduled_at' => $requestedAt,
                    'status' => Appointment::STATUS_CHANGE_REQUESTED,
                    'appointment_version' => $appointment->appointment_version + 1,
                    'responded_at' => now(),
                ]);
                $noticeType = 'voluntary_appointment_change_requested';
                $noticeTitle = 'طلب وقت آخر للموعد';
                $noticeBody = 'اقترح المتبرع وقتاً بديلاً للموعد، يرجى المراجعة والرد.';
            } else {
                throw ValidationException::withMessages(['status' => ['حالة الرد غير صالحة.']]);
            }

            $locked->update([
                'version' => $locked->version + 1,
            ]);

            $this->sendNotice(
                key: "vol_appt_reply:{$locked->id}:v{$locked->version}:a{$appointment->appointment_version}",
                type: $noticeType,
                title: $noticeTitle,
                body: $noticeBody,
                bankId: $locked->bank_id,
                voluntaryRequestId: $locked->id
            );

            return [
                'request' => $locked->fresh(),
                'appointment' => $appointment->fresh(),
            ];
        });
    }

    /**
     * إلغاء الموعد النشط المرتبط بطلب طوعي أو استجابة حملة.
     */
    public function cancelForVoluntary(int $voluntaryRequestId): void
    {
        Appointment::query()
            ->where('voluntary_request_id', $voluntaryRequestId)
            ->whereIn('status', [Appointment::STATUS_PROPOSED, Appointment::STATUS_CHANGE_REQUESTED, Appointment::STATUS_ACCEPTED])
            ->update([
                'status' => Appointment::STATUS_CANCELLED,
                'responded_at' => now(),
            ]);
    }

    private function parseFutureTimestamp(string $iso): CarbonImmutable
    {
        try {
            $dt = CarbonImmutable::parse($iso)->setTimezone(DonationWaitingPeriod::TIMEZONE);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['scheduled_at' => ['صيغة التاريخ والوقت غير صالحة.']]);
        }

        if ($dt->lessThanOrEqualTo(CarbonImmutable::now(DonationWaitingPeriod::TIMEZONE))) {
            throw ValidationException::withMessages(['scheduled_at' => ['يجب اختيار تاريخ ووقت في المستقبل.']]);
        }

        return $dt;
    }

    private function sendNotice(
        string $key,
        string $type,
        string $title,
        string $body,
        ?int $donorId = null,
        ?int $bankId = null,
        ?int $voluntaryRequestId = null,
        ?int $responseId = null
    ): void {
        DB::table('blood_request_notices')->upsert([
            $this->coordination->notice(
                request: null,
                key: $key,
                type: $type,
                title: $title,
                body: $body,
                donor: $donorId,
                bank: $bankId,
                extra: [
                    'voluntary_request_id' => $voluntaryRequestId,
                    'response_id' => $responseId,
                ]
            ),
        ], ['event_key'], ['event_key']);
    }
}