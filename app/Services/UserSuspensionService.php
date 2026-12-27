<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserSuspensionService
{
    public function update(Request $request, Builder $scope, int $id, string $action): User
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([UserStatus::Active->value, UserStatus::Suspended->value])],
            'reason' => ['required_if:status,suspended', 'nullable', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required_if' => 'سبب التوقيف مطلوب.',
            'reason.min' => 'سبب التوقيف يجب أن يكون 3 أحرف على الأقل.',
        ]);

        return DB::transaction(function () use ($request, $scope, $id, $data, $action): User {
            $user = $scope->withTrashed()->lockForUpdate()->findOrFail($id);
            $suspending = $data['status'] === UserStatus::Suspended->value;
            abort_if($suspending && $user->trashed(), 409, 'هذا الحساب موقوف بالفعل.');

            $status = $suspending
                ? UserStatus::Suspended
                : ($user->email_verified_at ? UserStatus::Active : UserStatus::PendingVerification);
            $reason = $suspending ? $data['reason'] : null;
            $user->fill(['status' => $status, 'suspension_reason' => $reason]);

            if ($user->trashed()) {
                $user->restore();
            } else {
                $user->save();
            }

            if ($suspending) {
                app(\App\AppointmentService::class)->suspend($request->user(), donor: $id);
                $user->tokens()->delete();
            }

            $this->audit($request->user(), $action, 'Changed user '.$user->id.' status to '.$status->value.($reason ? ': '.$reason : ''));

            return $user;
        });
    }

    public function deletePermanently(User $actor, Builder $scope, int $id, string $action): void
    {
        DB::transaction(function () use ($actor, $scope, $id, $action): void {
            $user = $scope->withTrashed()->lockForUpdate()->findOrFail($id);
            abort_unless($user->trashed() || $user->status === UserStatus::Suspended, 409, 'أوقف الحساب قبل حذفه نهائيًا.');

            $hasHistory = DB::table('donation_responses')->where('user_id', $id)->exists()
                || DB::table('donation_requests')->where('blood_bank_id', $id)->exists()
                || DB::table('donor_profiles')->where('blood_type_verified_by_user_id', $id)->exists()
                || DB::table('audit_logs')->where('user_id', $id)
                    ->whereNotIn('action', ['voluntary_pending', 'voluntary_cancelled',
                        'voluntary_appointment_accepted', 'voluntary_appointment_change_requested',
                        'voluntary_appointment_cancelled', 'campaign_appointment_accepted',
                        'campaign_appointment_change_requested', 'campaign_appointment_cancelled'])->exists()
                || $user->organizationMembership()->exists();
            abort_if($hasHistory, 409, 'لا يمكن حذف هذا الحساب نهائيًا لارتباطه بسجلات محفوظة. يمكن إبقاؤه موقوفًا.');

            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            app(\App\AppointmentService::class)->suspend($actor, donor: $id);
            $user->forceDelete();
            $this->audit($actor, $action, 'Permanently deleted user '.$id);
        });
    }

    private function audit(User $actor, string $action, string $description): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $actor->id, 'action' => $action, 'description' => $description,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
