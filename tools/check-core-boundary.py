#!/usr/bin/env python3
"""Check versioned CMS core paths and text for installation-specific names."""

import argparse
import json
from pathlib import PurePosixPath
import re
import subprocess
import sys


SCOPES = ("app", "bin", "config", "docs/features", "public")


def git(*args: str, ok: tuple[int, ...] = (0,)) -> bytes:
    result = subprocess.run(
        ["git", "--literal-pathspecs", *args],
        capture_output=True,
        check=False,
    )
    if result.returncode not in ok:
        raise ValueError(f"Git-Prüfung fehlgeschlagen: {args[0]}")
    return result.stdout


def valid_path(value: str) -> bool:
    path = PurePosixPath(value)
    return (
        not path.is_absolute()
        and "\\" not in value
        and "\0" not in value
        and not value.startswith("-")
        and bool(path.parts)
        and ".." not in path.parts
        and path.as_posix() == value
    )


def tracked_paths(commit: str, lock: str | None) -> list[str]:
    output = git("ls-tree", "-r", "-z", "--full-tree", "--name-only", commit, "--", *SCOPES)
    runtime = sorted({item.decode("utf-8") for item in output.split(b"\0") if item})
    if lock is None:
        return runtime
    if not valid_path(lock):
        raise ValueError("Ungültiger relativer Lock-Pfad")
    manifest = json.loads(git("show", f"{commit}:{lock}"))
    blobs = manifest.get("blobs") if isinstance(manifest, dict) else None
    if not isinstance(blobs, dict) or not blobs or not all(valid_path(path) for path in blobs):
        raise ValueError("Lock enthält keine gültige Liste gemeinsamer Dateien")
    all_files = git("ls-tree", "-r", "-z", "--full-tree", "--name-only", commit)
    all_paths = {item.decode("utf-8") for item in all_files.split(b"\0") if item}
    if set(blobs) - all_paths:
        raise ValueError("Lock enthält Pfade, die im geprüften Commit fehlen")
    return sorted(blobs)


def names_in_content(commit: str, paths: list[str], names: list[str]) -> set[str]:
    matches = set()
    for offset in range(0, len(paths), 32):
        patterns = [arg for name in names for arg in ("-e", name)]
        raw = git(
            "grep", "-I", "-l", "-z", "-i", "-F", *patterns, commit,
            "--", *paths[offset:offset + 32], ok=(0, 1),
        )
        for item in raw.split(b"\0"):
            if item:
                matches.add(item.decode("utf-8").split(":", 1)[1])
    return matches


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--forbid", action="append", required=True, metavar="NAME",
                        help="ASCII-Sitename oder Kennung; mehrfach anzugeben")
    parser.add_argument("--lock", help="Relativer Pfad zur Git-Lockdatei mit gemeinsamem blobs-Register")
    parser.add_argument("--ref", default="HEAD", help="Zu prüfender Git-Commit (Standard: HEAD)")
    args = parser.parse_args()
    if any(not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9._-]{1,63}", name) for name in args.forbid):
        parser.error("--forbid akzeptiert nur 2–64 ASCII-Buchstaben, Ziffern, Punkt, _ oder -")
    try:
        commit = git("rev-parse", "--verify", "--end-of-options", args.ref + "^{commit}").decode().strip()
        paths = tracked_paths(commit, args.lock)
        if not paths:
            raise ValueError("Keine Core-Dateien gefunden; vom Repository-Stamm aus starten")
        bad_names = {
            path for path in paths if any(name.lower() in path.lower() for name in args.forbid)
        }
        bad_content = names_in_content(commit, paths, args.forbid)
    except (OSError, ValueError, IndexError) as exc:
        print(f"Core-Prüfung nicht möglich: {exc}", file=sys.stderr)
        return 2
    for path in sorted(bad_names | bad_content):
        origin = ("Pfad und Text" if path in bad_names and path in bad_content
                  else "Pfad" if path in bad_names else "Text")
        print(f"Projektbezug ({origin}): {path!r}")
    if bad_names or bad_content:
        return 1
    print(f"{len(paths)} Core-Dateien ohne die angegebenen Projektbezüge.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
