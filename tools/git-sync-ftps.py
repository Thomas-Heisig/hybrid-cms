#!/usr/bin/env python3
"""Read only the private, fixed outbox via certificate-verified FTPS; no Git writes."""
import argparse, ftplib, hashlib, json, os, re, ssl, subprocess, tempfile, tarfile, time
from pathlib import Path

FORMAT="hybrid-cms-git-sync-v1"
OID=re.compile(r"[a-f0-9]{40}\Z")
HASH=re.compile(r"[a-f0-9]{64}\Z")
GEN=re.compile(r"[a-f0-9]{32}\Z")
MAX_ARCHIVE=2_100_000_000
PROGRAM_PATHS=("public/index.php","public/admin.php","public/media.php","app/starter.php","app/storage.php","app/media.php","app/backup.php","app/backup-zip.php","app/backup-media-recovery.php","app/git-sync.php","app/git-sync-jobs.php","bin/git-sync.php")

def demand(condition):
    if not condition: raise ValueError("Invalid or incomplete synchronization evidence")

def read_limited(ftp,path,limit):
    result=bytearray()
    def consume(chunk):
        demand(len(result)+len(chunk)<=limit)
        result.extend(chunk)
    ftp.retrbinary("RETR "+path,consume,blocksize=65536)
    return bytes(result)

def remote_json(ftp,path):
    raw=read_limited(ftp,path,16384)
    value=json.loads(raw)
    demand(isinstance(value,dict))
    return raw,value

def local_environment():
    return {key:value for key,value in os.environ.items() if not key.startswith("FTP_") and key!="ALFAHOSTING"}

def git_native_fingerprint(repo, commit, relative, directory, php, tool_repo=None):
    tool_repo=repo if tool_repo is None else tool_repo
    demand(OID.fullmatch(commit) and re.fullmatch(r"[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*",relative))
    resolved=subprocess.check_output(["git","-C",str(repo),"rev-parse","--verify",commit+"^{commit}"],text=True,env=local_environment()).strip()
    demand(resolved==commit)
    folder=Path(directory)/commit
    folder.mkdir()
    with tempfile.TemporaryFile() as output:
        subprocess.run(["git","-C",str(repo),"archive",commit,relative],stdout=output,stderr=subprocess.DEVNULL,check=True,timeout=300,env=local_environment())
        output.seek(0)
        with tarfile.open(fileobj=output) as archive:
            members=archive.getmembers()
            demand(all(member.isfile() or member.isdir() for member in members))
            archive.extractall(folder,members=members,filter="data")
    result=subprocess.run([php,str(tool_repo/"bin/git-sync.php"),"fingerprint-native",str(folder/relative)],
                          stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,text=True,check=True,timeout=900,env=local_environment())
    return json.loads(result.stdout)["fingerprint"]

def program_inventory(ftp,repo,commit):
    demand(OID.fullmatch(commit))
    resolved=subprocess.check_output(["git","-C",str(repo),"rev-parse","--verify",commit+"^{commit}"],
                                     text=True,env=local_environment()).strip()
    demand(resolved==commit)
    rows=[]
    for path in PROGRAM_PATHS:
        try:
            expected=subprocess.check_output(["git","-C",str(repo),"show",commit+":"+path],
                                             stderr=subprocess.DEVNULL,timeout=30,env=local_environment())
            size=ftp.size(path)
            demand(type(size) is int and 0<size<=1_000_000 and 0<len(expected)<=1_000_000)
            payload=read_limited(ftp,path,1_000_000)
            demand(len(payload)==size and ftp.size(path)==size)
            state="matching" if hashlib.sha256(payload).digest()==hashlib.sha256(expected).digest() else "different"
        except (ValueError,ftplib.error_perm,subprocess.CalledProcessError):
            state="unconfirmed"
        rows.append({"path":path,"status":state})
    status="matching_sample" if all(row["status"]=="matching" for row in rows) else "different" if any(row["status"]=="different" for row in rows) else "incomplete"
    return {"scope":"fixed allowlist sample, not full deployment proof","expected_program_commit":commit,"status":status,"files":rows}

