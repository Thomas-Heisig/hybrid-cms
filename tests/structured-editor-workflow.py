#!/usr/bin/env python3
"""Exercise the actual structured admin editor and public projections, on fixture data only."""

import argparse
import json
import re
import secrets
import shutil
import tempfile
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from local_image_fixture import seed_local_images
from starter_behavior import (
    Browser, ROOT, check, cli, fixture_environment, get_csrf, serve, verify_unused_mariadb,
)

HISTORY = re.compile(r'<li>\s*<strong>Fassung (\d+)</strong>.*?name="structured_history_id" value="(\d+)"', re.S)
REVISION = re.compile(r'name="structured_version" value="([1-9]\d*)"')
PUBLIC_A = "VISIBLE_STRUCTURED_A"
WORKING_B = "PRIVATE_STRUCTURED_B"
WORKING_C = "PRIVATE_STRUCTURED_C"
SLUG = "synthetic-structured-reference"


def stage(browser, item_id, title, *, slug=SLUG, kind="reference", summary="", text="",
          topic=None, project=None, image="", target="", chronology=None, related=None, research=None):
    page = f"admin.php?strukturiert={item_id}"
    document = browser.request(page)
    check(document[0] == 200 and 'name="structured_title"' in document[1], "Structured editor did not open")
    form = {"action":"save-structured", "csrf":get_csrf(document), "structured_id":item_id,
            "structured_version":revision(document) if item_id else 0,
            "structured_title":title, "structured_slug":slug, "structured_type":kind,
            "structured_summary":summary, "structured_body":text,
            "structured_image":image, "structured_target":target,
            # The legacy dropdown value must not publish the save-draft operation.
            "structured_status":"published"}
    if topic is not None:
        form["relations[belongsTo][]"] = topic
    if project is not None:
        form["relations[partOf][]"] = project
    if related is not None:
        form["relations[relatedTo][]"] = related
    if chronology is not None:
        form.update({f"chronology_{key}": value for key, value in chronology.items()})
    if research is not None:
        form.update({f"research_{key}": value for key, value in research.items()})
    response = browser.request(page, form)
    location = response[2].get("Location", "")
    check(response[0] == 303 and location.endswith("#cms03"), f"Draft stage failed (HTTP {response[0]})")
    return int(parse_qs(urlsplit(location).query)["strukturiert"][0])


def revision(document):
    match = REVISION.search(document[1])
    check(match, "Missing optimistic editor revision")
    return int(match.group(1))


def action_form(document, item_id, action, version_id=None):
    form = {"action":action,"csrf":get_csrf(document),"structured_id":item_id,
            "structured_version":revision(document)}
    if version_id is not None:
        form["structured_history_id"] = version_id
    return form


def post(browser, path, item_id, action, *, previous_document=None, version_id=None, status=303):
    document = previous_document if previous_document is not None else browser.request(path)
    response = browser.request(path, action_form(document, item_id, action, version_id))
    check(response[0] == status, f"{action}: got HTTP {response[0]}, expected {status}")
    return response


def verify_public(guest, item_id, expected=None, topic=None):
    html = guest.request("structured.php?slug=" + SLUG)
    api = guest.request(f"structured-content-v1.php?id={item_id}")
    a = guest.request("topics.php?slug=structured-topic-a")
    b = guest.request("topics.php?slug=structured-topic-b")
    check(a[0] == b[0] == 200, "Fixture topics did not remain public")
    if expected is None:
        check(html[0] == api[0] == 404, "Draft or withdrawn record remained publicly addressable")
        check(all(marker not in a[1] + b[1] for marker in (PUBLIC_A, WORKING_B, WORKING_C)),
              "A non-public record appeared in topics")
        return
    check(html[0] == 200 and expected in html[1], f"Public HTML release is missing (HTTP {html[0]})")
    check(api[0] == 200 and expected in api[1], f"Structured API release is missing (HTTP {api[0]})")
    check("application/ld+json" in html[1], "Public schema is missing the released revision")
    hidden = {PUBLIC_A, WORKING_B, WORKING_C} - {expected}
    check(all(marker not in html[1] + api[1] + a[1] + b[1] for marker in hidden),
          "An unreleased structured snapshot leaked")
    check((expected in a[1]) == (topic == "a") and (expected in b[1]) == (topic == "b"),
          "Public topic traversal followed unpublished working relationships")


