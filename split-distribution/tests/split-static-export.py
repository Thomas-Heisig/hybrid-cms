#!/usr/bin/env python3
"""Exercise the installed Split renderer and prove public-only static export."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("static_export",ROOT/"tools/export-static.py")
export = importlib.util.module_from_spec(spec); spec.loader.exec_module(export)
for invalid in ('<input list="javascript:alert(1)">','<div list="content-languages"></div>',
                '<datalist id="content-languages" onclick="alert(1)"></datalist>',
                '<datalist id="content-languages"><script src="assets/reader-preferences.js"></script></datalist>',
                '<datalist id="content-languages"><option href="https://example.test/">en</option></datalist>'):
    parser=export.StaticHTML(None,"index.php","index.html")
    try: parser.feed(invalid)
    except ValueError: pass
    else: raise AssertionError("Unsafe localized selector accepted")

def run(root, *command, expected=0, **env):
    p = subprocess.run(command, cwd=root, env={**os.environ, "CMS_INSTANCE_ROOT": str(root), **env},
                       capture_output=True, text=True, timeout=180)
    assert p.returncode == expected, (command, p.returncode, p.stdout, p.stderr)
    return p.stdout

with tempfile.TemporaryDirectory(prefix="split-export-test-") as temp:
    work = Path(temp)
    root = work / "instance"
    root.mkdir()
    for sub in ("core", "public", "tools"):
        shutil.copytree(ROOT / sub, root / sub)
    (root / "content-data/site-config").mkdir(parents=True)
    (root / "private/state").mkdir(parents=True)
    site = {"schema_version": 1, "site_id": "static-test", "site_key": "static-test", "site_name": "Static Fixture", "language": "de", "public_base_url": "https://editor.example.test/"}
    (root / "content-data/site-config/site.json").write_text(json.dumps(site))
    run(root, "php", "core/bin/initialize-split-databases.php", str(root))
    run(root, "php", "core/bin/initialize-site.php")
    run(root, "php", "core/bin/bootstrap-admin.php", "fixture-admin", "Fixture Admin", CMS_BOOTSTRAP_PASSWORD="fixture-not-a-real-account-password")
    with sqlite3.connect(root / "private/state/cms.sqlite") as db:
        actor = db.execute("SELECT user_id FROM cms_users WHERE login_name='fixture-admin'").fetchone()[0]
    stamp = "2024-01-01T10:00:00Z"
    with sqlite3.connect(root / "private/state/content.sqlite") as db:
        for number, slug, title, lifecycle, metadata, body in (
                (1, "listed", "Listed public heading", "published", "{}", "Public body marker.\n\n[Interaktiv](contact.php)"),
                (2, "private-draft", "PRIVATE_DRAFT_SENTINEL", "draft", "{}", "PRIVATE_DRAFT_BODY"),
                (3, "unlisted", "UNLISTED_SENTINEL", "published", '{"public_unlisted":true}', "UNLISTED_BODY")):
            ident = f"{number:032x}"
            db.execute("INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)", (site["site_id"], ident, stamp, actor))
            db.execute("INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                       (site["site_id"], ident, ident, 1, "post", "default", title, slug, "de", "structured", json.dumps(body), metadata, lifecycle, 1, actor, stamp))
            if lifecycle == "published":
                db.execute("INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)", (site["site_id"], ident, ident, stamp, "/" + slug))
        import struct, zlib
        def chunk(name, data):
            return struct.pack('>I', len(data)) + name + data + struct.pack('>I', zlib.crc32(name + data))
        png = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 1, 1, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(b'\x00\xff\x00\x00')) + chunk(b'IEND', b'')
        for num, rights, owner, title in ((10,"approved",1,"Approved fixture image"), (11,"restricted",1,"RESTRICTED_MEDIA_SENTINEL"), (12,"approved",3,"UNLISTED_MEDIA_SENTINEL")):
            media, fid, ident = f"{num:032x}", f"{num:064x}", f"{owner:032x}"
            db.execute("INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,title,alt_text,creator,license,rights_status,created_at,status,deleted) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
                       (site["site_id"],media,"media/"+media,"image","image/png",title,title,"Fixture creator","CC BY 4.0",rights,stamp,"active",0))
            db.execute("INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)",
                       (site["site_id"],fid,media,"original",f"media/{media}/image.png","image/png",len(png),hashlib.sha256(png).hexdigest()))
            db.execute("INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)",
                       (site["site_id"],f"{num + 100:032x}",media,ident,ident,None,"cover",num,stamp))
            directory = root / "content-data/content/cms/native/media" / media
            directory.mkdir(parents=True)
            (directory / "image.png").write_bytes(png)
    (root / "private/state/not-for-export.txt").write_text("PRIVATE_MAIL_RESEARCH_SENTINEL")
    watched = [root / f"private/state/{p}" for p in ("cms.sqlite", "content.sqlite", "not-for-export.txt")]
    before = [hashlib.sha256(p.read_bytes()).hexdigest() for p in watched]
    def build(out, dynamic=True, expected=0):
        args = ["python3", "tools/export-static.py", "--output", str(out), "--public-base-url", "https://static.example.test/archive/"]
        if dynamic: args += ["--cms-base-url", "https://editor.example.test/"]
        return run(root, *args, expected=expected)
    first, second = work / "first", work / "second"
    build(first); build(second)
    files = {p.relative_to(first).as_posix(): p.read_bytes() for p in first.rglob("*") if p.is_file()}
    assert files == {p.relative_to(second).as_posix(): p.read_bytes() for p in second.rglob("*") if p.is_file()}
    for name in files:
        assert not name.endswith((".php", ".sqlite")) and "private" not in name
    all_bytes = b"\n".join(files.values())
    for marker in (b"PRIVATE_DRAFT", b"UNLISTED_SENTINEL", b"UNLISTED_BODY", b"PRIVATE_MAIL_RESEARCH_SENTINEL", b"RESTRICTED_MEDIA_SENTINEL", b"UNLISTED_MEDIA_SENTINEL", b"fixture-not-a-real-account-password"):
        assert marker not in all_bytes, marker
    assert b"Public body marker" in files["seite-listed.html"]
    assert b'list="content-languages"' in files["index.html"] and b'<datalist id="content-languages">' in files["index.html"]
    assert b"https://static.example.test/archive/seite-listed.html" in files["seite-listed.html"]
    assert b"https://editor.example.test/" in files["seite-listed.html"]
    assert b"Listed public heading" in files["suche.html"]
    assert b"Approved fixture image" in all_bytes and any(name.startswith("media/") for name in files)
    for name, data in files.items():
        if name.endswith('.html'):
            assert b'src="media.php?' not in data and b'srcset="media.php?' not in data and b'href="media.php?' not in data, name
    release = json.loads(files["release.json"])
    assert release["dynamic_backend"] and all(hashlib.sha256(files[name]).hexdigest() == item["sha256"] for name, item in release["files"].items())
    assert [hashlib.sha256(p.read_bytes()).hexdigest() for p in watched] == before
    assert not (root / "private/state/page-metrics.sqlite").exists()
    build(first, expected=1)
    no_backend = work / "standalone"
    build(no_backend, False)
    assert b"Interaktive Serverfunktionen stehen in dieser Ausgabe nicht zur Verf" in (no_backend / "seite-listed.html").read_bytes()
    assert not (no_backend / "admin.php").exists()
    assert b'<datalist' not in (no_backend/"index.html").read_bytes()
    (root / "content-data/site-config/localization.json").write_text(json.dumps({"schema_version":1,"site_id":site["site_id"],"enabled_locales":["de"],"default_locale":"de","content_mode":"default","ui_mode":"en"}))
    localized=work/"localized"
    build(localized)
    local_html=(localized/"index.html").read_bytes()
    assert b'<html lang="en"' in local_html and b'Reading preferences' in local_html and b'<datalist id="content-languages">' in local_html
    (root / "content-data/site-config/localization.json").unlink()
    # The static output is additive; native renderer still returns the published page, and rejects private content.
    raw = run(root, "php", "core/bin/split-static-source.php", "render", "index.php", "seite=listed")
    assert "Public body marker" in raw and 'admin.php' in raw
    run(root, "php", "core/bin/split-static-source.php", "render", "index.php", "seite=unlisted", expected=1)
    # Exercise a real selected theme, including dynamic stylesheet and locally bundled images.
    (root / "content-data/site-config/theme-selection.json").write_text(json.dumps({"schema_version": 1, "site_id": site["site_id"], "theme_id":"heimatatlas"}))
    themed = work / "themed"
    build(themed)
    assert (themed / "theme.css").is_file() and b'design-heimatatlas' in (themed/"index.html").read_bytes()
    rendered = (themed/'seite-listed.html').read_bytes()
    if b'<picture' in rendered:
        assert b'srcset="media/' in rendered and b'srcset="media.php?' not in rendered
print("Split static export: deterministic public-only files, private and unlisted exclusion, rights gate, reader theme, standalone/dynamic backend, no database changes.")
