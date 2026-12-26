#!/usr/bin/env python3
"""Exercise the same public chapter navigation on the JSON and SQLite backends."""
from pathlib import Path
import shutil
import tempfile

from playwright.sync_api import expect, sync_playwright
from starter_behavior import ROOT, cli, fixture_environment, serve
from public_css_contract import check_layout_contract

SEED = r"""
require 'app/starter.php';
$store = starterStorage();
$save = static function (string $type, string $slug, string $title, string $status = 'published',
                         array $links = [], string $body = '', int $id = 0, int $version = 0) use ($store): int {
    return $store->saveStructuredItem($id, $version, [
        'type' => $type, 'status' => $status, 'slug' => $slug,
        'title' => $title, 'summary' => '', 'body' => $body,
    ], $links);
};
$project = $save('project', 'fiktives-leseprojekt', 'Fiktives Leseprojekt');
$topic = $save('topic', 'lesethema', 'Lesethema');
$body = <<<'DOC'
:::cms10
# Einstieg
Ein synthetischer Kapitelinhalt.

## Zweiter Abschnitt
Hier steht eine zweite Übung.

:::lernbaustein
Titel: Kleine Übung
Lernziel: Navigation nachvollziehen
Dauer: 2
Mikroaufgabe: Öffne das Inhaltsverzeichnis.
Quelle: structured.php?slug=fiktives-leseprojekt
Weiterlink: #abschnitt-2
:::
DOC;
$current = $save('chapter', 'lesekapitel', 'Lesekapitel', 'published',
                 ['partOf' => [$project], 'belongsTo' => [$topic]], $body);
$sibling = $save('chapter', 'nachbarkapitel', 'Nachbarkapitel', 'published', ['partOf' => [$project]]);
$save('chapter', 'nachbarkapitel', 'DRAFT_FIXTURE_NEUER_TITEL', 'draft', [], id: $sibling, version: 1);
$save('chapter', 'unterkapitel', 'Unterkapitel A', 'published', ['partOf' => [$current]]);
$save('chapter', 'entwurf-nachbar', 'DRAFT_FIXTURE_PRIVAT', 'draft', ['partOf' => [$project]]);
$save('chapter', 'alter-nachbar', 'PRIVATE_FIXTURE_ZURUECKGEZOGEN', 'withdrawn', ['partOf' => [$project]]);
$save('reference', 'andere-inhalte', 'Keine Kapitel-Navigation', 'published', ['partOf' => [$project]]);
"""


def browser_case(browser, backend):
    with tempfile.TemporaryDirectory(prefix=f"cms-reading-{backend}-") as work:
        root = Path(work) / "site"
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir()
        sessions = Path(work) / "sessions"
        sessions.mkdir(mode=0o700)
        env = fixture_environment(backend)
        cli(root, env, "php", ["bin/setup.php", "Leseprobe", backend])
        cli(root, env, "php", ["-r", SEED])
        with serve(root, sessions, env, "php", f"reading-{backend}") as base:
            route = base + "structured.php?slug=lesekapitel"
            context = browser.new_context(viewport={"width": 1200, "height": 850}, java_script_enabled=False)
            try:
                desktop = context.new_page()
                response = desktop.goto(route)
                assert response and response.status == 200
                markup = response.text()
                assert "DRAFT_FIXTURE" not in markup and "PRIVATE_FIXTURE" not in markup
                assert 'href="structured.php?slug=andere-inhalte"' not in markup
                assert desktop.locator("body").get_attribute("data-public-density") is None
                assert desktop.locator(".starter-footer").evaluate("el => getComputedStyle(el).display") == "flex"
                pane = desktop.locator(".reading-navigation-desktop")
                expect(pane).to_be_visible()
                expect(desktop.locator(".reading-navigation-mobile")).to_be_hidden()
                article = desktop.locator("#kapiteltext")
                assert pane.bounding_box()["x"] < article.bounding_box()["x"]
                expect(pane.locator('[aria-current="page"]')).to_have_text("Lesekapitel")
                expect(pane.get_by_role("link", name="Fiktives Leseprojekt")).to_have_attribute("href", "structured.php?slug=fiktives-leseprojekt")
                expect(pane.get_by_role("link", name="Nachbarkapitel")).to_have_attribute("href", "structured.php?slug=nachbarkapitel")
                expect(pane.get_by_role("link", name="Unterkapitel A")).to_have_attribute("href", "structured.php?slug=unterkapitel")
                expect(pane.get_by_role("link", name="Lesethema")).to_have_attribute("href", "topics.php?slug=lesethema")
                desktop.goto(base + "structured.php?slug=fiktives-leseprojekt")
                expect(desktop.locator(".reading-layout")).to_have_count(0)
                for slug in ("entwurf-nachbar", "alter-nachbar"):
                    assert desktop.goto(base + "structured.php?slug=" + slug).status == 404

                mobile = context.new_page()
                mobile.set_viewport_size({"width": 320, "height": 760})
                mobile.goto(route)
                assert mobile.locator("body").get_attribute("data-public-density") is None
                assert mobile.locator(".starter-footer").evaluate("el => getComputedStyle(el).display") == "flex"
                details = mobile.locator(".reading-navigation-mobile")
                summary = details.locator("summary")
                expect(summary).to_be_visible()
                expect(mobile.locator(".reading-navigation-desktop")).to_be_hidden()
                assert details.get_attribute("open") is None
                summary.focus()
                summary.press("Enter")
                expect(details).to_have_attribute("open", "")
                summary.press("Space")
                assert details.get_attribute("open") is None
                summary.press("Enter")
                expect(details).to_have_attribute("open", "")
                expect(details.get_by_role("link", name="Zweiter Abschnitt")).to_have_attribute("href", "#abschnitt-2")
                details.get_by_role("link", name="Zweiter Abschnitt").click()
                expect(mobile).to_have_url(route + "#abschnitt-2")
                expect(mobile.locator("h3#abschnitt-2")).to_have_text("Zweiter Abschnitt")
                assert mobile.evaluate("document.documentElement.scrollWidth <= window.innerWidth")

                # Exercise route navigation from an independently opened panel, not by
                # asking a synthetic click to auto-scroll back from a deep fragment
                # through both the sticky header and the bounded panel scroll area.
                mobile.goto(route)
                summary.press("Enter")
                expect(details).to_have_attribute("open", "")
                details.get_by_role("link", name="Nachbarkapitel").click()
                expect(mobile).to_have_url(base + "structured.php?slug=nachbarkapitel")
                expect(mobile.get_by_role("heading", level=1)).to_have_text("Nachbarkapitel")
                expect(mobile.locator('article#kapiteltext')).to_be_visible()
            finally:
                context.close()
    print(f"PASS chapter links, mobile disclosure, anchors and published snapshots ({backend})")


if __name__ == "__main__":
    with sync_playwright() as pw:
        chrome = shutil.which("google-chrome") or shutil.which("chromium")
        browser = pw.chromium.launch(headless=True, **({"executable_path": chrome} if chrome else {}))
        try:
            check_layout_contract(browser, ROOT / "public/assets/public.css")
            for driver in ("json", "sqlite"):
                browser_case(browser, driver)
        finally:
            browser.close()
