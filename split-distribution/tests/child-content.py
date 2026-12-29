#!/usr/bin/env python3
"""Synthetic HTTP and versioning fixture for article inheritance; no real website data."""
import json, os, pathlib, sqlite3, subprocess, tempfile, time, urllib.error, urllib.parse, urllib.request, socket
from contextlib import closing
PROJECT=pathlib.Path(__file__).resolve().parents[1]
PHP=os.environ.get('PHP_BINARY','php')
def require(ok,message):
    if not ok: raise AssertionError(message)
def php(args,env):
    out=subprocess.run([PHP,*args],env=env,capture_output=True,text=True)
    if out.returncode:raise AssertionError(out.stdout+out.stderr)
    return out.stdout.strip()
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None
with tempfile.TemporaryDirectory(prefix='cms-child-fixture-') as work:
    temp=pathlib.Path(work);root=temp/'instance';config=root/'content-data'/'site-config';config.mkdir(parents=True)
    state=root/'private'/'state';state.mkdir(parents=True);pc=root/'private'/'config';pc.mkdir();sessions=temp/'sessions';sessions.mkdir()
    (config/'site.json').write_text(json.dumps({'schema_version':1,'site_id':'child-test','site_key':'child-test','site_name':'Child test','language':'de','public_base_url':'https://example.test/'}),encoding='utf-8')
    env=dict(os.environ,CMS_INSTANCE_ROOT=str(root),CMS_BOOTSTRAP_PASSWORD='Fixture-Only-Admin-Password')
    bins=PROJECT/'core'/'bin';runtime=PROJECT/'core'/'app'/'split-runtime.php'
    php([str(bins/'initialize-split-databases.php'),str(root)],env);php([str(bins/'initialize-site.php')],env);php([str(bins/'bootstrap-admin.php'),'child-admin','Admin'],env)
    with closing(sqlite3.connect(state/'cms.sqlite')) as db: admin=db.execute("SELECT user_id FROM cms_users WHERE login_name='child-admin'").fetchone()[0]
    reviewer=php(['-r',"require $argv[1]; echo splitCreateUser('child-reviewer','Reviewer','','Fixture-Only-Reviewer-Password','reviewer',$argv[2]);",str(runtime),admin],env)
    for uid,name in [(admin,'child-fixture-admin'),(reviewer,'child-fixture-reviewer')]:
        php(['-d',f'session.save_path={sessions}','-d','session.use_strict_mode=0','-r',"require $argv[1];session_id($argv[2]);session_start();$q=splitCmsDatabase()->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?');$q->execute([$argv[3]]);$_SESSION=['split_admin_user_id'=>$argv[3],'split_password_version'=>hash('sha256',$q->fetchColumn()),'split_last_activity'=>time(),'csrf'=>str_repeat('b',64)];session_write_close();",str(runtime),name,uid],env)
    def code(source,*args):return php(['-r','require $argv[1];$actor=$argv[2];'+source,str(runtime),admin,*map(str,args)],env)
    def latest(id):
        with closing(sqlite3.connect(state/'content.sqlite')) as db:
            db.row_factory=sqlite3.Row;return dict(db.execute('SELECT * FROM content_versions WHERE content_id=? ORDER BY version_no DESC LIMIT 1',[id]).fetchone())
    def make(title,slug,role='post',topics=None,child=None):
        return code('echo splitCreateDraft($argv[3],$argv[4],"Summary of ".$argv[3],"Body of ".$argv[3],$actor,$argv[5],topicIds:json_decode($argv[6],true),childArticleInput:json_decode($argv[7],true));',title,slug,role,json.dumps(topics),json.dumps(child))
    def pub(id):code('splitPublishDraft($argv[3],$actor,(int)$argv[4]);',id,latest(id)['version_no'])
    def layout(id,kind,intro):code('splitSaveContentLayoutDraft($argv[3],(int)$argv[4],["type"=>$argv[5],"intro"=>$argv[6],"search"=>"0","letters"=>"0","abbreviations"=>"0"],$actor);',id,latest(id)['version_no'],kind,intro)
    def unlisted(id,flag):code('splitSaveContentMetadataDraft($argv[3],(int)$argv[4],$actor,static function($meta)use($argv){$data=json_decode($meta);$data->public_unlisted=$argv[5]==="1";return json_encode($data,JSON_THROW_ON_ERROR);},"content.fixture_req","content.fixture_done");',id,latest(id)['version_no'],'1' if flag else '0')
    def child_link(id,parent,layout=True,topics=True,expected=None,success=True):
        latest_no=latest(id)['version_no'] if expected is None else expected
        out=code('try{splitSaveChildArticleDraft($argv[3],(int)$argv[4],["parent_content_id"=>$argv[5],"inherit_layout"=>$argv[6],"inherit_topics"=>$argv[7]],$actor);echo "accepted";}catch(InvalidArgumentException $e){echo "rejected";}',id,latest_no,parent,'1' if layout else '0','1' if topics else '0')
        require(out==('accepted' if success else 'rejected'),'Unexpected link outcome '+str(out))
    def project(slug):return json.loads(code('echo json_encode(splitPublishedPages($argv[3]),JSON_THROW_ON_ERROR);',slug))
    topic=make('Public Topic','public-topic','topic');pub(topic)
    private=make('Private Topic','private-topic','topic')
    hidden=make('Hidden Topic','hidden-topic','topic');unlisted(hidden,True);pub(hidden)
    child_topic=make('Own Topic','own-topic','topic');pub(child_topic)
    parent=make('Main Article','main-article','page',[topic,private,hidden]);layout(parent,'uebersicht','PARENT-INTRO-MARKER');pub(parent)
    child=make('Independent Child','independent-child','post',[child_topic]);layout(child,'artikel','CHILD-INTRO-MARKER');pub(child)
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    server=subprocess.Popen([PHP,'-d',f'session.save_path={sessions}','-S',f'127.0.0.1:{port}','-t',str(PROJECT/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    opener=urllib.request.build_opener(NoRedirect())
    try:
        def http(path,fields=None,session=None):
            headers={'Cookie':'PHPSESSID='+session} if session else {};data=urllib.parse.urlencode(fields).encode() if fields is not None else None
            try:r=opener.open(urllib.request.Request(f'http://127.0.0.1:{port}'+path,data=data,headers=headers),timeout=15)
            except urllib.error.HTTPError as e:r=e
            with r:return r.status,r.read().decode('utf-8'),r.headers
        for _ in range(80):
            try:require(http('/index.php?seite=main-article')[0]==200,'fixture parent inaccessible');break
            except urllib.error.URLError:time.sleep(.1)
        else:raise AssertionError('fixture server unavailable')
        url='/admin.php?bearbeiten='+child
        code_,page,_=http(url,session='child-fixture-admin');require(code_==200 and 'Haupt- und Kindartikel' in page,'editor control absent')
        rev=latest(child)['version_no'];fields={'action':'save-child-article','csrf':'b'*64,'content_id':child,'version_no':rev,'child_article[parent_content_id]':parent,'child_article[inherit_layout]':'1','child_article[inherit_topics]':'1'}
        require(http(url,dict(fields,csrf='bad'),session='child-fixture-admin')[0]==403,'CSRF missing')
        require(http(url,fields,session='child-fixture-reviewer')[0]!=303 or latest(child)['version_no']==rev,'reviewer changed link')
        before=latest(child);require(http(url,fields,session='child-fixture-admin')[0]==303,'child link did not save')
        draft=latest(child);require(draft['version_no']==rev+1 and draft['body_json']==before['body_json'] and draft['title']==before['title'],'link rewrote child content')
        require(project('independent-child')[0]['page_layout']['type']=='artikel','unpublished child link altered public article')
        require('parent_article' not in project('independent-child')[0],'unpublished child relation exposed')
        http(url,fields,session='child-fixture-admin');require(latest(child)['version_no']==rev+1,'stale form wrote another version')
        code_,page,_=http('/preview.php?inhalt='+child+'&fassung='+draft['version_id'],session='child-fixture-admin');require(code_==200 and 'data-content-layout="uebersicht"' in page and 'CHILD-INTRO-MARKER' in page and 'PARENT-INTRO-MARKER' not in page,'preview failed to use published inheritance')
        pub(child);p=project('independent-child')[0]
        require(p['parent_article']['content_id']==parent and p['page_layout']['type']=='uebersicht' and p['page_layout']['intro']=='CHILD-INTRO-MARKER','effective child layout/parent invalid')
        require(set(p['topic_ids'])=={topic,child_topic},'private or unlisted inherited topic exposed')
        require(p['body_json']==before['body_json'] and p['public_media']==[] and p['public_evidence']==[] and p['public_fields']==[],'parent content fields/media/evidence copied')
        code_,page,_=http('/index.php?seite=independent-child');require(code_==200 and 'Hauptartikel:' in page and 'Main Article' in page and 'PARENT-INTRO-MARKER' not in page and 'Body of Main Article' not in page,'public child navigation/content boundary failed')
        require('Independent Child' in http('/index.php?seite=main-article')[1],'parent lacks published child link')
        # Parent change draft never propagates until published; child own text remains unchanged.
        layout(parent,'bibliografie','PARENT-DRAFT-SECRET');require(project('independent-child')[0]['page_layout']['type']=='uebersicht','parent draft propagated')
        pub(parent);p=project('independent-child')[0];require(p['page_layout']['type']=='bibliografie' and p['page_layout']['intro']=='CHILD-INTRO-MARKER','parent publication did not propagate layout-only flags')
        child_link(parent,child,success=False);child_link(child,child,success=False);child_link(child,'f'*32,success=False)
        old_link_version=latest(child)['version_id']
        # Current published graph remains protected even if a draft detaches the existing edge.
        child_link(child,'',False,False);child_link(parent,child,success=False)
        pub(child);child_link(parent,child);pub(parent)
        outcome=code('try{splitRestoreVersionAsDraft($argv[3],$argv[4],(int)$argv[5],$actor);echo "accepted";}catch(InvalidArgumentException $e){echo "rejected";}',child,old_link_version,latest(child)['version_no']);require(outcome=='rejected','historical restore allowed active cycle')
        child_link(parent,'',False,False);pub(parent)
        child_link(child,parent);pub(child)
        # New child creation from parent link: independent ID, content, own language, initially draft.
        page=http('/admin.php?kind-von='+child,session='child-fixture-admin')[1];require('Optional als Kindartikel anlegen' in page and ('value="'+child+'"') in page,'new child UI missing preselection')
        form={'action':'create-draft','csrf':'b'*64,'title':'Grandchild','slug':'grandchild','summary':'Grandchild summary','body':'Grandchild body','role_key':'post','child_article[parent_content_id]':child,'child_article[inherit_layout]':'1','child_article[inherit_topics]':'1'}
        require(http('/admin.php?kind-von='+child,form,session='child-fixture-admin')[0]==303,'new child creation failed')
        with closing(sqlite3.connect(state/'content.sqlite')) as db:grand=db.execute("SELECT content_id FROM content_versions WHERE slug='grandchild'").fetchone()[0]
        require(not project('grandchild') and grand not in (child,parent),'draft child exposed or shared identity')
        pub(grand);g=project('grandchild')[0];require(g['page_layout']['type']=='bibliografie' and g['page_layout']['intro']=='' and set(g['topic_ids'])=={topic,child_topic},'chain inheritance invalid')
        # Explicit child layout edit turns off inheritance and its own topics remain selectable.
        layout(child,'standard','Child own override');require(project('independent-child')[0]['page_layout']['type']=='bibliografie','draft override changed public version')
        pub(child);p=project('independent-child')[0];require(p['page_layout']['type']=='standard' and p['page_layout']['intro']=='Child own override','explicit override not honored')
        require(project('grandchild')[0]['page_layout']['type']=='standard','grandchild failed to inherit child override')
        child_link(child,parent,False,False);pub(child);require(project('independent-child')[0]['topic_ids']==[child_topic],'own-only topics not honored')
        require(project('grandchild')[0]['topic_ids']==[child_topic],'grandchild inherited ancestor outside child rule')
        child_link(child,parent);pub(child)
        unlisted(parent,True);pub(parent);p=project('independent-child')[0]
        require('parent_article' not in p and p['page_layout']['type']=='standard' and p['topic_ids']==[child_topic],'unlisted parent still contributed data')
        require('Hauptartikel:' not in http('/index.php?seite=independent-child')[1],'unlisted parent leaked through navigation')
        unlisted(parent,False);pub(parent);require(project('independent-child')[0]['page_layout']['type']=='bibliografie','restored listed parent did not reconnect')
        code('splitArchiveContent($argv[3],(int)$argv[4],$actor);',parent,latest(parent)['version_no']);p=project('independent-child')[0]
        require('parent_article' not in p and p['page_layout']['type']=='standard','withdrawn parent still contributed')
        child_link(child,parent,False,False);pub(child);require(project('independent-child')[0]['topic_ids']==[child_topic],'could not edit flags for dormant parent')
        # Draft parent association is accepted privately, but contributes no public data until parent publication.
        draft_parent=make('Draft Parent','draft-parent','post',[topic]);layout(draft_parent,'uebersicht','Never copied');child_link(child,draft_parent);pub(child)
        require('parent_article' not in project('independent-child')[0],'draft parent exposed')
        pub(draft_parent);require(project('independent-child')[0]['parent_article']['content_id']==draft_parent,'published parent did not activate link')
        # Parent language changes do not cross language boundaries; independent new child defaults to parent language.
        en=make('English Parent','english-parent');code('splitChangeDraftLanguage($argv[3],(int)$argv[4],"en",$actor);',en,latest(en)['version_no']);pub(en)
        child_link(child,en,success=False)
        enchild=make('English Child','english-child',child={'parent_content_id':en,'inherit_layout':'1','inherit_topics':'1'});require(latest(enchild)['language']=='en','new child did not use parent language');pub(enchild)
        require(project('english-child')[0]['parent_article']['content_id']==en,'same-language child association missing')
        child_link(enchild,en,False,False);code('splitChangeDraftLanguage($argv[3],(int)$argv[4],"de",$actor);',enchild,latest(enchild)['version_no']);pub(enchild);require('parent_article' not in project('english-child')[0],'cross-language inheritance exposed')
        # Future publication edge already participates in cycle prevention.
        scheduledA=make('Future A','future-a');pub(scheduledA);scheduledB=make('Future B','future-b');pub(scheduledB);child_link(scheduledB,scheduledA)
        code('splitPublishDraft($argv[3],$actor,(int)$argv[4],gmdate("Y-m-d\\TH:i:s\\Z",time()+3600));',scheduledB,latest(scheduledB)['version_no']);child_link(scheduledA,scheduledB,success=False)
        print('Child articles: versioned admin and CSRF, private draft/public gates, independent body and intro, parent publication propagation, topic filtering, custom overrides, transitive chain, withdrawal, language, cycles including restore and schedule passed.')
    finally:server.terminate();server.wait(timeout=10)
