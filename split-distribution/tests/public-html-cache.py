#!/usr/bin/env python3
"""Real HTTP and CLI regression for optional anonymous public HTML caching."""
from datetime import datetime, timezone, timedelta
import hashlib
import http.client
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import struct
import subprocess
import tempfile
import time
import zlib

ROOT=Path(__file__).resolve().parents[1]

def run(root,*command,**extra):
    p=subprocess.run(command,cwd=root,env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root),**extra},capture_output=True,text=True,timeout=120)
    assert p.returncode==0,(command,p.stdout,p.stderr)
    return p.stdout

def utc(delta=0): return (datetime.now(timezone.utc)+timedelta(seconds=delta)).strftime('%Y-%m-%dT%H:%M:%SZ')

with tempfile.TemporaryDirectory(prefix='public-html-cache-') as tmp:
    root=Path(tmp)/'instance';root.mkdir()
    for sub in ('core','public','tools'):shutil.copytree(ROOT/sub,root/sub)
    state=root/'private/state';state.mkdir(parents=True)
    config=root/'content-data/site-config';config.mkdir(parents=True)
    site='html-cache-fixture'
    (config/'site.json').write_text(json.dumps({'schema_version':1,'site_id':site,'site_key':site,'site_name':'Cache Fixture','language':'de','public_base_url':'https://fixture.example.test/'}))
    run(root,'php','core/bin/initialize-split-databases.php',str(root));run(root,'php','core/bin/initialize-site.php')
    run(root,'php','core/bin/bootstrap-admin.php','fixture-admin','Fixture Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-cache-fixture-password')
    with sqlite3.connect(state/'cms.sqlite') as cms:actor=cms.execute("SELECT user_id FROM cms_users WHERE login_name='fixture-admin'").fetchone()[0]
    db=sqlite3.connect(state/'content.sqlite')
    stamp='2024-01-01T10:00:00Z';mid='a'*32;fid='b'*64
    for number,slug,title,lifecycle,metadata,body in ((1,'listed','Public first version','published','{}','Public first body'),
            (2,'private-draft','PRIVATE_BODY','draft','{}','Private draft'),(3,'unlisted','UNLISTED_BODY','published','{"public_unlisted":true}','Unlisted exact route'),
            (4,'functional','Dynamic block','published','{}',':::block faq {"question":"Q","answer":"A"}'),(5,'related','Related source','published','{}','Other public article')):
        ident=f'{number:032x}'
        db.execute('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)',(site,ident,stamp,actor))
        db.execute('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',(site,ident,ident,1,'post','default',title,slug,'de','structured',json.dumps(body),metadata,lifecycle,1,actor,stamp))
        if lifecycle=='published':db.execute('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)',(site,ident,ident,stamp,'/'+slug))
    def chunk(name,data):return struct.pack('>I',len(data))+name+data+struct.pack('>I',zlib.crc32(name+data))
    png=b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',1,1,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(b'\x00\xff\x00\x00'))+chunk(b'IEND',b'')
    db.execute('INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,title,alt_text,creator,license,rights_status,created_at,status,deleted) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',(site,mid,'media/'+mid,'image','image/png','MEDIA_APPROVED_MARKER','MEDIA_APPROVED_MARKER','Fixture creator','CC BY 4.0','approved',stamp,'active',0))
    db.execute('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)',(site,fid,mid,'original',f'media/{mid}/image.png','image/png',len(png),hashlib.sha256(png).hexdigest()))
    db.execute('INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)',(site,'c'*32,mid,f'{1:032x}',f'{1:032x}',None,'cover',1,stamp));db.commit()
    image=root/'content-data/content/cms/native/media'/mid/'image.png';image.parent.mkdir(parents=True);image.write_bytes(png)
    (config/'theme-selection.json').write_text(json.dumps({'schema_version':1,'site_id':site,'theme_id':'heimatatlas'}))
    theme=config/'theme-settings.json'
    theme.write_text(json.dumps({'schema_version':1,'site_id':site,'themes':{'heimatatlas':{'reader_size_default':'100'}}}))
    delivery=config/'public-delivery.json';cache=state/'public-html-cache'
    def mode(value,enabled=False):delivery.write_text(json.dumps({'schema_version':1,'site_id':site,'mode':value,'html_cache':{'enabled':enabled,'ttl_seconds':300}}))
    sock=socket.socket();sock.bind(('127.0.0.1',0));port=sock.getsockname()[1];sock.close()
    env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root)}
    logfile=root/'http.log'
    with logfile.open('w') as log:
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root/'public')],cwd=root,env=env,stdout=log,stderr=log)
        try:
            def fetch(path='/index.php?seite=listed',headers=None):
                c=http.client.HTTPConnection('127.0.0.1',port,timeout=30)
                c.request('GET',path,headers=headers or {});r=c.getresponse();data=r.read().decode('utf-8','replace');result=(r.status,r.getheader('X-Hybrid-HTML-Cache'),data,r.getheader('Cache-Control'));c.close();return result
            for i in range(50):
                try:
                    if fetch('/health.php')[0]==200:break
                except OSError:time.sleep(.1)
            status,hit,first,_=fetch();assert status==200 and hit is None and not cache.exists(),(status,hit)
            # Warm with mode absent: only eligible files created, no settings write and no page view.
            with sqlite3.connect(state/'page-metrics.sqlite') as m:before=m.execute('SELECT SUM(hits) FROM page_hits').fetchone()[0]
            warm=json.loads(run(root,'php','core/bin/warm-public-html-cache.php','--slug=listed'))
            assert warm['stored']==1 and warm['failed']==0 and not delivery.exists(),warm
            with sqlite3.connect(state/'page-metrics.sqlite') as m:assert m.execute('SELECT SUM(hits) FROM page_hits').fetchone()[0]==before
            mode('hybrid',True)
            status,hit,body,cc=fetch();assert (status,hit,cc)==(200,'HIT','no-store'),(status,hit,logfile.read_text()[-4000:])
            assert body==first and 'MEDIA_APPROVED_MARKER' in body
            with sqlite3.connect(state/'page-metrics.sqlite') as m:assert m.execute('SELECT SUM(hits) FROM page_hits').fetchone()[0]==before+1
            assert not fetch(headers={'Cookie':'PHPSESSID=fixture-private'})[1]
            assert not fetch(headers={'Authorization':'Bearer fixture'})[1]
            assert not fetch(headers={'Cache-Control':'no-cache'})[1]
            assert not fetch('/index.php?seite=listed&seite=listed')[1]
            assert not fetch('/index.php?seite=listed&theme_preview=heimatatlas')[1]
            assert not fetch('/index.php?seite=private-draft')[1] and fetch('/index.php?seite=private-draft')[0]==404
            assert not fetch('/index.php?seite=unlisted')[1]
            assert not fetch('/index.php?seite=functional')[1]
            assert not fetch(f'/media.php?id={mid}&file={fid}')[1]
            assert not fetch('/suche.php?q=Public')[1]
            # Exact same-second config edit and mtime restoration cannot preserve a stale representation.
            oldstat=theme.stat();theme.write_text(theme.read_text().replace('100','125'));os.utime(theme,ns=(oldstat.st_atime_ns,oldstat.st_mtime_ns))
            status,hit,body,_=fetch();assert status==200 and hit=='STORED' and 'data-reader-size="125"' in body,(hit,logfile.read_text()[-4000:])
            assert fetch()[1]=='HIT'
            # Valid review metadata must participate in the fingerprint, even with no SQLite writes.
            # Using only malformed JSON misses a silent failure to enumerate regular review files.
            review=root/'content-data/content/cms/media-metadata'/f'{mid}.json';review.parent.mkdir(parents=True)
            valid_review={'format':'hybrid-cms-media-review','schema_version':1,'site_id':site,'media_id':mid,
                'rights_status':'approved','reviewed_at':stamp,'catalog_snapshot':{'asset_key':mid,'legacy_media_id':'1',
                'deleted':False,'legacy_record':{},'files':[{'path':f'media/{mid}/image.png','mime_type':'image/png',
                'byte_size':len(png),'sha256':hashlib.sha256(png).hexdigest()}]}}
            approved=json.dumps(valid_review)
            review.write_text(approved)
            status,hit,body,_=fetch()
            assert status==200 and hit=='STORED' and 'MEDIA_APPROVED_MARKER' in body,(status,hit)
            assert fetch()[1]=='HIT'
            before_db=hashlib.sha256((state/'content.sqlite').read_bytes()).hexdigest()
            review_stat=review.stat();valid_review['rights_status']='restricted';review.write_text(json.dumps(valid_review))
            os.utime(review,ns=(review_stat.st_atime_ns,review_stat.st_mtime_ns))
            status,hit,body,_=fetch()
            assert status==200 and hit!='HIT' and 'MEDIA_APPROVED_MARKER' not in body,(status,hit)
            assert hashlib.sha256((state/'content.sqlite').read_bytes()).hexdigest()==before_db
            assert 'MEDIA_APPROVED_MARKER' not in fetch()[2]
            # Restore explicitly approved review, then verify broken metadata also blocks old approved bytes.
            review.write_text(approved);assert 'MEDIA_APPROVED_MARKER' in fetch()[2]
            assert fetch()[1]=='HIT'
            review.write_text('{');status,hit,body,_=fetch();assert hit!='HIT' and 'MEDIA_APPROVED_MARKER' not in body,(status,hit)
            review.unlink();assert fetch()[0]==200
            # Upload sidecar dependencies must also be hashed; mutation cannot be hidden by restored mtimes.
            # An unrelated upload never contributes content, but its metadata state may affect rights checks.
            sidecar=root/'content-data/content/cms/uploads'/('d'*32)/'asset.json';sidecar.parent.mkdir(parents=True)
            sidecar.write_text('{"fixture":"initial"}')
            assert fetch()[1]=='STORED' and fetch()[1]=='HIT'
            sidecar_stat=sidecar.stat();sidecar.write_text('{"fixture":"changed"}')
            os.utime(sidecar,ns=(sidecar_stat.st_atime_ns,sidecar_stat.st_mtime_ns))
            assert fetch()[1]=='STORED' and fetch()[1]=='HIT'
            sidecar.unlink();assert fetch()[1]=='STORED'
            # The WAL remains open and holds the rights withdrawal/change. Main DB may not change yet.
            db.execute('PRAGMA journal_mode=WAL');db.execute('PRAGMA wal_autocheckpoint=0')
            db.execute("UPDATE media_assets SET rights_status='restricted' WHERE media_id=?",(mid,));db.commit()
            assert (state/'content.sqlite-wal').exists()
            status,hit,body,_=fetch();assert status==200 and hit!='HIT' and 'MEDIA_APPROVED_MARKER' not in body,(status,hit)
            # Repeated new snapshot is either a valid HIT or conservative bypass after harmless SQLite maintenance.
            assert 'MEDIA_APPROVED_MARKER' not in fetch()[2]
            # A new current body is not masked by the previous snapshot.
            db.execute("UPDATE content_versions SET body_json=? WHERE content_id=?",(json.dumps('Changed public body'),f'{1:032x}'));db.commit()
            status,hit,body,_=fetch();assert status==200 and hit!='HIT' and 'Changed public body' in body and 'Public first body' not in body
            # A different scheduled publication also bounds the current article's cache deadline.
            schedule=utc(5);db.execute("UPDATE content_publications SET published_at=NULL,scheduled_at=? WHERE content_id=?",(schedule,f'{5:032x}'));db.commit()
            status,hit,body,_=fetch();assert status==200 and hit!='HIT'
            boundary=int(datetime.strptime(schedule,'%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc).timestamp())
            snapshot=[json.loads(p.read_text()) for p in cache.glob('*.json') if p.is_file()]
            assert any(item['content_id']==f'{1:032x}' and item['expires_at']<=boundary for item in snapshot)
            db.execute("UPDATE content_publications SET published_at=?,scheduled_at=NULL WHERE content_id=?",(stamp,f'{5:032x}'));db.commit()
            # Bound an entry by the global expiry rather than its nominal 300 second TTL.
            expiry=utc(5);db.execute("UPDATE content_publications SET expires_at=? WHERE content_id=?",(expiry,f'{1:032x}'));db.commit()
            status,hit,body,_=fetch();assert status==200 and hit!='HIT'
            entries=[json.loads(p.read_text()) for p in cache.glob('*.json') if p.is_file()]
            deadline=int(datetime.strptime(expiry,'%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc).timestamp())
            assert any(item['content_id']==f'{1:032x}' and item['expires_at']<=deadline for item in entries)
            time.sleep(5.2)
            status,hit,body,_=fetch();assert status==404 and hit is None and 'Changed public body' not in body
            # Explicit new publication and subsequent withdrawal both bypass old bytes.
            db.execute('UPDATE content_publications SET expires_at=NULL WHERE content_id=?',(f'{1:032x}',));db.commit()
            assert fetch()[0]==200
            db.execute('DELETE FROM content_publications WHERE content_id=?',(f'{1:032x}',));db.commit()
            assert fetch()[0]==404 and fetch()[1] is None
            mode('dynamic',False);assert fetch('/index.php?seite=related')[1] is None
            mode('static',False);assert fetch('/index.php?seite=related')[1] is None
            mode('hybrid',True);assert fetch('/index.php?seite=related')[0]==200
            delivery.write_text('{');assert fetch('/index.php?seite=related')[1] is None
            for file in cache.glob('*.json'):
                assert 'PRIVATE_BODY' not in file.read_text() and 'UNLISTED_BODY' not in file.read_text()
            assert fetch('/private/state/public-html-cache/')[0]!=200
        finally:
            server.terminate();server.wait(timeout=10);db.close()
print('Public HTML cache: default off, explicit warm, anonymous HIT + metrics, same-second theme change, WAL rights/content invalidation, expiry, withdrawal, no preview/functional/private cache.')
