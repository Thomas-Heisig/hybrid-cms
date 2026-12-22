#!/usr/bin/env python3
"""Exercise the actual authenticated editor and public renderer with synthetic content."""
import base64
from http.cookiejar import CookieJar
from pathlib import Path
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler

ROOT = Path(__file__).resolve().parents[1]
PIXEL = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGOQCEn+DwADJgHPt+ClDQAAAABJRU5ErkJggg==")
IMAGE = "assets/images/beispiel.png"
ARCHIVE_IMAGE = "assets/beispiel-archiv/alt.png"
UNREGISTERED_IMAGE = "assets/fremdarchiv/anders.png"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def case(driver):
    with tempfile.TemporaryDirectory(prefix="cms02-") as directory:
        root = Path(directory)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir(mode=0o700)
        image_file = root / "public" / IMAGE
        image_file.parent.mkdir(parents=True, exist_ok=True)
        image_file.write_bytes(PIXEL)
        (image_file.parent / "kein-bild.png").write_text("Kein Bild", encoding="utf-8")
        for source in (ARCHIVE_IMAGE, UNREGISTERED_IMAGE):
            target = root / "public" / source
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(PIXEL)
        subprocess.run(["php", "bin/setup.php", "Fiktive Redaktion", driver], cwd=root, check=True)
        password = "Synthetic-fixture-only!"
        subprocess.run(["php", "bin/set-password.php"], cwd=root, check=True,
                       input=(password + "\n") * 2, text=True)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        host = f"http://127.0.0.1:{port}/"
        process = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", "public"], cwd=root,
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            def request(opener, path, data=None):
                try:
                    response = opener.open(host + path, urlencode(data).encode() if data is not None else None, timeout=4)
                except HTTPError as exc:
                    response = exc
                with response:
                    return response.status, response.headers, response.read().decode("utf-8")

            anonymous = build_opener(NoRedirect())
            editor = build_opener(NoRedirect(), HTTPCookieProcessor(CookieJar()))
            for i in range(60):
                try:
                    code, _, login = request(editor, "admin.php")
                    break
                except URLError:
                    if i == 59:
                        raise
                    time.sleep(.1)
            assert code == 200 and 'name="password"' in login

            def csrf(html):
                return re.search(r'name="csrf" value="([^"]+)"', html)[1]

            assert request(editor, "admin.php", {"action": "login", "csrf": csrf(login), "password": password})[0] == 303
            code, _, html = request(editor, "admin.php")
            assert code == 200
            token = csrf(html)
            item = {"csrf": token, "action": "save", "id": "0", "version": "1",
                    "slug": "zugang", "title": "Ein fiktiver Zugang", "excerpt": "Kurztext & Zeichen",
                    "type": "page", "status": "published", "body_format": "structured",
                    "body": "### Zu tiefe Überschrift\n\n![](" + IMAGE + ")\n\n[Hier klicken](https://beispiel.de/themen)"}
            assert request(anonymous, "admin.php", item)[0] == 403
            code, _, report = request(editor, "admin.php", {**item, "editor_check": "1"})
            assert code == 200 and "Automatische Befunde für die aktuellen Eingaben" in report
            assert "überspringt" in report and "benötigt einen aussagekräftigen Alt-Text" in report
            assert "beschreibt das Ziel nicht ausreichend" in report
            assert request(anonymous, "index.php?seite=zugang")[0] == 404

            code, _, blocked = request(editor, "admin.php", item)
            assert code == 422 and "Nicht veröffentlicht" in blocked
            assert "Zu tiefe Überschrift" in blocked and "Kurztext &amp; Zeichen" in blocked
            assert 'value="structured" selected' in blocked and 'href="#freigabecheck" data-admin-focus' in blocked
            assert request(anonymous, "index.php?seite=zugang")[0] == 404

            code, headers, _ = request(editor, "admin.php", {**item, "status": "draft"})
            assert code == 303
            path = headers["Location"]
            ident = path.split("=")[-1]
            code, _, draft = request(editor, path)
            assert code == 200 and 'name="version" value="1"' in draft
            assert 'value="structured" selected' in draft and "Zu tiefe Überschrift" in draft
            assert request(anonymous, "index.php?seite=zugang")[0] == 404

            edit = {**item, "id": ident, "version": "1"}
            code, _, malformed = request(editor, path, {**edit, "body": "![Beschreibung](https://beispiel.de/bild.png)"})
            assert code == 422 and "Die Bildangabe ist ungültig." in malformed
            code, _, missing = request(editor, path, {**edit, "body": "![Beschreibung](assets/images/fehlt.webp)"})
            assert code == 422 and "Die angegebene lokale Bilddatei fehlt" in missing
            code, _, invalid_image = request(editor, path, {**edit, "body": "![Beschreibung](assets/images/kein-bild.png)"})
            assert code == 422 and "passt nicht zum Dateiformat" in invalid_image
            code, _, whitespace = request(editor, path, {**edit, "body": "![\u00a0\u200b](" + IMAGE + ")"})
            assert code == 422 and "benötigt einen aussagekräftigen Alt-Text" in whitespace

            valid = ("# Zugang und weitere Hinweise\n\n![Weg & Eingang](" + IMAGE + ")\n\n"
                     "!{decorative}(" + IMAGE + ")\n\n[Hier klicken](https://beispiel.de/themen)\n\n"
                     "<strong>Kein HTML</strong>")
            assert request(editor, path, {**edit, "body": valid})[0] == 303
            code, _, page = request(anonymous, "index.php?seite=zugang")
            assert code == 200 and "<h2" in page and "Zugang und weitere Hinweise</h2>" in page
            assert f'src="{IMAGE}" alt="Weg &amp; Eingang"' in page
            assert f'src="{IMAGE}" alt="" data-a11y-purpose="decorative"' in page
            assert "&lt;strong&gt;Kein HTML&lt;/strong&gt;" in page
            with anonymous.open(host + IMAGE, timeout=4) as image:
                assert image.status == 200 and image.headers.get_content_type() == "image/png" and image.read() == PIXEL

            code, _, blocked_live_edit = request(editor, path, {**edit, "version": "2", "title": "Nicht freigeben"})
            assert code == 422 and "Nicht freigeben" in blocked_live_edit
            assert request(anonymous, "index.php?seite=zugang")[2] == page

            # Existing raster files are not enough: only the fixed deployment adapter
            # can extend the ordinary public path allowlist in editor and data validation.
            archive_item = {**item, "slug": "bildarchiv-neutral", "title": "Archivbild",
                            "body": "![Historische Aufnahme](" + ARCHIVE_IMAGE + ")"}
            code, _, denied = request(editor, "admin.php", archive_item)
            assert code == 422 and "Die Bildangabe ist ungültig." in denied
            assert request(anonymous, "index.php?seite=bildarchiv-neutral")[0] == 404

            (root / "app" / "site").mkdir(exist_ok=True)
            (root / "app" / "site" / "image-roots.php").write_text(
                "<?php return ['beispiel-archiv', '../fremdarchiv', 'beispiel-archiv/unterordner'];",
                encoding="utf-8",
            )
            (root / "app" / "site-theme.php").write_text(
                "<?php function hybridCmsSiteImageDetailsUrl(array $block): ?string {"
                "return ($block['src'] ?? '') === 'assets/beispiel-archiv/alt.png'"
                " ? 'bilddetails.php?bild=1&seite=2' : 'https://example.test/'; }",
                encoding="utf-8",
            )
            wrong = {**archive_item, "body": "![Anderes Bild](" + UNREGISTERED_IMAGE + ")"}
            code, _, denied = request(editor, "admin.php", wrong)
            assert code == 422 and "Die Bildangabe ist ungültig." in denied
            subprocess.run(
                ["php", "-r", r"""require 'app/content-model.php';
                exit(HybridCms\Content\validStructuredImage($argv[1])
                    && !HybridCms\Content\validStructuredImage($argv[2])
                    && !HybridCms\Content\validStructuredImage('assets/beispiel-archiv/../anders.png')
                    ? 0 : 1);""", ARCHIVE_IMAGE, UNREGISTERED_IMAGE],
                cwd=root, check=True,
            )
            archive_item["body"] += "\n\n!{decorative}(" + ARCHIVE_IMAGE + ")\n\n![Weiteres Bild](" + IMAGE + ")"
            assert request(editor, "admin.php", archive_item)[0] == 303
            code, _, archive = request(anonymous, "index.php?seite=bildarchiv-neutral")
            detail = 'href="bilddetails.php?bild=1&amp;seite=2"'
            assert code == 200 and archive.count(detail) == 1 and 'href="https://example.test/"' not in archive
            assert f'src="{ARCHIVE_IMAGE}" alt="Historische Aufnahme"' in archive
            assert f'src="{ARCHIVE_IMAGE}" alt="" data-a11y-purpose="decorative"' in archive

            clear = "Unformatierter Text · äüß 😀\n# Kein H2\n![](" + IMAGE + ")"
            assert request(editor, path, {**edit, "version": "2", "body_format": "plain", "body": clear})[0] == 303
            code, _, plain = request(anonymous, "index.php?seite=zugang")
            assert code == 200 and "Unformatierter Text" in plain and "# Kein H2" in plain and "<img" not in plain
            # The generated HTML exceeds 64 KiB after escaping, though the editor input does not.
            long_body = "&" * 14000
            assert request(editor, path, {**edit, "version": "3", "body_format": "plain", "body": long_body})[0] == 303

            # A newly registered page block uses the normal release/preview boundary.
            block = (':::block faq {"frage":"Einzelne Frage <b>mit Text</b>?",'
                     '"antwort":"<script>Nur Text</script> & Antwort"}')
            entry = {**item, "slug": "frage-antwort", "title": "Frage und Antwort", "excerpt": "",
                     "body": block, "status": "draft"}
            assert request(editor, "admin.php", entry)[0] == 303
            code, headers, _ = request(editor, "admin.php", {**entry, "slug": "frage-antwort-vorschau"})
            assert code == 303
            draft_id = headers["Location"].split("=")[-1]
            preview_path = f"preview.php?id={draft_id}&version=1"
            markup = '<details class="cms-functional-block cms-functional-block--faq">'
            assert request(anonymous, preview_path)[0] == 404
            assert request(anonymous, "index.php?seite=frage-antwort-vorschau")[0] == 404
            code, _, preview = request(editor, preview_path)
            assert code == 200 and markup in preview and "&lt;script&gt;Nur Text&lt;/script&gt;" in preview

            for bad_block in (
                ':::block passt-nicht {"frage":"Text","antwort":"Darf nicht erscheinen"}',
                ':::block faq {"frage":"Text","antwort":"Antwort","script":"x"}',
                ':::block faq {"frage":["kein Text"],"antwort":"Antwort"}',
                ':::block faq {"frage":"Text","antwort":',
            ):
                candidate = {**entry, "slug": "ungueltiger-block", "body": bad_block, "status": "published"}
                code, _, denied = request(editor, "admin.php", candidate)
                assert code == 422 and "Der Funktionsblock ist unbekannt oder ungültig." in denied
                assert request(anonymous, "index.php?seite=ungueltiger-block")[0] == 404

            public_entry = {**entry, "slug": "frage-antwort-freigegeben", "status": "published",
                            "body": block + "\n\n```\n" + block + "\n```"}
            assert request(editor, "admin.php", public_entry)[0] == 303
            code, _, block_page = request(anonymous, "index.php?seite=frage-antwort-freigegeben")
            assert code == 200 and block_page.count(markup) == 1
            assert "<summary>Einzelne Frage &lt;b&gt;mit Text&lt;/b&gt;?</summary>" in block_page
            assert "&lt;script&gt;Nur Text&lt;/script&gt; &amp; Antwort" in block_page
            assert "<script>Nur Text</script>" not in block_page and "<pre><code>:::block faq" in block_page
            code, _, search = request(anonymous, "suche.php?q=Einzelne+Frage")
            assert code == 200 and 'href="index.php?seite=frage-antwort-freigegeben"' in search
            assert 'href="index.php?seite=frage-antwort-vorschau"' not in search

            plain_entry = {**public_entry, "slug": "frage-antwort-klartext", "body_format": "plain", "body": block}
            assert request(editor, "admin.php", plain_entry)[0] == 303
            code, _, inert = request(anonymous, "index.php?seite=frage-antwort-klartext")
            assert code == 200 and markup not in inert and ":::block faq" in inert
            print(f"PASS editor publish/accessibility and rendering ({driver})")
        finally:
            process.terminate()
            process.wait(timeout=5)


if __name__ == "__main__":
    case(sys.argv[1])
