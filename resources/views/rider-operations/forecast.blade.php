<div class="rider-tariff-open" data-live-region="delivery-forecast" data-workspace-region="delivery-forecast" data-live-forecast-url="{{ request()->url() }}?fragment=delivery-forecast">
    <span>Valore tariffario delle spedizioni in corso</span>
    <strong>{{ \App\Support\Money::format($current['open_tariff_cents']) }}</strong>
    <small>{{ $current['open'] }} {{ $current['open'] === 1 ? 'spedizione aperta' : 'spedizioni aperte' }} adesso @if($current['open_missing_prices'])· {{ $current['open_missing_prices'] }} senza tariffa concordata @endif</small>
</div>
