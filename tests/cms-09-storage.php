<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/storage.php';

$store = starterStorage();
$key = bin2hex(random_bytes(16));
$path = 'media/' . $key . '/original.pdf';
$bytes = '%PDF-1.4 fixture';

if (!$store->writeMediaFile($path, $bytes) || $store->readMediaFile($path) !== $bytes ||
    $store->mediaFileSize($path) !== strlen($bytes) || $store->writeMediaFile($path, $bytes, true)) {
    throw new RuntimeException('Mediendatei wurde nicht korrekt gespeichert.');
}
try {
    $store->writeMediaFile($path, 'different', true);
    throw new RuntimeException('Abweichende vorhandene Datei wurde akzeptiert.');
} catch (InvalidArgumentException $expected) {
    if ($store->readMediaFile($path) !== $bytes) { throw new RuntimeException('Vorhandene Datei wurde verändert.'); }
}
foreach (['../content.json', 'media/' . $key . '/../../content.json'] as $invalid) {
    try {
        $store->readMediaFile($invalid);
        throw new RuntimeException('Ungültiger Medienpfad wurde akzeptiert.');
    } catch (StorageException $expected) {}
}
$store->deleteMediaFile($path);
try {
    $store->readMediaFile($path);
    throw new RuntimeException('Gelöschte Datei ist noch lesbar.');
} catch (StorageException $expected) {}
