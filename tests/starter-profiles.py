#!/usr/bin/env python3
"""Exercise all profile choices through the CLI and the local PHP editor."""
import argparse
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

from starter_behavior import Browser, ROOT, check, cli, fixture_environment, serve

PROFILES = {
    "praxis": ("praxis", "sprechzeiten", "hinweise"),
    "handwerk": ("betrieb", "materialien", "referenzen"),
    "portfolio": ("profil", "projekt-entwurf", "bibliothek"),
    "themenprojekt": ("ueberblick", "methodik", "datenstand"),
    "regionalarchiv": ("regionalgeschichte", "sagen-und-legenden", "bildarchiv"),
}


def private_state(root):
    return {f.name: f.read_bytes() for f in (root / "var").iterdir()
            if f.is_file() and not f.name.endswith(".lock")}


def test(backend):
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="hybrid-cms-profiles-") as work:
        work = Path(work)
        for key, required in PROFILES.items():
            root, sessions = work / key / "installation", work / key / "sessions"
            root.mkdir(parents=True, mode=0o700)
            sessions.mkdir(mode=0o700)
            for part in ("app", "bin", "public", "config"):
                shutil.copytree(ROOT / part, root / part)
            (root / "var").mkdir(mode=0o700)
            try:
                listed = cli(root, env, "php", ["bin/setup-profile.php", "--list"])
                check(set(line.split("\t")[0] for line in listed.splitlines()) == set(PROFILES),
                      "Profile catalog did not list all five choices")
                plan = cli(root, env, "php", ["bin/setup-profile.php", "--plan", key])
                drafts = json.loads(plan)["drafts"]
                slugs = {x["slug"] for x in drafts}
                check(set(required) <= slugs and not private_state(root), "Planning is not read-only")
                cli(root, env, "php", ["bin/setup-profile.php", "--create", "kein-typ", "Test", backend], success=False)
                check(not private_state(root), "An invalid choice changed the target")
                cli(root, env, "php", ["bin/setup-profile.php", "--create", key, "Neutrale Profilprobe", backend])
                original = private_state(root)
                cli(root, env, "php", ["bin/setup-profile.php", "--create", key, "Ersatz", backend], success=False)
                check(original == private_state(root), "Repeated setup overwrote an existing site")
                password = "local-profile-fixture-password"
                cli(root, env, "php", ["bin/set-password.php"], f"{password}\n{password}\n")
                with serve(root, sessions, env, "php", key) as url:
                    visitor, editor = Browser(url), Browser(url)
                    status, home, _ = visitor.request("index.php")
                    check(status == 200 and all(item["title"] not in home for item in drafts),
                          "Fresh profile leaked drafts on the public homepage")
                    for slug in slugs:
                        check(visitor.request(f"index.php?seite={slug}")[0] == 404,
                              "Fresh profile exposed a draft at its detail URL")
                    editor.sign_in(password)
                    status, workspace, _ = editor.request("admin.php?bereich=inhalte")
                    check(status == 200 and all(item["title"] in workspace for item in drafts),
                          "Fresh profile did not present its drafts in the editor")
            except Exception as error:
                raise AssertionError(f"Profile {key} with {backend}: {error}") from error
        print(f"PASS {backend}: five readable installation choices, real editor drafts, no publication or overwrite")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite"), required=True)
    test(parser.parse_args().backend)
