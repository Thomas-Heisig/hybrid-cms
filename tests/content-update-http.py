"""Synthetic real-HTTP test for manual staging on local JSON and SQLite stores."""
import argparse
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
$revoked = ['slug'=>'zurueckgezogen','title'=>'Zurückgezogen','excerpt'=>'','type'=>'post',
    'body'=>'War veröffentlicht.','status'=>'published','body_format'=>'plain'];
$revokedId = $store->save(0, 1, $revoked);
$store->save($revokedId, 1, array_replace($revoked, ['status'=>'draft','withdraw'=>true]));
$store->saveStructuredItem(0, 0, ['slug'=>'struktur','title'=>'Struktur','summary'=>'','body'=>'',
    'type'=>'project','status'=>'draft'], []);
$store->saveRedirect(0, ['old_path'=>'/vorher','new_path'=>'/index.php?seite=bestand','source'=>'manual']);
"""


ASSERT_ATOMIC = """
require 'app/starter.php';
require 'app/content-update.php';
$store = starterStorage();
$valid = ['slug'=>'yyy-should-rollback','title'=>'Never saved','excerpt'=>'','body'=>'test',
    'type'=>'post','body_format'=>'plain'];
$before = $store->exportSnapshot();
$auth = $store->passwordVersion();
try {
    $store->createNewContentDrafts([$valid, array_replace($valid,['slug'=>'zzz-not-valid','status'=>'published'])]);
    throw new RuntimeException('Invalid second proposal accepted');
} catch (\\HybridCms\\ContentUpdate\\ContentUpdateException $error) {}
if ($before !== $store->exportSnapshot() || $auth !== $store->passwordVersion()) {
    throw new RuntimeException('Invalid second proposal altered the site');
}
$topics = ['primary'=>'regionalgeschichte','secondary'=>['orte']];
try {
    $store->createNewContentDrafts([$valid], [$valid['slug']=>['primary'=>'x','secondary'=>['x']]]);
    throw new RuntimeException('Invalid topic assignment accepted');
} catch (\\HybridCms\\ContentUpdate\\ContentUpdateException $error) {}
if ($before !== $store->exportSnapshot()) {
    throw new RuntimeException('Invalid topics altered the site');
}
if ($argv[1] === 'sqlite') {
    $pdo = starterSqliteConnect();
    $pdo->exec("CREATE TRIGGER test_insert_fails BEFORE INSERT ON content WHEN NEW.slug = 'zzz-test-failure' BEGIN SELECT RAISE(ABORT, 'test'); END");
} elseif ($argv[1] === 'mysql') {
    $pdo = starterMysqlConnect(starterMysqlTarget());
    $pdo->exec("CREATE TRIGGER test_insert_fails BEFORE INSERT ON content FOR EACH ROW BEGIN IF NEW.slug = 'zzz-test-failure' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test'; END IF; END");
}
if (isset($pdo)) {
    try {
        $store->createNewContentDrafts([$valid, array_replace($valid,['slug'=>'zzz-test-failure'])]);
        throw new RuntimeException('Trigger was not enforced');
    } catch (PDOException $error) {
        if ($before !== $store->exportSnapshot() || $auth !== $store->passwordVersion()) {
            throw new RuntimeException('Second insertion failed but first did not roll back');
        }
    } finally {
        $pdo->exec('DROP TRIGGER test_insert_fails');
    }
}
$topicEntry = array_replace($valid, ['slug'=>'themen-entwurf']);
$existing = array_replace($valid, ['slug'=>'bestand']);
$previous = $store->publicPage('bestand');
$result = $store->createNewContentDrafts([$topicEntry, $existing], [
    'themen-entwurf'=>$topics, 'bestand'=>$topics,
]);
$rows = array_values(array_filter($store->exportSnapshot()['content'],
    static fn(array $row): bool => $row['slug'] === 'themen-entwurf'));
if ($result['created'] !== ['themen-entwurf'] || $result['skipped'] !== ['bestand']
    || count($rows) !== 1 || $store->editorPage((int)$rows[0]['id'])['classic_topics'] !== $topics
    || $store->publicPage('themen-entwurf') !== null || $store->publicPage('bestand') !== $previous) {
    throw new RuntimeException('Topic assignment, draft status or conflict handling failed');
}
$repeat = $store->createNewContentDrafts([$topicEntry], ['themen-entwurf'=>$topics]);
if ($repeat['created'] !== [] || $repeat['skipped'] !== ['themen-entwurf']) {
    throw new RuntimeException('Topic import was not idempotent');
}
"""


ASSERT_PULL = """
require 'app/starter.php';
require 'app/content-update.php';
$store = starterStorage();
$entry = ['slug'=>'aus-github','title'=>'Aus der Quelle','excerpt'=>'','body'=>'Nur Entwurf',
    'type'=>'post','body_format'=>'plain'];
