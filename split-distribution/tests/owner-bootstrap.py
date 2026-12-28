#!/usr/bin/env python3
"""Synthetic first-owner security/HTTP tests. No real credentials or deployments."""
from pathlib import Path
from html.parser import HTMLParser
import concurrent.futures,contextlib,hashlib,http.client,json,os,secrets,socket,sqlite3,subprocess,tempfile,time,urllib.parse
ROOT=Path(__file__).resolve().parents[1]
TOKEN=secrets.token_hex(32); PASSWORD=secrets.token_hex(24); HASH=hashlib.sha256(TOKEN.encode()).hexdigest()
class Form(HTMLParser):
    def __init__(self,body):super().__init__();self.values={};self.feed(body)
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=='input' and a.get('type')=='hidden':self.values[a['name']]=a.get('value','')

def run(cmd,env,expected=0):
    p=subprocess.run(cmd,env=env,capture_output=True,timeout=30)
    assert (p.returncode==0)==(expected==0),p.returncode
    assert TOKEN.encode() not in p.stdout+p.stderr and PASSWORD.encode() not in p.stdout+p.stderr
    return p.stdout.decode(errors='replace')

def fixture(tmp,name):
    root=tmp/name;(root/'content-data/site-config').mkdir(parents=True);(root/'private/config').mkdir(parents=True,mode=0o700);(root/'private/state').mkdir();(root/'public').mkdir();(root/'core').mkdir()
    (root/'release-manifest.json').write_text('{}');(root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':name,'site_key':name,'site_name':'Synthetic Owner Fixture','language':'de'}))
    env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root),'CMS_PAGE_METRICS_DISABLE':'1'}
    run(['php',str(ROOT/'core/bin/initialize-split-databases.php'),str(root)],env);run(['php',str(ROOT/'core/bin/initialize-site.php')],env)
    return root,env

def grant(root,env,**changes):
    path=root/'private/config/owner-bootstrap.json'
    if path.exists():path.unlink()
    run(['php',str(ROOT/'core/bin/provision-owner-bootstrap.php')],{**env,'CMS_OWNER_BOOTSTRAP_SHA256':HASH})
    cfg=json.loads(path.read_text());cfg.update(changes);path.write_text(json.dumps(cfg));
    if os.name!='nt':path.chmod(0o600)
    return cfg

def count(root):
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:return db.execute('select count(*) from cms_users').fetchone()[0]

@contextlib.contextmanager
def server(tmp,env,tls):
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    path=tmp/f'router-{port}.php';path.write_text('<?php if(getenv("FIXTURE_TLS")==="1")$_SERVER["HTTPS"]="on"; return false;')
    log=tmp/f'http-{port}.log'
    with log.open('wb') as out:
        p=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(ROOT/'public'),str(path)],env={**env,'FIXTURE_TLS':'1' if tls else '0'},stdout=out,stderr=out,creationflags=getattr(subprocess,'CREATE_NO_WINDOW',0))
        try:
            for i in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1):break
                except OSError:time.sleep(.1)
            else:raise AssertionError('no server')
            yield port
        finally:p.terminate();p.wait(timeout=10)
    logbytes=log.read_bytes();assert TOKEN.encode() not in logbytes and PASSWORD.encode() not in logbytes and HASH.encode() not in logbytes

def request(port,method='GET',path='/owner-bootstrap.php',fields=None,cookie=None,extra=None):
    c=http.client.HTTPConnection('127.0.0.1',port,timeout=10);headers={**(extra or {})};body=None
    if cookie:headers['Cookie']=cookie
    if fields is not None:body=urllib.parse.urlencode(fields);headers['Content-Type']='application/x-www-form-urlencoded'
    c.request(method,path,body,headers);r=c.getresponse();data=r.read().decode(errors='replace');result=r.status,dict(r.getheaders()),data;c.close();assert TOKEN not in data and HASH not in data and PASSWORD not in data;return result

