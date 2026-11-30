<?php

namespace App;

enum LogisticsEventType: string
{
    case PickupAssigned = 'pickup_assigned';
    case PickupReassigned = 'pickup_reassigned';
    case PickupReleased = 'pickup_released';
    case PickedUp = 'picked_up';
    case Deposited = 'deposited';
    case ReturnedToWarehouse = 'returned_to_warehouse';
    case DeliveryAssigned = 'delivery_assigned';
    case DeliveryReassigned = 'delivery_reassigned';
    case DeliveryReleased = 'delivery_released';
    case Collected = 'collected';
    case Transferred = 'transferred';
    case Departed = 'departed';
    case Delivered = 'delivered';
    case RecoveryRequired = 'recovery_required';
    case Cancelled = 'cancelled';
    case ReturnRequested = 'return_requested';
    case ReturnAssigned = 'return_assigned';
    case ReturnReleased = 'return_released';
    case ReturnCollected = 'return_collected';
    case ReturnCompleted = 'return_completed';

    public function label(): string
    {
        return match ($this) {
            self::PickupAssigned => 'Rider di ritiro assegnato', self::PickupReassigned => 'Rider di ritiro sostituito', self::PickupReleased => 'Rider di ritiro rimosso',
            self::PickedUp => 'Pacco ritirato', self::Deposited => 'Pacco in magazzino', self::ReturnedToWarehouse => 'Pacco rientrato in magazzino',
            self::DeliveryAssigned => 'Rider di spedizione assegnato', self::DeliveryReassigned => 'Rider di spedizione sostituito', self::DeliveryReleased => 'Rider di spedizione rimosso',
            self::Collected => 'Pacco preso dal magazzino', self::Transferred => 'Pacco passato al nuovo Rider', self::Departed => 'Partenza diretta per la spedizione',
            self::Delivered => 'Pacco consegnato', self::RecoveryRequired => 'Pacco da recuperare', self::Cancelled => 'Ordine annullato',
            self::ReturnRequested => 'Restituzione richiesta', self::ReturnAssigned => 'Restituzione assegnata', self::ReturnReleased => 'Restituzione da riassegnare',
            self::ReturnCollected => 'Pacco preso per la restituzione', self::ReturnCompleted => 'Pacco restituito al mittente',
        };
    }

    /**
     * Eventi che spostano fisicamente il pacco.
     *
     * @return list<self>
     */
    public static function movements(): array
    {
        return [self::PickedUp, self::Deposited, self::ReturnedToWarehouse, self::Collected, self::Transferred, self::Delivered, self::ReturnCollected, self::ReturnCompleted];
    }

    public function icon(): string
    {
        return match ($this) {
            self::PickupAssigned, self::DeliveryAssigned, self::ReturnAssigned => 'person-check',
            self::PickupReassigned, self::DeliveryReassigned, self::Transferred => 'arrow-left-right',
            self::PickupReleased, self::DeliveryReleased, self::ReturnReleased => 'person-dash',
            self::PickedUp, self::Collected, self::ReturnCollected => 'box-seam', self::Deposited, self::ReturnedToWarehouse => 'house-down',
            self::Departed => 'truck', self::Delivered => 'check2-all', self::RecoveryRequired => 'exclamation-triangle', self::Cancelled => 'x-octagon',
            self::ReturnRequested => 'arrow-return-left', self::ReturnCompleted => 'check2-circle',
        };
    }
}
