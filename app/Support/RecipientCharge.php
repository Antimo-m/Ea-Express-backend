<?php

namespace App\Support;

use App\GoodsPayment;
use App\Models\Order;
use App\ShippingPayer;

/**
 * Unico calcolo di quanto il destinatario paga alla consegna. Merce già pagata: niente (la spedizione resta dovuta dal
 * mittente). Pagamento alla consegna: valore della merce più tariffa. Lo usano riepiloghi, dettaglio, dashboard ed etichette.
 */
class RecipientCharge
{
    /**
     * @return array{goods_payment: string, shipping_payer: string, goods_cents: int, tariff_cents: ?int, total_cents: ?int, cod_confirmed: bool}
     */
    public static function calculate(GoodsPayment $payment, ?int $codCents, ShippingPayer $payer, ?int $tariffCents, bool $codConfirmed = false): array
    {
        $goods = $payment === GoodsPayment::CashOnDelivery ? (int) $codCents : 0;
        $tariff = $payer === ShippingPayer::Recipient ? $tariffCents : 0;

        return [
            'goods_payment' => $payment->value, 'shipping_payer' => $payer->value,
            'goods_cents' => $goods, 'tariff_cents' => $tariff,
            'total_cents' => $tariff === null ? null : $goods + $tariff,
            'cod_confirmed' => $payment === GoodsPayment::CashOnDelivery ? $codConfirmed : true,
        ];
    }

    /**
     * Gli ordini creati prima della funzione non hanno questi dati: restituisce null e chi chiama mantiene il comportamento storico.
     *
     * @return array{goods_payment: string, shipping_payer: string, goods_cents: int, tariff_cents: ?int, total_cents: ?int, cod_confirmed: bool}|null
     */
    public static function forOrder(Order $order): ?array
    {
        if ($order->goods_payment === null || $order->shipping_payer === null) {
            return null;
        }

        return self::calculate($order->goods_payment, $order->cod_amount_cents, $order->shipping_payer, $order->price_cents, $order->cod_confirmed_at !== null);
    }

    /**
     * Dati del modulo già validati (riepilogo prima della conferma): pagatore e importo della merce derivano dalla sola
     * risposta «La merce è già stata pagata?» e dal valore della merce.
     *
     * @param  array<string, mixed>  $data
     * @return array{goods_payment: string, shipping_payer: string, goods_cents: int, tariff_cents: ?int, total_cents: ?int, cod_confirmed: bool}|null
     */
    public static function forCheckout(array $data, ?int $tariffCents): ?array
    {
        $payment = GoodsPayment::tryFrom((string) ($data['goods_payment'] ?? ''));
        if (! $payment) {
            return null;
        }

        return self::calculate($payment, self::codCents($payment, Money::cents((string) ($data['parcel_value'] ?? '0'))), $payment->shippingPayer(), $tariffCents);
    }

    /** Con il pagamento alla consegna il destinatario paga l'intero valore della merce: nessun importo parziale. */
    public static function codCents(GoodsPayment $payment, ?int $parcelValueCents): ?int
    {
        return $payment === GoodsPayment::CashOnDelivery ? (int) $parcelValueCents : null;
    }
}
