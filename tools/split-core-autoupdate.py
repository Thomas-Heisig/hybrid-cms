#!/usr/bin/env python3
"""Optional operator-side automatic Core release, verified backup and rollback.

No web request or unapproved Main head can execute this tool. Host lifecycle
hooks are installed and independently pinned by the administrator.
"""
from __future__ import annotations

import argparse
import importlib.util
import json
import os
from pathlib import Path
import re
import sqlite3
import subprocess
import sys
import tempfile

def module(name, filename):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(filename))
    result = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(result)
    return result

monitor = module("auto_monitor", "split-core-monitor.py")
update = monitor.update
FAILURES = (ValueError, OSError, subprocess.SubprocessError, sqlite3.Error)
LABEL = re.compile(r"[a-z0-9][a-z0-9-]{0,62}")
TERMINAL = {"applied", "rolled-back", "blocked-preflight"}
PENDING = {"prepared", "stopping", "stopped", "backing-up", "activating", "starting", "rollback-required"}

def config(path):
    path = path.absolute()
    operator = update.root_path(path.parent)
    update.require(path.name not in ("status.json", ".monitor.lock") and not update.linked(path) and path == path.resolve() and path.is_file(), "Unsafe operator configuration.")
    if os.name != "nt":
        update.require(operator.stat().st_mode & 0o077 == 0 and path.stat().st_mode & 0o077 == 0, "Operator directory and configuration must be private.")
    data = json.loads(update.regular_bytes(operator, path.name, 16384))
    update.require(isinstance(data, dict) and set(data) == {"schema", "site", "root", "mode", "approved", "hook", "encrypted_private_storage"} and type(data["schema"]) is int and data["schema"] == 1, "Invalid configuration.")
    update.require(isinstance(data["site"], str) and LABEL.fullmatch(data["site"]), "Invalid site label.")
    update.require(isinstance(data["root"], str) and Path(data["root"]).is_absolute(), "Root must be absolute.")
    site = update.root_path(Path(data["root"]))
    update.require(not site.is_relative_to(operator) and not operator.is_relative_to(site), "Site and operator must be separate.")
    update.require(data["mode"] in ("check", "stage", "apply"), "Invalid mode.")
    update.require(type(data["encrypted_private_storage"]) is bool, "Invalid storage attestation.")
    approved = data["approved"]
    if data["mode"] != "check":
        update.require(isinstance(approved, dict) and set(approved) == {"commit", "manifest_sha256"} and isinstance(approved["commit"], str) and update.SHA.fullmatch(approved["commit"]) and isinstance(approved["manifest_sha256"], str) and update.HASH.fullmatch(approved["manifest_sha256"]), "Exact release commit and independent SHA-256 approval required.")
    else:
        update.require(approved is None, "Check-only mode has no release approval.")
    hook = data["hook"]
    if data["mode"] == "apply":
        update.require(data["encrypted_private_storage"] is True, "Explicit private encrypted storage attestation required.")
        update.require(isinstance(hook, dict) and set(hook) == {"file", "sha256"} and isinstance(hook["file"], str) and re.fullmatch(r"[a-zA-Z0-9_-]+\.py", hook["file"]) and isinstance(hook["sha256"], str) and update.HASH.fullmatch(hook["sha256"]), "Pinned private host hook required.")
        hook_bytes(operator, hook)
    else:
        update.require(hook is None, "No host hook in read-only/staging mode.")
    return operator, site, data

def hook_bytes(operator, hook):
    path = update.safe(operator, hook["file"])
    raw = update.regular_bytes(operator, hook["file"], 1024*1024)
    update.require(raw is not None and update.digest(raw) == hook["sha256"], "Host hook changed or absent.")
    if os.name != "nt": update.require(path.stat().st_mode & 0o077 == 0, "Host hook must be private.")
    return path

