#!/usr/bin/env python3
"""Exercise the actual neutral editorial review route with isolated stores."""
import json
from pathlib import Path
import re
import secrets
import shutil
import sys
import tempfile

from starter_behavior import (
    Browser, ROOT, check, cli, editor_snapshot, fixture_environment, get_csrf,
    serve, verify_unused_mariadb,
)

ROUTE = "admin-ai-proposal.php"
TITLE = "Synthetic proposal title"
MARKER = "Synthetic proposal body from reviewed source"
SOURCE = "Example source, archive reference fixture 987"
ORIGIN = "Synthetic local model"
SLUG = "synthetic-proposal"


def review_token(response):
    match = re.search(r'name="review_token" value="([a-f0-9]{64})"', response[1])
    check(match, "Missing private review token")
    return match.group(1)


def expect_hidden(guest):
    for path in ["index.php", "index.php?seite=" + SLUG,
                 "content-api-v1.php", "suche.php?q=synthetic"]:
        result = guest.request(path)
        expected = 404 if path == "index.php?seite=" + SLUG else 200
        check(result[0] == expected, f"Unexpected public fixture response at {path}: {result[0]}")
        check(all(value not in result[1] for value in [TITLE, MARKER, SOURCE, ORIGIN]),
              f"Private content exposed at {path}")
    check(guest.request("index.php?seite=" + SLUG)[0] == 404,
          "Unpublished proposal detail was publicly readable")


