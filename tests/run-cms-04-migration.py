"""Run the legacy migration fixture only in a freshly copied test installation."""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = "tests/cms-04-migration.php"


def main(driver):
    if driver not in ("json", "sqlite", "mysql"):
        raise ValueError("Unsupported migration fixture backend")
    with tempfile.TemporaryDirectory(prefix="cms04-migration-") as directory:
        site = Path(directory)
        shutil.copytree(ROOT / "app", site / "app")
        (site / "var").mkdir(mode=0o700)
        (site / "tests").mkdir()
        shutil.copyfile(ROOT / SCRIPT, site / SCRIPT)
        env = os.environ | {"HYBRID_CMS_MIGRATION_FIXTURE": "1"}
        subprocess.run(["php", SCRIPT, driver], cwd=site, env=env, timeout=30, check=True)


if __name__ == "__main__":
    main(sys.argv[1])
