#!/usr/bin/env python3
"""Exercise the real approved-Git CLI, exact hashes, interrupted writes and network-free rollback."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tempfile

from starter_behavior import Browser, ROOT, check, cli, fixture_environment, get_csrf, serve

OFFICIAL = "https://github.com/Thomas-Heisig/hybrid-cms.git"
V1_FILES = ["app/calculator.php", "app/format.php"]
V2_FILES = sorted(V1_FILES + ["app/accessibility.php", "app/chronology.php", "app/diff.php", "app/search.php"])
MANIFEST = "core-program-package.json"


def digest(data):
    return hashlib.sha256(data).hexdigest()


def run(php, backend, profile):
    files = V1_FILES if profile == 'v1' else V2_FILES
    system_git = shutil.which("git")
    check(system_git and os.name == "posix", "Expected an isolated POSIX Git/PHP fixture")
    env = fixture_environment(backend)
    env.update(GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null", GIT_TERMINAL_PROMPT="0")

    def git(cwd, *args):
        process = subprocess.run(
            [system_git, "-c", "user.name=Program package fixture",
             "-c", "user.email=package@example.invalid", *args],
            cwd=cwd, env=env, capture_output=True, text=True, timeout=30, check=True,
        )
        return process.stdout.strip()

    with tempfile.TemporaryDirectory(prefix="core-package-") as directory:
        root = Path(directory)
        site, remote, tools = root / "site", root / "remote", root / "tools"
        site.mkdir(mode=0o700)
        tools.mkdir(mode=0o700)
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        (site / "var").mkdir(mode=0o700)
        # Tracked synthetic config is also protected by the tree-diff/dirty-state boundary.
        config = site / "config/local-fixture.json"
        config.write_text('{"local":"synthetic private fixture"}\n')
        git(site, "init", "-q")
        git(site, "add", "app", "bin", "config", "public")
        git(site, "commit", "-qm", "Synthetic approved baseline")
        base = git(site, "rev-parse", "HEAD")
        git(root, "clone", "-q", "--no-local", str(site), str(remote))
        git(remote, "switch", "-qc", "fixture-program-release")
        before = {path:(site / path).read_bytes() for path in files}
        after = {path:before[path] + b"\n// Synthetic approved package fixture.\n" for path in files}
        for path in files:
            (remote / path).write_bytes(after[path])
        manifest = {
            "format":"hybrid-cms-core-package-" + profile, "base":base,
            "files":[{"path":path,"before":digest(before[path]),"after":digest(after[path])} for path in files],
            "backends":["json","sqlite","mysql"], "data_migration":False, "config_change":False,
        }
        (remote / MANIFEST).write_text(json.dumps(manifest), encoding="utf-8")
        git(remote, "add", *files, MANIFEST)
        git(remote, "commit", "-qm", "Synthetic two-file program release")
        target = git(remote, "rev-parse", "HEAD")

        # Only the literal official URL is mapped to a local synthetic repository.
        wrapper = tools / "git"
        wrapper.write_text(
            "#!" + sys.executable + "\n"
            "import os, sys\n"
            "args = sys.argv[1:]\n"
            f"official = {OFFICIAL!r}\n"
            "if any('://' in argument and argument != official for argument in args): sys.exit(71)\n"
            f"args = [{str(remote)!r} if argument == official else argument for argument in args]\n"
            f"os.execv({system_git!r}, [{system_git!r}, '-c', 'protocol.file.allow=always', *args])\n",
            encoding="utf-8",
        )
        wrapper.chmod(0o700)
        runtime = dict(env, PATH=str(tools) + os.pathsep + env["PATH"])

        password = secrets.token_urlsafe(27)
        cli(site, env, php, ["bin/setup.php", "Synthetic package fixture", backend])
        cli(site, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
        config_file = site / "var/update.json"
        settings = {"repository_url":OFFICIAL,"ref_type":"branch","ref_name":"fixture-program-release","approved_commit":target}

        def write_settings(**fields):
            config_file.write_text(json.dumps(dict(settings, **fields)), encoding="utf-8")

        write_settings()
        secret_fixture = site / "var/private-fixture.json"
        secret_fixture.write_text('{"credentials":"synthetic secret, never a program file"}\n')
        private_paths = [config, secret_fixture, site / "var/storage.json"]
        state_file = site / ("var/content.json" if backend == "json" else "var/site.sqlite")
        check(state_file.is_file(), "Actual CMS data file not initialized")
        private_paths.append(state_file)
        saved = {path:path.read_bytes() for path in private_paths}
        modes = {path:(site / path).stat().st_mode for path in files}
        journal = site / "var/core-package-rollback.json"

        def invoke(*args, expected=0, command="program-package.php", custom_env=None):
            p = subprocess.run([php, "bin/" + command, *args], cwd=site, env=custom_env or runtime,
                               capture_output=True, text=True, timeout=60)
            check(p.returncode == expected, f"Unexpected {command} {args[0]} status: {p.returncode}; {p.stdout[-500:]}")
            return json.loads(p.stdout) if command == "program-package.php" else p.stdout

        def verify(expected_bytes):
            for path in files:
                check((site / path).read_bytes() == expected_bytes[path], "Program byte mismatch: " + path)
                check((site / path).stat().st_mode == modes[path], "Program mode changed: " + path)
            for path, data in saved.items():
                check(path.read_bytes() == data, "Protected state changed: " + path.name)

        # Permissions are part of the trust boundary, even if a file's contents are valid.
        state_mode = (site / "var").stat().st_mode & 0o777
        (site / "var").chmod(0o777)
        try:
            invoke("--plan", expected=1)
            check(not journal.exists(), "Foreign-writable state directory permitted a plan")
        finally:
            (site / "var").chmod(state_mode)
        plan = invoke("--plan")
        check(plan["commit"] == target and plan["base"] == base and len(plan["files"]) == len(files), "Wrong release or plan files")
        check(not journal.exists(), "Plan created rollback journal")
        verify(before)
        sessions = root / "sessions"
        sessions.mkdir(mode=0o700)
        route = "admin.php?bereich=updates"
        with serve(site, sessions, runtime, php, "package-preview") as origin:
            guest = Browser(origin)
            login = guest.request(route)
            guest_plan = guest.request(route, {"action":"plan-program-package", "csrf":get_csrf(login)})
            check("Geprüfter Mehrdatei-Update-Plan" not in guest_plan[1], "Guest received program plan")
            owner = Browser(origin)
            owner.sign_in(password)
            page = owner.request(route)
            check(page[0] == 200 and "Mehrdatei-Programmupdate prüfen" in page[1]
                  and "nicht eingerichtet" in page[1], "Missing update readiness")
            denied = owner.request(route, {"action":"plan-program-package", "csrf":"invalid"})
            check(denied[0] == 403, "Package preview lacked CSRF")
            preview = owner.request(route, {"action":"plan-program-package", "csrf":get_csrf(page)})
            check(preview[0] == 200 and "Geprüfter Mehrdatei-Update-Plan" in preview[1],
                  "Verified plan absent: " + preview[1][-500:])
            check("php bin/program-package.php --apply " + plan["fingerprint"] + " --maintenance-confirmed" in preview[1],
                  "Browser and actual maintenance CLI plans differ")
            check(all(digest(before[path]) in preview[1] and digest(after[path]) in preview[1] for path in files),
                  "Preview lacks real file hashes")
            check('name="action" value="apply-core-patch"' not in preview[1], "Package plan offered single-file browser install")
            check(not journal.exists(), "Browser preview produced rollback journal")
            verify(before)

        invoke("--apply", plan["fingerprint"], expected=1)
        invoke("--apply", "0"*64, "--maintenance-confirmed", expected=1)
        # Local config modification blocks the update, not merely being omitted.
        config.write_bytes(saved[config] + b" ")
        invoke("--apply", plan["fingerprint"], "--maintenance-confirmed", expected=1)
        config.write_bytes(saved[config])
        check(not journal.exists(), "Stale plan created journal")
        verify(before)

        applied = invoke("--apply", plan["fingerprint"], "--maintenance-confirmed")
        check(invoke("--status")["package"]["state"] == "patched", "Installed package not recognized")
        check(journal.stat().st_mode & 0o777 == 0o600, "Rollback journal not private")
        check("Mehrdatei-Programmkorrektur aktiv" in invoke("--status", command="update.php"),
              "Single-file status concealed the active package")
        # A hash-consistent but malformed original PHP must not become executable.
        original_journal = journal.read_bytes()
        forged = json.loads(original_journal)
        broken_php = b"<?php function malformed("
        import base64
        forged["files"][0]["old"] = base64.b64encode(broken_php).decode()
        forged["files"][0]["before"] = digest(broken_php)
        journal.write_text(json.dumps(forged))
        invoke("--rollback", applied["id"], "--maintenance-confirmed", expected=1)
        verify(after)
        journal.write_bytes(original_journal)
        journal.chmod(0o644)
        try:
            invoke("--rollback", applied["id"], "--maintenance-confirmed", expected=1)
            verify(after)
        finally:
            journal.chmod(0o600)
        # This optional ownership fixture is enabled solely by the disposable CI workflow.
        if os.environ.get("HYBRID_CMS_TEST_CHECK_OWNER") == "1":
            sudo = shutil.which("sudo")
            check(sudo, "CI ownership test requires its disposable sudo capability")
            for protected in (journal, site / "var/core-patch.lock"):
                subprocess.run([sudo, "-n", "chown", "0:0", "--", str(protected)], check=True, timeout=10)
                try:
                    invoke("--status", expected=1)
                    invoke("--rollback", applied["id"], "--maintenance-confirmed", expected=1)
                    verify(after)
                finally:
                    subprocess.run([sudo, "-n", "chown", f"{os.getuid()}:{os.getgid()}", "--", str(protected)], check=True, timeout=10)
            # Root must be refused before interpreting or writing an update journal.
            elevated = subprocess.run([sudo, "-n", shutil.which(php) or php, "bin/program-package.php", "--status"],
                                      cwd=site, capture_output=True, text=True, timeout=15)
            check(elevated.returncode == 1 and "erhöhten Rechten" in elevated.stdout, "Privileged updater was not refused")
            verify(after)
        verify(after)
        check(git(site, "rev-parse", "HEAD") == base, "Package altered Git HEAD")
        invoke("--apply", plan["fingerprint"], "--maintenance-confirmed", expected=1)
        # Single file updater shares the lock/journal boundary.
        invoke("--plan", expected=1, command="update.php")

        # Unknown concurrent edit: refusal must not restore the unaffected patched file.
        (site / files[0]).write_bytes(after[files[0]] + b"\n// unrelated local modification\n")
        invoke("--rollback", applied["id"], "--maintenance-confirmed", expected=1)
        check((site / files[1]).read_bytes() == after[files[1]], "Rollback partially overwrote known files while conflict existed")
        (site / files[0]).write_bytes(after[files[0]])
        # Recovery does not need the remote or update source configuration.
        config_bytes = config_file.read_bytes()
        config_file.unlink()
        offline_env = dict(env, PATH=env["PATH"])
        invoke("--rollback", applied["id"], "--maintenance-confirmed", custom_env=offline_env)
        verify(before)
        check(not journal.exists() and invoke("--status")["package"] is None, "Rollback journal not completed")
        config_file.write_bytes(config_bytes)

        # Interrupted application: process terminates immediately after the first real rename.
        # Only the test can pass the private constructor's callback; CLI has no injection switch.
        candidate_path = root / "candidate.json"
        descriptor = json.loads((site / "var/storage.json").read_text())
        candidate = {
            "base":base,"target":target,"reference":"refs/heads/fixture-program-release","driver":backend,
            "installation":descriptor["installation"],"files":[
                {**entry,"old":before[entry["path"]].decode(),"new":after[entry["path"]].decode()}
                for entry in manifest["files"]
            ],
        }
        candidate_path.write_text(json.dumps(candidate), encoding="utf-8")
        crash = subprocess.run([php, "-r", r"""
