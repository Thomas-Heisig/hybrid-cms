const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');

class Element {
  constructor(tagName, text = '') {
    this.tagName = tagName.toUpperCase();
    this.textContent = text;
    this.children = [];
    this.dataset = {};
    this.attributes = {};
    this.listeners = {};
    this.hidden = false;
    this.value = '';
  }
  append(...children) {
    for (const child of children) {
      child.parent = this;
      this.children.push(child);
    }
  }
  insertBefore(child, reference) {
    if (child.parent) {
      child.parent.children.splice(child.parent.children.indexOf(child), 1);
    }
    child.parent = this;
    this.children.splice(this.children.indexOf(reference), 0, child);
  }
  before(child) { this.parent.insertBefore(child, this); }
  setAttribute(name, value) { this.attributes[name] = value; }
  getAttribute(name) { return this.attributes[name]; }
  hasAttribute(name) { return Object.hasOwn(this.attributes, name); }
  addEventListener(name, listener) { this.listeners[name] = listener; }
  dispatch(name, event = {}) {
    event.target ??= this;
    this.listeners[name]?.(event);
  }
  contains(element) { return this === element || this.children.some((child) => child.contains(element)); }
  querySelectorAll() { return []; }
  cloneNode() { return new Element(this.tagName, this.textContent); }
  focus() { this.focused = true; }
}

function panel(label, active = false) {
  const element = new Element('section');
  element.dataset.cmsTab = label;
  element.attributes['data-cms-tab'] = '';
  if (active) element.attributes['data-cms-tab-active'] = '';
  return element;
}

function setup(complexList = false, hash = '', pageSize = '', serverPaginated = false, itemCount = 12) {
  const first = panel('Grunddaten', true);
  const second = panel('Inhalt');
  const field = new Element('input');
  field.value = 'Entwurf';
  second.append(field);
  const group = new Element('div');
  group.dataset.cmsTabs = 'Editor';
  group.append(first, second);

  const container = new Element('ul');
  container.dataset.cmsPageSize = pageSize;
  if (serverPaginated) container.dataset.cmsServerPaginated = '';
  const items = Array.from({ length: itemCount }, (_, i) => new Element('li', `Eintrag ${i + 1}`));
  if (complexList) {
    items[0].querySelectorAll = (selector) => selector === 'input:not([type="hidden"]), textarea, select'
      ? [new Element('input'), new Element('input'), new Element('input')] : [];
  }
  container.append(...items);
  const parent = new Element('div');
  parent.append(container);
  const listeners = {};
  const document = {
    documentElement: { dataset: {} },
    body: { classList: {} },
    querySelector() { return null; },
    querySelectorAll(selector) {
      if (selector === '[data-cms-tabs]') return [group];
      if (selector === '[data-cms-paginate], .cms-main ul.content-list') return [container];
      return [];
    },
    createElement(tagName) { return new Element(tagName); },
    getElementById(id) { return [first, second].find((element) => element.id === id) || null; },
    addEventListener(name, listener) { listeners[name] = listener; },
  };
  vm.runInNewContext(script, {
    document, location: { hash },
    localStorage: { getItem() { return null; } },
    window: { addEventListener() {} }, queueMicrotask,
  });
  return { group, first, second, field, items, container, controls: parent.children[0], listeners };
}

test('tabs support keyboard navigation and preserve form values', () => {
  const { group, first, second, field } = setup();
  const [firstButton, secondButton] = group.children[0].children;
  assert.equal(first.hidden, false);
  assert.equal(second.hidden, true);
  let prevented = false;
  firstButton.dispatch('keydown', { key: 'ArrowRight', preventDefault() { prevented = true; } });
  assert.equal(prevented, true);
  assert.equal(second.hidden, false);
  assert.equal(secondButton.getAttribute('aria-selected'), 'true');
  assert.equal(secondButton.focused, true);
  assert.equal(field.value, 'Entwurf');
  firstButton.dispatch('click');
  assert.equal(first.hidden, false);
  assert.equal(field.value, 'Entwurf');
});

test('a fragment selects its target even when another tab is preferred', () => {
  const { first, second } = setup(false, '#cms-tab-2-panel');
  assert.equal(first.hidden, true);
  assert.equal(second.hidden, false);
});

test('invalid fields reveal their tab, and lists page and search loaded items', () => {
  const { first, second, field, items, controls, listeners } = setup();
  listeners.invalid({ target: field });
  assert.equal(first.hidden, true);
  assert.equal(second.hidden, false);
  const [search, previous, status, next] = controls.children;
  assert.equal(items.filter((item) => !item.hidden).length, 5);
  assert.equal(previous.disabled, true);
  next.dispatch('click');
  assert.equal(items[5].hidden, false);
  assert.equal(items[0].hidden, true);
  search.value = 'Eintrag 12';
  search.dispatch('input');
  assert.equal(items.filter((item) => !item.hidden).length, 1);
  assert.equal(items[11].hidden, false);
  assert.match(status.textContent, /^1 Einträge/);
  let prevented = false;
  search.dispatch('keydown', { key: 'Enter', preventDefault() { prevented = true; } });
  assert.equal(prevented, true);
});

test('lists with extensive forms show fewer items', () => {
  const { items, controls } = setup(true);
  assert.equal(items.filter((item) => !item.hidden).length, 2);
  controls.children[3].dispatch('click');
  assert.equal(items[2].hidden, false);
  assert.equal(items[0].hidden, true);
});

test('configured page size and reordered rows remain consistent across pages', () => {
  const { items, container, controls } = setup(true, '', '5');
  assert.equal(items.filter((item) => !item.hidden).length, 5);
  controls.children[3].dispatch('click');
  container.insertBefore(items[5], items[4]);
  container.dispatch('cms-list-reordered', { detail: items[5] });
  assert.equal(items[5].hidden, false);
  assert.equal(items[4].hidden, true);
  assert.match(controls.children[2].textContent, /Seite 1 von 3/);
  controls.children[3].dispatch('click');
  assert.equal(items[4].hidden, false);
  assert.equal(items[5].hidden, true);
});


test('server-paginated contents keep all 50 results visible without duplicate controls', () => {
  const { items, container, controls } = setup(false, '', '', true, 50);
  assert.equal(items.filter((item) => !item.hidden).length, 50);
  assert.equal(controls, container);
  const admin = fs.readFileSync(path.join(__dirname, '..', 'public', 'admin.php'), 'utf8');
  const review = fs.readFileSync(path.join(__dirname, '..', 'public', 'admin-review.php'), 'utf8');
  assert.match(admin, /<ul class="content-list" data-cms-server-paginated>/);
  assert.match(review, /<ul class="content-list" data-cms-server-paginated>/);
});
