#!/usr/bin/env python3
"""Real offline backup/update/rollback against synthetic Git and host fixtures."""
from pathlib import Path
import contextlib
import importlib.util
import json
import os
import sqlite3
import subprocess
import tempfile
from unittest.mock import patch

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location("autoupdate",ROOT/"tools/split-core-autoupdate.py")
auto=importlib.util.module_from_spec(spec);spec.loader.exec_module(auto)
u=auto.update
def write(p,b):
    p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b)
def git(repo,*args):
    return subprocess.check_output(["git","-C",str(repo),"-c","core.autocrlf=false","-c","user.name=Update Test","-c","user.email=test@example.invalid",*args]).decode().strip()
def commit(repo,msg):
    git(repo,"add",".");git(repo,"commit","-m",msg);return git(repo,"rev-parse","HEAD")
def refuse(fn):
    try: fn()
    except (ValueError,OSError,subprocess.SubprocessError):return
    raise AssertionError("Operation unexpectedly accepted")
HOOK = b"""import json,sys,pathlib,subprocess
action,label,root,commit=sys.argv[1:]
root=pathlib.Path(root)
owner=pathlib.Path(__file__).parent
state=owner/'gate'
mode=state.read_text() if state.exists() else 'open'
with (owner/'calls').open('a') as f:f.write(action+' '+commit+'\\n')
fail=owner/'fail'
if fail.exists() and fail.read_text()==action+' '+commit:sys.exit(1)
if action=='stop':state.write_text('stopped')
elif action=='stopped':
    if mode!='stopped':sys.exit(1)
elif action=='start':
    if mode!='stopped':sys.exit(1)
    state.write_text('restricted')
elif action=='healthy':
    if mode!='restricted':sys.exit(1)
    if json.loads((root/'release-manifest.json').read_text())['coreSourceCommit']!=commit:sys.exit(1)
    if subprocess.check_output(['php',str(root/'public/index.php')]).decode().strip() not in ('old','new'):sys.exit(1)
elif action=='open':
    if mode!='restricted':sys.exit(1)
    state.write_text('open')
elif action!='protected-storage':sys.exit(1)
print(json.dumps({'ok':True,'site':label,'action':action,'commit':commit}))
"""
with tempfile.TemporaryDirectory(prefix="auto-core-test-") as temp:
    tmp=Path(temp).resolve();repo=tmp/"repo";repo.mkdir();git(repo,"init","-q")
    synthetic={"core/app/split-runtime.php":b"<?php // old\n","core/database/schema/content-v5.sql":b"-- schema\n",
               "split-distribution/public/index.php":b"<?php echo 'old';\n","split-distribution/public/admin.php":b"<?php // admin\n","split-distribution/public/.htaccess":b"# htaccess\n"}
    for x in ("core/bin/create-instance-backup.php","core/bin/verify-instance-backup.php","core/app/split-backup-paths.php","core/app/split-backup-compare.php"):
        synthetic[x]=(ROOT/x).read_bytes()
    for x,b in synthetic.items():write(repo/x,b)
    old=commit(repo,"Old program")
    write(repo/"split-distribution/public/index.php",b"<?php echo 'new';\n")
    new=commit(repo,"New program")
    entries=u.entry_info(repo,u.upstream_tree(repo,new,include_tools=True))
    approval={"commit":new,"manifest_sha256":u.digest(u.program_document_bytes(new,entries))}
    def fixture(label,mode="apply"):
        site=tmp/("site-"+label);site.mkdir()
        for x,b in synthetic.items():write(site/x.removeprefix("split-distribution/"),b)
        write(site/u.MANIFEST,json.dumps({"coreVersion":None,"coreSourceRepository":u.SOURCE,"coreSourceCommit":old,"contentDataVersion":"keep-content","schemaVersion":5}).encode())
        write(site/"content-data/site-config/theme.json",b'{"theme":"own"}')
        write(site/"private/config/secret.txt",b"synthetic-credential")
        write(site/"content-data/media/photo.jpg",b"original photobytes")
        for db,v in (("cms.sqlite",1),("content.sqlite",5)):
            path=site/"private/state"/db;path.parent.mkdir(parents=True,exist_ok=True)
            with contextlib.closing(sqlite3.connect(path)) as con:
                con.execute(f"PRAGMA user_version={v}");con.execute("CREATE TABLE fixture(id INTEGER)");con.execute("INSERT INTO fixture VALUES(23)");con.commit()
        protected={x:u.digest((site/x).read_bytes()) for x in ("content-data/site-config/theme.json","private/config/secret.txt","content-data/media/photo.jpg","private/state/cms.sqlite","private/state/content.sqlite")}
        operator=tmp/("operator-"+label);operator.mkdir(mode=0o700)
        script=operator/"host.py";script.write_bytes(HOOK)
        config=operator/"site.json"
        data={"schema":1,"site":label,"root":str(site),"mode":mode,"approved":approval if mode!="check" else None,"hook":{"file":script.name,"sha256":u.digest(HOOK)} if mode=="apply" else None,"encrypted_private_storage":mode=="apply"}
        config.write_text(json.dumps(data),encoding="utf-8")
        if os.name!="nt": script.chmod(0o600);config.chmod(0o600)
        assert auto.config(config)==(operator,site,data)
        return operator,site,data,protected
    def verify(site,protected,commit):
        assert u.read_pin(site)[1]["coreSourceCommit"]==commit
        assert u.read_pin(site)[1]["contentDataVersion"]=="keep-content"
        for x,h in protected.items():assert u.digest((site/x).read_bytes())==h
    def run(op,site,data):return auto.run_release(op,site,data,repo,new)
    # Default check/stage cannot run lifecycle hooks or touch site.
    op,s,d,p=fixture("check","check")
    assert run(op,s,d)["status"]=="update-available" and not (op/"calls").exists()
    verify(s,p,old)
    op,s,d,p=fixture("stage","stage")
    assert run(op,s,d)["status"]=="staged" and not (op/"calls").exists()
    verify(s,p,old)
    # Even a recomputed staged fingerprint must not bypass the independent
    # manifest/plan check; simulate a rewritten private staging directory.
    runpath=op/"runs"/("stage-"+new);bundle=runpath/"bundle"
    altered=json.loads((bundle/"plan.json").read_bytes())
    rogue=b"<?php echo 'unverified';"
    write(bundle/"after/public/index.php",rogue)
    altered["after"]["public/index.php"]=u.info(rogue)
    altered.pop("fingerprint")
    altered["fingerprint"]=u.digest(u.canonical(altered))
    write(bundle/"plan.json",u.canonical(altered)+b"\n")
    refuse(lambda:run(op,s,d));verify(s,p,old)
    assert not (op/"calls").exists()
    # Approval is separate from network/source integrity.
    op,s,d,p=fixture("bad-hash")
    d["approved"]={**approval,"manifest_sha256":"0"*64}
    refuse(lambda:run(op,s,d));assert not (op/"calls").exists();verify(s,p,old)
    # Real byte-verified full backup, real Git/PHP file update, controlled restart.
    op,s,d,p=fixture("success")
    outcome=run(op,s,d);assert outcome["status"]=="applied",outcome
    verify(s,p,new);assert (op/"gate").read_text()=="open"
    assert (op/"calls").read_text().splitlines()==[a+" "+c for a,c in [("protected-storage",old),("stop",old),("stopped",old),("stopped",old),("start",new),("healthy",new),("open",new)]]
    backup=op/"runs"/("success-"+new)/"backup";verify(backup,p,old)
    assert (backup/"public/index.php").read_bytes()==synthetic["split-distribution/public/index.php"]
    prior=(op/"calls").read_text();assert run(op,s,d)["status"]=="applied" and (op/"calls").read_text()==prior
    # Failed new application health restores old program, NOT content data.
    op,s,d,p=fixture("bad-health")
    (op/"fail").write_text("healthy "+new)
    outcome=run(op,s,d);assert outcome["status"]=="rolled-back",outcome
    verify(s,p,old);assert (op/"gate").read_text()=="open"
    assert (op/"runs"/("bad-health-"+new)/"backup").is_dir()
    prior=(op/"calls").read_text();assert run(op,s,d)["status"]=="rolled-back" and (op/"calls").read_text()==prior
    # Stop/protected storage failure means no live program writes.
    op,s,d,p=fixture("storage")
    (op/"fail").write_text("protected-storage "+old)
    assert run(op,s,d)["status"]=="blocked";verify(s,p,old)
    assert not (op/"gate").exists()
    op,s,d,p=fixture("stop")
    (op/"fail").write_text("stop "+old)
    assert run(op,s,d)["status"]=="rollback-required";verify(s,p,old)
    assert not (op/"gate").exists()
    # Full backup failure stops before activation and safely restores service.
    op,s,d,p=fixture("bad-backup")
    with patch.object(auto,"backup",side_effect=OSError("test backup failure")):
        outcome=run(op,s,d);assert outcome["status"]=="rolled-back",outcome
    verify(s,p,old);assert (op/"gate").read_text()=="open"
    # Interrupted activation with one already-swapped file is recovered
    # without fetching any upstream objects on the next invocation.
    op,s,d,p=fixture("interrupted")
    runpath=op/"runs"/("interrupted-"+new);runpath.mkdir(parents=True,mode=0o700)
    if os.name!="nt": (op/"runs").chmod(0o700)
    plan=u.write_bundle(s,repo,new,runpath/"bundle")
    auto.journal(runpath,{"site":"interrupted","root":str(s),"target":new,"before":old,"fingerprint":plan["fingerprint"],"hook_sha256":u.digest(HOOK),"phase":"activating"})
    u.atomic_write(runpath/"bundle"/"activation.json",u.canonical({"fingerprint":plan["fingerprint"],"state":"applying"}))
    write(s/"public/index.php",b"<?php echo 'new';\n")
    (op/"gate").write_text("stopped")
    with patch.object(auto.update,"fetch_public",side_effect=AssertionError("recovery must not require network")),patch("sys.argv",["autoupdate",str(op/"site.json")]):
        assert auto.main()==2
    verify(s,p,old);assert (op/"gate").read_text()=="open"
    assert json.loads((op/"status.json").read_text())["status"]=="rolled-back"
    # Local unexpected files/bytes, mutated hook and overlapping directories fail.
    op,s,d,p=fixture("changed-hook")
    (op/"host.py").write_bytes(HOOK+b"\n# tampered")
    refuse(lambda:auto.config(op/"site.json"))
    op,s,d,p=fixture("local-divergence")
    write(s/"public/index.php",b"<?php echo 'local';")
    refuse(lambda:run(op,s,d));assert not (op/"calls").exists()
    # Automated success and rollback must verify independent site application
    # files exactly, not only the neutral core after reopening.
    for suffix in ('owned-success','owned-rollback'):
        op,s,d,p=fixture(suffix)
        asset='public/projekte/example/asset.js'; wrapper='public/example.php'; legacy='public/2025/01/01/example/index.php'
        for path in (asset,wrapper,legacy): write(s/path,b'/* synthetic application bytes */')
        write(s/u.SITE_CONFIG,b'{"site_id":"owned-site"}')
        write(s/u.APPLICATION_REGISTRY,u.canonical({'schema_version':1,'site_id':'owned-site','applications':[{'kind':'adapter','route':'/example.php','sha256':u.digest((s/wrapper).read_bytes())}]}))
        write(s/u.PROJECT_REGISTRY,u.canonical({'schema_version':1,'site_id':'owned-site','projects':[{'id':'example','source_type':'git'}]}))
        write(s/u.SITE_PROGRAM,u.canonical({'schema':1,'site_id':'owned-site','files':[{'path':path,'kind':kind,'sha256':u.digest((s/path).read_bytes())} for path,kind in ((asset,'application-asset'),(wrapper,'application-entry'),(legacy,'legacy-entry'))]}))
        for path in (u.APPLICATION_REGISTRY,u.PROJECT_REGISTRY,u.SITE_PROGRAM): (s/path).chmod(0o600)
        p.update({path:u.digest((s/path).read_bytes()) for path in (asset,wrapper,legacy,u.SITE_CONFIG,u.APPLICATION_REGISTRY,u.PROJECT_REGISTRY,u.SITE_PROGRAM)})
        if suffix.endswith('rollback'): (op/'fail').write_text('healthy '+new)
        outcome=run(op,s,d); assert outcome['status']==('rolled-back' if suffix.endswith('rollback') else 'applied'),outcome
        verify(s,p,old if suffix.endswith('rollback') else new); assert (op/'gate').read_text()=='open'
        backup=op/'runs'/(suffix+'-'+new)/'backup';verify(backup,p,old)
print("Automatic Core update: read-only modes, independently pinned release/hook, real full backup + verify, controlled restricted startup/health, success, rollback, recovery without network, no private data changes and fail-closed gates passed.")
