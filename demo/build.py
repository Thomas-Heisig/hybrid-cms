#!/usr/bin/env python3
"""Build a read-only static demo from the real PHP starter, never from site data."""
import argparse
from html import escape, unescape
from html.parser import HTMLParser
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urljoin, urlsplit
from urllib.request import urlopen
from xml.etree import ElementTree as ET


ROOT = Path(__file__).resolve().parents[1]
CSS = ("assets/public.css", "assets/site-design-navigation.css", "assets/article-presentation.css")
RUNTIME = (
    "app/bootstrap.php", "app/theme-templates.php", "app/theme-zeitspuren.php", "app/theme-heimatatlas.php", "app/format.php", "app/article-presentation.php", "app/page-blocks.php", "app/opening-hours.php", "app/visibility.php", "app/editorial-workflow-schema.php", "app/content-model.php", "app/chronology.php", "app/subject.php", "app/research.php",
    "app/local-image-paths.php",
    "app/public-read-snapshot.php", "app/storage.php", "app/media-storage.php", "app/media.php", "app/library.php",
    "app/relations.php", "app/plugins.php", "app/design-presets.php", "app/design-expert.php",
    "app/views/design-expert-css.php", "app/starter.php", "app/preview.php", "app/contact-inbox.php", "app/article-feedback.php", "app/workshop.php",
    "app/versions.php", "app/classic-topics.php", "app/classic-pages.php", "app/classic-metadata.php", "app/diff.php", "app/redirects.php",
    "public/index.php", "public/preview.php", "public/structured.php", "public/topics.php",
    *(f"public/{css}" for css in CSS),
)
ARTICLES = {
    "erste-inhalte": ("erste-inhalte.html", "Eine Website, ein Inhaltsbestand"),
    "projekt-notiz": ("projekt-notiz.html", "Projekt: Lesbare Themenseiten"),
}
TOPICS = {
    "geschichte": ("thema-geschichte.html", "Geschichte"),
    "recherche": ("thema-recherche.html", "Recherche"),
}
STRUCTURED = {
    "beispielreferenz": ("referenz-beispiel.html", "Gemeinsame Beispielreferenz"),
    "beispielprojekt": ("katalog-projekt-beispiel.html", "Fiktives Werkstattprojekt"),
    "beispielkapitel": ("lesekapitel-beispiel.html", "Fiktives Lesekapitel"),
}
CATALOG = {
    "": "inhalte.html",
    "service": "inhalte-leistungen.html",
    "reference": "inhalte-referenzen.html",
    "project": "inhalte-projekte.html",
    "chapter": "inhalte-kapitel.html",
    "source": "inhalte-quellen.html",
}
ARTIFACT = {
    "index.html", "themen.html", ".nojekyll", "LICENSE.txt", *CSS,
    *(value[0] for value in ARTICLES.values()),
    *(value[0] for value in TOPICS.values()),
    *(value[0] for value in STRUCTURED.values()),
    *CATALOG.values(),
}
DEMO_SENTENCE = "Öffentliche Lese-Demo mit fiktiven Inhalten. Diese Version hat keine Redaktion und speichert keine Eingaben."
FORBIDDEN_FIXTURE = re.compile(r"(?:PRIVATE|DRAFT)_FIXTURE|interner-testentwurf|CMS03_WITHDRAWN_FIXTURE", re.I)


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


SITEMAP_NAMESPACE = "http://www.sitemaps.org/schemas/sitemap/0.9"
SEARCH_ARTIFACTS = {"robots.txt", "sitemap.xml"}


def validate_public_base(value):
    """Accept an explicit canonical HTTPS DNS host and optional path ending in a slash."""
    require(isinstance(value, str) and len(value) <= 512,
            "Die öffentliche Demo-Basis ist zu lang oder fehlt.")
    require(re.fullmatch(r"https://[a-z0-9.-]+/(?:[A-Za-z0-9_-]+/)*", value) is not None,
            "Öffentliche Demo-Basis muss HTTPS mit kanonischem Host und abschließendem / sein.")
    host = urlsplit(value).hostname
    labels = host.split(".")
    require(len(host) <= 253 and len(labels) >= 2 and labels[-1][0:1].isalpha()
            and all(re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", label)
                    for label in labels),
            "Ungültiger Host in der öffentlichen Demo-Basis.")
    return value


def canonical_url(base, name):
    return base if name == "index.html" else base + name


