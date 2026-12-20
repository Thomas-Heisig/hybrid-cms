<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';

$path = $argv[1] ?? 'php://stdin';
if ($path !== 'php://stdin' && (!is_file($path) || !is_readable($path))) {
    fwrite(STDERR, "CSV-Datei fehlt oder ist nicht lesbar.\n");
    exit(1);
}
$csv = file_get_contents($path, false, null, 0, 65537);
if (!is_string($csv) || $csv === '' || strlen($csv) > 65536) {
    fwrite(STDERR, "CSV-Datei ist leer oder zu groß.\n");
    exit(1);
}

try {
    $result = starter_storage()->importRedirectCsv($csv);
    fwrite(STDOUT, 'CMS-05-Import: ' . $result['created'] . " angelegt\n");
    if ($result['duplicates'] !== []) {
        fwrite(STDOUT, 'Duplikate nicht überschrieben: ' . implode(', ', $result['duplicates']) . "\n");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'CMS-05-Import fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
