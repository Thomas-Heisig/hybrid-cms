#!/usr/bin/env python3
"""Synthetic authenticated mail-state recovery; no real messages, credentials, or SMTP/IMAP."""
import hashlib,html,http.cookiejar,json,os,re,secrets,shutil,socket,sqlite3,subprocess,tempfile,time,urllib.error,urllib.parse,urllib.request
from pathlib import Path
from contextlib import closing
ROOT=Path(__file__).resolve().parents[1]
password=secrets.token_urlsafe(32);editor_password=secrets.token_urlsafe(32)
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args,**kwargs):return None
with tempfile.TemporaryDirectory(prefix='cms-mail-recovery-fixture-') as tmp:
    base=Path(tmp).resolve();root=base/'instance';root.mkdir()
    for name in ['core','public']:shutil.copytree(ROOT/name,root/name)
    (root/'content-data/site-config').mkdir(parents=True);(root/'private/config').mkdir(parents=True);state=root/'private/state';state.mkdir();(root/'release-manifest.json').write_text('{}')
    site='mail-recovery-fixture';host='mail.example.test';username='fixture-mailbox'
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':site,'site_key':site,'site_name':'Synthetic mail recovery','language':'de'}))
    env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root),'CMS_PAGE_METRICS_DISABLE':'1','CMS_BOOTSTRAP_PASSWORD':password}
    def php(*args):
        p=subprocess.run(['php',*args],env=env,capture_output=True,timeout=30);assert p.returncode==0,p.stderr.decode(errors='replace');assert password.encode() not in p.stdout+p.stderr;return p.stdout
    php(str(root/'core/bin/initialize-split-databases.php'),str(root));php(str(root/'core/bin/initialize-site.php'));php(str(root/'core/bin/bootstrap-admin.php'),'recover-admin','Recovery Fixture')
    runtime=root/'core/app/split-runtime.php';inbox=root/'core/app/split-mail-inbox.php';outbox=root/'core/app/split-mail.php'
    php('-r','require $argv[1];require $argv[2];$root=splitRuntimeRoot();$cfg=splitIncomingSaveConfig($root,splitSiteConfig()["site_id"],"mail.example.test","fixture-mailbox",993);splitIncomingDatabase($root,true);',str(runtime),str(inbox))
    php('-r','require $argv[1];require $argv[2];splitMailDatabase(true);',str(runtime),str(outbox))
    key=hashlib.sha256('|'.join([site,host,username,'993','INBOX']).encode()).hexdigest()
    inboxName='mail-inbox.sqlite';outboxName='mail-outbox.sqlite'
    def add_in(path,uid,folder='inbox'):
        with closing(sqlite3.connect(path)) as db,db:
            db.execute("INSERT INTO mail_messages(site_id,mailbox_key,validity,uid,imported_at,sender,subject,sent_date,message_id,body,body_status,status,note,rights_id,to_header,cc_header,reply_to,in_reply_to,references_header,attachments_json,folder,restore_folder) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",(site,key,44,uid,'now','fixture@example.test','Synthetic '+str(uid),'now','<fixture-'+str(uid)+'>','Synthetic body','plain','done' if folder=='archive' else 'new','note',None,'','','','','','[]',folder,'archive' if folder=='archive' else 'inbox'))
    def add_out(path,n,status='accepted'):
        send='message:'+str(n).zfill(32)
        with closing(sqlite3.connect(path)) as db,db:
            db.execute('CREATE TABLE IF NOT EXISTS mail_outbound_messages(site_id TEXT NOT NULL,send_key TEXT NOT NULL,recipient TEXT NOT NULL,subject TEXT NOT NULL,body TEXT NOT NULL,sender TEXT NOT NULL,PRIMARY KEY(site_id,send_key)) WITHOUT ROWID')
            db.execute('CREATE TABLE IF NOT EXISTS mail_outbound_references(site_id TEXT NOT NULL,send_key TEXT NOT NULL,message_id TEXT NOT NULL,in_reply_to TEXT NOT NULL,PRIMARY KEY(site_id,send_key)) WITHOUT ROWID')
            db.execute('INSERT INTO mail_attempts VALUES(?,?,?,?,?,?,?)',(site,send,'fixture-actor','f'*64,status,'now',None if status=='indeterminate' else 'now'))
            db.execute('INSERT INTO mail_outbound_messages VALUES(?,?,?,?,?,?)',(site,send,'fixture@example.test','Synthetic outgoing','Synthetic body','fixture@example.test'))
            db.execute('INSERT INTO mail_outbound_references VALUES(?,?,?,?)',(site,send,'<fixture-out-'+str(n)+'@example.test>',''))
    for i,folder in [(1,'archive'),(2,'trash'),(3,'inbox')]:add_in(state/inboxName,i,folder)
    with closing(sqlite3.connect(state/inboxName)) as db,db:db.execute('insert into mail_cursor values(?,?,?,?,?)',(site,key,44,4,'now'))
    add_out(state/outboxName,1);add_out(state/outboxName,2);add_out(state/outboxName,3,'indeterminate')
    stage=state/'mail-recovery';stage.mkdir(mode=0o700)
    for name in [inboxName,outboxName]:
        (state/name).rename(stage/name);(stage/name).chmod(0o600)
    def sha(p):return hashlib.sha256(p.read_bytes()).hexdigest()
    def pin():
        m={'schema_version':1,'site_id':site,'mailbox_key':key,'files':{n:{'bytes':(stage/n).stat().st_size,'sha256':sha(stage/n)} for n in [inboxName,outboxName]}}
        path=stage/'recovery-manifest.json';path.write_text(json.dumps(m));path.chmod(0o600);return m
    m=pin()
    def opener():return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
    admin=opener();editor=opener();guest=opener()
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    url=f'http://127.0.0.1:{port}';log=base/'http.log'
    with log.open('wb') as out:
        server=subprocess.Popen(['php','-d','display_errors=1','-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=out,stderr=out,creationflags=getattr(subprocess,'CREATE_NO_WINDOW',0))
        try:
            def request(client,path,fields=None,status=200):
                data=None if fields is None else urllib.parse.urlencode(fields).encode()
                try:r=client.open(url+path,data=data,timeout=30)
                except urllib.error.HTTPError as error:r=error
                with r:
                    body=r.read().decode('utf-8');assert r.status==status,(path,r.status,status,body[:300])
                    assert password not in body and not re.search(r'(?:Warning|Fatal error|Notice|Deprecated):',body) and 'Synthetic body' not in body
                    return body
            def field(body,name):return html.unescape(re.search(r'name="'+name+r'" value="([^"]+)"',body).group(1))
            for _ in range(50):
                try:request(guest,'/health.php');break
                except OSError:time.sleep(.1)
            else:raise AssertionError('No fixture server')
            route='/admin-mail-recovery.php';request(guest,route,{'csrf':'fake','action':'apply','confirm':'1','revision':'0'*64},303)
            page=request(admin,'/login.php');request(admin,'/login.php',{'csrf':field(page,'csrf'),'login_name':'recover-admin','password':password},303)
            page=request(admin,'/admin.php');request(admin,'/admin.php',{'csrf':field(page,'csrf'),'action':'create-user','login_name':'recover-editor','display_name':'Synthetic Editor','email':'','role_key':'editor','password':editor_password},303)
            page=request(editor,'/login.php');request(editor,'/login.php',{'csrf':field(page,'csrf'),'login_name':'recover-editor','password':editor_password},303)
            page=request(editor,'/admin.php');request(editor,route,{'csrf':field(page,'csrf'),'action':'preview'},403)
            page=request(admin,route+'?action=apply');token=field(page,'csrf')
            request(admin,route,{'csrf':'bad','action':'preview'},403)
            request(admin,route,{'csrf':token,'action':'preview','file':'../../cms.sqlite'},400)
            assert all(not (state/n).exists() for n in [inboxName,outboxName])
            preview=request(admin,route,{'csrf':token,'action':'preview'});assert 'Nur geprüft' in preview and 'archive/done' in preview and 'trash/new' in preview and 'accepted' in preview and 'indeterminate' in preview
            revision=field(preview,'revision');assert all(not (state/n).exists() for n in [inboxName,outboxName])
            apply={'csrf':token,'action':'apply','confirm':'1','revision':revision}
            request(admin,route,{**apply,'confirm':'0'},400);request(admin,route,{**apply,'revision':'0'*64},400)
            result=request(admin,route,apply);assert result.count('Fehlenden Bestand exakt neu angelegt')==2
            assert all(sha(state/n)==m['files'][n]['sha256'] for n in [inboxName,outboxName])
            def counts():
                with closing(sqlite3.connect((state/inboxName).as_uri()+'?mode=ro',uri=True)) as db:
                    incoming=db.execute('select uid,folder,status from mail_messages order by uid').fetchall();cursor=db.execute('select next_uid from mail_cursor').fetchone()[0]
                with closing(sqlite3.connect((state/outboxName).as_uri()+'?mode=ro',uri=True)) as db:outgoing=db.execute('select count(*) from mail_attempts').fetchone()[0]
                return incoming,cursor,outgoing
            assert counts()==([(1,'archive','done'),(2,'trash','new'),(3,'inbox','new')],4,3)
            before={n:sha(state/n) for n in [inboxName,outboxName]}
            preview=request(admin,route,{'csrf':token,'action':'preview'});assert 'Geprüfte Maildaten wiederherstellen' not in preview and all(sha(state/n)==before[n] for n in before)
            # Additive merge from an expanded operator-pinned source; destination cursor remains as-is.
            add_in(stage/inboxName,4,'archive');add_out(stage/outboxName,4)
            with closing(sqlite3.connect(stage/inboxName)) as db,db:db.execute('update mail_cursor set next_uid=5')
            m=pin();preview=request(admin,route,{'csrf':token,'action':'preview'});apply['revision']=field(preview,'revision')
            result=request(admin,route,apply);assert result.count('Fehlende Zeilen ergänzt')==2 and all(v in result for v in before.values())
            assert counts()==([(1,'archive','done'),(2,'trash','new'),(3,'inbox','new'),(4,'archive','done')],4,4)
            for name in before:
                backups=list((root/'private/backups').glob('mail-recovery-*/'+name));assert len(backups)==1 and sha(backups[0])==before[name]
            with closing(sqlite3.connect(state/outboxName)) as db:
                receipt=db.execute("select send_key,status,result_at from mail_attempts where status='indeterminate'").fetchall()
                assert receipt==[('message:'+str(3).zfill(32),'indeterminate',None)]
            final={n:sha(state/n) for n in before}
            # Existing mail discrepancy refuses whole plan; no folder/status overwrite.
            with closing(sqlite3.connect(stage/inboxName)) as db,db:db.execute("update mail_messages set folder='trash' where uid=1")
            pin();preview=request(admin,route,{'csrf':token,'action':'preview'});assert 'Konflikte: keine Übernahme ohne Klärung' in preview and all(sha(state/n)==final[n] for n in final)
            # A conflicting receipt cannot turn an indeterminate attempt into a new send.
            with closing(sqlite3.connect(stage/inboxName)) as db,db:db.execute("update mail_messages set folder='archive' where uid=1")
            with closing(sqlite3.connect(stage/outboxName)) as db,db:db.execute("update mail_attempts set status='accepted',result_at='now' where send_key=?",('message:'+str(3).zfill(32),))
            pin();preview=request(admin,route,{'csrf':token,'action':'preview'});assert 'Konflikte: keine Übernahme ohne Klärung' in preview and all(sha(state/n)==final[n] for n in final)
            # Tampering and wrong mailbox fail before any mutation.
            with (stage/inboxName).open('ab') as f:f.write(b'tamper')
            request(admin,route,{'csrf':token,'action':'preview'},400);assert all(sha(state/n)==final[n] for n in final)
            m=pin();m['mailbox_key']='0'*64;(stage/'recovery-manifest.json').write_text(json.dumps(m));request(admin,route,{'csrf':token,'action':'preview'},400)
            assert all(sha(state/n)==final[n] for n in final)
            print('Mail recovery HTTP: actual admin/CSRF/guest/editor/explicit confirmation, same mailbox, exact absent DB creation, preserved inbox/archive/trash, outbox records, idempotent retry, additive merge and exact destination backups, conflicts/current cursor/tamper refused or preserved.')
        finally:server.terminate();server.wait(timeout=10)
