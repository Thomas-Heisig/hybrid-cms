#!/usr/bin/env python3
"""Check both optional design profiles through the local PHP application."""
from contextlib import contextmanager
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time

from playwright.sync_api import sync_playwright


ROOT = Path(__file__).resolve().parents[1]
VIEWPORTS = ((320, 900), (390, 900), (820, 480), (820, 900), (1024, 900), (1440, 900))
FIXTURE = """
require 'app/starter.php';
$s = starterStorage();
for ($i = 1; $i <= 6; $i++) {
    $s->save(0, 1, ['slug'=>'beispiel-'.$i, 'title'=>'Thema und Wissen '.$i, 'type'=>'post',
        'status'=>'published', 'excerpt'=>'Eine lesbare Zusammenfassung.',
        'body_format'=>'plain', 'body'=>'Ein fiktiver Inhalt.']);
}
"""


@contextmanager
def serve(path, env, design):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    command = ["php", "-S", f"127.0.0.1:{port}", "-t", "public"]
    with subprocess.Popen(command, cwd=path, env=dict(env, CMS_DESIGN_PRESET=design),
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as server:
        try:
            for _ in range(50):
                if server.poll() is not None:
                    raise RuntimeError("PHP HTTP server stopped")
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=.2):
                        break
                except OSError:
                    time.sleep(.1)
            else:
                raise RuntimeError("PHP HTTP server not ready")
            yield f"http://127.0.0.1:{port}"
        finally:
            server.terminate()
            server.wait(timeout=10)


def visible_navigation_first(page, width):
    if width > 700:
        return page.locator(".public-nav a").first
    details = page.locator(".site-mobile-menu")
    if details.get_attribute("open") is None:
        details.locator("summary").press("Enter")
    assert details.get_attribute("open") is not None
    return details.locator(".site-mobile-links a").first


def check(browser, base, design, width, height):
    context = browser.new_context(viewport={"width": width, "height": height},
                                  java_script_enabled=False, reduced_motion="reduce")
    try:
        page = context.new_page()
        response = page.goto(base + "/", wait_until="networkidle")
        assert response is not None and response.ok and page.locator(f"body.design-{design}").count() == 1
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), (design, width)
        position = page.locator(".starter-footer").evaluate("el => getComputedStyle(el).position")
        assert position == ("static" if width <= 700 or height <= 576 else "sticky"), (design, width, height)
        assert visible_navigation_first(page, width).bounding_box()["height"] >= 44, (design, width)
        assert page.evaluate("getComputedStyle(document.documentElement).scrollBehavior") == "auto"
        page.keyboard.press("Tab")
        focus = visible_navigation_first(page, width)
        focus.focus()
        assert focus.evaluate("el => getComputedStyle(el).outlineWidth") != "0px"
        if design == "werkbuch":
            cards = page.locator(".public-card-grid").first
            columns = cards.evaluate("el => getComputedStyle(el).gridTemplateColumns").split()
            assert len(columns) == (3 if width >= 992 else 2 if width >= 768 else 1), (design, width)
        title = page.locator("h1").bounding_box()
        meta = page.locator(".public-hero-meta").bounding_box()
        split = width >= (992 if design == "werkbuch" else 864)
        assert (meta["x"] > title["x"] + title["width"] if split else meta["y"] > title["y"]), (design, width)
        first = page.locator(".public-card-grid a").first
        first.click()
        assert "index.php?seite=beispiel-" in page.url
        assert page.locator(f"body.design-{design}").count() == 1
        assert "Ein fiktiver Inhalt." in page.locator(".article-body").inner_text()
    finally:
        context.close()


def main():
    with tempfile.TemporaryDirectory(prefix="cms-design-browser-") as directory:
        path = Path(directory)
        (path / "var").mkdir(mode=0o700)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, path / folder)
        env = dict(os.environ)
        env.pop("CMS_DESIGN_PRESET", None)
        subprocess.run(["php", "bin/setup.php", "Beispielredaktion", "json"],
                       cwd=path, env=env, check=True, timeout=20)
        subprocess.run(["php", "-r", FIXTURE], cwd=path, env=env, check=True, timeout=20)
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch()
            try:
                for design in ("klartext", "werkbuch"):
                    with serve(path, env, design) as base:
                        for width, height in VIEWPORTS:
                            check(browser, base, design, width, height)
            finally:
                browser.close()
    print("Both design profiles: mobile/desktop layout, focus, reduced motion and No-JS links passed.")


if __name__ == "__main__":
    main()
