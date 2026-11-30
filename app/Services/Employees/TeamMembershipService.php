<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Team;
use App\Models\TeamMember;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamMembershipService
{
    public function __construct(private readonly EmployeeStructureLock $structureLock) {}

    public function assign(
        int $employeeId,
        int $teamId,
        string $membershipType,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo = null,
    ): TeamMember {
        if (! in_array($membershipType, ['primary', 'secondary'], true)) {
            throw ValidationException::withMessages(['membership_type' => 'The team membership type is invalid.']);
        }

        $from = CarbonImmutable::instance($effectiveFrom)->utc();
        $to = $effectiveTo === null ? null : CarbonImmutable::instance($effectiveTo)->utc();

        if ($to !== null && $to->lessThanOrEqualTo($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The end time must be later than the start time.']);
        }

        return $this->structureLock->run(function () use ($employeeId, $teamId, $membershipType, $from, $to): TeamMember {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();
            $team = Team::query()->whereKey($teamId)->lockForUpdate()->first();

            if ($employee === null || $team === null) {
                throw ValidationException::withMessages(['team_membership' => 'The employee and team must exist.']);
            }

            if ($employee->status !== 'active' || $employee->archived_at !== null || $team->status !== 'active') {
                throw ValidationException::withMessages(['team_membership' => 'Only active employees and teams can be assigned.']);
            }

            $now = CarbonImmutable::now('UTC');
            $status = $to !== null && $to->lessThanOrEqualTo($now)
                ? 'ended'
                : ($from->greaterThan($now) ? 'scheduled' : 'active');

            $this->closeReplacedPrimaryMembership($employeeId, $membershipType, $from, $status);
            $this->assertNoOverlappingMembership($employeeId, $teamId, $membershipType, $from, $to);

            try {
                $membership = new TeamMember([
                    'employee_id' => $employeeId,
                    'team_id' => $teamId,
                    'membership_type' => $membershipType,
                    'effective_from' => $from,
                    'effective_to' => $to,
                ]);
                $membership->status = $status;
                $membership->save();

                return $membership;
            } catch (QueryException $exception) {
                if (in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 3819], true)) {
                    throw ValidationException::withMessages(['team_membership' => 'The team membership conflicts with an existing assignment.']);
                }

                throw $exception;
            }
        });
    }

    private function closeReplacedPrimaryMembership(
        int $employeeId,
        string $membershipType,
        CarbonImmutable $from,
        string $status,
    ): void
    {
        if ($membershipType !== 'primary' || $status === 'ended') {
            return;
        }

        $current = TeamMember::query()
            ->where('employee_id', $employeeId)
            ->where('membership_type', 'primary')
            ->where('status', 'active')
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            })
            ->lockForUpdate()
            ->first();

        if ($current === null) {
            return;
        }

        if ($from->lessThanOrEqualTo(CarbonImmutable::parse($current->effective_from, 'UTC'))) {
            throw ValidationException::withMessages(['effective_from' => 'The new primary team membership must start after the existing membership.']);
        }

        $current->status = 'ended';
        $current->effective_to = $from;
        $current->save();
    }

    private function assertNoOverlappingMembership(
        int $employeeId,
        int $teamId,
        string $membershipType,
        CarbonImmutable $from,
        ?CarbonImmutable $to,
    ): void {
        $query = TeamMember::query()
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $to ?? '9999-12-31 23:59:59.999999')
            ->where(function ($builder) use ($from): void {
                $builder->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            });

        if ($membershipType === 'primary') {
            $query->where('membership_type', 'primary');
        } else {
            $query->where('team_id', $teamId)->where('membership_type', 'secondary');
        }

        if ($query->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['team_membership' => 'The team membership overlaps an existing assignment.']);
        }
    }
}
