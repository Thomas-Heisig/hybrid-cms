<?php
declare(strict_types=1);

require_once __DIR__.'/canonical-editorial-store.php';
require_once __DIR__.'/storage.php';
require_once __DIR__.'/classic-topics.php';

use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use HybridCms\Content\ContentRelation;
use HybridCms\Content\RelationType;

/**
 * Compatibility view for the actual existing HTML renderers. Only the canonical
 * published pin/relationship lane is queried; no native store is delegated to.
 * The view is constructed once per isolated request. Not a cutover or a writer.
 */
final class CanonicalPublicRenderStorage implements StarterStorage
{
    private array $classic=[];
    private array $structured=[];
    private array $classicSlugs=[];
    private array $structuredSlugs=[];
    private array $redirects=[];
    private array $edges=[];
    private array $comments=[];
    private ?\HybridCms\CanonicalEditorialMedia\VerifiedPictures $pictures=null;
    private array $pictureDescriptors=[];
    private ?array $publishedSitePresentation=null;
    private const NEW_ID_OFFSET=1000000000;
    private const SUMMARY=['id','slug','type','title','excerpt','classic_topics','classic_parent_pages','editorial_publication_date'];

    public function __construct(Store $store,private string $siteName,?int $asOf=null,?string $pictureRoot=null,bool $sitePresentation=false)
    {
        $state=$store->backup();
        // Unix timestamp is UTC; both read projections use the same request instant.
        $asOf??=time();
        if($sitePresentation){
            $settings=\HybridCms\CanonicalSitePresentation\published($state);
            if($settings===null)throw new StorageException('Canonical site presentation is not attached.');
            $this->publishedSitePresentation=$settings['website'];$this->siteName=$settings['site_name'];
        }
        if($pictureRoot!==null){
            require_once __DIR__.'/canonical-editorial-pictures.php';
            $this->pictures=new \HybridCms\CanonicalEditorialMedia\VerifiedPictures($store,$pictureRoot,$asOf,
                array_intersect_key($state,array_flip(\HybridCms\CanonicalEditorialMedia\FIELDS)));
        }
        $view=Store::projectPublicSnapshot($state,$asOf);
        $records=array_column($state['records'],null,'id');
        $versions=array_column($state['versions'],null,'id');
        $ids=[];$groups=[];$original=[];
        foreach($view['records'] as $item) {
            $id=$item['id'];$row=$records[$id];$pin=$versions[$item['published_version_id']];
            $f=$item['fields'];$role=$f['role']??'';
            $origin=$row['origin']??null;$family=self::family($role,$origin['namespace']??null);
            if($family===null) continue; // roles requiring their own renderer remain in canonical storage
            $native=$origin!==null&&($origin['namespace']??null)===$family;
            $compat=$native?(int)$origin['id']:self::NEW_ID_OFFSET+$id;
            if($compat<1||($native&&$compat>=self::NEW_ID_OFFSET))throw new StorageException('Compatibility ID outside reviewed range.');
            $ids[$id]=$compat;$groups[$id]=$family;$original[$id]=is_array($pin['origin']??null);
            $payload=$pin['payload'];$ext=$payload['extensions'];
            // Keep the familiar native slug when an original pinned revision shares
            // a slug with a different namespace. Renames use the new canonical slug.
            $slug=$original[$id]?(string)($payload['fields']['slug']??$f['slug']):(string)$f['slug'];
            $date=(string)($pin['metadata']['created_at']??'');
            $base=['id'=>$compat,'type'=>$role,'status'=>'published','slug'=>$slug,'title'=>(string)($f['title']??''),
                'body'=>(string)($f['body']??'')];
            if($family==='classic'){
                $meta=array_intersect_key($ext,array_fill_keys(['published_at','classic_topics','classic_parent_pages','editorial_publication_date',
                    'editorial_custom_type','editorial_custom_fields','editorial_lifecycle','editorial_publish_at','editorial_expires_at','editorial_trashed'],true));
                // Native classic first-publication time is an identity-level date;
                // it is not the latest edit timestamp and must survive later pins.
                $originalDate=$row['migration_origin_record']['current']['extensions']['published_at']??null;
                if(is_string($originalDate))$meta['published_at']=$originalDate;
                $page=$base+['excerpt'=>(string)($f['summary']??''),'body_format'=>(string)($f['format']??'plain')]+$meta+['published_at'=>$date];
                $this->classic[$compat]=$page;
                $this->registerSlug($this->classicSlugs,$slug,$compat);
                $this->registerSlug($this->classicSlugs,(string)$f['slug'],$compat);
            }else{
                $structured=$base+['summary'=>(string)($f['summary']??''),'image'=>(string)($f['image']??''),'target'=>(string)($f['target']??''),
                    'created_at'=>(string)($ext['created_at']??$date),'updated_at'=>(string)($ext['updated_at']??$date),
                    'version'=>(int)($ext['version']??$pin['number']),'published_version_id'=>(int)($pin['origin']['id']??$pin['id'])];
                $this->structured[$compat]=StructuredItem::fromRow($structured);
                $this->registerSlug($this->structuredSlugs,$slug,$compat);
                $this->registerSlug($this->structuredSlugs,(string)$f['slug'],$compat);
            }
        }
        // Historical aliases are namespaced; a retired or private record is never re-resolved by slug.
        foreach($state['legacy_routes'] as $alias){
            $id=$alias['record_id'];$route=$alias['legacy_route'];
            if(!isset($ids[$id]))continue;
            if($groups[$id]==='classic'&&str_starts_with($route,'/index.php?seite=')){
                $this->registerSlug($this->classicSlugs,rawurldecode(substr($route,strlen('/index.php?seite='))),$ids[$id]);
            }elseif($groups[$id]==='structured'&&str_starts_with($route,'/structured.php?slug=')){
                $this->registerSlug($this->structuredSlugs,rawurldecode(substr($route,strlen('/structured.php?slug='))),$ids[$id]);
            }
        }
        foreach($state['legacy_redirects'] as $redirect){
            if(is_string($redirect['old_path']??null)&&is_string($redirect['new_path']??null))$this->redirects[$redirect['old_path']]=$redirect['new_path'];
        }
        $this->projectRelations($view['relations'],$ids,$groups,$original,$state['legacy_routes']);
        foreach(Store::projectCommentsSnapshot($state,$asOf) as $parent=>$comments){
            if(($groups[$parent]??null)==='classic')$this->comments[$ids[$parent]]=array_column($comments,'display');
        }
    }

