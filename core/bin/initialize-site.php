<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

require_once __DIR__ . '/../app/split-initialize.php';
splitAssertSqliteRuntime();
$site = splitSiteConfig();
$cms = splitCmsDatabase();
$content = splitContentDatabase();
if (in_array('--fresh-media-catalog', $argv, true)) {
    if ($argc !== 2 || $argv[1] !== '--fresh-media-catalog') {
        throw new RuntimeException('Der explizite Erstinstallationsmodus benötigt genau --fresh-media-catalog.');
    }
    splitInitializeFreshSiteWithMedia($cms, $content, $site, splitRuntimeRoot());
} else {
    splitInitializeSiteRecord($cms, $site);
}

fwrite(STDOUT, "Website-Instanz eingerichtet: " . $site['site_key'] . PHP_EOL);
