<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\ReportingRelationship;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportingRelationshipService
{
    private const TYPES = ['primary', 'matrix', 'functional'];

    public function __construct(private readonly EmployeeStructureLock $structureLock) {}

    public function assign(
        int $employeeId,
        int $managerId,
        string $relationshipType,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo = null,
    ): ReportingRelationship {
        if ($employeeId === $managerId) {
            throw ValidationException::withMessages(['reports_to_employee_id' => 'An employee cannot report to themselves.']);
        }

        if (! in_array($relationshipType, self::TYPES, true)) {
            throw ValidationException::withMessages(['relationship_type' => 'The reporting relationship type is invalid.']);
        }

        $from = CarbonImmutable::instance($effectiveFrom)->utc();
        $to = $effectiveTo === null ? null : CarbonImmutable::instance($effectiveTo)->utc();

        if ($to !== null && $to->lessThanOrEqualTo($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The end time must be later than the start time.']);
        }

        return $this->structureLock->run(function () use ($employeeId, $managerId, $relationshipType, $from, $to): ReportingRelationship {
            $employees = Employee::query()
                ->whereKey([$employeeId, $managerId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($employees->count() !== 2) {
                throw ValidationException::withMessages(['employee_id' => 'Both reporting employees must exist.']);
            }

            foreach ($employees as $employee) {
                if ($employee->status !== 'active' || $employee->archived_at !== null) {
                    throw ValidationException::withMessages(['employee_id' => 'Archived or inactive employees cannot be assigned in the reporting hierarchy.']);
                }
            }

            $now = CarbonImmutable::now('UTC');
            $status = $to !== null && $to->lessThanOrEqualTo($now)
                ? 'ended'
                : ($from->greaterThan($now) ? 'scheduled' : 'active');

            $this->closeReplacedPrimaryAssignment($employeeId, $relationshipType, $from, $status);
            $this->assertNoOverlappingAssignment($employeeId, $managerId, $relationshipType, $from, $to);
            $this->assertAcyclicDuringInterval($employeeId, $managerId, $from, $to);

            try {
                $relationship = new ReportingRelationship([
                    'employee_id' => $employeeId,
                    'reports_to_employee_id' => $managerId,
                    'relationship_type' => $relationshipType,
                    'effective_from' => $from,
                    'effective_to' => $to,
                ]);
                $relationship->status = $status;
                $relationship->save();

                return $relationship;
            } catch (QueryException $exception) {
                if (in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 3819], true)) {
                    throw ValidationException::withMessages(['reporting_relationship' => 'The reporting assignment conflicts with an existing assignment.']);
                }

                throw $exception;
            }
        });
    }

    private function closeReplacedPrimaryAssignment(
        int $employeeId,
        string $relationshipType,
        CarbonImmutable $from,
        string $status,
    ): void
    {
        if ($relationshipType !== 'primary' || $status === 'ended') {
            return;
        }

        $current = ReportingRelationship::query()
            ->where('employee_id', $employeeId)
            ->where('relationship_type', 'primary')
            ->where('status', 'active')
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            })
            ->lockForUpdate()
            ->first();

        if ($current === null) {
            return;
        }

        $currentStart = CarbonImmutable::parse($current->effective_from, 'UTC');

        if ($from->lessThanOrEqualTo($currentStart)) {
            throw ValidationException::withMessages(['effective_from' => 'The new primary reporting assignment must start after the existing assignment.']);
        }

        $current->status = 'ended';
        $current->effective_to = $from;
        $current->save();
    }

    private function assertNoOverlappingAssignment(
        int $employeeId,
        int $managerId,
        string $relationshipType,
        CarbonImmutable $from,
        ?CarbonImmutable $to,
    ): void {
        $query = ReportingRelationship::query()
            ->where('employee_id', $employeeId)
            ->where('relationship_type', $relationshipType)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $to ?? '9999-12-31 23:59:59.999999')
            ->where(function ($builder) use ($from): void {
                $builder->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            });

        if ($relationshipType !== 'primary') {
            $query->where('reports_to_employee_id', $managerId);
        }

        if ($query->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['reporting_relationship' => 'The reporting assignment overlaps an existing assignment.']);
        }
    }

    private function assertAcyclicDuringInterval(
        int $employeeId,
        int $managerId,
        CarbonImmutable $from,
        ?CarbonImmutable $to,
    ): void {
        $upperBound = $to ?? '9999-12-31 23:59:59.999999';
        $edges = DB::table('reporting_relationships')
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $upperBound)
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            })
            ->get(['employee_id', 'reports_to_employee_id', 'effective_from', 'effective_to']);

        $checkpoints = [$from];

        foreach ($edges as $edge) {
            $edgeStart = CarbonImmutable::parse($edge->effective_from, 'UTC');

            if ($edgeStart->greaterThan($from) && ($to === null || $edgeStart->lessThan($to))) {
                $checkpoints[$edgeStart->format('U.u')] = $edgeStart;
            }
        }

        usort($checkpoints, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);

        foreach ($checkpoints as $at) {
            $graph = [];

            foreach ($edges as $edge) {
                $edgeStart = CarbonImmutable::parse($edge->effective_from, 'UTC');
                $edgeEnd = $edge->effective_to === null ? null : CarbonImmutable::parse($edge->effective_to, 'UTC');

                if ($edgeStart->lessThanOrEqualTo($at) && ($edgeEnd === null || $edgeEnd->greaterThan($at))) {
                    $graph[(int) $edge->employee_id][] = (int) $edge->reports_to_employee_id;
                }
            }

            if ($to === null || $at->lessThan($to)) {
                $graph[$employeeId][] = $managerId;
            }

            $pending = [$managerId];
            $visited = [];

            while ($pending !== []) {
                $node = array_pop($pending);

                if ($node === $employeeId) {
                    throw ValidationException::withMessages(['reports_to_employee_id' => 'The reporting assignment would create a circular hierarchy.']);
                }

                if (isset($visited[$node])) {
                    continue;
                }

                $visited[$node] = true;
                $pending = array_merge($pending, $graph[$node] ?? []);
            }
        }
    }
}