    private static function family(string $role,?string $origin):?string
    {
        if($role==='project')return $origin==='structured'?'structured':'classic';
        if(in_array($role,['page','post'],true))return 'classic';
        return StructuredType::tryFrom($role)!==null?'structured':null;
    }

    private function registerSlug(array &$map,string $slug,int $id):void
    {
        if(!\HybridCms\CanonicalEditorialMigration\validSlug($slug))throw new StorageException('Invalid canonical render address.');
        if(isset($map[$slug])&&$map[$slug]!==$id)throw new StorageException('Conflicting compatibility address.');
        $map[$slug]=$id;
    }

    private function projectRelations(array $relations,array $ids,array $groups,array $original,array $aliases):void
    {
        $topicKeys=[];
        foreach($aliases as $alias)if(str_starts_with($alias['legacy_route'],'/topics.php?archiv=')){
            $key=substr($alias['legacy_route'],strlen('/topics.php?archiv='));
            if(\HybridCms\ClassicTopics\validKey($key))$topicKeys[$alias['record_id']]=$key;
        }
        // Subsequent canonical publications derive assignments from canonical edges.
        // Original pinned revisions retain exact historical classification/fallback semantics.
        foreach($groups as $global=>$group)if($group==='classic'&&!$original[$global]){
            $this->classic[$ids[$global]]['classic_parent_pages']=[];
            $this->classic[$ids[$global]]['classic_topics']=['primary'=>null,'secondary'=>[]];
        }
        $seen=[];
        foreach($relations as $r){
            $a=$r['source_id'];$b=$r['target_id'];$relation=RelationType::tryFrom($r['relation']);
            if($relation===null||!isset($ids[$a]))continue;
            if(($groups[$a]??null)==='classic'&&!$original[$a]){
                $page=&$this->classic[$ids[$a]];
                if($relation===RelationType::partOf&&($groups[$b]??null)==='classic'&&$this->classic[$ids[$b]]['type']==='page'){
                    $page['classic_parent_pages'][]=$ids[$b];
                }elseif($relation===RelationType::belongsTo){
                    $key=$topicKeys[$b]??null;
                    if($key===null&&($groups[$b]??null)==='structured'&&$this->structured[$ids[$b]]->type===StructuredType::topic)$key='topic-'.$ids[$b];
                    if($key!==null){
                        $selection=&$page['classic_topics'];
                        if(($r['detail']??'')==='primary'&&$selection['primary']===null)$selection['primary']=$key;
                        elseif(!in_array($key,$selection['secondary'],true)&&$selection['primary']!==$key)$selection['secondary'][]=$key;
                        unset($selection);
                    }
                }
                unset($page);
            }
            if(($groups[$a]??null)!=='structured'||($groups[$b]??null)!=='structured')continue;
            $key=$ids[$a].':'.$relation->value.':'.$ids[$b];
            if(isset($seen[$key]))continue;$seen[$key]=true;
            $this->edges[]=new ContentRelation($ids[$a],$relation,$ids[$b]);
        }
    }

