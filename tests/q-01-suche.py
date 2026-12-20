#!/usr/bin/env python3
"""Exercise search against an isolated CMS installation and its HTTP routes."""
import argparse
from pathlib import Path
import runpy
import shutil
import tempfile

ROOT = Path(__file__).resolve().parents[1]
helpers = runpy.run_path(str(ROOT / "tests" / "content-relations.py"))
run, fixture_env, serve = helpers["run"], helpers["fixture_env"], helpers["serve"]
Client, check = helpers["Client"], helpers["check"]


def run_test(backend, php):
    env = fixture_env(backend) | {"HYBRID_CMS_SEARCH_FIXTURE": "1"}
    with tempfile.TemporaryDirectory(prefix=f"cms-search-{backend}-") as directory:
        home = Path(directory)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, home / folder)
        (home / "var").mkdir(mode=0o700)
        (home / "tests").mkdir()
        shutil.copyfile(ROOT / "tests" / "q-01-suche.php", home / "tests" / "q-01-suche.php")
        run(php, home, "bin/setup.php", "Search fixture", backend, env=env)
        run(php, home, "tests/q-01-suche.php", "seed", env=env)
        run(php, home, "tests/q-01-suche.php", "check", env=env)
        with serve(php, home, env) as host:
            client = Client(host)
            status, page, _ = client.request("/structured.php?type=chapter&topic=natur")
            check(status == 200 and "<h1>Bibliothek</h1>" in page and "Ökologie" in page
                  and "kapitel-technik" not in page, "Public library topic filter failed.")
            status, page, _ = client.request("/structured.php?slug=kapitel-natur")
            check(status == 200 and 'href="#abschnitt-2"' in page and 'id="abschnitt-2"' in page
                  and "Blattbestimmung" in page and "10 Minuten" in page,
                  "Published learning chapter or its anchor is missing.")
            status, page, _ = client.request("/suche")
            check(status == 200 and "mindestens zwei Zeichen" in page and "Natur (1)" in page
                  and 'href="structured.php?type=chapter">Bibliothek</a>' in page,
                  "Initial search form or public topic facets missing.")
            status, page, _ = client.request("/suche?q=BAEUME&topic=natur")
            check(status == 200 and "Ökologie" in page and "Natur (1)" in page
                  and 'href="structured.php?slug=kapitel-natur"' in page
                  and 'href="structured.php?slug=kapitel-technik"' not in page
                  and "GEHEIM" not in page, "Combined HTTP search leaked or omitted content.")
            status, page, _ = client.request("/suche?topic=natur")
            check(status == 200 and "Ökologie" in page and "GEHEIM" not in page,
                  "Topic-only search failed.")
            status, page, _ = client.request("/suche.php?q=unauffindbar&topic=natur")
            check(status == 200 and "Keine Treffer" in page and "Natur (0)" in page,
                  "Empty result or selected zero-count facet missing.")
            status, page, _ = client.request("/suche?q%5B%5D=privat")
            check(status == 400 and "gültige Suchparameter" in page,
                  "Malformed search parameter was not rejected.")
            status, page, _ = client.request("/suche?q=%3Cscript%3E")
            check(status == 200 and "<script>" not in page and "&lt;script&gt;" in page,
                  "Search input must be escaped.")
            run(php, home, "tests/q-01-suche.php", "draft", env=env)
            status, page, _ = client.request("/suche?q=baeume&topic=natur")
            check(status == 200 and "Ökologie" in page and "NEUER GEHEIMER" not in page,
                  "Unpublished working revision leaked into search.")
            status, page, _ = client.request("/structured.php?slug=kapitel-natur")
            check(status == 200 and "Blattbestimmung" in page and "NEUER GEHEIMER" not in page,
                  "Unpublished working revision leaked into the public chapter.")
            run(php, home, "tests/q-01-suche.php", "withdraw", env=env)
            status, page, _ = client.request("/suche?q=baeume&topic=natur")
            check(status == 200 and "Keine Treffer" in page and "Ökologie" not in page
                  and "Natur (0)" in page, "Withdrawn item remained in HTTP search.")
            status, page, _ = client.request("/structured.php?slug=kapitel-natur")
            check(status == 404 and "Blattbestimmung" not in page,
                  "Withdrawn chapter remained publicly accessible.")
    print(f"{backend}: search, facets and public visibility passed.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mysql"), required=True)
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    run_test(args.backend, args.php)
