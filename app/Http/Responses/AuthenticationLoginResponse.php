<?php

namespace App\Http\Responses;

use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\OfficialDutyEligibilityResolver;
use App\Services\Employees\SystemAccessSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\LoginResponse;

class AuthenticationLoginResponse implements LoginResponse
{
    public function toResponse($request): JsonResponse
    {
        $user = $request->user('web');

        $desktopCompanion = null;
        if ($user instanceof User) {
            if ($user->two_factor_confirmed_at !== null) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            $mode = $request->session()->pull('auth.login_mode_pending');
            $request->session()->forget('auth.login_location_captured_at');
            $location = $request->session()->pull('auth.login_location_payload');
            if (! in_array($mode, ['location', 'wfh_exempt', 'field_access'], true)) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            $exempt = $mode === 'wfh_exempt';
            $fieldDutyId = $request->session()->pull('auth.field_duty_pending');
            if ($mode === 'field_access' && (! is_int($fieldDutyId) || $user->employee === null
                || ! app(OfficialDutyEligibilityResolver::class)
                    ->isApprovedRequestEffective($user->employee, $fieldDutyId, CarbonImmutable::now('UTC')))) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            if ($mode === 'field_access') {
                $request->session()->put('auth.field_duty_id', $fieldDutyId);
            }

            try {
                DB::transaction(function () use ($user, $request, $location, $exempt, $mode): void {
                    app(SystemAccessSessionService::class)->recordLogin($user, $request, is_array($location) ? $location : null);
                    app(AuthenticationSecurityAudit::class)->record($user, $exempt ? 'auth.wfh_exemption_used' : ($mode === 'field_access' ? 'auth.field_access_used' : 'auth.location_login'));
                }, 3);
            } catch (\Throwable) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            if ($exempt) {
                $request->session()->put('auth.wfh_exempt', $user->id);
            } else {
                $request->session()->forget('auth.wfh_exempt');
            }
            if ($mode !== 'field_access') {
                $request->session()->forget('auth.field_duty_id');
            }

            User::query()
                ->whereKey($user->getKey())
                ->where('account_status', 'active')
                ->update(['last_login_at' => CarbonImmutable::now('UTC')]);

            try {
                $desktopCompanion = app(DesktopSessionHandoffService::class)->issueForAuthenticatedSession($user, $request);
            } catch (\Throwable) {
                // Desktop discovery is optional and must never change a successful login response.
            }
        }

        $response = ['message' => 'Authenticated.'];
        if ($desktopCompanion !== null) {
            $response['desktop_companion'] = $desktopCompanion;
        }

        return response()->json($response)->header('Cache-Control', 'no-store, private');
    }
}
