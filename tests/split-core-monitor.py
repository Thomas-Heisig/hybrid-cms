#!/usr/bin/env python3
"""Offline multi-site monitor contract and isolation tests."""
from pathlib import Path
import importlib.util
import json
import os
import tempfile
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("monitor", ROOT / "tools/split-core-monitor.py")
monitor = importlib.util.module_from_spec(spec)
spec.loader.exec_module(monitor)


def refused(action):
    try: action()
    except (ValueError, OSError): return
    raise AssertionError("unsafe monitor configuration accepted")


with tempfile.TemporaryDirectory() as work:
    tmp = Path(work).resolve()
    owner = tmp / "private-operator"; owner.mkdir(mode=0o700)
    config = owner / "sites.json"
    first = tmp / "site-one"; first.mkdir()
    second = tmp / "site-two"; second.mkdir()
    missing = tmp / "not-installed"
    fixtures = {first: b"content #1", second: b"content #2"}
    for path, data in fixtures.items(): (path / "untouched").write_bytes(data)
    def configure(sites):
        config.write_text(json.dumps({"schema":1,"sites":{key: str(value) for key,value in sites.items()}}), encoding="utf-8")
        if os.name != "nt": config.chmod(0o600)
    configure({"one":first,"two":second,"missing":missing})
    op, roots = monitor.config(config)
    assert op == owner and roots == {"one":first,"two":second,"missing":missing}
    def plan(site, repo, target):
        if site == missing: raise ValueError(f"private details from {site}")
        return [{"before_commit":"1"*40 if site == first else target, "changes":["file"] if site == first else []}]
    with patch.object(monitor.update, "fetch_public", return_value="2"*40) as fetch, patch.object(monitor.update,"plans",side_effect=plan) as plans:
        report = monitor.report(roots)
        assert fetch.call_count == 1 and plans.call_count == 3
        assert report["sites"] == {"one":{"status":"update-available","installed_commit":"1"*40,"changed_files":1},"two":{"status":"current","installed_commit":"2"*40,"changed_files":0},"missing":{"status":"blocked","code":"site-check-failed"}}
        assert str(tmp) not in json.dumps(report)
    with patch.object(monitor.update, "fetch_public", side_effect=ValueError("private detail")), patch.object(monitor.update,"plans") as plans:
        error = monitor.report(roots)
        assert all(row == {"status":"blocked","code":"upstream-check-failed"} for row in error["sites"].values())
        assert plans.call_count == 0
    for path, data in fixtures.items(): assert (path / "untouched").read_bytes() == data and len(list(path.iterdir())) == 1
    configure({"one":first,"duplicate":first}); refused(lambda: monitor.config(config))
    child = first / "nested"; child.mkdir()
    configure({"one": first,"nested":child}); refused(lambda: monitor.config(config))
    configure({"one":owner}); refused(lambda: monitor.config(config))
    configure({"one":Path("relative")}); refused(lambda: monitor.config(config))
    configure({"one":first})
    with monitor.operator_lock(owner): refused(lambda: monitor.operator_lock(owner).__enter__())
    with patch.object(monitor,"report",return_value=report), patch("sys.argv", ["monitor",str(config)]):
        assert monitor.main() == 2
        assert json.loads((owner / "status.json").read_text(encoding="utf-8"))["sites"] == report["sites"]
        if os.name != "nt": assert (owner / "status.json").stat().st_mode & 0o077 == 0
print("Split core monitor: one upstream fetch, independent sites, blocked states, private status, no site writes, duplicate/overlap and lock checks passed")