def add_demo_metadata(source, url):
    title = re.search(r"<title>([^<>]+)</title>", source)
    require(title is not None and source.count("</head>") == 1, "Titel oder Kopfbereich fehlt.")
    title_text = escape(unescape(title[1]), quote=True)
    public_url = escape(url, quote=True)
    og_type = "article" if url.rsplit("/", 1)[-1] in {v[0] for v in ARTICLES.values()} else "website"
    tags = (
        f'<link rel="canonical" href="{public_url}">\n'
        f'<meta property="og:url" content="{public_url}">\n'
        f'<meta property="og:title" content="{title_text}">\n'
        f'<meta property="og:type" content="{og_type}">\n'
    )
    return source.replace("</head>", tags + "</head>", 1)


def search_files(base, page_names):
    sitemap = ET.Element("urlset", xmlns=SITEMAP_NAMESPACE)
    for name in sorted(page_names):
        ET.SubElement(ET.SubElement(sitemap, "url"), "loc").text = canonical_url(base, name)
    return {
        "sitemap.xml": ET.tostring(sitemap, encoding="utf-8", xml_declaration=True) + b"\n",
        "robots.txt": f"User-agent: *\nDisallow:\nSitemap: {base}sitemap.xml\n".encode("utf-8"),
    }


def export_html(source):
    """Only convert known starter links; fail validation if markup introduces another route."""
    # The static demo has no backend: drop every admin entry point (header nav and footer).
    require(source.count('<a class="public-nav-admin" href="admin.php">Redaktion</a>') == 2,
            "Unerwarteter Redaktionslink in der Kopfzeile.")
    source = source.replace('<a class="public-nav-admin" href="admin.php">Redaktion</a>', "")
    require(source.count('<a href="admin.php">Redaktion</a>') == 1,
            "Unerwarteter Redaktionslink im Fußbereich.")
    source = source.replace('<a href="admin.php">Redaktion</a>', "")
    require(source.count('<a href="suche">Suche</a>') == 3,
            "Unerwartete Suchlinks in der öffentlichen Ansicht.")
    source = source.replace('<a href="suche">Suche</a>', "")
    # Topic-filtered catalogue pages are not part of the static demo.
    source = re.sub(r'<nav class="public-type-filter" aria-label="Inhalte nach Thema filtern">.*?</nav>',
                    '', source, flags=re.DOTALL)
    source = source.replace('href="index.php"', 'href="index.html"')
    source = source.replace('href="topics.php"', 'href="themen.html"')
    for kind, path in CATALOG.items():
        route = "structured.php" + ("?type=" + kind if kind else "")
        source = source.replace(f'href="{route}"', f'href="{path}"')

    def convert_article(match):
        slug = match[1]
        require(slug in ARTICLES, f"Unbekannter Seitenlink im Export: {slug}")
        return f'href="{ARTICLES[slug][0]}"'

    def convert_topic(match):
        slug = match[1]
        require(slug in TOPICS, f"Unbekannter Themenlink im Export: {slug}")
        return f'href="{TOPICS[slug][0]}"'

    def convert_structured(match):
        slug = match[1]
        require(slug in STRUCTURED, f"Unbekannter Inhaltslink im Export: {slug}")
        return f'href="{STRUCTURED[slug][0]}"'

    source = re.sub(r'href="index\.php\?seite=([a-z0-9-]+)"', convert_article, source)
    source = re.sub(r'href="topics\.php\?slug=([a-z0-9-]+)"', convert_topic, source)
    source = re.sub(r'href="structured\.php\?slug=([a-z0-9-]+)"', convert_structured, source)
    main = '<main id="inhalt" class="starter-main" tabindex="-1">'
    require(source.count(main) == 1, "Hauptbereich im PHP-Layout nicht eindeutig.")
    return source.replace(main, main + '\n<aside aria-label="Demo-Hinweis"><p>' + DEMO_SENTENCE + '</p></aside>', 1)


