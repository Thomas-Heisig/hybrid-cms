#!/usr/bin/env python3
"""Audit-only real Chromium interactions; runs a private, disposable JSON installation."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.request import urlopen
from urllib.parse import parse_qs
from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / "p0-browser-evidence"
PASSWORD = "Synthetic-audit-only-2026!"
OUT.mkdir(exist_ok=True)
events = []
failures = []


def event(name, **detail):
    events.append({"check": name, **detail})
    print(json.dumps(events[-1], ensure_ascii=False), flush=True)


def audit(name, work):
    try:
        work()
        event(name, result="pass")
    except Exception as error:
        failures.append(name)
        event(name, result="fail", detail=str(error)[:1500])


def start_server(cmd, root):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    command = [part.replace("{PORT}", str(port)) for part in cmd]
    proc = subprocess.Popen(command, cwd=root, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    base = f"http://127.0.0.1:{port}/"
    for _ in range(60):
        try:
            with urlopen(base, timeout=1) as response:
                if response.status == 200:
                    return proc, base
        except OSError:
            time.sleep(.1)
    proc.terminate()
    raise RuntimeError("The disposable browser fixture did not start")


def geometry(page, label):
    result = page.evaluate("""() => ({
      width: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth,
      height: document.documentElement.scrollHeight, h1: document.querySelector('h1')?.innerText,
      h2: [...document.querySelectorAll('h2')].map(e=>e.innerText),
      mainWidth: document.querySelector("main")?.clientWidth,
      mainScrollWidth: document.querySelector("main")?.scrollWidth,
      controls: [...document.querySelectorAll('button, input, select, textarea')].filter(e => e.getBoundingClientRect().width).length,
      majorOverflow: [...document.querySelectorAll('main *')].filter(e=>{
        const r=e.getBoundingClientRect();return r.width && r.right>innerWidth + 3;
      }).slice(0,6).map(e=>({tag:e.tagName,text:e.textContent?.trim().slice(0,100),right:Math.round(e.getBoundingClientRect().right),
        parent:e.parentElement?.className,mode:getComputedStyle(e.parentElement).display,detailsOpen:e.closest("details")?.open,
        scrollWidth:e.closest("main")?.scrollWidth,parentWidth:e.parentElement?.clientWidth}))
    })""")
    event(label, **result)
    assert result["scroll"] <= result["width"] + 1, "Horizontal overflow: " + json.dumps(result)
    if label.startswith("structured panel geometry"):
        assert not result["majorOverflow"], "Structured controls exceed the viewport: " + json.dumps(result)
        assert result["mainScrollWidth"] <= result["mainWidth"] + 1, "Nested structured work area overflows: " + json.dumps(result)


def authenticate(page, base):
    assert page.goto(base + "admin.php").status == 200
    page.keyboard.press("Tab")
    expect(page.locator("a.skip")).to_be_focused()
    page.keyboard.press("Enter")
    expect(page.locator("main")).to_be_focused()
    page.locator("input[name=password]").fill(PASSWORD)
    page.get_by_role("button", name="Anmelden", exact=True).click()
    expect(page.get_by_role("heading",name="Was möchtest du tun?")).to_be_visible()
    expect(page.locator("#content-editor")).to_have_count(0)
    expect(page.get_by_role("navigation",name="Redaktionsbereiche")).to_be_visible()


def open_area(page, label):
    page.get_by_role("navigation",name="Redaktionsbereiche").get_by_role("link",name=label,exact=True).click()


def observe_confirmation(page, button, action):
    """The browser may prepare a submission, but the test never passes it to PHP."""
    dialogs, intercepted, csp = [], [], []

    def divert(route):
        post = parse_qs(route.request.post_data or "")
        if route.request.method == "POST" and post.get("action") == [action]:
            intercepted.append(route.request.method)
            route.fulfill(status=204, body="")
        else:
            route.continue_()

    def dialog(d):
        dialogs.append(d.type)
        d.dismiss()

    def console(message):
        if "inline event handler" in message.text and "Content Security Policy" in message.text:
            csp.append(message.text[:450])

    page.evaluate("""() => {
      window.auditCspReceived = [];
      window.auditCspListener = event => window.auditCspReceived.push({
        directive: event.effectiveDirective, blocked: event.blockedURI
      });
      window.addEventListener("securitypolicyviolation",window.auditCspListener);
    }""")
    pattern = "**/admin.php*"
    page.route(pattern, divert)
    page.on("dialog", dialog)
    page.on("console", console)
    try:
        # A backup confirmation form requires the acknowledgement checkbox. It
        # can be checked in the fixture because POST is completely intercepted.
        button.click(timeout=3000, no_wait_after=True)
        for _ in range(20):
            if dialogs or intercepted:
                break
            page.wait_for_timeout(50)
        page.wait_for_timeout(250)
        violations = page.evaluate("window.auditCspReceived")
        event("confirmation behavior", action=action, dialogs=dialogs, intercepted_posts=intercepted,
              csp_block=csp, csp_event=violations, delivered_to_backend=False)
        assert dialogs == ["confirm"] and not intercepted, "Cancel did not prevent submission"
    finally:
        page.unroute(pattern, divert)
        page.evaluate('window.removeEventListener("securitypolicyviolation",window.auditCspListener)')
        page.remove_listener("dialog", dialog)
        page.remove_listener("console", console)


def structured_path(page, guest, base, suffix):
    section = page.locator("#cms03")
    topic = "audit-thema-" + suffix
    chapter = "audit-kapitel-" + suffix
    topic_title = "Fiktives Thema " + suffix
    chapter_title = "Fiktives Kapitel " + suffix

    def new_item(slug,title,kind):
        open_area(page,"Strukturierte Inhalte")
        expect(section).to_be_visible()
        page.get_by_role("link",name="Neuen strukturierten Datensatz anlegen").click()
        options = section.locator("[name=structured_type]")
        expect(options.locator("option[value=chapter]")).to_have_text("Kapitel")
        expect(options.locator("option[value=topic]")).to_have_text("Thema")
        section.locator("[name=structured_title]").fill(title)
        section.locator("[name=structured_slug]").fill(slug)
        options.select_option(kind)
        section.locator("[name=structured_body]").fill("Fiktiver Originaltext " + suffix)
        expect(section.get_by_role("button",name="Als Arbeitsentwurf speichern")).to_be_visible()

    def save():
        section.get_by_role("button",name="Als Arbeitsentwurf speichern").click()
        expect(section.get_by_role("heading",name="Arbeitsentwurf bearbeiten")).to_be_visible()

    def publish():
        section.get_by_role("button",name="Gespeicherten Arbeitsentwurf veröffentlichen").click()

    new_item(topic,topic_title,"topic")
    save()
    assert guest.goto(base + "topics.php?slug=" + topic).status == 404
    publish()
    assert guest.goto(base + "topics.php?slug=" + topic).status == 200
    new_item(chapter,chapter_title,"chapter")
    relation = section.get_by_label(topic_title,exact=False).and_(section.locator('[name="relations[belongsTo][]"]'))
    relation.locator("xpath=ancestor::details").locator("summary").click()
    relation.check()
    save()
    assert guest.goto(base + "structured.php?slug=" + chapter).status == 404
    publish()
    assert guest.goto(base + "topics.php?slug=" + topic).status == 200
    expect(guest.get_by_role("link",name=chapter_title)).to_be_visible()
    guest.get_by_role("link",name=chapter_title).click()
    expect(guest.get_by_role("heading",name=chapter_title)).to_be_visible()
    section.locator("[name=structured_body]").fill("Fiktiver privater Änderungsstand")
    save()
    assert guest.reload().status == 200
    expect(guest.locator("main")).to_contain_text("Fiktiver Originaltext")
    expect(guest.locator("main")).not_to_contain_text("privater Änderungsstand")
    history = page.locator("#struktur-fassungen")
    expect(history.get_by_role("heading",name="Fassungsverlauf")).to_be_visible()
    a = history.locator("[name=struktur_fassung_a] option").nth(1).get_attribute("value")
    b = history.locator("[name=struktur_fassung_b] option").nth(2).get_attribute("value")
    history.locator("[name=struktur_fassung_a]").select_option(a)
    history.locator("[name=struktur_fassung_b]").select_option(b)
    history.get_by_role("button",name="Fassungen vergleichen").click()
    expect(history.get_by_role("heading",name="Vergleich der gewählten Fassungen")).to_be_visible()
    restore = history.get_by_role("button",name="Fassung 1 als Arbeitsentwurf wiederherstellen")
    observe_confirmation(page,restore,"restore-structured-version")
    width = page.viewport_size["width"]
    for relation_picker in section.locator("details.relation-picker").all():
        if relation_picker.get_attribute("open") is None:
            relation_picker.locator("summary").click()
    geometry(page,f"structured panel geometry {width}")
    page.locator("#cms03-title").scroll_into_view_if_needed()
    page.screenshot(path=OUT / f"structured-panel-{width}.png")
    page.once("dialog",lambda dialog:dialog.accept())
    section.get_by_role("button",name="Öffentliche Fassung zurückziehen").click()
    assert guest.reload().status == 404
    expect(history.get_by_role("heading",name="Fassungsverlauf")).to_be_visible()


def run_interactions(browser, base):
    context = browser.new_context(viewport={"width": 1440, "height": 900}, accept_downloads=True)
    page = context.new_page()
    guest = browser.new_page(viewport={"width": 1440,"height": 900})
    assert guest.goto(base + "verify-sites.php").status == 403
    authenticate(page, base)
    audit("desktop dashboard 1440x900 reflow", lambda: geometry(page, "desktop dashboard geometry"))
    page.screenshot(path=OUT / "dashboard-desktop.png")
    open_area(page,"Seiten und Beiträge")
    expect(page.locator("#content-editor")).to_be_visible()
    expect(page.get_by_role("navigation",name="Redaktionsbereiche").get_by_role("link",name="Seiten und Beiträge")).to_have_attribute("aria-current","page")
    expect(page.locator("#cms06")).to_have_count(0)
    page.screenshot(path=OUT / "editor-desktop.png")

    editor = page.locator("#content-editor")
    editor.locator("[name=title]").fill("Browser-Prüfung")
    editor.locator("[name=slug]").fill("browser-pruefung")
    editor.locator("[name=body_format]").select_option("structured")
    editor.locator("textarea[name=body]").fill("### Fiktiver Sprung")
    editor.locator("[name=status]").select_option("published")

    def c01():
        with page.expect_popup() as popup:
            page.get_by_role("button", name="Aktuelle Eingaben ansehen (neuer Tab)").click()
        preview = popup.value
        expect(preview.locator("main")).to_contain_text("Ungespeicherte Eingaben")
        expect(preview.get_by_role("heading", level=4)).to_have_text("Fiktiver Sprung")
        assert guest.goto(base + "index.php?seite=browser-pruefung").status == 404
        preview.close()
    audit("CMS01 unsaved real preview; anonymous page stays absent",c01)

    def c02():
        page.bring_to_front()
        with page.expect_navigation() as response:
            editor.get_by_role("button", name="Speichern", exact=True).click()
        assert response.value.status == 422
        expect(page.get_by_role("alert")).to_contain_text("Nicht veröffentlicht")
        expect(editor.locator("textarea[name=body]")).to_have_value("### Fiktiver Sprung")
        link = page.get_by_role("link", name="Zu den Befunden")
        expect(link).to_be_visible()
        state = page.evaluate("""() => ({hasFocus:document.hasFocus(), active:document.activeElement?.outerHTML.slice(0,200),
             isFindings:document.activeElement?.getAttribute("href")==="#freigabecheck"})""")
        event("CMS02 autofocus observation",**state)
        expect(link).to_be_focused()
        page.keyboard.press("Enter")
        assert page.evaluate("location.hash") == "#freigabecheck"
        page.screenshot(path=OUT / "release-blocked.png")
        editor.locator("[name=status]").select_option("draft")
        editor.get_by_role("button", name="Speichern", exact=True).click()
        expect(page.get_by_role("link", name="Gespeicherten Entwurf in der Vorschau öffnen")).to_be_visible()
        assert guest.goto(base + "index.php?seite=browser-pruefung").status == 404
    audit("CMS02 422 retains input and keyboard focus; draft can save",c02)

    def c04():
        editor.locator("textarea[name=body]").fill("# Öffentliche Fassung A")
        editor.locator("[name=status]").select_option("published")
        editor.get_by_role("button", name="Speichern", exact=True).click()
        assert guest.goto(base + "index.php?seite=browser-pruefung").status == 200
        expect(guest.locator("main")).to_contain_text("Öffentliche Fassung A")
        editor.locator("textarea[name=body]").fill("# Private Fassung B")
        editor.locator("[name=status]").select_option("draft")
        editor.get_by_role("button", name="Speichern", exact=True).click()
        assert guest.reload().status == 200
        expect(guest.locator("main")).to_contain_text("Öffentliche Fassung A")
        expect(guest.locator("main")).not_to_contain_text("Private Fassung B")
        page.locator("details.version-history > summary").click()
        history = page.locator("details.version-history")
        a = history.locator("[name=version_a] option").first.get_attribute("value")
        b = history.locator("[name=version_b] option").nth(1).get_attribute("value")
        history.locator("[name=version_a]").select_option(a)
        history.locator("[name=version_b]").select_option(b)
        history.get_by_role("button",name="Fassungen vergleichen").click()
        expect(history.get_by_role("heading",name="Vergleich")).to_be_visible()
        restore = history.get_by_role("button", name="Als Entwurf wiederherstellen").last
        observe_confirmation(page,restore,"restore-version")
        def accept(dialog):
            dialog.accept()
        page.on("dialog",accept)
        try:
            restore.click()
        finally:
            page.remove_listener("dialog",accept)
        expect(editor.locator("textarea[name=body]")).to_have_value("### Fiktiver Sprung")
        assert guest.reload().status == 200
        expect(guest.locator("main")).to_contain_text("Öffentliche Fassung A")
        page.screenshot(path=OUT / "history-desktop.png")
    audit("CMS04 publish/draft/compare/restore preserves public A",c04)

    def c05():
        open_area(page,"Weiterleitungen")
        page.locator("[name=redirect_old_path]").fill("/archiv/browser-alt")
        page.locator("[name=redirect_new_path]").fill("/browser-pruefung")
        page.get_by_role("button",name="Redirect speichern").click()
        expect(page.locator("#cms05")).to_contain_text("Ziel öffentlich sichtbar")
        requests = []
        guest.on("response", lambda r: requests.append((r.url, r.status)))
        guest.goto(base + "archiv/browser-alt")
        assert (base + "archiv/browser-alt", 301) in requests
        expect(guest.locator("main")).to_contain_text("Öffentliche Fassung A")
    audit("CMS05 real browser 301 from nested old address",c05)

    audit("structured publish/draft/withdraw/history and relation",lambda:structured_path(page,guest,base,"desktop"))

    def c06():
        open_area(page,"Sicherung")
        with page.expect_download() as downloaded:
            page.get_by_role("button",name="Backup-Datei herunterladen").click()
        path = downloaded.value.path()
        backup = json.loads(path.read_text())
        assert isinstance(backup,dict) and len(backup)>1
        assert PASSWORD not in path.read_text()
        page.locator("input[name=backup_file]").set_input_files(path)
        page.get_by_role("button",name="Backup prüfen",exact=True).click()
        expect(page.get_by_role("button",name="Backup wiederherstellen")).to_be_visible()
        page.locator("#cms06").screenshot(path=OUT / "backup-desktop.png")
        backup_restore = page.get_by_role("button",name="Backup wiederherstellen")
        restore_section = backup_restore.locator("xpath=ancestor::form")
        restore_section.get_by_role("checkbox").check()
        observe_confirmation(page,backup_restore,"restore-backup")
        event("backup restore limitation",detail="No overwrite of populated instance; blank-target restoration left to lifecycle tests")
    audit("CMS06 backup export and upload validation",c06)

    def c07():
        open_area(page,"Website prüfen")
        expect(page.get_by_role("heading",level=1)).to_contain_text("Veröffentlichten Stand prüfen")
        expect(page.get_by_role("alert")).to_have_text("Site-Konfiguration fehlt oder ist nicht lesbar.")
        page.get_by_role("link",name="Zurück zur Redaktion").click()
        expect(page.get_by_role("heading",name="Was möchtest du tun?")).to_be_visible()
        event("CMS07 request limitation",detail="UI accessed; no external site calls made")
    audit("CMS07 protected UI, empty configuration, return to editor",c07)
    context.close()
    guest.close()


def run_mobile(browser, base, static_base, width, height):
    context = browser.new_context(viewport={"width":width,"height":height},is_mobile=True,has_touch=True,device_scale_factor=1)
    page = context.new_page()
    authenticate(page, base)
    audit(f"mobile dashboard {width}x{height}", lambda: geometry(page, f"mobile dashboard geometry {width}"))
    page.screenshot(path=OUT / f"dashboard-mobile-{width}.png")
    open_area(page, "Seiten und Beiträge")
    expect(page.locator("#content-editor")).to_be_visible()
    audit(f"mobile editor {width}x{height}", lambda: geometry(page, f"mobile editor geometry {width}"))
    open_area(page, "Sicherung")
    audit(f"mobile backup {width}x{height}", lambda: geometry(page, f"mobile backup geometry {width}"))
    page.locator("#cms06-title").scroll_into_view_if_needed()
    page.screenshot(path=OUT / f"backup-mobile-{width}.png")
    mobile_guest = browser.new_page(viewport={"width":width,"height":height},is_mobile=True,has_touch=True)
    audit(f"mobile structured workflow at {width}",lambda:structured_path(page,mobile_guest,base,f"mobil-{width}"))
    mobile_guest.close()
    page.goto(static_base)
    audit(f"mobile static demo {width}x{height}", lambda:geometry(page, f"mobile static geometry {width}"))
    page.keyboard.press("Tab")
    expect(page.locator("a.skip")).to_be_focused()
    page.screenshot(path=OUT / f"pages-mobile-{width}.png")
    context.close()


with tempfile.TemporaryDirectory(prefix="cms-p0-audit-") as directory:
    fixture = Path(directory)
    for name in ("app","bin","public"):
        shutil.copytree(ROOT / name, fixture / name)
    (fixture / "var").mkdir(mode=0o700)
    env = {k:v for k,v in os.environ.items() if not k.startswith("CMS_")}
    subprocess.run(["php","bin/setup.php","Fiktives CMS-Audit","json"],cwd=fixture,check=True,env=env)
    subprocess.run(["php","bin/set-password.php"],cwd=fixture,check=True,env=env,text=True,input=(PASSWORD+"\n")*2)
    server, base = start_server(["php","-S","127.0.0.1:{PORT}","-t","public"],fixture)
    static_server = None
    try:
        static = fixture / "static"
        build = subprocess.run(["python3","demo/build.py","--output",str(static)],cwd=ROOT,env=env)
        if build.returncode == 0:
            static_server, static_base = start_server(["python3","-m","http.server","{PORT}","--bind","127.0.0.1"],static)
        else:
            static_base = base
            event("static demo build",result="fail",detail="Used dynamic public template for mobile if build unavailable")
        with sync_playwright() as playwright:
            executable = shutil.which("google-chrome") or shutil.which("chromium")
            browser = playwright.chromium.launch(executable_path=executable)
            audit("desktop interactions",lambda:run_interactions(browser,base))
            for w,h in ((390,844),(320,740)):
                audit(f"mobile navigation and keyboard at {w}",lambda:run_mobile(browser,base,static_base,w,h))
    finally:
        if static_server:
            static_server.terminate()
            static_server.wait(timeout=5)
        server.terminate()
        server.wait(timeout=5)
        (OUT / "observations.json").write_text(json.dumps(events,ensure_ascii=False,indent=2))
    if failures:
        raise SystemExit("Failed checks: " + ", ".join(failures))
