<?php

namespace App;

/** Dove si trova fisicamente il pacco, indipendentemente da chi è incaricato di portarlo. */
enum Custody: string
{
    case Sender = 'sender';
    case Rider = 'rider';
    case Warehouse = 'warehouse';
    case Recipient = 'recipient';
    case Returned = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::Sender => 'Presso il mittente', self::Rider => 'In custodia del Rider', self::Warehouse => 'In magazzino',
            self::Recipient => 'Consegnato al destinatario', self::Returned => 'Restituito al mittente',
        };
    }
}
