<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// The installation must supply an explicit policy. A missing site adapter
// must not select the neutral core's more permissive update commands.
$policyFile = __DIR__ . '/../app/update-cli.php';
if (!is_file($policyFile) || is_link($policyFile)) {
    fwrite(STDERR, "Update-Fehler: Die lokale Kommando-Freigabe fehlt oder ist ungültig.\n");
    exit(1);
}

$command = $argv[1] ?? '';
$operands = array_slice($argv, 2);
$argumentCounts = [
    '--check' => [0],
    '--plan' => [0],
    '--apply' => [0, 1],
    '--status' => [0],
    '--rollback' => [1],
];

try {
    $policy = require $policyFile;
    if (!is_array($policy) || !is_array($policy['commands'] ?? null) || !is_string($policy['help'] ?? null)) {
        throw new UnexpectedValueException();
    }

    $handler = $policy['commands'][$command] ?? null;
    if (!$handler instanceof Closure || !in_array(count($operands), $argumentCounts[$command] ?? [], true)) {
        fwrite(STDERR, $policy['help']);
        exit(1);
    }
    $result = $handler($operands);
    if (!in_array($result, [0, 1], true)) {
        throw new UnexpectedValueException();
    }
    exit($result);
} catch (Throwable) {
    fwrite(STDERR, "Update-Fehler: Die lokale Kommando-Freigabe oder der Update-Befehl ist fehlgeschlagen.\n");
    exit(1);
}
