<?php

namespace Tests\Feature;

use App\Jobs\RecordQueueHeartbeat;
use App\Support\QueueHeartbeat;
use App\Support\QueueHeartbeatStale;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueueHeartbeatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    public function test_health_check_is_up_once_the_worker_processes_the_scheduled_heartbeat_of_every_queue(): void
    {
        $this->freezeTime();
        Queue::fake([RecordQueueHeartbeat::class]);

        $this->runScheduledHeartbeats();
        Queue::assertPushedOn('security', RecordQueueHeartbeat::class, fn (RecordQueueHeartbeat $job): bool => $job->monitoredQueue === 'security');
        Queue::assertPushedOn('default', RecordQueueHeartbeat::class, fn (RecordQueueHeartbeat $job): bool => $job->monitoredQueue === 'default');
        Queue::pushed(RecordQueueHeartbeat::class)->each(fn (RecordQueueHeartbeat $job) => app()->call([$job, 'handle']));
        $this->travel(QueueHeartbeat::MaxAgeSeconds)->seconds();

        $this->get('/up')->assertOk();
    }

    public function test_scheduler_does_not_pile_up_heartbeats_while_the_worker_is_stopped(): void
    {
        Queue::fake([RecordQueueHeartbeat::class]);

        $this->runScheduledHeartbeats();
        $this->runScheduledHeartbeats();

        Queue::assertPushedTimes(RecordQueueHeartbeat::class, 2);
    }

    public function test_health_check_fails_and_reports_the_queue_that_never_recorded_a_heartbeat(): void
    {
        Exceptions::fake([QueueHeartbeatStale::class]);
        app(QueueHeartbeat::class)->record('default');

        $this->get('/up')->assertInternalServerError();

        Exceptions::assertReported(fn (QueueHeartbeatStale $exception): bool => $exception->getMessage() === 'Coda «security»: nessun battito registrato (nessun segnale dello scheduler).');
    }

    public function test_health_check_fails_when_the_last_heartbeat_is_older_than_five_minutes_and_reports_it_once(): void
    {
        $this->freezeTime();
        Exceptions::fake([QueueHeartbeatStale::class]);
        app(QueueHeartbeat::class)->record('security');
        app(QueueHeartbeat::class)->record('default');
        cache()->put('scheduler:last_seen_at', now()->timestamp);
        $this->travel(QueueHeartbeat::MaxAgeSeconds + 1)->seconds();

        $this->get('/up')->assertInternalServerError();
        $this->get('/up')->assertInternalServerError();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (QueueHeartbeatStale $exception): bool => $exception->getMessage() === 'Coda «security»: nessun battito da 301 s (ultimo segnale dello scheduler 301 s fa).');
    }

    private function runScheduledHeartbeats(): void
    {
        collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_starts_with((string) $event->description, 'queue-heartbeat:'))
            ->each(fn (Event $event) => $event->run(app()));
    }
}
