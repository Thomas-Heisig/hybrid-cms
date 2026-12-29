#!/usr/bin/env python3
"""Isolated CLI/HTTP background queue lifecycle, safety, lease and fencing tests."""
import hashlib
import json
import os
import pathlib
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

PROJECT=pathlib.Path(__file__).resolve().parents[1]
PHP=os.environ.get("PHP_BINARY","php")


def require(condition,message):
    if not condition: raise AssertionError(message)


def php(args,env,expected=0):
    proc=subprocess.run([PHP,*args],env=env,capture_output=True,text=True)
    require(proc.returncode==expected,(proc.returncode,proc.stdout,proc.stderr))
    return proc.stdout.strip()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None


with tempfile.TemporaryDirectory(prefix="cms-background-jobs-") as temp:
    work=pathlib.Path(temp); root=work/"instance"; config=root/"content-data"/"site-config";config.mkdir(parents=True)
    state=root/"private"/"state";state.mkdir(parents=True);sessions=work/"sessions";sessions.mkdir()
    site={"schema_version":1,"site_id":"jobs-test","site_key":"jobs-test","site_name":"Jobs Test","language":"de"}
    (config/"site.json").write_text(json.dumps(site),encoding="utf-8")
    env=dict(os.environ,CMS_INSTANCE_ROOT=str(root),CMS_BOOTSTRAP_PASSWORD="Isolated-Admin-Password-Only-Test")
    bins=PROJECT/"core"/"bin";runtime=PROJECT/"core"/"app"/"split-runtime.php";jobs=PROJECT/"core"/"app"/"split-background-jobs.php"
    worker=bins/"background-worker.php";queue=state/"background-jobs.sqlite";cms=state/"cms.sqlite";content=state/"content.sqlite"
    php([str(bins/"initialize-split-databases.php"),str(root)],env)
    php([str(bins/"initialize-site.php")],env);php([str(bins/"bootstrap-admin.php"),"jobs-admin","Admin"],env)
    with sqlite3.connect(cms) as db: admin=db.execute("SELECT user_id FROM cms_users WHERE login_name='jobs-admin'").fetchone()[0]
    editor=php(["-r","require $argv[1];echo splitCreateUser('jobs-editor','Editor','','Isolated-Editor-Password-Only-Test','editor',$argv[2]);",str(runtime),admin],env)
    for uid,name in [(admin,"jobs-fixture-admin"),(editor,"jobs-fixture-editor")]:
        php(["-d",f"session.save_path={sessions}","-d","session.use_strict_mode=0","-r","require $argv[1];session_id($argv[2]);session_start();"
             "$q=splitCmsDatabase()->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?');$q->execute([$argv[3]]);"
             "$_SESSION=['split_admin_user_id'=>$argv[3],'split_password_version'=>hash('sha256',$q->fetchColumn()),'split_last_activity'=>time(),'csrf'=>str_repeat('b',64)];session_write_close();",str(runtime),name,uid],env)
    require(json.loads(php([str(worker)],env))["status"]=="disabled" and not queue.exists(),"disabled worker activated queue")
    require(json.loads(php([str(worker),"--status"],env))["configured"] is False and not queue.exists(),"status created queue")
    php([str(worker),"--command=touch"],env,2)
    # Synthetic local manifest; never run or inspect an actual production instance.
    dummy_paths=["core/app/split-runtime.php","core/bin/initialize-split-databases.php","core/database/schema/content-v5.sql","public/index.php","public/admin.php","public/.htaccess"]
    files={}
    for relative in dummy_paths:
        p=root/relative;p.parent.mkdir(parents=True,exist_ok=True);data=b"synthetic program fixture, never executed\n";p.write_bytes(data);files[relative]={"sha256":hashlib.sha256(data).hexdigest(),"bytes":len(data)}
    commit="a"*40
    release={"coreVersion":None,"coreSourceRepository":"https://github.com/Thomas-Heisig/hybrid-cms","coreSourceCommit":commit,"contentDataVersion":None,"schemaVersion":5}
    manifest={"format":"hybrid-cms-split-program","source_commit":commit,"schema_version":5,"files":files}
    (root/"release-manifest.json").write_text(json.dumps(release));mfile=root/"split-program-manifest.json";mfile.write_text(json.dumps(manifest))
    before_content=hashlib.sha256(content.read_bytes()).digest();before_site=(config/"site.json").read_bytes()
    with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
    server=subprocess.Popen([PHP,"-d",f"session.save_path={sessions}","-S",f"127.0.0.1:{port}","-t",str(PROJECT/"public")],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(NoRedirect());ui="admin-background-jobs.php"
    def req(path=ui,fields=None,session=None):
        headers={}
        if session:headers["Cookie"]="PHPSESSID="+session
        data=urllib.parse.urlencode(fields).encode() if fields is not None else None
        if data is not None:headers["Content-Type"]="application/x-www-form-urlencoded"
        try:response=opener.open(urllib.request.Request(f"http://127.0.0.1:{port}/"+path,data=data,headers=headers),timeout=10)
        except urllib.error.HTTPError as error:response=error
        with response:return response.status,response.read().decode()
    def action(action,**fields):return req(fields={"action":action,"csrf":"b"*64,**fields},session="jobs-fixture-admin")[0]
    def current(kind,status=None):
        sql="SELECT job_id,status,attempt FROM jobs WHERE kind=?";args=[kind]
        if status:sql+=" AND status=?";args.append(status)
        with sqlite3.connect(queue) as db:return db.execute(sql+" ORDER BY rowid DESC LIMIT 1",args).fetchone()
    def run_worker(limit=1,expected=0):return json.loads(php([str(worker),f"--limit={limit}"],env,expected))
    def claim(now):return json.loads(php(["-r","require $argv[1];require $argv[2];echo json_encode(splitJobsClaim(splitJobsDatabase(),splitSiteConfig()['site_id'],(int)$argv[3]),JSON_THROW_ON_ERROR);",str(runtime),str(jobs),str(now)],env))
    def finish(job,now):
        return json.loads(php(["-r","require $argv[1];require $argv[2];echo json_encode(splitJobsFinish(splitJobsDatabase(),splitSiteConfig()['site_id'],json_decode($argv[3],true,8,JSON_THROW_ON_ERROR),splitJobResult(true,'ok'),(int)$argv[4]),JSON_THROW_ON_ERROR);",str(runtime),str(jobs),json.dumps(job),str(now)],env))
    try:
        for _ in range(60):
            try:
                code,_=req();require(code==303,"public queue accessible");break
            except urllib.error.URLError:time.sleep(.1)
        else:raise AssertionError("Fixture server unavailable")
        require(req(session="jobs-fixture-editor")[0]==403,"editor can administer queue")
        code,body=req(session="jobs-fixture-admin");require(code==200 and "nicht eingerichtet" in body and not queue.exists(),"view activated queue")
        require(req(fields={"action":"enable","csrf":"wrong"},session="jobs-fixture-admin")[0]==403 and not queue.exists(),"CSRF bypass")
        require(action("enqueue",kind="runtime-capabilities")==400,"worker queued before activation")
        require(action("enable")==303 and queue.is_file(),"explicit activation failed")
        if os.name!="nt":require(queue.stat().st_mode&0o077==0,"queue DB permissions not private")
        require(req("private/state/background-jobs.sqlite")[0]==404,"queue DB reachable through docroot")
        require(action("enqueue",kind="sh -c whoami")==400,"arbitrary command accepted")
        for kind in ("runtime-capabilities","program-integrity","database-health"):
            require(action("enqueue",kind=kind)==303,"allowed job rejected")
        require(action("enqueue",kind="runtime-capabilities")==400,"duplicate active job admitted")
        before_cms=hashlib.sha256(cms.read_bytes()).digest()
        report=run_worker(3);require(report["completed"]==3 and report["failed"]==0,report)
        require(hashlib.sha256(cms.read_bytes()).digest()==before_cms,"worker modified account/audit database")
        require(req(session="jobs-fixture-admin")[0]==200,"result view failed")
        _,body=req(session="jobs-fixture-admin");require("Prüfung erfolgreich" in body and "Bestätigte Programmdateien" in body and "lease_token" not in body,"results absent or token leaked")
        # Failure and explicit bounded retries; a malformed manifest must not read private input.
        manifest_bad=json.loads(json.dumps(manifest));manifest_bad["files"]["private/state/cms.sqlite"]={"sha256":"0"*64,"bytes":0};mfile.write_text(json.dumps(manifest_bad))
        require(action("enqueue",kind="program-integrity")==303,"enqueue failure fixture")
        failed_id=current("program-integrity","queued")[0]
        for attempt in (1,2,3):
            report=run_worker(expected=1);require(report["jobs"][0]["result"]=="manifest-invalid","private manifest path admitted")
            with sqlite3.connect(queue) as db:require(db.execute("SELECT status,attempt FROM jobs WHERE job_id=?",(failed_id,)).fetchone()==("failed",attempt),"failed attempt not retained")
            if attempt<3:require(action("retry",job_id=failed_id,attempt=str(attempt))==303,"explicit retry failed")
        require(action("retry",job_id=failed_id,attempt="3")==400,"retry limit bypass")
        mfile.write_text(json.dumps(manifest))
        # An actually running claim blocks a second worker. Expiry is visible without a write.
        require(action("enqueue",kind="runtime-capabilities")==303,"enqueue lease fixture")
        live=claim(int(time.time()));require(live is not None,"worker failed to claim")
        require(claim(int(time.time())) is None,"concurrent site lease admitted")
        # Test expiry/restart by shortening only the synthetic lease, not sleeping 180s.
        with sqlite3.connect(queue) as db:db.execute("UPDATE jobs SET lease_until=? WHERE job_id=?",(int(time.time())-1,live["job_id"]))
        _,body=req(session="jobs-fixture-admin");require("Unterbrochen / Lease abgelaufen" in body,"expired worker not surfaced")
        require(action("retry",job_id=live["job_id"],attempt="1")==303,"expired job restart failed")
        renewed=claim(int(time.time()));require(renewed["job_id"]==live["job_id"] and renewed["attempt"]==2 and renewed["lease_token"]!=live["lease_token"],"fence did not advance")
        require(finish(live,int(time.time())) is False,"stale worker completed a restarted job")
        require(finish(renewed,int(time.time())) is True,"current worker rejected")
        with sqlite3.connect(queue) as db:
            require(db.execute("SELECT status,result_code FROM job_attempts WHERE job_id=? ORDER BY attempt",(live["job_id"],)).fetchall()==[("failed","lease-expired"),("succeeded","ok")],"attempt history lost")
        # Pause prevents claims but does not erase the queue. Cancel is pending-only.
        require(action("enqueue",kind="database-health")==303,"enqueue pause fixture")
        pending=current("database-health","queued")[0]
        require(action("pause")==303 and run_worker()["status"]=="disabled","paused queue still processed")
        require(current("database-health","queued")[0]==pending,"pause removed pending job")
        require(action("cancel",job_id=pending,attempt="0")==303,"pending cancel failed")
        require(action("retry",job_id=pending,attempt="0")==400,"cancelled job retried")
        require(action("remove",job_id=failed_id,attempt="3")==400,"cleanup without confirmation accepted")
        require(action("remove",job_id=failed_id,attempt="3",confirm="1")==303,"confirmed cleanup failed")
        with sqlite3.connect(queue) as db:require(db.execute("SELECT COUNT(*) FROM job_attempts WHERE job_id=?",(failed_id,)).fetchone()[0]==0,"confirmed cleanup did not remove own attempts")
        require(hashlib.sha256(content.read_bytes()).digest()==before_content and (config/"site.json").read_bytes()==before_site,"job processing modified content or config")
        print("Background jobs: disabled default, explicit activation, authenticated CSRF operations, fixed read-only checks, manifest path rejection, bounded retries, one claim, lease expiry/fencing, pause/cancel/history/cleanup and unchanged content/accounts passed.")
    finally:
        server.terminate()
        try:server.wait(timeout=5)
        except subprocess.TimeoutExpired:server.kill();server.wait()
