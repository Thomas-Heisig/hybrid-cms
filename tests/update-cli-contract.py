#!/usr/bin/env python3
"""Exercise the actual CLI entry and command policy in an isolated offline fixture."""

import argparse
import json
from pathlib import Path
import shutil
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]
PIN = "1" * 40
AVAILABLE = "2" * 40
FINGERPRINT = "3" * 64
BACKUP = "fixture-backup"

ENGINE = r"""<?php
declare(strict_types=1);
namespace HybridCms\Update;

function result(string $name, string $arg = ''): array
{
    file_put_contents(getcwd() . '/call', $name . ':' . $arg . "\n");
    $check = ['status'=>'success', 'current_commit'=>str_repeat('1', 40), 'commit'=>str_repeat('2', 40),
        'version'=>'fixed-test-ref', 'summary'=>'Fixture read-only result', 'available'=>true];
    return match ($name) {
        'plan' => ['status'=>'success', 'fingerprint'=>str_repeat('3', 64)],
        'apply' => ['status'=>'success', 'summary'=>'Fixture applied', 'backup_id'=>'fixture-backup'],
        'apply-planned' => preg_match('/\A[0-9a-f]{64}\z/D', $arg)
            ? ['status'=>'success', 'summary'=>'Fixture planned apply', 'backup_id'=>'fixture-backup']
            : ['status'=>'failed', 'error'=>'Ungültiger Plan-Fingerprint.'],
        'rollback' => ['status'=>'success', 'summary'=>'Fixture restored', 'backup_id'=>$arg],
        default => $check,
    };
}
function checkForUpdate(): array { return result('check'); }
function planUpdate(): array { return result('plan'); }
function applyUpdate(): array { return result('apply'); }
function applyPlannedUpdate(mixed $value): array { return result('apply-planned', $value); }
function rollbackUpdate(string $backup): array { return result('rollback', $backup); }

final class UpdateChecker
{
    public function __construct(string $root) { }
    public function checkPinnedUpstream(string $pin): array { return result('check-pinned', $pin); }
    public function patchStatus(): ?array
    {
        result('status');
        return ['state'=>'package-active'];
    }
}
"""


def expect(condition, message):
    if not condition:
        raise AssertionError(message)


def make_fixture(root, contract):
    for path in ("bin/update.php", "app/update-cli.php"):
        target = root / path
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / path, target)
    (root / "app/update.php").write_text(ENGINE, encoding="utf-8")
    if contract == "site":
        (root / "app/site").mkdir()
        shutil.copyfile(ROOT / "app/site/upstream.php", root / "app/site/upstream.php")
        config = root / "config"
        config.mkdir()
        (config / "hybrid-core.lock.json").write_text(json.dumps({"commit": PIN}), encoding="utf-8")


def invoke(php, root, *args, status, call=None, output=None):
    trace = root / "call"
    trace.unlink(missing_ok=True)
    proc = subprocess.run([php, "bin/update.php", *args], cwd=root,
                          capture_output=True, text=True, encoding="utf-8", timeout=10)
    expect(proc.returncode == status,
           f"Unexpected status for {args!r}: {proc.returncode}; stderr: {proc.stderr}")
    expect((trace.read_text(encoding="utf-8").strip() if trace.exists() else None) == call,
           f"Unexpected update-engine invocation for {args!r}")
    if output is not None:
        expect(output in (proc.stdout if status == 0 else proc.stderr), f"Missing result for {args!r}")
    if status != 0:
        expect(not proc.stdout, f"Failed command unexpectedly reported a success for {args!r}")
    return proc


def exercise(php, root, contract):
    make_fixture(root, contract)
    for args in ((), ("--unknown",), ("--check", "different-source"),
                 ("--plan", "unexpected"), ("--status", "unexpected"),
                 ("--apply", FINGERPRINT, "unexpected"), ("--rollback",)):
        invoke(php, root, *args, status=1, output="Aufruf")

    if contract == "core":
        invoke(php, root, "--check", status=0, call="check:", output=AVAILABLE)
        plan = invoke(php, root, "--plan", status=0, call="plan:")
        expect(json.loads(plan.stdout)["fingerprint"] == FINGERPRINT, "Plan JSON contract changed")
        invoke(php, root, "--apply", status=0, call="apply:", output=BACKUP)
        invoke(php, root, "--apply", FINGERPRINT, status=0, call="apply-planned:" + FINGERPRINT, output=BACKUP)
        invoke(php, root, "--apply", "invalid", status=1, call="apply-planned:invalid", output="Fingerprint")
        invoke(php, root, "--status", status=0, call="status:", output="bin/program-package.php --status")
        invoke(php, root, "--rollback", BACKUP, status=0, call="rollback:" + BACKUP, output=BACKUP)
    else:
        invoke(php, root, "--check", status=0, call="check-pinned:" + PIN, output=AVAILABLE)
        for args in (("--plan",), ("--apply",), ("--apply", FINGERPRINT),
                     ("--status",), ("--rollback", BACKUP)):
            invoke(php, root, *args, status=1, output="Programmupdate-ZIP")
        (root / "config/hybrid-core.lock.json").unlink()
        invoke(php, root, "--check", status=1, output="Kernstand")

    policy = root / "app/update-cli.php"
    policy.unlink()
    invoke(php, root, "--check", status=1, output="Kommando-Freigabe")
    policy.write_text("<?php return [];\n", encoding="utf-8")
    invoke(php, root, "--check", status=1, output="Kommando-Freigabe")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--contract", choices=("core","site"), required=True)
    args = parser.parse_args()
    php = shutil.which("php")
    expect(php is not None, "PHP CLI is required")
    with tempfile.TemporaryDirectory(prefix="update-cli-contract-") as directory:
        exercise(php, Path(directory), args.contract)
    print(f"{args.contract}: fixed CLI policy, success paths and fail-closed cases verified")