class DemoDocument(HTMLParser):
    TAGS = {
        "html", "head", "meta", "title", "link", "body", "a", "header", "main",
        "aside", "details", "summary", "dl", "dt", "dd", "time", "p", "h1", "h2", "h3", "ul", "ol", "li", "article", "section", "div", "br", "footer", "nav", "span", "strong",
    }
    ATTRIBUTES = {
        "lang", "charset", "name", "content", "property", "rel", "href", "class", "id",
        "tabindex", "aria-label", "aria-labelledby", "aria-current", "aria-hidden", "data-preview", "data-sticky",
        "data-sticky-header", "data-sticky-footer", "data-footer-mode", "data-site-design", "datetime",
    }

    def __init__(self):
        super().__init__()
        self.links = []
        self.ids = set()
        self.canonicals = []
        self.open_graph = {}

    def handle_starttag(self, tag, attrs):
        require(tag in self.TAGS, f"Nicht erlaubtes HTML-Element: {tag}")
        values = dict(attrs)
        canonical = tag == "link" and values.get("rel") == "canonical"
        if canonical:
            self.canonicals.append(values.get("href"))
        if "property" in values:
            prop = values["property"]
            require(tag == "meta" and prop in {"og:url", "og:title", "og:type"}
                    and prop not in self.open_graph, f"Unerwartete Open-Graph-Angabe: {prop}")
            self.open_graph[prop] = values.get("content")
        for key, value in attrs:
            require(key in self.ATTRIBUTES, f"Nicht erlaubtes HTML-Attribut: {key}")
            if key == "datetime":
                require(tag == "time" and isinstance(value, str) and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", value),
                        "Ungültiges Prüfdatum in der Demo.")
            if key == "data-footer-mode":
                require(tag in {"body", "footer"} and value in {"fixed", "static", "sticky"},
                        "Ungültiger Footer-Modus im Demo-Layout.")
            if key == "id":
                self.ids.add(value)
            if key == "href" and not canonical:
                require(value is not None, "Leerer Link in der Demo.")
                self.links.append(value)


def check_artifact(files, public_base=None):
    allowed = ARTIFACT | SEARCH_ARTIFACTS if public_base is not None else ARTIFACT
    require(set(files) == allowed, "Der dem Artefakt erlaubte Dateibestand stimmt nicht.")
    if public_base is not None:
        check_search_files(files, public_base)
    for name in CSS:
        css = files[name].decode("utf-8")
        require(not re.search(r"url\s*\(|@import\b|@font-face\b", css, re.I), "CSS bindet fremde Ressourcen ein.")
    for name in [x for x in files if x.endswith(".html")]:
        html = files[name].decode("utf-8")
        require(DEMO_SENTENCE in html, f"Demo-Hinweis fehlt in {name}.")
        require(not FORBIDDEN_FIXTURE.search(html), f"Ein Entwurf wurde ausgegeben: {name}")
        require(not re.search(r"\.php\b|/var/|password_hash|STARTERCMS", html, re.I), f"Backend-Hinweis in {name}.")
        doc = DemoDocument()
        doc.feed(html)
        doc.close()
        if public_base is not None:
            expected_url = canonical_url(public_base, name)
            require(doc.canonicals == [expected_url] and doc.open_graph.get("og:url") == expected_url
                    and bool(doc.open_graph.get("og:title"))
                    and doc.open_graph.get("og:type") in {"website", "article"},
                    f"Öffentliche Metadaten stimmen nicht: {name}")
        else:
            require(not (doc.canonicals or doc.open_graph), f"Unerwartete öffentliche Metadaten: {name}")
        for link in doc.links:
            target = urlsplit(link)
            require(not (target.scheme or target.netloc or target.query or target.path.startswith("/")), f"Nicht relativer Link: {link}")
            require(not set(target.path.split("/")) & {".", ".."}, f"Link verlässt Demo: {link}")
            if target.path:
                require(target.path in ARTIFACT, f"Defekte Referenz: {link}")
                for prefix in ("", "hybrid-cms/", "tests/nested/"):
                    base = f"https://pages.invalid/{prefix}{name}"
                    require(urlsplit(urljoin(base, link)).path == f"/{prefix}{target.path}", f"Relativer Link scheitert unter {prefix}.")
            else:
                require(target.fragment in doc.ids, f"Fehlendes Sprungziel: {link}")
        require(set(CSS) <= set(doc.links), f"Styles fehlen in {name}.")
        require("index.html" in doc.links, f"Startseite nicht erreichbar: {name}")
        require(CATALOG["chapter"] in doc.links, f"Bibliothek nicht erreichbar: {name}")
        if name == "index.html":
            require({page[0] for page in ARTICLES.values()} <= set(doc.links), "Auf der Startseite fehlen Beispielinhalte.")
            require("themen.html" in doc.links and STRUCTURED["beispielreferenz"][0] in doc.links,
                    "Strukturierte Inhalte fehlen auf der Startseite.")
        else:
            title = next((title for path, title in
                          (("themen.html", "Themen"), *ARTICLES.values(), *TOPICS.values(), *STRUCTURED.values(),
                           *((page, "Bibliothek" if kind == "chapter" else "Sammlungen")
                             for kind, page in CATALOG.items()))
                          if path == name), None)
            require(f"<h1>{title}</h1>" in html, f"Beispielartikel fehlt: {name}")
        if name == ARTICLES["erste-inhalte"][0]:
            require('<details class="cms-functional-block cms-functional-block--faq">' in html
                    and '<summary>Wo wird dieser Inhalt bearbeitet?</summary>' in html,
                    "Der freigegebene FAQ-Block fehlt in der statischen Demo.")
        if name == STRUCTURED["beispielkapitel"][0]:
            require('<details class="reading-navigation-mobile">' in html
                    and 'href="lesekapitel-beispiel.html" aria-current="page"' in html
                    and {'#kapiteltext', '#abschnitt-2', STRUCTURED["beispielprojekt"][0],
                         TOPICS["geschichte"][0]} <= set(doc.links)
                    and 'id="abschnitt-2"' in html,
                    "Die Kapitel-Navigation oder ihr Sprungziel fehlt im statischen Export.")


