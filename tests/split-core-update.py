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


    # A neutral release introduced a new Theme directory. Old runtime catalogs
    # require every directory to contain a complete package, not just a set of
    # correct file hashes. Rehearse exact directory closure both ways.
    dir_repo = tmp / "directory-source"; dir_repo.mkdir(); git(dir_repo, "init", "-q")
    dir_site = tmp / "directory-site"; dir_site.mkdir()
    dir_files = dict(files)
    dir_files["core/app/old-branch/nested/old.php"] = b"<?php // old nested package"
    for path, data in dir_files.items():
        write(dir_repo / path, data)
        write(dir_site / path.removeprefix("split-distribution/"), data)
    dir_old = commit(dir_repo, "Pinned old package")
    write(dir_site / update.MANIFEST, json.dumps({**pin, "coreSourceCommit": dir_old}).encode())
    write(dir_site / "public/assets/site-photo.png", b"site-owned adapter")
    write(dir_site / update.ADAPTERS, json.dumps({"schema":1,"adapters":[
        {"path":"public/assets/site-photo.png","kind":"site-artwork","reason":"Site-owned artwork stays in shared parent"}]}).encode())
    write(dir_site / "content-data/site-config/theme-settings.json", b'{"theme":"fixture"}')
    write(dir_site / "private/config/fixture.txt", b"synthetic config unchanged")
    for name in ("cms.sqlite", "content.sqlite"):
        write(dir_site / "private/state" / name, (site / "private/state" / name).read_bytes())
    # Directory without any managed path: not a candidate for cleanup.
    (dir_site / "core/app/unmanaged-empty").mkdir()
    dir_protected = {p: hashlib.sha256((dir_site/p).read_bytes()).hexdigest()
                     for p in (update.ADAPTERS,"public/assets/site-photo.png","content-data/site-config/theme-settings.json",
                               "private/config/fixture.txt","private/state/cms.sqlite","private/state/content.sqlite")}
    new_paths = {
        "core/themes/theme-builder/manifest.json": b'{"id":"theme-builder","schema":2,"config_schema":{}}',
        "core/themes/theme-builder/theme.css": b"/* synthetic theme */",
        "core/themes/theme-builder/release.json": b'{"version":"1.0.0"}',
        "core/app/new-branch/deep/new.php": b"<?php // added nested package",
        "split-distribution/public/assets/theme-fixture-preview.png": b"new neutral artwork",
    }
    for path, data in new_paths.items(): write(dir_repo / path, data)
    (dir_repo / "core/app/old-branch/nested/old.php").unlink()
    dir_new = commit(dir_repo, "New Theme and nested program package")
    dir_bundle = tmp / "directory-bundle"
    dplan = update.write_bundle(dir_site, dir_repo, dir_new, dir_bundle)
    theme_dir = dir_site / "core/themes/theme-builder"
    shared_dir = dir_site / "public/assets"
    assert update.activate(dir_site,dir_bundle,dplan["fingerprint"])=="applied"
    assert theme_dir.is_dir() and not (dir_site/"core/app/old-branch").exists()
    assert (dir_site/"core/app/new-branch/deep/new.php").is_file()
    # Do not silently erase unknown nonempty content while rolling back.
    write(theme_dir / "unmanaged.txt", b"unclassified file")
    refused(lambda: update.activate(dir_site,dir_bundle,dplan["fingerprint"],rollback=True),"Unknown program file was removed")
    assert (theme_dir/"unmanaged.txt").read_bytes()==b"unclassified file"
    assert (theme_dir/"manifest.json").is_file()
    (theme_dir/"unmanaged.txt").unlink()
    # A nonempty obsolete directory may contain only an untracked empty
    # child. Never recurse into it; fail closed before writing the old pin.
    unknown_dir = theme_dir / "unmanaged-empty-child"; unknown_dir.mkdir()
    refused(lambda: update.activate(dir_site,dir_bundle,dplan["fingerprint"],rollback=True),"Nonempty obsolete directory silently accepted")
    assert unknown_dir.is_dir() and json.loads((dir_site/update.MANIFEST).read_bytes())["coreSourceCommit"]==dir_new
    unknown_dir.rmdir()
    # Resume a partial rollback: file removals happened but final empty dir
    # did not. Cleanup does not rely on the removed file still being present.
    assert update.activate(dir_site,dir_bundle,dplan["fingerprint"],rollback=True)=="rolled-back"
    assert not theme_dir.exists() and not (dir_site/"core/app/new-branch").exists()
    assert (dir_site/"core/app/old-branch/nested/old.php").is_file()
    assert shared_dir.is_dir() and (dir_site/"core/app/unmanaged-empty").is_dir()
    assert (dir_site/"core/themes/fixture").is_dir()
    for path, sha in dir_protected.items(): assert hashlib.sha256((dir_site/path).read_bytes()).hexdigest()==sha
    assert update.plans(dir_site,dir_repo,dir_old)[0]["changes"]==[]
    interrupted_bundle = tmp/"directory-interrupted"; interrupted = update.write_bundle(dir_site,dir_repo,dir_new,interrupted_bundle)
    update.atomic_write(interrupted_bundle/"activation.json",update.canonical({"fingerprint":interrupted["fingerprint"],"state":"applying"}))
    theme_dir.mkdir() # interrupted immediately after creating the new package directory
    write(dir_site/"core/app/new-branch/deep/new.php",new_paths["core/app/new-branch/deep/new.php"])
    assert update.activate(dir_site,interrupted_bundle,interrupted["fingerprint"],rollback=True)=="rolled-back"
    assert not theme_dir.exists() and not (dir_site/"core/app/new-branch").exists()
    assert shared_dir.is_dir() and (dir_site/"core/app/unmanaged-empty").is_dir()
    for path, sha in dir_protected.items(): assert hashlib.sha256((dir_site/path).read_bytes()).hexdigest()==sha
    # A later clean retry must be able to stage, activate and roll back again.
    retry_bundle = tmp/"directory-retry"; retry = update.write_bundle(dir_site,dir_repo,dir_new,retry_bundle)
    assert update.activate(dir_site,retry_bundle,retry["fingerprint"])=="applied"
    assert update.activate(dir_site,retry_bundle,retry["fingerprint"],rollback=True)=="rolled-back"
    assert not theme_dir.exists() and not (dir_site/"core/app/new-branch").exists()
    assert shared_dir.is_dir() and (dir_site/"core/app/unmanaged-empty").is_dir()
    print("Directory rollback: exact managed package closure, interrupted recovery, repeated update, unknown content protected and no private data change passed.")
