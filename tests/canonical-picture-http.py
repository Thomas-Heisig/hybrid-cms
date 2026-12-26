#!/usr/bin/env python3
"""Real renderer/isolated router, only generated PNG fixture bytes."""
import importlib.util
import os
from pathlib import Path
import shutil
import tempfile
import urllib.request
import urllib.error
import html
import re
spec=importlib.util.spec_from_file_location('fixture',Path(__file__).with_name('canonical-editorial-http.py'))
f=importlib.util.module_from_spec(spec);spec.loader.exec_module(f)

def raw(base,path,method='GET'):
    req=urllib.request.Request(base+path,method=method)
    try:r=urllib.request.urlopen(req,timeout=60)
    except urllib.error.HTTPError as error:r=error
    with r:return r.status,r.read(),r.headers
def run(driver):
    with tempfile.TemporaryDirectory(prefix='canonical-picture-http-'+driver) as folder:
        root=Path(folder)
        for directory in ('app','public','bin','tests'):
            shutil.copytree(f.ROOT/directory,root/directory)
        (root/'var').mkdir()
        env=dict(os.environ)
        for flag in ('CMS_CANONICAL_ISOLATED_TEST','CMS_CANONICAL_REAL_RENDER_TEST','CMS_CANONICAL_PICTURE_TEST'):env.pop(flag,None)
        f.checked(['php','bin/setup.php','Fictional picture view',driver],root,env)
        env['CMS_CANONICAL_ISOLATED_TEST']='1'
        f.checked(['php','tests/canonical-picture-http-fixture.php'],root,env)
        env['CMS_CANONICAL_REAL_RENDER_TEST']='1';env['CMS_CANONICAL_PICTURE_TEST']='1'
        server,base=f.serve(root,env,False)
        try:
            assert raw(base,'/media.php?id=7&variant=medium')[0]==503
        finally:f.stop(server)
        server,base=f.serve(root,env)
        try:
            status,page,headers=raw(base,'/index.php?seite=picture-fixture')
            assert status==200 and b'cms-reading-article' in page and b'Visible fixture text.' in page
            markup=html.unescape(page.decode('utf-8'))
            assert 'media.php?id=7&variant=medium' in markup and 'Fixture creator' in markup
            assert 'media.php?id=8' not in markup and 'media.php?id=9' not in markup and 'private location fixture' not in markup
            for variant in ('original','thumbnail','medium','large'):
                path='/media.php?id=7&variant='+variant
                status,picture,headers=raw(base,path)
                assert status==200 and picture.startswith(b'\x89PNG\r\n\x1a\n') and b'PRIVATE-SYNTHETIC-METADATA' not in picture
                assert headers['Content-Type']=='image/png' and int(headers['Content-Length'])==len(picture)
                assert headers['Cache-Control']=='no-store' and headers['X-Content-Type-Options']=='nosniff'
                status,body,head=raw(base,path,'HEAD');assert status==200 and body==b'' and head['Content-Length']==headers['Content-Length']
            for query in ('id=8&variant=original','id=9&variant=medium','id=10&variant=original','id=999&variant=medium',
                'id=7&variant=medium&preview=1','id=7&variant=medium&download=1','id=7&variant=medium&id=8',
                'id=7&variant=source-aaa.png','id=7&variant=../original','id[]=7&variant=medium','id=7','id=7&variant=medium&x=1'):
                assert raw(base,'/media.php?'+query)[0]==404
            assert raw(base,'/media.php?id=7&variant=medium','POST')[0]==405
        finally:f.stop(server)
        env.pop('CMS_CANONICAL_PICTURE_TEST')
        server,base=f.serve(root,env)
        try:
            assert raw(base,'/media.php?id=7&variant=medium')[0]==404
            assert b'media.php?id=7' not in raw(base,'/index.php?seite=picture-fixture')[1]
        finally:f.stop(server)
        env.pop('CMS_CANONICAL_REAL_RENDER_TEST');env.pop('CMS_CANONICAL_ISOLATED_TEST')
        server,base=f.serve(root,env,False)
        try:
            assert raw(base,'/index.php?seite=picture-fixture')[0]==404
            assert raw(base,'/media.php?id=7&variant=medium')[0]==404
        finally:f.stop(server)
        print('PASS isolated canonical picture HTTP '+driver+' exact variants, private/corrupt/forged denial, GET/HEAD and native unchanged')

if __name__=='__main__':
    for driver in ('json','sqlite'):run(driver)
