<?php

namespace Tests\Feature;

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
use App\Services\Employees\ReportingRelationshipService;
use App\Services\Employees\TeamMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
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
                $this->testConnection->table('reporting_relationships')
                    ->whereIn('employee_id', $employeeIds)
                    ->orWhereIn('reports_to_employee_id', $employeeIds)
                    ->delete();
                $this->testConnection->table('team_members')->whereIn('employee_id', $employeeIds)->delete();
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

        $archivedAt = CarbonImmutable::now('UTC')->subMinute();
        $archived = app(EmployeeArchiveService::class)->archive($employee->id, $archivedAt);

        $this->assertSame('archived', $archived->status);
        $this->assertNotNull($archived->archived_at);
        $this->assertNotNull($archived->employment_ended_at);
        $this->assertSame('ended', $teamMembership->fresh()->status);
        $this->assertSame('ended', $reporting->fresh()->status);
        $this->assertSame('disabled', $employee->user()->withTrashed()->firstOrFail()->account_status);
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
        $issuer = $issuerEmployee->user;
        $issuer->account_status = 'active';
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

        try {
            $role->givePermissionTo($permission);
            $issuer->assignRole($role, $otherRole);
            $this->assertCount(2, $issuer->fresh()->roles);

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

            $accepted = $service->accept($second['token'], 'Valid!Password123456');
            $this->assertSame('accepted', $accepted->status);
            $this->assertNotNull($accepted->accepted_at);
            $this->assertSame('active', $employee->user->fresh()->account_status);
            $this->assertTrue(Hash::check('Valid!Password123456', $employee->user->fresh()->password));
            $this->assertNotNull($employee->user->fresh()->email_verified_at);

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
            if ($createdPermission) {
                $permission->delete();
            }
        }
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
        $this->assertSame('ended', $firstToSecond->fresh()->status);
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
