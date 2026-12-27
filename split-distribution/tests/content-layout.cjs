const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
test('bibliography filter reveals controls, filters complete entries and groups, and resets', () => {
  const handlers = {};
  const input = {
    value: '',
    addEventListener(name, callback) { handlers[name] = callback; },
    focus() { this.focused = true; }
  };
  const reset = { addEventListener(name, callback) { handlers.reset = callback; } };
  const controls = { hidden: true };
  const status = { textContent: '' };
  const entries = [{ textContent: '[1] Änne / Quelle A', hidden: false },
    { textContent: '[2] Bruno / Quelle B', hidden: false }];
  const groups = entries.map(entry => ({ hidden: false, querySelectorAll: () => [entry] }));
  const root = {
    dataset: {},
    querySelector(selector) {
      return {'[data-bibliography-controls]': controls, '[data-bibliography-search]': input,
        '[data-bibliography-status]': status, '[data-bibliography-reset]': reset}[selector] || null;
    },
    querySelectorAll(selector) { return selector === '[data-bibliography-entry]' ? entries : groups; }
  };
  const script = fs.readFileSync(path.join(__dirname, '../public/assets/content-layout.js'), 'utf8');
  vm.runInNewContext(script, { document: { querySelectorAll: () => [root] } });
  assert.equal(controls.hidden, false);
  input.value = ' QUELLE B ';
  handlers.input();
  assert.equal(entries[0].hidden, true);
  assert.equal(entries[1].hidden, false);
  assert.equal(groups[0].hidden, true);
  assert.equal(status.textContent, '1 Eintrag gefunden');
  input.value = 'äNNe';
  handlers.input();
  assert.equal(entries[0].hidden, false);
  input.value = 'nichts';
  handlers.input();
  assert.equal(status.textContent, '0 Einträge gefunden');
  handlers.reset();
  assert.equal(input.value, '');
  assert.equal(input.focused, true);
  assert.equal(groups.every(group => !group.hidden), true);
  assert.equal(status.textContent, '');
});
