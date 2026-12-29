#!/usr/bin/env python3
"""Build an optional, immutable static reading release from a Split CMS installation."""
from __future__ import annotations

import argparse
import ctypes
import hashlib
from html import escape
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import sqlite3
import subprocess
import tempfile
import sys
from urllib.parse import parse_qsl, urlencode, urlsplit
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
SLUG = re.compile(r"[a-z0-9]+(?:-[a-z0-9]+)*")
LANG = re.compile(r"[a-z]{2}(?:-[A-Z]{2})?")
HEX32, HEX64 = re.compile(r"[a-f0-9]{32}"), re.compile(r"[a-f0-9]{64}")
CSS = {"assets/" + p for p in ("public.css", "style.css", "reader-preferences.css", "ux-interactions.css", "atlas-places-map.css", "atlas-reading-media.css", "article-presentation.css", "starter.css", "compatibility-theme.css", "site-design-navigation.css", "design-heimatatlas.css")}
JS = {"assets/" + p for p in ("reader-preferences.js", "ux-interactions.js", "atlas-places-map.js", "atlas-chronology.js", "atlas-reading-media.js", "content-layout.js", "article-presentation.js", "workshop-device-maps.js")}
ART = {"assets/atlas-cover-drawing.svg", "assets/design/heimatatlas-bildmarke.webp", "assets/design/heimatatlas-landschaft.webp"}
DYNAMIC = {"suche.php", "contact.php", "workshop.php", "calculator.php", "projects.php", "gallery.php", "bilderbibliothek.php", "chronologie.php"}
MAX_FILE, MAX_TOTAL, MAX_PAGES = 110 * 1024**2, 4 * 1024**3, 10000


def require(condition, message):
    if not condition:
        raise ValueError(message)


def activate(staging, output):
    """Publish the completed sibling directory without replacing an existing target."""
    if os.name == "nt":
        staging.rename(output)  # Windows rename refuses an existing destination.
        return
    libc = ctypes.CDLL(None, use_errno=True)
    if sys.platform.startswith("linux") and hasattr(libc, "renameat2"):
        result = libc.renameat2(-100, os.fsencode(staging), -100, os.fsencode(output), 1)
    elif sys.platform == "darwin" and hasattr(libc, "renamex_np"):
        result = libc.renamex_np(os.fsencode(staging), os.fsencode(output), 4)
    else:
        raise ValueError("Dateisystem unterstützt keine geprüfte exklusive Release-Aktivierung.")
    if result != 0:
        raise OSError(ctypes.get_errno(), "Statisches Ziel konnte nicht exklusiv aktiviert werden.")


def base_url(value):
    parts = urlsplit(value)
    require(parts.scheme == "https" and parts.hostname and not parts.username and not parts.password
            and not parts.query and not parts.fragment and parts.path.endswith("/")
            and re.fullmatch(r"(?:/[A-Za-z0-9_-]+)*/", parts.path)
            and re.fullmatch(r"[a-z0-9.-]+(?::[0-9]{1,5})?", parts.netloc)
            and (parts.port is None or 1 <= parts.port <= 65535), "HTTPS-Basisadresse ohne Parameter erforderlich.")
    return value


def route(path, params=None):
    return path + ("?" + urlencode(sorted(params.items())) if params else "")


def split_route(value):
    require(not any(ord(c) < 32 for c in value) and "\\" not in value, "Ungültige Adresse.")
    parts = urlsplit(value)
    pairs = parse_qsl(parts.query, keep_blank_values=True, max_num_fields=16, strict_parsing=True)
    require(len(dict(pairs)) == len(pairs), "Mehrfacher URL-Parameter.")
    return parts, dict(pairs)


class Source:
    def __init__(self, instance):
        self.instance = instance
        self.env = {**os.environ, "CMS_INSTANCE_ROOT": str(instance), "CMS_PAGE_METRICS_DISABLE": "1"}
        self.tool = instance / "core/bin/split-static-source.php"
        require(self.tool.is_file(), "Split-Exportquelle fehlt.")

    def run(self, *args):
        result = subprocess.run(["php", "-d", "display_errors=0", str(self.tool), *args], cwd=self.instance,
                                env=self.env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=180, check=False)
        require(result.returncode == 0 and result.stdout and len(result.stdout) <= MAX_FILE,
                "Öffentliche Exportquelle fehlgeschlagen: " + args[0])
        if args[0] == "render":
            require(re.findall(rb"\nSTATIC_STATUS=(\d+)\n", result.stderr) == [b"200"],
                    "Öffentliche Route nicht erfolgreich renderbar: " + args[1])
        return result.stdout

    def manifest(self):
        return json.loads(self.run("manifest"))

    def render(self, key):
        path, _, query = key.partition("?")
        return self.run("render", path, query)


