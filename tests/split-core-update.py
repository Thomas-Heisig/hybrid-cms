#!/usr/bin/env python3
"""Synthetic, offline Split-Core update and rollback tests; never use a real site."""
from pathlib import Path
import hashlib
import importlib.util
import json
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("split_update", ROOT / "tools/split-core-update.py")
update = importlib.util.module_from_spec(spec); spec.loader.exec_module(update)


def write(path, data):
    path.parent.mkdir(parents=True, exist_ok=True); path.write_bytes(data)


def git(repo, *args):
    return subprocess.check_output(["git", "-C", str(repo), "-c", "core.autocrlf=false", "-c", "user.name=Update Test", "-c", "user.email=test@example.invalid", *args]).decode().strip()


def commit(repo, message):
    git(repo, "add", "."); git(repo, "commit", "-m", message); return git(repo, "rev-parse", "HEAD")


def refused(fn, label):
    try: fn()
    except (ValueError, OSError, subprocess.SubprocessError): return
    raise AssertionError(label)


with tempfile.TemporaryDirectory(prefix="split-core-update-test-") as temp:
    tmp = Path(temp).resolve()
    repo = tmp / "source"; repo.mkdir(); git(repo, "init", "-q")
    files = {
        "core/app/split-runtime.php": b"<?php\n// previous core\n",
        "core/app/old.php": b"<?php\n// obsolete\n",
        "core/database/schema/content-v5.sql": b"-- fixture schema\n",
        "core/themes/fixture/manifest.json": b'{"id":"fixture","schema":2,"config_schema":{"accent":{"type":"color","default":"#112233","label":"Accent"}}}',
        "split-distribution/public/index.php": b"<?php\n// previous public\n",
        "split-distribution/public/admin.php": b"<?php\n// admin\n",
        "split-distribution/public/.htaccess": b"# document root\n",
        "split-distribution/tools/start-local.ps1": b"# old neutral tool\n",
    }
    for path, data in files.items(): write(repo / path, data)
    old = commit(repo, "Initial neutral core")
    site = tmp / "site"; site.mkdir()
    for path, data in files.items(): write(site / path.removeprefix("split-distribution/"), data)
    pin = {"coreVersion": None, "coreSourceRepository": update.SOURCE, "coreSourceCommit": old, "contentDataVersion": "site-content-test", "schemaVersion": 5}
    write(site / update.MANIFEST, json.dumps(pin).encode())
    write(site / "public/assets/site-photo.png", b"own artwork")
    write(site / update.ADAPTERS, json.dumps({"schema":1,"adapters":[{"path":"public/assets/site-photo.png","kind":"site-artwork","reason":"Project photo kept separately"}]}).encode())
    write(site / "content-data/site-config/theme-settings.json", b'{"site-style":"independent"}')
    write(site / "private/config/secret.txt", b"synthetic-private-not-real")
    write(site / "tools/project-only.py", b"# independently owned project tool")
    state = site / "private/state"; state.mkdir(parents=True)
    for path, version in ((state / "cms.sqlite", 1), (state / "content.sqlite", 5)):
        db = sqlite3.connect(path); db.execute(f"PRAGMA user_version={version}"); db.execute("CREATE TABLE fixture (id INTEGER)"); db.commit(); db.close()
    protected = {p: hashlib.sha256((site/p).read_bytes()).hexdigest() for p in (update.ADAPTERS,"content-data/site-config/theme-settings.json","public/assets/site-photo.png","private/config/secret.txt","private/state/cms.sqlite","private/state/content.sqlite","tools/start-local.ps1","tools/project-only.py")}
    assert update.plans(site, repo, old)[0]["changes"] == []
    write(repo / "core/app/split-runtime.php", b"<?php\n// successor\n"); (repo / "core/app/old.php").unlink()
    write(repo / "core/app/new.php", b"<?php\n// added\n")
    write(repo / "split-distribution/tools/start-local.ps1", b"# new neutral tool\n")
    write(repo / "split-distribution/tools/scheduled-instance-backup.ps1", b"# new backup tool\n")
    new = commit(repo, "Reviewed new neutral core")
    bundle = tmp / "bundle"
    plan = update.write_bundle(site, repo, new, bundle)
    assert update.verify_staged(site, bundle, plan["fingerprint"]) == plan
    write(bundle / "after/private/extra.txt", b"extra file must block verification")
    refused(lambda: update.verify_staged(site, bundle, plan["fingerprint"]), "Unexpected staged file admitted")
    (bundle / "after/private/extra.txt").unlink()
    (bundle / "after/private").rmdir()
    # Inject a failure during staging (not activation): the destination must
    # not exist, and the private temporary sibling must be cleaned up.
    original_verify = update.verify_bundle
    def fail_stage(*args):
        raise ValueError("synthetic staged validation failure")
    update.verify_bundle = fail_stage
    try:
        refused(lambda: update.write_bundle(site, repo, new, tmp / "aborted-bundle"), "Failed stage was published")
    finally:
        update.verify_bundle = original_verify
    assert not (tmp / "aborted-bundle").exists() and not list(tmp.glob(".core-stage-*"))
    assert set(plan["changes"]) == {"core/app/split-runtime.php", "core/app/old.php", "core/app/new.php", update.MANIFEST}
    assert (site / "core/app/old.php").exists() and not (site / "core/app/new.php").exists()
    for p, sha in protected.items(): assert hashlib.sha256((site/p).read_bytes()).hexdigest() == sha
    refused(lambda: update.activate(site, bundle, "0" * 64), "Wrong confirmation accepted")
    write(site / "core/app/split-runtime.php", b"<?php // local modification")
    refused(lambda: update.activate(site, bundle, plan["fingerprint"]), "Local modification overwritten")
    refused(lambda: update.verify_staged(site, bundle, plan["fingerprint"]), "Diverging site verified for stage")
    write(site / "core/app/split-runtime.php", files["core/app/split-runtime.php"])
    after_file = bundle / "after/core/app/new.php"; before = after_file.read_bytes(); write(after_file, b"<?php // tampered")
    refused(lambda: update.activate(site, bundle, plan["fingerprint"]), "Tampered staging accepted")
    refused(lambda: update.verify_staged(site, bundle, plan["fingerprint"]), "Tampered staged bundle verified")
    write(after_file, before)
    assert update.activate(site, bundle, plan["fingerprint"]) == "applied"
    assert json.loads((site / update.MANIFEST).read_bytes())["coreSourceCommit"] == new
    assert json.loads((site / update.MANIFEST).read_bytes())["contentDataVersion"] == "site-content-test"
    assert (site / "core/app/new.php").exists() and not (site / "core/app/old.php").exists()
    for p, sha in protected.items(): assert hashlib.sha256((site/p).read_bytes()).hexdigest() == sha
    refused(lambda: update.activate(site, bundle, plan["fingerprint"]), "Double activation")
    assert update.activate(site, bundle, plan["fingerprint"], rollback=True) == "rolled-back"
    assert json.loads((site / update.MANIFEST).read_bytes())["coreSourceCommit"] == old
    assert (site / "core/app/old.php").exists() and not (site / "core/app/new.php").exists()
    for p, sha in protected.items(): assert hashlib.sha256((site/p).read_bytes()).hexdigest() == sha
    # Simulate interruption, with one changed file already written and journal present.
    partial = tmp / "partial"; second = update.write_bundle(site, repo, new, partial)
    update.atomic_write(partial / "activation.json", update.canonical({"fingerprint":second["fingerprint"],"state":"applying"}))
    write(site / "core/app/new.php", b"<?php\n// added\n")
    assert update.activate(site, partial, second["fingerprint"], rollback=True) == "rolled-back"
    assert not (site / "core/app/new.php").exists()
    # Inject a failure after writing one staged file; automatic recovery must restore the exact old pin.
    fault = tmp / "fault"; third = update.write_bundle(site, repo, new, fault)
    original_write = update.write_side
    def fail_once(site_arg, bundle_arg, plan_arg, side):
        if side == "after":
            write(site_arg / "core/app/new.php", b"<?php\n// added\n")
            raise OSError("synthetic write failure")
        return original_write(site_arg,bundle_arg,plan_arg,side)
    update.write_side = fail_once
    try: refused(lambda: update.activate(site, fault, third["fingerprint"]), "Injected failure ignored")
    finally: update.write_side = original_write
    assert json.loads((fault / "activation.json").read_bytes())["state"] == "rolled-back"
    assert json.loads((site / update.MANIFEST).read_bytes())["coreSourceCommit"] == old
    assert not (site / "core/app/new.php").exists()
    for p, sha in protected.items(): assert hashlib.sha256((site/p).read_bytes()).hexdigest() == sha
    # Schema changes are a separate operation and must fail closed.
    write(repo / "core/database/schema/content-v5.sql", b"-- changed schema\n")
    migrated = commit(repo, "Schema change")
    refused(lambda: update.plans(site, repo, migrated), "Schema migration allowed")
    # Changed theme defaults would silently alter a site without explicit overrides.
    write(repo / "core/database/schema/content-v5.sql", files["core/database/schema/content-v5.sql"])
    write(repo / "core/themes/fixture/manifest.json", b'{"id":"fixture","schema":2,"config_schema":{"accent":{"type":"color","default":"#000000","label":"Accent"}}}')
    altered_theme = commit(repo, "Altered theme default")
    refused(lambda: update.plans(site, repo, altered_theme), "Theme default silently changed")
    write(repo / "core/themes/fixture/manifest.json", files["core/themes/fixture/manifest.json"])
    # Unknown extra program entries must not be silently retained/deleted.
    write(site / "core/app/local-only.php", b"<?php // local plugin")
    refused(lambda: update.plans(site, repo, new), "Unclassified program file accepted")
    (site / "core/app/local-only.php").unlink()
    # Collision with approved site artwork must not be overwritten. Use an allowed core artwork path.
    write(repo / "core/database/schema/content-v5.sql", files["core/database/schema/content-v5.sql"])
    write(repo / "split-distribution/public/assets/theme-fixture-preview.png", b"new core artwork")
    collision = commit(repo, "Neutral artwork now conflicts")
    write(site / "public/assets/theme-fixture-preview.png", b"project artwork")
    write(site / update.ADAPTERS, json.dumps({"schema":1,"adapters":[
        {"path":"public/assets/site-photo.png","kind":"site-artwork","reason":"Project photo kept separately"},
        {"path":"public/assets/theme-fixture-preview.png","kind":"site-artwork","reason":"Approved distinct project artwork"}]}).encode())
    refused(lambda: update.plans(site, repo, collision), "Adapter collision accepted")
    # A full, manifest-bearing distribution updates BOTH exact manifests and ONLY neutral tools.
    full = tmp / "manifest-site"; full.mkdir()
    for path, data in files.items(): write(full / path.removeprefix("split-distribution/"), data)
    write(full / update.MANIFEST, json.dumps(pin).encode())
    old_tree_full = update.upstream_tree(repo, old, include_tools=True)
    old_info_full = update.entry_info(repo, old_tree_full)
    old_program_bytes = update.program_document_bytes(old, old_info_full)
    write(full / update.PROGRAM_MANIFEST, old_program_bytes)
    write(full / "tools/project-only.py", b"# independent project tool, never update")
    write(full / "content-data/site-config/theme-settings.json", b'{"site-style":"independent"}')
    for name in ("cms.sqlite", "content.sqlite"):
        write(full / "private/state" / name, (site / "private/state" / name).read_bytes())
    full_protected = {p: hashlib.sha256((full/p).read_bytes()).hexdigest() for p in ("tools/project-only.py", "content-data/site-config/theme-settings.json", "private/state/cms.sqlite", "private/state/content.sqlite")}
    assert update.plans(full,repo,old)[0]["changes"] == []
    full_bundle=tmp/"full-bundle"; full_plan=update.write_bundle(full,repo,new,full_bundle)
    assert set(full_plan["changes"]) == {"core/app/split-runtime.php","core/app/old.php","core/app/new.php","tools/start-local.ps1","tools/scheduled-instance-backup.ps1",update.MANIFEST,update.PROGRAM_MANIFEST}
    assert update.activate(full,full_bundle,full_plan["fingerprint"])=="applied"
    new_program_bytes=update.program_document_bytes(new,update.entry_info(repo,update.upstream_tree(repo,new,include_tools=True)))
    assert (full/update.PROGRAM_MANIFEST).read_bytes()==new_program_bytes and (full/"tools/start-local.ps1").read_bytes()==b"# new neutral tool\n" and (full/"tools/scheduled-instance-backup.ps1").exists()
    for p, sha in full_protected.items(): assert hashlib.sha256((full/p).read_bytes()).hexdigest()==sha
    assert update.activate(full,full_bundle,full_plan["fingerprint"],rollback=True)=="rolled-back" and (full/update.PROGRAM_MANIFEST).read_bytes()==old_program_bytes and not (full/"tools/scheduled-instance-backup.ps1").exists()
    # Previous updater changed only core/public and release manifest; its stale exact program manifest can be recovered.
    write(full/"core/app/split-runtime.php",b"<?php\n// successor\n");(full/"core/app/old.php").unlink();write(full/"core/app/new.php",b"<?php\n// added\n")
    write(full/update.MANIFEST,json.dumps({**pin,"coreSourceCommit":new}).encode());stale=tmp/"stale-bundle";stale_plan=update.write_bundle(full,repo,new,stale)
    assert set(stale_plan["changes"])=={"tools/start-local.ps1","tools/scheduled-instance-backup.ps1",update.PROGRAM_MANIFEST}
    assert update.activate(full,stale,stale_plan["fingerprint"])=="applied" and (full/update.PROGRAM_MANIFEST).read_bytes()==new_program_bytes
    assert update.activate(full,stale,stale_plan["fingerprint"],rollback=True)=="rolled-back" and (full/update.PROGRAM_MANIFEST).read_bytes()==old_program_bytes
    bad=json.loads(old_program_bytes);bad["files"]["tools/start-local.ps1"]["sha256"]="0"*64;write(full/update.PROGRAM_MANIFEST,json.dumps(bad).encode())
    refused(lambda:update.plans(full,repo,new),"Tampered distribution manifest accepted");write(full/update.PROGRAM_MANIFEST,old_program_bytes)
    write(full/"tools/start-local.ps1",b"# unknown local replacement");refused(lambda:update.plans(full,repo,new),"Unknown neutral tool overwritten")
    write(full/"tools/start-local.ps1",files["split-distribution/tools/start-local.ps1"])
    for p, sha in full_protected.items(): assert hashlib.sha256((full/p).read_bytes()).hexdigest()==sha
    print("Split-Core update: fixed pin/plan, staging, local divergence, hash tampering, exact program apply, rollback including interrupted state, site data unchanged, schema/design/adapter gates, exact program manifest and neutral tools including stale recovery passed.")
