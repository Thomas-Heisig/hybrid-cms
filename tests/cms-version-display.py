#!/usr/bin/env python3
"""Run against a fresh demo Split distribution: python3 tests/cms-version-display.py /path/to/demo."""
import hashlib, html, http.cookiejar, json, os, re, socket, sqlite3, subprocess, sys, time
import urllib.error, urllib.parse, urllib.request
from pathlib import Path
root = Path(sys.argv[1]).resolve(); env = dict(os.environ, CMS_INSTANCE_ROOT=str(root), CMS_BOOTSTRAP_PASSWORD='synthetic-testing-only-password')
assert not (root/'private/state/cms.sqlite').exists(), 'Fresh fixture required'
for args in [('initialize-split-databases.php',str(root)), ('initialize-site.php',), ('bootstrap-admin.php','qa-admin','Test')]:
    subprocess.run(['php',str(root/'core/bin'/args[0]),*args[1:]],env=env,check=True)
(root/'sessions').mkdir()
release=root/'release-manifest.json'; raw=release.read_bytes(); pin=json.loads(raw)['coreSourceCommit']
program=root/'split-program-manifest.json'; program_raw=program.read_bytes()
metadata=root/'core/config/core-release.json'; metadata_raw=metadata.read_bytes(); declared=json.loads(metadata_raw)['version']
assert json.loads(raw)['coreVersion']==declared
with sqlite3.connect(root/'private/state/cms.sqlite') as db: actor=db.execute("select user_id from cms_users where login_name='qa-admin'").fetchone()[0]
with sqlite3.connect(root/'private/state/content.sqlite') as db:
    id='1'*32; stamp='2025-01-01T10:00:00Z'; db.execute('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)',('demo',id,stamp,actor))
    db.execute('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',('demo',id,id,1,'post','default','Version fixture','version-fixture','de','plain','"Public text"','{}','published',1,actor,stamp))
    db.execute('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)',('demo',id,id,stamp,'/version-fixture'))
    legacy='2'*32; slots={'s0001':'Legacy text'}
    db.execute('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)',('demo',legacy,stamp,actor))
    db.execute('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',('demo',legacy,legacy,1,'page','default','Legacy fixture','legacy-fixture','de','plain',json.dumps(json.dumps(slots)),'{}','published',1,actor,stamp))
    db.execute('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)',('demo',legacy,legacy,stamp,'/legacy-fixture'))
