<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialStore;

require_once __DIR__.'/canonical-editorial-migration.php';
require_once __DIR__.'/editorial-workflow-schema.php';
require_once __DIR__.'/canonical-editorial-comments.php';
require_once __DIR__.'/canonical-presentation-facet.php';
require_once __DIR__.'/canonical-site-presentation.php';
use HybridCms\CanonicalSitePresentation as SitePresentation;
use HybridCms\CanonicalPresentationFacet as Presentation;
use HybridCms\CanonicalEditorialComments as Comments;
use HybridCms\EditorialWorkflowSchema as Workflow;
use PDO;
use RuntimeException;
use InvalidArgumentException;
use LogicException;

final class EditConflictException extends RuntimeException {}

const FORMAT='hybrid-canonical-editorial-store-2';
const LISTS=['records','versions','relationships','legacy_routes','legacy_redirects','canonical_aliases'];
const MEDIA_LISTS=['media_records','media_versions','media_files'];
const MEDIA_FIELDS=['media_meta','media_records','media_versions','media_files'];
const MAX_BYTES=256*1024*1024;

function encode(mixed $value): string
{
    return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function decode(string $value): array
{
    if (strlen($value)>MAX_BYTES) { throw new RuntimeException('Canonical data exceeds the isolated implementation limit.'); }
    $decoded=json_decode($value,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) { throw new RuntimeException('Canonical data is invalid.'); }
    return $decoded;
}
function keyed(array $rows,string $field='id'): array
{
    $result=[];
    foreach ($rows as $row) {
        $key=$row[$field]??null;
        if ($key===null||isset($result[$key])) { throw new InvalidArgumentException('Duplicate or absent canonical identity.'); }
        $result[$key]=$row;
    }
    return $result;
}
function slug(mixed $s): string
{
    if (!is_string($s)||!\HybridCms\CanonicalEditorialMigration\validSlug($s)) { throw new InvalidArgumentException('Invalid canonical slug.'); }
    return $s;
}
function validateState(array $s): void
{
    if (($s['format']??null)!==FORMAT||($s['schema']??null)!==2||($s['cutover_allowed']??null)!==false
        ||!is_int($s['generation']??null)||$s['generation']<1) {
        throw new RuntimeException('Not an isolated canonical editorial store.');
    }
    foreach (LISTS as $field) if (!is_array($s[$field]??null)||!array_is_list($s[$field])) { throw new RuntimeException('Malformed canonical collection.'); }
    $records=keyed($s['records']);$versions=keyed($s['versions']);$slugs=[];$numbers=[];
    foreach ($versions as $id=>$v) {
        $r=$v['record_id']??null;$number=$v['number']??null;
        if (!is_int($id)||$id<1||!is_int($r)||!isset($records[$r])||!is_int($number)||$number<1
            ||isset($numbers[$r][$number])||!is_array($v['payload']['fields']??null)
            ||!is_array($v['payload']['extensions']??null)||!is_array($v['payload']['source_keys']??null)) { throw new LogicException('Invalid canonical revision.'); }
        Presentation\fromFields($v['payload']['fields']);
        $numbers[$r][$number]=true;
    }
    foreach ($records as $id=>$r) {
        if (!is_int($id)||$id<1||!is_int($r['edit_version']??null)||$r['edit_version']<1
            ||!is_int($r['working_version_id']??null)||isset($slugs[slug($r['canonical_slug']??null)])) { throw new LogicException('Invalid canonical record.'); }
        $working=$versions[$r['working_version_id']]??null;
        if ($working===null||$working['record_id']!==$id||$working['number']!==$r['edit_version']) { throw new LogicException('Invalid working pointer.'); }
        $slugs[$r['canonical_slug']]=$id;
        $pin=$r['published_version_id']??null;
        if ($pin!==null&&(!is_int($pin)||($versions[$pin]['record_id']??null)!==$id
            ||($versions[$pin]['payload']['fields']['status']??null)!=='published')) { throw new LogicException('Invalid public pointer.'); }
    }
    foreach ($s['relationships'] as $edge) {
        if (!isset($records[$edge['source_id']??null],$records[$edge['target_id']??null])||!is_string($edge['relation']??null)
            ||!in_array($edge['lane']??null,['working','published','history','current'],true)) { throw new LogicException('Invalid canonical relationship.'); }
        $v=$edge['version_id']??null;
        if ($v!==null&&($versions[$v]['record_id']??null)!==$edge['source_id']) { throw new LogicException('Relationship revision owner mismatch.'); }
    }
    foreach (keyed($s['legacy_routes'],'legacy_route') as $alias) {
        if (!isset($records[$alias['record_id']??null])) { throw new LogicException('Invalid legacy alias target.'); }
    }
    foreach (keyed($s['canonical_aliases'],'slug') as $alias) {
        $old=slug($alias['slug']??null);
        if (!isset($records[$alias['record_id']??null])||(isset($slugs[$old])&&$slugs[$old]!==$alias['record_id'])) {
            throw new LogicException('Invalid canonical alias target.');
        }
    }
    if (!is_int($s['next_record_id']??null)||$s['next_record_id']<=max([0,...array_keys($records)])
        ||!is_int($s['next_version_id']??null)||$s['next_version_id']<=max([0,...array_keys($versions)])) {
        throw new LogicException('Canonical allocator would reuse an identity.');
    }
    SitePresentation\validateState($s);
    if(array_intersect(MEDIA_FIELDS,array_keys($s))!==[]) {
        require_once __DIR__.'/canonical-editorial-media.php';
        \HybridCms\CanonicalEditorialMedia\validate($s);
    }
}

function assertMediaBoundaryUnchanged(array $old,array $next):void
{
    if(array_intersect(MEDIA_FIELDS,array_merge(array_keys($old),array_keys($next)))!==[]) {
        require_once __DIR__.'/canonical-editorial-media.php';
        \HybridCms\CanonicalEditorialMedia\assertUnchanged($old,$next);
    }
}

/** The existing lossless extension payload is the sole workflow representation. */
function rawWorkflow(array $payload):array
{
    return array_intersect_key($payload['extensions'],array_fill_keys(Workflow\FIELDS,true));
}

/**
 * Definitions are not in the isolated store yet. Preserve their legacy raw
 * values, but do not expose or newly publish a record requiring an unverified
 * definition. No second interpretation from general editor attributes.
 */
function validatedWorkflow(array $payload):array
{
    $keys=array_fill_keys(Workflow\FIELDS,true);
    $fields=$payload['fields'];
    $attributes=$fields['attributes']??[];
    if (array_intersect_key($fields,$keys)!==[] || (is_array($attributes)&&array_intersect_key($attributes,$keys)!==[])) {
        throw new Workflow\WorkflowSchemaException('Workflow metadata must be stored only in revision extensions.');
    }
    $meta=Workflow\validate($payload['extensions']);
    $custom=$meta['editorial_custom_fields']??[];
    unset($custom[Workflow\RESERVED_MENU_FIELD]);
    if (($meta['editorial_custom_type']??'')!==''||$custom!==[]) {
        throw new Workflow\WorkflowSchemaException('Custom field definitions require verified canonical migration.');
    }
    return $meta;
}

function patchWorkflow(array $payload,array $patch):array
{
    if (array_diff_key($patch,array_fill_keys(Workflow\FIELDS,true))!==[]) {
        throw new InvalidArgumentException('Unknown editorial workflow field.');
    }
    $payload['extensions']=array_replace($payload['extensions'],$patch);
    validatedWorkflow($payload);
    return $payload;
}

/** Supplemental projection guard: the actual publication pin is still checked by the store. */
function workflowPublic(array $payload,int $asOf):bool
{
    try {
        $meta=validatedWorkflow($payload);
        return Workflow\visiblePublishedSnapshot(['status'=>$payload['fields']['status']??null]+$meta,$asOf);
    } catch (Workflow\WorkflowSchemaException) {
        return false;
    }
}

/** Explicit published locality evidence; a place is a facet of its existing content, not a shadow record. */
function placeFacet(mixed $raw,bool $strict=false):?array
{
    if ($raw===null) { return null; }
    $fail=static function()use($strict):?array {
        if ($strict) { throw new InvalidArgumentException('Verified place coordinates and provenance required.'); }
        return null;
    };
    if (!is_array($raw)||($raw['verified']??null)!==true) {return $fail();}
    $lat=$raw['latitude']??null;$lon=$raw['longitude']??null;
    if (!is_numeric($lat)||!is_numeric($lon)||!is_finite((float)$lat)||!is_finite((float)$lon)||abs((float)$lat)>90||abs((float)$lon)>180) {return $fail();}
    foreach (['source'=>1000,'source_url'=>2048,'license'=>300,'kind'=>100] as $key=>$limit) {
        if (!is_string($raw[$key]??null)||trim($raw[$key])===''||strlen($raw[$key])>$limit||!mb_check_encoding($raw[$key],'UTF-8')) return $fail();
    }
    foreach (['source_url','license_url'] as $key) {
        if ($key==='license_url'&&!isset($raw[$key])) continue;
        $url=$raw[$key];$parts=is_string($url)?parse_url($url):false;
        if (!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||!isset($parts['host'])||isset($parts['user'])||isset($parts['pass'])
            ||filter_var($url,FILTER_VALIDATE_URL)===false) return $fail();
    }
    $out=['latitude'=>(float)$lat,'longitude'=>(float)$lon,'verified'=>true,'kind'=>$raw['kind'],
        'source'=>$raw['source'],'source_url'=>$raw['source_url'],'license'=>$raw['license']];
    foreach (['license_url','precision','verified_date','original_crs','original_easting','original_northing'] as $field) {
        if (!isset($raw[$field])) continue;
        if ((!is_string($raw[$field])&&!is_int($raw[$field])&&!is_float($raw[$field]))||strlen((string)$raw[$field])>1000
            ||!mb_check_encoding((string)$raw[$field],'UTF-8')) return $fail();
        $out[$field]=$raw[$field];
    }
    return $out;
}

/** Only an explicit isolated target; this implementation is never called by the live starter. */
function target(string $path,bool $new): string
{
    $parent=realpath(dirname($path));$base=basename($path);
    if ($parent===false||!is_dir($parent)||is_link($path)||in_array(strtolower($base),['site.sqlite','site.json','cms-unified-content.json'],true)
        ||str_contains(strtolower(str_replace('\\','/',$parent)).'/','/public/')) { throw new InvalidArgumentException('Isolated private canonical target required.'); }
    $target=$parent.DIRECTORY_SEPARATOR.$base;
    if ($new&&(file_exists($target)||is_link($target))) { throw new InvalidArgumentException('Canonical target must not exist.'); }
    if (!$new&&!is_file($target)) { throw new InvalidArgumentException('Canonical target is absent.'); }
    return $target;
}

/** Durable IDs use a locked monotonic allocator, never count()+1. */
function initialState(array $plan): array
{
    if (($plan['kind']??null)!=='authoritative-content-migration-plan'||($plan['schema']??null)!==2
        ||($plan['native_roundtrip_verified']??null)!==true||($plan['issues']??null)!==[]||($plan['cutover_allowed']??null)!==false) {
        throw new InvalidArgumentException('Verified read-only V2 plan required; no cutover.');
    }
    $records=keyed($plan['records']);$versions=keyed($plan['versions']);
    $nextRecord=max([0,...array_keys($records)])+1;$nextVersion=max([0,...array_keys($versions)])+1;
    $byRecord=[];
    foreach ($versions as $v) { $byRecord[$v['record_id']][]=$v; }
    foreach ($records as $id=>&$r) {
        $history=$byRecord[$id]??[];
        usort($history,fn(array $a,array $b):int=>$b['number']<=>$a['number']);
        if ($history===[]) { throw new InvalidArgumentException('Migrated record has no revision history.'); }
        $last=$history[0];$desired=$r['working_copy']['payload']??$r['current'];
        if (!\HybridCms\CanonicalEditorialMigration\sameSemantic($desired['fields'],$last['payload']['fields'])
            ||!\HybridCms\CanonicalEditorialMigration\sameSemantic(rawWorkflow($desired),rawWorkflow($last['payload']))) {
            $number=$last['number']+1;$versionId=$nextVersion++;
            $last=['id'=>$versionId,'record_id'=>$id,'number'=>$number,'origin'=>null,
                'metadata'=>['event'=>'migration-working-baseline','created_at'=>gmdate('c'),'actor'=>'migration'],
                'payload'=>$desired];
            $versions[$versionId]=$last;
        }
        // Immutable migration audit material, not the live editorial payload. Only pointers supply content.
        $r['migration_origin_record']=['current'=>$r['current'],'working_copy'=>$r['working_copy'],
            'original_public_pin'=>$r['published_version_id'],'original_slug'=>$r['canonical_slug']];
        unset($r['current'],$r['working_copy']);
        $r['working_version_id']=$last['id'];$r['edit_version']=$last['number'];
    }
    unset($r);
    $s=['format'=>FORMAT,'schema'=>2,'cutover_allowed'=>false,'generation'=>1,
        'records'=>array_values($records),'versions'=>array_values($versions),'relationships'=>$plan['relationships'],
        'legacy_routes'=>$plan['legacy_routes'],'legacy_redirects'=>$plan['legacy_redirects'],'canonical_aliases'=>[],
        'review_groups'=>$plan['review_groups'],'review_links'=>$plan['review_links'],
        'migration_provenance'=>['counts'=>$plan['counts'],'roundtrip'=>$plan['roundtrip'],'native_roundtrip_verified'=>true],
        'next_record_id'=>$nextRecord,'next_version_id'=>$nextVersion];
    validateState($s);return $s;
}

/** Rebuild the original migration packet from immutable source revisions and source-record metadata. */
function migrationEvidence(array $s): array
{
    $records=[];$versions=[];
    foreach ($s['records'] as $r) {
        if (!is_array($r['migration_origin_record']??null)) { continue; }
        $o=$r['migration_origin_record'];
        $original=$r;
        unset($original['migration_origin_record'],$original['working_version_id'],$original['edit_version'],$original['pending_slug']);
        $original['current']=$o['current'];$original['working_copy']=$o['working_copy'];
        $original['published_version_id']=$o['original_public_pin'];$original['canonical_slug']=$o['original_slug'];
        $records[]=$original;
    }
    foreach ($s['versions'] as $v) if (is_array($v['origin']??null)) { $versions[]=$v; }
    return ['records'=>$records,'versions'=>$versions,'roundtrip'=>$s['migration_provenance']['roundtrip'],'legacy_redirects'=>$s['legacy_redirects']];
}

interface Backend
{
    public function read(): array;
    /** Callback receives one in-memory transaction state by reference. */
    public function change(callable $fn): mixed;
    public function initialize(array $state): void;
}

final class JsonBackend implements Backend
{
    public function __construct(private string $file,private bool $new) {}
    private function locked(bool $write,callable $fn): mixed
    {
        $path=$this->file.'.lock';
        if (is_link($path)) { throw new RuntimeException('Unsafe canonical lock.'); }
        $fp=@fopen($path,'c+b');
        if ($fp===false) { throw new RuntimeException('Canonical lock unavailable.'); }
        @chmod($path,0600);
        try {
            if (!flock($fp,$write?LOCK_EX:LOCK_SH)) { throw new RuntimeException('Canonical lock failed.'); }
            return $fn();
        } finally { flock($fp,LOCK_UN);fclose($fp); }
    }
    private function state(): array
    {
        $size=filesize($this->file);
        if ($size===false||$size>MAX_BYTES) { throw new RuntimeException('Isolated canonical JSON exceeds limit.'); }
        $bytes=file_get_contents($this->file);
        if (!is_string($bytes)) { throw new RuntimeException('Cannot read canonical store.'); }
        $s=decode($bytes);validateState($s);return $s;
    }
    private function save(array $state): void
    {
        validateState($state);
        $bytes=encode($state);
        if (strlen($bytes)>MAX_BYTES) { throw new RuntimeException('Isolated canonical JSON exceeds limit.'); }
        $temp=tempnam(dirname($this->file),'canonical-');
        if (!is_string($temp)) { throw new RuntimeException('Cannot stage canonical JSON.'); }
        @chmod($temp,0600);
        try {
            if (file_put_contents($temp,$bytes,LOCK_EX)!==strlen($bytes)) { throw new RuntimeException('Canonical JSON write failed.'); }
            $fp=fopen($temp,'rb');
            if ($fp===false) { throw new RuntimeException('Canonical JSON sync failed.'); }
            try { if (function_exists('fsync')&&!fsync($fp)) { throw new RuntimeException('Canonical JSON sync failed.'); } }
            finally { fclose($fp); }
            if (!rename($temp,$this->file)) { throw new RuntimeException('Canonical JSON commit failed.'); }
        } finally { if (is_file($temp)) { @unlink($temp); } }
    }
    public function initialize(array $state): void
    {
        $this->locked(true,function()use($state):void {
            if (!$this->new||file_exists($this->file)||is_link($this->file)) { throw new InvalidArgumentException('Canonical store already exists.'); }
            $this->save($state);
        });
    }
    public function read(): array { return $this->locked(false,fn():array=>$this->state()); }
    public function change(callable $fn): mixed
    {
        return $this->locked(true,function()use($fn):mixed {
            $old=$this->state();$s=$old;$result=$fn($s);
            assertMediaBoundaryUnchanged($old,$s);
            SitePresentation\assertTransition($old,$s);
            $previous=keyed($old['versions']);$next=keyed($s['versions']);
            foreach ($previous as $id=>$row) if (!isset($next[$id])||$next[$id]!==$row) throw new LogicException('Canonical revision is immutable.');
            if (array_diff_key(keyed($old['records']),keyed($s['records']))!==[]) throw new LogicException('Canonical hard deletion not implemented.');
            $s['generation']++;$this->save($s);return $result;
        });
    }
}

final class SqliteBackend implements Backend
{
    private PDO $db;
    private bool $mediaSchema=false;
    public function __construct(private string $file,private bool $new)
    {
        $this->db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys=ON');$this->db->exec('PRAGMA busy_timeout=5000');
        @chmod($file,0600);
        if (!$new) {
            $tables=$this->db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            sort($tables);$expected=['canonical_aliases','canonical_meta','canonical_records','canonical_redirects','canonical_relations','canonical_versions'];
            $mediaExpected=array_merge($expected,['canonical_media_records','canonical_media_versions','canonical_media_files']);sort($mediaExpected);
            if($tables===$mediaExpected)$this->mediaSchema=true;
            elseif($tables!==$expected)throw new RuntimeException('Not an isolated canonical SQLite schema.');
        }
    }
    private function schema(bool $withMedia):void
    {
        $this->db->exec('CREATE TABLE canonical_meta (id INTEGER PRIMARY KEY CHECK(id=1), payload TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE canonical_records (id INTEGER PRIMARY KEY, slug TEXT UNIQUE NOT NULL, working_version_id INTEGER NOT NULL, published_version_id INTEGER NULL, seq INTEGER NOT NULL, payload TEXT NOT NULL, FOREIGN KEY(working_version_id) REFERENCES canonical_versions(id) DEFERRABLE INITIALLY DEFERRED, FOREIGN KEY(published_version_id) REFERENCES canonical_versions(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->exec('CREATE TABLE canonical_versions (id INTEGER PRIMARY KEY, record_id INTEGER NOT NULL, number INTEGER NOT NULL, seq INTEGER NOT NULL, payload TEXT NOT NULL, UNIQUE(record_id,number), FOREIGN KEY(record_id) REFERENCES canonical_records(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->exec('CREATE TABLE canonical_relations (id TEXT PRIMARY KEY, source_id INTEGER NOT NULL, target_id INTEGER NOT NULL, version_id INTEGER NULL, seq INTEGER NOT NULL, payload TEXT NOT NULL, FOREIGN KEY(source_id) REFERENCES canonical_records(id), FOREIGN KEY(target_id) REFERENCES canonical_records(id), FOREIGN KEY(version_id) REFERENCES canonical_versions(id))');
        $this->db->exec('CREATE TABLE canonical_aliases (id TEXT PRIMARY KEY,record_id INTEGER NOT NULL, lane TEXT NOT NULL,seq INTEGER NOT NULL,payload TEXT NOT NULL,FOREIGN KEY(record_id) REFERENCES canonical_records(id))');
        $this->db->exec('CREATE TABLE canonical_redirects (id INTEGER PRIMARY KEY,seq INTEGER NOT NULL,payload TEXT NOT NULL)');
        if($withMedia){
            $this->db->exec('CREATE TABLE canonical_media_records (id INTEGER PRIMARY KEY, storage_key TEXT UNIQUE NOT NULL, current_version_id INTEGER NOT NULL, seq INTEGER NOT NULL, payload TEXT NOT NULL, FOREIGN KEY(current_version_id) REFERENCES canonical_media_versions(id) DEFERRABLE INITIALLY DEFERRED)');
            $this->db->exec('CREATE TABLE canonical_media_versions (id INTEGER PRIMARY KEY, media_id INTEGER NOT NULL, version_number INTEGER NOT NULL, seq INTEGER NOT NULL, payload TEXT NOT NULL, UNIQUE(media_id,version_number), FOREIGN KEY(media_id) REFERENCES canonical_media_records(id) DEFERRABLE INITIALLY DEFERRED)');
            $this->db->exec('CREATE TABLE canonical_media_files (id TEXT PRIMARY KEY, media_id INTEGER NOT NULL, size INTEGER NOT NULL, sha256 TEXT NOT NULL, seq INTEGER NOT NULL, payload TEXT NOT NULL, FOREIGN KEY(media_id) REFERENCES canonical_media_records(id))');
            $this->mediaSchema=true;
        }
    }
    private function state():array
    {
        $raw=$this->db->query('SELECT payload FROM canonical_meta WHERE id=1')->fetchColumn();
        if (!is_string($raw)) { throw new RuntimeException('Canonical SQLite metadata missing.'); }
        $s=decode($raw);
        if(array_intersect(MEDIA_LISTS,array_keys($s))!==[]||($this->mediaSchema!==array_key_exists('media_meta',$s)))throw new LogicException('Canonical SQLite media state/schema mismatch.');
        $map=['records'=>'canonical_records','versions'=>'canonical_versions','relationships'=>'canonical_relations','legacy_redirects'=>'canonical_redirects'];
        if($this->mediaSchema)$map+=['media_records'=>'canonical_media_records','media_versions'=>'canonical_media_versions','media_files'=>'canonical_media_files'];
        foreach ($map as $field=>$table) {
            $s[$field]=[];
            foreach ($this->db->query('SELECT * FROM '.$table.' ORDER BY seq')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $p=decode($row['payload']);
                $indexes=match($field) {
                    'records'=>['id'=>'id','slug'=>'canonical_slug','working_version_id'=>'working_version_id','published_version_id'=>'published_version_id'],
                    'versions'=>['id'=>'id','record_id'=>'record_id','number'=>'number'],
                    'relationships'=>['source_id'=>'source_id','target_id'=>'target_id','version_id'=>'version_id'],
                    'media_records'=>['id'=>'id','storage_key'=>'storage_key','current_version_id'=>'current_version_id'],
                    'media_versions'=>['id'=>'id','media_id'=>'media_id','version_number'=>'version_number'],
                    'media_files'=>['id'=>'path','media_id'=>'media_id','size'=>'size','sha256'=>'sha256'],
                    default=>[],
                };
                foreach($indexes as $column=>$key) {
                    $value=$row[$column];
                    $stringIndex=in_array($column,['slug','storage_key','sha256'],true)||($field==='media_files'&&$column==='id');
                    if ($value!==null&&!$stringIndex) $value=(int)$value;
                    if (($p[$key]??null)!==$value) throw new LogicException('Canonical SQLite index/payload mismatch.');
                }
                $s[$field][]=$p;
            }
        }
        foreach (['legacy_routes'=>'legacy','canonical_aliases'=>'canonical'] as $field=>$lane) {
            $q=$this->db->prepare('SELECT id,record_id,payload FROM canonical_aliases WHERE lane=? ORDER BY seq');$q->execute([$lane]);
            $s[$field]=[];foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $p=decode($row['payload']);$key=$lane==='legacy'?'legacy_route':'slug';
                if ($row['id']!==$lane.':'.($p[$key]??'')||(int)$row['record_id']!==($p['record_id']??null)) throw new LogicException('Canonical SQLite alias index/payload mismatch.');
                $s[$field][]=$p;
            }
        }
        validateState($s);return $s;
    }
    private function sqlRows(array $s,string $table):array
    {
        $result=[];
        switch($table) {
            case 'canonical_records':
                foreach ($s['records'] as $i=>$r) $result[$r['id']]=[$r['id'],$r['canonical_slug'],$r['working_version_id'],$r['published_version_id']??null,$i,encode($r)];
                break;
            case 'canonical_versions':
                foreach ($s['versions'] as $i=>$r) $result[$r['id']]=[$r['id'],$r['record_id'],$r['number'],$i,encode($r)];
                break;
            case 'canonical_relations':
                $seen=[];
                foreach ($s['relationships'] as $i=>$r) {
                    $bytes=encode($r);$hash=hash('sha256',$bytes);$n=($seen[$hash]??0)+1;$seen[$hash]=$n;$id=$hash.':'.$n;
                    $result[$id]=[$id,$r['source_id'],$r['target_id'],$r['version_id']??null,$i,$bytes];
                }
                break;
            case 'canonical_aliases':
                foreach (['legacy_routes'=>['legacy','legacy_route'],'canonical_aliases'=>['canonical','slug']] as $field=>[$lane,$key]) {
                    foreach ($s[$field] as $i=>$r) {$id=$lane.':'.$r[$key];$result[$id]=[$id,$r['record_id'],$lane,$i,encode($r)];}
                }
                break;
            case 'canonical_redirects':
                foreach ($s['legacy_redirects'] as $i=>$r) $result[$i+1]=[$i+1,$i,encode($r)];
                break;
            case 'canonical_media_records':
                foreach($s['media_records'] as $i=>$r)$result[$r['id']]=[$r['id'],$r['storage_key'],$r['current_version_id'],$i,encode($r)];
                break;
            case 'canonical_media_versions':
                foreach($s['media_versions'] as $i=>$r)$result[$r['id']]=[$r['id'],$r['media_id'],$r['version_number'],$i,encode($r)];
                break;
            case 'canonical_media_files':
                foreach($s['media_files'] as $i=>$r)$result[$r['path']]=[$r['path'],$r['media_id'],$r['size'],$r['sha256'],$i,encode($r)];
                break;
        }
        return $result;
    }
    private function save(array $s,array $old):void
    {
        validateState($s);
        $spec=['canonical_records'=>['id','slug','working_version_id','published_version_id','seq','payload'],
            'canonical_versions'=>['id','record_id','number','seq','payload'],
            'canonical_relations'=>['id','source_id','target_id','version_id','seq','payload'],
            'canonical_aliases'=>['id','record_id','lane','seq','payload'],
            'canonical_redirects'=>['id','seq','payload']];
        if($this->mediaSchema)$spec+=['canonical_media_records'=>['id','storage_key','current_version_id','seq','payload'],
            'canonical_media_versions'=>['id','media_id','version_number','seq','payload'],
            'canonical_media_files'=>['id','media_id','size','sha256','seq','payload']];
        if($old!==[]){assertMediaBoundaryUnchanged($old,$s);SitePresentation\assertTransition($old,$s);}
        foreach ($spec as $table=>$columns) {
            $next=$this->sqlRows($s,$table);$prev=$old===[]?[]:$this->sqlRows($old,$table);
            $removed=array_diff_key($prev,$next);
            if ($removed!==[]&&in_array($table,['canonical_records','canonical_versions'],true)) { throw new LogicException('Canonical hard deletion not implemented.'); }
            if ($table==='canonical_versions') foreach ($prev as $id=>$row) if ($next[$id]!==$row) { throw new LogicException('Canonical revision is immutable.'); }
            $delete=$this->db->prepare('DELETE FROM '.$table.' WHERE id=?');
            foreach ($removed as $id=>$row) $delete->execute([$id]);
            $updates=implode(',',array_map(fn(string $c):string=>$c.'=excluded.'.$c,array_slice($columns,1)));
            $q=$this->db->prepare('INSERT INTO '.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).') ON CONFLICT(id) DO UPDATE SET '.$updates);
            foreach ($next as $id=>$row) if (!isset($prev[$id])||$prev[$id]!==$row) $q->execute($row);
        }
        $meta=array_diff_key($s,array_flip(array_merge(LISTS,MEDIA_LISTS)));
        $this->db->prepare('INSERT INTO canonical_meta(id,payload) VALUES(1,?) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload')->execute([encode($meta)]);
    }
    private function transaction(bool $write,callable $fn):mixed
    {
        $this->db->exec($write?'BEGIN IMMEDIATE':'BEGIN');
        try {$result=$fn();$this->db->exec('COMMIT');return $result;}
        catch (\Throwable $e) {try {$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $e;}
    }
    public function initialize(array $state):void
    {
        if (!$this->new) { throw new InvalidArgumentException('Canonical SQLite already exists.'); }
        $this->transaction(true,function()use($state):void {validateState($state);$this->schema(array_key_exists('media_meta',$state));$this->save($state,[]);});
    }
    public function read():array { return $this->transaction(false,fn():array=>$this->state()); }
    public function change(callable $fn):mixed
    {
        return $this->transaction(true,function()use($fn):mixed {
            $old=$this->state();$s=$old;$result=$fn($s);$s['generation']++;$this->save($s,$old);return $result;
        });
    }
}

/** Internal experimental storage contract. No HTTP, auth bypass, starter activation or legacy writes. */
final class Store
{
    private function __construct(private Backend $backend) {}
    private static function backend(string $driver,string $path,bool $new):Backend
    {
        $file=target($path,$new);
        return match($driver) {'json'=>new JsonBackend($file,$new),'sqlite'=>new SqliteBackend($file,$new),default=>throw new InvalidArgumentException('Unsupported isolated backend.')};
    }
    public static function fromPlan(string $driver,string $path,array $plan):self
    {
        return self::restore($driver,$path,initialState($plan));
    }
    public static function restore(string $driver,string $path,array $backup):self
    {
        validateState($backup);$backend=self::backend($driver,$path,true);$backend->initialize($backup);return new self($backend);
    }
    public static function open(string $driver,string $path):self
    {
        $store=new self(self::backend($driver,$path,false));$store->backup();return $store;
    }
    public function backup():array { return $this->backend->read(); }
    public function editor(int $id):?array
    {
        $s=$this->backup();$r=keyed($s['records'])[$id]??null;
        if ($r===null) { return null; }
        return self::editorRecord($s,$r,keyed($s['versions']));
    }
    private static function editorRecord(array $s,array $record,array $versions):array
    {
        $id=$record['id'];
        return ['record'=>$record,'working'=>$versions[$record['working_version_id']],
            'published'=>$record['published_version_id']===null?null:$versions[$record['published_version_id']],
            'relations'=>self::editableRelations($s,$record),
            'history'=>array_values(array_filter($versions,fn(array $v):bool=>$v['record_id']===$id))];
    }
    /** Origin lookup is only a namespaced alias; no native store read. */
    public function editorByOrigin(string $namespace,int $nativeId):?array
    {
        $id=\HybridCms\CanonicalEditorialMigration\globalId($namespace,$nativeId);
        $s=$this->backup();$r=keyed($s['records'])[$id]??null;
        if ($r===null||($r['origin']['namespace']??null)!==$namespace||($r['origin']['id']??null)!==$nativeId) return null;
        return self::editorRecord($s,$r,keyed($s['versions']));
    }
    /** Shared private editor list: one record per identity; the role is a filter, not an editor. */
    public function editorIndex():array
    {
        $s=$this->backup();$versions=keyed($s['versions']);$out=[];
        foreach ($s['records'] as $r) {
            $w=$versions[$r['working_version_id']];$f=$w['payload']['fields'];
            $out[]=['id'=>$r['id'],'edit_version'=>$r['edit_version'],'title'=>$f['title']??'',
                'slug'=>$r['pending_slug']??$r['canonical_slug'],'role'=>$f['role']??'',
                'facets'=>self::facets($w['payload']),'published_version_id'=>$r['published_version_id']];
        }
        return $out;
    }
    /**
     * Private, derived worklist for incomplete editorial facts on the current working
     * revision. The list is deliberately not another database or a release gate.
     * Only the trusted editorial controller may expose it; no public projection calls it.
     * @return list<array{id:int,edit_version:int,title:string,role:string,tasks:list<string>}>
     */
    public function editorialQualityQueue():array
    {
        $state=$this->backup();$versions=keyed($state['versions']);$result=[];
        foreach ($state['records'] as $record) {
            $fields=$versions[$record['working_version_id']]['payload']['fields'];
            $role=$fields['role']??'';
            if (!in_array($role,['post','page','project','chapter','topic','category','place','chronology','source','reference','service','collection'],true)) continue;
            $tasks=[];
            if (!is_string($fields['summary']??null)||trim($fields['summary'])==='') $tasks[]='missing_summary';
            if (in_array($role,['post','chapter'],true)&&(!is_string($fields['body']??null)||trim($fields['body'])==='')) $tasks[]='missing_body';
            if ($role==='chapter') {
                $hasParent=false;
                foreach (self::editableRelations($state,$record) as $edge) {
                    if (in_array($edge['relation'],['partOf','parent','childOf'],true)) {$hasParent=true;break;}
                }
                if (!$hasParent) $tasks[]='missing_chapter_parent';
            }
            if ($tasks!==[]) $result[]=['id'=>$record['id'],'edit_version'=>$record['edit_version'],
                'title'=>(string)($fields['title']??''),'role'=>$role,'tasks'=>$tasks];
        }
        return $result;
    }
    /** Single snapshot for public detail/list/related views, never the active working role or draft edges. */
    public function publicIndex():array { return self::projectPublicSnapshot($this->backup()); }
    /** Public-only projection of one already acquired canonical state. No second storage read. */
    public static function projectPublicSnapshot(array $s,?int $asOf=null):array
    {
        $asOf??=time();$records=keyed($s['records']);$versions=keyed($s['versions']);$public=[];
        foreach ($records as $id=>$row) {
            $view=self::publicRecord($s,$id,$records,$versions,$asOf);
            if ($view!==null) $public[$id]=$view;
        }
        $relations=[];
        foreach ($s['relationships'] as $edge) {
            if ($edge['lane']==='published'&&isset($public[$edge['source_id']],$public[$edge['target_id']])) {
                $relations[]=array_intersect_key($edge,array_flip(['source_id','target_id','relation','detail']));
            }
        }
        return ['records'=>array_values($public),'relations'=>$relations];
    }
    private static function publicRecord(array $s,int $id,?array $records=null,?array $versions=null,?int $asOf=null):?array
    {
        $records??=keyed($s['records']);$versions??=keyed($s['versions']);$r=$records[$id]??null;
        if ($r===null||$r['published_version_id']===null) { return null; }
        $v=$versions[$r['published_version_id']];$f=$v['payload']['fields'];
        // Comments are only projected within a published parent article. They have no standalone public route.
        if (($f['role']??null)===Comments\ROLE||!workflowPublic($v['payload'],$asOf??time())) { return null; }
        // Only explicitly projected public fields and verified locality metadata, never arbitrary attributes.
        $place=placeFacet($f['attributes']['place']??null);
        $f=array_intersect_key($f,array_flip(['role','title','summary','body','format','layout','image','target']));
        $f['slug']=$r['canonical_slug'];
        $public=['id'=>$id,'published_version_id'=>$v['id'],'fields'=>$f,'facets'=>self::facets($v['payload'])];
        if ($place!==null) $public['place']=$place;
        return $public;
    }
    /** A separate *view* of ordinary canonical published records, not another storage collection.
     * Each whitelisted comment is scoped to exactly one currently public article identity.
     */
    public static function projectCommentsSnapshot(array $s,?int $asOf=null):array
    {
        $asOf??=time();$records=keyed($s['records']);$versions=keyed($s['versions']);$edges=[];$result=[];
        foreach($s['relationships'] as $edge)if($edge['lane']==='published')$edges[$edge['source_id']][]=$edge;
        foreach($records as $id=>$row){
            $pin=$row['published_version_id'];
            if($pin===null)continue;$v=$versions[$pin];$p=$v['payload'];
            if(($p['fields']['role']??null)!==Comments\ROLE||!workflowPublic($p,$asOf))continue;
            try{
                $parent=Comments\parentId($edges[$id]??[]);
                $item=self::publicRecord($s,$parent,$records,$versions,$asOf);
                if($item===null||!Comments\articleRole($item['fields']['role']??null))continue;
                $comment=Comments\displayFields($p);
            }catch(InvalidArgumentException){continue;}
            $result[$parent][] = ['record_id'=>$id,'parent_id'=>$parent,'published_version_id'=>$pin,'display'=>$comment];
        }
        $counts=[];foreach($result as $comments)foreach($comments as $comment){$key=$comment['display']['id'];$counts[$key]=($counts[$key]??0)+1;}
        foreach($result as &$comments){
            // Corrupt/restored duplicate archive IDs never expand the public output.
            $comments=array_values(array_filter($comments,static fn(array $c):bool=>$counts[$c['display']['id']]===1));
            usort($comments,static fn(array $a,array $b):int=>$a['display']['id']<=>$b['display']['id']?:$a['record_id']<=>$b['record_id']);
        }
        unset($comments);return $result;
    }
    public function publicComments(int $parent):array
    {
        return self::projectCommentsSnapshot($this->backup())[$parent]??[];
    }
    public function publicBySlug(string $slug):?array { return self::publicSlugFromSnapshot($this->backup(),$slug); }
    public static function publicSlugFromSnapshot(array $s,string $slug,?int $asOf=null):?array
    {
        $asOf??=time();
        foreach ($s['records'] as $r) if ($r['canonical_slug']===$slug) {return self::publicRecord($s,$r['id'],null,null,$asOf);}
        foreach ($s['canonical_aliases'] as $a) if ($a['slug']===$slug) {return self::publicRecord($s,$a['record_id'],null,null,$asOf);}
        return null;
    }
    /** Internal normalized exact alias/redirect lookup; never exposes a private pin or follows external URLs. */
    public function publicByLegacyRoute(string $route):?array { return self::publicLegacyRouteFromSnapshot($this->backup(),$route); }
    public static function publicLegacyRouteFromSnapshot(array $s,string $route,?int $asOf=null):?array
    {
        $asOf??=time();$aliases=keyed($s['legacy_routes'],'legacy_route');$redirects=[];
        foreach ($s['legacy_redirects'] as $r) if (is_string($r['old_path']??null)&&is_string($r['new_path']??null)) $redirects[$r['old_path']]=$r['new_path'];
        $seen=[];
        for ($i=0;$i<12;$i++) {
            if ($route===''||str_starts_with($route,'//')||preg_match('/\A[a-zA-Z][a-zA-Z0-9+.-]*:/D',$route)||str_contains($route,'\\')) return null;
            if (!str_starts_with($route,'/')) $route='/'.$route;
            $route=explode('#',$route,2)[0];
            if (isset($seen[$route])) return null;$seen[$route]=true;
            if (isset($aliases[$route])) return self::publicRecord($s,$aliases[$route]['record_id'],null,null,$asOf);
            if (!isset($redirects[$route])) return null;$route=$redirects[$route];
        }
        return null;
    }
    public function publicPlaces():array
    {
        $s=$this->backup();$records=keyed($s['records']);$versions=keyed($s['versions']);$out=[];$asOf=time();
        foreach ($records as $id=>$row) {
            $public=self::publicRecord($s,$id,$records,$versions,$asOf);
            if ($public!==null&&isset($public['place'])) {
                $out[]=['id'=>$id,'slug'=>$public['fields']['slug'],'title'=>$public['fields']['title'],
                    'published_version_id'=>$public['published_version_id'],'place'=>$public['place']];
            }
        }
        return $out;
    }
    public function publicRelations(int $id):array
    {
        $s=$this->backup();$records=keyed($s['records']);$versions=keyed($s['versions']);$asOf=time();
        if (self::publicRecord($s,$id,$records,$versions,$asOf)===null) return [];
        return array_values(array_filter($s['relationships'],fn(array $r):bool=>$r['source_id']===$id&&$r['lane']==='published'&&self::publicRecord($s,$r['target_id'],$records,$versions,$asOf)!==null));
    }
    private static function position(array $s,int $id,int $expected):int
    {
        foreach ($s['records'] as $index=>$r) if ($r['id']===$id) {
            if ($r['edit_version']!==$expected) { throw new EditConflictException('Canonical edit conflict.'); }return $index;
        }
        throw new InvalidArgumentException('Canonical record absent.');
    }
    private static function allowedSlug(array $s,string $address,int $id):void
    {
        slug($address);foreach ($s['records'] as $r) if ($r['id']!==$id&&$r['canonical_slug']===$address) throw new InvalidArgumentException('Canonical slug occupied.');
        foreach ($s['canonical_aliases'] as $a) if ($a['record_id']!==$id&&$a['slug']===$address) throw new InvalidArgumentException('Canonical slug reserved by alias.');
    }
    private static function fields(array $input,array $previous,string $address):array
    {
        $allowed=['role','title','slug','summary','body','format','layout','image','target','attributes'];
        if (array_diff(array_keys($input),$allowed)!==[]) throw new InvalidArgumentException('Unknown editor field.');
        if (is_array($input['attributes']??null)&&array_intersect_key($input['attributes'],array_fill_keys(Workflow\FIELDS,true))!==[]) {
            throw new InvalidArgumentException('Use dedicated editorial workflow metadata, not attributes.');
        }
        // A field-only change must not erase unrelated type-specific attributes.
        if (isset($input['attributes'])&&is_array($input['attributes'])&&is_array($previous['attributes']??null)) {
            $input['attributes']=array_replace($previous['attributes'],$input['attributes']);
        }
        $f=array_replace($previous,$input,['slug'=>$address,'status'=>'draft']);
        if (!is_string($f['role']??null)||preg_match('/\A[a-z][a-z0-9_-]{0,40}\z/D',$f['role'])!==1
            ||!is_string($f['title']??null)||trim($f['title'])===''||strlen($f['title'])>180) throw new InvalidArgumentException('Canonical role/title invalid.');
        foreach (['summary'=>10000,'body'=>1048576,'format'=>32,'layout'=>128,'image'=>2048,'target'=>2048] as $key=>$limit) {
            if (!isset($f[$key])) continue;
            if (!is_string($f[$key])||strlen($f[$key])>$limit||!mb_check_encoding($f[$key],'UTF-8')) throw new InvalidArgumentException('Invalid canonical text field.');
        }
        if (isset($f['attributes'])&&(!is_array($f['attributes'])||strlen(encode($f['attributes']))>65536)) throw new InvalidArgumentException('Invalid editable metadata.');
        if(is_array($f['attributes']??null)&&array_key_exists('presentation',$f['attributes'])){
            $facet=Presentation\validate($f['attributes']['presentation']);
            if(array_key_exists('layout',$input)&&$input['layout']!==$facet['type'])throw new InvalidArgumentException('Canonical layout marker conflicts with facet.');
            $f=Presentation\apply($f,$facet);
        }
        return $f;
    }
    private static function appendRevision(array &$s,array &$r,array $payload,string $event,string $actor):int
    {
        if (trim($actor)===''||strlen($actor)>180) throw new InvalidArgumentException('Canonical actor required.');
        $id=$s['next_version_id']++;$number=$r['edit_version']+1;
        $v=['id'=>$id,'record_id'=>$r['id'],'number'=>$number,'origin'=>null,'metadata'=>[
            'event'=>$event,'created_at'=>gmdate('c'),'actor'=>$actor],'payload'=>$payload];
        $s['versions'][]=$v;$r['working_version_id']=$id;$r['edit_version']=$number;return $id;
    }
    /** Absence of a relation edit preserves assignments; an explicit [] clears them. */
    private static function editableRelations(array $s,array $record):array
    {
        $id=$record['id'];$lane='working';
        if (!($record['working_relations_defined']??false)&&($record['migration_origin_record']['working_copy']??null)===null) {
            $lane='current';
        }
        return array_values(array_filter($s['relationships'],fn(array $e):bool=>$e['source_id']===$id&&$e['lane']===$lane));
    }
    private static function facets(array $payload):array
    {
        $f=$payload['fields'];$x=$payload['extensions']??[];
        $facets=\HybridCms\CanonicalEditorialMigration\editorialFacets(['type'=>$f['role']??'','body'=>$f['body']??'']+$x);
        if (isset($f['attributes']['place'])) $facets[]='place';
        if(Presentation\fromFields($f)!==null)$facets[]='presentation';
        return array_values(array_unique($facets));
    }
    private static function setRelations(array &$s,int $source,array $targets,string $lane,int $version):void
    {
        $records=keyed($s['records']);$seen=[];$edges=[];
        foreach ($targets as $target) {
            $id=$target['target_id']??null;$relation=$target['relation']??null;
            if (!is_int($id)||!isset($records[$id])||!is_string($relation)||preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,31}\z/D',$relation)!==1) throw new InvalidArgumentException('Canonical relationship invalid.');
            $detail=$target['detail']??null;
            if ($detail!==null&&(!is_string($detail)||strlen($detail)>100)) throw new InvalidArgumentException('Invalid canonical relationship qualifier.');
            $hierarchy=in_array($relation,['partOf','parent','childOf','belongsTo'],true);
            if ($hierarchy&&$id===$source) throw new InvalidArgumentException('A record cannot be its own hierarchical parent.');
            $key=$id.':'.$relation.':'.($detail??'');if (isset($seen[$key])) continue;$seen[$key]=true;
            $e=['source_id'=>$source,'target_id'=>$id,'relation'=>$relation,'lane'=>$lane,'version_id'=>$version];
            if ($detail!==null) $e['detail']=$detail;
            $edges[]=$e;$e['lane']='history';$edges[]=$e;
        }
        $s['relationships']=array_values(array_filter($s['relationships'],fn(array $e):bool=>!($e['source_id']===$source&&($e['lane']===$lane||($lane==='working'&&$e['lane']==='current')))));
        foreach($edges as $edge) if ($edge['lane']!=='history'||!in_array($edge,$s['relationships'],true)) $s['relationships'][]=$edge;
        // Reject newly introduced hierarchy cycles. Working references include inherited live/current assignments.
        $graph=[];$effective=[];
        if ($lane==='working') foreach ($s['records'] as $record) array_push($effective,...self::editableRelations($s,$record));
        else $effective=array_filter($s['relationships'],fn(array $edge):bool=>$edge['lane']===$lane);
        foreach ($effective as $edge) {
            if (in_array($edge['relation'],['partOf','parent','childOf','belongsTo'],true)) $graph[$edge['source_id']][]=$edge['target_id'];
        }
        foreach ($graph[$source]??[] as $target) {
            $stack=[$target];$seen=[];
            while ($stack!==[]) {
                $node=array_pop($stack);
                if ($node===$source) throw new InvalidArgumentException('Canonical hierarchical relationship cycle.');
                if (isset($seen[$node])) continue;$seen[$node]=true;
                array_push($stack,...($graph[$node]??[]));
            }
        }
    }
    /** One typed-record editor save for any semantic role; no classic/structured writing methods. */
    public function saveDraft(?int $id,int $expected,array $input,?array $relations,string $actor,?array $workflow=null):int
    {
        return $this->backend->change(function(array &$s)use($id,$expected,$input,$relations,$actor,$workflow):int{
            if ($id===null) {
                if ($expected!==0) throw new EditConflictException('Canonical create conflict.');
                $id=$s['next_record_id']++;$address=slug($input['slug']??null);self::allowedSlug($s,$address,$id);
                $r=['id'=>$id,'origin'=>null,'semantic_role'=>'','semantic_facets'=>[],'canonical_slug'=>$address,'published_version_id'=>null,'working_version_id'=>0,'edit_version'=>0];
                $payload=['fields'=>[],'extensions'=>[],'source_keys'=>[]];$index=count($s['records']);$relations??=[];
            } else {
                $index=self::position($s,$id,$expected);$r=$s['records'][$index];$relations??=self::editableRelations($s,$r);
                $payload=keyed($s['versions'])[$r['working_version_id']]['payload'];
                $address=slug($input['slug']??($r['pending_slug']??$r['canonical_slug']));self::allowedSlug($s,$address,$id);
            }
            if(($payload['fields']['role']??null)===Comments\ROLE&&($input['role']??Comments\ROLE)!==Comments\ROLE)throw new InvalidArgumentException('Comment role cannot be converted into a standalone public article.');
            $payload['fields']=self::fields($input,$payload['fields'],$address);
            // Old invalid workflow is preserved on unrelated draft edits; an explicit change must fully validate.
            if ($workflow!==null) $payload=patchWorkflow($payload,$workflow);
            // Legacy payload shape is immutable in the migrated revision; new edits use canonical fields.
            $payload['source_keys']=[];$r['pending_slug']=$address;$r['semantic_role']=$payload['fields']['role'];
            $r['semantic_facets']=self::facets($payload);$r['working_relations_defined']=true;
            $newId=self::appendRevision($s,$r,$payload,'draft_saved',$actor);
            $s['records'][$index]=$r;self::setRelations($s,$id,$relations,'working',$newId);return $id;
        });
    }
    public function publish(int $id,int $expected,string $actor):void
    {
        $this->backend->change(function(array &$s)use($id,$expected,$actor):void {
            $index=self::position($s,$id,$expected);$r=$s['records'][$index];
            $payload=keyed($s['versions'])[$r['working_version_id']]['payload'];
            $address=$r['pending_slug']??$r['canonical_slug'];self::allowedSlug($s,$address,$id);
            validatedWorkflow($payload);
            if(($payload['fields']['role']??null)===Comments\ROLE){
                $display=Comments\displayFields($payload);
                $versions=keyed($s['versions']);
                foreach($s['records'] as $other){
                    if($other['id']===$id||$other['published_version_id']===null)continue;
                    $otherPayload=$versions[$other['published_version_id']]['payload'];
                    if(($otherPayload['fields']['role']??null)===Comments\ROLE&&($otherPayload['fields']['attributes']['comment']['archive_id']??null)===$display['id']){
                        throw new InvalidArgumentException('Duplicate published historical comment identity.');
                    }
                }
                $parent=Comments\parentId(self::editableRelations($s,$r));
                $item=self::publicRecord($s,$parent);
                if($item===null||!Comments\articleRole($item['fields']['role']??null))throw new InvalidArgumentException('Comment parent is not a public article.');
            }
            $fields=self::fields([], $payload['fields'],$address);placeFacet($fields['attributes']['place']??null,true);
            $fields['status']='published';$payload['fields']=$fields;$payload['source_keys']=[];
            // Explicit publication overrides a legacy draft/withdrawal/trash state, never silently schedules it.
            $payload['extensions']['editorial_lifecycle']='published';$payload['extensions']['editorial_trashed']='';
            $old=$r['canonical_slug'];
            if ($old!==$address) {
                self::allowedSlug($s,$old,$id);$aliases=keyed($s['canonical_aliases'],'slug');
                $aliases[$old]=['slug'=>$old,'record_id'=>$id,'status'=>301];$s['canonical_aliases']=array_values($aliases);
            }
            $r['canonical_slug']=$address;unset($r['pending_slug']);
            $new=self::appendRevision($s,$r,$payload,'published',$actor);$r['published_version_id']=$new;
            $relations=self::editableRelations($s,$r);
            $s['records'][$index]=$r;self::setRelations($s,$id,$relations,'published',$new);
        });
    }
    /** Reviewed coordinate-only publication must never accidentally publish a different pending narrative.
     *  One atomic canonical update pins the metadata revision, and retains/rebases any private working text.
     */
    public function publishPlaceFacet(int $id,int $expected,array $place,string $actor):void
    {
        $facet=placeFacet($place,true);
        $this->backend->change(function(array &$s)use($id,$expected,$facet,$actor):void {
            $i=self::position($s,$id,$expected);$r=$s['records'][$i];
            $versions=keyed($s['versions']);$oldPin=$r['published_version_id'];
            if ($oldPin===null||self::publicRecord($s,$id)===null) throw new InvalidArgumentException('Published place-page identity required.');
            $public=$versions[$oldPin]['payload'];$working=$versions[$r['working_version_id']]['payload'];
            $different=$r['working_version_id']!==$oldPin;
            $workingRelations=self::editableRelations($s,$r);
            $publicRelations=array_values(array_filter($s['relationships'],fn(array $e):bool=>$e['source_id']===$id&&$e['lane']==='published'));
            $public['fields']['attributes']=array_replace(is_array($public['fields']['attributes']??null)?$public['fields']['attributes']:[],['place'=>$facet]);
            $public['source_keys']=[];
            $published=self::appendRevision($s,$r,$public,'published_place_facet',$actor);$r['published_version_id']=$published;
            $r['semantic_facets']=self::facets($public);$s['records'][$i]=$r;
            self::setRelations($s,$id,$publicRelations,'published',$published);
            if ($different) {
                $working['fields']['attributes']=array_replace(is_array($working['fields']['attributes']??null)?$working['fields']['attributes']:[],['place'=>$facet]);
                $working['source_keys']=[];
                $draft=self::appendRevision($s,$r,$working,'working_place_facet_rebased',$actor);$r['working_relations_defined']=true;
                self::setRelations($s,$id,$workingRelations,'working',$draft);
            } else {
                $r['working_relations_defined']=true;$s['records'][$i]=$r;
                self::setRelations($s,$id,$workingRelations,'working',$published);
            }
            $s['records'][$i]=$r;
        });
    }
    /** Metadata-only pointer rebind: preserve every relation and current lane.
     * No graph change, no deduplication and no replacement of historical evidence.
     */
    private static function rebindLayoutLane(array &$s,int $id,string $lane,int $version):void
    {
        $history=[];
        foreach($s['relationships'] as &$edge){
            if($edge['source_id']!==$id||$edge['lane']!==$lane)continue;
            if(($edge['version_id']??null)!==null){$old=$edge;$old['lane']='history';$history[]=$old;}
            $edge['version_id']=$version;$new=$edge;$new['lane']='history';$history[]=$new;
        }unset($edge);
        foreach($history as $edge)if(!in_array($edge,$s['relationships'],true))$s['relationships'][]=$edge;
    }

    private static function layoutPayload(array $payload,array $facet):array
    {
        $payload['fields']=Presentation\apply($payload['fields'],$facet);
        $payload['source_keys']=[];return $payload;
    }

    /**
     * Reviewed layout-only import in one transaction. Each exact identity and
     * optimistic version is preflighted; an unpublished record stays unpublished.
     * Every original title/body/status and distinct working pin is retained.
     * Internal migration API, not an authenticated public/editor endpoint.
     */
    public function migrateLayoutFacets(array $changes,string $actor):int
    {
        if(!array_is_list($changes)||count($changes)>1000)throw new InvalidArgumentException('Invalid layout migration batch.');
        try{return $this->backend->change(function(array &$s)use($changes,$actor):int{
            $prepared=[];$versions=keyed($s['versions']);
            foreach($changes as $change){
                if(!is_array($change)||array_diff(array_keys($change),['id','expected','facet'])!==[]
                    ||!is_int($change['id']??null)||!is_int($change['expected']??null)||isset($prepared[$change['id']]))
                    throw new InvalidArgumentException('Invalid or duplicate layout migration identity.');
                $id=$change['id'];$i=self::position($s,$id,$change['expected']);$r=$s['records'][$i];
                $facet=Presentation\validate($change['facet']??null);
                $work=$versions[$r['working_version_id']]['payload'];$pin=$r['published_version_id'];
                $public=$pin===null?null:$versions[$pin]['payload'];
                $workNeeded=Presentation\migrationNeeded($work['fields'],$facet);
                $publicNeeded=$public!==null&&Presentation\migrationNeeded($public['fields'],$facet);
                $prepared[$id]=[$i,$r,$work,$public,$facet,$workNeeded,$publicNeeded];
            }
            $count=0;
            foreach($prepared as $id=>[$i,$r,$work,$public,$facet,$workNeeded,$publicNeeded]){
                if(!$workNeeded&&!$publicNeeded)continue;
                $count++;$shared=$r['working_version_id']===$r['published_version_id'];
                if($publicNeeded){
                    $pin=self::appendRevision($s,$r,self::layoutPayload($public,$facet),'migrated_published_layout',$actor);
                    $r['published_version_id']=$pin;self::rebindLayoutLane($s,$id,'published',$pin);
                    if($shared)self::rebindLayoutLane($s,$id,'working',$pin);
                }
                // appendRevision advances the working pointer; independently
                // preserve and rebase any former distinct private working copy.
                if(!$shared&&($workNeeded||$publicNeeded)){
                    $pin=self::appendRevision($s,$r,self::layoutPayload($work,$facet),'migrated_working_layout',$actor);
                    self::rebindLayoutLane($s,$id,'working',$pin);
                }
                $r['semantic_facets']=array_values(array_unique([...$r['semantic_facets'],'presentation']));
                $s['records'][$i]=$r;
            }
            if($count===0)throw new Presentation\AlreadyEqual('Layout migration already equal.');
            return $count;
        });}catch(Presentation\AlreadyEqual){return 0;}
    }

    /** Layout-only working revision; publishing is a separate optimistic action. */
    public function saveLayoutDraft(int $id,int $expected,array $raw,string $actor):bool
    {
        $facet=Presentation\validate($raw);
        try{return $this->backend->change(function(array &$s)use($id,$expected,$facet,$actor):bool{
            $i=self::position($s,$id,$expected);$r=$s['records'][$i];$work=keyed($s['versions'])[$r['working_version_id']]['payload'];
            if(\HybridCms\CanonicalEditorialMigration\sameSemantic(Presentation\fromFields($work['fields']),$facet))
                throw new Presentation\AlreadyEqual('Working layout already equal.');
            $version=self::appendRevision($s,$r,self::layoutPayload($work,$facet),'layout_draft_saved',$actor);
            self::rebindLayoutLane($s,$id,'working',$version);
            $r['semantic_facets']=array_values(array_unique([...$r['semantic_facets'],'presentation']));$s['records'][$i]=$r;return true;
        });}catch(Presentation\AlreadyEqual){return false;}
    }

    /** Publish only the working layout, never the pending narrative/status. */
    public function publishLayoutDraft(int $id,int $expected,string $actor):bool
    {
        try{return $this->backend->change(function(array &$s)use($id,$expected,$actor):bool{
            $i=self::position($s,$id,$expected);$r=$s['records'][$i];$versions=keyed($s['versions']);
            if($r['published_version_id']===null||self::publicRecord($s,$id)===null)
                throw new InvalidArgumentException('Published page required for layout-only publication.');
            $work=$versions[$r['working_version_id']]['payload'];$public=$versions[$r['published_version_id']]['payload'];
            $facet=Presentation\fromFields($work['fields']);
            if($facet===null)throw new InvalidArgumentException('Working layout facet absent.');
            if(\HybridCms\CanonicalEditorialMigration\sameSemantic(Presentation\fromFields($public['fields']),$facet))
                throw new Presentation\AlreadyEqual('Published layout already equal.');
            $pin=self::appendRevision($s,$r,self::layoutPayload($public,$facet),'layout_published',$actor);
            $r['published_version_id']=$pin;self::rebindLayoutLane($s,$id,'published',$pin);
            $version=self::appendRevision($s,$r,self::layoutPayload($work,$facet),'layout_working_rebased',$actor);
            self::rebindLayoutLane($s,$id,'working',$version);
            $r['semantic_facets']=array_values(array_unique([...$r['semantic_facets'],'presentation']));$s['records'][$i]=$r;return true;
        });}catch(Presentation\AlreadyEqual){return false;}
    }

    /** Internal owner-only settings editor. No generic content identity or public route. */
    public function sitePresentationEditor(SitePresentation\OwnerAccess $owner):?array
    {
        return $this->backup()[SitePresentation\KEY]??null;
    }

    private static function siteSettingsExpected(array $s,int $expected):array
    {
        $settings=$s[SitePresentation\KEY]??null;
        if(!is_array($settings))throw new InvalidArgumentException('Canonical site settings absent.');
        if($settings['working_id']!==$expected)throw new EditConflictException('Site settings edit conflict.');
        return $settings;
    }

    public function saveSitePresentationDraft(int $expected,array $orders,?string $siteName,SitePresentation\OwnerAccess $owner):bool
    {
        try{return $this->backend->change(function(array &$s)use($expected,$orders,$siteName,$owner):bool{
            $settings=self::siteSettingsExpected($s,$expected);
            $previous=$settings['versions'][$expected-1]['value'];
            $value=SitePresentation\reordered($previous,$orders,$siteName);
            if(\HybridCms\CanonicalEditorialMigration\sameSemantic($previous,$value))throw new SitePresentation\NoChange('Settings already equal.');
            $id=$settings['next_id']++;
            $settings['versions'][]=['id'=>$id,'event'=>'draft_saved','actor'=>$owner->actor,'created_at'=>gmdate('c'),'value'=>$value];
            $settings['working_id']=$id;$s[SitePresentation\KEY]=$settings;return true;
        });}catch(SitePresentation\NoChange){return false;}
    }

    public function publishSitePresentation(int $expected,SitePresentation\OwnerAccess $owner):bool
    {
        try{return $this->backend->change(function(array &$s)use($expected,$owner):bool{
            $settings=self::siteSettingsExpected($s,$expected);
            if($settings['published_id']===$expected)throw new SitePresentation\NoChange('Settings already published.');
            $id=$settings['next_id']++;
            $settings['versions'][]=['id'=>$id,'event'=>'published','actor'=>$owner->actor,'created_at'=>gmdate('c'),
                'value'=>$settings['versions'][$expected-1]['value']];
            $settings['working_id']=$id;$settings['published_id']=$id;$s[SitePresentation\KEY]=$settings;return true;
        });}catch(SitePresentation\NoChange){return false;}
    }

    public function withdraw(int $id,int $expected,string $actor):void
    {
        $this->backend->change(function(array &$s)use($id,$expected,$actor):void {
            $i=self::position($s,$id,$expected);$r=$s['records'][$i];
            $payload=keyed($s['versions'])[$r['working_version_id']]['payload'];$payload['fields']['status']='withdrawn';$payload['source_keys']=[];
            $relations=self::editableRelations($s,$r);
            $new=self::appendRevision($s,$r,$payload,'withdrawn',$actor);$r['published_version_id']=null;$r['working_relations_defined']=true;
            $s['records'][$i]=$r;self::setRelations($s,$id,$relations,'working',$new);
            $s['relationships']=array_values(array_filter($s['relationships'],fn(array $e):bool=>!($e['source_id']===$id&&$e['lane']==='published')));
        });
    }
}
