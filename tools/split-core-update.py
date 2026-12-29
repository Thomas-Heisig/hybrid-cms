#!/usr/bin/env python3
"""Prepare/activate/roll back a pinned, neutral Split-CMS program update (no data migration)."""
from __future__ import annotations

import argparse
import contextlib
import hashlib
import importlib.util
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import sqlite3
import stat
import subprocess
import tempfile

SOURCE = "https://github.com/Thomas-Heisig/hybrid-cms"
REF = "refs/heads/main"
SCHEMA = 5
MAX_FILE = 16 * 1024 * 1024
MAX_TOTAL = 256 * 1024 * 1024
SHA = re.compile(r"[a-f0-9]{40}")
HASH = re.compile(r"[a-f0-9]{64}")
MANIFEST = "release-manifest.json"
PROGRAM_MANIFEST = "split-program-manifest.json"
MANIFESTS = {MANIFEST, PROGRAM_MANIFEST}
ADAPTERS = "content-data/site-config/core-adapters.json"
SITE_PROGRAM = "private/config/site-owned-program.json"
SITE_CONFIG = "content-data/site-config/site.json"
APPLICATION_REGISTRY = "private/config/application-routes.json"
PROJECT_REGISTRY = "private/config/project-deployments.json"
SITE_ID = re.compile(r"[a-z0-9][a-z0-9._-]{0,62}")
SAFE_SITE_PART = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,127}")
SITE_STATIC_SUFFIXES = frozenset({".css", ".js", ".svg", ".png", ".jpg", ".jpeg", ".webp", ".ico", ".woff", ".woff2", ".webmanifest", ".txt"})
SITE_WINDOWS_RESERVED = frozenset({"con", "prn", "aux", "nul", *[f"com{i}" for i in range(1,10)], *[f"lpt{i}" for i in range(1,10)]})
SITE_RESERVED = frozenset({"core", "private", "config", "content-data", "state", "var", "database", "uploads", "backup", "backups", "secrets", "credentials", "auth", "sessions", "logs", "cache", "tmp"})

# Manual compatibility only, limited to neutral UTF-8 source/configuration types.
CRLF_TEXT_SUFFIXES = frozenset({".php", ".json", ".sql", ".css", ".js"})
HOST_CONTROL_PATHS = frozenset({"core/.htaccess", "core/deployment-access-probe.txt"})
PUBLIC_HOST_POLICY = "public/.htaccess"


def require(condition, message):
    if not condition:
        raise ValueError(message)


def canonical(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def digest(data):
    return hashlib.sha256(data).hexdigest()


def blob_digest(data):
    return hashlib.sha1(f"blob {len(data)}\0".encode() + data).hexdigest()


def load_module(name, filename):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(filename))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


builder = load_module("split_update_builder", "build-split-distribution.py")
guard = load_module("split_update_guard", "check-split-distribution.py")


def linked(path):
    if path.is_symlink() or getattr(path, "is_junction", lambda: False)(): return True
    if os.name == "nt" and path.exists():
        return bool(getattr(path.lstat(), "st_file_attributes", 0) & stat.FILE_ATTRIBUTE_REPARSE_POINT)
    return False


def root_path(path):
    require(path.is_dir() and not linked(path) and path.absolute() == path.resolve(), "Root muss regulär und ohne Verknüpfungen sein.")
    return path.resolve()


def safe(root, relative):
    rel = PurePosixPath(relative)
    require(not rel.is_absolute() and ".." not in rel.parts and rel.as_posix() == relative and "\\" not in relative,
            "Unsicherer relativer Pfad.")
    current = root
    for part in rel.parts:
        current = current / part
        require(not linked(current), "Symbolische Verknüpfung oder Junction blockiert: " + relative)
    require(current.resolve().is_relative_to(root), "Pfad außerhalb des erlaubten Roots.")
    return current


def regular_bytes(root, relative, limit=MAX_FILE):
    path = safe(root, relative)
    if not path.exists():
        return None
    require(path.is_file() and path.stat().st_size <= limit, "Nicht reguläre oder zu große Datei: " + relative)
    data = path.read_bytes()
    require(len(data) <= limit, "Dateigröße geändert: " + relative)
    return data


def program_path(path):
    if path in MANIFESTS:
        return True
    source = path if path.startswith("core/") else "split-distribution/" + path
    try:
        return path.startswith(("core/", "public/", "tools/")) and builder.destination(source, False) == path
    except ValueError:
        return False


def git(repo, *args, network=False, input_data=None):
    # No inherited Git config, prompts, arbitrary protocol, hooks, or URL rewrites.
    env = {k: v for k, v in os.environ.items() if not k.startswith("GIT_")}
    env.update(GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL=os.devnull, GIT_TERMINAL_PROMPT="0", GIT_CONFIG_COUNT="0")
    command = ["git", "-c", "credential.helper=", "-c", "http.sslVerify=true", "-c", "http.followRedirects=false",
               "-c", "protocol.file.allow=never", "-c", "protocol.ext.allow=never", "-c", "core.hooksPath=" + os.devnull]
    if repo is not None:
        command.extend(["-C", str(repo)])
    command.extend(args)
    return subprocess.check_output(command, env=env, input=input_data, timeout=600 if network else 60)


def fetch_public(repo):
    # Public, fixed source. The remote URL and branch are not user parameters.
    git(None, "init", "--bare", str(repo))
    git(repo, "fetch", "--no-tags", "--no-recurse-submodules", SOURCE + ".git", REF + ":refs/heads/verified-main", network=True)
    commit = git(repo, "rev-parse", "refs/heads/verified-main^{commit}").decode().strip()
    require(SHA.fullmatch(commit), "Ungültiger Main-Commit.")
    git(repo, "fsck", "--connectivity-only", "--no-reflogs", commit, network=True)
    return commit


def upstream_tree(repo, commit, include_tools=False):
    require(SHA.fullmatch(commit), "Ungültiger Commit.")
    scopes = ["core", "split-distribution/public"] + (["split-distribution/tools"] if include_tools else [])
    raw = git(repo, "ls-tree", "-r", "-z", "--full-tree", commit, "--", *scopes)
    entries = {}
    for record in raw.split(b"\0"):
        if not record: continue
        metadata, rawpath = record.split(b"\t", 1)
        mode, kind, oid = metadata.decode().split(" ")
        path = rawpath.decode("utf-8")
        require(mode in ("100644", "100755") and kind == "blob" and SHA.fullmatch(oid), "Nicht regulärer Git-Eintrag.")
        destination = builder.destination(path, False)
        require(program_path(destination) and destination not in entries, "Unzulässiger oder doppelter Programmpfad.")
        entries[destination] = {"mode": mode, "oid": oid}
    require({"core/app/split-runtime.php", "core/database/schema/content-v5.sql", "public/index.php", "public/admin.php", "public/.htaccess"} <= entries.keys(),
            "Core-Distribution unvollständig.")
    require(len(entries) <= 4000, "Zu viele Programmdateien.")
    return entries


def manual_target(repo, verified_main, requested):
    if requested is None:
        return verified_main
    require(isinstance(requested, str) and SHA.fullmatch(requested),
            "Manueller Core-Zielcommit muss eine vollständige 40-stellige Git-SHA sein.")
    try:
        require(git(repo, "rev-parse", "--verify", requested + "^{commit}").decode().strip() == requested,
                "Manueller Core-Zielcommit ist keine exakte Commit-ID.")
        git(repo, "merge-base", "--is-ancestor", requested, verified_main)
    except subprocess.CalledProcessError as error:
        raise ValueError("Manueller Core-Zielcommit liegt nicht im verifizierten öffentlichen Main-Verlauf.") from error
    return requested


