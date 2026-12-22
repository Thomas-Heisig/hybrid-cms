#!/usr/bin/env python3
"""Exercise the explicit archive profile with a ZIP beyond the previous 256 MiB limit."""
import hashlib
import importlib
import json
from pathlib import Path
import random
import re
import secrets
import shutil
import subprocess
import tempfile

from starter_behavior import Browser, check, fixture_environment, get_csrf, serve

large = importlib.import_module("cms-06-large-upload")
fixture = large.fixture
BLOCK = large.BLOCK
ARCHIVE_LIMIT = 1_200_000_000


def exercise(base):
    php = shutil.which("php")
    env = fixture_environment("json")
    env["CMS_MEDIA_LIBRARY_PROFILE"] = "archive"
    env["CMS_BACKUP_CHUNK_BYTES"] = str(BLOCK)
    previous_password = secrets.token_urlsafe(27)
    source, _ = fixture.install(base / "source", php, env, "json", "Archive profile source")
    target, sessions = fixture.install(base / "target", php, env, "sqlite", "Archive profile target", previous_password)
    large.run_php(target, env, php, r'''
require "app/starter.php";
starterStorage()->save(0, 1, ['title'=>'Existing target marker', 'slug'=>'previous-marker', 'excerpt'=>'',
    'body'=>'Previous target content', 'body_format'=>'plain', 'type'=>'post', 'status'=>'published']);
''')

    pdf = base / "fixture.pdf"
    header = b"%PDF-1.4\n% synthetic archive fixture\n"
    pdf.write_bytes(header + random.Random(20261222).randbytes(8 * 1024 * 1024 - len(header)))
    with pdf.open("rb") as stream:
        media_hash = hashlib.file_digest(stream, "sha256").hexdigest()
    archive = Path(large.run_php(source, env, php, r'''
require "app/starter.php";
require "app/backup-zip.php";
$store = starterStorage();
if (PHP_INT_SIZE < 8 || \HybridCms\Media\libraryLimit() !== 1073741824 ||
    \HybridCms\Backup\zipBackupTotalLimit() !== 1200000000 ||
    \HybridCms\Media\backupLibraryLimit() !== 16777216) { exit(3); }
$store->save(0, 1, ['title'=>'Archive profile marker', 'slug'=>'archive-marker', 'excerpt'=>'',
    'body'=>'Archive profile source content', 'body_format'=>'plain', 'type'=>'post', 'status'=>'published']);
$bytes = file_get_contents($argv[1]);
for ($i = 0; $i < 33; $i++) {
    \HybridCms\Media\storeBytes($store, $bytes, 'fixture-' . $i . '.pdf',
        ['revision'=>\HybridCms\Media\state($store)['revision']]);
}
unset($bytes);
echo \HybridCms\Backup\createZipBackup($store);
''', [pdf]))
    size = archive.stat().st_size
    check(size > 256 * 1024 * 1024, "Fixture must cross the former archive ZIP ceiling")
    with archive.open("rb") as stream:
        archive_hash = hashlib.file_digest(stream, "sha256").hexdigest()

    # Exercising the old inline path above 128 MiB must reject before any Base64 export.
    legacy = subprocess.run([php, "-d", "memory_limit=1024M", "-r", r'''
require "app/starter.php";
$store = starterStorage();
if (!\HybridCms\Media\archiveBackupAllowed() || \HybridCms\Media\backupLibraryLimit() !== 134217728) {
    exit(4);
}
try {
    \HybridCms\Media\exportFiles($store, \HybridCms\Media\state($store));
    exit(5);
} catch (StorageException $exception) {
    if (!str_contains($exception->getMessage(), 'ZIP-Vollsicherung')) { exit(6); }
}
'''], cwd=source, env=env, capture_output=True, timeout=30)
    check(legacy.returncode == 0, "Inline JSON must retain its old archive-media memory guard")

    with serve(target, sessions, env, php, "archive-profile") as url:
        admin = Browser(url)
        admin.sign_in(previous_password)
        csrf = get_csrf(admin.request("admin.php?bereich=sicherung"))
        key = secrets.token_hex(32)
        check(large.start_request(admin, csrf, key, ARCHIVE_LIMIT + 1)[0] == 422,
              "Archive profile accepted a declaration above 1.2 GB")
        check(large.start_request(admin, csrf, key, size)[0] == 200,
              "Archive profile did not accept the real ZIP over 256 MiB")
        offset = 0
        with archive.open("rb") as stream:
            while chunk := stream.read(BLOCK):
                status, state = fixture.upload_request(admin, "append", csrf, chunk, offset, key)
                offset += len(chunk)
                check(status == 200 and state.get("offset") == offset, "Transfer did not append the ZIP chunk")
        check(offset == size and state["complete"] is True, "Transfer ended before the complete ZIP")
        check(admin.request("index.php?seite=archive-marker")[0] == 404 and
              admin.request("index.php?seite=previous-marker")[0] == 200, "Upload changed target content")
        validation = large.form(admin, "validate-received-archive", csrf)
        receipt = re.search(rb'name="restore_zip_digest" value="([a-f0-9]{64})"', validation[1])
        check(validation[0] == 200 and receipt and receipt.group(1).decode() == archive_hash,
              "ZIP verification changed or rejected authenticated archive bytes")
        replacement = large.form(admin, "restore-zip-backup", csrf, restore_mode="replace",
                                 confirm_replace="ERSETZEN", restore_zip_digest=archive_hash)
        check(replacement[0] == 200 and b"ZIP-Wiederherstellung abgeschlossen" in replacement[1],
              "SQLite restore failed under archive profile")
        check(admin.request("index.php?seite=archive-marker")[0] == 200 and
              admin.request("index.php?seite=previous-marker")[0] == 404, "Restored content was not switched")

    restored = json.loads(large.run_php(target, env, php, r'''
require "app/starter.php";
$store = starterStorage();
$media = \HybridCms\Media\state($store)['items'];
echo json_encode(['count'=>count($media), 'sha256'=>hash('sha256', $store->readMediaFile($media[32]['path']))],
    JSON_THROW_ON_ERROR);
'''))
    check(restored == {"count": 33, "sha256": media_hash}, "Restored archive media count or bytes differ")
    print(f"PASS: archive profile restored real {size:,} bytes at 96 MiB PHP memory; legacy JSON still capped")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="cms-archive-profile-") as work:
        exercise(Path(work))
