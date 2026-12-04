<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Team;
use App\Models\User;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use App\Services\Projects\ProjectMembershipService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PDO;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ProjectManagementTest extends TestCase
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
            $this->markTestSkipped('The dedicated isolated MySQL database is required.');
        }
        $this->assertSame('127.0.0.1', $settings['HOST']);
        $this->assertSame('13318', $settings['PORT']);
        $this->assertSame('eev_workforce_test', $settings['DATABASE']);
        $this->assertSame('eev_test_runner', $settings['USERNAME']);
        $this->previousConnection = config('database.default');
        config(['database.connections.project_test' => [
            'driver' => 'mysql', 'host' => $settings['HOST'], 'port' => $settings['PORT'],
            'database' => $settings['DATABASE'], 'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'], 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            'engine' => 'InnoDB', 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'],
                PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('project_test');
        DB::setDefaultConnection('project_test');
        $identity = DB::selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $this->seed(DatabaseSeeder::class);
        DB::beginTransaction();
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::rollBack();
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('project_test');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        parent::tearDown();
    }

    public function test_catalogue_enforces_scope_financial_boundary_and_lifecycle_history(): void
    {
        $org = $this->organization();
        $admin = $this->employee($org, 'Admin');
        $worker = $this->employee($org, 'Employee');
        $this->authenticate($admin['user'], 'Admin');
        $code = $this->code('PRJ');
        $payload = [
            'project_code' => $code, 'name' => 'Synthetic project', 'client_or_partner' => 'Example client',
            'description' => 'Synthetic test work', 'project_manager_employee_id' => $admin['employee']->id,
            'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(),
        ];
        $project = $this->postJson('/api/v1/projects', $payload)->assertCreated()->json('data');
        $this->assertArrayNotHasKey('approved_budget', $project);
        $this->assertArrayNotHasKey('expected_revenue', $project);
        $this->postJson('/api/v1/projects', [...$payload, 'project_code' => $this->code('PRJ'),
            'approved_budget' => 100])->assertUnprocessable()->assertJsonValidationErrors('approved_budget');
        $this->postJson('/api/v1/projects', $payload)->assertUnprocessable()->assertJsonValidationErrors('project_code');
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'planning'])->assertUnprocessable();
        $this->getJson('/api/v1/projects/'.$project['id'].'/history')->assertOk()
            ->assertJsonPath('meta.total', 2);
        $this->authenticate($worker['user'], 'Employee');
        $this->getJson('/api/v1/projects/'.$project['id'])->assertNotFound();
        $this->postJson('/api/v1/projects/'.$project['id'].'/archive')->assertForbidden();
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/projects/'.$project['id'].'/archive')->assertOk()
            ->assertJsonPath('data.status', 'archived');
    }

    public function test_allocation_rejects_unrelated_people_and_task_completion_requires_reviewer(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        $disabled = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->teamMember($org['team']->id, $disabled['employee']->id);
        $disabled['user']->forceFill(['account_status' => 'disabled'])->save();
        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $eligibleUrl = '/api/v1/projects/'.$project['id'].'/eligible-employees?team_id='.$org['team']->id;
        $this->getJson($eligibleUrl)->assertOk()
            ->assertJsonFragment(['employee_number' => $worker['employee']->employee_number])
            ->assertJsonMissing(['employee_number' => $outsider['employee']->employee_number])
            ->assertJsonMissing(['employee_number' => $disabled['employee']->employee_number]);
        $assignment = [
            'employee_id' => $worker['employee']->id, 'team_id' => $org['team']->id,
            'project_role' => 'Developer', 'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ];
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            ...$assignment, 'employee_id' => $outsider['employee']->id,
        ])->assertForbidden();
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            ...$assignment, 'employee_id' => $disabled['employee']->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', $assignment)->assertCreated();
        $this->getJson($eligibleUrl)->assertOk()
            ->assertJsonMissing(['employee_number' => $worker['employee']->employee_number]);
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', $assignment)->assertStatus(409);
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Synthetic deliverable', 'assigned_employee_id' => $worker['employee']->id,
            'assigned_team_id' => $org['team']->id, 'priority' => 'high',
            'due_on' => now()->addWeek()->toDateString(),
        ])->assertCreated()->json('data');
        $this->authenticate($worker['user'], 'Employee');
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'in_progress'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'pending_review'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'completed'])->assertForbidden();
        $this->getJson('/api/v1/project-dashboard/employee')->assertOk();
        $this->authenticate($manager['user'], 'Manager');
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/status',
            ['status' => 'completed'])->assertOk()->assertJsonPath('data.completion_percent', 100);
        $this->getJson('/api/v1/project-dashboard/team')->assertOk();
        $this->assertSame(4, DB::table('project_task_status_history')->where('project_task_id', $task['id'])->count());
    }

    public function test_task_access_reassignment_and_history_stay_scoped(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $first = $this->employee($org, 'Employee');
        $second = $this->employee($org, 'Employee');
        foreach ([$manager, $first, $second] as $person) {
            $this->teamMember($org['team']->id, $person['employee']->id);
        }
        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $memberIds = [];
        foreach ([$first, $second] as $person) {
            $memberIds[] = $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
                'employee_id' => $person['employee']->id, 'team_id' => $org['team']->id,
                'project_role' => 'Developer', 'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
            ])->assertCreated()->json('data.id');
        }
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Scoped task', 'assigned_employee_id' => $first['employee']->id,
            'assigned_team_id' => $org['team']->id,
        ])->assertCreated()->json('data');
        $url = '/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'];
        $this->authenticate($second['user'], 'Employee');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/comments', ['body' => 'Unauthorized'])->assertForbidden();
        $this->authenticate($manager['user'], 'Manager');
        sleep(1); // The existing assignment timestamps have one-second precision.
        $this->postJson($url.'/reassign', [
            'employee_id' => $second['employee']->id, 'team_id' => $org['team']->id,
        ])->assertOk();
        $this->assertSame(2, DB::table('project_task_assignments')->where('project_task_id', $task['id'])->count());
        $this->getJson($url.'/assignments')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/project-dashboard/team')->assertOk()
            ->assertJsonCount(1, 'data.recent_reassignments')
            ->assertJsonStructure(['data' => ['projects', 'allocations', 'workloads',
                'pending_reviews', 'deliverables', 'recent_reassignments']]);
        $this->postJson($url.'/reassign', [
            'employee_id' => $second['employee']->id, 'team_id' => $org['team']->id,
        ])->assertStatus(409);
        $this->authenticate($first['user'], 'Employee');
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/assignments')->assertForbidden();
        $this->authenticate($second['user'], 'Employee');
        $this->getJson($url)->assertOk();
        $this->authenticate($manager['user'], 'Manager');
        $this->postJson('/api/v1/projects/'.$project['id'].'/members/'.$memberIds[1].'/end')->assertOk();
        $this->authenticate($second['user'], 'Employee');
        $this->postJson($url.'/status', ['status' => 'in_progress'])->assertForbidden();
    }

    public function test_project_dates_archival_and_private_attachment_fail_closed(): void
    {
        $org = $this->organization();
        $admin = $this->employee($org, 'Admin');
        $worker = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->authenticate($admin['user'], 'Admin');
        $project = $this->project($admin['employee']->id);
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            'employee_id' => $worker['employee']->id, 'team_id' => $org['team']->id,
            'project_role' => 'Developer', 'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ])->assertCreated();
        $this->travel(6)->seconds();
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Outside project', 'due_on' => now()->addYear()->toDateString(),
        ])->assertUnprocessable();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Private document task', 'assigned_employee_id' => $worker['employee']->id,
            'assigned_team_id' => $org['team']->id,
        ])->assertCreated()->json('data');
        $url = '/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'];
        $this->patchJson($url, ['due_on' => now()->addYear()->toDateString()])->assertUnprocessable();
        config(['employee-documents.scanner_binary' => null]);
        $this->post($url.'/attachments', ['file' => UploadedFile::fake()->createWithContent(
            'synthetic.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n")], ['Accept' => 'application/json'])
            ->assertStatus(503);
        $this->assertSame(0, DB::table('project_task_attachments')->where('project_task_id', $task['id'])->count());
        $this->postJson('/api/v1/projects/'.$project['id'].'/archive')->assertOk();
        $this->postJson($url.'/status', ['status' => 'in_progress'])->assertStatus(409);
    }

    public function test_two_database_connections_serialize_member_reassignment(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $this->teamMember($org['team']->id, $manager['employee']->id);
        $this->teamMember($org['team']->id, $worker['employee']->id);
        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project($manager['employee']->id);
        $payload = [
            'employee_id' => $worker['employee']->id,
            'team_id' => $org['team']->id,
            'project_role' => 'Developer',
            'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP'),
        ];
        $membershipId = $this->postJson('/api/v1/projects/'.$project['id'].'/members', $payload)
            ->assertCreated()->json('data.id');

        // Commit only this synthetic fixture so the second MySQL connection can see it.
        DB::commit();
        config(['database.connections.project_test_contender' => config('database.connections.project_test')]);
        DB::purge('project_test_contender');
        try {
            sleep(1); // Membership timestamps may be stored with second precision.
            DB::connection('project_test')->beginTransaction();
            DB::table('projects')->where('id', $project['id'])->lockForUpdate()->firstOrFail();
            DB::connection('project_test_contender')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('project_test_contender');
            try {
                app(ProjectMembershipService::class)->assign($manager['user'], (int) $project['id'],
                    [...$payload, 'project_role' => 'Reviewer',
                        'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP')], (int) $membershipId);
                $this->fail('A competing reassignment must wait for the locked project.');
            } catch (QueryException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0));
            } finally {
                DB::setDefaultConnection('project_test');
            }
            DB::connection('project_test')->commit();
            $new = app(ProjectMembershipService::class)->assign($manager['user'], (int) $project['id'],
                [...$payload, 'project_role' => 'Reviewer',
                    'effective_from_utc' => now('UTC')->format('Y-m-d\TH:i:sP')], (int) $membershipId);
            $this->assertSame('ended', DB::table('project_members')->where('id', $membershipId)->value('status'));
            $this->assertSame('active', $new['status']);
            $this->assertSame(1, DB::table('project_members')->where('project_id', $project['id'])
                ->where('status', 'active')->count());
        } finally {
            DB::setDefaultConnection('project_test');
            foreach (['project_test_contender', 'project_test'] as $connection) {
                if (DB::connection($connection)->transactionLevel() > 0) {
                    DB::connection($connection)->rollBack();
                }
            }
            DB::table('notifications')->where('notifiable_type', $manager['user']->getMorphClass())
                ->whereIn('notifiable_id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('audit_logs')->where('actor_user_id', $manager['user']->id)->delete();
            DB::table('project_members')->where('project_id', $project['id'])->delete();
            DB::table('projects')->where('id', $project['id'])->delete();
            DB::table('team_members')->where('team_id', $org['team']->id)->delete();
            DB::table('model_has_roles')->where('model_type', $manager['user']->getMorphClass())
                ->whereIn('model_id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('employees')->whereIn('id', [$manager['employee']->id, $worker['employee']->id])->delete();
            DB::table('users')->whereIn('id', [$manager['user']->id, $worker['user']->id])->delete();
            DB::table('teams')->where('id', $org['team']->id)->delete();
            DB::table('offices')->where('id', $org['office']->id)->delete();
            DB::table('designations')->where('id', $org['designation']->id)->delete();
            DB::table('departments')->where('id', $org['designation']->department_id)->delete();
            DB::beginTransaction(); // Match the existing test fixture's tearDown contract.
        }
    }

    public function test_task_time_tracking_serializes_employee_starts_and_preserves_scoped_idempotent_history(): void
    {
        $org = $this->organization();
        $manager = $this->employee($org, 'Manager');
        $worker = $this->employee($org, 'Employee');
        $outsider = $this->employee($org, 'Employee');
        foreach ([$manager, $worker, $outsider] as $person) {
            $this->teamMember($org['team']->id, $person['employee']->id);
        }

        $this->authenticate($manager['user'], 'Manager');
        $project = $this->project((int) $manager['employee']->id);
        $this->postJson('/api/v1/projects/'.$project['id'].'/members', [
            'employee_id' => $worker['employee']->id,
            'team_id' => $org['team']->id,
            'project_role' => 'Developer',
            'effective_from_utc' => now('UTC')->addSeconds(5)->format('Y-m-d\TH:i:sP'),
        ])->assertCreated();
        sleep(6);
        $this->postJson('/api/v1/projects/'.$project['id'].'/status', ['status' => 'active'])->assertOk();
        $task = $this->postJson('/api/v1/projects/'.$project['id'].'/tasks', [
            'title' => 'Task timer integration fixture',
            'assigned_employee_id' => $worker['employee']->id,
            'assigned_team_id' => $org['team']->id,
        ])->assertCreated()->json('data');
        $assignmentId = (int) DB::table('project_task_assignments')
            ->where('project_task_id', $task['id'])->where('employee_id', $worker['employee']->id)
            ->where('status', 'active')->value('id');

        $this->authenticate($worker['user'], 'Employee');
        $accessSessionId = $this->createTaskTimerAccessSession((int) $worker['employee']->id, true);
        $attendance = $this->createTaskTimerAttendance((int) $worker['employee']->id, (int) $worker['employee']->office_id);
        $outsiderAccessSessionId = $this->createTaskTimerAccessSession((int) $outsider['employee']->id);
        $outsiderAttendance = $this->createTaskTimerAttendance((int) $outsider['employee']->id, (int) $outsider['employee']->office_id);
        $client = ['source' => 'browser', 'system_access_session_id' => $accessSessionId, 'desktop_device_id' => null];
        $firstEvent = (string) Str::uuid();
        $started = false;
        try {
            // Commit only these synthetic fixtures so the independent MySQL connection can contend on the employee lock.
            DB::commit();
            $started = true;
            config(['database.connections.project_test_contender' => config('database.connections.project_test')]);
            DB::purge('project_test_contender');

            DB::connection('project_test')->beginTransaction();
            DB::connection('project_test')->table('employees')->where('id', $worker['employee']->id)
                ->lockForUpdate()->firstOrFail();
            DB::connection('project_test_contender')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('project_test_contender');
            try {
                app(EmployeeTaskTimeTrackingService::class)->start(
                    $worker['user'], (int) $project['id'], (int) $task['id'], $firstEvent, $client,
                );
                $this->fail('A simultaneous task start must wait for the employee serialization lock.');
            } catch (QueryException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0));
            } finally {
                DB::setDefaultConnection('project_test');
            }
            DB::connection('project_test')->commit();

            $tracking = app(EmployeeTaskTimeTrackingService::class);
            $first = $tracking->start($worker['user'], (int) $project['id'], (int) $task['id'], $firstEvent, $client);
            $startReplay = $tracking->start($worker['user'], (int) $project['id'], (int) $task['id'], $firstEvent, $client);
            $this->assertSame($first->id, $startReplay->id);
            $this->assertSame(1, DB::table('employee_task_time_intervals')
                ->where('employee_id', $worker['employee']->id)->whereNull('ended_at_utc')->count());
            try {
                $tracking->start($worker['user'], (int) $project['id'], (int) $task['id'], (string) Str::uuid(), $client);
                $this->fail('A second active timer must be rejected.');
            } catch (ConflictHttpException) {
                $this->assertSame(1, DB::table('employee_task_time_intervals')
                    ->where('employee_id', $worker['employee']->id)->whereNull('ended_at_utc')->count());
            }

            $this->authenticate($outsider['user'], 'Employee');
            $this->getJson('/api/v1/attendance/me/task-time/current')->assertOk()->assertJsonPath('data', null);
            try {
                app(EmployeeTaskTimeTrackingService::class)->start(
                    $outsider['user'], (int) $project['id'], (int) $task['id'], (string) Str::uuid(),
                    ['source' => 'browser', 'system_access_session_id' => $outsiderAccessSessionId, 'desktop_device_id' => null],
                );
                $this->fail('An unrelated employee must not start the task timer.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }

            // A valid attendance context for another employee cannot be paired with the worker's task assignment.
            $invalidStart = CarbonImmutable::now('UTC');
            $invalidEnd = $invalidStart->addSecond();
            $this->assertThrows(fn () => DB::table('employee_task_time_intervals')->insert([
                'employee_id' => $outsider['employee']->id,
                'project_id' => $project['id'],
                'project_task_id' => $task['id'],
                'project_task_assignment_id' => $assignmentId,
                'attendance_day_id' => $outsiderAttendance['day_id'],
                'attendance_session_id' => $outsiderAttendance['session_id'],
                'official_duty_request_id' => null,
                'system_access_session_id' => $outsiderAccessSessionId,
                'desktop_device_id' => null,
                'started_by_user_id' => $outsider['user']->id,
                'ended_by_user_id' => $outsider['user']->id,
                'source' => 'browser',
                'started_at_utc' => $invalidStart->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => $invalidEnd->format('Y-m-d H:i:s.u'),
                'end_reason' => 'stopped',
                'started_event_id' => (string) Str::uuid(),
                'started_event_hash' => hash('sha256', 'invalid cross-employee assignment'),
                'ended_event_id' => (string) Str::uuid(),
                'ended_event_hash' => hash('sha256', 'invalid cross-employee close'),
                'created_at' => $invalidStart->format('Y-m-d H:i:s.u'),
                'updated_at' => $invalidStart->format('Y-m-d H:i:s.u'),
            ]), QueryException::class);

            $this->authenticate($worker['user'], 'Employee');
            $stopEvent = (string) Str::uuid();
            usleep(100000);
            $stopped = $tracking->stop($worker['user'], (int) $project['id'], (int) $task['id'], $stopEvent, $client);
            $stopReplay = $tracking->stop($worker['user'], (int) $project['id'], (int) $task['id'], $stopEvent, $client);
            $this->assertSame($stopped->id, $stopReplay->id);
            $this->assertSame('stopped', DB::table('employee_task_time_intervals')->where('id', $first->id)->value('end_reason'));
            $this->assertNotNull(DB::table('employee_task_time_intervals')->where('id', $first->id)->value('ended_at_utc'));
            $this->assertNull($tracking->current($worker['user']));
            $this->postJson('/api/v1/projects/'.$project['id'].'/tasks/'.$task['id'].'/task-time/start',
                ['event_id' => (string) Str::uuid(), 'employee_id' => $worker['employee']->id])
                ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        } finally {
            DB::setDefaultConnection('project_test');
            foreach (['project_test_contender', 'project_test'] as $connection) {
                if (DB::connection($connection)->transactionLevel() > 0) {
                    DB::connection($connection)->rollBack();
                }
            }

            if ($started) {
                DB::connection('project_test')->beginTransaction();
                DB::connection('project_test')->table('employee_task_time_intervals')
                    ->where('employee_id', $worker['employee']->id)->delete();
                DB::connection('project_test')->table('attendance_sessions')
                    ->whereIn('employee_id', [$worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('attendance_days')
                    ->whereIn('employee_id', [$worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('system_access_sessions')
                    ->whereIn('employee_id', [$worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('project_task_status_history')
                    ->where('project_task_id', $task['id'])->delete();
                DB::connection('project_test')->table('project_task_assignments')
                    ->where('project_task_id', $task['id'])->delete();
                DB::connection('project_test')->table('project_tasks')->where('project_id', $project['id'])->delete();
                DB::connection('project_test')->table('notifications')->whereIn('notifiable_id', [
                    $manager['user']->id, $worker['user']->id, $outsider['user']->id,
                ])->delete();
                DB::connection('project_test')->table('audit_logs')->where('actor_user_id', $manager['user']->id)->delete();
                DB::connection('project_test')->table('project_members')->where('project_id', $project['id'])->delete();
                DB::connection('project_test')->table('projects')->where('id', $project['id'])->delete();
                DB::connection('project_test')->table('team_members')->where('team_id', $org['team']->id)->delete();
                DB::connection('project_test')->table('model_has_roles')->where('model_type', $manager['user']->getMorphClass())
                    ->whereIn('model_id', [$manager['user']->id, $worker['user']->id, $outsider['user']->id])->delete();
                DB::connection('project_test')->table('employees')
                    ->whereIn('id', [$manager['employee']->id, $worker['employee']->id, $outsider['employee']->id])->delete();
                DB::connection('project_test')->table('users')
                    ->whereIn('id', [$manager['user']->id, $worker['user']->id, $outsider['user']->id])->delete();
                DB::connection('project_test')->table('teams')->where('id', $org['team']->id)->delete();
                DB::connection('project_test')->table('offices')->where('id', $org['office']->id)->delete();
                DB::connection('project_test')->table('designations')->where('id', $org['designation']->id)->delete();
                DB::connection('project_test')->table('departments')->where('id', $org['designation']->department_id)->delete();
                DB::connection('project_test')->commit();
                DB::connection('project_test')->beginTransaction();
            }

            DB::purge('project_test_contender');
        }
    }

    private function organization(): array
    {
        $suffix = strtoupper(bin2hex(random_bytes(5)));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Test department']);
        $designation = Designation::query()->create(['department_id' => $department->id,
            'code' => 'DSG-'.$suffix, 'name' => 'Test designation']);
        $office = Office::query()->create(['code' => 'OFF-'.$suffix, 'name' => 'Test office']);
        $team = Team::query()->create(['department_id' => $department->id, 'office_id' => $office->id,
            'code' => 'TEM-'.$suffix, 'name' => 'Test team']);

        return compact('designation', 'office', 'team');
    }

    private function employee(array $org, string $role): array
    {
        $user = User::query()->create(['name' => 'Test '.$role, 'email' => strtolower($role).'-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => bin2hex(random_bytes(24))]);
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => now('UTC'),
            'must_change_password' => false, 'password_changed_at' => now('UTC')])->save();
        $user->assignRole(Role::findByName($role, 'web'));
        $employee = Employee::query()->create(['user_id' => $user->id, 'designation_id' => $org['designation']->id,
            'office_id' => $org['office']->id, 'employee_number' => $this->code('EMP'),
            'employment_started_at' => now()->subYear()->toDateString()]);

        return compact('user', 'employee');
    }

    private function teamMember(int $teamId, int $employeeId): void
    {
        DB::table('team_members')->insert(['team_id' => $teamId, 'employee_id' => $employeeId,
            'membership_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    private function createTaskTimerAccessSession(int $employeeId, bool $currentSession = false): int
    {
        $session = app('session')->driver();
        $session->start();
        $fingerprint = $currentSession ? hash('sha256', $session->getId()) : hash('sha256', Str::random(48));
        $now = CarbonImmutable::now('UTC');

        return DB::table('system_access_sessions')->insertGetId([
            'employee_id' => $employeeId,
            'session_fingerprint' => $fingerprint,
            'logged_in_at_utc' => $now->subMinute()->format('Y-m-d H:i:s.u'),
            'status' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }

    /** @return array{day_id:int,session_id:int} */
    private function createTaskTimerAttendance(int $employeeId, int $officeId): array
    {
        $now = CarbonImmutable::now('UTC');
        $dayId = DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId,
            'shift_id' => null,
            'office_id' => $officeId,
            'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata',
            'status' => 'open',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId,
            'employee_id' => $employeeId,
            'session_number' => 1,
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $officeId,
            'status' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        return ['day_id' => $dayId, 'session_id' => $sessionId];
    }

    private function project(int $managerId): array
    {
        return $this->postJson('/api/v1/projects', [
            'project_code' => $this->code('PRJ'), 'name' => 'Synthetic project',
            'client_or_partner' => 'Example client', 'description' => 'Test work',
            'project_manager_employee_id' => $managerId,
            'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(),
        ])->assertCreated()->json('data');
    }

    private function authenticate(User $user, string $role): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $role);
        Sanctum::actingAs($user, [], 'web');
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper(bin2hex(random_bytes(6)));
    }
}
