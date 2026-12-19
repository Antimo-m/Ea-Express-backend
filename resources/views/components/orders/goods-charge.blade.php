@props(['order'])
{{-- Cosa fa il rider alla consegna, a colpo d'occhio: nulla da riscuotere oppure l'importo totale. Solo per i nuovi ordini. --}}
@if($charge = $order->recipientCharge())
    @if($charge['goods_payment'] === 'prepaid')
        <span {{ $attributes->class(['status-pill', 'tone-green', 'goods-charge-chip']) }}><x-ui.icon name="check2-circle" /> Già pagato</span>
    @else
        <span {{ $attributes->class(['status-pill', 'tone-orange', 'goods-charge-chip']) }}><x-ui.icon name="cash-stack" /> Da riscuotere {{ $charge['total_cents'] === null ? 'da confermare' : \App\Support\Money::format($charge['total_cents']) }}</span>
    @endif
@endif
