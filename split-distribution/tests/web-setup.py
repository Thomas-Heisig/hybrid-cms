#!/usr/bin/env python3
"""Fresh-instance Web onboarding: disposable synthetic PHP/SQLite instances only."""
from pathlib import Path
from html.parser import HTMLParser
import concurrent.futures,contextlib,hashlib,http.client,json,os,secrets,shutil,socket,sqlite3,subprocess,tempfile,time,urllib.parse

ROOT=Path(__file__).resolve().parents[1]
HOST='setup.example.test'
KEY=secrets.token_hex(32)
KEYHASH=hashlib.sha256(KEY.encode('ascii')).hexdigest()
PASSWORD=secrets.token_hex(24)
FORBIDDEN=(KEY,KEYHASH,PASSWORD)

class Form(HTMLParser):
    def __init__(self,body):
        super().__init__();self.values={};self.feed(body)
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=='input' and a.get('type')=='hidden':
            self.values[a['name']]=a.get('value','')

def private_json(path,value):
    path.write_text(json.dumps(value))
    if os.name!='nt':path.chmod(0o600)

def fixture(tmp,name,grant=True,**changes):
    root=tmp/name;root.mkdir()
    shutil.copytree(ROOT/'core',root/'core')
    shutil.copytree(ROOT/'public',root/'public')
    for directory in ['private','private/config','private/state','content-data','content-data/site-config','sessions']:
        (root/directory).mkdir(mode=0o700)
    shutil.copy(ROOT/'release-manifest.json',root/'release-manifest.json')
    shutil.copy(ROOT/'split-program-manifest.json',root/'split-program-manifest.json')
    now=int(time.time())
    doc={'schema':1,'host':HOST,'site_id':name,'provision_id':secrets.token_hex(16),
         'token_sha256':KEYHASH,'issued_at':now,'expires_at':now+3600,**changes}
    if grant:private_json(root/'private/config/web-setup.json',doc)
    return root,doc

@contextlib.contextmanager
def server(tmp,root,tls=True,server_name=HOST,wrong_docroot=False):
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    router=tmp/f'router-{port}.php'
    router.write_text('<?php if(getenv("FIXTURE_TLS")==="1")$_SERVER["HTTPS"]="on"; $_SERVER["SERVER_NAME"]=getenv("FIXTURE_NAME");return false;')
    env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},
         'CMS_INSTANCE_ROOT':str(root),'CMS_PAGE_METRICS_DISABLE':'1',
         'FIXTURE_TLS':'1' if tls else '0','FIXTURE_NAME':server_name}
    log=tmp/f'http-{port}.log'
    with log.open('wb') as out:
        p=subprocess.Popen(['php','-d',f'session.save_path={root}/sessions','-d','display_errors=0',
                            '-S',f'127.0.0.1:{port}','-t',str(root if wrong_docroot else root/'public'),str(router)],
                           env=env,stdout=out,stderr=out)
        try:
            for i in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1):break
                except OSError:time.sleep(.03)
            else:raise AssertionError('PHP server not ready')
            yield port
        finally:
            p.terminate()
            try:p.wait(timeout=5)
            except subprocess.TimeoutExpired:p.kill();p.wait()
    contents=log.read_text(errors='replace')
    assert all(value not in contents for value in FORBIDDEN),'Secret in synthetic HTTP log'

def request(port,method='GET',path='/setup.php',fields=None,cookie=None,host=HOST,extra=None,raw_body=None):
    connection=http.client.HTTPConnection('127.0.0.1',port,timeout=30)
    headers={'Host':host,**(extra or {})}
    if cookie:headers['Cookie']=cookie
    body=raw_body
    if fields is not None:
        body=urllib.parse.urlencode(fields);headers['Content-Type']='application/x-www-form-urlencoded'
    connection.request(method,path,body,headers)
    response=connection.getresponse();data=response.read().decode(errors='replace')
    headers={k.lower():v for k,v in response.getheaders()};connection.close()
    assert all(value not in data and value not in str(headers) for value in FORBIDDEN),'Secret in synthetic response'
    return response.status,headers,data

def form(port,cookie=None,action='authorize'):
    status,headers,body=request(port,cookie=cookie)
    assert status==200,(action,status,body[:300])
    assert 'no-store' in headers['cache-control'] and headers['referrer-policy']=='no-referrer'
    assert 'noindex' in headers['x-robots-tag']
    if cookie is None:
        value=headers['set-cookie'];assert all(v in value.lower() for v in ['hybridsetup=','secure','httponly','samesite=strict'])
        cookie=value.split(';')[0]
    values=Form(body).values
    assert values['action']==action and len(values['csrf'])==64 and len(values['nonce'])==64
    return cookie,values,body

