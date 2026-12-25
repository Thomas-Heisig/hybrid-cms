<?php
declare(strict_types=1);
require_once __DIR__.'/../app/starter.php';
require_once __DIR__.'/../app/git-sync.php';
use function HybridCms\GitSync\{archiveFingerprint,nativeFingerprint,exportSnapshot,verifiedPlan,comparisonPlan,assertEditorialScope};

function expect(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function rejects(callable $fn):void{try{$fn();}catch(Throwable){return;}throw new RuntimeException('Unexpected acceptance');}
$mode=$argv[1];$driver=$argv[2];$transfer=$argv[3];
$base=str_repeat('a',40);$head=str_repeat('b',40);$program=str_repeat('c',40);
starterSetup('Git-Sync-Test',$driver);
$store=starterStorage();
if($mode==='create'){
    $data=['title'=>'Public page','slug'=>'public-page','excerpt'=>'Example','body'=>'First version','type'=>'page','status'=>'published','body_format'=>'plain'];
    $id=$store->save(0,0,$data);
    $initial=\HybridCms\Backup\createZipBackup($store);
    $baseline=archiveFingerprint($initial)['fingerprint'];unlink($initial);
    $store->save($id,1,array_replace($data,['status'=>'draft','body'=>'Private editorial revision']));
    $media=\HybridCms\Media\state($store);
    $image=imagecreatetruecolor(20,20);imagefilledrectangle($image,0,0,19,19,imagecolorallocate($image,70,100,130));
    ob_start();imagepng($image);$png=ob_get_clean();
    \HybridCms\Media\storeBytes($store,$png,'sample.png',['revision'=>$media['revision'],'alt_text'=>'Synthetic image','creator'=>'Test','license'=>'CC0']);
    file_put_contents(starterPrivate().'/private-inbox-test.json','DO_NOT_EXPORT_INBOX_SENTINEL');
    file_put_contents(starterPrivate().'/private-auth-test.json','DO_NOT_EXPORT_AUTH_SENTINEL');
    $manifest=exportSnapshot($store,$base,$baseline,$program);
    $pointer=starterReadJson(starterPrivate().'/git-sync-outbox/current.json');
    $gen=starterPrivate().'/git-sync-outbox/'.$pointer['generation'];
    expect(hash_file('sha256',$gen.'/manifest.json')===$pointer['manifest_sha256'],'Pointer manifest');
    expect($manifest['media_count']>0,'Expected media');
    $plan=verifiedPlan($gen.'/native.zip',$manifest,$base,$baseline,$head,$baseline);
    expect($plan['status']==='online_changed_review'&&$plan['automatically_apply']===false,'Online-only plan');
    expect(comparisonPlan($manifest,$base,$baseline,$head,$manifest['fingerprint'])['status']==='identical','Identical plan');
    expect(comparisonPlan($manifest,$base,$baseline,$head,str_repeat('f',64))['status']==='conflict','Conflict plan');
    $onlyGit=array_replace($manifest,['fingerprint'=>$baseline]);
    expect(comparisonPlan($onlyGit,$base,$baseline,$head,str_repeat('f',64))['status']==='git_changed_only','Git-only plan');
    rejects(fn()=>comparisonPlan($manifest,str_repeat('d',40),$baseline,$head,$baseline));
    rejects(fn()=>verifiedPlan($gen.'/native.zip',array_replace($manifest,['archive_sha256'=>str_repeat('d',64)]),$base,$baseline,$head,$baseline));
    rejects(fn()=>assertEditorialScope(['inbox'=>['PRIVATE_SENTINEL']]));
    rejects(fn()=>assertEditorialScope(['plugin_state'=>[['id'=>1,'state'=>['schema'=>1,'plugins'=>[['secret'=>'PRIVATE_SENTINEL']]]]]]));
    $zip=new ZipArchive();expect($zip->open($gen.'/native.zip')===true,'Open archive');
    $backup=$zip->getFromName('backup.json');
    expect(!str_contains($backup,'DO_NOT_EXPORT_')&&str_contains($backup,'Private editorial revision'),'Privacy, editorial history');
    expect($zip->locateName('private-inbox-test.json')===false&&$zip->locateName('private-auth-test.json')===false,'No private files');
    $native=$transfer.'/native-check';
    mkdir($native,0700);
    expect($zip->extractTo($native),'Extract own validated fixture');
    $zip->close();
    expect(nativeFingerprint($native)['fingerprint']===$manifest['fingerprint'],'Unpacked native fingerprint');
    file_put_contents($native.'/private-extra.json','PRIVATE_SENTINEL');
    rejects(fn()=>nativeFingerprint($native));
    unlink($native.'/private-extra.json');
    if(DIRECTORY_SEPARATOR==='/'&&symlink($native.'/backup.json',$native.'/extra-link')){
        rejects(fn()=>nativeFingerprint($native));
        unlink($native.'/extra-link');
    }
    copy($gen.'/native.zip',$transfer.'/native.zip');
    copy($gen.'/manifest.json',$transfer.'/manifest.json');
    echo "Verified {$driver}: full native package, media hashes, no auth/inbox, conflict/baseline/tamper rejection.\n";
}elseif($mode==='restore'){
    \HybridCms\Backup\importZipBackup($store,$transfer.'/native.zip');
    $archive=\HybridCms\Backup\createZipBackup($store);
    try{
        $manifest=starterReadJson($transfer.'/manifest.json');
        expect(archiveFingerprint($archive)['fingerprint']===$manifest['fingerprint'],'Cross-driver snapshot fingerprint mismatch');
        expect($store->publicPage('public-page')['body']==='First version','Published page changed');
        echo "Verified {$driver}: cross-driver restore and identical semantic fingerprint.\n";
    }finally{unlink($archive);}
}else throw new RuntimeException('Invalid fixture mode');
