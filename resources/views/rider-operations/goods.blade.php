{{-- Merce e anticipi del rider: fondo aziendale, denaro dei negozi in mano, anticipi personali da rimborsare. --}}
@php
    $money = fn (int $cents) => \App\Support\Money::format($cents);
    $goods = app(\App\Support\GoodsPositions::class)->rider($rider->id);
    $movements = \App\Models\FinanceOperation::where(fn ($query) => $query->where('rider_id', $rider->id)->orWhereHas('entries', fn ($entries) => $entries->where('holder_id', $rider->id)->orWhere('rider_id', $rider->id)))->with(['order:id,slug,reference', 'reversedBy:id,reverses_id'])->latest('id')->limit(8)->get();
@endphp
@if($movements->isNotEmpty() || ($admin && \App\GoodsPayment::enabled()) || array_sum($goods) !== 0)
<section class="rider-goods" id="rider-goods" aria-labelledby="rider-goods-title">
    <div class="rider-section-title"><h2 id="rider-goods-title">Merce e anticipi</h2><span>Denaro che {{ $admin ? 'il rider ha' : 'hai' }} in mano per conto di EA-Express o dei negozi: non è un guadagno</span></div>
    <dl class="rider-now-grid rider-goods-grid">
        <div class="rider-now-card"><dt><x-ui.icon name="wallet2" />Fondo aziendale disponibile</dt><dd>{{ $money($goods['company']) }}</dd></div>
        <div @class(['rider-now-card', 'is-zero' => ! $goods['store']])><dt><x-ui.icon name="shop" />Denaro dei negozi da versare</dt><dd>{{ $money($goods['store']) }}</dd></div>
        <div @class(['rider-now-card', 'is-zero' => ! $goods['owed']])><dt><x-ui.icon name="arrow-repeat" />Anticipi da rimborsare {{ $admin ? 'al rider' : 'a te' }}</dt><dd>{{ $money($goods['owed']) }}</dd></div>
    </dl>
    @if($admin)
    <div class="rider-goods-actions">
        <details><summary><x-ui.icon name="wallet2" /> Consegna o ritira fondo aziendale</summary>
            <form method="post" action="{{ route('goods.rider', $rider) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <x-ui.field name="amount" :id="'fund-amount-'.$rider->slug" label="Importo (€)" required />
                <div class="row-actions"><button type="submit" name="action" value="assign_fund" class="btn btn-outline-primary btn-sm">Consegna al rider</button><button type="submit" name="action" value="return_fund" class="btn btn-outline-secondary btn-sm">Restituito in sede</button></div>
            </form>
        </details>
        <details><summary><x-ui.icon name="box-arrow-in-down" /> Registra versamento in sede</summary>
            <form method="post" action="{{ route('goods.rider', $rider) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="deposit"><input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <p>Registra solo il denaro contato. Il denaro dei negozi resta separato da quello aziendale anche in sede.</p>
                <x-ui.field name="store_amount" :id="'deposit-store-'.$rider->slug" label="Denaro dei negozi (€)" :value="$goods['store'] ? number_format($goods['store'] / 100, 2, ',', '') : ''" />
                <x-ui.field name="company_amount" :id="'deposit-company-'.$rider->slug" label="Denaro aziendale (€)" />
                <x-ui.icon-button type="submit" action="confirm" label="Registra versamento" text />
            </form>
        </details>
        @if($goods['owed'] > 0)
        <details open><summary><x-ui.icon name="arrow-repeat" /> Rimborsa anticipi · residuo {{ $money($goods['owed']) }}</summary>
            <form method="post" action="{{ route('goods.rider', $rider) }}" data-financial-form class="goods-action-form">@csrf<input type="hidden" name="action" value="reimburse"><input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <x-ui.field name="amount" :id="'reimburse-amount-'.$rider->slug" label="Importo da rimborsare (€)" :value="number_format($goods['owed'] / 100, 2, ',', '')" required />
                <fieldset class="sender-choice"><legend>Come</legend>
                    <label><input type="radio" name="method" value="cash" required checked> In contanti dalla cassa</label>
                    <label><input type="radio" name="method" value="offset" required @disabled($goods['company'] < 1)> Trattenendo denaro aziendale che ha già ({{ $money($goods['company']) }})</label>
                </fieldset>
                <x-ui.icon-button type="submit" action="confirm" label="Registra rimborso" text />
            </form>
        </details>
        @endif
    </div>
    @endif
    @if($movements->isNotEmpty())
    <details class="goods-history"><summary>Ultimi movimenti · {{ $movements->count() }}</summary><ol>
        @foreach($movements as $operation)<li @class(['is-reversed' => $operation->reversedBy])><strong>{{ $operation->label() }}</strong> · {{ $money($operation->amount_cents) }}@if($operation->order) · <a href="{{ route('orders.show', $operation->order) }}">{{ $operation->order->reference }}</a>@endif<small>{{ $operation->created_at->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if($operation->money_source === 'personal') · con denaro personale @elseif($operation->money_source === 'company') · con il fondo aziendale @elseif($operation->money_source === 'offset') · trattenuto dal denaro aziendale @endif</small></li>@endforeach
    </ol></details>
    @endif
</section>
@endif
