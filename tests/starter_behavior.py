#!/usr/bin/env python3
"""Exercise the neutral starter's real setup CLI and work flows over loopback HTTP."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
from threading import Barrier
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urljoin, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request


ROOT = Path(__file__).resolve().parents[1]
SQL_FIELDS = ("CMS_DB_HOST", "CMS_DB_PORT", "CMS_DB_NAME", "CMS_DB_USER", "CMS_DB_PASSWORD")
SITE = "Synthetic starter fixture"
TITLE = "Synthetic test article"
SLUG = "synthetic-article"
CSRF = re.compile(r'name="csrf" value="([a-f0-9]{64})"')


def check(condition, message):
    if not condition:
        raise AssertionError(message)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Browser:
    def __init__(self, base):
        self.base = base
        self.cookies = CookieJar()
        self.opener = build_opener(ProxyHandler({}), HTTPCookieProcessor(self.cookies), NoRedirect())

    def request(self, path, form=None):
        target = urljoin(self.base, path)
        check(urlsplit(target).netloc == urlsplit(self.base).netloc, "Unexpected non-fixture target")
        request = Request(target, data=None if form is None else urlencode(form).encode())
        try:
            response = self.opener.open(request, timeout=15)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read().decode(), response.headers

    def sign_in(self, password, expected=303):
        response = self.request("admin.php")
        check(response[0] == 200 and 'name="password"' in response[1], "Missing sign-in form")
        result = self.request("admin.php", {"action": "login", "csrf": get_csrf(response), "password": password})
        check(result[0] == expected, f"Unexpected sign-in status: {result[0]}; expected {expected}")
        if expected == 303:
            check(result[2].get("Location") == "admin.php", "Sign-in leaves the local editor route")
            overview = self.request("admin.php")
            check(overview[0] == 200 and 'href="admin.php?bereich=inhalte"' in overview[1],
                  "The workspace overview did not link to the editor after sign-in")
            form = self.request("admin.php?bereich=inhalte")
            check(form[0] == 200 and 'name="action" value="save"' in form[1], "Editor is not available after sign-in")
        return result

    def editor(self, path="admin.php?bereich=inhalte"):
        response = self.request(path)
        fields = {}
        for key in ("id", "version"):
            match = re.search(fr'name="{key}" value="(\d+)"', response[1])
            check(response[0] == 200 and match, f"Missing editor field: {key}")
            fields[key] = int(match.group(1))
        return {"action": "save", "csrf": get_csrf(response), **fields}


def get_csrf(response):
    match = CSRF.search(response[1])
    check(match, "Missing document CSRF")
    return match.group(1)


def cli(root, env, php, args, data=None, success=True):
    result = subprocess.run([php, *args], cwd=root, env=env, input=data, text=True, encoding="utf-8",
                            capture_output=True, timeout=30)
    # Error output and stdin may contain credentials. The command label is enough
    # to identify the failing fixture stage without copying either into CI logs.
    check((result.returncode == 0) == success,
          f"Unexpected exit ({result.returncode}) from the {args[0]} fixture command")
    return result.stdout


def editor_snapshot(root, env, php, content_id):
    """Read the exact editor row from the active fixture backend without a write."""
    snapshot = cli(root, env, php, ["-r", """
require 'app/starter.php';
$store = starterStorage();
$id = (int) $argv[1];
echo json_encode($id === 0 ? $store->contents(false) : $store->editorPage($id), JSON_THROW_ON_ERROR);
""", str(content_id)])
    return json.loads(snapshot)


def fixture_environment(backend):
    # Avoid inheriting connection targets, proxies, PHP overrides or credentials.
    env = {name: os.environ[name] for name in ("PATH", "LANG", "LC_ALL") if name in os.environ}
    if os.name == "nt":
        env.update({name: os.environ[name] for name in ("SystemRoot", "WINDIR", "TEMP", "TMP")
                    if name in os.environ})
    env["CMS_PUBLIC_API_ENABLED"] = "1"
    env["CMS_PUBLIC_BASE_URL"] = "https://starter-preview.example.test/"
    if backend != "mariadb":
        return env
    check(os.environ.get("HYBRID_CMS_TEST_DATABASE") == "ephemeral-mariadb",
          "MariaDB needs the explicit disposable fixture marker")
    for field in SQL_FIELDS:
        check(os.environ.get(field), f"Missing fixture environment variable: {field}")
        env[field] = os.environ[field]
    check(env["CMS_DB_HOST"] == "127.0.0.1" and env["CMS_DB_NAME"] == "hybrid_cms_ci"
          and env["CMS_DB_USER"] == "hybrid_cms_ci", "Refusing an unexpected SQL fixture target")
    check(env["CMS_DB_PORT"].isdecimal() and 1024 <= int(env["CMS_DB_PORT"]) <= 65535
          and int(env["CMS_DB_PORT"]) != 3306, "Use a dedicated ephemeral MariaDB port")
    return env


def verify_unused_mariadb(root, env, php):
    result = cli(root, env, php, ["-r", """
