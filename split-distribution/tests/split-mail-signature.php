<?php
declare(strict_types=1);
$project=dirname(__DIR__); $root=sys_get_temp_dir().'/cms-mail-fixture-'.bin2hex(random_bytes(6));
function mailExpect(bool $ok,string $why): void {if(!$ok)throw new RuntimeException($why);}
function mailReject(callable $fn):void {try{$fn();}catch(InvalidArgumentException|SplitRuntimeException){return;}throw new RuntimeException('Unexpected acceptance');}
function mailCommand(array $cmd):void {$p=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);mailExpect(proc_close($p)===0,$out.$err);}
function mailRemove(string $path):void {if(is_dir($path)&&!is_link($path)){foreach(new FilesystemIterator($path) as $entry)mailRemove($entry->getPathname());rmdir($path);}else unlink($path);}
mkdir($root.'/private/state',0700,true);mkdir($root.'/content-data/site-config',0700,true);
try {
    file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'mail-test','site_key'=>'mail-test','site_name'=>'Mail Test','language'=>'de','public_base_url'=>'https://www.example.test/']));
    mailCommand([PHP_BINARY,$project.'/core/bin/initialize-split-databases.php',$root]);
    putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
    mailCommand([PHP_BINARY,$project.'/core/bin/initialize-site.php']);mailCommand([PHP_BINARY,$project.'/core/bin/bootstrap-admin.php','mail-admin','Mail Admin']);
    require_once $project.'/core/app/split-mail.php';
    $cms=splitCmsDatabase();$actor=(string)$cms->query('SELECT user_id FROM cms_users LIMIT 1')->fetchColumn();
    require_once $project.'/core/app/split-mail-compose.php';
    require_once $project.'/core/app/split-mail-mime.php';
    mailExpect(!splitMailSignatureSettings()['enabled'],'Missing signature must not alter messages');
    $settings=['enabled'=>'1','format'=>'paper','closing'=>'Viele Grüße','name'=>'Fixture Name','organization'=>'Example.org','email'=>'info@example.test','website'=>'https://www.example.test/'];
    mailReject(fn()=>splitMailSignatureSave($settings,str_repeat('0',32)));
    mailReject(fn()=>splitMailSignatureSave(array_replace($settings,['website'=>'https://evil.test/']),$actor));
    mailReject(fn()=>splitMailSignatureSave(array_replace($settings,['name'=>"Name\r\nInjected"]),$actor));
    splitMailSignatureSave($settings,$actor);
    $signature=splitMailSignatureSettings();mailExpect($signature['enabled']&&str_contains(splitMailSignatureText($signature),'Fixture Name • Example.org'),'Signature save/readback');
    $config=['schema'=>1,'transport'=>'php_mail','enabled'=>true,'verified_delivery'=>false,'from'=>'redaktion@example.test','test_recipient'=>'probe@another.test'];
    $message=['to'=>'a@example.test','subject'=>'Brief','body'=>"Hallo <script>alert(1)</script>\nZeile 2",'format'=>'paper','include_signature'=>'1','quoted_body'=>"> Ursprüngliche Nachricht","in_reply_to"=>''];
    $draft=splitMailComposeDraft($config,$message,str_repeat('a',32));
    mailExpect(str_contains($draft['body'],"Zeile 2\n\nViele Grüße\nFixture Name • Example.org")&&str_ends_with($draft['body'],"\n\n> Ursprüngliche Nachricht"),'Signature position and reply quote');
    $review=splitMailComposeDraft($config,$draft,str_repeat('a',32));mailExpect($review===$draft,'Preview reconstruction duplicated/changed signature');
    $html=splitMailPaperHtml($draft);mailExpect(str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>')&&!str_contains($html,'<img')&&str_contains($html,'Fixture Name'),'Escaped HTML');
    $mime=splitMailMime($draft);mailExpect(str_starts_with($mime['headers']['Content-Type'],'multipart/alternative'),'Missing plain/html alternative');
    $raw='Content-Type: '.$mime['headers']['Content-Type']."\r\n\r\n".$mime['body'];$parsed=splitMailMimeParse($raw);mailExpect($parsed['text']===$draft['body'],'Plain fallback differs from reviewed body');
    preg_match_all('/Content-Transfer-Encoding: base64\r\n\r\n([a-zA-Z0-9+\/=\r\n]+)/',$mime['body'],$mimeParts);
    mailExpect(count($mimeParts[1])===2&&base64_decode($mimeParts[1][1])===$html,'HTML alternative differs from safe preview');
    $plain=splitMailComposeDraft($config,array_replace($message,['include_signature'=>'0','format'=>'plain']),str_repeat('b',32));
    mailExpect(!str_contains($plain['body'],'Fixture Name')&&splitMailMime($plain)['headers']['Content-Type']==='text/plain; charset=UTF-8','Plain/no-signature option');
    $oldRights=['kind'=>'thanks','body'=>'User approved exact text'];$rightsMime=splitMailMime($oldRights);mailExpect($rightsMime['headers']['Content-Type']==='text/plain; charset=UTF-8'&&base64_decode($rightsMime['body'])===$oldRights['body'],'Rights draft modified');
    splitMailSignatureSave(array_replace($settings,['name'=>'Changed']),$actor);$changed=splitMailComposeDraft($config,$draft,str_repeat('a',32));mailExpect($changed['review_hash']!==$draft['review_hash'],'Changed signature should invalidate reviewed draft');
    echo "Mail signature, safe paper rendering and exact preview tests passed (no mail sent).\n";
} finally {putenv('CMS_INSTANCE_ROOT');putenv('CMS_BOOTSTRAP_PASSWORD');if(PHP_OS_FAMILY!=='Windows')mailRemove($root);}