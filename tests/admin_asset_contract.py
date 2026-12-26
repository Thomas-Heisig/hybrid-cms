"""Shared passive-module and security checks for the neutral admin JavaScript."""
from playwright.sync_api import expect


FIXTURE = """<!doctype html><meta charset="utf-8">
<body>
<form id="content-editor">
<input name="csrf" type="hidden" value="synthetic-csrf-token">
<input name="title" value="Titel">
<input name="private_secret" value="must-not-send">
<select name="body_format"><option value="plain">Plain</option><option value="structured">Structured</option></select>
<textarea name="body" id="editor-body">Original</textarea>
<div data-page-module-builder>
<button type="button" data-page-module-insert="chronology-filter">Chronikfilter</button>
<button type="button" data-page-module-insert="invalid">Ungültig</button>
<span data-page-module-feedback></span></div>
<div data-reusable-block-builder><select data-reusable-block-id><option value="valid-block">Valid</option></select>
<button type="button" data-reusable-block-insert>Baustein</button><span data-reusable-block-feedback></span></div>
<div data-visual-builder><button type="button" data-visual-add="paragraph">Absatz ergänzen</button><div data-visual-cards></div></div>
<div class="admin-popup-tabs" hidden><button type="button" data-popup-tab="grunddaten">Grunddaten</button>
<button type="button" data-popup-tab="status">Status</button></div>
<div data-popup-panel="grunddaten">Grund</div><div data-popup-panel="status">Statusinhalt</div>
<button type="button" data-editor-tab='malicious"]'>Sonderzeichen</button>
<details data-editor-tab-panel='malicious"]'><summary>Panel</summary></details>
</form>
<details data-live-preview><summary>Vorschau</summary><div data-live-preview-viewport>
<iframe data-live-preview-frame></iframe></div><p data-live-preview-status></p></details>
<a data-content-editor id="external-editor" href="https://invalid.example/">Fremder Editor</a>
<a data-content-editor id="other-editor" href="index.php">Andere Route</a>
<a data-content-editor id="valid-editor" href="admin.php?fixture-editor=1">Editor</a>
<dialog id="content-editor-dialog"><iframe id="content-editor-frame"></iframe></dialog>
<script src="assets/admin.js"></script>
</body>"""


def check_shared_assets(browser, base):
    page = browser.new_page(viewport={"width": 390, "height": 844})
    errors = []
    requests = []
    page.on("pageerror", lambda error: errors.append(str(error)))

    def preview(route):
        request = route.request
        requests.append((request.method, request.post_data or ""))
        route.fulfill(status=200, content_type="text/html", body="<article>Probe</article><script>window.parent.__previewExecuted = true</script>")

    page.route(base + "admin.php?asset-test=1", lambda route: route.fulfill(
        status=200, content_type="text/html", body=FIXTURE))
    page.route(base + "admin.php?fixture-editor=1", lambda route: route.fulfill(
        status=200, content_type="text/html", body="<h1>Isolierter Editor</h1>"))
    page.route(base + "preview.php", preview)
    try:
        page.goto(base + "admin.php?asset-test=1")
        target = page.locator("#editor-body")
        page.get_by_role("button", name="Chronikfilter").click()
        expect(page.locator("[data-page-module-feedback]")).to_contain_text("strukturierten Text")
        expect(target).to_have_value("Original")
        page.locator("[name=body_format]").select_option("structured")
        page.get_by_role("button", name="Ungültig").click()
        expect(target).to_have_value("Original")
        target.fill("Open code fence\n```")
        page.get_by_role("button", name="Chronikfilter").click()
        expect(page.locator("[data-page-module-feedback]")).to_contain_text("Codeblock")
        target.fill("Original")
        page.get_by_role("button", name="Chronikfilter").click()
        expect(target).to_have_value('Original\n\n:::block chronology-filter {"version":"1"}\n')
        page.get_by_role("button", name="Baustein", exact=True).click()
        assert ':::block reusable {"id":"valid-block"}' in target.input_value()
        target.fill("<img id=unsafe-marker src=x onerror=alert(1)>")
        expect(page.locator("[data-visual-cards] textarea")).to_have_value("<img id=unsafe-marker src=x onerror=alert(1)>")
        expect(page.locator("#unsafe-marker")).to_have_count(0)
        first = page.locator("[data-popup-tab=grunddaten]")
        first.focus()
        page.keyboard.press("ArrowRight")
        expect(page.locator("[data-popup-tab=status]")).to_be_focused()
        expect(page.locator("[data-popup-panel=grunddaten]")).not_to_be_visible()
        expect(page.locator("[data-popup-panel=status]")).to_be_visible()
        page.get_by_role("button", name="Sonderzeichen").click()
        expect(page.locator("[data-editor-tab-panel]")).to_have_attribute("open", "")
        frame = page.locator("[data-live-preview-frame]")
        expect(frame).to_have_attribute("sandbox", "")
        page.locator("[data-live-preview] summary").click()
        expect(page.locator("[data-live-preview-status]")).to_have_text("Aktuelle Eingaben; nicht gespeichert.")
        expect(page.frame_locator("[data-live-preview-frame]").locator("article")).to_have_text("Probe")
        assert requests and requests[-1][0] == "POST"
        assert "synthetic-csrf-token" in requests[-1][1] and "must-not-send" not in requests[-1][1]
        assert page.evaluate("window.__previewExecuted === undefined")
        previous = len(requests)
        page.locator("[name=csrf]").evaluate("field => field.remove()")
        page.locator("[name=title]").fill("Ohne CSRF")
        expect(page.locator("[data-live-preview-status]")).to_contain_text("konnte nicht geladen werden")
        assert len(requests) == previous
        page.locator("#external-editor").click()
        page.locator("#other-editor").click()
        expect(page.locator("#content-editor-dialog")).not_to_be_visible()
        expect(page).to_have_url(base + "admin.php?asset-test=1")
        page.locator("#valid-editor").click()
        expect(page.locator("#content-editor-dialog")).to_be_visible()
        expect(page.frame_locator("#content-editor-frame").locator("h1")).to_have_text("Isolierter Editor")
        assert not errors, errors
    finally:
        page.close()
