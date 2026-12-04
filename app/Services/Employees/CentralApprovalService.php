<?php

namespace App\Services\Employees;

use App\Models\AttendanceCorrectionRequest;
use App\Models\EmployeeWfhRequest;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\OfficialDutyService;
use App\Services\Attendance\OvertimeRequestService;
use App\Services\Projects\ProjectFinanceAuthorization;
use App\Services\Projects\ProjectFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CentralApprovalService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeWfhRequestService $wfh,
        private readonly OvertimeRequestService $overtime,
        private readonly AttendanceCorrectionService $corrections,
        private readonly ProjectFinanceAuthorization $financeAuthorization,
        private readonly ProjectFinanceService $finance,
        private readonly OfficialDutyService $officialDuty,
    ) {}

    /** @param array<string, mixed> $filters */
    public function queue(User $actor, array $filters): array
    {
        $query = $this->scopedQuery($actor);
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['from'])) {
            $query->where('submitted_at_utc', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('submitted_at_utc', '<', CarbonImmutable::parse($filters['to'], 'UTC')->addDay()->format('Y-m-d').' 00:00:00');
        }

        $page = $query->orderByDesc('submitted_at_utc')->orderByDesc('request_id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ['data' => collect($page->items())->map(fn (object $row): array => $this->payload($row))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    public function counts(User $actor): array
    {
        $rows = $this->scopedQuery($actor)->where('status', 'pending')
            ->select('category')->selectRaw('COUNT(*) AS total')->groupBy('category')->get();

        return ['total' => (int) $rows->sum('total'), 'by_category' => $rows->pluck('total', 'category')->map(fn ($count) => (int) $count)->all()];
    }

    public function detail(User $actor, string $category, int $id): array
    {
        $row = $this->scopedQuery($actor)->where('category', $category)->where('request_id', $id)->first();
        abort_if($row === null, 404);

        $detail = $this->payload($row);
        if ($category !== 'attendance_correction') {
            $type = match ($category) {
                'wfh' => 'employee_wfh',
                'official_duty' => 'official_duty',
                'overtime' => 'overtime_request',
                'finance_expense' => 'project_expense',
                'finance_invoice' => 'project_invoice',
                'finance_revenue' => 'project_revenue',
                default => abort(404),
            };
            $approval = DB::table('approval_records')->where('request_type', $type)
                ->where('request_id', $id)->orderByDesc('step_number')->first();
            $detail['stage'] = $approval?->step_number === null ? null : (int) $approval->step_number;
            $detail['assigned_to_user_id'] = $approval?->assigned_to_user_id === null ? null : (int) $approval->assigned_to_user_id;
            $detail['history'] = DB::table('approval_records as approvals')
                ->join('approval_record_history as history', 'history.approval_record_id', '=', 'approvals.id')
                ->where('approvals.request_type', $type)->where('approvals.request_id', $id)
                ->orderBy('approvals.step_number')->orderBy('history.event_number')
                ->get(['approvals.step_number', 'history.event_type', 'history.to_decision', 'history.reason', 'history.occurred_at_utc'])
                ->all();
        } else {
            $detail['stage'] = 1;
            $detail['assigned_to_user_id'] = null;
            $detail['history'] = DB::table('audit_logs')->where('entity_type', 'attendance_correction_request')
                ->where('entity_id', $id)->where('action', 'like', 'attendance.correction.%')
                ->orderBy('occurred_at_utc')->get(['action', 'occurred_at_utc'])->all();
        }

        $detail['request'] = match ($category) {
            'wfh' => EmployeeWfhRequest::query()->whereKey($id)->firstOrFail()
                ->only(['period_type', 'starts_at_utc', 'ends_at_utc', 'work_timezone', 'reason', 'decision_reason']),
            'official_duty' => $this->officialDutyRequestDetail($id),
            'overtime' => OvertimeRequest::query()->whereKey($id)->firstOrFail()
                ->only(['work_date', 'requested_minutes', 'eligible_minutes', 'approved_minutes', 'reason']),
            'attendance_correction' => AttendanceCorrectionRequest::query()->whereKey($id)->firstOrFail()
                ->only(['attendance_day_id', 'attendance_session_id', 'boundary', 'action', 'original_at_utc', 'proposed_at_utc', 'reason', 'resolution_note']),
            'finance_expense' => DB::table('project_expenses')->where('id', $id)->first([
                'project_id', 'expense_category_id', 'vendor_id', 'description', 'vendor_invoice_number', 'expense_date', 'amount', 'currency', 'approval_status',
            ]),
            'finance_invoice' => DB::table('project_invoices')->where('id', $id)->first([
                'project_id', 'invoice_number', 'issued_on', 'due_on', 'amount_before_tax', 'tax_amount', 'currency', 'status',
            ]),
            'finance_revenue' => DB::table('project_revenue_records')->where('id', $id)->first([
                'project_id', 'revenue_type', 'financial_bucket', 'amount_direction', 'amount', 'currency', 'recognized_on', 'reference', 'description', 'status', 'reverses_revenue_record_id',
            ]),
        };
        if ($category === 'official_duty') {
            $detail['audit_history'] = DB::table('audit_logs')->where('entity_type', 'official_duty_request')
                ->where('entity_id', $id)->orderBy('occurred_at_utc')
                ->get(['action', 'before_state', 'after_state', 'occurred_at_utc'])->all();
        }

        return $detail;
    }

    private function officialDutyRequestDetail(int $id): array
    {
        $request = DB::table('official_duty_requests')->where('id', $id)->first([
            'id', 'employee_id', 'period_type', 'duty_date', 'work_timezone', 'purpose', 'work_description',
            'supporting_document_id', 'origin', 'field_access_approved', 'status', 'decision_reason',
        ]);
        abort_if($request === null, 404);

        $requestData = (array) $request;
        $requestData['intervals'] = DB::table('official_duty_intervals')
            ->where('official_duty_request_id', $id)->where('employee_id', $request->employee_id)
            ->orderBy('starts_at_utc')->get([
                'id', 'starts_at_utc', 'ends_at_utc', 'visit_location', 'work_description',
            ])->map(static fn (object $interval): array => (array) $interval)->all();

        return $requestData;
    }

    public function decide(User $actor, string $category, int $id, string $decision, ?string $reason, ?int $approvedMinutes, bool $fieldAccess = false): array
    {
        abort_unless($this->scopedQuery($actor)->where('category', $category)->where('request_id', $id)
            ->where('status', 'pending')->exists(), 404);

        if ($decision === 'rejected' && trim((string) $reason) === '') {
            throw new ConflictHttpException('A rejection reason is required.');
        }

        match ($category) {
            'wfh' => $decision === 'approved'
                ? $this->wfh->approve($actor, $id, $reason)
                : $this->wfh->reject($actor, $id, (string) $reason),
            'official_duty' => $this->officialDuty->decide($actor, $id, $decision, $reason, $fieldAccess),
            'overtime' => $this->overtime->decide($actor, $id, $decision, $approvedMinutes, $reason),
            'attendance_correction' => $this->corrections->review($actor, $id, $decision, $reason),
            'finance_expense', 'finance_invoice', 'finance_revenue' => $this->finance->decideApproval($actor, $category, $id, $decision, (string) $reason),
            default => abort(404),
        };

        return $this->detail($actor, $category, $id);
    }

    private function scopedQuery(User $actor): Builder
    {
        abort_unless($actor->account_status === 'active' && ! $actor->trashed(), 403);
        $queries = [];
        if ($this->scope->hasPermission($actor, 'wfh.requests.decide')) {
            $employees = $this->scope->employees($actor, 'wfh.requests.decide', ['direct_reports'])->select('employees.id');
            $queries[] = DB::table('employee_wfh_requests')->whereIn('employee_id', $employees)
                ->where('requested_by_user_id', '!=', $actor->getKey())
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('approval_records')
                    ->where('request_type', 'employee_wfh')->whereColumn('request_id', 'employee_wfh_requests.id')
                    ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey())))
                ->selectRaw("'wfh' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, status, requested_at_utc AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'official-duty.requests.decide')) {
            $employees = $this->officialDuty->reviewableEmployees($actor)->select('employees.id');
            $queries[] = DB::table('official_duty_requests as duty')->whereIn('duty.employee_id', $employees)
                ->where('duty.requested_by_user_id', '!=', $actor->getKey())
                ->where('duty.employee_user_id', '!=', $actor->getKey())
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('approval_records')
                    ->where('request_type', 'official_duty')->whereColumn('request_id', 'duty.id')
                    ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey())))
                ->selectRaw("'official_duty' AS category, duty.id AS request_id, duty.employee_id, NULL AS project_id, duty.requested_by_user_id, duty.status, duty.requested_at_utc AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'overtime.requests.review.direct') || $this->scope->hasPermission($actor, 'overtime.requests.review.team')) {
            $direct = $this->scope->employees($actor, 'overtime.requests.review.direct', ['direct_reports'])->select('employees.id');
            $team = $this->scope->employees($actor, 'overtime.requests.review.team', ['shared_teams'])->select('employees.id');
            $queries[] = DB::table('overtime_requests')->where('requested_by_user_id', '!=', $actor->getKey())
                ->where(fn (Builder $query) => $query->whereIn('employee_id', $direct)->orWhereIn('employee_id', $team))
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('approval_records')
                    ->where('request_type', 'overtime_request')->whereColumn('request_id', 'overtime_requests.id')
                    ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey())))
                ->selectRaw("'overtime' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, CASE WHEN status = 'submitted' THEN 'pending' ELSE status END AS status, created_at AS submitted_at_utc");
        }
        if ($this->hasCorrectionPermission($actor)) {
            $employees = $this->attendance->reviewableEmployees($actor)->select('employees.id');
            $queries[] = DB::table('attendance_correction_requests')->whereIn('employee_id', $employees)
                ->where('requested_by_user_id', '!=', $actor->getKey())
                ->selectRaw("'attendance_correction' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, status, created_at AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'finance.approvals.review')) {
            $projects = $this->financeAuthorization->visibleProjects($actor, 'finance.approvals.review')->select('projects.id');
            $canReviewShared = $this->scope->hasPermission($actor, 'finance.organization.manage');
            $financialQueue = function (string $table, string $requestType, string $category, string $requesterColumn, string $statusColumn, string $status) use ($actor, $projects, $canReviewShared): Builder {
                return DB::table($table.' as source')->where('source.'.$statusColumn, $status)
                    ->where('source.'.$requesterColumn, '!=', $actor->getKey())
                    ->where(function (Builder $scope) use ($projects, $canReviewShared): void {
                        $scope->whereIn('source.project_id', $projects);
                        if ($canReviewShared) {
                            $scope->orWhereNull('source.project_id');
                        }
                    })
                    ->whereExists(fn (Builder $approval) => $approval->selectRaw('1')->from('approval_records')
                        ->where('approval_records.request_type', $requestType)
                        ->whereColumn('approval_records.request_id', 'source.id')
                        ->where('approval_records.decision', 'pending')
                        ->where(fn (Builder $assigned) => $assigned->whereNull('approval_records.assigned_to_user_id')
                            ->orWhere('approval_records.assigned_to_user_id', $actor->getKey())))
                    ->selectRaw("'{$category}' AS category, source.id AS request_id, NULL AS employee_id, source.project_id, source.{$requesterColumn} AS requested_by_user_id, 'pending' AS status, source.created_at AS submitted_at_utc");
            };
            $queries[] = $financialQueue('project_expenses', 'project_expense', 'finance_expense', 'requested_by_user_id', 'approval_status', 'pending');
            $queries[] = $financialQueue('project_invoices', 'project_invoice', 'finance_invoice', 'created_by_user_id', 'status', 'pending_approval');
            $queries[] = $financialQueue('project_revenue_records', 'project_revenue', 'finance_revenue', 'recorded_by_user_id', 'status', 'pending');
        }
        abort_if($queries === [], 403);

        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return DB::query()->fromSub($union, 'approvals');
    }

    private function hasCorrectionPermission(User $actor): bool
    {
        foreach (['all', 'department', 'team'] as $scope) {
            if ($this->scope->hasPermission($actor, 'attendance.corrections.review.'.$scope)) {
                return true;
            }
        }

        return false;
    }

    private function payload(object $row): array
    {
        return ['category' => $row->category, 'request_id' => (int) $row->request_id,
            'employee_id' => $row->employee_id === null ? null : (int) $row->employee_id,
            'project_id' => $row->project_id === null ? null : (int) $row->project_id,
            'status' => $row->status, 'submitted_at_utc' => $row->submitted_at_utc];
    }
}
