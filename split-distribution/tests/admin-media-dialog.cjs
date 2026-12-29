const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');

class Element {
  constructor() {
    this.listeners = {};
    this.children = [];
    this.dataset = {};
    this.hidden = false;
    this.parentNode = null;
    this.open = false;
  }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  setAttribute(name, value) { (this.attributes ??= {})[name] = value; }
  append(child) {
    child.parentNode?.removeChild(child);
    this.children.push(child);
    child.parentNode = this;
  }
  insertBefore(child, reference) {
    child.parentNode?.removeChild(child);
    const index = this.children.indexOf(reference);
    this.children.splice(index, 0, child);
    child.parentNode = this;
  }
  removeChild(child) {
    const index = this.children.indexOf(child);
    if (index >= 0) this.children.splice(index, 1);
    child.parentNode = null;
  }
  remove() { this.parentNode?.removeChild(this); }
  closest(selector) { return selector === '[data-media-card]' ? this.card : null; }
  focus() { this.focused = true; }
  querySelector(selector) { return this.matches?.[selector] ?? null; }
  querySelectorAll(selector) { return this.matches?.[selector] ?? []; }
  click() { this.listeners.click?.({ target: this }); }
}

function setup(supported = true, initialTab = '') {
  const dialogTitle = new Element();
  const dialogContent = new Element();
  const close = new Element();
  const dialog = new Element();
  dialog.matches = {
    '[data-media-dialog-title]': dialogTitle,
    '[data-media-dialog-content]': dialogContent,
    '[data-media-dialog-close]': close,
  };
  if (supported) {
    dialog.showModal = () => { dialog.open = true; };
    dialog.close = () => {
      dialog.open = false;
      dialog.listeners.close?.({ target: dialog });
    };
  }

  const title = new Element();
  title.textContent = 'Beispielbild';
  const details = new Element();
  const card = new Element();
  card.append(details);
  card.querySelector = (selector) => ({
    h2: title,
    '[data-media-details]': details,
  })[selector] ?? null;
  const opener = new Element();
  opener.hidden = true;
  opener.card = card;
  const tabs = ['files', 'usage', 'edit'].map((name) => {
    const tab = new Element();
    tab.dataset.mediaTabButton = name;
    tab.hidden = true;
    return tab;
  });
  const panels = ['files', 'usage', 'edit'].map((name) => {
    const panel = new Element();
    panel.dataset.mediaTabPanel = name;
    return panel;
  });
  const tabSet = new Element();
  tabSet.dataset.mediaInitialTab = initialTab;
  tabSet.matches = {
    '[data-media-tab-button]': tabs,
    '[data-media-tab-panel]': panels,
  };
  const document = {
    documentElement: { dataset: {} },
    querySelector(selector) {
      if (selector === '[data-media-dialog]') return dialog;
      return null;
    },
    querySelectorAll(selector) {
      if (selector === '[data-media-dialog-open]') return [opener];
      if (selector === '[data-media-tabs]') return [tabSet];
      return [];
    },
    createComment() { return new Element(); },
    getElementById() { return null; },
    addEventListener() {},
  };
  vm.runInNewContext(script, {
    document,
    location: { hash: '', pathname: '/' },
    window: { addEventListener() {} },
    localStorage: { getItem() { return null; } },
    matchMedia: () => ({ matches: false }),
  });
  return { card, close, details, dialog, dialogContent, dialogTitle, opener, document, panels, tabs };
}

test('media details open in a dialog and return to the compact card on close', () => {
  const page = setup();
  assert.equal(page.opener.hidden, false);
  page.opener.click();
  assert.equal(page.dialog.open, true);
  assert.equal(page.dialogTitle.textContent, 'Beispielbild');
  assert.equal(page.details.open, true);
  assert.equal(page.details.parentNode, page.dialogContent);
  assert.equal(page.document.documentElement.dataset.mediaDialog, 'available');
  page.close.click();
  assert.equal(page.dialog.open, false);
  assert.equal(page.details.open, false);
  assert.equal(page.details.parentNode, page.card);
  assert.equal(page.dialogContent.children.length, 0);
  assert.equal(page.opener.focused, true);
});

test('dialog controls stay hidden when native dialogs are unavailable', () => {
  const page = setup(false);
  assert.equal(page.opener.hidden, true);
  assert.equal(page.details.parentNode, page.card);
  assert.equal(page.document.documentElement.dataset.mediaDialog, undefined);
  assert.equal(page.tabs[0].hidden, true);
  assert.equal(page.panels[0].hidden, false);
});

test('dialog tabs expose one panel and support keyboard navigation', () => {
  const page = setup();
  assert.equal(page.tabs[0].hidden, false);
  assert.equal(page.tabs[0].attributes['aria-selected'], 'true');
  assert.equal(page.panels[0].hidden, false);
  assert.equal(page.panels[1].hidden, true);
  let prevented = false;
  page.tabs[0].listeners.keydown({
    key: 'ArrowRight',
    preventDefault() { prevented = true; },
  });
  assert.equal(prevented, true);
  assert.equal(page.tabs[1].attributes['aria-selected'], 'true');
  assert.equal(page.panels[0].hidden, true);
  assert.equal(page.panels[1].hidden, false);
  assert.equal(page.tabs[1].focused, true);
});

test('an explicitly selected upload opens its edit tab without hiding keyboard navigation', () => {
  const page = setup(true, 'edit');
  assert.equal(page.tabs[2].attributes['aria-selected'], 'true');
  assert.equal(page.panels[2].hidden, false);
  assert.equal(page.panels[0].hidden, true);
  page.tabs[2].listeners.keydown({ key: 'Home', preventDefault() {} });
  assert.equal(page.tabs[0].attributes['aria-selected'], 'true');
  assert.equal(page.panels[0].hidden, false);
});
