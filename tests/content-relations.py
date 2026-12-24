#!/usr/bin/env python3
"""Exercise structured content, withdrawal visibility and editor relations over loopback HTTP."""
from contextlib import contextmanager
from http.cookiejar import CookieJar
import argparse
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request, urlopen

ROOT = Path(__file__).resolve().parents[1]
CSRF = re.compile(r'name="csrf" value="([a-f0-9]{64})"')


def run(php, home, *args, input_text=None, env=None):
    return subprocess.run([php, *args], cwd=home, env=env, input=input_text, text=True,
                          capture_output=True, timeout=30, check=True).stdout


def fixture_env(backend):
    env = {key: os.environ[key] for key in ("PATH", "LANG", "LC_ALL") if key in os.environ}
    if os.name == "nt":
        env.update({key: os.environ[key] for key in ("SystemRoot", "WINDIR", "TEMP", "TMP") if key in os.environ})
    if backend != "mysql":
        return env
    for key in ("CMS_DB_HOST", "CMS_DB_PORT", "CMS_DB_NAME", "CMS_DB_USER", "CMS_DB_PASSWORD"):
        if not os.environ.get(key):
            raise RuntimeError(f"Missing disposable MariaDB fixture value: {key}")
        env[key] = os.environ[key]
    return env


@contextmanager
def serve(php, home, env, router=None):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    host = f"http://127.0.0.1:{port}"
    env = env | {"CMS_STRUCTURED_API_ENABLED": "1", "CMS_PUBLIC_BASE_URL": "https://www.example.test/"}
    with (home / "php-server.log").open("w") as log:
        command = [php, "-S", f"127.0.0.1:{port}", "-t", "public"]
        if router is not None:
            command.append(router)
        with subprocess.Popen(command, cwd=home,
                              env=env, stdout=log, stderr=subprocess.STDOUT) as server:
            try:
                for _ in range(60):
                    try:
                        with urlopen(host + "/", timeout=1) as response:
                            if response.status == 200:
                                break
                    except URLError:
                        if server.poll() is not None:
                            raise RuntimeError("The CMS fixture server exited.")
                        time.sleep(.1)
                else:
                    raise RuntimeError("The CMS fixture server did not start.")
                yield host
            finally:
                server.terminate()
                server.wait(timeout=5)


class Client:
    def __init__(self, base):
        self.base = base
        self.opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()), NoRedirect())

    def request(self, path, form=None):
        request = Request(self.base + path, data=None if form is None else urlencode(form).encode())
        try:
            response = self.opener.open(request, timeout=5)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.headers


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def check(condition, message):
    if not condition:
        raise AssertionError(message)


