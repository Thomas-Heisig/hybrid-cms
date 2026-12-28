'use strict';
const fs=require('node:fs');const path=require('node:path');const cp=require('node:child_process');
const [base,fixture]=process.argv.slice(2);
if(!base?.startsWith('http://127.0.0.1:')||!fixture?.includes('cms-tablet-navigation-')||!fs.existsSync(path.join(fixture,'fixture-themes.json')))throw Error('Explicit isolated fixture required');
const browser=process.env.CMS_TEST_CHROME||['C:/Program Files/Google/Chrome/Application/chrome.exe','C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe','/usr/bin/google-chrome','/usr/bin/chromium'].find(fs.existsSync);if(!browser)throw Error('Set CMS_TEST_CHROME');
// The hosted runner can briefly exhaust shared memory. Keep the browser sandbox enabled,
// probe the actual local debug endpoint, and retry once with a fresh fixture-only profile.
let child=null;
const sleep=ms=>new Promise(r=>setTimeout(r,ms));let socket;let seq=0;const inflight=new Map(),events=new Map();
async function stopBrowser(proc){
  if(!proc||proc.exitCode!==null||proc.signalCode!==null)return;
  const closed=new Promise(resolve=>proc.once('close',resolve));proc.kill();
  await Promise.race([closed,sleep(1500)]);
}
async function launchBrowser(){
  const reports=[];
  for(let attempt=1;attempt<=2;attempt++){
    const profile=path.join(fixture,'chrome-profile-'+attempt),portFile=path.join(profile,'DevToolsActivePort');
    let diagnostic='',spawnError='';
    child=cp.spawn(browser,['--headless=new','--disable-gpu','--disable-dev-shm-usage','--disable-background-networking','--no-first-run','--no-default-browser-check','--remote-debugging-address=127.0.0.1','--remote-debugging-port=0',`--user-data-dir=${profile}`,'--no-proxy-server','--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','about:blank'],{stdio:['ignore','ignore','pipe'],windowsHide:true});
    child.on('error',error=>{spawnError=error.message;});
    child.stderr.on('data',data=>{diagnostic=(diagnostic+String(data)).slice(-6000);});
    const deadline=Date.now()+25000;
    while(Date.now()<deadline&&!spawnError&&child.exitCode===null&&child.signalCode===null){
      if(fs.existsSync(portFile)){
        try{
          const [port]=fs.readFileSync(portFile,'utf8').trim().split(/\r?\n/);
          if(/^\d{1,5}$/.test(port)&&Number(port)>0&&Number(port)<=65535){
            const response=await fetch(`http://127.0.0.1:${port}/json/list`,{signal:AbortSignal.timeout(1000)});
            if(response.ok){const tabs=await response.json();const page=tabs.find(x=>x.type==='page'&&typeof x.webSocketDebuggerUrl==='string');if(page)return page.webSocketDebuggerUrl;}
          }
        }catch{/* Debug endpoint may be starting; retry only within the bounded deadline. */}
      }
      await sleep(150);
    }
    reports.push(`Attempt ${attempt}: ${spawnError||`exit=${child.exitCode}, signal=${child.signalCode}`}${diagnostic?'\n'+diagnostic:''}`);
    await stopBrowser(child);child=null;
    if(attempt===1)await sleep(300);
  }
  throw Error('Browser did not start after two bounded attempts:\n'+reports.join('\n'));
}
function rpc(method,params={}){return new Promise((resolve,reject)=>{const id=++seq;inflight.set(id,{resolve,reject});socket.send(JSON.stringify({id,method,params}));});}
function waitEvent(name){return new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(Error(`Timeout ${name}`)),20000);events.set(name,data=>{clearTimeout(timer);resolve(data);});});}
async function navigate(url){const event=waitEvent('Page.loadEventFired');await rpc('Page.navigate',{url});await event;}
async function evaluate(expression){const result=await rpc('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(result.exceptionDetails)throw Error(JSON.stringify(result.exceptionDetails));return result.result.value;}
(async()=>{try{
const target=await launchBrowser();socket=new WebSocket(target);await new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(Error('Browser WebSocket did not connect')),10000);socket.addEventListener('open',()=>{clearTimeout(timer);resolve();},{once:true});socket.addEventListener('error',error=>{clearTimeout(timer);reject(error);},{once:true});});socket.addEventListener('message',e=>{const x=JSON.parse(e.data);if(x.id&&inflight.has(x.id)){const req=inflight.get(x.id);inflight.delete(x.id);x.error?req.reject(Error(JSON.stringify(x.error))):req.resolve(x.result);}else if(events.has(x.method)){const fn=events.get(x.method);events.delete(x.method);fn(x.params);}});
await rpc('Page.enable');await rpc('Runtime.enable');await rpc('Network.enable');await rpc('Network.setCacheDisabled',{cacheDisabled:true});await rpc('Emulation.setDeviceMetricsOverride',{width:1200,height:780,deviceScaleFactor:1,mobile:false});await rpc('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'},{name:'prefers-color-scheme',value:'light'}]});
const meta=JSON.parse(fs.readFileSync(path.join(fixture,'fixture-themes.json'),'utf8'));
const id='heimatatlas';fs.writeFileSync(path.join(fixture,'content-data/site-config/theme-selection.json'),JSON.stringify({schema_version:3,site_id:'preview-test',theme_id:id,previous_theme_id:null,activated_at:'2024-01-01T10:00:00Z',actor_id:meta.actor,pending_change:null}));
const configPath=path.join(fixture,'content-data/site-config/website-elements.json');const config=JSON.parse(fs.readFileSync(configPath,'utf8'));
for(const route of ["index.php","suche.php","index.php?ansicht=themen"]){for(const width of [768,820,834,1024,1180,1181,1194,1280,1366,1440]){
await rpc("Emulation.setDeviceMetricsOverride",{width,height:900,deviceScaleFactor:1,mobile:false});await navigate(base+route);await evaluate("document.fonts.ready.then(()=>true)");
for(const size of ["100","125","150","200"]){await evaluate("document.documentElement.dataset.readerSize="+JSON.stringify(size));await sleep(100); const result=await evaluate(`(()=>{const h=document.querySelector(".header"),desktop=h.querySelector(".atlas-desktop-menu"),nav=desktop.querySelector(".public-nav"),brand=h.querySelector(".brand"),actions=h.querySelector(".public-header-actions"),mobile=h.querySelector(".atlas-mobile-menu"),summary=mobile.querySelector("summary");const r=e=>{const x=e.getBoundingClientRect();return {left:Math.round(x.left),right:Math.round(x.right),top:Math.round(x.top),bottom:Math.round(x.bottom),width:Math.round(x.width),height:Math.round(x.height)}};const visible=e=>getComputedStyle(e).display!=="none";const range=e=>{const a=document.createRange();a.selectNodeContents(e);return new Set([...a.getClientRects()].filter(x=>x.width>0).map(x=>Math.round(x.top))).size};const links=[...nav.children];const hbox=r(h);let d={width:innerWidth,scroll:document.documentElement.scrollWidth,brand:r(brand),header:hbox,nav:r(nav),actions:r(actions),desktop:visible(desktop),mobile:visible(mobile),links:links.map(e=>({label:e.querySelector(":scope > a")?.textContent||e.textContent,lines:range(e.querySelector(":scope > a")||e),...r(e)}))};if(d.mobile){summary.click();d.open=mobile.open;d.openCount=[...mobile.querySelectorAll("nav > a,nav > .website-nav-item")].filter(e=>e.getBoundingClientRect().width>0).length;const menuBox=mobile.querySelector("nav").getBoundingClientRect();d.menuFits=menuBox.left>=-1&&menuBox.right<=document.documentElement.clientWidth+1;summary.click();d.closed=!mobile.open}const search=h.querySelector(".atlas-search-disclosure"),searchSummary=search.querySelector("summary");searchSummary.click();const sb=search.querySelector("form").getBoundingClientRect();d.searchFits=search.open&&sb.left>=-1&&sb.right<=document.documentElement.clientWidth+1;searchSummary.click();return d})()`);
if(!result || result.brand.right>result.actions.left+1)throw Error("Header overlaps "+JSON.stringify(result));{if(result.mobile===result.desktop||result.scroll>width+1)throw Error(JSON.stringify(result));if(result.desktop&&(result.links.some(x=>x.left<result.brand.right-1||x.right>result.actions.left+1)||Math.max(...result.links.map(x=>x.top))-Math.min(...result.links.map(x=>x.top))>8))throw Error("desktop wraps "+JSON.stringify(result));if(!result.searchFits)throw Error("search unavailable "+JSON.stringify(result));if(result.mobile&&(!result.open||!result.closed||!result.menuFits||result.openCount!==6||result.actions.top>=result.brand.bottom))throw Error("mobile menu fails "+JSON.stringify(result))} console.log(route+" "+width+"px "+size+"%: "+(result.mobile?"complete compact menu":"single-line desktop menu")+", search visible and no horizontal overflow");
}}}
const wide={...config,navigation:config.navigation.map(item=>item.target==="route:sources"?{...item,label:"Quellen und Medien – Historische Bilder und Dokumente aus dem digitalen regionalen Archiv"}:item)};
fs.writeFileSync(configPath,JSON.stringify(wide));
await rpc("Emulation.setDeviceMetricsOverride",{width:1440,height:900,deviceScaleFactor:1,mobile:false});await navigate(base+"index.php");await sleep(150);
const long=await evaluate(`(()=>{const h=document.querySelector(".header");return {compact:h.hasAttribute("data-nav-compact"),desktop:getComputedStyle(h.querySelector(".atlas-desktop-menu")).display,mobile:getComputedStyle(h.querySelector(".atlas-mobile-menu")).display,spill:document.documentElement.scrollWidth>innerWidth}})()`);
if(!long.compact||long.desktop!=="none"||long.mobile==="none"||long.spill)throw Error("Long configured menu did not collapse "+JSON.stringify(long));
console.log("1440px long CMS navigation: automatic compact fallback, no overlap");
}finally{socket?.close();await stopBrowser(child);}})().catch(e=>{console.error(e);process.exitCode=1;});