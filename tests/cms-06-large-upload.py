#!/usr/bin/env python3
"""Actual >1 GiB native ZIP, loopback HTTP transfer, restore into existing site, and rollback."""
import hashlib
import json
from pathlib import Path
import random
import re
import secrets
import shutil
import subprocess
import tempfile
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request

import importlib

fixture = importlib.import_module("cms-06-roundtrip")
from starter_behavior import Browser, ROOT, check, fixture_environment, get_csrf, serve

MINIMUM = 1024 ** 3
BLOCK = 4 * 1024 * 1024


def run_php(root, env, php, code, arguments=()):
    result = subprocess.run([php, "-d", "memory_limit=96M", "-r", code, *map(str, arguments)], cwd=root, env=env,
                            capture_output=True, timeout=240, check=True)
    return result.stdout.decode()


def form(browser, action, csrf, **fields):
    request = Request(browser.base + "admin.php?bereich=sicherung",
                      data=urlencode({"action":action,"csrf":csrf,**fields}).encode())
    try:
        response = browser.opener.open(request, timeout=180)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read()


def exercise(base):
    php = shutil.which("php")
    env = fixture_environment("json")
    env["CMS_MEDIA_LIBRARY_PROFILE"] = "large-archive"
    env["CMS_BACKUP_CHUNK_BYTES"] = str(BLOCK)
    previous_password = secrets.token_urlsafe(27)
    source, _ = fixture.install(base / "source", php, env, "json", "Large source")
    target, sessions = fixture.install(base / "target", php, env, "sqlite", "Existing target", previous_password)
    php_article = r'''
require "app/starter.php";
$store = starterStorage();
$store->save(0, 1, ['title'=>$argv[1], 'slug'=>$argv[2], 'excerpt'=>'', 'body'=>$argv[1],
    'body_format'=>'plain', 'type'=>'post', 'status'=>'published']);
'''
    run_php(source, env, php, php_article, ["Source archive marker", "source-marker"])
    run_php(target, env, php, php_article, ["Previous target marker", "previous-marker"])

    # Incompressible synthetic PDF-shaped input, each ZIP member independently compressed.
    # No public, customer, or personal data; actual on-disk bytes, not a sparse archive.
    pdf = base / "fixture.pdf"
    header = b"%PDF-1.4\n% synthetic archive fixture\n"
    pdf.write_bytes(header + random.Random(20261221).randbytes(8 * 1024 * 1024 - len(header)))
    with pdf.open('rb') as fixture_file:
        expected_hash = hashlib.file_digest(fixture_file, 'sha256').hexdigest()
    archive = Path(run_php(source, env, php, r'''
require "app/starter.php";
require "app/backup-zip.php";
$store = starterStorage();
$bytes = file_get_contents($argv[1]);
for ($i = 0; $i < 129; $i++) {
    \HybridCms\Media\storeBytes($store, $bytes, 'fixture-' . $i . '.pdf',
        ['revision'=>\HybridCms\Media\state($store)['revision']]);
}
unset($bytes);
echo \HybridCms\Backup\createZipBackup($store);
''', [pdf]))
    size = archive.stat().st_size
    check(size > MINIMUM, "Native test archive did not exceed 1 GiB")
    with serve(target, sessions, env, php, "large-upload") as url:
        admin = Browser(url)
        admin.sign_in(previous_password)
        csrf = get_csrf(admin.request("admin.php?bereich=sicherung"))
        file_key = secrets.token_hex(32)
        start = urlencode({"key":file_key, "size":size}).encode()
        offset = 0
        check(fixture.upload_request(admin, "start", csrf, start)[0] == 200, "Large upload was rejected")
        interrupted = False
        with archive.open("rb") as stream:
            while chunk := stream.read(BLOCK):
                status, state = fixture.upload_request(admin, "append", csrf, chunk, offset, file_key)
                offset += len(chunk)
                check(status == 200 and state.get("offset") == offset, f"ZIP section did not reach disk: {status}")
                if not interrupted and offset >= size // 2:
                    resumed = fixture.upload_request(admin, "start", csrf, start)
                    check(resumed[0] == 200 and resumed[1]["offset"] == offset,
                          "The server did not resume the real >1 GiB transfer")
                    interrupted = True
        check(offset == size and state["complete"] is True, "ZIP reception ended before all bytes arrived")
        check(admin.request("index.php?seite=previous-marker")[0] == 200, "Uploading altered the target")
        validation = form(admin, "validate-received-archive", csrf)
        check(validation[0] == 200 and b"Vorhandene Daten ersetzen" in validation[1],
              "Verification did not approve the >1 GiB native ZIP")
        digest = re.search(rb'name="restore_zip_digest" value="([a-f0-9]{64})"', validation[1]).group(1).decode()
        replacement = form(admin, "restore-zip-backup", csrf, restore_mode="replace", confirm_replace="ERSETZEN",
                           restore_zip_digest=digest)
        check(replacement[0] == 200 and b"ZIP-Wiederherstellung abgeschlossen" in replacement[1],
              "Nonempty target restore failed for the >1 GiB archive")
        check(admin.request("index.php?seite=source-marker")[0] == 200 and
              admin.request("index.php?seite=previous-marker")[0] == 404,
              "Controlled replacement did not switch published content")
        check(admin.request("admin.php?bereich=sicherung")[0] == 200,
              "Restore invalidated the target administrator session")
        rollback = form(admin, "download-restore-rollback", csrf)
        check(rollback[0] == 200 and rollback[1].startswith(b"PK"), "No old-data ZIP after replacement")

    restored = json.loads(run_php(target, env, php, r'''
require "app/starter.php";
$store = starterStorage();
$media = \HybridCms\Media\state($store)['items'];
echo json_encode(['count'=>count($media), 'sha256'=>hash('sha256', $store->readMediaFile($media[128]['path']))],
    JSON_THROW_ON_ERROR);
'''))
    check(restored == {"count":129, "sha256":expected_hash}, "Restored media count or bytes are wrong")
    print(f"PASS: {size:,} bytes in a native ZIP transferred in sections and restored into nonempty SQLite")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="cms06-large-restore-") as work:
        exercise(Path(work))
