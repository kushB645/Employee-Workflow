<?php

namespace App\Services\Attendance;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceLocationVerifier
{
    public function __construct(
        private readonly LoginLocationPolicy $locationPolicy,
        private readonly WfhEligibilityResolver $wfhEligibility,
        private readonly SystemAccessSessionService $systemAccessSessions,
    ) {}

    /** @return array{latitude: float|null, longitude: float|null, accuracy_meters: float|null, captured_at_utc: CarbonImmutable, verification_status: string, approved_work_location_id: int|null} */
    public function validate(
        Employee $employee,
        string $workMode,
        ?int $officeId,
        mixed $location,
        string $workTimezone,
        CarbonImmutable $nowUtc,
    ): array {
        $nowUtc = $nowUtc->utc();
        $wfhExempt = $workMode === 'remote' && $this->wfhEligibility->isEligibleForUpdate($employee, $nowUtc);

        if ($location === null) {
            if (! $wfhExempt) {
                throw ValidationException::withMessages(['location' => 'A fresh location is required for this work session.']);
            }

            return [
                'latitude' => null,
                'longitude' => null,
                'accuracy_meters' => null,
                'captured_at_utc' => $nowUtc,
                'verification_status' => 'not_provided',
                'approved_work_location_id' => null,
            ];
        }

        $error = $this->locationPolicy->error($location, $nowUtc);
        if ($error !== null) {
            throw ValidationException::withMessages(['location' => 'The submitted location is invalid or stale.']);
        }

        if ($workMode === 'office' && ($officeId === null || $officeId !== (int) $employee->office_id)) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not assigned to this employee.']);
        }

        $eventDate = $nowUtc->setTimezone($workTimezone)->toDateString();
        $locations = DB::table('approved_work_locations')
            ->where('status', 'approved')
            ->where('location_type', $workMode)
            ->where('effective_from', '<=', $eventDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $eventDate))
            ->when($workMode === 'office', fn ($query) => $query->where('office_id', $officeId)->whereNull('employee_id'))
            ->when($workMode !== 'office', fn ($query) => $query->where('employee_id', $employee->getKey())->whereNull('office_id'))
            ->orderBy('id')
            ->get(['id', 'latitude', 'longitude', 'geofence_radius_meters']);

        $status = 'unavailable';
        $matchedLocationId = null;
        $uncertainMatch = false;

        foreach ($locations as $approvedLocation) {
            $distance = $this->distanceMeters(
                (float) $location['latitude'],
                (float) $location['longitude'],
                (float) $approvedLocation->latitude,
                (float) $approvedLocation->longitude,
            );
            $radius = (float) $approvedLocation->geofence_radius_meters;
            $accuracy = (float) $location['accuracy_meters'];

            if ($distance + $accuracy <= $radius) {
                $status = 'verified';
                $matchedLocationId = (int) $approvedLocation->id;
                break;
            }

            if ($distance - $accuracy <= $radius) {
                $uncertainMatch = true;
            }
        }

        if ($status !== 'verified' && $uncertainMatch) {
            $status = 'pending';
        } elseif ($status !== 'verified' && $locations->isNotEmpty()) {
            throw ValidationException::withMessages(['location' => 'The submitted location is outside an approved work area.']);
        }

        return [
            'latitude' => (float) $location['latitude'],
            'longitude' => (float) $location['longitude'],
            'accuracy_meters' => (float) $location['accuracy_meters'],
            'captured_at_utc' => CarbonImmutable::parse($location['captured_at'])->utc(),
            'verification_status' => $status,
            'approved_work_location_id' => $matchedLocationId,
        ];
    }

    /** @param array{latitude: float|null, longitude: float|null, accuracy_meters: float|null, captured_at_utc: CarbonImmutable, verification_status: string, approved_work_location_id: int|null} $location */
    public function record(AttendanceSession $session, Request $request, string $eventType, array $location, CarbonImmutable $nowUtc): void
    {
        $nowUtc = $nowUtc->utc();
        DB::table('attendance_location_records')->insert([
            'employee_id' => $session->employee_id,
            'system_access_session_id' => $this->systemAccessSessions->activeSessionIdForEmployee((int) $session->employee_id, $request),
            'attendance_session_id' => $session->getKey(),
            'approved_work_location_id' => $location['approved_work_location_id'],
            'event_type' => $eventType,
            'latitude' => $location['latitude'],
            'longitude' => $location['longitude'],
            'accuracy_meters' => $location['accuracy_meters'],
            'captured_at_utc' => $location['captured_at_utc'],
            'verification_status' => $location['verification_status'],
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
    }

    private function distanceMeters(float $latitude, float $longitude, float $siteLatitude, float $siteLongitude): float
    {
        $earthRadius = 6371008.8;
        $latitudeDelta = deg2rad($siteLatitude - $latitude);
        $longitudeDelta = deg2rad($siteLongitude - $longitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad($siteLatitude)) * sin($longitudeDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    }
}
