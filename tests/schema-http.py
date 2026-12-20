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
from typing import cast
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen


ROOT = Path(__file__).resolve().parents[1]
# Copy only the PHP runtime needed by public-page, preview, and editor entrypoints.
RUNTIME = (
    "app/bootstrap.php", "app/format.php", "app/accessibility.php", "app/visibility.php",
    "app/content-model.php", "app/storage.php", "app/relations.php", "app/plugins.php",
    "app/diff.php", "app/versions.php", "app/restore.php", "app/redirects.php",
    "app/backup.php", "app/backup-integrity.php",
    "app/admin-layout.php", "app/admin-workspace.php", "app/admin-structured.php", "app/views/admin-structured.php",
    "app/calculator.php", "app/admin-calculator.php",
    "app/starter.php", "app/preview.php", "public/index.php", "public/admin.php",
    "public/preview.php", "bin/setup.php",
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
        self.blocks: list[str] = []
        self.in_metadata: bool = False
        self.markers: list[str] = []
        self.releases: list[str | None] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = dict(attrs)
        if tag == "link" and values.get("rel") == "canonical":
            self.canonicals.append(values.get("href"))
        if tag == "script" and values.get("type") == "application/ld+json":
            self.blocks.append("")
            self.in_metadata = True
        if tag == "meta" and values.get("name") == "cms-release":
            self.releases.append(values.get("content"))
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
        assert not head.canonicals, "Canonical appears without a public projection"
        return None
    assert len(head.blocks) == 1 and len(head.canonicals) == 1
    assert "<" not in head.blocks[0], "HTML raw-text delimiter escaped JSON"
    decoded: object = json.loads(head.blocks[0])
    assert isinstance(decoded, dict)
    data = cast(dict[str, object], decoded)
    assert data["url"] == head.canonicals[0]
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
    with subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", "public"], env=env, cwd=site,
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
    return headers["Content-Security-Policy"]


def main() -> None:
    driver = sys.argv[1]
    assert driver in {"json", "sqlite", "mysql"}
    with tempfile.TemporaryDirectory(prefix="cms-schema-http-") as directory:
        site = Path(directory)
        (site / "var").mkdir(mode=0o700)
        for file in RUNTIME:
            dst = site / file
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / file, dst)
        env = dict(os.environ)
        env.pop("CMS_PUBLIC_BASE_URL", None)
        env.pop("CMS_PUBLIC_RELEASE_ID", None)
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
        """
        subprocess.run(["php", "-r", fixture, TITLE, EXCERPT], cwd=site, env=env, check=True, timeout=20)
        original_csp = run_server(site, env, no_metadata)
        assert run_server(site, dict(env, CMS_PUBLIC_BASE_URL=BASE, CMS_PUBLIC_RELEASE_ID="cms7-test-release.01"),
                          positive) == original_csp
        run_server(site, dict(env, CMS_PUBLIC_RELEASE_ID='invalid "<release>'), no_metadata)
        invalid = (
            "https://127.0.0.1:8000", "https://localhost", "https://dev.site.localhost",
            "http://cms.example.test", "https://user:pass@cms.example.test",
            "https://cms.example.test/?a=b", "https://cms.example.test/#part",
            "https://cms.example.test/../unsicher", "https://cms.example.test/%2e%2e",
        )
        for bad in invalid:
            run_server(site, dict(env, CMS_PUBLIC_BASE_URL=bad), no_metadata)
    print(f"JSON-LD HTTP checks passed ({driver}).")


if __name__ == "__main__":
    main()
