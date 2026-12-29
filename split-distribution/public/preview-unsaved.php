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
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }
    checkCsrf();
    $contentId = $_POST['content_id'] ?? null;
    $version = $_POST['version_no'] ?? null;
    if (!is_string($contentId) || preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || !is_string($version) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $version) !== 1) {
        http_response_code(400);
        exit('Inhaltskennung oder Fassung ist ungültig.');
    }
    try {
        $title = splitText($_POST, 'title', 180);
        $summary = splitText($_POST, 'summary', 500);
        $body = splitText($_POST, 'body', 200000);
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        exit(h($error->getMessage()));
    }
    $query = splitContentDatabase()->prepare(
        'SELECT v.body_format,v.metadata_json FROM content_versions v JOIN content_items i '
        . 'ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site AND v.content_id = :content AND v.version_no = :version '
        . 'AND i.deleted_at IS NULL'
    );
    $query->execute(['site' => $site['site_id'], 'content' => $contentId, 'version' => (int) $version]);
    $baseVersion = $query->fetch(PDO::FETCH_ASSOC);
    $format = is_array($baseVersion) ? $baseVersion['body_format'] : null;
    if (!is_string($format)) {
        http_response_code(404);
        exit('Die Ausgangsfassung wurde nicht gefunden.');
    }
    if (array_key_exists('body_format', $_POST)) {
        $selectedFormat = $_POST['body_format'];
        if (!is_string($selectedFormat) || !in_array($selectedFormat, ['plain', 'structured'], true)) {
            http_response_code(400);
            exit('Das Textformat ist ungültig.');
        }
        $format = $selectedFormat;
    }
    require_once dirname(__DIR__) . '/core/app/split-compatibility-presentation.php';
    $compatibilityRecord=splitCompatibilityRecord($contentId);
    if($compatibilityRecord!==null && ($_POST['release_check'] ?? null) !== '1'){
        try {
            $html=splitCompatibilityRenderPage($site,$compatibilityRecord,['title'=>$title,'summary'=>$summary,'body_json'=>json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'metadata_json'=>$baseVersion['metadata_json']],'Geschützte Vorschau der aktuellen Eingaben. Nicht gespeichert.');
            header('X-CMS-Preview: unsaved-v1');echo $html;
        } catch (InvalidArgumentException|JsonException $error){http_response_code(400);echo h($error->getMessage());}
        exit;
    }
    if (($_POST['release_check'] ?? null) === '1') {
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'split-release-check.php';
        $report = splitReleaseTextReport(
            $title,
            $summary,
            json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $format
        );
        splitHtmlStart($site, 'Freigabecheck');
        echo '<h1>Freigabecheck für aktuelle Texteingaben</h1>'
            . '<p role="status">Die Prüfung speichert nichts. Sie prüft Titel, Kurztext und Text '
            . 'im ausgewählten Textformat. Medien, Zusatzfelder und die Website '
            . 'werden nicht geprüft. Die Prüfung ersetzt keine manuelle Barrierefreiheitsprüfung.</p>';
        if ($report->findings === []) {
            echo '<p>Für den geprüften Text wurden keine automatischen Hinweise gefunden.</p>';
        } else {
            echo '<ul>';
            foreach ($report->findings as $finding) {
                $severity = match ($finding->severity) {
                    \HybridCms\Accessibility\Severity::error => 'Fehler',
                    \HybridCms\Accessibility\Severity::warning => 'Warnung',
                    \HybridCms\Accessibility\Severity::info => 'Hinweis',
                };
                echo '<li><strong>' . h($severity . ' · ' . $finding->element) . '</strong>: '
                    . h($finding->message) . ' ' . h($finding->fixHint) . '</li>';
            }
            echo '</ul>';
        }
        echo '<p>Fehler im gespeicherten Text verhindern die Veröffentlichung; Warnungen nicht. '
            . 'Tastaturbedienung, Kontraste und Bildbeschreibungen müssen manuell geprüft werden.</p>';
        splitHtmlEnd();
        exit;
    }
    header('X-CMS-Preview: unsaved-v1');
    splitHtmlStart($site, 'Ungespeicherte Vorschau');
    echo '<p role="status">Ungespeicherte Vorschau: Titel, Kurztext und Text aus dem Editor. '
        . 'Strukturierte Felder, Themen und Medien sind nicht enthalten. Es wurde nichts gespeichert.</p>'
        . '<article><h1>' . h($title) . '</h1>';
    if ($summary !== '') {
        echo '<p class="lead">' . h($summary) . '</p>';
    }
    echo splitRenderBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $format)
        . '</article>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
