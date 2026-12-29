<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    splitSecurityHeaders(true);
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $contentId = $_GET['inhalt'] ?? null;
    $versionId = $_GET['fassung'] ?? null;
    if (!is_string($contentId) || !is_string($versionId)
        || preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $versionId) !== 1) {
        http_response_code(404);
        exit('Die Fassung wurde nicht gefunden.');
    }
    $query = splitContentDatabase()->prepare(
        'SELECT v.title, v.summary, v.body_json, v.body_format, v.role_key, v.version_no, v.lifecycle, v.metadata_json, v.language '
        . 'FROM content_versions v JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site AND v.content_id = :content AND v.version_id = :version AND i.deleted_at IS NULL'
    );
    $query->execute(['site' => $site['site_id'], 'content' => $contentId, 'version' => $versionId]);
    $version = $query->fetch();
    if (!is_array($version)) {
        http_response_code(404);
        exit('Die Fassung wurde nicht gefunden.');
    }
    require_once dirname(__DIR__) . '/core/app/split-compatibility-presentation.php';
    $compatibilityRecord=splitCompatibilityRecord($contentId);
    if($compatibilityRecord!==null){
        echo splitCompatibilityRenderPage($site,$compatibilityRecord,$version,'Geschützte Vorschau der gespeicherten Fassung. Nicht öffentlich.');
        exit;
    }
    $database = splitContentDatabase();
    $fields = splitPublicFields(splitPublicFieldQuery($database), $site['site_id'], $versionId, $version['role_key']);
    $evidence = splitPublicEvidence(splitPublicEvidenceQuery($database), $site['site_id'], $contentId, gmdate('Y-m-d\TH:i:s\Z'));
    $usages = splitContentMediaUsages($database, $site['site_id'], $versionId);
    $media = $user['role_key'] === 'reviewer'
        ? [] : splitPublishedMediaUsages($database, $site['site_id'], $versionId);
    $catalog = [];
    if ($media !== []) {
        foreach (splitAllMediaAssets(splitRuntimeRoot(), $site) as $asset) {
            $catalog[$asset['asset_key']] = $asset;
        }
    }
    splitHtmlStart($site, 'Vorschau: ' . $version['title']);
    echo '<p role="status">Geschützte Vorschau der gespeicherten Fassung ' . (int) $version['version_no']
        . ' (' . h($version['lifecycle']) . '). Nicht gespeicherte Änderungen sind nicht enthalten. '
        . 'Quellenbezüge gelten für den Inhalt und zeigen ihren aktuellen Prüfstand, nicht einen historischen Fassungsstand.</p>';
    if ($user['role_key'] === 'reviewer') {
        echo '<p><a href="admin-review.php">Zur Prüfübersicht</a></p>';
    } else {
        echo '<p><a href="admin.php?bearbeiten=' . rawurlencode($contentId) . '">Zur Bearbeitung</a> · '
            . '<a href="admin.php?versionen=' . rawurlencode($contentId) . '">Zum Fassungsverlauf</a></p>';
    }
    $ownLayout=splitContentLayoutPublic($version['metadata_json']);
    $child=splitChildArticleProjection($database,$site['site_id'],$contentId,$version['role_key'],$version['language'],$version['metadata_json'],$ownLayout,[]);
    $layout = splitThemeChildLayout(splitThemeSelection(), $version['role_key'], $child['layout']);
    if($child['parent']!==null)echo '<p>Kindartikel-Vorschau: Vererbung aus der aktuellen öffentlichen Fassung des Hauptartikels.</p>';
    echo '<article data-content-layout="' . h($layout['type'] ?? 'standard') . '"><h1>' . h($version['title']) . '</h1>';
    $layoutLead = splitContentLayoutLead($version['summary'], $layout);
    if ($layoutLead !== '') {
        echo '<p class="lead">' . h($layoutLead) . '</p>';
    }
    $previewMedia = [];
    $previewUrls = [];
    foreach ($media as $image) {
        $asset = $catalog[$image['media_id']] ?? null;
        $index = null;
        if (is_array($asset) && !$asset['deleted']) {
            foreach ($asset['files'] as $candidateIndex => $file) {
                if ($file['path'] === $image['storage_key']) {
                    $index = $candidateIndex;
                    break;
                }
            }
        }
        if ($index === null) {
            error_log('Preview media missing from independent catalog: ' . $image['media_id']);
            echo '<p role="alert">Ein freigegebenes Medium fehlt im unabhängigen Medienkatalog.</p>';
            continue;
        }
        $url = 'admin-media.php?asset=' . rawurlencode($image['media_id']) . '&file=' . $index;
        $previewUrls[$image['media_id']] = $url;
        $previewMedia[] = $image;
    }
    $inlineMedia = splitInlineLegacyMedia($database, $site['site_id'], $version['body_json'],
        $version['body_format'], $previewMedia, $previewUrls);
    $inlineIds = array_fill_keys(array_column($inlineMedia, 'media_id'), true);
    foreach ($previewMedia as $image) {
        if (!isset($inlineIds[$image['media_id']])) {
            echo splitRenderPublicMedia($image, $previewUrls[$image['media_id']]);
        }
    }
    if (count($usages) > count($media)) {
        echo $user['role_key'] === 'reviewer'
            ? '<p role="status">Verknüpfte Originalmedien sind für den lesenden Prüfzugang nicht verfügbar.</p>'
            : '<p role="status">Nicht alle verknüpften Medien sind für die öffentliche Ausgabe freigegeben oder verfügbar.</p>';
    }
    echo splitRenderPublicFields($fields) . splitRenderContentLayoutBody($version['body_json'], $version['body_format'], $layout, $inlineMedia)
        . splitRenderPublicEvidence($evidence) . '</article>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
