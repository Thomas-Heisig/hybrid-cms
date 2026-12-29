<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// A temporary owner-checked CLI may live outside a deployed Core; the instance must be selected explicitly.
$instance=getenv('CMS_INSTANCE_ROOT');
$instance=is_string($instance)&&$instance!==''?realpath($instance):dirname(__DIR__,2);
if(!is_string($instance)||!is_file($instance.'/core/app/split-runtime.php')){fwrite(STDERR,"CMS_INSTANCE_ROOT muss eine geprüfte CMS-Instanz bezeichnen.\n");exit(1);}
require_once $instance.'/core/app/split-runtime.php';
require_once $instance.'/core/app/chronology.php';

// Owner-only, explicit offline operator. No web/MCP exposure; no network, SQL or PHP from a package.
const NATIVE_SYNC_LIMIT=100;
const NATIVE_SYNC_BYTES=16777216;
function nsJson(mixed $v):string{return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
function nsHash(mixed $v):string{return hash('sha256',nsJson($v));}
function nsError(string $reason):never{throw new InvalidArgumentException($reason);}
function nsAssert(bool $ok,string $reason):void{if(!$ok)nsError($reason);}
function nsId(mixed $v):bool{return is_string($v)&&preg_match('/\A[a-f0-9]{32}\z/D',$v)===1;}
function nsDigest(mixed $v):bool{return is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v)===1;}
function nsKeys(array $a,array $keys):bool{return array_diff(array_keys($a),$keys)===[]&&count($a)===count($keys);}
function nsRead(string $file):array {
 nsAssert(is_file($file)&&!is_link($file)&&is_readable($file)&&filesize($file)<=NATIVE_SYNC_BYTES,'Ungültige Paketdatei.');
 $raw=file_get_contents($file,false,null,0,NATIVE_SYNC_BYTES+1);
 nsAssert(is_string($raw)&&strlen($raw)<=NATIVE_SYNC_BYTES,'Paket zu groß.');
 $v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);nsAssert(is_array($v),'Ungültiges Paket.');return $v;
}
function nsWrite(array $data):void{$raw=nsJson($data);nsAssert(strlen($raw)<=NATIVE_SYNC_BYTES,'Paket zu groß.');echo $raw."\n";}
function nsRows(PDO $db,string $sql,array $p):array{$q=$db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
function nsOne(PDO $db,string $sql,array $p):?array{$r=nsRows($db,$sql,$p);return $r[0]??null;}
function nsPublicMap(PDO $db,string $site):array {
 $now=gmdate('Y-m-d\TH:i:s\Z');
 $rows=nsRows($db,"SELECT i.content_id,v.version_id,v.version_no,v.slug,v.role_key,v.language FROM content_items i JOIN content_publications p ON p.site_id=i.site_id AND p.content_id=i.content_id JOIN content_versions v ON v.site_id=p.site_id AND v.version_id=p.version_id AND v.content_id=p.content_id
 WHERE i.site_id=? AND i.deleted_at IS NULL AND v.lifecycle='published' AND COALESCE(p.published_at,p.scheduled_at)<=? AND (p.expires_at IS NULL OR p.expires_at>?)
 AND p.version_id=(SELECT pp.version_id FROM content_publications pp JOIN content_versions vv ON vv.site_id=pp.site_id AND vv.version_id=pp.version_id AND vv.content_id=pp.content_id WHERE pp.site_id=i.site_id AND pp.content_id=i.content_id AND vv.lifecycle='published' AND COALESCE(pp.published_at,pp.scheduled_at)<=? AND (pp.expires_at IS NULL OR pp.expires_at>?) ORDER BY COALESCE(pp.published_at,pp.scheduled_at) DESC,vv.version_no DESC LIMIT 1)
 AND COALESCE(json_type(v.metadata_json,'$.public_unlisted'),'')<>'true' ORDER BY i.content_id",[$site,$now,$now,$now,$now]);
 return array_column($rows,null,'content_id');
}
function nsVersion(PDO $db,string $site,string $id,string $vid):array {
 $r=nsOne($db,'SELECT v.*,p.published_at,p.scheduled_at,p.expires_at,p.route FROM content_versions v JOIN content_publications p ON p.site_id=v.site_id AND p.content_id=v.content_id AND p.version_id=v.version_id WHERE v.site_id=? AND v.content_id=? AND v.version_id=?',[$site,$id,$vid]);
 nsAssert($r!==null&&$r['lifecycle']==='published'&&$r['published_at']!==null&&$r['scheduled_at']===null&&$r['expires_at']===null,'Nur dauerhafte öffentliche Fassungen: '.$id);
 $m=json_decode($r['metadata_json'],true,32,JSON_THROW_ON_ERROR);nsAssert(is_array($m)&&empty($m['public_unlisted']),'Nicht gelistete Fassung.');
 return $r;
}
function nsAncestorHash(array $r):string {
 // Same immutable historical revision, including public editorial text and metadata; export only digest, not raw extras.
 return nsHash(array_intersect_key($r,array_flip(['content_id','version_id','version_no','role_key','template_key','title','slug','summary','language','body_format','body_json','metadata_json','schema_version','created_at'])));
}
function nsEdgeRows(PDO $db,string $site,string $id):array{
 return [
  'relations'=>nsRows($db,'SELECT * FROM content_relations WHERE site_id=? AND (from_content_id=? OR to_content_id=?) ORDER BY relation_id',[$site,$id,$id]),
  'evidence'=>nsRows($db,'SELECT * FROM evidence_links WHERE site_id=? AND (content_id=? OR source_content_id=?) ORDER BY evidence_id',[$site,$id,$id]),
 ];
}
function nsTargetState(PDO $db,string $site,string $id,array $public):array{
 $item=nsOne($db,'SELECT * FROM content_items WHERE site_id=? AND content_id=?',[$site,$id]);
 if($item===null)return ['content_id'=>$id,'version_id'=>null,'version_no'=>null,'ancestor'=>null,'guard'=>nsHash(null)];
 nsAssert($item['deleted_at']===null&&isset($public[$id]),'Ziel gelöscht, privat oder nicht veröffentlicht: '.$id);
 $latest=nsOne($db,'SELECT * FROM content_versions WHERE site_id=? AND content_id=? ORDER BY version_no DESC LIMIT 1',[$site,$id]);
 nsAssert($latest!==null&&$latest['version_id']===$public[$id]['version_id'],'Neuere lokale Arbeitsfassung oder Planung: '.$id);
 $unresolved=nsOne($db,"SELECT COUNT(*) AS n FROM content_working_drafts WHERE site_id=? AND content_id=? AND resolution_status='pending-review'",[$site,$id]);
 nsAssert((int)($unresolved['n']??0)===0,'Offener Altentwurf: '.$id);
 $r=nsVersion($db,$site,$id,$latest['version_id']);
 $guard=nsHash([$item,$r,nsRows($db,'SELECT * FROM content_field_values WHERE site_id=? AND version_id=? ORDER BY field_key',[$site,$r['version_id']]),nsRows($db,'SELECT * FROM content_media_usages WHERE site_id=? AND version_id=? ORDER BY usage_id',[$site,$r['version_id']]),nsEdgeRows($db,$site,$id)]);
 return ['content_id'=>$id,'version_id'=>$r['version_id'],'version_no'=>(int)$r['version_no'],'ancestor'=>nsAncestorHash($r),'guard'=>$guard];
}
function nsBaseline(PDO $db,string $site,array $ids):array{
 nsAssert($ids!==[]&&count($ids)<=NATIVE_SYNC_LIMIT&&count($ids)===count(array_unique($ids)),'Ungültige ID-Auswahl.');
 foreach($ids as $id)nsAssert(nsId($id),'Ungültige Inhaltskennung.');sort($ids,SORT_STRING);$public=nsPublicMap($db,$site);
 return ['format'=>'hybrid-native-public-baseline-v1','site_id'=>$site,'rows'=>array_map(fn($id)=>nsTargetState($db,$site,$id,$public),$ids)];
}
function nsValidateBaseline(array $b,string $site):array{
 nsAssert(nsKeys($b,['format','site_id','rows'])&&$b['format']==='hybrid-native-public-baseline-v1'&&$b['site_id']===$site&&is_array($b['rows'])&&array_is_list($b['rows'])&&count($b['rows'])>0&&count($b['rows'])<=NATIVE_SYNC_LIMIT,'Falsche Baseline/Site.');
 $previous='';foreach($b['rows'] as $r){
 nsAssert(is_array($r)&&nsKeys($r,['content_id','version_id','version_no','ancestor','guard'])&&nsId($r['content_id'])&&strcmp($previous,$r['content_id'])<0&&nsDigest($r['guard']),'Ungültige/unsortierte Baseline.');
 nsAssert(($r['version_id']===null&&$r['version_no']===null&&$r['ancestor']===null)||(nsId($r['version_id'])&&is_int($r['version_no'])&&$r['version_no']>0&&nsDigest($r['ancestor'])),'Ungültiger Ausgangsstand.');$previous=$r['content_id'];
 }return $b['rows'];
}
function nsOpaqueMetadata(array $r):array{
 $m=json_decode($r['metadata_json'],true,32,JSON_THROW_ON_ERROR);foreach(['chronology_event_date','native_chronology','editorial_topic_ids','native_page_layout','public_unlisted'] as $k)unset($m[$k]);ksort($m);return $m;
}
function nsMetadata(array $r,array $page,array $public):array {
 $raw=json_decode($r['metadata_json'],true,32,JSON_THROW_ON_ERROR);$out=[];
 nsAssert(!isset($raw['native_child_article']),'Kindartikel benötigen gesonderten Abgleich: '.$r['content_id']);
 if(isset($raw['chronology_event_date'])){
  nsAssert(is_string($raw['chronology_event_date'])&&\HybridCms\Chronology\validEventDate($raw['chronology_event_date']),'Ungültiges Ereignisdatum.');
  $out['chronology_event_date']=$raw['chronology_event_date'];
 }
 if(isset($raw['native_chronology'])){
  nsAssert(is_array($raw['native_chronology']),'Ungültige Chronikmetadaten.');
  $out['native_chronology']=$page['chronology_details']; // only fields already projected publicly
  nsAssert(array_diff(array_keys($raw['native_chronology']),array_keys($out['native_chronology']))===[],'Nicht portable Chronikfelder gesondert prüfen: '.$r['content_id']);
 }
 if(isset($raw['editorial_topic_ids'])){
  $ids=$raw['editorial_topic_ids'];nsAssert(is_array($ids)&&array_is_list($ids)&&count($ids)<=100,'Ungültige Themen.');
  foreach($ids as $id)nsAssert(nsId($id)&&($public[$id]['role_key']??null)==='topic','Nicht öffentliches Thema.');
  $out['editorial_topic_ids']=$ids;
 }
 if(isset($raw['native_page_layout'])){
  nsAssert(is_array($page['page_layout']),'Ungültiges Layout.');$out['native_page_layout']=$page['page_layout'];nsAssert(is_array($raw['native_page_layout'])&&array_diff(array_keys($raw['native_page_layout']),array_keys($out['native_page_layout']))===[],'Zusätzliche Layoutmetadaten gesondert prüfen.');
 }
 return $out;
}
function nsMedia(PDO $db,string $site,array $r,array $page):array{
 $public=[];foreach(array_merge($page['public_media'],$page['public_attachments']) as $m)$public[$m['media_id']]=$m['file_id'];
 $out=[];$omitted=0;
 foreach(nsRows($db,'SELECT usage_id,media_id,block_id,usage_role,sort_order,created_at FROM content_media_usages WHERE site_id=? AND version_id=? ORDER BY usage_id',[$site,$r['version_id']]) as $u){
  if(!isset($public[$u['media_id']])){$omitted++;continue;}
  $fid=$public[$u['media_id']];$file=splitPublicMediaRecord($db,$site,$u['media_id'],$fid);
  nsAssert(is_array($file)&&nsDigest($file['checksum']??null),'Öffentliche Mediendatei nicht verifizierbar.');
  $path=splitMediaFilePath(splitRuntimeRoot(),$file['storage_key']);
  nsAssert(is_file($path)&&hash_file('sha256',$path)===$file['checksum'],'Öffentliche Mediendatei beschädigt.');
  $out[]=$u+['file_id'=>$fid,'checksum'=>$file['checksum']];
 }return [$out,$omitted];
}
function nsSnapshot(PDO $db,string $site,array $r,array $public):array {
 $pages=splitPublishedPages(slug:$r['slug'],language:$r['language']);
 nsAssert(count($pages)===1&&$pages[0]['content_id']===$r['content_id']&&$pages[0]['version_id']===$r['version_id'],'Öffentliche Fassung mehrdeutig.');
 $page=$pages[0];$body=json_decode($r['body_json'],true,32,JSON_THROW_ON_ERROR);
 nsAssert(in_array($r['role_key'],['post','page','chronology','place','person','source','reference','topic','category','chapter','collection'],true)&&in_array($r['body_format'],['plain','structured'],true)&&is_string($body)&&strlen($body)<=200000&&!str_contains($body,':::block'),'Nicht portabler Beitrag: '.$r['content_id']);
 $fields=[];foreach(nsRows($db,'SELECT f.field_key,f.value_json,f.source_content_id,d.value_type FROM content_field_values f JOIN content_field_definitions d ON d.site_id=f.site_id AND d.role_key=? AND d.field_key=f.field_key WHERE f.site_id=? AND f.version_id=? AND f.value_status=\'provided\' AND d.public_visible=1 AND d.sensitive=0 ORDER BY f.field_key',[$r['role_key'],$site,$r['version_id']]) as $f){
  nsAssert($f['source_content_id']===null||isset($public[$f['source_content_id']]),'Nicht öffentliche Feldquelle.');$fields[]=$f;
 }
 [$media,$omitted]=nsMedia($db,$site,$r,$page);
 $v=array_intersect_key($r,array_flip(['content_id','version_id','version_no','role_key','template_key','title','slug','summary','language','body_format','body_json','schema_version','created_at','published_at','route']));
 $v['version_no']=(int)$v['version_no'];$v['schema_version']=(int)$v['schema_version'];
 return ['version'=>$v,'metadata'=>nsMetadata($r,$page,$public),'fields'=>$fields,'media'=>$media,'omitted_media_count'=>$omitted];
}
function nsRelations(PDO $db,string $site,array $ids,array $public):array {
 $relations=[];$evidence=[];
 foreach($ids as $id){$edges=nsEdgeRows($db,$site,$id);
 foreach($edges['relations'] as $r){if(!isset($public[$r['from_content_id']],$public[$r['to_content_id']]))continue;
  // Do not export arbitrary hidden relation types or internal labels. Known public display relationships only.
  nsAssert(in_array($r['relation_type'],['relatedTo','belongsTo','cites','mentions','located-in','locatedAt','locatedIn','partOf','hasPart','translation-public'],true),'Weitere Beziehungstypen gesondert prüfen.');
  $relations[$r['relation_id']]=array_intersect_key($r,array_flip(['relation_id','from_content_id','to_content_id','relation_type','sort_order','label','created_at']));
 }
 foreach($edges['evidence'] as $e){if($e['review_status']!=='verified'||!isset($public[$e['content_id']],$public[$e['source_content_id']]))continue;
  $evidence[$e['evidence_id']]=array_intersect_key($e,array_flip(['evidence_id','content_id','source_content_id','block_id','relation_type','locator','review_status','reviewed_at']));
 }}
 ksort($relations);ksort($evidence);return [array_values($relations),array_values($evidence)];
}
function nsExport(PDO $db,string $site,array $base):array{
 $rows=nsValidateBaseline($base,$site);$public=nsPublicMap($db,$site);$out=[];
 foreach($rows as $b){$id=$b['content_id'];nsAssert(isset($public[$id]),'Quelle fehlt, ist privat oder nicht gelistet: '.$id);
  $ancestor=null;if($b['version_id']!==null){$ancestor=nsVersion($db,$site,$id,$b['version_id']);nsAssert(nsAncestorHash($ancestor)===$b['ancestor'],'Abweichende Ausgangsfassung: '.$id);}
  $r=nsVersion($db,$site,$id,$public[$id]['version_id']);nsAssert(nsOpaqueMetadata($r)===($ancestor===null?[]:nsOpaqueMetadata($ancestor)),'Neue oder geänderte nicht portable Metadaten gesondert prüfen: '.$id);nsAssert($b['version_no']===null||(int)$r['version_no']>=$b['version_no'],'Quelle älter als Ziel.');
  $out[]=nsSnapshot($db,$site,$r,$public);
 }
 [$relations,$evidence]=nsRelations($db,$site,array_column($rows,'content_id'),$public);
 $payload=['format'=>'hybrid-native-public-delta-v1','site_id'=>$site,'baseline'=>$base,'items'=>$out,'relations'=>$relations,'evidence'=>$evidence];
 return ['payload'=>$payload,'sha256'=>nsHash($payload)];
}
function nsValidatePackage(array $pkg,string $site):array{
 nsAssert(nsKeys($pkg,['payload','sha256'])&&is_array($pkg['payload'])&&nsDigest($pkg['sha256'])&&hash_equals(nsHash($pkg['payload']),$pkg['sha256']),'Paket-Prüfsumme ungültig.');
 $p=$pkg['payload'];nsAssert(nsKeys($p,['format','site_id','baseline','items','relations','evidence'])&&$p['format']==='hybrid-native-public-delta-v1'&&$p['site_id']===$site,'Falsche Site/Fassung.');
 foreach(['items','relations','evidence'] as $k)nsAssert(is_array($p[$k])&&array_is_list($p[$k])&&count($p[$k])<=10000,'Ungültige Paketliste.');
 $base=nsValidateBaseline($p['baseline'],$site);nsAssert(count($p['items'])===count($base),'Paketumfang weicht ab.');
 return $p;
}
function nsDependencies(PDO $db,string $site,array $p,array $public):array{
 $conflicts=[];$ids=[];foreach($p['items'] as $i){$v=$i['version']??[];$id=$v['content_id']??null;
  nsAssert(is_array($i)&&nsKeys($i,['version','metadata','fields','media','omitted_media_count'])&&is_array($v)&&nsKeys($v,['content_id','version_id','version_no','role_key','template_key','title','slug','summary','language','body_format','body_json','schema_version','created_at','published_at','route'])&&nsId($id)&&nsId($v['version_id'])&&is_int($v['version_no'])&&$v['version_no']>0&&$v['schema_version']===1,'Ungültige Fassung.');
  nsAssert(is_string($v['slug'])&&preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$v['slug'])===1&&is_string($v['language'])&&preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D',$v['language'])===1,'Ungültige Adresse/Sprache.');
  nsAssert(in_array($v['role_key'],['post','page','chronology','place','person','source','reference','topic','category','chapter','collection'],true)&&$v['template_key']==='default'&&in_array($v['body_format'],['plain','structured'],true)&&is_string($v['body_json'])&&is_string(json_decode($v['body_json'],true,32,JSON_THROW_ON_ERROR)),'Ungültiger Inhalt.');
  nsAssert(!str_contains($v['body_json'],':::block')&&strlen($v['body_json'])<=250000&&is_string($v['title'])&&strlen($v['title'])<=500&&($v['summary']===null||is_string($v['summary'])),'Nicht-portabler Text.');
  foreach(['created_at','published_at'] as $k)nsAssert(is_string($v[$k])&&preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D',$v[$k])===1&&$v[$k]<=gmdate('Y-m-d\TH:i:s\Z'),'Ungültiger Publikationszeitpunkt.');
  nsAssert(is_string($v['route'])&&in_array($v['route'],['/'.$v['slug'],'index.php?seite='.$v['slug'],'/index.php?seite='.$v['slug']],true),'Nicht portable Route.');
  nsAssert(!isset($ids[$id]),'Doppelte Inhaltskennung.');$ids[$id]=$v;
 }
 foreach($p['items'] as $i){$v=$i['version'];$id=$v['content_id'];
  foreach(nsRows($db,'SELECT DISTINCT content_id FROM content_versions WHERE site_id=? AND slug=? AND language=? AND content_id<>?',[$site,$v['slug'],$v['language'],$id]) as $collision)$conflicts[]='Adresskonflikt '.$id;
  $collision=nsOne($db,'SELECT content_id FROM content_versions WHERE site_id=? AND version_id=?',[$site,$v['version_id']]);if($collision!==null&&$collision['content_id']!==$id)$conflicts[]='Versionskennung kollidiert '.$id;
  $m=$i['metadata'];nsAssert(is_array($m)&&array_diff(array_keys($m),['chronology_event_date','native_chronology','editorial_topic_ids','native_page_layout'])===[],'Unzulässige Metadaten.');
  if(isset($m['chronology_event_date']))nsAssert(is_string($m['chronology_event_date'])&&\HybridCms\Chronology\validEventDate($m['chronology_event_date']),'Ereignisdatum ungültig.');
  if(isset($m['native_chronology'])){nsAssert(is_array($m['native_chronology'])&&array_diff(array_keys($m['native_chronology']),['kind','verification','place','source'])===[],'Chronik-Metadaten ungültig.');foreach($m['native_chronology'] as $x)nsAssert(is_string($x)&&strlen($x)<=2000,'Chronik-Metadaten ungültig.');}
  if(isset($m['native_page_layout']))nsAssert(splitContentLayoutPublic(nsJson((object)$m))===$m['native_page_layout'],'Layout ungültig.');
  if(isset($m['editorial_topic_ids'])){nsAssert(is_array($m['editorial_topic_ids'])&&array_is_list($m['editorial_topic_ids'])&&count($m['editorial_topic_ids'])<=100,'Themen ungültig.');foreach($m['editorial_topic_ids'] as $t)if(!nsId($t)||($ids[$t]['role_key']??$public[$t]['role_key']??null)!=='topic')$conflicts[]='Thema fehlt '.$id;}
  nsAssert(is_array($i['fields'])&&array_is_list($i['fields'])&&is_array($i['media'])&&array_is_list($i['media'])&&is_int($i['omitted_media_count'])&&$i['omitted_media_count']>=0,'Ungültige Abhängigkeiten.');
  foreach($i['fields'] as $f){
   nsAssert(is_array($f)&&nsKeys($f,['field_key','value_json','source_content_id','value_type'])&&is_string($f['field_key'])&&is_string($f['value_json'])&&strlen($f['value_json'])<=100000,'Ungültiges Feld.');
   $d=nsOne($db,'SELECT value_type,validation_rules_json FROM content_field_definitions WHERE site_id=? AND role_key=? AND field_key=? AND public_visible=1 AND sensitive=0',[$site,$v['role_key'],$f['field_key']]);
   if($d===null||$d['value_type']!==$f['value_type']){$conflicts[]='Öffentliches Feld fehlt '.$id.' '.$f['field_key'];continue;}
   $decoded=json_decode($f['value_json'],true,32,JSON_THROW_ON_ERROR); $normalized=splitNormalizeContentFieldValue($d['value_type'],$d['value_type']==='json'?$f['value_json']:($d['value_type']==='number'&&is_numeric($decoded)?(string)$decoded:$decoded),splitFieldRules($d['value_type'],$d['validation_rules_json'])); nsAssert($normalized===$decoded,'Nicht kanonischer öffentlicher Feldwert.');
   if($f['source_content_id']!==null&&(!nsId($f['source_content_id'])||!isset($ids[$f['source_content_id']])&&!isset($public[$f['source_content_id']])))$conflicts[]='Feldquelle fehlt '.$id;
  }
  foreach($i['media'] as $u){
   nsAssert(is_array($u)&&nsKeys($u,['usage_id','media_id','block_id','usage_role','sort_order','created_at','file_id','checksum'])&&nsId($u['usage_id'])&&nsId($u['media_id'])&&nsDigest($u['file_id'])&&nsDigest($u['checksum'])&&($u['block_id']===null||is_string($u['block_id'])&&strlen($u['block_id'])<=200)&&is_string($u['usage_role'])&&preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/D',$u['usage_role'])===1&&is_int($u['sort_order'])&&abs($u['sort_order'])<=100000&&is_string($u['created_at']),'Ungültiger Medienbezug.');
   $collision=nsOne($db,'SELECT version_id,content_id FROM content_media_usages WHERE site_id=? AND usage_id=?',[$site,$u['usage_id']]);if($collision!==null&&($collision['version_id']!==$v['version_id']||$collision['content_id']!==$id))$conflicts[]='Medienzuordnung kollidiert '.$id;
   $f=nsOne($db,"SELECT a.rights_status,a.title,a.alt_text,a.creator,a.license,f.storage_key,f.checksum FROM media_assets a JOIN media_files f ON f.site_id=a.site_id AND f.media_id=a.media_id WHERE a.site_id=? AND a.media_id=? AND f.file_id=? AND a.deleted=0 AND a.status='active' AND a.rights_status='approved'",[$site,$u['media_id'],$u['file_id']]);
   if($f===null||$f['checksum']!==$u['checksum']){$conflicts[]='Medium fehlt oder Rechte nicht freigegeben '.$id;continue;}
   // The native public media gate receives the file storage key, not the asset's opaque identifier.
   $review=$f;
   try{$path=splitMediaFilePath(splitRuntimeRoot(),$f['storage_key']);$ok=splitMediaReviewAllowsPublic($site,$u['media_id'],$review)&&is_file($path)&&hash_file('sha256',$path)===$u['checksum'];}catch(Throwable){$ok=false;}
   if(!$ok)$conflicts[]='Medienrechte/Datei nicht bestätigt '.$id;
  }
 }
 foreach(['relations','evidence'] as $k)foreach($p[$k] as $e){
  $isRel=$k==='relations';$expected=$isRel?['relation_id','from_content_id','to_content_id','relation_type','sort_order','label','created_at']:['evidence_id','content_id','source_content_id','block_id','relation_type','locator','review_status','reviewed_at'];
  nsAssert(is_array($e)&&nsKeys($e,$expected)&&nsId($e[$expected[0]]),'Ungültige Beziehung.');
  if(!$isRel)nsAssert($e['review_status']==='verified','Nicht verifizierte Quelle.');
  $a=$e[$expected[1]];$b=$e[$expected[2]];
  nsAssert(nsId($a)&&nsId($b)&&(isset($ids[$a])||isset($ids[$b])),'Beziehung außerhalb Auswahl.');
  if(!isset($ids[$a])&&!isset($public[$a])||!isset($ids[$b])&&!isset($public[$b]))$conflicts[]='Beziehungsziel fehlt '.$e[$expected[0]];
  if($isRel)nsAssert(in_array($e['relation_type'],['relatedTo','belongsTo','cites','mentions','located-in','locatedAt','locatedIn','partOf','hasPart','translation-public'],true)&&is_int($e['sort_order'])&&abs($e['sort_order'])<=100000&&($e['label']===null||is_string($e['label'])&&strlen($e['label'])<=240)&&is_string($e['created_at']),'Nicht erlaubte Beziehung.');
  else nsAssert(is_string($e['relation_type'])&&preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D',$e['relation_type'])===1&&($e['locator']===null||is_string($e['locator'])&&strlen($e['locator'])<=2000)&&($e['block_id']===null||is_string($e['block_id']))&&($e['reviewed_at']===null||is_string($e['reviewed_at'])),'Ungültiger Quellenbezug.');
  $old=$isRel?nsOne($db,'SELECT relation_id,from_content_id,to_content_id,relation_type,sort_order,label,created_at FROM content_relations WHERE site_id=? AND relation_id=?',[$site,$e['relation_id']]):nsOne($db,'SELECT evidence_id,content_id,source_content_id,block_id,relation_type,locator,review_status,reviewed_at FROM evidence_links WHERE site_id=? AND evidence_id=?',[$site,$e['evidence_id']]);
  if($old!==null&&$old!=$e)$conflicts[]='Beziehungskennung kollidiert '.$e[$expected[0]];
  if($old===null&&$isRel&&nsOne($db,'SELECT relation_id FROM content_relations WHERE site_id=? AND from_content_id=? AND to_content_id=? AND relation_type=?',[$site,$a,$b,$e['relation_type']])!==null)$conflicts[]='Doppelte Beziehung mit anderer Kennung '.$e[$expected[0]];
 }
 return array_values(array_unique($conflicts));
}
function nsPlan(PDO $db,string $site,array $pkg):array{
 $p=nsValidatePackage($pkg,$site);$base=nsValidateBaseline($p['baseline'],$site);$public=nsPublicMap($db,$site);
 $states=[];$conflicts=nsDependencies($db,$site,$p,$public);
 foreach($p['items'] as $idx=>$i){
  $v=$i['version'];$id=$v['content_id'];nsAssert($base[$idx]['content_id']===$id,'Abweichender Paketumfang.');
  try{$state=nsTargetState($db,$site,$id,$public);}catch(Throwable){$states[]=['content_id'=>$id,'status'=>'conflict'];$conflicts[]='Zielkonflikt '.$id;continue;}
  if($i['omitted_media_count']>0)$conflicts[]='Nicht öffentliche Medienzuordnungen der Quelle gesondert prüfen '.$id;
  if($state['version_id']===$v['version_id']){
   // Never trust a stable ID alone. Compare current safe public projection; target private rows stay private.
   $actual=nsSnapshot($db,$site,nsVersion($db,$site,$id,$v['version_id']),$public);
   $status=nsHash($actual)===nsHash($i)?'already':'conflict';
  }elseif($state===$base[$idx]&&($state['version_no']===null||$state['version_no']<$v['version_no']))$status=$state['version_id']===null?'add':'update';
  else $status='conflict';
  if($status==='conflict')$conflicts[]='Abweichender Zielstand '.$id;
  if($status==='update'){
   $old=nsVersion($db,$site,$id,$state['version_id']);
   if($old['role_key']!==$v['role_key']){$status='conflict';$conflicts[]='Inhaltstyp geändert '.$id;}
   // Prevent local private media association loss. Historical revisions stay unchanged.
   $oldpage=splitPublishedPages(slug:$old['slug'],language:$old['language']);
   if(count($oldpage)!==1||nsMedia($db,$site,$old,$oldpage[0])[1]>0){$status='conflict';$conflicts[]='Lokale nicht öffentliche Medienbezüge gesondert prüfen '.$id;}
  }
  $states[]=['content_id'=>$id,'status'=>$status];
 }
 [$existingRelations,$existingEvidence]=nsRelations($db,$site,array_column($base,'content_id'),$public);
 $extraRelations=array_diff(array_column($existingRelations,'relation_id'),array_column($p['relations'],'relation_id'));
 $extraEvidence=array_diff(array_column($existingEvidence,'evidence_id'),array_column($p['evidence'],'evidence_id'));
 return ['site_id'=>$site,'package_sha256'=>$pkg['sha256'],'items'=>$states,'relation_count'=>count($p['relations']),'evidence_count'=>count($p['evidence']),'retained_local_public_edges'=>count($extraRelations)+count($extraEvidence),'conflicts'=>array_values(array_unique($conflicts))];
}

function nsApply(PDO $db,string $site,array $pkg,string $actor,string $confirm):array{
 nsAssert(nsId($actor)&&nsDigest($confirm)&&$confirm===($pkg['sha256']??null),'Aktiver Administrator und geprüfte Paketprüfsumme erforderlich.');
 $cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actor);nsAssert(!(splitSiteConfig()['require_review_before_publish']??false)&&!(splitSiteConfig()['require_separate_reviewer']??false),'Lokale Freigabepflicht: Publikation im regulären CMS prüfen.');
 $p=nsValidatePackage($pkg,$site);$db->exec('BEGIN IMMEDIATE');
 $changed=0;$edges=0;$batch=substr($confirm,0,32);
 try{
  $plan=nsPlan($db,$site,$pkg);nsAssert($plan['conflicts']===[],'Konflikte: bitte Vorschau erneut prüfen.');
  splitRecordAudit($cms,$site,$actor,'content.native_sync_requested','content_sync',$batch,['package_sha256'=>$confirm,'selection'=>count($p['items'])],gmdate('Y-m-d\TH:i:s\Z'));
  $base=$p['baseline']['rows'];
  // Insert all new stable identities first, so fields can reference any selected content.
  foreach($plan['items'] as $idx=>$state)if($state['status']==='add'){$v=$p['items'][$idx]['version'];$q=$db->prepare('INSERT INTO content_items(site_id,content_id,created_at,created_by) VALUES(?,?,?,?)');$q->execute([$site,$v['content_id'],$v['created_at'],$actor]);}
  foreach($plan['items'] as $idx=>$state){
   if($state['status']==='already')continue;
   $i=$p['items'][$idx];$v=$i['version'];$id=$v['content_id'];$vid=$v['version_id'];$old=$base[$idx]['version_id'];
   if($old===null){$metadata=[];}
   else {$metadata=json_decode(nsVersion($db,$site,$id,$old)['metadata_json'],true,32,JSON_THROW_ON_ERROR); }
   foreach(['chronology_event_date','native_chronology','editorial_topic_ids','native_page_layout','public_unlisted'] as $key)unset($metadata[$key]);
   foreach($i['metadata'] as $key=>$value)$metadata[$key]=$value;
   $q=$db->prepare("INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,'published',?,?,?)");
   $q->execute([$site,$vid,$id,$v['version_no'],$v['role_key'],$v['template_key'],$v['title'],$v['slug'],$v['summary'],$v['language'],$v['body_format'],$v['body_json'],nsJson((object)$metadata),$v['schema_version'],$actor,$v['created_at']]);
   if($old!==null){
    // Retain original local private and unknown fields. They never enter a portable package.
    $q=$db->prepare("INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status,source_content_id) SELECT f.site_id,?,f.field_key,f.value_json,f.value_status,f.source_content_id FROM content_field_values f LEFT JOIN content_field_definitions d ON d.site_id=f.site_id AND d.role_key=? AND d.field_key=f.field_key WHERE f.site_id=? AND f.version_id=? AND (d.field_key IS NULL OR d.public_visible<>1 OR d.sensitive<>0)");
    $q->execute([$vid,$v['role_key'],$site,$old]);
   }
   $q=$db->prepare("INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status,source_content_id) VALUES(?,?,?,?,'provided',?)");
   foreach($i['fields'] as $f)$q->execute([$site,$vid,$f['field_key'],$f['value_json'],$f['source_content_id']]);
   $q=$db->prepare('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?,?)');
   foreach($i['media'] as $u)$q->execute([$site,$u['usage_id'],$u['media_id'],$id,$vid,$u['block_id'],$u['usage_role'],$u['sort_order'],$u['created_at']]);
   splitAssertPublishedFieldRules($db,$site,$v['role_key'],$vid);
   if(splitSiteConfig()['require_complete_fields_before_publish']??false){
    $missing=splitMissingRequiredFieldQuery($db);$missing->execute(['version'=>$vid,'site'=>$site,'role'=>$v['role_key']]);nsAssert($missing->fetchAll()===[],'Pflichtfelder fehlen: '.$id);
   }
   $q=$db->prepare('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES(?,?,?,?,?)');$q->execute([$site,$id,$vid,$v['published_at'],$v['route']]);$changed++;
  }
  foreach($p['relations'] as $r){
   if(nsOne($db,'SELECT relation_id FROM content_relations WHERE site_id=? AND relation_id=?',[$site,$r['relation_id']])!==null)continue;
   $q=$db->prepare('INSERT INTO content_relations(site_id,relation_id,from_content_id,to_content_id,relation_type,sort_order,label,created_at) VALUES(?,?,?,?,?,?,?,?)');
   $q->execute([$site,$r['relation_id'],$r['from_content_id'],$r['to_content_id'],$r['relation_type'],$r['sort_order'],$r['label'],$r['created_at']]);$edges++;
  }
  foreach($p['evidence'] as $e){
   if(nsOne($db,'SELECT evidence_id FROM evidence_links WHERE site_id=? AND evidence_id=?',[$site,$e['evidence_id']])!==null)continue;
   $q=$db->prepare("INSERT INTO evidence_links(evidence_id,site_id,content_id,block_id,source_content_id,relation_type,locator,review_status,reviewed_at) VALUES(?,?,?,?,?,?,?,'verified',?)");
   $q->execute([$e['evidence_id'],$site,$e['content_id'],$e['block_id'],$e['source_content_id'],$e['relation_type'],$e['locator'],$e['reviewed_at']]);$edges++;
  }
  // Foreign keys and actual native current-public projection must match the requested revision.
  nsAssert($db->query('PRAGMA foreign_key_check')->fetchAll()===[],'Referenzintegrität ungültig.');
  $after=nsPublicMap($db,$site);
  foreach($p['items'] as $i){$v=$i['version'];nsAssert(($after[$v['content_id']]['version_id']??null)===$v['version_id'],'Öffentliche Zielfassung stimmt nicht überein.');$actual=nsSnapshot($db,$site,nsVersion($db,$site,$v['content_id'],$v['version_id']),$after);nsAssert(nsHash($actual)===nsHash($i),'Öffentliche Zielprojektion weicht ab: '.$v['content_id']);}
  $db->exec('COMMIT');
 }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
 $audit=true;try{splitRecordAudit($cms,$site,$actor,'content.native_sync_completed','content_sync',$batch,['package_sha256'=>$confirm,'items'=>$changed,'edges'=>$edges],gmdate('Y-m-d\TH:i:s\Z'));}catch(Throwable){$audit=false;}
 return ['status'=>'applied','items'=>$changed,'edges'=>$edges,'audit_complete'=>$audit,'package_sha256'=>$confirm];
}

try{
 $site=splitSiteInstance()['site_id'];$db=splitContentDatabase();$cmd=$argv[1]??'';
 if($cmd==='baseline'){
  $ids=array_slice($argv,2);$db->exec('PRAGMA query_only=ON');$db->beginTransaction();try{$data=nsBaseline($db,$site,$ids);$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}nsWrite($data);
 }elseif($cmd==='export'&&$argc===3){
  $db->exec('PRAGMA query_only=ON');$db->beginTransaction();try{$data=nsExport($db,$site,nsRead($argv[2]));$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}nsWrite($data);
 }elseif($cmd==='preview'&&$argc===3){
  $db->exec('PRAGMA query_only=ON');$db->beginTransaction();try{$data=nsPlan($db,$site,nsRead($argv[2]));$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}nsWrite($data);exit($data['conflicts']===[]?0:2);
 }elseif($cmd==='apply'&&$argc===5&&str_starts_with($argv[3],'--actor=')&&str_starts_with($argv[4],'--confirm=')){
  nsWrite(nsApply($db,$site,nsRead($argv[2]),substr($argv[3],8),substr($argv[4],10)));
 }else nsError('Aufruf: baseline ID... | export BASELINE.json | preview DELTA.json | apply DELTA.json --actor=ID --confirm=SHA256');
}catch(Throwable $e){fwrite(STDERR,"Nativer Inhaltsabgleich abgebrochen: ".($e instanceof InvalidArgumentException?$e->getMessage():'Instanzdaten konnten nicht sicher geprüft werden.')."\n");exit(1);}
