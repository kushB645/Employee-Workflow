<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use App\Services\Employees\WorkspaceDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceDashboardController extends Controller
{
    public function __invoke(Request $request, WorkspaceContext $workspaces, WorkspaceDashboardService $dashboards): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $workspace = $workspaces->activeWorkspace($request, $actor);
        abort_unless(is_array($workspace) && isset($workspace['name']), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $to = $filters['to'] ?? $today;
        $from = $filters['from'] ?? CarbonImmutable::parse($to)->subDays(6)->toDateString();
        abort_if($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 30, 422);

        return response()->json(['data' => $dashboards->forWorkspace($actor, $workspace['name'], $from, $to)])
            ->header('Cache-Control', 'private, no-store');
    }
}