def exercise(backend):
    php = shutil.which("php")
    check(php, "CLI PHP required")
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="cms19-review-") as directory:
        base = Path(directory)
        site, sessions = base / "site", base / "sessions"
        site.mkdir(mode=0o700)
        sessions.mkdir(mode=0o700)
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        (site / "var").mkdir(mode=0o700)
        # Synthetic, process-local adapter and login simulator are written only
        # inside this disposable HTTP fixture, never deployed by the CMS.
        (site / "app/site-proposal-access.php").write_text("""<?php
function hybridCmsSiteProposalContext(StarterStorage $store): ?array {
    if (($_SESSION['fixture_role'] ?? '') !== 'editor') { return null; }
    return ['account'=>$_SESSION['fixture_account'],
        'credential_version'=>$_SESSION['fixture_version'], 'actor'=>'fixture-editor'];
}
function hybridCmsSiteProposalAudit(StarterStorage $store, int $id, string $slug, string $actor): void {
    if (($_SESSION['fixture_audit_failure'] ?? '') === '1') { throw new RuntimeException('fixture audit failure'); }
    file_put_contents(starterPrivateFile('fixture-proposal-audit.log'),
        json_encode(['id'=>$id,'slug'=>$slug,'actor'=>$actor], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
}
""", encoding="utf-8")
        (site / "public/fixture-delegation.php").write_text("""<?php
require __DIR__ . '/../app/starter.php';
session_name('STARTERCMS');
startSession();
$_SESSION['fixture_role'] = $_POST['role'] ?? '';
$_SESSION['fixture_account'] = $_POST['account'] ?? '';
$_SESSION['fixture_version'] = $_POST['version'] ?? '';
$_SESSION['fixture_audit_failure'] = $_POST['audit_failure'] ?? '';
echo 'Synthetic fixture only';
""", encoding="utf-8")
        if backend == "mariadb":
            verify_unused_mariadb(site, env, php)
        cli(site, env, php, ["bin/setup.php", "Synthetic editorial site",
                              "mysql" if backend == "mariadb" else backend])
        password = secrets.token_urlsafe(27)
        cli(site, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
        cli(site, env, php, ["-r", """
require 'app/ai-proposal-review.php';
$review = \\HybridCms\\ProposalReview\\stage([
    'title'=>'Example','slug'=>'example','type'=>'page','kind'=>'editorial',
    'origin'=>'Fixture','sources'=>'Source','proposal'=>'Text'
], 'valid-session', 100);
if (\\HybridCms\\ProposalReview\\currentReview($review,'valid-session',101) === null
    || \\HybridCms\\ProposalReview\\currentReview($review,'another-session',101) !== null
    || \\HybridCms\\ProposalReview\\currentReview($review,'valid-session',1000) !== null) {
    exit(1);
}
"""])
        original = editor_snapshot(site, env, php, 0)
        check(original == [], "Fresh fixture contains content")
        with serve(site, sessions, env, php, "proposal-review") as address:
            guest = Browser(address)
            check(guest.request(ROUTE)[0] == 403, "Guest can read editor route")
            check(guest.request(ROUTE, {"action":"review"})[0] == 403, "Guest may create review")
            editor = Browser(address)
            editor.sign_in(password)
            menu = editor.request("admin.php")
            check('href="admin-ai-proposal.php"' in menu[1], "Proposal route missing from administration menu")
            page = editor.request(ROUTE)
            check(page[0] == 200 and "noindex" in page[2].get("X-Robots-Tag", "")
                  and page[2].get("Cache-Control") == "no-store", "Missing private editor headers")
            csrf = get_csrf(page)
            form = {
                "action":"review", "csrf":csrf, "title":TITLE, "slug":SLUG,
                "type":"post", "excerpt":"Synthetic excerpt", "kind":"ai", "origin":ORIGIN,
                "sources":SOURCE, "proposal":MARKER + "\n<script>synthetic</script>",
                "status":"published", "id":"1", "withdraw":"1",
            }
            check(editor.request(ROUTE, dict(form, csrf="wrong"))[0] == 403, "Missing CSRF guard")
            check(editor.request(ROUTE, dict(form, sources=""))[0] == 422, "Missing sources accepted")
            check(editor.request(ROUTE, dict(form, slug="../wrong"))[0] == 422, "Invalid slug accepted")
            check(editor.request(ROUTE, form)[0] == 303, "Review stage failed")
            preview = editor.request(ROUTE)
            check(preview[0] == 200 and all(value in preview[1] for value in [TITLE, MARKER, SOURCE, ORIGIN]),
                  "Review missing actual proposed fields")
            check("&lt;script&gt;synthetic&lt;/script&gt;" in preview[1]
                  and "<script>synthetic</script>" not in preview[1], "Source text not escaped")
            check(editor_snapshot(site, env, php, 0) == original, "Review changed storage before acceptance")
            expect_hidden(guest)
            previous = review_token(preview)
            check(editor.request(ROUTE, form)[0] == 303, "Review replacement failed")
            preview = editor.request(ROUTE)
            token = review_token(preview)
            check(token != previous, "New review reuses old token")
            accept = {"action":"accept", "csrf":get_csrf(preview), "review_token":token, "confirm":"1"}
            outsider = Browser(address)
            outsider.request("fixture-delegation.php", {
                "role":"editor","account":"outsider","version":"fixture",
            })
            check(outsider.request(ROUTE, dict(accept, csrf=get_csrf(outsider.request(ROUTE))))[0] == 422,
                  "Active review token from another authenticated session was accepted")
            check(editor.request(ROUTE, dict(accept, review_token=previous))[0] == 422, "Stale review accepted")
            check(editor.request(ROUTE, dict(accept, confirm=""))[0] == 422, "Unconfirmed review accepted")
            check(editor.request(ROUTE, dict(accept, csrf="wrong"))[0] == 403, "Acceptance lacks CSRF")
            check(editor_snapshot(site, env, php, 0) == original, "Failed acceptance mutated storage")
            accepted = editor.request(ROUTE, dict(accept, status="published", proposal="Unreviewed replacement"))
            check(accepted[0] == 303, "Explicit acceptance failed")
            id_match = re.fullmatch(r"admin\.php\?bearbeiten=(\d+)", accepted[2].get("Location", ""))
            check(id_match, "Acceptance does not open native editor")
            content_id = int(id_match.group(1))
            content = editor_snapshot(site, env, php, content_id)
            check(content["status"] == "draft" and content["title"] == TITLE
                  and all(value in content["body"] for value in [MARKER, SOURCE, ORIGIN])
                  and "Unreviewed replacement" not in content["body"], "Accepted snapshot is incorrect")
            history = json.loads(cli(site, env, php, ["-r", """
require 'app/starter.php';
echo json_encode(starterStorage()->listVersions((int)$argv[1]), JSON_THROW_ON_ERROR);
""", str(content_id)]))
            check(len(history) == 1 and history[0]["updated_by"] == "admin"
                  and not bool(int(history[0]["published"])), "Native version history missing")
            expect_hidden(guest)
            check(editor.request(ROUTE, accept)[0] == 422, "Review token reusable after acceptance")
            check(editor.request(ROUTE, form)[0] == 303, "Duplicate review could not be staged")
            collision = editor.request(ROUTE)
            check(editor.request(ROUTE, dict(accept, review_token=review_token(collision)))[0] == 422,
                  "Duplicate address did not fail safely")
            check(editor_snapshot(site, env, php, content_id) == content, "Collision overwrote an existing draft")
            check(editor.request(ROUTE, {"action":"discard", "csrf":csrf})[0] == 303, "Discard failed")
            check('name="review_token"' not in editor.request(ROUTE)[1], "Discard retained review")
            check(len(editor_snapshot(site, env, php, 0)) == 1, "Duplicate draft created")
            expect_hidden(guest)

            # The trusted adapter may grant only edit access, not publication.
            # Its verified account and credential version independently bind reviews.
            delegated = Browser(address)
            def delegate(role="editor", account="account-a", version="version-a", audit_failure="0"):
                check(delegated.request("fixture-delegation.php", {
                    "role":role, "account":account, "version":version, "audit_failure":audit_failure,
                })[0] == 200, "Synthetic delegation unavailable")
            delegate(role="viewer")
            check(delegated.request(ROUTE)[0] == 403, "Read-only adapter session allowed in editor")
            delegate(account="")
            check(delegated.request(ROUTE)[0] == 403, "Incomplete adapter identity allowed in editor")
            delegate()
            delegated_form = dict(form, csrf=get_csrf(delegated.request(ROUTE)),
                                  slug="delegated-proposal", title="Delegated synthetic proposal")
            check(delegated.request(ROUTE, {
                "action":"accept", "csrf":delegated_form["csrf"], "review_token":token, "confirm":"1",
            })[0] == 422, "Review token from another session was accepted")
            check(delegated.request(ROUTE, delegated_form)[0] == 303, "Delegated review failed")
            delegated_preview = delegated.request(ROUTE)
            delegated_accept = {"action":"accept", "csrf":get_csrf(delegated_preview),
                                "review_token":review_token(delegated_preview), "confirm":"1"}
            delegate(version="version-b")
            check(delegated.request(ROUTE, delegated_accept)[0] == 422, "Credential rotation did not invalidate review")
            check(delegated.request(ROUTE, delegated_form)[0] == 303, "Restaging delegated review failed")
            delegated_accept["review_token"] = review_token(delegated.request(ROUTE))
            delegate(account="account-b", version="version-b")
            check(delegated.request(ROUTE, delegated_accept)[0] == 422, "Account change did not invalidate review")
            check(delegated.request(ROUTE, delegated_form)[0] == 303, "Delegated restaging failed")
            delegated_accept["review_token"] = review_token(delegated.request(ROUTE))
            accepted = delegated.request(ROUTE, dict(delegated_accept, status="published"))
            check(accepted[0] == 303, "Delegated explicit draft write failed")
            delegated_id = int(accepted[2].get("Location").split("=")[-1])
            row = editor_snapshot(site, env, php, delegated_id)
            check(row["status"] == "draft", "Delegation allowed autonomous publication")
            history = json.loads(cli(site, env, php, ["-r", """
require 'app/starter.php';
echo json_encode(starterStorage()->listVersions((int)$argv[1]), JSON_THROW_ON_ERROR);
""", str(delegated_id)]))
            check(len(history) == 1 and history[0]["updated_by"] == "fixture-editor",
                  "Delegated author missing from native history")
            audit = [json.loads(line) for line in (site / "var/fixture-proposal-audit.log").read_text().splitlines()]
            check(audit == [{"id":content_id, "slug":SLUG, "actor":"admin"},
                            {"id":delegated_id, "slug":"delegated-proposal", "actor":"fixture-editor"}],
                  "Adapter audit not bound to accepted ID, address and author")
            check(guest.request("index.php?seite=delegated-proposal")[0] == 404,
                  "Delegated private proposal exposed")
            # Site-specific audit errors leave the native draft accessible but
            # consume the review. The editor must never be told to save again.
            delegate(account="account-b", version="version-b", audit_failure="1")
            check(delegated.request(ROUTE, dict(delegated_form, slug="audit-failed-proposal"))[0] == 303,
                  "Audit failure fixture could not stage")
            delegated_accept["review_token"] = review_token(delegated.request(ROUTE))
            failed_audit = delegated.request(ROUTE, delegated_accept)
            check(failed_audit[0] == 503 and "private Entwurf wurde gespeichert" in failed_audit[1]
                  and "Gespeicherten Entwurf öffnen" in failed_audit[1], "Audit failure hides saved draft")
            check(delegated.request(ROUTE, delegated_accept)[0] == 422, "Audit failure allowed duplicate acceptance")
            check(len(editor_snapshot(site, env, php, 0)) == 3, "Unexpected number of saved working drafts")
            check(guest.request("index.php?seite=audit-failed-proposal")[0] == 404, "Audit failure exposed draft")
            delegate(role="viewer")
            check(delegated.request(ROUTE)[0] == 403, "Revoked editing permission retained route access")
    print(f"PASS CMS-19 review, confirmation, native history and visibility ({backend})")


if __name__ == "__main__":
    exercise(sys.argv[1] if len(sys.argv) > 1 else "json")
