#!/usr/bin/env python3
"""Actual account selector in an isolated synthetic CMS, headless Chromium. No mail network."""
from pathlib import Path
import contextlib, json, os, re, secrets, shutil, socket, subprocess, tempfile, time
from playwright.sync_api import sync_playwright,expect
ROOT=Path(__file__).resolve().parents[1]
def main():
 with tempfile.TemporaryDirectory(prefix='cms-mail-account-browser-') as tmp:
  base=Path(tmp).resolve();root=base/'instance';root.mkdir()
  for name in ('core','public'):shutil.copytree(ROOT/name,root/name)
  (root/'content-data/site-config').mkdir(parents=True)
  (root/'private/config').mkdir(parents=True);(root/'private/state').mkdir()
  (root/'release-manifest.json').write_text('{}')
  site='mail-browser-fixture'
  (root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':site,'site_key':site,'site_name':'Synthetic account browser fixture','language':'de','public_base_url':'https://example.test/'}))
  password=secrets.token_urlsafe(32)
  env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root),'CMS_BOOTSTRAP_PASSWORD':password,'CMS_PAGE_METRICS_DISABLE':'1','CMS_MAIL_SECRET_DIR':str(base/'secret')}
  def php(*args):
   r=subprocess.run(['php',*args],env=env,capture_output=True,timeout=40)
   assert r.returncode==0,r.stderr.decode(errors='replace');return r.stdout
  php(str(root/'core/bin/initialize-split-databases.php'),str(root));php(str(root/'core/bin/initialize-site.php'));php(str(root/'core/bin/bootstrap-admin.php'),'mail-browser','Mail fixture admin')
  php('-r','require $argv[1]; splitMailSaveConfig(["transport"=>"php_mail","from"=>"primary@example.test","test_recipient"=>"probe@example.test","enabled"=>false]);',str(root/'core/app/split-mail.php'))
  with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
  url=f'http://127.0.0.1:{port}';log=base/'php.log'
  with log.open('wb') as out:
   server=subprocess.Popen(['php','-d','display_errors=1','-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=out,stderr=out,creationflags=getattr(subprocess,'CREATE_NO_WINDOW',0))
   try:
    with sync_playwright() as pw:
     candidates=[os.environ.get('CMS_TEST_CHROME'),shutil.which('google-chrome'),shutil.which('chromium'),r'C:\Program Files\Google\Chrome\Application\chrome.exe',r'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe']
     executable=next((x for x in candidates if x and Path(x).is_file()),None)
     browser=pw.chromium.launch(headless=True,executable_path=executable)
     page=browser.new_page(viewport={'width':1440,'height':900})
     errors=[];page.on('pageerror',lambda e: errors.append(str(e)))
     for _ in range(60):
      try:
       if page.goto(url+'/login.php',timeout=2000).status==200:break
      except Exception:time.sleep(.1)
     else:raise AssertionError('PHP fixture unreachable')
     page.locator('input[name=login_name]').fill('mail-browser');page.locator('input[name=password]').fill(password)
     page.get_by_role('button',name='Anmelden',exact=True).click()
     settings=url+'/admin-mail-settings.php'
     assert page.goto(settings).status==200
     nav=page.get_by_role('navigation',name='E-Mail-Konten')
     expect(nav).to_have_count(0)
     expect(page.get_by_role('button',name='Weiteres Postfach hinzufügen')).to_be_visible()
     labels=['Redaktion – zweites Konto','Archiv – ein sehr langer Kontoname ohne automatische Übernahme von Zugangsdaten']
     for label in labels:
      page.locator('input[name=account_label]').fill(label)
      page.locator('.cms-mail-account-settings input[name=confirm]').check()
      page.get_by_role('button',name='Weiteres Postfach hinzufügen').click()
      page.wait_for_url(re.compile(r'account_added=1.*mail_account=[a-f0-9]{32}'))
      expect(nav.get_by_role('link',name=label,exact=True)).to_have_attribute('aria-current','page')
      expect(page.locator('input[name=from]')).to_have_value('')
     # The second account is configured without sending; last-created account remains empty.
     nav.get_by_role('link',name=labels[0],exact=True).click()
     acct=re.search('mail_account=([a-f0-9]{32})',page.url).group(1)
     page.locator('select[name=transport]').select_option('php_mail')
     page.locator('input[name=from]').fill('secondary@example.test')
     page.locator('input[name=test_recipient]').fill('probe@example.test')
     smtp=page.locator('form').filter(has=page.locator('input[name=action][value=save_smtp]'))
     smtp.locator('input[name=confirm]').check()
     smtp.get_by_role('button',name='Postausgang speichern').click()
     page.wait_for_url(re.compile('saved=1.*mail_account='+acct))
     for w,h in [(1440,900),(768,1024),(390,844),(320,740)]:
      page.set_viewport_size({'width':w,'height':h})
      for route in ['/admin-mail-settings.php','/admin-mail-inbox.php','/admin-mail-compose.php','/admin-mail.php']:
       res=page.goto(url+route+'?mail_account='+acct);assert res.status==200,(w,route,res.status)
       expect(nav).to_be_visible();expect(nav.get_by_role('link')).to_have_count(3)
       expect(nav.get_by_role('link',name=labels[0],exact=True)).to_have_attribute('aria-current','page')
       selected=nav.get_by_role('link',name=labels[0],exact=True)
       box=nav.bounding_box()
       assert box and box['x']>=-1 and box['x']+box['width']<=w+1,(w,route,box)
       bounds=nav.get_by_role('link').evaluate_all('(links)=>links.map(e=>{const r=e.getBoundingClientRect();return {x:r.x,y:r.y,right:r.right,bottom:r.bottom,width:r.width,height:r.height,sw:e.scrollWidth,cw:e.clientWidth}})')
       for b in bounds:
        assert b['x']>=box['x']-1 and b['right']<=box['x']+box['width']+1 and b['height']>=39 and b['sw']<=b['cw']+2,(w,route,b,box)
       for i,a in enumerate(bounds):
        for b in bounds[i+1:]:
         assert not (min(a['right'],b['right'])-max(a['x'],b['x'])>1 and min(a['bottom'],b['bottom'])-max(a['y'],b['y'])>1),(w,route,a,b)
       if not page.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 2'):
        offenders=page.evaluate('''() => Array.from(document.querySelectorAll('body *')).map(e=>{const r=e.getBoundingClientRect();return {tag:e.tagName,cls:typeof e.className==='string'?e.className:'',width:r.width,x:r.x,right:r.right,scroll:e.scrollWidth,client:e.clientWidth}}).filter(r=>r.width>0&&r.right>innerWidth+2&&r.x>=0).slice(0,20)''')
        raise AssertionError((w,route,'horizontal overflow',page.evaluate('document.documentElement.scrollWidth'),offenders))
       if route.endswith('compose.php'):expect(page.locator('.cms-mail-compose-header')).to_contain_text('secondary@example.test')
       assert not errors,errors
      nav.get_by_role('link',name='Hauptkonto',exact=True).click();expect(nav.get_by_role('link',name='Hauptkonto',exact=True)).to_have_attribute('aria-current','page')
      assert 'mail_account=primary' in page.url
      nav.get_by_role('link',name=labels[0],exact=True).click()
      print(f'{w}x{h}: four actual admin views, account switch links visible/bounded/non-overlapping, sender identity correct.')
     browser.close()
   finally:server.terminate();server.wait(timeout=15)
  assert password.encode() not in log.read_bytes()
if __name__=='__main__':main()
