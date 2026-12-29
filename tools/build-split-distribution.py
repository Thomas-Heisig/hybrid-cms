#!/usr/bin/env python3
"""Materialize the neutral split distribution from a specific committed source."""
from __future__ import annotations

import argparse
import hashlib
import ipaddress
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
SCHEMA = 5
CORE_RELEASE = "core/config/core-release.json"
# Bounded SemVer subset: released numeric versions or explicit alpha/beta/rc.
CORE_VERSION = re.compile(r"(?:0|[1-9][0-9]{0,2})\.(?:0|[1-9][0-9]{0,2})\.(?:0|[1-9][0-9]{0,2})(?:-(?:alpha|beta|rc)\.(?:0|[1-9][0-9]{0,3}))?")

def source_release_version(raw: bytes | None) -> str | None:
    if raw is None:
        return None  # Historical commits have no declared release label.
    if len(raw) > 1024:
        raise ValueError("Core-Release-Metadaten zu groß.")
    value = json.loads(raw)
    if (not isinstance(value, dict) or set(value) != {"schema_version", "version"}
            or type(value["schema_version"]) is not int or value["schema_version"] != 1
            or not isinstance(value["version"], str) or not CORE_VERSION.fullmatch(value["version"])):
        raise ValueError("Ungültige Core-Release-Metadaten.")
    return value["version"]


def git(*args: str) -> bytes:
    return subprocess.check_output(["git", "-C", str(ROOT), *args])

def destination(source: str, include_tests: bool) -> str:
    if re.fullmatch(r"core/(?:app/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.php|bin/[A-Za-z0-9._-]+\.php|admin/[A-Za-z0-9._-]+\.(?:css|js)|config/(?:core-release\.json|plugins/(?:manifests/)?[A-Za-z0-9._-]+\.json)|database/schema/[A-Za-z0-9._-]+\.sql|themes/[a-z0-9-]+/(?:manifest\.json|release\.json|theme\.css))", source):
        return source
    if re.fullmatch(r"split-distribution/public/(?:[A-Za-z0-9_-]+\.php|\.htaccess|assets/[A-Za-z0-9_-]+\.(?:css|js)|assets/design/heimatatlas-(?:bildmarke|landschaft)\.webp|assets/atlas-cover-drawing\.svg|assets/theme-[a-z0-9-]+-preview\.png)", source):
        return source.removeprefix("split-distribution/")
    if re.fullmatch(r"split-distribution/tools/(?:build-media-catalog\.php|export-static\.py|start-local\.ps1|scheduled-instance-backup\.ps1)", source):
        return source.removeprefix("split-distribution/")
    if include_tests and re.fullmatch(r"split-distribution/tests/(?:[A-Za-z0-9._-]+\.(?:php|js|cjs|ps1|py)|fixtures/[A-Za-z0-9._-]+\.(?:php|mp3|mp4)|fixtures/theme-(?:settings-layout|card-preview-browser|design-tokens|custom-css)\.cjs|fixtures/heimatatlas-home-cards\.cjs|fixtures/tablet-navigation-browser\.cjs|fixtures/content-list-browser\.cjs)", source):
        return source.removeprefix("split-distribution/")
    raise ValueError(f"Unzulässiger Distributionspfad: {source}")

def web_setup_parameters(output: Path, host: str, site_id: str, key_file: Path) -> tuple[str, str, Path]:
    if len(host) > 253 or not re.fullmatch(r"(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", host):
        raise ValueError("Nur der exakte kleingeschriebene HTTPS-Hostname ohne Port oder Pfad ist erlaubt.")
    try:
        ipaddress.ip_address(host)
    except ValueError:
        pass
    else:
        raise ValueError("Für die Ersteinrichtung ist ein konkreter Domainname erforderlich.")
    if not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,62}", site_id):
        raise ValueError("Ungültiger eindeutiger Website-Schlüssel.")
    key_file = key_file.absolute()
    if key_file.exists() or key_file.is_symlink() or not key_file.parent.is_dir() or key_file.parent.resolve() != key_file.parent:
        raise ValueError("Die private Schlüsseldestination muss neu und ihr Verzeichnis regulär sein.")
    if output == key_file or output in key_file.parents or ROOT == key_file or ROOT in key_file.parents:
        raise ValueError("Der Einmalcode darf weder in das Website-Paket noch in das Git-Checkout gelangen.")
    return host, site_id, key_file


