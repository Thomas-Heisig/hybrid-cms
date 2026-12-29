const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const script = fs.readFileSync(path.join(__dirname,'../public/assets/admin-experience.js'),'utf8');
function fixture(stored, storageThrows=false) {
  const first={open:true}, second={open:false}, guide={hidden:true}, body={dataset:{}};
  const values=[]; let change;
  const select={hidden:true,value:'standard',dataset:{preferenceKey:'fixture'},addEventListener:(name,fn)=>{assert.equal(name,'change');change=fn;}};
  const document={body,getElementById:id=>id==='cms-experience'?select:null,querySelectorAll:s=>s==='details[data-cms-advanced]'?[first,second]:[guide]};
  const localStorage={getItem:()=>{if(storageThrows)throw Error('disabled');return stored;},setItem:(k,v)=>{if(storageThrows)throw Error('disabled');values.push([k,v]);}};
  vm.runInNewContext(script,{document,localStorage});return {first,second,guide,body,select,values,set:v=>{select.value=v;change();}};
}
test('standard view retains existing open/closed state; user opts into guide or expert',()=>{
 const f=fixture(null);assert.equal(f.select.value,'standard');assert.equal(f.first.open,true);assert.equal(f.second.open,false);assert.equal(f.guide.hidden,true);
 f.set('guided');assert.equal(f.first.open,false);assert.equal(f.second.open,false);assert.equal(f.guide.hidden,false);assert.deepEqual(f.values,[['hybrid-admin-experience:fixture','guided']]);
 f.first.open=true;assert.equal(f.first.open,true); // user can always open technical details
 f.set('expert');assert.equal(f.first.open,true);assert.equal(f.second.open,true);assert.equal(f.guide.hidden,true);
 f.set('standard');assert.equal(f.first.open,true);assert.equal(f.second.open,false);
});
test('stored preference is site/user-scoped; no storage or invalid value is safe default',()=>{
 const f=fixture('guided');assert.equal(f.guide.hidden,false);assert.equal(f.body.dataset.cmsExperience,'guided');
 const g=fixture('unknown');assert.equal(g.body.dataset.cmsExperience,'standard');
 const h=fixture(null,true);assert.equal(h.select.value,'standard');h.set('expert');assert.equal(h.select.value,'expert');
});
test('builder activates own value after edit, explicit uncheck remains possible',()=>{
 const script=fs.readFileSync(path.join(__dirname,'../public/assets/theme-builder-authoring.js'),'utf8');
 const checkbox={checked:false}; const handlers={};
 const value={addEventListener:(event,fn)=>{handlers[event]=fn;}};
 const field={querySelector:q=>q.startsWith('input')?checkbox:value};
 vm.runInNewContext(script,{document:{querySelectorAll:()=>[field]}});
 assert.equal(checkbox.checked,false); handlers.input();assert.equal(checkbox.checked,true);
 checkbox.checked=false;assert.equal(checkbox.checked,false);
 handlers.change();assert.equal(checkbox.checked,true);
});
