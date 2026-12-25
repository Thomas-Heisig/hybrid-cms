#!/usr/bin/env python3
"""Real HTTP acceptance: task catalog, anonymous uploads, private owner export."""
from contextlib import contextmanager
from http.cookiejar import CookieJar
import io
import base64
import sys
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SECRET = "WORKSHOP_PRIVATE_TEST_MARKER"
PASSWORD = "workshop-fixture-password"

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

def request(base, opener, route, fields=None, file=None):
    if file is None:
        data = urlencode(fields).encode() if fields is not None else None
        headers = {}
    else:
        boundary = "workshop-fixture-boundary"
        data = b""
        for key, value in fields.items():
            data += (f"--{boundary}\r\nContent-Disposition: form-data; name=\"{key}\"\r\n\r\n{value}\r\n").encode()
        name, content = file
        data += (f"--{boundary}\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"{name}\"\r\nContent-Type: application/octet-stream\r\n\r\n").encode()
        data += content + f"\r\n--{boundary}--\r\n".encode()
        headers = {"Content-Type": f"multipart/form-data; boundary={boundary}"}
    try:
        response = opener.open(Request(base + route, data=data, headers=headers), timeout=15)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.headers, response.read()

def csrf(response):
    match = re.search(rb'name="csrf" value="([a-f0-9]{64})"', response[2])
    assert match, response[0]
    return match.group(1).decode()

