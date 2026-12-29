#!/usr/bin/env python3
"""Two isolated real CMS instances: targeted redirect transfer and public text draft."""
import contextlib,hashlib,html,http.cookiejar,json,os,re,shutil,socket,sqlite3,subprocess,tempfile,time,urllib.error,urllib.parse,urllib.request
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
SITE='sync-fixture';STAMP='2025-01-01T00:00:00Z';IDS=['1'*32,'2'*32,'3'*32,'4'*32];RED=['a'*32,'b'*32,'c'*32]
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kw): return None
def run(root,*args,**kwargs):
    p=subprocess.run(args,cwd=root,env={**os.environ,'CMS_INSTANCE_ROOT':str(root),**kwargs},capture_output=True,text=True,timeout=60)
    assert p.returncode==0,(args,p.stdout,p.stderr);return p.stdout
def db(root):return sqlite3.connect(root/'private/state/content.sqlite')
def filehash(root):return hashlib.sha256((root/'private/state/content.sqlite').read_bytes()).hexdigest()
def hidden(body,key):return html.unescape(re.search(r'name="'+key+r'" value="([^"]+)"',body).group(1))
def fixture(root,source=False):
    root.mkdir()
    for sub in ('core','public'):shutil.copytree(ROOT/sub,root/sub)
    (root/'content-data/site-config').mkdir(parents=True);(root/'private/state').mkdir(parents=True);(root/'sessions').mkdir()
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':SITE,'site_key':SITE,'site_name':'Sync fixture','language':'de'}))
    (root/'content-data/site-config/git-editorial.json').write_text(json.dumps({'schema_version':1,'site_id':SITE,'enabled':True}))
    run(root,'php','core/bin/initialize-split-databases.php',str(root));run(root,'php','core/bin/initialize-site.php')
    run(root,'php','core/bin/bootstrap-admin.php','sync-admin','Sync Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-private-sync-password')
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as cms:actor=cms.execute("SELECT user_id FROM cms_users WHERE login_name='sync-admin'").fetchone()[0]
    with contextlib.closing(db(root)) as conn:
        for id,slug,title,summary,body,life,meta in [
            (IDS[0],'canonical','Canonical article','Intro','Original text','published','{}'),
            (IDS[1],'unlisted','UNLISTED_SENTINEL','','PRIVATE_STUB_BODY','published','{"public_unlisted":true}'),
            (IDS[2],'other','Other public article','','Other public text','published','{}'),
            (IDS[3],'draft','DRAFT_SENTINEL','','PRIVATE_DRAFT_BODY','draft','{}')]:
            conn.execute('INSERT INTO content_items(site_id,content_id,created_at,created_by) VALUES(?,?,?,?)',(SITE,id,STAMP,actor))
            conn.execute('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(SITE,id,id,1,'post','default',title,slug,summary,'de','structured',json.dumps(body),meta,life,1,actor,STAMP))
            if life=='published':conn.execute('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)',(SITE,id,id,STAMP,'/'+slug))
        if source:
            conn.execute('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(SITE,'5'*32,IDS[0],2,'post','default','Canonical article','canonical','Intro','de','structured',json.dumps('New source text'),'{}','published',1,actor,'2025-02-01T00:00:00Z'))
            conn.execute('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)',(SITE,IDS[0],'5'*32,'2025-02-01T00:00:00Z','/canonical'))
        for i,id in enumerate(RED):
            target=IDS[0] if source and i<2 else IDS[1] if i==0 else None if i==1 else IDS[2]
            status='resolved' if target else 'unresolved'
            conn.execute('INSERT INTO content_redirects(site_id,redirect_id,legacy_namespace,legacy_source_id,old_path,new_path,source,created_at,target_content_id,resolution_status) VALUES(?,?,?,?,?,?,?,?,?,?)',(SITE,id,'classic',str(i),f'/legacy-{i}','/imported-original','IMPORT_PROVENANCE_SENTINEL',STAMP,target,status))
        conn.commit()
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server=subprocess.Popen(['php','-d','session.save_path='+str(root/'sessions'),'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env={**os.environ,'CMS_INSTANCE_ROOT':str(root)},stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
    def req(path,fields=None,status=200,client=opener):
        data=None if fields is None else urllib.parse.urlencode(fields,doseq=True).encode()
        try:resp=client.open(f'http://127.0.0.1:{port}'+path,data=data,timeout=40)
        except urllib.error.HTTPError as error:resp=error
        with resp:
            body=resp.read().decode();assert resp.status==status,(path,resp.status,status,body[:300]);assert 'Warning</b>' not in body;return body
    for _ in range(100):
        try:req('/health.php');break
        except OSError:time.sleep(.1)
    else:raise AssertionError('no server')
    req('/admin-content-sync.php',status=303)
    page=req('/login.php');req('/login.php',{'csrf':hidden(page,'csrf'),'login_name':'sync-admin','password':'synthetic-private-sync-password'},303)
    return server,req,actor
def ids_state(root):
    with contextlib.closing(db(root)) as conn:return conn.execute('SELECT redirect_id,target_content_id,resolution_status,old_path,new_path,source,created_at FROM content_redirects ORDER BY redirect_id').fetchall()
with tempfile.TemporaryDirectory(prefix='targeted-sync-') as tmp:
    target=Path(tmp)/'target';source=Path(tmp)/'source'
    servers=[]
    try:
        tserver,t,actor=fixture(target);servers.append(tserver)
        sserver,s,_=fixture(source,True);servers.append(sserver)
        route='/admin-content-sync.php'
        page=t(route);csrf=hidden(page,'csrf');spage=s(route);scsrf=hidden(spage,'csrf')
        original=ids_state(target);src_before=filehash(source);dst_before=filehash(target)
        baseline=t(route,{'csrf':csrf,'action':'baseline','ids[]':RED,'confirm':'1'})
        assert 'IMPORT_PROVENANCE_SENTINEL' not in baseline and 'UNLISTED_SENTINEL' not in baseline and '/legacy-' not in baseline
        b=json.loads(baseline);assert b['phase']=='baseline' and len(b['rows'])==3
        assert filehash(target)==dst_before
        delta=s(route,{'csrf':scsrf,'action':'derive','package_text':baseline})
        d=json.loads(delta);assert len(d['rows'])==2 and all(r['proposed_target']==IDS[0] for r in d['rows'])
        assert filehash(source)==src_before
        with contextlib.closing(db(source)) as conn:
            conn.execute('UPDATE content_redirects SET target_content_id=? WHERE redirect_id=?',(IDS[3],RED[0]));conn.commit()
        s(route,{'csrf':scsrf,'action':'derive','package_text':baseline},400)
        with contextlib.closing(db(source)) as conn:
            conn.execute('UPDATE content_redirects SET target_content_id=? WHERE redirect_id=?',(IDS[0],RED[0]));conn.commit()
        src_before=filehash(source)
        wrong={**d,'site_id':'other-site'};t(route,{'csrf':csrf,'action':'preview','package_text':json.dumps(wrong)},400)
        bad=json.loads(delta);bad['rows'][0]['identity_sha256']='0'*64
        review=t(route,{'csrf':csrf,'action':'preview','package_text':json.dumps(bad)})
        assert 'Importidentität stimmt nicht' in review
        def preview(package=delta,status=200):return t(route,{'csrf':csrf,'action':'preview','package_text':package},status)
        def apply(review,selected,status=200,override=None):
            data={'csrf':csrf,'action':'apply','generation':hidden(review,'generation'),'package':hidden(review,'package'),'selected[]':selected,'confirm':'1'}
            if override:data.update(override)
            return t(route,data,status)
        review=preview();assert review.count('Diese Zuordnung übernehmen')==2
        assert filehash(target)==dst_before
        # Destination concurrent change invalidates entire selected batch.
        with contextlib.closing(db(target)) as conn:
            conn.execute("UPDATE content_redirects SET resolution_status='resolved', target_content_id=? WHERE redirect_id=?",(IDS[2],RED[1]));conn.commit()
        apply(review,RED[:2],400);assert ids_state(target)[0]==original[0]
        with contextlib.closing(db(target)) as conn:
            conn.execute("UPDATE content_redirects SET resolution_status='unresolved', target_content_id=NULL WHERE redirect_id=?",(RED[1],));conn.commit()
        # Recomputed or tampered transport data cannot use an earlier review.
        review=preview()
        import base64
        tampered=json.loads(delta);tampered['rows'][0]['proposed_target']=IDS[2]
        apply(review,RED[:2],400,{'package':base64.b64encode(json.dumps(tampered).encode()).decode()})
        assert ids_state(target)==original
        # A changed target title invalidates the displayed review even when
        # its opaque ID remains the same. No selected assignment is written.
        review=preview()
        with contextlib.closing(db(target)) as conn:
            conn.execute('UPDATE content_versions SET title=? WHERE version_id=?',('Changed title',IDS[0]));conn.commit()
        apply(review,RED[:2],400)
        assert ids_state(target)==original
        with contextlib.closing(db(target)) as conn:
            conn.execute('UPDATE content_versions SET title=? WHERE version_id=?',('Canonical article',IDS[0]));conn.commit()
        # A genuinely ambiguous public slug or already active old path
        # must block the delta even though both content IDs exist.
        with contextlib.closing(db(target)) as conn:
            conn.execute('UPDATE content_versions SET slug=? WHERE version_id=?',('canonical',IDS[2]));conn.commit()
        review=preview();assert review.count('Ziel ist nicht eindeutig öffentlich gelistet')==2
        with contextlib.closing(db(target)) as conn:
            conn.execute('UPDATE content_versions SET slug=? WHERE version_id=?',('other',IDS[2]))
            conn.execute('INSERT INTO content_redirects(site_id,redirect_id,legacy_namespace,legacy_source_id,old_path,new_path,source,created_at,target_content_id,resolution_status) VALUES(?,?,?,?,?,?,?,?,?,?)',(SITE,'d'*32,'classic','duplicate','/legacy-0','/other','fixture',STAMP,IDS[2],'resolved'));conn.commit()
        review=preview();assert 'weitere aktive Zuordnung' in review
        with contextlib.closing(db(target)) as conn:
            conn.execute('DELETE FROM content_redirects WHERE redirect_id=?',('d'*32,));conn.commit()
        assert ids_state(target)==original
        # A non-public proposed target never becomes eligible, and can't be selected.
        bad=json.loads(delta);bad['rows'][0]['proposed_target']=IDS[3]
        review=preview(json.dumps(bad));assert 'Ziel ist nicht eindeutig öffentlich gelistet' in review
        apply(review,RED[:2],400);assert ids_state(target)==original
        review=preview();apply(review,RED[:2],403,{'csrf':'bad'})
        result=apply(review,RED[:2]);assert '2 Weiterleitungszuordnungen übernommen' in result
        after=ids_state(target)
        assert [x[1] for x in after]==[IDS[0],IDS[0],IDS[2]]
        assert all(a[3:]==b[3:] for a,b in zip(after,original))
        assert run(target,'php','-r','require "core/app/split-runtime.php";require "core/app/split-redirects.php";echo splitRedirectTarget("/legacy-0");')=='canonical'
        with contextlib.closing(sqlite3.connect(target/'private/state/cms.sqlite')) as cms:
            actions=[x[0] for x in cms.execute("SELECT action FROM cms_audit_events WHERE object_type='redirect_sync' ORDER BY created_at")]
            assert sorted(actions)==['redirect.sync_applied','redirect.sync_requested']
        review=preview();assert review.count('Bereits direkt zugeordnet')==2 and 'Diese Zuordnung übernehmen' not in review
        # Public-text baseline from destination -> current public source -> existing
        # conflict-aware native Git editor creates a new draft, not publication.
        git='/admin-git-editorial.php'
        baseline_text=t(git,{'csrf':csrf,'action':'export','id':IDS[0],'confirm':'1'})
        proposal=s(route,{'csrf':scsrf,'action':'derive','package_text':baseline_text})
        assert json.loads(proposal)['fields']['body']=='New source text'
        assert json.loads(proposal)['base_sha256']==json.loads(baseline_text)['base_sha256']
        assert filehash(source)==src_before
        review=t(git,{'csrf':csrf,'action':'preview','package_text':proposal})
        result=t(git,{'csrf':csrf,'action':'apply','generation':hidden(review,'generation'),'package':hidden(review,'package'),'fields[]':['body'],'confirm':'1','conflicts':'0'})
        assert 'Neuer Entwurf, Fassung 2' in result
        with contextlib.closing(db(target)) as conn:
            assert conn.execute('SELECT lifecycle,body_json FROM content_versions WHERE content_id=? ORDER BY version_no DESC LIMIT 1',(IDS[0],)).fetchone()==('draft',json.dumps('New source text'))
        assert 'Original text' in t('/index.php?seite=canonical') and 'New source text' not in t('/index.php?seite=canonical')
    finally:
        for server in servers:server.terminate();server.wait(timeout=10)
print('Targeted sync: two real HTTP CMS instances, compact hash-only baseline, source read-only, exact target/identity conflict stops all selected rows, CSRF, audit, idempotency, protected metadata, native text draft and unchanged public version.')