$dsn = 'mysql:host=127.0.0.1;port=' . getenv('CMS_DB_PORT') . ';dbname=hybrid_cms_ci';
$pdo = new PDO($dsn, getenv('CMS_DB_USER'), getenv('CMS_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo json_encode([
    'version' => $pdo->query('SELECT VERSION()')->fetchColumn(),
    'empty' => $pdo->query('SHOW FULL TABLES')->fetch() === false
], JSON_THROW_ON_ERROR);
"""])
    state = json.loads(result)
    check("mariadb" in state["version"].lower() and state["empty"],
          "Expected a real, empty MariaDB fixture; no initialization attempted")


@contextmanager
def serve(root, sessions, env, php, name):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    address = f"127.0.0.1:{port}"
    base = f"http://{address}/"
    with (sessions.parent / f"{name}.log").open("w") as log:
        process = subprocess.Popen([php, "-d", f"session.save_path={sessions}",
                                    "-S", address, "-t", "public"],
                                   cwd=root, env=env, stdout=log, stderr=log)
        try:
            for _ in range(80):
                check(process.poll() is None, f"PHP test server {name} stopped before it was ready")
                try:
                    Browser(base).request("index.php")
                    break
                except (URLError, OSError):
                    time.sleep(0.05)
            else:
                raise RuntimeError(f"PHP test server {name} did not become ready")
            yield base
        finally:
            process.terminate()
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait(timeout=5)


def verify_visibility(browser, visible=None, hidden=()):
    listing = browser.request("index.php")
    article = browser.request("index.php?seite=" + SLUG)
    check(listing[0] == 200, "Public index unavailable")
    if visible is None:
        check(article[0] == 404 and f"seite={SLUG}" not in listing[1],
              "A private draft or withdrawn article is publicly listed or readable")
    else:
        check(article[0] == 200 and visible in article[1] and f"seite={SLUG}" in listing[1],
              "Published winner is not publicly visible")
    combined = listing[1] + article[1]
    for marker in hidden:
        check(marker not in combined, "Private or rejected synthetic content leaked")


def private_article(response):
    status, page, headers = response
    check(status == 200 and 'data-preview="true"' in page and 'class="starter-main"' in page,
          "Preview is unavailable or not in the real site layout")
    check(headers.get("Cache-Control") == "no-store" and headers.get("Referrer-Policy") == "no-referrer"
          and "noindex" in headers.get("X-Robots-Tag", ""),
          "Preview is cacheable, indexable, or leaks its URL through the referrer")
    check("application/ld+json" not in page and 'rel="canonical"' not in page,
          "Preview exposed public canonical or structured metadata")
    matches = re.findall(r"<article>.*?</article>", page, re.S)
    check(len(matches) == 1, "Preview did not render exactly one article")
    return matches[0]


def save_form(editor, **updates):
    return {"title": TITLE, "slug": SLUG, "excerpt": "Synthetic summary",
            "body": "Synthetic draft body", "type": "post", "status": "draft", **editor, **updates}


def exercise_demo(root, sessions, env, php, backend):
    driver = "mysql" if backend == "mariadb" else backend
    password = secrets.token_urlsafe(27)
    if backend == "mariadb":
        verify_unused_mariadb(root, env, php)
    cli(root, env, php, ["bin/setup.php", SITE, driver])
    cli(root, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
    descriptor = (root / "var" / "storage.json").read_bytes()
    consent = {"action": "load-demo-data", "enable_demo_data": "1"}

    with serve(root, sessions, env, php, "demo-disabled") as base:
        browser = Browser(base)
        browser.sign_in(password)
        overview = browser.request("admin.php")
        check("Optionale Demo-Daten" not in overview[1], "Demo editing exposed without the operator flag")
        response = browser.request("admin.php", {**consent, "csrf": get_csrf(overview)})
        check(response[0] == 403 and editor_snapshot(root, env, php, 0) == [],
              "A POST enabled demo data without the operator flag")

    with serve(root, sessions, dict(env, CMS_ENABLE_DEMO_DATA="1"), php, "demo-enabled") as base:
        guest = Browser(base)
        public_before = guest.request("index.php?seite=demo-willkommen")
        check(public_before[0] == 404, "Demo data was present before operator consent")
        forced_guest = guest.request("admin.php", {**consent, "csrf": get_csrf(guest.request("admin.php"))})
        check(forced_guest[0] == 403, "Unauthenticated demo seeding was accepted")

        writer = Browser(base)
        writer.sign_in(password)
        overview = writer.request("admin.php")
        check(overview[0] == 200 and "Optionale Demo-Daten" in overview[1]
              and 'name="enable_demo_data" value="1" required' in overview[1], "Empty site did not offer consent")
        missing = writer.request("admin.php", {"action": "load-demo-data", "csrf": get_csrf(overview)})
        invalid = writer.request("admin.php", {**consent, "csrf": "invalid"})
        check(missing[0] == 422 and invalid[0] == 403 and editor_snapshot(root, env, php, 0) == [],
              "Missing consent or invalid CSRF allowed demo seeding")
        result = writer.request("admin.php", {**consent, "csrf": get_csrf(overview)})
        items = editor_snapshot(root, env, php, 0)
        check(result[0] == 200 and "Drei fiktive Demo-Inhalte" in result[1] and len(items) == 3,
              "Opt-in did not create exactly three records")
        details = [editor_snapshot(root, env, php, item["id"]) for item in items]
        check({row["type"] for row in details if row is not None} == {"page", "post", "project"}
              and all(row["status"] == "published" and row["title"].startswith("DEMO ·") for row in items),
              "Fictional page, project and post are not all explicitly identified")
        check(all(row is not None and "fiktiv" in row["body"].lower() for row in details),
              "A synthetic article did not mark its content as fictional")
        public_after = guest.request("index.php?seite=demo-willkommen")
        check(public_after[0] == 200 and "DEMO · Willkommen in Beispielort" in public_after[1],
              "Published synthetic content is not visible via the real entrypoint")
        readback = writer.request("admin.php")
        check("Optionale Demo-Daten" not in readback[1], "The demo form returned after seeding")
        repeated = writer.request("admin.php", {**consent, "csrf": get_csrf(readback)})
        check(repeated[0] == 409 and editor_snapshot(root, env, php, 0) == items,
              "Repeated consent overwrote or duplicated a non-empty installation")
        check((root / "var" / "storage.json").read_bytes() == descriptor and SITE in public_after[1],
              "Demo operation changed the storage descriptor or site name")
        Browser(base).sign_in(password)
    print(f"PASS {backend}: operator opt-in, explicit editor consent, synthetic visibility and empty-target guard")


def exercise_revision_actor(root, env, php, guest, ordinary_id):
    """Projects pass a verified actor separately; browser form fields are not that actor."""
    cli(root, env, php, ["-r", r"""
