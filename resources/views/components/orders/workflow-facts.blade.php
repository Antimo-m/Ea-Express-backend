@props(['order'])
@php
    use App\Custody;
    $user = auth()->user();
    $holder = $order->custodyRider;
    $tracked = $order->usesLogistics() && $order->custody && $order->status !== \App\OrderStatus::Received;
    $custodyIcon = match ($order->custody) { Custody::Rider => 'bicycle', Custody::Warehouse => 'house-door', Custody::Recipient => 'person-check', Custody::Returned => 'arrow-return-left', default => 'shop' };
    $toCollect = $order->usesLogistics() ? $order->custody === Custody::Sender : in_array($order->status, [\App\OrderStatus::Received, \App\OrderStatus::Accepted, \App\OrderStatus::PickupScheduled, \App\OrderStatus::RiderArriving], true);
@endphp
<dl class="operation-facts workflow-context workflow-facts">
    <div><dt><span class="workflow-fact-icon" aria-hidden="true"><x-ui.icon name="activity" /></span>Stato attuale</dt><dd><x-ui.status-badge :status="$order->status" /></dd></div>
    @if($tracked)<div><dt><span class="workflow-fact-icon" aria-hidden="true"><x-ui.icon :name="$custodyIcon" /></span>Il pacco è</dt><dd><strong>{{ $order->custody->label() }}</strong>@if($order->custody === Custody::Rider && $holder)<small>{{ $user->role !== \App\UserRole::Admin && $holder->id === $user->id ? 'Tu' : $holder->name }}</small>@endif</dd></div>@endif
    @if($toCollect)<div class="is-origin"><dt><span class="workflow-fact-icon is-pickup" aria-hidden="true"><x-ui.icon name="box-arrow-up" /></span>Ritira da</dt><dd><strong>{{ $order->displayName() }}</strong><small>{{ trim($order->pickup_address.' '.$order->pickup_street_number) }}, {{ trim($order->pickup_postal_code.' '.$order->pickup_city) }}</small></dd></div>@endif
    {{ $slot }}
    @if($order->recipientIsMasked())
        <div class="is-destination"><dt><span class="workflow-fact-icon is-delivery" aria-hidden="true"><x-ui.icon name="house-door-fill" /></span>Destinazione</dt><dd><x-orders.warehouse-badge /></dd></div>
    @else
        <div class="is-destination"><dt><span class="workflow-fact-icon is-delivery" aria-hidden="true"><x-ui.icon name="geo-alt-fill" /></span>Consegna a</dt><dd><strong>{{ $order->recipient_name }}</strong><small>{{ trim($order->delivery_address.' '.$order->delivery_street_number) }}, {{ trim($order->delivery_postal_code.' '.$order->delivery_city) }}</small></dd></div>
    @endif
    @if(($charge = $order->recipientCharge()) && ! in_array($order->status->value, \App\OrderStatus::closed(), true))
        <div class="is-money"><dt><span class="workflow-fact-icon" aria-hidden="true"><x-ui.icon name="cash-stack" /></span>Alla consegna</dt><dd>@if($charge['goods_payment'] === 'prepaid')<strong>Già pagato</strong><small>Non riscuotere denaro dal destinatario</small>@else<strong>Riscuoti {{ $charge['total_cents'] === null ? 'importo da confermare' : \App\Support\Money::format($charge['total_cents']) }}</strong><small>Merce {{ \App\Support\Money::format($charge['goods_cents']) }}{{ $charge['cod_confirmed'] ? '' : ' (da confermare)' }} + spedizione {{ $charge['tariff_cents'] === null ? 'da confermare' : \App\Support\Money::format($charge['tariff_cents']) }}</small>@endif</dd></div>
    @endif
</dl>
