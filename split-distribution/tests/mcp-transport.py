#!/usr/bin/env python3
"""Isolated Streamable HTTP MCP integration test; never uses tracked runtime databases."""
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
import urllib.request
import urllib.parse

PROJECT = pathlib.Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP_BINARY", "php")


def run_php(args, env):
    return subprocess.run([PHP, *args], env=env, check=True, capture_output=True, text=True).stdout.strip()


def require(condition, message):
    if not condition:
        raise AssertionError(message)


with tempfile.TemporaryDirectory(prefix="cms-mcp-") as work:
    root = pathlib.Path(work) / "instance"
    grant_dir = pathlib.Path(work) / "grants"
    grant_dir.mkdir(mode=0o700)
    config = root / "content-data" / "site-config"
    config.mkdir(parents=True)
    (root / "private" / "state").mkdir(parents=True)
    (config / "site.json").write_text(json.dumps({
        "schema_version": 1, "site_id": "mcp-test", "site_key": "mcp-test",
        "site_name": "MCP Test", "language": "de",
        "require_review_before_publish": True, "require_separate_reviewer": True
    }), encoding="utf-8")
    grant_path = grant_dir / ".env.cms-mcp-grant"
    env = dict(os.environ, CMS_INSTANCE_ROOT=str(root), CMS_MCP_GRANT_FILE=str(grant_path),
               CMS_BOOTSTRAP_PASSWORD="Isolated-Admin-Password-Only-Test")
    bins = PROJECT / "core" / "bin"
    run_php([str(bins / "initialize-split-databases.php"), str(root)], env)
    run_php([str(bins / "initialize-site.php")], env)
    run_php([str(bins / "bootstrap-admin.php"), "mcp-admin", "Admin"], env)
    with closing(sqlite3.connect(root / "private" / "state" / "cms.sqlite")) as db, db:
        admin = db.execute("SELECT user_id FROM cms_users WHERE login_name='mcp-admin'").fetchone()[0]
    runtime = PROJECT / "core" / "app" / "split-runtime.php"
    editor = run_php(["-r", "require $argv[1]; echo splitCreateUser('mcp-editor','Editor','',"
                      "'Isolated-Editor-Password-Only-Test','editor',$argv[2]);", str(runtime), admin], env)

    def issue(scopes):
        token = run_php([str(bins / "manage-mcp-token.php"), "issue", editor, "3", scopes], env)
        require(token.startswith("hcms_") and len(token) == 69, "token syntax")
        require(token not in grant_path.read_text(), "plaintext grant stored on disk")
        return token

    sessions = pathlib.Path(work) / "sessions"
    sessions.mkdir(mode=0o700)
    for uid, name in [(admin, "mcp-fixture-admin"), (editor, "mcp-fixture-editor")]:
        run_php(["-d", f"session.save_path={sessions}", "-d", "session.use_strict_mode=0", "-r", "require $argv[1]; "
                 "session_id($argv[2]); session_start(); "
                 "$q=splitCmsDatabase()->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?'); "
                 "$q->execute([$argv[3]]); "
                 "$_SESSION=['split_admin_user_id'=>$argv[3], 'split_password_version'=>hash('sha256',$q->fetchColumn()), "
                 "'split_last_activity'=>time(), 'csrf'=>str_repeat('a',64)]; session_write_close();",
                 str(runtime), name, uid], env)

    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    server = subprocess.Popen([PHP, "-d", f"session.save_path={sessions}", "-S", f"127.0.0.1:{port}", "-t", str(PROJECT / "public")],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        url = f"http://127.0.0.1:{port}/mcp.php"

        def request(payload, token=None, extra=None, method="POST", suffix=""):
            headers = {"Content-Type": "application/json", "Accept": "application/json, text/event-stream"}
            if token is not None:
                headers["Authorization"] = "Bearer " + token
            headers.update(extra or {})
            body = json.dumps(payload).encode() if not isinstance(payload, bytes) else payload
            req = urllib.request.Request(url + suffix, data=body if method == "POST" else None,
                                         headers=headers, method=method)
            try:
                response = urllib.request.urlopen(req, timeout=20)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                raw = response.read()
                return response.status, json.loads(raw) if raw else None

        def admin_ui(session, fields=None):
            data = urllib.parse.urlencode(fields, doseq=True).encode() if fields is not None else None
            req = urllib.request.Request(url.replace("mcp.php", "admin-mcp.php"), data=data,
                headers={"Cookie": "PHPSESSID=" + session, "Content-Type": "application/x-www-form-urlencoded"})
            try:
                response = urllib.request.urlopen(req, timeout=20)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, response.read().decode(), response.headers

        def rpc(method, params=None, request_id=1):
            message = {"jsonrpc": "2.0", "id": request_id, "method": method}
            if params is not None:
                message["params"] = params
            return message

        def call(token, name, args):
            status, response = request(rpc("tools/call", {"name": name, "arguments": args}), token)
            require(status == 200 and "result" in response, "tool call rejected")
            result = response["result"]
            return result["isError"], json.loads(result["content"][0]["text"])

        def count_content():
            with closing(sqlite3.connect(root / "private" / "state" / "content.sqlite")) as db, db:
                return db.execute("SELECT COUNT(*) FROM content_versions").fetchone()[0]

        for attempt in range(60):
            try:
                require(request(rpc("ping"))[0] == 401, "unauthenticated initialization")
                break
            except urllib.error.URLError:
                time.sleep(0.1)
        else:
            raise AssertionError("MCP test server not reachable")
        require(admin_ui("mcp-fixture-editor")[0] == 403, "editor can manage grants")
        read = issue("content:read,maintenance:read")
        # The grant is server-local and has strict site and lifetime binding.
        original_grant = grant_path.read_text()
        changed_grant = json.loads(original_grant)
        changed_grant["site_id"] = "another-site"
        grant_path.write_text(json.dumps(changed_grant))
        require(request(rpc("ping"), read)[0] == 401, "cross-site grant accepted")
        changed_grant = json.loads(original_grant)
        changed_grant["issued"] = int(time.time()) - 86401
        changed_grant["expires"] = int(time.time()) - 1
        grant_path.write_text(json.dumps(changed_grant))
        require(request(rpc("ping"), read)[0] == 401, "expired grant accepted")
        grant_path.write_text(original_grant)
        require(request(rpc("ping"), read, {"Origin": "https://evil.example"})[0] == 403,
                "untrusted browser origin")
        require(request(rpc("ping"), read, suffix="?token=bad")[0] == 403, "query credential")
        require(request(rpc("ping"), read, method="GET")[0] == 405, "unexpected SSE")
        require(request(rpc("ping"), read, {"MCP-Protocol-Version": "1999-01-01"})[0] == 400,
                "unsupported protocol header")
        require(request(b"{", read)[0] == 400, "bad JSON accepted")
        require(request(b"x" * 524289, read)[0] == 413, "oversized request accepted")
        status, response = request(rpc("initialize", {"protocolVersion": "2025-11-25",
            "capabilities": {}, "clientInfo": {"name": "integration-test", "version": "1"}}), read)
        require(status == 200 and response["result"]["protocolVersion"] == "2025-11-25", "initialize")
        status, response = request(rpc("tools/list"), read)
        names = {tool["name"] for tool in response["result"]["tools"]}
        require("content_search" in names and "maintenance_status" in names and "content_publish" not in names,
                "scope-aware tool catalog")
        require(not any(name.startswith('mail_') for name in names),'Existing static grant acquired mail access')
        snapshot=grant_path.read_bytes()
        denied=subprocess.run([PHP,str(bins/'manage-mcp-token.php'),'issue',editor,'3','mail:read'],env=env,capture_output=True)
        require(denied.returncode!=0 and grant_path.read_bytes()==snapshot,'Static Mail grant accepted or replaced existing grant')
        denied=subprocess.run([PHP,str(bins/'manage-mcp-token.php'),'issue',editor,'3','mail:*'],env=env,capture_output=True)
        require(denied.returncode!=0 and grant_path.read_bytes()==snapshot,'Wildcard scope accepted')
        require(call(read, "maintenance_status", {})[0] is False, "maintenance status")
        example = {"title": "Test", "slug": "test-inhalt", "summary": "Kurztext", "body": "Text", "body_format": "plain"}
        before = count_content()
        require(call(read, "content_preview", example)[0] is False and count_content() == before,
                "preview unexpectedly writes")
        denied = request(rpc("tools/call", {"name": "content_create_draft", "arguments": example}), read)[1]
        require("error" in denied and count_content() == before, "scope bypass")
        # Explicit media scope: no implicit grant expansion, cross-site records or private paths.
        require("media_search" not in names and "media_get" not in names, "implicit media privilege")
        require("error" in request(rpc("tools/call", {"name": "media_search", "arguments": {}}), read)[1],
                "ungranted media read")
        with closing(sqlite3.connect(root / "private" / "state" / "content.sqlite")) as db, db:
            for site, mid, title, deleted in [
                ("mcp-test", "1" * 32, "Fixture portrait", 0),
                ("another-site", "2" * 32, "Fixture private other site", 0),
                ("mcp-test", "3" * 32, "Fixture deleted", 1),
            ]:
                db.execute("INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, "
                           "title, rights_status, created_at, deleted) VALUES (?, ?, ?, 'image', 'image/jpeg', ?, 'unknown', ?, ?)",
                           (site, mid, "secret-storage-" + mid, title, "2026-01-01", deleted))
        media = issue("media:read")
        _, response = request(rpc("tools/list"), media)
        require({t["name"] for t in response["result"]["tools"]} == {"media_search", "media_get"},
                "media scope exceeds requested tools")
        failed, matches = call(media, "media_search", {"q": "Fixture"})
        require(not failed and len(matches["data"]) == 1 and matches["data"][0]["media_id"] == "1" * 32,
                "media site/deletion isolation")
        failed, detail = call(media, "media_get", {"media_id": "1" * 32})
        require(not failed and "storage_key" not in detail["data"] and "metadata_json" not in detail["data"],
                "private media fields exposed")
        require(call(media, "media_get", {"media_id": "2" * 32})[0], "cross-site media")
        require(call(media, "media_get", {"media_id": "3" * 32})[0], "deleted media")
        editor_token = issue("content:read,content:draft,content:review,maintenance:read")
        require(request(rpc("ping"), read)[0] == 401, "rotation did not revoke previous credential")
        notification = {"jsonrpc": "2.0", "method": "tools/call",
                        "params": {"name": "content_create_draft", "arguments": example}}
        require(request(notification, editor_token)[0] == 400 and count_content() == before, "notification wrote data")
        require(request({"jsonrpc": "2.0", "method": "notifications/initialized"}, editor_token) == (202, None),
                "initialized notification")
        bad = call(editor_token, "content_create_draft", dict(example, actor=admin))
        require(bad[0] and count_content() == before, "actor injection")
        failure, created = call(editor_token, "content_create_draft", example)
        require(not failure and created["lifecycle"] == "draft", "create draft")
        content_id = created["content_id"]
        failure, current = call(editor_token, "content_get", {"content_id": content_id})
        require(not failure and current["data"]["version_no"] == 1, "readback")
        edited = dict(example, title="Überarbeitet", body="Neuer Text", content_id=content_id, version_no=1)
        failure, version = call(editor_token, "content_update_draft", edited)
        require(not failure and version["version_no"] == 2, "update")
        require(call(editor_token, "content_update_draft", edited)[0], "stale version accepted")
        denied = request(rpc("tools/call", {"name": "content_publish", "arguments": {
            "content_id": content_id, "version_no": 2, "confirm": True}}), editor_token)[1]
        require("error" in denied, "draft-only grant can publish")
        editor_token = issue("content:read,content:draft,content:review,content:publish,maintenance:read")
        denied = call(editor_token, "content_publish", {"content_id": content_id, "version_no": 2, "confirm": True})
        require(denied[0], "publication bypasses review")
        _, current = call(editor_token, "content_get", {"content_id": content_id})
        require(not call(editor_token, "content_request_review", {
            "content_id": content_id, "version_id": current["data"]["version_id"]})[0], "review request")
        # No tool grants review approval or admin capabilities. Simulate independent human reviewer via native guard.
        workflow = PROJECT / "core" / "app" / "split-editorial-workflow.php"
        run_php(["-r", "require $argv[1]; require_once $argv[2]; "
            "$q=splitWorkflowDatabase()->query(\"SELECT review_id FROM review_requests WHERE status='pending'\"); "
            "splitWorkflowDecide('mcp-test',$q->fetchColumn(),'approved','',"
            "['user_id'=>$argv[3],'role_key'=>'admin']);", str(runtime), str(workflow), admin], env)
        require(not call(editor_token, "content_publish", {"content_id": content_id, "version_no": 2, "confirm": True})[0],
                "canonical publication fails after independent review")
        failed, links = call(editor_token, "maintenance_link_check", {})
        require(not failed and links["sources"] >= 1, "public link audit unavailable")
        with closing(sqlite3.connect(root / "private" / "state" / "cms.sqlite")) as db, db:
            require(db.execute("SELECT COUNT(*) FROM cms_audit_events WHERE action='mcp.completed'").fetchone()[0] >= 5,
                    "missing MCP audit")
            require(db.execute("SELECT COUNT(*) FROM cms_audit_events WHERE action='content.published'").fetchone()[0] == 1,
                    "missing canonical publication audit")
        run_php([str(bins / "manage-mcp-token.php"), "revoke"], env)
        require(request(rpc("ping"), editor_token)[0] == 401, "revocation")
        editor_token = issue("content:read")
        run_php(["-r", "require $argv[1]; splitResetUserPassword($argv[2],'Changed-Editor-Password-Only-Test',$argv[3]);",
                 str(runtime), editor, admin], env)
        require(request(rpc("ping"), editor_token)[0] == 401, "password rotation did not invalidate grant")
        # Verify the actual protected admin browser route, not only CLI grant management.
        status, page, headers = admin_ui("mcp-fixture-admin")
        require(status == 200 and "no-store" in headers["Cache-Control"], "admin MCP setup not secure")
        nonce = re.search(r'name="nonce" value="([a-f0-9]{64})"', page).group(1)
        fields = {"csrf": "a" * 64, "nonce": nonce, "confirm": "1",
                  "action": "issue", "actor": editor, "days": "3", "scopes[]": ["content:read"]}
        bad_fields = dict(fields, csrf="bad")
        require(admin_ui("mcp-fixture-admin", bad_fields)[0] == 403, "MCP grant UI bypasses CSRF")
        status, page, headers = admin_ui("mcp-fixture-admin", fields)
        require(status == 200, "MCP grant UI cannot issue")
        ui_token = re.search(r'hcms_[a-f0-9]{64}', page).group(0)
        require(request(rpc("ping"), ui_token)[0] == 200, "admin-issued token not functional")
        require(admin_ui("mcp-fixture-admin", fields)[0] == 400, "old issue request replayed")
        status, page, _ = admin_ui("mcp-fixture-admin")
        require(ui_token not in page, "plaintext token re-displayed")
        nonce = re.search(r'name="nonce" value="([a-f0-9]{64})"', page).group(1)
        require(admin_ui("mcp-fixture-admin", {"csrf": "a" * 64, "nonce": nonce,
                "confirm": "1", "action": "revoke"})[0] == 200, "MCP grant UI cannot revoke")
        require(request(rpc("ping"), ui_token)[0] == 401, "browser revocation not effective")
        require(count_content() == before + 3, "unexpected content history mutation")
        print("MCP HTTPS/loopback transport, scope, revision, review, audit, rotation and revocation tests passed.")
    finally:
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()
