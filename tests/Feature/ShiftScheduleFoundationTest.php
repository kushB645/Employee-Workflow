<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Shifts\WorkScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShiftScheduleFoundationTest extends TestCase
{
    private ?object $connection = null;

    private ?string $previousConnection = null;

    private array $created = ['employees' => [], 'users' => [], 'departments' => [], 'designations' => [], 'teams' => [], 'shifts' => [], 'schedules' => [], 'assignments' => [], 'team_members' => [], 'roles' => [], 'permissions' => []];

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

        $this->previousConnection = config('database.default');
        config(['database.connections.shift_test' => [
            'driver' => 'mysql', 'host' => $settings['host'], 'port' => $settings['port'],
            'database' => $settings['database'], 'username' => $settings['username'], 'password' => $settings['password'],
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('shift_test');
        DB::setDefaultConnection('shift_test');
        $this->connection = DB::connection('shift_test');

        $identity = $this->connection->selectOne('SELECT DATABASE() db, CURRENT_USER() account');
        $this->assertSame($settings['database'], $identity->db);
        $this->assertNotSame('eev_workforce', $identity->db);
        $this->assertNotSame('eev_app', explode('@', $identity->account)[0]);
        $cipher = $this->connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null);
        foreach (['shifts', 'weekly_work_schedules', 'weekly_work_schedule_days', 'employee_shift_assignments'] as $table) {
            $this->assertTrue(Schema::connection('shift_test')->hasTable($table), "Missing isolated test table {$table}.");
        }
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            if ($this->created['employees'] !== []) {
                $this->connection->table('employee_shift_assignments')->whereIn('employee_id', $this->created['employees'])->delete();
            }
            if ($this->created['assignments'] !== []) {
                $this->connection->table('employee_shift_assignments')->whereIn('id', $this->created['assignments'])->delete();
            }
            if ($this->created['schedules'] !== []) {
                $this->connection->table('weekly_work_schedule_days')->whereIn('weekly_work_schedule_id', $this->created['schedules'])->delete();
                $this->connection->table('weekly_work_schedules')->whereIn('id', $this->created['schedules'])->delete();
            }
            if ($this->created['shifts'] !== []) {
                $this->connection->table('shifts')->whereIn('id', $this->created['shifts'])->delete();
            }
            if ($this->created['employees'] !== []) {
                $this->connection->table('team_members')->whereIn('employee_id', $this->created['employees'])->delete();
                $this->connection->table('employees')->whereIn('id', $this->created['employees'])->delete();
            }
            foreach (['teams', 'designations', 'departments', 'users', 'roles', 'permissions'] as $table) {
                if ($this->created[$table] !== []) {
                    $this->connection->table($table)->whereIn('id', $this->created[$table])->delete();
                }
            }
        }
        DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
        DB::purge('shift_test');
        parent::tearDown();
    }

    public function test_shift_versions_weekly_offs_history_and_assignment_validation(): void
    {
        $service = app(WorkScheduleService::class);
        $admin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('north');
        $employee = $this->createEmployee($department['designation'], 'shift-target');

        $shift = $service->createShift($admin, [
            'code' => 'DAY', 'version' => 1, 'name' => 'Day shift', 'start_time' => '09:00', 'end_time' => '17:00',
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 10, 'departure_grace_minutes' => 5,
        ]);
        $this->created['shifts'][] = $shift->id;
        $shift = $service->publishShift($admin, $shift->id);
        $this->assertSame('published', $shift->status);

        $overnight = $service->createShift($admin, [
            'code' => 'NIGHT', 'version' => 1, 'name' => 'Night shift', 'start_time' => '22:00', 'end_time' => '06:00',
            'break_duration_minutes' => 45, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'][] = $overnight->id;
        $this->assertSame('published', $service->publishShift($admin, $overnight->id)->status);

        foreach ([
            ['code' => 'BAD-EQUAL', 'start_time' => '08:00', 'end_time' => '08:00', 'break_duration_minutes' => 0],
            ['code' => 'BAD-BREAK', 'start_time' => '09:00', 'end_time' => '10:00', 'break_duration_minutes' => 60],
        ] as $invalid) {
            try {
                $service->createShift($admin, $invalid + ['version' => 1, 'name' => $invalid['code'], 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0]);
                $this->fail('Invalid shift timing must be rejected.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $schedule = $service->createSchedule($admin, [
            'department_id' => $department['department']->id, 'code' => 'WEEK-A', 'version' => 1,
            'name' => 'North weekly schedule', 'timezone' => 'Asia/Kolkata',
        ]);
        $this->created['schedules'][] = $schedule->id;
        foreach (range(0, 6) as $day) {
            $off = in_array($day, [0, 6], true);
            $service->setDay($admin, $schedule->id, $day, $off, $off ? null : $shift->id);
        }
        $schedule = $service->publishSchedule($admin, $schedule->id);
        $this->assertSame(7, $schedule->days()->count());
        $this->assertSame(2, $schedule->days()->where('is_weekly_off', true)->count());

        $incomplete = $service->createSchedule($admin, [
            'department_id' => $department['department']->id, 'code' => 'WEEK-B', 'version' => 1,
            'name' => 'Incomplete schedule', 'timezone' => 'UTC',
        ]);
        $this->created['schedules'][] = $incomplete->id;
        try {
            $service->publishSchedule($admin, $incomplete->id);
            $this->fail('A schedule with missing weekdays must not publish.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        try {
            $service->createSchedule($admin, ['department_id' => $department['department']->id, 'code' => 'BAD-TZ', 'version' => 1, 'name' => 'Bad timezone', 'timezone' => 'Mars/Olympus']);
            $this->fail('Unknown timezone must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $from = CarbonImmutable::now('Asia/Kolkata')->addDays(30)->toDateString();
        $to = CarbonImmutable::parse($from, 'Asia/Kolkata')->addDays(30)->toDateString();
        $assignment = $service->assignEmployee($admin, $employee->id, $schedule->id, $from, $to);
        $this->created['assignments'][] = $assignment->id;
        $this->assertSame('scheduled', $assignment->status);
        $this->assertTrue($assignment->schedule->is($schedule));

        try {
            $service->assignEmployee($admin, $employee->id, $schedule->id, $from, $to);
            $this->fail('Duplicate overlapping assignment must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('archived', $service->archiveShift($admin, $shift->id)->status);
        $this->assertSame($shift->id, $schedule->days()->where('day_of_week', 1)->firstOrFail()->shift_id);
        try {
            $service->setDay($admin, $schedule->id, 1, false, $overnight->id);
            $this->fail('Published schedule history must be immutable.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_team_permissions_cannot_configure_or_assign_across_teams(): void
    {
        $service = app(WorkScheduleService::class);
        $department = $this->createDepartment('shared');
        $actor = $this->createEmployee($department['designation'], 'team-actor');
        $inTeam = $this->createEmployee($department['designation'], 'team-target');
        $otherTeam = $this->createEmployee($department['designation'], 'other-target');
        $teamOne = $this->createTeam($department['department'], 'one');
        $teamTwo = $this->createTeam($department['department'], 'two');
        $this->addToTeam($actor, $teamOne);
        $this->addToTeam($inTeam, $teamOne);
        $this->addToTeam($otherTeam, $teamTwo);
        $actorUser = $this->createAuthorizedUser(['schedules.manage.team'], $actor->user);

        $shift = $service->createShift($this->createAuthorizedUser(['schedules.manage.all']), [
            'code' => 'TEAM-DAY', 'version' => 1, 'name' => 'Team day', 'start_time' => '08:00', 'end_time' => '16:00',
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'][] = $shift->id;
        $service->publishShift($this->createAuthorizedUser(['schedules.manage.all']), $shift->id);

        $schedule = $service->createSchedule($actorUser, [
            'department_id' => $department['department']->id, 'team_id' => $teamOne->id, 'code' => 'TEAM-ONLY', 'version' => 1,
            'name' => 'Team one schedule', 'timezone' => 'UTC',
        ]);
        $this->created['schedules'][] = $schedule->id;
        foreach (range(0, 6) as $day) {
            $off = $day === 0 || $day === 6;
            $service->setDay($actorUser, $schedule->id, $day, $off, $off ? null : $shift->id);
        }
        $service->publishSchedule($actorUser, $schedule->id);

        $from = CarbonImmutable::now('UTC')->addDays(20)->toDateString();
        $assignment = $service->assignEmployee($actorUser, $inTeam->id, $schedule->id, $from);
        $this->created['assignments'][] = $assignment->id;
        try {
            $service->assignEmployee($actorUser, $otherTeam->id, $schedule->id, $from);
            $this->fail('Team scoped manager must not assign outside the configured team.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $globalAdmin = $this->createAuthorizedUser(['schedules.manage.all']);
        $teamTwoSchedule = $service->createSchedule($globalAdmin, [
            'department_id' => $department['department']->id, 'team_id' => $teamTwo->id, 'code' => 'TEAM-TWO', 'version' => 1,
            'name' => 'Team two schedule', 'timezone' => 'UTC',
        ]);
        $this->created['schedules'][] = $teamTwoSchedule->id;
        try {
            $service->setDay($actorUser, $teamTwoSchedule->id, 0, true, null);
            $this->fail('Team scoped manager must not modify another team schedule.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_concurrent_overlapping_assignments_are_serialized(): void
    {
        $service = app(WorkScheduleService::class);
        $suffix = bin2hex(random_bytes(4));
        $admin = $this->createAuthorizedUser(['schedules.manage.all']);
        $department = $this->createDepartment('concurrent-'.$suffix);
        $employee = $this->createEmployee($department['designation'], 'concurrent-'.$suffix);
        $shift = $service->createShift($admin, [
            'code' => 'CONCURRENT-'.$suffix, 'version' => 1, 'name' => 'Concurrent test shift', 'start_time' => '09:00', 'end_time' => '17:00',
            'break_duration_minutes' => 30, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
        ]);
        $this->created['shifts'][] = $shift->id;
        $service->publishShift($admin, $shift->id);
        $schedule = $service->createSchedule($admin, ['department_id' => $department['department']->id, 'code' => 'CONCURRENT-'.$suffix, 'version' => 1, 'name' => 'Concurrent schedule', 'timezone' => 'UTC']);
        $this->created['schedules'][] = $schedule->id;
        foreach (range(0, 6) as $day) {
            $off = $day === 0 || $day === 6;
            $service->setDay($admin, $schedule->id, $day, $off, $off ? null : $shift->id);
        }
        $service->publishSchedule($admin, $schedule->id);

        $env = getenv();
        $this->assertIsArray($env);
        $projectRoot = dirname(__DIR__, 2);
        $env['TEST_SHIFT_EMPLOYEE_ID'] = (string) $employee->id;
        $env['TEST_SHIFT_SCHEDULE_ID'] = (string) $schedule->id;
        $env['TEST_SHIFT_ACTOR_ID'] = (string) $admin->id;
        $env['TEST_SHIFT_DATE'] = CarbonImmutable::now('UTC')->addDays(40)->toDateString();
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            spl_autoload_register(function ($class) {
                foreach (['App\\' => __DIR__.'/app/', 'Tests\\' => __DIR__.'/tests/'] as $prefix => $base) {
                    if (str_starts_with($class, $prefix)) {
                        $file = $base.str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))).'.php';
                        if (is_file($file)) {
                            require_once $file;
                        }
                        return;
                    }
                }
            }, true, true);
            $projectRoot = getcwd();
            foreach ([
                'app/Models/User.php',
                'app/Models/Employee.php',
                'app/Models/Shift.php',
                'app/Models/WeeklyWorkSchedule.php',
                'app/Models/WeeklyWorkScheduleDay.php',
                'app/Models/EmployeeShiftAssignment.php',
                'app/Services/Shifts/ShiftTiming.php',
                'app/Services/Shifts/WorkScheduleService.php',
            ] as $relativePath) {
                require_once $projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            }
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
                app(App\Services\Shifts\WorkScheduleService::class)->assignEmployee(
                    App\Models\User::findOrFail((int) getenv('TEST_SHIFT_ACTOR_ID')),
                    (int) getenv('TEST_SHIFT_EMPLOYEE_ID'),
                    (int) getenv('TEST_SHIFT_SCHEDULE_ID'),
                    getenv('TEST_SHIFT_DATE'),
                );
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable $exception) {
                echo 'error:'.get_class($exception);
                exit(1);
            }
            PHP;

        $processes = [];
        for ($index = 0; $index < 2; $index++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $projectRoot, $env);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $outcomes[] = trim(stream_get_contents($pipes[1]));
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr);
            $exitCode = proc_close($process);
            $this->assertSame(0, $exitCode, 'Concurrent worker failed: '.trim($stderr).' '.trim(end($outcomes)));
        }
        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(1, EmployeeShiftAssignment::query()->where('employee_id', $employee->id)->whereIn('status', ['active', 'scheduled'])->count());
    }

    private function createDepartment(string $suffix): array
    {
        $department = Department::query()->create(['code' => 'DEP-'.strtoupper($suffix), 'name' => 'Department '.$suffix]);
        $designation = $department->designations()->create(['code' => 'DSG-'.strtoupper($suffix), 'name' => 'Designation '.$suffix]);
        $this->created['departments'][] = $department->id;
        $this->created['designations'][] = $designation->id;

        return compact('department', 'designation');
    }

    private function createTeam(Department $department, string $suffix): Team
    {
        $team = $department->teams()->create(['code' => 'TEAM-'.strtoupper($suffix), 'name' => 'Team '.$suffix]);
        $this->created['teams'][] = $team->id;

        return $team;
    }

    private function createEmployee(Designation $designation, string $suffix): Employee
    {
        $user = User::query()->create(['name' => 'Schedule test '.$suffix, 'email' => $suffix.'-'.bin2hex(random_bytes(3)).'@example.test', 'password' => bin2hex(random_bytes(16))]);
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'employee_number' => 'EMP-'.strtoupper(bin2hex(random_bytes(4))),
            'employment_started_at' => CarbonImmutable::now('UTC')->subMonths(6)->toDateString(),
        ]);
        $this->created['users'][] = $user->id;
        $this->created['employees'][] = $employee->id;

        return $employee;
    }

    private function addToTeam(Employee $employee, Team $team): void
    {
        $this->connection->table('team_members')->insert([
            'employee_id' => $employee->id, 'team_id' => $team->id, 'membership_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(30), 'effective_to' => null,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->created['team_members'][] = $employee->id;
    }

    private function createAuthorizedUser(array $permissions, ?User $user = null): User
    {
        if ($user === null) {
            $user = User::query()->create(['name' => 'Schedule admin', 'email' => 'admin-'.bin2hex(random_bytes(4)).'@example.test', 'password' => bin2hex(random_bytes(16))]);
            $this->created['users'][] = $user->id;
        }
        $user->account_status = 'active';
        $user->save();
        $role = Role::query()->create(['name' => 'Schedule role '.bin2hex(random_bytes(4)), 'guard_name' => 'web']);
        $this->created['roles'][] = $role->id;
        foreach ($permissions as $name) {
            $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $this->created['permissions'][] = $permission->id;
            }
            $role->givePermissionTo($permission);
        }
        $user->assignRole($role);

        return $user->fresh();
    }
}
