<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\HolidayManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HolidayManagementController extends Controller
{
    public function index(Request $request, HolidayManagementService $holidays): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'office_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        abort_if((new \DateTimeImmutable($data['from']))->diff(new \DateTimeImmutable($data['to']))->days > 366, 422);

        return response()->json($holidays->index($this->actor($request), $data['from'], $data['to'],
            isset($data['office_id']) ? (int) $data['office_id'] : null))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, HolidayManagementService $holidays): JsonResponse
    {
        $data = $request->validate([
            'office_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'holiday_type' => ['required', Rule::in(['public', 'company', 'optional'])],
            'status' => ['prohibited'], 'created_by_user_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $holidays->create($this->actor($request), $data)], 201);
    }

    public function update(Request $request, string $holiday, HolidayManagementService $holidays): JsonResponse
    {
        $data = $request->validate([
            'office_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'min:2', 'max:160'],
            'holiday_date' => ['sometimes', 'date_format:Y-m-d'],
            'holiday_type' => ['sometimes', Rule::in(['public', 'company', 'optional'])],
            'status' => ['prohibited'], 'created_by_user_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $holidays->update($this->actor($request), (int) $holiday, $data)]);
    }

    public function cancel(Request $request, string $holiday, HolidayManagementService $holidays): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);

        return response()->json(['data' => $holidays->cancel($this->actor($request), (int) $holiday, $data['reason'])]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
