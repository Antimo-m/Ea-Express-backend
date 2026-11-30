import { openDialog, closeDialog } from './dialogs';
import { cancelToast, transientFeedback } from './toast-feedback';
import { workspaceFeedback } from './workspace-updates';
import { confirmAction } from './confirmations';
import { showFieldErrors, clearFieldError, validateForm } from './form-validation';
const editor = document.querySelector('#rate-editor');
const history = document.querySelector('#rate-history');
const form = document.querySelector('[data-rate-form]');
const feedback = document.querySelector('[data-rate-feedback]');
let selected;
function updateRateFields() {
    const external = form.elements.shipping_type.value === 'external';
    form.querySelector('[data-external-rate-fields]').hidden = !external;
    for (const input of form.querySelectorAll('[data-external-rate-fields] input')) input.disabled = !external;
    form.elements.shipping_type.parentElement.hidden = Boolean(selected);
    // «Fuori regione» è una sola tariffa per tutta l'Italia fuori dalla Campania: comune, CAP e zona non servono.
    const general = selected ? Boolean(selected.is_default) : external;
    form.querySelector('[data-general-rate-note]').hidden = !general;
    for (const name of ['city', 'postal_code', 'zone', 'street']) {
        const input = form.elements.namedItem(name);
        input.disabled = general;
        const field = input.closest('.field'); if (field) field.hidden = general;
    }
}
form?.elements.shipping_type.addEventListener('change', updateRateFields);
editor?.querySelector('[data-editor-history]').addEventListener('click', () => {
    document.querySelector(`[data-rate] [data-rate-history]`)?.blur();
    const card = [...document.querySelectorAll('[data-rate]')].find(card => JSON.parse(card.dataset.rate).slug === selected.slug);
    closeDialog(editor);
    card?.querySelector('[data-rate-history]').click();
});
let pending = false;
const money = value => new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(value / 100);
async function request(url, method = 'GET', data) {
    const response = await fetch(url, {method, credentials:'same-origin', headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}, body: data ? JSON.stringify(data) : undefined});
    const result = await response.json().catch(() => ({}));
    if (!response.ok || response.redirected) {
        const error = new Error(response.status >= 500 ? 'Il servizio non è disponibile. Verifica il listino prima di riprovare.' : response.status === 429 ? 'Troppe operazioni ravvicinate. Attendi prima di riprovare.' : response.status === 409 ? 'La tariffa è cambiata. Chiudi la finestra e apri la card aggiornata.' : response.status === 419 || response.status === 401 || response.redirected ? 'Sessione scaduta. Accedi nuovamente.' : Object.values(result.errors || {}).flat().join(' ') || result.message || 'Operazione non riuscita. Riprova.');
        error.fields = result.errors; error.status = response.status; throw error;
    }
    return result;
}
async function refresh() {
    const response = await fetch(location.href, {headers:{Accept:'text/html'}, credentials:'same-origin'});
    if (!response.ok || response.redirected) throw new Error('Ricarica la pagina per vedere il listino aggiornato.');
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    const results = page.querySelector('#rates-results');
    if (!results) throw new Error('Ricarica la pagina per vedere il listino aggiornato.');
    document.querySelector('#rates-results').replaceWith(results);
}
async function mutate(dialog, operation) {
    if (pending) return;
    pending = true;
    dialog?.setAttribute('aria-busy','true');
    const buttons = [...(dialog || document.querySelector('#rates-results')).querySelectorAll('button')];
    buttons.forEach(button => button.disabled = true);
    const errorNode = dialog?.querySelector('[data-modal-error]') || feedback;
    cancelToast(errorNode); errorNode.hidden = false; errorNode.textContent = '';
    let saved = false;
    try {
        await operation(); saved = true;
        await refresh();
        transientFeedback(feedback, 'Listino aggiornato. Le spedizioni precedenti mantengono il prezzo salvato.');
        dialog?.removeAttribute('aria-busy');
        if (dialog) closeDialog(dialog);
    } catch (error) {
        errorNode.textContent = saved ? 'Operazione salvata. Ricarica la pagina per aggiornare le card.' : error instanceof TypeError ? 'Connessione interrotta. Verifica il listino prima di riprovare.' : error.message;
        if (error.fields && form) {
            const fields = {};
            for (const [name, messages] of Object.entries(error.fields)) {
                const key = name === 'postal_codes' || name.startsWith('postal_codes.') ? 'postal_code' : name;
                fields[key] = [...(fields[key] || []), ...messages];
            }
            showFieldErrors(form, fields);
        }
        if (error.status === 409) await refresh().catch(() => {});
    } finally {
        pending = false; dialog?.removeAttribute('aria-busy');
        buttons.forEach(button => button.disabled = false);
    }
}
if (editor) {
    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-rate-create],[data-rate-edit],[data-rate-archive],[data-rate-toggle],[data-rate-history]');
        if (!button || pending) return;
        selected = button.closest('[data-rate]') ? JSON.parse(button.closest('[data-rate]').dataset.rate) : null;
        if (button.matches('[data-rate-create],[data-rate-edit]')) {
            form.reset(); form.querySelector('[data-modal-error]').textContent = '';
            [...form.elements].forEach(input => clearFieldError(input));
            for (const name of ['city','area','postal_code','zone','street','delivery_time','source_reference','carrier_name','delivery_days_min','delivery_days_max']) form.elements.namedItem(name).value = selected?.[name] || '';
            form.elements.postal_code.value = selected?.postal_codes?.join(', ') || selected?.postal_code || '';
            form.elements.source_reference.value = selected?.source_reference || 'Inserimento dal gestionale';
            editor.querySelector('[data-editor-history]').hidden = !selected;
            form.elements.price.value = selected ? (selected.price_cents / 100).toFixed(2) : '';
            form.elements.shipping_type.value = selected?.shipping_type || 'regional';
            form.elements.shipping_type.querySelector('[value="regional"]').disabled = Boolean(selected?.is_default);
            form.elements.carrier_cost.value = selected ? (selected.carrier_cost_cents / 100).toFixed(2) : '';
            form.elements.active.checked = selected ? selected.active : true;
            editor.querySelector('h2').textContent = selected ? 'Modifica tariffa' : 'Nuova tariffa';
            const save = editor.querySelector('[data-rate-save]');
            save.classList.toggle('action-add', !selected); save.classList.toggle('action-edit', !!selected);
            save.querySelector('.bi').className = `bi bi-${selected ? 'pencil' : 'plus-lg'}`;
            save.setAttribute('aria-label', selected ? 'Salva tariffa' : 'Aggiungi tariffa'); save.title = save.getAttribute('aria-label'); save.dataset.tooltip = save.getAttribute('aria-label');
            const saveLabel = save.querySelector(':scope > span:not(.action-icon)');
            if (saveLabel) { saveLabel.hidden = true; }
            save.classList.remove('action-with-text');
            updateRateFields();
            openDialog(editor);
        } else if (button.matches('[data-rate-archive]')) {
            const rate = selected;
            confirmAction({name: [rate.city, rate.zone, rate.postal_code, money(rate.price_cents)].filter(Boolean).join(' · '), action: 'Archivia tariffa', description: 'Le spedizioni precedenti mantengono il prezzo salvato.', onConfirm: async () => {
                await request(`/rates/${rate.slug}`, 'DELETE');
                await refresh().catch(() => workspaceFeedback('Tariffa archiviata. Aggiorna i dati per vedere le card.', { error: true, retry: refresh }));
            }});
        } else if (button.matches('[data-rate-toggle]')) {
            const rate = selected;
            if (rate.active) {
                confirmAction({name: rate.city, action: 'Disattiva tariffa', description: 'La tariffa non sarà disponibile per nuove richieste.', onConfirm: async () => {
                    await request(`/rates/${rate.slug}/state`, 'PATCH', {active: false});
                    await refresh().catch(() => workspaceFeedback('Tariffa disattivata. Aggiorna i dati per vedere le card.', { error: true, retry: refresh }));
                }});
            } else {
                await mutate(null, () => request(`/rates/${rate.slug}/state`, 'PATCH', {active: true}));
            }
        } else {
            const content = history.querySelector('[data-history-content]'); content.textContent = 'Caricamento…'; openDialog(history);
            try {
                const result = await request(`/rates/${selected.slug}/history`);
                content.replaceChildren(...result.data.map(rate => {const row = document.createElement('p'); row.className = 'history-row'; row.textContent = `${new Date(rate.created_at).toLocaleString('it-IT')} · ${rate.city} · Area: ${rate.area || '—'} · CAP: ${(rate.postal_codes || [rate.postal_code]).filter(Boolean).join(', ') || 'da verificare'} · ${money(rate.price_cents)} · Tempi: ${rate.delivery_time || '—'}${rate.shipping_type === 'external' ? ` · Vettore: ${rate.carrier_name || '—'} · Costo vettore: ${money(rate.carrier_cost_cents)}` : ''} · ${rate.archived_at ? 'Archiviata' : rate.active ? 'Attiva' : 'Inattiva / sostituita'} · ${rate.source_reference}`; return row;}));
            } catch(error) {content.textContent = error.message;}
        }
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!validateForm(form)) return;
        const data = Object.fromEntries(new FormData(form)); data.active = form.elements.active.checked;
        for (const name of ['area','postal_code','zone','street','delivery_time','carrier_name','carrier_cost','delivery_days_min','delivery_days_max']) if (!data[name]) data[name] = null;
        data.postal_codes = form.elements.postal_code.disabled ? null : (data.postal_code || '').split(',').map(code => code.trim()).filter(Boolean);
        data.postal_code = data.postal_codes?.length === 1 ? data.postal_codes[0] : null;
        const id = selected?.slug;
        mutate(editor, () => request(id ? `/rates/${id}` : '/rates', 'POST', data));
    });
}
