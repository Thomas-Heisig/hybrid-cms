"""Hit the real endpoint using each backend against a synthetic site."""
from contextlib import contextmanager
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[1]
FIELDS = {"id", "type", "slug", "title", "summary", "path"}


def php(home, path, *args):
    return subprocess.check_output(["php", str(home / path), *args], text=True, timeout=30)


@contextmanager
def site(home, enabled=False):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    env = os.environ | {"CMS_PUBLIC_API_ENABLED": "1" if enabled else "0", "CMS_PUBLIC_BASE_URL": "https://beispiel.example/"}
    command = ["php", "-S", f"127.0.0.1:{port}", "-t", str(home / "public")]
    with subprocess.Popen(command, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as runner:
        host = f"http://127.0.0.1:{port}"
        try:
            for _ in range(50):
                try:
                    with urlopen(host + "/index.php", timeout=1) as response:
                        assert response.status == 200 and b"Neutrale Testwebsite" in response.read()
                    break
                except URLError:
                    if runner.poll() is not None:
                        raise AssertionError("Synthetic PHP server exited")
                    time.sleep(0.1)
            else:
                raise AssertionError("Synthetic PHP server did not start")
            yield host
        finally:
            runner.terminate()
            runner.wait(timeout=5)


def request(host, query="", *, method="GET", headers=None, suffix=""):
    url = host + "/content-api-v1.php" + suffix + ("?" + query if query else "")
    req = Request(url, method=method, headers=headers or {}, data=b"{}" if method == "POST" else None)
    try:
        response = urlopen(req, timeout=5)
    except HTTPError as error:
        response = error
    with response:
        payload = response.read()
        assert response.headers.get_content_type() == "application/json"
        assert response.headers["Cache-Control"] == "no-store"
        assert response.headers["X-Content-Type-Options"] == "nosniff"
        assert "Set-Cookie" not in response.headers
        assert "Access-Control-Allow-Origin" not in response.headers
        for marker in (b"OMIT_PUBLIC_BODY_SENTINEL", b"DRAFT_BODY_SENTINEL", b"entwurf-privat"):
            assert marker not in payload
        if method == "HEAD":
            assert payload == b""
            return response.status, None, response.headers
        data = json.loads(payload)
        assert data["version"] == 1
        return response.status, data, response.headers


def run_test(driver):
    with tempfile.TemporaryDirectory(prefix=f"content-api-{driver}-") as directory:
        home = Path(directory)
        for folder in ("app", "bin", "public"):
            shutil.copytree(ROOT / folder, home / folder)
        (home / "tests").mkdir()
        shutil.copyfile(ROOT / "tests/content-api-fixture.php", home / "tests/content-api-fixture.php")
        (home / "var").mkdir(mode=0o700)
        php(home, "bin/setup.php", "Neutrale Testwebsite", driver)
        ids = json.loads(php(home, "tests/content-api-fixture.php"))
        file_name = {"json": "content.json", "sqlite": "site.sqlite"}.get(driver)
        path = (home / "var" / file_name) if file_name else None
        before = path.read_bytes() if path else None
        with site(home) as host:
            status, data, _ = request(host, f"id={ids['post']}")
            assert status == 404 and data["error"] == "not_found"
        with site(home, enabled=True) as host:
            status, data, _ = request(host, "limit=1")
            assert status == 200 and data["next_after"] == str(ids["post"])
            assert [row["id"] for row in data["items"]] == [str(ids["post"])]
            status, data, _ = request(host, f"after={data['next_after']}&limit=1")
            assert status == 200 and data["next_after"] == str(ids["project"])
            assert [row["id"] for row in data["items"]] == [str(ids["project"])]
            status, data, _ = request(host, "type=project", headers={"Host": "not-the-site.invalid"})
            assert status == 200 and len(data["items"]) == 1 and set(data["items"][0]) == FIELDS
            assert data["items"][0]["path"] == "index.php?seite=projekt"
            status, data, _ = request(host, "type=page&limit=50")
            assert status == 200 and len(data["items"]) == 50 and data["next_after"] is not None, (driver, status, len(data["items"]))
            assert [row["id"] for row in data["items"]] == [str(identifier) for identifier in [ids["page"], *ids["more"]][:50]]
            status, data, _ = request(host, f"type=page&limit=50&after={data['next_after']}")
            assert status == 200 and data["next_after"] is None
            assert [row["id"] for row in data["items"]] == [str(identifier) for identifier in ids["more"][-3:]]
            status, data, _ = request(host, f"id={ids['post']}")
            assert status == 200 and set(data["item"]) == FIELDS | {"editorial_publication_date"} and data["item"]["summary"] == "Geprüfter & öffentlicher Kurztext"
            assert data["item"]["editorial_publication_date"] == "1984-02-29"
            with urlopen(host + "/" + data["item"]["path"], timeout=3) as html:
                content = html.read()
                assert b"OMIT_PUBLIC_BODY_SENTINEL" in content
                assert b'datetime="1984-02-29"' in content and b'"datePublished":"1984-02-29"' in content
                assert b"1992-03-01" not in content
            static = subprocess.check_output(["php", str(home / "bin/static-export-source.php"), "render", "index.php", "seite=beitrag"],
                                             env=os.environ | {"CMS_PUBLIC_BASE_URL": "https://beispiel.example/"}, timeout=30)
            assert b'datetime="1984-02-29"' in static and b'"datePublished":"1984-02-29"' in static
            assert b"1992-03-01" not in static
            missing = request(host, "id=6000")
            draft = request(host, f"id={ids['draft']}")
            assert missing[:2] == draft[:2] == (404, {"version": 1, "error": "not_found"})
            try:
                urlopen(host + "/content-api-v1.php/extra", timeout=3)
                raise AssertionError("Unexpected path alias")
            except HTTPError as exc:
                assert exc.code == 404
            for bad in ("type=media", "type[]=post", "limit=101", "limit=0", "after=-1",
                        "after[]=1", "id=0", "id=0001", "id=9223372036854775808", "debug=1",
                        "type=" + "a" * 257, f"id={ids['post']}&limit=1"):
                assert request(host, bad)[0] == 400, bad
            assert request(host, method="HEAD")[0] == 200
            assert request(host, f"id={ids['draft']}", method="HEAD")[0] == 404
            for method in ("POST", "PUT", "PATCH", "DELETE", "OPTIONS"):
                status, _, headers = request(host, method=method)
                assert status == 405 and headers["Allow"] == "GET, HEAD"
            if path:
                assert path.read_bytes() == before, "Read API changed the store file"
            published = json.loads(php(home, "tests/content-api-fixture.php", "publish-date", str(ids["post"])))
            assert published["editorial_publication_date"] == "1992-03-01"
            assert request(host, f"id={ids['post']}")[1]["item"]["editorial_publication_date"] == "1992-03-01"
            cleared = json.loads(php(home, "tests/content-api-fixture.php", "clear-date", str(ids["post"])))
            assert cleared["editorial_publication_date"] == "" and cleared["published_at"] == published["published_at"]
            assert set(request(host, f"id={ids['post']}")[1]["item"]) == FIELDS
            with urlopen(host + "/index.php?seite=beitrag", timeout=3) as html:
                content = html.read()
                assert b"article-publication-date" not in content and b"1992-03-01" not in content
                assert ('"datePublished":"' + cleared["published_at"][:10] + '"').encode() in content
            php(home, "tests/content-api-fixture.php", "withdraw", str(ids["post"]))
            assert request(host, f"id={ids['post']}")[0] == 404, "Withdrawal did not take effect immediately"
            status, data, _ = request(host, "type=post")
            assert status == 200 and data["items"] == [], "Withdrawal still appears in the feed"
            try:
                urlopen(host + "/index.php?seite=beitrag", timeout=3)
                raise AssertionError("Withdrawn page unexpectedly visible")
            except HTTPError as exc:
                assert exc.code == 404
        print(f"{driver}: API isolation, contract, visibility and immediate withdrawal passed.")


if __name__ == "__main__":
    drivers = sys.argv[1:] or ["json", "sqlite"]
    assert drivers and all(driver in ("json", "sqlite", "mysql") for driver in drivers)
    for driver in drivers:
        run_test(driver)
