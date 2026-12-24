#!/usr/bin/env python3
"""Exercise the same fictional record through preview, publication and withdrawal.

Uses the real neutral starter over loopback HTTP. No existing installation,
real content, or deployment endpoint is touched.
"""
import argparse
from html import unescape
from html.parser import HTMLParser
import json
import re
from pathlib import Path
import secrets
import shutil
import struct
import subprocess
import sys
import tempfile
import zlib

from starter_behavior import Browser, check, cli, fixture_environment, serve, verify_unused_mariadb


ROOT = Path(__file__).resolve().parents[1]
CANONICAL = "https://cms-lifecycle.example.test/neutral/"
RELEASE_PROOF = "cms7-synthetic-release.01"
SITE = "Synthetische Freigabe-Redaktion"
SLUG = "synthetischer-freigabe-test"
PUBLIC_PATH = "index.php?seite=" + SLUG
STORED = "LIFECYCLE_STORED_PRIVATE_MARKER"
UNSAVED = "LIFECYCLE_UNSAVED_PRIVATE_MARKER"
REJECTED = "LIFECYCLE_REJECTED_PRIVATE_MARKER"
WITHDRAWN = "LIFECYCLE_WITHDRAWN_PRIVATE_MARKER"
PUBLIC_TITLE = "Öffentlicher Test & Abschnitt"
FIXTURE_IMAGE_PATH = "assets/images/release-fixture.png"

PUBLIC_SUMMARY = "Synthetischer Kurztext zur Freigabe: A & B."


class Document(HTMLParser):
    def __init__(self, content):
        super().__init__()
        self.canonical = []
        self.releases = []
        self.jsonld = []
        self.in_jsonld = False
        self.chunk = []
        self.headings = []
        self.images = []
        self.current_heading = None
        self.heading_chunks = []
        self.feed(content)
        self.close()

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag == "link" and values.get("rel") == "canonical":
            self.canonical.append(values.get("href"))
        if tag == "meta" and values.get("name") == "cms-release":
            self.releases.append(values.get("content"))
        if tag == "script" and values.get("type") == "application/ld+json":
            self.in_jsonld = True
            self.chunk = []
        if tag == "img":
            self.images.append((values.get("src"), values.get("alt"), "alt" in values))
        if tag in {"h1", "h2"}:
            self.current_heading = tag
            self.heading_chunks = []

    def handle_data(self, data):
        if self.in_jsonld:
            self.chunk.append(data)
        if self.current_heading:
            self.heading_chunks.append(data)

    def handle_endtag(self, tag):
        if tag == "script" and self.in_jsonld:
            self.jsonld.append(json.loads("".join(self.chunk)))
            self.in_jsonld = False
        if tag == self.current_heading:
            self.headings.append((tag, "".join(self.heading_chunks).strip()))
            self.current_heading = None


def parsed_api(reply, code):
    status, raw, headers = reply
    check(status == code, f"Unexpected content API status {status}, wanted {code}")
    check(headers.get_content_type() == "application/json" and headers.get("Cache-Control") == "no-store",
          "API missing JSON or immediate-withdrawal cache headers")
    check(headers.get("Set-Cookie") is None, "Anonymous API attached a session cookie")
    data = json.loads(raw)
    check(data.get("version") == 1, "Unexpected API version")
    return data


def hidden_everywhere(guest, identifier, *markers):
    home = guest.request("index.php")
    article = guest.request(PUBLIC_PATH)
    listing = guest.request("content-api-v1.php")
    detail = guest.request(f"content-api-v1.php?id={identifier}")
    check(home[0] == 200 and PUBLIC_PATH not in home[1], "Private record is linked from the public index")
    check(article[0] == 404, "Private address did not return 404")
    doc = Document(article[1])
    check(not doc.canonical and not doc.jsonld and not doc.releases, "Unpublished URL acquired public release data")
    check(not parsed_api(listing, 200)["items"], "Private record is listed by the public API")
    check(parsed_api(detail, 404)["error"] == "not_found", "Private record is readable by its API ID")
    for marker in (SLUG, *markers):
        check(all(marker not in response[1] for response in (home, article, listing, detail)),
              f"Unpublished synthetic marker escaped: {marker}")


