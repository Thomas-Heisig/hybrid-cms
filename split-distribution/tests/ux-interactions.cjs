'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {installUxInteractions} = require('../public/assets/ux-interactions.js');
class FakeElement {
  constructor(){this.listeners={};this.attrs={};this.dataset={};this.textContent='';}
  addEventListener(name,fn){this.listeners[name]=fn;}
  emit(name,event={}){this.listeners[name]?.(event);}
  setAttribute(name,value){this.attrs[name]=value;}
  removeAttribute(name){delete this.attrs[name];}
  focus(options){this.focusOptions=options;}
  after(child){this.child=child;}
}
const summary=new FakeElement(), input=new FakeElement(), form=new FakeElement(), disclosure=new FakeElement();
disclosure.open=false;disclosure.classList={contains:name=>name==='atlas-search-disclosure'};
disclosure.querySelector=s=>s.includes('summary')?summary:s.includes('input')?input:form;
const root={querySelectorAll:s=>s.startsWith('details')?[disclosure]:[summary],createElement:()=>new FakeElement()};
const view=new FakeElement();let frame=null;view.requestAnimationFrame=fn=>{frame=fn;};
installUxInteractions(root,view);
assert.equal(disclosure.attrs['data-ux-revealed'],undefined,'closed page load must not animate');
assert.equal(input.focusOptions,undefined,'no autofocus on page load');
summary.emit('click');disclosure.open=true;frame();
assert.equal(disclosure.attrs['data-ux-revealed'],'');
assert.deepEqual(input.focusOptions,{preventScroll:true});
let prevented=false;disclosure.emit('keydown',{key:'Escape',preventDefault(){prevented=true;}});
assert.equal(prevented,true);assert.equal(disclosure.open,false);assert.deepEqual(summary.focusOptions,{preventScroll:true});
disclosure.emit('toggle');assert.equal(disclosure.attrs['data-ux-revealed'],undefined);
form.emit('submit',{defaultPrevented:true});assert.equal(form.attrs['aria-busy'],undefined);
form.emit('submit',{defaultPrevented:false});assert.equal(form.attrs['aria-busy'],'true');assert.equal(form.child.textContent,'Suche läuft …');
view.emit('pageshow');assert.equal(form.attrs['aria-busy'],undefined);assert.equal(form.child.textContent,'');
assert.equal(summary.attrs['data-ux-elastic'],'');
const css=fs.readFileSync(require('node:path').join(__dirname,'../public/assets/ux-interactions.css'),'utf8');
assert.match(css,/prefers-reduced-motion:no-preference/);assert.match(css,/prefers-reduced-motion:reduce/);
assert.match(css,/min-block-size:44px/);assert.doesNotMatch(css,/scroll-behavior\s*:\s*smooth|overscroll-behavior/);
console.log('UX interaction behavior tests passed.');