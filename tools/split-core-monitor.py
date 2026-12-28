#!/usr/bin/env python3
"""Read-only periodic update checks of independently installed Split-CMS sites."""
from __future__ import annotations

import argparse
import contextlib
from datetime import datetime, timezone
import importlib.util
import json
import os
from pathlib import Path
import re
import sqlite3
import subprocess
import tempfile

spec = importlib.util.spec_from_file_location("split_core_update", Path(__file__).with_name("split-core-update.py"))
update = importlib.util.module_from_spec(spec)
spec.loader.exec_module(update)

LABEL = re.compile(r"[a-z0-9][a-z0-9-]{0,62}")
FAILURES = (ValueError, OSError, subprocess.SubprocessError, sqlite3.Error)


def utc_now():
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def config(path):
    """The trusted operator supplies private, absolute directories; never a web request."""
    path = path.absolute()
    update.require(path.name not in ("status.json", ".monitor.lock"), "Reserved monitor filename.")
    operator = update.root_path(path.parent)
    update.require(path == path.resolve() and not update.linked(path) and path.is_file(), "Unsafe operator configuration.")
    if os.name != "nt":
        update.require(operator.stat().st_mode & 0o077 == 0 and path.stat().st_mode & 0o077 == 0, "Operator directory and configuration must be private (0700/0600).")
    raw = update.regular_bytes(operator, path.name, 16 * 1024)
    update.require(raw is not None, "Missing operator configuration.")
    document = json.loads(raw)
    update.require(isinstance(document, dict) and set(document) == {"schema", "sites"} and type(document["schema"]) is int and document["schema"] == 1, "Invalid operator configuration.")
    sites = document["sites"]
    update.require(isinstance(sites, dict) and 1 <= len(sites) <= 16, "Configure one to sixteen distinct sites.")
    roots = {}
    for label, root in sites.items():
        update.require(LABEL.fullmatch(label) and isinstance(root, str) and Path(root).is_absolute(), "Invalid site label or root.")
        site = Path(root).absolute()
        update.require(site == site.resolve() and not update.linked(site), "Site root must not use a symbolic link.")
        update.require(not site.is_relative_to(operator) and not operator.is_relative_to(site), "Site and operator directory must be separate.")
        update.require(all(not site.is_relative_to(other) and not other.is_relative_to(site) for other in roots.values()), "Duplicate or overlapping site roots.")
        roots[label] = site
    return operator, roots


@contextlib.contextmanager
def operator_lock(operator):
    lock = update.safe(operator, ".monitor.lock")
    update.require(not lock.exists() or lock.is_file(), "Invalid monitor lock.")
    with lock.open("a+b") as f:
        if os.name == "nt":
            import msvcrt
            if f.seek(0, 2) == 0:
                f.write(b"0"); f.flush()
            f.seek(0); msvcrt.locking(f.fileno(), msvcrt.LK_NBLCK, 1)
            try: yield
            finally: f.seek(0); msvcrt.locking(f.fileno(), msvcrt.LK_UNLCK, 1)
        else:
            import fcntl
            fcntl.flock(f.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
            try: yield
            finally: fcntl.flock(f.fileno(), fcntl.LOCK_UN)


def report(roots):
    """Fetch only the fixed public upstream once then validate each site independently."""
    result = {"format": "hybrid-cms-split-monitor-v1", "checked_at": utc_now(),
              "source": update.SOURCE, "ref": update.REF, "target_commit": None, "sites": {}}
    with tempfile.TemporaryDirectory(prefix="hybrid-core-monitor-") as temp:
        repo = Path(temp) / "source.git"
        try:
            target = update.fetch_public(repo)
            result["target_commit"] = target
        except FAILURES:
            result["sites"] = {label: {"status": "blocked", "code": "upstream-check-failed"} for label in roots}
            return result
        for label, site in roots.items():
            try:
                plan = update.plans(site, repo, target)[0]
                result["sites"][label] = {"status": "update-available" if plan["changes"] else "current",
                    "installed_commit": plan["before_commit"], "changed_files": len(plan["changes"])}
            except FAILURES:
                # No private paths, adapter names, individual filenames or secrets in the status.
                result["sites"][label] = {"status": "blocked", "code": "site-check-failed"}
    result["finished_at"] = utc_now()
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("config", type=Path, help="Trusted operator JSON outside every installation and document root")
    args = parser.parse_args()
    try:
        operator, roots = config(args.config)
        with operator_lock(operator):
            out = update.safe(operator, "status.json")
            update.require(out != args.config.absolute() and (not out.exists() or out.is_file()), "Unsafe status target.")
            result = report(roots)
            result.setdefault("finished_at", utc_now())
            update.atomic_write(out, update.canonical(result) + b"\n", 0o600)
        print(json.dumps(result, ensure_ascii=False))
        return 2 if any(site["status"] == "blocked" for site in result["sites"].values()) else 0
    except FAILURES:
        # Fatal config/lock problems must not masquerade as an up-to-date site.
        print(json.dumps({"status":"blocked", "code":"monitor-config-or-lock-failed"}))
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
