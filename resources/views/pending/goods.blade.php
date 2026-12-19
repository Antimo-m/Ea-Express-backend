<x-app-layout title="Contrassegni">
    @php($money = fn (?int $cents) => \App\Support\Money::format($cents))
    <header class="page-heading pending-heading"><div><span class="eyebrow">CONTROLLO DEI SALDI</span><h1>Contrassegni</h1><p>Merce ritirata senza pagare il negozio: il denaro riscosso dal destinatario si restituisce al negozio. Non è un ricavo e non entra nel Bilancio.</p></div><div class="row-actions">
        <nav class="pending-switch" aria-label="Vista dei sospesi">
            <a class="btn" href="{{ route('pending.index', ['state' => 'outstanding']) }}"><x-ui.icon name="hourglass-split" />Da saldare</a>
            <a class="btn" href="{{ route('pending.index', ['state' => 'paid']) }}"><x-ui.icon name="archive" />Archivio Sospesi</a>
            <a class="btn is-active" href="{{ route('pending.goods') }}" aria-current="page"><x-ui.icon name="bag-check" />Contrassegni</a>
        </nav></div></header>
    <x-ui.filters :reset="route('pending.goods')">
        <x-slot:search><x-ui.field name="q" label="Cerca contrassegno" :value="request('q')" placeholder="Codice, negozio o destinatario…" /></x-slot:search>
        <x-ui.filter-select name="state" label="Stato" default="open" :value="$state" :options="['open' => 'Da regolare', 'awaiting' => 'In attesa di consegna o incasso', 'to_settle' => 'Da restituire al negozio', 'settled' => 'Saldati', 'all' => 'Tutti']" />
        <x-ui.searchable-select name="customer_id" id="goods-customer" label="Negozio" :options="$stores" :value="request('customer_id')" />
    </x-ui.filters>
    <section class="pending-metrics" aria-label="Totali dei contrassegni">
        <x-ui.metric label="In attesa di consegna o incasso" :value="$money($totals['awaiting'])" icon="hourglass-split" note="Merce affidata non ancora riscossa" />
        <x-ui.metric label="Da restituire ai negozi" :value="$money($totals['to_settle'])" icon="arrow-up-right" tone="negative" note="Denaro già riscosso" />
        <x-ui.metric label="Negozi con posizioni aperte" :value="(string) $totals['stores']" icon="shop" />
    </section>
    <p class="data-caption pending-caption"><span class="count-badge">{{ $orders->total() }}</span> contrassegni</p>
    <div class="pending-accounts goods-positions">
        @forelse($orders as $order)
            @php($position = $positions->forOrder($order))
            <section class="data-panel pending-account-panel goods-position" data-goods-position="{{ $order->slug }}">
                <header class="data-panel-heading pending-account-heading">
                    <span class="pending-direction-icon" aria-hidden="true"><x-ui.icon name="bag-check" /></span>
                    <div><h2><a href="{{ route('orders.show', $order) }}">{{ $order->customer?->name ?? $order->store_name }}</a></h2><p class="register-reference">{{ $order->reference }} · {{ $order->recipient_name }}</p></div>
                    <span class="status-pill {{ in_array($position['state'], ['to_settle', 'partially_settled'], true) ? 'tone-orange' : ($position['state'] === 'settled' ? 'tone-green' : 'tone-blue') }}">{{ $position['state_label'] }}</span>
                </header>
                <dl class="pending-account-facts">
                    <div><dt>Valore della merce</dt><dd>{{ $money($position['goods_cents']) }}</dd></div>
                    <div><dt>Da restituire</dt><dd>{{ $money($position['store_due_cents']) }}</dd></div>
                    <div><dt>Già restituito</dt><dd>{{ $money($position['store_paid_cents']) }}</dd></div>
                    <div><dt>Ritirato da</dt><dd>{{ $order->pickupRider?->name ?? 'Non indicato' }} · {{ $order->picked_up_at?->timezone('Europe/Rome')->format('d/m/Y') }}</dd></div>
                    <div><dt>Consegna</dt><dd>{{ $order->status === \App\OrderStatus::Delivered ? 'Consegnato il '.$order->delivered_at?->timezone('Europe/Rome')->format('d/m/Y') : $order->status->label() }}</dd></div>
                    <div><dt>Riscossione</dt><dd>{{ $position['collected_cents'] ? 'Registrata il '.$position['collected_at']->timezone('Europe/Rome')->format('d/m/Y') : 'Non ancora registrata' }}</dd></div>
                    @if($position['state'] === 'settled')<div><dt>Saldato</dt><dd>{{ $position['store_paid_at']?->timezone('Europe/Rome')->format('d/m/Y') }} · {{ $position['store_paid_by'] }}</dd></div>@endif
                </dl>
                <footer class="data-panel-footer"><a class="btn btn-outline-secondary btn-sm" href="{{ route('orders.show', $order) }}#goods-position">{{ in_array($position['state'], ['to_settle', 'partially_settled'], true) ? 'Registra il pagamento al negozio' : 'Apri ordine' }}</a></footer>
            </section>
        @empty
            <x-ui.empty-scene title="Nessun contrassegno" tagline="Le merci ritirate in contrassegno compariranno qui." message="Non risultano contrassegni per i filtri selezionati." />
        @endforelse
    </div>
    {{ $orders->links('components.ui.pagination', ['compact' => true]) }}
</x-app-layout>
