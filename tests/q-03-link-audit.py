#!/usr/bin/env python3
"""Public-only Q-03 route and redirect audit on fresh real HTTP/CLI stores."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

from starter_behavior import ROOT, Browser, cli, fixture_environment, serve, get_csrf

PASSWORD = "synthetic-link-audit-fixture"
BASE = "https://audit.example.test/wissen/"
PRIVATE = "PRIVATE-NOT-IN-AUDIT"
SECRET = "SYNTHETIC-TOKEN-NOT-IN-AUDIT"
SOURCE = "/index.php?seite=link-source"
SEED = r"""
require 'app/starter.php';
$s = starterStorage();
$add = static function(string $slug,string $title,string $body,string $status='published') use($s): int {
    return $s->save(0,1,['slug'=>$slug,'title'=>$title,'body'=>$body,'excerpt'=>'','type'=>'post',
        'body_format'=>'structured','status'=>$status]);
};
$add('public-target','Öffentliches Ziel','# Abschnitt' . "\n" . 'Öffentlicher Text mit Zielmarke.');
$add('private-secret-slug','PRIVATE-NOT-IN-AUDIT', '[Privater Link](index.php?seite=draft-only-broken)', 'draft');
$withdraw = $add('withdrawn-only','Nur vorübergehend sichtbar','[Nicht prüfen](index.php?seite=withdrawn-secret-target)');
$withdrawRow = $s->editorPage($withdraw);
$s->save($withdraw, (int)$withdrawRow['version'], array_replace($withdrawRow,['status'=>'draft','withdraw'=>true]));
for ($i=0; $i<55; $i++) {
    $add('bulk-'.$i,'Öffentlicher Test '.$i,'Öffentlicher Text '.$i);
}
$body = implode("\n\n", [
    '[Direktes Ziel](index.php?seite=public-target)',
    '[Defekter Beitrag](index.php?seite=absent-target)',
    '[Nicht veröffentlicht](index.php?seite=private-secret-slug)',
    '[Alte Adresse](https://audit.example.test/wissen/alt)',
    '[Schleife](index.php?seite=cycle-a)',
    '[Kette](index.php?seite=chain-a)',
    '[Alter Querypfad](index.php?p=7)',
    '[Anker](https://audit.example.test/wissen/index.php?seite=public-target#abschnitt-1)',
    '[Fehlender Anker](https://audit.example.test/wissen/index.php?seite=public-target#abschnitt-99)',
    '[Extern](https://outside.example.invalid/?token=SYNTHETIC-TOKEN-NOT-IN-AUDIT)',
    '[Vorschau](https://audit.example.test/wissen/preview.php?id=9&token=SYNTHETIC-TOKEN-NOT-IN-AUDIT)',
    '[Nachbarprojekt](https://audit.example.test/andere-site/index.php?seite=private-secret-slug)',
    '[Interner Dateipfad](https://audit.example.test/wissen/var/content.json?token=SYNTHETIC-TOKEN-NOT-IN-AUDIT)',
]);
$id = $add('link-source','Öffentlicher Linktest',$body);
$row = $s->editorPage($id);
$s->save($id,(int)$row['version'],array_replace($row,['body'=>'PRIVATE-NOT-IN-AUDIT [Nur Entwurf](index.php?seite=draft-only-broken)','status'=>'draft']));
foreach ([
    ['/alt','/public-target'],
    ['/?p=7','/public-target'],
    ['/cycle-a','/cycle-b'],
    ['/cycle-b','/cycle-a'],
    ['/cycle-stem','/cycle-a'],
    ['/chain-a','/chain-b'],
    ['/chain-b','/public-target'],
    ['/missing-redirect','/private-secret-slug'],
] as [$old,$new]) {
    $s->saveRedirect(0,['old_path'=>$old,'new_path'=>$new,'source'=>'manual']);
}
$s->saveStructuredItem(0,0,['slug'=>'known-topic','title'=>'Thema','summary'=>'','body'=>'Text',
    'type'=>'topic','status'=>'published'],[]);
