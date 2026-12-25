#!/usr/bin/env python3
"""Exercise CMS-09 uploads, visibility, private previews and media backup roundtrips."""
import argparse
import base64
import html as html_markup
import io
import json
import os
from pathlib import Path
import re
import runpy
import secrets
import shutil
import struct
import subprocess
import tempfile
import zipfile
import zlib
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import Request

ROOT = Path(__file__).resolve().parents[1]
helpers = runpy.run_path(str(ROOT / "tests" / "content-relations.py"))
run, fixture_env, serve = helpers["run"], helpers["fixture_env"], helpers["serve"]
Client, check, CSRF = helpers["Client"], helpers["check"], helpers["CSRF"]

PDF = b"%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer <<>>\n%%EOF\n"


def png_chunk(kind, data):
    payload = kind + data
    return struct.pack(">I", len(data)) + payload + struct.pack(">I", zlib.crc32(payload) & 0xFFFFFFFF)


PNG = (
    b"\x89PNG\r\n\x1a\n"
    + png_chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 6, 0, 0, 0))
    + png_chunk(b"IDAT", zlib.compress(b"\x00\x20\x80\xff\xff"))
    + png_chunk(b"IEND", b"")
)


def request_bytes(client, path, body=None, headers=None, method=None, timeout=10):
    request = Request(client.base + path, data=body, headers=headers or {}, method=method)
    try:
        response = client.opener.open(request, timeout=timeout)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read(), response.headers


def multipart(client, fields, filename, content_type, content, timeout=10):
    boundary = "----HybridCms" + secrets.token_hex(16)
    body = bytearray()
    for name, value in fields.items():
        body.extend(f"--{boundary}\r\n".encode())
        body.extend(f'Content-Disposition: form-data; name="{name}"\r\n\r\n'.encode())
        body.extend(str(value).encode())
        body.extend(b"\r\n")
    body.extend(f"--{boundary}\r\n".encode())
    body.extend(
        f'Content-Disposition: form-data; name="media_file"; filename="{filename}"\r\n'.encode()
    )
    body.extend(f"Content-Type: {content_type}\r\n\r\n".encode())
    body.extend(content)
    body.extend(f"\r\n--{boundary}--\r\n".encode())
    return request_bytes(
        client,
        "/admin.php?bereich=medien",
        bytes(body),
        {"Content-Type": f"multipart/form-data; boundary={boundary}"},
        timeout=timeout,
    )


def revision(page):
    match = re.search(r'name="revision" value="(\d+)"', page)
    check(match is not None, "Media editor revision is missing.")
    return match.group(1)


def csrf(page):
    match = CSRF.search(page)
    check(match is not None, "Media editor CSRF token is missing.")
    return match.group(1)


def perform_action(client, action, media_id, version):
    status, page, _ = client.request("/admin.php?bereich=medien")
    check(status == 200, "Media editor is unavailable.")
    status, _, _ = client.request("/admin.php", {
        "action": action,
        "csrf": csrf(page),
        "revision": revision(page),
        "media_id": str(media_id),
        "media_version": str(version),
    })
    check(status == 303, f"Media action {action} failed.")


def make_fixture(php, home, backend, env):
    for folder in ("app", "bin", "public"):
        shutil.copytree(ROOT / folder, home / folder)
    (home / "tests").mkdir()
    shutil.copyfile(ROOT / "tests" / "cms-09-storage.php", home / "tests" / "cms-09-storage.php")
    (home / "var").mkdir(mode=0o700)
    storage_backend = "mysql" if backend == "mariadb" else backend
    run(php, home, "bin/setup.php", "Media fixture", storage_backend, env=env)
    run(php, home, "bin/migrate-cms09.php", env=env)


