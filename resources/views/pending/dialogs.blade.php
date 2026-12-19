<x-ui.modal id="pending-create" title="Registra sospeso" :description="$prefill ? 'Sospeso per la spedizione '.$prefill['order'].': controlla i dati precompilati e conferma.' : 'Registra un credito o un debito e i riferimenti utili per seguirlo.'" :data-dialog-initial="$prefill ? 'true' : null"><div class="modal-content-area"><form method="post" action="{{ route('pending.store') }}" class="form-stack pending-create-form mt-3" data-financial-form>@csrf
    <fieldset class="pending-form-group"><legend>Cliente e importo</legend>
        <div class="pending-form-grid pending-form-grid--amount">
            <div class="pending-span-full"><label class="form-label" for="customer_id">Cliente / Account <span class="required-marker" aria-hidden="true">*</span></label><select class="form-select" id="customer_id" name="customer_id" required><option value="">Seleziona un cliente</option>@foreach($customers as $customer)<option value="{{ $customer->slug }}" @selected(($prefill['customer'] ?? null) === $customer->slug)>{{ $customer->name }} · {{ $customer->email }}@if($customer->business_type) · {{ $customer->business_type }}@endif @unless($customer->is_active) · Disattivato @endunless</option>@endforeach</select></div>
            <div><label for="direction" class="form-label">Direzione</label><select class="form-select" name="direction" id="direction"><option value="incoming">Entrata · il cliente deve pagare EA-Express</option><option value="outgoing">Uscita · EA-Express deve pagare il cliente</option></select></div>
            <x-ui.field name="amount" label="Importo (€)" inputmode="decimal" :value="$prefill['amount'] ?? null" required/>
            <div class="pending-span-full"><x-ui.field name="subject" label="Soggetto" :value="$prefill['subject'] ?? null" required maxlength="150"/></div>
            <div class="pending-span-full"><x-ui.field name="description" label="Descrizione" :value="$prefill['description'] ?? null" required maxlength="500"/></div>
        </div>
    </fieldset>
    <fieldset class="pending-form-group"><legend>Date e riferimenti</legend>
        <div class="pending-form-grid">
            <x-ui.field name="occurred_on" label="Data" type="date" :value="now('Europe/Rome')->toDateString()" required/>
            <x-ui.field name="due_on" label="Scadenza" type="date"/>
            <div class="pending-span-full"><x-ui.field name="order_id" label="Riferimento ordine (facoltativo)" :value="$prefill['order'] ?? null" :placeholder="\App\Rules\OrderReference::Example" maxlength="64" autocomplete="off" spellcheck="false" autocapitalize="characters" :help="'Codice della spedizione, ad esempio '.\App\Rules\OrderReference::Example.' (lo trovi nell’ordine e nel Bilancio). Solo per consegne non ancora incassate, in entrata: l’importo deve essere il residuo esatto e i pagamenti entreranno anche negli incassi della spedizione.'"/></div>
            <div class="pending-span-full"><x-ui.field name="notes" label="Note" maxlength="4000"/></div>
        </div>
    </fieldset>
    <x-ui.icon-button action="add" label="Registra sospeso" type="submit" /></form></div></x-ui.modal>