resource=root/'content-data/site-resources/templates';resource.mkdir(parents=True)
source=b'<!doctype html><html><head><title>{{HCMS_TITLE}}</title></head><body><main><p>{{HCMS_s0001}}</p></main><footer>Original footer</footer></body></html>'
(resource/'legacy.html').write_bytes(source)
(root/'private/config/trusted-presentation.json').write_text(json.dumps({'schema':1,'site_id':'demo','pages':{'legacy.html':{'file':'templates/legacy.html','sha256':hashlib.sha256(source).hexdigest(),'content_id':legacy,'slots':{'s0001':'text'}}},'assets':{}}))
content=root/'private/state/content.sqlite'; initial=hashlib.sha256(content.read_bytes()).hexdigest()
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**kw): return None
def client(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
admin,guest=client(),client()
with socket.socket() as sock: sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
base=f'http://127.0.0.1:{port}'; server=subprocess.Popen(['php','-d','session.save_path='+str(root/'sessions'),'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
def req(c,path,fields=None,status=200):
    data=None if fields is None else urllib.parse.urlencode(fields).encode()
    try: result=c.open(base+path,data=data,timeout=20)
    except urllib.error.HTTPError as error: result=error
    with result:
        body=result.read().decode(); assert result.status==status,(path,result.status,body[:300]); assert not re.search(r'(Warning|Fatal error|Notice|Deprecated):',body)
        return body
def hidden(body,key): return re.search(r'name="'+key+r'" value="([^"]*)"',body)[1]
def badge(c, path, expected):
    body=req(c,path); assert ('cms-public-version' in body)==expected,(path,expected,body[-300:]); return html.unescape(body)
try:
    for _ in range(100):
        try: req(guest,'/health.php');break
        except OSError: time.sleep(.1)
    login=req(admin,'/login.php'); req(admin,'/login.php',{'csrf':hidden(login,'csrf'),'login_name':'qa-admin','password':env['CMS_BOOTSTRAP_PASSWORD']},303)
    dash=req(admin,'/admin-dashboard.php'); assert 'Hybrid CMS · v'+declared in dash and 'Core '+pin[:12] in dash
    sidebar=dash.split('<aside class="cms-sidebar"',1)[1].split('</aside>',1)[0]; assert sidebar.index('cms-admin-info')<sidebar.index('cms-version-badge')<sidebar.index('Website ansehen') and 'Website-Diagnose' in sidebar and 'Hybrid CMS · Demo' in sidebar
    assert 'cms-mobile-menu-panel' in dash and dash.count('cms-admin-info')==2
    breadcrumb=dash.split('<div class="cms-breadcrumb">',1)[1].split('</div>',1)[0]; assert 'cms-version-badge' not in breadcrumb
    url='/index.php?seite=version-fixture'; pinned='/index.php?seite=legacy-fixture'; badge(guest,url,False); assert 'Original footer' in badge(guest,pinned,False)
    page=req(admin,'/admin-website.php'); assert 'name="public_cms_version"' in page
    def set_option(value):
        page=req(admin,'/admin-website.php'); req(admin,'/admin-website.php',dict(csrf=hidden(page,'csrf'),expected_revision=hidden(page,'expected_revision'),action='save',enabled='0',home_enabled='0',footer_note='',home_heading='',archive_heading='',public_cms_version=value,**{f'{name}[0][{key}]':'' for name in ['navigation','footer_links','home_cards','archive_cards'] for key in ['label','target']+(['media_id'] if 'cards' in name else [])}),303)
    set_option('1'); assert 'Hybrid CMS v'+declared+' · Core '+pin[:12] in badge(guest,url,True); assert 'Hybrid CMS v'+declared+' · Core '+pin[:12] in badge(guest,pinned,True)
    version=json.loads(raw)
    # A legacy release without explicit committed metadata gets only its development pin.
    old_program=json.loads(program_raw); del old_program['files']['core/config/core-release.json']; program.write_text(json.dumps(old_program));metadata.unlink();release.write_text(json.dumps({**version,'coreVersion':None}))
    assert 'Entwicklungsstand' in req(admin,'/admin-dashboard.php') and 'Entwicklungsstand' in badge(guest,url,True)
    release.write_text(json.dumps({**version,'coreVersion':'1.2.3'})); assert 'Entwicklungsstand' in req(admin,'/admin-dashboard.php') and 'v1.2.3' not in badge(guest,url,True)
    metadata.write_bytes(metadata_raw); program.write_bytes(program_raw); release.write_bytes(raw)
    # A valid-looking but wrong manifest version and tampered committed declaration fail safe.
    release.write_text(json.dumps({**version,'coreVersion':'1.2.3'})); assert 'Lokal / nicht bestätigt' in req(admin,'/admin-dashboard.php'); badge(guest,url,False)
    perf=req(admin,'/admin-performance.php'); check=req(admin,'/admin-performance.php',dict(csrf=hidden(perf,'csrf'),action='release-check')); assert 'Deklarierte Core-Release-Version' in check and 'Release-Prüfung nicht bestanden' in check
    release.write_bytes(raw); metadata.write_bytes(metadata_raw + b' '); assert 'Lokal / nicht bestätigt' in req(admin,'/admin-dashboard.php');badge(guest,url,False);metadata.write_bytes(metadata_raw)
    for changed in [b'{malformed',json.dumps({**version,'coreSourceCommit':'f'*40}).encode(),json.dumps({**version,'coreVersion':'<script>bad</script>'}).encode()]:
        release.write_bytes(changed); assert 'Hybrid CMS · Lokal / nicht bestätigt' in req(admin,'/admin-dashboard.php');badge(guest,url,False)
    release.unlink(); assert 'Hybrid CMS · Lokal / nicht bestätigt' in req(admin,'/admin-dashboard.php'); badge(guest,url,False)
    release.write_bytes(raw); program.unlink(); assert 'Hybrid CMS · Lokal / nicht bestätigt' in req(admin,'/admin-dashboard.php');badge(guest,url,False)
    program.write_bytes(program_raw); set_option('0'); badge(guest,url,False); badge(guest,pinned,False)
    assert hashlib.sha256(content.read_bytes()).hexdigest()==initial
    print('CMS version HTTP: admin identity, default off, explicit opt-in, declared prerelease vs development fallback, absent/malformed/mismatched manifests, opt-out and identical content DB PASS')
finally:
    release.write_bytes(raw); program.write_bytes(program_raw); metadata.write_bytes(metadata_raw); server.terminate();server.wait(timeout=5)