def archive_profile_test(php, directory, source, env):
    env = dict(env)
    env.pop("CMS_MEDIA_LIBRARY_PROFILE", None)
    default = env
    archive = dict(default, CMS_MEDIA_LIBRARY_PROFILE="archive")
    wrong = dict(default, CMS_MEDIA_LIBRARY_PROFILE="Archive")
    for option in (default, dict(default, CMS_MEDIA_LIBRARY_PROFILE=""), wrong):
        check(run(php, source, "-d", "memory_limit=1024M", "-r",
                  'require "app/backup.php"; echo \\HybridCms\\Media\\libraryLimit(), " ", \\HybridCms\\Backup\\cliImportLimit();',
                  env=option) == "16777216 33554432", "Invalid archive profiles changed default limits.")
    limits = ('require "app/backup-zip.php"; echo PHP_INT_SIZE, " ", \\HybridCms\\Media\\libraryLimit(),'
              ' " ", \\HybridCms\\Media\\backupLibraryLimit(), " ", \\HybridCms\\Backup\\cliImportLimit(),'
              ' " ", \\HybridCms\\Backup\\zipBackupTotalLimit();')
    unbounded = run(php, source, "-d", "memory_limit=-1", "-r", limits, env=archive).split()
    finite = run(php, source, "-d", "memory_limit=1024M", "-r", limits, env=archive).split()
    check(len(unbounded) == 5 and len(finite) == 5 and unbounded[0] == finite[0],
          "Archive test did not report matching PHP architecture.")
    library, zipped = ("1073741824", "1200000000") if unbounded[0] == "8" else ("134217728", "268435456")
    check(unbounded[1:] == [library, "16777216", "33554432", zipped],
          "Unlimited PHP memory must not implicitly enable large JSON backup reads or exports.")
    check(finite[1:] == [library, "134217728", "268435456", zipped],
          "Archive must keep separate library, inline JSON and streamed ZIP quotas.")

    picture = directory / "review.png"
    picture.write_bytes(PNG)
    run(php, source, "-r", r'''
require "app/starter.php";
use HybridCms\Media as Media;
$store = starterStorage();
$bytes = file_get_contents($argv[1]);
$metadata = ["alt_text"=>"Archivtest", "creator"=>Media\ARCHIVE_REVIEW_REQUIRED,
    "license"=>Media\ARCHIVE_REVIEW_REQUIRED, "revision"=>Media\state($store)["revision"]];
$key = str_repeat("a", 32);
$orphan = "media/" . $key . "/original.png";
$store->writeMediaFile($orphan, $bytes);
try {
    Media\storeBytes($store, $bytes, "collision.png", $metadata, $key);
    throw new LogicException("Expected occupied file to be rejected.");
} catch (StorageException) {
    if ($store->readMediaFile($orphan) !== $bytes) { throw new LogicException("Existing file was changed."); }
}
$store->deleteMediaFile($orphan);
$id = Media\storeBytes($store, $bytes, "review.png", $metadata, $key);
$item = Media\item($store, $id);
if ($item["status"] !== "draft" || Media\publicItem($store,$id) !== null) {
    throw new LogicException("Archive image is public before review.");
}
$publish = array_replace($metadata, ["revision"=>Media\state($store)["revision"],"media_id"=>$id,
    "media_version"=>$item["version"]]);
try { Media\storeBytes($store, $bytes, "repeat.png", $publish, $key); throw new LogicException("Duplicate key accepted."); }
catch (InvalidArgumentException) {}
try { Media\update($store,$publish,"publish-media"); throw new LogicException("Unreviewed rights accepted."); }
catch (InvalidArgumentException) {}
$legacyFlag = array_replace($item, ["status"=>"published"]);
Media\validateItem($legacyFlag);
if (Media\publiclyAvailable($legacyFlag) || Media\fileFor($store, $legacyFlag, "original") !== null) {
    throw new LogicException("Legacy publication flag exposed unreviewed content.");
}
$legacy = array_replace($item, [
    "legacyArchiveId"=>7, "legacyArchiveFile"=>"assets/images/legacy.png",
    "legacyArchiveCollection"=>"2024/01", "legacyArchiveCaption"=>"Example", "legacyArchiveCredit"=>"",
]);
Media\validateItem($legacy);
Media\validateItem(array_replace($legacy, ["status"=>"published"]));
if (Media\publiclyAvailable(array_replace($legacy, ["status"=>"published"]))) {
    throw new LogicException("Metadata alone bypassed archive rights.");
}
try { Media\assertMediaPublishable($legacy); throw new LogicException("Normal release bypassed archive rights."); }
catch (InvalidArgumentException) {}

$reviewedLegacy = array_replace($legacy, ["creator"=>"Reviewed author", "license"=>"Verified permission",
    "status"=>"published"]);
Media\validateItem($reviewedLegacy);
Media\assertMediaPublishable($reviewedLegacy);
try { Media\validateItem(array_replace($reviewedLegacy, ["legacyArchiveFile"=>"not-public.png"])); throw new LogicException("Invalid legacy path accepted."); }
catch (StorageException) {}
try { Media\validateItem(array_replace($reviewedLegacy, ["legacyArchiveId"=>null])); throw new LogicException("Partial archive metadata accepted."); }
catch (StorageException) {}

if (Media\publicItem($store,$id) !== null || Media\state($store)["revision"] !== $publish["revision"]) {
    throw new LogicException("Rejected update changed the library.");
}
// Simulate older stored state, including its matching historical snapshot.
$legacyState = $store->mediaState();
foreach ($legacyState["items"] as &$legacyItem) {
    if ($legacyItem["id"] === $id) { $legacyItem["status"] = "published"; }
}
unset($legacyItem);
foreach ($legacyState["versions"] as &$legacyVersion) {
    if ($legacyVersion["media_id"] === $id && $legacyVersion["version_number"] === $item["version"]) {
        $legacyVersion["snapshot"]["status"] = "published";
    }
}
unset($legacyVersion);
$store->saveMediaState($legacyState["revision"], $legacyState);
$legacyItem = Media\item($store, $id);
if ($legacyItem["status"] !== "published" || Media\publicItem($store,$id) !== null ||
    Media\fileFor($store, $legacyItem, "original") !== null ||
    Media\fileFor($store, $legacyItem, "original", true) === null) {
    throw new LogicException("Unreviewed legacy publication must remain manageable but private.");
}
Media\update($store, ["revision"=>Media\state($store)["revision"],"media_id"=>$id,
    "media_version"=>$legacyItem["version"]], "withdraw-media");
$draft = Media\item($store, $id);
if ($draft["status"] !== "draft" || $draft["version"] !== $legacyItem["version"] + 1 ||
    Media\publicItem($store,$id) !== null) {
    throw new LogicException("Rights-unknown publication was not withdrawable as a versioned draft.");
}
$publish = array_replace($publish, ["revision"=>Media\state($store)["revision"],"media_version"=>$draft["version"]]);
Media\update($store, array_replace($publish, ["alt_text"=>"", "creator"=>"", "license"=>""]), "save-media");
$emptyDraft = Media\item($store, $id);
if ($emptyDraft["status"] !== "draft" || $emptyDraft["altText"] !== "" || Media\publicItem($store,$id) !== null) {
    throw new LogicException("Incomplete draft should be editable but private.");
}
$publish = array_replace($publish, ["revision"=>Media\state($store)["revision"],"media_version"=>$emptyDraft["version"]]);
try { Media\update($store,$publish,"publish-media"); throw new LogicException("Incomplete draft published."); }
catch (InvalidArgumentException) {}
Media\update($store,array_replace($publish,["alt_text"=>"Archivtest","creator"=>"Test author","license"=>"Test reuse permission"]),"save-media");
Media\update($store,array_replace($publish,["revision"=>Media\state($store)["revision"],
    "media_version"=>Media\item($store,$id)["version"]]),"publish-media");
if (Media\publicItem($store,$id) === null) { throw new LogicException("Reviewed image failed to publish."); }
''', str(picture), env=archive)

    run(php, source, "-d", "memory_limit=1024M", "-r", r'''
require "app/starter.php";
require "app/backup.php";
use HybridCms\Media as Media;
$store = starterStorage();
for ($i=0; $i<5; $i++) {
    Media\storeBytes($store, "%PDF-1.4\n" . str_repeat(" ",6*1024*1024-9), "archive-$i.pdf",
        ["revision"=>Media\state($store)["revision"]]);
}
$long = '["' . str_repeat("x",33554432) . '",';
HybridCms\Backup\assertArchiveJsonSize($long . '"quotes: \\" and commas ,,",0]');
try {
    HybridCms\Backup\assertArchiveJsonSize($long . str_repeat("0,",1000001) . "0]");
    throw new LogicException("Large JSON's structural complexity was not bounded.");
} catch (HybridCms\Backup\BackupFileException) {}
''', env=archive)
    large = directory / "archive-backup.json"
    exported = subprocess.run([php, "-d", "memory_limit=1024M", "bin/export-backup.php", str(large)],
                             cwd=source, env=archive, text=True, capture_output=True, timeout=30, check=False)
    check(exported.returncode == 0, exported.stderr)
    check(large.stat().st_size > 32*1024*1024, "Fixture must exceed the conventional raw backup cap.")
    restored = directory / "archive-target"
    restored.mkdir()
    make_fixture(php, restored, "json", archive)

    def rejected(target_env, limit="1024M"):
        return subprocess.run([php, "-d", "memory_limit=" + limit, "bin/import-backup.php",
                               str(large), "--confirm-empty-target"], cwd=restored, env=target_env,
                              text=True, capture_output=True, timeout=30, check=False)

    for target_env, memory_limit in ((default, "1024M"), (archive, "128M")):
        result = rejected(target_env, memory_limit)
        check(result.returncode == 1 and "Archivprofil" in result.stderr, result.stderr)
    imported = rejected(archive)
    check(imported.returncode == 0, imported.stderr)
    restored_bytes = sum(p.stat().st_size for p in (restored / "var" / "media").glob("*/*"))
    check(restored_bytes > 30 * 1024 * 1024, "The archive roundtrip lost private media files.")