def exercise_chronology(admin, guest):
    place = stage(admin, 0, "Fiktiver historischer Ort", slug="cms11-fixture-place", kind="reference",
                  chronology={"kind":"place", "event_date":"1880", "place":"Musterort"})
    post(admin, f"admin.php?strukturiert={place}", place, "publish-structured")
    archive = stage(admin, 0, "Fiktive Archivabschrift", slug="cms11-fixture-archive", kind="source",
                    chronology={"kind":"archive_copy","recorded_date":"1872-01-03",
                                "source":"Archivsignatur FIK-Archiv-44","transmission":"Abschrift ohne Original"})
    post(admin, f"admin.php?strukturiert={archive}", archive, "publish-structured")
    private = admin.editor()
    private_article = admin.request("admin.php", {
        **private, "title":"PRIVATE_CLASSIC_LINK_CMS11", "slug":"cms11-private-article",
        "excerpt":"Private summary", "body":"Private text", "type":"post", "body_format":"plain", "status":"draft",
    })
    check(private_article[0] == 303, "Could not create a private article target")
    public_article = admin.request("admin.php", {
        **admin.editor(), "title":"Fiktiver Beitrag", "slug":"cms11-public-article",
        "excerpt":"Public summary", "body":"Synthetic published text", "type":"post", "body_format":"plain", "status":"published",
    })
    check(public_article[0] == 303, "Could not create a public article target")

    slug = "cms11-fixture-legend"
    data = {"kind":"legend", "event_date":"1692", "recorded_date":"1880-02", "verified_date":"2026-03-04",
            "source":"FIK-Quelle-171", "source_url":"https://example.test/archiv",
            "transmission":"Überlieferung ohne gesicherte Datierung", "editorial":"Redaktion trennt Behauptung und Befund",
            "place":"Musterort", "article_slug":"cms11-public-article"}
    item = stage(admin, 0, "Fiktive Sage", slug=slug, text="Separater Text zum historischen Motiv.",
                 chronology=data, related=place)
    detail_path = f"structured.php?slug={slug}"
    edit = f"admin.php?strukturiert={item}"
    check(guest.request(detail_path)[0] == 404 and "Fiktive Sage" not in guest.request("chronologie.php")[1],
          "Draft chronology appeared on a public route")
    before = admin.request(edit)
    check('name="chronology_event_date" value="1692"' in before[1] and ":::cms11-chronology-v1" not in before[1],
          "Chronology fields were not restored to the editor separately from text")
    post(admin, edit, item, "publish-structured")
    event = stage(admin, 0, "Fiktives Ereignis", slug="cms11-fixture-event",
                  chronology={"kind":"event", "event_date":"1692", "recorded_date":"1880-02",
                              "source":"FIK-Quelle-Ereignis"})
    post(admin, f"admin.php?strukturiert={event}", event, "publish-structured")
    detail = guest.request(detail_path)
    for expected in ("Sage / mündliche Überlieferung", "Ereignisdatum", "1692", "Veröffentlicht oder erfasst am",
                     "1880-02", "Redaktionell geprüft am", "2026-03-04", "FIK-Quelle-171",
                     "https://example.test/archiv", "Überlieferung ohne gesicherte Datierung",
                     "Redaktion trennt Behauptung und Befund", "Separater Text zum historischen Motiv.",
                     'structured.php?slug=cms11-fixture-place', 'index.php?seite=cms11-public-article'):
        check(expected in detail[1], f"Public chronology detail missing: {expected}")
    check(detail[0] == 200 and ":::cms11-chronology-v1" not in detail[1], "Metadata block leaked as text")
    check('href="chronologie.php"' in guest.request("structured.php")[1], "Chronology has no public navigation")
    newer = guest.request("chronologie.php?sort=event_desc")
    older = guest.request("chronologie.php?sort=event_asc")
    for result, first, second in ((older, "Fiktives Ereignis", "Fiktiver historischer Ort"),
                                  (newer, "Fiktiver historischer Ort", "Fiktives Ereignis")):
        html = result[1]
        check(result[0] == 200 and 0 <= html.index(first) < html.index(second) < html.index("Fiktive Archivabschrift"),
              "Chronology event date sorting failed or undated data moved to the front")
    recorded = guest.request("chronologie.php?sort=recorded_asc")
    check(recorded[1].index("Fiktive Archivabschrift") < recorded[1].index("Fiktives Ereignis"),
          "Recording order was confused with event order")
    filtered = guest.request("chronologie.php?q=FIK-Quelle-Ereignis&kind=event")
    check(filtered[0] == 200 and "Fiktives Ereignis" in filtered[1] and "Fiktive Archivabschrift" not in filtered[1],
          "Public provenance search and kind filter disagree")
    check("Fiktive Sage" in guest.request("suche?q=FIK-Quelle-171")[1],
          "Global search does not index public chronology provenance")
    check(guest.request("chronologie.php?q%5B%5D=bad")[0] == 400, "Malformed filter did not fail cleanly")

    imprecise = (
        ("cms11-ca", "Ungefähres Ereignis", "um 1050"),
        ("cms11-range", "Zeitraum", "1618/1648"),
        ("cms11-since", "Offenes Ereignis", "ab 1927"),
    )
    for event_slug, title, event_date in imprecise:
        event_id = stage(admin, 0, title, slug=event_slug,
                         chronology={"kind":"event", "event_date":event_date, "subject":"archaeologie"})
        check(f'name="chronology_event_date" value="{event_date}"'
              in admin.request(f"admin.php?strukturiert={event_id}")[1], "Imprecise date did not round-trip")
        post(admin, f"admin.php?strukturiert={event_id}", event_id, "publish-structured")
        detail_date = guest.request(f"structured.php?slug={event_slug}")[1]
        check(event_date in detail_date and "Archäologie und Gräber" in detail_date,
              "Imprecise date or subject lost on detail")
    older = guest.request("chronologie.php?sort=event_asc")[1]
    check(older.index("Ungefähres Ereignis") < older.index("Zeitraum") < older.index("Fiktives Ereignis")
          < older.index("Offenes Ereignis"), "Imprecise dates were not sorted by their starting year")
    for _, _, event_date in imprecise:
        check(f'<time>{event_date}</time>' in older, "Imprecise date was presented as an exact machine date")

    working = admin.request(edit)
    form = {"action":"save-structured", "csrf":get_csrf(working), "structured_id":item,
            "structured_version":revision(working), "structured_title":"Fiktive Sage", "structured_slug":slug,
            "structured_type":"reference", "structured_summary":"", "structured_body":"Text"}
    for field in ({"chronology_event_date":"2026-02-29"}, {"chronology_event_date":"1949/1848"},
                  {"chronology_event_date":"um 0000"}, {"chronology_source_url":"javascript:alert(1)"}):
        invalid = admin.request(edit, {**form, "chronology_kind":"legend", **field})
        check(invalid[0] == 422 and revision(admin.request(edit)) == revision(working),
              "Invalid date or source URL created a revision")
    stage(admin, item, "Fiktive Sage", slug=slug, chronology={**data, "source":"PRIVATE_CMS11_SOURCE",
          "event_date":"1778", "article_slug":"cms11-private-article"})
    still_public = guest.request(detail_path)
    check("FIK-Quelle-171" in still_public[1] and "PRIVATE_CMS11_SOURCE" not in still_public[1]
          and "Fiktive Sage" not in guest.request("chronologie.php?q=PRIVATE_CMS11_SOURCE")[1],
          "An edited draft affected public chronology or search")
    post(admin, edit, item, "publish-structured")
    replaced = guest.request(detail_path)
    check("PRIVATE_CMS11_SOURCE" in replaced[1] and "1778" in replaced[1]
          and "cms11-private-article" not in replaced[1] and "PRIVATE_CLASSIC_LINK_CMS11" not in replaced[1],
          "Published chronology did not advance, or a private classic article link was exposed")
    history = HISTORY.findall(admin.request(edit)[1])
    original = next(int(identifier) for version, identifier in history if int(version) == 1)
    post(admin, edit, item, "restore-structured-version", version_id=original)
    check('name="chronology_event_date" value="1692"' in admin.request(edit)[1]
          and "1778" in guest.request(detail_path)[1], "Restoration changed public metadata before release")
    post(admin, edit, item, "withdraw-structured")
    check(guest.request(detail_path)[0] == 404 and "Fiktive Sage" not in guest.request("chronologie.php")[1],
          "Withdrawn chronology remained indexed")
    print("CMS-11 chronology: editor, dates, source labels, public sort/search, private targets and lifecycle passed")