class StableInput:
    """Detect concurrent editorial changes. Operator must also pause deployment and writes."""
    def __init__(self, root):
        self.root = root
        self.db = []

    def __enter__(self):
        for name in ("cms.sqlite", "content.sqlite"):
            path = self.root / "private/state" / name
            require(path.is_file() and not path.is_symlink(), "Instanzdatenbank fehlt.")
            connection = sqlite3.connect(path.as_uri() + "?mode=ro", uri=True)
            self.db.append((connection, connection.execute("PRAGMA data_version").fetchone()[0]))
        self.files = self.signatures()
        return self

    def signatures(self):
        # Do not read private mail, credentials, or research. Only track configuration and rights-file stat data.
        paths = []
        for name in ("content-data/site-config", "content-data/content/cms/media-metadata", "content-data/site-assets"):
            directory = self.root / name
            if directory.is_dir():
                require(directory.resolve() == directory, "Verlinktes Quellverzeichnis.")
                paths += sorted(p for p in directory.iterdir() if p.is_file())
        return [(p.relative_to(self.root).as_posix(), p.stat().st_size, p.stat().st_mtime_ns) for p in paths]

    def check(self):
        require(self.files == self.signatures() and all(conn.execute("PRAGMA data_version").fetchone()[0] == version
                for conn, version in self.db), "Instanz während des Exports geändert; bitte erneut im Wartungsfenster bauen.")

    def __exit__(self, *exc):
        for connection, _ in self.db:
            connection.close()