def metadata_editor_test(php, directory, env):
    site = directory / "metadata-editor"
    site.mkdir()
    make_fixture(php, site, "json", env)
    password = secrets.token_urlsafe(24)
    run(php, site, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=env)
    marker = "Unbekannt – bitte prüfen"

    with serve(php, site, env) as host:
        client = Client(host)
        _, login, _ = client.request("/admin.php")
        status, _, _ = client.request("/admin.php", {"action": "login", "csrf": csrf(login), "password": password})
        check(status == 303, "Could not log in to media metadata fixture.")
        route = "/admin.php?bereich=medien"

        def editor(path=route):
            status, html, _ = client.request(path)
            check(status == 200, f"Media editor failed: {path} (HTTP {status}).")
            return html

        def post(data, ids=()):
            pairs = list(data.items()) + [("media_ids[]", i) for i in ids]
            return request_bytes(client, route, urlencode(pairs).encode(),
                                 {"Content-Type": "application/x-www-form-urlencoded"})[0]

        def controls(action, **fields):
            html = editor()
            return {"action": action, "revision": revision(html), "csrf": csrf(html), **fields}

        initial = controls("upload-media", title="First metadata fixture", description="Searchable amber description",
                           category="photo", alt_text="Synthetic image", creator=marker, license=marker)
        check(multipart(client, initial, "photos.png", "image/png", PNG)[0] == 303, "Draft upload failed.")
        second = controls("upload-media", alt_text="Another fixture", creator="Initial Author", license="Test rights")
        check(multipart(client, second, "second.png", "image/png", PNG)[0] == 303, "Legacy-style upload failed.")

        sorted_list = editor(route + "&media_sort=title&media_view=list")
        check('data-view="list"' in sorted_list and '"grid" selected' not in sorted_list,
              "Media list was not selected using the query.")
        check(sorted_list.index("First metadata fixture") < sorted_list.index("second.png"),
              "Alphabetical order is incorrect.")
        check('aria-label="Medienübersicht"' in sorted_list and "<dt>Rechte prüfen</dt><dd>1</dd>" in sorted_list,
              "Rights overview did not count the unresolved fixture.")
        html = editor(route + "&media_rights=unknown&media_category=photo&media_search=amber")
        choice = re.search(r'<a href="([^"]*)"[^>]*data-media-view="list"', html)
        check(choice is not None, "A navigation target for the media list is missing.")
        url = html_markup.unescape(choice.group(1))
        params = parse_qs(urlsplit(url).query)
        check(params["media_view"] == ["list"] and params["media_rights"] == ["unknown"]
              and params["media_category"] == ["photo"] and params["media_search"] == ["amber"],
              "The list navigation target dropped active filters.")
        navigated = editor("/" + url)
        check('data-view="list"' in navigated and 'data-copy-reference="media:1"' in navigated
              and '<summary>Mehrfachbearbeitung</summary>' in navigated
              and "second.png" not in navigated,
              "Media editor lost layout, copy reference, bulk operation or filtered results.")
        check("First metadata fixture" in html and "second.png" not in html, "Combined rights/category/description query failed.")
        check('name="publish" value="1"' in html and "confirm_rights" not in html, "Unsafe or missing combined publish UI.")
        check("Ausgewählte Medien aktualisieren" in html, "Bulk form not available.")

        refused = controls("save-media", media_id=1, media_version=1, publish=1, confirm_rights=1,
                           title="MUST-NOT-BE-SAVED")
        check(post(refused) == 422, "A checkbox must not make archive rights valid.")
        check("MUST-NOT-BE-SAVED" not in editor(), "Refused combined save/publish mutated metadata.")
        check(request_bytes(client, "/media.php?id=1")[0] == 404, "Unreviewed media became public.")

        approved = controls("save-media", media_id=1, media_version=1, publish=1,
                            title="Reviewed <title>", creator="Reviewed Author", license="Verified permission")
        check(post(approved) == 303, "Atomic metadata save and publish failed.")
        html = editor()
        check("Reviewed &lt;title&gt;" in html and "Searchable amber description" in html,
              "Optional fields were lost or were not escaped.")
        check(request_bytes(client, "/media.php?id=1")[0] == 200, "Reviewed image did not become public.")
        check(request_bytes(client, "/media.php?id=2")[0] == 404, "Separate draft became public.")

        invalid = controls("bulk-update-media", creator="Should not persist", category="illustration")
        invalid_csrf = dict(invalid, csrf="wrong")
        check(post(invalid_csrf, ["1", "2"]) == 403, "Bulk update bypassed CSRF.")
        check(post(invalid, ["1", "1"]) == 422, "Bulk update accepted duplicate IDs.")
        check(post(invalid, [str(i) for i in range(1,202)]) == 422, "Bulk selection was not bounded.")
        check(post(invalid, ["1", "999"]) == 422, "Bulk update accepted a missing record.")
        rights_refused = dict(invalid, creator=marker)
        check(post(rights_refused, ["2", "1"]) == 422, "Bulk update put a rights placeholder on a public item.")
        check("Should not persist" not in editor() and "Reviewed Author" in editor(),
              "Rejected bulk operation mutated some rows.")

        valid = controls("bulk-update-media", creator="Shared Author", category="illustration")
        check(post(valid, ["1", "2"]) == 303, "Atomic bulk metadata update failed.")
        check(post(valid, ["1", "2"]) == 409, "Stale bulk revision unexpectedly accepted.")
        html = editor(route + "&media_category=illustration&media_rights=known")
        check("Reviewed &lt;title&gt;" in html and "second.png" in html and html.count("Shared Author") >= 2,
              "Bulk category or rights filter failed.")
        check("Searchable amber description" in html and "Verified permission" in html,
              "Omitted metadata was overwritten during bulk edit.")
        check(request_bytes(client, "/media.php?id=1")[0] == 200 and request_bytes(client, "/media.php?id=2")[0] == 404,
              "Bulk editing changed visibility.")

        withdraw = controls("withdraw-media", media_id=1, media_version=3)
        check(post(withdraw) == 303, "Withdrawing a tagged medium failed.")
        check("Searchable amber description" in editor(route + "&media_category=illustration"),
              "Withdrawal removed existing media metadata.")
        check(request_bytes(client, "/media.php?id=1")[0] == 404, "Withdrawn item stayed public.")

    backup = directory / "metadata-editor.json"
    run(php, site, "bin/export-backup.php", str(backup), env=env)
    data = json.loads(backup.read_text(encoding="utf-8"))["data"]["media_state"]
    first = next(item for item in data["items"] if item["id"] == 1)
    check(first["title"] == "Reviewed <title>" and first["description"] == "Searchable amber description"
          and first["category"] == "illustration", "Backup omitted edited media metadata.")
    versions = [v for v in data["versions"] if v["media_id"] == 2]
    check("category" not in versions[0]["snapshot"] and versions[1]["snapshot"]["category"] == "illustration",
          "A legacy optional-field snapshot was overwritten.")


def office_package(part):
    package = io.BytesIO()
    with zipfile.ZipFile(package, "w") as archive:
        archive.writestr("[Content_Types].xml", "<Types/>")
        archive.writestr(part, "<document/>")
    return package.getvalue()


def sample_downloads():
    wav = (b"RIFF" + struct.pack("<I", 38) + b"WAVEfmt "
           + struct.pack("<IHHIIHH", 16, 1, 1, 8000, 16000, 2, 16)
           + b"data" + struct.pack("<I", 2) + b"\0\0")
    return {
        "sample.mp3": ((bytes.fromhex("fffb9064") + bytes(413)) * 3, "audio/mpeg", "audio"),
        "sample.ogg": (b"OggS" + bytes([0, 2]) + bytes(20) + bytes([1, 30, 1]) + b"vorbis" + bytes(23),
                       "audio/ogg", "audio"),
        "sample.wav": (wav, "audio/wav", "audio"),
        "sample.mp4": (bytes.fromhex("00000018667479706d703432000000006d70343269736f6d"), "video/mp4", "video"),
        "sample.webm": (bytes.fromhex("1a45dfa39f4286810142f7810142f2810442f381084282847765626d"),
                        "video/webm", "video"),
        "sample.docx": (office_package("word/document.xml"),
                        "application/vnd.openxmlformats-officedocument.wordprocessingml.document", "document"),
        "sample.xlsx": (office_package("xl/workbook.xml"),
                        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "document"),
        "sample.pptx": (office_package("ppt/presentation.xml"),
                        "application/vnd.openxmlformats-officedocument.presentationml.presentation", "document"),
        "sample.txt": ("Ein öffentlicher Testtext.\n".encode(), "text/plain", "document"),
        "sample.csv": (b"name,value\none,two\n", "text/csv", "document"),
    }


def check_download(client, ident, expected, mime, *, method="GET"):
    path = f"/media.php?id={ident}" + ("&download=1" if mime.startswith("audio/") else "")
    status, body, headers = request_bytes(client, path, method=method)
    check(status == 200 and body == (expected if method == "GET" else b"") and
          headers.get_content_type() == mime and
          headers.get("Content-Length") == str(len(expected)) and
          headers.get("Content-Disposition", "").startswith("attachment;") and
          headers.get("Cache-Control") == "no-store" and
          headers.get("X-Content-Type-Options") == "nosniff",
          f"Incorrect controlled download for {mime} ({method}, {status}).")


