<?php

namespace App;

/** Chi paga la tariffa di spedizione, indipendentemente da come viene pagata la merce. */
enum ShippingPayer: string
{
    case Store = 'store';
    case Recipient = 'recipient';

    public function label(): string
    {
        return match ($this) {
            self::Store => 'Mittente', self::Recipient => 'Destinatario',
        };
    }
}
