@props(['order', 'position'])
@php
    use App\Support\Money;
    $admin = auth()->user()->role === \App\UserRole::Admin;
    $mode = $position['mode'];
    $state = $position['state'];
    $tone = match ($state) { 'settled', 'advance_recovered' => 'tone-green', 'returned', 'cancelled' => 'tone-neutral', 'to_settle', 'partially_settled', 'awaiting_registration', 'advance_to_recover' => 'tone-orange', default => 'tone-blue' };
    $riders = \App\Models\User::whereIn('id', array_filter([$order->pickup_rider_id, $order->delivery_rider_id, $order->custody_rider_id, $order->rider_id]))->orderBy('name')->get(['id', 'slug', 'name']);
    $names = $riders->pluck('name', 'id');
    $holderName = fn (?int $id) => $id ? ($names[$id] ?? \App\Models\User::whereKey($id)->value('name')) : 'Sede';
    $holderOptions = fn (?int $preferred = null, bool $officeFirst = false) => collect([...($officeFirst ? [['office', 'In sede']] : []), ...$riders->sortByDesc(fn ($rider) => $rider->id === $preferred)->map(fn ($rider) => [$rider->slug, 'Presso '.$rider->name])->values()->all(), ...($officeFirst ? [] : [['office', 'In sede']])]);
    // Se il denaro dei negozi è già stato versato in sede, il pagamento al negozio parte di solito da lì.
    $officeStore = in_array($state, ['to_settle', 'partially_settled'], true) ? app(\App\Support\GoodsLedger::class)->cash(null, \App\Support\GoodsLedger::CashStore) : 0;