def run():
    with tempfile.TemporaryDirectory(prefix="cms-workshop-") as temp:
        root = Path(temp)
        for folder in ("app","public","config"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir()
        config = root / "config/workshop-tasks.json"
        if config.exists():
            real = json.loads(config.read_text(encoding="utf-8"))
            tasks = real["tasks"]
            assert len(tasks) == 148 and len({t["id"] for t in tasks}) == 148
            assert sum(t["kind"] == "Baudenkmal" for t in tasks) == 83
            assert sum(t["kind"] == "Bodendenkmal" for t in tasks) == 31
        config.write_text(json.dumps({"schema":1,"page_slug":"workshop-fixture","title":"Werkstatt Test","intro":"Recherche",
            "tasks":[{"id":"test-1","title":"Testaufgabe","group":"Tour A","kind":"Test","location":"Ort",
                "source":"https://example.invalid","note":"Prüfauftrag"}]}),encoding="utf-8")
        env = os.environ.copy()
        for key in ("SITE_DB_PATH","CMS_DB_HOST","CMS_DB_PORT","CMS_DB_NAME","CMS_DB_USER","CMS_DB_PASSWORD","CMS_STORAGE_BACKEND"):
            env.pop(key,None)
        backend = sys.argv[1] if len(sys.argv) > 1 else 'sqlite'
        assert backend in ('sqlite','json')
        seed = r"""
require 'app/starter.php';
starterSetup('Workshop fixture', $argv[1]);
$store=starterStorage();
$store->setPassword(password_hash('workshop-fixture-password', PASSWORD_DEFAULT));
$page=['title'=>'Werkstatt','slug'=>'workshop-fixture','excerpt'=>'Recherche','body'=>'Mitmachen','type'=>'page','status'=>'draft'];
$id=$store->save(0,1,$page);
$page['status']='published';
$store->save($id,1,$page);
"""
        result = subprocess.run(["php","-r",seed,backend],cwd=root,env=env,capture_output=True,timeout=30)
        assert result.returncode == 0, result.stderr.decode()
        with socket.socket() as sock:
            sock.bind(("127.0.0.1",0))
            port=sock.getsockname()[1]
        base=f"http://127.0.0.1:{port}"
        with (root/"server.log").open("w+") as log:
            server = subprocess.Popen(["php","-S",f"127.0.0.1:{port}","-t","public"],cwd=root,env=env,stdout=log,stderr=log)
            try:
                visitor = build_opener(NoRedirect(),HTTPCookieProcessor(CookieJar()))
                owner = build_opener(NoRedirect(),HTTPCookieProcessor(CookieJar()))
                req = lambda route, fields=None, file=None: request(base,visitor,route,fields,file)
                adm = lambda route, fields=None: request(base,owner,route,fields)
                for _ in range(60):
                    try:
                        req("/index.php")
                        break
                    except URLError:
                        time.sleep(.1)
                else:
                    raise AssertionError("Server not ready")
                listing = req("/index.php?seite=workshop-fixture")
                assert listing[0] == 200 and b"test-1" in listing[2] and b"themenreise" in listing[2]
                form = req("/workshop.php?aufgabe=test-1")
                assert form[0] == 200 and b'multipart/form-data' in form[2]
                assert req("/workshop.php?aufgabe=unknown")[0] == 404
                assert req("/admin-workshop.php")[0] == 403
                fields = {"task":"test-1","csrf":csrf(form),"message":SECRET,"name":"Fixture","email":"",
                          "source":"Fixture source","rights":"unknown","consent":"1","website":""}
                assert req("/workshop.php",dict(fields,csrf="invalid"),("test.txt",SECRET.encode()))[0] == 403
                assert req("/workshop.php",fields,("bad.php",b"<?php echo 1; ?>"))[0] == 422
                sent = req("/workshop.php",fields,("source.txt",SECRET.encode()))
                assert sent[0] == 303 and "gesendet=1" in sent[1]["Location"], sent[0]
                assert b"Danke" in req("/"+sent[1]["Location"])[2]
                assert SECRET.encode() not in req("/workshop.php?aufgabe=test-1")[2]
                state = json.loads((root/"var/workshop-inbox.json").read_text())
                assert len(state["entries"]) == 1
                entry = state["entries"][0]
                ident = entry["id"]
                assert entry["task"]["id"] == "test-1" and entry["rights"] == "unknown"
                assert (root/f"var/workshop-{ident}.upload").read_bytes() == SECRET.encode()
                assert req(f"/admin-workshop.php?download=zip&id={ident}")[0] == 403
                assert SECRET.encode() not in req(f"/var/workshop-{ident}.upload")[2]
                login=adm("/admin.php")
                assert adm("/admin.php",{"action":"login","csrf":csrf(login),"password":PASSWORD})[0] == 303
                admin=adm("/admin-workshop.php")
                assert admin[0] == 200 and SECRET.encode() in admin[2],admin[0]
                meta=adm(f"/admin-workshop.php?download=json&id={ident}")
                assert meta[0] == 200 and json.loads(meta[2])["message"] == SECRET
                raw=adm(f"/admin-workshop.php?download=file&id={ident}")
                assert raw[0] == 200 and raw[2] == SECRET.encode() and "attachment" in raw[1]["Content-Disposition"]
                bundle=adm(f"/admin-workshop.php?download=zip&id={ident}")
                assert bundle[0] == 200,bundle[0]
                with zipfile.ZipFile(io.BytesIO(bundle[2])) as zip:
                    assert json.loads(zip.read("einsendung.json"))["task"]["id"] == "test-1"
                    assert zip.read("original.txt.quarantaene") == SECRET.encode()
                pixel=base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jf5sAAAAASUVORK5CYII=")
                assert req("/workshop.php",dict(fields,source="Eigene Testaufnahme, Datum bekannt",rights="own"),("foto.png",pixel))[0] == 303
                photo_state=json.loads((root/"var/workshop-inbox.json").read_text())
                photo=photo_state["entries"][1]
                assert photo["file"]["mime"] == "image/png"
                assert adm(f"/admin-workshop.php?download=file&id={photo['id']}")[2] == pixel
                assert adm("/admin-workshop.php",{"action":"delete","csrf":csrf(admin),"id":photo["id"],"confirm":"1"})[0] == 303
                status={"action":"status","csrf":csrf(admin),"task":"test-1","status":"done"}
                assert adm("/admin-workshop.php",status)[0] == 303
                assert b"Erledigt" in req("/workshop.php?aufgabe=test-1")[2]
                assert req("/workshop.php",fields)[0] == 409
                assert adm("/admin-workshop.php",{"action":"delete","csrf":csrf(admin),"id":ident,"confirm":"1"})[0] == 303
                assert not (root/f"var/workshop-{ident}.upload").exists()
                assert not json.loads((root/"var/workshop-inbox.json").read_text())["entries"]
                print("PASS: public tasks, validated uploads, private owner-only ZIP export, review status, deletion")
            finally:
                server.terminate()
                server.wait(timeout=10)
                log.flush()
                if server.returncode not in (0,-15):
                    log.seek(0)
                    print(log.read())

if __name__ == "__main__":
    run()
