#!/usr/bin/env python3
"""Two isolated file-backed installations and an authenticated portfolio, over HTTP."""
import argparse
import json
from pathlib import Path
import secrets
import shutil
import tempfile

from starter_behavior import (
    Browser, ROOT, check, cli, fixture_environment, save_form, serve,
)


def entry(id_, host, name, brand, market, locale, theme):
    return {
        "id": id_,
        "base_url": f"https://{host}/",
        "canonical_host": host,
        "expected_title": name,
        "detail_pages": ["index.php?seite=synthetic-article"],
        "portfolio": {
            "name": name, "brand": brand, "market": market, "locale": locale, "theme": theme,
        },
    }


def setup(root, backend, name, password):
    for directory in ("app", "bin", "config", "public"):
        shutil.copytree(ROOT / directory, root / directory)
    (root / "var").mkdir()
    sessions = root / "sessions"
    sessions.mkdir()
    env = fixture_environment(backend)
    cli(root, env, "php", ["bin/setup.php", name, backend])
    cli(root, env, "php", ["bin/set-password.php"], f"{password}\n{password}\n")
    return sessions, env


def configure(root, sites):
    (root / "config" / "sites.json").write_text(
        json.dumps({"version": 1, "sites": sites}, ensure_ascii=False), encoding="utf-8"
    )


def exercise(root, backend):
    a, b = root / "site-a", root / "site-b"
    pass_a, pass_b = secrets.token_urlsafe(27), secrets.token_urlsafe(27)
    sa, ea = setup(a, backend, "Test-Installation A", pass_a)
    sb, eb = setup(b, backend, "Test-Installation B", pass_b)
    site_a = entry("site-a", "www.alpha.example.test", "Alpha Werkstatt", "Alpha", "DE", "de-DE", "Werkstatt")
    site_b = entry("site-b", "www.beta.example.test", "Beta Redaktion", "Beta", "NL", "nl-NL", "Redaktion")
    site_a["expected_release"] = "synthetic-release-a"
    site_a["detail_pages"] = [{"path": "index.php?seite=synthetic-article", "expected_title": "Synthetic article"}]
    configure(a, [site_b, site_a])

    with serve(a, sa, ea, "php", "portfolio-a") as base_a, serve(b, sb, eb, "php", "portfolio-b") as base_b:
        reader = Browser(base_a)
        status, page, _ = reader.request("site-portfolio.php")
        check(status == 403 and "Alpha Werkstatt" not in page, "Unauthenticated portfolio disclosure")

        owner = Browser(base_a)
        owner.sign_in(pass_a)
        status, page, headers = owner.request("site-portfolio.php")
        check(status == 200, f"Portfolio unavailable (HTTP {status})")
        check(headers.get("Cache-Control") == "no-store", "Portfolio cache policy is not no-store")
        check("Alpha Werkstatt" in page and "Beta Redaktion" in page, "Portfolio is not multi-site")
        check('href="https://www.alpha.example.test/admin.php"' in page and
              'href="https://www.beta.example.test/admin.php"' in page, "Wrong per-site editors")
        check('href="verify-sites.php"' in page and "Theme (Soll)" in page, "Operating links or theme metadata missing")
        status, filtered, _ = owner.request("site-portfolio.php?brand=Beta&market=NL&locale=nl-NL")
        check(status == 200 and "Beta Redaktion" in filtered and "Alpha Werkstatt" not in filtered, "Wrong site filter")
        status, searched, _ = owner.request("site-portfolio.php?q=ALPHA.EXAMPLE.TEST&market=DE")
        check(status == 200 and "Alpha Werkstatt" in searched and "Beta Redaktion" not in searched
              and "synthetic-release-a" in searched and "1 von 2 Websites" in searched,
              "Hostname search, market filter or release metadata incorrect")
        status, empty, _ = owner.request("site-portfolio.php?q=Alpha&market=NL")
        check(status == 200 and "Keine passenden Websites" in empty, "Empty query combination lost feedback")
        check(owner.request("site-portfolio.php?q%5B%5D=anything")[0] == 200, "Malformed search broke portfolio")
        check(owner.request("site-portfolio.php", {"site": "site-b"})[0] == 405, "Write request accepted")

        guest_b = Browser(base_b)
        guest_b.sign_in(pass_a, expected=200)
        guest_b.sign_in(pass_b)
        owner.request("admin.php", save_form(owner.editor(), title="ISOLATED_A_DRAFT", slug="a-draft"))
        check("ISOLATED_A_DRAFT" in owner.request("admin.php?bereich=inhalte")[1], "Did not save fixture draft")
        check("ISOLATED_A_DRAFT" not in guest_b.request("admin.php?bereich=inhalte")[1], "Cross-installation draft leak")
        check(guest_b.request("index.php?seite=a-draft")[0] == 404, "Foreign draft appeared publicly")
        check(guest_b.request("site-portfolio.php")[0] == 200
              and "Alpha Werkstatt" not in guest_b.request("site-portfolio.php")[1],
              "Portfolio configuration crossed installation boundary")

        duplicate = {**site_b, "canonical_host": site_a["canonical_host"]}
        configure(a, [site_a, duplicate])
        status, page, _ = owner.request("site-portfolio.php")
        check(status == 503 and "Beta Redaktion" not in page, "Ambiguous host mapping leaked an editor link")
        invalid = {**site_a, "portfolio": {**site_a["portfolio"], "editor_url": "https://other.example.test/"}}
        configure(a, [invalid])
        status, page, _ = owner.request("site-portfolio.php")
        check(status == 503 and "other.example.test" not in page, "Unexpected target link accepted")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--backend", choices=["json", "sqlite"], required=True)
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="cms-portfolio-") as directory:
        exercise(Path(directory), args.backend)
    print("Portfolio, links, filtering and two separate editorial installations verified.")