def host(operator, site, data, action, commit):
    # The locally installed hook is trusted operator code, NOT downloaded
    # program content. A nonzero exit, timeout or wrong receipt stops the run.
    path = hook_bytes(operator, data["hook"])
    command = [sys.executable, "-I", str(path), action, data["site"], str(site), commit]
    raw = subprocess.check_output(command, cwd=operator, stderr=subprocess.DEVNULL, timeout=300)
    update.require(len(raw) <= 8192, "Invalid host receipt.")
    receipt = json.loads(raw)
    update.require(receipt == {"ok": True, "site": data["site"], "action": action, "commit": commit}, "Host action not confirmed: " + action)

def backup(site, destination):
    # Existing verified CLI, invoked only after old Core matches the approved
    # upstream objects and the operator has confirmed all writers stopped.
    base = ["php", str(site / "core/bin/create-instance-backup.php"), str(site), str(destination),
            "--confirm-stopped", "--confirm-encrypted-storage", "--confirm-private-target"]
    raw = subprocess.check_output(base, cwd=destination.parent, stderr=subprocess.DEVNULL, timeout=3600)
    update.require(json.loads(raw).get("status") == "copied_and_compared", "Backup not confirmed.")
    raw = subprocess.check_output(["php", str(site/"core/bin/verify-instance-backup.php"), str(site), str(destination),
            "--confirm-stopped", "--confirm-encrypted-storage"], cwd=destination.parent, stderr=subprocess.DEVNULL, timeout=3600)
    update.require(json.loads(raw).get("status") == "identical", "Backup comparison failed.")
    update.require(not destination.with_name(destination.name+".incomplete").exists(), "Incomplete backup.")

def approve(repo, head, approved):
    target = approved["commit"]
    try: update.git(repo, "merge-base", "--is-ancestor", target, head)
    except subprocess.CalledProcessError as error: raise ValueError("Approved target is not in verified Main.") from error
    entries = update.entry_info(repo, update.upstream_tree(repo, target, include_tools=True))
    manifest = update.program_document_bytes(target, entries)
    update.require(update.digest(manifest) == approved["manifest_sha256"], "Approved release manifest SHA-256 mismatch.")
    return target

def journal(run, state):
    update.atomic_write(update.safe(run, "run.json"), update.canonical(state)+b"\n", 0o600)

def phase(run, state, value):
    state["phase"] = value
    journal(run, state)

def read_run(run, site, data):
    raw = update.regular_bytes(run, "run.json", 16384)
    update.require(raw is not None, "Run journal missing.")
    state = json.loads(raw)
    update.require(isinstance(state, dict) and set(state) == {"site", "root", "target", "before", "fingerprint", "hook_sha256", "phase"} and state["site"] == data["site"] and state["root"] == str(site) and state["target"] == data["approved"]["commit"] and update.SHA.fullmatch(state["before"]) and update.HASH.fullmatch(state["fingerprint"]) and state["hook_sha256"] == data["hook"]["sha256"] and state["phase"] in PENDING | TERMINAL, "Run identity mismatch.")
    return state

def verify_program(site, plan, side):
    update.require(update.adapter_records(site) == (plan["adapters"], plan["adapter_manifest"]), "Site adapter changed.")
    update.verify_site(site, plan[side], plan["adapters"], plan["after" if side=="before" else "before"])
    update.db_compatibility(site)

