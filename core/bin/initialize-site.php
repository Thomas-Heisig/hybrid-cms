<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

$site = splitSiteConfig();
$cms = splitCmsDatabase();
splitContentDatabase();
require_once __DIR__ . '/../app/split-initialize.php';
splitInitializeSiteRecord($cms, $site);

fwrite(STDOUT, "Website-Instanz eingerichtet: " . $site['site_key'] . PHP_EOL);
