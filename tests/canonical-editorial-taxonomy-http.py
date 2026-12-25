#!/usr/bin/env python3
"""Exercise the neutral taxonomy policy through the actual isolated HTTP entrypoints."""
import importlib.util
import pathlib
import tempfile
import re
import urllib.parse
import os

spec=importlib.util.spec_from_file_location('canonical_http',pathlib.Path(__file__).with_name('canonical-editorial-http.py'))
http=importlib.util.module_from_spec(spec);spec.loader.exec_module(http)

def links(html):
    return {urllib.parse.unquote(x) for x in re.findall(r'href="index.php\?inhalt=([^"]+)"',html)}

def run(driver):
    with tempfile.TemporaryDirectory(prefix='canonical-taxonomy-http-'+driver+'-') as name:
        cwd=pathlib.Path(name)
        for folder in ('app','public','bin','tests'):
            http.shutil.copytree(http.ROOT/folder,cwd/folder)
        (cwd/'var').mkdir()
        env=dict(os.environ);env.pop('CMS_CANONICAL_ISOLATED_TEST',None)
        http.checked(['php','bin/setup.php','Fictional taxonomy HTTP fixture',driver],cwd,env)
        http.checked(['php','bin/set-password.php'],cwd,env,http.PASSWORD+'\n'+http.PASSWORD+'\n')
        env['CMS_CANONICAL_ISOLATED_TEST']='1'
        http.checked(['php','tests/canonical-editorial-http-fixture.php'],cwd,env)
        server,base=http.serve(cwd,env)
        try:
            guest=http.browser();owner=http.browser()
            login=http.request(owner,base,'/admin.php')[0]
            http.request(owner,base,'/admin.php',{'action':'login','csrf':http.field(login,'csrf'),'password':http.PASSWORD})
            category,form=http.create(owner,base,'category','taxonomy-category')
            http.command(owner,base,form,'canonical-publish')
            private,form=http.create(owner,base,'category','taxonomy-private')
            assigned,form=http.create(owner,base,'post','taxonomy-assigned',[(2,'belongsTo'),(category,'belongsTo')])
            assert 'taxonomy-assigned' not in links(http.request(guest,base,'/topics.php?slug=gleich')[0])
            http.command(owner,base,form,'canonical-publish')
            free,form=http.create(owner,base,'page','taxonomy-free')
            http.command(owner,base,form,'canonical-publish')
            excluded,form=http.create(owner,base,'page','policy-excluded')
            http.command(owner,base,form,'canonical-publish')
            index=http.request(guest,base,'/topics.php')[0]
            assert 'taxonomy-category' in links(index) and 'taxonomy-private' not in links(index)
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/topics.php?slug=gleich')[0])
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/index.php?inhalt=taxonomy-category')[0])
            unassigned=links(http.request(guest,base,'/topics.php?view=unassigned')[0])
            assert {'taxonomy-free','policy-excluded'}<=unassigned and 'taxonomy-assigned' not in unassigned
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/topics.php?view=all')[0])
            http.request(guest,base,'/topics.php?bucket=available',expected=404)
            # Trusted fixed-path site policy, not a request option. This is only a disposable synthetic checkout.
            adapter=cwd/'app'/'site-canonical-taxonomy.php'
            adapter.write_text(r"""<?php
declare(strict_types=1);
function hybridCmsCanonicalTaxonomyPolicy(): \HybridCms\CanonicalEditorialStore\TaxonomyPolicy
{
    return new class extends \HybridCms\CanonicalEditorialStore\DefaultTaxonomyPolicy {
        public function virtualRoutes():array { return [
            '/topics.php?bucket=available'=>['kind'=>'unassigned','title'=>'Available'],
            '/topics.php?bucket=everything'=>['kind'=>'all','title'=>'Everything'],
        ]; }
        public function includeVirtual(string $kind,array $public,array $origin,array $publishedExtensions):bool {
            return $public['fields']['slug']!=='policy-excluded';
        }
    };
}
""",encoding='utf-8')
            custom=links(http.request(guest,base,'/topics.php?bucket=available')[0])
            assert 'taxonomy-free' in custom and 'policy-excluded' not in custom and 'taxonomy-assigned' not in custom
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/topics.php?bucket=everything')[0])
            http.request(guest,base,'/topics.php?view=unassigned',expected=404)
            index=http.request(guest,base,'/topics.php')[0]
            assert '/topics.php?bucket=available' in index and '/topics.php?view=unassigned' not in index
            form=http.request(owner,base,'/admin.php?bereich=inhalte&eintrag='+str(assigned))[0]
            saved,_,_=http.command(owner,base,form,'canonical-save',extra={'role':'post','title':'post title','slug':'taxonomy-assigned',
                'summary':'Summary post','body':'Text','format':'plain'})
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/topics.php?slug=gleich')[0])
            http.command(owner,base,saved,'canonical-publish')
            assert 'taxonomy-assigned' not in links(http.request(guest,base,'/topics.php?slug=gleich')[0])
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/topics.php?bucket=available')[0])
            # Fail closed for a wrong trusted adapter; no fallback to another editable data source.
            adapter.write_text('<?php function hybridCmsCanonicalTaxonomyPolicy(){ return new stdClass(); }',encoding='utf-8')
            http.request(guest,base,'/topics.php',expected=503)
            adapter.unlink()
            assert 'taxonomy-assigned' in links(http.request(guest,base,'/topics.php?view=unassigned')[0])
        finally:
            http.stop(server)
        print('PASS canonical taxonomy HTTP',driver,'real routes, category/topic membership, isolated trusted policy, draft/pin boundary and fail closed')
if __name__=='__main__':
    for driver in ('json','sqlite'):run(driver)