def prepare_web_setup(stage: Path, host: str, site_id: str, key_file: Path) -> None:
    # The URL contains no credential. Only the owner receives the raw, random
    # code in a separate, exclusive local file, never in the website or stdout.
    raw = secrets.token_hex(32)
    now = int(time.time())
    grant = {"schema": 1, "host": host, "site_id": site_id, "provision_id": secrets.token_hex(16),
             "token_sha256": hashlib.sha256(raw.encode("ascii")).hexdigest(),
             "issued_at": now, "expires_at": now + 7200}
    for directory in ("private", "private/config", "private/state"):
        if os.name != "nt": (stage / directory).chmod(0o700)
    path = stage / "private/config/web-setup.json"
    with os.fdopen(os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600), "w", encoding="utf-8") as handle:
        json.dump(grant, handle, indent=2); handle.write("\n")
    created = False
    try:
        fd = os.open(key_file, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
        created = True
        with os.fdopen(fd, "w", encoding="ascii") as handle:
            handle.write(raw + "\n"); handle.flush(); os.fsync(handle.fileno())
    except BaseException:
        if created and key_file.is_file() and not key_file.is_symlink(): key_file.unlink()
        raise


def materialize(output: Path, ref: str, include_tests: bool, demo: bool,
                web_setup: tuple[str, str, Path] | None = None) -> None:
    if output.exists() or output.is_symlink() or not output.parent.is_dir():
        raise ValueError("Das Ziel muss ein neues Verzeichnis in einem vorhandenen Elternverzeichnis sein.")
    output = output.resolve()
    if output == ROOT or ROOT in output.parents:
        raise ValueError("Die neue Instanz muss außerhalb des Quell-Checkouts liegen.")
    if web_setup is not None:
        if demo: raise ValueError("Demo und geschützte Web-Ersteinrichtung sind getrennte Betriebsarten.")
        web_setup = web_setup_parameters(output, *web_setup)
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
    if web_setup is not None:
        required.update({"public/setup.php", "public/assets/setup.css", "core/app/split-web-setup.php", "core/app/split-initialize.php"})
    if not required <= entry_map.keys():
        raise ValueError("Die Distribution ist unvollständig.")
    stage = Path(tempfile.mkdtemp(prefix=".split-cms-", dir=output.parent))
    created_key = None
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
        version_path = stage / CORE_RELEASE
        core_version = source_release_version(version_path.read_bytes() if CORE_RELEASE in entry_map else None)
        (stage / "release-manifest.json").write_bytes((json.dumps({
            "coreVersion": core_version, "coreSourceCommit": commit,
            "coreSourceRepository": "https://github.com/Thomas-Heisig/hybrid-cms",
            "contentDataVersion": None, "schemaVersion": SCHEMA,
        }, indent=2) + "\n").encode("utf-8"))
        (stage / "split-program-manifest.json").write_bytes((json.dumps({
            "format": "hybrid-cms-split-program", "source_commit": commit,
            "schema_version": SCHEMA, "files": manifest,
        }, indent=2) + "\n").encode("utf-8"))
        if web_setup is not None:
            prepare_web_setup(stage, *web_setup)
            created_key = web_setup[2]
        if output.exists() or output.is_symlink():
            raise ValueError("Das Ziel wurde während der Paketbildung angelegt; nichts überschrieben.")
        stage.rename(output)
        created_key = None
    finally:
        if created_key is not None and created_key.is_file() and not created_key.is_symlink():
            created_key.unlink()
        if stage.exists():
            shutil.rmtree(stage)

def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--ref", default="HEAD")
    parser.add_argument("--include-tests", action="store_true")
    parser.add_argument("--demo", action="store_true", help="legt nur eine neutrale Demo-Site-Konfiguration an")
    parser.add_argument("--web-setup-host", help="Exakter HTTPS-Hostname einer neuen Installation")
    parser.add_argument("--web-setup-site-id", help="Eindeutiger Website-Schlüssel, an den die Freigabe gebunden wird")
    parser.add_argument("--web-setup-key-file", type=Path, help="Neue private Datei außerhalb von Website-Paket und Checkout")
    args = parser.parse_args()
    setup = (args.web_setup_host, args.web_setup_site_id, args.web_setup_key_file)
    if any(value is not None for value in setup) and any(value is None for value in setup):
        parser.error("Alle drei Web-Ersteinrichtungs-Optionen müssen gemeinsam angegeben werden.")
    materialize(args.output, args.ref, args.include_tests, args.demo, setup if all(setup) else None)
    print(f"Split-Distribution erstellt ({args.output}).")
    if all(setup):
        print("Private einmalige Web-Freigabe erstellt (120 Minuten). Die getrennte Schlüsseldatei bleibt ausschließlich beim Eigentümer.")

if __name__ == "__main__":
    main()
