#!/usr/bin/env python3
import hashlib, html, http.cookiejar, json, os, re, shutil, socket, sqlite3, subprocess, tempfile, time, urllib.error, urllib.parse, urllib.request
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kw): return None

def run(root,*args,**kwargs):
    p=subprocess.run(args,cwd=root,env={**os.environ,'CMS_INSTANCE_ROOT':str(root),**kwargs},capture_output=True,text=True,timeout=60)
    assert p.returncode==0,(args,p.stdout,p.stderr)
    return p.stdout
with tempfile.TemporaryDirectory(prefix='git-editorial-fixture-') as tmp:
    root=Path(tmp)/'instance';root.mkdir()
    for sub in ('core','public'):
        shutil.copytree(ROOT/sub,root/sub)
    (root/'content-data/site-config').mkdir(parents=True);(root/'private/state').mkdir(parents=True);(root/'sessions').mkdir()
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':'git-test','site_key':'git-test','site_name':'Git Fixture','language':'de'}))
    run(root,'php','core/bin/initialize-split-databases.php',str(root));run(root,'php','core/bin/initialize-site.php');run(root,'php','core/bin/bootstrap-admin.php','git-admin','Git Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-private-password-2026')
    with sqlite3.connect(root/'private/state/cms.sqlite') as db:actor=db.execute("SELECT user_id FROM cms_users WHERE login_name='git-admin'").fetchone()[0]
    path=root/'private/state/content.sqlite';stamp='2024-01-01T10:00:00Z';ids=[f'{i:032x}' for i in range(1,5)]
    with sqlite3.connect(path) as db:
        for id,slug,title,summary,body,life,meta in [(ids[0],'listed','Original title','Original intro','Original text','published','{}'),(ids[1],'unlisted','UNLISTED_SENTINEL','','No do not export','published','{"public_unlisted":true}'),(ids[2],'draft','DRAFT_SENTINEL','','DRAFT_BODY','draft','{}'),(ids[3],'complex','Complex','',':::block public complex','published','{}')]:
            db.execute('INSERT INTO content_items(site_id,content_id,created_at,created_by) VALUES(?,?,?,?)',('git-test',id,stamp,actor))
            db.execute('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',('git-test',id,id,1,'post','default',title,slug,summary,'de','structured',json.dumps(body),meta,life,1,actor,stamp))
            if life=='published':db.execute('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)',('git-test',id,id,stamp,'/'+slug))
    before=hashlib.sha256(path.read_bytes()).hexdigest()
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    url=f'http://127.0.0.1:{port}';server=subprocess.Popen(['php','-d','session.save_path='+str(root/'sessions'),'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env={**os.environ,'CMS_INSTANCE_ROOT':str(root)},stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    def client():return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
    admin,guest=client(),client()
    def request(c,path,fields=None,status=200):
        data=None if fields is None else urllib.parse.urlencode(fields,doseq=True).encode()
        try:res=c.open(url+path,data=data,timeout=30)
        except urllib.error.HTTPError as error:res=error
        with res:
            body=res.read().decode();assert res.status==status,(path,res.status,status,body[:300]);assert 'Warning</b>' not in body,body[:300];return body
    def hidden(page,key):return html.unescape(re.search(r'name="'+key+r'" value="([^"]+)"',page).group(1))
    route='/admin-git-editorial.php'
    def export(page,id,status=200):return request(admin,route,{'csrf':hidden(page,'csrf'),'action':'export','id':id,'confirm':'1'},status)
    def preview(page,p,status=200):return request(admin,route,{'csrf':hidden(page,'csrf'),'action':'preview','package_text':json.dumps(p)},status)
    def apply(page,fields,conflicts='0',status=200):return request(admin,route,{'csrf':hidden(page,'csrf'),'action':'apply','generation':hidden(page,'generation'),'package':hidden(page,'package'),'fields[]':fields,'confirm':'1','conflicts':conflicts},status)
    try:
        for _ in range(50):
            try:request(guest,'/health.php');break
            except OSError:time.sleep(.1)
        else:raise AssertionError('no server')
        request(guest,route,status=303)
        page=request(admin,'/login.php');request(admin,'/login.php',{'csrf':hidden(page,'csrf'),'login_name':'git-admin','password':'synthetic-private-password-2026'},303)
        page=request(admin,route);assert 'Ausgeschaltet' in page;export(page,ids[0],400)
        request(admin,route,{'csrf':hidden(page,'csrf'),'action':'toggle','enabled':'1','revision':hidden(page,'revision')},303)
        page=request(admin,route);assert 'Original title' in page and 'UNLISTED_SENTINEL' not in page and 'DRAFT_SENTINEL' not in page
        export(page,ids[1],400);export(page,ids[2],400)
        package=json.loads(export(page,ids[0]));assert set(package['fields'])=={'title','summary','body'} and package['fields']['body']=='Original text'
        complex_package=json.loads(export(page,ids[3]));assert 'body' not in complex_package['fields']
        assert hashlib.sha256(path.read_bytes()).hexdigest()==before
        wrong=dict(package,base_sha256='0'*64);preview(page,wrong,400)
        wrong=dict(package,site_id='other');preview(page,wrong,400)
        # A local unsaved/publication-independent working revision conflicts on title only.
        run(root,'php','-r',f'require "core/app/split-runtime.php";splitUpdateDraft("{ids[0]}",1,"Local title","listed","Original intro","Original text","{actor}");')
        proposal=json.loads(json.dumps(package));proposal['fields']['title']='Git title';proposal['fields']['summary']='Git intro';proposal['fields']['body']='Git text'
        review=preview(page,proposal);assert 'Konflikt: CMS und Git' in review and 'Local title' in review and 'Git intro' in review
        apply(review,['title'],status=400)
        # Re-preview after refusal, adopt two clean fields only; keep local title.
        review=preview(page,proposal);applied=apply(review,['summary','body']);assert 'Neuer Entwurf, Fassung 3' in applied
        with sqlite3.connect(path) as db:
            latest=db.execute('SELECT title,summary,body_json,lifecycle FROM content_versions WHERE content_id=? ORDER BY version_no DESC LIMIT 1',(ids[0],)).fetchone();assert latest==('Local title','Git intro',json.dumps('Git text'),'draft'),latest
        public=request(guest,'/index.php?seite=listed');assert 'Original title' in public and 'Git intro' not in public and 'Local title' not in public
        review=preview(page,proposal);assert 'Konflikt: CMS und Git' in review and 'Bereits im CMS vorhanden' in review
        apply(review,['title'],conflicts='1');
        with sqlite3.connect(path) as db:assert db.execute('SELECT title FROM content_versions WHERE content_id=? ORDER BY version_no DESC LIMIT 1',(ids[0],)).fetchone()[0]=='Git title'
        # No one can export after public withdrawal, even held JSON cannot resurrect it.
        with sqlite3.connect(path) as db:db.execute('UPDATE content_publications SET expires_at=? WHERE content_id=?',('2024-01-02T10:00:00Z',ids[0]))
        page=request(admin,route);export(page,ids[0],400);preview(page,proposal,400)
    finally:server.terminate();server.wait(timeout=10)
print('Optional Git editorial: role/CSRF, public-only projection, no content writes during export, real baseline hash, per-field conflicts and draft-only adoption passed.')
