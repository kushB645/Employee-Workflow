<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $roles = [];

        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $name) {
            $roles[$name] = Role::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }

        $permissionsByRole = [
            'Employee' => [
                'official-duty.requests.manage-own',
                'overtime.requests.manage-own',
                'wfh.requests.manage-own',
                'employees.reporting.view',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.export-own',
                'attendance.corrections.manage-own',
                'desktop.devices.manage-own',
                'desktop.presence.view-own',
            ],
            'Team Leader' => [
                'official-duty.requests.manage-own',
                'official-duty.requests.assign',
                'official-duty.requests.decide',
                'finance.project.view',
                'overtime.requests.manage-own',
                'overtime.requests.review.team',
                'wfh.requests.manage-own',
                'wfh.requests.decide',
                'schedules.manage.team',
                'employees.team-members.view',
                'employees.reporting.view',
                'employees.chart.view',
                'biometric.mappings.manage.team',
                'attendance.import.team',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.team',
                'attendance.history.export-own',
                'attendance.history.export.team',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.team',
                'desktop.devices.manage-own',
                'desktop.devices.manage.team',
                'desktop.presence.view-own',
                'desktop.presence.view.team',
            ],
            'Manager' => [
                'official-duty.requests.manage-own',
                'official-duty.requests.assign',
                'official-duty.requests.decide',
                'finance.project.view',
                'finance.expenses.submit',
                'overtime.requests.manage-own',
                'overtime.requests.review.direct',
                'employees.invite',
                'wfh.requests.manage-own',
                'wfh.requests.decide',
                'schedules.manage.department',
                'employees.team-members.view',
                'employees.team-members.manage',
                'employees.reporting.view',
                'employees.chart.view',
                'biometric.devices.manage.department',
                'biometric.mappings.manage.department',
                'attendance.import.department',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.department',
                'attendance.history.export-own',
                'attendance.history.export.department',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.department',
                'desktop.devices.manage-own',
                'desktop.devices.manage.department',
                'desktop.presence.view-own',
                'desktop.presence.view.department',
            ],
            'HR' => [
                'official-duty.requests.manage-own',
                'finance.project.view',
                'finance.organization.view',
                'finance.expenses.submit',
                'employees.provision',
                'wfh.requests.manage-own',
                'employees.reporting.view',
                'schedules.manage.all',
                'organization.departments.view',
                'organization.departments.manage',
                'organization.departments.archive',
                'organization.designations.view',
                'organization.designations.manage',
                'organization.designations.archive',
                'organization.offices.view',
                'organization.offices.manage',
                'organization.employee-offices.manage',
                'organization.offices.archive',
                'organization.teams.view',
                'organization.teams.manage',
                'organization.teams.archive',
                'organization.structure.view',
                'organization.structure.manage',
                'organization.team-leadership.manage',
                'organization.reporting.view',
                'organization.reporting.manage',
                'organization.chart.view',
                'biometric.devices.manage.all',
                'biometric.mappings.manage.all',
                'attendance.import.all',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.all',
                'attendance.history.export-own',
                'attendance.history.export.all',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.all',
                'attendance.reconciliation.run',
                'desktop.devices.manage-own',
                'desktop.devices.manage.all',
                'desktop.presence.view-own',
                'desktop.presence.view.all',
            ],
            'Admin' => [
                'official-duty.requests.manage-own',
                'finance.project.view',
                'finance.organization.view',
                'finance.organization.manage',
                'finance.revenue.manage',
                'finance.invoices.manage',
                'finance.expenses.manage',
                'finance.expenses.submit',
                'finance.approvals.review',
                'finance.employee-costs.view',
                'finance.employee-costs.manage',
                'finance.expense-allocations.manage',
                'finance.policy.manage',
                'employees.invite',
                'employees.provision',
                'wfh.requests.manage-own',
                'employees.reporting.view',
                'schedules.manage.all',
                'organization.departments.view',
                'organization.departments.manage',
                'organization.departments.archive',
                'organization.designations.view',
                'organization.designations.manage',
                'organization.designations.archive',
                'organization.offices.view',
                'organization.offices.manage',
                'organization.offices.geofence.manage',
                'organization.employee-offices.manage',
                'organization.offices.archive',
                'organization.teams.view',
                'organization.teams.manage',
                'organization.teams.archive',
                'organization.structure.view',
                'organization.structure.manage',
                'organization.team-leadership.manage',
                'organization.reporting.view',
                'organization.reporting.manage',
                'organization.chart.view',
                'biometric.devices.manage.all',
                'biometric.mappings.manage.all',
                'attendance.import.all',
                'attendance.sessions.manage-own',
                'attendance.work-summary.submit-own',
                'attendance.history.view-own',
                'attendance.history.view.all',
                'attendance.history.export-own',
                'attendance.history.export.all',
                'attendance.corrections.manage-own',
                'attendance.corrections.review.all',
                'attendance.reconciliation.run',
                'desktop.devices.manage-own',
                'desktop.devices.manage.all',
                'desktop.presence.view-own',
                'desktop.presence.view.all',
            ],
        ];

        foreach ($permissionsByRole as $roleName => $permissionNames) {
            $permissionNames = array_merge([
                'employees.profile.view-own',
                'employees.profile.manage-own',
            ], $permissionNames);

            foreach ($permissionNames as $permissionName) {
                $permission = Permission::query()->firstOrCreate([
                    'name' => $permissionName,
                    'guard_name' => 'web',
                ]);

                $roles[$roleName]->givePermissionTo($permission);
            }
        }

        if (Schema::hasTable('expense_categories')) {
            $now = CarbonImmutable::now('UTC');
            foreach ([
                ['EMPLOYEE_COST', 'Employee costs', 'employee', 'direct'],
                ['FIXED_OVERHEAD', 'Fixed expenses', 'fixed', 'manual'],
                ['VENDOR_EXPENSE', 'Vendor expenses', 'vendor', 'direct'],
                ['OTHER_PROJECT', 'Other project expenses', 'other', 'direct'],
            ] as [$code, $name, $class, $method]) {
                DB::table('expense_categories')->insertOrIgnore([
                    'code' => $code, 'name' => $name, 'cost_class' => $class,
                    'allocation_method' => $method, 'approval_required' => true, 'status' => 'active',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
