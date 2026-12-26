#!/usr/bin/env python3
"""Compare committed neutral Split-CMS program blobs against a project checkout."""
from __future__ import annotations

import argparse
from pathlib import Path
import re
import subprocess

ROOT = Path(__file__).resolve().parents[1]

def manifest(repo: Path, ref: str, prefix: str = "") -> dict[str, str]:
    def git(*args: str) -> bytes:
        return subprocess.check_output(["git", "-C", str(repo), *args])
    commit = git("rev-parse", "--verify", "--end-of-options", ref + "^{commit}").decode().strip()
    scopes = ["core", prefix + "public"]
    records = git("ls-tree", "-r", "-z", "--full-tree", commit, "--", *scopes)
    result = {}
    for entry in records.split(b"\0"):
        if not entry:
            continue
        metadata, raw_path = entry.split(b"\t", 1)
        mode, kind, oid = metadata.decode().split(" ")
        source = raw_path.decode()
        path = source.removeprefix(prefix) if prefix and source.startswith(prefix) else source
        # Public binary illustrations and site assets are intentionally outside the code contract.
        if not path.startswith("core/") and not re.fullmatch(
            r"public/(?:[A-Za-z0-9_-]+\.php|\.htaccess|assets/[A-Za-z0-9_-]+\.(?:css|js))", path
        ):
            continue
        if mode not in ("100644", "100755") or kind != "blob":
            raise ValueError(f"Unzulässiger Programmeintrag: {path}")
        result[path] = oid
    return result

def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("project", type=Path)
    parser.add_argument("--core-ref", default="HEAD")
    parser.add_argument("--project-ref", default="HEAD")
    args = parser.parse_args()
    core = manifest(ROOT, args.core_ref, "split-distribution/")
    project = manifest(args.project, args.project_ref)
    if not core or not project:
        raise ValueError("Kein auswertbarer Split-Programmstand vorhanden.")
    different = {p for p in set(core) & set(project) if core[p] != project[p]}
    extra = set(project) - set(core)
    missing = set(core) - set(project)
    for label, paths in (("abweichend", different), ("nur im Projekt", extra), ("fehlt im Projekt", missing)):
        for path in sorted(paths):
            print(f"{label}: {path}")
    if different or extra or missing:
        return 1
    print(f"{len(core)} identische neutrale Programmdateien")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
