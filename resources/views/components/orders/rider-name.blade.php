@props(['rider' => null])
@if($rider)<span {{ $attributes->class(['rider-name']) }}>{{ $rider->name }}</span>@else<span {{ $attributes->class(['rider-name', 'is-missing']) }} title="Da assegnare"><span aria-hidden="true">...</span><span class="visually-hidden">Da assegnare</span></span>@endif