def object_bytes(repo, entry):
    size = int(git(repo, "cat-file", "-s", entry["oid"]).decode())
    require(0 <= size <= MAX_FILE, "Programmdatei zu groß.")
    data = git(repo, "cat-file", "blob", entry["oid"])
    require(len(data) == size and blob_digest(data) == entry["oid"], "Git-Blobprüfung fehlgeschlagen.")
    return data


def read_pin(site):
    raw = regular_bytes(site, MANIFEST, 16384)
    require(raw is not None, "Keine Split-Installation mit Release-Manifest.")
    value = json.loads(raw)
    require(isinstance(value, dict) and set(value) == {"coreVersion", "coreSourceRepository", "coreSourceCommit", "contentDataVersion", "schemaVersion"},
            "Unbekanntes Release-Manifest.")
    require(value["coreSourceRepository"] == SOURCE and isinstance(value["coreSourceCommit"], str) and SHA.fullmatch(value["coreSourceCommit"]) and value["schemaVersion"] == SCHEMA,
            "Quelle, Pin oder Schema nicht kompatibel.")
    require(value["coreVersion"] is None or isinstance(value["coreVersion"], str), "Ungültige Core-Version.")
    return raw, value


def db_compatibility(site):
    # Inspect only schema header/integrity pragma, not any records or credentials.
    for name, version in (("cms.sqlite", 1), ("content.sqlite", SCHEMA)):
        path = safe(site, "private/state/" + name)
        require(path.is_file(), "Initialisierung der Split-Datenbanken fehlt.")
        with contextlib.closing(sqlite3.connect(path.as_uri() + "?mode=ro", uri=True)) as db:
            require(db.execute("PRAGMA user_version").fetchone()[0] == version, "Datenbankschema nicht kompatibel: " + name)
            require(db.execute("PRAGMA quick_check").fetchone()[0] == "ok", "Datenbankintegrität nicht bestätigt: " + name)


def adapter_records(site):
    raw = regular_bytes(site, ADAPTERS, 65536)
    if raw is None: return {}, None
    value = json.loads(raw)
    require(isinstance(value, dict) and set(value) == {"schema", "adapters"} and value["schema"] == 1 and isinstance(value["adapters"], list) and len(value["adapters"]) <= 500,
            "Ungültiges Adaptermanifest.")
    records = {}
    for entry in value["adapters"]:
        require(isinstance(entry, dict) and set(entry) in ({"path", "kind", "reason"}, {"path", "kind", "reason", "blob"}), "Ungültiger Adapter.")
        path, kind, reason = entry["path"], entry["kind"], entry["reason"]
        require(isinstance(path, str) and path not in records and isinstance(reason, str) and 10 <= len(reason) <= 500, "Ungültiger Adapterpfad.")
        locked = isinstance(entry.get("blob"), str) and SHA.fullmatch(entry["blob"])
        require((kind == "site-artwork" and guard.ARTWORK.fullmatch(path) and ((path.endswith(".svg") and locked) or (not path.endswith(".svg") and "blob" not in entry)))
                or (kind == "retired-site-code" and guard.RETIRED.fullmatch(path) and locked), "Adapterart nicht zulässig.")
        data = regular_bytes(site, path, MAX_FILE)
        require(data is not None and (not locked or blob_digest(data) == entry["blob"]), "Adapter fehlt oder weicht ab.")
        records[path] = digest(data)
    return records, digest(raw)



def site_program_path(path, kind):
    """Explicit retained program paths, never a wildcard or a new execution route."""
    if not isinstance(path, str) or not isinstance(kind, str) or len(path) > 400:
        return False
    parts = PurePosixPath(path).parts
    if not parts or PurePosixPath(path).as_posix() != path or any(not SAFE_SITE_PART.fullmatch(x) or x.endswith(".") for x in parts):
        return False
    if any(x.casefold() in SITE_RESERVED or x.split(".",1)[0].casefold() in SITE_WINDOWS_RESERVED for x in parts[1:]):
        return False
    suffix = PurePosixPath(path).suffix
    if kind == "legacy-entry":
        return (re.fullmatch(r"public/[0-9]{4}/[0-9]{2}/[0-9]{2}/[a-z0-9][a-z0-9_-]*/index\.php", path) is not None
                or re.fullmatch(r"public/[a-z0-9][a-z0-9_-]*/index\.php", path) is not None)
    if kind == "application-entry":
        return (re.fullmatch(r"public/[a-z0-9][a-z0-9_-]*\.php", path) is not None
                and not parts[-1].startswith(("admin", "api", "owner", "login", "logout", "mcp", "bootstrap", "health", "ready"))) or (
                    len(parts) >= 4 and parts[:2] == ("public", "projekte") and suffix == ".php")
    if kind == "application-asset":
        return len(parts) >= 3 and parts[:2] == ("public", "assets") and suffix in SITE_STATIC_SUFFIXES or (
            len(parts) >= 4 and parts[:2] == ("public", "projekte") and suffix in SITE_STATIC_SUFFIXES)
    if kind == "application-code":
        # Narrow non-webroot program directories. No runtime stores, secrets,
        # dotenv, database files or configuration manifests can be classified.
        return suffix in {".php", ".css", ".js", ".svg", ".txt", ".md"} and (
            len(parts) >= 2 and parts[0] == "site-app" or len(parts) >= 4 and parts[0] == "projects" and parts[2] == "app")
    return False


def site_program_json(raw):
    def unique(pairs):
        value = {}
        for key, entry in pairs:
            require(key not in value, "Doppelter Schlüssel im standorteigenen Programmmanifest oder seiner Registrierung.")
            value[key] = entry
        return value
    return json.loads(raw, object_pairs_hook=unique)


def site_program_private_mode(site, path):
    info = safe(site, path).stat()
    mode = stat.S_IMODE(info.st_mode)
    require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1 and mode <= 0o777
            and (os.name == "nt" or mode & 0o077 == 0), "Standorteigene Programmfreigabe muss privat sein: " + path)
    return mode


