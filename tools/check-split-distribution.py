#!/usr/bin/env python3
"""Compare all committed Split-CMS program files and explicitly classified site assets."""
from __future__ import annotations

import argparse
import json
from pathlib import Path, PurePosixPath
import re
import subprocess

ROOT = Path(__file__).resolve().parents[1]
ADAPTER_FILE = "content-data/site-config/core-adapters.json"
ARTWORK = re.compile(r"public/assets/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.(?:jpe?g|png|webp|svg|ico)")
RETIRED = re.compile(r"public/assets/site/[A-Za-z0-9._-]+\.(?:css|js)")

def git(repo: Path, *args: str) -> bytes:
    return subprocess.check_output(["git", "-C", str(repo), *args])

def resolve(repo: Path, ref: str) -> str:
    return git(repo, "rev-parse", "--verify", "--end-of-options", ref + "^{commit}").decode().strip()

def manifest(repo: Path, commit: str, prefix: str = "") -> dict[str, str]:
    # Every file in core/ and public/ is classified, irrespective of its extension.
    scopes = ["core", prefix + "public"]
    records = git(repo, "ls-tree", "-r", "-z", "--full-tree", commit, "--", *scopes)
    result = {}
    for entry in records.split(b"\0"):
        if not entry:
            continue
        metadata, raw_path = entry.split(b"\t", 1)
        mode, kind, oid = metadata.decode().split(" ")
        source = raw_path.decode()
        path = source.removeprefix(prefix) if prefix and source.startswith(prefix) else source
        if mode not in ("100644", "100755") or kind != "blob":
            raise ValueError(f"Unzulässiger Programmeintrag: {path}")
        result[path] = mode + ":" + oid
    if not result:
        raise ValueError("Kein auswertbarer Split-Programmstand vorhanden.")
    return result

def adapters(repo: Path, commit: str) -> dict[str, dict]:
    # Read this one explicit governance record only; never inspect project media or databases.
    names = git(repo, "ls-tree", "-z", "--full-tree", "--name-only", commit, "--", ADAPTER_FILE)
    if not names:
        return {}
    raw = git(repo, "show", f"{commit}:{ADAPTER_FILE}")
    if len(raw) > 65536:
        raise ValueError("Adapterliste überschreitet das Größenlimit.")
    document = json.loads(raw)
    if not isinstance(document, dict) or set(document) != {"schema", "adapters"} or document["schema"] != 1:
        raise ValueError("Ungültiges Adaptermanifest.")
    entries = document["adapters"]
    if not isinstance(entries, list) or len(entries) > 500:
        raise ValueError("Ungültige Adapterliste.")
    result = {}
    for entry in entries:
        if not isinstance(entry, dict) or set(entry) not in (
            {"path", "kind", "reason"}, {"path", "kind", "reason", "blob"}
        ):
            raise ValueError("Ungültiger Adaptereintrag.")
        path, kind, reason = entry["path"], entry["kind"], entry["reason"]
        if not isinstance(path, str) or not isinstance(reason, str) or not (10 <= len(reason) <= 500):
            raise ValueError("Ungültiger Adapterpfad oder fehlende Begründung.")
        pp = PurePosixPath(path)
        if path in result or pp.is_absolute() or ".." in pp.parts or pp.as_posix() != path:
            raise ValueError("Adapterpfad nicht eindeutig.")
        locked = isinstance(entry.get("blob"), str) and re.fullmatch(r"[a-f0-9]{40}", entry["blob"])
        if kind == "site-artwork" and ARTWORK.fullmatch(path) and (
            (path.endswith(".svg") and locked) or (not path.endswith(".svg") and "blob" not in entry)
        ):
            pass
        elif kind == "retired-site-code" and RETIRED.fullmatch(path) and locked:
            pass
        else:
            raise ValueError(f"Unzulässige Adapterart: {path}")
        result[path] = entry
    return result

def compare(core: dict[str, str], project: dict[str, str], exceptions: dict[str, dict]) -> list[str]:
    errors = []
    overlap = set(core) & set(exceptions)
    for path in sorted(overlap):
        errors.append(f"Core-Datei darf kein Adapter sein: {path}")
    extra = set(project) - set(core)
    for path in sorted(set(exceptions) - extra):
        errors.append(f"Veraltete oder widersprüchliche Adapterfreigabe: {path}")
    for path in sorted(extra - set(exceptions)):
        errors.append(f"Unklassifizierte Projektdatei: {path}")
    for path in sorted(set(core) - set(project)):
        errors.append(f"Fehlende Core-Datei: {path}")
    for path in sorted(set(core) & set(project)):
        if core[path] != project[path]:
            errors.append(f"Abweichende Core-Datei: {path}")
    for path in sorted(extra & set(exceptions)):
        entry = exceptions[path]
        if project[path].split(":", 1)[0] != "100644":
            errors.append(f"Adapter muss reguläre nicht ausführbare Datei sein: {path}")
        if "blob" in entry and project[path].split(":", 1)[1] != entry["blob"]:
            errors.append(f"Gesperrte Site-Datei wurde verändert: {path}")
    return errors

def verify(core_repo: Path, core_commit: str, project: Path, project_commit: str) -> tuple[dict[str, str], dict[str, dict], list[str]]:
    core = manifest(core_repo, core_commit, "split-distribution/")
    project_files = manifest(project, project_commit)
    exceptions = adapters(project, project_commit)
    errors = compare(core, project_files, exceptions)
    if any(entry["kind"] == "retired-site-code" for entry in exceptions.values()):
        scan = subprocess.run(
            ["git", "-C", str(core_repo), "grep", "-I", "-l", "-F", "assets/site/", core_commit,
             "--", "core", "split-distribution/public"], capture_output=True
        )
        if scan.returncode != 1:
            errors.append("Stillgelegter Site-Code ist referenziert oder die Referenzprüfung schlug fehl.")
    return core, exceptions, errors

def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("project", type=Path)
    parser.add_argument("--core-ref", default="HEAD")
    parser.add_argument("--project-ref", default="HEAD")
    args = parser.parse_args()
    core, exceptions, errors = verify(
        ROOT, resolve(ROOT, args.core_ref), args.project, resolve(args.project, args.project_ref)
    )
    for error in errors:
        print(error)
    if errors:
        return 1
    print(f"{len(core)} identische neutrale Programmdateien; {len(exceptions)} explizite Site-Adapter.")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
