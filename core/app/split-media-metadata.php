<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-media-catalog.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-media-upload.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';

function splitMediaReviewPath(string $mediaId, bool $createDirectory = false): ?string
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1) {
        throw new InvalidArgumentException('Ungültige Medienkennung.');
    }
    $root = splitRuntimeRoot();
    $directory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'media-metadata';
    if (is_link($directory)) {
        throw new SplitMediaIntegrityException('Das Medienmetadatenverzeichnis darf kein symbolischer Link sein.');
    }
    if (!file_exists($directory)) {
        if (!$createDirectory) {
            return null;
        }
        splitMediaPath($root, 'content-data/content/cms');
        if (!mkdir($directory, 0700) && !is_dir($directory)) {
            throw new SplitMediaIntegrityException('Das Medienmetadatenverzeichnis konnte nicht erstellt werden.');
        }
    }
    $resolved = splitMediaPath($root, 'content-data/content/cms/media-metadata');
    if (!is_dir($resolved)) {
        throw new SplitMediaIntegrityException('Das Medienmetadatenverzeichnis ist ungültig.');
    }
    return $resolved . DIRECTORY_SEPARATOR . $mediaId . '.json';
}

function splitMediaReview(string $siteId, string $mediaId): ?array
{
    $path = splitMediaReviewPath($mediaId);
    if ($path === null || (!file_exists($path) && !is_link($path))) {
        return null;
    }
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new SplitMediaIntegrityException('Die gespeicherte Medienprüfung ist nicht lesbar.');
    }
    $bytes = file_get_contents($path, false, null, 0, 1048577);
    if ($bytes === false || strlen($bytes) > 1048576) {
        throw new SplitMediaIntegrityException('Die gespeicherte Medienprüfung ist nicht lesbar oder zu groß.');
    }
    $review = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($review) || ($review['format'] ?? null) !== 'hybrid-cms-media-review'
        || ($review['schema_version'] ?? null) !== 1 || ($review['site_id'] ?? null) !== $siteId
        || ($review['media_id'] ?? null) !== $mediaId
        || !in_array($review['rights_status'] ?? null, ['unverified', 'approved', 'restricted'], true)
        || !is_array($review['catalog_snapshot'] ?? null)
        || ($review['catalog_snapshot']['asset_key'] ?? null) !== $mediaId
        || !is_string($review['reviewed_at'] ?? null)) {
        throw new SplitMediaIntegrityException('Die gespeicherte Medienprüfung ist ungültig.');
    }
    splitValidateMediaAsset($review['catalog_snapshot']);
    if (array_key_exists('editorial_metadata', $review)) {
        splitValidateEditorialMediaMetadata($review['editorial_metadata']);
    }
    if (array_key_exists('editorial_provenance', $review)) {
        if(!array_key_exists('editorial_metadata',$review))
            throw new SplitMediaIntegrityException('Zum Quellenprüfstand fehlen die Medienmetadaten.');
        splitValidateEditorialMediaProvenance($review['editorial_provenance']);
    }
    return $review;
}

/** Keep the existing four-field shape readable by previous Core versions. */
function splitValidateEditorialMediaMetadata(mixed $metadata): array
{
    $keys=['title','alt_text','creator','license'];
    if(!is_array($metadata)||array_diff($keys,array_keys($metadata))!==[]
        ||array_diff(array_keys($metadata),$keys)!==[])
        throw new SplitMediaIntegrityException('Die gespeicherten Medienmetadaten sind ungültig.');
    foreach($keys as $key){
        if($metadata[$key]!==null&&(!is_string($metadata[$key])||strlen($metadata[$key])>16000
            ||!mb_check_encoding($metadata[$key],'UTF-8')))
            throw new SplitMediaIntegrityException('Die gespeicherten Medienmetadaten sind ungültig.');
    }
    return $metadata;
}