def site_program_records(site):
    raw = regular_bytes(site, SITE_PROGRAM, 512 * 1024)
    if raw is None:
        return None
    manifest_mode = site_program_private_mode(site, SITE_PROGRAM)
    document = site_program_json(raw)
    require(isinstance(document, dict) and set(document) == {"schema", "site_id", "files"} and type(document["schema"]) is int and document["schema"] == 1
            and isinstance(document["site_id"], str) and SITE_ID.fullmatch(document["site_id"])
            and isinstance(document["files"], list) and 0 < len(document["files"]) <= 2000,
            "Ungültiges Manifest für standorteigene Programmdateien.")
    config = regular_bytes(site, SITE_CONFIG, 65536)
    parsed_config = site_program_json(config) if config is not None else None
    require(isinstance(parsed_config, dict) and parsed_config.get("site_id") == document["site_id"],
            "Standorteigenes Programmmanifest gehört nicht zu dieser Installation.")
    records, folded, authorities, total = {}, set(), {}, 0
    def authority(path, key):
        if path not in authorities:
            raw_registry = regular_bytes(site, path, 262144)
            registry = site_program_json(raw_registry) if raw_registry is not None else None
            require(isinstance(registry, dict) and type(registry.get("schema_version")) is int and registry.get("schema_version") == 1
                    and registry.get("site_id") == document["site_id"] and isinstance(registry.get(key), list)
                    and len(registry[key]) <= 64 and all(isinstance(x, dict) for x in registry[key]),
                    "Standorteigene Anwendungs-/Projektregistrierung fehlt oder ist ungültig.")
            authorities[path] = ({"sha256": digest(raw_registry), "mode": site_program_private_mode(site, path)}, registry[key])
        return authorities[path][1]
    for entry in document["files"]:
        require(isinstance(entry, dict) and set(entry) == {"path", "kind", "sha256"}
                and site_program_path(entry["path"], entry["kind"]) and isinstance(entry["sha256"], str)
                and HASH.fullmatch(entry["sha256"]), "Unzulässiger standorteigener Programmdateieintrag.")
        path = entry["path"]
        require(path.casefold() not in folded, "Doppelter standorteigener Programmpfad.")
        folded.add(path.casefold())
        parts = PurePosixPath(path).parts
        if entry["kind"] == "application-entry" and len(parts) == 2:
            matches = [x for x in authority(APPLICATION_REGISTRY, "applications") if x.get("kind") == "adapter" and x.get("route") == "/" + parts[-1]]
            require(len(matches) == 1 and matches[0].get("sha256") == entry["sha256"],
                    "Anwendungs-Einstieg stimmt nicht mit der privaten Freigabe überein: " + path)
        project_id = parts[2] if parts[:2] == ("public", "projekte") else parts[1] if parts[0] == "projects" else None
        if project_id is not None:
            require(re.fullmatch(r"[a-z][a-z0-9-]{0,62}", project_id) is not None, "Ungültiger Projektpfad.")
            matches = [x for x in authority(PROJECT_REGISTRY, "projects") if x.get("id") == project_id]
            require(len(matches) == 1 and matches[0].get("source_type", "git") in ("git", "local-package"),
                    "Projektpfad stimmt nicht mit der privaten lokalen Projektfreigabe überein: " + path)
        actual = safe(site, path)
        require(actual.is_file() and actual.stat().st_nlink == 1, "Standorteigene Programmdatei fehlt oder ist verknüpft: " + path)
        total += actual.stat().st_size
        require(total <= MAX_TOTAL, "Standorteigenes Programm überschreitet das Prüfgrößenlimit.")
        data = regular_bytes(site, path)
        require(data is not None and digest(data) == entry["sha256"] and actual.stat().st_nlink == 1,
                "Standorteigene Programmdatei fehlt oder weicht ab: " + path)
        mode = stat.S_IMODE(actual.stat().st_mode)
        require(mode <= 0o777, "Standorteigene Programmdatei hat unzulässigen Sondermodus: " + path)
        records[path] = {"kind": entry["kind"], "sha256": entry["sha256"], "mode": mode}
    return {"manifest": digest(raw), "manifest_mode": manifest_mode, "site_id": document["site_id"], "files": records,
            "authorities": {p: value[0] for p, value in authorities.items()}}


def site_program_hashes(record):
    return {} if record is None else {p: v["sha256"] for p, v in record["files"].items()}


def ensure_disjoint(a, b):
    left, right = ({p.casefold() for p in values} for values in (a, b))
    if left & right: return False
    def ancestors(paths):
        return {parent.as_posix() for path in paths for parent in PurePosixPath(path).parents}
    return not (left & ancestors(right) or right & ancestors(left))


def host_control_records(site, paths):
    # No wildcard or editable allowlist. These are unrelated host controls, not
    # program files. Explicitly named files must exist; only their raw hashes
    # enter the plan, never their bytes or a normalization candidate.
    require(isinstance(paths, (tuple, list, set, frozenset)) and all(isinstance(p, str) for p in paths),
            "Ungültige Liste geschützter Hostkontrollen.")
    requested = set(paths)
    require(len(requested) == len(paths) and requested <= HOST_CONTROL_PATHS,
            "Nur die fest definierten Hostkontrollen dürfen ausdrücklich geschützt werden.")
    records = {}
    for path in sorted(requested):
        data = regular_bytes(site, path, 65536)
        require(data is not None, "Ausdrücklich geschützte Hostkontrolle fehlt: " + path)
        records[path] = digest(data)
    return records


def plan_protected_records(site, plan):
    adapters, adapter_hash = adapter_records(site)
    require((adapters, adapter_hash) == (plan["adapters"], plan["adapter_manifest"]), "Adapter oder Manifest wurden geändert.")
    expected_controls = plan.get("host_controls", {})
    controls = host_control_records(site, tuple(expected_controls))
    require(controls == expected_controls, "Geschützte Hostkontrolle wurde geändert.")
    owned = site_program_records(site)
    require(owned == plan.get("site_owned_program"), "Standorteigenes Programmmanifest oder Programmdateien wurden geändert.")
    return {**adapters, **controls, **site_program_hashes(owned)}


def actual_program_paths(site, include_tools=False):
    result = set()
    for prefix in ("core", "public"):
        folder = safe(site, prefix)
        require(folder.is_dir(), "Programmverzeichnis fehlt.")
        def denied(error): raise error
        for directory, dirs, files in os.walk(folder, followlinks=False, onerror=denied):
            for name in dirs + files:
                path = Path(directory) / name
                require(not linked(path), "Verknüpfung im Programmbaum.")
            for name in files:
                path = Path(directory) / name
                require(path.is_file(), "Nicht reguläre Programmdatei.")
                result.add(path.relative_to(site).as_posix())
    if include_tools:
        folder = safe(site, "tools")
        if folder.exists():
            require(folder.is_dir(), "Neutraler Werkzeugpfad ist kein Verzeichnis.")
            # Only the builder's exact neutral tool allowlist is managed. Project tools may coexist.
            for path in folder.iterdir():
                relative = "tools/" + path.name
                if not program_path(relative): continue
                require(not linked(path) and path.is_file(), "Nicht reguläres neutrales Werkzeug: " + relative)
                result.add(relative)
    return result


def entry_info(repo, tree):
    # Batch Git object reads to keep scheduled checks practical even on Windows.
    objects = sorted({entry["oid"] for entry in tree.values()})
    request = ("\n".join(objects) + "\n").encode()
    headers = git(repo, "cat-file", "--batch-check", input_data=request).decode().splitlines()
    sizes = {}
    require(len(headers) == len(objects), "Unvollständige Git-Objektliste.")
    for oid, header in zip(objects, headers):
        fields = header.split()
        require(len(fields) == 3 and fields[0] == oid and fields[1] == "blob", "Ungültiges Git-Objekt.")
        sizes[oid] = int(fields[2]); require(0 <= sizes[oid] <= MAX_FILE, "Programmdatei zu groß.")
    require(sum(sizes[e["oid"]] for e in tree.values()) <= MAX_TOTAL, "Core-Distribution zu groß.")
    raw = git(repo, "cat-file", "--batch", input_data=request)
    position = 0; hashes = {}
    for oid in objects:
        end = raw.find(b"\n", position)
        require(end >= 0 and raw[position:end].decode().split() == [oid, "blob", str(sizes[oid])], "Ungültiger Git-Blobheader.")
        start = end + 1; position = start + sizes[oid]
        data = raw[start:position]
        require(raw[position:position + 1] == b"\n" and len(data) == sizes[oid] and blob_digest(data) == oid, "Git-Blobprüfung fehlgeschlagen.")
        position += 1; hashes[oid] = digest(data)
    require(position == len(raw), "Unerwartete Git-Objektdaten.")
    return {path: {"sha256": hashes[entry["oid"]], "bytes": sizes[entry["oid"]], "mode": entry["mode"]} for path, entry in sorted(tree.items())}


