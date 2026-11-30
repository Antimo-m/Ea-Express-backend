@props(['order'])
{{-- Due assegnazioni distinte nel nuovo flusso; gli ordini precedenti conservano l'assegnazione unica. --}}
@if($order->usesLogistics())
<span {{ $attributes->class(['order-riders']) }}><span class="order-rider"><span class="order-rider-role">Rider di ritiro:</span> <x-orders.rider-name :rider="$order->pickupRider" /></span><span class="order-rider"><span class="order-rider-role">Rider di spedizione:</span> <x-orders.rider-name :rider="$order->deliveryRider" /></span></span>
@else
<span {{ $attributes->class(['order-riders']) }}><span class="order-rider">Rider: {{ $order->rider?->name ?: 'In attesa di assegnazione' }}</span></span>
@endif
