<?php

use App\Jobs\RecordQueueHeartbeat;
use App\Support\QueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('orders:remind-pickups')->dailyAt('08:00')->timezone('Europe/Rome')->withoutOverlapping();

Schedule::command('orders:dispatch-mail')->everyMinute()->withoutOverlapping();

// Promemoria email dei ritiri: la sera per quelli di domani, la mattina per quelli di oggi non ancora ricordati.
Schedule::command('orders:queue-pickup-reminders evening')->dailyAt('18:00')->timezone('Europe/Rome')->withoutOverlapping(30);
Schedule::command('orders:queue-pickup-reminders morning')->dailyAt('07:30')->timezone('Europe/Rome')->withoutOverlapping(30);

Schedule::call(fn () => cache()->put('scheduler:last_seen_at', now()->timestamp, now()->addDays(2)))->name('scheduler-heartbeat')->everyMinute();

// Un battito per coda ogni minuto: /up fallisce (e UptimeRobot avvisa) se il worker smette di elaborarlo.
foreach (app(QueueHeartbeat::class)->monitoredQueues() as ['connection' => $connection, 'queue' => $queue]) {
    Schedule::job(new RecordQueueHeartbeat($queue), $queue, $connection)->name("queue-heartbeat:{$queue}")->everyMinute();
}

if (config('backup.enabled')) {
    $local = config('backup.mode') === 'local';
    Schedule::command($local ? 'database:backup --local-only' : 'database:backup')->dailyAt('02:00')->timezone('Europe/Rome')->withoutOverlapping(120);
    Schedule::command($local ? 'database:backup-verify --local' : 'database:backup-verify')->weeklyOn(0, '04:00')->timezone('Europe/Rome')->withoutOverlapping(120);
    Schedule::command($local ? 'database:backup --check --local-only' : 'database:backup --check')->dailyAt('06:00')->timezone('Europe/Rome')->withoutOverlapping();
}

Schedule::command('customers:prune-unconfirmed')->hourly()->withoutOverlapping(30);
Schedule::command('accounts:review-deactivated')->weeklyOn(1, '07:00')->timezone('Europe/Rome')->withoutOverlapping(30);

Schedule::command('auth-security:prune')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