def image_metadata_test(php, directory, backend, env):
    home = directory / "image-metadata"
    home.mkdir()
    make_fixture(php, home, backend, env)
    password = secrets.token_urlsafe(24)
    run(php, home, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=env)
    jpeg = base64.b64decode(run(php, home, "-r", r'''
$image = imagecreatetruecolor(2, 1);
imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
ob_start(); imagejpeg($image); echo base64_encode(ob_get_clean());
''', env=env))
    entry = lambda tag, kind, count, value: struct.pack("<HHI", tag, kind, count) + value
    header = struct.pack("<2sHI", b"II", 42, 8)
    ifd = (struct.pack("<H", 2)
           + entry(0x0112, 3, 1, struct.pack("<HH", 6, 0))
           + entry(0x8825, 4, 1, struct.pack("<I", 38)) + bytes(4))
    gps = (struct.pack("<H", 4)
           + entry(1, 2, 2, b"S\0\0\0")
           + entry(2, 5, 3, struct.pack("<I", 92))
           + entry(3, 2, 2, b"W\0\0\0")
           + entry(4, 5, 3, struct.pack("<I", 116)) + bytes(4)
           + struct.pack("<IIIIII", 53, 1, 1, 1, 30, 1)
           + struct.pack("<IIIIII", 8, 1, 30, 1, 0, 1))
    exif = b"Exif\0\0" + header + ifd + gps
    marker = b"private geographic synthetic note"
    original = (jpeg[:2] + b"\xff\xe1" + struct.pack(">H", len(exif) + 2) + exif
                + b"\xff\xfe" + struct.pack(">H", len(marker) + 2) + marker + jpeg[2:])
    with serve(php, home, env) as host:
        editor = Client(host)
        guest = Client(host)
        _, login, _ = editor.request("/admin.php")
        status, _, _ = editor.request("/admin.php", {"action": "login", "csrf": csrf(login), "password": password})
        check(status == 303, "Metadata fixture login failed.")
        _, page, _ = editor.request("/admin.php?bereich=medien")
        status, _, _ = multipart(editor, {
            "action": "upload-media", "csrf": csrf(page), "revision": revision(page),
            "alt_text": "GPS test", "creator": "GPS author", "license": "Test license",
        }, "gps.jpg", "image/jpeg", original)
        check(status == 303, "JPEG with GPS metadata could not be uploaded.")
        status, _, _ = request_bytes(guest, "/admin-media-metadata.php?id=1")
        check(status == 404, "Private EXIF endpoint was accessible without authentication.")
        status, raw, headers = request_bytes(editor, "/admin-media-metadata.php?id=1")
        metadata = json.loads(raw)
        check(status == 200 and "no-store" in headers.get("Cache-Control", "") and metadata["latitude"] == "-53.025" and metadata["longitude"] == "-8.5"
              and metadata["technical"]["Ausrichtung"] == "6", "GPS or image orientation was not read correctly.")
        _, page, _ = editor.request("/admin.php?bereich=medien")
        check('name="latitude" inputmode="decimal" value=""' in page and "-53.025" not in page
              and "data-media-inspect-apply" in page and "data-media-zoom" in page,
              "Opening an EXIF inspector must not prefill or persist GPS.")
        check(request_bytes(editor, "/admin-media-metadata.php?id=1", method="POST")[0] == 405,
              "Metadata endpoint accepts writes.")
        fields = {"action": "save-media", "csrf": csrf(page), "revision": revision(page),
                  "media_id": "1", "media_version": "1", "location": "Private location",
                  "source_url": "https://example.test/source", "target_url": "https://example.test/target",
                  "latitude": "-91", "longitude": "-8.5"}
        check(editor.request("/admin.php", fields)[0] == 422, "Invalid GPS latitude was accepted.")
        fields["latitude"] = "-53,025"
        fields["source_url"] = "javascript:alert(1)"
        check(editor.request("/admin.php", fields)[0] == 422, "Invalid source URL was accepted.")
        fields["source_url"] = "https://example.test/source"
        check(editor.request("/admin.php", fields)[0] == 303, "Private image metadata could not be saved.")
        perform_action(editor, "publish-media", 1, 2)
        status, public_bytes, _ = request_bytes(guest, "/media.php?id=1")
        check(status == 200 and b"Exif\0\0" not in public_bytes and marker not in public_bytes and public_bytes != original,
              "Public image exposed original EXIF data.")
        dimensions = run(php, home, "-r",
                         '$i=getimagesizefromstring(base64_decode($argv[1])); echo $i[0],"x",$i[1];',
                         base64.b64encode(public_bytes).decode(), env=env)
        check(dimensions == "1x2", "Public JPEG lost its EXIF orientation.")
        cached_status, cached_bytes, _ = request_bytes(guest, "/media.php?id=1")
        cache = list((home / "var" / "public-image-cache").glob("*.cache"))
        check(cached_status == 200 and cached_bytes == public_bytes and len(cache) > 0
              and len(cache) <= 256, "The bounded public image cache did not retain the sanitized copy.")
        for variant in ("thumbnail", "medium", "large"):
            status, public_bytes, _ = request_bytes(guest, f"/media.php?id=1&variant={variant}")
            check(status == 200 and b"Exif\0\0" not in public_bytes,
                  f"Public {variant} exposed original EXIF data.")
        check(request_bytes(editor, "/media.php?id=1&preview=1")[1] == original,
              "Authenticated preview did not preserve the private original.")
        status, raw, _ = request_bytes(guest, "/admin-media-metadata.php?id=1")
        check(status == 404 and not raw, "Publication changed inspector permissions.")
        no_exif = run(php, home, "-d", "disable_functions=exif_read_data", "-r", r'''
require "app/starter.php";
$store = starterStorage();
$a = HybridCms\Media\item($store, 1, true);
$raw = $store->readMediaFile($a["path"]);
$tech = HybridCms\Media\imageMetadata($raw, "image/jpeg");
$clean = HybridCms\Media\fileFor($store, $a, "original")["bytes"];
if (isset($tech["latitude"]) || !isset($tech["technical"]["Abmessungen"]) ||
    strpos($clean, "Exif\0\0") !== false || getimagesizefromstring($clean) === false) {
    throw new LogicException("Optional EXIF absence broke private analysis or sanitized public output.");
}
''', env=env)
        check(not no_exif, "No-EXIF PHP fixture did not complete.")
        # JPEGs without EXIF remain uploadable, inspectable and publishable.
        _, page, _ = editor.request("/admin.php?bereich=medien")
        status, _, _ = multipart(editor, {
            "action": "upload-media", "csrf": csrf(page), "revision": revision(page),
            "alt_text": "Plain JPEG", "creator": "Fixture", "license": "Fixture permissions",
        }, "plain.jpg", "image/jpeg", jpeg)
        check(status == 303, "Plain JPEG upload needs optional EXIF.")
        perform_action(editor, "publish-media", 2, 1)
        status, raw, _ = request_bytes(editor, "/admin-media-metadata.php?id=2")
        check(status == 200 and "latitude" not in json.loads(raw) and
              request_bytes(guest, "/media.php?id=2")[0] == 200,
              "Plain JPEG without EXIF failed inspection or public delivery.")
    backup = directory / "image-metadata.json"
    run(php, home, "bin/export-backup.php", str(backup), env=env)
    item = json.loads(backup.read_text(encoding="utf-8"))["data"]["media_state"]["items"][0]
    check(item["latitude"] == "-53.025" and item["longitude"] == "-8.5"
          and item["location"] == "Private location" and item["source_url"] == "https://example.test/source"
          and item["target_url"] == "https://example.test/target", "Backup omitted private metadata.")



