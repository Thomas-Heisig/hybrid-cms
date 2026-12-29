#!/usr/bin/env python3
"""Real split inventory HTTP/CLI, two fixture sites, no data writes."""
import contextlib,hashlib,html,http.cookiejar,json,os,re,shutil,socket,sqlite3,struct,subprocess,tempfile,time,urllib.error,urllib.parse,urllib.request,zlib
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
SITE='inventory-fixture';STAMP='2025-01-01T00:00:00Z';IDS=[str(x)*32 for x in range(1,9)];MEDIA=['a'*32,'b'*32,'c'*32,'d'*32,'e'*32];FID=[f'{i+1:064x}' for i in range(5)]
def chunk(name,data):return struct.pack('>I',len(data))+name+data+struct.pack('>I',zlib.crc32(name+data))
PNG=b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',1,1,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(b'\x00\xff\x00\x00'))+chunk(b'IEND',b'')
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kw): return None
def run(root,*args,**kwargs):
    p=subprocess.run(args,cwd=root,env={**os.environ,'CMS_INSTANCE_ROOT':str(root),**kwargs},capture_output=True,text=True,timeout=60)
    assert p.returncode==0,(args,p.stdout,p.stderr);return p.stdout
def db(root):return sqlite3.connect(root/'private/state/content.sqlite')
def hashes(root):
    return [hashlib.sha256((root/'private/state'/name).read_bytes()).hexdigest() for name in ('cms.sqlite','content.sqlite')]
