<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

class EmployeePolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    /**
     * Callers provide the existing operation permission and expressly allowed scopes.
     * This policy deliberately defines no new business permission or role-based bypass.
     *
     * @param  list<string>  $scopes
     */
    public function view(User $actor, Employee $employee, string $permission, array $scopes = ['self']): bool
    {
        return $this->scope->containsEmployee($actor, $permission, (int) $employee->getKey(), $scopes);
    }

    public function viewOrganizationChart(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'organization.chart.view')
            || $this->scope->hasPermission($actor, 'employees.chart.view');
    }
}
