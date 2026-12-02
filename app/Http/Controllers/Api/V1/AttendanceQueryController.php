<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\User;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceQueryController extends Controller
{
    public function ownHistory(Request $request, AttendanceAuthorization $authorization, AttendanceQueryService $queries): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = $authorization->ownEmployee($actor, 'attendance.history.view-own');

        return $this->historyResponse($queries, $actor, (int) $employee->getKey(), $request);
    }

    public function history(Request $request, string $employee, AttendanceQueryService $queries): JsonResponse
    {
        return $this->historyResponse($queries, $this->actor($request), (int) $employee, $request);
    }

    public function ownSummary(Request $request, AttendanceAuthorization $authorization, AttendanceQueryService $queries): JsonResponse
    {
        $actor = $this->actor($request);
        $employee = $authorization->ownEmployee($actor, 'attendance.history.view-own');
        $data = $request->validate(['work_date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $queries->summary($actor, (int) $employee->getKey(), $data['work_date'])]);
    }

    public function summary(Request $request, string $employee, AttendanceQueryService $queries): JsonResponse
    {
        $data = $request->validate(['work_date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $queries->summary($this->actor($request), (int) $employee, $data['work_date'])]);
    }

    public function export(Request $request, string $employee, AttendanceQueryService $queries): StreamedResponse
    {
        $actor = $this->actor($request);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        abort_if((new \DateTimeImmutable($filters['from']))->diff(new \DateTimeImmutable($filters['to']))->days > 366, 422, 'The requested export range is too large.');
        $queries->exportableEmployee($actor, (int) $employee);
        $days = $queries->historyQuery($actor, (int) $employee, $filters['from'], $filters['to'])
            ->withCount('sessions')
            ->orderBy('id');

        return response()->streamDownload(function () use ($days): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['employee_id', 'work_date', 'day_status', 'session_count']);
            $days->chunkById(500, function ($records) use ($output): void {
                foreach ($records as $day) {
                    fputcsv($output, [
                        (int) $day->employee_id,
                        $day->work_date->format('Y-m-d'),
                        $day->status,
                        (int) $day->sessions_count,
                    ]);
                }
            });
            fclose($output);
        }, 'attendance-'.$employee.'-'.$filters['from'].'-'.$filters['to'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function historyResponse(AttendanceQueryService $queries, User $actor, int $employeeId, Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        abort_if((new \DateTimeImmutable($filters['from']))->diff(new \DateTimeImmutable($filters['to']))->days > 366, 422);
        $page = $queries->history($actor, $employeeId, $filters['from'], $filters['to'], (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => $page->getCollection()->map(fn (AttendanceDay $day): array => $this->dayPayload($day))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function dayPayload(AttendanceDay $day): array
    {
        return [
            'id' => (int) $day->getKey(),
            'employee_id' => (int) $day->employee_id,
            'work_date' => $day->work_date->format('Y-m-d'),
            'work_timezone' => $day->work_timezone,
            'status' => $day->status,
            'shift_id' => $day->shift_id === null ? null : (int) $day->shift_id,
            'sessions' => $day->sessions->map(fn ($session): array => [
                'id' => (int) $session->getKey(),
                'check_in_at_utc' => $session->check_in_at_utc?->utc()->toIso8601String(),
                'check_out_at_utc' => $session->check_out_at_utc?->utc()->toIso8601String(),
                'check_in_source' => $session->check_in_source,
                'check_out_source' => $session->check_out_source,
                'work_mode' => $session->work_mode,
                'office_id' => $session->office_id === null ? null : (int) $session->office_id,
                'breaks' => $session->breakSessions->map(fn ($break): array => [
                    'id' => (int) $break->getKey(),
                    'type' => $break->break_type,
                    'started_at_utc' => $break->started_at_utc?->utc()->toIso8601String(),
                    'ended_at_utc' => $break->ended_at_utc?->utc()->toIso8601String(),
                ])->all(),
            ])->all(),
        ];
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
