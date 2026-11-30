import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

test('Collection counts associated parcel checkboxes outside the form and resets after a workspace refresh', async () => {
  const listeners = new Map();
  const label = { textContent: '' };
  const button = { disabled: true, matches: () => false, querySelector: () => label };
  const form = {
    querySelector: selector => selector === '[data-collect-submit]' ? button : null,
    querySelectorAll: () => [],
  };
  const parcel = () => ({
    checked: false, form,
    matches: selector => selector === '[data-collect-order]',
  });
  const first = parcel(), second = parcel();
  form.elements = [button, first, second];
  const document = {
    querySelector: () => null,
    querySelectorAll: selector => selector === '[data-collect-form]' ? [form] : [],
    addEventListener: (name, callback) => listeners.set(name, callback),
  };
  const source = await readFile(new URL('../../resources/js/warehouse.js', import.meta.url), 'utf8');
  vm.runInNewContext(source, { document });
  assert.equal(button.disabled, true);

  first.checked = true;
  listeners.get('change')({ target: first });

  assert.equal(button.disabled, false);
  assert.equal(label.textContent, 'Preso dal magazzino');

  second.checked = true;
  listeners.get('change')({ target: second });

  assert.equal(button.disabled, false);
  assert.equal(label.textContent, 'Presi dal magazzino · 2');

  first.checked = false;
  second.checked = false;
  listeners.get('ea:workspace-rendered')();

  assert.equal(button.disabled, true);
  assert.equal(label.textContent, 'Preso dal magazzino');
});
