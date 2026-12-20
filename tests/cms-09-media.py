#!/usr/bin/env python3
"""Exercise CMS-09 uploads, visibility, private previews and media backup roundtrips."""
import argparse
import json
from pathlib import Path
import re
import runpy
import secrets
import shutil
import struct
import tempfile
import zlib
from urllib.error import HTTPError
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


def request_bytes(client, path, body=None, headers=None):
    request = Request(client.base + path, data=body, headers=headers or {})
    try:
        response = client.opener.open(request, timeout=10)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read(), response.headers


def multipart(client, fields, filename, content_type, content):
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
    (home / "var").mkdir(mode=0o700)
    storage_backend = "mysql" if backend == "mariadb" else backend
    run(php, home, "bin/setup.php", "Media fixture", storage_backend, env=env)
    run(php, home, "bin/migrate-cms09.php", env=env)


def run_test(backend, php):
    storage_backend = "mysql" if backend == "mariadb" else backend
    env = fixture_env(storage_backend)
    with tempfile.TemporaryDirectory(prefix=f"cms09-{backend}-") as directory:
        home = Path(directory) / "source"
        home.mkdir()
        make_fixture(php, home, backend, env)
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
            status, body, headers = request_bytes(client, f"/media.php?id={image_id}&variant=thumbnail")
            check(status == 404 and body != PNG and headers.get("Content-Disposition") is None,
                  "Draft image was served publicly.")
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

            perform_action(client, "publish-media", image_id, 1)
            status, body, headers = request_bytes(client, f"/media.php?id={image_id}&variant=large")
            check(status == 200 and headers.get_content_type() == "image/png"
                  and headers.get("Cache-Control") == "no-store",
                  "Published image variant has incorrect visibility or headers.")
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
            pdf_match = re.search(r"Metadaten und Verlauf.*?name=\"media_id\" value=\"(\d+)\"",
                                  editor, re.S)
            check(status == 200 and "fixture.pdf" in editor and pdf_match,
                  "PDF is missing from the filtered media list.")
            pdf_id = int(pdf_match.group(1))
            status, body, headers = request_bytes(client, f"/media.php?id={pdf_id}")
            check(status == 404 and body != PDF, "Draft PDF was served publicly.")
            perform_action(client, "publish-media", pdf_id, 1)
            status, body, headers = request_bytes(client, f"/media.php?id={pdf_id}")
            check(status == 200 and body == PDF and headers.get_content_type() == "application/pdf"
                  and headers.get("Content-Disposition", "").startswith("attachment;")
                  and "filename*=UTF-8''fixture.pdf" in headers.get("Content-Disposition", ""),
                  "Published PDF download headers or bytes are incorrect.")
            rendered = run(
                php,
                home,
                "-r",
                'require "app/starter.php"; echo renderBody("![Inline](media:" . $argv[1] . ")\\n[Download](media:" . $argv[2] . ")", "structured");',
                str(image_id),
                str(pdf_id),
                env=env,
            )
            check('alt="Fixture image"' in rendered and "CMS test" in rendered
                  and f'href="media.php?id={pdf_id}&amp;variant=original"' in rendered,
                  "Classic content did not render media metadata or the PDF download link.")

            perform_action(client, "withdraw-media", image_id, 2)
            status, body, _ = request_bytes(client, f"/media.php?id={image_id}&variant=medium")
            check(status == 404 and not body, "Withdrawn image variant is still publicly accessible.")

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

    print(f"{backend}: CMS-09 upload, draft privacy, publication, withdrawal and backup restore passed.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json", "sqlite", "mariadb"), required=True)
    parser.add_argument("--php", default="php")
    arguments = parser.parse_args()
    run_test(arguments.backend, arguments.php)
