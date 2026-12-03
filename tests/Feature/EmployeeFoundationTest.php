<?php

namespace Tests\Feature;

use App\Events\EmployeeInvitationIssued;
use App\Http\Controllers\Api\V1\EmployeeInvitationController;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Office;
use App\Models\ReportingRelationship;
use App\Models\Team;
use App\Models\User;
use App\Services\Employees\EmployeeArchiveService;
use App\Services\Employees\EmployeeInvitationService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\ReportingRelationshipService;
use App\Services\Employees\TeamMembershipService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\TransientToken;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EmployeeFoundationTest extends TestCase
{
    private ?object $testConnection = null;

    private ?string $previousDefaultConnection = null;

    private array $created = [
        'employees' => [],
        'users' => [],
        'teams' => [],
        'designations' => [],
        'offices' => [],
        'departments' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];

        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('A dedicated isolated MySQL test database is required.');
        }

        $this->previousDefaultConnection = config('database.default');

        config([
            'database.connections.organization_test' => [
                'driver' => 'mysql',
                'host' => $settings['host'],
                'port' => $settings['port'],
                'database' => $settings['database'],
                'username' => $settings['username'],
                'password' => $settings['password'],
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => 'InnoDB',
                'timezone' => '+00:00',
                'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ],
        ]);

        DB::purge('organization_test');
        DB::setDefaultConnection('organization_test');
        $this->testConnection = DB::connection('organization_test');

        $identity = $this->testConnection->selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame($settings['database'], $identity->schema_name);
        $this->assertNotSame('eev_workforce', $identity->schema_name);
        $this->assertNotSame('eev_app', explode('@', $identity->account_name)[0]);

        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null);

        foreach (['employees', 'team_members', 'reporting_relationships', 'employee_invitations'] as $table) {
            $this->assertTrue(Schema::connection('organization_test')->hasTable($table));
        }

        $grants = array_map(
            fn (object $grant): string => (string) array_values((array) $grant)[0],
            $this->testConnection->select('SHOW GRANTS'),
        );
        $grantText = implode(' ', $grants);
        $this->assertStringContainsString("SELECT, INSERT, UPDATE, DELETE ON `{$settings['database']}`.*", $grantText);
        $this->assertDoesNotMatchRegularExpression('/GRANT (?!USAGE).* ON \*\.\*/i', $grantText);
        $this->assertDoesNotMatchRegularExpression('/\b(CREATE|ALTER|DROP|INDEX|REFERENCES|TRIGGER)\b/i', $grantText);
        $this->assertStringNotContainsString('WITH GRANT OPTION', strtoupper($grantText));
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null) {
            $employeeIds = $this->created['employees'];

            if ($employeeIds !== []) {
                $this->testConnection->table('employee_invitations')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
                $this->testConnection->table('sessions')->whereIn('user_id', $this->created['users'])->delete();
                $this->testConnection->table('reporting_relationships')
                    ->whereIn('employee_id', $employeeIds)
                    ->orWhereIn('reports_to_employee_id', $employeeIds)
                    ->delete();
                $this->testConnection->table('team_members')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('attendance_location_records')->whereIn('employee_id', $employeeIds)->delete();
                $sessionIds = $this->testConnection->table('attendance_sessions')->whereIn('employee_id', $employeeIds)->pluck('id');
                if ($sessionIds->isNotEmpty()) {
                    $intervalIds = $this->testConnection->table('attendance_work_mode_intervals')->whereIn('attendance_session_id', $sessionIds)->pluck('id');
                    if ($intervalIds->isNotEmpty()) {
                        $this->testConnection->table('audit_logs')->where('entity_type', 'attendance_work_mode_interval')->whereIn('entity_id', $intervalIds)->delete();
                        $this->testConnection->table('attendance_work_mode_intervals')->whereIn('id', $intervalIds)->delete();
                    }
                    $this->testConnection->table('attendance_sessions')->whereIn('id', $sessionIds)->delete();
                }
                $this->testConnection->table('attendance_days')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('system_access_sessions')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employees')->whereIn('id', $employeeIds)->delete();
            }

            foreach (['users', 'teams', 'designations', 'offices', 'departments'] as $table) {
                if ($this->created[$table] !== []) {
                    $this->testConnection->table($table)->whereIn('id', $this->created[$table])->delete();
                }
            }
        }

        DB::setDefaultConnection($this->previousDefaultConnection ?? 'sqlite');
        DB::purge('organization_test');

        parent::tearDown();
    }

    public function test_employee_relations_and_archive_preserve_reporting_and_team_history(): void
    {
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $startedAt = CarbonImmutable::now('UTC')->subDays(2)->startOfSecond();
        $teamMembership = app(TeamMembershipService::class)->assign(
            $employee->id,
            $organization['team']->id,
            'primary',
            $startedAt,
        );
        $reporting = app(ReportingRelationshipService::class)->assign(
            $employee->id,
            $manager->id,
            'primary',
            $startedAt,
        );

        $archivedAt = CarbonImmutable::now('UTC')->subMinute();
        [$session, $interval] = DB::transaction(function () use ($employee, $archivedAt): array {
            $day = AttendanceDay::query()->create([
                'employee_id' => $employee->id,
                'work_date' => $archivedAt->setTimezone('Asia/Kolkata')->toDateString(),
                'work_timezone' => 'Asia/Kolkata',
            ]);
            $session = AttendanceSession::query()->create([
                'attendance_day_id' => $day->id,
                'employee_id' => $employee->id,
                'session_number' => 1,
                'check_in_at_utc' => $archivedAt->subHour(),
                'check_in_source' => 'manual_entry',
                'work_mode' => 'remote',
            ]);
            $interval = new AttendanceWorkModeInterval;
            $interval->forceFill([
                'attendance_day_id' => $day->id,
                'attendance_session_id' => $session->id,
                'employee_id' => $employee->id,
                'started_by_user_id' => $employee->user_id,
                'mode' => 'SYSTEM_WORK',
                'started_at_utc' => $archivedAt->subSeconds(30),
            ])->save();

            return [$session, $interval];
        });

        $this->assertTrue($employee->user->is($employee->user()->first()));
        $this->assertTrue($employee->designation->is($organization['designation']));
        $this->assertTrue($employee->department->is($organization['department']));
        $this->assertTrue($employee->office->is($organization['office']));
        $this->assertTrue($organization['department']->employees->contains('id', $employee->id));
        $this->assertTrue($organization['team']->employees->contains('id', $employee->id));
        $this->assertTrue($teamMembership->employee->is($employee));
        $this->assertTrue($teamMembership->team->is($organization['team']));
        $this->assertTrue($reporting->employee->is($employee));
        $this->assertTrue($reporting->reportsTo->is($manager));
        $this->assertTrue($employee->reportsToEmployees->contains('id', $manager->id));
        $this->assertTrue($manager->directReports->contains('id', $employee->id));

        $archived = app(EmployeeArchiveService::class)->archive($employee->id, $archivedAt);

        $this->assertSame('archived', $archived->status);
        $this->assertNotNull($archived->archived_at);
        $this->assertNotNull($archived->employment_ended_at);
        $this->assertSame('ended', $teamMembership->fresh()->status);
        $this->assertSame('ended', $reporting->fresh()->status);
        $this->assertSame('disabled', $employee->user()->withTrashed()->firstOrFail()->account_status);
        $this->assertSame('account_inactive', $interval->fresh()->ended_reason);
        $this->assertSame($archivedAt->format('Y-m-d H:i:s.u'), $interval->fresh()->ended_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertNull($interval->fresh()->ended_by_user_id);
        $this->assertNull($session->fresh()->check_out_at_utc);
        $this->assertTrue(Employee::query()->whereKey($employee->id)->exists());
        $this->assertFalse($employee->fresh()->teams()->exists());
        $this->assertFalse($employee->fresh()->reportsToEmployees()->exists());

        try {
            $employee->delete();
            $this->fail('Historical employee records must be protected from hard deletion.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_invitations_are_authorized_hashed_single_use_and_reissuable(): void
    {
        $organization = $this->createOrganization();
        $issuerEmployee = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $employee->user->forceFill(['password' => Hash::make('InitialPendingPassword!123')])->save();
        $this->assertFalse($employee->user->fresh()->canAuthenticate());
        $this->postJson('/login', [
            'email' => $employee->user->email,
            'password' => 'InitialPendingPassword!123',
        ])->assertUnprocessable();
        $issuer = $issuerEmployee->user;
        $issuer->account_status = 'active';
        $issuer->must_change_password = false;
        $issuer->email_verified_at = now('UTC');
        $issuer->save();
        $service = app(EmployeeInvitationService::class);

        try {
            $service->issue($issuer, $employee->id, CarbonImmutable::now('UTC')->addDay());
            $this->fail('Issuer without permission must be denied.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $permission = Permission::query()->firstOrCreate(['name' => 'employees.invite', 'guard_name' => 'web']);
        $createdPermission = $permission->wasRecentlyCreated;
        $role = Role::query()->create(['name' => 'Invitation issuer '.$this->suffix(), 'guard_name' => 'web']);
        $otherRole = Role::query()->create(['name' => 'Invitation secondary '.$this->suffix(), 'guard_name' => 'web']);
        $adminRole = Role::query()->firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $createdAdminRole = $adminRole->wasRecentlyCreated;
        $adminHadPermission = $adminRole->hasPermissionTo($permission);

        try {
            $role->givePermissionTo($permission);
            $adminRole->givePermissionTo($permission);
            $issuer->assignRole($role, $otherRole, $adminRole);
            $this->assertCount(3, $issuer->fresh()->roles);
            $this->selectWorkspaceForTest($issuer->fresh(), 'Admin');

            $staleIssuer = $issuer->fresh();
            $issuer->account_status = 'suspended';
            $issuer->save();
            try {
                $service->issue($staleIssuer, $employee->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('A suspended issuer must not be able to use stale model state.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $issuer->account_status = 'active';
            $issuer->save();

            $first = $service->issue($issuer->fresh(), $employee->id, CarbonImmutable::now('UTC')->addDay());
            $this->assertNotSame($first['token'], $first['invitation']->getRawOriginal('token_hash'));
            $this->assertSame(hash('sha256', $first['token']), $first['invitation']->getRawOriginal('token_hash'));
            $this->assertSame($issuer->id, $first['invitation']->issuer->id);
            $this->assertTrue($employee->invitations->contains('id', $first['invitation']->id));

            $second = $service->issue($issuer->fresh(), $employee->id, CarbonImmutable::now('UTC')->addDay());
            $this->assertSame('cancelled', $first['invitation']->fresh()->status);
            $this->assertNotNull($first['invitation']->fresh()->cancelled_at);
            $this->assertSame(1, EmployeeInvitation::query()->where('employee_id', $employee->id)->where('status', 'pending')->count());

            $reissueEmployee = $this->createEmployee($organization['designation'], $organization['office']);
            $toReissue = $service->issue($issuer->fresh(), $reissueEmployee->id, CarbonImmutable::now('UTC')->addDay());
            $reissued = $service->reissue($issuer->fresh(), $toReissue['invitation']->id, CarbonImmutable::now('UTC')->addDays(2));
            $this->assertSame('cancelled', $toReissue['invitation']->fresh()->status);
            $this->assertSame('pending', $reissued['invitation']->fresh()->status);
            $this->assertNotSame($toReissue['token'], $reissued['token']);
            $this->assertSame(1, EmployeeInvitation::query()->where('employee_id', $reissueEmployee->id)->where('status', 'pending')->count());

            try {
                $service->accept($toReissue['token'], 'Valid!Password123456');
                $this->fail('A superseded token must not activate its account.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $service->cancel($issuer->fresh(), $reissued['invitation']->id);

            $this->assertQueryRejected(fn () => DB::table('employee_invitations')->insert([
                'employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'issued_by_user_id' => $issuer->id,
                'recipient_email' => $employee->user->email,
                'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
                'status' => 'pending',
                'expires_at' => CarbonImmutable::now('UTC')->addDay(),
                'created_at' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ]));

            try {
                $service->accept($first['token'], 'Valid!Password123456');
                $this->fail('Cancelled invitation must not activate an account.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $secondEmployee = $this->createEmployee($organization['designation'], $organization['office']);
            $expiring = $service->issue($issuer->fresh(), $secondEmployee->id, CarbonImmutable::now('UTC')->addDay());
            DB::table('employee_invitations')->where('id', $expiring['invitation']->id)->update([
                'created_at' => CarbonImmutable::now('UTC')->subDays(2),
                'expires_at' => CarbonImmutable::now('UTC')->subDay(),
            ]);
            try {
                $service->accept($expiring['token'], 'Valid!Password123456');
                $this->fail('Expired invitation must not activate an account.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame('pending', $secondEmployee->user->fresh()->account_status);
            $this->assertSame('cancelled', $service->cancel($issuer->fresh(), $expiring['invitation']->id)->status);

            $this->postJson('/api/v1/invitations/activate', [
                'token' => $second['token'],
                'password' => 'weak',
                'password_confirmation' => 'weak',
            ])->assertUnprocessable()->assertJsonValidationErrors('password');
            $this->postJson('/api/v1/invitations/activate', [
                'token' => $second['token'],
                'password' => 'Valid!Password123456',
                'password_confirmation' => 'Different!Password123456',
            ])->assertUnprocessable()->assertJsonValidationErrors('password');
            $this->assertSame('pending', $second['invitation']->fresh()->status);

            $accepted = $service->accept($second['token'], 'Valid!Password123456');
            $this->assertSame('accepted', $accepted->status);
            $this->assertNotNull($accepted->accepted_at);
            $this->assertSame('active', $employee->user->fresh()->account_status);
            $this->assertTrue(Hash::check('Valid!Password123456', $employee->user->fresh()->password));
            $this->assertNotNull($employee->user->fresh()->email_verified_at);
            $this->assertTrue($employee->user->fresh()->canAuthenticate());
            $this->assertGuest('web');
            $this->assertSame(0, DB::table('sessions')->where('user_id', $employee->user_id)->count());
            $this->postJson('/login', [
                'email' => $employee->user->email,
                'password' => 'Valid!Password123456',
                'location' => [
                    'latitude' => 19.076,
                    'longitude' => 72.8777,
                    'accuracy_meters' => 20,
                    'captured_at' => now('UTC')->toIso8601String(),
                ],
            ])->assertOk();
            $this->assertAuthenticatedAs($employee->user->fresh(), 'web');

            try {
                $service->accept($second['token'], 'Valid!Password123456');
                $this->fail('Consumed invitation must not be accepted twice.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $this->assertQueryRejected(fn () => DB::table('employee_invitations')->insert([
                'employee_id' => $secondEmployee->id,
                'user_id' => $employee->user_id,
                'issued_by_user_id' => $issuer->id,
                'recipient_email' => $employee->user->email,
                'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
                'status' => 'pending',
                'expires_at' => CarbonImmutable::now('UTC')->addDay(),
                'created_at' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ]));
        } finally {
            $role->delete();
            $otherRole->delete();
            if ($createdAdminRole) {
                $adminRole->delete();
            }
            if (! $adminHadPermission && $adminRole->exists) {
                $adminRole->revokePermissionTo($permission);
            }
            if ($createdPermission) {
                $permission->delete();
            }
        }
    }

    public function test_invitation_issuance_requires_admin_or_a_scoped_manager_with_permission(): void
    {
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $directReport = $this->createEmployee($organization['designation'], $organization['office']);
        $outOfScope = $this->createEmployee($organization['designation'], $organization['office']);
        $permission = Permission::query()->firstOrCreate(['name' => 'employees.invite', 'guard_name' => 'web']);
        $createdPermission = $permission->wasRecentlyCreated;
        $role = Role::query()->firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        $managerHadPermission = $role->hasPermissionTo($permission);
        $role->givePermissionTo($permission);
        $employeeRole = null;
        $employeeHadPermission = false;
        $manager->user->forceFill([
            'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
        ])->save();
        $manager->user->assignRole($role);
        $this->selectWorkspaceForTest($manager->user->fresh(), 'Manager');
        app(ReportingRelationshipService::class)->assign(
            $directReport->id,
            $manager->id,
            'primary',
            CarbonImmutable::now('UTC')->subMinute(),
        );

        try {
            $service = app(EmployeeInvitationService::class);
            $issued = $service->issue($manager->user->fresh(), $directReport->id, CarbonImmutable::now('UTC')->addDay());
            $this->assertSame('pending', $issued['invitation']->status);
            $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $manager->user->id)
                ->where('category', 'onboarding')->where('reference_type', 'employee_invitation')
                ->where('reference_id', $issued['invitation']->id)->where('channel', 'in_app')->count());

            try {
                $service->issue($manager->user->fresh(), $outOfScope->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('Managers must not invite outside their active direct report scope.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $deliveredEvent = null;
            Event::listen(EmployeeInvitationIssued::class, function (EmployeeInvitationIssued $event) use (&$deliveredEvent): void {
                $deliveredEvent = $event;
            });
            config([
                'app.invitation_url' => 'https://portal.example.test/activate',
                'mail.default' => 'smtp',
            ]);
            $authenticatedManager = $manager->user->fresh();
            $authenticatedManager->withAccessToken(new TransientToken($authenticatedManager));
            Auth::guard('sanctum')->setUser($authenticatedManager);
            $this->postJson('/api/v1/employee-invitations', ['employee_id' => $outOfScope->id])
                ->assertUnprocessable();
            $apiResponse = $this->postJson('/api/v1/employee-invitations', ['employee_id' => $directReport->id], ['Host' => 'untrusted.example.test'])
                ->assertCreated()
                ->assertJsonMissingPath('data.token');
            $this->assertInstanceOf(EmployeeInvitationIssued::class, $deliveredEvent);
            $this->assertSame($apiResponse->json('data.id'), $deliveredEvent->invitation->id);
            $this->assertSame('https://portal.example.test/activate', config('app.invitation_url'));
            $this->assertSame(
                hash('sha256', $deliveredEvent->token),
                DB::table('employee_invitations')->where('id', $deliveredEvent->invitation->id)->value('token_hash'),
            );

            $employeeRole = Role::query()->firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
            $employeeHadPermission = $employeeRole->hasPermissionTo($permission);
            $employeeRole->givePermissionTo($permission);
            $employeeUser = $outOfScope->user;
            $employeeUser->forceFill([
                'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
            ])->save();
            $employeeUser->assignRole($employeeRole);
            $this->selectWorkspaceForTest($employeeUser->fresh(), 'Employee');

            try {
                $service->issue($employeeUser->fresh(), $directReport->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('An employee role must not issue invitations even when granted the permission.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $manager->user->forceFill(['two_factor_confirmed_at' => now('UTC')])->save();
            $this->selectWorkspaceForTest($manager->user->fresh(), 'Manager');

            try {
                $service->issue($manager->user->fresh(), $directReport->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('An account blocked by pending MFA must not issue invitations.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $audit = DB::table('audit_logs')->where('entity_type', 'employee_invitation')->where('entity_id', $issued['invitation']->id)->first();
            $this->assertNotNull($audit);
            $this->assertSame('invitation.issued', $audit->action);
            $this->assertStringNotContainsString($issued['token'], json_encode([$audit->before_state, $audit->after_state]));
        } finally {
            if (! $managerHadPermission) {
                $role->revokePermissionTo($permission);
            }
            if ($employeeRole !== null && ! $employeeHadPermission) {
                $employeeRole->revokePermissionTo($permission);
            }
            if ($createdPermission) {
                $permission->delete();
            }
        }
    }

    public function test_scoped_authorization_uses_active_workspace_and_temporal_employee_scope(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tableCount = $this->testConnection->selectOne(
            "SELECT COUNT(*) AS table_count FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
        );
        $this->assertSame(129, (int) $tableCount->table_count);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $directReport = $this->createEmployee($organization['designation'], $organization['office']);
        $indirectReport = $this->createEmployee($organization['designation'], $organization['office']);
        $teammate = $this->createEmployee($organization['designation'], $organization['office']);
        $expiredReport = $this->createEmployee($organization['designation'], $organization['office']);
        $unrelated = $this->createEmployee($organization['designation'], $organization['office']);

        $managerUser = $manager->user;
        $managerUser->forceFill([
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now('UTC'),
        ])->save();
        $managerRole = Role::findByName('Manager', 'web');
        $employeeRole = Role::findByName('Employee', 'web');
        $managerUser->assignRole($managerRole, $employeeRole);

        $from = CarbonImmutable::now('UTC')->subMinute();
        app(ReportingRelationshipService::class)->assign($directReport->id, $manager->id, 'primary', $from);
        app(ReportingRelationshipService::class)->assign($indirectReport->id, $directReport->id, 'primary', $from);
        app(ReportingRelationshipService::class)->assign(
            $expiredReport->id,
            $manager->id,
            'primary',
            CarbonImmutable::now('UTC')->subDays(2),
            CarbonImmutable::now('UTC')->subDay(),
        );
        app(TeamMembershipService::class)->assign($manager->id, $organization['team']->id, 'primary', $from);
        app(TeamMembershipService::class)->assign($teammate->id, $organization['team']->id, 'secondary', $from);

        $scope = app(EmployeeScopedAuthorization::class);
        $this->selectWorkspaceForTest($managerUser, 'Employee');
        $this->assertFalse($scope->hasPermission($managerUser, 'wfh.requests.decide'));
        $this->assertSame([], $scope->employees($managerUser, 'wfh.requests.decide', ['direct_reports'])->pluck('employees.id')->all());

        $this->selectWorkspaceForTest($managerUser, 'Manager');
        $directIds = $scope->employees($managerUser, 'wfh.requests.decide', ['direct_reports'])->pluck('employees.id')->map(intval(...))->all();
        $this->assertContains($directReport->id, $directIds);
        $this->assertNotContains($indirectReport->id, $directIds);
        $this->assertNotContains($expiredReport->id, $directIds);
        $this->assertNotContains($unrelated->id, $directIds);
        $this->assertTrue(Gate::forUser($managerUser)->allows('view', [$directReport, 'wfh.requests.decide', ['direct_reports']]));
        $this->assertFalse(Gate::forUser($managerUser)->allows('view', [$unrelated, 'wfh.requests.decide', ['direct_reports']]));

        $indirectIds = $scope->employees($managerUser, 'wfh.requests.decide', ['indirect_reports'])->pluck('employees.id')->map(intval(...))->all();
        $this->assertContains($indirectReport->id, $indirectIds);
        $this->assertNotContains($directReport->id, $indirectIds);
        $this->assertSame([$manager->id], $scope->employees($managerUser, 'wfh.requests.manage-own', ['self'])->pluck('employees.id')->map(intval(...))->all());

        $teamIds = $scope->employees($managerUser, 'wfh.requests.decide', ['shared_teams'])->pluck('employees.id')->map(intval(...))->all();
        $this->assertContains($teammate->id, $teamIds);
        $this->assertNotContains($unrelated->id, $teamIds);

        $plan = $this->testConnection->select(
            'EXPLAIN SELECT employee_id FROM reporting_relationships WHERE reports_to_employee_id = ? AND relationship_type = ? AND status = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [$manager->id, 'primary', 'active', $from, $from],
        );
        $this->assertSame('reporting_manager_status_from_index', $plan[0]->key);

        $teamPlan = $this->testConnection->select(
            'EXPLAIN SELECT employee_id FROM team_members WHERE team_id = ? AND status = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [$organization['team']->id, 'active', $from, $from],
        );
        $this->assertSame('team_members_team_status_from_index', $teamPlan[0]->key);

        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $manager->id,
            'reports_to_employee_id' => $indirectReport->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => $from,
            'effective_to' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->assertSame([], $scope->employees($managerUser, 'wfh.requests.decide', ['indirect_reports'])->pluck('employees.id')->all());

        $this->selectWorkspaceForTest($managerUser, 'Manager');
        $managerUser->removeRole($managerRole);
        $this->assertFalse($scope->hasPermission($managerUser->fresh(), 'wfh.requests.decide'));
        $this->assertSame([], $scope->employees($managerUser->fresh(), 'wfh.requests.decide', ['organization'])->pluck('employees.id')->all());
    }

    public function test_invitation_api_fails_closed_without_trusted_delivery_contract(): void
    {
        $organization = $this->createOrganization();
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $request = Request::create('/api/v1/employee-invitations', 'POST', [
            'employee_id' => $employee->id,
        ]);
        $request->setUserResolver(static fn (): User => new User);
        config(['app.invitation_url' => null, 'mail.default' => 'array']);

        try {
            app(EmployeeInvitationController::class)->store($request, app(EmployeeInvitationService::class));
            $this->fail('Invitation issuance must fail when its trusted email integration is missing.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }

        $this->assertSame(0, EmployeeInvitation::query()->where('employee_id', $employee->id)->count());
    }

    public function test_concurrent_invitation_inserts_allow_only_one_pending_record(): void
    {
        $organization = $this->createOrganization();
        $issuer = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'][PDO::MYSQL_ATTR_SSL_CA] = getenv('ORG_TEST_DB_SSL_CA');
            $connection['options'][PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
            Illuminate\Support\Facades\DB::purge('mysql');
            try {
                $now = Carbon\CarbonImmutable::now('UTC');
                Illuminate\Support\Facades\DB::table('employee_invitations')->insert([
                    'employee_id' => (int) getenv('TEST_INVITE_EMPLOYEE_ID'),
                    'user_id' => (int) getenv('TEST_INVITE_USER_ID'),
                    'issued_by_user_id' => (int) getenv('TEST_INVITE_ISSUER_ID'),
                    'recipient_email' => getenv('TEST_INVITE_EMAIL'),
                    'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
                    'status' => 'pending',
                    'expires_at' => $now->addDay(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                echo 'created';
            } catch (Illuminate\Database\QueryException) {
                echo 'rejected';
            } catch (Throwable) {
                echo 'failed';
                exit(1);
            }
            PHP;

        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_INVITE_EMPLOYEE_ID'] = (string) $employee->id;
        $environment['TEST_INVITE_USER_ID'] = (string) $employee->user_id;
        $environment['TEST_INVITE_ISSUER_ID'] = (string) $issuer->user_id;
        $environment['TEST_INVITE_EMAIL'] = $employee->user->email;
        $processes = [];

        for ($i = 0; $i < 2; $i++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr);
            $this->assertSame(0, proc_close($process));
            $outcomes[] = trim($stdout);
        }

        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(1, DB::table('employee_invitations')->where('employee_id', $employee->id)->where('status', 'pending')->count());
    }

    public function test_concurrent_activation_requests_consume_invitation_once_on_isolated_mysql(): void
    {
        $organization = $this->createOrganization();
        $issuerEmployee = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $issuer = $issuerEmployee->user;
        $issuer->forceFill([
            'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
        ])->save();
        $permission = Permission::query()->firstOrCreate(['name' => 'employees.invite', 'guard_name' => 'web']);
        $createdPermission = $permission->wasRecentlyCreated;
        $adminRole = Role::query()->firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $issuer->assignRole($adminRole);
        $adminHadPermission = $adminRole->hasPermissionTo($permission);
        $adminRole->givePermissionTo($permission);
        $employeeRole = Role::query()->firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $employee->user->assignRole($employeeRole);
        $this->selectWorkspaceForTest($issuer->fresh(), 'Admin');
        $employee->user->forceFill([
            'two_factor_secret' => 'preserved-mfa-secret',
            'two_factor_recovery_codes' => 'preserved-recovery-codes',
            'two_factor_confirmed_at' => now('UTC'),
            'remember_token' => 'old-remember-token',
        ])->save();
        $issued = app(EmployeeInvitationService::class)->issue(
            $issuer->fresh(), $employee->id, CarbonImmutable::now('UTC')->addDay(),
        );
        $preActivationSession = 'activation-session-'.bin2hex(random_bytes(8));
        DB::table('sessions')->insert([
            'id' => $preActivationSession, 'user_id' => $employee->user_id, 'payload' => 'test', 'last_activity' => time(),
        ]);
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class,
            'tokenable_id' => $employee->user_id,
            'name' => 'activation-test',
            'token' => hash('sha256', bin2hex(random_bytes(32))),
            'abilities' => '["*"]',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        try {
            $worker = <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                    || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                    exit(2);
                }
                $connection = config('database.connections.mysql');
                $connection['host'] = getenv('ORG_TEST_DB_HOST');
                $connection['port'] = getenv('ORG_TEST_DB_PORT');
                $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
                $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
                $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
                $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
                config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
                app('db')->purge('mysql');
                $identity = app('db')->connection()->selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
                if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                    || empty(app('db')->connection()->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                    exit(3);
                }
                echo "READY\n";
                flush();
                fgets(STDIN);
                $request = Illuminate\Http\Request::create('/api/v1/invitations/activate', 'POST', [
                    'token' => getenv('TEST_INVITATION_TOKEN'),
                    'password' => getenv('TEST_ACTIVATION_PASSWORD'),
                    'password_confirmation' => getenv('TEST_ACTIVATION_PASSWORD'),
                ], [], [], ['HTTP_ACCEPT' => 'application/json']);
                $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
                echo $response->getStatusCode();
                $app->make(Illuminate\Contracts\Http\Kernel::class)->terminate($request, $response);
                PHP;

            $environment = getenv();
            $this->assertIsArray($environment);
            $environment['TEST_INVITATION_TOKEN'] = $issued['token'];
            $workers = [];
            foreach (['FirstActivationPassword!123', 'SecondActivationPassword!123'] as $password) {
                $environment['TEST_ACTIVATION_PASSWORD'] = $password;
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes, $password];
            }

            $ready = [];
            foreach ($workers as [, $pipes]) {
                stream_set_timeout($pipes[1], 15);
                $ready[] = trim((string) fgets($pipes[1]));
            }
            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
            }

            $outcomes = [];
            foreach ($workers as $index => [$process, $pipes, $password]) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('READY', $ready[$index], 'An activation worker did not connect to the verified isolated MySQL database.');
                $this->assertSame('', $stderr, 'An activation worker emitted an error.');
                $this->assertSame(0, proc_close($process), 'An activation worker failed.');
                $outcomes[$password] = trim($stdout);
            }

            $this->assertEqualsCanonicalizing(['200', '422'], array_values($outcomes));
            $winner = array_search('200', $outcomes, true);
            $loser = array_search('422', $outcomes, true);
            $activated = $employee->user->fresh();
            $this->assertTrue(Hash::check($winner, $activated->password));
            $this->assertFalse(Hash::check($loser, $activated->password));
            $this->assertSame('active', $activated->account_status);
            $this->assertFalse($activated->must_change_password);
            $this->assertNotNull($activated->email_verified_at);
            $this->assertSame('preserved-mfa-secret', $activated->two_factor_secret);
            $this->assertSame('preserved-recovery-codes', $activated->two_factor_recovery_codes);
            $this->assertNotNull($activated->two_factor_confirmed_at);
            $this->assertNotSame('old-remember-token', $activated->getRememberToken());
            $this->assertFalse($activated->canAuthenticate());
            $this->assertSame(['Employee'], $activated->roles()->pluck('name')->all());
            $this->assertSame('accepted', $issued['invitation']->fresh()->status);
            $this->assertSame('invitation.accepted', DB::table('audit_logs')->where('entity_id', $issued['invitation']->id)->where('action', 'invitation.accepted')->value('action'));
            $this->assertSame(0, DB::table('sessions')->where('id', $preActivationSession)->count());
            $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $activated->id)->count());
        } finally {
            if (! $adminHadPermission) {
                $adminRole->revokePermissionTo($permission);
            }
            if ($createdPermission) {
                $permission->delete();
            }
        }
    }

    public function test_multi_level_reporting_and_temporal_reassignment_reject_cycles(): void
    {
        $organization = $this->createOrganization();
        $first = $this->createEmployee($organization['designation'], $organization['office']);
        $second = $this->createEmployee($organization['designation'], $organization['office']);
        $third = $this->createEmployee($organization['designation'], $organization['office']);
        $fourth = $this->createEmployee($organization['designation'], $organization['office']);
        $service = app(ReportingRelationshipService::class);
        $start = CarbonImmutable::now('UTC')->subDays(3)->startOfSecond();

        $firstToSecond = $service->assign($first->id, $second->id, 'primary', $start);
        $secondToThird = $service->assign($second->id, $third->id, 'primary', $start);
        $matrix = $service->assign($first->id, $fourth->id, 'matrix', $start);

        $this->assertSame('active', $firstToSecond->status);
        $this->assertSame('active', $secondToThird->status);
        $this->assertSame('active', $matrix->status);
        $this->assertCount(2, $first->fresh()->reportsToEmployees);
        $this->assertTrue($third->fresh()->directReports->contains('id', $second->id));

        try {
            $service->assign($third->id, $first->id, 'primary', $start);
            $this->fail('A multi-level reporting cycle must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->assign($first->id, $first->id, 'matrix', $start);
            $this->fail('Self-reporting must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $futureStart = CarbonImmutable::now('UTC')->addDays(2)->startOfSecond();
        $reassignment = $service->assign($first->id, $third->id, 'primary', $futureStart);

        $this->assertSame('scheduled', $reassignment->status);
        $currentAssignment = $firstToSecond->fresh();
        $this->assertSame('active', $currentAssignment->status);
        $this->assertTrue($currentAssignment->effective_to->equalTo($futureStart));
        $this->assertFalse(ReportingRelationship::query()->effectiveAt($futureStart)->whereKey($currentAssignment->id)->exists());
        $this->assertTrue(ReportingRelationship::query()->effectiveAt($futureStart)->whereKey($reassignment->id)->exists());
        $this->assertSame($second->id, $first->fresh()->reportsToEmployees()->whereKey($second->id)->value('employees.id'));
    }

    public function test_database_constraints_reject_duplicate_assignments_self_reporting_and_invalid_dates(): void
    {
        $organization = $this->createOrganization();
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $otherTeam = $this->createTeam($organization['department'], $organization['office']);
        $from = CarbonImmutable::now('UTC')->subDay()->startOfSecond();

        app(TeamMembershipService::class)->assign($employee->id, $organization['team']->id, 'primary', $from);
        app(ReportingRelationshipService::class)->assign($employee->id, $manager->id, 'primary', $from);

        $this->assertQueryRejected(fn () => DB::table('team_members')->insert([
            'employee_id' => $employee->id,
            'team_id' => $otherTeam->id,
            'membership_type' => 'primary',
            'status' => 'active',
            'effective_from' => $from->addSecond(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryRejected(fn () => DB::table('reporting_relationships')->insert([
            'employee_id' => $employee->id,
            'reports_to_employee_id' => $manager->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => $from->addSecond(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryRejected(fn () => DB::table('reporting_relationships')->insert([
            'employee_id' => $employee->id,
            'reports_to_employee_id' => $employee->id,
            'relationship_type' => 'matrix',
            'status' => 'active',
            'effective_from' => $from,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryRejected(fn () => DB::table('team_members')->insert([
            'employee_id' => $employee->id,
            'team_id' => $otherTeam->id,
            'membership_type' => 'secondary',
            'status' => 'active',
            'effective_from' => $from,
            'effective_to' => $from,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        try {
            app(TeamMembershipService::class)->assign($employee->id, $organization['team']->id, 'primary', $from);
            $this->fail('Overlapping primary team membership must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_temporal_indexes_and_runtime_tls_privileges_are_available(): void
    {
        $plans = DB::select(
            'EXPLAIN SELECT id FROM reporting_relationships WHERE employee_id = ? AND status IN (?, ?) AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [1, 'active', 'scheduled', now('UTC'), now('UTC')],
        );
        $this->assertNotEmpty($plans);
        $this->assertStringContainsString('reporting_employee_status_from_index', (string) $plans[0]->possible_keys);
        $this->assertTrue(config('database.connections.organization_test.options')[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]);
    }

    public function test_concurrent_reporting_updates_cannot_create_a_cycle(): void
    {
        $organization = $this->createOrganization();
        $first = $this->createEmployee($organization['designation'], $organization['office']);
        $second = $this->createEmployee($organization['designation'], $organization['office']);
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'][PDO::MYSQL_ATTR_SSL_CA] = getenv('ORG_TEST_DB_SSL_CA');
            $connection['options'][PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
            Illuminate\Support\Facades\DB::purge('mysql');
            try {
                usleep(random_int(100000, 300000));
                app(App\Services\Employees\ReportingRelationshipService::class)->assign(
                    (int) getenv('TEST_REPORTING_EMPLOYEE_ID'),
                    (int) getenv('TEST_REPORTING_MANAGER_ID'),
                    'primary',
                    Carbon\CarbonImmutable::parse(getenv('TEST_REPORTING_START'), 'UTC'),
                );
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable) {
                echo 'failed';
                exit(1);
            }
            PHP;

        $environment = getenv();
        $this->assertIsArray($environment);
        $start = CarbonImmutable::now('UTC')->subSeconds(2)->startOfSecond()->format('Y-m-d H:i:s');
        $assignments = [
            [$first->id, $second->id],
            [$second->id, $first->id],
        ];
        $processes = [];

        foreach ($assignments as [$employeeId, $managerId]) {
            $processEnvironment = $environment;
            $processEnvironment['TEST_REPORTING_EMPLOYEE_ID'] = (string) $employeeId;
            $processEnvironment['TEST_REPORTING_MANAGER_ID'] = (string) $managerId;
            $processEnvironment['TEST_REPORTING_START'] = $start;
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-r', $worker],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $processEnvironment,
            );

            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame('', $stderr);
            $this->assertSame(0, $exitCode);
            $outcomes[] = trim($stdout);
        }

        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(
            1,
            DB::table('reporting_relationships')
                ->whereIn('employee_id', [$first->id, $second->id])
                ->whereIn('reports_to_employee_id', [$first->id, $second->id])
                ->where('status', 'active')
                ->count(),
        );
    }

    private function createOrganization(): array
    {
        $department = Department::query()->create([
            'code' => $this->code('DEP'),
            'name' => 'Test Department '.$this->suffix(),
        ]);
        $this->created['departments'][] = $department->id;

        $designation = $department->designations()->create([
            'code' => $this->code('DSG'),
            'name' => 'Test Designation '.$this->suffix(),
        ]);
        $this->created['designations'][] = $designation->id;

        $office = Office::query()->create([
            'code' => $this->code('OFF'),
            'name' => 'Test Office '.$this->suffix(),
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
        ]);
        $this->created['offices'][] = $office->id;

        $team = $this->createTeam($department, $office);

        return compact('department', 'designation', 'office', 'team');
    }

    private function createTeam(Department $department, Office $office): Team
    {
        $team = $department->teams()->create([
            'office_id' => $office->id,
            'code' => $this->code('TEM'),
            'name' => 'Test Team '.$this->suffix(),
        ]);
        $this->created['teams'][] = $team->id;

        return $team;
    }

    private function createEmployee(Designation $designation, Office $office): Employee
    {
        $user = User::query()->create([
            'name' => 'Synthetic test user',
            'email' => 'employee-'.$this->suffix().'@example.test',
            'password' => bin2hex(random_bytes(16)),
        ]);
        $this->created['users'][] = $user->id;

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => CarbonImmutable::now('UTC')->subDays(90)->toDateString(),
        ])->refresh();
        $this->created['employees'][] = $employee->id;

        return $employee;
    }

    private function assertQueryRejected(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('MySQL should reject data that violates an employee foundation constraint.');
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper($this->suffix());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}
