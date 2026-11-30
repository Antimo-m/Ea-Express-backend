@props(['order', 'problems'])
@php
    $problemDialog = 'workflow-problem-'.$order->slug;
@endphp
@if($problems->isNotEmpty())
    <footer class="workflow-problem">
        <button type="button" class="btn workflow-problem-button" data-dialog-open="{{ $problemDialog }}" aria-controls="{{ $problemDialog }}" aria-haspopup="dialog"><x-ui.icon name="exclamation-triangle" /><span>Segnala un problema</span></button>
    </footer>
    <x-ui.modal :id="$problemDialog" title="Segnala un problema" description="Scegli cosa è successo: ogni segnalazione viene registrata nella cronologia dell’ordine." :data-dialog-initial="$errors->any() && in_array(old('status'), $problems->map->value->all(), true) ? 'true' : null">
        <div class="workflow-problem-options">
            @foreach($problems as $problem)
                @php
                    $option = match ($problem) {
                        \App\OrderStatus::DeliveryAttempted => ['icon' => 'person-x', 'title' => 'Destinatario non presente', 'text' => 'Registra il tentativo di consegna e segnala il destinatario come non affidabile.', 'note' => 'Nota per lo storico', 'default' => 'Destinatario non presente all’indirizzo di consegna.'],
                        \App\OrderStatus::DeliveryIssue => ['icon' => 'exclamation-octagon', 'title' => 'Altro problema di consegna', 'text' => 'Sospende la spedizione finché l’imprevisto non viene risolto.', 'note' => 'Motivo della sospensione', 'default' => '', 'help' => 'Il cliente vedrà questo messaggio nel dettaglio della spedizione. Es. «Ho forato una ruota, riprendo la consegna appena possibile».', 'max' => 500],
                        default => ['icon' => 'x-octagon', 'title' => 'Annulla ordine', 'text' => $order->usesLogistics() && $order->picked_up_at ? 'Chiude la spedizione: il pacco resta tracciato finché non viene restituito.' : 'Chiude definitivamente la spedizione. Il motivo è obbligatorio e resta nello storico.', 'note' => 'Motivo dell’annullamento', 'default' => ''],
                    };
                    $cancel = $problem === \App\OrderStatus::Cancelled;
                    $noteId = 'problem-note-'.$order->slug.'-'.$problem->value;
                @endphp
                <details @class(['workflow-problem-option', 'is-danger' => $cancel]) name="problem-{{ $order->slug }}" @if(old('status') === $problem->value) open @endif>
                    <summary><span class="workflow-problem-icon" aria-hidden="true"><x-ui.icon :name="$option['icon']" /></span><span><strong>{{ $option['title'] }}</strong><small>{{ $option['text'] }}</small></span><x-ui.icon name="chevron-down" class="workflow-problem-chevron" /></summary>
                    <form data-order-action method="post" action="{{ route('orders.update', $order) }}" class="form-stack">
                        @csrf @method('patch')
                        <input type="hidden" name="version" value="{{ $order->version }}">
                        <input type="hidden" name="status" value="{{ $problem->value }}">
                        @if($cancel && $order->usesLogistics() && $order->picked_up_at)
                            <fieldset class="cancellation-cause"><legend>Chi ha causato l’annullamento?</legend>
                                <label class="form-check"><input class="form-check-input" type="radio" name="cancellation_reason" value="store" required @checked(old('cancellation_reason') === 'store')><span class="form-check-label">Negozio o mittente<small>Il pacco va restituito. Nessuna segnalazione.</small></span></label>
                                <label class="form-check"><input class="form-check-input" type="radio" name="cancellation_reason" value="recipient" data-recipient-cause @checked(old('cancellation_reason') === 'recipient')><span class="form-check-label">Destinatario<small>Viene segnalato tra i destinatari non affidabili.</small></span></label>
                                <label class="form-check"><input class="form-check-input" type="radio" name="cancellation_reason" value="other" @checked(old('cancellation_reason') === 'other')><span class="form-check-label">Errore nostro o altro motivo<small>Nessuna segnalazione.</small></span></label>
                            </fieldset>
                            <label class="form-check cancellation-verified"><input class="form-check-input" type="checkbox" name="recipient_verified" value="1"><span class="form-check-label">Ho verificato che l’annullamento dipende dal destinatario</span></label>
                        @elseif($cancel)<input type="hidden" name="cancellation_reason" value="other">@endif
                        <x-ui.field :id="$noteId" name="note" :label="$option['note']" :value="old('status') === $problem->value ? old('note') : $option['default']" :minlength="$cancel ? 5 : null" :maxlength="$option['max'] ?? 2000" :help="$option['help'] ?? null" required />
                        <div class="workflow-problem-submit">
                            @if($cancel)
                                <x-ui.icon-button type="submit" action="delete" label="Annulla ordine" :data-confirm="'Annulla ordine'" :data-confirm-name="$order->displayName()" text />
                            @else
                                <button type="submit" class="btn btn-success">{{ $problem === \App\OrderStatus::DeliveryAttempted ? 'Registra destinatario assente' : 'Registra il problema' }}</button>
                            @endif
                        </div>
                    </form>
                </details>
            @endforeach
        </div>
    </x-ui.modal>
@endif