def check_search_files(files, base):
    sitemap = ET.fromstring(files["sitemap.xml"])
    loc = f"{{{SITEMAP_NAMESPACE}}}url/{{{SITEMAP_NAMESPACE}}}loc"
    urls = [element.text for element in sitemap.findall(loc)]
    expected = [canonical_url(base, name) for name in sorted(ARTIFACT) if name.endswith(".html")]
    require(sitemap.tag == f"{{{SITEMAP_NAMESPACE}}}urlset" and urls == expected,
            "Sitemap enthält nicht genau die freigegebenen Seiten.")
    require(not FORBIDDEN_FIXTURE.search(files["sitemap.xml"].decode("utf-8")),
            "Sitemap enthält einen Entwurf.")
    require(files["robots.txt"].decode("utf-8").splitlines()
            == ["User-agent: *", "Disallow:", f"Sitemap: {base}sitemap.xml"],
            "robots.txt verweist nicht auf die öffentliche Sitemap.")


def request(base, path):
    try:
        with urlopen(base + path, timeout=3) as response:
            require(response.geturl() == base + path, "Unerwartete Weiterleitung im Demo-Quellrendering.")
            require(response.headers.get_content_type() == "text/html", "Demo-Quelle ist kein HTML.")
            return response.status, response.read(1000001).decode("utf-8")
    except HTTPError as error:
        return error.code, error.read(1000001).decode("utf-8")


