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
require $site . '/app/storage.php';

starter_setup('Hybrid CMS · Demo','json');
$store = starter_storage();
$fixtures = [
    [
        'slug'=>'erste-inhalte',
        'title'=>'Eine Website, ein Inhaltsbestand',
        'type'=>'page',
        'status'=>'published',
        'excerpt'=>'Eine fiktive Redaktion stellt ihren ersten öffentlichen Inhalt ein.',
        'body'=>"Die Startseite und die Detailseiten werden vom selben PHP-CMS erzeugt. Diese Vorschau zeigt nur den öffentlich freigegebenen Stand.\n\nDie Beispielinhalte sind frei erfunden. Hier gibt es keine Redaktion und keine Eingabe persönlicher Daten.",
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
echo "Synthetische Inhalte eingerichtet.\n";
