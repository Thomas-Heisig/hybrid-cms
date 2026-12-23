#!/usr/bin/env python3
"""Build a new, read-only static release from the installed public projections."""

import argparse
from html import escape, unescape
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
from urllib.parse import parse_qsl, urlencode, urlsplit
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "bin/static-export-source.php"
TYPES = ("service", "reference", "project", "chapter", "source")
SLUG = re.compile(r"[a-z0-9]+(?:-[a-z0-9]+)*")
STYLESHEET = re.compile(r"assets/[a-z0-9][a-z0-9-]{0,62}\.css")
RASTER = re.compile(r"assets/[a-z0-9][a-z0-9-]{0,47}/[A-Za-z0-9][A-Za-z0-9_-]{0,100}\.(?:gif|jpe?g|png|webp)")
MEDIA_TYPES = {"image/jpeg":"jpg", "image/png":"png", "image/gif":"gif",
               "image/webp":"webp", "application/pdf":"pdf"}
MAX_PAGES = 5000
MAX_RESOURCE = 64 * 1024 * 1024
MAX_BUNDLE = 1024 * 1024 * 1024


def require(condition, message):
    if not condition:
        raise ValueError(message)


def source(*args, optional=False):
    result = subprocess.run(
        ["php", "-d", "display_errors=0", "-d", "log_errors=0", str(SOURCE), *args],
        cwd=ROOT, capture_output=True, timeout=60, check=False,
        env={**os.environ, "CMS_STATIC_EXPORT": "1"},
    )
    if optional and result.returncode == 4:
        return None
    require(result.returncode == 0 and result.stdout,
            f"Öffentliche Exportquelle fehlgeschlagen: {args[0]}.")
    require(len(result.stdout) <= MAX_RESOURCE, "Einzeldatei überschreitet Exportgrenze.")
    return result.stdout


def route(path, **params):
    return path + ("?" + urlencode(sorted(params.items())) if params else "")


def route_key(path, pairs):
    require(len(dict(pairs)) == len(pairs), "Doppelte URL-Parameter.")
    params = dict(pairs)
    if path == "chronologie.php" and set(params) <= {"q","kind","sort","page"}:
        if params.get("q", "") == "" and params.get("kind", "") == "" and params.get("sort", "event_desc") == "event_desc":
            page = params.get("page", "1")
            return route(path, page=page) if page != "1" else path
    return route(path, **params)


def public_routes(manifest):
    pages = {"index.php": "index.html", "topics.php": "themen.html",
             "structured.php": "sammlungen.html", "chronologie.php": "chronologie.html"}
    if manifest["legal"]:
        pages["rechtliches.php"] = "rechtliches.html"
    for field, path, key, prefix in (
        ("classic","index.php","seite","seite"), ("topics","topics.php","slug","thema"),
        ("structured","structured.php","slug","inhalt"),
    ):
        for slug in sorted(manifest[field]):
            require(isinstance(slug, str) and len(slug) <= 100 and SLUG.fullmatch(slug),
                    "Ungültige Adresse im öffentlichen Bestand.")
            pages[route(path, **{key:slug})] = f"{prefix}-{slug}.html"
    for kind in ("", *TYPES):
        for topic in ("", *sorted(manifest["topics"])):
            if not (kind or topic):
                continue
            params = {k:v for k,v in (("type",kind),("topic",topic)) if v}
            # Fixed-length, injective prefixes distinguish the optional type and topic.
            name = "sammlung-" + (kind or "alle") + ("-thema-" + topic if topic else "")
            pages[route("structured.php", **params)] = name + ".html"
            require(len(pages) <= MAX_PAGES, "Zu viele kombinierte Sammlungsseiten.")
    count = manifest["chronologyPages"]
    require(isinstance(count, int) and 1 <= count <= MAX_PAGES, "Zu viele Chronologieseiten.")
    for page in range(2, count + 1):
        pages[route("chronologie.php", page=str(page))] = f"chronologie-{page}.html"
    require(len(pages) <= MAX_PAGES and len(set(pages.values())) == len(pages),
            "Zu viele Seiten oder doppelte Exportadresse.")
    return pages


