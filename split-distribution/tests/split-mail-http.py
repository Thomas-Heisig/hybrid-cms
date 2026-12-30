#!/usr/bin/env python3
"""Authenticated HTTP + synthetic IMAP transport. No network mail access or real credentials."""

import hashlib,html,http.cookiejar,json,os,re,secrets,shutil,socket,sqlite3,subprocess,sys,tempfile,time,urllib.error,urllib.parse,urllib.request
from pathlib import Path
from contextlib import closing
ROOT=Path(__file__).resolve().parents[1]
password=secrets.token_urlsafe(32);editor_password=secrets.token_urlsafe(32);mail_password=secrets.token_urlsafe(32);second_password=secrets.token_urlsafe(32)
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args,**kwargs):return None
with tempfile.TemporaryDirectory(prefix='cms-mail-http-fixture-') as tmp:
 base=Path(tmp).resolve();root=base/'instance';root.mkdir()
 for directory in ['core','public']:shutil.copytree(ROOT/directory,root/directory)
 (root/'content-data/site-config').mkdir(parents=True);(root/'private/config').mkdir(parents=True);(root/'private/state').mkdir();(root/'release-manifest.json').write_text('{}')
 site='mail-http-fixture';(root/'content-data/site-config/site.json').write_text(json.dumps({'schema_version':1,'site_id':site,'site_key':site,'site_name':'Synthetic mail fixture','language':'de'}))
 secret_dir=base/'secret';mode=base/'mode';mode.write_text('initial');commands=base/'commands.log'
 env={**{k:v for k,v in os.environ.items() if not k.startswith('CMS_')},'CMS_INSTANCE_ROOT':str(root),'CMS_PAGE_METRICS_DISABLE':'1','CMS_BOOTSTRAP_PASSWORD':password,'CMS_MAIL_SECRET_DIR':str(secret_dir),'FIXTURE_MAIL_PASSWORD':mail_password,'FIXTURE_MAIL_SECOND_PASSWORD':second_password,'FIXTURE_MAIL_MODE':str(mode),'FIXTURE_MAIL_COMMANDS':str(commands)}
 def php(*args):
  result=subprocess.run(['php',*args],env=env,capture_output=True,timeout=30);assert result.returncode==0,result.stderr.decode(errors='replace');assert all(secret.encode() not in result.stdout+result.stderr for secret in [password,mail_password,second_password]);return result.stdout
 php(str(root/'core/bin/initialize-split-databases.php'),str(root));php(str(root/'core/bin/initialize-site.php'));php(str(root/'core/bin/bootstrap-admin.php'),'mail-admin','Mail Fixture Admin')
 runtime=root/'core/app/split-runtime.php';inbox=root/'core/app/split-mail-inbox.php'
 php('-r','require $argv[1];require $argv[2];$root=splitRuntimeRoot();$config=splitIncomingSaveConfig($root,splitSiteConfig()["site_id"],"mail.example.test","fixture-mailbox",993);splitIncomingStorePassword($root,$config,getenv("FIXTURE_MAIL_PASSWORD"));',str(runtime),str(inbox))
 # Only this disposable provider copy is replaced. Production connector remains unchanged.
 provider=root/'core/app/split-mail-provider.php';s=provider.read_text(encoding='utf-8')
 start=s.index('function splitMailProviderConnect(');end=s.index('function splitMailStartTls(',start)
 replacement=r'''function splitMailProviderConnect(string $host,int $port,bool $implicitTls):mixed {
 if($host==='smtp.secondary.test'&&$port===465&&$implicitTls){
  if(!in_array('fixturesmtp',stream_get_wrappers(),true))stream_wrapper_register('fixturesmtp',FixtureSmtpStream::class);
  return fopen('fixturesmtp://local','r+b');
 }
 if($host!=='mail.example.test'||$port!==993||!$implicitTls)throw new RuntimeException('Unexpected fixture connection');
 if(trim(file_get_contents(getenv('FIXTURE_MAIL_MODE')))==='connect-fail')throw new RuntimeException('Synthetic refused connection');
 if(!in_array('fixturemail',stream_get_wrappers(),true))stream_wrapper_register('fixturemail',FixtureMailStream::class);
 return fopen('fixturemail://local','r+b');
}
final class FixtureMailStream {
 public $context;private string $buffer="* OK Synthetic IMAP ready\r\n";private int $offset=0;private string $identity="primary";
 public function stream_open($p,$m,$o,&$opened){return true;}
 public function stream_read($n){$s=substr($this->buffer,$this->offset,$n);$this->offset+=strlen($s);return $s;}
 public function stream_eof(){return false;}
 public function stream_stat(){return [];}
 public function stream_write($data){
  if(!preg_match('/\A(M[0-9]+) (.+)\r\n\z/D',$data,$m))throw new RuntimeException('Unexpected fixture command');
  $tag=$m[1];$cmd=$m[2];$mode=trim(file_get_contents(getenv('FIXTURE_MAIL_MODE')));$next=$mode==='initial'?4:5;
  $prefix='';$reply='';
  if(str_starts_with($cmd,'LOGIN ')){$prefix='LOGIN';$this->identity=str_contains($cmd,'secondary@example.test')?'secondary':'primary';$reply=$tag." OK login\r\n";}
  elseif($cmd==='EXAMINE INBOX'){$prefix='EXAMINE';$reply="* OK [UIDVALIDITY 44]\r\n* OK [UIDNEXT $next]\r\n".$tag." OK [READ-ONLY] confirmed\r\n";}
  elseif(preg_match('/\AUID SEARCH UID ([0-9]+):([0-9]+)\z/D',$cmd,$r)){$prefix='UID SEARCH';$uids=array_values(array_filter(range(1,$next-1),fn($u)=>$u>=(int)$r[1]&&$u<=(int)$r[2]));$reply='* SEARCH'.($uids===[]?'':' '.implode(' ',$uids))."\r\n* 9 EXISTS\r\n".$tag." OK search\r\n";}
  elseif(preg_match('/\AUID FETCH ([0-9]+) \(UID (.+)\)\z/D',$cmd,$r)){$uid=(int)$r[1];$section=$r[2];$prefix='UID FETCH '.$uid;
    $body='Synthetic body '.$uid;
    if($mode==='rich'){
      $rich='<h2>Rich '.$this->identity.' '.$uid.'</h2><table><tr><td>Formatted table</td></tr></table><img src="cid:local-image@example.test" alt="Fixture image"><img src="https://tracker.invalid/pixel"><a href="javascript:evil()">Link</a><script>window.evil=true</script><img srcset="https://tracker.invalid/other">';
      $image=imagecreatetruecolor(8,9);ob_start();imagepng($image);$png=base64_encode(ob_get_clean());imagedestroy($image);
      $pdf=base64_encode('%PDF-fixture-'.$this->identity);
      $richStructure='((("TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "7BIT" '.strlen($body).' 1 NIL NIL NIL NIL)("TEXT" "HTML" ("CHARSET" "UTF-8") NIL NIL "7BIT" '.strlen($rich).' 1 NIL NIL NIL NIL) "ALTERNATIVE" ("BOUNDARY" "a") NIL NIL)("IMAGE" "PNG" ("NAME" "fixture.png") "<local-image@example.test>" NIL "BASE64" '.strlen($png).' NIL ("INLINE" NIL)) "RELATED" ("BOUNDARY" "r") NIL NIL)';
      $richStructure='('.$richStructure.'("APPLICATION" "PDF" ("NAME" "fixture.pdf") NIL NIL "BASE64" '.strlen($pdf).' NIL ("ATTACHMENT" ("FILENAME" "fixture.pdf"))) "MIXED" ("BOUNDARY" "m") NIL NIL)';
    }
    if(str_starts_with($section,'BODY.PEEK[HEADER.FIELDS')){$prefix.=' HEADER';$header="From: Fixture <sender@example.test>\r\nSubject: Synthetic mail $uid\r\nDate: Mon, 28 Dec 2026 10:00:00 +0000\r\nMessage-ID: <fixture-$uid@example.test>\r\n\r\n";
      if($mode==='interrupted'&&$uid===4)$reply=$tag." NO synthetic interrupted\r\n";
      else $reply="* 7 FETCH (UID 777 FLAGS ())\r\n* 1 FETCH (BODY[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)]<0> {".strlen($header)."}\r\n".$header." UID $uid)\r\n".$tag." OK fetch\r\n";
    }elseif($section==='BODYSTRUCTURE'){$prefix.=' STRUCTURE';$structure=$mode==='rich'?$richStructure:'("TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "7BIT" '.strlen($body).' 1 NIL NIL NIL NIL)';$reply='* 1 FETCH (BODYSTRUCTURE '.$structure." UID $uid)\r\n".$tag." OK fetch\r\n";}
    elseif($mode==='rich'&&preg_match('/\ABODY\.PEEK\[(1\.1\.1|1\.1\.2|1\.2|2)\]/',$section,$part)){
      $prefix.=' BODY';$value=match($part[1]){'1.1.1'=>$body,'1.1.2'=>$rich,'1.2'=>$png,'2'=>$pdf};
      $reply="* 1 FETCH (BODY[".$part[1]."]<0> {".strlen($value)."}\r\n".$value." UID $uid)\r\n".$tag." OK fetch\r\n";
    }
    elseif(str_starts_with($section,'BODY.PEEK[1]')){$prefix.=' BODY';$reply="* 1 FETCH (BODY[1]<0> {".strlen($body)."}\r\n".$body." UID $uid)\r\n".$tag." OK fetch\r\n";}
    else throw new RuntimeException('Unexpected fixture FETCH section');
  }else throw new RuntimeException('Remote write or unknown IMAP command refused');
  file_put_contents(getenv('FIXTURE_MAIL_COMMANDS'),$prefix."\n",FILE_APPEND);
  $this->buffer=$reply;$this->offset=0;return strlen($data);
 }
}
final class FixtureSmtpStream {
 public $context;private string $buffer="220 Synthetic SMTP ready\r\n";private int $offset=0;private bool $auth=false;private bool $data=false;
 public function stream_open($p,$m,$o,&$opened){return true;}
 public function stream_read($n){$s=substr($this->buffer,$this->offset,$n);$this->offset+=strlen($s);return $s;}
 public function stream_eof(){return false;} public function stream_stat(){return [];}
 public function stream_write($data){
  $reply='';
  if($this->data){
   if(!str_contains($data,"From: secondary@example.test\r\n")||!str_ends_with($data,".\r\n"))throw new RuntimeException('Wrong fixture envelope/header');
   $this->data=false;$reply="250 accepted\r\n";file_put_contents(getenv('FIXTURE_MAIL_COMMANDS'),"SMTP accepted secondary\n",FILE_APPEND);
  }elseif(str_starts_with($data,'EHLO '))$reply="250-fixture\r\n250 AUTH PLAIN\r\n";
  elseif(str_starts_with($data,'AUTH PLAIN ')){
   $this->auth=base64_decode(trim(substr($data,11)),true)==="\0secondary@example.test\0".getenv('FIXTURE_MAIL_SECOND_PASSWORD');
   $reply=$this->auth?"235 authenticated\r\n":"535 refused\r\n";
  }elseif($this->auth&&$data==="MAIL FROM:<secondary@example.test>\r\n")$reply="250 sender\r\n";
  elseif($this->auth&&preg_match('/\ARCPT TO:<[a-z]+@example\.test>\r\n\z/D',$data))$reply="250 recipient\r\n";
  elseif($this->auth&&$data==="DATA\r\n"){$this->data=true;$reply="354 send body\r\n";}
  else throw new RuntimeException('Unexpected synthetic SMTP command');
  $this->buffer=$reply;$this->offset=0;return strlen($data);
 }
}
'''
 provider.write_text(s[:start]+replacement+s[end:],encoding='utf-8')
 def opener():return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
 admin=opener();editor=opener();guest=opener()
 with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
 url=f'http://127.0.0.1:{port}';log=base/'http.log'
 with log.open('wb') as out:
  server=subprocess.Popen(['php','-d','display_errors=1','-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=out,stderr=out,creationflags=getattr(subprocess,'CREATE_NO_WINDOW',0))
  try:
   def request(client,path,fields=None,status=200):
    data=None if fields is None else urllib.parse.urlencode(fields).encode()
    try:response=client.open(url+path,data=data,timeout=30)
    except urllib.error.HTTPError as error:response=error
    with response:
     body=response.read().decode('utf-8');assert response.status==status,(path,response.status,status,body[:120])
     assert all(secret not in body for secret in [password,mail_password,second_password]) and not re.search(r'(?:Warning|Fatal error|Notice|Deprecated):',body)
     return body
   def token(body):return html.unescape(re.search(r'name="csrf" value="([^"]+)"',body).group(1))
   for _ in range(50):
    try:request(guest,'/health.php');break
    except OSError:time.sleep(.1)
   else:raise AssertionError('No fixture server')
   request(guest,'/admin-mail-inbox.php',{'csrf':'fake','action':'sync'},303)
   page=request(admin,'/login.php');request(admin,'/login.php',{'csrf':token(page),'login_name':'mail-admin','password':password},303)
   page=request(admin,'/admin.php');request(admin,'/admin.php',{'csrf':token(page),'action':'create-user','login_name':'mail-editor','display_name':'Synthetic Editor','email':'','role_key':'editor','password':editor_password},303)
   page=request(editor,'/login.php');request(editor,'/login.php',{'csrf':token(page),'login_name':'mail-editor','password':editor_password},303)
   ep=request(editor,'/admin.php');request(editor,'/admin-mail-inbox.php',{'csrf':token(ep),'action':'sync'},403)
   # SMTP requires an explicitly configured public HTTPS site URL, unlike IMAP.
   # The specific failure is displayed before trying to store a password or contact SMTP.
   settings=request(admin,'/admin-mail-settings.php')
   assert 'Öffentliche HTTPS-Basisadresse fehlt.' in settings and 'public_base_url' in settings
   assert 'Passwort geschützt gespeichert.' in settings
   assert 'Postausgang speichern</button>' in settings and '<button disabled>Postausgang speichern' in settings
   smtp={'csrf':token(settings),'action':'save_smtp','confirm':'1','transport':'smtp','host':'mail.example.test',
         'port':'465','username':'fixture@example.test','from':'fixture@example.test','test_recipient':'fixture@example.test',
         'password':mail_password,'enabled':'1'}
   blocked=request(admin,'/admin-mail-settings.php',smtp)
   assert 'Öffentliche HTTPS-Basisadresse fehlt.' in blocked and not (root/'private/state/mail-config.json').exists()
   assert not (secret_dir/'outgoing.enc').exists()
   site_file=root/'content-data/site-config/site.json'
   site_cfg=json.loads(site_file.read_text())
   site_cfg['public_base_url']='http://example.test'
   site_file.write_text(json.dumps(site_cfg))
   invalid=request(admin,'/admin-mail-settings.php',smtp)
   assert 'Öffentliche HTTPS-Basisadresse ungültig.' in invalid and not (root/'private/state/mail-config.json').exists()
   site_cfg['public_base_url']='https://example.test'
   site_file.write_text(json.dumps(site_cfg))
   # The common metadata validator normalizes a bare canonical HTTPS origin.
   normalized=request(admin,'/admin-website.php')
   assert 'https://example.test/' in normalized
   # Deliberately break only the disposable SMTP key. The diagnostic distinguishes
   # provider config written from secret storage failed, with no delivery proof.
   key=secret_dir/'outgoing.key';key.write_bytes(b'bad-key');key.chmod(0o600)
   protected_failure=request(admin,'/admin-mail-settings.php',smtp)
   assert 'SMTP-Anbieterdaten gespeichert, Passwort konnte nicht geschützt gespeichert werden.' in protected_failure
   partial=json.loads((root/'private/state/mail-config.json').read_text())
   assert partial['verified_delivery'] is False and not (secret_dir/'outgoing.enc').exists()
   assert 'Testmail vorbereiten' not in protected_failure
   key.unlink()
   request(admin,'/admin-mail-settings.php',smtp,303)
   config=json.loads((root/'private/state/mail-config.json').read_text())
   assert config['enabled'] is True and config['verified_delivery'] is False and 'password' not in config
   settings=request(admin,'/admin-mail-settings.php')
   assert 'Versandzugang vorhanden' in settings and 'Testmail vorbereiten' in settings and 'Öffentliche HTTPS-Basisadresse fehlt.' not in settings
   assert not commands.exists(), 'SMTP setup contacted provider before explicit test'
   page=request(admin,'/admin-mail-inbox.php?action=sync');assert 'Neue Nachrichten abrufen' in page and 'action="admin-mail-inbox.php?folder=inbox' in page
   csrf=token(page);request(admin,'/admin-mail-inbox.php',{'csrf':'wrong','action':'sync'},403);assert not commands.exists()
   page=request(admin,'/admin-mail-inbox.php?folder=trash&status=done',{'csrf':csrf,'action':'sync'})
   assert '3 neue lokale Kopien importiert.' in page and '<h1>Posteingang</h1>' in page
   dbpath=root/'private/state/mail-inbox.sqlite'
   def metadata():
    with closing(sqlite3.connect(dbpath.as_uri()+'?mode=ro',uri=True)) as db:return db.execute('select uid,folder,status from mail_messages order by uid').fetchall(),db.execute('select next_uid from mail_cursor').fetchone()[0]
   assert metadata()==([(1,'inbox','new'),(2,'inbox','new'),(3,'inbox','new')],4)
   for uid,move in [(1,'archive'),(2,'trash'),(3,'archive')]:
    request(admin,'/admin-mail-inbox.php?folder=inbox',{'csrf':csrf,'action':'move_folder','move':move,'expected_folder':'inbox','validity':'44','uid':uid},303)
   assert metadata()==([(1,'archive','new'),(2,'trash','new'),(3,'archive','new')],4)
   # Create one synthetic outbox receipt only; no SMTP operation.
   php('-r','require $argv[1];require $argv[2];$db=splitMailDatabase(true);$db->prepare("INSERT INTO mail_attempts VALUES(?,?,?,?,?,?,?)")->execute([splitSiteConfig()["site_id"],"synthetic-receipt",str_repeat("a",32),str_repeat("b",64),"accepted","now","now"]);',str(runtime),str(root/'core/app/split-mail.php'))
   page=request(admin,'/admin-mail-inbox.php?folder=inbox');assert 'Der Posteingang ist leer' in page and 'Archiv (2)' in page and 'Papierkorb (1)' in page and 'Ausgang (1)' in page
   page=request(admin,'/admin-mail-inbox.php?folder=trash',{'csrf':csrf,'action':'sync'})
   assert 'Abruf abgeschlossen: keine neuen Nachrichten.' in page and 'ältere lokale Kopien' in page
   assert metadata()==([(1,'archive','new'),(2,'trash','new'),(3,'archive','new')],4)
   mode.write_text('interrupted');page=request(admin,'/admin-mail-inbox.php',{'csrf':csrf,'action':'sync'});assert 'Abruf unterbrochen' in page and 'Nachrichtenantwort' in page and metadata()[1]==4
   mode.write_text('next');page=request(admin,'/admin-mail-inbox.php',{'csrf':csrf,'action':'sync'});assert '1 neue lokale Kopien importiert.' in page and metadata()==([(1,'archive','new'),(2,'trash','new'),(3,'archive','new'),(4,'inbox','new')],5)
   mode.write_text('connect-fail');page=request(admin,'/admin-mail-inbox.php',{'csrf':csrf,'action':'sync'});assert 'Verbindung zum Mailserver fehlgeschlagen' in page and metadata()[1]==5
   recorded=commands.read_text();assert 'UID SEARCH' in recorded and 'UID FETCH 4 HEADER' in recorded and 'LOGIN' in recorded
   assert all(re.fullmatch(r'LOGIN|EXAMINE|UID SEARCH|UID FETCH [0-9]+ (?:HEADER|STRUCTURE|BODY)',line) for line in recorded.splitlines())
   assert mail_password not in recorded
   print('Mail HTTP fixture: actual admin POST + CSRF and role guards, no GET/network writes; interleaved IMAP sync, zero-new, preserved archive/trash/outbox counts, interrupted UID retry, connection diagnostic all passed.')
   # Multi-account UI and real endpoint selection on the same disposable CMS only.
   settings=request(admin,'/admin-mail-settings.php')
   assert 'Weiteres Postfach hinzufügen' in settings and 'aria-label="E-Mail-Konten"' not in settings
   account_base=root/'private/state/mail-accounts'
   fields={'csrf':token(settings),'action':'add_account','account_label':'Secondary fixture','confirm':'1','mail_account':'primary'}
   request(guest,'/admin-mail-settings.php',fields,303);request(editor,'/admin-mail-settings.php',fields,403)
   request(admin,'/admin-mail-settings.php',{**fields,'csrf':'invalid'},403);assert not account_base.exists()
   primary_snapshot=metadata()
   request(admin,'/admin-mail-settings.php',fields,303)
   ids=[p.name for p in account_base.iterdir() if p.is_dir()]
   assert len(ids)==1 and re.fullmatch('[a-f0-9]{32}',ids[0]);account=ids[0];query='mail_account='+account
   second_settings='/admin-mail-settings.php?'+query
   second_inbox='/admin-mail-inbox.php?'+query
   second_outbox='/admin-mail.php?'+query
   second_compose='/admin-mail-compose.php?'+query
   settings=request(admin,second_settings)
   assert 'Hauptkonto' in settings and 'Secondary fixture' in settings and 'aria-label="E-Mail-Konten"' in settings
   assert 'fixture-mailbox' not in settings and 'Nicht hinterlegt' in settings and 'value="'+account+'"' in settings
   request(admin,'/admin-mail-settings.php?mail_account='+('0'*32),status=400)
   request(admin,second_settings,{'csrf':token(settings),'action':'save_imap','confirm':'1','host':'mail.example.test','username':'secondary@example.test','password':second_password,'mail_account':'primary'},400)
   request(admin,second_settings,{'csrf':token(settings),'action':'save_imap','confirm':'1','host':'mail.example.test','username':'secondary@example.test','password':second_password,'mail_account':account},303)
   settings=request(admin,second_settings)
   request(admin,second_settings,{**smtp,'csrf':token(settings),'host':'smtp.secondary.test','username':'secondary@example.test','from':'secondary@example.test','password':second_password,'mail_account':account},303)
   settings=request(admin,second_settings);assert 'secondary@example.test' in settings and 'fixture-mailbox' not in settings
   assert request(admin,'/admin-mail-settings.php').count('fixture-mailbox')>=1
   second_page=request(admin,second_inbox);assert 'secondary@example.test' in second_page and 'Synthetic mail 1' not in second_page
   mode.write_text('initial')
   request(admin,second_inbox,{'csrf':token(second_page),'action':'sync'},400) # no bound form account after multiple configured
   second_page=request(admin,second_inbox,{'csrf':token(second_page),'action':'sync','mail_account':account})
   assert '3 neue lokale Kopien importiert.' in second_page and 'Synthetic mail 1' in second_page
   assert metadata()==primary_snapshot,'second sync changed primary'
   second_page=request(admin,second_inbox+'&validity=44&uid=1')
   assert 'admin-mail-compose.php?validity=44&amp;uid=1&amp;mail_account='+account in second_page
   test_page=request(admin,second_outbox+'&kind=test')
   review=html.unescape(re.search(r'name="review_hash" value="([^"]+)"',test_page).group(1))
   assert 'secondary@example.test' in test_page
   request(admin,second_outbox,{'csrf':token(test_page),'rights':'0','kind':'test','confirm':'1','review_hash':review,'mail_account':'primary'},400)
   request(admin,second_outbox,{'csrf':token(test_page),'rights':'0','kind':'test','confirm':'1','review_hash':review,'mail_account':account},303)
   settings=request(admin,second_settings)
   assert 'Zustellung bestätigen' in settings
   request(admin,second_settings,{'csrf':token(settings),'action':'verify_delivery','confirm':'1','mail_account':account},303)
   reply=request(admin,second_compose+'&validity=44&uid=1')
   assert 'secondary@example.test' in reply and 'Re: Synthetic mail 1' in reply
   assert 'fixture-mailbox' not in reply
   preview=request(admin,second_compose,{'csrf':token(reply),'action':'preview','mail_account':account,'to':'recipient@example.test','subject':'Secondary endpoint preview','body':'Synthetic isolated response','format':'plain','include_signature':'0','in_reply_to':'<fixture-1@example.test>'})
   review=html.unescape(re.search(r'name="review_hash" value="([^"]+)"',preview).group(1))
   assert 'secondary@example.test' in preview and 'Secondary endpoint preview' in preview
   swapped=request(admin,'/admin-mail-compose.php',{'csrf':token(preview),'action':'send','mail_account':'primary','confirm':'1','review_hash':review})
   assert 'Vorschau fehlt' in swapped or 'Vorschau ungültig' in swapped or 'Versand' in swapped
   request(admin,second_compose,{'csrf':token(preview),'action':'send','mail_account':account,'confirm':'1','review_hash':review},303)
   out=request(admin,second_outbox);assert 'Secondary endpoint preview' in out and 'secondary@example.test' in out
   assert 'Secondary endpoint preview' not in request(admin,'/admin-mail.php')
   with closing(sqlite3.connect((account_base/account/'mail-outbox.sqlite').as_uri()+'?mode=ro',uri=True)) as db:
    assert db.execute('select sender,subject from mail_outbound_messages where send_key like "message:%"').fetchall()==[('secondary@example.test','Secondary endpoint preview')]
   assert commands.read_text().count('SMTP accepted secondary')==2
   assert metadata()==primary_snapshot and second_password not in commands.read_text()
   request(editor,second_inbox,status=403)
   print('Multi-account HTTP: explicit selection, settings, separate IMAP import, scoped reply/preview, two synthetic SMTP accepts and receipt identity, cross-account rejection and preserved legacy inbox passed.')
   mode.write_text('rich')
   primary_archive='/admin-mail-inbox.php?folder=archive&mail_account=primary&validity=44&uid=1'
   second_reader=second_inbox+'&validity=44&uid=1'
   # Page opening alone neither fetches IMAP nor embeds a sender resource.
   before=commands.read_bytes()
   first=request(admin,primary_archive);second=request(admin,second_reader)
   assert 'Rich primary' not in first and 'Rich secondary' not in second and commands.read_bytes()==before
   form={'csrf':token(first),'action':'read_full','validity':'44','uid':'1','mail_account':'primary'}
   request(guest,primary_archive,form,303);request(editor,primary_archive,form,403)
   request(admin,primary_archive,{**form,'csrf':'invalid'},403)
   request(admin,second_reader,form,400)
   assert commands.read_bytes()==before,'Denied requests contacted IMAP'
   rich_primary=request(admin,primary_archive,form)
   rich_secondary=request(admin,second_reader,{**form,'csrf':token(second),'mail_account':account})
   for rendered,identity in [(rich_primary,'primary'),(rich_secondary,'secondary')]:
    assert f'Rich {identity} 1' in rendered and 'data:image/png;base64,' in rendered and 'fixture.pdf' in rendered and 'fixture.png' in rendered
    assert 'Übertragungsgröße' in rendered and 'Textversion anzeigen' in rendered and 'Bildvorschau (neuer Tab)' in rendered
    assert 'tracker.invalid' not in rendered and 'window.evil' not in rendered
   assert 'Rich secondary' not in rich_primary and 'Rich primary' not in rich_secondary
   def binary(path,fields):
    with admin.open(url+path,data=urllib.parse.urlencode(fields).encode(),timeout=30) as resp:return resp.read(),resp.headers
   second_form={**form,'csrf':token(rich_secondary),'mail_account':account}
   pdf,headers=binary(second_reader,{**second_form,'action':'download','part_id':'2'})
   assert pdf==b'%PDF-fixture-secondary' and headers['Content-Type']=='application/octet-stream' and headers['Content-Disposition'].startswith('attachment')
   png,headers=binary(second_reader,{**second_form,'action':'preview_image','part_id':'1.2'})
   assert png.startswith(b'\\x89PNG\\r\\n\\x1a\\n') and headers['Content-Type']=='image/png' and "default-src 'none'" in headers['Content-Security-Policy']
   print('Complete mail HTTP: exact account-specific nested HTML/CID, explicit preview/download, metadata, CSRF/guest/editor/account guards, no tracking URLs.')
   if '--browser' in sys.argv:
    from playwright.sync_api import sync_playwright,expect
    with sync_playwright() as pw:
     candidates=[os.environ.get('CMS_TEST_CHROME'),shutil.which('google-chrome'),shutil.which('chromium'),r'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',r'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe']
     executable=next((x for x in candidates if x and Path(x).is_file()),None)
     browser=pw.chromium.launch(headless=True,executable_path=executable)
     page=browser.new_page();external=[]
     def only_local(route):
      if route.request.url.startswith(url+'/'):route.continue_()
      else:external.append(route.request.url);route.abort()
     page.route('**/*',only_local)
     assert page.goto(url+'/login.php').status==200
     page.locator('input[name=login_name]').fill('mail-admin');page.locator('input[name=password]').fill(password)
     page.get_by_role('button',name='Anmelden',exact=True).click()
     for width,height in [(1440,900),(768,1024),(390,844),(320,740)]:
      page.set_viewport_size({'width':width,'height':height})
      for path,identity in [(primary_archive,'primary'),(second_reader,'secondary')]:
       assert page.goto(url+path).status==200
       expect(page.locator('.cms-mail-rich')).to_have_count(0)
       page.get_by_role('button',name='Vollständige Nachricht öffnen').click()
       rich=page.locator('.cms-mail-rich');expect(rich).to_contain_text(f'Rich {identity} 1')
       expect(rich.locator('img')).to_have_count(1)
       expect(rich.locator('img')).to_be_visible()
       assert rich.locator('img').evaluate('(e)=>e.complete&&e.naturalWidth===8'), 'CID image not rendered'
       assert rich.evaluate('(e)=>!e.querySelector("script,iframe,form,a,[style],[srcset]")')
       expect(page.get_by_role('button',name='Bildvorschau (neuer Tab)')).to_be_visible()
       expect(page.get_by_role('button',name='Herunterladen').first).to_be_visible()
       assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+2'),(width,identity,'horizontal overflow')
       assert not page.evaluate('window.evil===true') and not external,external
      print(f'{width}x{height}: real UI rich messages/CID raster in both accounts, no external browser network, no horizontal overflow.')
     browser.close()
  finally:server.terminate();server.wait(timeout=10)
 assert all(secret.encode() not in log.read_bytes() for secret in [mail_password,second_password])
