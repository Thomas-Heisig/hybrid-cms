#!/usr/bin/env python3
"""Strict split distribution boundary and adapter policy regression tests."""
import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]

def module(name, file):
    spec = importlib.util.spec_from_file_location(name, ROOT / "tools" / file)
    obj = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(obj)
    return obj

guard = module("guard", "check-split-distribution.py")
builder = module("builder", "build-split-distribution.py")
packager = module("packager", "build-project-program-package.py")
verifier = module("verifier", "verify-split-release.py")

def git(root, *args):
    return subprocess.check_output(["git", "-C", str(root), *args])

def put(root, path, text):
    file = root / path
    file.parent.mkdir(parents=True, exist_ok=True)
    file.write_text(text, encoding="utf-8")

def commit(root):
    git(root, "add", ".")
    git(root, "-c", "user.name=Fixture", "-c", "user.email=fixture@example.test", "commit", "-m", "fixture")
    return git(root, "rev-parse", "HEAD").decode().strip()

with tempfile.TemporaryDirectory() as work:
    home = Path(work)
    upstream, project = home / "upstream", home / "project"
    for repo in (upstream, project):
        repo.mkdir()
        git(repo, "init")
    # Minimal program set required by the builder; no real user data.
    required = ("core/app/split-runtime.php", "core/bin/initialize-split-databases.php",
                "core/database/schema/content-v5.sql", "public/index.php", "public/admin.php", "public/.htaccess")
    for path in required:
        put(upstream, "split-distribution/" + path if path.startswith("public/") else path, path)
        put(project, path, path)
    # The reviewed, neutral SVG filter is the only additional program SVG path.
    filter_path = "public/assets/atlas-cover-drawing.svg"
    filter_data = '<svg xmlns="http://www.w3.org/2000/svg"><defs><filter id="drawing"/></defs></svg>'
    put(upstream, "split-distribution/" + filter_path, filter_data)
    put(project, filter_path, filter_data)
    assert builder.destination("split-distribution/" + filter_path, False) == filter_path
    try:
        builder.destination("split-distribution/public/assets/arbitrary.svg", False)
        raise AssertionError("Arbitrary SVG was admitted into program distribution")
    except ValueError:
        pass
    put(upstream, "private/content-snapshot/manifest.json", "PRIVATE_SNAPSHOT_FIXTURE")
    put(upstream, "private/state/content.sqlite", "PRIVATE_FIXTURE")
    put(upstream, "content-data/site-config/site.json", "PRIVATE_CONTENT_FIXTURE")
    put(upstream, "private/config/secret.json", "PRIVATE_SECRET_FIXTURE")
    source = commit(upstream)
    art = "public/assets/site-photo.jpg"
    retired = "public/assets/site/old.js"
    put(project, art, "synthetic photo")
    put(project, retired, "retired")
    project_head = commit(project)
    a = guard.manifest(upstream, source, "split-distribution/")
    b = guard.manifest(project, project_head)
    assert guard.compare(a, b, {})
    allowed = {"schema": 1, "adapters": [
        {"path": art, "kind": "site-artwork", "reason": "Synthetic site fixture"},
        {"path": retired, "kind": "retired-site-code", "reason": "Inactive legacy fixture",
         "blob": b[retired].split(":")[1]},
    ]}
    put(project, guard.ADAPTER_FILE, json.dumps(allowed))
    project_head = commit(project)
    ex = guard.adapters(project, project_head)
    assert not guard.compare(a, guard.manifest(project, project_head), ex)
    assert guard.compare(a, dict(b, **{retired: "100644:" + "f" * 40}), ex)
    assert guard.compare(a, dict(b, **{"public/new.php": "100644:" + "f" * 40}), ex)
    assert guard.compare(a, {k:v for k,v in b.items() if k != "public/index.php"}, ex)
    assert guard.compare(a, dict(b, **{"public/index.php": "100644:" + "f" * 40}), ex)
    put(project, "release-manifest.json", json.dumps({
        "coreVersion": None, "coreSourceRepository": packager.SOURCE, "coreSourceCommit": source,
        "contentDataVersion": None, "schemaVersion": 5,
    }))
    project_head = commit(project)
    program_zip = home / "program.zip"
    meta = packager.package(upstream, project, project_head, program_zip)
    assert meta["coreSourceCommit"] == source and meta["projectCommit"] == project_head
    # Rebuild a pinned synthetic distribution/ZIP twice and verify an exact
    # prebuilt candidate; the candidate is compared to Git, not trusted as input.
    verifier.builder.ROOT = upstream
    candidate = home / "candidate"
    verifier.builder.materialize(candidate, source, False, False)
    result = verifier.verify(source, candidate=candidate, project=project,
                             project_ref=project_head, package_candidate=program_zip)
    assert result["candidate_verified"] and result["package_candidate_verified"]
    assert result["status"] == "verified"
    for name in ("release-manifest.json", "split-program-manifest.json"):
        assert b"\r\n" not in (candidate / name).read_bytes()
    put(candidate, "private/config/never-read.txt", "secret not in release")
    original_digest = verifier.digest_file
    def no_private_read(path):
        assert path.name != "never-read.txt", "Unexpected file contents were read"
        return original_digest(path)
    verifier.digest_file = no_private_read
    try:
        try:
            verifier.verify(source, candidate=candidate)
            raise AssertionError("Unexpected private candidate file admitted")
        except ValueError:
            pass
    finally:
        verifier.digest_file = original_digest
    (candidate / "private/config/never-read.txt").unlink()
    put(candidate, "public/index.php", "tampered program")
    try:
        verifier.verify(source, candidate=candidate)
        raise AssertionError("Modified candidate admitted")
    except ValueError:
        pass
    tampered_zip = home / "tampered.zip"
    tampered_zip.write_bytes(program_zip.read_bytes() + b"extra")
    try:
        verifier.verify(source, project=project, project_ref=project_head, package_candidate=tampered_zip)
        raise AssertionError("Modified ZIP admitted")
    except ValueError:
        pass
    # Validation failure never exposes a partially written final archive.
    original_verify = packager.verify_archive
    def broken_archive(*args):
        raise ValueError("synthetic archive validation failure")
    packager.verify_archive = broken_archive
    try:
        try:
            packager.package(upstream, project, project_head, home / "aborted.zip")
            raise AssertionError("Failed archive published")
        except ValueError:
            pass
    finally:
        packager.verify_archive = original_verify
    assert not (home / "aborted.zip").exists()
    assert not list(home.glob(".program-package-*"))
    with zipfile.ZipFile(program_zip) as zipped:
        files = set(zipped.namelist())
        assert art not in files and retired not in files
        assert not any(name.startswith(("private/", "content-data/", "tools/", "tests/")) for name in files)
        assert set(required) <= files and filter_path in files
        assert "program-package-manifest.json" in files
    try:
        packager.package(upstream, project, project_head, program_zip)
        raise AssertionError("Existing verified program archive overwritten")
    except ValueError:
        pass
    put(project, "public/new.php", "unclassified executable")
    bad_head = commit(project)
    try:
        packager.package(upstream, project, bad_head, home / "bad.zip")
        raise AssertionError("Program package bypassed failed parity")
    except ValueError:
        assert not (home / "bad.zip").exists()
    (project / "public/new.php").unlink()
    project_head = commit(project)
    # A PHP file may not be disguised as an allowed site artwork adapter.
    allowed["adapters"].append({"path": "public/new.php", "kind": "site-artwork", "reason": "Invalid fixture"})
    put(project, guard.ADAPTER_FILE, json.dumps(allowed))
    project_head = commit(project)
    try:
        guard.adapters(project, project_head)
        raise AssertionError("Executable adapter was accepted")
    except ValueError:
        pass
    builder.ROOT = upstream
    output = home / "fresh"
    builder.materialize(output, source, False, False)
    assert (output / "public/index.php").is_file() and (output / filter_path).is_file()
    assert not list((output / "private/state").iterdir())
    assert not list((output / "private/config").iterdir())
    assert not list((output / "content-data/site-config").iterdir())
    manifest = json.loads((output / "split-program-manifest.json").read_text())
    assert not any(path.startswith(("private/", "content-data/")) for path in manifest["files"])
    try:
        builder.materialize(output, source, False, False)
        raise AssertionError("Existing instance was overwritten")
    except ValueError:
        pass
    # Explicit version metadata is read from the exact selected commit, not the current workspace.
    release_bytes = json.dumps({"schema_version":1,"version":"0.1.0-alpha.1"})
    put(upstream,builder.CORE_RELEASE,release_bytes); put(project,builder.CORE_RELEASE,release_bytes)
    alpha = commit(upstream)
    allowed["adapters"].pop()  # Remove earlier intentionally invalid adapter test.
    put(project,guard.ADAPTER_FILE,json.dumps(allowed))
    release_pin={"coreVersion":"0.1.0-alpha.1","coreSourceRepository":packager.SOURCE,"coreSourceCommit":alpha,"contentDataVersion":None,"schemaVersion":5}
    put(project,"release-manifest.json",json.dumps(release_pin)); project_alpha=commit(project)
    alpha_zip=home/"alpha.zip";packager.package(upstream,project,project_alpha,alpha_zip)
    with zipfile.ZipFile(alpha_zip) as zipped:
        assert json.loads(zipped.read("release-manifest.json"))==release_pin
        alpha_program=json.loads(zipped.read("split-program-manifest.json"))
        assert alpha_program["source_commit"]==alpha and builder.CORE_RELEASE in alpha_program["files"]
        assert set(alpha_program["files"])==set(guard.manifest(upstream,alpha,"split-distribution/"))
    put(project,"release-manifest.json",json.dumps({**release_pin,"coreVersion":"0.1.0-beta.1"})); mismatched=commit(project)
    try:
        packager.package(upstream,project,mismatched,home/"wrong-version.zip")
        raise AssertionError("Mismatched explicit source version accepted")
    except ValueError: pass
    # Workspace has different metadata; both old ref and alpha remain reproducible.
    put(upstream,builder.CORE_RELEASE,json.dumps({"schema_version":1,"version":"0.1.0-beta.1"}))
    second_alpha=home/"alpha-built";builder.materialize(second_alpha,alpha,False,False)
    assert json.loads((second_alpha/"release-manifest.json").read_bytes())["coreVersion"]=="0.1.0-alpha.1"
    assert json.loads((output/"release-manifest.json").read_bytes())["coreVersion"] is None
    put(upstream, "core/unknown.sqlite", "must be rejected")
    unsafe = commit(upstream)
    try:
        builder.materialize(home / "unsafe", unsafe, False, False)
        raise AssertionError("Unexpected core data was packaged")
    except ValueError:
        pass
print("Split boundary: explicit adapters, mismatch detection and private-data exclusion passed.")