def verify_site(site, expected, adapters, related=None):
    related = related or {}
    paths = actual_program_paths(site, any(p.startswith("tools/") for p in set(expected) | set(related)))
    managed = set(expected) - MANIFESTS
    require(not set(adapters) & (managed | (set(related) - MANIFESTS)), "Core kollidiert mit projektspezifischem Adapter.")
    scanned_adapters = {p for p in adapters if p.startswith(("core/", "public/", "tools/"))}
    require(paths == managed | scanned_adapters, "Unklassifizierte, fehlende oder zusätzliche Programmdateien; keine automatische Übernahme.")
    for path, info in expected.items():
        data = regular_bytes(site, path)
        require(data is not None and len(data) == info["bytes"] and digest(data) == info["sha256"], "Lokale Programmdatei weicht vom Pin ab: " + path)
    for path, sha in adapters.items():
        require(digest(regular_bytes(site, path)) == sha, "Adapter geändert: " + path)


def info(data, mode="100644"):
    return {"sha256": digest(data), "bytes": len(data), "mode": mode}


def program_document(commit, entries):
    """Exactly the public builder's program manifest, never project content or adapters."""
    return {"format": "hybrid-cms-split-program", "source_commit": commit, "schema_version": SCHEMA,
            "files": {path: {"sha256": entry["sha256"], "bytes": entry["bytes"]}
                      for path, entry in sorted(entries.items()) if path not in MANIFESTS}}


def program_document_bytes(commit, entries):
    return (json.dumps(program_document(commit, entries), indent=2) + "\n").encode("utf-8")


def verified_program_manifest(site, repo, installed_commit, current_tree):
    raw = regular_bytes(site, PROGRAM_MANIFEST)
    if raw is None: return None, current_tree
    value = json.loads(raw)
    require(isinstance(value, dict) and set(value) == {"format", "source_commit", "schema_version", "files"}
            and isinstance(value.get("source_commit"), str) and SHA.fullmatch(value["source_commit"]),
            "Ungültiges Split-Programmanifest.")
    pinned = value["source_commit"]
    require(git(repo, "rev-parse", pinned + "^{commit}").decode().strip() == pinned,
            "Programmanifest-Pin ist nicht aus der festen Quelle verfügbar.")
    try: git(repo, "merge-base", "--is-ancestor", pinned, installed_commit)
    except subprocess.CalledProcessError as error: raise ValueError("Programmanifest gehört nicht zum installierten Core-Verlauf.") from error
    # New project-only releases attest exact core/public, not unrelated project tools.
    # Older neutral distributions continue to attest their complete neutral tool set.
    require(isinstance(value.get("files"), dict), "Ungültige Programmanifest-Dateiliste.")
    full_tree = upstream_tree(repo, pinned, include_tools=True)
    project_only = not any(p.startswith("tools/") for p in value["files"]) and builder.CORE_RELEASE in full_tree
    pinned_tree = {p:e for p,e in full_tree.items() if not p.startswith("tools/")} if project_only else full_tree
    require(value == program_document(pinned, entry_info(repo, pinned_tree)),
            "Programmanifest stimmt nicht mit dem gepinnten öffentlichen Core überein.")
    # Earlier updaters only managed core/public. If the optional manifest is stale, all old tools
    # must independently match either their earlier manifest pin or current release pin.
    # This permits recovery of a previously valid stale manifest without accepting unknown bytes.
    actual_tree = {path: entry for path, entry in current_tree.items() if not path.startswith("tools/")}
    for path in sorted({p for p in set(pinned_tree) | set(current_tree) if p.startswith("tools/")}):
        data = regular_bytes(site, path)
        candidates = [pinned_tree.get(path), current_tree.get(path)]
        if data is None:
            require(None in candidates, "Neutrales Werkzeug fehlt: " + path)
            continue
        actual = next((entry for entry in candidates if entry is not None and blob_digest(data) == entry["oid"]), None)
        require(actual is not None, "Lokales neutrales Werkzeug weicht von beiden verifizierten Pins ab: " + path)
        actual_tree[path] = actual
    return raw, actual_tree


def check_design_compatibility(repo, before, after):
    # Existing theme identities/defaults and option contracts cannot disappear or change
    # silently in the automated path. Core CSS can improve, site overrides remain untouched.
    theme_manifest = re.compile(r"core/themes/[a-z0-9-]+/manifest\.json")
    for path in sorted(p for p in before if theme_manifest.fullmatch(p)):
        require(path in after, "Installierbares Theme entfällt: getrennte Gestaltungsprüfung erforderlich.")
        if before[path] == after[path]: continue
        old = json.loads(object_bytes(repo, before[path])); new = json.loads(object_bytes(repo, after[path]))
        require(isinstance(old, dict) and isinstance(new, dict) and old.get("id") == new.get("id") and old.get("schema") == new.get("schema"),
                "Theme-Manifestformat geändert: getrennte Gestaltungsprüfung erforderlich.")
        old_schema, new_schema = old.get("config_schema"), new.get("config_schema")
        require(isinstance(old_schema, dict) and isinstance(new_schema, dict), "Theme-Schema fehlt.")
        for key, definition in old_schema.items():
            target = new_schema.get(key)
            require(isinstance(definition, dict) and isinstance(target, dict), "Bisherige Theme-Option entfällt: " + key)
            # Labels may be improved; all other existing validation/display contracts are retained.
            previous = {k:v for k,v in definition.items() if k not in ("label", "choices")}
            current = {k:v for k,v in target.items() if k not in ("label", "choices")}
            require(previous == current, "Theme-Standard oder Validierungsvertrag geändert: " + key)
            if "choices" in definition:
                require(isinstance(definition["choices"], dict) and isinstance(target.get("choices"), dict)
                        and set(definition["choices"]) <= set(target["choices"]), "Bisherige Theme-Variante entfällt: " + key)
    require(not any(p.startswith("public/") and p.endswith(".php") and p not in after for p in before),
            "Öffentlicher Programmeinstieg entfällt: getrennte Prüfung erforderlich.")

def crlf_source_path(path):
    return path.startswith(("core/", "public/")) and program_path(path) and PurePosixPath(path).suffix in CRLF_TEXT_SUFFIXES


def canonical_crlf_bytes(path, raw):
    require(crlf_source_path(path), "CRLF-Ausnahme ist für diese Programmdatei nicht zulässig: " + path)
    try:
        decoded = raw.decode("utf-8", errors="strict")
    except UnicodeError as error:
        raise ValueError("CRLF-Ausnahme erfordert gültigen UTF-8-Text: " + path) from error
    require(re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f]", decoded) is None,
            "CRLF-Ausnahme akzeptiert keine binären Steuerzeichen: " + path)
    normalized = raw.replace(b"\r\n", b"\n")
    require(normalized != raw and b"\r" not in normalized,
            "CRLF-Ausnahme erlaubt ausschließlich CRLF-Zeilenenden ohne einzelnes CR: " + path)
    return normalized


