#!/usr/bin/env python3
"""Build a program-only project ZIP from the exact pinned public Split-Core."""
from __future__ import annotations

import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path, PurePosixPath
import re
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
SOURCE = "https://github.com/Thomas-Heisig/hybrid-cms"
PACKAGE_FORMAT = "hybrid-cms-verified-program"
SEMVER = re.compile(r"[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}")
COMMIT = re.compile(r"[a-f0-9]{40}")

def load_tool(name: str, file: str):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(file))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module

guard = load_tool("split_core_guard", "check-split-distribution.py")
builder = load_tool("split_program_builder", "build-split-distribution.py")

def release_pin(raw: bytes) -> dict:
    if len(raw) > 16384:
        raise ValueError("Release-Manifest zu groß.")
    item = json.loads(raw)
    if not isinstance(item, dict) or set(item) != {
        "coreVersion", "coreSourceRepository", "coreSourceCommit", "contentDataVersion", "schemaVersion"
    }:
        raise ValueError("Unerwartete Felder im Programm-Release-Manifest.")
    pin, core_version, content_version = item["coreSourceCommit"], item["coreVersion"], item["contentDataVersion"]
    if item["coreSourceRepository"] != SOURCE or not isinstance(pin, str) or not COMMIT.fullmatch(pin):
        raise ValueError("Keine zulässige, unveränderliche öffentliche Core-Quelle.")
    if item["schemaVersion"] != builder.SCHEMA:
        raise ValueError("Release-Schema stimmt nicht mit dem Core überein.")
    if core_version is not None and (not isinstance(core_version, str) or not builder.CORE_VERSION.fullmatch(core_version)):
        raise ValueError("Ungültige Core-Version.")
    if content_version is not None and (not isinstance(content_version, str) or not (
        SEMVER.fullmatch(content_version) or COMMIT.fullmatch(content_version)
    )):
        raise ValueError("Ungültige Inhaltsdaten-Version.")
    return item

def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()

def write_entry(archive: zipfile.ZipFile, path: str, data: bytes, mode: str = "100644") -> None:
    info = zipfile.ZipInfo(path, date_time=(1980, 1, 1, 0, 0, 0))
    info.compress_type = zipfile.ZIP_DEFLATED
    info.create_system = 3
    info.external_attr = int(mode, 8) << 16
    archive.writestr(info, data)

def verify_archive(path: Path, expected: dict) -> None:
    with zipfile.ZipFile(path, "r") as archive:
        actual = archive.namelist()
        if len(actual) != len(set(actual)) or set(actual) != set(expected["files"]) | {"program-package-manifest.json"}:
            raise ValueError("Archiv enthält fehlende, zusätzliche oder doppelte Einträge.")
        if archive.testzip() is not None or json.loads(archive.read("program-package-manifest.json")) != expected:
            raise ValueError("Archiv- oder Manifestintegrität fehlgeschlagen.")
        for name, metadata in expected["files"].items():
            data = archive.read(name)
            if len(data) != metadata["bytes"] or digest(data) != metadata["sha256"]:
                raise ValueError(f"Archivprüfsumme abweichend: {name}")