def private_preview(reply, marker):
    status, html, headers = reply
    check(status == 200 and marker in html, "Editor preview did not render the requested revision")
    check('data-preview="true"' in html and 'class="starter-main"' in html, "Preview is not in the real site layout")
    check(headers.get("Cache-Control") == "no-store" and "noindex" in headers.get("X-Robots-Tag", "")
          and headers.get("Referrer-Policy") == "no-referrer",
          "Preview lacks no-store, noindex or referrer privacy")
    doc = Document(html)
    check(not doc.canonical and not doc.jsonld and not doc.releases, "Preview exposed public release data")


def save_fields(editor, **updates):
    return {
        **editor, "title": "Privater synthetischer Titel", "slug": SLUG, "excerpt": "Privater Testauszug",
        "type": "post", "status": "draft", "body_format": "structured",
        "body": "# Abschnitt\n\n" + STORED, **updates,
    }


def exercise(root, sessions, env, php, backend):
    driver = "mysql" if backend == "mariadb" else backend
    if backend == "mariadb":
        verify_unused_mariadb(root, env, php)
    cli(root, env, php, ["bin/setup.php", SITE, driver])
    password = secrets.token_urlsafe(27)
    cli(root, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
    env = env | {"CMS_PUBLIC_API_ENABLED": "1", "CMS_PUBLIC_BASE_URL": CANONICAL,
                 "CMS_PUBLIC_RELEASE_ID": RELEASE_PROOF}
    with serve(root, sessions, env, php, "release-lifecycle") as base:
        guest, writer = Browser(base), Browser(base)
        write_access = guest.request("verify-sites.php")
        check(write_access[0] == 403 and not Document(write_access[1]).releases, "Anonymous visitor can read site verification")
        writer.sign_in(password)
        empty = writer.request("verify-sites.php")
        check(empty[0] == 200 and "Keine Sites konfiguriert" in empty[1] and "Prüfung vorbereiten" in empty[1]
              and "config/sites.json" in empty[1] and not Document(empty[1]).releases,
              "CMS-07 empty state should give setup guidance without claiming proof")
        created = writer.request("admin.php", save_fields(writer.editor()))
        edit_path = created[2].get("Location", "")
        check(created[0] == 303 and edit_path.startswith("admin.php?bearbeiten="), "Could not create a draft")
        draft = writer.editor(edit_path)
        identifier = draft["id"]
        stored_path = f"preview.php?id={identifier}&version={draft['version']}"

        hidden_everywhere(guest, identifier, STORED, UNSAVED, REJECTED)
        denied = guest.request(stored_path)
        check(denied[0] == 404 and STORED not in denied[1], "Anonymous draft preview revealed stored content")
        private_preview(writer.request(stored_path), STORED)

        # The unsaved view passes the same form values, but does not publish or
        # replace the stored revision. Check the original preview again afterwards.
        unsaved_fields = save_fields(draft, body="# Aktueller Abschnitt\n\n" + UNSAVED)
        anonymous_post = guest.request("preview.php", {"preview": "inputs", "title": UNSAVED})
        check(anonymous_post[0] == 404 and UNSAVED not in anonymous_post[1], "Anonymous unsaved preview rendered an editor payload")
        preview = writer.request("preview.php", {**unsaved_fields, "preview": "inputs"})
        private_preview(preview, UNSAVED)
        check(STORED not in preview[1], "The unsaved preview rendered an older body instead")
        check(writer.editor(edit_path)["version"] == draft["version"], "Unsaved preview changed the stored revision")
        old = writer.request(stored_path)
        private_preview(old, STORED)
        check(UNSAVED not in old[1], "Unsaved preview overwrote the stored draft")
        hidden_everywhere(guest, identifier, STORED, UNSAVED, REJECTED)

        invalid_fields = save_fields(
            draft, status="published", title=PUBLIC_TITLE, excerpt=PUBLIC_SUMMARY,
            body=f"### Übersprungene Ebene\n\n{REJECTED}\n\n![]({FIXTURE_IMAGE_PATH})",
        )
        analysis = writer.request(edit_path, {**invalid_fields, "editor_check": "1"})
        check(analysis[0] == 200 and "überspringt" in analysis[1] and "Alt-Text" in analysis[1],
              "Editor could not analyze actual unsaved fields")
        hidden_everywhere(guest, identifier, STORED, UNSAVED, REJECTED)
        invalid = writer.request(edit_path, invalid_fields)
        check(invalid[0] == 422 and "Überschrift" in invalid[1] and "überspringt" in invalid[1]
              and "Alt-Text" in invalid[1], "Publication did not reject skipped heading and invalid informative alt text")
        same = writer.editor(edit_path)
        check(same["version"] == draft["version"], "Rejected publication changed the stored revision")
        private_preview(writer.request(stored_path), STORED)
        hidden_everywhere(guest, identifier, STORED, UNSAVED, REJECTED, PUBLIC_TITLE, PUBLIC_SUMMARY)

        published_reply = writer.request(edit_path, save_fields(
            same, status="published", title=PUBLIC_TITLE, excerpt=PUBLIC_SUMMARY,
            body=("# Öffentlicher Abschnitt\n\nVeröffentlichter Volltext.\n\n"
                  f"![Nachvollziehbare Testgrafik]({FIXTURE_IMAGE_PATH})\n\n"
                  f"!{{decorative}}({FIXTURE_IMAGE_PATH})"),
        ))
        check(published_reply[0] == 303 and published_reply[2].get("Location") == edit_path, "Fixed draft did not publish")
        published = writer.editor(edit_path)
        check(published["version"] == draft["version"] + 1, "Publication skipped or duplicated an editor version")

        home = guest.request("index.php")
        article = guest.request(PUBLIC_PATH)
        check(home[0] == 200 and PUBLIC_PATH in home[1] and article[0] == 200, "Published record is missing from public HTML")
        doc = Document(article[1])
        check(doc.releases == [RELEASE_PROOF] and Document(home[1]).releases == [RELEASE_PROOF],
              "Home and published article lack a unique exact release marker")
        check(("h1", PUBLIC_TITLE) in doc.headings and ("h2", "Öffentlicher Abschnitt") in doc.headings,
              "Public HTML did not render the same title and corrected heading")
        check((FIXTURE_IMAGE_PATH, "Nachvollziehbare Testgrafik", True) in doc.images
              and (FIXTURE_IMAGE_PATH, "", True) in doc.images, "Public images lost informative or intentionally empty alt text")
        check(doc.canonical == [CANONICAL + PUBLIC_PATH] and len(doc.jsonld) == 1,
              "Published detail does not have exactly one canonical and JSON-LD node")
        data = doc.jsonld[0]
        check(data["@type"] == "Article" and data["headline"] == PUBLIC_TITLE and data["description"] == PUBLIC_SUMMARY
              and data["url"] == CANONICAL + PUBLIC_PATH, "Public structured data disagrees with the saved revision")
        api = parsed_api(guest.request(f"content-api-v1.php?id={identifier}"), 200)["item"]
        check(api == {"id": str(identifier), "type": "post", "slug": SLUG, "title": PUBLIC_TITLE,
                      "summary": PUBLIC_SUMMARY, "path": PUBLIC_PATH}
              and parsed_api(guest.request("content-api-v1.php"), 200)["items"] == [api],
              "API item/list disagree with HTML or structured publication")
        check(all(marker not in article[1] for marker in (STORED, UNSAVED, REJECTED)), "Private revisions mixed into the public body")
        for version in (draft["version"], published["version"]):
            check(writer.request(f"preview.php?id={identifier}&version={version}")[0] == 404,
                  "Published content still enters the stored draft preview route")

        # Reopen the real editor, compare its immutable version IDs, then restore the older private text.
        history = writer.request(edit_path)
        check(history[0] == 200 and "Aktuell öffentlich" in history[1], "CMS-04 did not identify the published snapshot")
        versions = re.findall(r'name="version_id" value="([1-9][0-9]*)"', history[1])
        check(len(versions) == 2 and versions[0] != versions[1], "CMS-04 did not expose two immutable editor revisions")
        compare = writer.request(edit_path + f"&version_a={versions[1]}&version_b={versions[0]}")
        check(compare[0] == 200 and '<h3>Vergleich</h3>' in compare[1] and STORED in compare[1] and PUBLIC_TITLE in unescape(compare[1]),
              "CMS-04 version comparison did not show both editor revisions")
        second_writer = Browser(base)
        second_writer.sign_in(password)
        stale_editor = second_writer.editor(edit_path)
        restore_fields = {
            "action": "restore-version", "csrf": published["csrf"], "content_id": identifier,
            "version_id": versions[1], "expected_version": published["version"],
        }
        restored = writer.request(edit_path, restore_fields)
        check(restored[0] == 303 and restored[2].get("Location") == edit_path, "Historic draft was not restored")
        restored_editor = writer.editor(edit_path)
        check(restored_editor["version"] == published["version"] + 1, "Restore did not advance editor optimistic lock")
        stale = second_writer.request(edit_path, {
            **restore_fields, "csrf": stale_editor["csrf"], "version_id": versions[0],
            "expected_version": stale_editor["version"],
        })
        check(stale[0] == 409 and "Konflikt:" in stale[1] and writer.editor(edit_path)["version"] == restored_editor["version"],
              "A stale second session overwrote the newly restored draft")
        private_preview(writer.request(
            f"preview.php?id={identifier}&version={restored_editor['version']}"
        ), STORED)
        retained = guest.request(PUBLIC_PATH)
        check(retained[0] == 200 and Document(retained[1]).jsonld == doc.jsonld and STORED not in retained[1],
              "Restoring the private history changed public HTML or JSON-LD")
        check(parsed_api(guest.request(f"content-api-v1.php?id={identifier}"), 200)["item"] == api,
              "Restoring the private history changed the REST detail")

        # Saving another draft (including a changed type) must not affect published projections.
        edited = writer.request(edit_path, save_fields(restored_editor, type="page", body="# Noch privat\n\n" + WITHDRAWN))
        check(edited[0] == 303, "Restored draft could not be edited")
        after_edit = writer.editor(edit_path)
        unchanged = guest.request(PUBLIC_PATH)
        check(unchanged[0] == 200 and Document(unchanged[1]).jsonld == doc.jsonld
              and WITHDRAWN not in unchanged[1] and PUBLIC_SUMMARY in unescape(guest.request("index.php")[1])
              and parsed_api(guest.request("content-api-v1.php?type=post"), 200)["items"] == [api]
              and parsed_api(guest.request("content-api-v1.php?type=page"), 200)["items"] == [],
              "The saved draft replaced or changed the public snapshot")
        withdrawn = writer.request(edit_path, save_fields(
            after_edit, withdraw="1", title=PUBLIC_TITLE, excerpt=PUBLIC_SUMMARY, body="# Nur privat\n\n" + WITHDRAWN,
        ))
        check(withdrawn[0] == 303, "Published record could not be withdrawn")
        hidden_everywhere(guest, identifier, PUBLIC_SUMMARY, PUBLIC_TITLE, STORED, UNSAVED, REJECTED, WITHDRAWN)
        final = writer.editor(edit_path)
        check(final["version"] == after_edit["version"] + 1, "Withdrawal did not advance one revision")
        private_preview(writer.request(f"preview.php?id={identifier}&version={final['version']}"), WITHDRAWN)

        # A draft address never reserves a redirect or exposes the new public path.
        old_slug, new_slug = "vor-dem-umzug", "nach-dem-umzug"
        old_url, new_url = "index.php?seite=" + old_slug, "index.php?seite=" + new_slug
        created_move = writer.request("admin.php", save_fields(
            writer.editor(), title="Öffentliche Fassung vor dem Umzug", slug=old_slug,
            body="# Abschnitt\n\nÖffentlich vor dem Umzug", status="published",
        ))
        move_edit = created_move[2].get("Location", "")
        check(created_move[0] == 303 and move_edit.startswith("admin.php?bearbeiten="), "Could not publish the initial address")
        move_id = int(move_edit.split("=")[-1])
        working = writer.request(move_edit, save_fields(
            writer.editor(move_edit), slug=new_slug, body="# Abschnitt\n\nPrivate neue Adresse",
        ))
        check(working[0] == 303, "Could not save an unpublished address change")
        check(guest.request(old_url)[0] == 200 and guest.request(new_url)[0] == 404
              and parsed_api(guest.request(f"content-api-v1.php?id={move_id}"), 200)["item"]["path"] == old_url,
              "Working address displaced the existing public address")
        collision = writer.request("admin.php", save_fields(
            writer.editor(), title="Doppelte öffentliche Adresse", slug=old_slug,
        ))
        check(collision[0] == 422 and guest.request(old_url)[0] == 200,
              "Another record claimed an address still occupied by the published snapshot")
        published_move = writer.request(move_edit, save_fields(
            writer.editor(move_edit), title="Öffentliche Fassung nach dem Umzug", slug=new_slug,
            body="# Abschnitt\n\nÖffentlich nach dem Umzug", status="published",
        ))
        check(published_move[0] == 303, "Explicit publication of the new address failed")
        moved = guest.request(old_url)
        result = guest.request(new_url)
        check(moved[0] == 301 and moved[2].get("Location", "").endswith("/" + new_url)
              and result[0] == 200 and Document(result[1]).canonical == [CANONICAL + new_url]
              and parsed_api(guest.request(f"content-api-v1.php?id={move_id}"), 200)["item"]["path"] == new_url,
              "Publishing a new address did not update redirect, canonical URL and REST together")

    print(f"PASS {backend}: private previews, accessibility release gate, HTML/REST/JSON-LD parity, compare/restore, draft isolation and explicit withdrawal")


def strict_demo():
    expected = {"index.html", "erste-inhalte.html", "projekt-notiz.html", "themen.html",
                "thema-geschichte.html", "thema-recherche.html", "referenz-beispiel.html",
                "inhalte.html", "inhalte-leistungen.html", "inhalte-referenzen.html",
                "inhalte-projekte.html", "inhalte-kapitel.html", "inhalte-quellen.html", "katalog-projekt-beispiel.html",
                "lesekapitel-beispiel.html",
                ".nojekyll", "LICENSE.txt", "assets/public.css", "assets/site-design-navigation.css", "assets/article-presentation.css"}
    # Prove the exporter isolates managed public metadata even if the build shell inherits it.
    env = {name: value for name, value in fixture_environment("json").items()
           if not name.startswith("CMS_") and name != "SITE_DB_PATH"}
    env |= {"CMS_PUBLIC_BASE_URL": CANONICAL, "CMS_PUBLIC_RELEASE_ID": RELEASE_PROOF}
    with tempfile.TemporaryDirectory(prefix="hybrid-cms-release-demo-") as directory:
        root = Path(directory)
        hashes = []
        for output in (root / "first", root / "second"):
            result = subprocess.run([sys.executable, str(ROOT / "demo/build.py"), "--output", str(output)],
                                    env=env, capture_output=True, text=True, timeout=60, check=False)
            check(result.returncode == 0, f"Static demo build failed:\n{result.stderr}")
            exported = {path.relative_to(output).as_posix(): path.read_bytes()
                        for path in output.rglob("*") if path.is_file()}
            check(set(exported) == expected, "Static output contains files outside the public demo manifest")
            check(exported["LICENSE.txt"] == (ROOT / "LICENSE").read_bytes(),
                  "Static demo changed the repository license text")
            for name in expected:
                if not name.endswith(".html"):
                    continue
                page = exported[name].decode("utf-8")
                check(not any(marker in page for marker in (
                    "DRAFT_FIXTURE", "CMS03_WITHDRAWN_FIXTURE", "interner-testentwurf", SLUG, STORED, UNSAVED,
                    "application/ld+json", "cms-release", RELEASE_PROOF, "admin.php", "preview.php",
                    "content-api-v1.php", "structured-content-v1.php",
                )), f"Static article contains non-demo or server-only references: {name}")
            check(b"erste-inhalte.html" in exported["index.html"] and b"projekt-notiz.html" in exported["index.html"],
                  "Strict static output lost its public synthetic links")
            for name in ("thema-geschichte.html", "thema-recherche.html"):
                check(b'referenz-beispiel.html' in exported[name],
                      f"Static topic lost its shared published reference: {name}")
            overview = exported["inhalte.html"].decode()
            projects = exported["inhalte-projekte.html"].decode()
            references = exported["inhalte-referenzen.html"].decode()
            empty = exported["inhalte-quellen.html"].decode()
            check("3 Treffer" in overview and "Fiktives Werkstattprojekt" in overview
                  and "Gemeinsame Beispielreferenz" in overview and "Fiktives Lesekapitel" in overview,
                  "Unfiltered catalogue fixtures incomplete")
            library = exported["inhalte-kapitel.html"].decode()
            chapter = exported["lesekapitel-beispiel.html"].decode()
            check("1 Treffer" in library and 'href="lesekapitel-beispiel.html"' in library
                  and 'href="#abschnitt-2"' in chapter and 'id="abschnitt-2"' in chapter,
                  "Static library lost the released chapter, navigation, or its anchor")
            check(overview.index("Fiktives Werkstattprojekt") < overview.index("Gemeinsame Beispielreferenz"),
                  "Synthetic catalogue is not using the fixed timestamp and ID tie-breaker")
            check("1 Treffer" in projects and "Fiktives Werkstattprojekt" in projects
                  and "Gemeinsame Beispielreferenz" not in projects, "Project filter count or listing is wrong")
            check('href="inhalte-referenzen.html" aria-current="true"' in references
                  and "1 Treffer" in references and "Fiktives Werkstattprojekt" not in references,
                  "Reference filter lost its selected state or filtered results")
            check("0 Treffer" in empty and "Keine Treffer für diesen Inhaltstyp" in empty
                  and 'href="inhalte.html"' in empty, "Empty filter does not provide a reset")
            hashes.append(exported)
        changed = sorted(name for name in set(hashes[0]) | set(hashes[1]) if hashes[0].get(name) != hashes[1].get(name))
        check(not changed, f"Strict static demo is not reproducible: {', '.join(changed)}")
    print("PASS static Pages: exact repeatable synthetic artifact, no draft or server routes")


def fixture_image():
    def chunk(tag, data):
        return struct.pack(">I", len(data)) + tag + data + struct.pack(">I", zlib.crc32(tag + data))

    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">2I5B", 1, 1, 8, 6, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(bytes(5))) + chunk(b"IEND", b""))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mariadb", "static-demo"), required=True)
    parser.add_argument("--php", default="php")
    options = parser.parse_args()
    if options.backend == "static-demo":
        strict_demo()
        return
    env = fixture_environment(options.backend)
    with tempfile.TemporaryDirectory(prefix="hybrid-cms-release-ci-") as directory:
        sandbox = Path(directory)
        root, sessions = sandbox / "starter", sandbox / "sessions"
        root.mkdir(mode=0o700)
        sessions.mkdir(mode=0o700)
        for part in ("app", "bin", "public"):
            source = ROOT / part
            check(not source.is_symlink() and not any(entry.is_symlink() for entry in source.rglob("*")),
                  "A source directory contains a symbolic link")
            shutil.copytree(source, root / part)
        (root / "var").mkdir(mode=0o700)
        (root / "config").mkdir(mode=0o700)
        (root / "config" / "sites.json").write_text('{"version":1,"sites":[]}', encoding="utf-8")
        fixture = root / "public" / FIXTURE_IMAGE_PATH
        fixture.parent.mkdir(exist_ok=True, parents=True)
        fixture.write_bytes(fixture_image())
        exercise(root, sessions, env, options.php, options.backend)


if __name__ == "__main__":
    main()