def recover(operator, site, data, run, state):
    """Stop again and restore only the original program; never restore data."""
    before = state["before"]
    bundle = update.safe(run, "bundle")
    try:
        # Even if the service was restarted before a crash, fully quiesce it
        # before touching program files. The hook must be idempotent.
        host(operator, site, data, "stop", before)
        host(operator, site, data, "stopped", before)
        plan = update.verify_bundle(bundle, state["fingerprint"])
        update.require(plan["site_root"] == str(site) and plan["before_commit"] == before and plan["target_commit"] == state["target"], "Rollback plan identity mismatch.")
        activation = update.regular_bytes(bundle, "activation.json", 4096)
        if activation is not None:
            marker = json.loads(activation)
            update.require(marker.get("fingerprint")==state["fingerprint"], "Activation identity mismatch.")
            if marker.get("state") in ("applying", "applied", "rollback-required"):
                update.activate(site, bundle, state["fingerprint"], rollback=True)
            else:
                update.require(marker.get("state") == "rolled-back", "Unknown activation state.")
        # Includes the case where no write happened; never start an
        # unverified old Core or silently restore unrelated data.
        verify_program(site, plan, "before")
        host(operator, site, data, "start", before)
        host(operator, site, data, "healthy", before)
        host(operator, site, data, "open", before)
        phase(run, state, "rolled-back")
        return {"status":"rolled-back", "before_commit":before, "target_commit":state["target"]}
    except FAILURES:
        # If startup or health failed, try to leave the host stopped. We
        # cannot certify a stopped host when its lifecycle hook itself failed.
        try:
            host(operator, site, data, "stop", before)
            host(operator, site, data, "stopped", before)
            stopped = True
        except FAILURES:
            stopped = False
        phase(run, state, "rollback-required")
        return {"status":"rollback-required", "target_commit":state["target"], "host_stopped_confirmed":stopped}

