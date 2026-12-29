const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const script = fs.readFileSync(path.join(__dirname, '../public/assets/website-branding.js'),'utf8');
function fixture(labelValue,presetValue,urlValue) {
    const control={hidden:true};
    const options=[{value:'',dataset:{}},{value:'Facebook',dataset:{example:'https://www.facebook.com/…'}},{value:'X',dataset:{example:'https://x.com/…'}}];
    const handlers={};
    const preset={value:presetValue,options,get selectedOptions(){return [options.find(o=>o.value===this.value)];},addEventListener:(type,fn)=>{handlers['preset-'+type]=fn;}};
    let dispatched=0;
    const label={value:labelValue,addEventListener:(type,fn)=>{handlers['label-'+type]=fn;},dispatchEvent:()=>{dispatched++;handlers['label-input']?.();}};
    const url={value:urlValue,placeholder:''};const selectors={'[data-social-preset-control]':control,'[data-social-preset]':preset,'[data-social-label]':label,'[data-social-url]':url};
    vm.runInNewContext(script,{document:{querySelectorAll:()=>[{querySelector:s=>selectors[s]}]},Event:class{}});
    return {control,preset,label,url,choose(v){preset.value=v;handlers['preset-change']();},rename(v){label.value=v;handlers['label-input']();},dispatched:()=>dispatched};
}
test('preset initialization preserves a custom name and full existing URL',()=>{
 const f=fixture('Facebook der Gemeinde','','https://example.org/team');
 assert.equal(f.control.hidden,false);assert.equal(f.label.value,'Facebook der Gemeinde');assert.equal(f.url.value,'https://example.org/team');assert.equal(f.dispatched(),0);
});
test('explicit platform preset fills only editable name and HTTPS example, not URL',()=>{
 const f=fixture('','','');f.choose('X');
 assert.equal(f.label.value,'X');assert.equal(f.url.value,'');assert.equal(f.url.placeholder,'https://x.com/…');assert.equal(f.dispatched(),1);
 f.url.value='https://x.com/test';f.rename('My account');assert.equal(f.preset.value,'');assert.equal(f.url.value,'https://x.com/test');
 f.choose('');assert.equal(f.label.value,'My account');assert.equal(f.url.value,'https://x.com/test');
});
