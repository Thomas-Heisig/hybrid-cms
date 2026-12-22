#!/usr/bin/env python3
"""Exercise the actual media editor with and without JavaScript."""
from pathlib import Path
import shutil
import tempfile
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright
from starter_behavior import ROOT, cli, fixture_environment, serve

PASSWORD = "synthetic-media-view-only"
ROUTE = "admin.php?bereich=medien"
SEED = r"""
require 'app/starter.php';
$store = starterStorage();
$store->migrateMedia();
foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
    HybridCms\Media\storeBytes($store, 'Synthetic media text: ' . $name . PHP_EOL, $name . '.txt', [
        'revision'=>HybridCms\Media\state($store)['revision'], 'category'=>'document',
    ]);
}
"""


def login(page, base):
    page.goto(base + "admin.php")
    page.locator("input[name=password]").fill(PASSWORD)
    page.get_by_role("button", name="Anmelden", exact=True).click()


def main():
    with tempfile.TemporaryDirectory(prefix="cms-media-view-") as work:
        root = Path(work) / "site"
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir()
        sessions = Path(work) / "sessions"
        sessions.mkdir(mode=0o700)
        env = fixture_environment("sqlite")
        cli(root, env, "php", ["bin/setup.php", "Medienprobe", "sqlite"])
        cli(root, env, "php", ["bin/set-password.php"], f"{PASSWORD}\n{PASSWORD}\n")
        cli(root, env, "php", ["-r", SEED])
        with serve(root, sessions, env, "php", "media-view") as base, sync_playwright() as pw:
            chrome = shutil.which("google-chrome") or shutil.which("chromium")
            browser = pw.chromium.launch(headless=True, **({"executable_path": chrome} if chrome else {}))
            try:
                simple = browser.new_page(java_script_enabled=False, viewport={"width": 390, "height": 850})
                login(simple, base)
                simple.goto(base + ROUTE + "&media_category=document&media_sort=title")
                switch = simple.get_by_role("group", name="Mediendarstellung")
                expect(switch.get_by_role("link", name="Raster")).to_have_attribute("aria-current", "true")
                switch.get_by_role("link", name="Liste").press("Enter")
                query = parse_qs(urlsplit(simple.url).query)
                assert query["media_category"] == ["document"] and query["media_sort"] == ["title"]
                expect(simple.locator("[data-media-grid]")).to_have_attribute("data-view", "list")
                expect(switch.get_by_role("link", name="Liste")).to_have_attribute("aria-current", "true")
                expect(simple.locator("[data-core-media-copy]").first).to_be_hidden()
                simple.close()

                editor = browser.new_page(viewport={"width": 1200, "height": 900},
                                          permissions=["clipboard-read", "clipboard-write"])
                login(editor, base)
                editor.goto(base + ROUTE)
                switch = editor.get_by_role("group", name="Mediendarstellung")
                switch.get_by_role("link", name="Liste").click()
                expect(editor.locator("[data-media-grid]")).to_have_attribute("data-view", "list")
                editor.goto(base + ROUTE)
                expect(editor.locator("[data-media-grid]")).to_have_attribute("data-view", "list")
                editor.goto(base + ROUTE + "&media_view=grid")
                expect(editor.locator("[data-media-grid]")).to_have_attribute("data-view", "grid")
                switch.get_by_role("link", name="Liste").click()
                editor.locator(".admin-media-bulk > summary").click()
                search = editor.get_by_label("Medien durchsuchen")
                search.fill("Alpha")
                expect(editor.locator(".admin-media-card:visible")).to_have_count(1)
                editor.get_by_label("Sichtbare Medien auswählen").check()
                expect(editor.locator('input[name="media_ids[]"]:checked')).to_have_count(1)
                expect(editor.locator("[data-media-selection-count]")).to_have_text("1 ausgewählt")
                alpha = editor.locator(".admin-media-card:visible").first
                alpha.get_by_role("button", name="Referenz kopieren").click()
                expect(alpha.get_by_role("status")).to_have_text("Kopiert.")
                assert editor.evaluate("navigator.clipboard.readText()") == "media:1"
                search.fill("Beta")
                expect(editor.locator(".admin-media-card:visible")).to_have_count(1)
                expect(editor.locator("[data-media-selection-count]")).to_contain_text("außerhalb")
                expect(editor.get_by_label("Sichtbare Medien auswählen")).not_to_be_checked()
                search.clear()
                expect(editor.locator(".admin-media-card:visible")).to_have_count(3)
            finally:
                browser.close()


if __name__ == "__main__":
    main()
