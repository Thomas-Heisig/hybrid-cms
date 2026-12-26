<?php
declare(strict_types=1);

namespace HybridCms\CanonicalPresentation;

require_once __DIR__.'/canonical-editorial-store.php';

use HybridCms\CanonicalEditorialStore\Store;
use InvalidArgumentException;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;

/** Pure per-snapshot proposal, not a persisted settings table or editor. */
final class PresentationReader
{
    private array $records;
    private array $versions;
    private array $public;
    private array $routes = [];
    private array $legacy = [];
    private array $originAddresses = [];

    /**
     * @param array $routeRegistry deployment-owned route definitions; no route
     * is created by editorial input. The caller supplies public availability.
     */
    public function __construct(array $state,int $asOf,array $routeRegistry)
    {
        $this->records=array_column($state['records'],null,'id');
        $this->versions=array_column($state['versions'],null,'id');
        $this->public=array_column(Store::projectPublicSnapshot($state,$asOf)['records'],null,'id');
        // Private drafts deliberately have no public route alias. Their exact
        // retained native origin slug is useful only for the private inventory.
        foreach($this->records as $id=>$row){
            $slug=$row['origin_slug']??null;
            if(($row['origin']['namespace']??null)==='classic'&&is_string($slug)
                &&preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug)===1){
                $this->originAddresses[$slug][$id]=true;
            }
        }
        foreach($state['legacy_routes'] as $alias){
            if(str_starts_with($alias['legacy_route'],'/index.php?seite=')){
                $this->legacy[$alias['legacy_route']][$alias['record_id']]=true;
            }
        }
        foreach($routeRegistry as $key=>$route){
            if(!is_string($key)||preg_match('/\A[a-z][a-z0-9-]{0,80}\z/D',$key)!==1
                ||!is_array($route)||array_diff(array_keys($route),['href','available','access'])!==[]
                ||!is_string($route['href']??null)||strlen($route['href'])>200
                ||preg_match('~\A[a-z][a-z0-9-]*(?:\.php)?(?:\?[a-zA-Z0-9_=&%+.-]+)?\z~D',$route['href'])!==1
                ||!is_bool($route['available']??null)
                ||!in_array($route['access']??null,['public','authentication_link'],true)){
                throw new InvalidArgumentException('Invalid reviewed route registry.');
            }
            $this->routes[$key]=$route;
        }
    }

    /** Exact historical address only; do not infer a record from a same-name topic. */
    public function identity(string $slug,array $roles=['page']):array
    {
        if(preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug)!==1||strlen($slug)>100){
            throw new InvalidArgumentException('Invalid classic address.');
        }
        $route='/index.php?seite='.$slug;
        $ids=array_keys(($this->legacy[$route]??[])+($this->originAddresses[$slug]??[]));
        if(count($ids)!==1)return ['status'=>$ids===[]?'unresolved':'ambiguous','canonical_id'=>null,'native_id'=>null,'href'=>null];
        $id=$ids[0];$record=$this->records[$id]??null;
        $origin=$record['origin']??null;
        if(!is_array($origin)||($origin['namespace']??'')!=='classic'||!is_int($origin['id']??null)){
            return ['status'=>'role_conflict','canonical_id'=>$id,'native_id'=>null,'href'=>null];
        }
        $public=$this->public[$id]??null;
        $role=$public['fields']['role']??($record['semantic_role']??'');
        $status=!in_array($role,$roles,true)?'role_conflict':($public===null?'unpublished':
            (isset($this->legacy[$route][$id])?'public':'unresolved_public_route'));
        return ['status'=>$status,'canonical_id'=>$id,'native_id'=>$origin['id'],
            'href'=>$status==='public'?'index.php?seite='.rawurlencode($slug):null];
    }

    private static function external(string $url):bool
    {
        $parts=parse_url($url);
        return strlen($url)<=2048&&is_array($parts)&&strtolower((string)($parts['scheme']??''))==='https'
            &&isset($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass'])
            &&filter_var($url,FILTER_VALIDATE_URL)!==false;
    }

    /** Original source target remains intact; hidden identities never emit hrefs. */
    public function target(string $target):array
    {
        if(str_starts_with($target,'page:'))return $this->identity(substr($target,5))+['kind'=>'page','access'=>'public'];
        if(str_starts_with($target,'route:')){
            $key=substr($target,6);$r=$this->routes[$key]??null;
            return ['kind'=>'route','status'=>$r===null?'unresolved':($r['available']?'registered':'unavailable'),
                'canonical_id'=>null,'native_id'=>null,'href'=>$r!==null&&$r['available']?$r['href']:null,
                'access'=>$r['access']??'public'];
        }
        if(str_starts_with($target,'external:')){
            $url=substr($target,9);
            if(!self::external($url))throw new InvalidArgumentException('Invalid external presentation link.');
            return ['kind'=>'external','status'=>'external','canonical_id'=>null,'native_id'=>null,'href'=>$url,'access'=>'public'];
        }
        throw new InvalidArgumentException('Unknown presentation target kind.');
    }

    /** Ordered references, not new content identities. The raw group evidence stays private. */
    public function entries(string $group,array $rows):array
    {
        if(preg_match('/\A[a-z][a-z0-9.-]{0,80}\z/D',$group)!==1||!array_is_list($rows)||count($rows)>100){
            throw new InvalidArgumentException('Invalid presentation group.');
        }
        $out=[];$seen=[];
        foreach($rows as $row){
            if(!is_array($row)||array_diff(array_keys($row),['target','label','description','image_media_id'])!==[]
                ||!is_string($row['target']??null)||!is_string($row['label']??null)
                ||trim($row['label'])===''||strlen($row['label'])>400||!mb_check_encoding($row['label'],'UTF-8')
                ||preg_match('/[\x00-\x1F\x7F]/u',$row['label'])!==0
                ||(isset($row['description'])&&(!is_string($row['description'])||strlen($row['description'])>2000||!mb_check_encoding($row['description'],'UTF-8')))
                ||(isset($row['image_media_id'])&&(!is_int($row['image_media_id'])||$row['image_media_id']<1))
                ||isset($seen[$row['target']])){
                throw new InvalidArgumentException('Invalid or duplicate presentation row.');
            }
            $seen[$row['target']]=true;
            $out[]=['entry_id'=>hash('sha256',$group."\0".$row['target']),'source'=>$row,
                'target'=>$this->target($row['target'])];
        }
        return $out;
    }

    /** Public link metadata only, never raw image IDs or names of hidden content. */
    public static function links(array $entries):array
    {
        $out=[];
        foreach($entries as $entry){
            if($entry['target']['href']===null)continue;
            $out[]=['href'=>$entry['target']['href'],'label'=>$entry['source']['label'],'access'=>$entry['target']['access']];
        }
        return $out;
    }

    /** Pure reorder operation: exact permutation of stable entry IDs, no new targets. */
    public static function reorder(array $entries,array $orderedIds):array
    {
        $byId=array_column($entries,null,'entry_id');
        if(!array_is_list($orderedIds)||count($byId)!==count($entries)||count($orderedIds)!==count($entries)
            ||count(array_filter($orderedIds,'is_string'))!==count($orderedIds)
            ||count(array_unique($orderedIds,SORT_STRING))!==count($orderedIds)){
            throw new InvalidArgumentException('Order must be an exact permutation.');
        }
        $out=[];
        foreach($orderedIds as $id){
            if(!is_string($id)||!isset($byId[$id]))throw new InvalidArgumentException('Unknown presentation entry.');
            $out[]=$byId[$id];
        }
        return $out;
    }

    /** A layout belongs to an existing identity. Unresolved slugs stay reviewable, not deleted. */
    public function layout(string $slug,array $raw):array
    {
        if(array_diff(array_keys($raw),['type','intro','search','letters','abbreviations','home_gallery_interval'])!==[]
            ||!is_string($raw['type']??null)||preg_match('/\A[a-z][a-z0-9-]{0,80}\z/D',$raw['type'])!==1
            ||(isset($raw['intro'])&&(!is_string($raw['intro'])||strlen($raw['intro'])>1000||!mb_check_encoding($raw['intro'],'UTF-8')))){
            throw new InvalidArgumentException('Invalid layout evidence.');
        }
        foreach(['search','letters','abbreviations'] as $key)if(isset($raw[$key])&&!is_bool($raw[$key]))throw new InvalidArgumentException('Invalid layout flag.');
        if(isset($raw['home_gallery_interval'])&&(!is_int($raw['home_gallery_interval'])||$raw['home_gallery_interval']<5||$raw['home_gallery_interval']>120)){
            throw new InvalidArgumentException('Invalid home gallery interval.');
        }
        $identity=$this->identity($slug,['page','post','project']);
        $id=$identity['canonical_id'];
        $classification='unresolved';
        if($id!==null&&in_array($identity['status'],['public','unpublished'],true)){
            $r=$this->records[$id];
            $pins=array_unique(array_filter([$r['working_version_id']??null,$r['published_version_id']??null]));
            $matched=0;$conflict=false;
            foreach($pins as $pin){
                $fields=$this->versions[$pin]['payload']['fields'];
                $existing=$fields['layout']??'';
                $presentation=$fields['attributes']['presentation']??null;
                if(($existing!==''&&$existing!==$raw['type'])
                    ||($presentation!==null&&!sameSemantic($presentation,$raw)))$conflict=true;
                elseif($existing===$raw['type']&&sameSemantic($presentation,$raw))$matched++;
            }
            $classification=$conflict?'conflict':($matched===count($pins)?'already_equal':'needs_facet');
        }
        return ['identity'=>$identity,'source'=>$raw,'classification'=>$classification];
    }
}