def run_release(operator, site, data, repo, head):
    if data["mode"] == "check":
        plan = update.plans(site, repo, head)[0]
        return {"status":"update-available" if plan["changes"] else "current", "before_commit":plan["before_commit"], "target_commit":head, "changed_files":len(plan["changes"])}
    target = approve(repo, head, data["approved"])
    # Private persistent directory per release. Do not retry failed releases
    # blindly; keep every bundle and verified backup for operator review.
    runs = update.safe(operator, "runs")
    runs.mkdir(mode=0o700, exist_ok=True)
    update.require(not update.linked(runs) and runs.is_dir(), "Unsafe run directory.")
    if os.name != "nt": update.require(runs.stat().st_mode & 0o077 == 0, "Run directory must be private.")
    name = data["site"]+"-"+target
    run = update.safe(runs, name)
    # Detect interrupted earlier releases on this site even after the
    # operator changes the approved target. Never start another release.
    for previous in runs.iterdir():
        if previous.name == name or not re.fullmatch(re.escape(data["site"])+r"-[a-f0-9]{40}",previous.name): continue
        update.require(previous.is_dir() and not update.linked(previous), "Unsafe earlier run.")
        raw = update.regular_bytes(previous, "run.json", 16384)
        if raw is not None:
            recorded = json.loads(raw)
            update.require(isinstance(recorded,dict) and recorded.get("site")==data["site"] and recorded.get("root")==str(site),"Earlier run identity differs.")
            status = recorded.get("phase")
            update.require(status in TERMINAL, "Earlier release needs recovery.")
        else:
            update.require(not (previous/"backup").exists() and not (previous/"bundle"/"activation.json").exists(), "Earlier release has no recovery journal.")
    if run.exists():
        update.require(run.is_dir() and not update.linked(run), "Unsafe release directory.")
        if data["mode"] == "apply" and (run/"run.json").exists():
            state = read_run(run, site, data)
            if state["phase"] in PENDING:
                return recover(operator, site, data, run, state)
            # Terminal history is retained; no silent reapplication or false
            # current result following local divergence.
            if state["phase"]=="applied":
                plan = update.verify_bundle(update.safe(run,"bundle"),state["fingerprint"])
                verify_program(site,plan,"after")
            return {"status":state["phase"], "target_commit":target, "before_commit":state["before"]}
        update.require((run/"bundle").is_dir() and not (run/"bundle"/"activation.json").exists() and not (run/"backup").exists(), "Incomplete staging; operator review required.")
        raw = update.regular_bytes(run/"bundle","plan.json",update.MAX_FILE)
        plan = update.verify_staged(site,run/"bundle",json.loads(raw)["fingerprint"])
        update.require(plan["target_commit"]==target, "Staged target differs.")
        # Never trust a staged fingerprint supplied only by the staged data.
        # Reconstruct the complete plan from independently authenticated Git
        # bytes and the current installation before using a reused bundle.
        trusted = update.plans(site,repo,target)[0]
        update.require(plan == trusted, "Staged plan differs from verified release.")
    else:
        plan = update.plans(site,repo,target)[0]
        if not plan["changes"]: return {"status":"current", "target_commit":target}
        run.mkdir(mode=0o700)
        plan = update.write_bundle(site,repo,target,run/"bundle")
        update.verify_staged(site,run/"bundle",plan["fingerprint"])
    bundle = update.safe(run,"bundle")
    if data["mode"]=="stage":
        return {"status":"staged","target_commit":target,"before_commit":plan["before_commit"],"fingerprint":plan["fingerprint"]}
    state = {"site":data["site"],"root":str(site),"target":target,"before":plan["before_commit"],"fingerprint":plan["fingerprint"],"hook_sha256":data["hook"]["sha256"],"phase":"prepared"}
    # Persist intent before any lifecycle call. Never expose a partly updated
    # site to the web; all program writes require confirmed quiescence.
    journal(run,state)
    try:
        host(operator,site,data,"protected-storage",state["before"])
        phase(run,state,"stopping")
        host(operator,site,data,"stop",state["before"])
        host(operator,site,data,"stopped",state["before"])
        phase(run,state,"stopped")
        update.verify_staged(site,bundle,state["fingerprint"])
        phase(run,state,"backing-up")
        backup(site,update.safe(run,"backup"))
        host(operator,site,data,"stopped",state["before"])
        update.verify_staged(site,bundle,state["fingerprint"])
        phase(run,state,"activating")
        update.activate(site,bundle,state["fingerprint"])
        verify_program(site,plan,"after")
        phase(run,state,"starting")
        host(operator,site,data,"start",target)
        host(operator,site,data,"healthy",target)
        host(operator,site,data,"open",target)
        phase(run,state,"applied")
        return {"status":"applied","before_commit":state["before"],"target_commit":target,"backup":"verified"}
    except FAILURES:
        if state["phase"]=="prepared":
            # Storage check failed before stopping or touching the site.
            phase(run,state,"blocked-preflight")
            return {"status":"blocked","code":"private-storage-not-confirmed","target_commit":target}
        return recover(operator,site,data,run,state)

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("config",type=Path)
    args=parser.parse_args()
    try:
        operator,site,data=config(args.config)
        with monitor.operator_lock(operator):
            # Recover a pending run before network fetching, so a failed
            # upstream connection cannot prevent local rollback.
            approved=data["approved"]
            run=operator/"runs"/(data["site"]+"-"+approved["commit"]) if approved else None
            if data["mode"]=="apply" and run is not None and run.is_dir() and not update.linked(run) and (run/"run.json").exists():
                state=read_run(update.root_path(run),site,data)
                result=recover(operator,site,data,run,state) if state["phase"] in PENDING else None
            else:
                result=None
            if result is None:
                with tempfile.TemporaryDirectory(prefix="hybrid-autoupdate-") as temp:
                    repo=Path(temp)/"source.git"
                    head=update.fetch_public(repo)
                    result=run_release(operator,site,data,repo,head)
            result={"site":data["site"],"checked_at":monitor.utc_now(),**result}
            update.atomic_write(update.safe(operator,"status.json"),update.canonical(result)+b"\n",0o600)
        print(json.dumps(result,ensure_ascii=False))
        return 0 if result["status"] in ("current","update-available","staged","applied") else 2
    except FAILURES:
        print(json.dumps({"status":"blocked","code":"configuration-source-or-plan-failed"}))
        return 2

if __name__=="__main__":
    raise SystemExit(main())