class Release:
    def __init__(self, source, manifest, directory, base, backend):
        self.source, self.directory, self.base, self.backend = source, directory, base, backend
        self.source_base = manifest.get("source_base")
        self.routes = {"index.php": "index.html"}
        self.assets = {}
        self.files = {}
        self.total = 0
        self.manifest = manifest
        self.slugs = {}
        self.views = set(manifest["views"])
        self.dynamic_links = 0
        self.media = manifest["media"] if isinstance(manifest["media"], dict) else {}
        self.tracks = manifest["tracks"] if isinstance(manifest["tracks"], dict) else {}
        self.art = ART | set(manifest.get("assets", []))
        require(all(re.fullmatch(r"assets/[a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp)", p)
                    for p in manifest.get("assets", [])), "Ungültige öffentliche Theme-Ressource.")
        for item in manifest["pages"]:
            slug, language = item["slug"], item["language"]
            require(SLUG.fullmatch(slug) and len(slug) <= 200 and LANG.fullmatch(language), "Ungültige Inhaltsadresse.")
            require(slug not in self.slugs, "Mehrdeutige öffentliche Inhaltsadresse.")
            self.slugs[slug] = language
            self.routes[route("index.php", {"seite": slug})] = "seite-" + slug + ".html"
        require(len(self.routes) <= MAX_PAGES, "Zu viele öffentliche Inhaltsseiten.")
        languages = sorted(set(self.slugs.values()) | {manifest["language"]})
        for view in sorted(self.views):
            require(re.fullmatch(r"[a-z]+", view), "Ungültiger Übersichtstyp.")
            self.routes[route("index.php", {"ansicht": view})] = f"{view}.html"
            self.routes[route("index.php", {"ansicht": view, "sprache": ""})] = f"ansicht-{view}-alle.html"
            for language in languages:
                self.routes[route("index.php", {"ansicht": view, "sprache": language})] = f"ansicht-{view}-{language}.html"
        self.routes[route("index.php", {"sprache": ""})] = "start-alle.html"
        for language in languages:
            self.routes[route("index.php", {"sprache": language})] = f"start-{language}.html"
        self.routes["bilderbibliothek.php"] = "medien.html"
        require(len(set(self.routes.values())) == len(self.routes) <= MAX_PAGES, "Doppelte oder zu viele Exportadressen.")

    def write(self, name, data):
        require(name not in self.files and len(data) <= MAX_FILE and self.total + len(data) <= MAX_TOTAL,
                "Doppelte oder zu große Exportdatei.")
        require(re.fullmatch(r"(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+", name) and not set(name.split("/")) & {".", ".."}, "Ungültiger Ausgabepfad.")
        target = self.directory / name
        target.parent.mkdir(parents=True, exist_ok=True)
        with target.open("xb") as handle:
            handle.write(data)
        self.files[name] = {"sha256": hashlib.sha256(data).hexdigest(), "bytes": len(data)}
        self.total += len(data)
        return name

    def canonical(self, name):
        return self.base if name == "index.html" else self.base + name

    def asset(self, path):
        if path not in CSS | JS | self.art:
            return None
        if path in self.assets:
            return self.assets[path]
        original = self.source.instance / "public" / path
        require(original.is_file() and original.resolve() == original and original.stat().st_size <= MAX_FILE,
                "Öffentliche Programmressource fehlt oder ist verlinkt.")
        content = original.read_bytes()
        if path in CSS:
            # Public program assets are fixed, expected files. CSS must not import further styles.
            require(not re.search(rb"@import\b", content, re.I), "Nicht freigegebener CSS-Import.")
            require(not re.search(rb"url\s*\(", content, re.I), "Statische CSS-Ressource braucht ausdrückliche Zuordnung.")
        if path in self.art and not path.endswith(".svg"):
            require((path.endswith(".png") and content.startswith(b"\x89PNG\r\n\x1a\n"))
                    or (path.endswith(".jpg") and content.startswith(b"\xff\xd8\xff"))
                    or (path.endswith(".webp") and content.startswith(b"RIFF") and content[8:12] == b"WEBP"),
                    "Ungültiges öffentliches Theme-Bildformat.")
        self.assets[path] = self.write(path, content)
        return path

    def binary(self, path, params):
        key = route(path, params)
        if key in self.assets:
            return self.assets[key]
        if path in {"media.php", "bilderbibliothek.php"}:
            if set(params) - {"id", "file", "thumb"} or not HEX32.fullmatch(params.get("id", "")) \
                    or not HEX64.fullmatch(params.get("file", "")) or (params["id"] + ":" + params["file"]) not in self.media:
                return None
            thumb = params.get("thumb", "original")
            if thumb not in {"320", "640", "1280", "original"} or ("thumb" in params and thumb == "original"):
                return None
            if path == "bilderbibliothek.php":
                if set(params) != {"id", "file"}:
                    return None
                name = "medium-" + params["id"] + "-" + params["file"] + ".html"
                self.routes[key] = name
                require(len(self.routes) <= MAX_PAGES, "Zu viele Medien-Detailseiten.")
                return name
            identity = "media/" + params["id"] + "-" + params["file"] + "-" + thumb
        elif path == "theme-asset.php":
            if set(params) != {"name"} or not re.fullmatch(r"[a-z0-9][a-z0-9_-]{0,100}\.(?:jpg|png|webp)", params["name"]):
                return None
            identity = "media/theme-" + params["name"]
        elif path == "captions.php":
            if set(params) - {"seite", "track", "format"} or params.get("seite", "") + ":" + params.get("track", "") not in self.tracks:
                return None
            if params.get("format") == "text":
                name = "textspur-" + params["seite"] + "-" + params["track"] + ".html"
                self.routes[key] = name
                require(len(self.routes) <= MAX_PAGES, "Zu viele Textalternativen.")
                return name
            if params.get("format", "vtt") != "vtt":
                return None
            identity = "media/track-" + params["seite"] + "-" + params["track"]
        else:
            return None
        data = self.source.render(key)
        ext = ("png" if data.startswith(b"\x89PNG\r\n\x1a\n") else "jpg" if data.startswith(b"\xff\xd8\xff")
               else "webp" if data.startswith(b"RIFF") and data[8:12] == b"WEBP"
               else "pdf" if data.startswith(b"%PDF-") else "mp3" if data.startswith(b"ID3") or (len(data) > 2 and data[0] == 255 and data[1] & 0xe0 == 0xe0)
               else "mp4" if data[4:8] == b"ftyp" else "vtt" if data.startswith(b"WEBVTT") else None)
        require(ext is not None, "Unbekanntes Format einer öffentlichen Medienausgabe.")
        if path == "media.php":
            mime = self.media[params["id"] + ":" + params["file"]]
            permitted = {"image": {"png", "jpg", "webp"}, "audio/mpeg": {"mp3"}, "video/mp4": {"mp4"}, "application/pdf": {"pdf"}}
            require(ext in permitted.get(mime, set()), "Medientyp stimmt nicht mit öffentlicher Freigabe überein.")
        else:
            require(ext == ("vtt" if path == "captions.php" else "png"), "Medientyp stimmt nicht zur öffentlichen Route.")
        self.assets[key] = self.write(identity + "." + ext, data)
        return self.assets[key]

    def theme(self):
        if "theme.php" in self.assets:
            return self.assets["theme.php"]
        css = self.source.render("theme.php").decode("utf-8")
        require(not re.search(r"@import\b", css, re.I), "Nicht freigegebener Theme-Import.")
        url_expression = re.compile(r'''url\(\s*(?:"([^"]*)"|'([^']*)'|([^\s)]+))\s*\)''', re.I)
        def replace(match):
            value = next(x for x in match.groups() if x is not None)
            # Exact built-in, non-executable inline search icon (not arbitrary SVG uploads).
            if value == "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='18' height='18' viewBox='0 0 24 24' fill='none' stroke='%2321472d' stroke-width='2'%3E%3Ccircle cx='10' cy='10' r='6'/%3E%3Cpath d='m15 15 5 5'/%3E%3C/svg%3E":
                return match.group(0)
            mapped = self.link(value, resource=True)
            require(mapped is not None and not mapped.startswith(("http:", "https:")), "Theme-Ressource nicht exportierbar.")
            return 'url("' + mapped + '")'
        require(len(url_expression.findall(css)) == len(re.findall(r"url\s*\(", css, re.I)), "Nicht zugeordnete CSS-Ressource.")
        css = url_expression.sub(replace, css)
        self.assets["theme.php"] = self.write("theme.css", css.encode("utf-8"))
        return "theme.css"

    def dynamic(self, path, params, fragment=""):
        if not self.backend:
            return None
        self.dynamic_links += 1
        return self.backend + route(path, params) + ("#" + fragment if fragment else "")

    def link(self, value, resource=False, current=None, form=False):
        if not value:
            return None
        try:
            parts, params = split_route(value)
        except (ValueError, TypeError):
            return None
        if parts.scheme or parts.netloc:
            if value.startswith(self.source_base or "\0"):
                return self.link(value[len(self.source_base):] or "index.php", resource, current, form)
            if resource or form:
                return None
            return value if parts.scheme in {"https", "http", "mailto"} and not parts.username and not parts.password else None
        path = parts.path
        if not path or path == "/":
            if not params and parts.fragment:
                return "#" + parts.fragment
            path = (current or "index.php").partition("?")[0] if not path else "index.php"
        if path.startswith("/") or set(path.split("/")) & {".", ".."}:
            return None
        fragment = "#" + parts.fragment if parts.fragment else ""
        if path == "suche.php" and not resource:
            return route("suche.html", params) + fragment
        if form:
            return self.dynamic(path, params) if path in DYNAMIC | {"index.php"} else None
        if path == "theme.php" and not params and resource:
            return self.theme()
        if path in {"media.php", "theme-asset.php", "captions.php"} or (path == "bilderbibliothek.php" and "id" in params):
            mapped = self.binary(path, params)
            return mapped + fragment if mapped else None
        if path in CSS | JS | self.art and set(params) <= {"v"}:
            mapped = self.asset(path)
            return mapped + fragment if mapped else None
        if resource:
            return None
        if path == "index.php":
            if "seite" in params:
                slug = params["seite"]
                if slug not in self.slugs:
                    return None  # includes public-unlisted, regardless of explicit address
                if set(params) <= {"seite", "sprache"}:
                    if "sprache" in params and params["sprache"] not in {"", self.slugs[slug]}:
                        return None
                    return self.routes[route(path, {"seite": slug})] + fragment
                return None
            if set(params) <= {"ansicht", "sprache"}:
                mapped = self.routes.get(route(path, params))
                if mapped:
                    return mapped + fragment
            if "ansicht" in params and params["ansicht"] not in self.views:
                return None
            return self.dynamic(path, params, parts.fragment)
        key = route(path, params)
        if key in self.routes:
            return self.routes[key] + fragment
        if path in DYNAMIC:
            if path == "gallery.php" and params.get("seite") not in self.slugs:
                return None
            return self.dynamic(path, params, parts.fragment)
        if path == "admin.php" and not params:
            return self.dynamic(path, {})  # explicit sign-in on the dynamic installation, never a private record
        return None

    def search(self):
        rows = [{"title": p["title"], "summary": p.get("summary") or "", "role": p["role"], "language": p["language"],
                 "href": self.routes[route("index.php", {"seite": p["slug"]})]} for p in self.manifest["pages"]]
        rows.sort(key=lambda p: (p["title"].casefold(), p["href"]))
        items = "".join('<li><article><h2><a href="' + escape(p["href"], quote=True) + '">' + escape(p["title"]) +
                        '</a></h2><p>' + escape(p["summary"]) + '</p></article></li>' for p in rows)
        content = ('<!doctype html><html lang="' + escape(self.manifest["language"], quote=True) +
                   '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                   '<title>Suche und Inhaltsarchiv</title><link rel="stylesheet" href="assets/public.css">'
                   '<link rel="canonical" href="' + escape(self.canonical("suche.html"), quote=True) +
                   '"><script src="static-search.js" defer></script></head><body><main id="inhalt" class="starter-main">'
                   '<nav><a href="index.html">Startseite</a></nav><h1>Suche und Inhaltsarchiv</h1>'
                   '<label for="query">Titel und Einleitungen durchsuchen</label> <input id="query" type="search">'
                   '<p id="status" role="status" aria-live="polite"></p>' +
                   ('<p><a href="' + escape(self.backend + "suche.php", quote=True) + '">Erweiterte Suche in der aktuellen CMS-Website</a></p>' if self.backend else "") +
                   '<ul id="results" class="content-list">' + items + '</ul></main></body></html>')
        self.asset("assets/public.css")
        self.write("suche.html", content.encode("utf-8"))
        self.write("static-search.js", b"'use strict';\nconst input = document.getElementById('query');\nconst list = Array.from(document.querySelectorAll('#results > li'));\nconst status = document.getElementById('status');\nfunction filter(){ const q = input.value.toLocaleLowerCase().trim().split(/\\s+/); let count=0; for(const item of list){const text=item.textContent.toLocaleLowerCase(); item.hidden=!q.every(term=>text.includes(term)); if(!item.hidden) count++;} status.textContent=count+' Treffer'; }\ninput.value=new URLSearchParams(location.search).get('q')||'';input.addEventListener('input',filter);filter();\n")

    def finish(self):
        self.search()
        sitemap = ET.Element("urlset", xmlns="http://www.sitemaps.org/schemas/sitemap/0.9")
        for name in sorted([*self.routes.values(), "suche.html"]):
            if name in self.files:
                ET.SubElement(ET.SubElement(sitemap, "url"), "loc").text = self.canonical(name)
        self.write("sitemap.xml", ET.tostring(sitemap, encoding="utf-8", xml_declaration=True) + b"\n")
        self.write("robots.txt", f"User-agent: *\nDisallow:\nSitemap: {self.base}sitemap.xml\n".encode())
        self.write(".nojekyll", b"")
        # Only hashes and public output names; no source filesystem, database, or private state.
        self.write("release.json", (json.dumps({"format": "hybrid-cms-static-release", "version": 1,
                    "files": self.files, "dynamic_backend": bool(self.backend)}, sort_keys=True, indent=2) + "\n").encode())


