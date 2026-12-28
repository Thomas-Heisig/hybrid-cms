const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');

function setup(storage = new Map(), version = '1') {
  const controls = {
    toggle: button(), restore: button(), show: button(), remove: button(),
    status: { textContent: '' }, content: { hidden: true, textContent: '' },
  };
  controls.restore.hidden = controls.show.hidden = controls.remove.hidden = true;
  const backup = {
    hidden: true,
    querySelector(selector) {
      return {
        '[data-editor-backup-toggle]': controls.toggle, '[data-editor-backup-restore]': controls.restore,
        '[data-editor-backup-show]': controls.show, '[data-editor-backup-delete]': controls.remove,
        '[data-editor-backup-status]': controls.status, '[data-editor-backup-content]': controls.content,
      }[selector];
    },
  };
  const title = { name: 'title', tagName: 'INPUT', type: 'text', value: 'Original' };
  const body = { name: 'body', tagName: 'TEXTAREA', type: 'textarea', value: 'Text' };
  const check = { name: 'fields[important]', tagName: 'INPUT', type: 'checkbox', checked: false };
  const options = [{ value: 'a', selected: true }, { value: 'b', selected: false }];
  const select = {
    name: 'media_ids[]', tagName: 'SELECT', type: 'select-multiple', multiple: true, options,
    get selectedOptions() { return this.options.filter((option) => option.selected); },
    append(option) { this.options.push(option); },
  };
  const versionField = { name: 'version_no', tagName: 'INPUT', type: 'hidden', value: version };
  const csrf = { name: 'csrf', tagName: 'INPUT', type: 'hidden', value: 'private-token' };
  const mediaSearch = { name: 'media_search', tagName: 'INPUT', type: 'search', value: 'Browse only', dataset: { editorUiOnly: 'true' } };
  const elements = [title, body, check, select, versionField, csrf, mediaSearch];
  elements.namedItem = (name) => elements.find((field) => field.name === name);
  const editor = {
    dataset: { editorBackupKey: 'site:user:content' }, elements, listeners: {},
    querySelector(selector) { return selector === '[data-editor-backup]' ? backup : null; },
    addEventListener(name, callback) { (this.listeners[name] ??= []).push(callback); },
    dispatchEvent(event) { (this.listeners[event.type] ?? []).forEach((callback) => callback(event)); },
  };
  const document = {
    documentElement: { dataset: {} },
    querySelector(selector) { return selector === '[data-editor-form]' ? editor : null; },
    querySelectorAll() { return []; },
    getElementById() { return null; },
    createElement() { return {}; },
    addEventListener() {},
  };
  const timers = new Map();
  let nextTimer = 0;
  const windowListeners = {};
  class Event { constructor(type) { this.type = type; } }
  vm.runInNewContext(script, {
    document, Event, location: { hash: '' }, confirm: () => true,
    localStorage: { getItem() { return null; } },
    sessionStorage: {
      getItem(key) { return storage.get(key) ?? null; },
      setItem(key, value) { storage.set(key, value); },
      removeItem(key) { storage.delete(key); },
    },
    window: { addEventListener(name, callback) { (windowListeners[name] ??= []).push(callback); } },
    setTimeout(callback) { const id = ++nextTimer; timers.set(id, callback); return id; },
    clearTimeout(id) { timers.delete(id); },
  });
  return {
    controls, backup, title, body, check, options, editor, storage,
    input() { editor.dispatchEvent(new Event('input')); },
    flush() { for (const [id, callback] of [...timers]) { timers.delete(id); callback(); } },
    unload() { (windowListeners.beforeunload ?? []).forEach((callback) => callback({ preventDefault() {} })); },
  };
}

function button() {
  return { hidden: false, disabled: false, listeners: {},
    addEventListener(name, callback) { this.listeners[name] = callback; },
    click() { this.listeners.click(); } };
}

test('tab backup is opt-in and restores the complete editor form explicitly', () => {
  const first = setup();
  first.title.value = 'Geändert';
  first.input();
  first.flush();
  assert.equal(first.storage.size, 0);
  first.controls.toggle.click();
  first.check.checked = true;
  first.options[1].selected = true;
  first.input();
  first.flush();
  const raw = first.storage.get('hybrid-cms-editor-backup:site:user:content');
  assert.match(raw, /Geändert/);
  assert.doesNotMatch(raw, /private-token|media_search|Browse only/);
  const second = setup(first.storage);
  assert.equal(second.controls.restore.hidden, false);
  second.title.value = 'Nicht überschreiben';
  second.input();
  second.flush();
  assert.equal(first.storage.get('hybrid-cms-editor-backup:site:user:content'), raw);
  second.controls.restore.click();
  assert.equal(second.title.value, 'Geändert');
  assert.equal(second.check.checked, true);
  assert.equal(second.options[1].selected, true);
  assert.match(second.controls.status.textContent, /Server speichern/);
});

test('a backup from another version is viewable but cannot be restored automatically', () => {
  const first = setup();
  first.controls.toggle.click();
  first.flush();
  const second = setup(first.storage, '2');
  assert.equal(second.controls.restore.hidden, true);
  assert.equal(second.controls.show.hidden, false);
  second.controls.show.click();
  assert.match(second.controls.content.textContent, /Original/);
  second.controls.remove.click();
  assert.equal(first.storage.has('hybrid-cms-editor-backup:site:user:content'), false);
});

test('restoring explicitly saved media outside the current result page retains its ID', () => {
  const id = '1234567890abcdef1234567890abcdef';
  const first = setup();
  first.options.push({ value: id, selected: true });
  first.controls.toggle.click();
  first.flush();
  const second = setup(first.storage);
  second.controls.restore.click();
  assert.equal(second.options.find((option) => option.value === id)?.selected, true);
  assert.match(second.controls.status.textContent, /Server speichern/);
});