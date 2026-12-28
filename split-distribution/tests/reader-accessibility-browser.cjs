'use strict';
const assert=require('node:assert/strict');const fs=require('node:fs');const path=require('node:path');const os=require('node:os');const {spawn}=require('node:child_process');const {pathToFileURL}=require('node:url');
const project=fs.existsSync(path.join(__dirname,'..','core','themes'))?path.join(__dirname,'..'):path.join(__dirname,'..','..');
const assets=path.resolve(__dirname,'..','public','assets');
const chrome=process.env.CHROME_BIN||[path.join(process.env.ProgramFiles||'','Google/Chrome/Application/chrome.exe'),'/usr/bin/google-chrome','/usr/bin/chromium'].find(p=>fs.existsSync(p));
if(!chrome)throw Error('Chromium not installed (CHROME_BIN)');
const temporary=fs.mkdtempSync(path.join(os.tmpdir(),'cms-reader-browser-'));
const ids=fs.readdirSync(path.join(project,'core','themes')).filter(id=>fs.existsSync(path.join(project,'core','themes',id,'theme.css')));
let child=null;
const sleep=ms=>new Promise(r=>setTimeout(r,ms));let socket,seq=0;const inflight=new Map(),events=new Map();
async function stopBrowser(proc){
  if(!proc||proc.exitCode!==null||proc.signalCode!==null)return;
  const closed=new Promise(resolve=>proc.once('close',resolve));proc.kill();
  await Promise.race([closed,sleep(1500)]);
}
// Hosted CI can take longer to launch Chrome or briefly exhaust its shared memory.
// A fresh isolated profile and a readiness probe allow a bounded retry, never a skipped test.
async function launchBrowser(){
  const reports=[];
  for(let attempt=1;attempt<=2;attempt++){
    const profile=path.join(temporary,'profile-'+attempt);const portFile=path.join(profile,'DevToolsActivePort');
    let diagnostic='',spawnError='';
    child=spawn(chrome,['--headless=new','--disable-gpu','--disable-dev-shm-usage','--no-first-run','--no-default-browser-check','--disable-background-networking','--no-proxy-server','--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','--remote-debugging-address=127.0.0.1','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],{stdio:['ignore','ignore','pipe'],windowsHide:true});
    child.on('error',error=>{spawnError=error.message;});
    child.stderr.on('data',data=>{diagnostic=(diagnostic+String(data)).slice(-6000);});
    const deadline=Date.now()+25000;
    while(Date.now()<deadline&&!spawnError&&child.exitCode===null&&child.signalCode===null){
      if(fs.existsSync(portFile)){
        try{
          const [port]=fs.readFileSync(portFile,'utf8').trim().split(/\r?\n/);
          if(/^\d{1,5}$/.test(port)&&Number(port)>0&&Number(port)<=65535){
            const response=await fetch(`http://127.0.0.1:${port}/json/list`,{signal:AbortSignal.timeout(1000)});
            if(response.ok){const tabs=await response.json();const page=tabs.find(t=>t.type==='page'&&typeof t.webSocketDebuggerUrl==='string');if(page)return page.webSocketDebuggerUrl;}
          }
        }catch{/* Debug endpoint may be starting; keep probing within the bounded deadline. */}
      }
      await sleep(150);
    }
    reports.push(`Attempt ${attempt}: ${spawnError||`exit=${child.exitCode}, signal=${child.signalCode}`}${diagnostic?'\n'+diagnostic:''}`);
    await stopBrowser(child);child=null;
    if(attempt===1)await sleep(300);
  }
  throw Error('Browser did not start after two bounded attempts:\n'+reports.join('\n'));
}function rpc(method,params={}){return new Promise((resolve,reject)=>{const id=++seq;inflight.set(id,{resolve,reject});socket.send(JSON.stringify({id,method,params}));});}
function event(name){return new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(Error('Timeout '+name)),15000);events.set(name,data=>{clearTimeout(timer);resolve(data);});});}
async function ev(expression){const result=await rpc('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(result.exceptionDetails)throw Error(JSON.stringify(result.exceptionDetails));return result.result.value;}
async function nav(url){const ready=event('Page.loadEventFired');await rpc('Page.navigate',{url});await ready;}
const url=p=>pathToFileURL(p).href;
const prefs=['size','contrast','spacing','width','motion','links'];
const options={size:['100','125','150','200'],contrast:['normal','high'],spacing:['normal','wide'],width:['normal','narrow'],motion:['normal','off'],links:['normal','underline']};
const sample=`<a class="skip" href="#inhalt">Zum Inhalt springen</a><header class="header"><a class="brand" href="#inhalt">Musterwelt</a><div class="public-header-actions"><details class="reader-preferences reader-preferences--header" data-reader-preferences data-reader-site="qa" data-reader-default-size="100" data-reader-default-contrast="normal" hidden><summary aria-label="Lesedarstellung">Aa</summary><div class="reader-fields">${prefs.map(n=>`<label>${n}<select name="reader_${n}">${options[n].map(v=>`<option value="${v}">${v}</option>`).join('')}</select></label>`).join('')}<button data-reader-reset type="button">Zurücksetzen</button><p role="status" data-reader-status></p></div></details></div></header><main id="inhalt" tabindex="-1" class="starter-main"><article class="cms-reading-article"><h1>Musterbeitrag aus der Geschichte</h1><div class="cms-reading-body"><p id="sample">Ein längerer deutscher Text mit mehreren Wörtern und Sätzen über Geschichte, Kultur und Quellen. Ein <a href="#beleg" id="link">Quellenverweis</a> bleibt lesbar.</p><p id="beleg">Ein weiterer Absatz.</p></div></article></main>`;
(async()=>{try{
const target=await launchBrowser();socket=new WebSocket(target);await new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(Error('Browser WebSocket did not connect')),10000);socket.addEventListener('open',()=>{clearTimeout(timer);resolve();},{once:true});socket.addEventListener('error',error=>{clearTimeout(timer);reject(error);},{once:true});});socket.addEventListener('message',e=>{const x=JSON.parse(e.data);if(x.id&&inflight.has(x.id)){const req=inflight.get(x.id);inflight.delete(x.id);x.error?req.reject(Error(JSON.stringify(x.error))):req.resolve(x.result);}else if(events.has(x.method)){const fn=events.get(x.method);events.delete(x.method);fn(x.params);}});await rpc('Page.enable');await rpc('Runtime.enable');await rpc('Emulation.setDeviceMetricsOverride',{width:320,height:700,deviceScaleFactor:1,mobile:false});await rpc('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'}]});
for(const id of ids){const html=path.join(temporary,id+'.html');fs.writeFileSync(html,`<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="${url(path.join(assets,'public.css'))}"><link rel="stylesheet" href="${url(path.join(assets,'style.css'))}"><link rel="stylesheet" href="${url(path.join(project,'core','themes',id,'theme.css'))}"><link rel="stylesheet" href="${url(path.join(assets,'reader-preferences.css'))}"><script src="${url(path.join(assets,'reader-preferences.js'))}" defer></script></head><body class="starter split-public design-${id}">${sample}</body></html>`);await nav(url(html));
const result=await ev(`(()=>{const panel=document.querySelector('[data-reader-preferences]');panel.querySelector('[data-reader-reset]').click();const base=getComputedStyle(document.documentElement).fontSize;const baseText=getComputedStyle(document.querySelector('#sample')).fontSize;const set=(key,v)=>{const f=panel.querySelector('[name="reader_'+key+'"]');f.value=v;f.dispatchEvent(new Event('change'));};set('size','200');set('spacing','wide');set('width','narrow');set('links','underline');set('motion','off');set('contrast','high');const p=getComputedStyle(document.querySelector('#sample'));const actual=getComputedStyle(document.documentElement).fontSize;const link=getComputedStyle(document.querySelector('#link'));const bg=(n)=>{while(n){const parts=getComputedStyle(n).backgroundColor.match(/[\\d.]+/g).map(Number);if(parts.length===3||parts[3]===1)return parts;n=n.parentElement;}return [255,255,255];};const lum=rgb=>rgb.slice(0,3).map(v=>{v/=255;return v<=.04045?v/12.92:Math.pow((v+.055)/1.055,2.4);}).reduce((a,v,i)=>a+v*[.2126,.7152,.0722][i],0);const ratio=(c,n)=>{const a=lum(c.match(/[\\d.]+/g).map(Number)),b=lum(bg(n));return(Math.max(a,b)+.05)/(Math.min(a,b)+.05);};document.querySelector('.skip').click();return {base,actual,ratio:parseFloat(actual)/parseFloat(base),textRatio:parseFloat(p.fontSize)/parseFloat(baseText),line:parseFloat(p.lineHeight)/parseFloat(p.fontSize),letter:parseFloat(p.letterSpacing)/parseFloat(p.fontSize),word:parseFloat(p.wordSpacing)/parseFloat(p.fontSize),margin:parseFloat(p.marginBottom)/parseFloat(p.fontSize),link:link.textDecorationLine,contrast:ratio(p.color,document.querySelector('#sample')),linkContrast:ratio(link.color,document.querySelector('#link')),focus:document.activeElement.id,overflow:document.documentElement.scrollWidth-document.documentElement.clientWidth,scroll:getComputedStyle(document.documentElement).scrollBehavior};})()`);
assert.ok(result.ratio>=2&&result.textRatio>=1.99,`${id} reader font ${JSON.stringify(result)}`);assert.ok(result.line>=1.49&&result.letter>=.119&&result.word>=.159&&result.margin>=1.99,`${id} spacing ${JSON.stringify(result)}`);assert.match(result.link,/underline/);assert.ok(result.contrast>=4.5&&result.linkContrast>=4.5,`${id} contrast ${JSON.stringify(result)}`);assert.equal(result.focus,'inhalt');assert.equal(result.scroll,'auto');assert.ok(result.overflow<=1,`${id} overflow ${JSON.stringify(result)}`);console.log(`${id}: 320 CSS px, root 200%, text spacing, skip focus, link underline, reduced motion; no page overflow`);}
// Note: synthetic markup is a component test, not a compliance audit of all real pages.
}finally{socket?.close();await stopBrowser(child);try{fs.rmSync(temporary,{recursive:true,force:true,maxRetries:4,retryDelay:100});}catch{/* Chrome may still be releasing its private temporary profile. */}}})().catch(e=>{console.error(e);process.exitCode=1;});
