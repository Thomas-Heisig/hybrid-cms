#!/usr/bin/env python3
"""Real Chromium coverage for the native editor ZIP upload and restore controls."""
import importlib
from pathlib import Path
import random
import re
import secrets
import shutil
import tempfile

from playwright.sync_api import expect, sync_playwright

from starter_behavior import check, cli, fixture_environment, serve

fixture = importlib.import_module("cms-06-roundtrip")
CHUNK_BYTES = 65536
EDITOR = "admin.php?bereich=sicherung"
SEED = r'''
require "app/starter.php";
$store = starterStorage();
$store->save(0, 1, ['title'=>$argv[1], 'slug'=>$argv[2], 'excerpt'=>'', 'body'=>$argv[1],
    'body_format'=>'plain', 'type'=>'post', 'status'=>'published']);
'''
ZIP = r'''
require "app/starter.php";
require "app/backup-zip.php";
$store = starterStorage();
\HybridCms\Media\storeBytes($store, file_get_contents($argv[1]), "synthetic.pdf",
    ["revision"=>\HybridCms\Media\state($store)["revision"]]);
echo \HybridCms\Backup\createZipBackup($store);
'''


def public_markers(guest, url, restored):
    old = guest.goto(url + "index.php?seite=before-restore")
    check(old.status == (404 if restored else 200), "Published target marker changed at the wrong step.")
    new = guest.goto(url + "index.php?seite=from-backup")
    check(new.status == (200 if restored else 404), "Incoming marker was exposed before restore, or not restored.")


def open_sicherung(page, url, password):
    check(page.goto(url + EDITOR).status == 200, "The synthetic sign-in form did not open.")
    page.locator('input[name="password"]').fill(password)
    page.locator('form').filter(has=page.locator('input[name="password"]')).locator('button').click()
    page.wait_for_url(url + 'admin.php')
    check(page.goto(url + EDITOR).status == 200, "The backup workspace did not open.")
    expect(page.locator('[data-backup-upload]')).to_be_visible()


