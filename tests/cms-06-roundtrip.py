#!/usr/bin/env python3
"""Exercise the actual backup UI, CLI, restored data and offline switch with synthetic content."""

import argparse
import copy
import hashlib
import json
import os
import re
from pathlib import Path
import secrets
import shutil
import stat
import tempfile
import zipfile
from io import BytesIO
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request

from local_image_fixture import seed_local_images
from starter_behavior import (
    Browser, ROOT, check, cli, fixture_environment, get_csrf, serve, verify_unused_mariadb,
)

SITE = "Synthetic backup source"
PUBLIC = "Visible after backup roundtrip"
PRIVATE = "PRIVATE_EDITOR_BACKUP_MARKER"
SLUG = "backup-roundtrip"
CHILD_ONLY = "PRIVATE_STANDALONE_BACKUP_MARKER"
STRUCTURED_PRIVATE = "STRUCTURED_WORKING_BACKUP_MARKER"
MARKERS = (PRIVATE, CHILD_ONLY, STRUCTURED_PRIVATE, "DRAFT_CMS03_MARKER", "WITHDRAWN_CMS03_MARKER")

def raw_post(browser, path, fields, file=None):
    headers = {}
    if file is None:
        body = urlencode(fields).encode()
    else:
        boundary = "----HybridCms" + secrets.token_hex(16)
        body = bytearray()
        for name, value in fields.items():
            body.extend(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n".encode())
        field, filename, content = file
        body.extend(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{field}\"; filename=\"{filename}\"\r\n".encode())
        body.extend(b"Content-Type: application/zip\r\n\r\n")
        body.extend(content)
        body.extend(f"\r\n--{boundary}--\r\n".encode())
        headers["Content-Type"] = f"multipart/form-data; boundary={boundary}"
        body = bytes(body)
    request = Request(browser.base + path, data=body, headers=headers)
    try:
        response = browser.opener.open(request, timeout=15)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read(), response.headers


def upload_request(browser, op, csrf, body=b"", offset=None, key=None):
    headers = {"X-CMS-CSRF": csrf}
    if offset is not None:
        headers.update({"X-Backup-Offset": str(offset), "X-Backup-Key": key, "Content-Type": "application/octet-stream"})
    else:
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    request = Request(browser.base + "backup-upload.php?op=" + op, data=body, headers=headers)
    try:
        response = browser.opener.open(request, timeout=30)
    except HTTPError as error:
        response = error
    with response:
        return response.status, json.loads(response.read())

def install(parent, php, env, driver, name=SITE, password=None):
    target = parent / "install"
    target.mkdir(parents=True)
    for folder in ("app", "bin", "public"):
        shutil.copytree(ROOT / folder, target / folder)
    # Static deployment assets are separate from the database backup.
    seed_local_images(target, "reference.jpg", "backup-draft.jpg")
    (target / "var").mkdir()
    (target / "tests").mkdir()
    shutil.copyfile(ROOT / "tests/content-relations-fixture.php", target / "tests/content-relations-fixture.php")
    shutil.copyfile(ROOT / "tests/storage-extra-fixture.php", target / "tests/storage-extra-fixture.php")
    sessions = parent / "sessions"
    sessions.mkdir()
    if driver:
        cli(target, env, php, ["bin/setup.php", name, driver])
    if password is not None:
        cli(target, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
    return target, sessions


def save(editor, title, slug, body, status):
    return {**editor, "title": title, "slug": slug, "excerpt": "Synthetic summary",
            "body": body, "type": "post", "body_format": "plain", "status": status}


def fixture(root, sessions, env, php, password):
    fixture_ids = json.loads(cli(root, env, php, ["tests/content-relations-fixture.php"]))
    cli(root, env, php, ["tests/content-relations-fixture.php", "backup-private-edit",
                        *(str(fixture_ids[k]) for k in ("reference", "topic_a", "source", "draft"))])
    with serve(root, sessions, env, php, "backup-source") as base:
        admin = Browser(base)
        admin.sign_in(password)
        page = admin.request("admin.php", save(admin.editor(), "Unpublished first revision", SLUG,
                                               "Synthetic original draft", "draft"))
        editor = page[2].get("Location", "")
        check(page[0] == 303 and editor.startswith("admin.php?bearbeiten="), "Cannot create original CMS06 fixture")
        published = admin.request(editor, {**save(admin.editor(editor), PUBLIC, SLUG, "Visible synthetic body", "published"),
                                           "editorial_publication_date": "1984-02-29"})
        check(published[0] == 303, "Cannot publish the fixture's second revision")
        changed = admin.request(editor, {**save(admin.editor(editor), PRIVATE, "private-edit-address", "Private revised text", "draft"),
                                         "editorial_publication_date": "1992-03-01"})
        check(changed[0] == 303, "Cannot store the private edit of an already published record")
        alone = admin.request("admin.php", save(admin.editor(), CHILD_ONLY, "private-standalone", "Private separate body", "draft"))
        check(alone[0] == 303, "Cannot create standalone draft")
        csrf = get_csrf(admin.request("admin.php"))
        redirected = admin.request("admin.php", {"action": "save-redirect", "csrf": csrf, "redirect_old_path": "/legacy-backup",
                                  "redirect_new_path": "/" + SLUG, "redirect_source": "manual"})
        check(redirected[0] == 303, "Cannot create a retained public redirect")
        anonymous = Browser(base)
        assert_visible(anonymous)
        assert_scope_exports(admin, anonymous)
        assert_editorial_recovery(root, env, php, admin, anonymous)
        return admin.editor(editor)["id"]


def assert_visible(guest):
    article = guest.request("index.php?seite=" + SLUG)
    check(article[0] == 200 and PUBLIC in article[1], "Latest public revision was lost")
    check(all(marker not in article[1] for marker in MARKERS), "A private edit escaped into public HTML")
    check('datetime="1984-02-29"' in article[1] and "1992-03-01" not in article[1],
          "Public editorial publication date was lost or private date leaked")
    check(guest.request("index.php?seite=private-edit-address")[0] == 404, "Private address became public")
    check(guest.request("index.php?seite=private-standalone")[0] == 404, "Private record became public")
    redirects = guest.request("index.php?seite=legacy-backup")
    check(redirects[0] == 301 and (redirects[2].get("Location") or "").endswith("index.php?seite=" + SLUG),
          "An active public redirect was lost")
    project = guest.request("topics.php?slug=theme-one")
    check(project[0] == 200 and "Shared reference fixture" in project[1] and STRUCTURED_PRIVATE not in project[1],
          "Public relationship or published revision disconnected")
    catalog = guest.request("structured.php?type=reference")
    check(catalog[0] == 200 and 'src="assets/images/reference.jpg"' in catalog[1]
          and "backup-draft.jpg" not in catalog[1] and "example.test/backup-draft" not in catalog[1],
          "Backup restore changed the public image or exposed the working card.")


def admin_export(admin, **options):
    return admin.request("admin.php", {"action": "export-backup", "csrf": get_csrf(admin.request("admin.php")), **options})


def assert_scope_exports(admin, guest):
    guest_reply = admin_export(guest, backup_contents="1")
    check(guest_reply[0] == 403 and "application/json" not in guest_reply[2].get("Content-Type", ""),
          "Anonymous export was not denied")
    response = admin_export(admin, backup_contents="1", backup_versions="1", backup_relations="1", backup_redirects="1")
    check(response[0] == 200 and response[2].get("Cache-Control") == "no-store"
          and "attachment" in response[2].get("Content-Disposition", "") and all(m not in response[1] for m in (*MARKERS, "PRIVATE_PLUGIN_BACKUP_MARKER", "PRIVATE_CALCULATOR_BACKUP_MARKER")),
          "The public-only admin download includes private data or does not behave as a download")
    data = json.loads(response[1])["data"]
    check(len(data["content"]) == len(data["versions"]) == 1 and not data["working_drafts"]
          and len(data["structured_content"]) == 3 and len(data["structured_relations"]) == 2,
          "The public-only snapshot included private/withdrawn data or lost public relations")
    row = data["content"][0]
    check(row["slug"] == SLUG and row["title"] == PUBLIC and row["published_version_id"] == data["versions"][0]["id"],
          "Public-only export used the private editor projection")
    check(data["versions"][0]["snapshot"]["editorial_publication_date"] == "1984-02-29"
          and "1992-03-01" not in response[1], "Public-only backup leaked the draft date")
    no_history = json.loads(admin_export(admin, backup_contents="1", backup_drafts="1")[1])["data"]
    check(len(no_history["versions"]) == 3 and len(no_history["working_drafts"]) == 2,
          "Export without history dropped needed publication or editor base versions")
    check({v["id"] for v in no_history["versions"]} == {row["published_version_id"],
          *(d["base_version_id"] for d in no_history["working_drafts"])},
          "Export without history added irrelevant history or created an orphaned reference")
    structured = json.loads(admin_export(admin, backup_relations="1", backup_drafts="1", backup_versions="1")[1])["data"]
    check(not structured["content"] and not structured["versions"] and not structured["working_drafts"]
          and len(structured["structured_relations"]) == 3 and len(structured["structured_versions"]) == 7, "Structured-only backup has orphaned classic data")


def assert_editorial_recovery(root, env, php, admin, guest):
    action = "export-editorial-recovery"
    admin_csrf = get_csrf(admin.request("admin.php"))
    guest_csrf = get_csrf(guest.request("admin.php"))
    denied = guest.request("admin.php", {"action": action, "csrf": guest_csrf})
    check(denied[0] == 403 and "application/json" not in denied[2].get("Content-Type", ""),
          "Unauthenticated recovery download escaped owner check")
    denied_csrf = admin.request("admin.php", {"action": action, "csrf": "not-a-session-token"})
    check(denied_csrf[0] == 403 and "application/json" not in denied_csrf[2].get("Content-Type", ""),
          "Owner recovery export ignored CSRF")
    check("attachment" not in admin.request("admin.php?action=" + action)[2].get("Content-Disposition", ""),
          "Recovery export was callable by GET")
    expected = raw_recovery_native_snapshot(root, env, php)
    recovery = admin.request("admin.php", {"action": action, "csrf": admin_csrf})
    check(recovery[0] == 200 and recovery[2].get("Cache-Control") == "no-store"
          and "attachment" in recovery[2].get("Content-Disposition", "")
          and "cms-redaktionsdaten-rettung-" in recovery[2].get("Content-Disposition", ""),
          "Recovery download lacks protected attachment headers")
    inventory = json.loads(recovery[1])
    check(inventory["format"] == "hybrid-cms-editorial-recovery-v1"
          and inventory["restore_compatible"] is False
          and inventory["validated_for_restore"] is False
          and set(inventory) == {"format", "restore_compatible", "validated_for_restore", "exported_at",
                                 "source_storage", "site_name", "native_inventory", "canonical_inventory",
                                 "editorial_model"}, "Invalid recovery format")
    native = inventory["native_inventory"]
    canonical = expected.get("unified_content")
    model = expected.get("editorial_model")
    check(inventory["canonical_inventory"] == (
        {key: value for key, value in canonical.items() if key in
         ("schema", "records", "relations", "versions", "aliases")} if isinstance(canonical, dict) else None)
        and inventory["editorial_model"] == (
        {key: value for key, value in model.items() if key in
         ("types", "blocks", "gone_paths")} if isinstance(model, dict) else None),
        "Recovery lost the canonical editorial projection")
    expected = {key: value for key, value in expected.items() if key in
                ("content", "structured_content", "structured_relations", "versions", "working_drafts",
                 "structured_versions", "redirects", "media_state")}
    check(native == expected, "Native inventory did not retain the exact stored data and revisions")
    check(all(marker in recovery[1] for marker in MARKERS)
          and all(marker not in recovery[1] for marker in
                  ("PRIVATE_PLUGIN_BACKUP_MARKER", "PRIVATE_CALCULATOR_BACKUP_MARKER",
                   "password_hash", "database_password", "media_files", "plugin_state", "calculator_state")),
          "Recovery omitted editorial drafts or included operational state")
    restore_check = admin.request("admin.php", {"action": "validate-backup", "csrf": admin_csrf,
                                                 "backup_json": recovery[1]})
    check(restore_check[0] == 422, "A recovery inventory was accepted as a restorable backup")
    check(admin.request("admin.php", {"action": "restore-backup", "csrf": admin_csrf,
                                      "confirm_empty": "1"})[0] == 422,
          "The rejected recovery inventory was staged for restoration")
    actual_after = raw_recovery_native_snapshot(root, env, php)
    check(all(actual_after[key] == value for key, value in expected.items()),
          "The recovery/validation operation changed native data")


def raw_recovery_native_snapshot(root, env, php):
    return json.loads(cli(root, env, php, ["-r", r'''
require "app/starter.php";
echo json_encode(starterStorage()->exportSnapshot(), JSON_THROW_ON_ERROR);
''']))


def assert_recovery_when_media_missing(root, sessions, env, php, password):
    # Only the temporary fixture is intentionally damaged. Its metadata and
    # bytes are restored before the test exits.
    path = root / "synthetic-recovery-media.pdf"
    bytes_marker = b"%PDF-1.4\n% SYNTHETIC_MEDIA_BYTES_NOT_FOR_RECOVERY_EXPORT\n"
    path.write_bytes(bytes_marker)
    result = json.loads(cli(root, env, php, ["-r", r'''
require "app/starter.php";
use HybridCms\Media as Media;
$store = starterStorage();
$id = Media\storeBytes($store, file_get_contents($argv[1]), "synthetic-recovery-media.pdf",
    ["revision"=>Media\state($store)["revision"]]);
$item = Media\item($store, $id);
echo json_encode(["id"=>$id, "path"=>$item["path"]], JSON_THROW_ON_ERROR);
''', str(path)]))
    media_path = root / "var" / result["path"]
    check(media_path.is_file(), "Synthetic media fixture is missing")
    lost = root / "synthetic-media-temporarily-missing.pdf"
    media_path.rename(lost)
    try:
        before = raw_recovery_native_snapshot(root, env, php)
        with serve(root, sessions, env, php, "backup-recovery-missing-file") as url:
            writer = Browser(url)
            writer.sign_in(password)
            csrf = get_csrf(writer.request("admin.php"))
            for action, extra in [
                ("export-backup", {"backup_contents":"1", "backup_drafts":"1", "backup_versions":"1",
                                   "backup_relations":"1", "backup_redirects":"1"}),
                ("export-zip-backup", {}),
            ]:
                response = writer.request("admin.php", {"action":action, "csrf":csrf, **extra})
                check(response[0] == 503 and "Sicherung konnte nicht erstellt werden" in response[1]
                      and "attachment" not in response[2].get("Content-Disposition", "")
                      and str(media_path) not in response[1],
                      "Broken media no longer produced a safe, specific backup diagnostic")
            recovery = writer.request("admin.php", {"action":"export-editorial-recovery", "csrf":csrf})
            check(recovery[0] == 200 and "SYNTHETIC_MEDIA_BYTES_NOT_FOR_RECOVERY_EXPORT" not in recovery[1],
                  "Recovery tried to read missing media or exported bytes")
            recovery_data = json.loads(recovery[1])["native_inventory"]
            check(before["media_state"] == recovery_data["media_state"]
                  and any(item["id"] == result["id"] for item in recovery_data["media_state"]["items"]),
                  "Recovery omitted metadata of missing media")
        check(raw_recovery_native_snapshot(root, env, php) == before,
              "Backup/recovery failure changed the editorial data")
    finally:
        lost.rename(media_path)


def assert_portable(backup):
    check(backup["settings"] == {"site_name": SITE}
          and set(backup) == {"schema_version","exported_at","source_storage","scope","settings","data","counts"},
          "Portable backup exported unexpected data or lost site settings")
    data = backup["data"]
    check(data["plugin_state"][0]["state"]["plugins"][0]["enabled"] is True
          and data["calculator_state"][0]["state"]["revision"] == 2
          and data["calculator_state"][0]["state"]["definitions"][0]["label"] == "PRIVATE_CALCULATOR_BACKUP_MARKER",
          "Full backup lost extension state or calculator revisions")
    check(backup["schema_version"] == 3, "Media-enabled structured backup did not use schema version 3")
    check(set(data) == {"content","versions","redirects","structured_content","structured_relations","working_drafts","structured_versions","plugin_state","calculator_state","media_state","media_files"}
          and [len(data[k]) for k in ("content","versions","redirects","structured_content","structured_relations","working_drafts","structured_versions")]
          == [2,4,1,5,3,2,7], "Portable backup lost data, included access credentials or has the wrong scope")
    check(data["media_state"]["items"] == [] and data["media_files"] == [],
          "An empty media library changed the CMS-06 fixture backup")
    check({row["content_id"] for row in data["working_drafts"]} == {row["id"] for row in data["content"]}
          and all(isinstance(row["snapshot"], dict) for row in data["working_drafts"]),
          "Working drafts are not in the portable format")
    public_classic = next(v for v in data["versions"] if v["published"] and v["snapshot"]["slug"] == SLUG)
    working_classic = next(v for v in data["working_drafts"] if v["content_id"] == public_classic["content_id"])
    check(public_classic["snapshot"]["editorial_publication_date"] == "1984-02-29"
          and working_classic["snapshot"]["editorial_publication_date"] == "1992-03-01",
          "Portable backup lost the independent editorial dates")
    working = next(row for row in data["structured_content"] if row["slug"] == "shared-reference")
    pinned = next(v for v in data["structured_versions"] if v["id"] == working["published_version_id"])
    check(working["status"] == "draft" and STRUCTURED_PRIVATE in working["body"]
          and working["image"] == "assets/images/backup-draft.jpg"
          and working["target"] == "https://example.test/backup-draft"
          and pinned["snapshot"]["title"] == "Shared reference fixture"
          and pinned["snapshot"]["image"] == "assets/images/reference.jpg"
          and len(pinned["snapshot"]["relations"]) == 3,
          "Portable backup lost the structured working draft or published relations")


def verify_restore_version(admin, item_id, backup):
    editor = f"admin.php?bearbeiten={item_id}"
    row = admin.editor(editor)
    public = next(r for r in backup["data"]["versions"] if r["content_id"] == item_id and r["published"])
    result = admin.request(editor, {"action":"restore-version", "csrf":row["csrf"], "content_id": item_id,
                                     "version_id":public["id"], "expected_version":row["version"]})
    check(result[0] == 303 and admin.editor(editor)["version"] == row["version"] + 1,
          "The working-draft snapshot after import no longer compares/restores correctly")
    check('name="editorial_publication_date" value="1984-02-29"' in admin.request(editor)[1],
          "Restored version lost its original editorial publication date")


def assert_binary_zip_roundtrip(root, env, php):
    fixture_bytes = b"%PDF-1.4\n% Synthetic archive round-trip\n"
    picture = root / "synthetic-zip-media.pdf"
    picture.write_bytes(fixture_bytes)
    result = json.loads(cli(root, env, php, ["-r", r'''
require "app/starter.php";
require "app/backup-zip.php";
use HybridCms\Backup as Backup;
use HybridCms\Media as Media;
$store = starterStorage();
$id = Media\storeBytes($store, file_get_contents($argv[1]), "synthetic-zip-media.pdf",
    ["revision"=>Media\state($store)["revision"]]);
$item = Media\item($store, $id);
echo json_encode(["archive"=>Backup\createZipBackup($store), "id"=>$id, "path"=>$item["path"]], JSON_THROW_ON_ERROR);
''', str(picture)]))
    archive_path = Path(result["archive"])
    try:
        with zipfile.ZipFile(archive_path) as archive:
            check(archive.read(result["path"]) == fixture_bytes, "Binary ZIP media was not exported intact.")
        cli(root, env, php, ["-r", r'''
require "app/starter.php";
require "app/backup-zip.php";
use HybridCms\Backup as Backup;
use HybridCms\Media as Media;
$store = starterStorage();
$id = (int)$argv[2];
$old = Media\item($store, $id);
$expected = Backup\restoreTargetFingerprint($store->name(), $store->exportSnapshot());
$intervening = $store->save(0, 1, ['title'=>'Edit during restore','slug'=>'edit-during-restore','excerpt'=>'',
    'body'=>'Protected intervening change','body_format'=>'plain','type'=>'post','status'=>'draft']);
try {
    Backup\importZipBackup($store, $argv[1], true, $expected);
    throw new LogicException('A concurrent edit was overwritten.');
} catch (StorageValidationException $error) {
    if (!str_contains($error->getMessage(), 'seit der Vorher-Sicherung') ||
        ($store->editorPage($intervening)['slug'] ?? null) !== 'edit-during-restore' ||
        Media\item($store, $id)['path'] !== $old['path']) {
        throw new LogicException('The concurrent edit or original media was not preserved.');
    }
}
$result = Backup\importZipBackup($store, $argv[1], true);
$new = Media\item($store, $id);
if ($result["counts"]["media"] !== 1 || $new["path"] === $old["path"] ||
    $store->readMediaFile($new["path"]) !== file_get_contents($argv[3]) ||
    is_file(starterPrivate() . DIRECTORY_SEPARATOR . $old["path"])) {
    throw new LogicException("The binary media restore did not rekey, preserve data, and remove old files.");
}
''', str(archive_path), str(result["id"]), str(picture)])
    finally:
        archive_path.unlink()


def assert_media_recovery(root, sessions, env, php, password, fixture):
    before = raw_recovery_native_snapshot(root, env, php)
    active = [item for item in before["media_state"]["items"] if not item["deleted"]]
    paths = sorted({path for item in active for path in
                    [item["path"]] + [variant["path"] for variant in (item["variants"].values() if isinstance(item["variants"], dict) else item["variants"])]
                    + [source["path"] for source in item.get("sourceFiles", [])]})
    check(fixture["source"] in paths and len(paths) >= 5, "Private source fixture incomplete")
    missing = next(p for p in paths if p.endswith("/thumbnail.png"))
    missing_file = root / "var" / missing
    hidden = root / "synthetic-thumbnail-temporarily-missing.png"
    missing_file.rename(hidden)
    try:
        with serve(root, sessions, env, php, "backup-media-recovery") as url:
            owner = Browser(url)
            owner.sign_in(password)
            page = owner.request("admin.php?bereich=sicherung")
            token = re.search(r'name="media_recovery_fingerprint" value="([a-f0-9]{64})"', page[1])
            check(token is not None, "Media recovery UI missing from backup workspace")
            data = {"action":"export-media-recovery", "csrf":get_csrf(page),
                    "media_recovery_fingerprint":token.group(1),
                    "media_recovery_offset":"0", "media_recovery_count":"2"}
            guest = Browser(url)
            check(raw_post(guest, "admin.php", {**data, "csrf":get_csrf(guest.request("admin.php"))})[0] == 403,
                  "Guest downloaded private media")
            check(raw_post(owner, "admin.php", {**data, "csrf":"wrong"})[0] == 403,
                  "Media recovery ignored CSRF")
            check("attachment" not in owner.request("admin.php?action=export-media-recovery")[2].get("Content-Disposition", ""),
                  "Media recovery was callable by GET")
            check(raw_post(owner, "admin.php", {**data, "media_recovery_fingerprint":"0"*64})[0] == 422,
                  "Media recovery accepted a stale inventory token")
            check(raw_post(owner, "admin.php", {**data, "media_recovery_count":"51"})[0] == 422,
                  "Media recovery accepted an oversized selection")
            inspection = {**data, "action":"inspect-media-recovery"}
            check(raw_post(guest, "admin.php", {**inspection, "csrf":get_csrf(guest.request("admin.php"))})[0] == 403,
                  "Guest obtained private media inspection")
            check(raw_post(owner, "admin.php", {**inspection, "csrf":"wrong"})[0] == 403,
                  "Media inspection ignored CSRF")
            check(raw_post(owner, "admin.php", {**inspection, "media_recovery_fingerprint":"0"*64})[0] == 422,
                  "Media inspection accepted changed inventory")
            check(raw_post(owner, "admin.php", {**inspection, "media_recovery_count":"51"})[0] == 422,
                  "Media inspection accepted an oversized selection")
            check("attachment" not in owner.request("admin.php?action=inspect-media-recovery")[2].get("Content-Disposition",""),
                  "Media inspection was callable by GET")
            inspected = []
            inspection_offset = 0
            while inspection_offset is not None:
                status, payload, headers = raw_post(owner, "admin.php", {**inspection, "media_recovery_offset":str(inspection_offset)})
                check(status == 200 and headers.get("Cache-Control") == "no-store"
                      and "cms-medien-pruefung-" in headers.get("Content-Disposition", ""),
                      "Private inspection response missing download protections")
                manifest = json.loads(payload)
                check(manifest["format"] == "hybrid-cms-media-inspection-v1" and not manifest["restore_compatible"]
                      and not manifest["validated_for_restore"] and not manifest["full_bytes_verified"]
                      and manifest["inventory_fingerprint"] == token.group(1)
                      and manifest["total_paths"] == len(paths) and manifest["offset"] == inspection_offset
                      and len(manifest["files"]) <= 2, "Media inspection falsely implies full backup or omits scope")
                for row in manifest["files"]:
                    check(set(row) == {"path","status","size"}, "Unexpected media inspection field")
                    p = row["path"]
                    inspected.append(p)
                    if p == missing:
                        check(row["status"] == "missing" and row["size"] is None, "Missing file hidden in inspection")
                    else:
                        check(row["status"] == "probe_ok" and row["size"] == (root / "var" / p).stat().st_size,
                              "Existing media not found by inspection")
                inspection_offset = manifest["next_offset"]
            check(inspected == paths, "Media inspection omitted or duplicated paths")
            listed = []
            offset = 0
            while offset is not None:
                status, payload, headers = raw_post(owner, "admin.php", {**data, "media_recovery_offset":str(offset)})
                check(status == 200 and headers.get("Cache-Control") == "no-store"
                      and "cms-medien-rettung-" in headers.get("Content-Disposition", ""),
                      "Private media ZIP response missing download protections")
                with zipfile.ZipFile(BytesIO(payload)) as archive:
                    names = archive.namelist()
                    manifest = json.loads(archive.read("media-recovery-manifest.json"))
                    check(manifest["format"] == "hybrid-cms-media-recovery-v1"
                          and not manifest["restore_compatible"] and not manifest["validated_for_restore"]
                          and manifest["inventory_fingerprint"] == token.group(1)
                          and manifest["total_paths"] == len(paths) and manifest["offset"] == offset,
                          "Media recovery manifest has an invalid scope or identity")
                    check(len(manifest["files"]) <= 2, "Batch count ignored")
                    expected_names = {"media-recovery-manifest.json"}
                    for item in manifest["files"]:
                        path = item["path"]
                        listed.append(path)
                        if path == missing:
                            check(item["status"] == "missing" and item["sha256"] is None,
                                  "Missing media was hidden or claimed to be present")
                            continue
                        expected_names.add(path)
                        content = archive.read(path)
                        check(item["status"] == "exported" and item["size"] == len(content)
                              and item["sha256"] == hashlib.sha256(content).hexdigest()
                              and content == (root / "var" / path).read_bytes(),
                              "Native media, variant or source bytes changed during rescue")
                    check(set(names) == expected_names and len(names) == len(expected_names),
                          "Media package leaked other files or duplicated paths")
                    offset = manifest["next_offset"]
                if len(listed) <= 2:
                    rejected = raw_post(owner, "admin.php",
                                        {"action":"validate-zip-backup", "csrf":data["csrf"]},
                                        ("backup_zip_file", "media-rescue.zip", payload))
                    check(rejected[0] == 422, "Media recovery incorrectly accepted by ZIP restore")
            check(listed == paths, "Media batches omitted or duplicated paths")
        check(raw_recovery_native_snapshot(root, env, php) == before,
              "Media recovery altered editorial or media data")
    finally:
        hidden.rename(missing_file)


def assert_private_source_zip_roundtrip(root, sessions, env, php, password):
    fixture = json.loads(cli(root, env, php, ["-r", r'''
require "app/starter.php";
require "app/backup-zip.php";
use HybridCms\Backup as Backup;
use HybridCms\Media as Media;
$store = starterStorage();
$legacyZip = Backup\createZipBackup($store);
$bytes = base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII=", true);
$state = Media\state($store);
$key = str_repeat("e", 32);
$prefix = "media/" . $key . "/";
$sourcePath = $prefix . "source-" . hash("sha256", $bytes) . ".png";
$now = gmdate("c");
$item = ["id"=>$state["next_id"]++, "storageKey"=>$key, "filename"=>"original.png",
    "originalName"=>"image.png", "mimeType"=>"image/png", "size"=>strlen($bytes),
    "altText"=>"Synthetic pixel", "creator"=>"Test fixture", "license"=>"Test fixture",
    "path"=>$prefix . "original.png", "variants"=>[], "status"=>"published", "deleted"=>false,
    "version"=>1, "createdAt"=>$now, "updatedAt"=>$now];
foreach (["thumbnail", "medium", "large"] as $name) {
    $item["variants"][$name] = ["name"=>$name, "width"=>1, "height"=>1, "path"=>$prefix . $name . ".png"];
}
$item["sourceFiles"] = [
    ["name"=>"source-copy.png", "mimeType"=>"image/png", "width"=>1, "height"=>1, "path"=>$sourcePath],
    ["name"=>"source-alias.png", "mimeType"=>"image/png", "width"=>1, "height"=>1, "path"=>$item["path"]],
];
foreach (Media\itemFilePaths($item) as $path) { $store->writeMediaFile($path, $bytes); }
$state["items"][] = $item;
Media\snapshot($state, $item, "Synthetic private source");
$store->saveMediaState($state["revision"], $state);
if (Media\fileFor($store, $item, basename($sourcePath), false) !== null) {
    throw new LogicException("A private source was exposed by the public media resolver.");
}
echo json_encode(["archive"=>Backup\createZipBackup($store), "legacy"=>$legacyZip,
    "id"=>$item["id"], "source"=>$sourcePath, "bytes"=>bin2hex($bytes)], JSON_THROW_ON_ERROR);
''']))
    archive_path, legacy_path = Path(fixture["archive"]), Path(fixture["legacy"])
    try:
        assert_media_recovery(root, sessions, env, php, password, fixture)
        with zipfile.ZipFile(archive_path) as archive:
            check(archive.namelist().count(fixture["source"]) == 1, "ZIP must include each source only once.")
            check(archive.read(fixture["source"]) == bytes.fromhex(fixture["bytes"]), "ZIP altered private source bytes.")
        cli(root, env, php, ["-r", r'''
require "app/starter.php";
require "app/backup-zip.php";
use HybridCms\Backup as Backup;
use HybridCms\Media as Media;
$store = starterStorage();
Backup\importZipBackup($store, $argv[1], true);
$id = (int)$argv[3];
$item = Media\item($store, $id);
$source = $item["sourceFiles"][0];
$history = Media\history($store, $id);
if ($source["path"] === $argv[4] || basename($source["path"]) !== basename($argv[4]) ||
    bin2hex($store->readMediaFile($source["path"])) !== $argv[5] ||
    ($history[0]["snapshot"]["sourceFiles"] ?? null) !== $item["sourceFiles"] ||
    $item["sourceFiles"][1]["path"] !== $item["path"] ||
    is_file(starterPrivate() . DIRECTORY_SEPARATOR . $argv[4]) ||
    Media\fileFor($store, $item, basename($source["path"]), false) !== null) {
    throw new LogicException("Source bytes, history, aliases or privacy changed during ZIP restore.");
}
Backup\importZipBackup($store, $argv[2], true);
if (Media\item($store, $id) !== null ||
    is_file(starterPrivate() . DIRECTORY_SEPARATOR . $source["path"])) {
    throw new LogicException("Legacy ZIP restore did not remove the replaced private source.");
}
''', str(archive_path), str(legacy_path), str(fixture["id"]), fixture["source"], fixture["bytes"]])
    finally:
        archive_path.unlink()
        legacy_path.unlink()


def exercise(base, env, php, backend):
    source_driver = "sqlite" if backend == "sqlite" else "json"
    switch_driver = {"json": "sqlite", "sqlite": "json", "mariadb": "mysql"}[backend]
    original_password = secrets.token_urlsafe(27)
    restore_password = secrets.token_urlsafe(27)
    root, sessions = install(base / "source", php, env, source_driver, password=original_password)
    if backend == "mariadb":
        verify_unused_mariadb(root, env, php)
    cli(root, env | {"HYBRID_CMS_BACKUP_EXTRA_FIXTURE": "1"}, php, ["tests/storage-extra-fixture.php"])
    item_id = fixture(root, sessions, env, php, original_password)
    dump = base / "portable.json"
    cli(root, env, php, ["bin/export-backup.php", str(dump)])
    before = dump.read_bytes()
    if os.name == "posix":
        check(stat.S_IMODE(dump.stat().st_mode) == 0o600, "Sensitive backup is readable by other system users")
    cli(root, env, php, ["bin/export-backup.php", str(dump)], success=False)
    check(dump.read_bytes() == before, "Export overwrote a previously created backup")
    original = json.loads(before)
    assert_portable(original)

    # Real offline switch: no process serves/writes the source while CLI runs.
    descriptor = root / "var" / "storage.json"
    old_config = descriptor.read_bytes()
    switch = ["bin/switch-storage.php", switch_driver, "--confirm-switch", "--confirm-empty-target"]
    cli(root, env, php, switch, success=False)
    check(descriptor.read_bytes() == old_config, "Unconfirmed switch activated a different store")
    cli(root, env, php, [*switch, "--confirm-quiescent-source"])
    check(json.loads(descriptor.read_bytes())["driver"] == switch_driver
          and (root / "var" / ("site.sqlite" if source_driver == "sqlite" else "content.json")).is_file(),
          "Activation failed or discarded the source database")
    switched = json.loads(cli(root, env, php, ["bin/export-backup.php"]))
    changed_keys = sorted(key for key in set(switched["data"]) | set(original["data"])
                          if switched["data"].get(key) != original["data"].get(key))
    check(switched["data"] == original["data"] and switched["settings"] == original["settings"],
          f"Actual switch changed file content, immutable history, relations, redirects, or site settings: {changed_keys}")
    cli(root, env, php, ["bin/import-backup.php", str(dump), "--confirm-empty-target"], success=False)
    unchanged_sql = json.loads(cli(root, env, php, ["bin/export-backup.php"]))
    check(unchanged_sql["data"] == switched["data"], "A restore refusal changed the active switched store")
    with serve(root, sessions, env, php, "after-switch") as url:
        assert_visible(Browser(url))
        admin = Browser(url)
        admin.sign_in(original_password)
        zip_response = raw_post(admin, "admin.php", {
            "action":"export-zip-backup",
            "csrf":get_csrf(admin.request("admin.php")),
        })
        check(zip_response[0] == 200 and zip_response[2].get_content_type() == "application/zip"
              and zip_response[2].get("Cache-Control") == "no-store",
              "The full ZIP backup did not download with safe headers.")
        zip_bytes = zip_response[1]
        with zipfile.ZipFile(BytesIO(zip_bytes)) as archive:
            names = archive.namelist()
            zip_backup = json.loads(archive.read("backup.json"))
            check("manifest.json" in names and not any(name.endswith(".php") for name in names)
                  and "media_files" not in zip_backup["data"]
                  and all(key not in archive.read("backup.json").decode()
                          for key in ("password_hash", "database_password")),
                  "ZIP backup included program files, embedded media, or credentials.")

    # With HTTP stopped, test binary media replacement on the real switched backend.
    assert_binary_zip_roundtrip(root, env, php)
    assert_private_source_zip_roundtrip(root, sessions, env, php, original_password)
    assert_recovery_when_media_missing(root, sessions, env, php, original_password)

    # Restore a SQL-produced export into JSON and exercise the real admin flow.
    # The target login is intentionally different and must not be changed by import.
    target, target_sessions = install(base / "restore", php, env, "json", "Synthetic empty receiver", restore_password)
    with serve(target, target_sessions, env, php, "after-import") as url:
        writer = Browser(url)
        writer.sign_in(restore_password)
        action = {"action":"validate-backup", "csrf":get_csrf(writer.request("admin.php"))}
        raw = json.dumps(switched)
        check(writer.request("admin.php", {**action, "backup_json":raw})[0] == 200, "Valid upload was rejected")
        malformed = copy.deepcopy(switched)
        malformed["data"]["working_drafts"][0]["base_version_id"] = 999
        rejected = writer.request("admin.php", {**action, "backup_json":json.dumps(malformed)})
        check(rejected[0] == 422 and "falschen Fassungsbezug" in rejected[1], "Invalid reference was not flagged")
        malformed_edge = copy.deepcopy(switched)
        pinned = next(v for v in malformed_edge["data"]["structured_versions"]
                      if v["snapshot"]["slug"] == "shared-reference" and v["snapshot"]["status"] == "published")
        pinned["snapshot"]["relations"][0]["target_id"] = 9999
        rejected_edge = writer.request("admin.php", {**action, "backup_json":json.dumps(malformed_edge)})
        check(rejected_edge[0] == 422 and "fehlenden Datensatz" in rejected_edge[1],
              "An unresolved structured snapshot relationship was not refused")
        malformed_extra = copy.deepcopy(switched)
        malformed_extra["data"]["plugin_state"][0]["state"]["plugins"][0]["enabled"] = "yes"
        check(writer.request("admin.php", {**action, "backup_json":json.dumps(malformed_extra)})[0] == 422,
              "An invalid extension state was accepted")
        malformed_extra = copy.deepcopy(switched)
        malformed_extra["data"]["calculator_state"][0]["state"]["revision"] = -1
        check(writer.request("admin.php", {**action, "backup_json":json.dumps(malformed_extra)})[0] == 422,
              "An invalid calculator revision was accepted")
        restore = {"action":"restore-backup", "csrf":action["csrf"]}
        check(writer.request("admin.php", {**restore, "confirm_empty":"1"})[0] == 422,
              "Rejected validation kept a previous candidate eligible for restore")
        check(writer.request("admin.php", {**action, "backup_json":raw})[0] == 200, "Valid backup cannot be selected again")
        check(writer.request("admin.php", restore)[0] == 422, "Admin restored without the empty-target confirmation")
        done = writer.request("admin.php", {**restore, "confirm_empty":"1"})
        check(done[0] == 200 and "Wiederherstellung abgeschlossen" in done[1], "Actual admin restore did not complete")
        assert_visible(Browser(url))
        fresh = Browser(url)
        fresh.sign_in(restore_password)
        original_login = Browser(url)
        original_login.sign_in(original_password, expected=200)
        after = json.loads(cli(target, env, php, ["bin/export-backup.php"]))
        check(after["data"] == original["data"] and after["settings"] == original["settings"],
              "The imported database was not identical on CLI readback")
        cli(target, env, php, ["bin/import-backup.php", str(dump), "--confirm-empty-target"], success=False)
        unchanged = json.loads(cli(target, env, php, ["bin/export-backup.php"]))
        check(unchanged["data"] == after["data"], "Nonempty target changed despite restore refusal")
        verify_restore_version(fresh, item_id, original)
        diverged = writer.editor()
        changed_target = writer.request("admin.php?bereich=inhalte",
                                        save(diverged, "Target-only content", "target-only-content",
                                             "This should be replaced", "published"))
        check(changed_target[0] == 303, "Could not create divergent target content for replace test.")
        previous_marker = "index.php?seite=target-only-content"
        check(Browser(url).request(previous_marker)[0] == 200, "The rollback marker was not published.")
        prior_media = b"%PDF-1.4" + bytes([10]) + b"% Previous target-only media fixture"
        prior_file = base / "previous-target.pdf"
        prior_file.write_bytes(prior_media)
        prior_id = int(cli(target, env, php, ["-r", r'''
require "app/starter.php";
$store = starterStorage();
echo \HybridCms\Media\storeBytes($store, file_get_contents($argv[1]), "previous-target.pdf",
    ["revision"=>\HybridCms\Media\state($store)["revision"]]);
''', str(prior_file)]))

        with zipfile.ZipFile(BytesIO(zip_bytes)) as full_zip:
            altered_backup = json.loads(full_zip.read("backup.json"))
            altered_backup["scope"]["drafts"] = False
            partial_zip = BytesIO()
            with zipfile.ZipFile(partial_zip, "w") as archive:
                archive.writestr("backup.json", json.dumps(altered_backup))
                archive.writestr("manifest.json", full_zip.read("manifest.json"))
        invalid_zip = raw_post(writer, "admin.php", {
            "action":"validate-zip-backup",
            "csrf":get_csrf(writer.request("admin.php?bereich=sicherung")),
        }, ("backup_zip_file", "incomplete-example.zip", partial_zip.getvalue()))
        check(invalid_zip[0] == 422 and "ZIP-Wiederherstellung benötigt eine vollständige CMS-Sicherung.".encode() in invalid_zip[1],
              "ZIP validation accepted a partial-scope archive.")
        upload_csrf = get_csrf(writer.request("admin.php?bereich=sicherung"))
        check(upload_request(Browser(url), "status", upload_csrf)[0] == 401, "Anonymous ZIP upload status was accessible")
        check(upload_request(writer, "status", "invalid")[0] == 403, "ZIP upload ignored CSRF")
        upload_key = secrets.token_hex(32)
        start_body = urlencode({"key": upload_key, "size": len(zip_bytes)}).encode()
        check(upload_request(writer, "start", upload_csrf, start_body)[1]["offset"] == 0,
              "Resumable ZIP upload did not start")
        half = len(zip_bytes) // 2
        check(upload_request(writer, "append", upload_csrf, zip_bytes[:half], 0, upload_key)[1]["offset"] == half,
              "First ZIP section did not reach disk")
        check(upload_request(writer, "append", upload_csrf, zip_bytes[:half], 0, upload_key)[1]["offset"] == half,
              "Retry of a received section duplicated bytes")
        check(upload_request(writer, "start", upload_csrf, start_body)[1]["offset"] == half,
              "Reopening an interrupted upload lost the accepted offset")
        check(upload_request(writer, "append", upload_csrf, zip_bytes[half:], half, upload_key)[1]["complete"],
              "The resumed ZIP file did not complete")
        upload = raw_post(writer, "admin.php", {
            "action":"validate-received-archive",
            "csrf":upload_csrf,
        })
        error_at = upload[1].find(b"ZIP-Pr")
        upload_detail = upload[1][error_at:error_at + 800] if error_at >= 0 else upload[1][-1200:]
        check(upload[0] == 200 and b"ZIP" in upload[1] and b"Vorhandene Daten ersetzen" in upload[1],
              f"ZIP upload validation or the replace choice is missing (HTTP {upload[0]}): " +
              upload_detail.decode("utf-8", "replace"))
        digest = re.search(rb'name="restore_zip_digest" value="([a-f0-9]{64})"', upload[1]).group(1).decode()
        refused = writer.request("admin.php", {
            "action":"restore-zip-backup", "csrf":get_csrf(writer.request("admin.php")), "restore_zip_digest":digest,
            "restore_mode":"empty", "confirm_empty_zip":"1",
        })
        check(refused[0] == 422, "ZIP restore accepted an existing target in empty-only mode.")
        unconfirmed = writer.request("admin.php", {
            "action":"restore-zip-backup", "csrf":get_csrf(writer.request("admin.php")), "restore_zip_digest":digest,
            "restore_mode":"replace", "confirm_replace":"",
        })
        check(unconfirmed[0] == 422, "ZIP replacement accepted a missing explicit confirmation.")
        replaced = writer.request("admin.php", {
            "action":"restore-zip-backup", "csrf":get_csrf(writer.request("admin.php")), "restore_zip_digest":digest,
            "restore_mode":"replace", "confirm_replace":"ERSETZEN",
        })
        replace_error = replaced[1].find("ZIP-Wiederherstellung abgebrochen")
        replace_detail = replaced[1][replace_error:replace_error + 800] if replace_error >= 0 else replaced[1][-1800:]
        check(replaced[0] == 200 and "ZIP-Wiederherstellung abgeschlossen" in replaced[1],
              f"Explicit ZIP replacement did not complete (HTTP {replaced[0]}): " + replace_detail)
        rollback = raw_post(writer, "admin.php", {
            "action":"download-restore-rollback", "csrf": upload_csrf,
        })
        check(rollback[0] == 200 and rollback[2].get_content_type() == "application/zip",
              "Automatic pre-replacement rollback ZIP is unavailable")
        with zipfile.ZipFile(BytesIO(rollback[1])) as previous_zip:
            previous_data = previous_zip.read("backup.json")
            check(b"target-only-content" in previous_data and b"password_hash" not in previous_data,
                  "Rollback ZIP did not preserve the old contents or contained a password hash")
        assert_visible(Browser(url))
        still_logged_in = writer.request("admin.php?bereich=sicherung")
        check(still_logged_in[0] == 200 and "Sicherung &amp; Wiederherstellung" in still_logged_in[1],
              "Replacing the CMS data changed the target administrator login.")
        replaced_dump = json.loads(cli(target, env, php, ["bin/export-backup.php"]))
        changed_zip_data = [key for key in set(replaced_dump["data"]) | set(original["data"])
                            if replaced_dump["data"].get(key) != original["data"].get(key)]
        check(replaced_dump["data"] == original["data"] and replaced_dump["settings"] == original["settings"],
              f"ZIP replacement changed data keys {changed_zip_data} or settings "
              f"{replaced_dump['settings']!r} != {original['settings']!r}.")

        check(Browser(url).request(previous_marker)[0] == 404, "Old target-only content was not replaced.")
        # Keep the previous ZIP separately; another replacement rotates the server's copy.
        prior_validation = raw_post(writer, "admin.php", {
            "action":"validate-zip-backup", "csrf":upload_csrf,
        }, ("backup_zip_file", "prior-state.zip", rollback[1]))
        check(prior_validation[0] == 200, "The previous archive could not be uploaded again.")
        prior_digest = re.search(rb'name="restore_zip_digest" value="([a-f0-9]{64})"', prior_validation[1]).group(1).decode()
        wrong_archive = writer.request("admin.php", {
            "action":"restore-zip-backup", "csrf":upload_csrf, "restore_zip_digest":digest,
            "restore_mode":"replace", "confirm_replace":"ERSETZEN",
        })
        check(wrong_archive[0] == 409, "A confirmation for a previous ZIP could replace the live data.")
        undone = writer.request("admin.php", {
            "action":"restore-zip-backup", "csrf":upload_csrf, "restore_zip_digest":prior_digest,
            "restore_mode":"replace", "confirm_replace":"ERSETZEN",
        })
        check(undone[0] == 200 and "ZIP-Wiederherstellung abgeschlossen" in undone[1],
              "Restoring from the saved prior archive did not complete.")
        check(Browser(url).request(previous_marker)[0] == 200, "The previous public marker did not return after rollback.")
        reopened = Browser(url)
        reopened.sign_in(restore_password)
        previous_bytes = cli(target, env, php, ["-r", r'''
require "app/starter.php";
$store = starterStorage();
$media = \HybridCms\Media\item($store, (int)$argv[1]);
echo bin2hex($store->readMediaFile($media["path"]));
''', str(prior_id)])
        check(bytes.fromhex(previous_bytes) == prior_media, "Previous private media bytes did not return after rollback.")

    target_cli, _ = install(base / "cli-restore", php, env, "sqlite", "Synthetic CLI receiver", restore_password)
    empty_dump = base / "empty-backup.json"
    empty_dump.touch()
    cli(target_cli, env, php, ["bin/import-backup.php", str(empty_dump), "--confirm-empty-target"], success=False)
    cli(target_cli, env, php, ["bin/import-backup.php", str(dump), "--confirm-empty-target"])
    restored_cli = json.loads(cli(target_cli, env, php, ["bin/export-backup.php"]))
    check(restored_cli["data"] == original["data"] and restored_cli["settings"] == original["settings"],
          "Actual CLI import did not produce the same site")


    # Import the old portable format as it actually represented one mutable
    # CMS03 record per identity; no separate public draft can be inferred.
    old_backup = copy.deepcopy(switched)
    old_backup["schema_version"] = 1
    old_backup["data"].pop("structured_versions")
    old_backup["data"].pop("plugin_state")
    old_backup["data"].pop("calculator_state")
    old_backup["data"].pop("media_state")
    old_backup["data"].pop("media_files")
    for row in old_backup["data"]["structured_content"]:
        row.pop("published_version_id")
    old_file = base / "portable-v1.json"
    old_file.write_text(json.dumps(old_backup), encoding="utf-8")
    old_target, _ = install(base / "legacy-receiver", php, env, "json", "Legacy receiver")
    cli(old_target, env, php, ["bin/import-backup.php", str(old_file), "--confirm-empty-target"])
    upgraded = json.loads(cli(old_target, env, php, ["bin/export-backup.php"]))
    old_rows = old_backup["data"]["structured_content"]
    upgraded_rows = upgraded["data"]["structured_content"]
    actual_rows = [{key: value for key, value in row.items() if key != "published_version_id"}
                   for row in upgraded_rows]
    check(upgraded["schema_version"] == 3 and actual_rows == old_rows
          and len(upgraded["data"]["structured_versions"]) == len(old_rows)
          and upgraded["data"]["media_state"]["items"] == [] and upgraded["data"]["media_files"] == []
          and all((row["published_version_id"] is not None) == (row["status"] == "published")
                  for row in upgraded_rows),
          "Legacy restore guessed publication, lost data, or failed to upgrade to the current media backup schema")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json","sqlite","mariadb"), required=True)
    args = parser.parse_args()
    interpreter = shutil.which("php")
    check(interpreter, "PHP is required")
    with tempfile.TemporaryDirectory(prefix="hybrid-cms-06-") as directory:
        exercise(Path(directory), fixture_environment(args.backend), interpreter, args.backend)
    print(f"{args.backend}: backup UI, CLI, offline switch, credentials and data continuity passed")
