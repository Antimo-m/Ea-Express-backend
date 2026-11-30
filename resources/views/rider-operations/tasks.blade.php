@php
    use App\Support\RiderTasks;
    $taskTotal = collect($open)->sum(fn ($items) => $items->count());
    $collectForm = ! $admin && $open['collections']->where('custody', \App\Custody::Warehouse)->count() > 1;
@endphp
<section class="rider-tasks" aria-labelledby="rider-tasks-title" data-workspace-region="rider-tasks">
    <div class="rider-section-title"><h2 id="rider-tasks-title">Attività da completare</h2><span>Restano qui finché non le concludi, anche al cambio di giornata</span></div>
    @if($taskTotal === 0)<p class="rider-task-empty"><x-ui.icon name="check2-circle" /> {{ $taskPager->onFirstPage() ? 'Nessuna attività aperta.' : 'Nessuna attività aperta su questa pagina.' }}</p>@endif
    @foreach(RiderTasks::Sections as $key => [$label, $icon, $help])
        @continue($open[$key]->isEmpty())
        <section class="rider-task-section" aria-labelledby="rider-task-{{ $key }}" data-rider-tasks="{{ $key }}">
            <header><h3 id="rider-task-{{ $key }}"><x-ui.icon :name="$icon" />{{ $label }} <span class="rider-task-count">{{ $open[$key]->count() }}{{ $taskPager->hasPages() ? ' in questa pagina' : '' }}</span></h3><p>{{ $help }}</p></header>
            @if($key === 'collections' && $collectForm)
                <form method="post" action="{{ route('rider-operations.collect') }}" id="rider-collect" class="rider-collect-bar" data-collect-form data-confirm="Conferma la presa" data-confirm-name="i pacchi selezionati" data-confirm-description="Conferma solo se hai in mano tutti i pacchi selezionati: passano subito in transito.">@csrf<p class="small text-secondary mb-0">Hai più pacchi: spunta quelli che hai in mano.</p><button type="submit" class="btn btn-success logistics-action" data-collect-submit disabled><x-ui.icon name="box-seam" /> <span>Preso dal magazzino</span></button></form>
            @endif
            <div class="rider-task-list">
                @foreach($open[$key] as $item)
                    @php
                        $return = $key === 'returns' ? $item : null;
                        $order = $return ? $item->order : $item;
                        $masked = $order->recipientIsMasked();
                        $linkable = ! $return && $key !== 'transfers';
                        $fromWarehouse = $order->custody === \App\Custody::Warehouse;
                    @endphp
                    <article @class(['rider-task', 'is-urgent' => $order->urgency === 'urgent']) data-rider-task="{{ $order->slug }}">
                        <div class="rider-task-head">
                            @if($key === 'collections' && $collectForm && $fromWarehouse)<input class="form-check-input" type="checkbox" name="orders[{{ $order->slug }}]" value="{{ $order->version }}" form="rider-collect" data-collect-order aria-label="Ho in mano {{ $order->reference }}">@endif
                            <span class="shipment-card-reference">{{ $order->reference }}</span>
                            @if($return)<x-ui.status-badge :tone="$return->state->tone()" :label="$return->state->label()" />@elseif($order->urgency === 'urgent')<span class="status-pill tone-danger">Urgente</span>@else<x-ui.status-badge :status="$order->status" />@endif
                        </div>
                        <h4>{{ $order->displayName() }}</h4>
                        <dl>
                            @if(in_array($key, ['pickups', 'returns'], true))<div><dt>{{ $key === 'returns' ? 'Riporta a' : 'Ritira da' }}</dt><dd>{{ trim($order->pickup_address.' '.$order->pickup_street_number) }}, {{ trim($order->pickup_postal_code.' '.$order->pickup_city) }}</dd></div>@endif
                            @if($key === 'pickups')<div><dt>Quando</dt><dd>{{ $order->pickup_date->format('d/m/Y') }} · {{ substr($order->pickup_from, 0, 5) }}–{{ substr($order->pickup_to, 0, 5) }}</dd></div>@endif
                            @if($return && $order->custody === \App\Custody::Warehouse)<div><dt>Si trova in</dt><dd><x-orders.warehouse-badge /></dd></div>@endif
                            @if($return && $return->rider_id !== $rider->id)<div><dt>Da fare</dt><dd>Riporta il pacco in magazzino</dd></div>@endif
                            @if($key === 'collections')<div><dt>Prendi da</dt><dd>@if($fromWarehouse)<x-orders.warehouse-badge />@else{{ $order->custodyRider?->name }}@endif</dd></div>@endif
                            @if($key === 'transfers')<div><dt>Passa a</dt><dd><x-orders.rider-name :rider="$order->deliveryRider" /></dd></div>@endif
                            @if($masked && ! $return && $key !== 'transfers')<div><dt>Destinazione</dt><dd><x-orders.warehouse-badge /></dd></div>
                            @elseif(! $masked && $key !== 'transfers')<div><dt>Consegna</dt><dd>{{ $order->recipient_name }}<br>{{ trim($order->delivery_address.' '.$order->delivery_street_number) }}, {{ trim($order->delivery_postal_code.' '.$order->delivery_city) }}</dd></div>@endif
                            <div><dt>Colli</dt><dd>{{ $order->parcel_count }}@if($order->package_type === 'fragile') · FRAGILE @endif</dd></div>
                        </dl>
                        @unless($admin && ! $linkable)
                        <div class="rider-task-actions">
                            @if(! $admin && $key === 'collections')
                                <form method="post" action="{{ route('orders.collect', $order) }}">@csrf<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="stay" value="1"><button class="btn btn-success"><x-ui.icon name="box-seam" /> {{ $fromWarehouse ? 'Pacco preso dal magazzino' : 'Pacco preso in carico' }}</button></form>
                            @elseif(! $admin && $return && $return->rider_id === $rider->id)
                                @if($return->state === \App\OrderReturnState::Assigned)<form method="post" action="{{ route('returns.update', $return) }}">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="collect"><button class="btn btn-success"><x-ui.icon name="box-seam" /> Pacco preso</button></form>
                                @elseif($return->state === \App\OrderReturnState::Collected)<form method="post" action="{{ route('returns.update', $return) }}" data-confirm="Conferma restituzione" data-confirm-name="{{ $order->displayName() }}" data-confirm-description="Conferma solo se il pacco è stato riconsegnato al mittente.">@csrf @method('patch')<input type="hidden" name="version" value="{{ $return->version }}"><input type="hidden" name="action" value="complete"><button class="btn btn-success"><x-ui.icon name="check2-circle" /> Restituito al mittente</button></form>@endif
                            @endif
                            @if($linkable)<a class="btn btn-outline-secondary" href="{{ route('orders.show', ['order' => $order->slug]) }}">{{ $key === 'collections' ? 'Dettaglio' : 'Apri e aggiorna' }} <x-ui.icon name="arrow-up-right" /></a>@endif
                        </div>
                        @endunless
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach
    {{ $taskPager->links('components.ui.pagination') }}
</section>