def authorize(port):
    cookie,f,_=form(port)
    status,h,b=request(port,'POST',fields={**f,'setup_key':KEY},cookie=cookie)
    assert status==303 and h['location']=='setup.php',(status,b[:200])
    new=h['set-cookie'].split(';')[0];assert cookie!=new
    return new

def fields(f,name,**changes):
    return {**f,'site_id':name,'site_name':'Synthetic Website','language':'en','theme_id':'klar',
            'login_name':'owner','display_name':'Synthetic Owner','password':PASSWORD,
            'confirmation':PASSWORD,'confirm':'1',**changes}

def count(root):
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:
        return db.execute('select count(*) from cms_users').fetchone()[0]

def verify_installed(root,doc):
    site=json.loads((root/'content-data/site-config/site.json').read_text())
    assert site['site_id']==doc['site_id'] and site['public_base_url']==f'https://{HOST}/'
    assert site['site_name']=='Synthetic Website' and site['language']=='en'
    catalog=root/'content-data/content/cms/media-catalog.json'
    assert json.loads(catalog.read_text())=={'format':'hybrid-cms-media-catalog','schema_version':1,'site_key':doc['site_id'],'assets':[]}
    if os.name!='nt':assert catalog.stat().st_mode&0o077==0
    assert json.loads((root/'content-data/site-config/theme-selection.json').read_text())['theme_id']=='klar'
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:
        assert db.execute('PRAGMA integrity_check').fetchone()==('ok',)
        assert count(root)==1
        assert db.execute("select count(*) from cms_user_roles where role_key='admin'").fetchone()[0]==1
        audit=db.execute('select action,details_json from cms_audit_events').fetchall()
        assert sum(row[0]=='auth.web_setup_complete' for row in audit)==1
        assert all(value not in str(audit) for value in FORBIDDEN)
        assert db.execute('select password_hash from cms_users').fetchone()[0]!=PASSWORD
    with contextlib.closing(sqlite3.connect(root/'private/state/content.sqlite')) as db:
        assert db.execute('PRAGMA user_version').fetchone()==(5,)
        assert db.execute('PRAGMA integrity_check').fetchone()==('ok',)
        assert db.execute('select count(*) from content_items').fetchone()==(0,)
    cfg=root/'private/config'
    assert not (cfg/'web-setup.json').exists()
    assert not (cfg/'web-setup-attempts.json').exists()
    assert not (cfg/'web-setup-journal.json').exists()
    assert not list(cfg.glob('.web-setup-stage-*'))
    assert (cfg/'web-setup-complete.json').is_file()
    if os.name!='nt':
        for name in ['private/state/cms.sqlite','private/state/content.sqlite','private/config/web-setup-complete.json']:
            assert (root/name).stat().st_mode&0o077==0

