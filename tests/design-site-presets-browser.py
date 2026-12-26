#!/usr/bin/env python3
"""Exercise the six shared site design families through real PHP and Chromium."""
import importlib.util
import json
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
spec = importlib.util.spec_from_file_location("contrast_fixture", ROOT / "tests/design-variants-browser.py")
contrast = importlib.util.module_from_spec(spec)
assert spec.loader is not None
spec.loader.exec_module(contrast)
PALETTES = {
    "standard": "rgb(246, 243, 235)",
    "fantasy": "rgb(240, 234, 220)",
    "business": "rgb(243, 239, 231)",
    "expert": "rgb(241, 243, 245)",
    "modern": "rgb(242, 243, 237)",
    "2027-ng": "rgb(243, 239, 251)",
}
VIEWPORTS = ((320, 700), (390, 844), (900, 520), (1024, 800), (1440, 900))


def find_nav(page, mobile):
    if mobile:
        menu = page.locator("details.site-mobile-menu")
        assert menu.is_visible()
        assert not page.locator(".header > .public-nav").is_visible()
        summary = menu.locator("summary")
        assert summary.bounding_box()["height"] >= 44
        summary.focus()
        assert summary.evaluate("el => getComputedStyle(el).outlineWidth") != "0px"
        summary.press("Space")
        assert menu.evaluate("el => el.open")
        link = menu.locator(".site-mobile-links a[href='topics.php']")
    else:
        assert not page.locator("details.site-mobile-menu").is_visible()
        link = page.locator(".header > .public-nav a[href='topics.php']")
    assert link.is_visible()
    assert link.bounding_box()["height"] >= 44
    link.focus()
    assert link.evaluate("el => getComputedStyle(el).outlineWidth") != "0px"
    return link


def check_home(page, base, design, width, height):
    response = page.goto(base + "/", wait_until="load")
    assert response and response.ok and page.locator(f'body.design-{design}[data-site-design="{design}"]').count() == 1
    assert page.locator(f'link[href="assets/design-{design}.css"]').count() == 1
    assert page.locator("body").evaluate("el => getComputedStyle(el).backgroundColor") == PALETTES[design]
    assert page.evaluate(contrast.VERIFY_CONTRAST), (design, width)
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1"), (design, width)
    assert page.evaluate("getComputedStyle(document.documentElement).scrollBehavior") == "auto"
    hero = page.locator(".public-hero")
    assert hero.evaluate("el => getComputedStyle(el).animationName") == "none"
    title, stats = (hero.locator("h1").bounding_box(), hero.locator(".public-hero-meta").bounding_box())
    if design == "expert" and width >= 901:
        assert stats["x"] >= title["x"] + title["width"]
    else:
        assert stats["y"] >= title["y"] + title["height"]
    cards = page.locator(".public-card-grid").first
    grid_columns = cards.evaluate("el => getComputedStyle(el).gridTemplateColumns").split()
    if width <= 700:
        assert len(grid_columns) == 1
    elif design == "business":
        assert len(grid_columns) == 2
    elif design == "standard":
        # Standard uses responsive auto-fit tracks of at least 18rem.
        # Assert the exact number of occupied tracks, not an old fixed 2-column layout.
        expected = cards.evaluate("""el => {
            const style = getComputedStyle(el);
            const gap = parseFloat(style.columnGap) || 0;
            const width = el.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            const min = 18 * parseFloat(getComputedStyle(document.documentElement).fontSize);
            return Math.min(el.querySelectorAll(':scope > li').length,
                Math.max(1, Math.floor((width + gap + 1) / (min + gap))));
        }""")
        occupied = [column for column in grid_columns if float(column.removesuffix("px")) > 0]
        assert len(occupied) == expected, (width, grid_columns, expected)
    if design == "business":
        assert hero.evaluate("el => parseFloat(getComputedStyle(el).borderInlineStartWidth)") >= 7
    if design == "2027-ng" and width >= 1050:
        lead, next_card = [cards.locator("li").nth(index).bounding_box() for index in (0, 1)]
        assert len(grid_columns) == 3 and lead["width"] > next_card["width"] * 1.9
        assert abs(lead["y"] - next_card["y"]) <= 2 and lead["x"] < next_card["x"]
    if design == "modern":
        check_modern_shell(page, width)
    if width <= 700 or height <= 576:
        assert page.locator(".starter-footer").evaluate("el => getComputedStyle(el).position") == "static"


