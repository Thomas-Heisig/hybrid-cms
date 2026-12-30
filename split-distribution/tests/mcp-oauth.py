#!/usr/bin/env python3
"""Real HTTP OAuth test using an isolated, external grant database and synthetic CMS accounts."""
import base64
import hashlib
import json
import os
import pathlib
import re
import socket
import sqlite3
from contextlib import closing
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

PROJECT = pathlib.Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP_BINARY", "php")
REDIRECT = "https://chatgpt.com/connector_platform_oauth_redirect"


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def php(args, env):
    return subprocess.run([PHP, *args], env=env, check=True, capture_output=True, text=True).stdout.strip()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


with tempfile.TemporaryDirectory(prefix="cms-oauth-") as work:
    private = pathlib.Path(work)
    root = private / "instance"
    config = root / "content-data" / "site-config"
    config.mkdir(parents=True)
    (root / "private" / "state").mkdir(parents=True)
    (config / "site.json").write_text(json.dumps({
        "schema_version": 1, "site_id": "oauth-test", "site_key": "oauth-test",
        "site_name": "OAuth Test", "language": "de", "public_base_url": "https://oauth-fixture.example/"
    }), encoding="utf-8")
    grant_dir = private / "oauth"
    grant_dir.mkdir(mode=0o700)
    oauth_db = grant_dir / ".env.cms-mcp-oauth.sqlite"
    sessions = private / "sessions"
    sessions.mkdir(mode=0o700)
    env = dict(os.environ, CMS_INSTANCE_ROOT=str(root), CMS_BOOTSTRAP_PASSWORD="Isolated-Admin-Password-Only-Test")
    bins = PROJECT / "core" / "bin"
    php([str(bins / "initialize-split-databases.php"), str(root)], env)
    php([str(bins / "initialize-site.php")], env)
    php([str(bins / "bootstrap-admin.php"), "oauth-admin", "Admin"], env)
    cms = root / "private" / "state" / "cms.sqlite"
    with closing(sqlite3.connect(cms)) as db, db:
        admin = db.execute("SELECT user_id FROM cms_users WHERE login_name='oauth-admin'").fetchone()[0]
    runtime = PROJECT / "core" / "app" / "split-runtime.php"
    editor = php(["-r", "require $argv[1]; echo splitCreateUser('oauth-editor','Editor','',"
                  "'Isolated-Editor-Password-Only-Test','editor',$argv[2]);", str(runtime), admin], env)
    for uid, name in [(admin, "oauth-fixture-admin"), (editor, "oauth-fixture-editor")]:
        php(["-d", f"session.save_path={sessions}", "-d", "session.use_strict_mode=0", "-r", "require $argv[1]; session_id($argv[2]); session_start(); "
             "$q=splitCmsDatabase()->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?'); "
             "$q->execute([$argv[3]]); $_SESSION=['split_admin_user_id'=>$argv[3], "
             "'split_password_version'=>hash('sha256',$q->fetchColumn()),'split_last_activity'=>time(),"
             "'csrf'=>str_repeat('b',64)];session_write_close();", str(runtime), name, uid], env)
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    issuer = f"http://127.0.0.1:{port}"
    resource = issuer + "/mcp.php"
    # Browser-only private configuration preparation, separate from consent and grants.
    local_env = dict(env, CMS_MCP_OAUTH_TEST_LOOPBACK="1")
    setup_server = subprocess.Popen([PHP, "-d", f"session.save_path={sessions}", "-S", f"127.0.0.1:{port}",
        "-t", str(PROJECT / "public"), str(PROJECT / "tests" / "mcp-oauth-router.php")],
        env=local_env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    setup_opener = urllib.request.build_opener(NoRedirect())
    try:
        def setup_http(path, fields=None, session=None, extra=None):
            h = dict(extra or {})
            if session:
                h["Cookie"] = "PHPSESSID=" + session
            data = urllib.parse.urlencode(fields, doseq=True).encode() if fields is not None else None
            if data is not None:
                h["Content-Type"] = "application/x-www-form-urlencoded"
            try:
                response = setup_opener.open(urllib.request.Request(issuer + path, data=data, headers=h), timeout=20)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, response.read().decode(), response.headers
        metadata_path = "/.well-known/oauth-authorization-server"
        ui = "/admin-mcp-oauth.php"
        for attempt in range(80):
            try:
                require(setup_http(metadata_path)[0] == 403, "unconfigured discovery not closed")
                break
            except urllib.error.URLError:
                time.sleep(0.1)
        else:
            raise AssertionError("setup server unreachable")
        require(setup_http(ui, session="oauth-fixture-editor")[0] == 403, "editor can configure OAuth")
        page = setup_http(ui, session="oauth-fixture-admin", extra={"Host": "oauth-fixture.example"})[1]
        require('name="issuer" value="https://oauth-fixture.example"' in page, "configured issuer not prefilled")
        require('name="redirect" value="' + REDIRECT + '"' in page, "callback input not prefilled")
        page = setup_http(ui, session="oauth-fixture-admin", extra={"Host": "evil.example"})[1]
        require('name="issuer" value=""' in page, "issuer inferred from a mismatched request host")
        def setup_post(action, expected_message=None, **changes):
            code, page, _ = setup_http(ui, session="oauth-fixture-admin")
            require(code == 200, "setup page unavailable")
            nonce = re.search(r'name="nonce" value="([a-f0-9]{64})"', page).group(1)
            fields = {"action": action, "nonce": nonce, "csrf": "b" * 64, "confirm": "1"}
            if action == "prepare":
                fields.update(issuer=issuer, redirect=REDIRECT, actor=editor, **{"scopes[]": ["content:read", "media:read"]})
            fields.update(changes)
            status, body, _ = setup_http(ui, fields, session="oauth-fixture-admin")
            if expected_message:
                require(expected_message in body and "Einrichtung neu öffnen" in body and "https://evil.example" not in body,
                        "unsafe or missing setup error feedback")
            return status
        require(setup_post("prepare", csrf="wrong") == 403, "setup CSRF bypass")
        require(setup_post("prepare", expected_message="Die HTTPS-Adresse stimmt nicht", issuer="https://evil.example") == 400, "setup host bypass")
        require(setup_post("prepare", expected_message="Die ChatGPT-Rücksprungadresse ist ungültig", redirect="https://evil.example") == 400, "setup callback bypass")
        require(setup_post("prepare", expected_message="separates aktives Redaktionskonto", actor=admin) == 400, "setup admin account accepted")
        require(setup_post("prepare", **{"scopes[]": ["content:read", "content:publish"]}) == 400,
                "setup permits publication scope")
        # Reproduce copied root URL behavior. The stored issuer must be canonical, not /mcp.php or a double slash.
        require(setup_post("prepare", issuer=issuer + "/path") == 400, "setup accepts path")
        require(setup_post("prepare", issuer=issuer + "//") == 400, "setup accepts double slash")
        require(setup_post("prepare", issuer=issuer + "?q=1") == 400, "setup accepts query")
        require(setup_post("prepare", redirect=REDIRECT + "/") == 400, "setup normalizes callback")
        require(setup_post("prepare", expected_message="Formular ist abgelaufen", confirm="0") == 400, "setup confirmation bypass")
        require(setup_post("prepare", issuer=issuer + "/") in (302, 303), "private setup with copied root URL failed")
        local_dir = next(private.glob(".hybrid-cms-mcp-*"))
        local_config, local_db = local_dir / ".env.cms-mcp-oauth.json", local_dir / ".env.cms-mcp-oauth.sqlite"
        require(local_dir.parent == root.parent and local_config.is_file() and not local_db.exists(),
                "setup did not preserve external isolation / initialization separation")
        require(json.loads(local_config.read_text(encoding="utf-8"))["issuer"] == issuer, "noncanonical stored issuer")
        if os.name != "nt":
            require(local_dir.stat().st_mode & 0o777 == 0o700 and local_config.stat().st_mode & 0o777 == 0o600,
                    "private setup permissions")
        uninitialized = setup_http(metadata_path)
        require(uninitialized[0] == 503, f"uninitialized store advertised: {uninitialized[:2]}")
        require(setup_post("init") in (302, 303), "private store initialization failed")
        require(setup_http(metadata_path)[0] == 200, "private setup metadata unavailable")
        require('mail:read' not in json.loads(setup_http(metadata_path)[1])['scopes_supported'], 'Mail scope enabled by default')
        require(setup_post('mail_enable',csrf='wrong')==403,'Mail policy bypassed CSRF')
        require(setup_post('mail_enable',confirm='0')==400,'Mail policy bypassed confirmation')
        require(setup_post('mail_enable')==303,'Explicit local mail scope offer failed')
        require('mail:read' in json.loads(setup_http(metadata_path)[1])['scopes_supported'],'Mail scope not offered')
        require(setup_post('mail_disable')==303,'Global mail policy restriction failed')
        require('mail:read' not in json.loads(setup_http(metadata_path)[1])['scopes_supported'],'Mail scope still offered after disable')
        require(setup_http(metadata_path, extra={"Host": "evil.example"})[0] == 403, "private setup host mismatch")
        with closing(sqlite3.connect(local_db)) as db, db:
            require(db.execute("SELECT COUNT(*) FROM oauth_grants").fetchone()[0] == 0,
                    "setup created implicit grant")
        require(setup_http("/mcp.php")[0] == 401, "setup grants access without consent")
        require('value="prepare"' not in setup_http(ui, session="oauth-fixture-admin")[1],
                "existing config can be overwritten in UI")
        require(setup_http(ui, {"action": "prepare", "nonce": "0"*64, "csrf": "b"*64, "confirm": "1"},
                session="oauth-fixture-admin")[0] == 400, "existing config accepts forged setup")
        # Global mail policy reduction preserves old editorial grants and cannot revive mail consent on re-enable.
        require(setup_post('mail_enable')==303,'Local mail policy second offer')
        local_fixture=r'''
require $argv[1];$cfg=cmsMcpOAuthConfig();$root=splitRuntimeRoot();$site=splitSiteConfig()['site_id'];
splitIncomingSaveConfig($root,$site,'mail.example.test','fixture-policy@example.test',993);
foreach([['content:read'],['content:read','mail:read'],['mail:read']] as $i=>$scopes){
 $reg=cmsMcpOAuthRegister($cfg,['client_name'=>'policy-test-'.$i,'redirect_uris'=>[$cfg['redirect']],'scope'=>implode(' ',$scopes)]);
 $request=['client_id'=>$reg['client_id'],'scopes'=>$scopes,'resource'=>$cfg['resource'],'redirect_uri'=>$cfg['redirect'],'challenge'=>str_repeat('c',43)];
 $mail=in_array('mail:read',$scopes,true)?['primary']:[];
 cmsMcpOAuthConsent($cfg,$request,$scopes,$argv[2],$mail,$mail!==[]?cmsMcpMailValidateAccounts($site,$mail):[]);
}'''
        php(['-r',local_fixture,str(PROJECT/'core/app/split-mcp-oauth.php'),admin],local_env)
        def local_grants():
            with closing(sqlite3.connect(local_db)) as db:
                return db.execute('SELECT c.name,g.scope_json,g.revoked FROM oauth_grants g JOIN oauth_clients c ON c.client_id=g.client_id ORDER BY c.name').fetchall(),db.execute('SELECT COUNT(*) FROM oauth_mail_accounts').fetchone()[0]
        before_policy=local_grants()
        require(before_policy[1]==2 and all(r[2] is None for r in before_policy[0]),'Mail policy fixture consent')
        require(setup_post('mail_disable')==303,'Disable policy with active mail grants')
        after_policy=local_grants()
        require(after_policy[1]==0 and after_policy[0][0]==before_policy[0][0]
                and json.loads(after_policy[0][1][1])==['content:read'] and after_policy[0][1][2] is None
                and after_policy[0][2][2] is not None,'Global policy failed to preserve old/editorial grants and revoke mail')
        require(setup_post('mail_enable')==303 and local_grants()==after_policy,'Reenable revived mail grant or altered editorial grants')
        require(setup_post('mail_disable')==303 and local_grants()==after_policy,'Repeated disable not idempotent')
        if os.name != "nt":
            require(local_db.stat().st_mode & 0o777 == 0o600, "private DB permissions")
            local_config.chmod(0o644)
            require(setup_http(metadata_path)[0] == 503, "insecure config readable")
            local_config.chmod(0o600)
            actual_config = local_config.with_name("safe-test-config")
            local_config.rename(actual_config)
            local_config.symlink_to(actual_config)
            require(setup_http(metadata_path)[0] == 503, "symlink configuration readable")
            local_config.unlink()
            actual_config.rename(local_config)
        partial = dict(local_env, CMS_MCP_OAUTH_ISSUER=issuer)
        result = subprocess.run([PHP, "-r", "require $argv[1]; cmsMcpOAuthConfig();",
            str(PROJECT / "core" / "app" / "split-mcp-oauth.php")], env=partial, capture_output=True)
        require(result.returncode != 0, "partial environment fell back to browser config")
    finally:
        setup_server.terminate()
        setup_server.wait(timeout=10)

    env.update(CMS_MCP_OAUTH_ISSUER=issuer, CMS_MCP_OAUTH_DB=str(oauth_db),
               CMS_MCP_OAUTH_REDIRECT_URI=REDIRECT, CMS_MCP_OAUTH_EDITOR=editor,
               CMS_MCP_OAUTH_TEST_LOOPBACK="1", CMS_MCP_OAUTH_SCOPES="content:read content:draft maintenance:read mail:read")
    php([str(bins / "manage-mcp-oauth.php"), "init"], env)
    server = subprocess.Popen([PHP, "-d", f"session.save_path={sessions}", "-S", f"127.0.0.1:{port}",
        "-t", str(PROJECT / "public"), str(PROJECT / "tests" / "mcp-oauth-router.php")],
        env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    opener = urllib.request.build_opener(NoRedirect())
    try:
        def http(path, body=None, json_body=None, session=None, token=None, extra=None):
            headers = dict(extra or {})
            if session:
                headers["Cookie"] = "PHPSESSID=" + session
            if token:
                headers["Authorization"] = "Bearer " + token
            data = None
            if body is not None:
                data = urllib.parse.urlencode(body, doseq=True).encode()
                headers["Content-Type"] = "application/x-www-form-urlencoded"
            if json_body is not None:
                data = json.dumps(json_body).encode()
                headers["Content-Type"] = "application/json"
            req = urllib.request.Request(issuer + path, data=data, headers=headers)
            try:
                response = opener.open(req, timeout=20)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                raw = response.read().decode()
                return response.status, raw, response.headers

        def exchange(client_id, **kwargs):
            status, raw, _ = http("/mcp-oauth.php?action=token",
                                  body={"client_id": client_id, "resource": resource, **kwargs})
            return status, json.loads(raw)

        def rpc(token, method, params=None, extra=None):
            status, raw, headers = http("/mcp.php", token=token,
                json_body={"jsonrpc": "2.0", "id": 1, "method": method, "params": params or {}},
                extra={"Accept": "application/json, text/event-stream", **(extra or {})})
            return status, json.loads(raw), headers

        for _ in range(80):
            try:
                status, _, _ = http("/.well-known/oauth-authorization-server")
                require(status == 200, "authorization metadata unavailable")
                break
            except urllib.error.URLError:
                time.sleep(0.1)
        else:
            raise AssertionError("OAuth test server unreachable")
        _, raw, _ = http("/.well-known/oauth-authorization-server")
        metadata = json.loads(raw)
        require(metadata["issuer"] == issuer and metadata["code_challenge_methods_supported"] == ["S256"]
                and metadata["authorization_response_iss_parameter_supported"], "OAuth metadata invalid")
        _, raw, _ = http("/.well-known/oauth-protected-resource/mcp.php")
        discovered = json.loads(raw)
        require(discovered["resource"] == resource and discovered["authorization_servers"] == [issuer],
                "resource discovery mismatch")
        status, _, hdr = rpc(None, "ping")
        require(status == 401 and f'resource_metadata="{issuer}/.well-known/oauth-protected-resource/mcp.php"' in hdr["WWW-Authenticate"],
                "MCP OAuth challenge missing")
        dcr = {"client_name": "Test connector", "redirect_uris": [REDIRECT],
               "token_endpoint_auth_method": "none", "response_types": ["code"],
               "grant_types": ["authorization_code", "refresh_token"], "scope": "content:read content:draft"}
        require(http("/mcp-oauth.php?action=register", json_body=dict(dcr, redirect_uris=["https://evil.example/"]))[0] == 400,
                "arbitrary DCR redirect accepted")
        require(http("/mcp-oauth.php?action=register", json_body=dict(dcr, token_endpoint_auth_method="client_secret_post"))[0] == 400,
                "unsupported DCR authentication accepted")
        require(http("/mcp-oauth.php?action=register", json_body=dict(dcr, scope="content:publish"))[0] == 400,
                "DCR scope escalation")
        status, raw, _ = http("/mcp-oauth.php?action=register", json_body=dcr)
        require(status == 201, "DCR failed")
        client = json.loads(raw)["client_id"]
        verifier = "v" * 64
        challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
        fields = {"action": "authorize", "client_id": client, "redirect_uri": REDIRECT, "response_type": "code",
                  "code_challenge": challenge, "code_challenge_method": "S256", "resource": resource,
                  "state": "opaque-state-for-fixture", "scope": "content:read content:draft"}

        def authorize_url(**override):
            return "/mcp-oauth.php?" + urllib.parse.urlencode({**fields, **override})

        for bad in [{"redirect_uri": "https://evil.example/"}, {"resource": issuer + "/wrong"},
                    {"code_challenge_method": "plain"}, {"scope": "content:publish"}]:
            require(http(authorize_url(**bad), session="oauth-fixture-admin")[0] == 400,
                    "invalid authorization request accepted")
        status, raw, _ = http(authorize_url(), extra={"Sec-Fetch-Site": "cross-site"})
        require(status == 200 and "Weiter zur Freigabe" in raw, "strict session cross-site continuation")
        status, raw, _ = http(authorize_url(), session="oauth-fixture-editor")
        require(status == 200 and "Admin-Anmeldung erforderlich" in raw, "editor allowed consent")

        def consent(selected, decision="allow", bad_csrf=False, **mail_fields):
            status, page, _ = http(authorize_url(), session="oauth-fixture-admin")
            require(status == 200, "authorize consent page")
            nonce = re.search(r'name="nonce" value="([a-f0-9]{64})"', page).group(1)
            data = {"csrf": "wrong" if bad_csrf else "b" * 64, "nonce": nonce, "decision": decision,
                    "scopes[]": selected, **mail_fields}
            if 'mail:read' in fields['scope']:
                require('name="scopes[]" value="mail:read" checked' not in page and 'name="mail_confirm" value="1" checked' not in page,
                        'Mail consent was preselected')
            status, page, _ = http("/mcp-oauth.php?action=authorize", body=data, session="oauth-fixture-admin")
            if status != 200:
                return status, {}
            complete = re.search(r'href="(mcp-oauth.php\?action=complete&amp;nonce=[a-f0-9]{64})"', page).group(1)
            status, _, hdr = http("/" + complete.replace("&amp;", "&"), session="oauth-fixture-admin")
            require(status == 303, "OAuth continuation did not redirect")
            target = urllib.parse.urlsplit(hdr["Location"])
            require(target.scheme + "://" + target.netloc + target.path == REDIRECT, "callback destination mismatch")
            values = urllib.parse.parse_qs(target.query)
            require(values["iss"] == [issuer] and values["state"] == [fields["state"]],
                    "issuer or state not echoed")
            require(http("/" + complete.replace("&amp;", "&"), session="oauth-fixture-admin")[0] == 400,
                    "continuation replay accepted")
            if "code" in values:
                require(values["code"][0].encode() not in (sessions / "sess_oauth-fixture-admin").read_bytes(),
                        "raw OAuth code persisted in CMS session")
            return status, values

        require(consent(["content:read"], bad_csrf=True)[0] == 403, "CSRF not checked")
        require(consent(["content:publish"])[0] == 400, "consent scope escalation")
        require(consent([], "deny")[1]["error"] == ["access_denied"], "OAuth denial response")
        _, expired_code = consent(["content:read"])
        with closing(sqlite3.connect(oauth_db)) as db, db:
            db.execute("UPDATE oauth_codes SET expires=1 WHERE used IS NULL")
        require(exchange(client, grant_type="authorization_code", code=expired_code["code"][0],
                         code_verifier=verifier, redirect_uri=REDIRECT)[0] == 400, "expired code accepted")
        status, answer = consent(["content:read", "content:draft"])
        require(status == 303, "consent failed")
        code = answer["code"][0]
        token_request = {"grant_type": "authorization_code", "code": code, "code_verifier": verifier,
                         "redirect_uri": REDIRECT}
        require(exchange(client, **dict(token_request, code_verifier="w" * 64))[0] == 400, "PKCE bypass")
        require(exchange(client, **dict(token_request, redirect_uri="https://evil.example/"))[0] == 400, "exchange redirect mismatch")
        require(exchange(client, **dict(token_request, resource=issuer + "/wrong"))[0] == 400, "exchange resource mismatch")
        require(exchange("hcms-client-" + "0" * 48, **token_request)[0] == 400, "exchange wrong client")
        status, pair = exchange(client, **token_request)
        require(status == 200 and pair["scope"] == "content:read content:draft"
                and 0 < pair["expires_in"] <= 900, "token grant failed")
        require(exchange(client, **token_request)[0] == 400, "authorization code replay")
        access, refresh = pair["access_token"], pair["refresh_token"]
        require(access.encode() not in oauth_db.read_bytes() and refresh.encode() not in oauth_db.read_bytes()
                and code.encode() not in oauth_db.read_bytes(), "plaintext credentials stored")
        status, answer, _ = rpc(access, "tools/list")
        tools = {t["name"]: t for t in answer["result"]["tools"]}
        require(status == 200 and "content_create_draft" in tools and "content_publish" not in tools
                and tools["content_create_draft"]["_meta"]["securitySchemes"][0]["scopes"] == ["content:draft"],
                "OAuth tool scopes not enforced")
        require(rpc(access, "ping", extra={"Accept": "text/event-stream"})[0] == 406, "wrong response media accepted")
        require(rpc(access, "ping", extra={"Origin": "https://evil.example"})[0] == 403, "browser origin bypass")
        require(rpc(access, "ping", extra={"Host": "wrong.example"})[0] in (401, 403), "wrong host accepted")
        status, response, _ = rpc(access, "tools/call", {"name": "content_create_draft", "arguments": {
            "title": "OAuth draft", "slug": "oauth-draft", "summary": "Test", "body": "Entwurf"}})
        require(status == 200 and not response["result"]["isError"], "native OAuth draft edit failed")
        require("error" in rpc(access, "tools/call", {"name": "content_publish", "arguments": {}})[1],
                "OAuth scope publishes")
        with closing(sqlite3.connect(oauth_db)) as db, db:
            db.execute("UPDATE oauth_grants SET site_id='wrong-site' WHERE revoked IS NULL")
        require(rpc(access, "ping")[0] == 401, "OAuth access cross site")
        with closing(sqlite3.connect(oauth_db)) as db, db:
            db.execute("UPDATE oauth_grants SET site_id='oauth-test' WHERE revoked IS NULL")
        require(exchange(client, grant_type="refresh_token", refresh_token=refresh, scope="content:publish")[0] == 400,
                "refresh scope escalation")
        status, rotated = exchange(client, grant_type="refresh_token", refresh_token=refresh)
        require(status == 200 and rotated["refresh_token"] != refresh and rotated["access_token"] != access,
                "refresh rotation failed")
        require(rpc(access, "ping")[0] == 401 and rpc(rotated["access_token"], "ping")[0] == 200, "rotation access invalidation")
        require(exchange(client, grant_type="refresh_token", refresh_token=refresh)[0] == 400, "refresh replay accepted")
        require(rpc(rotated["access_token"], "ping")[0] == 401, "refresh replay did not revoke token family")
        # New explicit consent replaces the old token family.
        _, answer = consent(["content:read"])
        status, pair = exchange(client, **dict(token_request, code=answer["code"][0]))
        require(status == 200, "new consent failed")
        with closing(sqlite3.connect(oauth_db)) as db, db:
            db.execute("UPDATE oauth_access SET expires = 1")
        require(rpc(pair["access_token"], "ping")[0] == 401, "expired access accepted")
        with closing(sqlite3.connect(oauth_db)) as db, db:
            db.execute("UPDATE oauth_refresh SET expires = 1")
        require(exchange(client, grant_type="refresh_token", refresh_token=pair["refresh_token"])[0] == 400,
                "expired refresh accepted")
        _, answer = consent(["content:read", "content:draft"])
        status, pair = exchange(client, **dict(token_request, code=answer["code"][0]))
        require(status == 200, "second new consent failed")
        def admin_nonce():
            status, page, _ = http("/admin-mcp-oauth.php", session="oauth-fixture-admin")
            require(status == 200 and "Test connector" in page and "✓ Aktiv" in page, "admin OAuth grants unavailable")
            return re.search(r'name="nonce" value="([a-f0-9]{64})"', page).group(1)
        with closing(sqlite3.connect(oauth_db)) as db, db:
            grant_id = db.execute("SELECT grant_id FROM oauth_grants WHERE revoked IS NULL").fetchone()[0]
        def restrict(scopes):
            return http("/admin-mcp-oauth.php", body={"csrf":"b"*64, "nonce":admin_nonce(), "confirm":"1",
                "action":"restrict", "grant":grant_id, "scopes[]":scopes}, session="oauth-fixture-admin")[0]
        require(restrict(["content:read"]) == 303, "admin restriction failed")
        status, result, _ = rpc(pair["access_token"], "tools/list")
        require(status == 200 and "content_create_draft" not in {t["name"] for t in result["result"]["tools"]},
                "existing access token kept removed scopes")
        require(restrict(["content:read", "content:draft"]) == 400, "admin scope expansion bypassed consent")
        status, rotated = exchange(client, grant_type="refresh_token", refresh_token=pair["refresh_token"])
        require(status == 200 and rotated["scope"] == "content:read", "refresh restored removed scopes")
        status, _, _ = http("/admin-mcp-oauth.php", body={"csrf": "b" * 64, "nonce": admin_nonce(), "confirm": "1",
            "action": "revoke", "grant": grant_id}, session="oauth-fixture-admin")
        pair = rotated
        require(status == 303 and rpc(pair["access_token"], "ping")[0] == 401, "admin revocation failed")
        # Synthetic local mail: two accounts, distinct identity, same UID, private trash, no provider connection.
        fixture_code=r'''
require $argv[1];require $argv[2];$root=splitRuntimeRoot();$site=splitSiteConfig()['site_id'];
$id=splitMailAccountCreate($root,$site,'Second mail account',$argv[3]);
foreach(['primary',$id] as $idx=>$account){
 splitMailAccountUse($root,$site,$account);
 $cfg=splitIncomingSaveConfig($root,$site,'mail.example.test','fixture-'.$idx.'@example.test',993);
 $db=splitIncomingDatabase($root,true);
 $q=$db->prepare('INSERT INTO mail_messages(site_id,mailbox_key,validity,uid,imported_at,sender,subject,sent_date,message_id,body,body_status,attachments_json,folder,restore_folder) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
 $attachments=json_encode([['part_id'=>'1.2','filename'=>'fixture.pdf','mime_type'=>'application/pdf','byte_size'=>123,'disposition'=>'attachment','bytes'=>'DO-NOT-EXPOSE-ATTACHMENT']]);
 $q->execute([$site,splitIncomingMailboxKey($cfg),44,1,'now','local-sender@example.test','Subject account '.$idx,'today','<fixture>','Body account '.$idx,'plain',$attachments,'inbox','inbox']);
 $q->execute([$site,splitIncomingMailboxKey($cfg),44,2,'now','private@example.test','Private trash','today','<trash>','DO-NOT-EXPOSE-TRASH','plain','[]','trash','inbox']);
}
echo $id;'''
        second=php(['-r',fixture_code,str(runtime),str(PROJECT/'core/app/split-mail-inbox.php'),admin],env)
        require(re.fullmatch('[a-f0-9]{32}',second) is not None,'Mail fixture account')
        maildbs=[root/'private/state/mail-inbox.sqlite',root/'private/state/mail-accounts'/second/'mail-inbox.sqlite']
        before=[hashlib.sha256(path.read_bytes()).hexdigest() for path in maildbs]
        # An established editorial scope remains unable to list or call mail despite the enabled maximum.
        _, old_answer=consent(['content:read']);_, old_pair=exchange(client,**dict(token_request,code=old_answer['code'][0]))
        old_access=old_pair['access_token'];status,result,_=rpc(old_access,'tools/list')
        require(status==200 and not any(t['name'].startswith('mail_') for t in result['result']['tools']),'Existing editorial grant got mail tools')
        require('error' in rpc(old_access,'tools/call',{'name':'mail_accounts','arguments':{}})[1],'Editorial token read mail')
        require(http('/mcp-oauth.php?action=register',json_body={k:v for k,v in dcr.items() if k!='scope'})[0]==201,'Default DCR failed')
        _,raw,_=http('/mcp-oauth.php?action=register',json_body={k:v for k,v in dcr.items() if k!='scope'})
        require('mail:read' not in json.loads(raw)['scope'],'Default registration acquired mail:read')
        status,raw,_=http('/mcp-oauth.php?action=register',json_body=dict(dcr,client_name='Mail scoped connector',scope='content:read mail:read'))
        require(status==201,'Explicit mail client registration')
        require(http('/mcp-oauth.php?action=register',json_body=dict(dcr,scope='mail:*'))[0]==400,'Wildcard mail scope accepted')
        mail_client=json.loads(raw)['client_id'];fields.update(client_id=mail_client,scope='content:read mail:read')
        require(consent(['mail:read'])[0]==400,'Mail consent without account')
        require(consent(['mail:read'],**{'mail_accounts[]':['primary']})[0]==400,'Mail consent without separate confirmation')
        require(consent(['mail:read'],**{'mail_accounts[]':['0'*32],'mail_confirm':'1'})[0]==400,'Foreign account consent')
        status,ans=consent(['content:read','mail:read'],**{'mail_accounts[]':['primary'],'mail_confirm':'1'})
        require(status==303,'Explicit mail consent failed')
        status,mail_pair=exchange(mail_client,**dict(token_request,code=ans['code'][0]))
        require(status==200,'Mail token grant failed');access=mail_pair['access_token']
        # Optional cross-version regression against an independently built previous Core. Only synthetic OAuth DB and tokens are used.
        old_core=os.environ.get('CMS_MCP_PREVIOUS_CORE')
        if old_core:
            previous=pathlib.Path(old_core)/'core/app/split-mcp-oauth.php'
            old_env=dict(env,CMS_MCP_OAUTH_SCOPES='content:read content:draft maintenance:read',TEST_OLD_ACCESS=old_access,TEST_NEW_ACCESS=access)
            answer=php(['-r',r'''
require $argv[1];$u=parse_url(getenv('CMS_MCP_OAUTH_ISSUER'));$_SERVER['HTTP_HOST']=$u['host'].':'.$u['port'];
$old=cmsMcpOAuthAuthenticate('Bearer '.getenv('TEST_OLD_ACCESS'));
if($old===null||$old['scopes']!==['content:read'])exit(2);
try{$new=cmsMcpOAuthAuthenticate('Bearer '.getenv('TEST_NEW_ACCESS'));if($new!==null)exit(3);}catch(Throwable){}
echo 'closed';''',str(previous)],old_env)
            require(answer=='closed','Previous Core did not fail closed for newly scoped mail grant')
            print('Actual previous Core: unchanged editorial grant works, new mail grant fails closed.')
        status,result,_=rpc(access,'tools/list');names={t['name'] for t in result['result']['tools']}
        require(status==200 and {'mail_accounts','mail_status','mail_list','mail_get'}<=names and not any('send' in x for x in names if x.startswith('mail_')),'Mail scope tool inventory')
        def mailcall(name,args):
            _,result,_=rpc(access,'tools/call',{'name':name,'arguments':args})
            if 'error' in result:return None
            if result['result']['isError']:return None
            return json.loads(result['result']['content'][0]['text'])
        require(mailcall('mail_accounts',{})['accounts']==[{'account_id':'primary','label':'Hauptkonto'}],'Unapproved account in list')
        require(mailcall('mail_status',{'account_id':'primary'})['local_counts']=={'inbox':1,'archive':0},'Local read counts')
        require(mailcall('mail_list',{'account_id':'primary'})['messages'][0]['subject']=='Subject account 0','Local primary list')
        args={'account_id':'primary','validity':44,'uid':1};result=mailcall('mail_get',args)
        require(result['message']['body']=='Body account 0' and result['message']['attachments']==[{'filename':'fixture.pdf','mime_type':'application/pdf','transfer_size':123}] and result['untrusted_content'],
                'Redacted mail content/attachment projection')
        require(mailcall('mail_get',{**args,'account_id':second}) is None and mailcall('mail_get',{**args,'uid':2}) is None
            and mailcall('mail_get',{**args,'validity':99}) is None,'Cross-account/trash/UID access')
        require(mailcall('mail_list',{'account_id':'primary','folder':'trash'}) is None,'Trash list')
        require([hashlib.sha256(path.read_bytes()).hexdigest() for path in maildbs]==before,'MCP changed inbox database')
        # Revoking only mail must preserve editorial access, then re-consent selects a different account.
        with closing(sqlite3.connect(oauth_db)) as db:
            mail_grant=db.execute('SELECT grant_id FROM oauth_grants WHERE client_id=? AND revoked IS NULL',(mail_client,)).fetchone()[0]
        status,_,_=http('/admin-mcp-oauth.php',body={'csrf':'b'*64,'nonce':admin_nonce(),'confirm':'1','action':'restrict','grant':mail_grant,'scopes[]':['content:read']},session='oauth-fixture-admin')
        require(status==303 and mailcall('mail_accounts',{}) is None and rpc(access,'tools/list')[0]==200,'Revoked mail scope persisted')
        status,ans=consent(['mail:read'],**{'mail_accounts[]':[second],'mail_confirm':'1'})
        require(status==303,'Reconsent of second account')
        status,mail_pair=exchange(mail_client,**dict(token_request,code=ans['code'][0]));access=mail_pair['access_token']
        require(mailcall('mail_get',{**args,'account_id':second})['message']['body']=='Body account 1' and mailcall('mail_get',args) is None,'Second-account grant isolation')
        account_path=root/'private/state/mail-accounts'/second
        held=root/'private/state/mail-accounts'/('held-'+second)
        account_path.rename(held)
        try:
            require(mailcall('mail_get',{**args,'account_id':second}) is None,'Deleted account still authorized')
        finally:held.rename(account_path)
        # Reuse of the same account identifier with different provider identity cannot inherit consent.
        php(['-r','require $argv[1];require $argv[2];$r=splitRuntimeRoot();$s=splitSiteConfig()["site_id"];splitMailAccountUse($r,$s,$argv[3]);splitIncomingSaveConfig($r,$s,"changed.example.test","other@example.test",993);',str(runtime),str(PROJECT/'core/app/split-mail-inbox.php'),second],env)
        require(mailcall('mail_get',{**args,'account_id':second}) is None,'Grant reused after account provider identity changed')
        # Restore fixture's original identity, capture an authenticated request, revoke during it,
        # then exercise the checked response boundary with the stale in-memory authorization.
        php(['-r','require $argv[1];require $argv[2];$r=splitRuntimeRoot();$s=splitSiteConfig()["site_id"];splitMailAccountUse($r,$s,$argv[3]);splitIncomingSaveConfig($r,$s,"mail.example.test","fixture-1@example.test",993);',str(runtime),str(PROJECT/'core/app/split-mail-inbox.php'),second],env)
        stale_env=dict(env,TEST_STALE_ACCESS=access)
        checked=php(['-r',r'''
require $argv[1];$u=parse_url(getenv('CMS_MCP_OAUTH_ISSUER'));$_SERVER['HTTP_HOST']=$u['host'].':'.$u['port'];
$grant=cmsMcpOAuthAuthenticate('Bearer '.getenv('TEST_STALE_ACCESS'));if($grant===null)exit(2);
$db=cmsMcpOAuthDatabase(cmsMcpOAuthConfig());$db->prepare('UPDATE oauth_grants SET revoked=? WHERE grant_id=?')->execute([time(),$grant['oauth_grant_id']]);
try{cmsMcpMailCheckedResult($grant,['secret'=>'not returned'],$argv[2]);exit(3);}catch(InvalidArgumentException){echo 'revoked';}
''',str(PROJECT/'core/app/split-mcp-oauth.php'),second],stale_env)
        require(checked=='revoked' and rpc(access,'tools/list')[0]==401,'Stale request returned result after revocation')
        with closing(sqlite3.connect(cms)) as db:
            audit=json.dumps(db.execute("SELECT action,details_json FROM cms_audit_events WHERE action LIKE 'mcp.%'").fetchall())
        require(not any(x in audit for x in ['Body account','DO-NOT-EXPOSE','fixture-1@example.test',second,access]),'MCP audit leaked mail, account ID, or token')
        print('Separate MCP mail consent: old/static grants denied; explicit account and confirm, no wildcard/trash/raw/secret/download/send, deletion/reuse denied, mid-request revocation, redacted audit, inbox bytes unchanged.')
        with closing(sqlite3.connect(cms)) as db, db:
            require(db.execute("SELECT COUNT(*) FROM cms_audit_events WHERE action='mcp.oauth_consent_requested'").fetchone()[0] >= 3,
                    "OAuth consent audit missing")
        print("OAuth discovery, exact callback, DCR, consent/PKCE/state/issuer, scoped MCP, expiry, refresh replay and revocation tests passed.")
    finally:
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()
