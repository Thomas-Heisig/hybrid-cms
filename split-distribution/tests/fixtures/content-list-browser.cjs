'use strict';
const fs=require('node:fs');const path=require('node:path');const cp=require('node:child_process');
const [base,fixture]=process.argv.slice(2);
if(!base?.startsWith('http://127.0.0.1:')||!fixture?.includes('hybrid-cms-overview-')||!fs.existsSync(path.join(fixture,'sessions','sess_overviewadmin')))throw Error('Explicit isolated fixture required');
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

await rpc('Network.setCookie',{name:'PHPSESSID',value:'overviewadmin',url:base});
for (const width of [320,390,768,834,1024,1440]) {
  await rpc('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
  await navigate(base+'admin-content.php?ansicht=tabelle');
  const result=await evaluate(`(()=>{const table=document.querySelector('.cms-content-table'), region=table?.parentElement, row=table?.querySelector('tbody tr');
  if(!table||!region||!row)return {missing:true};
  const cells=[...row.cells];const textStyle=getComputedStyle(cells[0].querySelector('a')); const action=cells[6].querySelector('a');
  region.focus();const before=region.scrollLeft;region.scrollLeft=region.scrollWidth;
  const offenders=[...document.querySelectorAll('body *')].filter(e=>!region.contains(e)&&e.getBoundingClientRect().right>innerWidth+2&&e.getBoundingClientRect().width>0).slice(0,20).map(e=>[e.tagName,e.className?.baseVal??e.className,e.getBoundingClientRect().width,e.getBoundingClientRect().right]);
  return {offenders,viewport:innerWidth, document:document.documentElement.scrollWidth, region:region.clientWidth, table:table.offsetWidth,
    title:cells[0].getBoundingClientRect().width,actions:cells[6].getBoundingClientRect().width, wrap:textStyle.overflowWrap,
    header:getComputedStyle(table.querySelector('th')).whiteSpace,status:getComputedStyle(cells[1]).whiteSpace,
    action:getComputedStyle(action).whiteSpace,scroll:region.scrollLeft>before, focused:document.activeElement===region};
  })()`);
  if(result.missing||result.document>width+1||result.table<980||result.title<256||result.actions<192||
     result.wrap!=='break-word'||result.header!=='nowrap'||result.status!=='nowrap'||result.action!=='nowrap'||
     !result.focused||(result.table>result.region+2&&!result.scroll))throw Error(width+'px: '+JSON.stringify(result));
  console.log(width+'px: '+JSON.stringify(result));
}
// The diagnosis tabs are real routes, not JS-only controls. Inspect actual layout at phone,
// tablet and desktop widths with the already authenticated and isolated owner fixture.
for (const width of [390,768,1280]) {
  await rpc('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
  await navigate(base+'admin-site-check.php');
  const result=await evaluate(`(()=>{const nav=document.querySelector('nav.cms-diagnosis-tabs'), links=[...nav?.querySelectorAll('a')??[]];
  if(!nav)return {missing:true};const r=nav.getBoundingClientRect();
  const bounds=links.map(a=>{const b=a.getBoundingClientRect();return {href:a.getAttribute('href'),w:b.width,h:b.height,left:b.left,right:b.right,tab:a.tabIndex,current:a.getAttribute('aria-current')};});
  const style=getComputedStyle(nav);
  return {bounds,width:r.width,scroll:nav.scrollWidth,client:nav.clientWidth,left:r.left,right:r.right,wrap:style.flexWrap};
  })()`);
  if(result.missing||result.bounds.length!==6||result.bounds.filter(a=>a.current==='page').length!==1||
    result.wrap!=='wrap'||result.scroll>result.client+2||result.right>width+2||result.left<0||
    result.bounds.some(a=>a.h<44||a.w<=0||a.tab!==0||a.left<result.left-2||a.right>result.right+2))
    throw Error('Diagnosis '+width+'px: '+JSON.stringify(result));
  console.log('Diagnosis '+width+'px: '+JSON.stringify(result));
}
// Switch real navigation editor between list and tree; all fields remain submitted,
// including rows hidden by filtering or pagination. No fixture save is made.
for(const width of [390,1280]){
  await rpc('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
  await navigate(base+'admin-website.php');
  const result=await evaluate(`(()=>{const container=document.querySelector('[data-website-navigation]'),form=container?.closest('form');
  if(!container||!form)return {missing:true};const controls=container.parentElement.querySelector('.website-navigation-controls'),tree=container.parentElement.querySelector('.website-navigation-tree');
  const rows=[...container.children],mode=controls.querySelector('select'),size=controls.querySelectorAll('select')[1],search=controls.querySelector('input[type=search]');
  const fields=(row)=>[...row.querySelectorAll('input,select')];
  for(const [index,label,target,parent] of [[0,'Alpha','route:home',''],[1,'Bravo','route:search',''],[2,'Charlie','route:topics','route:home']]){
    const [l,t,p]=fields(rows[index]);l.value=label;t.value=target;p.value=parent;
  }
  const snapshot=()=>JSON.stringify([...new FormData(form)].filter(([k])=>k.startsWith('navigation[')));
  const before=snapshot(), change=(c,v)=>{c.value=v;c.dispatchEvent(new Event('change',{bubbles:true}));};
  change(size,'all');const all=rows.filter(row=>!row.hidden).length;
  change(mode,'tree');const nested=tree.querySelector('ul ul button')?.textContent;
  const unchangedTree=before===snapshot();tree.querySelector('ul ul button').click();
  const childEditable=!rows[2].hidden&&rows.filter(row=>!row.hidden).length===1&&document.activeElement===fields(rows[2])[0];
  const moveDelete=!!rows[2].querySelector('[data-website-move=up]:not([hidden])')&&!!rows[2].querySelector('[data-website-clear]:not([hidden])');
  search.value='Charlie';search.dispatchEvent(new Event('input',{bubbles:true}));
  const hierarchyRetained=tree.textContent.includes('Alpha')&&tree.textContent.includes('Charlie')&&!tree.textContent.includes('Bravo');
  change(mode,'list');const filtered=rows.filter(row=>!row.hidden).length;
  search.value='';search.dispatchEvent(new Event('input',{bubbles:true}));change(size,'10');
  const ten=rows.filter(row=>!row.hidden).length,unchanged=before===snapshot();
  const bounds=controls.getBoundingClientRect();
  return {all,nested,unchangedTree,childEditable,moveDelete,hierarchyRetained,filtered,ten,unchanged,width:bounds.width,scroll:controls.scrollWidth,client:controls.clientWidth};
  })()`);
  if(result.missing||result.all!==40||result.nested!=='Charlie'||!result.unchangedTree||!result.childEditable||!result.moveDelete||
    !result.hierarchyRetained||result.filtered!==1||result.ten!==10||!result.unchanged||result.scroll>result.client+2)
    throw Error('Navigation '+width+'px: '+JSON.stringify(result));
  console.log('Navigation '+width+'px: '+JSON.stringify(result));
}

// Real compact Website & Marke panel; choose a platform without changing the address,
// verify collapsed additional slots remain included, and inspect responsive bounds.
for(const width of [390,768,1280]){
  await rpc('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
  await navigate(base+'admin-website.php');
  const result=await evaluate(`(()=>{const tab=[...document.querySelectorAll('button[role=tab]')].find(x=>x.textContent.trim()==='Website & Marke');
    if(!tab)return {missing:true};tab.click();
    const panel=document.querySelector('[data-cms-tab="Website & Marke"]'), box=panel?.querySelector('.website-social-fieldset'), grid=panel?.querySelector('.website-branding-grid');
    if(!box||!grid)return {missing:true};
    const row=box.querySelector('[data-website-social-row]'), preset=row.querySelector('[data-social-preset]'), label=row.querySelector('[data-social-label]'), url=row.querySelector('[data-social-url]');
    url.value='https://example.org/unchanged';preset.value='GitHub';preset.dispatchEvent(new Event('change',{bubbles:true}));
    const fields=[...new FormData(panel.closest('form'))].filter(([key])=>key.startsWith('branding[social_links]'));
    const rect=box.getBoundingClientRect(), gridRect=grid.getBoundingClientRect();
    const bounds=[...row.querySelectorAll('input,select')].map(e=>{const b=e.getBoundingClientRect();return {left:b.left,right:b.right,width:b.width};});
    const more=box.querySelector('details');const closed=!more.open;more.open=true;
    const spare=more.querySelector('[data-social-url]').getBoundingClientRect();
    return {preset:label.value,url:url.value,fields:fields.length,closed,spare:spare.width,
      rect:{left:rect.left,right:rect.right,width:rect.width},grid:{left:gridRect.left,right:gridRect.right,width:gridRect.width},bounds};
  })()`);
  if(result.missing||result.preset!=='GitHub'||result.url!=='https://example.org/unchanged'||result.fields!==16||!result.closed||
    result.spare<=0||result.rect.width<=0||result.rect.left<0||result.rect.right>width+2||result.grid.right>width+2||
    result.bounds.some(b=>b.width<=0||b.left<result.rect.left-2||b.right>result.rect.right+2))
    throw Error('Website & Marke '+width+'px: '+JSON.stringify(result));
  console.log('Website & Marke '+width+'px: '+JSON.stringify(result));
}
}finally{socket?.close();await stopBrowser(child);}})().catch(e=>{console.error(e);process.exitCode=1;});
