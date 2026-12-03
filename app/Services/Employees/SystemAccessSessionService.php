<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SystemAccessSessionService
{
    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string}|null $location */
    public function recordLogin(User $user, Request $request, ?array $location): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $employee = Employee::query()
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->first();

        if ($employee === null) {
            return;
        }

        $fingerprint = hash('sha256', $request->session()->getId());
        $now = CarbonImmutable::now('UTC');
        $accessSessionId = DB::transaction(function () use ($employee, $fingerprint, $now): int {
            $existing = DB::table('system_access_sessions')
                ->where('session_fingerprint', $fingerprint)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->employee_id !== (int) $employee->getKey() || $existing->status !== 'active') {
                    throw new RuntimeException('The authenticated system session cannot be safely recorded.');
                }

                return (int) $existing->id;
            }

            return (int) DB::table('system_access_sessions')->insertGetId([
                'employee_id' => $employee->getKey(),
                'session_fingerprint' => $fingerprint,
                'logged_in_at_utc' => $now,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }, 3);

        if ($location !== null) {
            $fieldDutyId = $request->session()->get('auth.field_duty_id');
            if (! is_int($fieldDutyId)) {
                app(OfficeGeofenceService::class)->verify($employee, $location, $now);
            } elseif (! app(OfficialDutyEligibilityResolver::class)->isApprovedRequestEffective($employee, $fieldDutyId, $now)) {
                throw new RuntimeException('Official duty field access expired before the system session was recorded.');
            }
        }
        $this->recordLocation($employee, $accessSessionId, 'login', $location, $now,
            $location === null ? 'not_provided' : (is_int($request->session()->get('auth.field_duty_id')) ? 'pending' : 'verified'));
    }

    public function recordLogout(User $user, Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $employee = Employee::query()->where('user_id', $user->getKey())->first();
        if ($employee === null) {
            return;
        }

        try {
            app(WorkModeService::class)->closeForUser($user, 'logout');
        } catch (\Throwable) {
            // Access-session closure and logout evidence remain independent of work-mode storage.
        }

        $fingerprint = hash('sha256', $request->session()->getId());
        $now = CarbonImmutable::now('UTC');
        $accessSessionId = DB::transaction(function () use ($employee, $fingerprint, $now): ?int {
            $accessSession = DB::table('system_access_sessions')
                ->where('employee_id', $employee->getKey())
                ->where('session_fingerprint', $fingerprint)
                ->lockForUpdate()
                ->first();

            if ($accessSession === null || $accessSession->logged_out_at_utc !== null) {
                return null;
            }

            DB::table('system_access_sessions')
                ->where('id', $accessSession->id)
                ->whereNull('logged_out_at_utc')
                ->update([
                    'logged_out_at_utc' => $now,
                    'status' => 'closed',
                    'updated_at' => $now,
                ]);

            return (int) $accessSession->id;
        }, 3);

        if ($accessSessionId !== null) {
            $location = $request->input('location');
            $status = 'not_provided';
            if ($location !== null) {
                $error = app(LoginLocationPolicy::class)->error($location, $now);
                if ($error !== null) {
                    $status = $error === 'inaccurate' ? 'inaccurate' : 'unavailable';
                    $location = null;
                } else {
                    try {
                        app(OfficeGeofenceService::class)->verify($employee, $location, $now);
                        $status = 'verified';
                    } catch (ValidationException) {
                        $status = 'outside_geofence';
                        $location = null;
                    }
                }
            }
            $this->recordLocation($employee, $accessSessionId, 'logout', $location, $now, $status);
        }
    }

    public function activeSessionIdForEmployee(int $employeeId, Request $request): ?int
    {
        if (! $request->hasSession()) {
            return null;
        }

        $fingerprint = hash('sha256', $request->session()->getId());

        $id = DB::table('system_access_sessions')
            ->where('employee_id', $employeeId)
            ->where('session_fingerprint', $fingerprint)
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string}|null $location */
    private function recordLocation(Employee $employee, int $accessSessionId, string $event, ?array $location, CarbonImmutable $receivedAt, string $status): void
    {
        $hasLocation = $location !== null;
        DB::table('attendance_location_records')->insert([
            'employee_id' => $employee->getKey(),
            'system_access_session_id' => $accessSessionId,
            'attendance_session_id' => null,
            'approved_work_location_id' => null,
            'event_type' => $event,
            'latitude' => $hasLocation ? $location['latitude'] : null,
            'longitude' => $hasLocation ? $location['longitude'] : null,
            'accuracy_meters' => $hasLocation ? $location['accuracy_meters'] : null,
            'captured_at_utc' => $hasLocation ? CarbonImmutable::parse($location['captured_at'])->utc() : $receivedAt,
            'verification_status' => $status,
            'created_at' => $receivedAt,
            'updated_at' => $receivedAt,
        ]);
    }
}
