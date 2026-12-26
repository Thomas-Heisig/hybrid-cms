#!/usr/bin/env python3
"""Synthetic guarded exact Git->Website apply/rollback, using existing native backup APIs."""
import hashlib,json,os,shutil,subprocess,sys,tempfile,zipfile
from pathlib import Path
ROOT=Path.cwd()
DRIVER=sys.argv[1]
OTHER="sqlite" if DRIVER=="json" else "json"
BASE="a"*40;HEAD="b"*40;PROGRAM="c"*40
def run(site,*args,expected=0,input=None):
    cmd=subprocess.run(args,cwd=site,input=input,text=True,capture_output=True,timeout=300)
    assert cmd.returncode==expected,(args[1:3],cmd.returncode,cmd.stderr[-500:])
    return cmd.stdout.strip()
def php(site,code,*args,expected=0):return run(site,"php","-d","memory_limit=1024M","-r",code,*args,expected=expected)
def cli(site,*args,expected=0):
    output=run(site,"php","-d","memory_limit=1024M","bin/git-sync.php",*map(str,args),expected=expected)
    return json.loads(output) if output else None
def fixture(root,name,driver):
    path=root/name;path.mkdir();(path/"var").mkdir()
    for folder in ["app","public","config","bin"]:shutil.copytree(ROOT/folder,path/folder)
    run(path,"php","bin/setup.php","GitApplyFixture",driver)
    return path
def export(site,dest):
    archive=Path(php(site,r"require_once 'app/starter.php';require_once 'app/backup-zip.php';echo HybridCms\Backup\createZipBackup(starterStorage());"))
    shutil.copyfile(archive,dest);archive.unlink()
    return cli(site,"fingerprint-zip",dest)
def import_empty(site,archive):
    php(site,r"require_once 'app/starter.php';require_once 'app/backup-zip.php';HybridCms\Backup\importZipBackup(starterStorage(),$argv[1],false);","--",str(archive))
def assert_fingerprint(site,expected,temp):
    assert export(site,temp)["fingerprint"]==expected
