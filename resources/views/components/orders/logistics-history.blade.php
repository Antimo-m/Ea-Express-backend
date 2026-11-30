@props(['events'])
<section class="surface order-event-history logistics-history" id="logistics-history" aria-labelledby="logistics-history-title">
    <header class="section-heading"><div><span class="eyebrow">SOLO AMMINISTRAZIONE</span><h2 id="logistics-history-title">Storico logistico <span class="count-pill">{{ $events->count() }}</span></h2></div></header>
    <ol class="logistics-history-list">
        @forelse($events as $event)
            <li>
                <span class="logistics-history-icon" aria-hidden="true"><x-ui.icon :name="$event->type->icon()" /></span>
                <div>
                    <div class="logistics-history-head"><strong>{{ $event->type->label() }}</strong><time datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone('Europe/Rome')->format('d/m/Y · H:i') }}</time></div>
                    <p>
                        @if($event->previousRider && $event->rider)<span>{{ $event->previousRider->name }} <x-ui.icon name="arrow-right" /> <b>{{ $event->rider->name }}</b></span>
                        @elseif($event->rider)<span>Rider: <b>{{ $event->rider->name }}</b></span>
                        @elseif($event->previousRider)<span>Rider: <b>{{ $event->previousRider->name }}</b></span>@endif
                        @if($event->custody_before && $event->custody_after && ($event->custody_before !== $event->custody_after || $event->custody_rider_before_id !== $event->custody_rider_after_id))<span>Custodia: {{ $event->custody_before->label() }}@if($event->custodyRiderBefore) ({{ $event->custodyRiderBefore->name }})@endif <x-ui.icon name="arrow-right" /> <b>{{ $event->custody_after->label() }}@if($event->custodyRiderAfter) ({{ $event->custodyRiderAfter->name }})@endif</b></span>@endif
                        @if($event->status_before && $event->status_after && $event->status_before !== $event->status_after)<span>Stato: {{ $event->status_before->label() }} <x-ui.icon name="arrow-right" /> <b>{{ $event->status_after->label() }}</b></span>@endif
                        <span class="text-secondary">Registrato da {{ $event->actor?->name ?? 'sistema' }}</span>
                    </p>
                    @if($event->reason)<p class="logistics-history-reason">{{ $event->reason }}</p>@endif
                </div>
            </li>
        @empty<li class="text-secondary">Nessuna assegnazione registrata.</li>@endforelse
    </ol>
</section>
