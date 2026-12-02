<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AttendanceQueryService
{
    public function __construct(
        private readonly AttendanceAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly WorkScheduleResolver $schedules,
        private readonly AttendanceSummaryCalculator $calculator,
    ) {}

    public function history(
        User $actor,
        int $employeeId,
        string $fromDate,
        string $toDate,
        int $perPage,
    ): LengthAwarePaginator {
        $employee = $this->authorizedEmployee($actor, $employeeId);

        return AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->with(['shift', 'sessions.breakSessions'])
            ->orderByDesc('work_date')
            ->paginate(min(max($perPage, 1), 100));
    }

    public function historyQuery(User $actor, int $employeeId, string $fromDate, string $toDate): Builder
    {
        $employee = $this->authorizedEmployee($actor, $employeeId);

        return AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->orderBy('work_date');
    }

    /** @return array<string, mixed> */
    public function summary(User $actor, int $employeeId, string $workDate): array
    {
        $employee = $this->authorizedEmployee($actor, $employeeId);
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $workDate)
            ->with(['shift', 'sessions.breakSessions'])
            ->first();

        $schedule = $day !== null
            ? $this->scheduleContext->forDay($day)
            : $this->schedules->resolve($employee, $workDate);
        $sessions = $day?->sessions->map(fn ($session): array => [
            'check_in_at_utc' => $session->check_in_at_utc,
            'check_out_at_utc' => $session->check_out_at_utc,
        ])->all() ?? [];
        $breaks = $day?->sessions
            ->flatMap(fn ($session) => $session->breakSessions)
            ->map(fn ($break): array => [
                'started_at_utc' => $break->started_at_utc,
                'ended_at_utc' => $break->ended_at_utc,
            ])->all() ?? [];

        $summary = $this->calculator->calculate($schedule, $sessions, $breaks, CarbonImmutable::now('UTC'));
        $reconciliation = $day === null ? null : DB::table('attendance_reconciliations')
            ->where('attendance_day_id', $day->getKey())
            ->first(['biometric_status', 'system_session_status', 'tcr_status', 'result_status', 'reconciled_at_utc']);

        return [
            'employee_id' => (int) $employee->getKey(),
            'work_date' => $workDate,
            'work_timezone' => $day?->work_timezone ?? ($schedule['work_timezone'] ?? config('app.business_timezone')),
            'attendance_day_status' => $day?->status,
            'schedule' => $schedule,
            'summary' => $summary,
            'evidence' => $reconciliation,
        ];
    }

    public function exportableEmployee(User $actor, int $employeeId): Employee
    {
        $permissions = [
            'attendance.history.export.all',
            'attendance.history.export.department',
            'attendance.history.export.team',
            'attendance.history.export-own',
        ];
        $allowed = collect($permissions)->contains(fn (string $permission): bool => app(EmployeeScopedAuthorization::class)->hasPermission($actor, $permission));
        abort_unless($allowed, 403);

        return $this->authorizedEmployee($actor, $employeeId);
    }

    private function authorizedEmployee(User $actor, int $employeeId): Employee
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->authorization->assertCanViewEmployee($actor, $employee);

        return $employee;
    }
}