$s->saveStructuredItem(0,0,['slug'=>'reference','title'=>'Referenz','summary'=>'','body'=>'[Falscher Typ](https://audit.example.test/wissen/structured.php?slug=known-topic)',
    'type'=>'reference','status'=>'published','target'=>'absent-structured'],[]);
"""
SNAPSHOT = "require 'app/starter.php'; echo hash('sha256',json_encode(starterStorage()->exportSnapshot(),JSON_THROW_ON_ERROR));"


def run(driver):
    with tempfile.TemporaryDirectory(prefix="cms-q03-link-audit-") as work:
        root = Path(work) / "site"
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, root / folder)
        (root / "var").mkdir()
        sessions = Path(work) / "sessions"
        sessions.mkdir(mode=0o700)
        env = fixture_environment(driver)
        env["CMS_PUBLIC_BASE_URL"] = BASE
        cli(root, env, "php", ["bin/setup.php", "Linkprüfung", driver])
        cli(root, env, "php", ["bin/set-password.php"], f"{PASSWORD}\n{PASSWORD}\n")
        cli(root, env, "php", ["-r", SEED])
        before = cli(root, env, "php", ["-r", SNAPSHOT])

        result = subprocess.run(["php", "bin/check-links.php"], cwd=root, env=env, text=True,
                                capture_output=True, timeout=60, check=False)
        assert result.returncode == 1, (result.returncode, result.stderr)
        report = json.loads(result.stdout)
        assert report["complete"] is True and not report["findings_truncated"]
        assert report["site"] == BASE
        assert report["counts"]["public_sources"] == 60, report["counts"]
        assert report["counts"]["redirects"] == 8
        assert report["counts"]["cycle"] == 4, report["counts"]
        assert report["counts"]["restricted"] == 2, report["counts"]
        assert report["counts"]["skipped"] >= 3, report["counts"]
        assert report["counts"]["render_errors"] == 0
        assert not any(word in result.stdout for word in (PRIVATE, SECRET, "private-secret-slug",
                                                          "withdrawn-secret-target", "draft-only-broken"))
        source_entries = {row["link"]: row for row in report["findings"] if row.get("source") == SOURCE}
        assert source_entries[2]["status"] == source_entries[3]["status"] == "broken"
        assert source_entries[4]["status"] == "redirect" and source_entries[4]["target"] == "/index.php?seite=public-target"
        assert source_entries[5]["status"] == "cycle" and len(source_entries[5]["redirect_ids"]) == 2
        assert source_entries[6]["status"] == "broken" and "Kette" in source_entries[6]["hint"]
        assert source_entries[7]["status"] == "redirect"
        assert 8 not in source_entries and source_entries[9]["status"] == "broken"
        assert "Sprungmarke" in source_entries[9]["hint"]
        assert 10 not in source_entries and source_entries[11]["status"] == "restricted"
        assert 12 not in source_entries and source_entries[13]["status"] == "restricted"
        assert set(row["status"] for row in report["findings"] if row.get("source") == "/structured.php?slug=reference") == {"broken"}
        assert cli(root, env, "php", ["-r", SNAPSHOT]) == before

        with serve(root, sessions, env, "php", "q03-link-audit") as base:
            guest = Browser(base)
            route = "admin-link-audit.php"
            assert guest.request(route)[0] == 403
            assert guest.request(route, {"action":"audit-public-links","csrf":"bad"})[0] == 403
            assert guest.request("index.php?seite=public-target")[0] == 200
            assert guest.request("index.php?seite=private-secret-slug")[0] == 404
            assert guest.request("index.php?seite=cycle-a")[0] == 404
            redirected = guest.request("index.php?seite=alt")
            assert redirected[0] == 301 and redirected[2]["Location"] == "/wissen/index.php?seite=public-target"
            assert guest.request("index.php?seite=chain-a")[0] == 404
            assert guest.request("structured.php?slug=known-topic")[0] == 404
            assert guest.request("topics.php?slug=known-topic")[0] == 200

            owner = Browser(base)
            owner.sign_in(PASSWORD)
            panel = owner.request(route)
            assert panel[0] == 200 and 'href="admin-link-audit.php" aria-current="page"' in panel[1]
            assert "Prüfergebnis" not in panel[1]
            assert "no-store" in panel[2]["Cache-Control"]
            token = get_csrf(panel)
            assert owner.request(route, {"action":"audit-public-links","csrf":"bad"})[0] == 403
            reviewed = owner.request(route, {"action":"audit-public-links","csrf":token})
            assert reviewed[0] == 200 and "Handlungsbedarf" in reviewed[1] and "Prüfergebnis" in reviewed[1]
            assert "Redirect-Schleife" in reviewed[1] and "Gültige 301-Weiterleitung" in reviewed[1]
            assert not any(word in reviewed[1] for word in (PRIVATE, SECRET, "private-secret-slug",
                                                            "withdrawn-secret-target", "draft-only-broken"))
            assert "no-store" in reviewed[2]["Cache-Control"]
            assert "noindex" in reviewed[2]["X-Robots-Tag"]
            assert guest.request(route)[0] == 403
        assert cli(root, env, "php", ["-r", SNAPSHOT]) == before

        # A fresh healthy fixture proves zero exit status, not merely failure detection.
        healthy = Path(work) / "healthy"
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, healthy / folder)
        (healthy / "var").mkdir()
        cli(healthy, env, "php", ["bin/setup.php", "Leere Linkprüfung", driver])
        clean = subprocess.run(["php", "bin/check-links.php"], cwd=healthy, env=env, text=True,
                               capture_output=True, timeout=60, check=False)
        assert clean.returncode == 0, (clean.returncode, clean.stderr, clean.stdout)
        clean_report = json.loads(clean.stdout)
        assert clean_report["complete"] and clean_report["counts"]["broken"] == 0
        cli(healthy, env, "php", ["-r", r"""require 'app/starter.php';
