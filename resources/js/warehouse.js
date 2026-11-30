// Magazzino: selezione multipla, giornata e scelta «stesso rider» nell'accettazione.
function updateBulk() {
    const form = document.querySelector('[data-warehouse-bulk]');
    if (!form) return;
    const boxes = [...document.querySelectorAll('[data-warehouse-order]')];
    const selected = boxes.filter(box => box.checked).length;
    form.querySelector('[data-warehouse-count]').textContent = selected === 0 ? 'Nessun pacco selezionato' : selected === 1 ? '1 pacco selezionato' : `${selected} pacchi selezionati`;
    form.querySelector('[data-warehouse-submit]').disabled = selected === 0;
    form.classList.toggle('has-selection', selected > 0);
    const all = form.querySelector('[data-warehouse-all]');
    all.checked = boxes.length > 0 && selected === boxes.length;
    all.indeterminate = selected > 0 && selected < boxes.length;
    all.disabled = boxes.length === 0;
}

function updateSameRider(form) {
    const same = form?.querySelector('[data-same-rider]');
    const delivery = form?.querySelector('[data-delivery-rider]');
    if (!same || !delivery) return;
    const select = delivery.querySelector('select');
    select.disabled = same.checked;
    delivery.classList.toggle('is-disabled', same.checked);
    if (same.checked) select.value = form.querySelector('[data-pickup-rider]')?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

function updateCollect(form) {
    const boxes = [...form.elements].filter(control => control.matches('[data-collect-order]'));
    const selected = boxes.filter(box => box.checked).length;
    const button = form.querySelector('[data-collect-submit]');
    if (!button) return;
    button.disabled = selected === 0;
    button.querySelector('span').textContent = selected > 1 ? `Presi dal magazzino · ${selected}` : 'Preso dal magazzino';
}

document.addEventListener('change', event => {
    if (event.target.matches('[data-warehouse-all]')) {
        document.querySelectorAll('[data-warehouse-order]').forEach(box => { box.checked = event.target.checked; });
        updateBulk();
    } else if (event.target.matches('[data-warehouse-order]')) {
        updateBulk();
    } else if (event.target.matches('[data-same-rider], [data-pickup-rider]')) {
        updateSameRider(event.target.form);
    } else if (event.target.matches('[data-collect-order]')) {
        updateCollect(event.target.form);
    } else if (event.target.closest('[data-warehouse-day]') && event.target.name === 'date' && event.target.value) {
        event.target.form.requestSubmit();
    } else if (event.target.name === 'cancellation_reason' && event.target.type === 'radio') {
        toggleVerification(event.target.form);
    }
});

function toggleVerification(form) {
    const verified = form?.querySelector('[name="recipient_verified"]');
    if (!verified) return;
    const needed = form.querySelector('[data-recipient-cause]').checked;
    verified.required = needed;
    verified.closest('.cancellation-verified').hidden = !needed;
}

function refresh() {
    updateBulk();
    document.querySelectorAll('[data-logistics-accept]').forEach(form => { if (form.querySelector('[data-same-rider]')?.checked) updateSameRider(form); });
    document.querySelectorAll('[data-collect-form]').forEach(updateCollect);
    document.querySelectorAll('[data-recipient-cause]').forEach(input => toggleVerification(input.form));
}
document.addEventListener('ea:workspace-rendered', refresh);
document.addEventListener('ea:controls-updated', refresh);
refresh();