@endphp
<section class="surface goods-panel" id="goods-position" aria-labelledby="goods-position-title" data-goods-state="{{ $state }}">
    <header class="section-heading"><div><span class="eyebrow">MERCE E DENARO</span><h2 id="goods-position-title">Situazione della merce</h2></div><span class="status-pill {{ $tone }}">{{ $position['state_label'] }}</span></header>
    <dl class="operation-facts order-fact-tiles goods-facts">
        <div><dt><x-ui.icon name="bag" />Valore della merce</dt><dd>{{ Money::format($position['goods_cents']) }}</dd></div>
        <div><dt><x-ui.icon name="tag" />Tariffa di spedizione</dt><dd>{{ Money::format($position['tariff_cents']) }}</dd></div>
        <div><dt><x-ui.icon name="person-check" />Pagamento scelto dal cliente</dt><dd>Paga il destinatario alla consegna</dd></div>
        <div @class(['is-alert' => $mode === null && $order->picked_up_at])><dt><x-ui.icon name="box-arrow-up" />Ritiro</dt><dd>{{ $mode ? ($mode->isAdvance() ? 'Merce pagata al negozio' : 'Ritiro in contrassegno') : 'Si indica al ritiro' }}@if($mode?->isAdvance())<small>{{ $mode === \App\GoodsPickupMode::AdvancePersonal ? 'Con denaro di '.$holderName($position['rider_id']) : 'Con il fondo aziendale di '.$holderName($position['rider_id']) }}</small>@endif</dd></div>
        <div class="is-money"><dt><x-ui.icon name="cash-stack" />Da riscuotere dal destinatario</dt><dd>{{ Money::format($position['to_collect_cents']) }}<small>Merce {{ Money::format($position['goods_cents']) }} + spedizione {{ Money::format($position['tariff_cents']) }}</small></dd></div>
        <div><dt><x-ui.icon name="check2-circle" />Merce riscossa</dt><dd>@if($position['collected_cents']){{ Money::format($position['collected_cents']) }}<small>{{ $position['collected_at']->timezone('Europe/Rome')->format('d/m/Y H:i') }} · denaro presso {{ $holderName($position['holder_id']) }}</small>@else Non ancora registrata @endif</dd></div>
        @if($mode === \App\GoodsPickupMode::Consignment)
        <div @class(['is-money', 'is-alert' => $position['store_due_cents'] > 0])><dt><x-ui.icon name="shop" />Da restituire al negozio</dt><dd>{{ Money::format($position['store_due_cents']) }}<small>{{ $position['collected_cents'] ? 'Già restituito: '.Money::format($position['store_paid_cents']) : 'Si restituisce dopo la registrazione dell’incasso' }}</small></dd></div>
        @if($state === 'settled')<div><dt><x-ui.icon name="calendar-check" />Saldato</dt><dd>{{ $position['store_paid_at']?->timezone('Europe/Rome')->format('d/m/Y H:i') }}<small>Registrato da {{ $position['store_paid_by'] }}</small></dd></div>@endif
        @elseif($mode?->isAdvance())
        <div @class(['is-money', 'is-alert' => $position['advance_residual_cents'] > 0 && $state === 'advance_to_recover'])><dt><x-ui.icon name="arrow-repeat" />Capitale anticipato da recuperare</dt><dd>{{ Money::format($position['advance_residual_cents']) }}<small>{{ $mode === \App\GoodsPickupMode::AdvancePersonal ? 'Il rimborso al rider si registra nella sua pagina' : 'Rientra nel fondo aziendale' }}</small></dd></div>
        @endif
    </dl>
    @if($admin)
    <div class="goods-actions">
        @if($mode === null && $order->picked_up_at)
            <form method="post" action="{{ route('goods.order', $order) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="record_pickup"><input type="hidden" name="version" value="{{ $order->version }}">
                <label class="form-label" for="goods-pickup-admin-{{ $order->slug }}">Registra la modalità di ritiro</label>
                <select class="form-select" name="goods_pickup" id="goods-pickup-admin-{{ $order->slug }}" required><option value="">Scegli…</option>@foreach(\App\GoodsPickupMode::cases() as $case)<option value="{{ $case->value }}">{{ $case->label() }}</option>@endforeach</select>
                <x-ui.icon-button type="submit" action="confirm" label="Registra modalità" text />
            </form>
        @endif
        @if(in_array($state, ['to_settle', 'partially_settled'], true))
            <form method="post" action="{{ route('goods.order', $order) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="pay_store"><input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <x-ui.field name="amount" :id="'store-pay-'.$order->slug" label="Restituito al negozio (€)" :value="number_format($position['store_due_cents'] / 100, 2, ',', '')" required />
                <div class="field"><label class="form-label" for="store-pay-holder-{{ $order->slug }}">Denaro preso da</label><select class="form-select" name="holder" id="store-pay-holder-{{ $order->slug }}" required>@foreach($holderOptions($position['holder_id'], $officeStore >= $position['store_due_cents']) as [$value, $label])<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                <x-ui.icon-button type="submit" action="confirm" label="Registra pagamento al negozio" text />
            </form>
        @endif
        @if($state === 'advance_to_recover')
            <form method="post" action="{{ route('goods.order', $order) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="recover_advance"><input type="hidden" name="version" value="{{ $order->version }}"><input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <p>La merce non è stata consegnata: registra la restituzione dell’anticipo di {{ Money::format($position['advance_residual_cents']) }} solo quando il negozio ha restituito il denaro.</p>
                <div class="field"><label class="form-label" for="advance-holder-{{ $order->slug }}">Denaro restituito a</label><select class="form-select" name="holder" id="advance-holder-{{ $order->slug }}" required>@foreach($holderOptions($position['rider_id']) as [$value, $label])<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                <x-ui.icon-button type="submit" action="confirm" label="Anticipo restituito dal negozio" text />
            </form>
        @endif
        @if($state === 'awaiting_registration' && $order->pendingAccount && $order->pendingAccount->state !== 'cancelled')
            <form method="post" action="{{ route('goods.order', $order) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="collect"><input type="hidden" name="version" value="{{ $order->version }}">
                <p>La tariffa di questa spedizione passa dai Sospesi: registra qui la sola riscossione della merce.</p>
                <div class="field"><label class="form-label" for="collect-holder-{{ $order->slug }}">Denaro presso</label><select class="form-select" name="holder" id="collect-holder-{{ $order->slug }}" required>@foreach($holderOptions($order->delivery_rider_id) as [$value, $label])<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                <x-ui.icon-button type="submit" action="receive" label="Registra riscossione della merce" text />
            </form>
        @elseif($state === 'awaiting_registration')
            <p class="goods-hint"><x-ui.icon name="info-circle" /> Registra l’incasso di {{ Money::format($position['to_collect_cents']) }} dal <a href="{{ route('balance.index', ['q' => $order->reference]) }}">Bilancio</a>: tariffa e merce si registrano insieme.</p>
        @endif
        @if($mode !== null && $position['collected_cents'] === 0 && ! in_array($state, ['advance_recovered'], true))
            <details class="goods-correction"><summary>Rettifica la modalità di ritiro</summary>
                <form method="post" action="{{ route('goods.order', $order) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="reverse_pickup"><input type="hidden" name="version" value="{{ $order->version }}">
                    <x-ui.field name="note" :id="'goods-reverse-'.$order->slug" label="Motivo della rettifica" maxlength="500" required />
                    <x-ui.icon-button type="submit" action="restore" label="Rettifica modalità" text />
                </form>
            </details>
        @endif
    </div>
    @endif
    @if($position['operations']->isNotEmpty())
    <details class="goods-history"><summary>Movimenti registrati · {{ $position['operations']->count() }}</summary><ol>
        @foreach($position['operations'] as $operation)<li @class(['is-reversed' => $operation->reversedBy])><strong>{{ $operation->label() }}</strong> · {{ Money::format($operation->amount_cents) }}<small>{{ $operation->created_at->timezone('Europe/Rome')->format('d/m/Y H:i') }} · {{ $operation->registrar?->name }}@if($operation->note) · {{ $operation->note }}@endif @if($operation->reversedBy) · rettificata @endif</small></li>@endforeach
    </ol></details>
    @endif
</section>
