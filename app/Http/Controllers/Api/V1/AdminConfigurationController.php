<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\AdminConfigurationService;
use App\Services\Employees\AutomationControlService;
use App\Services\Employees\EmployeeScopedAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminConfigurationController extends Controller
{
    public function settings(Request $request, AdminConfigurationService $configuration, EmployeeScopedAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        abort_unless($authorization->hasPermission($actor, 'finance.policy.manage'), 403);
        $row = DB::table('system_settings')->where('setting_key', 'finance.monthly_cost_basis_hours')
            ->first(['setting_value', 'updated_at']);

        return response()->json(['data' => [
            'finance.monthly_cost_basis_hours' => [
                'value' => $row?->setting_value === null ? null : json_decode($row->setting_value, true),
                'updated_at_utc' => $row?->updated_at,
                'update_endpoint' => '/api/v1/finance/policy/monthly-cost-basis-hours',
            ],
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function rules(Request $request, AdminConfigurationService $configuration): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $configuration->rules()])->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request, string $event, AdminConfigurationService $configuration): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $configuration->history($event)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $event, AdminConfigurationService $configuration): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $configuration->assertEvent($event);
        abort_if(array_diff(array_keys($request->all()), [
            'expected_version', 'enabled', 'channels', 'after_minutes', 'repeat_minutes',
            'delay_minutes', 'current_password', 'mfa_code', 'reason',
        ]) !== [], 422, 'Unsupported configuration field.');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'enabled' => ['required', 'boolean'],
            'channels' => ['required', 'array', 'min:1', 'max:2'],
            'channels.*' => ['required', Rule::in(['in_app', 'email']), 'distinct'],
            'after_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'repeat_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'delay_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
            'current_password' => ['required', 'string', 'max:1024'],
            'mfa_code' => ['sometimes', 'digits:6'],
            'reason' => ['required', 'string', 'min:10', 'max:500', 'not_regex:/\A\s*\z/u'],
        ]);
        abort_unless(in_array('in_app', $data['channels'], true), 422,
            'In-app delivery must remain available.');

        return response()->json(['data' => $configuration->update($actor, $event, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function automations(Request $request, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $automations->rules()])->header('Cache-Control', 'private, no-store');
    }

    public function automationExecutions(Request $request, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $this->actor($request, $configuration);
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json(['data' => $automations->executions((int) ($data['limit'] ?? 50))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateAutomation(Request $request, string $type, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        abort_if(array_diff(array_keys($request->all()), [
            'expected_version', 'enabled', 'current_password', 'mfa_code', 'reason',
        ]) !== [], 422, 'Unsupported automation configuration field.');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'], 'enabled' => ['required', 'boolean'],
            'current_password' => ['required', 'string', 'max:1024'], 'mfa_code' => ['sometimes', 'digits:6'],
            'reason' => ['required', 'string', 'min:10', 'max:500', 'not_regex:/\A\s*\z/u'],
        ]);

        return response()->json(['data' => $automations->configure($actor, $type, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function retryAutomation(Request $request, string $execution, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        abort_if(array_diff(array_keys($request->all()), ['current_password', 'mfa_code']) !== [], 422);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'], 'mfa_code' => ['sometimes', 'digits:6'],
        ]);

        return response()->json(['data' => $automations->retry($actor, (int) $execution, $data)], 202)
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request, AdminConfigurationService $configuration): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $configuration->assertAccess($actor);

        return $actor;
    }
}
