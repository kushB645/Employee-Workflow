<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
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
                ->where('tracking_state', 'server_tracked')
                ->where('watched_seconds', '>=', $duration)->whereNotNull('completed_at_utc')->exists()
            || ! app(OnboardingOrientationService::class)->isMediaAvailable()) {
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
            app(OnboardingEmploymentClassificationService::class)->validateForProfileSubmission($actor);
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
            app(OnboardingEmploymentClassificationService::class)->validateForSubmission($actor);
            foreach ($actor->employee->educationRecords()->lockForUpdate()->pluck('id') as $educationId) {
                app(OnboardingEducationService::class)->validateForSubmission($actor, (int) $educationId);
            }
            app(EmployeeDocumentService::class)->assertRequirementsReady(
                Employee::query()->where('user_id', $actor->id)->firstOrFail(),
            );
            $submittedAt = now('UTC');
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => 'submitted', 'submitted_at_utc' => $submittedAt,
                'reviewed_by_user_id' => null, 'reviewed_at_utc' => null, 'review_notes' => null,
                'updated_at' => $submittedAt,
            ]);
            $this->notifyReviewers($actor, (int) $actor->employee->id, $record, $submittedAt);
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
            abort_unless(app(EmployeeScopedAuthorization::class)->containsEmployee(
                $reviewer, 'employees.provision', $employeeId, ['organization']), 404);
            $target = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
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
                app(OnboardingEmploymentClassificationService::class)->validateForReview($target);
                app(OnboardingEducationService::class)->validateForReview($reviewer, $target);
                app(EmployeeDocumentService::class)->assertRequirementsReady($target);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => $decision, 'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at_utc' => now('UTC'), 'review_notes' => $notes, 'updated_at' => now('UTC'),
            ]);
            app(OrganizationAudit::class)->record($reviewer, 'onboarding.'.$decision, 'employee', $employeeId);
            if (in_array($decision, ['correction_required', 'rejected'], true)) {
                app(NotificationPublisher::class)->publish(
                    (int) $targetUser->id, 'onboarding.'.$decision, 'onboarding', 'employee', $employeeId,
                    'Onboarding review update', 'HR reviewed your onboarding. Sign in to see the next steps.',
                    'onboarding-'.$record->submission_version.'-'.$decision,
                );
            }
        }, 3);
    }

    public function reviewQueue(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $reviewer = User::query()->findOrFail($actor->id);
        $this->assertEligible($reviewer);
        Gate::forUser($reviewer)->authorize('provision', Employee::class);
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
        $employeeIds = app(EmployeeScopedAuthorization::class)
            ->employees($reviewer, 'employees.provision', ['organization'])->select('employees.id');

        return DB::table('employee_onboarding_records as onboarding')
            ->join('employees', 'employees.id', '=', 'onboarding.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('employees.id', $employeeIds)
            ->where('employees.user_id', '<>', $reviewer->id)
            ->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->where('onboarding.status', 'submitted')
            ->whereRaw('onboarding.submission_version = (SELECT MAX(current_records.submission_version) FROM employee_onboarding_records AS current_records WHERE current_records.employee_id = onboarding.employee_id)')
            ->orderBy('onboarding.submitted_at_utc')->orderBy('employees.id')
            ->select([
                'employees.id as employee_id', 'employees.employee_number', 'users.name as employee_name',
                'onboarding.submission_version', 'onboarding.submitted_at_utc',
            ])
            ->paginate(min(max($perPage, 1), 100));
    }

    private function notifyReviewers(User $employeeUser, int $employeeId, object $record, \DateTimeInterface $submittedAt): void
    {
        $reviewerIds = User::query()->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->where('users.id', '<>', $employeeUser->id)
            ->whereHas('roles', static fn ($roles) => $roles
                ->whereIn('name', ['HR', 'Admin'])->where('guard_name', 'web')
                ->whereHas('permissions', static fn ($permissions) => $permissions->where('name', 'employees.provision')))
            ->orderBy('users.id')->pluck('users.id');
        $publisher = app(NotificationPublisher::class);
        $occurrence = 'onboarding-'.$record->submission_version.'-'.$submittedAt->format('YmdHis.u');

        foreach ($reviewerIds as $reviewerId) {
            $publisher->publish(
                (int) $reviewerId, 'onboarding.submitted', 'onboarding', 'employee', $employeeId,
                'Onboarding ready for review', 'A submitted employee onboarding record is ready for HR review.',
                $occurrence, 'employees.provision',
            );
        }
    }

    private function mutate(User $actor, \Closure $operation, string $action): void
    {
        DB::transaction(function () use ($actor, $operation, $action): void {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($current);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $employee->getKey())
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            abort_if($record === null, 404);
            $operation($record);
            app(OrganizationAudit::class)->record($current, $action, 'employee', (int) $record->employee_id);
        }, 3);
    }

    private function assertEligible(User $actor): void
    {
        abort_unless($actor->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($actor), 403);
    }
}
