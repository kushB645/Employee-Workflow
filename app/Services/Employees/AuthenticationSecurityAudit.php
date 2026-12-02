<?php

namespace App\Services\Employees;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AuthenticationSecurityAudit
{
    public function record(User $user, string $action, ?string $reason = null): void
    {
        DB::table('audit_logs')->insert([
            'actor_user_id' => $user->id,
            'action' => $action,
            'entity_type' => 'user',
            'entity_id' => $user->id,
            'reason' => $reason,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }
}
