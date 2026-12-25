<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialMedia;

require_once __DIR__.'/canonical-editorial-migration.php';
require_once __DIR__.'/storage.php';
require_once __DIR__.'/media.php';
require_once __DIR__.'/editorial-workflow-schema.php';

use HybridCms\CanonicalEditorialStore\Store;
use InvalidArgumentException;
use LogicException;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;

const FIELDS=['media_meta','media_records','media_versions','media_files'];
const LISTS=['media_records','media_versions','media_files'];

/**
 * An isolated migration boundary: media identities and revisions live in the
 * same canonical Store, binaries do not. Native current metadata is recovered
 * from its exact immutable current revision; never copied to an editable row.
 */
function present(array $state):bool
{
    $count=count(array_intersect(FIELDS,array_keys($state)));
    if($count!==0&&$count!==count(FIELDS))throw new LogicException('Incomplete canonical media boundary.');
    return $count!==0;
}

function byId(array $rows,string $field='id'):array
{
    $out=[];
    foreach($rows as $row){
        $id=$row[$field]??null;
        if(!is_int($id)||$id<1||isset($out[$id]))throw new LogicException('Invalid canonical media identity.');
        $out[$id]=$row;
    }
    return $out;
}

function requireFact(bool $ok,string $label):void {if(!$ok)throw new LogicException($label);}

/** Exact native metadata reconstructed from one current pointer per media ID. */
function nativeMedia(array $state):array
{
    requireFact(present($state),'Canonical media boundary absent.');
    $meta=$state['media_meta'];
    requireFact(is_array($meta)&&($meta['format']??null)==='canonical-media-boundary-v1'
        &&($meta['cutover_allowed']??null)===false&&is_array($meta['native']??null)
        &&is_array($meta['manifest']??null),'Canonical media metadata invalid.');
    requireFact(array_intersect(['items','versions'],array_keys($meta['native']))===[],'Duplicate native media authority.');
    $versions=byId($state['media_versions']);$records=byId($state['media_records']);
    $items=[];
    foreach($records as $id=>$r){
        requireFact(array_diff(array_keys($r),['id','storage_key','current_version_id'])===[]
            &&is_int($r['current_version_id']??null)&&isset($versions[$r['current_version_id']]),'Invalid canonical media pointer.');
        $entry=$versions[$r['current_version_id']];$item=$entry['snapshot']??null;
        requireFact(is_array($item)&&($entry['media_id']??null)===$id&&($item['id']??null)===$id
            &&($item['storageKey']??null)===($r['storage_key']??null),'Canonical media revision owner mismatch.');
        $items[]=$item;
    }
    return $meta['native']+['items'=>$items,'versions'=>$state['media_versions']];
}

function nativeManifest(array $state):array
{
    requireFact(present($state),'Canonical media boundary absent.');
    $header=$state['media_meta']['manifest'];
    requireFact(!array_key_exists('files',$header),'Duplicate native manifest authority.');
    $rows=[];
    foreach($state['media_files'] as $row){
        requireFact(is_array($row)&&array_diff(array_keys($row),['path','size','sha256','media_id'])===[],'Canonical file reference invalid.');
        unset($row['media_id']);$rows[]=$row;
    }
    return $header+['files'=>$rows];
}

/** Active manifest references are exact; a deleted/history-only file is never invented. */
function fileOwners(array $native,array $manifest):array
{
    requireFact(($manifest['format']??null)==='hybrid-cms-complete-backup'&&($manifest['version']??null)===1
        &&is_array($manifest['files']??null)&&array_is_list($manifest['files'])
        &&is_int($manifest['file_count']??null)&&is_int($manifest['total_bytes']??null)
        &&$manifest['file_count']===count($manifest['files'])&&$manifest['total_bytes']>=0,
        'Invalid complete media manifest.');
    $expected=[];$originalSizes=[];
    foreach($native['items'] as $item){
        if($item['deleted'])continue;
        foreach(\HybridCms\Media\itemFilePaths($item) as $path){
            requireFact(!isset($expected[$path]),'Duplicate active media file reference.');
            $expected[$path]=$item['id'];
            if($path===$item['path'])$originalSizes[$path]=$item['size'];
        }
    }
    $seen=[];$total=0;
    foreach($manifest['files'] as $row){
        requireFact(is_array($row)&&array_diff(array_keys($row),['path','size','sha256'])===[]
            &&is_string($row['path']??null)&&is_int($row['size']??null)&&$row['size']>0
            &&is_string($row['sha256']??null)&&preg_match('/\A[a-f0-9]{64}\z/D',$row['sha256'])===1,
            'Invalid media manifest file entry.');
        $path=$row['path'];\HybridCms\Media\safeRelativePath($path);
        requireFact(isset($expected[$path])&&!isset($seen[$path]),'Unexpected or duplicated manifest file.');
        if(isset($originalSizes[$path]))requireFact($originalSizes[$path]===$row['size'],'Original media size mismatch.');
        requireFact($total<=PHP_INT_MAX-$row['size'],'Manifest byte total overflow.');
        $total+=$row['size'];$seen[$path]=$expected[$path];
    }
    requireFact(count($seen)===count($expected)&&$total===$manifest['total_bytes'],'Incomplete active media manifest.');
    return $seen;
}

