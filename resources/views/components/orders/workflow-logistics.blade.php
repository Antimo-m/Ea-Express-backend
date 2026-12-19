@props(['order', 'transitions', 'riders' => collect()])
@php
    use App\Custody;
    use App\OrderStatus;
    $user = auth()->user();
    $admin = $user->role === \App\UserRole::Admin;
    $can = $user->can('update', $order);
    $exceptions = [OrderStatus::Rejected, OrderStatus::Cancelled, OrderStatus::DeliveryIssue, OrderStatus::DeliveryAttempted];
    $primary = $can ? collect($transitions)->first(fn ($status) => ! in_array($status, $exceptions, true)) : null;
    $accepting = $primary === OrderStatus::Accepted;
    $needsPriceAgreement = $accepting && $order->pricing_version === 1 && ($order->price_state === 'awaiting_customer' || ($order->price_cents === null && $order->quoted_price_cents === null));
    if ($needsPriceAgreement) { $primary = null; }
    $collectable = $order->awaitingCollection() && $user->can('collect', $order);
    $depositable = $can && $order->depositable() && ($admin || $order->custody_rider_id === $user->id);
    $returning = $depositable && $order->dispatched_at !== null;
    $fork = $depositable && ! $returning && $primary === OrderStatus::InTransit;
    $onBehalf = $admin && $order->delivery_rider_id !== $user->id;
    $holder = $order->custodyRider;
    $recover = $admin && $order->isOpen() && $order->custody === Custody::Rider && $order->rider_id === null;
    $labels = ['rider_arriving' => 'In movimento verso il pacco', 'picked_up' => 'Pacco ritirato', 'in_transit' => 'Pacco in transito', 'out_for_delivery' => 'Pacco in consegna', 'delivered' => 'Pacco consegnato'];
    $icons = ['rider_arriving' => 'bicycle', 'picked_up' => 'box-seam', 'in_transit' => 'truck', 'out_for_delivery' => 'geo-alt', 'delivered' => 'check2-all'];
    $problems = $can ? collect([OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue, OrderStatus::Cancelled])->filter(fn ($status) => in_array($status, $transitions, true))->values() : collect();
    $title = match (true) {
        $needsPriceAgreement => 'Concorda la tariffa',
        $accepting => 'Accetta ordine',
        $fork => 'Dove va il pacco?',
        $collectable && $order->custody === Custody::Warehouse => $onBehalf ? 'In attesa del Rider di spedizione' : 'Pacco preso dal magazzino',
        $collectable => $onBehalf ? 'In attesa del passaggio del pacco' : 'Pacco preso in carico',
        $recover => 'Pacco da recuperare',
        $order->custody === Custody::Warehouse && $order->isOpen() => 'Pacco in magazzino',
        $depositable && ! $returning && ! $primary => 'Porta il pacco in magazzino',
        $primary !== null => $labels[$primary->value] ?? $primary->actionLabel(),
        default => 'Gestisci l’imprevisto',
    };
    $icon = match (true) {
        $needsPriceAgreement => 'cash-coin',
        $accepting => 'clipboard-check',
        $fork => 'signpost-split',
        $collectable => $onBehalf ? 'hourglass-split' : 'box-seam',
        $recover => 'exclamation-triangle',
        $order->custody === Custody::Warehouse && $order->isOpen(), $depositable && ! $returning && ! $primary => 'house-door',
        $primary !== null => $icons[$primary->value] ?? 'check-lg',
        default => 'tools',
    };
    $sender = 'Da '.$order->displayName().' · '.$order->pickup_city;
    $recipient = $order->recipientIsMasked() ? null : 'A '.$order->recipient_name.' · '.$order->delivery_city;
    $details = ['rider_arriving' => $sender, 'picked_up' => $sender, 'in_transit' => $recipient, 'out_for_delivery' => $recipient, 'delivered' => $recipient];
    $canReturn = $returning || ($recover && $order->depositable());
    // Merce da pagare alla consegna: al ritiro chi ritira dichiara se l'ha pagata al negozio (e con quale denaro) o se è in contrassegno.
    $goodsChoice = $primary === OrderStatus::PickedUp && $order->needsGoodsPickupMode();
    $pickupRiderId = $order->pickup_rider_id ?? $order->rider_id;
    $fund = $goodsChoice && $pickupRiderId ? app(\App\Support\GoodsPositions::class)->rider($pickupRiderId)['company'] : 0;
    if ($charge = $order->recipientCharge()) {
        $details['delivered'] = $charge['goods_payment'] === 'prepaid' ? 'Già pagato: non riscuotere denaro' : 'Riscuoti '.($charge['total_cents'] === null ? 'l’importo indicato' : \App\Support\Money::format($charge['total_cents'])).' prima di consegnare';
    }
