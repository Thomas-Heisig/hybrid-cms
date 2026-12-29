<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-atlas-test-' . bin2hex(random_bytes(8));
$config = $root . '/content-data/site-config';
$state = $root . '/private/state';
foreach ([$config, $state, $root . '/content-data/site-assets'] as $directory) {
    if (!mkdir($directory, 0700, true)) { throw new RuntimeException('Testverzeichnis fehlt.'); }
}
$previousRoot = getenv('CMS_INSTANCE_ROOT');
$previousPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
$server = null;
$db = null;
function atlasExpect(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}
function atlasJson(string $path, array $data): void
{
    file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}
function atlasRemove(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) { atlasRemove($entry->getPathname()); }
        rmdir($path);
    } else { unlink($path); }
}
function atlasRequest(string $url, int $status = 200): string
{
    $body = file_get_contents($url, false, stream_context_create(['http' => [
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]));
    atlasExpect(is_string($body) && str_contains(($http_response_header ?? [])[0] ?? '', ' ' . $status . ' '),
        'Unerwartete HTTP-Antwort: ' . $url . ' ' . (($http_response_header ?? [])[0] ?? 'keine'));
    return $body;
}

try {
    atlasJson($config . '/site.json', ['schema_version' => 1, 'site_id' => 'atlas-test',
        'site_key' => 'atlas-test', 'site_name' => 'Atlas-Test', 'language' => 'de', 'chronology_default_from' => 860,
        'public_base_url' => 'https://atlas.test/']);
    putenv('CMS_INSTANCE_ROOT=' . $root);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . bin2hex(random_bytes(24)));
    foreach ([['initialize-split-databases.php', $root], ['initialize-site.php'],
        ['bootstrap-admin.php', 'atlas-admin', 'Test']] as $arguments) {
        $command = array_shift($arguments);
        $proc = proc_open([PHP_BINARY, $project . '/core/bin/' . $command, ...$arguments],
            [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        atlasExpect(is_resource($proc), 'Initialisierung konnte nicht starten.');
        fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        atlasExpect(proc_close($proc) === 0, $output);
    }
    require_once $project . '/core/app/split-runtime.php';
    require_once $project . '/core/app/split-website-elements.php';
    require_once $project . '/core/app/split-atlas-chronology.php';
    require_once $project . '/core/app/split-atlas-editorial.php';
    require_once $project . '/core/app/split-person-directory.php';
    $personA = ['role_key'=>'person','content_id'=>'1','title'=>'Hinrich Ahlers','summary'=>'Stühe',
        'topic_ids'=>[], 'public_fields'=>[['field_key'=>'person_sort_name','value'=>'Ahlers, Hinrich']]];
    $personB = ['role_key'=>'person','content_id'=>'2','title'=>'Fritz Bultmann','summary'=>'Pastor',
        'topic_ids'=>[], 'public_fields'=>[['field_key'=>'person_sort_name','value'=>'Bultmann, Fritz']]];
    $hiddenPerson = array_replace($personA, ['content_id'=>'3','public_unlisted'=>true]);
    $notPerson = array_replace($personA, ['role_key'=>'post','content_id'=>'4']);
    $register = [$personB,$hiddenPerson,$notPerson,$personA];
    atlasExpect(array_column(splitPersonDirectoryEntries($register), 'content_id') === ['1','2']
        && array_column(splitPersonDirectoryEntries($register, '', true), 'content_id') === ['2','1']
        && array_column(splitPersonDirectoryEntries($register, 'Pastor'), 'content_id') === ['2'],
        'Personenregister: Namenssortierung, Suche oder Ausschluss nichtöffentlicher Einträge fehlerhaft.');
    // Regression: season dates must not be sorted before earlier exact dates of the same year.
    $actualDates = ['Sommer 2025', '2025-01-19', 'Herbst 2025', '2025-04-04', '2025-07-12', '', '2025-12-01', 'Frühjahr 2025', '2025-02'];
    $records = array_map(static fn(string $date): array => ['event_date' => $date, 'title' => 'Test ' . $date, 'content_id' => $date], $actualDates);
    usort($records, 'splitAtlasEventDateCompare');
    atlasExpect(array_column($records, 'event_date') === ['2025-01-19', '2025-02', 'Frühjahr 2025', '2025-04-04', 'Sommer 2025', '2025-07-12', 'Herbst 2025', '2025-12-01', ''],
        'Ereignisdaten innerhalb eines Jahres nicht chronologisch sortiert.');
    usort($records, static fn(array $a, array $b): int => splitAtlasEventDateCompare($a, $b, true));
    atlasExpect(array_column($records, 'event_date') === ['2025-12-01', 'Herbst 2025', '2025-07-12', 'Sommer 2025', '2025-04-04', 'Frühjahr 2025', '2025-02', '2025-01-19', ''],
        'Absteigende Ereignisdaten oder undatierte Einträge fehlerhaft.');
    require_once $project . '/core/app/split-format.php';
    $legacy = splitRenderStructuredBody("#### 1. Einleitung\n\nAbsatz\n\n#### 2. Quellenangaben\n\n##### Vertiefung");
    atlasExpect(str_contains($legacy, '<h2 id="abschnitt-1">1. Einleitung</h2>') && str_contains($legacy, '<h2 id="abschnitt-2">2. Quellenangaben</h2>')
        && str_contains($legacy, '<h3 id="abschnitt-3">Vertiefung</h3>') && !str_contains($legacy, '####'),
        'Alte Markdown-Überschriften müssen lesbar und navigierbar bleiben.');
    atlasExpect(str_contains(splitRenderStructuredBody("```txt\n#### Literal\n```"), '#### Literal'), 'Codeblöcke müssen unverändert bleiben.');
    $coverReference = splitRenderStructuredBody('![Archivbild](media:1)', ['1' => ['atlas_cover_shown' => true]]);
    atlasExpect(str_contains($coverReference, 'href="#atlas-title-image"') && !str_contains($coverReference, '<img'),
        'Das bereits gezeigte Titelbild darf nicht nochmals als Inline-Bild erscheinen.');
    $creditMedia = ['media_id' => 'test', 'file_id' => 'test', 'alt_text' => 'Foto',
        'title' => 'Foto & Familie', 'creator' => 'Urheber', 'license' => 'Quelle'];
    foreach ([splitRenderPublicMedia($creditMedia, hoverCredit: true), splitRenderPublicMedia($creditMedia, compactCredit: true), splitRenderPublicMedia($creditMedia)] as $shortCredit) {
        atlasExpect(str_contains($shortCredit, 'class="atlas-image-credit"') && str_contains($shortCredit, '© Urheber')
            && str_contains($shortCredit, 'bilderbibliothek.php?id=test&amp;file=test')
            && !str_contains($shortCredit, 'Foto &amp; Familie') && !str_contains($shortCredit, 'type="checkbox"'),
            'Kurze Urheberzeile und erreichbare Bildquelle fehlen.');
    }
    $generatedCredit = splitRenderPublicMedia(array_replace($creditMedia, ['creator'=>'Beispiel-Redaktion (KI-gestützte Illustration; Fotovorlage: unbekannt)']));
    atlasExpect(str_contains($generatedCredit, '© Beispiel') && str_contains($generatedCredit, 'role="img" aria-label="KI-gestützte Illustration"')
        && !str_contains($generatedCredit, 'Beispiel-Redaktion') && !str_contains($generatedCredit, 'Fotovorlage: unbekannt')
        && str_contains($generatedCredit, 'Bildquelle'), 'Kompakter und zugänglicher KI-/Urheberhinweis fehlt.');
    $coverDrawing = splitRenderPublicMedia($creditMedia, compactCredit: true, readingImage: true, coverIllustration: true);
    atlasExpect(str_contains($coverDrawing, 'atlas-cover-motif') && str_contains($coverDrawing, 'media.php?id=test&amp;file=test'),
        'A cover illustration must retain the original media URL and credit.');
    $originalImage = splitRenderPublicMedia($creditMedia, readingImage: true);
    atlasExpect(!str_contains($originalImage, 'atlas-cover-motif'), 'Original photographs in the text must not be illustrated.');
    $mediaId = str_repeat('a', 32);
    $mediaFixture = array_replace($creditMedia, ['media_id'=>$mediaId, 'file_id'=>str_repeat('b', 64),
        'inline_url'=>'media.php?id=' . $mediaId . '&file=' . str_repeat('b', 64),
        'atlas_reading_image'=>true, 'title'=>'Historisches Haus 1910']);
    $story = str_repeat('Eine belegte historische Aussage. ', 12);
    $captioned = splitRenderStructuredBody("## Geschichte\n\n" . $story
        . "\n\n![Historisches Haus](media:" . $mediaId . ")\nAbb. 1 – Haus 1910. Quelle: Historisches Archiv.\n\n## Gegenwart\n\nHeute.", [$mediaId=>$mediaFixture]);
    atlasExpect(str_contains($captioned, '<span class="atlas-image-description">Abb. 1 – Haus 1910.</span>')
        && str_contains($captioned, 'class="atlas-caption-context"') && str_contains($captioned, 'Quelle: Historisches Archiv.')
        && substr_count($captioned, 'Abb. 1 – Haus 1910.') === 1
        && strpos($captioned, '<figure') < strpos($captioned, '<p>' . $story)
        && strpos($captioned, 'Heute.') > strpos($captioned, '</figure>'),
        'Historische Caption, Quellenhinweis und Textfluss muessen zusammenbleiben.');
    $unapprovedCaption = splitRenderStructuredBody("![Bild](media:" . $mediaId . ")\nAbb. 1 – Ohne Freigabe.", []);
    atlasExpect(!str_contains($unapprovedCaption, '<img') && str_contains($unapprovedCaption, 'Abb. 1 – Ohne Freigabe.'),
        'Nicht freigegebene Bilder duerfen weder eingeblendet noch deren Texthinweise entfernt werden.');
    $unknownCredit = splitRenderPublicMedia(array_replace($creditMedia, ['creator' => 'Fotograf/in nicht angegeben; Bildquelle: Archiv']));
    atlasExpect(str_contains($unknownCredit, '© unbekannt') && !str_contains($unknownCredit, 'Archiv'),
        'Unbekannte Urheber dürfen keine langen Herkunftstexte im Bildrahmen erzeugen.');

    $cms = new PDO('sqlite:' . $state . '/cms.sqlite');
    $actor = (string) $cms->query("SELECT user_id FROM cms_users WHERE login_name='atlas-admin'")->fetchColumn();
    $cms = null;
    $db = new PDO('sqlite:' . $state . '/content.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $i = 0;
    $add = static function (string $title, string $role, string $date, bool $public = true) use ($db, $actor, &$i): string {
        $id = sprintf('%032x', ++$i);
        $stamp = '2024-01-01T10:00:00Z';
        $db->prepare('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)')
            ->execute(['atlas-test',$id,$stamp,$actor]);
        $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['atlas-test',$id,$id,1,$role,'default',$title,'item-' . $i,'de','plain','"Testinhalt"',
                json_encode(['chronology_event_date' => $date], JSON_THROW_ON_ERROR),
                $public ? 'published' : 'draft',1,$actor,$stamp]);
        if ($public) {
            $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')
                ->execute(['atlas-test',$id,$id,$stamp,'/item-' . $i]);
        }
        return $id;
    };
    $old = $add('Alte Spur','chronology','um 860');
    $century = $add('Jahrhundert','chronology','im 19. Jahrhundert');
    $add('Unbekannter Zeitpunkt','chronology','');
    $draft = $add('Nicht veröffentlichtes Geheimnis','chronology','1940',false);
    for ($year=1911; $year<=1940; $year++) {
        $eventId = $add('Ereignis ' . $year,'chronology',(string) $year);
        if ($year === 1911) { $newer = $eventId; }
    }
    $db->prepare('UPDATE content_versions SET metadata_json = ?, body_format = ?, body_json = ? WHERE version_id = ?')
        ->execute([json_encode(['chronology_event_date' => 'um 860', 'native_chronology' => [
            'kind' => 'event', 'verification' => 'verified', 'place' => 'Testdorf', 'source' => 'Öffentliche Quelle',
        ]], JSON_THROW_ON_ERROR), 'structured', json_encode("Text\n\n**Ort:** Testdorf\n\n**Quelle:** Öffentliche Quelle",
            JSON_THROW_ON_ERROR), $old]);
    $db->prepare('UPDATE content_versions SET metadata_json = ? WHERE version_id = ?')
        ->execute([json_encode(['chronology_event_date' => 'im 19. Jahrhundert', 'native_chronology' => [
            'kind' => 'legend', 'verification' => 'unverified', 'source' => 'Nicht mehr veröffentlichte Quelle',
        ]], JSON_THROW_ON_ERROR), $century]);
    $place = $add('Dorf','place','');
    $source = $add('Quelle','source','');
    $evidenceId = splitAddEvidenceLink($db, 'atlas-test', $place, $source, null, 'cites', 'S. 7');
    $db->prepare('UPDATE evidence_links SET review_status = ? WHERE site_id = ? AND evidence_id = ?')
        ->execute(['verified', 'atlas-test', $evidenceId]);
    splitAddEvidenceLink($db, 'atlas-test', $old, $source, null, 'mentions', 'Ungeprüfter Hinweis');
    $slugQuery = $db->prepare('SELECT slug FROM content_versions WHERE site_id = ? AND content_id = ?');
    $slugQuery->execute(['atlas-test', $place]);
    $placeSlug = $slugQuery->fetchColumn();
    $slugQuery->closeCursor();
    $slugQuery->execute(['atlas-test', $source]);
    $sourceSlug = $slugQuery->fetchColumn();
    $slugQuery->closeCursor();
    unset($slugQuery);
    $add('Sammlung','collection','');
    $add('Erinnerungen','post','');
    $buildingsTopic = $add('Gebäude und Einzelorte', 'topic', '');
    $db->prepare('UPDATE content_versions SET slug = ? WHERE version_id = ?')->execute(['orte', $buildingsTopic]);
    $familyTopic = $add('Familiengeschichten', 'topic', '');
    $db->prepare('UPDATE content_versions SET slug = ? WHERE version_id = ?')->execute(['familiengeschichten', $familyTopic]);
    $add('Privates Thema', 'topic', '', false);
    for ($number = 1; $number <= 25; $number++) { $add('Beispielthema ' . $number, 'topic', ''); }
    $building = $add('Wassermühle', 'post', '');
    $privateBuilding = $add('Verborgene Mühle', 'post', '', false);
    $buildingMetadata = json_encode(['editorial_topic_ids' => [$buildingsTopic]], JSON_THROW_ON_ERROR);
    $setMetadata = $db->prepare('UPDATE content_versions SET metadata_json = ? WHERE version_id = ?');
    $setMetadata->execute([$buildingMetadata, $building]);
    $setMetadata->execute([$buildingMetadata, $privateBuilding]);
    $relate = $db->prepare('INSERT INTO content_relations (site_id,relation_id,from_content_id,to_content_id,relation_type,sort_order,created_at) VALUES (?,?,?,?,?,?,?)');
    foreach ([$source,$place,$old,$privateBuilding] as $target) {
        $relate->execute(['atlas-test',bin2hex(random_bytes(16)),$building,$target,'relatedTo',0,'2024-01-01T10:00:00Z']);
    }
    unset($relate);

    for ($number = 1; $number <= 25; $number++) {
        $house = $add('Testhaus ' . $number, 'post', '');
        $setMetadata->execute([$buildingMetadata, $house]);
    }
    $setMetadata = null;
    $legendPost = $add('Probeüberlieferung', 'post', '');
    $legendSlug = 'item-' . $i;
    $db->prepare('UPDATE content_versions SET body_format = ?, body_json = ? WHERE version_id = ?')
        ->execute(['structured', json_encode("# Erste Erzählung\n\nText\n\n# Zweite Erzählung\n\nText", JSON_THROW_ON_ERROR), $legendPost]);
    foreach ([
        ['place', 'ortskategorie', 'text', 'Kategorie', true, false],
        ['place', 'latitude', 'number', 'Breitengrad', true, false],
        ['place', 'longitude', 'number', 'Längengrad', true, false],
        ['place', 'adresse', 'text', 'Adresse', true, false],
        ['place', 'ortsteil', 'text', 'Ortsteil', false, true],
        ['post', 'ortskategorie', 'text', 'Kategorie', true, false],
        ['post', 'inhaltsart', 'text', 'Einordnung', true, false],
        ['post', 'latitude', 'number', 'Breitengrad', false, true],
        ['post', 'longitude', 'number', 'Längengrad', true, false],
        ['chronology', 'chronology_kind', 'text', 'Art', true, false],
        ['chronology', 'chronology_verification', 'text', 'Prüfstatus', true, false],
        ['chronology', 'chronology_source', 'text', 'Quelle', false, true],
        ['topic', 'themenreise', 'boolean', 'Als Themenreise hervorheben', true, false],
    ] as [$role, $key, $type, $label, $public, $sensitive]) {
        splitUpsertContentFieldDefinition($db, 'atlas-test', $role, $key, $type, $label, $public, $sensitive, 'optional');
    }
    $field = $db->prepare('INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status) '
        . 'VALUES (?, ?, ?, ?, ?)');
    foreach ([
        [$place, 'ortskategorie', 'Höfe & Güter'], [$place, 'latitude', 53.0], [$place, 'longitude', 8.5],
        [$place, 'adresse', 'Am Testweg 5'], [$place, 'ortsteil', 'Vertraulicher Ort'], [$building, 'ortskategorie', 'Mühlen'],
        [$building, 'latitude', 53.1], [$building, 'longitude', 8.6],
        [$legendPost, 'inhaltsart', 'Sage, Legende oder literarische Nacherzählung'],
        [$newer, 'chronology_kind', 'event'], [$newer, 'chronology_verification', 'verified'],
        [$newer, 'chronology_source', 'Geheime Quelle'],
        [$buildingsTopic, 'themenreise', true], [$familyTopic, 'themenreise', false],
    ] as [$id, $key, $value]) {
        $field->execute(['atlas-test', $id, $key, json_encode($value, JSON_THROW_ON_ERROR), 'provided']);
    }
    $field = null;
    atlasExpect(json_decode(splitContentMetadata($db, 'atlas-test', $old, '{}', 'um 860', null), true)
        ['chronology_event_date'] === 'um 860', 'Ungefähres Originaldatum nicht editorfähig.');
    try {
        splitContentMetadata($db, 'atlas-test', $old, '{}', '2024-02-31', null);
        throw new RuntimeException('Ungültiger Tag akzeptiert.');
    } catch (InvalidArgumentException $expected) {}
    $add('Fruehe Testspur','chronology','3500–2800 v. Chr.');
    $add('Kirche vor Ersterwaehnung','chronology','um 850');
    unset($add);
    $db = null;
    atlasJson($config . '/theme-selection.json', ['schema_version'=>3,'site_id'=>'atlas-test','theme_id'=>'heimatatlas']);
    atlasJson($config . '/theme-settings.json', ['schema_version'=>1,'site_id'=>'atlas-test','themes'=>[
        'heimatatlas' => ['hero_image'=>'siteasset:test-hero.png','logo'=>'siteasset:test-hero.png','placeholder_1'=>'siteasset:test-hero.png']]]);
    file_put_contents($root . '/content-data/site-assets/test-hero.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0yQAAAAASUVORK5CYII=', true));
    $elements = splitWebsiteElementsDefaults();
    $elements['enabled'] = true;
    $elements['navigation'] = [
        ['label'=>'Orte','target'=>'route:places'],
        ['label'=>'Zeitreise','target'=>'route:chronology'],
        ['label'=>'Themen','target'=>'route:topics'],
        ['label'=>'Dorf','target'=>'content:' . $place,'parent'=>'route:places'],
        ['label'=>'Privates Ziel','target'=>'content:' . $draft,'parent'=>'route:places'],
        ['label'=>'Quellen','target'=>'route:sources'],
        ['label'=>'Quellenhinweise','target'=>'route:source-references','parent'=>'route:sources'],
        ['label'=>'Sammlungen','target'=>'route:collections'],
        ['label'=>'Suche','target'=>'route:search'],
        ['label'=>'Themenreisen','target'=>'route:journeys','parent'=>'route:topics'],
    ];
    atlasExpect(splitWebsiteElementsValidate($elements) === $elements, 'Navigation mit Untermenüs nicht roundtrip-fähig.');
    $siteNavigation = $elements;
    for ($i = count($siteNavigation['navigation']); $i < 27; $i++) {
        $siteNavigation['navigation'][] = ['label' => 'Test-Unterseite ' . $i,
            'target' => 'content:' . sprintf('%032x', $i + 1000), 'parent' => 'route:topics'];
    }
    $siteNavigation = splitWebsiteElementsValidate($siteNavigation);
    atlasExpect(count($siteNavigation['navigation']) >= 20
        && !in_array('Themenwerkstatt', array_column($siteNavigation['navigation'], 'label'), true),
        'Vollständige Navigation muss innerhalb der Menügrenze validieren und interne Werkzeuge auslassen.');
    foreach (['route:missing', 'route:topics', 'content:' . $draft, ['route:places']] as $bad) {
        $invalid = $elements;
        $invalid['navigation'][2]['parent'] = $bad;
        try {
            splitWebsiteElementsValidate($invalid);
            throw new RuntimeException('Ungültiges Elternziel akzeptiert.');
        } catch (InvalidArgumentException $expected) {}
    }
    atlasJson($config . '/website-elements.json', $elements);

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    atlasExpect(is_resource($socket), 'Kein Testport.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = proc_open([PHP_BINARY,'-d','error_log=' . $root . '/server.log','-S','127.0.0.1:' . $port,'-t',$project . '/public'],
        [0=>['pipe','r'],1=>['file',$root . '/server.log','a'],2=>['file',$root . '/server.log','a']],$pipes);
    atlasExpect(is_resource($server), 'Testserver fehlt.'); fclose($pipes[0]);
    $ready = false;
    for ($attempt=0; $attempt<50; $attempt++) {
        $probe = @fsockopen('127.0.0.1',$port);
        if (is_resource($probe)) { fclose($probe); $ready=true; break; }
        usleep(100000);
    }
    atlasExpect($ready, 'Testserver nicht bereit.');
    $base = 'http://127.0.0.1:' . $port . '/';
    // Publication date remains unchanged; the visible revision timestamp drives the three recent slots.
    $editDb = new PDO('sqlite:' . $state . '/content.sqlite');
    $editDb->prepare('UPDATE content_versions SET created_at=? WHERE version_id=?')
        ->execute(['2024-12-01T10:00:00Z', $building]);
    $editDb = null;
    $home = atlasRequest($base . 'index.php');
    atlasExpect(preg_match('~<ul class="atlas-grid atlas-discover-grid">(.*?)</ul>~s', $home, $discover) === 1
        && substr_count($discover[1], '<li><article') === 4
        && substr_count($discover[1], 'class="atlas-preview-image-link"') === 4 && substr_count($discover[1], 'class="atlas-timeline"') === 1 && str_contains($discover[1], 'class="atlas-timeline-illustration"'),
        'Vier direkt anklickbare Spurensuche-Einstiege erwartet.');
    atlasExpect(preg_match('~<ul class="atlas-grid atlas-recent-grid">(.*?)</ul>~s', $home, $recent) === 1
        && substr_count($recent[1], '<li><article') === 3
        && str_contains($recent[1], 'Bearbeitet am 01.12.2024')
        && strpos($recent[1], 'Wassermühle') < strpos($recent[1], '</article>')
        && substr_count($recent[1], 'class="atlas-preview-image-link"') === 3,
        'Drei zuletzt bearbeitete veröffentlichte Beiträge mit anklickbaren Bildern erwartet.');
    atlasExpect(str_contains($home,'Geschichte. Sagen. Heimat.') && str_contains($home,'class="atlas-home"')
        && str_contains($home,'class="website-nav-group"') && str_contains($home,'class="atlas-mobile-menu"')
        && str_contains($home,'class="atlas-header-search"') && str_contains($home,'class="atlas-search-disclosure"') && str_contains($home,'aria-label="Suche öffnen"')
        && str_contains($home,'workshop.php?ansicht=reisen') && str_contains($home,'theme-asset.php?name=test-hero.png')
        && str_contains($home,'index.php?ansicht=quellen&amp;darstellung=nachweise')
        && str_contains($home,'Illustration · Gestaltungsvorlage') && str_contains($home,'ansicht=chronik&amp;jahr=860')
        && str_contains($home,'Erinnerungen') && !str_contains($home,'Privates Ziel')
        && !str_contains($home,'Nicht veröffentlichtes Geheimnis'), 'Startseite, Menü oder Sichtbarkeitsgrenze fehlerhaft.');
    atlasJson($config . '/theme-settings.json', ['schema_version'=>1,'site_id'=>'atlas-test','themes'=>[
        'heimatatlas' => ['hero_image'=>'siteasset:test-hero.png','logo'=>'siteasset:test-hero.png','placeholder_1'=>'siteasset:test-hero.png',
            'timeline_anchors'=>'item-1,item-2,item-3','discover_slot_1'=>'sources','image_tone'=>'original']]]);
    $anchored = atlasRequest($base . 'index.php');
    atlasExpect(preg_match('~<ul class="atlas-grid atlas-discover-grid">(.*?)</ul>~s', $anchored, $customDiscover) === 1
        && str_contains(substr($customDiscover[1], 0, (int) strpos($customDiscover[1], '</article>')), 'ansicht=quellen')
        && str_contains(atlasRequest($base . 'theme.php'), '--atlas-image-tone: none')
        && str_contains(atlasRequest($base . 'theme.php'), 'assets/atlas-cover-drawing.svg?v=2#drawing'),
        'Konfigurierbare Einstiege und deaktivierbarer Bildfilter erwartet.');
    atlasExpect(preg_match('~<div class="atlas-timeline"[^>]*>(.*?)</div>~s', $anchored, $timeline) === 1
        && preg_match('~seite=item-1(?:&amp;|")~', $timeline[1]) === 1
        && preg_match('~seite=item-2(?:&amp;|")~', $timeline[1]) === 0
        && preg_match('~seite=item-3(?:&amp;|")~', $timeline[1]) === 0,
        'Konfigurierte Zeitpunkte müssen veröffentlicht und historisch datiert sein.');
    $chrono = atlasRequest($base . 'index.php?ansicht=chronik');
    atlasExpect(str_contains($chrono, 'name="vorgeschichte"') && !str_contains($chrono, 'Fruehe Testspur')
        && !str_contains($chrono, 'Kirche vor Ersterwaehnung'), 'Vorgeschichte ist standardmäßig ausgeblendet.');
    $early = atlasRequest($base . 'index.php?ansicht=chronik&sort=chronology&vorgeschichte=1');
    atlasExpect(str_contains($early, '34 Einträge') && str_contains($early, 'Fruehe Testspur')
        && str_contains($early, 'Kirche vor Ersterwaehnung') && str_contains($early, 'vorgeschichte=1'),
        'Vorgeschichte muss optional und chronologisch sichtbar sein.');
    $earlyFilter = atlasRequest($base . 'index.php?ansicht=chronik&vorgeschichte=1&jahr=-3000');
    atlasExpect(str_contains($earlyFilter, '1 Eintrag in der Auswahl') && str_contains($earlyFilter, 'Fruehe Testspur'),
        'Jahresfilter vor Christus muss historische Zeiträume berücksichtigen.');
    atlasRequest($base . 'index.php?ansicht=chronik&vorgeschichte[]=1',400);
    atlasRequest($base . 'index.php?ansicht=chronik&jahr=0',400);
    atlasExpect(preg_match('~<ol class="atlas-chronicle-results">\s*<li>.*?<h2><a[^>]*>Ereignis 1940</a></h2>~s', $chrono) === 1
        && str_contains($chrono, 'value="chronology_desc" selected'), 'Zeitreise muss standardmäßig mit dem jüngsten Ereignis beginnen.');
    $ascending = atlasRequest($base . 'index.php?ansicht=chronik&sort=chronology');
    atlasExpect(preg_match('~<ol class="atlas-chronicle-results">\s*<li>.*?<h2><a[^>]*>Alte Spur</a></h2>~s', $ascending) === 1,
        'Manuelle aufsteigende Chronologie bleibt verfügbar.');
    atlasExpect(preg_match('~<header class="atlas-chronicle-hero">(.+?)</header><div class="atlas-chronicle-overview">(.+?)</div><form~s', $chrono, $chronicleLayout) === 1
        && str_contains($chronicleLayout[1], '<h1>Chronologie und Quellen</h1>')
        && !str_contains($chronicleLayout[1], 'atlas-lane-switch')
        && !str_contains($chronicleLayout[1], 'atlas-chronicle-stats')
        && str_contains($chronicleLayout[2], 'atlas-lane-switch')
        && str_contains($chronicleLayout[2], 'atlas-chronicle-stats'),
        'Chroniktitel und Illustration müssen strukturell von Navigation, Statistik und Filtern getrennt bleiben.');

    atlasExpect(str_contains($chrono,'<h1>Chronologie und Quellen</h1>') && str_contains($chrono,'32 Einträge')
        && str_contains($chrono,'31 mit Datierung') && str_contains($chrono,'1 ohne Datierung')
        && str_contains($chrono,'atlas-chronicle-milestones') && str_contains($chrono,'Quellengeprüft')
        && str_contains($ascending,'Testdorf') && str_contains($ascending,'Öffentliche Quelle')
        && !str_contains($chrono,'Nicht mehr veröffentlichte Quelle')
        && str_contains($chrono,'Alte Spur') && !str_contains($chrono,'>Jahrhundert</a>')
        && str_contains($chrono,'Seite 1 von 2') && !str_contains($chrono,'Nicht veröffentlichtes Geheimnis')
        && !str_contains($chrono,'Unbekannter Zeitpunkt'), 'Zeitreise nicht chronologisch oder paginiert.');
    $filtered = atlasRequest($base . 'index.php?ansicht=chronik&jahr=1850');
    atlasExpect(str_contains($filtered,'0 Einträge in der Auswahl') && !str_contains($filtered,'>Jahrhundert</a>')
        && !str_contains($filtered,'>Alte Spur</a></h2>'), 'Jahresfilter berücksichtigt Jahrhundert nicht korrekt.');
    $second = atlasRequest($base . 'index.php?ansicht=chronik&sort=chronology_desc&page=2');
    atlasExpect(str_contains($second,'Unbekannter Zeitpunkt') && str_contains($second,'Seite 2 von 2'), 'Unbekannte Datierung nicht zuletzt.');
    $legendYear = atlasRequest($base . 'index.php?ansicht=chronik&jahr=1850&art=legend');
    atlasExpect(str_contains($legendYear,'1 Eintrag in der Auswahl') && str_contains($legendYear,'Jahrhundert'), 'Überlieferungsjahr bleibt auffindbar.');
    $range = atlasRequest($base . 'index.php?ansicht=chronik&von=1800&bis=1899&art=legend');
    atlasExpect(str_contains($range, '1 Eintrag in der Auswahl') && str_contains($range, 'Jahrhundert')
        && !str_contains($range, 'Nicht mehr veröffentlichte Quelle'), 'Zeitraum oder Artfilter fehlerhaft.');
    $confirmed = atlasRequest($base . 'index.php?ansicht=chronik&von=1800&bis=1899&bestaetigt=1');
    atlasExpect(str_contains($confirmed, '0 Einträge in der Auswahl'), 'Nicht bestätigte Einträge wurden nicht ausgeblendet.');
    $edited = atlasRequest($base . 'index.php?ansicht=chronik&q=1911&art=event&bestaetigt=1');
    atlasExpect(str_contains($edited, '1 Eintrag in der Auswahl') && str_contains($edited, 'Quellengeprüft')
        && !str_contains($edited, 'Geheime Quelle'), 'Öffentliche CMS-Felder oder vertrauliche Quellen fehlerhaft.');
    $privateChronologySearch = atlasRequest($base . 'index.php?ansicht=chronik&q=Geheime%20Quelle');
    atlasExpect(str_contains($privateChronologySearch, '0 Einträge in der Auswahl'),
        'Vertrauliche Chronologiequellen dürfen nicht durchsuchbar sein.');
    $rangeSecond = atlasRequest($base . 'index.php?ansicht=chronik&von=1900&bis=1940&page=2');
    atlasExpect(str_contains($rangeSecond, 'Seite 2 von 2') && str_contains($rangeSecond, 'von=1900')
        && !str_contains($rangeSecond, 'Unbekannter Zeitpunkt'), 'Zeitraumfilter oder Seitenwechsel fehlerhaft.');
    atlasRequest($base . 'index.php?ansicht=chronik&von=1900&bis=1800',400);
    atlasRequest($base . 'index.php?ansicht=chronik&art=unbekannt',400);
    atlasRequest($base . 'index.php?ansicht=chronik&bestaetigt%5B%5D=1',400);
    atlasRequest($base . 'index.php?ansicht=chronik&jahr[]=1850',400);
    atlasRequest($base . 'index.php?ansicht=chronik&page=0',400);
    atlasRequest($base . 'index.php?ansicht=orte&jahr=1900',400);
    $places = atlasRequest($base . 'index.php?ansicht=orte');
    atlasExpect(str_contains($places, '27 Orte und Bauwerke') && str_contains($places, 'Seite 1 von 2')
        && str_contains($places, '1 von 27 Einträgen mit veröffentlichten Koordinaten')
        && !str_contains($places, 'Verborgene Mühle') && !str_contains($places, 'Vertraulicher Ort')
        && !str_contains($places, '>Erinnerungen</a>'), 'Ortsübersicht oder Freigabegrenze fehlerhaft.');
    $addressSearch = atlasRequest($base . 'index.php?ansicht=orte&q=Testweg');
    atlasExpect(str_contains($addressSearch, '1 Ort oder Bauwerk') && str_contains($addressSearch, 'Am Testweg 5'),
        'Öffentliche Adresse wird nicht durchsucht.');
    $privateSearch = atlasRequest($base . 'index.php?ansicht=orte&q=Vertraulicher');
    atlasExpect(str_contains($privateSearch, '0 Orte und Bauwerke') && !str_contains($privateSearch, 'Vertraulicher Ort'),
        'Vertrauliche Ortsfelder dürfen nicht durchsuchbar sein.');
    $filteredPlaces = atlasRequest($base . 'index.php?' . http_build_query([
        'ansicht' => 'orte', 'kategorie' => ['Mühlen'], 'q' => 'Mühle', 'sort' => 'title',
    ]));
    atlasExpect(str_contains($filteredPlaces, '1 Ort oder Bauwerk') && str_contains($filteredPlaces, 'Wassermühle')
        && !str_contains($filteredPlaces, '>Dorf</a></h3>') && str_contains($filteredPlaces, 'Noch keine Kartenpunkte verfügbar'),
        'Kategoriesuche oder Schutz nicht freigegebener Koordinaten fehlerhaft.');
    $placesList = atlasRequest($base . 'index.php?' . http_build_query([
        'ansicht' => 'orte', 'kategorie' => ['Mühlen'], 'q' => 'Mühle', 'darstellung' => 'liste',
    ]));
    atlasExpect(str_contains($placesList, 'aria-current="page">Liste</a>')
        && !str_contains($placesList, 'atlas-places-preview')
        && str_contains($placesList, 'id="orte-ergebnisse"') && substr_count($placesList, 'Wassermühle') === 1
        && !str_contains($placesList, 'Noch keine Kartenpunkte verfügbar'),
        'Listenansicht mit erhaltenem Filter funktioniert nicht.');
    $secondPlaces = atlasRequest($base . 'index.php?' . http_build_query([
        'ansicht' => 'orte', 'kategorie' => ['Gebäude und Einzelorte'], 'page' => 2,
    ]));
    atlasExpect(str_contains($secondPlaces, '25 Orte und Bauwerke') && str_contains($secondPlaces, 'Seite 2 von 2')
        && str_contains($secondPlaces, 'kategorie%5B0%5D=Geb%C3%A4ude%20und%20Einzelorte'),
        'Kategoriefilter wurde beim Seitenwechsel nicht erhalten.');
    atlasRequest($base . 'index.php?ansicht=orte&kategorie=unbekannt', 400);
    atlasRequest($base . 'index.php?ansicht=orte&kategorie%5B%5D=unbekannt', 400);
    atlasRequest($base . 'index.php?ansicht=orte&darstellung%5B%5D=karte', 400);
    $topics = atlasRequest($base . 'index.php?ansicht=themen');
    atlasExpect(str_contains($topics, '27 Themen') && str_contains($topics, 'atlas-topics-grid')
        && str_contains($topics, 'Seite 1 von 2') && !str_contains($topics, 'Privates Thema'),
        'Themenübersicht oder Veröffentlichungsgrenze fehlerhaft.');
    $buildingTopic = atlasRequest($base . 'index.php?ansicht=themen&q=Geb%C3%A4ude');
    atlasExpect(str_contains($buildingTopic, '1 Thema') && str_contains($buildingTopic, '26 Inhalte')
        && str_contains($buildingTopic, 'atlas-topics-feature') && str_contains($buildingTopic, 'Gebäude und Einzelorte')
        && str_contains($buildingTopic, 'Thema – keine konkrete Veranstaltung')
        && !str_contains($buildingTopic, 'Privates Thema'),
        'Themenreise oder Anzahl veröffentlichter Inhalte fehlerhaft.');
    $topicEdit = new PDO('sqlite:' . $state . '/content.sqlite');
    $topicEdit->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $topicEdit->prepare('UPDATE content_field_values SET value_json = ? WHERE site_id = ? AND version_id = ? AND field_key = ?')
        ->execute(['false', 'atlas-test', $buildingsTopic, 'themenreise']);
    $topicEdit = null;
    $family = atlasRequest($base . 'index.php?ansicht=themen&q=Familiengeschichten');
    atlasExpect(str_contains($family, 'atlas-topics-card') && !str_contains($family, 'atlas-topics-feature'),
        'Eine deaktivierte Themenreise darf nicht hervorgehoben werden.');
    $topicSearchPage = atlasRequest($base . 'index.php?ansicht=themen&q=Beispielthema&sort=title&page=2');
    atlasExpect(str_contains($topicSearchPage, '25 Themen') && str_contains($topicSearchPage, 'Seite 2 von 2')
        && str_contains($topicSearchPage, 'q=Beispielthema'), 'Themensuche oder Seitenwechsel fehlerhaft.');
    $noTopics = atlasRequest($base . 'index.php?ansicht=themen&q=Privates');
    atlasExpect(str_contains($noTopics, '0 Themen') && !str_contains($noTopics, 'Privates Thema'),
        'Nicht veröffentlichte Themen dürfen nicht erscheinen.');
    $stories = atlasRequest($base . 'index.php?' . http_build_query([
        'ansicht' => 'beitraege', 'thema' => $buildingsTopic, 'q' => 'Testhaus', 'sort' => 'title', 'sprache' => 'de',
    ]));
    atlasExpect(str_contains($stories, '<h1>Beiträge</h1>')
        && str_contains($stories, '25 veröffentlichte Beiträge') && str_contains($stories, 'atlas-stories-feature')
        && substr_count($stories, '<article') === 7 && str_contains($stories, 'Veröffentlicht: 01.01.2024')
        && str_contains($stories, 'aria-current="true"') && str_contains($stories, 'q=Testhaus')
        && str_contains($stories, 'thema=' . $buildingsTopic) && str_contains($stories, 'sprache=de')
        && !str_contains($stories, 'Verborgene Mühle'),
        'Geschichtenübersicht, Themenfilter, Datum oder Veröffentlichungsgrenze fehlerhaft.');
    $storiesPage = atlasRequest($base . 'index.php?' . http_build_query([
        'ansicht' => 'beitraege', 'thema' => $buildingsTopic, 'q' => 'Testhaus', 'sort' => 'title', 'page' => 2,
    ]));
    atlasExpect(str_contains($storiesPage, 'Seite 2 von 4') && substr_count($storiesPage, '<article') === 7
        && str_contains($storiesPage, 'Testhaus 16') && !str_contains($storiesPage, 'Testhaus 1</a>'),
        'Geschichten-Seitenwechsel oder Sortierung fehlerhaft.');
    $loreListing = atlasRequest($base . 'index.php?ansicht=sagen&q=Probe');
    $historicListing = atlasRequest($base . 'index.php?ansicht=beitraege&q=Probe');
    atlasExpect(str_contains($loreListing, 'Probeüberlieferung') && str_contains($loreListing, 'kein historischer Tatsachenbeleg')
        && !str_contains($historicListing, 'Probeüberlieferung'), 'Sagen und Geschichten werden vermischt.');
    $loreDetail = atlasRequest($base . 'index.php?seite=' . $legendSlug);
    atlasExpect(str_contains($loreDetail, 'class="atlas-reading-grid"') && str_contains($loreDetail, 'class="atlas-reading-toc"')
        && str_contains($loreDetail, 'href="#abschnitt-2"') && str_contains($loreDetail, 'id="abschnitt-2"')
        && str_contains($loreDetail, 'class="atlas-reading-context"') && str_contains($loreDetail, 'kein Beleg dafür'),
        'Einheitliches Detailtemplate, Abschnittslinks und Quellenlage fehlen.');
    atlasExpect(str_contains($home, 'href="#spurensuche"') && str_contains($home, 'id="spurensuche"'),
        'Die Hauptaktion soll zur Übersicht der Einstiege führen.');
    atlasExpect(str_contains($stories, 'atlas-overview-breadcrumb') && str_contains($stories, 'class="atlas-card-placeholder"')
        && !str_contains($stories, 'class="atlas-stories-read"') && str_contains($stories, 'ansicht=sagen&amp;sprache=de'),
        'Leserführung, eindeutige Kartenziele und passende Platzhalter fehlen.');
    $buildingSlug = 'item-' . hexdec($building);
    $buildingDetail = atlasRequest($base . 'index.php?seite=' . $buildingSlug . '&sprache=de');
    atlasExpect(str_contains($buildingDetail, 'Verknüpfte Quellen') && str_contains($buildingDetail, 'Orte in diesem Inhalt')
        && str_contains($buildingDetail, 'Verknüpfte Zeitreise') && str_contains($buildingDetail, 'ansicht=beitraege&amp;sprache=de')
        && substr_count($buildingDetail, 'href="index.php?seite=' . $sourceSlug . '&amp;sprache=de"') === 1
        && !str_contains($buildingDetail, 'Verborgene Mühle'),
        'Echte CMS-Beziehungen müssen ohne Dubletten und Entwürfe erscheinen.');
    $topicDetail = atlasRequest($base . 'index.php?seite=orte&sprache=de');
    atlasExpect(str_contains($topicDetail, 'atlas-topic-lanes') && str_contains($topicDetail, 'Alle Inhalte dieses Themas')
        && str_contains($topicDetail, 'ansicht=beitraege&amp;thema=' . $buildingsTopic . '&amp;sprache=de')
        && !str_contains($topicDetail, 'Verborgene Mühle'),
        'Themenseiten sollen gegliederte, vollständige Weiterwege anbieten.');
    $noStories = atlasRequest($base . 'index.php?ansicht=beitraege&q=Verborgene');
    atlasExpect(str_contains($noStories, '0 veröffentlichte Beiträge') && str_contains($noStories, 'Alle anzeigen')
        && !str_contains($noStories, 'Verborgene Mühle'), 'Leere Geschichtenübersicht zeigt private Inhalte.');
    $credit = splitRenderPublicMedia(['media_id'=>'1', 'file_id'=>'2', 'title'=>'Testbild',
        'creator'=>'Urheber', 'license'=>'CC BY 4.0', 'alt_text'=>'Test'], compactCredit: true);
    atlasExpect(str_contains($credit, '© Urheber') && str_contains($credit, 'Bildquelle')
        && !str_contains($credit, 'CC BY 4.0'),
        'Die kurze Urheberzeile muss zur vollständigen Bildquelle führen.');
    atlasRequest($base . 'chronologie.php?event_year=1850',301);
    atlasExpect(str_contains(atlasRequest($base . 'index.php?ansicht=quellen'),'<h1>Quellen und Belege</h1>')
        && str_contains(atlasRequest($base . 'index.php?ansicht=sammlungen'),'<h1>Sammlungen</h1>'), 'Neue Sammlungs- oder Quellenübersicht fehlt.');
    $sourceLanding = atlasRequest($base . 'index.php?ansicht=quellen&sprache=de');
    foreach ([$sourceLanding, $stories, $loreDetail] as $document) {
        atlasExpect(substr_count($document, 'aria-label="Brotkrumennavigation"') === 1
            && preg_match('~</main><footer[^>]*><nav[^>]*aria-label="Brotkrumennavigation"~', $document) === 1,
            'Breadcrumbs must occur once, inside the real footer.');
    }
    atlasExpect(substr_count($sourceLanding, 'class="atlas-catalog-hero"') === 1
        && !str_contains($sourceLanding, 'class="atlas-illustration"'),
        'The sources overview must not render a second decorative banner.');
    $sourceReferences = atlasRequest($base . 'index.php?ansicht=quellen&darstellung=nachweise');
    atlasExpect(str_contains($sourceReferences, '<h1>Quellenhinweise</h1>')
        && str_contains($sourceReferences, 'Zitiert · Quelle:')
        && str_contains($sourceReferences, 'S. 7')
        && str_contains($sourceReferences, 'index.php?seite=' . $placeSlug)
        && str_contains($sourceReferences, 'index.php?seite=' . $sourceSlug)
        && !str_contains($sourceReferences, 'Ungeprüfter Hinweis'),
        'Quellenhinweise müssen geprüfte Inhalte mit Quelle verknüpfen und Ungeprüftes ausblenden.');
    $sourceReferenceFilter = atlasRequest($base
        . 'index.php?ansicht=quellen&darstellung=nachweise&beziehung=cites&q=S.%207');
    atlasExpect(str_contains($sourceReferenceFilter, '1 Quellenhinweis')
        && str_contains($sourceReferenceFilter, 'S. 7')
        && str_contains($sourceReferenceFilter, 'value="cites" selected'),
        'Beziehungsart- und Textfilter für Quellenhinweise funktionieren nicht.');
    atlasRequest($base . 'index.php?ansicht=quellen&darstellung=unbekannt', 400);
    atlasRequest($base . 'index.php?ansicht=quellen&darstellung=nachweise&beziehung%5B%5D=cites', 400);
    $allContents = atlasRequest($base . 'index.php?ansicht=alle&typ=post&sort=title&sprache=de&page=2');
    atlasExpect(str_contains($allContents, 'atlas-catalog-alle') && str_contains($allContents, 'Seite 2 von 2')
        && str_contains($allContents, 'typ=post') && str_contains($allContents, 'sprache=de')
        && !str_contains($allContents, 'Verborgene Mühle') && !str_contains($allContents, 'Privates Thema'),
        'Inhaltstypfilter, Seitenwechsel oder Veröffentlichungsgrenze fehlerhaft.');
    $noCollections = atlasRequest($base . 'index.php?ansicht=sammlungen&q=unbekannt&sprache=de');
    atlasExpect(str_contains($noCollections, 'atlas-catalog-sammlungen') && str_contains($noCollections, '0 Einträge')
        && str_contains($noCollections, 'Alle anzeigen') && str_contains($noCollections, 'sprache=de'),
        'Leere Sammlungsübersicht oder Filterrücksetzung fehlerhaft.');
    atlasRequest($base . 'index.php?ansicht=alle&typ=unbekannt', 400);
    atlasRequest($base . 'index.php?ansicht=alle&typ%5B%5D=post', 400);
    $detail = atlasRequest($base . 'index.php?seite=item-1');
    atlasExpect(str_contains($detail, 'class="atlas-placeholder-art"') && str_contains($detail, 'theme-asset.php?name=test-hero.png')
        && str_contains($detail, 'kein historisches Bild hinterlegt'), 'Configured authentic-style placeholder must be used but not presented as a historical image.');
    atlasExpect(str_contains($detail,'Startseite</a> / <a href="index.php?ansicht=chronik">Zeitreise</a>')
        && str_contains($detail,'um 860') && str_contains($detail,'Ungefähre Datierung'), 'Detailansicht und Breadcrumb fehlerhaft.');
    atlasExpect(str_contains(atlasRequest($base . 'theme.php'),'--atlas-hero-image: url("theme-asset.php?name=test-hero.png")'),
        'Bühnenbild wurde nicht aus der vorgesehenen Website-Konfiguration geladen.');
    // No installation identifier or historical subject controls the generic role links.
    $explicitNone = ['navigation'=>[], 'footer_links'=>[]];
    $miniPage = static fn(string $role, string $id): array => ['role_key'=>$role, 'content_id'=>$id,
        'slug'=>$id,'topic_ids'=>[], 'public_fields'=>[]];
    $mineral = [$miniPage('collection','minerals'), $miniPage('topic','gems'), $miniPage('page','imprint')];
    $tax = [$miniPage('post','tax-proposal'), $miniPage('source','statistical-data')];
    $hidden = array_replace($miniPage('person','hidden'), ['public_unlisted'=>true]);
    $explicit = ['navigation'=>[['href'=>'index.php?ansicht=orte&darstellung=karte']], 'footer_links'=>[]];
    atlasExpect(array_keys(splitAtlasOverviewAvailability($mineral, $explicitNone)) === ['themen','sammlungen','alle'], 'Mineral atlas should not advertise chronicle, lore, people or places.');
    $taxAvailable = splitAtlasOverviewAvailability($tax, $explicitNone);
    atlasExpect(isset($taxAvailable['beitraege'],$taxAvailable['quellen'],$taxAvailable['alle']) && count($taxAvailable) === 3, 'Tax website should only offer present roles.');
    atlasExpect(splitAtlasOverviewAvailability([$hidden], $explicitNone) === [], 'Unlisted records cannot enable overview links.');
    atlasExpect(splitAtlasOverviewAvailability([], $explicit) === ['orte'=>true], 'An explicitly selected map route remains available before content publication.');
    // Actual public routes: a published story enables this lane, but only on the current site.
    $loreNav = 'href="index.php?ansicht=sagen';
    atlasExpect(str_contains($home, $loreNav), 'Published lore should keep the Heimatatlas entry.');
    atlasExpect(str_contains(atlasRequest($base . 'search-metadata.php?document=sitemap'), 'ansicht=sagen'), 'Public lore missing from sitemap.');
    $loreDb = new PDO('sqlite:' . $state . '/content.sqlite');
    $loreDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // Same editorial record withdrawn from public lists, not deleted. Direct route stays valid.
    $previousMetadata = $loreDb->query("SELECT metadata_json FROM content_versions WHERE version_id='$legendPost'")->fetchColumn();
    $unlisted = json_decode($previousMetadata, true, 64, JSON_THROW_ON_ERROR);
    $unlisted['public_unlisted'] = true;
    $loreDb->prepare('UPDATE content_versions SET metadata_json=? WHERE version_id=?')->execute([json_encode($unlisted), $legendPost]);
    atlasExpect(!str_contains(atlasRequest($base . 'index.php'), $loreNav), 'Unlisted lore must not advertise a new lane.');
    atlasExpect(!str_contains(atlasRequest($base . 'search-metadata.php?document=sitemap'), 'ansicht=sagen'), 'Unlisted lore must not enable sitemap route.');
    atlasExpect(!str_contains(atlasRequest($base . 'index.php?ansicht=beitraege'), $loreNav), 'Neutral stories must not advertise lore.');
    atlasExpect(str_contains(atlasRequest($base . 'index.php?ansicht=sagen'), 'Sagen und Märchen'), 'Direct lore route must remain valid.');
    foreach (['klar','steinwerk','zahlenforum'] as $neutralTheme) {
        atlasJson($config . '/theme-selection.json', ['schema_version'=>3,'site_id'=>'atlas-test','theme_id'=>$neutralTheme]);
        $neutral = atlasRequest($base . 'index.php');
        atlasExpect(str_contains($neutral, 'design-' . $neutralTheme) && !str_contains($neutral, $loreNav)
            && str_contains($neutral, 'href="index.php?ansicht=orte'), 'Theme must keep the actual published places link, but not hidden lore: ' . $neutralTheme);
    }
    // Neutral terminology and exact site-owned wording across generic and atlas menus.
    $fixtureLabel = ['navigation'=>[['href'=>'index.php?seite=fundorte','label'=>'Not a route'],
        ['href'=>'index.php?ansicht=orte&darstellung=karte','label'=>'Filtered map'],
        ['href'=>'index.php?ansicht=orte','label'=>'Fundorte']],
        'footer_links'=>[['href'=>'index.php?ansicht=orte','label'=>'Footer alternate']]];
    atlasExpect(splitWebsiteOverviewLabel('orte',elements:$fixtureLabel)==='Fundorte'
        && splitWebsiteOverviewLabel('beitraege',elements:$fixtureLabel)==='Beiträge','Exact route label or neutral post default incorrect.');
    $historicalStory=array_replace($miniPage('post','historical-story'),['public_fields'=>[['field_key'=>'inhaltsart','value'=>'Historischer Beitrag']]]);
    $plainPost=$miniPage('post','technical-mineral-note');
    $hiddenHistorical=array_replace($historicalStory,['public_unlisted'=>true]);
    atlasExpect(splitAtlasStoryContext([$historicalStory]) && !splitAtlasStoryContext([$plainPost])
        && !splitAtlasStoryContext([$historicalStory,$plainPost]) && !splitAtlasStoryContext([$hiddenHistorical])
        && splitAtlasStoryContext([$plainPost],'Historische Geschichten'), 'Story context must derive from listed classification or explicit owner wording.');
    $labelElements=$elements;
    $labelElements['navigation'][0]['label']='Fundorte';
    $labelElements['navigation'][]=['label'=>'Geschichten & Quellen','target'=>'route:posts'];
    atlasJson($config.'/website-elements.json',$labelElements);
    foreach(['klar','zahlenforum','heimatatlas'] as $labelTheme){
        atlasJson($config.'/theme-selection.json',['schema_version'=>3,'site_id'=>'atlas-test','theme_id'=>$labelTheme]);
        $body=atlasRequest($base.'index.php');
        atlasExpect(str_contains($body,'>Fundorte</a>')&&str_contains($body,'>Geschichten &amp; Quellen</a>'),'Owner route wording lost in '.$labelTheme);
        if($labelTheme==='heimatatlas'){
            $storiesPage=atlasRequest($base.'index.php?ansicht=beitraege');
            atlasExpect(str_contains($storiesPage,'Geschichten aus der Region')&&str_contains($storiesPage,'Historische Beiträge, Familiengeschichten'),'Explicit historical owner wording lost in atlas editorial copy.');
        }
        if($labelTheme!=='heimatatlas'){
            atlasExpect(preg_match('~<nav class="atlas-overviews"[^>]*>.*?>Fundorte</a>.*?</nav>~s',$body)===1
                && preg_match('~<nav class="atlas-overviews"[^>]*>.*?>Geschichten &amp; Quellen</a>.*?</nav>~s',$body)===1,'Generic quicklinks ignored owner navigation labels.');
        }
    }
    $neutralElements=$elements;$neutralElements['enabled']=false;
    atlasJson($config.'/website-elements.json',$neutralElements);
    foreach(['klar','heimatatlas'] as $labelTheme){
        atlasJson($config.'/theme-selection.json',['schema_version'=>3,'site_id'=>'atlas-test','theme_id'=>$labelTheme]);
        $body=atlasRequest($base.'index.php');
        atlasExpect(preg_match('~href="index\.php\?ansicht=beitraege(?:&amp;[^"]*)?"[^>]*>Beiträge</a>~',$body)===1,
            'Neutral site posts called Geschichten in '.$labelTheme);
        if($labelTheme==='heimatatlas'){
            $postsPage=atlasRequest($base.'index.php?ansicht=beitraege');
            atlasExpect(str_contains($postsPage,'<h1>Beiträge</h1>')&&str_contains($postsPage,'Veröffentlichte Beiträge zu den Themen dieser Website')
                && !str_contains($postsPage,'Geschichten aus der Region')&&!str_contains($postsPage,'Historische Geschichten'),'Neutral atlas wrongly labels technical posts as historical stories.');
        }
    }
    atlasJson($config.'/theme-selection.json',['schema_version'=>3,'site_id'=>'atlas-test','theme_id'=>'zahlenforum']);
    atlasJson($config.'/website-elements.json',$elements);
    $elements['navigation'][] = ['label'=>'Bewusst angelegte Überlieferung','target'=>'route:legends'];
    atlasJson($config . '/website-elements.json', $elements);
    atlasExpect(str_contains(atlasRequest($base . 'index.php'), 'Bewusst angelegte Überlieferung'), 'Explicit navigation must remain available.');
    array_pop($elements['navigation']);
    atlasJson($config . '/website-elements.json', $elements);
    $loreDb->prepare('UPDATE content_versions SET metadata_json=? WHERE version_id=?')->execute([$previousMetadata, $legendPost]);
    atlasExpect(str_contains(atlasRequest($base . 'index.php'), $loreNav), 'A newly listed lore entry enables this lane.');
    $loreDb = null;
    echo "Heimatatlas: Navigation, Rechte, Zeitreise, Filter, Seiten und Quellen geprüft.\n";
} catch (Throwable $error) {
    if (is_file($root . '/server.log')) {
        fwrite(STDERR, file_get_contents($root . '/server.log'));
    }
    throw $error;
} finally {
    unset($add);
    $db = null;
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
    putenv($previousPassword === false ? 'CMS_BOOTSTRAP_PASSWORD' : 'CMS_BOOTSTRAP_PASSWORD=' . $previousPassword);
    atlasRemove($root);
}
