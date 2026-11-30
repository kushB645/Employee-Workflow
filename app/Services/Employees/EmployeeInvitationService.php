<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeInvitationService
{
    /** @return array{invitation: EmployeeInvitation, token: string} */
    public function issue(User $issuer, int $employeeId, CarbonInterface $expiresAt): array
    {
        $this->authorizeIssuer($issuer);
        $now = CarbonImmutable::now('UTC');
        $expiry = CarbonImmutable::instance($expiresAt)->utc();

        if ($expiry->lessThanOrEqualTo($now) || $expiry->greaterThan($now->addDays(7))) {
            throw ValidationException::withMessages(['expires_at' => 'Invitation expiry must be within seven days.']);
        }

        return DB::transaction(function () use ($issuer, $employeeId, $expiry, $now): array {
            $currentIssuer = User::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer);
            $employeeIdentity = Employee::query()->whereKey($employeeId)->firstOrFail();
            $user = User::query()->whereKey($employeeIdentity->user_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();

            if ($employee->user_id !== $user->id || $employee->status !== 'active' || $user->account_status !== 'pending') {
                throw ValidationException::withMessages(['employee' => 'Employee is not eligible for invitation.']);
            }

            if ($currentIssuer->id === $user->id) {
                throw ValidationException::withMessages(['issuer' => 'Self-invitation is not allowed.']);
            }

            EmployeeInvitation::query()->where('user_id', $user->id)->where('status', 'pending')
                ->lockForUpdate()->get()->each(function (EmployeeInvitation $prior) use ($now): void {
                    $prior->status = 'cancelled';
                    $prior->cancelled_at = $now;
                    $prior->save();
                });

            $token = bin2hex(random_bytes(32));
            $invitation = EmployeeInvitation::query()->create([
                'employee_id' => $employee->id,
                'user_id' => $user->id,
                'issued_by_user_id' => $currentIssuer->id,
                'recipient_email' => mb_strtolower($user->email),
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiry,
            ]);

            return ['invitation' => $invitation, 'token' => $token];
        }, 3);
    }

    public function cancel(User $issuer, int $invitationId): EmployeeInvitation
    {
        $this->authorizeIssuer($issuer);

        return DB::transaction(function () use ($issuer, $invitationId): EmployeeInvitation {
            $currentIssuer = User::query()->whereKey($issuer->id)->lockForUpdate()->firstOrFail();
            $this->authorizeIssuer($currentIssuer);
            $identity = EmployeeInvitation::query()->whereKey($invitationId)->firstOrFail();
            User::query()->whereKey($identity->user_id)->lockForUpdate()->firstOrFail();
            $invitation = EmployeeInvitation::query()->whereKey($invitationId)->lockForUpdate()->firstOrFail();

            if ($invitation->status !== 'pending') {
                throw ValidationException::withMessages(['invitation' => 'Invitation is no longer pending.']);
            }

            $invitation->status = 'cancelled';
            $invitation->cancelled_at = CarbonImmutable::now('UTC');
            $invitation->save();

            return $invitation->refresh();
        }, 3);
    }

    public function accept(string $token, string $password): EmployeeInvitation
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/D', $token)) {
            throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
        }

        Validator::make(['password' => $password], [
            'password' => ['required', Password::min(12)->mixedCase()->letters()->numbers()->symbols()],
        ])->validate();

        $tokenHash = hash('sha256', $token);

        return DB::transaction(function () use ($tokenHash, $password): EmployeeInvitation {
            $identity = EmployeeInvitation::query()->where('token_hash', $tokenHash)->first();
            if ($identity === null) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            $user = User::query()->whereKey($identity->user_id)->lockForUpdate()->first();
            $invitation = EmployeeInvitation::query()->whereKey($identity->id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->whereKey($invitation->employee_id)->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');

            if ($user === null || $employee === null || $invitation->status !== 'pending'
                || $invitation->expires_at->lessThanOrEqualTo($now)
                || $employee->user_id !== $user->id || $employee->status !== 'active'
                || $user->account_status !== 'pending'
                || mb_strtolower($user->email) !== $invitation->recipient_email) {
                throw ValidationException::withMessages(['invitation' => 'Invalid or expired invitation.']);
            }

            $user->password = Hash::make($password);
            $user->account_status = 'active';
            $user->must_change_password = false;
            $user->temporary_password_expires_at = null;
            $user->password_changed_at = $now;
            $user->email_verified_at = $now;
            $user->save();

            $invitation->status = 'accepted';
            $invitation->accepted_at = $now;
            $invitation->save();

            return $invitation->refresh();
        }, 3);
    }

    private function authorizeIssuer(User $issuer): void
    {
        if ($issuer->account_status !== 'active' || $issuer->trashed() || ! $issuer->can('employees.invite')) {
            throw ValidationException::withMessages(['issuer' => 'Invitation issuer is not authorized.']);
        }
    }
}