with tempfile.TemporaryDirectory(prefix="git-apply-fixture-") as work:
    root=Path(work);host=fixture(root,"host",DRIVER);git=fixture(root,"git",OTHER);proof_site=fixture(root,"restore",DRIVER)
    run(host,"php","bin/set-password.php",input="Synthetic-apply-owner-123456\nSynthetic-apply-owner-123456\n")
    password_version=php(host,"require_once 'app/starter.php';echo starterStorage()->passwordVersion();")
    (host/"var/private-inbox-sentinel.txt").write_text("PRIVATE_INBOX_FIXTURE")
    php(host,r"""
require_once 'app/starter.php';require_once 'app/media.php';$s=starterStorage();
$s->save(0,0,['title'=>'Fixture','slug'=>'fixture','excerpt'=>'Fixture','body'=>'First','type'=>'page','status'=>'published','body_format'=>'plain']);
foreach([1,2] as $n){
 $image=imagecreatetruecolor(20,20);imagefilledrectangle($image,0,0,19,19,imagecolorallocate($image,50*$n,100,130));
 ob_start();imagepng($image);$png=ob_get_clean();$state=HybridCms\Media\state($s);
 HybridCms\Media\storeBytes($s,$png,'sample'.$n.'.png',['revision'=>$state['revision'],'alt_text'=>'Synthetic image','creator'=>'Test','license'=>'CC0'],str_repeat((string)$n,32));
}
""")
    baseline_zip=root/"baseline.zip";base_info=export(host,baseline_zip);fingerprint=base_info["fingerprint"]
    php(host,r"""require_once 'app/starter.php';require_once 'app/git-sync-jobs.php';HybridCms\GitSync\queueJob('baseline',['confirmed'=>'1','baseline_commit'=>$argv[1],'baseline_fingerprint'=>$argv[2],'program_commit'=>$argv[3]]);""","--",BASE,fingerprint,PROGRAM)
    assert cli(host,"work")["status"]=="ready"
    state=cli(host,"status");current=state["current"]
    pointer=json.loads((host/"var/git-sync-outbox/current.json").read_text())
    import_empty(git,baseline_zip)
    assert_fingerprint(git,fingerprint,root/"cross-driver.zip")
    php(git,r"""
require_once 'app/starter.php';require_once 'app/media.php';$s=starterStorage();$p=$s->editorPage(1);
$s->save(1,(int)$p['version'],array_replace($p,['body'=>'Git edition','status'=>'published']));
$state=HybridCms\Media\state($s);$item=$state['items'][1];
HybridCms\Media\update($s,['revision'=>$state['revision'],'media_id'=>$item['id'],'media_version'=>$item['version']],'delete-media');
$image=imagecreatetruecolor(20,20);imagefilledrectangle($image,0,0,19,19,imagecolorallocate($image,169,100,130));
ob_start();imagepng($image);$png=ob_get_clean();$state=HybridCms\Media\state($s);
HybridCms\Media\storeBytes($s,$png,'new.png',['revision'=>$state['revision'],'alt_text'=>'New synthetic image','creator'=>'Test','license'=>'CC0'],str_repeat('3',32));
""")
    incoming=root/"incoming.zip";incoming_info=export(git,incoming);assert incoming_info["fingerprint"]!=fingerprint
    proof=cli(proof_site,"prove-restore",incoming,"--confirm-disposable")
    assert proof["restored_fingerprint"]==incoming_info["fingerprint"]
    cli(host,"prove-restore",incoming,"--confirm-disposable",expected=1)
    report={"status":"git_changed_only","base_commit":BASE,"git_commit":HEAD,"base_fingerprint":fingerprint,
        "git_fingerprint":incoming_info["fingerprint"],"online_fingerprint":fingerprint,"automatically_apply":False,
        "verified_git_objects":True,"online_generation":current["generation"],"online_archive_sha256":current["archive_sha256"],
        "online_manifest_sha256":pointer["manifest_sha256"]}
    report_file=root/"report.json";proof_file=root/"proof.json"
    proof_file.write_text(json.dumps(proof))
    def stage(report_value=report,expected=0):
        report_file.write_text(json.dumps(report_value))
        return cli(host,"stage-git-apply",incoming,report_file,proof_file,expected=expected)
    stage({**report,"status":"conflict"},expected=1)
    stage({**report,"verified_git_objects":False},expected=1)
    stage({**report,"online_manifest_sha256":"f"*64},expected=1)
    proof_file.write_text(json.dumps({**proof,"restored_fingerprint":"e"*64}));stage(expected=1)
    proof_file.write_text(json.dumps(proof));assert not (host/"var/git-sync-apply").exists()
    # Existing unreferenced path collision is never overwritten; DB remains the baseline.
    with zipfile.ZipFile(incoming) as z:
        manifest=json.loads(z.read("manifest.json"))
        new_path=next(x["path"] for x in manifest["files"] if x["path"].startswith("media/"+"3"*32+"/"))
    php(host,r"require_once 'app/starter.php';starterStorage()->writeMediaFile($argv[1],'collision');","--",new_path)
    collision=stage()
    assert collision["status"]=="planned"
    cli(host,"apply-git-plan",collision["id"],collision["confirmation"],"--maintenance-owner-verified",expected=1)
    assert_fingerprint(host,fingerprint,root/"collision-check.zip")
    assert (host/"var"/new_path).read_bytes()==b"collision"
    failed_plan=host/"var/git-sync-apply"/collision["id"]
    assert (failed_plan/"rollback.zip").is_file()
    php(host,r"require_once 'app/starter.php';starterStorage()->deleteMediaFile($argv[1]);","--",new_path)
    plan=stage()
    assert_fingerprint(host,fingerprint,root/"pre-apply.zip")
    cli(host,"apply-git-plan",plan["id"],plan["confirmation"],expected=1)
    cli(host,"apply-git-plan",plan["id"],"f"*64,"--maintenance-owner-verified",expected=1)
    applied=cli(host,"apply-git-plan",plan["id"],plan["confirmation"],"--maintenance-owner-verified")
    assert applied["status"]=="applied" and applied["fingerprint"]==incoming_info["fingerprint"] and applied["old_media_retained"]
    assert_fingerprint(host,incoming_info["fingerprint"],root/"post-apply.zip")
    assert (host/"var/media"/("2"*32)).is_dir(),"Removed old referenced media must be retained for rollback"
    assert (host/"var/media"/("3"*32)).is_dir()
    assert cli(host,"status")["baseline"]["commit"]==HEAD
    rolled=cli(host,"rollback-git-plan",plan["id"],plan["confirmation"],"--maintenance-owner-verified")
    assert rolled["status"]=="rolled_back" and rolled["fingerprint"]==fingerprint
    assert_fingerprint(host,fingerprint,root/"post-rollback.zip")
    assert cli(host,"status")["baseline"]["commit"]==BASE
    assert php(host,"require_once 'app/starter.php';echo starterStorage()->passwordVersion();")==password_version
    assert (host/"var/private-inbox-sentinel.txt").read_text()=="PRIVATE_INBOX_FIXTURE"
    assert (failed_plan/"rollback.zip").is_file(),"Failed proof retained"
    stale=stage()
    php(host,r"require_once 'app/starter.php';$s=starterStorage();$p=$s->editorPage(1);$s->save(1,(int)$p['version'],array_replace($p,['body'=>'Concurrent editorial change','status'=>'published']));")
    cli(host,"apply-git-plan",stale["id"],stale["confirmation"],"--maintenance-owner-verified",expected=1)
    assert php(host,"require_once 'app/starter.php';echo starterStorage()->publicPage('fixture')['body'];")=="Concurrent editorial change"
    # Same native path with different digest cannot be approved even before staging.
    php(host,r"""
require_once 'app/git-sync-apply.php';
$old=['backup'=>['schema_version'=>3,'settings'=>['site_name'=>'a'],'data'=>[]],'files'=>[['path'=>'x','sha256'=>'a','size'=>1]]];
$new=$old;$new['files'][0]['sha256']='b';
try{HybridCms\GitSync\checkCompatibleNative($old,$new);throw new LogicException('Collision accepted');}catch(RuntimeException $e){if($e instanceof LogicException)throw $e;}
""")
    # Optional storage availability must be established before a replacement.
    php(host,r"""
require_once 'app/git-sync-apply.php';
$old=['backup'=>['schema_version'=>3,'settings'=>['site_name'=>'a'],'data'=>['calculator_state'=>[]]],'files'=>[]];
$new=$old;$new['backup']['data']['calculator_state']=[['id'=>1,'state'=>['revision'=>0,'definitions'=>[]]]];
try{HybridCms\GitSync\checkCompatibleNative($old,$new);throw new LogicException('Optional schema difference accepted');}catch(RuntimeException $e){if($e instanceof LogicException)throw $e;}
""")
    print(f"{DRIVER}: exact cross-driver isolated proof, independent report/ZIP guard, conflict rejection, exclusive media collision rollback, exact successful apply/rollback, auth/inbox preserved, stale editorial guard")
