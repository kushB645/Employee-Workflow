<?php

namespace Tests\Feature;

use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Biometrics\BiometricDeviceService;
use App\Services\Biometrics\BiometricIngestionService;
use App\Services\Biometrics\BiometricMappingService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BiometricFoundationTest extends TestCase
{
    private ?object $testConnection = null;

    private ?string $previousDefaultConnection = null;

    private bool $committedFixture = false;

    private ?int $committedDeviceId = null;

    private array $committedIds = [];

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
            'cache.default' => 'array',
            'database.connections.biometric_test' => [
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

        DB::purge('biometric_test');
        DB::setDefaultConnection('biometric_test');
        $this->testConnection = DB::connection('biometric_test');
        $connectionInfo = $this->testConnection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');

        $this->assertSame($settings['database'], $connectionInfo->schema_name);
        $this->assertNotSame('eev_workforce', $connectionInfo->schema_name);
        $this->assertNotSame('eev_app', explode('@', $connectionInfo->account_name)[0]);
        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'The isolated MySQL test connection must use TLS.');

        foreach ([
            'biometric_devices',
            'biometric_device_employee_mappings',
            'biometric_ingestion_batches',
            'biometric_ingestion_records',
            'biometric_attendance_punches',
        ] as $table) {
            $this->assertTrue(Schema::connection('biometric_test')->hasTable($table));
        }

        $metadata = $this->testConnection->select(
            'SELECT table_name, ENGINE AS storage_engine, TABLE_COLLATION AS charset_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (?, ?, ?, ?, ?)',
            ['biometric_devices', 'biometric_device_employee_mappings', 'biometric_ingestion_batches', 'biometric_ingestion_records', 'biometric_attendance_punches'],
        );
        $this->assertCount(5, $metadata);
        foreach ($metadata as $table) {
            $this->assertSame('InnoDB', $table->storage_engine);
            $this->assertSame('utf8mb4_unicode_ci', $table->charset_collation);
        }

        $grants = $this->testConnection->select('SHOW GRANTS');
        $grantText = implode(' ', array_map(fn ($grant): string => (string) array_values((array) $grant)[0], $grants));
        $this->assertDoesNotMatchRegularExpression('/GRANT\s+(?!USAGE\b)[^;]+\sON\s\*\.\*/i', $grantText);
        $this->assertStringNotContainsString('GRANT OPTION', $grantText);

        $this->testConnection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null && $this->testConnection->transactionLevel() > 0) {
            $this->testConnection->rollBack();
        }

        if ($this->committedFixture && $this->testConnection !== null) {
            $deviceId = $this->committedDeviceId;
            if ($deviceId !== null) {
                $this->testConnection->delete('DELETE FROM biometric_attendance_punches WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_ingestion_records WHERE device_id = ? AND duplicate_of_record_id IS NOT NULL', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_ingestion_records WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_ingestion_batches WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_device_employee_mappings WHERE device_id = ?', [$deviceId]);
                $this->testConnection->delete('DELETE FROM biometric_devices WHERE id = ?', [$deviceId]);
            }

            foreach (['team_members', 'employees', 'users', 'teams', 'designations', 'offices', 'departments'] as $table) {
                foreach ($this->committedIds[$table] ?? [] as $id) {
                    $this->testConnection->delete("DELETE FROM {$table} WHERE id = ?", [$id]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::setDefaultConnection($this->previousDefaultConnection ?? 'sqlite');
        DB::purge('biometric_test');

        parent::tearDown();
    }

    public function test_office_scoped_manual_and_automatic_ingestion_is_idempotent_and_preserves_ambiguous_events(): void
    {
        $context = $this->createContext('office');
        $ingestion = app(BiometricIngestionService::class);
        $sourceEvent = [
            'source_record_id' => 'K45-0000001',
            'employee_identifier' => $context['target']->employee_number,
            'timestamp' => '2026-11-29 09:00:00.123456',
            'timezone' => 'Asia/Kolkata',
            'event_type' => '0',
        ];

        $manual = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-one'), [$sourceEvent]);
        $this->assertSame('completed', $manual->status, 'Manual ingestion failed with safe code: '.$manual->last_error_code);
        $this->assertSame(1, $manual->records_accepted);
        $this->assertSame($context['target']->id, BiometricAttendancePunch::query()->firstOrFail()->employee_id);
        $this->assertSame('2026-11-29 03:30:00.123456', BiometricAttendancePunch::query()->firstOrFail()->occurred_at_utc->format('Y-m-d H:i:s.u'));

        $replay = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-one'), [$sourceEvent]);
        $this->assertSame($manual->id, $replay->id);
        $this->assertSame(1, BiometricAttendancePunch::query()->count());

        $automaticDuplicate = $ingestion->ingestAutomaticBatch($context['device']->id, hash('sha256', 'automatic-duplicate'), [$sourceEvent]);
        $this->assertSame('completed', $automaticDuplicate->status);
        $this->assertSame(1, $automaticDuplicate->records_duplicate);
        $this->assertSame(1, BiometricAttendancePunch::query()->count());

        $ambiguousEvent = [
            'employee_identifier' => $context['target']->employee_number,
            'timestamp' => '2026-11-29 09:00:00',
            'timezone' => 'Asia/Kolkata',
            'event_type' => '0',
        ];
        $firstWithoutReliableId = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-two'), [$ambiguousEvent]);
        $secondWithoutReliableId = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'manual-three'), [$ambiguousEvent]);

        $this->assertSame(1, $firstWithoutReliableId->records_accepted);
        $this->assertSame(1, $secondWithoutReliableId->records_ambiguous);
        $this->assertSame(3, BiometricAttendancePunch::query()->count());
        $this->assertSame(1, BiometricAttendancePunch::query()->where('classification', 'ambiguous_duplicate')->count());
        $this->assertSame('2026-11-29 09:00:00.123456', $manual->records()->firstOrFail()->original_timestamp);
        $this->assertSame('Asia/Kolkata', $manual->records()->firstOrFail()->source_timezone);

        $unmapped = $ingestion->ingestManualBatch($context['actor'], $context['device']->id, hash('sha256', 'unknown-employee'), [[
            'employee_identifier' => 'UNMAPPED-EMPLOYEE-001',
            'timestamp' => '2026-11-28 08:00:00',
            'timezone' => 'Asia/Kolkata',
        ]]);
        $this->assertSame(1, $unmapped->records_unmapped);
        $unmappedPunch = $unmapped->records()->firstOrFail()->attendancePunch;
        $this->assertSame('unmapped', $unmappedPunch->classification);
        $this->assertNull($unmappedPunch->employee_id);
    }

    public function test_malformed_rows_are_audited_with_safe_error_codes_and_no_punch(): void
    {
        $context = $this->createContext('office');
        $batch = app(BiometricIngestionService::class)->ingestManualBatch(
            $context['actor'],
            $context['device']->id,
            hash('sha256', 'malformed-batch'),
            [
                [
                    'employee_identifier' => $context['target']->employee_number,
                    'timestamp' => '2025-03-09 02:30:00',
                    'timezone' => 'America/New_York',
                ],
                [
                    'employee_identifier' => $context['target']->employee_number,
                    'timestamp' => '2026-11-29 09:00:00',
                    'timezone' => 'Asia/Kolkata',
                    'auth_token' => 'must-not-be-persisted',
                ],
            ],
        );

        $this->assertSame('completed_with_errors', $batch->status);
        $this->assertSame(2, $batch->records_rejected);
        $this->assertSame(0, BiometricAttendancePunch::query()->count());
        $this->assertSame(
            ['invalid_source_timestamp', 'unexpected_record_fields'],
            $batch->records()->orderBy('row_number')->pluck('safe_error_code')->all(),
        );
        $this->assertArrayNotHasKey('auth_token', Schema::getColumnListing('biometric_ingestion_records'));
    }

    public function test_overlapping_mappings_and_cross_office_mapping_are_rejected(): void
    {
        $context = $this->createContext('office');
        $mappingService = app(BiometricMappingService::class);

        try {
            $mappingService->assign($context['actor'], $context['device']->id, $context['target']->id, $context['target']->employee_number, '2026-01-01 00:00:00');
            $this->fail('An overlapping employee/device identifier mapping should be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $otherOffice = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Other Office']);
        $otherUser = $this->createUser();
        $otherEmployee = Employee::query()->create([
            'user_id' => $otherUser->id,
            'designation_id' => $context['designation']->id,
            'office_id' => $otherOffice->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);

        $this->expectException(AuthorizationException::class);
        $mappingService->assign($context['actor'], $context['device']->id, $otherEmployee->id, 'OTHER-DEVICE-ID', '2026-01-01 00:00:00');
    }

    public function test_expired_scheduled_mapping_is_ended_before_a_new_assignment(): void
    {
        $context = $this->createContext('office');
        $mappingService = app(BiometricMappingService::class);
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $startsAt = $now->addMinutes(10);
        $endsAt = $now->addMinutes(20);

        $secondEmployee = $this->createEmployee($this->createUser(), $context['designation'], $context['office']);
        $scheduled = $mappingService->assign(
            $context['actor'],
            $context['device']->id,
            $secondEmployee->id,
            'TEMPORARY-DEVICE-ID',
            $startsAt->format('Y-m-d H:i:s'),
            $endsAt->format('Y-m-d H:i:s'),
        );
        $this->assertSame('scheduled', $scheduled->status);

        $thirdEmployee = $this->createEmployee($this->createUser(), $context['designation'], $context['office']);
        CarbonImmutable::setTestNow($endsAt->addMinute());

        try {
            $replacement = $mappingService->assign(
                $context['actor'],
                $context['device']->id,
                $thirdEmployee->id,
                'REPLACEMENT-DEVICE-ID',
                CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            );

            $this->assertSame('active', $replacement->status);
            $this->assertSame('ended', $scheduled->fresh()->status);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_team_permissions_allow_shared_team_scope_and_deny_other_team_employees(): void
    {
        $context = $this->createContext('team');
        $otherUser = $this->createUser();
        $otherEmployee = Employee::query()->create([
            'user_id' => $otherUser->id,
            'designation_id' => $context['designation']->id,
            'office_id' => $context['office']->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);

        $mappingService = app(BiometricMappingService::class);
        $this->expectException(AuthorizationException::class);
        $mappingService->assign($context['actor'], $context['device']->id, $otherEmployee->id, 'OUTSIDE-TEAM-ID', '2026-01-01 00:00:00');
    }

    public function test_missing_permission_denies_device_registration_by_default(): void
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Unprivileged Department '.$this->suffix()]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Worker']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Unprivileged Office']);
        $actor = $this->createUser();
        Employee::query()->create([
            'user_id' => $actor->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);

        $this->expectException(AuthorizationException::class);
        app(BiometricDeviceService::class)->register($actor, [
            'office_id' => $office->id,
            'code' => $this->code('DEV'),
            'name' => 'Unprivileged device',
            'source_timezone' => 'Asia/Kolkata',
        ]);
    }

    public function test_concurrent_automatic_batches_cannot_create_duplicate_canonical_source_punches(): void
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Concurrent Department '.$this->suffix()]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Concurrent Worker']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Concurrent Office']);
        $user = $this->createUser();
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);
        $device = BiometricDevice::query()->create([
            'office_id' => $office->id,
            'registered_by_user_id' => $user->id,
            'code' => $this->code('DEV'),
            'name' => 'Concurrent device',
            'source_timezone' => 'Asia/Kolkata',
            'status' => 'active',
        ]);
        BiometricDeviceEmployeeMapping::query()->create([
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $user->id,
            'external_employee_identifier' => 'CONCURRENT-001',
            'effective_from' => CarbonImmutable::parse('2025-01-01 00:00:00', 'UTC'),
            'status' => 'active',
        ]);

        $this->committedFixture = true;
        $this->committedDeviceId = $device->id;
        $this->committedIds = [
            'employees' => [$employee->id],
            'users' => [$user->id],
            'offices' => [$office->id],
            'designations' => [$designation->id],
            'departments' => [$department->id],
        ];
        $this->testConnection->commit();

        $worker = <<<'PHP'
            putenv('DB_CONNECTION=sqlite');
            $_ENV['DB_CONNECTION'] = 'sqlite';
            $_SERVER['DB_CONNECTION'] = 'sqlite';
            $loader = require 'vendor/autoload.php';
            $namespaceSeparator = chr(92);
            $projectRoot = getcwd();
            spl_autoload_register(function (string $class) use ($namespaceSeparator, $projectRoot): void {
                $prefix = 'App'.$namespaceSeparator;
                if (str_starts_with($class, $prefix)) {
                    $relative = substr($class, strlen($prefix));
                    $path = $projectRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.str_replace($namespaceSeparator, DIRECTORY_SEPARATOR, $relative).'.php';
                    if (is_file($path)) {
                        require $path;
                    }
                }
            }, true, true);
            $app = require 'bootstrap/app.php';
            $app->make('Illuminate'.$namespaceSeparator.'Contracts'.$namespaceSeparator.'Console'.$namespaceSeparator.'Kernel')->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'biometric_worker', 'database.connections.biometric_worker' => $connection]);
            app('db')->purge('biometric_worker');
            try {
                usleep(random_int(50000, 200000));
                $serviceClass = 'App'.$namespaceSeparator.'Services'.$namespaceSeparator.'Biometrics'.$namespaceSeparator.'BiometricIngestionService';
                if (! class_exists($serviceClass)) {
                    $servicePath = is_string($projectRoot)
                        ? $projectRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Services'.DIRECTORY_SEPARATOR.'Biometrics'.DIRECTORY_SEPARATOR.'BiometricIngestionService.php'
                        : '';
                    echo 'autoload-failed:source='.(is_file($servicePath) ? '1' : '0');
                    exit(1);
                }
                $batch = app()->make($serviceClass)->ingestAutomaticBatch(
                    (int) getenv('TEST_BIOMETRIC_DEVICE_ID'),
                    getenv('TEST_BIOMETRIC_IDEMPOTENCY_KEY'),
                    [['source_record_id' => 'DEVICE-SHARED-001', 'employee_identifier' => 'CONCURRENT-001', 'timestamp' => '2026-11-29 10:15:00', 'timezone' => 'Asia/Kolkata', 'event_type' => '0']],
                );
                echo $batch->status;
            } catch (Throwable $e) {
                $target = '';
                if ($e instanceof Illuminate\Contracts\Container\BindingResolutionException
                    && preg_match('/Target class \[([A-Za-z0-9_\\\\]+)\]/', $e->getMessage(), $matches) === 1) {
                    $target = ':'.$matches[1];
                }
                echo 'failed:'.get_class($e).$target;
                exit(1);
            }
            PHP;

        $baseEnvironment = getenv();
        $this->assertIsArray($baseEnvironment);
        $processes = [];
        foreach ([hash('sha256', 'concurrent-one'), hash('sha256', 'concurrent-two')] as $key) {
            $processEnvironment = $baseEnvironment;
            $processEnvironment['TEST_BIOMETRIC_DEVICE_ID'] = (string) $device->id;
            $processEnvironment['TEST_BIOMETRIC_IDEMPOTENCY_KEY'] = $key;
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, getcwd(), $processEnvironment);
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
            $this->assertSame('', $stderr, 'A concurrency worker emitted an error.');
            $exitCode = proc_close($process);
            $outcomes[] = trim($stdout);
            $this->assertSame(0, $exitCode, 'A concurrency worker failed with a sanitized outcome: '.trim($stdout));
        }

        $this->assertNotContains('failed', $outcomes);
        $this->assertSame(1, BiometricAttendancePunch::query()->where('source_record_id', 'DEVICE-SHARED-001')->count());
        $this->assertSame(1, DB::table('biometric_ingestion_records')->where('device_id', $device->id)->where('result', 'accepted')->count());
        $this->assertSame(1, DB::table('biometric_ingestion_records')->where('device_id', $device->id)->where('result', 'duplicate')->count());
    }

    private function createContext(string $scope): array
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Biometric Department '.$this->suffix()]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Operator']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Biometric Office']);
        $actor = $this->createUser();
        $targetUser = $this->createUser();
        $actorEmployee = $this->createEmployee($actor, $designation, $office);
        $target = $this->createEmployee($targetUser, $designation, $office);

        if ($scope === 'team') {
            $team = Team::query()->create([
                'department_id' => $department->id,
                'office_id' => $office->id,
                'code' => $this->code('TEM'),
                'name' => 'Biometric team '.$this->suffix(),
            ]);
            foreach ([$actorEmployee, $target] as $employee) {
                TeamMember::query()->create([
                    'employee_id' => $employee->id,
                    'team_id' => $team->id,
                    'effective_from' => CarbonImmutable::now('UTC')->subDay(),
                    'status' => 'active',
                ]);
            }
        }

        $suffix = $scope === 'team' ? 'team' : 'office';
        $this->grant($actor, [
            'biometric.devices.manage.'.$suffix,
            'biometric.mappings.manage.'.$suffix,
            'attendance.import.'.$suffix,
        ]);

        $device = app(BiometricDeviceService::class)->register($actor, [
            'office_id' => $office->id,
            'code' => $this->code('DEV'),
            'name' => 'ZKTeco K45 Pro',
            'manufacturer' => 'ZKTeco',
            'model' => 'K45 Pro',
            'source_timezone' => 'Asia/Kolkata',
        ]);
        app(BiometricMappingService::class)->assign(
            $actor,
            $device->id,
            $target->id,
            $target->employee_number,
            '2025-01-01 00:00:00',
        );

        return compact('actor', 'actorEmployee', 'target', 'department', 'designation', 'office', 'device');
    }

    private function createUser(): User
    {
        $user = User::query()->create([
            'name' => 'Synthetic biometric test user',
            'email' => 'biometric-'.$this->suffix().'@example.test',
            'password' => bin2hex(random_bytes(16)),
        ]);
        $user->account_status = 'active';
        $user->must_change_password = false;
        $user->save();

        return $user;
    }

    private function createEmployee(User $user, Designation $designation, Office $office): Employee
    {
        return Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);
    }

    private function grant(User $user, array $permissionNames): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = collect($permissionNames)->map(fn (string $name) => Permission::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]));
        $role = Role::query()->create([
            'name' => 'Biometric test role '.$this->suffix(),
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->assignRole($role);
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