/** Optional extension of the SAME review document; historic review snapshots remain intact. */
function splitValidateEditorialMediaProvenance(mixed $provenance): array
{
    if(!is_array($provenance)||count($provenance)!==2||!array_key_exists('source_url',$provenance)
        ||!array_key_exists('description',$provenance)
        ||($provenance['source_url']!==null&&!splitMediaSourceUrlValid($provenance['source_url']))
        ||($provenance['description']!==null&&!splitMediaDescriptionValid($provenance['description'])))
        throw new SplitMediaIntegrityException('Die gespeicherten Quellenangaben sind ungültig.');
    return $provenance;
}

/** URL is a quoted link only. Never fetch it, never disclose embedded credentials. */
function splitMediaSourceUrlValid(mixed $value): bool
{
    if(!is_string($value)||$value===''||strlen($value)>2000||!mb_check_encoding($value,'UTF-8')
        ||preg_match('/[\x00-\x20\x7f]/',$value)||filter_var($value,FILTER_VALIDATE_URL)===false)return false;
    $parts=parse_url($value);
    return is_array($parts)&&in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)
        &&is_string($parts['host']??null)&&$parts['host']!==''&&!isset($parts['user'])&&!isset($parts['pass']);
}

function splitMediaDescriptionValid(mixed $value): bool
{
    return is_string($value)&&strlen($value)<=8000&&mb_check_encoding($value,'UTF-8')
        &&mb_strlen($value,'UTF-8')<=2000&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value);
}

/** Edit only one named editorial member. Never replace historical upload/rights/provenance fields. */
function splitMediaEditorialDescription(array $record): ?string
{
    $raw=$record['metadata_json']??null;
    if(!is_string($raw))return null;
    $data=json_decode($raw,false,64,JSON_THROW_ON_ERROR);
    if(!$data instanceof stdClass)throw new SplitMediaIntegrityException('Medienherkunftsdaten sind ungültig.');
    $value=$data->editorial_description??null;
    if($value!==null&&!splitMediaDescriptionValid($value))
        throw new SplitMediaIntegrityException('Bildbeschreibung ist ungültig.');
    return $value;
}