with tempfile.TemporaryDirectory(prefix='hybrid-websetup-') as name:
    tmp=Path(name)
    root,doc=fixture(tmp,'setup-fresh',False)
    with server(tmp,root) as port:
        status,h,_=request(port);assert status==404 and 'set-cookie' not in h
    private_json(root/'private/config/web-setup.json',doc)
    with server(tmp,root,False) as port:
        assert request(port,extra={'X-Forwarded-Proto':'https','Forwarded':'proto=https'})[0]==404
    with server(tmp,root,server_name='other.example.test') as port:
        assert request(port)[0]==404
    with server(tmp,root,wrong_docroot=True) as port:
        assert request(port,path='/public/setup.php')[0]==404
    with server(tmp,root) as port:
        assert request(port,host='other.example.test')[0]==404
        assert request(port,path='/setup.php?anything=1')[0]==404
        assert request(port,path='/private/config/web-setup.json')[0] in (404,503)
        private_json(root/'private/config/web-setup.json',{**doc,'issued_at':int(time.time())-2000,'expires_at':int(time.time())-1})
        assert request(port)[0]==404
        private_json(root/'private/config/web-setup.json',doc)
        if os.name!='nt':
            (root/'private/config/web-setup.json').chmod(0o644)
            assert request(port)[0]==404
            (root/'private/config/web-setup.json').chmod(0o600)
            (root/'public/private-link').symlink_to(root/'private',target_is_directory=True)
            assert request(port)[0]==404
            (root/'public/private-link').unlink()
        old=root/'private/state/content.sqlite';old.write_bytes(b'protected existing state')
        assert request(port)[0]==404 and old.read_bytes()==b'protected existing state';old.unlink()
        old=root/'content-data/site-config/site.json';old.write_text('existing site')
        assert request(port)[0]==404 and old.read_text()=='existing site';old.unlink()
        cookie,f,_=form(port)
        assert request(port,'POST',fields={**f,'csrf':'bad','setup_key':KEY},cookie=cookie)[0]==403
        assert request(port,'POST',fields={**f,'setup_key':'0'*64},cookie=cookie)[0]==403
        assert request(port,'POST',fields={**f,'setup_key':KEY},cookie=cookie)[0]==403
        cookie=authorize(port)
        other,f,_=form(port);assert request(port,'POST',fields={**f,'setup_key':KEY},cookie=other)[0]==409
        cookie,f,b=form(port,cookie,'install');assert 'Voraussetzungen' in b and 'value="klar"' in b
        assert request(port,'POST',fields=fields(f,'other-site'),cookie=cookie)[0]==400
        assert not (root/'private/state/cms.sqlite').exists()
        cookie,f,_=form(port,cookie,'install')
        assert request(port,'POST',fields=fields(f,doc['site_id'],confirmation='not identical'),cookie=cookie)[0]==400
        cookie,f,_=form(port,cookie,'install')
        schema=root/'core/database/schema/content-v5.sql';original=schema.read_bytes();schema.unlink()
        assert request(port,'POST',fields=fields(f,doc['site_id']),cookie=cookie)[0]==503
        assert not list((root/'private/config').glob('.web-setup-stage-*'))
        assert not (root/'private/state/cms.sqlite').exists()
        schema.write_bytes(original)
        cookie,f,_=form(port,cookie,'install')
        with server(tmp,root) as other_port:
            with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                results=list(pool.map(lambda p:request(p,'POST',fields=fields(f,doc['site_id']),cookie=cookie),[port,other_port]))
        assert sorted(r[0] for r in results) in ([303,403],[303,404],[303,503]),[r[0] for r in results]
        verify_installed(root,doc)
        assert request(port)[0]==404
        assert request(port,path='/admin-dashboard.php')[0]==303  # no automatic login
        status,h,b=request(port,path='/login.php?setup=complete');assert status==200 and 'eingerichtet' in b
        normal_cookie=h['set-cookie'].split(';')[0];assert not normal_cookie.startswith('HYBRIDSETUP=')
        status,h,_=request(port,'POST',path='/login.php',cookie=normal_cookie,
                           fields={**Form(b).values,'login_name':'owner','password':PASSWORD})
        assert status==303 and h['location']=='admin-dashboard.php'
        normal_cookie=h.get('set-cookie',normal_cookie).split(';')[0]
        assert request(port,path='/admin-dashboard.php',cookie=normal_cookie)[0]==200
        assert request(port,path='/admin-mail-settings.php',cookie=normal_cookie)[0]==200
        # Freshly created media library is immediately usable, no manual seed.
        status,h,b=request(port,path='/admin-media.php',cookie=normal_cookie)
        assert status==200 and 'Datei hochladen' in b
        csrf=Form(b).values['csrf']
        png=subprocess.check_output(['php','-r','$im=imagecreatetruecolor(8,8);imagepng($im);'])
        boundary='----fixture'+secrets.token_hex(10)
        def field(k,v):
            return f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
        files=field('csrf',csrf)+field('action','upload')+f'--{boundary}\r\nContent-Disposition: form-data; name="image"; filename="synthetic.png"\r\nContent-Type: image/png\r\n\r\n'.encode()+png+f'\r\n--{boundary}--\r\n'.encode()
        status,h,b=request(port,'POST',path='/admin-media.php',cookie=normal_cookie,raw_body=files,
                         extra={'Content-Type':'multipart/form-data; boundary='+boundary})
        assert status==303,(status,b[:200])
        with contextlib.closing(sqlite3.connect(root/'private/state/content.sqlite')) as db:
            row=db.execute('SELECT media_id, rights_status, deleted, status FROM media_assets').fetchall()
            assert len(row)==1 and row[0][1:]==('unverified',0,'active'),row
            media_id=row[0][0];file_id=db.execute('SELECT file_id FROM media_files WHERE media_id=?',(media_id,)).fetchone()[0]
        assert request(port,path='/admin-media.php',cookie=normal_cookie)[0]==200
        assert request(port,path='/admin-media.php?asset='+media_id+'&file=0',cookie=normal_cookie)[0]==200
        assert request(port,path='/media.php?id='+media_id+'&file='+file_id)[0] in (403,404)
        catalog=root/'content-data/content/cms/media-catalog.json'
        original=catalog.read_bytes()
        # Missing catalog in an EXISTING site is an error, never an empty replacement.
        catalog.unlink()
        assert request(port,path='/admin-media.php',cookie=normal_cookie)[0]==503 and not catalog.exists()
        catalog.write_bytes(original)
        if os.name!='nt':catalog.chmod(0o600)
        assert request(port,path='/admin-media.php?asset='+media_id+'&file=0',cookie=normal_cookie)[0]==200

        private_json(root/'private/config/web-setup.json',doc)
        assert request(port)[0]==404
        (root/'private/config/web-setup.json').unlink()

    limited,ldoc=fixture(tmp,'limited')
    with server(tmp,limited) as port:
        for i in range(12):
            cookie,f,_=form(port);assert request(port,'POST',fields={**f,'setup_key':'0'*64},cookie=cookie)[0]==403
        cookie,f,_=form(port);assert request(port,'POST',fields={**f,'setup_key':KEY},cookie=cookie)[0]==429

    # Synthetic process interruption after durable stage and first owned hardlink.
    helper=tmp/'stage.php'
    helper.write_text('''<?php
$root=$argv[1];require $root.'/core/app/split-web-setup.php';
$_SERVER['HTTPS']='on';$_SERVER['DOCUMENT_ROOT']=$root.'/public';$_SERVER['SCRIPT_FILENAME']=$root.'/public/setup.php';
$_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']='setup.example.test';
$p=splitWebSetupRoot();$g=splitWebSetupGrant($p,time());$password=getenv('FIXTURE_PASSWORD');
splitWebSetupPrepare($p,$g,['site_id'=>$g['site_id'],'site_name'=>'Synthetic Website','language'=>'en','theme_id'=>'klar','login_name'=>'owner','display_name'=>'Synthetic Owner','password'=>$password,'confirmation'=>$password]);
if(!link(splitWebSetupStage($p,$g).'/state/cms.sqlite',$p['state'].'/cms.sqlite'))exit(1);
if(in_array($argv[2],['directories','catalog','foreign-catalog','old-media'],true)){
    splitWebSetupPrepareMediaDirectories($p);
    if(in_array($argv[2],['catalog','old-media'],true)
        &&!link(splitWebSetupStage($p,$g).'/media-catalog.json',$p['content'].'/content/cms/media-catalog.json'))exit(1);
    if($argv[2]==='foreign-catalog')file_put_contents($p['content'].'/content/cms/media-catalog.json',splitFreshMediaCatalogBytes(['site_key'=>$g['site_id']]));
    if($argv[2]==='old-media')file_put_contents($p['content'].'/content/cms/unowned.bin','foreign fixture');
}''')
    for phase in ['db-link','directories','catalog','foreign-db','foreign-catalog','old-media']:
        partial,pdoc=fixture(tmp,'phase-'+phase)
        with server(tmp,partial) as port:
            cookie=authorize(port)
            proc=subprocess.run(['php',str(helper),str(partial),phase],env={**os.environ,'FIXTURE_PASSWORD':PASSWORD,
                            'CMS_INSTANCE_ROOT':str(partial)},capture_output=True,timeout=30)
            assert proc.returncode==0,proc.stderr.decode(errors='replace')[:500]
            assert all(value.encode() not in proc.stdout+proc.stderr for value in FORBIDDEN)
            assert not (partial/'content-data/site-config/site.json').exists()
            if phase in ['foreign-db','foreign-catalog','old-media']:
                if phase=='foreign-db':
                    foreign=partial/'private/state/content.sqlite';foreign.write_bytes(b'foreign existing file')
                elif phase=='foreign-catalog':foreign=partial/'content-data/content/cms/media-catalog.json'
                else:foreign=partial/'content-data/content/cms/unowned.bin'
                before=foreign.read_bytes()
                assert request(port,cookie=cookie)[0]==404 and foreign.read_bytes()==before
            else:
                cookie,f,_=form(port,cookie,'resume')
                assert request(port,'POST',fields={**f,'confirm':'1'},cookie=cookie)[0]==303
                verify_installed(partial,pdoc)

    # Backup/restore boundary refuses portable setup authorization and staging.
    backup_target=tmp/'backup'
    assert subprocess.run(['php',str(ROOT/'core/bin/create-instance-backup.php'),str(limited),str(backup_target),
                          '--confirm-stopped','--confirm-encrypted-storage','--confirm-private-target'],
                         capture_output=True,timeout=30).returncode!=0
    assert not backup_target.exists()
print('Web onboarding: no default/HTTP/proxy/wrong-host access, private root, expiry, no overwrite, CSRF/nonce, concurrent one owner, retry, journal resume/conflict, normal login, fresh media upload/permissions/preview, catalog resume/conflict and mail settings, no secrets/logs/backup passed.')
