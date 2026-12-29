#!/usr/bin/env python3
"""Materialize the neutral split distribution from a specific committed source."""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SCHEMA = 5

def git(*args: str) -> bytes:
    return subprocess.check_output(["git", "-C", str(ROOT), *args])

def destination(source: str, include_tests: bool) -> str:
    if re.fullmatch(r"core/(?:app/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.php|bin/[A-Za-z0-9._-]+\.php|admin/[A-Za-z0-9._-]+\.(?:css|js)|config/plugins/(?:manifests/)?[A-Za-z0-9._-]+\.json|database/schema/[A-Za-z0-9._-]+\.sql|themes/[a-z0-9-]+/(?:manifest\.json|release\.json|theme\.css))", source):
        return source
    if re.fullmatch(r"split-distribution/public/(?:[A-Za-z0-9_-]+\.php|\.htaccess|assets/[A-Za-z0-9_-]+\.(?:css|js)|assets/design/heimatatlas-(?:bildmarke|landschaft)\.webp|assets/atlas-cover-drawing\.svg|assets/theme-[a-z0-9-]+-preview\.png)", source):
        return source.removeprefix("split-distribution/")
    if re.fullmatch(r"split-distribution/tools/(?:build-media-catalog\.php|export-static\.py|start-local\.ps1|scheduled-instance-backup\.ps1)", source):
        return source.removeprefix("split-distribution/")
    if include_tests and re.fullmatch(r"split-distribution/tests/(?:[A-Za-z0-9._-]+\.(?:php|js|cjs|ps1|py)|fixtures/[A-Za-z0-9._-]+\.(?:php|mp3|mp4)|fixtures/theme-(?:settings-layout|card-preview-browser|design-tokens|custom-css)\.cjs|fixtures/heimatatlas-home-cards\.cjs|fixtures/tablet-navigation-browser\.cjs|fixtures/content-list-browser\.cjs)", source):
        return source.removeprefix("split-distribution/")
    raise ValueError(f"Unzulässiger Distributionspfad: {source}")

def materialize(output: Path, ref: str, include_tests: bool, demo: bool) -> None:
    if output.exists() or output.is_symlink() or not output.parent.is_dir():
        raise ValueError("Das Ziel muss ein neues Verzeichnis in einem vorhandenen Elternverzeichnis sein.")
    output = output.resolve()
    if output == ROOT or ROOT in output.parents:
        raise ValueError("Die neue Instanz muss außerhalb des Quell-Checkouts liegen.")
    commit = git("rev-parse", "--verify", "--end-of-options", ref + "^{commit}").decode().strip()
    scopes = ["core", "split-distribution/public", "split-distribution/tools"]
    if include_tests:
        scopes.append("split-distribution/tests")
    raw = git("ls-tree", "-r", "-z", "--full-tree", commit, "--", *scopes)
    entry_map = {}
    for entry in raw.split(b"\0"):
        if not entry:
            continue
        metadata, raw_path = entry.split(b"\t", 1)
        mode, kind, oid = metadata.decode().split(" ")
        source = raw_path.decode("utf-8")
        if mode not in ("100644", "100755") or kind != "blob":
            raise ValueError("Nur reguläre, versionierte Programmdateien sind zulässig.")
        path = PurePosixPath(destination(source, include_tests))
        if path.is_absolute() or ".." in path.parts or path.as_posix() in entry_map:
            raise ValueError("Die Distributionspfade sind nicht eindeutig.")
        entry_map[path.as_posix()] = oid
    required = {
        "core/app/split-runtime.php",
        "core/bin/initialize-split-databases.php",
        "core/database/schema/content-v5.sql",
        "public/index.php",
        "public/admin.php",
        "public/.htaccess",
    }
    if not required <= entry_map.keys():
        raise ValueError("Die Distribution ist unvollständig.")
    stage = Path(tempfile.mkdtemp(prefix=".split-cms-", dir=output.parent))
    try:
        # A new empty instance; never inspect or overwrite production data or secrets.
        manifest = {}
        for path, oid in sorted(entry_map.items()):
            data = git("cat-file", "blob", oid)
            if hashlib.sha1(f"blob {len(data)}\0".encode() + data).hexdigest() != oid:
                raise ValueError("Git-Blobprüfung fehlgeschlagen.")
            target = stage / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
            manifest[path] = {"sha256": hashlib.sha256(data).hexdigest(), "bytes": len(data)}
        for path in ("content-data/site-config", "private/config", "private/state"):
            (stage / path).mkdir(parents=True, exist_ok=True)
        if demo:
            config = {"schema_version": 1, "site_id": "demo", "site_key": "demo",
                      "site_name": "Hybrid CMS · Demo", "language": "de"}
            (stage / "content-data/site-config/site.json").write_bytes(
                (json.dumps(config, ensure_ascii=False, indent=2) + "\n").encode("utf-8"))
        (stage / "release-manifest.json").write_bytes((json.dumps({
            "coreVersion": None, "coreSourceCommit": commit,
            "coreSourceRepository": "https://github.com/Thomas-Heisig/hybrid-cms",
            "contentDataVersion": None, "schemaVersion": SCHEMA,
        }, indent=2) + "\n").encode("utf-8"))
        (stage / "split-program-manifest.json").write_bytes((json.dumps({
            "format": "hybrid-cms-split-program", "source_commit": commit,
            "schema_version": SCHEMA, "files": manifest,
        }, indent=2) + "\n").encode("utf-8"))
        if output.exists() or output.is_symlink():
            raise ValueError("Das Ziel wurde während der Paketbildung angelegt; nichts überschrieben.")
        stage.rename(output)
    finally:
        if stage.exists():
            shutil.rmtree(stage)

def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--ref", default="HEAD")
    parser.add_argument("--include-tests", action="store_true")
    parser.add_argument("--demo", action="store_true", help="legt nur eine neutrale Demo-Site-Konfiguration an")
    args = parser.parse_args()
    materialize(args.output, args.ref, args.include_tests, args.demo)
    print(f"Split-Distribution erstellt ({args.output}).")

if __name__ == "__main__":
    main()
