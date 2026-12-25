#!/usr/bin/env python3
"""Verify the neutral migration plan with isolated JSON/SQLite storage and real native export."""
import os, shutil, tempfile, subprocess, json
from pathlib import Path
from starter_behavior import ROOT, cli, fixture_environment
PROBE=r"""
require 'app/starter.php';
require 'app/canonical-editorial-migration.php';
$s=starterStorage();
$c=['title'=>'Eine Seite','slug'=>'gleiche-adresse','excerpt'=>'Kurz','body'=>'Classic A','type'=>'page','status'=>'published','body_format'=>'plain'];
$id=$s->save(0,1,$c);
$draft=array_replace($c,['title'=>'Private Arbeitsfassung','slug'=>'private-adresse','body'=>'Nur Entwurf','status'=>'draft']);
$s->save($id,(int)$s->editorPage($id)['version'],$draft);
$s->migrateStructuredVersions();
$t=['type'=>'topic','status'=>'published','slug'=>'gleiche-adresse','title'=>'Ein Thema','summary'=>'S','body'=>'Structured B','image'=>'','target'=>''];
$sid=$s->saveStructuredItem(0,0,$t,[]);
$snapshot=$s->exportSnapshot();
$p=HybridCms\CanonicalEditorialMigration\plan($snapshot);
if(!$p['native_roundtrip_verified']||$p['issues']!==[]||$p['cutover_allowed']!==false||count($p['records'])!==2||count($p['review_groups'])!==1||count($p['review_links'])!==1) {
 throw new LogicException('Canonical plan lossless/collision boundary');
}
if(count(array_unique(array_column($p['records'],'id')))!==2||count(array_unique(array_column($p['records'],'canonical_slug')))!==2) { throw new LogicException('Global IDs/slugs'); }
$aliases=array_column($p['legacy_routes'],'record_id','legacy_route');
if(!isset($aliases['/index.php?seite=gleiche-adresse'],$aliases['/structured.php?slug=gleiche-adresse'])||$aliases['/index.php?seite=gleiche-adresse']===$aliases['/structured.php?slug=gleiche-adresse']||isset($aliases['/index.php?seite=private-adresse'])) {
 throw new LogicException('Native route namespace or private draft leak');
}
$r=array_column($p['records'],null,'id');
if($r[$aliases['/index.php?seite=gleiche-adresse']]['working_copy']['payload']['fields']['body']!=='Nur Entwurf') { throw new LogicException('Working copy lost'); }
$reverse=$snapshot;
foreach(['content','structured_content','versions','structured_versions','working_drafts'] as $name){$reverse[$name]=array_reverse($reverse[$name]);}
$again=HybridCms\CanonicalEditorialMigration\plan($reverse);
if(array_column($p['records'],'id','canonical_slug')!==array_column($again['records'],'id','canonical_slug')) { throw new LogicException('Source order changed identity'); }
echo json_encode($p['counts'],JSON_THROW_ON_ERROR);
"""
php=os.environ.get("PHP","php")
for driver in ("json","sqlite"):
    with tempfile.TemporaryDirectory(prefix="canonical-plan-test-") as work:
        site=Path(work)/"site"
        for folder in ("app","bin","config","public"): shutil.copytree(ROOT/folder,site/folder)
        (site/"var").mkdir(mode=0o700)
        env=fixture_environment(driver)
        cli(site,env,php,["bin/setup.php","Canonical Fixture",driver])
        proc=subprocess.run([php,"-r",PROBE],cwd=site,env=env,capture_output=True,text=True,timeout=60)
        assert proc.returncode==0,proc.stderr
        print("PASS canonical plan",driver,json.loads(proc.stdout))
