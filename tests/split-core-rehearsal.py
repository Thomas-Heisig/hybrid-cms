#!/usr/bin/env python3
"""Offline full-Core rehearsal, with real PHP HTTP on an ephemeral loopback port.

Requires two locally available, independently approved immutable Git commits
and Python/PHP. No real website or user data is opened.
"""
from pathlib import Path
import argparse, tempfile, subprocess, importlib.util, os, json, shutil
repo=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser(description=__doc__)
parser.add_argument("--from",dest="old",required=True)
parser.add_argument("--to",dest="new",required=True)
args=parser.parse_args()
spec=importlib.util.spec_from_file_location('auto',repo/'tools/split-core-autoupdate.py');a=importlib.util.module_from_spec(spec);spec.loader.exec_module(a)
old=args.old;new=args.new
assert a.update.SHA.fullmatch(old) and a.update.SHA.fullmatch(new), "Use exact source and target commits."
a.update.git(repo,"merge-base","--is-ancestor",old,new)
manifest=a.update.program_document_bytes(new,a.update.entry_info(repo,a.update.upstream_tree(repo,new,True)))
hook='''from pathlib import Path
import os,json,sys,subprocess,socket,urllib.request,time
action,label,root,commit=sys.argv[1:]
root=Path(root);owner=Path(__file__).parent
gate=owner/'gate';mode=gate.read_text() if gate.exists() else 'open'
if action=='stop':gate.write_text('stopped')
elif action=='stopped':assert mode=='stopped'
elif action=='start':
 assert mode=='stopped';gate.write_text('restricted')
elif action=='healthy':
 assert mode=='restricted'
 assert json.loads((root/'release-manifest.json').read_text())['coreSourceCommit']==commit
 with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
 env={**os.environ,'CMS_INSTANCE_ROOT':str(root)}
 with open(owner/'php.log','ab') as log:
  server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=log,stderr=log)
  try:
   u=f'http://127.0.0.1:{port}'
   for _ in range(50):
    try:
     with urllib.request.urlopen(u+'/health.php',timeout=2) as r:assert json.load(r)['status']=='ok'
     break
    except OSError:time.sleep(.12)
   else:raise RuntimeError('health')
   with urllib.request.urlopen(u+'/index.php',timeout=10) as r:
    assert r.status==200 and 'Hybrid CMS' in r.read().decode()
   with urllib.request.urlopen(u+'/login.php',timeout=10) as r:assert r.status==200
  finally:server.terminate();server.wait(timeout=10)
 if (owner/'fail').exists() and commit==(owner/'fail').read_text():raise RuntimeError('deliberate health failure after real HTTP verification')
elif action=='open':
 assert mode=='restricted';gate.write_text('open')
elif action!='protected-storage':raise ValueError(action)
print(json.dumps({'ok':True,'site':label,'action':action,'commit':commit}))
'''
with tempfile.TemporaryDirectory(prefix='actual-core-rehearsal-') as tmp:
 t=Path(tmp);base=t/'base'
 subprocess.run(['python3' if os.name!='nt' else 'python',str(repo/'tools/build-split-distribution.py'),str(base),'--ref',old,'--demo'],check=True)
 env={**os.environ,'CMS_INSTANCE_ROOT':str(base)}
 subprocess.run(['php',str(base/'core/bin/initialize-split-databases.php'),str(base)],check=True,env=env)
 subprocess.run(['php',str(base/'core/bin/initialize-site.php')],check=True,env=env,cwd=base)
 (base/'private/config/fixture.txt').write_text('synthetic only')
 for label,failed in [('success',False),('rollback',True)]:
  site=t/label;shutil.copytree(base,site);op=t/(label+'-operator');op.mkdir(mode=0o700)
  adapter=op/'host.py';adapter.write_text(hook);adapter.chmod(0o600)
  if failed:(op/'fail').write_text(new)
  data={'schema':1,'site':label,'root':str(site),'mode':'apply','approved':{'commit':new,'manifest_sha256':a.update.digest(manifest)},'hook':{'file':'host.py','sha256':a.update.digest(adapter.read_bytes())},'encrypted_private_storage':True}
  result=a.run_release(op,site,data,repo,new)
  print(label,result,flush=True)
  assert result['status']==('rolled-back' if failed else 'applied'), (result, (op/'php.log').read_text() if (op/'php.log').exists() else '')
  assert a.update.read_pin(site)[1]['coreSourceCommit']==(old if failed else new)
  assert (site/'private/config/fixture.txt').read_text()=='synthetic only'
  assert (op/'runs'/(label+'-'+new)/'backup'/'private/config/fixture.txt').read_text()=='synthetic only'
  assert (op/'gate').read_text()=='open'
print('Full real Core rehearsal: old to new Main, real PHP HTTP health/home/login and full backup, deliberate health failure rolls back old program and checks real HTTP again.')