def check_modern_shell(page, width):
    header = page.locator("body > .header").bounding_box()
    main = page.locator("body > .starter-main").bounding_box()
    if width >= 1001:
        assert 250 <= header["width"] <= 260 and main["x"] >= header["x"] + header["width"]
    else:
        assert header["width"] >= width - 2 and main["y"] >= header["y"] + header["height"] - 1


def check(browser, base, design, width, height):
    context = browser.new_context(viewport={"width": width, "height": height},
                                  java_script_enabled=False, reduced_motion="reduce")
    try:
        page = context.new_page()
        page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        check_home(page, base, design, width, height)
        link = find_nav(page, width <= 700)
        link.press("Enter")
        assert page.url.endswith("topics.php")
        assert page.locator(f"body.design-{design}").count() == 1
        if design == "modern":
            check_modern_shell(page, width)
        page.goto(base + "/", wait_until="load")
        detail = page.locator(".public-card-grid a").last
        detail.focus()
        detail.press("Enter")
        assert "index.php?seite=beispiel-" in page.url
        assert "Ein fiktiver Inhalt." in page.locator(".article-body").inner_text()
        assert page.locator(f"body.design-{design}").count() == 1
        if width == 320:
            page.emulate_media(forced_colors="active")
            assert page.evaluate("matchMedia('(forced-colors: active)').matches")
            find_nav(page, True)
    finally:
        context.close()


def check_zeitspuren(browser, base):
    for width in (320, 768, 1440):
        ctx = browser.new_context(viewport={"width": width, "height": 900},
                                  java_script_enabled=False, reduced_motion="reduce")
        try:
            page = ctx.new_page()
            page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
            assert page.goto(base + "/", wait_until="load").ok
            assert page.locator('[data-cms-template="zeitspuren:home"]').count() == 1
            assert page.locator(".zeitspuren-portal > .zeitspuren-hero h1").is_visible()
            assert page.locator(".zeitspuren-bento .public-card-title").count() > 0
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
            if width <= 900:
                menu = page.locator(".zeitspuren-menu")
                assert menu.is_visible()
                menu.locator("summary").press("Space")
                assert menu.evaluate("el => el.open")
                menu.get_by_role("link", name="Themen", exact=True).click()
            else:
                page.locator(".zeitspuren-desktop").get_by_role("link", name="Themen", exact=True).click()
            assert page.locator('[data-cms-template="zeitspuren:topics"]').count() == 1
            assert page.goto(base + "/chronologie.php?kind=place", wait_until="load").ok
            assert page.locator('[data-cms-template="zeitspuren:chronology"]').count() == 1
            assert page.locator(".zeitspuren-time-summary").is_visible()
            assert page.goto(base + "/", wait_until="load").ok
            page.locator('.zeitspuren-bento a[href^="index.php?seite="]').first.click()
            assert page.locator('[data-cms-template="zeitspuren:article"]').count() == 1
            assert "Ein fiktiver Inhalt." in page.locator(".article-body").inner_text()
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
        finally:
            ctx.close()


