const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', 'core', 'admin', 'admin.js'), 'utf8');

function setup(fetch) {
  const toggle = { hidden: true, listeners: {}, addEventListener(name, callback) { this.listeners[name] = callback; } };
  const frame = {
    hidden: true, removeAttribute(name) { if (name === 'srcdoc') delete this.srcdoc; },
  };
  const status = { textContent: '' };
  const live = {
    querySelector(selector) {
      return { '[data-live-preview-toggle]': toggle, '[data-live-preview-frame]': frame,
        '[data-live-preview-status]': status }[selector];
    },
  };
  const fields = Object.fromEntries(['csrf', 'content_id', 'version_no', 'title', 'summary', 'body', 'body_format']
    .map((name) => [name, { value: name }]));
  const editor = {
    dataset: {}, listeners: {},
    elements: { namedItem(name) { return fields[name] ?? null; } },
    querySelector(selector) { return selector === '[data-live-preview]' ? live : null; },
    addEventListener(name, callback) { (this.listeners[name] ??= []).push(callback); },
  };
  const document = {
    documentElement: { dataset: {} },
    querySelector(selector) { return selector === '[data-editor-form]' ? editor : null; },
    querySelectorAll() { return []; },
    getElementById() { return null; },
    addEventListener() {},
  };
  const timers = new Map();
  let nextTimer = 0;
  class FormData {
    constructor() { this.values = {}; }
    set(name, value) { this.values[name] = value; }
  }
  class AbortController {
    constructor() { this.signal = {}; }
    abort() { this.signal.aborted = true; }
  }
  vm.runInNewContext(script, {
    document, fetch, FormData, AbortController, location: { hash: '' },
    localStorage: { getItem() { return null; } },
    window: { addEventListener() {} },
    setTimeout(callback) { const id = ++nextTimer; timers.set(id, callback); return id; },
    clearTimeout(id) { timers.delete(id); },
  });
  return {
    toggle, frame, status, editor, fields,
    runTimer() { const [id, callback] = timers.entries().next().value; timers.delete(id); return callback(); },
    change() { editor.listeners.input.forEach((callback) => callback()); },
  };
}

test('live preview is opt-in, sends only text fields and renders in the isolated frame', async () => {
  let request;
  const page = setup(async (url, options) => {
    request = { url, options };
    return { ok: true, headers: { get: (name) => name==='x-cms-preview'?'unsaved-v1':'text/html; charset=UTF-8' },
      text: async () => '<html><head></head><body>Ungespeicherte Vorschau:</body></html>' };
  });
  assert.equal(page.toggle.hidden, false);
  assert.equal(page.frame.hidden, true);
  page.toggle.listeners.click();
  await page.runTimer();
  assert.equal(request.url, 'preview-unsaved.php');
  assert.equal(request.options.body.values.body, 'body');
  assert.equal(request.options.redirect, 'error');
  assert.equal(page.frame.hidden, false);
  assert.match(page.frame.srcdoc, /default-src 'none'/);
  assert.match(page.status.textContent, /nichts gespeichert/);
  page.toggle.listeners.click();
  assert.equal(page.frame.hidden, true);
  assert.equal(page.frame.srcdoc, undefined);
});

test('stale or failed previews never replace current content', async () => {
  let resolveFirst;
  let calls = 0;
  const page = setup(() => {
    calls++;
    if (calls === 1) return new Promise((resolve) => { resolveFirst = resolve; });
    return Promise.reject(new Error('offline'));
  });
  page.toggle.listeners.click();
  const pending = page.runTimer();
  page.change();
  resolveFirst({ ok: true, headers: { get: (name) => name==='x-cms-preview'?'unsaved-v1':'text/html' },
    text: async () => '<head></head>Ungespeicherte Vorschau:' });
  await pending;
  assert.equal(page.frame.hidden, true);
  await page.runTimer();
  assert.equal(page.frame.hidden, true);
  assert.match(page.status.textContent, /nicht verfügbar/);
});

test('valid pinned compatibility preview does not depend on translated notice text', async () => {
  const page=setup(async()=>({ok:true,headers:{get:(name)=>name==='x-cms-preview'?'unsaved-v1':'text/html; charset=UTF-8'},
    text:async()=>'<html><HEAD lang="de"></HEAD><body>Geschützte Vorschau der aktuellen Eingaben. Nicht gespeichert.</body></html>'}));
  page.toggle.listeners.click();await page.runTimer();
  assert.equal(page.frame.hidden,false);
  assert.match(page.frame.srcdoc,/HEAD lang="de"><meta http-equiv="Content-Security-Policy"/);
  assert.match(page.frame.srcdoc,/Geschützte Vorschau/);
  assert.match(page.frame.srcdoc,/form-action 'none'/);
});

test('rejects login, error, non-HTML or missing document head even with misleading content',async()=>{
  for(const [ok,marker,type,body] of [
    [true,null,'text/html','<head></head>Ungespeicherte Vorschau: Login'],
    [false,'unsaved-v1','text/html','<head></head>Forbidden'],
    [true,'unsaved-v1','application/json','<head></head>'],
    [true,'unsaved-v1','text/html','Unauthorized'],
  ]){
    const page=setup(async()=>({ok,headers:{get:(name)=>name==='x-cms-preview'?marker:type},text:async()=>body}));
    page.toggle.listeners.click();await page.runTimer();
    assert.equal(page.frame.hidden,true);assert.equal(page.frame.srcdoc,undefined);
    assert.match(page.status.textContent,/nicht verfügbar/);
  }
});