class StaticHTML(HTMLParser):
    # The public renderer is already an escaped projection. This second boundary excludes active HTML,
    # executable uploads, arbitrary scripts and resource URLs not mapped through the release allowlist.
    TAGS = set("html head title meta link body a header main aside details summary dl dt dd time p h1 h2 h3 h4 h5 h6 ul ol li article section div br footer nav span strong em b i blockquote code pre img figure figcaption hr small sup sub table caption thead tbody tfoot tr th td address abbr mark s del ins kbd samp var q cite bdi bdo wbr audio video source track picture form noscript label input button select option optgroup datalist textarea fieldset legend output progress meter svg g path rect circle ellipse line polyline polygon text tspan image defs use symbol title desc".split())
    VOID = set("meta link br img hr input source track wbr".split())
    ATTRS = set("lang dir charset name content property rel href src srcset sizes type class id tabindex role datetime start scope title width height alt loading decoding aria-label aria-labelledby aria-current aria-hidden aria-describedby data-sticky data-sticky-header data-sticky-footer data-footer-mode data-site-design data-design-custom data-a11y-purpose hidden open controls preload kind srclang label default target download method action for value checked selected disabled readonly required placeholder maxlength minlength min max step pattern multiple size autocomplete autofocus novalidate formnovalidate rows cols colspan rowspan scope headers align defer async referrerpolicy poster loop muted playsinline autocapitalize inputmode spellcheck viewbox d fill stroke stroke-width stroke-linecap stroke-linejoin x y x1 y1 x2 y2 cx cy r rx ry points transform opacity preserveaspectratio focusable xmlns hreflang fetchpriority media text-anchor dominant-baseline font-size stroke-dasharray vector-effect dx dy fill-rule stroke-opacity font-weight".split())

    def __init__(self, release, key, name):
        super().__init__(convert_charrefs=False)
        self.release, self.key, self.name = release, key, name
        self.result = []
        self.anchor_stack = []
        self.suppress = None
        self.schema = None
        self.schema_text = ""
        self.seen_head = False
        self.form_depth = 0
        self.in_datalist = False

    def handle_comment(self, data):
        pass

    def handle_decl(self, declaration):
        require(declaration.lower() == "doctype html", "Ungültige Dokumentdeklaration.")
        self.result.append("<!doctype html>")

    def handle_starttag(self, tag, attrs):
        if self.suppress:
            if self.suppress == "form" and tag == "form": self.form_depth += 1
            return
        values = dict(attrs)
        require(len(values) == len(attrs), "Doppelte HTML-Attribute.")
        if self.in_datalist:
            require(tag == "option" and set(values) <= {"value", "label", "disabled"},
                    "Nicht freigegebener Inhalt einer statischen Auswahlliste.")
        if tag == "script":
            if values == {"type": "application/ld+json"} and self.schema is None:
                self.suppress = "schema"
                return
            src = values.get("src", "")
            mapped = self.release.link(src, resource=True, current=self.key)
            require(mapped is not None and mapped.partition("?")[0] in JS and set(values) <= {"src", "defer", "async"}, "Nicht freigegebenes öffentliches Skript.")
            self.result.append('<script src="' + escape(mapped, quote=True) + '" defer></script>')
            self.suppress = "script"
            return
        if tag == "form":
            target = self.release.link(values.get("action", self.key.partition("?")[0]), current=self.key, form=True)
            if target is None or values.get("method", "get").lower() != "get":
                self.suppress = "form"; self.form_depth = 1
                self.result.append('<p>Diese Funktion steht in der laufenden CMS-Website zur Verfügung.</p>')
                return
            values["action"] = target
            attrs = list(values.items())
        require(tag in self.TAGS, "Nicht freigegebenes HTML-Element: " + tag)
        # A published language selector may use an inert datalist. Nothing in
        # this element or its input reference may create a resource or script.
        if tag == "datalist":
            require(set(values) <= {"id", "class", "lang", "dir", "aria-label", "aria-labelledby"}
                    and re.fullmatch(r"[A-Za-z][A-Za-z0-9_-]{0,100}", values.get("id", "")),
                    "Ungültige statische Auswahlliste.")
            self.in_datalist = True
        if tag == "head":
            require(not self.seen_head, "Mehrere Kopfbereiche.")
            self.seen_head = True
        if tag == "link" and values.get("rel") == "canonical":
            # Canonical output is inserted below, never the source PHP URL.
            return
        if tag == "meta" and (values.get("name", "").lower() == "robots" or "http-equiv" in values):
            # A public-unlisted or noindex page must not become an indexable static publication.
            require("http-equiv" not in values and "noindex" not in values.get("content", "").lower(), "Nicht indexierbare oder aktive Seite nicht exportierbar.")
            return
        cleaned = {}
        for attr, value in attrs:
            if attr == "list":
                require(tag == "input" and isinstance(value, str) and re.fullmatch(r"[A-Za-z][A-Za-z0-9_-]{0,100}", value),
                        "Ungültiger statischer Auswahllistenverweis.")
                cleaned[attr] = value
                continue
            require(attr in self.ATTRS or re.fullmatch(r"(?:aria|data)-[a-z0-9_-]+", attr), "Nicht freigegebenes HTML-Attribut: " + attr)
            if attr in {"href", "src", "poster"}:
                # Preserve CSS/link, image, audio and video references only through approved local bytes.
                is_resource = tag not in {"a"} and not (tag == "link" and values.get("rel") == "alternate")
                mapped = self.release.link(value or "", resource=is_resource, current=self.key)
                if mapped is None:
                    require(not is_resource, "Öffentliche Ressource nicht exportierbar.")
                    continue
                if tag == "link" and values.get("rel") == "alternate" and not mapped.startswith(("http://", "https://")):
                    mapped = self.release.canonical(mapped)
                cleaned[attr] = mapped
                if tag == "a" and mapped.startswith("media/") and mapped.endswith(".pdf"):
                    cleaned["download"] = "download"
            elif attr == "srcset":
                candidates = []
                for item in (value or "").split(","):
                    segments = item.strip().split()
                    require(len(segments) == 1 or (len(segments) == 2 and re.fullmatch(r"(?:[1-9][0-9]*w|[1-9][0-9]*(?:\.[0-9]+)?x|0\.[0-9]*[1-9][0-9]*x)", segments[1])), "Ungültige responsive Bildliste.")
                    mapped = self.release.link(segments[0], resource=True, current=self.key)
                    require(mapped is not None, "Responsive Bildvariante nicht exportierbar.")
                    candidates.append(mapped + (" " + segments[1] if len(segments) == 2 else ""))
                cleaned[attr] = ", ".join(candidates)
            elif tag == "meta" and attr == "content" and values.get("property", values.get("name")) in {"og:url", "og:image", "twitter:image"}:
                prop = values.get("property", values.get("name"))
                if prop == "og:url":
                    cleaned[attr] = self.release.canonical(self.name)
                else:
                    image = self.release.link(value or "", resource=True, current=self.key)
                    if image is None:
                        return  # don't retain a media URL outside the checked release
                    cleaned[attr] = self.release.canonical(image)
            else:
                cleaned[attr] = value
        if tag == "link":
            require(cleaned.get("rel") in {"icon", "stylesheet", "alternate"}, "Nicht freigegebener Linktyp.")
            if "href" not in cleaned:
                return
        if tag == "a":
            actual = "a" if "href" in cleaned else "span"
            self.anchor_stack.append(actual)
            tag = actual
            if actual == "span":
                for attr in ("target", "rel", "download", "aria-current"):
                    cleaned.pop(attr, None)
            elif cleaned.get("target") == "_blank":
                cleaned["rel"] = "noopener noreferrer"
        self.result.append("<" + tag + "".join(" " + k + ("" if v is None else '="' + escape(v, quote=True) + '"') for k, v in cleaned.items()) + ">")

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in self.VOID and tag != "script" and not self.suppress:
            self.handle_endtag(tag)

    def handle_endtag(self, tag):
        if self.suppress:
            if self.suppress == "schema" and tag == "script":
                self.schema = json.loads(self.schema_text)
                require(isinstance(self.schema, dict), "Ungültige öffentliche Strukturdaten.")
                self.suppress = None
            elif self.suppress == "form" and tag == "form":
                self.form_depth -= 1
                if self.form_depth == 0: self.suppress = None
            elif self.suppress == "script" and tag == "script":
                self.suppress = None
            return
        require(tag in self.TAGS and tag not in self.VOID, "Ungültiges öffentliches HTML-Ende.")
        if self.in_datalist:
            require(tag in {"option", "datalist"}, "Ungültiger Abschluss einer statischen Auswahlliste.")
            if tag == "datalist": self.in_datalist = False
        if tag == "a":
            require(bool(self.anchor_stack), "Ungültiger Linkaufbau.")
            tag = self.anchor_stack.pop()
        if tag == "head":
            self.result.append('<link rel="canonical" href="' + escape(self.release.canonical(self.name), quote=True) + '">')
            if self.schema is not None:
                # Preserve the public schema.org record and replace resource and document identities.
                self.schema["url"] = self.release.canonical(self.name)
                if "image" in self.schema:
                    image = self.release.link(self.schema["image"], resource=True, current=self.key)
                    if image: self.schema["image"] = self.release.canonical(image)
                    else: self.schema.pop("image")
                encoded = json.dumps(self.schema, ensure_ascii=False, sort_keys=True, separators=(",", ":")).replace("<", "\\u003c").replace(">", "\\u003e").replace("&", "\\u0026")
                self.result.append('<script type="application/ld+json">' + encoded + '</script>')
        if tag == "body":
            self.result.append('<footer class="static-release-note"><p>Statische Lesefassung. <a href="suche.html">Suche und alle Inhalte</a>.</p>' +
                ('<p><a href="' + escape(self.release.backend, quote=True) + '">Zur aktuellen CMS-Website mit interaktiven Funktionen</a></p>' if self.release.backend else '<p>Interaktive Serverfunktionen stehen in dieser Ausgabe nicht zur Verfügung.</p>') + '</footer>')
        self.result.append("</" + tag + ">")

    def handle_data(self, data):
        if self.suppress == "schema":
            self.schema_text += data
        elif not self.suppress:
            self.result.append(data)

    def handle_entityref(self, name):
        self.handle_data("&" + name + ";")

    def handle_charref(self, name):
        self.handle_data("&#" + name + ";")

    def finish(self):
        self.close()
        require((self.seen_head or self.key.startswith("captions.php?")) and not self.suppress and not self.anchor_stack,
                "Unvollständiges öffentliches Dokument.")
        return "".join(self.result).encode("utf-8")


