<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;
use PDO;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminConfigurationTest extends TestCase
{
    private ?string $previousConnection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $key) {
            $settings[$key] = getenv('ORG_TEST_DB_'.$key) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The verified isolated MySQL environment is required.');
        }
        $this->assertSame('127.0.0.1', $settings['HOST']);
        $this->assertSame('13318', $settings['PORT']);
        $this->assertSame('eev_workforce_test', $settings['DATABASE']);
        $this->assertSame('eev_test_runner', $settings['USERNAME']);
        $this->previousConnection = config('database.default');
        config(['database.connections.admin_configuration_test' => [
            'driver' => 'mysql', 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true, 'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('admin_configuration_test');
        DB::setDefaultConnection('admin_configuration_test');
        $identity = DB::selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertStringStartsWith('8.4.13', $identity->version);
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $this->seed(DatabaseSeeder::class);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::rollBack();
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('admin_configuration_test');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        parent::tearDown();
    }

    public function test_admin_can_version_notification_rule_and_stale_update_is_rejected(): void
    {
        $admin = $this->actor('Admin');
        $this->authenticate($admin, 'Admin');
        $this->getJson('/api/v1/admin/notification-rules')->assertOk()
            ->assertJsonPath('data.0.version', 0);
        $payload = $this->payload();
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', $payload)
            ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.after_minutes', 30);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'system.notification_rule.configured')->count());
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', $payload)->assertStatus(409);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$payload, 'expected_version' => 1, 'after_minutes' => 45,
        ])->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson('/api/v1/admin/notification-rules/approval.reminder/history')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.status', 'retired');
    }

    public function test_non_admin_roles_and_admin_outside_admin_workspace_are_denied(): void
    {
        foreach (['Employee', 'Team Leader', 'Manager', 'HR'] as $role) {
            $user = $this->actor($role);
            $this->authenticate($user, $role);
            $this->getJson('/api/v1/admin/notification-rules')->assertForbidden();
            $this->putJson('/api/v1/admin/notification-rules/approval.reminder', $this->payload())
                ->assertForbidden();
        }
        $admin = $this->actor('Admin');
        $admin->assignRole(Role::findByName('HR', 'web'));
        $this->authenticate($admin, 'HR');
        $this->getJson('/api/v1/admin/system-settings')->assertForbidden();
    }

    public function test_invalid_keys_channels_timings_and_password_do_not_change_configuration(): void
    {
        $admin = $this->actor('Admin');
        $this->authenticate($admin, 'Admin');
        $this->putJson('/api/v1/admin/notification-rules/unapproved.event', $this->payload())->assertNotFound();
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'channels' => ['email'],
        ])->assertStatus(422);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'after_minutes' => 0,
        ])->assertStatus(422);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'current_password' => 'incorrect',
        ])->assertStatus(422);
        $this->putJson('/api/v1/admin/notification-rules/approval.reminder', [
            ...$this->payload(), 'external_secret_reference' => 'not-allowed',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('notification_rules')->where('event_key', 'approval.reminder')->count());
        $this->getJson('/api/v1/admin/system-settings')->assertOk()
            ->assertJsonMissingPath('data.security.secret');
    }

    public function test_mfa_enabled_admin_requires_valid_fresh_code(): void
    {
        $admin = $this->actor('Admin');
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $admin->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => now('UTC'),
        ])->save();
        $this->authenticate($admin->fresh(), 'Admin');
        $admin = $admin->fresh();
        $this->withSession(['auth.mfa_verified' => [
            'user_id' => $admin->getKey(),
            'secret_digest' => hash('sha256', (string) $admin->two_factor_secret),
            'confirmed_at' => $admin->two_factor_confirmed_at->format('Y-m-d H:i:s.u'),
        ]]);
        $endpoint = '/api/v1/admin/notification-rules/approval.reminder';
        $this->putJson($endpoint, $this->payload())->assertStatus(422)->assertJsonValidationErrors('mfa_code');
        $this->putJson($endpoint, [...$this->payload(), 'mfa_code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('mfa_code');
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->putJson($endpoint, [...$this->payload(), 'mfa_code' => $code])
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($endpoint, [...$this->payload(), 'expected_version' => 1, 'mfa_code' => $code])
            ->assertStatus(422)->assertJsonValidationErrors('mfa_code');
    }

    private function payload(): array
    {
        return [
            'expected_version' => 0, 'enabled' => true, 'channels' => ['in_app'],
            'after_minutes' => 30, 'repeat_minutes' => 60, 'delay_minutes' => 0,
            'current_password' => 'TestPassword!123456', 'reason' => 'Adjust reminder timing for approved operations.',
        ];
    }

    private function actor(string $role): User
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'CFG-'.$suffix, 'name' => 'Configuration '.$suffix]);
        $designation = Designation::query()->create(['department_id' => $department->id,
            'code' => 'CFG-'.$suffix, 'name' => 'Configuration role '.$suffix]);
        $user = User::query()->create([
            'name' => 'Config '.$role, 'email' => bin2hex(random_bytes(8)).'@example.test',
            'password' => 'TestPassword!123456',
        ]);
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => now('UTC'),
            'must_change_password' => false, 'password_changed_at' => now('UTC')])->save();
        $user->assignRole(Role::findByName($role, 'web'));
        Employee::query()->create(['user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'CFG-'.strtoupper(bin2hex(random_bytes(5))),
            'employment_started_at' => now('UTC')->subYear()->toDateString()]);

        return $user;
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user, [], 'web');
    }
}
