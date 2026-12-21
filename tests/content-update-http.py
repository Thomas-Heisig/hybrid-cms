"""Synthetic real-HTTP test for manual staging on local JSON and SQLite stores."""
import http.cookiejar
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ROUTE = "/admin-content-update.php"
PASSPHRASE = secrets.token_urlsafe(27)
CANDIDATE = "synthetischer-nicht-publizierter-text"
BOOT = """
require 'app/starter.php';
starterSetup('Synthetischer CMS-Test', $argv[1]);
$store = starterStorage();
$store->setPassword(password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT));
$store->save(0, 1, ['slug'=>'bestand','title'=>'Bestand','excerpt'=>'','type'=>'post',
    'body'=>'Bestehender Artikel.','status'=>'published','body_format'=>'plain']);
$store->save(0, 1, ['slug'=>'altentwurf','title'=>'Alter Entwurf','excerpt'=>'','type'=>'post',
    'body'=>'Alter privater Text.','status'=>'draft','body_format'=>'plain']);
"""


def article(slug, title, body):
    return {"slug": slug, "title": title, "excerpt": "", "body": body, "type": "post", "body_format": "plain"}


def token(body):
    return re.search(r'name="csrf" value="([a-f0-9]{64})"', body).group(1)


def multipart(csrf, package):
    marker = secrets.token_hex(18)
    body = b"".join(
        f"--{marker}\r\nContent-Disposition: form-data; name=\"{key}\"\r\n\r\n{value}\r\n".encode()
        for key, value in (("csrf", csrf), ("action", "manual"))
    )
    body += (f"--{marker}\r\nContent-Disposition: form-data; name=\"package\"; filename=\"inhalte.json\"\r\n"
             "Content-Type: application/json\r\n\r\n").encode() + package + f"\r\n--{marker}--\r\n".encode()
    return body, {"Content-Type": f"multipart/form-data; boundary={marker}"}


def run(site, driver):
    subprocess.run(["php", "-r", BOOT, driver], cwd=site, input=PASSPHRASE+"\n", text=True, check=True, timeout=30)
    config_before = (site / "var/storage.json").read_bytes()
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    server = subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{port}", "-t", "public"], cwd=site,
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=os.environ.copy()
    )
    base = f"http://127.0.0.1:{port}"
    client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(path, data=None, headers=None):
        req = urllib.request.Request(base + path, data=data, headers=headers or {})
        try:
            with client.open(req, timeout=5) as response:
                return response.status, response.read().decode()
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode()

    try:
        for i in range(40):
            try:
                assert request(ROUTE)[0] == 403
                break
            except urllib.error.URLError:
                time.sleep(0.1)
        else:
            raise RuntimeError("PHP HTTP server did not start")
        form = request("/admin.php")
        assert form[0] == 200
        auth = urllib.parse.urlencode({"action": "login", "csrf": token(form[1]), "password": PASSPHRASE}).encode()
        assert request("/admin.php", auth)[0] == 200
        admin = request(ROUTE)
        assert admin[0] == 200 and "keine gültige Quelle" in admin[1]
        bundle = json.dumps({"format": "hybrid-cms-content-update-v1", "entries": [
            article("bestand", "Bestand", "Ein geänderter Text."),
            article("altentwurf", "Alter Entwurf", "Nicht überschreiben."),
            article("vorschlag", "Nur ein Vorschlag", CANDIDATE),
        ]}).encode()
        assert request(ROUTE, *multipart("bad", bundle))[0] == 403
        assert not (site / "var/content-update-plan.json").exists()
        staged = request(ROUTE, *multipart(token(admin[1]), bundle))
        assert staged[0] == 200 and "Nichts übernommen oder veröffentlicht" in staged[1], staged
        assert "Neu: 1" in staged[1] and "Abweichend: 1" in staged[1] and "Konflikt: 1" in staged[1], staged
        result = (site / "var/content-update-plan.json").read_bytes()
        assert CANDIDATE.encode() in result
        assert CANDIDATE not in staged[1]
        assert request(ROUTE, *multipart(token(staged[1]), b'{"bad":"format"}'))[0] == 422
        assert (site / "var/content-update-plan.json").read_bytes() == result
        assert (site / "var/storage.json").read_bytes() == config_before
        assert request("/index.php?seite=vorschlag")[0] == 404
        assert "Bestehender Artikel." in request("/index.php?seite=bestand")[1]
        assert request("/var/content-update-plan.json")[0] == 404
    finally:
        server.terminate()
        server.wait(timeout=10)


if __name__ == "__main__":
    for storage in ("json", "sqlite"):
        with tempfile.TemporaryDirectory(prefix="cms-content-update-") as directory:
            copy = Path(directory)
            shutil.copytree(ROOT / "app", copy / "app")
            shutil.copytree(ROOT / "public", copy / "public")
            if (ROOT / "config").exists():
                shutil.copytree(ROOT / "config", copy / "config")
            (copy / "var").mkdir()
            run(copy, storage)
            print(f"PASS {storage}: authenticated staging without a content mutation")
