<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDO;
use Tests\TestCase;

class AttendanceFoundationTest extends TestCase
{
    private ?object $testConnection = null;

    private ?string $previousConnection = null;

    private bool $committedFixture = false;

    private array $committedContext = [];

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
        config([
            'cache.default' => 'array',
            'database.connections.attendance_test' => [
                'driver' => 'mysql',
                'host' => $settings['host'],
                'port' => $settings['port'],
                'database' => $settings['database'],
                'username' => $settings['username'],
                'password' => $settings['password'],
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
                'timezone' => '+00:00',
                'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ],
        ]);

        DB::purge('attendance_test');
        DB::setDefaultConnection('attendance_test');
        $this->testConnection = DB::connection('attendance_test');
        $identity = $this->testConnection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');

        $this->assertSame($settings['database'], $identity->schema_name);
        $this->assertNotSame('eev_workforce', $identity->schema_name, 'Aiven must never be used for synthetic test records.');
        $this->assertNotSame('eev_app', explode('@', $identity->account_name)[0]);
        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'The isolated MySQL test connection must use verified TLS.');

        foreach (['attendance_days', 'attendance_sessions', 'attendance_correction_requests', 'biometric_attendance_punches'] as $table) {
            $this->assertTrue(Schema::connection('attendance_test')->hasTable($table));
        }

