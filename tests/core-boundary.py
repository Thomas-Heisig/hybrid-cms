#!/usr/bin/env python3
"""Exercise the audit CLI in an isolated synthetic Git checkout."""

import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


CHECKER = Path(__file__).resolve().parents[1] / "tools/check-core-boundary.py"


class CoreBoundaryTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory(prefix="cms-boundary-")
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.git("init", "-q")
        self.git("config", "user.email", "fixture@example.test")
        self.git("config", "user.name", "Fixture")
        self.write("app/main.php", "<?php echo 'neutral';")
        self.write("app/exampletenant-hook.php", "<?php // EXAMPLEtenant")
        self.write("app/text-only.php", "<?php // ExAmPlEtEnAnT")
        self.write("content/exampletenant.json", "exampletenant")
        self.write("config/core.json", json.dumps({"blobs": {"app/main.php": "fixture"}}))
        self.commit()

    def git(self, *args):
        return subprocess.check_output(["git", *args], cwd=self.root, stderr=subprocess.STDOUT)

    def commit(self):
        self.git("add", ".")
        self.git("commit", "-qm", "Synthetic fixture")

    def write(self, name, value):
        target = self.root / name
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(value, encoding="utf-8")

    def audit(self, *args):
        return subprocess.run(
            [sys.executable, str(CHECKER), "--forbid", "exampletenant", *args],
            cwd=self.root,
            capture_output=True,
            encoding="utf-8",
            check=False,
            env={**os.environ, "PYTHONUTF8": "1"},
        )

    def test_namespace_references_in_path_and_content_but_not_project_data(self):
        result = self.audit()
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn("Pfad und Text): 'app/exampletenant-hook.php'", result.stdout)
        self.assertIn("Text): 'app/text-only.php'", result.stdout)
        self.assertNotIn("content/", result.stdout)
        self.assertNotIn("<?php", result.stdout)

    def test_a_pinned_scope_checks_only_shared_files_in_commit(self):
        self.write("app/main.php", "exampletenant")
        result = self.audit("--lock", "config/core.json")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("1 Core-Dateien", result.stdout)

    def test_missing_and_traversing_lock_invalid_ref_and_missing_paths_fail(self):
        errors = [
            ("--lock", "config/absent.json"),
            ("--lock", "../config/core.json"),
            ("--ref", "missing-ref"),
        ]
        for option in errors:
            with self.subTest(option=option):
                self.assertEqual(self.audit(*option).returncode, 2)
        self.write("config/core.json", json.dumps({"blobs": {"app/absent.php": "fixture"}}))
        self.commit()
        self.assertEqual(self.audit("--lock", "config/core.json").returncode, 2)


if __name__ == "__main__":
    unittest.main()
