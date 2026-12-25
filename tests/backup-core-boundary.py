#!/usr/bin/env python3
"""Exercise shared backup scope and bounded ZIP reads on actual disposable stores."""
import json
import os
from pathlib import Path
import shutil
import sys
import tempfile

from starter_behavior import ROOT, cli, fixture_environment, check

PHP = shutil.which("php")
MARKER = "PRIVATE_EDITORIAL_SCOPE_FIXTURE"
PURGED = ("editorial_model", "unified_content", "unified_migration")

def exercise(backend):
    env = fixture_environment(backend)
    env["CMS_MEDIA_LIBRARY_PROFILE"] = "archive"
    with tempfile.TemporaryDirectory(prefix="backup-core-boundary-") as work:
        site = Path(work) / "installation"
        site.mkdir()
        for folder in ("app","bin","config","public"):
            shutil.copytree(ROOT / folder, site / folder)
        (site / "var").mkdir(mode=0o700)
        cli(site, env, PHP, ["bin/setup.php", "Backup boundary fixture", backend])
        # These private runtime files are never part of a portable content backup.
        for name in ("cms-editorial-access.json","gandrikesarde-benutzer.json","private-session-fixture","contact-inbox-fixture.json"):
            (site / "var" / name).write_text("PRIVATE_RUNTIME_FIXTURE", encoding="utf-8")
        raw = cli(site,env,PHP,["-d","memory_limit=512M","-r",r'''
require "app/starter.php";
require "app/backup-zip.php";
use HybridCms\Backup as B;
use HybridCms\Media as M;
$store=starterStorage();
$store->setPassword(password_hash("synthetic-owner-only-password",PASSWORD_DEFAULT));
$store->save(0,1,["slug"=>"published-boundary","title"=>"Published fixture","excerpt"=>"","body"=>"PUBLIC_SCOPE_FIXTURE","body_format"=>"plain","type"=>"page","status"=>"published"]);
$store->save(0,1,["slug"=>"draft-boundary","title"=>"Private fixture","excerpt"=>"","body"=>"PRIVATE_EDITORIAL_SCOPE_FIXTURE","body_format"=>"plain","type"=>"page","status"=>"draft"]);
if (function_exists('HybridCms\EditorialModel\saveBlock')) {
    HybridCms\EditorialModel\saveBlock(["block_id"=>"private-fixture","block_label"=>"Private block","block_body_format"=>"plain","block_body"=>"PRIVATE_EDITORIAL_SCOPE_FIXTURE"]);
}
$store->migrateMedia();
$id=M\storeBytes($store,"%PDF-1.4\n% Synthetic file\n%%EOF\n","fixture.pdf",["revision"=>M\state($store)["revision"]]);
$full=B\exportBackup($store);
$partial=B\exportBackup($store,["drafts"=>false]);
$fullOnlyMarkers=["editorial_model"=>["schema"=>1,"blocks"=>[["body"=>"PRIVATE_COMPOSITE_FIXTURE"]]],
    "unified_content"=>["schema"=>1,"records"=>[["working_draft"=>"PRIVATE_COMPOSITE_FIXTURE"]]],
    "unified_migration"=>["schema"=>1,"active"=>true,"verified"=>true]];
// Do not activate a second authority: test the selector with in-memory objects.
$fixture=B\canonicalBackupData(array_replace($full["data"],$fullOnlyMarkers));
$selectedFull=B\selectBackupData($fixture,$full["scope"]);
$fullPreserved=true;
foreach ($fullOnlyMarkers as $key=>$value) { if ($selectedFull[$key]!=$value || !isset($selectedFull[$key]["schema"])) $fullPreserved=false; }
$partialPreserved=true;
foreach (array_keys($full["scope"]) as $key) {
    $scope=array_replace($full["scope"],[$key=>false]);
    $selected=B\selectBackupData($fixture,$scope);
    if (B\backupEditorialObjectKeys($selected)!==[] || str_contains(json_encode($selected,JSON_THROW_ON_ERROR),"PRIVATE_COMPOSITE_FIXTURE")) $partialPreserved=false;
}
$forged=$partial;
$forged["data"]=array_replace($forged["data"],$fullOnlyMarkers);
$forgedAccepted=B\validateBackup($forged)["valid"];
$supported=function_exists('HybridCms\EditorialModel\saveBlock');
$wrongCoreAccepted=null;
if (!$supported) {
    $foreign=$full;
    $foreign["data"]=array_replace($foreign["data"],$fullOnlyMarkers);
    $wrongCoreAccepted=B\validateBackup($foreign)["valid"];
}
$zip=B\createZipBackup($store);
echo json_encode(["full"=>$full,"partial"=>$partial,"full_preserved"=>$fullPreserved,
    "partial_preserved"=>$partialPreserved,"forged_accepted"=>$forgedAccepted,"supported"=>$supported,
    "wrong_core_accepted"=>$wrongCoreAccepted,"path"=>M\item($store,$id,false)["path"],
    "entry_limit"=>B\zipBackupEntryLimit(),"zip"=>$zip],JSON_THROW_ON_ERROR);
'''])
        state=json.loads(raw)
        full, partial = state["full"], state["partial"]
        check(MARKER in json.dumps(full) and MARKER not in json.dumps(partial),"Partial export exposed private editorial content")
        check(state["full_preserved"] and state["partial_preserved"] and not state["forged_accepted"],
              "Full-only native objects lost keys, leaked into partial export, or accepted in a partial import")
        check(not any(key in partial["data"] for key in PURGED),"Partial backup kept full-only object keys")
        if state["supported"]:
            check("editorial_model" in full["data"] and full["data"]["editorial_model"]["blocks"][0]["body"]==MARKER,
                  "Real editorial model full export lost its block")
        else:
            check(state["wrong_core_accepted"] is False, "Unsupported foreign editorial data could be silently discarded")
        check("PRIVATE_RUNTIME_FIXTURE" not in json.dumps(full) and "password_hash" not in json.dumps(full),
              "Portable backup contains private runtime state or access credentials")
        import zipfile
        with zipfile.ZipFile(state["zip"]) as archive:
            backup=json.loads(archive.read("backup.json"))
            manifest=json.loads(archive.read("manifest.json"))
            check(MARKER in json.dumps(backup) and "PRIVATE_RUNTIME_FIXTURE" not in json.dumps(backup),
                  "Complete ZIP lost draft or leaked runtime data")
            check(set(archive.namelist())=={"backup.json","manifest.json",state["path"]},
                  "Unexpected ZIP entries or missing native media")
            check(manifest["file_count"]==1,"ZIP manifest coverage invalid")
            if state["supported"]:
                check(backup["data"]["editorial_model"]==full["data"]["editorial_model"],"Complete ZIP changed model state")
        Path(state["zip"]).unlink()
        path=site / "var" / state["path"]
        original=path.read_bytes()
        # A sparse overlimit file under the aggregate archive quota must fail
        # deliberately before reading into a low 64 MiB PHP memory limit.
        def reject(size, expected):
            with path.open("r+b") as stream:
                stream.truncate(size)
            result=cli(site,env,PHP,["-d","memory_limit=64M","-r",r'''
require "app/starter.php"; require "app/backup-zip.php";
try { $zip=HybridCms\Backup\createZipBackup(starterStorage()); unlink($zip); echo "UNEXPECTED"; }
catch (Throwable $e) { echo $e->getMessage(); }
'''])
            check(expected in result and "UNEXPECTED" not in result, "Oversize/memory boundary did not fail before media read")
            check(not list((site/"var").glob("cms-backup-*")),"Failed ZIP left a partial archive")
        try:
            reject(state["entry_limit"]+1,"ZIP-Einzeldateilimit")
            reject(16*1024*1024,"memory_limit")
        finally:
            path.write_bytes(original)
        check(path.read_bytes()==original,"Oversize probe damaged native media")
    print(f"PASS {backend}: full/partial portable backup, composite scope, unsupported import guard, privacy, pre-read limits")

if __name__=="__main__":
    exercise(sys.argv[1] if len(sys.argv)>1 else "sqlite")