def export(instance, output, base, backend):
    instance = instance.resolve()
    require(not output.exists() and not output.is_symlink() and output.parent.is_dir(), "Ausgabeziel muss neu sein.")
    output = output.resolve()
    require(output != instance and instance not in output.parents and output not in instance.parents,
            "Ausgabe muss außerhalb der CMS-Installation liegen.")
    base, backend = base_url(base), base_url(backend) if backend else None
    require(base != backend, "Statische und aktive CMS-Basisadresse müssen sich unterscheiden.")
    source = Source(instance)
    with StableInput(instance) as stable, tempfile.TemporaryDirectory(prefix=".split-export-", dir=output.parent) as temp:
        staging = Path(temp) / "release"
        staging.mkdir()
        manifest = source.manifest()
        release = Release(source, manifest, staging, base, backend)
        done = set()
        # Media detail pages and caption text alternatives are added only when linked by a public renderer.
        while release.routes.keys() - done:
            key = min(release.routes.keys() - done)
            name = release.routes[key]
            require(name not in release.files, "Doppelte Ausgabeseite.")
            raw = source.render(key).decode("utf-8")
            document = StaticHTML(release, key, name)
            document.feed(raw)
            release.write(name, document.finish())
            done.add(key)
        stable.check()
        require(manifest == source.manifest(), "Öffentliche Fassungen oder Freigaben während des Exports geändert.")
        release.finish()
        stable.check()
        require(not output.exists() and not output.is_symlink(), "Ausgabeziel inzwischen belegt.")
        # Staging is a sibling on the same filesystem; no partially written release is exposed.
        activate(staging, output)
    print(f"Statisches Leserelease: {len(done)} Seiten, {len(release.files)} Dateien. Dynamische CMS-Links: {release.dynamic_links}.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--instance", type=Path, default=ROOT)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--public-base-url", required=True)
    parser.add_argument("--cms-base-url", help="optionale separate HTTPS-Basis für dynamische Funktionen")
    args = parser.parse_args()
    try:
        export(args.instance, args.output, args.public_base_url, args.cms_base_url)
    except (ValueError, RuntimeError, OSError, sqlite3.Error, subprocess.SubprocessError) as error:
        parser.exit(1, "Export abgebrochen: " + str(error) + "\n")


if __name__ == "__main__":
    main()