        $this->testConnection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null && $this->testConnection->transactionLevel() > 0) {
            $this->testConnection->rollBack();
        }

        if ($this->committedFixture && $this->testConnection !== null) {
            $this->testConnection->beginTransaction();
            $dayId = $this->committedContext['day_id'];
            $deviceId = $this->committedContext['device_id'];
            $this->testConnection->delete('DELETE FROM attendance_correction_requests WHERE attendance_day_id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM attendance_sessions WHERE attendance_day_id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM attendance_days WHERE id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM biometric_attendance_punches WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_ingestion_records WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_ingestion_batches WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_device_employee_mappings WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_devices WHERE id = ?', [$deviceId]);
            foreach (['employees', 'users', 'shifts', 'offices', 'designations', 'departments'] as $table) {
                $ids = $this->committedContext[$table] ?? [];
                if ($ids !== []) {
                    $this->testConnection->delete("DELETE FROM {$table} WHERE id IN (".implode(',', array_fill(0, count($ids), '?')).')', $ids);
                }
            }
            $this->testConnection->commit();
        }

        DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
        DB::purge('attendance_test');

        parent::tearDown();
    }

    public function test_daily_records_support_multiple_overnight_sessions_and_preserve_biometric_evidence(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);

        $overnight = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['punches'][0],
            'check_out_at_utc' => '2026-12-01 00:30:00',
            'check_out_source' => 'biometric',
            'check_out_punch_id' => $context['punches'][1],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $second = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-12-01 02:00:00',
            'check_in_source' => 'manual_import',
            'work_mode' => 'remote',
        ]);

        $request = AttendanceCorrectionRequest::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'attendance_session_id' => $overnight->id,
            'requested_by_user_id' => $context['user']->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'original_at_utc' => '2026-11-30 16:30:00',
            'proposed_at_utc' => '2026-11-30 16:35:00',
            'reason' => 'Clock correction request for local integration test.',
        ]);

        $this->assertSame('open', $day->status);
        $this->assertCount(2, $day->sessions()->get());
        $this->assertSame('2026-11-30', $day->work_date->format('Y-m-d'));
        $this->assertSame($context['punches'][0], $overnight->checkInPunch->id);
        $this->assertSame($context['punches'][1], $overnight->checkOutPunch->id);
        $this->assertNull($second->check_out_at_utc);
        $this->assertSame('pending', $request->status);
        $this->assertSame('2026-11-30 16:30:00.000000', $request->original_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertTrue($overnight->checkInPunch->checkInSessions()->whereKey($overnight->id)->exists());
        $this->assertThrowsValidation(fn () => AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 3,
            'check_in_at_utc' => '2026-12-01 00:00:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-12-01 01:00:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'remote',
        ]));
    }

    public function test_unique_and_composite_constraints_reject_conflicting_or_cross_employee_records(): void
    {
        $context = $this->createContext();
        $otherEmployee = $this->createEmployee($this->createUser('other'), $context['designation'], $context['office']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->assertQueryFails(fn () => AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $otherEmployee->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['otherPunch'],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-11-30 17:00:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertThrowsValidation(fn () => AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-12-01',
            'work_timezone' => 'Mars/Olympus_Mons',
        ]));
    }

    public function test_historical_shift_and_biometric_references_cannot_be_deleted(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['punches'][0],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('shifts')->where('id', $context['shift']->id)->delete());
        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('biometric_attendance_punches')->where('id', $context['punches'][0])->delete());
    }

    public function test_concurrent_overlapping_sessions_are_serialized_by_the_attendance_day_lock(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);

        $this->testConnection->commit();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => $day->id,
            'device_id' => $context['device']->id,
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id],
            'offices' => [$context['office']->id],
            'designations' => [$context['designation']->id],
            'departments' => [$context['department']->id],
        ];

        $worker = <<<'PHP'
            putenv('DB_CONNECTION=sqlite');
            $_ENV['DB_CONNECTION'] = 'sqlite';
            $_SERVER['DB_CONNECTION'] = 'sqlite';
            $loader = require 'vendor/autoload.php';
            $loader->addPsr4('App'.chr(92), getcwd().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR, true);
            $app = require 'bootstrap/app.php';
            $app->make('Illuminate'.chr(92).'Contracts'.chr(92).'Console'.chr(92).'Kernel')->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'attendance_worker', 'database.connections.attendance_worker' => $connection]);
            app('db')->purge('attendance_worker');
            try {
                usleep(random_int(50000, 150000));
                app('db')->connection('attendance_worker')->transaction(function () use ($loader): void {
                    $session = new ('App'.chr(92).'Models'.chr(92).'AttendanceSession')([
                        'attendance_day_id' => (int) getenv('TEST_ATTENDANCE_DAY_ID'),
                        'employee_id' => (int) getenv('TEST_ATTENDANCE_EMPLOYEE_ID'),
                        'session_number' => (int) getenv('TEST_ATTENDANCE_SESSION_NUMBER'),
                        'check_in_at_utc' => getenv('TEST_ATTENDANCE_CHECK_IN'),
                        'check_in_source' => 'manual_entry',
                        'check_out_at_utc' => getenv('TEST_ATTENDANCE_CHECK_OUT'),
                        'check_out_source' => 'manual_entry',
                        'work_mode' => 'remote',
                    ]);
                    $session->save();
                });
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable $e) {
                echo 'failed:'.get_class($e);
                exit(1);
            }
            PHP;

        $environment = getenv();
        $this->assertIsArray($environment);
        $workers = [];
        foreach ([
            [2, '2026-11-30 17:00:00', '2026-11-30 18:00:00'],
            [3, '2026-11-30 17:30:00', '2026-11-30 18:30:00'],
        ] as [$number, $checkIn, $checkOut]) {
            $processEnvironment = $environment;
            $processEnvironment['TEST_ATTENDANCE_DAY_ID'] = (string) $day->id;
            $processEnvironment['TEST_ATTENDANCE_EMPLOYEE_ID'] = (string) $context['employee']->id;
            $processEnvironment['TEST_ATTENDANCE_SESSION_NUMBER'] = (string) $number;
            $processEnvironment['TEST_ATTENDANCE_CHECK_IN'] = $checkIn;
            $processEnvironment['TEST_ATTENDANCE_CHECK_OUT'] = $checkOut;
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, getcwd(), $processEnvironment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr, 'A concurrency worker emitted an error.');
            $this->assertSame(0, proc_close($process), 'A concurrency worker failed with a sanitized outcome: '.trim($stdout));
            $outcomes[] = trim($stdout);
        }

        sort($outcomes);
        $this->assertSame(['created', 'rejected'], $outcomes);
        $this->assertSame(1, AttendanceSession::query()->where('attendance_day_id', $day->id)->count());
    }

    private function createContext(): array
    {
        $department = Department::query()->create(['code' => $this->code('DEP'), 'name' => 'Attendance test department']);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Attendance test designation']);
        $office = Office::query()->create(['code' => $this->code('OFF'), 'name' => 'Attendance test office']);
        $user = $this->createUser('owner');
        $employee = $this->createEmployee($user, $designation, $office);
        $shift = Shift::query()->create([
            'code' => $this->code('SHF'),
            'version' => 1,
            'name' => 'Attendance overnight test shift',
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 0,
            'departure_grace_minutes' => 0,
        ]);
        $device = BiometricDevice::query()->create([
            'office_id' => $office->id,
            'registered_by_user_id' => $user->id,
            'code' => $this->code('DEV'),
            'name' => 'Attendance test device',
            'source_timezone' => 'Asia/Kolkata',
        ]);
        $mapping = $this->createMapping($device, $employee, $user);
        $otherUser = $this->createUser('punch-other');
        $otherEmployee = $this->createEmployee($otherUser, $designation, $office);
        $otherMapping = $this->createMapping($device, $otherEmployee, $user);
        $batch = DB::connection('attendance_test')->table('biometric_ingestion_batches')->insertGetId([
            'device_id' => $device->id,
            'issued_by_user_id' => $user->id,
            'source' => 'manual_import',
            'idempotency_key' => hash('sha256', $this->code('BATCH')),
            'request_fingerprint' => hash('sha256', $this->code('REQUEST')),
            'status' => 'queued',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $punches = [
            $this->createPunch($batch, $device, $employee, $mapping, 1, 'ATT-SRC-'.strtoupper(bin2hex(random_bytes(4))), '2026-11-30 16:30:00'),
            $this->createPunch($batch, $device, $employee, $mapping, 2, 'ATT-SRC-'.strtoupper(bin2hex(random_bytes(4))), '2026-12-01 00:30:00'),
        ];
        $otherPunch = $this->createPunch($batch, $device, $otherEmployee, $otherMapping, 3, 'ATT-SRC-'.strtoupper(bin2hex(random_bytes(4))), '2026-11-30 16:35:00');

        return compact('department', 'designation', 'office', 'user', 'employee', 'shift', 'device', 'mapping', 'punches', 'otherPunch', 'otherEmployee', 'otherUser');
    }

    private function createMapping(BiometricDevice $device, Employee $employee, User $assigner): BiometricDeviceEmployeeMapping
    {
        return BiometricDeviceEmployeeMapping::query()->create([
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $assigner->id,
            'external_employee_identifier' => 'ATT-'.strtoupper(bin2hex(random_bytes(5))),
            'effective_from' => '2020-01-01 00:00:00',
            'status' => 'active',
        ]);
    }

    private function createPunch(int $batch, BiometricDevice $device, Employee $employee, BiometricDeviceEmployeeMapping $mapping, int $rowNumber, string $sourceId, string $occurredAt): int
    {
        $recordId = DB::connection('attendance_test')->table('biometric_ingestion_records')->insertGetId([
            'batch_id' => $batch,
            'device_id' => $device->id,
            'row_number' => $rowNumber,
            'source_record_id' => $sourceId,
            'external_employee_identifier' => $mapping->external_employee_identifier,
            'original_timestamp' => $occurredAt,
            'source_timezone' => 'Asia/Kolkata',
            'occurred_at_utc' => $occurredAt,
            'source_event_type' => '0',
            'event_fingerprint' => hash('sha256', $sourceId),
            'employee_id' => $employee->id,
            'mapping_id' => $mapping->id,
            'result' => 'accepted',
        ]);

        return DB::connection('attendance_test')->table('biometric_attendance_punches')->insertGetId([
            'ingestion_record_id' => $recordId,
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'mapping_id' => $mapping->id,
            'source_record_id' => $sourceId,
            'occurred_at_utc' => $occurredAt,
            'classification' => 'accepted',
            'created_at' => now('UTC'),
        ]);
    }

    private function createUser(string $label): User
    {
        $user = User::query()->create([
            'name' => 'Synthetic attendance test user',
            'email' => 'attendance-'.$label.'-'.strtolower($this->suffix()).'@example.test',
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

    private function assertQueryFails(callable $operation): void
    {
        try {
            $operation();
            $this->fail('A database constraint should reject the conflicting record.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertThrowsValidation(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid attendance timezone must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper($this->suffix());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(5));
    }
}
