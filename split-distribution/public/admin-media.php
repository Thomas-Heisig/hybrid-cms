<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-media-catalog.php';
require_once dirname(__DIR__) . '/core/app/split-media-thumbnails.php';
require_once dirname(__DIR__) . '/core/app/split-media-organization.php';
require_once dirname(__DIR__) . '/core/app/split-media-trash.php';
require_once dirname(__DIR__) . '/core/app/split-pinned-media.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $search = $_GET['q'] ?? '';
    $page = $_GET['page'] ?? '1';
    $type = $_GET['type'] ?? '';
    $rights = $_GET['rights'] ?? '';
    $alt = $_GET['alt'] ?? '';
    $folder = $_GET['folder'] ?? '';
    $tag = $_GET['tag'] ?? '';
    $trash = $_GET['trash'] ?? '';
    $archive = $_GET['archive'] ?? '';
    $view = $_GET['view'] ?? 'grid';
    $selected = $_GET['selected'] ?? '';
    $selectedTab = $_GET['tab'] ?? '';
    if (!is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $page) !== 1
        || !is_string($type) || !in_array($type, ['', 'image', 'video', 'audio', 'other'], true)
        || !is_string($rights) || !in_array($rights, ['', 'approved', 'unverified', 'restricted', 'unknown'], true)
        || !is_string($alt) || !in_array($alt, ['', 'missing', 'present'], true)
        || !is_string($folder) || strlen($folder) > 128 || !mb_check_encoding($folder, 'UTF-8')
        || !is_string($tag) || strlen($tag) > 128 || !mb_check_encoding($tag, 'UTF-8')
        || !is_string($trash) || !in_array($trash, ['', '1'], true)
        || !is_string($archive) || !in_array($archive, ['', '1'], true) || ($trash === '1' && $archive === '1')
        || !is_string($view) || !in_array($view, ['grid', 'list'], true)
        || !is_string($selectedTab) || !in_array($selectedTab,['','edit'],true)
        || !is_string($selected) || ($selected !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $selected) !== 1)) {
        http_response_code(400);
        exit;
    }
    $search = trim($search);
    $folder = trim($folder);
    $tag = trim($tag);
    $catalogQuery = array_filter(['q' => $search, 'type' => $type, 'rights' => $rights,
        'alt' => $alt, 'folder' => $folder, 'tag' => $tag, 'trash' => $trash, 'archive' => $archive, 'view' => $view],
        static fn (string $value): bool => $value !== '');
    $fileRequest = $method === 'GET' && (array_key_exists('asset', $_GET) || array_key_exists('file', $_GET));
    // Single-file requests and new uploads do not need a full listing.
    // Upload admission performs a bounded streaming count inside the write reservation.
    $uploadRequest = $method === 'POST' && ($_POST['action'] ?? null) === 'upload';
    $assets = ($fileRequest || $uploadRequest) ? [] : splitAllMediaAssets(splitRuntimeRoot(), $site);
    $contentDatabasePath = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR
        . 'state' . DIRECTORY_SEPARATOR . 'content.sqlite';
    $contentDatabase = is_file($contentDatabasePath) && !is_link($contentDatabasePath)
        ? splitContentDatabase()
        : null;
    if ($method === 'POST') {
        if ($user['role_key'] !== 'admin') {
            http_response_code(403);
            exit;
        }
        checkCsrf();
        if ($contentDatabase === null) {
            throw new SplitRuntimeException('Die Inhaltsdatenbank mit Medienrechten ist nicht verfügbar.');
        }
        try {
            $action = $_POST['action'] ?? 'rights';
            if (in_array($action, ['pinned-media-preview','pinned-media-apply'], true)) {
                $apply=$action==='pinned-media-apply';
                $allowed=$apply?['csrf','action','confirm','revision']:['csrf','action'];
                if(array_diff(array_keys($_POST),$allowed)!==[]||$_FILES!==[]
                    ||($apply&&($_POST['confirm']??null)!=='1')
                    ||($apply&&!is_string($_POST['revision']??null)))throw new InvalidArgumentException('Bitte die festgelegte Übernahme prüfen und ausdrücklich bestätigen.');
                try{$report=splitPinnedMediaRun($apply?'--apply':'--dry-run',$user['user_id'],$apply?$_POST['revision']:null);}
                catch(InvalidArgumentException $error){throw $error;}
                catch(Throwable $error){error_log('Gepinnter Medienimport abgebrochen: '.get_class($error).': '.$error->getMessage());http_response_code(503);
                    splitHtmlStart($site,'Medienimport abgebrochen',true);echo '<h1>Medienimport abgebrochen</h1><p role="alert">Die Prüfung oder gesicherte Übernahme konnte nicht bestätigt werden. Bitte Betreiber-Pins, freien Speicher und Datenbanksicherung prüfen. Bestehende Freigaben werden nicht verändert.</p><p><a href="admin-media.php">Zurück zum Medienkatalog</a></p>';splitHtmlEnd('',true);exit;}
                splitHtmlStart($site,'Gepinnte Projektmedien übernehmen',true);
                echo '<h1>Gepinnte Projektmedien übernehmen</h1><p role="status">'.($apply
                    ? h((string)$report['inserted']).' neue Medien erfolgreich übernommen. Bestehende Medien und ihre Freigaben bleiben unverändert.'
                    : 'Nur geprüft. Es wurden keine Dateien, Inhalte oder Freigaben verändert.').'</p>';
                echo '<p>Die Originaldateien bleiben unter ihren bisherigen URLs verfügbar. Neue Bibliothekseinträge bleiben bis zur gesonderten Rechteprüfung ungeprüft.</p>'
                    .'<div class="table-scroll"><table><thead><tr><th scope="col">Original</th><th scope="col">Medienkennung</th><th scope="col">SHA-256</th><th scope="col">Ergebnis</th></tr></thead><tbody>';
                $count=0;
                foreach($report['media'] as $entry){$isNew=$entry['status']==='new-unverified';if($isNew)$count++;
                    echo '<tr><td>'.h($entry['source']).'</td><td><code>'.h($entry['id']).'</code>'.($entry['id']!==$entry['expected_id']?'<br><small>Bestehende abweichende Kennung erhalten; Soll-Kennung: <code>'.h($entry['expected_id']).'</code></small>':'').'</td><td><code>'.h($entry['sha256']).'</code></td><td>'.($isNew?($apply?'Neu aufgenommen, ungeprüft':'Neu, ungeprüft vorgesehen'):'Bereits vorhanden; unverändert').'</td></tr>';}
                echo '</tbody></table></div>';
                if(isset($report['backup']))echo '<p>Geprüfte, exakte Datenbanksicherung: <code>'.h(basename(dirname($report['backup']['path']))).'</code> · SHA-256 <code>'.h($report['backup']['sha256']).'</code></p>';
                if(($report['audit_warning']??false)===true)echo '<p role="alert">Die Datenübernahme ist abgeschlossen, aber der Abschluss-Auditeintrag konnte nicht geschrieben werden. Sicherung und Ergebnis bleiben gültig.</p>';
                if(!$apply&&$count>0)echo '<form method="post" action="admin-media.php"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="pinned-media-apply"><input type="hidden" name="revision" value="'.h($report['revision']).'"><label><input type="checkbox" name="confirm" value="1" required> Die '.h((string)$count).' neuen Originaldateien additiv und ohne Freigabe übernehmen.</label><button type="submit">Geprüfte Medien übernehmen</button></form>';
                echo '<p><a href="admin-media.php">Zurück zum Medienkatalog</a></p>';
                splitHtmlEnd('',true);exit;
            }
            if ($action === 'bulk') {
                $bulkAction = $_POST['bulk_action'] ?? null;
                $selectedIds = $_POST['media_ids'] ?? null;
                if (!is_string($bulkAction)
                    || !is_array($selectedIds)
                    || count($selectedIds) < 1
                    || count($selectedIds) > 100
                    || ($_POST['confirm'] ?? null) !== '1'
                    || !in_array($bulkAction, ['archive', 'unarchive', 'trash', 'restore'], true)) {
                    throw new InvalidArgumentException('Bitte Medien auswählen und die Sammelaktion bestätigen.');
                }
                foreach ($selectedIds as $mediaId) {
                    if (!is_string($mediaId) || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1) {
                        throw new InvalidArgumentException('Eine ausgewählte Medienkennung ist ungültig.');
                    }
                    $asset = null;
                    foreach ($assets as $candidate) {
                        if ($candidate['asset_key'] === $mediaId) {
                            $asset = $candidate;
                            break;
                        }
                    }
                    if ($asset === null) {
                        throw new InvalidArgumentException('Ein ausgewähltes Medium ist nicht verfügbar.');
                    }
                    if (in_array($bulkAction, ['archive', 'unarchive'], true)) {
                        splitSetMediaArchived($contentDatabase, $site['site_id'], $asset, $user['user_id'],
                            $bulkAction === 'archive');
                    } else {
                        splitSetUploadedMediaTrash($contentDatabase, $site['site_id'], $asset, $user['user_id'],
                            $bulkAction === 'trash');
                    }
                }
                redirect('admin-media.php?' . http_build_query($catalogQuery));
            }
            if ($action === 'upload') {
                $upload = $_FILES['image'] ?? null;
                if (!is_array($upload) || !is_int($upload['error'] ?? null) || $upload['error'] !== UPLOAD_ERR_OK
                    || !is_string($upload['tmp_name'] ?? null) || !is_string($upload['name'] ?? null)) {
                    throw new InvalidArgumentException('Die Datei konnte nicht hochgeladen werden oder ist zu groß.');
                }
                $uploadedId=splitSaveUploadedMedia($contentDatabase, $site, $upload['tmp_name'], $upload['name'], $user['user_id']);
                if (($_SERVER['HTTP_X_CMS_UPLOAD_PROGRESS'] ?? '') === '1') {
                    header('X-CMS-Upload-Media-Id: '.$uploadedId);
                    http_response_code(204);
                    exit;
                }
                redirect('admin-media.php?'.http_build_query(['selected'=>$uploadedId,'tab'=>'edit']));
            }
            $mediaId = splitText($_POST, 'media_id', 32);
            if (in_array($action, ['archive', 'unarchive'], true)) {
                if (($_POST['confirm'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Die Aktion muss bestätigt werden.');
                }
                $asset = null;
                foreach ($assets as $candidate) {
                    if ($candidate['asset_key'] === $mediaId) {
                        $asset = $candidate;
                        break;
                    }
                }
                if ($asset === null) {
                    throw new InvalidArgumentException('Das Medium ist nicht verfügbar.');
                }
                try {
                    splitSetMediaArchived($contentDatabase, $site['site_id'], $asset, $user['user_id'], $action === 'archive');
                } catch (InvalidArgumentException $exception) {
                    throw $exception;
                } catch (Throwable $error) {
                    error_log('Medienarchiv nicht bestätigt: ' . $error->getMessage());
                    http_response_code(503);
                    exit('Die Aktion wurde nicht bestätigt. Bitte neu laden und den tatsächlichen Stand prüfen.');
                }
                redirect('admin-media.php?' . http_build_query(['archive' => $action === 'archive' ? '1' : '',
                    'trash' => $trash, 'selected' => $mediaId, 'view' => $view]));
            }
            if (in_array($action, ['trash', 'restore'], true)) {
                if (($_POST['confirm'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Die Aktion muss bestätigt werden.');
                }
                $asset = null;
                foreach ($assets as $candidate) {
                    if ($candidate['asset_key'] === $mediaId) {
                        $asset = $candidate;
                        break;
                    }
                }
                if ($asset === null) {
                    throw new InvalidArgumentException('Das Medium ist nicht verfügbar.');
                }
                try {
                    splitSetUploadedMediaTrash($contentDatabase, $site['site_id'], $asset, $user['user_id'], $action === 'trash');
                } catch (InvalidArgumentException $exception) {
                    throw $exception;
                } catch (Throwable $error) {
                    error_log('Medienpapierkorb nicht bestätigt: ' . $error->getMessage());
                    http_response_code(503);
                    exit('Die Aktion wurde nicht bestätigt. Bitte neu laden und den tatsächlichen Stand prüfen.');
                }
                $archivedAfterRestore = $action === 'restore' && isset(splitArchivedMediaIds($site['site_id'])[$mediaId]);
                redirect('admin-media.php?' . http_build_query(['trash' => $action === 'trash' ? '1' : '',
                    'archive' => $archivedAfterRestore ? '1' : '',
                    'selected' => $mediaId, 'view' => $view]));
            }
            if ($action === 'organization') {
                $asset = null;
                foreach ($assets as $candidate) {
                    if ($candidate['asset_key'] === $mediaId) {
                        $asset = $candidate;
                        break;
                    }
                }
                if ($asset === null || $asset['deleted']) {
                    throw new InvalidArgumentException('Das Medium ist nicht verfügbar.');
                }
                $statusQuery = $contentDatabase->prepare(
                    'SELECT status, deleted FROM media_assets WHERE site_id = :site AND media_id = :media'
                );
                $statusQuery->execute(['site' => $site['site_id'], 'media' => $mediaId]);
                $currentStatus = $statusQuery->fetch();
                if (is_array($currentStatus) && ((int) $currentStatus['deleted'] !== 0
                    || $currentStatus['status'] !== 'active')) {
                    throw new InvalidArgumentException('Das Medium ist nicht mehr aktiv.');
                }
                $newFolder = splitText($_POST, 'folder', 128);
                $newTags = splitText($_POST, 'tags', 1000);
                $revision = splitText($_POST, 'expected_revision', 32);
                try {
                    splitSaveMediaOrganization($site['site_id'], $mediaId, $newFolder, $newTags, $revision, $user['user_id']);
                } catch (InvalidArgumentException $exception) {
                    throw $exception;
                } catch (Throwable $error) {
                    error_log('Medienorganisation nicht bestätigt: ' . $error->getMessage());
                    http_response_code(503);
                    exit('Die Speicherung wurde nicht bestätigt. Bitte neu laden und den tatsächlichen Stand prüfen.');
                }
                redirect('admin-media.php?' . http_build_query($catalogQuery + ['selected' => $mediaId]));
            }
            if ($action === 'metadata') {
                $revision = splitText($_POST, 'expected_revision', 64);
                $base=['title','alt_text','creator','license'];$metadata=[];
                $extra=['source_url','description'];
                $extended=array_key_exists('source_url',$_POST)||array_key_exists('description',$_POST);
                $expected=['csrf','action','media_id','expected_revision',...$base,...($extended?$extra:[])];
                if(array_diff($expected,array_keys($_POST))!==[]||array_diff(array_keys($_POST),$expected)!==[]||$_FILES!==[])
                    throw new InvalidArgumentException('Ungültige Medienmetadaten.');
                foreach($base as $field)$metadata[$field]=splitText($_POST,$field,2000);
                if($extended){
                    $metadata['source_url']=splitText($_POST,'source_url',2000);
                    $metadata['description']=splitText($_POST,'description',8000);
                }
                splitSaveMediaMetadata($contentDatabase, $site['site_id'], $mediaId, $revision, $metadata, $user['user_id']);
                redirect('admin-media.php?' . http_build_query($catalogQuery + ['selected' => $mediaId,'tab'=>'edit']));
            }
            if ($action !== 'rights') {
                throw new InvalidArgumentException('Ungültige Medienaktion.');
            }
            $rightsStatus = splitText($_POST, 'rights_status', 16);
            $expectedStatus = splitText($_POST, 'expected_status', 16);
            if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
                || !in_array($rightsStatus, ['unverified', 'approved', 'restricted'], true)
                || !in_array($expectedStatus, ['unverified', 'approved', 'restricted'], true)) {
                throw new InvalidArgumentException('Ungültige Eingabe.');
            }
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            exit(h($exception->getMessage()));
        }
        try {
            $asset = null;
            foreach ($assets as $candidate) {
                if ($candidate['asset_key'] === $mediaId) {
                    $asset = $candidate;
                    break;
                }
            }
            if ($asset === null) {
                throw new InvalidArgumentException('Das Medium wurde nicht im Katalog gefunden.');
            }
            splitSaveMediaReview($contentDatabase, $site['site_id'], $asset, $rightsStatus, $expectedStatus, $user['user_id'],
                ($_POST['confirm_image_edit_rights'] ?? null) === '1');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            exit(h($exception->getMessage()));
        }
        redirect('admin-media.php?' . http_build_query($catalogQuery + ['selected' => $mediaId]));
    }
    if ($fileRequest) {
        try {
            $mediaId = $_GET['asset'] ?? null;
            $fileIndex = $_GET['file'] ?? null;
            $thumbnail = $_GET['thumbnail'] ?? null;
            $download = $_GET['download'] ?? null;
            $originalMetadata = $_GET['metadata'] ?? null;
            if ($originalMetadata !== null && !in_array($user['role_key'], ['admin', 'editor'], true)) {
                http_response_code(403); exit;
            }
            if (!is_string($mediaId) || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
                || !is_string($fileIndex) || (preg_match('/\A(?:0|[1-9][0-9]?)\z/D', $fileIndex) !== 1
                    && !($fileIndex === 'cover' && $thumbnail === '1' && $download === null))
                || ($thumbnail !== null && $thumbnail !== '1') || ($download !== null && $download !== '1')
                || ($thumbnail !== null && $download !== null)
                || ($originalMetadata !== null && ($originalMetadata !== '1' || $thumbnail !== null || $download !== null
                    || array_diff(array_keys($_GET), ['asset', 'file', 'metadata']) !== []))) {
                throw new InvalidArgumentException('Mediendatei nicht gefunden.');
            }
            $asset = splitMediaAssetByKey(splitRuntimeRoot(), $site, $mediaId);
            if ($asset === null || $asset['deleted']) {
                throw new InvalidArgumentException('Mediendatei nicht gefunden.');
            }
            if ($fileIndex === 'cover') {
                foreach ($asset['files'] as $index => $candidate) {
                    if (in_array($candidate['mime_type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
                        && $candidate['byte_size'] > 0 && $candidate['byte_size'] <= SPLIT_MEDIA_PREVIEW_LIMIT) {
                        $fileIndex = (string) $index;
                        break;
                    }
                }
                if ($fileIndex === 'cover') {
                    throw new InvalidArgumentException('Mediendatei nicht gefunden.');
                }
            }
            $uploaded = ($asset['origin'] ?? null) === 'upload';
            if ($contentDatabase === null && $uploaded) {
                throw new SplitRuntimeException('Der Uploadstatus kann derzeit nicht geprüft werden.');
            }
            if ($contentDatabase !== null) {
                $statusQuery = $contentDatabase->prepare(
                    'SELECT status, deleted FROM media_assets WHERE site_id = :site AND media_id = :media'
                );
                $statusQuery->execute(['site' => $site['site_id'], 'media' => $mediaId]);
                $record = $statusQuery->fetch();
                if (($uploaded && !is_array($record)) || (is_array($record)
                    && ((int) $record['deleted'] !== 0 || in_array($record['status'], ['trashed', 'purging'], true)))) {
                    throw new InvalidArgumentException('Mediendatei nicht gefunden.');
                }
            }
            // Authentication and current asset state have been checked. The file-only GET does not
            // use or modify the session again, so concurrent thumbnail loads need not wait for GD.
            if (session_status() === PHP_SESSION_ACTIVE && !session_write_close()) {
                throw new SplitRuntimeException('Die Redaktionssitzung konnte nicht geschlossen werden.');
            }
            if ($originalMetadata === '1') {
                if ($contentDatabase === null || !is_array($record ?? null) || ($record['status'] ?? null) !== 'active') {
                    throw new InvalidArgumentException('Mediendatei nicht gefunden.');
                }
                $file = $asset['files'][(int) $fileIndex] ?? null;
                if (!is_array($file) || !in_array($file['mime_type'], ['image/jpeg','image/png','image/webp','image/gif'], true)
                    || $file['byte_size'] < 1 || $file['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT) {
                    throw new InvalidArgumentException('Mediendatei nicht gefunden.');
                }
                require_once dirname(__DIR__) . '/core/app/split-image-metadata.php';
                $technical = splitOriginalImageMetadata(splitReadVerifiedMediaFile(splitRuntimeRoot(), $file), $file['mime_type']);
                header('Cache-Control: no-store, private, max-age=0');
                header('Referrer-Policy: no-referrer');
                header('X-Robots-Tag: noindex, nofollow');
                header('Content-Type: text/html; charset=UTF-8');
                echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                    . '<title>Private Aufnahmedaten</title><link rel="stylesheet" href="admin-assets.php?file=css"></head><body><main>'
                    . '<h1>Private Aufnahmedaten</h1><p>' . h(basename($file['path'])) . '</p>'
                    . '<p>Die verifizierte Originaldatei bleibt unverändert einschließlich eingebetteter EXIF-, IPTC- und XMP-Daten. '
                    . 'Diese Ansicht liest ausgewählte Angaben nur für die Redaktion aus; sie ändert keine Datei, Rechteprüfung oder öffentliche Fassung.</p>'
                    . '<p><a href="' . h('admin-media.php?' . http_build_query(['selected'=>$mediaId])) . '">Zurück zum Medium</a> · '
                    . '<a href="' . h('admin-media.php?' . http_build_query(['asset'=>$mediaId,'file'=>$fileIndex,'download'=>'1'])) . '">Original unverändert herunterladen</a></p>';
                $sourceEdit = splitImageEditProvenance($asset);
                if ($sourceEdit !== null) {
                    echo '<p>Diese Datei ist eine digitale Bearbeitung. Die eingebetteten Aufnahmedaten des verknüpften Originals bleiben erhalten: <a href="'
                        . h('admin-media.php?' . http_build_query(['selected'=>$sourceEdit['source_media_id']]))
                        . '">Quellmedium öffnen</a>.</p>';
                }
                foreach (['technical'=>'Technische Daten','exif'=>'EXIF','iptc'=>'IPTC','xmp'=>'XMP'] as $name=>$label) {
                    echo '<section><h2>' . h($label) . '</h2>';
                    if ($technical[$name] === []) echo '<p>Keine auslesbaren Angaben.</p>';
                    else {
                        echo '<dl>';
                        foreach ($technical[$name] as $field=>$value) {
                            echo '<dt>' . h($field) . '</dt><dd>' . nl2br(h(is_array($value) ? implode("\n",$value) : $value)) . '</dd>';
                        }
                        echo '</dl>';
                    }
                    echo '</section>';
                }
                echo '<details><summary>Private GPS-Aufnahmekoordinaten prüfen</summary>'
                    . '<p>Eine Kamera- bzw. Geräteposition ist keine verifizierte Objektposition. '
                    . 'Diese Angaben bleiben privat. Nur nach Prüfung und ausdrücklicher Auswahl dürfen einzelne geeignete Angaben '
                    . 'in einem Beitragsentwurf übernommen und über dessen reguläre Freigabe veröffentlicht werden.</p>';
                if ($technical['gps'] === [] && $technical['gps_contexts'] === []) echo '<p>Keine gültigen GPS-Koordinaten auslesbar.</p>';
                else {
                    echo '<dl>';
                    foreach ($technical['gps'] as $source=>$point) {
                        if ($source === 'XMP') continue; // shown below with its exact resource role
                        echo '<dt>' . h($source) . '</dt><dd>Breitengrad: ' . h((string)$point['latitude'])
                            . ' · Längengrad: ' . h((string)$point['longitude']) . '</dd>';
                    }
                    echo '</dl>';
                }
                foreach ($technical['gps_contexts'] as $context) {
                    $role = ['capture'=>'XMP-Aufnahme (Kameraposition)', 'created'=>'IPTC Location Created (Ort der Entstehung)',
                        'shown'=>'IPTC Location Shown (dargestellter Ort)'][$context['role']];
                    echo '<section><h3>' . h($role . ' · Ressource ' . $context['resource']) . '</h3>';
                    if ($context['status'] === 'complete') {
                        echo '<p>Breitengrad: ' . h((string)$context['latitude']) . ' · Längengrad: ' . h((string)$context['longitude']) . '</p>';
                    } else {
                        echo '<p>Unvollständige, ungültige oder mehrdeutige Angaben; kein Koordinatenpaar gebildet.</p><dl>';
                        foreach (['latitude'=>'Breitengrad', 'longitude'=>'Längengrad'] as $axis=>$label) {
                            echo '<dt>' . h($label) . '</dt><dd>' . h(implode(' · ', $context[$axis . '_values']) ?: 'Nicht auslesbar') . '</dd>';
                        }
                        echo '</dl>';
                    }
                    echo '</section>';
                }
                echo '<p>Besuchereingänge oder Routenpunkte sind gesondert redaktionell zu prüfen; keiner dieser Bildstandorte wird automatisch übernommen.</p></details>';
                if ($technical['warnings'] !== []) {
                    echo '<section><h2>Hinweise</h2><ul>';
                    foreach (array_unique($technical['warnings']) as $warning) echo '<li>' . h($warning) . '</li>';
                    echo '</ul></section>';
                }
                echo '</main></body></html>';
                exit;
            }
            if ($download === '1') {
                $file = $asset['files'][(int) $fileIndex] ?? null;
                if (!is_array($file) || $file['byte_size'] < 1
                    || $file['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT) {
                    throw new InvalidArgumentException('Mediendatei nicht gefunden.');
                }
                $bytes = splitReadVerifiedMediaFile(splitRuntimeRoot(), $file);
                header("Content-Security-Policy: default-src 'none'; sandbox");
                header('X-Content-Type-Options: nosniff');
                header('Referrer-Policy: no-referrer');
                header('Cache-Control: no-store');
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . basename($file['path']) . '"');
                header('Content-Length: ' . strlen($bytes));
                echo $bytes;
                exit;
            }
            $preview = splitMediaPreview(splitRuntimeRoot(), [$asset], $mediaId, $fileIndex, true);
            $bytes = $thumbnail === '1' ? splitMediaThumbnail($preview['bytes']) : $preview['bytes'];
            if ($preview['mime_type'] === 'application/pdf') {
                header('Content-Disposition: attachment; filename="dokument.pdf"');
            }
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Referrer-Policy: no-referrer');
            header('Content-Type: ' . ($thumbnail === '1' ? 'image/png' : $preview['mime_type']));
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
        } catch (InvalidArgumentException) {
            http_response_code(404);
        }
        exit;
    }
    $mediaRecords = [];
    if ($contentDatabase !== null) {
        $rightsQuery = $contentDatabase->prepare(
            'SELECT media_id, rights_status, title, alt_text, creator, license, source_url, metadata_json, status, deleted '
            . 'FROM media_assets WHERE site_id = :site_id'
        );
        $rightsQuery->execute(['site_id' => $site['site_id']]);
        foreach ($rightsQuery->fetchAll() as $rightsRow) {
            $mediaRecords[$rightsRow['media_id']] = $rightsRow;
        }
    }
    $organizations = splitMediaOrganizations($site['site_id']);
    $archivedIds = splitArchivedMediaIds($site['site_id']);
    $filtersUnavailable = $contentDatabase === null && ($rights !== '' || $alt !== '' || $trash === '1' || $archive === '1');
    $matches = array_values(array_filter($assets, static function (array $asset) use ($search, $mediaRecords, $organizations,
        $archivedIds, $type, $rights, $alt, $folder, $tag, $trash, $archive, $filtersUnavailable): bool {
        if ($filtersUnavailable) {
            return false;
        }
        $organization = $organizations[$asset['asset_key']] ?? ['folder' => '', 'tags' => []];
        if ($folder !== '' && mb_strtolower($organization['folder'], 'UTF-8') !== mb_strtolower($folder, 'UTF-8')) {
            return false;
        }
        if ($tag !== '' && !in_array(mb_strtolower($tag, 'UTF-8'),
            array_map(static fn (string $value): string => mb_strtolower($value, 'UTF-8'), $organization['tags']), true)) {
            return false;
        }
        $mediaRecord = $mediaRecords[$asset['asset_key']] ?? null;
        $isTrashed = in_array($mediaRecord['status'] ?? null, ['trashed', 'purging'], true)
            && (int) ($mediaRecord['deleted'] ?? 0) === 1;
        if (($trash === '1') !== $isTrashed) {
            return false;
        }
        if (!$isTrashed && (($archive === '1') !== isset($archivedIds[$asset['asset_key']]))) {
            return false;
        }
        if ($rights !== '' && ($mediaRecord['rights_status'] ?? 'unknown') !== $rights) {
            return false;
        }
        if ($alt !== '') {
            if ($mediaRecord === null) {
                return false;
            }
            $hasAlt = is_string($mediaRecord['alt_text']) && trim($mediaRecord['alt_text']) !== '';
            if (($alt === 'present') !== $hasAlt) {
                return false;
            }
        }
        if ($type !== '') {
            $found = $type === 'other' && $asset['files'] === [];
            foreach ($asset['files'] as $file) {
                $mime = $file['mime_type'];
                if ($type === 'other'
                    ? !str_starts_with($mime, 'image/') && !str_starts_with($mime, 'video/')
                        && !str_starts_with($mime, 'audio/')
                    : str_starts_with($mime, $type . '/')) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        if ($search === '') {
            return true;
        }
        $fields = [$asset['asset_key'], $asset['legacy_media_id'] ?? '', $organization['folder'], ...$organization['tags']];
        foreach (['title', 'originalName', 'altText', 'description', 'category', 'creator', 'license',
            'legacyArchiveFile'] as $field) {
            if (is_string($asset['legacy_record'][$field] ?? null)) {
                $fields[] = $asset['legacy_record'][$field];
            }
        }
        $archiveId = $asset['legacy_record']['legacyArchiveId'] ?? null;
        if (is_int($archiveId) || is_string($archiveId)) {
            $fields[] = (string) $archiveId;
        }
        foreach (['title', 'alt_text', 'creator', 'license', 'source_url'] as $field) {
            if (is_string($mediaRecords[$asset['asset_key']][$field] ?? null)) {
                $fields[] = $mediaRecords[$asset['asset_key']][$field];
            }
        }
        try{$fields[]=splitMediaEditorialDescription($mediaRecords[$asset['asset_key']]??[])??'';}catch(Throwable){}
        foreach ($asset['files'] as $file) {
            $fields[] = $file['path'];
            $fields[] = $file['sha256'];
        }
        return mb_stripos(implode(' ', $fields), $search, 0, 'UTF-8') !== false;
    }));
    $pageNumber = $filtersUnavailable ? 1 : (int) $page;
    if ($selected !== '' && !array_key_exists('page', $_GET)) {
        foreach ($matches as $index => $match) {
            if ($match['asset_key'] === $selected) {
                $pageNumber = intdiv($index, 30) + 1;
                break;
            }
        }
    }
    $pages = max(1, (int) ceil(count($matches) / 30));
    if ($pageNumber > $pages) {
        http_response_code(404);
        exit;
    }
    splitHtmlStart($site, 'Medienkatalog', true);
    echo '<header class="media-page-header"><div><h1>Medienkatalog</h1>'
        . '<p>Medien, Rechte, Verwendungen und Metadaten zentral verwalten.</p></div>'
        . '<div class="media-page-actions">';
    echo '<a class="cms-secondary-action" href="bilderbibliothek.php">Bildarchiv ansehen</a>';
    if ($user['role_key'] !== 'reviewer') {
        echo '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a>';
    }
    echo '</div></header>'
        . '<section class="media-stats" aria-label="Medienübersicht">'
        . '<article><span>Treffer</span><strong>' . count($matches) . '</strong></article>'
        . '<article><span>Ansicht</span><strong>' . ($view === 'grid' ? 'Kacheln' : 'Liste') . '</strong></article>'
        . '<article><span>Bereich</span><strong>' . ($trash === '1' ? 'Papierkorb' : ($archive === '1' ? 'Archiv' : 'Aktiv')) . '</strong></article>'
        . '</section>'
        . '<nav class="cms-overview-presets media-area-nav" aria-label="Medienbereiche">'
        . '<a href="admin-media.php"' . ($trash === '' && $archive === '' ? ' aria-current="page"' : '') . '>Aktive Medien</a> · '
        . '<a href="admin-media.php?archive=1"' . ($archive === '1' ? ' aria-current="page"' : '') . '>Medienarchiv</a> · '
        . '<a href="admin-media.php?trash=1"' . ($trash === '1' ? ' aria-current="page"' : '') . '>Medienpapierkorb</a></nav>';
    if ($archive === '1') {
        echo '<p>Das Medienarchiv ordnet Medien nur im Backend ein. Bestehende Verwendungen und '
            . 'öffentliche Freigaben bleiben unverändert.</p>';
    }
    if ($trash === '1') {
        echo '<p>Der Papierkorb enthält verschobene Uploads. Endgültiges Löschen ist nur offline '
            . 'mit dem dokumentierten Kommandozeilenwerkzeug möglich.</p>';
    }
    if ($user['role_key'] === 'admin') {
        echo '<details><summary>Bildverweise aus Alttexten zuordnen</summary>'
            . '<p>Der Legacy-Medienabgleich prüft Bildfelder und Bildblöcke historischer Textfassungen '
            . 'zunächst ohne Änderungen. Bereits veröffentlichte Fassungen und gelöschte oder '
            . 'nicht eindeutig zuordenbare Medien werden nicht neu verknüpft.</p>'
            . '<p>Das Werkzeug <code>core\bin\link-legacy-media.php</code> wird auf der Kommandozeile '
            . 'mit Instanzordner, Legacy-Sicherung und <code>--dry-run</code> aufgerufen. '
            . 'Vor <code>--apply</code> ist eine konsistente externe Sicherung erforderlich. '
            . 'Anleitung: <code>docs\media-recovery-and-themes.md</code>.</p></details>';
    }
    if ($contentDatabase === null) {
        echo '<p role="alert">Die Mediendatenbank ist nicht verfügbar. Filter für Rechte und Alternativtext '
            . 'sowie Papierkorb und Bearbeitung stehen derzeit nicht zur Verfügung.</p>';
    }
    if ($user['role_key'] === 'admin' && $contentDatabase !== null) {
        $pendingUploads = splitPendingMediaUploadCount(splitRuntimeRoot());
        if ($pendingUploads > 0) {
            echo '<p role="alert">' . $pendingUploads
                . ' unvollständige Uploads müssen im privaten Datenbestand geprüft werden.</p>';
        }
        $pendingPurges = $contentDatabase->prepare(
            "SELECT COUNT(*) FROM media_assets WHERE site_id = :site AND status = 'purging'"
        );
        $pendingPurges->execute(['site' => $site['site_id']]);
        if ((int) $pendingPurges->fetchColumn() > 0 || splitPendingMediaPurgeCount(splitRuntimeRoot()) > 0) {
            echo '<p role="alert">Eine Medienlöschung ist unvollständig. Den Offline-Löschlauf anhand '
                . 'des Auditprotokolls und der Betriebsanleitung prüfen und gegebenenfalls fortsetzen.</p>';
        }
        try{$hasPinnedMedia=splitPinnedMediaConfig()!==[];}catch(Throwable $pinError){$hasPinnedMedia=false;error_log('Gepinnter Medienimport ist nicht verfuegbar.');echo '<p role="alert">Der Betreiber-Medien-Pin ist nicht lesbar. Keine Uebernahme moeglich.</p>';}
        if($hasPinnedMedia)echo '<section class="cms-media-upload"><h2>Projektmedien übernehmen</h2><p>Nur fest vom Betreiber hinterlegte Originaldateien. Prüfung vor Übernahme, keine doppelte Anlage und keine automatische Freigabe.</p><form method="post" action="admin-media.php"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="pinned-media-preview"><button type="submit">Gepinnte Projektmedien prüfen</button></form></section>';
        echo '<form method="post" enctype="multipart/form-data" action="admin-media.php" data-media-upload class="media-upload-form">'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="upload">'
            . '<label for="media-upload" data-upload-label>Datei hochladen (JPEG, PNG, GIF, WebP, MP3, MP4 oder PDF; höchstens 20 MiB)</label>'
            . '<input id="media-upload" name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp,audio/mpeg,video/mp4,application/pdf" required>'
            . '<p>MP3, MP4 und PDF werden im Original ausgeliefert und können Metadaten oder aktive Inhalte enthalten. '
            . 'Es findet keine Malwareprüfung statt; Dateien vor der Freigabe prüfen.</p>'
            . '<button type="submit">Hochladen</button>'
            . '<progress max="100" value="0" aria-label="Upload-Fortschritt" hidden></progress>'
            . '<p role="status" aria-live="polite" data-upload-status></p></form>';
    }
    echo '<form method="get" class="cms-media-filters media-filter-bar"><label for="q">Suche'
        . '<input id="q" name="q" maxlength="128" value="' . h($search) . '"></label>'
        . '<label>Ordner <input name="folder" maxlength="64" value="' . h($folder) . '"></label>'
        . '<label>Schlagwort <input name="tag" maxlength="64" value="' . h($tag) . '"></label>';
    if ($trash === '1') {
        echo '<input type="hidden" name="trash" value="1">';
    }
    if ($archive === '1') {
        echo '<input type="hidden" name="archive" value="1">';
    }
    $filterOptions = [
        'type' => ['Medientyp', $type, ['' => 'Alle Typen', 'image' => 'Bilder', 'video' => 'Videos',
            'audio' => 'Audio', 'other' => 'Andere / ohne Datei']],
        'rights' => ['Rechte (Datenbank)', $rights, ['' => 'Alle Rechte', 'approved' => 'Freigegeben',
            'unverified' => 'Ungeprüft', 'restricted' => 'Eingeschränkt', 'unknown' => 'Ohne Datenbankeintrag']],
        'alt' => ['Alternativtext (Datenbank)', $alt, ['' => 'Alle', 'present' => 'Vorhanden', 'missing' => 'Fehlend']],
        'view' => ['Ansicht', $view, ['grid' => 'Kacheln', 'list' => 'Liste']],
    ];
    foreach ($filterOptions as $name => [$label, $value, $options]) {
        echo '<label>' . h($label) . '<select name="' . h($name) . '"'
            . ($contentDatabase === null && in_array($name, ['rights', 'alt'], true) ? ' disabled' : '') . '>';
        foreach ($options as $option => $optionLabel) {
            echo '<option value="' . h($option) . '"' . ($value === $option ? ' selected' : '')
                . '>' . h($optionLabel) . '</option>';
        }
        echo '</select></label>';
    }
    echo '<button type="submit">Anwenden</button><a href="admin-media.php">Filter zurücksetzen</a></form>';
    $activeFilters = [];
    if ($search !== '') {
        $activeFilters['q'] = 'Suche: ' . $search;
    }
    if ($folder !== '') {
        $activeFilters['folder'] = 'Ordner: ' . $folder;
    }
    if ($tag !== '') {
        $activeFilters['tag'] = 'Schlagwort: ' . $tag;
    }
    foreach (['type', 'rights', 'alt'] as $name) {
        [$label, $value, $options] = $filterOptions[$name];
        if ($value !== '') {
            $activeFilters[$name] = $label . ': ' . $options[$value];
        }
    }
    if ($activeFilters !== []) {
        echo '<div class="cms-filter-chips" aria-label="Aktive Filter">';
        foreach ($activeFilters as $name => $label) {
            $query = $catalogQuery;
            unset($query[$name]);
            echo '<a href="admin-media.php?' . h(http_build_query($query)) . '" aria-label="'
                . h($label . ' entfernen') . '">' . h($label) . ' ×</a> ';
        }
        echo '</div>';
    }
    if (!$filtersUnavailable) {
        echo '<p>' . count($matches) . ' Treffer</p>';
    }
    if (!$filtersUnavailable && ($rights !== '' || $alt !== '')) {
        echo '<p>Rechte- und Alternativtextfilter verwenden den Datenbankstand. '
            . 'Abweichungen vom gespeicherten Prüfstand werden am Medium angezeigt.</p>';
    }
    if (count($matches) > 100) {
        echo '<p>Mehr als 100 Treffer: Verfeinern Sie die Suche oder verwenden Sie Filter.</p>';
    }
    if (!$filtersUnavailable && $matches === []) {
        echo $trash === '1' ? '<p>Keine Uploads im Papierkorb für diese Filter.</p>' : ($archive === '1'
            ? '<p>Keine Medien im Archiv für diese Filter.</p>' : ($assets === []
            ? '<p>Noch keine Medien vorhanden.</p>'
            : '<p>Keine Medien für diese Filter. <a href="admin-media.php">Filter zurücksetzen</a></p>'));
    }
    if ($user['role_key'] === 'admin' && $contentDatabase !== null) {
        echo '<form class="media-bulk-bar" id="media-bulk-form" method="post" action="admin-media.php" data-media-bulk>'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="bulk">'
            . '<label class="media-bulk-all"><input type="checkbox" data-media-bulk-all> Alle</label>'
            . '<strong><span data-media-selected-count>0</span> ausgewählt</strong>'
            . '<label>Gemeinsame Aktion <select name="bulk_action" required>'
            . '<option value="">Bitte wählen</option>'
            . '<option value="archive">Ins Medienarchiv verschieben</option>'
            . '<option value="unarchive">Aus Medienarchiv holen</option>'
            . '<option value="trash">In Papierkorb verschieben</option>'
            . '<option value="restore">Aus Papierkorb wiederherstellen</option>'
            . '</select></label>'
            . '<label><input type="checkbox" name="confirm" value="1" required> Aktion bestätigen</label>'
            . '<button type="submit" class="media-bulk-submit" disabled data-media-bulk-submit>Ausgewählte ausführen</button>'
            . '<button type="button" class="media-bulk-clear" data-media-bulk-clear>Auswahl löschen</button>'
            . '</form>';
    }
    if (!$filtersUnavailable && $selected !== '' && !in_array($selected, array_column($matches, 'asset_key'), true)) {
        echo '<p>Das ausgewählte Medium entspricht nicht mehr den aktuellen Filtern. '
            . '<a href="admin-media.php?' . h(http_build_query(['selected' => $selected, 'view' => $view]))
            . '">Medium ohne Filter anzeigen</a></p>';
    }
    $usageQuery = $contentDatabase?->prepare(
        'SELECT u.content_id, u.version_id, u.usage_role, v.title, v.slug, v.version_no, v.lifecycle, p.route '
        . 'FROM content_media_usages u JOIN content_versions v '
        . 'ON v.site_id = u.site_id AND v.version_id = u.version_id AND v.content_id = u.content_id '
        . 'JOIN content_items i ON i.site_id = u.site_id AND i.content_id = u.content_id '
        . 'AND i.deleted_at IS NULL LEFT JOIN content_publications p '
        . 'ON p.site_id = u.site_id AND p.content_id = u.content_id AND p.version_id = u.version_id '
        . 'WHERE u.site_id = :site AND u.media_id = :media '
        . 'ORDER BY v.title COLLATE NOCASE, v.version_no DESC, u.sort_order'
    );
    echo '<ul class="cms-media-items cms-media-' . h($view) . '">';
    foreach (array_slice($matches, ($pageNumber - 1) * 30, 30) as $asset) {
        $record = $asset['legacy_record'];
        $organization = $organizations[$asset['asset_key']] ?? ['folder' => '', 'tags' => [], 'revision' => ''];
        $mediaRecord = $mediaRecords[$asset['asset_key']] ?? null;
        $isPurging = ($mediaRecord['status'] ?? null) === 'purging' && (int) ($mediaRecord['deleted'] ?? 0) === 1;
        $isTrashed = in_array($mediaRecord['status'] ?? null, ['trashed', 'purging'], true)
            && (int) ($mediaRecord['deleted'] ?? 0) === 1;
        $isArchived = isset($archivedIds[$asset['asset_key']]);
        $rightsStatus = $mediaRecord['rights_status'] ?? null;
        $review = is_string($rightsStatus) ? splitMediaReview($site['site_id'], $asset['asset_key']) : null;
        $title = $mediaRecord['title'] ?? $record['title'] ?? '';
        $previewIndex = null;
        foreach ($asset['files'] as $index => $file) {
            if (!$asset['deleted'] && !$isTrashed && in_array($file['mime_type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
                && $file['byte_size'] > 0 && $file['byte_size'] <= SPLIT_MEDIA_PREVIEW_LIMIT) {
                $previewIndex = $index;
                break;
            }
        }
        $displayTitle = is_string($title) && trim($title) !== '' ? $title
            : ($asset['legacy_media_id'] === null ? 'Upload' : 'Medium ' . $asset['legacy_media_id']);
        $dialogSelected = $selected === $asset['asset_key'];
        $formatLabels = [];
        $totalBytes = 0;
        foreach ($asset['files'] as $file) {
            $extension = strtoupper(pathinfo($file['path'], PATHINFO_EXTENSION));
            $formatLabels[] = $extension !== '' ? $extension : $file['mime_type'];
            $totalBytes += $file['byte_size'];
        }
        $metadata = null;
        $metadataMismatch = false;
        if (is_string($rightsStatus) && $review !== null && $review['rights_status'] === $rightsStatus) {
            $metadata = $review['editorial_metadata'] ?? [
                'title' => $mediaRecord['title'], 'alt_text' => $mediaRecord['alt_text'],
                'creator' => $mediaRecord['creator'], 'license' => $mediaRecord['license'],
            ];
            foreach (['title', 'alt_text', 'creator', 'license'] as $field) {
                if ($metadata[$field] !== $mediaRecord[$field]) {
                    $metadataMismatch = true;
                    break;
                }
            }
        }
        // A new unverified upload can enter its metadata immediately, without
        // pressing a rights-review or publication button first.
        $firstMetadata = $review===null&&$rightsStatus==='unverified'
            &&($asset['origin']??null)==='upload'&&($mediaRecord['status']??null)==='active'
            &&!splitMediaReviewWasRequested($site['site_id'],$asset['asset_key']);
        if($firstMetadata)$metadata=splitMediaMetadataBaseValues($mediaRecord);
        $metadataValues = $metadata ?? [
            'title' => $mediaRecord['title'] ?? $record['title'] ?? '',
            'alt_text' => $mediaRecord['alt_text'] ?? $record['altText'] ?? '',
            'creator' => $mediaRecord['creator'] ?? $record['creator'] ?? '',
            'license' => $mediaRecord['license'] ?? $record['license'] ?? '',
        ];
        try{
            $provenance=$review['editorial_provenance']??['source_url'=>$mediaRecord['source_url']??null,
                'description'=>splitMediaEditorialDescription($mediaRecord??[])];
            if($mediaRecord!==null) $metadataMismatch=$metadataMismatch||!splitMediaExtendedMetadataMatches($review['editorial_provenance']??null,$mediaRecord);
        }catch(Throwable){
            $provenance=['source_url'=>$mediaRecord['source_url']??null,'description'=>null];$metadataMismatch=true;
        }
        $metadataValues+=$provenance;
        $editTab=$dialogSelected&&$selectedTab==='edit';
        $usages = [];
        if ($usageQuery instanceof PDOStatement) {
            $usageQuery->execute(['site' => $site['site_id'], 'media' => $asset['asset_key']]);
            $usages = $usageQuery->fetchAll();
        }
        $actionUrl = 'admin-media.php?' . http_build_query($catalogQuery + ['selected' => $asset['asset_key']]);
        $canReview = $user['role_key'] === 'admin' && is_string($rightsStatus)
            && !$asset['deleted'] && !$isTrashed;
        $imageEdit = splitImageEditProvenance($asset);
        $canArchive = $user['role_key'] === 'admin' && $mediaRecord !== null && !$asset['deleted'] && !$isPurging
            && (($mediaRecord['status'] === 'active' && (int) $mediaRecord['deleted'] === 0)
                || ($isArchived && $isTrashed));
        $canTrash = $user['role_key'] === 'admin' && $mediaRecord !== null
            && ($asset['origin'] ?? null) === 'upload' && !$asset['deleted'] && !$isPurging
            && ($isTrashed || (($mediaRecord['status'] ?? null) === 'active'
                && (int) ($mediaRecord['deleted'] ?? 0) === 0));
        $tabPrefix = 'media-' . $asset['asset_key'];
        echo '<li><article class="media-card" id="medium-' . h($asset['asset_key']) . '" data-media-card'
            . ($dialogSelected ? ' data-media-selected="true"' : '') . '>';
        if ($user['role_key'] === 'admin') {
            echo '<label class="media-card-select"><input type="checkbox" name="media_ids[]" value="'
                . h($asset['asset_key']) . '" form="media-bulk-form" data-media-select>'
                . '<span>Auswählen</span></label>';
        }
        if ($previewIndex !== null) {
            $thumbnailUrl = 'admin-media.php?' . http_build_query(['asset' => $asset['asset_key'],
                'file' => $previewIndex, 'thumbnail' => '1']);
            echo '<button type="button" class="cms-media-open-preview" data-media-dialog-open hidden'
                . ' aria-label="' . h($displayTitle . ' groß ansehen und bearbeiten') . '">'
                . '<img class="cms-media-thumbnail" src="' . h($thumbnailUrl)
                . '" alt="" width="320" height="240" loading="lazy" decoding="async"></button>';
        } else {
            $firstType = $asset['files'][0]['mime_type'] ?? 'Datei';
            $firstExtension = isset($asset['files'][0]['path'])
                ? strtoupper(pathinfo($asset['files'][0]['path'], PATHINFO_EXTENSION)) : '';
            echo '<button type="button" class="cms-media-placeholder cms-media-open-preview"'
                . ' data-media-dialog-open hidden aria-label="' . h($displayTitle . ' öffnen und bearbeiten') . '">'
                . h($firstExtension !== '' ? $firstExtension : $firstType) . '</button>';
        }
        echo '<h2>' . h($displayTitle) . '</h2><p class="cms-media-card-state">'
            . h(match ($rightsStatus) {
                'approved' => 'Freigegeben',
                'restricted' => 'Eingeschränkt',
                'unverified' => 'Entwurf',
                default => 'Status unbekannt',
            })
            . ($isPurging ? ' · Löschung unvollständig'
                : ($isTrashed ? ' · Papierkorb' : ($asset['deleted'] ? ' · Gelöscht'
                    : ($isArchived ? ' · Archiviert' : '')))) . '</p>';
        if ($asset['files'] !== []) {
            echo '<p class="media-card-size">' . count($asset['files']) . ' Datei(en) · '
                . number_format($totalBytes / 1048576, 1, ',', '.') . ' MiB</p>';
        } else {
            echo '<p class="media-card-size">Keine Dateien</p>';
        }
        if ($contentDatabase !== null && $mediaRecord === null) {
            echo '<p role="alert">Der Datenbankeintrag fehlt. Den unabhängigen Medienstand prüfen'
                . ' und gegebenenfalls das Wiederherstellungswerkzeug verwenden.</p>';
        }
        if (is_string($rightsStatus)) {
            if ($review !== null && $review['rights_status'] !== $rightsStatus) {
                echo '<p role="alert">Der gespeicherte Prüfstand (' . h($review['rights_status'])
                    . ') stimmt nicht mit der Datenbank überein. Bitte Rechte erneut prüfen und speichern.</p>';
            } elseif ($review === null && splitMediaReviewWasRequested($site['site_id'], $asset['asset_key'])) {
                echo '<p role="alert">Die protokollierte Medienprüfung fehlt. '
                    . 'Bitte Rechte erneut prüfen und speichern.</p>';
            }
        }
        if ($metadataMismatch) {
            echo '<p role="alert">Die gespeicherten Medienmetadaten weichen von der Datenbank ab. '
                . 'Bitte den angezeigten Prüfstand prüfen und erneut speichern.</p>';
        }
        if ($usages !== []) {
            echo '<p class="cms-media-card-usage"><strong>Verwendung:</strong> ';
            foreach (array_slice($usages, 0, 2) as $usageIndex => $usage) {
                $usagePreviewUrl = 'preview.php?' . http_build_query([
                    'inhalt' => $usage['content_id'], 'fassung' => $usage['version_id'],
                ]);
                echo ($usageIndex > 0 ? ' · ' : '') . '<a href="' . h($usagePreviewUrl) . '">'
                    . h($usage['title']) . '</a>';
            }
            if (count($usages) > 2) {
                echo ' · +' . (count($usages) - 2) . ' weitere';
            }
            echo '</p>';
        } elseif ($contentDatabase === null) {
            echo '<p class="cms-media-card-usage">Verwendungsorte derzeit nicht ermittelbar</p>';
        } else {
            echo '<p class="cms-media-card-usage">Noch nicht verwendet</p>';
        }
        echo '<button type="button" class="cms-media-open-button" data-media-dialog-open hidden>'
            . 'Details öffnen</button>'
            . '<div class="cms-media-quick-actions">';
        if($canReview&&$metadata!==null&&($mediaRecord['status']??null)==='active'){
            echo '<a class="cms-media-small-button cms-media-action--primary" href="'
                .h('admin-media.php?'.http_build_query($catalogQuery+['selected'=>$asset['asset_key'],'tab'=>'edit'])
                    .'#medium-'.$asset['asset_key']).'">Metadaten bearbeiten</a>';
        }
        if ($canReview && in_array($rightsStatus, ['unverified', 'approved'], true)
            && ($rightsStatus !== 'unverified' || ($imageEdit === null && !$firstMetadata))) {
            $quickStatus = $rightsStatus === 'unverified' ? 'approved' : 'unverified';
            echo '<form method="post" action="' . h($actionUrl) . '">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="rights">'
                . '<input type="hidden" name="media_id" value="' . h($asset['asset_key']) . '">'
                . '<input type="hidden" name="expected_status" value="' . h($rightsStatus) . '">'
                . '<input type="hidden" name="rights_status" value="' . h($quickStatus) . '">'
                . '<button type="submit" class="cms-media-small-button cms-media-action--primary" data-confirm="'
                . ($quickStatus === 'approved'
                    ? 'Dieses Medium als freigegeben veröffentlichen?'
                    : 'Dieses Medium zurückziehen und als Entwurf markieren?') . '">'
                . ($quickStatus === 'approved' ? 'Freigeben' : 'Entwurf') . '</button></form>';
        }
        if ($canArchive) {
            echo '<form method="post" action="' . h($actionUrl) . '">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="media_id" value="' . h($asset['asset_key']) . '">'
                . '<input type="hidden" name="action" value="' . ($isArchived ? 'unarchive' : 'archive') . '">'
                . '<input type="hidden" name="confirm" value="1">'
                . '<button type="submit" class="cms-media-small-button cms-media-action--secondary" data-confirm="'
                . ($isArchived ? 'Medium aus dem Archiv holen?' : 'Medium ins Medienarchiv verschieben?') . '" title="'
                . ($isArchived ? 'Aus Medienarchiv holen' : 'Ins Medienarchiv verschieben') . '">'
                . ($isArchived ? 'Archiv lösen' : 'Archiv') . '</button></form>';
        }
        if ($canTrash) {
            $trashAction = $isTrashed ? 'restore' : 'trash';
            echo '<form method="post" action="' . h($actionUrl) . '">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="media_id" value="' . h($asset['asset_key']) . '">'
                . '<input type="hidden" name="action" value="' . $trashAction . '">'
                . '<input type="hidden" name="confirm" value="1">'
                . '<button type="submit" class="cms-media-small-button cms-media-action--danger" data-confirm="'
                . ($isTrashed ? 'Medium wiederherstellen?' : 'Medium wiederherstellbar in den Papierkorb verschieben?') . '"'
                . ' title="' . ($isTrashed ? 'Upload wiederherstellen'
                    : 'Upload wiederherstellbar in den Papierkorb verschieben') . '">'
                . ($isTrashed ? 'Wiederherstellen' : 'Löschen') . '</button></form>';
        }
        echo '</div><details data-media-details'.($editTab?' open':'').'><summary>Details und Bearbeitung</summary>'
            . '<div class="cms-media-detail-content">';
        echo '<div class="cms-media-dialog-layout"><aside class="cms-media-preview-column">';
        if ($previewIndex !== null) {
            $largePreviewUrl = 'admin-media.php?' . http_build_query([
                'asset' => $asset['asset_key'], 'file' => $previewIndex,
            ]);
            $thumbnailUrl = 'admin-media.php?' . http_build_query([
                'asset' => $asset['asset_key'], 'file' => $previewIndex, 'thumbnail' => '1',
            ]);
            echo '<section class="cms-media-large-preview"><h3>Vorschau</h3><img src="'
                . h($thumbnailUrl) . '" alt="' . h($metadataValues['alt_text'])
                . '" loading="lazy"><a href="' . h($largePreviewUrl)
                . '" target="_blank" rel="noopener">Bild separat öffnen</a></section>';
        } elseif (isset($asset['files'][0])) {
            $file = $asset['files'][0];
            $fileUrl = 'admin-media.php?' . http_build_query(['asset' => $asset['asset_key'], 'file' => 0]);
            if (!$asset['deleted'] && !$isTrashed && $file['byte_size'] > 0
                && $file['byte_size'] <= SPLIT_MEDIA_PREVIEW_LIMIT
                && $file['mime_type'] === 'audio/mpeg') {
                echo '<section class="cms-media-large-preview"><h3>Audiovorschau</h3><audio controls preload="none" src="'
                    . h($fileUrl) . '">Der Browser unterstützt keine Audiowiedergabe.</audio></section>';
            } elseif (!$asset['deleted'] && !$isTrashed && $file['byte_size'] > 0
                && $file['byte_size'] <= SPLIT_MEDIA_PREVIEW_LIMIT
                && $file['mime_type'] === 'video/mp4') {
                echo '<section class="cms-media-large-preview"><h3>Videovorschau</h3><video controls preload="metadata" src="'
                    . h($fileUrl) . '">Der Browser unterstützt keine Videowiedergabe.</video></section>';
            } else {
                $extension = strtoupper(pathinfo($file['path'], PATHINFO_EXTENSION));
                echo '<div class="cms-media-placeholder">'
                    . h($extension !== '' ? $extension : $file['mime_type']) . '</div>';
            }
        } else {
            echo '<div class="cms-media-placeholder">Keine Vorschau verfügbar</div>';
        }
        echo '</aside><div class="cms-media-main-column"><section class="cms-media-primary-metadata">'
            . '<h3>Wichtigste Metadaten</h3><dl>';
        foreach (['alt_text' => 'Alternativtext', 'creator' => 'Urheber',
            'license' => 'Lizenz / Nutzungsrecht','source_url'=>'Originalquelle','description'=>'Bildbeschreibung'] as $field => $label) {
            $value = $metadataValues[$field] ?? '';
            echo '<div><dt>' . h($label) . '</dt><dd>'
                . (is_string($value) && trim($value) !== '' ? nl2br(h($value)) : '<span>Keine Angabe</span>')
                . '</dd></div>';
        }
        echo '<div><dt>Status</dt><dd>' . h(match ($rightsStatus) {
            'approved' => 'Freigegeben',
            'restricted' => 'Eingeschränkt',
            'unverified' => 'Entwurf',
            default => 'Unbekannt',
        }) . '</dd></div></dl></section>'
            . '<div class="cms-media-tabs" data-media-tabs'.($editTab?' data-media-initial-tab="edit"':'').'><div class="cms-media-tab-list" role="tablist"'
            . ' aria-label="Medienbereiche">';
        foreach (['files' => 'Dateien', 'usage' => 'Verwendung', 'edit' => 'Bearbeiten', 'source' => 'Archivdaten'] as $tabKey => $tabLabel) {
            echo '<button type="button" role="tab" data-media-tab-button="' . h($tabKey) . '"'
                . ' id="' . h($tabPrefix . '-tab-' . $tabKey) . '"'
                . ' aria-controls="' . h($tabPrefix . '-panel-' . $tabKey) . '" hidden>'
                . h($tabLabel) . '</button>';
        }
        echo '</div><section class="cms-media-tab-panel" role="tabpanel" data-media-tab-panel="files"'
            . ' id="' . h($tabPrefix . '-panel-files') . '" aria-labelledby="'
            . h($tabPrefix . '-tab-files') . '"><h3>Dateien und technische Daten</h3>';
        if ($asset['files'] === []) {
            echo '<p>Für dieses Medium sind keine Dateien im Katalog hinterlegt.</p>';
        } else {
            echo '<ul class="cms-media-file-list">';
            foreach ($asset['files'] as $index => $file) {
                $extension = strtoupper(pathinfo($file['path'], PATHINFO_EXTENSION));
                $fileUrl = 'admin-media.php?' . http_build_query([
                    'asset' => $asset['asset_key'], 'file' => $index,
                ]);
                $downloadUrl = 'admin-media.php?' . http_build_query([
                    'asset' => $asset['asset_key'], 'file' => $index, 'download' => '1',
                ]);
                echo '<li><strong>' . h(basename($file['path'])) . '</strong><dl>'
                    . '<div><dt>Format</dt><dd>' . h($extension !== '' ? $extension : 'Unbekannt') . '</dd></div>'
                    . '<div><dt>MIME-Typ</dt><dd><code>' . h($file['mime_type']) . '</code></dd></div>'
                    . '<div><dt>Größe</dt><dd>' . number_format($file['byte_size'], 0, ',', '.') . ' Bytes</dd></div>'
                    . '<div><dt>SHA-256</dt><dd><code>' . h($file['sha256']) . '</code></dd></div></dl>';
                if (!$asset['deleted'] && !$isTrashed && $file['byte_size'] > 0
                    && $file['byte_size'] <= SPLIT_MEDIA_PREVIEW_LIMIT) {
                    if (in_array($file['mime_type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp',
                        'audio/mpeg', 'video/mp4'], true)) {
                        echo '<a href="' . h($fileUrl) . '" target="_blank" rel="noopener">Vorschau öffnen</a> · ';
                    }
                    echo '<a href="' . h($downloadUrl) . '">Original herunterladen</a>';
                    if (in_array($user['role_key'], ['admin','editor'], true) && ($mediaRecord['status'] ?? null) === 'active'
                        && in_array($file['mime_type'], ['image/jpeg','image/png','image/webp','image/gif'], true)) {
                        echo ' · <a href="' . h('admin-media.php?' . http_build_query(['asset'=>$asset['asset_key'], 'file'=>$index, 'metadata'=>'1']))
                            . '">Private Aufnahmedaten prüfen</a>';
                    }
                    if ($canReview && ($mediaRecord['status'] ?? null) === 'active'
                        && splitEditableImageMime($file['mime_type']) && $imageEdit === null) {
                        echo ' · <a href="' . h('admin-image-edit.php?' . http_build_query(['media_id'=>$asset['asset_key'], 'file'=>$index]))
                            . '">Bild bearbeiten</a>';
                    }

                } elseif (!$asset['deleted'] && !$isTrashed) {
                    echo '<span>Download wegen Dateigröße nicht verfügbar</span>';
                }
                echo '</li>';
            }
            echo '</ul>';
        }
        echo '</section><section class="cms-media-tab-panel" role="tabpanel" data-media-tab-panel="usage"'
            . ' id="' . h($tabPrefix . '-panel-usage') . '" aria-labelledby="'
            . h($tabPrefix . '-tab-usage') . '"><h3>Verwendung in Inhalten</h3>';
        if ($contentDatabase === null) {
            echo '<p>Die Inhaltsdatenbank ist nicht verfügbar; Verwendungsorte können nicht ermittelt werden.</p>';
        } elseif ($usages === []) {
            echo '<p>Dieses Medium ist aktuell keiner gespeicherten Inhaltsfassung zugeordnet.</p>';
        } else {
            echo '<ul>';
            foreach ($usages as $usage) {
                $previewUrl = 'preview.php?' . http_build_query([
                    'inhalt' => $usage['content_id'], 'fassung' => $usage['version_id'],
                ]);
                $editorUrl = 'admin.php?bearbeiten=' . rawurlencode($usage['content_id']);
                echo '<li><a href="' . h($previewUrl) . '">' . h($usage['title']) . '</a>'
                    . ' · Fassung ' . (int) $usage['version_no'] . ' · '
                    . h($usage['usage_role']) . ' · ' . h($usage['lifecycle'])
                    . ($usage['route'] === null ? '' : ' · Route: ' . h($usage['route']));
                if ($user['role_key'] !== 'reviewer') {
                    echo ' · <a href="' . h($editorUrl) . '">Im Editor öffnen</a>';
                }
                echo '</li>';
            }
            echo '</ul>';
        }
        echo '</section><section class="cms-media-tab-panel" role="tabpanel" data-media-tab-panel="edit"'
            . ' id="' . h($tabPrefix . '-panel-edit') . '" aria-labelledby="'
            . h($tabPrefix . '-tab-edit') . '"><h3>Bearbeitung</h3><div class="cms-media-detail-options">';
        if ($canReview && ($mediaRecord['status'] ?? null) === 'active' && $previewIndex !== null
            && splitEditableImageMime($asset['files'][$previewIndex]['mime_type']) && $imageEdit === null) {
            echo '<section><h4>Bilddatei bearbeiten</h4><p>Zuschnitt, Drehung, Helligkeit, Kontrast und Ausgabegröße. Das Original bleibt erhalten.</p><a class="cms-media-small-button" href="'
                . h('admin-image-edit.php?' . http_build_query(['media_id'=>$asset['asset_key'], 'file'=>$previewIndex]))
                . '">Bildbearbeitung öffnen</a></section>';
        }
        if ($user['role_key'] === 'admin' && $contentDatabase !== null && !$asset['deleted'] && !$isTrashed) {
            echo '<form method="post" action="' . h($actionUrl) . '"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '"><input type="hidden" name="action" value="organization">'
                . '<input type="hidden" name="media_id" value="' . h($asset['asset_key']) . '">'
                . '<input type="hidden" name="expected_revision" value="' . h($organization['revision']) . '">'
                . '<label>Virtueller Ordner <input name="folder" maxlength="64" value="' . h($organization['folder']) . '"></label>'
                . '<label>Schlagwörter (durch Komma getrennt, höchstens zehn) <input name="tags" maxlength="1000" value="'
                . h(implode(', ', $organization['tags'])) . '"></label>'
                . '<button type="submit">Medienorganisation speichern</button></form>';
        }
        if (is_string($rightsStatus)) {
            if ($user['role_key'] === 'admin' && !$asset['deleted'] && !$isTrashed) {
                if ($metadata !== null && ($mediaRecord['status']??null)==='active') {
                    echo '<form method="post" action="' . h($actionUrl) . '"><h4>Metadaten und Quellenangaben</h4>'
                        . '<p>Metadaten speichern ändert den Rechtestatus nicht. Nur eine ausdrücklich geprüfte Freigabe und veröffentlichte Verwendung machen ein Medium öffentlich.</p>'
                        . '<input type="hidden" name="csrf" value="' . h(csrfToken())
                        . '"><input type="hidden" name="action" value="metadata">'
                        . '<input type="hidden" name="media_id" value="' . h($asset['asset_key']) . '">'
                        . '<input type="hidden" name="expected_revision" value="'
                        . h(splitMediaMetadataRevision($mediaRecord)) . '">';
                    foreach (['title' => 'Titel', 'alt_text' => 'Alternativtext', 'creator' => 'Urheber',
                        'license' => 'Lizenz'] as $field => $label) {
                        echo '<label>' . h($label) . ' <input name="' . h($field)
                            . '" maxlength="500" value="' . h($metadata[$field]) . '"></label>';
                    }
                    if($rightsStatus==='approved'){
                        echo '<p>Die Originalquelle und Bildbeschreibung dieses bereits freigegebenen Mediums bleiben unverändert. '
                            . 'Änderungen sind nach einer ausdrücklich getrennten neuen Rechteprüfung im Entwurfsstatus möglich.</p>';
                    }else{
                        echo '<label>Originalquelle (genaue URL der Originalseite) <input name="source_url" type="url" maxlength="2000" '
                            . 'value="'.h($metadataValues['source_url']).'"></label>'
                            .'<p>Bei Fremdmaterial die genaue Originalseite und tatsächliche Lizenz angeben; keine Zugangsdaten, Such- oder Beispieladresse. Eigene Aufnahmen benötigen keine erfundene URL.</p>'
                            .'<label>Bildbeschreibung <textarea name="description" rows="4" maxlength="2000">'
                            .h($metadataValues['description']).'</textarea></label>';
                    }
                    echo '<button type="submit">Medienmetadaten speichern</button></form>';
                    echo '<section><h4>Gespeicherte Quellenangabe (Vorschau)</h4><p>Private Vorschau der eingegebenen Angaben. '
                        . 'Die öffentliche Ansicht setzt eine tatsächlich freigegebene Verwendung voraus.</p><dl>';
                    foreach(['title'=>'Titel','alt_text'=>'Alternativtext','creator'=>'Urheber','license'=>'Lizenz','source_url'=>'Originalquelle','description'=>'Bildbeschreibung'] as $field=>$label){
                        $value=$metadataValues[$field]??null;
                        echo '<div><dt>'.h($label).'</dt><dd>'.(is_string($value)&&$value!==''
                            ?($field==='source_url'&&splitMediaSourceUrlValid($value)
                                ?'<a href="'.h($value).'" rel="noopener noreferrer" target="_blank">'.h($value).'</a>'
                                :nl2br(h($value))):'<span>Keine Angabe</span>').'</dd></div>';
                    }
                    echo '</dl></section>';
                }
                echo '<h4>Rechte getrennt prüfen</h4>';
                echo '<form method="post" action="' . h($actionUrl) . '"><input type="hidden" name="csrf" value="'
                    . h(csrfToken()) . '"><input type="hidden" name="media_id" value="'
                    . h($asset['asset_key']) . '"><input type="hidden" name="expected_status" value="'
                    . h($rightsStatus) . '"><label for="rights-' . h($asset['asset_key'])
                    . '">Rechtestatus</label><select id="rights-' . h($asset['asset_key'])
                    . '" name="rights_status"><option value="unverified"'
                    . ($rightsStatus === 'unverified' ? ' selected' : '') . '>Ungeprüft</option>'
                    . '<option value="approved"' . ($rightsStatus === 'approved' ? ' selected' : '')
                    . '>Freigegeben</option><option value="restricted"'
                    . ($rightsStatus === 'restricted' ? ' selected' : '') . '>Eingeschränkt</option>'
                    . '</select>' . ($imageEdit === null ? '' : '<label><input type="checkbox" name="confirm_image_edit_rights" value="1"> Die Lizenz bzw. Freigabe erlaubt diese digitale Bearbeitung und ihre Veröffentlichung (nur bei Freigabe erforderlich).</label>')
                    . '<button type="submit">Rechtestatus speichern</button></form>';

            }
        }
        echo '</div></section><section class="cms-media-tab-panel cms-media-source-data" role="tabpanel"'
            . ' data-media-tab-panel="source" id="' . h($tabPrefix . '-panel-source') . '" aria-labelledby="'
            . h($tabPrefix . '-tab-source') . '"><h3>Archiv- und Quelldaten</h3><dl>';
        foreach (['title' => 'Titel', 'altText' => 'Alternativtext', 'creator' => 'Urheber',
            'license' => 'Lizenz / Nutzungsrecht','source_url'=>'Originalquelle','description'=>'Redaktionelle Bildbeschreibung'] as $field => $label) {
            $value = $field === 'altText' ? $metadataValues['alt_text'] : ($field === 'title'
                ? $metadataValues['title'] : ($metadataValues[$field] ?? ''));
            echo '<div><dt>' . h($label) . '</dt><dd>'
                . (is_string($value) && trim($value) !== '' ? nl2br(h($value)) : '<span>Keine Angabe</span>')
                . '</dd></div>';
        }
        if ($imageEdit !== null) {
            echo '<div><dt>Digitale Bearbeitung</dt><dd><a href="admin-media.php?selected=' . h($imageEdit['source_media_id'])
                . '">Originalmedium öffnen</a> · SHA-256 der Quelle <code>' . h($imageEdit['source_sha256'])
                . '</code><br>Bearbeitungswerte: <code>' . h(json_encode($imageEdit['operations'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
                . '</code><br>Freigabe setzt das unveränderte, freigegebene Original voraus.</dd></div>';
        }
        echo '</dl><h3>'
            . (($asset['origin'] ?? null) === 'upload' ? 'Ursprüngliche Upload-Angaben' : 'Historische Katalogangaben')
            . '</h3><dl>';
        foreach (['title' => 'Titel', 'originalName' => 'Dateiname', 'altText' => 'Alternativtext',
            'description' => 'Beschreibung', 'category' => 'Kategorie', 'creator' => 'Urheber',
            'license' => 'Lizenz', 'legacyArchiveFile' => 'Historischer Archivdateiname'] as $field => $label) {
            if (is_string($record[$field] ?? null) && $record[$field] !== '') {
                echo '<div><dt>' . h($label) . '</dt><dd>' . nl2br(h($record[$field])) . '</dd></div>';
            }
        }
        $archiveId = $record['legacyArchiveId'] ?? null;
        if ((is_int($archiveId) || is_string($archiveId)) && (string) $archiveId !== '') {
            echo '<div><dt>Historische Archivkennung</dt><dd>' . h((string) $archiveId) . '</dd></div>';
        }
        echo '</dl></section></div></div></div></div></details></article></li>';
    }
    echo '</ul><dialog class="cms-media-dialog" data-media-dialog aria-labelledby="cms-media-dialog-title">'
        . '<div class="cms-media-dialog-panel"><header><h2 id="cms-media-dialog-title" data-media-dialog-title></h2>'
        . '<button type="button" data-media-dialog-close aria-label="Dialog schließen">Schließen</button></header>'
        . '<div data-media-dialog-content></div></div></dialog><nav aria-label="Seiten">';
    if ($pageNumber > 1) {
        echo '<a href="?' . h(http_build_query($catalogQuery + ['page' => $pageNumber - 1])) . '">Zurück</a> ';
    }
    echo 'Seite ' . $pageNumber . ' von ' . $pages;
    if ($pageNumber < $pages) {
        echo ' <a href="?' . h(http_build_query($catalogQuery + ['page' => $pageNumber + 1])) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