function splitMediaDescriptionJson(string $original,?string $description): string
{
    $object=json_decode($original,false,64,JSON_THROW_ON_ERROR);
    if(!$object instanceof stdClass)throw new SplitMediaIntegrityException('Medienherkunftsdaten sind ungültig.');
    if($description===null)unset($object->editorial_description);else $object->editorial_description=$description;
    return json_encode($object,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}

function splitMediaMetadataBaseValues(array $record): array
{
    return ['title'=>$record['title'],'alt_text'=>$record['alt_text'],'creator'=>$record['creator'],'license'=>$record['license']];
}

function splitMediaMetadataBaseRevision(array $record): string
{
    return hash('sha256',json_encode(['rights_status'=>$record['rights_status']]+splitMediaMetadataBaseValues($record),
        JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}

function splitMediaMetadataRevision(array $record): string
{
    // Older four-field callers retain their contract. Extended forms bind all
    // metadata state so a stale form cannot overwrite another source/description.
    if(!array_key_exists('source_url',$record)||!is_string($record['metadata_json']??null))
        return splitMediaMetadataBaseRevision($record);
    return hash('sha256',json_encode(['rights_status'=>$record['rights_status']]+splitMediaMetadataBaseValues($record)
        +['source_url'=>$record['source_url'],'metadata_hash'=>hash('sha256',$record['metadata_json'])],
        JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}

function splitMediaMetadataDatabaseRow(PDO $database,string $siteId,string $mediaId): ?array
{
    $query=$database->prepare('SELECT rights_status,title,alt_text,creator,license,source_url,metadata_json,storage_key,checksum '
        ."FROM media_assets WHERE site_id=:site AND media_id=:media AND status='active' AND deleted=0");
    $query->execute(['site'=>$siteId,'media'=>$mediaId]);$row=$query->fetch();$query->closeCursor();
    return is_array($row)?$row:null;
}

function splitMediaExtendedMetadataMatches(?array $provenance,array $record): bool
{
    return $provenance===null||($provenance['source_url']===$record['source_url']
        &&$provenance['description']===splitMediaEditorialDescription($record));
}

function splitMediaReviewWasRequested(string $siteId, string $mediaId): bool
{
    $query = splitCmsDatabase()->prepare(
        "SELECT 1 FROM cms_audit_events WHERE site_id = :site AND object_type = 'media_asset' "
        . "AND object_id = :media AND action IN ('media.rights.review_requested','media.metadata.update_requested','media.metadata.updated') LIMIT 1"
    );
    $query->execute(['site' => $siteId, 'media' => $mediaId]);
    return $query->fetchColumn() !== false;
}

function splitMediaReviewAllowsPublic(string $siteId, string $mediaId, array $metadata): bool
{
    $review = splitMediaReview($siteId, $mediaId);
    $uploaded = is_string($metadata['storage_key'] ?? null) && str_starts_with($metadata['storage_key'], 'uploads/');
    if ($uploaded && ($review === null || ($review['catalog_snapshot']['origin'] ?? null) !== 'upload')) {
        error_log('Media upload review missing for asset ' . $mediaId . '; public output blocked.');
        return false;
    }
    if (!$uploaded && $review !== null && ($review['catalog_snapshot']['origin'] ?? null) === 'upload') {
        error_log('Media upload storage mismatch for asset ' . $mediaId . '; public output blocked.');
        return false;
    }
    if ($review === null && splitMediaReviewWasRequested($siteId, $mediaId)) {
        error_log('Media review missing for asset ' . $mediaId . '; public output blocked.');
        return false;
    }
    if ($review !== null && $review['rights_status'] !== 'approved') {
        error_log('Media rights mismatch for asset ' . $mediaId . '; public output blocked.');
        return false;
    }
    if ($review !== null && ($review['catalog_snapshot']['origin'] ?? null) === 'upload') {
        try {
            $upload = splitUploadedMediaAsset(splitRuntimeRoot(), $siteId, $mediaId);
            if ($upload !== $review['catalog_snapshot']) {
                error_log('Media upload metadata mismatch for asset ' . $mediaId . '; public output blocked.');
                return false;
            }
            if (!splitImageEditSourceAllowsPublic(splitContentDatabase(), $siteId, $upload, $metadata)) {
                error_log('Image edit source approval missing for asset ' . $mediaId . '; public output blocked.');
                return false;
            }
        } catch (RuntimeException | JsonException $error) {
            error_log('Media upload metadata unavailable for asset ' . $mediaId . '; public output blocked: '
                . $error->getMessage());
            return false;
        }
    }
    if ($review !== null && isset($review['editorial_metadata'])) {
        if (isset($review['editorial_provenance'])) {
            try {
                $current = splitMediaMetadataDatabaseRow(splitContentDatabase(), $siteId, $mediaId);
                if ($current === null || $current['rights_status'] !== 'approved'
                    || !splitMediaExtendedMetadataMatches($review['editorial_provenance'], $current)) {
                    error_log('Media source/description mismatch; public output blocked.');
                    return false;
                }
            } catch (Throwable) { return false; }
        }
        foreach (['title', 'alt_text', 'creator', 'license'] as $key) {
            if ($review['editorial_metadata'][$key] !== $metadata[$key]) {
                error_log('Media metadata mismatch for asset ' . $mediaId . '; public output blocked.');
                return false;
            }
        }
    }
    return true;
}

function splitSaveMediaReview(
    PDO $database,
    string $siteId,
    array $asset,
    string $status,
    string $expectedStatus,
    string $actorId,
    bool $confirmedImageEditRights = false
): void {
    $mediaId = $asset['asset_key'] ?? null;
    if (!is_string($mediaId) || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
        || ($asset['deleted'] ?? null) !== false
        || !in_array($status, ['unverified', 'approved', 'restricted'], true)
        || !in_array($expectedStatus, ['unverified', 'approved', 'restricted'], true)
        || $siteId !== splitSiteConfig()['site_id']) {
        throw new InvalidArgumentException('Ungültige Medienprüfung.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    if ($status === 'approved' && splitImageEditProvenance($asset) !== null && !$confirmedImageEditRights) {
        throw new InvalidArgumentException('Bitte ausdrücklich bestätigen, dass die Lizenz oder Freigabe die konkrete digitale Bearbeitung und Veröffentlichung erlaubt.');
    }
    $path = splitMediaReviewPath($mediaId, true);
    if ($path === null) {
        throw new SplitMediaIntegrityException('Das Medienmetadatenverzeichnis ist nicht verfügbar.');
    }
    splitAtomicSiteConfigUpdate($path, 'media-review-' . $mediaId, static function () use (
        $database, $siteId, $mediaId, $status, $expectedStatus, $cms, $actorId, $asset, $confirmedImageEditRights
    ): string {
        $query = $database->prepare(
            'SELECT rights_status, title, alt_text, creator, license, source_url, metadata_json FROM media_assets '
            . 'WHERE site_id = :site AND media_id = :media AND deleted = 0'
        );
        $query->execute(['site' => $siteId, 'media' => $mediaId]);
        $current = $query->fetch();
        $query->closeCursor();
        if (!is_array($current)) {
            throw new InvalidArgumentException('Das Medium wurde nicht gefunden oder ist gelöscht.');
        }
        if ($current['rights_status'] !== $expectedStatus) {
            throw new InvalidArgumentException('Die Medienrechte wurden geändert. Bitte neu laden.');
        }
        $site = splitSiteConfig();
        $currentAssets = splitAllMediaAssets(splitRuntimeRoot(), $site);
        $currentAsset = null;
        foreach ($currentAssets as $candidate) {
            if ($candidate['asset_key'] === $mediaId) {
                $currentAsset = $candidate;
                break;
            }
        }
        if ($currentAsset !== $asset) {
            throw new InvalidArgumentException('Der Medienkatalog wurde geändert. Bitte neu laden.');
        }
        if ($status === 'approved' && !splitImageEditSourceAllowsPublic($database, $siteId, $asset, $current, true)) {
            throw new InvalidArgumentException('Die Bearbeitung kann nur mit freigegebenem, unverändertem Original und übereinstimmenden Urheber- und Lizenzangaben freigegeben werden.');
        }
        $previousReview = splitMediaReview($siteId, $mediaId);
        $metadata = $previousReview['editorial_metadata'] ?? [
            'title' => $current['title'], 'alt_text' => $current['alt_text'],
            'creator' => $current['creator'], 'license' => $current['license'],
        ];
        splitValidateEditorialMediaMetadata($metadata);
        $provenance = $previousReview['editorial_provenance'] ?? null;
        if ($status === 'approved' && !splitMediaExtendedMetadataMatches($provenance, $current)) {
            throw new InvalidArgumentException('Quellenangaben stimmen nicht mit dem Medienstand überein. Bitte zuerst die Metadaten abgleichen.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $audit = ['previous' => $current['rights_status'], 'rights_status' => $status];
        $imageEdit = splitImageEditProvenance($asset);
        if ($imageEdit !== null && $status === 'approved' && $confirmedImageEditRights) {
            $audit += ['image_edit_rights_confirmed' => true, 'source_media_id' => $imageEdit['source_media_id']];
        }
        splitRecordAudit($cms, $siteId, $actorId, 'media.rights.review_requested', 'media_asset', $mediaId, $audit, $now);
        $json = json_encode([
            'format' => 'hybrid-cms-media-review', 'schema_version' => 1,
            'site_id' => $siteId, 'media_id' => $mediaId, 'rights_status' => $status,
            'reviewed_at' => $now, 'catalog_snapshot' => $asset, 'editorial_metadata' => $metadata,
        ] + ($provenance===null?[]:['editorial_provenance'=>$provenance]), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        if (strlen($json) > 1048576) {
            throw new SplitMediaIntegrityException('Die Medienprüfung ist zu groß.');
        }

        return $json;
    }, static function () use ($database, $siteId, $mediaId, $status, $expectedStatus, $cms, $actorId): void {
        splitSetMediaRightsStatus($database, $siteId, $mediaId, $status, $expectedStatus);
        splitRecordAudit($cms, $siteId, $actorId, 'media.rights.review', 'media_asset', $mediaId,
            ['rights_status' => $status], gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitNormalizeMediaMetadata(array $metadata): array
{
    $base=['title','alt_text','creator','license'];$extended=[...$base,'source_url','description'];
    if(array_diff($base,array_keys($metadata))!==[]||array_diff(array_keys($metadata),$extended)!==[]
        ||!in_array(count($metadata),[4,6],true))throw new InvalidArgumentException('Ungültige Medienmetadaten.');
    foreach($base as $key){
        if(!is_string($metadata[$key]??null)||strlen($metadata[$key])>2000
            ||!mb_check_encoding($metadata[$key],'UTF-8')||mb_strlen($metadata[$key],'UTF-8')>500
            ||preg_match('/[\x00-\x1f\x7f]/',$metadata[$key]))throw new InvalidArgumentException('Ein Medienmetadatenfeld ist ungültig.');
        $metadata[$key]=trim($metadata[$key])!==''?trim($metadata[$key]):null;
    }
    if(count($metadata)===6){
        if(!is_string($metadata['source_url']??null)||!is_string($metadata['description']??null))
            throw new InvalidArgumentException('Quellenangaben sind ungültig.');
        $source=trim($metadata['source_url']);$description=trim(str_replace(["\r\n","\r"],"\n",$metadata['description']));
        if(($source!==''&&!splitMediaSourceUrlValid($source))||!splitMediaDescriptionValid($description))
            throw new InvalidArgumentException('Bitte eine vollständige HTTP(S)-Originalquelle ohne Zugangsdaten und eine gültige Bildbeschreibung eingeben.');
        $metadata['source_url']=$source!==''?$source:null;$metadata['description']=$description!==''?$description:null;
    }
    return $metadata;
}

function splitMediaFirstMetadataSnapshot(PDO $database,string $siteId,string $mediaId,array $current): ?array
{
    if($current['rights_status']!=='unverified'||splitMediaReviewWasRequested($siteId,$mediaId))return null;
    $asset=splitMediaAssetByKey(splitRuntimeRoot(),splitSiteConfig(),$mediaId);
    if($asset===null||($asset['origin']??null)!=='upload'||$asset['deleted']!==false)return null;
    // Confirm the current active DB/file identity against the immutable upload.
    $file=$asset['files'][0];
    if($current['storage_key']!==$mediaId||$current['checksum']!==$file['sha256'])return null;
    $query=$database->prepare('SELECT storage_key,checksum,byte_size FROM media_files WHERE site_id=:site AND media_id=:media AND variant_key=\'original\'');
    $query->execute(['site'=>$siteId,'media'=>$mediaId]);$rows=$query->fetchAll();$query->closeCursor();
    if(count($rows)!==1||$rows[0]['storage_key']!==$file['path']||$rows[0]['checksum']!==$file['sha256']
        ||(int)$rows[0]['byte_size']!==$file['byte_size'])return null;
    return $asset;
}

function splitSaveMediaMetadata(
    PDO $database,string $siteId,string $mediaId,string $expectedRevision,array $metadata,string $actorId
): void {
    if($siteId!==splitSiteConfig()['site_id']||preg_match('/\A[a-f0-9]{32}\z/D',$mediaId)!==1
        ||preg_match('/\A[a-f0-9]{64}\z/D',$expectedRevision)!==1)
        throw new InvalidArgumentException('Ungültige Medienmetadaten.');
    $metadata=splitNormalizeMediaMetadata($metadata);$extended=count($metadata)===6;
    $cms=splitCmsDatabase();splitAssertAdminActor($cms,$siteId,$actorId);
    $before=splitMediaMetadataDatabaseRow($database,$siteId,$mediaId);
    if($before===null)throw new InvalidArgumentException('Das Medium ist nicht verfügbar.');
    $existing=splitMediaReview($siteId,$mediaId);
    if($existing===null&&splitMediaFirstMetadataSnapshot($database,$siteId,$mediaId,$before)===null)
        throw new InvalidArgumentException('Bitte zuerst die Medienrechte prüfen und speichern.');
    // Only an authorized, current unverified upload can create a first proof.
    $path=splitMediaReviewPath($mediaId,true);
    if($path===null)throw new SplitMediaIntegrityException('Medienmetadatenverzeichnis nicht verfügbar.');
    $previous=null;$next=null;
    splitAtomicSiteConfigUpdate($path,'media-review-'.$mediaId,static function()use(
        $database,$siteId,$mediaId,$expectedRevision,$metadata,$extended,$cms,$actorId,&$previous,&$next
    ):string{
        $current=splitMediaMetadataDatabaseRow($database,$siteId,$mediaId);
        if($current===null||(!hash_equals(splitMediaMetadataRevision($current),$expectedRevision)
            && ($extended||!hash_equals(splitMediaMetadataBaseRevision($current),$expectedRevision))))
            throw new InvalidArgumentException('Das Medium wurde geändert. Bitte neu laden.');
        $review=splitMediaReview($siteId,$mediaId);$now=gmdate('Y-m-d\TH:i:s\Z');
        if($review===null){
            $asset=splitMediaFirstMetadataSnapshot($database,$siteId,$mediaId,$current);
            if($asset===null)throw new InvalidArgumentException('Bitte zuerst die Medienrechte prüfen und speichern.');
            $review=['format'=>'hybrid-cms-media-review','schema_version'=>1,'site_id'=>$siteId,'media_id'=>$mediaId,
                'rights_status'=>'unverified','reviewed_at'=>$now,'catalog_snapshot'=>$asset];
        }elseif($review['rights_status']!==$current['rights_status']){
            throw new InvalidArgumentException('Bitte zuerst den Rechtestatus erneut prüfen und abgleichen.');
        }
        if($current['rights_status']==='approved'
            &&!splitMediaExtendedMetadataMatches($review['editorial_provenance']??null,$current))
            throw new InvalidArgumentException('Freigegebene Quellenangaben stimmen nicht mit dem Medienstand überein. Rechte bitte ausdrücklich getrennt prüfen.');
        $currentDescription=splitMediaEditorialDescription($current);
        $source=$extended?$metadata['source_url']:$current['source_url'];
        $description=$extended?$metadata['description']:$currentDescription;
        if($extended&&$current['rights_status']==='approved'
            &&($source!==$current['source_url']||$description!==$currentDescription))
            throw new InvalidArgumentException('Quellenangaben eines freigegebenen Mediums bleiben erhalten. Bitte Rechte bei Bedarf ausdrücklich separat neu prüfen.');
        if($extended&&($review['catalog_snapshot']['origin']??null)==='upload'
            &&splitUploadedMediaAsset(splitRuntimeRoot(),$siteId,$mediaId)!==$review['catalog_snapshot'])
            throw new InvalidArgumentException('Der ursprüngliche Upload wurde geändert. Bitte prüfen.');
        if($current['rights_status']==='approved'&&!splitImageEditSourceAllowsPublic($database,$siteId,$review['catalog_snapshot'],$metadata))
            throw new InvalidArgumentException('Eine freigegebene Bearbeitung benötigt übereinstimmende Urheber- und Lizenzangaben des freigegebenen Originals.');
        $editorial=array_intersect_key($metadata,array_fill_keys(['title','alt_text','creator','license'],true));
        if($extended||isset($review['editorial_provenance'])){
            $review['editorial_provenance']=splitValidateEditorialMediaProvenance([
                'source_url'=>$source,'description'=>$description]);
        }
        $jsonMetadata=$current['metadata_json'];
        if($description!==$currentDescription)$jsonMetadata=splitMediaDescriptionJson($jsonMetadata,$description);
        $previous=$current;$next=array_intersect_key($editorial,array_fill_keys(['title','alt_text','creator','license'],true))
            +['source_url'=>$source,'metadata_json'=>$jsonMetadata];
        $review['editorial_metadata']=$editorial;
        // Never change status, catalog snapshot, source bytes or a content publication.
        splitRecordAudit($cms,$siteId,$actorId,'media.metadata.update_requested','media_asset',$mediaId,
            ['fields'=>array_keys($metadata)],$now);
        $json=json_encode($review,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
        if(strlen($json)>1048576)throw new SplitMediaIntegrityException('Die Medienmetadaten sind zu groß.');
        return $json;
    },static function()use($database,$siteId,$mediaId,$cms,$actorId,&$previous,&$next):void{
        if(!is_array($previous)||!is_array($next))throw new LogicException('Der erwartete Medienstand fehlt.');
        $update=$database->prepare('UPDATE media_assets SET title=:title,alt_text=:alt_text,creator=:creator,license=:license,'
            .'source_url=:source_url,metadata_json=:metadata_json '
            ."WHERE site_id=:site AND media_id=:media AND deleted=0 AND status='active' AND rights_status=:previous_status "
            .'AND title IS :previous_title AND alt_text IS :previous_alt AND creator IS :previous_creator '
            .'AND license IS :previous_license AND source_url IS :previous_source AND metadata_json IS :previous_json');
        $update->execute($next+['site'=>$siteId,'media'=>$mediaId,'previous_status'=>$previous['rights_status'],
            'previous_title'=>$previous['title'],'previous_alt'=>$previous['alt_text'],'previous_creator'=>$previous['creator'],
            'previous_license'=>$previous['license'],'previous_source'=>$previous['source_url'],'previous_json'=>$previous['metadata_json']]);
        if($update->rowCount()!==1)throw new SplitMediaIntegrityException('Die Medienmetadaten wurden zwischenzeitlich geändert.');
        splitRecordAudit($cms,$siteId,$actorId,'media.metadata.updated','media_asset',$mediaId,[],gmdate('Y-m-d\TH:i:s\Z'));
    });
}

/** Only explicitly public locations on rights-cleared photos may be shown. */
function splitPublicPhotoLocation(?array $review): ?array
{
    $location = $review['catalog_snapshot']['legacy_record']['photoLocation'] ?? null;
    if (($review['rights_status'] ?? null) !== 'approved' || !is_array($location)
        || ($location['public'] ?? false) !== true) {
        return null;
    }
    foreach (['address', 'precision', 'source', 'license'] as $key) {
        if (!is_string($location[$key] ?? null) || trim($location[$key]) === ''
            || strlen($location[$key]) > 2000 || !mb_check_encoding($location[$key], 'UTF-8')) {
            return null;
        }
    }
    $latitude = $location['latitude'] ?? null;
    $longitude = $location['longitude'] ?? null;
    if ((!is_int($latitude) && !is_float($latitude)) || (!is_int($longitude) && !is_float($longitude))
        || !is_finite((float) $latitude) || !is_finite((float) $longitude)
        || abs($latitude) > 90 || abs($longitude) > 180
        || filter_var($location['source'], FILTER_VALIDATE_URL) === false
        || parse_url($location['source'], PHP_URL_SCHEME) !== 'https') {
        return null;
    }
    return ['address' => $location['address'], 'precision' => $location['precision'],
        'latitude' => $latitude, 'longitude' => $longitude, 'source' => $location['source'],
        'license' => $location['license']];
}

/** Non-destructive display correction using allow-listed presentation profiles. */
function splitPublicPhotoDisplay(?array $review): string
{
    if (($review['rights_status'] ?? null) !== 'approved') {
        return '';
    }
    return match ($review['catalog_snapshot']['legacy_record']['photoDisplay'] ?? null) {
        'night' => 'cms-photo-night',
        'detail' => 'cms-photo-detail',
        default => '',
    };
}
