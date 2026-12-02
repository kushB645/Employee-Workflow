<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class BiometricAuthorizationService
{
    public function deviceQuery(User $actor, string $permissionPrefix): Builder
    {
        $actor = $this->activeActor($actor);
        $query = BiometricDevice::query()->with('office')->orderBy('office_id')->orderBy('code')->orderBy('id');
        if ($this->hasActivePermission($actor, $permissionPrefix.'.all')) {
            return $query;
        }

        $employee = $this->activeEmployeeFor($actor);
        $hasOfficeScope = $this->hasActivePermission($actor, $permissionPrefix.'.office');
        $hasDepartmentScope = $this->hasActivePermission($actor, $permissionPrefix.'.department');
        $hasTeamScope = $permissionPrefix !== 'biometric.devices.manage'
            && $this->hasActivePermission($actor, $permissionPrefix.'.team');
        if (! $hasOfficeScope && ! $hasDepartmentScope && ! $hasTeamScope) {
            throw new AuthorizationException('Biometric device access is outside the acting account scope.');
        }

        return $query->where(function (Builder $scope) use ($employee, $hasOfficeScope, $hasDepartmentScope, $hasTeamScope): void {
            $hasCondition = false;
            if ($hasOfficeScope) {
                $teamOffices = $this->activeTeamOfficeIds((int) $employee->id);
                if ($employee->office_id !== null) {
                    $scope->where('office_id', $employee->office_id);
                    $hasCondition = true;
                }
                if ($teamOffices !== null) {
                    $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                    $scope->{$method}('office_id', $teamOffices);
                    $hasCondition = true;
                }
            }

            if ($hasDepartmentScope) {
                $departmentOffices = $this->departmentOfficeIds((int) $employee->designation->department_id);
                $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                $scope->{$method}('office_id', $departmentOffices);
                $hasCondition = true;
            }

            if ($hasTeamScope) {
                $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                $scope->{$method}('office_id', $this->activeTeamOfficeIds((int) $employee->id));
                $hasCondition = true;
            }

            if (! $hasCondition) {
                $scope->whereRaw('1 = 0');
            }
        });
    }

    public function activeActor(User $actor): User
    {
        $current = User::query()->whereKey($actor->getKey())->sharedLock()->first();
        if ($current === null || $current->account_status !== 'active' || $current->trashed()) {
            throw new AuthorizationException('An active account is required.');
        }

        return $current;
    }

    public function assertOfficeScope(User $actor, string $permissionPrefix, Office $office): void
    {
        $actor = $this->activeActor($actor);
        if ($this->hasActivePermission($actor, $permissionPrefix.'.all')) {
            return;
        }

        $employee = $this->activeEmployeeFor($actor);

        if ($this->hasActivePermission($actor, $permissionPrefix.'.office') && $this->employeeBelongsToOffice($employee, $office->id)) {
            return;
        }

        if ($this->hasActivePermission($actor, $permissionPrefix.'.department')
            && $this->departmentOfficeIds((int) $employee->designation->department_id)->where('employees.office_id', $office->id)->exists()) {
            return;
        }

        if ($permissionPrefix !== 'biometric.devices.manage'
            && $this->hasActivePermission($actor, $permissionPrefix.'.team')
            && $this->hasActiveTeamAtOffice($employee->id, $office->id)) {
            return;
        }

        throw new AuthorizationException('The office is outside the acting account scope.');
    }

    public function assertDeviceScope(User $actor, string $permissionPrefix, BiometricDevice $device): void
    {
        $office = Office::query()->whereKey($device->office_id)->first();
        if ($office === null || $office->status !== 'active' || $office->trashed()) {
            throw new AuthorizationException('The device office is unavailable.');
        }

        $this->assertOfficeScope($actor, $permissionPrefix, $office);
    }

    public function assertEmployeeScope(User $actor, string $permissionPrefix, BiometricDevice $device, Employee $target): void
    {
        $actor = $this->activeActor($actor);
        if ($this->hasActivePermission($actor, $permissionPrefix.'.all')) {
            return;
        }

        $actorEmployee = $this->activeEmployeeFor($actor);
        $targetDepartmentId = (int) $target->designation->department_id;
        $actorDepartmentId = (int) $actorEmployee->designation->department_id;
        $targetIsAtDeviceOffice = (int) ($target->office_id ?? 0) === (int) $device->office_id;

        if ($this->hasActivePermission($actor, $permissionPrefix.'.office')
            && $targetIsAtDeviceOffice
            && $this->employeeBelongsToOffice($actorEmployee, (int) $device->office_id)) {
            return;
        }

        if ($this->hasActivePermission($actor, $permissionPrefix.'.department')
            && $targetIsAtDeviceOffice
            && $actorDepartmentId === $targetDepartmentId) {
            return;
        }

        if ($this->hasActivePermission($actor, $permissionPrefix.'.team')
            && $targetIsAtDeviceOffice
            && $this->shareActiveTeamAtOffice($actorEmployee->id, $target->id, (int) $device->office_id)) {
            return;
        }

        throw new AuthorizationException('The employee is outside the acting account scope.');
    }

    private function activeEmployeeFor(User $actor): Employee
    {
        $employee = Employee::query()->with('designation')->where('user_id', $actor->id)
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->first();

        if ($employee === null) {
            throw new AuthorizationException('The acting account is not linked to an active employee.');
        }

        return $employee;
    }

    private function employeeBelongsToOffice(Employee $employee, int $officeId): bool
    {
        return (int) ($employee->office_id ?? 0) === $officeId || $this->hasActiveTeamAtOffice($employee->id, $officeId);
    }

    private function hasActiveTeamAtOffice(int $employeeId, int $officeId): bool
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.status', 'active')
            ->where('team_members.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now))
            ->where('teams.office_id', $officeId)->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->exists();
    }

    private function activeTeamOfficeIds(int $employeeId): \Illuminate\Database\Query\Builder
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)->where('team_members.status', 'active')
            ->where('team_members.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now))
            ->whereNotNull('teams.office_id')->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->select('teams.office_id');
    }

    private function departmentOfficeIds(int $departmentId): \Illuminate\Database\Query\Builder
    {
        return DB::table('employees')
            ->join('designations', 'designations.id', '=', 'employees.designation_id')
            ->where('designations.department_id', $departmentId)
            ->where('employees.status', 'active')->whereNull('employees.archived_at')->whereNull('employees.employment_ended_at')
            ->whereNotNull('employees.office_id')
            ->select('employees.office_id');
    }

    private function shareActiveTeamAtOffice(int $actorEmployeeId, int $targetEmployeeId, int $officeId): bool
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_members as actor_memberships')
            ->join('team_members as target_memberships', 'target_memberships.team_id', '=', 'actor_memberships.team_id')
            ->join('teams', 'teams.id', '=', 'actor_memberships.team_id')
            ->where('actor_memberships.employee_id', $actorEmployeeId)
            ->where('target_memberships.employee_id', $targetEmployeeId)
            ->where('actor_memberships.status', 'active')->where('target_memberships.status', 'active')
            ->where('actor_memberships.effective_from', '<=', $now)->where('target_memberships.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('actor_memberships.effective_to')->orWhere('actor_memberships.effective_to', '>', $now))
            ->where(fn ($query) => $query->whereNull('target_memberships.effective_to')->orWhere('target_memberships.effective_to', '>', $now))
            ->where('teams.office_id', $officeId)->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->exists();
    }

    private function hasActivePermission(User $actor, string $permission): bool
    {
        return app(EmployeeScopedAuthorization::class)->hasPermission($actor, $permission);
    }
}
