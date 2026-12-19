<?php

namespace App;

/** Come il rider prende in carico una merce da pagare alla consegna: pagandola al negozio oppure in contrassegno. */
enum GoodsPickupMode: string
{
    case AdvancePersonal = 'advance_personal';
    case AdvanceCompany = 'advance_company';
    case Consignment = 'consignment';

    public function label(): string
    {
        return match ($this) {
            self::AdvancePersonal => 'Merce pagata al negozio con denaro del rider',
            self::AdvanceCompany => 'Merce pagata al negozio con il fondo aziendale',
            self::Consignment => 'Ritiro in contrassegno',
        };
    }

    public function isAdvance(): bool
    {
        return $this !== self::Consignment;
    }
}
