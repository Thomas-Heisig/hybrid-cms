const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');

class Element {
  constructor() { this.listeners = {}; this.children = []; this.value = ''; this.hidden = false; }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  append(...children) { this.children.push(...children); }
  replaceChildren() { this.children = []; }
  focus() { this.focused = true; }
  click() { this.listeners.click(); }
}

function setup(supported = true) {
  const search = new Element();
  const list = new Element();
  const count = new Element();
  const apply = new Element();
  const cancel = new Element();
  const dialog = new Element();
  dialog.querySelector = (selector) => ({
    '[data-media-picker-search]': search, '[data-media-picker-list]': list,
    '[data-media-picker-count]': count, '[data-media-picker-apply]': apply,
    '[data-media-picker-cancel]': cancel,
  })[selector];
  if (supported) dialog.showModal = () => { dialog.open = true; };
  dialog.close = () => { dialog.open = false; };
  const open = new Element();
  open.hidden = true;
  const select = {
    options: [{ textContent: 'Sonne · image/png', selected: true },
      { textContent: 'Mond · image/jpeg', selected: false }],
    dispatchEvent(event) { this.changeEvent = event; },
  };
  const document = {
    documentElement: { dataset: {} },
    querySelector(selector) {
      return { '#edit-media': select, '[data-media-picker]': dialog,
        '[data-media-picker-open]': open }[selector] ?? null;
    },
    querySelectorAll() { return []; },
    createElement() { return new Element(); },
    createTextNode(textContent) { return { textContent }; },
    getElementById() { return null; },
    addEventListener() {},
  };
  class Event { constructor(type, options) { this.type = type; this.bubbles = options.bubbles; } }
  vm.runInNewContext(script, {
    document, Event, location: { hash: '' }, window: { addEventListener() {} },
    localStorage: { getItem() { return null; } },
  });
  return { search, list, count, apply, cancel, dialog, open, select };
}

test('media picker filters, preserves hidden selections and applies explicitly', () => {
  const page = setup();
  assert.equal(page.open.hidden, false);
  page.open.click();
  assert.equal(page.dialog.open, true);
  assert.equal(page.search.focused, true);
  page.search.value = 'mond';
  page.search.listeners.input();
  assert.equal(page.list.children[0].hidden, true);
  assert.equal(page.list.children[1].hidden, false);
  assert.equal(page.count.textContent, '1 von 2 Medien angezeigt');
  page.list.children[1].children[0].checked = true;
  page.apply.click();
  assert.deepEqual(page.select.options.map((option) => option.selected), [true, true]);
  assert.equal(page.select.changeEvent.type, 'change');
  assert.equal(page.select.changeEvent.bubbles, true);
  assert.equal(page.dialog.open, false);
});

test('cancelling leaves original selections unchanged and unsupported dialogs stay hidden', () => {
  const page = setup();
  page.open.click();
  page.list.children[0].children[0].checked = false;
  page.cancel.click();
  assert.equal(page.select.options[0].selected, true);
  assert.equal(page.select.changeEvent, undefined);
  page.open.click();
  assert.equal(page.list.children[0].children[0].checked, true);
  assert.equal(setup(false).open.hidden, true);
});
