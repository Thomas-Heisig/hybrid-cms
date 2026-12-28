'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Event {
  constructor(type, options = {}) { this.type = type; this.bubbles = !!options.bubbles; this.defaultPrevented = false; }
  preventDefault() { this.defaultPrevented = true; }
}
class Element {
  constructor(tagName = 'div') {
    this.tagName = tagName.toUpperCase();
    this.children = [];
    this.handlers = new Map();
    this.dataset = {};
    this.hidden = false;
    this.value = '';
  }
  addEventListener(type, handler) {
    if (!this.handlers.has(type)) this.handlers.set(type, []);
    this.handlers.get(type).push(handler);
  }
  dispatchEvent(event) {
    event.target ??= this;
    for (const handler of this.handlers.get(event.type) ?? []) handler(event);
    if (event.bubbles && this.parent) this.parent.dispatchEvent(event);
  }
  append(...elements) {
    for (const element of elements) {
      element.parent = this;
      this.children.push(element);
    }
  }
  replaceChildren(...elements) { this.children = []; this.append(...elements); }
  setAttribute(name, value) { this[name] = value; }
  focus() {}
}

const editor = new Element('form');
const visual = new Element('section');
const toggle = new Element('button');
const refresh = new Element('button');
const undo = new Element('button');
const list = new Element();
const status = new Element();
const body = new Element('textarea');
const format = new Element('select');
const indicator = new Element();
const controls = {
  '[data-visual-toggle]': toggle, '[data-visual-undo]': undo,
  '[data-visual-refresh]': refresh,
  '[data-visual-list]': list, '[data-visual-status]': status,
};
visual.querySelector = (selector) => controls[selector] ?? null;
editor.querySelector = (selector) => ({
  '[data-visual-blocks]': visual, '#edit-body': body, '#edit-body-format': format,
}[selector] ?? null);
editor.append(body, format, visual);
visual.append(toggle, refresh, undo, status, list);
body.maxLength = 200000;
format.value = 'structured';
const original = '# Titel\n\nText\nweitere Zeile\n\n'
  + ':::block faq {"frage":"Wie?","antwort":"Gut"}\n\n'
  + '```\n:::block faq {"frage":"Code","antwort":"Code"}\n```\n\n'
  + ':::block unbekannt {"unverändert":1}';
body.value = original;
let confirmResult = true;
const document = {
  querySelector(selector) {
    return { '[data-editor-form]': editor, '[data-editor-state]': indicator }[selector] ?? null;
  },
  querySelectorAll() { return []; },
  getElementById() { return null; },
  addEventListener() {},
  createElement(tag) { return new Element(tag); },
};
const context = { document, location: { hash: '' }, window: { addEventListener() {} }, Event, TextEncoder,
  confirm: () => confirmResult };
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8'), context);
const click = (element) => element.dispatchEvent(new Event('click', { bubbles: true }));
const input = (element, value) => {
  element.value = value;
  element.dispatchEvent(new Event('input', { bubbles: true }));
};

assert.equal(visual.hidden, false);
click(toggle);
assert.equal(body.value, original, 'Öffnen darf den Text nicht ändern');
assert.equal(list.children.length, 9);
assert.match(list.children[6].children[0].textContent, /Code/);
assert.equal(list.children[6].children[1].children[0].value,
  '```\n:::block faq {"frage":"Code","antwort":"Code"}\n```');
assert.equal(list.children[8].children[1].children[0].value, ':::block unbekannt {"unverändert":1}');

const question = list.children[4].children[1].children[0];
input(question, 'Neue Frage?');
assert.equal(body.value, original.replace('"frage":"Wie?"', '"frage":"Neue Frage?"'));
assert.match(indicator.textContent, /Ungespeicherte/);
click(undo);
assert.equal(body.value, original);

