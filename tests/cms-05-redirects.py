#!/usr/bin/env python3
"""CMS-05 redirect HTTP regression for JSON and SQLite fixtures."""

import argparse
from pathlib import Path
import secrets
import shutil
import tempfile

from starter_behavior import Browser, check, cli, fixture_environment, serve


ROOT = Path(__file__).resolve().parents[1]
PHP_DEFAULT = "php"


def save_fields(editor, **updates):
    fields = {
        "title": "CMS05 Publish",
        "slug": "cms05-public",
        "excerpt": "CMS05 summary",
        "body": "CMS05 public body",
        "type": "post",
        "status": "published",
        "body_format": "plain",
    }
    fields.update(editor)
    fields.update(updates)
    return fields


def exercise(root, sessions, env, php, backend):
    driver = "mysql" if backend == "mariadb" else backend
    cli(root, env, php, ["bin/setup.php", "CMS05 synthetic", driver])
    password = secrets.token_urlsafe(27)
    cli(root, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")

    with serve(root, sessions, env, php, "cms05") as base:
        guest = Browser(base)
        writer = Browser(base)
        writer.sign_in(password)

        created = writer.request("admin.php", save_fields(writer.editor()))
        check(created[0] == 303, "CMS-05 fixture content was not created")
        location = created[2].get("Location", "")
        published = writer.editor(location)

        redirect_form = writer.request("admin.php")
        created_redirect = writer.request("admin.php", {
            "action": "save-redirect",
            "csrf": redirect_form[1].split('name="csrf" value="', 1)[1].split('"', 1)[0],
            "redirect_id": "0",
            "redirect_old_path": "/cms05-alt",
            "redirect_new_path": "/cms05-public",
            "redirect_source": "manual",
        })
        check(created_redirect[0] == 303, "Manual redirect could not be created")
        old = guest.request("index.php?seite=cms05-alt")
        check(old[0] == 301 and old[2].get("Location") == "index.php?seite=cms05-public",
              "Published redirect did not return the expected 301")

        self_form = writer.request("admin.php")
        csrf = self_form[1].split('name="csrf" value="', 1)[1].split('"', 1)[0]
        writer.request("admin.php", {
            "action": "save-redirect", "csrf": csrf, "redirect_id": "0",
            "redirect_old_path": "/cms05-loop", "redirect_new_path": "/cms05-loop",
            "redirect_source": "manual",
        })
        loop = guest.request("index.php?seite=cms05-loop")
        check(loop[0] == 404, "Self redirect was not blocked")

        private_form = save_fields(published, slug="cms05-private", status="draft",
                                   title="CMS05 Private", body="PRIVATE_CMS05_MARKER")
        writer.request(location, private_form)
        private_redirect = writer.request("admin.php", {
            "action": "save-redirect", "csrf": csrf, "redirect_id": "0",
            "redirect_old_path": "/cms05-private-alt", "redirect_new_path": "/cms05-private",
            "redirect_source": "manual",
        })
        check(private_redirect[0] == 303, "Private redirect fixture could not be stored")
        private = guest.request("index.php?seite=cms05-private-alt")
        check(private[0] == 404 and "PRIVATE_CMS05_MARKER" not in private[1],
              "Private redirect exposed content")

        # A->B->C must stop instead of resolving C.
        for old_path, new_path in (("/cms05-a", "/cms05-b"), ("/cms05-b", "/cms05-public")):
            writer.request("admin.php", {
                "action": "save-redirect", "csrf": csrf, "redirect_id": "0",
                "redirect_old_path": old_path, "redirect_new_path": new_path,
                "redirect_source": "manual",
            })
        chain = guest.request("index.php?seite=cms05-a")
        check(chain[0] == 404, "Redirect chain was not blocked")

        import_form = writer.request("admin.php")
        import_csrf = import_form[1].split('name="csrf" value="', 1)[1].split('"', 1)[0]
        imported = writer.request("admin.php", {
            "action": "import-redirects", "csrf": import_csrf,
            "redirect_csv": "old_path,new_path\n/cms05-import,/cms05-public\n/cms05-import,/cms05-public",
        })
        check(imported[0] == 200 and "Duplikate:" in imported[1],
              "CSV import did not report duplicates")

        slug_editor = writer.editor()
        slug_created = writer.request("admin.php", save_fields(
            slug_editor, slug="cms05-slug-old", title="CMS05 Slug"
        ))
        check(slug_created[0] == 303, "Slug change fixture content could not be created")
        slug_location = slug_created[2].get("Location", "")
        slug_published = writer.editor(slug_location)
        slug_changed = writer.request(slug_location, save_fields(
            slug_published, slug="cms05-slug-new", title="CMS05 Slug"
        ))
        check(slug_changed[0] == 303, "Slug change could not be saved")
        slug_redirect = guest.request("index.php?seite=cms05-slug-old")
        check(slug_redirect[0] == 301
              and slug_redirect[2].get("Location") == "index.php?seite=cms05-slug-new",
              "Slug change did not create a working 301")

    print(f"PASS {backend}: CMS-05 301, private target, loop, chain and CSV duplicate behavior")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite"), required=True)
    parser.add_argument("--php", default=PHP_DEFAULT)
    options = parser.parse_args()
    env = fixture_environment(options.backend)
    with tempfile.TemporaryDirectory(prefix="hybrid-cms-cms05-") as directory:
        sandbox = Path(directory)
        root, sessions = sandbox / "starter", sandbox / "sessions"
        root.mkdir(mode=0o700)
        sessions.mkdir(mode=0o700)
        for part in ("app", "bin", "public"):
            shutil.copytree(ROOT / part, root / part)
        (root / "var").mkdir(mode=0o700)
        exercise(root, sessions, env, options.php, options.backend)


if __name__ == "__main__":
    main()