    public function name():string{return $this->siteName;}
    public function publicWebsiteSettings():?array{return $this->publishedSitePresentation;}
    public function passwordVersion():string{return '';}
    private function requirePublic(bool $public):void
    {if(!$public)throw new StorageException('Protected reads unavailable in canonical public renderer.');}
    public function contents(bool $public):array
    {
        $this->requirePublic($public);$rows=array_values($this->classic);
        usort($rows,static fn(array $a,array $b):int=>strcmp($b['published_at'],$a['published_at'])?:$b['id']<=>$a['id']);
        return array_map(static fn(array $r):array=>array_intersect_key($r,array_flip(['slug','title','excerpt'])),array_slice($rows,0,50));
    }
    public function publicPage(string $slug):?array{return $this->classic[$this->classicSlugs[$slug]??0]??null;}
    public function publicContentSummary(int $id):?array
    {return isset($this->classic[$id])?array_intersect_key($this->classic[$id],array_flip(self::SUMMARY)):null;}
    public function publicContentWindow(int $after,int $limit,?string $type):array
    {
        starterAssertPublicWindow($after,$limit,$type);$rows=$this->classic;ksort($rows,SORT_NUMERIC);$out=[];
        foreach($rows as $id=>$row){
            if($id<=$after||($type!==null&&$row['type']!==$type))continue;
            $out[]=$this->publicContentSummary($id);if(count($out)===$limit)break;
        }
        return $out;
    }
    public function structuredItems(bool $public,?StructuredType $type=null):array
    {
        $this->requirePublic($public);$out=array_values(array_filter($this->structured,static fn(StructuredItem $item):bool=>$type===null||$item->type===$type));
        usort($out,static fn(StructuredItem $a,StructuredItem $b):int=>strcmp($b->updatedAt,$a->updatedAt)?:$b->id<=>$a->id);
        return $out;
    }
    public function structuredItem(int $id,bool $public):?StructuredItem
    {$this->requirePublic($public);return $this->structured[$id]??null;}
    public function structuredItemBySlug(string $slug,bool $public):?StructuredItem
    {$this->requirePublic($public);return $this->structured[$this->structuredSlugs[$slug]??0]??null;}
    public function structuredRelations(int $id,bool $incoming=false,bool $public=false):array
    {$this->requirePublic($public);return array_values(array_filter($this->edges,static fn(ContentRelation $r):bool=>($incoming?$r->targetId:$r->sourceId)===$id));}
    public function structuredVersioningReady():bool{return true;}
    public function redirectExists(string $requestPath):bool{return isset($this->redirects[\HybridCms\Redirects\sourceKey($requestPath)]);}
    public function resolveRedirect(string $requestPath):?array
    {
        $path=\HybridCms\Redirects\sourceKey($requestPath);$target=$this->redirects[$path]??null;
        $slug=$target!==null?\HybridCms\Redirects\targetSlug($target):null;
        if($slug===null||$path===\HybridCms\Redirects\oldPathForSlug($slug)||$this->publicPage($slug)===null)return null;
        return ['target'=>\HybridCms\Redirects\newPathForSlug($slug),'status'=>301];
    }
    /** Comments are already scoped to a published article; no private record lookup. */
    public function publicArchiveComments(string $slug):array
    {return $this->comments[$this->classicSlugs[$slug]??0]??[];}
    // Binary availability is not yet a verified canonical capability. All media
    // references render as unavailable rather than emitting downloadable URLs.
    /** Dedicated picture projection; never expose or delegate native mediaState. */
    public function publicPictureMetadata(int $id):?array
    {
        if(!array_key_exists($id,$this->pictureDescriptors))$this->pictureDescriptors[$id]=$this->pictures?->descriptor($id);
        return $this->pictureDescriptors[$id];
    }

    public function mediaState():?array{return ['schema'=>1,'revision'=>0,'next_id'=>1,'next_version_id'=>1,'items'=>[],'versions'=>[]];}
    public function pluginState():?array{return null;}
    public function optionalCalculatorState():?array{return null;}

