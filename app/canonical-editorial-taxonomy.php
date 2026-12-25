<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialStore;

require_once __DIR__.'/canonical-editorial-store.php';

use InvalidArgumentException;
use LogicException;

/**
 * Trusted deployment extension, not a browser-controlled plug-in.
 * All callbacks receive an already public record, never drafts/history or a writable store.
 * A policy may narrow virtual results, not expand them beyond public content roles and
 * the unassigned condition. Its return value is a boolean, never markup or a record.
 */
interface TaxonomyPolicy
{
    /** @return list<string> */
    public function taxonomyRoles():array;
    /** @return list<string> */
    public function virtualContentRoles():array;
    /** @return array<string,array{kind:string,title:string}> Exact internal routes. */
    public function virtualRoutes():array;
    public function includeVirtual(string $kind,array $public,array $origin,array $publishedExtensions):bool;
}

class DefaultTaxonomyPolicy implements TaxonomyPolicy
{
    public function taxonomyRoles():array{return ['topic','category'];}
    public function virtualContentRoles():array{return ['page','post','project','place','chronology','source','collection','service','reference','chapter','navigation'];}
    public function virtualRoutes():array{return [
        '/topics.php?view=unassigned'=>['kind'=>'unassigned','title'=>'Nicht zugeordnete Inhalte'],
        '/topics.php?view=all'=>['kind'=>'all','title'=>'Alle Inhalte'],
    ];}
    public function includeVirtual(string $kind,array $public,array $origin,array $publishedExtensions):bool{return true;}
}

/**
 * Read-only query/routing capability on the same canonical store. Memberships are
 * incoming published belongsTo edges. The policy contains no editable content,
 * categories, memberships or shadow table; aliases are canonical store records.
 */
