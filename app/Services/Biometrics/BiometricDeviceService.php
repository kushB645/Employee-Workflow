<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BiometricDeviceService
{
    public function __construct(private readonly BiometricAuthorizationService $authorization) {}

    public function register(User $actor, array $attributes): BiometricDevice
    {
        $data = Validator::make($attributes, [
            'office_id' => ['required', 'integer', 'min:1'],
            'code' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'name' => ['required', 'string', 'max:120'],
            'manufacturer' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'serial_number' => ['nullable', 'string', 'max:120', 'regex:/\A[ -~]+\z/'],
            'source_timezone' => ['required', 'string', 'max:64'],
        ])->validate();

        if (! in_array($data['source_timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ValidationException::withMessages(['source_timezone' => 'A valid IANA timezone is required.']);
        }

        return DB::transaction(function () use ($actor, $data): BiometricDevice {
            $office = Office::query()->whereKey($data['office_id'])->lockForUpdate()->first();
            if ($office === null || $office->status !== 'active' || $office->trashed()) {
                throw ValidationException::withMessages(['office_id' => 'An active office is required.']);
            }

            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertOfficeScope($currentActor, 'biometric.devices.manage', $office);

            try {
                return BiometricDevice::query()->create([
                    ...$data,
                    'registered_by_user_id' => $currentActor->id,
                    'status' => 'active',
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['device' => 'A device with this office code already exists.']);
            }
        }, 3);
    }

    public function archive(User $actor, int $deviceId): BiometricDevice
    {
        return DB::transaction(function () use ($actor, $deviceId): BiometricDevice {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);

            if ($device->status !== 'archived') {
                $device->status = 'archived';
                $device->archived_at = CarbonImmutable::now('UTC');
                $device->save();
            }

            return $device->refresh();
        }, 3);
    }
}
