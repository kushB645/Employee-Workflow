<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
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
                'employees.provision',
                'employees.documents.upload.all',
                'employees.documents.download.all',
                'employees.documents.salary.manage',
                'employees.documents.requirements.manage',
                'employees.documents.review.all',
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
                'employees.invite',
                'employees.provision',
                'employees.documents.upload.all',
                'employees.documents.download.all',
                'employees.documents.salary.manage',
                'employees.documents.requirements.manage',
                'employees.documents.review.all',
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
                'employees.documents.upload-own',
                'employees.documents.download-own',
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
    }
}
