const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');

function setup() {
  const listeners = {};
  const windowListeners = {};
  const progress = { hidden: true, value: 0 };
  const status = { textContent: '' };
  const button = { disabled: false };
  const input = {
    files: [{ name: 'eins.png', size: 100 }, { name: 'zwei.png', size: 300 }],
    disabled: false, value: 'files', multiple: false,
  };
  const label = { textContent: '' };
  const form = {
    action: { name: 'action', value: 'upload' },
    getAttribute(name) { return name === 'action' ? 'admin-media.php' : null; },
    querySelector(selector) {
      return { progress, '[data-upload-status]': status, 'button[type="submit"]': button,
        'input[type="file"]': input, '[data-upload-label]': label }[selector];
    },
    addEventListener(name, callback) { listeners[name] = callback; },
  };
  let request;
  class Request {
    constructor() {
      request = this;
      this.events = {};
      this.upload = { events: {}, addEventListener(name, callback) { this.events[name] = callback; } };
    }
    open(method, url) { this.method = method; this.url = url; }
    setRequestHeader(name, value) { this.header = [name, value]; }
    addEventListener(name, callback) { this.events[name] = callback; }
    send(data) { this.data = data; }
  }
  const document = {
    documentElement: { dataset: {} },
    querySelector(selector) { return selector === '[data-media-upload]' ? form : null; },
    querySelectorAll() { return []; },
    getElementById() { return null; },
    addEventListener() {},
  };
  const window = {
    location: { assign(url) { window.destination = url; } },
    addEventListener(name, callback) { windowListeners[name] = callback; },
  };
  vm.runInNewContext(script, {
    document, window, location: { hash: '' }, XMLHttpRequest: Request,
    FormData: class FormData {
      constructor(value) { this.form = value; }
      set(name, value, filename) { this.file = { name, value, filename }; }
    },
    localStorage: { getItem() { return null; } },
  });
  return {
    form, progress, status, button, input, window, windowListeners,
    submit() { listeners.submit({ preventDefault() {} }); return request; },
    currentRequest() { return request; },
  };
}

test('upload shows transfer progress and waits for server confirmation', () => {
  const page = setup();
  assert.equal(page.input.multiple, true);
  const request = page.submit();
  assert.equal(page.button.disabled, true);
  assert.equal(page.progress.hidden, false);
  assert.deepEqual(request.header, ['X-CMS-Upload-Progress', '1']);
  assert.equal(request.url, 'admin-media.php');
  assert.equal(request.data.file.filename, 'eins.png');
  request.upload.events.progress({ lengthComputable: true, loaded: 1, total: 2 });
  assert.equal(page.progress.value, 13);
  request.upload.events.load();
  assert.match(page.status.textContent, /geprüft und gespeichert/);
  assert.equal(page.window.destination, undefined);
  request.status = 204;
  request.events.load();
  const second = page.currentRequest();
  assert.notEqual(second, request);
  assert.equal(second.data.file.filename, 'zwei.png');
  assert.equal(page.window.destination, undefined);
  second.upload.events.progress({ lengthComputable: true, loaded: 1, total: 3 });
  assert.equal(page.progress.value, 50);
  second.status = 204;
  second.events.load();
  assert.equal(page.window.destination, 'admin-media.php');
});

test('unconfirmed and interrupted uploads warn before retrying', () => {
  for (const outcome of ['load', 'error']) {
    const page = setup();
    const request = page.submit();
    let warned = false;
    page.windowListeners.beforeunload({ preventDefault() { warned = true; } });
    assert.equal(warned, true);
    request.status = 204;
    request.events.load();
    const second = page.currentRequest();
    second.status = 403;
    second.events[outcome]();
    assert.equal(page.button.disabled, false);
    assert.equal(page.input.disabled, false);
    assert.equal(page.input.value, '');
    assert.match(page.status.textContent, /1 von 2 Dateien bestätigt/);
    assert.match(page.status.textContent, /erneuten Versuch/);
    assert.equal(page.window.destination, undefined);
  }
});

test('one confirmed upload opens its private metadata editor; arbitrary response IDs are ignored', () => {
  for (const id of ['a'.repeat(32), 'https://other.example.test/']) {
    const page = setup();
    page.input.files = [{ name: 'synthetic.png', size: 100 }];
    const request = page.submit();
    request.getResponseHeader = (name) => {
      assert.equal(name, 'X-CMS-Upload-Media-Id');
      return id;
    };
    request.status = 204;
    request.events.load();
    assert.equal(page.window.destination, /^[a-f0-9]{32}$/.test(id)
      ? 'admin-media.php?selected=' + id + '&tab=edit' : 'admin-media.php');
  }
});
