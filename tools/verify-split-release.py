#!/usr/bin/env python3
"""Rebuild an exact committed Split-Core twice and verify a release without deploying it."""
from __future__ import annotations

import argparse
import contextlib
import hashlib
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]


def load(name, filename):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(filename))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


builder = load("verify_release_builder", "build-split-distribution.py")
packager = load("verify_release_packager", "build-project-program-package.py")
update = load("verify_release_update", "split-core-update.py")


def digest_file(path):
    value = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            value.update(chunk)
    return value.hexdigest()


def inventory(root):
    """List regular files/directories without reading any file or following a link."""
    root = update.root_path(root)
    files, dirs = {}, set()
    pending = [root]
    while pending:
        folder = pending.pop()
        for child in folder.iterdir():
            name = child.relative_to(root).as_posix()
            update.require(not update.linked(child), "Nicht regulärer Releasepfad: " + name)
            if child.is_dir():
                dirs.add(name); pending.append(child)
            elif child.is_file():
                files[name] = child
            else:
                raise ValueError("Nicht regulärer Releasepfad: " + name)
    return files, dirs


def fingerprint(files):
    catalog = {name: {"bytes": path.stat().st_size, "sha256": digest_file(path)}
               for name, path in sorted(files.items())}
    return hashlib.sha256(update.canonical(catalog)).hexdigest()


def compare(expected, candidate):
    reference, reference_dirs = inventory(expected)
    actual, dirs = inventory(candidate)
    # Reject unexpected entries BEFORE reading any candidate file (including a
    # private database accidentally present in a proposed release folder).
    update.require(set(actual) == set(reference) and dirs == reference_dirs,
                   "Release-Datei-/Verzeichnisumfang stimmt nicht exakt überein.")
    for name in sorted(reference):
        update.require(actual[name].stat().st_size == reference[name].stat().st_size
                       and digest_file(actual[name]) == digest_file(reference[name]),
                       "Release-Datei weicht vom reproduzierten Commit ab: " + name)
    return fingerprint(reference), len(reference)


def verify(ref, candidate=None, demo=False, project=None, project_ref="HEAD", package_candidate=None):
    # Freeze all mutable refs once, even if a branch moves while a build runs.
    commit = builder.git("rev-parse", "--verify", "--end-of-options", ref + "^{commit}").decode().strip()
    result = {"format": "hybrid-cms-release-verification-v1", "source_commit": commit}
    with tempfile.TemporaryDirectory(prefix="hybrid-release-verify-") as temp:
        temp = Path(temp).resolve()
        first, second = temp / "first", temp / "second"
        builder.materialize(first, commit, False, demo)
        builder.materialize(second, commit, False, demo)
        result["distribution_sha256"], result["distribution_files"] = compare(first, second)
        if candidate is not None:
            compare(first, candidate.absolute())
            result["candidate_verified"] = True
        if project is not None:
            project_commit = packager.guard.resolve(project, project_ref)
            release = packager.release_pin(packager.guard.git(project, "show", f"{project_commit}:release-manifest.json"))
            update.require(release["coreSourceCommit"] == commit, "Projekt-Pin stimmt nicht mit geprüftem Core-Commit überein.")
            a, b = temp / "a.zip", temp / "b.zip"
            with contextlib.redirect_stdout(sys.stderr):
                meta = packager.package(builder.ROOT, project, project_commit, a)
                packager.package(builder.ROOT, project, project_commit, b)
            sha = digest_file(a)
            update.require(sha == digest_file(b), "Programm-ZIP ist nicht bytegenau reproduzierbar.")
            result.update(project_commit=project_commit, package_sha256=sha, package_files=len(meta["files"]))
            if package_candidate is not None:
                update.require(package_candidate.is_file() and not update.linked(package_candidate) and package_candidate.resolve() == package_candidate.absolute(),
                               "Programm-ZIP muss regulär und ohne Verknüpfungen sein.")
                # Exact artifact check avoids extracting or executing untrusted ZIPs.
                update.require(package_candidate.stat().st_size == a.stat().st_size and digest_file(package_candidate) == sha,
                               "Programm-ZIP weicht vom reproduzierten Paket ab.")
                result["package_candidate_verified"] = True
    result["status"] = "verified"
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ref", default="HEAD", help="Exact committed neutral Core ref")
    parser.add_argument("--demo", action="store_true", help="include the neutral demo settings in verification")
    parser.add_argument("--candidate", type=Path, help="Uninitialized, neutral distribution (not a running site)")
    parser.add_argument("--project", type=Path, help="Project checkout at the same Core pin")
    parser.add_argument("--project-ref", default="HEAD")
    parser.add_argument("--package-candidate", type=Path, help="Existing project program ZIP; requires --project")
    args = parser.parse_args()
    if args.package_candidate and not args.project:
        parser.error("--package-candidate requires --project")
    try:
        print(json.dumps(verify(args.ref, args.candidate, args.demo, args.project, args.project_ref, args.package_candidate), ensure_ascii=False))
        return 0
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        print(json.dumps({"status": "blocked", "reason": str(error)}, ensure_ascii=False))
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
