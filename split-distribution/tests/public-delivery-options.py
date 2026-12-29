#!/usr/bin/env python3
"""Synthetic HTTP and filesystem probes for additive delivery settings."""
import hashlib
import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT=Path(__file__).resolve().parents[1]
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None

def run(root, *args, **env):
    p=subprocess.run(args,cwd=root,env={**os.environ,'CMS_INSTANCE_ROOT':str(root),**env},capture_output=True,text=True,timeout=60)
    assert p.returncode==0,(args,p.stdout,p.stderr)
    return p.stdout

def sha(path): return hashlib.sha256(path.read_bytes()).hexdigest()

def fixture(root):
    for sub in ('core','public','tools'):
        shutil.copytree(ROOT/sub,root/sub)
    (root/'content-data/site-config').mkdir(parents=True)
    (root/'private/state').mkdir(parents=True)
    (root/'sessions').mkdir()
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':'delivery-fixture','site_key':'delivery-fixture','site_name':'Delivery Fixture','language':'de'}))
    run(root,'php','core/bin/initialize-split-databases.php',str(root))
    run(root,'php','core/bin/initialize-site.php')
    run(root,'php','core/bin/bootstrap-admin.php','delivery-admin','Delivery Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-private-password-2026')
    # The test distribution manifest may also contain test files. Only copy the installed program paths.
    source=json.loads((ROOT/'split-program-manifest.json').read_text())
    source['files']={k:v for k,v in source['files'].items() if k.startswith(('core/','public/','tools/'))}
    (root/'split-program-manifest.json').write_text(json.dumps(source))
    shutil.copyfile(ROOT/'release-manifest.json',root/'release-manifest.json')
    return source

