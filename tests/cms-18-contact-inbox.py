#!/usr/bin/env python3
"""Exercise the neutral contact UI with synthetic messages and a disposable installation."""
import argparse
import json
from pathlib import Path
import secrets
import shutil
import tempfile
import time

from starter_behavior import Browser, ROOT, check, cli, fixture_environment, get_csrf, serve, verify_unused_mariadb

PUBLIC = "contact.php"
ADMIN = "admin-contact.php"
MARKER = "SyntheticContactOnly" + secrets.token_hex(8)
EMAIL = "contact-fixture@example.invalid"


def run(php, backend):
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="cms-contact-inbox-") as directory:
        base = Path(directory)
        site, sessions = base / "site", base / "sessions"
        site.mkdir(mode=0o700)
        sessions.mkdir(mode=0o700)
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        (site / "var").mkdir(mode=0o700)
        password = secrets.token_urlsafe(27)
        if backend == "mariadb":
            verify_unused_mariadb(site, env, php)
        cli(site, env, php, ["bin/setup.php", "Synthetic contact fixture", "mysql" if backend == "mariadb" else backend])
        cli(site, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
        cli(site, env, php, ["-r", r"""require 'app/starter.php';
$store = starterStorage();
$row = ['title'=>'Synthetischer Bezug','slug'=>'feedback-fixture','excerpt'=>'Synthetischer Auszug',
    'body'=>'Synthetischer Beitrag','type'=>'post','status'=>'draft'];
$id = $store->save(0, 1, $row);
$row['status']='published';
$store->save($id, 1, $row);
$row['title']='Privater Bezug';
$row['slug']='feedback-private';
$row['status']='draft';
$store->save(0, 1, $row);
foreach (['reference'=>'feedback-structured', 'topic'=>'feedback-topic'] as $type => $slug) {
    $store->saveStructuredItem(0, 0, ['type'=>$type,'status'=>'published','title'=>'Synthetischer Bezug',
        'slug'=>$slug,'summary'=>'Synthetischer Auszug','body'=>'Synthetischer Text'], []);
}
"""])
        inbox = site / "var/contact-inbox.json"
        with serve(site, sessions, env, php, "contact") as origin:
            guest = Browser(origin)
            disabled = guest.request(PUBLIC)
            check(disabled[0] == 404 and 'name="message"' not in disabled[1], "Form enabled by default")
            home = guest.request("index.php")
            check("contact.php" not in home[1] and home[2].get("Set-Cookie") is None, "Inactive contact nav or public session")
            check(guest.request(ADMIN)[0] == 403 and guest.request(ADMIN, {"action":"save-contact-settings","enabled":"1"})[0] == 403,
                  "Guest accessed private contact administration")
            admin = Browser(origin)
            login = admin.request("admin.php")
            signed = admin.request("admin.php", {"action":"login","password":password,"csrf":get_csrf(login)})
            check(signed[0] == 303, "Owner sign-in failed")
            overview = admin.request("admin.php")
            check("admin-contact.php" in overview[1] and "admin-link-audit.php" in overview[1], "Contact and link audit navigation missing")
            panel = admin.request(ADMIN)
            check(panel[0] == 200 and "Deaktiviert" in panel[1] and panel[2].get("Cache-Control") == "no-store",
                  f"Private settings missing or cacheable: {panel[0]}, cache={panel[2].get('Cache-Control')}, disabled={'Deaktiviert' in panel[1]}")
            bad_enable = admin.request(ADMIN, {"action":"save-contact-settings","enabled":"1","csrf":"bad"})
            check(bad_enable[0] == 403 and guest.request(PUBLIC)[0] == 404, "Invalid CSRF enabled form")
            enable = admin.request(ADMIN, {"action":"save-contact-settings","enabled":"1","csrf":get_csrf(panel)})
            check(enable[0] == 303 and guest.request(PUBLIC)[0] == 200, "Enable failed")
            home = guest.request("index.php")
            check("contact.php" in home[1] and home[2].get("Set-Cookie") is None, "Enabled navigation missing or creates session")
            form = guest.request(PUBLIC)
            csrf = get_csrf(form)
            check("STARTERCONTACT=" in str(form[2]) or any(c.name == "STARTERCONTACT" for c in guest.cookies),
                  "Contact session not separated")
            data = {"csrf":csrf, "name":"Contact fixture", "email":EMAIL, "message":MARKER + "<script>alert(1)</script>"}
            check(guest.request(PUBLIC, {**data, "csrf":"bad"})[0] == 403 and not inbox.exists(), "Invalid CSRF wrote message")
            check(guest.request(PUBLIC, {**data, "email":"invalid"})[0] == 422 and not inbox.exists(), "Invalid email stored")
            check(guest.request(PUBLIC, {**data, "message":"x"*3001})[0] == 422 and not inbox.exists(), "Long message stored")
            check(guest.request(PUBLIC, {**data, "website":"spambot"})[0] == 303 and not inbox.exists(), "Honeypot wrote message")
            sent = guest.request(PUBLIC, data)
            check(sent[0] == 303 and sent[2].get("Location") == "contact.php?gesendet=1", "Valid contact not redirected")
            receipt = guest.request("contact.php?gesendet=1")
            check("Danke." in receipt[1] and MARKER not in receipt[1], "Receipt disclosed payload")
            state = json.loads(inbox.read_text())
            check(len(state["messages"]) == 1 and set(state["messages"][0]) == {"id","received_at","name","email","message"},
                  "Unexpected message count or identifying metadata")
            entry_id = state["messages"][0]["id"]
            check(MARKER in state["messages"][0]["message"], "Message missing")
            panel = admin.request(ADMIN)
            check(MARKER in panel[1] and "&lt;script&gt;" in panel[1] and "<script>alert(1)</script>" not in panel[1],
                  "Message unavailable or unsafe HTML")
            # Article context is resolved server-side; anonymous feedback uses the same private inbox.
            contributor = Browser(origin)
            for route, kind, slug in [("index.php?seite=feedback-fixture", "classic", "feedback-fixture"),
                                      ("structured.php?slug=feedback-structured", "structured", "feedback-structured"),
                                      ("topics.php?slug=feedback-topic", "topic", "feedback-topic")]:
                detail = contributor.request(route)
                check(detail[0] == 200 and (
                    f"contact.php?typ={kind}&amp;artikel={slug}" in detail[1])
                    and detail[2].get("Set-Cookie") is None, "Article feedback link missing or created a session")
                context_form = contributor.request(f"contact.php?typ={kind}&artikel={slug}")
                check(context_form[0] == 200 and "Synthetischer Bezug" in context_form[1]
                      and "freiwillig" in context_form[1], "Article feedback context missing")
            form = contributor.request("contact.php?typ=classic&artikel=feedback-fixture")
            context = {"csrf":get_csrf(form), "context_kind":"classic", "context_slug":"feedback-fixture",
                       "reason":"correction", "message":MARKER + "-article", "title":"FORGED-TITLE",
                       "id":"99", "url":"https://example.invalid/"}
            check(contributor.request("contact.php?typ=classic&artikel=feedback-private")[0] == 404,
                  "Private article was disclosed through the contact form")
            check(contributor.request(PUBLIC, {**context, "csrf":"bad"})[0] == 403,
                  "Missing CSRF accepted for feedback")
            check(contributor.request(PUBLIC, {**context, "context_slug":"feedback-private"})[0] == 404,
                  "Feedback accepted for an unpublished record")
            check(contributor.request(PUBLIC, {**context, "context_kind":"structured"})[0] == 404,
                  "Feedback accepted for an incorrect content family")
            check(contributor.request(PUBLIC, {**context, "reason":"forged"})[0] == 422,
                  "Unknown feedback reason accepted")
            check(contributor.request(PUBLIC, {**context, "email":"invalid"})[0] == 422,
                  "Invalid optional email accepted")
            check(contributor.request(PUBLIC, context)[0] == 303, "Anonymous feedback was not stored")
            messages = json.loads(inbox.read_text())["messages"]
            check(len(messages) == 2, "Unexpected number of feedback messages")
            note = messages[1]
            check(note["name"] == "" and note["email"] == "" and note["article"]["kind"] == "classic"
                  and note["article"]["slug"] == "feedback-fixture" and note["article"]["title"] == "Synthetischer Bezug"
                  and note["article"]["reason"] == "correction" and note["article"]["id"] > 0
                  and "FORGED-TITLE" not in json.dumps(note), "Feedback source was forged or unnecessary personal data stored")
            page = admin.request(ADMIN)
            check("Anonymer Hinweis" in page[1] and "Fehlerhinweis" in page[1]
                  and "index.php?seite=feedback-fixture" in page[1], "Private feedback context not shown")
            for route in ["index.php?seite=feedback-fixture", "content-api-v1.php", "suche.php?q=SyntheticContactOnly"]:
                response = contributor.request(route)
                check(response[0] == 200 and MARKER + "-article" not in response[1], "Article feedback leaked at " + route)
            check(MARKER + "-article" not in cli(site, env, php, ["bin/export-backup.php"]),
                  "Article feedback leaked into backup")
            cli(site, env, php, ["-r", r"""require 'app/starter.php';
$store = starterStorage();
$page = $store->publicPage('feedback-fixture');
$row = $store->editorPage((int)$page['id']);
$store->save((int)$page['id'], (int)$row['version'], array_replace($row, ['status'=>'draft','withdraw'=>true]));
"""])
            page = admin.request(ADMIN)
            check("Inhalt nicht mehr an dieser Adresse veröffentlicht" in page[1]
                  and MARKER + "-article" in page[1], "Withdrawing content lost the private note")
            check(contributor.request("contact.php?typ=classic&artikel=feedback-fixture")[0] == 404,
                  "Withdrawn article still accepted feedback")
            check(admin.request(ADMIN, {"action":"delete-contact-message","message_id":note["id"],
                                        "confirm_delete":"1","csrf":get_csrf(page)})[0] == 303,
                  "Owner could not delete feedback")
            check(len(json.loads(inbox.read_text())["messages"]) == 1, "Feedback deletion altered general inbox")
            forbidden = guest.request(ADMIN)
            check(forbidden[0] == 403 and MARKER not in forbidden[1], "Guest received inbox contents")
            for route in ["index.php", "content-api-v1.php", "suche.php?q=SyntheticContactOnly", "structured.php", "chronologie.php"]:
                response = guest.request(route)
                check(response[0] == 200 and MARKER not in response[1] and EMAIL not in response[1], "Public leak at " + route)
            search = guest.request("suche.php?q=SyntheticContactOnly")
            check("Keine Treffer gefunden." in search[1], "Contact message was indexed as a search hit")
            backup = cli(site, env, php, ["bin/export-backup.php"])
            check(MARKER not in backup and EMAIL not in backup and "contact-inbox.json" not in backup, "Backup leaked contact data")
            for _ in range(4):
                check(guest.request(PUBLIC, data)[0] == 303, "Contact session budget rejected valid send")
            check(guest.request(PUBLIC, data)[0] == 429, "Per-session rate limit failed")
            panel = admin.request(ADMIN)
            deletion = {"action":"delete-contact-message","message_id":entry_id,"confirm_delete":"1","csrf":get_csrf(panel)}
            check(admin.request(ADMIN, {**deletion,"confirm_delete":"0"})[0] == 422, "Deletion without confirmation")
            check(admin.request(ADMIN, {**deletion,"csrf":"bad"})[0] == 403, "Deletion without valid CSRF")
            check(admin.request(ADMIN, deletion)[0] == 303, "Owner deletion failed")
            check(entry_id not in inbox.read_text() and len(json.loads(inbox.read_text())["messages"]) == 4,
                  "Deletion altered the wrong record")
            csrf = get_csrf(admin.request(ADMIN))
            check(admin.request(ADMIN, {"action":"save-contact-settings","enabled":"0","csrf":csrf})[0] == 303,
                  "Disable failed")
            check(guest.request(PUBLIC)[0] == 404 and len(json.loads(inbox.read_text())["messages"]) == 4
                  and MARKER in admin.request(ADMIN)[1], "Disabling form removed inbox or exposed public form")

        # A legacy, trusted adapter selects existing private filenames without migration, copying or overwriting.
        legacy = site / "var/legacy-contact-inbox.json"
        prior = json.loads(inbox.read_text())
        prior["enabled"] = True
        legacy.write_text(json.dumps(prior), encoding="utf-8")
        (site / "app/site-theme.php").write_text("""<?php
function hybridCmsSiteContactFileNames(): array { return [
'settings'=>'legacy-contact-settings.json','inbox'=>'legacy-contact-inbox.json','lock'=>'legacy-contact.lock']; }
""", encoding="utf-8")
        with serve(site, sessions, env, php, "contact-adapter") as origin:
            guest = Browser(origin)
            form = guest.request(PUBLIC)
            check(form[0] == 200, "Legacy enabled state was not retained")
            check(guest.request(PUBLIC, {"csrf":get_csrf(form),"name":"Legacy fixture","email":EMAIL,"message":"Legacy synthetic message"})[0] == 303,
                  "Legacy inbox not writable")
            check(len(json.loads(legacy.read_text())["messages"]) == 5 and len(json.loads(inbox.read_text())["messages"]) == 4,
                  "Legacy adapter lost or mixed messages")
            (site / "var/contact-rate.json").write_text(json.dumps({"schema":1,"recent":[int(time.time())]*60}), encoding="utf-8")
            fresh = Browser(origin)
            form = fresh.request(PUBLIC)
            check(fresh.request(PUBLIC, {"csrf":get_csrf(form),"name":"Fresh fixture","email":EMAIL,"message":"Rate fixture"})[0] == 429
                  and len(json.loads(legacy.read_text())["messages"]) == 5,
                  "Site-wide rate limit did not protect the inbox across sessions")
        print("CMS-18 passed:", backend)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--backend", choices=("json","sqlite","mariadb"), default="json")
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    run(args.php, args.backend)
