<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$mode = $argv[2] ?? null;
if (count($argv) !== 3 || $root === false || !is_dir($root) || is_link($argv[1])
    || !in_array($mode, ['--dry-run', '--apply'], true)) {
    fwrite(STDERR, "Aufruf: php core/bin/merge-legacy-drafts.php <Instanz-Root> --dry-run|--apply\n");
    exit(2);
}

putenv('CMS_INSTANCE_ROOT=' . $root);
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-legacy-merge.php';

try {
    $site = splitSiteInstance();
    $cms = splitCmsDatabase();
    $database = splitContentDatabase();
    if ($mode === '--apply') {
        splitRecordAudit($cms, $site['site_id'], null, 'legacy.merge_requested', 'site', $site['site_id'],
            ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
    }
    $counts = splitMergeLegacyDrafts($database, $site['site_id'], $mode === '--apply');
    if ($mode === '--apply') {
        splitRecordAudit($cms, $site['site_id'], null, 'legacy.merged', 'site', $site['site_id'],
            ['origin' => 'cli'] + $counts, gmdate('Y-m-d\TH:i:s\Z'));
    }
    fwrite(STDOUT, json_encode(['mode' => $mode === '--apply' ? 'applied' : 'dry-run'] + $counts,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Zusammenführung abgebrochen: ' . $error->getMessage() . "\n");
    exit(1);
}
