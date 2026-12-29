#!/usr/bin/env python3
"""Native upload metadata, rights boundary, source/public preview and recovery."""
from pathlib import Path
from html.parser import HTMLParser
import contextlib,hashlib,http.client,json,os,secrets,socket,sqlite3,subprocess,tempfile,time,urllib.parse,struct,zlib
ROOT=Path(__file__).resolve().parents[1]
SECRET=secrets.token_hex(24)
SITE='native-fixture'
SOURCE='https://example.test/commons/File:Synthetic_quartz.png'
TITLE='Synthetischer Quarz – SiO₂'
ALT='Synthetisches Testbild eines Quarzmusters'
CREATOR='Fixture Author'
LICENSE='CC BY 4.0 (synthetische Testangabe)'
DESCRIPTION='Synthetischer Quarz. Testklassifikation Mineralsilikat.\nKeine echte Fundortangabe.'

class Forms(HTMLParser):
    def __init__(self,body):
        super().__init__();self.forms=[];self.current=None;self.feed(body)
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=='form':self.current={}
        elif self.current is not None and tag in ('input','textarea','select') and a.get('name'):
            self.current[a['name']]=a.get('value','')
    def handle_endtag(self,tag):
        if tag=='form' and self.current is not None:
            self.forms.append(self.current);self.current=None
    def action(self,name):
        matches=[f for f in self.forms if f.get('action')==name]
        assert len(matches)==1,(name,len(matches))
        return matches[0]
    def csrf(self):
        return next(f['csrf'] for f in self.forms if 'csrf' in f)

def run(root,args,ok=True,extra=None):
    env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root),**(extra or {})}
    p=subprocess.run(['php',str(ROOT/'core/bin'/args[0]),*args[1:]],env=env,capture_output=True,timeout=30)
    assert (p.returncode==0)==ok,(args[0],p.returncode,p.stdout.decode(errors='replace')[:300],p.stderr.decode(errors='replace')[:300])
    assert SECRET.encode() not in p.stdout+p.stderr
    return p

@contextlib.contextmanager
def db(root,file='content.sqlite'):
    with contextlib.closing(sqlite3.connect(root/'private/state'/file)) as connection:
        connection.row_factory=sqlite3.Row
        connection.execute('PRAGMA foreign_keys=ON')
        with connection:yield connection

class Browser:
    def __init__(self,port):self.port=port;self.cookie=''
    def req(self,path,method='GET',form=None,body=None,content_type='application/x-www-form-urlencoded',headers=None):
        c=http.client.HTTPConnection('127.0.0.1',self.port,timeout=20);h={'Cookie':self.cookie,**(headers or {})}
        if form is not None:body=urllib.parse.urlencode(form).encode()
        if body is not None:h['Content-Type']=content_type
        c.request(method,path,body,h);r=c.getresponse();data=r.read();out_headers={k.lower():v for k,v in r.getheaders()}
        if out_headers.get('set-cookie'):self.cookie=out_headers['set-cookie'].split(';')[0]
        c.close();assert SECRET.encode() not in data
        return r.status,out_headers,data
    def login(self,name):
        status,_,body=self.req('/login.php');assert status==200
        assert self.req('/login.php','POST',{'csrf':Forms(body.decode()).csrf(),'login_name':name,'password':SECRET})[0]==303

def state(root,mid):
    with db(root) as con:
        return dict(con.execute('SELECT * FROM media_assets WHERE site_id=? AND media_id=?',(SITE,mid)).fetchone())

def snapshot(root):
    with db(root) as con:
        return [list(map(tuple,con.execute('SELECT * FROM '+table+' ORDER BY 1,2').fetchall()))
                for table in ['content_items','content_versions','content_publications','content_media_usages']]

