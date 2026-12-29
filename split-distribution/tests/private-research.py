#!/usr/bin/env python3
"""Private per-content editorial research test."""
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
    article=php(['-r',"require $argv[1];$id=splitCreateDraft('Research fixture','research-fixture','','Public body',$argv[2]);splitPublishDraft($id,$argv[2],1);echo $id;",str(runtime),admin],env)
    other=php(['-r',"require $argv[1];echo splitCreateDraft('Second fixture','second-fixture','','Second body',$argv[2]);",str(runtime),admin],env)
    with socket.socket() as sock: sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server=subprocess.Popen([PHP,'-d',f'session.save_path={sessions}','-S',f'127.0.0.1:{port}','-t',str(PROJECT/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(NoRedirect())
    try:
        def http(path,fields=None,session=None):
            headers={'Cookie':'PHPSESSID='+session} if session else {};data=urllib.parse.urlencode(fields).encode() if fields is not None else None
            try:r=opener.open(urllib.request.Request(f'http://127.0.0.1:{port}'+path,data=data,headers=headers),timeout=15)
            except urllib.error.HTTPError as e:r=e
            with r:return r.status,r.read().decode('utf-8'),r.headers
        route='/admin.php?bearbeiten='+article+'&tab=recherche'
        marker='INTERNAL_RESEARCH_8498'
        for _ in range(80):
            try:
                require(http(route)[0]==303,'anonymous research accessible');break
            except urllib.error.URLError:time.sleep(.1)
        else:raise AssertionError('fixture server unavailable')
        code,page,headers=http('/admin.php?bearbeiten='+article,session='project-fixture-admin')
        require(code==200 and 'tab=recherche' in page,'content-specific research tab missing')
        require('href="admin-content.php" aria-current="page"' in page and 'href="admin.php" aria-current="page"' not in page,'single content navigation not active in editor')
        code,page,headers=http(route,session='project-fixture-editor')
        require(code==200 and 'Research fixture' in page and 'Private Recherche' in page and 'no-store' in headers.get('Cache-Control',''),'editor research tab unavailable')
        fields={'csrf':'b'*64,'revision':'0','notes':marker+' <script>unsafe()</script>','links':'https://example.org/source\njavascript:alert(1)','questions':'Check dates'}
        require(http(route,dict(fields,csrf='bad'),session='project-fixture-editor')[0]==403,'research CSRF bypass')
        require(http(route,fields,session='project-fixture-editor')[0]==303,'private save failed')
        code,page,_=http(route,session='project-fixture-admin')
        require(code==200 and marker in page and '&lt;script&gt;' in page and 'href="https://example.org/source"' in page and 'href="javascript:' not in page,'private note / link sanitization failed')
        require(http(route,fields,session='project-fixture-admin')[0]==409,'stale revision accepted')
        require(marker not in http('/admin.php?bearbeiten='+other+'&tab=recherche',session='project-fixture-admin')[1],'cross-content leak')
        require(marker not in http('/index.php?seite=research-fixture')[1],'private notes publicly visible')
        require(marker not in (root/'private/state/content.sqlite').read_bytes().decode('latin1'),'research written to content database')
        if os.name!='nt':require((state/'editorial-research.sqlite').stat().st_mode & 0o777==0o600,'research file not private')
        print('Private per-content research, permissions, CSRF, revision conflicts and public isolation passed.')
    finally:server.terminate();server.wait(timeout=10)
