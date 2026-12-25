"""Test the live HTML entrypoints with synthetic data and every storage backend."""
from html.parser import HTMLParser
from collections.abc import Callable, Mapping
from email.message import Message
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from xml.etree import ElementTree
from typing import cast
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen


ROOT = Path(__file__).resolve().parents[1]
# The editor and public entrypoints share app/ modules. Copy the full runtime
# directory so additions (including storage traits) are exercised, not omitted.
# Keep the fixture webroot limited to the entrypoints under test.
ENTRYPOINTS = (
    "public/index.php", "public/rechtliches.php", "public/admin.php", "public/preview.php", "public/media.php",
    "public/structured.php", "public/topics.php", "public/search-metadata.php", "bin/setup.php",
)
BASE = "https://cms.example.test/dokumentation/"
TITLE = 'Ein Artikel </sCrIpT><span id="metadata-fixture">Test</span>'
EXCERPT = 'Ein Auszug mit & und "Zitat".'
PROJECTION = {
    "@context": "https://schema.org",
    "inLanguage": "de",
}


class Head(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.canonicals: list[str | None] = []
        self.icons: list[tuple[str | None, str | None]] = []
        self.blocks: list[str] = []
        self.in_metadata: bool = False
        self.markers: list[str] = []
        self.releases: list[str | None] = []
        self.open_graph: dict[str, str | None] = {}

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = dict(attrs)
        if tag == "link" and values.get("rel") == "canonical":
            self.canonicals.append(values.get("href"))
        if tag == "link" and values.get("rel") == "icon":
            self.icons.append((values.get("href"), values.get("type")))
        if tag == "script" and values.get("type") == "application/ld+json":
            self.blocks.append("")
            self.in_metadata = True
        if tag == "meta" and values.get("name") == "cms-release":
            self.releases.append(values.get("content"))
        prop = values.get("property")
        if tag == "meta" and prop is not None and prop.startswith("og:"):
            assert prop not in self.open_graph
            self.open_graph[prop] = values.get("content")
        if values.get("id") == "metadata-fixture":
            self.markers.append(tag)

    def handle_endtag(self, tag: str) -> None:
        if tag == "script":
            self.in_metadata = False

    def handle_data(self, data: str) -> None:
        if self.in_metadata:
            self.blocks[-1] += data


def parsed(html: str) -> dict[str, object] | None:
    head = Head()
    head.feed(html)
    head.close()
    assert not head.markers, "A marker escaped from the JSON data block"
    if not head.blocks:
        assert not head.canonicals and not head.open_graph, "Metadata appears without a public projection"
        return None
    assert len(head.blocks) == 1 and len(head.canonicals) == 1
    assert "<" not in head.blocks[0], "HTML raw-text delimiter escaped JSON"
    decoded: object = json.loads(head.blocks[0])
    assert isinstance(decoded, dict)
    data = cast(dict[str, object], decoded)
    assert data["url"] == head.canonicals[0] == head.open_graph["og:url"]
    assert head.open_graph["og:title"] == data.get("headline", data.get("name"))
    assert head.open_graph.get("og:description") == data.get("description")
    assert head.open_graph["og:type"] == ("article" if data["@type"] == "Article" else "website")
    return data


def request(base: str, path: str, headers: Mapping[str, str] | None = None) -> tuple[int, str, Message]:
    req = Request(base + path, headers=dict(headers or {}))
    try:
        with urlopen(req, timeout=3) as response:
            status = response.status
            assert isinstance(status, int)
            return status, response.read().decode(), response.headers
    except HTTPError as error:
        return error.code, error.read().decode(), error.headers


def run_server(
    site: Path,
    env: dict[str, str],
    check: Callable[[str, str, Message], str],
) -> str:
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    with subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", "public", "router.php"], env=env, cwd=site,
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as server:
        try:
            base = f"http://127.0.0.1:{port}"
            for _ in range(50):
                if server.poll() is not None:
                    raise RuntimeError("PHP HTTP server stopped")
                try:
                    status, home, headers = request(base, "/")
                    break
                except URLError:
                    time.sleep(0.1)
            else:
                raise RuntimeError("PHP HTTP server not ready")
            assert status == 200 and "Beispielredaktion" in home, home
            return check(base, home, headers)
        finally:
            server.terminate()
            server.wait(timeout=10)


def release_markers(html: str) -> list[str | None]:
    head = Head()
    head.feed(html)
    head.close()
    return head.releases


def no_metadata(base: str, home: str, headers: Message) -> str:
    assert parsed(home) is None and release_markers(home) == []
    status, content, _ = request(base, "/index.php?seite=oeffentlich")
    assert status == 200 and EXCERPT.replace("&", "&amp;").replace('"', "&quot;") in content, content
    assert parsed(content) is None and release_markers(content) == []
    assert request(base, "/sitemap.xml")[0] == 404
    assert request(base, "/robots.txt")[:2] == (200, "User-agent: *\nDisallow: /\n")
    return headers["Content-Security-Policy"]


def positive(base: str, home: str, headers: Message) -> str:
    assert release_markers(home) == ["cms7-test-release.01"], "Configured public home release is missing"
    assert parsed(home) == {
        **PROJECTION, "@type": "WebSite", "name": "Beispielredaktion",
        "url": BASE, "@id": BASE + "#website",
    }
    assert parsed(request(base, "/index.php", {
        "Host": "untrusted.invalid", "X-Forwarded-Host": "untrusted.invalid",
        "X-Forwarded-Proto": "http",
    })[1]) == parsed(home), "Host cannot choose canonical identity"
    path = "/index.php?seite=oeffentlich"
    status, article, _ = request(base, path)
    assert status == 200 and release_markers(article) == ["cms7-test-release.01"]
    data = parsed(article)
    assert data is not None
    date_published = data.pop("datePublished", None)
    assert isinstance(date_published, str) and re.fullmatch(r"\d{4}-\d{2}-\d{2}", date_published), data
    url = BASE + path[1:]
    assert data == {
        **PROJECTION, "@type": "Article", "url": url, "@id": url + "#article",
        "headline": TITLE, "description": EXCERPT, "mainEntityOfPage": {"@id": url},
        "isPartOf": {"@id": BASE + "#website"},
    }, data
    assert "Nicht Teil der Metadaten." in article
    status, project, _ = request(base, "/index.php?seite=beispielprojekt")
    url = BASE + "index.php?seite=beispielprojekt"
    assert status == 200 and parsed(project) == {
        **PROJECTION, "@type": "WebPage", "url": url, "@id": url,
        "name": "Projektübersicht", "isPartOf": {"@id": BASE + "#website"},
    }
    for path in ("/index.php?seite=entwurf", "/index.php?seite=nicht-da", "/index.php?seite%5B%5D=bad"):
        status, page, _ = request(base, path)
        assert status == 404 and parsed(page) is None and release_markers(page) == [] and "INTERNER_TESTINHALT" not in page
    admin_status, admin, admin_headers = request(base, "/admin.php")
    assert admin_status == 200 and parsed(admin) is None and "noindex" in (admin_headers.get("X-Robots-Tag") or ""), (
        f"Unexpected editor response: HTTP {admin_status}, headers={dict(admin_headers.items())}, body={admin[:160]!r}"
    )
    assert release_markers(admin) == [], "The editor login must not emit a release marker"
    verify_search_metadata(base)
    return headers["Content-Security-Policy"]


def verify_search_metadata(base: str) -> None:
    status, xml, headers = request(base, "/sitemap.xml", {
        "Host": "untrusted.invalid", "X-Forwarded-Host": "untrusted.invalid",
    })
    assert status == 200 and headers.get_content_type() == "application/xml"
    tree = ElementTree.fromstring(xml)
    ns = {"map": "http://www.sitemaps.org/schemas/sitemap/0.9"}
    assert tree.tag == "{http://www.sitemaps.org/schemas/sitemap/0.9}urlset"
    paths = [node.text for node in tree.findall("map:url/map:loc", ns)]
    expected = {"", "suche", "topics.php", "structured.php", "structured.php?type=chapter", "chronologie.php",
                "index.php?seite=oeffentlich", "index.php?seite=beispielprojekt",
                "topics.php?slug=oeffentliches-thema", "structured.php?slug=oeffentliches-kapitel"}
    expected.update(f"index.php?seite=seitenfenster-{i}" for i in range(52))
    assert len(set(paths)) == len(paths) and set(paths) == {BASE + path for path in expected}, paths
    for target in ("topics.php?slug=oeffentliches-thema", "structured.php?slug=oeffentliches-kapitel"):
        result, html, _ = request(base, "/" + target)
        metadata = parsed(html)
        assert result == 200 and metadata is not None and metadata["url"] == BASE + target
        assert 'aria-label="Brotkrumen"' in html and 'aria-current="page"' in html
    for target in ("index.php?seite=entwurf", "index.php?seite=zurueckgezogen",
                   "structured.php?slug=entwurf-kapitel", "topics.php?slug=zurueckgezogenes-thema"):
        result, html, _ = request(base, "/" + target)
        assert result == 404 and parsed(html) is None
    status, robots, headers = request(base, "/robots.txt")
    assert status == 200 and headers.get_content_type() == "text/plain"
    assert robots == ("User-agent: *\nDisallow: /dokumentation/admin.php\n"
                      f"Disallow: /dokumentation/preview.php\nSitemap: {BASE}sitemap.xml\n")
    for path in ("/robots.txt", "/sitemap.xml"):
        with urlopen(Request(base + path, method="HEAD"), timeout=3) as response:
            assert response.status == 200 and not response.read()
        try:
            urlopen(Request(base + path, method="POST", data=b""), timeout=3)
        except HTTPError as error:
            assert error.code == 405 and error.headers["Allow"] == "GET, HEAD"
        else:
            raise AssertionError(f"Unexpected write route: {path}")


def check_site_stylesheet(base: str, home: str, headers: Message, expected: bool) -> str:
    link = '<link rel="stylesheet" href="assets/site.css">'
    assert home.count(link) == int(expected), "The optional site stylesheet is unexpectedly linked or missing."
    status, article, _ = request(base, "/index.php?seite=oeffentlich")
    assert status == 200 and article.count(link) == int(expected)
    if expected:
        assert home.index('href="assets/public.css"') < home.index(link), "Site styles must follow the base stylesheet."
    return headers["Content-Security-Policy"]


def check_project_theme(base: str, home: str, headers: Message, theme: str, styles: tuple[str, ...]) -> str:
    link = lambda name: f'<link rel="stylesheet" href="assets/{name}">'
    expected = ["public.css", "site.css", *styles, "article-presentation.css"]
    body_class = "theme-stone starter" + (" " + theme if theme else "")
    css_links = re.findall(r'<link rel="stylesheet" href="assets/([^"]+)">', home)
    assert css_links == expected, f"Unexpected stylesheet order or set: {css_links!r}"
    assert f'<body class="{body_class}"' in home
    status, article, _ = request(base, "/index.php?seite=oeffentlich")
    assert status == 200 and f'<body class="{body_class}"' in article
    assert all(article.count(link(name)) == 1 for name in expected)
    return headers["Content-Security-Policy"]


def check_project_theme_adapter(site: Path, env: dict[str, str], assets: Path) -> None:
    for name in ("theme-fantasy.css", "theme-detail.css", "theme-business.css"):
        (assets / name).write_text("body{color:inherit}", encoding="utf-8")
    adapter = site / "app" / "site-theme.php"
    valid = """<?php
    function hybridCmsSiteTheme(): array {
        return ['class' => 'theme-fantasy', 'styles' => [
            'theme-fantasy.css', 'theme-detail.css', 'theme-fantasy.css', 'public.css', 'site.css',
            '../theme-business.css', 'missing.css', 'linked.css',
        ]];
    }
    """
    default = lambda base, home, headers: check_project_theme(base, home, headers, "", ())
    if os.name != "nt":
        candidate = site / "app" / "candidate.php"
        candidate.write_text(valid, encoding="utf-8")
        adapter.symlink_to(candidate)
        run_server(site, env, default)
        adapter.unlink()
        (assets / "linked.css").symlink_to(assets / "theme-business.css")
    adapter.write_text(
        """<?php
        function hybridCmsSiteTheme(): array {
            return ['class' => 'theme-with second-class', 'styles' => array_fill(0, 9, 'theme-business.css')];
        }
        """,
        encoding="utf-8",
    )
    run_server(site, env, default)
    adapter.write_text(valid, encoding="utf-8")
    run_server(site, env, lambda base, home, headers: check_project_theme(
        base, home, headers, "theme-fantasy", ("theme-fantasy.css", "theme-detail.css")
    ))
    adapter.write_text(valid + """
    function hybridCmsSiteClassicMetadata(array $published, array $metadata): array {
        $metadata['description'] = 'Nur klassische Metadaten';
        return $metadata;
    }
    """, encoding="utf-8")
    probe = """
    require 'app/starter.php';
    $classic = starterClassicMetadata('https://demo.example.test/', 'artikel', 'Artikel', 'post', []);
    $structured = starterStructuredMetadata('https://demo.example.test/', 'kapitel', 'Kapitel', 'chapter', 'Kapiteltext');
    exit(($classic[1]['description'] ?? null) === 'Nur klassische Metadaten'
        && ($structured[1]['description'] ?? null) === 'Kapiteltext' ? 0 : 1);
    """
    subprocess.run(["php", "-r", probe], cwd=site, env=env, check=True, timeout=20)
    subprocess.run(
        ["php", "-r", "require 'app/starter.php'; exit(function_exists('hybridCmsSiteTheme') ? 0 : 1);"],
        cwd=site, env=env, check=True, timeout=20,
    )


def check_design_presets(site: Path, env: dict[str, str], assets: Path, expected_csp: str) -> None:
    for key in ("klartext", "werkbuch", "standard"):
        filename = f"design-{key}.css"
        shutil.copyfile(ROOT / "public" / "assets" / filename, assets / filename)
    config = site / "var" / "design-preset.json"

    def probe(key: str | None):
        def check(base: str, home: str, headers: Message) -> str:
            detail, article, _ = request(base, "/index.php?seite=oeffentlich&theme=../fremd")
            assert detail == 200 and request(base, "/var/design-preset.json")[0] == 404
            for html in (home, article):
                body = re.search(r'<body class="([^"]+)"', html)
                assert body is not None
                expected = "theme-stone starter theme-fantasy" + (f" design-{key}" if key else "")
                assert body.group(1) == expected, body.group(1)
                expected_styles = ["public.css", "site.css", "theme-fantasy.css", "theme-detail.css", "article-presentation.css"]
                if key:
                    expected_styles.insert(1, f"design-{key}.css")
                assert re.findall(r'<link rel="stylesheet" href="assets/([^"]+)"', html) == expected_styles
            if key:
                css_status, css, css_headers = request(base, "/assets/design-" + key + ".css")
                assert css_status == 200 and css_headers.get_content_type() == "text/css"
                assert f"body.starter.design-{key}" in css
            assert headers["Content-Security-Policy"] == expected_csp
            return expected_csp
        return check

    run_server(site, env, probe(None))
    config.write_text(json.dumps({"schema": 1, "preset": "klartext"}), encoding="utf-8")
    run_server(site, env, probe("klartext"))
    run_server(site, dict(env, CMS_DESIGN_PRESET="werkbuch"), probe("werkbuch"))
    run_server(site, dict(env, CMS_DESIGN_PRESET="standard"), probe("standard"))
    run_server(site, dict(env, CMS_DESIGN_PRESET="../werkbuch"), probe("klartext"))
    config.write_text(json.dumps({"schema": 1, "preset": "werkbuch", "css": "https://example.test/"}), encoding="utf-8")
    run_server(site, env, probe(None))
    config.write_text(json.dumps({"schema": 2, "preset": "werkbuch"}), encoding="utf-8")
    run_server(site, env, probe(None))
    config.write_text("x" * 513, encoding="utf-8")
    run_server(site, env, probe(None))
    if os.name != "nt":
        config.unlink()
        source = site / "var" / "linked-preset.json"
        source.write_text(json.dumps({"schema": 1, "preset": "werkbuch"}), encoding="utf-8")
        config.symlink_to(source)
        run_server(site, env, probe(None))
        config.unlink()
    (assets / "design-werkbuch.css").unlink()
    run_server(site, dict(env, CMS_DESIGN_PRESET="werkbuch"), probe(None))


def check_favicon(base: str, home: str, headers: Message, expected: tuple[str, str] | None) -> str:
    status, article, _ = request(base, "/index.php?seite=oeffentlich")
    assert status == 200
    for html in (home, article):
        head = Head()
        head.feed(html)
        head.close()
        assert head.icons == ([] if expected is None else [expected]), head.icons
    if expected is not None:
        href, mime = expected
        with urlopen(base + "/" + href, timeout=3) as response:
            assert response.status == 200 and response.headers.get_content_type() == mime
            assert response.read(), "Configured icon did not return content."
    return headers["Content-Security-Policy"]


def check_site_favicon_adapter(site: Path, env: dict[str, str], expected_csp: str) -> None:
    adapter = site / "app" / "site-theme.php"
    icon = site / "public" / "favicon.svg"
    svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 2"><circle cx="1" cy="1" r="1"/></svg>'
    original = run_server(site, env, lambda _base, home, _headers: home)
    icon.write_text(svg, encoding="utf-8")
    assert run_server(site, env, lambda _base, home, _headers: home) == original, (
        "Adding a local SVG without an adapter must not change the neutral output."
    )

    def hook(result: str) -> None:
        adapter.write_text(
            "<?php\nfunction hybridCmsSiteFavicon(StarterStorage $store): mixed { return " + result + "; }\n",
            encoding="utf-8",
        )

    def check(expected: tuple[str, str] | None) -> None:
        csp = run_server(site, env, lambda base, home, headers: check_favicon(base, home, headers, expected))
        assert csp == expected_csp

    hook("null")
    check(("favicon.svg", "image/svg+xml"))
    icon.unlink()
    if os.name != "nt":
        candidate = site / "public" / "candidate.svg"
        candidate.write_text(svg, encoding="utf-8")
        icon.symlink_to(candidate)
        check(None)
        icon.unlink()
    hook("'https://example.test/not-an-allowed-icon.svg'")
    check(None)

    fixtures = r"""
    require 'app/starter.php';
    $store = starterStorage();
    $store->migrateMedia();
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();
    $fields = ['alt_text'=>'Synthetic icon','creator'=>'Fixture','license'=>'Fixture rights'];
    $make = static function(string $bytes, string $name) use ($store, $fields): int {
        return HybridCms\Media\storeBytes($store, $bytes, $name,
            $fields + ['revision'=>HybridCms\Media\state($store)['revision']]);
    };
    $publish = static function(int $id) use ($store): void {
        HybridCms\Media\update($store, ['revision'=>HybridCms\Media\state($store)['revision'],
            'media_id'=>$id,'media_version'=>1], 'publish-media');
    };
    $draft = $make($bytes, 'draft.png');
    $published = $make($bytes, 'published.png');
    $publish($published);
    $pdf = $make("%PDF-1.4\n%%EOF\n", 'file.pdf');
    $publish($pdf);
    $thumb = HybridCms\Media\item($store, $published)['variants']['thumbnail']['path'];
    echo json_encode([$draft, $published, $pdf, $thumb], JSON_THROW_ON_ERROR);
    """
    draft, published, pdf, thumb = json.loads(subprocess.run(
        ["php", "-r", fixtures], cwd=site, env=env, check=True, timeout=20, capture_output=True, text=True,
    ).stdout)
    hook(str(draft))
    check(None)
    hook(str(pdf))
    check(None)
    hook(str(published))
    check((f"media.php?id={published}&variant=thumbnail", "image/png"))
    (site / "var" / thumb).unlink()
    icon.write_text(svg, encoding="utf-8")
    check(("favicon.svg", "image/svg+xml"))


def main() -> None:
    driver = sys.argv[1]
    assert driver in {"json", "sqlite", "mysql"}
    with tempfile.TemporaryDirectory(prefix="cms-schema-http-") as directory:
        site = Path(directory)
        (site / "var").mkdir(mode=0o700)
        shutil.copytree(ROOT / "app", site / "app")
        for file in ENTRYPOINTS:
            dst = site / file
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / file, dst)
        # Mirror Apache's two internal aliases in the PHP loopback fixture.
        (site / "router.php").write_text("""<?php
        $paths = ['/robots.txt'=>'robots', '/sitemap.xml'=>'sitemap'];
        $document = $paths[parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)] ?? null;
        if ($document === null) { return false; }
        $_GET = ['document'=>$document];
        require __DIR__ . '/public/search-metadata.php';
        """, encoding="utf-8")
        env = dict(os.environ)
        env.pop("CMS_PUBLIC_BASE_URL", None)
        env.pop("CMS_PUBLIC_RELEASE_ID", None)
        env.pop("CMS_DESIGN_PRESET", None)
        subprocess.run(["php", "bin/setup.php", "Beispielredaktion", driver], cwd=site, env=env,
                       check=True, timeout=20)
        fixture = """
        require 'app/starter.php';
        putenv('CMS_PUBLIC_BASE_URL=https://cms.example.test/dokumentation/');
        if (starterPageMetadata('Beispielredaktion', false, [
            'status'=>'draft', 'type'=>'post', 'slug'=>'entwurf', 'title'=>'INTERNER_TESTINHALT'
        ]) !== null) {
            throw new RuntimeException('Draft metadata escaped the public visibility filter.');
        }
        $example = ['body'=>'Nicht Teil der Metadaten.', 'body_format'=>'plain', 'excerpt'=>''];
        $s = starterStorage();
        $s->save(0, 1, array_replace($example, ['slug'=>'oeffentlich','title'=>$argv[1],
            'excerpt'=>$argv[2],'type'=>'post','status'=>'published']));
        $s->save(0, 1, array_replace($example, ['slug'=>'beispielprojekt','title'=>'Projektübersicht',
            'type'=>'project','status'=>'published']));
        $s->save(0, 1, array_replace($example, ['slug'=>'entwurf','title'=>'INTERNER_TESTINHALT',
            'type'=>'post','status'=>'draft']));
        $withdrawn = array_replace($example, ['slug'=>'zurueckgezogen','title'=>'Nicht indexieren',
            'type'=>'post','status'=>'published']);
        $withdrawnId = $s->save(0, 1, $withdrawn);
        $s->save($withdrawnId, 1, array_replace($withdrawn, ['status'=>'draft', 'withdraw'=>true]));
        for ($i = 0; $i < 52; $i++) {
            $s->save(0, 1, array_replace($example, ['slug'=>'seitenfenster-' . $i,
                'title'=>'Seitenfenster ' . $i,'type'=>$i === 0 ? 'page' : 'post','status'=>'published']));
        }
        foreach ([
            ['topic','published','oeffentliches-thema'],
            ['chapter','published','oeffentliches-kapitel'],
            ['chapter','draft','entwurf-kapitel'],
            ['topic','withdrawn','zurueckgezogenes-thema'],
        ] as [$type,$status,$slug]) {
            $item = ['type'=>$type,'status'=>$status === 'withdrawn' ? 'published' : $status,'slug'=>$slug,
                'title'=>$slug,'summary'=>'Synthetische Zusammenfassung','body'=>'Synthetischer Inhalt.'];
            $id = $s->saveStructuredItem(0, 0, $item, []);
            if ($status === 'withdrawn') {
                $s->saveStructuredItem($id, 1, array_replace($item, ['status'=>'withdrawn']), []);
            }
        }
        """
        subprocess.run(["php", "-r", fixture, TITLE, EXCERPT], cwd=site, env=env, check=True, timeout=20)
        original_csp = run_server(site, env, no_metadata)
        assert run_server(site, dict(env, CMS_PUBLIC_BASE_URL=BASE, CMS_PUBLIC_RELEASE_ID="cms7-test-release.01"),
                          positive) == original_csp
        (site / "config").mkdir(exist_ok=True)
        config = site / "config" / "legal-pages.json"
        config.write_text('["entwurf","zurueckgezogen","beispielprojekt"]', encoding="utf-8")
        def legal_probe(base, _home, _headers):
            assert request(base, "/rechtliches.php")[0] == 404
        run_server(site, env, legal_probe)
        config.write_text('["seitenfenster-0","entwurf","zurueckgezogen","seitenfenster-0"]', encoding="utf-8")
        def legal_visible(base, home, _headers):
            status, html, _ = request(base, "/rechtliches.php")
            assert status == 200 and html.count('href="index.php?seite=seitenfenster-0"') == 1
            assert 'INTERNER_TESTINHALT' not in html and '?seite=entwurf' not in html and '?seite=zurueckgezogen' not in html
            assert 'href="rechtliches.php">Rechtliches</a>' in home
        run_server(site, env, legal_visible)
        config.unlink()
        run_server(site, dict(env, CMS_PUBLIC_RELEASE_ID='invalid "<release>'), no_metadata)
        invalid = (
            "https://127.0.0.1:8000", "https://localhost", "https://dev.site.localhost",
            "http://cms.example.test", "https://user:pass@cms.example.test",
            "https://cms.example.test/?a=b", "https://cms.example.test/#part",
            "https://cms.example.test/../unsicher", "https://cms.example.test/%2e%2e",
        )
        for bad in invalid:
            run_server(site, dict(env, CMS_PUBLIC_BASE_URL=bad), no_metadata)

        run_server(site, env, lambda base, home, headers: check_site_stylesheet(base, home, headers, False))
        identity = site / "app" / "site-theme.php"
        identity.write_text("<?php function hybridCmsSitePublicBaseUrl() { return '" + BASE + "'; }",
                            encoding="utf-8")
        run_server(site, dict(env, CMS_PUBLIC_RELEASE_ID="cms7-test-release.01"), positive)
        run_server(site, dict(env, CMS_PUBLIC_BASE_URL="http://bad.example.test/"), no_metadata)
        identity.unlink()

        # The same adapter decides whether a registered public route is
        # linked in navigation and in search-engine inventories. Published
        # records and all other routes remain untouched.
        hidden = {"topics.php", "structured.php?type=chapter",
                  "index.php?seite=oeffentlich", "structured.php?slug=oeffentliches-kapitel"}
        def sitemap_set(base, _home, _headers):
            status, xml, _ = request(base, "/sitemap.xml")
            assert status == 200
            return json.dumps(sorted(node.text for node in ElementTree.fromstring(xml).findall(
                "{http://www.sitemaps.org/schemas/sitemap/0.9}url/{http://www.sitemaps.org/schemas/sitemap/0.9}loc")))
        baseline = set(json.loads(run_server(site, dict(env, CMS_PUBLIC_BASE_URL=BASE), sitemap_set)))
        identity.write_text("""<?php
function hybridCmsSitePublicRouteHrefVisible(string $href, StarterStorage $store): bool {
    return !in_array($href, ['topics.php','structured.php?type=chapter',
        'index.php?seite=oeffentlich','structured.php?slug=oeffentliches-kapitel'], true);
}
""", encoding="utf-8")
        filtered = set(json.loads(run_server(site, dict(env, CMS_PUBLIC_BASE_URL=BASE), sitemap_set)))
        assert filtered == baseline - {BASE + path for path in hidden}, (baseline, filtered)
        assert BASE + "index.php?seite=entwurf" not in filtered
        identity.unlink()

        asset_dir = site / "public" / "assets"
        asset_dir.mkdir()
        style = asset_dir / "site.css"
        if os.name != "nt":
            alternate = asset_dir / "alternate.css"
            alternate.write_text("body{color:inherit}", encoding="utf-8")
            style.symlink_to(alternate)
            run_server(site, env, lambda base, home, headers: check_site_stylesheet(base, home, headers, False))
            style.unlink()
        style.write_text("body{color:inherit}", encoding="utf-8")
        run_server(site, env, lambda base, home, headers: check_site_stylesheet(base, home, headers, True))
        check_project_theme_adapter(site, env, asset_dir)
        check_design_presets(site, env, asset_dir, original_csp)
        check_site_favicon_adapter(site, env, original_csp)
    print(f"JSON-LD HTTP checks passed ({driver}).")


if __name__ == "__main__":
    main()