def preserve_crlf_sources(site, repo, before_tree, old_files):
    # Only exact managed paths, compared against independently verified Git
    # objects from the installed pin. Keep raw source bytes as rollback material.
    normalizations, raw_overrides = {}, {}
    raw_total = sum(record["bytes"] for record in old_files.values())
    for path, entry in sorted(before_tree.items()):
        pinned_info = old_files[path]
        raw = regular_bytes(site, path)
        require(raw is not None, "Lokale Programmdatei fehlt: " + path)
        actual = info(raw, pinned_info["mode"])
        if actual == pinned_info:
            continue
        normalized = canonical_crlf_bytes(path, raw)
        pinned = object_bytes(repo, entry)
        require(normalized == pinned and info(pinned, pinned_info["mode"]) == pinned_info,
                "Lokale Programmdatei unterscheidet sich nicht nur durch CRLF vom verifizierten Pin: " + path)
        raw_total += actual["bytes"] - pinned_info["bytes"]
        require(raw_total <= MAX_TOTAL, "Rohdaten der installierten Core-Distribution zu groß.")
        normalizations[path] = {**pinned_info, "git_blob": entry["oid"]}
        raw_overrides[path] = raw
        old_files[path] = actual
    return normalizations, raw_overrides


def preserve_public_host_policy(site, repo, before_tree, after_tree, old_files, new_files, expected_hash):
    """Keep the operator-verified host policy without ever staging or normalizing it."""
    if expected_hash is None:
        return None
    require(isinstance(expected_hash, str) and HASH.fullmatch(expected_hash),
            "Eine bestätigte SHA-256 der vorhandenen öffentlichen Hostrichtlinie ist erforderlich.")
    path = PUBLIC_HOST_POLICY
    old, new = before_tree.get(path), after_tree.get(path)
    require(old is not None and old == new,
            "Die gepinnte öffentliche .htaccess änderte sich; die Hostrichtlinie muss getrennt geprüft werden.")
    canonical = old_files[path]
    require(canonical == new_files[path] and canonical == info(object_bytes(repo, old), old["mode"]),
            "Neutrale .htaccess stimmt nicht mit dem bestätigten Git-Blob überein.")
    raw = regular_bytes(site, path, 65536)
    require(raw is not None and len(raw) > 0 and digest(raw) == expected_hash,
            "Öffentliche Hostrichtlinie fehlt oder ihr bestätigter Rohhash weicht ab.")
    raw_info = info(raw, old["mode"])
    require(raw_info != canonical, "Die vorhandene .htaccess ist bereits neutral; bitte den strikten Standardpfad verwenden.")
    old_files[path] = raw_info
    new_files[path] = raw_info
    return {"canonical": canonical, "git_blob": old["oid"], "raw": raw_info}


def plans(site, repo, target, *, allow_crlf=False, preserve_host_controls=(), preserve_public_policy=None):
    site = root_path(site)
    pin_bytes, pin = read_pin(site)
    old = pin["coreSourceCommit"]
    require(git(repo, "rev-parse", old + "^{commit}").decode().strip() == old, "Installierter Core-Pin nicht im festen öffentlichen Main verfügbar.")
    try: git(repo, "merge-base", "--is-ancestor", old, target)
    except subprocess.CalledProcessError as error: raise ValueError("Core-Ziel ist kein Nachfolger des installierten Pins.") from error
    prior_program = regular_bytes(site, PROGRAM_MANIFEST)
    include_tools = False
    if prior_program is not None:
        previous = json.loads(prior_program)
        require(isinstance(previous, dict) and isinstance(previous.get("files"), dict), "Ungültige Programmanifest-Dateiliste.")
        include_tools = any(p.startswith("tools/") for p in previous["files"])
    before_tree, after_tree = upstream_tree(repo, old, include_tools), upstream_tree(repo, target, include_tools)
    old_program_bytes, before_tree = verified_program_manifest(site, repo, old, before_tree)
    # No database schema/migration changes in this automatic path. Requires a separate tested migration.
    schema_paths = lambda tree: {path: entry for path, entry in tree.items() if path.startswith("core/database/schema/")}
    require(schema_paths(before_tree) == schema_paths(after_tree), "Änderung der Datenbankschemata: getrennte Migration erforderlich.")
    check_design_compatibility(repo, before_tree, after_tree)
    old_files = entry_info(repo, before_tree)
    new_files = dict(old_files) if before_tree == after_tree else entry_info(repo, after_tree)
    old_files[MANIFEST] = info(pin_bytes)
    old_version_entry = before_tree.get(builder.CORE_RELEASE)
    target_version_entry = after_tree.get(builder.CORE_RELEASE)
    old_version = builder.source_release_version(object_bytes(repo, old_version_entry) if old_version_entry else None)
    target_version = builder.source_release_version(object_bytes(repo, target_version_entry) if target_version_entry else None)
    if old_version is not None:
        require(pin["coreVersion"] == old_version, "Installierte Core-Version weicht von exakt gepinnten Release-Metadaten ab.")
    # With no actual release change preserve the exact original bytes.
    new_pin = dict(pin); new_pin["coreSourceCommit"] = target
    if old != target: new_pin["coreVersion"] = target_version  # Exact target commit declaration, never invented.
    next_bytes = pin_bytes if old == target else (json.dumps(new_pin, ensure_ascii=False, indent=2) + "\n").encode()
    new_files[MANIFEST] = info(next_bytes)
    before_metadata, after_metadata = {MANIFEST: pin_bytes}, {MANIFEST: next_bytes}
    if old_program_bytes is not None:
        old_files[PROGRAM_MANIFEST] = info(old_program_bytes)
        before_metadata[PROGRAM_MANIFEST] = old_program_bytes
    if old_program_bytes is not None or target_version is not None:
        next_program = program_document_bytes(target, new_files)
        if old_program_bytes is not None and json.loads(old_program_bytes) == json.loads(next_program): next_program = old_program_bytes
        new_files[PROGRAM_MANIFEST] = info(next_program)
        after_metadata[PROGRAM_MANIFEST] = next_program
    adapters, adapter_digest = adapter_records(site)
    controls = host_control_records(site, preserve_host_controls)
    require(not set(controls) & (set(adapters) | set(old_files) | set(new_files)),
            "Geschützte Hostkontrolle kollidiert mit einem verifizierten Programm- oder Adapterpfad.")
    owned = site_program_records(site)
    owned_hashes = site_program_hashes(owned)
    require(ensure_disjoint(owned_hashes, set(adapters) | set(controls) | set(old_files) | set(new_files)),
            "Standorteigenes Programm kollidiert mit Core, Hostkontrolle oder registriertem Adapter.")
    protected = {**adapters, **controls, **owned_hashes}
    require(not set(new_files) & set(protected), "Neuer Core-Pfad kollidiert mit Standortadapter oder Hostkontrolle.")
    # The program manifest continues to attest canonical upstream bytes.  The
    # separately confirmed raw host policy is the unchanged on-disk exception.
    public_policy = preserve_public_host_policy(site, repo, before_tree, after_tree, old_files, new_files, preserve_public_policy)
    normalizations = {}
    if allow_crlf:
        normalizations, raw_overrides = preserve_crlf_sources(site, repo, before_tree, old_files)
        before_metadata.update(raw_overrides)
    verify_site(site, old_files, protected, new_files)
    db_compatibility(site)
    changes = sorted(p for p in set(old_files) | set(new_files) if old_files.get(p) != new_files.get(p))
    plan = {"format": "hybrid-cms-split-core-update-v1", "site_root": str(site), "source": SOURCE, "ref": REF, "schema": SCHEMA,
            "before_commit": old, "target_commit": target, "before": old_files, "after": new_files,
            "adapters": adapters, "adapter_manifest": adapter_digest, "changes": changes}
    if owned is not None:
        plan["site_owned_program"] = owned
    if allow_crlf:
        plan["crlf_normalizations"] = normalizations
    if controls:
        plan["host_controls"] = controls
    if public_policy is not None:
        plan["public_host_policy"] = public_policy
    plan["fingerprint"] = digest(canonical(plan))
    return plan, before_tree, after_tree, before_metadata, after_metadata


