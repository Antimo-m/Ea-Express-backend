<?php

namespace App;

/** La merce è già stata pagata al negozio, oppure il destinatario paga alla consegna merce e spedizione (contrassegno). */
enum GoodsPayment: string
{
    case Prepaid = 'prepaid';
    case CashOnDelivery = 'cod';

    public function label(): string
    {
        return match ($this) {
            self::Prepaid => 'Merce già pagata', self::CashOnDelivery => 'Paga il destinatario alla consegna',
        };
    }

    /**
     * Merce già pagata: la spedizione è a carico del mittente. Pagamento alla consegna: il destinatario paga merce e spedizione.
     */
    public function shippingPayer(): ShippingPayer
    {
        return match ($this) {
            self::Prepaid => ShippingPayer::Store, self::CashOnDelivery => ShippingPayer::Recipient,
        };
    }

    /**
     * La scelta compare solo sui nuovi ordini e richiede il flusso logistico con Rider di ritiro e di spedizione.
     * Con il flag spento i campi vengono ignorati e gli ordini restano come oggi.
     */
    public static function enabled(): bool
    {
        return (bool) config('finance.goods_flow') && (bool) config('logistics.split_flow');
    }
}
