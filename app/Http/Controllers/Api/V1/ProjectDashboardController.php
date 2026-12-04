<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Projects\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectDashboardController extends Controller
{
    public function employee(Request $request, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($access->allowed($actor, 'projects.view.own'), 403);
        $employeeId = $access->employeeId($actor);
        abort_if($employeeId === null, 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $now = now('UTC');
        $memberships = DB::table('project_members as members')
            ->join('projects', 'projects.id', '=', 'members.project_id')
            ->where('members.employee_id', $employeeId)->whereIn('members.status', ['active', 'scheduled'])
            ->where('members.effective_from_utc', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('members.effective_to_utc')->orWhere('members.effective_to_utc', '>', $now))
            ->whereNotIn('projects.status', ['cancelled', 'archived'])
            ->select(['projects.id as project_id', 'projects.project_code', 'projects.name',
                'projects.project_manager_employee_id', 'projects.status', 'projects.ends_on',
                'members.id as membership_id', 'members.team_id', 'members.project_role',
                'members.effective_from_utc', 'members.effective_to_utc'])
            ->orderBy('projects.ends_on')->orderBy('projects.id')
            ->paginate((int) ($data['per_page'] ?? 20));
        $projectIds = collect($memberships->items())->pluck('project_id')->all();
        $tasks = $projectIds === [] ? collect() : DB::table('project_tasks')
            ->whereIn('project_id', $projectIds)->where('assigned_employee_id', $employeeId)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->select(['id', 'project_id', 'milestone_id', 'title', 'description', 'priority', 'status',
                'due_on', 'completion_percent'])->orderBy('due_on')->limit(100)->get()
            ->map(function ($task): object {
                $task->effective_status = $task->due_on !== null && $task->due_on < now()->toDateString()
                    && ! in_array($task->status, ['on_hold'], true) ? 'delayed' : $task->status;

                return $task;
            });
        $reportingManagerId = DB::table('reporting_relationships')
            ->where('employee_id', $employeeId)->where('relationship_type', 'primary')
            ->where('status', 'active')->where('effective_from', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->value('reports_to_employee_id');

        return response()->json(['data' => [
            'reporting_manager_employee_id' => $reportingManagerId,
            'projects' => $memberships->items(), 'pending_tasks' => $tasks,
        ], 'meta' => ['current_page' => $memberships->currentPage(),
            'per_page' => $memberships->perPage(), 'total' => $memberships->total()]]);
    }

    public function team(Request $request, ProjectAccess $access): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($access->allowed($actor, 'projects.dashboard.team'), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $employeeId = $access->employeeId($actor);
        $projects = $access->visible($actor)->select(['projects.id', 'projects.project_code', 'projects.name',
            'projects.status', 'projects.project_manager_employee_id', 'projects.ends_on',
            'projects.completion_percent'])->whereNotIn('projects.status', ['cancelled', 'archived'])
            ->orderBy('projects.id')->paginate((int) ($data['per_page'] ?? 20));
        $ids = collect($projects->items())->pluck('id')->all();
        $work = DB::table('project_tasks')->whereIn('project_id', $ids);
        if (! $access->allowed($actor, 'projects.view.all') && $employeeId !== null) {
            $work->where(function (Builder $q) use ($employeeId): void {
                $q->whereIn('project_id', DB::table('projects')->select('id')
                    ->where('project_manager_employee_id', $employeeId))
                    ->orWhereIn('assigned_team_id', DB::table('team_lead_assignments')
                        ->select('team_id')->where('employee_id', $employeeId)->where('status', 'active')
                        ->where('effective_from', '<=', now('UTC'))
                        ->where(fn (Builder $period) => $period->whereNull('effective_to')
                            ->orWhere('effective_to', '>', now('UTC'))));
            });
        }
        $pendingReviews = $ids === [] ? collect() : (clone $work)
            ->where('status', 'pending_review')
            ->select(['id', 'project_id', 'milestone_id', 'title', 'assigned_employee_id',
                'assigned_team_id', 'priority', 'due_on'])->orderBy('due_on')->orderBy('id')->limit(100)->get();
        // Milestone-linked tasks are the current schema's deliverable work items.
        $deliverables = $ids === [] ? collect() : (clone $work)
            ->whereNotNull('milestone_id')
            ->select(['id', 'project_id', 'milestone_id', 'title', 'status', 'due_on',
                'completion_percent'])->orderBy('due_on')->orderBy('id')->limit(100)->get();
        $workloads = $ids === [] ? collect() : $work->whereNotNull('assigned_employee_id')
            ->select('project_id', 'assigned_employee_id')
            ->selectRaw('COUNT(*) as total_tasks')
            ->selectRaw("SUM(CASE WHEN status = 'pending_review' THEN 1 ELSE 0 END) as pending_reviews")
            ->selectRaw("SUM(CASE WHEN status NOT IN ('completed','cancelled') THEN 1 ELSE 0 END) as pending_tasks")
            ->groupBy('project_id', 'assigned_employee_id')->orderBy('project_id')
            ->limit(500)->get();

        $allocations = DB::table('project_members')->whereIn('project_id', $ids)
            ->whereIn('status', ['active', 'scheduled'])->where('effective_from_utc', '<=', now('UTC'))
            ->where(fn (Builder $period) => $period->whereNull('effective_to_utc')
                ->orWhere('effective_to_utc', '>', now('UTC')));
        if (! $access->allowed($actor, 'projects.view.all') && $employeeId !== null) {
            $allocations->where(function (Builder $visible) use ($employeeId): void {
                $visible->whereIn('project_id', DB::table('projects')->select('id')
                    ->where('project_manager_employee_id', $employeeId))
                    ->orWhereIn('team_id', DB::table('team_lead_assignments')->select('team_id')
                        ->where('employee_id', $employeeId)->where('status', 'active')
                        ->where('effective_from', '<=', now('UTC'))
                        ->where(fn (Builder $period) => $period->whereNull('effective_to')
                            ->orWhere('effective_to', '>', now('UTC'))));
            });
        }
        $allocationSummary = $ids === [] ? collect() : $allocations
            ->select(['project_id', 'team_id'])->selectRaw('COUNT(*) as employee_count')
            ->groupBy('project_id', 'team_id')->orderBy('project_id')->limit(500)->get();

        $recentReassignments = DB::table('audit_logs as changes')
            ->join('project_tasks as tasks', 'tasks.id', '=', 'changes.entity_id')
            ->where('changes.entity_type', 'project_task')->where('changes.action', 'projects.task.reassigned')
            ->whereIn('tasks.project_id', $ids);
        if (! $access->allowed($actor, 'projects.view.all') && $employeeId !== null) {
            $recentReassignments->where(function (Builder $visible) use ($employeeId): void {
                $visible->whereIn('tasks.project_id', DB::table('projects')->select('id')
                    ->where('project_manager_employee_id', $employeeId))
                    ->orWhereIn('tasks.assigned_team_id', DB::table('team_lead_assignments')->select('team_id')
                        ->where('employee_id', $employeeId)->where('status', 'active')
                        ->where('effective_from', '<=', now('UTC'))
                        ->where(fn (Builder $period) => $period->whereNull('effective_to')
                            ->orWhere('effective_to', '>', now('UTC'))));
            });
        }
        $reassignments = $ids === [] ? collect() : $recentReassignments
            ->select(['changes.entity_id as task_id', 'tasks.project_id', 'changes.occurred_at_utc'])
            ->orderByDesc('changes.id')->limit(100)->get();

        return response()->json(['data' => ['projects' => $projects->items(), 'allocations' => $allocationSummary,
            'workloads' => $workloads, 'pending_reviews' => $pendingReviews,
            'deliverables' => $deliverables, 'recent_reassignments' => $reassignments],
            'meta' => ['current_page' => $projects->currentPage(), 'per_page' => $projects->perPage(),
                'total' => $projects->total()]]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
