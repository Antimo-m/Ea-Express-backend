<?php

namespace App\Jobs;

use App\Support\QueueHeartbeat;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Prova che il worker sta davvero elaborando la coda indicata: lo scheduler lo accoda ogni minuto, /up controlla quando è passato l'ultimo. */
class RecordQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    /** Con il worker fermo non si accumula più di un battito in attesa per coda ogni 10 minuti. */
    public int $uniqueFor = 600;

    public function __construct(public string $monitoredQueue) {}

    public function uniqueId(): string
    {
        return $this->monitoredQueue;
    }

    public function handle(QueueHeartbeat $heartbeat): void
    {
        $heartbeat->record($this->monitoredQueue);
    }
}
