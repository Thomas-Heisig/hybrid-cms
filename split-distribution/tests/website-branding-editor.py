#!/usr/bin/env python3
"""Real HTTP regression: compact brand/social controls preserve CMS data."""
import html,http.cookiejar,json,os,re,shutil,socket,subprocess,tempfile,time,urllib.error,urllib.parse,urllib.request
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):return None
with tempfile.TemporaryDirectory(prefix='website-brand-fixture-') as tmp:
    root=Path(tmp)/'instance';root.mkdir()
    for sub in ('core','public','tools'):shutil.copytree(ROOT/sub,root/sub)
    (root/'content-data/site-config').mkdir(parents=True)
    (root/'private/state').mkdir(parents=True)
    (root/'sessions').mkdir()
    config=root/'content-data/site-config/website-elements.json'
    (config.parent/'site.json').write_text(json.dumps({'schema_version':1,'site_id':'brand-fixture','site_key':'brand-fixture','site_name':'Brand fixture','language':'de'}))
    env={**os.environ,'CMS_INSTANCE_ROOT':str(root)}
    def cli(*args,**extra): subprocess.run(args,cwd=root,env={**env,**extra},check=True,stdout=subprocess.DEVNULL,timeout=60)
    cli('php','core/bin/initialize-split-databases.php',str(root));cli('php','core/bin/initialize-site.php')
    cli('php','core/bin/bootstrap-admin.php','brand-admin','Brand Admin',CMS_BOOTSTRAP_PASSWORD='synthetic-brand-test-password')
    profiles=[{'label':'Facebook – Beispiel','url':'https://example.org/community'},{'label':'Instagram','url':'https://www.instagram.com/testprofile/'}]
    brand={'enabled':True,'name':'Brand Custom','claim':'Claim','email':'contact@example.org','phone':'+49123456','address':'Öffentliche Testadresse','default_image':'','social_links':profiles}
    elements={'schema_version':1,'site_id':'brand-fixture','enabled':True,'navigation':[{'label':'Start','target':'route:home'},{'label':'Suche','target':'route:search','parent':'route:home'}],
        'footer_links':[],'footer_note':'Testhinweis','home_enabled':False,'home_heading':'','home_cards':[],'archive_heading':'','archive_cards':[],'branding':brand,'public_llms_index':False}
    config.write_text(json.dumps(elements,ensure_ascii=False),encoding='utf-8')
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server=subprocess.Popen(['php','-d','session.save_path='+str(root/'sessions'),'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
    def req(path,fields=None,status=200,client=opener):
        data=None if fields is None else urllib.parse.urlencode(fields).encode()
        try:resp=client.open(f'http://127.0.0.1:{port}'+path,data=data,timeout=30)
        except urllib.error.HTTPError as error:resp=error
        with resp:
            body=resp.read().decode();assert resp.status==status,(path,resp.status,status,body[:300])
            assert 'synthetic-brand-test-password' not in body
            return body
    def inputval(body,name):
        return html.unescape(re.search(r'name="'+re.escape(name)+r'" value="([^"]*)"',body).group(1))
    def fields(body,items):
        f={'csrf':inputval(body,'csrf'),'action':'save','expected_revision':inputval(body,'expected_revision'),
           'enabled':'1','home_enabled':'0','footer_note':'Testhinweis','home_heading':'','archive_heading':'','public_llms_index':'0'}
        for key in ('navigation','footer_links','home_cards','archive_cards'):
            limit=40 if key=='navigation' else 20
            for i in range(limit):
                row=elements[key][i] if i<len(elements[key]) else {}
                for field in ('label','target')+(('parent',) if key=='navigation' else ('media_id',) if key in ('home_cards','archive_cards') else ()):
                    f[f'{key}[{i}][{field}]']=row.get(field,'')
        for k,v in brand.items():
            if k!='social_links':f[f'branding[{k}]']='1' if k=='enabled' else v
        for i in range(8):
            row=items[i] if i<len(items) else {}
            for key in ('label','url'):f[f'branding[social_links][{i}][{key}]']=row.get(key,'')
        return f
    try:
        for i in range(100):
            try:req('/health.php');break
            except OSError: time.sleep(.1)
        else:raise AssertionError('No fixture server')
        req('/admin-website.php',status=303)
        login=req('/login.php');req('/login.php',{'csrf':inputval(login,'csrf'),'login_name':'brand-admin','password':'synthetic-brand-test-password'},303)
        original=config.read_bytes();body=req('/admin-website.php')
        assert 'website-branding-grid' in body and 'website-social-fieldset' in body and '2 von 8 Profilen belegt' in body
        assert 'website-social-more' in body and 'Weitere Profilplätze (5)' in body
        assert len(re.findall(r' data-website-social-row>',body))==8
        assert len(re.findall(r' data-social-preset>',body))==8
        assert '<option value="Facebook"></option>' in body and '<option value="GitHub"></option>' in body and 'data-example="https://x.com/…"' in body
        assert 'Facebook – Beispiel' in body and 'https://example.org/community' in body and 'https://www.instagram.com/testprofile/' in body
        assert config.read_bytes()==original
        # The eight actual named fields remain posted even when the spare
        # slots are collapsed; preset controls are display-only.
        assert all(f'name="branding[social_links][{i}][{key}]"' in body for i in range(8) for key in ('label','url'))
        req('/admin-website.php',fields(body,profiles),303)
        saved=json.loads(config.read_text(encoding='utf-8'))
        assert saved['branding']==brand and saved['navigation']==elements['navigation']
        body=req('/admin-website.php')
        updated=profiles+[{'label':'GitHub','url':'https://github.com/example'}]
        req('/admin-website.php',fields(body,updated),303)
        actual=json.loads(config.read_text(encoding='utf-8'));assert actual['branding']['social_links']==updated and actual['navigation']==elements['navigation']
        public=req('/index.php');assert 'https://github.com/example' in public and 'https://example.org/community' in public
        body=req('/admin-website.php');assert '3 von 8 Profilen belegt' in body
        before=config.read_bytes();bad=updated+[{'label':'X','url':'https://x.com/example?tracking=1'}]
        req('/admin-website.php',fields(body,bad),400)
        assert config.read_bytes()==before
        wrong=fields(body,updated);wrong['csrf']='bad';req('/admin-website.php',wrong,403);assert config.read_bytes()==before
    finally:
        server.terminate();server.wait(timeout=10)
print('Website & Marke: real admin HTTP, all slots, presets, compact groups, existing public URLs/labels preserved, add via normal form, malformed HTTPS/CSRF rejected.')
