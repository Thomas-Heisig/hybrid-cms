#!/usr/bin/env python3
"""Read-only HTTP acceptance helpers; no media binary copy or public server."""
import contextlib
import hashlib
import html.parser
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
BASE = "https://canonical-query.invalid/"
def check(ok, label):
    if not ok:
        raise RuntimeError(label)
def digest(path):
    with open(path, "rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()
def cli(site, env, args):
    p = subprocess.run(["php", "-d", "memory_limit=1024M", *map(str, args)], cwd=site, env=env,
                       capture_output=True, text=True, timeout=180)
    check(p.returncode == 0, "private fixture CLI failed")
    return p.stdout
def setup(site, driver, clock, canonical, source_root=ROOT):
    site.mkdir()
    for folder in ("app", "bin", "tests"):
        # Tests may include private fixture data; copy PHP/source only.
        shutil.copytree(source_root / folder, site / folder, ignore=shutil.ignore_patterns(
            "*.zip", "*.sqlite", "*.mp3", "*.wav", "*.ogg", "*.mp4", "*.m4a", "*.flac", "*.aac", "*.webm"))
    (site / "public").mkdir()
    for path in (source_root / "public").rglob("*"):
        if path.is_file() and not path.is_symlink() and path.suffix in (".php", ".css", ".js", ".svg"):
            dest = site / "public" / path.relative_to(source_root / "public")
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(path, dest)
    (site / "var").mkdir()
    env = dict(os.environ)
    for k in ("CMS_CANONICAL_ISOLATED_TEST","CMS_CANONICAL_REAL_RENDER_TEST","CMS_CANONICAL_PUBLIC_QUERY_TEST","CMS_STORAGE"):
        env.pop(k, None)
    env.update(CMS_PUBLIC_BASE_URL=BASE, CMS_PUBLIC_API_ENABLED="1", CMS_STRUCTURED_API_ENABLED="1",
               CMS_MEDIA_LIBRARY_PROFILE="archive", CMS_CANONICAL_PUBLIC_QUERY_AS_OF=str(clock))
    cli(site, env, ["bin/setup.php", "Private query fixture", driver])
    if canonical:
        # Some actual readers use ordinary require for starter.php. The isolated
        # router selects its reader before dispatch; only in this throwaway copy
        # normalize that one include to require_once. No production source changed.
        for name in ("index.php","structured.php","topics.php","chronologie.php"):
            p = site / "public" / name
            text = p.read_text()
            old = "require __DIR__ . '/../app/starter.php';"
            if old in text:
                check(text.count(old)==1, "unexpected bootstrap include count")
                p.write_text(text.replace(old,"require_once __DIR__ . '/../app/starter.php';"))
        env.update(CMS_CANONICAL_ISOLATED_TEST="1", CMS_CANONICAL_REAL_RENDER_TEST="1", CMS_CANONICAL_PUBLIC_QUERY_TEST="1")
    return env
@contextlib.contextmanager
def serve(site, env, canonical):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    command = ["php", "-d", "memory_limit=1024M", "-S", f"127.0.0.1:{port}", "-t", "public"]
    if canonical:
        command.append("tests/canonical-public-query-router.php")
    with open(site / "fixture-server.log", "w") as log:
        proc = subprocess.Popen(command, cwd=site, env=env, stdout=subprocess.DEVNULL, stderr=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=.1): break
                except OSError:
                    time.sleep(.1)
            else: raise RuntimeError("private server startup failed")
            yield f"http://127.0.0.1:{port}"
        finally:
            proc.terminate(); proc.wait(timeout=10)
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs): return None
def request(base, route, method="GET"):
    check(route.startswith("/") and not route.startswith("//"), "invalid test route")
    req = urllib.request.Request(base + route, method=method)
    try: r = urllib.request.build_opener(NoRedirect()).open(req, timeout=150)
    except urllib.error.HTTPError as error: r = error
    with r:
        return r.status, r.read().decode("utf-8"), r.headers
def api_rows(base, endpoint, query=None, canonical=False):
    after = None; rows = {}; calls=0
    while True:
        params = dict(query or {}, limit="50")
        if after is not None: params["after"]=after
        status, content, headers = request(base, endpoint+"?"+urllib.parse.urlencode(params))
        check(status==200, "API failed: "+endpoint+" "+str(status))
        if canonical: check(headers.get("X-Robots-Tag")=="noindex, nofollow", "missing isolated API header")
        response=json.loads(content)
        check(response.get("version")==1 and isinstance(response.get("items"),list), "API v1 shape")
        for item in response["items"]:
            ident=item["id"]
            check(ident not in rows and (after is None or int(ident)>int(after)), "API cursor duplicate/order")
            if "relations" in item: item["relations"]=sorted(item["relations"],key=lambda x:(x["type"],x["target_id"]))
            rows[ident]=item
        cursor=response.get("next_after");calls+=1
        if cursor is None: break
        check(response["items"] and cursor==response["items"][-1]["id"] and (after is None or int(cursor)>int(after))
              and calls<1000, "API cursor not advancing")
        after=cursor
    return rows
