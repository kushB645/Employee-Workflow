<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OvertimeRequestController;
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
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\AttendanceReconciliationService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\OvertimeRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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
        $this->assertSame('eev_test_runner', explode('@', $identity->account_name)[0]);
        $version = $this->testConnection->selectOne('SELECT VERSION() AS version');
        $this->assertStringStartsWith('8.4.13', (string) $version->version);
        $schemaSettings = $this->testConnection->selectOne('SELECT @@character_set_database AS charset, @@collation_database AS collation, @@default_storage_engine AS engine');
        $this->assertSame('utf8mb4', $schemaSettings->charset);
        $this->assertSame('utf8mb4_unicode_ci', $schemaSettings->collation);
        $this->assertSame('InnoDB', $schemaSettings->engine);
        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'The isolated MySQL test connection must use verified TLS.');

        foreach (['attendance_days', 'attendance_sessions', 'attendance_correction_requests', 'attendance_break_sessions', 'attendance_location_records', 'attendance_reconciliations', 'biometric_attendance_punches'] as $table) {
            $this->assertTrue(Schema::connection('attendance_test')->hasTable($table));
        }
        $tableCount = $this->testConnection->table('information_schema.tables')
            ->where('table_schema', $settings['database'])
            ->where('table_type', 'BASE TABLE')
            ->count();
        $this->assertSame(123, $tableCount);
        $migrationCount = $this->testConnection->table('migrations')->count();
        $this->assertSame(44, $migrationCount);

        $grants = $this->testConnection->select('SHOW GRANTS');
        $grantText = implode("\n", array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], $grants));
        $this->assertStringContainsString('eev_workforce_test', $grantText);
        $this->assertStringNotContainsString('GRANT OPTION', strtoupper($grantText));
        $globalGrants = array_filter(
            array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], $grants),
            static fn (string $grant): bool => str_contains($grant, 'ON *.*'),
        );
        $this->assertCount(1, $globalGrants);
        $this->assertStringContainsString('GRANT USAGE ON *.*', reset($globalGrants));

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
            $overtimeIds = $this->testConnection->table('overtime_requests')->where('attendance_day_id', $dayId)->pluck('id')->all();
            if ($overtimeIds !== []) {
                $approvalIds = $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')->whereIn('request_id', $overtimeIds)->pluck('id')->all();
                $this->testConnection->table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
                $this->testConnection->table('approval_records')->whereIn('id', $approvalIds)->delete();
                $this->testConnection->table('audit_logs')->where('entity_type', 'overtime_request')->whereIn('entity_id', $overtimeIds)->delete();
                $this->testConnection->table('overtime_work_reports')->whereIn('overtime_request_id', $overtimeIds)->delete();
                $this->testConnection->table('overtime_request_sessions')->whereIn('overtime_request_id', $overtimeIds)->delete();
                $this->testConnection->table('overtime_requests')->whereIn('id', $overtimeIds)->delete();
            }
            $this->testConnection->delete('DELETE FROM attendance_correction_requests WHERE attendance_day_id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM attendance_sessions WHERE attendance_day_id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM attendance_days WHERE id = ?', [$dayId]);
            $this->testConnection->table('reporting_relationships')->whereIn('employee_id', $this->committedContext['employees'])->delete();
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
            foreach ($this->committedContext['role_ids'] ?? [] as $roleId) {
                $this->testConnection->table('model_has_roles')->where('role_id', $roleId)->delete();
                $this->testConnection->table('role_has_permissions')->where('role_id', $roleId)->delete();
                $this->testConnection->table('roles')->where('id', $roleId)->delete();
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

    public function test_concurrent_overtime_submissions_allocate_one_attendance_session_once(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['overtime.requests.manage-own']);
        $role = $context['user']->roles()->firstOrFail();
        $this->grantWorkspace($context['otherUser'], ['overtime.requests.review.direct']);
        $reviewerRole = $context['otherUser']->roles()->firstOrFail();
        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-01 00:35:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-12-01 01:35:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'remote',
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
            'role_ids' => [$role->id, $reviewerRole->id],
        ];
        $gate = 'eev_overtime_'.bin2hex(random_bytes(8));
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_OT_USER_ID'] = (string) $context['user']->id;
        $environment['TEST_OT_ROLE_ID'] = (string) $role->id;
        $environment['TEST_OT_ROLE_NAME'] = $role->name;
        $environment['TEST_OT_DAY_ID'] = (string) $day->id;
        $environment['TEST_OT_SESSION_ID'] = (string) $session->id;
        $environment['TEST_OT_GATE'] = $gate;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['url'] = null;
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'overtime_worker', 'database.connections.overtime_worker' => $connection, 'cache.default' => 'array']);
            Illuminate\Support\Facades\DB::purge('overtime_worker');
            $db = Illuminate\Support\Facades\DB::connection('overtime_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            $request = Illuminate\Http\Request::create('/api/v1/overtime/requests', 'POST');
            $request->attributes->set('workspace.user_id', (int) getenv('TEST_OT_USER_ID'));
            $request->attributes->set('workspace.role_id', (int) getenv('TEST_OT_ROLE_ID'));
            $request->attributes->set('workspace.role_name', getenv('TEST_OT_ROLE_NAME'));
            $request->attributes->set('workspace.invalidated', false);
            $app->instance('request', $request);
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS owner', [getenv('TEST_OT_GATE')])->owner !== null) {
                usleep(1000);
            }
            try {
                if (getenv('TEST_OT_MODE') === 'decision') {
                    app(App\Services\Attendance\OvertimeRequestService::class)->decide(
                        App\Models\User::findOrFail((int) getenv('TEST_OT_USER_ID')),
                        (int) getenv('TEST_OT_REQUEST_ID'), 'approved', 30, 'Verified concurrent review.'
                    );
                    echo 'APPROVED';
                } else {
                    app(App\Services\Attendance\OvertimeRequestService::class)->submit(
                        App\Models\User::findOrFail((int) getenv('TEST_OT_USER_ID')),
                        ['attendance_day_id' => (int) getenv('TEST_OT_DAY_ID'),
                            'attendance_session_ids' => [(int) getenv('TEST_OT_SESSION_ID')],
                            'requested_minutes' => 45, 'reason' => 'Verified concurrent overtime request.',
                            'regular_work_summary' => 'Completed scheduled work before overtime.',
                            'overtime_work_summary' => 'Resolved additional work after the shift.']
                    );
                    echo 'CREATED';
                }
            } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                echo 'REJECTED';
            } catch (Throwable $exception) {
                echo 'ERROR:'.get_class($exception);
                exit(4);
            }
            PHP;

        $race = function (array $settings, array $expected) use ($worker, $gate): void {
            $this->assertSame(1, (int) $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
            $processes = [];
            try {
                for ($index = 0; $index < 2; $index++) {
                    $pipes = [];
                    $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $settings);
                    $this->assertIsResource($process);
                    fclose($pipes[0]);
                    stream_set_timeout($pipes[1], 30);
                    $processes[] = [$process, $pipes];
                }
                foreach ($processes as [, $pipes]) {
                    $this->assertSame("READY\n", fgets($pipes[1]));
                }
                $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
                $outcomes = [];
                foreach ($processes as [$process, $pipes]) {
                    $outcomes[] = trim(stream_get_contents($pipes[1]));
                    $stderr = stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    $this->assertSame('', $stderr);
                    $this->assertSame(0, proc_close($process));
                }
                $this->assertEqualsCanonicalizing($expected, $outcomes);
            } finally {
                $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            }
        };
        $race($environment, ['CREATED', 'REJECTED']);
        $this->assertSame(1, $this->testConnection->table('overtime_request_sessions')->where('attendance_session_id', $session->id)->count());
        $requestId = (int) $this->testConnection->table('overtime_requests')->where('attendance_day_id', $day->id)->sole()->id;
        $environment['TEST_OT_MODE'] = 'decision';
        $environment['TEST_OT_USER_ID'] = (string) $context['otherUser']->id;
        $environment['TEST_OT_ROLE_ID'] = (string) $reviewerRole->id;
        $environment['TEST_OT_ROLE_NAME'] = $reviewerRole->name;
        $environment['TEST_OT_REQUEST_ID'] = (string) $requestId;
        $race($environment, ['APPROVED', 'REJECTED']);
        $this->assertSame(30, (int) $this->testConnection->table('overtime_requests')->where('id', $requestId)->value('approved_minutes'));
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

    public function test_work_session_start_requires_current_location_and_rejects_duplicate_checkin(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $this->testConnection->table('approved_work_locations')->insert([
            'office_id' => $context['office']->id,
            'employee_id' => null,
            'approved_by_user_id' => $context['user']->id,
            'name' => 'Attendance test office geofence',
            'location_type' => 'office',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'geofence_radius_meters' => 250,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'status' => 'approved',
            'approved_at_utc' => '2026-12-01 00:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $request = Request::create('/api/v1/attendance/work-sessions', 'POST');

        try {
            $this->assertThrowsValidation(fn () => app(AttendanceService::class)->start(
                $context['user'],
                $request,
                ['work_mode' => 'office', 'office_id' => $context['office']->id],
            ));

            $data = [
                'work_mode' => 'office',
                'office_id' => $context['office']->id,
                'location' => [
                    'latitude' => 12.9716,
                    'longitude' => 77.5946,
                    'accuracy_meters' => 10.0,
                    'captured_at' => '2026-12-02T08:00:00Z',
                ],
            ];
            $session = app(AttendanceService::class)->start($context['user'], $request, $data);

            $this->assertSame('manual_entry', $session->check_in_source);
            $this->assertSame('verified', $this->testConnection->table('attendance_location_records')
                ->where('attendance_session_id', $session->getKey())
                ->value('verification_status'));
            $this->assertSame(1, $this->testConnection->table('attendance_location_records')
                ->where('attendance_session_id', $session->getKey())->count());

            $this->assertThrowsConflict(fn () => app(AttendanceService::class)->start($context['user'], $request, $data));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_active_wfh_approval_exempts_location_and_revocation_immediately_reinstates_requirement(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $wfhRequestId = $this->testConnection->table('employee_wfh_requests')->insertGetId([
            'employee_id' => $context['employee']->id,
            'requested_by_user_id' => $context['user']->id,
            'period_type' => 'full_day',
            'reason' => 'Isolated attendance WFH exemption test.',
            'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => '2026-12-02 07:00:00',
            'ends_at_utc' => '2026-12-02 10:00:00',
            'status' => 'approved',
            'requested_at_utc' => '2026-12-01 08:00:00',
            'decided_by_user_id' => $context['otherUser']->id,
            'decided_at_utc' => '2026-12-01 09:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $attendance = app(AttendanceService::class);
        $request = Request::create('/api/v1/attendance/work-sessions', 'POST');

        try {
            $session = $attendance->start($context['user'], $request, ['work_mode' => 'remote']);
            $this->assertSame('not_provided', $this->testConnection->table('attendance_location_records')
                ->where('attendance_session_id', $session->getKey())
                ->value('verification_status'));

            $this->testConnection->table('employee_wfh_requests')->where('id', $wfhRequestId)->update([
                'status' => 'revoked',
                'revoked_by_user_id' => $context['otherUser']->id,
                'revoked_at_utc' => '2026-12-02 08:01:00',
                'revocation_reason' => 'Revoked for isolated verification.',
                'updated_at' => '2026-12-02 08:01:00',
            ]);

            $this->assertThrowsValidation(fn () => $attendance->end(
                $context['user'],
                $request,
                (int) $session->getKey(),
                [],
            ));
            $this->assertNull($session->fresh()->check_out_at_utc);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_break_sessions_are_serialized_and_end_after_the_start(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:30:00', 'UTC'));

        try {
            $attendance = app(AttendanceService::class);
            $break = $attendance->startBreak($context['user'], (int) $session->getKey(), ['break_type' => 'scheduled']);
            $this->assertSame('active', $break->status);
            $this->assertThrowsConflict(fn () => $attendance->startBreak(
                $context['user'],
                (int) $session->getKey(),
                ['break_type' => 'unscheduled'],
            ));

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:45:00', 'UTC'));
            $ended = $attendance->endBreak($context['user'], (int) $session->getKey(), (int) $break->getKey());
            $this->assertSame('ended', $ended->status);
            $this->assertSame(900, abs(
                CarbonImmutable::parse($ended->ended_at_utc)->getTimestamp()
                - CarbonImmutable::parse($ended->started_at_utc)->getTimestamp(),
            ));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_break_and_location_foreign_keys_reject_cross_employee_links_and_invalid_break_state(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_break_sessions')->insert([
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'employee_id' => $context['otherEmployee']->id,
            'started_by_user_id' => $context['user']->id,
            'break_type' => 'scheduled',
            'started_at_utc' => '2026-12-02 06:15:00',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));
        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_break_sessions')->insert([
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'employee_id' => $context['employee']->id,
            'started_by_user_id' => $context['user']->id,
            'break_type' => 'scheduled',
            'started_at_utc' => '2026-12-02 06:15:00',
            'status' => 'ended',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));
        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_location_records')->insert([
            'employee_id' => $context['otherEmployee']->id,
            'attendance_session_id' => $session->id,
            'system_access_session_id' => null,
            'approved_work_location_id' => null,
            'event_type' => 'attendance_checkin',
            'captured_at_utc' => '2026-12-02 06:00:00',
            'verification_status' => 'pending',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));
    }

    public function test_reconciliation_is_idempotent_keeps_sources_separate_and_never_marks_absence(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], [
            'attendance.reconciliation.run',
            'attendance.history.view.all',
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);

        $reconciler = app(AttendanceReconciliationService::class);
        $first = $reconciler->reconcile($context['user'], (int) $day->getKey());
        $second = $reconciler->reconcile($context['user'], (int) $day->getKey());

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame('partial', $second->biometric_status);
        $this->assertSame('missing', $second->system_session_status);
        $this->assertSame('missing', $second->tcr_status);
        $this->assertSame('review_required', $second->result_status);
        $this->assertSame(1, $this->testConnection->table('attendance_reconciliations')
            ->where('attendance_day_id', $day->getKey())->count());
        $this->assertSame(4, $this->testConnection->table('attendance_exceptions')
            ->where('attendance_day_id', $day->getKey())->count());
        $this->assertSame(3, $this->testConnection->table('biometric_attendance_punches')
            ->whereIn('id', [$context['punches'][0], $context['punches'][1], $context['otherPunch']])->count());

        AttendanceSession::query()->create([
            'attendance_day_id' => $day->getKey(),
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
        $this->testConnection->table('system_access_sessions')->insert([
            'employee_id' => $context['employee']->id,
            'session_fingerprint' => hash('sha256', $this->code('SESSION')),
            'logged_in_at_utc' => '2026-11-30 16:20:00',
            'logged_out_at_utc' => '2026-12-01 00:40:00',
            'status' => 'closed',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->testConnection->table('daily_tcr_reports')->insert([
            'employee_id' => $context['employee']->id,
            'submitted_by_user_id' => $context['user']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
            'version' => 1,
            'status' => 'submitted',
            'submitted_at_utc' => '2026-12-01 01:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $reconciled = $reconciler->reconcile($context['user'], (int) $day->getKey());
        $this->assertSame('present', $reconciled->biometric_status);
        $this->assertSame('present', $reconciled->system_session_status);
        $this->assertSame('submitted', $reconciled->tcr_status);
        $this->assertSame('tcr_pending', $reconciled->result_status);
        $this->assertSame(4, $this->testConnection->table('attendance_exceptions')
            ->where('attendance_day_id', $day->getKey())
            ->where('status', 'resolved')
            ->count());
    }

    public function test_correction_review_is_scoped_blocks_self_approval_and_preserves_raw_punch_evidence(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.corrections.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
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
        $corrections = app(AttendanceCorrectionService::class);
        $request = $corrections->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'proposed_at_utc' => '2026-11-30T16:40:00Z',
            'reason' => 'Correct a verified device timestamp variance.',
        ]);

        $this->assertSame('pending', $request->status);
        $this->assertSame('2026-11-30 16:30:00.000000', $request->original_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('2026-11-30 16:30:00.000000', $this->testConnection->table('biometric_attendance_punches')
            ->where('id', $context['punches'][0])->value('occurred_at_utc'));
        $this->assertThrowsConflict(fn () => $corrections->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'proposed_at_utc' => '2026-11-30T16:41:00Z',
            'reason' => 'A duplicate pending correction.',
        ]));
        $this->assertThrowsHttpStatus(
            fn () => $corrections->review($context['user'], (int) $request->getKey(), 'approved'),
            403,
        );

        $reviewer = $this->createUser('reviewer');
        $this->grantWorkspace($reviewer, [
            'attendance.history.view.all',
            'attendance.corrections.review.all',
        ]);
        $approved = $corrections->review($reviewer, (int) $request->getKey(), 'approved', 'Evidence reviewed.');

        $session->refresh();
        $this->assertSame('approved', $approved->status);
        $this->assertSame((int) $reviewer->getKey(), (int) $approved->reviewed_by_user_id);
        $this->assertSame('2026-11-30 16:40:00.000000', $session->check_in_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('approved_correction', $session->check_in_source);
        $this->assertSame((int) $context['punches'][0], (int) $session->check_in_punch_id);
        $this->assertSame('2026-11-30 16:30:00.000000', $this->testConnection->table('biometric_attendance_punches')
            ->where('id', $context['punches'][0])->value('occurred_at_utc'));
        $this->assertSame(1, $this->testConnection->table('audit_logs')
            ->where('entity_type', 'attendance_correction_request')
            ->where('entity_id', $request->getKey())
            ->where('action', 'attendance.correction.approved')
            ->count());
        $this->assertThrowsConflict(fn () => $corrections->review($reviewer, (int) $request->getKey(), 'approved'));
    }

    public function test_team_attendance_scope_requires_an_effective_team_lead_assignment(): void
    {
        $context = $this->createContext();
        $thirdUser = $this->createUser('third');
        $thirdEmployee = $this->createEmployee($thirdUser, $context['designation'], $context['office']);
        $team = $this->testConnection->table('teams')->insertGetId([
            'department_id' => $context['department']->id,
            'office_id' => $context['office']->id,
            'code' => $this->code('TEAM'),
            'name' => 'Attendance leader scope test team',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $otherTeam = $this->testConnection->table('teams')->insertGetId([
            'department_id' => $context['department']->id,
            'office_id' => $context['office']->id,
            'code' => $this->code('TEAM'),
            'name' => 'Attendance unrelated scope test team',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $effectiveFrom = CarbonImmutable::now('UTC')->subDay();
        foreach ([[$team, $context['employee']], [$team, $context['otherEmployee']], [$otherTeam, $thirdEmployee]] as [$teamId, $member]) {
            $this->testConnection->table('team_members')->insert([
                'employee_id' => $member->id,
                'team_id' => $teamId,
                'membership_type' => 'primary',
                'status' => 'active',
                'effective_from' => $effectiveFrom,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }
        $this->testConnection->table('team_lead_assignments')->insert([
            'team_id' => $team,
            'employee_id' => $context['employee']->id,
            'assigned_by_user_id' => $context['user']->id,
            'status' => 'active',
            'effective_from' => $effectiveFrom,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->grantWorkspace($context['user'], ['attendance.history.view.team']);

        $visibleIds = app(AttendanceAuthorization::class)->viewableEmployees($context['user'])
            ->pluck('employees.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $this->assertEqualsCanonicalizing([$context['employee']->id, $context['otherEmployee']->id], $visibleIds);

        $this->grantWorkspace($context['otherUser'], ['attendance.history.view.team']);
        $nonLeaderIds = app(AttendanceAuthorization::class)->viewableEmployees($context['otherUser'])->pluck('employees.id')->all();
        $this->assertSame([], $nonLeaderIds);
    }

    public function test_department_attendance_scope_does_not_include_other_departments(): void
    {
        $context = $this->createContext();
        $otherDepartment = Department::query()->create([
            'code' => $this->code('DEP'),
            'name' => 'Attendance unrelated department',
        ]);
        $otherDesignation = Designation::query()->create([
            'department_id' => $otherDepartment->id,
            'code' => $this->code('DSG'),
            'name' => 'Attendance unrelated designation',
        ]);
        $outsideEmployee = $this->createEmployee(
            $this->createUser('outside-department'),
            $otherDesignation,
            $context['office'],
        );
        $this->grantWorkspace($context['user'], ['attendance.history.view.department']);

        $authorization = app(AttendanceAuthorization::class);
        $visibleIds = $authorization->viewableEmployees($context['user'])
            ->pluck('employees.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $this->assertEqualsCanonicalizing(
            [$context['employee']->id, $context['otherEmployee']->id],
            $visibleIds,
        );
        $this->assertThrowsHttpStatus(
            fn () => $authorization->assertCanViewEmployee($context['user'], $outsideEmployee),
            404,
        );
    }

    public function test_overtime_submission_uses_multiple_owned_closed_sessions_and_partial_approval_is_scoped(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['overtime.requests.manage-own', 'overtime.requests.review.direct', 'attendance.corrections.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $sessions = [];
        foreach ([['2026-12-01 00:35:00', '2026-12-01 01:35:00'], ['2026-12-01 02:00:00', '2026-12-01 03:00:00']] as $index => [$in, $out]) {
            $sessions[] = AttendanceSession::query()->create([
                'attendance_day_id' => $day->id,
                'employee_id' => $context['employee']->id,
                'session_number' => $index + 1,
                'check_in_at_utc' => $in,
                'check_in_source' => 'manual_entry',
                'check_out_at_utc' => $out,
                'check_out_source' => 'manual_entry',
                'work_mode' => $index === 0 ? 'office' : 'remote',
                'office_id' => $index === 0 ? $context['office']->id : null,
            ]);
        }
        $service = app(OvertimeRequestService::class);
        $input = [
            'attendance_day_id' => $day->id,
            'attendance_session_ids' => array_map(fn ($session) => $session->id, $sessions),
            'requested_minutes' => 100,
            'reason' => 'Completed urgent assigned work after the regular shift.',
            'regular_work_summary' => 'Completed assigned tasks during the scheduled shift.',
            'overtime_work_summary' => 'Resolved the urgent customer issue after the scheduled shift.',
        ];
        $this->assertThrowsValidation(fn () => $service->submit($context['user'], array_replace($input, ['regular_work_summary' => '  '])));
        $request = $service->submit($context['user'], $input);
        $this->assertSame('submitted', $request->status);
        $this->assertSame(120, $request->eligible_minutes);
        $this->assertSame(2, $this->testConnection->table('overtime_request_sessions')->where('overtime_request_id', $request->id)->count());
        $report = $request->latestWorkReport;
        $this->assertSame($input['regular_work_summary'], $report->regular_work_summary);
        $this->assertSame($input['overtime_work_summary'], $report->work_summary);
        $this->assertSame(120, $report->reported_minutes);
        $ownerRequest = Request::create('/api/v1/overtime/me/requests', 'GET');
        $ownerRequest->setUserResolver(fn () => $context['user']);
        $ownerPayload = json_decode(app(OvertimeRequestController::class)->own($ownerRequest, $service)->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($input['regular_work_summary'], $ownerPayload['data'][0]['regular_work_summary']);
        $this->assertSame($input['overtime_work_summary'], $ownerPayload['data'][0]['overtime_work_summary']);
        $this->assertThrowsConflict(fn () => $service->submit($context['user'], $input));
        $this->assertThrowsHttpStatus(fn () => $service->decide($context['user'], $request->id, 'approved', 100, null), 403);
        $correction = app(AttendanceCorrectionService::class)->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $sessions[0]->id,
            'boundary' => 'check_out',
            'action' => 'change',
            'proposed_at_utc' => '2026-12-01T01:40:00Z',
            'reason' => 'Review a recorded device boundary after overtime submission.',
        ]);
        $this->grantWorkspace($context['otherUser'], ['overtime.requests.review.direct', 'attendance.corrections.review.all']);
        $this->assertThrowsHttpStatus(fn () => $service->decide($context['otherUser'], $request->id, 'approved', 100, null), 404);
        $this->assertThrowsConflict(fn () => app(AttendanceCorrectionService::class)->review($context['otherUser'], $correction->id, 'approved'));

        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->assertSame(1, $service->reviewQueue($context['otherUser'], 20)->total());
        $reviewRequest = Request::create('/api/v1/overtime/requests/review-queue', 'GET');
        $reviewRequest->setUserResolver(fn () => $context['otherUser']);
        $queueResponse = app(OvertimeRequestController::class)->reviewQueue($reviewRequest, $service);
        $queuePayload = json_decode($queueResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($input['regular_work_summary'], $queuePayload['data'][0]['regular_work_summary']);
        $this->assertSame($input['overtime_work_summary'], $queuePayload['data'][0]['overtime_work_summary']);
        $approved = $service->decide($context['otherUser'], $request->id, 'approved', 70, 'Verified the completed work.');
        $this->assertSame('approved', $approved->status);
        $this->assertSame(70, $approved->approved_minutes);
        $this->assertSame($input['overtime_work_summary'], $approved->fresh()->latestWorkReport->work_summary);
        $this->assertSame(1, $this->testConnection->table('overtime_work_reports')->where('overtime_request_id', $request->id)->count());
        $this->assertSame(2, $this->testConnection->table('approval_record_history')->where('approval_record_id',
            $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')->where('request_id', $request->id)->value('id'))->count());
        $this->assertThrowsConflict(fn () => $service->decide($context['otherUser'], $request->id, 'approved', 80, null));
        $this->assertThrowsConflict(fn () => app(AttendanceCorrectionService::class)->review($context['otherUser'], $correction->id, 'approved'));
        $this->assertQueryFails(fn () => $this->testConnection->table('overtime_requests')->where('id', $request->id)->update(['approved_minutes' => 121]));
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

    private function assertThrowsConflict(callable $operation): void
    {
        try {
            $operation();
            $this->fail('A conflicting attendance operation must be rejected.');
        } catch (ConflictHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertThrowsHttpStatus(callable $operation, int $status): void
    {
        try {
            $operation();
            $this->fail('The unauthorized attendance operation must be rejected.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    /** @param list<string> $permissions */
    private function grantWorkspace(User $user, array $permissions): void
    {
        $roleName = 'Attendance Test '.$this->suffix();
        $role = Role::query()->create(['name' => $roleName, 'guard_name' => 'web']);
        $records = collect($permissions)->map(fn (string $name) => Permission::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]));
        $role->givePermissionTo($records);
        $user->assignRole($role);
        $this->selectWorkspaceForTest($user, $roleName);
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