/** Called by the common backend validator when the optional boundary exists. */
function validate(array $state):void
{
    if(!present($state))return;
    foreach(LISTS as $key)requireFact(is_array($state[$key]??null)&&array_is_list($state[$key]),'Invalid canonical media collection.');
    $raw=nativeMedia($state);
    // Reuse the native validation, including exact current snapshot equality,
    // revision/ID uniqueness, limits, original paths and image/source variant grammar.
    \HybridCms\Media\normalizeState($raw);
    $manifest=nativeManifest($state);$owners=fileOwners($raw,$manifest);
    foreach($state['media_files'] as $row)requireFact(($row['media_id']??null)===$owners[$row['path']],'Canonical media file owner mismatch.');
}

/** No existing store can acquire or mutate media via a content transaction. */
function assertUnchanged(array $before,array $after):void
{
    foreach(FIELDS as $field){
        if(array_key_exists($field,$before)!==array_key_exists($field,$after)
            ||(array_key_exists($field,$before)&&$before[$field]!==$after[$field])) {
            throw new LogicException('Canonical media boundary is immutable until a verified media writer exists.');
        }
    }
}

/** Pure state augmentation for a NEW isolated Store::restore target. Inputs never changed. */
function attach(array $canonical,array $native,array $manifest):array
{
    requireFact(!present($canonical),'Canonical media boundary already attached.');
    // Preserve the original state header exactly; normalize only for validation.
    \HybridCms\Media\normalizeState($native);$owners=fileOwners($native,$manifest);
    $index=[];
    foreach($native['versions'] as $entry)$index[$entry['media_id']][$entry['version_number']]=$entry['id'];
    $records=[];
    foreach($native['items'] as $item)$records[]=['id'=>$item['id'],'storage_key'=>$item['storageKey'],
        'current_version_id'=>$index[$item['id']][$item['version']]];
    $files=[];
    foreach($manifest['files'] as $row)$files[]=$row+['media_id'=>$owners[$row['path']]];
    $canonical['media_meta']=['format'=>'canonical-media-boundary-v1','cutover_allowed'=>false,
        'native'=>array_diff_key($native,array_flip(['items','versions'])),
        'manifest'=>array_diff_key($manifest,['files'=>true])];
    $canonical['media_records']=$records;$canonical['media_versions']=$native['versions'];$canonical['media_files']=$files;
    validate($canonical);
    requireFact(sameSemantic(nativeMedia($canonical),$native)&&sameSemantic(nativeManifest($canonical),$manifest),'Native media roundtrip differs.');
    return $canonical;
}

/** Never broaden the native media gate. The shared workflow schema additionally fails closed
 * for restrictive, invalid or ambiguous scheduling/lifecycle metadata on the current native revision.
 */
function publicEligible(array $item,int $asOf):bool
{
    return \HybridCms\Media\publiclyAvailable($item)
        &&\HybridCms\EditorialWorkflowSchema\visiblePublishedSnapshot($item,$asOf);
}

/** Internal isolated reader. No HTTP, binary reads, publication, upload or deletion. */
final class Reader
{
    public function __construct(private Store $store){}
    private function loaded():array
    {
        $s=$this->store->backup();
        if(!present($s))throw new LogicException('Canonical media boundary absent.');
        $native=nativeMedia($s);return [$native,$s['media_files']];
    }
    public function editor(int $id):?array
    {
        [$native,$files]=$this->loaded();
        foreach($native['items'] as $item)if($item['id']===$id){
            return ['item'=>$item,'history'=>array_values(array_filter($native['versions'],fn(array $v):bool=>$v['media_id']===$id)),
                'declared_files'=>array_values(array_filter($files,fn(array $f):bool=>$f['media_id']===$id))];
        }
        return null;
    }
    private static function publicRecord(array $item,array $fileIndex,int $asOf):?array
    {
        if(!publicEligible($item,$asOf))return null;
        // Native rights and the shared restrictive workflow predicate are both required. Private source
        // files, storage keys, raw paths, hashes and unpublished metadata never appear.
        $public=array_intersect_key($item,array_flip(['id','mimeType','title','description','altText','creator','license']));
        $candidates=[];
        if($item['path']!==''&&isset($fileIndex[$item['path']]))$candidates[]=['name'=>'original'];
        foreach($item['variants'] as $name=>$variant)if(isset($fileIndex[$variant['path']]))$candidates[]=[
            'name'=>$name,'width'=>$variant['width'],'height'=>$variant['height']];
        $public['file_candidates']=$candidates;
        // These are metadata-only eligibility candidates, NOT a proof of serving bytes.
        return $public;
    }
    public function publicIndex():array
    {
        [$native,$files]=$this->loaded();$paths=array_column($files,null,'path');$out=[];$asOf=time();
        foreach($native['items'] as $item){$row=self::publicRecord($item,$paths,$asOf);if($row!==null)$out[]=$row;}
        return $out;
    }
    public function publicMetadata(int $id):?array
    {
        [$native,$files]=$this->loaded();
        foreach($native['items'] as $item)if($item['id']===$id)return self::publicRecord($item,array_column($files,null,'path'),time());
        return null;
    }
    /** Count metadata-only historical paths unavailable in the active manifest. */
    public function evidence():array
    {
        [$native,$files]=$this->loaded();$active=array_column($files,null,'path');$missing=[];
        foreach($native['versions'] as $v)foreach(\HybridCms\Media\itemFilePaths($v['snapshot']) as $path){
            if(!isset($active[$path]))$missing[$path]=true;
        }
        return ['records'=>count($native['items']),'versions'=>count($native['versions']),
            'active_file_references'=>count($files),'historical_paths_without_active_hash'=>count($missing),
            'cutover_allowed'=>false,'binary_serving'=>false,'byte_verification_performed'=>false];
    }
}
