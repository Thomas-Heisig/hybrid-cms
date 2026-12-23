#!/usr/bin/env python3
"""Verify the optional trusted public route hooks without any project-specific data."""
from pathlib import Path
import os
import shutil
import tempfile

from starter_behavior import ROOT, Browser, cli, fixture_environment, serve

ADAPTER = r"""<?php
declare(strict_types=1);

function hybridCmsSiteGuardPublicRoute(): void
{
    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/topics.php') && isset($_GET['off'])) {
        http_response_code(404);
        echo 'ROUTE_DISABLED';
        exit;
    }
}

function hybridCmsSitePublicRouteIntro(StarterStorage $store): ?array
{
    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/topics.php')) {
        return $store->publicPage('intro');
    }
    return null;
}
"""
SEED = r"""
require 'app/starter.php';
starterStorage()->save(0, 1, ['type'=>'page','slug'=>'intro','title'=>'Öffentliche Einleitung',
    'excerpt'=>'CMS', 'body'=>'LIVE_INTRO', 'body_format'=>'plain','status'=>'published']);
"""
def case(backend):
    php = os.environ.get("PHP", "php")
    with tempfile.TemporaryDirectory(prefix="cms-route-adapter-") as work:
        site = Path(work) / "site"
        for folder in ("app", "bin", "config", "public"):
            source = ROOT / folder
            if source.exists():
                shutil.copytree(source, site / folder)
        (site / "var").mkdir(mode=0o700)
        sessions = Path(work) / "sessions"
        sessions.mkdir(mode=0o700)
        assert not (site / "app" / "site-theme.php").exists()
        (site / "app" / "site-theme.php").write_text(ADAPTER, encoding="utf-8")
        env = fixture_environment(backend)
        cli(site, env, php, ["bin/setup.php", "Public route fixture", backend])
        cli(site, env, php, ["-r", SEED])
        with serve(site, sessions, env, php, "route-adapter") as base:
            browser = Browser(base)
            status, html, _ = browser.request("topics.php")
            assert status == 200 and html.count("LIVE_INTRO") == 1 and 'public-route-intro' in html
            assert html.count('aria-label="Brotkrumen"') == 1
            status, html, _ = browser.request("topics.php?off=1")
            assert status == 404 and html == "ROUTE_DISABLED"
            status, html, _ = browser.request("index.php?seite=intro")
            assert status == 200 and "LIVE_INTRO" in html and "public-route-intro" not in html
            assert html.count('aria-label="Brotkrumen"') == 1
            assert browser.request("admin.php")[0] == 200
    print(f"PASS public route adapter: {backend}")

if __name__ == "__main__":
    for driver in ("json", "sqlite"):
        case(driver)
