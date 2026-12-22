<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(2);
}

// The exporter passes an isolated temporary installation, never an existing CMS.
$site = realpath($argv[1]);
if ($site === false || !is_file($site . '/.synthetic-demo') ||
    !is_dir($site . '/var') || file_exists($site . '/var/storage.json')) {
    fwrite(STDERR,"Kein frisches Demo-Verzeichnis.\n");
    exit(2);
}
require_once $site . '/app/storage.php';

starterSetup('Hybrid CMS · Demo','json');
$store = starterStorage();
$fixtures = [
    [
        'slug'=>'erste-inhalte',
        'title'=>'Eine Website, ein Inhaltsbestand',
        'type'=>'page',
        'status'=>'published',
        'excerpt'=>'Eine fiktive Redaktion stellt ihren ersten öffentlichen Inhalt ein.',
        'body_format'=>'structured',
        'body'=>"Die Startseite und die Detailseiten werden vom selben PHP-CMS erzeugt. Diese Vorschau zeigt nur den öffentlich freigegebenen Stand.\n\nDie Beispielinhalte sind frei erfunden. Hier gibt es keine Redaktion und keine Eingabe persönlicher Daten.\n\n"
            . ':::block faq {"frage":"Wo wird dieser Inhalt bearbeitet?","antwort":"Die Veröffentlichung erfolgt in der PHP-Redaktion. Das statische Beispiel enthält ausschließlich freigegebene Inhalte."}'
            . "\n\n" . ':::block opening-hours {"timezone":"Europe/Berlin","week":{"mon":[["09:00","12:00"]]},"checked_at":"2026-01-01","directions":"Synthetischer Wegweiser","closures":[{"date":"2099-12-25","reason":"TMP_CLOSURE_NOT_FOR_STATIC_DEMO"}]}',
    ],
    [
        'slug'=>'projekt-notiz',
        'title'=>'Projekt: Lesbare Themenseiten',
        'type'=>'project',
        'status'=>'published',
        'excerpt'=>'Ein neutraler Mustertext zu einer kleinen Website.',
        'body'=>"Eine klare Navigation und kurze, aussagekräftige Überschriften machen Inhalte besser auffindbar. Die Projektseite nutzt dieselbe Inhaltsstruktur wie ein Beitrag.\n\nDies ist ein statischer Export. Änderungen erfolgen nur in einer eigenen PHP-Installation.",
    ],
    [
        'slug'=>'interner-testentwurf',
        'title'=>'PRIVATE_FIXTURE_MUST_NOT_BE_EXPORTED',
        'type'=>'post',
        'status'=>'draft',
        'excerpt'=>'DRAFT_FIXTURE_MUST_NOT_BE_EXPORTED',
        'body'=>'DRAFT_FIXTURE_BODY_MUST_NOT_BE_EXPORTED',
    ],
];
foreach ($fixtures as $fixture) {
    $store->save(0,1,$fixture);
}
$history = $store->saveStructuredItem(0, 0, [
    'type' => 'topic', 'status' => 'published', 'slug' => 'geschichte',
    'title' => 'Geschichte', 'summary' => 'Ein fiktives Themengebiet.', 'body' => '',
], []);
$research = $store->saveStructuredItem(0, 0, [
    'type' => 'topic', 'status' => 'published', 'slug' => 'recherche',
    'title' => 'Recherche', 'summary' => 'Ein zweites fiktives Themengebiet.', 'body' => '',
], []);
$reference = $store->saveStructuredItem(0, 0, [
    'type' => 'reference', 'status' => 'published', 'slug' => 'beispielreferenz',
    'title' => 'Gemeinsame Beispielreferenz', 'summary' => 'Ein Datensatz, der zwei Themen zugeordnet ist.',
    'body' => 'Die Themen verweisen auf denselben Datensatz, ohne den Inhalt zu kopieren.',
], ['belongsTo' => [$history, $research]]);
$project = $store->saveStructuredItem(0, 0, [
    'type' => 'project', 'status' => 'published', 'slug' => 'beispielprojekt',
    'title' => 'Fiktives Werkstattprojekt', 'summary' => 'Ein Beispiel für den öffentlichen Projektfilter.',
    'body' => 'Dieses Projekt gehört zum fiktiven Katalog der Lese-Demo.',
], []);
$store->saveStructuredItem(0, 0, [
    'type' => 'chapter', 'status' => 'published', 'slug' => 'beispielkapitel',
    'title' => 'Fiktives Lesekapitel', 'summary' => 'Ein Beispiel für die Leseführung.',
    'body' => <<<'DOC'
:::cms10
# Einstieg
Dieser Text ist frei erfunden.

## Arbeitsnotiz
Hier steht eine kleine Übung zum Lesen von Themenseiten.

:::lernbaustein
Titel: Eine Kapitelübersicht nutzen
Lernziel: Verwandte Inhalte finden
Dauer: 2
Mikroaufgabe: Öffne aus der Navigation den zweiten Abschnitt.
Quelle: structured.php?slug=beispielprojekt
Weiterlink: #abschnitt-2
:::
DOC,
], ['partOf' => [$project], 'belongsTo' => [$history]]);
$store->saveStructuredItem(0, 0, [
    'type' => 'chapter', 'status' => 'draft', 'slug' => 'entwurf-beispielkapitel',
    'title' => 'DRAFT_FIXTURE_LESEN', 'summary' => '', 'body' => '',
], ['partOf' => [$project]]);
$withdrawn = $store->saveStructuredItem(0, 0, [
    'type' => 'source', 'status' => 'withdrawn', 'slug' => 'zurueckgezogene-quelle',
    'title' => 'CMS03_WITHDRAWN_FIXTURE', 'summary' => 'Darf nicht öffentlich erscheinen.', 'body' => '',
], []);
$store->saveStructuredItem($reference, 1, [
    'type' => 'reference', 'status' => 'published', 'slug' => 'beispielreferenz',
    'title' => 'Gemeinsame Beispielreferenz', 'summary' => 'Ein Datensatz, der zwei Themen zugeordnet ist.',
    'body' => 'Die Themen verweisen auf denselben Datensatz, ohne den Inhalt zu kopieren.',
], ['belongsTo' => [$history, $research], 'cites' => [$withdrawn]]);
// This private edit must neither replace the public title/body nor detach
// the published relation from the second topic in the static build.
$store->saveStructuredItem($reference, 2, [
    'type' => 'reference', 'status' => 'draft', 'slug' => 'beispielreferenz',
    'title' => 'DRAFT_FIXTURE_STRUCTURED_WORKING_TITLE',
    'summary' => 'DRAFT_FIXTURE_STRUCTURED_WORKING_SUMMARY',
    'body' => 'DRAFT_FIXTURE_STRUCTURED_WORKING_BODY',
], ['belongsTo' => [$history]]);
// The catalogue orders public snapshots by timestamp before applying its ID tie-breaker.
// Normalize only this fresh, marker-guarded JSON fixture, after using the real editor paths.
// At a wall-clock second boundary the re-published reference would otherwise change order.
starterLocked('content.lock', LOCK_EX, static function (): void {
    $fixtureDate = '2026-01-01T00:00:00+00:00';
    $path = starterPrivateFile('content.json');
    $state = starterReadJson($path);
    foreach ($state['content'] as &$row) {
        if ($row['published_at'] !== '') {
            $row['published_at'] = $fixtureDate;
        }
    }
    unset($row);
    foreach ($state['structured_content'] as &$row) {
        $row['created_at'] = $row['updated_at'] = $fixtureDate;
    }
    unset($row);
    foreach ($state['cms_structured_versions'] as &$version) {
        $version['created_at'] = $fixtureDate;
        $version['snapshot']['created_at'] = $version['snapshot']['updated_at'] = $fixtureDate;
    }
    unset($version);
    starterAtomicJson($path, $state);
});
echo "Synthetische Inhalte eingerichtet.\n";
