<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeOfficeAssignmentService;
use App\Services\Employees\EmployeeScopedAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeOfficeAssignmentController extends Controller
{
    public function index(Request $request, string $employee, EmployeeScopedAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($authorization->hasPermission($actor, 'organization.employee-offices.manage'), 403);
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = DB::table('employee_office_assignments')->where('employee_id', (int) $employee)
            ->orderByDesc('effective_from_utc')->paginate((int) ($data['per_page'] ?? 20));

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(Request $request, string $employee, EmployeeOfficeAssignmentService $assignments): JsonResponse
    {
        $data = $request->validate([
            'office_id' => ['required', 'integer', 'min:1'],
            'effective_from_utc' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'status' => ['prohibited'],
            'assigned_by_user_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
        ]);
        $result = $assignments->assign($this->actor($request), (int) $employee, (int) $data['office_id'],
            CarbonImmutable::parse($data['effective_from_utc'])->utc());

        return response()->json(['data' => $result], 201);
    }

    public function cancel(Request $request, string $employee, string $assignment, EmployeeOfficeAssignmentService $assignments): JsonResponse
    {
        return response()->json(['data' => $assignments->cancel($this->actor($request), (int) $employee, (int) $assignment)]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
