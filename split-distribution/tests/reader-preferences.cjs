const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const script = fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'reader-preferences.js'), 'utf8');
const css = fs.readFileSync(path.join(__dirname, '..', 'public', 'assets', 'reader-preferences.css'), 'utf8');
function boot(initial = null, blocked = false, config = {}) {
  const events = {};
  const root = { dataset: {} };
  const field = (name) => ({ value: '', addEventListener(ev, fn) { events[name + ':' + ev] = fn; } });
  const size = field('size'), contrast = field('contrast'), reset = field('reset');
  const status = { textContent: '' };
  let saved = initial, accesses = [];
  const panel = { dataset: {readerSite:'test-site', ...config}, hidden: true, querySelector(selector) {
    return {'[name="reader_size"]':size, '[name="reader_contrast"]':contrast, '[data-reader-reset]':reset, '[data-reader-status]':status}[selector];
  }};
  const storage = {
    getItem(key) { accesses.push(key); if(blocked) throw Error(); return saved; },
    setItem(key, value) { accesses.push(key); if(blocked) throw Error(); saved = value; },
    removeItem(key) { accesses.push(key); if(blocked) throw Error(); saved = null; }
  };
  vm.runInNewContext(script, { document:{documentElement:root, querySelector:()=>panel}, localStorage:storage });
  return {root, size, contrast, status, panel, accesses, saved:()=>saved, events};
}
test('default preserves theme; settings update independently, survive reload and reset', () => {
  let a = boot();
  assert.equal(a.panel.hidden, false);
  assert.deepEqual(a.root.dataset, {});
  a.size.value = '150'; a.events['size:change']();
  a.contrast.value = 'high'; a.events['contrast:change']();
  assert.equal(a.root.dataset.readerSize, '150');
  assert.equal(a.root.dataset.readerContrast, 'high');
  assert.deepEqual(JSON.parse(a.saved()), {size:'150',contrast:'high'});
  assert.ok(a.accesses.every(key => key === 'hybrid-cms-reader-v1:test-site'));
  a = boot(a.saved());
  assert.equal(a.size.value,'150'); assert.equal(a.contrast.value,'high');
  a.events['reset:click']();
  assert.deepEqual(a.root.dataset,{});
  assert.equal(a.saved(),null);
});
test('invalid saved values and unavailable browser storage fail safely', () => {
  let a = boot('{"size":"<script>","contrast":"blue"}');
  assert.deepEqual(a.root.dataset,{});
  a = boot(null,true);
  a.size.value='125'; a.events['size:change']();
  assert.equal(a.root.dataset.readerSize,'125');
  assert.match(a.status.textContent,/Browser speichert sie nicht/);
});
test('public markup links local assets and native labelled controls', () => {
  const localCore = path.join(__dirname, '..', 'core','app','split-runtime.php');
  const php = fs.readFileSync(fs.existsSync(localCore) ? localCore : path.join(__dirname, '..', '..', 'core','app','split-runtime.php'),'utf8');
  for(const str of ['reader-preferences.js','reader-preferences.css','data-reader-preferences','aria-label="Lesedarstellung"','reader-preferences--header','data-reader-default-size','data-reader-visible','name="reader_size"','name="reader_contrast"','data-reader-reset','aria-live="polite"']){
    assert.ok(php.includes(str),str);
  }
  assert.match(css, /html\[data-reader-size="150"\]\{font-size:150%\}/);
  assert.match(css, /@media\(forced-colors:active\)/);
  assert.match(css, /@media print/);
});

test('theme defaults are applied and reset independently from visibility and browser override', () => {
  const config = {readerDefaultSize:'125',readerDefaultContrast:'high',readerVisible:'off'};
  const a = boot(null,false,config);
  assert.equal(a.panel.hidden,true);
  assert.equal(a.root.dataset.readerSize,'125');
  assert.equal(a.root.dataset.readerContrast,'high');
  const b = boot('{"size":"100","contrast":"normal"}',false,{...config,readerVisible:'on'});
  assert.equal(b.panel.hidden,false);
  assert.deepEqual(b.root.dataset,{});
  b.events['reset:click']();
  assert.equal(b.root.dataset.readerSize,'125');
  assert.equal(b.root.dataset.readerContrast,'high');
  assert.equal(b.saved(),null);
});