class Release:
    def __init__(self, base, pages, directory):
        self.base = base
        self.pages = pages
        self.directory = directory
        self.files = {}
        self.assets = {}
        self.total = 0

    def write(self, name, data):
        require(name not in self.files and len(data) <= MAX_RESOURCE, "Doppelte oder zu große Datei.")
        self.total += len(data)
        require(self.total <= MAX_BUNDLE, "Exportpaket überschreitet 1 GiB.")
        target = self.directory / name
        target.parent.mkdir(parents=True, exist_ok=True)
        with target.open("xb") as handle:
            handle.write(data)
        self.files[name] = len(data)

    def canonical(self, name):
        return self.base if name == "index.html" else self.base + name

    def local_asset(self, path):
        if path in self.assets:
            return self.assets[path]
        if path == "design-settings.css.php":
            data = source("render", path, "")
            name = "assets/design-settings.css"
            require(not re.search(rb"url\s*\(|@import\b|@font-face\b", data, re.I),
                    "Experten-CSS enthält weitere Ressourcen.")
        elif STYLESHEET.fullmatch(path) and path not in {"assets/admin.css"}:
            original = ROOT / "public" / path
            require(original.is_file() and original.resolve() == original and original.stat().st_size <= MAX_RESOURCE,
                    "Stylesheet fehlt oder ist nicht regulär.")
            data = original.read_bytes()
            require(not re.search(rb"url\s*\(|@import\b|@font-face\b", data, re.I),
                    "Stylesheet bindet nicht geprüfte Ressourcen ein.")
            name = path
        elif RASTER.fullmatch(path):
            result = source("local-image", path)
            mime, data = result.split(b"\n", 1)
            extension = MEDIA_TYPES.get(mime.decode())
            require(extension is not None and Path(path).suffix.lower().lstrip(".").replace("jpeg","jpg") == extension,
                    "Bildformat stimmt nicht zur Dateiendung.")
            name = path
        else:
            return None
        self.write(name, data)
        self.assets[path] = name
        return name

    def media(self, params):
        if set(params) not in ({"id"}, {"id", "variant"}):
            return None
        identifier, variant = params["id"], params.get("variant", "original")
        if not re.fullmatch(r"[1-9][0-9]{0,8}", identifier) or variant not in ("original","thumbnail","medium","large"):
            return None
        key = route("media.php", id=identifier, variant=variant)
        if key in self.assets:
            return self.assets[key]
        result = source("media", identifier, variant, optional=True)
        if result is None:
            return None
        mime, data = result.split(b"\n", 1)
        ext = MEDIA_TYPES.get(mime.decode())
        require(ext is not None, "Nicht freigegebener Medientyp.")
        name = f"media/{identifier}-{variant}.{ext}"
        self.write(name, data)
        self.assets[key] = name
        return name

    def link(self, value, resource=False):
        if not value or any(ord(char) < 32 for char in value) or "\\" in value:
            return None
        parts = urlsplit(value)
        if parts.scheme or parts.netloc:
            if not resource and parts.scheme in ("https","http","mailto") and parts.username is None and parts.password is None and (parts.netloc or parts.scheme == "mailto"):
                # Links to the same configured site must not lead back to its dynamic administration.
                if value == self.base:
                    return "index.html"
                if value.startswith(self.base):
                    return self.link(value[len(self.base):], resource)
                if parts.netloc and parts.netloc.lower() == urlsplit(self.base).netloc.lower():
                    return None
                return value
            return None
        if not parts.path:
            return "#" + parts.fragment if parts.fragment and not parts.query and not resource else None
        if parts.path.startswith("/") or set(parts.path.split("/")) & {".",".."}:
            return None
        try:
            pairs = parse_qsl(parts.query, keep_blank_values=True, max_num_fields=6, strict_parsing=True)
            key = route_key(parts.path, pairs)
        except ValueError:
            return None
        if key in self.pages and not resource:
            return self.pages[key] + ("#" + parts.fragment if parts.fragment else "")
        if parts.path == "media.php" and len(dict(pairs)) == len(pairs):
            return self.media(dict(pairs))
        if not parts.query and not parts.fragment:
            return self.local_asset(parts.path)
        return None

    def metadata(self, document, name, original):
        url = self.canonical(name)
        title = document.title.strip()
        require(bool(title), "Titel fehlt.")
        tags = [
            '<link rel="canonical" href="' + escape(url, quote=True) + '">',
            '<meta property="og:url" content="' + escape(url, quote=True) + '">',
            '<meta property="og:title" content="' + escape(title, quote=True) + '">',
            '<meta property="og:type" content="' + ("article" if original.get("@type") == "Article" else "website") + '">',
        ]
        if original:
            # Preserve public schema attributes, but replace dynamic document identity with static identity.
            dynamic = original.get("url")
            def transform(value):
                if isinstance(value, dict):
                    return {k: transform(v) for k,v in value.items()}
                if isinstance(value, list):
                    return [transform(v) for v in value]
                if isinstance(value, str) and isinstance(dynamic, str) and (value == dynamic or value.startswith(dynamic + "#")):
                    return url + value[len(dynamic):]
                return value
            schema = transform(original)
            schema["url"] = url
            safe = json.dumps(schema, ensure_ascii=False, sort_keys=True, separators=(",",":")).replace("<","\\u003c").replace(">","\\u003e").replace("&","\\u0026")
            tags.append('<script type="application/ld+json">' + safe + '</script>')
        return "\n".join(tags) + "\n"

    def finish(self):
        names = sorted(self.pages.values())
        sitemap = ET.Element("urlset", xmlns="http://www.sitemaps.org/schemas/sitemap/0.9")
        for name in names:
            ET.SubElement(ET.SubElement(sitemap, "url"), "loc").text = self.canonical(name)
        self.write("sitemap.xml", ET.tostring(sitemap, encoding="utf-8", xml_declaration=True) + b"\n")
        self.write("robots.txt", f"User-agent: *\nDisallow:\nSitemap: {self.base}sitemap.xml\n".encode())
        self.write(".nojekyll", b"")


