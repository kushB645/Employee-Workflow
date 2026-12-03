<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AttendanceWorkSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceWorkSummaryController extends Controller
{
    public function own(Request $request, string $date, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $this->validateDate($date);

        return response()->json(['data' => $summaries->own($this->actor($request), $date)]);
    }

    public function employee(Request $request, string $employee, string $date, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $this->validateDate($date);

        return response()->json(['data' => $summaries->forEmployee($this->actor($request), (int) $employee, $date)]);
    }

    public function submit(Request $request, string $date, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $this->validateDate($date);
        $data = $request->validate([
            'regular_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'after_hours_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'regular_work_summary' => ['nullable', 'string', 'max:2000'],
            'after_hours_work_summary' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'employee_id' => ['prohibited'],
            'project_id' => ['prohibited'],
            'project_task_id' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $summaries->submitOwn($this->actor($request), $date, $data)]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function validateDate(string $date): void
    {
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
    }
}
