import os,json,sqlite3,subprocess,shutil,hashlib,tempfile,struct,zlib
from pathlib import Path
root=Path(__file__).resolve().parents[1]
work=tempfile.TemporaryDirectory(prefix='native-public-sync-')
w=Path(work.name);r=root;t=w/'target';s=w/'source'
def run(root,*cmd,success=True,**env):
 p=subprocess.run(cmd,cwd=root,env={**os.environ,'CMS_INSTANCE_ROOT':str(root),**env},capture_output=True,text=True)
 if success:assert p.returncode==0,(cmd,p.stdout,p.stderr)
 return p
def op(root,*args,success=True):
 return run(root,'php','core/bin/sync-published-content.php',*args,success=success)
def save(p,v):p.write_text(v)
t.mkdir()
for sub in ('core','public','tools'):shutil.copytree(r/sub,t/sub)
(t/'content-data/site-config').mkdir(parents=True)
(t/'private/state').mkdir(parents=True)
(t/'private/config').mkdir(parents=True)
site='fixture';(t/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':site,'site_key':site,'site_name':'Fixture','language':'de'}))
run(t,'php','core/bin/initialize-split-databases.php',str(t));run(t,'php','core/bin/initialize-site.php');run(t,'php','core/bin/bootstrap-admin.php','fixture-admin','Fixture Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-test-password')
with sqlite3.connect(t/'private/state/cms.sqlite') as cms:actor=cms.execute('SELECT user_id FROM cms_users').fetchone()[0]
ids=['a'*32,'b'*32,'c'*32];stamp='2024-01-01T10:00:00Z';vid1='1'*32;vid2='2'*32;vid3='3'*32
def add(db,id,vid,n,role,slug,body,meta={},new=False,life='published'):
 if new:db.execute('INSERT INTO content_items(site_id,content_id,created_at,created_by) VALUES(?,?,?,?)',(site,id,stamp,actor))
 db.execute('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(site,vid,id,n,role,'default',slug,slug,'de','structured',json.dumps(body),json.dumps(meta),life,1,actor,stamp))
 if life=='published':db.execute('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)',(site,id,vid,stamp,'/'+slug))
with sqlite3.connect(t/'private/state/content.sqlite') as db:
 add(db,ids[0],vid1,1,'topic','topic','Old body',{'private_research':'never-export-me'},True)
 db.execute('INSERT INTO content_field_definitions(site_id,role_key,field_key,value_type,label,public_visible,sensitive,completeness_policy) VALUES(?,?,?,?,?,?,?,?)',(site,'topic','themenreise','boolean','Themenreise',1,0,'optional'))
 db.execute('INSERT INTO content_field_definitions(site_id,role_key,field_key,value_type,label,public_visible,sensitive,completeness_policy) VALUES(?,?,?,?,?,?,?,?)',(site,'topic','private_field','text','Private',0,1,'optional'))
 db.execute('INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status) VALUES(?,?,?,?,?)',(site,vid1,'themenreise','true','provided'))
 db.execute('INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status) VALUES(?,?,?,?,?)',(site,vid1,'private_field','"SECRET_SENTINEL"','provided'))
# Authorized media assets are already locally present. The package may carry only references.
mid='d'*32; fid='b'*64
def chunk(name,data):return struct.pack('>I',len(data))+name+data+struct.pack('>I',zlib.crc32(name+data))
png=b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',1,1,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(b'\x00\xff\x00\x00'))+chunk(b'IEND',b'')
mh=hashlib.sha256(png).hexdigest()
image=t/'content-data/content/cms/native/media'/mid/'image.png';image.parent.mkdir(parents=True);image.write_bytes(png)
with sqlite3.connect(t/'private/state/content.sqlite') as db:
 db.execute('INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,title,alt_text,creator,license,rights_status,created_at,status,deleted) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',(site,mid,'media/'+mid,'image','image/png','synthetic-media','synthetic-media','Test creator','CC0','approved',stamp,'active',0))
 db.execute('INSERT INTO media_files(site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES(?,?,?,?,?,?,?,?)',(site,fid,mid,'original',f'media/{mid}/image.png','image/png',len(png),mh))
# Native upload assets use the opaque asset ID for media_assets.storage_key, but the
# rights gate receives uploads/<ID>/original.png from media_files.storage_key.
uid='e'*32;upath=f'uploads/{uid}/original.png';ufid=hashlib.sha256((uid+'\0'+upath).encode()).hexdigest()
ufile=t/'content-data/content/cms'/upath;ufile.parent.mkdir(parents=True);ufile.write_bytes(png)
asset={'asset_key':uid,'origin':'upload','legacy_media_id':None,'deleted':False,'legacy_record':{'title':'synthetic upload','originalName':'fixture.png','createdAt':stamp},'files':[{'path':upath,'mime_type':'image/png','byte_size':len(png),'sha256':mh}]}
uasset=ufile.parent/'asset.json';uasset.write_text(json.dumps({'format':'hybrid-cms-upload','schema_version':1,'site_id':site,'asset':asset}))
review=t/'content-data/content/cms/media-metadata'/f'{uid}.json';review.parent.mkdir(parents=True)
review_doc={'format':'hybrid-cms-media-review','schema_version':1,'site_id':site,'media_id':uid,'rights_status':'approved','catalog_snapshot':asset,'reviewed_at':stamp}
review.write_text(json.dumps(review_doc))
with sqlite3.connect(t/'private/state/content.sqlite') as db:
 db.execute('INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,title,rights_status,created_at,status,deleted,checksum,metadata_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',(site,uid,uid,'image','image/png','synthetic upload','approved',stamp,'active',0,mh,json.dumps(asset['legacy_record'])))
 db.execute('INSERT INTO media_files(site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES(?,?,?,?,?,?,?,?)',(site,ufid,uid,'original',upath,'image/png',len(png),mh))
shutil.copytree(t,s)
with sqlite3.connect(s/'private/state/content.sqlite') as db:
 add(db,ids[0],vid2,2,'topic','topic','New public body',{'private_research':'never-export-me'})
 db.execute('INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status) VALUES(?,?,?,?,?)',(site,vid2,'themenreise','false','provided'))
 db.execute('INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status) VALUES(?,?,?,?,?)',(site,vid2,'private_field','"SOURCE_PRIVATE_SENTINEL"','provided'))
 add(db,ids[1],vid3,3,'chronology','chronology','Year 1826',{'chronology_event_date':'1826','editorial_topic_ids':[ids[0]]},True)
 add(db,ids[2],'4'*32,1,'source','source','Public original source',{},True)
 db.execute('INSERT INTO content_relations(site_id,relation_id,from_content_id,to_content_id,relation_type,sort_order,label,created_at) VALUES(?,?,?,?,?,?,?,?)',(site,'5'*32,ids[1],ids[0],'belongsTo',0,None,stamp))
 db.execute('INSERT INTO evidence_links(evidence_id,site_id,content_id,source_content_id,relation_type,locator,review_status,reviewed_at) VALUES(?,?,?,?,?,?,?,?)',('6'*32,site,ids[1],ids[2],'cites','Printed p. 243','verified',stamp))
 db.execute('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?,?)',(site,'8'*32,mid,ids[1],vid3,None,'cover',0,stamp))
 db.execute('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?,?)',(site,'0'*32,uid,ids[1],vid3,None,'inline',1,stamp))
 db.execute('INSERT INTO editorial_tasks(site_id,task_id,content_id,task_type,status,created_at) VALUES(?,?,?,?,?,?)',(site,'7'*32,ids[0],'private','open',stamp))
baseline=w/'base.json'; pkg=w/'delta.json'
save(baseline,op(t,'baseline',*ids).stdout)
source_before=(s/'private/state/content.sqlite').read_bytes()
result=op(s,'export',str(baseline));save(pkg,result.stdout)
assert b'SOURCE_PRIVATE_SENTINEL' not in pkg.read_bytes() and b'never-export-me' not in pkg.read_bytes() and b'SECRET_SENTINEL' not in pkg.read_bytes()
assert source_before==(s/'private/state/content.sqlite').read_bytes()
print('package',len(pkg.read_bytes()),flush=True)
# Same exact version ID but changed target body or a newer draft must never be overwritten.
conflict=w/'conflict';shutil.copytree(t,conflict)
with sqlite3.connect(conflict/'private/state/content.sqlite') as db:add(db,ids[0],'9'*32,3,'topic','topic','Local private draft',{},False,'draft')
protected=(conflict/'private/state/content.sqlite').read_bytes()
assert op(conflict,'preview',str(pkg),success=False).returncode==2
assert op(conflict,'apply',str(pkg),'--actor='+actor,'--confirm='+json.loads(pkg.read_text())['sha256'],success=False).returncode!=0
assert protected==(conflict/'private/state/content.sqlite').read_bytes()
with sqlite3.connect(t/'private/state/content.sqlite') as db:db.execute("UPDATE media_assets SET rights_status='restricted' WHERE media_id=?",(mid,))
blocked=op(t,'preview',str(pkg),success=False);assert blocked.returncode==2 and 'Rechte' in blocked.stdout
# No rights are synchronized or elevated; the local independent rights review can restore access.
with sqlite3.connect(t/'private/state/content.sqlite') as db:db.execute("UPDATE media_assets SET rights_status='approved' WHERE media_id=?",(mid,))
# Existing locally approved uploads must still be rejected when their independently
# stored review is missing/revoked, upload metadata diverges, or file bytes change.
review_bytes=review.read_bytes();uasset_bytes=uasset.read_bytes()
assert {u['media_id'] for x in json.loads(pkg.read_text())['payload']['items'] for u in x['media']}=={mid,uid}
review.unlink();assert op(t,'preview',str(pkg),success=False).returncode==2;review.write_bytes(review_bytes)
review.write_text(json.dumps({**review_doc,'rights_status':'restricted'}));assert op(t,'preview',str(pkg),success=False).returncode==2;review.write_bytes(review_bytes)
changed_asset={**asset,'legacy_record':{**asset['legacy_record'],'title':'modified'}}
uasset.write_text(json.dumps({'format':'hybrid-cms-upload','schema_version':1,'site_id':site,'asset':changed_asset}));assert op(t,'preview',str(pkg),success=False).returncode==2;uasset.write_bytes(uasset_bytes)
ufile.write_bytes(png+b'tampered');assert op(t,'preview',str(pkg),success=False).returncode==2;ufile.write_bytes(png)
tampered=w/'tampered.json';v=json.loads(pkg.read_text());v['payload']['items'][0]['version']['title']='tampered';tampered.write_text(json.dumps(v))
assert op(t,'preview',str(tampered),success=False).returncode!=0
plan=op(t,'preview',str(pkg));print(plan.stdout,flush=True)
d=json.loads(pkg.read_text());confirm=d['sha256']
result=op(t,'apply',str(pkg),'--actor='+actor,'--confirm='+confirm)
print(result.stdout,flush=True)
with sqlite3.connect(t/'private/state/content.sqlite') as db:
 assert db.execute('SELECT COUNT(*) FROM content_items').fetchone()[0]==3
 assert db.execute('SELECT COUNT(*) FROM content_versions').fetchone()[0]==4
 assert db.execute('SELECT value_json FROM content_field_values WHERE version_id=? AND field_key="themenreise"',(vid2,)).fetchone()[0]=='false'
 assert db.execute('SELECT value_json FROM content_field_values WHERE version_id=? AND field_key="private_field"',(vid2,)).fetchone()[0]=='"SECRET_SENTINEL"'
 assert db.execute('SELECT COUNT(*) FROM content_relations').fetchone()[0]==1
 assert db.execute('SELECT COUNT(*) FROM evidence_links').fetchone()[0]==1
 assert db.execute('SELECT COUNT(*) FROM content_media_usages').fetchone()[0]==2
 assert db.execute('SELECT rights_status FROM media_assets WHERE media_id=?',(mid,)).fetchone()[0]=='approved'
 assert json.loads(db.execute('SELECT metadata_json FROM content_versions WHERE version_id=?',(vid3,)).fetchone()[0])['chronology_event_date']=='1826'
print('idempotence',op(t,'preview',str(pkg)).stdout,flush=True)

assert json.loads(op(t,'apply',str(pkg),'--actor='+actor,'--confirm='+confirm).stdout)['items']==0
print('Native published content sync: exact IDs, history, year, topic flag, media rights, evidence, local draft conflict, hash rejection, idempotent and private-data exclusion.')
work.cleanup()
