#!/usr/bin/env python3
"""Exercise all visual experiments over real PHP, with JavaScript turned off."""
import importlib.util
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

from playwright.sync_api import sync_playwright


ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("design_fixture", ROOT / "tests/design-presets-browser.py")
fixture = importlib.util.module_from_spec(spec)
assert spec.loader is not None
spec.loader.exec_module(fixture)
VARIANTS = {
    "pixelgarten": ("rgb(255, 246, 252)", "22px"),
    "analogspur": ("rgb(245, 242, 233)", "8px"),
    "rahmenmagazin": ("rgb(248, 242, 231)", "4px"),
}
VERIFY_CONTRAST = """() => {
    const css = getComputedStyle(document.body);
    const color = key => css.getPropertyValue('--pub-' + key).trim();
    const relative = value => {
        const hex = value.slice(1);
        const channels = hex.match(/../g).map(ch => parseInt(ch, 16) / 255);
        const c = channels.map(v => v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4);
        return .2126 * c[0] + .7152 * c[1] + .0722 * c[2];
    };
    const ratio = (a, b) => {
        const [lighter, darker] = [relative(a), relative(b)].sort((x, y) => y - x);
        return (lighter + .05) / (darker + .05);
    };
    return [
        ['ink', 'bg'], ['ink', 'surface'], ['ink', 'surface-soft'], ['ink', 'accent'],
        ['muted', 'bg'], ['muted', 'surface'], ['muted', 'surface-soft'],
        ['primary', 'bg'], ['primary', 'surface'], ['primary-dark', 'surface-soft'],
        ['sidebar-ink', 'sidebar'], ['sidebar-muted', 'sidebar'],
    ].every(([a, b]) => ratio(color(a), color(b)) >= 4.5)
        && ratio('#ffffff', color('primary')) >= 4.5;
}"""


def visible_navigation_first(page, width):
    if width > 700:
        return page.locator(".public-nav a").first
    details = page.locator(".site-mobile-menu")
    if details.get_attribute("open") is None:
        details.locator("summary").press("Enter")
    assert details.get_attribute("open") is not None
    return details.locator(".site-mobile-links a").first


def visit(browser, base, design, width, height):
    context = browser.new_context(viewport={"width": width, "height": height},
                                  java_script_enabled=False, reduced_motion="reduce")
    try:
        page = context.new_page()
        page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        response = page.goto(base + "/", wait_until="load")
        assert response and response.ok and page.locator(f"body.design-{design}").count() == 1
        assert page.locator(f'link[href="assets/design-{design}.css"]').count() == 1
        bg, radius = VARIANTS[design]
        assert page.locator("body").evaluate("(el) => getComputedStyle(el).backgroundColor") == bg
        assert page.locator(".public-hero").evaluate("(el) => getComputedStyle(el).borderTopLeftRadius") == radius
        assert page.evaluate(VERIFY_CONTRAST), (design, width)
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1"), (design, width)
        assert page.evaluate("getComputedStyle(document.documentElement).scrollBehavior") == "auto"
        assert page.locator(".public-hero").evaluate("(el) => getComputedStyle(el).animationName") == "none"
        nav_link = visible_navigation_first(page, width)
        assert nav_link.bounding_box()["height"] >= 44
        page.keyboard.press("Tab")
        nav_link.focus()
        assert nav_link.evaluate("(el) => getComputedStyle(el).outlineWidth") != "0px"
        if width <= 700 or height <= 700:
            assert page.locator(".starter-footer").evaluate("(el) => getComputedStyle(el).position") == "static"
        if design == "analogspur":
            assert page.locator(".public-hero").evaluate("(el) => getComputedStyle(el).borderImageSource").startswith("repeating-linear-gradient")
        if design == "rahmenmagazin":
            grid = page.locator(".public-card-grid").first
            assert len(grid.evaluate("(el) => getComputedStyle(el).gridTemplateColumns").split()) == (3 if width >= 1024 else 2 if width >= 768 else 1)
            first, second = [grid.locator("li").nth(index).bounding_box() for index in (0, 1)]
            if width >= 1024:
                assert first["width"] > second["width"] * 1.9 and first["x"] < second["x"]
                assert abs(first["y"] - second["y"]) <= 2
            elif width < 768:
                assert first["x"] == second["x"] and first["y"] < second["y"]
        link = page.locator(".public-card-grid a").last
        link.focus()
        link.press("Enter")
        assert "index.php?seite=beispiel-" in page.url
        assert page.locator(f"body.design-{design}").count() == 1
        assert "Ein fiktiver Inhalt." in page.locator(".article-body").inner_text()
        if width == 320:
            page.emulate_media(forced_colors="active")
            assert page.evaluate("matchMedia('(forced-colors: active)').matches")
            nav_link = visible_navigation_first(page, width)
            nav_link.focus()
            assert nav_link.evaluate("(el) => getComputedStyle(el).outlineWidth") != "0px"
    finally:
        context.close()


def main():
    with tempfile.TemporaryDirectory(prefix="cms-design-varianten-") as directory:
        path = Path(directory)
        (path / "var").mkdir(mode=0o700)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, path / folder)
        env = dict(os.environ)
        env.pop("CMS_DESIGN_PRESET", None)
        subprocess.run(["php", "bin/setup.php", "Beispielredaktion", "json"],
                       cwd=path, env=env, check=True, timeout=20)
        subprocess.run(["php", "-r", fixture.FIXTURE], cwd=path, env=env, check=True, timeout=20)
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch()
            try:
                for design in VARIANTS:
                    with fixture.serve(path, env, design) as base:
                        for width, height in ((320, 700), (820, 600), (1440, 900)):
                            visit(browser, base, design, width, height)
            finally:
                browser.close()
    print("Three optional variants: real PHP, 320px, editorial grid, text contrast, keyboard and reduced motion passed.")


if __name__ == "__main__":
    main()
