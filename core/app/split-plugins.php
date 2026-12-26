<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';

function splitPluginCatalog(): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'plugins.php';
    return \HybridCms\Plugins\loadCatalog();
}

function splitPluginState(): array
{
    $path = splitSiteConfigFile('plugins.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Plugin-Auswahl darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return [];
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 262145) : false;
    if ($bytes === false || strlen($bytes) > 262144) {
        throw new SplitRuntimeException('Die Plugin-Auswahl ist nicht lesbar oder zu groß.');
    }
    $state = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($state) || count($state) !== 3 || ($state['schema_version'] ?? null) !== 1
        || ($state['site_id'] ?? null) !== splitSiteConfig()['site_id']
        || !is_array($state['plugins'] ?? null) || !array_is_list($state['plugins'])
        || count($state['plugins']) > 64) {
        throw new SplitRuntimeException('Die Plugin-Auswahl ist ungültig.');
    }
    $plugins = [];
    foreach ($state['plugins'] as $entry) {
        if (!is_array($entry) || count($entry) !== 3 || !is_string($entry['id'] ?? null)
            || preg_match('/\A[a-z0-9][a-z0-9-]{1,63}\z/D', $entry['id']) !== 1
            || !is_bool($entry['enabled'] ?? null) || !is_string($entry['manifest_sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $entry['manifest_sha256']) !== 1
            || isset($plugins[$entry['id']])) {
            throw new SplitRuntimeException('Ein gespeicherter Plugin-Eintrag ist ungültig oder doppelt.');
        }
        $plugins[$entry['id']] = $entry;
    }
    ksort($plugins);
    return $plugins;
}

function splitPluginRevision(array $plugins): string
{
    return hash('sha256', json_encode(array_values($plugins), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function splitActivePlugins(): array
{
    $enabled = array_filter(splitPluginState(), static fn(array $plugin): bool => $plugin['enabled']);
    if ($enabled === []) {
        return [];
    }
    $catalog = splitPluginCatalog();
    $entries = array_column($catalog['entries'], null, 'id');
    $active = [];
    foreach ($enabled as $id => $state) {
        $entry = $entries[$id] ?? null;
        if (!is_array($entry)
            || !hash_equals($state['manifest_sha256'], \HybridCms\Plugins\manifestDigest($entry['manifest']))) {
            throw new SplitRuntimeException('Ein aktives Plugin fehlt im geprüften Katalog oder hat sich geändert.');
        }
        $active[] = $entry['manifest'];
    }
    if ($catalog['problems'] !== []) {
        throw new SplitRuntimeException('Der Plugin-Katalog enthält ungültige Einträge.');
    }
    return $active;
}

function splitChangePluginState(string $id, string $action, string $expectedRevision, string $actorId): void
{
    if (preg_match('/\A[a-z0-9][a-z0-9-]{1,63}\z/D', $id) !== 1
        || !in_array($action, ['install', 'update', 'enable', 'disable', 'remove'], true)
        || preg_match('/\A[a-f0-9]{64}\z/D', $expectedRevision) !== 1) {
        throw new InvalidArgumentException('Ungültige Plugin-Aktion.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $path = splitSiteConfigFile('plugins.json');
    splitAtomicSiteConfigUpdate($path, 'plugin-selection', static function () use (
        $id, $action, $expectedRevision, $cms, $siteId, $actorId
    ): ?string {
        $plugins = splitPluginState();
        if (!hash_equals(splitPluginRevision($plugins), $expectedRevision)) {
            throw new InvalidArgumentException('Die Plugin-Auswahl wurde geändert. Bitte neu laden.');
        }
        $existing = $plugins[$id] ?? null;
        if (($action === 'install' && $existing !== null)
            || ($action !== 'install' && $existing === null)) {
            throw new InvalidArgumentException('Der Installationsstatus hat sich geändert.');
        }
        if ($action === 'install' && count($plugins) >= 64) {
            throw new InvalidArgumentException('Es sind höchstens 64 Plugins zulässig.');
        }
        if ($action === 'remove') {
            unset($plugins[$id]);
        } elseif ($action === 'disable') {
            $plugins[$id]['enabled'] = false;
        } else {
            $catalog = splitPluginCatalog();
            $entries = array_column($catalog['entries'], null, 'id');
            $entry = $entries[$id] ?? null;
            if ($catalog['problems'] !== [] || !is_array($entry)) {
                throw new InvalidArgumentException('Das Plugin ist nicht im fehlerfreien, geprüften Katalog verfügbar.');
            }
            $digest = \HybridCms\Plugins\manifestDigest($entry['manifest']);
            if ($action === 'enable' && !hash_equals($existing['manifest_sha256'], $digest)) {
                throw new InvalidArgumentException('Das Plugin hat sich geändert und muss zuerst aktualisiert werden.');
            }
            $plugins[$id] = [
                'id' => $id,
                'enabled' => $action === 'enable' ? true : ($existing['enabled'] ?? false),
                'manifest_sha256' => $digest,
            ];
        }
        ksort($plugins);
        if (hash_equals(splitPluginRevision($plugins), $expectedRevision)) {
            return null;
        }
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.change_requested', 'plugin', $id,
            ['action' => $action], gmdate('Y-m-d\TH:i:s\Z'));
        return json_encode(['schema_version' => 1, 'site_id' => $siteId, 'plugins' => array_values($plugins)],
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }, static function () use ($cms, $siteId, $actorId, $id, $action): void {
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.changed', 'plugin', $id,
            ['action' => $action], gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitPluginSlot(array $plugins, string $slot): string
{
    $html = '';
    foreach ($plugins as $plugin) {
        foreach ($plugin['capabilities'] as $capability) {
            $definition = \HybridCms\Plugins\CAPABILITIES[$capability];
            if ($definition['slot'] !== $slot || !isset($plugin['settings'][$capability]['text'])) {
                continue;
            }
            $text = h($plugin['settings'][$capability]['text']);
            $html .= $slot === 'public.footer.note'
                ? '<span class="plugin-footer-note">' . $text . '</span>'
                : '<aside class="plugin-note" role="note"><p>' . $text . '</p></aside>';
        }
    }
    return $html;
}

function splitPluginAdminLinks(array $plugins): array
{
    $links = [];
    foreach ($plugins as $plugin) {
        if (in_array('admin.nav-link', $plugin['capabilities'], true)) {
            $links[] = $plugin['settings']['admin.nav-link'];
        }
    }
    return $links;
}

function splitPluginPublicApi(array $plugins, string $id): ?array
{
    foreach ($plugins as $plugin) {
        if ($plugin['id'] === $id && in_array('public.api-info', $plugin['capabilities'], true)) {
            $info = $plugin['settings']['public.api-info'];
            return ['plugin' => $id, 'title' => $info['title'], 'text' => $info['text']];
        }
    }
    return null;
}
