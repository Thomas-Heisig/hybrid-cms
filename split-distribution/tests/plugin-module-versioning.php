<?php
declare(strict_types=1);

// All catalog/state mutations happen in a synthetic temporary installation.
function pluginModuleExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pluginModuleCopyTree(string $source, string $target): void
{
    mkdir($target, 0700, true);
    foreach (new FilesystemIterator($source) as $entry) {
        if ($entry->isLink()) {
            throw new RuntimeException('Unexpected fixture link');
        }
        $destination = $target . DIRECTORY_SEPARATOR . $entry->getFilename();
        if ($entry->isDir()) {
            pluginModuleCopyTree($entry->getPathname(), $destination);
        } else {
            copy($entry->getPathname(), $destination);
        }
    }
}

function pluginModuleRemoveTree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        pluginModuleRemoveTree($entry->getPathname());
    }
    rmdir($path);
}

if (($argv[1] ?? null) !== '--module-fixture') {
    $fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-module-test-' . bin2hex(random_bytes(12));
    try {
        pluginModuleCopyTree(dirname(__DIR__) . '/core/app', $fixture . '/core/app');
        $process = proc_open([PHP_BINARY, __FILE__, '--module-fixture', $fixture],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        pluginModuleExpect(is_resource($process), 'Modul-Testprozess nicht gestartet.');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        pluginModuleExpect(proc_close($process) === 0, 'Modul-Test fehlgeschlagen: ' . $errors . $output);
        echo $output;
    } finally {
        if (is_dir($fixture)) {
            pluginModuleRemoveTree($fixture);
        }
    }
    return;
}

$fixture = $argv[2] ?? '';
pluginModuleExpect(is_dir($fixture) && str_starts_with(basename($fixture), 'hybrid-module-test-'), 'Ungültige Testinstanz.');
mkdir($fixture . '/core/config/plugins/manifests', 0700, true);
mkdir($fixture . '/private/state', 0700, true);
mkdir($fixture . '/content-data/site-config', 0700, true);
putenv('CMS_INSTANCE_ROOT=' . $fixture);
require_once $fixture . '/core/app/split-runtime.php';
require_once $fixture . '/core/app/split-plugins.php';
require_once $fixture . '/core/app/plugins.php';

$catalogDir = $fixture . '/core/config/plugins';
$dependency = static fn(string $id, string $min, string $max): array => [
    'id' => $id, 'min_version' => $min, 'max_version_exclusive' => $max,
];
$manifest = static function (string $id, string $version, array $dependencies = []): array {
    $result = ['schema' => 1, 'id' => $id, 'name' => $id, 'version' => $version,
        'capabilities' => ['public.notice'], 'settings' => ['public.notice' => ['text' => $id . ' ' . $version]]];
    if ($dependencies !== []) {
        $result['dependencies'] = $dependencies;
    }
    return $result;
};
$manifests = [
    $manifest('basis-modul', '1.0.0'), $manifest('basis-modul', '1.1.0'), $manifest('basis-modul', '2.0.0'),
    $manifest('basis-modul', '3.0.0') + ['requires_php' => '99.0'],
    $manifest('abhaengiges-modul', '1.0.0', [$dependency('basis-modul', '1.0.0', '2.0.0')]),
    $manifest('zyklus-a', '1.0.0'),
    $manifest('zyklus-a', '2.0.0', [$dependency('zyklus-b', '1.0.0', '2.0.0')]),
    $manifest('zyklus-b', '1.0.0', [$dependency('zyklus-a', '1.0.0', '3.0.0')]),
];
$legacy = $manifests[0];
pluginModuleExpect(\HybridCms\Plugins\inspectManifest($legacy)['manifest'] === $legacy,
    'Kanonisches Legacy-Manifest ohne neue Felder verändert.');
foreach ([
    [$dependency('basis-modul', '1.0.0', '2.0.0')],
    [$dependency('abhaengiges-modul', '1.0.0', '1.0.0')],
    [$dependency('abhaengiges-modul', '1.0.0', '2.0.0'), $dependency('abhaengiges-modul', '1.0.0', '2.0.0')],
] as $invalidDependencies) {
    pluginModuleExpect(\HybridCms\Plugins\inspectManifest(array_replace($legacy, ['dependencies' => $invalidDependencies]))['manifest'] === null,
        'Ungültige Abhängigkeit akzeptiert.');
}
pluginModuleExpect(\HybridCms\Plugins\inspectManifest($legacy + ['php' => 'bad.php'])['manifest'] === null,
    'Beliebiger Codepfad im Modulmanifest akzeptiert.');
$entries = [];
foreach ($manifests as $item) {
    $relative = 'manifests/' . $item['id'] . '-' . $item['version'] . '.json';
    $bytes = json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
    file_put_contents($catalogDir . '/' . $relative, $bytes);
    $entries[] = ['id' => $item['id'], 'version' => $item['version'], 'name' => $item['name'],
        'manifest' => $relative, 'sha256' => hash('sha256', $bytes)];
}
$catalogFile = $catalogDir . '/catalog.json';
$catalogBytes = json_encode(['schema' => 1, 'plugins' => $entries], JSON_THROW_ON_ERROR);
file_put_contents($catalogFile, $catalogBytes);
$catalog = splitPluginCatalog();
pluginModuleExpect($catalog['problems'] === [] && count($catalog['entries']) === count($entries),
    'Mehrere Versionen eines Moduls können nicht gleichzeitig im Katalog liegen.');
pluginModuleExpect(array_column(splitPluginVersions($catalog)['basis-modul'], 'version') === ['3.0.0', '2.0.0', '1.1.0', '1.0.0'],
    'Modulversionen nicht korrekt sortiert.');
pluginModuleExpect(array_column(splitCompatiblePluginVersions(splitPluginVersions($catalog)['basis-modul']), 'version')
    === ['2.0.0', '1.1.0', '1.0.0'], 'Nicht kompatible PHP-Version wurde zur Installation angeboten.');
file_put_contents($catalogFile, json_encode(['schema' => 1, 'plugins' => [...$entries, $entries[0]]], JSON_THROW_ON_ERROR));
pluginModuleExpect(splitPluginCatalog()['problems'] !== [], 'Doppelte Release-Identität akzeptiert.');
file_put_contents($catalogFile, $catalogBytes);

file_put_contents($fixture . '/content-data/site-config/site.json', json_encode([
    'schema_version' => 1, 'site_id' => 'module-test', 'site_key' => 'module-test',
    'site_name' => 'Modul-Test', 'language' => 'de',
], JSON_THROW_ON_ERROR));
$cms = new PDO('sqlite:' . $fixture . '/private/state/cms.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$cms->exec("PRAGMA user_version=1;
    CREATE TABLE cms_users (site_id TEXT, user_id TEXT, status TEXT);
    CREATE TABLE cms_user_roles (site_id TEXT, user_id TEXT, role_key TEXT);
    CREATE TABLE cms_audit_events (event_id TEXT, site_id TEXT, actor_id TEXT, action TEXT,
        object_type TEXT, object_id TEXT, created_at TEXT, details_json TEXT)");
$admin = str_repeat('a', 32);
$cms->prepare('INSERT INTO cms_users VALUES (?, ?, ?)')->execute(['module-test', $admin, 'active']);
$cms->prepare('INSERT INTO cms_user_roles VALUES (?, ?, ?)')->execute(['module-test', $admin, 'admin']);
$statePath = $fixture . '/content-data/site-config/plugins.json';
$change = static fn(string $id, string $action, ?string $version = null) =>
    splitChangePluginState($id, $action, splitPluginRevision(splitPluginState()), $admin, $version);
$reject = static function (string $id, string $action, ?string $version = null) use ($change, $cms, $statePath): void {
    $before = file_get_contents($statePath);
    $auditCount = (int) $cms->query('SELECT COUNT(*) FROM cms_audit_events')->fetchColumn();
    $rejected = false;
    try {
        $change($id, $action, $version);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    pluginModuleExpect($rejected && file_get_contents($statePath) === $before
        && (int) $cms->query('SELECT COUNT(*) FROM cms_audit_events')->fetchColumn() === $auditCount,
        'Ungültiger Modulwechsel hat Zustand oder Audit verändert: ' . $id . ' ' . $action);
};
$activeVersion = static function (string $id): ?string {
    return array_column(splitActivePlugins(), 'version', 'id')[$id] ?? null;
};

// Explicit prior version stays pinned despite a newer release in the catalog.
$change('basis-modul', 'install', '1.0.0');
$change('abhaengiges-modul', 'install');
$reject('abhaengiges-modul', 'enable');
$change('basis-modul', 'enable');
pluginModuleExpect($activeVersion('basis-modul') === '1.0.0', 'Aktivierung hat unbemerkt aktualisiert.');
$change('abhaengiges-modul', 'enable');
pluginModuleExpect(array_column(splitActivePlugins(), 'id') === ['basis-modul', 'abhaengiges-modul'],
    'Aktive Abhängigkeiten wurden nicht zuerst geladen.');
$change('basis-modul', 'update', '1.1.0');
pluginModuleExpect($activeVersion('basis-modul') === '1.1.0' && $activeVersion('abhaengiges-modul') === '1.0.0',
    'Kompatible Aktualisierung hat eines der Module deaktiviert.');
$reject('basis-modul', 'update', '2.0.0');
$reject('basis-modul', 'update', '3.0.0');
$reject('basis-modul', 'disable');
$reject('basis-modul', 'remove');
$reject('basis-modul', 'update', '9.0.0');
$change('basis-modul', 'update', '1.0.0');
pluginModuleExpect($activeVersion('basis-modul') === '1.0.0', 'Explizite Rückkehr zur vorherigen Version funktioniert nicht.');
$change('abhaengiges-modul', 'disable');
$change('basis-modul', 'update');
pluginModuleExpect($activeVersion('basis-modul') === '2.0.0', 'Standardwechsel wählte inkompatible zukünftige Version.');
$reject('abhaengiges-modul', 'enable');
$change('basis-modul', 'disable');
$change('basis-modul', 'remove');
pluginModuleExpect(splitActivePlugins() === [] && isset(splitPluginState()['abhaengiges-modul']),
    'Unabhängige Deaktivierung hat andere Module gelöscht.');

$change('zyklus-a', 'install', '1.0.0');
$change('zyklus-a', 'enable');
$change('zyklus-b', 'install');
$change('zyklus-b', 'enable');
$reject('zyklus-a', 'update', '2.0.0');
pluginModuleExpect($activeVersion('zyklus-a') === '1.0.0' && $activeVersion('zyklus-b') === '1.0.0',
    'Zyklischer Update-Versuch hat aktive Fassungen verändert.');
$state = splitPluginState();
$state['zyklus-a']['manifest_sha256'] = \HybridCms\Plugins\manifestDigest(
    splitPluginVersions($catalog)['zyklus-a'][0]['manifest']);
$graph = splitPluginGraph($state, $catalog);
pluginModuleExpect($graph['manifests'] === [] && str_contains(implode(' ', $graph['issues']), 'Zyklische'),
    'Zyklischer gespeicherter Zustand wird trotz Fehler gerendert.');
fwrite(STDOUT, "Modul-Versionen, Abhängigkeiten, atomare Wechsel und Rückkehr geprüft.\n");
