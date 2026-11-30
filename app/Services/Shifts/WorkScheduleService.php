<?php

namespace App\Services\Shifts;

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Shift;
use App\Models\User;
use App\Models\WeeklyWorkSchedule;
use App\Models\WeeklyWorkScheduleDay;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WorkScheduleService
{
    public function createShift(User $actor, array $attributes): Shift
    {
        return DB::transaction(function () use ($actor, $attributes): Shift {
            $currentActor = $this->lockedActor($actor);
            $this->assertGlobalSchedulePermission($currentActor);

            $data = Validator::make($attributes, [
                'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9_-]+\z/'],
                'version' => ['required', 'integer', 'min:1', 'max:65535'],
                'name' => ['required', 'string', 'max:120'],
                'start_time' => ['required', 'date_format:H:i'],
                'end_time' => ['required', 'date_format:H:i'],
                'break_duration_minutes' => ['required', 'integer', 'min:0', 'max:1439'],
                'arrival_grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
                'departure_grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            ])->validate();

            try {
                ShiftTiming::paidMinutes($data['start_time'], $data['end_time'], (int) $data['break_duration_minutes']);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['timing' => $exception->getMessage()]);
            }

            try {
                return Shift::query()->create($data);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['shift' => 'Shift code and version must be unique and timing values valid.']);
            }
        }, 3);
    }

    public function publishShift(User $actor, int $shiftId): Shift
    {
        return DB::transaction(function () use ($actor, $shiftId): Shift {
            $currentActor = $this->lockedActor($actor);
            $this->assertGlobalSchedulePermission($currentActor);
            $shift = Shift::query()->whereKey($shiftId)->lockForUpdate()->firstOrFail();

            if ($shift->status !== 'draft') {
                throw ValidationException::withMessages(['shift' => 'Only draft shifts can be published.']);
            }

            try {
                ShiftTiming::paidMinutes($shift->start_time, $shift->end_time, $shift->break_duration_minutes);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['timing' => $exception->getMessage()]);
            }

            $shift->status = 'published';
            $shift->published_at = CarbonImmutable::now('UTC');
            $shift->save();

            return $shift->refresh();
        }, 3);
    }

    public function archiveShift(User $actor, int $shiftId): Shift
    {
        return DB::transaction(function () use ($actor, $shiftId): Shift {
            $this->assertGlobalSchedulePermission($this->lockedActor($actor));
            $shift = Shift::query()->whereKey($shiftId)->lockForUpdate()->firstOrFail();
            if ($shift->status === 'archived') {
                return $shift;
            }

            $shift->status = 'archived';
            $shift->archived_at = CarbonImmutable::now('UTC');
            $shift->save();

            return $shift->refresh();
        }, 3);
    }

    public function createSchedule(User $actor, array $attributes): WeeklyWorkSchedule
    {
        $data = Validator::make($attributes, [
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'version' => ['required', 'integer', 'min:1', 'max:65535'],
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', 'max:64'],
        ])->validate();

        if (! in_array($data['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['timezone' => 'Timezone must be a recognized IANA timezone.']);
        }

        return DB::transaction(function () use ($actor, $data): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            if (isset($data['team_id'])) {
                $team = DB::table('teams')->where('id', $data['team_id'])->where('status', 'active')->whereNull('deleted_at')->first();
                if ($team === null || (int) ($data['department_id'] ?? 0) !== (int) $team->department_id) {
                    throw ValidationException::withMessages(['team_id' => 'Team and department scope must match an active team.']);
                }
            }
            $this->assertScheduleScope($currentActor, isset($data['department_id']) ? (int) $data['department_id'] : null, isset($data['team_id']) ? (int) $data['team_id'] : null);
            try {
                return WeeklyWorkSchedule::query()->create($data);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['schedule' => 'Schedule code and version must be unique.']);
            }
        }, 3);
    }

    public function setDay(User $actor, int $scheduleId, int $dayOfWeek, bool $isWeeklyOff, ?int $shiftId): WeeklyWorkScheduleDay
    {
        if ($dayOfWeek < 0 || $dayOfWeek > 6 || $isWeeklyOff === ($shiftId !== null)) {
            throw ValidationException::withMessages(['schedule_day' => 'Choose one valid weekday and either a weekly off or one shift.']);
        }

        return DB::transaction(function () use ($actor, $scheduleId, $dayOfWeek, $isWeeklyOff, $shiftId): WeeklyWorkScheduleDay {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);

            if ($schedule->status !== 'draft') {
                throw ValidationException::withMessages(['schedule' => 'Published schedule versions are immutable. Create a new version to change the week.']);
            }

            if ($shiftId !== null && ! Shift::query()->whereKey($shiftId)->where('status', 'published')->exists()) {
                throw ValidationException::withMessages(['shift' => 'A workday must reference a published shift.']);
            }

            return WeeklyWorkScheduleDay::query()->updateOrCreate(
                ['weekly_work_schedule_id' => $schedule->id, 'day_of_week' => $dayOfWeek],
                ['is_weekly_off' => $isWeeklyOff, 'shift_id' => $shiftId],
            );
        }, 3);
    }

    public function publishSchedule(User $actor, int $scheduleId): WeeklyWorkSchedule
    {
        return DB::transaction(function () use ($actor, $scheduleId): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);
            $days = $schedule->days()->with('shift')->orderBy('day_of_week')->get();

            if ($schedule->status !== 'draft' || $days->count() !== 7 || $days->pluck('day_of_week')->all() !== range(0, 6)) {
                throw ValidationException::withMessages(['schedule' => 'A draft schedule needs exactly one entry for each weekday before publishing.']);
            }

            foreach ($days as $day) {
                if ($day->is_weekly_off !== ($day->shift_id === null)
                    || ($day->shift_id !== null && $day->shift?->status !== 'published')) {
                    throw ValidationException::withMessages(['schedule' => 'Schedule days must use weekly offs or published shifts.']);
                }
            }

            $schedule->status = 'published';
            $schedule->published_at = CarbonImmutable::now('UTC');
            $schedule->save();

            return $schedule->refresh();
        }, 3);
    }

    public function archiveSchedule(User $actor, int $scheduleId): WeeklyWorkSchedule
    {
        return DB::transaction(function () use ($actor, $scheduleId): WeeklyWorkSchedule {
            $currentActor = $this->lockedActor($actor);
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            $this->assertScheduleScope($currentActor, $schedule->department_id, $schedule->team_id);
            if ($schedule->status === 'archived') {
                return $schedule;
            }

            $schedule->status = 'archived';
            $schedule->archived_at = CarbonImmutable::now('UTC');
            $schedule->save();

            return $schedule->refresh();
        }, 3);
    }

    public function assignEmployee(User $actor, int $employeeId, int $scheduleId, string $effectiveFrom, ?string $effectiveTo = null): EmployeeShiftAssignment
    {
        Validator::make(['from' => $effectiveFrom, 'to' => $effectiveTo], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();

        return DB::transaction(function () use ($actor, $employeeId, $scheduleId, $effectiveFrom, $effectiveTo): EmployeeShiftAssignment {
            $currentActor = $this->lockedActor($actor);
            $employee = Employee::query()->with('designation')->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $schedule = WeeklyWorkSchedule::query()->whereKey($scheduleId)->sharedLock()->firstOrFail();
            $this->assertEmployeeScope($currentActor, $employee, $schedule->team_id);

            if ($employee->status !== 'active' || $employee->archived_at !== null || $employee->employment_ended_at !== null) {
                throw ValidationException::withMessages(['employee' => 'Shift assignments require an active, unarchived employee.']);
            }
            if ($schedule->status !== 'published' || ($schedule->department_id !== null && $schedule->department_id !== $employee->designation->department_id)) {
                throw ValidationException::withMessages(['schedule' => 'The published schedule is not available to this employee.']);
            }

            $start = CarbonImmutable::createFromFormat('!Y-m-d', $effectiveFrom, $schedule->timezone);
            $end = $effectiveTo === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $effectiveTo, $schedule->timezone);
            if ($start->lessThan($employee->employment_started_at)) {
                throw ValidationException::withMessages(['effective_from' => 'Assignment cannot precede employment.']);
            }
            if ($schedule->team_id !== null && ! $this->isTeamMemberForPeriod($employee->id, $schedule->team_id, $start, $end)) {
                throw new AuthorizationException('Employee is outside this team schedule scope for the assignment dates.');
            }

            $overlap = EmployeeShiftAssignment::query()->where('employee_id', $employee->id)
                ->where('status', '!=', 'cancelled')
                ->where(function ($query) use ($effectiveTo): void {
                    if ($effectiveTo !== null) {
                        $query->where('effective_from', '<=', $effectiveTo);
                    }
                })
                ->where(function ($query) use ($effectiveFrom): void {
                    $query->whereNull('effective_to')->orWhere('effective_to', '>=', $effectiveFrom);
                })->exists();

            if ($overlap) {
                throw ValidationException::withMessages(['assignment' => 'The employee already has an overlapping shift schedule assignment.']);
            }

            $localToday = CarbonImmutable::now($schedule->timezone)->toDateString();
            $status = $effectiveFrom > $localToday ? 'scheduled' : 'active';

            try {
                $assignment = new EmployeeShiftAssignment([
                    'employee_id' => $employee->id,
                    'weekly_work_schedule_id' => $schedule->id,
                    'assigned_by_user_id' => $currentActor->id,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                ]);
                $assignment->status = $status;
                $assignment->save();

                return $assignment;
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['assignment' => 'The shift assignment conflicts with an existing record.']);
            }
        }, 3);
    }

    public function cancelScheduledAssignment(User $actor, int $assignmentId): EmployeeShiftAssignment
    {
        return DB::transaction(function () use ($actor, $assignmentId): EmployeeShiftAssignment {
            $currentActor = $this->lockedActor($actor);
            $identity = EmployeeShiftAssignment::query()->whereKey($assignmentId)->firstOrFail();
            $employee = Employee::query()->with('designation')->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $this->assertEmployeeScope($currentActor, $employee);
            $assignment = EmployeeShiftAssignment::query()->whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            if ($assignment->status !== 'scheduled') {
                throw ValidationException::withMessages(['assignment' => 'Only a scheduled assignment can be cancelled.']);
            }

            $assignment->status = 'cancelled';
            $assignment->save();

            return $assignment->refresh();
        }, 3);
    }

    private function lockedActor(User $actor): User
    {
        $current = User::query()->whereKey($actor->id)->sharedLock()->first();
        $this->assertActiveActor($current);

        return $current;
    }

    private function assertActiveActor(?User $actor): void
    {
        if ($actor === null || $actor->account_status !== 'active' || $actor->trashed()) {
            throw new AuthorizationException('An active account is required.');
        }
    }

    private function assertGlobalSchedulePermission(User $actor): void
    {
        $this->assertActiveActor($actor);
        if (! $actor->can('schedules.manage.all')) {
            throw new AuthorizationException('Global schedule permission is required.');
        }
    }

    private function assertScheduleScope(User $actor, ?int $departmentId, ?int $teamId): void
    {
        $this->assertActiveActor($actor);
        if ($actor->can('schedules.manage.all')) {
            return;
        }

        $actorEmployee = Employee::query()->with('designation')->where('user_id', $actor->id)
            ->where('status', 'active')->whereNull('archived_at')->first();
        if ($actorEmployee === null || $departmentId === null) {
            throw new AuthorizationException('Schedule configuration is outside the account scope.');
        }

        if ($actor->can('schedules.manage.department') && $actorEmployee->designation->department_id === $departmentId) {
            return;
        }
        if ($actor->can('schedules.manage.team') && $teamId !== null && $this->isActiveTeamMember($actorEmployee->id, $teamId)) {
            return;
        }

        throw new AuthorizationException('Schedule configuration is outside the account scope.');
    }

    private function assertEmployeeScope(User $actor, Employee $employee, ?int $requiredTeamId = null): void
    {
        $this->assertActiveActor($actor);
        if ($actor->can('schedules.manage.all')) {
            return;
        }

        $actorEmployee = Employee::query()->with('designation')->where('user_id', $actor->id)
            ->where('status', 'active')->whereNull('archived_at')->first();
        if ($actorEmployee === null) {
            throw new AuthorizationException('The acting account is not linked to an active employee.');
        }

        if ($actor->can('schedules.manage.department')
            && $actorEmployee->designation->department_id === $employee->designation->department_id) {
            return;
        }
        if ($actor->can('schedules.manage.team') && ($requiredTeamId === null
            ? $this->shareActiveTeam($actorEmployee->id, $employee->id)
            : $this->isActiveTeamMember($actorEmployee->id, $requiredTeamId))) {
            return;
        }

        throw new AuthorizationException('The employee is outside the acting account scope.');
    }

    private function isActiveTeamMember(int $employeeId, int $teamId): bool
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.team_id', $teamId)
            ->where('team_members.status', 'active')->where('team_members.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')->exists();
    }

    private function isTeamMemberForPeriod(int $employeeId, int $teamId, CarbonImmutable $from, ?CarbonImmutable $to): bool
    {
        $query = DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.team_id', $teamId)
            ->whereIn('team_members.status', ['active', 'scheduled'])
            ->where('team_members.effective_from', '<=', $from)
            ->where('teams.status', 'active')->whereNull('teams.deleted_at');

        if ($to === null) {
            $query->whereNull('team_members.effective_to');
        } else {
            $query->where(fn ($condition) => $condition->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>=', $to));
        }

        return $query->exists();
    }

    private function shareActiveTeam(int $firstEmployeeId, int $secondEmployeeId): bool
    {
        return DB::table('team_members as actor_memberships')
            ->join('team_members as target_memberships', 'target_memberships.team_id', '=', 'actor_memberships.team_id')
            ->join('teams', 'teams.id', '=', 'actor_memberships.team_id')
            ->where('actor_memberships.employee_id', $firstEmployeeId)
            ->where('target_memberships.employee_id', $secondEmployeeId)
            ->where('actor_memberships.status', 'active')->where('target_memberships.status', 'active')
            ->where('actor_memberships.effective_from', '<=', CarbonImmutable::now('UTC'))
            ->where('target_memberships.effective_from', '<=', CarbonImmutable::now('UTC'))
            ->where(function ($query): void {
                $now = CarbonImmutable::now('UTC');
                $query->whereNull('actor_memberships.effective_to')->orWhere('actor_memberships.effective_to', '>', $now);
            })
            ->where(function ($query): void {
                $now = CarbonImmutable::now('UTC');
                $query->whereNull('target_memberships.effective_to')->orWhere('target_memberships.effective_to', '>', $now);
            })
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->exists();
    }
}