class StaticHTML(HTMLParser):
    TAGS = set("html head title meta link body a header main aside details summary dl dt dd time p h1 h2 h3 h4 h5 h6 ul ol li article section div br footer nav span strong em b i blockquote code pre img figure figcaption hr small sup sub table caption thead tbody tr th td".split())
    VOID = {"meta","link","br","img","hr"}
    ATTRS = set("lang charset name content property rel href src srcset sizes type class id tabindex role datetime start scope title width height alt loading decoding aria-label aria-labelledby aria-current aria-hidden aria-describedby data-sticky data-sticky-header data-sticky-footer data-footer-mode data-site-design data-design-custom data-a11y-purpose".split())

    def __init__(self, release, name):
        super().__init__(convert_charrefs=False)
        self.release, self.name = release, name
        self.result = []
        self.suppress = None
        self.schema = {}
        self.schema_text = ""
        self.title = ""
        self.in_title = False
        self.anchors = []
        self.head_closed = False

    def handle_comment(self, data):
        # Comments are not public content and may contain deployment notes.
        pass

    def handle_decl(self, decl):
        require(decl.lower() == "doctype html", "Unerwartete Dokumentdeklaration.")
        self.result.append("<!doctype html>")

    def handle_starttag(self, tag, attrs):
        if self.suppress:
            return
        values = dict(attrs)
        require(len(values) == len(attrs), "Doppelte HTML-Attribute.")
        if tag == "form":
            self.suppress = "form"
            self.result.append('<p>Interaktive Filter stehen nur in der laufenden CMS-Website zur Verfügung.</p>')
            return
        if tag == "script":
            require(values == {"type":"application/ld+json"} and not self.schema, "Nicht freigegebenes Skript.")
            self.suppress = "script"
            return
        if tag == "link" and values.get("rel") == "canonical":
            return
        if tag == "meta" and values.get("property", "").startswith("og:"):
            return
        require(tag in self.TAGS, "Nicht freigegebenes HTML-Element: " + tag)
        if tag == "title":
            self.in_title = True
        if tag == "a":
            target = values.get("href", "")
            if target in {"admin.php", "suche", "suche.php", "contact.php"}:
                self.suppress = "a"
                return
        cleaned = {}
        for key, value in attrs:
            require(key in self.ATTRS and value is not None, "Nicht freigegebenes HTML-Attribut: " + key)
            if key in ("href","src"):
                mapped = self.release.link(value, resource=tag in {"img","link"})
                if key == "src" or tag == "link":
                    require(mapped is not None, "Öffentliche Ressource nicht exportierbar.")
                if mapped is not None:
                    cleaned[key] = mapped
                    if tag == "a" and mapped.startswith("media/") and mapped.endswith(".pdf"):
                        cleaned["download"] = "download"
            elif key == "srcset":
                choices = []
                for item in value.split(","):
                    pieces = item.strip().split()
                    require(len(pieces) == 2 and re.fullmatch(r"[1-9][0-9]*w", pieces[1]), "Unbekanntes srcset.")
                    mapped = self.release.link(pieces[0], resource=True)
                    require(mapped is not None, "Bildvariante nicht exportierbar.")
                    choices.append(mapped + " " + pieces[1])
                cleaned[key] = ", ".join(choices)
            else:
                cleaned[key] = value
        if tag == "meta":
            require(set(cleaned) <= {"charset","name","content"} and cleaned.get("name") in {None,"viewport","description","cms-release"},
                    "Nicht freigegebenes Meta-Element.")
        if tag == "link":
            require(cleaned.get("rel") in {"stylesheet","icon"}, "Nicht freigegebener Ressourcenlink.")
        if tag == "a":
            # Never keep a dead local URL or query; the published link label remains readable.
            actual = "a" if "href" in cleaned else "span"
            self.anchors.append(actual)
            tag = actual
            if actual == "span":
                cleaned.pop("rel", None)
                cleaned.pop("aria-current", None)
        self.result.append("<" + tag + "".join(f' {k}="{escape(v, quote=True)}"' for k,v in cleaned.items()) + ">")

    def handle_startendtag(self, tag, attrs):
        require(tag in self.VOID, "Unerwartetes selbstschließendes Element.")
        self.handle_starttag(tag, attrs)

    def handle_endtag(self, tag):
        if self.suppress:
            if tag == self.suppress:
                if tag == "script":
                    self.schema = json.loads(self.schema_text)
                    require(isinstance(self.schema, dict), "Ungültige Schema.org-Daten.")
                self.suppress = None
            return
        require(tag in self.TAGS and tag not in self.VOID, "Unerwartetes HTML-Ende.")
        if tag == "title":
            self.in_title = False
        elif tag == "a":
            require(bool(self.anchors), "Ungültiger Linkaufbau.")
            tag = self.anchors.pop()
        elif tag == "head":
            require(not self.head_closed, "Mehrere Kopfbereiche.")
            self.head_closed = True
            self.result.append(self.release.metadata(self, self.name, self.schema))
        self.result.append("</" + tag + ">")

    def handle_data(self, data):
        if self.suppress == "script":
            self.schema_text += data
        elif not self.suppress:
            self.result.append(data)
            if self.in_title:
                self.title += data

    def handle_entityref(self, name):
        self.handle_data("&" + name + ";")
        if self.in_title:
            self.title = self.title[:-len(name)-2] + unescape("&" + name + ";")

    def handle_charref(self, name):
        self.handle_entityref("#" + name)

    def finish(self):
        self.close()
        require(self.head_closed and not self.suppress and not self.anchors, "Unvollständiges Dokument.")
        return "".join(self.result).encode("utf-8")


