<x-app-layout title="Dettaglio ordine">
<div class="order-page" data-live-order="{{ $order->slug }}" data-order-version="{{ $order->version }}">
    @php
        $operationsReturn = preg_match('~^/rider-operations(?:/(?:[0-9a-f-]{36}|zone-orders))?(?:\\?|$)~', (string) request('return_to')) ? request('return_to') : null;
        $returnRoute = in_array($order->status->value, \App\OrderStatus::closed(), true) ? 'orders.history' : ($order->status === \App\OrderStatus::Received ? 'orders.incoming' : 'orders.in-progress');
    @endphp
    <nav class="page-back" aria-label="Navigazione pagina"><x-ui.icon-button action="back" :href="$operationsReturn ?: \App\Support\SectionReturn::resolve(request(), route($returnRoute))" label="Torna indietro" text /></nav>
    <header class="page-heading order-detail-heading">
        <div><span class="eyebrow text-break">Ordine · {{ $order->reference }}</span><h1>{{ $order->displayName() }}</h1><p class="order-detail-meta"><span><x-ui.icon name="shop" /> {{ $order->sender_type === 'private' ? 'Privato' : ($order->sender_type === 'online_shop' ? 'Shop online' : ($order->business_type ?: 'Attività commerciale')) }}</span><span><x-ui.icon name="signpost-split" /> {{ $order->pickup_city }} → @if($order->recipientIsMasked())<x-orders.warehouse-badge />@else{{ $order->delivery_city }}@endif</span><span><x-ui.icon name="box-seam" /> {{ $order->parcel_count }} {{ $order->parcel_count === 1 ? 'collo' : 'colli' }}</span></p></div>
        <div class="row-actions"><span class="order-detail-status"><x-ui.status-badge :status="$order->status" />@if($order->receipt_voided_at)<span class="status-pill tone-danger">Incasso stornato</span>@endif</span>@if($order->acceptsMessages() || $order->messages_exists)<x-ui.icon-button action="message" :href="route('messages.show', $order)" label="Apri messaggi del cliente" />@endif @unless($order->recipientIsMasked())<x-ui.icon-button action="print" data-label-availability :aria-disabled="$order->parcel_count > 0 && $order->staffCanPrintLabel() ? 'false' : 'true'" :data-label-message="$order->staffCanPrintLabel() ? null : 'L’etichetta sarà disponibile dopo l’accettazione dell’ordine.'" href="{{ route('labels.index', ['ids' => [$order->slug]]) }}" label="Stampa etichetta" target="_blank" rel="noopener" />@endunless</div>
    </header>
    <x-orders.progress :progress="$progress" :from="$order->pickup_city" :to="$order->recipientIsMasked() ? 'Magazzino' : $order->delivery_city" />
    <div class="order-workflow">
        @if($order->usesLogistics() && ($order->isOpen() || $order->status === \App\OrderStatus::Received) && (auth()->user()->can('update', $order) || auth()->user()->can('collect', $order)))
            <x-orders.workflow-logistics :order="$order" :transitions="$transitions" :riders="$riders" />
        @elsecan('update', $order)
            @if(count($transitions) && ($order->status !== \App\OrderStatus::Rejected || $order->recoverable()))
                <x-orders.workflow :order="$order" :transitions="$transitions" :riders="$riders" />
            @elseif($order->status === \App\OrderStatus::Rejected)
                <section class="surface order-complete"><x-ui.status-badge :status="$order->status" /><h2>Richiesta rifiutata</h2><p>La finestra di un’ora per recuperarla è scaduta.</p></section>
            @else
                <section class="surface order-complete"><x-ui.status-badge :status="$order->status" /><h2>{{ $orderReturn && $orderReturn->state !== \App\OrderReturnState::Completed ? 'Pacco da restituire al mittente' : 'Operatività conclusa' }}</h2><p>@if($orderReturn && $orderReturn->state !== \App\OrderReturnState::Completed)L’ordine è annullato, ma il pacco resta tracciato. <a href="#order-return">Gestisci la restituzione</a>.@else{{ $order->receipt_voided_at ? 'La consegna resta nello storico. L’incasso è stornato e si gestisce nel Bilancio.' : 'Non sono richieste altre operazioni su questa spedizione.' }}@endif</p></section>
            @endif
        @else
            <section class="surface order-complete"><x-ui.status-badge :status="$order->status" /><h2>Riepilogo spedizione</h2><p>Consulta il percorso e i passaggi registrati.</p></section>
        @endif
    </div>
    <nav class="order-section-nav" aria-label="Sezioni dell’ordine"><a href="#order-route">Percorso e contatti</a><a href="#order-information">Dati spedizione</a>@if(auth()->user()->role === \App\UserRole::Admin)<a href="#order-pricing">Tariffa e Rider</a>@endif<a href="#order-events">Cronologia</a></nav>
    <div class="order-detail-layout">
        <div class="order-data-stack">
            <section class="surface order-route-sheet" id="order-route" aria-labelledby="order-route-title">
                <header class="section-heading"><div><span class="eyebrow">PERCORSO E CONTATTI</span><h2 id="order-route-title">{{ $order->recipientIsMasked() ? 'Dal mittente al magazzino' : 'Dal mittente al destinatario' }}</h2></div><span class="order-route-count"><x-ui.icon name="box-seam" /> {{ $order->parcel_count }} {{ $order->parcel_count === 1 ? 'collo' : 'colli' }}</span></header>
                <ol class="order-route-stops">
                    <li class="order-route-stop order-route-stop--pickup">
                        <span class="order-stop-marker" aria-hidden="true"><x-ui.icon name="box-arrow-up" /></span>
                        <div class="order-stop-body">
                            <span class="order-stop-role">Mittente · Ritiro</span>
                            <h3 class="order-stop-name">{{ $order->displayName() }}</h3>
                            <address class="order-stop-address"><strong>{{ $order->pickup_address }} {{ $order->pickup_street_number }}</strong><span>{{ $order->pickup_postal_code }} {{ $order->pickup_city }}</span></address>
                            <dl class="order-stop-facts">
                                <div><dt>Ritiro</dt><dd>{{ $order->pickup_date->format('d/m/Y') }} · {{ substr($order->pickup_from, 0, 5) }}–{{ substr($order->pickup_to, 0, 5) }}</dd></div>
                                <div><dt>Contatto mittente</dt><dd>{{ $order->contact_email ?: 'Non indicato' }}</dd></div>
                            </dl>
                            @if($order->business_description)<p class="register-note">{{ $order->business_description }}</p>@endif
                        </div>
                    </li>
                    @if($order->recipientIsMasked())
                    <li class="order-route-stop order-route-stop--delivery">
                        <span class="order-stop-marker" aria-hidden="true"><x-ui.icon name="house-door-fill" /></span>
                        <div class="order-stop-body"><span class="order-stop-role">Destinazione</span><x-orders.warehouse-badge class="warehouse-badge--large" /><p class="small text-secondary mb-0">Il tuo compito termina con il deposito in magazzino.</p></div>
                    </li>
                    @else
                    <li class="order-route-stop order-route-stop--delivery">
                        <span class="order-stop-marker" aria-hidden="true"><x-ui.icon name="geo-alt-fill" /></span>
                        <div class="order-stop-body">
                            <span class="order-stop-role">Destinatario · Consegna</span>
                            <x-orders.recipient-name class="order-stop-name" tag="h3" :name="$order->recipient_name" :risk="$recipientRisk" />
                            <address class="order-stop-address"><strong>{{ $order->delivery_address }} {{ $order->delivery_street_number }}</strong><span>{{ $order->delivery_postal_code }} {{ $order->delivery_city }}</span>@if($order->delivery_province || $order->delivery_region)<small>{{ collect([$order->delivery_province, $order->delivery_region])->filter()->unique()->implode(' · ') }}</small>@endif</address>
                            <dl class="order-stop-facts">
                                <div><dt>Telefono destinatario</dt><dd>@if($order->recipient_phone)<a href="tel:{{ preg_replace('/[^+\d]/', '', $order->recipient_phone) }}">{{ $order->recipient_phone }}</a>@else Non indicato @endif</dd></div>
                                <div><dt>Preferenza oraria</dt><dd>{{ $order->delivery_window ?: 'Nessuna preferenza' }}</dd></div>
                                <div><dt>Orario previsto</dt><dd>{{ $order->estimated_at?->timezone('Europe/Rome')->format('d/m/Y H:i') ?: 'Non disponibile' }}</dd></div>
                            </dl>
                        </div>
                    </li>
                    @endif
                </ol>
                @if($order->customer_notes)<div class="operational-note"><strong>Istruzioni del cliente</strong><p>{{ $order->customer_notes }}</p></div>@endif
            </section>
            <section class="surface order-information" id="order-information" aria-labelledby="order-information-title">
                <header class="section-heading"><div><span class="eyebrow">LA SPEDIZIONE</span><h2 id="order-information-title">Dati e contenuto</h2></div>@if($order->shipping_type === 'external' && !in_array($order->status->value, \App\OrderStatus::closed(), true))@can('update', $order)<x-ui.action-dialog :id="'carrier-data-'.$order->slug" title="Dati del vettore (facoltativi)"><x-orders.carrier :order="$order" /></x-ui.action-dialog>@endcan @endif</header>
                <dl class="operation-facts order-fact-tiles">
                    <div><dt><x-ui.icon name="signpost-split" />Servizio</dt><dd>{{ $order->shipping_type === 'external' ? 'Fuori regione' : 'Regionale' }}</dd></div>
                    <div><dt><x-ui.icon name="box2-heart" />Contenuto</dt><dd>{{ \App\Support\OrderContent::label($order->category, $order->content_description) }}</dd></div>
                    <div @class(['is-alert' => $order->package_type === 'fragile'])><dt><x-ui.icon :name="$order->package_type === 'fragile' ? 'exclamation-triangle' : 'box-seam'" />Tipo pacco</dt><dd>{{ $order->package_type === 'fragile' ? 'FRAGILE' : ($order->package_type === 'other' ? $order->package_description : 'Pacco standard') }}</dd></div>
                    <div @class(['is-alert' => $order->urgency === 'urgent'])><dt><x-ui.icon name="lightning-charge" />Priorità</dt><dd>{{ $order->urgency === 'urgent' ? 'Urgente' : 'Standard' }}</dd></div>
                    <div><dt><x-ui.icon name="tag" />Tariffa prevista</dt><dd>{{ \App\Support\Money::format($order->price_cents) }}</dd></div>
                    <div><dt><x-ui.icon name="shield-check" />Valore merce dichiarato</dt><dd>{{ $order->parcel_value_cents === null ? 'Non dichiarato' : \App\Support\Money::format($order->parcel_value_cents) }}</dd></div>
                    @if($charge = $order->recipientCharge())
                    <div @class(['is-alert' => $order->awaitsCodConfirmation()])><dt><x-ui.icon name="bag-check" />Pagamento merce</dt><dd>{{ $order->goods_payment->label() }}@if($charge['goods_payment'] === 'cod')<small>{{ $charge['cod_confirmed'] ? 'Importo confermato' : 'Da confermare all’accettazione' }}</small>@endif</dd></div>
                    <div><dt><x-ui.icon name="truck" />Spedizione pagata da</dt><dd>{{ $order->shipping_payer->label() }}</dd></div>
                    <div class="is-money"><dt><x-ui.icon name="cash-stack" />Da riscuotere alla consegna</dt><dd>{{ $charge['goods_payment'] === 'prepaid' ? 'Già pagato' : ($charge['total_cents'] === null ? 'Da confermare' : \App\Support\Money::format($charge['total_cents'])) }}</dd></div>
                    @endif
                    @if($order->usesLogistics())
                    <div><dt><x-ui.icon name="box-arrow-up" />Rider di ritiro</dt><dd><x-orders.rider-name :rider="$order->pickupRider" /></dd></div>
                    <div><dt><x-ui.icon name="bicycle" />Rider di spedizione</dt><dd><x-orders.rider-name :rider="$order->deliveryRider" /></dd></div>
                    @else
                    <div><dt><x-ui.icon name="bicycle" />Rider</dt><dd>{{ $order->rider?->name ?: 'Da assegnare' }}</dd></div>
                    @endif
                    @if(auth()->user()->role === \App\UserRole::Admin)
                    @php
                        // Da registrare: residuo della tariffa ancora da incassare più, per il pagamento alla consegna, la merce non ancora riscossa.
                        $goodsDue = $goodsPosition && $goodsPosition['collected_cents'] === 0 && in_array($goodsPosition['state'], ['awaiting_pickup', 'awaiting_delivery', 'awaiting_registration', 'advance_open'], true) ? $goodsPosition['goods_cents'] : 0;
                        $tariffDue = $receipt['state'] === 'unrecorded' ? (int) $receipt['remaining_cents'] : 0;
                        $format = fn (?int $cents) => \App\Support\Money::format($cents);
                        $tileNote = match (true) {
                            $goodsDue > 0 => 'Spedizione '.$format($tariffDue).' + merce '.$format($goodsDue).' dal destinatario',
                            $tariffDue > 0 => $order->shipping_payer === \App\ShippingPayer::Store ? 'Tariffa dovuta dal mittente' : 'Tariffa di spedizione',
                            $receipt['state'] === 'partial' => 'Residuo: '.$format($receipt['remaining_cents']),
                            $goodsPosition && $goodsPosition['collected_cents'] > 0 => 'Tariffa registrata · merce riscossa '.$format($goodsPosition['collected_cents']).', non è un ricavo',
                            default => null,
                        };
                    @endphp
                    <div class="is-money" data-receipt-tile="{{ $tariffDue + $goodsDue > 0 ? 'due' : $receipt['state'] }}"><dt><x-ui.icon name="cash-coin" />{{ $tariffDue + $goodsDue > 0 ? 'Incasso da registrare' : $receipt['label'] }}</dt><dd>{{ $format($tariffDue + $goodsDue > 0 ? $tariffDue + $goodsDue : $receipt['amount_cents']) }}@if($tileNote)<small>{{ $tileNote }}</small>@endif</dd></div>
                    @endif
                </dl>
                @if($order->packages)<details class="order-package-details"><summary>Peso e dimensioni · {{ count($order->packages) }} {{ count($order->packages) === 1 ? 'pacco' : 'pacchi' }}</summary><div class="package-summary">@foreach($order->packages as $package)<p><strong>Pacco {{ $loop->iteration }}</strong> · {{ $package['weight_kg'] }} kg · {{ $package['length_cm'] }} × {{ $package['width_cm'] }} × {{ $package['height_cm'] }} cm</p>@endforeach</div></details>@endif
                @if($order->notes)<div class="operational-note internal"><strong>Note interne · solo operatori</strong><p>{{ $order->notes }}</p></div>@endif
            </section>
            @if($goodsPosition)<x-orders.goods-panel :order="$order" :position="$goodsPosition" />@endif
        </div>
        <aside class="order-support" aria-label="Tariffa e strumenti operativi">
            @if(auth()->user()->role === \App\UserRole::Admin)
                <div id="order-pricing" data-workspace-region="order-pricing"><x-orders.price :order="$order" /></div>
                @if($order->usesLogistics())
                    @if($order->status !== \App\OrderStatus::Received)<x-orders.logistics-assignment :order="$order" :riders="$riders" />@endif
                    @if($orderReturn)<x-orders.return-card :order="$order" :return="$orderReturn" :riders="$riders" />@endif
                @elseif(!in_array($order->status->value, [...\App\OrderStatus::closed(), 'received'], true))
                    <section class="surface rider-assignment-card" aria-labelledby="rider-assignment-title">
                        <header class="section-heading"><h2 id="rider-assignment-title">Assegnazione Rider</h2></header>
                        <p class="rider-assignment-current"><span class="data-label">Rider attuale</span><strong>{{ $order->rider?->name ?: 'Da assegnare' }}</strong></p>
                        @if($order->riderReassignable())
                            <form id="rider-assignment-{{ $order->slug }}" data-order-action method="post" action="{{ route('orders.rider', $order) }}" class="rider-assignment-controls rider-assignment-compact">
                                @csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}">
                                <div><label class="form-label" for="reassign-rider">Cambia Rider</label><select class="form-select" id="reassign-rider" name="rider_id" required><option value="">Seleziona un Rider</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected($order->rider?->slug === $rider->slug)>{{ $rider->name }}{{ $rider->slug === auth()->user()->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select></div><x-ui.icon-button action="confirm" type="submit" label="Conferma Rider" />
                            </form>
                            <p class="small text-secondary mb-0">Puoi cambiare il Rider fino alla fase «Rider in arrivo».</p>
                        @else
                            <p class="rider-assignment-locked" role="note"><x-ui.icon name="lock" /><span>{{ \App\Models\Order::RiderLockedMessage }}</span></p>
                        @endif
                    </section>
                @endif
            @endif
        </aside>
    </div>
    <section class="surface order-event-history" id="order-events"><header class="section-heading"><div><span class="eyebrow">PASSAGGI REGISTRATI</span><h2>Cronologia ordine <span class="count-pill">{{ $events->total() }}</span></h2></div></header><x-orders.timeline :events="$events" /></section>
    @if(auth()->user()->role === \App\UserRole::Admin && $order->usesLogistics() && $logisticsEvents->isNotEmpty())<x-orders.logistics-history :events="$logisticsEvents" />@endif
</div>
</x-app-layout>