def exercise_research(admin, guest):
    slug = "cms12-test-research"
    title = "Reines Testprojekt zur Messreihe"
    fields = {
        "indicator":"Auswertung einer fiktiven Reihe", "unit":"Testeinheiten",
        "observed":"125,50", "observed_on":"2026-03-04",
        "projection":"140", "projection_for":"2027-01-01",
        "method":"FIKTIVE_METHODE_12: Annahmen ausdrücklich beschrieben.",
        "source":"Versuchsprotokoll Nummer FIKTIV-0012",
        "source_url":"https://example.test/quelle",
        "doi":"10.12345/synthetisch-12", "orcid":"0000-0000-0000-0001", "osf":"abc12",
        "download_label":"Fiktive Auswertung (CSV)", "download_url":"https://example.test/auswertung.csv",
    }
    chronology = {"kind":"editorial", "event_date":"2026", "editorial":"Fiktive redaktionelle Einordnung"}
    narrative = "Fiktiver Begleittext zur Kennzahl."
    item = stage(admin, 0, title, slug=slug, kind="project", text=narrative, research=fields, chronology=chronology)
    public = f"structured.php?slug={slug}"
    editor = f"admin.php?strukturiert={item}"
    check(guest.request(public)[0] == 404 and title not in guest.request("suche?q=FIKTIVE_METHODE_12")[1],
          "Draft research appeared in public HTML or Q01 search")
    opened = admin.request(editor)[1]
    check('name="research_observed" value="125,50"' in opened and
          'name="research_projection_for" value="2027-01-01"' in opened and
          'name="chronology_event_date" value="2026"' in opened and ":::cms12-research-v1" not in opened,
          "Research and chronology did not roundtrip as separate editable fields")

    post(admin, editor, item, "publish-structured")
    status, html, _ = guest.request(public)
    check(status == 200 and '<dt>Ist-Wert</dt><dd>125,50 Testeinheiten' in html and
          '<dt>Modellprojektion</dt><dd>140 Testeinheiten' in html and
          '<time datetime="2026-03-04">' in html and '<time datetime="2027-01-01">' in html and
          "(berechnet, nicht gemessen)" in html, "Public view confused measured values with forecasts or lost dates")
    for marker in (narrative, "Fiktive redaktionelle Einordnung", "FIKTIVE_METHODE_12", "FIKTIV-0012",
                   'href="https://example.test/quelle"', 'href="https://example.test/auswertung.csv"',
                   'href="https://doi.org/10.12345/synthetisch-12"', 'href="https://orcid.org/0000-0000-0000-0001"',
                   'href="https://osf.io/abc12/"'):
        check(marker in html, f"Public project omitted separate research/chronology content: {marker}")
    check(":::cms12-research-v1" not in html and ":::cms11-chronology-v1" not in html and
          title in guest.request("suche?q=FIKTIVE_METHODE_12")[1] and
          title in guest.request("chronologie.php?q=FIKTIV-0012")[1],
          "Raw research metadata leaked or public search omitted released evidence")

    old = admin.request(editor)
    payload = {"action":"save-structured", "csrf":get_csrf(old), "structured_id":item,
               "structured_version":revision(old), "structured_title":title, "structured_slug":slug,
               "structured_type":"project", "structured_summary":"", "structured_body":narrative,
               **{f"research_{key}": value for key, value in fields.items()}}
    for invalid in ({"research_observed_on":"2026-02-29"}, {"research_observed":"1.234,00"},
                    {"research_method":""}, {"research_orcid":"0000-0000-0000-0002"},
                    {"research_doi":"10.12345/x/../y"}, {"research_source_url":"javascript:alert(1)"},
                    {"research_download_url":"https://user:password@example.test/private"}):
        rejected = admin.request(editor, {**payload, **invalid})
        check(rejected[0] == 422 and revision(admin.request(editor)) == revision(old),
              "Invalid measurement, method or external link produced a revision")

    stage(admin, item, title, slug=slug, kind="project", text=narrative, chronology=chronology,
          research={**fields, "observed":"135,50", "source":"DRAFT_HIDDEN_CMS12_VALUE"})
    still_public = guest.request(public)[1]
    check("125,50 Testeinheiten" in still_public and "135,50 Testeinheiten" not in still_public and
          "DRAFT_HIDDEN_CMS12_VALUE" not in still_public and
          title not in guest.request("suche?q=DRAFT_HIDDEN_CMS12_VALUE")[1], "Changes to private research escaped")
    post(admin, editor, item, "publish-structured")
    check("135,50 Testeinheiten" in guest.request(public)[1], "Explicit publish did not switch research values")
    history = HISTORY.findall(admin.request(editor)[1])
    first = next(int(identifier) for version, identifier in history if int(version) == 1)
    post(admin, editor, item, "restore-structured-version", version_id=first)
    check('name="research_observed" value="125,50"' in admin.request(editor)[1] and
          "135,50 Testeinheiten" in guest.request(public)[1], "Restoration overwrote the released research revision")
    post(admin, editor, item, "withdraw-structured")
    check(guest.request(public)[0] == 404 and title not in guest.request("suche?q=FIKTIVE_METHODE_12")[1],
          "Withdrawn research remains public or searchable")

    only_sources = stage(admin, 0, "Fiktives Quellenprojekt", slug="cms12-test-sources", kind="project",
                         research={"source":"Ein dokumentierter fiktiver Beleg", "osf":"abc12"})
    post(admin, f"admin.php?strukturiert={only_sources}", only_sources, "publish-structured")
    source_view = guest.request("structured.php?slug=cms12-test-sources")
    check(source_view[0] == 200 and 'href="https://osf.io/abc12/"' in source_view[1] and
          "Ein dokumentierter fiktiver Beleg" in source_view[1] and "<dt>Ist-Wert</dt>" not in source_view[1],
          "A documented research project cannot stand without invented numbers")
    print("CMS-12 research: separate values/dates, references, validation and visibility passed")


