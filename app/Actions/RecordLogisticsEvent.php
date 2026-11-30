<?php

namespace App\Actions;

use App\LogisticsEventType;
use App\Models\LogisticsEvent;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Str;

class RecordLogisticsEvent
{
    /**
     * Fotografia da prendere prima della modifica: stato e custodia di partenza.
     *
     * @return array{status_before: string, custody_before: ?string, custody_rider_before_id: ?int}
     */
    public static function snapshot(Order $order): array
    {
        return ['status_before' => $order->status->value, 'custody_before' => $order->custody?->value, 'custody_rider_before_id' => $order->custody_rider_id];
    }

    /** @param array{status_before: string, custody_before: ?string, custody_rider_before_id: ?int} $before */
    public function handle(Order $order, ?User $actor, LogisticsEventType $type, array $before, ?int $riderId = null, ?int $previousRiderId = null, ?string $reason = null): void
    {
        $event = new LogisticsEvent;
        $event->forceFill([
            ...$before, 'order_id' => $order->id, 'type' => $type, 'actor_id' => $actor?->id, 'rider_id' => $riderId, 'previous_rider_id' => $previousRiderId,
            'status_after' => $order->status, 'custody_after' => $order->custody, 'custody_rider_after_id' => $order->custody_rider_id,
            'reason' => $reason === null ? null : Str::limit($reason, 497, '…'),
        ])->save();
    }
}