def render_demo(public_base=None):
    if public_base is not None:
        public_base = validate_public_base(public_base)
    # Keep application data and configuration strictly outside the published output.
    with tempfile.TemporaryDirectory(prefix="cms-demo-php-") as directory:
        site = Path(directory)
        (site / "var").mkdir(mode=0o700)
        (site / ".synthetic-demo").touch()
        for path in RUNTIME:
            source = ROOT / path
            require(source.is_file() and source.resolve() == source, f"Unsichere oder fehlende Quelldatei: {path}")
            target = site / path
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(source, target)
        env = dict(os.environ)
        for key in list(env):
            if key.startswith("CMS_DB_") or key in {"SITE_DB_PATH", "CMS_PUBLIC_BASE_URL", "CMS_PUBLIC_RELEASE_ID", "CMS_STICKY_HEADER", "CMS_STICKY_FOOTER", "CMS_DESIGN_PRESET"}:
                del env[key]
        env["CMS_STATIC_EXPORT"] = "1"
        subprocess.run(["php", str(ROOT / "demo/seed.php"), str(site)],
                       cwd=site, env=env, check=True, timeout=15)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        base = f"http://127.0.0.1:{port}"
        with subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", "public"],
                              cwd=site, env=env, stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL) as server:
            try:
                for _ in range(50):
                    try:
                        status, source = request(base, "/")
                        break
                    except URLError:
                        require(server.poll() is None, "Isolierter PHP-Server startet nicht.")
                        time.sleep(.05)
                else:
                    raise RuntimeError("Isolierter PHP-Server ist nicht erreichbar.")
                require(status == 200 and "<h1>Hybrid CMS · Demo</h1>" in source,
                        "Die PHP-Startseite liefert den Demo-Inhalt nicht aus.")
                files = {"index.html": export_html(source).encode("utf-8"), ".nojekyll": b""}
                for slug, (file, title) in ARTICLES.items():
                    status, source = request(base, "/index.php?seite=" + slug)
                    if slug == "erste-inhalte":
                        require("Synthetischer Wegweiser" in source and "opening-hours-archive" in source
                                and "TMP_CLOSURE_NOT_FOR_STATIC_DEMO" not in source
                                and "Jetzt geöffnet" not in source and "Jetzt geschlossen" not in source,
                                "Statischer Export friert den Live-Status der Öffnungszeiten ein.")
                    require(status == 200 and f"<h1>{title}</h1>" in source, "Ein veröffentlichter Artikel fehlt.")
                    files[file] = export_html(source).encode("utf-8")
                topic_content = {}
                for slug, (file, title) in TOPICS.items():
                    status, source = request(base, "/topics.php?slug=" + slug)
                    require(status == 200 and f"<h1>{title}</h1>" in source, "Ein veröffentlichtes Thema fehlt.")
                    topic_content[slug] = source
                    files[file] = export_html(source).encode("utf-8")
                for slug, (file, title) in STRUCTURED.items():
                    status, source = request(base, "/structured.php?slug=" + slug)
                    require(status == 200 and f"<h1>{title}</h1>" in source, "Ein veröffentlichter strukturierter Datensatz fehlt.")
                    files[file] = export_html(source).encode("utf-8")
                reference_link = 'href="structured.php?slug=beispielreferenz"'
                require(all(reference_link in topic_content[slug] for slug in TOPICS),
                        "Dieselbe Referenz ist nicht in beiden Themen auffindbar.")
                require("CMS03_WITHDRAWN_FIXTURE" not in "".join(topic_content.values()),
                        "Ein zurückgezogener Datensatz erscheint in einem Thema.")
                status, source = request(base, "/topics.php")
                require(status == 200, "Themenübersicht ist nicht erreichbar.")
                files["themen.html"] = export_html(source).encode("utf-8")
                for kind, file in CATALOG.items():
                    path = "/structured.php" + ("?type=" + kind if kind else "")
                    status, source = request(base, path)
                    heading = "Bibliothek" if kind == "chapter" else "Sammlungen"
                    require(status == 200 and f"<h1>{heading}</h1>" in source, f"Katalogseite fehlt: {file}")
                    files[file] = export_html(source).encode("utf-8")
                for path in ("/index.php?seite=interner-testentwurf", "/admin.php",
                             "/preview.php?id=3&version=1", "/var/content.json",
                             "/structured.php?slug=zurueckgezogene-quelle",
                             "/structured.php?slug=entwurf-beispielkapitel"):
                    status, source = request(base, path)
                    require(status == 404 and not FORBIDDEN_FIXTURE.search(source), "Entwurf oder Privatpfad ist sichtbar.")
            finally:
                server.terminate()
                server.wait(timeout=5)
        for css in CSS:
            files[css] = (site / "public" / css).read_bytes()
    license_path = ROOT / "LICENSE"
    require(license_path.is_file() and license_path.resolve() == license_path,
            "Die öffentliche MIT-Lizenz fehlt.")
    license_text = license_path.read_bytes()
    require(0 < len(license_text) < 16000, "Unerwartete Größe der Demo-Lizenz.")
    heading = license_text.decode("utf-8").splitlines()[0]
    require(heading in {"MIT License", "# MIT License"}, "Unerwarteter Lizenztext im Demo-Paket.")
    files["LICENSE.txt"] = license_text
    if public_base is not None:
        page_names = [name for name in files if name.endswith(".html")]
        for name in page_names:
            url = canonical_url(public_base, name)
            files[name] = add_demo_metadata(files[name].decode("utf-8"), url).encode("utf-8")
        files.update(search_files(public_base, page_names))
    check_artifact(files, public_base)
    return files


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, default=ROOT / "_site")
    parser.add_argument("--public-base-url", help="Kanonische HTTPS-Zieladresse für Sitemap und Open Graph.")
    args = parser.parse_args()
    output = args.output.resolve()
    require(not any(output == ROOT / name or ROOT / name in output.parents
                    for name in ("app", "bin", "public", "var", ".git")),
            "Demo nicht im Anwendungs- oder Datenverzeichnis ablegen.")
    require(not output.exists(), "Das Demo-Ziel muss neu sein; nichts wird überschrieben.")
    files = render_demo(args.public_base_url)
    output.mkdir()
    for name, data in files.items():
        dest = output / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        with dest.open("xb") as handle:
            handle.write(data)
    require({path.relative_to(output).as_posix() for path in output.rglob("*") if path.is_file()} == set(files),
            "Export enthält unerwartete Dateien.")
    print("Geprüft: öffentliche PHP-Ausgabe, Entwurf 404, kein Backend im Export, relative Seiten- und CSS-Links.")


if __name__ == "__main__":
    main()
