<?php

use App\Http\Controllers\Api\V1\AttendanceCorrectionController;
use App\Http\Controllers\Api\V1\AttendanceQueryController;
use App\Http\Controllers\Api\V1\AttendanceReconciliationController;
use App\Http\Controllers\Api\V1\AttendanceSessionController;
use App\Http\Controllers\Api\V1\AttendanceWorkSummaryController;
use App\Http\Controllers\Api\V1\BiometricDeviceIngestionController;
use App\Http\Controllers\Api\V1\BiometricManagementController;
use App\Http\Controllers\Api\V1\CentralApprovalController;
use App\Http\Controllers\Api\V1\DesktopActivityController;
use App\Http\Controllers\Api\V1\DesktopDeviceController;
use App\Http\Controllers\Api\V1\DesktopPresenceController;
use App\Http\Controllers\Api\V1\DesktopSessionLifecycleController;
use App\Http\Controllers\Api\V1\EmployeeInvitationActivationController;
use App\Http\Controllers\Api\V1\EmployeeInvitationController;
use App\Http\Controllers\Api\V1\EmployeeOfficeAssignmentController;
use App\Http\Controllers\Api\V1\EmployeeOnboardingController;
use App\Http\Controllers\Api\V1\EmployeeProvisioningController;
use App\Http\Controllers\Api\V1\EmployeeWfhRequestController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OfficialDutyController;
use App\Http\Controllers\Api\V1\OrganizationCatalogController;
use App\Http\Controllers\Api\V1\OrganizationStructureController;
use App\Http\Controllers\Api\V1\OvertimeRequestController;
use App\Http\Controllers\Api\V1\ProjectFinanceController;
use App\Http\Controllers\Api\V1\ShiftScheduleController;
use App\Http\Controllers\Api\V1\WorkModeController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Middleware\AuthenticateDesktopDevice;
use App\Http\Middleware\RequireDesktopTls;
use Illuminate\Support\Facades\Route;

