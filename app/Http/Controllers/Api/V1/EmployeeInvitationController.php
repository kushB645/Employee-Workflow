<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\EmployeeInvitationIssued;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeInvitationDelivery;
use App\Services\Employees\EmployeeInvitationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeInvitationController extends Controller
{
    public function store(Request $request, EmployeeInvitationService $invitations, EmployeeInvitationDelivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $delivery->assertAvailable();
        $issuer = $request->user();

        abort_unless($issuer instanceof User, 401);

        $issued = DB::transaction(function () use ($invitations, $issuer, $data): array {
            $expiry = isset($data['expires_at'])
                ? CarbonImmutable::parse($data['expires_at'])->utc()
                : CarbonImmutable::now('UTC')->addMinutes((int) config('auth.employee_invitation_expire_minutes', 1440));
            $issued = $invitations->issue($issuer, (int) $data['employee_id'], $expiry);
            event(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));

            return $issued;
        }, 3);

        return response()->json([
            'message' => 'Invitation created.',
            'data' => [
                'id' => $issued['invitation']->id,
                'status' => $issued['invitation']->status,
                'expires_at' => $issued['invitation']->expires_at,
            ],
        ], 201);
    }

    public function cancel(Request $request, int $invitation, EmployeeInvitationService $invitations): JsonResponse
    {
        $issuer = $request->user();
        abort_unless($issuer instanceof User, 401);
        $cancelled = $invitations->cancel($issuer, $invitation);

        return response()->json(['message' => 'Invitation cancelled.', 'data' => ['id' => $cancelled->id, 'status' => $cancelled->status]]);
    }

    public function reissue(Request $request, int $invitation, EmployeeInvitationService $invitations, EmployeeInvitationDelivery $delivery): JsonResponse
    {
        $data = $request->validate(['expires_at' => ['sometimes', 'nullable', 'date', 'after:now']]);
        $delivery->assertAvailable();
        $issuer = $request->user();
        abort_unless($issuer instanceof User, 401);

        $issued = DB::transaction(function () use ($invitations, $issuer, $invitation, $data): array {
            $expiry = isset($data['expires_at'])
                ? CarbonImmutable::parse($data['expires_at'])->utc()
                : CarbonImmutable::now('UTC')->addMinutes((int) config('auth.employee_invitation_expire_minutes', 1440));
            $issued = $invitations->reissue($issuer, $invitation, $expiry);
            event(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));

            return $issued;
        }, 3);

        return response()->json([
            'message' => 'Invitation reissued.',
            'data' => ['id' => $issued['invitation']->id, 'status' => $issued['invitation']->status, 'expires_at' => $issued['invitation']->expires_at],
        ], 201);
    }
}
