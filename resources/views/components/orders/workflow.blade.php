@props(['order', 'transitions', 'riders' => collect()])
@php
    $exceptions = [\App\OrderStatus::Rejected, \App\OrderStatus::Cancelled, \App\OrderStatus::DeliveryIssue, \App\OrderStatus::DeliveryAttempted];
    $primary = collect($transitions)->first(fn ($status) => !in_array($status, $exceptions));
    $alternatives = collect($transitions)->reject(fn ($status) => $status === $primary);
    $needsPriceAgreement = $primary === \App\OrderStatus::Accepted && $order->pricing_version === 1 && ($order->price_state === 'awaiting_customer' || ($order->price_cents === null && $order->quoted_price_cents === null));
    if ($needsPriceAgreement) { $primary = null; }
    $formId = 'primary-transition-'.$order->slug;
    $problems = collect([\App\OrderStatus::DeliveryAttempted, \App\OrderStatus::DeliveryIssue, \App\OrderStatus::Cancelled])->filter(fn ($status) => $alternatives->contains($status))->values();
    $others = $alternatives->reject(fn ($status) => in_array($status, [...$exceptions, \App\OrderStatus::Accepted], true))->values();
@endphp
<section class="surface workflow-panel" id="next-action">
    <header class="card-heading">
        <div><span class="eyebrow">IL PROSSIMO PASSO</span><h2 class="h5 mb-0">{{ $primary ? $primary->actionLabel() : ($needsPriceAgreement ? 'Concorda la tariffa' : 'Gestisci l’imprevisto') }}</h2></div>
        <div class="card-actions workflow-primary-actions">
            @if($primary && $primary !== \App\OrderStatus::Accepted)<x-ui.icon-button type="submit" :form="$formId" action="confirm" :label="$primary->actionLabel()" text />@endif
        </div>
    </header>
    <x-orders.workflow-facts :order="$order">
        @if($primary)<div><dt><span class="workflow-fact-icon" aria-hidden="true"><x-ui.icon name="arrow-right-circle" /></span>Passaggio previsto</dt><dd><strong>{{ $primary->label() }}</strong></dd></div>@endif
        <div class="is-origin"><dt><span class="workflow-fact-icon" aria-hidden="true"><x-ui.icon name="bicycle" /></span>Rider</dt><dd><strong>{{ $order->rider?->name ?: 'Da assegnare' }}</strong></dd></div>
    </x-orders.workflow-facts>
    <p class="small text-secondary">{{ $order->status === \App\OrderStatus::Received ? 'Controlla percorso e orari, verifica la tariffa e accetta l’ordine.' : 'Conferma il passaggio solo dopo aver effettuato l’operazione.' }}</p>
    @if($needsPriceAgreement)<p class="workflow-prerequisite">La richiesta attende una tariffa concordata. <a href="#order-pricing">Verifica la tariffa</a> prima di accettare l’ordine.</p>@endif
    @if($primary)
        <form id="{{ $formId }}" data-order-action method="post" action="{{ route('orders.update', $order) }}" class="form-stack">
            @csrf @method('patch')
            <input type="hidden" name="version" value="{{ $order->version }}">
            <input type="hidden" name="status" value="{{ $primary->value }}">
            @if($primary === \App\OrderStatus::Accepted)
                @if($order->pricing_version !== 1)<x-ui.field name="price" label="Costo spedizione (€)" inputmode="decimal" :value="old('price')" placeholder="8,50" help="Compenso per il servizio, distinto dal valore della merce." required />@endif
                <div class="rider-assignment-controls"><div><label class="form-label" for="assigned-rider">Rider da assegnare</label><select id="assigned-rider" data-inline-label="Rider" name="rider_id" class="form-select" required><option value="">Seleziona un Rider</option>@foreach($riders as $rider)<option value="{{ $rider->slug }}" @selected(old('rider_id') == $rider->slug)>{{ $rider->name }}{{ $rider->slug === auth()->user()->slug ? ' · Tu (Admin)' : '' }}</option>@endforeach</select></div><x-ui.icon-button action="confirm" type="submit" label="Accetta ordine" /></div>
                @if($riders->isEmpty())<p class="text-danger">Crea o riattiva un Rider prima di accettare l’ordine.</p>@endif
            @endif
            @if($primary === \App\OrderStatus::Rescheduled)
                <x-ui.field name="estimated_at" label="Nuova previsione" type="datetime-local" :value="old('estimated_at')" required />
                <x-ui.field name="note" label="Motivo della riprogrammazione" :value="old('note')" required maxlength="2000" />
            @endif
        </form>

    @endif
    @if($alternatives->contains(\App\OrderStatus::Rejected))
        <footer class="workflow-secondary-actions"><span>Interrompi la richiesta</span><div class="row-actions">
            <x-orders.transition-action :order="$order" :status="\App\OrderStatus::Rejected" />
        </div></footer>
    @endif
    <x-orders.problem-report :order="$order" :problems="$problems" />
</section>
    @if($others->isNotEmpty())
        <details class="workflow-alternatives"><summary>Altre operazioni</summary><div class="card-actions">
            @foreach($others as $next)<x-orders.transition-action :order="$order" :status="$next" />@endforeach
        </div></details>
    @endif