def atomic_write(path, data, mode=0o644):
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, name = tempfile.mkstemp(prefix=".core-update-", suffix=".tmp", dir=path.parent)
    temp = Path(name)
    try:
        with os.fdopen(fd, "wb") as handle:
            handle.write(data); handle.flush(); os.fsync(handle.fileno())
        os.chmod(temp, mode)
        os.replace(temp, path)
    finally:
        if temp.exists(): temp.unlink()


def write_bundle(site, repo, target, out, *, allow_crlf=False, preserve_host_controls=(), preserve_public_policy=None):
    plan, old_tree, new_tree, old_metadata, new_metadata = plans(
        site, repo, target, allow_crlf=allow_crlf, preserve_host_controls=preserve_host_controls, preserve_public_policy=preserve_public_policy)
    require(not out.exists() and not linked(out) and out.parent.is_dir() and not linked(out.parent), "Staging-Ziel muss neu sein.")
    out = out.absolute(); require(out.resolve() == out and not out.is_relative_to(site), "Staging muss außerhalb der Installation liegen.")
    require(int(subprocess.check_output(["php", "-n", "-r", "echo PHP_VERSION_ID;"], timeout=30).decode().strip()) >= 80300, "PHP 8.3 oder neuer ist für die Staging-Prüfung erforderlich.")
    # Stage in a new private sibling and expose a bundle only after all hashes,
    # PHP lint and the complete plan have been verified. A failed stage leaves
    # no misleading partially populated destination that an operator could reuse.
    stage = Path(tempfile.mkdtemp(prefix=".core-stage-", dir=out.parent))
    try:
        for side, tree, metadata in (("before", old_tree, old_metadata), ("after", new_tree, new_metadata)):
            (stage / side).mkdir(mode=0o700)
            for path in plan["changes"]:
                if path not in plan[side]: continue
                # Raw CRLF before-images are verified source bytes, not
                # regenerated from Git; rollback must restore them byte for byte.
                data = metadata[path] if path in metadata else object_bytes(repo, tree[path])
                expected = plan[side][path]
                require(digest(data) == expected["sha256"], "Staging-Datei weicht ab.")
                atomic_write(safe(stage / side, path), data, 0o600)
                if side == "after" and path.endswith(".php"):
                    subprocess.run(["php", "-n", "-l", str(safe(stage / side, path))], check=True, stdout=subprocess.DEVNULL, timeout=30)
        atomic_write(stage / "plan.json", canonical(plan) + b"\n", 0o600)
        if allow_crlf or preserve_host_controls or preserve_public_policy is not None:
            verify_staged(site, stage, plan["fingerprint"])
        else:
            verify_bundle(stage, plan["fingerprint"])
        require(not out.exists() and not linked(out), "Staging-Ziel wurde zwischenzeitlich angelegt.")
        stage.rename(out)
    finally:
        # Only the private sibling created by mkdtemp in this call is removed.
        if stage.exists(): shutil.rmtree(stage)
    return plan


