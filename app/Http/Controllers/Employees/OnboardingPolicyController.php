<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OnboardingPolicyController extends Controller
{
    public function index(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->current($request->user())])->header('Cache-Control', 'no-store');
    }

    public function content(Request $request, int $policy, OnboardingPolicyService $service)
    {
        $path = $service->content($request->user(), $policy);

        return response()->file($path, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="onboarding-policy.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function accept(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        return response()->json(['data' => $service->accept($request->user(), $policy, $request->all())])
            ->header('Cache-Control', 'no-store');
    }

    public function upload(Request $request, OnboardingPolicyService $service): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['policy_type', 'version', 'title', 'mandatory', 'file', '_token']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the approved policy metadata and PDF.']);
        }
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $data = $service->upload($request->user(), $request->only(['policy_type', 'version', 'title', 'mandatory']), $request->file('file'));

        return response()->json(['data' => $data], 201)->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request, int $policy, OnboardingPolicyService $service): JsonResponse
    {
        if ($request->except('_token') !== []) {
            throw ValidationException::withMessages(['policy' => 'Publishing accepts only the policy ID in the route.']);
        }

        return response()->json(['data' => $service->publish($request->user(), $policy)])->header('Cache-Control', 'no-store');
    }
}
