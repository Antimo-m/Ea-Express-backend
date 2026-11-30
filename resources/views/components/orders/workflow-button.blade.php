@props(['icon', 'label', 'detail' => null, 'tone' => 'success'])
{{-- Azione principale della card operativa: icona, operazione e, sotto, a chi o dove. --}}
<button type="submit" {{ $attributes->class(['btn', 'logistics-choice', 'logistics-choice--'.$tone]) }}><span class="logistics-choice-icon" aria-hidden="true"><x-ui.icon :name="$icon" /></span><span class="logistics-choice-copy"><strong>{{ $label }}</strong>@if($detail)<small>{{ $detail }}</small>@endif</span></button>
