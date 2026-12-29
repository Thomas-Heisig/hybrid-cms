<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-media-captions.php';

try {
    splitSecurityHeaders();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $site = splitSiteInstance();
    $search = $_GET['q'] ?? '';
    $page = $_GET['page'] ?? '1';
    $mediaId = $_GET['id'] ?? null;
    $fileId = $_GET['file'] ?? null;
    if (!is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $page) !== 1 || (int) $page > 20001
        || (($mediaId === null) !== ($fileId === null))
        || ($mediaId !== null && (!is_string($mediaId) || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1))
        || ($fileId !== null && (!is_string($fileId) || preg_match('/\A[a-f0-9]{64}\z/D', $fileId) !== 1))) {
        http_response_code(400);
        exit('Die Adresse des Medienarchivs ist ungültig.');
    }
    if ($mediaId !== null && $fileId !== null) {
        $media = null;
        $sources = []; $captionNative = ''; $captionLinks = [];
        $offset = 0;
        do {
            $pages = splitPublishedPages(null, 100, $offset);
            $offset += count($pages);
            foreach ($pages as $source) {
                foreach (['public_media', 'public_attachments'] as $mediaKey) {
                    foreach ($source[$mediaKey] as $candidate) {
                        if ($candidate['media_id'] !== $mediaId || $candidate['file_id'] !== $fileId) {
                            continue;
                        }
                        $media ??= $candidate;
                        $sources[$source['slug']] = $source['title'];
                        if (in_array($candidate['mime_type'] ?? null, ['audio/mpeg','video/mp4'], true)
                            && !array_key_exists($source['slug'], $captionLinks)) {
                            [$native, $links] = splitCaptionPlayerMarkup($source['slug'], $candidate,
                                splitCaptionPublicTracks(splitContentDatabase(), $site['site_id'], $source));
                            if ($captionNative === '' && $native !== '') $captionNative = $native;
                            $captionLinks[$source['slug']] = $links;
                        }
                    }
                }
            }
        } while (count($pages) === 100);
        if ($media === null) {
            http_response_code(404);
            exit('Dieses Medium ist nicht verfügbar.');
        }
        $title = is_string($media['title']) && $media['title'] !== '' ? $media['title'] : 'Bild';
        $mediaUrl = 'media.php?id=' . rawurlencode($mediaId) . '&file=' . rawurlencode($fileId);
        splitHtmlStart($site, $title);
        $breadcrumb = '<nav class="public-breadcrumb" aria-label="Brotkrumennavigation"><ol>'
            . '<li><a href="index.php">Startseite</a></li>'
            . '<li><a href="bilderbibliothek.php">Bild- und Medienarchiv</a></li><li aria-current="page">'
            . h($title) . '</li></ol></nav>';
        echo '<article class="atlas-media-detail"><h1>' . h($title) . '</h1>';
        if (isset($media['mime_type'])) {
            $player = match ($media['mime_type']) {
                'audio/mpeg' => '<audio controls preload="none" src="' . h($mediaUrl) . '">' . $captionNative
                    . 'Audio kann in diesem Browser nicht wiedergegeben werden.</audio>',
                'video/mp4' => '<video controls preload="metadata" src="' . h($mediaUrl) . '">' . $captionNative
                    . 'Video kann in diesem Browser nicht wiedergegeben werden.</video>',
                default => '<p><a class="public-button" href="' . h($mediaUrl) . '">PDF öffnen</a></p>',
            };
            echo '<div class="atlas-media-player">' . $player . implode('', $captionLinks) . '</div>';
        } else {
            echo splitRenderPublicMedia($media, $mediaUrl);
        }
        $details = [
            'Urheber' => $media['creator'],
            'Lizenz' => $media['license'],
            'Alternativtext' => $media['alt_text'],
            'Dateityp' => $media['mime_type'] ?? 'Bild',
        ];
        $details = array_filter($details, static fn(mixed $value): bool => is_string($value) && $value !== '');
        if ($details !== []) {
            echo '<dl>';
            foreach ($details as $label => $value) {
                echo '<dt>' . h($label) . '</dt><dd>' . h($value) . '</dd>';
            }
            echo '</dl>';
        }
        // Original sources are optional in older media schemas; upload review snapshots retain their provenance.
        $review = splitMediaReview($site['site_id'], $mediaId);
        $imageEdit = $review === null ? null : splitImageEditProvenance($review['catalog_snapshot']);
        if ($imageEdit !== null) {
            echo '<p><strong>Digital bearbeitete Bildkopie.</strong> Das unveränderte Original wird im Medienarchiv erhalten.</p>';
            // Never disclose the ID or link of a source that is not independently public.
            if (splitPublicMediaRecord(splitContentDatabase(), $site['site_id'], $imageEdit['source_media_id'], $imageEdit['source_file_id']) !== null) {
                echo '<p><a href="' . h('bilderbibliothek.php?' . http_build_query(['id'=>$imageEdit['source_media_id'], 'file'=>$imageEdit['source_file_id']]))
                    . '">Originalbild und Quellennachweis ansehen</a></p>';
            }
        }
        $newProvenance=$review['editorial_provenance']??null;
        $sourceUrl=$newProvenance!==null?$newProvenance['source_url']:($review['catalog_snapshot']['legacy_record']['sourceUrl']??'');
        if ($newProvenance===null&&$sourceUrl === '') {
            $database = splitContentDatabase();
            if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $columns = $database->query('PRAGMA table_info(media_assets)')->fetchAll(PDO::FETCH_ASSOC);
                if (in_array('source_url', array_column($columns, 'name'), true)) {
                    $query = $database->prepare('SELECT source_url FROM media_assets WHERE site_id = ? AND media_id = ?');
                    $query->execute([$site['site_id'], $mediaId]);
                    $sourceUrl = $query->fetchColumn();
                }
            }
        }
        if (($newProvenance!==null&&splitMediaSourceUrlValid($sourceUrl))
            ||($newProvenance===null&&is_string($sourceUrl)&&filter_var($sourceUrl,FILTER_VALIDATE_URL)!==false
                &&in_array(parse_url($sourceUrl,PHP_URL_SCHEME),['http','https'],true))) {
            echo '<p><a href="' . h($sourceUrl) . '" rel="noopener noreferrer">Originalquelle und Lizenznachweis</a></p>';
        }
        if(is_string($newProvenance['description']??null)&&$newProvenance['description']!=='')
            echo '<section><h2>Bildbeschreibung</h2><p>'.nl2br(h($newProvenance['description'])).'</p></section>';
        $location = splitPublicPhotoLocation($review);
        if ($location !== null) {
            echo '<section><h2>Aufnahmeort</h2><p>' . h($location['address']) . '<br>'
                . h(number_format(abs((float) $location['latitude']), 5, ',', '') . '° '
                    . ($location['latitude'] < 0 ? 'S' : 'N') . ' / '
                    . number_format(abs((float) $location['longitude']), 5, ',', '') . '° '
                    . ($location['longitude'] < 0 ? 'W' : 'E'))
                . '</p><p>' . h($location['precision']) . '</p><p><a href="' . h($location['source'])
                . '" rel="noopener noreferrer">' . h('Kartenquelle: ' . $location['license']) . '</a></p></section>';
        }
        if (splitPublicPhotoDisplay($review) !== '') {
            echo '<p>Ansicht mit korrigierter Helligkeit und Kontrast; Originaldatei unverändert.</p>';
        }
        echo '<p><a class="public-button" href="' . h($mediaUrl) . '">Originaldatei öffnen</a></p>'
            . '<section><h2>Verwendung im Archiv</h2><ul>';
        foreach ($sources as $slug => $sourceTitle) {
            echo '<li><a href="index.php?seite=' . rawurlencode($slug) . '">' . h($sourceTitle) . '</a></li>';
        }
        echo '</ul></section></article>';
        splitHtmlEnd(breadcrumb: $breadcrumb);
        exit;
    }
    $search = trim($search);
    $skip = ((int) $page - 1) * 24;
    $seen = [];
    $items = [];
    $offset = 0;
    do {
        $pages = splitPublishedPages(null, 100, $offset);
        $offset += count($pages);
        foreach ($pages as $source) {
            foreach (['public_media', 'public_attachments'] as $mediaKey) {
                foreach ($source[$mediaKey] as $media) {
                    $mediaKeyId = $media['media_id'] . ':' . $media['file_id'];
                    if (isset($seen[$mediaKeyId])) {
                        continue;
                    }
                    $text = implode(' ', array_filter(
                        [$media['title'], $media['alt_text'], $media['creator'], $media['license'], $source['title']],
                        'is_string'
                    ));
                    if ($search !== '' && mb_stripos($text, $search, 0, 'UTF-8') === false) {
                        continue;
                    }
                    $seen[$mediaKeyId] = true;
                    if ($skip > 0) {
                        $skip--;
                        continue;
                    }
                    $items[] = ['media' => $media, 'title' => $source['title'], 'slug' => $source['slug']];
                    if (count($items) === 25) {
                        break 3;
                    }
                }
                }
            }
    } while (count($pages) === 100 && count($items) < 25);
    $hasMore = count($items) > 24;
    if ($hasMore) {
        array_pop($items);
    }
    splitHtmlStart($site, 'Bild- und Medienarchiv');
    echo '<h1>Bild- und Medienarchiv</h1><p>Freigegebene Bilder und Dateien aus aktuell veröffentlichten Inhalten.</p>'
        . '<form class="public-search" method="get" role="search"><label for="gallery-search">Medien suchen</label> '
        . '<input id="gallery-search" name="q" maxlength="128" value="' . h($search) . '"> '
        . '<button>Suchen</button></form>';
    if ($items === []) {
        echo '<p>Keine passenden freigegebenen Medien gefunden.</p>';
    } else {
        echo '<ul class="public-gallery">';
        foreach ($items as $item) {
            echo '<li><article>';
            if (isset($item['media']['mime_type'])) {
                $typeLabel = match ($item['media']['mime_type']) {
                    'audio/mpeg' => 'Audiodatei',
                    'video/mp4' => 'Video',
                    default => 'PDF-Dokument',
                };
                echo '<p class="media-credit">' . h($typeLabel) . '</p>';
            } else {
                echo splitRenderPublicMedia($item['media'], compactCredit: true);
            }
            echo '<p><a href="bilderbibliothek.php?' . h(http_build_query([
                    'id' => $item['media']['media_id'],
                    'file' => $item['media']['file_id'],
                ])) . '">Details anzeigen</a></p>'
                . '<p><a href="index.php?seite=' . rawurlencode($item['slug']) . '">'
                . h($item['title']) . '</a></p></article></li>';
        }
        echo '</ul>';
    }
    echo '<nav aria-label="Bildarchivseiten">';
    if ((int) $page > 1) {
        echo '<a href="?' . h(http_build_query(['q' => $search, 'page' => (int) $page - 1])) . '">Zurück</a> ';
    }
    echo 'Seite ' . (int) $page;
    if ($hasMore && (int) $page < 20001) {
        echo ' <a href="?' . h(http_build_query(['q' => $search, 'page' => (int) $page + 1])) . '">Weiter</a>';
    } elseif ($hasMore) {
        echo ' · Weitere Ergebnisse vorhanden; bitte die Suche verfeinern.';
    }
    echo '</nav>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
