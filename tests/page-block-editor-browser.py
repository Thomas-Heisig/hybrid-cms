#!/usr/bin/env python3
"""Prove the page block builder in the actual neutral PHP editor."""
from pathlib import Path
import json
import shutil
import tempfile

from playwright.sync_api import expect, sync_playwright
from starter_behavior import ROOT, cli, fixture_environment, serve

PASSWORD = "synthetic-faq-profile-only"


SEED_CONTENT = """
require 'app/starter.php';
$store = starterStorage();
for ($i = 0; $i < 53; $i++) {
    $store->save(0, 1, [
        'title' => 'Listenprobe ' . $i, 'slug' => 'listenprobe-' . $i,
        'excerpt' => '', 'body' => 'Testinhalt',
        'type' => $i === 0 ? 'page' : ($i === 52 ? 'project' : 'post'),
        'status' => $i === 52 ? 'published' : 'draft',
    ]);
}
$rows = $store->editorContents();
if (count($rows) !== 53 || $rows[0]['type'] !== 'project' ||
    $rows[52]['title'] !== 'Listenprobe 0' || $rows[52]['type'] !== 'page') {
    throw new RuntimeException('Editor list is incomplete or incorrectly ordered.');
}
"""


def main():
    with tempfile.TemporaryDirectory(prefix="cms-page-block-editor-") as work:
        root = Path(work) / "site"
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir()
        (root / "config" / "tool-links.json").write_text(json.dumps({
            "beispiel-werkzeug": {"label": "Beispielwerkzeug öffnen", "href": "methodik.html#anleitung"},
            "ungueltig": {"label": "Nicht anbieten", "href": "//example.org/nicht-zugelassen"},
        }), encoding="utf-8")
        (root / "public" / "methodik.html").write_text(
            '<!doctype html><html lang="de"><title>Methodik</title><h1 id="anleitung">Musteranleitung</h1>',
            encoding="utf-8",
        )
        cli(root, fixture_environment("sqlite"), "php", ["-r", r"""
            require 'app/page-blocks.php';
            use function HybridCms\PageBlocks\values;
            if (values('tool-link', ['id' => 'beispiel-werkzeug']) === null ||
                values('tool-link', ['id' => 'unbekannt']) !== null ||
                values('tool-link', ['id' => 'ungueltig']) !== null ||
                values('tool-link', ['id' => 'beispiel-werkzeug', 'href' => 'private']) !== null) {
                exit(1);
            }
        """])
        sessions = Path(work) / "sessions"
        sessions.mkdir(mode=0o700)
        env = fixture_environment("sqlite")
        cli(root, env, "php", ["bin/setup.php", "Bausteinprobe", "sqlite"])
        cli(root, env, "php", ["bin/set-password.php"], f"{PASSWORD}\n{PASSWORD}\n")
        cli(root, env, "php", ["-r", SEED_CONTENT])
        with serve(root, sessions, env, "php", "page-block-editor") as base, sync_playwright() as pw:
            chrome = shutil.which("google-chrome") or shutil.which("chromium")
            browser = pw.chromium.launch(headless=True, **({"executable_path": chrome} if chrome else {}))
            try:
                editor = browser.new_page(viewport={"width": 390, "height": 900})
                editor.goto(base + "admin.php")
                editor.locator('input[name=password]').fill(PASSWORD)
                editor.get_by_role("button", name="Anmelden", exact=True).click()
                editor.goto(base + "admin.php?bereich=inhalte&neu=1")
                nav = editor.get_by_role("navigation", name="Im Editor springen")
                nav.get_by_role("link", name="Text", exact=True).focus()
                editor.keyboard.press("Enter")
                expect(editor).to_have_url(base + "admin.php?bereich=inhalte&neu=1#editor-body")
                listing = editor.get_by_role("region", name="Alle Inhalte")
                expect(listing.locator(".admin-badge")).to_have_text("53 / 53")
                expect(listing.locator("li")).to_have_count(25)
                listing.get_by_role("link", name="Weitere Treffer").click()
                expect(listing.get_by_text("Seite 2 von 3", exact=True)).to_be_visible()
                listing.get_by_label("Im Titel suchen").fill("listenprobe 0")
                listing.get_by_label("Inhaltstyp filtern").select_option("page")
                listing.get_by_label("Status filtern").select_option("draft")
                listing.get_by_role("button", name="Inhalte finden").click()
                expect(listing.locator("li")).to_have_count(1)
                expect(listing.get_by_role("link", name="Listenprobe 0", exact=True)).to_be_visible()
                listing.get_by_label("Im Titel suchen").fill(".*")
                listing.get_by_role("button", name="Inhalte finden").click()
                expect(listing.get_by_text("Keine Treffer.", exact=False)).to_be_visible()
                editor.goto(base + "admin.php?bereich=inhalte&neu=1")
                builder = editor.locator("[data-page-block-builder]")
                expect(builder).to_be_visible()
                button = builder.get_by_role("button", name="Frage und Antwort einsetzen")
                expect(button).to_be_enabled()
                button.click()
                expect(builder.get_by_role("status")).to_have_text("Bitte zuerst strukturierten Text wählen.")
                editor.locator('select[name=body_format]').select_option("structured")
                builder.get_by_label("Frage").fill('Wo ist die „Quelle“?')
                builder.get_by_label("Antwort").fill("Im öffentlichen Register.")
                editor.locator("#editor-body").fill("Vorhandener Text bleibt.")
                button.click()
                expect(builder.get_by_role("status")).to_have_text("Baustein eingefügt, noch nicht gespeichert.")
                value = editor.locator("#editor-body").input_value()
                assert value.startswith("Vorhandener Text bleibt.\n\n:::block faq ") and "Im öffentlichen Register." in value
                hours = editor.locator("[data-hours-block-builder]")
                hours.locator("summary").click()
                monday = hours.locator('[data-hours-day=mon]')
                monday.locator('[data-hours-start]').nth(0).fill("09:00")
                monday.locator('[data-hours-end]').nth(0).fill("12:00")
                monday.locator('[data-hours-start]').nth(1).fill("14:00")
                monday.locator('[data-hours-end]').nth(1).fill("17:00")
                hours.get_by_role("button", name="Öffnungszeiten einsetzen").click()
                expect(hours.get_by_role("status")).to_have_text("Bitte den Stand der letzten Prüfung angeben.")
                assert ":::block opening-hours " not in editor.locator("#editor-body").input_value()
                monday = hours.locator('[data-hours-day=mon]')
                monday.locator('[data-hours-start]').nth(0).fill("09:00")
                monday.locator('[data-hours-end]').nth(0).fill("12:00")
                monday.locator('[data-hours-start]').nth(1).fill("14:00")
                monday.locator('[data-hours-end]').nth(1).fill("17:00")
                hours.locator('[data-hours-checked-at]').fill("2026-12-20")
                hours.locator('[data-hours-directions]').fill("Musterstraße 1\nHaltestelle Beispielplatz")
                hours.locator('[data-hours-representation]').fill("Vertretungsinformation")
                closure = hours.locator('[data-hours-closure-row]').first
                closure.locator('[data-hours-closure-date]').fill("2099-12-25")
                closure.locator('[data-hours-closure-reason]').fill("Feiertag")
                hours.get_by_role("button", name="Schließtag ergänzen").click()
                expect(hours.locator('[data-hours-closure-row]')).to_have_count(2)
                notice = hours.locator('[data-hours-notice-row]').first
                # datetime-local normalizes zero seconds away, even with step="1".
                notice.locator('[data-hours-notice-from]').fill("2099-06-01T09:00")
                notice.locator('[data-hours-notice-from-offset]').fill("+02:00")
                notice.locator('[data-hours-notice-until]').fill("2099-06-02T12:00")
                notice.locator('[data-hours-notice-until-offset]').fill("+02:00")
                notice.locator('[data-hours-notice-text]').fill("Synthetischer befristeter Hinweis")
                notice.locator('[data-hours-notice-from-offset]').fill("+01:00")
                hours.get_by_role("button", name="Öffnungszeiten einsetzen").click()
                expect(hours.get_by_role("status")).to_contain_text("gültige Ortszeit")
                assert ":::block opening-hours " not in editor.locator("#editor-body").input_value()
                notice.locator('[data-hours-notice-from-offset]').fill("+02:00")
                hours.get_by_role("button", name="Öffnungszeiten einsetzen").click()
                expect(hours.get_by_role("status")).to_have_text("Öffnungszeiten eingefügt, noch nicht gespeichert.")
                opening_block = next(
                    line.removeprefix(":::block opening-hours ")
                    for line in editor.locator("#editor-body").input_value().splitlines()
                    if line.startswith(":::block opening-hours ")
                )
                opening_data = json.loads(opening_block)
                assert opening_data["week"]["mon"] == [["09:00", "12:00"], ["14:00", "17:00"]]
                assert opening_data["closures"] == [
                    {"date": "2099-12-25", "reason": "Feiertag"}
                ]
                assert opening_data["notices"] == [{
                    "from": "2099-06-01T09:00:00+02:00",
                    "until": "2099-06-02T12:00:00+02:00",
                    "text": "Synthetischer befristeter Hinweis",
                }]
                assert opening_data["checked_at"] == "2026-12-20"
                assert opening_data["directions"] == "Musterstraße 1\nHaltestelle Beispielplatz"
                assert opening_data["representation"] == "Vertretungsinformation"
                tools = editor.locator("[data-tool-link-builder]")
                expect(tools.get_by_role("option")).to_have_count(2)
                tools.get_by_label("Geprüftes Werkzeug").select_option("beispiel-werkzeug")
                tools.get_by_role("button", name="Werkzeuglink einsetzen").click()
                expect(tools.get_by_role("status")).to_have_text("Werkzeuglink eingefügt, noch nicht gespeichert.")
                assert ':::block tool-link {"id":"beispiel-werkzeug"}' in editor.locator("#editor-body").input_value()
                assert browser.new_page().goto(base + "index.php?seite=synthetische-faq").status == 404
                editor.locator('input[name=title]').fill("Synthetische FAQ")
                editor.locator('input[name=slug]').fill("synthetische-faq")
                editor.locator('textarea[name=excerpt]').fill("Frage und Antwort zur Testquelle.")

                editor.get_by_role("button", name="Veröffentlichen", exact=True).click()
                reader = browser.new_page()
                assert reader.goto(base + "index.php?seite=synthetische-faq").status == 200
                detail = reader.locator("main details").filter(has_text="Im öffentlichen Register.")
                expect(detail.locator("summary")).to_have_text('Wo ist die „Quelle“?')
                expect(detail.get_by_text("Im öffentlichen Register.")).not_to_be_visible()
                detail.locator("summary").focus()
                detail.locator("summary").press("Enter")
                expect(detail.get_by_text("Im öffentlichen Register.")).to_be_visible()
                expect(reader.get_by_role("region", name="Öffnungszeiten")).to_contain_text("09:00–12:00 Uhr, 14:00–17:00 Uhr")
                expect(reader.get_by_role("region", name="Öffnungszeiten")).to_contain_text("20.12.2026")
                expect(reader.get_by_role("region", name="Öffnungszeiten")).to_contain_text("Haltestelle Beispielplatz")
                expect(reader.get_by_role("region", name="Öffnungszeiten")).to_contain_text("25.12.2099")
                expect(reader.get_by_role("region", name="Öffnungszeiten")).not_to_contain_text("Synthetischer befristeter Hinweis")
                static_reader = browser.new_page(java_script_enabled=False)
                assert static_reader.goto(base + "index.php?seite=synthetische-faq").status == 200
                tool_link = static_reader.get_by_role("link", name="Beispielwerkzeug öffnen")
                expect(tool_link).to_have_attribute("href", "methodik.html#anleitung")
                tool_link.focus()
                tool_link.press("Enter")
                expect(static_reader.get_by_role("heading", name="Musteranleitung")).to_be_visible()
                editor.locator("#editor-body").fill("Neuer privater Arbeitsstand.")
                editor.get_by_role("button", name="Entwurf speichern", exact=True).click()
                expect(editor.locator("#editor-body")).to_have_value("Neuer privater Arbeitsstand.")
                assert reader.goto(base + "index.php?seite=synthetische-faq").status == 200
                expect(reader.locator("main")).to_contain_text("Vorhandener Text bleibt.")
                expect(reader.locator("main")).not_to_contain_text("Neuer privater Arbeitsstand.")
                editor.goto(base + "admin.php?bereich=inhalte&liste_status=published#content-list-title")
                online_list = editor.get_by_role("region", name="Alle Inhalte")
                online_row = online_list.locator("li").filter(has_text="Synthetische FAQ")
                expect(online_row).to_contain_text("Online und Arbeitsentwurf")
                online_row.get_by_role("link", name="Synthetische FAQ").click()
                expect(editor.locator("#editor-body")).to_have_value("Neuer privater Arbeitsstand.")
                editor.get_by_role("button", name="Veröffentlichen", exact=True).click()
                assert reader.goto(base + "index.php?seite=synthetische-faq").status == 200
                expect(reader.locator("main")).to_contain_text("Neuer privater Arbeitsstand.")
            finally:
                browser.close()
    print("PASS page-block editor: FAQ, hours and registered no-JavaScript tool link")


if __name__ == "__main__":
    main()
