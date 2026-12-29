#!/usr/bin/env python3
"""Synthetic, actual HTTP localization, admin protection and translation regression."""
import hashlib
import json
import os
import pathlib
import re
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

PROJECT = pathlib.Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP_BINARY", "php")


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def php(args, env):
    return subprocess.run([PHP, *args], env=env, check=True, capture_output=True, text=True).stdout.strip()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


with tempfile.TemporaryDirectory(prefix="cms-localization-") as work:
    private = pathlib.Path(work)
    root = private / "instance"
    config = root / "content-data" / "site-config"
    config.mkdir(parents=True)
    (root / "private" / "state").mkdir(parents=True)
    site = {"schema_version":1,"site_id":"locale-test","site_key":"locale-test","site_name":"Locale Test",
            "language":"de","public_base_url":"https://locale-fixture.example/"}
    site_path = config / "site.json"
    site_path.write_text(json.dumps(site), encoding="utf-8")
    before_site = site_path.read_bytes()
    locale_path = config / "localization.json"
    sessions = private / "sessions"
    sessions.mkdir(mode=0o700)
    env = dict(os.environ, CMS_INSTANCE_ROOT=str(root), CMS_BOOTSTRAP_PASSWORD="Isolated-Admin-Password-Only-Test")
    bins = PROJECT / "core" / "bin"
    php([str(bins / "initialize-split-databases.php"), str(root)], env)
    php([str(bins / "initialize-site.php")], env)
    php([str(bins / "bootstrap-admin.php"), "locale-admin", "Admin"], env)
    cms_path = root / "private" / "state" / "cms.sqlite"
    with sqlite3.connect(cms_path) as db:
        admin = db.execute("SELECT user_id FROM cms_users WHERE login_name='locale-admin'").fetchone()[0]
    runtime = PROJECT / "core" / "app" / "split-runtime.php"
    editor = php(["-r", "require $argv[1]; echo splitCreateUser('locale-editor','Editor','','Isolated-Editor-Password-Only-Test','editor',$argv[2]);",str(runtime),admin],env)
    seed = r'''require $argv[1]; $actor=$argv[2]; $site=splitSiteConfig()['site_id']; $db=splitContentDatabase();
function putLocale($title,$slug,$lang,$actor,$publish=true) {
  $id=splitCreateDraft($title,$slug,'','Text',$actor,'post'); $v=1;
  if($lang!=='de')$v=splitChangeDraftLanguage($id,$v,$lang,$actor);
  if($publish)splitPublishDraft($id,$actor,$v); return $id;
}
$de=putLocale('Deutscher Inhalt','de-inhalt','de',$actor); $en=putLocale('English content','en-content','en-GB',$actor);
$ar=putLocale('Arabic content','ar-content','ar',$actor); $fr=putLocale('Private French draft','fr-draft','fr',$actor,false);
splitAddTranslationRelation($db,$site,$de,$en);splitAddTranslationRelation($db,$site,$de,$ar);splitAddTranslationRelation($db,$site,$de,$fr);
if(splitLocalePreferred(['de','en-GB'],'de','en-US;q=0.9,de;q=0.1')!=='en-GB')throw new Exception('Region fallback');
if(splitLocalePreferred(['de','en-GB'],'de','en-GB;q=0,de;q=0.5,*;q=0.9')!=='de')throw new Exception('Zero quality exclusion');
if(splitLocalePreferred(['de','en-GB'],'de','en-GB;q=bad,de;q=1')!=='de')throw new Exception('Malformed quality accepted');
if(splitLocalePreferred(['de','zh-TW'],'de','ZH-Hant-TW;q=0.9,de;q=0.4')!=='zh-TW')throw new Exception('Script region negotiation');
if(splitLocaleText('nav.home',[],'fr')!=='Startseite'||splitLocaleText('search.hits',['count'=>5],'en-US')!=='5 results')throw new Exception('Dictionary fallback');
if(splitLocaleNormalize('../en')!==null||splitLocaleNormalize('EN_us')!=='en-US')throw new Exception('Locale normalization');
'''
    php(["-r",seed,str(runtime),admin],env)
    # Synthetic private session setup; no real user credentials.
    for uid,name in [(admin,"locale-fixture-admin"),(editor,"locale-fixture-editor")]:
        php(["-d",f"session.save_path={sessions}","-d","session.use_strict_mode=0","-r", "require $argv[1];session_id($argv[2]);session_start();"
             "$q=splitCmsDatabase()->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?');$q->execute([$argv[3]]);"
             "$_SESSION=['split_admin_user_id'=>$argv[3],'split_password_version'=>hash('sha256',$q->fetchColumn()),'split_last_activity'=>time(),'csrf'=>str_repeat('b',64)];session_write_close();",str(runtime),name,uid],env)
    content_path = root / "private" / "state" / "content.sqlite"
    before_content = hashlib.sha256(content_path.read_bytes()).digest()
    with socket.socket() as sock:
        sock.bind(("127.0.0.1",0)); port=sock.getsockname()[1]
    opener = urllib.request.build_opener(NoRedirect())
    server = subprocess.Popen([PHP,"-d",f"session.save_path={sessions}","-S",f"127.0.0.1:{port}","-t",str(PROJECT / "public")],
                              env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    def req(path, fields=None, session=None, accept=None):
        headers={}
        if session: headers["Cookie"]="PHPSESSID="+session
        if accept: headers["Accept-Language"]=accept
        data=urllib.parse.urlencode(fields).encode() if fields is not None else None
        if data is not None: headers["Content-Type"]="application/x-www-form-urlencoded"
        try: response=opener.open(urllib.request.Request(f"http://127.0.0.1:{port}/"+path,data=data,headers=headers),timeout=10)
        except urllib.error.HTTPError as error: response=error
        with response: return response.status,response.read().decode(),response.headers
    try:
        for _ in range(60):
            try:
                status,body,_=req("index.php?ansicht=beitraege")
                require(status==200,"legacy overview failed");break
            except urllib.error.URLError: time.sleep(0.1)
        else: raise AssertionError("Fixture server unavailable")
        require('Deutscher Inhalt' in body and 'English content' in body and '<html lang="de"' in body and 'Startseite' in body and 'aria-label="Lesedarstellung"' in body,
                "legacy default changed")
        require(not locale_path.exists(),"read created optional locale file")
        ui="admin-localization.php"
        require(req(ui)[0]==303 and req(ui,session="locale-fixture-editor")[0]==403,"locale admin access bypass")
        code,form,_=req(ui,session="locale-fixture-admin")
        require(code==200 and 'Lokalisierung' in form and 'en-GB' in form and 'Private French draft' not in form,"locale admin form missing")
        revision=re.search(r'name="revision" value="([a-f0-9]{64})"',form).group(1)
        fields={"action":"save","csrf":"b"*64,"revision":revision,"enabled_locales":"de, en","default_locale":"de",
                "content_mode":"browser","ui_mode":"content"}
        require(req(ui,dict(fields,csrf="wrong"),"locale-fixture-admin")[0]==403,"CSRF bypass")
        require(req(ui,dict(fields,default_locale="ar"),"locale-fixture-admin")[0]==400,"disabled default accepted")
        require(req(ui,fields,"locale-fixture-admin")[0]==303,"valid locale configuration failed")
        saved=locale_path.read_bytes(); require(req(ui,fields,"locale-fixture-admin")[0]==400,"stale locale revision accepted")
        require(saved==locale_path.read_bytes(),"stale form changed policy")
        status,body,headers=req("index.php?ansicht=beitraege",accept="en-US;q=0.9, de-DE;q=0.2")
        require(status==200 and '<html lang="en-GB"' in body and 'English content' in body and 'Deutscher Inhalt' not in body
                and 'Skip to content' in body and 'aria-label="Reading preferences"' in body and '<h1>Stories</h1>' in body
                and 'Published articles and stories on Locale Test.' in body
                and 'Accept-Language' in headers.get('Vary',''),"configured browser selection or English UI failed")
        require('value="en-GB"' in body and '<option value="ar"' not in body and '<option value="fr"' not in body,
                "selector exposed disabled or draft locales")
        status,body,_=req("index.php?ansicht=beitraege",accept="ar-EG,fr;q=0.5")
        require(status==200 and '<html lang="de"' in body and 'Deutscher Inhalt' in body and 'Arabic content' not in body,
                "unsupported browser did not use configured fallback")
        status,body,_=req("index.php?ansicht=beitraege&sprache=",accept="en-GB")
        require(status==200 and 'English content' in body and 'Deutscher Inhalt' in body and 'Arabic content' in body,"explicit all-languages changed")
        status,body,_=req("index.php?seite=de-inhalt",accept="en-GB")
        require(status==200 and 'index.php?seite=en-content&amp;sprache=en-GB' in body and 'href="https://locale-fixture.example/index.php?seite=en-content"' in body
                and 'fr-draft' not in body,"published reciprocal translation/SEO link or private gate failed")
        status,body,_=req("index.php?seite=ar-content&sprache=ar")
        require(status==200 and '<html lang="de"' in body and 'lang="ar" dir="auto"' in body,"disabled direct content unreachable or fallback mislabeled")
        require(req("index.php?seite=ar-content&sprache=de")[0]==404 and req("index.php?sprache=invalid")[0]==400,
                "incorrect detail language or malformed language accepted")
        status,body,_=req("suche.php?q=content&sprache=en-GB")
        require(status==200 and '<html lang="en-GB"' in body and '<h1>Search</h1>' in body and 'Arabic content' in body,
                "English search UI or language-independent search behavior regressed")
        locale_path.write_text('{bad json',encoding='utf-8')
        require(req("index.php?ansicht=beitraege")[0]==200 and req(ui,session="locale-fixture-admin")[0]==409,
                "invalid optional setting made site unavailable or was not surfaced to admin")
        require(locale_path.read_text()=='{bad json',"invalid locale configuration silently overwritten")
        require(site_path.read_bytes()==before_site and hashlib.sha256(content_path.read_bytes()).digest()==before_content,
                "locale policy changed site identity/default content language or stored content")
        with sqlite3.connect(cms_path) as db:
            require(db.execute("SELECT COUNT(*) FROM cms_audit_events WHERE action='site.localization_changed'").fetchone()[0]==1,
                    "expected one authenticated locale policy audit event")
        print("Split localization: validated dictionaries, browser and explicit selection, fallback, translation/SEO links, authenticated CSRF/revision saves, draft/disabled locale boundaries, unchanged content and site identity passed.")
    finally:
        server.terminate()
        try: server.wait(timeout=5)
        except subprocess.TimeoutExpired: server.kill(); server.wait()
