#!/usr/bin/env python3
"""Verify the actual neutral committed installer package and separate owner-only key."""
from pathlib import Path
import hashlib,json,os,re,subprocess,tempfile,time
ROOT=Path(__file__).resolve().parents[1]
SCRIPT=ROOT/'tools/build-split-distribution.py'

def run(*args,ok=True):
    p=subprocess.run(['python3',str(SCRIPT),*map(str,args)],capture_output=True,timeout=120)
    assert (p.returncode==0)==ok,(p.returncode,p.stderr.decode(errors='replace')[:400])
    return p

with tempfile.TemporaryDirectory(prefix='web-setup-package-') as name:
    root=Path(name)
    package=root/'site'; key=root/'owner-key.txt'
    common=['--web-setup-host','new.example.test','--web-setup-site-id','new-site','--web-setup-key-file']
    p=run(package,*common,key)
    raw=key.read_text().strip()
    assert re.fullmatch('[a-f0-9]{64}',raw)
    assert raw.encode() not in p.stdout+p.stderr
    grant=json.loads((package/'private/config/web-setup.json').read_text())
    assert grant['host']=='new.example.test' and grant['site_id']=='new-site'
    assert grant['token_sha256']==hashlib.sha256(raw.encode()).hexdigest()
    assert grant['expires_at']-grant['issued_at']==7200 and grant['issued_at']<=time.time()
    assert set(grant)=={'schema','host','site_id','provision_id','token_sha256','issued_at','expires_at'}
    if os.name!='nt':
        assert key.stat().st_mode&0o077==0
        assert (package/'private/config/web-setup.json').stat().st_mode&0o077==0
    assert not (package/'content-data/site-config/site.json').exists()
    assert not (package/'private/state/cms.sqlite').exists()
    assert (package/'public/setup.php').is_file()
    assert not any(raw.encode() in p.read_bytes() for p in package.rglob('*') if p.is_file())
    manifest=json.loads((package/'split-program-manifest.json').read_text())
    assert 'web-setup.json' not in json.dumps(manifest)
    # Reject overwrites, partial options, invalid host, package-inside key, demo mixing.
    run(root/'other',*common,key,ok=False)
    assert key.read_text().strip()==raw and not (root/'other').exists()
    run(root/'missing','--web-setup-host','new.example.test',ok=False)
    run(root/'inside',*common,root/'inside/key.txt',ok=False)
    run(root/'demo',*common,root/'demo-owner.txt','--demo',ok=False)
    run(root/'badhost','--web-setup-host','new.example.test/path','--web-setup-site-id','new-site',
        '--web-setup-key-file',root/'bad-owner.txt',ok=False)
    assert not (root/'bad-owner.txt').exists()
    # Normal package still has no grant or key (its setup route defaults to unavailable).
    run(root/'plain')
    assert not (root/'plain/private/config/web-setup.json').exists()
print('Web setup package: exact host/site, separate private owner-only key, hash-only grant, no initial site/DB, no secret in package/output/manifests, rejected unsafe parameters; ordinary ungranted package preserved.')
