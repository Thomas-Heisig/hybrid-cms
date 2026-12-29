/* Optional local reader preferences. No account, cookies, analytics or network requests. */
(() => {
  const panel = document.querySelector('[data-reader-preferences]');
  if (!panel) return;
  const root = document.documentElement;
  const values = {size:['100','125','150','200'],contrast:['normal','high'],spacing:['normal','wide'],width:['normal','narrow'],motion:['normal','off'],links:['normal','underline']};
  const fields = Object.fromEntries(Object.keys(values).map(name=>[name,panel.querySelector(`[name="reader_${name}"]`)]));
  const reset = panel.querySelector('[data-reader-reset]');
  const status = panel.querySelector('[data-reader-status]');
  if (!fields.size || !fields.contrast || !reset || !status) return;
  let messages = {};
  try { const raw=panel.dataset.readerMessages; if(raw && raw.length <= 4096) messages=JSON.parse(raw)||{}; } catch {}
  const t=(key,fallback)=>typeof messages[key]==='string' && messages[key].length<=512 ? messages[key] : fallback;
  const key = 'hybrid-cms-reader-v1:' + panel.dataset.readerSite;
  const defaults = {size:values.size.includes(panel.dataset.readerDefaultSize)?panel.dataset.readerDefaultSize:'100',contrast:values.contrast.includes(panel.dataset.readerDefaultContrast)?panel.dataset.readerDefaultContrast:'normal',spacing:'normal',width:'normal',motion:'normal',links:'normal'};
  const normalize = raw => Object.fromEntries(Object.entries(values).map(([name,list])=>[name,list.includes(raw?.[name])?raw[name]:defaults[name]]));
  const read = () => {
    try {const raw=localStorage.getItem(key);return raw&&raw.length<=256?normalize(JSON.parse(raw)):{...defaults};}
    catch {return {...defaults};}
  };
  const apply = value => {
    for (const [name,val] of Object.entries(value)) {
      const attr='reader'+name.charAt(0).toUpperCase()+name.slice(1);
      if (val===(name==='size'?'100':'normal')) delete root.dataset[attr];
      else root.dataset[attr]=val;
      if (fields[name]) fields[name].value=val;
    }
  };
  const persist = value => {
    try {
      if (Object.keys(defaults).every(name=>value[name]===defaults[name])) localStorage.removeItem(key);
      else localStorage.setItem(key,JSON.stringify(value));
      return true;
    } catch {return false;}
  };
  let current=read();
  const update=value=>{
    current=normalize(value); apply(current);
    status.textContent=persist(current)?t('adjusted','Lesedarstellung angepasst.'):t('temporary','Lesedarstellung für diese Seite angepasst; der Browser speichert sie nicht.');
  };
  for (const [name,field] of Object.entries(fields)) field?.addEventListener('change',()=>update({...current,[name]:field.value}));
  reset.addEventListener('click',()=>update({...defaults}));
  apply(current);
  panel.hidden=panel.dataset.readerVisible==='off';

  // Native disclosure: pressing Escape returns focus to the control, no focus trap.
  const summary=panel.querySelector('summary');
  panel.addEventListener?.('keydown',event=>{
    if(event.key==='Escape'&&panel.open){panel.open=false;summary?.focus();event.stopPropagation();}
  });
  // Avoid a floating open panel obscuring unrelated focused content.
  panel.addEventListener?.('focusout',event=>{
    if(event.relatedTarget && !panel.contains(event.relatedTarget)) panel.open=false;
  });
  const skip=document.querySelector('a.skip[href="#inhalt"]');
  const main=document.getElementById?.('inhalt');
  if(skip&&main) skip.addEventListener('click',()=>main.focus({preventScroll:true}));

  // Never send text to a remote voice. The browser may not supply a local voice at all.
  const speech=panel.querySelector('[data-reader-speech]');
  const play=panel.querySelector('[data-reader-read]');
  const pause=panel.querySelector('[data-reader-pause]');
  const stop=panel.querySelector('[data-reader-stop]');
  if (!speech||!play||!pause||!stop||!main||typeof speechSynthesis==='undefined'||typeof SpeechSynthesisUtterance==='undefined') return;
  const target=main.querySelector('article .cms-reading-body,article .atlas-reading-body,article')||main;
  const lang=target.closest('[lang]')?.lang||root.lang||'de';
  const getVoice=()=>speechSynthesis.getVoices().find(v=>v.localService===true&&v.lang.toLowerCase()===lang.toLowerCase())
    ||speechSynthesis.getVoices().find(v=>v.localService===true&&v.lang.split('-')[0].toLowerCase()===lang.split('-')[0].toLowerCase());
  const showSpeech=()=>{speech.hidden=!getVoice();};
  showSpeech();speechSynthesis.addEventListener?.('voiceschanged',showSpeech);
  let generation=0,active=false,paused=false;
  const controls=()=>{play.disabled=active;pause.disabled=!active;stop.disabled=!active;pause.textContent=paused?t('resume','Fortsetzen'):t('pause','Pause');};
  const finish=message=>{generation++;active=false;paused=false;controls();if(message)status.textContent=message;};
  const cancel=message=>{finish(message);speechSynthesis.cancel();};
  play.addEventListener('click',()=>{
    const voice=getVoice();
    if(!voice){showSpeech();return;}
    const nodes=Array.from(target.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,figcaption,blockquote'));
    const text=nodes.filter(n=>!n.closest('nav,form,button,[hidden],[aria-hidden="true"]')&&!n.querySelector('h1,h2,h3,h4,h5,h6,p,li,figcaption,blockquote')&&n.getClientRects().length)
      .map(n=>n.innerText.trim()).filter(Boolean).join('\n').slice(0,80000);
    if(!text){status.textContent=t('no_text','Auf dieser Seite ist kein vorlesbarer Text verfügbar.');return;}
    const pieces=text.match(/.{1,450}(?:\s|$)|.{1,450}/gsu)||[];
    if(active)cancel();else finish();active=true;controls();const own=generation;let i=0;
    const next=()=>{
      if(own!==generation)return;
      if(i>=pieces.length){finish(t('finished','Vorlesen beendet.'));return;}
      const utterance=new SpeechSynthesisUtterance(pieces[i++]);utterance.voice=voice;utterance.lang=voice.lang;
      utterance.onend=next;utterance.onerror=()=>{if(own===generation)finish(t('error','Vorlesen konnte nicht fortgesetzt werden.'));};
      speechSynthesis.speak(utterance);
    };
    status.textContent=t('started','Vorlesen gestartet.');next();
  });
  pause.addEventListener('click',()=>{
    if(!active)return;
    if(paused){speechSynthesis.resume();paused=false;}else{speechSynthesis.pause();paused=true;}
    controls();status.textContent=paused?t('paused','Vorlesen pausiert.'):t('continued','Vorlesen fortgesetzt.');
  });
  stop.addEventListener('click',()=>cancel(t('finished','Vorlesen beendet.')));
  window.addEventListener('pagehide',()=>{if(active)cancel();});
})();