def verify_bundle(bundle, expected):
    bundle = root_path(bundle)
    raw = regular_bytes(bundle, "plan.json", MAX_FILE)
    require(raw is not None and isinstance(expected, str) and HASH.fullmatch(expected), "Bestätigter Planfingerprint erforderlich.")
    plan = json.loads(raw)
    require(isinstance(plan, dict) and plan.get("fingerprint") == expected and digest(canonical({k:v for k,v in plan.items() if k != "fingerprint"})) == expected,
            "Planfingerprint stimmt nicht überein.")
    require(plan["format"] == "hybrid-cms-split-core-update-v1" and plan["source"] == SOURCE and plan["ref"] == REF and plan["schema"] == SCHEMA, "Planformat nicht zulässig.")
    require(SHA.fullmatch(plan["before_commit"]) and SHA.fullmatch(plan["target_commit"]), "Ungültige Commit-ID.")
    before, after = plan["before"], plan["after"]
    require(isinstance(before, dict) and isinstance(after, dict) and MANIFEST in before and MANIFEST in after,
            "Unvollständige Dateilisten.")
    require(PROGRAM_MANIFEST not in before or PROGRAM_MANIFEST in after, "Programmanifest darf nicht entfernt werden.")
    if PROGRAM_MANIFEST in after and PROGRAM_MANIFEST not in before:
        require(builder.CORE_RELEASE in after and not any(p.startswith("tools/") for p in after),
                "Neue Programmanifest-Bescheinigung nur für exakt deklarierte Core-/Webroot-Releases.")
    require(not any(p.startswith("tools/") for p in set(before) | set(after)) or PROGRAM_MANIFEST in before, "Neutraler Werkzeugplan ohne Programmanifest.")
    require(plan["changes"] == sorted(p for p in set(before) | set(after) if before.get(p) != after.get(p)), "Änderungsliste stimmt nicht.")
    controls = plan.get("host_controls", {})
    require(isinstance(controls, dict) and set(controls) <= HOST_CONTROL_PATHS
            and all(isinstance(sha, str) and HASH.fullmatch(sha) for sha in controls.values())
            and not set(controls) & (set(before) | set(after) | set(plan["adapters"])),
            "Ungültige oder kollidierende geschützte Hostkontrollen im Plan.")
    owned = plan.get("site_owned_program")
    if owned is not None:
        require(isinstance(owned, dict) and set(owned) == {"manifest", "manifest_mode", "site_id", "files", "authorities"}
                and isinstance(owned["manifest"], str) and HASH.fullmatch(owned["manifest"])
                and type(owned["manifest_mode"]) is int and 0 <= owned["manifest_mode"] <= 0o777
                and isinstance(owned["site_id"], str) and SITE_ID.fullmatch(owned["site_id"])
                and isinstance(owned["authorities"], dict) and set(owned["authorities"]) <= {APPLICATION_REGISTRY, PROJECT_REGISTRY}
                and all(isinstance(v, dict) and set(v) == {"sha256", "mode"}
                        and isinstance(v["sha256"], str) and HASH.fullmatch(v["sha256"])
                        and type(v["mode"]) is int and 0 <= v["mode"] <= 0o777 for v in owned["authorities"].values())
                and isinstance(owned["files"], dict) and 0 < len(owned["files"]) <= 2000
                and all(isinstance(v, dict) and set(v) == {"kind", "sha256", "mode"}
                        and site_program_path(p, v["kind"]) and isinstance(v["sha256"], str) and HASH.fullmatch(v["sha256"])
                        and type(v["mode"]) is int and 0 <= v["mode"] <= 0o777 for p, v in owned["files"].items())
                and len({p.casefold() for p in owned["files"]}) == len(owned["files"])
                and ensure_disjoint(owned["files"], set(before) | set(after) | set(controls) | set(plan["adapters"])),
                "Ungültiger Nachweis für standorteigene Programmdateien im Plan.")
    normalizations = plan.get("crlf_normalizations", {})
    require(isinstance(normalizations, dict)
            and all(crlf_source_path(path) and path in before and path in plan["changes"] for path in normalizations),
            "Unzulässige CRLF-Ausnahme im Plan.")
    if "public_host_policy" in plan:
        policy = plan["public_host_policy"]
        path = PUBLIC_HOST_POLICY
        require(isinstance(policy, dict) and set(policy) == {"canonical", "git_blob", "raw"}
                and isinstance(policy["git_blob"], str) and SHA.fullmatch(policy["git_blob"])
                and isinstance(policy["canonical"], dict) and set(policy["canonical"]) == {"sha256", "bytes", "mode"}
                and isinstance(policy["canonical"]["sha256"], str) and HASH.fullmatch(policy["canonical"]["sha256"])
                and type(policy["canonical"]["bytes"]) is int and 0 <= policy["canonical"]["bytes"] <= MAX_FILE
                and policy["canonical"]["mode"] in ("100644", "100755")
                and isinstance(policy["raw"], dict) and set(policy["raw"]) == {"sha256", "bytes", "mode"}
                and isinstance(policy["raw"]["sha256"], str) and HASH.fullmatch(policy["raw"]["sha256"])
                and type(policy["raw"]["bytes"]) is int and 0 < policy["raw"]["bytes"] <= 65536
                and policy["raw"]["mode"] == policy["canonical"]["mode"] and policy["raw"] != policy["canonical"]
                and before.get(path) == after.get(path) == policy["raw"]
                and path not in plan["changes"] and path not in normalizations,
                "Ungültiger Nachweis für die unveränderte öffentliche Hostrichtlinie.")
        if PROGRAM_MANIFEST in plan["changes"]:
            raw_manifest = regular_bytes(root_path(safe(bundle, "after")), PROGRAM_MANIFEST)
            document = json.loads(raw_manifest) if raw_manifest is not None else None
            require(isinstance(document, dict) and document.get("source_commit") == plan["target_commit"]
                    and isinstance(document.get("files"), dict) and document["files"].get(path) == {
                        "sha256": policy["canonical"]["sha256"], "bytes": policy["canonical"]["bytes"]},
                    "Programmanifest darf eine abweichende Hostrichtlinie nicht als neutralen Core attestieren.")
    for side in ("before", "after"):
        side_root = root_path(safe(bundle, side))
        expected_paths = {path for path in plan[side] if path in plan["changes"]}
        actual_paths = set()
        for directory, dirs, files in os.walk(side_root, followlinks=False):
            for name in dirs + files:
                path = Path(directory) / name
                require(not linked(path), "Verknüpfung im Staging-Bundle.")
            for name in files:
                path = Path(directory) / name
                require(path.is_file(), "Nicht reguläre Staging-Datei.")
                actual_paths.add(path.relative_to(side_root).as_posix())
        require(actual_paths == expected_paths, "Staging-Dateiumfang stimmt nicht mit dem Plan überein.")
        for path, record in plan[side].items():
            require(program_path(path) and set(record) == {"sha256", "bytes", "mode"} and HASH.fullmatch(record["sha256"]) and type(record["bytes"]) is int and 0 <= record["bytes"] <= MAX_FILE and record["mode"] in ("100644", "100755"),
                    "Ungültiger Plan-Dateieintrag.")
            if path in plan["changes"]:
                data = regular_bytes(side_root, path)
                require(data is not None and info(data, record["mode"]) == record, "Staging-/Rollback-Datei fehlt oder wurde verändert.")
    for path, pinned in normalizations.items():
        require(isinstance(pinned, dict) and set(pinned) == {"sha256", "bytes", "mode", "git_blob"}
                and isinstance(pinned["git_blob"], str) and SHA.fullmatch(pinned["git_blob"])
                and pinned["mode"] == before[path]["mode"], "Ungültiger CRLF-Pin-Nachweis: " + path)
        raw_before = regular_bytes(root_path(safe(bundle, "before")), path)
        normalized = canonical_crlf_bytes(path, raw_before)
        require(info(normalized, pinned["mode"]) == {k:v for k,v in pinned.items() if k != "git_blob"}
                and blob_digest(normalized) == pinned["git_blob"],
                "CRLF-Rohdaten stimmen nicht mit dem bestätigten Pin-Nachweis überein: " + path)
    return plan


def verify_staged(site, bundle, expected):
    """Re-check the exact prepared plan and current installation, without writes."""
    site, bundle = root_path(site), root_path(bundle)
    plan = verify_bundle(bundle, expected)
    require(plan["site_root"] == str(site) and not bundle.is_relative_to(site), "Plan ist für eine andere Installation bestimmt.")
    require(not safe(bundle, "activation.json").exists(), "Dieses Bundle wurde bereits zur Aktivierung verwendet.")
    verify_site(site, plan["before"], plan_protected_records(site, plan), plan["after"])
    db_compatibility(site)
    return plan


