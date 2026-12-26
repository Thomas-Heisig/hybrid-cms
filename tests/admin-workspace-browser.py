#!/usr/bin/env python3
"""Exercise the neutral administration shell and editorial actions on real PHP."""
from pathlib import Path
import re
import shutil
import tempfile

from playwright.sync_api import expect, sync_playwright
from starter_behavior import ROOT, cli, fixture_environment, serve
from admin_asset_contract import check_shared_assets

PASSWORD = "synthetic-admin-workspace-password"
SEED = """
require 'app/starter.php';
$s = starterStorage();
for ($i = 0; $i < 53; $i++) {
    $s->save(0, 1, ['slug'=>'test-'.$i, 'title'=>'Listenprobe '.$i, 'type'=>'post',
        'body'=>'Synthetischer Text', 'excerpt'=>'', 'body_format'=>'plain', 'status'=>'draft']);
}
$s->save(0, 1, ['slug'=>str_repeat('a',100), 'title'=>'Lange Adresse', 'type'=>'post',
    'body'=>'Originaltext', 'excerpt'=>'', 'status'=>'published', 'body_format'=>'plain']);
$s->save(0, 1, ['slug'=>str_repeat('a',94).'-kopie', 'title'=>'Vorhandene Kopie', 'type'=>'post',
    'body'=>'Anderer Inhalt', 'excerpt'=>'', 'status'=>'draft', 'body_format'=>'plain']);
$s->saveStructuredItem(0, 0, ['type'=>'topic', 'slug'=>'seo-thema', 'title'=>'Öffentliches Thema',
    'summary'=>'Öffentliche Kurzbeschreibung', 'body'=>'Öffentlicher Inhalt', 'status'=>'published'], []);
"""


def sign_in(page, base):
    assert page.goto(base + "admin.php").status == 200
    expect(page.locator(".admin-sidebar")).to_have_count(0)
    page.locator('input[name=password]').fill(PASSWORD)
    page.get_by_role("button", name="Anmelden", exact=True).click()
    expect(page.locator(".admin-sidebar")).to_be_attached()


