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

    public function ownSession(Request $request, string $session, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        return response()->json(['data' => $summaries->ownSession($this->actor($request), (int) $session)]);
    }

    public function saveSession(Request $request, string $session, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'completed_work' => ['nullable', 'string', 'max:2000'],
            'pending_work' => ['nullable', 'string', 'max:2000'],
            'progress_outcome' => ['nullable', 'string', 'max:2000'],
            'challenges' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'regular_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'after_hours_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'employee_id' => ['prohibited'],
            'attendance_day_id' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $summaries->saveOwnSession($this->actor($request), (int) $session, $data, false)]);
    }

    public function submitSession(Request $request, string $session, AttendanceWorkSummaryService $summaries): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'completed_work' => ['required', 'string', 'min:3', 'max:2000'],
            'pending_work' => ['nullable', 'string', 'max:2000'],
            'progress_outcome' => ['nullable', 'string', 'max:2000'],
            'challenges' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'regular_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'after_hours_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'employee_id' => ['prohibited'],
            'attendance_day_id' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at_utc' => ['prohibited'],
        ]);

        return response()->json(['data' => $summaries->saveOwnSession($this->actor($request), (int) $session, $data, true)]);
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