def extended_download_test(php, directory, home, backend, env, password):
    target_backend = "sqlite" if backend == "mariadb" else backend
    route = "/admin.php?bereich=medien"
    downloads = sample_downloads()
    ids = {}

    with serve(php, home, env) as host:
        client, guest = Client(host), Client(host)
        _, login, _ = client.request("/admin.php")
        status, _, _ = client.request("/admin.php", {
            "action": "login", "csrf": csrf(login), "password": password,
        })
        check(status == 303, "Media editor login failed.")
        for name, (payload, mime, kind) in downloads.items():
            status, editor, _ = client.request(route)
            fields = {"action": "upload-media", "csrf": csrf(editor), "revision": revision(editor)}
            status, body, _ = multipart(client, fields, name, "application/octet-stream", payload)
            check(status == 303, f"Upload {name} failed ({status}): {body.decode('utf-8', 'replace')}")
            status, editor, _ = client.request(route + "&media_type=" + kind)
            card = re.search(
                rf'<article class="admin-media-card"[^>]*>(?:(?!</article>).)*'
                rf'<h3>{re.escape(name)}</h3>(?:(?!</article>).)*</article>', editor, re.S,
            )
            check(status == 200 and card, f"{name} is absent from {kind} filter.")
            ident = int(re.search(r'<code>media:(\d+)</code>', card.group(0)).group(1))
            ids[name] = ident
            check(request_bytes(guest, f"/media.php?id={ident}")[0] == 404 and
                  request_bytes(guest, f"/media.php?id={ident}&preview=1")[0] == 404,
                  f"Guest accessed private {name}.")
            check(request_bytes(client, f"/media.php?id={ident}&preview=1")[1] == payload,
                  f"Authorized preview failed for {name}.")
            perform_action(client, "publish-media", ident, 1)
            check_download(guest, ident, payload, mime)
            check_download(guest, ident, payload, mime, method="HEAD")
            check(request_bytes(guest, f"/media.php?id={ident}&variant=thumbnail")[0] == 404,
                  f"Unexpected download variant for {name}.")
        _, editor, _ = client.request(route)
        for name, data in (
            ("unsupported.txt", b"<html><p>This is HTML.</p></html>"),
            ("mislabelled.xlsx", downloads["sample.docx"][0]),
            ("unsupported.zip", downloads["sample.docx"][0]),
            ("mislabelled.mp3", downloads["sample.txt"][0]),
        ):
            status, _, _ = multipart(client, {
                "action": "upload-media", "csrf": csrf(editor), "revision": revision(editor),
            }, name, "application/octet-stream", data)
            check(status == 422, f"Mismatched file {name} was accepted.")
        audio_id = ids["sample.mp3"]
        audio = downloads["sample.mp3"][0]
        path = f"/media.php?id={audio_id}"
        status, body, headers = request_bytes(guest, path)
        check(status == 200 and body == audio and headers.get_content_type() == "audio/mpeg"
              and headers.get("Content-Disposition") == "inline" and headers.get("Accept-Ranges") == "bytes",
              "Published audio did not provide the native playback representation.")
        for request_range, expected, first, last in (
            ("bytes=0-3", audio[:4], 0, 3),
            ("bytes=4-", audio[4:], 4, len(audio)-1),
            ("bytes=-3", audio[-3:], len(audio)-3, len(audio)-1),
            ("bytes=0-9999999999999999999999", audio, 0, len(audio)-1),
        ):
            status, body, headers = request_bytes(guest, path, headers={"Range":request_range})
            check(status == 206 and body == expected and headers.get("Content-Length")==str(len(expected))
                  and headers.get("Content-Range")==f"bytes {first}-{last}/{len(audio)}",
                  f"Audio range was not exact: {request_range}")
        for request_range in ("bytes=9-3", "bytes=-0", "bytes=999999999999999999999-", "bytes=0-1,3-4"):
            status, body, headers = request_bytes(guest, path, headers={"Range":request_range})
            check(status == 416 and not body and headers.get("Content-Range")==f"bytes */{len(audio)}",
                  "Invalid or unsupported multi-range was not rejected.")
        status, body, headers = request_bytes(guest, path, method="HEAD", headers={"Range":"bytes=0-3"})
        check(status == 200 and not body and headers.get("Content-Length")==str(len(audio)),
              "HEAD did not retain complete media metadata.")
        status, body, _ = request_bytes(guest, path, headers={"Range":"bytes=0-3","If-Range":'"old"'})
        check(status == 200 and body == audio, "If-Range without a validator returned a partial representation.")
        rendered_audio = run(
            php, home, "-r",
            'require "app/starter.php"; echo renderBody("[Synthetic audio](media:" . $argv[1] . ")", "structured");',
            str(audio_id), env=env,
        )
        check(f'<audio controls preload="none" aria-label="Audio abspielen: Synthetic audio">'
              f'<source src="media.php?id={audio_id}&amp;variant=original" type="audio/mpeg"></audio>' in rendered_audio
              and f'href="media.php?id={audio_id}&amp;variant=original&amp;download=1" download' in rendered_audio,
              "Published audio markup omitted the accessible player or explicit attachment link.")
        perform_action(client, "withdraw-media", audio_id, 2)
        for hidden_path in (path, path+"&download=1", path+"&preview=1"):
            check(request_bytes(guest, hidden_path, headers={"Range":"bytes=0-3"})[0]==404,
                  "A withdrawn/private audio representation was disclosed.")
        hidden_audio = run(
            php, home, "-r",
            'require "app/starter.php"; echo renderBody("[Synthetic audio](media:" . $argv[1] . ")", "structured");',
            str(audio_id), env=env,
        )
        check("<audio" not in hidden_audio and "href=" not in hidden_audio,
              "Withdrawn audio remained in public markup.")
        perform_action(client, "publish-media", audio_id, 3)
        ident = ids["sample.csv"]
        render_code = (
            'require "app/starter.php"; echo renderBody("[Laden](media:" . $argv[1] . ")", "structured");'
        )
        markup = run(php, home, "-r", render_code, str(ident), env=env)
        check(f'href="media.php?id={ident}&amp;variant=original"' in markup, "Download link is missing.")
        _, structured, _ = client.request("/admin.php?strukturiert=0")
        status, _, headers = client.request("/admin.php?strukturiert=0", {
            "action": "save-structured", "csrf": csrf(structured),
            "structured_id": "0", "structured_version": "0",
            "structured_type": "reference", "structured_slug": "download-reference",
            "structured_title": "Download reference", "structured_summary": "",
            "structured_body": f"[Laden](media:{ident})", "structured_image": "",
            "structured_target": "",
        })
        check(status == 303, "Could not save an article with a download link.")
        structured_id = parse_qs(urlsplit(headers["Location"]).query)["strukturiert"][0]
        _, structured, _ = client.request(f"/admin.php?strukturiert={structured_id}")
        version = re.search(r'name="structured_version" value="(\d+)"', structured)
        check(version is not None, "Structured version missing.")
        status, _, _ = client.request("/admin.php", {
            "action": "publish-structured", "csrf": csrf(structured),
            "structured_id": structured_id, "structured_version": version.group(1),
        })
        check(status == 303, "Could not publish the article with the download link.")
        href = f'href="media.php?id={ident}&amp;variant=original"'
        status, html, _ = guest.request("/structured.php?slug=download-reference")
        check(status == 200 and href in html, "Public article does not provide the new download.")
        perform_action(client, "withdraw-media", ident, 2)
        markup = run(php, home, "-r", render_code, str(ident), env=env)
        check("Laden" in markup and "href=" not in markup and request_bytes(guest, f"/media.php?id={ident}")[0] == 404,
              "Withdrawing a file did not hide both the link and direct download.")
        status, html, _ = guest.request("/structured.php?slug=download-reference")
        check(status == 200 and "Laden" in html and href not in html,
              "Public article kept a withdrawn download link.")
        delete_id = ids.pop("sample.txt")
        perform_action(client, "delete-media", delete_id, 2)
        check(not list((home / "var" / "media").glob("*/original.txt")),
              "Deleting a document did not remove its managed file.")

    backup = directory / "downloads.zip"
    run(php, home, "-r", r"""
require "app/starter.php"; require "app/backup-zip.php";
$file = HybridCms\Backup\createZipBackup(starterStorage());
if (!copy($file, $argv[1]) || !unlink($file)) { throw new RuntimeException("ZIP export failed."); }
""", str(backup), env=env)
    with zipfile.ZipFile(backup) as archive:
        media_entries = [name for name in archive.namelist() if name.startswith("media/")]
        expected = sorted(
            ["original.png", "thumbnail.png", "medium.png", "large.png", "original.pdf"]
            + ["original." + name.rsplit(".", 1)[1] for name in ids]
        )
        check(sorted(name.rsplit("/", 1)[1] for name in media_entries) == expected,
              "ZIP backup omitted a managed download or included an obsolete one.")
    target = directory / "downloads-restored"
    target.mkdir()
    make_fixture(php, target, target_backend, env)
    run(php, target, "-r", r"""
require "app/starter.php"; require "app/backup-zip.php";
HybridCms\Backup\importZipBackup(starterStorage(), $argv[1]);
""", str(backup), env=env)
    with serve(php, target, env) as host:
        guest = Client(host)
        for name, ident in ids.items():
            if name == "sample.csv":
                check(request_bytes(guest, f"/media.php?id={ident}")[0] == 404,
                      "Withdrawn download became public on ZIP restore.")
            else:
                check_download(guest, ident, *downloads[name][:2])


