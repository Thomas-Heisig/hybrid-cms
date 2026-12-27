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
        'site_key' => 'atlas-test', 'site_name' => 'Atlas-Test', 'language' => 'de']);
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
    for ($year=1911; $year<=1940; $year++) { $add('Ereignis ' . $year,'chronology',(string) $year); }
    $place = $add('Dorf','place','');
    $add('Quelle','source','');
    $add('Sammlung','collection','');
    $add('Erinnerungen','post','');
    atlasExpect(json_decode(splitContentMetadata($db, 'atlas-test', $old, '{}', 'um 860', null), true)
        ['chronology_event_date'] === 'um 860', 'Ungefähres Originaldatum nicht editorfähig.');
    try {
        splitContentMetadata($db, 'atlas-test', $old, '{}', '2024-02-31', null);
        throw new RuntimeException('Ungültiger Tag akzeptiert.');
    } catch (InvalidArgumentException $expected) {}
    unset($add);
    $db = null;
    atlasJson($config . '/theme-selection.json', ['schema_version'=>3,'site_id'=>'atlas-test','theme_id'=>'heimatatlas']);
    atlasJson($config . '/theme-settings.json', ['schema_version'=>1,'site_id'=>'atlas-test','themes'=>[
        'heimatatlas' => ['hero_image'=>'siteasset:test-hero.png','logo'=>'siteasset:test-hero.png']]]);
    file_put_contents($root . '/content-data/site-assets/test-hero.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0yQAAAAASUVORK5CYII=', true));
    $elements = splitWebsiteElementsDefaults();
    $elements['enabled'] = true;
    $elements['navigation'] = [
        ['label'=>'Orte','target'=>'route:places'],
        ['label'=>'Zeitreise','target'=>'route:chronology'],
        ['label'=>'Dorf','target'=>'content:' . $place,'parent'=>'route:places'],
        ['label'=>'Privates Ziel','target'=>'content:' . $draft,'parent'=>'route:places'],
        ['label'=>'Quellen','target'=>'route:sources'],
        ['label'=>'Sammlungen','target'=>'route:collections'],
        ['label'=>'Suche','target'=>'route:search'],
    ];
    atlasExpect(splitWebsiteElementsValidate($elements) === $elements, 'Navigation mit Untermenüs nicht roundtrip-fähig.');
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
    $home = atlasRequest($base . 'index.php');
    atlasExpect(str_contains($home,'Geschichte. Sagen. Heimat.') && str_contains($home,'class="atlas-home"')
        && str_contains($home,'class="website-nav-group"') && str_contains($home,'class="atlas-mobile-menu"')
        && str_contains($home,'class="atlas-header-search"') && str_contains($home,'theme-asset.php?name=test-hero.png')
        && str_contains($home,'Illustration · Gestaltungsvorlage') && str_contains($home,'ansicht=chronik&amp;jahr=860')
        && str_contains($home,'Erinnerungen') && !str_contains($home,'Privates Ziel')
        && !str_contains($home,'Nicht veröffentlichtes Geheimnis'), 'Startseite, Menü oder Sichtbarkeitsgrenze fehlerhaft.');
    atlasJson($config . '/theme-settings.json', ['schema_version'=>1,'site_id'=>'atlas-test','themes'=>[
        'heimatatlas' => ['hero_image'=>'siteasset:test-hero.png','logo'=>'siteasset:test-hero.png',
            'timeline_anchors'=>'item-1,item-2,item-3']]]);
    $anchored = atlasRequest($base . 'index.php');
    atlasExpect(preg_match('~<div class="atlas-timeline"[^>]*>(.*?)</div>~s', $anchored, $timeline) === 1
        && preg_match('~seite=item-1(?:&amp;|")~', $timeline[1]) === 1
        && preg_match('~seite=item-2(?:&amp;|")~', $timeline[1]) === 1
        && preg_match('~seite=item-3(?:&amp;|")~', $timeline[1]) === 0,
        'Konfigurierte Zeitpunkte müssen veröffentlicht und historisch datiert sein.');
    $chrono = atlasRequest($base . 'index.php?ansicht=chronik');
    atlasExpect(str_contains($chrono,'<h1>Zeitreise</h1>') && str_contains($chrono,'33 Einträge')
        && strpos($chrono,'Alte Spur') < strpos($chrono,'Jahrhundert')
        && str_contains($chrono,'Seite 1 von 2') && !str_contains($chrono,'Nicht veröffentlichtes Geheimnis')
        && !str_contains($chrono,'Unbekannter Zeitpunkt'), 'Zeitreise nicht chronologisch oder paginiert.');
    $filtered = atlasRequest($base . 'index.php?ansicht=chronik&jahr=1850');
    atlasExpect(str_contains($filtered,'1 Eintrag') && str_contains($filtered,'Jahrhundert')
        && !str_contains($filtered,'Alte Spur'), 'Jahresfilter berücksichtigt Jahrhundert nicht korrekt.');
    $second = atlasRequest($base . 'index.php?ansicht=chronik&sort=chronology_desc&page=2');
    atlasExpect(str_contains($second,'Unbekannter Zeitpunkt') && str_contains($second,'Seite 2 von 2'), 'Unbekannte Datierung nicht zuletzt.');
    atlasRequest($base . 'index.php?ansicht=chronik&jahr[]=1850',400);
    atlasRequest($base . 'index.php?ansicht=chronik&page=0',400);
    atlasRequest($base . 'index.php?ansicht=orte&jahr=1900',400);
    atlasRequest($base . 'chronologie.php?event_year=1850',301);
    atlasExpect(str_contains(atlasRequest($base . 'index.php?ansicht=quellen'),'<h1>Quellen und Belege</h1>')
        && str_contains(atlasRequest($base . 'index.php?ansicht=sammlungen'),'<h1>Sammlungen</h1>'), 'Neue Sammlungs- oder Quellenübersicht fehlt.');
    $detail = atlasRequest($base . 'index.php?seite=item-1');
    atlasExpect(str_contains($detail,'Startseite</a> / <a href="index.php?ansicht=chronik">Zeitreise</a>')
        && str_contains($detail,'um 860') && str_contains($detail,'Ungefähre Datierung'), 'Detailansicht und Breadcrumb fehlerhaft.');
    atlasExpect(str_contains(atlasRequest($base . 'theme.php'),'--atlas-hero-image: url("theme-asset.php?name=test-hero.png")'),
        'Bühnenbild wurde nicht aus der vorgesehenen Website-Konfiguration geladen.');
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
