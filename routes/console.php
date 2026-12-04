<?php

use App\Jobs\DeliverNotificationEmail;
use App\Services\Employees\ApprovalReminderService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('attendance:reconcile-expired-work-modes')->everyMinute()->withoutOverlapping();
Schedule::command('task-time:reconcile-expired')->everyMinute()->withoutOverlapping();

Artisan::command('notifications:dispatch', function (): void {
    if (config('queue.default') !== 'database') {
        $this->warn('Database queue is required for notification delivery.');

        return;
    }
    DB::table('notifications')->where('channel', 'email')->whereIn('delivery_status', ['pending', 'failed'])
        ->where('attempt_count', '<', 3)->where('next_attempt_at_utc', '<=', now('UTC'))
        ->orderBy('next_attempt_at_utc')->limit(100)->pluck('id')
        ->each(fn (string $id) => DeliverNotificationEmail::dispatch($id));
})->purpose('Queue eligible notification emails from durable database records');

Schedule::command('notifications:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('notifications:remind', function (ApprovalReminderService $reminders): void {
    $this->info($reminders->run().' eligible reminders processed.');
})->purpose('Publish configured pending approval reminders');

Schedule::command('notifications:remind')->everyFiveMinutes()->withoutOverlapping();
