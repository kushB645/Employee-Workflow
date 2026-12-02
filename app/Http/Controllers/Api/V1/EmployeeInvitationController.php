<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\EmployeeInvitationIssued;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeInvitationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class EmployeeInvitationController extends Controller
{
    public function store(Request $request, EmployeeInvitationService $invitations): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $this->assertDeliveryIntegration();
        $issuer = $request->user();

        abort_unless($issuer instanceof User, 401);

        $issued = DB::transaction(function () use ($invitations, $issuer, $data): array {
            $expiry = isset($data['expires_at'])
                ? CarbonImmutable::parse($data['expires_at'])->utc()
                : CarbonImmutable::now('UTC')->addMinutes((int) config('auth.employee_invitation_expire_minutes', 10080));
            $issued = $invitations->issue($issuer, (int) $data['employee_id'], $expiry);
            Event::dispatch(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));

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

    public function reissue(Request $request, int $invitation, EmployeeInvitationService $invitations): JsonResponse
    {
        $data = $request->validate(['expires_at' => ['sometimes', 'nullable', 'date', 'after:now']]);
        $this->assertDeliveryIntegration();
        $issuer = $request->user();
        abort_unless($issuer instanceof User, 401);

        $issued = DB::transaction(function () use ($invitations, $issuer, $invitation, $data): array {
            $expiry = isset($data['expires_at'])
                ? CarbonImmutable::parse($data['expires_at'])->utc()
                : CarbonImmutable::now('UTC')->addMinutes((int) config('auth.employee_invitation_expire_minutes', 10080));
            $issued = $invitations->reissue($issuer, $invitation, $expiry);
            Event::dispatch(new EmployeeInvitationIssued($issued['invitation'], $issued['token']));

            return $issued;
        }, 3);

        return response()->json([
            'message' => 'Invitation reissued.',
            'data' => ['id' => $issued['invitation']->id, 'status' => $issued['invitation']->status, 'expires_at' => $issued['invitation']->expires_at],
        ], 201);
    }

    private function assertDeliveryIntegration(): void
    {
        $url = config('app.invitation_url');
        $scheme = is_string($url) ? parse_url($url, PHP_URL_SCHEME) : null;
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        abort_unless(
            is_string($url)
            && $scheme === 'https'
            && is_string($host)
            && ! in_array(config('mail.default'), ['log', 'array'], true)
            && Event::hasListeners(EmployeeInvitationIssued::class),
            503,
            'Invitation delivery is temporarily unavailable.',
        );
    }
}
