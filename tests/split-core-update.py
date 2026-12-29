#!/usr/bin/env python3
"""Synthetic, offline Split-Core update and rollback tests; never use a real site."""
from pathlib import Path
import hashlib
import importlib.util
import json
import sqlite3
import subprocess
import tempfile
import os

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


    # Operator compatibility is opt-in and based on the exact immutable old
    # neutral source, never a permissive text comparison or an adapter rewrite.
    import contextlib
    import io
    import shutil
    import sys
    from unittest.mock import patch

    cr_repo = tmp / "crlf-source"; cr_repo.mkdir(); git(cr_repo, "init", "-q")
    cr_site = tmp / "crlf-site"; cr_site.mkdir()
    cr_files = dict(files)
    cr_files["core/app/crlf-unchanged.php"] = "<?php\n// Maß – unveränderte UTF-8-Quelle\n".encode("utf-8")
    cr_files["split-distribution/public/assets/theme-fixture-preview.png"] = b"\x89PNG\nfixture\n"
    for path, data in cr_files.items():
        write(cr_repo/path,data);write(cr_site/path.removeprefix("split-distribution/"),data)
    cr_old = commit(cr_repo,"Pinned canonical old UTF-8 source")
    write(cr_site/update.MANIFEST,json.dumps({**pin,"coreSourceCommit":cr_old}).encode())
    controls = {"core/.htaccess":b"# synthetic host protection\r\n",
                "core/deployment-access-probe.txt":b"synthetic host probe\r\n"}
    for path, data in controls.items():write(cr_site/path,data)
    locked_art = b'<svg xmlns="http://www.w3.org/2000/svg"><title>Fixture</title></svg>\n'
    write(cr_site/"public/assets/locked.svg",locked_art)
    write(cr_site/update.ADAPTERS,json.dumps({"schema":1,"adapters":[{
        "path":"public/assets/locked.svg","kind":"site-artwork","reason":"Site-owned artwork protected",
        "blob":update.blob_digest(locked_art)}]}).encode())
    write(cr_site/"content-data/site-config/theme-settings.json",b'{"theme":"fixture"}')
    write(cr_site/"private/config/fixture.txt",b"synthetic private data only")
    for name in ("cms.sqlite","content.sqlite"):
        write(cr_site/"private/state"/name,(site/"private/state"/name).read_bytes())
    raw_sources = {
        "core/app/split-runtime.php":cr_files["core/app/split-runtime.php"].replace(b"\n",b"\r\n"),
        "core/app/crlf-unchanged.php":cr_files["core/app/crlf-unchanged.php"].replace(b"\n",b"\r\n",1),
    }
    for path,data in raw_sources.items():write(cr_site/path,data)
    write(cr_repo/"core/app/split-runtime.php",b"<?php\n// new canonical program\n")
    for path,data in {
        "core/themes/theme-builder/manifest.json":b'{"id":"theme-builder","schema":2,"config_schema":{}}',
        "core/themes/theme-builder/theme.css":b"/* synthetic theme */\n",
        "core/themes/theme-builder/release.json":b'{"version":"1.0.0"}',
    }.items():write(cr_repo/path,data)
    cr_new = commit(cr_repo,"Updated program and new theme")
    options = {"allow_crlf":True,"preserve_host_controls":list(controls)}
    fixed_protected = {p:hashlib.sha256((cr_site/p).read_bytes()).hexdigest() for p in
        (*controls,update.ADAPTERS,"public/assets/locked.svg","content-data/site-config/theme-settings.json",
         "private/config/fixture.txt","private/state/cms.sqlite","private/state/content.sqlite")}
    refused(lambda:update.plans(cr_site,cr_repo,cr_new),"Default strict plan accepted unknown controls and CRLF")
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,preserve_host_controls=list(controls)),"Unapproved CRLF accepted")
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,allow_crlf=True),"Host controls implicitly whitelisted")
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,allow_crlf=True,preserve_host_controls=["core/.htaccess"]),"Omitted host control accepted")
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,allow_crlf=True,preserve_host_controls=[*controls,"core/arbitrary.txt"]),"Arbitrary host wildcard accepted")
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,allow_crlf=True,preserve_host_controls=[*controls,"core/.htaccess"]),"Duplicate host control accepted")
    (cr_site/"core/deployment-access-probe.txt").unlink()
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,**options),"Explicit missing host control accepted")
    write(cr_site/"core/deployment-access-probe.txt",controls["core/deployment-access-probe.txt"])
    write(cr_site/"core/unknown.php",b"<?php\r\n// unknown")
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,**options),"Unlisted CRLF file accepted")
    (cr_site/"core/unknown.php").unlink()
    write(cr_site/"public/assets/locked.svg",locked_art.replace(b"\n",b"\r\n"))
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,**options),"CRLF site adapter exception accepted")
    write(cr_site/"public/assets/locked.svg",locked_art)
    raster="public/assets/theme-fixture-preview.png"
    write(cr_site/raster,cr_files["split-distribution/"+raster].replace(b"\n",b"\r\n"))
    refused(lambda:update.plans(cr_site,cr_repo,cr_new,**options),"Binary program normalization accepted")
    write(cr_site/raster,cr_files["split-distribution/"+raster])
    changed="core/app/split-runtime.php"
    for invalid in (b"<?php\r\n// semantic edit\r\n",raw_sources[changed]+b"\r",
                    raw_sources[changed]+b"\x00",raw_sources[changed]+b"\xff"):
        write(cr_site/changed,invalid)
        refused(lambda:update.plans(cr_site,cr_repo,cr_new,**options),"Invalid or semantic CRLF exception accepted")
    write(cr_site/changed,raw_sources[changed])
    assert update.manual_target(cr_repo,cr_new,None)==cr_new
    assert update.manual_target(cr_repo,cr_new,cr_old)==cr_old
    assert update.manual_target(cr_repo,cr_new,cr_new)==cr_new
    refused(lambda:update.manual_target(cr_repo,cr_new,"abcd"),"Nonexact manual target accepted")
    refused(lambda:update.manual_target(cr_repo,cr_new,"f"*40),"Unknown manual target accepted")
    refused(lambda:update.manual_target(cr_repo,cr_old,cr_new),"Target outside verified Main ancestry accepted")
    # Real CLI check of an older exact target using a disposable synthetic
    # source in place of its network fetch. All usual planning gates still run.
    def fake_fetch_public(destination):
        shutil.copytree(cr_repo,destination)
        return cr_new
    cli_result=io.StringIO()
    with patch.object(update,"fetch_public",side_effect=fake_fetch_public),patch.object(sys,"argv",[
         "split-core-update.py","check",str(cr_site),"--allow-crlf-normalization","--target-commit",cr_old,
         "--preserve-host-control","core/.htaccess","--preserve-host-control","core/deployment-access-probe.txt"]),contextlib.redirect_stdout(cli_result):
        assert update.main()==0
    cli_plan=json.loads(cli_result.getvalue())
    assert cli_plan["target_commit"]==cr_old and cli_plan["changes"]==sorted(raw_sources)
    assert cli_plan["crlf_normalized_paths"]==sorted(raw_sources) and cli_plan["preserved_host_controls"]==sorted(controls)
    for action,flag in (("activate",["--allow-crlf-normalization"]),("rollback",["--target-commit",cr_old]),
                        ("verify-stage",["--preserve-host-control","core/.htaccess"])):
        cli_result=io.StringIO()
        with patch.object(sys,"argv",["split-core-update.py",action,str(cr_site),*flag]),contextlib.redirect_stdout(cli_result):
            assert update.main()==2 and json.loads(cli_result.getvalue())["status"]=="blocked"
    # Same exact target can normalize only the raw deviations; pin remains exact.
    same_bundle=tmp/"crlf-same-target"
    same_plan=update.write_bundle(cr_site,cr_repo,cr_old,same_bundle,**options)
    assert same_plan["changes"]==sorted(raw_sources)
    assert update.activate(cr_site,same_bundle,same_plan["fingerprint"])=="applied"
    for path in raw_sources:assert (cr_site/path).read_bytes()==cr_files[path]
    no_change_bundle=tmp/"crlf-no-change"
    no_change=update.write_bundle(cr_site,cr_repo,cr_old,no_change_bundle,**options)
    assert no_change["changes"]==[] and no_change["crlf_normalizations"]=={}
    write(cr_site/"core/.htaccess",b"changed control even without program delta")
    refused(lambda:update.activate(cr_site,no_change_bundle,no_change["fingerprint"]),"No-op reported current despite host-control drift")
    write(cr_site/"core/.htaccess",controls["core/.htaccess"])
    assert update.activate(cr_site,no_change_bundle,no_change["fingerprint"])=="already-current"
    assert update.activate(cr_site,same_bundle,same_plan["fingerprint"],rollback=True)=="rolled-back"
    for path,raw in raw_sources.items():assert (cr_site/path).read_bytes()==raw
    # Race while staging: a semantically equal change to LF is still raw-byte
    # drift. A failed stage is never published.
    real_verify_stage=update.verify_staged
    def race_verify_stage(*args):
        write(cr_site/changed,cr_files[changed])
        return real_verify_stage(*args)
    with patch.object(update,"verify_staged",side_effect=race_verify_stage):
        refused(lambda:update.write_bundle(cr_site,cr_repo,cr_new,tmp/"crlf-raced",**options),"Concurrent raw drift accepted during staging")
    assert not (tmp/"crlf-raced").exists()
    write(cr_site/changed,raw_sources[changed])
    cr_bundle=tmp/"crlf-bundle"
    cr_plan=update.write_bundle(cr_site,cr_repo,cr_new,cr_bundle,**options)
    assert set(cr_plan["crlf_normalizations"])==set(raw_sources)
    assert set(cr_plan["host_controls"])==set(controls)
    assert set(raw_sources)<=set(cr_plan["changes"])
    assert "core/app/crlf-unchanged.php" in cr_plan["changes"] # target Git blob unchanged
    for path,raw in raw_sources.items():
        assert (cr_bundle/"before"/path).read_bytes()==raw
        assert cr_plan["before"][path]["sha256"]==hashlib.sha256(raw).hexdigest()
        assert cr_plan["crlf_normalizations"][path]["git_blob"]==update.blob_digest(cr_files[path])
    for path in controls:
        assert not (cr_bundle/"before"/path).exists() and not (cr_bundle/"after"/path).exists()
    assert update.verify_staged(cr_site,cr_bundle,cr_plan["fingerprint"])==cr_plan
    # A changed normalized old proof fails independent bundle verification even
    # if someone supplies a recomputed plan fingerprint.
    plan_file=cr_bundle/"plan.json";original_plan=plan_file.read_bytes()
    falsified=json.loads(original_plan)
    falsified["crlf_normalizations"][changed]["git_blob"]="0"*40
    falsified["fingerprint"]=update.digest(update.canonical({k:v for k,v in falsified.items() if k!="fingerprint"}))
    write(plan_file,update.canonical(falsified)+b"\n")
    refused(lambda:update.verify_bundle(cr_bundle,falsified["fingerprint"]),"False normalized Git proof accepted")
    write(plan_file,original_plan)
    # A fresh drift after staging must also refuse verification and activation.
    write(cr_site/changed,cr_files[changed])
    refused(lambda:update.verify_staged(cr_site,cr_bundle,cr_plan["fingerprint"]),"Raw line-ending drift after stage accepted")
    refused(lambda:update.activate(cr_site,cr_bundle,cr_plan["fingerprint"]),"Raw line-ending drift overwritten")
    assert not (cr_bundle/"activation.json").exists()
    write(cr_site/changed,raw_sources[changed])
    write(cr_site/"core/.htaccess",b"changed synthetic host control")
    refused(lambda:update.verify_staged(cr_site,cr_bundle,cr_plan["fingerprint"]),"Host-control drift passed preflight")
    refused(lambda:update.activate(cr_site,cr_bundle,cr_plan["fingerprint"]),"Host-control drift accepted at activation")
    assert (cr_site/"core/.htaccess").read_bytes()==b"changed synthetic host control"
    write(cr_site/"core/.htaccess",controls["core/.htaccess"])
    assert update.activate(cr_site,cr_bundle,cr_plan["fingerprint"])=="applied"
    assert (cr_site/changed).read_bytes()==b"<?php\n// new canonical program\n"
    assert (cr_site/"core/app/crlf-unchanged.php").read_bytes()==cr_files["core/app/crlf-unchanged.php"]
    assert (cr_site/"core/themes/theme-builder").is_dir()
    assert json.loads((cr_site/update.MANIFEST).read_bytes())["coreSourceCommit"]==cr_new
    for path,sha in fixed_protected.items():assert hashlib.sha256((cr_site/path).read_bytes()).hexdigest()==sha
    write(cr_site/"core/deployment-access-probe.txt",b"changed host probe")
    refused(lambda:update.activate(cr_site,cr_bundle,cr_plan["fingerprint"],rollback=True),"Host control drift ignored during rollback")
    assert (cr_site/"core/deployment-access-probe.txt").read_bytes()==b"changed host probe"
    write(cr_site/"core/deployment-access-probe.txt",controls["core/deployment-access-probe.txt"])
    assert update.activate(cr_site,cr_bundle,cr_plan["fingerprint"],rollback=True)=="rolled-back"
    assert not (cr_site/"core/themes/theme-builder").exists()
    for path,raw in raw_sources.items():assert (cr_site/path).read_bytes()==raw
    for path,sha in fixed_protected.items():assert hashlib.sha256((cr_site/path).read_bytes()).hexdigest()==sha
    # The explicit flags do not bypass the ordinary schema compatibility gate.
    write(cr_repo/"core/database/schema/content-v5.sql",b"-- incompatible schema\n")
    cr_bad_schema=commit(cr_repo,"Schema change")
    refused(lambda:update.plans(cr_site,cr_repo,cr_bad_schema,**options),"Schema gate relaxed by manual compatibility")
    print("Explicit CRLF operator mode: strict default, canonical Git proof, exact raw rollback, unchanged target normalization, host control scope/drift and exact manual target passed.")

    # First explicit prerelease creates only an exact core/public manifest for an older project.
    alpha_repo = tmp / "alpha-source"; alpha_repo.mkdir(); git(alpha_repo,"init","-q")
    alpha_site = tmp / "alpha-site"; alpha_site.mkdir()
    for path,data in files.items():
        write(alpha_repo/path,data); write(alpha_site/path.removeprefix("split-distribution/"),data)
    alpha_old = commit(alpha_repo,"Unversioned legacy core")
    historic_pin = json.dumps({**pin,"coreSourceCommit":alpha_old}).encode()
    write(alpha_site/update.MANIFEST,historic_pin)
    for name in ("cms.sqlite","content.sqlite"): write(alpha_site/"private/state"/name,(site/"private/state"/name).read_bytes())
    write(alpha_site/"tools/start-local.ps1",b"# keep project-specific script, not attested")
    write(alpha_site/"core/.htaccess",b"# site host control")
    write(alpha_site/"content-data/site-config/theme-settings.json",b"data stays untouched")
    alpha_safe = {path:(alpha_site/path).read_bytes() for path in ("tools/start-local.ps1","core/.htaccess","private/state/cms.sqlite","private/state/content.sqlite","content-data/site-config/theme-settings.json")}
    write(alpha_repo/update.builder.CORE_RELEASE,b'{"schema_version":1,"version":"0.1.0-alpha.1"}')
    alpha = commit(alpha_repo,"First explicit alpha release")
    alpha_bundle = tmp/"alpha-bundle"; aplan=update.write_bundle(alpha_site,alpha_repo,alpha,alpha_bundle,preserve_host_controls=("core/.htaccess",))
    assert set(aplan['changes'])=={update.builder.CORE_RELEASE,update.MANIFEST,update.PROGRAM_MANIFEST}
    assert update.activate(alpha_site,alpha_bundle,aplan['fingerprint'])=='applied'
    assert json.loads((alpha_site/update.MANIFEST).read_bytes())=={**pin,"coreSourceCommit":alpha,"coreVersion":"0.1.0-alpha.1"}
    manifest=json.loads((alpha_site/update.PROGRAM_MANIFEST).read_bytes())
    assert manifest==update.program_document(alpha,update.entry_info(alpha_repo,update.upstream_tree(alpha_repo,alpha)))
    assert update.plans(alpha_site,alpha_repo,alpha,preserve_host_controls=("core/.htaccess",))[0]['changes']==[]
    assert all((alpha_site/p).read_bytes()==v for p,v in alpha_safe.items())
    # Source declaration, not stale pin or latest branch metadata, supplies the next version.
    write(alpha_repo/update.builder.CORE_RELEASE,b'{"schema_version":1,"version":"0.1.0-beta.1"}')
    beta=commit(alpha_repo,"Next beta")
    beta_bundle=tmp/"beta-bundle"; bplan=update.write_bundle(alpha_site,alpha_repo,beta,beta_bundle,preserve_host_controls=("core/.htaccess",))
    assert update.activate(alpha_site,beta_bundle,bplan['fingerprint'])=='applied'
    assert json.loads((alpha_site/update.MANIFEST).read_bytes())['coreVersion']=='0.1.0-beta.1'
    assert update.activate(alpha_site,beta_bundle,bplan['fingerprint'],rollback=True)=='rolled-back'
    assert json.loads((alpha_site/update.MANIFEST).read_bytes())['coreVersion']=='0.1.0-alpha.1'
    assert update.activate(alpha_site,alpha_bundle,aplan['fingerprint'],rollback=True)=='rolled-back'
    assert (alpha_site/update.MANIFEST).read_bytes()==historic_pin and not (alpha_site/update.PROGRAM_MANIFEST).exists() and not (alpha_site/update.builder.CORE_RELEASE).exists()
    assert all((alpha_site/p).read_bytes()==v for p,v in alpha_safe.items())
    print("Explicit alpha/beta version from exact target, legacy project-only attestation and rollback tested.")

    # An operator-confirmed staging gate occupies the exact standard public
    # .htaccess path. Preserve it even across manifest upgrades, never treat
    # its bytes as a canonical upstream file, and never write it in a bundle.
    policy_path = update.PUBLIC_HOST_POLICY
    strict = files['split-distribution/public/.htaccess']
    raw_policy = b'# Synthetic protected staging rule\r\nRequire all denied\r\n'
    root_policy = b'# Synthetic separate host root\r\nRequire all denied\r\n'
    write(alpha_site/policy_path,raw_policy); write(alpha_site/".htaccess",root_policy)
    policy_hash=hashlib.sha256(raw_policy).hexdigest()
    options={"preserve_public_policy":policy_hash,"preserve_host_controls":("core/.htaccess",)}
    refused(lambda:update.plans(alpha_site,alpha_repo,alpha,preserve_host_controls=("core/.htaccess",)),"Default strict accepted public policy drift")
    for wrong in ('0'*64,'not-a-hash','A'*64):
        refused(lambda:update.plans(alpha_site,alpha_repo,alpha,preserve_public_policy=wrong,preserve_host_controls=("core/.htaccess",)),"Unconfirmed host policy accepted")
    write(alpha_site/policy_path,strict)
    refused(lambda:update.plans(alpha_site,alpha_repo,alpha,preserve_public_policy=hashlib.sha256(strict).hexdigest(),preserve_host_controls=("core/.htaccess",)),"Unnecessary neutral override accepted")
    write(alpha_site/policy_path,raw_policy)
    write(alpha_repo/'split-distribution/public/.htaccess',b'# New stock policy\nRequire all granted\n')
    changed_policy=commit(alpha_repo,"Changed canonical policy")
    refused(lambda:update.plans(alpha_site,alpha_repo,changed_policy,**options),"New canonical .htaccess suppressed")
    def fake_policy_fetch(destination):
        shutil.copytree(alpha_repo,destination)
        return changed_policy
    cli_result=io.StringIO()
    with patch.object(update,"fetch_public",side_effect=fake_policy_fetch),patch.object(sys,"argv",[
         "split-core-update.py","check",str(alpha_site),"--target-commit",alpha,
         "--preserve-host-control","core/.htaccess","--preserve-public-host-policy",policy_hash]),contextlib.redirect_stdout(cli_result):
        assert update.main()==0
    cli_policy=json.loads(cli_result.getvalue())
    assert cli_policy['target_commit']==alpha and cli_policy['preserved_public_host_policy']=={'path':policy_path,'sha256':policy_hash}
    for action in ('activate','rollback','verify-stage'):
        cli_result=io.StringIO()
        with patch.object(sys,"argv",["split-core-update.py",action,str(alpha_site),"--preserve-public-host-policy",policy_hash]),contextlib.redirect_stdout(cli_result):
            assert update.main()==2 and json.loads(cli_result.getvalue())["status"]=="blocked"
    # Altering guard bytes between planning and completed staging must abort
    # the complete bundle; no partial public policy override is persisted.
    verify_original=update.verify_bundle
    def during_stage(*args):
        result=verify_original(*args)
        write(alpha_site/policy_path,root_policy)
        return result
    with patch.object(update,"verify_bundle",side_effect=during_stage):
        refused(lambda:update.write_bundle(alpha_site,alpha_repo,alpha,tmp/'stale-public-gate-bundle',**options),"Stale staged gate accepted")
    assert not (tmp/'stale-public-gate-bundle').exists(); write(alpha_site/policy_path,raw_policy)
    policy_bundle=tmp/'public-host-policy-bundle'; pplan=update.write_bundle(alpha_site,alpha_repo,alpha,policy_bundle,**options)
    assert pplan['public_host_policy']=={'canonical':update.info(strict),'raw':update.info(raw_policy),'git_blob':update.blob_digest(strict)}
    assert pplan['before'][policy_path]==pplan['after'][policy_path]==update.info(raw_policy)
    assert policy_path not in pplan['changes'] and not (policy_bundle/'before'/policy_path).exists() and not (policy_bundle/'after'/policy_path).exists()
    expected_manifest=update.program_document(alpha,update.entry_info(alpha_repo,update.upstream_tree(alpha_repo,alpha)))
    assert json.loads((policy_bundle/'after'/update.PROGRAM_MANIFEST).read_bytes())==expected_manifest
    assert update.verify_staged(alpha_site,policy_bundle,pplan['fingerprint'])==pplan
    write(alpha_site/policy_path,root_policy)
    refused(lambda:update.verify_staged(alpha_site,policy_bundle,pplan['fingerprint']),"Concurrent public gate drift admitted")
    refused(lambda:update.activate(alpha_site,policy_bundle,pplan['fingerprint']),"Activation with stale gate admitted")
    assert not (policy_bundle/'activation.json').exists(); write(alpha_site/policy_path,raw_policy)
    assert update.activate(alpha_site,policy_bundle,pplan['fingerprint'])=='applied'
    assert (alpha_site/policy_path).read_bytes()==raw_policy and (alpha_site/'.htaccess').read_bytes()==root_policy
    assert json.loads((alpha_site/update.PROGRAM_MANIFEST).read_bytes())==expected_manifest
    # Future check reads the canonical pinned program manifest, not a forged local one.
    assert update.plans(alpha_site,alpha_repo,alpha,**options)[0]['changes']==[]
    same_bundle=tmp/'public-host-policy-noop'; same=update.write_bundle(alpha_site,alpha_repo,alpha,same_bundle,**options)
    write(alpha_site/policy_path,strict)
    refused(lambda:update.activate(alpha_site,same_bundle,same['fingerprint']),"No-op skipped raw gate verification")
    refused(lambda:update.activate(alpha_site,policy_bundle,pplan['fingerprint'],rollback=True),"Rollback touched a changed gate")
    assert (alpha_site/policy_path).read_bytes()==strict
    write(alpha_site/policy_path,raw_policy)
    assert update.activate(alpha_site,policy_bundle,pplan['fingerprint'],rollback=True)=='rolled-back'
    assert (alpha_site/policy_path).read_bytes()==raw_policy and (alpha_site/'.htaccess').read_bytes()==root_policy
    assert all((alpha_site/p).read_bytes()==v for p,v in alpha_safe.items())
    assert (alpha_site/update.MANIFEST).read_bytes()==historic_pin and not (alpha_site/update.PROGRAM_MANIFEST).exists()
    # With a legacy full neutral program manifest, the same exact proof works
    # and preserves the separate public guard alongside the legacy tool set.
    full_policy=tmp/'full-host-policy'; full_policy.mkdir()
    for path in update.upstream_tree(alpha_repo,alpha_old,include_tools=True):
        original=update.object_bytes(alpha_repo,update.upstream_tree(alpha_repo,alpha_old,include_tools=True)[path])
        write(full_policy/path,original)
    write(full_policy/update.MANIFEST,historic_pin)
    full_entries=update.entry_info(alpha_repo,update.upstream_tree(alpha_repo,alpha_old,include_tools=True))
    write(full_policy/update.PROGRAM_MANIFEST,update.program_document_bytes(alpha_old,full_entries))
    write(full_policy/policy_path,raw_policy)
    for name in ('cms.sqlite','content.sqlite'): write(full_policy/'private/state'/name,(site/'private/state'/name).read_bytes())
    full_bundle=tmp/'full-host-policy-bundle'; full_plan=update.write_bundle(full_policy,alpha_repo,alpha,full_bundle,preserve_public_policy=policy_hash)
    assert full_plan['public_host_policy']['raw']['sha256']==policy_hash
    assert update.activate(full_policy,full_bundle,full_plan['fingerprint'])=='applied'
    assert (full_policy/policy_path).read_bytes()==raw_policy
    assert update.plans(full_policy,alpha_repo,alpha,preserve_public_policy=policy_hash)[0]['changes']==[]
    assert update.activate(full_policy,full_bundle,full_plan['fingerprint'],rollback=True)=='rolled-back'
    assert (full_policy/policy_path).read_bytes()==raw_policy
    assert (full_policy/update.PROGRAM_MANIFEST).read_bytes()==update.program_document_bytes(alpha_old,full_entries)
    print('Explicit public staging gate: raw SHA locked, canonical .htaccess unchanged, legacy and alpha program manifests preserved, drift blocked and rollback safe.')

    # Site-owned active routes and independently registered project assets
    # remain unchanged; this is deliberately not an executable installer.
    owned = tmp / 'site-owned-application'; owned.mkdir()
    for path in update.upstream_tree(alpha_repo, alpha_old, include_tools=True):
        write(owned/path,update.object_bytes(alpha_repo,update.upstream_tree(alpha_repo,alpha_old,include_tools=True)[path]))
    write(owned/update.MANIFEST,historic_pin)
    write(owned/update.PROGRAM_MANIFEST,update.program_document_bytes(alpha_old,full_entries))
    for name in ('cms.sqlite','content.sqlite'): write(owned/'private/state'/name,(site/'private/state'/name).read_bytes())
    write(owned/update.SITE_CONFIG,b'{"site_id":"fixture-site"}')
    extras={}
    for i in range(295): extras[f'public/2025/01/01/example-{i}/index.php']='legacy-entry'
    for name in ('bibliothek','fenster','mhrn','waerme','werkzeuge'): extras[f'public/{name}.php']='application-entry'
    for name in ('lernplattform','lernplatform'): extras[f'public/{name}/index.php']='legacy-entry'
    for i in range(10): extras[f'public/assets/site-feature-{i}.js']='application-asset'
    for group,n in (('voice',54),('voice-demo',47)):
        for i in range(n): extras[f'public/projekte/{group}/feature-{i}'+('.php' if i%2 else '.css')]='application-entry' if i%2 else 'application-asset'
    assert len(extras)==413
    extras['site-app/library/reader.php']='application-code'; extras['projects/voice/app/Access.php']='application-code'
    for path in extras: write(owned/path,b'<?php // synthetic retained file' if path.endswith('.php') else b'/* synthetic retained asset */')
    write(owned/'private/config/secret.txt',b'no actual credentials'); write(owned/'projects/voice/var/private.txt',b'no actual project state')
    files=[{'path':p,'kind':k,'sha256':update.digest((owned/p).read_bytes())} for p,k in extras.items()]
    document={'schema':1,'site_id':'fixture-site','files':files}
    registry={'schema_version':1,'site_id':'fixture-site','applications':[{'kind':'adapter','route':'/'+Path(e['path']).name,'sha256':e['sha256']} for e in files if e['kind']=='application-entry' and len(Path(e['path']).parts)==2]}
    write(owned/update.APPLICATION_REGISTRY,update.canonical(registry))
    project_registry={'schema_version':1,'site_id':'fixture-site','projects':[{'id':'voice','source_type':'git'},{'id':'voice-demo','source_type':'local-package'}]}
    write(owned/update.PROJECT_REGISTRY,update.canonical(project_registry))
    manifest=owned/update.SITE_PROGRAM
    for path in (update.APPLICATION_REGISTRY,update.PROJECT_REGISTRY): (owned/path).chmod(0o600)
    def set_manifest(doc=document): write(manifest,update.canonical(doc)); manifest.chmod(0o600)
    refused(lambda:update.plans(owned,alpha_repo,alpha), 'Unclassified active site routes accepted')
    set_manifest()
    write(owned/update.PROJECT_REGISTRY,update.canonical(dict(project_registry,projects=[{'id':'voice','source_type':'external'},{'id':'voice-demo','source_type':'local-package'}])))
    refused(lambda:update.plans(owned,alpha_repo,alpha),'External registration authorized local program retention'); write(owned/update.PROJECT_REGISTRY,update.canonical(project_registry))
    write(owned/update.APPLICATION_REGISTRY,update.canonical(dict(registry,applications=[])))
    refused(lambda:update.plans(owned,alpha_repo,alpha),'Unregistered route accepted'); write(owned/update.APPLICATION_REGISTRY,update.canonical(registry))
    owned_bytes={p:(owned/p).read_bytes() for p in extras}; owned_raw=manifest.read_bytes()
    protected_owned={p:(owned/p).read_bytes() for p in ('private/config/secret.txt','projects/voice/var/private.txt',update.SITE_CONFIG,update.APPLICATION_REGISTRY,update.PROJECT_REGISTRY,'private/state/cms.sqlite','private/state/content.sqlite')}
    ob=tmp/'site-owned-bundle'; op=update.write_bundle(owned,alpha_repo,alpha,ob)
    assert len(op['site_owned_program']['files'])==415 and not set(op['changes']) & set(extras)
    assert update.verify_staged(owned,ob,op['fingerprint'])==op
    if os.name!='nt':
        manifest.chmod(0o644); refused(lambda:update.plans(owned,alpha_repo,alpha),'Non-private manifest accepted'); manifest.chmod(0o600)
    write(owned/update.PROJECT_REGISTRY,update.canonical(project_registry)+b'\n'); refused(lambda:update.verify_staged(owned,ob,op['fingerprint']),'Authority drift accepted'); write(owned/update.PROJECT_REGISTRY,update.canonical(project_registry))
    p='public/bibliothek.php'; write(owned/p,b'tampered'); refused(lambda:update.verify_staged(owned,ob,op['fingerprint']),'Site-owned wrapper drift accepted'); write(owned/p,owned_bytes[p])
    import os
    if os.name!='nt':
        os.chmod(owned/p,0o600); refused(lambda:update.activate(owned,ob,op['fingerprint']),'Site-owned mode drift accepted'); os.chmod(owned/p,op['site_owned_program']['files'][p]['mode'])
    set_manifest(dict(document,site_id='other-site')); refused(lambda:update.plans(owned,alpha_repo,alpha),'Cross-tenant manifest allowed'); set_manifest()
    for bad_path,bad_kind in [('public/.htaccess','application-asset'),('core/app/split-runtime.php','application-entry'),('private/state/cms.sqlite','application-code'),('projects/voice/var/private.txt','application-code'),('public/projekte/voice/config/password.txt','application-asset'),('public/projekte/voice/../evil.php','application-entry'),('public/projekte/voice/.env','application-asset'),('public/admin.php','application-entry')]:
        assert not update.site_program_path(bad_path,bad_kind),bad_path
    collision_path='public/index.php'; bad=files+[{'path':collision_path,'kind':'application-entry','sha256':update.digest((owned/collision_path).read_bytes())}]
    set_manifest(dict(document,files=bad)); refused(lambda:update.plans(owned,alpha_repo,alpha),'Managed path collision admitted'); set_manifest()
    assert not update.ensure_disjoint({'public/example.php'},{'public/example.php/sub.php'})
    assert not update.ensure_disjoint({'public/EXAMPLE.php'},{'public/example.php'})
    write(manifest,b'{"schema":1,"schema":1,"site_id":"fixture-site","files":[]}'); refused(lambda:update.plans(owned,alpha_repo,alpha),'Duplicate JSON key accepted');set_manifest()
    set_manifest(dict(document,files=files+[files[0]])); refused(lambda:update.plans(owned,alpha_repo,alpha),'Duplicate allowed'); set_manifest()
    write(owned/'public/projekte/voice/unclassified.php',b'no'); refused(lambda:update.plans(owned,alpha_repo,alpha),'Unclassified extra accepted'); (owned/'public/projekte/voice/unclassified.php').unlink()
    if os.name!='nt':
        (owned/p).unlink(); os.link(owned/'public/fenster.php',owned/p); refused(lambda:update.plans(owned,alpha_repo,alpha),'Hardlinked application accepted'); (owned/p).unlink(); write(owned/p,owned_bytes[p]); os.chmod(owned/p,op['site_owned_program']['files'][p]['mode'])
    assert update.activate(owned,ob,op['fingerprint'])=='applied'
    assert update.plans(owned,alpha_repo,alpha)[0]['changes']==[]
    assert all((owned/p).read_bytes()==v for p,v in owned_bytes.items())
    assert manifest.read_bytes()==owned_raw and all((owned/p).read_bytes()==v for p,v in protected_owned.items())
    write(owned/'site-app/library/reader.php',b'changed'); refused(lambda:update.activate(owned,ob,op['fingerprint'],rollback=True),'Edited application silently rolled back'); write(owned/'site-app/library/reader.php',owned_bytes['site-app/library/reader.php'])
    assert update.activate(owned,ob,op['fingerprint'],rollback=True)=='rolled-back'
    assert all((owned/p).read_bytes()==v for p,v in owned_bytes.items())
    assert manifest.read_bytes()==owned_raw and all((owned/p).read_bytes()==v for p,v in protected_owned.items())
    assert update.plans(owned,alpha_repo,alpha_old)[0]['changes']==[]
    print('415 explicitly typed active application/legacy paths: exact unchanged program, privacy and cross-site checks, stage/apply/rollback/refusal green.')