def run_test(backend, php):
    env = fixture_env(backend)
    with tempfile.TemporaryDirectory(prefix=f"cms-relations-{backend}-") as directory:
        home = Path(directory)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, home / folder)
        (home / "tests").mkdir()
        shutil.copyfile(ROOT / "tests/content-relations-fixture.php", home / "tests/content-relations-fixture.php")
        (home / "var").mkdir(mode=0o700)
        run(php, home, "bin/setup.php", "Relations fixture", backend, env=env)

        if backend == "sqlite":
            run(php, home, "tests/content-relations-fixture.php", "legacy", env=env)
            database = str(home / "var" / "site.sqlite")
            run(php, home, "-r", """
$pdo = new PDO('sqlite:' . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP TABLE cms_structured_public_edges');
$pdo->exec('DROP TABLE cms_structured_public');
$pdo->exec('DROP TABLE cms_structured_versions');
$pdo->exec('DROP TABLE cms_structured_relations');
$pdo->exec('DROP TABLE cms_structured_content');
$pdo->exec('UPDATE starter_settings SET schema_version=1 WHERE id=1');
""", database, env=env)
        run(php, home, "bin/migrate-cms03.php", env=env)
        if backend == "sqlite":
            for version in ("04", "05", "04-structured"):
                run(php, home, f"bin/migrate-cms{version}.php", env=env)
        ids = json.loads(run(php, home, "tests/content-relations-fixture.php", "relation-contract", env=env))
        # The public resolver now correctly refuses missing local files. Supply a
        # real image fixture instead of asserting an intentionally broken URL.
        run(php, home, "-r", """
if (!is_dir('public/assets/images')) { mkdir('public/assets/images', 0777, true); }
$image = imagecreatetruecolor(8, 8);
foreach (['reference.jpg','new-snapshot.jpg','private-snapshot.jpg','draft.jpg','withdrawn.jpg'] as $name) {
    imagejpeg($image, 'public/assets/images/' . $name);
}
""", env=env)

        password = secrets.token_urlsafe(24)
        run(php, home, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=env)
        with serve(php, home, env) as host:
            client = Client(host)
            if backend == "sqlite":
                status, page, _ = client.request("/index.php?seite=legacy-cms03-check")
                check(status == 200 and "Legacy content" in page, "The CMS-03 migration lost legacy content.")

            for slug in ("theme-one", "theme-two"):
                status, page, _ = client.request("/topics.php?slug=" + slug)
                check(status == 200 and "Shared reference fixture" in page,
                      "The shared reference is not available from both topics.")
                check('class="eyebrow">Referenz' in page, "The public page exposed a raw internal type label.")
                check("WITHDRAWN_CMS03_MARKER" not in page, "Withdrawn content leaked into a topic page.")

            status, related, _ = client.request("/structured.php?slug=related-primary")
            check(status == 200 and related.count('href="structured.php?slug=related-both-ways"') == 1
                  and 'href="structured.php?slug=related-incoming"' in related
                  and "DRAFT_CMS03_MARKER" not in related and "WITHDRAWN_CMS03_MARKER" not in related,
                  "Structured HTML must deduplicate symmetric edges and omit non-public targets.")

            status, catalog, _ = client.request("/structured.php")
            check(status == 200 and 'href="structured.php" aria-current="true"' in catalog
                  and 'href="structured.php?slug=shared-reference"' in catalog
                  and "DRAFT_CMS03_MARKER" not in catalog and "WITHDRAWN_CMS03_MARKER" not in catalog,
                  "The public catalogue lost its reset state, lost a published reference, or leaked private items.")
            check('<img class="public-card-image" src="assets/images/reference.jpg" alt=""' in catalog
                  and 'class="public-card-image public-card-image--empty" aria-hidden="true"' in catalog
                  and "assets/images/draft.jpg" not in catalog and "assets/images/withdrawn.jpg" not in catalog,
                  "Card images or their public visibility are incorrect.")
            check('href="https://example.test/path?one=1&amp;two=2" rel="noopener"' in catalog
                  and "Externe Website besuchen" in catalog
                  and re.search(r'<li><a href="structured\.php\?slug=shared-reference"[^>]*>(?:(?!</li>).)*Internal card',
                                catalog, re.S),
                  "Alternative external or internal card destinations are incorrect.")
            status, combined, _ = client.request("/structured.php?type=project&topic=theme-one")
            check(status == 200 and '<p class="public-filter-count">1 Treffer</p>' in combined
                  and "External card" in combined and "Internal card" not in combined
                  and 'href="structured.php?type=reference&amp;topic=theme-one"' in combined
                  and 'href="structured.php?type=project&amp;topic=theme-two"' in combined,
                  "Combined filters did not preserve the intersection or navigation state.")
            status, no_match, _ = client.request("/structured.php?type=reference&topic=missing")
            check(status == 200 and "0 Treffer" in no_match and "Keine Treffer für diese Filter" in no_match,
                  "A missing topic must have an understandable empty state.")
            status, private_topic, _ = client.request("/structured.php?type=project&topic=private-topic")
            check(status == 200 and "0 Treffer" in private_topic and "PRIVATE_TOPIC_MARKER" not in private_topic
                  and "Primary relation fixture" not in private_topic,
                  "A draft topic or its public relations leaked into the catalogue.")
            status, filtered, _ = client.request("/structured.php?type=reference")
            cards = re.findall(r'<li><a href="structured\.php\?slug=[a-z0-9-]+">', filtered)
            check(status == 200 and 'href="structured.php?type=reference" aria-current="true"' in filtered
                  and 'href="structured.php?slug=shared-reference"' in filtered
                  and cards and f'<p class="public-filter-count">{len(cards)} Treffer</p>' in filtered
                  and filtered.count('<p class="eyebrow">Referenz</p>') == len(cards),
                  "The reference filter does not match the visible cards or their count.")
            status, empty, _ = client.request("/structured.php?type=source")
            check(status == 200 and "0 Treffer" in empty and "Keine Treffer für diesen Inhaltstyp" in empty
                  and "WITHDRAWN_CMS03_MARKER" not in empty, "A withdrawn source leaked into the empty filter.")
            for query in ("type=topic", "type=invalid", "type%5B%5D=reference", "topic%5B%5D=theme-one"):
                status, invalid, _ = client.request("/structured.php?" + query)
                check(status == 400 and 'href="structured.php">Alle Inhalte anzeigen</a>' in invalid,
                      "Invalid catalogue filter did not offer a safe return.")

            status, withdrawn, _ = client.request("/structured.php?slug=withdrawn-source")
            check(status == 404 and "WITHDRAWN_CMS03_MARKER" not in withdrawn,
                  "A withdrawn structured record is publicly accessible.")
            status, listing, _ = client.request("/")
            check(status == 200 and "DRAFT_CMS03_MARKER" not in listing and
                  "WITHDRAWN_CMS03_MARKER" not in listing, "A private record appeared in the HTML list.")

            status, response, _ = client.request(f"/structured-content-v1.php?id={ids['source']}")
            check(status == 404 and response == '{"version":1,"error":"not_found"}',
                  "A withdrawn record appeared in the structured API.")
            status, response, _ = client.request(f"/structured-content-v1.php?id={ids['reference']}")
            item = json.loads(response)["item"]
            check(status == 200 and {edge["target_id"] for edge in item["relations"]} ==
                  {ids["topic_a"], ids["topic_b"]},
                  "The public API leaked a withdrawn relationship or lost topic relations.")

            status, detail, _ = client.request("/structured.php?slug=shared-reference")
            match = re.search(r'<script type="application/ld\+json">(.*?)</script>', detail)
            check(status == 200 and match, "Schema.org metadata is missing for structured content.")
            metadata = json.loads(match.group(1))
            check(metadata["name"] == "Shared reference fixture" and
                  metadata["url"].endswith("structured.php?slug=shared-reference"),
                  "Schema.org metadata does not match the published structured item.")

            status, login_page, _ = client.request("/admin.php")
            csrf = CSRF.search(login_page)
            check(status == 200 and csrf, "The editor login form is unavailable.")
            status, _, headers = client.request("/admin.php", {
                "action": "login", "csrf": csrf.group(1), "password": password,
            })
            check(status == 303, "Editor login failed.")
            status, editor, _ = client.request("/admin.php?strukturiert=" + str(ids["reference"]))
            markers = (
                "WITHDRAWN_CMS03_MARKER" in editor,
                "Zurückgezogen – bleibt im Editor sichtbar" in editor,
                re.search(r'name="relations\[cites\]\[\]" value="' + str(ids["source"]) + r'"\s+checked', editor) is not None,
            )
            check(status == 200 and all(markers),
                  f"Editor relation visibility failed (HTTP {status}, checks {markers}): " +
                  (home / "php-server.log").read_text(errors="replace")[-2000:])
            def current_projection(expected_title, expected_topics):
                status, detail, _ = client.request("/structured.php?slug=shared-reference")
                data = re.search(r'<script type="application/ld\+json">(.*?)</script>', detail)
                check(status == 200 and data and json.loads(data.group(1))["name"] == expected_title
                      and "PRIVATE_SNAPSHOT_B" not in detail and "PRIVATE_B_BODY" not in detail,
                      "Structured HTML/JSON-LD used an unpinned revision")
                status, response, _ = client.request(f"/structured-content-v1.php?id={ids['reference']}")
                item = json.loads(response)["item"]
                check(status == 200 and item["title"] == expected_title
                      and {edge["target_id"] for edge in item["relations"]} == expected_topics,
                      "Structured API used working content or relations")
                for name, key in (("theme-one", "topic_a"), ("theme-two", "topic_b")):
                    page = client.request("/topics.php?slug=" + name)
                    check(page[0] == 200 and (expected_title in page[1]) == (ids[key] in expected_topics),
                          "Topic membership disagrees with pinned relations")

            for step in ("draft", "publish", "withdraw"):
                run(php, home, "tests/content-relations-fixture.php", "version-step",
                    str(ids["reference"]), str(ids["topic_b"]), step, env=env)
                if step == "draft":
                    current_projection("Shared reference fixture", {ids["topic_a"], ids["topic_b"]})
                    status, catalog, _ = client.request("/structured.php?type=reference")
                    check(status == 200 and "assets/images/reference.jpg" in catalog
                          and "assets/images/private-snapshot.jpg" not in catalog
                          and "example.test/private" not in catalog,
                          "An unpublished card image or target leaked into the catalogue.")
                elif step == "publish":
                    current_projection("VISIBLE_SNAPSHOT_C", {ids["topic_b"]})
                    status, catalog, _ = client.request("/structured.php?type=reference&topic=theme-two")
                    check(status == 200 and "assets/images/new-snapshot.jpg" in catalog
                          and 'href="https://example.test/new" rel="noopener"' in catalog,
                          "Publishing did not update the image and target together.")
                else:
                    for path in ("/structured.php?slug=shared-reference",
                                 f"/structured-content-v1.php?id={ids['reference']}"):
                        result = client.request(path)
                        check(result[0] == 404 and "VISIBLE_SNAPSHOT_C" not in result[1],
                              "Withdrawn structured revision is still public")
    print(f"{backend}: structured relations, visibility, schema.org, editor and migration passed.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mysql"), required=True)
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    run_test(args.backend, args.php)
