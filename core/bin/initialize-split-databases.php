<?php
declare(strict_types=1);

final class InitializeSplitDatabasesException extends RuntimeException
{
}

if (PHP_SAPI !== 'cli') {
    throw new InitializeSplitDatabasesException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$instanceRoot = $argv[1] ?? null;
if (!is_string($instanceRoot) || $instanceRoot === '') {
    fwrite(STDERR, "Aufruf: php bin/initialize-split-databases.php <Instanz-Root>\n");
    exit(2);
}

$root = realpath($instanceRoot);
if ($root === false || !is_dir($root)) {
    throw new RuntimeException('Das Instanz-Root-Verzeichnis ist ungültig.');
}

$stateDirectory = realpath($root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state');
if ($stateDirectory === false || !is_dir($stateDirectory)) {
    throw new RuntimeException('Das Verzeichnis private/state muss bereits vorhanden sein.');
}
$rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if (stripos($stateDirectory, $rootPrefix) !== 0) {
    throw new RuntimeException('private/state muss innerhalb des Instanz-Roots liegen.');
}

require_once __DIR__ . '/../app/split-initialize.php';
foreach (splitInitializeDatabaseDirectory($stateDirectory, true) as $message) { fwrite(STDOUT, $message); }
