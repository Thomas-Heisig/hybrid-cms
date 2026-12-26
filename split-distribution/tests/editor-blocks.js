'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const handlers = new Map();
const status = { textContent: '' };
const indicator = { textContent: '' };
const format = { value: 'plain' };
const type = { value: 'faq' };
const body = {
  value: 'Erste Zeile\nZweite Zeile',
  maxLength: 200000,
  selectionEnd: 2,
  focus() {},
  setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; },
  dispatchEvent(event) { handlers.get(`editor:${event.type}`)?.(event); },
};
const button = { addEventListener(event, handler) { handlers.set(`button:${event}`, handler); } };
const tools = {
  hidden: true,
  querySelector(selector) {
    return {
      '[data-editor-block-type]': type,
      '[data-editor-block-status]': status,
      '[data-editor-block-insert]': button,
    }[selector];
  },
};
const editor = {
  dataset: {},
  querySelector(selector) {
    return { '[data-editor-block-tools]': tools, '#edit-body': body, '#edit-body-format': format }[selector] ?? null;
  },
  addEventListener(event, handler) { handlers.set(`editor:${event}`, handler); },
};
const document = {
  querySelector(selector) {
    return { '[data-editor-form]': editor, '[data-editor-state]': indicator }[selector] ?? null;
  },
  querySelectorAll() { return []; },
  getElementById() { return null; },
  addEventListener() {},
};
const context = {
  document,
  location: { hash: '' },
  window: { addEventListener() {} },
  Event: class { constructor(type) { this.type = type; } },
  TextEncoder,
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8'), context);
assert.equal(tools.hidden, false);

const insert = handlers.get('button:click');
insert();
assert.equal(body.value, 'Erste Zeile\nZweite Zeile');
assert.match(status.textContent, /Textformat/);

format.value = 'structured';
insert();
assert.equal(body.value, 'Erste Zeile\n\n:::block faq {"frage":"Frage","antwort":"Antwort"}\n\nZweite Zeile');
assert.match(indicator.textContent, /Ungespeicherte/);

body.value = 'Vorhandener Text';
body.selectionEnd = body.value.length;
type.value = 'opening-hours';
insert();
assert.equal(body.value, 'Vorhandener Text\n\n:::block opening-hours {"timezone":"Europe/Berlin","week":{}}');

body.value = 'ä'.repeat(99999);
body.selectionEnd = body.value.length;
const before = body.value;
insert();
assert.equal(body.value, before);
assert.match(status.textContent, /Textumfang/);
console.log('Editor-Blocktests bestanden.');