require 'app/starter.php';
require 'app/backup.php';
$store = starterStorage();
$ordinaryId = (int)$argv[1];
$check = static function (bool $ok, string $step): void {
    if (!$ok) { throw new RuntimeException($step); }
};
$ordinary = $store->listVersions($ordinaryId);
$check($ordinary !== [], 'The ordinary HTML editor did not write a revision.');
foreach ($ordinary as $version) {
    $check($version['updated_by'] === 'admin', 'The ordinary HTML editor accepted an actor override.');
}
$row = [
    'title'=>'Synthetic revision attribution', 'slug'=>'revision-attribution-fixture', 'excerpt'=>'Summary',
    'body'=>'A synthetic article.', 'type'=>'post', 'status'=>'draft',
    'actor'=>'Synthetic forged identity', 'updated_by'=>'Synthetic forged identity',
];
$actor = 'Redaktion · Prüfung';
$id = $store->save(0, 1, $row, $actor);
$public = $row;
$public['status'] = 'published';
$store->save($id, 1, $public);
$store->save($id, 2, $public, $actor);
foreach (["", "Invalid\nactor", str_repeat('ä', 91), "\xFF"] as $invalid) {
    try {
        $store->save($id, 3, $public, $invalid);
        throw new RuntimeException('An invalid actor was accepted.');
    } catch (StorageValidationException) {
        $check((int)$store->editorPage($id)['version'] === 3, 'Invalid actor altered the record.');
    }
}
$versions = $store->listVersions($id);
$check(array_column($versions, 'updated_by') === [$actor,'admin',$actor],
       'Draft, earlier revision or publication attribution was wrong.');
