<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'verification.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-private-config.php';

function splitVerificationSites(): array
{
    $configPath = splitPrivateConfigFile('sites.json');
    if ($configPath === null) {
        return [];
    }
    return \HybridCms\Verification\loadSites($configPath);
}