def exercise(base):
    php = shutil.which("php")
    env = fixture_environment("json")
    env["CMS_BACKUP_CHUNK_BYTES"] = str(CHUNK_BYTES)
    password = secrets.token_urlsafe(27)
    source, _ = fixture.install(base / "source", php, env, "json", "Synthetic source")
    target, sessions = fixture.install(base / "target", php, env, "sqlite", "Synthetic target", password)
    cli(source, env, php, ["-r", SEED, "Synthetic from backup", "from-backup"])
    cli(target, env, php, ["-r", SEED, "Synthetic before restore", "before-restore"])
    pdf = base / "synthetic.pdf"
    pdf.write_bytes(b"%PDF-1.4" + bytes([10]) + random.Random(604).randbytes(3 * CHUNK_BYTES + 317))
    archive = Path(cli(source, env, php, ["-r", ZIP, str(pdf)]))
    archive_size = archive.stat().st_size
    check(archive_size > CHUNK_BYTES * 3, "This fixture must cross more than three real ZIP sections.")

    with serve(target, sessions, env, php, "browser-upload") as url, sync_playwright() as pw:
        chromium = shutil.which("google-chrome") or shutil.which("chromium")
        browser = pw.chromium.launch(headless=True, **({"executable_path": chromium} if chromium else {}))
        editor = browser.new_context()
        page = editor.new_page()
        guest = browser.new_context().new_page()
        open_sicherung(page, url, password)
        public_markers(guest, url, restored=False)
        status = page.locator('[data-backup-message]')
        selector = page.locator('[data-backup-file]')
        start = page.get_by_role('button', name='Hochladen / fortsetzen', exact=True)
        verification = page.get_by_role('button', name='Fertiges ZIP prüfen', exact=True)
        progress = page.locator('[data-backup-progress]')
        append = re.compile(r'/backup-upload\.php\?op=append
        interruptions = []

        def interrupt_after_first_section(route):
            offset = int(route.request.headers["x-backup-offset"])
            if offset == 0:
                route.continue_()
            else:
                interruptions.append(offset)
                route.abort("connectionreset")

        page.route(append, interrupt_after_first_section)
        selector.set_input_files(archive)
        start.click()
        expect(status).to_contain_text("Mit derselben Datei", timeout=10000)
        expect(progress).to_have_js_property("value", (100 * CHUNK_BYTES) // archive_size)
        expect(verification).to_be_hidden()
        check(interruptions and set(interruptions) == {CHUNK_BYTES},
              "Interruption was not after the first actual received part.")
        public_markers(guest, url, restored=False)

        # A separate administrator session may not view or resume the active upload.
        second_session = browser.new_context()
        other_editor = second_session.new_page()
        open_sicherung(other_editor, url, password)
        expect(other_editor.locator('[data-backup-message]')).to_contain_text("anderen Anmeldung")
        second_session.close()

        page.unroute(append, interrupt_after_first_section)
        page.reload()
        expect(progress).to_have_js_property("value", (100 * CHUNK_BYTES) // archive_size)
        expect(verification).to_be_hidden()
        selector.set_input_files(archive)
        resumed_offsets = []
        page.on("request", lambda request: resumed_offsets.append(int(request.headers["x-backup-offset"]))
                if request.url.endswith("backup-upload.php?op=append") else None)
        with page.expect_response(lambda response: response.url.endswith("backup-upload.php?op=start")) as resumed:
            start.click()
        check(resumed.value.json()["offset"] == CHUNK_BYTES, "The browser started again rather than resuming.")
        expect(progress).to_have_js_property("value", 100, timeout=10000)
        expect(verification).to_be_visible()
        check(resumed_offsets and resumed_offsets[0] == CHUNK_BYTES and 0 not in resumed_offsets,
              "The native browser resumed by re-sending a completed part.")
        public_markers(guest, url, restored=False)

        verification.click()
        expect(page.get_by_role("heading", name="ZIP-Prüfung erfolgreich")).to_be_visible(timeout=10000)
        restore = page.get_by_role("button", name="Vorhandene Daten ersetzen", exact=True)
        expect(restore).to_be_visible()
        public_markers(guest, url, restored=False)

        page.locator('input[name="confirm_replace"]').fill("ERSETZEN")
        page.once("dialog", lambda dialog: dialog.accept())
        restore.click()
        expect(page.get_by_text("ZIP-Wiederherstellung abgeschlossen", exact=False)).to_be_visible(timeout=10000)
        public_markers(guest, url, restored=True)
        expect(page.get_by_role("button", name="Letzte Vorher-Sicherung herunterladen")).to_be_visible()
        browser.close()
    print("PASS Chromium: interruption, same-session resume, foreign-session isolation, review without mutation, explicit restore.")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="cms06-browser-smoke-") as work:
        exercise(Path(work))
)
        interruptions = []

        def interrupt_after_first_section(route):
            offset = int(route.request.headers["x-backup-offset"])
            if offset == 0:
                route.continue_()
            else:
                interruptions.append(offset)
                route.abort("connectionreset")

        page.route(append, interrupt_after_first_section)
        selector.set_input_files(archive)
        start.click()
        expect(status).to_contain_text("Mit derselben Datei", timeout=10000)
        expect(progress).to_have_js_property("value", (100 * CHUNK_BYTES) // archive_size)
        expect(verification).to_be_hidden()
        check(interruptions and set(interruptions) == {CHUNK_BYTES},
              "Interruption was not after the first actual received part.")
        public_markers(guest, url, restored=False)

        # A separate administrator session may not view or resume the active upload.
        second_session = browser.new_context()
        other_editor = second_session.new_page()
        open_sicherung(other_editor, url, password)
        expect(other_editor.locator('[data-backup-message]')).to_contain_text("anderen Anmeldung")
        second_session.close()

        page.unroute(append, interrupt_after_first_section)
        page.reload()
        expect(progress).to_have_js_property("value", (100 * CHUNK_BYTES) // archive_size)
        expect(verification).to_be_hidden()
        selector.set_input_files(archive)
        resumed_offsets = []
        page.on("request", lambda request: resumed_offsets.append(int(request.headers["x-backup-offset"]))
                if request.url.endswith("backup-upload.php?op=append") else None)
        with page.expect_response(lambda response: response.url.endswith("backup-upload.php?op=start")) as resumed:
            start.click()
        check(resumed.value.json()["offset"] == CHUNK_BYTES, "The browser started again rather than resuming.")
        expect(progress).to_have_js_property("value", 100, timeout=10000)
        expect(verification).to_be_visible()
        check(resumed_offsets and resumed_offsets[0] == CHUNK_BYTES and 0 not in resumed_offsets,
              "The native browser resumed by re-sending a completed part.")
        public_markers(guest, url, restored=False)

        verification.click()
        expect(page.get_by_role("heading", name="ZIP-Prüfung erfolgreich")).to_be_visible(timeout=10000)
        restore = page.get_by_role("button", name="Vorhandene Daten ersetzen", exact=True)
        expect(restore).to_be_visible()
        public_markers(guest, url, restored=False)

        page.locator('input[name="confirm_replace"]').fill("ERSETZEN")
        page.once("dialog", lambda dialog: dialog.accept())
        restore.click()
        expect(page.get_by_text("ZIP-Wiederherstellung abgeschlossen", exact=False)).to_be_visible(timeout=10000)
        public_markers(guest, url, restored=True)
        expect(page.get_by_role("button", name="Letzte Vorher-Sicherung herunterladen")).to_be_visible()
        browser.close()
    print("PASS Chromium: interruption, same-session resume, foreign-session isolation, review without mutation, explicit restore.")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="cms06-browser-smoke-") as work:
        exercise(Path(work))