final class TaxonomyFacade
{
    private array $roles;
    private array $contentRoles;
    private array $virtualRoutes;
    public function __construct(private Store $store,private TaxonomyPolicy $policy=new DefaultTaxonomyPolicy())
    {
        $this->roles=self::roles($policy->taxonomyRoles());
        $this->contentRoles=self::roles($policy->virtualContentRoles());
        if(array_intersect($this->roles,$this->contentRoles)!==[]) throw new InvalidArgumentException('Taxonomy and content roles overlap.');
        $this->virtualRoutes=self::virtualRoutes($policy->virtualRoutes());
    }
    private static function roles(array $roles):array
    {
        if(!array_is_list($roles)||$roles===[]||count($roles)>32) {
            throw new InvalidArgumentException('Taxonomy roles invalid.');
        }
        foreach($roles as $role)if(!is_string($role)||preg_match('/\A[a-z][a-z0-9_-]{0,40}\z/D',$role)!==1) {
            throw new InvalidArgumentException('Invalid taxonomy role.');
        }
        if(count(array_unique($roles))!==count($roles))throw new InvalidArgumentException('Duplicate taxonomy role.');
        return $roles;
    }
    private static function virtualRoutes(array $routes):array
    {
        if(count($routes)>16)throw new InvalidArgumentException('Too many virtual taxonomy routes.');
        foreach($routes as $route=>$definition){
            if(!is_string($route)||preg_match('~\A/topics\.php\?([a-z][a-z0-9_-]{0,30})=[a-z0-9][a-z0-9-]{0,79}\z~D',$route,$match)!==1
                ||in_array($match[1],['slug','inhalt'],true)||!is_array($definition)
                ||array_diff(array_keys($definition),['kind','title'])!==[]
                ||!in_array($definition['kind']??null,['all','unassigned'],true)
                ||!is_string($definition['title']??null)||trim($definition['title'])===''||strlen($definition['title'])>180
                ||!mb_check_encoding($definition['title'],'UTF-8')){
                throw new InvalidArgumentException('Invalid virtual taxonomy route.');
            }
        }
        return $routes;
    }
    private static function reserved(array $state,string $route):bool
    {
        foreach($state['legacy_routes'] as $a)if(($a['legacy_route']??null)===$route)return true;
        foreach($state['legacy_redirects'] as $r)if(($r['old_path']??null)===$route)return true;
        return false;
    }
    private function query(array $state,?int $asOf=null):array
    {
        $snapshot=Store::projectPublicSnapshot($state,$asOf);
        $public=array_column($snapshot['records'],null,'id');
        $records=array_column($state['records'],null,'id');$versions=array_column($state['versions'],null,'id');
        $taxonomy=[];$members=[];$assigned=[];$virtual=[];
        foreach($public as $id=>$item) {
            if(in_array($item['fields']['role']??null,$this->roles,true)){$taxonomy[$id]=$item;$members[$id]=[];}
        }
        foreach($snapshot['relations'] as $edge){
            if($edge['relation']==='belongsTo'&&isset($taxonomy[$edge['target_id']],$public[$edge['source_id']])){
                // Same source/target can have multiple qualifiers: a public card occurs once.
                $members[$edge['target_id']][$edge['source_id']]=$public[$edge['source_id']];
                $assigned[$edge['source_id']]=true;
            }
        }
        foreach($this->virtualRoutes as $route=>$definition){
            if(self::reserved($state,$route))throw new LogicException('Virtual route conflicts with a canonical legacy alias or redirect.');
            $virtual[$route]=['title'=>$definition['title'],'kind'=>$definition['kind'],'items'=>[]];
        }
        foreach($public as $id=>$item){
            if(!in_array($item['fields']['role']??null,$this->contentRoles,true))continue;
            $r=$records[$id];$pin=$versions[$r['published_version_id']];
            $origin=is_array($r['origin']??null)?$r['origin']:[];
            $extensions=$pin['payload']['extensions']??[];
            foreach($virtual as &$view){
                if($view['kind']==='unassigned'&&isset($assigned[$id]))continue;
                if($this->policy->includeVirtual($view['kind'],$item,$origin,$extensions))$view['items'][]=$item;
            }
            unset($view);
        }
        return ['taxonomy'=>$taxonomy,'members'=>$members,'virtual'=>$virtual];
    }
    /** Public-only lists from one atomic canonical snapshot. */
    public function view():array
    {
        $q=$this->query($this->store->backup());
        return ['taxonomy'=>array_values($q['taxonomy']),'members'=>array_map('array_values',$q['members']),'virtual'=>$q['virtual']];
    }
    /**
     * Resolve only taxonomy routes. null leaves ordinary content routes to the
     * existing renderer. An owned but missing taxonomy route returns not_found.
     */
    public function resolve(string $route,?array $state=null,?int $asOf=null):?array
    {
        if(in_array($route,['/index.php','/structured.php'],true))return null;
        $state??=$this->store->backup();$asOf??=time();
        if($route==='/topics.php'||isset($this->virtualRoutes[$route])){
            $q=$this->query($state,$asOf);
        }
        if($route==='/topics.php')return ['kind'=>'index','title'=>'Themen und Kategorien','items'=>array_values($q['taxonomy']),
            'virtual_links'=>array_map(fn(array $v):string=>$v['title'],$q['virtual'])];
        if(isset($this->virtualRoutes[$route]))return ['kind'=>'virtual','title'=>$q['virtual'][$route]['title'],'items'=>$q['virtual'][$route]['items']];
        $topicRoute=str_starts_with($route,'/topics.php?');
        $lookup=$route;
        // Exact old taxonomy aliases always win (even if their targets are withdrawn).
        // The conventional topics.php?slug route otherwise uses the old structured namespace.
        if($topicRoute&&!self::reserved($state,$route)&&preg_match('~\A/topics\.php\?slug=([a-z0-9]+(?:-[a-z0-9]+)*)\z~D',$route,$m)===1) {
            $lookup='/structured.php?slug='.$m[1];
        }
        if(preg_match('~\A/index\.php\?inhalt=([a-z0-9]+(?:-[a-z0-9]+)*)\z~D',$lookup,$m)===1) {
            $item=Store::publicSlugFromSnapshot($state,$m[1],$asOf);
        } else {
            $item=Store::publicLegacyRouteFromSnapshot($state,$lookup,$asOf);
        }
        if($item!==null&&in_array($item['fields']['role']??null,$this->roles,true)){
            $q=$this->query($state,$asOf);
            if(!isset($q['taxonomy'][$item['id']]))return $topicRoute?['kind'=>'not_found']:null;
            return ['kind'=>'detail','title'=>$item['fields']['title'],
                'item'=>$q['taxonomy'][$item['id']],'items'=>array_values($q['members'][$item['id']])];
        }
        return $topicRoute?['kind'=>'not_found']:null;
    }
}
