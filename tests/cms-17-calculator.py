#!/usr/bin/env python3
"""Exercise CMS-17 in isolated JSON, SQLite or disposable MariaDB installations."""
import argparse
import json
import os
from pathlib import Path
import re
import runpy
import secrets
import shutil
import tempfile

ROOT = Path(__file__).resolve().parents[1]
helpers = runpy.run_path(str(ROOT / "tests" / "content-relations.py"))
run, fixture_env, serve = helpers["run"], helpers["fixture_env"], helpers["serve"]
Client, check, CSRF = helpers["Client"], helpers["check"], helpers["CSRF"]


def run_test(backend, php):
    env = fixture_env(backend) | {"HYBRID_CMS_CALCULATOR_FIXTURE": "1"}
    if backend == "mysql":
        check(env["CMS_DB_HOST"] == "127.0.0.1"
              and os.environ.get("HYBRID_CMS_TEST_DATABASE") == "ephemeral-mariadb",
              "A disposable loopback MariaDB fixture is required.")
    with tempfile.TemporaryDirectory(prefix=f"cms17-{backend}-") as directory:
        home = Path(directory)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, home / folder)
        (home / "var").mkdir(mode=0o700)
        (home / "tests").mkdir()
        shutil.copyfile(ROOT / "tests" / "cms-17-calculator.php", home / "tests" / "cms-17-calculator.php")
        run(php, home, "bin/setup.php", "Calculator fixture", backend, env=env)
        run(php, home, "tests/cms-17-calculator.php", "storage", env=env)
        run(php, home, "bin/migrate-cms17.php", env=env)
        password = secrets.token_urlsafe(24)
        run(php, home, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=env)
        with serve(php, home, env) as host:
            status, page, _ = Client(host).request("/calculator.php")
            check(status == 404 and "nicht aktiviert" in page, "Optional feature is enabled by default.")
        with serve(php, home, env | {"CMS_CALCULATOR_ENABLED": "1"}) as host:
            client = Client(host)
            status, page, _ = client.request("/calculator.php")
            check(status == 200 and "Fläche" in page and "Messwerte" in page and "PRIVATE_" not in page
                  and "WITHDRAWN_" not in page, "Public listing leaked drafts.")
            for identifier in ("private", "withdrawn"):
                status, page, _ = client.request("/calculator.php?id=" + identifier)
                check(status == 404 and "CALCULATOR" not in page, "Private detail leaked.")
            status, page, _ = client.request("/calculator.php?id=area", {"input[width]": "2.5", "input[height]": "4"})
            check(status == 200 and "Ergebnis:" in page and "10 m²" in page and "geometrisches" in page,
                  "Public calculation failed.")
            for data in ({"input[height]": "4"}, {"input[width]": "Text", "input[height]": "4"},
                         {"input[width]": "101", "input[height]": "4"}):
                status, page, _ = client.request("/calculator.php?id=area", data)
                check(status == 422 and 'role="alert"' in page and "Breite" in page, "Invalid numbers silently accepted.")
            status, page, _ = client.request("/calculator.php?id=measurements")
            check(status == 200 and "Länge (m)" in page and "2,50" in page and "<script>kein" not in page,
                  "Public table output failed.")
            status, login, _ = client.request("/admin.php?bereich=rechner")
            check(status == 200 and 'name="password"' in login and 'name="formula"' not in login,
                  "Unauthenticated editor exposed.")
            csrf = CSRF.search(login)[1]
            check(client.request("/admin.php", {"csrf": csrf, "action": "login", "password": password})[0] == 303,
                  "Fixture login failed.")
            status, editor, _ = client.request("/admin.php?bereich=rechner&definition=area")
            check(status == 200 and 'name="inputs"' in editor and 'name="hints"' in editor, "Separated editor fields missing.")
            csrf = CSRF.search(editor)[1]
            revision = re.search(r'name="revision" value="(\d+)"', editor)[1]
            data = {"csrf": csrf, "revision": revision, "original_id": "area", "definition_id": "area",
                    "title": "Neue Fläche", "kind": "calculator", "status": "draft", "unit": "m²",
                    "formula": "width * height", "hints": "Separater Hinweis",
                    "inputs": json.dumps([
                        {"key": "width", "label": "Breite", "unit": "m", "type": "number", "required": True, "min": 0, "max": 100},
                        {"key": "height", "label": "Höhe", "unit": "m", "type": "number", "required": True, "min": 0, "max": 100}]),
                    "sample": '{"width": 2.5, "height": 4}', "action": "preview-calculator"}
            status, page, _ = client.request("/admin.php?bereich=rechner", data)
            check(status == 200 and "Vorschau: 10" in page and "Separater Hinweis" in page, "Admin sample preview failed.")
            check(client.request("/calculator.php?id=area")[0] == 200, "Preview changed visibility.")
            status, page, _ = client.request("/admin.php", data | {"action": "save-calculator", "csrf": "invalid"})
            check(status == 403, "CMS-17 mutation bypassed CSRF.")
            check(client.request("/admin.php", data | {"action": "save-calculator"})[0] == 303, "Save failed.")
            check(client.request("/calculator.php?id=area")[0] == 404, "Saved draft leaked publicly.")
            status, page, _ = client.request("/admin.php", data | {"action": "save-calculator"})
            check(status == 409 and f'name="revision" value="{revision}"' in page, "Stale editor overwrote newer data.")
            status, editor, _ = client.request("/admin.php?bereich=rechner&definition=area")
            revision = re.search(r'name="revision" value="(\d+)"', editor)[1]
            check(client.request("/admin.php", data | {"revision": revision, "status": "published", "action": "save-calculator"})[0] == 303,
                  "Publication failed.")
            check(client.request("/calculator.php?id=area")[0] == 200, "Publication not reflected.")
            status, editor, _ = client.request("/admin.php?bereich=rechner&definition=area")
            revision = re.search(r'name="revision" value="(\d+)"', editor)[1]
            check(client.request("/admin.php", {"csrf": csrf, "revision": revision, "original_id": "area",
                                               "action": "delete-calculator"})[0] == 303, "Delete failed.")
            check(client.request("/calculator.php?id=area")[0] == 404, "Deleted definition still public.")
    print(f"{backend}: CMS-17 evaluator, persistence, public visibility and authenticated CRUD passed.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mysql"), required=True)
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    run_test(args.backend, args.php)
