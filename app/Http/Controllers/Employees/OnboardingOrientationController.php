<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingOrientationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OnboardingOrientationController extends Controller
{
    public function show(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->show($request->user())])->header('Cache-Control', 'no-store');
    }

    public function content(Request $request, OnboardingOrientationService $service)
    {
        $path = $service->content($request->user());

        return response()->file($path, [
            'Content-Type' => mime_content_type($path) ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="employee-orientation"',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function progress(Request $request, OnboardingOrientationService $service): JsonResponse
    {
        return response()->json(['data' => $service->recordProgress($request->user(), $request->all())])
            ->header('Cache-Control', 'no-store');
    }
}
