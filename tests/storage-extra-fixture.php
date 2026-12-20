<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/plugins.php';

if (PHP_SAPI !== 'cli' || getenv('HYBRID_CMS_BACKUP_EXTRA_FIXTURE') !== '1') {
    throw new RuntimeException('Nur für isolierte Tests.');
}
$manifest = [
    'schema'=>1, 'id'=>'fixture-notice', 'name'=>'Fixture', 'version'=>'1.0.0',
    'capabilities'=>['public.notice'],
    'settings'=>['public.notice'=>['text'=>'PRIVATE_PLUGIN_BACKUP_MARKER']],
];
$record = [
    'id'=>'fixture-notice', 'enabled'=>true, 'installed_at'=>'2025-01-01T00:00:00Z',
    'manifest_sha256'=>\HybridCms\Plugins\manifestDigest($manifest), 'manifest'=>$manifest,
];
$store = starterStorage();
$store->savePluginState(['schema'=>1, 'plugins'=>[$record]]);
$store->migrateCalculators();
$store->saveCalculatorState(0, [['id'=>'fixture', 'label'=>'PRIVATE_CALCULATOR_BACKUP_MARKER']]);
$store->saveCalculatorState(1, [['id'=>'fixture', 'label'=>'PRIVATE_CALCULATOR_BACKUP_MARKER']]);
