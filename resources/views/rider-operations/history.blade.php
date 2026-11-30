<section class="rider-history" aria-labelledby="rider-history-title">
    <div class="rider-section-title"><h2 id="rider-history-title">Operazioni completate</h2><span>{{ $selection['label'] }}</span></div>
    <nav class="rider-day-tabs" aria-label="Filtra le operazioni completate">
        @foreach(['all' => 'Tutte', 'pickups' => 'Ritiri', 'deposits' => 'Depositi e passaggi', 'collections' => 'Prese in carico', 'deliveries' => 'Consegne', 'returns' => 'Restituzioni'] as $key => $label)<a href="{{ $pageUrl([...$base, 'history' => $key]) }}" @if($historyKind === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
    </nav>
    <ol class="rider-history-list">
        @forelse($history as $operation)
            <li><span class="logistics-history-icon" aria-hidden="true"><x-ui.icon :name="$operation->icon" /></span><div><strong>{{ $operation->label }}</strong><small>{{ $operation->reference }} · {{ $operation->sender }} · {{ $operation->parcels }} {{ $operation->parcels === 1 ? 'collo' : 'colli' }}</small></div><time datetime="{{ $operation->at->toIso8601String() }}">{{ $operation->at->format('d/m/Y · H:i') }}</time></li>
        @empty<li class="text-secondary"><span aria-hidden="true"></span><span>Nessuna operazione registrata nel periodo.</span></li>@endforelse
    </ol>
    <x-ui.pagination :paginator="$history" descriptive />
</section>
