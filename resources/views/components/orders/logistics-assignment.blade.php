@props(['order', 'riders'])
@php
    $dispatched = $order->dispatched_at !== null && $order->custody === \App\Custody::Rider;
    $self = auth()->user()->slug;
@endphp
<section class="surface rider-assignment-card logistics-assignment" id="rider-assignment" aria-labelledby="rider-assignment-title">
    <header class="section-heading"><h2 id="rider-assignment-title">Incaricati</h2></header>
    <div class="logistics-assignment-block">
        <p class="rider-assignment-current"><span class="data-label">Rider di ritiro</span><strong><x-orders.rider-name :rider="$order->pickupRider" /></strong></p>
        @if($order->pickupRiderReassignable())
            <form data-order-action method="post" action="{{ route('orders.assignment', $order) }}" class="rider-assignment-controls rider-assignment-compact">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="role" value="pickup">
                <div><label class="form-label" for="assign-pickup-rider">Cambia Rider di ritiro</label><select class="form-select" id="assign-pickup-rider" name="rider_id" required><option value="">Da assegnare</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected($order->pickupRider?->slug === $rider->slug)>{{ $rider->name }}{{ $rider->slug === $self ? ' · Tu (Admin)' : '' }}</option>@endforeach</select></div><x-ui.icon-button action="confirm" type="submit" label="Conferma Rider di ritiro" />
            </form>
        @elseif($order->picked_up_at)
            <p class="rider-assignment-locked" role="note"><x-ui.icon name="lock" /><span>Ritirato il {{ $order->picked_up_at->timezone('Europe/Rome')->format('d/m/Y H:i') }}: chi ha ritirato resta nello storico.</span></p>
        @endif
    </div>
    <div class="logistics-assignment-block">
        <p class="rider-assignment-current"><span class="data-label">Rider di spedizione</span><strong><x-orders.rider-name :rider="$order->deliveryRider" /></strong></p>
        @if($order->isOpen())
            <form data-order-action method="post" action="{{ route('orders.assignment', $order) }}" class="form-stack logistics-delivery-form">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="role" value="delivery">
                @if($dispatched)<x-ui.field name="reason" id="assign-delivery-reason" label="Motivo della sostituzione" maxlength="500" placeholder="Es. guasto al veicolo" required />@endif
                <div class="rider-assignment-controls rider-assignment-compact"><div><label class="form-label" for="assign-delivery-rider">{{ $order->delivery_rider_id ? 'Sostituisci' : 'Assegna' }} Rider di spedizione</label><select class="form-select" id="assign-delivery-rider" name="rider_id" @required($dispatched)><option value="">Da assegnare</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected($order->deliveryRider?->slug === $rider->slug)>{{ $rider->name }}{{ $rider->slug === $self ? ' · Tu (Admin)' : '' }}</option>@endforeach</select></div><x-ui.icon-button action="confirm" type="submit" label="Conferma Rider di spedizione" /></div>
            </form>
            <p class="small text-secondary mb-0">{{ $dispatched ? 'Il pacco è in viaggio: il nuovo Rider prosegue solo dopo avere confermato di averlo in mano.' : 'L’assegnazione non sposta il pacco: serve la conferma di chi lo prende.' }}</p>
        @endif
    </div>
</section>
