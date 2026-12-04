<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RbacFoundationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'hashing.argon.memory' => 8192,
            'hashing.argon.threads' => 1,
            'hashing.argon.time' => 1,
        ]);

        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];

        $this->assertCount(1, $permissionMigrations, 'Expected exactly one published Spatie migration.');
        $this->assertCount(1, $sanctumMigrations, 'Expected exactly one published Sanctum migration.');

        $migrations = [
            base_path('database/migrations/0001_01_01_000000_create_users_table.php'),
            $sanctumMigrations[0],
            $permissionMigrations[0],
        ];

        foreach ($migrations as $migration) {
            $this->assertFileExists($migration);
            $exitCode = Artisan::call('migrate', [
                '--database' => 'sqlite',
                '--path' => $migration,
                '--realpath' => true,
                '--force' => true,
            ]);

            $this->assertSame(0, $exitCode, Artisan::output());
        }

        $this->seed(DatabaseSeeder::class);

        Route::get('/__tests/rbac/manage-roles', fn () => response()->noContent())
            ->middleware(['auth:web', 'permission:roles.assign']);

        Route::post('/__tests/rbac/users/{user}/admin-role', function (User $user) {
            $user->assignRole(Role::findByName('Admin', 'web'));

            return response()->noContent();
        })->middleware(['auth:web', 'permission:roles.assign']);
    }

    public function test_permissions_from_multiple_web_roles_are_combined(): void
    {
        $permission = Permission::query()->create([
            'name' => 'reports.read',
            'guard_name' => 'web',
        ]);

        Role::findByName('Team Leader', 'web')->givePermissionTo($permission);

        $user = $this->createUser('multi-role@example.test');
        $user->assignRole(
            Role::findByName('Employee', 'web'),
            Role::findByName('Team Leader', 'web'),
        );

        $this->assertCount(2, $user->fresh()->roles);
        $this->assertTrue($user->fresh()->can('reports.read'));
        $this->assertSame('web', Guard::getDefaultName($user));
    }

    public function test_role_seed_is_idempotent_and_assigns_scoped_permissions_without_assigning_users(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(5, Role::query()->where('guard_name', 'web')->count());
        $permissions = Permission::query()->where('guard_name', 'web')->orderBy('name')->pluck('name')->all();
        $this->assertSame([
            'attendance.corrections.manage-own',
            'attendance.corrections.review.all',
            'attendance.corrections.review.department',
            'attendance.corrections.review.team',
            'attendance.history.export-own',
            'attendance.history.export.all',
            'attendance.history.export.department',
            'attendance.history.export.team',
            'attendance.history.view-own',
            'attendance.history.view.all',
            'attendance.history.view.department',
            'attendance.history.view.team',
            'attendance.import.all',
            'attendance.import.department',
            'attendance.import.team',
            'attendance.reconciliation.run',
            'attendance.sessions.manage-own',
            'attendance.work-summary.submit-own',
            'biometric.devices.manage.all',
            'biometric.devices.manage.department',
            'biometric.mappings.manage.all',
            'biometric.mappings.manage.department',
            'biometric.mappings.manage.team',
            'desktop.devices.manage-own',
            'desktop.devices.manage.all',
            'desktop.devices.manage.department',
            'desktop.devices.manage.team',
            'desktop.presence.view-own',
            'desktop.presence.view.all',
            'desktop.presence.view.department',
            'desktop.presence.view.team',
            'employees.chart.view',
            'employees.documents.download-own',
            'employees.documents.download.all',
            'employees.documents.requirements.manage',
            'employees.documents.review.all',
            'employees.documents.salary.manage',
            'employees.documents.upload-own',
            'employees.documents.upload.all',
            'employees.invite',
            'employees.lifecycle.manage',
            'employees.profile.manage-own',
            'employees.profile.view-own',
            'employees.provision',
            'employees.reporting.view',
            'employees.team-members.manage',
            'employees.team-members.view',
            'finance.approvals.review',
            'finance.employee-costs.manage',
            'finance.employee-costs.view',
            'finance.expense-allocations.manage',
            'finance.expenses.manage',
            'finance.expenses.submit',
            'finance.invoices.manage',
            'finance.organization.manage',
            'finance.organization.view',
            'finance.policy.manage',
            'finance.project.view',
            'finance.revenue.manage',
            'official-duty.requests.assign',
            'official-duty.requests.decide',
            'official-duty.requests.manage-own',
            'organization.chart.view',
            'organization.departments.archive',
            'organization.departments.manage',
            'organization.departments.view',
            'organization.designations.archive',
            'organization.designations.manage',
            'organization.designations.view',
            'organization.employee-offices.manage',
            'organization.offices.archive',
            'organization.offices.geofence.manage',
            'organization.offices.manage',
            'organization.offices.view',
            'organization.reporting.manage',
            'organization.reporting.view',
            'organization.structure.manage',
            'organization.structure.view',
            'organization.team-leadership.manage',
            'organization.teams.archive',
            'organization.teams.manage',
            'organization.teams.view',
            'overtime.requests.manage-own',
            'overtime.requests.review.direct',
            'overtime.requests.review.team',
            'projects.archive.all',
            'projects.create',
            'projects.dashboard.team',
            'projects.manage.all',
            'projects.manage.assigned',
            'projects.manage.team',
            'projects.members.allocate',
            'projects.tasks.manage',
            'projects.tasks.progress.own',
            'projects.tasks.review',
            'projects.view.all',
            'projects.view.assigned',
            'projects.view.own',
            'projects.view.team',
            'schedules.manage.all',
            'schedules.manage.department',
            'schedules.manage.team',
            'system.configuration.manage',
            'wfh.requests.decide',
            'wfh.requests.manage-own',
        ], $permissions);
        $this->assertSame(0, DB::table('model_has_roles')->count());
        $this->assertSame(231, DB::table('role_has_permissions')->count());
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('system.configuration.manage'));
        foreach (['Employee', 'Team Leader', 'Manager', 'HR'] as $roleName) {
            $this->assertFalse(Role::findByName($roleName, 'web')->hasPermissionTo('system.configuration.manage'));
        }
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('official-duty.requests.assign'));
        $this->assertTrue(Role::findByName('Team Leader', 'web')->hasPermissionTo('official-duty.requests.decide'));
        $this->assertFalse(Role::findByName('HR', 'web')->hasPermissionTo('official-duty.requests.decide'));
        $this->assertFalse(Role::findByName('Admin', 'web')->hasPermissionTo('official-duty.requests.assign'));
        $this->assertTrue(Role::findByName('Team Leader', 'web')->hasPermissionTo('finance.project.view'));
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('finance.expenses.submit'));
        $this->assertFalse(Role::findByName('Manager', 'web')->hasPermissionTo('finance.revenue.manage'));
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('finance.organization.view'));
        $this->assertFalse(Role::findByName('HR', 'web')->hasPermissionTo('finance.organization.manage'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('finance.project.view'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('projects.archive.all'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('projects.archive.all'));
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('organization.employee-offices.manage'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('organization.employee-offices.manage'));
        $this->assertFalse(Role::findByName('HR', 'web')->hasPermissionTo('organization.offices.geofence.manage'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('organization.offices.geofence.manage'));
        $this->assertFalse(Role::findByName('Manager', 'web')->hasPermissionTo('organization.employee-offices.manage'));
        $this->assertFalse(Role::findByName('Manager', 'web')->hasPermissionTo('organization.offices.geofence.manage'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('organization.employee-offices.manage'));
        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $roleName) {
            $this->assertTrue(Role::findByName($roleName, 'web')->hasPermissionTo('attendance.work-summary.submit-own'));
            $this->assertTrue(Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.upload-own'));
            $this->assertTrue(Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.download-own'));
            $this->assertSame(in_array($roleName, ['HR', 'Admin'], true), Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.upload.all'));
            $this->assertSame(in_array($roleName, ['HR', 'Admin'], true), Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.download.all'));
            $this->assertSame(in_array($roleName, ['HR', 'Admin'], true), Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.salary.manage'));
            $this->assertSame(in_array($roleName, ['HR', 'Admin'], true), Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.requirements.manage'));
            $this->assertSame(in_array($roleName, ['HR', 'Admin'], true), Role::findByName($roleName, 'web')->hasPermissionTo('employees.documents.review.all'));
            $this->assertTrue(Role::findByName($roleName, 'web')->hasPermissionTo('employees.profile.view-own'));
            $this->assertTrue(Role::findByName($roleName, 'web')->hasPermissionTo('employees.profile.manage-own'));
        }
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('overtime.requests.review.direct'));
        $this->assertTrue(Role::findByName('Team Leader', 'web')->hasPermissionTo('overtime.requests.review.team'));
        $this->assertFalse(Role::findByName('Admin', 'web')->hasPermissionTo('overtime.requests.review.direct'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('employees.invite'));
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('employees.invite'));
        $this->assertFalse(Role::findByName('HR', 'web')->hasPermissionTo('employees.invite'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('employees.provision'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('employees.lifecycle.manage'));
        foreach (['HR', 'Manager', 'Team Leader', 'Employee'] as $roleName) {
            $this->assertFalse(Role::findByName($roleName, 'web')->hasPermissionTo('employees.lifecycle.manage'));
        }
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('employees.provision'));
        $this->assertFalse(Role::findByName('Manager', 'web')->hasPermissionTo('employees.provision'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('employees.provision'));
        $this->assertTrue(Role::findByName('Employee', 'web')->hasPermissionTo('wfh.requests.manage-own'));
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('wfh.requests.manage-own'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('wfh.requests.manage-own'));
        $this->assertTrue(Role::findByName('Team Leader', 'web')->hasPermissionTo('wfh.requests.decide'));
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('wfh.requests.decide'));
        $this->assertFalse(Role::findByName('Admin', 'web')->hasPermissionTo('wfh.requests.decide'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('organization.structure.manage'));
        $this->assertFalse(Role::findByName('Manager', 'web')->hasPermissionTo('organization.structure.manage'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('organization.team-leadership.manage'));
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('organization.team-leadership.manage'));
        $this->assertFalse(Role::findByName('Manager', 'web')->hasPermissionTo('organization.team-leadership.manage'));
        $this->assertFalse(Role::findByName('Team Leader', 'web')->hasPermissionTo('organization.team-leadership.manage'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('organization.team-leadership.manage'));
        $this->assertFalse(Role::findByName('Team Leader', 'web')->hasPermissionTo('employees.team-members.manage'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('schedules.manage.all'));
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('schedules.manage.all'));
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('schedules.manage.department'));
        $this->assertTrue(Role::findByName('Team Leader', 'web')->hasPermissionTo('schedules.manage.team'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('schedules.manage.team'));
        $this->assertTrue(Role::findByName('Admin', 'web')->hasPermissionTo('attendance.import.all'));
        $this->assertTrue(Role::findByName('HR', 'web')->hasPermissionTo('biometric.devices.manage.all'));
        $this->assertTrue(Role::findByName('Manager', 'web')->hasPermissionTo('biometric.mappings.manage.department'));
        $this->assertTrue(Role::findByName('Team Leader', 'web')->hasPermissionTo('attendance.import.team'));
        $this->assertFalse(Role::findByName('Employee', 'web')->hasPermissionTo('attendance.import.team'));
        $this->assertFalse(Permission::query()->where('name', 'biometric.devices.manage.team')->exists());
    }

    public function test_admin_role_alone_does_not_authorize_a_permission_protected_action(): void
    {
        $admin = $this->createUser('role-only@example.test');
        $admin->assignRole(Role::findByName('Admin', 'web'));

        $this->getJson('/__tests/rbac/manage-roles')->assertUnauthorized();
        $this->actingAs($admin, 'web')->get('/__tests/rbac/manage-roles')->assertForbidden();
        $this->assertFalse($admin->fresh()->can('roles.assign'));

        $permission = Permission::query()->create([
            'name' => 'roles.assign',
            'guard_name' => 'web',
        ]);
        Role::findByName('Admin', 'web')->givePermissionTo($permission);

        $this->actingAs($admin, 'web')->get('/__tests/rbac/manage-roles')->assertNoContent();
    }

    public function test_employee_cannot_escalate_another_user_to_admin_without_permission(): void
    {
        $employee = $this->createUser('employee@example.test');
        $target = $this->createUser('target@example.test');
        $employee->assignRole(Role::findByName('Employee', 'web'));

        $this->actingAs($employee, 'web')
            ->post('/__tests/rbac/users/'.$target->getKey().'/admin-role')
            ->assertForbidden();

        $this->assertFalse($target->fresh()->hasRole('Admin', 'web'));
    }

    private function createUser(string $email): User
    {
        return User::query()->create([
            'name' => 'RBAC test user',
            'email' => $email,
            'password' => 'test-password-only',
        ]);
    }
}
