<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProjectFinanceAuthorization
{
    public function __construct(private readonly EmployeeScopedAuthorization $employees) {}

    public function has(User $actor, string $permission): bool
    {
        return $this->employees->hasPermission($actor, $permission);
    }

    public function canViewSalaryCosts(User $actor): bool
    {
        return $this->has($actor, 'finance.employee-costs.view');
    }

    public function visibleProjects(User $actor, string $permission = 'finance.project.view'): Builder
    {
        $query = Project::query();
        if (! $this->has($actor, $permission)) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->has($actor, 'finance.organization.view')) {
            return $query;
        }

        $employeeId = $this->employees->activeEmployeeId($actor);
        if ($employeeId === null) {
            return $query->whereRaw('1 = 0');
        }

        $now = CarbonImmutable::now('UTC');
        $teamIds = DB::table('team_members')
            ->where('employee_id', $employeeId)->where('status', 'active')
            ->where('effective_from', '<=', $now)
            ->where(fn ($membership) => $membership->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->select('team_id');

        return $query->where(function (Builder $scope) use ($employeeId, $teamIds, $now): void {
            $scope->where('project_manager_employee_id', $employeeId)
                ->orWhereExists(function ($membership) use ($employeeId, $teamIds, $now): void {
                    $membership->selectRaw('1')->from('project_members')
                        ->whereColumn('project_members.project_id', 'projects.id')
                        ->where('project_members.status', 'active')
                        ->where('project_members.effective_from_utc', '<=', $now)
                        ->where(fn ($period) => $period->whereNull('project_members.effective_to_utc')->orWhere('project_members.effective_to_utc', '>', $now))
                        ->where(function ($target) use ($employeeId, $teamIds): void {
                            $target->where('project_members.employee_id', $employeeId)
                                ->orWhereIn('project_members.team_id', $teamIds);
                        });
                });
        });
    }

    public function assertProject(User $actor, int $projectId, string $permission = 'finance.project.view'): Project
    {
        $project = $this->visibleProjects($actor, $permission)->whereKey($projectId)->first();
        abort_if($project === null, 404);

        return $project;
    }

    public function assertCanViewOrganization(User $actor): void
    {
        abort_unless($this->has($actor, 'finance.organization.view'), 403);
    }
}