def large_document_test(php, directory, backend, env):
    default = dict(env)
    default.pop("CMS_MEDIA_LIBRARY_PROFILE", None)
    archive = dict(default, CMS_MEDIA_LIBRARY_PROFILE="archive")
    ini = directory / "large-document-ini"
    ini.mkdir()
    (ini / "limits.ini").write_text(
        "upload_max_filesize=101M\npost_max_size=110M\nmemory_limit=512M\n", encoding="ascii")
    # Keep PHP's distribution-configured extensions, add fixture limits last.
    archive["PHP_INI_SCAN_DIR"] = os.pathsep + str(ini)
    default["PHP_INI_SCAN_DIR"] = os.pathsep + str(ini)
    home = directory / "large-document-source"
    home.mkdir()
    make_fixture(php, home, backend, archive)
    limits = r'''
require "app/backup-zip.php";
echo PHP_INT_SIZE, " ", HybridCms\Media\uploadLimit(), " ",
    HybridCms\Media\uploadLimit("image/png"), " ", HybridCms\Media\libraryLimit(), " ",
    HybridCms\Backup\zipBackupEntryLimit();
'''
    ordinary = run(php, home, "-r", limits, env=default).split()
    expanded = run(php, home, "-r", limits, env=archive).split()
    check(ordinary[1:] == ["8388608", "8388608", "16777216", "33554432"],
          "Standard upload, image, total or ZIP entry limits changed.")
    if expanded[0] != "8":
        check(expanded[1:] == ["8388608", "8388608", "134217728", "33554432"],
              "32-bit archive policy changed.")
        return
    check(expanded[1:] == ["104857600", "8388608", "1073741824", "104857600"],
          "64-bit archive limits do not separate documents and images.")

    # Rejecting an oversized standard document must leave the empty media state untouched.
    run(php, home, "-r", r'''
require "app/starter.php";
$store = starterStorage();
$revision = HybridCms\Media\state($store)["revision"];
try {
    HybridCms\Media\storeBytes($store, "%PDF-1.4\n" . str_repeat(" ", 8 * 1024 * 1024), "large.pdf", ["revision"=>$revision]);
    throw new LogicException("Oversized standard upload accepted.");
} catch (InvalidArgumentException $expected) {}
if (HybridCms\Media\state($store)["revision"] !== $revision) { throw new RuntimeException("Rejected upload modified state."); }
''', env=default)
    run(php, home, "-d", "memory_limit=128M", "-r", r'''
require "app/starter.php";
$store = starterStorage();
$revision = HybridCms\Media\state($store)["revision"];
try {
    HybridCms\Media\storeBytes($store, "%PDF-1.4\n" . str_repeat(" ", 8 * 1024 * 1024), "large.pdf", ["revision"=>$revision]);
    throw new LogicException("Large upload accepted with insufficient PHP memory.");
} catch (InvalidArgumentException $expected) {
    if (!str_contains($expected->getMessage(), "512 MiB")) { throw $expected; }
}
if (HybridCms\Media\state($store)["revision"] !== $revision) { throw new RuntimeException("Rejected upload modified state."); }
''', env=archive)

    password = secrets.token_urlsafe(24)
    run(php, home, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=archive)
    payload = PDF + b" " * (100 * 1024 * 1024 - len(PDF))
    with serve(php, home, archive) as host:
        client = Client(host)
        _, login, _ = client.request("/admin.php")
        status, _, _ = client.request("/admin.php", {
            "action": "login", "csrf": csrf(login), "password": password,
        })
        check(status == 303, "Large document fixture login failed.")
        _, editor, _ = client.request("/admin.php?bereich=medien")
        fields = {"action": "upload-media", "csrf": csrf(editor), "revision": revision(editor)}
        large_image = PNG + b" " * (8 * 1024 * 1024)
        status, _, _ = multipart(client, fields, "too-large.png", "image/png", large_image, timeout=120)
        check(status == 422, "Archive upload relaxed image byte limits.")
        status, _, _ = multipart(client, fields, "too-large.pdf", "application/pdf", payload + b" ", timeout=120)
        check(status == 422, "A document larger than 100 MiB was accepted.")
        status, _, _ = multipart(client, fields, "at-limit.pdf", "application/pdf", payload, timeout=120)
        check(status == 303, "A document of exactly 100 MiB was rejected.")
        check(request_bytes(client, "/media.php?id=1")[0] == 404, "Large draft document became public.")

    backup = directory / "large-document.zip"
    run(php, home, "-r", r'''
require "app/starter.php"; require "app/backup-zip.php";
$file = HybridCms\Backup\createZipBackup(starterStorage());
if (!copy($file, $argv[1]) || !unlink($file)) { throw new RuntimeException("ZIP export failed."); }
''', str(backup), env=archive)
    restored = directory / "large-document-restored"
    restored.mkdir()
    make_fixture(php, restored, backend, archive)
    run(php, restored, "-r", r'''
require "app/starter.php"; require "app/backup-zip.php";
$store = starterStorage();
HybridCms\Backup\importZipBackup($store, $argv[1]);
$item = HybridCms\Media\item($store, 1);
$prefix = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer <<>>\n%%EOF\n";
if ($item === null || $item["status"] !== "draft" || HybridCms\Media\publicItem($store, 1) !== null ||
    $item["size"] !== 100 * 1024 * 1024 || $store->readMediaFile($item["path"]) !==
        $prefix . str_repeat(" ", 100 * 1024 * 1024 - strlen($prefix))) {
    throw new RuntimeException("Large draft document was not restored intact and private.");
}
''', str(backup), env=archive)


