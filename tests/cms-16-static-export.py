#!/usr/bin/env python3
"""Production export regression; real PHP public projection, synthetic data only."""
import argparse
import os
import runpy
from pathlib import Path
import shutil
import subprocess
import tempfile
from unittest.mock import patch
from html.parser import HTMLParser
from urllib.parse import urljoin, urlsplit
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[1]
fixture_env = runpy.run_path(str(ROOT / "tests/content-relations.py"))["fixture_env"]
BASE = "https://example.test/unter/pfad/"
PRIVATE = ("PRIVATE_FIXTURE", "DRAFT_FIXTURE", "CMS03_WITHDRAWN_FIXTURE",
           "PRIVATE_STORAGE_SECRET", "TMP_CLOSURE_NOT_FOR_STATIC_DEMO")
FIXTURE = r"""<?php
require_once __DIR__ . '/app/storage.php';
require_once __DIR__ . '/app/media.php';
$store = starterStorage();
$store->setPassword(password_hash('PRIVATE_STORAGE_SECRET', PASSWORD_DEFAULT));
$media = $store->mediaState()['revision'];
$bytes = file_get_contents(__DIR__ . '/public/assets/images/beispiel.png');
$id = \HybridCms\Media\storeBytes($store, $bytes, 'beispiel.png', [
    'revision'=>$media, 'alt_text'=>'Freigegebenes Bild', 'creator'=>'Testredaktion', 'license'=>'CC0'
]);
\HybridCms\Media\update($store, [
    'revision'=>$store->mediaState()['revision'], 'media_id'=>$id, 'media_version'=>1,
], 'publish-media');
$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer <<>>\n%%EOF\n";
$publicPdf = \HybridCms\Media\storeBytes($store, $pdf, 'freigabe.pdf', ['revision'=>$store->mediaState()['revision']]);
\HybridCms\Media\update($store, [
    'revision'=>$store->mediaState()['revision'], 'media_id'=>$publicPdf, 'media_version'=>1,
], 'publish-media');
\HybridCms\Media\storeBytes($store, $pdf, 'privates-dokument.pdf', ['revision'=>$store->mediaState()['revision']]);

// Non-musical silent PCM: no recordings or copyrighted content.
$pcm = str_repeat("\0", 1600);
$wav = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' .
    pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
$audioCreate = static function(string $name, string $status) use ($store, $wav): int {
    $id = \HybridCms\Media\storeBytes($store, $wav, $name . '.wav', [
        'revision'=>$store->mediaState()['revision'], 'creator'=>'Synthetische Testquelle',
        'license'=>$status === 'review' ? \HybridCms\Media\ARCHIVE_REVIEW_REQUIRED : 'CC0',
    ]);
    if (in_array($status, ['published','withdrawn'], true)) {
        \HybridCms\Media\update($store, ['revision'=>$store->mediaState()['revision'],'media_id'=>$id,'media_version'=>1], 'publish-media');
        if ($status === 'withdrawn') {
            \HybridCms\Media\update($store, ['revision'=>$store->mediaState()['revision'],'media_id'=>$id,
                'media_version'=>\HybridCms\Media\item($store,$id)['version']], 'withdraw-media');
        }
    }
    if ($status === 'review') {
        try {
            \HybridCms\Media\update($store, ['revision'=>$store->mediaState()['revision'],'media_id'=>$id,'media_version'=>1], 'publish-media');
            throw new \LogicException('Ungeklärtes Audio wurde freigegeben');
        } catch (\InvalidArgumentException $expected) {}
    }
    return $id;
};
$publicAudio = $audioCreate('Synthetische Stille', 'published');
$privateAudio = $audioCreate('PRIVATE_AUDIO_DRAFT', 'draft');
$withdrawnAudio = $audioCreate('PRIVATE_AUDIO_WITHDRAWN', 'withdrawn');
$reviewAudio = $audioCreate('PRIVATE_AUDIO_RIGHTS', 'review');
$store->save(0, 1, [
    'slug'=>'medien-freigabe','title'=>'Medien-Freigabe','type'=>'page','status'=>'published',
    'excerpt'=>'Freigabe eines Bildes und eines lokalen Links.',
    'body_format'=>'structured','body'=>"[Öffentlicher Beitrag](index.php?seite=erste-inhalte)\n\n![Bild](assets/images/beispiel.png)\n\n![Freigegebenes Bild](media:$id)\n\n[Dokument](media:$publicPdf)\n\n[Stille als Audiobeispiel](media:$publicAudio)\n\n[Nicht freigegeben](media:$privateAudio)\n\n[Zurückgenommen](media:$withdrawnAudio)\n\n[Rechte offen](media:$reviewAudio)"
]);
// A separate ordinary published page, not a demo-only or private fixture.
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$schedule = [
    'timezone'=>'Europe/Berlin',
    'week'=>['mon'=>[['08:00','12:00'], ['14:00','17:00']], 'fri'=>[['08:00','12:30']]],
    'checked_at'=>'2026-01-02',
    'directions'=>"Öffentlicher Beispielweg & Haltestelle",
    'representation'=>'Öffentliche Mustervertretung',
    'closures'=>[
        ['date'=>'2000-01-01','reason'=>'STATIC_OMIT_PAST_CLOSURE'],
        ['date'=>$now->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d'),'reason'=>'STATIC_OMIT_CURRENT_CLOSURE'],
        ['date'=>'2099-12-24','reason'=>'STATIC_OMIT_FUTURE_CLOSURE'],
    ],
    'notices'=>[
        ['from'=>'2000-01-01T10:00:00Z','until'=>'2000-01-02T10:00:00Z','text'=>'STATIC_OMIT_PAST_NOTICE'],
        ['from'=>$now->modify('-2 hours')->format(DATE_ATOM),'until'=>$now->modify('+2 hours')->format(DATE_ATOM),'text'=>'STATIC_OMIT_ACTIVE_NOTICE'],
        ['from'=>'2099-12-24T10:00:00Z','until'=>'2099-12-25T10:00:00Z','text'=>'STATIC_OMIT_FUTURE_NOTICE'],
    ],
];
$store->save(0, 1, [
    'slug'=>'regulaere-zeiten','title'=>'Reguläre Zeiten der Musterstelle','type'=>'page','status'=>'published',
    'excerpt'=>'Öffentliches Testbeispiel einer Anlaufstelle.','body_format'=>'structured',
    'body'=>':::block opening-hours ' . json_encode($schedule, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
]);
"""
# Hash every application table in the disposable schema, with stable row order.
# Never emit the database contents or credentials, even when a test fails.
SQL_SNAPSHOT = r"""<?php
require_once __DIR__ . '/app/storage.php';
$pdo = starterMysqlConnect(starterMysqlTarget());
$tables = array_column($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM), 0);
sort($tables, SORT_STRING);
if ($tables === []) { throw new RuntimeException('Leere Testdatenbank.'); }
$hash = hash_init('sha256');
foreach ($tables as $table) {
    if (!preg_match('/\\A[a-z0-9_]+\\z/D', $table)) { throw new RuntimeException('Unerwartete Testtabelle.'); }
    $rows = $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
    $encoded = array_map(static fn(array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows);
    sort($encoded, SORT_STRING);
    hash_update($hash, json_encode([$table, $encoded], JSON_THROW_ON_ERROR));
}
echo hash_final($hash);
"""
PNG = bytes.fromhex("89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d49444154789c63606060f80f0001040100a9e3dc0b0000000049454e44ae426082")


