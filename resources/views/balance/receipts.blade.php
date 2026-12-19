<div class="register-table-wrap finance-desktop-register"><table class="table register-table accounting-table register-table--{{ $mode ?? 'pending' }}" data-table-static>
    <caption class="visually-hidden">{{ $caption }}</caption>
    <thead><tr><th scope="col">Cliente e ordine</th><th scope="col">Consegna</th><th scope="col" class="text-end">{{ match($mode) { 'recorded' => 'Incasso effettivo', 'reversed' => 'Tariffa esclusa', default => 'Da registrare' } }}</th><th scope="col">Stato</th><th scope="col">Operazioni</th></tr></thead>
    <tbody>@forelse($receipts as $order)<tr data-receipt="{{ $order->slug }}" class="receipt-line receipt-line--{{ $mode }}">
        <td><span class="receipt-chip" aria-hidden="true"><x-ui.icon :name="$mode === 'reversed' ? 'arrow-counterclockwise' : ($mode === 'recorded' ? 'check2-circle' : 'cash-coin')" /></span><a class="register-primary" href="{{ route('orders.show', $order) }}">{{ $order->displayName() }}</a><span class="register-reference">{{ $order->reference }}</span></td>
        <td><time datetime="{{ $order->delivered_at->toIso8601String() }}">{{ $order->delivered_at->timezone('Europe/Rome')->format('d/m/Y') }}</time>@include('balance.delivery-rider')</td>
        <td class="text-end register-amount">@php($receiptAmount = $mode === 'recorded' ? (int) $order->payments_sum_share_cents : ($mode === 'reversed' ? \App\Support\ShippingEconomics::shareOfPrice($order) : \App\Support\ShippingEconomics::shareOfPrice($order) - (int) $order->payments_sum_share_cash_cents))<x-ui.money :amount="$receiptAmount" :tone="$mode === 'reversed' ? 'out' : 'in'" />@if($order->shipping_type === 'external' && $order->carrier_cost_cents > 0)<small class="receipt-carrier-split">Margine · cliente {{ \App\Support\Money::format($order->price_cents) }} − vettore {{ \App\Support\Money::format($order->carrier_cost_cents) }}</small>@elseif($mode === 'recorded')<small>Tariffa: {{ \App\Support\Money::format($order->price_cents) }}</small>@endif @if($mode === 'pending' && $order->goods_payment === \App\GoodsPayment::CashOnDelivery)<small class="receipt-goods-note">+ merce {{ \App\Support\Money::format($order->cod_amount_cents) }} dal destinatario, non è un ricavo</small>@endif</td>
        <td>@include('balance.receipt-status')</td>
        <td><div class="register-actions">@include('balance.receipt-actions')</div></td>
    </tr>@empty<tr><td colspan="5" class="register-empty">{{ $empty }}</td></tr>@endforelse</tbody>
</table></div>
<div class="finance-mobile-list" aria-label="{{ $caption }}">
@forelse($receipts as $order)
    <details class="cash-movement cash-movement--{{ $mode }}" data-cash-receipt="{{ $order->slug }}">
        <summary><span class="cash-movement-identity"><strong>{{ match($mode) { 'recorded' => 'Incasso registrato', 'reversed' => 'Incasso stornato', default => 'Da incassare' } }}</strong><span>{{ $order->reference }} · {{ $order->displayName() }}</span><time datetime="{{ $order->delivered_at->toIso8601String() }}">{{ $order->delivered_at->timezone('Europe/Rome')->format('d/m/Y — H:i') }}</time></span><span class="cash-movement-value">{{ \App\Support\Money::format($mode === 'recorded' ? (int) $order->payments_sum_share_cents : ($mode === 'reversed' ? \App\Support\ShippingEconomics::shareOfPrice($order) : \App\Support\ShippingEconomics::shareOfPrice($order) - (int) $order->payments_sum_share_cash_cents)) }}<small>{{ match($mode) { 'recorded' => 'Entrata registrata', 'reversed' => 'Tariffa esclusa', default => 'Residuo da registrare' } }}</small></span></summary>
        <div class="cash-movement-detail"><dl>
            <div><dt>Cliente / mittente</dt><dd>{{ $order->displayName() }}</dd></div>
            <div><dt>Destinatario</dt><dd>{{ $order->recipient_name }}</dd></div>
            <div><dt>Rider</dt><dd>@include('balance.delivery-rider')</dd></div>
            <div><dt>Tariffa originale</dt><dd>{{ \App\Support\Money::format($order->price_cents) }}</dd></div>
            @if($order->shipping_type === 'external' && $order->carrier_cost_cents > 0)<div><dt>Costo vettore</dt><dd>{{ \App\Support\Money::format($order->carrier_cost_cents) }}</dd></div><div><dt>Margine EA-Express</dt><dd>{{ \App\Support\Money::format(\App\Support\ShippingEconomics::shareOfPrice($order)) }}</dd></div>@endif
            <div><dt>Stato</dt><dd>@include('balance.receipt-status')</dd></div>
            @if($order->paid_at)<div><dt>Data incasso</dt><dd>{{ $order->paid_at->timezone('Europe/Rome')->format('d/m/Y H:i') }}</dd></div>@endif
        </dl><div class="register-actions"><a class="btn btn-outline-primary btn-sm" href="{{ route('orders.show', $order) }}">Apri ordine</a>@include('balance.receipt-actions')</div></div>
    </details>
@empty<p class="register-empty">{{ $empty }}</p>@endforelse
</div>
@foreach($receipts as $order)@include('balance.receipt-dialogs')@endforeach
{{ $receipts->links('components.ui.pagination', ['compact' => true]) }}
