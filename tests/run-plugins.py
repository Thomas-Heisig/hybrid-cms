"""Run the extension registry fixture only in a freshly copied test installation."""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = "tests/plugins.php"


def main(php):
    with tempfile.TemporaryDirectory(prefix="cms-plugins-") as directory:
        site = Path(directory)
        shutil.copytree(ROOT / "app", site / "app")
        shutil.copytree(ROOT / "config", site / "config")
        (site / "var").mkdir(mode=0o700)
        (site / "tests").mkdir()
        shutil.copyfile(ROOT / SCRIPT, site / SCRIPT)
        env = os.environ | {"HYBRID_CMS_PLUGIN_FIXTURE": "1"}
        subprocess.run([php, SCRIPT], cwd=site, env=env, timeout=30, check=True)


if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else "php")
