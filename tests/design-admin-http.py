#!/usr/bin/env python3
"""Exercise real PHP administration, safe preview and installation-only design writes."""
from contextlib import contextmanager
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request


ROOT = Path(__file__).resolve().parents[1]
SECRET = "synthetic-design-preset-fixture"
DESIGNS = ("standard", "fantasy", "business", "expert", "modern", "2027-ng",
           "klartext", "werkbuch", "pixelgarten", "analogspur", "rahmenmagazin", "zeitspuren", "heimatatlas")
FIXTURE = """
require 'app/starter.php';
$s = starterStorage();
$s->setPassword(password_hash($argv[1], PASSWORD_DEFAULT));
$s->save(0, 1, ['slug'=>'oeffentlich', 'title'=>'Öffentlicher Beispielbeitrag','type'=>'post',
                'status'=>'published','excerpt'=>'','body_format'=>'plain','body'=>'Publiziert']);
$s->save(0, 1, ['slug'=>'entwurf', 'title'=>'Unveröffentlichter Testentwurf','type'=>'post',
                'status'=>'draft','excerpt'=>'','body_format'=>'plain','body'=>'Entwurf']);
"""


class Stay(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def request(client, base, path, values=None, method=None):
    data = None if values is None else urlencode(values).encode()
    query = Request(base + path, data=data, method=method)
    try:
        with client.open(query, timeout=7) as reply:
            return reply.status, reply.read().decode(), reply.headers
    except HTTPError as reply:
        return reply.code, reply.read().decode(), reply.headers


@contextmanager
def serve(path, env, options=None):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    command = ["php", "-S", f"127.0.0.1:{port}", "-t", "public"]
    with subprocess.Popen(command, cwd=path, env=dict(env, **(options or {})),
                          stdout=subprocess.DEVNULL) as server:
        try:
            base = f"http://127.0.0.1:{port}"
            for _ in range(50):
                if server.poll() is not None:
                    raise RuntimeError("PHP HTTP server stopped")
                try:
                    assert request(build_opener(Stay()), base, "/")[0] == 200
                    break
                except URLError:
                    time.sleep(.1)
            else:
                raise RuntimeError("PHP HTTP server not ready")
            yield base
        finally:
            server.terminate()
            server.wait(timeout=10)


def csrf(html):
    token = re.search(r'name="csrf"\s+value="([^"]+)"', html)
    assert token is not None, html
    return token.group(1)


def login(base):
    client = build_opener(Stay(), HTTPCookieProcessor(CookieJar()))
    status, form, _ = request(client, base, "/admin.php")
    assert status == 200
    status, _, headers = request(
        client, base, "/admin.php", {"action": "login", "csrf": csrf(form), "password": SECRET},
    )
    assert status == 303 and headers["Location"] == "admin.php"
    return client


def page(client, base):
    status, html, headers = request(client, base, "/admin-design.php")
    assert status == 200 and headers["X-Robots-Tag"] == "noindex, nofollow"
    assert headers["Cache-Control"] == "no-store"
    assert 'href="admin-design.php"' in html and 'Gestaltung' in html
    return html


def public_design(client, base, design, suffix=""):
    status, html, _ = request(client, base, "/index.php" + suffix)
    assert status == 200 and f'design-{design}"' in html and "Öffentlicher Beispielbeitrag" in html
    assert "Unveröffentlichter Testentwurf" not in html


def post(client, base, token, preset, expected):
    return request(client, base, "/admin-design.php", {
        "action": "save", "csrf": token, "preset": preset, "expected": expected,
    })


def unified_site(site, var, env, config, initial, snapshot):
    """Use the actual site editor, never a second write route."""
    state_name = subprocess.check_output(
        ["php", "-r", "require 'app/starter.php'; echo hybridCmsSiteDesignStateName();"],
        cwd=site, env=env, timeout=20, text=True,
    )
    state = var / state_name
    baseline = {"schema": 1, "theme": "business", "footer_mode": "static",
                "home_search": True, "favicon_media_id": None,
                "design_presets": {"business": {"enabled": True, "font": "serif",
                                                "background": "#ede3ca", "line_height": 175}}}
    state.write_text(json.dumps(baseline), encoding="utf-8")
    initial_site = state.read_bytes()
    path = "/admin.php?bereich=design"
    with serve(site, env) as base:
        guest, client = build_opener(Stay()), login(base)
        content_before = snapshot()
        status, _, headers = request(client, base, "/admin-design.php")
        assert status == 303 and headers["Location"] == path.lstrip("/")
        assert post(client, base, "ignored", "klartext", "werkbuch")[0] == 405
        public_design(guest, base, "werkbuch")
        for key in DESIGNS:
            status, panel, _ = request(client, base, path + "&design_theme=" + key)
            assert status == 200 and '<details class="admin-design-expert" data-design-expert>' in panel
            assert 'href="admin-design.php"' not in panel
            assert f'admin-design.php?vorschau={key}' in panel
            status, html, headers = request(client, base, "/admin-design.php?vorschau=" + key)
            assert status == 200 and headers["X-Robots-Tag"] == "noindex, nofollow"
            assert 'href="admin.php?bereich=design">Zurück zur Auswahl' in html
            if key == "zeitspuren":
                assert 'data-cms-template="zeitspuren:' in html and 'class="zeitspuren-menu"' in html
            if key == "heimatatlas":
                assert 'data-cms-template="heimatatlas:' in html and 'class="atlas-menu"' in html
        assert state.read_bytes() == initial_site
        assert config.read_bytes() == initial
        _, form, _ = request(client, base, path + "&design_theme=klartext")
        expert = form.split('class="admin-design-expert"', 1)[1]
        colors = re.findall(r'type="color" name="([^"]+)"', expert)
        numbers = re.findall(r'type="number" name="([^"]+)"[^>]* min="([0-9]+)" max="([0-9]+)"', expert)
        choices = re.findall(r'<select name="([^"]+)">(.*?)</select>', expert, re.S)
        values = {name: "#234567" for name in colors}
        values.update({name: maximum for name, _, maximum in numbers})
        values.update({name: re.findall(r'<option value="([^"]+)"', options)[-1]
                       for name, options in choices if name not in ("design_mode", "template_source")})
        assert len(values) >= 40, sorted(values)
        token = csrf(form)
        saved = {"csrf": token, "action": "save-theme", "theme": "klartext",
                 "design_mode": "custom", "home_search": "0", "enabled": "1", **values}
        assert request(client, base, path, saved)[0] == 303
        current = json.loads(state.read_text())
        preset = current["design_presets"]["klartext"]
        for name, value in values.items():
            assert str(preset[name]) == value, name
        assert current["home_search"] is False
        assert current["footer_mode"] == baseline["footer_mode"]
        assert current["design_unified"] is True
        assert (var / "design-before-unification.json").is_file()
        assert config.read_bytes() == initial
        public_design(guest, base, "klartext")
        assert 'design-werkbuch' not in request(guest, base, "/index.php")[1]
        css = request(guest, base, "/design-preset.css.php")
        css_preview = "/design-preset.css.php?vorschau=klartext"
        assert css[0] == 200 and "#234567" in css[1]
        assert request(guest, base, css_preview)[0] == 403
        assert request(client, base, css_preview)[1] == css[1]
        for key in ("business", "klartext"):
            assert request(client, base, path, {"csrf": token, "action": "save-theme",
                                               "theme": key, "design_mode": "keep"})[0] == 303
        switched = json.loads(state.read_text())
        assert switched["design_presets"] == current["design_presets"]
        assert request(guest, base, "/design-preset.css.php")[1] == css[1]
        assert snapshot() == content_before
    with serve(site, env, {"CMS_DESIGN_PRESET": "pixelgarten"}) as base:
        client = login(base)
        _, html, _ = request(client, base, path)
        assert "Server gibt Pixelgarten" in html
        final = state.read_bytes()
        assert request(client, base, path, dict(saved, csrf=csrf(html)))[0] == 422
        assert state.read_bytes() == final


def main():
    with tempfile.TemporaryDirectory(prefix="cms-design-admin-") as directory:
        site = Path(directory)
        var = site / "var"
        var.mkdir(mode=0o700)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        env = dict(os.environ)
        for key in ("CMS_DESIGN_PRESET", "CMS_PUBLIC_BASE_URL", "CMS_PUBLIC_RELEASE_ID"):
            env.pop(key, None)
        subprocess.run(["php", "bin/setup.php", "Beispielredaktion", "json"], cwd=site, env=env, check=True, timeout=20)
        subprocess.run(["php", "-r", FIXTURE, SECRET], cwd=site, env=env, check=True, timeout=20)
        config = var / "design-preset.json"
        initial = b'{"schema":1,"preset":"werkbuch"}\n'
        config.write_bytes(initial)
        snapshot = lambda: subprocess.check_output(
            ["php", "-r", "require 'app/starter.php'; echo json_encode(starterStorage()->exportSnapshot(), JSON_THROW_ON_ERROR);"],
            cwd=site, env=env, timeout=20,
        )
        if (site / "app/site/themes.php").is_file():
            unified_site(site, var, env, config, initial, snapshot)
            print("Unified design: legacy preservation, every design, all expert fields and CSS round trip verified.")
            return
        with serve(site, env) as base:
            guest = build_opener(Stay())
            for path in ("/admin-design.php", "/admin-design.php?vorschau=klartext"):
                assert request(guest, base, path)[0] == 403
            assert post(guest, base, "bad", "klartext", "werkbuch")[0] == 403
            assert config.read_bytes() == initial
            client = login(base)
            content_before = snapshot()
            html = page(client, base)
            token = csrf(html)
            assert "Werkbuch · Portfolio und Wissen" in html
            for key in DESIGNS:
                assert f'admin-design.php?vorschau={key}' in html
                status, preview, headers = request(client, base, "/admin-design.php?vorschau=" + key)
                assert status == 200 and headers["X-Robots-Tag"] == "noindex, nofollow"
                assert "Gestaltungsvorschau" in preview and "Zurück zur Auswahl" in preview
                assert "Unveröffentlichter Testentwurf" not in preview and 'rel="canonical"' not in preview
                if key != "standard":
                    assert f'design-{key}"' in preview and f'assets/design-{key}.css' in preview
                if key == "zeitspuren":
                    assert 'data-cms-template="zeitspuren:' in preview and 'class="zeitspuren-menu"' in preview
                if key == "heimatatlas":
                    assert 'data-cms-template="heimatatlas:' in preview and 'class="atlas-menu"' in preview
                assert config.read_bytes() == initial
            assert request(client, base, "/admin-design.php?vorschau[]=klartext")[0] == 404
            assert request(client, base, "/admin-design.php?vorschau=klartext", {"csrf": token})[0] == 405
            assert request(client, base, "/admin-design.php?action=save&preset=klartext")[0] == 200
            public_design(guest, base, "werkbuch", "?vorschau=klartext")
            assert post(client, base, "invalid", "klartext", "werkbuch")[0] == 403
            assert post(client, base, token, "../werkbuch", "werkbuch")[0] == 422
            assert post(client, base, token, "klartext", "standard")[0] == 422
            assert config.read_bytes() == initial
            status, _, headers = post(client, base, token, "klartext", "werkbuch")
            assert status == 303 and headers["Location"] == "admin-design.php"
            assert json.loads(config.read_text()) == {"schema": 1, "preset": "klartext"}
            assert "Gestaltungsauswahl gespeichert." in page(client, base)
            public_design(guest, base, "klartext")
            assert post(client, base, token, "standard", "werkbuch")[0] == 422
            assert snapshot() == content_before
            _, edit, _ = request(client, base, "/admin-design.php?bearbeiten=klartext")
            assert edit.count("data-design-rubric") == 4
            revision = re.search(r'name="revision" value="([a-f0-9]{64})"', edit)[1]
            rubric = edit.split("<summary>Expert-Einstellungen</summary>", 1)[1]
            values = {name: "#234567" for name in re.findall(r'type="color" name="([^"]+)"', rubric)}
            values.update({name: maximum for name, maximum in
                           re.findall(r'type="number" name="([^"]+)"[^>]* max="([0-9]+)"', rubric)})
            fields = re.findall(r'<select name="([^"]+)">(.*?)</select>', rubric, re.S)
            values.update({name: re.findall(r'<option value="([^"]+)"', options)[-1]
                           for name, options in fields if name != "design_mode"})
            assert len(values) >= 40
            data = {"action": "save", "expected": "klartext", "revision": revision, "preset": "klartext",
                    "csrf": token, "design_mode": "custom", "enabled": "1", **values}
            assert request(client, base, "/admin-design.php", data)[0] == 303
            state = json.loads(config.read_text())
            assert state["schema"] == 2 and state["expert"]["klartext"]["advanced"] is True
            for key, value in values.items():
                assert str(state["expert"]["klartext"][key]) == value, key
            assert request(client, base, "/admin-design.php", data)[0] == 422
            status, styled, _ = request(guest, base, "/index.php?seite=oeffentlich")
            assert status == 200 and 'data-design-custom="true"' in styled and 'design-settings.css.php' in styled
            css = request(guest, base, "/design-settings.css.php")
            assert css[0] == 200 and "#234567" in css[1]
            preview_css = "/design-settings.css.php?vorschau=klartext"
            assert request(guest, base, preview_css)[0] == 403
            assert request(client, base, preview_css)[1] == css[1]
            for key in ("modern", "klartext"):
                _, form, _ = request(client, base, "/admin-design.php?bearbeiten=" + key)
                new_revision = re.search(r'name="revision" value="([a-f0-9]{64})"', form)[1]
                before = json.loads(config.read_text())["preset"]
                assert request(client, base, "/admin-design.php", {
                    "action":"save", "expected":before, "revision":new_revision, "preset":key, "csrf":token,
                })[0] == 303
            assert json.loads(config.read_text())["expert"] == state["expert"]
            assert snapshot() == content_before
            future = b'{"schema":2,"preset":"rahmenmagazin"}\n'
            config.write_bytes(future)
            assert "nicht überschrieben" in page(client, base)
            assert post(client, base, token, "standard", "")[0] == 422
            assert config.read_bytes() == future
        config.write_bytes(initial)
        with serve(site, env, {"CMS_DESIGN_PRESET": "pixelgarten"}) as base:
            client = login(base)
            html = page(client, base)
            assert 'id="active-design">Pixelgarten' in html and "Separat gespeichert: Werkbuch" in html
            assert "Öffentlich aktivieren" not in html
            # A crafted submission with real session token is still refused.
            _, login_page, _ = request(client, base, "/admin.php?bereich=inhalte")
            status, message, _ = post(client, base, csrf(login_page), "standard", "werkbuch")
            assert status == 422 and "Servervorgabe" in message
            preview_status, preview, _ = request(client, base, "/admin-design.php?vorschau=klartext")
            assert preview_status == 200 and 'design-klartext"' in preview
            public_design(build_opener(Stay()), base, "pixelgarten")
            assert config.read_bytes() == initial
    print("Design admin: authenticated choices, read-only previews, save and server override verified.")


if __name__ == "__main__":
    subprocess.run(["php", str(ROOT / "tests/zeitspuren-template-engine.php")], cwd=ROOT, check=True, timeout=30)
    main()