def export(output, public_base):
    require(not output.exists() and not output.is_symlink() and output.parent.is_dir(),
            "Ausgabeziel muss neu sein und sein Elternordner existieren.")
    output = output.resolve()
    require(output != ROOT and ROOT not in output.parents and output not in ROOT.parents,
            "Export niemals in oder über dem Installationsverzeichnis ablegen.")
    os.environ["CMS_PUBLIC_BASE_URL"] = public_base
    manifest = json.loads(source("manifest"))
    require(manifest.get("base") is not None, "Explizite kanonische HTTPS-Zieladresse erforderlich.")
    pages = public_routes(manifest)
    with tempfile.TemporaryDirectory(prefix=".cms-export-", dir=output.parent) as staging:
        release = Release(manifest["base"], pages, Path(staging))
        for key, name in sorted(pages.items()):
            path, _, query = key.partition("?")
            raw = source("render", path, query).decode("utf-8")
            parser = StaticHTML(release, name)
            parser.feed(raw)
            release.write(name, parser.finish())
        release.finish()
        output.mkdir(mode=0o700)
        try:
            shutil.copytree(staging, output, dirs_exist_ok=True)
        except Exception:
            shutil.rmtree(output)
            raise
    print(f"Geprüfter statischer Export: {len(pages)} Seiten, {len(release.files)} Dateien. Keine Redaktion, keine PHP-Dateien.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--public-base-url", required=True)
    args = parser.parse_args()
    try:
        export(args.output, args.public_base_url)
    except (ValueError, RuntimeError, OSError, subprocess.SubprocessError) as error:
        parser.exit(1, "Export abgebrochen: " + str(error) + "\n")


if __name__ == "__main__":
    main()
