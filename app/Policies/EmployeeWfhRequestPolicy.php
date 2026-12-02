<?php

namespace App\Policies;

use App\Models\EmployeeWfhRequest;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

class EmployeeWfhRequestPolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    public function viewOwnCollection(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'wfh.requests.manage-own')
            && $this->scope->activeEmployeeId($actor) !== null;
    }

    public function viewReportingCollection(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'wfh.requests.decide')
            && $this->scope->activeEmployeeId($actor) !== null;
    }

    public function view(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->owns($actor, $request)
            || $this->isDirectReportRequest($actor, $request);
    }

    public function submit(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'wfh.requests.manage-own')
            && $this->scope->activeEmployeeId($actor) !== null;
    }

    public function cancel(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->owns($actor, $request);
    }

    public function approve(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->isDirectReportRequest($actor, $request);
    }

    public function reject(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->isDirectReportRequest($actor, $request);
    }

    public function revoke(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->isDirectReportRequest($actor, $request);
    }

    private function owns(User $actor, EmployeeWfhRequest $request): bool
    {
        return (int) $request->requested_by_user_id === (int) $actor->getKey()
            && $this->scope->containsEmployee($actor, 'wfh.requests.manage-own', (int) $request->employee_id, ['self']);
    }

    private function isDirectReportRequest(User $actor, EmployeeWfhRequest $request): bool
    {
        $actorEmployeeId = $this->scope->activeEmployeeId($actor);

        return (int) $request->requested_by_user_id !== (int) $actor->getKey()
            && $actorEmployeeId !== null
            && $actorEmployeeId !== (int) $request->employee_id
            && $this->scope->containsEmployee($actor, 'wfh.requests.decide', (int) $request->employee_id, ['direct_reports']);
    }
}
