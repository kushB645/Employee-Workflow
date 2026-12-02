<?php

namespace App\Services\Attendance;

use Illuminate\Support\Facades\DB;

/**
 * Read-only integration seam for Developer 2's TCR module.
 *
 * The module contract is: latest employee/work-date report with status
 * submitted|pending|missing and its report id. This adapter never changes TCR.
 */
class TcrAttendanceEvidenceReader
{
    /** @return array{status: 'submitted'|'pending'|'missing', report_id: int|null} */
    public function forEmployeeOnWorkDate(int $employeeId, string $workDate): array
    {
        $report = DB::table('daily_tcr_reports')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first(['id', 'status']);

        if ($report === null) {
            return ['status' => 'missing', 'report_id' => null];
        }

        return [
            'status' => in_array($report->status, ['submitted', 'approved', 'locked'], true) ? 'submitted' : 'pending',
            'report_id' => (int) $report->id,
        ];
    }
}