Route::post('/v1/invitations/activate', [EmployeeInvitationActivationController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('api.v1.invitations.activate');

Route::post('/v1/device-ingestion/biometric/batches', [BiometricDeviceIngestionController::class, 'store'])
    ->middleware('biometric.device')
    ->name('api.v1.device-ingestion.biometric.batches.store');

Route::post('/v1/desktop/enrollments/consume', [DesktopDeviceController::class, 'consume'])
    ->middleware([RequireDesktopTls::class, 'throttle:6,1'])
    ->name('api.v1.desktop.enrollments.consume');

Route::prefix('v1/desktop')
    ->middleware([RequireDesktopTls::class, 'auth:sanctum', AuthenticateDesktopDevice::class])
    ->group(function (): void {
        Route::get('/me', [DesktopDeviceController::class, 'status'])->name('api.v1.desktop.me');
        Route::post('/session-handoffs/consume', [DesktopSessionLifecycleController::class, 'consume'])->middleware('throttle:30,1')->name('api.v1.desktop.session-handoffs.consume');
        Route::post('/heartbeat', [DesktopDeviceController::class, 'heartbeat'])->middleware('throttle:90,1')->name('api.v1.desktop.heartbeat');
        Route::post('/activity-batches', [DesktopActivityController::class, 'sync'])->middleware('throttle:30,1')->name('api.v1.desktop.activity-batches.sync');
        Route::post('/device/credentials/rotate', [DesktopDeviceController::class, 'rotate'])->middleware('throttle:5,1')->name('api.v1.desktop.device.credentials.rotate');
        Route::post('/device/revoke', [DesktopDeviceController::class, 'revokeCurrent'])->middleware('throttle:5,1')->name('api.v1.desktop.device.revoke');
    });

Route::prefix('v1/desktop')
    ->middleware(['auth:sanctum', 'account.eligible'])
    ->group(function (): void {
        Route::post('/session-handoffs', [DesktopSessionLifecycleController::class, 'issue'])->middleware('throttle:10,1')->name('api.v1.desktop.session-handoffs.issue');
        Route::post('/session-pulse', [DesktopSessionLifecycleController::class, 'pulse'])->middleware('throttle:120,1')->name('api.v1.desktop.session-pulse');
    });

Route::prefix('v1')
    ->middleware(['auth:sanctum', 'account.eligible', 'workspace.context'])
    ->group(function (): void {
        Route::get('/me', MeController::class)->name('api.v1.me');
        Route::get('/onboarding', [EmployeeOnboardingController::class, 'show'])->name('api.v1.onboarding.show');
        Route::post('/onboarding/profile-submit', [EmployeeOnboardingController::class, 'profile'])->middleware('throttle:10,1')->name('api.v1.onboarding.profile');
        Route::post('/onboarding/submit', [EmployeeOnboardingController::class, 'submit'])->middleware('throttle:10,1')->name('api.v1.onboarding.submit');
        Route::post('/employees/{employee}/onboarding/review', [EmployeeOnboardingController::class, 'review'])->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.onboarding.review');

        Route::post('/employees', [EmployeeProvisioningController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.employees.store');

        Route::get('/notifications', [NotificationController::class, 'index'])->name('api.v1.notifications.index');
        Route::get('/notifications/counts', [NotificationController::class, 'counts'])->name('api.v1.notifications.counts');
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])
            ->middleware('throttle:60,1')->name('api.v1.notifications.read');

        Route::get('/official-duty-requests', [OfficialDutyController::class, 'index'])
            ->middleware('permission:official-duty.requests.manage-own')->name('api.v1.official-duty.index');
        Route::post('/official-duty-requests', [OfficialDutyController::class, 'store'])
            ->middleware(['permission:official-duty.requests.manage-own', 'throttle:10,1'])->name('api.v1.official-duty.store');
        Route::post('/employees/{employee}/official-duty-requests', [OfficialDutyController::class, 'assign'])
            ->whereNumber('employee')->middleware(['permission:official-duty.requests.assign', 'throttle:10,1'])->name('api.v1.official-duty.assign');
        Route::get('/reporting/official-duty-requests', [OfficialDutyController::class, 'review'])
            ->middleware('permission:official-duty.requests.decide')->name('api.v1.official-duty.review');
        Route::post('/official-duty-requests/{duty}/decision', [OfficialDutyController::class, 'decide'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide', 'throttle:20,1'])->name('api.v1.official-duty.decide');
        Route::post('/official-duty-requests/{duty}/cancel', [OfficialDutyController::class, 'cancel'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.manage-own', 'throttle:10,1'])->name('api.v1.official-duty.cancel');
        Route::post('/official-duty-requests/{duty}/revoke', [OfficialDutyController::class, 'revoke'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide', 'throttle:20,1'])->name('api.v1.official-duty.revoke');
        Route::patch('/official-duty-requests/{duty}', [OfficialDutyController::class, 'correct'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide', 'throttle:10,1'])->name('api.v1.official-duty.correct');

        Route::get('/approvals', [CentralApprovalController::class, 'index'])->name('api.v1.approvals.index');
        Route::get('/approvals/counts', [CentralApprovalController::class, 'counts'])->name('api.v1.approvals.counts');
        Route::get('/approvals/{category}/{id}', [CentralApprovalController::class, 'show'])
            ->whereIn('category', ['wfh', 'official_duty', 'overtime', 'attendance_correction', 'finance_expense', 'finance_invoice', 'finance_revenue'])->whereNumber('id')->name('api.v1.approvals.show');
        Route::post('/approvals/{category}/{id}/decision', [CentralApprovalController::class, 'decide'])
            ->whereIn('category', ['wfh', 'official_duty', 'overtime', 'attendance_correction', 'finance_expense', 'finance_invoice', 'finance_revenue'])->whereNumber('id')
            ->middleware('throttle:20,1')->name('api.v1.approvals.decide');

        Route::get('/finance/reports', [ProjectFinanceController::class, 'organizationReport'])
            ->middleware('permission:finance.organization.view')->name('api.v1.finance.reports.index');
        Route::patch('/finance/policy/monthly-cost-basis-hours', [ProjectFinanceController::class, 'configureCostBasis'])
            ->middleware('permission:finance.policy.manage')->name('api.v1.finance.policy.cost-basis.update');
        Route::get('/finance/expense-categories', [ProjectFinanceController::class, 'expenseCategories'])
            ->middleware('permission:finance.project.view')->name('api.v1.finance.expense-categories.index');
        Route::patch('/finance/expense-categories/{category}/allocation-method', [ProjectFinanceController::class, 'updateExpenseAllocationMethod'])
            ->whereNumber('category')->middleware('permission:finance.policy.manage')->name('api.v1.finance.expense-categories.allocation-method.update');
        Route::post('/finance/expenses', [ProjectFinanceController::class, 'submitExpense'])
            ->middleware(['permission:finance.expenses.submit', 'throttle:20,1'])->name('api.v1.finance.expenses.store');
        Route::post('/finance/expenses/{expense}/documents', [ProjectFinanceController::class, 'uploadExpenseDocument'])
            ->whereNumber('expense')->middleware(['permission:finance.expenses.submit', 'throttle:10,1'])->name('api.v1.finance.expenses.documents.store');
        Route::get('/finance/expenses/{expense}/documents/{document}', [ProjectFinanceController::class, 'downloadExpenseDocument'])
            ->whereNumber('expense')->whereNumber('document')->middleware('permission:finance.project.view')->name('api.v1.finance.expenses.documents.show');
        Route::post('/finance/expenses/{expense}/allocations', [ProjectFinanceController::class, 'allocateExpense'])
            ->whereNumber('expense')->middleware('permission:finance.expense-allocations.manage')->name('api.v1.finance.expenses.allocations.store');

        Route::get('/projects/{project}/finance', [ProjectFinanceController::class, 'report'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.show');
        Route::patch('/projects/{project}/finance/budget', [ProjectFinanceController::class, 'updateBudget'])
            ->whereNumber('project')->middleware('permission:finance.revenue.manage')->name('api.v1.projects.finance.budget.update');
        Route::post('/projects/{project}/finance/revenue-records', [ProjectFinanceController::class, 'submitRevenue'])
            ->whereNumber('project')->middleware(['permission:finance.revenue.manage', 'throttle:20,1'])->name('api.v1.projects.finance.revenue.store');
        Route::post('/projects/{project}/finance/revenue-records/{record}/reversal', [ProjectFinanceController::class, 'reverseRevenue'])
            ->whereNumber('project')->whereNumber('record')->middleware(['permission:finance.revenue.manage', 'throttle:10,1'])->name('api.v1.projects.finance.revenue.reverse');
        Route::post('/projects/{project}/finance/invoices', [ProjectFinanceController::class, 'submitInvoice'])
            ->whereNumber('project')->middleware(['permission:finance.invoices.manage', 'throttle:20,1'])->name('api.v1.projects.finance.invoices.store');
        Route::post('/projects/{project}/finance/invoices/{invoice}/payments', [ProjectFinanceController::class, 'recordPayment'])
            ->whereNumber('project')->whereNumber('invoice')->middleware(['permission:finance.revenue.manage', 'throttle:30,1'])->name('api.v1.projects.finance.invoice-payments.store');
        Route::post('/projects/{project}/finance/invoices/{invoice}/payments/{payment}/reversal', [ProjectFinanceController::class, 'reversePayment'])
            ->whereNumber('project')->whereNumber('invoice')->whereNumber('payment')->middleware(['permission:finance.revenue.manage', 'throttle:10,1'])->name('api.v1.projects.finance.invoice-payments.reverse');
        Route::post('/projects/{project}/finance/employee-cost-allocations', [ProjectFinanceController::class, 'allocateEmployeeCosts'])
            ->whereNumber('project')->middleware(['permission:finance.employee-costs.manage', 'throttle:10,1'])->name('api.v1.projects.finance.employee-costs.allocate');

        Route::get('/employees/{employee}/office-assignments', [EmployeeOfficeAssignmentController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.office-assignments.index');
        Route::post('/employees/{employee}/office-assignments', [EmployeeOfficeAssignmentController::class, 'store'])
            ->whereNumber('employee')->middleware('throttle:10,1')->name('api.v1.employees.office-assignments.store');
        Route::post('/employees/{employee}/office-assignments/{assignment}/cancel', [EmployeeOfficeAssignmentController::class, 'cancel'])
            ->whereNumber('employee')->whereNumber('assignment')->middleware('throttle:10,1')->name('api.v1.employees.office-assignments.cancel');

        Route::post('/desktop/enrollments', [DesktopDeviceController::class, 'enroll'])
            ->middleware([RequireDesktopTls::class, 'throttle:5,1'])->name('api.v1.desktop.enrollments.store');
        Route::get('/desktop/devices', [DesktopDeviceController::class, 'index'])
            ->middleware(RequireDesktopTls::class)->name('api.v1.desktop.devices.index');
        Route::post('/desktop/devices/{device}/revoke', [DesktopDeviceController::class, 'revoke'])
            ->whereNumber('device')->middleware([RequireDesktopTls::class, 'throttle:10,1'])->name('api.v1.desktop.devices.revoke');
        Route::get('/desktop/presence', [DesktopPresenceController::class, 'index'])
            ->middleware([RequireDesktopTls::class, 'throttle:30,1'])->name('api.v1.desktop.presence.index');

        Route::post('/attendance/work-sessions', [AttendanceSessionController::class, 'start'])
            ->middleware('throttle:10,1')->name('api.v1.attendance.sessions.start');
        Route::post('/attendance/work-sessions/{session}/end', [AttendanceSessionController::class, 'end'])
            ->whereNumber('session')->middleware('throttle:10,1')->name('api.v1.attendance.sessions.end');
        Route::post('/attendance/work-sessions/{session}/breaks', [AttendanceSessionController::class, 'startBreak'])
            ->whereNumber('session')->middleware('throttle:10,1')->name('api.v1.attendance.breaks.start');
        Route::post('/attendance/work-sessions/{session}/breaks/{break}/end', [AttendanceSessionController::class, 'endBreak'])
            ->whereNumber('session')->whereNumber('break')->middleware('throttle:10,1')->name('api.v1.attendance.breaks.end');

        Route::get('/attendance/work-sessions/{session}/work-mode', [WorkModeController::class, 'current'])
            ->whereNumber('session')->name('api.v1.attendance.work-mode.current');
        Route::post('/attendance/work-sessions/{session}/work-mode', [WorkModeController::class, 'switch'])
            ->whereNumber('session')->middleware('throttle:20,1')->name('api.v1.attendance.work-mode.switch');
        Route::get('/attendance/me/work-modes', [WorkModeController::class, 'ownHistory'])
            ->name('api.v1.attendance.me.work-modes');
        Route::get('/attendance/employees/{employee}/work-modes', [WorkModeController::class, 'employeeHistory'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-modes');
        Route::get('/attendance/me/days/{date}/work-mode-summary', [WorkModeController::class, 'ownSummary'])
            ->name('api.v1.attendance.me.work-mode-summary');
        Route::get('/attendance/employees/{employee}/days/{date}/work-mode-summary', [WorkModeController::class, 'employeeSummary'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-mode-summary');
        Route::get('/attendance/me/activity-report', [WorkModeController::class, 'ownActivityReport'])
            ->name('api.v1.attendance.me.activity-report');
        Route::get('/attendance/employees/{employee}/activity-report', [WorkModeController::class, 'employeeActivityReport'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.activity-report');
        Route::get('/attendance/employees/{employee}/activity-export', [WorkModeController::class, 'employeeActivityExport'])
            ->whereNumber('employee')->middleware('throttle:5,1')->name('api.v1.attendance.employees.activity-export');
        Route::get('/attendance/me/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'own'])
            ->name('api.v1.attendance.me.work-summary');
        Route::get('/attendance/me/work-sessions/{session}/work-summary', [AttendanceWorkSummaryController::class, 'ownSession'])
            ->whereNumber('session')->name('api.v1.attendance.me.session-work-summary');
        Route::put('/attendance/me/work-sessions/{session}/work-summary', [AttendanceWorkSummaryController::class, 'saveSession'])
            ->whereNumber('session')->middleware('throttle:20,1')->name('api.v1.attendance.me.session-work-summary.save');
        Route::post('/attendance/me/work-sessions/{session}/work-summary/submit', [AttendanceWorkSummaryController::class, 'submitSession'])
            ->whereNumber('session')->middleware('throttle:10,1')->name('api.v1.attendance.me.session-work-summary.submit');
        Route::post('/attendance/me/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'submit'])
            ->middleware('throttle:10,1')->name('api.v1.attendance.me.work-summary.submit');
        Route::get('/attendance/employees/{employee}/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'employee'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-summary');

        Route::get('/attendance/me/days', [AttendanceQueryController::class, 'ownHistory'])->name('api.v1.attendance.me.days');
        Route::get('/attendance/me/summary', [AttendanceQueryController::class, 'ownSummary'])->name('api.v1.attendance.me.summary');
        Route::get('/attendance/employees/{employee}/days', [AttendanceQueryController::class, 'history'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.days');
        Route::get('/attendance/employees/{employee}/summary', [AttendanceQueryController::class, 'summary'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.summary');
        Route::get('/attendance/employees/{employee}/location-events', [AttendanceQueryController::class, 'locationEvents'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.location-events');
        Route::get('/attendance/employees/{employee}/export', [AttendanceQueryController::class, 'export'])
            ->whereNumber('employee')->middleware('throttle:5,1')->name('api.v1.attendance.employees.export');

        Route::get('/attendance/me/corrections', [AttendanceCorrectionController::class, 'index'])
            ->name('api.v1.attendance.corrections.own');
        Route::post('/attendance/corrections', [AttendanceCorrectionController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.attendance.corrections.store');
        Route::get('/attendance/corrections/review-queue', [AttendanceCorrectionController::class, 'reviewQueue'])
            ->name('api.v1.attendance.corrections.review-queue');
        Route::post('/attendance/corrections/{correction}/decision', [AttendanceCorrectionController::class, 'decide'])
            ->whereNumber('correction')->middleware('throttle:20,1')->name('api.v1.attendance.corrections.decide');
        Route::post('/attendance/days/{day}/reconcile', [AttendanceReconciliationController::class, 'store'])
            ->whereNumber('day')->middleware('throttle:10,1')->name('api.v1.attendance.days.reconcile');

        Route::get('/overtime/me/requests', [OvertimeRequestController::class, 'own'])->name('api.v1.overtime.me.requests');
        Route::post('/overtime/requests', [OvertimeRequestController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.overtime.requests.store');
        Route::get('/overtime/requests/review-queue', [OvertimeRequestController::class, 'reviewQueue'])
            ->name('api.v1.overtime.requests.review-queue');
        Route::post('/overtime/requests/{overtimeRequest}/decision', [OvertimeRequestController::class, 'decide'])
            ->whereNumber('overtimeRequest')->middleware('throttle:20,1')->name('api.v1.overtime.requests.decide');
        Route::post('/overtime/requests/{overtimeRequest}/cancel', [OvertimeRequestController::class, 'cancel'])
            ->whereNumber('overtimeRequest')->middleware('throttle:10,1')->name('api.v1.overtime.requests.cancel');

        Route::get('/me/workspaces', [WorkspaceController::class, 'index'])->name('api.v1.me.workspaces');
        Route::get('/me/workspace', [WorkspaceController::class, 'active'])->name('api.v1.me.workspace.active');
        Route::put('/me/workspace', [WorkspaceController::class, 'update'])
            ->middleware('throttle:10,1')->block(10, 10)->name('api.v1.me.workspace.switch');

        Route::get('/biometric/devices', [BiometricManagementController::class, 'indexDevices'])->name('api.v1.biometric.devices.index');
        Route::post('/biometric/devices', [BiometricManagementController::class, 'storeDevice'])
            ->middleware('throttle:20,1')->name('api.v1.biometric.devices.store');
        Route::get('/biometric/devices/{device}', [BiometricManagementController::class, 'showDevice'])
            ->whereNumber('device')->name('api.v1.biometric.devices.show');
        Route::get('/biometric/devices/{device}/history', [BiometricManagementController::class, 'deviceHistory'])
            ->whereNumber('device')->name('api.v1.biometric.devices.history');
        Route::patch('/biometric/devices/{device}', [BiometricManagementController::class, 'updateDevice'])
            ->whereNumber('device')->middleware('throttle:30,1')->name('api.v1.biometric.devices.update');
        Route::post('/biometric/devices/{device}/archive', [BiometricManagementController::class, 'archiveDevice'])
            ->whereNumber('device')->middleware('throttle:10,1')->name('api.v1.biometric.devices.archive');
        Route::post('/biometric/devices/{device}/credentials/rotate', [BiometricManagementController::class, 'rotateCredential'])
            ->whereNumber('device')->middleware('throttle:5,1')->name('api.v1.biometric.devices.credentials.rotate');
        Route::delete('/biometric/devices/{device}/credentials', [BiometricManagementController::class, 'revokeCredentials'])
            ->whereNumber('device')->middleware('throttle:5,1')->name('api.v1.biometric.devices.credentials.revoke');

        Route::get('/biometric/devices/{device}/employee-mappings', [BiometricManagementController::class, 'mappingHistory'])
            ->whereNumber('device')->name('api.v1.biometric.devices.mappings.index');
        Route::post('/biometric/devices/{device}/employee-mappings', [BiometricManagementController::class, 'assignMapping'])
            ->whereNumber('device')->middleware('throttle:20,1')->name('api.v1.biometric.devices.mappings.store');
        Route::post('/biometric/employee-mappings/{mapping}/cancel', [BiometricManagementController::class, 'cancelMapping'])
            ->whereNumber('mapping')->middleware('throttle:20,1')->name('api.v1.biometric.mappings.cancel');
        Route::post('/biometric/devices/{device}/attendance-imports/preview', [BiometricManagementController::class, 'previewImport'])
            ->whereNumber('device')->middleware('throttle:10,1')->name('api.v1.biometric.imports.preview');
        Route::post('/biometric/devices/{device}/attendance-imports/confirm', [BiometricManagementController::class, 'confirmImport'])
            ->whereNumber('device')->middleware('throttle:10,1')->name('api.v1.biometric.imports.confirm');
        Route::get('/biometric/devices/{device}/ingestion-batches', [BiometricManagementController::class, 'indexBatches'])
            ->whereNumber('device')->name('api.v1.biometric.batches.index');
        Route::get('/biometric/ingestion-batches/{batch}', [BiometricManagementController::class, 'showBatch'])
            ->whereNumber('batch')->name('api.v1.biometric.batches.show');

        Route::prefix('/me/mfa')->name('api.v1.me.mfa.')->middleware('throttle:mfa-sensitive')->group(function (): void {
            Route::get('/', [MfaController::class, 'status'])->name('status');
            Route::post('/enrollment', [MfaController::class, 'enroll'])->name('enroll');
            Route::post('/enrollment/confirm', [MfaController::class, 'confirm'])->name('confirm');
            Route::post('/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes'])->name('recovery-codes');
            Route::delete('/', [MfaController::class, 'disable'])->name('disable');
        });

        Route::post('/employee-invitations', [EmployeeInvitationController::class, 'store'])
            ->middleware('throttle:10,1')->name('api.v1.employee-invitations.store');
        Route::post('/employee-invitations/{invitation}/cancel', [EmployeeInvitationController::class, 'cancel'])
            ->middleware('throttle:10,1')->whereNumber('invitation')->name('api.v1.employee-invitations.cancel');
        Route::post('/employee-invitations/{invitation}/reissue', [EmployeeInvitationController::class, 'reissue'])
            ->middleware('throttle:10,1')->whereNumber('invitation')->name('api.v1.employee-invitations.reissue');

        Route::get('/shifts', [ShiftScheduleController::class, 'indexShifts'])->name('api.v1.shifts.index');
        Route::post('/shifts', [ShiftScheduleController::class, 'storeShift'])->middleware('throttle:30,1')->name('api.v1.shifts.store');
        Route::get('/shifts/{shift}', [ShiftScheduleController::class, 'showShift'])->whereNumber('shift')->name('api.v1.shifts.show');
        Route::patch('/shifts/{shift}', [ShiftScheduleController::class, 'updateShift'])->whereNumber('shift')->middleware('throttle:30,1')->name('api.v1.shifts.update');
        Route::post('/shifts/{shift}/publish', [ShiftScheduleController::class, 'publishShift'])->whereNumber('shift')->middleware('throttle:20,1')->name('api.v1.shifts.publish');
        Route::post('/shifts/{shift}/archive', [ShiftScheduleController::class, 'archiveShift'])->whereNumber('shift')->middleware('throttle:20,1')->name('api.v1.shifts.archive');

        Route::get('/work-schedules', [ShiftScheduleController::class, 'indexSchedules'])->name('api.v1.work-schedules.index');
        Route::post('/work-schedules', [ShiftScheduleController::class, 'storeSchedule'])->middleware('throttle:30,1')->name('api.v1.work-schedules.store');
        Route::get('/work-schedules/{schedule}', [ShiftScheduleController::class, 'showSchedule'])->whereNumber('schedule')->name('api.v1.work-schedules.show');
        Route::patch('/work-schedules/{schedule}', [ShiftScheduleController::class, 'updateSchedule'])->whereNumber('schedule')->middleware('throttle:30,1')->name('api.v1.work-schedules.update');
        Route::put('/work-schedules/{schedule}/days/{dayOfWeek}', [ShiftScheduleController::class, 'setScheduleDay'])->whereNumber('schedule')->whereNumber('dayOfWeek')->middleware('throttle:30,1')->name('api.v1.work-schedules.days.update');
        Route::post('/work-schedules/{schedule}/publish', [ShiftScheduleController::class, 'publishSchedule'])->whereNumber('schedule')->middleware('throttle:20,1')->name('api.v1.work-schedules.publish');
        Route::post('/work-schedules/{schedule}/archive', [ShiftScheduleController::class, 'archiveSchedule'])->whereNumber('schedule')->middleware('throttle:20,1')->name('api.v1.work-schedules.archive');

        Route::post('/shift-assignments/bulk', [ShiftScheduleController::class, 'storeBulkAssignments'])->middleware('throttle:10,1')->name('api.v1.shift-assignments.bulk');
        Route::get('/employees/{employee}/shift-assignments', [ShiftScheduleController::class, 'assignmentHistory'])->whereNumber('employee')->name('api.v1.employees.shift-assignments.index');
        Route::post('/employees/{employee}/shift-assignments', [ShiftScheduleController::class, 'storeAssignment'])->whereNumber('employee')->middleware('throttle:20,1')->name('api.v1.employees.shift-assignments.store');
        Route::get('/employees/{employee}/resolved-schedule', [ShiftScheduleController::class, 'resolveEmployeeSchedule'])->whereNumber('employee')->name('api.v1.employees.resolved-schedule');
        Route::post('/shift-assignments/{assignment}/cancel', [ShiftScheduleController::class, 'cancelAssignment'])->whereNumber('assignment')->middleware('throttle:20,1')->name('api.v1.shift-assignments.cancel');
        Route::post('/shift-assignments/{assignment}/replace', [ShiftScheduleController::class, 'replaceAssignment'])->whereNumber('assignment')->middleware('throttle:20,1')->name('api.v1.shift-assignments.replace');

        Route::get('/wfh-requests', [EmployeeWfhRequestController::class, 'index'])
            ->middleware('permission:wfh.requests.manage-own')->name('api.v1.wfh-requests.index');
        Route::post('/wfh-requests', [EmployeeWfhRequestController::class, 'store'])
            ->middleware(['permission:wfh.requests.manage-own', 'throttle:10,1'])->name('api.v1.wfh-requests.store');
        Route::get('/reporting/wfh-requests', [EmployeeWfhRequestController::class, 'reportingIndex'])
            ->middleware('permission:wfh.requests.decide')->name('api.v1.wfh-requests.reporting-index');
        Route::post('/wfh-requests/{wfhRequest}/approve', [EmployeeWfhRequestController::class, 'approve'])
            ->middleware(['permission:wfh.requests.decide', 'throttle:20,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.approve');
        Route::post('/wfh-requests/{wfhRequest}/reject', [EmployeeWfhRequestController::class, 'reject'])
            ->middleware(['permission:wfh.requests.decide', 'throttle:20,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.reject');
        Route::post('/wfh-requests/{wfhRequest}/cancel', [EmployeeWfhRequestController::class, 'cancel'])
            ->middleware(['permission:wfh.requests.manage-own', 'throttle:10,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.cancel');
        Route::post('/wfh-requests/{wfhRequest}/revoke', [EmployeeWfhRequestController::class, 'revoke'])
            ->middleware(['permission:wfh.requests.decide', 'throttle:20,1'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.revoke');

        foreach (['departments', 'designations', 'offices', 'teams'] as $resource) {
            Route::get('/organization/'.$resource, [OrganizationCatalogController::class, 'index'])
                ->defaults('resource', $resource)->name('api.v1.organization.'.$resource.'.index');
            Route::post('/organization/'.$resource, [OrganizationCatalogController::class, 'store'])
                ->defaults('resource', $resource)->middleware('throttle:30,1')->name('api.v1.organization.'.$resource.'.store');
            Route::patch('/organization/'.$resource.'/{id}', [OrganizationCatalogController::class, 'update'])
                ->defaults('resource', $resource)->whereNumber('id')->middleware('throttle:30,1')->name('api.v1.organization.'.$resource.'.update');
            Route::delete('/organization/'.$resource.'/{id}', [OrganizationCatalogController::class, 'archive'])
                ->defaults('resource', $resource)->whereNumber('id')->middleware('throttle:10,1')->name('api.v1.organization.'.$resource.'.archive');
        }

        Route::get('/organization/teams/{team}/members', [OrganizationStructureController::class, 'teamMembers'])
            ->whereNumber('team')->name('api.v1.organization.teams.members');
        Route::post('/organization/teams/{team}/members', [OrganizationStructureController::class, 'assignTeamMember'])
            ->whereNumber('team')->middleware('throttle:30,1')->name('api.v1.organization.teams.members.assign');
        Route::get('/organization/teams/{team}/leader', [OrganizationStructureController::class, 'currentTeamLeader'])
            ->whereNumber('team')->name('api.v1.organization.teams.leader');
        Route::get('/organization/teams/{team}/leadership-history', [OrganizationStructureController::class, 'teamLeadershipHistory'])
            ->whereNumber('team')->name('api.v1.organization.teams.leadership-history');
        Route::post('/organization/teams/{team}/leader-assignments', [OrganizationStructureController::class, 'assignTeamLeader'])
            ->whereNumber('team')->middleware('throttle:20,1')->name('api.v1.organization.teams.leader-assignments.store');
        Route::post('/organization/teams/{team}/leader-assignments/{assignment}/remove', [OrganizationStructureController::class, 'removeTeamLeader'])
            ->whereNumber('team')->whereNumber('assignment')->middleware('throttle:20,1')
            ->name('api.v1.organization.teams.leader-assignments.remove');
        Route::post('/organization/employees/{employee}/team-transfers', [OrganizationStructureController::class, 'transferTeamMember'])
            ->whereNumber('employee')->middleware('throttle:20,1')->name('api.v1.organization.employees.team-transfer');
        Route::get('/organization/employees/{employee}/team-history', [OrganizationStructureController::class, 'teamHistory'])
            ->whereNumber('employee')->name('api.v1.organization.employees.team-history');
        Route::post('/organization/reporting-relationships', [OrganizationStructureController::class, 'assignReportingRelationship'])
            ->middleware('throttle:20,1')->name('api.v1.organization.reporting-relationships.store');
        Route::get('/organization/employees/{employee}/reporting-history', [OrganizationStructureController::class, 'reportingHistory'])
            ->whereNumber('employee')->name('api.v1.organization.employees.reporting-history');
        Route::get('/organization/chart', [OrganizationStructureController::class, 'organizationChart'])
            ->name('api.v1.organization.chart');

        require __DIR__.'/employee-profile.php';
    });
