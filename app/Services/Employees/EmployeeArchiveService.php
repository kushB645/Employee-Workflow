<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\WorkModeLifecycleService;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeArchiveService
{
    public function __construct(private readonly EmployeeStructureLock $structureLock) {}

    public function archive(int $employeeId, ?CarbonInterface $archivedAt = null, ?User $actor = null): Employee
    {
        $at = $archivedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::instance($archivedAt)->utc();

        return $this->structureLock->run(function () use ($employeeId, $at, $actor): Employee {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();

            if ($employee->status === 'archived') {
                return $employee;
            }

            if ($employee->employment_started_at->greaterThan($at->toDateString())) {
                throw ValidationException::withMessages(['archived_at' => 'An employee cannot be archived before employment starts.']);
            }

            if ($employee->employment_ended_at !== null && $employee->employment_ended_at->greaterThan($at->toDateString())) {
                throw ValidationException::withMessages(['archived_at' => 'An employee cannot be archived before the recorded employment end date.']);
            }

            $this->closeTeamMemberships($employeeId, $at);
            $this->closeOfficeAssignments($employeeId, $at, $actor);
            app(TeamLeadershipService::class)->reconcileMembershipChangeWithinTransaction(
                $employeeId,
                $at,
                $actor,
                'employee_archived',
            );
            $this->closeReportingRelationships($employeeId, $at);

            $user = User::withTrashed()->whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            app(WorkModeLifecycleService::class)->closeEmployeeWithinTransaction(
                $employeeId,
                $at,
                $actor,
                'account_inactive',
            );
            app(EmployeeTaskTimeTrackingService::class)
                ->closeEmployeeWithinTransaction($employeeId, $at, 'account_inactive', $actor?->getKey());
            $user->account_status = 'disabled';
            $user->save();

            $employee->status = 'archived';
            $employee->archived_at = $at;
            $employee->employment_ended_at ??= $at->toDateString();
            $employee->save();

            return $employee->refresh();
        });
    }

    private function closeTeamMemberships(int $employeeId, CarbonImmutable $at): void
    {
        DB::table('team_members')
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $at)
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->update(['status' => 'ended', 'effective_to' => $at, 'updated_at' => $at]);

        DB::table('team_members')
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '>=', $at)
            ->update(['status' => 'cancelled', 'updated_at' => $at]);
    }

    private function closeReportingRelationships(int $employeeId, CarbonImmutable $at): void
    {
        DB::table('reporting_relationships')
            ->where(function ($query) use ($employeeId): void {
                $query->where('employee_id', $employeeId)->orWhere('reports_to_employee_id', $employeeId);
            })
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $at)
            ->where(function ($query) use ($at): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $at);
            })
            ->update(['status' => 'ended', 'effective_to' => $at, 'updated_at' => $at]);

        DB::table('reporting_relationships')
            ->where(function ($query) use ($employeeId): void {
                $query->where('employee_id', $employeeId)->orWhere('reports_to_employee_id', $employeeId);
            })
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '>=', $at)
            ->update(['status' => 'cancelled', 'updated_at' => $at]);
    }

    private function closeOfficeAssignments(int $employeeId, CarbonImmutable $at, ?User $actor): void
    {
        $assignments = DB::table('employee_office_assignments')->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])->orderBy('id')->lockForUpdate()->get();
        foreach ($assignments as $assignment) {
            $start = CarbonImmutable::parse($assignment->effective_from_utc, 'UTC');
            if ($start->greaterThanOrEqualTo($at)) {
                DB::table('employee_office_assignments')->where('id', $assignment->id)->update([
                    'status' => 'cancelled', 'updated_at' => $at,
                ]);

                continue;
            }
            if ($assignment->effective_to_utc === null
                || CarbonImmutable::parse($assignment->effective_to_utc, 'UTC')->greaterThan($at)) {
                DB::table('employee_office_assignments')->where('id', $assignment->id)->update([
                    'effective_to_utc' => $at, 'updated_at' => $at,
                ]);
            }
        }
        if ($actor !== null) {
            app(OrganizationAudit::class)->record($actor, 'organization.employee_office.assignments_closed',
                'employee', $employeeId, null, ['closed_at_utc' => $at->toIso8601String()]);
        }
    }
}
