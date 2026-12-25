#!/usr/bin/env python3
"""Exercise the actual existing article renderers over canonical publication pins."""
import importlib.util
import os
from pathlib import Path
import shutil
import tempfile

spec=importlib.util.spec_from_file_location('fixture',Path(__file__).with_name('canonical-editorial-http.py'))
f=importlib.util.module_from_spec(spec);spec.loader.exec_module(f)

def run(driver):
    with tempfile.TemporaryDirectory(prefix='canonical-real-render-'+driver) as folder:
        root=Path(folder)
        for directory in ('app','public','bin','tests'):
            shutil.copytree(f.ROOT/directory,root/directory)
        (root/'var').mkdir()
        env=dict(os.environ);env.pop('CMS_CANONICAL_ISOLATED_TEST',None);env.pop('CMS_CANONICAL_REAL_RENDER_TEST',None)
        f.checked(['php','bin/setup.php','Fictional actual renderer',driver],root,env)
        f.checked(['php','bin/set-password.php'],root,env,f.PASSWORD+'\n'+f.PASSWORD+'\n')
        env['CMS_CANONICAL_ISOLATED_TEST']='1'
        f.checked(['php','tests/canonical-editorial-http-fixture.php'],root,env)
        env['CMS_CANONICAL_REAL_RENDER_TEST']='1'
        # Real renderer mode is only available through the dedicated router.
        server,base=f.serve(root,env,False)
        try:f.request(f.browser(),base,'/index.php?seite=gleich',expected=503)
        finally:f.stop(server)
        server,base=f.serve(root,env)
        try:
            guest=f.browser();owner=f.browser()
            article,_,headers=f.request(guest,base,'/index.php?seite=gleich')
            assert 'Publik A' in article and 'Alter Beitrag' in article
            assert 'Isolierte Prüfinstallation' not in article and '<pre>Publik A</pre>' not in article
            assert 'cms-reading-article' in article and 'starter-footer' in article
            assert 'Vorübergehend nicht verfügbar' not in article
            assert headers.get('X-Robots-Tag')=='noindex, nofollow'
            f.request(guest,base,'/media.php?id=1',expected=404)
            login=f.request(owner,base,'/admin.php')[0]
            f.request(owner,base,'/admin.php',{'action':'login','csrf':f.field(login,'csrf'),'password':f.PASSWORD})
            form=f.request(owner,base,'/admin.php?bereich=inhalte&bearbeiten=1')[0]
            revised=f.command(owner,base,form,'canonical-save',extra={'role':'post','title':'Neue Fassung','slug':'gleich','summary':'Kurz','body':'Private Fassung','format':'plain'})[0]
            assert 'Private Fassung' not in f.request(guest,base,'/index.php?seite=gleich')[0]
            f.command(owner,base,revised,'canonical-publish')
            assert 'Private Fassung' in f.request(guest,base,'/index.php?seite=gleich')[0]
            # Create an actual structured detail (the native topic detail has its own entrypoint).
            new=f.request(owner,base,'/admin.php?bereich=inhalte&neu=1')[0]
            draft=f.command(owner,base,new,'canonical-save',extra={'role':'service','title':'Fiktive Leistung','slug':'real-render-service','summary':'Fiktiver Auszug','body':'Sichtbarer Text <script>not executable</script>','format':'plain'})[0]
            f.request(guest,base,'/structured.php?slug=real-render-service',expected=404)
            published=f.command(owner,base,draft,'canonical-publish')[0]
            html=f.request(guest,base,'/structured.php?slug=real-render-service')[0]
            assert 'Fiktive Leistung' in html and 'Sichtbarer Text' in html
            assert 'cms-reading-article' in html and 'starter-footer' in html
            assert '<script>not executable</script>' not in html
            f.command(owner,base,published,'canonical-withdraw')
            f.request(guest,base,'/structured.php?slug=real-render-service',expected=404)
            # Old diagnostic topic endpoint remains outside this real-render slice.
            assert 'Isolierte Prüfinstallation' in f.request(guest,base,'/topics.php?slug=gleich')[0]
        finally:f.stop(server)
        # Native remains empty: the production source selection has not changed.
        env.pop('CMS_CANONICAL_ISOLATED_TEST');env.pop('CMS_CANONICAL_REAL_RENDER_TEST')
        server,base=f.serve(root,env,False)
        try:f.request(f.browser(),base,'/index.php?seite=gleich',expected=404)
        finally:f.stop(server)
        print('PASS canonical actual classic/structured HTML '+driver+'; published pin, draft, publish, withdraw, no media serving, normal runtime unchanged')

if __name__=='__main__':
    for driver in ('json','sqlite'):run(driver)