require 'app/atomic-program-package.php';
$data = json_decode(file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
$package = new \HybridCms\Update\AtomicProgramPackage(getcwd(), getcwd().'/var',
    static function (int $index): void { if ($index === 0) { exit(77); } });
$plan = $package->plan(static fn(): array => $data);
$package->apply(static fn(): array => $data, $plan['fingerprint']);
""", str(candidate_path)], cwd=site, env=env, capture_output=True, timeout=60)
        check(crash.returncode == 77, "Interruption fixture did not terminate after write")
        status = invoke("--status")["package"]
        check(status["state"] == "unterbrochen" and
              set(status["files"].values()) == {"patched","original"}, "Interrupted state not detected")
        check((site / files[0]).read_bytes() == after[files[0]] and
              (site / files[1]).read_bytes() == before[files[1]], "Crash fixture did not leave actual mixed program bytes")
        invoke("--rollback", status["id"], "--maintenance-confirmed", custom_env=offline_env)
        verify(before)

        # Exceptions after a real replacement trigger automatic rollback without waiting for an operator.
        failure = subprocess.run([php, "-r", r"""
require 'app/atomic-program-package.php';
$data = json_decode(file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
$package = new \HybridCms\Update\AtomicProgramPackage(getcwd(), getcwd().'/var',
    static function (int $index): void { if ($index === 0) { throw new RuntimeException('fixture failure'); } });
$plan = $package->plan(static fn(): array => $data);
try { $package->apply(static fn(): array => $data, $plan['fingerprint']); } catch (RuntimeException) { exit(78); }
""", str(candidate_path)], cwd=site, env=env, capture_output=True, timeout=60)
        check(failure.returncode == 78 and not journal.exists(), "Automatic rollback after failed write did not finish")
        verify(before)

        # A movable ref cannot silently replace the approved commit.
        (remote / files[0]).write_bytes(after[files[0]] + b"\n// Changed branch.\n")
        git(remote, "add", files[0])
        git(remote, "commit", "-qm", "Changed target")
        invoke("--apply", plan["fingerprint"], "--maintenance-confirmed", expected=1)
        verify(before)

        # A valid-looking manifest cannot grant access to unexpected config/media/private files.
        git(remote, "reset", "--hard", target)
        attacks = ["config", "traversal", "symlink", "hash"]
        if profile == "v2":
            attacks += ["v1-downgrade", "aggregate", "new-file", "auth"]
        for attack in attacks:
            git(remote, "reset", "--hard", target)
            if attack == "config":
                (remote / "config/local-fixture.json").write_text('{"changed":true}\n')
                git(remote, "add", "config/local-fixture.json")
            elif attack == "traversal":
                bad = dict(manifest, files=[manifest["files"][0], dict(manifest["files"][1], path="../var/storage.json")])
                (remote / MANIFEST).write_text(json.dumps(bad))
                git(remote, "add", MANIFEST)
            elif attack == "symlink":
                (remote / files[0]).unlink()
                (remote / files[0]).symlink_to("/tmp/nonexistent-package-fixture")
                git(remote, "add", files[0])
            elif attack == "v1-downgrade":
                bad = dict(manifest, format="hybrid-cms-core-package-v1")
                (remote / MANIFEST).write_text(json.dumps(bad))
                git(remote, "add", MANIFEST)
            elif attack == "aggregate":
                large = {path:before[path] + b"\n/*" + b"x"*445000 + b"*/\n" for path in files}
                for path, data in large.items():
                    (remote / path).write_bytes(data)
                bad = dict(manifest, files=[{"path":path,"before":digest(before[path]),"after":digest(large[path])} for path in files])
                (remote / MANIFEST).write_text(json.dumps(bad))
                git(remote, "add", *files, MANIFEST)
            elif attack == "new-file":
                (remote / "app/not-in-baseline.php").write_text("<?php // synthetic")
                git(remote, "add", "app/not-in-baseline.php")
            elif attack == "auth":
                bootstrap = "app/bootstrap.php"
                previous = (remote / bootstrap).read_bytes()
                replacement = previous + b"\n// Forbidden auth/bootstrap change."
                (remote / bootstrap).write_bytes(replacement)
                bad = dict(manifest, files=manifest["files"] + [{"path":bootstrap,"before":digest(previous),"after":digest(replacement)}])
                (remote / MANIFEST).write_text(json.dumps(bad))
                git(remote, "add", bootstrap, MANIFEST)
            else:
                bad = dict(manifest, files=[manifest["files"][0], dict(manifest["files"][1], after="f"*64)])
                (remote / MANIFEST).write_text(json.dumps(bad))
                git(remote, "add", MANIFEST)
            git(remote, "commit", "-qm", "Rejected fixture " + attack)
            write_settings(approved_commit=git(remote, "rev-parse", "HEAD"))
            rejection = invoke("--plan", expected=1)
            if attack == "aggregate":
                check("Gesamtgröße" in rejection["error"], "Aggregate size was not the actual rejection")
            verify(before)
            check(not journal.exists(), "Rejected package wrote rollback journal")
        if profile == "v2":
            # Broad package allowlist cannot leak into single-file browser updater.
            git(remote, "reset", "--hard", base)
            extra_path = "app/accessibility.php"
            (remote / extra_path).write_bytes(after[extra_path])
            (remote / "core-update.json").write_text(json.dumps({
                "format":"hybrid-cms-core-file-v1","base":base,"path":extra_path,
                "backends":[backend],"data_migration":False,"config_change":False,
            }))
            git(remote, "add", extra_path, "core-update.json")
            git(remote, "commit", "-qm", "Rejected single-file scope expansion")
            write_settings(approved_commit=git(remote, "rev-parse", "HEAD"))
            invoke("--plan", expected=1, command="update.php")
            verify(before)
        print("PASS Q04/Q05: exact multi-file Git program package, maintenance gate, durable interruption recovery and protected data", backend, profile)


if __name__ == "__main__":
    import argparse
    parser = argparse.ArgumentParser()
    parser.add_argument("--backend", choices=("json","sqlite"), default="json")
    parser.add_argument("--php", default="php")
    parser.add_argument("--profile", choices=("v1","v2"), default="v1")
    args = parser.parse_args()
    run(args.php, args.backend, args.profile)