click(list.children[0].children[2].children[1]);
assert.equal(body.value, original.replace('# Titel\n\nText', '\n# Titel\nText'));
click(undo);
assert.equal(body.value, original);
click(list.children[0].children[2].children[2]);
assert.equal(body.value, original.replace('# Titel\n', '# Titel\n\nNeuer Text\n\n'));
assert.ok(list.children.some((group) => group.children[1]?.children[0]?.value === 'Neuer Text'));
click(undo);
assert.equal(body.value, original);
confirmResult = false;
click(list.children[0].children[2].children[3]);
assert.equal(body.value, original);
confirmResult = true;
click(list.children[0].children[2].children[3]);
assert.equal(body.value, original.slice('# Titel\n'.length));
click(undo);
assert.equal(body.value, original);

input(body, 'Extern geändert');
assert.equal(undo.hidden, true);
assert.equal(list.children[0].children[1].children[0].value, 'Extern geändert');
input(list.children[0].children[1].children[0], 'Extern geändert\n\n# Neuer Abschnitt');
click(refresh);
assert.equal(list.children.length, 3);
assert.match(list.children[2].children[0].textContent, /Überschrift/);
body.value = ':::block faq { "frage":"Nicht umformatiert", "antwort":"Ja" }';
editor.dispatchEvent(new Event('input', { bubbles: true }));
assert.equal(list.children[0].children[1].children[0].tagName, 'TEXTAREA');
assert.equal(body.value, ':::block faq { "frage":"Nicht umformatiert", "antwort":"Ja" }');
const hoursOriginal = ':::block opening-hours {"timezone":"Europe/Berlin",'
  + '"week":{"mon":[["08:00","12:00"]],"sun":[]},'
  + '"closures":[{"date":"2026-12-25","reason":"Feiertag"}],'
  + '"notices":[{"from":"2026-01-01T10:00:00+01:00","until":"2026-01-01T11:00:00+01:00","text":"Hinweis"}]}';
input(body, hoursOriginal);
assert.equal(body.value, hoursOriginal);
let hoursGroup = list.children[0];
const monday = hoursGroup.children[2].children[0];
const tuesday = hoursGroup.children[3].children[0];
input(monday, '08:00-12:00, 11:00-13:00');
const pendingSubmit = new Event('submit');
editor.dispatchEvent(pendingSubmit);
assert.equal(pendingSubmit.defaultPrevented, true, 'Nicht übernommene Eingaben dürfen nicht still verloren gehen');
confirmResult = false;
click(toggle);
assert.equal(list.hidden, false, 'Nicht übernommene Eingaben dürfen nicht ohne Bestätigung verworfen werden');
confirmResult = true;
click(hoursGroup.children[9]);
assert.equal(body.value, hoursOriginal, 'Überlappende Zeiten dürfen nicht übernommen werden');
assert.match(status.textContent, /Montag/);
input(monday, '08:00-12:00, 13:00-24:00');
input(tuesday, '09:00-10:00');
assert.equal(body.value, hoursOriginal, 'Eingaben dürfen erst nach Übernahme den Text ändern');
click(hoursGroup.children[9]);
assert.equal(body.value, hoursOriginal.replace(
  '"mon":[["08:00","12:00"]],"sun":[]',
  '"mon":[["08:00","12:00"],["13:00","24:00"]],"sun":[],"tue":[["09:00","10:00"]]',
));
assert.match(body.value, /"closures":/);
assert.match(body.value, /"notices":/);
const appliedSubmit = new Event('submit');
editor.dispatchEvent(appliedSubmit);
assert.equal(appliedSubmit.defaultPrevented, false);
click(undo);
assert.equal(body.value, hoursOriginal);
hoursGroup = list.children[0];
input(hoursGroup.children[2].children[0], Array.from({ length: 9 }, () => '08:00-09:00').join(', '));
click(hoursGroup.children[9]);
assert.equal(body.value, hoursOriginal);
assert.match(status.textContent, /acht/);
input(body, ':::block opening-hours { "timezone":"Europe/Berlin","week":{} }');
assert.match(status.textContent, /verworfen/);
assert.equal(list.children[0].children[1].children[0].tagName, 'TEXTAREA');
input(body, ':::block opening-hours {"timezone":"Europe/Berlin","week":{"holiday":[]}}');
assert.equal(list.children[0].children[1].children[0].tagName, 'TEXTAREA');
input(body, `${hoursOriginal}\n\n${hoursOriginal}`);
const firstHours = list.children[0];
const secondHours = list.children[2];
input(firstHours.children[2].children[0], '07:00-12:00');
input(secondHours.children[2].children[0], '09:00-12:00');
click(firstHours.children[9]);
const secondPendingSubmit = new Event('submit');
editor.dispatchEvent(secondPendingSubmit);
assert.equal(secondPendingSubmit.defaultPrevented, true, 'Andere Wochenpläne bleiben bis zur Übernahme ausstehend');
input(secondHours.children[2].children[0], '08:00-12:00');
const revertedSubmit = new Event('submit');
editor.dispatchEvent(revertedSubmit);
assert.equal(revertedSubmit.defaultPrevented, false);
input(secondHours.children[2].children[0], '09:00-12:00');
click(toggle);
assert.equal(list.hidden, true);
click(toggle);
assert.equal(list.children[2].children[2].children[0].value, '08:00-12:00',
  'Bestätigtes Verwerfen muss nicht übernommene Eingaben entfernen');