def package(core_repo: Path, project: Path, project_ref: str, output: Path) -> dict:
    if output.exists() or output.is_symlink() or not output.parent.is_dir():
        raise ValueError("Ausgabe muss eine neue ZIP-Datei in einem vorhandenen Verzeichnis sein.")
    project_commit = guard.resolve(project, project_ref)
    release_bytes = guard.git(project, "show", f"{project_commit}:release-manifest.json")
    release = release_pin(release_bytes)
    pin = release["coreSourceCommit"]
    if guard.resolve(core_repo, pin) != pin:
        raise ValueError("Der festgelegte Core-Commit fehlt.")
    entries, exceptions, errors = guard.verify(core_repo, pin, project, project_commit)
    if errors:
        raise ValueError("Core-Parität fehlt: " + "; ".join(errors))
    version_entry = entries.get(builder.CORE_RELEASE)
    version_raw = None if version_entry is None else guard.git(core_repo, "cat-file", "blob", version_entry.split(":", 1)[1])
    expected_version = builder.source_release_version(version_raw)
    if expected_version is not None and release["coreVersion"] != expected_version:
        raise ValueError("Projekt-Core-Version weicht von den fest gepinnten Release-Metadaten ab.")
    required = {"core/app/split-runtime.php", "core/bin/initialize-split-databases.php",
                "core/database/schema/content-v5.sql", "public/index.php", "public/admin.php", "public/.htaccess"}
    if not required <= entries.keys():
        raise ValueError("Unvollständige Core-Distribution.")
    # Final positive path gate runs BEFORE reading any program blob. Project site
    # adapters, tools/tests, credentials, data snapshots and runtime databases
    # cannot enter this program archive, even if tracked in Git.
    for path in entries:
        source_path = path if path.startswith("core/") else "split-distribution/" + path
        clean = PurePosixPath(path)
        if builder.destination(source_path, False) != path or clean.is_absolute() or ".." in clean.parts:
            raise ValueError(f"Nicht zugelassener Programmpfad: {path}")
    metadata = {
        "format": PACKAGE_FORMAT, "schemaVersion": release["schemaVersion"],
        "coreSourceRepository": SOURCE, "coreSourceCommit": pin,
        "projectCommit": project_commit, "excludedSiteAdapters": len(exceptions), "files": {},
    }
    # Keep an incomplete archive invisible at the requested release path.
    # The final link/rename is same-volume and refuses an existing destination.
    with tempfile.TemporaryDirectory(prefix=".program-package-", dir=output.parent) as temp:
        staged = Path(temp) / "program.zip"
        with zipfile.ZipFile(staged, "x", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
            for path, identity in sorted(entries.items()):
                mode, oid = identity.split(":", 1)
                data = guard.git(core_repo, "cat-file", "blob", oid)
                if hashlib.sha1(f"blob {len(data)}\0".encode() + data).hexdigest() != oid:
                    raise ValueError("Git-Blobprüfung fehlgeschlagen.")
                metadata["files"][path] = {"sha256": digest(data), "bytes": len(data), "gitBlob": oid}
                write_entry(archive, path, data, mode)
            if expected_version is not None:
                program_files = {path: {"sha256": entry["sha256"], "bytes": entry["bytes"]}
                                 for path, entry in sorted(metadata["files"].items())}
                program_raw = (json.dumps({"format": "hybrid-cms-split-program", "source_commit": pin,
                                         "schema_version": builder.SCHEMA, "files": program_files}, indent=2) + "\n").encode()
                metadata["files"]["split-program-manifest.json"] = {"sha256": digest(program_raw), "bytes": len(program_raw)}
                write_entry(archive, "split-program-manifest.json", program_raw)
            metadata["files"]["release-manifest.json"] = {
                "sha256": digest(release_bytes), "bytes": len(release_bytes)
            }
            write_entry(archive, "release-manifest.json", release_bytes)
            write_entry(archive, "program-package-manifest.json",
                        (json.dumps(metadata, ensure_ascii=False, sort_keys=True, indent=2) + "\n").encode())
        verify_archive(staged, metadata)
        if os.name == "nt":
            os.rename(staged, output)  # Windows refuses to replace an existing target.
        else:
            os.link(staged, output)  # Exclusive, atomic publication on the same filesystem.
    print(f"Geprüftes Programm-ZIP: {len(entries)} Core-/Webroot-Dateien, {len(exceptions)} Site-Adapter ausgeschlossen.")
    return metadata

def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("project", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--project-ref", default="HEAD")
    args = parser.parse_args()
    package(ROOT, args.project, args.project_ref, args.output)

if __name__ == "__main__":
    main()
