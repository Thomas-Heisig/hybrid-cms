<?php
declare(strict_types=1);

function splitPrivateConfigFile(string $filename): ?string
{
    if (preg_match('/\A[a-z0-9][a-z0-9-]*\.json\z/D', $filename) !== 1) {
        throw new LogicException('Ungültiger Name für eine private Konfigurationsdatei.');
    }
    $root = splitRuntimeRoot();
    $private = $root . DIRECTORY_SEPARATOR . 'private';
    $directory = $private . DIRECTORY_SEPARATOR . 'config';
    if (is_link($private) || is_link($directory)) {
        throw new SplitRuntimeException('Das private Konfigurationsverzeichnis darf kein symbolischer Link sein.');
    }
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    $resolvedDirectory = realpath($directory);
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $inside = $resolvedDirectory !== false && (PHP_OS_FAMILY === 'Windows'
        ? strncasecmp($resolvedDirectory, $prefix, strlen($prefix)) === 0
        : strncmp($resolvedDirectory, $prefix, strlen($prefix)) === 0);
    if (!$inside || is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new SplitRuntimeException('Die private Konfigurationsdatei ist nicht sicher lesbar.');
    }
    return $path;
}
