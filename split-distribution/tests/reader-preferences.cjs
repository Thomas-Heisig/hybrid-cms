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
  const size = field('size'), contrast = field('contrast'), reset = field('reset'), spacing=field('spacing'), width=field('width'), motion=field('motion'), links=field('links');
  const status = { textContent: '' };
  let saved = initial, accesses = [];
  const panel = { dataset: {readerSite:'test-site', ...config}, hidden: true, querySelector(selector) {
    return {'[name="reader_size"]':size, '[name="reader_contrast"]':contrast, '[name="reader_spacing"]':spacing, '[name="reader_width"]':width, '[name="reader_motion"]':motion, '[name="reader_links"]':links, '[data-reader-reset]':reset, '[data-reader-status]':status}[selector];
  }};
  const storage = {
    getItem(key) { accesses.push(key); if(blocked) throw Error(); return saved; },
    setItem(key, value) { accesses.push(key); if(blocked) throw Error(); saved = value; },
    removeItem(key) { accesses.push(key); if(blocked) throw Error(); saved = null; }
  };
  vm.runInNewContext(script, { document:{documentElement:root, querySelector:()=>panel}, localStorage:storage });
  return {root, size, contrast, spacing,width,motion,links,status, panel, accesses, saved:()=>saved, events};
}
test('default preserves theme; settings update independently, survive reload and reset', () => {
  let a = boot();
  assert.equal(a.panel.hidden, false);
  assert.deepEqual(a.root.dataset, {});
  a.size.value = '150'; a.events['size:change']();
  a.contrast.value = 'high'; a.events['contrast:change']();
  assert.equal(a.root.dataset.readerSize, '150');
  assert.equal(a.root.dataset.readerContrast, 'high');
  assert.deepEqual(JSON.parse(a.saved()), {size:'150',contrast:'high',spacing:'normal',width:'normal',motion:'normal',links:'normal'});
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
  for(const str of ['reader-preferences.js','reader-preferences.css','data-reader-preferences','aria-label="',"splitL('reader.title')",'data-reader-messages','reader-preferences--header','data-reader-default-size','data-reader-visible','name="reader_size"','name="reader_contrast"','data-reader-reset','aria-live="polite"']){
    assert.ok(php.includes(str),str);
  }
  assert.match(css, /html\[data-reader-size="150"\]\{font-size:150%\}/);
  assert.match(css, /@media\(forced-colors:active\)/);
  assert.match(css, /@media print/);
});

test('reader status uses validated locale messages with a safe German fallback',()=>{
  const a=boot(null,false,{readerMessages:JSON.stringify({adjusted:'Reading preferences updated.'})});
  a.size.value='125';a.events['size:change']();assert.equal(a.status.textContent,'Reading preferences updated.');
  const b=boot(null,false,{readerMessages:'{bad json'});
  b.size.value='125';b.events['size:change']();assert.equal(b.status.textContent,'Lesedarstellung angepasst.');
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
test('200 percent, text spacing, reading width, motion and links are opt-in and independently persisted',()=>{
  let a=boot();
  a.size.value='200';a.events['size:change']();
  a.spacing.value='wide';a.events['spacing:change']();
  a.width.value='narrow';a.events['width:change']();
  a.motion.value='off';a.events['motion:change']();
  a.links.value='underline';a.events['links:change']();
  assert.deepEqual(a.root.dataset,{readerSize:'200',readerSpacing:'wide',readerWidth:'narrow',readerMotion:'off',readerLinks:'underline'});
  a=boot(a.saved());assert.equal(a.size.value,'200');assert.equal(a.spacing.value,'wide');assert.equal(a.width.value,'narrow');assert.equal(a.links.value,'underline');assert.equal(a.motion.value,'off');
  a.events['reset:click']();assert.deepEqual(a.root.dataset,{});assert.equal(a.saved(),null);
  assert.match(css,/html\[data-reader-size="200"\]\{font-size:200%\}/);
  assert.match(css,/letter-spacing:\.12em!important;word-spacing:\.16em!important/);
  assert.match(css,/margin-block-end:2em!important/);
  assert.match(script,/localService===true/);
});
test('speech is only user initiated and never chooses nonlocal voices',()=>{
  const events={}, calls=[], root={dataset:{},lang:'de'};
  const field=(name)=>({value:'',addEventListener(ev,fn){events[name+':'+ev]=fn;}});
  const size=field('size'),contrast=field('contrast'),reset=field('reset'),play=field('play'),pause=field('pause'),stop=field('stop'),speech={hidden:true},status={textContent:''};
  const lookup={'[name="reader_size"]':size,'[name="reader_contrast"]':contrast,'[data-reader-reset]':reset,'[data-reader-status]':status,'[data-reader-speech]':speech,'[data-reader-read]':play,'[data-reader-pause]':pause,'[data-reader-stop]':stop};
  const panel={dataset:{readerSite:'x'},querySelector:s=>lookup[s],hidden:true};
  const node={closest:()=>false,querySelector:()=>false,getClientRects:()=>[1],innerText:'Ein Text'};
  const main={querySelector:()=>null,closest:()=>({lang:'de'}),querySelectorAll:()=>[node]};
  let voices=[{localService:false,lang:'de-DE'}];let voiceChanged;
  const synth={getVoices:()=>voices,addEventListener:(_,fn)=>voiceChanged=fn,speak:u=>calls.push(u),cancel:()=>calls.push('cancel'),pause:()=>calls.push('pause'),resume:()=>calls.push('resume')};
  vm.runInNewContext(script,{document:{documentElement:root,querySelector:s=>s==='[data-reader-preferences]'?panel:null,getElementById:()=>main},localStorage:{getItem:()=>null},speechSynthesis:synth,SpeechSynthesisUtterance:function(text){this.text=text;},window:{addEventListener(){}}});
  assert.equal(speech.hidden,true);assert.equal(calls.length,0);
  events['play:click']();assert.equal(calls.length,0);
  voices.push({localService:true,lang:'de-DE'});voiceChanged();assert.equal(speech.hidden,false);assert.equal(calls.length,0);
  events['play:click']();assert.equal(calls.at(-1).voice.localService,true);assert.equal(calls.at(-1).text,'Ein Text');
  events['pause:click']();assert.equal(calls.at(-1),'pause');events['pause:click']();assert.equal(calls.at(-1),'resume');events['stop:click']();assert.equal(calls.at(-1),'cancel');assert.equal(stop.disabled,true);
});
