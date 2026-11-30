@php
    use App\Support\WarehouseBoard;
    $base = request()->except(['date', 'page', 'movements_page']);
    $link = fn (array $changes): string => route('warehouse.index', array_filter([...request()->except(['page', 'movements_page']), ...$changes], fn ($value) => $value !== null && $value !== ''));
    $isToday = $day->isSameDay($today);
    $future = $day->greaterThan($today);
    $dayLabel = $day->copy()->locale('it')->translatedFormat('l j F Y');
    $filtered = collect(request()->only(['q', 'customer_id', 'city', 'postal_code', 'pickup_rider_id', 'delivery_rider_id', 'deposited', 'scheduled', 'urgency', 'assignment', 'late']))->filter(fn ($value) => filled($value))->isNotEmpty();
    $selectable = $view === 'present' && ($isToday || $future);
    $assignmentOptions = ['' => 'Tutti', 'missing' => 'Da assegnare', 'assigned' => 'Assegnati', 'returns' => 'In restituzione'];
@endphp
<x-app-layout title="Magazzino">
<div class="warehouse-page">
    <header class="page-heading warehouse-heading">
        <div><span class="eyebrow">CENTRO OPERATIVO</span><h1>Magazzino</h1><p>Pacchi ritirati in attesa della spedizione. Restano qui finché qualcuno non conferma di averli presi.</p></div>
        <nav class="warehouse-day" aria-label="Giornata">
            <x-ui.icon-button icon="chevron-left" label="Giornata precedente" :href="$link(['date' => $day->copy()->subDay()->toDateString()])" />
            <form method="get" action="{{ route('warehouse.index') }}" class="warehouse-day-form" data-warehouse-day>
                @foreach($base as $name => $value)@if(is_string($value) && $value !== '')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif @endforeach
                <label class="visually-hidden" for="warehouse-date">Giornata</label><input type="date" id="warehouse-date" name="date" class="form-control" value="{{ $day->toDateString() }}">
                <noscript><button class="btn btn-outline-secondary">Vai</button></noscript>
            </form>
            <x-ui.icon-button icon="chevron-right" label="Giornata successiva" :href="$link(['date' => $day->copy()->addDay()->toDateString()])" />
            @unless($isToday)<a class="btn btn-outline-secondary warehouse-today" href="{{ $link(['date' => null]) }}">Oggi</a>@endunless
        </nav>
    </header>

    <dl class="warehouse-summary" aria-label="Riepilogo di adesso" data-workspace-region="warehouse-summary">
        <div><dt><x-ui.icon name="house-door" />In magazzino</dt><dd>{{ $summary['present'] }}</dd></div>
        <div @class(['is-warning' => $summary['unassigned']])><dt><x-ui.icon name="person-exclamation" />Da assegnare</dt><dd>{{ $summary['unassigned'] }}</dd></div>
        <div><dt><x-ui.icon name="person-check" />Assegnati</dt><dd>{{ $summary['assigned'] }}</dd></div>
        <div @class(['is-danger' => $summary['returns']])><dt><x-ui.icon name="arrow-return-left" />Da restituire</dt><dd>{{ $summary['returns'] }}</dd></div>
        @if($summary['scheduled_today'])<div><dt><x-ui.icon name="calendar-event" />Consegne di oggi</dt><dd>{{ $summary['scheduled_today'] }}</dd></div>@endif
        @if($summary['recover'])<div class="is-danger"><dt><x-ui.icon name="exclamation-triangle" />Da recuperare</dt><dd>{{ $summary['recover'] }}</dd></div>@endif
    </dl>

    <nav class="warehouse-tabs" aria-label="Viste del magazzino">
        @foreach(['present' => $future ? 'Presenti ora' : ($isToday ? 'Presenti' : 'Presenti a fine giornata'), 'movements' => 'Operazioni del giorno', 'returns' => 'Restituzioni', 'recover' => 'Da recuperare'] as $key => $label)
            @continue($key === 'recover' && ! $summary['recover'] && $view !== 'recover')
            <a href="{{ $link(['view' => $key === 'present' ? null : $key]) }}" @if($view === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if($view !== 'movements')
    <x-ui.filters :reset="route('warehouse.index', array_filter(['date' => $isToday ? null : $day->toDateString(), 'view' => $view === 'present' ? null : $view]))">
        <x-slot:search><x-ui.field name="q" label="Cerca ordine" :value="request('q')" placeholder="Cerca ordine o cliente…" /></x-slot:search>
        @unless($isToday)<input type="hidden" name="date" value="{{ $day->toDateString() }}" data-filter-context>@endunless
        @if($view !== 'present')<input type="hidden" name="view" value="{{ $view }}" data-filter-context>@endif
        <x-ui.filter-select name="assignment" label="Assegnazione" :options="$assignmentOptions" size="md" />
        <div class="filter-control filter-md"><x-ui.field name="city" label="Località" :value="request('city')" placeholder="Località…" /></div>
        <x-ui.searchable-select name="delivery_rider_id" label="Rider di spedizione" :options="$filterRiders" :value="request('delivery_rider_id')" />
        <x-slot:secondary>
            <div class="filter-control filter-sm"><x-ui.field name="postal_code" label="CAP" :value="request('postal_code')" inputmode="numeric" maxlength="5" placeholder="CAP…" /></div>
            <x-ui.searchable-select name="pickup_rider_id" label="Rider di ritiro" :options="$filterRiders" :value="request('pickup_rider_id')" />
            <x-ui.searchable-select name="customer_id" label="Cliente" :options="$customers" :value="request('customer_id')" />
            <x-ui.filter-select name="urgency" label="Priorità" :options="['' => 'Tutte', 'standard' => 'Standard', 'urgent' => 'Urgente']" />
            <x-ui.field name="deposited" label="Depositato il" type="date" :value="request('deposited')" />
            <x-ui.field name="scheduled" label="Consegna prevista il" type="date" :value="request('scheduled')" />
            <x-ui.filter-select name="late" label="Ritardo" :options="['' => 'Tutti', '1' => 'Fermi da oltre '.WarehouseBoard::LateAfterHours.' ore']" size="md" />
        </x-slot:secondary>
    </x-ui.filters>
    @endif

    <div data-workspace-region="warehouse-list" class="warehouse-results">
    @if($future && $view === 'present')<p class="warehouse-note" role="note"><x-ui.icon name="calendar-event" /><span>{{ ucfirst($dayLabel) }}: {{ $scheduled === 0 ? 'nessuna consegna programmata' : ($scheduled === 1 ? '1 consegna programmata' : $scheduled.' consegne programmate') }} tra i pacchi presenti. Sotto vedi i pacchi in magazzino adesso.</span></p>@endif
    @if($view === 'present' && ! $isToday && ! $future)<p class="warehouse-note" role="note"><x-ui.icon name="clock-history" /><span>{{ ucfirst($dayLabel) }}: pacchi presenti a fine giornata. Incaricati e stato sono quelli attuali.</span></p>@endif

    @if($view === 'movements')
        <section class="surface warehouse-movements" aria-labelledby="warehouse-movements-title">
            <header class="section-heading"><div><span class="eyebrow">{{ mb_strtoupper($dayLabel) }}</span><h2 id="warehouse-movements-title">Operazioni del giorno <span class="count-pill">{{ $movements->total() }}</span></h2></div></header>
            <ol class="logistics-history-list">
                @forelse($movements as $event)
                    <li><span class="logistics-history-icon" aria-hidden="true"><x-ui.icon :name="$event->type->icon()" /></span><div><div class="logistics-history-head"><strong>{{ $event->type->label() }}</strong><time datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone('Europe/Rome')->format('H:i') }}</time></div><p><a href="{{ route('orders.show', $event->order) }}">{{ $event->order->reference }}</a><span>{{ $event->order->displayName() }}</span><span>{{ trim($event->order->delivery_postal_code.' '.$event->order->delivery_city) }}</span><span>Rider: <b>{{ $event->rider?->name ?? '—' }}</b></span></p>@if($event->reason)<p class="logistics-history-reason">{{ $event->reason }}</p>@endif</div></li>
                @empty<li class="text-secondary">{{ $future ? 'Giornata futura: nessuna operazione registrata.' : 'Nessuna operazione di magazzino in questa giornata.' }}</li>@endforelse
            </ol>
            {{ $movements->links('components.ui.pagination') }}
        </section>
    @else
        @if($selectable && $orders->contains(fn ($order) => $order->isOpen() && $order->custody === \App\Custody::Warehouse))
        <form method="post" action="{{ route('warehouse.assign') }}" id="warehouse-bulk" class="warehouse-bulk" data-warehouse-bulk>@csrf
            <label class="form-check warehouse-select-all"><input class="form-check-input" type="checkbox" data-warehouse-all><span class="form-check-label">Seleziona la pagina</span></label>
            <p class="warehouse-count" role="status" data-warehouse-count>Nessun pacco selezionato</p>
            <div class="warehouse-bulk-assign"><label class="visually-hidden" for="warehouse-rider">Rider di spedizione</label><select class="form-select" id="warehouse-rider" name="rider_id" required data-inline-label="Assegna a"><option value="">Scegli il Rider</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}">{{ $rider->name }}{{ $rider->slug === auth()->user()->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select>
            <button type="submit" class="btn btn-success logistics-action" data-warehouse-submit disabled><x-ui.icon name="check-lg" /> Assegna</button></div>
        </form>
        @endif
        <p class="data-caption"><span class="count-badge">{{ $orders->total() }}</span> {{ $orders->total() === 1 ? 'pacco' : 'pacchi' }}{{ $filtered ? ' con i filtri selezionati' : '' }}</p>
        <div class="warehouse-list">
            @forelse($orders as $order)
                @php
                    $open = $order->isOpen();
                    $waiting = $order->custody === \App\Custody::Warehouse;
                    $late = $waiting && $order->warehoused_at?->lt(now()->subHours(WarehouseBoard::LateAfterHours));
                    $return = $order->orderReturn;
                @endphp
                <article @class(['surface', 'warehouse-card', 'is-urgent' => $order->urgency === 'urgent', 'is-late' => $late]) data-workspace-row="{{ $order->slug }}">
                    <header>
                        @if($selectable && $open && $waiting)<label class="warehouse-check"><input class="form-check-input" type="checkbox" name="orders[{{ $order->slug }}]" value="{{ $order->version }}" form="warehouse-bulk" data-warehouse-order aria-label="Seleziona {{ $order->reference }}"></label>@endif
                        <span class="shipment-card-reference">{{ $order->reference }}</span>
                        <span class="warehouse-badges">
                            @if($order->urgency === 'urgent')<span class="status-pill tone-danger">Urgente</span>@endif
                            @if($late)<span class="status-pill tone-orange">In ritardo</span>@endif
                            @if($return)<x-ui.status-badge :tone="$return->state->tone()" :label="'Restituzione · '.$return->state->label()" />
                            @elseif($order->custody === \App\Custody::Rider)<span class="status-pill tone-danger">Da recuperare</span>
                            @elseif(! $waiting)<x-ui.status-badge :status="$order->status" />
                            @else<span @class(['status-pill', 'tone-green' => $order->delivery_rider_id, 'tone-neutral' => ! $order->delivery_rider_id])>{{ $order->delivery_rider_id ? 'Assegnato' : 'Da assegnare' }}</span>@endif
                        </span>
                    </header>
                    <div class="warehouse-card-main">
                        <div><span class="data-label">Cliente</span><strong>{{ $order->displayName() }}</strong></div>
                        <div><span class="data-label">Destinazione</span><strong>{{ $order->delivery_city ?: '—' }}</strong><span>{{ $order->delivery_postal_code }}@if($order->delivery_province) · {{ $order->delivery_province }}@endif</span></div>
                        <div><span class="data-label">Rider di ritiro</span><strong><x-orders.rider-name :rider="$order->pickupRider" /></strong><span>{{ $order->picked_up_at?->timezone('Europe/Rome')->format('d/m · H:i') }}</span></div>
                        @if($return)<div><span class="data-label">Chi lo restituisce</span><strong><x-orders.rider-name :rider="$return->rider" /></strong><span>{{ $return->causeLabel() }}</span></div>
                        @else<div><span class="data-label">Rider di spedizione</span><strong><x-orders.rider-name :rider="$order->deliveryRider" /></strong>@if($order->custody === \App\Custody::Rider)<span>In mano a {{ $order->custodyRider?->name }}{{ $order->custodyRider?->closed_at ? ' (account eliminato)' : '' }}</span>@endif</div>@endif
                        <div><span class="data-label">Depositato</span><strong>{{ $order->warehoused_at?->timezone('Europe/Rome')->format('d/m/Y · H:i') ?? '—' }}</strong>@if($waiting)<span class="warehouse-elapsed"><x-ui.icon name="clock-history" />{{ WarehouseBoard::elapsed($order->warehoused_at) }}</span>@endif</div>
                        @if($order->estimated_at)<div><span class="data-label">Consegna prevista</span><strong>{{ $order->estimated_at->timezone('Europe/Rome')->format('d/m/Y · H:i') }}</strong></div>@endif
                    </div>
                    <footer>
                        @if($open && ($waiting || $order->custody === \App\Custody::Rider))
                        <form method="post" action="{{ route('orders.assignment', $order) }}" class="warehouse-assign">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="role" value="delivery">
                            @if($order->dispatched_at)<input type="hidden" name="reason" value="Riassegnato dal Magazzino: pacco da recuperare">@endif
                            <label class="visually-hidden" for="assign-{{ $order->slug }}">Rider di spedizione per {{ $order->reference }}</label><select class="form-select" id="assign-{{ $order->slug }}" name="rider_id"><option value="">Da assegnare</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected($order->deliveryRider?->slug === $rider->slug)>{{ $rider->name }}{{ $rider->slug === auth()->user()->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select>
                            <x-ui.icon-button action="confirm" type="submit" :label="'Conferma Rider di spedizione per '.$order->reference" />
                        </form>
                        @elseif($return && $return->state !== \App\OrderReturnState::Completed)
                        <form method="post" action="{{ route('returns.update', $return) }}" class="warehouse-assign">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="assign">
                            <label class="visually-hidden" for="return-{{ $order->slug }}">Chi restituisce {{ $order->reference }}</label><select class="form-select" id="return-{{ $order->slug }}" name="rider_id" required><option value="">Chi lo restituisce?</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected($return->rider?->slug === $rider->slug)>{{ $rider->name }}{{ $rider->slug === auth()->user()->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select>
                            <x-ui.icon-button action="confirm" type="submit" :label="'Assegna la restituzione di '.$order->reference" />
                        </form>
                        @elseif($return)<span class="warehouse-return-cause">{{ $return->state->label() }}</span>@endif
                        <a class="btn btn-outline-secondary warehouse-open" href="{{ route('orders.show', $order) }}{{ $return ? '#order-return' : '' }}">Apri ordine <x-ui.icon name="arrow-up-right" /></a>
                    </footer>
                </article>
            @empty
                <x-ui.empty-scene :title="match($view) { 'returns' => 'Nessuna restituzione aperta', 'recover' => 'Nessun pacco da recuperare', default => 'Il magazzino è vuoto' }" tagline="Tutto in movimento." :message="$filtered ? 'Nessun risultato con i filtri selezionati.' : 'I pacchi depositati dai Rider compariranno qui.'" />
            @endforelse
        </div>
        {{ $orders->links('components.ui.pagination') }}
    @endif
    </div>
</div>
</x-app-layout>