def youtube_video_test(php, directory, backend, env):
    home = directory / "youtube-media"
    home.mkdir()
    make_fixture(php, home, backend, env)
    password = secrets.token_urlsafe(24)
    run(php, home, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=env)
    with serve(php, home, env) as host:
        client = Client(host)
        _, login, _ = client.request("/admin.php")
        status, _, _ = client.request("/admin.php", {
            "action": "login", "csrf": csrf(login), "password": password,
        })
        check(status == 303, "YouTube media fixture login failed.")
        _, editor, _ = client.request("/admin.php?bereich=medien")
        check("YouTube-Video einbetten" in editor, "YouTube embed form is missing.")
        invalid = {
            "action": "create-youtube-media", "csrf": csrf(editor), "revision": revision(editor),
            "video_url": "https://example.test/embed/AbCdEf12345", "title": "Invalid source",
        }
        check(client.request("/admin.php?bereich=medien", invalid)[0] == 422,
              "A non-YouTube video URL was accepted.")
        _, editor, _ = client.request("/admin.php?bereich=medien")
        fields = {
            "action": "create-youtube-media", "csrf": csrf(editor), "revision": revision(editor),
            "video_url": "https://www.youtube.com/embed/AbCdEf12345",
            "title": "Synthetic video A",
        }
        status, _, _ = client.request("/admin.php?bereich=medien", fields)
        check(status == 303, "YouTube video entry could not be created.")
        _, editor, headers = client.request("/admin.php?bereich=medien")
        check("Synthetic video A" in editor
              and "https://www.youtube-nocookie.com/embed/AbCdEf12345?rel=0" in editor
              and "Entwurf" in editor
              and "frame-src 'self' https://www.youtube-nocookie.com" in headers.get("Content-Security-Policy", ""),
              "YouTube draft, privacy-enhanced embed or admin frame policy is missing.")
        try:
            run(php, home, "-r", r'''
try {
    require "app/starter.php";
    require "app/backup.php";
    require_once "app/media.php";
    $store = starterStorage();
    $state = HybridCms\Media\state($store);
    $files = HybridCms\Media\exportFiles($store, $state);
    HybridCms\Media\validateFileBundle($state, $files);
    if (count($files) !== 1 || $files[0]["files"] !== []) {
        throw new LogicException("URL-only media backup did not retain an empty file bundle.");
    }
} catch (Throwable $error) {
    fwrite(STDOUT, get_class($error) . ": " . $error->getMessage());
    exit(1);
}
''', env=env)
        except subprocess.CalledProcessError as error:
            raise AssertionError(error.stdout + error.stderr) from error
        _, editor, _ = client.request("/admin.php?bereich=medien")
        second = {
            "action": "create-youtube-media", "csrf": csrf(editor), "revision": revision(editor),
            "video_url": "https://youtu.be/ZyXwVu98765", "title": "Synthetic video B",
        }
        check(client.request("/admin.php?bereich=medien", second)[0] == 303,
              "A youtu.be video URL could not be created.")
        perform_action(client, "publish-media", 2, 1)
        status, _, headers = request_bytes(client, "/media.php?id=2")
        check(status == 302 and headers.get("Location") == "https://www.youtube.com/watch?v=ZyXwVu98765",
              "A published URL-only video did not redirect to its YouTube source.")
        perform_action(client, "delete-media", 2, 2)
        _, editor, _ = client.request("/admin.php?bereich=medien")
        status, _, _ = multipart(client, {
            "action": "attach-youtube-original", "csrf": csrf(editor), "revision": revision(editor),
            "media_id": "1", "media_version": "1",
        }, "original.webm", "video/webm",
            bytes.fromhex("1a45dfa39f4286810142f7810142f2810442f381084282847765626d"))
        check(status == 303, "Optional WebM original could not be attached.")
        status, original, headers = request_bytes(client, "/media.php?id=1&preview=1")
        check(status == 200 and original.startswith(bytes.fromhex("1a45dfa3"))
              and headers.get("Content-Type") == "video/webm",
              "Attached original was not available in the authenticated preview.")
        _, editor, _ = client.request("/admin.php?bereich=medien")
        duplicate = {
            "action": "create-youtube-media", "csrf": csrf(editor), "revision": revision(editor),
            "video_url": "https://youtu.be/AbCdEf12345", "title": "Duplicate",
        }
        check(client.request("/admin.php?bereich=medien", duplicate)[0] == 422,
              "Duplicate YouTube video was accepted.")

        _, editor, _ = client.request("/admin.php?bereich=medien")
        third = {
            "action": "create-youtube-media", "csrf": csrf(editor), "revision": revision(editor),
            "video_url": "https://youtu.be/QwErTy12345", "title": "Synthetic MP4",
        }
        check(client.request("/admin.php?bereich=medien", third)[0] == 303, "MP4 draft not created.")
        _, editor, _ = client.request("/admin.php?bereich=medien")
        mp4 = bytes.fromhex("00000018667479706d703432000000006d70343269736f6d")
        status, _, _ = multipart(client, {
            "action": "attach-youtube-original", "csrf": csrf(editor), "revision": revision(editor),
            "media_id": "3", "media_version": "1",
        }, "original.mp4", "video/mp4", mp4)
        check(status == 303, "Optional MP4 original could not be attached.")
        perform_action(client, "publish-media", 3, 2)
        status, original, headers = request_bytes(client, "/media.php?id=3")
        check(status == 200 and original == mp4 and headers.get("Content-Type") == "video/mp4",
              "Published MP4 original changed or redirected externally.")





