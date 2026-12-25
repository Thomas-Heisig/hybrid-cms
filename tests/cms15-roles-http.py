#!/usr/bin/env python3
"""Exercise the opt-in role realm and CMS-19-only delegated workspace."""
import copy
import fcntl
import hashlib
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

OWNER_ROUTE = "admin-roles.php"
LOGIN_ROUTE = "editor-access.php"
PROPOSAL_ROUTE = "admin-ai-proposal.php"
ROLE_FILE = "cms-editorial-access.json"


def setup(site, env, php, backend, password):
    site.mkdir(mode=0o700)
    for folder in ("app", "bin", "config", "public"):
        shutil.copytree(ROOT / folder, site / folder)
    (site / "var").mkdir(mode=0o700)
    if backend == "mariadb":
        verify_unused_mariadb(site, env, php)
    cli(site, env, php, ["bin/setup.php", "Synthetic role site",
                         "mysql" if backend == "mariadb" else backend])
    cli(site, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")


def owner_post(owner, action, **fields):
    response = owner.request(OWNER_ROUTE)
    check(response[0] == 200 and response[2].get("Cache-Control") == "no-store", "Owner role page missing")
    return owner.request(OWNER_ROUTE, {"csrf":get_csrf(response),"action":action,**fields})


def login(browser, username, password, expected=303):
    page = browser.request(LOGIN_ROUTE)
    check(page[0] == 200 and page[2].get("Cache-Control") == "no-store", "Delegated login unavailable")
    response = browser.request(LOGIN_ROUTE, {"action":"login","csrf":get_csrf(page),
                                            "username":username,"password":password})
    check(response[0] == expected, f"Unexpected delegated login result: {response[0]}")
    if expected == 303:
        check(response[2].get("Location") == LOGIN_ROUTE, "Delegated login redirected outside its workspace")
    return response


def role_state(site):
    return json.loads((site / "var" / ROLE_FILE).read_text())


def account_revision(site, name):
    account = next(x for x in role_state(site)["accounts"].values() if x["username"] == name)
    revision = hashlib.sha256(b"account-management\0" + account["version"].encode()).hexdigest()
    return {"account":account["id"], "revision":revision}


def stage(browser, slug, marker, delegated=True):
    response = browser.request(PROPOSAL_ROUTE)
    check(response[0] == 200 and (not delegated or "Redaktionsarbeitsplatz" in response[1]), "Restricted proposal page unavailable")
    data = {"action":"review","csrf":get_csrf(response),"title":"Synthetic " + slug,"slug":slug,
            "type":"post","kind":"editorial","origin":"Synthetic source","sources":"Fixture reference",
            "proposal":marker,"status":"published"}
    check(browser.request(PROPOSAL_ROUTE,data)[0] == 303, "Could not stage proposal")
    preview = browser.request(PROPOSAL_ROUTE)
    match = re.search(r'name="review_token" value="([a-f0-9]{64})"',preview[1])
    check(match and marker in preview[1], "Proposal preview missing")
    return {"action":"accept","csrf":get_csrf(preview),"review_token":match.group(1),"confirm":"1"}


def accept(browser, data):
    response = browser.request(PROPOSAL_ROUTE, data | {"status":"published","id":"1","proposal":"FORGED"})
    check(response[0] == 303, "Delegated draft acceptance failed")
    match = re.fullmatch(r"editor-access\.php\?entwurf=(\d+)",response[2].get("Location",""))
    check(match, "Delegated draft redirected to owner administration")
    return int(match.group(1))


def fixture_replace_version(site,env,php,content_id,version_id,snapshot):
    """Simulate a restored/reused native ID with different private bytes in a disposable store."""
    cli(site,env,php,["-r",r"""
require 'app/starter.php';
$id=(int)$argv[1]; $version=(int)$argv[2];
$raw=trim(stream_get_contents(STDIN));
$snapshot=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
$raw=json_encode($snapshot,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$config=starterReadJson(starterPrivateFile('storage.json'),4096);
if ($config['driver']==='json') {
    starterLocked('content.lock',LOCK_EX,static function()use($id,$version,$raw):void {
        $path=starterPrivateFile('content.json');
        $state=starterReadJson($path);
        foreach ($state['cms_versions'] as &$row) {
            if ((int)$row['id']===$version && (int)$row['content_id']===$id) {
                $row['snapshot']=$raw;
                starterAtomicJson($path,$state);
                return;
            }
        }
        throw new RuntimeException('fixture revision missing');
    });
} else {
    $pdo=$config['driver']==='sqlite' ? starterSqliteConnect() : starterMysqlConnect(starterMysqlTarget());
    $q=$pdo->prepare('UPDATE cms_content_versions SET snapshot=? WHERE id=? AND content_id=?');
    $q->execute([$raw,$version,$id]);
    if ($q->rowCount()!==1) { throw new RuntimeException('fixture revision missing'); }
}
""",str(content_id),str(version_id)],json.dumps(snapshot,ensure_ascii=False))


def exercise(backend):
    php = shutil.which("php")
    check(php,"CLI PHP required")
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="cms15-local-role-") as directory:
        base = Path(directory)
        site, sessions = base / "site", base / "sessions"
        sessions.mkdir(mode=0o700)
        owner_password = secrets.token_urlsafe(27)
        passwords = {name:secrets.token_urlsafe(27) for name in ("editor-one","editor-two","review-one")}
        setup(site,env,php,backend,owner_password)
        state_file = site / "var" / ROLE_FILE
        ordinary = int(cli(site,env,php,["-r",r"""
require 'app/starter.php';
echo starterStorage()->save(0,1,['title'=>'Ordinary draft','slug'=>'ordinary-hidden','excerpt'=>'',
    'body'=>'ORDINARY_PRIVATE_FIXTURE','type'=>'page','status'=>'draft','body_format'=>'plain']);
"""]))
        with serve(site,sessions,env,php,"roles") as origin:
            guest = Browser(origin)
            check(guest.request(OWNER_ROUTE)[0] == 403, "Guest sees account management")
            check(guest.request(OWNER_ROUTE,{"action":"enable","confirm":"1"})[0] == 403, "Guest enables roles")
            login(guest,"unknown",passwords["editor-one"],403)
            check(not state_file.exists(), "Unauthenticated request initialized role store")
            owner = Browser(origin)
            owner.sign_in(owner_password)
            check('href="admin-roles.php"' in owner.request("admin.php")[1],"Owner role navigation missing")
            check(owner_post(owner,"enable")[0] == 422, "Unconfirmed activation accepted")
            check(not state_file.exists(),"Unconfirmed activation wrote state")
            check(owner.request(OWNER_ROUTE,{"csrf":"invalid","action":"enable","confirm":"1"})[0] == 403,
                  "Activation lacks CSRF")
            check(owner_post(owner,"enable",confirm="1")[0] == 303,"Owner activation failed")
            check(state_file.stat().st_mode & 0o777 == 0o600,"Account state not privately permissioned")
            check(owner_post(owner,"create",username="admin",role="editor",password=passwords["editor-one"],
                             password_confirm=passwords["editor-one"])[0] == 422,"Reserved account allowed")
            for name, password in passwords.items():
                role = "reviewer" if name == "review-one" else "editor"
                check(owner_post(owner,"create",username=name,role=role,password=password,
                                 password_confirm=password)[0] == 303,"Account creation failed")
            check(owner_post(owner,"create",username="editor-one",role="editor",password=passwords["editor-one"],
                             password_confirm=passwords["editor-one"])[0] == 422,"Duplicate username allowed")
            stored = role_state(site)
            serialized = state_file.read_text()
            check(all(password not in serialized for password in passwords.values()),"Plain password stored")
            check(len(stored["accounts"]) == 3 and all("password_hash" in x for x in stored["accounts"].values()),
                  "Account hash missing")
            admin_html = owner.request(OWNER_ROUTE)[1]
            check(all(x["password_hash"] not in admin_html and x["version"] not in admin_html
                      for x in stored["accounts"].values()),"Raw credential material in management page")
            # Unknown-name verification has a separate bounded slot. Saturation
            # neither holds the account-state lock nor denies a valid account.
            slot_path = site / "var/cms-editorial-verify-unknown-1.lock"
            with slot_path.open("a+b") as slot:
                fcntl.flock(slot,fcntl.LOCK_EX | fcntl.LOCK_NB)
                before = role_state(site)["failed_count"]
                login(Browser(origin),"unknown",passwords["editor-two"],403)
                check(role_state(site)["failed_count"] == before,"Saturated verification slot changed counters")
                known_browser = Browser(origin)
                login(known_browser,"editor-two",passwords["editor-two"])
                check(known_browser.request(LOGIN_ROUTE,{"action":"logout","csrf":get_csrf(known_browser.request(LOGIN_ROUTE))})[0] == 303,
                      "Known login could not log out")
            slot_paths = [site / f"var/cms-editorial-verify-known-{index}.lock" for index in (1,2)]
            with slot_paths[0].open("a+b") as slot_one, slot_paths[1].open("a+b") as slot_two:
                fcntl.flock(slot_one,fcntl.LOCK_EX | fcntl.LOCK_NB)
                fcntl.flock(slot_two,fcntl.LOCK_EX | fcntl.LOCK_NB)
                before = role_state(site)["failed_count"]
                login(Browser(origin),"editor-two",passwords["editor-two"],403)
                check(role_state(site)["failed_count"] == before,"Saturated known verification changed counters")
            known_browser = Browser(origin)
            login(known_browser,"editor-two",passwords["editor-two"])
            check(known_browser.request(LOGIN_ROUTE,{"action":"logout","csrf":get_csrf(known_browser.request(LOGIN_ROUTE))})[0] == 303,
                  "Known login did not recover when slots free")
            # Five failed attempts lock one account; unknown names and invalid passwords use generic responses.
            bad = Browser(origin)
            for _ in range(5):
                login(bad,"editor-one","incorrect-fixture-password",403)
            login(bad,"editor-one",passwords["editor-one"],403)
            stale_revision = account_revision(site,"editor-one")
            check(owner_post(owner,"reset",**stale_revision,password=passwords["editor-one"],
                             password_confirm=passwords["editor-one"])[0] == 303,"Owner reset failed")
            check(owner_post(owner,"disable",**stale_revision)[0] == 422,"Stale account update accepted")

            owner_review = stage(owner,"owner-proposal","OWNER_PRIVATE_SENTINEL",delegated=False)
            owner_saved = owner.request(PROPOSAL_ROUTE,owner_review)
            owner_match = re.fullmatch(r"admin\.php\?bearbeiten=(\d+)",owner_saved[2].get("Location",""))
            check(owner_saved[0] == 303 and owner_match, "Owner proposal flow regressed")
            owner_id = int(owner_match.group(1))
            ordinary_row = editor_snapshot(site,env,php,ordinary)
            ordinary_preview = f"preview.php?id={ordinary}&version={ordinary_row['version']}"
            check(owner.request(ordinary_preview)[0] == 200, "Owner native preview regressed")
            editor = Browser(origin)
            login(editor,"editor-one",passwords["editor-one"])
            check(editor.request(OWNER_ROUTE)[0] == 403,"Editor sees owner account page")
            check('href="admin-roles.php"' not in editor.request(LOGIN_ROUTE)[1],"Owner menu leaked into delegated workspace")
            check(editor.request(OWNER_ROUTE,{"action":"create","csrf":get_csrf(editor.request(LOGIN_ROUTE))})[0] == 403,
                  "Editor changes accounts")
            editor_id = accept(editor,stage(editor,"editor-first","FIRST_PRIVATE_SENTINEL"))
            first = editor_snapshot(site,env,php,editor_id)
            check(first["status"] == "draft" and "FIRST_PRIVATE_SENTINEL" in first["body"]
                  and "FORGED" not in first["body"],"Native draft or immutable acceptance broken")
            check(editor.request(LOGIN_ROUTE + f"?entwurf={editor_id}")[0] == 200,"Owner's own receipt unavailable")
            check(editor.request(LOGIN_ROUTE + f"?entwurf={ordinary}")[0] == 404,"Ordinary draft leaked")
            check(editor.request(LOGIN_ROUTE + f"?entwurf={owner_id}")[0] == 404,"Owner proposal leaked to editor")
            # The neutral CMS-19-only realm is not a general preview permission.
            check(editor.request(ordinary_preview)[0] == 404, "Delegated editor gained ordinary native preview")
            check(editor.request(f"preview.php?id={editor_id}&version={first['version']}")[0] == 404,
                  "Delegated editor gained unrestricted native preview")
            check(editor.request("preview.php",{"preview":"inputs","csrf":get_csrf(editor.request(LOGIN_ROUTE)),
                  "title":"Forbidden","body":"UNAUTHORIZED_PREVIEW"} )[0] == 404,
                  "Delegated editor gained unsaved general preview")

            other = Browser(origin)
            login(other,"editor-two",passwords["editor-two"])
            other_id = accept(other,stage(other,"editor-second","SECOND_PRIVATE_SENTINEL"))
            check(other.request(LOGIN_ROUTE + f"?entwurf={editor_id}")[0] == 404,"Other account's draft leaked")
            check(editor.request(LOGIN_ROUTE + f"?entwurf={other_id}")[0] == 404,"Other account's draft leaked")

            reviewer = Browser(origin)
            login(reviewer,"review-one",passwords["review-one"])
            reviewer_page = reviewer.request(LOGIN_ROUTE)
            check(reviewer.request(ordinary_preview)[0] == 404, "Delegated reviewer gained ordinary native preview")
            check(reviewer.request(f"preview.php?id={editor_id}&version={first['version']}")[0] == 404,
                  "Delegated reviewer gained unrestricted native preview")
            check("editor-first" in reviewer_page[1] and "editor-second" in reviewer_page[1]
                  and "owner-proposal" in reviewer_page[1],
                  "Reviewer cannot see accepted proposals")
            check("FIRST_PRIVATE_SENTINEL" in reviewer.request(LOGIN_ROUTE + f"?entwurf={editor_id}")[1],
                  "Reviewer cannot inspect accepted first version")
            check(reviewer.request(LOGIN_ROUTE,{"action":"logout","csrf":"invalid"})[0] == 403,
                  "Logout lacks CSRF")
            check(reviewer.request(LOGIN_ROUTE,{"action":"logout","csrf":get_csrf(reviewer.request(LOGIN_ROUTE))})[0] == 303,
                  "Delegated logout failed")
            check(reviewer.request(LOGIN_ROUTE + f"?entwurf={editor_id}")[0] == 404,"Logged out session exposed draft")
            login(reviewer,"review-one",passwords["review-one"])
            reviewer_page = reviewer.request(LOGIN_ROUTE)
            check(reviewer.request(LOGIN_ROUTE + f"?entwurf={ordinary}")[0] == 404,
                  "Reviewer can read ordinary private records")
            check(reviewer.request(PROPOSAL_ROUTE)[0] == 403,"Reviewer gained draft creation")
            check(reviewer.request(PROPOSAL_ROUTE,{"action":"review","csrf":get_csrf(reviewer_page)})[0] == 403,
                  "Reviewer POST allowed")
            check(reviewer.request("admin.php",{"action":"save","csrf":get_csrf(reviewer_page),
                  "id":editor_id,"version":"1","title":"Forbidden","slug":"editor-first","excerpt":"",
                  "body":"FORGED","type":"post","status":"published","body_format":"plain"})[0] == 403,
                  "Reviewer gained native publishing")
            check(editor.request("admin.php",{"action":"save","csrf":get_csrf(editor.request(LOGIN_ROUTE)),
                  "id":editor_id,"version":"1","title":"Forbidden","slug":"editor-first","excerpt":"",
                  "body":"FORGED","type":"post","status":"published","body_format":"plain"})[0] == 403,
                  "Editor gained native publishing")
            check(editor_snapshot(site,env,php,editor_id) == first,"Rejected role action mutated native data")
            for slug,marker in (("editor-first","FIRST_PRIVATE_SENTINEL"),("editor-second","SECOND_PRIVATE_SENTINEL")):
                check(guest.request("index.php?seite=" + slug)[0] == 404,"Private detail exposed")
                check(marker not in guest.request("content-api-v1.php")[1],"Public API exposes draft")
                check(marker not in guest.request("index.php")[1],"Public listing exposes draft")

            events = role_state(site)["events"]
            draft_events = [e for e in events if e["action"] == "proposal_draft_saved"]
            check(len(draft_events) == 3 and {e["actor"] for e in draft_events} == {"admin","editor-one","editor-two"},
                  "Draft audit actor missing")
            check({e["draft_id"] for e in draft_events} == {editor_id,other_id,owner_id},"Audit references wrong drafts")
            check(all(re.fullmatch(r"[a-f0-9]{64}",e["fingerprint"]) for e in draft_events),
                  "Exact receipt fingerprint absent")
            event_text = json.dumps(events)
            check(all(value not in event_text for value in [*passwords.values(),"FIRST_PRIVATE_SENTINEL","Fixture reference"]),
                  "Credential or private content stored in audit")
            # Simulate a native backup/restore reusing the same content/version
            # IDs and actor with entirely different private snapshot bytes.
            other_event = next(e for e in draft_events if e["draft_id"] == other_id)
            original_version = json.loads(cli(site,env,php,["-r",r"""
require 'app/starter.php';
echo json_encode(starterStorage()->getVersion((int)$argv[1],(int)$argv[2]),JSON_THROW_ON_ERROR);
""",str(other_id),str(other_event["version_id"])]))["snapshot"]
            fixture_replace_version(site,env,php,other_id,other_event["version_id"],
                                    original_version | {"body":"REUSED_PRIVATE_SENTINEL"})
            for observer in (other,reviewer):
                response = observer.request(LOGIN_ROUTE + f"?entwurf={other_id}")
                check(response[0] == 404 and "REUSED_PRIVATE_SENTINEL" not in response[1],
                      "Receipt leaked unrelated restored content with the same IDs and actor")
                check("editor-second" not in observer.request(LOGIN_ROUTE)[1],"Mismatched receipt listed")
            fixture_replace_version(site,env,php,other_id,other_event["version_id"],
                                    original_version | {"slug":"different-restored-address"})
            check(reviewer.request(LOGIN_ROUTE + f"?entwurf={other_id}")[0] == 404,"Restored address mismatch not rejected")
            fixture_replace_version(site,env,php,other_id,other_event["version_id"],original_version)
            check("SECOND_PRIVATE_SENTINEL" in reviewer.request(LOGIN_ROUTE + f"?entwurf={other_id}")[1],
                  "Matching original receipt no longer available")
            exact_role_bytes = state_file.read_bytes()
            damaged = role_state(site)
            next(e for e in damaged["events"] if e["draft_id"] == other_id).pop("fingerprint")
            state_file.write_text(json.dumps(damaged),encoding="utf-8")
            failed = reviewer.request(LOGIN_ROUTE + f"?entwurf={other_id}")
            check(failed[0] == 503 and "SECOND_PRIVATE_SENTINEL" not in failed[1],
                  "Receipt without fingerprint did not fail closed")
            state_file.write_bytes(exact_role_bytes)
            check(reviewer.request(LOGIN_ROUTE + f"?entwurf={other_id}")[0] == 200,"Valid receipt state recovery failed")
            collision = stage(editor,"editor-first","COLLIDING_SENTINEL")
            check(editor.request(PROPOSAL_ROUTE,collision)[0] == 422,"Native duplicate address not rejected")
            check(role_state(site)["pending"] is None,"Validation rejection left an unnecessary pending receipt")
            # Model a process interruption between native write and the receipt: a
            # durable intent is written, the content commits, the process exits.
            # No automatic reconciliation or role read grant is permitted.
            interrupted = int(cli(site,env,php,["-r",r"""
require 'app/starter.php';
require 'app/editorial-access.php';
use HybridCms\EditorialAccess as Role;
$store = starterStorage();
starterLocked(Role\LOCK_FILE, LOCK_EX, static function () use ($store): void {
    $state = Role\state();
    $snapshot = ['title'=>'Interrupted proposal','slug'=>'interrupted-proposal','excerpt'=>'',
       'body'=>'INTERRUPTED_PRIVATE_SENTINEL','type'=>'page','status'=>'draft','body_format'=>'plain'];
    Role\prepareIntent($store,$state,$snapshot,['actor'=>'admin']);
    echo $store->save(0,1,$snapshot,'admin');
});
"""]))
            intent = role_state(site)["pending"]
            check(intent and intent["slug"] == "interrupted-proposal","Durable intent lost after interruption")
            check("INTERRUPTED_PRIVATE_SENTINEL" not in state_file.read_text(),"Pending intent contains private text")
            check(reviewer.request(LOGIN_ROUTE + f"?entwurf={interrupted}")[0] == 404,
                  "Unconfirmed receipt granted reviewer access")
            check(guest.request("index.php?seite=interrupted-proposal")[0] == 404,"Interrupted native draft exposed")
            blocked = stage(owner,"blocked-pending","BLOCKED_PENDING_SENTINEL",delegated=False)
            check(owner.request(PROPOSAL_ROUTE,blocked)[0] == 422,"Unresolved receipt did not block acceptance")
            check(owner_post(owner,"reconcile",pending=intent["id"],draft_id=interrupted)[0] == 422,
                  "Unconfirmed recovery accepted")
            check(owner_post(owner,"reconcile",pending=intent["id"],draft_id=ordinary,confirm="1")[0] == 422,
                  "Wrong preexisting draft linked to pending receipt")
            check(owner_post(owner,"reconcile",pending=intent["id"],draft_id=interrupted,confirm="1")[0] == 303,
                  "Exact first revision could not be explicitly reconciled")
            check(role_state(site)["pending"] is None,"Reconciled intent not cleared")
            check("INTERRUPTED_PRIVATE_SENTINEL" in reviewer.request(LOGIN_ROUTE + f"?entwurf={interrupted}")[1],
                  "Verified recovered receipt unavailable")
            check(editor.request(LOGIN_ROUTE + f"?entwurf={interrupted}")[0] == 404,
                  "Recovered owner receipt exposed to other editor")
            check(any(e["action"] == "proposal_draft_reconciled" and e["draft_id"] == interrupted
                      for e in role_state(site)["events"]),"Recovery not distinguished in audit")
            # A second interruption before any native save can be dismissed. It
            # cannot be turned into a fictitious receipt and does not create data.
            cli(site,env,php,["-r",r"""
require 'app/starter.php';
require 'app/editorial-access.php';
use HybridCms\EditorialAccess as Role;
$store = starterStorage();
starterLocked(Role\LOCK_FILE, LOCK_EX, static function () use ($store): void {
    $state = Role\state();
    $snapshot = ['title'=>'Never saved','slug'=>'never-saved','excerpt'=>'',
       'body'=>'Never saved','type'=>'page','status'=>'draft','body_format'=>'plain'];
    Role\prepareIntent($store,$state,$snapshot,['actor'=>'admin']);
});
"""])
            intent = role_state(site)["pending"]
            check(owner_post(owner,"dismiss",pending=intent["id"],confirm="1")[0] == 303,
                  "Uncertain intent could not be safely dismissed")
            check(role_state(site)["pending"] is None and any(e["action"] == "pending_dismissed"
                  for e in role_state(site)["events"]),"Dismissal not audited")
            check(guest.request("index.php?seite=never-saved")[0] == 404,"Dismissal created content")
            stale = stage(editor,"revoked-proposal","REVOKED_SENTINEL")
            check(owner_post(owner,"disable",**account_revision(site,"editor-one"))[0] == 303,"Revocation failed")
            check(editor.request(PROPOSAL_ROUTE,stale)[0] == 403,"Revoked review token accepted")
            check(editor.request(LOGIN_ROUTE + f"?entwurf={editor_id}")[0] == 404,"Revoked session leaked drafts")
            check(guest.request("index.php?seite=revoked-proposal")[0] == 404,"Revoked proposal exposed")
            login(editor,"editor-one",passwords["editor-one"],403)
            check(owner_post(owner,"role",**account_revision(site,"editor-two"),role="reviewer")[0] == 303,
                  "Role change failed")
            check(other.request(PROPOSAL_ROUTE)[0] == 403,"Role change failed to revoke editor session")
            login(other,"editor-two",passwords["editor-two"])
            check(other.request(PROPOSAL_ROUTE)[0] == 403,"Reviewer retains editor permission")

            # A second installation has an independent realm and a different
            # installation ID. Even a session cookie copied to a shared session
            # directory must not authenticate there.
            second = base / "second"
            second_env = fixture_environment("json")
            setup(second,second_env,php,"json",owner_password)
            with serve(second,sessions,second_env,php,"second-role-site") as second_origin:
                second_owner = Browser(second_origin)
                second_owner.sign_in(owner_password)
                check(owner_post(second_owner,"enable",confirm="1")[0] == 303,"Second activation failed")
                cross = Browser(second_origin)
                for cookie in other.cookies:
                    cross.cookies.set_cookie(copy.copy(cookie))
                cross_page = cross.request(LOGIN_ROUTE + f"?entwurf={editor_id}")
                check(cross_page[0] == 404 and "FIRST_PRIVATE_SENTINEL" not in cross_page[1],
                      "Cross-installation cookie exposed proposal")
                second_file = second / "var" / ROLE_FILE
                second_file.write_bytes(state_file.read_bytes())
                check(second_owner.request(OWNER_ROUTE)[0] == 503,"Foreign account state accepted")
                denied = Browser(second_origin)
                check(denied.request(LOGIN_ROUTE,{"action":"login","csrf":get_csrf(denied.request(LOGIN_ROUTE)),
                      "username":"editor-one","password":passwords["editor-one"]})[0] == 503,
                      "Foreign account state permitted login")
                before = second_file.read_bytes()
                (second / "app/site-proposal-access.php").write_text(
                    "<?php function hybridCmsSiteProposalContext(StarterStorage $store): ?array { return null; }",
                    encoding="utf-8")
                check(second_owner.request(OWNER_ROUTE)[0] == 403,"Existing site adapter not respected")
                check('href="admin-roles.php"' not in second_owner.request("admin.php")[1],
                      "Neutral owner navigation shown with existing site account adapter")
                check(second_file.read_bytes() == before,"Existing role state overwritten")
            # Installation-wide throttle also covers attempts at unknown names.
            stranger = Browser(origin)
            for _ in range(25):
                login(stranger,"unknown",passwords["editor-two"],403)
            check(role_state(site)["locked_until"] > 0,"Unknown-name attempts not throttled")
            login(Browser(origin),"review-one",passwords["review-one"])
            check(owner_post(owner,"reset-global-limit")[0] == 422,"Unconfirmed global limit reset allowed")
            check(owner_post(owner,"reset-global-limit",confirm="1")[0] == 303,"Owner global limit recovery failed")
            check(role_state(site)["locked_until"] == 0,"Global rate limit not cleared")
            # Validate inactivity and the audit reserve using only disposable fixture state.
            cli(site,env,php,["-r",r"""
require 'app/starter.php';
require 'app/editorial-access.php';
use HybridCms\EditorialAccess as Role;
$store = starterStorage();
$state = Role\state();
$account = Role\findAccount($state,'review-one');
$_SESSION[Role\SESSION_KEY] = [
    'account'=>$account['id'],'version'=>$account['version'],'installation'=>$state['installation'],
    'owner_version'=>$store->passwordVersion(),'last_activity'=>time()-Role\SESSION_TTL-1,
];
if (Role\checkedSession($store,$state,time()) !== null) { exit(1); }
while (count($state['events']) + Role\activeAccountCount($state) < Role\MAX_EVENTS) {
    $state['events'][] = $state['events'][0];
}
Role\saveState($state);
"""])
            check(owner_post(owner,"create",username="overflow",role="editor",password=passwords["editor-two"],
                             password_confirm=passwords["editor-two"])[0] == 503,"Audit reserve consumed by new account")
            # Full audit must still allow every active account to be revoked.
            check(owner_post(owner,"disable",**account_revision(site,"editor-two"))[0] == 303,
                  "Audit reserve prevented security revocation")
            check(owner_post(owner,"disable",**account_revision(site,"review-one"))[0] == 303,
                  "Audit reserve prevented final security revocation")
            check(all(not x["active"] for x in role_state(site)["accounts"].values()),
                  "Active account remained after reserve test")
    print(f"PASS staged roles, audit and isolation ({backend})")


if __name__ == "__main__":
    exercise(sys.argv[1] if len(sys.argv)>1 else "json")
