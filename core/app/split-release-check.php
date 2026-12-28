<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'accessibility.php';

function splitReleaseTextReport(
    string $title,
    string $summary,
    string $bodyJson,
    string $format
): \HybridCms\Accessibility\Report {
    $html = '<h1>' . h($title) . '</h1>';
    if ($summary !== '') {
        $html .= '<p>' . h($summary) . '</p>';
    }
    $html .= splitRenderBody($bodyJson, $format);
    $report = \HybridCms\Accessibility\analyzeHtml($html, 4 * 1024 * 1024);
    if ($format !== 'structured') {
        return $report;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-format.php';
    $findings = $report->findings;
    $referenceBlockCount=0;
    foreach (splitDocumentBlocks(splitPlainBody($bodyJson, 200000), false) as $index => $block) {
        if (($block['kind']??'')==='functional-block' && in_array($block['name'],['cta','teaser','related','content-list','gallery'],true)) {
            if (++$referenceBlockCount>8) {
                $findings[] = new \HybridCms\Accessibility\Finding(
                    \HybridCms\Accessibility\Severity::error,'Textblock '.($index+1),
                    'Höchstens acht Abfrageblöcke je Seite.',
                    'Teaserkarten bündeln oder eine weitere Seite anlegen.'
                );
            }
            if(in_array($block['name'],['cta','teaser','related'],true)&&function_exists('splitPublishedPages')){
                $ids=$block['name']==='cta'?[$block['fields']['content_id']]:(isset($block['fields']['source_id'])?[$block['fields']['source_id']]:$block['fields']['ids']);
                if(count(splitPublishedPages(contentIds:$ids))!==count($ids)){
                    $findings[]=new \HybridCms\Accessibility\Finding(
                        \HybridCms\Accessibility\Severity::error,'Textblock '.($index+1),
                        'Ein verknüpfter Inhalt ist nicht gelistet oder veröffentlicht.',
                        'Wähle vorhandene veröffentlichte und gelistete Inhalte.'
                    );
                }
            }
        }
        if ($block['kind'] === 'invalid-functional-block') {
            $findings[] = new \HybridCms\Accessibility\Finding(
                \HybridCms\Accessibility\Severity::error,
                'Textblock ' . ($index + 1),
                'Der Funktionsblock ist ungültig oder wird noch nicht unterstützt.',
                'Verwende einen unterstützten Block mit den vorgesehenen Feldern.'
            );
        } elseif ($block['kind'] === 'invalid-image') {
            $findings[] = new \HybridCms\Accessibility\Finding(
                \HybridCms\Accessibility\Severity::error,
                'Textblock ' . ($index + 1),
                'Die Bildangabe ist ungültig.',
                'Verwende einen unterstützten Bildverweis allein in einer Zeile.'
            );
        }
    }
    return new \HybridCms\Accessibility\Report($findings, $report->images);
}

function splitAssertReleaseText(array $version): void
{
    $report = splitReleaseTextReport(
        $version['title'],
        $version['summary'] ?? '',
        $version['body_json'],
        $version['body_format']
    );
    if (($version['body_format']??null)==='structured' && str_contains(splitPlainBody($version['body_json'],200000),':::block')) {
        $galleryIds=[];
        foreach(splitDocumentBlocks(splitPlainBody($version['body_json'],200000),false) as $block)
            if(($block['kind']??'')==='functional-block'&&($block['name']??'')==='gallery')
                foreach($block['fields']['ids'] as $id)$galleryIds[$id]=true;
        if($galleryIds!==[]){
            if(!is_string($version['version_id']??null))throw new InvalidArgumentException('Galerie erfordert eine gespeicherte Fassung.');
            $available=array_column(splitPublishedMediaUsages(splitContentDatabase(),splitSiteConfig()['site_id'],$version['version_id']),null,'media_id');
            foreach(array_keys($galleryIds) as $id){
                if(!isset($available[$id]))throw new InvalidArgumentException('Galerie enthält ein nicht zugeordnetes oder nicht freigegebenes Bild.');
                if(trim((string)($available[$id]['alt_text']??''))===''&&trim((string)($available[$id]['title']??''))==='')
                    throw new InvalidArgumentException('Galeriebild benötigt einen Alternativtext oder Titel.');
            }
        }
    }
    $errors = array_values(array_filter(
        $report->findings,
        static fn(\HybridCms\Accessibility\Finding $finding): bool =>
            $finding->severity === \HybridCms\Accessibility\Severity::error
    ));
    if ($errors !== []) {
        throw new InvalidArgumentException(
            'Der Freigabecheck verhindert die Veröffentlichung: ' . $errors[0]->message
            . ' Bitte die gespeicherte Fassung im Editor prüfen.'
        );
    }
}

function splitRepairFlatHeadingDraft(string $contentId, int $expectedVersionNo, string $userId): int
{
    $database = splitContentDatabase();
    $query = $database->prepare(
        'SELECT v.title, v.slug, v.summary, v.body_json, v.body_format, v.version_no, v.lifecycle '
        . 'FROM content_versions v JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site AND v.content_id = :content AND i.deleted_at IS NULL '
        . 'ORDER BY v.version_no DESC LIMIT 1'
    );
    $query->execute(['site' => splitSiteConfig()['site_id'], 'content' => $contentId]);
    $version = $query->fetch();
    if (!is_array($version) || $version['lifecycle'] !== 'draft'
        || (int) $version['version_no'] !== $expectedVersionNo || $version['body_format'] !== 'structured') {
        throw new InvalidArgumentException('Der strukturierte Entwurf oder seine erwartete Fassung ist nicht verfügbar.');
    }
    if ($version['title'] !== trim($version['title']) || $version['slug'] !== strtolower(trim($version['slug']))
        || ($version['summary'] !== null && ($version['summary'] === '' || $version['summary'] !== trim($version['summary'])))) {
        throw new InvalidArgumentException('Die Grunddaten müssen redaktionell geprüft werden.');
    }
    $body = splitEditableBody($version['body_json']);
    $report = splitReleaseTextReport($version['title'], $version['summary'] ?? '', $version['body_json'], 'structured');
    $errors = array_values(array_filter($report->findings,
        static fn(\HybridCms\Accessibility\Finding $finding): bool =>
            $finding->severity === \HybridCms\Accessibility\Severity::error));
    if (count($errors) !== 1 || !str_contains($errors[0]->message, 'überspringt die vorherige Überschriftenebene H1')) {
        throw new InvalidArgumentException('Nur ein einzelner Überschriftensprung nach H1 kann automatisch korrigiert werden.');
    }
    $levels = [];
    foreach (documentBlocks($body, false) as $block) {
        if ($block['kind'] === 'functional-block') {
            throw new InvalidArgumentException('Funktionsblöcke müssen redaktionell geprüft werden.');
        }
        if ($block['kind'] === 'heading') {
            $levels[] = $block['level'];
        }
    }
    if ($levels === [] || count(array_unique($levels)) !== 1 || !in_array($levels[0], [3, 4], true)) {
        throw new InvalidArgumentException('Nur durchgehend gleichrangige Überschriften können automatisch korrigiert werden.');
    }
    $parts = preg_split('/(\r\n|\r|\n)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        throw new SplitRuntimeException('Der Entwurfstext konnte nicht eingelesen werden.');
    }
    $inFence = false;
    for ($index = 0; $index < count($parts); $index += 2) {
        $line = $parts[$index];
        if (str_starts_with(trim($line), '```')) {
            $inFence = !$inFence;
        } elseif (!$inFence && documentLineBlock($line, false)['kind'] === 'heading') {
            $parts[$index] = substr($line, $levels[0] - 2);
        }
    }
    $corrected = implode('', $parts);
    $version['body_json'] = json_encode($corrected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    splitAssertReleaseText($version);
    return splitUpdateDraft($contentId, $expectedVersionNo, $version['title'], $version['slug'],
        $version['summary'] ?? '', $corrected, $userId);
}