    public function copySwitchAuthenticationTo(StarterStorage $target): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function initializeSwitchAuthentication(string $hash, int $failures, int $lockedUntil): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function setPassword(string $hash): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function attemptLogin(string $password): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function editorContents(): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function editorPage(int $id): ?array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function save(int $id, int $version, array $input, string $actor = 'admin'): int { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function createNewContentDrafts(array $proposals, array $topicAssignments = []): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function migrateStructured(): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function migrateStructuredVersions(): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function listStructuredVersions(int $id): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function getStructuredVersion(int $id, int $versionId): ?array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function restoreStructuredAsDraft(int $id, int $versionId, int $expectedVersion): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function migrateVersions(): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function listVersions(int $contentId): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function getVersion(int $contentId, int $versionId): ?array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function restoreAsDraft(int $contentId, int $versionId, string $userId, int $expectedVersion): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function permanentlyDeleteClassic(int $contentId, int $expectedVersion): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function permanentlyDeleteStructured(int $contentId, int $expectedVersion): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function listRedirects(): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function getRedirect(int $id): ?array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function saveRedirect(int $id, array $input): int { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function deleteRedirect(int $id): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function ensureSlugRedirect(string $oldSlug, string $newSlug): bool { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function importRedirectCsv(string $csv): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function migrateRedirects(): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function exportSnapshot(): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function restoreSnapshot(array $backup, array $options): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function backupStatus(): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function backupStorageName(): string { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function migrateCalculators(): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function calculatorState(): array { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function saveCalculatorState(int $expectedRevision, array $definitions): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function migrateMedia(): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function saveMediaState(int $expectedRevision, array $state): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function readMediaUpload(array $file, int $limit): string { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function readMediaFile(string $relative): string { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function mediaFileSize(string $relative): int { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function writeMediaFile(string $relative, string $bytes, bool $allowExisting = false): bool { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function deleteMediaFile(string $relative): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function deleteMediaFiles(string $key): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function initializePluginState(array $state): bool { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
    public function savePluginState(array $state): void { throw new StorageException('Canonical render blocked method: '.__FUNCTION__); }
}

/** A second explicit fixture flag chooses real renderer instead of the earlier diagnostic HTML. */
function canonicalRealRenderRequested():bool
{
    $flag=getenv('CMS_CANONICAL_REAL_RENDER_TEST');
    if($flag===false)return false;
    if($flag!=='1'||!canonicalTestGuard()||!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)
        ||!in_array($_SERVER['SCRIPT_NAME']??'',['/index.php','/structured.php'],true)){
        http_response_code(503);exit('Die isolierte öffentliche Renderprüfung ist nicht freigegeben.');
    }
    return true;
}

/** Only an authenticated empty test-installation marker permits selecting the canonical public reader. */
/** Additional explicitly isolated published site-settings mode. */
function canonicalSitePresentationMode():bool
{
    $flag=getenv('CMS_CANONICAL_SITE_PRESENTATION_TEST');
    if($flag===false)return false;
    if($flag!=='1'||getenv('CMS_CANONICAL_REAL_RENDER_TEST')!=='1'||!canonicalTestGuard()){
        http_response_code(503);exit;
    }
    return true;
}

function canonicalActivateRealPublicRender(StarterStorage $native):void
{
    if(!canonicalRealRenderRequested())throw new LogicException('Canonical render fixture not enabled.');
    $context=canonicalTestContext($native);
    require_once __DIR__.'/canonical-picture-http.php';
    $pictureRoot=canonicalPictureMode()?canonicalPictureRoot():null;
    canonicalRenderStorage(new CanonicalPublicRenderStorage($context['store'],$native->name(),null,$pictureRoot,canonicalSitePresentationMode()));
    canonicalRenderOutputBoundary();
    \HybridCms\PublicReads\Snapshot::forRequest(false,$_SERVER['REQUEST_METHOD']??null,$_SERVER['SCRIPT_NAME']??null);
    if(function_exists('hybridCmsSiteGuardPublicRoute'))hybridCmsSiteGuardPublicRoute();
}

function canonicalRenderStorage(?CanonicalPublicRenderStorage $set=null):?CanonicalPublicRenderStorage
{
    static $reader=null;
    if($set!==null){
        if(!canonicalRealRenderRequested()||$reader!==null)throw new LogicException('Canonical render reader selection is invalid.');
        $reader=$set;
    }
    return $reader;
}

/** Do not send partially rendered private/test output if an unsupported path fails. */
function canonicalRenderOutputBoundary(bool $abort=false):void
{
    static $depth=null;
    if($abort){
        if($depth===null)return;
        while(ob_get_level()>$depth)ob_end_clean();
        $depth=null;return;
    }
    if($depth!==null)throw new LogicException('Canonical render output boundary already active.');
    $depth=ob_get_level();ob_start();
    register_shutdown_function(static function():void{
        $last=error_get_last();
        if($last!==null&&in_array($last['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)){
            canonicalRenderOutputBoundary(true);
            if(!headers_sent()){
                http_response_code(503);header('Content-Type: text/plain; charset=UTF-8');header('X-Robots-Tag: noindex, nofollow');
                echo 'Die isolierte Renderprüfung ist nicht verfügbar.';
            }
        }
    });
}
function canonicalRenderAbort():void
{
    if(canonicalRenderStorage()!==null)canonicalRenderOutputBoundary(true);
}
