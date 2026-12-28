(() => {
    const root = document.querySelector('[data-split-backup-upload]'); if (!root) return;
    const input=root.querySelector('input[type=file]'), start=root.querySelector('[data-start]'), cancel=root.querySelector('[data-cancel]'), msg=root.querySelector('[role=status]'), progress=root.querySelector('progress');
    let key=''; const sha=async data => Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',data)),b=>b.toString(16).padStart(2,'0')).join('');
    const fingerprint=async file=>sha(new TextEncoder().encode(`${file.size}:${file.lastModified}:${await sha(await file.slice(0,1048576).arrayBuffer())}:${await sha(await file.slice(Math.max(0,file.size-1048576)).arrayBuffer())}`));
    async function request(action, headers={}, body=null) {
        const response=await fetch('admin-backup-upload.php',{method:'POST',credentials:'same-origin',headers:{'X-CSRF-Token':root.dataset.csrf,'X-Backup-Action':action,'X-Backup-Key':key,...headers},body});
        const data=await response.json(); if(!response.ok || data.error) throw new Error(data.error||'Upload fehlgeschlagen.');return data;
    }
    function show(s){progress.value=s.active?Math.floor(s.offset/s.size*100):0; msg.textContent=s.sealed?'ZIP in privater Quarantäne bereit. Offline prüfen und wiederherstellen (keine Aktivierung erfolgt).':s.active?`${(s.offset/1048576).toFixed(1)} / ${(s.size/1048576).toFixed(1)} MiB · ${progress.value}%`:s.busy?'Ein anderer Administrator hat bereits einen Upload begonnen.':'Kein Upload aktiv.';}
    start.addEventListener('click',async()=>{const file=input.files[0];if(!file||!crypto.subtle){msg.textContent='ZIP-Datei und sichere Browser-Verbindung erforderlich.';return;} start.disabled=cancel.disabled=input.disabled=true;
        try{key=await fingerprint(file);let s=await request('start',{'X-Backup-Size':String(file.size)});show(s);let tries=0;
            while(!s.complete){try{const offset=s.offset, bytes=await file.slice(offset,offset+s.chunk_bytes).arrayBuffer();s=await request('append',{'Content-Type':'application/octet-stream','X-Backup-Offset':String(offset),'X-Backup-SHA256':await sha(bytes)},bytes);if(s.offset<=offset)throw new Error('Abschnitt nicht bestätigt.');show(s);tries=0;}catch(err){if(++tries>=3)throw err;await new Promise(r=>setTimeout(r,500*tries));s=await request('status');if(!s.active||s.size!==file.size)throw err;show(s);}}
            show(await request('seal'));
        }catch(error){msg.textContent=error.message+' Dieselbe Datei erneut auswählen, um fortzusetzen.';}finally{start.disabled=cancel.disabled=input.disabled=false;}});
    cancel.addEventListener('click',async()=>{try{if(!key){const file=input.files[0];if(!file){msg.textContent='Bitte dieselbe Datei auswählen.';return;}key=await fingerprint(file);}show(await request('cancel'));}catch(e){msg.textContent=e.message;}});
    request('status').then(show).catch(e=>{msg.textContent=e.message;});
})();