def diff_rows(left,right):
    mismatch={}
    for key in left.keys() & right.keys():
        fields=sorted(k for k in left[key].keys()|right[key].keys() if left[key].get(k)!=right[key].get(k))
        if fields: mismatch[key]=fields
    return {"missing_ids":sorted(left.keys()-right.keys(),key=int),"additional_ids":sorted(right.keys()-left.keys(),key=int),
            "field_mismatches":mismatch}
class Page(html.parser.HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.stack=[];self.head=[];self.sections=[];self.links=set();self.nav=set();self.results=set()
        self.meta={};self.schema=[];self.script=None
    def handle_starttag(self,tag,attrs):
        a=dict(attrs);cls=a.get("class","")
        parent=self.stack[-1][1] if self.stack else frozenset()
        flags=set(parent)
        if tag=="nav": flags.add("nav")
        if tag=="main": flags.add("main")
        if "public-site-search-results" in cls: flags.add("results")
        if tag in ("figure","picture","audio","video","style") or any(x.startswith("media-") for x in cls.split()): flags.add("skip")
        if tag=="script" and a.get("type")=="application/ld+json": self.script=[]
        if tag=="meta" and (a.get("name") or a.get("property")):
            key=a.get("name") or a.get("property")
            if key in ("description","robots","og:title","og:description","og:url","og:type"):
                self.meta[key]=a.get("content","")
        if tag=="link" and a.get("rel")=="canonical": self.meta["canonical"]=a.get("href","")
        if tag=="a" and "skip" not in flags:
            href=a.get("href","")
            if href.startswith(("index.php?","structured.php?","topics.php","chronologie.php","suche","rechtliches.php")):
                if "main" in flags: self.links.add(href)
                if "nav" in flags: self.nav.add(href)
                if "results" in flags: self.results.add(href)
        if tag not in ("area","base","br","col","embed","hr","img","input","link","meta","param","source","track","wbr"):
            self.stack.append((tag,frozenset(flags)))
    def handle_startendtag(self,tag,attrs):
        self.handle_starttag(tag,attrs)
        if self.stack and self.stack[-1][0]==tag: self.stack.pop()
    def handle_endtag(self,tag):
        if tag=="script" and self.script is not None:
            try: value=json.dumps(json.loads("".join(self.script)),sort_keys=True,ensure_ascii=False)
            except ValueError: value="invalid-json"
            self.schema.append(hashlib.sha256(value.encode()).hexdigest());self.script=None
        for i in range(len(self.stack)-1,-1,-1):
            if self.stack[i][0]==tag: del self.stack[i:];break
    def handle_data(self,data):
        if self.script is not None: self.script.append(data)
        if not self.stack or "skip" in self.stack[-1][1]: return
        tags={x[0] for x in self.stack}
        if "h1" in tags: self.head.append(data)
        if "h2" in tags: self.sections.append(data)
def page_summary(base,route,canonical=False):
    status,html,headers=request(base,route)
    parser=Page();parser.feed(html)
    norm=lambda x: re.sub(r"\s+"," "," ".join(x)).strip()
    if canonical: check(headers.get("X-Robots-Tag")=="noindex, nofollow","missing fixture header")
    check("PRIVATE DISPOSABLE DRAFT MARKER" not in html,"private content appeared")
    return {"status":status,"heading":norm(parser.head),"section_headings":norm(parser.sections),
            "main_links":parser.links,"navigation":parser.nav,"search_results":parser.results,
            "metadata":parser.meta,"schema":parser.schema,
            "error":any(x in html for x in ("Website ist vorübergehend nicht verfügbar","Private query fixture unavailable.","Isolierte Prüfinstallation"))}
def sitemap(base,canonical=False):
    status,body,headers=request(base,"/search-metadata.php?document=sitemap")
    check(status==200,"sitemap retrieval failed "+str(status))
    if canonical: check(headers.get("X-Robots-Tag")=="noindex, nofollow","missing fixture header")
    root=ET.fromstring(body)
    urls=[x.text for x in root.findall(".//{http://www.sitemaps.org/schemas/sitemap/0.9}loc")]
    check(len(urls)==len(set(urls)) and all(x.startswith(BASE) for x in urls),"sitemap invalid")
    return set(urls)
def security_probe(base):
    for path in ("/admin.php","/media.php?id=1","/backup-upload.php","/preview.php","/../var/site.sqlite","/content-api-v1.php/extra"):
        check(request(base,path)[0]==404,"forbidden fixture route exposed")
    for path in ("/content-api-v1.php","/structured-content-v1.php"):
        status,body,headers=request(base,path+"?limit=1","HEAD")
        check(status==200 and body=="" and headers.get("X-Robots-Tag")=="noindex, nofollow","HEAD contract")
        check(request(base,path+"?limit=51")[0]==400,"API query validation")
        check(request(base,path,"POST")[0]==405,"POST not denied")