@foreach($accounts as $account)
    @php($customerLabel = ($account->customer ? $account->customer->name.' · '.$account->customer->email : 'Cliente non associato · visibile solo all’amministratore').' · '.$account->subject)
    @unless($account->customer_id)
        <x-ui.modal :id="'pending-assign-'.$account->slug" title="Associa cliente al sospeso storico" :description="$customerLabel"><div class="modal-content-area">
            <p>Seleziona l’account a cui appartiene questo sospeso. Diventerà visibile nel suo portale. L’associazione non sarà modificabile.</p>
            <form method="post" action="{{ route('pending.update', $account) }}" data-financial-form class="form-stack">@csrf @method('patch')
                <input type="hidden" name="version" value="{{ $account->version }}"><input type="hidden" name="action" value="assign">
                <label class="form-label" for="assign-customer-{{ $account->slug }}">Cliente / Account</label>
                <select class="form-select" id="assign-customer-{{ $account->slug }}" name="customer_id" required><option value="">Seleziona un cliente</option>@foreach($customers as $customer)<option value="{{ $customer->slug }}">{{ $customer->name }} · {{ $customer->email }}</option>@endforeach</select>
                <x-ui.icon-button action="confirm" type="submit" label="Conferma associazione" />
            </form>
        </div></x-ui.modal>
    @endunless
    @if(in_array($account->state, ['open', 'partially_paid']))
        <x-ui.modal :id="'pending-settle-'.$account->slug" title="Registra pagamento" :description="$customerLabel"><div class="modal-content-area">
            <p class="amount-caption">Residuo <strong>{{ \App\Support\Money::format($account->amount_cents - $account->settled_cents) }}</strong></p>
            <form method="post" action="{{ route('pending.settle', $account) }}" data-financial-form class="form-stack">@csrf
                <input type="hidden" name="version" value="{{ $account->version }}"><input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <x-ui.field :id="'settle-amount-'.$account->slug" name="amount" label="Importo da saldare (€)" inputmode="decimal" :value="number_format(($account->amount_cents-$account->settled_cents)/100,2,'.','')" required />
                <x-ui.icon-button action="receive" label="Registra pagamento" type="submit" text />
            </form>
        </div></x-ui.modal>
        <x-ui.modal :id="'pending-edit-'.$account->slug" title="Modifica sospeso" :description="$customerLabel"><div class="modal-content-area">
            <form method="post" action="{{ route('pending.update', $account) }}" data-financial-form class="form-stack">@csrf @method('patch')
                <input type="hidden" name="version" value="{{ $account->version }}">
                <x-ui.field :id="'edit-subject-'.$account->slug" name="subject" label="Soggetto" :value="$account->subject" maxlength="150" required />
                @unless($account->order_id)<x-ui.field :id="'edit-amount-'.$account->slug" name="amount" label="Importo totale (€)" inputmode="decimal" :value="number_format($account->amount_cents/100,2,'.','')" required />@endunless
                <x-ui.field :id="'edit-description-'.$account->slug" name="description" label="Descrizione" :value="$account->description" maxlength="500" required />
                <x-ui.field :id="'edit-due-'.$account->slug" name="due_on" label="Scadenza" type="date" :value="$account->due_on?->toDateString()" />
                <x-ui.field :id="'edit-notes-'.$account->slug" name="notes" label="Note" :value="$account->notes" maxlength="4000" />
                <footer class="modal-actions pending-edit-actions"><x-ui.icon-button action="back" label="Torna indietro" data-dialog-close /><x-ui.icon-button action="confirm" label="Salva dati" type="submit" name="action" value="update" text />@unless($account->settled_cents)<x-ui.icon-button action="delete" label="Annulla sospeso" type="submit" name="action" value="cancel" data-confirm="Annulla sospeso" :data-confirm-name="$account->subject" />@endunless</footer>
            </form>
        </div></x-ui.modal>
    @endif
    <x-ui.modal :id="'pending-history-'.$account->slug" class="ea-modal-wide" title="Storico pagamenti" :description="$customerLabel">
        <div class="modal-content-area">
            <div class="history-summary"><x-ui.pending-status :account="$account" /><span>Pagato <strong>{{ \App\Support\Money::format($account->settled_cents) }}</strong></span><span>Residuo <strong>{{ \App\Support\Money::format($account->amount_cents-$account->settled_cents) }}</strong></span></div>
            <p class="small text-secondary">Le correzioni aggiornano il bilancio alla data del pagamento originale. Il motivo e gli importi precedenti restano nello storico modifiche.</p>
            <ul class="settlement-list" aria-label="Pagamenti registrati">
                @forelse($account->settlements as $settlement)<li class="settlement-card">
                    <span class="settlement-icon" aria-hidden="true"><x-ui.icon :name="$account->direction === 'incoming' ? 'arrow-down-left' : 'arrow-up-right'" /></span>
                    <div class="settlement-main">
                        <strong>{{ $settlement->created_at->timezone('Europe/Rome')->format('d/m/Y H:i') }}</strong>
                        <small class="settlement-reference">Riferimento {{ $settlement->slug }}</small>
                        @if($settlement->note)<p class="settlement-note">{{ $settlement->note }}</p>@endif
                        @if($settlement->updated_at->gt($settlement->created_at))<small class="settlement-corrected"><x-ui.icon name="pencil" /> Corretto il {{ $settlement->updated_at->timezone('Europe/Rome')->format('d/m/Y H:i') }}</small>@endif
                    </div>
                    <dl class="settlement-facts">
                        <div><dt>Operatore</dt><dd>{{ $settlement->user?->name ?? '—' }}</dd></div>
                        <div class="settlement-amount"><dt>Importo</dt><dd><x-ui.signed-money :amount="$settlement->amount_cents * ($account->direction === 'incoming' ? 1 : -1)" /></dd></div>
                    </dl>
                    <div class="row-actions settlement-actions">@if($account->state !== 'cancelled')<x-ui.icon-button action="edit" label="Correggi pagamento" :data-dialog-open="'settlement-edit-'.$settlement->slug" :aria-controls="'settlement-edit-'.$settlement->slug" aria-haspopup="dialog" />@endif<x-ui.icon-button action="open" icon="journal-text" label="Storico modifiche pagamento" class="settlement-audit" :href="route('audits.index', ['type'=>'pending_settlements','slug'=>$settlement->slug])" /></div>
                </li>@empty<li class="settlement-empty">Nessun pagamento registrato.</li>@endforelse
            </ul>
        </div>
    </x-ui.modal>
    @foreach($account->settlements as $settlement)
        @if($account->state !== 'cancelled')
        <x-ui.modal :id="'settlement-edit-'.$settlement->slug" title="Correggi pagamento" :description="$customerLabel.' · pagamento '.$settlement->slug"><div class="modal-content-area">
            <form method="post" action="{{ route('pending.settlements.update', [$account, $settlement]) }}" data-financial-form class="form-stack">@csrf @method('patch')<input type="hidden" name="version" value="{{ $account->version }}">
                <x-ui.field :id="'correction-amount-'.$settlement->slug" name="amount" label="Importo corretto (€)" :value="number_format($settlement->amount_cents/100,2,'.','')" inputmode="decimal" required />
                <x-ui.field :id="'correction-reason-'.$settlement->slug" name="reason" label="Motivo della correzione" maxlength="500" required />
                <p class="small text-secondary">Verranno aggiornati totale pagato, residuo, stato e movimento contabile collegato.</p>
                <x-ui.icon-button action="confirm" label="Conferma correzione" type="submit" text />
            </form>
        </div></x-ui.modal>
        @endif
    @endforeach
@endforeach