def form(port,cookie=None):
    status,h,b=request(port,cookie=cookie);assert status==200,status
    assert h['Cache-Control'].startswith('no-store') and h['Referrer-Policy']=='no-referrer' and 'noindex' in h['X-Robots-Tag']
    if cookie is None:
        assert 'secure' in h['Set-Cookie'].lower() and 'httponly' in h['Set-Cookie'].lower() and 'samesite=strict' in h['Set-Cookie'].lower();cookie=h['Set-Cookie'].split(';')[0]
    f=Form(b).values;assert {'csrf','nonce'}<=f.keys();return cookie,f

def payload(fields,token=TOKEN,password=PASSWORD,login='owner'):
    return {**fields,'setup_token':token,'login_name':login,'display_name':'Synthetic Owner','password':password,'confirmation':password}

with tempfile.TemporaryDirectory(prefix='hybrid-owner-test-') as name:
    tmp=Path(name).resolve();root,env=fixture(tmp,'owner-test')
    with server(tmp,env,True) as port:
        status,h,_=request(port);assert status==404 and 'Set-Cookie' not in h and count(root)==0
        grant(root,env,site_id='another-site');assert request(port)[0]==404
        grant(root,env,issued_at=int(time.time())-1801,expires_at=int(time.time())-1);assert request(port)[0]==404
        grant(root,env,expires_at=int(time.time())+7200);assert request(port)[0]==404
        cfg=grant(root,env);assert request(port,path='/owner-bootstrap.php?code=not-a-secret')[0]==404
        if os.name!='nt':
            (root/'private/config/owner-bootstrap.json').chmod(0o644);assert request(port)[0]==404;(root/'private/config/owner-bootstrap.json').chmod(0o600)
        assert request(port,'PUT')[0]==405
        assert request(port,'POST',fields=payload({'csrf':'wrong','nonce':'wrong'}))[0]==403
        cookie,f=form(port);bad=payload(f);bad['nonce']='wrong';assert request(port,'POST',fields=bad,cookie=cookie)[0]==403
        assert request(port,'POST',fields=payload(f),cookie=cookie)[0]==403  # nonce consumed
        cookie,f=form(port,cookie);bad=payload(f);bad['confirmation']='mismatch';assert request(port,'POST',fields=bad,cookie=cookie)[0]==400 and count(root)==0
        cookie,f=form(port,cookie);assert request(port,'POST',fields=payload(f,'0'*64),cookie=cookie)[0]==403 and count(root)==0
        cookie,f=form(port,cookie);status,h,_=request(port,'POST',fields=payload(f),cookie=cookie);assert status==303 and h['Location']=='login.php' and count(root)==1
        assert request(port)[0]==404 and request(port,'POST',fields=payload(f),cookie=cookie)[0]==404
        assert request(port,path='/private/config/owner-bootstrap.json')[0]==404
        with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:
            assert db.execute('select count(*) from cms_user_roles where role_key="admin"').fetchone()[0]==1
            audit=db.execute('select action,object_id,details_json from cms_audit_events').fetchall();assert sum(row[0]=='auth.owner_bootstrap_complete' for row in audit)==1 and TOKEN not in str(audit) and HASH not in str(audit) and PASSWORD not in str(audit)
            hashed=db.execute('select password_hash from cms_users').fetchone()[0];assert hashed!=PASSWORD
        # No automatic login; normal login works with the password the fixture owner chose.
        status,h,b=request(port,path='/login.php');assert status==200;cookie=h['Set-Cookie'].split(';')[0];f=Form(b).values
        status,h,_=request(port,'POST',path='/login.php',cookie=cookie,fields={**f,'login_name':'owner','password':PASSWORD});assert status==303 and h['Location']=='admin-dashboard.php'
        with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:db.execute("UPDATE cms_users SET status='disabled'");db.commit()
        assert request(port)[0]==404  # no reset/recovery even if every account disabled
    with server(tmp,env,False) as port:
        assert request(port,extra={'X-Forwarded-Proto':'https','Forwarded':'proto=https'})[0]==404
    # Separate fresh instance: globally limited even across separate browser sessions.
    root2,env2=fixture(tmp,'limit-test');grant(root2,env2)
    with server(tmp,env2,True) as port:
        for _ in range(12):
            cookie,f=form(port);assert request(port,'POST',fields=payload(f,'0'*64),cookie=cookie)[0]==403
        cookie,f=form(port);assert request(port,'POST',fields=payload(f),cookie=cookie)[0]==429 and count(root2)==0
    # Concurrent consumers using separate PHP processes, including incorrect site-state and rollback.
    helper=tmp/'consume.php';helper.write_text('''<?php require $argv[1].'/core/app/split-runtime.php';require $argv[1].'/core/app/split-owner-bootstrap.php';$_SERVER['HTTPS']='on';$site=splitSiteInstance();$cfg=splitOwnerBootstrapConfig($site['site_id'],time());echo splitOwnerBootstrapConsume(splitCmsDatabase(),$site['site_id'],$cfg['provision_id'],getenv('FIXTURE_TOKEN'),getenv('FIXTURE_LOGIN'),'Synthetic',getenv('FIXTURE_PASSWORD'),getenv('FIXTURE_PASSWORD'));''')
    root3,env3=fixture(tmp,'race-test');grant(root3,env3)
    def consume(login):return run(['php',str(helper),str(ROOT)],{**env3,'FIXTURE_TOKEN':TOKEN,'FIXTURE_PASSWORD':PASSWORD,'FIXTURE_LOGIN':login})
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:out=list(pool.map(consume,['one','two']))
    assert sorted(out)==['created','unavailable'] and count(root3)==1,out
    # Existing CLI path must not create another administrator after web success.
    run(['php',str(ROOT/'core/bin/bootstrap-admin.php'),'cli-other','Synthetic'],{**env3,'CMS_BOOTSTRAP_PASSWORD':PASSWORD},expected=1);assert count(root3)==1
    # CLI-first and web-first contenders serialize against the same fresh DB.
    root5,env5=fixture(tmp,'cli-race-test');grant(root5,env5)
    def web_claim():return run(['php',str(helper),str(ROOT)],{**env5,'FIXTURE_TOKEN':TOKEN,'FIXTURE_PASSWORD':PASSWORD,'FIXTURE_LOGIN':'web'})
    def cli_claim():
        p=subprocess.run(['php',str(ROOT/'core/bin/bootstrap-admin.php'),'cli-owner','Synthetic'],env={**env5,'CMS_BOOTSTRAP_PASSWORD':PASSWORD},capture_output=True,timeout=30);return p.returncode
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        w=pool.submit(web_claim);c=pool.submit(cli_claim);web=w.result();cli=c.result()
    assert count(root5)==1 and ((web=='created' and cli!=0) or (web=='unavailable' and cli==0)),(web,cli)
    root4,env4=fixture(tmp,'rollback-test');grant(root4,env4)
    with contextlib.closing(sqlite3.connect(root4/'private/state/cms.sqlite')) as db:db.execute("CREATE TRIGGER fail_grant BEFORE INSERT ON cms_user_roles BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");db.commit()
    run(['php',str(helper),str(ROOT)],{**env4,'FIXTURE_TOKEN':TOKEN,'FIXTURE_PASSWORD':PASSWORD,'FIXTURE_LOGIN':'one'},expected=1)
    with contextlib.closing(sqlite3.connect(root4/'private/state/cms.sqlite')) as db:
        assert db.execute('select count(*) from cms_users').fetchone()[0]==0 and db.execute('select count(*) from cms_audit_events').fetchone()[0]==0
        db.execute('DROP TRIGGER fail_grant');db.commit()
    assert run(['php',str(helper),str(ROOT)],{**env4,'FIXTURE_TOKEN':TOKEN,'FIXTURE_PASSWORD':PASSWORD,'FIXTURE_LOGIN':'one'})=='created'
    # Full backup may never transport or restore the ephemeral grant.
    backup=tmp/'backup';run(['php',str(ROOT/'core/bin/create-instance-backup.php'),str(root4),str(backup),'--confirm-stopped','--confirm-encrypted-storage','--confirm-private-target'],env4,expected=1);assert not backup.exists()
print('Owner bootstrap: no default/HTTP/proxy/query access, expiry and site binding, private mode, CSRF/nonce, rate limit, atomic rollback and concurrent single admin, normal login, no grant backup, no token/password logging passed.')
