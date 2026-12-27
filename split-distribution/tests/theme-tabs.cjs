const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const panels = [{ hidden: false }, { hidden: false }];
const buttons = panels.map((_, index) => ({
  attributes: { 'aria-controls': `panel-${index}` },
  events: {},
  setAttribute(name, value) { this.attributes[name] = value; },
  getAttribute(name) { return this.attributes[name]; },
  addEventListener(name, callback) { this.events[name] = callback; },
  focus() { this.focused = true; },
}));
const tabs = { hidden: true, querySelectorAll: () => buttons };
const document = {
  querySelector: (selector) => selector === '.theme-tabs' ? tabs : null,
  getElementById: (id) => panels[Number(id.split('-')[1])],
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'theme-tabs.js'), 'utf8'),
  { document });
assert.equal(tabs.hidden, false);
assert.equal(buttons[0].attributes['aria-selected'], 'true');
assert.equal(panels[0].hidden, false);
assert.equal(panels[1].hidden, true);
buttons[0].events.keydown({ key: 'ArrowRight', preventDefault() {} });
assert.equal(buttons[1].attributes['aria-selected'], 'true');
assert.equal(buttons[1].focused, true);
assert.equal(panels[0].hidden, true);
assert.equal(panels[1].hidden, false);

const profileEvents = {};
const profileValues = {
  accent: { value: '', events: [], dispatchEvent(event) { this.events.push(event.type); } },
  background: { value: '', events: [], dispatchEvent(event) { this.events.push(event.type); } },
};
const profileEnabled = {
  accent: { checked: false, events: [], dispatchEvent(event) { this.events.push(event.type); } },
  background: { checked: false, events: [], dispatchEvent(event) { this.events.push(event.type); } },
};
const profileForm = { elements: { namedItem(name) {
  const match = /^values\[(accent|background)\]$/.exec(name);
  if (match) return profileValues[match[1]];
  const enabled = /^custom\[(accent|background)\]$/.exec(name);
  return enabled ? profileEnabled[enabled[1]] : null;
} } };
const profile = {
  selectedOptions: [{ dataset: { accent: '#21472d', background: '#f5f0e7' } }],
  closest: () => profileForm,
  addEventListener(name, callback) { profileEvents[name] = callback; },
};
const emptyTabs = { hidden: true, querySelectorAll: () => [] };
const profileDocument = {
  querySelector: (selector) => selector === '.theme-tabs' ? emptyTabs
    : selector === '[data-theme-color-profile]' ? profile : null,
};
class TestEvent {
  constructor(type, options) { this.type = type; this.bubbles = options.bubbles; }
}
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'theme-tabs.js'), 'utf8'),
  { document: profileDocument, Event: TestEvent });
profileEvents.change();
for (const name of ['accent', 'background']) {
  assert.equal(profileValues[name].value, profile.selectedOptions[0].dataset[name]);
  assert.equal(profileEnabled[name].checked, true);
  assert.deepEqual(profileValues[name].events, ['input']);
  assert.deepEqual(profileEnabled[name].events, ['change']);
}
console.log('Theme-Tab-Tests bestanden.');