$bytes = json_encode(['format'=>\\HybridCms\\ContentUpdate\\FORMAT,'entries'=>[$entry]], JSON_THROW_ON_ERROR);
$config = ['repository'=>'example/content-fixture','commit'=>str_repeat('a',40),
    'path'=>'content/inhalte.json','sha256'=>hash('sha256',$bytes)];
starterAtomicJson(starterPrivateFile('content-update-source.json'),$config);
$transport = static function(string $url, int $limit) use ($bytes): string {
    if ($url !== 'https://raw.githubusercontent.com/example/content-fixture/' . str_repeat('a',40) . '/content/inhalte.json') {
        throw new RuntimeException('Unexpected fetch address');
    }
    return $bytes;
};
try {
    \\HybridCms\\ContentUpdate\\applyGitHub($store,str_repeat('0',64),$transport);
    throw new RuntimeException('Stale source accepted');
} catch (\\HybridCms\\ContentUpdate\\ContentUpdateException $error) {}
$first = \\HybridCms\\ContentUpdate\\applyGitHub($store,$config['sha256'],$transport);
$repeat = \\HybridCms\\ContentUpdate\\applyGitHub($store,$config['sha256'],$transport);
if ($first['created'] !== ['aus-github'] || $repeat['created'] !== [] || $repeat['skipped'] !== ['aus-github']
    || $store->publicPage('aus-github') !== null) {
    throw new RuntimeException('GitHub draft import was not private or idempotent');
}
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
    subprocess.run(["php", "-r", ASSERT_ATOMIC, driver], cwd=site, check=True, timeout=30)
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

    def response_headers(path):
        req = urllib.request.Request(base + path)
        with client.open(req, timeout=5) as response:
            return response.headers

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
        dashboard = request("/admin.php")
        assert dashboard[0] == 200 and 'data-admin-quick-actions' in dashboard[1]
        assert 'id="admin-quick-dialog"' in dashboard[1] and 'name="recent_q"' in dashboard[1]
        assert 'name="recent_status"' in dashboard[1] and "Strukturierte Datensätze" in dashboard[1]
        recent = request("/admin.php?recent_status=draft&recent_q=Alter")
        recent_list = re.search(r'<ul class="admin-recent-list">(.*?)</ul>', recent[1], re.S)
        assert recent[0] == 200 and recent_list and "Alter Entwurf" in recent_list[1] and "Bestand" not in recent_list[1]
        assert re.search(r"frame-ancestors '(?:none|self)'(?:;|$)", response_headers("/admin.php")["Content-Security-Policy"])
        assert "frame-ancestors 'none'" in response_headers("/index.php")["Content-Security-Policy"]
        admin = request(ROUTE)
        assert admin[0] == 200 and "keine gültige Quelle" in admin[1]
        assert 'class="admin-body"' in admin[1] and re.search(r'href="assets/admin\.css(?:\?[^"]*)?"', admin[1])
        assert re.search(r'href="admin\.php\?bereich=(?:betrieb|inhaltsupdate)(?:#inhaltsupdates)?" aria-current="page"', admin[1])
        assert 'id="inhaltsupdates"' in admin[1] and "JSON-Paket manuell prüfen" in admin[1]
        direct = re.search(r'<form method="post" action="(admin\.php\?bereich=[^"]+)".*?enctype="multipart/form-data"', admin[1], re.S)
        assert direct is not None, "Missing shared update form target"
        direct_path = "/" + direct.group(1).split("#", 1)[0].replace("&amp;", "&")
        assert request(direct_path)[0] == 200
        assert request(direct_path, *multipart("bad", b"{}"))[0] == 403
        stylesheet = request("/assets/admin.css")
        assert stylesheet[0] == 200 and ".admin-shell" in stylesheet[1]
        bundle = json.dumps({"format": "hybrid-cms-content-update-v1", "entries": [
            article("bestand", "Bestand", "Ein geänderter Text."),
            article("altentwurf", "Alter Entwurf", "Nicht überschreiben."),
            article("vorschlag", "Nur ein Vorschlag", CANDIDATE),
            article("struktur", "Geschützte strukturierte Adresse", "Nicht schreiben"),
            article("zurueckgezogen", "Nicht erneut", "Nicht schreiben"),
            article("vorher", "Nicht neben Redirect", "Nicht schreiben"),
        ]}).encode()
        assert request(ROUTE, *multipart("bad", bundle))[0] == 403
        assert not (site / "var/content-update-plan.json").exists()
        staged = request(direct_path, *multipart(token(admin[1]), bundle))
        assert staged[0] == 200 and "Nichts übernommen oder veröffentlicht" in staged[1], staged
        assert "Neu: 1" in staged[1] and "Abweichend: 1" in staged[1] and "Konflikt: 4" in staged[1], staged
        result = (site / "var/content-update-plan.json").read_bytes()
        assert CANDIDATE.encode() in result
        assert CANDIDATE not in staged[1]
        invalid_package = request(ROUTE, *multipart(token(staged[1]), b'{"bad":"format"}'))
        assert invalid_package[0] == 200 and "Inhaltspaket" in invalid_package[1]
        assert (site / "var/content-update-plan.json").read_bytes() == result
        assert (site / "var/storage.json").read_bytes() == config_before
        assert request("/index.php?seite=vorschlag")[0] == 404
        assert "Bestehender Artikel." in request("/index.php?seite=bestand")[1]
        assert request("/var/content-update-plan.json")[0] == 404
        assert request("/var/content-update-last-apply.json")[0] == 404
        generation = re.search(r'name="expected" value="([a-f0-9]{32})"', staged[1]).group(1)

        def apply(expected, csrf):
            fields = {"action": "apply-staged", "csrf": csrf, "expected": expected}
            return request(ROUTE, urllib.parse.urlencode(fields).encode())

        assert apply(generation, "invalid")[0] == 403
        stale = apply("0" * 32, token(staged[1]))
        assert stale[0] == 200 and "Prüfbericht ist veraltet" in stale[1]
        assert not (site / "var/content-update-last-apply.json").exists()
        applied = apply(generation, token(staged[1]))
        assert applied[0] == 200 and "1 Entwürfe angelegt. 5 bestehende" in applied[1], applied
        assert "Angelegt: vorschlag" in applied[1] and "Übersprungen: struktur" in applied[1], applied
        assert "Übersprungen: altentwurf" in applied[1] and "Übersprungen: zurueckgezogen" in applied[1]
        assert "Übersprungen: vorher" in applied[1] and "Übersprungen: bestand" in applied[1]
        assert request("/index.php?seite=vorschlag")[0] == 404
        assert request("/index.php?seite=zurueckgezogen")[0] == 404
        assert "Bestehender Artikel." in request("/index.php?seite=bestand")[1]
        assert "Alter privater Text." in request("/admin.php?bearbeiten=2")[1]
        assert "War veröffentlicht." in request("/admin.php?bearbeiten=3")[1]
        editor = request("/admin.php?bereich=inhalte")[1]
        edit = re.search(r'href="(admin\.php\?bearbeiten=\d+)"><span class="admin-content-title">Nur ein Vorschlag</span>', editor)
        assert edit is not None, "New draft absent in editor list"
        assert CANDIDATE in request("/" + edit.group(1))[1]
        repeated = apply(generation, token(applied[1]))
        assert repeated[0] == 200 and "0 Entwürfe angelegt. 6 bestehende" in repeated[1], repeated
        assert config_before == (site / "var/storage.json").read_bytes()
        subprocess.run(["php", "-r", ASSERT_PULL], cwd=site, check=True, timeout=30)
        assert request("/index.php?seite=aus-github")[0] == 404
    finally:
        server.terminate()
        server.wait(timeout=10)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--backend", choices=("json", "sqlite", "mysql"), action="append")
    args = parser.parse_args()
    for storage in args.backend or ("json", "sqlite"):
        with tempfile.TemporaryDirectory(prefix="cms-content-update-") as directory:
            copy = Path(directory)
            shutil.copytree(ROOT / "app", copy / "app")
            shutil.copytree(ROOT / "public", copy / "public")
            if (ROOT / "config").exists():
                shutil.copytree(ROOT / "config", copy / "config")
            (copy / "var").mkdir()
            run(copy, storage)
            print(f"PASS {storage}: authenticated staging and atomic create-only draft import")