def hidden(body,key):return html.unescape(re.search(r'name="'+key+r'" value="([^"]+)"',body).group(1))
def fixture(root,other=False):
    root.mkdir()
    for sub in ('core','public'):shutil.copytree(ROOT/sub,root/sub)
    for x in ('release-manifest.json','split-program-manifest.json'):shutil.copyfile(ROOT/x,root/x)
    (root/'content-data/site-config').mkdir(parents=True);(root/'private/state').mkdir(parents=True);(root/'sessions').mkdir()
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':SITE,'site_key':SITE,'site_name':'Inventory fixture','language':'de'}))
    run(root,'php','core/bin/initialize-split-databases.php',str(root));run(root,'php','core/bin/initialize-site.php')
    run(root,'php','core/bin/bootstrap-admin.php','inventory-admin','Inventory Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-inventory-password')
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as cms:actor=cms.execute("SELECT user_id FROM cms_users WHERE login_name='inventory-admin'").fetchone()[0]
    with contextlib.closing(db(root)) as conn:
        for index,id,slug,title,body,life,meta in [
            (0,IDS[0],'same','Same content','Same body','published','{}'),
            (1,IDS[1],'changed','Changed content','Other body' if other else 'First body','published','{}'),
            (2,IDS[2],'version','Same text different version','Same text','published','{}'),
            (3,IDS[3],'local','Only local','Only local text','published','{}'),
            (4,IDS[4],'peer','Only peer','Only peer text','published','{}'),
            (5,IDS[5],'unlisted','UNLISTED_SENTINEL','Unlisted source','published','{"public_unlisted":true}'),
            (6,IDS[6],'draft','DRAFT_SENTINEL','PRIVATE_BODY','draft','{}'),
            (7,IDS[7],'topic','Topic','Topic body','published','{}')]:
            if (index==3 and other) or (index==4 and not other):continue
            vid='9'*32 if index==2 and other else id
            conn.execute('INSERT INTO content_items(site_id,content_id,created_at,created_by) VALUES(?,?,?,?)',(SITE,id,STAMP,actor))
            conn.execute('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(SITE,vid,id,2 if index==2 and other else 1,'topic' if index==7 else 'post','default',title,slug,'Intro','de','structured',json.dumps(body),meta,life,1,actor,STAMP))
            if life=='published':conn.execute('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)',(SITE,id,vid,STAMP,'/'+slug))
        if other:
            conn.execute('INSERT INTO content_relations(site_id,relation_id,from_content_id,to_content_id,relation_type,sort_order,label,created_at) VALUES(?,?,?,?,?,?,?,?)',(SITE,'f'*32,IDS[1],IDS[7],'belongsTo',0,'topic',STAMP))
        # A: both verified; B: equal declared checksum, corrupted other bytes;
        # C: only public in local (rights revoked on other); D: missing in both;
        # E: attached only to private draft even if approved.
        for i,mid in enumerate(MEDIA):
            rights='restricted' if i==2 and other else 'approved'
            title='DRAFT_MEDIA_SENTINEL' if i==4 else f'Image {i}'
            storage=f'media/{mid}/image.png'
            conn.execute('INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,title,alt_text,creator,license,rights_status,created_at,status,deleted) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',(SITE,mid,'media/'+mid,'image','image/png',title,title,'Test photographer','CC BY 4.0',rights,STAMP,'active',0))
            conn.execute('INSERT INTO media_files(site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES(?,?,?,?,?,?,?,?)',(SITE,FID[i],mid,'original',storage,'image/png',len(PNG),hashlib.sha256(PNG).hexdigest()))
            usage=IDS[6] if i==4 else IDS[1] if i==2 else IDS[0]
            conn.execute('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?,?)',(SITE,f'{i+100:032x}',mid,usage,usage,None,'cover' if i==0 else 'gallery',i,STAMP))
            image=root/'content-data/content/cms/native'/storage
            if i!=3:
                image.parent.mkdir(parents=True,exist_ok=True)
                image.write_bytes(PNG[:-1]+bytes([PNG[-1]^1]) if i==1 and other else PNG)
        for i in range(3):
            target=IDS[0] if i==0 else IDS[1] if not other and i==1 else IDS[0] if i==1 else None
            conn.execute('INSERT INTO content_redirects(site_id,redirect_id,legacy_namespace,legacy_source_id,old_path,new_path,source,created_at,target_content_id,resolution_status) VALUES(?,?,?,?,?,?,?,?,?,?)',(SITE,f'{i+200:032x}','classic',str(i),f'/legacy-secret-{i}','/import','PRIVATE_PROVENANCE_SENTINEL',STAMP,target,'resolved' if target else 'unresolved'))
        conn.commit()
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server=subprocess.Popen(['php','-d','session.save_path='+str(root/'sessions'),'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env={**os.environ,'CMS_INSTANCE_ROOT':str(root)},stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
    def req(path,fields=None,status=200,upload=None):
        data=None if fields is None else urllib.parse.urlencode(fields).encode()
        headers={}
        if upload is not None:
            boundary='----inventoryfixture'
            parts=[]
            for key,val in fields.items():parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{val}\r\n')
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="inventory"; filename="inventory.json"\r\nContent-Type: application/json\r\n\r\n{upload}\r\n--{boundary}--\r\n')
            data=''.join(parts).encode();headers['Content-Type']='multipart/form-data; boundary='+boundary
        request=urllib.request.Request(f'http://127.0.0.1:{port}'+path,data=data,headers=headers)
        try:resp=opener.open(request,timeout=40)
        except urllib.error.HTTPError as error:resp=error
        with resp:
            body=resp.read().decode();assert resp.status==status,(path,resp.status,status,body[:300]);assert 'Warning</b>' not in body,body[:2000];return body
    for _ in range(100):
        try:req('/health.php');break
        except OSError:time.sleep(.1)
    else:raise AssertionError('no server')
    route='/admin-inventory.php';req(route,status=303)
    page=req('/login.php');req('/login.php',{'csrf':hidden(page,'csrf'),'login_name':'inventory-admin','password':'synthetic-inventory-password'},303)
    page=req(route);assert 'Bestandsvergleich' in page
    return server,req,hidden(page,'csrf')
with tempfile.TemporaryDirectory(prefix='inventory-test-') as tmp:
    local=Path(tmp)/'local';other=Path(tmp)/'other';servers=[]
    try:
        sr,l,lc=fixture(local);servers.append(sr);sr,o,oc=fixture(other,True);servers.append(sr)
        route='/admin-inventory.php';original=hashes(local),hashes(other)
        def export(req,csrf,mode='catalog'):return req(route,{'csrf':csrf,'action':'export','mode':mode})
        quick=export(l,lc)
        assert not any(x in quick for x in ['DRAFT_SENTINEL','UNLISTED_SENTINEL','PRIVATE_BODY','DRAFT_MEDIA_SENTINEL','PRIVATE_PROVENANCE_SENTINEL','/legacy-secret','Same body','Test photographer','media/'+MEDIA[0]])
        p=json.loads(quick);assert len(p['content'])==5 and len(p['media'])==4 and len(p['redirects'])==3
        assert p['core']['commit'] is not None
        assert {x['id'] for x in p['content']}==set([IDS[0],IDS[1],IDS[2],IDS[3],IDS[7]])
        assert all(x['file_state']!='verified' for x in p['media'])
        peer=export(o,oc,'deep');d=json.loads(peer)
        assert d['mode']=='deep'
        assert {x['media_id']:x['file_state'] for x in d['media']}=={MEDIA[0]:'verified',MEDIA[1]:'hash_mismatch',MEDIA[3]:'missing'}
        def compare(upload,mode='catalog',status=200,action='compare-download'):
            return l(route,{'csrf':lc,'action':action,'mode':mode},status,upload)
        result=json.loads(compare(peer,'deep'))
        groups=result['groups']
        cc=groups['content']['counts'];assert cc['equal']==2 and cc['different']==1 and cc['version_only']==1 and cc['only_local']==1 and cc['only_other']==1,cc
        changed=next(x for x in groups['content']['details'] if x['key']==IDS[1]);assert set(changed['differences'])=={'text','links','media'}
        mc=groups['media']['counts'];assert mc['equal']==1 and mc['needs_check']==2 and mc['only_local']==1,mc
        rc=groups['redirects']['counts'];assert rc['equal']==1 and rc['different']==1 and rc['needs_check']==1,rc
        result=json.loads(compare(peer));assert result['groups']['media']['counts']['unverified']==1
        dashboard=compare(peer,'deep',action='compare');assert 'Vergleichsergebnis' in dashboard and 'Dateihash weicht ab' in dashboard and 'Nur Fassung abweichend' in dashboard
        # Tampering and mismatched site must fail closed instead of misleading comparison.
        bad=json.loads(peer);bad['content'][0]['title']='Changed uploaded title';compare(json.dumps(bad),status=400)
        bad=json.loads(peer);bad['site_id']='another';compare(json.dumps(bad),status=400)
        l(route,{'csrf':'bad','action':'export','mode':'deep'},403)
        # Equivalent CLI snapshot with a small custom budget demonstrates that
        # a partial bytes scan never marks unverified images equal.
        cli=run(local,'php','-r','require "core/app/split-sync-inventory.php";echo splitSyncJson(splitInventoryBuild(true,1,20));')
        assert any(x['file_state']=='unchecked_budget' for x in json.loads(cli)['media'])
        cli=run(local,'php','core/bin/export-sync-inventory.php','--deep')
        assert json.loads(cli)['mode']=='deep'
        assert (hashes(local),hashes(other))==original
    finally:
        for server in servers:server.terminate();server.wait(timeout=10)
print('Inventory: actual two HTTP instances + CLI, public-only metadata hashes, semantic/version differences, rights deletion, real byte corruption/missing files/budget, redirect differences, tamper/site/CSRF checks, unchanged databases.')
