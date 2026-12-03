<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeOnboardingService
{
    public function record(User $user): ?object
    {
        return DB::table('employee_onboarding_records')
            ->where('employee_id', $user->employee?->id)
            ->orderByDesc('submission_version')->first();
    }

    public function stage(User $user): string
    {
        $record = $this->record($user);
        if ($record === null) {
            return 'not_required';
        }
        if (in_array($record->status, ['approved', 'completed'], true)) {
            return 'approved';
        }
        if ($user->email_verified_at === null || $user->must_change_password) {
            return 'password_setup';
        }
        if ($record->status === 'submitted') {
            return 'hr_review';
        }
        if ($record->status === 'rejected') {
            return 'rejected';
        }
        if (in_array($record->status, ['draft', 'correction_required'], true)) {
            return 'profile_pending';
        }
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('mandatory', true)->where('effective_from_utc', '<=', $now)
            ->where(fn ($q) => $q->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->pluck('id');
        // Missing published requirements fail closed until HR configures content.
        if ($policies->isEmpty() || DB::table('employee_policy_acceptances')
            ->where('employee_id', $record->employee_id)->whereIn('policy_document_id', $policies)->count() !== $policies->count()) {
            return 'policies_pending';
        }
        $version = config('onboarding.orientation_version');
        $duration = (int) config('onboarding.orientation_duration_seconds', 0);
        if (! is_string($version) || $version === '' || $duration < 1
            || ! DB::table('employee_orientation_video_progress')->where('employee_id', $record->employee_id)
                ->where('content_version', $version)->where('duration_seconds', $duration)
                ->where('watched_seconds', '>=', $duration)->whereNotNull('completed_at_utc')->exists()) {
            return 'orientation_pending';
        }

        return 'ready_for_review';
    }

    public function profileSubmitted(User $actor): void
    {
        $this->mutate($actor, function (object $record) use ($actor): void {
            if (! in_array($record->status, ['draft', 'correction_required'], true)) {
                throw ValidationException::withMessages(['stage' => 'Profile submission is not available at this stage.']);
            }
            $details = $actor->employee->personalDetails;
            if ($details === null || ! $details->mobile_number) {
                throw ValidationException::withMessages(['profile' => 'Complete the required profile details first.']);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)
                ->update(['status' => 'in_progress', 'updated_at' => now('UTC')]);
        }, 'onboarding.profile_submitted');
    }

    public function submit(User $actor): void
    {
        $this->mutate($actor, function (object $record) use ($actor): void {
            if ($this->stage($actor) !== 'ready_for_review') {
                throw ValidationException::withMessages(['stage' => 'Complete the required onboarding stages first.']);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => 'submitted', 'submitted_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }, 'onboarding.submitted');
    }

    public function review(User $actor, int $employeeId, string $decision, ?string $notes): void
    {
        Validator::make(['decision' => $decision, 'notes' => $notes], [
            'decision' => ['required', Rule::in(['approved', 'correction_required', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:2000', 'required_unless:decision,approved'],
        ])->validate();
        DB::transaction(function () use ($actor, $employeeId, $decision, $notes): void {
            $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($reviewer);
            Gate::forUser($reviewer)->authorize('provision', Employee::class);
            abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
            abort_if((int) $reviewer->employee?->id === $employeeId, 403);
            $target = Employee::query()->whereKey($employeeId)->firstOrFail();
            $targetUser = User::query()->whereKey($target->user_id)->lockForUpdate()->firstOrFail();
            abort_unless($targetUser->canCompleteAuthentication(), 422);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $employeeId)
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            if ($record === null || $record->status !== 'submitted') {
                throw ValidationException::withMessages(['stage' => 'Only submitted onboarding can be reviewed.']);
            }
            // Recheck live requirements before approving; newly published content cannot be bypassed.
            if ($decision === 'approved') {
                DB::table('employee_onboarding_records')->where('id', $record->id)->update(['status' => 'in_progress']);
                if ($this->stage($target->user) !== 'ready_for_review') {
                    throw ValidationException::withMessages(['stage' => 'Current onboarding requirements are incomplete.']);
                }
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => $decision, 'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at_utc' => now('UTC'), 'review_notes' => $notes, 'updated_at' => now('UTC'),
            ]);
            app(OrganizationAudit::class)->record($reviewer, 'onboarding.'.$decision, 'employee', $employeeId);
        }, 3);
    }

    private function mutate(User $actor, \Closure $operation, string $action): void
    {
        DB::transaction(function () use ($actor, $operation, $action): void {
            $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($current);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $actor->employee?->id)
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            abort_if($record === null, 404);
            $operation($record);
            app(OrganizationAudit::class)->record($actor, $action, 'employee', (int) $record->employee_id);
        }, 3);
    }

    private function assertEligible(User $actor): void
    {
        abort_unless($actor->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($actor), 403);
    }
}