def exercise_pagination(root, env, php, admin, guest):
    topic_slug = "cursor-fixture-public-topic"
    topic = stage(admin, 0, "Fiktives Pagination-Thema", slug=topic_slug, kind="topic")
    post(admin, f"admin.php?strukturiert={topic}", topic, "publish-structured")
    # Publish in reverse ID order to prevent reliance on publication order.
    item_ids = [
        stage(admin, 0, f"Fiktiver Cursor-Beitrag {i}", slug=f"cursor-fixture-public-{i}", topic=topic)
        for i in range(4)
    ]
    for item in reversed(item_ids):
        post(admin, f"admin.php?strukturiert={item}", item, "publish-structured")
    private = stage(admin, 0, "PRIVATE_CURSOR_FIXTURE", slug="cursor-fixture-private", topic=topic)

    def verify_pages(query, expected, size):
        after = 0
        observed = []
        for _ in range(len(expected) + 1):
            status, body, _ = guest.request(f"structured-content-v1.php?{query}&limit={size}&after={after}")
            check(status == 200, f"Structured API page: HTTP {status}, {body[:200]!r}; query={query!r}, after={after}")
            check("PRIVATE_CURSOR_FIXTURE" not in body, "Pagination leaked a private draft")
            page = json.loads(body)
            ids = [int(item["id"]) for item in page["items"]]
            check(len(ids) <= size and ids == sorted(ids) and all(i > after for i in ids),
                  "The structured API exceeded its limit or did not advance in ID order")
            observed.extend(ids)
            cursor = page["next_after"]
            if cursor is None:
                break
            check(ids and len(ids) == size and cursor == str(ids[-1]), "Invalid cursor boundary")
            after = int(cursor)
        check(observed == expected, "Structured API pagination omitted or duplicated public records")

    # Independent reference list: ask the fixture's published storage projection,
    # never the possibly broken API page that is under test.
    reference_ids = json.loads(cli(root, env, php, ["-r", r"""
require 'app/storage.php';
$rows = starterStorage()->structuredItems(true, \HybridCms\Content\StructuredType::reference);
$ids = array_map(static fn($row) => $row->id, $rows);
sort($ids, SORT_NUMERIC);
echo json_encode($ids, JSON_THROW_ON_ERROR);
"""]))
    check(set(item_ids) <= set(reference_ids), "Published fixture records are missing in storage")
    invalid_status, invalid_body, _ = guest.request("structured-content-v1.php?type=does-not-exist")
    check(invalid_status == 400 and json.loads(invalid_body)["error"] == "invalid_query",
          f"Invalid type filter: HTTP {invalid_status}, {invalid_body[:200]!r}")
    verify_pages("type=reference", reference_ids, 2)
    verify_pages(f"topic={topic_slug}&type=reference", item_ids, 1)
    verify_pages(f"topic={topic_slug}", item_ids, 2)
    verify_pages(f"type=reference&topic={topic_slug}", item_ids, 3)
    # A missing topic must not fall through to an unfiltered collection.
    verify_pages("topic=cursor-fixture-unknown-topic", [], 1)
    status, _, _ = guest.request(f"structured-content-v1.php?id={private}")
    check(status == 404, "Private fixture is reachable by ID")
    post(admin, f"admin.php?strukturiert={item_ids[1]}", item_ids[1], "withdraw-structured")
    verify_pages(f"topic={topic_slug}", [item_ids[0], *item_ids[2:]], 1)
    print("Structured API: bounded pages, stable legacy IDs, topic filtering, drafts and withdrawal passed")


