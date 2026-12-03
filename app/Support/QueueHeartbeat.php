<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class QueueHeartbeat
{
    /** Oltre questa età (secondi) l'ultimo battito indica che la coda non viene più elaborata. */
    public const MaxAgeSeconds = 300;

    /**
     * Le code servite dal worker: security (avvisi di sicurezza) e quella predefinita (email, notifiche, realtime).
     *
     * @return list<array{connection: string, queue: string}>
     */
    public function monitoredQueues(): array
    {
        $defaultConnection = (string) config('queue.default');

        return [
            ['connection' => (string) config('auth_security.monitor.queue_connection'), 'queue' => (string) config('auth_security.monitor.queue')],
            ['connection' => $defaultConnection, 'queue' => (string) (config("queue.connections.{$defaultConnection}.queue") ?? 'default')],
        ];
    }

    public function record(string $queue): void
    {
        cache()->put($this->cacheKey($queue), now()->timestamp, now()->addDays(2));
    }

    /**
     * Usato da /up: fallisce se il database non risponde o se una coda non registra un battito da oltre MaxAgeSeconds.
     *
     * @throws QueueHeartbeatStale
     */
    public function ensureHealthy(): void
    {
        DB::select('select 1');

        foreach ($this->monitoredQueues() as ['queue' => $queue]) {
            $lastSeenAt = cache()->get($this->cacheKey($queue));
            $ageInSeconds = is_numeric($lastSeenAt) ? now()->timestamp - (int) $lastSeenAt : null;
            if ($ageInSeconds !== null && $ageInSeconds <= self::MaxAgeSeconds) {
                continue;
            }

            $schedulerSeenAt = cache()->get('scheduler:last_seen_at');
            $scheduler = is_numeric($schedulerSeenAt) ? 'ultimo segnale dello scheduler '.(now()->timestamp - (int) $schedulerSeenAt).' s fa' : 'nessun segnale dello scheduler';

            throw new QueueHeartbeatStale($ageInSeconds === null
                ? "Coda «{$queue}»: nessun battito registrato ({$scheduler})."
                : "Coda «{$queue}»: nessun battito da {$ageInSeconds} s ({$scheduler}).");
        }
    }

    private function cacheKey(string $queue): string
    {
        return "queue:{$queue}:last_seen_at";
    }
}