starterStorage()->saveStructuredItem(0,0,['slug'=>'site-format-project','title'=>'Projekt','summary'=>'',
'body'=>'[Verweis](index.php?seite=site-format-missing)','type'=>'project','status'=>'published'],[]);"""])
        neutral = subprocess.run(["php", "bin/check-links.php"], cwd=healthy, env=env, text=True,
                                 capture_output=True, timeout=60, check=False)
        assert neutral.returncode == 0, neutral.stdout
        with serve(healthy, sessions, env, "php", "q03-format-plain") as address:
            project = Browser(address).request("structured.php?slug=site-format-project")
            assert project[0] == 200 and 'href="index.php?seite=site-format-missing"' not in project[1]
        # Install a trusted local adapter only in this isolated test instance.
        # The public renderer and audit must now apply exactly the same policy.
        (healthy / "app/site-theme.php").write_text(r"""<?php
function hybridCmsSiteStructuredNarrativeFormat(\HybridCms\Content\StructuredItem $item): string
{
    return 'structured';
}
""")
        adapted = subprocess.run(["php", "bin/check-links.php"], cwd=healthy, env=env, text=True,
                                 capture_output=True, timeout=60, check=False)
        assert adapted.returncode == 1, adapted.stderr
        parsed = json.loads(adapted.stdout)
        assert parsed["counts"]["broken"] == 1 and parsed["counts"]["render_errors"] == 0, parsed
        assert any(row.get("source") == "/structured.php?slug=site-format-project"
                   and row.get("status") == "broken" for row in parsed["findings"]), parsed
        with serve(healthy, sessions, env, "php", "q03-format-structured") as address:
            browser = Browser(address)
            project = browser.request("structured.php?slug=site-format-project")
            assert project[0] == 200 and 'href="index.php?seite=site-format-missing"' in project[1]
            assert browser.request("index.php?seite=site-format-missing")[0] == 404
    print(f"PASS Q-03 {driver}: local route/redirect graph, public-only data, no write, protected report")


if __name__ == "__main__":
    for backend in ("json", "sqlite"):
        run(backend)
