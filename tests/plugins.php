<?php
declare(strict_types=1);

/**
 * Regression fixture for the declarative extension registry.
 * Extensions are data: every capability is implemented by the core and must
 * reject unknown fields, bad identifiers, insecure URLs and tampered digests.
 */
require_once dirname(__DIR__) . '/app/plugins.php';

use function HybridCms\Plugins\adminNavLinks;
use function HybridCms\Plugins\inspectManifest;
use function HybridCms\Plugins\install;
use function HybridCms\Plugins\installedPlugins;
use function HybridCms\Plugins\loadCatalog;
use function HybridCms\Plugins\manifestDigest;
use function HybridCms\Plugins\migrateState;
use function HybridCms\Plugins\readState;
use function HybridCms\Plugins\remove;
use function HybridCms\Plugins\renderSlot;
use function HybridCms\Plugins\setEnabled;
use function HybridCms\Plugins\writeState;

function checkPlugins(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL plugins: {$message}\n");
        exit(1);
    }
}

function problemText(array $result): string
{
    return implode(' | ', $result['problems']);
}

// The registry writes into the private data directory, so this fixture runs
// only inside the freshly copied installation created by its Python runner.
checkPlugins(PHP_SAPI === 'cli' && getenv('HYBRID_CMS_PLUGIN_FIXTURE') === '1',
    'Use the isolated extension fixture only.');
checkPlugins(is_dir(starterPrivate()), 'The isolated fixture needs its own private data directory.');
starterSetup('Plugin fixture', 'sqlite');

$notice = [
    'schema' => 1, 'id' => 'fixture-notice', 'name' => 'Fixture', 'version' => '1.2.3',
    'capabilities' => ['public.notice'],
    'settings' => ['public.notice' => ['text' => 'Synthetischer Hinweis']],
];
$valid = inspectManifest($notice);
checkPlugins($valid['manifest'] !== null, 'A valid manifest was rejected: ' . problemText($valid));
checkPlugins($valid['manifest']['capabilities'] === ['public.notice'], 'Capabilities were not normalized.');

$unknownField = $notice + ['exec' => 'shell.php'];
checkPlugins(inspectManifest($unknownField)['manifest'] === null, 'An unknown manifest field was accepted.');

$badId = $notice;
$badId['id'] = 'Fixture_Notice';
checkPlugins(inspectManifest($badId)['manifest'] === null, 'An invalid identifier was accepted.');

$badVersion = $notice;
$badVersion['version'] = '1.2';
checkPlugins(inspectManifest($badVersion)['manifest'] === null, 'A partial version was accepted.');

$unknownCapability = $notice;
$unknownCapability['capabilities'] = ['core.eval'];
checkPlugins(inspectManifest($unknownCapability)['manifest'] === null, 'An unknown capability was accepted.');

$missingSetting = $notice;
$missingSetting['settings'] = [];
checkPlugins(inspectManifest($missingSetting)['manifest'] === null, 'A missing setting was accepted.');

$insecure = [
    'schema' => 1, 'id' => 'fixture-link', 'name' => 'Fixture link', 'version' => '1.0.0',
    'capabilities' => ['admin.nav-link'],
    'settings' => ['admin.nav-link' => ['label' => 'Handbuch', 'url' => 'http://insecure.test/handbuch']],
];
checkPlugins(inspectManifest($insecure)['manifest'] === null, 'A non-HTTPS navigation target was accepted.');

$withCredentials = $insecure;
$withCredentials['settings']['admin.nav-link']['url'] = 'https://user:pass@example.test/handbuch';
checkPlugins(inspectManifest($withCredentials)['manifest'] === null, 'A navigation target with credentials was accepted.');

$tooLong = $notice;
$tooLong['settings']['public.notice']['text'] = str_repeat('a', 501);
checkPlugins(inspectManifest($tooLong)['manifest'] === null, 'An over-long setting was accepted.');

$controlChars = $notice;
$controlChars['settings']['public.notice']['text'] = "Zeile\x00Null";
checkPlugins(inspectManifest($controlChars)['manifest'] === null, 'A control character was accepted.');

$catalog = loadCatalog();
checkPlugins($catalog['problems'] === [], 'The shipped catalog is not clean: ' . implode(' | ', $catalog['problems']));
$ids = array_column($catalog['entries'], 'id');
checkPlugins(in_array('beispiel-hinweis', $ids, true), 'The shipped example extension is missing from the catalog.');

$installed = install('beispiel-hinweis', true);
checkPlugins($installed['ok'], 'Installing a catalog extension failed: ' . $installed['message']);
checkPlugins(renderSlot('public.main.before') !== '' && renderSlot('public.footer.note') !== '',
    'An enabled extension did not fill its public slots.');