def run(*args, expected=0, **kwargs):
    result = subprocess.run(args, text=True, capture_output=True, **kwargs)
    assert result.returncode == expected, (args, result.stderr, result.stdout)
    return result


class Document(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links = []
        self.canonicals = []
        self.og = []
        self.ids = set()

    def handle_starttag(self, tag, raw):
        attrs = dict(raw)
        assert not tag in {"form", "iframe", "object", "embed"}
        if tag == "script":
            assert attrs == {"type": "application/ld+json"}
        if "id" in attrs:
            self.ids.add(attrs["id"])
        for attr in ("href", "src"):
            if attr not in attrs:
                continue
            if attrs.get("rel") == "canonical":
                self.canonicals.append(attrs[attr])
                continue
            self.links.append(attrs[attr])
        if attrs.get("property") == "og:url":
            self.og.append(attrs["content"])


def backend_environment(backend):
    if backend != "mariadb":
        return fixture_env(backend)
    # This fixture provisions tables: refuse every target except the isolated CI
    # loopback container. starterSetup separately requires an empty schema.
    if (os.environ.get("HYBRID_CMS_TEST_DATABASE") != "ephemeral-mariadb"
            or os.environ.get("CMS_DB_HOST") != "127.0.0.1"
            or os.environ.get("CMS_DB_NAME") != "hybrid_cms_ci"
            or os.environ.get("CMS_DB_USER") != "hybrid_cms_ci"
            or not os.environ.get("CMS_DB_PORT", "").isdigit()
            or not 1 <= int(os.environ["CMS_DB_PORT"]) <= 65535
            or not os.environ.get("CMS_DB_PASSWORD")):
        raise RuntimeError("Only a disposable loopback MariaDB fixture is allowed.")
    return fixture_env("mysql")


def storage_snapshot(site, backend, env):
    if backend == "mariadb":
        digest = run("php", str(site / "snapshot.php"), cwd=site, env=env).stdout
        assert len(digest) == 64 and all(char in "0123456789abcdef" for char in digest)
        return digest
    storage_file = site / ("var/content.json" if backend == "json" else "var/site.sqlite")
    return storage_file.read_bytes()


def test(root, backend):
    env = backend_environment(backend)
    site = root / "site"
    for folder in ("app","bin","public","config","demo"):
        shutil.copytree(ROOT / folder, site / folder)
    (site / "var").mkdir()
    (site / ".synthetic-demo").touch()
    seed = site / "demo/seed.php"
    if backend != "json":
        content = seed.read_text()
        assert "starterSetup('Hybrid CMS · Demo','json');" in content
        driver = "mysql" if backend == "mariadb" else backend
        content = content.replace("starterSetup('Hybrid CMS · Demo','json');", f"starterSetup('Hybrid CMS · Demo','{driver}');")
        # Only the existing JSON demo's final normalization is backend-specific.
        content = content.split("// The catalogue orders public snapshots")[0]
        seed.write_text(content)
    run("php", str(seed), str(site), cwd=site, env=env)
    (site / "var/private.txt").write_text("PRIVATE_STORAGE_SECRET")
    # Contact may be enabled in the live CMS: messages and entrypoints stay private/not exported.
    (site / "var/contact-settings.json").write_text('{"schema":1,"enabled":true}')
    (site / "var/contact-inbox.json").write_text('{"private":"PRIVATE_STORAGE_SECRET"}')
    (site / "private.php").write_text("<?php echo 'PRIVATE_STORAGE_SECRET';")
    # Use PHP-GD to create a valid fixture rather than relying on platform PNG encoders.
    image_dir = site / "public/assets/images"
    image_dir.mkdir(exist_ok=True)
    run("php", "-r", 'imagepng(imagecreatetruecolor(1,1), $argv[1]);', str(image_dir / "beispiel.png"), env=env)
    (image_dir / "unreferenziert.png").write_bytes(PNG)
    (site / "fixture.php").write_text(FIXTURE)
    run("php", str(site / "fixture.php"), cwd=site, env=env)
    if backend == "mariadb":
        (site / "snapshot.php").write_text(SQL_SNAPSHOT)
    snapshot = storage_snapshot(site, backend, env)
    exported = []
    for name in ("first", "second"):
        target = root / name
        run("python3", str(site / "bin/export-static.py"), "--output", str(target), "--public-base-url", BASE, cwd=site, env=env)
        files = {path.relative_to(target).as_posix():path.read_bytes() for path in target.rglob("*") if path.is_file()}
        exported.append(files)
    assert exported[0] == exported[1], "Different files across identical builds."
    files = exported[0]
    if backend == "mariadb":
        secret = env["CMS_DB_PASSWORD"].encode()
        assert all(secret not in data for data in files.values()), "SQL credentials in output."
    assert storage_snapshot(site, backend, env) == snapshot, "Export changed the source datastore."
    # A narrowly authorized neutral program asset is not an editorial image-root expansion.
    for name in ("heimatatlas-bildmarke.webp", "heimatatlas-landschaft.webp"):
        source_path = "assets/design/" + name
        response = subprocess.run(["php", str(site / "bin/static-export-source.php"), "local-image", source_path],
                                  cwd=site, env=env, capture_output=True, check=True)
        assert response.stdout.startswith(b"image/webp\nRIFF")
    unrelated = site / "public/assets/design/not-approved.webp"
    unrelated.write_bytes((site / "public/assets/design/heimatatlas-bildmarke.webp").read_bytes())
    denied = subprocess.run(["php", str(site / "bin/static-export-source.php"), "local-image", "assets/design/not-approved.webp"],
                            cwd=site, env=env, capture_output=True)
    assert denied.returncode == 3 and denied.stdout == b""
    if backend == "json":
        atlas_target = root / "atlas"
        run("python3", str(site / "bin/export-static.py"), "--output", str(atlas_target), "--public-base-url", BASE,
            cwd=site, env=dict(env, CMS_DESIGN_PRESET="heimatatlas"))
        atlas_home = (atlas_target / "index.html").read_text()
        assert 'src="assets/design/heimatatlas-bildmarke.webp"' in atlas_home
        assert (atlas_target / "assets/design/heimatatlas-landschaft.webp").is_file()
        assert not (atlas_target / "assets/design/not-approved.webp").exists()
        assert storage_snapshot(site, backend, env) == snapshot

    # Real CMS-16 export for every backend: stable local-time weekly plan,
    # explicit lunch gap and review date, with no frozen current state.
    hours = files["seite-regulaere-zeiten.html"].decode("utf-8")
    assert '<h2>Reguläre Öffnungszeiten</h2>' in hours
    assert 'aria-label="Reguläre Öffnungszeiten"' in hours
    assert "Ortszeit (Europe/Berlin)" in hours
    assert "<dt>Montag</dt><dd>08:00–12:00 Uhr, 14:00–17:00 Uhr (dazwischen geschlossen)</dd>" in hours
    assert "<dt>Dienstag</dt><dd>Geschlossen</dd>" in hours
    assert "<dt>Freitag</dt><dd>08:00–12:30 Uhr</dd>" in hours
    assert "<dt>Sonntag</dt><dd>Geschlossen</dd>" in hours
    assert hours.count("<dt>") == hours.count("<dd>") == 7
    assert '<time datetime="2026-01-02">02.01.2026</time>' in hours
    assert "Öffentlicher Beispielweg &amp; Haltestelle" in hours and "Öffentliche Mustervertretung" in hours
    assert 'aria-current="date"' not in hours and "Heute geschlossen" not in hours
    assert "opening-hours-now" not in hours and "opening-hours-closures" not in hours and "opening-hours-notices" not in hours
    assert "<form" not in hours and "STATIC_OMIT_" not in hours
    assert "seite-medien-freigabe.html" in files
    assert "assets/images/beispiel.png" in files
    assert "media/1-medium.png" in files
    assert "media/2-original.pdf" in files
    assert not any(name.startswith("media/3-") for name in files)
    assert 'download="download"' in files["seite-medien-freigabe.html"].decode()
    audio_page = files["seite-medien-freigabe.html"].decode()
    assert "Stille als Audiobeispiel" in audio_page
    assert audio_page.count("Audio nur auf der Website verfügbar.") == 1
    assert "<audio" not in audio_page and "Audio herunterladen" not in audio_page
    assert not any(name.endswith((".wav",".mp3",".ogg")) for name in files)
    assert all(not name.startswith(("media/4-","media/5-","media/6-","media/7-")) for name in files)
    assert all(b"PRIVATE_AUDIO_" not in content for content in files.values())
    for identifier in ("4","5","6","7"):
        response = run("php", str(site / "bin/static-export-source.php"), "media", identifier,
                       "original", cwd=site, env=env, expected=4)
        assert not response.stdout
    assert "assets/images/unreferenziert.png" not in files
    assert "thema-geschichte.html" in files and "sammlung-reference-thema-recherche.html" in files
    assert "inhalt-beispielreferenz.html" in files
    assert "seite-interner-testentwurf.html" not in files
    assert "inhalt-entwurf-beispielkapitel.html" not in files
    assert "inhalt-zurueckgezogene-quelle.html" not in files
    assert all(not name.endswith((".php", ".sqlite", ".json")) for name in files)
    pages = sorted(name for name in files if name.endswith(".html"))
    for name in pages:
        data = files[name].decode("utf-8")
        assert all(marker not in data for marker in PRIVATE), name
        assert "STATIC_OMIT_" not in data, name
        assert "Jetzt geöffnet" not in data and "Jetzt geschlossen" not in data
        assert 'href="admin.php"' not in data and 'href="contact.php"' not in data and 'data-preview="true"' not in data
        doc = Document()
        doc.feed(data)
        canonical = BASE if name == "index.html" else BASE + name
        assert doc.canonicals == [canonical] and doc.og == [canonical], name
        for href in doc.links:
            rel = urlsplit(href)
            if rel.scheme:
                continue
            if not rel.path:
                assert rel.fragment in doc.ids, (name, href)
                continue
            assert rel.path in files and not rel.query and not rel.path.startswith("/"), (name, href)
            assert urlsplit(urljoin(BASE+name, href)).path == "/unter/pfad/" + rel.path
    sitemap = ElementTree.fromstring(files["sitemap.xml"])
    loc = "{http://www.sitemaps.org/schemas/sitemap/0.9}url/{http://www.sitemaps.org/schemas/sitemap/0.9}loc"
    assert [entry.text for entry in sitemap.findall(loc)] == [BASE if name == "index.html" else BASE+name for name in pages]
    assert files["robots.txt"].endswith((BASE+"sitemap.xml\n").encode())
    run("python3", str(site / "bin/export-static.py"), "--output", str(root / "first"), "--public-base-url", BASE, cwd=site, env=env, expected=1)
    run("python3", str(site / "bin/export-static.py"), "--output", str(root / "bad"), "--public-base-url", "http://example.test/", cwd=site, env=env, expected=1)
    assert not (root / "bad").exists()
    # An output within the installation can never overwrite data or be publicly served accidentally.
    run("python3", str(site / "bin/export-static.py"), "--output", str(site / "public/exports"), "--public-base-url", BASE, cwd=site, env=env, expected=1)
    assert not (site / "public/exports").exists()
    print("CMS-16: deterministic projection, no private data, same-site links, media allowlist and fresh output verified.")


def python_only(root):
    # A missing or wrongly configured disposable DB must never cause DB setup.
    with patch.dict(os.environ, {}, clear=True):
        try:
            backend_environment("mariadb")
        except RuntimeError:
            pass
        else:
            raise AssertionError("Unsafe MariaDB fixture target accepted.")
    functions = runpy.run_path(str(ROOT / "bin/export-static.py"))
    pages = functions["public_routes"]({
        "classic":["eins"], "topics":["thema"], "structured":["detail"],
        "legal":False, "chronologyPages":2,
    })
    release = functions["Release"](BASE, pages, root)
    assert release.link("index.php?seite=eins") == "seite-eins.html"
    assert release.link("structured.php?type=project&topic=thema") == "sammlung-project-thema-thema.html"
    assert release.link("chronologie.php?q=&kind=&sort=event_desc&page=2") == "chronologie-2.html"
    assert release.link("admin.php") is None
    assert release.link("index.php?seite=entwurf") is None
    assert release.link("../../var/storage.json") is None
    assert release.link("https://example.test/unter/pfad/admin.php") is None
    assert release.link("https://user:password@example.org/path") is None
    assert release.link("https://example.org/article") == "https://example.org/article"
    document = functions["StaticHTML"](release, "seite-eins.html")
    document.feed('<!doctype html><html><head><title>Seite &amp; Text</title>'
                  '<script type="application/ld+json">{"@type":"Article","url":"https://example.test/unter/pfad/index.php?seite=eins","@id":"https://example.test/unter/pfad/index.php?seite=eins#article"}</script>'
                  '</head><body><main id="inhalt"><a href="admin.php">Redaktion</a>'
                  '<a href="index.php?seite=eins">Eins</a><a href="index.php?seite=entwurf">Nicht verlinkt</a>'
                  '<form method="get" action="suche.php"><input name="q"></form></main></body></html>')
    html = document.finish().decode()
    assert "Redaktion" not in html and "entwurf" not in html and "<form" not in html
    assert 'href="seite-eins.html"' in html and 'href="'+BASE+'seite-eins.html"' in html
    assert BASE + "seite-eins.html#article" in html
    assert "Seite &amp; Text" in html and "&amp;amp;" not in html
    for unsafe in ("<script>alert(1)</script>", '<img src="https://example.org/x.png">', '<style>body{}</style>'):
        document = functions["StaticHTML"](release, "index.html")
        try:
            document.feed(unsafe)
        except ValueError:
            continue
        raise AssertionError("Unsafe resource accepted")
    print("CMS-16 Python route, metadata and HTML safety tests passed.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--python-only", action="store_true")
    parser.add_argument("--backend", choices=("json","sqlite","mariadb"), default="json")
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="cms16-") as directory:
        python_only(Path(directory))
        if not args.python_only:
            test(Path(directory), args.backend)
