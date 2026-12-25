#!/usr/bin/env python3
"""Exercise the fixed, trusted, optional site preview authorizer via HTTP."""
import shutil
import sys
import tempfile
from pathlib import Path

from starter_behavior import Browser, ROOT, check, cli, editor_snapshot, fixture_environment, get_csrf, serve

MARKER = "SITE_PRIVATE_PREVIEW_FIXTURE"
TRANSIENT = "SITE_UNSAVED_PREVIEW_FIXTURE"

def exercise(backend):
    php = shutil.which("php")
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="preview-site-role-") as directory:
        root = Path(directory)
        site, sessions = root / "site", root / "sessions"
        site.mkdir()
        sessions.mkdir(mode=0o700)
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        (site / "var").mkdir(mode=0o700)
        password = "fixture-only-owner-password"
        cli(site, env, php, ["bin/setup.php", "Synthetic preview authorizer", backend])
        cli(site, env, php, ["bin/set-password.php"], f"{password}\n{password}\n")
        content_id = int(cli(site, env, php, ["-r", r'''
require "app/starter.php";
echo starterStorage()->save(0,1,["slug"=>"private-preview-fixture","title"=>"Private fixture",
    "excerpt"=>"","body"=>"SITE_PRIVATE_PREVIEW_FIXTURE","body_format"=>"plain","type"=>"page","status"=>"draft"]);
''']))
        before = editor_snapshot(site,env,php,content_id)
        route = f"preview.php?id={content_id}&version={before['version']}"
        adapter = site / "app" / "site" / "preview-auth.php"
        adapter.parent.mkdir(exist_ok=True)
        with serve(site,sessions,env,php,"site-preview") as origin:
            guest, actor, owner = Browser(origin), Browser(origin), Browser(origin)
            owner.sign_in(password)
            csrf = get_csrf(actor.request("admin.php"))
            form = {"preview":"inputs","csrf":csrf,"title":"Unsaved fixture","body":TRANSIENT,
                    "excerpt":"","body_format":"plain","slug":"private-preview-fixture"}
            check(guest.request(route)[0] == 404 and actor.request("preview.php",form)[0] == 404,
                  "Missing adapter must not authorize preview")
            check(MARKER in owner.request(route)[1], "Owner preview broken")
            # A symlink or non-boolean callback cannot grant access.
            external = root / "outside.php"
            external.write_text("<?php function hybridCmsSitePreviewAuthorized(){return true;}\n")
            adapter.symlink_to(external)
            check(actor.request(route)[0] == 404, "Symlinked authorizer accepted")
            adapter.unlink()
            adapter.write_text("<?php function hybridCmsSitePreviewAuthorized(){return 'true';}\n")
            check(actor.request(route)[0] == 404, "Non-boolean authorizer accepted")
            adapter.write_text(r"""<?php
function hybridCmsSitePreviewAuthorized(): bool
{
    startSession();
    $grant = $_SESSION["fixture_preview_grant"] ?? null;
    return is_array($grant) && ($grant["active"] ?? false) === true
        && is_string($grant["installation"] ?? null)
        && hash_equals(starterInstallationId(), $grant["installation"])
        && is_string($grant["owner_version"] ?? null)
        && hash_equals(starterStorage()->passwordVersion(), $grant["owner_version"]);
}
""")
            check(actor.request("preview.php",form | {"fixture_preview_grant":"true"})[0] == 404,
                  "Request data granted site preview")
            cookie = next(c.value for c in actor.cookies if c.name == "STARTERCMS")
            def grant(mode):
                cli(site,env,php,["-d",f"session.save_path={sessions}","-r",r'''
require "app/starter.php";
$_SERVER["HTTPS"]="on"; session_name("STARTERCMS"); session_id($argv[1]); startSession();
$installation=starterInstallationId();
$_SESSION["fixture_preview_grant"]=["active"=>$argv[2]!=="revoked",
  "installation"=>$argv[2]==="foreign"?str_repeat($installation===str_repeat("0",32)?"1":"0",32):$installation,
  "owner_version"=>starterStorage()->passwordVersion()];
session_write_close();
''',cookie,mode])
            grant("active")
            stored = actor.request(route)
            check(stored[0] == 200 and MARKER in stored[1] and 'data-preview="true"' in stored[1]
                  and "no-store" in stored[2].get("Cache-Control","")
                  and "noindex" in stored[2].get("X-Robots-Tag","")
                  and stored[2].get("Referrer-Policy") == "no-referrer", "Verified site preview lost privacy")
            check(actor.request("preview.php",form | {"csrf":"invalid"})[0] == 403,
                  "Site preview bypassed CSRF")
            unsaved = actor.request("preview.php",form)
            check(unsaved[0] == 200 and TRANSIENT in unsaved[1] and MARKER not in unsaved[1],
                  "Verified site authorizer cannot preview unsaved content")
            check(guest.request(route)[0] == 404 and guest.request("index.php?seite=private-preview-fixture")[0] == 404,
                  "Site authorization leaked to guest/public route")
            check(editor_snapshot(site,env,php,content_id) == before,"Preview changed persisted content")
            for mode in ("revoked","foreign"):
                grant(mode)
                check(actor.request(route)[0] == 404 and actor.request("preview.php",form)[0] == 404,
                      "Invalidated site grant still authorizes preview")
            adapter.unlink()
            grant("active")
            check(actor.request(route)[0] == 404,"Removed adapter still grants access")
    print(f"PASS fixed optional preview adapter, owner/default scope, stored and unsaved privacy, CSRF, revocation ({backend})")

if __name__ == "__main__":
    exercise(sys.argv[1] if len(sys.argv)>1 else "sqlite")