format.value = 'plain';
body.value = 'Wiederhergestellter Klartext';
editor.dispatchEvent(new Event('input', { bubbles: true }));
assert.equal(list.hidden, true);
assert.equal(body.value, 'Wiederhergestellter Klartext');
click(toggle);
assert.match(status.textContent, /Textformat/);

format.value = 'structured';
body.value = Array.from({ length: 500 }, (_, i) => `# ${i}`).join('\n');
click(toggle);
assert.equal(list.children.length, 500);
click(toggle);
body.value = Array.from({ length: 501 }, (_, i) => `# ${i}`).join('\n');
click(toggle);
assert.equal(list.hidden, true);
assert.match(status.textContent, /höchstens 500/);
body.value = 'ä'.repeat(100000);
click(toggle);
const largeInput = list.children[0].children[1].children[0];
input(largeInput, body.value + 'ö');
assert.equal(body.value.length, 100000);
assert.equal(largeInput.value, body.value);
assert.match(status.textContent, /Textumfang/);
// Typed list and manual references preserve exact JSON types and reject invalid visual edits.
const ids = ['a'.repeat(32), 'b'.repeat(32)];
const typed = ':::block teaser ' + JSON.stringify({title:'Selected',ids});
input(body, typed);
let group = list.children[0];
assert.equal(group.children[2].children[0].value, ids.join(', '));
input(group.children[2].children[0], ids.join(', ') + ', invalid');
assert.equal(body.value, typed);
const changedIds = [...ids].reverse();
input(group.children[2].children[0], changedIds.join(', '));
assert.equal(body.value, ':::block teaser ' + JSON.stringify({title:'Selected',ids:changedIds}));
const dyn = ':::block content-list ' + JSON.stringify({title:'Recent',type:'post',sort:'published_desc',limit:6});
input(body, dyn); group = list.children[0];
input(group.children[4].children[0], '13');
assert.equal(body.value, dyn);
input(group.children[4].children[0], '9');
assert.equal(body.value, dyn.replace('"limit":6','"limit":9'));
const gallery = ':::block gallery ' + JSON.stringify({title:'Gallery',ids});
input(body,gallery);group=list.children[0];
assert.equal(group.children[2].children[0].value,ids.join(', '));
input(group.children[2].children[0],changedIds.join(', '));
assert.equal(body.value,':::block gallery '+JSON.stringify({title:'Gallery',ids:changedIds}));
const auto=':::block related '+JSON.stringify({title:'Related',mode:'auto',source_id:ids[0],limit:6});
input(body,auto);group=list.children[0];
input(group.children[3].children[0], 'invalid');
assert.equal(body.value,auto);
input(group.children[3].children[0], ids[1]);
assert.equal(body.value,auto.replace(ids[0],ids[1]));
console.log('Visuelle Editor-Blocktests bestanden.');