def run_test(backend, php):
    storage_backend = "mysql" if backend == "mariadb" else backend
    env = fixture_env(storage_backend)
    with tempfile.TemporaryDirectory(prefix=f"cms09-{backend}-") as directory:
        home = Path(directory) / "source"
        home.mkdir()
        make_fixture(php, home, backend, env)
        run(php, home, "tests/cms-09-storage.php", env=env)
        password = secrets.token_urlsafe(24)
        run(php, home, "bin/set-password.php", input_text=f"{password}\n{password}\n", env=env)

        with serve(php, home, env) as host:
            client = Client(host)
            status, login, _ = client.request("/admin.php")
            check(status == 200, "Editor login page is unavailable.")
            status, _, _ = client.request("/admin.php", {
                "action": "login",
                "csrf": csrf(login),
                "password": password,
            })
            check(status == 303, "Editor login failed.")

            status, editor, _ = client.request("/admin.php?bereich=medien")
            check(status == 200 and "Medienbibliothek" in editor, "Media editor is unavailable.")
            fields = {
                "action": "upload-media",
                "csrf": csrf(editor),
                "revision": revision(editor),
                "alt_text": "Fixture image",
                "creator": "CMS test",
                "license": "Test license",
            }
            status, body, _ = multipart(client, fields, "fixture.png", "image/png", PNG)
            check(status == 303, f"Image upload failed ({status}): {body.decode('utf-8', 'replace')}")

            status, editor, _ = client.request("/admin.php?bereich=medien")
            image_match = re.search(r"media\.php\?id=(\d+)&amp;variant=thumbnail&amp;preview=1", editor)
            check(status == 200 and image_match, "Uploaded image is absent from the editor.")
            image_id = int(image_match.group(1))
            check("thumbnail 1×1" in editor, "The image variant preview metadata is missing.")
            check(f"media:{image_id}</code>" in editor and "variant=large&amp;preview=1" in editor,
                  "The media reference or variant preview links are missing.")
            image_directory = next((home / "var" / "media").iterdir())
            check(re.fullmatch(r"[a-f0-9]{32}", image_directory.name) and
                  {path.name for path in image_directory.iterdir()} ==
                  {"original.png", "thumbnail.png", "medium.png", "large.png"},
                  "Original and variants must share the private storage-key directory.")
            for variant in ("original", "thumbnail", "medium", "large"):
                for method in ("GET", "HEAD"):
                    status, body, headers = request_bytes(
                        client, f"/media.php?id={image_id}&variant={variant}", method=method
                    )
                    check(status == 404 and not body and headers.get("Content-Disposition") is None
                          and headers.get("Content-Length") is None,
                          f"Draft image {variant} exposed file data or headers.")
            status, body, _ = request_bytes(client, f"/media/{image_directory.name}/original.png")
            check(status == 404 and body != PNG, "Draft image has a direct public file address.")
            status, body, headers = request_bytes(
                client, f"/media.php?id={image_id}&variant=thumbnail&preview=1"
            )
            check(status == 200 and body and headers.get("Cache-Control") == "no-store",
                  "Authenticated image preview failed.")
            guest = Client(host)
            status, body, _ = request_bytes(
                guest, f"/media.php?id={image_id}&variant=thumbnail&preview=1"
            )
            check(status == 404 and not body, "Unauthenticated image preview was exposed.")
            status, body, _ = request_bytes(
                client, f"/media.php?id={image_id}&variant=../../var/content.json"
            )
            check(status == 404 and not body, "An unapproved media variant was served.")

            status, structured_editor, _ = client.request("/admin.php?strukturiert=0")
            status, _, headers = client.request("/admin.php?strukturiert=0", {
                "action": "save-structured", "csrf": csrf(structured_editor),
                "structured_id": "0", "structured_version": "0",
                "structured_type": "reference", "structured_slug": "media-reference",
                "structured_title": "Media reference", "structured_summary": "",
                "structured_body": "", "structured_image": f"media:{image_id}",
                "structured_target": "",
            })
            check(status == 303, "Structured media association could not be saved.")
            structured_id = parse_qs(urlsplit(headers["Location"]).query)["strukturiert"][0]
            status, structured_editor, _ = client.request(f"/admin.php?strukturiert={structured_id}")
            match = re.search(r'name="structured_version" value="(\d+)"', structured_editor)
            check(status == 200 and match, "Structured editor revision is missing.")
            status, _, _ = client.request("/admin.php", {
                "action": "publish-structured", "csrf": csrf(structured_editor),
                "structured_id": structured_id, "structured_version": match.group(1),
            })
            check(status == 303, "Structured record could not be published.")
            status, public_page, _ = guest.request("/structured.php?slug=media-reference")
            check(status == 200 and f"media.php?id={image_id}" not in public_page
                  and "Fixture image" not in public_page and "CMS test" not in public_page,
                  "Draft media leaked through a published structured record.")

            perform_action(client, "publish-media", image_id, 1)
            status, body, _ = request_bytes(guest, f"/media/{image_directory.name}/original.png")
            check(status == 404 and body != PNG, "Published image gained a direct public file address.")
            for variant in ("thumbnail", "medium", "large"):
                status, body, headers = request_bytes(client, f"/media.php?id={image_id}&variant={variant}")
                check(status == 200 and body and headers.get_content_type() == "image/png"
                      and headers.get("Cache-Control") == "no-store",
                      f"Published {variant} has incorrect visibility or headers.")
            for path in ("/structured.php?slug=media-reference", "/structured.php"):
                status, public_page, _ = guest.request(path)
                check(status == 200 and 'alt="Fixture image"' in public_page and "CMS test" in public_page
                      and "srcset=" in public_page,
                      "Published structured output lost media alt text, credit or responsive variants.")
            markup = run(
                php,
                home,
                "-r",
                'require "app/starter.php"; echo \\HybridCms\\Media\\imageMarkup((int)$argv[1]);',
                str(image_id),
                env=env,
            )
            check('alt="Fixture image"' in markup and "srcset=" in markup and "media.php?id=" in markup,
                  "Public image markup is missing alt text or responsive variants.")
            check('width="1" height="1"' in markup,
                  "Lazy image markup must reserve its validated intrinsic dimensions.")

            status, editor, _ = client.request("/admin.php?bereich=medien")
            fields = {
                "action": "upload-media",
                "csrf": csrf(editor),
                "revision": revision(editor),
                "alt_text": "",
                "creator": "",
                "license": "",
            }
            status, body, _ = multipart(client, fields, "fixture.pdf", "application/pdf", PDF)
            check(status == 303, f"PDF upload failed ({status}): {body.decode('utf-8', 'replace')}")
            status, editor, _ = client.request("/admin.php?bereich=medien&media_type=pdf")
            pdf_match = re.search(r"Informationen und Metadaten.*?name=\"media_id\" value=\"(\d+)\"",
                                  editor, re.S)
            check(status == 200 and "fixture.pdf" in editor and pdf_match,
                  "PDF is missing from the filtered media list.")
            pdf_id = int(pdf_match.group(1))
            status, body, headers = request_bytes(client, f"/media.php?id={pdf_id}")
            check(status == 404 and not body and headers.get("Content-Disposition") is None
                  and headers.get("Content-Length") is None, "Draft PDF was served publicly.")
            pdf_directory = next(path for path in (home / "var" / "media").iterdir() if path != image_directory)
            status, body, _ = request_bytes(client, f"/media/{pdf_directory.name}/original.pdf")
            check(status == 404 and body != PDF, "Draft PDF has a direct public file address.")
            perform_action(client, "publish-media", pdf_id, 1)
            status, body, headers = request_bytes(client, f"/media.php?id={pdf_id}")
            check(status == 200 and body == PDF and headers.get_content_type() == "application/pdf"
                  and headers.get("Content-Disposition", "").startswith("attachment;")
                  and "filename*=UTF-8''fixture.pdf" in headers.get("Content-Disposition", ""),
                  "Published PDF download headers or bytes are incorrect.")
            (home / "app" / "site-theme.php").write_text(
                "<?php function hybridCmsSiteImageDetailsUrl(array $block): ?string {"
                "return 'bilddetails.php?medium=' . (int)$block['media_id']; }"
                f"function hybridCmsSiteManagedLocalImageId(string $source): ?int {{ return $source === 'assets/images/legacy.png' ? {image_id} : null; }}",
                encoding="utf-8",
            )
            rendered = run(
                php,
                home,
                "-r",
                'require "app/starter.php"; echo renderBody("![Inline](media:" . $argv[1] . ")\\n[Download](media:" . $argv[2] . ")", "structured");',
                str(image_id),
                str(pdf_id),
                env=env,
            )
            detail_link = f'href="bilddetails.php?medium={image_id}"'
            check('alt="Fixture image"' in rendered and "CMS test" in rendered
                  and detail_link in rendered
                  and f'href="media.php?id={pdf_id}&amp;variant=original"' in rendered,
                  "Classic content did not render media metadata or the PDF download link.")
            decorative = run(
                php, home, "-r",
                'require "app/starter.php"; echo renderBody("!{decorative}(media:" . $argv[1] . ")", "structured");',
                str(image_id), env=env,
            )
            check('alt=""' in decorative and "CMS test" in decorative and "srcset=" in decorative
                  and f"media.php?id={image_id}" in decorative and detail_link not in decorative,
                  "Decorative media did not use controlled variants, retain its credit, or stay unlinked.")

            linked_local = 'require "app/starter.php"; echo renderBody("![Original](assets/images/legacy.png)", "structured");'
            adopted = run(php, home, "-r", linked_local, env=env)
            check(f"media.php?id={image_id}" in adopted and "assets/images/legacy.png" not in adopted,
                  "A deployed legacy image mapping did not use controlled image rendering.")
            perform_action(client, "withdraw-media", image_id, 2)
            check(not run(php, home, "-r", linked_local, env=env).strip(),
                  "A withdrawn historic image fell back to unmanaged public markup.")
            status, body, _ = request_bytes(client, f"/media.php?id={image_id}&variant=medium")
            check(status == 404 and not body, "Withdrawn image variant is still publicly accessible.")
            decorative = run(
                php, home, "-r",
                'require "app/starter.php"; echo renderBody("!{decorative}(media:" . $argv[1] . ")", "structured");',
                str(image_id), env=env,
            )
            check("media:" not in decorative and "media.php" not in decorative and "CMS test" not in decorative,
                  "Decorative output exposed withdrawn media.")
            withdrawn = run(
                php, home, "-r",
                'require "app/starter.php"; echo renderBody("![Inline](media:" . $argv[1] . ")", "structured");',
                str(image_id), env=env,
            )
            check(not withdrawn.strip(), "The site adapter exposed withdrawn media.")

        backup = Path(directory) / "media-backup.json"
        run(php, home, "bin/export-backup.php", str(backup), env=env)
        exported = json.loads(backup.read_text(encoding="utf-8"))
        check(exported["schema_version"] == 3 and len(exported["data"]["media_files"]) == 2,
              "CMS-09 backup omitted the media file bundle.")
        check(not (home / "public" / "media").exists(), "Media files were placed inside public/.")

        target = Path(directory) / "target"
        target.mkdir()
        target_backend = "sqlite" if backend == "mariadb" else backend
        make_fixture(php, target, target_backend, env)
        run(php, target, "bin/import-backup.php", str(backup), "--confirm-empty-target", env=env)
        restored_files = list((target / "var" / "media").glob("*/*"))
        check(len(restored_files) == 5, "Backup restore did not recreate both originals and three image variants.")
        with serve(php, target, env) as host:
            restored = Client(host)
            status, body, headers = request_bytes(restored, "/media.php?id=2")
            check(status == 200 and body == PDF and headers.get_content_type() == "application/pdf",
                  "Restored published PDF is not available.")
            status, body, _ = request_bytes(restored, "/media.php?id=1&variant=thumbnail")
            check(status == 404 and not body, "Restored withdrawn image became publicly accessible.")

        youtube_video_test(php, Path(directory), target_backend, env)
        extended_download_test(php, Path(directory), home, backend, env, password)

        if backend == "json":
            archive_profile_test(php, Path(directory), home, env)
            large_document_test(php, Path(directory), backend, env)
            metadata_editor_test(php, Path(directory), env)
            image_metadata_test(php, Path(directory), backend, env)

    print(f"{backend}: CMS-09 upload, draft privacy, publication, withdrawal and backup restore passed.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mariadb"), required=True)
    parser.add_argument("--php", default="php")
    arguments = parser.parse_args()
    run_test(arguments.backend, arguments.php)