@endphp
<section class="surface workflow-panel logistics-workflow" id="next-action">
    <header class="logistics-workflow-heading"><span class="logistics-workflow-icon" aria-hidden="true"><x-ui.icon :name="$icon" /></span><div><span class="eyebrow">IL PROSSIMO PASSO</span><h2>{{ $title }}</h2></div></header>
    <x-orders.workflow-facts :order="$order" />

    @if($needsPriceAgreement)<p class="workflow-prerequisite">La richiesta attende una tariffa concordata. <a href="#order-pricing">Verifica la tariffa</a> prima di accettare l’ordine.</p>@endif
    @if($recover && $holder)
        <p class="logistics-notice is-danger" role="alert"><x-ui.icon name="exclamation-triangle" /><span>Ultima custodia registrata: <strong>{{ $holder->name }}</strong>{{ $holder->closed_at ? ' (account eliminato)' : '' }}. {{ $order->delivery_rider_id ? 'La spedizione riprende quando '.$order->deliveryRider?->name.' conferma di avere il pacco.' : 'Recupera il pacco e assegna il Rider di spedizione, oppure registra il rientro in magazzino.' }}</span></p>
    @elseif($admin && $order->custody === Custody::Warehouse && $order->isOpen() && ! $order->delivery_rider_id)
        <p class="logistics-notice"><x-ui.icon name="hourglass-split" /><span>In attesa del Rider di spedizione. <a href="#rider-assignment">Assegnalo</a> per far ripartire il pacco.</span></p>
    @elseif($can && ! $admin && $depositable && ! $returning && ! $fork)
        <p class="logistics-hint"><x-ui.icon name="info-circle" /><span>Il tuo compito termina con il deposito: conferma solo quando il pacco è fisicamente in magazzino.</span></p>
    @elseif($fork)
        <p class="logistics-hint"><x-ui.icon name="info-circle" /><span>Scegli come prosegue: lascia il pacco in magazzino oppure parti subito per la consegna.</span></p>
    @elseif($collectable && ! $onBehalf)
        <p class="logistics-hint"><x-ui.icon name="info-circle" /><span>{{ $order->custody === Custody::Warehouse ? 'Conferma quando hai il pacco in mano: la spedizione passa subito in transito.' : 'Conferma quando '.($holder?->name ?? 'il Rider precedente').' ti ha consegnato il pacco: prosegui da dove era arrivata la spedizione.' }}</span></p>
    @elseif($primary && ! $accepting)
        <p class="logistics-hint"><x-ui.icon name="info-circle" /><span>Conferma il passaggio solo dopo aver effettuato l’operazione.</span></p>
    @endif

    @if($accepting && ! $needsPriceAgreement)
        <form data-order-action data-logistics-accept method="post" action="{{ route('orders.update', $order) }}" class="form-stack logistics-accept">
            @csrf @method('patch')
            <input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="status" value="accepted">
            @if($order->pricing_version !== 1)<x-ui.field name="price" label="Costo spedizione (€)" inputmode="decimal" :value="old('price')" placeholder="8,50" help="Compenso per il servizio, distinto dal valore della merce." required />@endif
            <div class="logistics-accept-riders">
                <div><label class="form-label" for="accept-pickup-rider">Rider di ritiro<span class="required-marker" aria-hidden="true"> *</span></label><select id="accept-pickup-rider" name="pickup_rider_id" class="form-select" required data-pickup-rider><option value="">Da assegnare</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected(old('pickup_rider_id') === $rider->slug)>{{ $rider->name }}{{ $rider->slug === $user->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select></div>
                <div data-delivery-rider><label class="form-label" for="accept-delivery-rider">Rider di spedizione <small>facoltativo</small></label><select id="accept-delivery-rider" name="delivery_rider_id" class="form-select"><option value="">Da assegnare</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected(old('delivery_rider_id') === $rider->slug)>{{ $rider->name }}{{ $rider->slug === $user->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select></div>
            </div>
            <label class="form-check logistics-same-rider"><input class="form-check-input" type="checkbox" name="same_rider" value="1" data-same-rider @checked(old('same_rider'))><span class="form-check-label">Utilizza lo stesso rider per ritiro e spedizione</span></label>
            @if($order->awaitsCodConfirmation())
            <div class="logistics-notice logistics-cod-confirmation" role="group" aria-label="Contrassegno da confermare">
                <x-ui.icon name="cash-coin" />
                <div><p>Il mittente chiede di riscuotere alla consegna <strong>{{ \App\Support\Money::format($order->recipientCharge()['total_cents'] ?? $order->cod_amount_cents) }}</strong>: merce {{ \App\Support\Money::format($order->cod_amount_cents) }} più spedizione.</p>
                <label class="form-check"><input class="form-check-input" type="checkbox" name="cod_confirmation" value="{{ $order->cod_amount_cents }}" required><span class="form-check-label">Confermo l’importo da riscuotere per la merce</span></label></div>
            </div>
            @endif
            @if($riders->isEmpty())<p class="text-danger">Crea o riattiva un Rider prima di accettare l’ordine.</p>@endif
            <div class="logistics-actions"><x-orders.workflow-button icon="check-lg" label="Accetta ordine" /></div>
        </form>
    @elseif($fork)
        <div class="logistics-fork">
            <form data-order-action method="post" action="{{ route('orders.deposit', $order) }}">@csrf<input type="hidden" name="version" value="{{ $order->version }}"><x-orders.workflow-button icon="house-door" label="Pacco in magazzino" detail="Lo deposito: ripartirà più tardi" tone="warehouse" /></form>
            <form data-order-action method="post" action="{{ route('orders.update', $order) }}">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="status" value="in_transit"><x-orders.workflow-button icon="truck" label="Pacco in transito" detail="Parto subito per la consegna" /></form>
        </div>
    @elseif($collectable)
        <form data-order-action method="post" action="{{ route('orders.collect', $order) }}" class="logistics-actions" @if($onBehalf) data-confirm-description="Conferma solo se {{ $order->deliveryRider?->name }} ha già il pacco in mano: risulterà in sua custodia." @endif>@csrf<input type="hidden" name="version" value="{{ $order->version }}">
            @if($onBehalf)<x-orders.workflow-button icon="person-check" :label="'Registra per conto di '.$order->deliveryRider?->name" :detail="$order->custody === Custody::Warehouse ? 'Ha preso il pacco dal magazzino' : 'Ha ricevuto il pacco'" tone="neutral" data-confirm="Registra la presa in carico" :data-confirm-name="$order->deliveryRider?->name" />
            @else<x-orders.workflow-button icon="box-seam" :label="$order->custody === Custody::Warehouse ? 'Pacco preso dal magazzino' : 'Pacco preso in carico'" :detail="$recipient" />@endif
        </form>
    @elseif($depositable && ! $returning && ! $primary)
        <form data-order-action method="post" action="{{ route('orders.deposit', $order) }}" class="logistics-actions">@csrf<input type="hidden" name="version" value="{{ $order->version }}"><x-orders.workflow-button icon="house-door" label="Pacco in magazzino" :detail="$admin ? 'Il pacco è arrivato in magazzino' : 'L’ho depositato in magazzino'" /></form>
    @elseif($primary === OrderStatus::Rescheduled)
        <form data-order-action method="post" action="{{ route('orders.update', $order) }}" class="form-stack">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="status" value="rescheduled">
            <x-ui.field name="estimated_at" label="Nuova previsione" type="datetime-local" :value="old('estimated_at')" required />
            <x-ui.field name="note" label="Motivo della riprogrammazione" :value="old('note')" required maxlength="2000" />
            <div class="logistics-actions"><x-orders.workflow-button icon="calendar2-week" label="Riprogramma" :detail="$recipient" /></div>
        </form>
    @elseif($primary && $goodsChoice)
        <form data-order-action method="post" action="{{ route('orders.update', $order) }}" class="form-stack goods-pickup-form">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="status" value="{{ $primary->value }}">
            <fieldset class="goods-pickup-choice">
                <legend>La merce vale <strong>{{ \App\Support\Money::format($order->cod_amount_cents) }}</strong> e non è ancora pagata. Come la prendi?<span class="required-marker" aria-hidden="true"> *</span></legend>
                <div class="goods-pickup-group">
                    <p class="goods-pickup-title"><x-ui.icon name="cash-coin" /> Ho pagato la merce al negozio</p>
                    <label class="goods-pickup-option"><input type="radio" name="goods_pickup" value="advance_personal" required> <span>Con denaro mio<small>EA-Express ti rimborsa l’anticipo</small></span></label>
                    <label @class(['goods-pickup-option', 'is-disabled' => $fund < $order->cod_amount_cents])><input type="radio" name="goods_pickup" value="advance_company" required @disabled($fund < $order->cod_amount_cents)> <span>Con il fondo aziendale<small>Disponibili {{ \App\Support\Money::format($fund) }}{{ $fund < $order->cod_amount_cents ? ': non bastano' : '' }}</small></span></label>
                </div>
                <label class="goods-pickup-option goods-pickup-consignment"><input type="radio" name="goods_pickup" value="consignment" required> <span><strong>Ritiro in contrassegno</strong><small>Non ho pagato: il negozio riceverà il denaro dopo la consegna</small></span></label>
            </fieldset>
            <div class="logistics-actions"><x-orders.workflow-button :icon="$icons[$primary->value]" :label="$labels[$primary->value]" :detail="$details[$primary->value] ?? null" /></div>
        </form>
    @elseif($primary)
        <form data-order-action method="post" action="{{ route('orders.update', $order) }}" class="logistics-actions">@csrf @method('patch')<input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="status" value="{{ $primary->value }}"><x-orders.workflow-button :icon="$icons[$primary->value] ?? 'check-lg'" :label="$labels[$primary->value] ?? $primary->actionLabel()" :detail="$details[$primary->value] ?? null" /></form>
    @endif

    @if($can && in_array(OrderStatus::Rejected, $transitions, true))
        <footer class="workflow-secondary-actions"><span>Interrompi la richiesta</span><div class="row-actions"><x-orders.transition-action :order="$order" :status="OrderStatus::Rejected" /></div></footer>
    @endif
    @if($canReturn || $problems->isNotEmpty())
    <div class="logistics-secondary">
        @if($canReturn)
        <details class="logistics-return-form" id="return-to-warehouse-{{ $order->slug }}"><summary><x-ui.icon name="house-down" /> {{ $recover ? 'Registra il rientro in magazzino' : 'Riporta il pacco in magazzino' }}</summary>
            <form data-order-action method="post" action="{{ route('orders.deposit', $order) }}" class="form-stack">@csrf<input type="hidden" name="version" value="{{ $order->version }}">
                <x-ui.field name="reason" :id="'deposit-reason-'.$order->slug" label="Motivo del rientro" maxlength="500" :required="$returning" />
                <div class="logistics-actions"><button type="submit" class="btn logistics-action logistics-action--warehouse"><x-ui.icon name="house-door" /> Conferma rientro in magazzino</button></div>
            </form>
        </details>
        @endif
        <x-orders.problem-report :order="$order" :problems="$problems" />
    </div>
    @endif
</section>
