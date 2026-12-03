<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\Employees\SystemAccessSessionService;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController as FortifyAuthenticatedSessionController;

class AuthenticatedSessionController extends FortifyAuthenticatedSessionController
{
    public function destroy(Request $request): LogoutResponse
    {
        $user = $this->guard->user();
        if ($user instanceof User) {
            try {
                app(SystemAccessSessionService::class)->recordLogout($user, $request);
            } catch (\Throwable) {
                // Logout proceeds even if location evidence storage is unavailable.
            }
        }

        return parent::destroy($request);
    }
}