with tempfile.TemporaryDirectory(prefix='native-metadata-') as name:
    root=Path(name)
    for p in ['private/config','private/state','content-data/site-config','public','core','sessions']:
        (root/p).mkdir(parents=True,mode=0o700)
    # Use real neutral v5 schema and new fresh CLI, never real data.
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_key':SITE,'site_id':SITE,
        'site_name':'Synthetic Website','language':'de'}))
    (root/'release-manifest.json').write_text('{}')
    run(root,['initialize-split-databases.php',str(root)])
    run(root,['initialize-site.php','--fresh-media-catalog'])
    run(root,['bootstrap-admin.php','owner','Synthetic Owner'],extra={'CMS_BOOTSTRAP_PASSWORD':SECRET})
    now='2026-01-01T00:00:00Z'
    password_hash=subprocess.check_output(['php','-r','echo password_hash(getenv("FIXTURE_SECRET"),PASSWORD_DEFAULT);'],
        env={**os.environ,'FIXTURE_SECRET':SECRET}).decode()
    with db(root,'cms.sqlite') as con:
        con.execute('INSERT INTO cms_users(site_id,user_id,login_name,display_name,password_hash,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)',
            (SITE,'editor','editor','Synthetic editor',password_hash,'active',now,now))
        con.execute("INSERT INTO cms_user_roles(site_id,user_id,role_key,granted_at) VALUES(?,?, 'editor',?)",(SITE,'editor',now))
        con.execute('INSERT INTO cms_users(site_id,user_id,login_name,display_name,password_hash,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)',
            (SITE,'reviewer','reviewer','Synthetic reviewer',password_hash,'active',now,now))
        con.execute("INSERT INTO cms_user_roles(site_id,user_id,role_key,granted_at) VALUES(?,?, 'reviewer',?)",(SITE,'reviewer',now))
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server_log=root/'server.log'
    with server_log.open('wb') as out:
        p=subprocess.Popen(['php','-d',f'session.save_path={root}/sessions','-d','display_errors=0',
            '-S',f'127.0.0.1:{port}','-t',str(ROOT/'public')],
            env={**os.environ,'CMS_INSTANCE_ROOT':str(root),'CMS_PAGE_METRICS_DISABLE':'1'},stdout=out,stderr=out)
        try:
            for i in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1):break
                except OSError:time.sleep(.03)
            else:raise AssertionError('PHP not ready')
            admin=Browser(port);admin.login('owner')
            visitor=Browser(port);assert visitor.req('/admin-media.php')[0]==303
            status,_,body=admin.req('/admin-media.php');assert status==200
            csrf=Forms(body.decode()).csrf()
            png=subprocess.check_output(['php','-r','$im=imagecreatetruecolor(8,8);imagepng($im);'])
            # Synthetic XMP retained in the upload original only.
            xmp=b'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="12,34N" exif:GPSLongitude="56,7E" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"><dc:title>PRIVATE-XMP-FIXTURE &lt;script&gt;</dc:title><Iptc4xmpExt:LocationCreated><rdf:Bag><rdf:li rdf:parseType="Resource"><exif:GPSLatitude>40,30N</exif:GPSLatitude></rdf:li></rdf:Bag></Iptc4xmpExt:LocationCreated><Iptc4xmpExt:LocationShown><rdf:Bag><rdf:li rdf:parseType="Resource"><exif:GPSLongitude>11,15E</exif:GPSLongitude></rdf:li></rdf:Bag></Iptc4xmpExt:LocationShown></rdf:Description></rdf:RDF></x:xmpmeta>'
            packet=b'XML:com.adobe.xmp\0\0\0\0\0'+xmp;kind=b'iTXt'
            chunk=struct.pack('>I',len(packet))+kind+packet+struct.pack('>I',zlib.crc32(kind+packet))
            png=png[:33]+chunk+png[33:]
            boundary='----fixture'+secrets.token_hex(10)
            def field(k,v):return f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
            payload=field('csrf',csrf)+field('action','upload')+f'--{boundary}\r\nContent-Disposition: form-data; name="image"; filename="synthetic.png"\r\nContent-Type: image/png\r\n\r\n'.encode()+png+f'\r\n--{boundary}--\r\n'.encode()
            status,h,_=admin.req('/admin-media.php','POST',body=payload,content_type='multipart/form-data; boundary='+boundary,headers={'X-CMS-Upload-Progress':'1'})
            assert status==204 and len(h['x-cms-upload-media-id'])==32
            mid=h['x-cms-upload-media-id']
            with db(root) as con:
                f=con.execute('SELECT file_id,storage_key FROM media_files WHERE media_id=?',(mid,)).fetchone()
                fid,storage=f['file_id'],f['storage_key']
            original_path=root/'content-data/content/cms'/storage
            original=original_path.read_bytes();manifest=original_path.parent/'asset.json';original_manifest=manifest.read_bytes()
            review=root/'content-data/content/cms/media-metadata'/f'{mid}.json'
            assert state(root,mid)['rights_status']=='unverified' and not review.exists()
            initial_metadata_state=state(root,mid)
            inspect=f'/admin-media.php?asset={mid}&file=0&metadata=1'
            assert visitor.req(inspect)[0]==303
            status,headers,inspected=admin.req(inspect)
            assert status==200 and 'no-store' in headers['cache-control'] and 'noindex' in headers['x-robots-tag']
            assert b'PRIVATE-XMP-FIXTURE &lt;script&gt;' in inspected and b'12.5666667' in inspected and b'<script>' not in inspected
            assert b'XMP-Aufnahme' in inspected and b'IPTC Location Created' in inspected and b'IPTC Location Shown' in inspected
            assert b'40,30N' in inspected and b'11,15E' in inspected and inspected.count(b'kein Koordinatenpaar gebildet')==2
            assert b'40.5' not in inspected and b'11.25' not in inspected
            private_editor=Browser(port);private_editor.login('editor')
            assert private_editor.req(inspect)[0]==200
            reviewer=Browser(port);reviewer.login('reviewer')
            assert reviewer.req(inspect)[0]==403
            assert admin.req(inspect+'&download=1')[0]==404
            assert admin.req('/admin-media.php?asset='+('f'*32)+'&file=0&metadata=1')[0]==404
            assert admin.req(f'/admin-media.php?asset={mid}&file=0&download=1')[2]==original
            assert state(root,mid)==initial_metadata_state and original_path.read_bytes()==original and manifest.read_bytes()==original_manifest and not review.exists()
            status,_,body=admin.req(f'/admin-media.php?selected={mid}&tab=edit')
            assert status==200 and b'data-media-initial-tab="edit"' in body and b'Gespeicherte Quellenangabe' in body and b'Private Aufnahmedaten' in body
            form=Forms(body.decode()).action('metadata')
            assert set(form)=={'csrf','action','media_id','expected_revision','title','alt_text','creator','license','source_url','description'}
            data={**form,'title':TITLE,'alt_text':ALT,'creator':CREATOR,'license':LICENSE,'source_url':SOURCE,'description':DESCRIPTION}
            # Protected endpoint. Editor/anonymous and malformed submissions cannot write.
            assert visitor.req('/admin-media.php','POST',data)[0]==303
            editor=Browser(port);editor.login('editor')
            assert editor.req('/admin-media.php','POST',data)[0]==403
            assert admin.req('/admin-media.php','POST',{**data,'csrf':'bad'})[0]==403
            for invalid in ['javascript:alert(1)','https://user:password@example.test/file','https://example.test/a\nb','/relative']:
                assert admin.req('/admin-media.php','POST',{**data,'source_url':invalid})[0]==400
            assert admin.req('/admin-media.php','POST',{**data,'description':'x'*2001})[0]==400
            assert admin.req('/admin-media.php','POST',{**data,'rights_status':'approved'})[0]==400
            # A real foreign-tenant asset row must remain untouched, not just an unknown ID.
            foreign='a'*32
            with db(root) as con:
                con.execute("INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,title,rights_status,created_at) VALUES(?,?,?,?,?,?,?,?)",
                    ('other-site',foreign,foreign,'image','image/png','Foreign fixture','unverified',now))
            assert admin.req('/admin-media.php','POST',{**data,'media_id':foreign})[0]==400
            with db(root) as con:
                assert con.execute("SELECT title,source_url,rights_status FROM media_assets WHERE site_id='other-site' AND media_id=?",(foreign,)).fetchone()[:]==('Foreign fixture',None,'unverified')
            assert not review.exists()
            # Immutable published synthetic article usage exists before metadata edits.
            cid='a'*32;vid='b'*32
            with db(root) as con:
                con.execute('INSERT INTO content_items(site_id,content_id,created_at) VALUES(?,?,?)',(SITE,cid,now))
                con.execute('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,lifecycle,schema_version,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    (SITE,vid,cid,1,'page','standard','Synthetic article','synthetic-article','de','plain',json.dumps('Synthetic article text'),'published',1,now))
                con.execute('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)',(SITE,cid,vid,now,'synthetic-article'))
                con.execute('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,usage_role,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?)',
                    (SITE,'c'*32,mid,cid,vid,'cover',0,now))
            published=snapshot(root)
            url=f'/media.php?id={mid}&file={fid}';detail=f'/bilderbibliothek.php?id={mid}&file={fid}'
            assert visitor.req(url)[0]==404 and visitor.req(detail)[0]==404
            status,_,library=visitor.req('/bilderbibliothek.php');assert status==200 and SOURCE.encode() not in library and TITLE.encode() not in library
            status,h,_=admin.req('/admin-media.php','POST',data)
            assert status==303 and 'tab=edit' in h['location']
            after=state(root,mid)
            assert after['rights_status']=='unverified' and after['title']==TITLE and after['alt_text']==ALT and after['creator']==CREATOR
            assert after['license']==LICENSE and after['source_url']==SOURCE
            old_record=json.loads(original_manifest)['asset']['legacy_record']
            assert json.loads(after['metadata_json'])=={**old_record,'editorial_description':DESCRIPTION}
            proof=json.loads(review.read_text())
            assert proof['rights_status']=='unverified' and proof['site_id']==SITE and proof['media_id']==mid and proof['catalog_snapshot']==json.loads(original_manifest)['asset']
            assert set(proof['editorial_metadata'])=={'title','alt_text','creator','license'}
            assert proof['editorial_provenance']=={'source_url':SOURCE,'description':DESCRIPTION}
            assert snapshot(root)==published and original_path.read_bytes()==original and manifest.read_bytes()==original_manifest
            assert visitor.req(url)[0]==404 and visitor.req(detail)[0]==404
            status,_,library=visitor.req('/bilderbibliothek.php');assert status==200 and SOURCE.encode() not in library and TITLE.encode() not in library
            status,_,body=admin.req(f'/admin-media.php?selected={mid}&tab=edit')
            assert SOURCE.encode() in body and LICENSE.encode() in body and TITLE.encode() in body
            assert admin.req(f'/admin-media.php?asset={mid}&file=0')[0]==200
            # Replayed extended form cannot overwrite another saved exact source.
            assert admin.req('/admin-media.php','POST',{**data,'source_url':'https://example.test/changed'})[0]==400
            assert state(root,mid)['source_url']==SOURCE
            # A change in the source alone (identical legacy four fields) invalidates an extended form.
            source_form=Forms(body.decode()).action('metadata')
            same_base={**source_form,'title':TITLE,'alt_text':ALT,'creator':CREATOR,'license':LICENSE,'description':DESCRIPTION}
            assert admin.req('/admin-media.php','POST',{**same_base,'source_url':SOURCE+'?fixture=1'})[0]==303
            assert admin.req('/admin-media.php','POST',{**same_base,'source_url':SOURCE+'?stale=1'})[0]==400
            assert state(root,mid)['source_url']==SOURCE+'?fixture=1'
            status,_,body=admin.req(f'/admin-media.php?selected={mid}&tab=edit')
            source_form=Forms(body.decode()).action('metadata')
            assert admin.req('/admin-media.php','POST',{**source_form,'title':TITLE,'alt_text':ALT,'creator':CREATOR,'license':LICENSE,'source_url':SOURCE,'description':DESCRIPTION})[0]==303
            status,_,body=admin.req(f'/admin-media.php?selected={mid}&tab=edit')
            # The historic four-field action cannot wipe the newly recorded provenance.
            old_form=Forms(body.decode()).action('metadata');old_form.pop('source_url');old_form.pop('description')
            assert admin.req('/admin-media.php','POST',{**old_form,'title':TITLE,'alt_text':ALT,'creator':CREATOR,'license':LICENSE})[0]==303
            assert state(root,mid)['source_url']==SOURCE and json.loads(state(root,mid)['metadata_json'])['editorial_description']==DESCRIPTION
            status,_,body=admin.req(f'/admin-media.php?selected={mid}&tab=edit')
            # Keep current approval as a separate explicit choice.
            csrf=Forms(body.decode()).csrf()
            assert admin.req('/admin-media.php','POST',{'csrf':csrf,'action':'rights','media_id':mid,'expected_status':'unverified','rights_status':'approved'})[0]==303
            assert state(root,mid)['rights_status']=='approved'
            status,_,public_image=visitor.req(url);assert status==200 and b'PRIVATE-XMP-FIXTURE' not in public_image and public_image!=original
            status,_,public=visitor.req(detail)
            assert b'PRIVATE-XMP-FIXTURE' not in public and b'12.5666667' not in public
            assert status==200 and SOURCE.encode() in public and LICENSE.encode() in public and CREATOR.encode() in public \
                and 'Synthetischer Quarz. Testklassifikation Mineralsilikat.'.encode() in public
            assert original_path.read_bytes()==original and manifest.read_bytes()==original_manifest and snapshot(root)==published
            # Existing approved source and description require explicit separate re-review, no implicit rights change.
            status,_,body=admin.req(f'/admin-media.php?selected={mid}&tab=edit')
            form=Forms(body.decode()).action('metadata')
            assert 'source_url' not in form and 'description' not in form and SOURCE.encode() in body
            rejected={**form,'title':TITLE,'alt_text':ALT,'creator':CREATOR,'license':LICENSE,
                'source_url':'https://example.test/other','description':DESCRIPTION}
            assert admin.req('/admin-media.php','POST',rejected)[0]==400
            assert state(root,mid)['rights_status']=='approved' and state(root,mid)['source_url']==SOURCE
            assert visitor.req(url)[0]==200
            # A tampered standalone DB source is not published against the independent proof.
            with db(root) as con:con.execute('UPDATE media_assets SET source_url=? WHERE site_id=? AND media_id=?',('https://example.test/tamper',SITE,mid))
            assert visitor.req(url)[0]==404 and visitor.req(detail)[0]==404
            with db(root) as con:con.execute('UPDATE media_assets SET source_url=? WHERE site_id=? AND media_id=?',(SOURCE,SITE,mid))
            assert visitor.req(url)[0]==200
            with db(root,'cms.sqlite') as con:
                actions=[r['action'] for r in con.execute('SELECT action FROM cms_audit_events WHERE object_id=?',(mid,))]
                assert actions.count('media.metadata.updated')==4 and actions.count('media.rights.review')==1
            # Restore DB records offline from the independent existing proof, never auto-approve.
            with db(root) as con:
                con.execute('DELETE FROM content_media_usages WHERE media_id=?',(mid,))
                con.execute('DELETE FROM media_files WHERE media_id=?',(mid,))
                con.execute('DELETE FROM media_assets WHERE media_id=?',(mid,))
            run(root,['recover-upload-media.php',str(root),'--apply'])
            recovered=state(root,mid)
            assert recovered['rights_status']=='unverified' and recovered['source_url']==SOURCE and recovered['license']==LICENSE
            assert json.loads(recovered['metadata_json'])['editorial_description']==DESCRIPTION
            assert original_path.read_bytes()==original and manifest.read_bytes()==original_manifest and visitor.req(url)[0]==404
        finally:p.terminate();p.wait(timeout=5)
    assert SECRET not in server_log.read_text(errors='replace')
print('Native media metadata: direct private draft editor, source and description validation, preserved origin, CSRF/roles/site/stale guards, separate approval/public provenance, approved state unchanged, mismatch fail closed, offline recovery retains provenance without approval.')
