#!/usr/bin/env python3
"""Native backup dataset and trusted capability regression (disposable sites only)."""
import json
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path.cwd()
DRIVER = sys.argv[1]
OTHER = "sqlite" if DRIVER == "json" else "json"
SITE_ADAPTER = (ROOT / "app/site/backup-capabilities.php").is_file()
MODEL = {"schema": 1, "types": [{"id": "test", "label": "Fixture", "base": "page", "fields": []}],
         "blocks": [], "gone_paths": []}
BOOT = r"require_once 'app/starter.php';require_once 'app/backup.php';"
EXPORT = BOOT + r"echo json_encode(HybridCms\Backup\exportBackup(starterStorage()),JSON_THROW_ON_ERROR);"
IMPORT = BOOT + r"$b=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);HybridCms\Backup\importBackup(starterStorage(),$b);"
DIRECT = BOOT + r"$b=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);starterStorage()->restoreSnapshot($b,[]);"

def run(site, code, *args, succeeds=True):
    result = subprocess.run(["php", "-d", "memory_limit=1024M", "-r", code, "--", *map(str,args)],
                            cwd=site, capture_output=True, text=True, timeout=90)
    assert (result.returncode == 0) == succeeds, (result.returncode, result.stderr[-500:])
    return result.stdout

def create(base, name, driver):
    site = base / name
    site.mkdir()
    (site / "var").mkdir()
    for folder in ("app", "bin", "public", "config"):
        shutil.copytree(ROOT / folder, site / folder)
    subprocess.run(["php", "bin/setup.php", "Backup capability fixture", driver],
                   cwd=site, check=True, stdout=subprocess.DEVNULL, timeout=90)
    return site

def dump(site, file):
    backup = json.loads(run(site, EXPORT))
    file.write_text(json.dumps(backup))
    return backup

def setmodel(site, model):
    run(site, BOOT + r"HybridCms\EditorialModel\saveState(json_decode($argv[1],true,64,JSON_THROW_ON_ERROR));", json.dumps(model))

def snapshot(site):
    return json.loads(run(site, EXPORT))["data"]

def write(base, name, original, dataset, value):
    changed = json.loads(json.dumps(original))
    changed["data"][dataset] = value
    file = base / (name + ".json")
    file.write_text(json.dumps(changed))
    return file

with tempfile.TemporaryDirectory(prefix="backup-capability-fixture-") as directory:
    work = Path(directory)
    source = create(work, "source", DRIVER)
    target = create(work, "target", OTHER)
    run(source, BOOT + r"starterStorage()->save(0,0,['title'=>'Fixture','slug'=>'fixture','excerpt'=>'Fixture','body'=>'Fixture','type'=>'page','status'=>'published','body_format'=>'plain']);")
    sentinel = target / "var/private-inbox-sentinel.txt"
    sentinel.write_text("NOT_IN_BACKUP")
    initial = snapshot(target)
    ordinary = work / "ordinary.json"
    backup = dump(source, ordinary)
    assert "private" not in backup["data"] and "NOT_IN_BACKUP" not in ordinary.read_text()
    for key,value in [
        ("unknown", [{"id":1}]), ("private_inbox", [{"id":1}]),
        ("unified_content", {"schema":1,"records":[]}),
        ("unified_migration", {"schema":1,"active":True,"verified":True})
    ]:
        invalid = write(work,key,backup,key,value)
        run(target, IMPORT, invalid, succeeds=False)
        if SITE_ADAPTER and key.startswith("unified_"):
            run(target, DIRECT, invalid, succeeds=False)
        assert snapshot(target) == initial and sentinel.read_text() == "NOT_IN_BACKUP"
    invalid = write(work,"invalid-model",backup,"editorial_model",dict(MODEL,password="NOT_IN_BACKUP"))
    run(target, IMPORT, invalid, succeeds=False)
    assert snapshot(target) == initial
    known = write(work,"model",backup,"editorial_model",MODEL)
    if not SITE_ADAPTER:
        run(target, IMPORT, known, succeeds=False)
        assert snapshot(target) == initial
        run(target, IMPORT, ordinary)
        assert snapshot(target) == backup["data"]
    else:
        setmodel(source,MODEL)
        full = dump(source,work/"model-owner.json")
        assert full["data"]["editorial_model"] == MODEL
        # A scoped export never contains the full-only editorial object.
        partial = json.loads(run(source,BOOT+r"echo json_encode(HybridCms\Backup\exportBackup(starterStorage(),['drafts'=>false]));"))
        assert "editorial_model" not in partial["data"]
        bad_partial = dict(full,scope=dict(full["scope"],drafts=False))
        partial_path = work/"bad-partial.json"
        partial_path.write_text(json.dumps(bad_partial))
        run(target,IMPORT,partial_path,succeeds=False)
        # Existing differing sidecar must not be changed, even by a full import.
        different = dict(MODEL,types=[dict(MODEL["types"][0],label="Existing")])
        setmodel(target,different)
        current = snapshot(target)
        run(target,IMPORT,work/"model-owner.json",succeeds=False)
        assert snapshot(target)==current
        # Active/verified target authority must never be silently changed.
        setmodel(target,{"schema":1,"types":[],"blocks":[],"gone_paths":[]})
        for state in [{"active":True,"verified":False},{"active":False,"verified":True},{"active":True,"verified":True}]:
            run(target,BOOT+r"starterAtomicJson(starterPrivateFile(HybridCms\UnifiedContent\STATE_FILE),['schema'=>1]+json_decode($argv[1],true));",json.dumps(state))
            run(target,IMPORT,ordinary,succeeds=False)
            run(target,DIRECT,ordinary,succeeds=False)
            actual=json.loads(run(target,BOOT+r"echo json_encode(HybridCms\UnifiedContent\activeState());"))
            assert all(actual[k]==v for k,v in state.items())
        run(target,BOOT+r"unlink(starterPrivateFile(HybridCms\UnifiedContent\STATE_FILE));")
        assert snapshot(target)==initial
        run(target,IMPORT,work/"model-owner.json")
        assert snapshot(target)==full["data"]
        identical = create(work,"identical",OTHER)
        setmodel(identical,MODEL)
        run(identical,IMPORT,work/"model-owner.json")
        assert snapshot(identical)==full["data"]
    assert sentinel.read_text()=="NOT_IN_BACKUP"
    print("PASS backup capability, exact cross-driver native restore, full-only scope, forbidden datasets, unchanged private inbox",DRIVER)
