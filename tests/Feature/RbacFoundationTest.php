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

    public function test_role_seed_is_idempotent_and_assigns_no_permissions_or_users(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(5, Role::query()->where('guard_name', 'web')->count());
        $this->assertSame(0, Permission::query()->count());
        $this->assertSame(0, DB::table('model_has_roles')->count());
        $this->assertSame(0, DB::table('role_has_permissions')->count());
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
