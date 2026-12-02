<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\ReportingRelationship;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

class OrganizationChartService
{
    private const MAX_VISIBLE_EMPLOYEES = 5000;

    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    /** @return array{data: list<array{employee_id: int, reports_to_employee_id: int|null}>, meta: array<string, int|string>} */
    public function page(User $actor, int $perPage): array
    {
        Gate::forUser($actor)->authorize('viewOrganizationChart', Employee::class);

        if ($this->scope->hasPermission($actor, 'organization.chart.view')) {
            $permission = 'organization.chart.view';
            $scopes = ['organization'];
            $scopeName = 'organization';
        } else {
            $permission = 'employees.chart.view';
            $scopes = ['self', 'direct_reports', 'indirect_reports'];
            $scopeName = 'reporting_line';
        }

        $employees = $this->scope->employees($actor, $permission, $scopes)
            ->select('employees.id')
            ->orderBy('employees.id');
        $total = (clone $employees)->count();

        if ($total > self::MAX_VISIBLE_EMPLOYEES) {
            abort(413, 'The organization chart exceeds the configured safe result limit.');
        }

        $page = $employees->paginate($perPage);
        $employeeIds = array_map('intval', $page->getCollection()->modelKeys());
        $visibleIds = (clone $employees)->pluck('employees.id')->map(static fn ($id): int => (int) $id)->all();
        $now = CarbonImmutable::now('UTC');

        $relationships = $employeeIds === []
            ? collect()
            : ReportingRelationship::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereIn('reports_to_employee_id', $visibleIds)
                ->where('relationship_type', 'primary')
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from', '<=', $now)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
                ->orderBy('employee_id')
                ->get(['employee_id', 'reports_to_employee_id']);

        $parentByEmployee = $relationships->mapWithKeys(static fn (ReportingRelationship $relationship): array => [
            (int) $relationship->employee_id => (int) $relationship->reports_to_employee_id,
        ]);
        $data = collect($employeeIds)->map(static fn (int $employeeId): array => [
            'employee_id' => $employeeId,
            'reports_to_employee_id' => $parentByEmployee->get($employeeId),
        ])->all();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $total,
                'scope' => $scopeName,
            ],
        ];
    }
}
