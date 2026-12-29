#!/usr/bin/env python3
"""Synthetic project-catalog HTTP fixture: no actual GitHub, apps, tokens or deployments."""
import json, os, pathlib, re, socket, sqlite3, subprocess, tempfile, time, urllib.error, urllib.parse, urllib.request
from contextlib import closing
from datetime import datetime, timezone
PROJECT=pathlib.Path(__file__).resolve().parents[1]
PHP=os.environ.get('PHP_BINARY','php')
def require(ok,message):
    if not ok: raise AssertionError(message)
def php(args,env): return subprocess.run([PHP,*args],env=env,check=True,capture_output=True,text=True).stdout.strip()
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None
with tempfile.TemporaryDirectory(prefix='cms-project-fixture-') as work:
    temp=pathlib.Path(work);root=temp/'instance';config=root/'content-data'/'site-config';config.mkdir(parents=True)
    state=root/'private'/'state';state.mkdir(parents=True);pc=root/'private'/'config';pc.mkdir();sessions=temp/'sessions';sessions.mkdir()
    (config/'site.json').write_text(json.dumps({'schema_version':1,'site_id':'project-test','site_key':'project-test','site_name':'Project test','language':'de','public_base_url':'https://example.test/'}),encoding='utf-8')
    env=dict(os.environ,CMS_INSTANCE_ROOT=str(root),CMS_BOOTSTRAP_PASSWORD='Fixture-Only-Admin-Password')
    bins=PROJECT/'core'/'bin';runtime=PROJECT/'core'/'app'/'split-runtime.php'
    php([str(bins/'initialize-split-databases.php'),str(root)],env);php([str(bins/'initialize-site.php')],env);php([str(bins/'bootstrap-admin.php'),'project-admin','Admin'],env)
    with closing(sqlite3.connect(state/'cms.sqlite')) as db: admin=db.execute("SELECT user_id FROM cms_users WHERE login_name='project-admin'").fetchone()[0]
    editor=php(['-r',"require $argv[1]; echo splitCreateUser('project-editor','Editor','','Fixture-Only-Editor-Password','editor',$argv[2]);",str(runtime),admin],env)
    for uid,name in [(admin,'project-fixture-admin'),(editor,'project-fixture-editor')]:
        php(['-d',f'session.save_path={sessions}','-d','session.use_strict_mode=0','-r',"require $argv[1];session_id($argv[2]);session_start();$q=splitCmsDatabase()->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?');$q->execute([$argv[3]]);$_SESSION=['split_admin_user_id'=>$argv[3],'split_password_version'=>hash('sha256',$q->fetchColumn()),'split_last_activity'=>time(),'csrf'=>str_repeat('b',64)];session_write_close();",str(runtime),name,uid],env)
    with socket.socket() as sock: sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server=subprocess.Popen([PHP,'-d',f'session.save_path={sessions}','-S',f'127.0.0.1:{port}','-t',str(PROJECT/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(NoRedirect())
    try:
        def http(path,fields=None,session=None):
            headers={'Cookie':'PHPSESSID='+session} if session else {};data=urllib.parse.urlencode(fields).encode() if fields is not None else None
            try:r=opener.open(urllib.request.Request(f'http://127.0.0.1:{port}'+path,data=data,headers=headers),timeout=15)
            except urllib.error.HTTPError as e:r=e
            with r:return r.status,r.read().decode('utf-8'),r.headers
        for _ in range(80):
            try:
                require(http('/projects.php')[0]==404,'unconfigured catalog should be unavailable');break
            except urllib.error.URLError:time.sleep(.1)
        else:raise AssertionError('fixture server unavailable')
        require(http('/admin-projects.php')[0]==303,'anonymous admin')
        require(http('/admin-projects.php',session='project-fixture-editor')[0]==403,'editor admin')
        empty=http('/admin-projects.php',session='project-fixture-admin');require(empty[0]==200 and 'Kein Projekt freigegeben' in empty[1],'unconfigured admin')
        require('href="admin-projects.php"' in empty[1],'unconfigured admin nav link missing')
        registry=pc/'project-deployments.json';now=datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
        def item(id,access,status):return {'id':id,'repository':'TrustedOwner/private-'+id,'branch':'main','approved_commit':'a'*40,'deployed_commit':'a'*40 if status=='verified' else None,'launch_url':'/projekte/'+id+'/','access':access,'status':status,'verified_at':now if status=='verified' else None}
        own={'id':'own-app','source_type':'local-package','package_kind':'directory','package_id':'own-release-1','approved_sha256':'c'*64,'deployed_sha256':'c'*64,'launch_url':'https://example.test/projekte/own-app/','access':'separate-auth','status':'verified','verified_at':now}
        link={'id':'external-tool','source_type':'external','approved_host':'external.example','launch_url':'https://external.example/tools/','access':'public','status':'verified','verified_at':now}
        zipapp=dict(own,id='zip-app',package_kind='zip',package_id='zip-release-1',launch_url='/projekte/zip-app/')
        allowed={'schema_version':1,'site_id':'project-test','owner':'TrustedOwner','projects':[item('public-tool','public','verified'),item('private-tool','separate-auth','verified'),item('pending-tool','public','pending'),own,link,zipapp]}
        def write(data):registry.write_text(json.dumps(data),encoding='utf-8');registry.chmod(0o600)
        write(allowed)
        require(http('/projects.php')[0]==404,'no auto listing')
        def form(id,listed='1',**changes):
            code,page,_=http('/admin-projects.php',session='project-fixture-admin');require(code==200,'admin catalog unavailable')
            revision=re.search(r'name="revision" value="([a-f0-9]{64})"',page).group(1)
            fields={'action':'save','id':id,'revision':revision,'csrf':'b'*64,'title':'Public project' if id=='public-tool' else 'Private project','summary':'Example description','category':'Tools','listed':listed};fields.update(changes);return fields
        original=registry.read_bytes()
        require(http('/admin-projects.php',form('public-tool',csrf='bad'),session='project-fixture-admin')[0]==403,'CSRF bypass')
        require(http('/admin-projects.php',form('private-tool'),session='project-fixture-admin')[0]==400,'private listing accepted')
        require(http('/admin-projects.php',form('pending-tool'),session='project-fixture-admin')[0]==400,'unverified listing accepted')
        require(http('/admin-projects.php',form('own-app'),session='project-fixture-admin')[0]==400,'private local package listed')
        require(http('/admin-projects.php',form('own-app',listed='0'),session='project-fixture-admin')[0]==303,'local package metadata failed')
        require(http('/admin-projects.php',form('zip-app',listed='0'),session='project-fixture-admin')[0]==303,'ZIP package metadata failed')
        require(http('/admin-projects.php',form('external-tool',title='External tool'),session='project-fixture-admin')[0]==303,'external link metadata failed')
        require('https://external.example/tools/' in http('/projects.php')[1],'approved external URL invisible')
        require(http('/admin-projects.php',form('external-tool',listed='0'),session='project-fixture-admin')[0]==303,'external unlisting failed')
        require(http('/admin-projects.php',form('public-tool',title='<script>'),session='project-fixture-admin')[0]==400,'markup accepted')
        fields=form('public-tool');require(http('/admin-projects.php',fields,session='project-fixture-admin')[0]==303,'metadata save')
        require(http('/admin-projects.php',fields,session='project-fixture-admin')[0]==400,'stale edit accepted')
        code,body,headers=http('/projects.php');require(code==200 and 'Public project' in body and 'https://example.test/projekte/public-tool/' in body,'public card absent')
        require(all(x not in body for x in ['TrustedOwner','private-public-tool','private-tool','pending-tool','a'*40,'project-deployments.json']),'private operator metadata leaked')
        require(headers.get('Cache-Control')=='no-store','public status cache stale')
        require(http('/projects.php',{'bad':'1'})[0]==405,'public mutation method')
        require(http('/admin-projects.php',form('private-tool',listed='0'),session='project-fixture-admin')[0]==303,'private metadata cannot be saved')
        require(registry.read_bytes()==original,'admin changed operator registry')
        for field,value in [('launch_url','https://evil.example/projekte/public-tool/'),('launch_url','/projekte/public-tool/?token=x'),('branch','dev'),('repository','OtherOwner/repo'),('deployed_commit','b'*40),('access','anything')]:
            altered=json.loads(original);altered['projects'][0][field]=value;write(altered);require(http('/projects.php')[0]==404,'invalid operator metadata published '+field)
        for index,field,value in [(3,'approved_sha256','d'*64),(3,'package_kind','script'),(4,'launch_url','https://evil.example/'),(4,'launch_url','https://external.example/?token=x'),(4,'repository','TrustedOwner/private-tool'),(4,'approved_host','127.0.0.1')]:
            altered=json.loads(original);altered['projects'][index][field]=value;write(altered);require(http('/projects.php')[0]==404,'invalid source metadata published '+field)
        write(allowed)
        # Revocation of operator public access overrides previously listed editorial record, without losing it.
        changed=json.loads(original);changed['projects'][0]['access']='separate-auth';write(changed);require(http('/projects.php')[0]==404,'restricted app still public')
        write(allowed);require(http('/projects.php')[0]==200,'operator restore did not retain editorial record')
        require(http('/admin-projects.php',form('public-tool',listed='0'),session='project-fixture-admin')[0]==303,'unlisting failed')
        require(http('/projects.php')[0]==404,'unlisting not immediate')
        if os.name!='nt':
            registry.chmod(0o644);require(http('/admin-projects.php',session='project-fixture-admin')[0]==503,'nonprivate registry accepted');registry.chmod(0o600)
        if os.name!='nt':
            require((state/'project-catalog.json').stat().st_mode & 0o777==0o600,'state not private')
        print('Project catalog: disabled by default, admin/CSRF/revision, private registry, Git Main, own package, external link, exact host and SHA, private access, public projection and revocation passed.')
    finally:server.terminate();server.wait(timeout=10)
