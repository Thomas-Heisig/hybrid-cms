#!/usr/bin/env python3
"""Exercise the real packaged PHP directory renderer without a web server.

All fixture requests are intercepted in Playwright. No live CMS, user data or
network service is used; PHP runs only a synthetic CLI projection.
"""
from pathlib import Path
from playwright.sync_api import sync_playwright
from urllib.parse import urlparse, parse_qs
import json
import os
import shutil
import subprocess

ROOT = Path(__file__).resolve().parents[1]
CSS = ((ROOT / 'public/assets/public.css').read_text(encoding='utf-8')
       + '\n' + (ROOT / 'core/themes/theme-builder/theme.css').read_text(encoding='utf-8'))
RUNTIME = json.dumps((ROOT / 'core/app/split-runtime.php').as_posix())
HELPER = json.dumps((ROOT / 'core/app/split-public-directory.php').as_posix())
ENV = {key: value for key, value in os.environ.items() if not key.startswith('CMS_')}


def render(parameters):
    # JSON is sent via base64 to preserve arbitrary query bytes as data, never PHP code.
    import base64
    payload = base64.b64encode(json.dumps(parameters).encode('utf-8')).decode('ascii')
    php = f'''<?php
require {RUNTIME};
require {HELPER};
$_GET=json_decode(base64_decode('{payload}'),true,512,JSON_THROW_ON_ERROR);
$rows=[];
for($i=6150;$i>=1;--$i) {{
    $rows[]=['content_id'=>str_pad(dechex($i),32,'0',STR_PAD_LEFT),
        'role_key'=>'mineral','title'=>sprintf('Mineral %04d',$i),'slug'=>'mineral-'.$i,
        'summary'=>$i%7===0?'Filter probe':'Preliminary source register','language'=>'de-DE'];
}}
http_response_code(200);ob_start();splitRenderTypeListing($rows);
$html=ob_get_clean();
echo json_encode(['status'=>http_response_code(),'body'=>$html],JSON_THROW_ON_ERROR);
'''
    result = subprocess.run(['php'], input=php.encode('utf-8'), env=ENV,
                            capture_output=True, timeout=30)
    assert result.returncode == 0, result.stderr.decode('utf-8','replace')
    data = json.loads(result.stdout)
    html = ("<!doctype html><html lang='de'><head><meta charset='utf-8'>"
            "<meta name='viewport' content='width=device-width,initial-scale=1'><style>"
            + CSS + "</style></head><body class='starter split-public design-theme-builder'>"
            "<main class='starter-main'><h1>Mineralienregister</h1>" + data['body']
            + "</main></body></html>")
    return data['status'], html


def main():
    with sync_playwright() as pw:
        executables = [os.environ.get('CMS_TEST_CHROME'), shutil.which('google-chrome'),
                       shutil.which('chromium')]
        executable = next((p for p in executables if p and Path(p).is_file()), None)
        browser = pw.chromium.launch(headless=True, **({'executable_path':executable} if executable else {}))
        for width, height in [(320,640),(390,844),(768,1024),(1440,900)]:
            page = browser.new_page(viewport={'width':width,'height':height},
                                    is_mobile=width<500,has_touch=width<500)

            def serve(route):
                parsed = parse_qs(urlparse(route.request.url).query, keep_blank_values=True)
                parameters = {k:v[0] if len(v)==1 else v for k,v in parsed.items()}
                status, html = render(parameters)
                route.fulfill(status=status,content_type='text/html; charset=UTF-8',body=html)

            page.route('https://catalog-fixture.invalid/**', serve)
            page.goto('https://catalog-fixture.invalid/index.php?seite=mineralien&sprache=de-DE')
            assert page.locator('ul.content-list li').count() == 24
            assert page.locator('ul.content-list h2').first.inner_text() == 'Mineral 0001'
            assert page.evaluate('document.documentElement.scrollWidth-document.documentElement.clientWidth') == 0
            assert min(page.locator('.public-directory-pagination a').evaluate_all(
                '(xs)=>xs.map(x=>Math.round(x.getBoundingClientRect().height))')) >= 44
            page.locator('a[rel=next]').click()
            assert page.locator('ul.content-list h2').first.inner_text() == 'Mineral 0025'
            assert 'sprache=de-DE' in page.url and 'page=2' in page.url
            page.locator('#directory-query').fill('Filter probe')
            page.locator('#directory-sort').select_option('title_desc')
            page.locator('.public-directory-filter button').click()
            assert '878' in page.locator('.directory-count').inner_text()
            assert page.locator('ul.content-list h2').first.inner_text() == 'Mineral 6146'
            assert 'page=2' not in page.url and page.locator('ul.content-list li').count() == 24
            response = page.goto('https://catalog-fixture.invalid/index.php?seite=mineralien&page=999999')
            assert response.status == 400 and page.locator('[role=alert]').count() == 1
            response = page.goto('https://catalog-fixture.invalid/index.php?seite=mineralien&q=%3Cscript%3E')
            assert response.status == 200 and page.locator('script').count() == 0
            assert '0 ' in page.locator('.directory-count').inner_text()
            page.close()
            print(f'{width}px: 24 rows, no overflow, 44px page actions, sort/filter, invalid page and XSS passed.')
        browser.close()


if __name__ == '__main__':
    main()
