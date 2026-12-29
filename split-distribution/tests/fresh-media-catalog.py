#!/usr/bin/env python3
"""Explicit fresh CLI catalog creation never replaces lost or existing catalogs."""
from pathlib import Path
import contextlib,hashlib,json,os,sqlite3,subprocess,tempfile
ROOT=Path(__file__).resolve().parents[1]
def run(root,args,ok=True):
    env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root)}
    r=subprocess.run(['php',str(ROOT/'core/bin'/args[0]),*args[1:]],env=env,capture_output=True,timeout=30)
    assert (r.returncode==0)==ok,(args[0],r.returncode,r.stdout.decode(errors='replace')[:200],r.stderr.decode(errors='replace')[:200])
def fixture(home,name,fmt='hybrid-cms-media-catalog'):
    root=home/name
    for p in ['public','core','private/config','private/state','content-data/site-config']:
        (root/p).mkdir(parents=True)
    (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_key':name,
        'site_id':name,'site_name':'Synthetic Website','language':'de','media_catalog_format':fmt}))
    run(root,['initialize-split-databases.php',str(root)])
    return root
def digest_file(p):return hashlib.sha256(p.read_bytes()).hexdigest()
def recorded(root):
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:
        return db.execute('select count(*) from cms_instance').fetchone()[0]
def catalog(root):return root/'content-data/content/cms/media-catalog.json'
with tempfile.TemporaryDirectory(prefix='fresh-cli-media-') as name:
    home=Path(name)
    root=fixture(home,'fresh','synthetic-media-format')
    run(root,['initialize-site.php','--fresh-media-catalog'])
    assert recorded(root)==1
    manifest=catalog(root)
    assert json.loads(manifest.read_text())=={'format':'synthetic-media-format','schema_version':1,'site_key':'fresh','assets':[]}
    if os.name!='nt':assert manifest.stat().st_mode&0o077==0
    before=manifest.read_bytes()
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    assert manifest.read_bytes()==before
    run(root,['initialize-site.php'])
    assert manifest.read_bytes()==before
    # A missing catalog in the registered installation is never silently replaced.
    manifest.unlink()
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    run(root,['initialize-site.php'])
    assert not manifest.exists()
    # Existing unregistered content and other tenant records are not fresh.
    root=fixture(home,'data')
    with contextlib.closing(sqlite3.connect(root/'private/state/content.sqlite')) as db:
        db.execute("INSERT INTO content_items(site_id,content_id,created_at) VALUES('foreign','synthetic-id','2026-01-01')");db.commit()
    db_file=root/'private/state/content.sqlite';before=digest_file(db_file)
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    assert not catalog(root).exists() and recorded(root)==0 and digest_file(db_file)==before
    root=fixture(home,'old-file')
    file=root/'content-data/content/cms/native/fixture.jpg';file.parent.mkdir(parents=True);file.write_bytes(b'synthetic legacy fixture')
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    assert file.read_bytes()==b'synthetic legacy fixture' and not catalog(root).exists() and recorded(root)==0
    root=fixture(home,'old-catalog')
    manifest=catalog(root);manifest.parent.mkdir(parents=True);manifest.write_bytes(b'old catalog, not replaceable')
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    assert manifest.read_bytes()==b'old catalog, not replaceable' and recorded(root)==0
    root=fixture(home,'existing-config')
    (root/'content-data/site-config/theme-settings.json').write_bytes(b'existing config')
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    assert recorded(root)==0 and not catalog(root).exists()
    root=fixture(home,'invalid-option')
    run(root,['initialize-site.php','--fresh-media-catalog','--extra'],False)
    assert recorded(root)==0 and not catalog(root).exists()
    # A failed initial registration cannot remove or replace foreign state;
    # only the known new catalog may disappear when rollback is proven.
    root=fixture(home,'failed-registration')
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:
        db.execute("CREATE TRIGGER fixture_abort BEFORE INSERT ON cms_instance BEGIN SELECT RAISE(ABORT,'fixture failure'); END");db.commit()
    run(root,['initialize-site.php','--fresh-media-catalog'],False)
    assert recorded(root)==0 and not (root/'content-data/content').exists()
    with contextlib.closing(sqlite3.connect(root/'private/state/cms.sqlite')) as db:
        db.execute('DROP TRIGGER fixture_abort');db.commit()
    run(root,['initialize-site.php','--fresh-media-catalog'])
    assert recorded(root)==1 and catalog(root).is_file()
    root=fixture(home,'legacy-default')
    run(root,['initialize-site.php'])
    assert recorded(root)==1 and not catalog(root).exists()
print('Explicit fresh CLI creates bound catalog; default/registered/foreign-content/legacy-files/config/bad options are not overwritten or repaired.')
