<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LogoutResponse;

class AuthenticationLogoutResponse implements LogoutResponse
{
    public function toResponse($request): JsonResponse
    {
        return response()->json(['message' => 'Logged out.']);
    }
}
