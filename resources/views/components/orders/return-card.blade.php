@props(['order', 'return', 'riders'])
@php
    $state = $return->state;
    $self = auth()->user()->slug;
    $custodyIcon = match ($order->custody) { \App\Custody::Rider => 'bicycle', \App\Custody::Returned => 'shop', default => 'house-door' };
@endphp
<section class="surface rider-assignment-card order-return-card" id="order-return" data-workspace-region="order-return" aria-labelledby="order-return-title">
    <header class="order-return-heading"><span class="order-return-icon" aria-hidden="true"><x-ui.icon name="arrow-return-left" /></span><div><h2 id="order-return-title">Restituzione del pacco</h2><x-ui.status-badge :tone="$state->tone()" :label="$state->label()" /></div></header>
    <dl class="order-return-facts">
        <div><dt><x-ui.icon name="chat-left-text" />Motivo</dt><dd>{{ $return->causeLabel() }}</dd></div>
        <div><dt><x-ui.icon :name="$custodyIcon" />Il pacco è</dt><dd>{{ $order->custody?->label() }}@if($order->custody === \App\Custody::Rider) · {{ $order->custodyRider?->name }}@endif</dd></div>
        <div><dt><x-ui.icon name="shop" />Riporta a</dt><dd>{{ $order->displayName() }}<small>{{ trim($order->pickup_address.' '.$order->pickup_street_number) }}, {{ $order->pickup_city }}</small></dd></div>
        <div class="order-return-person"><dt><x-ui.icon name="person-check" />Chi lo restituisce</dt><dd>@if($return->rider){{ $return->rider->name }}{{ $return->rider->slug === $self ? ' · Tu (Admin)' : '' }}@else<span class="order-return-missing">Nessuno: da assegnare</span>@endif</dd></div>
        @if($return->completed_at)<div><dt><x-ui.icon name="calendar-check" />Restituito il</dt><dd>{{ $return->completed_at->timezone('Europe/Rome')->format('d/m/Y H:i') }}</dd></div>@endif
    </dl>
    @if($state !== \App\OrderReturnState::Completed)
        <form method="post" action="{{ route('returns.update', $return) }}" class="order-return-assign">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="assign">
            <label class="form-label" for="return-rider-{{ $return->slug }}">{{ $return->rider ? 'Cambia persona incaricata' : 'Persona incaricata' }}</label>
            <div class="order-return-controls"><select class="form-select" id="return-rider-{{ $return->slug }}" name="rider_id" required><option value="">Scegli una persona</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected($return->rider?->slug === $rider->slug)>{{ $rider->name }}{{ $rider->slug === $self ? ' · Tu (Admin)' : '' }}</option>@endforeach</select><x-ui.icon-button action="confirm" type="submit" label="Assegna la restituzione" /></div>
        </form>
        @if($state !== \App\OrderReturnState::Pending || $order->custody === \App\Custody::Rider)
        <div class="order-return-actions">
            @if($state === \App\OrderReturnState::Assigned)<form method="post" action="{{ route('returns.update', $return) }}">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="collect"><button type="submit" class="btn order-return-action"><x-ui.icon name="box-seam" /><span>Pacco preso per la restituzione</span></button></form>@endif
            @if($state === \App\OrderReturnState::Collected)<form method="post" action="{{ route('returns.update', $return) }}" data-confirm="Conferma restituzione" data-confirm-name="{{ $order->displayName() }}" data-confirm-description="Conferma solo se il pacco è stato riconsegnato al mittente.">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="complete"><button type="submit" class="btn order-return-action is-primary"><x-ui.icon name="check2-circle" /><span>Pacco restituito al mittente</span></button></form>@endif
            @if($order->custody === \App\Custody::Rider)<form method="post" action="{{ route('returns.update', $return) }}">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="deposit"><button type="submit" class="btn order-return-action is-warehouse"><x-ui.icon name="house-down" /><span>Rientrato in magazzino</span></button></form>@endif
        </div>
        @endif
    @endif
</section>
