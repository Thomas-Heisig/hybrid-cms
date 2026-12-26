const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');
const key = 'hybrid-cms-admin-sidebar';

function loadPage(storage, unavailable = false) {
  const classes = new Set();
  const attributes = {};
  const listeners = {};
  const button = {
    hidden: true,
    setAttribute(name, value) { attributes[name] = value; },
    addEventListener(name, listener) { listeners[name] = listener; },
  };
  const classList = {
    contains(name) { return classes.has(name); },
    toggle(name, force) {
      const active = force === undefined ? !classes.has(name) : force;
      if (active) classes.add(name); else classes.delete(name);
      return active;
    },
  };
  const localStorage = {
    getItem(name) {
      if (unavailable) throw new Error('Storage unavailable');
      return storage.get(name) ?? null;
    },
    setItem(name, value) {
      if (unavailable) throw new Error('Storage unavailable');
      storage.set(name, value);
    },
  };
  const document = {
    documentElement: { dataset: {} },
    body: { classList },
    querySelector(selector) { return selector === '.cms-sidebar-toggle' ? button : null; },
    querySelectorAll() { return []; },
    getElementById() { return null; },
    addEventListener() {},
  };
  vm.runInNewContext(script, {
    document, localStorage, location: { hash: '' },
    window: { addEventListener() {} },
  });
  return { button, attributes, classList, click: () => listeners.click() };
}

test('sidebar choice survives navigation and can be reversed', () => {
  const storage = new Map();
  let page = loadPage(storage);
  assert.equal(page.classList.contains('cms-nav-collapsed'), false);
  assert.equal(page.attributes['aria-label'], 'Seitenleiste einklappen');
  page.click();
  assert.equal(storage.get(key), 'collapsed');
  page = loadPage(storage);
  assert.equal(page.classList.contains('cms-nav-collapsed'), true);
  assert.equal(page.attributes['aria-pressed'], 'true');
  assert.equal(page.attributes['aria-label'], 'Seitenleiste ausklappen');
  page.click();
  assert.equal(storage.get(key), 'expanded');
  assert.equal(loadPage(storage).classList.contains('cms-nav-collapsed'), false);
});

test('sidebar remains usable and indicates when storage is unavailable', () => {
  const page = loadPage(new Map(), true);
  assert.equal(page.classList.contains('cms-nav-collapsed'), false);
  assert.equal(page.button.title, 'Einstellung gilt nur für diese Seite');
  page.click();
  assert.equal(page.classList.contains('cms-nav-collapsed'), true);
  assert.equal(page.attributes['aria-pressed'], 'true');
});
