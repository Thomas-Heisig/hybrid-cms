#!/usr/bin/env python3
"""Real owner HTTP entry point, short queue and CLI worker on a disposable DB."""
import http.cookiejar,json,os,re,socket,subprocess,sys,time
from pathlib import Path
from urllib.request import build_opener,HTTPCookieProcessor,Request
from urllib.parse import urlencode
from urllib.error import HTTPError

ROOT=Path.cwd()
DRIVER=sys.argv[1]
SECRET="Synthetic-owner-login-123456"
BASE="a"*40
PROGRAM="b"*40
DIVERGENT="f"*64
def cmd(*args,expected=0,input=None):
    run=subprocess.run(args,text=True,input=input,capture_output=True,timeout=120,cwd=ROOT)
    assert run.returncode==expected,(run.returncode,run.stderr[-200:])
    return run.stdout.strip()

def php(code,*args):return cmd("php","-r",code,*args)

def cli(*args,expected=0):return json.loads(cmd("php","bin/git-sync.php",*args,expected=expected))

def state():return cli("status")

cmd("php","bin/setup.php","Sync admin fixture",DRIVER)
cmd("php","bin/set-password.php",input=SECRET+"\n"+SECRET+"\n")
seed="""require 'app/starter.php'; starterStorage()->save(0,0,['title'=>'Fixture','slug'=>'fixture','excerpt'=>'Fixture','body'=>'First','type'=>'page','status'=>'published','body_format'=>'plain']);"""
php(seed)
archive=php("""require 'app/starter.php'; require 'app/backup-zip.php'; echo HybridCms\\Backup\\createZipBackup(starterStorage());""")
fingerprint=cli("fingerprint-zip",archive)["fingerprint"]
Path(archive).unlink()
with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
origin=f"http://127.0.0.1:{port}"
server=subprocess.Popen(["php","-S",f"127.0.0.1:{port}","-t","public"],cwd=ROOT,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
def opener():return build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(client,url,fields=None):
    req=Request(origin+url,data=urlencode(fields).encode() if fields is not None else None)
    try:response=client.open(req,timeout=5)
    except HTTPError as error:response=error
    with response:return response.status,response.read().decode("utf-8","replace")
def token(body):
    values=re.findall(r'<input[^>]*name="csrf"[^>]*value="([a-f0-9]{64})"',body)
    assert values,"Missing CSRF token"
    return values[0]
try:
    guest=opener()
    for _ in range(50):
        try:
            code,body=request(guest,"/admin.php?bereich=sicherung");break
        except OSError:time.sleep(.1)
    else:raise AssertionError("Server unavailable")
    assert 'id="git-sync"' not in body
    login_token=token(body)
    base_args={"baseline_commit":BASE,"baseline_fingerprint":fingerprint,"program_commit":PROGRAM,"confirmed":"1"}
    code,_=request(guest,"/admin.php?bereich=sicherung",{"action":"git-sync-baseline","csrf":login_token,**base_args})
    assert code==403 and state()["job"] is None
    owner=opener()
    code,body=request(owner,"/admin.php")
    code,_=request(owner,"/admin.php",{"action":"login","password":SECRET,"csrf":token(body)})
    assert code==200
    code,body=request(owner,"/admin.php?bereich=sicherung")
    assert 'id="git-sync"' in body and "Noch keine gemeinsame Datenbasis" in body
    csrf=token(body)
    def post(action,fields,expected=200,with_token=True):
        payload={"action":"git-sync-"+action,**fields}
        if with_token:payload["csrf"]=csrf
        code,body=request(owner,"/admin.php?bereich=sicherung",payload)
        assert code==expected,(action,code)
        return body
    post("baseline",base_args,403,False)
    assert state()["job"] is None
    post("baseline",{**base_args,"baseline_fingerprint":"bad"},422)
    assert state()["job"] is None
    bad=post("baseline",{**base_args,"baseline_fingerprint":DIVERGENT})
    assert "Wartet auf den CLI-Dienst" in bad
    assert state()["current"] is None and state()["baseline"] is None
    rejected=cli("work",expected=2);assert rejected["status"]=="failed"
    assert state()["current"] is None and state()["baseline"] is None
    failed_receipt=ROOT/"var/git-sync-receipts"/(rejected["id"]+".json")
    assert failed_receipt.is_file()
    body=post("baseline",base_args)
    assert "Wartet auf den CLI-Dienst" in body and state()["current"] is None
    post("baseline",base_args,422) # no second pending job
    completed=cli("work");assert completed["status"]=="ready"
    original=state()["current"];assert original["fingerprint"]==fingerprint and state()["baseline"]["commit"]==BASE
    time.sleep(1.1)
    php("""require 'app/starter.php'; $s=starterStorage();$p=$s->editorPage(1);$s->save(1,(int)$p['version'],array_replace($p,['body'=>'Second','status'=>'published']));""")
    post("export",{"program_commit":PROGRAM,"confirmed":"1"})
    assert state()["current"]["generation"]==original["generation"]
    assert cli("work")["status"]=="ready"
    current=state()["current"];assert current["fingerprint"]!=fingerprint
    post("plan",{"git_commit":BASE,"git_fingerprint":fingerprint,"confirmed":"1"})
    plan=cli("work")
    assert plan["result"]["status"]=="online_changed_review" and plan["result"]["git_values_declared_by_owner"] is True
    post("plan",{"git_commit":PROGRAM,"git_fingerprint":DIVERGENT,"confirmed":"1"})
    plan=cli("work")
    assert plan["result"]["status"]=="conflict" and not plan["result"]["automatically_apply"]
    newest=next(x for x in state()["generations"] if x.get("current"))
    post("retire",{"generation":newest["generation"],"manifest_sha256":newest["manifest_sha256"],"confirmed":"1"})
    assert cli("work",expected=2)["status"]=="failed"
    assert state()["current"]["generation"]==newest["generation"]
    old=next(x for x in state()["generations"] if x["generation"]==original["generation"])
    assert old["ready_receipt"] and not old["current"]
    # Extra unknown private file prevents deletion, and is never removed.
    extra=ROOT/"var/git-sync-outbox"/old["generation"]/"keep-private.txt"
    extra.write_text("KEEP")
    args={"generation":old["generation"],"manifest_sha256":old["manifest_sha256"],"confirmed":"1"}
    post("retire",args)
    assert cli("work",expected=2)["status"]=="failed" and extra.read_text()=="KEEP"
    extra.unlink()
    post("retire",args)
    assert cli("work")["status"]=="ready"
    assert not extra.parent.exists() and failed_receipt.is_file()
    assert state()["current"]["generation"]==newest["generation"]
    # Require explicit cleanup after four successful generations; no auto removal.
    for _ in range(3):
        time.sleep(1.1)
        post("export",{"program_commit":PROGRAM,"confirmed":"1"});assert cli("work")["status"]=="ready"
    before={entry["generation"] for entry in state()["generations"]}
    assert len(before)==4
    post("export",{"program_commit":PROGRAM,"confirmed":"1"})
    assert cli("work",expected=2)["status"]=="failed"
    assert {entry["generation"] for entry in state()["generations"]}==before
    assert failed_receipt.is_file()
    print(f"{DRIVER}: owner/CSRF HTTP, non-blocking queue, exact baseline proof, worker, declared Git conflict, bounded verified retirement, current/newest and failed proof protected")
finally:
    server.terminate();server.wait(timeout=10)
