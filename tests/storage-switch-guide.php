<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/admin-storage.php';

function switchGuideOutput(array $query): string
{
    ob_start();
    renderStorageSwitchGuide('sqlite', $query);
    return (string)ob_get_clean();
}

$confirmations = ['switch_backup'=>'1', 'switch_empty'=>'1', 'switch_offline'=>'1'];
$expected = 'php bin/switch-storage.php json --confirm-switch --confirm-empty-target --confirm-quiescent-source';
$valid = switchGuideOutput(['switch_target'=>'json'] + $confirmations);
if (!str_contains($valid, $expected) || str_contains(switchGuideOutput(['switch_target'=>'json']), $expected)
    || str_contains(switchGuideOutput(['switch_target'=>'sqlite'] + $confirmations), 'php bin/switch-storage.php')
    || str_contains(switchGuideOutput(['switch_target'=>'json;echo'] + $confirmations), 'php bin/switch-storage.php')) {
    throw new LogicException('Die Offline-Führung akzeptiert ungültige oder unbestätigte Ziele.');
}
echo "PASS storage switch guide\n";