def program():
    p=argparse.ArgumentParser()
    p.add_argument("--root",required=True)
    p.add_argument("--baseline-commit",required=True)
    p.add_argument("--baseline-fingerprint",required=True)
    p.add_argument("--git-commit",required=True)
    p.add_argument("--git-fingerprint",required=True)
    p.add_argument("--php",default="php")
    p.add_argument("--native-path",default="content/cms/native")
    p.add_argument("--git-repo",type=Path,help="Private project checkout; PHP and FTP tools remain in the reviewed tool checkout.")
    p.add_argument("--program-commit",help="Optional separate fixed program file comparison against exact Git commit.")
    a=p.parse_args()
    demand(re.fullmatch(r"/[A-Za-z0-9][A-Za-z0-9._-]{0,80}",a.root) and ".." not in a.root)
    for value,regex in [(a.baseline_commit,OID),(a.git_commit,OID),(a.baseline_fingerprint,HASH),(a.git_fingerprint,HASH)]:demand(regex.fullmatch(value))
    tool_repo=Path(__file__).resolve().parents[1]
    repo=a.git_repo.resolve() if a.git_repo else tool_repo
    if a.program_commit:demand(OID.fullmatch(a.program_commit))
    demand(subprocess.run(["git","-C",str(repo),"merge-base","--is-ancestor",a.baseline_commit,a.git_commit],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env=local_environment()).returncode==0)
    with tempfile.TemporaryDirectory(prefix="cms-git-baseline-") as baseline_dir:
        baseline_actual=git_native_fingerprint(repo,a.baseline_commit,a.native_path,baseline_dir,a.php,tool_repo)
        git_actual=baseline_actual if a.git_commit==a.baseline_commit else git_native_fingerprint(repo,a.git_commit,a.native_path,baseline_dir,a.php,tool_repo)
        demand(baseline_actual==a.baseline_fingerprint and git_actual==a.git_fingerprint)
    host=os.environ["FTP_SERVER"];port=int(os.environ.get("FTP_PORT","21"))
    demand(re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}",host) and 1<=port<=65535)
    with ftplib.FTP_TLS(context=ssl.create_default_context(),timeout=30) as ftp,tempfile.TemporaryDirectory(prefix="cms-git-sync-") as directory:
        ftp.connect(host,port)
        ftp.auth()
        ftp.login(os.environ["FTP_USERNAME"],os.environ["FTP_PASSWORD"])
        ftp.prot_p()
        ftp.cwd(a.root);demand(ftp.pwd()==a.root)
        ftp.cwd("var/git-sync-outbox");demand(ftp.pwd()==a.root+"/var/git-sync-outbox")
        pointer_raw,pointer=remote_json(ftp,"current.json")
        demand(pointer.get("format")==FORMAT and isinstance(pointer.get("generation"),str) and GEN.fullmatch(pointer["generation"]))
        gen=pointer["generation"]
        raw,manifest=remote_json(ftp,gen+"/manifest.json")
        demand(hashlib.sha256(raw).hexdigest()==pointer.get("manifest_sha256"))
        demand(manifest.get("format")==FORMAT and manifest.get("generation")==gen and manifest.get("baseline_commit")==a.baseline_commit and manifest.get("baseline_fingerprint")==a.baseline_fingerprint)
        size=manifest.get("archive_size")
        demand(type(size) is int and 0<size<=MAX_ARCHIVE and isinstance(manifest.get("archive_sha256"),str) and HASH.fullmatch(manifest["archive_sha256"]))
        ftp.voidcmd("TYPE I");demand(ftp.size(gen+"/native.zip")==size)
        target=Path(directory)/"native.zip";m=Path(directory)/"manifest.json";m.write_bytes(raw)
        digest=hashlib.sha256();received=0;deadline=time.monotonic()+900
        fd=os.open(target,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
        with os.fdopen(fd,"wb") as file:
            def consume(chunk):
                nonlocal received
                received+=len(chunk);demand(received<=size and time.monotonic()<=deadline);digest.update(chunk);file.write(chunk)
            ftp.retrbinary("RETR "+gen+"/native.zip",consume,blocksize=65536)
        demand(received==size and digest.hexdigest()==manifest["archive_sha256"])
        demand(read_limited(ftp,"current.json",16384)==pointer_raw and read_limited(ftp,gen+"/manifest.json",16384)==raw)
        # Revalidate using the native CMS archive validator and compare the explicit common baseline.
        cmd=[a.php,str(Path(__file__).resolve().parents[1]/"bin/git-sync.php"),"plan",str(target),str(m),
             a.baseline_commit,a.baseline_fingerprint,a.git_commit,a.git_fingerprint]
        result=subprocess.run(cmd,capture_output=True,text=True,timeout=900,check=True,env=local_environment())
        report=json.loads(result.stdout)
        demand(report.get("automatically_apply") is False)
        report.update({"verified_git_objects":True,"online_generation":gen,"online_manifest_sha256":pointer["manifest_sha256"],"online_archive_sha256":manifest["archive_sha256"]})
        if a.program_commit:
            ftp.cwd(a.root);demand(ftp.pwd()==a.root)
            report["program_inventory"]=program_inventory(ftp,repo,a.program_commit)
        print(json.dumps(report,indent=2))
if __name__=="__main__":
    try: program()
    except Exception:
        # Never log host errors, credential variables, server paths or data.
        raise SystemExit("Read-only FTPS comparison incomplete; no Git or live changes.")
