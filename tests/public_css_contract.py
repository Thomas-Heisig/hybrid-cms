"""Browser-computed contract for both neutral public layout variants."""
from playwright.sync_api import expect

MARKUP = """<!doctype html><meta charset="utf-8"><body class="starter">
<main class="starter-main" id="inhalt">
<nav class="contents-nav"><ol><li><a href="#article">Abschnitt</a></li></ol></nav>
<aside class="reading-navigation"><ul><li><a href="#article">Kapitel</a></li></ul></aside>
<section class="public-section article-chronology" id="article"><h2>Chronologie</h2>
<ul><li><time>1900</time><a href="#article">Ereignis</a></li>
<li><time>1901</time><a href="#article">Ereignis 2</a></li></ul></section>
<section class="public-section article-continue"><h2>Weitere Inhalte</h2>
<ul><li><a href="#article">Eins</a></li><li><a href="#article">Zwei</a></li><li><a href="#article">Drei</a></li></ul></section>
</main><footer class="starter-footer"><nav class="public-breadcrumb"><ol><li><a href="#inhalt">Start</a></li></ol></nav>
<div class="starter-footer-identity"><a class="starter-footer-brand" href="#inhalt">CMS</a></div>
<nav class="starter-footer-navigation"><a href="#inhalt">Kontakt</a></nav>
</footer></body>"""


def check_layout_contract(browser, stylesheet):
    page = browser.new_page(viewport={"width": 1440, "height": 900}, reduced_motion="reduce")
    try:
        page.set_content(MARKUP)
        page.add_style_tag(path=str(stylesheet))

        def style(selector, property_name):
            return page.locator(selector).first.evaluate("(el, prop) => getComputedStyle(el)[prop]", property_name)

        def columns(selector):
            return len(style(selector, "gridTemplateColumns").split())

        for compact in (False, True):
            page.locator("body").evaluate(
                "(body, compact) => compact ? body.setAttribute('data-public-density', 'compact') : body.removeAttribute('data-public-density')",
                compact,
            )
            for width in (1440, 390):
                page.set_viewport_size({"width": width, "height": 900})
                assert style(".starter-footer", "display") == ("grid" if compact else "flex")
                if compact and width > 700:
                    assert columns(".starter-footer") == 3
                for selector in (".contents-nav ol", ".reading-navigation ul"):
                    padding = float(style(selector, "paddingInlineStart").removesuffix("px"))
                    if compact:
                        assert padding == 0 and style(selector, "listStyleType") == "none"
                    else:
                        assert padding >= 16
                assert style(".article-chronology li", "display") == ("grid" if compact else "list-item")
                assert columns(".article-chronology ul") == (2 if compact and width > 760 else 1)
                assert columns(".article-continue ul") == (3 if compact and width > 760 else 1)
                page.locator(".contents-nav a").focus()
                assert style(".contents-nav a", "outlineStyle") != "none"
                assert float(style(".contents-nav a", "outlineWidth").removesuffix("px")) >= 2
                expect(page.locator(".contents-nav a")).to_be_focused()
        print("PASS computed public standard/compact rules: desktop/mobile footer, navigation, chronology, related links and focus")
    finally:
        page.close()
