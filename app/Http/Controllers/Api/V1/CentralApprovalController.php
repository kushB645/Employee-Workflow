<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\CentralApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CentralApprovalController extends Controller
{
    public function index(Request $request, CentralApprovalService $approvals): JsonResponse
    {
        return response()->json($approvals->queue($this->actor($request), $this->filters($request)));
    }

    public function counts(Request $request, CentralApprovalService $approvals): JsonResponse
    {
        return response()->json(['data' => $approvals->counts($this->actor($request))]);
    }

    public function show(Request $request, string $category, string $id, CentralApprovalService $approvals): JsonResponse
    {
        return response()->json(['data' => $approvals->detail($this->actor($request), $category, (int) $id)]);
    }

    public function decide(Request $request, string $category, string $id, CentralApprovalService $approvals): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'approved_minutes' => [$category === 'overtime' ? 'required_if:decision,approved' : 'prohibited', 'nullable', 'integer', 'min:1', 'max:65535'],
            'field_access_approved' => [$category === 'official_duty' ? 'sometimes' : 'prohibited', 'boolean'],
        ]);

        return response()->json(['data' => $approvals->decide($this->actor($request), $category, (int) $id,
            $data['decision'], $data['reason'] ?? null, $data['approved_minutes'] ?? null, (bool) ($data['field_access_approved'] ?? false))]);
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'category' => ['sometimes', Rule::in(['wfh', 'official_duty', 'overtime', 'attendance_correction', 'finance_expense', 'finance_invoice', 'finance_revenue'])],
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected', 'cancelled', 'withdrawn'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if (isset($data['from'], $data['to'])) {
            abort_if((new \DateTimeImmutable($data['from']))->diff(new \DateTimeImmutable($data['to']))->days > 366, 422);
        }

        return $data;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
