<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\AttendanceReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceReconciliationController extends Controller
{
    public function store(Request $request, string $day, AttendanceReconciliationService $reconciliations): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['data' => $reconciliations->reconcile($user, (int) $day)]);
    }
}
