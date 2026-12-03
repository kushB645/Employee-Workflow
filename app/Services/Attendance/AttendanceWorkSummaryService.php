<?php

namespace App\Services\Attendance;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AttendanceWorkSummaryService
{
    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly WorkModeSummaryCalculator $calculator,
        private readonly OrganizationAudit $audit,
    ) {}

    public function markPending(User $actor, AttendanceDay $day): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-summary state must share the attendance transaction.');
        }
        if (DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->exists()) {
            return;
        }

        $id = DB::table('attendance_work_summaries')->insertGetId([
            'attendance_day_id' => $day->getKey(),
            'employee_id' => $day->employee_id,
            'status' => 'pending',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $this->audit->record($actor, 'attendance.work_summary.pending', 'attendance_work_summary', $id, null, [
            'attendance_day_id' => (int) $day->getKey(),
            'status' => 'pending',
        ]);
        app(NotificationPublisher::class)->publish((int) $actor->getKey(),
            'work_summary.pending', 'work_summary', 'attendance_work_summary', $id,
            'Work summary pending', 'A work summary is ready for your review.');
    }

    /** @return array<string, mixed> */
    public function own(User $actor, string $workDate): array
    {
        $employee = $this->attendance->ownEmployee($actor, 'attendance.history.view-own');

        return $this->forEmployee($actor, (int) $employee->getKey(), $workDate);
    }

    /** @return array<string, mixed> */
    public function forEmployee(User $actor, int $employeeId, string $workDate): array
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $day = AttendanceDay::query()->where('employee_id', $employeeId)->where('work_date', $workDate)->firstOrFail();
        $summary = DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->first();

        return $this->payload($day, $summary);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function submitOwn(User $actor, string $workDate, array $data): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.work-summary.submit-own'), 403);
        $regularMinutes = (int) ($data['regular_minutes'] ?? 0);
        $afterHoursMinutes = (int) ($data['after_hours_minutes'] ?? 0);
        $regularText = $this->text($data['regular_work_summary'] ?? null);
        $afterHoursText = $this->text($data['after_hours_work_summary'] ?? null);
        $remarks = $this->text($data['remarks'] ?? null);
        if ($regularMinutes < 0 || $afterHoursMinutes < 0 || $regularMinutes + $afterHoursMinutes < 1
            || $regularMinutes + $afterHoursMinutes > 1440
            || ! $this->validDescription($regularMinutes, $regularText)
            || ! $this->validDescription($afterHoursMinutes, $afterHoursText)
            || ($remarks !== null && mb_strlen($remarks) > 1000)) {
            throw ValidationException::withMessages(['work_summary' => 'Valid durations and matching work descriptions are required.']);
        }

        return DB::transaction(function () use ($actor, $workDate, $regularMinutes, $afterHoursMinutes, $regularText, $afterHoursText, $remarks): array {
            $employee = Employee::query()
                ->where('user_id', $actor->getKey())->where('status', 'active')
                ->whereNull('archived_at')->whereNull('employment_ended_at')
                ->lockForUpdate()->firstOrFail();
            $day = AttendanceDay::query()->where('employee_id', $employee->getKey())
                ->where('work_date', $workDate)->lockForUpdate()->firstOrFail();
            if ($day->status === 'void') {
                throw new ConflictHttpException('A void attendance day cannot receive a work summary.');
            }

            $sessions = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
            if ($sessions->isEmpty() || $sessions->contains(fn (AttendanceSession $session): bool => $session->check_in_at_utc === null || $session->check_out_at_utc === null)) {
                throw new ConflictHttpException('All recorded work sessions must be closed before submitting the summary.');
            }
            $breaks = AttendanceBreakSession::query()->whereIn('attendance_session_id', $sessions->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get();
            if ($breaks->contains(fn (AttendanceBreakSession $break): bool => $break->ended_at_utc === null)) {
                throw new ConflictHttpException('All breaks must be closed before submitting the summary.');
            }

            $schedule = $this->scheduleContext->forDay($day);
            $durations = $this->calculator->calculateActivity(
                $sessions->map(fn (AttendanceSession $session): array => [
                    'started_at_utc' => $session->check_in_at_utc,
                    'ended_at_utc' => $session->check_out_at_utc,
                ])->all(),
                $breaks->map(fn (AttendanceBreakSession $break): array => [
                    'started_at_utc' => $break->started_at_utc,
                    'ended_at_utc' => $break->ended_at_utc,
                ])->all(),
                [], [],
                is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
                is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
                0,
            );
            $netLimit = intdiv((int) $durations['net_recorded_seconds'], 60);
            // Without a historical schedule, allocations remain employee-declared, never inferred as overtime.
            $regularLimit = intdiv((int) ($durations['regular_work_seconds'] ?? $durations['net_recorded_seconds']), 60);
            $afterHoursLimit = intdiv((int) ($durations['recorded_outside_schedule_seconds'] ?? $durations['net_recorded_seconds']), 60);
            if ($regularMinutes > $regularLimit || $afterHoursMinutes > $afterHoursLimit
                || $regularMinutes + $afterHoursMinutes > $netLimit) {
                throw ValidationException::withMessages(['work_summary' => 'Allocated minutes exceed recorded work in the applicable time window.']);
            }

            $summary = DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->lockForUpdate()->first();
            if ($summary === null) {
                $this->markPending($actor, $day);
                $summary = DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->lockForUpdate()->first();
            }
            if ($summary->status === 'submitted') {
                if ((int) $summary->regular_minutes === $regularMinutes && (int) $summary->after_hours_minutes === $afterHoursMinutes
                    && $summary->regular_work_summary === $regularText && $summary->after_hours_work_summary === $afterHoursText
                    && $summary->remarks === $remarks) {
                    return $this->payload($day, $summary);
                }
                throw new ConflictHttpException('This work summary was already submitted.');
            }

            $now = CarbonImmutable::now('UTC');
            DB::table('attendance_work_summaries')->where('id', $summary->id)->where('status', 'pending')->update([
                'status' => 'submitted',
                'submitted_by_user_id' => $actor->getKey(),
                'regular_work_summary' => $regularText,
                'regular_minutes' => $regularMinutes,
                'after_hours_work_summary' => $afterHoursText,
                'after_hours_minutes' => $afterHoursMinutes,
                'remarks' => $remarks,
                'submitted_at_utc' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'attendance.work_summary.submitted', 'attendance_work_summary', (int) $summary->id,
                ['status' => 'pending'], ['status' => 'submitted', 'attendance_day_id' => (int) $day->getKey()]);

            return $this->payload($day, DB::table('attendance_work_summaries')->where('id', $summary->id)->first());
        }, 3);
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw ValidationException::withMessages(['work_summary' => 'Work-summary text must be valid.']);
        }

        return trim($value) === '' ? null : trim($value);
    }

    private function validDescription(int $minutes, ?string $description): bool
    {
        return $minutes === 0 ? $description === null : $description !== null && mb_strlen($description) >= 3 && mb_strlen($description) <= 2000;
    }

    /** @return array<string, mixed> */
    private function payload(AttendanceDay $day, ?object $summary): array
    {
        return [
            'attendance_day_id' => (int) $day->getKey(),
            'employee_id' => (int) $day->employee_id,
            'work_date' => $day->work_date->toDateString(),
            'work_timezone' => $day->work_timezone,
            'status' => $summary?->status ?? 'not_ready',
            'pending_summary_exception' => $summary?->status === 'pending',
            'regular_work_summary' => $summary?->regular_work_summary,
            'regular_minutes' => (int) ($summary?->regular_minutes ?? 0),
            'after_hours_work_summary' => $summary?->after_hours_work_summary,
            'after_hours_minutes' => (int) ($summary?->after_hours_minutes ?? 0),
            'remarks' => $summary?->remarks,
            'submitted_at_utc' => $summary?->submitted_at_utc === null ? null : CarbonImmutable::parse($summary->submitted_at_utc, 'UTC')->toIso8601String(),
        ];
    }
}