def suite(root, sessions, env, php, backend):
    driver = "mysql" if backend == "mariadb" else backend
    if backend == "mariadb":
        verify_unused_mariadb(root, env, php)
    cli(root, env, php, ["bin/setup.php", "Synthetic structured editor release", driver])
    password = secrets.token_urlsafe(27)
    cli(root, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
    env = env | {"CMS_STRUCTURED_API_ENABLED": "1"}
    with serve(root, sessions, env, php, "structured-editor") as host:
        admin, second_editor, guest = Browser(host), Browser(host), Browser(host)
        admin.sign_in(password)
        second_editor.sign_in(password)
        topic_a = stage(admin, 0, "Structured subject A", slug="structured-topic-a", kind="topic")
        topic_b = stage(admin, 0, "Structured subject B", slug="structured-topic-b", kind="topic")
        project = stage(admin, 0, "Shared project", slug="structured-project", kind="project")
        for item in (topic_a, topic_b, project):
            post(admin, f"admin.php?strukturiert={item}", item, "publish-structured")
        learning_body = (
            ":::cms10\n# Einführung\nKapiteltext\n:::lernbaustein\n"
            "Titel: Übung\nLernziel: Kapitelziel\nDauer: 10\nMikroaufgabe: Üben\n"
            "Quelle: https://example.org/\nWeiterlink: #abschnitt-1\n:::"
        )
        editor = admin.request("admin.php?strukturiert=0")
        check('data-learning-builder' in editor[1] and 'data-insert-learning' in editor[1],
              "Learning-unit editor is missing")
        chapter = stage(admin, 0, "Lernkapitel", slug="structured-learning", kind="chapter",
                        text=learning_body, topic=topic_a)
        chapter_path = f"admin.php?strukturiert={chapter}"
        check(guest.request("structured.php?slug=structured-learning")[0] == 404,
              "A draft learning chapter is public")
        post(admin, chapter_path, chapter, "publish-structured")
        public_chapter = guest.request("structured.php?slug=structured-learning")
        check(public_chapter[0] == 200 and "Kapitelziel" in public_chapter[1]
              and 'href="#abschnitt-1"' in public_chapter[1] and 'id="abschnitt-1"' in public_chapter[1],
              "Published learning chapter or its single-heading contents is missing")
        found = guest.request("suche?q=Kapitelziel&topic=structured-topic-a")
        check(found[0] == 200 and "Lernkapitel" in found[1], "Published learning chapter is not searchable")
        post(admin, chapter_path, chapter, "withdraw-structured")
        check(guest.request("structured.php?slug=structured-learning")[0] == 404
              and "Lernkapitel" not in guest.request("suche?q=Kapitelziel&topic=structured-topic-a")[1],
              "Withdrawn learning chapter is still public")
        filtered = admin.request("admin.php?bereich=struktur&struktur_suche=projekt")
        check(filtered[0] == 200 and "Datensätze (1 von 4)" in filtered[1] and "Shared project" in filtered[1],
              "Editor search does not use localized type labels")
        item_id = stage(admin, 0, PUBLIC_A, summary="First released summary", text="First released body", topic=topic_a,
                        image="assets/images/editor-public.jpg", target="structured-project")
        path = f"admin.php?strukturiert={item_id}"
        verify_public(guest, item_id)
        csrf_denied = admin.request(path, {"action":"publish-structured", "structured_id":item_id,
                                          "structured_version":revision(admin.request(path))})
        check(csrf_denied[0] == 403, "Publish action bypassed CSRF")
        anonymous = guest.request("admin.php")
        no_login = guest.request(path, {"action":"publish-structured", "csrf":get_csrf(anonymous),
                                        "structured_id":item_id, "structured_version":revision(admin.request(path))})
        check(no_login[0] == 403, "Anonymous visitor could publish a stored draft")
        verify_public(guest, item_id)
        post(admin, path, item_id, "publish-structured")
        verify_public(guest, item_id, PUBLIC_A, "a")
        catalog = guest.request("structured.php?type=reference&topic=structured-topic-a")
        check('src="assets/images/editor-public.jpg"' in catalog[1]
              and 'href="structured.php?slug=structured-project"' in catalog[1],
              "The editor did not publish the image and internal target.")

        stage(admin, item_id, WORKING_B, summary="Another working summary", text="Another working body",
              topic=topic_b, project=project, image="assets/images/editor-draft.jpg",
              target="https://example.test/editor-draft")
        after_b = admin.request(path)
        versions = {int(number): int(identifier) for number, identifier in HISTORY.findall(after_b[1])}
        b_version = versions[revision(after_b)]
        old_editor_state = second_editor.request(path)
        check('name="relations[belongsTo][]" value="' + str(topic_b) + '" checked' in after_b[1]
              and 'name="relations[partOf][]" value="' + str(project) + '" checked' in after_b[1]
              and "öffentliche Fassung" in after_b[1], "Working fields/relationships are not editable")
        verify_public(guest, item_id, PUBLIC_A, "a")
        catalog = guest.request("structured.php?type=reference")
        check("editor-public.jpg" in catalog[1] and "editor-draft.jpg" not in catalog[1]
              and "example.test/editor-draft" not in catalog[1],
              "Draft card fields leaked before publication.")

        stage(admin, item_id, WORKING_C, summary="The newest working summary", text="The newest working body", topic=topic_a)
        after_c = admin.request(path)
        post(second_editor, path, item_id, "publish-structured", previous_document=old_editor_state, status=409)
        stale = post(second_editor, path, item_id, "restore-structured-version", previous_document=old_editor_state,
                     version_id=b_version, status=409)
        check("Aktuellen Arbeitsentwurf öffnen" in stale[1] and revision(admin.request(path)) == revision(after_c),
              "Stale editor confusingly refreshed or replaced newer work")
        verify_public(guest, item_id, PUBLIC_A, "a")

        versions = {int(number): int(identifier) for number, identifier in HISTORY.findall(after_c[1])}
        c_version = versions[revision(after_c)]
        compared = admin.request(f"{path}&struktur_fassung_a={b_version}&struktur_fassung_b={c_version}")
        check(compared[0] == 200 and "Vergleich der gewählten Fassungen" in compared[1]
              and "Another working summary" in compared[1] and "The newest working summary" in compared[1]
              and "Beziehungen" in compared[1] and f"Teil von Projekt oder Kapitel: #{project}" in compared[1],
              "Stored summaries and relationship changes are missing from comparison")

        foreign = admin.request(f"admin.php?strukturiert={project}")
        unrelated_version = int(HISTORY.findall(foreign[1])[0][1])
        post(admin, path, item_id, "restore-structured-version", version_id=unrelated_version, status=422)
        post(admin, path, item_id, "restore-structured-version", version_id=b_version)
        restored = admin.request(path)
        check(revision(restored) == revision(after_c) + 1 and WORKING_B in restored[1]
              and 'value="assets/images/editor-draft.jpg"' in restored[1]
              and 'value="https://example.test/editor-draft"' in restored[1]
              and 'name="relations[belongsTo][]" value="' + str(topic_b) + '" checked' in restored[1]
              and 'name="relations[partOf][]" value="' + str(project) + '" checked' in restored[1],
              "Restore is not a new working revision with the old relations")
        verify_public(guest, item_id, PUBLIC_A, "a")
        post(admin, path, item_id, "publish-structured")
        verify_public(guest, item_id, WORKING_B, "b")
        catalog = guest.request("structured.php?type=reference&topic=structured-topic-b")
        check('src="assets/images/editor-draft.jpg"' in catalog[1]
              and 'href="https://example.test/editor-draft" rel="noopener"' in catalog[1],
              "Restored card fields were not published.")
        post(admin, path, item_id, "withdraw-structured")
        verify_public(guest, item_id)
        final = admin.request(path)
        check("Zurückgezogen" in final[1] and len(HISTORY.findall(final[1])) >= 7,
              "Withdrawal lost immutable history or the current editor state")
        status, listing, _ = admin.request("admin.php?bereich=struktur&struktur_typ=reference&struktur_status=withdrawn")
        check(status == 200 and WORKING_B in listing and "Shared project" not in listing
              and 'href="admin.php?bereich=inhalte"' in listing, "Structured type/status filter or classic link failed")
        status, empty, _ = admin.request("admin.php?bereich=struktur&struktur_typ=project&struktur_status=withdrawn")
        check(status == 200 and "Keine Datensätze passen" in empty, "Empty structured filter lost feedback")
        check(admin.request("admin.php?bereich=struktur&struktur_typ%5B%5D=invalid")[0] == 200,
              "Malformed structured filter broke the editor")
        exercise_chronology(admin, guest)
        exercise_research(admin, guest)
        exercise_pagination(root, env, php, admin, guest)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backend", choices=("json","sqlite","mariadb"), required=True)
    args = parser.parse_args()
    interpreter = shutil.which("php")
    check(interpreter, "PHP is required")
    with tempfile.TemporaryDirectory(prefix="hybrid-structured-editor-") as directory:
        parent = Path(directory)
        root = parent / "site"
        sessions = parent / "sessions"
        sessions.mkdir()
        root.mkdir()
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        seed_local_images(root, "editor-public.jpg", "editor-draft.jpg")
        (root / "var").mkdir()
        suite(root, sessions, fixture_environment(args.backend), interpreter, args.backend)
    print(f"{args.backend}: structured editor working/public separation, history, relationships and conflict handling passed")
