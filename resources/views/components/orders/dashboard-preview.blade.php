@props(['order', 'riderView' => false, 'recipientRisk' => null])
<a {{ $attributes->class(['dashboard-order-preview', 'is-urgent' => $order->urgency === 'urgent']) }} href="{{ route('orders.show', $order) }}" aria-label="Apri la richiesta di {{ $order->displayName() }} per {{ $order->recipient_name }}">
    <header class="preview-heading">
        <span class="shipment-card-reference">{{ $order->reference }}</span>
        <x-ui.status-badge :status="$order->status" />
    </header>
    <div class="dashboard-order-parties">
        <div><span class="data-label">Mittente</span><strong>{{ $order->displayName() }}</strong></div>
        <div>
            @if($order->recipientIsMasked())
                <span class="data-label">Destinazione</span><x-orders.warehouse-badge />
            @else
                <span class="data-label">Destinatario</span>
                @if($riderView)
                    <x-orders.recipient-indicator :name="$order->recipient_name" :risk="$recipientRisk" />
                @else
                    <span>{{ $order->recipient_name }}</span>
                @endif
            @endif
        </div>
    </div>
    <x-orders.route :order="$order" />
    <footer class="preview-meta">
        <span class="preview-riders"><x-ui.icon name="bicycle" /> <x-orders.riders :order="$order" /></span>
        <time datetime="{{ $order->pickup_date->toDateString() }}"><x-ui.icon name="calendar3" /> {{ $order->pickup_date->format('d/m/Y') }} · {{ substr($order->pickup_from, 0, 5) }}–{{ substr($order->pickup_to, 0, 5) }}</time>
        @if($riderView)
            <span><x-ui.icon name="box-seam" /> {{ $order->parcel_count }} {{ $order->parcel_count === 1 ? 'collo' : 'colli' }} @if($order->package_type === 'fragile') · FRAGILE @endif</span>
            @if($order->receipt_voided_at)
                <span class="status-pill tone-danger">Incasso stornato</span>
            @endif
        @endif
        @if($order->urgency === 'urgent')
            <span class="preview-urgent">Urgente</span>
        @endif
        <x-orders.goods-charge :order="$order" />
    </footer>
    <x-ui.icon name="arrow-up-right" class="preview-open" />
</a>
