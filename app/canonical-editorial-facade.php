<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialStore;
require_once __DIR__.'/canonical-editorial-store.php';

use InvalidArgumentException;
use RuntimeException;

/**
 * Internal compatibility contract, not an HTTP endpoint. All writes target the
 * isolated canonical store, never a native table. Authentication and CSRF must
 * be supplied by a future trusted controller before this is used at runtime.
 */
final class EditorialFacade
{
    public function __construct(private Store $store) {}

    /** Both former editor URLs resolve into the same global editing session. */
    public function legacyEditor(string $namespace,int $legacyId):?array
    {
        return $this->store->editorByOrigin($namespace,$legacyId);
    }
    public function editor(int $globalId):?array { return $this->store->editor($globalId); }

    /** One list with optional semantic facet and text filter; not two collections. */
    public function editorList(?string $facet=null,string $query=''):array
    {
        return array_values(array_filter($this->store->editorIndex(),static function(array $row)use($facet,$query):bool {
            return ($facet===null||in_array($facet,$row['facets'],true))
                &&($query===''||mb_stripos($row['title'].' '.$row['slug'],$query)!==false);
        }));
    }

    /** Read-only owner worklist; editorial gaps never modify publication state. */
    public function qualityQueue():array { return $this->store->editorialQualityQueue(); }

    /** Common save contract. $expected is the canonical version, not a legacy version number. */
    public function save(?int $globalId,int $expected,array $fields,?array $relationships,string $actor,?array $workflow=null):int
    {
        return $this->store->saveDraft($globalId,$expected,$fields,$relationships,$actor,$workflow);
    }
    public function publish(int $id,int $expected,string $actor):void { $this->store->publish($id,$expected,$actor); }
    public function withdraw(int $id,int $expected,string $actor):void { $this->store->withdraw($id,$expected,$actor); }

    /** Bounded transition adapter for previously used title/text/form fields only.
     * Unknown fields are rejected, not silently discarded. Relationships already use
     * global IDs from the new selector; legacy native integer lists are not guessed.
     */
    public function saveLegacy(string $namespace,int $legacyId,int $expected,array $form,?array $relationships,string $actor):int
    {
        $session=$this->legacyEditor($namespace,$legacyId);
        if ($session===null) throw new RuntimeException('Legacy identity not found in canonical store.');
        $summary=$namespace==='classic'?'excerpt':'summary';
        $map=['type'=>'role','title'=>'title','slug'=>'slug',$summary=>'summary','body'=>'body',
              'body_format'=>'format','layout'=>'layout','image'=>'image','target'=>'target','attributes'=>'attributes'];
        $fields=[];
        foreach ($form as $key=>$value) {
            if (!isset($map[$key])) throw new InvalidArgumentException('Unsupported legacy form field; use explicit canonical command.');
            $fields[$map[$key]]=$value;
        }
        return $this->save($session['record']['id'],$expected,$fields,$relationships,$actor);
    }

    /** Exact old route or canonical URL. Original route aliases always retain precedence. */
    public function publicRoute(string $route,?array $state=null,?int $asOf=null):?array
    {
        $state??=$this->store->backup();$asOf??=time();
        if (preg_match('~\A/index\.php\?inhalt=([a-z0-9]+(?:-[a-z0-9]+)*)\z~D',$route,$match)===1) {
            return Store::publicSlugFromSnapshot($state,$match[1],$asOf);
        }
        return Store::publicLegacyRouteFromSnapshot($state,$route,$asOf);
    }

    /** A public list/overview is a query, not a second store.
     * Parent/topic/category/place memberships are defined by published relationships.
     * Never returns relation links to private or withdrawn entries.
     */
    public function publicList(?string $facet=null,?int $relatedTo=null,?string $relation=null,?array $state=null,?int $asOf=null):array
    {
        $snapshot=Store::projectPublicSnapshot($state??$this->store->backup(),$asOf);$related=[];
        if ($relatedTo!==null) {
            foreach ($snapshot['relations'] as $edge) {
                if ($relation!==null&&$edge['relation']!==$relation) continue;
                if ($edge['source_id']===$relatedTo) $related[$edge['target_id']]=true;
                if ($edge['target_id']===$relatedTo) $related[$edge['source_id']]=true;
            }
        }
        return array_values(array_filter($snapshot['records'],static fn(array $row):bool=>
            ($facet===null||in_array($facet,$row['facets'],true))
            &&($relatedTo===null||isset($related[$row['id']]))));
    }
}
