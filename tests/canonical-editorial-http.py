#!/usr/bin/env python3
"""Real HTTP contract through admin.php, index.php, structured.php and topics.php.
No current installation files: each run creates two fresh temporary checkouts."""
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

ROOT = Path(__file__).resolve().parents[1]
PASSWORD = 'Fictional-test-password-2026'

def checked(args, cwd, env, input=None):
    out = subprocess.run(args,cwd=cwd,env=env,input=input,text=True,capture_output=True,check=True)
    return out.stdout

def port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        return sock.getsockname()[1]

def browser():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def request(opener, base, path, data=None, expected=200):
    body = None if data is None else urllib.parse.urlencode(data, doseq=True).encode()
    req = urllib.request.Request(base + path, data=body)
    try:
        response = opener.open(req, timeout=15)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        html = response.read().decode('utf-8')
        assert response.status == expected, (path, response.status, expected, html[:200])
        return html, response.geturl(), response.headers

def field(html,name):
    match = re.search(r'name="'+re.escape(name)+r'" value="([^"]+)"',html)
    assert match, name
    return match.group(1)

def serve(cwd, env, isolated_router=True):
    p=port()
    sessions=cwd/'sessions';sessions.mkdir(exist_ok=True)
    args=['php','-d','session.save_path='+str(sessions),'-d','session.serialize_handler=php','-S','127.0.0.1:'+str(p),'-t','public']
    if isolated_router:
        args.append('bin/canonical-editorial-test-router.php')
    process=subprocess.Popen(args,cwd=cwd,env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    base='http://127.0.0.1:'+str(p)
    for _ in range(50):
        try:
            with socket.create_connection(('127.0.0.1',p),timeout=.1):
                return process,base
        except OSError:
            time.sleep(.1)
    process.terminate();process.wait(timeout=5)
    raise RuntimeError('Test server did not start')

def stop(process):
    process.terminate()
    process.wait(timeout=10)

def command(opener,base,html,action,id=None,extra=None,expected=200):
    values={'csrf':field(html,'csrf'),'action':action,
            'id':field(html,'id') if id is None else str(id),'expected':field(html,'expected')}
    if extra: values.update(extra)
    route='/admin.php?bereich=inhalte'
    if values['id']!='0': route+='&eintrag='+values['id']
    return request(opener,base,route,values,expected)

def create(owner,base,role,slug,relationships=()):
    form=request(owner,base,'/admin.php?bereich=inhalte&neu=1')[0]
    html,url,_=command(owner,base,form,'canonical-save',extra={
        'role':role,'title':role+' title','slug':slug,'summary':'Summary '+role,
        'body':'Body '+role+' <script>private-marker</script>','format':'plain',
        'relation_target[]':[str(r[0]) for r in relationships],
        'relation_type[]':[r[1] for r in relationships],
        'relation_detail[]':['' for _ in relationships],
    })
    id=int(urllib.parse.parse_qs(urllib.parse.urlparse(url).query)['eintrag'][0])
    assert 'Entwurf' in html
    assert request(owner,base,'/index.php?inhalt='+slug,expected=404)[0]
    return id,html

def run(driver):
    with tempfile.TemporaryDirectory(prefix='canonical-http-'+driver+'-') as name:
        cwd=Path(name)
        for folder in ('app','public','bin','tests'):
            shutil.copytree(ROOT/folder,cwd/folder)
        (cwd/'var').mkdir()
        env=dict(os.environ)
        env.pop('CMS_CANONICAL_ISOLATED_TEST',None)
        checked(['php','bin/setup.php','Fictional HTTP fixture',driver],cwd,env)
        checked(['php','bin/set-password.php'],cwd,env,PASSWORD+'\n'+PASSWORD+'\n')
        # Ordinary runtime remains native, and cannot accidentally see fixture content.
        server,base=serve(cwd,env,False)
        try:
            normal=request(browser(),base,'/admin.php')[0]
            assert 'Isolierte Prüfinstallation' not in normal
            assert 'Publik A' not in request(browser(),base,'/index.php')[0]
        finally:
            stop(server)
        env['CMS_CANONICAL_ISOLATED_TEST']='1'
        checked(['php','tests/canonical-editorial-http-fixture.php'],cwd,env)
        # Even with env flag, without the dedicated router the real entrypoint fails closed.
        server,base=serve(cwd,env,False)
        try:
            request(browser(),base,'/admin.php',expected=503)
        finally:
            stop(server)
        server,base=serve(cwd,env)
        try:
            guest=browser();owner=browser()
            login,_,headers=request(guest,base,'/admin.php')
            assert 'Redaktion anmelden' in login and 'Alter Beitrag' not in login
            assert headers.get('X-Robots-Tag')=='noindex, nofollow'
            assert 'HttpOnly' in headers.get('Set-Cookie','') and 'SameSite=Strict' in headers.get('Set-Cookie','')
            request(guest,base,'/admin.php',{'action':'canonical-save','csrf':field(login,'csrf')},403)
            login=request(owner,base,'/admin.php')[0]
            request(owner,base,'/admin.php',{'action':'login','password':PASSWORD,'csrf':'wrong'},403)
            home,_,_=request(owner,base,'/admin.php',{'action':'login','password':PASSWORD,'csrf':field(login,'csrf')})
            assert 'Alle Inhalte' in home and 'Alter Beitrag' in home and 'Altes Thema' in home
            # Session ID binding is server-side; a valid owner login persists the exact
            # verified installation identity, and a mismatched stored session loses access.
            sid=next(c.value for handler in owner.handlers if isinstance(handler,urllib.request.HTTPCookieProcessor)
                     for c in handler.cookiejar if c.name=='STARTERCMS')
            session_file=cwd/'sessions'/('sess_'+sid)
            actual_installation=json.loads((cwd/'var'/'storage.json').read_text(encoding='utf-8'))['installation']
            correct=('installation|s:32:"'+actual_installation+'";').encode()
            wrong=('installation|s:32:"'+('1'*32 if actual_installation=='0'*32 else '0'*32)+'";').encode()
            data=session_file.read_bytes();assert correct in data
            session_file.write_bytes(data.replace(correct,wrong,1))
            denied=request(owner,base,'/admin.php')[0]
            assert 'Redaktion anmelden' in denied and 'Alter Beitrag' not in denied
            request(owner,base,'/admin.php',{'action':'canonical-save','csrf':field(denied,'csrf')},403)
            home,_,_=request(owner,base,'/admin.php',{'action':'login','password':PASSWORD,'csrf':field(denied,'csrf'),'installation':'request-is-not-trusted'})
            assert 'Alle Inhalte' in home and 'Alter Beitrag' in home
            sid=next(c.value for handler in owner.handlers if isinstance(handler,urllib.request.HTTPCookieProcessor)
                     for c in handler.cookiejar if c.name=='STARTERCMS')
            assert correct in (cwd/'sessions'/('sess_'+sid)).read_bytes()
            one=request(owner,base,'/admin.php?bereich=inhalte')[0]
            two=request(owner,base,'/admin.php?bereich=struktur')[0]
            assert 'Alter Beitrag' in one and 'Altes Thema' in one and 'Alter Beitrag' in two and 'Altes Thema' in two
            # The quality list is authenticated, uses global IDs and never exposes task markers publicly.
            queue_path='/admin.php?bereich=inhalte&ansicht=arbeitsliste'
            forbidden=request(guest,base,queue_path)[0]
            assert 'Redaktion anmelden' in forbidden and 'data-quality-code=' not in forbidden
            fresh=request(owner,base,'/admin.php?bereich=inhalte&neu=1')[0]
            gap,url,_=command(owner,base,fresh,'canonical-save',extra={'role':'post','title':'Fiktive Luecke','slug':'fiktive-luecke','summary':'','body':'','format':'plain'})
            queue=request(owner,base,queue_path)[0]
            assert 'Fiktive Luecke' in queue and 'data-quality-code="missing_summary"' in queue and 'data-quality-code="missing_body"' in queue
            published_gap,_,_=command(owner,base,gap,'canonical-publish')
            public_gap=request(guest,base,'/index.php?inhalt=fiktive-luecke')[0]
            assert 'Fiktive Luecke' in public_gap and 'data-quality-code=' not in public_gap
            command(owner,base,published_gap,'canonical-save',extra={'role':'post','title':'Fiktive Luecke','slug':'fiktive-luecke','summary':'Kurztext','body':'Inhalt','format':'plain'})
            assert 'Fiktive Luecke' not in request(owner,base,queue_path)[0]
            old=request(owner,base,'/admin.php?bereich=inhalte&bearbeiten=1')[0]
            assert 'Publik A' in old and 'Inhalt bearbeiten' in old
            assert 'class="admin-body"' in old and '<datalist id="canonical-relation-targets">' in old
            assert 'list="canonical-relation-targets"' in old
            assert 'Publik A' in request(guest,base,'/index.php?seite=gleich')[0]
            assert 'Publik B' in request(guest,base,'/structured.php?slug=gleich')[0]
            assert 'Publik B' in request(guest,base,'/topics.php?slug=gleich')[0]
            # Real form save in shared editor; native route still returns the public pin.
            edited,_,_=command(owner,base,old,'canonical-save',extra={'role':'post','title':'Alter Beitrag überarbeitet',
                'slug':'gleich','summary':'Kurz','body':'A privater Entwurf','format':'plain'})
            assert 'A privater Entwurf' in edited
            assert 'A privater Entwurf' not in request(guest,base,'/index.php?seite=gleich')[0]
            assert 'Publik A' in request(guest,base,'/index.php?seite=gleich')[0]
            command(owner,base,old,'canonical-save',extra={'role':'post','title':'Veraltet','slug':'gleich',
                'summary':'Kurz','body':'Veraltet','format':'plain'},expected=409)
            published,_,_=command(owner,base,edited,'canonical-publish')
            assert 'A privater Entwurf' in request(guest,base,'/index.php?seite=gleich')[0]
            assert 'Publik B' in request(guest,base,'/structured.php?slug=gleich')[0]
            # Create every requested semantic function over one editor, one revision lifecycle.
            ids={}
            for role in ('category','topic','place','chronology','source','collection','navigation','page','post'):
                links=[(ids['category'],'belongsTo')] if role=='place' else ([(ids['place'],'linksTo')] if role in ('navigation','collection') else [])
                id,edit=create(owner,base,role,'neu-'+role,links);ids[role]=id
                edit,_,_=command(owner,base,edit,'canonical-publish')
                page=request(guest,base,'/index.php?inhalt=neu-'+role)[0]
                assert role+' title' in page and '&lt;script&gt;private-marker&lt;/script&gt;' in page
                assert '<script>private-marker</script>' not in page
            category=request(guest,base,'/index.php?inhalt=neu-category')[0]
            assert 'place title' in category
            navigation=request(guest,base,'/index.php?inhalt=neu-navigation')[0]
            assert 'place title' in navigation
            place_form=request(owner,base,'/admin.php?bereich=inhalte&eintrag='+str(ids['place']))[0]
            assert 'Veröffentlichungszeitraum' in place_form and 'workflow_submitted' in place_form
            schedule={'role':'place','title':'place title','slug':'neu-place','summary':'Summary place',
                'body':'Body place <script>private-marker</script>','format':'plain',
                'relation_target[]':[str(ids['category'])],'relation_type[]':['belongsTo'],'relation_detail[]':[''],
                'workflow_submitted':'1','workflow_publish_at':'2099-01-01','workflow_expires_at':''}
            command(owner,base,place_form,'canonical-save',extra=schedule,expected=422)
            schedule['workflow_publish_at']='2099-01-01T00:00:00Z'
            scheduled,_,_=command(owner,base,place_form,'canonical-save',extra=schedule)
            assert 'place title' in request(guest,base,'/index.php?inhalt=neu-place')[0]
            scheduled,_,_=command(owner,base,scheduled,'canonical-publish')
            request(guest,base,'/index.php?inhalt=neu-place',expected=404)
            assert 'place title' not in request(guest,base,'/index.php?inhalt=neu-category')[0]
            schedule['workflow_publish_at']=''
            repaired,_,_=command(owner,base,scheduled,'canonical-save',extra=schedule)
            request(guest,base,'/index.php?inhalt=neu-place',expected=404)
            place_form,_,_=command(owner,base,repaired,'canonical-publish')
            assert 'place title' in request(guest,base,'/index.php?inhalt=neu-place')[0]
            assert 'place title' in request(guest,base,'/index.php?inhalt=neu-category')[0]
            command(owner,base,place_form,'canonical-withdraw')
            request(guest,base,'/index.php?inhalt=neu-place',expected=404)
            assert 'place title' not in request(guest,base,'/index.php?inhalt=neu-category')[0]
            assert 'place title' not in request(guest,base,'/index.php?inhalt=neu-navigation')[0]
            # Production write paths are not merely hidden, they are blocked in test mode.
            request(owner,base,'/admin.php',{'action':'save','csrf':field(place_form,'csrf')},422)
            request(owner,base,'/admin.php',{'action':'save-structured','csrf':field(place_form,'csrf')},422)
            request(owner,base,'/admin-ai-proposal.php',expected=404)
            request(owner,base,'/api.php',expected=404)
            request(owner,base,'/assets/admin.css')
            # Logout expires the session and prevents further canonical writes.
            request(owner,base,'/admin.php',{'action':'logout','csrf':field(place_form,'csrf')})
            assert 'Redaktion anmelden' in request(owner,base,'/admin.php')[0]
            request(owner,base,'/admin.php',{'action':'canonical-withdraw','csrf':field(place_form,'csrf')},403)
            verify=checked(['php','-r',
                'require "app/starter.php"; $s=starterStorage(); echo json_encode([count($s->editorContents()),count($s->structuredItems(false)),count($s->listRedirects())]);'],
                cwd,env)
            assert json.loads(verify)==[0,0,0],verify
            # A tampered marker must never fall back to the legacy store.
            marker=cwd/'var'/'canonical-isolated'/'test.json'
            original=marker.read_bytes();bad=json.loads(original);bad['installation']='0'*32
            marker.write_text(json.dumps(bad),encoding='utf-8')
            request(guest,base,'/index.php?seite=gleich',expected=503)
            request(owner,base,'/admin.php',expected=503)
            marker.write_bytes(original)
            assert 'A privater Entwurf' in request(guest,base,'/index.php?seite=gleich')[0]
            # Nonempty legacy source is explicitly refused before any canonical editing.
            checked(['php','-r', 'require "app/starter.php"; starterStorage()->save(0,0,["type"=>"post","title"=>"Unexpected native row","slug"=>"native-row","excerpt"=>"","body"=>"Native","status"=>"draft","body_format"=>"plain"]);'],cwd,env)
            request(guest,base,'/index.php?seite=gleich',expected=503)
            request(owner,base,'/admin.php',expected=503)
        finally:
            stop(server)
        print('PASS actual admin.php / public HTTP',driver,'owner auth, installation-bound session, CSRF, conflict, role editor, publish/withdraw, old routes, native writes blocked, native store empty, marker and nonempty source refused')

if __name__=='__main__':
    for driver in ('json','sqlite'):
        run(driver)