$full = \HybridCms\Backup\exportBackup($store)['data'];
$drafts = array_column($full['working_drafts'], null, 'content_id');
$check($drafts[$id]['updated_by'] === $actor,
    'Current working draft author was not included in the private backup.');
$privateAuthors = [];
foreach ($full['versions'] as $version) {
    if ((int)$version['content_id'] === $id) { $privateAuthors[] = $version['updated_by']; }
}
$check($privateAuthors === [$actor,'admin',$actor], 'Private backup lost a historical actor.');
$publicOnly = \HybridCms\Backup\exportBackup($store, ['drafts'=>false])['data'];
$publicVersions = array_values(array_filter($publicOnly['versions'],
    static fn (array $version): bool => (int)$version['content_id'] === $id));
$check(array_column($publicVersions, 'updated_by') === ['admin'],
    'Public-only backup omitted the revision or exposed a named editorial actor.');
""".lstrip(), str(ordinary_id)])
    for path in ("index.php?seite=revision-attribution-fixture", "content-api-v1.php"):
        status, page, _ = guest.request(path)
        check(status == 200 and "Redaktion · Prüfung" not in page and "Synthetic forged identity" not in page,
              "Public article or API exposed the recording metadata")


def exercise(root, sessions, env, php, backend):
    driver = "mysql" if backend == "mariadb" else backend
    password = secrets.token_urlsafe(27)
    with serve(root, sessions, dict(env, CMS_ENABLE_DEMO_DATA="1"), php, "server-a") as base:
        guest = Browser(base)
        unavailable = guest.request("index.php")
        check(unavailable[0] == 503 and str(root) not in unavailable[1], "Unconfigured site does not fail closed")
        if backend == "mariadb":
            verify_unused_mariadb(root, env, php)
        cli(root, env, php, ["bin/setup.php", SITE, driver])
        descriptor = root / "var" / "storage.json"
        initial = descriptor.read_bytes()
        config = json.loads(initial)
        check(config["driver"] == driver and re.fullmatch(r"[a-f0-9]{32}", config["installation"]),
              "Install did not preserve the requested storage driver and its ID")
        cli(root, env, php, ["bin/setup.php", "Another synthetic site", "json" if driver != "json" else "sqlite"],
            success=False)
        check(descriptor.read_bytes() == initial, "A second setup changed the installation")
        check(("target" in config) == (driver == "mysql")
              and set(config) == ({"schema", "driver", "installation", "target"} if driver == "mysql"
                                  else {"schema", "driver", "installation"}),
              "Storage descriptor contains unexpected data")
        for file, owned_by in (("content.json", "json"), ("site.sqlite", "sqlite")):
            check((root / "var" / file).is_file() == (driver == owned_by),
                  "The installation created or used a fallback backend")
        for path in ("var/storage.json", "app/storage.php", "bin/setup.php"):
            check(guest.request(path)[0] == 404, "Non-public installation file is reachable")

        unconfigured = guest.sign_in(password, expected=200)
        check("muss zunächst eingerichtet werden" in unconfigured[1], "Unconfigured editor accepted a password")
        cli(root, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
        rejection = guest.sign_in("different-synthetic-password", expected=200)
        check("Anmeldung fehlgeschlagen" in rejection[1], "Invalid password was not rejected")
        unauthorized = guest.request("admin.php", save_form({"action": "save",
                                     "id": 0, "version": 1, "csrf": get_csrf(guest.request("admin.php"))}))
        check(unauthorized[0] == 403, "An unauthenticated fixture could write")
        verify_visibility(guest, hidden=(TITLE,))

        writer = Browser(base)
        writer.sign_in(password)
        # Production owner sessions are bound to this installation, not merely
        # to a password version shared by some other copied installation.
        sid = next(cookie.value for cookie in writer.cookies if cookie.name == "STARTERCMS")
        session_check = r'''
session_name('STARTERCMS');
session_id($argv[1]);
session_start();
if (($_SESSION['installation']??null)!==$argv[2]) throw new RuntimeException('Installation binding missing.');
$_SESSION['installation']=str_repeat($argv[2]===str_repeat('0',32)?'1':'0',32);
session_write_close();
'''
        cli(root, env, php, ["-d", f"session.save_path={sessions}", "-r", session_check,
                             "--", sid, config["installation"]])
        foreign = writer.request("admin.php")
        check(foreign[0] == 200 and 'name="password"' in foreign[1],
              "A foreign installation's session could access the editor")
        unauthorized = writer.request("admin.php", save_form({"action": "save", "id": 0, "version": 1,
                                             "csrf": get_csrf(foreign)}))
        check(unauthorized[0] == 403, "A foreign installation's session could write")
        writer.sign_in(password)
        checker_form = writer.request("admin.php?bereich=inhalte")
        check(checker_form[0] == 200 and 'Freigabecheck: Barrierefreiheit' in checker_form[1],
              "Authenticated editor does not show the accessibility release check")
        checked = writer.request("admin.php", {
            "action": "release-check",
            "csrf": get_csrf(checker_form),
            "release_html": '<h1>Freigabe</h1><h3>Kapitel</h3><a href="/kontakt">Hier klicken</a>'
                            '<img src="diagramm.png" data-a11y-purpose="informative" alt="">'
                            '<img src="ornament.png" alt="">',
            "manual_checks[keyboard]": "done",
        })
        check(checked[0] == 200, "Release check returned an unexpected HTTP status")
        for expected in ("überspringt die vorherige Überschriftenebene",
                         "beschreibt das Ziel nicht ausreichend",
                         "benötigt einen aussagekräftigen Alt-Text",
                         'name="manual_checks[keyboard]" value="done" checked'):
            check(expected in checked[1], f"Release check omitted an expected result: {expected}")
        check(re.search(r"Bild 2:</strong>\s*dekorativ", checked[1]) is not None,
              "Release check omitted decorative image classification")
        check("keine Konformitätsaussage" in checked[1] and "Bildvorschau nicht geladen" in checked[1],
              "Release preview omitted its limitations or safe image placeholder")
        workspace_status, workspace_html, _ = writer.request("admin.php")
        check(workspace_status == 200 and 'aria-label="Redaktionsbereiche"' in workspace_html
              and 'id="content-editor"' not in workspace_html and 'id="cms06"' not in workspace_html,
              "The overview should load only workspace navigation, not every editor and backup form.")
        for path, section in (("weiterleitungen", "cms05"), ("sicherung", "cms06"), ("struktur", "cms03"),
                              ("erweiterungen", "plugins")):
            area_status, area_html, _ = writer.request("admin.php?bereich=" + path)
            check(area_status == 200 and f'id="{section}"' in area_html and 'id="content-editor"' not in area_html,
                  f"Workspace area {path} did not open only its own editor.")
        plugin_area = writer.request("admin.php?bereich=erweiterungen")[1]
        check("beispiel-hinweis" in plugin_area and "config/plugins/catalog.json" in plugin_area
              and 'name="action" value="install-plugin"' in plugin_area,
              "The extension workspace does not list the verified catalog.")
        initial_editor = writer.editor()
        check(initial_editor["id"] == 0, "Running a release check unexpectedly saved content")
        editor_markup = writer.request("admin.php?bereich=inhalte")[1]
        check('id="content-editor"' in editor_markup
              and re.search(r'<button[^>]+form="content-editor"[^>]+formaction="preview.php"[^>]+'
                            r'formtarget="_blank"[^>]+formnovalidate[^>]+name="preview" value="inputs"', editor_markup),
              "Unsaved preview is not reachable from the real editing form")
        unsaved_marker = "Synthetic transient text for preview only"
        unsaved = save_form(initial_editor, preview="inputs", title="", slug="", status="published",
                            body=unsaved_marker)
        before_new_preview = editor_snapshot(root, env, php, 0)
        denied = guest.request("preview.php", unsaved)
        check(denied[0] == 404 and unsaved_marker not in denied[1],
              "Anonymous preview received unsaved text")
        denied = writer.request("preview.php", {**unsaved, "csrf": ""})
        check(denied[0] == 403 and unsaved_marker not in denied[1],
              "Unsaved preview accepted a missing CSRF token")
        malformed = writer.request("preview.php", {**unsaved, "body_format": "unsupported"})
        check(malformed[0] == 422 and unsaved_marker not in malformed[1],
              "Unsaved preview accepted an unsupported format")
        blank_preview = writer.request("preview.php", unsaved)
        check("<h1>Ohne Titel</h1>" in private_article(blank_preview)
              and unsaved_marker in blank_preview[1] and "Ungespeicherte Eingaben" in blank_preview[1],
              "Preview of a new unwritten form did not show the current text")
        check(writer.request("preview.php")[0] == 404 and editor_snapshot(root, env, php, 0) == before_new_preview,
              "An empty preview URL was accessible or unsaved new inputs were stored")
        rejected_csrf = writer.request("admin.php", save_form(initial_editor, csrf=""))
        check(rejected_csrf[0] == 403, "Editor accepted a write without a CSRF token")
        created = writer.request("admin.php", save_form(initial_editor, actor="Synthetic forged identity",
                                                       updated_by="Synthetic forged identity", author="Synthetic forged identity"))
        current = editor_snapshot(root, env, php, 0)
        guarded = writer.request("admin.php")
        check("Optionale Demo-Daten" not in guarded[1], "A normal site with a stored draft offered demo seeding")
        refused = writer.request("admin.php", {"action": "load-demo-data", "enable_demo_data": "1",
                                               "csrf": get_csrf(guarded)})
        check(refused[0] == 409 and editor_snapshot(root, env, php, 0) == current,
              "Demo seeding affected a real editorial record")

        location = created[2].get("Location", "")
        check(created[0] == 303 and re.fullmatch(r"admin\.php\?bearbeiten=[1-9]\d*", location),
              "Draft could not be created through the editor")
        draft = writer.editor(location)
        check(draft["version"] == 1, "A missing-CSRF attempt or other phantom write changed the revision")
        verify_visibility(guest, hidden=(TITLE, "Synthetic draft body"))
        preview_path = f"preview.php?id={draft['id']}&version={draft['version']}"
        denied_preview = guest.request(preview_path)
        check(denied_preview[0] == 404 and TITLE not in denied_preview[1]
              and "Synthetic draft body" not in denied_preview[1],
              "Unauthenticated preview exposed a draft")
        before_preview = editor_snapshot(root, env, php, draft["id"])
        check(before_preview is not None, "The active fixture backend did not return the saved draft")
        preview = writer.request(preview_path)
        saved_article = private_article(preview)
        check(TITLE in saved_article and "Synthetic draft body" in saved_article
              and 'name="robots" content="noindex,nofollow"' in preview[1] and "Entwurfsvorschau" in preview[1],
              "Authenticated editor did not see the exact saved draft in the site layout")
        check(editor_snapshot(root, env, php, draft["id"]) == before_preview,
              "Opening preview changed stored content or revision")
        verify_visibility(guest, hidden=(TITLE, "Synthetic draft body"))
        editor_after_preview = writer.request(location)
        editor_preview_href = preview_path.replace("&", "&amp;")
        # The list now renders explicit status chips. Require the exact draft's row
        # rather than accepting an unrelated row containing the old status text.
        draft_row = next((row for row in re.findall(r'<li class="admin-content-row">.*?</li>',
                                                    editor_after_preview[1], re.S)
                          if f'href="admin.php?bearbeiten={draft["id"]}">' in row), "")
        check(f'href="{editor_preview_href}" target="_blank"' in editor_after_preview[1]
              and re.search(r'<span class="admin-content-state admin-content-state--warning">Entwurf</span>', draft_row),
              "Preview link missing from editor or preview changed the draft status")

        # Editing the draft and selecting "published" in the form still shows
        # only an isolated preview, including its selected formatting.
        typed = save_form(draft, preview="inputs", status="published", title="Synthetic <draft>",
                          body="# Synthetic section\n\n" + unsaved_marker, body_format="structured")
        typed_response = writer.request("preview.php", typed)
        typed_article = private_article(typed_response)
        check("<h1>Synthetic &lt;draft&gt;</h1>" in typed_article and
              '<h2 id="abschnitt-1">Synthetic section</h2>' in typed_article and unsaved_marker in typed_article,
              "Unsaved preview did not escape the title or apply the current formatting")
        check(writer.request(preview_path, typed)[0] == 404, "Unsaved preview accepted stored revision URL arguments")
        check(private_article(writer.request(preview_path)) == saved_article
              and editor_snapshot(root, env, php, draft["id"]) == before_preview,
              "Unsaved preview changed the persisted draft or stored preview")
        verify_visibility(guest, hidden=(TITLE, unsaved_marker, "Synthetic draft body"))
        api_index = guest.request("content-api-v1.php")
        api_item = guest.request(f"content-api-v1.php?id={draft['id']}")
        check(api_index[0] == 200 and json.loads(api_index[1])["items"] == []
              and api_item[0] == 404 and unsaved_marker not in api_item[1],
              "The public content API exposed a stored or unsaved preview")

        check('aria-label="Inhaltsverzeichnis"' not in typed_article,
              "A one-heading classic article unexpectedly showed a table of contents")
        contenders = ("Synthetic publication alpha", "Synthetic publication beta")

        def publication(marker):
            return {"body": f"# Einstieg & Material\n\n{marker}\n\n# Ergebnis", "body_format": "structured"}

        candidate_articles = {marker: private_article(writer.request(
            "preview.php", save_form(draft, preview="inputs", status="published", **publication(marker))))
            for marker in contenders}
        for article in candidate_articles.values():
            check('class="cms-reading-article"' in article and article.index('<h1>') < article.index('class="contents-nav"'),
                  "Article title is no longer placed before the contents")
            check('aria-label="Inhaltsverzeichnis"' in article and all(
                f'href="#abschnitt-{i}">{heading}</a>' in article
                and f'<h2 id="abschnitt-{i}">{heading}</h2>' in article
                for i, heading in enumerate(("Einstieg &amp; Material", "Ergebnis"), 1)),
                "Classic table of contents did not render accessible links to escaped article headings")
        check(editor_snapshot(root, env, php, draft["id"]) == before_preview, "Preview affected a planned publication")

        # Two PHP dev servers listen on distinct loopback ports so the requests
        # can really overlap, without session locking serializing one browser.
        with serve(root, sessions, env, php, "server-b") as second_base:
            second = Browser(second_base)
            second.sign_in(password)
            second_draft = second.editor(location)
            check(draft["id"] == second_draft["id"] and draft["version"] == second_draft["version"],
                  "Independent server cannot read the same draft revision")
            ready = Barrier(2)

            def publish(browser, editor, marker):
                ready.wait(timeout=10)
                result = browser.request(location, save_form(editor, status="published", **publication(marker)))
                return result[0], result[1], result[2].get("Location"), marker

            with ThreadPoolExecutor(max_workers=2) as pool:
                tasks = [pool.submit(publish, writer, draft, contenders[0]),
                         pool.submit(publish, second, second_draft, contenders[1])]
                changes = [task.result(timeout=30) for task in tasks]
            check(sorted(change[0] for change in changes) == [303, 422],
                  f"Concurrent publishing did not serialize to one winner and one conflict: {[change[0] for change in changes]}")
            winner = next(change for change in changes if change[0] == 303)
            stale = next(change for change in changes if change[0] == 422)
            check(winner[2] == location and "Inhalt oder Fassung geändert" in stale[1],
                  "Concurrent editor got the wrong success or conflict response")
            verify_visibility(guest, visible=winner[3], hidden=(stale[3], "Synthetic draft body"))
            public_article = guest.request("index.php?seite=" + SLUG)
            check(re.findall(r"<article>.*?</article>", public_article[1], re.S) == [candidate_articles[winner[3]]],
                  "Public article differs from the preview of the same inputs")
            verify_visibility(Browser(second_base), visible=winner[3], hidden=(stale[3],))

            published = second.editor(location)
            check(published["version"] == draft["version"] + 1, "The rejected edit changed the stored revision")
            check(second.request(preview_path)[0] == 404,
                  "A stale preview version exposed a newer published revision")
            check(second.request(f"preview.php?id={published['id']}&version={published['version']}")[0] == 404,
                  "Published content remained accessible through the draft preview route")
            withdrawn = second.request(location, save_form(published, body=winner[3]) | {"withdraw": "1"})
            check(withdrawn[0] == 303, "Published article could not be withdrawn through the editor")
            verify_visibility(guest, hidden=(TITLE, winner[3], stale[3]))
            check(writer.editor(location)["version"] == published["version"] + 1,
                  "Withdrawal is not persisted for the other server")

            fresh_draft = writer.editor(location)
            fresh_preview = f"preview.php?id={fresh_draft['id']}&version={fresh_draft['version']}"
            private_article(writer.request(fresh_preview))
            new_password = secrets.token_urlsafe(27)
            cli(root, env, php, ["bin/set-password.php"], f"{new_password}\n{new_password}\n")
            check(writer.request(fresh_preview)[0] == 404
                  and writer.request("preview.php", save_form(fresh_draft, preview="inputs"))[0] == 404,
                  "A session from before password rotation could still preview")
            ended = writer.request(location)
            check(ended[0] == 200 and 'name="password"' in ended[1]
                  and 'name="action" value="save"' not in ended[1],
                  "Rotating the password did not terminate an old editor session")
            second.sign_in(new_password)
            cookies = [c for c in second.cookies if c.name == "STARTERCMS"]
            check(len(cookies) == 1, "Expected exactly one editor session cookie")
            stale_cookie = cookies[0]
            denied_logout = second.request("admin.php", {"action": "logout", "csrf": "invalid"})
            check(denied_logout[0] == 403 and second.editor(location)["id"] == fresh_draft["id"],
                  "Invalid CSRF unexpectedly ended the active editor session")
            logged_out = second.request("admin.php", {"action": "logout", "csrf": get_csrf(second.request("admin.php"))})
            check(logged_out[0] == 303 and not any(c.name == "STARTERCMS" for c in second.cookies),
                  "Explicit logout did not expire the editor cookie")
            old_browser = Browser(second_base)
            old_browser.cookies.set_cookie(stale_cookie)
            check(old_browser.request(fresh_preview)[0] == 404,
                  "A session from before logout could still preview")
            check('name="password"' in second.request(location)[1], "Logged-out editor did not return to login")
        exercise_revision_actor(root, env, php, guest, draft["id"])
    print(f"PASS {backend}: setup, private stored/unsaved previews and public parity, concurrent publish, withdrawal, session revocation")


def exercise_presentation(root, sessions, env, php):
    adapter = root / "app" / "site-theme.php"

    def check_mode(expected, override=None):
        config = env.copy()
        if override is not None:
            config["CMS_STICKY_FOOTER"] = override
        with serve(root, sessions, config, php, "presentation") as base:
            reader = Browser(base)
            status, home, _ = reader.request("index.php")
            check(status == 200 and '<a href="structured.php?type=chapter">Bibliothek</a>' in home,
                  "Library missing from the actual public header")
            status_library, library, _ = reader.request("structured.php?type=chapter")
            check('aria-label="Brotkrumen"' in library and 'aria-current="page">Bibliothek</span>' in library,
                  "Library breadcrumb did not identify the current page")
            check(status_library == 200 and "<h1>Bibliothek</h1>" in library,
                  "Public library link does not open the chapter catalogue")
            header_brand = re.search(r'<a class="brand" href="index.php">([^<]+)</a>', home)
            for document in (home, library):
                footer_brand = re.search(r'<span class="starter-footer-brand">([^<]+)</span>', document)
                check(header_brand is not None and footer_brand is not None
                      and header_brand[1] == footer_brand[1], "Footer should use the housed site's name")
            for tag in ("body", "footer"):
                attributes = re.search(fr"<{tag} ([^>]+)>", home)
                check(attributes is not None and f'data-footer-mode="{expected}"' in attributes[1],
                      f"Wrong {tag} footer mode for configuration {override!r}")
            check(('data-sticky-footer="true"' in home) == (expected == "sticky")
                  and ('<footer class="starter-footer" data-footer-mode="sticky" data-sticky="true">' in home)
                  == (expected == "sticky"), "Legacy footer markers no longer match sticky mode")

    check_mode("sticky")
    adapter.write_text("<?php function hybridCmsSiteFooterMode() { return 'fixed'; }\n", encoding="utf-8")
    check_mode("fixed")
    check_mode("fixed", "unknown")
    check_mode("static", "off")
    check_mode("sticky", "ON")
    adapter.write_text("<?php function hybridCmsSiteFooterMode() { return ['invalid']; }\n", encoding="utf-8")
    check_mode("sticky")
    print("PASS library, fixed/sticky/static footer modes and safe fallback over HTTP")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mariadb"), required=True)
    parser.add_argument("--php", default="php")
    parser.add_argument("--demo-only", action="store_true", help="Run the independent synthetic demo fixture")
    options = parser.parse_args()
    env = fixture_environment(options.backend)
    with tempfile.TemporaryDirectory(prefix="hybrid-cms-ci-") as directory:
        sandbox = Path(directory)
        root, sessions = sandbox / "starter", sandbox / "sessions"
        root.mkdir(mode=0o700)
        sessions.mkdir(mode=0o700)
        for part in ("app", "bin", "public", "config"):
            source = ROOT / part
            check(not source.is_symlink() and not any(entry.is_symlink() for entry in source.rglob("*")),
                  "A source directory contains a symbolic link")
            shutil.copytree(source, root / part)
        (root / "var").mkdir(mode=0o700)
        fixture = exercise_demo if options.demo_only else exercise
        fixture(root, sessions, env, options.php, options.backend)
        if not options.demo_only and options.backend == "json":
            exercise_presentation(root, sessions, env, options.php)


if __name__ == "__main__":
    main()
