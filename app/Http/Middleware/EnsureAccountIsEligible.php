<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Attendance\WorkModeService;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\EmployeeOnboardingService;
use App\Services\Employees\MfaSessionVerifier;
use App\Services\Employees\OfficialDutyEligibilityResolver;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsEligible
{
    public function handle(Request $request, Closure $next): Response
    {
        $authenticatedUser = $request->user();

        if (
            ! ($authenticatedUser instanceof User)
            || ! ($authenticatedUser->currentAccessToken() instanceof TransientToken)
        ) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $session = $request->hasSession() ? $request->session() : Auth::guard('web')->getSession();

        $user = User::query()->with('employee')->find($authenticatedUser->getAuthIdentifier());

        if ($user === null || ! $user->canCompleteAuthentication()) {
            if ($user !== null) {
                $this->closeWorkModes($user, 'account_inactive');
            }
            Auth::guard('web')->logout();

            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $mfaProof = $session->get('auth.mfa_verified');
        if ($user->two_factor_confirmed_at !== null) {
            $mfaValid = app(MfaSessionVerifier::class)->matches($user, $mfaProof);
        } else {
            $mfaValid = $mfaProof === null;
        }

        if (! $mfaValid) {
            $this->closeWorkModes($user, 'access_revoked');
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($session->has('auth.wfh_exempt')) {
            $valid = false;
            try {
                $valid = $session->get('auth.wfh_exempt') === $user->id
                    && $user->employee !== null
                    && app(WfhEligibilityResolver::class)->isEligible($user->employee, CarbonImmutable::now('UTC'));
            } catch (\Throwable) {
                // Eligibility failures deny access.
            }

            if (! $valid) {
                $this->closeWorkModes($user, 'access_revoked');
                try {
                    app(AuthenticationSecurityAudit::class)->record($user, 'auth.wfh_exemption_invalidated');
                } catch (\Throwable) {
                    // Session invalidation still takes priority.
                }

                Auth::guard('web')->logout();
                $session->invalidate();
                $session->regenerateToken();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        }

        if ($session->has('auth.field_duty_id')) {
            $fieldId = $session->get('auth.field_duty_id');
            $valid = false;
            try {
                $valid = is_int($fieldId) && $user->employee !== null
                    && app(OfficialDutyEligibilityResolver::class)->isApprovedRequestEffective($user->employee, $fieldId, CarbonImmutable::now('UTC'));
            } catch (\Throwable) {
                // An unavailable authorization source denies field access.
            }
            if (! $valid) {
                $this->closeWorkModes($user, 'access_revoked');
                Auth::guard('web')->logout();
                $session->invalidate();
                $session->regenerateToken();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        }

        $stage = app(EmployeeOnboardingService::class)->stage($user);
        $route = (string) $request->route()?->getName();
        $profileRoute = str_starts_with($route, 'api.v1.employees.')
            && preg_match('/^api\\.v1\\.employees\\.(profile|addresses|education-records|emergency-contacts|employment-history)\\./', $route) === 1;
        $onboardingAccess = in_array($route, [
            'api.v1.me', 'api.v1.onboarding.show', 'api.v1.onboarding.profile', 'api.v1.onboarding.submit',
            'api.v1.me.workspaces', 'api.v1.me.workspace.active', 'api.v1.me.workspace.switch',
        ], true) || str_starts_with($route, 'api.v1.me.mfa.') || $profileRoute;
        if (! in_array($stage, ['not_required', 'approved'], true) && ! $onboardingAccess) {
            return response()->json(['code' => 'onboarding_required', 'stage' => $stage], 403);
        }
        $joiningDate = $user->employee?->employment_started_at?->toDateString();
        if (! $onboardingAccess && $joiningDate !== null
            && $joiningDate > CarbonImmutable::now(config('app.business_timezone'))->toDateString()) {
            return response()->json(['code' => 'employment_not_started'], 403);
        }

        $request->setUserResolver(static fn (?string $guard = null): User => $user);

        return $next($request);
    }

    private function closeWorkModes(User $user, string $reason): void
    {
        try {
            app(WorkModeService::class)->closeForUser($user, $reason);
        } catch (\Throwable) {
            // Authentication denial still takes priority if interval storage is unavailable.
        }
    }
}