with tempfile.TemporaryDirectory(prefix='delivery-fixture-') as tmp:
    # The standalone preflight works before any instance exists and uses this actual PHP's memory SQLite.
    probe_root=Path(tmp)/'unsupported';probe_root.mkdir();(probe_root/'private/state').mkdir(parents=True)
    env={**os.environ,'CMS_INSTANCE_ROOT':str(probe_root)}
    preflight=subprocess.run(['php',str(ROOT/'core/bin/check-host-capabilities.php'),'--sqlite-only'],env=env,capture_output=True,text=True,timeout=30)
    assert preflight.returncode==0,(preflight.stdout,preflight.stderr)
    sqlite=json.loads(preflight.stdout)['sqlite']
    assert sqlite['ready'] and sqlite['version_ready'] and sqlite['json'] and sqlite['upsert'] and sqlite['window'] and sqlite['foreign_keys']
    missing=subprocess.run(['php','-n',str(ROOT/'core/bin/check-host-capabilities.php'),'--sqlite-only'],env=env,capture_output=True,text=True,timeout=30)
    # On a build with statically compiled PDO/JSON, -n may still be fully compatible.
    # Otherwise prove actual unsupported runtime is rejected before creating even a lock file.
    if missing.returncode==2:
        assert not json.loads(missing.stdout)['sqlite']['ready']
        for command in [['initialize-split-databases.php',str(probe_root)],['initialize-site.php'],['bootstrap-admin.php','probe-admin','Probe Admin']]:
            refusal=subprocess.run(['php','-n',str(ROOT/'core/bin'/command[0]),*command[1:]],env=env,capture_output=True,text=True,timeout=30)
            assert refusal.returncode!=0 and 'PDO SQLite' in (refusal.stdout+refusal.stderr),(command,refusal.stdout,refusal.stderr)
        assert not list((probe_root/'private/state').iterdir())
    else:
        assert missing.returncode==0 and json.loads(missing.stdout)['sqlite']['ready']
    assert not list((probe_root/'private/state').iterdir())
    root=Path(tmp)/'instance';root.mkdir();manifest=fixture(root)
    config=root/'content-data/site-config/public-delivery.json';state=root/'private/state'
    scan=json.loads(run(root,'php','core/bin/check-host-capabilities.php'))
    assert scan['databases'] and scan['sqlite'] and scan['sqlite_ready'] and scan['sqlite_version']==sqlite['version'] and scan['atomic_probe'] is True and scan['cli_php'] is True
    assert not list(state.glob('.delivery-probe-*')) and not config.exists()
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    url=f'http://127.0.0.1:{port}'; env={**os.environ,'CMS_INSTANCE_ROOT':str(root)}
    server=subprocess.Popen(['php','-d','session.save_path='+str(root/'sessions'),'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    def client(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
    guest,admin,editor=client(),client(),client()
    def request(c,path,fields=None,status=200):
        data=None if fields is None else urllib.parse.urlencode(fields).encode()
        try: res=c.open(url+path,data=data,timeout=30)
        except urllib.error.HTTPError as error: res=error
        with res:
            body=res.read().decode(); assert res.status==status,(path,res.status,status,body[:300])
            assert 'synthetic-private-password' not in body and 'Warning</b>' not in body,body[:300]
            return body
    def token(body):return html.unescape(re.search(r'name="csrf" value="([^"]+)"',body).group(1))
    def revision(body):return html.unescape(re.search(r'name="revision" value="([^"]+)"',body).group(1))
    def save(body,mode='2',cache='0',ttl='300',status=303,csrf=None):
        return request(admin,'/admin-performance.php',{'csrf':csrf if csrf is not None else token(body),'action':'save','revision':revision(body),'mode':mode,'cache':cache,'ttl':ttl},status)
    try:
        for _ in range(50):
            try:request(guest,'/health.php');break
            except OSError:time.sleep(.1)
        else:raise AssertionError('no fixture server')
        request(guest,'/admin-performance.php',status=303)
        login=request(admin,'/login.php');request(admin,'/login.php',{'csrf':token(login),'login_name':'delivery-admin','password':'synthetic-private-password-2026'},303)
        page=request(admin,'/admin-performance.php'); assert 'Hosting-Scanner' in page and 'type="range"' in page and 'Dynamisch (0)' in page and not config.exists()
        assert 'SQLite-Version dieser PHP-Laufzeit' in page and scan['sqlite_version'] in page and 'Web-PHP und PHP-Kommandozeile' in page and 'SQLite JSON (Publikationsschutz)' in page
        before=sha(root/'private/state/content.sqlite')
        request(admin,'/admin-performance.php',{'csrf':token(page),'action':'scan'})
        assert not list(state.glob('.delivery-probe-*')) and not config.exists()
        # CSRF, incompatible cache mode, TTL, and optimistic concurrency.
        save(page,mode='0',cache='1',status=400);save(page,ttl='901',status=400);save(page,csrf='bad',status=403)
        assert not config.exists()
        save(page); assert json.loads(config.read_text())['mode']=='static' and not json.loads(config.read_text())['html_cache']['enabled']
        save(page,mode='0',status=400)
        assert 'Delivery Fixture' in request(guest,'/index.php')  # static preference never shuts down PHP
        page=request(admin,'/admin-performance.php')
        if scan['cache_ready']:
            save(page,mode='1',cache='1'); assert json.loads(config.read_text())['html_cache']['enabled']
        else:
            save(page,mode='1',cache='1',status=400)
        page=request(admin,'/admin-performance.php');save(page,mode='0');assert not json.loads(config.read_text())['html_cache']['enabled']
        config.write_text('{broken');page=request(admin,'/admin-performance.php');assert 'gespeicherte Konfiguration ist ungültig' in page;save(page,mode='0')
        # Read-only real hash verification and damage detection.
        page=request(admin,'/admin-performance.php');expected=sha(root/'split-program-manifest.json')
        result=request(admin,'/admin-performance.php',{'csrf':token(page),'action':'release-check','expected_commit':manifest['source_commit'],'expected_manifest_hash':expected})
        assert 'Manifest-Prüfung bestanden' in result and expected in result,result[-1000:]
        wrong=request(admin,'/admin-performance.php',{'csrf':token(result),'action':'release-check','expected_manifest_hash':'0'*64})
        assert 'Release-Prüfung nicht bestanden' in wrong
        target=root/'public/assets/public.css';original=target.read_bytes();target.write_bytes(original+b'\n/* alteration */')
        damaged=request(admin,'/admin-performance.php',{'csrf':token(wrong),'action':'release-check'});assert 'Release-Prüfung nicht bestanden' in damaged and 'public/assets/public.css' in damaged
        target.write_bytes(original)
        assert sha(root/'private/state/content.sqlite')==before
        # A normal editor may not scan, change modes, or inspect hashes.
        editor_admin=request(admin,'/admin.php');request(admin,'/admin.php',{'csrf':token(editor_admin),'action':'create-user','login_name':'delivery-editor','display_name':'Synthetic Editor','email':'','role_key':'editor','password':'synthetic-editor-password-2026'},303)
        e=request(editor,'/login.php');request(editor,'/login.php',{'csrf':token(e),'login_name':'delivery-editor','password':'synthetic-editor-password-2026'},303)
        request(editor,'/admin-performance.php',status=403)
    finally:server.terminate();server.wait(timeout=10)
print('Delivery options: actual host probe, role/CSRF/revision, default/optional modes, unchanged contents, real SHA-256 integrity and tamper rejection passed.')