def check_heimatatlas(browser, base):
    for width in (320, 390, 760, 761, 1100, 1101, 1586):
        ctx = browser.new_context(viewport={"width": width, "height": 992},
                                  java_script_enabled=False, reduced_motion="reduce")
        try:
            page = ctx.new_page()
            page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
            assert page.goto(base + "/", wait_until="load").ok
            assert page.locator('[data-cms-template="heimatatlas:home"]').count() == 1
            assert page.locator(".atlas-hero h1").is_visible()
            mark=page.locator("img.atlas-mark")
            assert mark.get_attribute("src") == "assets/design/heimatatlas-bildmarke.webp"
            assert mark.get_attribute("alt") == "" and mark.evaluate("el => el.complete && el.naturalWidth > 0")
            assert page.locator(".atlas-recent .public-card-title").count() == 6
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
            search = page.locator(".atlas-search button") if width > 1100 else page.locator(".atlas-search-compact")
            assert search.is_visible()
            search.focus()
            assert search.evaluate("el => el === document.activeElement")
            assert search.bounding_box()["height"] >= 44
            if width <= 760:
                menu = page.locator(".atlas-menu")
                assert menu.is_visible()
                menu.locator("summary").press("Space")
                assert menu.evaluate("el => el.open")
                menu.get_by_role("link", name="Themen", exact=True).click()
            else:
                page.locator(".atlas-desktop").get_by_role("link", name="Themen", exact=True).click()
            assert page.locator('[data-cms-template="heimatatlas:topics"]').count() == 1
            art=page.locator("img.atlas-masthead-engraving")
            assert art.get_attribute("src") == "assets/design/heimatatlas-landschaft.webp" and art.get_attribute("alt") == ""
            assert art.is_visible() == (width > 760)
            if width > 760: assert art.evaluate("el => el.complete && el.naturalWidth > 0")
            assert page.goto(base + "/", wait_until="load").ok
            page.locator('.atlas-recent a[href^="index.php?seite="]').first.click()
            assert page.locator('[data-cms-template="heimatatlas:article"]').count() == 1
            assert page.locator(".atlas-article-main .article-body").inner_text() == "Ein fiktiver Inhalt."
            assert page.locator(".atlas-article-sources").is_visible()
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
            assert "Georgia" in page.locator("h1").first.evaluate("el => getComputedStyle(el).fontFamily")
            assert page.evaluate("getComputedStyle(document.body).backgroundColor") == "rgb(246, 239, 227)"
        finally:
            ctx.close()


def check_expert_navigation(browser, base):
    """Use one saved preset at desktop and mobile widths, without JavaScript."""
    for width in (390, 1440):
        ctx = browser.new_context(viewport={"width": width, "height": 900}, java_script_enabled=False)
        try:
            page = ctx.new_page()
            page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
            assert page.goto(base + "/", wait_until="load").ok
            assert page.locator("body[data-design-custom]").count() == 1
            assert "Verdana" in page.locator("body").evaluate("el => getComputedStyle(el).fontFamily")
            assert "Palatino" in page.locator("h1").first.evaluate("el => getComputedStyle(el).fontFamily")
            menu = page.locator("details.site-mobile-menu")
            desktop = page.locator(".header > .public-nav")
            if width <= 700:
                assert desktop.is_visible() and not menu.is_visible()
                link = desktop.locator("a[href='topics.php']")
            else:
                assert menu.is_visible() and not desktop.is_visible()
                menu.locator("summary").press("Space")
                assert menu.evaluate("el => el.open")
                link = menu.locator("a[href='topics.php']")
                footer = page.locator(".starter-footer-navigation")
                assert len(footer.evaluate("el => getComputedStyle(el).gridTemplateColumns").split()) == 3
            assert link.is_visible()
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
            link.press("Enter")
            assert page.url.endswith("topics.php")
        finally:
            ctx.close()

def main():
    with tempfile.TemporaryDirectory(prefix="cms-design-familien-") as directory:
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
                with fixture.serve(path, env, "") as base:
                    page = browser.new_page()
                    response = page.goto(base + "/", wait_until="load")
                    assert response and response.ok
                    assert not page.locator('link[href="assets/design-standard.css"]').count()
                    assert not page.locator("body.design-standard").count()
                    page.close()
                for design in PALETTES:
                    with fixture.serve(path, env, design) as base:
                        for width, height in VIEWPORTS:
                            check(browser, base, design, width, height)
                with fixture.serve(path, env, "zeitspuren") as base:
                    check_zeitspuren(browser, base)
                with fixture.serve(path, env, "heimatatlas") as base:
                    check_heimatatlas(browser, base)
                (path / "var" / "design-preset.json").write_text(json.dumps({
                    "schema": 2, "preset": "standard", "expert": {"standard": {
                        "enabled": True, "advanced": True, "font": "verdana",
                        "heading_font": "palatino", "menu_style": "burger",
                        "mobile_menu": "hidden", "footer_layout": "split", "footer_columns": 3,
                    }},
                }), encoding="utf-8")
                with fixture.serve(path, env, "") as base:
                    check_expert_navigation(browser, base)
            finally:
                browser.close()
    print("Six shared design families: 30 PHP/browser cases, with real routes and keyboard navigation.")


if __name__ == "__main__":
    main()