def run(browser, driver):
    with tempfile.TemporaryDirectory(prefix="cms-admin-workspace-") as work:
        root = Path(work) / "site"
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir()
        sessions = Path(work) / "sessions"
        sessions.mkdir(mode=0o700)
        env = fixture_environment(driver)
        env['CMS_PUBLIC_BASE_URL'] = 'https://cms.example.test/wissen/'
        cli(root, env, "php", ["bin/setup.php", "Redaktionsprobe", driver])
        cli(root, env, "php", ["bin/set-password.php"], f"{PASSWORD}\n{PASSWORD}\n")
        cli(root, env, "php", ["-r", SEED])
        with serve(root, sessions, env, "php", "admin-workspace") as base:
            check_shared_assets(browser, base)
            page = browser.new_page(viewport={"width": 390, "height": 844})
            errors = []
            page.on("pageerror", lambda error: errors.append(str(error)))
            try:
                sign_in(page, base)
                stats = page.get_by_role("region", name="Kennzahlen")
                expect(stats).to_contain_text("55")
                sidebar = page.locator("#admin-sidebar")
                toggle = page.locator(".admin-menu-toggle")
                expect(toggle).to_be_visible()
                expect(sidebar).not_to_be_visible()
                toggle.click()
                expect(sidebar).to_be_visible()
                expect(toggle).to_have_attribute("aria-expanded", "true")
                page.keyboard.press("Control+k")
                search = sidebar.get_by_role("searchbox", name="Arbeitsbereich suchen")
                expect(search).to_be_focused()
                search.fill("sicherung")
                expect(sidebar.get_by_role("link", name="Sicherung", exact=True)).to_be_visible()
                expect(sidebar.get_by_role("link", name="Medienbibliothek")).not_to_be_visible()
                search.fill("nicht vorhanden 123")
                expect(sidebar.get_by_text("Kein Arbeitsbereich gefunden.")).to_be_visible()
                search.fill("")
                page.keyboard.press("Escape")
                expect(toggle).to_be_focused()
                expect(sidebar).not_to_be_visible()

                # The dashboard's main card is one-click navigation; options are optional.
                options = page.get_by_role("button", name="Seiten & Beiträge: Öffnungsoptionen")
                options.click()
                dialog = page.get_by_role("dialog")
                expect(dialog).to_be_visible()
                expect(dialog.get_by_role("link", name="Arbeitsbereich öffnen")).to_be_visible()
                assert dialog.locator("iframe").count() == 0
                page.keyboard.press("Escape")
                expect(options).to_be_focused()
                page.locator(".admin-quick").filter(has_text="Seiten & Beiträge").click()
                expect(page.locator("#content-editor")).to_have_count(0)
                listing = page.get_by_role("region", name="Alle Inhalte")
                expect(listing.locator("li")).to_have_count(25)
                expect(listing.locator(".admin-chip").filter(has_text="Online")).to_have_text("Online 1")
                listing.get_by_label("Sortierung aller Treffer").select_option("az")
                listing.get_by_role("button", name="Inhalte finden").click()
                expect(listing.locator("li").first).to_contain_text("Lange Adresse")
                expect(listing.locator("li").nth(1)).to_contain_text("Listenprobe 0")
                listing.get_by_role("link", name="Weitere Treffer").click()
                expect(listing.get_by_text("Seite 2 von 3")).to_be_visible()
                expect(listing.locator("li").first).to_contain_text("Listenprobe 24")
                listing.get_by_label("Im Titel suchen").fill("Lange Adresse")
                listing.get_by_role("button", name="Inhalte finden").click()
                listing.get_by_role("link", name="Lange Adresse").click()

                # The real editor retains the original working values and state.
                expect(page.locator("#editor-body")).to_have_value("Originaltext")
                seo = page.locator("[data-seo-preview]")
                expect(seo.locator("[data-seo-public-title]")).to_have_text("Lange Adresse")
                expect(seo.locator("[data-seo-public-address]")).to_have_text("https://cms.example.test/wissen/index.php?seite=" + "a" * 100)
                expect(seo.locator("[data-seo-description-hint]")).to_contain_text("Kurzbeschreibung ergänzen")
                page.locator("#editor-title").fill("Privater Titel " + "ä" * 61)
                page.locator("#editor-excerpt").fill("Privat <script id='seo-marker'>Test</script>")
                expect(seo.locator("[data-seo-title-hint]")).to_contain_text("Kürzung prüfen")
                expect(seo.locator("[data-seo-description]")).to_have_text("Privat <script id='seo-marker'>Test</script>")
                expect(seo.locator("#seo-marker")).to_have_count(0)
                expect(seo.locator("[data-seo-public-title]")).to_have_text("Lange Adresse")
                assert "Privater Titel" not in page.request.get(base + "index.php?seite=" + "a" * 100).text()
                page.locator("#editor-title").fill("Lange Adresse")
                page.locator("#editor-excerpt").fill("")
                page.get_by_role("button", name="Alle Bereiche schließen").click()
                expect(page.locator("#editor-body")).not_to_be_visible()
                page.get_by_role("navigation", name="Im Editor springen").get_by_role("link", name="Text", exact=True).click()
                expect(page.locator("#editor-body")).to_be_visible()
                page.locator("#editor-body").fill("Noch nicht gespeicherter Testtext")
                expect(page.locator("[data-admin-dirty-state]")).to_have_text("Ungespeicherte Änderungen")
                with page.expect_popup() as popup_info:
                    page.keyboard.press("Control+Shift+p")
                popup = popup_info.value
                popup.wait_for_load_state()
                expect(popup.locator("article")).to_contain_text("Noch nicht gespeicherter Testtext")
                popup.close()
                expect(page.locator("[data-admin-dirty-state]")).to_have_text("Ungespeicherte Änderungen")
                page.locator("#editor-body").fill("Originaltext")
                expect(page.locator("[data-admin-dirty-state]")).to_have_text("Keine ungespeicherten Änderungen")
                page.once("dialog", lambda native: native.accept())
                page.get_by_role("button", name="Als neuen Entwurf duplizieren").click()
                expect(page.locator("#editor-title")).to_have_value("Lange Adresse (Kopie)")
                clone = page.locator("input[name=slug]").input_value()
                assert clone.endswith("-kopie-2") and len(clone) <= 100
                assert page.request.get(base + "index.php?seite=" + clone).status == 404
                original = page.request.get(base + "index.php?seite=" + "a" * 100)
                assert original.status == 200 and "Originaltext" in original.text()
                expect(page.locator("#editor-body")).to_have_value("Originaltext")
                # Save shortcut submits the actual draft button, not publication.
                page.locator("#editor-body").fill("Private Kopie geändert")
                prior_version = int(page.locator("form#content-editor input[name=version]").input_value())
                with page.expect_navigation():
                    page.keyboard.press("Control+s")
                expect(page).to_have_url(re.compile(r"admin\.php\?bearbeiten=\d+(?:#editor-body)?$"))
                expect(page.locator("#editor-body")).to_have_value("Private Kopie geändert")
                assert int(page.locator("form#content-editor input[name=version]").input_value()) == prior_version + 1
                assert page.request.get(base + "index.php?seite=" + clone).status == 404
                assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
                assert page.goto(base + "admin.php?strukturiert=1").status == 200
                seo = page.locator("[data-seo-preview]")
                expect(seo.locator("[data-seo-address]")).to_have_text("https://cms.example.test/wissen/topics.php?slug=seo-thema")
                expect(seo.locator("[data-seo-public-title]")).to_have_text("Öffentliches Thema")
                page.locator("[name=structured_title]").fill("Privates Thema")
                page.locator("[name=structured_summary]").fill("Neue private Beschreibung")
                expect(seo.locator("[data-seo-title]")).to_have_text("Privates Thema")
                expect(seo.locator("[data-seo-public-description]")).to_have_text("Öffentliche Kurzbeschreibung")
                page.get_by_role("button", name="Als Arbeitsentwurf speichern", exact=True).click()
                expect(seo.locator("[data-seo-title]")).to_have_text("Privates Thema")
                expect(seo.locator("[data-seo-public-title]")).to_have_text("Öffentliches Thema")
                public = page.request.get(base + "topics.php?slug=seo-thema")
                assert public.status == 200 and "Neue private Beschreibung" not in public.text()
                assert 'property="og:title" content="Öffentliches Thema"' in public.text()
                assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
                assert not errors, errors
            finally:
                page.close()

            # Progressive enhancement: the mobile navigation and all server filters work without JS.
            static = browser.new_page(java_script_enabled=False, viewport={"width": 390, "height": 844})
            try:
                sign_in(static, base)
                nav = static.get_by_role("navigation", name="Redaktionsbereiche")
                expect(nav).to_be_visible()
                nav.get_by_role("link", name="Seiten & Beiträge").click()
                expect(static.get_by_role("region", name="Alle Inhalte")).to_be_visible()
                expect(static.locator("#content-editor")).to_have_count(0)
                expect(static.get_by_role("button", name="Menü öffnen")).not_to_be_visible()
                assert static.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
                assert static.goto(base + "admin.php?strukturiert=1").status == 200
                expect(static.locator("[data-seo-title]")).to_have_text("Privates Thema")
                expect(static.locator("[data-seo-public-title]")).to_have_text("Öffentliches Thema")
            finally:
                static.close()


def main():
    with sync_playwright() as pw:
        chrome = shutil.which("google-chrome") or shutil.which("chromium")
        browser = pw.chromium.launch(headless=True, **({"executable_path": chrome} if chrome else {}))
        try:
            for driver in ("json", "sqlite"):
                run(browser, driver)
                print(f"PASS {driver}: administration shell, global sorting, draft copy, keyboard and no-JS mobile fallback")
        finally:
            browser.close()


if __name__ == "__main__":
    main()