@contextlib.contextmanager
def installation_lock(site):
    lock = safe(site, "private/state/.split-core-update.lock")
    require(lock.parent.is_dir(), "Privates Laufzeitverzeichnis fehlt.")
    with lock.open("a+b") as f:
        if os.name == "nt":
            import msvcrt
            if f.seek(0, 2) == 0: f.write(b"0"); f.flush()
            f.seek(0); msvcrt.locking(f.fileno(), msvcrt.LK_NBLCK, 1)
            try: yield
            finally: f.seek(0); msvcrt.locking(f.fileno(), msvcrt.LK_UNLCK, 1)
        else:
            import fcntl
            fcntl.flock(f.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
            try: yield
            finally: fcntl.flock(f.fileno(), fcntl.LOCK_UN)


def unchanged_or_partial(site, plan):
    before, after = plan["before"], plan["after"]
    protected = plan_protected_records(site, plan)
    paths = actual_program_paths(site, any(p.startswith("tools/") for p in set(before) | set(after)))
    require(paths <= ((set(before) | set(after)) - MANIFESTS) | set(protected), "Unbekannte Dateien im Programmbaum.")
    for path in set(before) | set(after):
        current = regular_bytes(site, path)
        sha = None if current is None else digest(current)
        allowed = {before.get(path, {}).get("sha256"), after.get(path, {}).get("sha256")}
        require(sha in allowed, "Abweichung außerhalb des Plans: " + path)


def prune_obsolete_program_dirs(site, plan, side):
    # A removed package must not leave an empty directory behind. Some runtime
    # scanners (notably the Theme catalog) require every directory to contain a
    # complete package. Only consider ancestor directories of exact managed
    # paths removed by this plan; keep every parent of a destination file or
    # registered site adapter, as well as the top-level program directories.
    retained = set(plan[side]) | set(plan["adapters"]) | set(plan.get("host_controls", {})) | set(site_program_hashes(plan.get("site_owned_program")))
    required = {parent for path in retained for parent in PurePosixPath(path).parents}
    candidates = {
        parent
        for path in plan["changes"] if path not in plan[side] and path not in MANIFESTS
        for parent in PurePosixPath(path).parents
        if len(parent.parts) > 1 and parent.parts[0] in ("core", "public", "tools")
    }
    for relative in sorted(candidates - required, key=lambda p: (-len(p.parts), p.as_posix())):
        directory = safe(site, relative.as_posix())
        if directory.exists():
            require(directory.is_dir(), "Programmverzeichnis ist kein reguläres Verzeichnis: " + relative.as_posix())
            # No recursive deletion, even if an unclassified directory appears
            # during the update. A nonempty obsolete directory blocks completion,
            # preserving all its contents for inspection and a resumed rollback.
            directory.rmdir()


def write_side(site, bundle, plan, side):
    def write_path(path):
        record = plan[side].get(path)
        current = safe(site, path)
        if record is None:
            if current.exists(): current.unlink()
        else:
            data = regular_bytes(bundle / side, path)
            require(data is not None and digest(data) == record["sha256"], "Datei hat sich seit der Prüfung verändert.")
            atomic_write(current, data, 0o755 if record["mode"] == "100755" else 0o644)

    # Neutral files and obsolete directory closure first; exact distribution
    # manifest next, authoritative release pin last. An interrupted or blocked
    # directory cleanup must not claim the destination release was installed.
    for path in sorted(p for p in plan["changes"] if p not in MANIFESTS):
        write_path(path)
    prune_obsolete_program_dirs(site, plan, side)
    for path in (PROGRAM_MANIFEST, MANIFEST):
        if path in plan["changes"]:
            write_path(path)


def activate(site, bundle, expected, rollback=False):
    site, bundle = root_path(site), root_path(bundle)
    plan = verify_bundle(bundle, expected)
    require(plan["site_root"] == str(site) and not bundle.is_relative_to(site), "Plan ist für eine andere Installation bestimmt.")
    if not plan["changes"]:
        if "crlf_normalizations" in plan or "host_controls" in plan or "public_host_policy" in plan:
            db_compatibility(site)
            verify_site(site, plan["before"], plan_protected_records(site, plan), plan["after"])
        return "already-current"
    journal = safe(bundle, "activation.json")
    with installation_lock(site):
        # Never restore unrelated or changed content. The bundle stores no private site records.
        db_compatibility(site)
        if rollback:
            raw = regular_bytes(bundle, "activation.json", 4096)
            require(raw is not None, "Kein aktiviertes oder unterbrochenes Update vorhanden.")
            state = json.loads(raw)
            require(state.get("fingerprint") == expected and state.get("state") in ("applying", "applied", "rollback-required"), "Keine rücksetzbare Aktivierung.")
            unchanged_or_partial(site, plan)
            write_side(site, bundle, plan, "before")
            verify_site(site, plan["before"], plan_protected_records(site, plan), plan["after"])
            atomic_write(journal, canonical({"fingerprint": expected, "state": "rolled-back"})+b"\n", 0o600)
            return "rolled-back"
        require(not journal.exists(), "Diese Aktivierung wurde bereits begonnen; Rücknahme oder neue Staging-Prüfung erforderlich.")
        verify_site(site, plan["before"], plan_protected_records(site, plan), plan["after"])
        atomic_write(journal, canonical({"fingerprint": expected, "state": "applying"})+b"\n", 0o600)
        try:
            write_side(site, bundle, plan, "after")
            verify_site(site, plan["after"], plan_protected_records(site, plan), plan["before"])
        except BaseException:
            try:
                unchanged_or_partial(site, plan)
                write_side(site, bundle, plan, "before")
                verify_site(site, plan["before"], plan_protected_records(site, plan), plan["after"])
                state = "rolled-back"
            except BaseException:
                state = "rollback-required"
            atomic_write(journal, canonical({"fingerprint": expected, "state": state})+b"\n", 0o600)
            raise
        atomic_write(journal, canonical({"fingerprint": expected, "state": "applied"})+b"\n", 0o600)
        return "applied"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("check", "stage", "verify-stage", "activate", "rollback"))
    parser.add_argument("site", type=Path)
    parser.add_argument("--bundle", type=Path)
    parser.add_argument("--expected-plan")
    parser.add_argument("--allow-crlf-normalization", action="store_true",
                        help="Nur check/stage: verwaltete UTF-8-Dateien mit ausschließlich verifizierter CRLF-Abweichung normalisieren.")
    parser.add_argument("--target-commit",
                        help="Nur check/stage: exakter älterer Commit innerhalb des verifizierten öffentlichen Main-Verlaufs.")
    parser.add_argument("--preserve-host-control", action="append", default=[], choices=sorted(HOST_CONTROL_PATHS),
                        help="Nur check/stage: eine der zwei fest definierten Hostkontrollen unverändert schützen.")
    parser.add_argument("--preserve-public-host-policy", metavar="SHA256",
                        help="Nur check/stage: exakt bestätigte abweichende public/.htaccess unverändert lassen, ausschließlich bei unverändertem Git-Blob.")
    parser.add_argument("--confirm-stopped", action="store_true", help="Betreiber bestätigt: Website, Worker und Dateischreibzugriffe sind vollständig gestoppt.")
    args = parser.parse_args()
    try:
        site = root_path(args.site)
        require(args.action in ("check", "stage") or
                (not args.allow_crlf_normalization and args.target_commit is None and not args.preserve_host_control and args.preserve_public_host_policy is None),
                "CRLF-Ausnahme, manueller Core-Zielcommit und Hostkontrollen sind nur bei check/stage zulässig.")
        if args.action == "verify-stage":
            require(args.bundle is not None and args.expected_plan is not None, "Bundle und bestätigter Fingerprint erforderlich.")
            plan = verify_staged(site, args.bundle, args.expected_plan)
            print(json.dumps({"status": "verified-stage", "target_commit": plan["target_commit"], "fingerprint": plan["fingerprint"], "changed_files": len(plan["changes"])}))
            return 0
        if args.action in ("activate", "rollback"):
            require(args.confirm_stopped and args.bundle is not None and args.expected_plan is not None,
                    "Aktivierung/Rücknahme nur bei gestoppter Website, privatem Bundle und bestätigtem Fingerprint.")
            print(json.dumps({"status": activate(site, args.bundle, args.expected_plan, args.action == "rollback")}))
            return 0
        with tempfile.TemporaryDirectory(prefix="hybrid-verified-core-") as temp:
            repo = Path(temp) / "source.git"
            target = manual_target(repo, fetch_public(repo), args.target_commit)
            options = {"allow_crlf": args.allow_crlf_normalization, "preserve_host_controls": args.preserve_host_control,
                       "preserve_public_policy": args.preserve_public_host_policy}
            plan = (write_bundle(site, repo, target, args.bundle, **options)
                    if args.action == "stage" and args.bundle is not None else plans(site, repo, target, **options)[0])
            require(args.action != "stage" or args.bundle is not None, "Staging-Ziel fehlt.")
        result = {"status": "update-available" if plan["changes"] else "current", "before_commit": plan["before_commit"],
                  "target_commit": plan["target_commit"], "fingerprint": plan["fingerprint"], "changes": plan["changes"]}
        if "crlf_normalizations" in plan:
            result["crlf_normalized_paths"] = sorted(plan["crlf_normalizations"])
        if "host_controls" in plan:
            result["preserved_host_controls"] = sorted(plan["host_controls"])
        if "site_owned_program" in plan:
            result["preserved_site_program_files"] = len(plan["site_owned_program"]["files"])
        if "public_host_policy" in plan:
            result["preserved_public_host_policy"] = {"path": PUBLIC_HOST_POLICY, "sha256": plan["public_host_policy"]["raw"]["sha256"]}
        print(json.dumps(result, ensure_ascii=False))
        return 0
    except (ValueError, OSError, subprocess.SubprocessError, sqlite3.Error) as error:
        print(json.dumps({"status":"blocked", "reason": str(error)}, ensure_ascii=False))
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
