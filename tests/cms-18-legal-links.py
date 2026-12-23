#!/usr/bin/env python3
"""The neutral contact route only links published legal notices."""
import argparse
import json
from pathlib import Path
import shutil
import tempfile

from starter_behavior import Browser, ROOT, check, cli, fixture_environment, serve

PRIVATE = "SYNTHETIC_UNPUBLISHED_LEGAL_SENTINEL"


def run(php, backend):
    env = fixture_environment(backend)
    with tempfile.TemporaryDirectory(prefix="cms-contact-legal-") as directory:
        root = Path(directory)
        site, sessions = root / "site", root / "sessions"
        site.mkdir(mode=0o700)
        sessions.mkdir(mode=0o700)
        for folder in ("app", "bin", "config", "public"):
            shutil.copytree(ROOT / folder, site / folder)
        (site / "var").mkdir(mode=0o700)
        cli(site, env, php, ["bin/setup.php", "Synthetic legal navigation", backend])
        cli(site, env, php, ["-r", r"""
require 'app/starter.php';
$store = starterStorage();
foreach ([
    'datenschutz'=>['Datenschutz','Public legal fixture','published'],
    'impressum'=>['SYNTHETIC_UNPUBLISHED_LEGAL_SENTINEL','SYNTHETIC_UNPUBLISHED_LEGAL_SENTINEL','draft'],
] as $slug => [$title,$body,$status]) {
    $store->save(0, 1, ['type'=>'page','slug'=>$slug,'title'=>$title,'body'=>$body,
        'excerpt'=>'','body_format'=>'plain','status'=>$status]);
}
\starterAtomicJson(\starterPrivateFile(\HybridCms\ContactInbox\filenames()['settings']),
    ['schema'=>1,'enabled'=>true]);
"""])
        (site / "config/legal-pages.json").write_text(json.dumps(["datenschutz", "impressum"]), encoding="utf-8")
        with serve(site, sessions, env, php, "legal") as origin:
            guest = Browser(origin)
            status, page, _ = guest.request("contact.php")
            check(status == 200 and 'href="index.php?seite=datenschutz">Datenschutzerklärung</a>' in page
                  and PRIVATE not in page, "Public privacy notice not linked, or draft leaked")
            status, page, _ = guest.request("rechtliches.php")
            check(status == 200 and 'href="index.php?seite=datenschutz"' in page and PRIVATE not in page,
                  "Configured legal overview not limited to published content")
            check(guest.request("index.php?seite=impressum")[0] == 404, "Draft legal page exposed")
            # Site adapters may supply a local canonical overview, but not an external redirect.
            (site / "app/site-theme.php").write_text("""<?php
function hybridCmsSiteLegalOverviewUrl(): ?string { return 'index.php?seite=datenschutz'; }
function hybridCmsSitePrivacyNoticeUrl(): ?string { return 'index.php?seite=datenschutz'; }
function hybridCmsSiteContactInformation(): string { return '<p>Synthetic editorial contact information</p>'; }
""", encoding="utf-8")
            status, _, headers = guest.request("rechtliches.php")
            check(status == 301 and headers.get("Location") == "index.php?seite=datenschutz",
                  "Canonical project-specific legal overview not used")
            status, page, _ = guest.request("contact.php")
            check(status == 200 and "Synthetic editorial contact information" in page
                  and 'href="index.php?seite=datenschutz">Datenschutzerklärung</a>' in page,
                  "Trusted site contact information not rendered")
            (site / "app/site-theme.php").write_text("""<?php
function hybridCmsSiteLegalOverviewUrl(): ?string { return 'https://example.invalid/'; }
function hybridCmsSitePrivacyNoticeUrl(): ?string { return 'javascript:alert(1)'; }
""", encoding="utf-8")
            check(guest.request("rechtliches.php")[0] == 200, "Unsafe external redirect accepted")
            status, page, _ = guest.request("contact.php")
            check(status == 200 and 'javascript:alert(1)' not in page, "Unsafe privacy URL accepted")
    print("PASS legal contact references:", backend)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--backend", choices=("json", "sqlite"), default="json")
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    run(args.php, args.backend)