checkPlugins(renderSlot('public.main.before') === renderSlot('public.main.before'),
    'Slot rendering is not deterministic.');

$disabled = setEnabled('beispiel-hinweis', false);
checkPlugins($disabled['ok'] && renderSlot('public.main.before') === '',
    'A disabled extension still rendered into a public slot.');

$enabled = setEnabled('beispiel-hinweis', true);
checkPlugins($enabled['ok'] && renderSlot('public.main.before') !== '', 'Re-enabling an extension failed.');

$state = readState();
checkPlugins($state['problems'] === [], 'The stored extension state is not clean.');
$record = $state['plugins'][0];
$record['manifest']['settings']['public.notice']['text'] = '<script>alert(1)</script>';
$record['manifest_sha256'] = manifestDigest($record['manifest']);
writeState([$record]);
checkPlugins(str_contains(renderSlot('public.main.before'), '&lt;script&gt;')
    && !str_contains(renderSlot('public.main.before'), '<script>'),
    'Extension text was not escaped in the public output.');

$tampered = $record;
$tampered['manifest_sha256'] = str_repeat('0', 64);
writeState([$tampered]);
checkPlugins(readState()['problems'] !== [] && renderSlot('public.main.before') === '',
    'A tampered manifest digest was not rejected.');

$record['manifest_sha256'] = manifestDigest($record['manifest']);
writeState([$record]);
checkPlugins(remove('beispiel-hinweis')['ok'] && installedPlugins() === [] && renderSlot('public.footer.note') === '',
    'Removing an extension did not clear its output.');

$navInstall = install('beispiel-navigation', true);
checkPlugins($navInstall['ok'], 'Installing the navigation example failed: ' . $navInstall['message']);
$links = adminNavLinks();
checkPlugins(count($links) === 1 && $links[0]['label'] === 'Projekthandbuch'
    && str_starts_with($links[0]['url'], 'https://'), 'A verified navigation link was not exposed.');
checkPlugins(remove('beispiel-navigation')['ok'] && adminNavLinks() === [],
    'Removing the navigation extension left a link behind.');

checkPlugins(!install('unbekannt', true)['ok'], 'An extension outside the catalog was installed.');
checkPlugins(!setEnabled('unbekannt', true)['ok'] && !remove('unbekannt')['ok'],
    'Unknown extensions were accepted by enable or remove.');

$manifestPath = dirname(__DIR__) . '/config/plugins/manifests/beispiel-hinweis.json';
$original = file_get_contents($manifestPath);
checkPlugins(is_string($original) && str_contains($original, "\n") && !str_contains($original, "\r\n"),
    'The shipped manifest must use the exact LF bytes referenced by the catalog.');
try {
    checkPlugins(file_put_contents($manifestPath, str_replace("\n", "\r\n", $original)) !== false,
        'Could not change the isolated fixture manifest.');
    $changedCatalog = loadCatalog();
    checkPlugins(!in_array('beispiel-hinweis', array_column($changedCatalog['entries'], 'id'), true)
        && str_contains(problemText($changedCatalog), 'Prüfsumme'),
        'Changing manifest line endings must fail the exact-byte integrity check.');
} finally {
    if (file_put_contents($manifestPath, $original) === false) {
        throw new RuntimeException('Could not restore the isolated fixture manifest.');
    }
}
checkPlugins(loadCatalog()['problems'] === [], 'Restoring the original manifest bytes did not restore the catalog.');

checkPlugins(install('beispiel-hinweis', true)['ok'], 'Could not prepare legacy state.');
$stored = starterStorage()->pluginState();
checkPlugins($stored !== null && count($stored['plugins']) === 1 && !is_file(starterPrivateFile('plugins.json')),
    'Extension state was not saved in SQLite.');
starterAtomicJson(starterPrivateFile('plugins.json'), $stored);
starterSqliteConnect()->exec('DROP TABLE cms_plugin_state');
checkPlugins(readState()['plugins'] === $stored['plugins'], 'Legacy state is no longer readable before migration.');
checkPlugins(migrateState() && starterStorage()->pluginState() === $stored && is_file(starterPrivateFile('plugins.json')),
    'Legacy state was not migrated losslessly or its original was removed.');
checkPlugins(!migrateState(), 'Repeated migration should not change an identical state.');
checkPlugins(setEnabled('beispiel-hinweis', false)['ok'], 'Migrated extension could not be disabled.');
try {
    migrateState();
    throw new LogicException('Conflicting legacy state was silently accepted.');
} catch (RuntimeException $error) {
    checkPlugins(str_contains($error->getMessage(), 'unterschiedliche'), 'Unexpected conflict error.');
}

fwrite(STDOUT, "PASS plugins: manifest validation, catalog integrity, install/enable/remove and escaped slots\n");
