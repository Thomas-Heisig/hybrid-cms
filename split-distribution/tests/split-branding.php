<?php
declare(strict_types=1);
// Synthetic isolated projection; no production site, media files, or credentials.
class SplitRuntimeException extends RuntimeException {}
function splitSiteConfig(): array { return ['site_id'=>'brand-test','language'=>'de']; }
function splitRuntimeRoot(): string { return $GLOBALS['fixture']; }
function splitCmsDatabase(): PDO { static $pdo; return $pdo ??= new PDO('sqlite::memory:'); }
function splitAssertAdminActor(PDO $db,string $site,string $actor): void {
    if ($actor !== 'admin') throw new InvalidArgumentException('Admin required');
}
function splitRecordAudit(...$args): void {}
function splitPublishedPages(?array $contentIds=null): array {
    $record = ['content_id'=>str_repeat('a',32), 'public_media'=>[
        ['media_id'=>str_repeat('b',32),'file_id'=>str_repeat('c',64),'creator'=>'Test & Co','license'=>'CC BY 4.0']]];
    return $contentIds === null || in_array($record['content_id'],$contentIds,true) ? [$record] : [];
}
function h(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
require dirname(__DIR__).'/core/app/split-website-elements.php';
function expect(bool $value,string $message): void { if (!$value) throw new RuntimeException($message); }
function rejects(callable $run): void {
    try { $run(); } catch(InvalidArgumentException $e) { return; }
    throw new RuntimeException('Invalid input accepted');
}
$fixture = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms-brand-test-'.bin2hex(random_bytes(6));
$configDir = $fixture.'/content-data/site-config';
$stateDir = $fixture.'/private/state';
mkdir($configDir,0700,true);
mkdir($stateDir,0700,true);
$path = $configDir.'/website-elements.json';
try {
    $legacy = ['schema_version'=>1,'site_id'=>'brand-test','enabled'=>false,'navigation'=>[],'footer_links'=>[],'footer_note'=>''];
    file_put_contents($path,json_encode($legacy,JSON_THROW_ON_ERROR));
    $baseline = splitWebsiteElements();
    expect(!$baseline['branding']['enabled'] && !$baseline['public_llms_index'], 'Legacy opt-in default not safe');
    $revision = splitWebsiteElementsRevision($baseline);
    $brand = array_replace(splitWebsiteBrandingDefaults(),[
        'enabled'=>true,'name'=>'Test & Company','claim'=>'A < B','email'=>'contact@example.org',
        'phone'=>'+49 123 456','address'=>'Teststraße 1',
        'social_links'=>[['label'=>'Profile & News','url'=>'https://example.org/profile']],
        'default_image'=>str_repeat('a',32).':'.str_repeat('b',32)
    ]);
    foreach (['http://example.org/a','https://user@example.org/path','https://example.org/a?utm_source=a',
        'javascript:alert(1)','https://127.0.0.1/a','https://example.org/a#fragment'] as $url) {
        $mutated = $brand; $mutated['social_links'][0]['url']=$url;
        rejects(fn()=>splitWebsiteBrandingValidate($mutated));
    }
    $updated = $baseline; $updated['branding']=$brand; $updated['public_llms_index']=true;
    rejects(fn()=>splitSaveWebsiteElements($updated,$revision,'editor'));
    $wrong = $updated; $wrong['branding']['default_image']=str_repeat('d',32).':'.str_repeat('e',32);
    rejects(fn()=>splitSaveWebsiteElements($wrong,$revision,'admin'));
    splitSaveWebsiteElements($updated,$revision,'admin');
    rejects(fn()=>splitSaveWebsiteElements($updated,$revision,'admin'));
    $saved=splitWebsiteElements();
    expect($saved['branding']===$brand && $saved['public_llms_index'] && !$saved['enabled'], 'Brand save or independent opt-in failed');
    expect($saved['site_id']==='brand-test' && splitWebsiteDisplayName('Original')==='Test & Company','Display override failed');
    $footer=splitWebsiteBrandFooter();
    expect(str_contains($footer,'Profile &amp; News') && str_contains($footer,'rel="noopener noreferrer"')
        && str_contains($footer,'mailto:contact@example.org') && str_contains($footer,'tel:+49123456')
        && !str_contains($footer,'<iframe'), 'Accessible escaped contact/social links failed');
    expect(str_contains(splitWebsiteDefaultImageHtml(),'Test &amp; Co · CC BY 4.0')
        && str_contains(splitWebsiteDefaultImageHtml(),'Website-Illustration'),'Rights source or default image missing');
    $disabled=$saved; $disabled['branding']['enabled']=false;
    splitSaveWebsiteElements($disabled,splitWebsiteElementsRevision($saved),'admin');
    expect(!splitWebsiteElements()['branding']['enabled'],'Disabling lost data');
    echo "Website branding: validation, legacy migration, role, revision, safe media and opt-in passed\n";
} finally {
    foreach ([$path,$stateDir.'/.website-elements.lock'] as $file) if (is_file($file)) unlink($file);
    $historyDir = $stateDir . '/design-history';
    if (is_dir($historyDir) && !is_link($historyDir)) {
        foreach (new FilesystemIterator($historyDir, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isFile() && !$entry->isLink() && preg_match('/^website-elements-[0-9-]+-[a-f0-9]{24}\\.json$/D', $entry->getFilename())) unlink($entry->getPathname());
        }
        rmdir($historyDir);
    }
    foreach ([$configDir,$fixture.'/content-data',$stateDir,$fixture.'/private',$fixture] as $dir) rmdir($dir);
}
