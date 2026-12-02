<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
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
            app(TeamLeadershipService::class)->reconcileMembershipChangeWithinTransaction(
                $employeeId,
                $at,
                $actor,
                'employee_archived',
            );
            $this->closeReportingRelationships($employeeId, $at);

            $user = User::withTrashed()->whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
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
}
