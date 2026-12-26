<?php
declare(strict_types=1);

namespace HybridCms\CanonicalSitePresentation;

require_once __DIR__.'/canonical-editorial-migration.php';
use InvalidArgumentException;
use LogicException;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;

const KEY='site_presentation';
const GROUPS=[
    'navigation.primary'=>['navigation','primary'],
    'navigation.modern-extra'=>['navigation','modern_extra'],
    'footer.links'=>['footer','links'],
    'home.main-sections'=>['home','main_sections'],
    'home.archive-sections'=>['home','archive_sections'],
    'home.discovery'=>['home','discovery'],
];
final class NoChange extends \RuntimeException {}

/** Trusted service boundary: role/authentication must come from the server,
 * never an HTTP field. No settings mutation endpoint is registered by this module.
 */
final class OwnerAccess
{
    private function __construct(public readonly string $actor){}
    public static function fromVerifiedSession(bool $authenticated,string $role,string $actor):self
    {
        if(!$authenticated||$role!=='owner'||trim($actor)===''||strlen($actor)>180||preg_match('/[\x00-\x1F\x7F]/',$actor))
            throw new InvalidArgumentException('Verified owner access required for site settings.');
        return new self($actor);
    }
}
function requireFact(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);}
function digest(array $value):string{return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));}
function name(mixed $value):string
{
    if(!is_string($value)||trim($value)===''||strlen($value)>120||!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x1F\x7F]/u',$value)!==0)
        throw new InvalidArgumentException('Invalid site presentation name.');
    return $value;
}
function row(string $group,mixed $entry,array $records,array $aliases):void
{
    requireFact(is_array($entry)&&array_diff(array_keys($entry),['entry_id','source','reference'])===[],'Invalid settings entry.');
    $source=$entry['source']??null;$ref=$entry['reference']??null;
    requireFact(is_array($source)&&is_array($ref)&&array_diff(array_keys($source),['target','label','description','image_media_id'])===[]
        &&is_string($source['target']??null)&&is_string($source['label']??null)&&trim($source['label'])!==''&&strlen($source['label'])<=400
        &&mb_check_encoding($source['label'],'UTF-8')&&preg_match('/[\x00-\x1F\x7F]/u',$source['label'])===0
        &&(!array_key_exists('description',$source)||(is_string($source['description'])&&strlen($source['description'])<=2000&&mb_check_encoding($source['description'],'UTF-8')))
        &&(!isset($source['image_media_id'])||(is_int($source['image_media_id'])&&$source['image_media_id']>0))
        &&($entry['entry_id']??null)===hash('sha256',$group."\0".$source['target']),'Invalid settings source row.');
    if(preg_match('/\Apage:([a-z0-9]+(?:-[a-z0-9]+)*)\z/D',$source['target'],$m)===1){
        $id=$ref['canonical_id']??null;$native=$ref['native_id']??null;$record=is_int($id)?($records[$id]??null):null;
        requireFact(array_diff(array_keys($ref),['kind','canonical_id','native_id'])===[]&&($ref['kind']??null)==='page'
            &&is_array($record)&&is_int($native)&&($record['origin']['namespace']??null)==='classic'&&($record['origin']['id']??null)===$native
            &&(($aliases['/index.php?seite='.$m[1]]??null)===$id||($record['origin_slug']??null)===$m[1]),'Settings page reference identity differs.');
    }elseif(preg_match('/\Aroute:([a-z][a-z0-9-]{0,80})\z/D',$source['target'],$m)===1){
        requireFact(array_diff(array_keys($ref),['kind','key'])===[]&&($ref['kind']??null)==='route'&&($ref['key']??null)===$m[1],'Invalid settings route reference.');
    }else throw new LogicException('Unsupported settings target; reviewed internal references only.');
}
function validateValue(array $v,array $state):void
{
    requireFact(array_diff(array_keys($v),['site_name','groups','skeleton'])===[]&&is_array($v['groups']??null)&&is_array($v['skeleton']??null)
        &&array_keys($v['groups'])===array_keys(GROUPS),'Invalid site settings value.');
    name($v['site_name']??null);
    $s=$v['skeleton'];
    requireFact(array_diff(array_keys($s),['schema','route_pages','navigation','footer','home'])===[]
        &&($s['schema']??null)===1&&(!array_key_exists('route_pages',$s)||is_array($s['route_pages']))&&($s['navigation']??null)===[]
        &&is_array($s['footer']??null)&&array_diff(array_keys($s['footer']),['note'])===[]
        &&is_array($s['home']??null)&&array_diff(array_keys($s['home']),['copy','hero_slides'])===[]
        &&strlen(json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))<=65536,'Invalid site settings skeleton.');
    $records=array_column($state['records'],null,'id');$aliases=array_column($state['legacy_routes'],'record_id','legacy_route');
    foreach($v['groups'] as $group=>$entries){
        requireFact(is_array($entries)&&array_is_list($entries)&&count($entries)<=100,'Invalid site settings group.');
        $seen=[];foreach($entries as $entry){row($group,$entry,$records,$aliases);
            requireFact(!isset($seen[$entry['entry_id']]),'Duplicate site settings entry.');$seen[$entry['entry_id']]=true;
        }
    }
}
function sameRows(array $a,array $b):bool
{
    if(!sameSemantic($a['skeleton'],$b['skeleton']))return false;
    foreach(GROUPS as $group=>$_){
        $left=array_column($a['groups'][$group],null,'entry_id');$right=array_column($b['groups'][$group],null,'entry_id');
        if(!sameSemantic($left,$right))return false;
    }
    return true;
}
function validateState(array $state):void
{
    if(!array_key_exists(KEY,$state))return;
    $s=$state[KEY];
    requireFact(is_array($s)&&array_diff(array_keys($s),['format','source_digest','working_id','published_id','next_id','versions'])===[]
        &&($s['format']??null)==='canonical-site-presentation-v1'&&is_array($s['versions']??null)&&array_is_list($s['versions'])
        &&count($s['versions'])>=1&&count($s['versions'])<=10000,'Invalid site settings revision container.');
    $initial=$s['versions'][0]['value']??null;requireFact(is_array($initial)&&($s['source_digest']??null)===digest($initial),'Site settings source witness differs.');
    $versions=[];$previous=null;$lastPublished=1;
    foreach($s['versions'] as $i=>$v){
        requireFact(is_array($v)&&array_diff(array_keys($v),['id','event','actor','created_at','value'])===[]
            &&($v['id']??null)===$i+1&&is_array($v['value']??null)&&is_string($v['actor']??null)&&trim($v['actor'])!==''&&strlen($v['actor'])<=180
            &&is_string($v['created_at']??null)&&strlen($v['created_at'])<=40
            &&($i===0?($v['event']??null)==='migration':in_array($v['event']??null,['draft_saved','published'],true)),'Invalid site settings revision.');
        validateValue($v['value'],$state);
        requireFact(sameRows($initial,$v['value']),'Site settings source rows or skeleton changed outside reviewed reorder scope.');
        if(($v['event']??null)==='published'){
            requireFact(is_array($previous)&&sameSemantic($previous['value'],$v['value']),'Settings publication differs from working revision.');$lastPublished=$v['id'];
        }
        $versions[$v['id']]=$v;$previous=$v;
    }
    $last=count($versions);$pub=$s['published_id']??null;
    requireFact(($s['working_id']??null)===$last&&($s['next_id']??null)===$last+1&&is_int($pub)&&isset($versions[$pub])
        &&$pub===$lastPublished&&in_array($versions[$pub]['event'],['migration','published'],true)
        &&($versions[$last]['event']!=='published'||$pub===$last),'Invalid site settings pointer.');
}
function assertTransition(array $old,array $next):void
{
    if(!array_key_exists(KEY,$old)&&!array_key_exists(KEY,$next))return;
    requireFact(array_key_exists(KEY,$old)&&array_key_exists(KEY,$next),'Site settings can only be attached to a fresh restore.');
    $a=$old[KEY];$b=$next[KEY];if($a===$b)return;
    validateState($next);
    requireFact($a['source_digest']===$b['source_digest']&&count($b['versions'])===count($a['versions'])+1
        &&array_slice($b['versions'],0,count($a['versions']))===$a['versions'],'Site settings history is immutable.');
    $last=end($b['versions']);$event=$last['event'];
    requireFact(($event==='draft_saved'&&$b['published_id']===$a['published_id'])
        ||($event==='published'&&$b['published_id']===$b['working_id']),'Invalid site settings publication transition.');
}
/** Pure source attachment, only for a new isolated canonical restore. */
function attach(array $state,string $siteName,array $website,array $inventoryEntries,string $date):array
{
    requireFact(!array_key_exists(KEY,$state),'Site settings already attached.');
    $skeleton=$website;$groups=[];
    foreach(GROUPS as $group=>[$section,$field]){
        $raw=$website[$section][$field]??null;$entries=$inventoryEntries[$group]??null;
        requireFact(is_array($raw)&&is_array($entries)&&array_is_list($raw)&&array_is_list($entries)&&sameSemantic($raw,array_column($entries,'source')),'Exact site settings row inventory differs.');
        $groups[$group]=[];
        foreach($entries as $entry){
            $source=$entry['source'];$target=$entry['target'];
            if(($target['kind']??null)==='page'){
                requireFact(is_int($target['canonical_id']??null)&&is_int($target['native_id']??null),'Unresolved site settings page identity.');
                $ref=['kind'=>'page','canonical_id'=>$target['canonical_id'],'native_id'=>$target['native_id']];
            }elseif(($target['kind']??null)==='route'){
                requireFact(in_array($target['status']??null,['registered','unavailable'],true),'Unreviewed site settings route.');
                $ref=['kind'=>'route','key'=>substr($source['target'],6)];
            }else throw new LogicException('Unsupported reviewed site settings target.');
            $groups[$group][]=['entry_id'=>$entry['entry_id'],'source'=>$source,'reference'=>$ref];
        }
        unset($skeleton[$section][$field]);
    }
    $value=['site_name'=>name($siteName),'groups'=>$groups,'skeleton'=>$skeleton];
    $state[KEY]=['format'=>'canonical-site-presentation-v1','source_digest'=>digest($value),'working_id'=>1,'published_id'=>1,'next_id'=>2,
        'versions'=>[['id'=>1,'event'=>'migration','actor'=>'reviewed source migration','created_at'=>$date,'value'=>$value]]];
    validateState($state);
    requireFact(sameSemantic(configuration($value),$website),'Reconstructed source settings differ.');
    return $state;
}
function configuration(array $value):array
{
    $website=$value['skeleton'];
    foreach(GROUPS as $group=>[$section,$field])$website[$section][$field]=array_column($value['groups'][$group],'source');
    return $website;
}
function published(array $state):?array
{
    if(!array_key_exists(KEY,$state))return null;
    validateState($state);$s=$state[KEY];$v=$s['versions'][$s['published_id']-1]['value'];
    return ['site_name'=>$v['site_name'],'website'=>configuration($v)];
}
function reordered(array $value,array $orders,?string $siteName):array
{
    if(array_diff(array_keys($orders),array_keys(GROUPS))!==[])throw new InvalidArgumentException('Unknown settings order group.');
    foreach($orders as $group=>$order){
        $byId=array_column($value['groups'][$group],null,'entry_id');
        if(!is_array($order)||!array_is_list($order)||count($order)!==count($byId)
            ||count(array_filter($order,'is_string'))!==count($order)||count(array_unique($order,SORT_STRING))!==count($order))
            throw new InvalidArgumentException('Order must be an exact permutation.');
        $rows=[];foreach($order as $id){if(!isset($byId[$id]))throw new InvalidArgumentException('Unknown settings entry.');$rows[]=$byId[$id];}
        $value['groups'][$group]=$rows;
    }
    if($siteName!==null)$value['site_name']=name($siteName);
    return $value;
}
