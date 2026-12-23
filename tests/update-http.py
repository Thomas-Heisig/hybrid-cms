#!/usr/bin/env python3
"""Exercise the actual neutral CMS editor update actions with an isolated Git fixture."""
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import sys
import tempfile

from starter_behavior import Browser, ROOT, check, cli, fixture_environment, get_csrf, serve

OFFICIAL = "https://github.com/Thomas-Heisig/hybrid-cms.git"
PATCH_FILE = "app/format.php"
ROUTE = "admin.php?bereich=updates"


def main():
    php = shutil.which("php")
    git = shutil.which("git")
    check(php and git and os.name == "posix", "Expected CLI PHP/Git on POSIX")
    env = fixture_environment("json")
    env.update(GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null", GIT_TERMINAL_PROMPT="0",
               CMS_PUBLIC_BASE_URL="https://release-check.example.test/")

    def git_run(cwd, *args):
        process = subprocess.run(
            [git, "-c", "user.name=Update fixture", "-c", "user.email=fixture@example.invalid", *args],
            cwd=cwd, env=env, capture_output=True, text=True, timeout=30, check=True,
        )
        return process.stdout.strip()

    with tempfile.TemporaryDirectory(prefix="core-patch-http-") as directory:
        base = Path(directory)
        site, remote, tools, sessions = [base / name for name in ("site", "remote", "tools", "sessions")]
        for item in (site, tools, sessions):
            item.mkdir(mode=0o700)
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        git_run(site, "init", "-q")
        git_run(site, "add", "app", "bin", "config", "public")
        git_run(site, "commit", "-qm", "Synthetic approved baseline")
        baseline = git_run(site, "rev-parse", "HEAD")
        git_run(base, "clone", "-q", "--no-local", str(site), str(remote))
        git_run(remote, "switch", "-qc", "fixture-release")
        source = (remote / PATCH_FILE).read_bytes()
        # This intentionally broken synthetic candidate changes just one test marker.
        # It demonstrates an HTTP acceptance failure that requires exact rollback;
        # it is not published to or downloaded from a production repository.
        signature = b"function renderBody(string $text, string $format='plain'): string\n{"
        check(source.count(signature) == 1, "Fixture must locate the actual body renderer")
        candidate = source.replace(signature, signature +
            b"\n    if ($text === 'Q04 public acceptance marker') { return '<p>Q04 synthetic release error</p>'; }", 1)
        (remote / PATCH_FILE).write_bytes(candidate)
        (remote / "core-update.json").write_text(json.dumps({
            "format": "hybrid-cms-core-file-v1", "base": baseline, "path": PATCH_FILE,
            "backends": ["json"], "data_migration": False, "config_change": False,
        }), encoding="utf-8")
        git_run(remote, "add", PATCH_FILE, "core-update.json")
        git_run(remote, "commit", "-qm", "Synthetic approved patch")
        target = git_run(remote, "rev-parse", "HEAD")

        # The production runtime receives no test hooks. Only this process-local
        # executable maps the exact fixed URL to a synthetic local Git repo.
        wrapper = tools / "git"
        wrapper.write_text(
            "#!" + sys.executable + "\n"
            "import os, sys\n"
            "args = sys.argv[1:]\n"
            f"official = {OFFICIAL!r}\n"
            "if any('://' in argument and argument != official for argument in args):\n"
            "    sys.exit(71)\n"
            f"args = [{str(remote)!r} if argument == official else argument for argument in args]\n"
            f"os.execv({git!r}, [{git!r}, '-c', 'protocol.file.allow=always', *args])\n",
            encoding="utf-8",
        )
        wrapper.chmod(0o700)

        password = secrets.token_urlsafe(27)
        (site / "var").mkdir(mode=0o700)
        cli(site, env, php, ["bin/setup.php", "Synthetic update site", "json"])
        cli(site, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
        cli(site, env, php, ["-r", "require 'app/starter.php'; starterStorage()->save(0,1,["
            "'slug'=>'release-marker','title'=>'Release fixture','excerpt'=>'Public verification',"
            "'body'=>'Q04 public acceptance marker','body_format'=>'plain','type'=>'page','status'=>'published']);"])
        update_config = site / "var/update.json"
        update_config.write_text(json.dumps({
            "repository_url": OFFICIAL, "ref_type": "branch",
            "ref_name": "fixture-release", "approved_commit": target,
        }), encoding="utf-8")
        protected_files = [p for p in (site / 'var').rglob('*') if p.is_file()] + [p for p in (site / 'config').rglob('*') if p.is_file()]

        update_env = dict(env, PATH=str(tools) + os.pathsep + env["PATH"])
        cli_plan = json.loads(cli(site, update_env, php, ["bin/update.php", "--plan"]))
        check(cli_plan["before"] == hashlib.sha256(source).hexdigest()
              and cli_plan["after"] == hashlib.sha256(candidate).hexdigest()
              and (site / PATCH_FILE).read_bytes() == source, "CLI plan did not verify candidate")
        with serve(site, sessions, update_env, php, "update") as origin:
            guest = Browser(origin)
            detail = "index.php?seite=release-marker"
            canonical = 'rel="canonical" href="https://release-check.example.test/index.php?seite=release-marker"'
            expected = '<div class="article-body"><p>Q04 public acceptance marker</p></div>'
            first = guest.request(detail)
            check(first[0] == 200 and expected in first[1] and canonical in first[1],
                  "Before release the fixture must meet its content and canonical checks")
            login = guest.request(ROUTE)
            check(login[0] == 200 and 'name="password"' in login[1], "Guest login form absent")
            guest.request(ROUTE, {"action": "apply-core-patch", "csrf": get_csrf(login)})
            check((site / PATCH_FILE).read_bytes() == source, "Guest mutated code")

            editor = Browser(origin)
            editor.sign_in(password)
            page = editor.request(ROUTE)
            check(page[0] == 200 and 'value="plan-core-patch"' in page[1]
                  and 'value="apply-core-patch"' not in page[1], "Plan must precede apply")
            denied = editor.request(ROUTE, {"action": "apply-core-patch", "csrf": "invalid"})
            check(denied[0] == 403 and (site / PATCH_FILE).read_bytes() == source, "Missing CSRF guard")
            protected = {file: file.read_bytes() for file in protected_files}
            unplanned = editor.request(ROUTE, {"action": "apply-core-patch", "csrf": get_csrf(page)})
            check(unplanned[0] == 422 and (site / PATCH_FILE).read_bytes() == source, "Blind apply was not refused")
            planned = editor.request(ROUTE, {"action": "plan-core-patch", "csrf": get_csrf(page)})
            fingerprint = re.search(r'name="plan_fingerprint" value="([a-f0-9]{64})"', planned[1])
            check(planned[0] == 200 and fingerprint and fingerprint.group(1) == cli_plan['fingerprint']
                  and "Geprüfter Update-Plan" in planned[1]
                  and hashlib.sha256(source).hexdigest() in planned[1]
                  and hashlib.sha256(candidate).hexdigest() in planned[1]
                  and not (site / "var/core-patch-rollback.json").exists()
                  and (site / PATCH_FILE).read_bytes() == source, "Verified plan not read-only")
            stale = editor.request(ROUTE, {"action": "apply-core-patch", "csrf": get_csrf(planned),
                                           "plan_fingerprint": "0"*64})
            check(stale[0] == 422 and (site / PATCH_FILE).read_bytes() == source, "Stale plan mutated the source")
            result = editor.request(ROUTE, {"action": "apply-core-patch", "csrf": get_csrf(planned),
                                            "plan_fingerprint": fingerprint.group(1)})
            check(result[0] == 200 and "Programmkorrektur aktiv:" in result[1]
                  and target in result[1] and (site / PATCH_FILE).read_bytes() == candidate,
                  "Authenticated confirmed plan did not install the verified fixture")
            after_patch = guest.request(detail)
            check(after_patch[0] == 200 and canonical in after_patch[1]
                  and expected not in after_patch[1] and "Q04 synthetic release error" in after_patch[1],
                  "The deliberately broken fixture must fail the expected content acceptance check")
            backup_id = re.search(r'name="backup_id" value="([a-f0-9]{32})"', result[1])
            check(backup_id is not None, "Rollback identifier missing")
            restored = editor.request(ROUTE, {
                "action": "rollback-core-patch", "csrf": get_csrf(result), "backup_id": backup_id.group(1),
            })
            check(restored[0] == 200 and "Vorherige Programmdatei wiederhergestellt." in restored[1]
                  and (site / PATCH_FILE).read_bytes() == source, "Authenticated rollback did not restore exact bytes")
            check(all(file.read_bytes() == data for file, data in protected.items()), "Protected settings changed")
            check((site / "var/core-patch-rollback.json").stat().st_mode & 0o777 == 0o600,
                  "Rollback bytes escaped private file permissions")
            check(editor.request("index.php")[0] == 200, "Public entry point unavailable after rollback")
            after_rollback = guest.request(detail)
            check(after_rollback[0] == 200 and canonical in after_rollback[1] and expected in after_rollback[1]
                  and "Q04 synthetic release error" not in after_rollback[1],
                  "Rollback must restore expected content and canonical metadata")
    print("PASS authenticated planned core update and rollback via the real editor")


if __name__ == "__main__":
    main()
