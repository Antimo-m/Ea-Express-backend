<?php

namespace App\Support;

use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Barra di avanzamento dello staff nel nuovo flusso: ogni Rider vede soltanto le tappe del proprio compito,
 * l'Admin il percorso completo. La timeline pubblica resta quella di OrderProgress::forCustomer().
 */
class LogisticsProgress
{
    private const array Labels = [
        'received' => 'Richiesta ricevuta', 'accepted' => 'Ordine confermato', 'rider_arriving' => 'In movimento verso il pacco', 'picked_up' => 'Pacco ritirato',
        'warehouse' => 'Pacco in magazzino', 'collected' => 'Pacco preso dal magazzino', 'transferred' => 'Pacco preso in carico',
        'in_transit' => 'Pacco in transito', 'out_for_delivery' => 'Pacco in consegna', 'delivered' => 'Pacco consegnato',
    ];

    public function __construct(private OrderProgress $orders) {}

    /** @return array<string, mixed> */
    public function forStaff(Order $order, User $viewer): array
    {
        if (! $order->usesLogistics()) {
            return $this->orders->current($order);
        }
        $movements = $order->logisticsEvents()->whereIn('type', LogisticsEventType::movements())->orderBy('id')->get(['id', 'type', 'created_at', 'custody_rider_after_id']);
        $stages = $this->stages($order, $viewer, $movements);
        $times = $this->times($order, $movements);
        $current = $this->currentStage($order, $stages);
        $currentIndex = array_search($current, $stages, true);
        $steps = [];
        foreach ($stages as $index => $stage) {
            $isCurrent = $index === $currentIndex && $stage !== 'delivered';
            // Dopo un rientro in magazzino le tappe successive tornano da registrare: il passaggio precedente resta nello storico.
            $complete = $currentIndex !== false && ($index < $currentIndex || ($stage === 'delivered' && $index === $currentIndex));
            $at = $complete || $isCurrent ? ($times[$stage] ?? null) : null;
            $steps[] = ['status' => $stage, 'label' => self::Labels[$stage], 'state' => $isCurrent ? 'current' : ($complete ? 'complete' : 'future'), 'at' => $at, 'optional' => false, 'public_note' => null,
                'description' => $isCurrent ? 'Passaggio registrato.' : ($complete ? 'Passaggio registrato' : 'Da registrare')];
        }
        $exception = in_array($order->status, [OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue, OrderStatus::Rescheduled, OrderStatus::Cancelled, OrderStatus::Rejected], true) && ! $this->resumed($order)
            ? $this->exception($order) : null;
        $delivered = $order->status === OrderStatus::Delivered && in_array('delivered', $stages, true);
        $position = $currentIndex === false ? 0 : $currentIndex;

        return [
            'position' => $position,
            'state' => match (true) {
                $exception !== null => in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Rejected], true) ? 'stopped' : 'paused',
                $delivered => 'arrived',
                default => 'moving',
            },
            'steps' => $steps, 'exception' => $exception,
            'pricing' => in_array($order->price_state, ['awaiting_customer', 'awaiting_rider', 'rejected', 'unavailable'], true) ? $order->priceLabel() : null,
            'headline' => $exception ? null : ($currentIndex === false ? $this->waiting($order, $viewer) : null),
            'task' => $this->task($order, $viewer),
        ];
    }

    /** @return 'admin'|'pickup'|'both'|'delivery' */
    public function task(Order $order, User $viewer): string
    {
        if ($viewer->role === UserRole::Admin) {
            return 'admin';
        }
        $pickup = $order->pickup_rider_id === $viewer->id;
        $delivery = $order->delivery_rider_id === $viewer->id;

        return $delivery ? ($pickup ? 'both' : 'delivery') : 'pickup';
    }

    /** @return list<string> */
    private function stages(Order $order, User $viewer, Collection $movements): array
    {
        $shipping = ['in_transit', 'out_for_delivery', 'delivered'];
        $warehoused = $order->custody === Custody::Warehouse || $movements->contains(fn ($event): bool => $event->type === LogisticsEventType::Deposited || $event->type === LogisticsEventType::ReturnedToWarehouse);
        $departed = $order->dispatched_at !== null || $order->status === OrderStatus::Delivered;
        $take = $this->transfer($order, $movements) ? 'transferred' : 'collected';

        return match ($this->task($order, $viewer)) {
            'pickup' => ['rider_arriving', 'picked_up', 'warehouse'],
            'delivery' => [$take, ...$shipping],
            'both' => $warehoused || $take === 'transferred'
                ? ['rider_arriving', 'picked_up', ...($warehoused ? ['warehouse'] : []), $take, ...$shipping]
                : ['rider_arriving', 'picked_up', ...($departed ? $shipping : [])],
            default => ['received', 'accepted', 'rider_arriving', 'picked_up', ...($warehoused ? ['warehouse'] : []), ...$shipping],
        };
    }

    /** La presa in carico avviene (o è avvenuta) da un altro Rider e non dal magazzino. */
    private function transfer(Order $order, Collection $movements): bool
    {
        if ($order->awaitingCollection()) {
            return $order->custody === Custody::Rider;
        }

        return $movements->last(fn ($event): bool => in_array($event->type, [LogisticsEventType::Collected, LogisticsEventType::Transferred], true))?->type === LogisticsEventType::Transferred;
    }

    /** @param list<string> $stages */
    private function currentStage(Order $order, array $stages): ?string
    {
        $shipped = match ($order->status) {
            OrderStatus::OutForDelivery, OrderStatus::Delivered => $order->status->value,
            default => 'in_transit',
        };
        $stage = match (true) {
            $order->status === OrderStatus::Delivered => 'delivered',
            $order->custody === Custody::Warehouse => 'warehouse',
            $order->custody === Custody::Rider && $order->dispatched_at !== null && ! $order->awaitingCollection() => $shipped,
            $order->custody === Custody::Rider && $order->dispatched_at === null => 'picked_up',
            $order->custody === Custody::Rider => in_array('transferred', $stages, true) ? null : $shipped,
            $order->status === OrderStatus::RiderArriving => 'rider_arriving',
            $order->status === OrderStatus::Received => 'received',
            default => 'accepted',
        };

        return in_array($stage, $stages, true) ? $stage : null;
    }

    /** @return array<string, Carbon> */
    private function times(Order $order, Collection $movements): array
    {
        $times = $order->events()->whereNull('delay_action')->selectRaw('status, MAX(created_at) AS at')->groupBy('status')->toBase()->pluck('at', 'status')
            ->map(fn (string $at): Carbon => Carbon::parse($at, 'UTC'))->all();
        foreach (['warehouse' => [LogisticsEventType::Deposited, LogisticsEventType::ReturnedToWarehouse], 'collected' => [LogisticsEventType::Collected], 'transferred' => [LogisticsEventType::Transferred]] as $stage => $types) {
            $event = $movements->last(fn ($movement): bool => in_array($movement->type, $types, true));
            if ($event) {
                $times[$stage] = $event->created_at;
            }
        }
        $times['received'] ??= $order->created_at;
        // Se la spedizione è ripartita dopo un rientro, il transito è quello dell'ultima presa in carico.
        if ($order->dispatched_at && (! isset($times['in_transit']) || $order->dispatched_at->greaterThan($times['in_transit']))) {
            $times['in_transit'] = $order->dispatched_at;
        }

        return $times;
    }

    /** Un problema segnalato in viaggio resta visibile finché il pacco non viene depositato: da lì si riparte. */
    private function resumed(Order $order): bool
    {
        return $order->custody === Custody::Warehouse && $order->isOpen();
    }

    /** @return array<string, mixed> */
    private function exception(Order $order): array
    {
        $event = $order->events()->whereNull('delay_action')->where('status', $order->status)->latest('created_at')->orderByDesc('id')->first();

        return ['status' => $order->status->value, 'label' => $order->status->label(), 'tone' => $order->status->tone(), 'note' => $event?->public_note, 'at' => $event?->created_at, 'last' => null];
    }

    private function waiting(Order $order, User $viewer): string
    {
        return match (true) {
            $order->awaitingCollection() && $order->custody === Custody::Warehouse => 'Da prendere dal magazzino',
            $order->awaitingCollection() => 'Da prendere in carico',
            default => 'Da iniziare',
        };
    }
}
